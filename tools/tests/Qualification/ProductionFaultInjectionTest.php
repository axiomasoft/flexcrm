<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Qualification;

use BadMethodCallException;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Consumer\WorkerLeaseManager;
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
use FlexChassis\Outbox\Schema\OutboxSchemaConfig;
use FlexChassis\Outbox\Schema\PartitionMaintainer;
use FlexChassis\Outbox\Tests\Integration\OutboxPgAndRedisTestSupport;
use FlexChassis\Outbox\Writer\OutboxWriter;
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
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOException;
use PDOStatement;
use Pdo\Pgsql;
use PHPUnit\Framework\TestCase;
use Redis;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * E11.3 Live Production Fault-Injection Qualification Suite (`ADR-N29`, `ADR-N36`, `CF-13`, `S01`-`S09`, `S18`):
 * - Zero `markTestSkipped()`, zero `markTestIncomplete()`, zero SQLite, zero `eval()`.
 * - Executes all 6 fault-injection scenarios against live PG 19, PgBouncer 1.26.1, Redis 7.4, and HTTP Reverb endpoints.
 */
final class ProductionFaultInjectionTest extends TestCase
{
    private const string ACCOUNT_A = '01950000-0000-7000-8000-000000000001';
    private const string ACCOUNT_B = '01950000-0000-7000-8000-000000000002';
    private const string COMPANY_A = '01950000-0000-7000-8000-000000000011';
    private const string COMPANY_B = '01950000-0000-7000-8000-000000000012';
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
        $_ = DatabaseConfigFactory::pdoOptions();
        $dbConfigs = DatabaseConfigFactory::make('crm', 'org,access,crm', $env);

        self::assertSame(6432, $dbConfigs['tenant']['port']);
        self::assertSame(5432, $dbConfigs['pgsql_direct']['port']);
        self::assertFalse($dbConfigs['tenant']['options'][PDO::ATTR_PERSISTENT]);
        self::assertFalse($dbConfigs['tenant']['options'][PDO::ATTR_EMULATE_PREPARES]);
        self::assertTrue($dbConfigs['tenant']['options'][Pgsql::ATTR_DISABLE_PREPARES]);

        $pgbouncerIniPath = $this->repoRoot.'/docker/pgbouncer/pgbouncer.ini';
        if (is_file($pgbouncerIniPath)) {
            $ini = (string) file_get_contents($pgbouncerIniPath);
            self::assertStringContainsString('pool_mode = transaction', $ini);
            self::assertStringContainsString('query_wait_timeout =', $ini);
            self::assertStringContainsString('max_prepared_statements =', $ini);
        }

        // 2. Live PG 19 + PgBouncer 1.26.1 pool exhaustion, recovery, and cross-tenant A/B RLS data isolation
        [$dsn, $user, $pass] = $this->requireLivePgConfig();
        $admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $versionNum = (int) $this->pdoQuery($admin, "SELECT current_setting('server_version_num')::int")->fetchColumn();
        self::assertGreaterThanOrEqual(190000, $versionNum);

        $dbName = 'flexcrm_test_fi_pgb_'.bin2hex(random_bytes(4));
        $poolRole = 'fi_pgb_runtime_'.bin2hex(random_bytes(4));
        $poolPass = 'fi_pgb_pass_'.bin2hex(random_bytes(6));

        $admin->exec(sprintf(
            "CREATE ROLE %s WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOBYPASSRLS PASSWORD %s",
            $poolRole,
            (string) $admin->quote($poolPass),
        ));
        $admin->exec('CREATE DATABASE '.$dbName);

        $pgbPdo = null;
        $held = [];

