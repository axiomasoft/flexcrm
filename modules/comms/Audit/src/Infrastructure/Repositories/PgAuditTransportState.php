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

    public function observe(ScopeContext $scope, ?int $publishedCount, bool $ageExceeded): bool
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($scope, $publishedCount, $ageExceeded): bool {
            return (bool) $this->db->scalar(<<<'SQL'
                WITH observation AS (SELECT clock_timestamp() AS now, ?::bigint AS published_count)
                INSERT INTO audit.sys_audit_transport_state AS state (account_id, sampled_at, published_count, oldest_since)
                SELECT ?::uuid, now, published_count, CASE WHEN ?::boolean THEN now END FROM observation
                ON CONFLICT (account_id) DO UPDATE SET
                    sampled_at = EXCLUDED.sampled_at,
                    published_count = EXCLUDED.published_count,
                    eps_since = CASE WHEN EXCLUDED.sampled_at - state.sampled_at <= interval '90 seconds'
                        AND EXCLUDED.published_count - state.published_count
                            > 200 * EXTRACT(EPOCH FROM (EXCLUDED.sampled_at - state.sampled_at))
                        THEN COALESCE(state.eps_since, EXCLUDED.sampled_at) END,
                    oldest_since = CASE WHEN EXCLUDED.oldest_since IS NOT NULL AND state.oldest_since IS NOT NULL
                        AND EXCLUDED.sampled_at - state.sampled_at BETWEEN interval '0 seconds' AND interval '90 seconds'
                        THEN state.oldest_since ELSE EXCLUDED.oldest_since END
                WHERE EXCLUDED.sampled_at > state.sampled_at
                RETURNING COALESCE(sampled_at - LEAST(eps_since, oldest_since) >= interval '15 minutes', false)
                SQL, [$publishedCount, $scope->accountId, $ageExceeded]);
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
