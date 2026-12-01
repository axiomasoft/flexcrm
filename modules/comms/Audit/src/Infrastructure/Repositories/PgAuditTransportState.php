<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditTransportState;
use Illuminate\Database\ConnectionInterface;

final readonly class PgAuditTransportState implements AuditTransportState
{
    public function __construct(private ConnectionInterface $db) {}

    public function observe(ScopeContext $scope, bool $epsExceeded, bool $ageExceeded): bool
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($scope, $epsExceeded, $ageExceeded): bool {
            return (bool) $this->db->scalar(<<<'SQL'
                WITH observation AS (SELECT clock_timestamp() AS now)
                INSERT INTO audit.sys_audit_transport_state AS state (account_id, sampled_at, eps_since, oldest_since)
                SELECT ?::uuid, now, CASE WHEN ?::boolean THEN now END, CASE WHEN ?::boolean THEN now END FROM observation
                ON CONFLICT (account_id) DO UPDATE SET
                    sampled_at = EXCLUDED.sampled_at,
                    eps_since = CASE WHEN EXCLUDED.eps_since IS NOT NULL AND state.eps_since IS NOT NULL
                        AND EXCLUDED.sampled_at - state.sampled_at BETWEEN interval '0 seconds' AND interval '90 seconds'
                        THEN state.eps_since ELSE EXCLUDED.eps_since END,
                    oldest_since = CASE WHEN EXCLUDED.oldest_since IS NOT NULL AND state.oldest_since IS NOT NULL
                        AND EXCLUDED.sampled_at - state.sampled_at BETWEEN interval '0 seconds' AND interval '90 seconds'
                        THEN state.oldest_since ELSE EXCLUDED.oldest_since END
                RETURNING COALESCE(sampled_at - LEAST(eps_since, oldest_since) >= interval '15 minutes', false)
                SQL, [$scope->accountId, $epsExceeded, $ageExceeded]);
        });
    }

    public function active(ScopeContext $scope): bool
    {
        return TenantSqlTransaction::run($this->db, $scope, fn (): bool => (bool) $this->db->scalar(<<<'SQL'
            SELECT COALESCE(clock_timestamp() - sampled_at BETWEEN interval '0 seconds' AND interval '90 seconds'
                AND sampled_at - LEAST(eps_since, oldest_since) >= interval '15 minutes', false)
            FROM audit.sys_audit_transport_state WHERE account_id = ?::uuid
            SQL, [$scope->accountId], false));
    }
}
