<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

$read = static function (string $relative) use ($root): string {
    $path = $root . DIRECTORY_SEPARATOR . $relative;
    if (!is_file($path)) {
        throw new RuntimeException(sprintf('Required file not found: %s', $relative));
    }

    $content = file_get_contents($path);
    if (!is_string($content)) {
        throw new RuntimeException(sprintf('Unable to read file: %s', $relative));
    }

    return $content;
};

$expect = static function (bool $condition, string $message) use (&$errors): void {
    if (!$condition) {
        $errors[] = $message;
    }
};

// Load the plugin's own metadata instead of expecting a particular release
// number or a hard-coded PHP/GLPI compatibility range in this test.
require_once $root . DIRECTORY_SEPARATOR . 'setup.php';
$metadata = plugin_version_gdmsintegration();
$version = trim((string) ($metadata['version'] ?? ''));
$name = trim((string) ($metadata['name'] ?? ''));
$requirements = is_array($metadata['requirements'] ?? null) ? $metadata['requirements'] : [];
$phpMinimum = trim((string) ($requirements['php']['min'] ?? ''));
$glpiMinimum = trim((string) ($requirements['glpi']['min'] ?? ''));
$glpiMaximum = trim((string) ($requirements['glpi']['max'] ?? ''));

$expect(
    preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $version) === 1,
    'Plugin metadata must expose a valid semantic version.'
);
$expect($name !== '', 'Plugin metadata must expose a non-empty name.');
$expect(
    preg_match('/^\d+\.\d+(?:\.\d+)?$/', $phpMinimum) === 1,
    'Plugin metadata must expose a valid minimum PHP version.'
);
$expect(
    preg_match('/^\d+\.\d+(?:\.\d+)?$/', $glpiMinimum) === 1
    && preg_match('/^\d+\.\d+(?:\.\d+)?$/', $glpiMaximum) === 1
    && version_compare($glpiMinimum, $glpiMaximum, '<='),
    'Plugin metadata must expose a valid, ordered GLPI compatibility range.'
);

$xml = $read('plugin.xml');
$changelog = $read('CHANGELOG.md');
$releaseWorkflow = $read('.github/workflows/release.yml');
$packager = $read('scripts/package.sh');
$visUpdater = $read('scripts/update-vis-network.sh');
$visBuilder = $read('scripts/build-vis-network-from-lock.sh');
$dependabot = $read('.github/dependabot.yml');

$expect(
    !str_contains($packager, '"$ROOT/config.png"')
        && !str_contains($packager, '"$ROOT/user.png"'),
    'The installation packager must not copy config.png or user.png from the repository root.'
);
$expect(
    str_contains($packager, 'config|user')
        && str_contains($releaseWorkflow, 'config|user'),
    'Both package and release validation must reject config.png and user.png in the final ZIP.'
);
$ciWorkflow = $read('.github/workflows/ci.yml');
$runtimeTest = $read('tests/vis_network_manifest_regression.php');
$readme = $read('README.md');
$syncWorkflow = $read('.github/workflows/sync-vis-network.yml');

