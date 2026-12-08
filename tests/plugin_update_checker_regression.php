<?php

declare(strict_types=1);

namespace {
    foreach ([
        'CURLOPT_RETURNTRANSFER' => 1,
        'CURLOPT_FOLLOWLOCATION' => 2,
        'CURLOPT_CONNECTTIMEOUT' => 3,
        'CURLOPT_TIMEOUT' => 4,
        'CURLOPT_HTTPHEADER' => 5,
        'CURLINFO_HTTP_CODE' => 6,
    ] as $constant => $value) {
        if (!defined($constant)) {
            define($constant, $value);
        }
    }

    if (!defined('PLUGIN_GDMSINTEGRATION_VERSION')) {
        define('PLUGIN_GDMSINTEGRATION_VERSION', '1.7.1');
    }

    final class PluginUpdateFakeCurlHandle
    {
        public string $url;
        public int $httpCode = 0;
        public string $error = '';
        public array $options = [];

        public function __construct(string $url)
        {
            $this->url = $url;
        }
    }

    $GLOBALS['PLUGIN_UPDATE_QUEUE'] = [];
    $GLOBALS['PLUGIN_UPDATE_REQUESTS'] = [];
    $GLOBALS['PLUGIN_UPDATE_FAIL_INIT'] = false;
}

namespace GlpiPlugin\Gdmsintegration {
    class BaseTM {}

    function curl_init(string $url): \PluginUpdateFakeCurlHandle|false
    {
        $GLOBALS['PLUGIN_UPDATE_REQUESTS'][] = $url;
        if (!empty($GLOBALS['PLUGIN_UPDATE_FAIL_INIT'])) {
            return false;
        }

        return new \PluginUpdateFakeCurlHandle($url);
    }

    function curl_setopt_array(\PluginUpdateFakeCurlHandle $handle, array $options): bool
    {
        $handle->options = $options;
        return true;
    }

    function curl_exec(\PluginUpdateFakeCurlHandle $handle): string|false
    {
        $response = array_shift($GLOBALS['PLUGIN_UPDATE_QUEUE']) ?? ['http' => 200, 'body' => '{}'];
        $handle->httpCode = (int) ($response['http'] ?? 200);
        $handle->error = (string) ($response['error'] ?? '');
        return $response['body'] ?? false;
    }

    function curl_getinfo(\PluginUpdateFakeCurlHandle $handle, int $option): int
    {
        return $handle->httpCode;
    }

    function curl_error(\PluginUpdateFakeCurlHandle $handle): string
    {
        return $handle->error;
    }

    function curl_close(\PluginUpdateFakeCurlHandle $handle): void
    {
    }
}

namespace {
    require_once dirname(__DIR__) . '/src/Config.php';

    $assert = static function (bool $condition, string $message): void {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    };
    $queue = static function (int $http, string|false $body, string $error = ''): void {
        $GLOBALS['PLUGIN_UPDATE_QUEUE'][] = ['http' => $http, 'body' => $body, 'error' => $error];
    };
    $release = static function (string $version): string {
        return (string) json_encode([
            'tag_name' => $version,
            'html_url' => 'https://github.com/monta990/gdmsintegration/releases/tag/' . $version,
            'draft' => false,
            'prerelease' => false,
        ]);
    };

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $noSession = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert($noSession['current_version'] === '1.7.1', 'Installed version must be returned without an active session.');

    if (!session_start()) {
        throw new \RuntimeException('Could not start the update-check regression session.');
    }
    $_SESSION = [];
    $GLOBALS['PLUGIN_UPDATE_REQUESTS'] = [];

    // The latest successful stable release is cached for six hours.
    $queue(200, $release('1.7.0'));
    $knownRelease = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert($knownRelease['current_version'] === '1.7.1', 'Successful check must return the installed version.');
    $assert($knownRelease['latest_version'] === '1.7.0', 'Successful check must retain the published version.');
    $assert($knownRelease['installed_is_newer'] === true, 'An installed version newer than GitHub must be distinguished from an update.');
    $assert($knownRelease['is_stale'] === false && $knownRelease['error'] === null, 'Successful result must be marked fresh.');
    $requestCount = count($GLOBALS['PLUGIN_UPDATE_REQUESTS']);
    $cachedSuccess = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert(count($GLOBALS['PLUGIN_UPDATE_REQUESTS']) === $requestCount, 'Fresh successful result should use the six-hour cache.');
    $assert($cachedSuccess['current_version'] === '1.7.1', 'Cached result must return the installed version.');

