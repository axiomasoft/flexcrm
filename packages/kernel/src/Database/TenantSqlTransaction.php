<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\ConnectionInterface;
use PDO;
use Throwable;
use WeakMap;

/**
 * Single-roundtrip tenant SQL transaction runner enforcing:
 * 1) Strict SET TRANSACTION ISOLATION LEVEL statement ordering before any SELECT/set_config.
 * 2) Atomic 1-RTT CTE verifying singleton binding and setting search_path + all 7 scoped GUCs + extensions.
 * 3) PG savepoint reuse for identical nested ScopeContext and fail-closed switch rejection.
 * 4) Mid-transaction PDO reconnect and backend PID drift detection.
 */
final class TenantSqlTransaction
{
    /**
     * @var WeakMap<object, array{
     *     context: ScopeContext,
     *     isolation: ?IsolationLevel,
     *     readOnly: bool,
     *     pdoId: ?int,
     *     backendPid: int,
     *     depth: int,
     *     poisoned: bool,
     * }>|null
     */
    private static ?WeakMap $frames = null;

    /**
     * @template TReturn
     *
     * @param  callable(ConnectionInterface): TReturn  $fn
     * @param  (callable(ConnectionInterface): ?int)|null  $backendPidProbe
     * @return TReturn
     */
    public static function run(
        ConnectionInterface $db,
        ScopeContext $ctx,
        callable $fn,
        ?IsolationLevel $isolation = null,
        bool $readOnly = false,
        ?callable $backendPidProbe = null,
    ): mixed {
        $frames = self::frames();

        if ($db->transactionLevel() > 0 || isset($frames[$db])) {
            $activeFrame = $frames[$db] ?? null;
            if ($activeFrame === null) {
                throw new TenantContextSwitchException(
                    'Cannot enter TenantSqlTransaction inside an unmanaged open database transaction.'
                );
            }

            if ($activeFrame['poisoned']) {
                throw new TenantConnectionLostException(
                    'Cannot reuse a TenantSqlTransaction connection whose underlying transport drifted.'
                );
            }

            if (! $activeFrame['context']->matchesTransactionIdentity($ctx)) {
                throw new TenantContextSwitchException(
                    'Cannot switch tenant, scope, or active role inside an open TenantSqlTransaction.'
                );
            }

            if ($isolation !== null && $isolation !== $activeFrame['isolation']) {
                throw new TenantContextSwitchException(
                    'Cannot change transaction isolation level inside a nested TenantSqlTransaction.'
                );
            }

            if ($readOnly !== $activeFrame['readOnly']) {
                throw new TenantContextSwitchException(
                    'Cannot change the read-only mode inside a nested TenantSqlTransaction.'
                );
            }

            self::assertConnectionIntact($db, $backendPidProbe);

            $db->beginTransaction();
            $activeFrame['depth']++;
            $frames[$db] = $activeFrame;

            try {
                $result = $fn($db);
                self::assertConnectionIntact($db, $backendPidProbe);
                $db->commit();

                return $result;
            } catch (Throwable $e) {
                if ($e instanceof TenantConnectionLostException && isset($frames[$db])) {
                    $frames[$db] = [...$frames[$db], 'poisoned' => true];
                }
                self::safeRollBack($db, $activeFrame['depth'] - 1);
                throw $e;
            } finally {
                if (isset($frames[$db])) {
                    $current = $frames[$db];
                    $current['depth'] = max(1, $current['depth'] - 1);
                    $frames[$db] = $current;
                }
            }
        }

        $db->beginTransaction();

        try {
            $initialPdoId = self::extractPdoObjectId($db);
            $effectiveIsolation = $isolation ?? ($readOnly ? IsolationLevel::RepeatableRead : null);
            // CRITICAL FM-09 ORDER: SET TRANSACTION ISOLATION LEVEL must execute strictly first after BEGIN.
            if ($effectiveIsolation !== null) {
                $db->statement($effectiveIsolation->statement($readOnly));
            }

            ['sql' => $cteSql, 'bindings' => $bindings] = self::buildContextCte($ctx);
            $row = $db->selectOne($cteSql, $bindings, false);

            if (! self::isBindingOk($row)) {
                throw new TenantBindingMismatchException(sprintf(
                    'Tenant binding verification failed for account "%s" and incarnation "%s".',
                    $ctx->accountId,
                    $ctx->incarnation,
                ));
            }

            $currentPdoId = self::extractPdoObjectId($db);
            if ($initialPdoId !== null && $currentPdoId !== $initialPdoId) {
                throw new TenantConnectionLostException(
                    'Database PDO instance drifted during TenantSqlTransaction initialization.'
                );
            }

            $backendPid = self::extractBackendPid($row);
            if ($backendPid === null || $backendPid < 1) {
                throw new TenantConnectionLostException('Could not identify the PostgreSQL backend during transaction initialization.');
            }

            $frames[$db] = [
                'context' => $ctx,
                'isolation' => $effectiveIsolation,
                'readOnly' => $readOnly,
                'pdoId' => $currentPdoId ?? $initialPdoId,
                'backendPid' => $backendPid,
                'depth' => 1,
                'poisoned' => false,
            ];

            $result = $fn($db);

            self::assertConnectionIntact($db, $backendPidProbe);
            $db->commit();

            return $result;
        } catch (Throwable $e) {
            if ($e instanceof TenantConnectionLostException && isset($frames[$db])) {
                $frames[$db] = [...$frames[$db], 'poisoned' => true];
            }
            self::safeRollBack($db);
            throw $e;
        } finally {
            unset($frames[$db]);
        }
    }

