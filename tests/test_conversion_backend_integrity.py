"""Exercise the real public conversion and raw dispatch paths in a disposable copy."""

import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get("MARKBRIDGE_TEST_PHP", "php")

# get_bloginfo('version') is called once by each PHP runtime diagnostic.
# Count at that boundary and also change a covered file between conversions.
PROBE = r"""
function add_action(...$args) {}
function add_filter(...$args) {}
function get_option($name, $default = null) {
    if ($name === 'mbb_runtime_path' && !empty($GLOBALS['changed'])) return '/example-only';
    return $default;
}
function get_bloginfo($field) {
    if ($field !== 'version') throw new LogicException('unexpected field');
    ++$GLOBALS['checks'];
    if (!empty($GLOBALS['mutate'])) $GLOBALS['changed'] = true;
    return '7.1.4';
}
class WP_Error {
    public function __construct(public string $code, public string $message, public array $data) {}
}
function is_wp_error($value) { return $value instanceof WP_Error; }
define('ABSPATH', $argv[1].'/');
$GLOBALS['checks'] = 0;
require $argv[1].'/includes/runtime-settings.php';
require $argv[1].'/editor-bridge.php';
$input = ['mode'=>'markdown', 'source'=>"# Test\n\nA **sample**.\n", 'documentId'=>'sample'];
function measure($args, $raw = false) {
    $before = $GLOBALS['checks'];
    $d = $raw ? mbb_converter_dispatch($args) : mbb_convert($args);
    if (is_wp_error($d)) return [$GLOBALS['checks']-$before, $d->code, $d->data['status']];
    if ($raw) $d = $d['document'];
    return [$GLOBALS['checks']-$before, hash('sha256', $d['serialized'])];
}
$sample = $argv[1].'/includes/php-converter/composer.lock';
$original = file_get_contents($sample);
if (!is_string($original) || $original === '') throw new LogicException('fixture');
$rows = [];
$rows['document'] = measure($input);
$rows['raw'] = measure($input, true);
$lock = mbb_runtime_lock();
if (!$lock) throw new LogicException('test lock');
$rows['busy'] = measure($input);
flock($lock, LOCK_UN);
fclose($lock);
$mtime = filemtime($sample);
$corrupt = $original;
$corrupt[0] = $original[0] === 'x' ? 'y' : 'x';
file_put_contents($sample, $corrupt);
touch($sample, $mtime);
$rows['changed'] = measure($input);
$rows['rawChanged'] = measure($input, true);
unlink($sample);
$rows['missing'] = measure($input);
file_put_contents($sample.'.copy', $original);
if (!symlink($sample.'.copy', $sample)) throw new LogicException('test symlink');
$rows['symlink'] = measure($input);
unlink($sample);
rename($sample.'.copy', $sample);
$rows['repaired'] = measure($input);
$GLOBALS['mutate'] = true;
$rows['changedBackend'] = measure($input);
echo json_encode($rows, JSON_THROW_ON_ERROR);
"""


class ConversionIntegrityTest(unittest.TestCase):
    def test_one_check_per_conversion_and_no_stale_success(self):
        with tempfile.TemporaryDirectory() as scratch:
            plugin = Path(scratch) / "plugin"
            # Only PHP and conversion inputs are needed, no browser assets.
            shutil.copytree(
                ROOT / "plugin",
                plugin,
                ignore=shutil.ignore_patterns("*.js", "*.css", "*.woff*", "*.map", "*.svg"),
            )
            result = subprocess.run(
                [PHP, "-d", "sys_temp_dir=" + scratch, "-r", PROBE, str(plugin)],
                text=True,
                capture_output=True,
                check=True,
                timeout=60,
            )
            rows = json.loads(result.stdout)
        self.assertEqual(rows["document"][0], 1)
        self.assertEqual(len(rows["document"]), 2)
        self.assertEqual(rows["document"], rows["raw"])
        self.assertEqual(rows["repaired"], rows["document"])
        self.assertEqual(rows["busy"], [1, "busy", 409])
        for name in ("changed", "missing", "symlink"):
            self.assertEqual(rows[name], [1, "runtime_incompatible", 503])
        self.assertEqual(rows["rawChanged"], [1, "conversion_backend", 503])
        self.assertEqual(rows["changedBackend"], [1, "runtime_incompatible", 503])


if __name__ == "__main__":
    unittest.main()
