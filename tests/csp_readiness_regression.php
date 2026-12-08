<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$autoloadProvided = isset($argv[1]) && is_file($argv[1]);
if ($autoloadProvided) {
    require_once $argv[1];
} elseif (getenv('GDMS_REQUIRE_GLPI_RENDERER') === '1') {
    throw new RuntimeException('GLPI Composer autoload is required for the TemplateRenderer integration test.');
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

/**
 * Extract HTML start tags without treating a ">" inside a quoted attribute
 * value as the end of the tag. This is intentionally small and sufficient for
 * CSP source checks; it does not attempt to implement a complete HTML parser.
 */
$extractHtmlStartTags = static function (string $markup): array {
    $tags = [];
    $length = strlen($markup);
    $offset = 0;

    while (($start = strpos($markup, '<', $offset)) !== false) {
        $nameStart = $start + 1;
        if ($nameStart >= $length || preg_match('/[A-Za-z]/', $markup[$nameStart]) !== 1) {
            $offset = $nameStart;
            continue;
        }

        // HTML tag names begin with an ASCII letter and continue with ASCII
        // letters, digits, hyphens or colons. Reject comparison tokens such as
        // `<n)` and `<LIMIT)` before they can absorb surrounding source quotes.
        $tagNameEnd = $nameStart;
        while (
            $tagNameEnd < $length
            && preg_match('/[A-Za-z0-9:-]/', $markup[$tagNameEnd]) === 1
        ) {
            $tagNameEnd++;
        }

        if (
            $tagNameEnd < $length
            && preg_match('/[\s\/>]/', $markup[$tagNameEnd]) !== 1
        ) {
            $offset = $start + 1;
            continue;
        }

        $quote = null;
        for ($cursor = $nameStart; $cursor < $length; $cursor++) {
            $character = $markup[$cursor];
            if ($quote !== null) {
                if ($character === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;
                continue;
            }

            if ($character === '>') {
                $tags[] = substr($markup, $start, $cursor - $start + 1);
                $offset = $cursor + 1;
                continue 2;
            }
        }

        // A candidate can start inside PHP/JavaScript comparison syntax,
        // for example `<n` in `if (i<n)` or `<LIMIT` in PHP. Quotes in the
        // surrounding source string can then make this candidate look like an
        // unterminated HTML tag. Retry from the next "<" instead of abandoning
        // later emitted markup. Moving past the current start guarantees progress.
        $offset = $start + 1;
    }

    return $tags;
};

/**
 * Parse attribute names and values from one already-extracted start tag. Values
 * are consumed as quoted or unquoted tokens so text inside an attribute value
 * cannot masquerade as a separate nonce or event-handler attribute.
 *
 * @return array<int, array{name: string, value: string|null}>
 */
$extractHtmlAttributes = static function (string $tag): array {
    $attributes = [];
    $length = strlen($tag);
    $cursor = 1;

    // Skip the element name.
    while ($cursor < $length && preg_match('/[\s\/>]/', $tag[$cursor]) !== 1) {
        $cursor++;
    }

    while ($cursor < $length) {
        while ($cursor < $length && preg_match('/\s/', $tag[$cursor]) === 1) {
            $cursor++;
        }

        if ($cursor >= $length || $tag[$cursor] === '>' || $tag[$cursor] === '/') {
            break;
        }

        $nameStart = $cursor;
        while (
            $cursor < $length
            && preg_match('/[\s=\/>]/', $tag[$cursor]) !== 1
        ) {
            $cursor++;
        }

        if ($cursor === $nameStart) {
            $cursor++;
            continue;
        }

        $name = strtolower(substr($tag, $nameStart, $cursor - $nameStart));
        while ($cursor < $length && preg_match('/\s/', $tag[$cursor]) === 1) {
            $cursor++;
        }

        $value = null;
        if ($cursor < $length && $tag[$cursor] === '=') {
            $cursor++;
            while ($cursor < $length && preg_match('/\s/', $tag[$cursor]) === 1) {
                $cursor++;
            }

            if ($cursor < $length && ($tag[$cursor] === '"' || $tag[$cursor] === "'")) {
                $quote = $tag[$cursor];
                $cursor++;
                $valueStart = $cursor;
                while ($cursor < $length && $tag[$cursor] !== $quote) {
                    $cursor++;
                }
                $value = substr($tag, $valueStart, $cursor - $valueStart);
                if ($cursor < $length) {
                    $cursor++;
                }
            } else {
                $valueStart = $cursor;
                while (
                    $cursor < $length
                    && preg_match('/[\s>]/', $tag[$cursor]) !== 1
                ) {
                    $cursor++;
                }
                $value = substr($tag, $valueStart, $cursor - $valueStart);
            }
        }

        $attributes[] = ['name' => $name, 'value' => $value];
    }

    return $attributes;
};

$hasNonceAttribute = static function (string $tag) use ($extractHtmlAttributes): bool {
    foreach ($extractHtmlAttributes($tag) as $attribute) {
        if ($attribute['name'] === 'nonce' && $attribute['value'] !== null && $attribute['value'] !== '') {
            return true;
        }
    }

    return false;
};

$hasScriptWithoutNonce = static function (string $markup) use ($extractHtmlStartTags, $hasNonceAttribute): bool {
    foreach ($extractHtmlStartTags($markup) as $tag) {
        if (preg_match('/^<script\b/i', $tag) === 1 && !$hasNonceAttribute($tag)) {
            return true;
        }
    }

    return false;
};

$hasInlineEventHandler = static function (string $markup) use ($extractHtmlStartTags, $extractHtmlAttributes): bool {
    foreach ($extractHtmlStartTags($markup) as $tag) {
        foreach ($extractHtmlAttributes($tag) as $attribute) {
            if (preg_match('/^on[a-z][a-z0-9:_-]*$/i', $attribute['name']) === 1) {
                return true;
            }
        }
    }

    return false;
};

// Regression controls for the source scanners themselves.
$assert(!$hasNonceAttribute('<script data-nonce="fake" src="/plugin.js">'), 'data-nonce must not satisfy the CSP nonce requirement.');
$assert(!$hasNonceAttribute('<script x-nonce="fake" src="/plugin.js">'), 'x-nonce must not satisfy the CSP nonce requirement.');
$assert(!$hasNonceAttribute('<script title=" nonce=not-a-real-attribute" src="/plugin.js">'), 'Nonce-like text inside another attribute must not satisfy the CSP nonce requirement.');
$assert($hasNonceAttribute('<script nonce="real-value" src="/plugin.js">'), 'A real double-quoted nonce attribute must be accepted.');
$assert($hasNonceAttribute("<script nonce='real-value' src='/plugin.js'>"), 'A real single-quoted nonce attribute must be accepted.');
$assert($hasScriptWithoutNonce('<script data-nonce="fake" src="/plugin.js"></script>'), 'A script with data-nonce but no nonce attribute must be rejected.');
$assert(!$hasScriptWithoutNonce('<script nonce="real-value" src="/plugin.js"></script>'), 'A script with a real nonce attribute must pass.');
$assert($hasInlineEventHandler('<button title="1 > 0" onclick="run()">Run</button>'), 'A double-quoted greater-than character must not hide a later onclick attribute.');
$assert($hasInlineEventHandler("<button title='1 > 0' onclick='run()'>Run</button>"), 'A single-quoted greater-than character must not hide a later onclick attribute.');
$assert(!$hasInlineEventHandler('<button title="1 > 0">Run</button>'), 'A double-quoted greater-than character without an event handler must pass.');
$assert(!$hasInlineEventHandler("<button title='1 > 0'>Run</button>"), 'A single-quoted greater-than character without an event handler must pass.');
$assert(!$hasInlineEventHandler('<button title=" onclick=not-an-attribute" data-onclick="not-an-event-handler">Run</button>'), 'Event-like text inside values and data attributes must not be treated as inline event handlers.');

$javascriptComparisonSource = <<<'JAVASCRIPT'
if (i<n) { panel.innerHTML = '<button onclick="run()">Run</button>'; if (j>0) {} }
JAVASCRIPT;
$javascriptComparisonTags = $extractHtmlStartTags($javascriptComparisonSource);
$assert(
    count($javascriptComparisonTags) === 1
        && preg_match('/^<button\b/i', $javascriptComparisonTags[0]) === 1,
    'The scanner must reject `<n)` as a tag candidate and continue to the real button markup.',
);
$assert(
    $hasInlineEventHandler($javascriptComparisonSource),
    'JavaScript comparison syntax must not hide later emitted inline event-handler markup.',
);

$phpComparisonSource = <<<'PHP'
if ($record->count <LIMIT) {
    echo '<script src="/plugin.js"></script>';
}
PHP;
$phpComparisonTags = $extractHtmlStartTags($phpComparisonSource);
$assert(
    count($phpComparisonTags) === 1
        && preg_match('/^<script\b/i', $phpComparisonTags[0]) === 1,
    'The scanner must reject `<LIMIT)` as a tag candidate and continue to the echoed script markup.',
);
$assert(
    $hasScriptWithoutNonce($phpComparisonSource),
    'PHP comparison syntax must not hide later echoed script markup without a nonce.',
);

$assert(!is_file($root . '/src/Twig.php'), 'The plugin-specific standalone Twig environment must be removed.');

$dashboardService = file_get_contents($root . '/src/Service/DashboardService.php');
$configService = file_get_contents($root . '/src/Service/ConfigService.php');
$dashboardTemplate = file_get_contents($root . '/templates/dashboard.html.twig');
$configTemplate = file_get_contents($root . '/templates/config_form.html.twig');
$assert(is_string($dashboardService) && str_contains($dashboardService, "TemplateRenderer::getInstance()->render('@gdmsintegration/dashboard.html.twig'"), 'Dashboard must render through GLPI TemplateRenderer namespace.');
$assert(is_string($configService) && str_contains($configService, "TemplateRenderer::getInstance()->render('@gdmsintegration/config_form.html.twig'"), 'Configuration must render through GLPI TemplateRenderer namespace.');
$assert(!str_contains((string) $dashboardService, 'Twig::get()'), 'Dashboard must not use the standalone Twig environment.');
$assert(!str_contains((string) $configService, 'Twig::get()'), 'Configuration must not use the standalone Twig environment.');

$unconfiguredStart = strpos((string) $dashboardService, 'if (!$is_configured) {');
$configuredLoadStart = strpos((string) $dashboardService, '// Load GDMS-managed devices', $unconfiguredStart === false ? 0 : $unconfiguredStart);
$unconfiguredBranch = $unconfiguredStart !== false && $configuredLoadStart !== false
    ? substr((string) $dashboardService, $unconfiguredStart, $configuredLoadStart - $unconfiguredStart)
    : '';
$assert($unconfiguredBranch !== '', 'Dashboard must retain an early return for an unconfigured GDMS account.');
$assert(!str_contains($unconfiguredBranch, '$js_json'), 'Unconfigured dashboard rendering must not prepare unused JavaScript JSON.');
$assert(!str_contains($unconfiguredBranch, '$nodes'), 'Unconfigured dashboard rendering must not access device nodes before they are loaded.');
$assert(!str_contains($unconfiguredBranch, '$edges'), 'Unconfigured dashboard rendering must not access topology edges before they are loaded.');
$assert(
    str_contains($unconfiguredBranch, "'is_configured' => false")
        && str_contains($unconfiguredBranch, "'config_url'"),
    'Unconfigured dashboard rendering must preserve the setup-link context.',
);
$assert(
    str_contains((string) $dashboardTemplate, '{% if not is_configured %}')
        && str_contains((string) $dashboardTemplate, 'href="{{ config_url }}"')
        && str_contains((string) $dashboardTemplate, 'Set up GDMS'),
    'The unconfigured dashboard template must continue to display its setup link.',
);
$assert(!str_contains((string) $dashboardTemplate, 'sprintf('), 'Dashboard must not call the removed plugin-only sprintf Twig function.');
$assert(substr_count((string) $dashboardTemplate, '|format(chart_days)') === 2, 'Both dashboard chart labels must use Twig format filter.');

if ($autoloadProvided) {
    $rendererClass = \Glpi\Application\View\TemplateRenderer::class;
    $assert(
        class_exists($rendererClass)
            && class_exists(\Twig\Environment::class)
            && class_exists(\Twig\Loader\FilesystemLoader::class),
        'GLPI autoload must expose the core TemplateRenderer and Twig runtime classes.',
    );

    $_SESSION['glpi_use_mode'] = 'normal';
    $constructor = (new ReflectionClass($rendererClass))->getConstructor();
    $firstParameterType = $constructor?->getParameters()[0]->getType() ?? null;
    $usesGlpi11Constructor = $firstParameterType instanceof ReflectionNamedType
        && $firstParameterType->getName() === 'string';

    if ($usesGlpi11Constructor) {
        // GLPI 11 creates its Twig environment and registers the core extensions
        // in TemplateRenderer's constructor. Define the path/cache constants that
        // the normal application bootstrap provides before calling getInstance().
        $glpiRoot = dirname(dirname($argv[1]));
        $cacheRoot = sys_get_temp_dir() . '/gdms-glpi-template-renderer-test';
        $pictureDirectory = $cacheRoot . '/_pictures';
        foreach ([$cacheRoot, $pictureDirectory] as $directory) {
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new RuntimeException('Could not create a temporary GLPI renderer directory: ' . $directory);
            }
        }

        foreach ([
            'GLPI_ROOT' => $glpiRoot,
            'GLPI_STRICT_ENV' => false,
            'GLPI_CACHE_DIR' => $cacheRoot,
            'GLPI_PICTURE_DIR' => $pictureDirectory,
        ] as $constant => $value) {
            if (!defined($constant)) {
                define($constant, $value);
            }
        }

        // GLPI 11 expects the cache directory derived from its already-defined
        // GLPI_FILES_VERSION constant, which may differ from the fixture label.
        $cacheDirectory = \Glpi\Kernel\Kernel::getCacheRootDir() . '/templates';
        if (!is_dir($cacheDirectory) && !mkdir($cacheDirectory, 0777, true) && !is_dir($cacheDirectory)) {
            throw new RuntimeException('Could not create GLPI 11 Twig cache directory: ' . $cacheDirectory);
        }
        if (!is_writable($cacheDirectory)) {
            throw new RuntimeException('GLPI 11 Twig cache directory is not writable: ' . $cacheDirectory);
        }

        // Composer's static-analysis install omits GLPI's illustration frontend
        // assets. The TemplateRenderer constructor only requires readable files;
        // the plugin templates under test do not render illustration components.
        $illustrationDirectory = $glpiRoot . '/public/lib/glpi-project/illustrations';
        $illustrationAssets = [
            $illustrationDirectory . '/icons.json' => "{}\n",
            $illustrationDirectory . '/glpi-illustrations-icons.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"></svg>\n",
            $illustrationDirectory . '/glpi-illustrations-scenes-gradient.svg' => "<svg xmlns=\"http://www.w3.org/2000/svg\"></svg>\n",
        ];
        $createdIllustrationFixtures = [];
        foreach ($illustrationAssets as $assetPath => $assetContent) {
            $assetDirectory = dirname($assetPath);
            if (!is_dir($assetDirectory) && !mkdir($assetDirectory, 0777, true) && !is_dir($assetDirectory)) {
                throw new RuntimeException('Could not create GLPI illustration fixture directory: ' . $assetDirectory);
            }
            if (!is_file($assetPath)) {
                if (file_put_contents($assetPath, $assetContent) === false) {
                    throw new RuntimeException('Could not create GLPI illustration fixture: ' . $assetPath);
                }
                $createdIllustrationFixtures[] = $assetPath;
            }
        }

        $coreRenderer = $rendererClass::getInstance();
        $loader = $coreRenderer->getEnvironment()->getLoader();
        $assert(
            $loader instanceof \Twig\Loader\FilesystemLoader,
            'GLPI 11 TemplateRenderer must use the core FilesystemLoader.',
        );
        $loader->addPath($root . '/templates', 'gdmsintegration');
    } else {
        // GLPI 12 resolves TemplateRenderer from the application container.
        // Provide the core TemplateRenderer class with a Twig environment and
        // plugin namespace, then route getInstance() through that service.
        $loader = new \Twig\Loader\FilesystemLoader($root . '/templates');
        $loader->addPath($root . '/templates', 'gdmsintegration');
        $twig = new \Twig\Environment($loader, [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => false,
        ]);
        $twig->addFunction(new \Twig\TwigFunction(
            '__',
            static fn(string $message, ?string $domain = null): string => $message,
        ));

        $renderer = new $rendererClass($twig);
        $container = new class($renderer) {
            public function __construct(private object $renderer) {}

            public function get(string $serviceId): object
            {
                if ($serviceId !== \Glpi\Application\View\TemplateRenderer::class) {
                    throw new RuntimeException('Unexpected GLPI service requested by TemplateRenderer.');
                }

                return $this->renderer;
            }
        };
        $GLOBALS['kernel'] = new class($container) {
            public function __construct(private object $container) {}

            public function getContainer(): object
            {
                return $this->container;
            }
        };

        $coreRenderer = $rendererClass::getInstance();
        $assert($coreRenderer === $renderer, 'GLPI 12 TemplateRenderer::getInstance() must resolve the core renderer service.');
    }

    $renderedDashboard = $coreRenderer->render('@gdmsintegration/dashboard.html.twig', [
        'is_configured' => true,
        'chart_days' => 7,
        'rows' => [],
        'cards' => [],
        'summary' => [],
        'net_stats' => [],
        'online' => 0,
        'offline' => 0,
        'total' => 0,
        'pct' => 0,
        'total_networks' => 0,
        'critical_devices' => [],
        'ops_summary' => [],
        'chart_datasets' => [['label' => 'test', 'data' => []]],
        'chart_labels' => [],
        'nodes' => [],
        'edges' => [],
        'show_topology' => false,
        'has_gwn_config' => false,
        'fp_lang' => 'en',
        'fp_region' => 'US',
        'js_json' => [],
    ]);
    $assert(
        str_contains($renderedDashboard, 'Based on availability and synchronization — last 7 days.')
            && str_contains($renderedDashboard, 'Online % — last 7 days'),
        'The GLPI TemplateRenderer must compile and render both dashboard labels.',
    );

    $renderedUnconfiguredDashboard = $coreRenderer->render('@gdmsintegration/dashboard.html.twig', [
        'is_configured' => false,
        'config_url' => '/plugins/gdmsintegration/config',
    ]);
    $assert(
        str_contains($renderedUnconfiguredDashboard, 'href="/plugins/gdmsintegration/config"')
            && str_contains($renderedUnconfiguredDashboard, 'Set up GDMS'),
        'The GLPI TemplateRenderer must render the setup link without device or JavaScript dashboard data.',
    );

    $renderedConfig = $coreRenderer->render('@gdmsintegration/config_form.html.twig', [
        'cur' => [],
        'entities_id' => 42,
        'entity_dropdown' => '<select name="entities_id"><option value="42">Test entity</option></select>',
        'has_gdms' => false,
        'has_gwn' => false,
        'refresh_interval' => 300,
        'chart_days' => 60,
        'show_topology' => 1,
        'ip_version' => 'ipv4',
        'ticket_requester_id' => 0,
        'ticket_requesttype_id' => 0,
        'ticket_requesttype_options' => [],
        'ticket_category_network_id' => 0,
        'ticket_category_telephony_id' => 0,
        'ticket_category_options' => [],
        'wan_debounce_seconds' => 120,
        'wan_tickets_enabled' => 1,
        'gwn_alert_tickets_enabled' => 1,
        'max_xlsx_size_mb' => 5,
        'history_retention_days' => 30,
        'tickets_phone' => 1,
        'tickets_router' => 1,
        'tickets_switch' => 1,
        'tickets_ap' => 1,
        'tickets_pbx' => 1,
        'users_options' => [],
        'dashboard_url' => '/plugins/gdmsintegration/dashboard',
        'plugin_update' => ['update_available' => false, 'latest_version' => null, 'current_version' => '1.6.9'],
        'csrf_main' => 'csrf-main',
        'csrf_history' => 'csrf-history',
        'csrf_export' => 'csrf-export',
    ]);
    $assert(
        str_contains($renderedConfig, '<select name="entities_id">')
            && str_contains($renderedConfig, 'name="_glpi_csrf_token"'),
        'The GLPI TemplateRenderer must compile and render the configuration form and its CSRF fields.',
    );

    foreach ($createdIllustrationFixtures ?? [] as $fixturePath) {
        if (is_file($fixturePath) && !unlink($fixturePath)) {
            throw new RuntimeException('Could not remove temporary GLPI illustration fixture: ' . $fixturePath);
        }
    }
}

$dashboardScripts = preg_match_all('/<script\b/i', (string) $dashboardTemplate);
$configScripts = preg_match_all('/<script\b/i', (string) $configTemplate);
$assert($dashboardScripts === 0, 'Dashboard Twig must not contain script tags; assets are registered through GLPI.');
$assert($configScripts === 0, 'Configuration Twig must not contain script tags; config.js is registered through GLPI.');

foreach ([$dashboardTemplate, $configTemplate] as $template) {
    $assert(!$hasInlineEventHandler((string) $template), 'Templates must not contain inline HTML event-handler attributes.');
    $assert(!preg_match('/javascript\s*:/i', (string) $template), 'Templates must not contain javascript: URLs.');
}

$setup = file_get_contents($root . '/setup.php');
$assert(str_contains((string) $setup, 'Hooks::ADD_JAVASCRIPT'), 'Page JavaScript must be registered through GLPI ADD_JAVASCRIPT so its CSP nonce is applied.');
foreach (['public/js/config.js', 'public/js/dashboard.js', 'public/js/vis-network.min.js'] as $asset) {
    $assert(is_file($root . '/' . $asset), sprintf('CSP-aware external JavaScript asset is missing: %s', $asset));
}
$initStart = strpos((string) $setup, 'function plugin_init_gdmsintegration');
$initEnd = strpos((string) $setup, "\n}", $initStart === false ? 0 : $initStart);
$initBody = $initStart !== false && $initEnd !== false ? substr((string) $setup, $initStart, $initEnd - $initStart) : '';
$assert(!str_contains($initBody, 'plugin_gdmsintegration_ensure_cron_task'), 'Plugin initialization must not query/repair CronTask on each request.');


/**
 * Repository-wide CSP source audit. The runtime files are deliberately scanned
 * instead of limiting coverage to the two page templates: regressions can be
 * introduced by PHP-generated markup, a new Twig partial, or page JavaScript.
 */
$runtimePhpTwigFiles = [
    $root . '/setup.php',
    $root . '/hook.php',
];
$collectRuntimeFiles = static function (string $directory, array $extensions): array {
    if (!is_dir($directory)) {
        throw new RuntimeException('Required runtime source directory is missing: ' . $directory);
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $fileInfo) {
        if ($fileInfo->isFile() && in_array(strtolower($fileInfo->getExtension()), $extensions, true)) {
            $files[] = $fileInfo->getPathname();
        }
    }

    sort($files);
    return $files;
};
$runtimePhpTwigFiles = array_merge(
    $runtimePhpTwigFiles,
    $collectRuntimeFiles($root . '/src', ['php']),
    $collectRuntimeFiles($root . '/templates', ['twig']),
);
$runtimePhpTwigFiles = array_values(array_unique($runtimePhpTwigFiles));
$assert(count($runtimePhpTwigFiles) >= 4, 'The repository-wide CSP scan must include plugin PHP and Twig runtime sources.');

$deprecatedCspPatterns = [
    'Dropdown on_change option' => '/\bon_change[\'\"]?\s*(?:=>|:)/i',
    'HTML onclick callback option' => '/[\'\"]onclick[\'\"]\s*=>|\bonclick\s*:/i',
    'legacy confirmation callbacks' => '/\b(?:confirmaction|addConfirmationOnAction|getConfirmationOnActionScript)\b/i',
    'Html::link()' => '/\bHtml::link\s*\(/i',
    'showHideDiv()' => '/\bshowHideDiv\s*\(/i',
    'toogle()' => '/\btoogle\s*\(/i',
];

foreach ($runtimePhpTwigFiles as $sourcePath) {
    $source = file_get_contents($sourcePath);
    $assert(is_string($source), 'Could not read runtime source file: ' . $sourcePath);
    $relativePath = substr($sourcePath, strlen($root) + 1);

    $assert(
        !$hasScriptWithoutNonce($source),
        $relativePath . ' contains a script tag without a real CSP nonce attribute. Use GLPI Html::script()/scriptBlock() or the JavaScript hook.',
    );

    $assert(
        !$hasInlineEventHandler($source),
        $relativePath . ' contains an inline HTML event handler blocked by GLPI CSP.',
    );
    $assert(
        !preg_match('/\bjavascript\s*:/i', $source),
        $relativePath . ' contains a javascript: URL blocked by GLPI CSP.',
    );

    foreach ($deprecatedCspPatterns as $label => $pattern) {
        $assert(!preg_match($pattern, $source), $relativePath . ' uses deprecated CSP-incompatible GLPI API: ' . $label . '.');
    }
}

$firstPartyJavaScriptFiles = [
    $root . '/public/js/config.js',
    $root . '/public/js/dashboard.js',
];
foreach ($firstPartyJavaScriptFiles as $scriptPath) {
    $script = file_get_contents($scriptPath);
    $assert(is_string($script), 'First-party JavaScript asset is missing or unreadable: ' . $scriptPath);
    $relativePath = substr($scriptPath, strlen($root) + 1);

    $assert(
        !preg_match('/(?:\$|\bjQuery)\s*\.\s*globalEval\s*\(/i', $script),
        $relativePath . ' uses jQuery globalEval, which is not supported by GLPI CSP.',
    );
    $assert(
        !preg_match('/\bdocument\s*\.\s*createElement\s*\(\s*[\'"]script[\'"]\s*\)/i', $script),
        $relativePath . ' creates script elements dynamically. Register page scripts through Hooks::ADD_JAVASCRIPT so GLPI can attach the nonce.',
    );
    $assert(
        !preg_match('/\bjavascript\s*:/i', $script),
        $relativePath . ' contains a javascript: URL blocked by GLPI CSP.',
    );
    $assert(
        !$hasInlineEventHandler($script),
        $relativePath . ' generates an inline HTML event-handler attribute blocked by GLPI CSP.',
    );
}

$setup = file_get_contents($root . '/setup.php');
$assert(
    preg_match("/'csp_compliant'\s*=>\s*true\s*,/", (string) $setup) === 1,
    'The plugin must declare strict boolean csp_compliant => true only after source checks pass.',
);
foreach (['js/config.js', 'js/dashboard.js', 'js/vis-network.min.js'] as $asset) {
    $assert(str_contains((string) $setup, "'" . $asset . "'"), 'The page-specific GLPI JavaScript hook must register ' . $asset . '.');
}

if ($autoloadProvided) {
    foreach ([
        'configured dashboard' => $renderedDashboard,
        'unconfigured dashboard' => $renderedUnconfiguredDashboard,
        'configuration page' => $renderedConfig,
    ] as $pageName => $markup) {
        $assert(
            !$hasScriptWithoutNonce($markup),
            'Rendered ' . $pageName . ' contains a script tag without a real CSP nonce attribute.',
        );
        $assert(
            !$hasInlineEventHandler($markup),
            'Rendered ' . $pageName . ' contains an inline HTML event handler.',
        );
        $assert(
            !preg_match('/\bjavascript\s*:/i', $markup),
            'Rendered ' . $pageName . ' contains a javascript: URL.',
        );
    }
}

if ($autoloadProvided) {
    fwrite(STDOUT, "PASS: GLPI TemplateRenderer/Twig runtime integration checks.\n");
} else {
    fwrite(STDOUT, "SKIP: GLPI TemplateRenderer runtime integration (no GLPI Composer autoload supplied).\n");
}
fwrite(STDOUT, "PASS: repository-wide CSP source regression checks.\n");
