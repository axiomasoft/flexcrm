<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Storage;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tenant\Postgres\Exceptions\ArchiveUnverified;

/**
 * Validates and manages private off-node staging mounts and archive binaries.
 */
final readonly class ArchiveStagingMount
{
    /** @param array<string, mixed> $config */
    public function __construct(#[\SensitiveParameter] private array $config) {}

    public function resolveMount(): string
    {
        $path = $this->config['staging_mount'] ?? null;
        $mounts = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
        if (!is_string($path) || $path !== realpath($path) || !is_dir($path) || !is_writable($path) || $mounts === false) {
            throw new ArchiveUnverified('Archive staging requires a private network mount.');
        }
        $permissions = fileperms($path);
        if ($permissions === false || ($permissions & 0077) !== 0) {
            throw new ArchiveUnverified('Archive staging requires a private network mount.');
        }
        $type = null;
        foreach ($mounts as $mount) {
            [$location, $filesystem] = explode(' - ', $mount, 2);
            if (stripcslashes(explode(' ', $location)[4]) === $path) {
                $type = explode(' ', $filesystem)[0];
            }
        }
        if (!in_array($type, ['nfs', 'nfs4', 'cifs', 'ceph'], true)) {
            throw new ArchiveUnverified('Archive staging must be mounted off-node.');
        }

        return $path;
    }

    public function createWorkDirectory(string $exportId): string
    {
        $work = $this->resolveMount().'/'.$exportId.'-'.bin2hex(random_bytes(8));
        if (!mkdir($work, 0700)) {
            throw new ArchiveUnverified('Archive staging directory is unavailable.');
        }

        return $work;
    }

    public function remove(string $directory): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $removed = $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            if (!$removed) {
                throw new ArchiveUnverified('Could not clean up off-node archive staging.');
            }
        }
        if (!rmdir($directory)) {
            throw new ArchiveUnverified('Could not remove off-node archive staging directory.');
        }
    }

    public function executable(string $key): string
    {
        $path = $this->config[$key] ?? null;
        if (!is_string($path) || !str_starts_with($path, '/') || !is_file($path) || !is_executable($path)) {
            throw new RuntimeException('Archive executable is unavailable.');
        }

        return $path;
    }
}
