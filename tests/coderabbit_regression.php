<?php

declare(strict_types=1);

namespace {
    foreach ([
        'CURLOPT_CONNECTTIMEOUT_MS' => 12,
        'CURLOPT_TIMEOUT_MS' => 13,
        'CURLOPT_RETURNTRANSFER' => 1,
        'CURLOPT_CONNECTTIMEOUT' => 2,
        'CURLOPT_TIMEOUT' => 3,
        'CURLOPT_HTTPHEADER' => 4,
        'CURLOPT_SSL_VERIFYPEER' => 5,
        'CURLOPT_SSL_VERIFYHOST' => 6,
        'CURLOPT_HEADER' => 7,
        'CURLOPT_POST' => 8,
        'CURLOPT_POSTFIELDS' => 9,
        'CURLINFO_HTTP_CODE' => 10,
        'CURLINFO_HEADER_SIZE' => 11,
        'CURLM_OK' => 0,
        'CURLM_BAD_HANDLE' => 1,
        'CURLMSG_DONE' => 1,
        'CURLE_OK' => 0,
        'CURLE_PARTIAL_FILE' => 18,
    ] as $constant => $value) {
        if (!defined($constant)) {
            define($constant, $value);
        }
    }

    if (!defined('GLPI_VERSION')) {
        define('GLPI_VERSION', '11.0.0');
    }

    final class CodeRabbitFakeCurlHandle
    {
        public string $url;
        /** @var array<int, mixed> */
        public array $options = [];
        public int $httpCode = 0;
        public int $headerSize = 0;
        public string $error = '';
        public string $responseContent = '';

        public function __construct(string $url)
        {
            $this->url = $url;
        }
    }

    final class CodeRabbitFakeCurlMulti
    {
        /** @var list<array{msg:int,result:int,handle:CodeRabbitFakeCurlHandle}> */
        public array $messages = [];
        /** @var list<CodeRabbitFakeCurlHandle> */
        public array $handles = [];
    }

    if (!function_exists('curl_multi_init')) {
        function curl_multi_init(): CodeRabbitFakeCurlMulti
        {
            return \GlpiPlugin\Gdmsintegration\curl_multi_init();
        }
    }

    final class CodeRabbitFakeDb
    {
        /** @var array<string, array<string, mixed>> */
        public array $rows = [];
        /** @var array<int, array<string, mixed>> */
        public array $entityConfigRows = [];
        /** @var array<string, bool> */
        public array $tables = [];
        /** @var array<string, array<string, bool>> */
        public array $fields = [];
        /** @var array<int, int> Request call numbers that should throw. */
        public array $throwRequestCalls = [];
        public int $requestCalls = 0;
        public bool $failInserts = false;
        /** @var array<int, array{table:string, values:array<string, mixed>, where:array<string, mixed>}> */
        public array $updates = [];
        public int $writes = 0;
        public int $affectedRowsCount = 0;
        public int $transactionCommits = 0;
        public int $transactionRollbacks = 0;
        /** @var list<array{rows:array, entityConfigRows:array}> */
        private array $transactionSnapshots = [];

        public function reset(): void
        {
            $this->rows = [];
            $this->entityConfigRows = [];
            $this->requestCalls = 0;
            $this->throwRequestCalls = [];
            $this->failInserts = false;
            $this->updates = [];
            $this->writes = 0;
            $this->affectedRowsCount = 0;
            $this->transactionCommits = 0;
            $this->transactionRollbacks = 0;
            $this->transactionSnapshots = [];
        }

        public function beginTransaction(): void
        {
            $this->transactionSnapshots[] = [
                'rows' => $this->rows,
                'entityConfigRows' => $this->entityConfigRows,
            ];
        }

        public function commit(): void
        {
            if ($this->transactionSnapshots === []) {
                throw new RuntimeException('No fake database transaction is active.');
            }

            array_pop($this->transactionSnapshots);
            $this->transactionCommits++;
        }

        public function rollBack(): void
        {
            $snapshot = array_pop($this->transactionSnapshots);
            if (!is_array($snapshot)) {
                throw new RuntimeException('No fake database transaction is active.');
            }

            $this->rows = $snapshot['rows'];
            $this->entityConfigRows = $snapshot['entityConfigRows'];
            $this->transactionRollbacks++;
        }

        public function tableExists(string $table): bool
        {
            return $this->tables[$table] ?? false;
        }

        public function fieldExists(string $table, string $field): bool
        {
            return $this->fields[$table][$field] ?? false;
        }

        /** @return array<int, array<string, mixed>> */
        public function request(array $criteria): array
        {
            $this->requestCalls++;
            if (in_array($this->requestCalls, $this->throwRequestCalls, true)) {
                throw new \RuntimeException('Simulated database lookup failure.');
            }
            $where = $criteria['WHERE'] ?? [];
            if (($criteria['FROM'] ?? '') === 'glpi_plugin_gdmsintegration_configs'
                && isset($where['entities_id'])) {
                $entity = (int) $where['entities_id'];
                return isset($this->entityConfigRows[$entity]) ? [$this->entityConfigRows[$entity]] : [];
            }
            $name = (string) ($where['lock_name'] ?? '');
            if ($name === '') {
                return [];
            }
            return isset($this->rows[$name]) ? [$this->rows[$name]] : [];
        }

        public function insert(string $table, array $values): bool
        {
            $this->writes++;
            if ($this->failInserts) {
                throw new \RuntimeException('Simulated insert failure.');
            }
            $name = (string) ($values['lock_name'] ?? '');
            if ($name === '' || isset($this->rows[$name])) {
                return false;
            }
            $this->rows[$name] = $values + ['id' => count($this->rows) + 1];
            return true;
        }

        public function update(string $table, array $values, array $where): bool
        {
            $this->writes++;
            $this->affectedRowsCount = 0;
            $this->updates[] = ['table' => $table, 'values' => $values, 'where' => $where];
            if ($table === 'glpi_plugin_gdmsintegration_configs') {
                foreach ($this->entityConfigRows as $entity => $row) {
                    $matches = true;
                    foreach ($where as $field => $expected) {
                        if (($row[$field] ?? null) !== $expected) {
                            $matches = false;
                            break;
                        }
                    }
                    if ($matches) {
                        $updatedRow = array_merge($row, $values);
                        $this->affectedRowsCount = $updatedRow !== $row ? 1 : 0;
                        $this->entityConfigRows[$entity] = $updatedRow;
                        break;
                    }
                }
                return true;
            }
            $name = (string) ($where['lock_name'] ?? '');
            if ($name !== '' && isset($this->rows[$name])) {
                foreach ($where as $field => $expected) {
                    if (($this->rows[$name][$field] ?? null) !== $expected) {
                        return true;
                    }
                }
                $updatedRow = array_merge($this->rows[$name], $values);
                $this->affectedRowsCount = $updatedRow !== $this->rows[$name] ? 1 : 0;
                $this->rows[$name] = $updatedRow;
            }
            return true;
        }

        public function delete(string $table, array $where): bool
        {
            $this->writes++;
            $name = (string) ($where['lock_name'] ?? '');
            if ($name === '' || !isset($this->rows[$name])) {
                return false;
            }
            if (isset($where['lock_token']) && ($this->rows[$name]['lock_token'] ?? null) !== $where['lock_token']) {
                return false;
            }
            if (isset($where['acquired_at']) && is_array($where['acquired_at'])) {
                $operator = (string) ($where['acquired_at'][0] ?? '');
                $cutoff = strtotime((string) ($where['acquired_at'][1] ?? '') . ' UTC');
                $rowTime = strtotime((string) ($this->rows[$name]['acquired_at'] ?? '') . ' UTC');
                if ($operator === '<' && ($cutoff === false || $rowTime === false || $rowTime >= $cutoff)) {
                    return false;
                }
            }
            unset($this->rows[$name]);
            return true;
        }

