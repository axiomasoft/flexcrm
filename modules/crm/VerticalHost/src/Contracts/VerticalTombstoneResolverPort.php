<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Contracts;

interface VerticalTombstoneResolverPort
{
    /** Resolve within the caller's active scope and project only fields safe for a core link. */
    public function resolveSummary(string $entityType, string $entityId): ?array;
}