$expect(
    str_contains($visUpdater, 'LOCK_ROOT_VERSION')
        && str_contains($visUpdater, 'LOCK_PACKAGE_VERSION')
        && str_contains($visUpdater, 'npm install --save-exact')
        && str_contains($visUpdater, 'scripts/build-vis-network-from-lock.sh')
        && str_contains($visBuilder, 'npm ci --ignore-scripts --no-audit')
        && str_contains($visBuilder, 'npm audit --audit-level=moderate')
        && str_contains($visBuilder, 'NODE_MODULES="$ROOT/node_modules/vis-network"')
        && str_contains($visBuilder, 'standalone/umd/vis-network.min.js'),
    'The updater must repair package.json and both lockfile fields; the lockfile builder must install, audit and bundle the exact pinned package.'
);
$expect(
    str_contains($packager, 'tests/vis_network_manifest_regression.php')
        && !str_contains($packager, 'scripts/update-vis-network.sh')
        && !str_contains($packager, 'npm view vis-network'),
    'ZIP packaging must validate the committed runtime and must not resolve or replace npm latest at build time.'
);
$releaseBuildPosition = strpos($releaseWorkflow, '- name: Build and audit the pinned browser runtime from the lockfile');
$releaseSourceGuardPosition = strpos($releaseWorkflow, '- name: Verify release tag contains the generated vis-network runtime');
$releaseRuntimeValidationPosition = strpos($releaseWorkflow, '- name: Verify generated vis-network runtime');
$releasePackagePosition = strpos($releaseWorkflow, 'bash scripts/package.sh "$dist"');
$expect(
    str_contains($releaseWorkflow, 'bash scripts/build-vis-network-from-lock.sh')
        && $releaseBuildPosition !== false
        && $releaseSourceGuardPosition !== false
        && $releaseRuntimeValidationPosition !== false
        && $releasePackagePosition !== false
        && $releaseBuildPosition < $releaseSourceGuardPosition
        && $releaseSourceGuardPosition < $releaseRuntimeValidationPosition
        && $releaseRuntimeValidationPosition < $releasePackagePosition
        && str_contains($releaseWorkflow, 'for file in "${generated_files[@]}"; do')
        && str_contains($releaseWorkflow, 'git cat-file -e "HEAD:$file" 2>/dev/null')
        && str_contains($releaseWorkflow, 'git diff --exit-code HEAD -- "${generated_files[@]}"')
        && strpos($releaseWorkflow, 'git cat-file -e "HEAD:$file" 2>/dev/null') < strpos($releaseWorkflow, 'git diff --exit-code HEAD -- "${generated_files[@]}"')
        && !str_contains($releaseWorkflow, 'scripts/update-vis-network.sh')
        && !str_contains($releaseWorkflow, 'npm view vis-network')
        && !str_contains($releaseWorkflow, 'npm install --save-exact'),
    'Release publication must reject stale committed runtime files before validating and packaging the generated lockfile runtime.'
);
$ciBuildPosition = strpos($ciWorkflow, '- name: Build and audit the exact pinned vis-network runtime');
$ciSourceGuardPosition = strpos($ciWorkflow, '- name: Verify committed vis-network runtime matches the lockfile');
$ciVerifyPosition = strpos($ciWorkflow, '- name: Verify bundled vis-network manifest');
$expect(
    str_contains($ciWorkflow, 'bash scripts/build-vis-network-from-lock.sh')
        && $ciBuildPosition !== false
        && $ciSourceGuardPosition !== false
        && $ciVerifyPosition !== false
        && $ciBuildPosition < $ciSourceGuardPosition
        && $ciSourceGuardPosition < $ciVerifyPosition
        && str_contains($ciWorkflow, 'github.event_name == \'workflow_dispatch\' || github.event_name == \'pull_request\' || github.event_name == \'push\'')
        && str_contains($ciWorkflow, 'for file in "${generated_files[@]}"; do')
        && str_contains($ciWorkflow, 'git cat-file -e "HEAD:$file" 2>/dev/null')
        && str_contains($ciWorkflow, 'git diff --exit-code HEAD -- "${generated_files[@]}"')
        && strpos($ciWorkflow, 'git cat-file -e "HEAD:$file" 2>/dev/null') < strpos($ciWorkflow, 'git diff --exit-code HEAD -- "${generated_files[@]}"')
        && str_contains($ciWorkflow, 'PR_BASE_SHA')
        && !str_contains($ciWorkflow, 'git diff --quiet "$PR_BASE_SHA"...HEAD -- package.json package-lock.json')
        && !str_contains($ciWorkflow, 'bash scripts/update-vis-network.sh'),
    'Pull-request CI must reject a dependency update whose committed README, bundle, manifest or notices differ from the lockfile-generated runtime.'
);
$packageManifest = json_decode($read('package.json'), true);
$packageLock = json_decode($read('package-lock.json'), true);
$visNetworkPin = is_array($packageManifest)
    ? (string) ($packageManifest['dependencies']['vis-network'] ?? '')
    : '';
