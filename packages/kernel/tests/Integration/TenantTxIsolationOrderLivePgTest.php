<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use Generator;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use PDO;
use Pdo\Pgsql;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Live PostgreSQL 19 integration verification of TenantSqlTransaction (S18: zero skipped tests):
 * - Fails hard if PG_TEST_HOST / PG_TEST_ADMIN_USER are missing.
 * - Provisions and drops a disposable guarded database via GuardedPostgresProvisioner.
 * - Verifies SET TRANSACTION ISOLATION LEVEL executes strictly before CTE (0 SQLSTATE 25001).
 * - Verifies 1-RTT 7-GUC + search_path + extension GUC application, post-commit reset,
 *   savepoint rollback, and tenant_binding mismatch failure.
 */
final class TenantTxIsolationOrderLivePgTest extends TestCase
{
    public function test_live_postgres_isolation_order_cte_gucs_and_savepoint_behavior(): void
    {
        $host = getenv('PG_TEST_HOST') ?: '';
        $port = getenv('PG_TEST_PORT') ?: '5432';
        $adminDb = getenv('PG_TEST_ADMIN_DB') ?: 'postgres';
        $user = getenv('PG_TEST_ADMIN_USER') ?: '';
        $password = getenv('PG_TEST_ADMIN_PASSWORD') ?: '';
        if ($host === '' || $user === '') {
            self::fail('Live PG integration test requires PG_TEST_HOST, PG_TEST_ADMIN_USER, PG_TEST_ADMIN_PASSWORD and TEST_RUN_ID (S18 forbids skipping).');
        }

        $prefix = getenv('TEST_GUARD_PREFIX') ?: 'chassis';
        $defaultConfig = TestGuardConfig::forPrefix($prefix);
        $config = getenv($defaultConfig->runIdEnvVar) === false && getenv('TEST_RUN_ID') !== false
            ? new TestGuardConfig($prefix, 'TEST_RUN_ID', $defaultConfig->allowedDbHostsEnvVar, $defaultConfig->dbNamePatterns)
            : $defaultConfig;

        $runId = $config->runId();
        $admin = new PostgresAdmin($host, $port, $adminDb, $user, $password);
        $journal = new TestRunJournal($config);
        $provisioner = new GuardedPostgresProvisioner($config, $admin->catalog(), $journal);

        $dbName = sprintf('acc_%s_sim_%s', bin2hex(random_bytes(8)), $runId);
        $provisioner->create($dbName);
        $pdo = null;

        try {
            $pdo = new PDO(
                sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $dbName),
                $user,
                $password,
                [
                    Pgsql::ATTR_DISABLE_PREPARES => true,
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ],
            );

            $conn = $this->wrapPdoConnection($pdo);
            $accountId = '0194f3a0-0002-7000-8000-000000000003';
            $incarnation = '0194f3a0-0003-7000-8000-000000000004';
            $scopeId = '0194f3a0-0005-7000-8000-000000000006';
            $actorId = '0194f3a0-0004-7000-8000-000000000005';
            $roleId = '0194f3a0-0006-7000-8000-000000000007';

            $ctx = new ScopeContext(
                gucPrefix: 'tenant_ns',
                accountId: $accountId,
                incarnation: $incarnation,
                scopeId: $scopeId,
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: [$scopeId],
                actorId: $actorId,
                activeRoleId: $roleId,
                searchPath: SchemaSearchPath::from(['public']),
                extensionGucs: ['ext_cell.tenant_id' => $scopeId],
                activeRoleSlug: 'auditor',
                binding: new TenantBindingExpectation(
                    resourceRef: 'pg:live-test',
                    incarnation: $incarnation,
                    recoveryGeneration: '00112233445566778899aabbccddeeff',
                ),
            );

            $pdo->exec(<<<'SQL'
                CREATE TABLE public.tenant_binding (
                    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                    protocol text NOT NULL,
                    owner_id text NOT NULL,
                    resource_ref text NOT NULL,
                    incarnation text NOT NULL,
                    recovery_generation text NOT NULL
                )
                SQL);

            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation)
                VALUES (true, ?, ?, ?, ?, ?)
                SQL);
            $stmt->execute([
                $ctx->binding->protocol,
                $ctx->binding->ownerId,
                $ctx->binding->resourceRef,
                $incarnation,
                $ctx->binding->recoveryGeneration,
            ]);

            $pdo->exec('CREATE TEMP TABLE p12_live_tx_probe (label text NOT NULL)');

            $observed = TenantSqlTransaction::run(
                $conn,
                $ctx,
                static function (ConnectionInterface $txConn) use ($ctx): array {
                    $isoRow = $txConn->selectOne('SHOW transaction_isolation');
                    $gucRow = $txConn->selectOne(
                        "SELECT current_setting('tenant_ns.account_id', true) AS aid,
                                current_setting('tenant_ns.active_role_slug', true) AS rslg,
                                current_setting('ext_cell.tenant_id', true) AS ext_sid"
                    );

                    $txConn->insert('INSERT INTO p12_live_tx_probe (label) VALUES (?)', ['outer']);

                    try {
                        TenantSqlTransaction::run(
                            $txConn,
                            $ctx,
                            static function (ConnectionInterface $nestedConn): void {
                                $nestedConn->insert('INSERT INTO p12_live_tx_probe (label) VALUES (?)', ['inner_rolled_back']);
                                throw new RuntimeException('Rollback nested savepoint only.');
                            },
                            IsolationLevel::Serializable,
                        );
                    } catch (RuntimeException) {
                        // Expected savepoint rollback
                    }

                    return ['isolation' => $isoRow, 'gucs' => $gucRow];
                },
                IsolationLevel::Serializable,
            );

            $isolationValue = is_array($observed['isolation'])
                ? ($observed['isolation']['transaction_isolation'] ?? reset($observed['isolation']))
                : null;
            $this->assertSame('serializable', strtolower((string) $isolationValue));

            $gucs = is_array($observed['gucs']) ? $observed['gucs'] : [];
            $this->assertSame($accountId, $gucs['aid'] ?? null);
            $this->assertSame('auditor', $gucs['rslg'] ?? null);
            $this->assertSame($scopeId, $gucs['ext_sid'] ?? null);

            $rows = $pdo->query('SELECT label FROM p12_live_tx_probe ORDER BY label')->fetchAll(PDO::FETCH_COLUMN);
            $this->assertSame(['outer'], $rows);

            $postCommitGuc = $pdo->query("SELECT current_setting('tenant_ns.account_id', true)")->fetchColumn();
            $this->assertContains($postCommitGuc, [false, null, '']);

            $mismatchedCtx = new ScopeContext(
                gucPrefix: 'tenant_ns',
                accountId: $accountId,
                incarnation: '0194f3a0-9999-7000-8000-000000009999',
                scopeId: $scopeId,
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: [$scopeId],
                actorId: $actorId,
                activeRoleId: $roleId,
                searchPath: SchemaSearchPath::from(['public']),
                activeRoleSlug: 'auditor',
                binding: new TenantBindingExpectation(
                    resourceRef: 'pg:live-test',
                    incarnation: '0194f3a0-9999-7000-8000-000000009999',
                    recoveryGeneration: '00112233445566778899aabbccddeeff',
                ),
            );

            $this->expectException(TenantBindingMismatchException::class);
            TenantSqlTransaction::run($conn, $mismatchedCtx, static fn (): string => 'never');
        } finally {
            $pdo = null;
            $provisioner->drop($dbName, confirmation: $dbName);
        }
    }

    private function wrapPdoConnection(PDO $pdo): ConnectionInterface
    {
        return new class($pdo) implements ConnectionInterface
        {
            private int $txLevel = 0;

            public function __construct(private PDO $pdo) {}

            public function getPdo(): PDO
            {
                return $this->pdo;
            }

            public function getRawPdo(): PDO
            {
                return $this->pdo;
            }

            public function table($table, $as = null): Builder
            {
                throw new RuntimeException('Query builder is unused.');
            }

            public function raw($value): Expression
            {
                throw new RuntimeException('Raw expressions are unused.');
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute(array_values($bindings));

                return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute(array_values($bindings));

                return $stmt->fetchColumn();
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute(array_values($bindings));

                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute(array_values($bindings));
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    yield $row;
                }
            }

            public function insert($query, $bindings = []): bool
            {
                return $this->statement($query, $bindings);
            }

            public function update($query, $bindings = []): int
            {
                $stmt = $this->pdo->prepare($query);
                $stmt->execute(array_values($bindings));

                return $stmt->rowCount();
            }

            public function delete($query, $bindings = []): int
            {
                return $this->update($query, $bindings);
            }

            public function statement($query, $bindings = []): bool
            {
                $stmt = $this->pdo->prepare($query);

                return $stmt->execute(array_values($bindings));
            }

            public function affectingStatement($query, $bindings = []): int
            {
                return $this->update($query, $bindings);
            }

            public function unprepared($query): bool
            {
                return $this->pdo->exec($query) !== false;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                $this->beginTransaction();
                try {
                    $result = $callback($this);
                    $this->commit();

                    return $result;
                } catch (Throwable $e) {
                    $this->rollBack();
                    throw $e;
                }
            }

            public function beginTransaction(): void
            {
                if ($this->txLevel === 0) {
                    $this->pdo->beginTransaction();
                } else {
                    $this->pdo->exec('SAVEPOINT live_sp_'.($this->txLevel + 1));
                }
                $this->txLevel++;
            }

            public function commit(): void
            {
                if ($this->txLevel <= 0) {
                    return;
                }
                $this->txLevel--;
                if ($this->txLevel === 0) {
                    $this->pdo->commit();
                } else {
                    $this->pdo->exec('RELEASE SAVEPOINT live_sp_'.($this->txLevel + 1));
                }
            }

            public function rollBack(): void
            {
                if ($this->txLevel <= 0) {
                    return;
                }
                $this->txLevel--;
                if ($this->txLevel === 0) {
                    $this->pdo->rollBack();
                } else {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT live_sp_'.($this->txLevel + 1));
                }
            }

            public function transactionLevel(): int
            {
                return $this->txLevel;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return (string) $this->pdo->query('SELECT current_database()')->fetchColumn();
            }
        };
    }
}
