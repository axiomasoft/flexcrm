<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Modules\SavedViews\Domain\ValueObjects\EntityFieldDefinition;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Resolves allowed table and field descriptors for a registered `EntityTypeKey`.
 */
interface EntityFieldCatalog
{
    public function tableFor(EntityTypeKey $entityType): ?string;

    /**
     * @return array<string, EntityFieldDefinition>
     */
    public function fieldsFor(EntityTypeKey $entityType): array;

    public function field(EntityTypeKey $entityType, string $fieldKey): ?EntityFieldDefinition;
}
