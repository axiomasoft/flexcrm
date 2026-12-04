<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

use FlexCrm\Sdk\Verticals\VerticalModule;

interface VerticalRegistry
{
    /**
     * Returns the canonical v2 manifest array for `$slug` from the AOT-compiled cache.
     *
     * @return array<string, mixed>|null
     */
    #[\NoDiscard]
    public function findManifestBySlug(string $slug): ?array;

    /**
     * @return array<string, array<string, mixed>> Map of `slug => manifest`
     */
    #[\NoDiscard]
    public function allManifests(): array;

    #[\NoDiscard]
    public function resolveModule(string $slug): ?VerticalModule;
}
