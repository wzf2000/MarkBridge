<?php
/** Request-cache regression with explicit fake conversion/WordPress authority; no database. */
function register_activation_hook(...$args) {}
function add_action(...$args) {}
function add_filter(...$args) {}
function get_current_user_id()
{
    return 0;
}
function clean_post_cache($id) {}
function wp_cache_delete(...$args) {}
function get_post($id)
{
    return clone $GLOBALS['posts'][$id];
}
function get_current_blog_id()
{
    return $GLOBALS['blog'];
}
function mbb_managed($id)
{
    return true;
}
function post_password_required($post)
{
    return $GLOBALS['protected'];
}
function current_user_can(...$args)
{
    return $GLOBALS['allowed'];
}
function mbb_id($id)
{
    return $GLOBALS['docId'] . $id;
}
function mbb_block_adapter_digest()
{
    return $GLOBALS['adapter'];
}
function mbb_converter_backend()
{
    return $GLOBALS['backend'];
}
function mbb_runtime_configuration()
{
    return ['path' => $GLOBALS['runtime']];
}
function mbb_t($text)
{
    return $text;
}
function mbb_token($post)
{
    return $post->post_title . ':' . $post->post_author;
}
function parse_blocks($serialized)
{
    return json_decode($serialized, true);
}
function is_wp_error($value)
{
    return $value instanceof RuntimeException;
}
function mbb_convert($input)
{
    $GLOBALS['conversions']++;
    if ($GLOBALS['onConvert']) {
        $GLOBALS['onConvert']();
    }
    return $GLOBALS['fail']
        ? new RuntimeException('conversion failed')
        : ['source' => $input['source'], 'serialized' => $input['serialized']];
}
require dirname(__DIR__) . '/plugin/references.php';
function cache_assert($condition, $label)
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}
function cache_reset()
{
    $GLOBALS['mbb_reference_pairs'] = [];
    $GLOBALS['mbb_reference_pair_checks'] = [];
    $GLOBALS['conversions'] = 0;
}
function cache_unavailable($callback, $label)
{
    try {
        $callback();
    } catch (MBB_Reference_Failure) {
        return;
    }
    throw new RuntimeException($label);
}
foreach (
    [
        'blog' => 1,
        'protected' => false,
        'allowed' => false,
        'docId' => 'Doc',
        'adapter' => 'a',
        'backend' => 'node',
        'runtime' => 'runtime-a',
        'conversions' => 0,
        'fail' => false,
        'onConvert' => null,
    ]
    as $name => $value
) {
    $GLOBALS[$name] = $value;
}
for ($id = 1; $id <= 65; $id++) {
    $GLOBALS['posts'][$id] = (object) [
        'ID' => $id,
        'post_type' => 'post',
        'post_status' => 'publish',
        'post_title' => 'Article',
        'post_author' => 1,
        'post_content' => '[]',
        'post_content_filtered' => str_repeat('body', 16384),
    ];
}
// The supported relation-map maximum is 64 nodes; knowledge maps use at most 32.
foreach ([32, 64] as $size) {
    cache_reset();
    for ($pass = 0; $pass < 2; $pass++) {
        for ($id = 1; $id <= $size; $id++) {
            $s = mbb_references_snapshot($id, false, false);
            cache_assert(!isset($s['document']), 'light snapshots omit full documents');
        }
    }
    cache_assert($GLOBALS['conversions'] === $size, 'one paired restore per unchanged document');
    cache_assert(!$GLOBALS['mbb_reference_pairs'], 'light reads retain no full documents');
    cache_assert(count($GLOBALS['mbb_reference_pair_checks']) === $size, 'success count bounded');
    foreach ($GLOBALS['mbb_reference_pair_checks'] as $key => $value) {
        cache_assert(
            strlen($key) === 64 && $value === true,
            'cache contains only fixed digests and success',
        );
    }
}
mbb_references_snapshot(65, false, false);
cache_assert(count($GLOBALS['mbb_reference_pair_checks']) === 64, '65th success evicts one');
cache_assert(!isset($GLOBALS['mbb_reference_pair_checks'][1]), 'no post objects retained');
$before = $GLOBALS['conversions'];
mbb_references_snapshot(1, false, false);
cache_assert($GLOBALS['conversions'] === $before + 1, 'oldest success is evicted');
// A light validation cannot stand in for a caller that needs the complete document.
cache_reset();
mbb_references_snapshot(1, false, false);
$s = mbb_references_snapshot(1);
cache_assert(
    $GLOBALS['conversions'] === 2 &&
        $s['document']['source'] === $GLOBALS['posts'][1]->post_content_filtered,
    'full callers still get full documents',
);
cache_reset();
for ($id = 1; $id <= 32; $id++) {
    mbb_references_snapshot($id);
}
mbb_references_snapshot(1);
mbb_references_snapshot(32);
cache_assert(
    $GLOBALS['conversions'] === 32 && count($GLOBALS['mbb_reference_pairs']) === 32,
    'full cache hit at capacity never clears cache',
);
mbb_references_snapshot(33);
cache_assert(count($GLOBALS['mbb_reference_pairs']) === 32, 'full cache remains bounded');
// Every current conversion identity component invalidates a previous success.
cache_reset();
mbb_references_snapshot(1, false, false);
foreach (
    [
        'blog' => 2,
        'docId' => 'Changed',
        'adapter' => 'b',
        'backend' => 'php',
        'runtime' => 'runtime-b',
    ]
    as $field => $value
) {
    $before = $GLOBALS['conversions'];
    $GLOBALS[$field] = $value;
    mbb_references_snapshot(1, false, false);
    cache_assert($GLOBALS['conversions'] === $before + 1, $field . ' is read afresh');
}
$before = $GLOBALS['conversions'];
$GLOBALS['posts'][1]->post_content_filtered .= 'changed';
mbb_references_snapshot(1, false, false);
$GLOBALS['posts'][1]->post_content = ' []';
mbb_references_snapshot(1, false, false);
cache_assert($GLOBALS['conversions'] === $before + 2, 'both pair inputs invalidate success');
$GLOBALS['posts'][1]->post_title = 'Updated';
$GLOBALS['posts'][1]->post_author = 2;
$s = mbb_references_snapshot(1, false, false);
cache_assert(
    $s['post']->post_title === 'Updated' &&
        $s['post']->post_author === 2 &&
        $s['expected'] === 'Updated:2',
    'fresh title author and token returned',
);
$GLOBALS['protected'] = true;
cache_unavailable(
    fn() => mbb_references_snapshot(1, false, false),
    'protected changes must be checked on hits',
);
$GLOBALS['protected'] = false;
cache_unavailable(
    fn() => mbb_references_snapshot(1, true, false),
    'edit permission must be checked on hits',
);
$GLOBALS['posts'][1]->post_status = 'trash';
cache_unavailable(
    fn() => mbb_references_snapshot(1, false, false),
    'withdrawal must be checked on hits',
);
$GLOBALS['posts'][1]->post_status = 'publish';
// Failure is never cached. Final rechecks still run after a successful conversion.
cache_reset();
$GLOBALS['fail'] = true;
for ($i = 0; $i < 2; $i++) {
    cache_unavailable(fn() => mbb_references_snapshot(1, false, false), 'failed conversion denied');
}
cache_assert(
    $GLOBALS['conversions'] === 2 && !$GLOBALS['mbb_reference_pair_checks'],
    'failed conversions retried',
);
$GLOBALS['fail'] = false;
$GLOBALS['onConvert'] = function () {
    $GLOBALS['posts'][1]->post_status = 'trash';
};
cache_unavailable(
    fn() => mbb_references_snapshot(1, false, false),
    'post-conversion permission recheck',
);
$GLOBALS['onConvert'] = null;
$GLOBALS['posts'][1]->post_status = 'publish';
cache_reset();
mbb_references_snapshot(1, false, false);
cache_assert($GLOBALS['conversions'] === 1, 'fresh request has no persisted success');
echo "Reference request cache: 32/64-node passes, full results, bounds, identity, permissions and failures passed.\n";
