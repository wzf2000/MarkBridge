<?php
// Exercise the bounded bootstrap read and byte digests, including an error after a partial read.
require_once dirname(__DIR__) . '/plugin/component-resources.php';

final class MbbComponentBrokenTestStream
{
    public mixed $context;
    public static int $closed = 0;
    private bool $sent = false;

    public function stream_open($path, $mode, $options, &$resolved): bool
    {
        return true;
    }
    public function stream_read($count): string|false
    {
        if ($this->sent) {
            return false;
        }
        $this->sent = true;
        return 'partial';
    }
    public function stream_eof(): bool
    {
        return false;
    }
    public function stream_close(): void
    {
        ++self::$closed;
    }
}

(static function () {
    $check = static function ($ok, $label) {
        if (!$ok) {
            throw new RuntimeException($label);
        }
    };
    $file = tempnam(sys_get_temp_dir(), 'mbb-digest-');
    try {
        foreach ([0, 4095, 4096, 65536, 524288] as $length) {
            $bytes = substr(str_repeat("\0\xff\x80\n", intdiv($length + 3, 4)), 0, $length);
            file_put_contents($file, $bytes);
            $digest = hash('sha256', $bytes);
            $check(mbb_component_resource_sha256($bytes) === $digest, 'Binary SHA-256 changed');
            $check(mbb_component_bootstrap_sha256($file, $length) === $digest, 'Exact size failed');
        }
        $limit = strlen($bytes);
        file_put_contents($file, 'x', FILE_APPEND);
        $check(mbb_component_bootstrap_sha256($file, $limit) === '', 'Read past bootstrap limit');
        file_put_contents($file, 'short');
        $check(
            mbb_component_bootstrap_sha256($file, $limit) === hash('sha256', 'short'),
            'Hash did not reread a changed file',
        );
    } finally {
        unlink($file);
    }
    $check(@mbb_component_bootstrap_sha256($file, 4096) === false, 'Missing file accepted');
    stream_wrapper_register('mbbtestbroken', MbbComponentBrokenTestStream::class);
    try {
        $check(
            mbb_component_bootstrap_sha256('mbbtestbroken://asset', 4096) === false,
            'Partial read error accepted',
        );
        $check(MbbComponentBrokenTestStream::$closed === 1, 'Failed stream remained open');
    } finally {
        stream_wrapper_unregister('mbbtestbroken');
    }
})();