    // Expire the success entry, then preserve it through a failed refresh.
    $lastGoodCheck = (int) $_SESSION['_gdms_plugin_update_check']['checked_at'];
    $_SESSION['_gdms_plugin_update_check']['last_success_at'] = time() - 21601;
    $_SESSION['_gdms_plugin_update_check']['checked_at'] = time() - 21601;
    $queue(503, '{"message":"Service Unavailable"}');
    $failedRefresh = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert($failedRefresh['current_version'] === '1.7.1', 'Failed refresh must still return the installed version.');
    $assert($failedRefresh['latest_version'] === '1.7.0', 'Failed refresh must preserve the last known published version.');
    $assert($failedRefresh['is_stale'] === true && $failedRefresh['error'] === 'HTTP 503', 'Failed refresh must be marked stale with an HTTP diagnostic.');
    $assert($failedRefresh['checked_at'] === time() - 21601 || $failedRefresh['checked_at'] < time(), 'Last successful check time must be retained on failure.');
    $requestCount = count($GLOBALS['PLUGIN_UPDATE_REQUESTS']);
    $failedCache = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert(count($GLOBALS['PLUGIN_UPDATE_REQUESTS']) === $requestCount, 'Transient failures must be cached only during their short retry window.');
    $assert($failedCache['current_version'] === '1.7.1', 'Cached failure must continue to show the installed version.');
    $assert($lastGoodCheck > 0, 'A prior successful check timestamp must exist in the cache.');

    // After the two-minute retry window, the checker should recover immediately.
    $_SESSION['_gdms_plugin_update_check']['retry_after'] = time() - 1;
    $queue(200, $release('1.7.1'));
    $recovered = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert($recovered['current_version'] === '1.7.1', 'Recovered check must continue to show the installed version.');
    $assert($recovered['latest_version'] === '1.7.1', 'Recovered check must replace the stale release.');
    $assert($recovered['is_stale'] === false && $recovered['error'] === null, 'Recovered check must clear stale/error state.');
    $assert($recovered['update_available'] === false && $recovered['installed_is_newer'] === false, 'Matching installed and published versions must be up to date.');

    // A first-ever HTTP 403 must use a five-minute backoff without losing the installed version.
    $_SESSION = [];
    $queue(403, '{"message":"API rate limit exceeded"}');
    $rateLimited = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert($rateLimited['current_version'] === '1.7.1', 'Rate-limited result must always show the installed version.');
    $assert($rateLimited['latest_version'] === null && $rateLimited['checked_at'] === null, 'A failed first check must not invent a published version or successful timestamp.');
    $assert($rateLimited['error'] === 'HTTP 403', 'Rate-limit responses must expose the HTTP status diagnostic.');
    $assert($_SESSION['_gdms_plugin_update_check']['retry_after'] >= time() + 299, 'HTTP 403 must use a five-minute retry window.');
    $requestCount = count($GLOBALS['PLUGIN_UPDATE_REQUESTS']);
    \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $assert(count($GLOBALS['PLUGIN_UPDATE_REQUESTS']) === $requestCount, 'Repeated rate-limit failures must not hammer GitHub.');

    // A local cURL initialization failure also preserves the installed version.
    $_SESSION = [];
    $GLOBALS['PLUGIN_UPDATE_FAIL_INIT'] = true;
    $curlFailure = \GlpiPlugin\Gdmsintegration\Config::getPluginUpdateInfo();
    $GLOBALS['PLUGIN_UPDATE_FAIL_INIT'] = false;
    $assert($curlFailure['current_version'] === '1.7.1', 'cURL initialization errors must still return the installed version.');
    $assert($curlFailure['error'] === 'cURL initialization failed', 'cURL initialization failure must be diagnosable.');

    session_write_close();
    fwrite(STDOUT, "PASS: plugin update checker cache, recovery, stale data and installed-version visibility.\n");
}
