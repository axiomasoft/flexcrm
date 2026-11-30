<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Runtime\FileSecrets;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FileSecretsRotationTest extends TestCase
{
    public function testSymlinkSwapReloadsKeySnapshotWithOverlappingKids(): void
    {
        $root = sys_get_temp_dir().'/runtime-secrets-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root.'/before', 0700);
        mkdir($root.'/after', 0700);
        $old = str_repeat('a', SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $new = str_repeat('b', SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        try {
            file_put_contents($root.'/before/keys', json_encode([
                'active' => 'old', 'keys' => ['old' => base64_encode($old)],
            ], JSON_THROW_ON_ERROR));
            file_put_contents($root.'/after/keys', json_encode([
                'active' => 'new', 'keys' => ['old' => base64_encode($old), 'new' => base64_encode($new)],
            ], JSON_THROW_ON_ERROR));
            symlink($root.'/before', $root.'/mount');
            $secrets = new FileSecrets($root.'/mount');
            self::assertSame($old, $secrets->key('keys', 32, maximumBytes: 32)['key']);
            symlink($root.'/after', $root.'/next');
            rename($root.'/next', $root.'/mount');
            self::assertSame(['kid' => 'new', 'key' => $new], $secrets->key('keys', 32, maximumBytes: 32));
            self::assertSame($old, $secrets->key('keys', 32, 'old')['key']);

            file_put_contents($root.'/after/keys.tmp', json_encode([
                'active' => 'latest', 'keys' => ['latest' => base64_encode(str_repeat('c', 64))],
            ], JSON_THROW_ON_ERROR));
            rename($root.'/after/keys.tmp', $root.'/after/keys');
            self::assertSame('latest', $secrets->key('keys', 32, maximumBytes: 64)['kid']);

            unlink($root.'/mount');
            $this->expectException(RuntimeException::class);
            $secrets->read('keys');
        } finally {
            foreach ([$root.'/before/keys', $root.'/after/keys', $root.'/mount'] as $path) {
                if (file_exists($path) || is_link($path)) {
                    unlink($path);
                }
            }
            rmdir($root.'/before');
            rmdir($root.'/after');
            rmdir($root);
        }
    }

    public function testRejectsTraversalEmptyOversizedAndBadKeyLength(): void
    {
        $root = sys_get_temp_dir().'/runtime-secrets-err-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            $secrets = new FileSecrets($root);
            try {
                $secrets->read('../escape');
                self::fail('Path traversal must be rejected.');
            } catch (InvalidArgumentException) {
            }

            file_put_contents($root.'/empty', '');
            try {
                $secrets->read('empty');
                self::fail('Empty secret file must be rejected.');
            } catch (RuntimeException) {
            }

            file_put_contents($root.'/huge', str_repeat('x', 65537));
            try {
                $secrets->read('huge');
                self::fail('Oversized secret file must be rejected.');
            } catch (RuntimeException) {
            }

            file_put_contents($root.'/short', json_encode([
                'active' => 'k1', 'keys' => ['k1' => base64_encode('too-short')],
            ], JSON_THROW_ON_ERROR));
            $this->expectException(RuntimeException::class);
            $secrets->key('short', 32);
        } finally {
            foreach (glob($root.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
