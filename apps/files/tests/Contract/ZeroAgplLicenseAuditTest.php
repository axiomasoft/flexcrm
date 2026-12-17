<?php

declare(strict_types=1);

namespace FlexCrm\Tests\OfficeFiles\Contract;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ZeroAgplLicenseAuditTest extends TestCase
{
    private const ROOT = __DIR__.'/../../../..';

    private const BANNED = [
        'minio', 'garage', 'handsontable', 'hyperformula', 'exceljs', 'xlsx', 'mammoth',
        'gotenberg', 'weasyprint', 'dunglas/mercure', 'libclamav',
    ];

    public function testFilesComposerDependenciesExcludeBannedPackagesAndAgplLicenses(): void
    {
        $lock = self::read(self::ROOT.'/apps/files/composer.lock');
        self::assertNotEmpty($lock['packages']);
        foreach ([...$lock['packages'], ...$lock['packages-dev']] as $package) {
            self::assertAllowed($package['name']);
            foreach ($package['license'] ?? [] as $license) {
                self::assertDoesNotMatchRegularExpression('/\b(?:agpl|affero)\b/i', $license, $package['name']);
            }
        }
    }

    public function testDockerNpmLocksExcludeBannedPackagesAndAgplLicenses(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT.'/docker', FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($files as $file) {
            if (!$file->isFile()) {
                continue;
            }
            if ($file->getFilename() === 'package-lock.json') {
                $paths[] = $file->getPathname();

                continue;
            }
            if (str_ends_with($file->getFilename(), 'Dockerfile')) {
                // Sidecars copy the lock from an image build input outside docker/.
                preg_match_all('~^COPY +[^\r\n]*?([.a-zA-Z0-9_/-]+/package-lock\.json)(?= )~m',
                    file_get_contents($file->getPathname()), $matches);
                foreach ($matches[1] as $path) {
                    $paths[] = self::ROOT.'/'.$path;
                }
            }
        }

        self::assertNotEmpty($paths, 'The Files image builds must provide auditable npm lockfiles.');
        foreach (array_unique($paths) as $path) {
            self::assertFileExists($path, 'Fetch the pinned sidecar build inputs before the license audit.');
            $lock = self::read($path);
            self::assertNotEmpty($lock['packages'] ?? $lock['dependencies'] ?? [], $path);
            foreach ($lock['packages'] ?? [] as $packagePath => $data) {
                $segments = explode('node_modules/', $packagePath);
                self::assertAllowed($data['name'] ?? end($segments));
                if (isset($data['license'])) {
                    self::assertDoesNotMatchRegularExpression('/\b(?:agpl|affero)\b/i', $data['license'], $packagePath);
                }
                self::assertAllowedDependencies($data);
            }
            if (is_bool($lock['requires'] ?? null)) {
                // npm lockfile metadata at the root, unlike the dependency maps on packages.
                unset($lock['requires']);
            }
            self::assertAllowedDependencies($lock);
        }
    }

    private static function assertAllowedDependencies(array $manifest): void
    {
        foreach (['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies', 'requires'] as $map) {
            if (array_key_exists($map, $manifest)) {
                self::assertIsArray($manifest[$map], $map);
            }
            foreach ($manifest[$map] ?? [] as $name => $dependency) {
                self::assertAllowed($name);
                if (is_array($dependency)) {
                    self::assertAllowedDependencies($dependency);
                } elseif (is_string($dependency) && preg_match('~\Anpm:((?:@[^/]+/)?[^@]+)@~', $dependency, $match) === 1) {
                    self::assertAllowed($match[1]);
                }
            }
        }
    }

    private static function assertAllowed(string $name): void
    {
        $name = strtolower($name);
        self::assertNotContains($name, self::BANNED);
        self::assertDoesNotMatchRegularExpression('~\A(?:@tiptap-pro|@univerjs-pro|minio|garage)/~', $name);
        self::assertNotContains(basename($name), self::BANNED, $name);
    }

    private static function read(string $path): array
    {
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