        public function affectedRows(): int
        {
            return $this->affectedRowsCount;
        }
    }

    if (!function_exists('__')) {
        function __(string $message, ?string $domain = null): string
        {
            return $message;
        }
    }

    if (!class_exists('Toolbox')) {
        final class Toolbox
        {
            public static function logInFile(string $name, string $message): void
            {
                // Logging is intentionally swallowed in this isolated regression harness.
            }
        }
    }

    if (!class_exists('CommonDBTM')) {
        class CommonDBTM {}
    }

    $GLOBALS['DB'] = new CodeRabbitFakeDb();
    $GLOBALS['CR_CURL_QUEUE'] = [];
    $GLOBALS['CR_CURL_REQUESTS'] = [];
    $GLOBALS['CR_CURL_MULTI_ADD_FAIL'] = false;
    $GLOBALS['CR_CURL_MULTI_REVERSE_COMPLETION'] = false;
}

namespace GlpiPlugin\Gdmsintegration {
    function curl_init(string $url): \CodeRabbitFakeCurlHandle
    {
        return new \CodeRabbitFakeCurlHandle($url);
    }

    function curl_setopt_array(\CodeRabbitFakeCurlHandle $handle, array $options): bool
    {
        $handle->options = $options + $handle->options;
        return true;
    }

    function curl_setopt(\CodeRabbitFakeCurlHandle $handle, int $option, mixed $value): bool
    {
        $handle->options[$option] = $value;
        return true;
    }

    function curl_exec(\CodeRabbitFakeCurlHandle $handle): string|false
    {
        $queue = &$GLOBALS['CR_CURL_QUEUE'];
        $response = array_shift($queue) ?? ['status' => 200, 'body' => '{}'];
        $delayMs = max(0, min(3000, (int) ($response['delay_ms'] ?? 0)));
        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
        $handle->httpCode = (int) ($response['status'] ?? 0);
        $handle->error = (string) ($response['error'] ?? '');
        $GLOBALS['CR_CURL_REQUESTS'][] = [
            'url' => $handle->url,
            'postfields' => (string) ($handle->options[\CURLOPT_POSTFIELDS] ?? ''),
        ];
        if ($handle->error !== '') {
            return false;
        }
        $body = (string) ($response['body'] ?? '');
        $headers = "HTTP/1.1 {$handle->httpCode} Test\r\n";
        if (isset($response['retry_after'])) {
            $headers .= 'Retry-After: ' . (string) $response['retry_after'] . "\r\n";
        }
        $headers .= 'Content-Length: ' . strlen($body) . "\r\n\r\n";
        $handle->headerSize = strlen($headers);
        return $headers . $body;
    }

    function curl_error(\CodeRabbitFakeCurlHandle $handle): string
    {
        return $handle->error;
    }

    function curl_getinfo(\CodeRabbitFakeCurlHandle $handle, int $option = 0): int
    {
        return match ($option) {
            \CURLINFO_HTTP_CODE => $handle->httpCode,
            \CURLINFO_HEADER_SIZE => $handle->headerSize,
            default => 0,
        };
    }

    function curl_close(\CodeRabbitFakeCurlHandle $handle): void
    {
    }

    function curl_multi_init(): \CodeRabbitFakeCurlMulti
    {
        return new \CodeRabbitFakeCurlMulti();
    }

    function curl_multi_add_handle(\CodeRabbitFakeCurlMulti $multi, \CodeRabbitFakeCurlHandle $handle): int
    {
        if (!empty($GLOBALS['CR_CURL_MULTI_ADD_FAIL'])) {
            return CURLM_BAD_HANDLE;
        }
        $queue = &$GLOBALS['CR_CURL_QUEUE'];
        $response = array_shift($queue) ?? ['status' => 200, 'body' => '{}'];
        $handle->httpCode = (int) ($response['status'] ?? 0);
        $handle->error = (string) ($response['error'] ?? '');
        $GLOBALS['CR_CURL_REQUESTS'][] = [
            'url' => $handle->url,
            'postfields' => (string) ($handle->options[\CURLOPT_POSTFIELDS] ?? ''),
        ];
        $body = (string) ($response['body'] ?? '');
        $headers = "HTTP/1.1 {$handle->httpCode} Test\r\n";
        if (isset($response['retry_after'])) {
            $headers .= 'Retry-After: ' . (string) $response['retry_after'] . "\r\n";
        }
        $headers .= 'Content-Length: ' . strlen($body) . "\r\n\r\n";
        $handle->headerSize = strlen($headers);
        $handle->responseContent = $handle->error === '' ? $headers . $body : '';
        $multi->handles[] = $handle;
        $multi->messages[] = [
            'msg' => CURLMSG_DONE,
            'result' => (int) ($response['curl_result'] ?? CURLE_OK),
            'handle' => $handle,
        ];
        return CURLM_OK;
    }

    function curl_multi_exec(\CodeRabbitFakeCurlMulti $multi, int &$stillRunning): int
    {
        $stillRunning = 0;
        if (!empty($GLOBALS['CR_CURL_MULTI_REVERSE_COMPLETION'])) {
            $multi->messages = array_reverse($multi->messages);
            $GLOBALS['CR_CURL_MULTI_REVERSE_COMPLETION'] = false;
        }
        return CURLM_OK;
    }

    function curl_multi_select(\CodeRabbitFakeCurlMulti $multi, float $timeout = 1.0): int
    {
        return 1;
    }

    function curl_multi_info_read(\CodeRabbitFakeCurlMulti $multi): array|false
    {
        return array_shift($multi->messages) ?? false;
    }

    function curl_multi_getcontent(\CodeRabbitFakeCurlHandle $handle): string|false
    {
        return $handle->responseContent;
    }

    function curl_multi_remove_handle(\CodeRabbitFakeCurlMulti $multi, \CodeRabbitFakeCurlHandle $handle): int
    {
        return CURLM_OK;
    }

    function curl_multi_close(\CodeRabbitFakeCurlMulti $multi): void
    {
    }
}

namespace GlpiPlugin\Gdmsintegration {
    if (!class_exists(BaseTM::class)) {
        abstract class BaseTM {}
    }
}

namespace {
    use GlpiPlugin\Gdmsintegration\API;
    use GlpiPlugin\Gdmsintegration\Config;
    use GlpiPlugin\Gdmsintegration\Device;
    use GlpiPlugin\Gdmsintegration\Service\DashboardService;
    use GlpiPlugin\Gdmsintegration\Service\FirmwareService;
    use GlpiPlugin\Gdmsintegration\Service\PbxAssociationResolver;
    use GlpiPlugin\Gdmsintegration\Utils;

    require_once __DIR__ . '/../src/Utils.php';
    require_once __DIR__ . '/../src/Config.php';
    require_once __DIR__ . '/../src/Service/PbxAssociationResolver.php';
    require_once __DIR__ . '/../src/API.php';
    require_once __DIR__ . '/../src/Device.php';
    require_once __DIR__ . '/../src/Service/DashboardService.php';
    require_once __DIR__ . '/../src/Service/FirmwareService.php';
    require_once __DIR__ . '/../setup.php';

    /** @var CodeRabbitFakeDb $DB */
    $DB = $GLOBALS['DB'];
    $checks = 0;
    $expect = static function (bool $condition, string $message) use (&$checks): void {
        $checks++;
        if (!$condition) {
            throw new RuntimeException($message);
        }
    };

    final class CodeRabbitConfigPersistenceHarness extends Config
    {
        /** @var array<string, mixed> */
        public array $stored = [];
        /** @var array<string, mixed> */
        public array $concurrentUpdate = [];
        /** @var array<string, mixed> */
        public array $lastUpdate = [];

