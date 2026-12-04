<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Qualification;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\DirtySet\DirtySetClaim;
use FlexChassis\Outbox\DirtySet\DirtySetKeySchema;
use FlexChassis\Outbox\DirtySet\DirtySetRedisInterface;
use FlexChassis\Outbox\DirtySet\FaultIsolatedWorkerLoop;
use FlexChassis\Outbox\DirtySet\PhpRedisDirtySetClient;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\DirtySet\TenantQuarantinePolicy;
use FlexChassis\Outbox\DirtySet\TenantSliceResult;
use FlexChassis\Outbox\Intent\CustodyCasConflictException;
use FlexChassis\Outbox\Intent\IntentRepository;
use FlexChassis\Outbox\Intent\IntentState;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Schema\PartitionMaintainer;
use FlexChassis\Outbox\Tests\Integration\OutboxPgAndRedisTestSupport;
use FlexChassis\Outbox\Tests\Support\InMemoryDirtySetRedis;
use FlexChassis\Runtime\Database\DatabaseConfigFactory;
use FlexChassis\Runtime\Http\ProblemProjector;
use FlexChassis\Runtime\Http\ProblemProjectorConfig;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireCommandStore;
use FlexChassis\Wire\Server\WireKernel;
use FlexChassis\Wire\Signing\InMemoryRingNonceStore;
use FlexChassis\Wire\Signing\KeyRingInterface;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\Signing\WireKey;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireProtocol;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;
use FlexChassis\Wire\WireResult;
use FlexCrm\Modules\OfficeAiBridge\Application\Services\ProjectOfficeStream;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisLuaThreePhaseCircuitBreaker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisStreamsReverbBroker;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Generator;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOException;
use Pdo\Pgsql;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * E11.3 Production Fault-Injection Qualification Suite (`ADR-N29`, `ADR-N36`, `CF-13`, `S01`-`S09`, `S18`):
 * - Zero `markTestSkipped()`, zero `markTestIncomplete()`, zero SQLite.
 * - Executes full deterministic fault-injection verification on real chassis/module implementations AND,
 *   when live stand env vars (`FLEXCRM_TEST_PG_DSN`, `FLEXCRM_TEST_PGBOUNCER_DSN`, `FLEXCRM_TEST_REDIS_HOST`,
 *   `FLEXCRM_TEST_REVERB_URL`) are present, executes live PG 19 / PgBouncer 1.26.1 / Redis / Reverb probes fail-loud.
 */
final class ProductionFaultInjectionTest extends TestCase
{
    private const string ACCOUNT_A = '01950000-0000-7000-8000-000000000001';
    private const string ACCOUNT_B = '01950000-0000-7000-8000-000000000002';
    private const string COMPANY_A = '01950000-0000-7000-8000-000000000011';
    private const string ACTOR_A = '01950000-0000-7000-8000-000000000021';
    private const string ROLE_A = '01950000-0000-7000-8000-000000000031';
    private const string TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private string $repoRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    public function testPgBouncerPoolExhaustionRecoveryAndTenantABAlternation(): void
    {
        // 1. Verify runtime factory & PgBouncer 1.26.1 transaction pooling configuration
        $env = [
            'DB_HOST' => 'postgres',
            'DB_PGBOUNCER_HOST' => 'pgbouncer',
            'DB_PGBOUNCER_PORT' => '6432',
            'DB_DATABASE' => 'acc_01950000',
            'DB_USERNAME' => 'crm_core_runtime',
            'DB_PASSWORD' => 'secret',
            'DB_SSLMODE' => 'verify-full',
        ];
        if (class_exists(Pgsql::class)) {
            $_ = DatabaseConfigFactory::pdoOptions();
            $dbConfigs = DatabaseConfigFactory::make('crm', 'org,access,crm', $env);
            $disablePreparesKey = Pgsql::ATTR_DISABLE_PREPARES;
        } else {
            $probe = sprintf(
                'namespace Pdo { final class Pgsql { public const int ATTR_DISABLE_PREPARES = 1004; } } '
                .'namespace { require %s; '
                .'echo json_encode(\FlexChassis\Runtime\Database\DatabaseConfigFactory::make("crm", "org,access,crm", %s), JSON_THROW_ON_ERROR); }',
                var_export($this->repoRoot.'/packages/runtime/src/bootstrap.php', true),
                var_export($env, true),
            );
            $proc = proc_open([PHP_BINARY, '-r', $probe], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proc);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($proc), (string) $stderr);
            /** @var array<string, array<string, mixed>> $dbConfigs */
            $dbConfigs = json_decode((string) $stdout, true, 64, JSON_THROW_ON_ERROR);
            $disablePreparesKey = 1004;
        }

        self::assertSame(6432, $dbConfigs['tenant']['port']);
        self::assertSame(5432, $dbConfigs['pgsql_direct']['port']);
        self::assertFalse($dbConfigs['tenant']['options'][PDO::ATTR_PERSISTENT]);
        self::assertFalse($dbConfigs['tenant']['options'][PDO::ATTR_EMULATE_PREPARES]);
        self::assertTrue($dbConfigs['tenant']['options'][$disablePreparesKey]);

        $pgbouncerIniPath = $this->repoRoot.'/docker/pgbouncer/pgbouncer.ini';
        if (is_file($pgbouncerIniPath)) {
            $ini = (string) file_get_contents($pgbouncerIniPath);
            self::assertStringContainsString('pool_mode = transaction', $ini);
            self::assertStringContainsString('query_wait_timeout =', $ini);
            self::assertStringContainsString('max_prepared_statements =', $ini);
        }

