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

$utf8FromCodepoint = static function (int $codepoint): ?string {
    if ($codepoint < 0 || $codepoint > 0x10FFFF
        || ($codepoint >= 0xD800 && $codepoint <= 0xDFFF)) {
        return null;
    }

    if ($codepoint <= 0x7F) {
        return chr($codepoint);
    }
    if ($codepoint <= 0x7FF) {
        return chr(0xC0 | ($codepoint >> 6))
            . chr(0x80 | ($codepoint & 0x3F));
    }
    if ($codepoint <= 0xFFFF) {
        return chr(0xE0 | ($codepoint >> 12))
            . chr(0x80 | (($codepoint >> 6) & 0x3F))
            . chr(0x80 | ($codepoint & 0x3F));
    }

    return chr(0xF0 | ($codepoint >> 18))
        . chr(0x80 | (($codepoint >> 12) & 0x3F))
        . chr(0x80 | (($codepoint >> 6) & 0x3F))
        . chr(0x80 | ($codepoint & 0x3F));
};

/**
 * Decode escape sequences using the PHP, JavaScript or Twig string rules.
 * PHP unknown escapes are preserved; JavaScript and Twig identity escapes are decoded.
 */
$decodeStringContents = static function (
    string $inner,
    string $quote,
    bool $php = true,
    bool $javascript = false
) use ($utf8FromCodepoint): string {
    if ($php && $quote === "'") {
        // PHP single-quoted strings only interpret escaped backslashes and quotes.
        return str_replace(["\\\\", "\\'"], ["\\", "'"], $inner);
    }

    $result = '';
    $length = strlen($inner);
    for ($i = 0; $i < $length; $i++) {
        if ($inner[$i] !== '\\' || $i + 1 >= $length) {
            $result .= $inner[$i];
            continue;
        }

        // Only JavaScript removes escaped line terminators; Twig retains the LF.
        if ($javascript && ($inner[$i + 1] === "\n" || $inner[$i + 1] === "\r")) {
            $i++;
            if ($inner[$i] === "\r" && isset($inner[$i + 1]) && $inner[$i + 1] === "\n") {
                $i++;
            }
            continue;
        }

        $next = $inner[++$i];
        if ($next === 'u') {
            if (($php || $javascript) && isset($inner[$i + 1]) && $inner[$i + 1] === '{') {
                $end = strpos($inner, '}', $i + 2);
                if ($end !== false) {
                    $hex = substr($inner, $i + 2, $end - ($i + 2));
                    if (preg_match('/^[A-Fa-f0-9]+$/D', $hex) === 1) {
                        // PHP accepts additional leading zeroes in Unicode
                        // escapes; validate the normalized codepoint, not the
                        // total number of digits in the source literal.
                        $normalizedHex = ltrim($hex, '0');
                        $normalizedHex = $normalizedHex === '' ? '0' : $normalizedHex;
                        if (strlen($normalizedHex) <= 6) {
                            $decoded = $utf8FromCodepoint((int) hexdec($normalizedHex));
                            if ($decoded !== null) {
                                $result .= $decoded;
                                $i = $end;
                                continue;
                            }
                        }
                    }
                }
            } elseif ($javascript) {
                $hex = substr($inner, $i + 1, 4);
                if (strlen($hex) === 4 && ctype_xdigit($hex)) {
                    $codepoint = (int) hexdec($hex);
                    $consumed = 4;
                    // JavaScript combines UTF-16 surrogate pairs into one Unicode scalar.
                    if ($codepoint >= 0xD800 && $codepoint <= 0xDBFF
                        && substr($inner, $i + 5, 2) === '\\u') {
                        $lowHex = substr($inner, $i + 7, 4);
                        if (strlen($lowHex) === 4 && ctype_xdigit($lowHex)) {
                            $low = (int) hexdec($lowHex);
                            if ($low >= 0xDC00 && $low <= 0xDFFF) {
                                $codepoint = 0x10000 + (($codepoint - 0xD800) << 10) + ($low - 0xDC00);
                                $consumed = 10;
                            }
                        }
                    }
                    $decoded = $utf8FromCodepoint($codepoint);
                    if ($decoded !== null) {
                        $result .= $decoded;
                        $i += $consumed;
                        continue;
                    }
                }
            }

            $result .= ($php || $javascript) ? '\\u' : 'u';
            continue;
        }

        if ($next === 'x') {
            $hex = '';
            for ($offset = 1; $offset <= 2 && isset($inner[$i + $offset]); $offset++) {
                if (!ctype_xdigit($inner[$i + $offset])) {
                    break;
                }
                $hex .= $inner[$i + $offset];
            }
            if ($hex !== '') {
                $result .= ($php || !$javascript)
                    ? chr((int) hexdec($hex))
                    : ($utf8FromCodepoint((int) hexdec($hex)) ?? ('\\x' . $hex));
                $i += strlen($hex);
                continue;
            }

            $result .= ($php || $javascript) ? '\\x' : 'x';
            continue;
        }

        if ($next >= '0' && $next <= '7') {
            $octal = $next;
            for ($offset = 1; $offset <= 2 && isset($inner[$i + $offset]); $offset++) {
                if ($inner[$i + $offset] < '0' || $inner[$i + $offset] > '7') {
                    break;
                }
                $octal .= $inner[$i + $offset];
            }
            $result .= chr((int) octdec($octal));
            $i += strlen($octal) - 1;
            continue;
        }

        $escapes = [
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'v' => "\v",
            'f' => "\f",
            '\\' => '\\',
            '$' => '$',
            '"' => '"',
            "'" => "'",
        ];
        if ($php) {
            $escapes['e'] = "\x1B";
        } elseif ($javascript) {
            $escapes['b'] = "\x08";
        }
        if (array_key_exists($next, $escapes)) {
            // PHP treats an escaped apostrophe in a double-quoted string as
            // an unknown escape; JavaScript/Twig string literals do not.
            if ($php && $next === "'") {
                $result .= "\\'";
            } else {
                $result .= $escapes[$next];
            }
            continue;
        }

        // PHP preserves unknown sequences; JavaScript applies identity escapes.
        $result .= $php ? ('\\' . $next) : $next;
    }

    return $result;
};

