<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Platform;

use RuntimeException;

/**
 * Verifies cross-manifest vendor parity between `platform-lock.json`, `private-packages.json`,
 * and (when provided) a signed FlexCMS `platform-dist/manifest.json`.
 *
 * Fails closed on split-brain commit SHAs, version drift, missing shared vendors,
 * undocumented dist/workspace commit divergence, or package name collisions.
 */
final class VendorParityVerifier
{
    /**
     * @param array<string, mixed> $platformLock
     * @param array<string, mixed> $privatePackages
     * @param array<string, mixed>|null $distManifest
     * @return array{checked_vendors: int, bridged_vendors: list<string>}
     */
    public static function verify(array $platformLock, array $privatePackages, ?array $distManifest = null): array
    {
        $repositories = $privatePackages['repositories'] ?? null;
        if (!is_array($repositories) || $repositories === []) {
            throw new RuntimeException('private-packages.json must contain a non-empty repositories array.');
        }

        /** @var array<string, array<string, mixed>> $repoMap */
        $repoMap = [];
        /** @var array<string, true> $privatePackageNames */
        $privatePackageNames = [];
        foreach ($repositories as $repo) {
            if (!is_array($repo)) {
                throw new RuntimeException('Invalid repository entry in private-packages.json.');
            }
            $id = $repo['id'] ?? null;
            if (!is_string($id) || $id === '') {
                throw new RuntimeException('Repository entry in private-packages.json is missing id.');
            }
            if (isset($repoMap[$id])) {
                throw new RuntimeException("Duplicate repository id in private-packages.json: '{$id}'.");
            }
            $repoMap[$id] = self::normalizeStringKeyedArray($repo);

            $packages = $repo['packages'] ?? [];
            if (is_array($packages)) {
                foreach ($packages as $pkg) {
                    if (is_array($pkg) && is_string($pkg['name'] ?? null) && $pkg['name'] !== '') {
                        $privatePackageNames[$pkg['name']] = true;
                    }
                }
            }
        }

        $lockPackages = $platformLock['packages'] ?? null;
        if (!is_array($lockPackages) || $lockPackages === []) {
            throw new RuntimeException('platform-lock.json must contain a non-empty packages array.');
        }
        foreach ($lockPackages as $pkgName) {
            if (!is_string($pkgName) || $pkgName === '') {
                throw new RuntimeException('Invalid package name in platform-lock.json.');
            }
            if (isset($privatePackageNames[$pkgName])) {
                throw new RuntimeException("Package name collision (split-brain) between platform-lock.json and private-packages.json: '{$pkgName}'.");
            }
        }

        $lockVendors = $platformLock['vendors'] ?? null;
        if (!is_array($lockVendors) || $lockVendors === []) {
            throw new RuntimeException('platform-lock.json must contain a non-empty vendors map.');
        }

        /** @var array<string, array{commit: string, version: string, dist_commit: ?string, dist_bridge_reason: ?string}> $normalizedLockVendors */
        $normalizedLockVendors = [];
        $bridgedVendors = [];

        foreach ($lockVendors as $vendorId => $spec) {
            if (!is_string($vendorId) || $vendorId === '' || !is_array($spec)) {
                throw new RuntimeException('Invalid vendor entry in platform-lock.json.');
            }
            $lockCommit = self::requireSha40($spec['commit'] ?? null, "platform-lock.vendors.{$vendorId}.commit");
            $lockVersion = self::requireSemver($spec['version'] ?? null, "platform-lock.vendors.{$vendorId}.version");

            $distCommitRaw = $spec['dist_commit'] ?? null;
            $distCommit = null;
            $bridgeReason = null;
            if ($distCommitRaw !== null) {
                $distCommit = self::requireSha40($distCommitRaw, "platform-lock.vendors.{$vendorId}.dist_commit");
                $reasonRaw = $spec['dist_bridge_reason'] ?? null;
                if (!is_string($reasonRaw) || trim($reasonRaw) === '') {
                    throw new RuntimeException("platform-lock.vendors.{$vendorId}.dist_bridge_reason is required when dist_commit is declared.");
                }
                $bridgeReason = $reasonRaw;
            }

            if (!isset($repoMap[$vendorId])) {
                throw new RuntimeException("Shared vendor '{$vendorId}' from platform-lock.json is missing in private-packages.json.");
            }
            $privateRepo = $repoMap[$vendorId];
            $privateCommit = self::requireSha40($privateRepo['commit'] ?? null, "private-packages.{$vendorId}.commit");
            if (!hash_equals($lockCommit, $privateCommit)) {
                throw new RuntimeException(
                    "Vendor commit SHA split-brain for '{$vendorId}': platform-lock={$lockCommit}, private-packages={$privateCommit}.",
                );
            }

            $corePrefix = "axiomasoft/{$vendorId}";
            $packages = $privateRepo['packages'] ?? [];
            if (!is_array($packages) || $packages === []) {
                throw new RuntimeException("private-packages.{$vendorId}.packages must be non-empty.");
            }
            $checkedCorePkgCount = 0;
            foreach ($packages as $pkg) {
                if (!is_array($pkg)) {
                    continue;
                }
                $name = $pkg['name'] ?? null;
                $version = $pkg['version'] ?? null;
                if (!is_string($name) || !is_string($version)) {
                    continue;
                }
                if ($name === $corePrefix || str_starts_with($name, $corePrefix . '-')) {
                    if ($version !== $lockVersion) {
                        throw new RuntimeException(
                            "Vendor version mismatch for '{$name}': platform-lock={$lockVersion}, private-packages={$version}.",
                        );
                    }
                    $checkedCorePkgCount++;
                }
            }
            if ($checkedCorePkgCount === 0) {
                throw new RuntimeException("No core '{$corePrefix}*' packages found in private-packages.json for vendor '{$vendorId}'.");
            }

            $options = $privateRepo['options'] ?? null;
            if (is_array($options) && is_array($options['versions'] ?? null)) {
                foreach ($options['versions'] as $optName => $optVer) {
                    if (!is_string($optName) || !is_string($optVer)) {
                        continue;
                    }
                    if ($optName === $corePrefix || str_starts_with($optName, $corePrefix . '-')) {
                        if ($optVer !== $lockVersion) {
                            throw new RuntimeException(
                                "Vendor options.versions mismatch for '{$optName}': platform-lock={$lockVersion}, private-packages={$optVer}.",
                            );
                        }
                    }
                }
            }

            $normalizedLockVendors[$vendorId] = [
                'commit' => $lockCommit,
                'version' => $lockVersion,
                'dist_commit' => $distCommit,
                'dist_bridge_reason' => $bridgeReason,
            ];
        }

        if ($distManifest !== null) {
            $composerVendors = $distManifest['composer_vendors'] ?? null;
            if (!is_array($composerVendors) || $composerVendors === []) {
                throw new RuntimeException('platform-dist manifest.json must contain a non-empty composer_vendors array.');
            }
            foreach ($composerVendors as $vendor) {
                if (!is_array($vendor)) {
                    throw new RuntimeException('Invalid composer_vendors entry in platform-dist manifest.json.');
                }
                $name = $vendor['name'] ?? null;
                if (!is_string($name) || $name === '') {
                    throw new RuntimeException('composer_vendors entry missing name.');
                }
                $distVendorCommit = self::requireSha40($vendor['commit'] ?? null, "manifest.composer_vendors.{$name}.commit");
                $distVendorVersion = self::requireSemver($vendor['version'] ?? null, "manifest.composer_vendors.{$name}.version");

                if (!isset($normalizedLockVendors[$name]) || !isset($repoMap[$name])) {
                    throw new RuntimeException("Vendor '{$name}' from platform-dist manifest.json is missing from platform-lock.json or private-packages.json.");
                }
                $lockEntry = $normalizedLockVendors[$name];
                if ($distVendorVersion !== $lockEntry['version']) {
                    throw new RuntimeException(
                        "Vendor version mismatch against platform-dist for '{$name}': dist={$distVendorVersion}, platform-lock={$lockEntry['version']}.",
                    );
                }

                if (!hash_equals($lockEntry['commit'], $distVendorCommit)) {
                    if ($lockEntry['dist_commit'] === null || !hash_equals($lockEntry['dist_commit'], $distVendorCommit)) {
                        throw new RuntimeException(
                            "Undocumented vendor commit divergence for '{$name}': private-packages/lock={$lockEntry['commit']}, platform-dist={$distVendorCommit}.",
                        );
                    }
                    $bridgedVendors[] = $name;
                }
            }
        }

        sort($bridgedVendors, SORT_STRING);

        return [
            'checked_vendors' => count($normalizedLockVendors),
            'bridged_vendors' => $bridgedVendors,
        ];
    }

    /**
     * @param array<mixed> $value
     * @return array<string, mixed>
     */
    private static function normalizeStringKeyedArray(array $value): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    private static function requireSha40(mixed $value, string $label): string
    {
        if (!is_string($value) || preg_match('/^[0-9a-f]{40}$/', $value) !== 1) {
            throw new RuntimeException("Field {$label} must be a 40-hex commit SHA.");
        }

        return $value;
    }

    private static function requireSemver(mixed $value, string $label): string
    {
        if (!is_string($value) || !PlatformDistCrypto::isValidSemver($value)) {
            throw new RuntimeException("Field {$label} must be a valid SemVer string.");
        }

        return $value;
    }
}
