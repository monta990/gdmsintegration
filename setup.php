<?php

use Glpi\Plugin\Hooks;
use GlpiPlugin\Gdmsintegration\Config;
use GlpiPlugin\Gdmsintegration\Device;
use GlpiPlugin\Gdmsintegration\History;
use GlpiPlugin\Gdmsintegration\Link;

// GLPI's plugin lifecycle manager may inspect the installation hooks while
// loading setup.php. Keep the lifecycle implementation in hook.php, but make
// those functions available from the plugin bootstrap as well. require_once
// avoids duplicate declarations when GLPI subsequently loads hook.php itself.
require_once __DIR__ . '/hook.php';

/**
 * GDMS Integration — setup.php
 * Author: Edwin Elias Alvarez
 * License: GPL v3+
 */

define('PLUGIN_GDMSINTEGRATION_VERSION', '1.7.1');
define('PLUGIN_GDMSINTEGRATION_MIN_GLPI', '11.0');
define('PLUGIN_GDMSINTEGRATION_MAX_GLPI', '12.99');

// ---------------------------------------------------------------------------
// Metadata
// ---------------------------------------------------------------------------
function plugin_version_gdmsintegration(): array
{
    return [
        'name'         => 'GDMS Integration',
        'version'      => PLUGIN_GDMSINTEGRATION_VERSION,
        'author'       => 'Edwin Elias Alvarez',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/monta990/gdmsintegration',
        'csp_compliant' => true,
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_GDMSINTEGRATION_MIN_GLPI,
                'max' => PLUGIN_GDMSINTEGRATION_MAX_GLPI,
            ],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

// ---------------------------------------------------------------------------
// Prerequisites
// ---------------------------------------------------------------------------
function plugin_gdmsintegration_check_prerequisites(): bool
{
    if (version_compare(GLPI_VERSION, PLUGIN_GDMSINTEGRATION_MIN_GLPI, '<')) {
        echo htmlspecialchars((string) __('This plugin requires GLPI 11.0 or later.', 'gdmsintegration'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return false;
    }
    if (!extension_loaded('curl')) {
        echo htmlspecialchars((string) __('This plugin requires the PHP cURL extension.', 'gdmsintegration'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return false;
    }
    return true;
}

function plugin_gdmsintegration_check_config(bool $verbose = false): bool
{
    return plugin_gdmsintegration_schema_ready();
}


// ---------------------------------------------------------------------------
// Init — hooks & class registration
// ---------------------------------------------------------------------------
function plugin_init_gdmsintegration(): void
{
    global $PLUGIN_HOOKS, $CFG_GLPI;
    $kernel = $GLOBALS['kernel'] ?? null;

    // CronTask repair is handled by install/update and activation hooks,
    // never during ordinary page initialization.

    // GLPI 11 exposes the legacy CSRF-compliance hook; GLPI 12 removed it.
    // Keep the declaration only for GLPI 11 so the plugin can initialize on both targets.
    if (version_compare(GLPI_VERSION, '12.0.0', '<')) {
        $PLUGIN_HOOKS['csrf_compliant']['gdmsintegration'] = true;
    }
    // Keep the plugin configuration link compatible with GLPI's plugin UI.
    // Plugin::getConfigPage() prefixes this value with /plugins/gdmsintegration/.
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['gdmsintegration'] = 'config';

    // Load only the assets needed by each plugin page. GLPI's ADD_JAVASCRIPT
    // hook emits scripts through Html::script(), which attaches the active CSP
    // nonce; same-origin is not assumed to be allowed by script-src.
    $requestPath = '';
    if (isset($kernel) && is_object($kernel) && method_exists($kernel, 'getMainRequest')) {
        $mainRequest = $kernel->getMainRequest();
        if (is_object($mainRequest) && method_exists($mainRequest, 'getPathInfo')) {
            $requestPath = (string) $mainRequest->getPathInfo();
        }
    }
    if ($requestPath === '') {
        $rawPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $requestPath = is_string($rawPath) ? $rawPath : '';
        $requestPath = preg_replace('#/index\.php(?=/|$)#i', '', $requestPath) ?? $requestPath;
    }
    $requestPath = rtrim($requestPath, '/');
    $pluginPath = rtrim((string) ($CFG_GLPI['root_doc'] ?? ''), '/') . '/plugins/gdmsintegration';
    $dashboardRoute = '/plugins/gdmsintegration/dashboard';
    $configRoute = '/plugins/gdmsintegration/config';
    if ($requestPath === $pluginPath . '/dashboard' || str_ends_with($requestPath, $dashboardRoute)) {
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['gdmsintegration'] = [
            'js/vis-network.min.js',
            'js/dashboard.js',
        ];
    } elseif ($requestPath === $pluginPath . '/config' || str_ends_with($requestPath, $configRoute)) {
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['gdmsintegration'] = [
            'js/config.js',
        ];
    }

    // plugin_init() runs before the user session is loaded. Class registration
    // must therefore never depend on Session state. Permission checks belong
    // to the menu provider and Controllers.
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['gdmsintegration'] = [
        'tools' => '\GlpiPlugin\Gdmsintegration\Menu',
    ];

    Plugin::registerClass(Config::class);
    Plugin::registerClass(Device::class, ['addtabon' => ['NetworkEquipment', 'Phone']]);
    Plugin::registerClass(History::class);
    Plugin::registerClass(Link::class);
}