        public function find(array $criteria = []): array
        {
            if ($this->stored === []) {
                return [];
            }

            // Return the row this request read, then simulate a competing
            // administrator committing before our save transaction begins.
            $loadedRow = $this->stored;
            if ($this->concurrentUpdate !== []) {
                $this->stored = array_merge($this->stored, $this->concurrentUpdate);
                $GLOBALS['DB']->entityConfigRows[17] = $this->stored;
                $this->concurrentUpdate = [];
            }

            return [(int) ($loadedRow['id'] ?? 1) => $loadedRow];
        }

        public function update(array $input): bool
        {
            $this->lastUpdate = $input;
            $currentRow = $GLOBALS['DB']->entityConfigRows[17] ?? $this->stored;
            $this->stored = array_merge($currentRow, $input);
            $GLOBALS['DB']->entityConfigRows[17] = $this->stored;
            return true;
        }

        public function add(array $input): bool
        {
            $this->lastUpdate = $input;
            $this->stored = $input + ['id' => 1];
            $GLOBALS['DB']->entityConfigRows[(int) ($input['entities_id'] ?? 17)] = $this->stored;
            return true;
        }
    }


    $invokePrivate = static function (string $class, string $method, array $arguments = []): mixed {
        $reflection = new ReflectionMethod($class, $method);
        return $reflection->invokeArgs(null, $arguments);
    };

    $resetApiCooldown = static function (): void {
        $property = new ReflectionProperty(API::class, 'gdmsLocalCooldownUntil');
        $property->setValue(null, 0);
    };

    $queueCurl = static function (array $responses): void {
        $GLOBALS['CR_CURL_QUEUE'] = $responses;
        $GLOBALS['CR_CURL_REQUESTS'] = [];
    };

    $expect($invokePrivate(API::class, 'gdmsResponseRetCode', [['retCode' => 0]]) === 0, 'A valid numeric zero retCode must be accepted.');
    $expect($invokePrivate(API::class, 'gdmsResponseRetCode', [[]]) === 0, 'Legacy successful responses may omit retCode.');
    $expect($invokePrivate(API::class, 'gdmsResponseRetCode', [['retCode' => '0']]) === 0, 'A numeric string zero retCode must be accepted.');
    $expect($invokePrivate(API::class, 'gdmsResponseRetCode', [['retCode' => null]]) === null, 'A present null retCode must be rejected rather than coerced to zero.');
    $expect($invokePrivate(API::class, 'gdmsResponseRetCode', [['retCode' => false]]) === null, 'A boolean retCode must be rejected.');

    // Multi-cURL accepts only completed CURLE_OK responses and preserves siblings.
    $multiRequest = static function (string $mac, string $kind): array {
        return [
            'mac' => $mac,
            'kind' => $kind,
            'endpoint' => 'device/account/' . $kind,
            'url' => 'https://www.gdms.cloud/oapi/v1.0.0/device/account/' . $kind,
            'body' => json_encode(['mac' => $mac], JSON_UNESCAPED_SLASHES) ?: '{}',
        ];
    };
    $multiMethod = new ReflectionMethod(API::class, 'executeGdmsSipRequestGroup');
    $GLOBALS['CR_CURL_MULTI_ADD_FAIL'] = false;
    $GLOBALS['CR_CURL_MULTI_REVERSE_COMPLETION'] = true;
    $queueCurl([
        ['status' => 200, 'body' => '{"retCode":0,"data":{"sipAccountInfoList":[]}}', 'curl_result' => CURLE_PARTIAL_FILE],
        ['status' => 200, 'body' => '{"retCode":0,"data":{"sipAccountInfoList":[]}}', 'curl_result' => CURLE_OK],
    ]);
    $multiResult = $multiMethod->invoke(null, [
        'AA:BB:CC:DD:EE:01|info' => $multiRequest('AA:BB:CC:DD:EE:01', 'info'),
        'AA:BB:CC:DD:EE:02|info' => $multiRequest('AA:BB:CC:DD:EE:02', 'info'),
    ], microtime(true) + 4.0);
    $expect(($multiResult['results']['AA:BB:CC:DD:EE:01|info']['ok'] ?? true) === false, 'A partial cURL transfer must not be accepted even when its buffered body contains valid JSON.');
    $expect(($multiResult['results']['AA:BB:CC:DD:EE:02|info']['ok'] ?? false) === true, 'A completed successful sibling request must remain accepted when another endpoint is partial.');
    $expect($multiResult['dispatched_macs'] === ['AA:BB:CC:DD:EE:01', 'AA:BB:CC:DD:EE:02'], 'The dispatch cursor must follow handle submission order even when cURL completions arrive out of order.');

    $GLOBALS['CR_CURL_MULTI_ADD_FAIL'] = true;
    $queueCurl([]);
    $notDispatched = $multiMethod->invoke(null, [
        'AA:BB:CC:DD:EE:03|info' => $multiRequest('AA:BB:CC:DD:EE:03', 'info'),
    ], microtime(true) + 4.0);
    $expect($notDispatched['dispatched_macs'] === [] && $notDispatched['results'] === [], 'A handle rejected by curl_multi_add_handle must not be considered dispatched or snapshotted.');
    $GLOBALS['CR_CURL_MULTI_ADD_FAIL'] = false;

    $oauthConfig = [
        'entities_id' => 0,
        'gdms_region' => 'us',
        'username' => 'test-user',
        'password' => 'test-password',
        'client_id' => 'test-client',
        'client_secret' => 'test-secret',
        'gdms_refresh_token' => 'refresh-token',
    ];

    // GLPI 11 and 12 call check_config before marking a plugin active. The
    // check must be read-only and reject an incomplete schema.
    $configTable = Config::getTable();
    $deviceTable = Device::getTable();
    $locksTable = 'glpi_plugin_gdmsintegration_locks';
    $DB->tables = [$configTable => true, $deviceTable => true, $locksTable => true];
    $DB->fields = [
        $configTable => [
            'sip_refresh_cursor_mac' => false,
            'show_topology' => true,
            'show_alerts' => true,
        ],
        $deviceTable => [
            'sip_accounts_json' => true,
            'sip_accounts_checked_at' => true,
            'sip_server' => true,
            'pbx_mac' => true,
        ],
    ];
    $writesBefore = $DB->writes;
    $expect(plugin_gdmsintegration_check_config() === false, 'Plugin activation must be blocked when the new refresh-cursor column is missing.');
    $expect($DB->writes === $writesBefore, 'The activation schema check must not mutate the database.');
    $DB->fields[$configTable]['sip_refresh_cursor_mac'] = true;
    $DB->fields[$configTable]['show_topology'] = false;
    $expect(plugin_gdmsintegration_check_config() === false, 'Plugin activation must be blocked when the network-topology preference column is missing.');
    $DB->fields[$configTable]['show_topology'] = true;
    $DB->fields[$configTable]['show_alerts'] = false;
    $expect(plugin_gdmsintegration_check_config() === false, 'Plugin activation must be blocked when the cloud-alert preference column is missing.');
    $DB->fields[$configTable]['show_alerts'] = true;
    $DB->tables[$locksTable] = false;
    $expect(plugin_gdmsintegration_check_config() === false, 'Plugin activation must be blocked when the locks table is missing.');
    $DB->tables[$locksTable] = true;
    $expect(plugin_gdmsintegration_check_config() === true, 'Plugin activation must proceed when the required SIP columns and locks table are present.');