    /**
     * Executes a read-only TenantSqlTransaction (SET TRANSACTION ISOLATION LEVEL ..., READ ONLY first).
     *
     * @template TReturn
     *
     * @param  callable(ConnectionInterface): TReturn  $fn
     * @param  (callable(ConnectionInterface): ?int)|null  $backendPidProbe
     * @return TReturn
     */
    public static function readOnly(
        ConnectionInterface $db,
        ScopeContext $ctx,
        callable $fn,
        IsolationLevel $isolation = IsolationLevel::RepeatableRead,
        ?callable $backendPidProbe = null,
    ): mixed {
        return self::run($db, $ctx, $fn, $isolation, true, $backendPidProbe);
    }

    /**
     * Explicitly verifies that the active transaction connection has not reconnected or changed PG backend PID.
     *
     * @throws TenantConnectionLostException
     */
    public static function assertSameBackend(ConnectionInterface $db): void
    {
        self::assertConnectionIntact($db);
    }

    /**
     * Builds the single-roundtrip CTE SQL and ordered parameter bindings.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    public static function buildContextCte(ScopeContext $ctx): array
    {
        $bindings = [];

        if ($ctx->binding !== null) {
            $recoveryClause = '';
            $bindings[] = $ctx->binding->protocol;
            $bindings[] = $ctx->binding->ownerId;
            $bindings[] = $ctx->binding->resourceRef;
            $bindings[] = $ctx->binding->incarnation;
            if ($ctx->binding->recoveryGeneration !== null) {
                $recoveryClause = "\n       AND b.recovery_generation = CAST(? AS text)";
                $bindings[] = $ctx->binding->recoveryGeneration;
            }

            $bindingCte = <<<SQL
                WITH binding AS (
                    SELECT true AS binding_ok
                      FROM public.tenant_binding b
                     WHERE b.singleton = true
                       AND b.protocol = CAST(? AS text)
                       AND b.owner_id = CAST(? AS text)
                       AND b.resource_ref = CAST(? AS text)
                       AND b.incarnation = CAST(? AS text){$recoveryClause}
                )
                SQL;
        } elseif ($ctx->verifyBinding) {
            $bindings[] = $ctx->incarnation;
            $bindingCte = <<<'SQL'
                WITH binding AS (
                    SELECT true AS binding_ok
                      FROM public.tenant_binding b
                     WHERE b.singleton = true
                       AND b.incarnation = CAST(? AS text)
                )
                SQL;
        } else {
            $bindingCte = "WITH binding AS (\n    SELECT true AS binding_ok\n)";
        }

        $gucNames = $ctx->gucNames();
        $ctxSelects = [
            "pg_catalog.set_config('search_path', CAST(? AS text), true) AS sp",
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS aid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS uid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS sid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS mode',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS vids',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS rid',
            'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS rslg',
        ];

        $bindings[] = $ctx->searchPath->toSetConfigValue();
        $bindings[] = $gucNames['account_id'];
        $bindings[] = $ctx->accountId;
        $bindings[] = $gucNames['actor_id'];
        $bindings[] = $ctx->actorId ?? '';
        $bindings[] = $gucNames['scope_id'];
        $bindings[] = $ctx->scopeId ?? '';
        $bindings[] = $gucNames['scope_mode'];
        $bindings[] = $ctx->scopeMode->value;
        $bindings[] = $gucNames['visible_scope_ids'];
        $bindings[] = $ctx->visibleScopeIdsPgArrayLiteral();
        $bindings[] = $gucNames['active_role_id'];
        $bindings[] = $ctx->activeRoleId ?? '';
        $bindings[] = $gucNames['active_role_slug'];
        $bindings[] = $ctx->activeRoleSlug ?? '';

        if ($ctx->statementTimeoutMs !== null) {
            $ctxSelects[] = "pg_catalog.set_config('statement_timeout', CAST(? AS text), true) AS stmt_to";
            $bindings[] = (string) $ctx->statementTimeoutMs;
        }

        $extIdx = 0;
        foreach ($ctx->extensionGucs as $key => $value) {
            $ctxSelects[] = sprintf(
                'pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) AS ext_%d',
                $extIdx++,
            );
            $bindings[] = $key;
            // An empty local value masks any session value for an absent extension.
            $bindings[] = $value ?? '';
        }

        $ctxBody = implode(",\n        ", $ctxSelects);

        $sql = <<<SQL
            {$bindingCte},
            ctx AS (
                SELECT
                    {$ctxBody}
            )
            SELECT COALESCE((SELECT binding_ok FROM binding), false) AS binding_ok,
                   pg_catalog.pg_backend_pid() AS backend_pid,
                   ctx.*
              FROM ctx
            SQL;

        return ['sql' => $sql, 'bindings' => $bindings];
    }

    /**
     * @param  (callable(ConnectionInterface): ?int)|null  $backendPidProbe
     */
    private static function assertConnectionIntact(
        ConnectionInterface $db,
        ?callable $backendPidProbe = null,
    ): void {
        $frames = self::frames();
        $frame = $frames[$db] ?? null;
        if ($frame === null || $frame['poisoned']) {
            throw new TenantConnectionLostException('No intact TenantSqlTransaction frame found for backend verification.');
        }

        try {
            $pdo = self::extractPdo($db);
            if ($frame['pdoId'] !== null && ($pdo === null || spl_object_id($pdo) !== $frame['pdoId'])) {
                throw new TenantConnectionLostException('Mid-transaction PDO object drift detected.');
            }

            if ($db->transactionLevel() !== $frame['depth'] || ($pdo !== null && ! $pdo->inTransaction())) {
                throw new TenantConnectionLostException('Underlying connection is no longer at the expected transaction level.');
            }

            $currentPid = $backendPidProbe !== null
                ? $backendPidProbe($db)
                : self::extractBackendPid($db->selectOne('SELECT pg_catalog.pg_backend_pid() AS backend_pid', [], false));

            if ($currentPid === null) {
                throw new TenantConnectionLostException('Could not verify the active PostgreSQL backend PID.');
            }
            if ($currentPid !== $frame['backendPid']) {
                throw new TenantConnectionLostException(sprintf(
                    'PostgreSQL backend PID drifted mid-transaction (expected %d, got %d).',
                    $frame['backendPid'],
                    $currentPid,
                ));
            }
            if (self::extractPdo($db) !== $pdo || $db->transactionLevel() !== $frame['depth']
                || ($pdo !== null && ! $pdo->inTransaction())) {
                throw new TenantConnectionLostException('Database connection drifted during backend PID verification.');
            }
        } catch (Throwable $e) {
            $frames[$db] = [...$frame, 'poisoned' => true];
            if ($e instanceof TenantConnectionLostException) {
                throw $e;
            }

            throw new TenantConnectionLostException('Failed to verify the active tenant transaction connection.', 0, $e);
        }
    }

