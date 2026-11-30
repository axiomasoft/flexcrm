<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tenancy;

use Closure;
use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantConnectionLostException;
use FlexChassis\Kernel\Database\TenantContextSwitchException;
use Illuminate\Database\Connection;
use PDO;
use Throwable;

final class TenantTransactionRunner
{
    private ?Connection $connection = null;
    private ?PDO $pdo = null;
    private ?object $frame = null;
    private ?IsolationLevel $isolation = null;
    private int $depth = 0;
    private bool $poisoned = false;

    /**
     * @template TContext
     * @template TResult
     * @param Closure(PDO): TContext $initialize
     * @param Closure(TContext): TResult $work
     * @param Closure(): TResult $nested
     * @return TResult
     */
    public function run(
        Connection $connection,
        object $frame,
        ?IsolationLevel $isolation,
        Closure $initialize,
        Closure $work,
        Closure $nested,
    ): mixed {
        if ($this->depth !== 0) {
            if ($this->connection !== $connection || $this->frame !== $frame
                || ($isolation !== null && $this->isolation !== $isolation)) {
                throw new TenantContextSwitchException('Cannot switch connection, scope, or isolation inside a tenant transaction.');
            }
            $this->assertIntact();

            return $this->transact($connection, $nested);
        }
        if ($connection->transactionLevel() !== 0) {
            throw new TenantContextSwitchException('Cannot enter an unmanaged database transaction.');
        }

        // Open and admit the PDO before BEGIN. Root initialization cannot reconnect through Laravel.
        $pdo = $connection->getPdo();
        if ($pdo->inTransaction()) {
            throw new TenantContextSwitchException('Cannot enter an unmanaged PDO transaction.');
        }
        $this->pdo = $pdo;
        $this->connection = $connection;
        $this->frame = $frame;
        $this->isolation = $isolation;
        try {
            return $this->transact($connection, function () use ($pdo, $isolation, $initialize, $work): mixed {
                if ($isolation !== null && $pdo->exec($isolation->statement()) === false) {
                    throw new TenantConnectionLostException('Could not set transaction isolation.');
                }

                $context = $initialize($pdo);
                $this->assertIntact();

                return $work($context);
            });
        } finally {
            $this->pdo = $this->connection = $this->frame = $this->isolation = null;
            $this->poisoned = false;
        }
    }

    private function transact(Connection $connection, Closure $work): mixed
    {
        $this->depth++;
        try {
            $connection->beginTransaction();
            $this->assertIntact();
            $result = $work();
            $this->assertIntact();
            $connection->commit();

            return $result;
        } catch (Throwable $failure) {
            try {
                if ($connection->transactionLevel() >= $this->depth && $connection->getRawPdo() === $this->pdo) {
                    $connection->rollBack($this->depth - 1);
                    if ($connection->transactionLevel() !== $this->depth - 1) {
                        $this->poisoned = true;
                    }
                } elseif ($connection->getRawPdo() !== $this->pdo && $this->pdo?->inTransaction()) {
                    $this->pdo->rollBack();
                }
            } catch (Throwable) {
                $this->poisoned = true;
            }

            throw $failure;
        } finally {
            $this->depth--;
        }
    }

    private function assertIntact(): void
    {
        if ($this->poisoned || $this->connection?->getRawPdo() !== $this->pdo
            || $this->connection?->transactionLevel() !== $this->depth || !$this->pdo?->inTransaction()) {
            $this->poisoned = true;
            throw new TenantConnectionLostException('The tenant transaction connection or savepoint changed.');
        }
    }
}
