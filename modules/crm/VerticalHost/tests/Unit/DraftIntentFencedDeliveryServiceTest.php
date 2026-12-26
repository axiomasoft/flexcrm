<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Application\Services\DraftDeliveryContext;
use FlexCrm\Modules\VerticalHost\Application\Services\DraftIntentFencedDeliveryService;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C50a regression tests (`Z289`, `Z290`, `Z292`, `S04`, `S06`).
 *
 * Neighbor stubs (explicitly marked per C50a task rules):
 * - `$externalSender` closure substitutes Aifina C49a write endpoint in unit tests.
 * - `$reconciler` closure substitutes Aifina C49b status read endpoint in unit tests.
 * - `C50aInMemoryFencedDeliveryConnection` substitutes PG19 RPCs for fast unit execution;
 *   real SQL RPCs are verified separately against ephemeral PostgreSQL 19.0.
 */
final class DraftIntentFencedDeliveryServiceTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string COMPANY_B = '01940000-0000-7000-8000-000000000099';
    private const string INTENT_ID = '01940000-0000-7000-8000-000000000040';
    private const string OPERATION_ID = '01940000-0000-7000-8000-000000000030';

    private JcsCanonicalizer $jcs;

    protected function setUp(): void
    {
        $this->jcs = new JcsCanonicalizer();
    }

    #[Test]
    public function z289_stale_worker_late_response_after_lease_expiry_and_takeover_cannot_mutate_state(): void
    {
        $now = new DateTimeImmutable('2026-12-27T01:00:00Z');
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };

        $payload = $this->loadZ287Payload();
        $store = new C50aInMemoryFencedDeliveryConnection();
        $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);

        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

        // 1. Worker 1 claims intent with fence_token=1 and 30s lease.
        $claimedW1 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        self::assertCount(1, $claimedW1);
        self::assertSame(self::OPERATION_ID, $claimedW1[0]['operation_id']);
        self::assertSame(1, $claimedW1[0]['fence_token']);
        self::assertSame('worker-1', $claimedW1[0]['lease_owner_id']);
        self::assertSame('in_flight', $claimedW1[0]['delivery_state']);
        self::assertFalse($claimedW1[0]['requires_reconciliation']);
        self::assertSame(0, $store->transactionLevel(), 'S04: claim tx must commit before external I/O');

        // 2. Worker 1 sends external request; Aifina persists d + q4, but response is delayed past lease expiry.
        $writeCalls = 0;
        $txLevelDuringSend = -1;
        $w1Result = $svc->deliverClaimedIntent(
            claimed: $claimedW1[0],
            context: $this->makeContext('worker-1'),
            externalSender: static function (array $req) use (&$writeCalls, &$txLevelDuringSend, &$now, $store): array {
                ++$writeCalls;
                $txLevelDuringSend = $store->transactionLevel();
                // Simulate network delay exceeding the 30s lease before response returns!
                $now = $now->modify('+35 seconds');

                return [
                    'status' => 'confirmed',
                    'attempt_key' => $req['attempt_key'],
                    'body_digest_sha256' => $req['body_digest_sha256'],
                    'invoice_id' => 'doc_aifina_d_001',
                    'cmd_receipt_id' => 'rcpt_q4_001',
                ];
            },
        );

        self::assertSame(1, $writeCalls);
        self::assertSame(0, $txLevelDuringSend, 'S04: zero open DB transaction during external HTTP call');
        self::assertFalse($w1Result['allowed']);
        self::assertSame('stale_worker_rejected', $w1Result['outcome']);
        self::assertTrue($w1Result['stale_owner']);
        self::assertSame('lease_expired', $w1Result['rejection_reason']);
        self::assertSame(0, $w1Result['effects']['state_mutated']);
        self::assertNull($store->links[self::INTENT_ID]['target_doc_id']);

        // 3. Worker 2 claims the expired in_flight intent -> fence_token=2, delivery_state='uncertain', requires_reconciliation=true.
        $now = $now->modify('+1 second');
        $claimedW2 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);
        self::assertCount(1, $claimedW2);
        self::assertSame(2, $claimedW2[0]['fence_token']);
        self::assertSame('worker-2', $claimedW2[0]['lease_owner_id']);
        self::assertSame('uncertain', $claimedW2[0]['delivery_state']);
        self::assertTrue($claimedW2[0]['requires_reconciliation']);
        self::assertSame('unknown', $store->links[self::INTENT_ID]['link_state']);

        // 4. Stale Worker 1 attempts a late outcome write after Worker 2 took over -> rejected as stale_fence_token.
        $lateW1Apply = $svc->applyFencedOutcome(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            intentId: self::INTENT_ID,
            workerId: 'worker-1',
            expectedFenceToken: 1,
            nextDeliveryState: 'posted_confirmed',
            nextLinkState: 'reconciled',
            preDispatchAborted: false,
            targetDocId: 'doc_stale_overwrite',
            cmdReceiptId: 'rcpt_stale_overwrite',
            errorCode: null,
        );
        self::assertFalse($lateW1Apply['applied']);
        self::assertSame('stale_fence_token', $lateW1Apply['rejection_reason']);
        self::assertNull($store->getLinkTargetDocId(self::INTENT_ID));

        // 5. Worker 2 reconciles by k4 (C49b neighbor stub) and finalizes d + q4 with ZERO second write command!
        $reconcileCalls = 0;
        $w2Result = $svc->deliverClaimedIntent(
            claimed: $claimedW2[0],
            context: $this->makeContext('worker-2'),
            externalSender: static function () use (&$writeCalls): array {
                ++$writeCalls;
                throw new RuntimeException('Worker 2 must NEVER send a second write command when requires_reconciliation=true');
            },
            reconciler: static function (array $req) use (&$reconcileCalls): array {
                ++$reconcileCalls;

                return [
                    'status' => 'found',
                    'attempt_key' => $req['attempt_key'],
                    'body_digest_sha256' => $req['expected_h4'],
                    'invoice_id' => 'doc_aifina_d_001',
                    'cmd_receipt_id' => 'rcpt_q4_001',
                ];
            },
        );

        self::assertSame(1, $writeCalls, 'Zero second create-draft commands sent');
        self::assertSame(1, $reconcileCalls);
        self::assertTrue($w2Result['allowed']);
        self::assertSame('reconciled', $w2Result['outcome']);
        self::assertSame('posted_confirmed', $w2Result['delivery_state']);
        self::assertSame('reconciled', $w2Result['link_state']);
        self::assertSame('doc_aifina_d_001', $w2Result['target_doc_id']);
        self::assertSame('rcpt_q4_001', $w2Result['cmd_receipt_id']);
        self::assertSame(0, $w2Result['effects']['write_requests']);
        self::assertSame(1, $w2Result['effects']['links_reconciled']);
    }

    #[Test]
    public function z290_unknown_outcome_blocks_blind_retry_when_reconciliation_disabled(): void
    {
        $now = new DateTimeImmutable('2026-12-27T01:10:00Z');
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };

        $payload = $this->loadZ287Payload();
        $store = new C50aInMemoryFencedDeliveryConnection();
        $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

        // 1. Worker 1 claims and encounters transport drop before response.
        $claimed1 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $writeCalls = 0;
        $res1 = $svc->deliverClaimedIntent(
            claimed: $claimed1[0],
            context: $this->makeContext('worker-1'),
            externalSender: static function () use (&$writeCalls): array {
                ++$writeCalls;
                throw new RuntimeException('Simulated connection drop');
            },
        );
        self::assertFalse($res1['allowed']);
        self::assertSame('uncertain_held', $res1['outcome']);
        self::assertSame('uncertain', $res1['delivery_state']);
        self::assertSame('unknown', $res1['link_state']);
        self::assertSame(1, $writeCalls);

        // 2. Reconciliation disabled ("Отключить проверку состояния и повторить щелчок"):
        //    Worker 2 claims uncertain intent -> ZERO new write commands!
        $now = $now->modify('+5 seconds');
        $claimed2 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);
        self::assertCount(1, $claimed2);
        self::assertTrue($claimed2[0]['requires_reconciliation']);

        $res2 = $svc->deliverClaimedIntent(
            claimed: $claimed2[0],
            context: $this->makeContext('worker-2', reconciliationEnabled: false),
            externalSender: static function () use (&$writeCalls): array {
                ++$writeCalls;

                return ['status' => 'confirmed'];
            },
            reconciler: null,
        );
        self::assertFalse($res2['allowed']);
        self::assertSame('uncertain_held', $res2['outcome']);
        self::assertSame('commerce.reconciliation_unavailable', $res2['error_code']);
        self::assertSame(1, $writeCalls, 'Blind retry strictly forbidden when status check is disabled');
        self::assertSame(0, $res2['effects']['dispatches_sent']);
        self::assertSame('uncertain', $store->intents[self::INTENT_ID]['delivery_state']);

        // 3. Direct reset from uncertain -> pending without proven absence is rejected by fenced RPC.
        $claimed3 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-3', 10, 30);
        $illegalReset = $svc->applyFencedOutcome(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            intentId: self::INTENT_ID,
            workerId: 'worker-3',
            expectedFenceToken: (int) $claimed3[0]['fence_token'],
            nextDeliveryState: 'pending',
            nextLinkState: 'ready',
            preDispatchAborted: true,
            targetDocId: null,
            cmdReceiptId: null,
            errorCode: null,
        );
        self::assertFalse($illegalReset['applied']);
        self::assertSame('uncertain_cannot_reset_to_pending', $illegalReset['rejection_reason']);
    }

    #[Test]
    public function z292_revocation_s6_seat_f3_disabled_and_delayed_p7_response_suppression(): void
    {
        $now = new DateTimeImmutable('2026-12-27T01:20:00Z');
        $clock = static function () use (&$now): DateTimeImmutable {
            return $now;
        };

        $payload = $this->loadZ287Payload();
        $store = new C50aInMemoryFencedDeliveryConnection();
        $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

        $writeCalls = 0;
        $neverSend = static function () use (&$writeCalls): array {
            ++$writeCalls;

            return ['status' => 'confirmed'];
        };

        // 1. F3 disabled -> zero outbound writes, intent stays pending/ready for later resume.
        $c1 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $rDisabled = $svc->deliverClaimedIntent(
            claimed: $c1[0],
            context: $this->makeContext('worker-1', f3DeliveryEnabled: false),
            externalSender: $neverSend,
        );
        self::assertFalse($rDisabled['allowed']);
        self::assertSame('commerce.f3_delivery_disabled', $rDisabled['error_code']);
        self::assertSame(0, $writeCalls);
        self::assertSame('pending', $store->intents[self::INTENT_ID]['delivery_state']);
        self::assertSame('/crm/deals', $rDisabled['recovery']['back_route']);
        self::assertArrayHasKey('crm_policy_epoch', $rDisabled['versions']);

        // 2. s6 seat unconfirmed / over-quota -> waiting does not free seat; zero writes.
        $c2 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $rSeat = $svc->deliverClaimedIntent(
            claimed: $c2[0],
            context: $this->makeContext('worker-1', aifinaLeaseConfirmed: false, seatReadOnlyOverQuota: true),
            externalSender: $neverSend,
        );
        self::assertFalse($rSeat['allowed']);
        self::assertSame('commerce.delivery_seat_unavailable', $rSeat['error_code']);
        self::assertSame(0, $writeCalls);

        // 3. p7 revoked BEFORE fixation -> zero d/q4, o4 remains stored for reconciliation.
        $c3 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $rRevoked = $svc->deliverClaimedIntent(
            claimed: $c3[0],
            context: $this->makeContext('worker-1', grantRevoked: true),
            externalSender: $neverSend,
        );
        self::assertFalse($rRevoked['allowed']);
        self::assertSame('commerce.delivery_grant_revoked', $rRevoked['error_code']);
        self::assertSame(0, $writeCalls);
        self::assertArrayHasKey(self::INTENT_ID, $store->intents);
        self::assertNull($store->links[self::INTENT_ID]['target_doc_id']);

        // 4. Company switch A -> B -> A and p7 -> p9 while response is in flight:
        //    Aifina persisted q4, but delayed p7 response is suppressed!
        $c4 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $rDelayedP7 = $svc->deliverClaimedIntent(
            claimed: $c4[0],
            context: $this->makeContext('worker-1', crmPolicyEpoch: 7, aifinaPolicyEpoch: 7),
            externalSender: static function (array $req) use (&$writeCalls): array {
                ++$writeCalls;

                return [
                    'status' => 'confirmed',
                    'attempt_key' => $req['attempt_key'],
                    'body_digest_sha256' => $req['body_digest_sha256'],
                    'invoice_id' => 'doc_aifina_d_p7',
                    'cmd_receipt_id' => 'rcpt_q4_p7',
                ];
            },
            postResponseContextResolver: fn (): DraftDeliveryContext => $this->makeContext(
                workerId: 'worker-1',
                companyId: self::COMPANY_B,
                crmPolicyEpoch: 9,
                aifinaPolicyEpoch: 9,
            ),
        );
        self::assertSame(1, $writeCalls);
        self::assertFalse($rDelayedP7['allowed']);
        self::assertTrue($rDelayedP7['response_hidden']);
        self::assertSame('response_suppressed_context_changed', $rDelayedP7['outcome']);
        self::assertSame(0, $rDelayedP7['effects']['state_mutated']);
        self::assertNull($store->getLinkTargetDocId(self::INTENT_ID));

        // 5. After returning to Company A under fresh p9, lease expires -> Worker 2 performs a fresh read in A -> outcome surfaces!
        $now = $now->modify('+35 seconds');
        $c5 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);
        self::assertCount(1, $c5);
        self::assertTrue($c5[0]['requires_reconciliation']);

        $rFreshP9 = $svc->deliverClaimedIntent(
            claimed: $c5[0],
            context: $this->makeContext('worker-2', companyId: self::COMPANY_A, crmPolicyEpoch: 9, aifinaPolicyEpoch: 9),
            externalSender: $neverSend,
            reconciler: static fn (array $req): array => [
                'status' => 'found',
                'attempt_key' => $req['attempt_key'],
                'body_digest_sha256' => $req['expected_h4'],
                'invoice_id' => 'doc_aifina_d_p7',
                'cmd_receipt_id' => 'rcpt_q4_p7',
            ],
        );
        self::assertTrue($rFreshP9['allowed']);
        self::assertSame('reconciled', $rFreshP9['outcome']);
        self::assertSame('doc_aifina_d_p7', $rFreshP9['target_doc_id']);
        self::assertSame('rcpt_q4_p7', $rFreshP9['cmd_receipt_id']);
        self::assertSame(1, $writeCalls, 'Fresh read under p9 did not send a second write');
    }

    #[Test]
    public function pre_dispatch_guards_block_assignment_mode_h4_drift_and_open_tx_s04(): void
    {
        $now = new DateTimeImmutable('2026-12-27T01:30:00Z');
        $clock = static fn (): DateTimeImmutable => $now;

        $payload = $this->loadZ287Payload();
        $store = new C50aInMemoryFencedDeliveryConnection();
        $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

        $writeCalls = 0;
        $neverSend = static function () use (&$writeCalls): array {
            ++$writeCalls;

            return ['status' => 'confirmed'];
        };

        // 1. Assignment epoch mismatch.
        $c1 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $rAssign = $svc->deliverClaimedIntent($c1[0], $this->makeContext('worker-1', assignmentEpoch: 99), $neverSend);
        self::assertFalse($rAssign['allowed']);
        self::assertSame('commerce.delivery_assignment_changed', $rAssign['error_code']);
        self::assertSame(0, $writeCalls);

        // 2. Leader mode mismatch (intent=command, configured=event).
        $c2 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $rMode = $svc->deliverClaimedIntent($c2[0], $this->makeContext('worker-1', configuredLeaderMode: 'event'), $neverSend);
        self::assertFalse($rMode['allowed']);
        self::assertSame('commerce.delivery_mode_mismatch', $rMode['error_code']);
        self::assertSame(0, $writeCalls);

        // 3. Tampered h4 digest in claimed payload.
        $c3 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $tampered = $c3[0];
        $tampered['payload_jcs_sha256'] = str_repeat('f', 64);
        $rH4 = $svc->deliverClaimedIntent($tampered, $this->makeContext('worker-1'), $neverSend);
        self::assertFalse($rH4['allowed']);
        self::assertSame('commerce.delivery_h4_mismatch', $rH4['error_code']);
        self::assertSame(0, $writeCalls);

        // 4. S04: open DB transaction must fail closed before pre-dispatch/external I/O.
        $c4 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $store->simulateOpenTransaction = true;
        try {
            $_ignored = $svc->deliverClaimedIntent($c4[0], $this->makeContext('worker-1'), $neverSend);
            self::fail('Expected S04 DomainProblem when DB transaction is open');
        } catch (DomainProblem $e) {
            self::assertSame('vertical_host.external_io_inside_tx_forbidden', $e->errorCode);
        } finally {
            $store->simulateOpenTransaction = false;
        }
        self::assertSame(0, $writeCalls);
    }

    #[Test]
    public function c50a_b2_fail_closed_on_null_or_zero_epochs_empty_keys_and_in_flight_delegation_revocation(): void
    {
        $now = new DateTimeImmutable('2026-12-27T01:40:00Z');
        $clock = static fn (): DateTimeImmutable => $now;

        $payload = $this->loadZ287Payload();
        $store = new C50aInMemoryFencedDeliveryConnection();
        $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

        $writeCalls = 0;
        $neverSend = static function () use (&$writeCalls): array {
            ++$writeCalls;

            return ['status' => 'confirmed'];
        };

        // 1. NULL in any of the 5 admission_* epochs must fail closed with zero writes.
        $nullEpochCases = [
            'admission_assignment_epoch' => 'commerce.delivery_assignment_changed',
            'admission_mapping_version' => 'commerce.delivery_mapping_changed',
            'admission_crm_policy_epoch' => 'commerce.delivery_policy_epoch_stale',
            'admission_aifina_policy_epoch' => 'commerce.delivery_policy_epoch_stale',
            'admission_app_seat_epoch' => 'commerce.delivery_seat_unavailable',
        ];
        foreach ($nullEpochCases as $column => $expectedErrorCode) {
            $claimed = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
            self::assertCount(1, $claimed);
            $broken = $claimed[0];
            $broken[$column] = null;

            $res = $svc->deliverClaimedIntent($broken, $this->makeContext('worker-1'), $neverSend);
            self::assertFalse($res['allowed'], "NULL {$column} must fail closed");
            self::assertSame($expectedErrorCode, $res['error_code']);
            self::assertSame(0, $res['effects']['write_requests']);
            self::assertSame(0, $writeCalls);
        }

        // 2. Zero in any of the 7 context versions must fail closed with zero writes.
        $zeroContextCases = [
            ['ctx' => $this->makeContext('worker-1', assignmentEpoch: 0), 'code' => 'commerce.delivery_assignment_changed'],
            ['ctx' => $this->makeContext('worker-1', mappingVersion: 0), 'code' => 'commerce.delivery_mapping_changed'],
            ['ctx' => $this->makeContext('worker-1', crmPolicyEpoch: 0), 'code' => 'commerce.delivery_policy_epoch_stale'],
            ['ctx' => $this->makeContext('worker-1', aifinaPolicyEpoch: 0), 'code' => 'commerce.delivery_policy_epoch_stale'],
            ['ctx' => $this->makeContext('worker-1', roleEpoch: 0), 'code' => 'commerce.delivery_policy_epoch_stale'],
            ['ctx' => $this->makeContext('worker-1', appGrantEpoch: 0), 'code' => 'commerce.delivery_policy_epoch_stale'],
            ['ctx' => $this->makeContext('worker-1', appSeatEpoch: 0), 'code' => 'commerce.delivery_seat_unavailable'],
        ];
        foreach ($zeroContextCases as $idx => $case) {
            $claimed = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
            self::assertCount(1, $claimed, "Claim failed for zero-epoch case {$idx}");
            $res = $svc->deliverClaimedIntent($claimed[0], $case['ctx'], $neverSend);
            self::assertFalse($res['allowed'], "Zero context epoch case {$idx} must fail closed");
            self::assertSame($case['code'], $res['error_code']);
            self::assertSame(0, $res['effects']['write_requests']);
            self::assertSame(0, $writeCalls);
        }

        // 3. Missing basisKeySha256 in payload_jcs or empty attempt_key / operation_id must fail closed.
        $claimedMissingBasis = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $payloadNoBasis = $payload;
        unset($payloadNoBasis['basisKeySha256']);
        $brokenNoBasis = $claimedMissingBasis[0];
        $brokenNoBasis['payload_jcs'] = $this->jcs->canonicalizeValue($payloadNoBasis, true);
        $resNoBasis = $svc->deliverClaimedIntent($brokenNoBasis, $this->makeContext('worker-1'), $neverSend);
        self::assertFalse($resNoBasis['allowed']);
        self::assertSame('commerce.delivery_h4_mismatch', $resNoBasis['error_code']);
        self::assertSame(0, $writeCalls);

        $claimedEmptyKey = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $payloadEmptyKey = $payload;
        $payloadEmptyKey['attempt']['attemptKey'] = '';
        $brokenEmptyKey = $claimedEmptyKey[0];
        $brokenEmptyKey['attempt_key'] = '';
        $brokenEmptyKey['payload_jcs'] = $this->jcs->canonicalizeValue($payloadEmptyKey, true);
        $resEmptyKey = $svc->deliverClaimedIntent($brokenEmptyKey, $this->makeContext('worker-1'), $neverSend);
        self::assertFalse($resEmptyKey['allowed']);
        self::assertSame('commerce.delivery_h4_mismatch', $resEmptyKey['error_code']);
        self::assertSame(0, $writeCalls);

        // 4. Background leader_mode='event' with delegationRevoked=true (and backgroundDelegationApproved=false)
        //    in postResponseContextResolver must suppress the response with zero state mutation.
        foreach ([
            ['delegationRevoked' => true, 'backgroundDelegationApproved' => true],
            ['delegationRevoked' => false, 'backgroundDelegationApproved' => false],
        ] as $postFlags) {
            $eventStore = new C50aInMemoryFencedDeliveryConnection();
            $eventPayload = $payload;
            $eventPayload['attempt']['leaderMode'] = 'event';
            $eventPayload['attempt']['delegationRef'] = 'dlg_01940000_active';
            $eventStore->seedPendingV2Intent($eventPayload, self::INTENT_ID, $this->jcs);
            $eventSvc = new DraftIntentFencedDeliveryService($eventStore, $this->jcs, $clock);

            $cEvent = $eventSvc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-bg', 10, 30);
            self::assertCount(1, $cEvent);

            $eventCtx = $this->makeContext(
                workerId: 'worker-bg',
                configuredLeaderMode: 'event',
                backgroundDelegationApproved: true,
            );
            $resSuppressed = $eventSvc->deliverClaimedIntent(
                claimed: $cEvent[0],
                context: $eventCtx,
                externalSender: static fn (array $req): array => [
                    'status' => 'confirmed',
                    'attempt_key' => $req['attempt_key'],
                    'body_digest_sha256' => $req['body_digest_sha256'],
                    'invoice_id' => 'doc_event_late',
                    'cmd_receipt_id' => 'rcpt_event_late',
                ],
                postResponseContextResolver: fn (): DraftDeliveryContext => $this->makeContext(
                    workerId: 'worker-bg',
                    configuredLeaderMode: 'event',
                    backgroundDelegationApproved: $postFlags['backgroundDelegationApproved'],
                    delegationRevoked: $postFlags['delegationRevoked'],
                ),
            );

            self::assertFalse($resSuppressed['allowed']);
            self::assertTrue($resSuppressed['response_hidden']);
            self::assertSame('response_suppressed_context_changed', $resSuppressed['outcome']);
            self::assertSame('delegation_revoked_or_unapproved', $resSuppressed['rejection_reason']);
            self::assertSame(0, $resSuppressed['effects']['state_mutated']);
            self::assertNull($eventStore->getLinkTargetDocId(self::INTENT_ID));
        }
    }

    #[Test]
    public function c50a_b3_missing_null_or_mismatched_attempt_key_or_basis_key_flags_conflict_fail_closed(): void
    {
        $now = new DateTimeImmutable('2026-12-27T01:50:00Z');
        $clock = static fn (): DateTimeImmutable => $now;
        $payload = $this->loadZ287Payload();

        // Case 1: confirmed response missing attempt_key entirely.
        $store1 = new C50aInMemoryFencedDeliveryConnection();
        $store1->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc1 = new DraftIntentFencedDeliveryService($store1, $this->jcs, $clock);
        $c1 = $svc1->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);

        $rMissing = $svc1->deliverClaimedIntent(
            claimed: $c1[0],
            context: $this->makeContext('worker-1'),
            externalSender: static fn (array $req): array => [
                'status' => 'confirmed',
                'body_digest_sha256' => $req['body_digest_sha256'],
                'invoice_id' => 'doc_missing_k4',
                'cmd_receipt_id' => 'rcpt_missing_k4',
            ],
        );
        self::assertFalse($rMissing['allowed']);
        self::assertSame('conflict_flagged', $rMissing['outcome']);
        self::assertSame('commerce.receipt_verification_mismatch', $rMissing['error_code']);
        self::assertSame('discrepancy_flagged', $rMissing['delivery_state']);
        self::assertSame('conflict', $rMissing['link_state']);
        self::assertSame(0, $rMissing['effects']['links_reconciled']);
        self::assertNull($store1->getLinkTargetDocId(self::INTENT_ID));

        // Case 2: reconciler 'found' response with attempt_key => null.
        $store2 = new C50aInMemoryFencedDeliveryConnection();
        $store2->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $store2->intents[self::INTENT_ID]['delivery_state'] = 'uncertain';
        $svc2 = new DraftIntentFencedDeliveryService($store2, $this->jcs, $clock);
        $c2 = $svc2->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);

        $rNull = $svc2->deliverClaimedIntent(
            claimed: $c2[0],
            context: $this->makeContext('worker-2'),
            externalSender: static fn (): array => throw new RuntimeException('Must not send write during reconciliation'),
            reconciler: static fn (array $req): array => [
                'status' => 'found',
                'attempt_key' => null,
                'body_digest_sha256' => $req['expected_h4'],
                'invoice_id' => 'doc_null_k4',
                'cmd_receipt_id' => 'rcpt_null_k4',
            ],
        );
        self::assertFalse($rNull['allowed']);
        self::assertSame('conflict_flagged', $rNull['outcome']);
        self::assertSame('commerce.receipt_verification_mismatch', $rNull['error_code']);
        self::assertSame(0, $rNull['effects']['links_reconciled']);

        // Case 3: confirmed response with mismatched attempt_key.
        $store3 = new C50aInMemoryFencedDeliveryConnection();
        $store3->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc3 = new DraftIntentFencedDeliveryService($store3, $this->jcs, $clock);
        $c3 = $svc3->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);

        $rMismatch = $svc3->deliverClaimedIntent(
            claimed: $c3[0],
            context: $this->makeContext('worker-1'),
            externalSender: static fn (array $req): array => [
                'status' => 'confirmed',
                'attempt_key' => str_repeat('9', 64),
                'body_digest_sha256' => $req['body_digest_sha256'],
                'invoice_id' => 'doc_wrong_k4',
                'cmd_receipt_id' => 'rcpt_wrong_k4',
            ],
        );
        self::assertFalse($rMismatch['allowed']);
        self::assertSame('conflict_flagged', $rMismatch['outcome']);
        self::assertSame('commerce.receipt_verification_mismatch', $rMismatch['error_code']);
        self::assertSame(0, $rMismatch['effects']['links_reconciled']);

        // Case 4: confirmed response with mismatched basis_key_sha256.
        $store4 = new C50aInMemoryFencedDeliveryConnection();
        $store4->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc4 = new DraftIntentFencedDeliveryService($store4, $this->jcs, $clock);
        $c4 = $svc4->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);

        $rBasisMismatch = $svc4->deliverClaimedIntent(
            claimed: $c4[0],
            context: $this->makeContext('worker-1'),
            externalSender: static fn (array $req): array => [
                'status' => 'confirmed',
                'attempt_key' => $req['attempt_key'],
                'body_digest_sha256' => $req['body_digest_sha256'],
                'basis_key_sha256' => str_repeat('e', 64),
                'invoice_id' => 'doc_wrong_basis',
                'cmd_receipt_id' => 'rcpt_wrong_basis',
            ],
        );
        self::assertFalse($rBasisMismatch['allowed']);
        self::assertSame('conflict_flagged', $rBasisMismatch['outcome']);
        self::assertSame('commerce.receipt_verification_mismatch', $rBasisMismatch['error_code']);
        self::assertSame(0, $rBasisMismatch['effects']['links_reconciled']);
    }

    #[Test]
    public function c50b_z289_interrupted_reads_404_then_q4_reconciles_without_second_write(): void
    {
        $now = new DateTimeImmutable('2026-12-27T02:00:00Z');
        $clock = static fn (): DateTimeImmutable => $now;

        $payload = $this->loadZ287Payload();
        $store = new C50aInMemoryFencedDeliveryConnection();
        $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

        // 1. Worker 1 claims (fence=1) and sends o4; remote commits d + q4, response lost.
        $c1 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $writeCalls = 0;
        $r1 = $svc->deliverClaimedIntent(
            claimed: $c1[0],
            context: $this->makeContext('worker-1'),
            externalSender: static function () use (&$writeCalls): array {
                ++$writeCalls;
                throw new RuntimeException('Response lost after remote commit');
            },
        );
        self::assertFalse($r1['allowed']);
        self::assertSame('uncertain_held', $r1['outcome']);
        self::assertSame(1, $writeCalls);

        $neverWrite = static function () use (&$writeCalls): array {
            ++$writeCalls;
            throw new RuntimeException('Second write command is strictly forbidden during reconciliation');
        };

        // 2. Interrupted read #1 (timeout / exception).
        $now = $now->modify('+5 seconds');
        $c2 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);
        self::assertSame(2, $c2[0]['fence_token']);
        self::assertTrue($c2[0]['requires_reconciliation']);
        $rRead1 = $svc->deliverClaimedIntent(
            claimed: $c2[0],
            context: $this->makeContext('worker-2'),
            externalSender: $neverWrite,
            reconciler: static function (array $req): array {
                self::assertSame('2.0', $req['schema_version']);
                self::assertSame(7, $req['expected_policy_epoch']);
                throw new RuntimeException('Read #1 interrupted');
            },
        );
        self::assertFalse($rRead1['allowed']);
        self::assertFalse($rRead1['retry_allowed']);
        self::assertSame('commerce.reconciliation_read_failed', $rRead1['error_code']);
        self::assertSame(0, $rRead1['effects']['write_requests']);
        self::assertSame(1, $rRead1['effects']['reconcile_reads']);
        self::assertSame('uncertain', $store->intents[self::INTENT_ID]['delivery_state']);

        // 3. Interrupted read #2 (HTTP 503 unavailable).
        $now = $now->modify('+5 seconds');
        $c3 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-3', 10, 30);
        self::assertSame(3, $c3[0]['fence_token']);
        $rRead2 = $svc->deliverClaimedIntent(
            claimed: $c3[0],
            context: $this->makeContext('worker-3'),
            externalSender: $neverWrite,
            reconciler: static fn (): array => ['status' => 'unavailable_503'],
        );
        self::assertFalse($rRead2['allowed']);
        self::assertFalse($rRead2['retry_allowed']);
        self::assertSame('commerce.reconciliation_unavailable', $rRead2['error_code']);
        self::assertSame(0, $rRead2['effects']['write_requests']);
        self::assertSame(1, $rRead2['effects']['reconcile_reads']);

        // 4. Read #3 returns 404 (must NOT prove absence!).
        $now = $now->modify('+5 seconds');
        $c4 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-4', 10, 30);
        self::assertSame(4, $c4[0]['fence_token']);
        $rRead3 = $svc->deliverClaimedIntent(
            claimed: $c4[0],
            context: $this->makeContext('worker-4'),
            externalSender: $neverWrite,
            reconciler: static fn (): array => ['status' => 'not_found_404'],
        );
        self::assertFalse($rRead3['allowed']);
        self::assertFalse($rRead3['retry_allowed']);
        self::assertSame('commerce.reconciliation_not_found_ambiguous', $rRead3['error_code']);
        self::assertSame('/crm/deals', $rRead3['back_route']);
        self::assertArrayHasKey('crm_policy_epoch', $rRead3['versions']);
        self::assertSame(0, $rRead3['effects']['write_requests']);
        self::assertSame(1, $rRead3['effects']['reconcile_reads']);
        self::assertSame('uncertain', $store->intents[self::INTENT_ID]['delivery_state']);

        // 5. Stale worker-1 late response cannot overwrite.
        $late = $svc->applyFencedOutcome(
            self::ACCOUNT_ID,
            self::COMPANY_A,
            self::INTENT_ID,
            'worker-1',
            1,
            'posted_confirmed',
            'reconciled',
            false,
            'doc_stale_w1',
            'rcp_stale_w1',
            null,
        );
        self::assertFalse($late['applied']);
        self::assertSame('stale_fence_token', $late['rejection_reason']);
        self::assertNull($store->getLinkTargetDocId(self::INTENT_ID));

        // 6. Read #4 returns C49b wire `committed` payload with q4/d/h4/k4/B -> reconciled with 0 writes!
        $now = $now->modify('+5 seconds');
        $c5 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-5', 10, 30);
        self::assertSame(5, $c5[0]['fence_token']);
        $rRead4 = $svc->deliverClaimedIntent(
            claimed: $c5[0],
            context: $this->makeContext('worker-5'),
            externalSender: $neverWrite,
            reconciler: static fn (array $req): array => [
                'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                'outcome' => 'committed',
                'retryAllowed' => false,
                'digestVerified' => true,
                'basisKeySha256' => $req['basis_key_sha256'],
                'attemptKey' => $req['attempt_key'],
                'bodyDigestSha256' => $req['body_digest_sha256'],
                'invoiceId' => 'doc_01J00000000000000000000001',
                'cmdReceiptId' => 'rcp_01J00000000000000000000001',
                'policyEpoch' => 7,
            ],
        );

        self::assertSame(1, $writeCalls, 'Total outbound write commands must remain 1 across entire lifecycle');
        self::assertTrue($rRead4['allowed']);
        self::assertSame('reconciled', $rRead4['outcome']);
        self::assertSame('posted_confirmed', $rRead4['delivery_state']);
        self::assertSame('reconciled', $rRead4['link_state']);
        self::assertSame('doc_01J00000000000000000000001', $rRead4['target_doc_id']);
        self::assertSame('rcp_01J00000000000000000000001', $rRead4['cmd_receipt_id']);
        self::assertSame(0, $rRead4['effects']['write_requests']);
        self::assertSame(1, $rRead4['effects']['reconcile_reads']);
        self::assertSame(0, $rRead4['effects']['drafts_created']);
        self::assertSame(1, $rRead4['effects']['links_reconciled']);
    }

    #[Test]
    public function c50b_z290_incomplete_or_unsafe_confirmed_absent_blocks_retry_fail_closed(): void
    {
        $now = new DateTimeImmutable('2026-12-27T02:10:00Z');
        $clock = static fn (): DateTimeImmutable => $now;
        $payload = $this->loadZ287Payload();

        $badCases = [
            'old_delivery_not_excluded' => ['oldDeliveryExcluded' => false],
            'writer_not_current' => ['writerCurrent' => false],
            'partial_effects_nonzero' => ['partialEffectsCount' => 1],
            'partial_effects_null' => ['partialEffectsCount' => null],
            'retry_not_allowed' => ['retryAllowed' => false],
            'missing_absence_proof_ref' => ['absenceProofRef' => ''],
            'wrong_schema_version' => ['schemaVersion' => '1.0'],
            'policy_epoch_mismatch' => ['policyEpoch' => 9],
            'basis_key_mismatch' => ['basisKeySha256' => str_repeat('e', 64)],
            'attempt_key_mismatch' => ['attemptKey' => str_repeat('9', 64)],
            'body_digest_mismatch' => ['bodyDigestSha256' => str_repeat('f', 64)],
            'contradicting_invoice_id' => ['invoiceId' => 'doc_01J00000000000000000000099'],
        ];

        $totalRetryCalls = 0;
        foreach ($badCases as $label => $override) {
            $store = new C50aInMemoryFencedDeliveryConnection();
            $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
            $store->intents[self::INTENT_ID]['delivery_state'] = 'uncertain';
            $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

            $claimed = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);
            self::assertCount(1, $claimed);

            $res = $svc->deliverClaimedIntent(
                claimed: $claimed[0],
                context: $this->makeContext('worker-2'),
                externalSender: static function () use (&$totalRetryCalls, $label): array {
                    ++$totalRetryCalls;
                    throw new RuntimeException("Retry must be blocked for case: {$label}");
                },
                reconciler: static function (array $req) use ($override): array {
                    $base = [
                        'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                        'outcome' => 'confirmed_absent',
                        'confirmedAbsent' => true,
                        'retryAllowed' => true,
                        'oldDeliveryExcluded' => true,
                        'writerCurrent' => true,
                        'partialEffectsCount' => 0,
                        'basisKeySha256' => $req['basis_key_sha256'],
                        'attemptKey' => $req['attempt_key'],
                        'policyEpoch' => 7,
                        'absenceProofRef' => 'c49b:proof-case',
                    ];

                    return array_replace($base, $override);
                },
            );

            self::assertFalse($res['allowed'], "Case {$label} must fail closed");
            self::assertFalse($res['retry_allowed'], "Case {$label} must keep retry_allowed=false");
            self::assertSame('uncertain_held', $res['outcome'], "Case {$label} must stay uncertain_held");
            self::assertSame('commerce.retry_absence_unproven', $res['error_code'], "Case {$label} error code");
            self::assertNotEmpty($res['retry_blocked_reasons'], "Case {$label} must report blocked reason");
            self::assertSame(0, $res['effects']['write_requests'], "Case {$label} zero writes");
            self::assertSame(1, $res['effects']['reconcile_reads'], "Case {$label} one read");
            self::assertSame('/crm/deals', $res['back_route']);
            self::assertSame('uncertain', $store->intents[self::INTENT_ID]['delivery_state']);
        }

        self::assertSame(0, $totalRetryCalls, 'Zero outbound retries allowed on incomplete absence proofs');
    }

    #[Test]
    public function c50b_z290_proven_absence_executes_single_retry_o4_preserving_k4_and_h4(): void
    {
        $now = new DateTimeImmutable('2026-12-27T02:20:00Z');
        $clock = static fn (): DateTimeImmutable => $now;
        $payload = $this->loadZ287Payload();

        // Copy A: proven absence -> one retry with same o4/k4/h4 succeeds cleanly with 0 partial records.
        $store = new C50aInMemoryFencedDeliveryConnection();
        $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);

        $c1 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-1', 10, 30);
        $sentRequests = [];
        $r1 = $svc->deliverClaimedIntent(
            claimed: $c1[0],
            context: $this->makeContext('worker-1'),
            externalSender: static function (array $req) use (&$sentRequests): array {
                $sentRequests[] = $req;
                throw new RuntimeException('Aborted before acceptance');
            },
        );
        self::assertSame('uncertain_held', $r1['outcome']);
        self::assertCount(1, $sentRequests);

        $now = $now->modify('+5 seconds');
        $c2 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);
        self::assertSame(2, $c2[0]['fence_token']);
        self::assertTrue($c2[0]['requires_reconciliation']);

        $txDuringRetry = -1;
        $rRetry = $svc->deliverClaimedIntent(
            claimed: $c2[0],
            context: $this->makeContext('worker-2'),
            externalSender: static function (array $req) use (&$sentRequests, &$txDuringRetry, $store): array {
                $txDuringRetry = $store->transactionLevel();
                $sentRequests[] = $req;

                return [
                    'status' => 'confirmed',
                    'attempt_key' => $req['attempt_key'],
                    'body_digest_sha256' => $req['body_digest_sha256'],
                    'basis_key_sha256' => $req['basis_key_sha256'],
                    'invoice_id' => 'doc_01J00000000000000000000002',
                    'cmd_receipt_id' => 'rcp_01J00000000000000000000002',
                ];
            },
            reconciler: static fn (array $req): array => [
                'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                'outcome' => 'confirmed_absent',
                'retryAllowed' => true,
                'oldDeliveryExcluded' => true,
                'writerCurrent' => true,
                'partialEffectsCount' => 0,
                'basisKeySha256' => $req['basis_key_sha256'],
                'attemptKey' => $req['attempt_key'],
                'policyEpoch' => 7,
                'absenceProofRef' => 'c49b:req-z290-001',
            ],
        );

        self::assertSame(0, $txDuringRetry, 'S04: single retry must execute outside any DB transaction');
        self::assertCount(2, $sentRequests, 'Initial send + exactly one retry after proven absence');
        self::assertSame($sentRequests[0]['operation_id'], $sentRequests[1]['operation_id']);
        self::assertSame($sentRequests[0]['attempt_key'], $sentRequests[1]['attempt_key']);
        self::assertSame($sentRequests[0]['body_digest_sha256'], $sentRequests[1]['body_digest_sha256']);
        self::assertSame($sentRequests[0]['basis_key_sha256'], $sentRequests[1]['basis_key_sha256']);
        self::assertSame(3, $sentRequests[1]['fence_token']);
        self::assertTrue($sentRequests[1]['is_proven_absence_retry']);
        self::assertSame('c49b:req-z290-001', $sentRequests[1]['absence_proof_ref']);

        self::assertTrue($rRetry['allowed']);
        self::assertSame('reconciled', $rRetry['outcome']);
        self::assertTrue($rRetry['retried_after_proven_absence']);
        self::assertSame(2, $rRetry['prior_fence_token']);
        self::assertSame(3, $rRetry['fence_token']);
        self::assertSame('posted_confirmed', $rRetry['delivery_state']);
        self::assertSame('reconciled', $rRetry['link_state']);
        self::assertSame('doc_01J00000000000000000000002', $rRetry['target_doc_id']);
        self::assertSame('rcp_01J00000000000000000000002', $rRetry['cmd_receipt_id']);
        self::assertSame(1, $rRetry['effects']['write_requests']);
        self::assertSame(1, $rRetry['effects']['reconcile_reads']);
        self::assertSame(1, $rRetry['effects']['drafts_created']);
        self::assertSame(1, $rRetry['effects']['links_reconciled']);
        self::assertSame(1, $store->intents[self::INTENT_ID]['reconcile_retry_count']);

        // Second retry authorization on confirmed intent must be rejected.
        $afterConfirmed = $svc->authorizeAndClaimDraftRetry(
            self::ACCOUNT_ID,
            self::COMPANY_A,
            self::INTENT_ID,
            'worker-2',
            3,
            self::OPERATION_ID,
            (string) $payload['attempt']['attemptKey'],
            (string) $payload['attempt']['bodyDigestSha256'],
            'c49b:req-z290-002',
            true,
            true,
            0,
            true,
        );
        self::assertFalse($afterConfirmed['authorized']);
        self::assertSame('already_confirmed', $afterConfirmed['rejection_reason']);

        // Copy B: if the single retry itself drops, intent stays uncertain and replaying the SAME proof ref is rejected.
        $storeB = new C50aInMemoryFencedDeliveryConnection();
        $storeB->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $storeB->intents[self::INTENT_ID]['delivery_state'] = 'uncertain';
        $svcB = new DraftIntentFencedDeliveryService($storeB, $this->jcs, $clock);

        $cb1 = $svcB->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);
        $retryCountB = 0;
        $rb1 = $svcB->deliverClaimedIntent(
            claimed: $cb1[0],
            context: $this->makeContext('worker-2'),
            externalSender: static function () use (&$retryCountB): array {
                ++$retryCountB;
                throw new RuntimeException('Retry transport dropped');
            },
            reconciler: static fn (array $req): array => [
                'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                'outcome' => 'confirmed_absent',
                'retryAllowed' => true,
                'oldDeliveryExcluded' => true,
                'writerCurrent' => true,
                'partialEffectsCount' => 0,
                'basisKeySha256' => $req['basis_key_sha256'],
                'attemptKey' => $req['attempt_key'],
                'policyEpoch' => 7,
                'absenceProofRef' => 'c49b:req-replayed',
            ],
        );
        self::assertSame(1, $retryCountB);
        self::assertFalse($rb1['allowed']);
        self::assertSame('uncertain_held', $rb1['outcome']);
        self::assertTrue($rb1['retried_after_proven_absence']);
        self::assertSame(0, $rb1['effects']['drafts_created']);
        self::assertSame(0, $rb1['effects']['links_reconciled']);

        $now = $now->modify('+5 seconds');
        $cb2 = $svcB->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-3', 10, 30);
        $rb2 = $svcB->deliverClaimedIntent(
            claimed: $cb2[0],
            context: $this->makeContext('worker-3'),
            externalSender: static function () use (&$retryCountB): array {
                ++$retryCountB;

                return ['status' => 'confirmed'];
            },
            reconciler: static fn (array $req): array => [
                'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                'outcome' => 'confirmed_absent',
                'retryAllowed' => true,
                'oldDeliveryExcluded' => true,
                'writerCurrent' => true,
                'partialEffectsCount' => 0,
                'basisKeySha256' => $req['basis_key_sha256'],
                'attemptKey' => $req['attempt_key'],
                'policyEpoch' => 7,
                'absenceProofRef' => 'c49b:req-replayed',
            ],
        );
        self::assertSame(1, $retryCountB, 'Replayed absence_proof_ref must NOT trigger a second retry');
        self::assertFalse($rb2['allowed']);
        self::assertSame('absence_proof_already_consumed', $rb2['rejection_reason']);
    }

    #[Test]
    public function c50b_z295_f3_disabled_blocks_retry_even_when_absent_and_allows_reconcile_read_after_q4(): void
    {
        $now = new DateTimeImmutable('2026-12-27T02:30:00Z');
        $clock = static fn (): DateTimeImmutable => $now;
        $payload = $this->loadZ287Payload();

        // Copy 1: F3 disabled before retry delivery -> even confirmed_absent keeps o4 paused with 0 writes.
        $store1 = new C50aInMemoryFencedDeliveryConnection();
        $store1->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $store1->intents[self::INTENT_ID]['delivery_state'] = 'uncertain';
        $svc1 = new DraftIntentFencedDeliveryService($store1, $this->jcs, $clock);
        $c1 = $svc1->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);

        $writeCalls = 0;
        $rPaused = $svc1->deliverClaimedIntent(
            claimed: $c1[0],
            context: $this->makeContext('worker-2', f3DeliveryEnabled: false),
            externalSender: static function () use (&$writeCalls): array {
                ++$writeCalls;

                return ['status' => 'confirmed'];
            },
            reconciler: static fn (array $req): array => [
                'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                'outcome' => 'confirmed_absent',
                'retryAllowed' => true,
                'oldDeliveryExcluded' => true,
                'writerCurrent' => true,
                'partialEffectsCount' => 0,
                'basisKeySha256' => $req['basis_key_sha256'],
                'attemptKey' => $req['attempt_key'],
                'policyEpoch' => 7,
                'absenceProofRef' => 'c49b:req-f3-off',
            ],
        );
        self::assertFalse($rPaused['allowed']);
        self::assertFalse($rPaused['retry_allowed']);
        self::assertTrue($rPaused['absence_proven']);
        self::assertSame('commerce.f3_delivery_disabled', $rPaused['error_code']);
        self::assertSame(0, $writeCalls);
        self::assertSame(0, $rPaused['effects']['write_requests']);
        self::assertSame(1, $rPaused['effects']['reconcile_reads']);
        self::assertSame('uncertain', $store1->intents[self::INTENT_ID]['delivery_state']);
        self::assertSame('/crm/deals', $rPaused['recovery']['back_route']);

        // Copy 2: F3 disabled AFTER q4 fixation -> read-only reconcile still confirms single d + q4 with 0 writes.
        $store2 = new C50aInMemoryFencedDeliveryConnection();
        $store2->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
        $store2->intents[self::INTENT_ID]['delivery_state'] = 'uncertain';
        $svc2 = new DraftIntentFencedDeliveryService($store2, $this->jcs, $clock);
        $c2 = $svc2->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);

        $rReconciled = $svc2->deliverClaimedIntent(
            claimed: $c2[0],
            context: $this->makeContext('worker-2', f3DeliveryEnabled: false),
            externalSender: static function () use (&$writeCalls): array {
                ++$writeCalls;

                return ['status' => 'confirmed'];
            },
            reconciler: static fn (array $req): array => [
                'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                'outcome' => 'committed',
                'retryAllowed' => false,
                'digestVerified' => true,
                'basisKeySha256' => $req['basis_key_sha256'],
                'attemptKey' => $req['attempt_key'],
                'bodyDigestSha256' => $req['body_digest_sha256'],
                'invoiceId' => 'doc_01J00000000000000000000003',
                'cmdReceiptId' => 'rcp_01J00000000000000000000003',
                'policyEpoch' => 7,
            ],
        );
        self::assertSame(0, $writeCalls);
        self::assertTrue($rReconciled['allowed']);
        self::assertSame('reconciled', $rReconciled['outcome']);
        self::assertSame('doc_01J00000000000000000000003', $rReconciled['target_doc_id']);
        self::assertSame('rcp_01J00000000000000000000003', $rReconciled['cmd_receipt_id']);
        self::assertSame(0, $rReconciled['effects']['write_requests']);
        self::assertSame(1, $rReconciled['effects']['reconcile_reads']);
        self::assertSame(1, $rReconciled['effects']['links_reconciled']);
    }

    #[Test]
    public function c50b_committed_wire_guards_reject_bad_schema_unverified_digest_and_stale_epoch(): void
    {
        $now = new DateTimeImmutable('2026-12-27T02:40:00Z');
        $clock = static fn (): DateTimeImmutable => $now;
        $payload = $this->loadZ287Payload();

        $cases = [
            'bad_schema' => [
                'resp' => ['schemaVersion' => '1.0', 'digestVerified' => true, 'policyEpoch' => 7],
                'outcome' => 'conflict_flagged',
                'code' => 'commerce.receipt_verification_mismatch',
            ],
            'digest_unverified' => [
                'resp' => ['schemaVersion' => '2.0', 'digestVerified' => false, 'policyEpoch' => 7],
                'outcome' => 'conflict_flagged',
                'code' => 'commerce.receipt_verification_mismatch',
            ],
            'stale_policy_epoch' => [
                'resp' => ['schemaVersion' => '2.0', 'digestVerified' => true, 'policyEpoch' => 9],
                'outcome' => 'uncertain_held',
                'code' => 'commerce.delivery_policy_epoch_stale',
            ],
        ];

        foreach ($cases as $label => $cfg) {
            $store = new C50aInMemoryFencedDeliveryConnection();
            $store->seedPendingV2Intent($payload, self::INTENT_ID, $this->jcs);
            $store->intents[self::INTENT_ID]['delivery_state'] = 'uncertain';
            $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, $clock);
            $c = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-2', 10, 30);

            $res = $svc->deliverClaimedIntent(
                claimed: $c[0],
                context: $this->makeContext('worker-2'),
                externalSender: static fn (): array => throw new RuntimeException('No writes allowed'),
                reconciler: static fn (array $req): array => array_merge([
                    'outcome' => 'committed',
                    'basisKeySha256' => $req['basis_key_sha256'],
                    'attemptKey' => $req['attempt_key'],
                    'bodyDigestSha256' => $req['body_digest_sha256'],
                    'invoiceId' => 'doc_01J00000000000000000000004',
                    'cmdReceiptId' => 'rcp_01J00000000000000000000004',
                ], $cfg['resp']),
            );
            self::assertFalse($res['allowed'], $label);
            self::assertSame($cfg['outcome'], $res['outcome'], $label);
            self::assertSame($cfg['code'], $res['error_code'], $label);
            self::assertSame(0, $res['effects']['links_reconciled'], $label);
            self::assertNull($store->getLinkTargetDocId(self::INTENT_ID), $label);
            if ($label === 'stale_policy_epoch') {
                self::assertTrue($res['response_hidden']);
            }
        }
    }

    private function makeContext(
        string $workerId,
        string $companyId = self::COMPANY_A,
        bool $f3DeliveryEnabled = true,
        string $configuredLeaderMode = 'command',
        bool $backgroundDelegationApproved = false,
        int $assignmentEpoch = 7,
        int $mappingVersion = 3,
        int $crmPolicyEpoch = 7,
        int $aifinaPolicyEpoch = 7,
        int $appSeatEpoch = 6,
        int $roleEpoch = 1,
        int $appGrantEpoch = 1,
        bool $aifinaLeaseConfirmed = true,
        bool $seatReadOnlyOverQuota = false,
        bool $grantRevoked = false,
        bool $delegationRevoked = false,
        bool $reconciliationEnabled = true,
    ): DraftDeliveryContext {
        return new DraftDeliveryContext(
            workerId: $workerId,
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            f3DeliveryEnabled: $f3DeliveryEnabled,
            configuredLeaderMode: $configuredLeaderMode,
            backgroundDelegationApproved: $backgroundDelegationApproved,
            assignmentEpoch: $assignmentEpoch,
            mappingVersion: $mappingVersion,
            crmPolicyEpoch: $crmPolicyEpoch,
            aifinaPolicyEpoch: $aifinaPolicyEpoch,
            appSeatEpoch: $appSeatEpoch,
            roleEpoch: $roleEpoch,
            appGrantEpoch: $appGrantEpoch,
            aifinaLeaseConfirmed: $aifinaLeaseConfirmed,
            seatReadOnlyOverQuota: $seatReadOnlyOverQuota,
            grantRevoked: $grantRevoked,
            sessionRevoked: false,
            delegationRevoked: $delegationRevoked,
            reconciliationEnabled: $reconciliationEnabled,
            backRoute: '/crm/deals',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function loadZ287Payload(): array
    {
        $path = dirname(__DIR__, 5).'/contracts/crm/aifina/commerce-invoice-draft.v2.examples.json';
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        /** @var array<string, mixed> $examples */
        $examples = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $positive */
        $positive = $examples['positive'];
        /** @var array<string, mixed> $payload */
        $payload = $positive['Z287_command_X_rev4_P3'];

        return $payload;
    }
}

/**
 * In-memory stub mirroring `integration.aifina_claim_draft_intents_v2` and
 * `integration.aifina_apply_draft_fenced_outcome_v2` for fast unit tests.
 * Real PostgreSQL 19.0 SQL RPCs are verified separately.
 */
final class C50aInMemoryFencedDeliveryConnection extends Connection
{
    /** @var array<string, array<string, mixed>> */
    public array $intents = [];

    /** @var array<string, array<string, mixed>> */
    public array $links = [];

    public bool $simulateOpenTransaction = false;

    private int $txDepth = 0;

    public function __construct()
    {
        // Bypass PDO initialization for pure unit testing.
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function seedPendingV2Intent(array $payload, string $intentId, JcsCanonicalizer $jcs): void
    {
        /** @var array<string, mixed> $basis */
        $basis = $payload['basis'];
        /** @var array<string, mixed> $attempt */
        $attempt = $payload['attempt'];
        $canonicalJson = $jcs->canonicalizeValue($payload, true);

        $this->intents[$intentId] = [
            'id' => $intentId,
            'account_id' => (string) $basis['accountId'],
            'company_id' => (string) $basis['companyId'],
            'operation_id' => (string) $attempt['operationId'],
            'basis_key_sha256' => (string) $payload['basisKeySha256'],
            'attempt_key' => (string) $attempt['attemptKey'],
            'payload_jcs' => $canonicalJson,
            'payload_jcs_sha256' => (string) $attempt['bodyDigestSha256'],
            'snapshot_revision' => (int) $attempt['snapshotRevision'],
            'leader_mode' => (string) $attempt['leaderMode'],
            'delegation_ref' => $attempt['delegationRef'] ?? null,
            'admission_crm_policy_epoch' => 7,
            'admission_aifina_policy_epoch' => 7,
            'admission_mapping_version' => 3,
            'admission_assignment_epoch' => 7,
            'admission_app_seat_epoch' => 6,
            'delivery_state' => 'pending',
            'fence_token' => 0,
            'lease_owner_id' => null,
            'locked_until' => null,
            'attempt_count' => 0,
            'reconcile_retry_count' => 0,
            'absence_proven_at' => null,
            'absence_proof_ref' => null,
            'absence_old_delivery_excluded' => null,
            'absence_writer_current' => null,
            'absence_partial_effects_count' => null,
            'cursor_seq' => 1,
            'last_error_code' => null,
        ];

        $this->links[$intentId] = [
            'basis_key_sha256' => (string) $payload['basisKeySha256'],
            'link_state' => 'ready',
            'target_doc_id' => null,
            'cmd_receipt_id' => null,
        ];
    }

    public function getLinkTargetDocId(string $intentId): ?string
    {
        $val = $this->links[$intentId]['target_doc_id'] ?? null;

        return is_string($val) ? $val : null;
    }

    public function transactionLevel(): int
    {
        return $this->simulateOpenTransaction ? 1 : $this->txDepth;
    }

    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        ++$this->txDepth;
        try {
            return $callback($this);
        } finally {
            --$this->txDepth;
        }
    }

    /**
     * @param array<int, mixed> $bindings
     * @param array<int|string, mixed> $fetchUsing
     * @return list<object>
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        if (str_contains($query, 'integration.aifina_claim_draft_intents_v2')) {
            return $this->handleClaim($bindings);
        }
        if (str_contains($query, 'integration.aifina_apply_draft_fenced_outcome_v2')) {
            return $this->handleApply($bindings);
        }
        if (str_contains($query, 'integration.aifina_authorize_and_claim_draft_retry_v2')) {
            return $this->handleAuthorizeAndClaimRetry($bindings);
        }

        throw new RuntimeException('Unexpected SQL in C50aInMemoryFencedDeliveryConnection: '.$query);
    }

    /**
     * @param array<int, mixed> $b
     * @return list<object>
     */
    private function handleClaim(array $b): array
    {
        $accountId = (string) $b[0];
        $companyId = (string) $b[1];
        $workerId = trim((string) $b[2]);
        $now = new DateTimeImmutable((string) $b[3]);
        $leaseUntilIso = (string) $b[4];
        $limit = (int) $b[5];

        $out = [];
        foreach ($this->intents as $id => &$intent) {
            if (count($out) >= $limit) {
                break;
            }
            if ($intent['account_id'] !== $accountId || $intent['company_id'] !== $companyId) {
                continue;
            }
            $state = (string) $intent['delivery_state'];
            $lockedUntil = is_string($intent['locked_until']) ? new DateTimeImmutable($intent['locked_until']) : null;
            $claimable = $state === 'pending'
                || (in_array($state, ['in_flight', 'uncertain'], true) && ($lockedUntil === null || $lockedUntil <= $now));
            if (! $claimable) {
                continue;
            }

            $priorState = $state;
            $requiresReconcile = in_array($priorState, ['in_flight', 'uncertain'], true);
            $intent['delivery_state'] = $requiresReconcile ? 'uncertain' : 'in_flight';
            $intent['fence_token'] = ((int) $intent['fence_token']) + 1;
            $intent['lease_owner_id'] = $workerId;
            $intent['locked_until'] = $leaseUntilIso;
            $intent['attempt_count'] = ((int) $intent['attempt_count']) + 1;

            if (isset($this->links[$id]) && ! in_array($this->links[$id]['link_state'], ['reconciled', 'conflict'], true)) {
                $this->links[$id]['link_state'] = $requiresReconcile ? 'unknown' : 'in_flight';
            }

            $row = $intent;
            $row['prior_delivery_state'] = $priorState;
            $row['requires_reconciliation'] = $requiresReconcile;
            $out[] = (object) $row;
        }
        unset($intent);

        return $out;
    }

    /**
     * @param array<int, mixed> $b
     * @return list<object>
     */
    private function handleApply(array $b): array
    {
        $accountId = (string) $b[0];
        $companyId = (string) $b[1];
        $intentId = (string) $b[2];
        $workerId = trim((string) $b[3]);
        $expectedFence = (int) $b[4];
        $nextDelivery = (string) $b[5];
        $nextLink = (string) $b[6];
        $preDispatchAborted = $b[7] === 'true' || $b[7] === true;
        $targetDocId = is_string($b[8]) ? $b[8] : null;
        $cmdReceiptId = is_string($b[9]) ? $b[9] : null;
        $errorCode = is_string($b[10]) ? $b[10] : null;
        $now = new DateTimeImmutable((string) $b[11]);

        if (! isset($this->intents[$intentId])) {
            return [(object) ['applied' => false, 'rejection_reason' => 'not_found']];
        }

        $intent = &$this->intents[$intentId];
        $link = &$this->links[$intentId];

        if ($intent['account_id'] !== $accountId || $intent['company_id'] !== $companyId) {
            return [(object) ['applied' => false, 'rejection_reason' => 'not_found']];
        }
        if ($intent['delivery_state'] === 'posted_confirmed' || $link['link_state'] === 'reconciled') {
            return [(object) [
                'applied' => false,
                'rejection_reason' => 'already_confirmed',
                'current_fence_token' => $intent['fence_token'],
                'current_delivery_state' => $intent['delivery_state'],
                'current_link_state' => $link['link_state'],
                'target_doc_id' => $link['target_doc_id'],
                'cmd_receipt_id' => $link['cmd_receipt_id'],
            ]];
        }
        if ((int) $intent['fence_token'] !== $expectedFence) {
            return [(object) [
                'applied' => false,
                'rejection_reason' => 'stale_fence_token',
                'current_fence_token' => $intent['fence_token'],
                'current_delivery_state' => $intent['delivery_state'],
                'current_link_state' => $link['link_state'],
                'target_doc_id' => $link['target_doc_id'],
                'cmd_receipt_id' => $link['cmd_receipt_id'],
            ]];
        }
        if ($intent['lease_owner_id'] !== $workerId) {
            return [(object) [
                'applied' => false,
                'rejection_reason' => 'owner_mismatch',
                'current_fence_token' => $intent['fence_token'],
                'current_delivery_state' => $intent['delivery_state'],
                'current_link_state' => $link['link_state'],
                'target_doc_id' => $link['target_doc_id'],
                'cmd_receipt_id' => $link['cmd_receipt_id'],
            ]];
        }
        $lockedUntil = is_string($intent['locked_until']) ? new DateTimeImmutable($intent['locked_until']) : null;
        if ($lockedUntil === null || $lockedUntil <= $now) {
            return [(object) [
                'applied' => false,
                'rejection_reason' => 'lease_expired',
                'current_fence_token' => $intent['fence_token'],
                'current_delivery_state' => $intent['delivery_state'],
                'current_link_state' => $link['link_state'],
                'target_doc_id' => $link['target_doc_id'],
                'cmd_receipt_id' => $link['cmd_receipt_id'],
            ]];
        }
        if ($nextDelivery === 'pending' && ($intent['delivery_state'] === 'uncertain' || ! $preDispatchAborted)) {
            return [(object) [
                'applied' => false,
                'rejection_reason' => 'uncertain_cannot_reset_to_pending',
                'current_fence_token' => $intent['fence_token'],
                'current_delivery_state' => $intent['delivery_state'],
                'current_link_state' => $link['link_state'],
                'target_doc_id' => $link['target_doc_id'],
                'cmd_receipt_id' => $link['cmd_receipt_id'],
            ]];
        }

        $intent['delivery_state'] = $nextDelivery;
        $intent['last_error_code'] = $errorCode;
        $intent['locked_until'] = null;
        $intent['lease_owner_id'] = null;

        $link['link_state'] = $nextLink;
        $link['target_doc_id'] = $link['target_doc_id'] ?? $targetDocId;
        $link['cmd_receipt_id'] = $link['cmd_receipt_id'] ?? $cmdReceiptId;

        return [(object) [
            'applied' => true,
            'rejection_reason' => null,
            'current_fence_token' => $intent['fence_token'],
            'current_delivery_state' => $intent['delivery_state'],
            'current_link_state' => $link['link_state'],
            'target_doc_id' => $link['target_doc_id'],
            'cmd_receipt_id' => $link['cmd_receipt_id'],
        ]];
    }

    /**
     * @param array<int, mixed> $b
     * @return list<object>
     */
    private function handleAuthorizeAndClaimRetry(array $b): array
    {
        $accountId = (string) $b[0];
        $companyId = (string) $b[1];
        $intentId = (string) $b[2];
        $workerId = trim((string) $b[3]);
        $expectedFence = (int) $b[4];
        $operationId = (string) $b[5];
        $attemptKey = trim((string) $b[6]);
        $bodyDigest = trim((string) $b[7]);
        $proofRef = trim((string) $b[8]);
        $oldExcluded = $b[9] === 'true' || $b[9] === true;
        $writerCurrent = $b[10] === 'true' || $b[10] === true;
        $partialEffects = $b[11];
        $retryAllowed = $b[12] === 'true' || $b[12] === true;
        $now = new DateTimeImmutable((string) $b[13]);
        $leaseUntilIso = (string) $b[14];

        if (! isset($this->intents[$intentId])) {
            return [(object) ['authorized' => false, 'rejection_reason' => 'not_found']];
        }

        $intent = &$this->intents[$intentId];
        $link = &$this->links[$intentId];

        if ($intent['account_id'] !== $accountId || $intent['company_id'] !== $companyId) {
            return [(object) ['authorized' => false, 'rejection_reason' => 'not_found']];
        }
        $reject = static fn (string $reason) => [(object) [
            'authorized' => false,
            'rejection_reason' => $reason,
            'fence_token' => $intent['fence_token'],
            'operation_id' => $intent['operation_id'],
            'attempt_key' => $intent['attempt_key'],
            'body_digest_sha256' => $intent['payload_jcs_sha256'],
            'delivery_state' => $intent['delivery_state'],
            'link_state' => $link['link_state'],
            'lease_owner_id' => $intent['lease_owner_id'],
            'locked_until' => $intent['locked_until'],
            'attempt_count' => $intent['attempt_count'],
            'reconcile_retry_count' => $intent['reconcile_retry_count'],
            'target_doc_id' => $link['target_doc_id'],
            'cmd_receipt_id' => $link['cmd_receipt_id'],
        ]];

        if ($intent['delivery_state'] === 'posted_confirmed' || $link['link_state'] === 'reconciled' || $link['target_doc_id'] !== null) {
            return $reject('already_confirmed');
        }
        if (in_array($link['link_state'], ['conflict', 'isolated_zero_targets', 'isolated_ambiguous_multiple'], true)) {
            return $reject('link_state_blocked');
        }
        if ($proofRef === '') {
            return $reject('absence_unproven');
        }
        if (! $retryAllowed) {
            return $reject('retry_not_allowed');
        }
        if (! $oldExcluded) {
            return $reject('old_delivery_not_excluded');
        }
        if (! $writerCurrent) {
            return $reject('writer_not_current');
        }
        if ($partialEffects !== 0) {
            return $reject('partial_effects_present');
        }
        if ($intent['delivery_state'] !== 'uncertain') {
            return $reject('not_uncertain');
        }
        if ((int) $intent['fence_token'] !== $expectedFence) {
            return $reject('stale_fence_token');
        }
        if ($intent['lease_owner_id'] !== $workerId) {
            return $reject('owner_mismatch');
        }
        $lockedUntil = is_string($intent['locked_until']) ? new DateTimeImmutable($intent['locked_until']) : null;
        if ($lockedUntil === null || $lockedUntil <= $now) {
            return $reject('lease_expired');
        }
        if (
            $intent['operation_id'] !== $operationId
            || $intent['attempt_key'] !== $attemptKey
            || $intent['payload_jcs_sha256'] !== $bodyDigest
        ) {
            return $reject('key_rotation_forbidden');
        }
        if (is_string($intent['absence_proof_ref']) && $intent['absence_proof_ref'] === $proofRef) {
            return $reject('absence_proof_already_consumed');
        }

        $intent['delivery_state'] = 'in_flight';
        $intent['fence_token'] = ((int) $intent['fence_token']) + 1;
        $intent['lease_owner_id'] = $workerId;
        $intent['locked_until'] = $leaseUntilIso;
        $intent['attempt_count'] = ((int) $intent['attempt_count']) + 1;
        $intent['reconcile_retry_count'] = ((int) $intent['reconcile_retry_count']) + 1;
        $intent['absence_proven_at'] = $now->format('Y-m-d\TH:i:s.u\Z');
        $intent['absence_proof_ref'] = $proofRef;
        $intent['absence_old_delivery_excluded'] = true;
        $intent['absence_writer_current'] = true;
        $intent['absence_partial_effects_count'] = 0;
        $intent['last_error_code'] = null;
        $link['link_state'] = 'in_flight';

        return [(object) [
            'authorized' => true,
            'rejection_reason' => null,
            'fence_token' => $intent['fence_token'],
            'operation_id' => $intent['operation_id'],
            'attempt_key' => $intent['attempt_key'],
            'body_digest_sha256' => $intent['payload_jcs_sha256'],
            'delivery_state' => $intent['delivery_state'],
            'link_state' => $link['link_state'],
            'lease_owner_id' => $intent['lease_owner_id'],
            'locked_until' => $intent['locked_until'],
            'attempt_count' => $intent['attempt_count'],
            'reconcile_retry_count' => $intent['reconcile_retry_count'],
            'target_doc_id' => $link['target_doc_id'],
            'cmd_receipt_id' => $link['cmd_receipt_id'],
        ]];
    }
}
