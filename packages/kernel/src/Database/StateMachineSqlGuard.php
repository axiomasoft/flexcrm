<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use WeakMap;

/**
 * Transaction-local guard token manager enforcing the single-write-path invariant
 * for state transitions across PHP execution and PostgreSQL SQL guards.
 */
final class StateMachineSqlGuard
{
    public const string DEFAULT_GUC_NAME = 'app.fsm_guard_token';

    /** @var WeakMap<object, list<array{entityType: string, token: string, gucName: string}>>|null */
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

        try {
            return $callback($token);
        } finally {
            $this->leave($db, $gucName);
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

            $stacks = self::connectionStacks();
            $stack = $stacks[$db] ?? [];
            $stack[] = ['entityType' => $entityType, 'token' => $token, 'gucName' => $gucName];
            $stacks[$db] = $stack;

            $db->selectOne(
                'SELECT pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token',
                [$gucName, $token],
                false,
            );

            return;
        }

        self::$localStack[] = ['entityType' => $entityType, 'token' => $token, 'gucName' => $gucName];
    }

    public function leave(?ConnectionInterface $db = null, string $gucName = self::DEFAULT_GUC_NAME): void
    {
        if ($db !== null) {
            $stacks = self::connectionStacks();
            $stack = $stacks[$db] ?? [];
            array_pop($stack);

            if ($stack === []) {
                unset($stacks[$db]);
                $restoreToken = '';
                $effectiveGuc = $gucName;
            } else {
                $stacks[$db] = $stack;
                $top = $stack[count($stack) - 1];
                $restoreToken = $top['token'];
                $effectiveGuc = $top['gucName'];
            }

            if ($db->transactionLevel() > 0) {
                $db->selectOne(
                    'SELECT pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS token',
                    [$effectiveGuc, $restoreToken],
                    false,
                );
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
        if ($this->isActive($db)) {
            return;
        }

        $sanitized = self::stripSqlStringLiterals($sql);
        $mutations = self::extractMutatedColumns($sanitized);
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
        $normalized = strtolower($table);
        $shortName = str_contains($normalized, '.') ? substr($normalized, (int) strrpos($normalized, '.') + 1) : $normalized;

        $columns = array_merge(
            $protectedTables['*'] ?? [],
            $protectedTables[$normalized] ?? [],
            $protectedTables[$shortName] ?? [],
        );

        return array_values(array_unique(array_map('strtolower', $columns)));
    }

    /**
     * @return list<array{table: string, columns: list<string>}>
     */
    private static function extractMutatedColumns(string $sql): array
    {
        $results = [];

        if (preg_match_all(
            '/\bUPDATE\s+(?:ONLY\s+)?([a-zA-Z_][a-zA-Z0-9_."]*)\s+(?:(?:AS\s+)?[a-zA-Z_][a-zA-Z0-9_]*\s+)?SET\s+(.+?)(?:\bFROM\b|\bWHERE\b|\bRETURNING\b|;|$)/is',
            $sql,
            $matches,
            PREG_SET_ORDER,
        ) !== false) {
            foreach ($matches as $match) {
                $table = str_replace('"', '', $match[1]);
                $cols = self::parseSetColumnTargets($match[2]);
                if ($cols !== []) {
                    $results[] = ['table' => $table, 'columns' => $cols];
                }
            }
        }

        if (preg_match_all(
            '/\bINSERT\s+INTO\s+([a-zA-Z_][a-zA-Z0-9_."]*).*?\bON\s+CONFLICT\b.*?\bDO\s+UPDATE\s+SET\s+(.+?)(?:\bWHERE\b|\bRETURNING\b|;|$)/is',
            $sql,
            $upsertMatches,
            PREG_SET_ORDER,
        ) !== false) {
            foreach ($upsertMatches as $match) {
                $table = str_replace('"', '', $match[1]);
                $cols = self::parseSetColumnTargets($match[2]);
                if ($cols !== []) {
                    $results[] = ['table' => $table, 'columns' => $cols];
                }
            }
        }

        return $results;
    }

    /**
     * @return list<string>
     */
    private static function parseSetColumnTargets(string $setClause): array
    {
        $columns = [];
        if (preg_match_all('/(?:^|,)\s*"?([a-zA-Z_][a-zA-Z0-9_]*)"?\s*=/m', $setClause, $colMatches) !== false) {
            foreach ($colMatches[1] as $col) {
                $columns[] = $col;
            }
        }

        return $columns;
    }

    private static function stripSqlStringLiterals(string $sql): string
    {
        return (string) preg_replace("/'(?:''|[^'])*'/", "''", $sql);
    }

    /**
     * @return WeakMap<object, list<array{entityType: string, token: string, gucName: string}>>
     */
    private static function connectionStacks(): WeakMap
    {
        if (self::$connectionStacks === null) {
            self::$connectionStacks = new WeakMap;
        }

        return self::$connectionStacks;
    }
}
