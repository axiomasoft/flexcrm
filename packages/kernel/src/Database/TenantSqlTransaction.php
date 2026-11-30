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
     *     backendPid: ?int,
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

        if ($db->transactionLevel() > 0) {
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

            if (! $readOnly && $activeFrame['readOnly']) {
                throw new TenantContextSwitchException(
                    'Cannot escalate a read-only TenantSqlTransaction inside a savepoint.'
                );
            }

            self::assertConnectionIntact($db, $activeFrame, $backendPidProbe, queryPidWhenPgsql: true);

            $db->beginTransaction();
            $activeFrame['depth']++;
            $frames[$db] = $activeFrame;

            try {
                $result = $fn($db);
                self::assertConnectionIntact($db, $frames[$db] ?? $activeFrame, $backendPidProbe);
                $db->commit();

                return $result;
            } catch (Throwable $e) {
                if ($e instanceof TenantConnectionLostException && isset($frames[$db])) {
                    $frames[$db] = [...$frames[$db], 'poisoned' => true];
                }
                self::safeRollBack($db);
                throw $e;
            } finally {
                if (isset($frames[$db])) {
                    $current = $frames[$db];
                    $current['depth'] = max(1, $current['depth'] - 1);
                    $frames[$db] = $current;
                }
            }
        }

        if (isset($frames[$db])) {
            unset($frames[$db]);
        }

        $db->beginTransaction();
        $initialPdoId = self::extractPdoObjectId($db);

        try {
            // CRITICAL FM-09 ORDER: SET TRANSACTION ISOLATION LEVEL must execute strictly first after BEGIN.
            if ($isolation !== null || $readOnly) {
                $effectiveIsolation = $isolation ?? IsolationLevel::RepeatableRead;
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
            $frames[$db] = [
                'context' => $ctx,
                'isolation' => $isolation,
                'readOnly' => $readOnly,
                'pdoId' => $currentPdoId ?? $initialPdoId,
                'backendPid' => $backendPid,
                'depth' => 1,
                'poisoned' => false,
            ];

            $result = $fn($db);

            self::assertConnectionIntact($db, $frames[$db], $backendPidProbe);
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
        $frame = self::frames()[$db] ?? null;
        if ($frame === null) {
            throw new TenantConnectionLostException('No active TenantSqlTransaction frame found for backend verification.');
        }

        self::assertConnectionIntact($db, $frame, null, queryPidWhenPgsql: true);
    }

    /**
     * Builds the single-roundtrip CTE SQL and ordered parameter bindings.
     *
     * @return array{sql: string, bindings: list<?string>}
     */
    public static function buildContextCte(ScopeContext $ctx): array
    {
        $bindings = [];

        if (! $ctx->verifyBinding) {
            $bindingCte = "WITH binding AS (\n    SELECT true AS binding_ok\n)";
        } elseif ($ctx->binding !== null) {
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
        } else {
            $bindings[] = $ctx->incarnation;
            $bindingCte = <<<'SQL'
                WITH binding AS (
                    SELECT true AS binding_ok
                      FROM public.tenant_binding b
                     WHERE b.singleton = true
                       AND b.incarnation = CAST(? AS text)
                )
                SQL;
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
                'CASE WHEN CAST(? AS text) IS NOT NULL THEN pg_catalog.set_config(CAST(? AS text), CAST(? AS text), true) END AS ext_%d',
                $extIdx++,
            );
            $bindings[] = $value;
            $bindings[] = $key;
            $bindings[] = $value;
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
                   ctx.sp, ctx.aid, ctx.uid, ctx.sid, ctx.mode, ctx.vids, ctx.rid, ctx.rslg
              FROM ctx
            SQL;

        return ['sql' => $sql, 'bindings' => $bindings];
    }

    /**
     * @param  array{
     *     context: ScopeContext,
     *     isolation: ?IsolationLevel,
     *     readOnly: bool,
     *     pdoId: ?int,
     *     backendPid: ?int,
     *     depth: int,
     *     poisoned: bool,
     * }  $frame
     * @param  (callable(ConnectionInterface): ?int)|null  $backendPidProbe
     */
    private static function assertConnectionIntact(
        ConnectionInterface $db,
        array $frame,
        ?callable $backendPidProbe,
        bool $queryPidWhenPgsql = false,
    ): void {
        $currentPdoId = self::extractPdoObjectId($db);
        if ($frame['pdoId'] !== null && ($currentPdoId === null || $currentPdoId !== $frame['pdoId'])) {
            throw new TenantConnectionLostException('Mid-transaction PDO object drift detected.');
        }

        $pdo = self::extractPdo($db);
        if ($pdo instanceof PDO && $db->transactionLevel() > 0 && ! $pdo->inTransaction()) {
            throw new TenantConnectionLostException('Underlying PDO connection is no longer in an open transaction.');
        }

        if ($frame['backendPid'] !== null) {
            $currentPid = null;
            if ($backendPidProbe !== null) {
                $currentPid = $backendPidProbe($db);
            } elseif ($queryPidWhenPgsql && $pdo instanceof PDO && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $pidRow = $db->selectOne('SELECT pg_catalog.pg_backend_pid() AS backend_pid', [], false);
                $currentPid = self::extractBackendPid($pidRow);
            }

            if ($currentPid !== null && $currentPid !== $frame['backendPid']) {
                throw new TenantConnectionLostException(sprintf(
                    'PostgreSQL backend PID drifted mid-transaction (expected %d, got %d).',
                    $frame['backendPid'],
                    $currentPid,
                ));
            }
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

    private static function safeRollBack(ConnectionInterface $db): void
    {
        try {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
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
     *     backendPid: ?int,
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
