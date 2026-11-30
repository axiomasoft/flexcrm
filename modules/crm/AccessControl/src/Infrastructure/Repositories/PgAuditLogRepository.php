<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Repositories;

use FlexCrm\Modules\AccessControl\Application\Ports\AuditLogRepositoryPort;
use Illuminate\Database\ConnectionInterface;

final readonly class PgAuditLogRepository implements AuditLogRepositoryPort
{
    public function fetchCompanyPage(
        object $db,
        string $accountId,
        string $companyId,
        array $columns,
        int $limit,
        ?string $before,
    ): array {
        assert($db instanceof ConnectionInterface);

        // Audit storage's RLS binds the account only. The company predicate also excludes unscoped rows.
        return $db->table('access.azg_audit_log')
            ->where('tenant_id', $accountId)
            ->where('panel', 'crm')
            ->whereRaw("payload->>'company_id' = ?", [$companyId])
            ->when($before !== null, static fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get($columns)
            ->all();
    }
}
