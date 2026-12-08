<?php

declare(strict_types=1);

namespace FlexCrm\Analysis;

use FilesystemIterator;
use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Mixes SHA-256 digests of architecture manifests (`cells`, `modules`, `capabilities`,
 * `data-ownership`, `in-tx-allowlist`, `rls-exceptions`, `tariff-catalog`), `contracts/*`,
 * and PHPStan configs into PHPStan's result-cache key so changing any manifest or contract
 * invalidates stale analysis results without modifying PHP files.
 */
final class ManifestsResultCacheMetaExtension implements ResultCacheMetaExtension
{
    /** @var list<string> */
    private const array MANIFEST_FILES = [
        'architecture/manifests/cells.json',
        'architecture/manifests/modules.json',
        'architecture/manifests/capabilities.json',
        'architecture/manifests/data-ownership.json',
        'architecture/manifests/tenant-migrations.json',
        'architecture/manifests/in-tx-allowlist.json',
        'architecture/manifests/rls-exceptions.json',
        'architecture/manifests/tariff-catalog.json',
        'architecture/catalogs/tariff-catalog.v2.json',
        'tools/phpstan/phpstan.neon',
        'tools/phpstan/phpstan-l9.neon',
        'tools/phpstan/ast-facts.neon',
        'tools/phpstan/phase-debt-ratchet.neon',
    ];

    private readonly string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $root = $repoRoot ?? dirname(__DIR__, 3);
        $this->repoRoot = rtrim(str_replace('\\', '/', realpath($root) ?: $root), '/');
    }

    public function getKey(): string
    {
        return 'flexcrm_manifests_and_contracts_v1';
    }

    public function getHash(): string
    {
        $ctx = hash_init('sha256');

        foreach (self::MANIFEST_FILES as $rel) {
            $full = $this->repoRoot.'/'.$rel;
            if (is_file($full) && is_readable($full)) {
                hash_update($ctx, "F\0".$rel."\0".hash_file('sha256', $full)."\0");
            } else {
                hash_update($ctx, "M\0".$rel."\0");
            }
        }

        $contractsDir = $this->repoRoot.'/contracts';
        if (is_dir($contractsDir)) {
            $contractFiles = [];
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($contractsDir, FilesystemIterator::SKIP_DOTS),
            );
            /** @var SplFileInfo $item */
            foreach ($iterator as $item) {
                if (! $item->isFile()) {
                    continue;
                }
                $abs = str_replace('\\', '/', $item->getPathname());
                $rel = str_starts_with($abs, $this->repoRoot.'/')
                    ? substr($abs, strlen($this->repoRoot) + 1)
                    : $abs;
                $contractFiles[$rel] = $abs;
            }
            ksort($contractFiles, SORT_STRING);

            foreach ($contractFiles as $rel => $abs) {
                if (is_readable($abs)) {
                    hash_update($ctx, "C\0".$rel."\0".hash_file('sha256', $abs)."\0");
                }
            }
        }

        return hash_final($ctx);
    }
}
