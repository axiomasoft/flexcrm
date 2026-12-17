<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryWriter;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;

final readonly class PgOrgDirectoryWriter implements OrgDirectoryWriter
{
    public function __construct(private PgConnectionResolver $connections) {}

    public function updateCompany(string $id, array $changes): void
    {
        $db = $this->connections->connection();
        $db->table('org.org_companies')->where('id', $id)
            ->update($changes + ['updated_at' => $db->raw("greatest(pg_catalog.clock_timestamp(), updated_at + interval '1 microsecond')")]);
    }

    public function updateDepartment(string $id, string $companyId, array $changes): void
    {
        $db = $this->connections->connection();
        $db->table('org.org_departments')->where('id', $id)->where('company_id', $companyId)
            ->update($changes + ['updated_at' => $db->raw("greatest(pg_catalog.clock_timestamp(), updated_at + interval '1 microsecond')")]);
    }

    public function changeCompanyMembership(string $companyId, string $userId, bool $add): void
    {
        $db = $this->connections->connection();
        if (!$add) {
            throw OrganizationProblems::fromCode('removal_worker_required', 403);
        }
        PgOrgMemberRepository::lockAccount($db);
        if (!$db->table('org.org_users')->where('id', $userId)->whereNull('deleted_at')
            ->where('status', 'active')->where('seat_state', 'active')->exists()) {
            throw OrganizationProblems::fromCode('resource_not_found', 404);
        }
        $db->table('org.org_company_members')->upsert(
            ['company_id' => $companyId, 'user_id' => $userId, 'deleted_at' => null],
            ['company_id', 'user_id'], ['deleted_at'],
        );
    }

    public function lockDepartmentMember(string $companyId, string $departmentId, string $userId): ?object
    {
        return $this->connections->connection()->table('org.org_department_members')->where([
            'company_id' => $companyId, 'department_id' => $departmentId, 'user_id' => $userId,
        ])->lockForUpdate()->first(['role', 'is_primary']);
    }

    public function hasCompanyMember(string $company, string $id): bool
    {
        return $this->connections->connection()->table('org.org_company_members')
            ->where(['company_id' => $company, 'user_id' => $id])->whereNull('deleted_at')->exists();
    }
}
