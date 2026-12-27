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
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\DealSettlementProjectionApplier;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * Protocol regression tests for FlexCRM restore before `q4` (`Z304`, `C63a`).
 *
 * Explicitly documented neighbor stubs:
 * - `RestoreProtocolStubConnection` substitutes PostgreSQL 19 `integration.aifina_*` RPCs
 *   for fast unit execution; real SQL migrations `000100`-`000800`, `FORCE RLS`, `S08`, and
 *   atomic finalization are verified separately against ephemeral PostgreSQL 19.0 in
 *   `proof/C63a/verify_c63a_pg19.php`.
 * - `$externalSender` and `$reconciler` closures substitute Aifina C49a/C49b HTTP endpoints.
 *
 * Pins live deviations discovered during C63a protocol audit:
 * - DEV-C63A-01: `DraftDeliveryContext` does not yet carry out-of-snapshot `recoveryGeneration`.
 * - DEV-C63A-02: `DraftIntentFencedDeliveryService::deliverClaimedIntent()` blocks even C49b
 *   reconciliation reads with `409 commerce.delivery_assignment_changed` when `assignmentEpoch`
 *   shifts `7 -> 8` before explicit re-admission (safe fail-closed pause, zero writes).
 */
final class FlexRestoreRecoveryProtocolTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string INTENT_ID = '01940000-0000-7000-8000-000000000040';
    private const string DEAL_ID = '01940000-0000-7000-8000-000000000012';
    private const string TENANT_ORG_ID = 'org_01J00000000000000000000001';
    private const string TENANT_ID = 'ten_01J00000000000000000000001';
    private const string SUB_ID = 'sub_01J9Z8K4M2N6P8Q0R2S4T6V001';
    private const string DOC_A = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183';
    private const string DOC_B = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184';
    private const string DOC_D = 'doc_01J00000000000000000000001';
    private const string RCP_Q4 = 'rcp_01J00000000000000000000001';
    private const string BUILD_7 = '01940000-0000-7000-8000-00000000d007';
    private const string BUILD_8 = '01940000-0000-7000-8000-00000000d008';

    private JcsCanonicalizer $jcs;

    protected function setUp(): void
    {
        $this->jcs = new JcsCanonicalizer();
    }

    #[Test]
    public function restored_intent_before_q4_pauses_on_assignment_shift_and_sends_zero_second_writes(): void
    {
        $now = new DateTimeImmutable('2026-12-27T10:00:00Z', new DateTimeZone('UTC'));
        $store = new RestoreProtocolStubConnection($this->jcs);
        $svc = new DraftIntentFencedDeliveryService($store, $this->jcs, static function () use (&$now): DateTimeImmutable {
            return $now;
        });

        // 1. Pre-restore claim on assignment 7 (`o4`, fence_token=1), then lease expires (lost answer).
        $w1 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-old', 10, 30);
        self::assertCount(1, $w1);
        self::assertSame(1, $w1[0]['fence_token']);
        self::assertSame('in_flight', $w1[0]['delivery_state']);
        self::assertFalse($w1[0]['requires_reconciliation']);

        // Advance clock past lease expiry to simulate restored snapshot holding an expired in-flight o4.
        $now = $now->modify('+45 seconds');
        $w2 = $svc->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-recovery', 10, 30);
        self::assertCount(1, $w2);
        self::assertSame(2, $w2[0]['fence_token']);
        self::assertSame('uncertain', $w2[0]['delivery_state']);
        self::assertTrue($w2[0]['requires_reconciliation']);

        // 2. Late outcome from stale worker (`fence_token=1`) is rejected with zero mutations.
        $staleOutcome = $svc->applyFencedOutcome(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            intentId: self::INTENT_ID,
            workerId: 'worker-old',
            expectedFenceToken: 1,
            nextDeliveryState: 'delivered_awaiting_posting',
            nextLinkState: 'reconciled',
            preDispatchAborted: false,
            targetDocId: self::DOC_D,
            cmdReceiptId: self::RCP_Q4,
            errorCode: null,
        );
        self::assertFalse($staleOutcome['applied']);
        self::assertSame('stale_fence_token', $staleOutcome['rejection_reason']);
        self::assertSame(0, $store->linkReconciledCount);

        // 3. Stale task with drifted assignmentEpoch (7 -> 8) is stopped fail-closed BEFORE any write
        //    (DEV-C63A-02: even C49b read is blocked until explicit re-admission at epoch 8).
        $writes = 0;
        $reads = 0;
        $paused = $svc->deliverClaimedIntent(
            claimed: $w2[0],
            context: $this->makeContext('worker-recovery', assignmentEpoch: 8),
            externalSender: static function () use (&$writes): array {
                ++$writes;

                return [];
            },
            reconciler: static function () use (&$reads): array {
                ++$reads;

                return [];
            },
        );
        self::assertFalse($paused['allowed']);
        self::assertSame('commerce.delivery_assignment_changed', $paused['error_code']);
        self::assertSame(0, $writes, 'Loss of local link must never cause a second write');
        self::assertSame(0, $reads, 'DEV-C63A-02: assignment drift pauses even C49b read pending re-admission');
        self::assertSame(0, $store->linkReconciledCount);

        // 4. After verifying original pair at epoch 7 via C49b (0 writes, 1 read), link D -> d reconciles once
        //    as `delivered_awaiting_posting` (never `posted_confirmed`).
        $reconciled = $svc->deliverClaimedIntent(
            claimed: $w2[0],
            context: $this->makeContext('worker-recovery', assignmentEpoch: 7),
            externalSender: static function () use (&$writes): array {
                ++$writes;

                return [];
            },
            reconciler: function (array $req) use (&$reads): array {
                ++$reads;

                return [
                    'status' => 'confirmed',
                    'schemaVersion' => DraftIntentFencedDeliveryService::RECEIPT_SCHEMA_V2,
                    'orgId' => self::TENANT_ORG_ID,
                    'dealId' => self::DEAL_ID,
                    'basisKeySha256' => $req['basis_key_sha256'],
                    'attempt_key' => $req['attempt_key'],
                    'body_digest_sha256' => $req['body_digest_sha256'],
                    'state' => 'DRAFT',
                    'documentVersion' => 1,
                    'invoice_id' => self::DOC_D,
                    'cmd_receipt_id' => self::RCP_Q4,
                    'policy_epoch' => 7,
                    'idempotencyReplayed' => false,
                ];
            },
        );
        self::assertTrue($reconciled['allowed'], json_encode($reconciled, JSON_THROW_ON_ERROR));
        self::assertSame(0, $writes, 'Reconciliation must issue zero write commands');
        self::assertSame(1, $reads);
        self::assertSame('delivered_awaiting_posting', $reconciled['delivery_state']);
        self::assertSame('reconciled', $reconciled['link_state']);
        self::assertSame(self::DOC_D, $reconciled['target_doc_id']);
        self::assertSame(self::RCP_Q4, $reconciled['cmd_receipt_id']);
        self::assertSame(1, $store->linkReconciledCount);
        self::assertTrue($store->legacyWriteFrozen);

        // 5. Repeat finalization on same fence is idempotent (still 1 link); stale fence is rejected.
        $replay = $svc->finalizeDraftReceipt(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            intentId: self::INTENT_ID,
            workerId: 'worker-recovery',
            expectedFenceToken: 2,
            expectedTenantOrgId: self::TENANT_ORG_ID,
            expectedDealId: self::DEAL_ID,
            expectedBasisKeySha256: $store->intent['basis_key_sha256'],
            expectedAttemptKey: $store->intent['attempt_key'],
            expectedBodyDigestSha256: $store->intent['payload_jcs_sha256'],
            receiptSchemaVersion: '2.0',
            targetDocId: self::DOC_D,
            cmdReceiptId: self::RCP_Q4,
            targetDocState: 'DRAFT',
            targetDocVersion: 1,
        );
        self::assertFalse($replay['applied']);
        self::assertTrue($replay['idempotent_replay']);
        self::assertSame(1, $store->linkReconciledCount);

        $staleReplay = $svc->finalizeDraftReceipt(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            intentId: self::INTENT_ID,
            workerId: 'worker-old',
            expectedFenceToken: 1,
            expectedTenantOrgId: self::TENANT_ORG_ID,
            expectedDealId: self::DEAL_ID,
            expectedBasisKeySha256: $store->intent['basis_key_sha256'],
            expectedAttemptKey: $store->intent['attempt_key'],
            expectedBodyDigestSha256: $store->intent['payload_jcs_sha256'],
            receiptSchemaVersion: '2.0',
            targetDocId: self::DOC_D,
            cmdReceiptId: self::RCP_Q4,
            targetDocState: 'DRAFT',
            targetDocVersion: 1,
        );
        self::assertFalse($staleReplay['applied']);
        self::assertFalse($staleReplay['idempotent_replay']);
        self::assertSame('stale_fence_token', $staleReplay['rejection_reason']);

        // 6. Pin DEV-C63A-01: DraftDeliveryContext lacks an explicit recoveryGeneration property.
        $ref = new ReflectionClass(DraftDeliveryContext::class);
        self::assertFalse(
            $ref->hasProperty('recoveryGeneration'),
            'DEV-C63A-01 pinned: update C63a protocol note once recoveryGeneration is added to DraftDeliveryContext',
        );
    }

    #[Test]
    public function projection_rejects_old_generation_and_rebuilds_r13_on_assignment_8(): void
    {
        $now = new DateTimeImmutable('2026-12-27T10:05:00Z', new DateTimeZone('UTC'));
        $store = new RestoreProtocolStubConnection($this->jcs);
        $applier = new DealSettlementProjectionApplier($store, $this->jcs, static fn (): DateTimeImmutable => $now);

        $scope7 = $this->projectionScope(assignmentEpoch: 7, consumerRestoreGeneration: 1, writerEpoch: 1);
        $scope8 = $this->projectionScope(assignmentEpoch: 8, consumerRestoreGeneration: 2, writerEpoch: 2);

        $_ = $applier->beginStagingBuild(self::BUILD_7, $scope7);
        $rowsR12 = [
            $this->invoiceRow('r12', self::DOC_A, '1000000', '700000', '300000', 'PARTIAL'),
            $this->invoiceRow('r12', self::DOC_B, '250000', '0', '250000', 'UNPAID'),
        ];
        $_ = $applier->applySnapshotPage($this->snapshotJson($scope7, 'r12', $rowsR12, 100), $scope7, self::BUILD_7);
        $pub7 = $applier->verifyAndPublishBuildStrict(self::BUILD_7, $this->liveScope($scope7), $rowsR12, 'r12', true);
        self::assertSame('published', $pub7['state']);
        self::assertSame('550000', $pub7['totalsByCurrency'][0]['due']['minor']);

        // Reading with bumped consumer generation (1 -> 2) or assignment (7 -> 8) withdraws stale r12 slice.
        $staleRead = $applier->readProjection($this->liveScope($scope8), $now->getTimestamp(), true);
        self::assertFalse($staleRead['summaryVisible']);
        self::assertSame([], $staleRead['rows']);
        self::assertNull($staleRead['totalsByCurrency']);
        self::assertSame(DealSettlementProjectionApplier::ROLLBACK_FALLBACK, $staleRead['rollbackSupportedTo']);

        // Old snapshot page from assignment 7 / writerEpoch 1 into build 8 is rejected with 409.
        $_ = $applier->beginStagingBuild(self::BUILD_8, $scope8);
        try {
            $_ = $applier->applySnapshotPage($this->snapshotJson($scope7, 'r12', $rowsR12, 101), $scope8, self::BUILD_8);
            self::fail('Expected 409 generation/assignment mismatch on stale page.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription_stale_cursor', $e->errorCode);
        }

        // Pure generation mismatch (same subscriptionVersion & assignmentEpoch, old consumerRestoreGeneration=1) -> 409.
        $scope8OldGen = $scope8;
        $scope8OldGen['consumerRestoreGeneration'] = 1;
        try {
            $_ = $applier->applySnapshotPage($this->snapshotJson($scope8OldGen, 'r12', $rowsR12, 102), $scope8, self::BUILD_8);
            self::fail('Expected 409 generation_mismatch on old consumer restore generation.');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription_generation_mismatch', $e->errorCode);
        }

        // Clean rebuild on assignment 8 / consumerRestoreGeneration 2 at r13 (`a: 500000/500000, b: 0/250000, D due=750000`).
        $rowsR13 = [
            $this->invoiceRow('r13', self::DOC_A, '1000000', '500000', '500000', 'PARTIAL'),
            $this->invoiceRow('r13', self::DOC_B, '250000', '0', '250000', 'UNPAID'),
        ];
        $_ = $applier->applySnapshotPage($this->snapshotJson($scope8, 'r13', $rowsR13, 120), $scope8, self::BUILD_8);
        $pub8 = $applier->verifyAndPublishBuildStrict(self::BUILD_8, $this->liveScope($scope8), $rowsR13, 'r13', true);
        self::assertSame('published', $pub8['state']);
        self::assertSame('750000', $pub8['totalsByCurrency'][0]['due']['minor']);

        $live8 = $applier->readProjection($this->liveScope($scope8), $now->getTimestamp(), true);
        self::assertTrue($live8['summaryVisible']);
        self::assertSame(DealSettlementProjectionApplier::ROLLBACK_FALLBACK, $live8['rollbackSupportedTo']);
        $totals8 = $live8['totalsByCurrency'];
        self::assertNotNull($totals8);
        self::assertSame('750000', $totals8[0]['due']['minor']);
        self::assertCount(2, $live8['rows']);
    }

    private function makeContext(string $workerId, int $assignmentEpoch): DraftDeliveryContext
    {
        return new DraftDeliveryContext(
            workerId: $workerId,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            f3DeliveryEnabled: true,
            configuredLeaderMode: 'command',
            backgroundDelegationApproved: false,
            assignmentEpoch: $assignmentEpoch,
            mappingVersion: 3,
            crmPolicyEpoch: 7,
            aifinaPolicyEpoch: 7,
            appSeatEpoch: 6,
            roleEpoch: 1,
            appGrantEpoch: 1,
        );
    }

    /**
     * @return array{
     *   accountId: string, companyId: string, tenantId: string, orgId: string,
     *   externalSystem: string, role: string, directionScope: string,
     *   subscriptionId: string, subscriptionVersion: int, policyEpoch: int,
     *   permissionVersion: int, mappingVersion: int, assignmentEpoch: int,
     *   sourceOriginLineageId: string, sourceLineageId: string,
     *   sourceDbWriterEpoch: int, consumerRestoreGeneration: int,
     *   appGrantEpoch: int, expiresAtUtc: string
     * }
     */
    private function projectionScope(int $assignmentEpoch, int $consumerRestoreGeneration, int $writerEpoch): array
    {
        return [
            'accountId' => self::ACCOUNT_ID,
            'companyId' => self::COMPANY_A,
            'tenantId' => self::TENANT_ID,
            'orgId' => self::TENANT_ORG_ID,
            'externalSystem' => 'EXT_DEALS',
            'role' => 'sales_manager',
            'directionScope' => 'dir_01J00000000000000000000001',
            'subscriptionId' => self::SUB_ID,
            'subscriptionVersion' => $writerEpoch,
            'policyEpoch' => 3,
            'permissionVersion' => 3,
            'mappingVersion' => 3,
            'assignmentEpoch' => $assignmentEpoch,
            'sourceOriginLineageId' => 'lin_origin_001',
            'sourceLineageId' => 'lin_gen_00'.$writerEpoch,
            'sourceDbWriterEpoch' => $writerEpoch,
            'consumerRestoreGeneration' => $consumerRestoreGeneration,
            'appGrantEpoch' => 1,
            'expiresAtUtc' => '2026-12-27T10:15:00Z',
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @return array{
     *   accountId: string, companyId: string, orgId: string, externalSystem: string,
     *   role: string, directionScope: string, policyEpoch: int, permissionVersion: int,
     *   assignmentEpoch: int, consumerRestoreGeneration: int, hasDocPrimaryRead: bool,
     *   mappingVersion: int, appGrantEpoch: int, sourceOriginLineageId: string,
     *   sourceLineageId: string, sourceDbWriterEpoch: int
     * }
     */
    private function liveScope(array $scope): array
    {
        return [
            'accountId' => (string) $scope['accountId'],
            'companyId' => (string) $scope['companyId'],
            'orgId' => (string) $scope['orgId'],
            'externalSystem' => (string) $scope['externalSystem'],
            'role' => (string) $scope['role'],
            'directionScope' => (string) $scope['directionScope'],
            'policyEpoch' => (int) $scope['policyEpoch'],
            'permissionVersion' => (int) $scope['permissionVersion'],
            'assignmentEpoch' => (int) $scope['assignmentEpoch'],
            'consumerRestoreGeneration' => (int) $scope['consumerRestoreGeneration'],
            'hasDocPrimaryRead' => true,
            'mappingVersion' => (int) $scope['mappingVersion'],
            'appGrantEpoch' => (int) $scope['appGrantEpoch'],
            'sourceOriginLineageId' => (string) $scope['sourceOriginLineageId'],
            'sourceLineageId' => (string) $scope['sourceLineageId'],
            'sourceDbWriterEpoch' => (int) $scope['sourceDbWriterEpoch'],
        ];
    }

    /** @return array<string, mixed> */
    private function invoiceRow(string $ver, string $docId, string $gross, string $paid, string $due, string $state): array
    {
        return [
            'rowKey' => self::TENANT_ORG_ID.':'.self::DEAL_ID.':'.$docId.':RUB',
            'dealUuid' => self::DEAL_ID,
            'invoiceId' => $docId,
            'currency' => 'RUB',
            'documentStatus' => 'POSTED',
            'settlementState' => $state,
            'documentRevision' => '1',
            'settlementVersion' => $ver,
            'totalGross' => ['minor' => $gross, 'currency' => 'RUB'],
            'paid' => ['minor' => $paid, 'currency' => 'RUB'],
            'due' => ['minor' => $due, 'currency' => 'RUB'],
            'openItemPresent' => true,
            'historyAvailable' => true,
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<array<string, mixed>> $rows
     */
    private function snapshotJson(array $scope, string $settlementVersion, array $rows, int $commitSeq): string
    {
        $totals = ['totalGross' => 0, 'paid' => 0, 'due' => 0];
        foreach ($rows as $row) {
            $totals['totalGross'] += (int) $row['totalGross']['minor'];
            $totals['paid'] += (int) $row['paid']['minor'];
            $totals['due'] += (int) $row['due']['minor'];
        }

        return json_encode([
            'contractVersion' => '1',
            'schemaVersion' => '1.0',
            'streamCode' => 'deal_settlement_projection_v1',
            'legacyExportCursorsExcluded' => true,
            'envelopeKind' => 'subscription_snapshot_page',
            'minReaderVersion' => '1.0',
            'tenantId' => $scope['tenantId'],
            'orgId' => $scope['orgId'],
            'externalSystem' => $scope['externalSystem'],
            'role' => $scope['role'],
            'directionScope' => $scope['directionScope'],
            'subscriptionId' => $scope['subscriptionId'],
            'subscriptionVersion' => $scope['subscriptionVersion'],
            'policyEpoch' => $scope['policyEpoch'],
            'permissionVersion' => $scope['permissionVersion'],
            'mappingVersion' => $scope['mappingVersion'],
            'assignmentEpoch' => $scope['assignmentEpoch'],
            'sourceGeneration' => [
                'originLineageId' => $scope['sourceOriginLineageId'],
                'lineageId' => $scope['sourceLineageId'],
                'dbWriterEpoch' => $scope['sourceDbWriterEpoch'],
                'outsideRollbackSnapshot' => true,
            ],
            'consumerGeneration' => [
                'restoreGeneration' => $scope['consumerRestoreGeneration'],
                'outsideRollbackSnapshot' => true,
            ],
            'snapshotToken' => 'snap_tok_'.$settlementVersion.'_'.$commitSeq,
            'watermark' => [
                'commitSeq' => $commitSeq,
                'tieBreakerId' => '01940000-0000-7000-8000-00000000f'.$commitSeq,
                'walLsn' => '0/1A2B3C'.$commitSeq,
                'snapshotTxId' => 'tx_'.$commitSeq,
            ],
            'settlementVersion' => $settlementVersion,
            'complete' => true,
            'nextPageCursor' => null,
            'rows' => $rows,
            'totalsByCurrency' => [[
                'currency' => 'RUB',
                'totalGross' => ['minor' => (string) $totals['totalGross'], 'currency' => 'RUB'],
                'paid' => ['minor' => (string) $totals['paid'], 'currency' => 'RUB'],
                'due' => ['minor' => (string) $totals['due'], 'currency' => 'RUB'],
            ]],
            'sourceTimeUtc' => '2026-12-27T10:00:00Z',
        ], JSON_THROW_ON_ERROR);
    }
}

/**
 * Minimal in-memory neighbor stub for PostgreSQL 19 `integration.aifina_*` RPCs.
 * Real SQL execution is covered separately in `proof/C63a/verify_c63a_pg19.php`.
 */
final class RestoreProtocolStubConnection implements ConnectionInterface
{
    /** @var array<string, mixed> */
    public array $intent;

    public int $linkReconciledCount = 0;
    public bool $legacyWriteFrozen = false;
    private string $linkState = 'unknown';
    private ?string $targetDocId = null;
    private ?string $cmdReceiptId = null;
    private int $txDepth = 0;

    /** @var array<string, array<string, mixed>> */
    private array $builds = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $rows = [];

    private ?string $publishedBuild = null;

    public function __construct(JcsCanonicalizer $jcs)
    {
        $document = [
            'dealId' => '01940000-0000-7000-8000-000000000012',
            'currency' => 'RUB',
            'totalGross' => ['minor' => '34050', 'currency' => 'RUB'],
        ];
        $docDigest = hash('sha256', $jcs->canonicalizeValue($document, true));
        $basisKey = str_repeat('b', 64);
        $attemptKey = str_repeat('k', 64);
        $operationId = '01940000-0000-7000-8000-000000000030';
        $payload = [
            'basisKeySha256' => $basisKey,
            'basis' => [
                'tenantOrgId' => 'org_01J00000000000000000000001',
            ],
            'attempt' => [
                'operationId' => $operationId,
                'attemptKey' => $attemptKey,
                'bodyDigestSha256' => $docDigest,
            ],
            'document' => $document,
        ];
        $jcsStr = $jcs->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR));
        $this->intent = [
            'id' => '01940000-0000-7000-8000-000000000040',
            'account_id' => '01940000-0000-7000-8000-000000000001',
            'company_id' => '01940000-0000-7000-8000-000000000002',
            'operation_id' => $operationId,
            'basis_key_sha256' => $basisKey,
            'attempt_key' => $attemptKey,
            'payload_jcs' => $jcsStr,
            'payload_jcs_sha256' => $docDigest,
            'snapshot_revision' => 4,
            'leader_mode' => 'command',
            'delegation_ref' => null,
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
        ];
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        ++$this->txDepth;
        try {
            return $callback($this);
        } finally {
            --$this->txDepth;
        }
    }

    public function transactionLevel()
    {
        return $this->txDepth;
    }

    /**
     * @param string $query
     * @param array<int|string, mixed> $bindings
     * @param bool $useReadPdo
     * @param array<int|string, mixed> $fetchUsing
     * @return list<object>
     */
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        $b = array_values($bindings);
        if (str_contains($query, 'aifina_claim_draft_intents_v2')) {
            return $this->claimDraftIntent($b);
        }
        if (str_contains($query, 'aifina_apply_draft_fenced_outcome_v2')) {
            return $this->applyOutcome($b);
        }
        if (str_contains($query, 'aifina_finalize_draft_receipt_v2')) {
            return $this->finalizeReceipt($b);
        }
        if (str_contains($query, 'aifina_projection_begin_build_v1')) {
            return $this->beginBuild($b);
        }
        if (str_contains($query, 'aifina_projection_bind_build_security_v1')) {
            $id = (string) $b[0];
            $this->builds[$id]['app_grant_epoch'] = (int) $b[3];
            $this->builds[$id]['expires_at'] = $b[4];

            return [(object) ['build_id' => $id, 'app_grant_epoch' => $b[3], 'expires_at' => $b[4], 'state' => 'staging']];
        }
        if (str_contains($query, 'aifina_projection_apply_snapshot_page_v1')) {
            return $this->applySnapshot($b);
        }
        if (str_contains($query, 'aifina_projection_get_build_rows_v1')) {
            return $this->getBuildRows($b);
        }
        if (str_contains($query, 'aifina_projection_publish_build_v2')) {
            $id = (string) $b[0];
            $this->builds[$id]['state'] = 'published';
            $this->publishedBuild = $id;

            return [(object) ['published' => true, 'build_id' => $id, 'state' => 'published']];
        }
        if (str_contains($query, 'aifina_projection_read_v2')) {
            return $this->readProj($b);
        }

        throw new RuntimeException('Unhandled stub query: '.$query);
    }

    /** @param list<mixed> $b @return list<object> */
    private function claimDraftIntent(array $b): array
    {
        $now = new DateTimeImmutable((string) $b[3]);
        $prior = (string) $this->intent['delivery_state'];
        $lockedUntil = is_string($this->intent['locked_until']) ? new DateTimeImmutable($this->intent['locked_until']) : null;
        if ($prior === 'in_flight' && $lockedUntil !== null && $lockedUntil > $now) {
            return [];
        }
        $nextState = $prior === 'pending' ? 'in_flight' : 'uncertain';
        $this->intent['delivery_state'] = $nextState;
        $this->intent['fence_token'] = ((int) $this->intent['fence_token']) + 1;
        $this->intent['lease_owner_id'] = (string) $b[2];
        $this->intent['locked_until'] = (string) $b[4];
        $this->intent['attempt_count'] = ((int) $this->intent['attempt_count']) + 1;
        $row = $this->intent;
        $row['prior_delivery_state'] = $prior;
        $row['requires_reconciliation'] = $prior !== 'pending';

        return [(object) $row];
    }

    /** @param list<mixed> $b @return list<object> */
    private function applyOutcome(array $b): array
    {
        if ((int) $this->intent['fence_token'] !== (int) $b[4]) {
            return [(object) [
                'applied' => false,
                'rejection_reason' => 'stale_fence_token',
                'current_fence_token' => $this->intent['fence_token'],
                'current_delivery_state' => $this->intent['delivery_state'],
                'current_link_state' => $this->linkState,
                'target_doc_id' => $this->targetDocId,
                'cmd_receipt_id' => $this->cmdReceiptId,
            ]];
        }
        $this->intent['delivery_state'] = (string) $b[5];
        $this->linkState = (string) $b[6];
        $this->targetDocId = is_string($b[8]) ? $b[8] : $this->targetDocId;
        $this->cmdReceiptId = is_string($b[9]) ? $b[9] : $this->cmdReceiptId;
        if ($this->linkState === 'reconciled') {
            $this->linkReconciledCount = 1;
            $this->legacyWriteFrozen = true;
        }

        return [(object) [
            'applied' => true,
            'rejection_reason' => null,
            'current_fence_token' => $this->intent['fence_token'],
            'current_delivery_state' => $this->intent['delivery_state'],
            'current_link_state' => $this->linkState,
            'target_doc_id' => $this->targetDocId,
            'cmd_receipt_id' => $this->cmdReceiptId,
        ]];
    }

    /** @param list<mixed> $b @return list<object> */
    private function finalizeReceipt(array $b): array
    {
        $expectedFence = (int) $b[4];
        if ($this->linkState === 'reconciled' && $this->targetDocId === $b[11] && $this->cmdReceiptId === $b[12]) {
            if ((int) $this->intent['fence_token'] !== $expectedFence) {
                return [(object) ['applied' => false, 'idempotent_replay' => false, 'rejection_reason' => 'stale_fence_token']];
            }

            return [(object) [
                'applied' => false,
                'idempotent_replay' => true,
                'rejection_reason' => 'already_reconciled',
                'current_fence_token' => $this->intent['fence_token'],
                'current_delivery_state' => $this->intent['delivery_state'],
                'current_link_state' => $this->linkState,
                'target_doc_id' => $this->targetDocId,
                'cmd_receipt_id' => $this->cmdReceiptId,
                'target_doc_state' => $b[13],
                'target_doc_version' => (int) $b[14],
                'legacy_write_frozen' => $this->legacyWriteFrozen,
            ]];
        }
        if ((int) $this->intent['fence_token'] !== $expectedFence) {
            return [(object) ['applied' => false, 'idempotent_replay' => false, 'rejection_reason' => 'stale_fence_token']];
        }
        $this->linkState = 'reconciled';
        $this->linkReconciledCount = 1;
        $this->legacyWriteFrozen = true;
        $this->targetDocId = (string) $b[11];
        $this->cmdReceiptId = (string) $b[12];
        $this->intent['delivery_state'] = 'delivered_awaiting_posting';

        return [(object) [
            'applied' => true,
            'idempotent_replay' => false,
            'rejection_reason' => null,
            'current_fence_token' => $this->intent['fence_token'],
            'current_delivery_state' => 'delivered_awaiting_posting',
            'current_link_state' => 'reconciled',
            'target_doc_id' => $this->targetDocId,
            'cmd_receipt_id' => $this->cmdReceiptId,
            'target_doc_state' => $b[13],
            'target_doc_version' => (int) $b[14],
            'legacy_write_frozen' => true,
        ]];
    }

    /** @param list<mixed> $b @return list<object> */
    private function beginBuild(array $b): array
    {
        $id = (string) $b[0];
        $this->builds[$id] = [
            'state' => 'staging',
            'assignment_epoch' => (int) $b[14],
            'source_db_writer_epoch' => (int) $b[17],
            'consumer_restore_generation' => (int) $b[18],
            'app_grant_epoch' => 1,
            'expires_at' => null,
            'settlement_version' => null,
            'totals' => null,
        ];
        $this->rows[$id] = [];

        return [(object) ['build_id' => $id, 'state' => 'staging']];
    }

    /** @param list<mixed> $b @return list<object> */
    private function applySnapshot(array $b): array
    {
        $id = (string) $b[0];
        /** @var list<array<string, mixed>> $rows */
        $rows = json_decode((string) $b[12], true, flags: JSON_THROW_ON_ERROR);
        foreach ($rows as $r) {
            $this->rows[$id][$r['rowKey']] = $r;
        }
        $this->builds[$id]['settlement_version'] = (string) $b[8];
        $this->builds[$id]['complete'] = $b[10] === 'true';

        return [(object) [
            'applied_rows' => count($rows),
            'complete' => $b[10] === 'true',
            'last_cursor' => $b[11],
        ]];
    }

    /** @param list<mixed> $b @return list<object> */
    private function getBuildRows(array $b): array
    {
        $id = (string) $b[0];
        $out = [];
        foreach ($this->rows[$id] ?? [] as $r) {
            $out[] = (object) [
                'row_key' => $r['rowKey'],
                'deal_uuid' => $r['dealUuid'],
                'invoice_id' => $r['invoiceId'],
                'currency' => $r['currency'],
                'document_status' => $r['documentStatus'],
                'settlement_state' => $r['settlementState'],
                'document_revision' => $r['documentRevision'],
                'settlement_version' => $r['settlementVersion'],
                'total_gross_minor' => $r['totalGross']['minor'],
                'paid_minor' => $r['paid']['minor'],
                'due_minor' => $r['due']['minor'],
                'open_item_present' => $r['openItemPresent'],
                'history_available' => $r['historyAvailable'],
            ];
        }

        return $out;
    }

    /** @param list<mixed> $b @return list<object> */
    private function readProj(array $b): array
    {
        if ($this->publishedBuild === null) {
            return [(object) ['available' => false, 'status' => 'absent', 'reason' => 'no_published_build', 'rows_json' => '[]', 'totals_json' => null]];
        }
        $meta = $this->builds[$this->publishedBuild];
        if ((int) $b[9] !== $meta['assignment_epoch'] || (int) $b[14] !== $meta['consumer_restore_generation']) {
            return [(object) [
                'summary_visible' => false,
                'complete' => false,
                'settlement_version' => null,
                'source_time_utc' => null,
                'staleness_seconds' => null,
                'rows_json' => '[]',
                'totals_json' => null,
                'reason' => 'generation_mismatch',
            ]];
        }

        return [(object) [
            'summary_visible' => true,
            'complete' => true,
            'settlement_version' => $meta['settlement_version'],
            'source_time_utc' => '2026-12-27T10:00:00Z',
            'staleness_seconds' => 0,
            'rows_json' => json_encode(array_values($this->rows[$this->publishedBuild]), JSON_THROW_ON_ERROR),
            'totals_json' => json_encode([[
                'currency' => 'RUB',
                'totalGross' => ['minor' => '1250000', 'currency' => 'RUB'],
                'paid' => ['minor' => '500000', 'currency' => 'RUB'],
                'due' => ['minor' => '750000', 'currency' => 'RUB'],
            ]], JSON_THROW_ON_ERROR),
            'reason' => null,
        ]];
    }

    public function table($table, $as = null): mixed { throw new RuntimeException('unused'); }
    public function raw($value): mixed { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function selectOne($query, $bindings = [], $useReadPdo = true): mixed { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function insert($query, $bindings = []): bool { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function update($query, $bindings = []): int { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function delete($query, $bindings = []): int { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function statement($query, $bindings = []): bool { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function affectingStatement($query, $bindings = []): int { throw new RuntimeException('unused'); }
    public function unprepared($query): bool { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings @return array<int|string, mixed> */
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function beginTransaction(): void { ++$this->txDepth; }
    public function commit(): void { --$this->txDepth; }
    public function rollBack(): void { --$this->txDepth; }
    /** @return array<mixed> */
    public function pretend(Closure $callback): array { throw new RuntimeException('unused'); }
    public function getDatabaseName(): string { return 'stub'; }
    /** @param array<int|string, mixed> $bindings */
    public function scalar($query, $bindings = [], $useReadPdo = true): mixed { throw new RuntimeException('unused'); }
    /** @param array<int|string, mixed> $bindings @param array<mixed> $fetchUsing */
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): \Generator { throw new RuntimeException('unused'); }
    /** @param string $query @param array<int|string, mixed> $bindings @param bool $useReadPdo @return array<mixed> */
    public function selectResultSets($query, $bindings = [], $useReadPdo = true): array { throw new RuntimeException('unused'); }
    /** @param mixed $value @param bool $binary */
    public function escape($value, $binary = false): string { throw new RuntimeException('unused'); }
}
