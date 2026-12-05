<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\SiteContractorAssignment;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\ContractorRoleKind;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;
use Illuminate\Database\ConnectionInterface;

final readonly class PgSiteContractorRepository implements SiteContractorRepository
{
    public function __construct(private ConnectionInterface $db) {}

    public function findActiveAssignment(string $accountId, string $companyId, string $siteId, string $externalUserId): ?SiteContractorAssignment
    {
        $row = $this->db->selectOne(<<<'SQL'
            SELECT id, account_id, company_id, site_id, contractor_company_id,
                   external_user_id, contractor_role_kind,
                   allowed_wbs_subtree::text AS allowed_wbs_subtree,
                   status, assigned_by, assigned_at, revoked_at
              FROM vert_construction.cns_site_contractors
             WHERE account_id = ? AND company_id = ? AND site_id = ? AND external_user_id = ? AND status = 'active'
            SQL, [$accountId, $companyId, $siteId, $externalUserId]);

        return $row !== null ? $this->hydrate((array) $row) : null;
    }

    public function listActiveForUser(string $accountId, string $companyId, string $externalUserId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, contractor_company_id,
                   external_user_id, contractor_role_kind,
                   allowed_wbs_subtree::text AS allowed_wbs_subtree,
                   status, assigned_by, assigned_at, revoked_at
              FROM vert_construction.cns_site_contractors
             WHERE account_id = ? AND company_id = ? AND external_user_id = ? AND status = 'active'
             ORDER BY assigned_at ASC
            SQL, [$accountId, $companyId, $externalUserId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate((array) $row);
        }

        return $out;
    }

    public function listBySite(string $accountId, string $companyId, string $siteId): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT id, account_id, company_id, site_id, contractor_company_id,
                   external_user_id, contractor_role_kind,
                   allowed_wbs_subtree::text AS allowed_wbs_subtree,
                   status, assigned_by, assigned_at, revoked_at
              FROM vert_construction.cns_site_contractors
             WHERE account_id = ? AND company_id = ? AND site_id = ?
             ORDER BY assigned_at ASC
            SQL, [$accountId, $companyId, $siteId]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->hydrate((array) $row);
        }

        return $out;
    }

    public function save(SiteContractorAssignment $assignment): void
    {
        $this->db->statement(<<<'SQL'
            INSERT INTO vert_construction.cns_site_contractors (
                id, account_id, company_id, site_id, contractor_company_id,
                external_user_id, contractor_role_kind, allowed_wbs_subtree,
                status, assigned_by, assigned_at, revoked_at
            ) VALUES (
                ?, ?, ?, ?, ?,
                ?, ?, ?::ltree,
                ?, ?, ?, ?
            )
            ON CONFLICT (account_id, site_id, external_user_id) DO UPDATE SET
                contractor_company_id = EXCLUDED.contractor_company_id,
                contractor_role_kind = EXCLUDED.contractor_role_kind,
                allowed_wbs_subtree = EXCLUDED.allowed_wbs_subtree,
                status = EXCLUDED.status,
                assigned_by = EXCLUDED.assigned_by,
                assigned_at = EXCLUDED.assigned_at,
                revoked_at = EXCLUDED.revoked_at
            SQL, [
            $assignment->id,
            $assignment->accountId,
            $assignment->companyId,
            $assignment->siteId,
            $assignment->contractorCompanyId,
            $assignment->externalUserId,
            $assignment->contractorRoleKind->value,
            $assignment->allowedWbsSubtree?->value,
            $assignment->status,
            $assignment->assignedBy,
            $assignment->assignedAt->format(DateTimeImmutable::ATOM),
            $assignment->revokedAt?->format(DateTimeImmutable::ATOM),
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): SiteContractorAssignment
    {
        return new SiteContractorAssignment(
            id: (string) $row['id'],
            accountId: (string) $row['account_id'],
            companyId: (string) $row['company_id'],
            siteId: (string) $row['site_id'],
            contractorCompanyId: (string) $row['contractor_company_id'],
            externalUserId: (string) $row['external_user_id'],
            contractorRoleKind: ContractorRoleKind::from((string) $row['contractor_role_kind']),
            allowedWbsSubtree: isset($row['allowed_wbs_subtree']) && (string) $row['allowed_wbs_subtree'] !== ''
                ? SiteWbsPath::fromString((string) $row['allowed_wbs_subtree'])
                : null,
            status: (string) $row['status'],
            assignedBy: (string) $row['assigned_by'],
            assignedAt: new DateTimeImmutable((string) $row['assigned_at'], new DateTimeZone('UTC')),
            revokedAt: isset($row['revoked_at']) ? new DateTimeImmutable((string) $row['revoked_at'], new DateTimeZone('UTC')) : null,
        );
    }
}
