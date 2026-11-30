#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Hardened storage volume initializer (S10 / ADR-008).
 *
 * Runs with --network=none and zero secrets against a named volume mounted with
 * volume.nocopy=true, synchronizing concurrent containers via #[\NoDiscard] flock().
 */

final class StorageInitializer
{
    private const array SUBDIRECTORIES = [
        'app',
        'app/private',
        'framework',
        'framework/cache',
        'framework/cache/data',
        'framework/sessions',
        'framework/views',
        'internal_files',
        'logs',
        'runtime-progress',
    ];

    public static function run(array $argv): int
    {
        $root = getenv('FLEXCRM_STORAGE_ROOT');
        $root = is_string($root) && $root !== '' ? $root : '/var/lib/flexcrm/storage';
        $checkOnly = false;

        foreach (array_slice($argv, 1) as $arg) {
            if (str_starts_with($arg, '--root=')) {
                $root = substr($arg, strlen('--root='));
            } elseif ($arg === '--check') {
                $checkOnly = true;
            } elseif ($arg === '--help' || $arg === '-h') {
                fwrite(STDOUT, "Usage: init-storage.php [--root=PATH] [--check]\n");
                return 0;
            } else {
                fwrite(STDERR, "Unknown argument: {$arg}\n");
                return 2;
            }
        }

        $root = rtrim($root, '/');
        if ($root === '' || str_contains($root, "\0")) {
            fwrite(STDERR, "Invalid storage root path.\n");
            return 1;
        }

        if (!is_dir($root) && !mkdir($root, 0770, true) && !is_dir($root)) {
            fwrite(STDERR, "Failed to create storage root: {$root}\n");
            return 1;
        }

        $lockPath = $root . '/.init.lock';
        $handle = @fopen($lockPath, 'c+b');
        if ($handle === false) {
            fwrite(STDERR, "Failed to open lock file: {$lockPath}\n");
            return 1;
        }

        try {
            if (!self::acquireLock($handle)) {
                fwrite(STDERR, "Failed to acquire flock on {$lockPath}\n");
                return 1;
            }

            if ($checkOnly) {
                $marker = $root . '/.initialized';
                if (!is_file($marker)) {
                    fwrite(STDERR, "Storage root is not initialized: {$root}\n");
                    return 1;
                }
                foreach (self::SUBDIRECTORIES as $sub) {
                    $dir = $root . '/' . $sub;
                    if (!is_dir($dir) || !is_writable($dir)) {
                        fwrite(STDERR, "Missing or unwritable storage directory: {$dir}\n");
                        return 1;
                    }
                }
                fwrite(STDOUT, "Storage root verified: {$root}\n");
                return 0;
            }

            foreach (self::SUBDIRECTORIES as $sub) {
                $dir = $root . '/' . $sub;
                if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
                    fwrite(STDERR, "Failed to create storage subdirectory: {$dir}\n");
                    return 1;
                }
            }

            $markerTmp = $root . '/.initialized.tmp.' . getmypid();
            $payload = json_encode([
                'schema_version' => 1,
                'initialized_at' => gmdate('c'),
                'pid' => getmypid(),
            ], JSON_THROW_ON_ERROR) . "\n";

            $written = file_put_contents($markerTmp, $payload);
            if ($written !== strlen($payload)) {
                @unlink($markerTmp);
                fwrite(STDERR, "Failed to write initialization marker.\n");
                return 1;
            }
            if (!rename($markerTmp, $root . '/.initialized')) {
                @unlink($markerTmp);
                fwrite(STDERR, "Failed to commit initialization marker.\n");
                return 1;
            }

            fwrite(STDOUT, "Storage root initialized: {$root}\n");
            return 0;
        } finally {
            $unlocked = flock($handle, LOCK_UN);
            $closed = fclose($handle);
            if (!$unlocked || !$closed) {
                fwrite(STDERR, "Warning: failed to cleanly release storage lock.\n");
            }
        }
    }

    #[\NoDiscard('Lock acquisition return value must be checked.')]
    private static function acquireLock(mixed $handle): bool
    {
        return flock($handle, LOCK_EX);
    }
}

exit(StorageInitializer::run($argv));
