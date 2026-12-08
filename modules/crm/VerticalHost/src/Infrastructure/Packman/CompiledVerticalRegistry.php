<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Packman;

use Closure;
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
     * @param (Closure(class-string<VerticalModule>): object)|null $resolveNative
     */
    public function __construct(
        array $manifestsBySlug = [],
        iterable $taggedModules = [],
        private ?Closure $resolveNative = null,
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
     * @param (Closure(class-string<VerticalModule>): object)|null $resolveNative
     */
    #[\NoDiscard]
    public static function fromCacheFile(string $cacheFilePath, iterable $taggedModules = [], ?Closure $resolveNative = null): self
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

        return new self($manifests, $taggedModules, $resolveNative);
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
        if (isset($this->modulesBySlug[$slug])) {
            return $this->modulesBySlug[$slug];
        }
        $manifest = $this->manifestsBySlug[$slug] ?? null;
        if ($this->resolveNative === null || ($manifest['delivery_tier'] ?? null) !== 'native_vertical') {
            return null;
        }
        $class = $manifest['php_entrypoints']['module_class'] ?? null;
        if (!is_string($class) || !is_subclass_of($class, VerticalModule::class)) {
            throw new RuntimeException(sprintf('Invalid native module class for vertical "%s".', $slug));
        }
        $module = ($this->resolveNative)($class);
        if (!$module instanceof VerticalModule || $module->slug() !== $slug) {
            throw new RuntimeException(sprintf('Resolved native module disagrees with vertical "%s".', $slug));
        }

        return $module;
    }
}