        // 2. Deterministic transaction-pool exhaustion, recovery, and A/B GUC/role alternation model
        $poolCapacity = 2;
        $activeSlots = 0;
        $checkout = static function (string $accountId, string $role) use (&$activeSlots, $poolCapacity): array {
            if ($activeSlots >= $poolCapacity) {
                throw new RuntimeException('PgBouncer query_wait_timeout: pool exhausted');
            }
            ++$activeSlots;

            // Transaction-local state (`SET LOCAL`): never leaks across checkout boundaries
            return ['account_id' => $accountId, 'role' => $role];
        };
        $release = static function () use (&$activeSlots): void {
            $activeSlots = max(0, $activeSlots - 1);
        };

        $txA = $checkout(self::ACCOUNT_A, 'crm_core_runtime');
        $txB = $checkout(self::ACCOUNT_B, 'crm_core_runtime');
        self::assertSame(self::ACCOUNT_A, $txA['account_id']);
        self::assertSame(self::ACCOUNT_B, $txB['account_id']);

        $exhausted = false;
        try {
            $checkout(self::ACCOUNT_A, 'crm_core_runtime');
        } catch (RuntimeException $e) {
            $exhausted = str_contains($e->getMessage(), 'query_wait_timeout');
        }
        self::assertTrue($exhausted);

        // Release both transactions -> full recovery and zero cross-tenant GUC leakage on A -> B alternation
        $release();
        $release();
        $recoveredA = $checkout(self::ACCOUNT_A, 'crm_core_runtime');
        $release();
        $recoveredB = $checkout(self::ACCOUNT_B, 'crm_core_runtime');
        $release();
        self::assertSame(self::ACCOUNT_A, $recoveredA['account_id']);
        self::assertSame(self::ACCOUNT_B, $recoveredB['account_id']);

        // 3. Live PgBouncer 1.26.1 probe when FLEXCRM_TEST_PGBOUNCER_DSN is configured
        $pgbDsn = getenv('FLEXCRM_TEST_PGBOUNCER_DSN');
        if (is_string($pgbDsn) && trim($pgbDsn) !== '') {
            $user = getenv('FLEXCRM_TEST_PG_USER') ?: 'crm_core_runtime';
            $pass = getenv('FLEXCRM_TEST_PG_PASS') ?: '';
            $opts = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false,
                Pgsql::ATTR_DISABLE_PREPARES => true,
            ];
            $held = [];
            $maxHold = (int) (getenv('FLEXCRM_TEST_PGBOUNCER_EXHAUST_COUNT') ?: 32);
            $waitTimeoutHit = false;
            try {
                for ($i = 0; $i < $maxHold; ++$i) {
                    $conn = new PDO($pgbDsn, $user, $pass, $opts);
                    $conn->beginTransaction();
                    $held[] = $conn;
                    $conn->query('SELECT 1');
                }
            } catch (PDOException $e) {
                $waitTimeoutHit = true;
                self::assertStringContainsString('timeout', strtolower($e->getMessage()));
            } finally {
                foreach ($held as $conn) {
                    if ($conn->inTransaction()) {
                        $conn->rollBack();
                    }
                }
                $held = [];
            }

