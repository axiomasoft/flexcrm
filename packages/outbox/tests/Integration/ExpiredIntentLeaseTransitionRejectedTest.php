<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Outbox\Intent\CustodyCasConflictException;
use FlexChassis\Outbox\Intent\IntentRepository;
use FlexChassis\Outbox\Intent\IntentState;
use FlexChassis\Outbox\Intent\IntentWorker;
use FlexChassis\Outbox\Tests\Support\OutboxFixture;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\WireResult;
use PHPUnit\Framework\TestCase;

/**
 * Mandatory PG 19 regression test for Bug #16 & Bug #13 (part 3):
 * - `transition_intent_v1()` rejects transitions whose `lease_expires_at <= clock_timestamp()`
 *   even BEFORE `expire_submitting_intents_v1()` runs, causing `IntentRepository::transition()`
 *   to throw `CustodyCasConflictException`.
 * - `transition_intent_v1(..., p_error_redacted => NULL)` preserves SQL `NULL` (not `''`).
 * - `claim_intents_v1()` computes `is_expired` via PG `clock_timestamp()` and `IntentWorker`
 *   marks expired `pending` intents `expired_stale` without remote dispatch.
 */
final class ExpiredIntentLeaseTransitionRejectedTest extends TestCase
{
    public function test_expired_lease_transition_rejected_null_error_preserved_and_pg_is_expired_enforced(): void
    {
        $admin = OutboxPgAndRedisTestSupport::adminPdo();
        $dbName = OutboxPgAndRedisTestSupport::createTempDatabase($admin, 'e14_bug16_');
        $db = null;

        try {
            $db = OutboxPgAndRedisTestSupport::postgresConnection($dbName);
            OutboxPgAndRedisTestSupport::installIntegrationSchema($db);

            $okTransport = new class implements RemoteCustodyTransportInterface
            {
                public int $calls = 0;

                public function dispatch(RemoteCustodyRequest $request): WireReceipt
                {
                    $this->calls++;

                    return new WireReceipt(
                        operationId: $request->operationId,
                        inputHash: new JcsDigest($request->inputDigest),
                        result: WireResult::applied((object) ['ok' => true], 200, 1),
                    );
                }
            };

            $worker = new IntentWorker($okTransport);
            $repo = new IntentRepository('integration', new JcsCanonicalizer(), false);

            // 1. Negative: expired lease BEFORE expire_submitting_intents_v1() MUST be rejected
            $intent1 = $worker->enqueue(
                db: $db,
                accountId: OutboxFixture::ACCOUNT_A,
                scopeId: OutboxFixture::COMPANY_A,
                intentKind: 'custody.sync',
                idempotencyKey: 'bug16-expired-lease',
                payload: ['k' => 'v1'],
            );

            $claimed = $repo->claimIntents($db, IntentState::Pending, 1, 30);
            $this->assertCount(1, $claimed);
            $this->assertFalse($claimed[0]->expiredAtClaim);

            // Push lease_expires_at into the past WITHOUT running expire_submitting_intents_v1()
            $db->update(
                "UPDATE integration.carrier_intents
                    SET lease_expires_at = pg_catalog.clock_timestamp() - interval '2 seconds'
                  WHERE id = CAST(? AS uuid)",
                [$intent1->id],
            );

            try {
                $repo->transition($db, $claimed[0], IntentState::Completed, false, '{"ok":true}', null, null);
                $this->fail('Expected CustodyCasConflictException when transitioning an intent with expired lease.');
            } catch (CustodyCasConflictException) {
                $this->addToAssertionCount(1);
            }

            // State must still be submitting because transition_intent_v1 rejected the stale lease
            $stillSubmitting = $db->selectOne(
                'SELECT state FROM integration.carrier_intents WHERE id = CAST(? AS uuid)',
                [$intent1->id],
            );
            $this->assertSame('submitting', $stillSubmitting->state);

            // 2. Positive: transition with p_error_redacted = NULL stores SQL NULL (not '')
            $intent2 = $worker->enqueue(
                db: $db,
                accountId: OutboxFixture::ACCOUNT_A,
                scopeId: OutboxFixture::COMPANY_A,
                intentKind: 'custody.sync',
                idempotencyKey: 'bug16-null-error',
                payload: ['k' => 'v2'],
            );
            $claimed2 = $repo->claimIntents($db, IntentState::Pending, 1, 30);
            $this->assertCount(1, $claimed2);
            $repo->transition($db, $claimed2[0], IntentState::Completed, false, '{"ok":true}', null, null);

            $row2 = $db->selectOne(
                'SELECT state, last_error_redacted IS NULL AS err_is_null FROM integration.carrier_intents WHERE id = CAST(? AS uuid)',
                [$intent2->id],
            );
            $this->assertSame('completed', $row2->state);
            $this->assertTrue((bool) $row2->err_is_null, 'transition_intent_v1 must store SQL NULL when p_error_redacted is NULL.');

            // 3. Positive: claim_intents_v1 sets is_expired = true via PG clock_timestamp() for past expires_at
            $intent3 = $worker->enqueue(
                db: $db,
                accountId: OutboxFixture::ACCOUNT_A,
                scopeId: OutboxFixture::COMPANY_A,
                intentKind: 'custody.sync',
                idempotencyKey: 'bug13-ttl-expired',
                payload: ['k' => 'v3'],
                expiresAt: new DateTimeImmutable('2020-01-01T00:00:00Z', new DateTimeZone('UTC')),
            );

            $pass = $worker->processPending($db, limit: 1);
            $this->assertSame(0, $okTransport->calls, 'Expired intent must NOT be dispatched to remote transport.');
            $this->assertSame(1, $pass->expiredStaleCount);

            $row3 = $db->selectOne(
                'SELECT state FROM integration.carrier_intents WHERE id = CAST(? AS uuid)',
                [$intent3->id],
            );
            $this->assertSame('expired_stale', $row3->state);
        } finally {
            $db?->disconnect();
            $db = null;
            OutboxPgAndRedisTestSupport::dropTempDatabase($admin, $dbName);
        }
    }
}
