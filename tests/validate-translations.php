<?php

declare(strict_types=1);

/**
 * Validate runtime gettext usage against the POT and every maintained PO file.
 *
 * This catches missing runtime messages, stale/orphaned catalog entries,
 * missing translations, fuzzy entries, plural mismatches and invalid PO syntax
 * (the companion CI step runs msgfmt --check --check-format as well).
 */

$root = dirname(__DIR__);
$errors = [];
$sourceMessages = [];

$fail = static function (string $message) use (&$errors): void {
    $errors[] = $message;
};

$keyFor = static function (string $message, string $context = ''): string {
    return $context === '' ? $message : $context . "\x04" . $message;
};

$decodeQuoted = static function (string $quoted): string {
    if (strlen($quoted) < 2) {
        return '';
    }

    return stripcslashes(substr($quoted, 1, -1));
};

$addSourceMessage = static function (
    string $message,
    string $path,
    ?string $plural = null,
    string $context = ''
) use (&$sourceMessages, $keyFor, $fail): void {
    if ($message === '') {
        return;
    }

    $key = $keyFor($message, $context);
    if (isset($sourceMessages[$key]) && $plural !== null && $sourceMessages[$key]['plural'] !== null
        && $sourceMessages[$key]['plural'] !== $plural) {
        $fail(sprintf('Conflicting plural forms for gettext message "%s" in %s.', $message, $path));
        return;
    }

    $sourceMessages[$key] ??= [
        'message' => $message,
        'plural' => $plural,
        'files' => [],
    ];
    if ($plural !== null) {
        $sourceMessages[$key]['plural'] = $plural;
    }
    $sourceMessages[$key]['files'][$path] = true;
};

$tokenText = static function (array|string $token): string {
    return is_array($token) ? $token[1] : $token;
};

$isIgnorableToken = static function (array|string $token): bool {
    return is_array($token)
        && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
};

$splitArguments = static function (array $tokens, int $openIndex) use ($tokenText): array {
    $arguments = [];
    $current = [];
    $depth = 0;

    for ($i = $openIndex + 1, $count = count($tokens); $i < $count; $i++) {
        $value = $tokenText($tokens[$i]);

        if ($value === ')' && $depth === 0) {
            if ($current !== [] || $arguments !== []) {
                $arguments[] = $current;
            }
            return $arguments;
        }

        if ($value === ',' && $depth === 0) {
            $arguments[] = $current;
            $current = [];
            continue;
        }

        if (in_array($value, ['(', '[', '{'], true)) {
            $depth++;
        } elseif (in_array($value, [')', ']', '}'], true)) {
            $depth = max(0, $depth - 1);
        }

        $current[] = $tokens[$i];
    }

    return [];
};

$literalArgument = static function (array $argument) use ($isIgnorableToken, $decodeQuoted): ?string {
    $significant = array_values(array_filter(
        $argument,
        static fn (array|string $token): bool => !$isIgnorableToken($token)
    ));
    if (count($significant) !== 1
        || !is_array($significant[0])
        || $significant[0][0] !== T_CONSTANT_ENCAPSED_STRING) {
        return null;
    }

    $literal = $significant[0][1];
    $quote = $literal[0] ?? '';
    $inner = substr($literal, 1, -1);

    // PHP single-quoted strings only interpret escaped backslashes and quotes.
    if ($quote === "'") {
        return str_replace(["\\\\", "\\'"], ["\\", "'"], $inner);
    }

    return stripcslashes($inner);
};

$translatorArguments = [
    '__' => ['message' => 0],
    '__s' => ['message' => 0],
    '_e' => ['message' => 0],
    'gettext' => ['message' => 0],
    'n_' => ['message' => 0],
    '_x' => ['message' => 1, 'context' => 0],
    'pgettext' => ['message' => 1, 'context' => 0],
    '_n' => ['message' => 0, 'plural' => 1],
    'ngettext' => ['message' => 0, 'plural' => 1],
    '_nx' => ['message' => 1, 'plural' => 2, 'context' => 0],
    'npgettext' => ['message' => 1, 'plural' => 2, 'context' => 0],
    'dngettext' => ['message' => 1, 'plural' => 2],
];

