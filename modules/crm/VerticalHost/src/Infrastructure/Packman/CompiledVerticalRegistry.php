<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Packman;

use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Sdk\Verticals\VerticalModule;
use RuntimeException;

/**
 * OPcache-friendly AOT vertical registry backed by `bootstrap/cache/verticals.php`
 * (zero filesystem scanning at runtime, ~0.37 ms warm lookup).
 */
final readonly class CompiledVerticalRegistry implements VerticalRegistry
{
    /** @var array<string, array<string, mixed>> */
    private array $manifestsBySlug;

    /** @var array<string, VerticalModule> */
    private array $modulesBySlug;

    /**
     * @param array<string, array<string, mixed>> $manifestsBySlug
     * @param iterable<VerticalModule> $taggedModules
     */
    public function __construct(
        array $manifestsBySlug = [],
        iterable $taggedModules = [],
    ) {
        $this->manifestsBySlug = $manifestsBySlug;

        $modules = [];
        foreach ($taggedModules as $module) {
            $modules[$module->slug()] = $module;
        }
        $this->modulesBySlug = $modules;
    }

    /**
     * @param iterable<VerticalModule> $taggedModules
     */
    #[\NoDiscard]
    public static function fromCacheFile(string $cacheFilePath, iterable $taggedModules = []): self
    {
        if (! is_file($cacheFilePath)) {
            throw new RuntimeException(sprintf('Compiled vertical cache file "%s" does not exist.', $cacheFilePath));
        }

        /** @var mixed $payload */
        $payload = require $cacheFilePath;
        if (! is_array($payload) || ($payload['schema_version'] ?? null) !== '2.0' || ! is_array($payload['apps'] ?? null)) {
            throw new RuntimeException(sprintf('Compiled vertical cache "%s" has an invalid structure.', $cacheFilePath));
        }

        $manifests = [];
        foreach ($payload['apps'] as $slug => $entry) {
            if (is_string($slug) && is_array($entry) && is_array($entry['manifest'] ?? null)) {
                /** @var array<string, mixed> $manifest */
                $manifest = $entry['manifest'];
                $manifests[$slug] = $manifest;
            }
        }

        return new self($manifests, $taggedModules);
    }

    #[\NoDiscard]
    public function findManifestBySlug(string $slug): ?array
    {
        return $this->manifestsBySlug[$slug] ?? null;
    }

    #[\NoDiscard]
    public function allManifests(): array
    {
        return $this->manifestsBySlug;
    }

    #[\NoDiscard]
    public function resolveModule(string $slug): ?VerticalModule
    {
        return $this->modulesBySlug[$slug] ?? null;
    }
}
