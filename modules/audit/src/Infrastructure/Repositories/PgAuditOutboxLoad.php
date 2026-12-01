<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Consumer\ConsumerDiagnosticsReader;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxLoad;
use Illuminate\Database\ConnectionInterface;

final readonly class PgAuditOutboxLoad implements AuditOutboxLoad
{
    public function __construct(private ConnectionInterface $db, private ConsumerDiagnosticsReader $diagnostics) {}

    public function sample(ScopeContext $scope): ?array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function (): ?array {
            // The verified tenant database has one account. Include both publisher paths.
            $count = $this->db->scalar(<<<'SQL'
                SELECT sum(pg_stat_get_tuples_inserted(relid))::bigint
                FROM pg_partition_tree('integration.events'::regclass) WHERE isleaf
                SQL, [], false);
            $diagnostics = $this->diagnostics->read($this->db);

            return $diagnostics->databaseReachable && $count !== null
                ? ['published_count' => (int) $count, 'oldest_pending_age_ms' => $diagnostics->oldestPendingAgeMs]
                : null;
        });
    }
}