    $DB->reset();
    $batchConfig = [
        'entities_id' => 7,
        'gdms_region' => 'us',
        'access_token' => 'batch-token',
        'client_id' => 'batch-client',
        'client_secret' => 'batch-secret',
        'sip_refresh_cursor_mac' => '',
    ];
    $DB->entityConfigRows[7] = ['entities_id' => 7, 'sip_refresh_cursor_mac' => '', 'sip_accounts_checked_at' => '2026-01-01 00:00:00'];
    $resetApiCooldown();
    $GLOBALS['CR_CURL_MULTI_ADD_FAIL'] = false;
    $queueCurl([
        ['status' => 200, 'body' => '{"retCode":0,"data":{"sipAccountInfoList":[]}}'],
        ['status' => 200, 'body' => '{"retCode":0,"data":{"sipAccountStatusList":[]}}'],
        ['status' => 200, 'body' => '{"retCode":0,"data":{"sipAccountInfoList":[]}}'],
        ['status' => 200, 'body' => '{"retCode":0,"data":{"sipAccountStatusList":[]}}'],
    ]);
    $batchSnapshots = API::gdmsGetDeviceSipSnapshots($batchConfig, ['AA:BB:CC:DD:EE:01', 'AA:BB:CC:DD:EE:02'], 4);
    $expect(count($batchSnapshots) === 2, 'Both phones in the dispatched SIP batch must produce snapshots.');
    $expect(($DB->entityConfigRows[7]['sip_refresh_cursor_mac'] ?? '') === 'AA:BB:CC:DD:EE:02', 'The next sync cursor must be read back as the last MAC actually dispatched in the batch.');
    $expect(($DB->entityConfigRows[7]['sip_accounts_checked_at'] ?? '') === '2026-01-01 00:00:00', 'Cursor advancement must not change the snapshot complete-check timestamp.');

    $DB->fields[$deviceTable]['sip_accounts_checked_at'] = false;
    $expect(plugin_gdmsintegration_check_config() === false, 'Plugin activation must also reject a missing SIP snapshot timestamp column.');
    $DB->fields[$deviceTable]['sip_accounts_checked_at'] = true;
    $DB->fields[$deviceTable]['sip_server'] = false;
    $expect(plugin_gdmsintegration_check_config() === false, 'Plugin activation must reject a missing sip_server column used by state writes.');
    $DB->fields[$deviceTable]['sip_server'] = true;
    $DB->fields[$deviceTable]['pbx_mac'] = false;
    $expect(plugin_gdmsintegration_check_config() === false, 'Plugin activation must reject a missing pbx_mac column used by SIP refreshes.');
    $DB->fields[$deviceTable]['pbx_mac'] = true;
    $expect(plugin_gdmsintegration_check_config() === true, 'Plugin activation must proceed when every state and SIP column is present.');

    // HTTP 429 must activate the request-local cooldown before DB persistence.
    // Even when the shared lock insert fails, no password grant may follow.
    $DB->reset();
    $DB->failInserts = true;
    $resetApiCooldown();
    $queueCurl([['status' => 429, 'retry_after' => 45, 'body' => '{"message":"Too many requests"}']]);
    $token = API::gdmsGetToken($oauthConfig, true);
    $expect($token === false, 'An OAuth refresh rate-limit response must fail closed.');
    $expect(count($GLOBALS['CR_CURL_REQUESTS']) === 1, 'A password grant must not follow an OAuth HTTP 429.');
    $localCooldown = new ReflectionMethod(API::class, 'gdmsLocalCooldownRemaining');
    $expect($localCooldown->invoke(null) > 0, 'The local cooldown must remain active when the shared database write fails.');

    // The same protection applies to GDMS application-level quotas delivered as HTTP 200.
    $DB->reset();
    $DB->failInserts = true;
    $resetApiCooldown();
    $queueCurl([['status' => 200, 'body' => '{"message":"Too many requests from this IP"}']]);
    $token = API::gdmsGetToken($oauthConfig, true);
    $expect($token === false, 'An HTTP-200 OAuth quota message must be treated as a rate limit.');
    $expect(count($GLOBALS['CR_CURL_REQUESTS']) === 1, 'An HTTP-200 OAuth quota message must suppress the password grant.');

    // A generic msg field must not mask a quota marker in another response field.
    $DB->reset();
    $DB->failInserts = true;
    $resetApiCooldown();
    $queueCurl([['status' => 200, 'body' => '{"msg":"Request failed","message":"Too many requests from this IP"}']]);
    $token = API::gdmsGetToken($oauthConfig, true);
    $expect($token === false, 'A generic msg field must not mask an HTTP-200 quota marker in message.');
    $expect(count($GLOBALS['CR_CURL_REQUESTS']) === 1, 'A masked HTTP-200 quota response must still suppress password-grant fallback.');

    // A definite invalid_grant may still fall back to the password grant.
    $DB->reset();
    $resetApiCooldown();
    $queueCurl([
        ['status' => 400, 'body' => '{"error":"invalid_grant"}'],
        ['status' => 200, 'body' => '{"access_token":"password-grant-token","expires_in":3600}'],
    ]);
    $token = API::gdmsGetToken($oauthConfig, true);
    $expect(is_array($token) && ($token['access_token'] ?? '') === 'password-grant-token', 'A definite invalid refresh token must preserve password-grant fallback.');
    $expect(count($GLOBALS['CR_CURL_REQUESTS']) === 2, 'Password-grant fallback must happen exactly once after invalid_grant.');

    // A timeout or server failure is not evidence that the refresh token was rejected.
    $resetApiCooldown();
    $queueCurl([['status' => 0, 'error' => 'Operation timed out', 'body' => '']]);
    $token = API::gdmsGetToken($oauthConfig, true);
    $expect($token === false, 'A transport timeout during refresh must not cause a second OAuth grant.');
    $timeoutRequests = $GLOBALS['CR_CURL_REQUESTS'];
    $expect(count($timeoutRequests) === 2, 'A transient refresh transport error may use the bounded retry policy.');
    $expect(
        count(array_filter($timeoutRequests, static fn(array $request): bool => str_contains($request['postfields'], 'grant_type=refresh_token'))) === 2,
        'A refresh transport error must not be followed by a password-grant request.'
    );

    // Fresh account info must not be overwritten by a retained, failed status request.
    $freshInfo = API::gdmsSummarizeSipSnapshot([
        'info_ok' => true,
        'status_ok' => false,
        'info' => ['data' => ['sipAccountInfoList' => [[
            'accountIndex' => 1,
            'sipUserId' => '7001',
            'sipServer' => '192.168.20.10',
            'registrationStatus' => 'Unregistered',
        ]]]],
        'status' => ['data' => ['sipAccountInfoList' => [[
            'accountIndex' => 1,
            'sipUserId' => '7001',
            'sipServer' => '192.168.20.10',
            'registrationStatus' => 'Registered',
        ]]]],
    ]);
    $expect(($freshInfo['accounts'][0]['status'] ?? '') === 'Unregistered', 'Retained status must not overwrite a fresh Unregistered account-info result.');

    // A successful status endpoint still enriches retained info when info failed.
    $freshStatus = API::gdmsSummarizeSipSnapshot([
        'info_ok' => false,
        'status_ok' => true,
        'info' => ['data' => ['sipAccountInfoList' => [[
            'accountIndex' => 1,
            'sipUserId' => '7002',
            'sipServer' => '192.168.20.10',
        ]]]],
        'status' => ['data' => ['sipAccountInfoList' => [[
            'accountIndex' => 1,
            'sipUserId' => '7002',
            'sipServer' => '192.168.20.10',
            'registrationStatus' => 'Registered',
        ]]]],
    ]);
    $expect(($freshStatus['accounts'][0]['status'] ?? '') === 'Registered', 'A successful status result must still enrich retained account info.');

