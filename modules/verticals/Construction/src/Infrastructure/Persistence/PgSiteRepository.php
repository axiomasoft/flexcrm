<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;
use Illuminate\Database\ConnectionInterface;

final readonly class PgSiteRepository implements SiteRepository
{
    public function __construct(private ConnectionInterface $db) {}

    public function findById(string $accountId, string $companyId, string $siteId, bool $forUpdate = false): ?ConstructionSite
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, parent_site_id, wbs_path::text AS wbs_path,
                   code, name, site_kind, status, address_text, cadastral_number,
                   customer_company_id, deal_id, project_space_id,
                   contract_budget_minor, internal_cost_cap_minor, currency,
                   planned_start_date, planned_end_date, owner_user_id,
                   department_id, dept_path::text AS dept_path, created_at, updated_at
              FROM vert_construction.cns_sites
             WHERE account_id = ? AND company_id = ? AND id = ?
            SQL;

        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->db->selectOne($sql, [$accountId, $companyId, $siteId]);

        return $row !== null ? $this->hydrate((array) $row) : null;
    }

    public function listForCompany(string $accountId, string $companyId, ?string $status = null): array
    {
        $sql = <<<'SQL'
            SELECT id, account_id, company_id, parent_site_id, wbs_path::text AS wbs_path,
                   code, name, site_kind, status, address_text, cadastral_number,
                   customer_company_id, deal_id, project_space_id,
                   contract_budget_minor, internal_cost_cap_minor, currency,
                   planned_start_date, planned_end_date, owner_user_id,
                   department_id, dept_path::text AS dept_path, created_at, updated_at
              FROM vert_construction.cns_sites
             WHERE account_id = ? AND company_id = ?
            SQL;

        $params = [$accountId, $companyId];
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY wbs_path ASC, code ASC';

        $rows = $this->db->select($sql, $params);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate((array) $row);
        }

        return $out;
    }

    public function listByIds(string $accountId, string $companyId, array $siteIds, ?string $status = null): array
    {
        if ($siteIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($siteIds), '?'));
        $sql = sprintf(<<<'SQL'
            SELECT id, account_id, company_id, parent_site_id, wbs_path::text AS wbs_path,
                   code, name, site_kind, status, address_text, cadastral_number,
                   customer_company_id, deal_id, project_space_id,
                   contract_budget_minor, internal_cost_cap_minor, currency,
                   planned_start_date, planned_end_date, owner_user_id,
                   department_id, dept_path::text AS dept_path, created_at, updated_at
              FROM vert_construction.cns_sites
             WHERE account_id = ? AND company_id = ? AND id IN (%s)
            SQL, $placeholders);

        $params = [$accountId, $companyId, ...$siteIds];
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY wbs_path ASC, code ASC';

        $rows = $this->db->select($sql, $params);
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate((array) $row);
        }

        return $out;
    }

    public function save(ConstructionSite $site): void
    {
        $this->db->statement(<<<'SQL'
            INSERT INTO vert_construction.cns_sites (
                id, account_id, company_id, parent_site_id, wbs_path, code, name,
                site_kind, status, address_text, cadastral_number,
                customer_company_id, deal_id, project_space_id,
                contract_budget_minor, internal_cost_cap_minor, currency,
                planned_start_date, planned_end_date, owner_user_id,
                department_id, dept_path, created_at, updated_at
            ) VALUES (
                ?, ?, ?, ?, ?::ltree, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?,
                ?, ?::ltree, ?, ?
            )
            ON CONFLICT (id) DO UPDATE SET
                parent_site_id = EXCLUDED.parent_site_id,
                wbs_path = EXCLUDED.wbs_path,
                name = EXCLUDED.name,
                site_kind = EXCLUDED.site_kind,
                status = EXCLUDED.status,
                address_text = EXCLUDED.address_text,
                cadastral_number = EXCLUDED.cadastral_number,
                customer_company_id = EXCLUDED.customer_company_id,
                deal_id = EXCLUDED.deal_id,
                project_space_id = EXCLUDED.project_space_id,
                contract_budget_minor = EXCLUDED.contract_budget_minor,
                internal_cost_cap_minor = EXCLUDED.internal_cost_cap_minor,
                planned_start_date = EXCLUDED.planned_start_date,
                planned_end_date = EXCLUDED.planned_end_date,
                updated_at = EXCLUDED.updated_at
            SQL, [
            $site->id,
            $site->accountId,
            $site->companyId,
            $site->parentSiteId,
            $site->wbsPath->value,
            $site->code,
            $site->name,
            $site->siteKind,
            $site->status,
            $site->addressText,
            $site->cadastralNumber,
            $site->customerCompanyId,
            $site->dealId,
            $site->projectSpaceId,
            $site->contractBudgetMinor,
            $site->internalCostCapMinor,
            $site->currency,
            $site->plannedStartDate?->format('Y-m-d'),
            $site->plannedEndDate?->format('Y-m-d'),
            $site->ownerUserId,
            $site->departmentId,
            $site->deptPath,
            $site->createdAt->format(DateTimeImmutable::ATOM),
            $site->updatedAt->format(DateTimeImmutable::ATOM),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ConstructionSite
    {
        return new ConstructionSite(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            parentSiteId: isset($row['parent_site_id']) ? (string) $row['parent_site_id'] : null,
            wbsPath: SiteWbsPath::fromString((string) $row['wbs_path']),
            code: (string) $row['code'],
            name: (string) $row['name'],
            siteKind: (string) $row['site_kind'],
            status: (string) $row['status'],
            addressText: isset($row['address_text']) ? (string) $row['address_text'] : null,
            cadastralNumber: isset($row['cadastral_number']) ? (string) $row['cadastral_number'] : null,
            customerCompanyId: isset($row['customer_company_id']) ? (string) $row['customer_company_id'] : null,
            dealId: isset($row['deal_id']) ? (string) $row['deal_id'] : null,
            projectSpaceId: isset($row['project_space_id']) ? (string) $row['project_space_id'] : null,
            contractBudgetMinor: (int) $row['contract_budget_minor'],
            internalCostCapMinor: (int) $row['internal_cost_cap_minor'],
            currency: (string) $row['currency'],
            plannedStartDate: isset($row['planned_start_date']) ? new DateTimeImmutable((string) $row['planned_start_date'], new DateTimeZone('UTC')) : null,
            plannedEndDate: isset($row['planned_end_date']) ? new DateTimeImmutable((string) $row['planned_end_date'], new DateTimeZone('UTC')) : null,
            ownerUserId: (string) $row['owner_user_id'],
            departmentId: isset($row['department_id']) ? (string) $row['department_id'] : null,
            deptPath: isset($row['dept_path']) ? (string) $row['dept_path'] : null,
            createdAt: new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
            updatedAt: new DateTimeImmutable((string) $row['updated_at'], new DateTimeZone('UTC')),
        );
    }
}
