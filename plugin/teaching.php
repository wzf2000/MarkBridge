<?php

// Standalone CLI conversion and model tests remain supported; direct web access requires WordPress.
if (!defined('ABSPATH')) {
    if (PHP_SAPI !== 'cli') {
        exit();
    }
}

require_once __DIR__ . '/relation-map-documents.php';
require_once __DIR__ . '/code-runner-static.php';
// Protect literal shortcode syntax in derived code-tabs JSON strings, not array syntax.
// JSON decoding still yields exactly the same configuration and original code bytes.
function mbb_code_tabs_config_json(array $config): string
{
    $json = mbb_component_json($config, JSON_THROW_ON_ERROR);
    // JSON punctuation is ASCII. Skip each escape pair so escaped quotes stay inside strings.
    $inside = false;
    $start = 0;
    $out = '';
    for ($i = 0, $length = strlen($json); $i < $length; ++$i) {
        if ($json[$i] === '\\') {
            ++$i;
        } elseif ($json[$i] === '"') {
            $inside = !$inside;
        } elseif ($inside && $json[$i] === '[') {
            $out .= substr($json, $start, $i - $start) . '\u005b';
            $start = $i + 1;
        }
    }
    return $start ? $out . substr($json, $start) : $json;
}
// Derived labels use the current locale; canonical paired markup remains locale independent.
function mbb_code_tabs_summary_text(int $startLine, string $highlights): string
{
    return sprintf(mbb_t('Starting line: %1$s'), $startLine) .
        ($highlights !== '' ? '; ' . sprintf(mbb_t('Highlighted lines: %1$s'), $highlights) : '');
}
// Frontend enhancement never changes stored markup or paragraph identity.
add_action('init', static function () {
    $schemas = json_decode(
        file_get_contents(__DIR__ . '/includes/php-converter/block-capabilities.json'),
        true,
    );
    foreach (
        [
            'identity',
            'collapse',
            'steps',
            'step',
            'code-compare',
            'component',
            'code-tabs',
            'object',
            'statement',
            'bibliography',
        ]
        as $kind
    ) {
        $attrs = [];
        foreach ($schemas['mbb/' . $kind] as $key => $type) {
            $attrs[$key] = ['type' => $type === 'integer' ? 'number' : $type];
        }
        register_block_type('mbb/' . $kind, ['api_version' => 3, 'attributes' => $attrs]);
    }
});
function mbb_enqueue_teaching_assets()
{
    if (function_exists('mbb_enqueue_diagnostics')) {
        mbb_enqueue_diagnostics();
    }
    wp_enqueue_script(
        'mbb-components',
        plugins_url(mbb_asset('components.js'), __FILE__),
        function_exists('mbb_enqueue_diagnostics') ? ['mbb-diagnostics'] : [],
        substr(hash_file('sha256', __DIR__ . '/components.js'), 0, 12),
        true,
    );
    static $registryAttached = false;
    if (!$registryAttached) {
        $registryAttached = true;
        wp_add_inline_script(
            'mbb-components',
            'window.MBBComponents=' .
                mbb_component_json(
                    mbb_component_page_providers(),
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
                ) .
                ';window.MBB_COMPONENTS_READER=' .
                (!is_admin() ? 'true' : 'false') .
                ';',
            'before',
        );
    }
    wp_enqueue_script(
        'mbb-teaching',
        plugins_url(mbb_asset('teaching.js'), __FILE__),
        [],
        substr(hash_file('sha256', __DIR__ . '/teaching.js'), 0, 12),
        true,
    );
    wp_enqueue_style(
        'mbb-reader-diagrams',
        plugins_url(mbb_asset('reader-diagrams.css'), __FILE__),
        [],
        substr(hash_file('sha256', __DIR__ . '/reader-diagrams.css'), 0, 12),
    );
    wp_enqueue_style(
        'mbb-teaching',
        plugins_url(mbb_asset('teaching.css'), __FILE__),
        [],
        substr(hash_file('sha256', __DIR__ . '/teaching.css'), 0, 12),
    );
}
add_filter(
    'render_block',
    static function ($html, $block) {
        $name = $block['blockName'] ?? '';
        if ($name === 'core/details' && empty($block['attrs']['name'])) {
            if (!is_admin()) {
                mbb_enqueue_teaching_assets();
            }
            return preg_replace(
                '/^(\s*)<details\b/',
                '$1<details data-mbb-teaching="native-details"',
                $html,
                1,
            );
        }
        if (!str_starts_with($name, 'mbb/')) {
            return $html;
        }
        $kind = substr($name, 4);
        if (
            !in_array(
                $kind,
                ['collapse', 'steps', 'step', 'code-compare', 'component', 'code-tabs'],
                true,
            )
        ) {
            return $html;
        }
        if (!is_admin()) {
            mbb_enqueue_teaching_assets();
        }
        // Validated block attributes travel separately from escaped code/text markup.
        $attrs = $block['attrs'] ?? [];
        $config = array_intersect_key(
            $attrs,
            array_flip([
                'open',
                'mode',
                'previous',
                'next',
                'full',
                'leftHighlights',
                'rightHighlights',
            ]),
        );
        if ($kind === 'code-tabs') {
            $config = array_intersect_key($attrs, array_flip(['defaultTab', 'tabs']));
            if (($attrs['version'] ?? 1) === 2) {
                $config['version'] = 2;
            }
            if (($attrs['version'] ?? 1) === 2) {
                $summaryIndex = 0;
                $html = preg_replace_callback(
                    '/<p data-mbb-generated="" class="mbb-code-line-summary">[^<]*<\/p>/',
                    static function ($match) use (&$summaryIndex, $attrs) {
                        $tab = $attrs['tabs'][$summaryIndex++] ?? null;
                        return is_array($tab) &&
                            is_int($tab['startLine'] ?? null) &&
                            is_string($tab['highlights'] ?? null)
                            ? '<p data-mbb-generated="" class="mbb-code-line-summary">' .
                                    esc_html(
                                        mbb_code_tabs_summary_text(
                                            $tab['startLine'],
                                            $tab['highlights'],
                                        ),
                                    ) .
                                    '</p>'
                            : $match[0];
                    },
                    $html,
                );
            }
        }
        if ($kind === 'component') {
            if (
                ($attrs['component'] ?? '') === 'code-runner' &&
                in_array($attrs['componentVersion'] ?? '', ['0.1.0', '0.2.0'], true)
            ) {
                return mbb_code_runner_render($html, $attrs);
            }
            if (
                in_array(
                    $attrs['params']['format'] ?? null,
                    ['relation-map/v2', 'relation-map/v3', 'knowledge-map/v1'],
                    true,
                )
            ) {
                return mbb_relation_map_v2_render($html, $attrs);
            }
            $paramsConsistent = true;
            if (
                preg_match(
                    '/<p data-mbb-generated="" class="mbb-component-params">([A-Za-z0-9+\/=]*)<\/p>/',
                    $html,
                    $m,
                )
            ) {
                $params = json_decode(base64_decode($m[1], true), false, 16);
                $paramsConsistent =
                    json_decode(base64_decode($m[1], true), true, 16) ===
                    ($attrs['params'] ?? null);
                if ($params instanceof stdClass) {
                    $attrs['params'] = $params;
                }
            }
            $p = mbb_component_provider(
                $attrs['component'] ?? '',
                $attrs['componentVersion'] ?? '',
            );
            $config = [
                'component' => $attrs['component'] ?? '',
                'componentVersion' => $attrs['componentVersion'] ?? '',
                'params' => $attrs['params'] ?? (object) [],
                ...isset($attrs['activity']) ? ['activity' => $attrs['activity']] : [],
                'status' => !$p
                    ? 'missing'
                    : ($p['version'] !== ($attrs['componentVersion'] ?? '')
                        ? 'incompatible'
                        : $p['status']),
            ];
            if (
                $config['status'] === 'available' &&
                ((isset($attrs['activity']) && ($p['activityVersion'] ?? null) !== 1) ||
                    !$paramsConsistent ||
                    !mbb_component_pure_params($config['params']) ||
                    !mbb_component_schema($config['params'], $p['schema']) ||
                    !mbb_component_domain_valid(
                        $attrs['component'],
                        $attrs['componentVersion'],
                        $config['params'],
                        isset($attrs['activity'])
                            ? json_decode(mbb_component_json($attrs['activity']))
                            : null,
                    ))
            ) {
                $config['status'] = 'invalid-params';
            }
            if ($config['status'] === 'available') {
                $config['provider'] = mbb_component_public($p);
            }
        }
        if ($kind === 'steps') {
            $config['mode'] = apply_filters(
                'markbridge_teaching_steps_mode',
                $config['mode'] ?? 'full',
                $block,
            );
        }
        return preg_replace_callback(
            '/^(\s*)<div\b/',
            static fn($match) => $match[1] .
                '<div data-mbb-teaching="' .
                esc_attr($kind) .
                '" data-mbb-teaching-config="' .
                esc_attr(
                    $kind === 'code-tabs'
                        ? mbb_code_tabs_config_json($config)
                        : mbb_component_json($config),
                ) .
                '"',
            $html,
            1,
        );
    },
    10,
    2,
);

add_action(
    'wp_enqueue_scripts',
    static function () {
        global $wp_query;
        foreach ($wp_query->posts ?? [] as $post) {
            if (
                is_object($post) &&
                preg_match(
                    '/<!-- wp:mbb\/(collapse|steps|step|code-compare|component|code-tabs)\b/',
                    $post->post_content ?? '',
                )
            ) {
                mbb_enqueue_teaching_assets();
                break;
            }
        }
    },
    10,
);

add_action('enqueue_block_assets', static function () {
    if (is_admin()) {
        wp_enqueue_style(
            'mbb-teaching',
            plugins_url(mbb_asset('teaching.css'), __FILE__),
            [],
            substr(hash_file('sha256', __DIR__ . '/teaching.css'), 0, 12),
        );
    }
});
