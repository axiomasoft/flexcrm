<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Contracts;

/**
 * Persistence port of the runtime tier of the two-tier EntityTypeRegistry (ADR-N11).
 *
 * Runtime `sp.<slug>` types are catalog ROWS (`entities.entity_type_catalog`): registering a type executes
 * exactly one DML statement and ZERO DDL. Records are plain arrays so this contract stays in the
 * ModuleContracts layer (Deptrac: contracts never depend on Domain entities).
 *
 * @phpstan-type EntityTypeCatalogRecord array{
 *     type_key: string,
 *     source_kind: string,
 *     capability_prefix: string,
 *     company_id: ?string,
 *     is_active: bool,
 *     schema_version: int,
 *     owner_cell: string,
 *     owner_module: string,
 *     title_singular: string,
 *     title_plural: string,
 *     tariff_slot: ?string,
 *     requires_app_seat: bool,
 *     capabilities: array<string, mixed>,
 *     created_by_actor_id: ?string
 * }
 */
interface EntityTypeCatalogRepository
{
    /**
     * Active catalog rows visible to the company (`company_id = $companyId` or account-wide `company_id IS NULL`).
     *
     * @return list<EntityTypeCatalogRecord>
     */
    public function listActive(?string $companyId): array;

    /**
     * @return EntityTypeCatalogRecord|null
     */
    public function find(string $typeKey): ?array;

    /**
     * Active rows for the given keys, visible to the company (`company_id = $companyId` or account-wide
     * `company_id IS NULL`). One statement for the whole set; search and authority batches must not query per entity.
     *
     * @param list<string> $typeKeys
     * @return list<EntityTypeCatalogRecord>
     */
    public function findActiveForCompany(array $typeKeys, ?string $companyId): array;

    /**
     * Inserts a catalog row (`ON CONFLICT (type_key) DO NOTHING`); `created = false` means the key is already taken.
     *
     * @param EntityTypeCatalogRecord $record
     * @return array{record: EntityTypeCatalogRecord, created: bool}
     */
    public function insert(array $record): array;
}
