<?php

declare(strict_types=1);

use GlpiPlugin\Gdmsintegration\Service\CsrfToken;

require_once dirname(__DIR__) . '/src/Service/CsrfToken.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assert(
    CsrfToken::forVersion('11.0.0', static fn (): string => 'glpi11-token') === 'glpi11-token',
    'GLPI 11 must receive the legacy CSRF token.',
);
$assert(
    CsrfToken::forVersion('12.0.0', static function (): string {
        throw new RuntimeException('Legacy token provider must not run on GLPI 12.');
    }) === '',
    'GLPI 12 must not invoke the removed legacy token API.',
);
$assert(
    CsrfToken::forVersion('13.1.0', static function (): string {
        throw new RuntimeException('Legacy token provider must not run on GLPI 13.');
    }) === '',
    'GLPI 13 must not invoke the removed legacy token API.',
);

$root = dirname(__DIR__);
$configService = file_get_contents($root . '/src/Service/ConfigService.php');
$dashboardService = file_get_contents($root . '/src/Service/DashboardService.php');
$configTemplate = file_get_contents($root . '/templates/config_form.html.twig');
$dashboardTemplate = file_get_contents($root . '/templates/dashboard.html.twig');
$configJs = file_get_contents($root . '/public/js/config.js');
$dashboardJs = file_get_contents($root . '/public/js/dashboard.js');
$setup = file_get_contents($root . '/setup.php');
$csrfProvider = file_get_contents($root . '/src/Service/CsrfToken.php');

foreach ([
    'configuration service' => $configService,
    'dashboard service' => $dashboardService,
    'configuration template' => $configTemplate,
    'dashboard template' => $dashboardTemplate,
    'configuration JavaScript' => $configJs,
    'dashboard JavaScript' => $dashboardJs,
    'plugin setup' => $setup,
    'CSRF provider' => $csrfProvider,
] as $label => $source) {
    $assert(is_string($source), 'Could not read ' . $label . '.');
}

$assert(
    !str_contains($csrfProvider, 'Session::getNewCSRFToken()')
        && str_contains($csrfProvider, "implode('::', ['Session', 'getNewCSRFToken'])")
        && str_contains($csrfProvider, 'is_callable($legacyMethod)')
        && str_contains($csrfProvider, 'call_user_func($legacyMethod)'),
    'Legacy CSRF access must be dynamically guarded so GLPI 12/13 static analysis does not resolve a removed API.',
);

$assert(
    !str_contains($configService, 'Session::getNewCSRFToken()')
        && str_contains($configService, 'CsrfToken::get()')
        && str_contains($configService, 'CsrfToken::isRequired()'),
    'Configuration service must use the version-aware provider for all legacy token handling.',
);
$assert(
    substr_count($configTemplate, '{% if csrf_') >= 3
        && str_contains($configTemplate, 'data-gdms-legacy-csrf='),
    'Configuration forms must render hidden legacy token fields only when a token exists.',
);
$assert(
    str_contains($dashboardService, 'CsrfToken::isRequired()')
        && str_contains($dashboardTemplate, 'data-gdms-legacy-csrf='),
    'Dashboard must explicitly expose whether the legacy CSRF mechanism is required.',
);
$assert(
    str_contains($configJs, "if (token)")
        && str_contains($configJs, "requestHeaders['X-Glpi-Csrf-Token'] = token"),
    'Configuration AJAX must send the legacy header only when GLPI 11 supplied a token.',
);
$assert(
    str_contains($dashboardJs, "if (!marker) return '';")
        && str_contains($dashboardJs, "if (token) headers['X-Glpi-Csrf-Token'] = token")
        && substr_count($dashboardJs, 'addLegacyCsrfHeader(') >= 5,
    'All dashboard AJAX operations must omit legacy CSRF headers on GLPI 12+.',
);
$assert(
    str_contains($setup, "version_compare(GLPI_VERSION, '12.0.0', '<')")
        && str_contains($setup, "['csrf_compliant']['gdmsintegration']"),
    'The legacy GLPI 11 csrf_compliant hook must remain version-gated.',
);

fwrite(STDOUT, sprintf("PASS: %d CSRF compatibility regression checks.\n", $checks));
