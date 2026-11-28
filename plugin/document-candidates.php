<?php
/** Read-only body candidates. No persistence or background jobs. */
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') {
    exit();
}
function mbb_document_tools_fail(): never
{
    throw new RuntimeException('document_candidate');
}
function mbb_document_tools_pins(string $serialized): string
{
    $pins = [];
    foreach (mbb_component_descriptors($serialized) as $a) {
        $key = $a->component . '@' . $a->componentVersion;
        if (isset($pins[$key])) {
            continue;
        }
        $p = mbb_component_provider($a->component, $a->componentVersion);
        if (!$p || $p['status'] !== 'available' || !empty($p['integrityChanged'])) {
            mbb_document_tools_fail();
        }
        $file = $p['resource']['file'];
        clearstatcache(true, $file);
        if (
            !is_file($file) ||
            is_link($file) ||
            filesize($file) > 524288 ||
            !hash_equals($p['resource']['sha256'], (string) hash_file('sha256', $file))
        ) {
            mbb_document_tools_fail();
        }
        $pins[$key] = [
            'definition' => markbridge_teaching_component_fingerprint($a->component, $p),
            'projection' => mbb_component_projection_fingerprint(
                $a->component,
                $a->componentVersion,
            ),
            'group' =>
                ($p['protocolVersion'] ?? 1) === 2
                    ? mbb_component_v2_check($p)['plan']['groupSha256']
                    : null,
        ];
    }
    ksort($pins);
    return hash('sha256', mbb_component_json($pins));
}
function mbb_document_tools_current(int $id, string $expected): array
{
    mbb_references_fresh_user();
    mbb_references_fresh_post($id);
    $snapshot = mbb_merge_current($id, $expected);
    $document = $snapshot['document'];
    $identity = mbb_references_projection($document['serialized'])['identity'];
    if ($identity) {
        global $wpdb;
        $control = mbb_references_control();
        $tables = mbb_references_tables();
        if (!$control || $control['state'] !== 'ready') {
            mbb_document_tools_fail();
        }
        $claim = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT post_id,pair_hash FROM {$tables['claims']} WHERE generation=%d AND namespace_key=%s AND document_key=%s",
                $control['active_generation'],
                $identity['namespace'],
                $identity['document'],
            ),
            ARRAY_A,
        );
        if (
            !$claim ||
            (int) $claim['post_id'] !== $id ||
            !hash_equals($claim['pair_hash'], mbb_references_pair_hash(get_post($id)))
        ) {
            mbb_document_tools_fail();
        }
    }
    $file = null;
    if ($snapshot['source_managed']) {
        $path = mbb_source_read_target(get_post($id));
        if (is_wp_error($path)) {
            mbb_document_tools_fail();
        }
        clearstatcache(true, $path);
        $stat = stat($path);
        if (
            !$stat ||
            !hash_equals($snapshot['source_sha256'], hash('sha256', mbb_merge_read_source($path)))
        ) {
            mbb_document_tools_fail();
        }
        $file = hash(
            'sha256',
            mbb_component_json([
                $path,
                $stat['dev'],
                $stat['ino'],
                $stat['size'],
                $stat['mtime'],
                $stat['ctime'],
                $snapshot['source_sha256'],
            ]),
        );
    }
    $claims = [
        'schema' => 1,
        'actor' => get_current_user_id(),
        'blog' => get_current_blog_id(),
        'site' => mbb_resource_site(),
        'session' => hash('sha256', wp_get_session_token()),
        'post' => $id,
        'expected' => $snapshot['expected'],
        'binding' => mbb_binding_projection(get_post($id)),
        'source' => hash('sha256', $document['source']),
        'serialized' => hash('sha256', $document['serialized']),
        'identity' => $identity,
        'file' => $file,
        'pins' => mbb_document_tools_pins($document['serialized']),
    ];
    mbb_merge_assert_current($snapshot, $id);
    return ['snapshot' => $snapshot, 'claims' => $claims];
}
function mbb_document_tools_sign(string $json): string
{
    return hash_hmac('sha256', "mbb-document-capture-v1\0" . $json, wp_salt('auth'));
}
function mbb_document_tools_receipt(array $claims): string
{
    $json = mbb_component_json($claims);
    return rtrim(strtr(base64_encode($json), '+/', '-_'), '=') .
        '.' .
        mbb_document_tools_sign($json);
}
function mbb_document_tools_verify(mixed $receipt): array
{
    if (!is_string($receipt) || strlen($receipt) > 8192) {
        mbb_document_tools_fail();
    }
    $parts = explode('.', $receipt);
    $json = count($parts) === 2 ? base64_decode(strtr($parts[0], '-_', '+/'), true) : false;
    if (!is_string($json) || !hash_equals(mbb_document_tools_sign($json), $parts[1])) {
        mbb_document_tools_fail();
    }
    $claims = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    if (
        !is_array($claims) ||
        !is_int($claims['expires'] ?? null) ||
        $claims['expires'] <= time() ||
        $claims['expires'] > time() + 900
    ) {
        mbb_document_tools_fail();
    }
    return $claims;
}
/** Decode only the authenticated HTTP JSON body; request parameter precedence is irrelevant. */
function mbb_document_tools_fields($post): array
{
    return ['title' => $post->post_title, 'excerpt' => $post->post_excerpt];
}
function mbb_document_tools_field_changes($post, $changes)
{
    $current = mbb_document_tools_fields($post);
    if (!is_array($changes) || !$changes || array_diff_key($changes, $current)) {
        return mbb_error('document_fields', mbb_t('The field has an invalid type.'), 422);
    }
    foreach ($changes as $key => $change) {
        if (
            !is_array($change) ||
            count($change) !== 2 ||
            !is_string($change['expectedSha256'] ?? null) ||
            !preg_match('/^[a-f0-9]{64}$/D', $change['expectedSha256']) ||
            !is_string($change['value'] ?? null)
        ) {
            return mbb_error('document_fields', mbb_t('The field has an invalid type.'), 422);
        }
        if (!hash_equals(hash('sha256', $current[$key]), $change['expectedSha256'])) {
            return mbb_error(
                'conflict',
                mbb_t('The article has newer changes. Reload and merge them.'),
            );
        }
        $value = $change['value'];
        if (
            strlen($value) > ($key === 'title' ? 1024 : 16384) ||
            str_contains($value, "\0") ||
            !mb_check_encoding($value, 'UTF-8')
        ) {
            return mbb_error('document_fields', mbb_t('The field has an invalid type.'), 422);
        }
        if ($key === 'title' && (trim($value) === '' || sanitize_text_field($value) !== $value)) {
            return mbb_error(
                'title',
                mbb_t(
                    'Enter a title without HTML, or explicitly select the header title proposal.',
                ),
                422,
            );
        }
        if ($key === 'excerpt' && wp_kses_post($value) !== $value) {
            return mbb_error('excerpt', mbb_t('The excerpt contains disallowed HTML.'), 422);
        }
    }
    return $changes;
}
function mbb_document_tools_input($request, bool $preview, bool $fields = false): array
{
    $body = $request->get_body();
    $limit = $preview ? (262144 + 8192 + ($fields ? 17408 : 0)) * 6 + 4096 : 4096;
    if (
        !$request->is_json_content_type() ||
        !is_string($body) ||
        strlen($body) > $limit ||
        !mb_check_encoding($body, 'UTF-8')
    ) {
        throw new InvalidArgumentException('document_request');
    }
    $object = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
    if (!($object instanceof stdClass)) {
        throw new InvalidArgumentException('document_request');
    }
    $data = get_object_vars($object);
    $keys = array_keys($data);
    $allowed = $preview ? ['post_id', 'expected', 'receipt', 'source'] : ['post_id', 'expected'];
    if ($preview && $fields) {
        $allowed[] = 'fieldChanges';
    }
    sort($keys);
    sort($allowed);
    if (
        $keys !== $allowed ||
        !is_int($data['post_id']) ||
        $data['post_id'] < 1 ||
        !is_string($data['expected']) ||
        !preg_match('/^[a-f0-9]{64}$/D', $data['expected']) ||
        ($preview &&
            (!is_string($data['receipt']) ||
                !is_string($data['source']) ||
                strlen($data['source']) > 262144 ||
                str_contains($data['source'], "\0")))
    ) {
        throw new InvalidArgumentException('document_request');
    }
    mbb_document_tools_unique_json_keys($body);
    if ($preview && $fields) {
        $data['fieldChanges'] = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['fieldChanges'];
    }
    return $data;
}
/** Linear duplicate-key check after JSON syntax/Unicode/depth validation by the caller. */
function mbb_document_tools_unique_json_keys(string $body): void
{
    $stack = [];
    $length = strlen($body);
    for ($i = 0; $i < $length; $i++) {
        $char = $body[$i];
        if ($char === '"') {
            $start = $i++;
            while ($i < $length && $body[$i] !== '"') {
                $i += $body[$i] === '\\' ? 2 : 1;
            }
            $top = count($stack) - 1;
            if ($top >= 0 && $stack[$top] !== null && $stack[$top]['key']) {
                $key = json_decode(
                    substr($body, $start, $i - $start + 1),
                    false,
                    2,
                    JSON_THROW_ON_ERROR,
                );
                if (isset($stack[$top]['seen'][$key])) {
                    throw new InvalidArgumentException('document_request');
                }
                $stack[$top]['seen'][$key] = true;
                $stack[$top]['key'] = false;
            }
        } elseif ($char === '{' || $char === '[') {
            $stack[] = $char === '{' ? ['key' => true, 'seen' => []] : null;
        } elseif ($char === '}' || $char === ']') {
            array_pop($stack);
        } elseif ($char === ',' && $stack && $stack[count($stack) - 1] !== null) {
            $stack[count($stack) - 1]['key'] = true;
        }
    }
}
function mbb_document_tools_apply_permission($r)
{
    $allowed = mbb_merge_permission($r);
    if ($allowed !== true) {
        return $allowed;
    }
    $id = (int) $r['post_id'];
    if (get_post_meta($id, '_mbb_source_managed', true) === 'file') {
        $read = mbb_source_read_target(get_post($id));
        $write = mbb_source_target(get_post($id));
        if (
            is_wp_error($read) ||
            is_wp_error($write) ||
            $read !== $write ||
            !is_writable(dirname($write))
        ) {
            return mbb_error(
                'source_forbidden',
                mbb_t('You do not have permission to write this article\'s source file.'),
                403,
            );
        }
    }
    return true;
}
function mbb_document_tools_request($r, bool $preview, bool $apply = false, bool $fields = false)
{
    try {
        $r = mbb_document_tools_input($r, $preview, $fields);
    } catch (Throwable) {
        return mbb_error(
            'document_request',
            mbb_t(
                'Document candidate requests require a closed JSON object with valid fields and no duplicate keys.',
            ),
            422,
        );
    }
    try {
        $id = $r['post_id'];
        if (!is_int($id) || $id < 1 || !is_string($r['expected'])) {
            mbb_document_tools_fail();
        }
        if ($apply && mbb_document_tools_apply_permission($r) !== true) {
            mbb_document_tools_fail();
        }
        $current = mbb_document_tools_current($id, $r['expected']);
        if (!$preview) {
            $capturedFields = $fields ? mbb_document_tools_fields(get_post($id)) : null;
            $final = mbb_document_tools_current($id, $r['expected']);
            if ($current['claims'] !== $final['claims']) {
                mbb_document_tools_fail();
            }
            $d = $current['snapshot']['document'];
            $result = [
                'source' => $d['source'],
                'serialized' => $d['serialized'],
                'documentId' => $d['documentId'],
                'identity' => $current['claims']['identity'],
                'sourceSha256' => $current['claims']['source'],
                'serializedSha256' => $current['claims']['serialized'],
                'receipt' => mbb_document_tools_receipt(
                    $current['claims'] +
                        ($fields ? ['fieldScope' => 1] : []) + ['expires' => time() + 900],
                ),
            ];
            if ($fields) {
                $result['fields'] = $capturedFields;
            }
        } else {
            $claims = mbb_document_tools_verify($r['receipt']);
            $baseline = $claims;
            unset($baseline['expires']);
            if ($fields && ($baseline['fieldScope'] ?? null) === 1) {
                unset($baseline['fieldScope']);
            } elseif ($fields) {
                mbb_document_tools_fail();
            }
            if (
                $baseline !== $current['claims'] ||
                !is_string($r['source']) ||
                strlen($r['source']) > 262144 ||
                !mb_check_encoding($r['source'], 'UTF-8') ||
                str_contains($r['source'], "\0")
            ) {
                mbb_document_tools_fail();
            }
            // A closed request: plugins cannot smuggle metadata/resource/restore authority.
            $request = new WP_REST_Request('POST', '/mbb/v1/preview');
            foreach (
                [
                    'post_id' => $id,
                    'expected' => $r['expected'],
                    'mode' => 'markdown',
                    'source' => $r['source'],
                ]
                as $key => $value
            ) {
                $request->set_param($key, $value);
            }
            if ($fields) {
                $request->set_param('document_field_changes', $r['fieldChanges']);
            }
            $result = mbb_preview($request);
            if (
                !is_wp_error($result) &&
                (strlen($result['document']['serialized']) > 262144 ||
                    mbb_references_projection($result['document']['serialized'])['identity'] !==
                        $baseline['identity'])
            ) {
                $result = mbb_error(
                    'document_identity',
                    mbb_t('Keep the current identity. Import a copy as a new draft instead.'),
                    422,
                );
            }
            $final = mbb_document_tools_current($id, $r['expected']);
            if ($apply && mbb_document_tools_apply_permission($r) !== true) {
                mbb_document_tools_fail();
            }
            if ($baseline !== $final['claims'] || $claims['expires'] <= time()) {
                mbb_document_tools_fail();
            }
            // Even a rejected candidate must not hide a concurrent authority/baseline change.
            if (is_wp_error($result)) {
                return $result;
            }
            // The receipt is deliberately never renewed by a preview.
        }
        $response = new WP_REST_Response($result);
        $response->header('Cache-Control', 'private, no-store');
        $response->header('Vary', 'Cookie');
        return $response;
    } catch (Throwable) {
        return mbb_error(
            'document_candidate',
            mbb_t(
                'The document candidate is unavailable or expired. Save current edits and reopen the tool.',
            ),
            409,
        );
    }
}
add_action('rest_api_init', static function () {
    foreach (
        ['capture', 'preview', 'apply', 'capture-fields', 'preview-fields', 'apply-fields']
        as $name
    ) {
        $fields = str_ends_with($name, '-fields');
        $preview = !str_starts_with($name, 'capture');
        $apply = str_starts_with($name, 'apply');
        register_rest_route('mbb/v1', '/document-tools/' . $name, [
            'methods' => 'POST',
            'permission_callback' => $apply
                ? 'mbb_document_tools_apply_permission'
                : 'mbb_merge_read_permission',
            'callback' => static fn($r) => mbb_document_tools_request(
                $r,
                $preview,
                $apply,
                $fields,
            ),
        ]);
    }
});

add_filter(
    'rest_post_dispatch',
    static function ($response, $server, $request) {
        if (str_starts_with($request->get_route(), '/mbb/v1/document-tools/')) {
            $response->header('Cache-Control', 'private, no-store');
            $response->header('Vary', 'Cookie');
        }
        return $response;
    },
    10,
    3,
);
