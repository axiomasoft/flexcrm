<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\DirtySet\FaultIsolatedWorkerLoop;
use FlexChassis\Outbox\DirtySet\RedisDirtySetCoordinator;
use FlexChassis\Outbox\DirtySet\TenantQuarantinePolicy;
use FlexChassis\Outbox\DirtySet\TenantSliceResult;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\AfterCommitDirtySetPublisher;
use FlexChassis\Outbox\Writer\OutboxWriter;
use PHPUnit\Framework\TestCase;

/**
 * F09: Anti-starvation fairness on live PG 19 + live Redis 8 Dirty-Set ZSET + Lua ZMPOP.
 */
final class OutboxFairnessStarvationTest extends TestCase
{
    public function test_noisy_tenant_10000_backlog_never_starves_small_tenant_across_live_pg_and_redis(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbNoisyName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_noisy_');
        $dbSmallName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_small_');
        $redis = OutboxPgAndRedisTestSupport::redisClient();
        $keyPrefix = 'p14_f09_'.bin2hex(random_bytes(4));

        $accNoisy = UuidV7::generate();
        $accSmall = UuidV7::generate();

        $dbNoisy = null;
        $dbSmall = null;

        try {
            $dbNoisy = OutboxPgAndRedisTestSupport::postgresConnection($dbNoisyName, connectionName: 'p14_noisy');
            $dbSmall = OutboxPgAndRedisTestSupport::postgresConnection($dbSmallName, connectionName: 'p14_small');

            OutboxPgAndRedisTestSupport::installIntegrationSchema($dbNoisy);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($dbSmall);

            $coordinator = new RedisDirtySetCoordinator($redis, shardCount: 1, keyPrefix: $keyPrefix);
            $quarantine = new TenantQuarantinePolicy($redis, shardCount: 1, keyPrefix: $keyPrefix);

            // Seed 10,000 events for acc_noisy in a single DB transaction via SECURITY DEFINER publish_event_v1.
            $companyNoisy = OutboxFixture::COMPANY_A;
            $actor = OutboxFixture::ACTOR_A;
            $role = OutboxFixture::ROLE_A;
            $trace = OutboxFixture::TRACEPARENT;

            $dbNoisy->transaction(static function () use ($dbNoisy, $accNoisy, $companyNoisy, $actor, $role, $trace): void {
                $sql = sprintf(
                    <<<'SQL'
DO $$
DECLARE
    i integer;
    v_payload jsonb := '{"burst":true}'::jsonb;
    v_digest varchar(96) := 'jcs-sha256-v1:' || pg_catalog.encode(pg_catalog.sha256('{"burst":true}'::bytea), 'hex');
BEGIN
    FOR i IN 1..10000 LOOP
        PERFORM integration.publish_event_v1(
            uuidv7(),
            'crm-core',
            'intra_account',
            'crm.deal.stage_changed',
            'noisy:' || ((i - 1) %% 20),
            ((i - 1) / 20) + 1,
            '%s'::uuid,
            '%s'::uuid,
            'company',
            '%s',
            'human',
            '%s'::uuid,
            '%s'::uuid,
            i,
            v_payload,
            v_digest,
            '%s',
            NULL,
            NULL,
            pg_catalog.clock_timestamp(),
            '{}'::jsonb,
            ARRAY['search_index']::text[],
            1
        );
    END LOOP;
END $$;
SQL,
                    $accNoisy,
                    $companyNoisy,
                    $companyNoisy,
                    $actor,
                    $role,
                    $trace,
                );
                $dbNoisy->unprepared($sql);
            });

            // Signaled at T0 = 1_000_000; repeat signals with larger score MUST NOT move acc_noisy back via ZADD NX.
            $this->assertTrue($coordinator->signal($accNoisy, 1_000_000));
            $this->assertFalse($coordinator->signal($accNoisy, 9_999_999));
            $this->assertSame(1_000_000, $coordinator->dirtyScore($accNoisy));

            // Write 5 events for acc_small via AfterCommitDirtySetPublisher (occurredAt ~1_796_032_800_123 > 1_000_000).
            $smallPublisher = new AfterCommitDirtySetPublisher(
                new OutboxWriter(),
                $coordinator,
            );

            $dbSmall->transaction(function () use ($dbSmall, $smallPublisher, $accSmall): void {
                for ($seq = 1; $seq <= 5; $seq++) {
                    $env = OutboxFixture::envelope(
                        accountId: $accSmall,
                        orderingKey: 'small:stream',
                        orderingSeq: $seq,
                        payload: ['seq' => $seq],
                    );
                    $smallPublisher->publish($dbSmall, $env, ['search_index']);
                }
            });

            $smallScore = $coordinator->dirtyScore($accSmall);
            $this->assertNotNull($smallScore);
            $this->assertGreaterThan(1_000_000, $smallScore);

            $consumer = new FencedConsumer(enforceOrdering: true);
            $deliveredByAccount = [$accNoisy => 0, $accSmall => 0];

            $processAccount = static function (string $accountId, int $maxBatch, int $maxSliceMs) use (
                $dbNoisy,
                $dbSmall,
                $accNoisy,
                $consumer,
                &$deliveredByAccount,
            ): TenantSliceResult {
                $targetDb = $accountId === $accNoisy ? $dbNoisy : $dbSmall;
                $handler = new class($deliveredByAccount, $accountId) implements ConsumerHandlerInterface
                {
                    /** @param array<string, int> $counts */
                    public function __construct(
                        private array &$counts,
                        private readonly string $accountId,
                    ) {}

                    public function consumerName(): string
                    {
                        return 'search_index';
                    }

                    public function handle(ConsumedDelivery $delivery): void
                    {
                        $this->counts[$this->accountId] = ($this->counts[$this->accountId] ?? 0) + 1;
                    }
                };

                $batch = $consumer->consumeBatch($targetDb, $handler, 'worker-f09', $maxBatch);

                $remainingRow = $targetDb->selectOne(
                    "SELECT count(*) AS cnt FROM integration.deliveries WHERE consumer_name = 'search_index' AND state = 'pending'"
                );
                $remaining = is_object($remainingRow) ? (int) $remainingRow->cnt : 0;

                return new TenantSliceResult($batch->claimedCount, $remaining > 0);
            };

            $loop = new FaultIsolatedWorkerLoop(
                coordinator: $coordinator,
                quarantine: $quarantine,
                maxBatch: FaultIsolatedWorkerLoop::MAX_BATCH,
                maxSliceMs: FaultIsolatedWorkerLoop::MAX_SLICE_MS,
                tailDelayMs: 50,
            );

            // Slice 1: acc_noisy processes strictly <= 50 and requeues at tail (1_800_000_000_050 > smallScore).
            $step1 = $loop->runOnce($processAccount, 1_800_000_000_000);
            $this->assertSame($accNoisy, $step1->accountId);
            $this->assertSame(50, $step1->processedCount);
            $this->assertTrue($step1->requeuedTail);
            $this->assertSame(1_800_000_000_050, $coordinator->dirtyScore($accNoisy));

            // Slice 2: acc_small is claimed via ZMPOP MIN and finishes 100% without waiting for remaining 9,950 noisy rows.
            $step2 = $loop->runOnce($processAccount, 1_800_000_000_100);
            $this->assertSame($accSmall, $step2->accountId);
            $this->assertSame(5, $step2->processedCount);
            $this->assertFalse($step2->requeuedTail);
            $this->assertNull($coordinator->dirtyScore($accSmall));
            $this->assertNull($coordinator->inflightScore($accSmall));

            $this->assertSame(50, $deliveredByAccount[$accNoisy]);
            $this->assertSame(5, $deliveredByAccount[$accSmall]);

            $smallAcked = (int) $dbSmall->selectOne("SELECT count(*) AS cnt FROM integration.deliveries WHERE state = 'acked'")->cnt;
            $noisyPending = (int) $dbNoisy->selectOne("SELECT count(*) AS cnt FROM integration.deliveries WHERE state = 'pending'")->cnt;
            $this->assertSame(5, $smallAcked);
            $this->assertSame(9950, $noisyPending);
        } finally {
            $raw = OutboxPgAndRedisTestSupport::connectRawRedis();
            $raw->del(
                $keyPrefix.':dirty:0',
                $keyPrefix.':inflight:0',
                $keyPrefix.':quarantine:0',
            );
            $dbNoisy?->disconnect();
            $dbSmall?->disconnect();
            $dbNoisy = null;
            $dbSmall = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbNoisyName);
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbSmallName);
        }
    }
}