$lockRootPin = is_array($packageLock)
    ? (string) ($packageLock['packages']['']['dependencies']['vis-network'] ?? '')
    : '';
$lockResolvedPin = is_array($packageLock)
    ? (string) ($packageLock['packages']['node_modules/vis-network']['version'] ?? '')
    : '';
$expect(
    $visNetworkPin !== ''
        && $lockRootPin === $visNetworkPin
        && $lockResolvedPin === $visNetworkPin,
    'package.json and both package-lock.json vis-network version fields must match exactly.'
);
$expect(
    str_contains($runtimeTest, '$lockRootVersion')
        && str_contains($runtimeTest, '$lockPackageVersion')
        && str_contains($runtimeTest, 'package-lock.json must match package.json'),
    'The runtime regression must exercise both lockfile version fields.'
);
$expect(
    str_contains($packager, 'ARCHIVE_LISTING="$(unzip -Z1 "$ARCHIVE")"')
        && !str_contains($packager, 'unzip -Z1 "$ARCHIVE" | grep'),
    'The package script must read the complete ZIP listing before evaluating forbidden-path guards.'
);
$expect(
    str_contains($syncWorkflow, 'contents: write')
        && str_contains($syncWorkflow, 'pull-requests: write')
        && str_contains($syncWorkflow, 'actions: write')
        && str_contains($syncWorkflow, 'scripts/update-vis-network.sh')
        && str_contains($syncWorkflow, 'git push --force origin "HEAD:refs/heads/$branch"')
        && str_contains($syncWorkflow, 'git fetch --no-tags origin "refs/heads/$branch"')
        && str_contains($syncWorkflow, 'existing_pr_number')
        && str_contains($syncWorkflow, 'existing_pr_draft')
        && str_contains($syncWorkflow, 'gh pr create')
        && str_contains($syncWorkflow, 'gh workflow run ci.yml --ref')
        && str_contains($syncWorkflow, 'gh workflow run security.yml --ref')
        && str_contains($syncWorkflow, 'gh run watch "$run_id" --exit-status')
        && str_contains($syncWorkflow, 'headRefOid')
        && str_contains($syncWorkflow, 'gh pr ready "$UPDATE_PR_NUMBER"')
        && !str_contains($syncWorkflow, 'actions/upload-artifact@'),
    'The scheduled updater must resume version-scoped drafts, run both required validations and promote only the verified PR head.'
);
$expect(
    preg_match('/vis-network` (\\d+\\.\\d+\\.\\d+) runtime/', $readme, $readmeRuntimeVersion) === 1
        && ($readmeRuntimeVersion[1] ?? '') === $visNetworkPin,
    'README third-party asset documentation must match the committed vis-network runtime pin.'
);
$expect(
    str_contains($dependabot, 'package-ecosystem: npm')
        && preg_match('/package-ecosystem: npm\\s+directory: \/\\s+schedule:\\s+interval: daily/s', $dependabot) === 1,
    'Dependabot must check npm dependencies daily so package and lockfile updates are proposed promptly.'
);

$expect(
    preg_match('/<name>\s*([^<]+)\s*<\/name>/i', $xml, $xmlName) === 1
    && trim($xmlName[1]) === $name,
    'plugin.xml name must match the name returned by plugin_version_gdmsintegration().'
);

$pluginKey = basename($root);
$expect(
    preg_match('/<key>\s*([^<]+)\s*<\/key>/i', $xml, $keyMatch) === 1
    && trim($keyMatch[1]) === $pluginKey,
    'plugin.xml key must match the plugin directory name.'
);

