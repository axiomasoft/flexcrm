<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use LogicException;
use PDO;

final class SheetProjectionBuildConnection extends PostgresConnection
{
    private ?Connection $primary = null;

    /** @param ?Closure(Connection): void $onEnter */
    public function __construct(
        private readonly ScopeContext $scope,
        private readonly SheetTenantTransactions $tenant,
        private readonly ?Closure $onEnter = null,
    ) {
        // This connection compiles SQL. The verified Files connection executes it.
        parent::__construct(null, '', '', ['driver' => 'pgsql', 'name' => 'pgsql']);
    }

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        return $this->tenant->run($this->scope, function (Connection $primary) use ($callback): mixed {
            $previous = $this->primary;
            $this->primary = $primary;
            try {
                if ($previous === null && $this->onEnter !== null) {
                    ($this->onEnter)($primary);
                }

                return $callback($this);
            } finally {
                $this->primary = $previous;
            }
        });
    }

    public function transactionLevel(): int
    {
        return $this->primary?->transactionLevel() ?? 0;
    }

    public function afterCommit($callback): void
    {
        if ($this->primary !== null) {
            $this->primary->afterCommit($callback);

            return;
        }
        $callback();
    }

    public function getRawPdo(): ?PDO
    {
        $pdo = $this->primary?->getRawPdo();

        return $pdo instanceof PDO ? $pdo : null;
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        return $this->tenant->run($this->scope,
            static fn (Connection $primary): array => $primary->select($query, $bindings, false, $fetchUsing));
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
    {
        if ($this->primary === null) {
            throw new LogicException('Workbook history cursors require an active tenant transaction.');
        }

        yield from $this->primary->cursor($query, $bindings, false, $fetchUsing);
    }

    public function statement($query, $bindings = []): bool
    {
        return $this->tenant->run($this->scope,
            static fn (Connection $primary): bool => $primary->statement($query, $bindings));
    }

    public function affectingStatement($query, $bindings = []): int
    {
        return $this->tenant->run($this->scope,
            static fn (Connection $primary): int => $primary->affectingStatement($query, $bindings));
    }
}
