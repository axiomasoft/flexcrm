<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Repositories;

use FlexCrm\Modules\OrgStructure\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\CompanyNode;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgHierarchySupport;

readonly class PgCompanyRepository implements CompanyRepositoryPort
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

    public function findById(string $companyId): ?CompanyNode
    {
        $row = $this->connections->connection()->selectOne(
            <<<'SQL'
            SELECT id, parent_company_id, label, path::text AS path, kind, name, short_name,
                   inn, kpp, ogrn, is_holding_root, is_primary, quota_freeze_status, capacity_allocation_ref
              FROM org.org_companies
             WHERE id = ? AND deleted_at IS NULL
            SQL,
            [$companyId],
            false,
        );

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @return list<CompanyNode>
     */
    public function findSubtree(string $rootPath): array
    {
        $rows = $this->connections->connection()->select(
            <<<'SQL'
            SELECT id, parent_company_id, label, path::text AS path, kind, name, short_name,
                   inn, kpp, ogrn, is_holding_root, is_primary, quota_freeze_status, capacity_allocation_ref
              FROM org.org_companies
             WHERE path <@ ?::ext.ltree
               AND deleted_at IS NULL
             ORDER BY ext.nlevel(path) ASC, id ASC
            SQL,
            [$rootPath],
            false,
        );

        return array_values(array_map(self::hydrate(...), $rows));
    }

    public function insert(CompanyNode $company): void
    {
        $this->connections->connection()->insert(
            <<<'SQL'
            INSERT INTO org.org_companies (
                id, parent_company_id, label, path, kind, name, short_name,
                inn, kpp, ogrn, is_holding_root, is_primary, quota_freeze_status, capacity_allocation_ref
            ) VALUES (?, ?, ?, ?::ext.ltree, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL,
            [
                $company->id,
                $company->parentCompanyId,
                $company->label,
                $company->path,
                $company->kind,
                $company->name,
                $company->shortName,
                $company->inn,
                $company->kpp,
                $company->ogrn,
                $company->isHoldingRoot ? 'true' : 'false',
                $company->isPrimary ? 'true' : 'false',
                $company->quotaFreezeStatus,
                $company->capacityAllocationRef,
            ],
        );
    }

    /**
     * @param  array<string, string>  $pathRewrites
     */
    public function updatePaths(string $movedCompanyId, ?string $newParentCompanyId, array $pathRewrites): int
    {
        if ($pathRewrites === []) {
            return 0;
        }

        return $this->connections->connection()->update(
            <<<'SQL'
            UPDATE org.org_companies AS c
               SET parent_company_id = CASE WHEN c.id = ?::uuid THEN ?::uuid ELSE c.parent_company_id END,
                   path = v.new_path::ext.ltree,
                   updated_at = greatest(pg_catalog.clock_timestamp(), c.updated_at + interval '1 microsecond')
              FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS v(id uuid, new_path text)
             WHERE c.id = v.id
               AND c.deleted_at IS NULL
            SQL,
            [
                $movedCompanyId,
                $newParentCompanyId,
                PgHierarchySupport::encodePathRewrites($pathRewrites),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function updateMetadata(string $companyId, array $changes): int
    {
        if ($changes === []) {
            return $this->versionSequence($companyId);
        }

        $db = $this->connections->connection();
        $db->table('org.org_companies')
            ->where('id', $companyId)
            ->whereNull('deleted_at')
            ->update($changes + [
                'updated_at' => $db->raw("greatest(pg_catalog.clock_timestamp(), updated_at + interval '1 microsecond')"),
            ]);

        return $this->versionSequence($companyId);
    }

    public function versionSequence(string $companyId): int
    {
        $row = $this->connections->connection()->selectOne(
            <<<'SQL'
            SELECT (extract(epoch FROM updated_at) * 1000000)::bigint AS seq
              FROM org.org_companies
             WHERE id = ?
            SQL,
            [$companyId],
            false,
        );

        return $row === null ? 0 : (int) $row->seq;
    }

    public function softDelete(string $companyId): bool
    {
        $affected = $this->connections->connection()->update(
            <<<'SQL'
            UPDATE org.org_companies
               SET deleted_at = clock_timestamp(),
                   updated_at = greatest(pg_catalog.clock_timestamp(), updated_at + interval '1 microsecond')
             WHERE id = ? AND deleted_at IS NULL
            SQL,
            [$companyId],
        );

        return $affected > 0;
    }

    public function currentOrgEpoch(): int
    {
        return PgHierarchySupport::currentOrgEpoch($this->connections);
    }

    private static function hydrate(object|array $row): CompanyNode
    {
        $data = (array) $row;

        return new CompanyNode(
            id: (string) $data['id'],
            parentCompanyId: $data['parent_company_id'] !== null ? (string) $data['parent_company_id'] : null,
            label: (string) $data['label'],
            path: (string) $data['path'],
            kind: (string) $data['kind'],
            name: (string) $data['name'],
            shortName: $data['short_name'] !== null ? (string) $data['short_name'] : null,
            inn: $data['inn'] !== null ? (string) $data['inn'] : null,
            kpp: $data['kpp'] !== null ? (string) $data['kpp'] : null,
            ogrn: $data['ogrn'] !== null ? (string) $data['ogrn'] : null,
            isHoldingRoot: in_array($data['is_holding_root'], [true, 1, '1', 't'], true),
            isPrimary: in_array($data['is_primary'], [true, 1, '1', 't'], true),
            quotaFreezeStatus: (string) $data['quota_freeze_status'],
            capacityAllocationRef: ($data['capacity_allocation_ref'] ?? null) !== null ? (string) $data['capacity_allocation_ref'] : null,
        );
    }
}
