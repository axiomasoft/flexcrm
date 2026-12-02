<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\Intent\CustodyCasConflictException;
use FlexChassis\Outbox\Intent\IntentState;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Intent\InvalidIntentTransitionException;
use FlexChassis\Outbox\Intent\RemoteCustodyEffectStore;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireOutcome;
use FlexChassis\Wire\WireResult;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * T-07 / F04 / F05: Crash-safe 3-phase IntentWorker & RemoteCustodyEffectStore on live PG 19.
 */
final class IntentWorkerUncertainTest extends TestCase
{
    public function test_expired_submitting_intent_transitions_strictly_to_uncertain_never_pending_and_reconciles_idempotently(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_intent_');
        $db = null;

        try {
            $db = OutboxPgAndRedisTestSupport::postgresConnection($dbName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            // Step 1: First transport times out -> submitting moves to uncertain (TX1 committed before timeout).
            $dispatchedOperationIds = [];
            $timedOutTransport = new class($dispatchedOperationIds) implements RemoteCustodyTransportInterface
            {
                /** @param list<string> $ops */
                public function __construct(private array &$ops) {}

                public function dispatch(RemoteCustodyRequest $request): WireReceipt
                {
                    $this->ops[] = $request->operationId;
                    throw new RuntimeException('Socket read timeout after partial write');
                }
            };

            $worker1 = new IntentWorker($timedOutTransport, successTerminalState: IntentState::Completed);
            $intent = $worker1->enqueue(
                db: $db,
                accountId: OutboxFixture::ACCOUNT_A,
                scopeId: OutboxFixture::COMPANY_A,
                intentKind: 'custody.webhook.dispatch',
                idempotencyKey: 'idem-t07-01',
                payload: ['webhook_id' => 'wh_01', 'amount' => '100.00'],
            );
            $this->assertSame(IntentState::Pending, $intent->state);
            $this->assertSame('{"amount":"100.00","webhook_id":"wh_01"}', $intent->canonicalPayloadJson);

            $pass1 = $worker1->processPending($db, limit: IntentWorker::DEFAULT_LIMIT);
            $this->assertSame(1, $pass1->claimedCount);
            $this->assertSame(0, $pass1->completedCount);
            $this->assertSame(1, $pass1->uncertainCount);
            $this->assertCount(1, $dispatchedOperationIds);
            $originalOpId = $dispatchedOperationIds[0];

            $afterPass1 = $db->selectOne('SELECT state, attempts FROM integration.carrier_intents WHERE id = CAST(? AS uuid)', [$intent->id]);
            $this->assertSame('uncertain', $afterPass1->state);

            // Verify SQL state machine rejects forbidden uncertain -> pending reset!
            try {
                $db->selectOne(
                    "SELECT * FROM integration.transition_intent_v1(CAST(? AS uuid), 'pending', CAST(? AS uuid), 1, 'pending')",
                    [$intent->id, UuidV7::generate()],
                );
                $this->fail('Expected SQLSTATE failure when trying to revert uncertain -> pending.');
            } catch (\Throwable $e) {
                $this->assertMatchesRegularExpression('/Invalid (?:target intent state|intent transition)/i', $e->getMessage());
            }

            $activeClaim = $db->selectOne("SELECT lease_token FROM integration.claim_intents_v1('uncertain', 1, 30)");
            $this->assertNotNull($activeClaim);
            $this->assertSame(0, $worker1->reconcileUncertain($db)->claimedCount);
            $this->assertCount(1, $dispatchedOperationIds);
            $db->update(
                "UPDATE integration.carrier_intents SET lease_expires_at = clock_timestamp() - interval '1 second'
                  WHERE id = CAST(? AS uuid)",
                [$intent->id],
            );

            // Step 2: Simulate mid-flight worker crash on a second intent -> expired submitting moves ONLY to uncertain.
            $crashIntent = $worker1->enqueue(
                db: $db,
                accountId: OutboxFixture::ACCOUNT_A,
                scopeId: OutboxFixture::COMPANY_A,
                intentKind: 'custody.webhook.dispatch',
                idempotencyKey: 'idem-t07-crash',
                payload: ['webhook_id' => 'wh_02'],
            );
            $db->unprepared(sprintf(
                "UPDATE integration.carrier_intents SET state = 'submitting', lease_token = '%s', fencing_token = 1, lease_expires_at = clock_timestamp() - interval '10 seconds' WHERE id = '%s'",
                UuidV7::generate(),
                $crashIntent->id,
            ));

            // Step 3: Reconcile uncertain intents with idempotent remote replay (replayed = true, SAME operationId).
            $reconciledOps = [];
            $replayingTransport = new class($reconciledOps) implements RemoteCustodyTransportInterface
            {
                /** @param list<string> $ops */
                public function __construct(private array &$ops) {}

                public function dispatch(RemoteCustodyRequest $request): WireReceipt
                {
                    TestCase::assertSame($request->inputDigest, JcsDigest::ofCanonical($request->canonicalPayloadJson)->value);
                    $this->ops[] = $request->operationId;

                    return new WireReceipt(
                        operationId: $request->operationId,
                        inputHash: new JcsDigest($request->inputDigest),
                        result: WireResult::applied((object) ['status' => 'settled'], 200, 7)->asReplay(),
                    );
                }
            };

            $worker2 = new IntentWorker($replayingTransport, successTerminalState: IntentState::Completed);
            $reconcilePass = $worker2->reconcileUncertain($db, limit: 10);

            $this->assertSame(1, $reconcilePass->expiredToUncertainCount, 'Stale submitting crash row must become uncertain.');
            $this->assertSame(2, $reconcilePass->claimedCount);
            $this->assertSame(2, $reconcilePass->completedCount);
            $this->assertSame(0, $reconcilePass->uncertainCount);
            $this->assertSame($originalOpId, $reconciledOps[0], 'Reconciliation MUST reuse original operation_id.');

            $rows = $db->select('SELECT state, remote_replayed FROM integration.carrier_intents ORDER BY id ASC');
            foreach ($rows as $row) {
                $this->assertSame('completed', $row->state);
                $this->assertTrue((bool) $row->remote_replayed);
            }
        } finally {
            $db?->disconnect();
            $db = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
        }
    }

    public function test_remote_custody_effect_store_preserves_custody_on_timeout_and_409_conflict_before_idempotent_finalize(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'p14_effect_');
        $db = null;

        try {
            $db = OutboxPgAndRedisTestSupport::postgresConnection($dbName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            $store = new RemoteCustodyEffectStore(useDefinerRoutines: true);

            // First call: remote custody returns HTTP 409 Unknown/Conflict -> local custody MUST remain retained as uncertain!
            $conflictTransport = new class implements RemoteCustodyTransportInterface
            {
                public function dispatch(RemoteCustodyRequest $request): WireReceipt
                {
                    return new WireReceipt(
                        operationId: $request->operationId,
                        inputHash: new JcsDigest($request->inputDigest),
                        result: new WireResult(
                            status: 409,
                            outcome: WireOutcome::Unknown,
                            replayed: false,
                            problem: (object) [
                                'status' => 409,
                                'error_code' => 'IDEMPOTENCY_IN_PROGRESS',
                                'title' => 'Lock held remotely',
                            ],
                        ),
                    );
                }
            };

            $retryRes = $store->executeThreePhase(
                $db,
                $conflictTransport,
                OutboxFixture::ACCOUNT_A,
                OutboxFixture::COMPANY_A,
                'crm.webhook.deliver',
                'eff-live-01',
                ['target' => 'https://example.invalid/hook'],
            );
            $this->assertTrue($retryRes['finalize']->applied);
            $this->assertSame('uncertain', $retryRes['finalize']->currentStatus);
            $this->assertFalse($retryRes['finalize']->remoteReplayed);

            // Custody row MUST still exist in integration.effects with identical operation_id!
            $effect = $retryRes['record'];
            $stillStored = $db->selectOne(
                'SELECT status, operation_id::text AS operation_id FROM integration.effects WHERE id = CAST(? AS uuid)',
                [$effect->id],
            );
            $this->assertSame('uncertain', $stillStored->status);
            $this->assertSame($effect->operationId, $stillStored->operation_id);

            // Second call: remote confirms replay of same operation_id -> finalized cleanly in PG TX2!
            $replayedOps = [];
            $replayTransport = new class($replayedOps) implements RemoteCustodyTransportInterface
            {
                /** @param list<string> $ops */
                public function __construct(private array &$ops) {}

                public function dispatch(RemoteCustodyRequest $request): WireReceipt
                {
                    $this->ops[] = $request->operationId;

                    return new WireReceipt(
                        operationId: $request->operationId,
                        inputHash: new JcsDigest($request->inputDigest),
                        result: WireResult::applied((object) ['delivered' => true], 200, 1)->asReplay(),
                    );
                }
            };

            $finalRes = $store->executeThreePhase(
                $db,
                $replayTransport,
                OutboxFixture::ACCOUNT_A,
                OutboxFixture::COMPANY_A,
                'crm.webhook.deliver',
                'eff-live-01',
                ['target' => 'https://example.invalid/hook'],
            );
            $this->assertTrue($finalRes['finalize']->isSucceeded());
            $this->assertSame('completed', $finalRes['finalize']->currentStatus);
            $this->assertTrue($finalRes['finalize']->remoteReplayed);
            $this->assertSame([$effect->operationId], $replayedOps);

            foreach ([$store, new RemoteCustodyEffectStore(useDefinerRoutines: false)] as $effectStore) {
                try {
                    $effectStore->executeThreePhase(
                        $db,
                        $replayTransport,
                        OutboxFixture::ACCOUNT_A,
                        null,
                        'crm.webhook.deliver',
                        'eff-live-01',
                        ['target' => 'https://example.invalid/hook'],
                    );
                    $this->fail('Expected an allocation conflict for a different effect scope.');
                } catch (CustodyCasConflictException) {
                    $this->assertSame([$effect->operationId], $replayedOps);
                }
            }

            // Verify invalid transition unit/SQL invariant alignment check.
            $this->assertFalse(IntentState::Uncertain->canTransitionTo(IntentState::Pending));
            $this->expectException(InvalidIntentTransitionException::class);
            IntentState::Uncertain->assertTransitionAllowed(IntentState::Pending);
        } finally {
            $db?->disconnect();
            $db = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
        }
    }
}
