<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Throwable;
use WeakMap;

/**
 * Transaction-local guard token manager enforcing the single-write-path invariant
 * for state transitions across PHP execution and PostgreSQL SQL guards.
 */
final class StateMachineSqlGuard
{
    public const string DEFAULT_GUC_NAME = 'app.fsm_guard_token';

    /** @var WeakMap<object, list<array{entityType: string, token: string, gucName: string, previousToken: string}>>|null */
    private static ?WeakMap $connectionStacks = null;

    /** @var list<array{entityType: string, token: string, gucName: string}> */
    private static array $localStack = [];

    /**
     * @template TReturn
     *
     * @param  callable(string): TReturn  $callback
     * @return TReturn
     */
    public function runGuarded(
        string $entityType,
        callable $callback,
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
    ): mixed {
        $token = bin2hex(random_bytes(16));
        $this->enter($entityType, $token, $db, $gucName);

        $failed = false;
        try {
            return $callback($token);
        } catch (Throwable $e) {
            $failed = true;
            throw $e;
        } finally {
            $this->leave($db, $gucName, $failed);
        }
    }

    public function enter(
        string $entityType,
        string $token,
        ?ConnectionInterface $db = null,
        string $gucName = self::DEFAULT_GUC_NAME,
    ): void {
        if ($entityType === '' || $token === '' || $gucName === '') {
            throw new DirectStateMutationException('StateMachineSqlGuard requires non-empty entityType, token, and gucName.');
        }

        if ($db !== null) {
            if ($db->transactionLevel() <= 0) {
                throw new DirectStateMutationException('Database-backed state transition must execute inside an active transaction.');
            }

            $row = $db->selectOne(
                <<<'SQL'
                    WITH previous AS MATERIALIZED (
                        SELECT pg_catalog.current_setting(CAST(? AS text), true) AS token
                    )
                    SELECT previous.token AS previous_token,
                           pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token
                      FROM previous
                    SQL,
                [$gucName, $gucName, $token],
                false,
            );

            $stacks = self::connectionStacks();
            $stack = $stacks[$db] ?? [];
            $stack[] = [
                'entityType' => $entityType,
                'token' => $token,
                'gucName' => $gucName,
                'previousToken' => (string) (((array) $row)['previous_token'] ?? ''),
            ];
            $stacks[$db] = $stack;

            return;
        }

        self::$localStack[] = ['entityType' => $entityType, 'token' => $token, 'gucName' => $gucName];
    }

    public function leave(?ConnectionInterface $db = null, string $gucName = self::DEFAULT_GUC_NAME, bool $unwinding = false): void
    {
        if ($db !== null) {
            $stacks = self::connectionStacks();
            $stack = $stacks[$db] ?? [];
            $frame = array_pop($stack);
            if ($frame === null) {
                return;
            }

            if ($stack === []) {
                unset($stacks[$db]);
            } else {
                $stacks[$db] = $stack;
            }

            if ($db->transactionLevel() > 0) {
                try {
                    $db->selectOne(
                        'SELECT pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token',
                        [$frame['gucName'], $frame['previousToken']],
                        false,
                    );
                } catch (Throwable $e) {
                    if (! $unwinding && ! self::isAbortedTransactionError($e)) {
                        throw $e;
                    }
                }
            }

            return;
        }

        array_pop(self::$localStack);
    }

    public function isActive(?ConnectionInterface $db = null): bool
    {
        return $this->currentToken($db) !== null;
    }

    public function currentToken(?ConnectionInterface $db = null): ?string
    {
        if ($db !== null) {
            $stack = self::connectionStacks()[$db] ?? [];

            return $stack === [] ? null : $stack[count($stack) - 1]['token'];
        }

        return self::$localStack === [] ? null : self::$localStack[count(self::$localStack) - 1]['token'];
    }

    /**
     * Register the guard before queries run on a Laravel connection with protected tables.
     *
     * @param  array<string, list<string>>  $protectedTables
     */
    public function protectConnection(Connection $db, array $protectedTables): void
    {
        $db->beforeExecuting(function (string $sql, array $bindings, Connection $connection) use ($protectedTables): void {
            $this->assertQueryAllowed($sql, $connection, $protectedTables);
        });
    }

    /**
     * Rejects direct SQL mutations against protected state columns outside StateMachine::fire().
     *
     * @param  array<string, list<string>>  $protectedTables  Map of table (or '*' wildcard) => protected state column names.
     *
     * @throws DirectStateMutationException
     */
    public function assertQueryAllowed(
        string $sql,
        ?ConnectionInterface $db = null,
        array $protectedTables = ['*' => ['status', 'stage_id', 'state']],
    ): void {
        if (($db === null || $db->transactionLevel() > 0) && $this->isActive($db)) {
            return;
        }

        $mutations = SqlMutationColumns::columns($sql);
        if ($mutations === []) {
            return;
        }

        foreach ($mutations as ['table' => $table, 'columns' => $columns]) {
            $protectedCols = $this->resolveProtectedColumns($table, $protectedTables);
            foreach ($columns as $column) {
                if (in_array(strtolower($column), $protectedCols, true)) {
                    throw new DirectStateMutationException(sprintf(
                        'Direct SQL mutation of protected state column "%s.%s" outside StateMachine::fire() is forbidden.',
                        $table,
                        $column,
                    ));
                }
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $protectedTables
     * @return list<string>
     */
    private function resolveProtectedColumns(string $table, array $protectedTables): array
    {
        $parts = array_map(
            static fn (string $part): string => strtolower(SqlMutationColumns::unquoteIdentifier($part)),
            explode('.', $table),
        );
        $normalized = implode('.', $parts);
        $shortName = $parts[array_key_last($parts)] ?? $normalized;

        $columns = array_merge(
            $protectedTables['*'] ?? [],
            $protectedTables[$normalized] ?? [],
            $protectedTables[$shortName] ?? [],
        );

        return array_values(array_unique(array_map('strtolower', $columns)));
    }

    private static function isAbortedTransactionError(Throwable $e): bool
    {
        $code = (string) $e->getCode();
        if ($code === '25P02') {
            return true;
        }

        return str_contains($e->getMessage(), '25P02');
    }

    /**
     * @return WeakMap<object, list<array{entityType: string, token: string, gucName: string, previousToken: string}>>
     */
    private static function connectionStacks(): WeakMap
    {
        if (self::$connectionStacks === null) {
            self::$connectionStacks = new WeakMap;
        }

        return self::$connectionStacks;
    }
}
