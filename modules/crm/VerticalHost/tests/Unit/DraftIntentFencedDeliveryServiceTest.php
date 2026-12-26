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
        bool $aifinaLeaseConfirmed = true,
        bool $seatReadOnlyOverQuota = false,
        bool $grantRevoked = false,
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
            roleEpoch: 1,
            appGrantEpoch: 1,
            aifinaLeaseConfirmed: $aifinaLeaseConfirmed,
            seatReadOnlyOverQuota: $seatReadOnlyOverQuota,
            grantRevoked: $grantRevoked,
            sessionRevoked: false,
            delegationRevoked: false,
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
}
