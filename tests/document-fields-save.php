<?php
// Execute only inside a disposable WP-CLI fixture with Main as the sole active plugin.
if (
    !defined('WP_CLI') ||
    !WP_CLI ||
    getenv('MARKBRIDGE_SINGLE_PLUGIN_QA') !== '1' ||
    wp_get_environment_type() !== 'local' ||
    wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1'
) {
    throw new RuntimeException('Expected the isolated Main fixture');
}
function field_check($condition, $label)
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}
function field_request($endpoint, $body, $status = 200)
{
    $request = new WP_REST_Request('POST', '/mbb/v1/' . $endpoint);
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(wp_json_encode($body));
    $response = rest_do_request($request);
    field_check(
        $response->get_status() === $status,
        $endpoint .
            ':' .
            $response->get_status() .
            ':' .
            ($response->get_data()['code'] ?? 'unknown'),
    );
    return $response->get_data();
}
$plugin = 'markbridge/markdown-block-bridge.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
field_check(get_option('active_plugins') === [$plugin], 'Main installed and active independently');
field_check(
    get_plugin_data(WP_PLUGIN_DIR . '/' . $plugin, false, false)['Version'] ===
        getenv('MARKBRIDGE_FIELD_VERSION'),
    'Installed version',
);
$created = field_request('save', [
    'post_id' => 0,
    'documentId' => 'FieldsAlone',
    'title' => '原题',
    'source' => "首段，原样。\n",
    'mode' => 'markdown',
    'post_status' => 'draft',
    'featured_media' => 0,
]);
$id = $created['post_id'];
$context = ['post_id' => $id, 'expected' => $created['expected']];
$legacy = field_request('document-tools/capture', $context);
field_check(!array_key_exists('fields', $legacy), 'Body-only capture');
$captured = field_request('document-tools/capture-fields', $context);
field_check($captured['fields'] === ['title' => '原题', 'excerpt' => ''], 'Raw field opening');
$patch = ['excerpt' => ['expectedSha256' => hash('sha256', ''), 'value' => '双端可读的摘要。']];
$draft = $context + [
    'receipt' => $captured['receipt'],
    'source' => $captured['source'],
    'fieldChanges' => $patch,
];
$beforeRevisions = array_keys(wp_get_post_revisions($id));
foreach (['preview-fields', 'apply-fields'] as $action) {
    $review = field_request('document-tools/' . $action, $draft);
    field_check($review['document_field_changes'] === $patch, 'Exact metadata candidate');
    field_check(
        get_post($id)->post_excerpt === '' &&
            array_keys(wp_get_post_revisions($id)) === $beforeRevisions,
        'No writes during preview and Apply',
    );
}
$save = $context + [
    'source' => $captured['source'],
    'mode' => 'markdown',
    'title' => '原题',
    'document_field_changes' => $patch,
];
field_request('preview', $save);
$saved = field_request('save', $save);
$post = get_post($id);
field_check(
    $saved['expected'] !== $created['expected'] &&
        $post->post_title === '原题' &&
        $post->post_excerpt === $patch['excerpt']['value'] &&
        mbb_document($post) === $created['document'],
    'Metadata-only save preserves pair',
);
$fresh = array_diff_key(wp_get_post_revisions($id), array_flip($beforeRevisions));
field_check(
    (bool) array_filter(
        $fresh,
        static fn($v) => $v->post_excerpt === $post->post_excerpt &&
            $v->post_content === $post->post_content &&
            $v->post_content_filtered === $post->post_content_filtered &&
            get_metadata('post', $v->ID, '_mbb_revision_pair', true),
    ),
    'Excerpt-only paired revision',
);
field_request('save', $save, 409);
field_check(
    mbb_token(get_post($id)) === $saved['expected'],
    'Stale update preserves committed state',
);
$c = ['post_id' => $id, 'expected' => $saved['expected']];
$legacy = field_request('document-tools/capture', $c);
$body = $legacy['source'] . "另加正文。\n";
field_request('document-tools/preview', $c + ['receipt' => $legacy['receipt'], 'source' => $body]);
field_request('save', $c + ['mode' => 'markdown', 'source' => $body]);
field_check(
    get_post($id)->post_content_filtered === $body &&
        get_post($id)->post_excerpt === $patch['excerpt']['value'],
    'Legacy body-only save preserves excerpt',
);
$before = mbb_document(get_post($id));
update_post_meta($id, '_llm_document_id', 'externally-owned-synthetic');
$inactive = field_request(
    'document-tools/capture-fields',
    ['post_id' => $id, 'expected' => mbb_token(get_post($id))],
    409,
);
field_check($inactive['code'] === 'export_inactive', 'Externally owned article cannot be captured');
field_request('save', array_replace($save, ['expected' => mbb_token(get_post($id))]), 403);
field_check(mbb_document(get_post($id)) === $before, 'External binding is not adopted');
wp_set_current_user(0);
field_request('document-tools/apply-fields', $draft, 403);
echo "Main-only field contract, normal save, byte-exact pair, excerpt revision, stale CAS and denial passed.\n";
