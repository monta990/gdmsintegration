<?php

declare(strict_types=1);

use GlpiPlugin\Gdmsintegration\API;
use GlpiPlugin\Gdmsintegration\Service\DashboardService;
use GlpiPlugin\Gdmsintegration\Sync;

// Minimal gettext stand-in for this isolated, dependency-free regression test.
if (!function_exists('__')) {
    function __(string $message, ?string $domain = null): string
    {
        return [
            'Registered' => 'Registrado',
            'Unregistered' => 'No registrado',
            'Unknown' => 'Desconocido',
        ][$message] ?? $message;
    }
}

if (!class_exists('CommonGLPI')) {
    class CommonGLPI
    {
    }
}

require_once __DIR__ . '/../src/Service/PbxAssociationResolver.php';
require_once __DIR__ . '/../src/API.php';
require_once __DIR__ . '/../src/Sync.php';
require_once __DIR__ . '/../src/Service/DashboardService.php';

$checks = 0;
$expect = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

// Representative GDMS shape from the supplied production log: accountNumber
// is sibling metadata, while sipAccountInfoList contains the actual line.
$snapshot = [
    'info_ok' => true,
    'status_ok' => true,
    'info' => [
        'data' => [
            'accountNumber' => 4,
            'sipAccountInfoList' => [[
                'sipAccountId' => 'line-1004',
                'sipUserId' => '1004',
                'sipServer' => '172.16.0.77',
            ]],
        ],
    ],
    'status' => [
        'data' => [
            'accountStatus' => 1,
            'sipAccountInfoList' => [[
                'sipUserId' => '1004',
                'sipServer' => '172.16.0.77',
                'accountStatus' => 'Up',
            ]],
        ],
    ],
];

$summary = API::gdmsSummarizeSipSnapshot($snapshot);
$expect($summary['account_count'] === 1, 'accountNumber metadata must not create a phantom SIP account.');
$expect($summary['registered_count'] === 1, 'The real SIP line must remain registered.');
$aggregateSipStatus = new ReflectionMethod(DashboardService::class, 'summarizeSipAccountStatus');
$expect($aggregateSipStatus->invoke(null, $summary['accounts']) === 'registered', 'Removing the metadata row must restore the registered device-level SIP state.');

// Device-level inventory status is refreshed on every sync. The detailed SIP
// account snapshot can remain cached for six hours, so it must not overwrite a
// newer inventory observation when the two sources disagree.
$resolveDisplaySipStatus = new ReflectionMethod(DashboardService::class, 'resolveSipStatusForDisplay');
$cachedRegisteredAccount = [['status' => 'Up']];
$cachedUnregisteredAccount = [['status' => 'Down']];
$expect(
    $resolveDisplaySipStatus->invoke(null, 'unregistered', $cachedRegisteredAccount) === 'unregistered',
    'A newer unregistered inventory state must override a stale registered SIP snapshot.'
);
$expect(
    $resolveDisplaySipStatus->invoke(null, 'registered', $cachedUnregisteredAccount) === 'registered',
    'A newer registered inventory state must override a stale unregistered SIP snapshot.'
);
$expect(
    $resolveDisplaySipStatus->invoke(null, 'unknown', $cachedRegisteredAccount) === 'unknown',
    'A non-empty newer unknown inventory state must not be replaced by an older registered snapshot.'
);
$expect(
    $resolveDisplaySipStatus->invoke(null, '', $cachedRegisteredAccount) === 'registered',
    'A cached account snapshot must provide aggregate status when inventory has no SIP status.'
);
$expect(
    $resolveDisplaySipStatus->invoke(null, '  ', []) === '',
    'An empty inventory state and no account details must remain empty rather than inventing a state.'
);
$expect($summary['primary_extension'] === '1004', 'The dialable extension must be taken from sipUserId.');

$ambiguousStatus = API::gdmsSummarizeSipSnapshot([
    'info_ok' => true,
    'status_ok' => true,
    'info' => ['data' => ['sipAccountInfoList' => [
        ['accountIndex' => 1, 'sipAccountId' => 'line-a', 'sipUserId' => '2301', 'sipServer' => 'pbx.example', 'registrationStatus' => 'Unregistered'],
        ['accountIndex' => 2, 'sipAccountId' => 'line-b', 'sipUserId' => '2301', 'sipServer' => 'pbx.example', 'registrationStatus' => 'Offline'],
    ]]],
    'status' => ['data' => [
        'sipUserId' => '2301',
        'sipServer' => 'pbx.example',
        'registrationStatus' => 'Registered',
    ]],
]);
$expect(($ambiguousStatus['accounts'][0]['status'] ?? '') === 'Unregistered', 'An unindexed status matching two accounts equally must not update the first one.');
$expect(($ambiguousStatus['accounts'][1]['status'] ?? '') === 'Offline', 'An ambiguous unindexed status must not update the other candidate account.');
$expect($summary['accounts'][0]['extension'] === '1004', 'Only the configured extension may appear in account rows.');
$expect(!in_array('4', array_column($summary['accounts'], 'extension'), true), 'The accountNumber value must not be shown as an extension.');

// A response-level accountNumber without account rows is metadata, not an account.
$emptyAccounts = API::gdmsSummarizeSipSnapshot([
    'info_ok' => true,
    'info' => ['data' => ['accountNumber' => 4, 'sipAccountInfoList' => []]],
    'status' => ['data' => ['accountStatus' => 1, 'sipAccountInfoList' => []]],
]);
$expect($emptyAccounts['account_count'] === 0, 'A response-level accountNumber must not create an account by itself.');
$expect($emptyAccounts['primary_extension'] === '', 'A response-level accountNumber must not become the primary extension.');

$extractSipAssignment = new ReflectionMethod(Sync::class, 'extractSipAssignment');
$legacyAssignment = $extractSipAssignment->invoke(null, [
    'sipAccounts' => ['accountNumber' => 4],
]);
$expect(($legacyAssignment['extension'] ?? '') === '', 'Legacy SIP identity fallback must not promote accountNumber to an extension.');

$display = DashboardService::enrichSipAccountsForDisplay($summary['accounts'], []);
$expect(($display[0]['status_label'] ?? '') === 'Registrado', 'Provider status Up must be translated in the dashboard tooltip.');
$mixedSipStatus = $aggregateSipStatus->invoke(null, [
    ['status' => 'Up'],
    ['status' => ''],
]);
$expect($mixedSipStatus === 'unknown', 'A genuine configured line with unknown status must not be reported as fully registered.');

$unknownDisplay = DashboardService::enrichSipAccountsForDisplay([['extension' => '1005', 'status' => '']], []);
$expect(($unknownDisplay[0]['status_label'] ?? '') === 'Desconocido', 'Missing registration status must use the translated unknown label.');

$negativeDisplay = DashboardService::enrichSipAccountsForDisplay([['extension' => '1006', 'status' => 'Down']], []);
$expect(($negativeDisplay[0]['status_label'] ?? '') === 'No registrado', 'Down status must use the translated unregistered label.');

printf("PASS: %d SIP account metadata / status-label regression assertions\n", $checks);
