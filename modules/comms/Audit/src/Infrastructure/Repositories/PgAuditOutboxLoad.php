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

    public function oldestPendingAgeMs(ScopeContext $scope): ?int
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function (): ?int {
            $diagnostics = $this->diagnostics->read($this->db);

            return $diagnostics->databaseReachable ? $diagnostics->oldestPendingAgeMs : null;
        });
    }
}