preg_match_all('/<num>\s*([^<]+)\s*<\/num>/i', $xml, $versionEntries);
$expect(
    in_array($version, array_map('trim', $versionEntries[1] ?? []), true),
    'plugin.xml version entries must include the version declared by plugin metadata.'
);
$expect(
    str_contains($xml, $pluginKey . '-' . $version . '.zip'),
    'plugin.xml version entry must reference the package for the current metadata version.'
);
$expect(
    preg_match_all('/<compatibility>\s*([^<]+)\s*<\/compatibility>/i', $xml, $compatibilityEntries) > 0
    && count(array_filter(array_map('trim', $compatibilityEntries[1] ?? []))) > 0,
    'plugin.xml must declare at least one non-empty GLPI compatibility entry.'
);
$expect(
    preg_match('/^\s*##\s+\[' . preg_quote($version, '/') . '\]/m', $changelog) === 1,
    'CHANGELOG.md must contain an entry for the current plugin metadata version.'
);

$runtimeBuildPosition = strpos($releaseWorkflow, 'bash scripts/build-vis-network-from-lock.sh');
$runtimeValidationPosition = strpos($releaseWorkflow, '- name: Verify generated vis-network runtime');
$runtimeValidationCommandPosition = strpos($releaseWorkflow, 'php tests/vis_network_manifest_regression.php');
$packagePosition = strpos($releaseWorkflow, 'bash scripts/package.sh "$dist"');
$expect(
    $runtimeBuildPosition !== false
        && $runtimeValidationPosition !== false
        && $runtimeValidationCommandPosition !== false
        && $packagePosition !== false
        && $runtimeBuildPosition < $runtimeValidationPosition
        && $runtimeValidationPosition < $runtimeValidationCommandPosition
        && $runtimeValidationCommandPosition < $packagePosition,
    'The release workflow must regenerate the exact pinned runtime, validate its manifest and checksum, and only then create the installation ZIP.'
);

// Validate the plugin's stable public layout, not a list of every implementation
// file. Individual features are covered by behavioral tests and the packager.
$requiredFiles = [
    'CHANGELOG.md',
    'LICENSE',
    'README.md',
    'THIRD-PARTY-NOTICES.md',
    'package.json',
    'package-lock.json',
    'scripts/update-vis-network.sh',
    'hook.php',
    'plugin.xml',
    'setup.php',
    'src/API.php',
    'src/Config.php',
    'src/Sync.php',
    'src/Service/FirmwareService.php',
    'templates/config_form.html.twig',
    'templates/dashboard.html.twig',
    'src/Service/PbxAssociationResolver.php',
    'public/js/config.js',
    'public/js/dashboard.js',
    'public/js/vis-network.manifest.json',
    'tests/pbx_association_regression.php',
    'tests/gdms_rate_limit_regression.php',
    'tests/timestamp_schema_regression.php',
];

foreach ($requiredFiles as $relative) {
    $expect(
        is_file($root . DIRECTORY_SEPARATOR . $relative),
        sprintf('Required plugin component is missing: %s', $relative)
    );
}

foreach (['locales', 'public/js', 'src/Controller', 'src/Service', 'templates'] as $relative) {
    $expect(
        is_dir($root . DIRECTORY_SEPARATOR . $relative),
        sprintf('Required plugin directory is missing: %s', $relative)
    );
}

$translationSources = glob($root . DIRECTORY_SEPARATOR . 'locales' . DIRECTORY_SEPARATOR . '*.po') ?: [];
$expect($translationSources !== [], 'At least one gettext translation source (.po) must be present.');
foreach ($translationSources as $translationSource) {
    $compiledCatalog = substr($translationSource, 0, -3) . '.mo';
    $expect(
        is_file($compiledCatalog),
        sprintf('Compiled translation catalog is missing for %s.', basename($translationSource))
    );
}

foreach (['composer.json', 'composer.lock', 'vendor'] as $relative) {
    $expect(
        !file_exists($root . DIRECTORY_SEPARATOR . $relative),
        sprintf('Unexpected Composer runtime dependency found at plugin root: %s', $relative)
    );
}

if ($errors !== []) {
    fwrite(STDERR, "Release validation failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

fwrite(STDOUT, sprintf(
    "Plugin metadata and source layout are valid (%s).\n",
    $version
));
