<?php
// Receipt scopes and per-field optimistic checks. The real save runs in the WordPress fixture.
require __DIR__ . '/document-candidates.php';
function sanitize_text_field($value)
{
    return trim(strip_tags($value));
}
function wp_kses_post($value)
{
    return strip_tags($value, '<em>');
}
$GLOBALS['snapshot']['source_managed'] = false;
$GLOBALS['allowed'] = $GLOBALS['writeAllowed'] = true;
$GLOBALS['applyRequest'] = false;
$old = dc_request($input, false);
dc_assert(!isset($old->data['fields']), 'body-only capture exposes no fields');
$GLOBALS['fieldRequest'] = true;
$capture = dc_request($input, false);
dc_assert($capture->data['fields'] === ['title' => '原题', 'excerpt' => ''], 'raw capture');
$change = ['title' => ['expectedSha256' => hash('sha256', '原题'), 'value' => '新题']];
$request = $input + [
    'source' => 'new',
    'receipt' => $old->data['receipt'],
    'fieldChanges' => $change,
];
dc_assert(dc_request($request, true) instanceof WP_Error, 'body receipt cannot authorize fields');
$request['receipt'] = $capture->data['receipt'];
dc_assert(dc_request($request, true) instanceof WP_REST_Response, 'field-aware preview');
$GLOBALS['fieldRequest'] = false;
dc_assert(dc_request($request, true) instanceof WP_Error, 'old route remains closed');
$post = get_post(1);
dc_assert(mbb_document_tools_field_changes($post, $change) === $change, 'title edit');
$clear = ['excerpt' => ['expectedSha256' => hash('sha256', ''), 'value' => '']];
dc_assert(mbb_document_tools_field_changes($post, $clear) === $clear, 'empty excerpt');
foreach (
    [
        ['cover' => $change['title']],
        ['title' => $change['title'] + ['extra' => true]],
        ['title' => ['expectedSha256' => str_repeat('0', 64), 'value' => '新题']],
        ['excerpt' => ['expectedSha256' => hash('sha256', ''), 'value' => str_repeat('x', 16385)]],
    ]
    as $invalid
) {
    dc_assert(
        mbb_document_tools_field_changes($post, $invalid) instanceof WP_Error,
        'reject invalid fields',
    );
}
echo "Document field scope and baseline model passed.\n";
