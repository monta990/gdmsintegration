<?php

/**
 * Regression coverage for the GDMS debug switch and default log retention.
 * This test runs without bootstrapping GLPI or connecting to a database.
 */

declare(strict_types=1);

namespace {
    if (!class_exists('Session', false)) {
        class Session
        {
            public const DEBUG_MODE = 2;
        }
    }

    if (!class_exists('Toolbox', false)) {
        class Toolbox
        {
            /** @var list<array{file: string, message: string}> */
            public static array $entries = [];

            public static function logInFile(string $file, string $message): void
            {
                self::$entries[] = ['file' => $file, 'message' => $message];
            }
        }
    }
}

namespace GlpiPlugin\Gdmsintegration {
    final class Config
    {
        public static bool $debugLogging = false;
        public static int $reads = 0;

        /** @return array{debug_logging: int} */
        public static function getConfigByEntity(int $entitiesId): array
        {
            self::$reads++;
            return ['debug_logging' => self::$debugLogging ? 1 : 0];
        }
    }

    require_once __DIR__ . '/../src/Utils.php';

    $assertions = 0;
    $expect = static function (bool $condition, string $message) use (&$assertions): void {
        $assertions++;
        if (!$condition) {
            fwrite(STDERR, "FAIL: {$message}\n");
            exit(1);
        }
    };

    $_SESSION = ['glpi_use_mode' => 0];
    Config::$debugLogging = false;
    Config::$reads = 0;
    \Toolbox::$entries = [];
    Utils::resetDebugCache();

    // An old browser session may still contain the obsolete session cache.
    // It must never override the persisted setting after this fix.
    $_SESSION['_gdms_debug'] = 1;
    $expect(Utils::isDebug() === false, 'A stale session debug flag must not override debug_logging=0.');
    $expect(Config::$reads === 1, 'The persisted setting should be loaded once per PHP request.');
    $expect(Utils::isDebug() === false, 'Repeated checks should reuse the request-local cache.');
    $expect(Config::$reads === 1, 'Repeated checks should not query configuration again in the same request.');

    Utils::debug('must remain hidden');
    $expect(\Toolbox::$entries === [], 'DEBUG messages must not be written when debug is disabled.');

    Utils::log('operational event');
    $expect(count(\Toolbox::$entries) === 1, 'Normal operational messages must still be written.');
    $expect(\Toolbox::$entries[0]['file'] === 'gdmsintegration', 'The GLPI log file name must remain unchanged.');
    $expect(str_contains(\Toolbox::$entries[0]['message'], 'operational event'), 'The normal log message must remain plain text.');

    // Enabling debug after a configuration save invalidates the request cache.
    Config::$debugLogging = true;
    Utils::resetDebugCache();
    $expect(Utils::isDebug() === true, 'Enabling plugin debug must take effect after cache reset.');
    Utils::debug('debug detail');
    $expect(count(\Toolbox::$entries) === 2, 'DEBUG messages must be retained when plugin debug is enabled.');

    // Disabling debug in the same session must take effect immediately after save.
    Config::$debugLogging = false;
    Utils::resetDebugCache();
    $expect(Utils::isDebug() === false, 'Disabling plugin debug must take effect after cache reset.');
    Utils::debug('must be hidden after disable');
    $expect(count(\Toolbox::$entries) === 2, 'Disabling debug must suppress later DEBUG messages in the same session.');

    // GLPI global debug mode continues to override the plugin-level switch.
    $_SESSION['glpi_use_mode'] = \Session::DEBUG_MODE;
    $expect(Utils::isDebug() === true, 'GLPI global debug mode must still enable verbose logging.');
    Utils::debug('glpi debug detail');
    $expect(count(\Toolbox::$entries) === 3, 'GLPI global debug mode must retain debug messages.');

    $_SESSION['glpi_use_mode'] = 0;
    Utils::resetDebugCache();
    $expect(Utils::isDebug() === false, 'Returning GLPI to normal mode must restore plugin debug_logging=0.');

    // Both config upsert paths must invalidate the cache after a successful save.
    $configSource = file_get_contents(__DIR__ . '/../src/Config.php');
    $expect(is_string($configSource), 'Config.php must be readable by the regression test.');
    $expect(substr_count($configSource, 'Utils::resetDebugCache();') === 2, 'Both Config::saveConfig update/add paths must reset the debug cache.');

    $syncSource = file_get_contents(__DIR__ . '/../src/Sync.php');
    $expect(is_string($syncSource), 'Sync.php must be readable by the regression test.');
    $expect(str_contains($syncSource, 'Asset sync summary: devices=%d matched=%d created=%d updated=%d unchanged=%d failures=%d'), 'The routine log must retain a compact asset accounting summary.');
    $syncTokens = token_get_all($syncSource);
    $executableSyncSource = implode('', array_map(
        static fn(array|string $token): string => is_array($token)
            ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1])
            : $token,
        $syncTokens,
    ));
    $hasLiveTransitionLog = preg_match(
        '/if\s*\(\$prevStatus\s*!==\s*null\s*&&\s*\$prevStatus\s*!==\s*\$status\)\s*\{(?<body>.*?)\}\s*else/s',
        $executableSyncSource,
        $transitionMatch,
    ) === 1 && str_contains($transitionMatch['body'] ?? '', 'Utils::logDeviceStateChange(');
    $expect($hasLiveTransitionLog, 'Sync must call the normal-log helper inside its live state-transition branch, not leave the call in a comment.');
    $entriesBeforeStateChange = count(\Toolbox::$entries);
    Utils::logDeviceStateChange('Test device', 'online', 'offline', '02:00:00:00:00:01');
    $expect(count(\Toolbox::$entries) === $entriesBeforeStateChange + 1, 'A device state transition must be written while plugin debug is disabled.');
    $expect(str_contains(\Toolbox::$entries[$entriesBeforeStateChange]['message'], 'DEVICE STATE CHANGE Test device'), 'The normal log must contain the actual state transition and device name.');
    $expect(str_contains($syncSource, "Utils::debug(\n                    \"  MATCH by serial"), 'Per-device serial matching details must be DEBUG-only.');
    $expect(str_contains($syncSource, 'ASSET UPDATED %s #%d'), 'Actual GLPI asset updates must remain visible.');
    $expect(str_contains($syncSource, "ASSET CREATED {\$itemtype} #{\$new_id}"), 'Actual GLPI asset creations must remain visible.');
    $expect(!str_contains($syncSource, 'Utils::log("  UPDATE '), 'Unchanged devices must not create duplicate UPDATE log entries.');

    $firmwareSource = file_get_contents(__DIR__ . '/../src/Service/FirmwareService.php');
    $expect(is_string($firmwareSource), 'FirmwareService.php must be readable by the regression test.');
    $expect(str_contains($firmwareSource, 'Firmware review: mac=%s model=%s'), 'Non-up-to-date firmware devices must retain concise review details.');

    $dashboardSource = file_get_contents(__DIR__ . '/../src/Service/DashboardService.php');
    $expect(is_string($dashboardSource), 'DashboardService.php must be readable by the regression test.');
    $expect(str_contains($dashboardSource, "if (\$pbxResolutionSummary['unassigned'] > 0)"), 'Unassigned PBX devices must produce an actionable summary warning.');

    printf("PASS: %d logging regression assertions\n", $assertions);
}
