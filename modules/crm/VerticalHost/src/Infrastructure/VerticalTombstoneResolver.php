<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCrm\Modules\VerticalHost\Domain\VerticalLifecyclePhase as Phase;

final readonly class VerticalTombstoneResolver
{
    public function __construct(private VerticalRegistry $registry, private VerticalLifecycleStore $store) {}

    public function resolveSummary(string $slug, string $entityType, string $entityId): ?array
    {
        $descriptor = $this->registry->get($slug);
        if ($descriptor === null) {
            return null;
        }
        $vertical = $this->registry->resolve($descriptor);
        $module = $vertical->moduleManifest()->composerName;

        return $this->store->run(function () use ($vertical, $module, $entityType, $entityId): ?array {
            $phase = $this->store->phase($module);
            if ($phase === Phase::Purged || $phase === Phase::NotInstalled) {
                return null;
            }

            return $vertical->tombstoneResolver()->resolveSummary($entityType, $entityId);
        });
    }
}