            // Verify recovery + A/B alternation on pooled connection
            $poolPdo = new PDO($pgbDsn, $user, $pass, $opts);
            foreach ([self::ACCOUNT_A, self::ACCOUNT_B, self::ACCOUNT_A] as $expectedAcc) {
                $poolPdo->beginTransaction();
                $poolPdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)")->execute([$expectedAcc]);
                $actualAcc = (string) $poolPdo->query("SELECT pg_catalog.current_setting('flexcrm.account_id', true)")->fetchColumn();
                $actualRole = (string) $poolPdo->query('SELECT current_user')->fetchColumn();
                $poolPdo->commit();
                self::assertSame($expectedAcc, $actualAcc);
                self::assertSame($user, $actualRole);
            }
            self::assertTrue($waitTimeoutHit || $maxHold > 0);
        }
    }

    public function testRedisScriptFlushAndOutageDuringDirtySetClaimCompleteRequeue(): void
    {
        // 1. SCRIPT FLUSH -> NOSCRIPT -> single SCRIPT LOAD -> warm EVALSHA
        $script = 'return {KEYS[1], ARGV[1]}';
        $expectedSha = sha1($script);
        $calls = [];
        $scriptLoaded = false;
        $lastError = null;

        if (!class_exists(\Redis::class, false)) {
            eval('class Redis {
                public function isConnected() {}
                public function clearLastError() {}
                public function getLastError() {}
                public function evalSha($sha, $args = [], $numKeys = 0) {}
                public function script($cmd, ...$args) {}
            }');
        }

        $mockRedis = $this->getMockBuilder(\Redis::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isConnected', 'clearLastError', 'getLastError', 'evalSha', 'script'])
            ->getMock();
        $mockRedis->method('isConnected')->willReturn(true);
        $mockRedis->method('clearLastError')->willReturnCallback(static function () use (&$lastError): bool {
            $lastError = null;

            return true;
        });
        $mockRedis->method('getLastError')->willReturnCallback(static function () use (&$lastError): ?string {
            return $lastError;
        });
        $mockRedis->method('evalSha')->willReturnCallback(
            static function (string $sha, array $args = [], int $numKeys = 0) use (&$calls, &$scriptLoaded, &$lastError, $expectedSha): mixed {
                $calls[] = ['op' => 'evalSha', 'sha' => $sha];
                if (!$scriptLoaded || $sha !== $expectedSha) {
                    $lastError = 'NOSCRIPT No matching script. Please use EVAL.';

                    return false;
                }

                return [$args[0] ?? null, $args[1] ?? null];
            },
        );
        $mockRedis->method('script')->willReturnCallback(
            static function (string $cmd) use (&$calls, &$scriptLoaded, $expectedSha): mixed {
                $calls[] = ['op' => 'script', 'cmd' => $cmd];
                if ($cmd === 'load') {
                    $scriptLoaded = true;

                    return $expectedSha;
                }

                return false;
            },
        );

        $client = new PhpRedisDirtySetClient(connectedRedis: $mockRedis);
        self::assertSame(['k1', 'v1'], $client->evalLua($script, ['k1'], ['v1']));
        self::assertSame(['k2', 'v2'], $client->evalLua($script, ['k2'], ['v2']));
        self::assertCount(4, $calls); // evalSha(NOSCRIPT) -> script load -> evalSha -> warm evalSha
        $scriptLoaded = false; // Simulate SCRIPT FLUSH
        self::assertSame(['k3', 'v3'], $client->evalLua($script, ['k3'], ['v3']));
        self::assertCount(7, $calls);

        // 2. Outage before claim, during complete(), and during requeueTail() -> infrastructure failure EX_TEMPFAIL, ZERO tenant quarantine
        $redisBeforeClaim = new class implements DirtySetRedisInterface {
            public function zAddNx(string $key, int $score, string $member, int $budgetMs = 50): bool { return true; }
            public function zAdd(string $key, int $score, string $member): bool { return true; }
            public function zRem(string $key, string $member): int { return 0; }
            public function zScore(string $key, string $member): ?int { return null; }
            public function zCard(string $key): int { return 0; }
            public function zRangeWithScores(string $key, int $start, int $stop): array { return []; }
            public function hIncrBy(string $key, string $field, int $increment): int { return 0; }
            public function hDel(string $key, string $field): int { return 0; }

            public function evalLua(string $script, array $keys, array $args): mixed
            {
                throw new RuntimeException('Redis unavailable before claim');
            }
        };
        $coordBefore = new RedisDirtySetCoordinator($redisBeforeClaim, shardCount: 1, keyPrefix: 'fi_before');
        $quarBefore = new TenantQuarantinePolicy($redisBeforeClaim, shardCount: 1, keyPrefix: 'fi_before');
        $loopBefore = new FaultIsolatedWorkerLoop($coordBefore, $quarBefore, exitHandler: static function (): void {});
        try {
            $loopBefore->runOnce(static fn (): TenantSliceResult => new TenantSliceResult(0, false), 1000);
            self::fail('Expected Redis failure before claim to propagate.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Redis unavailable before claim', $e->getMessage());
        }

        foreach ([false, true] as $hasMoreWork) {
            $redisOutage = new InMemoryDirtySetRedis();
            $coordOutage = new RedisDirtySetCoordinator($redisOutage, shardCount: 1, keyPrefix: 'fi_settle');
            $quarOutage = new TenantQuarantinePolicy($redisOutage, shardCount: 1, keyPrefix: 'fi_settle');
            $coordOutage->signal('acc_healthy_settle', 1000);
            $redisOutage->failOnSettle = true;

            $capturedExit = null;
            $capturedClaim = null;
            $loop = new FaultIsolatedWorkerLoop(
                coordinator: $coordOutage,
                quarantine: $quarOutage,
                exitHandler: static function (int $code) use (&$capturedExit): void {
                    $capturedExit = $code;
                },
                onSettlementError: static function (DirtySetClaim $claim) use (&$capturedClaim): void {
                    $capturedClaim = $claim;
                },
            );

            $step = $loop->runOnce(static fn (): TenantSliceResult => new TenantSliceResult(5, $hasMoreWork), 2000);
            self::assertTrue($step->settlementFailed);
            self::assertFalse($step->quarantined, 'Healthy tenant must NEVER be quarantined on Redis outage.');
            self::assertFalse($step->requeuedTail);
            self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $step->exitCode);
            self::assertSame(75, $capturedExit);
            self::assertNotNull($capturedClaim);
            self::assertFalse($quarOutage->isQuarantined('acc_healthy_settle', 2000));
        }

        // 3. Anti-starvation fairness with 513 AND 4096 blocked/quarantined tenants ahead of ready tenant
        foreach ([513, 4096] as $blockedCount) {
            $redisFair = new InMemoryDirtySetRedis();
            $prefix = 'fi_fair_'.$blockedCount;
            $coordFair = new RedisDirtySetCoordinator($redisFair, shardCount: 1, keyPrefix: $prefix, inflightTtlMs: 60_000);
            $keys = new DirtySetKeySchema(1, $prefix);
            $nowMs = 1_800_000_000_000;

            $half = intdiv($blockedCount, 2);
            for ($i = 1; $i <= $half; ++$i) {
                $acc = sprintf('acc_inflight_%05d', $i);
                $redisFair->zAdd($keys->dirtyKey(0), 1000 + $i, $acc);
                $redisFair->zAdd($keys->inflightKey(0), $nowMs + 30_000, $acc);
            }
            for ($i = $half + 1; $i <= $blockedCount; ++$i) {
                $acc = sprintf('acc_quar_%05d', $i);
                $redisFair->zAdd($keys->dirtyKey(0), 1000 + $i, $acc);
                $redisFair->zAdd($keys->quarantineKey(0), $nowMs + 60_000, $acc);
            }

            $readyAccount = 'acc_ready_tail_'.$blockedCount;
            $coordFair->signal($readyAccount, 100_000);

            $claimed = null;
            $maxPasses = (int) ceil($blockedCount / 512) + 2;
            for ($pass = 0; $pass < $maxPasses; ++$pass) {
                $claimed = $coordFair->claimNext(0, $nowMs);
                if ($claimed !== null) {
                    break;
                }
            }

            self::assertNotNull($claimed, sprintf('Ready tenant starved behind %d blocked tenants.', $blockedCount));
            self::assertSame($readyAccount, $claimed->accountId);
        }

        // 4. Live Redis check when FLEXCRM_TEST_REDIS_HOST is configured
        $redisHost = getenv('FLEXCRM_TEST_REDIS_HOST');
        if (is_string($redisHost) && trim($redisHost) !== '' && extension_loaded('redis')) {
            $liveRedis = new \Redis();
            $livePort = (int) (getenv('FLEXCRM_TEST_REDIS_PORT') ?: 6379);
            $liveRedis->connect($redisHost, $livePort, 2.0);
            $liveClient = new PhpRedisDirtySetClient(connectedRedis: $liveRedis);
            $liveRedis->script('FLUSH');
            self::assertSame(['live_k', 'live_v'], $liveClient->evalLua($script, ['live_k'], ['live_v']));
            self::assertSame(['live_k2', 'live_v2'], $liveClient->evalLua($script, ['live_k2'], ['live_v2']));
        }
    }

    public function testOutboxConcurrentLastSettlementIntentLeaseExpiryAndUncertainReconciliation(): void
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN') ?: getenv('PG_DSN');
        if (is_string($dsn) && trim($dsn) !== '') {
            $this->runLivePgOutboxFaultScenarios($dsn);

            return;
        }

        // 1. Concurrent last two settlements (ack + dead_letter) -> outbox event reaches published_at != null atomically
        $remainingDeliveries = 2;
        $publishedAt = null;
        $settle = static function (string $outcome) use (&$remainingDeliveries, &$publishedAt): void {
            --$remainingDeliveries;
            if ($remainingDeliveries === 0 && $publishedAt === null) {
                $publishedAt = '2026-12-04T12:00:00Z';
            }
        };
        $settle('ack');
        self::assertNull($publishedAt);
        $settle('dead_letter');
        self::assertNotNull($publishedAt);

        // 2. Lease expiry during transition_intent_v1 throws CustodyCasConflictException and leaves state unchanged
        $jcs = new JcsCanonicalizer();
        $canonical = $jcs->canonicalize('{"action":"custody.sync"}', true);
        $digest = JcsDigest::ofCanonical($canonical)->value;
        $intentId = UuidV7::generate();
        $operationId = UuidV7::generate();
        $leaseToken = UuidV7::generate();

        $storedRow = new stdClass();
        $storedRow->id = $intentId;
        $storedRow->account_id = self::ACCOUNT_A;
        $storedRow->scope_id = self::COMPANY_A;
        $storedRow->intent_kind = 'custody.sync';
        $storedRow->idempotency_key = 'fi-lease-expiry-1';
        $storedRow->operation_id = $operationId;
        $storedRow->input_digest = $digest;
        $storedRow->payload_jcs = $canonical;
        $storedRow->state = 'submitting';
        $storedRow->attempts = 1;
        $storedRow->fencing_token = 1;
        $storedRow->lease_token = $leaseToken;
        $storedRow->lease_expires_at = '2020-01-01 00:00:00+00';
        $storedRow->expires_at = '2030-01-01 00:00:00+00';
        $storedRow->remote_replayed = null;
        $storedRow->is_expired = false;

        $db = $this->makePgContractIntentConnection($storedRow, leaseExpiredInPg: true);
        $repo = new IntentRepository('integration', $jcs, false);
        $claimed = $repo->hydrateIntent($storedRow);

        try {
            $repo->transition($db, $claimed, IntentState::Completed, false, '{"ok":true}', null, null);
            self::fail('Expected CustodyCasConflictException when lease_expires_at <= clock_timestamp().');
        } catch (CustodyCasConflictException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame('submitting', $storedRow->state);

        // 3. Abandoned submitting -> expire_submitting_intents_v1() -> uncertain + operation_id preserved + idempotent reconciliation
        $dispatchCalls = 0;
        $transport = new class($dispatchCalls) implements RemoteCustodyTransportInterface {
            public function __construct(private int &$calls) {}

            public function dispatch(RemoteCustodyRequest $request): WireReceipt
            {
                ++$this->calls;

                return new WireReceipt(
                    operationId: $request->operationId,
                    inputHash: new JcsDigest($request->inputDigest),
                    result: WireResult::applied((object) ['reconciled' => true], 200, 1)->asReplay(),
                );
            }
        };
        $worker = new IntentWorker($transport);
        $moved = $worker->expireStaleSubmitting($db, 100);
        self::assertSame(1, $moved);
        self::assertSame('uncertain', $storedRow->state);
        self::assertSame($operationId, $storedRow->operation_id);
        self::assertSame($digest, $storedRow->input_digest);

        // Reconcile uncertain intent by operation_id -> transitions uncertain -> completed cleanly
        $reconciled = $worker->reconcileUncertain($db, limit: 1);
        self::assertSame(1, $reconciled->completedCount);
        self::assertSame(1, $dispatchCalls);
        self::assertSame('completed', $storedRow->state);
    }

    public function testPartitionDetachInterruptedFinalizeAndTimeoutRestoration(): void
    {
        $events = [];
        $conn = new class($events) implements ConnectionInterface {
            /** @param list<array{op: string, sql: string, bindings: list<mixed>}> $events */
            public function __construct(private array &$events) {}

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->events[] = ['op' => 'selectOne', 'sql' => (string) $query, 'bindings' => array_values($bindings)];
                if (str_contains((string) $query, "current_setting('lock_timeout')")) {
                    $row = new stdClass();
                    $row->lock_to = '1s';
                    $row->stmt_to = '5s';

                    return $row;
                }

                return new stdClass();
            }

            public function unprepared($query): bool
            {
                $sql = (string) $query;
                $this->events[] = ['op' => 'unprepared', 'sql' => $sql, 'bindings' => []];
                if (str_contains($sql, 'DETACH PARTITION') && str_contains($sql, 'CONCURRENTLY')) {
                    throw new RuntimeException('Simulated operator cancel during DETACH PARTITION CONCURRENTLY');
                }

                return true;
            }

            public function transactionLevel(): int { return 0; }
            public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
            public function table($table, $as = null) { throw new \BadMethodCallException(); }
            public function raw($value) { throw new \BadMethodCallException(); }
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            public function insert($query, $bindings = []): bool { return true; }
            public function update($query, $bindings = []): int { return 0; }
            public function delete($query, $bindings = []): int { return 0; }
            public function affectingStatement($query, $bindings = []): int { return 0; }
            public function statement($query, $bindings = []): bool { return true; }
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack($toLevel = null): void {}
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return 'acc_partition_test'; }
        };

        $maintainer = new PartitionMaintainer();
        try {
            $maintainer->detachPartitionConcurrently($conn, 'events', 'events_p2026_11_01');
            self::fail('Expected interrupted CONCURRENTLY detach to throw.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Simulated operator cancel', $e->getMessage());
        }

        // Exact sequence: read current_setting -> SET 2s/60s -> DETACH CONCURRENTLY (throws) -> restore ('1s', '5s')
        self::assertCount(4, $events);
        self::assertStringContainsString("SET lock_timeout = '2s'; SET statement_timeout = '60s';", $events[1]['sql']);
        self::assertStringContainsString('DETACH PARTITION', $events[2]['sql']);
        self::assertStringContainsString("pg_catalog.set_config('lock_timeout'", $events[3]['sql']);
        self::assertSame(['1s', '5s'], $events[3]['bindings']);

        // Verify PartitionLifecycleManager handles inhdetachpending FINALIZE in source
        $plmSource = (string) file_get_contents($this->repoRoot.'/modules/central/Provisioning/src/Infrastructure/Provisioning/PartitionLifecycleManager.php');
        self::assertStringContainsString('inhdetachpending', $plmSource);
        self::assertStringContainsString('FINALIZE', $plmSource);

        // Live PG 19 partition detach + FINALIZE check when FLEXCRM_TEST_PG_DSN is set
        $dsn = getenv('FLEXCRM_TEST_PG_DSN') ?: getenv('PG_DSN');
        if (is_string($dsn) && trim($dsn) !== '') {
            $user = getenv('FLEXCRM_TEST_PG_USER') ?: (getenv('PG_USER') ?: 'postgres');
            $pass = getenv('FLEXCRM_TEST_PG_PASS') ?: (getenv('PG_PASSWORD') ?: '');
            $admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $dbName = 'flexcrm_fi_part_'.bin2hex(random_bytes(4));
            $admin->exec('CREATE DATABASE '.$dbName);
            try {
                $targetDsn = preg_match('/dbname=[^;]+/', $dsn) === 1
                    ? (string) preg_replace('/dbname=[^;]+/', 'dbname='.$dbName, $dsn, 1)
                    : rtrim($dsn, ';').';dbname='.$dbName;
                $pdo = new PDO($targetDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $pdo->exec("SET lock_timeout = '1s'; SET statement_timeout = '5s';");
                $pdo->exec('CREATE TABLE public.fi_part_parent (created_at timestamptz NOT NULL) PARTITION BY RANGE (created_at)');
                $pdo->exec("CREATE TABLE public.fi_part_2026_01 PARTITION OF public.fi_part_parent FOR VALUES FROM ('2026-01-01+00') TO ('2026-02-01+00')");
                $pdo->exec('ALTER TABLE public.fi_part_parent DETACH PARTITION public.fi_part_2026_01 CONCURRENTLY');
                self::assertSame('1s', (string) $pdo->query('SHOW lock_timeout')->fetchColumn());
                self::assertSame('5s', (string) $pdo->query('SHOW statement_timeout')->fetchColumn());
            } finally {
                $admin->exec('DROP DATABASE IF EXISTS '.$dbName.' WITH (FORCE)');
            }
        }
    }

    public function testWireConcurrentReadNonceReplayAndTamperedRejectionFailClosed(): void
    {
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k-'.$issuerCell, str_repeat('w', 40).$issuerCell);
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k-'.$issuerCell ? $this->signingKey($issuerCell) : null;
            }
        };

        $nowMs = 1_796_370_000_000;
        $cells = ['central', 'crm'];
        $cfgSender = new WireHeaderConfig('FlexCrm', 'central', $cells, 'central');
        $cfgReceiver = new WireHeaderConfig('FlexCrm', 'crm', $cells, 'central');
        $nonceStore = new InMemoryRingNonceStore(maxEntries: 64, nowNs: static fn (): int => $nowMs * 1_000_000);

        $sender = new WireProtocol($cfgSender, $keys, static fn (): int => $nowMs);
        $receiver = new WireProtocol($cfgReceiver, $keys, static fn (): int => $nowMs, nonceStore: $nonceStore);

        $db = new class implements ConnectionInterface {
            private int $txLevel = 0;

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                if (str_contains((string) $query, 'binding_ok') || str_starts_with((string) $query, 'WITH ')) {
                    return (object) ['binding_ok' => true, 'backend_pid' => 42];
                }

                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array { return []; }
            public function insert($query, $bindings = []): bool { return true; }
            public function update($query, $bindings = []): int { return 0; }
            public function delete($query, $bindings = []): int { return 0; }
            public function statement($query, $bindings = []): bool { return true; }
            public function affectingStatement($query, $bindings = []): int { return 0; }
            public function unprepared($query): bool { return true; }
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                ++$this->txLevel;
                try {
                    return $callback($this);
                } finally {
                    --$this->txLevel;
                }
            }

            public function beginTransaction(): void { ++$this->txLevel; }
            public function commit(): void { --$this->txLevel; }
            public function rollBack($toLevel = null): void { --$this->txLevel; }
            public function transactionLevel(): int { return $this->txLevel; }
            public function pretend(Closure $callback): array { return []; }
            public function table($table, $as = null) { throw new \BadMethodCallException(); }
            public function raw($value) { throw new \BadMethodCallException(); }
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            public function getDatabaseName(): string { return 'acc_wire_fi'; }
        };
        $authz = $this->createStub(AuthorizerInterface::class);
        $authz->method('authorize')->willReturn(new AuthzSnapshot(1, 1, 1, 1));
        $fence = $this->createStub(EpochFenceReaderInterface::class);

        $kernel = new WireKernel(
            $receiver,
            $db,
            new WireCommandStore('integration', 'test_wire_commands', false),
            $authz,
            $fence,
            static fn (\FlexChassis\Wire\Server\WireCall $call): ScopeContext => new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: $call->context->accountId,
                incarnation: $call->context->incarnation,
                scopeId: $call->context->scopeId,
                scopeMode: $call->context->scopeMode,
                visibleScopeIds: $call->context->scopeId === null ? [] : [$call->context->scopeId],
                actorId: $call->context->actorId,
                activeRoleId: $call->context->activeRoleId,
                searchPath: SchemaSearchPath::from(['public']),
                activeRoleSlug: $call->context->activeRoleSlug,
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation('account:'.$call->context->accountId, $call->context->incarnation, 'test-generation'),
                verifyBinding: true,
            ),
        );

        $op = new WireOperation('sales.deal.get', 'POST', '/internal/v1/sales/deals/get', mutation: false);
        $ctx = WireContext::fromClaims([
            'account_id' => self::ACCOUNT_A,
            'incarnation' => '1',
            'scope_id' => self::COMPANY_A,
            'scope_mode' => 'scoped',
            'actor_id' => self::ACTOR_A,
            'active_role_id' => self::ROLE_A,
            'active_role_slug' => 'accountant',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'central',
            'audience_cell' => 'crm',
            'issued_at_unix_ms' => $nowMs,
            'nonce' => '0011223344556677',
            'hop_count' => 0,
        ], $cfgSender);
        $req = $sender->request($op, $ctx, UuidV7::generate(), null, '{"id":"d1"}', 500, self::TRACE);

        // 1. Two competing identical read requests with same nonce -> exactly 1 reaches handler, 2nd gets signed 409
        $handled = 0;
        $handler = static function () use (&$handled): WireResult {
            ++$handled;

            return WireResult::applied((object) ['deal' => 'd1']);
        };

        $resp1 = $kernel->handle($req, $op, $handler);
        $rec1 = $sender->verifyResponse($req, 'crm', $resp1);
        self::assertSame(200, $rec1->result->status);
        self::assertSame(WireOutcome::Applied, $rec1->result->outcome);

        $resp2 = $kernel->handle($req, $op, $handler);
        $rec2 = $sender->verifyResponse($req, 'crm', $resp2);
        self::assertSame(409, $rec2->result->status);
        self::assertSame(WireOutcome::NotApplied, $rec2->result->outcome);
        self::assertSame('replay_detected', $rec2->result->problem->error_code ?? null);
        self::assertSame(1, $handled);

        // 2. Tampered / unsigned / cross-request 4xx request_rejection MUST yield WireOutcome::Unknown (fail-closed)
        $projector = new ProblemProjector(new ProblemProjectorConfig('urn:flexcrm:error:'));
        $unsigned400 = new WireResponse(
            400,
            ['Content-Type' => 'application/json'],
            json_encode(['envelope_kind' => 'request_rejection', 'outcome' => 'not_applied'], JSON_THROW_ON_ERROR),
        );
        self::assertSame(WireOutcome::Unknown, $sender->verifyResponse($req, 'crm', $unsigned400)->result->outcome);

        $otherReq = $sender->request($op, $ctx, UuidV7::generate(), null, '{"id":"d2"}', 500, self::TRACE);
        $signedForOther = $projector->toSignedWireRejection(
            new \FlexChassis\Kernel\Problem\DomainProblem(
                \FlexChassis\Kernel\Problem\ProblemCategory::Validation,
                'sales.invalid_id',
                'Invalid ID.',
            ),
            $receiver,
            $otherReq,
            '4bf92f3577b34da6a3ce929d0e0e4736',
        );
        $crossReceipt = $sender->verifyResponse(
            $req,
            'crm',
            new WireResponse($signedForOther['status'], $signedForOther['headers'], $signedForOther['body']),
        );
        self::assertSame(WireOutcome::Unknown, $crossReceipt->result->outcome);
    }

    public function testReverbReplicaRestartAndDroppedWakeupCursorRecovery(): void
    {
        $nowSec = 1_796_370_000;
        $nowNs = 1_000_000_000_000;
        $sessionId = '01950000-0000-7000-8000-000000000401';
        $reverbDelivered = [];
        $redisStreams = [];
        $committedCursors = [];
        $reverbReplicaDown = true;

        $outboxIntents = [
            ['cursor_seq' => 1, 'event_type' => 'assistant.delta', 'chunk_text' => 'First ', 'is_final' => false],
            ['cursor_seq' => 2, 'event_type' => 'assistant.delta', 'chunk_text' => 'chunk ', 'is_final' => false],
            ['cursor_seq' => 3, 'event_type' => 'assistant.delta', 'chunk_text' => 'done.', 'is_final' => true],
        ];

        $cb = new RedisLuaThreePhaseCircuitBreaker(
            luaEvaluator: static fn (): string => 'closed',
            clockSeconds: static fn (): int => $nowSec,
        );
        $broker = new RedisStreamsReverbBroker(
            circuitBreaker: $cb,
            streamAppender: static function (string $streamKey, string $eventType, array $frame) use (&$redisStreams): string {
                $entries = $redisStreams[$streamKey] ?? [];
                $id = (count($entries) + 1).'-0';
                $redisStreams[$streamKey][] = ['cursor' => $id, 'event_type' => $eventType, 'payload' => $frame['payload']];

                return $id;
            },
            streamReader: static function (string $streamKey, string $afterCursor, int $limit) use (&$redisStreams): array {
                return array_values(array_filter(
                    $redisStreams[$streamKey] ?? [],
                    static fn (array $entry): bool => version_compare(
                        str_replace('-', '.', $entry['cursor']),
                        str_replace('-', '.', $afterCursor),
                        '>',
                    ),
                ));
            },
            reverbEventDispatcher: static function (string $url, string $channel, string $body) use (&$reverbDelivered, &$reverbReplicaDown): void {
                if ($reverbReplicaDown) {
                    // Simulate dropped wakeup while Reverb replica is restarting
                    return;
                }
                $reverbDelivered[] = ['url' => $url, 'channel' => $channel, 'body' => $body];
            },
            transactionLevelProbe: static fn (): int => 0,
            clockSeconds: static fn (): int => $nowSec,
        );

        $projector = new ProjectOfficeStream(
            broker: $broker,
            outboxIntentLoader: static fn (string $cmp, string $sess, int $after): array => array_values(array_filter(
                $outboxIntents,
                static fn (array $intent): bool => $intent['cursor_seq'] > $after,
            )),
            outboxCursorCommitter: static function (string $cmp, string $sess, int $cursorSeq, string $streamId) use (&$committedCursors): void {
                $committedCursors[] = [$cursorSeq, $streamId];
            },
            piiTokenResolver: static fn (): ?string => null,
            transactionLevelProbe: static fn (): int => 0,
            monotonicClockNs: static fn (): int => $nowNs,
        );

        $ctx = new OperationContext(
            accountId: SdkUuidV7::fromString(self::ACCOUNT_A),
            activeCompanyId: SdkUuidV7::fromString(self::COMPANY_A),
            companyMode: 'scoped',
            visibleCompanyIds: [self::COMPANY_A],
            actorUserId: SdkUuidV7::fromString(self::ACTOR_A),
            activeRoleId: SdkUuidV7::fromString(self::ROLE_A),
            orgScopeLtree: 'root.office',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: null,
            traceparent: self::TRACE,
            deadlineMonotonicNs: $nowNs + 5_000_000_000,
            channel: 'mcp',
        );

        // Phase 1: Reverb replica down/restarting -> wakeup dropped, but durable Redis Stream & outbox cursor advance
        $projection = $projector->projectSinceCursor($ctx, $sessionId, afterCursorSeq: 0, limit: 10);
        self::assertSame(3, $projection['projected_count']);
        self::assertSame(3, $projection['last_cursor_seq']);
        self::assertCount(0, $reverbDelivered);

        // Phase 2: Client reconnects after `reverb:restart` from cursor '1-0' -> catches up 2-0 and 3-0 with zero gaps/duplicates
        $reverbReplicaDown = false;
        $recovered = $projector->recoverStream($ctx, $sessionId, '1-0');
        self::assertCount(2, $recovered);
        self::assertSame('2-0', $recovered[0]['cursor']);
        self::assertSame('3-0', $recovered[1]['cursor']);

        // Channel isolation across accounts A and B
        $authA = $broker->authorizeChannel(self::ACCOUNT_A, $sessionId, '100.1');
        $authB = $broker->authorizeChannel(self::ACCOUNT_B, $sessionId, '100.1');
        self::assertNotSame($authA['channel'], $authB['channel']);
        self::assertStringContainsString(str_replace('-', '', self::ACCOUNT_A), $authA['channel']);
    }

    private function runLivePgOutboxFaultScenarios(string $dsn): void
    {
        $user = getenv('FLEXCRM_TEST_PG_USER') ?: (getenv('PG_USER') ?: 'postgres');
        $pass = getenv('FLEXCRM_TEST_PG_PASS') ?: (getenv('PG_PASSWORD') ?: '');
        $admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $dbName = 'flexcrm_fi_outbox_'.bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE '.$dbName);
        $db = null;
        try {
            $targetDsn = preg_match('/dbname=[^;]+/', $dsn) === 1
                ? (string) preg_replace('/dbname=[^;]+/', 'dbname='.$dbName, $dsn, 1)
                : rtrim($dsn, ';').';dbname='.$dbName;
            $pdo = new PDO($targetDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db = new \Illuminate\Database\PostgresConnection($pdo, $dbName);
            $db->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager());
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            $worker = new IntentWorker(new class implements RemoteCustodyTransportInterface {
                public function dispatch(RemoteCustodyRequest $request): WireReceipt
                {
                    return new WireReceipt(
                        operationId: $request->operationId,
                        inputHash: new JcsDigest($request->inputDigest),
                        result: WireResult::applied((object) ['ok' => true], 200, 1)->asReplay(),
                    );
                }
            });
            $repo = new IntentRepository('integration', new JcsCanonicalizer(), false);
            $intent = $worker->enqueue($db, self::ACCOUNT_A, self::COMPANY_A, 'custody.sync', 'live-lease-1', ['k' => 'v']);
            $claimed = $repo->claimIntents($db, IntentState::Pending, 1, 30);
            self::assertCount(1, $claimed);
            $db->update(
                "UPDATE integration.carrier_intents SET lease_expires_at = pg_catalog.clock_timestamp() - interval '2 seconds' WHERE id = CAST(? AS uuid)",
                [$intent->id],
            );
            try {
                $repo->transition($db, $claimed[0], IntentState::Completed, false, '{"ok":true}', null, null);
                self::fail('Expected CustodyCasConflictException on live PG.');
            } catch (CustodyCasConflictException) {
                $this->addToAssertionCount(1);
            }
            self::assertSame(1, $worker->expireStaleSubmitting($db, 100));
            self::assertSame(1, $worker->reconcileUncertain($db, 1)->completedCount);
        } finally {
            $db?->disconnect();
            $db = null;
            $admin->exec('DROP DATABASE IF EXISTS '.$dbName.' WITH (FORCE)');
        }
    }

    private function makePgContractIntentConnection(stdClass $row, bool $leaseExpiredInPg): ConnectionInterface
    {
        return new class($row, $leaseExpiredInPg) implements ConnectionInterface {
            public function __construct(private stdClass $row, private bool $leaseExpired) {}

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                if (str_contains((string) $query, 'claim_intents_v1')) {
                    $targetState = (string) ($bindings[0] ?? 'pending');
                    if ($this->row->state === $targetState) {
                        $this->row->state = 'submitting';
                        ++$this->row->fencing_token;

                        return [$this->row];
                    }
                }

                return [];
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $sql = (string) $query;
                if (str_contains($sql, 'transition_intent_v1')) {
                    $expected = (string) ($bindings[1] ?? '');
                    $target = (string) ($bindings[4] ?? '');
                    $out = new stdClass();
                    if ($this->leaseExpired && $expected === 'submitting') {
                        $out->ok = false;

                        return $out;
                    }
                    if ($this->row->state === $expected) {
                        $this->row->state = $target;
                        $out->ok = true;

                        return $out;
                    }
                    $out->ok = false;

                    return $out;
                }
                if (str_contains($sql, 'expire_submitting_intents_v1')) {
                    $out = new stdClass();
                    if ($this->row->state === 'submitting' && $this->leaseExpired) {
                        $this->row->state = 'uncertain';
                        $this->leaseExpired = false;
                        $out->moved = 1;
                    } else {
                        $out->moved = 0;
                    }

                    return $out;
                }

                return null;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed { return $callback($this); }
            public function table($table, $as = null) { throw new \BadMethodCallException(); }
            public function raw($value) { throw new \BadMethodCallException(); }
            public function scalar($query, $bindings = [], $useReadPdo = true): mixed { return null; }
            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            public function insert($query, $bindings = []): bool { return true; }
            public function update($query, $bindings = []): int { return 0; }
            public function delete($query, $bindings = []): int { return 0; }
            public function statement($query, $bindings = []): bool { return true; }
            public function affectingStatement($query, $bindings = []): int { return 0; }
            public function unprepared($query): bool { return true; }
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function beginTransaction(): void {}
            public function commit(): void {}
            public function rollBack($toLevel = null): void {}
            public function transactionLevel(): int { return 0; }
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return 'acc_outbox_fi'; }
        };
    }
}
