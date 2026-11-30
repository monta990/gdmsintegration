<?php

namespace GlpiPlugin\Gdmsintegration;

/**
 * GDMS Integration — \GlpiPlugin\Gdmsintegration\API
 *
 * Two separate Grandstream cloud APIs:
 *
 * GDMS API  (gdms.cloud)  — Phones GRP/GXP/GXV/WP, UCM/GCC PBX
 *   Auth: username + SHA256(MD5(pw)) + client_id + secret (form POST)
 *   Signature for every request (non-form / application/json):
 *     1. URL query params + access_token + timestamp + client_id + client_secret
 *        sorted ascending, joined as k=v&k=v
 *     2. If POST body present: also include sha256(body) in the string
 *     3. final sig = sha256( & <sorted_params> & sha256(body) & )
 *        If no body:        sha256( & <sorted_params> & )
 *
 * GWN API   (gdms.cloud)  — GWN APs, Switches, Routers (Networking)
 *   NOTE: gwn.cloud is now redirected to gdms.cloud GDMS Networking section
 *   Auth: client_credentials grant — only client_id + secret (no username needed)
 *   Base URL: https://www.gwn.cloud (legacy, still works for API calls)
 */
class API
{
    private const GDMS_BASE_US = 'https://www.gdms.cloud/oapi';
    private const GDMS_BASE_EU = 'https://eu.gdms.cloud/oapi';
    private const GWN_BASE  = 'https://www.gwn.cloud';
    private const VERSION   = 'v1.0.0';
    private const TIMEOUT   = 12;
    private const MAX_PAGES = 50;
    private const INFO_BATCH_SIZE = 40;
    private const GDMS_RATE_LIMIT_COOLDOWN_SECONDS = 60;
    private static int $lastHttpStatus = 0;
    private static int $lastRetryAfterSeconds = 0;
    /** Request-local quota protection even when the shared DB cooldown cannot be written. */
    private static int $gdmsLocalCooldownUntil = 0;
    private static bool $lastRequestSkippedByCooldown = false;
    private static bool $lastRequestRateLimited = false;
    private static bool $lastRequestAttempted = false;
    private static string $lastCurlError = '';

    private static function gdmsBase(array $config): string
    {
        return strtolower((string) ($config['gdms_region'] ?? 'us')) === 'eu'
            ? self::GDMS_BASE_EU
            : self::GDMS_BASE_US;
    }

    private static function redactUrl(string $url): string
    {
        return preg_replace('/([?&](?:access_token|refresh_token|token|Authorization|client_secret|secretKey|password)=)[^&\s"\']+/i', '$1[REDACTED]', $url) ?? $url;
    }

    // -----------------------------------------------------------------------
    // Device classification
    // -----------------------------------------------------------------------
    private const PHONE_PREFIXES = ['GRP','GXP','GXV','GXW','WP','HT','DP','GHP','GVC','GSC','GDS','GAC'];
    private const PBX_PREFIXES   = ['UCM','GCC','CLOUDUCM','SOFTWAREUCM'];

    public static function classifyModel(string $model): ?string
    {
        $upper = strtoupper(trim($model));
        foreach (self::PHONE_PREFIXES as $p) {
            if (str_starts_with($upper, $p)) {
                return 'Phone';
            }
        }
        foreach (self::PBX_PREFIXES as $p) {
            if (str_starts_with($upper, $p)) {
                return 'NetworkEquipment';
            }
        }
        return null;
    }

    /**
     * Returns device category string for ticket-type gating:
     * 'phone' | 'router' | 'switch' | 'ap' | 'pbx' | 'unknown'
     */
    public static function getDeviceCategory(string $model): string
    {
        $upper = strtoupper(trim($model));
        foreach (self::PHONE_PREFIXES as $p) {
            if (str_starts_with($upper, $p)) {
                return 'phone';
            }
        }
        foreach (self::PBX_PREFIXES as $p) {
            if (str_starts_with($upper, $p)) {
                return 'pbx';
            }
        }
        if (preg_match('/^GWN700[123]/i', $upper)) {
            return 'router';
        }
        if (preg_match('/^GWN78|^GSS/i', $upper)) {
            return 'switch';
        }
        if (str_starts_with($upper, 'GWN')) {
            return 'ap';
        }
        return 'unknown';
    }

