<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Persistence;

use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\EntityFieldDefinition;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Dynamic entity field descriptor catalog populated by module contributors at boot.
 */
final class InMemoryEntityFieldCatalog implements EntityFieldCatalog
{
    /** @var array<string, string> */
    private array $tables = [];

    /** @var array<string, array<string, EntityFieldDefinition>> */
    private array $fields = [];

    /**
     * @param list<EntityFieldDefinition> $definitions
     */
    public function registerEntity(EntityTypeKey $entityType, string $qualifiedTable, array $definitions): void
    {
        $this->tables[$entityType->value] = $qualifiedTable;
        $map = $this->fields[$entityType->value] ?? [];
        foreach ($definitions as $def) {
            $map[$def->fieldKey] = $def;
        }
        $this->fields[$entityType->value] = $map;
    }

    public function tableFor(EntityTypeKey $entityType): ?string
    {
        return $this->tables[$entityType->value] ?? null;
    }

    public function fieldsFor(EntityTypeKey $entityType): array
    {
        return $this->fields[$entityType->value] ?? [];
    }

    public function field(EntityTypeKey $entityType, string $fieldKey): ?EntityFieldDefinition
    {
        return $this->fields[$entityType->value][$fieldKey] ?? null;
    }
}
