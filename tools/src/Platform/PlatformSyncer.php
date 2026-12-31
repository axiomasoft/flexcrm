<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Platform;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

/**
 * Fail-closed verifier and atomic synchronizer for signed Composer `type: "artifact"`
 * FlexCMS `platform-dist` bundles.
 */
final class PlatformSyncer
{
    /**
     * @return array{
     *     ok: bool,
     *     source_dir: string,
     *     profile: string,
     *     key_id: string,
     *     dist_version: string,
     *     source_commit: string,
     *     package_count: int,
     *     checked_vendors: int,
     *     bridged_vendors: list<string>
     * }
     */
    public static function verifyBundle(
        string $sourceDir,
        string $lockPath,
        string $trustPath,
        string $privatePackagesPath,
        string $profile,
        ?DateTimeImmutable $now = null,
        bool $subsetDistOnly = false,
    ): array {
        $dir = rtrim($sourceDir, '/');
        $effectiveNow = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));

        if (!in_array($profile, ['prod', 'pipeline', 'dev'], true)) {
            throw new RuntimeException("Unsupported trust profile '{$profile}' (expected prod, pipeline, or dev).");
        }
        if ($dir === '' || is_link($dir) || !is_dir($dir)) {
            throw new RuntimeException("platform-dist directory missing or symlinked: {$dir}");
        }

        foreach (['manifest.json', 'manifest.json.sig', 'packages.json', 'packages.json.sig'] as $required) {
            $path = $dir . '/' . $required;
            PlatformDistCrypto::assertNoSymlinkPath($path, $dir, $required);
            if (!is_file($path)) {
                throw new RuntimeException("Missing required file in platform-dist: {$required}");
            }
        }
        $distSubdir = $dir . '/dist';
        PlatformDistCrypto::assertNoSymlinkPath($distSubdir, $dir, 'dist/');
        if (!is_dir($distSubdir)) {
            throw new RuntimeException('Missing dist/ directory in platform-dist.');
        }

        $keyring = PlatformDistCrypto::loadKeyring($trustPath);
        $lock = self::readJsonObject($lockPath, 'platform-lock.json');
        $privatePackages = self::readJsonObject($privatePackagesPath, 'private-packages.json');

        $lockMeta = self::validateLock($lock);

        $manifestBytes = self::readFileBytes($dir . '/manifest.json');
        $manifestSig = self::decodeJsonObject(self::readFileBytes($dir . '/manifest.json.sig'), 'manifest.json.sig');
        $packagesBytes = self::readFileBytes($dir . '/packages.json');
        $packagesSig = self::decodeJsonObject(self::readFileBytes($dir . '/packages.json.sig'), 'packages.json.sig');

        $manifestKeyId = PlatformDistCrypto::verifyJsonSignature('manifest.json', $manifestBytes, $manifestSig, $keyring, $profile, $effectiveNow);
        $packagesKeyId = PlatformDistCrypto::verifyJsonSignature('packages.json', $packagesBytes, $packagesSig, $keyring, $profile, $effectiveNow);

        if ($manifestKeyId !== $packagesKeyId) {
            throw new RuntimeException("Signature key_id mismatch between manifest.json ({$manifestKeyId}) and packages.json ({$packagesKeyId}).");
        }
        if ($manifestKeyId !== $lockMeta['sig_key_id']) {
            throw new RuntimeException(
                "Signature key_id '{$manifestKeyId}' does not match platform-lock.json sig_key_id '{$lockMeta['sig_key_id']}'.",
            );
        }

        $actualManifestSha = hash('sha256', $manifestBytes);
        if (!hash_equals($lockMeta['manifest_sha256'], $actualManifestSha)) {
            throw new RuntimeException(
                "manifest.json SHA-256 mismatch: lock={$lockMeta['manifest_sha256']}, actual={$actualManifestSha}.",
            );
        }

        $manifest = self::decodeJsonObject($manifestBytes, 'manifest.json');
        if (($manifest['format'] ?? null) !== PlatformDistCrypto::MANIFEST_FORMAT) {
            throw new RuntimeException('Unsupported platform-dist manifest format.');
        }
        if (($manifest['local_channel'] ?? null) !== 'artifact') {
            throw new RuntimeException('platform-dist local_channel must be "artifact".');
        }
        if (($manifest['canonicalization'] ?? null) !== PlatformDistCrypto::CANONICALIZATION) {
            throw new RuntimeException('platform-dist canonicalization must be "rfc8785-jcs".');
        }
        if (($manifest['signature_domain_prefix'] ?? null) !== PlatformDistCrypto::SIGNATURE_DOMAIN_PREFIX_DISPLAY) {
            throw new RuntimeException('platform-dist signature_domain_prefix mismatch.');
        }

        $distVersion = self::requireString($manifest['dist_version'] ?? null, 'manifest.dist_version');
        if ($distVersion !== $lockMeta['version']) {
            throw new RuntimeException("dist_version mismatch: lock={$lockMeta['version']}, manifest={$distVersion}.");
        }

        $sourceCommit = self::requireString($manifest['source_commit'] ?? null, 'manifest.source_commit');
        if (!hash_equals($lockMeta['source_commit'], $sourceCommit)) {
            throw new RuntimeException("source_commit mismatch: lock={$lockMeta['source_commit']}, manifest={$sourceCommit}.");
        }

        $excluded = $manifest['excluded_vendors'] ?? null;
        if (!is_array($excluded) || !in_array('commerz', $excluded, true)) {
            throw new RuntimeException('platform-dist manifest.json must explicitly exclude "commerz".');
        }

        $pjMeta = $manifest['packages_json'] ?? null;
        if (!is_array($pjMeta)) {
            throw new RuntimeException('manifest.json is missing packages_json metadata.');
        }
        $actualPjSha = hash('sha256', $packagesBytes);
        $actualPjJcs = PlatformDistCrypto::jcsSha256($packagesBytes);
        if (!hash_equals(self::requireString($pjMeta['sha256'] ?? null, 'manifest.packages_json.sha256'), $actualPjSha)) {
            throw new RuntimeException('manifest.json packages_json.sha256 does not match packages.json.');
        }
        if (!hash_equals(self::requireString($pjMeta['jcs_sha256'] ?? null, 'manifest.packages_json.jcs_sha256'), $actualPjJcs)) {
            throw new RuntimeException('manifest.json packages_json.jcs_sha256 does not match packages.json.');
        }

        $parity = VendorParityVerifier::verify($lock, $privatePackages, $manifest);

        $manifestPackages = $manifest['packages'] ?? null;
        if (!is_array($manifestPackages) || $manifestPackages === []) {
            throw new RuntimeException('manifest.json contains no packages.');
        }
        $packagesDoc = self::decodeJsonObject($packagesBytes, 'packages.json');
        $pubHubPackages = $packagesDoc['packages'] ?? null;
        if (!is_array($pubHubPackages)) {
            throw new RuntimeException('packages.json must contain a "packages" object.');
        }

        foreach ($lockMeta['packages'] as $lockedPkg) {
            if (!isset($manifestPackages[$lockedPkg]) || !is_array($manifestPackages[$lockedPkg])) {
                throw new RuntimeException("Locked package '{$lockedPkg}' is missing from platform-dist manifest.json.");
            }
        }

        if (!$subsetDistOnly && count($pubHubPackages) !== count($manifestPackages)) {
            throw new RuntimeException('packages.json package count does not match manifest.json.');
        }

        /** @var array<string, true> $expectedFiles */
        $expectedFiles = [];
        $targets = $subsetDistOnly ? $lockMeta['packages'] : array_map('strval', array_keys($manifestPackages));
        foreach ($targets as $pkgName) {
            $meta = $manifestPackages[$pkgName] ?? null;
            if (!is_array($meta)) {
                throw new RuntimeException("Invalid package entry in manifest.json for '{$pkgName}'.");
            }
            $relFile = self::requireString($meta['file'] ?? null, "packages[{$pkgName}].file");
            PlatformDistCrypto::assertSafeRelativePath($relFile, "packages[{$pkgName}].file");
            if (!str_starts_with($relFile, 'dist/')) {
                throw new RuntimeException("Archive path must start with 'dist/' for '{$pkgName}': '{$relFile}'.");
            }
            $baseName = substr($relFile, strlen('dist/'));
            if ($baseName === '' || str_contains($baseName, '/') || !str_ends_with($baseName, '.zip')) {
                throw new RuntimeException("Invalid archive filename for '{$pkgName}': '{$relFile}'.");
            }
            if (isset($expectedFiles[$baseName])) {
                throw new RuntimeException("Duplicate archive file referenced in manifest.json: '{$baseName}'.");
            }
            $expectedFiles[$baseName] = true;

            $zipPath = $distSubdir . '/' . $baseName;
            PlatformDistCrypto::assertNoSymlinkPath($zipPath, $distSubdir, $relFile);
            if (!is_file($zipPath)) {
                throw new RuntimeException("Missing archive file: {$relFile}");
            }

            $bytes = self::readFileBytes($zipPath);
            $expectedBytes = $meta['bytes'] ?? null;
            if (!is_int($expectedBytes) || strlen($bytes) !== $expectedBytes) {
                throw new RuntimeException("Byte size mismatch for archive '{$relFile}'.");
            }
            $expectedSha256 = self::requireString($meta['sha256'] ?? null, "packages[{$pkgName}].sha256");
            if (!hash_equals($expectedSha256, hash('sha256', $bytes))) {
                throw new RuntimeException("SHA-256 mismatch for archive '{$relFile}'.");
            }
            $expectedSha1 = self::requireString($meta['sha1'] ?? null, "packages[{$pkgName}].sha1");
            if (!hash_equals($expectedSha1, hash('sha1', $bytes))) {
                throw new RuntimeException("SHA-1 mismatch for archive '{$relFile}'.");
            }

            $version = self::requireString($meta['version'] ?? null, "packages[{$pkgName}].version");
            self::verifyZipArchive($zipPath, $pkgName, $version);

            $pjVersions = $pubHubPackages[$pkgName] ?? null;
            if (!is_array($pjVersions) || !is_array($pjVersions[$version] ?? null)) {
                throw new RuntimeException("Package '{$pkgName}:{$version}' missing from packages.json.");
            }
            $pjEntry = $pjVersions[$version];
            $distMeta = $pjEntry['dist'] ?? null;
            if (!is_array($distMeta)) {
                throw new RuntimeException("packages.json missing dist metadata for '{$pkgName}:{$version}'.");
            }
            $distUrl = self::requireString($distMeta['url'] ?? null, "packages.json[{$pkgName}][{$version}].dist.url");
            if (!str_starts_with($distUrl, 'https://')) {
                throw new RuntimeException("PubHub dist.url must use https:// for '{$pkgName}' (got '{$distUrl}').");
            }
            if (array_key_exists('repositories', $pjEntry)) {
                throw new RuntimeException("packages.json entry for '{$pkgName}' must not contain 'repositories'.");
            }
            if (!hash_equals($expectedSha1, self::requireString($distMeta['shasum'] ?? null, "packages.json[{$pkgName}][{$version}].dist.shasum"))) {
                throw new RuntimeException("packages.json shasum mismatch for '{$pkgName}'.");
            }
        }

        // Reject symlinks, subdirectories, and unmanifested/stale files inside dist/.
        $it = new FilesystemIterator($distSubdir, FilesystemIterator::SKIP_DOTS);
        foreach ($it as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }
            $name = $entry->getFilename();
            if ($entry->isLink() || !$entry->isFile()) {
                throw new RuntimeException("Unexpected non-file entry in dist/: {$name}");
            }
            if (!isset($expectedFiles[$name])) {
                throw new RuntimeException("Unmanifested or stale file found in dist/: {$name}");
            }
        }

        return [
            'ok' => true,
            'source_dir' => $dir,
            'profile' => $profile,
            'key_id' => $manifestKeyId,
            'dist_version' => $distVersion,
            'source_commit' => $sourceCommit,
            'package_count' => count($targets),
            'checked_vendors' => $parity['checked_vendors'],
            'bridged_vendors' => $parity['bridged_vendors'],
        ];
    }

    /**
     * @return array{
     *     ok: bool,
     *     source_dir: string,
     *     dest_dir: string,
     *     profile: string,
     *     key_id: string,
     *     dist_version: string,
     *     source_commit: string,
     *     package_count: int,
     *     checked_vendors: int,
     *     bridged_vendors: list<string>
     * }
     */
    public static function sync(
        string $sourceDir,
        string $repoRoot,
        string $lockPath,
        string $trustPath,
        string $privatePackagesPath,
        string $profile,
        ?string $destOverride = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $verified = self::verifyBundle($sourceDir, $lockPath, $trustPath, $privatePackagesPath, $profile, $now, false);

        $lock = self::readJsonObject($lockPath, 'platform-lock.json');
        $lockMeta = self::validateLock($lock);
        $destRel = $destOverride ?? $lockMeta['dest'];
        $destDir = self::resolveSafeDestDir($repoRoot, $destRel);
        $platformRoot = dirname($destDir);
        if (!is_dir($platformRoot) && !mkdir($platformRoot, 0755, true) && !is_dir($platformRoot)) {
            throw new RuntimeException("Unable to create platform root directory: {$platformRoot}");
        }
        PlatformDistCrypto::assertNoSymlinkPath($platformRoot, $repoRoot, 'platform destination root');
        PlatformDistCrypto::assertNoSymlinkPath($destDir, $repoRoot, 'platform dist directory');

        $src = rtrim($sourceDir, '/');
        $manifestBytes = self::readFileBytes($src . '/manifest.json');
        $manifest = self::decodeJsonObject($manifestBytes, 'manifest.json');
        $manifestPackages = $manifest['packages'] ?? [];
        if (!is_array($manifestPackages)) {
            throw new RuntimeException('manifest.json packages must be an object.');
        }

        $stagingDir = $platformRoot . '/.dist.staging-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($stagingDir, 0755, true) && !is_dir($stagingDir)) {
            throw new RuntimeException("Failed to create staging directory: {$stagingDir}");
        }

        try {
            foreach ($lockMeta['packages'] as $pkgName) {
                $meta = $manifestPackages[$pkgName] ?? null;
                if (!is_array($meta)) {
                    throw new RuntimeException("Locked package '{$pkgName}' missing from manifest.json.");
                }
                $relFile = self::requireString($meta['file'] ?? null, "packages[{$pkgName}].file");
                $baseName = substr($relFile, strlen('dist/'));
                $srcZip = $src . '/dist/' . $baseName;
                $dstZip = $stagingDir . '/' . $baseName;
                $bytes = self::readFileBytes($srcZip);
                $expectedSha256 = self::requireString($meta['sha256'] ?? null, "packages[{$pkgName}].sha256");
                if (!hash_equals($expectedSha256, hash('sha256', $bytes))) {
                    throw new RuntimeException("Source archive changed during sync: {$relFile}");
                }
                if (file_put_contents($dstZip, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException("Failed writing staged archive: {$dstZip}");
                }
                chmod($dstZip, 0644);
            }

            PlatformDistCrypto::atomicReplaceDir($stagingDir, $destDir);
        } catch (\Throwable $e) {
            PlatformDistCrypto::removeDir($stagingDir);
            throw $e;
        }

        foreach (['manifest.json', 'manifest.json.sig', 'packages.json', 'packages.json.sig'] as $metaFile) {
            PlatformDistCrypto::atomicWriteFile($platformRoot . '/' . $metaFile, self::readFileBytes($src . '/' . $metaFile));
        }

        $materialized = self::verifyBundle($platformRoot, $lockPath, $trustPath, $privatePackagesPath, $profile, $now, true);

        return [
            'ok' => true,
            'source_dir' => $verified['source_dir'],
            'dest_dir' => $destDir,
            'profile' => $materialized['profile'],
            'key_id' => $materialized['key_id'],
            'dist_version' => $materialized['dist_version'],
            'source_commit' => $materialized['source_commit'],
            'package_count' => $materialized['package_count'],
            'checked_vendors' => $materialized['checked_vendors'],
            'bridged_vendors' => $materialized['bridged_vendors'],
        ];
    }

    /**
     * @return array{
     *     ok: bool,
     *     source_dir: string,
     *     profile: string,
     *     key_id: string,
     *     dist_version: string,
     *     source_commit: string,
     *     package_count: int,
     *     checked_vendors: int,
     *     bridged_vendors: list<string>
     * }
     */
    public static function verifyMaterialized(
        string $repoRoot,
        string $lockPath,
        string $trustPath,
        string $privatePackagesPath,
        string $profile,
        ?string $destOverride = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $lock = self::readJsonObject($lockPath, 'platform-lock.json');
        $lockMeta = self::validateLock($lock);
        $destRel = $destOverride ?? $lockMeta['dest'];
        $destDir = self::resolveSafeDestDir($repoRoot, $destRel);
        $platformRoot = dirname($destDir);
        PlatformDistCrypto::assertNoSymlinkPath($platformRoot, $repoRoot, 'platform materialized root');

        return self::verifyBundle($platformRoot, $lockPath, $trustPath, $privatePackagesPath, $profile, $now, true);
    }

    public static function resolveSafeDestDir(string $repoRoot, string $destRel): string
    {
        PlatformDistCrypto::assertSafeRelativePath($destRel, 'platform-lock.dest');
        $realRoot = realpath($repoRoot);
        if ($realRoot === false) {
            throw new RuntimeException("Cannot resolve repo root: {$repoRoot}");
        }
        $normalized = trim(str_replace('\\', '/', $destRel), '/');
        if ($normalized === '' || !str_contains($normalized, '/')) {
            throw new RuntimeException("platform-lock.dest must include a parent directory (e.g. .private-platform/flexcms/dist), got '{$destRel}'.");
        }
        $destDir = $realRoot . '/' . $normalized;
        PlatformDistCrypto::assertNoSymlinkPath($destDir, $realRoot, 'platform-lock.dest');

        return $destDir;
    }

    /**
     * @param array<string, mixed> $lock
     * @return array{
     *     version: string,
     *     source_commit: string,
     *     manifest_sha256: string,
     *     sig_key_id: string,
     *     dest: string,
     *     packages: list<string>
     * }
     */
    private static function validateLock(array $lock): array
    {
        if (($lock['format'] ?? null) !== PlatformDistCrypto::LOCK_FORMAT) {
            throw new RuntimeException('Unsupported platform-lock.json format.');
        }
        if (($lock['platform'] ?? null) !== 'flexcms') {
            throw new RuntimeException('platform-lock.json platform must be "flexcms".');
        }
        $version = self::requireString($lock['version'] ?? null, 'platform-lock.version');
        if (!PlatformDistCrypto::isValidSemver($version)) {
            throw new RuntimeException("Invalid SemVer in platform-lock.version: '{$version}'.");
        }
        $sourceCommit = self::requireString($lock['source_commit'] ?? null, 'platform-lock.source_commit');
        if (preg_match('/^[0-9a-f]{40}$/', $sourceCommit) !== 1) {
            throw new RuntimeException("Invalid source_commit in platform-lock.json: '{$sourceCommit}'.");
        }
        $manifestSha = self::requireString($lock['manifest_sha256'] ?? null, 'platform-lock.manifest_sha256');
        if (preg_match('/^[0-9a-f]{64}$/', $manifestSha) !== 1) {
            throw new RuntimeException("Invalid manifest_sha256 in platform-lock.json: '{$manifestSha}'.");
        }
        $sigKeyId = self::requireString($lock['sig_key_id'] ?? null, 'platform-lock.sig_key_id');
        $dest = self::requireString($lock['dest'] ?? null, 'platform-lock.dest');
        PlatformDistCrypto::assertSafeRelativePath($dest, 'platform-lock.dest');

        $rawPackages = $lock['packages'] ?? null;
        if (!is_array($rawPackages) || $rawPackages === []) {
            throw new RuntimeException('platform-lock.json must list at least one package.');
        }
        $packages = [];
        foreach ($rawPackages as $pkg) {
            if (!is_string($pkg) || preg_match('~^flexcms/[a-z0-9][a-z0-9-]*$~', $pkg) !== 1) {
                throw new RuntimeException('Invalid package name in platform-lock.json.');
            }
            $packages[] = $pkg;
        }

        return [
            'version' => $version,
            'source_commit' => $sourceCommit,
            'manifest_sha256' => $manifestSha,
            'sig_key_id' => $sigKeyId,
            'dest' => $dest,
            'packages' => array_values(array_unique($packages)),
        ];
    }

    private static function verifyZipArchive(string $zipPath, string $expectedName, string $expectedVersion): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException("Corrupt zip archive: {$zipPath}");
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if (!is_string($entryName)) {
                    throw new RuntimeException("Unreadable entry index {$i} in archive '{$zipPath}'.");
                }
                PlatformDistCrypto::assertSafeRelativePath($entryName, "zip entry in {$zipPath}");

                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                    $mode = ($attr >> 16) & 0170000;
                    if ($mode === 0120000) {
                        throw new RuntimeException("Symlink entry '{$entryName}' rejected in archive '{$zipPath}'.");
                    }
                }
            }

            $rawComposer = $zip->getFromName('composer.json');
            if (!is_string($rawComposer)) {
                throw new RuntimeException("Archive '{$zipPath}' is missing root composer.json.");
            }
            $composer = self::decodeJsonObject($rawComposer, "{$zipPath}:composer.json");
            if (($composer['name'] ?? null) !== $expectedName) {
                throw new RuntimeException("Archive '{$zipPath}' composer.json name mismatch (expected '{$expectedName}').");
            }
            if (($composer['version'] ?? null) !== $expectedVersion) {
                throw new RuntimeException("Archive '{$zipPath}' composer.json version mismatch (expected '{$expectedVersion}').");
            }
            if (array_key_exists('repositories', $composer)) {
                throw new RuntimeException("Archive '{$zipPath}' composer.json must not contain 'repositories'.");
            }
        } finally {
            $zip->close();
        }
    }

    private static function readFileBytes(string $path): string
    {
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException("Unreadable file: {$path}");
        }

        return $bytes;
    }

    /** @return array<string, mixed> */
    private static function readJsonObject(string $path, string $label): array
    {
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException("Missing or symlinked {$label}: {$path}");
        }

        return self::decodeJsonObject(self::readFileBytes($path), $label);
    }

    /** @return array<string, mixed> */
    private static function decodeJsonObject(string $raw, string $label): array
    {
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException("Expected JSON object in {$label}.");
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    private static function requireString(mixed $value, string $label): string
    {
        if (!is_string($value) || $value === '') {
            throw new RuntimeException("Expected non-empty string for {$label}.");
        }

        return $value;
    }
}
