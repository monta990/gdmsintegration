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

// Detect deprecated DATETIME declarations in CREATE TABLE SQL and Migration
// field maps, without flagging comments or ordinary PHP date/time variables.
$deprecatedPattern = <<<'REGEX'
~(?:\`[A-Za-z0-9_]+\`\s+|['"][A-Za-z0-9_]+['"]\s*=>\s*['"])\s*datetime\b~i
REGEX;
preg_match_all($deprecatedPattern, $hook, $deprecatedMatches);
$expect(
    ($deprecatedMatches[0] ?? []) === [],
    'Plugin schema must not declare DATETIME columns: ' . implode(', ', $deprecatedMatches[0] ?? [])
);

// Clean installations must create the SIP check timestamp using TIMESTAMP.
$createPattern = <<<'REGEX'
~\`sip_accounts_checked_at\`\s+TIMESTAMP\s+NULL\s+DEFAULT\s+NULL~i
REGEX;
$expect(
    preg_match($createPattern, $hook) === 1,
    'The devices CREATE TABLE definition must create sip_accounts_checked_at as TIMESTAMP.'
);

// Newly added fields must use the same type.
$additionPattern = <<<'REGEX'
~['"]sip_accounts_checked_at['"]\s*=>\s*['"]TIMESTAMP\s+NULL\s+DEFAULT\s+NULL['"]~i
REGEX;
$expect(
    preg_match($additionPattern, $hook) === 1,
    'The device migration field map must add sip_accounts_checked_at as TIMESTAMP.'
);

// Existing installations must receive an in-place migration as well.
$conversionPattern = <<<'REGEX'
~->changeField\s*\(\s*['"]glpi_plugin_gdmsintegration_devices['"]\s*,\s*['"]sip_accounts_checked_at['"]\s*,\s*['"]sip_accounts_checked_at['"]\s*,\s*['"]TIMESTAMP\s+NULL\s+DEFAULT\s+NULL['"]~is
REGEX;
$expect(
    preg_match($conversionPattern, $hook) === 1,
    'Existing sip_accounts_checked_at columns must be converted to TIMESTAMP during plugin update.'
);

if ($errors !== []) {
    fwrite(STDERR, "Timestamp schema regression failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

fwrite(STDOUT, "Timestamp schema regression: no deprecated DATETIME declarations found; SIP timestamp migration is present.\n");
