<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Contracts;

use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Resolves the owning-module EntityAccessAdapter of an entity type (exact key first, then `<domain>.*`).
 * A null adapter means the authority answers "hidden" for every item of that type (fail closed, anti-oracle).
 */
interface EntityAccessAdapterRegistry
{
    public function adapterFor(EntityTypeKey $type): ?EntityAccessAdapter;
}
