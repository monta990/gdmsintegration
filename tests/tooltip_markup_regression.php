<?php
/**
 * Regression checks for plugin tooltips.
 *
 * All title-based tooltips must opt into GLPI's Bootstrap/Tabler tooltip
 * implementation. Dynamic title updates must update the existing Bootstrap
 * tooltip instance, and dynamically inserted tooltip nodes must be initialized.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$sourceFiles = array_merge(
    glob($root . '/templates/*.html.twig') ?: [],
    glob($root . '/public/js/*.js') ?: [],
    [$root . '/setup.php', $root . '/hook.php'],
);
$srcIterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS)
);
foreach ($srcIterator as $sourceFile) {
    if ($sourceFile->isFile() && $sourceFile->getExtension() === 'php') {
        $sourceFiles[] = $sourceFile->getPathname();
    }
}
$sourceFiles = array_values(array_filter($sourceFiles, 'is_file'));
$sourceFiles = array_values(array_filter(
    $sourceFiles,
    static fn(string $path): bool => basename($path) !== 'vis-network.min.js'
));

if ($sourceFiles === []) {
    fwrite(STDERR, "No tooltip source files found.\n");
    exit(1);
}

$assertions = 0;
$failures = [];
$titleTagCount = 0;
$dynamicTitleCount = 0;

$assert = static function (bool $condition, string $message) use (&$assertions, &$failures): void {
    $assertions++;
    if (!$condition) {
        $failures[] = $message;
    }
};

foreach ($sourceFiles as $path) {
    $source = file_get_contents($path);
    if (!is_string($source)) {
        $failures[] = 'Unable to read tooltip source: ' . $path;
        continue;
    }

    $label = str_replace($root . '/', '', $path);

    $assert(
        preg_match('/\bdata-bs-title\s*=/i', $source) !== 1,
        $label . ' uses data-bs-title; use title with GLPI data-bs-toggle="tooltip" instead.'
    );

    // Inspect literal HTML/Twig tags, including HTML generated in JS strings.
    preg_match_all('/<[a-z][a-z0-9:-]*(?:\s[^<>]*?)?>/is', $source, $tagMatches);
    foreach ($tagMatches[0] as $tag) {
        if (preg_match('/\btitle\s*=/i', $tag) !== 1) {
            continue;
        }

        $titleTagCount++;
        $assert(
            preg_match('/\bdata-bs-toggle\s*=\s*(["\'])tooltip\1/i', $tag) === 1,
            $label . ' has a title attribute without data-bs-toggle="tooltip": ' . substr($tag, 0, 220)
        );
    }

    foreach ($tagMatches[0] as $tag) {
        if (preg_match('/\bdata-bs-toggle\s*=\s*(["\'])tooltip\1/i', $tag) !== 1) {
            continue;
        }
        $assert(
            preg_match('/\b(?:title|data-bs-original-title)\s*=/i', $tag) === 1,
            $label . ' opts into a tooltip without providing tooltip text: ' . substr($tag, 0, 220)
        );
    }

    // Direct DOM title property assignment in JavaScript bypasses the
    // helper/Bootstrap contract. Ignore PHP array keys named 'title'.
    if (str_ends_with($path, '.js')) {
        $assert(
            preg_match('/(?:^|[^A-Za-z0-9_$])(?:this|[A-Za-z_$][\w$]*)\s*(?:\.\s*title|\[\s*(["\'])title\1\s*\])\s*=(?!=|>)/i', $source) !== 1,
            $label . ' assigns a DOM title property directly; use a managed tooltip update.'
        );
    }

    // A dynamic title setter must either update an existing Bootstrap instance
    // through data-bs-original-title or opt the new element into the tooltip API.
    preg_match_all(
        '/\b([A-Za-z_$][\w$]*)\.setAttribute\(\s*(["\'])title\2\s*,/i',
        $source,
        $setterMatches,
        PREG_OFFSET_CAPTURE
    );
    foreach ($setterMatches[0] as $index => $match) {
        $dynamicTitleCount++;
        $receiver = $setterMatches[1][$index][0];
        $offset = $match[1] + strlen($match[0]);
        $following = substr($source, $offset, 500);
        $receiverPattern = preg_quote($receiver, '/');
        $updatesExistingTooltip = preg_match(
            '/^[^;]*;\s*' . $receiverPattern . '\.setAttribute\(\s*(["\'])data-bs-original-title\1\s*,/i',
            $following
        ) === 1;
        $enablesTooltip = preg_match(
            '/^[^;]*;\s*' . $receiverPattern . '\.setAttribute\(\s*(["\'])data-bs-toggle\1\s*,\s*(["\'])tooltip\2/i',
            $following
        ) === 1;
        $assert(
            $updatesExistingTooltip || $enablesTooltip,
            $label . ' updates a title without updating an existing tooltip or enabling a new one (' . $receiver . ').'
        );
    }
}

$dashboardScriptPath = $root . '/public/js/dashboard.js';
$dashboardScript = is_file($dashboardScriptPath) ? file_get_contents($dashboardScriptPath) : false;
if (!is_string($dashboardScript)) {
    fwrite(STDERR, "Missing dashboard JavaScript for dynamic tooltip checks.\n");
    exit(1);
}

$requiredDynamicTooltipHooks = [
    "dot.setAttribute('data-bs-toggle', 'tooltip');" => 'Port-dot tooltips must use the Bootstrap tooltip trigger.',
    'initTooltips(container);' => 'Dynamically generated port-dot tooltips must be initialized.',
    "initTooltips(document.getElementById('gdmsFwModalBody'));" => 'Firmware modal tooltips must be initialized after rendering.',
    "initTooltips(document.getElementById('gdmsSipModalBody'));" => 'SIP modal tooltips must be initialized after rendering.',
    'initTooltips(alertsBody);' => 'Dynamically generated alert tooltips must be initialized.',
    "initTooltips(document.querySelector('#gdmsFwFlatpickrWrap'));" => 'Firmware date-picker tooltips must be initialized after rendering.',
];
foreach ($requiredDynamicTooltipHooks as $needle => $message) {
    $assert(str_contains($dashboardScript, $needle), $message);
}

$assert($titleTagCount >= 20, 'Tooltip markup coverage unexpectedly decreased; review the scanner expectations.');
$assert($dynamicTitleCount >= 3, 'Dynamic title-update coverage unexpectedly decreased.');

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    fwrite(STDERR, sprintf("FAILED: %d assertions, %d failure(s)\n", $assertions, count($failures)));
    exit(1);
}

printf(
    "PASS: %d tooltip regression assertions (%d title tags, %d dynamic title setters, %d source files)\n",
    $assertions,
    $titleTagCount,
    $dynamicTitleCount,
    count($sourceFiles)
);
