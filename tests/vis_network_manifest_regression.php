<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$packagePath = $root . '/package.json';
$package = is_file($packagePath) ? json_decode((string) file_get_contents($packagePath), true) : null;
$pinnedVersion = is_array($package) ? (string) ($package['dependencies']['vis-network'] ?? '') : '';
$lockPath = $root . '/package-lock.json';
$lock = is_file($lockPath) ? json_decode((string) file_get_contents($lockPath), true) : null;
$lockRootVersion = is_array($lock)
    ? (string) ($lock['packages']['']['dependencies']['vis-network'] ?? '')
    : '';
$lockPackageVersion = is_array($lock)
    ? (string) ($lock['packages']['node_modules/vis-network']['version'] ?? '')
    : '';
if (preg_match('/^\\d+\\.\\d+\\.\\d+$/', $pinnedVersion) !== 1) {
    throw new RuntimeException('package.json must pin an exact vis-network version.');
}
if ($lockRootVersion !== $pinnedVersion || $lockPackageVersion !== $pinnedVersion) {
    throw new RuntimeException(sprintf(
        'package-lock.json must match package.json in both dependency fields (root=%s, package=%s, pin=%s).',
        $lockRootVersion,
        $lockPackageVersion,
        $pinnedVersion,
    ));
}

$manifestPath = $root . '/public/js/vis-network.manifest.json';
$bundlePath = $root . '/public/js/vis-network.min.js';
$manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
if (!is_array($manifest)) {
    throw new RuntimeException('vis-network manifest is missing or invalid.');
}
if (($manifest['name'] ?? null) !== 'vis-network' || ($manifest['version'] ?? null) !== $pinnedVersion) {
    throw new RuntimeException('vis-network manifest version must match the exact package.json dependency.');
}
if (($manifest['license'] ?? null) !== '(Apache-2.0 OR MIT)') {
    throw new RuntimeException('vis-network dual license is not documented.');
}
$sha = (string) ($manifest['sha256'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/', $sha)) {
    throw new RuntimeException('vis-network manifest does not include a generated SHA-256 digest.');
}
if (!is_file($bundlePath) || !hash_equals($sha, hash_file('sha256', $bundlePath) ?: '')) {
    throw new RuntimeException('vis-network bundle does not match its manifest SHA-256 digest.');
}

$updaterScript = (string) file_get_contents($root . '/scripts/update-vis-network.sh');
$builderScript = (string) file_get_contents($root . '/scripts/build-vis-network-from-lock.sh');
$packagerScript = (string) file_get_contents($root . '/scripts/package.sh');
$syncWorkflow = (string) file_get_contents($root . '/.github/workflows/sync-vis-network.yml');
foreach ([
    'npm view vis-network dist-tags.latest',
    'npm install --save-exact',
    'scripts/build-vis-network-from-lock.sh',
] as $requiredUpdaterBehavior) {
    if (!str_contains($updaterScript, $requiredUpdaterBehavior)) {
        throw new RuntimeException('vis-network updater is missing required latest-version synchronization behavior: ' . $requiredUpdaterBehavior);
    }
}
foreach ([
    'LOCK_ROOT_VERSION',
    'LOCK_PACKAGE_VERSION',
    'npm ci --ignore-scripts --no-audit',
    'npm audit --audit-level=moderate',
    'standalone/umd/vis-network.min.js',
    'README_FILE="$ROOT/README.md"',
    'The NOC topology uses the exact-pinned',
] as $requiredBuilderBehavior) {
    if (!str_contains($builderScript, $requiredBuilderBehavior)) {
        throw new RuntimeException('vis-network lockfile builder is missing required build behavior: ' . $requiredBuilderBehavior);
    }
}
if (str_contains($builderScript, 'npm view vis-network') || str_contains($builderScript, 'npm install --save-exact')) {
    throw new RuntimeException('The lockfile builder must never resolve or change the selected dependency version.');
}
$dependabot = (string) file_get_contents($root . '/.github/dependabot.yml');
foreach ([
    'dependency-name: "vis-network"',
    'versions: ["*"]',
] as $requiredDependabotRule) {
    if (!str_contains($dependabot, $requiredDependabotRule)) {
        throw new RuntimeException('Dependabot must leave vis-network updates to the coordinated runtime updater.');
    }
}

foreach ([
    'cron: "17 9 * * 1"',
    'workflow_dispatch:',
    'contents: write',
    'pull-requests: write',
    'actions: write',
    'scripts/update-vis-network.sh',
    'git add package.json package-lock.json public/js/vis-network.min.js public/js/vis-network.manifest.json THIRD-PARTY-NOTICES.md',
    'gh pr create',
    '--draft',
    'gh workflow run ci.yml --ref',
    'gh workflow run security.yml --ref',
    'gh run watch',
    'gh pr ready',
] as $requiredWorkflowBehavior) {
    if (!str_contains($syncWorkflow, $requiredWorkflowBehavior)) {
        throw new RuntimeException('The scheduled vis-network updater is missing required guarded-PR behavior: ' . $requiredWorkflowBehavior);
    }
}
if (str_contains($syncWorkflow, 'pull_request:') || str_contains($syncWorkflow, 'actions/upload-artifact@')) {
    throw new RuntimeException('The vis-network updater must create a complete reviewed PR, not only publish an unattached runtime artifact.');
}

$ciWorkflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
$ciBuildPosition = strpos($ciWorkflow, 'bash scripts/build-vis-network-from-lock.sh');
$ciVerifyPosition = strpos($ciWorkflow, 'php tests/vis_network_manifest_regression.php');
if (
    $ciBuildPosition === false
    || $ciVerifyPosition === false
    || $ciBuildPosition >= $ciVerifyPosition
) {
    throw new RuntimeException('CI must regenerate and audit the exact pinned runtime before checking its manifest and checksum.');
}
if (
    !str_contains($packagerScript, 'tests/vis_network_manifest_regression.php')
    || str_contains($packagerScript, 'scripts/update-vis-network.sh')
    || str_contains($packagerScript, 'npm view vis-network')
) {
    throw new RuntimeException('The ZIP packager must validate and ship the committed vis-network runtime without resolving a live npm dist-tag.');
}
$releaseWorkflow = (string) file_get_contents($root . '/.github/workflows/release.yml');
$releaseBuildPosition = strpos($releaseWorkflow, 'bash scripts/build-vis-network-from-lock.sh');
$releaseVerifyPosition = strpos($releaseWorkflow, 'php tests/vis_network_manifest_regression.php');
if (
    $releaseBuildPosition === false
    || $releaseVerifyPosition === false
    || $releaseBuildPosition >= $releaseVerifyPosition
    || str_contains($releaseWorkflow, 'scripts/update-vis-network.sh')
    || str_contains($releaseWorkflow, 'npm view vis-network')
    || str_contains($releaseWorkflow, 'npm install --save-exact')
) {
    throw new RuntimeException('The release workflow must build the exact lockfile runtime before verification and must not resolve a floating npm version.');
}

$setup = (string) file_get_contents($root . '/setup.php');
$visScriptPosition = strpos($setup, "'js/vis-network.min.js'");
$dashboardScriptPosition = strpos($setup, "'js/dashboard.js'");
if (
    $visScriptPosition === false
    || $dashboardScriptPosition === false
    || $visScriptPosition >= $dashboardScriptPosition
) {
    throw new RuntimeException('setup.php must register vis-network before the dashboard script.');
}
$noticesPath = $root . '/THIRD-PARTY-NOTICES.md';
$notices = is_file($noticesPath) ? (string) file_get_contents($noticesPath) : '';
$noticeChecks = [
    'release heading' => str_contains($notices, '## vis-network ' . $pinnedVersion),
    'standalone runtime description' => str_contains($notices, 'standalone UMD build of vis-network ' . $pinnedVersion),
    'npm package URL' => str_contains($notices, 'https://www.npmjs.com/package/vis-network/v/' . $pinnedVersion),
    'Apache license reference' => str_contains($notices, 'complete Apache License 2.0 text distributed with vis-network ' . $pinnedVersion),
    'MIT license reference' => str_contains($notices, 'complete MIT license text distributed with vis-network ' . $pinnedVersion),
];
$missingNoticeChecks = array_keys(array_filter($noticeChecks, static fn (bool $passed): bool => !$passed));
if ($missingNoticeChecks !== []) {
    throw new RuntimeException(
        'Third-party notice metadata does not match the pinned vis-network runtime: '
        . implode(', ', $missingNoticeChecks)
    );
}
$normalizedNotices = preg_replace('/\\s+/', ' ', $notices) ?? $notices;
foreach ([
    'Apache License',
    'Version 2.0, January 2004',
    'END OF TERMS AND CONDITIONS',
    'The MIT License (MIT)',
    'Copyright (c) 2014-2017 Almende B.V.',
    'all copies or substantial portions of the Software',
] as $requiredNoticeText) {
    if (!str_contains($normalizedNotices, $requiredNoticeText)) {
        throw new RuntimeException('Third-party notices are missing license text: ' . $requiredNoticeText);
    }
}
foreach ([
    $root . '/public/js/vis-network.LICENSE-APACHE-2.0',
    $root . '/public/js/vis-network.LICENSE-MIT',
] as $legacyLicenseCopy) {
    if (is_file($legacyLicenseCopy)) {
        throw new RuntimeException('Legacy generated license copy must not remain under public/js.');
    }
}

fwrite(STDOUT, "PASS: pinned vis-network manifest, checksum, load order and consolidated license notices verified.\\n");