<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCrm\Modules\VerticalHost\Contracts\VerticalDescriptor;
use FlexCrm\Modules\VerticalHost\Contracts\VerticalModuleContract;
use Illuminate\Contracts\Container\Container;
use LogicException;

final readonly class VerticalRegistry
{
    /** @param array<string, VerticalDescriptor> $descriptors */
    public function __construct(private array $descriptors, private Container $container) {}

    /** @return array<string, VerticalDescriptor> */
    public function all(): array
    {
        return $this->descriptors;
    }

    public function get(string $slug): ?VerticalDescriptor
    {
        return $this->descriptors[$slug] ?? null;
    }

    public function resolve(VerticalDescriptor $descriptor): VerticalModuleContract
    {
        $module = $this->container->make($descriptor->contractClass);
        if (!$module instanceof VerticalModuleContract || $module->schemaSetName() !== $descriptor->schemaSet
            || $module->tariffSlot() !== $descriptor->slot
            || $module->moduleManifest()->composerName !== $descriptor->moduleName) {
            throw new LogicException('The vertical module disagrees with its descriptor.');
        }

        return $module;
    }
}
