<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Consumer\WorkerLeaseLostException;
use FlexChassis\Outbox\Consumer\WorkerLeaseManager;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\OutboxWriter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * T-06: Out-of-order stream deferrals never exhaust MAX_ATTEMPTS = 12,
 * delivered in sequence upon predecessor arrival, real failures DLQ at 12,
 * and WorkerLeaseManager fence blocks stale workers.
 */
final class OutOfOrderDeferralsTest extends TestCase
{
    public function test_15_out_of_order_deferrals_never_exhaust_attempts_and_deliver_in_order(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_ooo_');
        $db = null;

        try {
            $db = OutboxPgAndRedisTestSupport::postgresConnection($dbName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            $writer = new OutboxWriter();
            $streamKey = 'deal:ooo-stream';

            // Publish seq=2 BEFORE seq=1 arrives.
            $env2 = OutboxFixture::envelope(orderingKey: $streamKey, orderingSeq: 2, payload: ['step' => 2]);
            $receipt2 = $db->transaction(static fn () => $writer->write($db, $env2, ['crm_projection']));

            $consumer = new FencedConsumer(
                enforceOrdering: true,
                deferDelayOverrideSeconds: 0,
            );

            $deliveredSeqs = [];
            $handler = new class($deliveredSeqs) implements ConsumerHandlerInterface
            {
                /** @param list<int> $seqs */
                public function __construct(private array &$seqs) {}

                public function consumerName(): string
                {
                    return 'crm_projection';
                }

                public function handle(ConsumedDelivery $delivery): void
                {
                    $this->seqs[] = $delivery->envelope->orderingSeq;
                }
            };

            // Defer seq=2 fifteen times (> MAX_ATTEMPTS = 12).
            for ($i = 1; $i <= 15; $i++) {
                $res = $consumer->consumeBatch($db, $handler, 'worker-t06', 10);
                $this->assertSame(1, $res->claimedCount);
                $this->assertSame(0, $res->ackedCount);
                $this->assertSame(1, $res->deferredCount);
                $this->assertSame(0, $res->deadLetteredCount);
            }

            $rowAfter15 = $db->selectOne(
                'SELECT state, attempts, out_of_order_deferrals FROM integration.deliveries WHERE event_id = CAST(? AS uuid)',
                [$receipt2->eventId],
            );
            $this->assertNotNull($rowAfter15);
            $this->assertSame('pending', $rowAfter15->state);
            $this->assertSame(0, (int) $rowAfter15->attempts, 'releasedelivery must decrement attempts back to 0.');
            $this->assertSame(15, (int) $rowAfter15->out_of_order_deferrals);
            $this->assertSame([], $deliveredSeqs);

            // Now publish seq=1; next consumeBatch claims [seq=1, seq=2] and delivers strictly in order.
            $env1 = OutboxFixture::envelope(orderingKey: $streamKey, orderingSeq: 1, payload: ['step' => 1]);
            $db->transaction(static fn () => $writer->write($db, $env1, ['crm_projection']));

            $finalBatch = $consumer->consumeBatch($db, $handler, 'worker-t06', 10);
            $this->assertSame(2, $finalBatch->claimedCount);
            $this->assertSame(2, $finalBatch->ackedCount);
            $this->assertSame(0, $finalBatch->deferredCount);
            $this->assertSame([1, 2], $deliveredSeqs);

            $cursor = $db->selectOne(
                "SELECT last_acked_seq FROM integration.consumer_stream_cursors WHERE consumer_name = 'crm_projection' AND stream_key = ?",
                [$streamKey],
            );
            $this->assertSame(2, (int) $cursor->last_acked_seq);

            $inboxCount = (int) $db->selectOne("SELECT count(*) AS cnt FROM integration.carrier_inbox WHERE consumer_name = 'crm_projection'")->cnt;
            $this->assertSame(2, $inboxCount);
        } finally {
            $db?->disconnect();
            $db = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
        }
    }

    public function test_real_handler_failures_dead_letter_at_12_and_replay_restores_pending_with_fenced_lease_protection(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_dlq_');
        $db = null;

        try {
            $db = OutboxPgAndRedisTestSupport::postgresConnection($dbName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            $writer = new OutboxWriter();
            $env = OutboxFixture::envelope(orderingKey: 'deal:dlq', orderingSeq: 1, payload: ['boom' => true]);
            $db->transaction(static fn () => $writer->write($db, $env, ['webhook_sender']));

            $consumer = new FencedConsumer(
                enforceOrdering: true,
                retryDelayOverrideSeconds: 0,
            );

            $alwaysFails = new class implements ConsumerHandlerInterface
            {
                public function consumerName(): string
                {
                    return 'webhook_sender';
                }

                public function handle(ConsumedDelivery $delivery): void
                {
                    throw new RuntimeException('Downstream 502 Bad Gateway');
                }
            };

            for ($attempt = 1; $attempt <= FencedConsumer::MAX_ATTEMPTS; $attempt++) {
                $res = $consumer->consumeBatch($db, $alwaysFails, 'worker-dlq', 10);
                $this->assertSame(1, $res->claimedCount);
                $this->assertSame(1, $res->failedCount);
                if ($attempt < FencedConsumer::MAX_ATTEMPTS) {
                    $this->assertSame(0, $res->deadLetteredCount);
                } else {
                    $this->assertSame(1, $res->deadLetteredCount);
                }
            }

            $dlqRow = $db->selectOne('SELECT id, state, attempts, dlq_reason, last_error_detail FROM integration.deliveries');
            $this->assertSame('dead_letter', $dlqRow->state);
            $this->assertSame(12, (int) $dlqRow->attempts);
            $this->assertSame('consumer_handler_failed', $dlqRow->dlq_reason);
            $this->assertStringContainsString('Downstream 502', (string) $dlqRow->last_error_detail);

            // Replay reopens the event for reconciliation and resets the delivery retry budget.
            $this->assertNotNull($db->selectOne('SELECT published_at FROM integration.events')->published_at);
            $replayed = $db->selectOne(
                'SELECT integration.replay_dlq_v1(ARRAY[CAST(? AS uuid)]::uuid[], NULL, ?) AS cnt',
                [$dlqRow->id, 'incident resolved'],
            );
            $this->assertSame(1, (int) $replayed->cnt);
            $replayedRow = $db->selectOne('SELECT state, attempts FROM integration.deliveries WHERE id = CAST(? AS uuid)', [$dlqRow->id]);
            $this->assertSame('pending', $replayedRow->state);
            $this->assertSame(0, (int) $replayedRow->attempts);
            $this->assertNull($db->selectOne('SELECT published_at FROM integration.events')->published_at);
            $auditCnt = (int) $db->selectOne("SELECT count(*) AS cnt FROM integration.carrier_audit WHERE action = 'replay_dlq'")->cnt;
            $this->assertSame(1, $auditCnt);

            // WorkerLeaseManager SQL fence blocks stale worker claim AND catches mid-handler lease preemption.
            $leaseMgr = new WorkerLeaseManager();
            $lease1 = $leaseMgr->acquire($db, 'consumer:webhook_sender', 'worker-a', 30);
            $this->assertNotNull($lease1);
            $this->assertSame(1, $lease1->fencingToken);

            // Force-expire lease1 so worker-b acquires fencing_token = 2.
            $db->unprepared("UPDATE integration.worker_leases SET expires_at = clock_timestamp() - interval '5 seconds'");
            $lease2 = $leaseMgr->acquire($db, 'consumer:webhook_sender', 'worker-b', 30);
            $this->assertNotNull($lease2);
            $this->assertSame(2, $lease2->fencingToken);
            $this->assertFalse($leaseMgr->isFenceValid($db, $lease1));

            // Stale lease1 is rejected with WorkerLeaseLostException before touching any row.
            $noopHandler = new class implements ConsumerHandlerInterface
            {
                public function consumerName(): string
                {
                    return 'webhook_sender';
                }

                public function handle(ConsumedDelivery $delivery): void {}
            };
            try {
                $consumer->consumeBatch($db, $noopHandler, 'worker-a', 10, $lease1);
                $this->fail('Expected WorkerLeaseLostException when stale lease1 attempts claim.');
            } catch (WorkerLeaseLostException) {
                $this->addToAssertionCount(1);
            }

            $claimed = $consumer->claimBatch($db, 'webhook_sender', 'worker-b', 1, $lease2);
            $this->assertCount(1, $claimed);
            $delivery = $claimed[0]['delivery'];
            $otherLease = $leaseMgr->acquire($db, 'consumer:other', 'worker-b', 30);
            $this->assertNotNull($otherLease);
            $this->assertFalse($consumer->ackDelivery($db, $delivery, $otherLease));

            $db->unprepared("UPDATE integration.deliveries SET lease_expires_at = clock_timestamp() - interval '5 seconds'");
            $this->assertTrue($leaseMgr->isFenceValid($db, $lease2));
            $this->assertFalse($consumer->ackDelivery($db, $delivery));
            foreach ([
                static fn () => $consumer->releaseDelivery($db, $delivery),
                static fn () => $consumer->failDelivery($db, $delivery, new RuntimeException('Downstream error.')),
            ] as $settle) {
                try {
                    $settle();
                    $this->fail('Expired delivery lease must reject settlement.');
                } catch (WorkerLeaseLostException) {
                    $this->addToAssertionCount(1);
                }
            }

            // Mid-handler preemption: acquire lease3, then invalidate lease3 inside handler -> ack throws WorkerLeaseLostException!
            $preemptHandler = new class($db, $leaseMgr) implements ConsumerHandlerInterface
            {
                public function __construct(
                    private readonly \Illuminate\Database\ConnectionInterface $db,
                    private readonly WorkerLeaseManager $leaseMgr,
                ) {}

                public function consumerName(): string
                {
                    return 'webhook_sender';
                }

                public function handle(ConsumedDelivery $delivery): void
                {
                    $this->db->unprepared("UPDATE integration.worker_leases SET expires_at = clock_timestamp() - interval '5 seconds'");
                    $replacement = $this->leaseMgr->acquire($this->db, 'consumer:webhook_sender', 'worker-c', 30);
                    if ($replacement === null || $replacement->fencingToken < 3) {
                        throw new RuntimeException('Expected preemption replacement lease.');
                    }
                }
            };

            $this->expectException(WorkerLeaseLostException::class);
            $consumer->consumeBatch($db, $preemptHandler, 'worker-b', 10, $lease2);
        } finally {
            $db?->disconnect();
            $db = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
        }
    }
}
