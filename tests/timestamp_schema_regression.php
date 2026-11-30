<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$hookPath = $root . DIRECTORY_SEPARATOR . 'hook.php';
$hook = file_get_contents($hookPath);

if (!is_string($hook)) {
    fwrite(STDERR, "Unable to read hook.php for timestamp schema validation.\n");
    exit(1);
}

$errors = [];
$expect = static function (bool $condition, string $message) use (&$errors): void {
    if (!$condition) {
        $errors[] = $message;
    }
};

// Match deprecated types across CREATE TABLE declarations and both migration
// field-map forms: scalar values and one-element arrays.
$deprecatedPattern = <<<'REGEX'
~(?:\x60[A-Za-z0-9_]+\x60\s+|['"][A-Za-z0-9_]+['"]\s*=>\s*(?:\[\s*)?['"]\s*)DATETIME\b~i
REGEX;

// Keep representative schema formats as fixtures so the matcher itself is
// tested, including the array-wrapped format used by $configFields in hook.php.
$schemaFixtures = [
    'CREATE TABLE column' => chr(96) . 'last_sync_at' . chr(96) . ' DATETIME NULL DEFAULT NULL',
    'scalar migration field map' => "'last_sync_at' => 'DATETIME NULL DEFAULT NULL'",
    'array-wrapped migration field map' => "'last_sync_at' => ['DATETIME NULL DEFAULT NULL']",
];
foreach ($schemaFixtures as $fixtureName => $schemaDeclaration) {
    $expect(
        preg_match($deprecatedPattern, $schemaDeclaration) === 1,
        sprintf('Deprecated DATETIME matcher did not recognize the %s format.', $fixtureName),
    );
}
$expect(
    preg_match($deprecatedPattern, "'last_sync_at' => ['TIMESTAMP NULL DEFAULT NULL']") === 0,
    'Deprecated DATETIME matcher must not reject TIMESTAMP field-map declarations.',
);

preg_match_all($deprecatedPattern, $hook, $deprecatedMatches);
$expect(
    ($deprecatedMatches[0] ?? []) === [],
    'Plugin schema must not declare DATETIME columns: ' . implode(', ', $deprecatedMatches[0] ?? []),
);

// Clean installations must create the SIP check timestamp using TIMESTAMP.
$createPattern = <<<'REGEX'
~\x60sip_accounts_checked_at\x60\s+TIMESTAMP\s+NULL\s+DEFAULT\s+NULL~i
REGEX;
$expect(
    preg_match($createPattern, $hook) === 1,
    'The devices CREATE TABLE definition must create sip_accounts_checked_at as TIMESTAMP.',
);

// Newly added fields must use the same type.
$additionPattern = <<<'REGEX'
~['"]sip_accounts_checked_at['"]\s*=>\s*['"]TIMESTAMP\s+NULL\s+DEFAULT\s+NULL['"]~i
REGEX;
$expect(
    preg_match($additionPattern, $hook) === 1,
    'The device migration field map must add sip_accounts_checked_at as TIMESTAMP.',
);

// Existing installations must receive an in-place migration as well.
$conversionPattern = <<<'REGEX'
~->changeField\s*\(\s*['"]glpi_plugin_gdmsintegration_devices['"]\s*,\s*['"]sip_accounts_checked_at['"]\s*,\s*['"]sip_accounts_checked_at['"]\s*,\s*['"]TIMESTAMP\s+NULL\s+DEFAULT\s+NULL['"]~is
REGEX;
$expect(
    preg_match($conversionPattern, $hook) === 1,
    'Existing sip_accounts_checked_at columns must be converted to TIMESTAMP during plugin update.',
);

if ($errors !== []) {
    fwrite(STDERR, "Timestamp schema regression failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

fwrite(STDOUT, "Timestamp schema regression: array-wrapped migration fields and all schema timestamp checks passed.\n");