    // Legacy snapshots do not contain status_ok. Preserve their stored status
    // precedence, including an explicit boolean false, for backward compatibility.
    $legacyFalseStatus = API::gdmsSummarizeSipSnapshot([
        'info_ok' => true,
        'info' => ['accounts' => [['accountIndex' => 1, 'extension' => '2301', 'status' => 'Registered']]],
        'status' => ['accounts' => [['accountIndex' => 1, 'registered' => false]]],
    ]);
    $expect(($legacyFalseStatus['accounts'][0]['status'] ?? '') === 'false', 'Legacy status snapshots must preserve explicit boolean false registration values.');
    $expect(($legacyFalseStatus['registered_count'] ?? -1) === 0, 'Legacy explicit false status must override Registered info.');
    $previousStatusSnapshot = ['status_preferred' => true, 'info_ok' => false, 'status_ok' => true];
    $preferenceAfterFreshInfo = API::gdmsNextSipStatusPreference($previousStatusSnapshot, true, false);
    $expect($preferenceAfterFreshInfo === false, 'A fresh info response must become the preferred SIP status source when status refresh fails.');
    $preferenceAfterBothFail = API::gdmsNextSipStatusPreference(
        ['status_preferred' => $preferenceAfterFreshInfo, 'info_ok' => false, 'status_ok' => false],
        false,
        false,
    );
    $expect($preferenceAfterBothFail === false, 'A subsequent double failure must retain the source preference from the last successful endpoint.');
    $expect(
        API::gdmsNextSipStatusPreference(['status_preferred' => false], false, true) === true,
        'A newly successful status response must take precedence even when info fails.',
    );

    $freshInfoThenBothFailed = API::gdmsSummarizeSipSnapshot([
        'info_ok' => false,
        'status_ok' => false,
        'status_preferred' => false,
        'info' => ['accounts' => [['accountIndex' => 1, 'extension' => '2302', 'status' => 'Unregistered']]],
        'status' => ['accounts' => [['accountIndex' => 1, 'registered' => true]]],
    ]);
    $expect(($freshInfoThenBothFailed['accounts'][0]['status'] ?? '') === 'Unregistered', 'A later double failure must preserve the source precedence established by the last successful info response.');
    $freshInfoThenBothFailed = API::gdmsSummarizeSipSnapshot([
        'info_ok' => false,
        'status_ok' => false,
        'status_preferred' => false,
        'info' => ['accounts' => [['accountIndex' => 1, 'extension' => '2302', 'status' => 'Unregistered']]],
        'status' => ['accounts' => [['accountIndex' => 1, 'registered' => true]]],
    ]);
    $expect(($freshInfoThenBothFailed['accounts'][0]['status'] ?? '') === 'Unregistered', 'A later double failure must preserve the source precedence established by the last successful info response.');

    // Round-robin SIP ordering must move past the last attempted phone and wrap.
    $macs = ['000000000001', '000000000002', '000000000003'];
    $rotated = API::orderSipMacsAfterCursor($macs, '000000000002');
    $expect($rotated === ['000000000003', '000000000001', '000000000002'], 'SIP refresh ordering must rotate after the previous cursor.');
    $wrapped = API::orderSipMacsAfterCursor($macs, '000000000003');
    $expect($wrapped === $macs, 'SIP refresh ordering must wrap after the last device.');
    $expect(API::orderSipMacsAfterCursor(['000000000003', '000000000003', 'bad'], '') === ['000000000003'], 'SIP cursor ordering must normalize, reject invalid MACs, and de-duplicate.');

    // Persist only the attempt cursor, never the snapshot's complete-check time.
    $DB->reset();
    $cursorConfig = ['entities_id' => 12, 'sip_accounts_checked_at' => '2026-01-01 00:00:00'];
    $DB->entityConfigRows[12] = $cursorConfig;
    $persistCursor = new ReflectionMethod(API::class, 'persistSipRefreshCursor');
    $persistArgs = [$cursorConfig, 'AA:BB:CC:DD:EE:FF'];
    $cursorConfig = $persistCursor->invokeArgs(null, $persistArgs);
    $storedCursorConfig = $DB->entityConfigRows[12] ?? [];
    $expect(($storedCursorConfig['sip_refresh_cursor_mac'] ?? '') === 'AA:BB:CC:DD:EE:FF', 'The next sync must read the last-dispatched SIP cursor from persisted entity configuration.');
    $expect(($storedCursorConfig['sip_accounts_checked_at'] ?? '') === '2026-01-01 00:00:00', 'Persisting the cursor must not modify the complete-check timestamp.');
    $expect(
        count($DB->updates) === 1
        && $DB->updates[0]['table'] === Config::getTable()
        && $DB->updates[0]['where'] === ['entities_id' => 12]
        && array_keys($DB->updates[0]['values']) === ['sip_refresh_cursor_mac'],
        'The SIP cursor update must target the current entity config row and must not modify sip_accounts_checked_at.',
    );

    // A replacement external SIP hostname must clear a previously stored PBX MAC,
    // while an omitted refresh must preserve the last known identity.
    $clearedPbxMac = Device::resolvePbxMacUpdate('192.168.10.10:5060', 'sip.provider.example:5060', '', null, 1);
    $expect($clearedPbxMac === '', 'A new unrelated SIP server must clear the old PBX MAC.');
    $preservedPbxMac = Device::resolvePbxMacUpdate('192.168.10.10:5060', '', '', null, 0);
    $expect($preservedPbxMac === null, 'An omitted SIP server must preserve the last known PBX MAC.');
    $sameHostPbxMac = Device::resolvePbxMacUpdate('192.168.10.10:5060', '192.168.10.10:5061', '', null, 1);
    $expect($sameHostPbxMac === null, 'A port-only change on the same SIP host must preserve the PBX MAC.');
    $remoteConnectMac = '02:00:00:00:01:01';
    $remoteConnectServer = 'sip:020000000101.a.gdms.cloud:5061';
    $sameRemotePbx = Device::resolvePbxMacUpdate('192.168.10.10:5060', $remoteConnectServer, '', null, 1, $remoteConnectMac);
    $expect($sameRemotePbx === null, 'A changed RemoteConnect hostname that encodes the same PBX MAC must preserve that PBX association.');
    $differentRemotePbx = Device::resolvePbxMacUpdate('192.168.10.10:5060', 'sip:020000000102.a.gdms.cloud:5061', '', null, 1, $remoteConnectMac);
    $expect($differentRemotePbx === '02:00:00:00:01:02', 'A new RemoteConnect hostname that encodes another PBX must replace the old PBX identity.');
    $authoritativeClear = Device::resolvePbxMacUpdate('192.168.10.10', '', '', true, 0);
    $expect($authoritativeClear === '', 'A successful account-info response with no PBX identity must clear stale PBX identity.');

    // PBX candidates and dashboard display lookups must never cross entity boundaries.
    $entityRows = [
        ['entities_id' => 1, 'raw_model' => 'UCM6300A', 'mac' => '02:00:00:00:01:01', 'name' => 'Entity 1 PBX', 'private_ip' => '192.168.40.10'],
        ['entities_id' => 2, 'raw_model' => 'GRP2602', 'mac' => '02:00:00:00:02:02', 'name' => 'Entity 2 Phone', 'private_ip' => '192.168.40.20'],
    ];
    $entityResolution = PbxAssociationResolver::resolveDetailed($entityRows);
    $phoneEntityKey = PbxAssociationResolver::associationKey(2, '02:00:00:00:02:02');
    $expect(($entityResolution['entity_associations'][$phoneEntityKey] ?? null) === null, 'A PBX in entity 1 must not become a candidate for a phone in entity 2.');
    $expect(
        PbxAssociationResolver::entityAssociation($entityResolution['entity_associations'], 2, $entityRows[0]['mac']) === null,
        'A topology lookup using the phone entity must not resolve a PBX MAC from another entity.'
    );
    $crossEntityDisplay = DashboardService::enrichSipAccountsForDisplay(
        [['extension' => '7001', 'server' => '192.168.40.10']],
        [$entityRows[0]],
        2,
    );
    $expect(($crossEntityDisplay[0]['pbx_name'] ?? '') === '', 'SIP account display must not link to a PBX from another entity.');

