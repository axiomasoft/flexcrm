<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Verticals;

use Flex\Sdk\Entity\EntityTypeContributor;
use Flex\Sdk\Entity\EntityTypeDescriptor;

/**
 * Declarative Ring 1 contributor of entity types owned by a native vertical module.
 * Automatically wired into all platform contours by VerticalHost.
 */
interface VerticalEntityTypeContributor extends EntityTypeContributor
{
    public function verticalSlug(): string;

    /**
     * @return list<EntityTypeDescriptor>
     */
    public function entityTypes(): array;
}