    private static function extractPdo(ConnectionInterface $db): ?PDO
    {
        if (method_exists($db, 'getRawPdo')) {
            $raw = $db->getRawPdo();

            return $raw instanceof PDO ? $raw : null;
        }

        if (method_exists($db, 'getPdo')) {
            $pdo = $db->getPdo();

            return $pdo instanceof PDO ? $pdo : null;
        }

        return null;
    }

    private static function extractPdoObjectId(ConnectionInterface $db): ?int
    {
        $pdo = self::extractPdo($db);

        return $pdo !== null ? spl_object_id($pdo) : null;
    }

    private static function isBindingOk(mixed $row): bool
    {
        $value = match (true) {
            is_array($row) => $row['binding_ok'] ?? null,
            is_object($row) => $row->binding_ok ?? null,
            default => null,
        };

        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private static function extractBackendPid(mixed $row): ?int
    {
        $value = match (true) {
            is_array($row) => $row['backend_pid'] ?? null,
            is_object($row) => $row->backend_pid ?? null,
            default => null,
        };

        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private static function safeRollBack(ConnectionInterface $db, int $targetLevel = 0): void
    {
        try {
            $level = $db->transactionLevel();
            while ($level > $targetLevel) {
                $db->rollBack();
                $remainingLevel = $db->transactionLevel();
                if ($remainingLevel >= $level) {
                    break;
                }
                $level = $remainingLevel;
            }
        } catch (Throwable) {
            // Preserve the original failure when connection rollback itself fails after transport loss.
        }
    }

    /**
     * @return WeakMap<object, array{
     *     context: ScopeContext,
     *     isolation: ?IsolationLevel,
     *     readOnly: bool,
     *     pdoId: ?int,
     *     backendPid: int,
     *     depth: int,
     *     poisoned: bool,
     * }>
     */
    private static function frames(): WeakMap
    {
        if (self::$frames === null) {
            self::$frames = new WeakMap;
        }

        return self::$frames;
    }
}
