<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalModuleContract;
use FlexCrm\Modules\VerticalHost\Domain\VerticalManifestValidator;
use FlexCrm\Modules\VerticalHost\Domain\ZeroRuntimeDdlGuard;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use RuntimeException;

final readonly class VerticalRegistryCompiler
{
    public function __construct(
        private VerticalManifestValidator $validator,
        private Container $container,
    ) {}

    /** @return array<string, VerticalDescriptor> */
    public function compile(iterable $manifests, array $reserved = []): array
    {
        $descriptors = [];
        foreach ($manifests as $manifest) {
            $descriptor = $this->validator->validate($manifest);
            if (isset($descriptors[$descriptor->slug]) || strlen(serialize($descriptor)) >= 2048) {
                throw new InvalidArgumentException('Duplicate or oversized vertical descriptor.');
            }
            foreach (['permissions', 'mcp_tools', 'feature_flags', 'quota_metrics'] as $key) {
                $values = $manifest[$key] ?? [];
                if (array_intersect($reserved[$key] ?? [], $values) !== []) {
                    throw new InvalidArgumentException('Vertical manifest contains colliding '.$key.'.');
                }
                $reserved[$key] = [...($reserved[$key] ?? []), ...$values];
            }
            if (isset($manifest['event_prefix'])) {
                $prefix = $manifest['event_prefix'];
                if (in_array($prefix, $reserved['event_prefixes'] ?? [], true)) {
                    throw new InvalidArgumentException('Vertical manifest contains a colliding event prefix.');
                }
                $reserved['event_prefixes'][] = $prefix;
            }
            $descriptors[$descriptor->slug] = $descriptor;
        }
        ksort($descriptors);

        return $descriptors;
    }

    /** Augment the Packman artifact after modules:compile. */
    public function write(string $path, array $manifests, array $reserved = []): void
    {
        $payload = require $path;
        if (!is_array($payload['modules'] ?? null) || !is_array($payload['registry'] ?? null)) {
            throw new RuntimeException('Packman registry is unavailable.');
        }
        $descriptors = $this->compile($manifests, $reserved);
        $compiledModules = array_column($payload['modules'], null, 'composerName');
        $rows = [];
        $seen = [];
        foreach ($descriptors as $slug => $descriptor) {
            $vertical = $this->container->make($descriptor->contractClass);
            if (!$vertical instanceof VerticalModuleContract || $vertical->schemaSetName() !== $descriptor->schemaSet
                || $vertical->tariffSlot() !== $descriptor->slot) {
                throw new InvalidArgumentException('The vertical module disagrees with its manifest.');
            }
            ZeroRuntimeDdlGuard::assertDrafts($vertical->processTemplateDrafts());
            $module = $vertical->moduleManifest()->composerName;
            if (!isset($compiledModules[$module]) || isset($seen[$module])) {
                throw new InvalidArgumentException('Every vertical needs its own compiled Packman module.');
            }
            $seen[$module] = true;
            $rows[$slug] = [...get_object_vars($descriptor), 'moduleName' => $module];
            if (strlen(serialize($rows[$slug])) >= 2048) {
                throw new InvalidArgumentException('Vertical descriptor exceeds its cache budget.');
            }
        }
        $payload['verticals'] = $rows;
        $payload['vertical_manifest_digest'] = VerticalRegistryArtifact::digest($manifests, $reserved);
        $temp = $path.'.'.bin2hex(random_bytes(12)).'.tmp';
        $contents = "<?php\n\nreturn ".var_export($payload, true).";\n";
        try {
            if (file_put_contents($temp, $contents, LOCK_EX) !== strlen($contents) || !rename($temp, $path)) {
                throw new RuntimeException('Cannot publish compiled vertical descriptors.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($path, true);
        }
    }
}
