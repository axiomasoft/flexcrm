<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Consumer\WorkerLeaseManager;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Outbox\Writer\OutboxWriter;
use PHPUnit\Framework\TestCase;

/**
 * Mandatory PG 19 regression test for Bug #14:
 * - Out-of-order DLQ in `release_delivery_v1()` closes `events.published_at` when no active
 *   deliveries remain so `sweep_unpublished_events_v1()` returns 0 rows.
 * - Expired `leased` deliveries with `attempts >= 12` swept in `claim_deliveries_v1()` also
 *   close `events.published_at`.
 * - One claim sweeps at most its batch limit of those expired rows; the rest stay leased until a later claim.
 * - When a second `pending` delivery still exists for the same event, `events.published_at` remains NULL.
 */
final class OutOfOrderDlqMarksEventPublishedTest extends TestCase
{
    public function test_out_of_order_dlq_and_claim_expired_dlq_close_events_published_at_only_when_no_active_deliveries_remain(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'e14_bug14_');
        $db = null;

        try {
            $db = OutboxPgAndRedisTestSupport::postgresConnection($dbName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            $writer = new OutboxWriter();
            $maxDeferrals = 3;
            $consumer = new FencedConsumer(
                maxDeferrals: $maxDeferrals,
                enforceOrdering: true,
                deferDelayOverrideSeconds: 0,
            );

            $noopHandler = new class implements ConsumerHandlerInterface
            {
                public function consumerName(): string
                {
                    return 'consumer_a';
                }

                public function handle(ConsumedDelivery $delivery): void {}
            };

            // 1. Single-delivery event with out-of-order gap (seq=2 without seq=1)
            $ev1 = OutboxFixture::envelope(orderingKey: 'stream:single', orderingSeq: 2, payload: ['case' => 1]);
            $db->transaction(static fn () => $writer->write($db, $ev1, ['consumer_a']));

            for ($i = 1; $i <= $maxDeferrals; $i++) {
                $res = $consumer->consumeBatch($db, $noopHandler, 'worker-1', 10);
                $this->assertSame(1, $res->claimedCount);
                $this->assertSame(1, $res->deferredCount);
                $this->assertSame($i === $maxDeferrals ? 1 : 0, $res->deadLetteredCount);
            }

            $dlv1 = $db->selectOne(
                'SELECT state, dlq_reason FROM integration.deliveries WHERE event_id = CAST(? AS uuid)',
                [$ev1->eventId],
            );
            $this->assertSame('dead_letter', $dlv1->state);
            $this->assertSame('out_of_order_timeout', $dlv1->dlq_reason);

            $evRow1 = $db->selectOne(
                'SELECT published_at FROM integration.events WHERE event_id = CAST(? AS uuid)',
                [$ev1->eventId],
            );
            $this->assertNotNull($evRow1->published_at, 'events.published_at MUST be set after out-of-order DLQ.');

            $swept = $db->select('SELECT * FROM integration.sweep_unpublished_events_v1(0, 100)');
            $this->assertCount(0, $swept, 'sweep_unpublished_events_v1 must return 0 rows once event is closed.');

            // 2. Two-delivery event: DLQing consumer_a must NOT close events.published_at while consumer_b is still pending
            $ev2 = OutboxFixture::envelope(orderingKey: 'stream:dual', orderingSeq: 2, payload: ['case' => 2]);
            $db->transaction(static fn () => $writer->write($db, $ev2, ['consumer_a', 'consumer_b']));

            for ($i = 1; $i <= $maxDeferrals; $i++) {
                $consumer->consumeBatch($db, $noopHandler, 'worker-1', 10);
            }

            $evRow2WhilePending = $db->selectOne(
                'SELECT published_at FROM integration.events WHERE event_id = CAST(? AS uuid)',
                [$ev2->eventId],
            );
            $this->assertNull($evRow2WhilePending->published_at, 'events.published_at MUST stay NULL while consumer_b is still pending.');

            // Now force consumer_b delivery into expired leased with attempts = 12 and trigger claim_deliveries_v1() sweep
            $db->update(
                "UPDATE integration.deliveries
                    SET state = 'leased',
                        attempts = 12,
                        lease_expires_at = pg_catalog.clock_timestamp() - interval '5 seconds',
                        lease_token = uuidv7(),
                        lease_holder = 'crashed-worker'
                  WHERE event_id = CAST(? AS uuid)
                    AND consumer_name = 'consumer_b'",
                [$ev2->eventId],
            );

            $leaseMgr = new WorkerLeaseManager();
            $lease = $leaseMgr->acquire($db, 'test:claim:sweep', 'worker-2', 30);
            $this->assertNotNull($lease);
            $claimed = $consumer->claimBatch($db, 'consumer_b', 'worker-2', 10, $lease);
            $this->assertCount(0, $claimed);
            $leaseMgr->release($db, $lease);

            $dlv2b = $db->selectOne(
                "SELECT state, dlq_reason FROM integration.deliveries WHERE event_id = CAST(? AS uuid) AND consumer_name = 'consumer_b'",
                [$ev2->eventId],
            );
            $this->assertSame('dead_letter', $dlv2b->state);
            $this->assertSame('max_attempts_exceeded', $dlv2b->dlq_reason);

            $evRow2Closed = $db->selectOne(
                'SELECT published_at FROM integration.events WHERE event_id = CAST(? AS uuid)',
                [$ev2->eventId],
            );
            $this->assertNotNull($evRow2Closed->published_at, 'claim_deliveries_v1 expired DLQ sweep MUST close events.published_at.');

            // 3. A claim must dead-letter at most `limit` expired max-attempt rows, then close only those events.
            $capLimit = 10;
            $capTotal = 25;
            for ($i = 1; $i <= $capTotal; $i++) {
                $ev = OutboxFixture::envelope(orderingKey: 'stream:cap:'.$i, orderingSeq: 1, payload: ['cap' => $i]);
                $db->transaction(static fn () => $writer->write($db, $ev, ['consumer_cap']));
            }
            $db->update(
                "UPDATE integration.deliveries
                    SET state = 'leased',
                        attempts = 12,
                        lease_expires_at = pg_catalog.clock_timestamp() - interval '5 seconds',
                        lease_token = uuidv7(),
                        lease_holder = 'crashed-worker'
                  WHERE consumer_name = 'consumer_cap'",
            );

            $capLease = $leaseMgr->acquire($db, 'test:claim:sweep:cap', 'worker-cap', 30);
            $this->assertNotNull($capLease);
            $this->assertCount(0, $consumer->claimBatch($db, 'consumer_cap', 'worker-cap', $capLimit, $capLease));

            $dead = (int) $db->selectOne(
                "SELECT count(*) AS c FROM integration.deliveries WHERE consumer_name = 'consumer_cap' AND state = 'dead_letter'",
            )->c;
            $stillLeased = (int) $db->selectOne(
                "SELECT count(*) AS c FROM integration.deliveries WHERE consumer_name = 'consumer_cap' AND state = 'leased'",
            )->c;
            $this->assertSame($capLimit, $dead, 'One claim must not dead-letter the whole expired backlog.');
            $this->assertSame($capTotal - $capLimit, $stillLeased);

            $closedEvents = (int) $db->selectOne(
                "SELECT count(*) AS c
                   FROM integration.events e
                   JOIN integration.deliveries d
                     ON d.event_created_at = e.created_at
                    AND d.event_id = e.event_id
                  WHERE d.consumer_name = 'consumer_cap'
                    AND d.state = 'dead_letter'
                    AND e.published_at IS NOT NULL",
            )->c;
            $openEvents = (int) $db->selectOne(
                "SELECT count(*) AS c
                   FROM integration.events e
                   JOIN integration.deliveries d
                     ON d.event_created_at = e.created_at
                    AND d.event_id = e.event_id
                  WHERE d.consumer_name = 'consumer_cap'
                    AND d.state = 'leased'
                    AND e.published_at IS NULL",
            )->c;
            $this->assertSame($capLimit, $closedEvents, 'Swept events with no active deliveries must be marked published.');
            $this->assertSame($capTotal - $capLimit, $openEvents, 'Unswept expired leases must leave events unpublished.');

            $this->assertCount(0, $consumer->claimBatch($db, 'consumer_cap', 'worker-cap', $capLimit, $capLease));
            $this->assertCount(0, $consumer->claimBatch($db, 'consumer_cap', 'worker-cap', $capLimit, $capLease));
            $deadAfter = (int) $db->selectOne(
                "SELECT count(*) AS c FROM integration.deliveries WHERE consumer_name = 'consumer_cap' AND state = 'dead_letter'",
            )->c;
            $unpublished = (int) $db->selectOne(
                "SELECT count(*) AS c
                   FROM integration.events e
                   JOIN integration.deliveries d
                     ON d.event_created_at = e.created_at
                    AND d.event_id = e.event_id
                  WHERE d.consumer_name = 'consumer_cap'
                    AND e.published_at IS NULL",
            )->c;
            $this->assertSame($capTotal, $deadAfter);
            $this->assertSame(0, $unpublished);
            $leaseMgr->release($db, $capLease);
        } finally {
            $db?->disconnect();
            $db = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
        }
    }
}