    /** Whether a URL belongs to the GDMS UC API (not the GWN Networking API). */
    private static function isGdmsEndpoint(string $url): bool
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: ''));
        return ($host === 'gdms.cloud' || str_ends_with($host, '.gdms.cloud'))
            && (str_starts_with($path, '/oapi/') || str_starts_with($path, '/oauth/'));
    }

    /** Detect GDMS's application-level rate-limit message, including HTTP-200 responses. */
    private static function isGdmsRateLimitMessage(string $message): bool
    {
        $message = strtolower(trim($message));
        foreach ([
            'too many requests',
            'rate limit',
            'rate-limit',
            'requests from this ip',
            'request frequency',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check every supported top-level message field for a GDMS quota response.
     * A generic `msg` must not mask a more specific quota in `message` or `retMsg`.
     *
     * @param array<string, mixed> $data
     */
    private static function isGdmsRateLimitResponse(array $data): bool
    {
        foreach (['msg', 'message', 'retMsg', 'description', 'error'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])
                && self::isGdmsRateLimitMessage((string) $data[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract a safe, human-readable error message from a GDMS API response.
     *
     * @param array<string, mixed> $data
     */
    private static function gdmsResponseMessage(array $data): string
    {
        foreach (['msg', 'message', 'retMsg', 'description', 'error'] as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $message = trim((string) $data[$key]);
                if ($message !== '') {
                    return $message;
                }
            }
        }
        return 'GDMS returned a non-success response';
    }

    /**
     * Parse a GDMS response code without coercing malformed values to success.
     * Older valid responses may omit retCode.
     *
     * @param array<string, mixed> $data
     */
    private static function gdmsResponseRetCode(array $data): ?int
    {
        if (!array_key_exists('retCode', $data)) {
            return 0;
        }
        $value = $data['retCode'];
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/D', $value) === 1) {
            return (int) $value;
        }
        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            return (int) $value;
        }
        return null;
    }

    /**
     * Require a recognizable SIP account/status payload before caching a response.
     * A generic HTTP 200 JSON object such as {} is not an authoritative empty list.
     *
     * @param array<string, mixed> $data
     */
    private static function gdmsHasRecognizableSipPayload(array $data): bool
    {
        $listKeys = [
            'sipaccountinfolist', 'sipaccountstatuslist', 'sipaccountlist',
            'accountlist', 'accounts', 'lines', 'fxsaccounts',
        ];
        $identityKeys = [
            'sipaccountid', 'accountid', 'accountindex', 'accountno', 'lineindex',
            'extension', 'ext', 'sipextension', 'sipuserid', 'userid', 'accountuserid',
            'phonenumber', 'accountnumber', 'sipserver', 'sipserveraddress', 'sipserverip',
            'sipdomain',
        ];
        $walk = static function (array $node) use (&$walk, $listKeys, $identityKeys): bool {
            foreach ($node as $key => $value) {
                $flat = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $key) ?? (string) $key);
                if (in_array($flat, $listKeys, true) && is_array($value)) {
                    return true;
                }
                if (in_array($flat, $identityKeys, true) && is_scalar($value)) {
                    return true;
                }
                if (is_array($value) && $walk($value)) {
                    return true;
                }
            }
            return false;
        };

        return $walk($data);
    }

    /** Parse both delta-seconds and HTTP-date forms of a Retry-After header. */
    private static function parseRetryAfter(string $rawHeaders, ?int $now = null): int
    {
        if (!preg_match('/^Retry-After:\s*([^\r\n]+)/mi', $rawHeaders, $match)) {
            return 0;
        }
        $value = trim($match[1]);
        if (ctype_digit($value)) {
            return min(86400, (int) $value);
        }
        $timestamp = strtotime($value);
        return $timestamp === false ? 0 : min(86400, max(0, $timestamp - ($now ?? time())));
    }

    /** Apply the GDMS quota window locally before attempting shared persistence. */
    private static function markGdmsRateLimit(int $seconds): void
    {
        $seconds = max(10, min(86400, $seconds > 0 ? $seconds : self::GDMS_RATE_LIMIT_COOLDOWN_SECONDS));
        self::$gdmsLocalCooldownUntil = max(self::$gdmsLocalCooldownUntil, time() + $seconds);
        try {
            Utils::setProviderCooldown('gdms', $seconds);
        } catch (\Throwable) {
            // The local deadline remains authoritative for this PHP request.
            Utils::debug('GDMS local quota cooldown is active; shared persistence failed.');
        }
    }

    private static function gdmsLocalCooldownRemaining(): int
    {
        return max(0, self::$gdmsLocalCooldownUntil - time());
    }

    private static function gdmsCooldownRemaining(): int
    {
        return max(self::gdmsLocalCooldownRemaining(), Utils::getProviderCooldownRemaining('gdms'));
    }

    /** A task/add transport failure is uncertain only if a request could have reached GDMS. */
    private static function gdmsTaskAddFailureOutcome(): string
    {
        if (!self::$lastRequestAttempted || self::$lastRequestSkippedByCooldown || self::$lastRequestRateLimited) {
            return 'rejected';
        }
        if (self::$lastCurlError !== '' || self::$lastHttpStatus === 0 || self::$lastHttpStatus === 408
            || self::$lastHttpStatus >= 500
            || (self::$lastHttpStatus >= 200 && self::$lastHttpStatus < 300)) {
            return 'unknown';
        }
        return 'rejected';
    }

    /**
     * Classify the provider response before deciding whether a pending-task lock is safe to release.
     *
     * @param array<string, mixed>|false $data
     */
    private static function gdmsTaskAddOutcome(array|false $data): string
    {
        if ($data === false) {
            return self::gdmsTaskAddFailureOutcome();
        }
        if (!array_key_exists('retCode', $data)) {
            // HTTP 200 with an unrecognized payload is not proof of rejection;
            // task/add may have been accepted before the response changed shape.
            return 'unknown';
        }

        $code = $data['retCode'];
        if (!is_int($code) && !(is_string($code) && preg_match('/^-?\d+$/D', trim($code)) === 1)) {
            // Do not cast null, booleans, floats, arrays or malformed strings to
            // zero: only an explicit, well-formed provider success code is proof.
            return 'unknown';
        }

        return (int) $code === 0 ? 'accepted' : 'rejected';
    }

    // -----------------------------------------------------------------------
    // HTTP helper — returns decoded array or false
    // -----------------------------------------------------------------------
    private static function curl(
        string $url,
        array $headers = [],
        ?string $body = null,
        bool $retrySafe = false,
        ?int $timeoutOverride = null,
    ): array|false {
        $gdmsEndpoint = self::isGdmsEndpoint($url);
        self::$lastHttpStatus = 0;
        self::$lastRetryAfterSeconds = 0;
        self::$lastRequestSkippedByCooldown = false;
        self::$lastRequestRateLimited = false;
        self::$lastRequestAttempted = false;
        self::$lastCurlError = '';
        if ($gdmsEndpoint) {
            $cooldown = self::gdmsCooldownRemaining();
            if ($cooldown > 0) {
                self::$lastRequestSkippedByCooldown = true;
                Utils::debug("GDMS request deferred by rate-limit cooldown ({$cooldown}s remaining).");
                return false;
            }
        }

        // Keep retries bounded so a transient cloud/API problem cannot make a
        // browser-triggered sync or external cron appear to hang for minutes.
        $attempts = $retrySafe ? 2 : 1;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            if ($gdmsEndpoint && self::gdmsCooldownRemaining() > 0) {
                self::$lastRequestSkippedByCooldown = true;
                Utils::debug('GDMS retry deferred by the rate-limit cooldown.');
                return false;
            }
            self::$lastRequestAttempted = true;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT  => 4,
                CURLOPT_TIMEOUT        => $timeoutOverride === null ? self::TIMEOUT : max(3, min(self::TIMEOUT, $timeoutOverride)),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADER         => true,
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $response = curl_exec($ch);
            $err      = curl_error($ch);
            $code     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            self::$lastCurlError = (string) $err;
            self::$lastHttpStatus = $code;
            $headerSz = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $raw      = is_string($response) ? substr($response, $headerSz) : '';
            $rawHdr   = is_string($response) ? substr($response, 0, $headerSz) : '';
            curl_close($ch);

            $retryAfter = self::parseRetryAfter($rawHdr);
            self::$lastRetryAfterSeconds = $retryAfter;
            $rateLimited = $gdmsEndpoint && $code === 429;
            if ($rateLimited) {
                self::$lastRequestRateLimited = true;
                self::markGdmsRateLimit($retryAfter);
            }
            $retryable = $retrySafe && ($err !== '' || in_array($code, [429, 502, 503, 504], true));
            // Do not immediately repeat a GDMS 429 or renew its token; the quota is
            // IP-based and an extra request from the same node makes the window worse.
            if ($rateLimited) {
                $retryable = false;
            }
            if ($retryable && $attempt < $attempts) {
                $waitUs = 250000 * (2 ** ($attempt - 1));
                if ($code === 429 && preg_match('/^Retry-After:\s*(\d+)/mi', $rawHdr, $m)) {
                    $waitUs = min(5000000, max($waitUs, (int) $m[1] * 1000000));
                }
                $waitUs += random_int(0, 150000);
                Utils::debug('API transient error — retry ' . ($attempt + 1) . "/{$attempts} | HTTP:{$code}");
                usleep($waitUs);
                continue;
            }
            if ($err || $code >= 400) {
                self::logStructuredApiError(str_contains($url, '/oapi') ? 'GDMS' : 'GWN', $url, $code, $err, $raw, $retryable);
                return false;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $endpointPath = (string) (parse_url($url, PHP_URL_PATH) ?? '');
                if (str_contains($endpointPath, '/device/account/')) {
                    Utils::debug('API — non-JSON SIP account response from ' . self::redactUrl($url) . " | HTTP:{$code} | JSON parse failed; response body omitted.");
                } else {
                    Utils::debug('API — non-JSON response from ' . self::redactUrl($url) . " | HTTP:{$code} | raw:" . substr($raw, 0, 300));
                }
                return false;
            }
            if ($gdmsEndpoint && self::isGdmsRateLimitResponse($decoded)) {
                self::$lastRequestRateLimited = true;
                self::markGdmsRateLimit(self::$lastRetryAfterSeconds);
                Utils::warning('GDMS returned an application-level rate-limit response; no fallback grant or retry will be sent.');
                return false;
            }
            return $decoded;
        }
        return false;
    }


    private static function logStructuredApiError(string $provider, string $endpoint, int $httpCode, string $curlError, string $raw, bool $retryable): void
    {
        $decoded = json_decode($raw, true);
        $retCode = is_array($decoded) ? ($decoded['retCode'] ?? 'N/A') : 'N/A';
        $endpointPath = (string) (parse_url($endpoint, PHP_URL_PATH) ?? '');
        $retMsg = str_contains($endpointPath, '/device/account/')
            ? '[omitted for SIP account privacy]'
            : (is_array($decoded) ? ($decoded['retMsg'] ?? ($decoded['msg'] ?? 'N/A')) : 'N/A');
        $cat = 'UNKNOWN';
        if ($httpCode === 401) {
            $cat = 'AUTHENTICATION';
        } elseif ($httpCode === 403) {
            $cat = 'PERMISSION';
        } elseif ($httpCode === 404) {
            $cat = 'NOT_FOUND';
        } elseif (in_array($httpCode, [429], true)) {
            $cat = 'RATE_LIMIT';
        } elseif (in_array($httpCode, [500,502,503,504], true)) {
            $cat = 'SERVER_ERROR';
        } elseif ($curlError !== '') {
            $cat = 'NETWORK_ERROR';
        }
        Utils::log(
            "==== {$provider} API ERROR ===="
            . "\nCategory      : {$cat}"
            . "\nEndpoint      : {$endpoint}"
            . "\nHTTP          : {$httpCode}"
            . "\nretCode       : {$retCode}"
            . "\nretMsg        : {$retMsg}"
            . "\nRetryable     : " . ($retryable ? 'YES' : 'NO')
            . "\nURL           : " . self::redactUrl($endpoint)
            . ($curlError !== '' ? "\ncURL          : {$curlError}" : ""),
        );
    }

    // -----------------------------------------------------------------------
    // GDMS signature calculation
    // For POST+JSON body: sig = sha256( & sorted_params & sha256(body) & )
    // For GET / no body:  sig = sha256( & sorted_params & )
    // -----------------------------------------------------------------------
    private static function gdmsBuildSignature(
        array   $urlParams,   // params that go in the URL query string
        array   $config,
        int     $timestamp,
        ?string $body = null,  // raw JSON body string, or null
    ): string {
        // Combine URL params + meta params (for signing only)
        $all = array_merge($urlParams, [
            'access_token'  => $config['access_token'],
            'timestamp'     => (string) $timestamp,
            'client_id'     => $config['client_id'],
            'client_secret' => $config['client_secret'],
        ]);
        ksort($all); // ascending, case-sensitive

        $parts = [];
        foreach ($all as $k => $v) {
            $parts[] = "{$k}={$v}";
        }
        $sortedStr = implode('&', $parts);

        if ($body !== null && $body !== '') {
            $bodyHash = hash('sha256', $body);
            $toSign   = '&' . $sortedStr . '&' . $bodyHash . '&';
        } else {
            $toSign   = '&' . $sortedStr . '&';
        }

        $sig = hash('sha256', $toSign);
        return $sig;
    }

    // -----------------------------------------------------------------------
    // GDMS — get token (with in-process cache, same pattern as GWN)
    // -----------------------------------------------------------------------
    /** In-process token cache: [cacheKey => [tokenData, expires_at]] */
    private static array $gdmsTokenCache = [];

    private static function persistGdmsToken(array $config, array $tokenData): void
    {
        global $DB;
        $entity = (int) ($config['entities_id'] ?? 0);
        if ($entity < 0) {
            return;
        }
        $expiresAt = time() + max(60, (int) ($tokenData['expires_in'] ?? 3600));
        try {
            $DB->update(Config::getTable(), [
                'gdms_access_token'     => Utils::encrypt((string) $tokenData['access_token']),
                'gdms_refresh_token'    => !empty($tokenData['refresh_token']) ? Utils::encrypt((string) $tokenData['refresh_token']) : '',
                'gdms_token_expires_at' => $expiresAt,
            ], ['entities_id' => $entity]);
        } catch (\Throwable $e) {
            Utils::debug('GDMS token cache persistence unavailable: ' . $e->getMessage());
        }
    }

    public static function gdmsGetToken(array $config, bool $forceRefresh = false, ?float $deadline = null): array|false
    {
        $cacheKey = strtolower((string) ($config['gdms_region'] ?? 'us')) . '|' . ($config['username'] ?? '') . '|' . ($config['client_id'] ?? '');
        $now = time();
        if (!$forceRefresh && isset(self::$gdmsTokenCache[$cacheKey])) {
            [$cachedData, $expiresAt] = self::$gdmsTokenCache[$cacheKey];
            if ($now < $expiresAt) {
                return $cachedData;
            }
        }

        // Reuse the encrypted persistent token across PHP/cron processes. Keep a 60s
        // safety window so a token is not selected when it is about to expire.
        if (!$forceRefresh && !empty($config['gdms_access_token'])
            && (int) ($config['gdms_token_expires_at'] ?? 0) > $now + 60) {
            $ttl = (int) $config['gdms_token_expires_at'] - $now;
            $tokenData = [
                'access_token' => (string) $config['gdms_access_token'],
                'refresh_token' => (string) ($config['gdms_refresh_token'] ?? ''),
                'expires_in' => $ttl,
            ];
            self::$gdmsTokenCache[$cacheKey] = [$tokenData, $now + $ttl - 30];
            return $tokenData;
        }

        $data = false;
        // Prefer the API-issued refresh token. Password credentials are only used when
        // no refresh token is available or the refresh was rejected.
        if (!empty($config['gdms_refresh_token'])) {
            $remaining = $deadline === null ? null : (int) floor($deadline - microtime(true));
            if ($remaining !== null && $remaining < 3) {
                return false;
            }
            $timeout = $remaining === null ? null : min(self::TIMEOUT, max(3, intdiv($remaining, 2)));
            $data = self::curl(
                self::gdmsBase($config) . '/oauth/token',
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query([
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $config['gdms_refresh_token'],
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                ]),
                $deadline === null,
                $timeout,
            );
            if ($data === false || empty($data['access_token'])) {
                if (self::gdmsLocalCooldownRemaining() > 0
                    || self::$lastRequestRateLimited
                    || self::$lastRequestSkippedByCooldown) {
                    Utils::warning('GDMS OAuth refresh was rate-limited or deferred; password-grant fallback was suppressed.');
                    return false;
                }

                $refreshError = strtolower(trim((string) ($data['error'] ?? '')));
                $explicitRefreshRejection = in_array($refreshError, ['invalid_grant', 'invalid_token', 'invalid_refresh_token'], true);
                $httpRefreshRejection = self::$lastRequestAttempted
                    && self::$lastCurlError === ''
                    && in_array(self::$lastHttpStatus, [400, 401], true);
                if (!$explicitRefreshRejection && !$httpRefreshRejection) {
                    Utils::warning('GDMS OAuth refresh failed without a definite invalid-refresh response; password-grant fallback was suppressed.');
                    return false;
                }

                Utils::debug('GDMS refresh token was explicitly rejected — falling back to password grant.');
                $data = false;
            }
        }

        if ($data === false) {
            $remaining = $deadline === null ? null : (int) floor($deadline - microtime(true));
            if ($remaining !== null && $remaining < 3) {
                return false;
            }
            $timeout = $remaining === null ? null : min(self::TIMEOUT, $remaining);
            $hashedPw = hash('sha256', md5($config['password']));
            $data = self::curl(
                self::gdmsBase($config) . '/oauth/token',
                ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query([
                    'username' => $config['username'],
                    'password' => $hashedPw,
                    'grant_type' => 'password',
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                ]),
                $deadline === null,
                $timeout,
            );
        }
        if ($data === false || empty($data['access_token'])) {
            Utils::log('GDMS token ERROR — region:' . ($config['gdms_region'] ?? 'us') . ' username:' . ($config['username'] ?? ''));
            return false;
        }
        $expiresIn = max(60, (int) ($data['expires_in'] ?? 3600));
        $tokenData = [
            'access_token' => $data['access_token'],
            // Some OAuth servers rotate refresh tokens; preserve the previous one when omitted.
            'refresh_token' => $data['refresh_token'] ?? ($config['gdms_refresh_token'] ?? ''),
            'expires_in' => $expiresIn,
        ];
        self::$gdmsTokenCache[$cacheKey] = [$tokenData, $now + $expiresIn - 30];
        self::persistGdmsToken($config, $tokenData);
        Utils::debug("GDMS token OK — region:" . ($config['gdms_region'] ?? 'us') . " expires:{$expiresIn}s");
        return $tokenData;
    }

    // -----------------------------------------------------------------------
    // GDMS — device list (POST + JSON body + signature)
    // URL query: access_token, timestamp, signature
    // Body: pageNum, pageSize, orgId (optional)
    // -----------------------------------------------------------------------
    public static function gdmsGetDevices(array $config, ?bool &$complete = null, ?string &$activeToken = null): array
    {
        $activeToken = trim((string) ($config['access_token'] ?? ''));
        // Backward-compatible return type: callers still receive the device array.
        // $complete tells sync callers whether the list is authoritative enough to
        // infer removals. Any transport/API error or pagination ceiling makes it false.
        $complete = false;
        $page = 1;
        $all  = [];
        $lastBatch = [];
        $cooldown = self::gdmsCooldownRemaining();
        if ($cooldown > 0) {
            Utils::warning("GDMS device/list deferred — shared API rate-limit cooldown has {$cooldown}s remaining; stored inventory will be preserved.");
            return $all;
        }
        do {
            $body = json_encode(['pageNum' => $page, 'pageSize' => 100]);
            $rateLimitAttempts = 0;
            $data = false;
            while (true) {
                $ts = (int) (microtime(true) * 1000);

                // URL query params (only access_token goes in URL for this endpoint)
                $urlParams = ['access_token' => $config['access_token']];
                $sig = self::gdmsBuildSignature($urlParams, $config, $ts, $body);
                $url = self::gdmsBase($config) . '/' . self::VERSION . '/device/list?'
                     . http_build_query([
                         'access_token' => $config['access_token'],
                         'timestamp'    => $ts,
                         'signature'    => $sig,
                     ]);

                $data = self::curl(
                    $url,
                    ['Content-Type: application/json'],
                    $body,
                    true,
                );

                if ($data === false) {
                    $cooldown = self::gdmsCooldownRemaining();
                    if ($cooldown > 0) {
                        Utils::warning("GDMS device/list rate-limited at HTTP " . self::$lastHttpStatus . " — shared cooldown {$cooldown}s; removal detection disabled and stored inventory preserved.");
                        return $all;
                    }

                    // Only an explicit HTTP 401 is evidence that the access token
                    // needs refreshing. A network error or 5xx must not generate
                    // another OAuth request, and a 429 must never renew the token.
                    if (self::$lastHttpStatus !== 401) {
                        Utils::log("GDMS device/list incomplete — transport/API error on page {$page} (HTTP " . self::$lastHttpStatus . '); removal detection disabled for this cycle.');
                        return $all;
                    }

                    $renewed = self::gdmsGetToken($config, true);
                    if ($renewed === false) {
                        Utils::log("GDMS device/list incomplete — token renewal failed on page {$page}; removal detection disabled for this cycle.");
                        return $all;
                    }
                    $config['access_token'] = $renewed['access_token'];
                    $activeToken = (string) $renewed['access_token'];
                    $ts = (int) (microtime(true) * 1000);
                    $urlParams = ['access_token' => $config['access_token']];
                    $sig = self::gdmsBuildSignature($urlParams, $config, $ts, $body);
                    $url = self::gdmsBase($config) . '/' . self::VERSION . '/device/list?' . http_build_query([
                        'access_token' => $config['access_token'], 'timestamp' => $ts, 'signature' => $sig,
                    ]);
                    $data = self::curl($url, ['Content-Type: application/json'], $body, true, 8);
                    if ($data === false) {
                        $cooldown = self::gdmsCooldownRemaining();
                        if ($cooldown > 0) {
                            Utils::warning("GDMS device/list rate-limited after token renewal — shared cooldown {$cooldown}s; inventory preserved.");
                        } else {
                            Utils::log("GDMS device/list incomplete — request failed after token renewal on page {$page}; removal detection disabled for this cycle.");
                        }
                        return $all;
                    }
                }

                if ((int) ($data['retCode'] ?? -1) === 0) {
                    break;
                }

                $apiMessage = self::gdmsResponseMessage($data);
                if (self::isGdmsRateLimitMessage($apiMessage)) {
                    // If GDMS supplied Retry-After even on an HTTP-200 JSON error,
                    // honour it instead of sending a second request into the quota window.
                    if (self::$lastRetryAfterSeconds > 0) {
                        $cooldownSeconds = self::$lastRetryAfterSeconds;
                        self::markGdmsRateLimit($cooldownSeconds);
                        Utils::warning("GDMS device/list rate-limited by API on page {$page} (HTTP " . self::$lastHttpStatus . "); Retry-After={$cooldownSeconds}s. Shared cooldown activated; inventory preserved.");
                        return $all;
                    }

                    if ($rateLimitAttempts < 1) {
                        $rateLimitAttempts++;
                        $waitSeconds = 2 + random_int(0, 1);
                        Utils::warning("GDMS device/list rate-limited by API on page {$page} (HTTP " . self::$lastHttpStatus . "); retrying once after {$waitSeconds}s without refreshing the token.");
                        sleep($waitSeconds);
                        continue;
                    }

                    self::markGdmsRateLimit(self::GDMS_RATE_LIMIT_COOLDOWN_SECONDS);
                    Utils::warning("GDMS device/list remained rate-limited on page {$page} (HTTP " . self::$lastHttpStatus . "); shared cooldown " . self::GDMS_RATE_LIMIT_COOLDOWN_SECONDS . "s activated. Removal detection disabled; stored inventory preserved.");
                    return $all;
                }

                Utils::log("GDMS device/list error on page {$page}: {$apiMessage}; removal detection disabled for this cycle.");
                return $all;
            }
            $batch = $data['data']['result'] ?? [];
            $batch = is_array($batch) ? $batch : [];
            Utils::log("GDMS page {$page}: " . count($batch) . " device(s)");
            if ($page === 1 && !empty($batch)) {
                Utils::debug("GDMS device/list fields (first device): " . json_encode(array_keys($batch[0])));
                Utils::debug("GDMS device/list sample: " . json_encode($batch[0]));
            }
            $all       = array_merge($all, $batch);
            $lastBatch = $batch;

            // An empty/short page is an authoritative end of pagination.
            if (count($batch) < 100) {
                $complete = true;
                return $all;
            }
            $page++;
        } while ($page <= self::MAX_PAGES);

        // Reaching MAX_PAGES with a full final page is ambiguous: there may be
        // additional devices. Keep the partial data for normal updates, but never
        // use it to infer that unseen devices were removed.
        if (count($lastBatch) >= 100) {
            Utils::log(
                'GDMS WARNING: device list reached the pagination safety ceiling at page ' . self::MAX_PAGES
                . ' (~' . (self::MAX_PAGES * 100) . ' devices). Partial data will be synchronized, but removal detection is disabled for this cycle.',
            );
            return $all;
        }

        $complete = true;
        return $all;
    }

    /**
     * Signed GDMS POST for a device-specific endpoint.
     *
     * The device account endpoints use the same v1.0.0 signing scheme as
     * device/list: JSON body hash is included in the SHA-256 signature.
     * A single controlled token refresh is attempted on transport/auth errors.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>|false
     */
    /**
     * Signed GDMS POST for a device-specific endpoint.
     *
     * The device account endpoints use the same v1.0.0 signing scheme as
     * device/list: JSON body hash is included in the SHA-256 signature.
     * A single controlled token refresh is attempted on transport/auth errors.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>|false
     */
    private static function gdmsPostDeviceAccountEndpoint(array &$config, string $endpoint, string $mac): array|false
    {
        $mac = trim($mac);
        if ($mac === '' || preg_match('/^[0-9a-fA-F:\-]{12,17}$/', $mac) !== 1) {
            Utils::debug('GDMS SIP account request skipped — invalid/empty device MAC.');
            return false;
        }
        if (self::gdmsCooldownRemaining() > 0) {
            Utils::debug("GDMS {$endpoint} skipped — shared rate-limit cooldown is active.");
            return false;
        }

        if (empty($config['access_token'])) {
            $tokenData = self::gdmsGetToken($config);
            if ($tokenData === false) {
                Utils::log("GDMS {$endpoint} failed — could not obtain access token.");
                return false;
            }
            $config['access_token'] = $tokenData['access_token'];
        }

        $body = json_encode(['mac' => $mac], JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            Utils::log("GDMS {$endpoint} failed — could not encode request body.");
            return false;
        }

        $performRequest = static function () use (&$config, $endpoint, $mac, $body): array|false {
            if (self::gdmsCooldownRemaining() > 0) {
                return false;
            }
            $timestamp = (int) (microtime(true) * 1000);
            $urlParams = ['access_token' => (string) $config['access_token']];
            $signature = self::gdmsBuildSignature($urlParams, $config, $timestamp, $body);
            $url = self::gdmsBase($config) . '/' . self::VERSION . '/' . $endpoint . '?' . http_build_query([
                'access_token' => $config['access_token'],
                'timestamp' => $timestamp,
                'signature' => $signature,
            ]);
            $response = self::curl($url, ['Content-Type: application/json'], $body, true);

            if ($response === false && self::$lastHttpStatus === 429) {
                $cooldownSeconds = self::$lastRetryAfterSeconds > 0
                    ? self::$lastRetryAfterSeconds
                    : self::GDMS_RATE_LIMIT_COOLDOWN_SECONDS;
                self::markGdmsRateLimit($cooldownSeconds);
            }
            if (is_array($response)) {
                $retCode = self::gdmsResponseRetCode($response);
                $retMsg = self::gdmsResponseMessage($response);
                if (self::isGdmsRateLimitMessage($retMsg)) {
                    self::markGdmsRateLimit(
                        self::$lastRetryAfterSeconds > 0 ? self::$lastRetryAfterSeconds : self::GDMS_RATE_LIMIT_COOLDOWN_SECONDS,
                    );
                    Utils::warning("GDMS {$endpoint} rate-limited — device_mac={$mac}; no token refresh attempted.");
                    return false;
                }
            }
            return $response;
        };

        $data = $performRequest();
        $retCode = is_array($data) ? self::gdmsResponseRetCode($data) : null;
        $retMsg = is_array($data) ? self::gdmsResponseMessage($data) : '';
        $authRejected = ($data === false && self::$lastHttpStatus === 401)
            || ($data !== false && $retCode !== null && $retCode !== 0 && preg_match('/token|signature|auth|expir/i', $retMsg) === 1);

        if ($authRejected && self::gdmsCooldownRemaining() <= 0) {
            Utils::debug("GDMS {$endpoint} — request rejected; refreshing token once.");
            $renewed = self::gdmsGetToken($config, true);
            if ($renewed !== false) {
                $config['access_token'] = $renewed['access_token'];
                $data = $performRequest();
                $retCode = is_array($data) ? self::gdmsResponseRetCode($data) : null;
            }
        }

        if ($data === false) {
            Utils::log("GDMS {$endpoint} transport/auth failure — device_mac={$mac}.");
            return false;
        }
        if ($retCode === null) {
            Utils::warning("GDMS {$endpoint} returned a malformed retCode — device_mac={$mac}; the SIP snapshot was not accepted.");
            return false;
        }
        if ($retCode !== 0) {
            Utils::log(sprintf(
                'GDMS %s API error — device_mac=%s retCode=%d (response message omitted)',
                $endpoint,
                $mac,
                $retCode,
            ));
            return false;
        }
        if (!self::gdmsHasRecognizableSipPayload($data)) {
            Utils::warning("GDMS {$endpoint} returned an unrecognized SIP payload — device_mac={$mac}; the existing snapshot was not replaced.");
            return false;
        }
        return $data;
    }

    /**
     * Retrieve the configured SIP accounts for one GDMS phone/ATA.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>|false
     */
    public static function gdmsGetDeviceAccountInfo(array &$config, string $mac): array|false
    {
        return self::gdmsPostDeviceAccountEndpoint($config, 'device/account/info', $mac);
    }

    /**
     * Retrieve the registration state of SIP accounts for one GDMS phone/ATA.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>|false
     */
    public static function gdmsGetDeviceAccountStatus(array &$config, string $mac): array|false
    {
        return self::gdmsPostDeviceAccountEndpoint($config, 'device/account/status', $mac);
    }

    /**
     * Remove credential-bearing fields while retaining account identity,
     * SIP server, extension, port, and registration-state information.
     * Unknown scalar properties are intentionally omitted until their meaning
     * is confirmed from a real GDMS response.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function gdmsSanitizeSipPayload(array $payload): array
    {
        $safe = [];
        $safeFields = [
            'server', 'sipserver', 'sipserveraddress', 'sipserveraddr', 'sipserverip', 'sipserverhost',
            'serveraddress', 'serveraddr', 'serverip', 'serverhost', 'servername', 'sipservername',
            'proxy', 'proxyserver', 'proxyaddress', 'proxyhost', 'registrar', 'registrarserver',
            'registraraddress', 'outboundproxy', 'outboundproxyaddress', 'domain', 'sipdomain',
            'host', 'address', 'ip', 'privateip', 'publicip',
            'extension', 'ext', 'sipextension', 'userid', 'sipuserid', 'accountuserid', 'accountuser',
            'phonenumber', 'accountnumber', 'sipaccountid', 'accountid', 'accountindex',
            'accountno', 'lineindex', 'index', 'status', 'accountstatus', 'registerstatus',
            'registrationstatus', 'regstatus', 'registered', 'enabled', 'active',
            'data', 'result', 'retcode', 'success',
        ];
        $hostFields = [
            'server', 'sipserver', 'sipserveraddress', 'sipserveraddr', 'sipserverip', 'sipserverhost',
            'serveraddress', 'serveraddr', 'serverip', 'serverhost', 'servername', 'sipservername',
            'proxy', 'proxyserver', 'proxyaddress', 'proxyhost', 'registrar', 'registrarserver',
            'registraraddress', 'outboundproxy', 'outboundproxyaddress', 'domain', 'sipdomain',
            'host', 'address', 'ip', 'privateip', 'publicip',
        ];
        $statusFields = ['status', 'accountstatus', 'registerstatus', 'registrationstatus', 'regstatus', 'registered', 'enabled', 'active'];
        $identityFields = [
            'userid', 'accountid', 'sipaccountid', 'accountindex', 'accountno', 'lineindex',
            'extension', 'ext', 'sipextension', 'sipuserid', 'accountuserid', 'phonenumber',
            'accountnumber', 'index',
        ];
        $sensitiveKey = '/password|passwd|pwd|secret|token|credential|authorization|auth|private.?key|sip.?key|cipher|encrypt/i';

        $walk = static function (array $node) use (&$walk, &$safeFields, &$hostFields, &$statusFields, &$identityFields, &$sensitiveKey): array {
            $out = [];
            foreach ($node as $key => $value) {
                $name = (string) $key;
                if (preg_match($sensitiveKey, $name) === 1) {
                    continue;
                }
                if (is_array($value)) {
                    $child = $walk($value);
                    if ($child !== []) {
                        $out[$key] = $child;
                    }
                    continue;
                }
                $flatName = strtolower(preg_replace('/[^a-z0-9]/i', '', $name) ?? $name);
                if (!is_scalar($value) || !in_array($flatName, $safeFields, true)) {
                    continue;
                }
                // A boolean false is meaningful registration data (explicitly
                // unregistered), not an empty string. Preserve it before the
                // generic scalar-to-text normalization below.
                if (is_bool($value) && in_array($flatName, $statusFields, true)) {
                    $out[$key] = $value;
                    continue;
                }
                $text = trim((string) $value);
                if ($text === '') {
                    $out[$key] = '';
                    continue;
                }
                if (in_array($flatName, $hostFields, true)) {
                    $text = Service\PbxAssociationResolver::safeSipServer($text);
                    if ($text === '') {
                        continue;
                    }
                } elseif (in_array($flatName, $statusFields, true)) {
                    $text = substr($text, 0, 40);
                } elseif (in_array($flatName, $identityFields, true)) {
                    if (strlen($text) > 50 || preg_match('/^[a-zA-Z0-9*#+._-]+$/', $text) !== 1) {
                        continue;
                    }
                }
                $out[$key] = is_bool($value) || is_int($value) || is_float($value) ? $value : $text;
            }
            return $out;
        };

        return $walk($payload);
    }

    /**
     * Return whether the status endpoint is the preferred source for this SIP snapshot.
     * Older snapshots retain the historical info_ok/status_ok fallback behavior.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function gdmsSipSnapshotUsesStatus(array $snapshot): bool
    {
        if (array_key_exists('status_preferred', $snapshot)) {
            return !empty($snapshot['status_preferred']);
        }

        return empty($snapshot['info_ok'])
            || !array_key_exists('status_ok', $snapshot)
            || !empty($snapshot['status_ok']);
    }

    /**
     * Preserve the endpoint precedence across partial and failed refreshes.
     *
     * @param array<string, mixed> $previous
     */
    public static function gdmsNextSipStatusPreference(array $previous, bool $infoSucceeded, bool $statusSucceeded): bool
    {
        if ($statusSucceeded) {
            return true;
        }
        if ($infoSucceeded) {
            return false;
        }

        return self::gdmsSipSnapshotUsesStatus($previous);
    }

    /**
     * Merge GDMS info/status into one row per SIP account. Global data.accountStatus
     * is ignored; only nodes carrying an account ID, extension, or SIP server count.
     * @param array<string, mixed> $snapshot
     * @return array{accounts:array<int, array<string, string>>, servers:array<int, string>, server_count:int, primary_server:string, primary_extension:string, registered_count:int, account_count:int}
     */
    public static function gdmsSummarizeSipSnapshot(array $snapshot): array
    {
        $extract = static function (array $root, bool $isStatus = false): array {
            $records = [];
            $walk = static function (array $node, string $path = '') use (&$walk, &$records, $isStatus): void {
                $r = ['account_id' => '', 'index' => '', 'explicit_index' => '', 'extension' => '', 'server' => '', 'server_rank' => 0, 'status' => ''];
                foreach ($node as $key => $value) {
                    if (!is_scalar($value)) {
                        continue;
                    }
                    $flat = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $key) ?? (string) $key);
                    $isRegistrationValue = in_array($flat, ['status', 'accountstatus', 'registerstatus', 'registrationstatus', 'regstatus', 'registered'], true);
                    $text = is_bool($value) && $isRegistrationValue
                        ? ($value ? 'true' : 'false')
                        : trim((string) $value);
                    if ($text === '') {
                        continue;
                    }
                    if ($r['account_id'] === '' && in_array($flat, ['sipaccountid', 'accountid'], true)
                        && strlen($text) <= 64 && preg_match('/^[a-zA-Z0-9*#._-]+$/', $text) === 1) {
                        $r['account_id'] = $text;
                    }
                    if ($r['index'] === '' && in_array($flat, ['accountindex', 'accountno', 'lineindex', 'index'], true)
                        && strlen($text) <= 20 && preg_match('/^[a-zA-Z0-9._-]+$/', $text) === 1) {
                        $r['index'] = $text;
                        $r['explicit_index'] = '1';
                    }
                    $rank = 0;
                    if (in_array($flat, ['serveraddress','serveraddr','serverip','serverhost','sipserveraddress','sipserveraddr','sipserverip','sipserverhost','proxyaddress','registraraddress','outboundproxyaddress'], true)) {
                        $rank = 3;
                    } elseif (in_array($flat, ['sipserver','server','proxy','registrar','outboundproxy'], true)) {
                        $rank = 2;
                    } elseif (in_array($flat, ['servername','sipservername','proxyserver','registrarserver'], true)) {
                        $rank = 1;
                    }
                    if ($rank > $r['server_rank']) {
                        $r['server'] = $text;
                        $r['server_rank'] = $rank;
                    }
                    if ($r['extension'] === '' && in_array($flat, ['userid','extension','ext','sipextension','sipuserid','accountuserid','accountuser','phonenumber'], true)
                        && strlen($text) <= 50 && preg_match('/^[a-zA-Z0-9*#+._-]+$/', $text) === 1) {
                        $r['extension'] = $text;
                    }
                    if ($r['status'] === '' && in_array($flat, ['status','accountstatus','registerstatus','registrationstatus','regstatus','registered'], true)) {
                        $r['status'] = substr($text, 0, 40);
                    }
                }
                if ($r['index'] === '' && preg_match('/(?:^|\.)(\d+)$/', $path, $m) === 1) {
                    $r['index'] = (string) ((int) $m[1] + 1);
                }
                if ($r['account_id'] !== '' || $r['extension'] !== '' || $r['server'] !== ''
                    || ($isStatus && $r['explicit_index'] === '1')) {
                    $records[] = $r;
                }
                foreach ($node as $key => $value) {
                    if (is_array($value)) {
                        $walk($value, $path === '' ? (string) $key : $path . '.' . (string) $key);
                    }
                }
            };
            $walk($root);
            return $records;
        };
        $info = is_array($snapshot['info'] ?? null) ? $extract($snapshot['info']) : [];
        $status = is_array($snapshot['status'] ?? null) ? $extract($snapshot['status'], true) : [];
        $accounts = [];
        $merge = static function (array $record, bool $isStatus) use (&$accounts): void {
            $exactIdMatches = [];
            $explicitIndexMatches = [];
            $indexMatches = [];
            $weakMatches = [];
            foreach ($accounts as $i => $existing) {
                $sameId = $record['account_id'] !== '' && $existing['account_id'] !== '' && $record['account_id'] === $existing['account_id'];
                $idConflict = $record['account_id'] !== '' && $existing['account_id'] !== '' && !$sameId;
                if ($idConflict) {
                    continue;
                }
                // Search the complete account list for an exact ID before using
                // weaker index/extension evidence. A line may move between API
                // responses while its stable account ID remains unchanged.
                if ($sameId) {
                    $exactIdMatches[] = $i;
                    continue;
                }

                $bothIndexed = $record['explicit_index'] !== '' && $existing['explicit_index'] !== '';
                if ($bothIndexed && $record['index'] !== $existing['index']) {
                    continue;
                }

                $sameIndex = $record['index'] !== '' && $existing['index'] !== '' && $record['index'] === $existing['index'];
                $sameExt = $record['extension'] !== '' && $existing['extension'] !== '' && $record['extension'] === $existing['extension'];
                $sameServer = $record['server'] === '' || $existing['server'] === '' || strcasecmp($record['server'], $existing['server']) === 0;
                if ($sameIndex && ($sameExt || $record['extension'] === '' || $existing['extension'] === '') && $sameServer) {
                    if ($bothIndexed) {
                        $explicitIndexMatches[] = $i;
                    } else {
                        $indexMatches[] = $i;
                    }
                }
                if (!$bothIndexed && $sameExt && $sameServer) {
                    $weakMatches[] = $i;
                }
            }

            // Do not let iteration order decide which account receives an
            // unindexed registration response when strongest evidence is ambiguous.
            $found = null;
            foreach ([$exactIdMatches, $explicitIndexMatches, $indexMatches, $weakMatches] as $matches) {
                if ($matches !== []) {
                    $found = count($matches) === 1 ? $matches[0] : null;
                    break;
                }
            }
            if ($found === null) {
                // A retained status payload is useful for recovery, but it must
                // never recreate accounts removed by a successful info response.
                if ($isStatus) {
                    return;
                }
                $accounts[] = [
                    'account_id' => $record['account_id'],
                    'index' => $record['index'] !== '' ? $record['index'] : $record['account_id'],
                    'explicit_index' => $record['explicit_index'],
                    'extension' => $record['extension'],
                    'server' => $record['server'],
                    'status' => $record['status'],
                ];
                return;
            }

            // An explicit index is a value/provenance pair. Do not mark an
            // inferred index as explicit when a later status record identifies
            // the same account using a different explicit line index.
            if ($accounts[$found]['explicit_index'] === '' && $record['explicit_index'] !== '') {
                $accounts[$found]['index'] = $record['index'];
                $accounts[$found]['explicit_index'] = $record['explicit_index'];
            } elseif ($accounts[$found]['index'] === '' && $record['index'] !== '') {
                $accounts[$found]['index'] = $record['index'];
            }
            foreach (['account_id', 'extension', 'server'] as $field) {
                if ($accounts[$found][$field] === '' && $record[$field] !== '') {
                    $accounts[$found][$field] = $record[$field];
                }
            }
            if ($isStatus && $record['status'] !== '') {
                $accounts[$found]['status'] = $record['status'];
            } elseif ($accounts[$found]['status'] === '' && $record['status'] !== '') {
                $accounts[$found]['status'] = $record['status'];
            }
        };
        foreach ($info as $record) {
            $merge($record, false);
        }
        // New snapshots carry status_ok so a failed status request cannot let
        // retained data overwrite fresh info. Older snapshots predate that flag;
        // when they contain a status payload, retain the historical behavior and
        // treat it as usable unless the endpoint was explicitly marked failed.
        $statusMayOverrideInfo = self::gdmsSipSnapshotUsesStatus($snapshot);
        if ($statusMayOverrideInfo) {
            foreach ($status as $record) {
                $merge($record, true);
            }
        }

        $unique = [];
        foreach ($accounts as $account) {
            if ($account['account_id'] !== '') {
                $id = 'id:' . $account['account_id'];
            } elseif ($account['explicit_index'] !== '' && $account['index'] !== '') {
                $id = 'index:' . $account['index'];
            } else {
                $id = 'ext:' . $account['extension'] . '|server:' . strtolower($account['server']);
                if ($id === 'ext:|server:') {
                    $id .= '|index:' . $account['index'];
                }
            }

            if (!isset($unique[$id])) {
                $unique[$id] = $account;
            } else {
                foreach (['index', 'explicit_index', 'extension', 'server', 'status'] as $field) {
                    if ($unique[$id][$field] === '' && $account[$field] !== '') {
                        $unique[$id][$field] = $account[$field];
                    }
                }
            }
        }
        $accounts = array_values($unique);
        foreach ($accounts as &$account) {
            unset($account['account_id'], $account['explicit_index']);
        }
        unset($account);
        usort($accounts, static function (array $a, array $b): int {
            $x = ctype_digit((string) $a['index']) ? (int) $a['index'] : PHP_INT_MAX;
            $y = ctype_digit((string) $b['index']) ? (int) $b['index'] : PHP_INT_MAX;
            return $x <=> $y;
        });
        $servers = [];
        $serverHosts = [];
        $primaryExtension = '';
        $registered = 0;
        foreach ($accounts as $account) {
            $safeServer = Service\PbxAssociationResolver::safeSipServer((string) $account['server']);
            if ($safeServer !== '') {
                $servers[$safeServer] = true;
                $host = $safeServer;
                if (str_starts_with($host, '[') && str_contains($host, ']')) {
                    $host = substr($host, 1, strpos($host, ']') - 1);
                } elseif (substr_count($host, ':') === 1) {
                    [$host] = explode(':', $host, 2);
                }
                $serverHosts[strtolower($host)] = true;
            }
            if ($primaryExtension === '' && $account['extension'] !== '') {
                $primaryExtension = $account['extension'];
            }
            if (preg_match('/^(?:1|true|up|normal|registered|online|ok)$/i', (string) $account['status']) === 1) {
                $registered++;
            }
        }
        $serverList = array_keys($servers);
        return [
            'accounts' => $accounts, 'servers' => $serverList, 'server_count' => count($serverHosts),
            'primary_server' => count($serverHosts) === 1 && $serverList !== [] ? $serverList[0] : '',
            'primary_extension' => $primaryExtension, 'registered_count' => $registered, 'account_count' => count($accounts),
        ];
    }

    /**
     * Build a signed request for one SIP account endpoint.
     *
     * @param array<string, mixed> $config
     * @return array{mac:string,kind:string,endpoint:string,url:string,body:string}|false
     */
    private static function buildGdmsDeviceAccountRequest(array $config, string $kind, string $endpoint, string $mac): array|false
    {
        $body = json_encode(['mac' => $mac], JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return false;
        }
        $timestamp = (int) (microtime(true) * 1000);
        $urlParams = ['access_token' => (string) $config['access_token']];
        $signature = self::gdmsBuildSignature($urlParams, $config, $timestamp, $body);
        $url = self::gdmsBase($config) . '/' . self::VERSION . '/' . $endpoint . '?' . http_build_query([
            'access_token' => $config['access_token'],
            'timestamp' => $timestamp,
            'signature' => $signature,
        ]);
        return ['mac' => $mac, 'kind' => $kind, 'endpoint' => $endpoint, 'url' => $url, 'body' => $body];
    }

    /**
     * Execute at most one bounded concurrent SIP request group.
     *
     * @param array<string, array{mac:string,kind:string,endpoint:string,url:string,body:string}> $requests
     * @param float $deadline Absolute microtime deadline shared by all handles in this stage.
     * @return array{results: array<string, array{ok:bool,data:array<string,mixed>|null,http:int,quota:bool,auth:bool,retry_after:int}>, dispatched_macs:list<string>, quota_hit:bool, auth_rejected:bool}
     */
    private static function executeGdmsSipRequestGroup(array $requests, float $deadline): array
    {
        if ($requests === [] || !function_exists('curl_multi_init')) {
            return ['results' => [], 'dispatched_macs' => [], 'quota_hit' => false, 'auth_rejected' => false];
        }
        $multi = curl_multi_init();

        $handles = [];
        $handleMacs = [];
        foreach ($requests as $key => $request) {
            $remainingMs = (int) floor(($deadline - microtime(true)) * 1000);
            if ($remainingMs <= 0) {
                break;
            }
            $handle = curl_init($request['url']);
            if ($handle === false) {
                continue;
            }
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => max(1, min(4000, $remainingMs)),
                CURLOPT_TIMEOUT_MS => max(1, min(self::TIMEOUT * 1000, $remainingMs)),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $request['body'],
            ]);
            if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
                continue;
            }
            $handles[$key] = $handle;
            $handleMacs[spl_object_id($handle)] = $request['mac'];
        }
        if ($handles === []) {
            curl_multi_close($multi);
            return ['results' => [], 'dispatched_macs' => [], 'quota_hit' => false, 'auth_rejected' => false];
        }

        $running = 0;
        $multiCode = CURLM_OK;
        $dispatchConfirmed = false;
        do {
            do {
                $multiCode = curl_multi_exec($multi, $running);
            } while (defined('CURLM_CALL_MULTI_PERFORM') && $multiCode === CURLM_CALL_MULTI_PERFORM);
            if ($multiCode === CURLM_OK) {
                $dispatchConfirmed = true;
            }
            if ($running > 0) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    break;
                }
                $selected = curl_multi_select($multi, min(0.2, $remaining));
                if ($selected === -1) {
                    $sleepMicros = (int) min(10000, max(0, ($deadline - microtime(true)) * 1000000));
                    if ($sleepMicros > 0) {
                        usleep($sleepMicros);
                    }
                }
            }
        } while ($running > 0 && $multiCode === CURLM_OK && microtime(true) < $deadline);

        // A buffered body is not proof of a complete transfer.
        $completedTransfers = [];
        while (($message = curl_multi_info_read($multi)) !== false) {
            if (($message['msg'] ?? null) === CURLMSG_DONE
                && isset($message['handle']) && is_object($message['handle'])) {
                $completedTransfers[spl_object_id($message['handle'])] = (int) ($message['result'] ?? -1);
            }
        }
        $dispatchedMacs = [];
        if ($dispatchConfirmed) {
            foreach ($handles as $handle) {
                $handleId = spl_object_id($handle);
                if (isset($handleMacs[$handleId])) {
                    $mac = $handleMacs[$handleId];
                    $dispatchedMacs[$mac] = $mac;
                }
            }
        }

        $results = [];
        $quotaHit = false;
        $authRejected = false;
        foreach ($handles as $key => $handle) {
            $response = curl_multi_getcontent($handle);
            $error = curl_error($handle);
            $transferOk = ($completedTransfers[spl_object_id($handle)] ?? null) === CURLE_OK;
            $http = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
            $rawHeaders = is_string($response) ? substr($response, 0, $headerSize) : '';
            $raw = is_string($response) ? substr($response, $headerSize) : '';
            $decoded = $raw !== '' ? json_decode($raw, true) : null;
            $retCode = is_array($decoded) ? self::gdmsResponseRetCode($decoded) : null;
            $message = is_array($decoded) ? self::gdmsResponseMessage($decoded) : '';
            $isQuota = $http === 429 || (is_array($decoded) && self::isGdmsRateLimitResponse($decoded));
            $isAuth = $http === 401
                || (is_array($decoded) && $retCode !== null && $retCode !== 0 && preg_match('/token|signature|auth|expir/i', $message) === 1);
            $ok = $transferOk
                && $error === ''
                && $http >= 200
                && $http < 300
                && is_array($decoded)
                && self::gdmsHasRecognizableSipPayload($decoded)
                && !$isQuota
                && !$isAuth
                && $retCode === 0;
            if ($isQuota) {
                $quotaHit = true;
            }
            if ($isAuth) {
                $authRejected = true;
            }
            $results[$key] = [
                'ok' => $ok,
                'data' => is_array($decoded) ? $decoded : null,
                'http' => $http,
                'quota' => $isQuota,
                'auth' => $isAuth,
                'retry_after' => self::parseRetryAfter($rawHeaders),
            ];
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
        return [
            'results' => $results,
            'dispatched_macs' => array_values($dispatchedMacs),
            'quota_hit' => $quotaHit,
            'auth_rejected' => $authRejected,
        ];
    }

    /**
     * Return a stable MAC order starting after the last attempted device.
     *
     * @param list<mixed> $macs
     * @return list<string>
     */
    public static function orderSipMacsAfterCursor(array $macs, string $cursor): array
    {
        $unique = [];
        foreach ($macs as $mac) {
            $mac = strtoupper(trim((string) $mac));
            if ($mac !== '' && preg_match('/^[0-9A-F:-]{12,17}$/', $mac) === 1) {
                $unique[$mac] = $mac;
            }
        }
        $ordered = array_values($unique);
        sort($ordered, SORT_STRING);
        $cursor = strtoupper(trim($cursor));
        if ($cursor === '' || $ordered === []) {
            return $ordered;
        }
        $start = 0;
        foreach ($ordered as $index => $candidate) {
            if (strcmp($candidate, $cursor) > 0) {
                $start = $index;
                break;
            }
        }
        if ($start === 0 && strcmp(end($ordered), $cursor) <= 0) {
            return $ordered;
        }
        return array_merge(array_slice($ordered, $start), array_slice($ordered, 0, $start));
    }

    /**
     * Persist the last dispatched device without changing its complete-check timestamp.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function persistSipRefreshCursor(array $config, string $mac): array
    {
        global $DB;
        $entity = (int) ($config['entities_id'] ?? 0);
        $mac = strtoupper(trim($mac));
        if ($mac === '' || $entity < 0) {
            return $config;
        }
        try {
            $updated = $DB->update(Config::getTable(), ['sip_refresh_cursor_mac' => $mac], ['entities_id' => $entity]);
            if ($updated !== false) {
                $config['sip_refresh_cursor_mac'] = $mac;
            } else {
                Utils::debug('GDMS SIP refresh cursor could not be persisted; the next cycle will use the current stored cursor.');
            }
        } catch (\Throwable $e) {
            Utils::debug('GDMS SIP refresh cursor persistence unavailable: ' . $e->getMessage());
        }
        return $config;
    }

    /**
     * Retrieve SIP information for multiple devices via bounded cURL multi.
     * Grandstream does not publish a concurrency ceiling; default to 4 inflight
     * to limit request bursts after an IP-based rate-limit response.
     *
     * @param array<string, mixed> $config
     * @param array<int, string> $macs
     * @param array<string, array<string, mixed>> $previousSnapshots
     * @return array<string, array{checked_at: string, info_ok: bool, info_authoritative: bool, status_ok: bool, status_preferred: bool, info: array<string, mixed>, status: array<string, mixed>}>
     */
    public static function gdmsGetDeviceSipSnapshots(
        array $config,
        array $macs,
        int $maxConcurrent = 4,
        array $previousSnapshots = [],
    ): array {
        if (self::gdmsCooldownRemaining() > 0) {
            Utils::warning('GDMS SIP batch skipped — shared rate-limit cooldown is active; existing SIP snapshots will be preserved.');
            return [];
        }

        $started = microtime(true);
        $maxConcurrent = max(2, min(16, $maxConcurrent));
        $uniqueMacs = [];
        foreach ($macs as $mac) {
            $mac = strtoupper(trim((string) $mac));
            if ($mac !== '' && preg_match('/^[0-9A-F:-]{12,17}$/', $mac) === 1) {
                // Numeric-only MAC strings become integer array keys in PHP;
                // store the MAC as the value so JSON always receives a string.
                $uniqueMacs[$mac] = $mac;
            }
        }
        if ($uniqueMacs === []) {
            return [];
        }
        $orderedMacs = self::orderSipMacsAfterCursor(array_values($uniqueMacs), (string) ($config['sip_refresh_cursor_mac'] ?? ''));
        if (empty($config['access_token'])) {
            $tokenData = self::gdmsGetToken($config);
            if ($tokenData === false) {
                return [];
            }
            $config['access_token'] = $tokenData['access_token'];
        }

        $results = [];
        $requests = [];
        foreach ($orderedMacs as $mac) {
            $results[$mac] = ['info' => false, 'status' => false];
            foreach (['info' => 'device/account/info', 'status' => 'device/account/status'] as $kind => $endpoint) {
                $request = self::buildGdmsDeviceAccountRequest($config, $kind, $endpoint, $mac);
                if ($request !== false) {
                    $requests[$mac . '|' . $kind] = $request;
                }
            }
        }

        $failed = [];
        $quotaHit = false;
        $needsTokenRefresh = false;
        $dispatchedMacs = [];
        // Build request groups by phone, not by raw request count. This keeps
        // info/status together even when a caller supplies odd concurrency or
        // one endpoint cannot be built for a particular phone.
        $initialGroups = [];
        $currentGroup = [];
        foreach ($orderedMacs as $mac) {
            $phoneRequests = [];
            foreach (['info' => 'device/account/info', 'status' => 'device/account/status'] as $kind => $endpoint) {
                $key = $mac . '|' . $kind;
                if (isset($requests[$key])) {
                    $phoneRequests[$key] = $requests[$key];
                }
            }
            if ($phoneRequests === []) {
                continue;
            }
            if ($currentGroup !== [] && count($currentGroup) + count($phoneRequests) > $maxConcurrent) {
                $initialGroups[] = $currentGroup;
                $currentGroup = [];
            }
            $currentGroup += $phoneRequests;
        }
        if ($currentGroup !== []) {
            $initialGroups[] = $currentGroup;
        }

        // Bound the initial SIP stage too: inventory must not wait through one
        // full timeout for every group. Unsent devices remain eligible next sync.
        $initialDeadline = microtime(true) + 8.0;
        foreach ($initialGroups as $requestGroup) {
            if ($quotaHit || microtime(true) >= $initialDeadline || self::gdmsCooldownRemaining() > 0) {
                break;
            }
            $groupResult = self::executeGdmsSipRequestGroup($requestGroup, $initialDeadline);
            $groupDispatchedMacs = $groupResult['dispatched_macs'] ?? [];
            foreach ($groupDispatchedMacs as $dispatchedMac) {
                $dispatchedMacs[$dispatchedMac] = true;
            }
            $lastDispatchedMac = $groupDispatchedMacs === []
                ? null
                : $groupDispatchedMacs[array_key_last($groupDispatchedMacs)];
            if (is_string($lastDispatchedMac)) {
                $config = self::persistSipRefreshCursor($config, $lastDispatchedMac);
            }
            foreach ($groupResult['results'] as $key => $result) {
                $request = $requestGroup[$key];
                if ($result['ok'] && is_array($result['data'])) {
                    $results[$request['mac']][$request['kind']] = $result['data'];
                } else {
                    $failed[$key] = $request;
                }
                if ($result['auth']) {
                    $needsTokenRefresh = true;
                }
                if ($result['quota']) {
                    // Local state is authoritative within this PHP process even
                    // when the shared cooldown cannot be persisted to the database.
                    $quotaHit = true;
                    $cooldownSeconds = $result['retry_after'] > 0
                        ? $result['retry_after']
                        : self::GDMS_RATE_LIMIT_COOLDOWN_SECONDS;
                    self::markGdmsRateLimit($cooldownSeconds);
                    Utils::warning("GDMS SIP batch rate-limited by {$request['endpoint']} — local request batch stopped.");
                }
            }
        }

        // Token renewal and endpoint retries share one deadline so an OAuth
        // refresh cannot hold up the inventory sync beyond the SIP retry budget.
        $retryDeadline = microtime(true) + 8.0;
        if (!$quotaHit && $needsTokenRefresh && self::gdmsCooldownRemaining() <= 0) {
            $remaining = $retryDeadline - microtime(true);
            if ($remaining >= 3) {
                $renewed = self::gdmsGetToken($config, true, $retryDeadline);
                if ($renewed !== false) {
                    $config['access_token'] = $renewed['access_token'];
                }
            }
        }

        // Retry only inside the remaining bounded stage. Each group runs in parallel.
        // Anything left can be retried on the next sync.
        if (!$quotaHit && $failed !== [] && self::gdmsCooldownRemaining() <= 0) {
            foreach (array_chunk($failed, $maxConcurrent, true) as $requestGroup) {
                $remaining = $retryDeadline - microtime(true);
                if ($remaining <= 0 || $quotaHit || self::gdmsCooldownRemaining() > 0) {
                    break;
                }
                $freshRequests = [];
                foreach ($requestGroup as $key => $oldRequest) {
                    $freshRequest = self::buildGdmsDeviceAccountRequest(
                        $config,
                        $oldRequest['kind'],
                        $oldRequest['endpoint'],
                        $oldRequest['mac'],
                    );
                    if ($freshRequest !== false) {
                        $freshRequests[$key] = $freshRequest;
                    }
                }
                if ($freshRequests === []) {
                    continue;
                }
                $groupResult = self::executeGdmsSipRequestGroup($freshRequests, $retryDeadline);
                foreach ($groupResult['results'] as $key => $result) {
                    $request = $freshRequests[$key];
                    if ($result['ok'] && is_array($result['data'])) {
                        $results[$request['mac']][$request['kind']] = $result['data'];
                    }
                    if ($result['quota']) {
                        $quotaHit = true;
                        $cooldownSeconds = $result['retry_after'] > 0
                            ? $result['retry_after']
                            : self::GDMS_RATE_LIMIT_COOLDOWN_SECONDS;
                        self::markGdmsRateLimit($cooldownSeconds);
                        Utils::warning("GDMS SIP retry rate-limited by {$request['endpoint']} — further local retries stopped.");
                    }
                }
                if ($groupResult['quota_hit'] || microtime(true) >= $retryDeadline) {
                    break;
                }
            }
        }

        $snapshots = [];
        foreach ($results as $mac => $result) {
            if (!isset($dispatchedMacs[$mac])) {
                continue;
            }
            $previous = $previousSnapshots[$mac] ?? [];
            $previousInfo = is_array($previous['info'] ?? null)
                ? self::gdmsSanitizeSipPayload($previous['info'])
                : [];
            $previousStatus = is_array($previous['status'] ?? null)
                ? self::gdmsSanitizeSipPayload($previous['status'])
                : [];
            $info = $result['info'] ?? false;
            $status = $result['status'] ?? false;

            // A successful empty endpoint response is authoritative and clears
            // that endpoint. A failed endpoint keeps its last known payload.
            // Do not advance the shared cache timestamp for a partial refresh:
            // the next sync must retry the endpoint that failed.
            $complete = $info !== false && $status !== false;
            $checkedAt = $complete
                ? gmdate('Y-m-d H:i:s')
                : trim((string) ($previous['checked_at'] ?? ''));
            // Record which endpoint supplied the effective registration state.
            // A subsequent failure of both endpoints must not make an older
            // retained status payload override a newer info observation.
            $statusPreferred = self::gdmsNextSipStatusPreference(
                $previous,
                $info !== false,
                $status !== false,
            );
            $infoAuthoritative = $info !== false
                || !empty($previous['info_authoritative'])
                || !empty($previous['info_ok']);
            $snapshot = [
                'checked_at' => $checkedAt,
                'info_ok' => $info !== false,
                'info_authoritative' => $infoAuthoritative,
                'status_ok' => $status !== false,
                'status_preferred' => $statusPreferred,
                'info' => $info !== false ? self::gdmsSanitizeSipPayload($info) : $previousInfo,
                'status' => $status !== false ? self::gdmsSanitizeSipPayload($status) : $previousStatus,
            ];
            $summary = self::gdmsSummarizeSipSnapshot($snapshot);
            Utils::debug(sprintf(
                'GDMS SIP API result: mac=%s info_ok=%s status_ok=%s accounts=%d servers=%s registered=%d',
                (string) $mac,
                $snapshot['info_ok'] ? 'yes' : 'no',
                $snapshot['status_ok'] ? 'yes' : 'no',
                $summary['account_count'],
                json_encode($summary['servers'], JSON_UNESCAPED_SLASHES) ?: '[]',
                $summary['registered_count'],
            ));
            if ($summary['accounts'] !== []) {
                $safeAccounts = array_map(static fn(array $a): array => [
                    'index' => $a['index'],
                    'extension' => $a['extension'],
                    'server' => Service\PbxAssociationResolver::safeSipServer($a['server']),
                    'status' => $a['status'],
                ], $summary['accounts']);
                Utils::debug('GDMS SIP account details (credential-free): mac=' . $mac . ' accounts=' . json_encode($safeAccounts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
            $snapshots[$mac] = $snapshot;
        }

        Utils::debug(sprintf(
            'GDMS SIP concurrent batch: phones=%d requests=%d concurrency=%d retry_budget_ms=%d quota_hit=%s failed_requests=%d',
            count($snapshots),
            count($requests),
            $maxConcurrent,
            min(8000, (int) round((microtime(true) - $started) * 1000)),
            $quotaHit ? 'yes' : 'no',
            count($failed),
        ));
        return $snapshots;
    }

    /**
     * Query both SIP endpoints for one phone/ATA.
     *
     * @param array<string, mixed> $config
     * @return array{checked_at: string, info_ok: bool, info_authoritative?: bool, status_ok: bool, status_preferred?: bool, info: array<string, mixed>, status: array<string, mixed>}
     */
    public static function gdmsGetDeviceSipSnapshot(array &$config, string $mac): array
    {
        $snapshots = self::gdmsGetDeviceSipSnapshots($config, [$mac], 2);
        return $snapshots[strtoupper(trim($mac))] ?? [
            'checked_at' => gmdate('Y-m-d H:i:s'), 'info_ok' => false, 'info_authoritative' => false,
            'status_ok' => false, 'status_preferred' => false, 'info' => [], 'status' => [],
        ];
    }


    // -----------------------------------------------------------------------
    // GWN signature
    // sig = sha256( & access_token=x&appID=x&secretKey=x&timestamp=x & sha256(body) & )
    // Note: GWN uses 'appID'/'secretKey', not 'client_id'/'client_secret'
    // -----------------------------------------------------------------------
    private static function gwnBuildSignature(
        string  $accessToken,
        string  $appId,
        string  $secretKey,
        int     $timestamp,
        ?string $body = null,
    ): string {
        $params = [
            'access_token' => $accessToken,
            'appID'        => $appId,
            'secretKey'    => $secretKey,
            'timestamp'    => (string) $timestamp,
        ];
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = "{$k}={$v}";
        }
        $paramStr = implode('&', $parts);

        if ($body !== null && $body !== '') {
            $bodyHash = hash('sha256', $body);
            $toSign   = '&' . $paramStr . '&' . $bodyHash . '&';
        } else {
            $toSign   = '&' . $paramStr . '&';
        }

        $sig = hash('sha256', $toSign);
        return $sig;
    }

    // -----------------------------------------------------------------------
    // GWN — get token (client_credentials grant)
    // -----------------------------------------------------------------------
    /** In-process token cache: [cacheKey => [token, expires_at]] */
    private static array $gwnTokenCache = [];

    public static function gwnGetToken(array $config, bool $forceRefresh = false): string|false
    {
        $cacheKey = ($config['gwn_client_id'] ?? '') . '|' . ($config['gwn_client_secret'] ?? '');
        $now      = time();
        if (!$forceRefresh && isset(self::$gwnTokenCache[$cacheKey])) {
            [$cachedToken, $expiresAt] = self::$gwnTokenCache[$cacheKey];
            if ($now < $expiresAt) {
                Utils::debug("GWN token OK (cached) — appID:{$config['gwn_client_id']}");
                return $cachedToken;
            }
        }
        // Reuse the encrypted persistent token across PHP requests. The 60-second
        // margin avoids signing a request with a token that expires in flight.
        if (!$forceRefresh && !empty($config['gwn_access_token'])
            && (int) ($config['gwn_token_expires_at'] ?? 0) > $now + 60) {
            $expiresAt = (int) $config['gwn_token_expires_at'];
            self::$gwnTokenCache[$cacheKey] = [(string) $config['gwn_access_token'], $expiresAt - 30];
            Utils::debug("GWN token OK (persistent cache) — appID:{$config['gwn_client_id']}");
            return (string) $config['gwn_access_token'];
        }
        $url = self::GWN_BASE . '/oauth/token?' . http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => $config['gwn_client_id'],
            'client_secret' => $config['gwn_client_secret'],
        ]);
        Utils::debug("GWN token request — appID:{$config['gwn_client_id']} [credentials redacted]");
        $data = self::curl($url, [], null, true);
        Utils::debug("GWN token response — expires_in:" . ($data['expires_in'] ?? '?'));
        if ($data === false || empty($data['access_token'])) {
            Utils::log("GWN token ERROR — appID:{$config['gwn_client_id']}");
            return false;
        }
        $expiresIn = (int) ($data['expires_in'] ?? 3599);
        $expiresAt = $now + max(60, $expiresIn);
        self::$gwnTokenCache[$cacheKey] = [$data['access_token'], $expiresAt - 30];
        // Persist encrypted just like GDMS OAuth so dashboard/AJAX/cron requests do
        // not each consume a new client_credentials token.
        if (!empty($config['entities_id'])) {
            global $DB;
            $DB->update(Config::getTable(), [
                'gwn_access_token'     => Utils::encrypt((string) $data['access_token']),
                'gwn_token_expires_at' => $expiresAt,
            ], ['entities_id' => (int) $config['entities_id']]);
        } elseif (array_key_exists('entities_id', $config)) {
            global $DB;
            $DB->update(Config::getTable(), [
                'gwn_access_token'     => Utils::encrypt((string) $data['access_token']),
                'gwn_token_expires_at' => $expiresAt,
            ], ['entities_id' => 0]);
        }
        Utils::debug("GWN token OK — appID:{$config['gwn_client_id']}");
        return $data['access_token'];
    }

    // -----------------------------------------------------------------------
    // GWN — signed request helper
    // All GWN API calls need: access_token + appID + timestamp + signature in URL
    // -----------------------------------------------------------------------
    private static function gwnSignedUrl(string $path, array $config, ?string $body = null): string
    {
        $ts  = (int) (microtime(true) * 1000);
        $sig = self::gwnBuildSignature(
            $config['gwn_access_token'],
            $config['gwn_client_id'],
            $config['gwn_client_secret'],
            $ts,
            $body,
        );
        return self::GWN_BASE . '/oapi/' . self::VERSION . $path . '?' . http_build_query([
            'access_token' => $config['gwn_access_token'],
            'appID'        => $config['gwn_client_id'],
            'timestamp'    => $ts,
            'signature'    => $sig,
        ]);
    }

    // -----------------------------------------------------------------------
    // GWN — get all networks
    // -----------------------------------------------------------------------
    /**
     * @return array<string,string>|false  networkId => networkName map, or false on API error.
     *   An empty array means the account has no networks (valid).
     *   false means the API call itself failed (curl error or non-zero retCode).
     */
    private static function gwnGetNetworkIds(array $config, ?bool &$complete = null): array|false
    {
        $complete = false;
        $map = [];
        $pageSize = 200;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $body = json_encode(['pageNum' => $page, 'pageSize' => $pageSize]);
            $url  = self::gwnSignedUrl('/network/list', $config, $body);
            $data = self::curl($url, ['Content-Type: application/json'], $body, true);
            if ($data === false) {
                $newToken = self::gwnGetToken($config, true);
                if ($newToken !== false) {
                    $config['gwn_access_token'] = $newToken;
                    $url = self::gwnSignedUrl('/network/list', $config, $body);
                    $data = self::curl($url, ['Content-Type: application/json'], $body, true);
                }
            }
            if ($data === false || (int) ($data['retCode'] ?? -1) !== 0) {
                Utils::log("GWN network/list error page {$page}: " . ($data['msg'] ?? 'transport/API error'));
                return $map === [] ? false : $map;
            }
            $networks = $data['data']['result'] ?? [];
            if (!is_array($networks)) {
                return false;
            }
            foreach ($networks as $nw) {
                $id = (string) ($nw['id'] ?? '');
                if ($id !== '') {
                    $map[$id] = $nw['networkName'] ?? '';
                }
            }
            $meta = $data['data'] ?? [];
            $totalPage = (int) ($meta['totalPage'] ?? 0);
            $currentPage = (int) ($meta['currentPage'] ?? $page);
            if (($totalPage > 0 && $currentPage >= $totalPage) || count($networks) < $pageSize) {
                $complete = true;
                return $map;
            }
        }
        Utils::log('GWN network/list reached pagination safety ceiling; list is partial.');
        return $map;
    }

    // -----------------------------------------------------------------------
    // GWN — device/info for a single device (returns sn, ip, model, etc.)
    // -----------------------------------------------------------------------
    private static function gwnGetDeviceInfo(array $config, string $mac, string $networkId): ?array
    {
        $body = json_encode(['mac' => $mac, 'networkId' => (int) $networkId]);
        $url  = self::gwnSignedUrl('/device/info', $config, $body);
        Utils::debug("GWN device/info {$mac} URL: {$url}");
        Utils::debug("GWN device/info {$mac} body: {$body}");
        $data = self::curl($url, ['Content-Type: application/json'], $body, true);
        Utils::debug("GWN device/info {$mac} response: " . substr(json_encode($data), 0, 500));
        if ($data === false || (int) ($data['retCode'] ?? -1) !== 0) {
            Utils::debug("GWN device/info {$mac} error: " . ($data['msg'] ?? json_encode($data)));
            return null;
        }
        // result[] is array of {type, value, key} objects — find key==='sn'
        $outerData = $data['data'] ?? null;
        if (!is_array($outerData)) {
            return null;
        }

        $rawResult = $outerData['result'] ?? null;
        $info = ['sn' => '', 'SN' => ''];
        if (is_array($rawResult)) {
            foreach ($rawResult as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $k = strtolower($item['key'] ?? '');
                $v = $item['value'] ?? '';
                if ($k === 'sn' || $k === 'serial' || $k === 'serialno') {
                    $info['sn'] = $v;
                } elseif ($k === 'firmwareversion' || $k === 'firmware') {
                    $info['firmwareVersion'] = $v;
                } elseif ($k === 'uptime') {
                    $info['upTime'] = (int) $v;
                } else {
                    $info[$item['key'] ?? $k] = $v;
                }
            }
        }
        if (empty($info['sn'])) {
            $info['sn'] = $outerData['sn'] ?? $outerData['SN'] ?? '';
        }

        $sn = $info['sn'] ?? '';
        Utils::debug("GWN device/info {$mac} SN:'{$sn}'");
        return array_merge($outerData, $info);
    }

    // -----------------------------------------------------------------------
    // GWN — devices per network
    // -----------------------------------------------------------------------
    /**
     * Returns device list on success, or FALSE if a network-level API call failed.
     * An empty array means the account has no devices (valid state).
     * FALSE means the API itself could not be reached — callers must NOT purge stored state.
     *
     * @return array|false
     */
    public static function gwnGetDevices(array $config, ?bool &$complete = null): array|false
    {
        $complete = false;
        $networkListComplete = false;
        $networkMap = self::gwnGetNetworkIds($config, $networkListComplete); // id => name, or false on error
        if ($networkMap === false) {
            Utils::log("GWN: network/list failed — aborting device fetch");
            return false;
        }
        if (empty($networkMap)) {
            $complete = $networkListComplete;
            Utils::debug("GWN: no networks configured — skipping devices");
            return [];
        }

        // Reuse a single access token for all network/page requests and SN enrichment.
        $token = self::gwnGetToken($config) ?: '';
        if ($token !== '') {
            $config['gwn_access_token'] = $token;
        }

        // Pre-load SN cache for all managed MACs — avoids a DB query per device.
        $_snCache = [];
        foreach ((new Device())->find(['entities_id' => (int) ($config['entities_id'] ?? 0)]) as $_row) {
            $_m = strtolower(trim($_row['mac'] ?? ''));
            if ($_m && !empty($_row['sn_cloud'])) {
                $_snCache[$_m] = $_row['sn_cloud'];
            }
        }

        // The old implementation visited networks one at a time. A slow ap/list
        // request in one network therefore delayed every network after it. Fetch
        // the current page of multiple networks concurrently, then paginate only
        // the networks which reported another page.
        $all = [];
        $hadNetworkError = false;
        $active = [];
        foreach ($networkMap as $networkId => $networkName) {
            $active[] = [
                'networkId' => (int) $networkId,
                'networkName' => (string) $networkName,
                'page' => 1,
            ];
        }
        $refreshAttempted = false;

        for ($roundPage = 1; $roundPage <= self::MAX_PAGES && $active !== []; $roundPage++) {
            [$pageResults, $failed] = self::gwnGetDevicesPageBatchRound($config, $active);
            if ($failed !== []) {
                // Retry failed pages together rather than waiting separately for each network.
                [$retryResults, $stillFailed] = self::gwnGetDevicesPageBatchRound($config, $failed);
                $pageResults += $retryResults;
                $failed = $stillFailed;
            }
            if ($failed !== [] && !$refreshAttempted) {
                $newToken = self::gwnGetToken($config, true);
                $refreshAttempted = true;
                if ($newToken !== false) {
                    $config['gwn_access_token'] = $newToken;
                    $token = $newToken;
                    [$retryResults, $stillFailed] = self::gwnGetDevicesPageBatchRound($config, $failed);
                    $pageResults += $retryResults;
                    $failed = $stillFailed;
                }
            }

            $failedByKey = [];
            foreach ($failed as $request) {
                $key = (int) $request['networkId'] . '|' . (int) $request['page'];
                $failedByKey[$key] = true;
                $hadNetworkError = true;
                Utils::log(sprintf(
                    'GWN ap/list error network %d page %d: %s',
                    (int) $request['networkId'],
                    (int) $request['page'],
                    (string) ($request['error'] ?? 'transport/API error after retries'),
                ));
            }

            $next = [];
            foreach ($active as $request) {
                $networkId = (int) $request['networkId'];
                $networkName = (string) $request['networkName'];
                $page = (int) $request['page'];
                $key = $networkId . '|' . $page;
                if (isset($failedByKey[$key]) || !isset($pageResults[$key])) {
                    // A partial list must never be treated as authoritative for removals.
                    $hadNetworkError = true;
                    continue;
                }

                $data = $pageResults[$key];
                $raw = $data['data']['result'] ?? $data['data'] ?? [];
                $batch = is_array($raw) ? $raw : [];
                Utils::log("GWN network {$networkId} page {$page}: " . count($batch) . " device(s)");

                if (!empty($batch)) {
                    $batch = array_map(static function (array $d) use ($networkId, $networkName): array {
                        return array_merge($d, [
                            'deviceName'  => $d['name']   ?? ($d['deviceName']  ?? ''),
                            'deviceType'  => $d['apType'] ?? ($d['deviceType']  ?? ''),
                            'sn'          => $d['sn']     ?? '',
                            'networkId'   => $networkId,
                            'networkName' => $networkName,
                            'ipv6'        => $d['ipv6']   ?? $d['ipv6Address'] ?? '',
                            'location'    => $d['location'] ?? $d['site'] ?? '',
                        ]);
                    }, $batch);
                    $all = array_merge($all, array_values($batch));
                }

                $meta = $data['data'] ?? [];
                $totalPage = (int) ($meta['totalPage'] ?? 0);
                $currentPage = (int) ($meta['currentPage'] ?? $page);
                $isLastPage = ($totalPage > 0 && $currentPage >= $totalPage) || count($batch) < 100;
                if (!$isLastPage && !empty($batch)) {
                    if ($page < self::MAX_PAGES) {
                        $next[] = [
                            'networkId' => $networkId,
                            'networkName' => $networkName,
                            'page' => $page + 1,
                        ];
                    } else {
                        $hadNetworkError = true;
                        Utils::log(
                            "GWN ap/list network {$networkId} reached pagination safety ceiling; list is partial.",
                        );
                    }
                }
            }
            $active = $next;
        }

        // Enrich missing serial numbers after all networks have been listed so
        // device/info calls can be batched across network boundaries too.
        $needsInfo = [];
        foreach ($all as $idx => $dev) {
            $devMac = strtolower(trim((string) ($dev['mac'] ?? '')));
            if (!empty($dev['sn']) || $devMac === '') {
                continue;
            }
            if (!empty($_snCache[$devMac])) {
                $all[$idx]['sn'] = $_snCache[$devMac];
                Utils::debug("GWN SN cached for {$devMac}: {$_snCache[$devMac]}");
            } else {
                $needsInfo[$idx] = $dev;
            }
        }

        if ($needsInfo !== []) {
            $infoResults = self::gwnGetDeviceInfoBatch($config, $needsInfo, 0, $token);
            foreach ($infoResults as $idx => $info) {
                if ($info === null || !isset($all[$idx])) {
                    continue;
                }
                $sn = $info['sn'] ?? $info['SN'] ?? $info['serialNo'] ?? $info['serial'] ?? '';
                $all[$idx]['sn'] = $sn;
                if (empty($all[$idx]['versionFirmware']) && !empty($info['firmwareVersion'])) {
                    $all[$idx]['versionFirmware'] = $info['firmwareVersion'];
                }
                if (empty($all[$idx]['upTime']) && !empty($info['upTime'])) {
                    $all[$idx]['upTime'] = (int) $info['upTime'];
                }
            }
        }

        if ($hadNetworkError) {
            $complete = false;
            return empty($all) ? false : $all;
        }
        $complete = $networkListComplete;
        return $all;
    }

    /**
     * Fetch one page of GWN devices for a bounded set of networks concurrently.
     * @param array<int, array{networkId:int,networkName:string,page:int}> $requests
     * @return array{0:array<string,array>,1:array<int,array{networkId:int,networkName:string,page:int,error?:string}>}
     */
    private static function gwnGetDevicesPageBatchRound(array $config, array $requests): array
    {
        $results = [];
        $failed = [];
        foreach (array_chunk($requests, 10) as $chunk) {
            $multi = curl_multi_init();
            $handles = [];
            foreach ($chunk as $request) {
                $networkId = (int) $request['networkId'];
                $page = (int) $request['page'];
                $body = json_encode(['networkId' => $networkId, 'pageNum' => $page, 'pageSize' => 100]);
                if (!is_string($body)) {
                    $failed[] = array_merge($request, ['error' => 'Unable to encode request body']);
                    continue;
                }
                $url = self::gwnSignedUrl('/ap/list', $config, $body);
                $handle = curl_init($url);
                curl_setopt_array($handle, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT => 12,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                curl_multi_add_handle($multi, $handle);
                $handles[$networkId . '|' . $page] = ['handle' => $handle, 'request' => $request];
            }

            $running = null;
            do {
                $multiCode = curl_multi_exec($multi, $running);
                if ($running > 0 && $multiCode === CURLM_OK) {
                    $selected = curl_multi_select($multi, 0.5);
                    if ($selected === -1) {
                        usleep(10000);
                    }
                }
            } while ($running > 0);

            foreach ($handles as $key => $entry) {
                $handle = $entry['handle'];
                $request = $entry['request'];
                $raw = curl_multi_getcontent($handle);
                $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
                $curlError = curl_error($handle);
                $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                if (
                    $curlError !== ''
                    || $httpCode < 200
                    || $httpCode >= 300
                    || !is_array($data)
                    || (int) ($data['retCode'] ?? -1) !== 0
                ) {
                    $error = $curlError !== ''
                        ? $curlError
                        : (is_array($data)
                            ? (string) ($data['msg'] ?? $data['retMsg'] ?? ('retCode=' . ($data['retCode'] ?? 'unknown')))
                            : ('HTTP ' . $httpCode));
                    $failed[] = array_merge($request, ['error' => $error]);
                } else {
                    $results[$key] = $data;
                }
                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
            }
            curl_multi_close($multi);
        }
        return [$results, $failed];
    }

    // -----------------------------------------------------------------------
    // Connection test — called from config form on Save
    // Returns ['gwn' => bool|string, 'gdms' => bool|string]
    // -----------------------------------------------------------------------
    /**
     * Batch parallel device/info using curl_multi — all requests fire simultaneously.
     * @param array $devices  [idx => device_row] only devices needing SN enrichment
     */
    private static function gwnGetDeviceInfoBatch(array $config, array $devices, int $networkId, string $cachedToken = '', int $attempt = 0): array
    {
        if (count($devices) > self::INFO_BATCH_SIZE) {
            $merged = [];
            foreach (array_chunk($devices, self::INFO_BATCH_SIZE, true) as $chunk) {
                $merged = array_replace($merged, self::gwnGetDeviceInfoBatch($config, $chunk, $networkId, $cachedToken, $attempt));
            }
            return $merged;
        }
        $token   = $cachedToken ?: self::gwnGetToken($config);
        if (!$token) {
            return [];
        }
        $appId   = $config['gwn_client_id']     ?? '';
        $secret  = $config['gwn_client_secret'] ?? '';
        $baseUrl = self::GWN_BASE . '/oapi/' . self::VERSION . '/device/info';

        $mh      = curl_multi_init();
        $handles = [];

        foreach ($devices as $idx => $dev) {
            $mac     = $dev['mac'];
            $deviceNetworkId = (int) ($dev['networkId'] ?? $dev['network_id'] ?? $networkId);
            $body    = json_encode(['mac' => $mac, 'networkId' => $deviceNetworkId]);
            $ts      = (int) (microtime(true) * 1000);
            $bHash   = hash('sha256', $body);
            $sigIn   = "&access_token={$token}&appID={$appId}&secretKey={$secret}&timestamp={$ts}&{$bHash}&";
            $sig     = hash('sha256', $sigIn);
            $url     = $baseUrl . '?access_token=' . urlencode($token)
                                . '&appID=' . urlencode($appId)
                                . "&timestamp={$ts}&signature={$sig}";

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }

        $running = null;
        do {
            curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.5);
            }
        } while ($running > 0);

        $results = [];
        $failedDevices = [];
        foreach ($handles as $idx => $ch) {
            $raw  = curl_multi_getcontent($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            $data = $raw ? json_decode($raw, true) : null;
            $info = null;
            if ($curlErr !== '' || $httpCode < 200 || $httpCode >= 300 || !is_array($data) || (int) ($data['retCode'] ?? -1) !== 0) {
                // Retry failed enrichment requests as a batch below. A single-request
                // fallback here would serialize failures and could stall the whole
                // sync for several seconds per missing serial number.
                if (isset($devices[$idx])) {
                    $failedDevices[$idx] = $devices[$idx];
                }
                $data = null;
            }
            if ($info === null && is_array($data)) {
                $outer = $data['data'] ?? null;
                if (is_array($outer)) {
                    $rawRes = $outer['result'] ?? null;
                    // result[] is an array of {type, value, key} objects
                    // Find the element where key === 'sn' (or 'SN')
                    $info = ['sn' => '', 'SN' => ''];
                    if (is_array($rawRes)) {
                        foreach ($rawRes as $item) {
                            if (!is_array($item)) {
                                continue;
                            }
                            $k = strtolower($item['key'] ?? '');
                            $v = $item['value'] ?? '';
                            if ($k === 'sn' || $k === 'serial' || $k === 'serialno') {
                                $info['sn'] = $v;
                            } elseif ($k === 'firmwareversion' || $k === 'firmware') {
                                $info['firmwareVersion'] = $v;
                            } elseif ($k === 'uptime') {
                                $info['upTime'] = (int) $v;
                            } elseif ($k === 'ipv4' || $k === 'ip') {
                                if (empty($info['ip'])) {
                                    $info['ip'] = $v;
                                }
                            } else {
                                $info[$item['key'] ?? $k] = $v;
                            }
                        }
                    }
                    // Also check top-level outer fields (sn/SN at data level)
                    if (empty($info['sn'])) {
                        $info['sn'] = $outer['sn'] ?? $outer['SN'] ?? '';
                    }
                }
            }
            $mac = $devices[$idx]['mac'] ?? '?';
            $sn  = $info ? ($info['sn'] ?? $info['SN'] ?? '') : '';
            Utils::log(
                "GWN batchInfo {$mac} SN:'{$sn}' sample:"
                . substr(json_encode(array_slice((array) $info, 0, 6, true)), 0, 300),
            );
            $results[$idx] = $info;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        // Preserve recovery behavior without sequential per-device fallbacks: retry
        // failures once with the current token, then once after a token refresh.
        if ($failedDevices !== [] && $attempt < 2) {
            $retryToken = $token;
            if ($attempt === 1) {
                $refreshedToken = self::gwnGetToken($config, true);
                if ($refreshedToken === false || $refreshedToken === '') {
                    return $results;
                }
                $config['gwn_access_token'] = $refreshedToken;
                $retryToken = $refreshedToken;
            }
            $retryResults = self::gwnGetDeviceInfoBatch(
                $config,
                $failedDevices,
                $networkId,
                $retryToken,
                $attempt + 1,
            );
            $results = array_replace($results, $retryResults);
        }
        return $results;
    }

    /**
     * Get connected WiFi clients for a network (or a specific AP MAC).
     * POST /oapi/v1.0.0/client/list {networkId[, mac, pageNum, pageSize]}
     * Returns: [{mac, hostname, ip, rssi, band, ssid, apMac, connectTime, txRate, rxRate}]
     */
    public static function gwnGetClientList(array $config, int $networkId, string $mac = '', int $pageSize = 200, ?bool &$complete = null): array
    {
        $complete = false;
        $token = self::gwnGetToken($config);
        if (!$token) {
            return [];
        }
        $config['gwn_access_token'] = $token;
        $pageSize = max(1, min(200, $pageSize));
        $all = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $body = ['networkId' => $networkId, 'pageNum' => $page, 'pageSize' => $pageSize];
            if ($mac !== '') {
                $body['mac'] = $mac;
            }
            $bodyStr = json_encode($body);
            $url = self::gwnSignedUrl('/client/list', $config, $bodyStr);
            $data = self::curl($url, ['Content-Type: application/json'], $bodyStr, true);
            if (!is_array($data) || (int) ($data['retCode'] ?? -1) !== 0) {
                Utils::debug("GWN client/list error network {$networkId} page {$page}: " . ($data['msg'] ?? 'transport/API error'));
                break;
            }
            $raw = $data['data']['result'] ?? $data['data'] ?? [];
            $batch = is_array($raw) ? $raw : [];
            $all = array_merge($all, $batch);
            if (count($batch) < $pageSize) {
                $complete = true;
                break;
            }
            if ($page === self::MAX_PAGES) {
                Utils::log("GWN client/list truncated at safety limit for network {$networkId}; result is partial.");
            }
        }
        return $all;
    }

    /**
     * Get recent cloud alerts for a network.
     * POST /oapi/v1.0.0/alert/list {networkId, pageNum, pageSize}
     * Returns normalized: [{id, alertType, severity, deviceMac, deviceName, description, createTime}]
     */
    public static function gwnGetAlerts(array $config, int $networkId, int $pageSize = 50, ?bool &$complete = null): array
    {
        $complete = false;
        $token = self::gwnGetToken($config);
        if (!$token) {
            return [];
        }
        $config['gwn_access_token'] = $token;
        $pageSize = max(1, min(200, $pageSize));
        $raw = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $body = json_encode(['networkId' => $networkId, 'pageNum' => $page, 'pageSize' => $pageSize]);
            $url = self::gwnSignedUrl('/alert/list', $config, $body);
            $data = self::curl($url, ['Content-Type: application/json'], $body, true);
            if (!is_array($data) || (int) ($data['retCode'] ?? -1) !== 0) {
                Utils::log("GWN alert/list error network {$networkId} page {$page}: " . ($data['msg'] ?? 'transport/API error'));
                break;
            }
            $part = $data['data']['result'] ?? $data['data']['list'] ?? $data['data'] ?? [];
            $batch = is_array($part) ? $part : [];
            $raw = array_merge($raw, $batch);
            if (count($batch) < $pageSize) {
                $complete = true;
                break;
            }
            if ($page === self::MAX_PAGES) {
                Utils::log("GWN alert/list truncated at safety limit for network {$networkId}; result is partial.");
            }
        }
        return self::normalizeGwnAlerts($raw, $networkId);
    }


    /** Normalize GWN alert payloads shared by single-network and batched queries. */
    private static function normalizeGwnAlerts(array $raw, int $networkId): array
    {
        // Log a sample only once per network/alert in this PHP request. The sync and
        // ticket stages may query the same page separately; repeated diagnostic samples
        // add noise without representing additional alerts.
        static $loggedSamples = [];
        if (!empty($raw) && is_array($raw[0] ?? null)) {
            $sampleId = trim((string) ($raw[0]['id'] ?? $raw[0]['alertId'] ?? $raw[0]['alert_id'] ?? ''));
            $sampleKey = (string) $networkId . ':' . ($sampleId !== '' ? $sampleId : sha1((string) json_encode($raw[0])));
            if (!isset($loggedSamples[$sampleKey])) {
                $loggedSamples[$sampleKey] = true;
                Utils::debug("GWN alert sample (network {$networkId}): " . json_encode($raw[0]));
            }
        }

        // Some API responses can repeat an alert across page boundaries. De-duplicate
        // by the provider ID before ticket handling while preserving provider order.
        $deduplicated = [];
        $seenIds = [];
        foreach ($raw as $alert) {
            if (!is_array($alert)) {
                continue;
            }
            $id = trim((string) ($alert['id'] ?? $alert['alertId'] ?? $alert['alert_id'] ?? ''));
            if ($id !== '' && isset($seenIds[$id])) {
                continue;
            }
            if ($id !== '') {
                $seenIds[$id] = true;
            }
            $deduplicated[] = $alert;
        }
        $raw = $deduplicated;

        // Preserve the source code. Values outside the known mapping remain unknown;
        // they must never silently inherit the low-severity "info" default.
        $textSeverityMap = [
            'emergency' => 'critical', 'alert' => 'critical', 'critical' => 'critical',
            'error' => 'critical', 'warning' => 'warning', 'warn' => 'warning',
            'medium' => 'medium', 'notice' => 'low', 'low' => 'low',
            'information' => 'info', 'informational' => 'info', 'info' => 'info',
        ];
        foreach ($raw as &$a) {
            // id (may be int)
            $a['id'] = (string) ($a['id'] ?? $a['alertId'] ?? $a['alert_id'] ?? '');
            // createTime (ms) — actual field is 'time'
            if (empty($a['createTime'])) {
                $ct = $a['time'] ?? $a['createAt'] ?? $a['create_at'] ?? $a['create_time']
                   ?? $a['alertTime'] ?? $a['alert_time'] ?? $a['alarmTime']
                   ?? $a['occurTime'] ?? $a['alertOccurTime'] ?? $a['timestamp'] ?? 0;
                if ($ct && $ct < 9999999999) {
                    $ct *= 1000;
                } // seconds → ms
                $a['createTime'] = (int) $ct;
            } elseif ($a['createTime'] > 0 && $a['createTime'] < 9999999999) {
                $a['createTime'] = (int) $a['createTime'] * 1000;
            }
            // Severity: only documented text labels are mapped. Grandstream's public guide
            // exposes named levels, but not the numeric API enum; preserve numeric codes
            // as unknown until that mapping is verified against vendor documentation.
            $lvl = $a['level'] ?? $a['alertLevel'] ?? $a['alert_level'] ?? null;
            $a['severityCode'] = is_scalar($lvl) ? (string) $lvl : '';
            $providedSeverity = strtolower(trim((string) ($a['severity'] ?? '')));
            if ($providedSeverity !== '') {
                $a['severity'] = $textSeverityMap[$providedSeverity] ?? 'unknown';
            } elseif (is_numeric($lvl)) {
                $a['severity'] = 'unknown';
            } elseif (is_string($lvl) && trim($lvl) !== '') {
                $a['severity'] = $textSeverityMap[strtolower(trim($lvl))] ?? 'unknown';
            } else {
                $a['severity'] = 'unknown';
            }
            // deviceName — actual field is detailMap.apName
            if (empty($a['deviceName'])) {
                $dm = $a['detailMap'] ?? [];
                $a['deviceName'] = $dm['apName'] ?? $dm['name'] ?? $dm['routerName']
                                ?? $a['device_name'] ?? $a['apName'] ?? $a['ap_name']
                                ?? $a['routerName'] ?? $a['name'] ?? '';
            }
            // deviceMac — actual field is detailMap.detail (when isMac=1)
            if (empty($a['deviceMac'])) {
                $dm = $a['detailMap'] ?? [];
                $a['deviceMac'] = (($dm['isMac'] ?? '') === '1' ? ($dm['detail'] ?? '') : '')
                               ?: ($dm['apMac'] ?? $dm['mac'] ?? $a['device_mac']
                                ?? $a['apMac'] ?? $a['ap_mac'] ?? $a['mac'] ?? '');
            }
            // description — actual field is 'content'
            if (empty($a['description'])) {
                $a['description'] = $a['content'] ?? $a['alertContent'] ?? $a['alert_content']
                                 ?? $a['alertTitle'] ?? $a['title'] ?? $a['alertType'] ?? '';
            }
            // category — basicDataKey (e.g. "offline", "wan", "cpu") for filtering/display
            if (empty($a['category'])) {
                $a['category'] = $a['basicDataKey'] ?? $a['alertCategory'] ?? $a['category'] ?? '';
            }
            // detailMap extras — reason and port_id for enriched display
            $dm = $a['detailMap'] ?? [];
            if (is_array($dm)) {
                if (empty($a['reason'])) {
                    $a['reason']      = $dm['reason']      ?? $dm['failReason']   ?? '';
                }
                if (empty($a['port_id'])) {
                    $a['port_id']     = $dm['port_id']     ?? $dm['portId']       ?? '';
                }
                if (empty($a['deviceType'])) {
                    $a['deviceType']  = $dm['deviceType']  ?? '';
                }
            }
        }
        unset($a);
        return $raw;
    }


    /**
     * Fetch alert pages from multiple networks concurrently while preserving the
     * same pagination and normalization semantics as gwnGetAlerts().
     * Results are keyed by network ID. Failed networks return the alerts read so
     * far (usually an empty list) and are logged; other networks continue.
     *
     * @param array<int, int|string> $networkIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function gwnGetAlertsBatch(array $config, array $networkIds, int $pageSize = 50, ?array &$completeByNetwork = null): array
    {
        $completeByNetwork = [];
        $networkIds = array_values(array_unique(array_filter(
            array_map('intval', $networkIds),
            static fn(int $id): bool => $id > 0,
        )));
        if ($networkIds === []) {
            return [];
        }

        $token = self::gwnGetToken($config);
        if (!$token) {
            $completeByNetwork = array_fill_keys($networkIds, false);
            return array_fill_keys($networkIds, []);
        }
        $config['gwn_access_token'] = $token;
        $pageSize = max(1, min(200, $pageSize));
        $completeByNetwork = array_fill_keys($networkIds, true);
        $rawByNetwork = array_fill_keys($networkIds, []);
        $active = array_map(
            static fn(int $networkId): array => [
                'networkId' => $networkId,
                'page' => 1,
                'pageSize' => $pageSize,
            ],
            $networkIds,
        );
        $refreshAttempted = false;

        for ($page = 1; $page <= self::MAX_PAGES && $active !== []; $page++) {
            [$pageResults, $failed] = self::gwnGetAlertsBatchRound($config, $active);
            if ($failed !== []) {
                // Retry failures together, rather than adding a separate timeout
                // for every network. This mirrors the old endpoint's retry-safe intent.
                [$retryResults, $stillFailed] = self::gwnGetAlertsBatchRound($config, $failed);
                $pageResults += $retryResults;
                $failed = $stillFailed;
            }
            if ($failed !== [] && !$refreshAttempted) {
                $newToken = self::gwnGetToken($config, true);
                $refreshAttempted = true;
                if ($newToken !== false) {
                    $config['gwn_access_token'] = $newToken;
                    [$retryResults, $stillFailed] = self::gwnGetAlertsBatchRound($config, $failed);
                    $pageResults += $retryResults;
                    $failed = $stillFailed;
                }
            }

            $failedByKey = [];
            foreach ($failed as $request) {
                $key = (int) $request['networkId'] . '|' . (int) $request['page'];
                $failedByKey[$key] = true;
                $completeByNetwork[(int) $request['networkId']] = false;
                Utils::log(sprintf(
                    'GWN alert/list batch error network %d page %d: request failed after parallel retries',
                    (int) $request['networkId'],
                    (int) $request['page'],
                ));
            }

            $next = [];
            foreach ($active as $request) {
                $networkId = (int) $request['networkId'];
                $requestPage = (int) $request['page'];
                $key = $networkId . '|' . $requestPage;
                if (isset($failedByKey[$key]) || !isset($pageResults[$key])) {
                    // Keep any earlier pages for this network, but do not make a
                    // failed page block processing of other networks.
                    $completeByNetwork[$networkId] = false;
                    continue;
                }

                $batch = $pageResults[$key];
                $rawByNetwork[$networkId] = array_merge($rawByNetwork[$networkId], $batch);
                if (count($batch) >= $pageSize) {
                    if ($requestPage < self::MAX_PAGES) {
                        $next[] = [
                            'networkId' => $networkId,
                            'page' => $requestPage + 1,
                            'pageSize' => $pageSize,
                        ];
                    } else {
                        $completeByNetwork[$networkId] = false;
                        Utils::log(
                            "GWN alert/list truncated at safety limit for network {$networkId}; result is partial.",
                        );
                    }
                }
            }
            $active = $next;
        }

        $normalized = [];
        foreach ($networkIds as $networkId) {
            // normalizeGwnAlerts logs at most one sample and deduplicates IDs.
            $normalized[$networkId] = self::normalizeGwnAlerts($rawByNetwork[$networkId], $networkId);
        }
        return $normalized;
    }

    /**
     * Execute a bounded concurrent round of /alert/list page requests.
     * @param array<int, array{networkId:int,page:int,pageSize:int}> $requests
     * @return array{0:array<string,array>,1:array<int,array{networkId:int,page:int,pageSize:int}>}
     */
    private static function gwnGetAlertsBatchRound(array $config, array $requests): array
    {
        $results = [];
        $failed = [];
        foreach (array_chunk($requests, 10) as $chunk) {
            $multi = curl_multi_init();
            $handles = [];
            foreach ($chunk as $request) {
                $networkId = (int) $request['networkId'];
                $page = (int) $request['page'];
                $pageSize = (int) $request['pageSize'];
                $body = json_encode(['networkId' => $networkId, 'pageNum' => $page, 'pageSize' => $pageSize]);
                if (!is_string($body)) {
                    $failed[] = $request;
                    continue;
                }
                $url = self::gwnSignedUrl('/alert/list', $config, $body);
                $handle = curl_init($url);
                curl_setopt_array($handle, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT => 12,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                curl_multi_add_handle($multi, $handle);
                $handles[$networkId . '|' . $page] = ['handle' => $handle, 'request' => $request];
            }

            $running = null;
            do {
                $multiCode = curl_multi_exec($multi, $running);
                if ($running > 0 && $multiCode === CURLM_OK) {
                    $selected = curl_multi_select($multi, 0.5);
                    if ($selected === -1) {
                        usleep(10000);
                    }
                }
            } while ($running > 0);

            foreach ($handles as $key => $entry) {
                $handle = $entry['handle'];
                $request = $entry['request'];
                $raw = curl_multi_getcontent($handle);
                $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
                $curlError = curl_error($handle);
                $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                if (
                    $curlError !== ''
                    || $httpCode < 200
                    || $httpCode >= 300
                    || !is_array($data)
                    || (int) ($data['retCode'] ?? -1) !== 0
                ) {
                    $failed[] = $request;
                } else {
                    $part = $data['data']['result'] ?? $data['data']['list'] ?? $data['data'] ?? [];
                    $results[$key] = is_array($part) ? $part : [];
                }
                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
            }
            curl_multi_close($multi);
        }
        return [$results, $failed];
    }

    /**
     * Get firmware versions for all devices in a network.
     * POST /oapi/v1.0.0/upgrade/version {networkId}
     * Returns: [{mac, type, currentVersion, lastVersion}]
     */
    /**
     * Get switch port status via /switch/portInfo.
     * Returns normalised port array (role=0, link, speed, type, customName, desc, txBytes, rxBytes, vlan).
     * Only meaningful for GWN78xx / GSS switches — routers/APs return empty.
     */
    public static function gwnGetSwitchPortInfo(array $config, string $mac, int $networkId): array
    {
        $token  = self::gwnGetToken($config);
        if (!$token) {
            return [];
        }
        $appId  = $config['gwn_client_id']     ?? '';
        $secret = $config['gwn_client_secret'] ?? '';

        $body = json_encode(['mac' => $mac, 'networkId' => $networkId]);
        $ts   = (int) (microtime(true) * 1000);
        $sig  = self::gwnBuildSignature($token, $appId, $secret, $ts, $body);
        $url  = self::GWN_BASE . '/oapi/' . self::VERSION . '/switch/portInfo'
                . '?access_token=' . urlencode($token)
                . '&appID=' . urlencode($appId)
                . "&timestamp={$ts}&signature={$sig}";

        $data = self::curl($url, ['Content-Type: application/json'], $body, true);
        if (!is_array($data) || (int) ($data['retCode'] ?? -1) !== 0) {
            Utils::log("GWN switch/portInfo error for {$mac}: " . ($data['msg'] ?? json_encode($data)));
            return [];
        }
        $raw = $data['data']['result'] ?? [];
        Utils::debug("GWN switch/portInfo {$mac}: " . json_encode($raw));
        return is_array($raw) ? $raw : [];
    }

    /**
     * Get router port info including WAN status via device/info.
     * Returns portInfo[] and ipv4Info[] for the given router MAC.
     * Only meaningful for routers (GWN7001, GWN7002, etc.) — APs return empty portInfo.
     */
    public static function gwnGetRouterPortInfo(array $config, string $mac, int $networkId): array
    {
        $token  = self::gwnGetToken($config);
        if (!$token) {
            return [];
        }
        $appId  = $config['gwn_client_id']     ?? '';
        $secret = $config['gwn_client_secret'] ?? '';

        $body = json_encode(['mac' => $mac, 'networkId' => $networkId]);
        $ts   = (int) (microtime(true) * 1000);
        $sig  = self::gwnBuildSignature($token, $appId, $secret, $ts, $body);
        $url  = self::GWN_BASE . '/oapi/' . self::VERSION . '/device/info'
                . '?access_token=' . urlencode($token)
                . '&appID=' . urlencode($appId)
                . "&timestamp={$ts}&signature={$sig}";

        $data = self::curl($url, ['Content-Type: application/json'], $body, true);
        if (!is_array($data) || (int) ($data['retCode'] ?? -1) !== 0) {
            Utils::log("GWN device/info port error for {$mac}: " . ($data['msg'] ?? json_encode($data)));
            return [];
        }

        $info      = $data['data'] ?? [];
        $portInfo  = [];
        // Flatten result[] array of {type,value,key} objects into associative
        $resultArr = $info['result'] ?? [];
        if (is_array($resultArr)) {
            foreach ($resultArr as $item) {
                if (isset($item['key'])) {
                    $portInfo[$item['key']] = $item['value'] ?? '';
                }
            }
        }

        Utils::debug("GWN portInfo for {$mac}: " . count(is_array($info['portInfo'] ?? null) ? $info['portInfo'] : []) . " port(s); WAN details parsed from embedded ipv4Info");
        return [
            'portInfo'  => $info['portInfo']  ?? [],
            'ipv4Info'  => $info['ipv4Info']  ?? [],
            'raw_info'  => $info,
        ];
    }


    /**
     * Fetch WAN/router and switch port information concurrently.
     *
     * Requests are grouped into small batches to avoid opening an unbounded
     * number of sockets. Failed requests get one parallel retry; a failed port
     * query must not stop the device sync or create false WAN transitions.
     *
     * @param array<int, array{mac:string, networkId:int, type:string}> $requests
     * @return array<string, array{success:bool,type:string,data:array}> keyed by normalized MAC
     */
    public static function gwnGetPortInfoBatch(array $config, array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        $token = self::gwnGetToken($config);
        if (!$token) {
            return [];
        }
        $config['gwn_access_token'] = $token;

        $unique = [];
        foreach ($requests as $request) {
            // Match the existing single-device callers: uppercase MAC without colons.
            // Normalize independently for the result/cache key so inputs in different
            // display formats still map to the same device.
            $macInput = strtoupper(str_replace(':', '', trim((string) ($request['mac'] ?? ''))));
            $key = strtolower((string) preg_replace('/[^0-9a-f]/i', '', $macInput));
            $networkId = (int) ($request['networkId'] ?? $request['network_id'] ?? 0);
            $type = (string) ($request['type'] ?? '');
            if ($key === '' || $networkId <= 0 || !in_array($type, ['router', 'switch'], true)) {
                continue;
            }
            $unique[$key] = [
                'key'       => $key,
                'mac'       => $macInput,
                'networkId' => $networkId,
                'type'      => $type,
            ];
        }

        $results = [];
        foreach (array_chunk(array_values($unique), 20) as $chunk) {
            [$firstResults, $failed] = self::gwnPortInfoBatchRound($config, $chunk);
            foreach ($firstResults as $key => $value) {
                $results[$key] = $value;
            }

            if ($failed !== []) {
                // Retrying failed requests concurrently avoids the old failure mode
                // where each missing device could add another 12–24 seconds serially.
                [$retryResults, $stillFailed] = self::gwnPortInfoBatchRound($config, $failed);
                foreach ($retryResults as $key => $value) {
                    $results[$key] = $value;
                }
                foreach ($stillFailed as $request) {
                    Utils::log(
                        sprintf('GWN %s port query failed after parallel retry for %s', $request['type'], $request['mac']),
                    );
                }
            }
        }

        return $results;
    }

    /**
     * Execute one concurrent round of port requests.
     * @param array<int, array{key:string,mac:string,networkId:int,type:string}> $requests
     * @return array{0:array<string,array{success:bool,type:string,data:array}>,1:array<int,array{key:string,mac:string,networkId:int,type:string}>}
     */
    private static function gwnPortInfoBatchRound(array $config, array $requests): array
    {
        if ($requests === []) {
            return [[], []];
        }

        $multi = curl_multi_init();
        $handles = [];
        $failed = [];
        $results = [];
        foreach ($requests as $request) {
            $body = json_encode(['mac' => $request['mac'], 'networkId' => $request['networkId']]);
            if (!is_string($body)) {
                $failed[] = $request;
                continue;
            }

            $path = $request['type'] === 'switch' ? '/switch/portInfo' : '/device/info';
            $url = self::gwnSignedUrl($path, $config, $body);
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[$request['key']] = ['handle' => $handle, 'request' => $request];
        }

        $running = null;
        do {
            $multiCode = curl_multi_exec($multi, $running);
            if ($running > 0 && $multiCode === CURLM_OK) {
                $selected = curl_multi_select($multi, 0.5);
                if ($selected === -1) {
                    usleep(10000);
                }
            }
        } while ($running > 0);

        foreach ($handles as $key => $entry) {
            $handle = $entry['handle'];
            $request = $entry['request'];
            $raw = curl_multi_getcontent($handle);
            $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $curlError = curl_error($handle);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

            if (
                $curlError !== ''
                || $httpCode < 200
                || $httpCode >= 300
                || !is_array($data)
                || (int) ($data['retCode'] ?? -1) !== 0
            ) {
                $failed[] = $request;
            } else {
                $payload = $data['data'] ?? [];
                if (!is_array($payload)) {
                    $payload = [];
                }
                if ($request['type'] === 'switch') {
                    $portData = $payload['result'] ?? [];
                    $normalizedData = is_array($portData) ? $portData : [];
                } else {
                    $normalizedData = [
                        'portInfo' => is_array($payload['portInfo'] ?? null) ? $payload['portInfo'] : [],
                        'ipv4Info' => is_array($payload['ipv4Info'] ?? null) ? $payload['ipv4Info'] : [],
                        'raw_info' => $payload,
                    ];
                }
                $results[$key] = [
                    'success' => true,
                    'type'    => $request['type'],
                    'data'    => $normalizedData,
                ];
            }

            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);

        return [$results, $failed];
    }

    /**
     * Determines whether a GWN firmware row/version is a pre-release.
     *
     * Grandstream may expose more than one channel in upgrade/version. The
     * plugin must never treat beta/RC/alpha/dev/test firmware as the official
     * firmware used for compliance or the actionable upgrade badge.
     */
    private static function gwnFirmwareIsPreRelease(array $row, string $version): bool
    {
        foreach (['isBeta', 'beta', 'isRC', 'isRc', 'isAlpha', 'isDev', 'isPreview', 'isTest'] as $key) {
            if (array_key_exists($key, $row)) {
                $value = $row[$key];
                if ($value === true || $value === 1 || $value === '1' || (is_string($value) && preg_match('/^(yes|true|beta|rc|alpha|dev|preview|test)$/i', trim($value)))) {
                    return true;
                }
            }
        }

        foreach (['releaseType', 'versionType', 'channel', 'firmwareType', 'type', 'status', 'releaseChannel'] as $key) {
            if (isset($row[$key]) && is_scalar($row[$key]) && preg_match('/beta|rc|alpha|dev|preview|test/i', (string) $row[$key])) {
                return true;
            }
        }

        return $version !== '' && preg_match('/(?:^|[._\- ])(?:beta|rc|alpha|dev|preview|test)(?:$|[._\- ]|[0-9])/i', $version) === 1;
    }

    /**
     * Extract the firmware version exposed by an upgrade/version row.
     */
    private static function gwnFirmwareVersion(array $row): string
    {
        foreach (['lastVersion', 'version', 'firmwareVersion', 'versionFirmware'] as $key) {
            if (isset($row[$key]) && is_scalar($row[$key])) {
                $value = trim((string) $row[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return '';
    }

    /**
     * The GWN upgrade/version endpoint can report an available version without
     * identifying its release channel. Absence of a "beta" flag is NOT proof
     * that a version is stable; require an explicit stable/official channel marker.
     */
    private static function gwnFirmwareIsExplicitlyStable(array $row): bool
    {
        foreach (['isStable', 'stable', 'isOfficial', 'official'] as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }
            $value = $row[$key];
            if ($value === true || $value === 1 || $value === '1') {
                return true;
            }
            if (is_string($value) && preg_match('/^(stable|official|general|release|production)$/i', trim($value))) {
                return true;
            }
        }

        foreach (['releaseType', 'versionType', 'channel', 'firmwareType', 'releaseChannel', 'firmwareChannel'] as $key) {
            if (isset($row[$key]) && is_scalar($row[$key])
                && preg_match('/^(stable|official|general|release|production)$/i', trim((string) $row[$key]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a GWN cloud-reported version against Grandstream's published
     * General Firmware / Beta Firmware columns. The vendor catalog is the source
     * of truth; the GWN API value is only a candidate and can be beta.
     *
     * @return array{official:?string,beta:?string,reported:?string,channel:string,modelLabel:?string}
     */
    public static function resolveGwnFirmwareChannel(string $model, string $cloudVersion, array $catalog): array
    {
        $entry = self::findFirmwareCatalogEntry($catalog, $model);
        $official = is_array($entry) ? trim((string) ($entry['official'] ?? '')) : '';
        $beta = is_array($entry) ? trim((string) ($entry['beta'] ?? '')) : '';
        $reported = trim($cloudVersion);
        $isValidVersion = static fn(string $version): bool => preg_match('/^\d+(?:\.\d+){2,3}$/', $version) === 1;

        if (!$isValidVersion($official)) {
            $official = '';
        }
        if (!$isValidVersion($beta)) {
            $beta = '';
        }
        if (!$isValidVersion($reported)) {
            $reported = '';
        }

        $channel = 'unknown';
        if ($reported !== '' && $beta !== '' && version_compare($reported, $beta, '=')) {
            $channel = 'beta';
        } elseif ($reported !== '' && $official !== '' && version_compare($reported, $official, '=')) {
            $channel = 'stable';
        } elseif ($reported !== '') {
            $channel = 'unverified';
        } elseif ($official !== '') {
            $channel = 'catalog_only';
        }

        return [
            'official' => $official !== '' ? $official : null,
            'beta' => $beta !== '' ? $beta : null,
            'reported' => $reported !== '' ? $reported : null,
            'channel' => $channel,
            'modelLabel' => is_array($entry) ? (string) ($entry['modelLabel'] ?? '') : null,
        ];
    }

    /**
     * Annotate GWN firmware rows while keeping an unknown cloud version separate
     * from a positively identified stable version. A plain numeric version is
     * not automatically stable; the official catalog performs the channel check.
     */
    private static function gwnAnnotateFirmwareRows(array $rows): array
    {
        $byMac = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mac = strtolower(preg_replace('/[^0-9a-f]/i', '', trim((string) ($row['mac'] ?? ''))) ?? '');
            if (strlen($mac) !== 12) {
                continue;
            }
            $version = self::gwnFirmwareVersion($row);
            if ($version === '') {
                continue;
            }
            $byMac[$mac] ??= ['reported' => '', 'stable' => '', 'beta' => ''];

            if ($byMac[$mac]['reported'] === '' || version_compare($version, $byMac[$mac]['reported'], '>')) {
                $byMac[$mac]['reported'] = $version;
            }

            if (self::gwnFirmwareIsPreRelease($row, $version)) {
                if ($byMac[$mac]['beta'] === '' || version_compare($version, $byMac[$mac]['beta'], '>')) {
                    $byMac[$mac]['beta'] = $version;
                }
                continue;
            }

            // The endpoint can return unlabeled beta builds. Do not promote them
            // to stable solely because their version string is numeric.
            if (self::gwnFirmwareIsExplicitlyStable($row)
                && ($byMac[$mac]['stable'] === '' || version_compare($version, $byMac[$mac]['stable'], '>'))) {
                $byMac[$mac]['stable'] = $version;
            }
        }

        foreach ($rows as &$row) {
            $mac = strtolower(preg_replace('/[^0-9a-f]/i', '', trim((string) ($row['mac'] ?? ''))) ?? '');
            $row['reportedVersion'] = strlen($mac) === 12 ? ($byMac[$mac]['reported'] ?? '') : '';
            $row['stableVersion'] = strlen($mac) === 12 ? ($byMac[$mac]['stable'] ?? '') : '';
            $row['betaVersion'] = strlen($mac) === 12 ? ($byMac[$mac]['beta'] ?? '') : '';
        }
        unset($row);
        return $rows;
    }

    /**
     * Parallel firmware version fetch for multiple networks via curl_multi.
     * Returns [networkId => [firmware rows]]
     */
    private static array $lastFirmwareErrors = [];

    /**
     * Fetch firmware versions in bounded parallel batches. Each failed network
     * receives one parallel retry and, if necessary, one parallel retry after a
     * token refresh. This preserves the previous recovery behavior without
     * serially waiting on every failed network.
     */
    public static function gwnGetFirmwareVersionsBatch(array $config, array $networkIds): array
    {
        self::$lastFirmwareErrors = [];
        $networkIds = array_values(array_unique(array_filter(array_map('intval', $networkIds), static fn(int $id): bool => $id > 0)));
        if ($networkIds === []) {
            return [];
        }
        $token = self::gwnGetToken($config);
        if (!$token) {
            foreach ($networkIds as $networkId) {
                self::$lastFirmwareErrors[$networkId] = __('Unable to obtain a valid GWN Cloud API token', 'gdmsintegration');
            }
            return array_fill_keys($networkIds, []);
        }
        $config['gwn_access_token'] = $token;

        [$results, $failed] = self::gwnFirmwareVersionsBatchRound($config, $networkIds);
        if ($failed !== []) {
            [$retryResults, $retryFailed] = self::gwnFirmwareVersionsBatchRound($config, array_keys($failed));
            foreach ($retryResults as $networkId => $rows) {
                $results[$networkId] = $rows;
            }
            $failed = $retryFailed;
        }

        if ($failed !== []) {
            $newToken = self::gwnGetToken($config, true);
            if ($newToken !== false) {
                $config['gwn_access_token'] = $newToken;
                [$retryResults, $retryFailed] = self::gwnFirmwareVersionsBatchRound($config, array_keys($failed));
                foreach ($retryResults as $networkId => $rows) {
                    $results[$networkId] = $rows;
                }
                $failed = $retryFailed;
            }
        }

        foreach ($failed as $networkId => $message) {
            self::$lastFirmwareErrors[(int) $networkId] = (string) $message;
            $results[(int) $networkId] = [];
            Utils::log(
                'GWN upgrade/version error network ' . (int) $networkId . ': ' . (string) $message,
            );
        }

        // A valid empty firmware list must still be represented for every queried
        // network so callers can distinguish a successful check from an API error.
        foreach ($networkIds as $networkId) {
            $results[$networkId] ??= [];
        }
        return $results;
    }

    /**
     * @param array<int, int> $networkIds
     * @return array{0:array<int,array>,1:array<int,string>}
     */
    private static function gwnFirmwareVersionsBatchRound(array $config, array $networkIds): array
    {
        $results = [];
        $failed = [];
        foreach (array_chunk($networkIds, 20) as $chunk) {
            $multi = curl_multi_init();
            $handles = [];
            foreach ($chunk as $networkId) {
                $body = json_encode(['networkId' => $networkId]);
                if (!is_string($body)) {
                    $failed[$networkId] = 'Unable to encode request body';
                    continue;
                }
                $url = self::gwnSignedUrl('/upgrade/version', $config, $body);
                $handle = curl_init($url);
                curl_setopt_array($handle, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $body,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT        => 8,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                ]);
                curl_multi_add_handle($multi, $handle);
                $handles[$networkId] = $handle;
            }

            $running = null;
            do {
                $multiCode = curl_multi_exec($multi, $running);
                if ($running > 0 && $multiCode === CURLM_OK) {
                    $selected = curl_multi_select($multi, 0.5);
                    if ($selected === -1) {
                        usleep(10000);
                    }
                }
            } while ($running > 0);

            foreach ($handles as $networkId => $handle) {
                $raw = curl_multi_getcontent($handle);
                $httpCode = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
                $curlError = curl_error($handle);
                $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
                if (
                    $curlError !== ''
                    || $httpCode < 200
                    || $httpCode >= 300
                    || !is_array($data)
                    || (int) ($data['retCode'] ?? -1) !== 0
                ) {
                    $message = is_array($data)
                        ? (string) ($data['msg'] ?? $data['retMsg'] ?? ('HTTP ' . $httpCode))
                        : ($curlError !== '' ? $curlError : ('HTTP ' . $httpCode . ' / invalid response'));
                    $failed[$networkId] = $message;
                } else {
                    $rows = $data['data']['result'] ?? [];
                    $results[$networkId] = is_array($rows) ? self::gwnAnnotateFirmwareRows($rows) : [];
                }
                curl_multi_remove_handle($multi, $handle);
                curl_close($handle);
            }
            curl_multi_close($multi);
        }
        return [$results, $failed];
    }

    public static function gwnGetLastFirmwareErrors(): array
    {
        return self::$lastFirmwareErrors;
    }

    /**
     * Schedule firmware upgrade for given MACs.
     * POST /oapi/v1.0.0/upgrade/add {macs: [...], time: <ms_timestamp_or_0>}
     * time=0 means "apply as soon as possible" (Grandstream immediate mode).
     * Returns: {success_upgrade_macs: [...]}
     */
    public static function gwnScheduleUpgrade(array $config, array $macs, int $scheduleTimeMs = 0): array
    {
        $token  = self::gwnGetToken($config);
        if (!$token) {
            return ['error' => 'Cannot obtain token'];
        }
        $appId  = $config['gwn_client_id']     ?? '';
        $secret = $config['gwn_client_secret'] ?? '';

        $payload = ['macs' => $macs];
        if ($scheduleTimeMs > 0) {
            $payload['time'] = $scheduleTimeMs; // scheduled datetime in ms epoch
        }
        // scheduleTimeMs === 0 → omit field, API defaults to ASAP

        $body   = json_encode($payload);
        $ts  = (int) (microtime(true) * 1000);
        $sig = self::gwnBuildSignature($token, $appId, $secret, $ts, $body);
        $url = self::GWN_BASE . '/oapi/' . self::VERSION . '/upgrade/add'
               . '?access_token=' . urlencode($token)
               . '&appID=' . urlencode($appId)
               . "&timestamp={$ts}&signature={$sig}";

        $data = self::curl($url, ['Content-Type: application/json'], $body);
        if (!is_array($data) || (int) ($data['retCode'] ?? -1) !== 0) {
            $err = $data['msg'] ?? json_encode($data);
            Utils::log("GWN upgrade/add error: {$err}");
            return ['error' => $err];
        }
        $ok = $data['data']['success_upgrade_macs'] ?? [];
        $mode = $scheduleTimeMs > 0 ? "scheduled @{$scheduleTimeMs}" : "ASAP";
        Utils::log("GWN upgrade ({$mode}) for MACs: " . implode(', ', (array) $ok));
        return ['success' => $ok];
    }

    // -----------------------------------------------------------------------
    // GDMS — Task signature (different from device/list signature)
    // task/add: SHA256(&access_token=…&client_id=…&client_secret=…&timestamp=…&SHA256(body)&)
    // -----------------------------------------------------------------------
    private static function gdmsBuildTaskSignature(
        string $accessToken,
        string $clientId,
        string $clientSecret,
        int    $timestamp,
        string $body,
    ): string {
        $bodyHash = hash('sha256', $body);
        $toSign   = '&access_token=' . $accessToken
                  . '&client_id=' . $clientId
                  . '&client_secret=' . $clientSecret
                  . '&timestamp=' . $timestamp
                  . '&' . $bodyHash . '&';
        $sig = hash('sha256', $toSign);
        return $sig;
    }

    // -----------------------------------------------------------------------
    // GDMS — Create upgrade task for UC devices (UCM/GCC/GRP/GXP/WP/HT etc.)
    // POST /oapi/v1.0.0/task/add
    // $mac        — colon-format MAC e.g. "02:00:00:00:00:01"
    // $version    — target firmware e.g. "1.0.31.7"
    // $scheduleMs — 0 = ASAP, >0 = epoch ms scheduled time
    // -----------------------------------------------------------------------
    public static function gdmsCreateUpgradeTask(
        array  $config,
        string $mac,
        string $version,
        int    $scheduleMs = 0,
        string $downloadUrl = '',
    ): array {
        $tokenData = self::gdmsGetToken($config);
        if (!$tokenData) {
            return ['error' => 'Cannot obtain GDMS token', 'outcome' => 'rejected'];
        }

        $token    = $tokenData['access_token'] ?? '';
        $clientId = $tokenData['client_id']    ?? ($config['client_id'] ?? '');
        $secret   = $config['client_secret'] ?? '';

        $glpiVer = 'GLPI' . ((int) explode('.', GLPI_VERSION)[0]);
        $ts0     = (int) (microtime(true) * 1000);
        $payload = [
            'taskName'  => $glpiVer . '_UPG_' . strtoupper(str_replace(':', '', $mac)) . '_' . $ts0,
            'taskType'  => 3,
            'macList'   => [$mac],
            'execType'  => $scheduleMs > 0 ? 2 : 1,
            // task/add documents firmwareDownloadUrl, but not fwVersion.
        ];
        if ($downloadUrl !== '') {
            $payload['firmwareDownloadUrl'] = $downloadUrl;
        }
        if ($scheduleMs > 0) {
            $payload['startTimestamp'] = $scheduleMs;
            $payload['endTimestamp']   = $scheduleMs + 7 * 24 * 3600 * 1000;
        }

        $body = json_encode($payload);
        $ts   = $ts0;
        $sig  = self::gdmsBuildTaskSignature($token, $clientId, $secret, $ts, $body);

        $url = self::gdmsBase($config) . '/v1.0.0/task/add'
             . '?access_token=' . urlencode($token)
             . '&signature=' . $sig
             . "&timestamp={$ts}";

        // Token retrieval and request signing can consume the operator's lead
        // time. Refuse an expired schedule immediately before task/add; the
        // controller will release its reservation for this definite rejection.
        if ($scheduleMs > 0 && $scheduleMs <= (int) (microtime(true) * 1000)) {
            return [
                'error' => 'The selected firmware schedule time expired before the task could be submitted. Choose a new future time.',
                'outcome' => 'rejected',
            ];
        }

        $data = self::curl($url, ['Content-Type: application/json'], $body);
        $taskOutcome = self::gdmsTaskAddOutcome($data);
        if ($taskOutcome !== 'accepted') {
            $err = is_array($data) ? self::gdmsResponseMessage($data) : 'GDMS task/add returned no usable response';
            Utils::log("GDMS task/add UPGRADE {$taskOutcome} outcome for {$mac}: {$err}");
            return ['error' => $err, 'outcome' => $taskOutcome];
        }
        $mode = $scheduleMs > 0 ? "scheduled @{$scheduleMs}" : "ASAP";
        Utils::log("GDMS upgrade task created ({$mode}) for {$mac} v{$version}");
        return ['success' => true, 'mac' => $mac, 'version' => $version];
    }

    // GDMS — Reboot task for UC devices
    // POST /oapi/v1.0.0/task/add  taskType=1
    // -----------------------------------------------------------------------
    public static function gdmsCreateRebootTask(array $config, string $mac): array
    {
        $tokenData = self::gdmsGetToken($config);
        if (!$tokenData) {
            return ['error' => 'Cannot obtain GDMS token'];
        }

        $token    = $tokenData['access_token'] ?? '';
        $clientId = $tokenData['client_id']    ?? ($config['client_id'] ?? '');
        $secret   = $config['client_secret'] ?? '';

        $glpiVer = 'GLPI' . ((int) explode('.', GLPI_VERSION)[0]);
        $ts_r    = (int) (microtime(true) * 1000);
        $payload = [
            'taskName' => $glpiVer . '_RBT_' . strtoupper(str_replace(':', '', $mac)) . '_' . $ts_r,
            'taskType' => 1,
            'macList'  => [$mac],
            'execType' => 1,
        ];

        $body = json_encode($payload);
        $ts   = $ts_r;
        $sig  = self::gdmsBuildTaskSignature($token, $clientId, $secret, $ts, $body);

        $url = self::gdmsBase($config) . '/v1.0.0/task/add'
             . '?access_token=' . urlencode($token)
             . '&signature=' . $sig
             . "&timestamp={$ts}";

        $data = self::curl($url, ['Content-Type: application/json'], $body);
        if (!is_array($data) || ($data['retCode'] ?? -1) != 0) {
            $err = $data['msg'] ?? json_encode($data);
            Utils::log("GDMS task/add REBOOT error for {$mac}: {$err}");
            return ['error' => $err];
        }
        Utils::log("GDMS reboot task created for {$mac}");
        return ['success' => true, 'mac' => $mac];
    }

    // GDMS — Factory reset task for UC devices
    // POST /oapi/v1.0.0/task/add  taskType=2
    // -----------------------------------------------------------------------
    public static function gdmsCreateFactoryResetTask(array $config, string $mac): array
    {
        $tokenData = self::gdmsGetToken($config);
        if (!$tokenData) {
            return ['error' => 'Cannot obtain GDMS token'];
        }

        $token    = $tokenData['access_token'] ?? '';
        $clientId = $tokenData['client_id']    ?? ($config['client_id'] ?? '');
        $secret   = $config['client_secret'] ?? '';

        $glpiVer = 'GLPI' . ((int) explode('.', GLPI_VERSION)[0]);
        $ts_r    = (int) (microtime(true) * 1000);
        $payload = [
            'taskName' => $glpiVer . '_RST_' . strtoupper(str_replace(':', '', $mac)) . '_' . $ts_r,
            'taskType' => 2,
            'macList'  => [$mac],
            'execType' => 1,
        ];

        $body = json_encode($payload);
        $ts   = $ts_r;
        $sig  = self::gdmsBuildTaskSignature($token, $clientId, $secret, $ts, $body);

        $url = self::gdmsBase($config) . '/v1.0.0/task/add'
             . '?access_token=' . urlencode($token)
             . '&signature=' . $sig
             . "&timestamp={$ts}";

        $data = self::curl($url, ['Content-Type: application/json'], $body);
        if (!is_array($data) || ($data['retCode'] ?? -1) != 0) {
            $err = $data['msg'] ?? json_encode($data);
            Utils::log("GDMS task/add FACTORY RESET error for {$mac}: {$err}");
            return ['error' => $err];
        }
        Utils::log("GDMS factory reset task created for {$mac}");
        return ['success' => true, 'mac' => $mac];
    }

    /**
     * Validate a firmware URL extracted from a Grandstream product page.
     *
     * The vendor host alone is not sufficient: require HTTPS and a plain .bin
     * file path with conservative path characters. Validation runs after HTML
     * entity decoding so encoded quotes and path metacharacters are rejected.
     */
    private static function isValidScrapedFirmwareUrl(string $url): bool
    {
        if ($url === '' || preg_match('~[\x00-\x20\x7F<>\"\'\\\\]~', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https'
            || !in_array($host, ['firmware.grandstream.com', 'fw.gdms.cloud'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || array_key_exists('fragment', $parts)) {
            return false;
        }

        // Only plain path segments and a .bin filename are accepted. Percent-
        // encoded paths, quotes, dot-segments, backslashes and other URL syntax
        // cannot be introduced into the firmware path by the source page.
        $path = (string) ($parts['path'] ?? '');
        if (preg_match('~\A/(?:[A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.bin\z~D', $path) !== 1) {
            return false;
        }

        // Preserve ordinary vendor query parameters, but reject malformed or
        // encoded control/markup characters after URL decoding.
        if (array_key_exists('query', $parts)) {
            $query = (string) $parts['query'];
            if (preg_match('#\A[A-Za-z0-9._~!$&()*+,;=:@/?%-]*\z#D', $query) !== 1
                || preg_match('/%(?![A-Fa-f0-9]{2})/', $query)
                || preg_match('~[\x00-\x20\x7F<>\"\'\\\\]~', rawurldecode($query)) === 1) {
                return false;
            }
        }

        return true;
    }

    // -----------------------------------------------------------------------
    // Grandstream product-page firmware scraper. Official and beta channels are
    // fetched separately so an installed beta is never mistaken for a downgrade.
    public static function scrapeFirmwareVersions(string $slug): array
    {
        $base = 'https://www.grandstream.com/support/firmware/';
        $result = [
            'official' => null,
            'beta' => null,
            'officialUrl' => null,
            'betaUrl' => null,
            'officialChecked' => false,
            'betaChecked' => false,
            // A stable-version check is authoritative only if the official channel
            // was retrieved and a firmware version was actually parsed.
            'sourceChecked' => false,
        ];

        foreach (['official' => 'official-firmware', 'beta' => 'beta-firmware'] as $channel => $suffix) {
            $html = self::curlGet($base . $slug . '-' . $suffix);
            if ($html === false) {
                continue;
            }
            $result[$channel . 'Checked'] = true;
            $version = self::extractFirmwareVersionFromHtml($html);
            if ($version !== null) {
                $result[$channel] = $version;
            }
            if (preg_match('/href=["\']([^"\']+\.bin(?:\?[^"\']*)?)["\']/i', $html, $um)) {
                $url = html_entity_decode($um[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (str_starts_with($url, '//')) {
                    $url = 'https:' . $url;
                } elseif (!preg_match('~^https?://~i', $url)) {
                    // Do not guess the host for relative links from the vendor page.
                    $url = '';
                }
                if (self::isValidScrapedFirmwareUrl($url)) {
                    $result[$channel . 'Url'] = $url;
                }
            }
        }
        $result['sourceChecked'] = $result['officialChecked'] && $result['official'] !== null;

        return $result;
    }

    private const FIRMWARE_CATALOG_CACHE_KEY = 'gdmsintegration.grandstream_firmware_catalog.v1';
    private const FIRMWARE_CATALOG_CACHE_TTL = 600;

    /**
     * Retrieve the official Grandstream firmware catalogue through GLPI's shared cache.
     *
     * Failed or incomplete upstream responses are returned to the caller but are
     * never persisted in the shared cache.
     *
     * @return array{ok: bool, models: array<string, array{official: ?string, beta: ?string, modelLabel: string}>, error: ?string}
     */
    public static function scrapeFirmwareCatalog(): array
    {
        /** @var array{ok: bool, models: array<string, array{official: ?string, beta: ?string, modelLabel: string}>, error: ?string}|null $requestResult */
        static $requestResult = null;
        if ($requestResult !== null) {
            return $requestResult;
        }

        global $GLPI_CACHE;
        $cache = is_object($GLPI_CACHE ?? null) ? $GLPI_CACHE : null;
        $requestResult = self::getFirmwareCatalogUsingCache(
            static function (): array {
                $html = self::curlGet('https://www.grandstream.com/support/firmware');
                if ($html === false) {
                    return [
                        'ok' => false,
                        'models' => [],
                        'error' => __('Grandstream firmware catalog could not be retrieved', 'gdmsintegration'),
                    ];
                }

                return self::parseFirmwareCatalogHtml($html);
            },
            $cache,
            self::FIRMWARE_CATALOG_CACHE_TTL,
        );

        return $requestResult;
    }

    /**
     * @param callable(): array{ok: bool, models: array<string, array{official: ?string, beta: ?string, modelLabel: string}>, error: ?string} $fetcher
     * @return array{ok: bool, models: array<string, array{official: ?string, beta: ?string, modelLabel: string}>, error: ?string}
     */
    private static function getFirmwareCatalogUsingCache(callable $fetcher, ?object $cache, int $ttl): array
    {
        if ($cache !== null && method_exists($cache, 'get')) {
            try {
                $cached = $cache->get(self::FIRMWARE_CATALOG_CACHE_KEY);
                if (self::isValidFirmwareCatalogResult($cached)) {
                    return $cached;
                }
            } catch (\Throwable $e) {
                // Cache failures must not prevent a live catalogue request.
            }
        }

        $catalog = $fetcher();
        if (self::isValidFirmwareCatalogResult($catalog) && $cache !== null && method_exists($cache, 'set')) {
            try {
                $cache->set(self::FIRMWARE_CATALOG_CACHE_KEY, $catalog, max(60, $ttl));
            } catch (\Throwable $e) {
                // The source response remains usable when shared caching is unavailable.
            }
        }

        return $catalog;
    }

    /**
     * Validate the complete cache shape before accepting it as a firmware catalogue.
     *
     * @phpstan-assert-if-true array{ok: true, models: array<string, array{official: ?string, beta: ?string, modelLabel: string}>, error: ?string} $catalog
     * @psalm-assert-if-true array{ok: true, models: array<string, array{official: ?string, beta: ?string, modelLabel: string}>, error: ?string} $catalog
     */
    private static function isValidFirmwareCatalogResult(mixed $catalog): bool
    {
        if (
            !is_array($catalog)
            || ($catalog['ok'] ?? false) !== true
            || !isset($catalog['models'])
            || !is_array($catalog['models'])
            || !array_key_exists('error', $catalog)
            || ($catalog['error'] !== null && !is_string($catalog['error']))
        ) {
            return false;
        }

        foreach ($catalog['models'] as $modelKey => $model) {
            if (
                !is_string($modelKey)
                || !is_array($model)
                || !array_key_exists('official', $model)
                || ($model['official'] !== null && !is_string($model['official']))
                || !array_key_exists('beta', $model)
                || ($model['beta'] !== null && !is_string($model['beta']))
                || !isset($model['modelLabel'])
                || !is_string($model['modelLabel'])
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Parse a saved catalog response; separated for deterministic regression tests.
     *
     * @return array{ok: bool, models: array<string, array{official: ?string, beta: ?string, modelLabel: string}>, error: ?string}
     */
    public static function parseFirmwareCatalogHtml(string $html): array
    {
        $models = [];
        if (!preg_match_all('/<table\b[^>]*>(.*?)<\/table>/is', $html, $tables)) {
            return ['ok' => false, 'models' => [], 'error' => __('Grandstream firmware catalog has no readable tables', 'gdmsintegration')];
        }

        foreach ($tables[1] as $tableHtml) {
            if (!preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/is', $tableHtml, $rows)) {
                continue;
            }
            $columns = null;
            foreach ($rows[1] as $rowHtml) {
                if (!preg_match_all('/<(?:th|td)\b[^>]*>(.*?)<\/(?:th|td)>/is', $rowHtml, $cells)) {
                    continue;
                }
                $cellHtml = $cells[1];
                $cellText = array_map([self::class, 'firmwareHtmlText'], $cellHtml);
                if ($cellText === []) {
                    continue;
                }

                $header = [];
                foreach ($cellText as $idx => $value) {
                    $label = strtolower(trim(preg_replace('/\s+/', ' ', $value) ?? $value));
                    if ($label === 'model') {
                        $header['model'] = $idx;
                    }
                    if (str_contains($label, 'general firmware')) {
                        $header['official'] = $idx;
                    }
                    if (str_contains($label, 'beta firmware')) {
                        $header['beta'] = $idx;
                    }
                }
                if (isset($header['model'], $header['official'])) {
                    $columns = $header;
                    continue;
                }
                if ($columns === null
                    || !array_key_exists($columns['model'], $cellText)
                    || !array_key_exists($columns['official'], $cellText)) {
                    continue;
                }

                $modelLabel = trim($cellText[$columns['model']]);
                $official = self::firstFirmwareVersion($cellText[$columns['official']]);
                $betaText = isset($columns['beta']) && array_key_exists($columns['beta'], $cellText)
                    ? $cellText[$columns['beta']]
                    : '';
                $beta = self::firstFirmwareVersion($betaText);
                if ($modelLabel === '' || ($official === null && $beta === null)) {
                    continue;
                }

                foreach (self::firmwareCatalogModelAliases($modelLabel) as $modelKey) {
                    $models[$modelKey] = [
                        'official' => $official,
                        'beta' => $beta,
                        'modelLabel' => $modelLabel,
                    ];
                }
            }
        }

        if ($models === []) {
            return ['ok' => false, 'models' => [], 'error' => __('Grandstream firmware catalog was retrieved but no model/version rows could be parsed', 'gdmsintegration')];
        }

        return ['ok' => true, 'models' => $models, 'error' => null];
    }

    /** Find the most specific catalog row for a device model. */
    public static function findFirmwareCatalogEntry(array $catalog, string $model): ?array
    {
        if (empty($catalog['ok']) || !is_array($catalog['models'] ?? null)) {
            return null;
        }
        $normalized = strtoupper(preg_replace('/[^A-Z0-9]/', '', trim($model)) ?? '');
        if ($normalized === '') {
            return null;
        }
        if (isset($catalog['models'][$normalized])) {
            return $catalog['models'][$normalized];
        }

        // A model explicitly marked V2/V3 must not fall back to its older hardware
        // family row (e.g. HT801V2 must not be compared with HT801 firmware).
        if (preg_match('/V[23]$/', $normalized)) {
            return null;
        }

        $bestKey = '';
        foreach (array_keys($catalog['models']) as $key) {
            if ($key !== '' && str_starts_with($normalized, $key) && strlen($key) > strlen($bestKey)) {
                $bestKey = $key;
            }
        }
        return $bestKey !== '' ? $catalog['models'][$bestKey] : null;
    }

    private static function firmwareCatalogModelAliases(string $modelLabel): array
    {
        $aliases = [];
        $prefixes = '(?:GWN|GSS|GRP|HT|GAC|GSC|UCM|GCC|GXP|GXV|GXW|WP|DP|GHP|GDS|GBX)';
        $parts = preg_split('/(?=' . $prefixes . '[A-Z]*[0-9])/i', $modelLabel) ?: [];
        foreach ($parts as $part) {
            if (!preg_match('/^(' . $prefixes . '[A-Z]*[0-9]+[A-Z0-9]*)(?:\s+V[23])?/i', trim($part), $match)) {
                continue;
            }
            $baseText = $match[1];
            if (preg_match('/^' . $prefixes . '[A-Z]*[0-9]+[A-Z0-9]*\s+(V[23])/i', trim($part), $hardwareRevision)) {
                $baseText .= $hardwareRevision[1];
            }
            $base = strtoupper(preg_replace('/[^A-Z0-9]/', '', $baseText) ?? '');
            if ($base !== '') {
                $aliases[$base] = true;
            }

            // Compact forms such as GWN7001/7002/7003 omit the family prefix from
            // subsequent models. Expand numeric slash-siblings, never P/G/W variants.
            $tail = preg_replace('/^' . preg_quote($match[1], '/') . '/i', '', trim($part)) ?? '';
            if (preg_match('/^([A-Z]+)[0-9]/i', $match[1], $family) && preg_match_all('/\/\s*([0-9]+[A-Z0-9]*)/', $tail, $siblings)) {
                foreach ($siblings[1] as $sibling) {
                    $key = strtoupper($family[1] . $sibling);
                    if ($key !== '') {
                        $aliases[$key] = true;
                    }
                }
            }
        }
        return array_keys($aliases);
    }

    private static function firmwareHtmlText(string $html): string
    {
        $html = preg_replace('/<(script|style|noscript)\b[^>]*>.*?<\/\1>/is', ' ', $html) ?? $html;
        $html = preg_replace('/<\s*br\s*\/?\s*>/i', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
    }

    private static function firstFirmwareVersion(string $text): ?string
    {
        return preg_match('/(?<![0-9])([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)(?![0-9])/', $text, $match)
            ? $match[1]
            : null;
    }

    private static function extractFirmwareVersionFromHtml(string $html): ?string
    {
        $text = self::firmwareHtmlText($html);
        return self::firstFirmwareVersion($text);
    }

    // Simple GET-only curl helper for public pages (no auth required)
    private static function curlGet(string $url, int $timeout = 8): string|false
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; GDMSintegration/1.0)',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body !== false && $code === 200) ? $body : false;
    }


    public static function testConnections(array $config): array
    {
        $result = ['gwn' => null, 'gdms' => null];

        // Test GWN
        if (!empty($config['gwn_client_id']) && !empty($config['gwn_client_secret'])) {
            $tok = self::gwnGetToken($config);
            $result['gwn'] = ($tok !== false) ? true : 'Token request failed — check API ID and Secret Key';
        }

        // Test GDMS
        if (!empty($config['client_id']) && !empty($config['client_secret'])
            && !empty($config['username']) && !empty($config['password'])) {
            $tok = self::gdmsGetToken($config);
            if ($tok === false) {
                $result['gdms'] = 'Token request failed — check username, password, API ID and Secret Key';
            } else {
                $result['gdms'] = true;
            }
        }

        return $result;
    }
}