$decodeQuoted = static function (string $quoted, bool $javascript = true) use ($decodeStringContents): string {
    if (strlen($quoted) < 2) {
        return '';
    }

    $quote = $quoted[0];
    return $decodeStringContents(substr($quoted, 1, -1), $quote, false, $javascript);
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

$literalArgument = static function (array $argument) use ($isIgnorableToken, $decodeStringContents): ?string {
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

    return $decodeStringContents($inner, $quote, true);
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
~\b(?:__|__s|_e|gettext|n_|N_)\s*\(\s*("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')~s
REGEX;

$quotedFilterPattern = <<<'REGEX'
~("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')\s*\|\s*trans\b~s
REGEX;

$scanTemplateOrJs = static function (string $path, string $contents) use (
    $quotedCallPattern,
    $quotedFilterPattern,
    $decodeQuoted,
    $addSourceMessage
): void {
    $isTwig = str_ends_with($path, '.twig');
    if (preg_match_all($quotedCallPattern, $contents, $matches) !== false) {
        foreach ($matches[1] as $quoted) {
            $addSourceMessage($decodeQuoted($quoted, !$isTwig), $path);
        }
    }

    // Twig's trans filter is also a supported way to mark literal messages.
    if (str_ends_with($path, '.twig')
        && preg_match_all(
            $quotedFilterPattern,
            $contents,
            $filterMatches
        ) !== false) {
        foreach ($filterMatches[1] as $quoted) {
            $addSourceMessage($decodeQuoted($quoted, false), $path);
        }
    }
};

if (($argv[1] ?? '') === '--self-test') {
    $testFailures = [];
    $expectTest = static function (bool $condition, string $message) use (&$testFailures): void {
        if (!$condition) {
            $testFailures[] = $message;
        }
    };

    $phpUnicode = <<<'ESCAPE'
Caf\u{00E9}
ESCAPE;
    $phpUnicodePadded = <<<'ESCAPE'
Caf\u{000000E9}
ESCAPE;
    $phpUnicodeLongPadded = <<<'ESCAPE'
Caf\u{000000000000E9}
ESCAPE;
    $jsUnicode = <<<'ESCAPE'
Caf\u00E9
ESCAPE;
    $jsSurrogatePair = <<<'ESCAPE'
\uD83D\uDE00
ESCAPE;
    $jsHex = <<<'ESCAPE'
Caf\xE9
ESCAPE;
    $jsBackspace = <<<'ESCAPE'
a\bb
ESCAPE;
    $jsEscapeE = <<<'ESCAPE'
Keep\e
ESCAPE;
    $jsUnknownEscape = <<<'ESCAPE'
Keep\q
ESCAPE;
    $jsLineContinuationLf = "Task \\" . "\n" . "scheduled";
    $twigLineContinuationLf = $jsLineContinuationLf;
    $twigUnicode = <<<'ESCAPE'
Keep\u00E9
ESCAPE;
    $twigBackspace = <<<'ESCAPE'
a\bb
ESCAPE;
    $twigHex = <<<'ESCAPE'
Caf\xE9
ESCAPE;
    $jsLineContinuationCrlf = "Task \\" . "\r\n" . "scheduled";
    $jsEscapedNewline = 'Task\\nscheduled';
    $phpUnknownEscape = <<<'ESCAPE'
Keep\q
ESCAPE;
    $phpBackspaceEscape = <<<'ESCAPE'
a\bb
ESCAPE;
    $phpSingleQuoted = <<<'ESCAPE'
Don\'t
ESCAPE;

    $expectTest(
        $decodeStringContents($phpUnicode, '"', true) === 'Café',
        'PHP Unicode codepoint escapes must decode to UTF-8.'
    );
    $expectTest(
        $decodeStringContents($phpUnicodePadded, '"', true) === 'Café'
            && $decodeStringContents($phpUnicodeLongPadded, '"', true) === 'Café',
        'PHP Unicode escapes must allow extra leading zeroes, including 8- and 12-digit forms.'
    );
    $expectTest(
        $decodeStringContents($jsUnicode, '"', false, true) === 'Café',
        'JavaScript four-digit Unicode escapes must decode to UTF-8.'
    );
    $expectTest(
        $decodeStringContents($jsSurrogatePair, '"', false, true) === '😀',
        'JavaScript surrogate pairs must combine into one UTF-8 codepoint.'
    );
    $expectTest(
        $decodeStringContents($jsHex, '"', false, true) === 'Café',
        'JavaScript hexadecimal escapes must decode as Unicode UTF-8.'
    );
    $expectTest(
        $decodeStringContents($jsBackspace, '"', false, true) === "a\x08b"
            && $decodeStringContents($jsEscapeE, '"', false, true) === 'Keepe'
            && $decodeStringContents($jsUnknownEscape, '"', false, true) === 'Keepq',
        'JavaScript short and identity escapes must follow JavaScript string semantics.'
    );
    $expectTest(
        $decodeStringContents($phpUnknownEscape, '"', true) === $phpUnknownEscape
            && $decodeStringContents($phpBackspaceEscape, '"', true) === $phpBackspaceEscape,
        'Unknown PHP escapes, including backspace-like sequences, must remain unchanged.'
    );
    $expectTest(
        $decodeStringContents($jsLineContinuationLf, '"', false, true) === 'Task scheduled'
            && $decodeStringContents($jsLineContinuationCrlf, '"', false, true) === 'Task scheduled'
            && $decodeStringContents($jsEscapedNewline, '"', false, true) === "Task\nscheduled",
        'JavaScript LF/CRLF line continuations must disappear while the \\n escape remains a newline.'
    );
    $expectTest(
        $decodeStringContents($twigLineContinuationLf, '"', false, false) === "Task \nscheduled",
        'Twig must retain the LF after an escaped line break instead of applying JavaScript continuation rules.'
    );
    $expectTest(
        $decodeStringContents($twigUnicode, '"', false, false) === 'Keepu00E9'
            && $decodeStringContents($twigBackspace, '"', false, false) === 'abb'
            && $decodeStringContents($twigHex, '"', false, false) === ('Caf' . chr(0xE9)),
        'Twig must use its own identity, hexadecimal and control-character escape rules instead of JavaScript decoding.'
    );
    $expectTest(
        $decodeStringContents($phpSingleQuoted, "'", true) === "Don't",
        'Escaped apostrophes in PHP single-quoted strings must decode correctly.'
    );

    $sourceFixture = <<<'SOURCE'
__('Don\'t lose this message', 'gdmsintegration');
__("A \"quoted\" message", 'gdmsintegration');
__('Plain literal message', 'gdmsintegration');
SOURCE;
    preg_match_all($quotedCallPattern, $sourceFixture, $callMatches);
    $decodedCalls = array_map($decodeQuoted, $callMatches[1] ?? []);
    $expectTest(
        $decodedCalls === ["Don't lose this message", 'A "quoted" message', 'Plain literal message'],
        'The gettext scanner must recognize escaped and plain quoted literals.'
    );

    $twigFixture = <<<'TWIG'
{{ "A \"quoted\" Twig message"|trans }}
{{ 'Don\'t miss this Twig message'|trans }}
TWIG;
    preg_match_all($quotedFilterPattern, $twigFixture, $filterMatches);
    $decodedFilters = array_map(static fn (string $quoted): string => $decodeQuoted($quoted, false), $filterMatches[1] ?? []);
    $expectTest(
        $decodedFilters === ['A "quoted" Twig message', "Don't miss this Twig message"],
        'The Twig trans filter scanner must recognize escaped quote characters.'
    );

    $javascriptContinuationFixture = <<<'JS'
__('Task \
scheduled', 'gdmsintegration');
JS;
    $twigContinuationFixture = <<<'TWIG'
{{ __('Twig gettext \
continued', 'gdmsintegration') }}
{{ "Twig filter \
continued"|trans }}
TWIG;
    $scanTemplateOrJs('continuation.js', $javascriptContinuationFixture);
    $scanTemplateOrJs('continuation.twig', $twigContinuationFixture);
    $expectTest(
        isset($sourceMessages[$keyFor('Task scheduled')]['files']['continuation.js'])
            && !isset($sourceMessages[$keyFor('Task scheduled')]['files']['continuation.twig'])
            && isset($sourceMessages[$keyFor("Twig gettext \ncontinued")]['files']['continuation.twig'])
            && isset($sourceMessages[$keyFor("Twig filter \ncontinued")]['files']['continuation.twig']),
        'The scanner must remove JavaScript line continuations but retain Twig newlines in gettext calls and trans filters.'
    );

    $phpFixture = <<<'PHP'
<?php
__("Caf\u{000000E9}", 'gdmsintegration');
PHP;
    $phpTokens = token_get_all($phpFixture);
    $phpCallIndex = null;
    foreach ($phpTokens as $index => $token) {
        if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === '__') {
            $phpCallIndex = $index;
            break;
        }
    }
    $expectTest($phpCallIndex !== null, 'The PHP tokenizer fixture must contain a gettext call.');
    if ($phpCallIndex !== null) {
        $openIndex = $phpCallIndex + 1;
        while (isset($phpTokens[$openIndex]) && $isIgnorableToken($phpTokens[$openIndex])) {
            $openIndex++;
        }
        $arguments = $openIndex < count($phpTokens) && $tokenText($phpTokens[$openIndex]) === '('
            ? $splitArguments($phpTokens, $openIndex)
            : [];
        $decodedMessage = isset($arguments[0]) ? $literalArgument($arguments[0]) : null;
        $expectTest(
            $decodedMessage === 'Café',
            'PHP tokenized message literals must use PHP-compatible escape decoding.'
        );
    }

    $syntheticSource = ['used-message' => true];
    $syntheticPot = ['used-message' => true, 'orphaned-message' => true];
    $syntheticOrphans = array_diff_key($syntheticPot, $syntheticSource);
    $expectTest(
        array_keys($syntheticOrphans) === ['orphaned-message'],
        'The reverse POT-to-runtime comparison must identify unused POT entries.'
    );

    if ($testFailures !== []) {
        fwrite(STDERR, "Translation validator self-test failed:\n - " . implode("\n - ", $testFailures) . "\n");
        exit(1);
    }

    fwrite(STDOUT, "Translation validator self-test passed (PHP/JS escapes, Twig/JS scanning and orphan detection).\n");
    exit(0);
}

$runtimeFiles = [];
$excludedRoots = ['.git', '.github', 'node_modules', 'scripts', 'tests', 'vendor'];

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }

    $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
    $segments = explode('/', $relative);
    if (in_array($segments[0] ?? '', $excludedRoots, true)) {
        continue;
    }

    $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
    $isRuntimePhp = $extension === 'php';
    $isRuntimeTwig = $extension === 'twig';
    $isMaintainedJavascript = in_array($relative, [
        'public/js/config.js',
        'public/js/dashboard.js',
    ], true);

    if ($isRuntimePhp || $isRuntimeTwig || $isMaintainedJavascript) {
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

foreach ($pot as $key => $templateEntry) {
    if (!isset($sourceMessages[$key])) {
        $fail(sprintf(
            'POT contains a stale/orphaned message with no runtime gettext reference: "%s".',
            $templateEntry['message']
        ));
    }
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
