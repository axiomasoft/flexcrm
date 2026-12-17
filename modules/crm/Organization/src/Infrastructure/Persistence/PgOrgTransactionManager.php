<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Persistence;

use Closure;
use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Organization\Application\Ports\SerializableOrgTransaction;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDOException;

final readonly class PgOrgTransactionManager implements SerializableOrgTransaction, ScopedDatabasePort
{
    private const int ADVISORY_LOCK_SEED = 0;

    /** @param Closure(callable, IsolationLevel=): mixed $transaction */
    public function __construct(
        private PgConnectionResolver $connections,
        private Closure $transaction,
        private TenantSqlGuard $guard,
    ) {}

    public function run(callable $fn): mixed
    {
        $this->connections->tenantConnection();

        return ($this->transaction)($fn);
    }

    public function runSerializable(callable $fn): mixed
    {
        if ($this->isActive()) {
            throw OrganizationProblems::fromCode('owner_transaction_required', 409);
        }
        try {
            return ($this->transaction)($fn, IsolationLevel::Serializable);
        } catch (QueryException|PDOException $error) {
            if ((string) $error->getCode() === '40001') {
                throw OrganizationProblems::fromCode('department_preview_changed', 409, previous: $error);
            }
            throw $error;
        }
    }

    public function isActive(): bool
    {
        return $this->connections->tenantConnection()->transactionLevel() > 0;
    }

    public function afterCommit(callable $fn): void
    {
        $this->connections->connection()->afterCommit($fn);
    }

    public function scope(): ScopeContext
    {
        return $this->guard->context($this->connections->tenantConnection());
    }

    public function connection(): Connection
    {
        return $this->connections->connection();
    }

    public function acquireAdvisoryXactLock(string $lockKey): bool
    {
        $row = $this->connections->connection()->selectOne(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, ?)) AS locked',
            [$lockKey, self::ADVISORY_LOCK_SEED],
            false,
        );

        $locked = is_array($row) ? ($row['locked'] ?? false) : ($row->locked ?? false);

        return in_array($locked, [true, 1, '1', 't'], true);
    }
}