$scanPhp = static function (string $path, string $contents) use (
    $translatorArguments,
    $tokenText,
    $isIgnorableToken,
    $splitArguments,
    $literalArgument,
    $addSourceMessage,
    $fail
): void {
    $tokens = token_get_all($contents);
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        $function = strtolower(ltrim($token[1], '\\'));
        if (!isset($translatorArguments[$function])) {
            continue;
        }

        $openIndex = $i + 1;
        while ($openIndex < $count && $isIgnorableToken($tokens[$openIndex])) {
            $openIndex++;
        }
        if ($openIndex >= $count || $tokenText($tokens[$openIndex]) !== '(') {
            continue;
        }

        $arguments = $splitArguments($tokens, $openIndex);
        $spec = $translatorArguments[$function];
        $messageIndex = $spec['message'];
        $message = isset($arguments[$messageIndex])
            ? $literalArgument($arguments[$messageIndex])
            : null;
        if ($message === null) {
            $line = $token[2] ?? 0;
            $fail(sprintf(
                '%s:%d uses %s() with a non-literal message; use a literal gettext msgid so translations can be validated.',
                $path,
                $line,
                $function
            ));
            continue;
        }

        $context = '';
        if (isset($spec['context'])) {
            $context = isset($arguments[$spec['context']])
                ? ($literalArgument($arguments[$spec['context']]) ?? '')
                : '';
        }

        $plural = null;
        if (isset($spec['plural'])) {
            $plural = isset($arguments[$spec['plural']])
                ? $literalArgument($arguments[$spec['plural']])
                : null;
            if ($plural === null) {
                $line = $token[2] ?? 0;
                $fail(sprintf('%s:%d uses %s() without a literal plural msgid.', $path, $line, $function));
                continue;
            }
        }

        $addSourceMessage($message, $path, $plural, $context);
    }
};

$quotedCallPattern = <<<'REGEX'
~\b(?:__|__s|_e|gettext|n_|N_)\s*\(\s*("(?:\\\\.|[^"\\\\])*"|'(?:\\\\.|[^'\\\\])*')~s
REGEX;

$scanTemplateOrJs = static function (string $path, string $contents) use (
    $quotedCallPattern,
    $decodeQuoted,
    $addSourceMessage
): void {
    if (preg_match_all($quotedCallPattern, $contents, $matches) !== false) {
        foreach ($matches[1] as $quoted) {
            $addSourceMessage($decodeQuoted($quoted), $path);
        }
    }

    // Twig's trans filter is also a supported way to mark literal messages.
    if (str_ends_with($path, '.twig')
        && preg_match_all(
            '~("(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\')\s*\|\s*trans\b~s',
            $contents,
            $filterMatches
        ) !== false) {
        foreach ($filterMatches[1] as $quoted) {
            $addSourceMessage($decodeQuoted($quoted), $path);
        }
    }
};

$runtimeFiles = [];
foreach (['setup.php', 'hook.php'] as $relative) {
    if (is_file($root . DIRECTORY_SEPARATOR . $relative)) {
        $runtimeFiles[] = $relative;
    }
}

foreach (['src', 'templates'] as $directory) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . DIRECTORY_SEPARATOR . $directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if (($directory === 'src' && str_ends_with($relative, '.php'))
            || ($directory === 'templates' && str_ends_with($relative, '.twig'))) {
            $runtimeFiles[] = $relative;
        }
    }
}

// These are the maintained first-party browser entry points. Third-party
// minified bundles are intentionally excluded from source-message discovery.
foreach (['public/js/config.js', 'public/js/dashboard.js'] as $relative) {
    if (is_file($root . DIRECTORY_SEPARATOR . $relative)) {
        $runtimeFiles[] = $relative;
    }
}

sort($runtimeFiles);
foreach ($runtimeFiles as $relative) {
    $path = $root . DIRECTORY_SEPARATOR . $relative;
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        $fail(sprintf('Unable to read runtime source file: %s', $relative));
        continue;
    }

    if (str_ends_with($relative, '.php')) {
        $scanPhp($relative, $contents);
    } else {
        $scanTemplateOrJs($relative, $contents);
    }
}

