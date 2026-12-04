<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Verticals;

use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;

/**
 * Declarative Ring 1 contributor of entity types owned by a native vertical module.
 * Automatically wired into all 10 platform contours by VerticalHost.
 */
interface VerticalEntityTypeContributor extends EntityTypeContributor
{
    public function verticalSlug(): string;

    /**
     * @return list<EntityTypeDescriptor>
     */
    public function entityTypes(): array;
}