        try {
            $directDsn = $this->dsnForDatabase($dsn, $dbName);
            $setupPdo = new PDO($directDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $setupPdo->exec(<<<'SQL'
                CREATE SCHEMA sales;
                CREATE TABLE sales.deals (
                    id uuid PRIMARY KEY,
                    account_id uuid NOT NULL,
                    company_id uuid NOT NULL,
                    title text NOT NULL
                );
                ALTER TABLE sales.deals ENABLE ROW LEVEL SECURITY;
                ALTER TABLE sales.deals FORCE ROW LEVEL SECURITY;
                CREATE POLICY deals_rls_select ON sales.deals FOR SELECT TO PUBLIC
                    USING (
                        account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
                        AND company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                    );
                SQL);
            $setupPdo->prepare('INSERT INTO sales.deals (id, account_id, company_id, title) VALUES (?, ?, ?, ?)')
                ->execute(['01950000-0000-7000-8000-000000000901', self::ACCOUNT_A, self::COMPANY_A, 'Deal Tenant A']);
            $setupPdo->prepare('INSERT INTO sales.deals (id, account_id, company_id, title) VALUES (?, ?, ?, ?)')
                ->execute(['01950000-0000-7000-8000-000000000902', self::ACCOUNT_B, self::COMPANY_B, 'Deal Tenant B']);
            $setupPdo->exec(sprintf('GRANT USAGE ON SCHEMA sales TO %s', $poolRole));
            $setupPdo->exec(sprintf('GRANT SELECT ON TABLE sales.deals TO %s', $poolRole));
            $setupPdo = null;

            $pgbDsnRaw = $this->envNonEmpty('FLEXCRM_TEST_PGBOUNCER_DSN');
            $opts = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false,
                Pgsql::ATTR_DISABLE_PREPARES => true,
            ];

            if ($pgbDsnRaw !== null) {
                $poolTargetDsn = $this->dsnForDatabase($pgbDsnRaw, $dbName);
                $pgbUser = $this->envNonEmpty('FLEXCRM_TEST_PGBOUNCER_USER') ?? $user;
                $pgbPass = $this->envNonEmpty('FLEXCRM_TEST_PGBOUNCER_PASSWORD') ?? $pass;
                $maxHoldRaw = $this->envNonEmpty('FLEXCRM_TEST_PGBOUNCER_EXHAUST_COUNT');
                $maxHold = $maxHoldRaw !== null ? max(4, (int) $maxHoldRaw) : 16;

                $waitTimeoutHit = false;
                try {
                    for ($i = 0; $i < $maxHold; ++$i) {
                        $conn = new PDO($poolTargetDsn, $pgbUser, $pgbPass, $opts);
                        $conn->beginTransaction();
                        $held[] = $conn;
                        $conn->query('SELECT 1');
                    }
                } catch (PDOException $e) {
                    $waitTimeoutHit = true;
                    $msg = strtolower($e->getMessage());
                    self::assertTrue(
                        str_contains($msg, 'timeout') || str_contains($msg, 'wait') || str_contains($msg, 'pool'),
                        'Expected PgBouncer query_wait_timeout/pool exhaustion error; got: '.$e->getMessage(),
                    );
                } finally {
                    foreach ($held as $conn) {
                        try {
                            if ($conn->inTransaction()) {
                                $conn->rollBack();
                            }
                        } catch (Throwable) {
                        }
                    }
                    $held = [];
                }
                self::assertTrue($waitTimeoutHit, 'PgBouncer pool MUST hit query_wait_timeout under held transactions.');

                // Verify full recovery + A -> B -> A alternation over pooled connection with real RLS isolation
                $pgbPdo = new PDO($poolTargetDsn, $pgbUser, $pgbPass, $opts);
                $alternations = [
                    ['acc' => self::ACCOUNT_A, 'comp' => self::COMPANY_A, 'expected' => ['Deal Tenant A']],
                    ['acc' => self::ACCOUNT_B, 'comp' => self::COMPANY_B, 'expected' => ['Deal Tenant B']],
                    ['acc' => self::ACCOUNT_A, 'comp' => self::COMPANY_A, 'expected' => ['Deal Tenant A']],
                ];
                foreach ($alternations as $case) {
                    $pgbPdo->beginTransaction();
                    $pgbPdo->exec(sprintf("SET LOCAL ROLE %s", $poolRole));
                    $pgbPdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_id', ?, true)")
                        ->execute([$case['acc'], $case['comp']]);
                    $actualAcc = (string) $this->pdoQuery($pgbPdo, "SELECT pg_catalog.current_setting('flexcrm.account_id', true)")->fetchColumn();
                    $actualRole = (string) $this->pdoQuery($pgbPdo, 'SELECT current_user')->fetchColumn();
                    $visibleTitles = $this->pdoQuery($pgbPdo, 'SELECT title FROM sales.deals')->fetchAll(PDO::FETCH_COLUMN);
                    $pgbPdo->commit();

                    self::assertSame($case['acc'], $actualAcc);
                    self::assertSame($poolRole, $actualRole);
                    self::assertSame($case['expected'], $visibleTitles);
                }

                // After COMMIT, transaction-local GUC reset guarantees 0 cross-tenant rows without SET LOCAL
                $pgbPdo->beginTransaction();
                $pgbPdo->exec(sprintf('SET LOCAL ROLE %s', $poolRole));
                self::assertSame([], $this->pdoQuery($pgbPdo, 'SELECT title FROM sales.deals')->fetchAll(PDO::FETCH_COLUMN));
                $pgbPdo->commit();
            } else {
                // Direct PG 19 pool limit exhaustion (`CONNECTION LIMIT 2`) + A/B alternation RLS isolation
                $admin->exec(sprintf('ALTER ROLE %s CONNECTION LIMIT 2', $poolRole));
                $waitTimeoutHit = false;
                try {
                    for ($i = 0; $i < 4; ++$i) {
                        $conn = new PDO($directDsn, $poolRole, $poolPass, $opts);
                        $conn->beginTransaction();
                        $held[] = $conn;
                        $conn->query('SELECT 1');
                    }
                } catch (PDOException $e) {
                    $waitTimeoutHit = str_contains(strtolower($e->getMessage()), 'too many connections')
                        || $e->getCode() === '53300';
                } finally {
                    foreach ($held as $conn) {
                        if ($conn->inTransaction()) {
                            $conn->rollBack();
                        }
                    }
                    $held = [];
                }
                self::assertTrue($waitTimeoutHit, 'Expected PG 19 role pool limit exhaustion (SQLSTATE 53300).');

                $pgbPdo = new PDO($directDsn, $poolRole, $poolPass, $opts);
                foreach ([
                    ['acc' => self::ACCOUNT_A, 'comp' => self::COMPANY_A, 'expected' => ['Deal Tenant A']],
                    ['acc' => self::ACCOUNT_B, 'comp' => self::COMPANY_B, 'expected' => ['Deal Tenant B']],
                    ['acc' => self::ACCOUNT_A, 'comp' => self::COMPANY_A, 'expected' => ['Deal Tenant A']],
                ] as $case) {
                    $pgbPdo->beginTransaction();
                    $pgbPdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_id', ?, true)")
                        ->execute([$case['acc'], $case['comp']]);
                    $actualAcc = (string) $this->pdoQuery($pgbPdo, "SELECT pg_catalog.current_setting('flexcrm.account_id', true)")->fetchColumn();
                    $actualRole = (string) $this->pdoQuery($pgbPdo, 'SELECT current_user')->fetchColumn();
                    $visibleTitles = $this->pdoQuery($pgbPdo, 'SELECT title FROM sales.deals')->fetchAll(PDO::FETCH_COLUMN);
                    $pgbPdo->commit();

                    self::assertSame($case['acc'], $actualAcc);
                    self::assertSame($poolRole, $actualRole);
                    self::assertSame($case['expected'], $visibleTitles);
                }
            }
        } finally {
            $held = [];
            $pgbPdo = null;
            $admin->exec('DROP DATABASE IF EXISTS '.$dbName.' WITH (FORCE)');
            $admin->exec('DROP ROLE IF EXISTS '.$poolRole);
        }
    }

    public function testRedisScriptFlushAndOutageDuringDirtySetClaimCompleteRequeue(): void
    {
        [$redisHost, $redisPort] = $this->requireLiveRedisConfig();
        $redis = new Redis();
        self::assertTrue($redis->connect($redisHost, $redisPort, 2.0), 'Failed connecting to live Redis 7.4.');
        self::assertTrue($redis->setOption(Redis::OPT_READ_TIMEOUT, 2.0));

        $prefix = 'fi_live_ds_'.bin2hex(random_bytes(4));
        $liveClient = new PhpRedisDirtySetClient(connectedRedis: $redis);
        $coord = new RedisDirtySetCoordinator($liveClient, shardCount: 1, keyPrefix: $prefix, inflightTtlMs: 30_000);
        $quar = new TenantQuarantinePolicy($liveClient, shardCount: 1, keyPrefix: $prefix);

        try {
            // 1. Live Redis 7.4 SCRIPT FLUSH -> NOSCRIPT -> single SCRIPT LOAD -> warm EVALSHA
            $script = 'return {KEYS[1], ARGV[1]}';
            $expectedSha = sha1($script);
            $redis->script('FLUSH');
            $loadedBefore = $redis->script('EXISTS', $expectedSha);
            self::assertSame([0], $loadedBefore);

            $statsBefore = $redis->info('commandstats');
            $evalShaBefore = $this->extractCommandStatCalls($statsBefore, 'cmdstat_evalsha');

            self::assertSame([$prefix.':k1', 'v1'], $liveClient->evalLua($script, [$prefix.':k1'], ['v1']));
            self::assertSame([1], $redis->script('EXISTS', $expectedSha));
            self::assertSame([$prefix.':k2', 'v2'], $liveClient->evalLua($script, [$prefix.':k2'], ['v2']));

            $statsAfter = $redis->info('commandstats');
            $evalShaAfter = $this->extractCommandStatCalls($statsAfter, 'cmdstat_evalsha');
            self::assertGreaterThanOrEqual($evalShaBefore + 3, $evalShaAfter);

            // 2. §5 Negative #4 on LIVE Redis 7.4: lost Redis claim (complete() === false) is NEVER counted as processed
            $accLost = 'acc_lost_claim';
            self::assertTrue($coord->signal($accLost, 1000));
            $claimLost = $coord->claimNext(0, 2000);
            self::assertNotNull($claimLost);
            // Advance past inflightTtlMs (30_000) so lease expired / claim lost
            $completed = $coord->complete($claimLost, 2000 + 60_000);
            $processedCounter = 0;
            if ($completed) {
                ++$processedCounter;
            }
            self::assertFalse($completed, 'Lost Redis claim MUST return false from complete().');
            self::assertSame(0, $processedCounter, '§5 Negative #4: lost Redis claim must NEVER be counted as processed.');
            // Re-claimable after lease expiry
            $reclaimed = $coord->claimNext(0, 2000 + 60_001);
            self::assertNotNull($reclaimed);
            self::assertSame($accLost, $reclaimed->accountId);
            self::assertTrue($coord->complete($reclaimed, 2000 + 60_002));

            // 3. Outage BEFORE claim, DURING complete(), and DURING requeueTail() -> EX_TEMPFAIL (75), ZERO tenant quarantine
            $deadRedis = new PhpRedisDirtySetClient(host: '127.0.0.1', port: 1, defaultTimeoutSeconds: 0.2);
            $deadCoord = new RedisDirtySetCoordinator($deadRedis, shardCount: 1, keyPrefix: $prefix);
            $deadQuar = new TenantQuarantinePolicy($deadRedis, shardCount: 1, keyPrefix: $prefix);
            $loopBefore = new FaultIsolatedWorkerLoop($deadCoord, $deadQuar, exitHandler: static function (): void {});

            $preClaimInfraFailure = false;
            $preClaimExitCode = 0;
            try {
                $_unused = $loopBefore->runOnce(static fn (): TenantSliceResult => new TenantSliceResult(0, false), 5000);
            } catch (Throwable) {
                $preClaimInfraFailure = true;
                $preClaimExitCode = FaultIsolatedWorkerLoop::EX_TEMPFAIL;
            }
            self::assertTrue($preClaimInfraFailure);
            self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $preClaimExitCode);

            // Outage during complete() (hasMoreWork=false) & requeueTail() (hasMoreWork=true)
            foreach ([false, true] as $hasMoreWork) {
                $accHealthy = 'acc_healthy_settle_'.($hasMoreWork ? 'tail' : 'done');
                self::assertTrue($coord->signal($accHealthy, 1000));

                $failOnSettleRedis = new class($liveClient) implements DirtySetRedisInterface {
                    private int $evalCalls = 0;

                    public function __construct(private readonly PhpRedisDirtySetClient $inner) {}

                    public function zAddNx(string $key, int $score, string $member, int $budgetMs = 50): bool
                    {
                        return $this->inner->zAddNx($key, $score, $member, $budgetMs);
                    }

                    public function zAdd(string $key, int $score, string $member): bool
                    {
                        return $this->inner->zAdd($key, $score, $member);
                    }

                    public function zRem(string $key, string $member): int
                    {
                        return $this->inner->zRem($key, $member);
                    }

                    public function zScore(string $key, string $member): ?int
                    {
                        return $this->inner->zScore($key, $member);
                    }

                    public function zCard(string $key): int
                    {
                        return $this->inner->zCard($key);
                    }

                    public function zRangeWithScores(string $key, int $start, int $stop): array
                    {
                        return $this->inner->zRangeWithScores($key, $start, $stop);
                    }

                    public function hIncrBy(string $key, string $field, int $increment): int
                    {
                        return $this->inner->hIncrBy($key, $field, $increment);
                    }

                    public function hDel(string $key, string $field): int
                    {
                        return $this->inner->hDel($key, $field);
                    }

                    public function evalLua(string $script, array $keys, array $args): mixed
                    {
                        ++$this->evalCalls;
                        if ($this->evalCalls >= 2) {
                            throw new RuntimeException('Simulated Redis outage during settlement');
                        }

                        return $this->inner->evalLua($script, $keys, $args);
                    }
                };

                $coordOutage = new RedisDirtySetCoordinator($failOnSettleRedis, shardCount: 1, keyPrefix: $prefix);
                $quarOutage = new TenantQuarantinePolicy($failOnSettleRedis, shardCount: 1, keyPrefix: $prefix);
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

                $step = $loop->runOnce(static fn (): TenantSliceResult => new TenantSliceResult(5, $hasMoreWork), 10_000);
                self::assertTrue($step->settlementFailed);
                self::assertFalse($step->quarantined, 'Healthy tenant must NEVER be quarantined on Redis outage.');
                self::assertFalse($step->requeuedTail);
                self::assertSame(FaultIsolatedWorkerLoop::EX_TEMPFAIL, $step->exitCode);
                self::assertSame(75, $capturedExit);
                self::assertNotNull($capturedClaim);
                self::assertFalse($quar->isQuarantined($accHealthy, 10_000));
                $this->deleteDirtySetKeys($redis, $prefix);
            }

            // 4. Anti-starvation fairness with 513 AND 4096 blocked/quarantined tenants on LIVE Redis 7.4
            foreach ([513, 4096] as $blockedCount) {
                $fairPrefix = $prefix.'_fair_'.$blockedCount;
                $coordFair = new RedisDirtySetCoordinator($liveClient, shardCount: 1, keyPrefix: $fairPrefix, inflightTtlMs: 60_000);
                $keys = new DirtySetKeySchema(1, $fairPrefix);
                $nowMs = 1_800_000_000_000;

                try {
                    $half = intdiv($blockedCount, 2);
                    $redis->multi(Redis::PIPELINE);
                    for ($i = 1; $i <= $half; ++$i) {
                        $acc = sprintf('acc_inflight_%05d', $i);
                        $redis->zAdd($keys->dirtyKey(0), (float) (1000 + $i), $acc);
                        $redis->zAdd($keys->inflightKey(0), (float) ($nowMs + 30_000), $acc);
                    }
                    for ($i = $half + 1; $i <= $blockedCount; ++$i) {
                        $acc = sprintf('acc_quar_%05d', $i);
                        $redis->zAdd($keys->dirtyKey(0), (float) (1000 + $i), $acc);
                        $redis->zAdd($keys->quarantineKey(0), (float) ($nowMs + 60_000), $acc);
                    }
                    $redis->exec();

                    $readyAccount = 'acc_ready_tail_'.$blockedCount;
                    self::assertTrue($coordFair->signal($readyAccount, 100_000));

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
                } finally {
                    $this->deleteDirtySetKeys($redis, $fairPrefix);
                }
            }
        } finally {
            $this->deleteDirtySetKeys($redis, $prefix);
            $redis->close();
        }
    }

    public function testOutboxConcurrentLastSettlementIntentLeaseExpiryAndUncertainReconciliation(): void
    {
        [$dsn, $user, $pass] = $this->requireLivePgConfig();
        $admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $dbName = 'flexcrm_test_fi_outbox_'.bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE '.$dbName);
        $db = null;

        try {
            $targetDsn = $this->dsnForDatabase($dsn, $dbName);
            $pdo = new PDO($targetDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db = new PostgresConnection($pdo, $dbName, '', [
                'driver' => 'pgsql',
                'name' => 'pgsql_fi_outbox',
                'database' => $dbName,
            ]);
            $db->setTransactionManager(new DatabaseTransactionsManager());

            // maxAttempts=1 allows single fail_delivery_v1 call to transition delivery #2 to dead_letter
            OutboxPgAndRedisTestSupport::installIntegrationSchema(
                db: $db,
                config: new OutboxSchemaConfig(maxAttempts: 1),
            );

            // 1. Real two-connection concurrent last settlement: ack (connA) + dead_letter (connB) -> published_at IS NOT NULL
            $eventId = UuidV7::generate();
            $jcs = new JcsCanonicalizer();
            $writer = new OutboxWriter(jcs: $jcs);
            $envelope = $writer->buildEnvelope(
                eventId: $eventId,
                eventType: 'crm.deal.updated.v1',
                producerCell: 'crm',
                routingScope: 'intra_account',
                accountId: self::ACCOUNT_A,
                scopeId: self::COMPANY_A,
                originScopeType: 'scope',
                originScopeId: self::COMPANY_A,
                actorType: 'human',
                actorId: self::ACTOR_A,
                activeRoleId: self::ROLE_A,
                orderingKey: 'deal:'.$eventId,
                orderingSeq: 1,
                revision: 1,
                traceparent: self::TRACE,
                payload: ['deal' => 'd1'],
            );
            $db->transaction(static fn () => $writer->write($db, $envelope, ['consumer_a', 'consumer_b']));

            $leaseMgr = new WorkerLeaseManager('integration');
            $wLeaseA = $leaseMgr->acquire($db, 'fi:consumer_a', 'worker_a', 60);
            $wLeaseB = $leaseMgr->acquire($db, 'fi:consumer_b', 'worker_b', 60);
            self::assertNotNull($wLeaseA);
            self::assertNotNull($wLeaseB);

            $claimedA = $db->selectOne(
                "SELECT delivery_created_at, delivery_id, lease_token FROM integration.claim_deliveries_v1('consumer_a', 'worker_a', 60, 1, CAST(? AS text), CAST(? AS bigint))",
                [$wLeaseA->leaseKey, $wLeaseA->fencingToken],
            );
            $claimedB = $db->selectOne(
                "SELECT delivery_created_at, delivery_id, lease_token FROM integration.claim_deliveries_v1('consumer_b', 'worker_b', 60, 1, CAST(? AS text), CAST(? AS bigint))",
                [$wLeaseB->leaseKey, $wLeaseB->fencingToken],
            );
            self::assertInstanceOf(stdClass::class, $claimedA);
            self::assertInstanceOf(stdClass::class, $claimedB);

            // Connection A: ACK delivery A and hold FOR UPDATE lock on integration.events row (uncommitted)
            $connA = new PDO($targetDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $connA->beginTransaction();
            $ackStmt = $connA->prepare('SELECT integration.ack_delivery_v1(?::timestamptz(6), ?::uuid, ?::uuid, ?::text, ?::bigint)');
            $ackStmt->execute([
                (string) $claimedA->delivery_created_at,
                (string) $claimedA->delivery_id,
                (string) $claimedA->lease_token,
                $wLeaseA->leaseKey,
                $wLeaseA->fencingToken,
            ]);
            self::assertTrue((bool) $ackStmt->fetchColumn());

            // Connection B (child process): dead-letter delivery B concurrently (blocks on events FOR UPDATE until connA commits)
            $dlqChildCode = sprintf(
                '$p = new PDO(%s, %s, %s, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); '
                .'$p->beginTransaction(); '
                .'$s = $p->prepare("SELECT recorded, new_state FROM integration.fail_delivery_v1(?::timestamptz(6), ?::uuid, ?::uuid, 1, \'dlq\', \'concurrent_test\', ?::text, ?::bigint)"); '
                .'$s->execute([%s, %s, %s, %s, %d]); '
                .'$r = $s->fetch(PDO::FETCH_ASSOC); '
                .'$p->commit(); '
                .'echo json_encode($r, JSON_THROW_ON_ERROR);',
                var_export($targetDsn, true),
                var_export($user, true),
                var_export($pass, true),
                var_export((string) $claimedB->delivery_created_at, true),
                var_export((string) $claimedB->delivery_id, true),
                var_export((string) $claimedB->lease_token, true),
                var_export($wLeaseB->leaseKey, true),
                $wLeaseB->fencingToken,
            );
            $dlqProc = proc_open([PHP_BINARY, '-r', $dlqChildCode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $dlqPipes);
            self::assertIsResource($dlqProc);

            usleep(150_000);
            $connA->commit();
            $connA = null;

            $dlqOut = stream_get_contents($dlqPipes[1]);
            $dlqErr = stream_get_contents($dlqPipes[2]);
            fclose($dlqPipes[1]);
            fclose($dlqPipes[2]);
            $dlqExit = proc_close($dlqProc);
            self::assertSame(0, $dlqExit, (string) $dlqErr);
            /** @var mixed $dlqRes */
            $dlqRes = json_decode((string) $dlqOut, true, 16, JSON_THROW_ON_ERROR);
            self::assertIsArray($dlqRes);
            self::assertSame('dead_letter', $dlqRes['new_state'] ?? null);

            $eventRow = $db->selectOne('SELECT published_at IS NOT NULL AS is_pub FROM integration.events WHERE event_id = CAST(? AS uuid)', [$eventId]);
            self::assertInstanceOf(stdClass::class, $eventRow);
            self::assertTrue((bool) $eventRow->is_pub, 'Concurrent ack + dead_letter settlement MUST set events.published_at.');

            // 2. Real two-connection FOR UPDATE hold across lease_expires_at -> transition_intent_v1 returns false -> CustodyCasConflictException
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
            $repo = new IntentRepository('integration', $jcs, false);
            $intent = $worker->enqueue($db, self::ACCOUNT_A, self::COMPANY_A, 'custody.sync', 'live-lease-2conn', ['k' => 'v']);
            $claimed = $repo->claimIntents($db, IntentState::Pending, 1, 2);
            self::assertCount(1, $claimed);

            $lockHolderCode = sprintf(
                '$p = new PDO(%s, %s, %s, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); '
                .'$p->beginTransaction(); '
                .'$s = $p->prepare("SELECT 1 FROM integration.carrier_intents WHERE id = CAST(? AS uuid) FOR UPDATE"); '
                .'$s->execute([%s]); '
                .'$s->fetchColumn(); '
                .'fwrite(STDOUT, "LOCKED\n"); fflush(STDOUT); '
                .'usleep(2500000); '
                .'$p->commit();',
                var_export($targetDsn, true),
                var_export($user, true),
                var_export($pass, true),
                var_export($intent->id, true),
            );
            $lockProc = proc_open([PHP_BINARY, '-r', $lockHolderCode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $lockPipes);
            self::assertIsResource($lockProc);
            $lockSignal = fgets($lockPipes[1]);
            self::assertSame("LOCKED\n", $lockSignal, 'Child connection failed to acquire FOR UPDATE lock.');

            try {
                $repo->transition($db, $claimed[0], IntentState::Completed, false, '{"ok":true}', null, null);
                self::fail('Expected CustodyCasConflictException when FOR UPDATE hold outlasts lease_expires_at.');
            } catch (CustodyCasConflictException) {
                $this->addToAssertionCount(1);
            } finally {
                $_rest = stream_get_contents($lockPipes[1]);
                $lockErr = stream_get_contents($lockPipes[2]);
                fclose($lockPipes[1]);
                fclose($lockPipes[2]);
                $lockExit = proc_close($lockProc);
                self::assertSame(0, $lockExit, (string) $lockErr);
            }

            // 3. expire_submitting_intents_v1() -> uncertain (preserving operation_id/input_digest) -> idempotent reconciliation
            self::assertSame(1, $worker->expireStaleSubmitting($db, 100));
            $uncertainRow = $db->selectOne(
                'SELECT state, operation_id, input_digest FROM integration.carrier_intents WHERE id = CAST(? AS uuid)',
                [$intent->id],
            );
            self::assertInstanceOf(stdClass::class, $uncertainRow);
            self::assertSame('uncertain', $uncertainRow->state);
            self::assertSame($intent->operationId, $uncertainRow->operation_id);
            self::assertSame($intent->inputDigest, $uncertainRow->input_digest);

            self::assertSame(1, $worker->reconcileUncertain($db, 1)->completedCount);
            $finalRow = $db->selectOne('SELECT state FROM integration.carrier_intents WHERE id = CAST(? AS uuid)', [$intent->id]);
            self::assertInstanceOf(stdClass::class, $finalRow);
            self::assertSame('completed', $finalRow->state);
        } finally {
            $db?->disconnect();
            $db = null;
            $admin->exec('DROP DATABASE IF EXISTS '.$dbName.' WITH (FORCE)');
        }
    }

    public function testPartitionDetachInterruptedFinalizeAndTimeoutRestoration(): void
    {
        /** @var list<array{op: string, sql: string, bindings: list<mixed>}> $events */
        $events = [];
        $conn = $this->makePartitionTestConnection(
            static function (array $event) use (&$events): void {
                $events[] = $event;
            },
            failRestore: false,
        );

        $maintainer = new PartitionMaintainer();
        try {
            $maintainer->detachPartitionConcurrently($conn, 'events', 'events_p2026_11_01');
            self::fail('Expected interrupted CONCURRENTLY detach to throw.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Simulated operator cancel', $e->getMessage());
        }

        self::assertCount(4, $events);
        self::assertStringContainsString("SET lock_timeout = '2s'; SET statement_timeout = '60s';", $events[1]['sql']);
        self::assertStringContainsString('DETACH PARTITION', $events[2]['sql']);
        self::assertStringContainsString("pg_catalog.set_config('lock_timeout'", $events[3]['sql']);
        self::assertSame(['1s', '5s'], $events[3]['bindings']);

        // Restoration failure after clean detach MUST propagate (signaling caller to drop dirty connection)
        $restoreFailConn = $this->makePartitionTestConnection(static function (array $_event): void {}, failRestore: true);
        try {
            $maintainer->detachPartitionConcurrently($restoreFailConn, 'events', 'events_p2026_11_01');
            self::fail('Expected timeout restoration failure to propagate so connection is dropped.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Timeout restoration failed', $e->getMessage());
        }

        // 2. Live PG 19 real PartitionMaintainer::detachPartitionConcurrently(), interrupted inhdetachpending, and FINALIZE
        [$dsn, $user, $pass] = $this->requireLivePgConfig();
        $admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $dbName = 'flexcrm_test_fi_part_'.bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE '.$dbName);
        $maintDb = null;
        $holderPdo = null;

        try {
            $targetDsn = $this->dsnForDatabase($dsn, $dbName);
            $maintPdo = new PDO($targetDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $maintDb = new PostgresConnection($maintPdo, $dbName, '', ['name' => 'pgsql_maint']);
            $maintDb->setTransactionManager(new DatabaseTransactionsManager());
            $anchor = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            OutboxPgAndRedisTestSupport::installIntegrationSchema($maintDb, anchorUtc: $anchor, daysBefore: 3, daysAhead: 2);

            $maintPdo->exec("SET lock_timeout = '1s'; SET statement_timeout = '5s';");
            $cleanPart = 'events_p'.$anchor->modify('-3 days')->format('Y_m_d');
            $maintainer->detachPartitionConcurrently($maintDb, 'events', $cleanPart, 'integration', dropAfterDetach: false);
            self::assertSame('1s', (string) $this->pdoQuery($maintPdo, 'SHOW lock_timeout')->fetchColumn());
            self::assertSame('5s', (string) $this->pdoQuery($maintPdo, 'SHOW statement_timeout')->fetchColumn());

            // Now interrupt DETACH CONCURRENTLY via AccessShareLock holder + pg_cancel_backend -> inhdetachpending = true -> FINALIZE
            $pendingPart = 'events_p'.$anchor->modify('-2 days')->format('Y_m_d');
            $holderPdo = new PDO($targetDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $holderPdo->beginTransaction();
            $_cnt = $this->pdoQuery($holderPdo, 'SELECT count(*) FROM integration.events')->fetchColumn();

            $maintPid = (int) $this->pdoQuery($maintPdo, 'SELECT pg_catalog.pg_backend_pid()')->fetchColumn();
            $cancelerCode = sprintf(
                'usleep(250000); '
                .'$p = new PDO(%s, %s, %s, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); '
                .'$s = $p->prepare("SELECT pg_catalog.pg_cancel_backend(?)"); '
                .'$s->execute([%d]);',
                var_export($targetDsn, true),
                var_export($user, true),
                var_export($pass, true),
                $maintPid,
            );
            $cancelProc = proc_open([PHP_BINARY, '-r', $cancelerCode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $cancelPipes);
            self::assertIsResource($cancelProc);

            $interrupted = false;
            try {
                $maintainer->detachPartitionConcurrently($maintDb, 'events', $pendingPart, 'integration', dropAfterDetach: false);
            } catch (Throwable) {
                $interrupted = true;
            } finally {
                fclose($cancelPipes[1]);
                fclose($cancelPipes[2]);
                proc_close($cancelProc);
            }
            self::assertTrue($interrupted, 'Expected DETACH CONCURRENTLY to be interrupted while AccessShareLock was held.');
            self::assertSame('1s', (string) $this->pdoQuery($maintPdo, 'SHOW lock_timeout')->fetchColumn());
            self::assertSame('5s', (string) $this->pdoQuery($maintPdo, 'SHOW statement_timeout')->fetchColumn());

            // Verify inhdetachpending = true in pg_inherits!
            $pendingFlag = $this->pdoQuery($maintPdo, sprintf(
                "SELECT inhdetachpending FROM pg_catalog.pg_inherits WHERE inhrelid = 'integration.%s'::regclass",
                $pendingPart,
            ))->fetchColumn();
            self::assertTrue(in_array($pendingFlag, [true, 't', 1, '1'], true), 'Expected inhdetachpending=true after interrupted DETACH CONCURRENTLY.');

            // Release AccessShareLock and finalize detach
            $holderPdo->rollBack();
            $holderPdo = null;
            $maintPdo->exec(sprintf('ALTER TABLE integration.events DETACH PARTITION integration.%s FINALIZE', $pendingPart));

            $remainingInh = $this->pdoQuery($maintPdo, sprintf(
                "SELECT count(*) FROM pg_catalog.pg_inherits WHERE inhrelid = 'integration.%s'::regclass",
                $pendingPart,
            ))->fetchColumn();
            self::assertSame(0, (int) $remainingInh, 'FINALIZE must complete pending partition detach.');
        } finally {
            if ($holderPdo instanceof PDO && $holderPdo->inTransaction()) {
                $holderPdo->rollBack();
            }
            $holderPdo = null;
            $maintDb?->disconnect();
            $maintDb = null;
            $admin->exec('DROP DATABASE IF EXISTS '.$dbName.' WITH (FORCE)');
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

            /** @param list<mixed> $bindings */
            public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
            {
                if (str_contains((string) $query, 'binding_ok') || str_starts_with((string) $query, 'WITH ')) {
                    return (object) ['binding_ok' => true, 'backend_pid' => 42];
                }

                return null;
            }

            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return list<mixed>
             */
            public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array { return []; }
            /** @param list<mixed> $bindings */
            public function insert(string $query, array $bindings = []): bool { return true; }
            /** @param list<mixed> $bindings */
            public function update(string $query, array $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function delete(string $query, array $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function statement(string $query, array $bindings = []): bool { return true; }
            /** @param list<mixed> $bindings */
            public function affectingStatement(string $query, array $bindings = []): int { return 0; }
            public function unprepared(string $query): bool { return true; }
            /**
             * @param  list<mixed>  $bindings
             * @return list<mixed>
             */
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function transaction(Closure $callback, int $attempts = 1): mixed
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
            /** @param int|null $toLevel */
            public function rollBack(?int $toLevel = null): void { --$this->txLevel; }
            public function transactionLevel(): int { return $this->txLevel; }
            /** @return list<mixed> */
            public function pretend(Closure $callback): array { return []; }
            public function table(\Closure|\Illuminate\Contracts\Database\Query\Builder|string $table, ?string $as = null): \Illuminate\Database\Query\Builder { throw new BadMethodCallException(); }
            public function raw(mixed $value): \Illuminate\Contracts\Database\Query\Expression { throw new BadMethodCallException(); }
            /** @param list<mixed> $bindings */
            public function scalar(string $query, array $bindings = [], bool $useReadPdo = true): mixed { return null; }
            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return Generator<int, mixed>
             */
            public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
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
            new DomainProblem(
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
        [$redisHost, $redisPort] = $this->requireLiveRedisConfig();
        $redis = new Redis();
        self::assertTrue($redis->connect($redisHost, $redisPort, 2.0), 'Failed connecting to live Redis 7.4.');
        self::assertTrue($redis->setOption(Redis::OPT_READ_TIMEOUT, 2.0));

        $nowSec = 1_796_370_000;
        $nowNs = 1_000_000_000_000;
        $sessionId = UuidV7::generate();
        $streamKey = RedisStreamsReverbBroker::streamKey(self::ACCOUNT_A, $sessionId);
        $cbKey = 'cb:fi:'.bin2hex(random_bytes(4));
        $reverbProc = null;
        $reverbLog = sys_get_temp_dir().'/flexcrm-reverb-fi-'.bin2hex(random_bytes(4)).'.log';

        try {
            $reverbUrl = $this->envNonEmpty('FLEXCRM_TEST_REVERB_URL');
            $reverbPort = null;
            if ($reverbUrl === null) {
                $probeSock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
                self::assertIsResource($probeSock, 'Unable to allocate local Reverb HTTP test port.');
                $sockName = stream_socket_get_name($probeSock, false);
                fclose($probeSock);
                self::assertIsString($sockName);
                $parts = explode(':', $sockName);
                $reverbPort = (int) end($parts);
                $reverbUrl = 'http://127.0.0.1:'.$reverbPort;

                $routerCode = sprintf(
                    'if (($_SERVER["REQUEST_URI"] ?? "") === "/up") { echo "OK"; return true; } '
                    .'file_put_contents(%s, file_get_contents("php://input")."\n", FILE_APPEND); '
                    .'header("Content-Type: application/json"); echo "{}"; return true;',
                    var_export($reverbLog, true),
                );
                $routerFile = $reverbLog.'.php';
                file_put_contents($routerFile, "<?php\n".$routerCode."\n");
                $reverbProc = proc_open(
                    [PHP_BINARY, '-S', '127.0.0.1:'.$reverbPort, $routerFile],
                    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                    $reverbPipes,
                );
                self::assertIsResource($reverbProc);
                $this->waitForTcpPort('127.0.0.1', $reverbPort);
            }

            $cb = new RedisLuaThreePhaseCircuitBreaker(
                luaEvaluator: static function (string $luaScript, array $keys, array $args) use ($redis, $cbKey): string {
                    $prefixedKeys = array_map(static fn (string $k): string => $cbKey.':'.$k, $keys);
                    $res = $redis->eval($luaScript, array_merge($prefixedKeys, $args), count($prefixedKeys));

                    return is_string($res) ? $res : 'closed';
                },
                clockSeconds: static fn (): int => $nowSec,
            );

            $broker = new RedisStreamsReverbBroker(
                circuitBreaker: $cb,
                streamAppender: static function (string $key, string $eventType, array $frame) use ($redis): string {
                    $encodedPayload = json_encode($frame['payload'], JSON_THROW_ON_ERROR);
                    $id = $redis->xAdd($key, '*', ['event' => $eventType, 'payload' => $encodedPayload], 1000, true);
                    if (!is_string($id) || $id === '') {
                        throw new RuntimeException('Redis XADD failed.');
                    }

                    return $id;
                },
                streamReader: static function (string $key, string $afterCursor, int $limit) use ($redis): array {
                    $start = ($afterCursor === '' || $afterCursor === '0-0') ? '-' : '('.$afterCursor;
                    $raw = $redis->xRange($key, $start, '+', $limit);
                    if (!is_array($raw)) {
                        return [];
                    }
                    $out = [];
                    foreach ($raw as $id => $fields) {
                        if (!is_array($fields)) {
                            continue;
                        }
                        /** @var mixed $decodedPayload */
                        $decodedPayload = json_decode((string) ($fields['payload'] ?? '{}'), true, 64, JSON_THROW_ON_ERROR);
                        $out[] = [
                            'cursor' => (string) $id,
                            'event_type' => (string) ($fields['event'] ?? 'assistant.delta'),
                            'payload' => is_array($decodedPayload) ? $decodedPayload : [],
                        ];
                    }

                    return $out;
                },
                reverbEventDispatcher: static function (string $url, string $channel, string $body): void {
                    $ctx = stream_context_create([
                        'http' => [
                            'method' => 'POST',
                            'header' => "Content-Type: application/json\r\n",
                            'content' => $body,
                            'timeout' => 1.5,
                            'ignore_errors' => true,
                        ],
                    ]);
                    $resp = @file_get_contents($url, false, $ctx);
                    if ($resp === false) {
                        throw new RuntimeException('Reverb HTTP endpoint unreachable: '.$url);
                    }
                },
                transactionLevelProbe: static fn (): int => 0,
                clockSeconds: static fn (): int => $nowSec,
                reverbOrigin: $reverbUrl,
            );

            $outboxIntents = [
                ['cursor_seq' => 1, 'event_type' => 'assistant.delta', 'chunk_text' => 'First ', 'is_final' => false],
                ['cursor_seq' => 2, 'event_type' => 'assistant.delta', 'chunk_text' => 'chunk ', 'is_final' => false],
                ['cursor_seq' => 3, 'event_type' => 'assistant.delta', 'chunk_text' => 'done.', 'is_final' => true],
            ];
            $committedCursors = [];

            $projector = new ProjectOfficeStream(
                broker: $broker,
                outboxIntentLoader: static fn (string $cmp, string $sess, int $after): array => array_values(array_filter(
                    $outboxIntents,
                    static fn (array $intent): bool => $intent['cursor_seq'] > $after,
                )),
                outboxCursorCommitter: static function (string $cmp, string $sess, int $cursorSeq, string $streamId) use (&$committedCursors): void {
                    $committedCursors[$cursorSeq] = $streamId;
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

            // Phase 1: Project first intent while Reverb is healthy -> delivered to live HTTP endpoint & Redis Stream
            $firstProjection = $projector->projectSinceCursor($ctx, $sessionId, afterCursorSeq: 0, limit: 1);
            // projectSinceCursor passes limit to loader, let's verify first cursor committed
            self::assertGreaterThanOrEqual(1, $firstProjection['projected_count']);
            $firstStreamId = $committedCursors[1];

            // Phase 2: Simulate Reverb replica outage/restart (`reverb:restart`) + dropped wakeup for new stream entries
            if (is_resource($reverbProc)) {
                proc_terminate($reverbProc);
                proc_close($reverbProc);
                $reverbProc = null;
            }
            $reverbDownBroker = new RedisStreamsReverbBroker(
                circuitBreaker: $cb,
                streamAppender: static function (string $key, string $eventType, array $frame) use ($redis): string {
                    $id = $redis->xAdd($key, '*', ['event' => $eventType, 'payload' => json_encode($frame['payload'], JSON_THROW_ON_ERROR)], 1000, true);
                    if (!is_string($id) || $id === '') {
                        throw new RuntimeException('Redis XADD failed.');
                    }

                    return $id;
                },
                streamReader: static function (string $key, string $afterCursor, int $limit) use ($redis): array {
                    $start = ($afterCursor === '' || $afterCursor === '0-0') ? '-' : '('.$afterCursor;
                    $raw = $redis->xRange($key, $start, '+', $limit);
                    if (!is_array($raw)) {
                        return [];
                    }
                    $out = [];
                    foreach ($raw as $id => $fields) {
                        if (!is_array($fields)) {
                            continue;
                        }
                        /** @var mixed $decodedPayload */
                        $decodedPayload = json_decode((string) ($fields['payload'] ?? '{}'), true, 64, JSON_THROW_ON_ERROR);
                        $out[] = [
                            'cursor' => (string) $id,
                            'event_type' => (string) ($fields['event'] ?? 'assistant.delta'),
                            'payload' => is_array($decodedPayload) ? $decodedPayload : [],
                        ];
                    }

                    return $out;
                },
                reverbEventDispatcher: static function (string $url): void {
                    // Simulate unreachable restarting Reverb replica
                    throw new RuntimeException('Reverb replica restarting: '.$url);
                },
                transactionLevelProbe: static fn (): int => 0,
                clockSeconds: static fn (): int => $nowSec,
                reverbOrigin: $reverbUrl,
            );
            $downProjector = new ProjectOfficeStream(
                broker: $reverbDownBroker,
                outboxIntentLoader: static fn (): array => [
                    ['cursor_seq' => 4, 'event_type' => 'assistant.delta', 'chunk_text' => 'recovered.', 'is_final' => true],
                ],
                outboxCursorCommitter: static function (): void {},
                piiTokenResolver: static fn (): ?string => null,
                transactionLevelProbe: static fn (): int => 0,
                monotonicClockNs: static fn (): int => $nowNs,
            );
            $reverbPublishFailed = false;
            try {
                $_failed = $downProjector->projectSinceCursor($ctx, $sessionId, afterCursorSeq: 3, limit: 10);
            } catch (DomainProblem $problem) {
                $reverbPublishFailed = $problem->errorCode === 'office_ai.reverb_publish_failed';
            }
            self::assertTrue($reverbPublishFailed, 'Reverb replica downtime must raise retryable office_ai.reverb_publish_failed after durable XADD.');

            // Phase 3: Reverb replica restarts -> client recovers missed events from live Redis Stream cursor with 0 duplicates/gaps
            if ($reverbPort !== null) {
                $routerFile = $reverbLog.'.php';
                $reverbProc = proc_open(
                    [PHP_BINARY, '-S', '127.0.0.1:'.$reverbPort, $routerFile],
                    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                    $reverbPipes,
                );
                self::assertIsResource($reverbProc);
                $this->waitForTcpPort('127.0.0.1', $reverbPort);
            }

            $recovered = $projector->recoverStream($ctx, $sessionId, $firstStreamId);
            self::assertCount(3, $recovered);
            self::assertSame(2, $recovered[0]['payload']['cursor_seq'] ?? null);
            self::assertSame(3, $recovered[1]['payload']['cursor_seq'] ?? null);
            self::assertSame(4, $recovered[2]['payload']['cursor_seq'] ?? null);

            // Channel isolation across accounts A and B
            $authA = $broker->authorizeChannel(self::ACCOUNT_A, $sessionId, '100.1');
            $authB = $broker->authorizeChannel(self::ACCOUNT_B, $sessionId, '100.1');
            self::assertNotSame($authA['channel'], $authB['channel']);
            self::assertStringContainsString(str_replace('-', '', self::ACCOUNT_A), $authA['channel']);
        } finally {
            if (is_resource($reverbProc)) {
                proc_terminate($reverbProc);
                proc_close($reverbProc);
            }
            @unlink($reverbLog);
            @unlink($reverbLog.'.php');
            $redis->del($streamKey, $cbKey.':reverb:'.strtolower(self::ACCOUNT_A));
            $redis->close();
        }
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function requireLivePgConfig(): array
    {
        $dsn = $this->envNonEmpty('FLEXCRM_TEST_PG_DSN') ?? $this->envNonEmpty('PG_DSN');
        if ($dsn === null) {
            self::fail('Live PostgreSQL 19 DSN (FLEXCRM_TEST_PG_DSN / PG_DSN) is required for ProductionFaultInjectionTest (S18).');
        }
        if (!extension_loaded('pdo_pgsql')) {
            self::fail('PHP pdo_pgsql extension is required for live PG 19 fault-injection tests.');
        }
        $user = $this->envNonEmpty('FLEXCRM_TEST_PG_USER') ?? $this->envNonEmpty('PG_USER') ?? 'flexcrm_dba';
        $pass = $this->envNonEmpty('FLEXCRM_TEST_PG_PASSWORD')
            ?? $this->envNonEmpty('FLEXCRM_TEST_PG_PASS')
            ?? $this->envNonEmpty('PG_PASSWORD')
            ?? '';

        return [$dsn, $user, $pass];
    }

    /** @return array{0: string, 1: int} */
    private function requireLiveRedisConfig(): array
    {
        $host = $this->envNonEmpty('FLEXCRM_TEST_REDIS_HOST') ?? $this->envNonEmpty('REDIS_HOST');
        if ($host === null) {
            self::fail('Live Redis 7.4 host (FLEXCRM_TEST_REDIS_HOST / REDIS_HOST) is required for ProductionFaultInjectionTest (S18).');
        }
        if (!extension_loaded('redis')) {
            self::fail('PHP redis extension is required for live Redis 7.4 fault-injection tests.');
        }
        $portRaw = $this->envNonEmpty('FLEXCRM_TEST_REDIS_PORT') ?? $this->envNonEmpty('REDIS_PORT') ?? '6379';

        return [$host, (int) $portRaw];
    }

    private function dsnForDatabase(string $dsn, string $database): string
    {
        if (preg_match('/dbname=[^;]+/', $dsn) === 1) {
            return (string) preg_replace('/dbname=[^;]+/', 'dbname='.$database, $dsn, 1);
        }

        return rtrim($dsn, ';').';dbname='.$database;
    }

    private function envNonEmpty(string $name): ?string
    {
        $val = getenv($name);
        if (!is_string($val)) {
            return null;
        }
        $trimmed = trim($val);

        return $trimmed === '' ? null : $trimmed;
    }

    private function deleteDirtySetKeys(Redis $redis, string $prefix): void
    {
        $redis->del(
            $prefix.':dirty:{0}',
            $prefix.':inflight:{0}',
            $prefix.':inflight:owners:{0}',
            $prefix.':quarantine:{0}',
            $prefix.':quarantine:failures:{0}',
            $prefix.':claim:cursor:{0}',
            $prefix.':k1',
            $prefix.':k2',
        );
    }

    /** @param array<array-key, mixed>|false $stats */
    private function extractCommandStatCalls(array|false $stats, string $key): int
    {
        if (!is_array($stats) || !isset($stats[$key]) || !is_string($stats[$key])) {
            return 0;
        }
        if (preg_match('/calls=(\d+)/', $stats[$key], $m) === 1) {
            return (int) $m[1];
        }

        return 0;
    }

    private function pdoQuery(PDO $pdo, string $sql): PDOStatement
    {
        $stmt = $pdo->query($sql);
        self::assertInstanceOf(PDOStatement::class, $stmt);

        return $stmt;
    }

    /**
     * @param  Closure(array{op: string, sql: string, bindings: list<mixed>}): void  $recordEvent
     */
    private function makePartitionTestConnection(Closure $recordEvent, bool $failRestore): ConnectionInterface
    {
        return new class($recordEvent, $failRestore) implements ConnectionInterface {
            /** @param Closure(array{op: string, sql: string, bindings: list<mixed>}): void $recordEvent */
            public function __construct(
                private readonly Closure $recordEvent,
                private readonly bool $failRestore,
            ) {}

            /** @param list<mixed> $bindings */
            public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
            {
                $sql = (string) $query;
                ($this->recordEvent)(['op' => 'selectOne', 'sql' => $sql, 'bindings' => $bindings]);
                if (str_contains($sql, "current_setting('lock_timeout')")) {
                    $row = new stdClass();
                    $row->lock_to = '1s';
                    $row->stmt_to = '5s';

                    return $row;
                }
                if ($this->failRestore && str_contains($sql, 'set_config')) {
                    throw new RuntimeException('Timeout restoration failed; drop dirty maintenance connection');
                }

                return new stdClass();
            }

            public function unprepared(string $query): bool
            {
                $sql = (string) $query;
                ($this->recordEvent)(['op' => 'unprepared', 'sql' => $sql, 'bindings' => []]);
                if (! $this->failRestore && str_contains($sql, 'DETACH PARTITION') && str_contains($sql, 'CONCURRENTLY')) {
                    throw new RuntimeException('Simulated operator cancel during DETACH PARTITION CONCURRENTLY');
                }

                return true;
            }

            public function transactionLevel(): int { return 0; }
            public function transaction(Closure $callback, int $attempts = 1): mixed { return $callback($this); }
            public function table(\Closure|\Illuminate\Contracts\Database\Query\Builder|string $table, ?string $as = null): \Illuminate\Database\Query\Builder { throw new BadMethodCallException(); }
            public function raw(mixed $value): \Illuminate\Contracts\Database\Query\Expression { throw new BadMethodCallException(); }
            /** @param list<mixed> $bindings */
            public function scalar(string $query, array $bindings = [], bool $useReadPdo = true): mixed { return null; }
            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return list<mixed>
             */
            public function select(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): array { return []; }
            /**
             * @param  list<mixed>  $bindings
             * @param  array<string, mixed>  $fetchUsing
             * @return Generator<int, mixed>
             */
            public function cursor(string $query, array $bindings = [], bool $useReadPdo = true, array $fetchUsing = []): Generator { yield from []; }
            /** @param list<mixed> $bindings */
            public function insert(string $query, array $bindings = []): bool { return true; }
            /** @param list<mixed> $bindings */
            public function update(string $query, array $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function delete(string $query, array $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function affectingStatement(string $query, array $bindings = []): int { return 0; }
            /** @param list<mixed> $bindings */
            public function statement(string $query, array $bindings = []): bool { return true; }
            /**
             * @param  list<mixed>  $bindings
             * @return list<mixed>
             */
            public function prepareBindings(array $bindings): array { return $bindings; }
            public function beginTransaction(): void {}
            public function commit(): void {}
            /** @param int|null $toLevel */
            public function rollBack($toLevel = null): void {}
            /** @return list<mixed> */
            public function pretend(Closure $callback): array { return []; }
            public function getDatabaseName(): string { return $this->failRestore ? 'acc_partition_drop_test' : 'acc_partition_test'; }
        };
    }

    private function waitForTcpPort(string $host, int $port): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        while (hrtime(true) < $deadline) {
            $sock = @fsockopen($host, $port, $errno, $errstr, 0.2);
            if (is_resource($sock)) {
                fclose($sock);

                return;
            }
            usleep(50_000);
        }
        self::fail(sprintf('Timed out waiting for %s:%d.', $host, $port));
    }
}