$parseCatalog = static function (string $path) use ($fail): array {
    $contents = file_get_contents($path);
    if (!is_string($contents)) {
        $fail(sprintf('Unable to read gettext catalog: %s', $path));
        return [];
    }

    $catalog = [];
    $blocks = preg_split('/\R\s*\R/u', trim($contents)) ?: [];
    foreach ($blocks as $block) {
        $entry = [
            'context' => '',
            'message' => '',
            'plural' => null,
            'translations' => [],
            'fuzzy' => false,
        ];
        $activeField = null;

        foreach (preg_split('/\R/u', $block) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#,') && preg_match('/\bfuzzy\b/', $line) === 1) {
                $entry['fuzzy'] = true;
                continue;
            }

            if (preg_match(
                '/^(msgctxt|msgid_plural|msgid|msgstr(?:\[\d+\])?)\s+("(?:\\\\.|[^"\\\\])*")$/',
                $line,
                $matches
            ) === 1) {
                $activeField = $matches[1];
                $value = stripcslashes(substr($matches[2], 1, -1));
                if ($activeField === 'msgctxt') {
                    $entry['context'] = $value;
                } elseif ($activeField === 'msgid') {
                    $entry['message'] = $value;
                } elseif ($activeField === 'msgid_plural') {
                    $entry['plural'] = $value;
                } else {
                    $entry['translations'][$activeField] = $value;
                }
                continue;
            }

            if (preg_match('/^("(?:\\\\.|[^"\\\\])*")$/', $line, $matches) === 1 && $activeField !== null) {
                $value = stripcslashes(substr($matches[1], 1, -1));
                if ($activeField === 'msgctxt') {
                    $entry['context'] .= $value;
                } elseif ($activeField === 'msgid') {
                    $entry['message'] .= $value;
                } elseif ($activeField === 'msgid_plural') {
                    $entry['plural'] = ($entry['plural'] ?? '') . $value;
                } else {
                    $entry['translations'][$activeField] = ($entry['translations'][$activeField] ?? '') . $value;
                }
            }
        }

        // The empty msgid is the gettext metadata header, not a translatable string.
        if ($entry['message'] === '') {
            continue;
        }

        $key = $entry['context'] === ''
            ? $entry['message']
            : $entry['context'] . "\x04" . $entry['message'];
        if (isset($catalog[$key])) {
            $fail(sprintf('Duplicate gettext message "%s" in %s.', $entry['message'], $path));
            continue;
        }
        $catalog[$key] = $entry;
    }

    return $catalog;
};

$potPath = $root . DIRECTORY_SEPARATOR . 'locales' . DIRECTORY_SEPARATOR . 'gdmsintegration.pot';
if (!is_file($potPath)) {
    $fail('Required gettext template is missing: locales/gdmsintegration.pot.');
    $pot = [];
} else {
    $pot = $parseCatalog($potPath);
}

if ($pot === []) {
    $fail('The gettext template contains no translatable messages.');
}

foreach ($sourceMessages as $key => $source) {
    if (!isset($pot[$key])) {
        $files = implode(', ', array_keys($source['files']));
        $fail(sprintf(
            'Runtime gettext message is missing from locales/gdmsintegration.pot: "%s" (used in %s).',
            $source['message'],
            $files
        ));
        continue;
    }

    if ($source['plural'] !== null && $pot[$key]['plural'] !== $source['plural']) {
        $fail(sprintf('Plural msgid mismatch in POT for "%s".', $source['message']));
    }
}

$poFiles = glob($root . DIRECTORY_SEPARATOR . 'locales' . DIRECTORY_SEPARATOR . '*.po') ?: [];
if ($poFiles === []) {
    $fail('No gettext locale source files (.po) were found.');
}

$validatedLocales = 0;
foreach ($poFiles as $poPath) {
    $locale = basename($poPath);
    $catalog = $parseCatalog($poPath);
    $validatedLocales++;

    foreach ($pot as $key => $templateEntry) {
        if (!isset($catalog[$key])) {
            $fail(sprintf('%s is missing gettext message "%s" from the POT template.', $locale, $templateEntry['message']));
            continue;
        }

        $translation = $catalog[$key];
        if ($translation['plural'] !== $templateEntry['plural']) {
            $fail(sprintf('%s has a plural msgid mismatch for "%s".', $locale, $templateEntry['message']));
        }
        if ($translation['fuzzy']) {
            $fail(sprintf('%s marks gettext message "%s" as fuzzy; fuzzy translations are not compiled.', $locale, $translation['message']));
        }
        if ($translation['translations'] === []) {
            $fail(sprintf('%s has no msgstr for gettext message "%s".', $locale, $translation['message']));
            continue;
        }
        foreach ($translation['translations'] as $field => $text) {
            if (trim($text) === '') {
                $fail(sprintf('%s has an empty %s for gettext message "%s".', $locale, $field, $translation['message']));
            }
        }
    }

    foreach ($catalog as $key => $translation) {
        if (!isset($pot[$key])) {
            $fail(sprintf(
                '%s contains an orphaned catalog entry that is absent from the POT template: "%s".',
                $locale,
                $translation['message']
            ));
        }
    }
}

if ($errors !== []) {
    fwrite(STDERR, "Gettext translation validation failed:\n - " . implode("\n - ", array_unique($errors)) . "\n");
    exit(1);
}

printf(
    "Gettext validation passed: %d runtime source messages, %d POT entries, %d locale catalogs; no missing, empty, fuzzy or orphaned entries.\n",
    count($sourceMessages),
    count($pot),
    $validatedLocales
);
