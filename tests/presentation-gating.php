<?php
define('ABSPATH', __DIR__);

function pg_assert($value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

$GLOBALS['pg_actions'] = [];
$GLOBALS['pg_filters'] = [];
$GLOBALS['pg_is_admin'] = false;
$GLOBALS['pg_is_singular'] = false;
$GLOBALS['pg_queried_id'] = 0;
$GLOBALS['pg_queried_object'] = null;
$GLOBALS['pg_post_meta'] = [];
$GLOBALS['pg_scripts'] = (object) ['registered' => [], 'queue' => []];
$GLOBALS['pg_styles'] = [];
$GLOBALS['pg_inline_scripts'] = [];
$GLOBALS['pg_inline_styles'] = [];
$GLOBALS['pg_translations'] = [];

function add_action($name, $callback, $priority = 10)
{
    $GLOBALS['pg_actions'][$name][] = [$priority, $callback];
}
function add_filter($name, $callback, $priority = 10)
{
    $GLOBALS['pg_filters'][$name][] = [$priority, $callback];
}
function remove_filter($name, $callback, $priority = 10) {}
function apply_filters($name, $value, ...$args)
{
    $list = $GLOBALS['pg_filters'][$name] ?? [];
    usort($list, static fn($a, $b) => $a[0] <=> $b[0]);
    foreach ($list as [, $callback]) {
        $value = $callback($value, ...$args);
    }
    return $value;
}
function is_admin()
{
    return $GLOBALS['pg_is_admin'];
}
function is_singular()
{
    return $GLOBALS['pg_is_singular'];
}
function get_queried_object_id()
{
    return $GLOBALS['pg_queried_id'];
}
function get_queried_object()
{
    return $GLOBALS['pg_queried_object'];
}
function get_post_meta($id, $key, $single = false)
{
    return $GLOBALS['pg_post_meta'][$id][$key] ?? '';
}
function get_locale()
{
    return 'zh_CN';
}
function get_user_locale()
{
    return 'zh_CN';
}
function get_option($name, $default = false)
{
    return $default;
}
function plugin_basename($file)
{
    return basename(dirname($file)) . '/' . basename($file);
}
function load_plugin_textdomain($domain, $deprecated, $path) {}
function plugins_url($path, $file)
{
    return '/plugin/' . $path;
}
function wp_json_encode($value)
{
    return json_encode($value);
}
function mbb_asset($name)
{
    return $name;
}
function mbb_emoji_config()
{
    return [];
}
function wp_scripts()
{
    return $GLOBALS['pg_scripts'];
}
function wp_register_script($handle, $url, $deps = [], $version = null, $footer = false)
{
    $GLOBALS['pg_scripts']->registered[$handle] = (object) [
        'handle' => $handle,
        'src' => $url,
        'deps' => $deps,
        'ver' => $version,
        'in_footer' => $footer,
    ];
}
function wp_enqueue_script($handle, $url = '', $deps = [], $version = null, $footer = false)
{
    if ($url !== '') {
        wp_register_script($handle, $url, $deps, $version, $footer);
    }
    if (!in_array($handle, $GLOBALS['pg_scripts']->queue, true)) {
        $GLOBALS['pg_scripts']->queue[] = $handle;
    }
}
function wp_script_is($handle, $status = 'enqueued')
{
    return $status === 'enqueued'
        ? in_array($handle, $GLOBALS['pg_scripts']->queue, true)
        : isset($GLOBALS['pg_scripts']->registered[$handle]);
}
function wp_add_inline_script($handle, $script, $position = 'after')
{
    $GLOBALS['pg_inline_scripts'][$handle][$position][] = $script;
}
function wp_localize_script($handle, $name, $value)
{
    wp_add_inline_script($handle, 'window.' . $name . '=' . json_encode($value) . ';', 'before');
}
function wp_set_script_translations($handle, $domain, $path)
{
    $GLOBALS['pg_translations'][$handle] = ['domain' => $domain, 'path' => $path];
}
function wp_enqueue_style($handle, $url = '', $deps = [], $version = null)
{
    $GLOBALS['pg_styles'][$handle] = $url;
}
function wp_add_inline_style($handle, $css)
{
    $GLOBALS['pg_inline_styles'][$handle][] = $css;
}
function wp_print_styles($handles) {}

require __DIR__ . '/../plugin/includes/i18n.php';
mbb_i18n_register();
require __DIR__ . '/../plugin/includes/admin-settings.php';
require __DIR__ . '/../plugin/components.php';
require __DIR__ . '/../plugin/presentation.php';

function pg_reset(): void
{
    $GLOBALS['pg_is_admin'] = false;
    $GLOBALS['pg_is_singular'] = false;
    $GLOBALS['pg_queried_id'] = 0;
    $GLOBALS['pg_queried_object'] = null;
    $GLOBALS['pg_post_meta'] = [];
    $GLOBALS['pg_scripts'] = (object) ['registered' => [], 'queue' => []];
    $GLOBALS['pg_styles'] = [];
    $GLOBALS['pg_inline_scripts'] = [];
    $GLOBALS['pg_inline_styles'] = [];
    $GLOBALS['pg_translations'] = [];
    unset(
        $GLOBALS['wp_query'],
        $GLOBALS['post'],
        $GLOBALS['pg_filters']['markbridge_enqueue_presentation_loader'],
    );
    // Simulate init-registered (not enqueued) frontend scripts.
    wp_register_script('mbb-diagnostics', '/plugin/diagnostics.js', [], '1', true);
    wp_register_script('mbb-math-explorer', '/plugin/math-explorer.js', ['mbb-i18n'], '1', true);
    wp_register_script(
        'mbb-math',
        '/plugin/math.js',
        ['mbb-diagnostics', 'mbb-math-explorer'],
        '1',
        true,
    );
}

function pg_run_hook(string $hook): void
{
    $list = $GLOBALS['pg_actions'][$hook] ?? [];
    usort($list, static fn($a, $b) => $a[0] <=> $b[0]);
    foreach ($list as [, $callback]) {
        $callback();
    }
}

function pg_resolved_handles(): array
{
    $resolved = [];
    $visit = static function (string $handle) use (&$visit, &$resolved): void {
        if (isset($resolved[$handle])) {
            return;
        }
        $script = $GLOBALS['pg_scripts']->registered[$handle] ?? null;
        if ($script) {
            foreach ($script->deps as $dep) {
                $visit($dep);
            }
        }
        $resolved[$handle] = true;
    };
    foreach ($GLOBALS['pg_scripts']->queue as $handle) {
        $visit($handle);
    }
    return array_keys($resolved);
}

// 1. Plain non-MBB public page (e.g. /, /tools/, /json-formatter/, /2048-2/): 0 MBB scripts/i18n.
pg_reset();
$GLOBALS['wp_query'] = (object) [
    'posts' => [
        (object) [
            'ID' => 10,
            'post_content' =>
                '<div class="tool-app"><textarea>{"a": 1, "b": ":smile:"}</textarea><style>a:hover{color:red}</style><script>const x = ":wave:";</script><p>Plain utility page.</p></div>',
        ],
    ],
    'comments' => [(object) ['comment_content' => '<p>Plain comment without markdown.</p>']],
];
pg_run_hook('wp_enqueue_scripts');
mbb_detect_presentation($GLOBALS['wp_query']->posts[0]->post_content);
pg_run_hook('wp_print_footer_scripts');
$loaded = pg_resolved_handles();
$printedInline = array_intersect_key($GLOBALS['pg_inline_scripts'], array_flip($loaded));
pg_assert(
    $loaded === [] &&
        $printedInline === [] &&
        !isset($GLOBALS['pg_inline_scripts']['mbb-presentation-loader']) &&
        $GLOBALS['pg_styles'] === [],
    'Non-MBB page enqueued MarkBridge assets: ' . implode(',', $loaded),
);

// 2. MBB post (_mbb_origin === markdown_import) enqueues loader + mbb-i18n-frontend (never full mbb-i18n).
pg_reset();
$GLOBALS['pg_is_singular'] = true;
$GLOBALS['pg_queried_id'] = 20;
$GLOBALS['pg_post_meta'][20]['_mbb_origin'] = 'markdown_import';
$GLOBALS['wp_query'] = (object) [
    'posts' => [
        (object) ['ID' => 20, 'post_content' => '<p>Plain paragraph inside an MBB post.</p>'],
    ],
];
pg_run_hook('wp_enqueue_scripts');
pg_run_hook('wp_print_footer_scripts');
$loaded = pg_resolved_handles();
pg_assert(
    in_array('mbb-presentation-loader', $loaded, true) &&
        in_array('mbb-i18n-frontend', $loaded, true) &&
        !in_array('mbb-i18n', $loaded, true),
    'MBB post did not load presentation-loader with frontend-only i18n: ' . implode(',', $loaded),
);

// 3. Non-MBB post triggers: code block, mbb/ block, wp-block-details, footnote, emoji, shortcode, markdown comment.
foreach (
    [
        'code' => '<pre><code class="language-js">const n = 1;</code></pre>',
        'mbb-block' =>
            '<!-- wp:mbb/collapse {"title":"Hint"} --><p>Body</p><!-- /wp:mbb/collapse -->',
        'details-block' =>
            '<!-- wp:details --><details class="wp-block-details"><summary>More</summary></details><!-- /wp:details -->',
        'footnote' => '<p>Note<span class="mbb-footnote-ref" data-mbb-footnote="n1">1</span></p>',
        'emoji' => '<p>Hello :smile:</p>',
        'shortcode' => '<p>[markbridge_widget id="1"]</p>',
    ]
    as $label => $content
) {
    pg_reset();
    $GLOBALS['wp_query'] = (object) [
        'posts' => [(object) ['ID' => 30, 'post_content' => $content]],
    ];
    pg_run_hook('wp_enqueue_scripts');
    pg_run_hook('wp_print_footer_scripts');
    $loaded = pg_resolved_handles();
    pg_assert(
        in_array('mbb-presentation-loader', $loaded, true) &&
            in_array('mbb-i18n-frontend', $loaded, true) &&
            !in_array('mbb-i18n', $loaded, true),
        'Trigger "' . $label . '" did not load presentation-loader + frontend i18n',
    );
}

// 4. Markdown comment on a plain post triggers loader + frontend i18n.
pg_reset();
$GLOBALS['wp_query'] = (object) [
    'posts' => [(object) ['ID' => 31, 'post_content' => '<p>Plain post</p>']],
    'comments' => [(object) ['comment_content' => '<pre><code>comment code</code></pre>']],
];
pg_run_hook('wp_enqueue_scripts');
pg_run_hook('wp_print_footer_scripts');
$loaded = pg_resolved_handles();
pg_assert(
    in_array('mbb-presentation-loader', $loaded, true) &&
        in_array('mbb-i18n-frontend', $loaded, true) &&
        !in_array('mbb-i18n', $loaded, true),
    'Comment markdown did not trigger presentation-loader + frontend i18n',
);

// 5. Late-render fallback: page starts plain (0 scripts at wp_enqueue_scripts), late content triggers footer load.
pg_reset();
$GLOBALS['wp_query'] = (object) [
    'posts' => [(object) ['ID' => 40, 'post_content' => '<p>Plain initial body</p>']],
];
pg_run_hook('wp_enqueue_scripts');
pg_assert(
    pg_resolved_handles() === [],
    'Plain page should not enqueue anything before late content renders',
);
mbb_detect_presentation('<div data-mbb-teaching="collapse"><p>Late rendered block</p></div>');
pg_run_hook('wp_print_footer_scripts');
$loaded = pg_resolved_handles();
pg_assert(
    in_array('mbb-presentation-loader', $loaded, true) &&
        in_array('mbb-i18n-frontend', $loaded, true) &&
        !in_array('mbb-i18n', $loaded, true),
    'Late-rendered content did not enqueue presentation-loader + frontend i18n',
);

// 6. Filter opt-in on an otherwise empty page.
pg_reset();
add_filter('markbridge_enqueue_presentation_loader', static fn() => true);
pg_run_hook('wp_enqueue_scripts');
pg_run_hook('wp_print_footer_scripts');
$loaded = pg_resolved_handles();
pg_assert(
    in_array('mbb-presentation-loader', $loaded, true) &&
        in_array('mbb-i18n-frontend', $loaded, true) &&
        !in_array('mbb-i18n', $loaded, true),
    'Filter opt-in did not enqueue presentation-loader + frontend i18n',
);

// 7. Browser presentation fixture plain mode outputs zero scripts and styles.
$plainFixture = json_decode(
    (string) shell_exec(
        escapeshellarg(PHP_BINARY) .
            ' ' .
            escapeshellarg(__DIR__ . '/browser/presentation-assets.php') .
            ' plain',
    ),
    true,
    16,
    JSON_THROW_ON_ERROR,
);
pg_assert(
    $plainFixture['scripts'] === [] && $plainFixture['styles'] === [],
    'Plain presentation-assets fixture must enqueue 0 scripts and 0 styles',
);

echo "Presentation gating, late-render fallback, opt-in filter and 0-byte non-MBB check passed.\n";