    $sameEntityRows = $entityRows;
    $sameEntityRows[] = ['entities_id' => 2, 'raw_model' => 'UCM6300A', 'mac' => '02:00:00:00:02:01', 'name' => 'Entity 2 PBX', 'private_ip' => '192.168.40.11'];
    $sameEntityResolution = PbxAssociationResolver::resolveDetailed($sameEntityRows);
    $expect(($sameEntityResolution['entity_associations'][$phoneEntityKey]['name'] ?? '') === 'Entity 2 PBX', 'PBX resolution must continue to work within the phone entity.');
    $expect(
        (PbxAssociationResolver::entityAssociation($sameEntityResolution['entity_associations'], 2, $sameEntityRows[1]['mac'])['name'] ?? '') === 'Entity 2 PBX',
        'The same entity-scoped lookup used by dashboard topology must preserve a valid PBX association.'
    );

    $sharedMac = '02:00:00:00:77:88';
    $entityOneNode = PbxAssociationResolver::topologyNodeId(1, $sharedMac);
    $entityTwoNode = PbxAssociationResolver::topologyNodeId(2, $sharedMac);
    $expect($entityOneNode !== $entityTwoNode, 'Topology nodes with the same MAC in different GLPI entities must remain distinct.');
    $sharedMacIndex = [strtolower($sharedMac) => [$entityOneNode => $entityOneNode, $entityTwoNode => $entityTwoNode]];
    $expect(
        PbxAssociationResolver::topologyLinkEndpoint($sharedMacIndex, $sharedMac) === strtolower($sharedMac),
        'A MAC-only physical link that is ambiguous across entities must remain unresolved rather than selecting an entity node.',
    );
    $singleMacIndex = [strtolower($sharedMac) => [$entityTwoNode => $entityTwoNode]];
    $expect(
        PbxAssociationResolver::topologyLinkEndpoint($singleMacIndex, $sharedMac) === $entityTwoNode,
        'A MAC-only physical link may resolve when exactly one visible entity node owns the endpoint.',
    );

    $legacyDiagnosticRows = [
        ['entities_id' => 1, 'raw_model' => 'UCM6300A', 'mac' => '02:00:00:00:01:11', 'name' => 'Site PBX A', 'private_ip' => '192.168.50.10', 'network_name' => 'Shared Site'],
        ['entities_id' => 1, 'raw_model' => 'UCM6300A', 'mac' => '02:00:00:00:01:12', 'name' => 'Site PBX B', 'private_ip' => '192.168.60.10', 'network_name' => 'Shared Site'],
        ['entities_id' => 1, 'raw_model' => 'GRP2602', 'mac' => '02:00:00:00:01:22', 'name' => 'Remote Site Phone', 'private_ip' => '203.0.113.79', 'network_name' => 'Shared Site'],
    ];
    $legacyDiagnostics = PbxAssociationResolver::resolveDetailed($legacyDiagnosticRows);
    $expect(($legacyDiagnostics['diagnostics']['02:00:00:00:01:22']['reason'] ?? '') === 'gdms_network_name_is_shared_by_multiple_pbxs', 'Entity scoping must preserve existing diagnostic reason identifiers for compatibility.');
    $expect((int) ($legacyDiagnostics['diagnostics']['02:00:00:00:01:22']['entities_id'] ?? -1) === 1, 'Legacy diagnostic identifiers must still carry the new entity scope.');

    // An authoritative empty SIP configuration suppresses only the subnet heuristic.
    $emptySipPhone = [
        'entities_id' => 2,
        'raw_model' => 'GRP2602',
        'mac' => '02:00:00:00:02:22',
        'name' => 'No SIP lines phone',
        'private_ip' => '192.168.40.22',
        'sip_accounts_authoritative_empty' => true,
    ];
    $withEmptySip = PbxAssociationResolver::resolveDetailed([$sameEntityRows[2], $emptySipPhone]);
    $emptySipKey = PbxAssociationResolver::associationKey(2, $emptySipPhone['mac']);
    $expect(($withEmptySip['entity_associations'][$emptySipKey] ?? null) === null, 'An authoritative empty SIP response must suppress same-subnet PBX fallback.');
    unset($emptySipPhone['sip_accounts_authoritative_empty']);
    $withoutEmptySip = PbxAssociationResolver::resolveDetailed([$sameEntityRows[2], $emptySipPhone]);
    $expect(($withoutEmptySip['entity_associations'][$emptySipKey]['name'] ?? '') === 'Entity 2 PBX', 'Subnet PBX fallback must remain available when SIP account configuration is unavailable.');

    // Inventory token renewal must be returned to the SIP enrichment caller.
    $DB->reset();
    $resetApiCooldown();
    $queueCurl([
        ['status' => 401, 'body' => '{"message":"Unauthorized"}'],
        ['status' => 200, 'body' => '{"access_token":"token-U","refresh_token":"refresh-U","expires_in":3600}'],
        ['status' => 200, 'body' => '{"retCode":0,"data":{"result":[{"mac":"AA:BB:CC:DD:EE:01"}]}}'],
    ]);
    $listConfig = $oauthConfig + ['access_token' => 'token-T'];
    $listConfig['access_token'] = 'token-T';
    $listComplete = false;
    $activeToken = '';
    $devices = API::gdmsGetDevices($listConfig, $listComplete, $activeToken);
    $expect($listComplete && count($devices) === 1, 'The inventory list must recover after a valid token renewal.');
    $expect($activeToken === 'token-U', 'gdmsGetDevices must return the refreshed token to its caller.');
    $expect(count($GLOBALS['CR_CURL_REQUESTS']) === 3 && str_contains($GLOBALS['CR_CURL_REQUESTS'][2]['url'], 'access_token=token-U'), 'The recovered token must be used for the retried inventory request.');

    // Dashboard visibility values must be loaded into the settings form and
    // protected against stale browser forms and legacy JSON imports.
    $configServiceSource = (string) file_get_contents(__DIR__ . '/../src/Service/ConfigService.php');
    $configTemplateSource = (string) file_get_contents(__DIR__ . '/../templates/config_form.html.twig');
    $configJavascriptSource = (string) file_get_contents(__DIR__ . '/../public/js/config.js');
    $configClassSource = (string) file_get_contents(__DIR__ . '/../src/Config.php');
    $configHookSource = (string) file_get_contents(__DIR__ . '/../hook.php');
    $expect(
        str_contains($configJavascriptSource, "window.jQuery(entitySelect).on('change'")
            && !str_contains($configJavascriptSource, "entitySelect.addEventListener('change'")
            && str_contains($configJavascriptSource, 'function formState()')
            && str_contains($configJavascriptSource, "data.delete('entities_id')")
            && str_contains($configJavascriptSource, 'window.confirm(')
            && str_contains($configJavascriptSource, "trigger('change.select2')"),
        'The GLPI entity selector must use Select2 events and protect unsaved form edits without dirtying the entity field.'
    );
    $syncWorkflowSource = (string) file_get_contents(__DIR__ . '/../.github/workflows/sync-vis-network.yml');
    $waitCiPosition = strpos($syncWorkflowSource, 'wait_for_workflow ci.yml');
    $waitSecurityPosition = strpos($syncWorkflowSource, 'wait_for_workflow security.yml');
    $headCheckPosition = strpos($syncWorkflowSource, 'head_sha="$(gh pr view "$UPDATE_PR_NUMBER" --json headRefOid');
    $readyPosition = strpos($syncWorkflowSource, 'gh pr ready "$UPDATE_PR_NUMBER"');
    $postReadyCheckPosition = strpos($syncWorkflowSource, 'promoted_head="$(gh pr view "$UPDATE_PR_NUMBER" --json headRefOid');
    $expect(
        str_contains($syncWorkflowSource, 'branch="automation/vis-network-$version"')
            && str_contains($syncWorkflowSource, 'git fetch --no-tags origin "refs/heads/$branch"')
            && str_contains($syncWorkflowSource, 'remote_tree')
            && str_contains($syncWorkflowSource, 'existing_pr_draft')
            && str_contains($syncWorkflowSource, 'skip_validation=true')
            && str_contains($syncWorkflowSource, 'gh pr create')
            && str_contains($syncWorkflowSource, '--draft')
            && !str_contains($syncWorkflowSource, 'GITHUB_RUN_ID'),
        'The scheduled updater must reuse a stable version branch and resume an existing draft instead of abandoning interrupted validation.'
    );
    $expect(
        str_contains($syncWorkflowSource, 'set -euo pipefail')
            && str_contains($syncWorkflowSource, 'gh run watch "$run_id" --exit-status')
            && $waitCiPosition !== false
            && $waitSecurityPosition !== false
            && $headCheckPosition !== false
            && $readyPosition !== false
            && $postReadyCheckPosition !== false
            && $waitCiPosition < $waitSecurityPosition
            && $waitSecurityPosition < $headCheckPosition
            && $headCheckPosition < $readyPosition
            && $readyPosition < $postReadyCheckPosition
            && str_contains($syncWorkflowSource, 'if [[ "$head_sha" != "$UPDATE_SHA" ]]')
            && str_contains($syncWorkflowSource, 'if [[ "$promoted_head" != "$UPDATE_SHA" ]]')
            && str_contains($syncWorkflowSource, 'gh pr ready "$UPDATE_PR_NUMBER" --undo'),
        'The updater must stop on either failed validation and only promote the same PR head that passed both checks.'
    );
    $handoffSource = (string) file_get_contents(__DIR__ . '/../HANDOFF.md');
    $expect(
        str_contains($handoffSource, 'weekly updater')
            && str_contains($handoffSource, 'draft PR')
            && str_contains($handoffSource, 'regenerate the UMD bundle')
            && str_contains($handoffSource, 'packages the runtime verified by CI/release'),
        'The handoff must describe the coordinated updater and lockfile-built release runtime.'
    );
    $releaseValidationSource = (string) file_get_contents(__DIR__ . '/../tests/validate-release.php');
    $expect(
        str_contains($releaseValidationSource, '$visNetworkPin')
            && !str_contains($releaseValidationSource, 'vis-network` 10.1.7'),
        'README release validation must derive the runtime version from the package pin.'
    );

    $expect(
        str_contains($configServiceSource, "\$show_alerts          = (int) (\$cur['show_alerts'] ?? 1);")
            && str_contains($configServiceSource, "'show_alerts'          => \$show_alerts,")
            && str_contains($configTemplateSource, 'name="_expected_show_alerts"')
            && str_contains($configTemplateSource, 'name="_expected_show_topology"')
            && str_contains($configServiceSource, "if (\$request->request->has(\$expected_key))")
            && str_contains($configServiceSource, "\$save_input[\$preference] = \$request->request->has(\$preference) ? 1 : 0;"),
        'The settings form must receive saved visibility values and submit the original values as compare-and-set guards.',
    );
    $expect(
        str_contains($configServiceSource, 'AccessService::entityId($request)')
            && str_contains($configServiceSource, '$save_entity_id = $entities_id;')
            && str_contains($configJavascriptSource, "searchParams.set('entities_id'")
            && str_contains($configServiceSource, '$eid2 = $entities_id;'),
        'The settings page must reload the selected entity and read/write configuration for that same entity only.',
    );
    $expect(
        str_contains($configHookSource, "'show_topology', 'show_alerts'")
            && str_contains($configHookSource, 'if (!plugin_gdmsintegration_schema_ready())')
            && str_contains($configServiceSource, 'if (!$config->saveConfig($save_input))')
            && str_contains($configServiceSource, 'if (!(new Config())->saveConfig($inp))'),
        'Schema readiness and configuration save/import results must be checked before reporting success.',
    );
    $expect(
        str_contains($configClassSource, "version_compare(GLPI_VERSION, '12.0.0', '>='")
            && str_contains($configClassSource, "call_user_func([\$DB, \$affected_rows_method])")
            && str_contains($configClassSource, "\\Toolbox::logInFile("),
        'Preference compare-and-set must select the supported affected-rows API by GLPI version and use the global logger.'
    );

    $configPersistence = new CodeRabbitConfigPersistenceHarness();
    $configPersistence->stored = [
        'id' => 17,
        'entities_id' => 17,
        'show_alerts' => 1,
        'show_topology' => 1,
    ];
    $GLOBALS['DB']->entityConfigRows[17] = $configPersistence->stored;
    $configPersistence->concurrentUpdate = ['show_alerts' => 0, 'show_topology' => 0];
    $expect(
        $configPersistence->saveConfig(['entities_id' => 17, 'username' => 'legacy-import']),
        'A legacy configuration import must still save successfully.',
    );
    $expect(
        !array_key_exists('show_alerts', $configPersistence->lastUpdate)
            && !array_key_exists('show_topology', $configPersistence->lastUpdate),
        'An import that omits either visibility preference must leave both columns out of its UPDATE payload.',
    );
    $expect(
        ($GLOBALS['DB']->entityConfigRows[17]['show_alerts'] ?? null) === 0
            && ($GLOBALS['DB']->entityConfigRows[17]['show_topology'] ?? null) === 0,
        'Concurrent visibility changes must survive a legacy import that omits both preferences.',
    );

    // A stale settings page must not undo a change made after the page was rendered.
    $configPersistence->stored = [
        'id' => 17,
        'entities_id' => 17,
        'show_alerts' => 1,
        'show_topology' => 1,
    ];
    $GLOBALS['DB']->entityConfigRows[17] = $configPersistence->stored;
    $configPersistence->concurrentUpdate = ['show_alerts' => 0, 'show_topology' => 0];
    $expect(
        $configPersistence->saveConfig([
            'entities_id' => 17,
            'username' => 'stale-form',
            'show_alerts' => 1,
            'show_topology' => 1,
            '_expected_show_alerts' => 1,
            '_expected_show_topology' => 1,
        ]),
        'A stale settings form must still be able to save unrelated fields.',
    );
    $expect(
        !array_key_exists('show_alerts', $configPersistence->lastUpdate)
            && !array_key_exists('show_topology', $configPersistence->lastUpdate),
        'Visibility fields with compare-and-set guards must stay out of the main stale-form UPDATE.',
    );
    $expect(
        ($GLOBALS['DB']->entityConfigRows[17]['show_alerts'] ?? null) === 0
            && ($GLOBALS['DB']->entityConfigRows[17]['show_topology'] ?? null) === 0,
        'A stale form must not overwrite visibility choices another administrator changed after page render.',
    );

    // A fresh form still updates explicitly changed checkboxes.
    $configPersistence->stored = [
        'id' => 17,
        'entities_id' => 17,
        'show_alerts' => 0,
        'show_topology' => 0,
    ];
    $GLOBALS['DB']->entityConfigRows[17] = $configPersistence->stored;
    $expect(
        $configPersistence->saveConfig([
            'entities_id' => 17,
            'username' => 'fresh-form',
            'show_alerts' => 1,
            'show_topology' => 1,
            '_expected_show_alerts' => 0,
            '_expected_show_topology' => 0,
        ]),
        'A fresh form must persist explicitly enabled visibility options.',
    );
    $expect(
        ($GLOBALS['DB']->entityConfigRows[17]['show_alerts'] ?? null) === 1
            && ($GLOBALS['DB']->entityConfigRows[17]['show_topology'] ?? null) === 1,
        'Compare-and-set must persist intentional checkbox changes when the displayed values have not changed.',
    );

    // A stale preference edit must roll back the general settings update and
    // any earlier successful compare-and-set operation in the same transaction.
    $configPersistence->stored = [
        'id' => 17,
        'entities_id' => 17,
        'username' => 'original',
        'show_topology' => 0,
        'show_alerts' => 1,
    ];
    $GLOBALS['DB']->entityConfigRows[17] = $configPersistence->stored;
    $rollbacksBefore = $GLOBALS['DB']->transactionRollbacks;
    $expect(
        !$configPersistence->saveConfig([
            'entities_id' => 17,
            'username' => 'must-rollback',
            'show_topology' => 1,
            'show_alerts' => 1,
            '_expected_show_topology' => 0,
            '_expected_show_alerts' => 0,
        ]),
        'A stale preference compare-and-set must fail the complete configuration save.'
    );
    $expect(
        ($GLOBALS['DB']->entityConfigRows[17]['username'] ?? '') === 'original'
            && ($GLOBALS['DB']->entityConfigRows[17]['show_topology'] ?? null) === 0
            && ($GLOBALS['DB']->entityConfigRows[17]['show_alerts'] ?? null) === 1
            && $GLOBALS['DB']->transactionRollbacks === $rollbacksBefore + 1,
        'A failed preference compare-and-set must roll back every configuration field and earlier preference writes.'
    );

    // JSON imports that explicitly include a preference remain allowed to change it.
    $configPersistence->stored = $GLOBALS['DB']->entityConfigRows[17];
    $expect(
        $configPersistence->saveConfig(['entities_id' => 17, 'show_alerts' => 0, 'show_topology' => 0]),
        'An explicit imported visibility preference must save successfully.',
    );
    $expect(
        ($configPersistence->lastUpdate['show_alerts'] ?? null) === 0
            && ($configPersistence->lastUpdate['show_topology'] ?? null) === 0
            && ($GLOBALS['DB']->entityConfigRows[17]['show_alerts'] ?? null) === 0
            && ($GLOBALS['DB']->entityConfigRows[17]['show_topology'] ?? null) === 0,
        'Explicit JSON-imported visibility preferences must still update both columns.',
    );

    // Firmware task reservation outcome: an indeterminate task/add result keeps
    // the reservation, while a definite provider rejection releases it.
    $retainReservation = new ReflectionMethod(FirmwareService::class, 'shouldRetainFirmwareTaskReservation');
    $expect($retainReservation->invoke(null, ['error' => 'timeout', 'outcome' => 'unknown']) === true, 'An unknown task/add outcome must retain the reservation.');
    $expect($retainReservation->invoke(null, ['error' => '0', 'outcome' => 'unknown']) === true, 'A provider error message of string zero must still retain an unknown task reservation.');
    $expect($retainReservation->invoke(null, ['error' => '0', 'outcome' => 'rejected']) === false, 'A definite rejection with message zero must release its reservation.');
    $expect($retainReservation->invoke(null, ['error' => 'invalid task', 'outcome' => 'rejected']) === false, 'A definite task/add rejection must release the reservation.');
    $expect($retainReservation->invoke(null, ['success' => true]) === false, 'A successful task/add result must not be treated as an unknown reservation.');

    // The task/add classifier must conservatively classify timeouts/5xx as unknown,
    // while quota skips and definite client errors are safe rejections.
    $setApiProperty = static function (string $name, mixed $value): void {
        $property = new ReflectionProperty(API::class, $name);
            $property->setValue(null, $value);
    };
    $setApiProperty('lastRequestAttempted', true);
    $setApiProperty('lastRequestSkippedByCooldown', false);
    $setApiProperty('lastRequestRateLimited', false);
    $setApiProperty('lastCurlError', 'Operation timed out');
    $setApiProperty('lastHttpStatus', 0);
    $expect($invokePrivate(API::class, 'gdmsTaskAddFailureOutcome') === 'unknown', 'A dispatched task/add timeout must be an unknown outcome.');
    $setApiProperty('lastCurlError', '');
    $setApiProperty('lastHttpStatus', 503);
    $expect($invokePrivate(API::class, 'gdmsTaskAddFailureOutcome') === 'unknown', 'A task/add server error must be treated as an unknown outcome.');
    $setApiProperty('lastHttpStatus', 401);
    $expect($invokePrivate(API::class, 'gdmsTaskAddFailureOutcome') === 'rejected', 'A definite task/add 401 must be treated as rejected.');
    $setApiProperty('lastRequestSkippedByCooldown', true);
    $expect($invokePrivate(API::class, 'gdmsTaskAddFailureOutcome') === 'rejected', 'A task/add request skipped before dispatch must not retain a reservation.');
    $setApiProperty('lastRequestSkippedByCooldown', false);
    $setApiProperty('lastRequestAttempted', true);
    $setApiProperty('lastHttpStatus', 200);
    $expect($invokePrivate(API::class, 'gdmsTaskAddOutcome', [['retCode' => 0]]) === 'accepted', 'An explicit successful task/add response must be accepted.');
    $expect($invokePrivate(API::class, 'gdmsTaskAddOutcome', [['retCode' => '0']]) === 'accepted', 'A numeric-string zero task/add response must be accepted.');
    $expect($invokePrivate(API::class, 'gdmsTaskAddOutcome', [['retCode' => null]]) === 'unknown', 'A null task/add retCode must remain unknown rather than casting to success.');
    $expect($invokePrivate(API::class, 'gdmsTaskAddOutcome', [['retCode' => 'success']]) === 'unknown', 'A malformed task/add retCode must remain unknown.');
    $expect($invokePrivate(API::class, 'gdmsTaskAddOutcome', [['retCode' => 17, 'retMsg' => 'Rejected']]) === 'rejected', 'An explicit nonzero task/add retCode must be a definite rejection.');
    $expect($invokePrivate(API::class, 'gdmsTaskAddOutcome', [['message' => 'Unexpected response']]) === 'unknown', 'An HTTP-200 task/add response without retCode must retain the reservation as uncertain.');

    $DB->reset();
    $resetApiCooldown();
    $delayedScheduleConfig = $oauthConfig;
    $delayedScheduleConfig['client_id'] = 'schedule-expiry-regression';
    $queueCurl([[
        'status' => 200,
        'delay_ms' => 250,
        'body' => '{"access_token":"schedule-token","refresh_token":"schedule-refresh","expires_in":3600}',
    ]]);
    $scheduleMs = (int) (microtime(true) * 1000) + 100;
    $expiredTask = API::gdmsCreateUpgradeTask(
        $delayedScheduleConfig,
        '02:00:00:00:00:01',
        '1.0.7.71',
        $scheduleMs,
        'https://firmware.grandstream.com/grp2600fw.bin',
    );
    $expect(($expiredTask['outcome'] ?? '') === 'rejected', 'A schedule that expires during token renewal must be rejected before task/add.');
    $expect(str_contains((string) ($expiredTask['error'] ?? ''), 'expired before the task could be submitted'), 'The scheduled-task rejection must tell the operator to select a new future time.');
    $expect(
        count($GLOBALS['CR_CURL_REQUESTS']) === 1
            && str_contains($GLOBALS['CR_CURL_REQUESTS'][0]['url'], '/oauth/token'),
        'The expired schedule must never dispatch a task/add request after token renewal.',
    );

    // Inserted locks must be removed using only the caller-generated token when
    // both ownership-verification reads fail.
    $DB->reset();
    $DB->throwRequestCalls = [1, 2];
    $shortLock = Utils::acquireLock('coderabbit.ghost.lock', 60);
    $expect($shortLock === false, 'An unverified lock must not be returned as owned.');
    $expect(!isset($DB->rows['coderabbit.ghost.lock']), 'An unverified short lock must be removed after lookup failures.');

    $DB->reset();
    $DB->throwRequestCalls = [2, 3];
    $absoluteLock = Utils::acquireLockUntil('coderabbit.ghost.absolute', time() + 3600, 3600);
    $expect($absoluteLock === false, 'An unverified absolute-expiry lock must not be returned as owned.');
    $expect(!isset($DB->rows['coderabbit.ghost.absolute']), 'An unverified absolute-expiry lock must be removed after lookup failures.');

    printf("PASS: %d CodeRabbit regression assertions\n", $checks);
}
