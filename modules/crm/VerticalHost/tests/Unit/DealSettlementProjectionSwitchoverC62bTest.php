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
use RuntimeException;

/**
 * Regression tests for C62b ("Переключить только целую сверенную копию", Z303 & Z304).
 *
 * Explicitly documented neighbor stubs (подмены соседей в локальной проверке):
 * - `InMemorySwitchoverProjectionConnection` substitutes PostgreSQL 19 `integration.aifina_projection_*`
 *   and `integration.aifina_draft_intent_*` RPCs for fast unit execution; real SQL migrations
 *   `000100`–`000800`, `FORCE RLS`, `S08`, and atomic switchover are verified separately against
 *   ephemeral PostgreSQL 19.0 (`--rm --tmpfs /var/lib/postgresql`) in `proof/C62b/verify_c62b_pg19.php`.
 * - Independent direct Aifina `settlement.snapshot.v2` readings and C49a/C49b endpoints are supplied
 *   as deterministic in-memory fixtures (no live HTTP/mTLS call to Aifina).
 */
final class DealSettlementProjectionSwitchoverC62bTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_A = '01940000-0000-7000-8000-000000000002';
    private const string ORG_A = 'org_01J00000000000000000000001';
    private const string TENANT_A = 'ten_01J00000000000000000000001';
    private const string SUB_ID = 'sub_01J9Z8K4M2N6P8Q0R2S4T6V001';
    private const string DEAL_D = '01940000-0000-7000-8000-000000000012';
    private const string DOC_A = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183';
    private const string DOC_B = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184';
    private const string DOC_B_SWAPPED = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V199';
    private const string DOC_D = 'doc_01J00000000000000000000001';
    private const string RCP_Q4 = 'rcp_01J00000000000000000000001';
    private const string INTENT_O4 = '01940000-0000-7000-8000-000000000040';

    private const string BUILD_R11_ACTIVE = '01940000-0000-7000-8000-00000000b201';
    private const string BUILD_GAP = '01940000-0000-7000-8000-00000000b202';
    private const string BUILD_R12_PARTIAL = '01940000-0000-7000-8000-00000000b203';
    private const string BUILD_R13_VERIFIED = '01940000-0000-7000-8000-00000000b204';
    private const string BUILD_REVOKED_COPY = '01940000-0000-7000-8000-00000000b205';
    private const string BUILD_EPOCH_8 = '01940000-0000-7000-8000-00000000b208';

    private JcsCanonicalizer $jcs;

    protected function setUp(): void
    {
        $this->jcs = new JcsCanonicalizer();
    }

    #[Test]
    public function z303_side_by_side_rebuild_interrupt_after_r12_page1_row_id_swap_stops_publish_and_whole_r13_gives_750000(): void
    {
        $now = new DateTimeImmutable('2026-12-28T10:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemorySwitchoverProjectionConnection($this->jcs);
        $applier = new DealSettlementProjectionApplier($conn, $this->jcs, static fn (): DateTimeImmutable => $now);

        $scope = $this->baseScope();

        // 0. Publish baseline r11 summary (a: paid=400000 due=600000; b: paid=0 due=250000; D due=850000)
        $b11 = $applier->beginStagingBuild(self::BUILD_R11_ACTIVE, $scope);
        self::assertSame('staging', $b11['state']);

        $rowA_r11 = $this->makeRow(self::DOC_A, 'RUB', '1000000', '400000', '600000', 'PARTIAL', 'r11');
        $rowB_r10 = $this->makeRow(self::DOC_B, 'RUB', '250000', '0', '250000', 'UNPAID', 'r10');

        $snap11 = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope, 'snap_r11_00000001', 'r11', 110, [$rowA_r11, $rowB_r10], true, null),
            $scope,
            self::BUILD_R11_ACTIVE,
        );
        self::assertTrue($snap11['complete']);
        $pub11 = $applier->verifyAndPublishBuildStrict(
            self::BUILD_R11_ACTIVE,
            $scope,
            [$rowA_r11, $rowB_r10],
            'r11',
            true,
        );
        self::assertSame('published', $pub11['state']);
        self::assertSame('850000', $pub11['totalsByCurrency'][0]['due']['minor']);

        // 1. Z303 gap: after r11, skip r12 and receive r13 -> stopped with 409 gap_detected, r11 untouched
        $_ = $applier->beginStagingBuild(self::BUILD_GAP, $scope);
        $_ = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope, 'snap_gap_00000001', 'r11', 110, [$rowA_r11, $rowB_r10], true, null),
            $scope,
            self::BUILD_GAP,
        );
        $rowA_r13 = $this->makeRow(self::DOC_A, 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13');
        $gapJson = $this->makeChangeJson(
            $scope,
            fromSeq: 120, // skips 110..120 (r12 missing)
            toSeq: 130,
            events: [$this->makeUpsertEvent('evt_r13_00000001', 'evt_r12_missing_01', 130, $rowA_r13)],
            hasMore: false,
            nextCursor: 'cur_r13_00000001',
        );
        try {
            $_ = $applier->applyChangePage($gapJson, $scope, self::BUILD_GAP);
            self::fail('Expected 409 gap_detected when skipping r12');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.gap_detected', $e->context['contractCode'] ?? null);
            self::assertTrue($e->context['cursorStopped'] ?? false);
            self::assertSame(3, $e->context['policyEpoch'] ?? null);
            self::assertSame(5, $e->context['permissionVersion'] ?? null);
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }

        // 2. Z303 interrupt after page 1 of r12 alongside active r11 summary
        $_ = $applier->beginStagingBuild(self::BUILD_R12_PARTIAL, $scope);
        $rowA_r12 = $this->makeRow(self::DOC_A, 'RUB', '1000000', '700000', '300000', 'PARTIAL', 'r12');
        $page1Json = $this->makeSnapshotJson(
            $scope,
            'snap_r12_00000001',
            'r12',
            120,
            [$rowA_r12],
            complete: false,
            nextPageCursor: 'cur_r12_page2_0001',
        );
        $p1Res = $applier->applySnapshotPage($page1Json, $scope, self::BUILD_R12_PARTIAL);
        self::assertFalse($p1Res['complete']);
        self::assertSame(1, $p1Res['appliedRows']);

        // Interrupted build cannot be published before completion
        try {
            $_ = $applier->verifyAndPublishBuildStrict(
                self::BUILD_R12_PARTIAL,
                $scope,
                [$rowA_r12, $rowB_r10],
                'r12',
                false,
            );
            self::fail('Incomplete build after page 1 of r12 must not publish');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('incomplete_build', $e->context['mismatchKind'] ?? null);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
            self::assertSame(5, $e->context['permissionVersion'] ?? null);
        }

        // Re-sending same page 1 cursor on the interrupted build is rejected
        try {
            $_ = $applier->applySnapshotPage($page1Json, $scope, self::BUILD_R12_PARTIAL);
            self::fail('Repeated nextPageCursor on interrupted build must fail');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.stale_cursor', $e->context['contractCode'] ?? null);
        }

        // Active read BEFORE verification still serves only previously verified r11 (no fresh r12/r13 total)
        $beforeVerify = $applier->readProjection($scope, $now->getTimestamp(), true);
        self::assertSame('r11', $beforeVerify['settlementVersion']);
        self::assertSame('850000', $beforeVerify['totalsByCurrency'][0]['due']['minor'] ?? null);

        // 3. Recover cleanly in a fresh staging copy: page 1 r12 -> page 2 r12 -> r13 delivered TWICE
        $_ = $applier->beginStagingBuild(self::BUILD_R13_VERIFIED, $scope);
        $recP1 = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope, 'snap_r12_00000002', 'r12', 120, [$rowA_r12], false, 'cur_r12_p2_rec_01'),
            $scope,
            self::BUILD_R13_VERIFIED,
        );
        self::assertFalse($recP1['complete']);

        $recP2 = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope, 'snap_r12_00000002', 'r12', 120, [$rowB_r10], true, null),
            $scope,
            self::BUILD_R13_VERIFIED,
        );
        self::assertTrue($recP2['complete']);

        $r13Event = $this->makeUpsertEvent('evt_r13_00000002', null, 130, $rowA_r13);
        $r13ChangeJson = $this->makeChangeJson($scope, 120, 130, [$r13Event], false, 'cur_r13_rec_0001');
        $chg1 = $applier->applyChangePage($r13ChangeJson, $scope, self::BUILD_R13_VERIFIED);
        self::assertSame(1, $chg1['appliedCount']);
        self::assertSame(0, $chg1['replayedCount']);
        self::assertTrue($chg1['complete']);

        // Second delivery of r13: idempotent replay, zero duplication
        $r13ReplayEvent = $r13Event;
        $r13ReplayEvent['isIdempotentReplay'] = true;
        $chg2 = $applier->applyChangePage(
            $this->makeChangeJson($scope, 130, 130, [$r13ReplayEvent], false, 'cur_r13_rec_0002'),
            $scope,
            self::BUILD_R13_VERIFIED,
        );
        self::assertSame(0, $chg2['appliedCount']);
        self::assertSame(1, $chg2['replayedCount']);
        self::assertTrue($chg2['complete']);

        // 4. C62b core check: swap ONE invoice ID (DOC_B -> DOC_B_SWAPPED) with IDENTICAL total 750000 RUB!
        $rowB_swapped = $this->makeRow(self::DOC_B_SWAPPED, 'RUB', '250000', '0', '250000', 'UNPAID', 'r10');
        try {
            $_ = $applier->verifyAndPublishBuildStrict(
                self::BUILD_R13_VERIFIED,
                $scope,
                [$rowA_r13, $rowB_swapped],
                'r13',
                true,
            );
            self::fail('Swapping one invoice ID with matching total 750000 must stop publication');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.reconciliation_required', $e->context['contractCode'] ?? null);
            self::assertSame('row_key_mismatch', $e->context['mismatchKind'] ?? null);
            self::assertTrue($e->context['totalsMatchedDespiteKeyMismatch'] ?? false);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
            self::assertSame(3, $e->context['policyEpoch'] ?? null);
            self::assertSame(5, $e->context['permissionVersion'] ?? null);
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }

        // Currency mismatch also stops publication
        $rowB_eur = $this->makeRow(self::DOC_B, 'EUR', '250000', '0', '250000', 'UNPAID', 'r10');
        try {
            $_ = $applier->verifyAndPublishBuildStrict(
                self::BUILD_R13_VERIFIED,
                $scope,
                [$rowA_r13, $rowB_eur],
                'r13',
                true,
            );
            self::fail('Currency mismatch must stop publication');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('row_key_mismatch', $e->context['mismatchKind'] ?? null);
            self::assertFalse($e->context['totalsMatchedDespiteKeyMismatch'] ?? true);
        }

        // Revoked read permission stops publication fail-closed
        $revokedScope = $scope;
        $revokedScope['hasDocPrimaryRead'] = false;
        try {
            $_ = $applier->verifyAndPublishBuildStrict(
                self::BUILD_R13_VERIFIED,
                $revokedScope,
                [$rowA_r13, $rowB_r10],
                'r13',
                true,
            );
            self::fail('Revoked read permission must stop publication');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('permission_revoked', $e->context['mismatchKind'] ?? null);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
        }

        // Still serving old r11 after all rejected publish attempts (0 premature switches)
        $stillOld = $applier->readProjection($scope, $now->getTimestamp(), true);
        self::assertSame('r11', $stillOld['settlementVersion']);

        // 5. Verified whole r13 copy switches over atomically: a=500000/500000, b=250000, D=750000 RUB
        $pub13 = $applier->verifyAndPublishBuildStrict(
            self::BUILD_R13_VERIFIED,
            $scope,
            [$rowA_r13, $rowB_r10],
            'r13',
            true,
        );
        self::assertSame('published', $pub13['state']);
        self::assertCount(1, $pub13['totalsByCurrency']);
        self::assertSame('RUB', $pub13['totalsByCurrency'][0]['currency']);
        self::assertSame('750000', $pub13['totalsByCurrency'][0]['due']['minor']);
        self::assertSame('500000', $pub13['totalsByCurrency'][0]['paid']['minor']);
        self::assertSame(2, $pub13['totalsByCurrency'][0]['invoiceCount']);

        $active = $applier->readProjection($scope, $now->getTimestamp(), true);
        self::assertTrue($active['summaryVisible']);
        self::assertTrue($active['complete']);
        self::assertSame('fresh', $active['status']);
        self::assertSame('r13', $active['settlementVersion']);
        self::assertSame('750000', $active['totalsByCurrency'][0]['due']['minor'] ?? null);

        $rowsByInvoice = [];
        foreach ($active['rows'] as $r) {
            $rowsByInvoice[(string) $r['invoiceId']] = $r;
        }
        self::assertSame('500000', $rowsByInvoice[self::DOC_A]['paid']['minor']);
        self::assertSame('500000', $rowsByInvoice[self::DOC_A]['due']['minor']);
        self::assertSame('250000', $rowsByInvoice[self::DOC_B]['due']['minor']);
        // Previous r11 build was withdrawn and its rows purged on switchover
        self::assertSame('withdrawn', $conn->builds[self::BUILD_R11_ACTIVE]['state']);
        self::assertSame([], $conn->rows[self::BUILD_R11_ACTIVE] ?? []);

        // 6. Z303 separate copy access revocation: hidden row deleted and D total cleared
        $_ = $applier->beginStagingBuild(self::BUILD_REVOKED_COPY, $scope);
        $_ = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope, 'snap_rev_00000001', 'r13', 130, [$rowA_r13, $rowB_r10], true, null),
            $scope,
            self::BUILD_REVOKED_COPY,
        );
        $tombEvent = [
            'eventId' => 'evt_tomb_00000001',
            'prevEventId' => null,
            'commitSeq' => 131,
            'opKind' => 'TOMBSTONE_ACCESS_REVOKED',
            'rowKey' => $rowB_r10['rowKey'],
            'dealUuid' => self::DEAL_D,
            'invoiceId' => self::DOC_B,
            'currency' => 'RUB',
            'settlementVersion' => 'r13',
            'bodyDigest' => 'sha256:'.hash('sha256', 'tombstone-b'),
            'row' => null,
            'pageIndex' => 1,
            'pageCount' => 1,
            'isIdempotentReplay' => false,
        ];
        $tombRes = $applier->applyChangePage(
            $this->makeChangeJson($scope, 130, 131, [$tombEvent], false, 'cur_tomb_00000001'),
            $scope,
            self::BUILD_REVOKED_COPY,
        );
        self::assertSame(1, $tombRes['deletedCount']);
        self::assertFalse($tombRes['complete']);
        // Hidden row b removed from BUILD_REVOKED_COPY, only a remains, and incomplete build cannot publish
        self::assertArrayNotHasKey($rowB_r10['rowKey'], $conn->rows[self::BUILD_REVOKED_COPY]);
        self::assertArrayHasKey($rowA_r13['rowKey'], $conn->rows[self::BUILD_REVOKED_COPY]);
        // Active published copy also had b purged and total cleared by C62c defense-in-depth
        $afterTomb = $applier->readProjection($scope, $now->getTimestamp(), true);
        self::assertFalse($afterTomb['summaryVisible']);
        self::assertNull($afterTomb['totalsByCurrency']);
    }

    #[Test]
    public function z304_lost_assignment_7_to_8_restore_before_q4_blocks_old_cursor_and_recovers_r13_on_8(): void
    {
        $now = new DateTimeImmutable('2026-12-28T11:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemorySwitchoverProjectionConnection($this->jcs);
        $applier = new DealSettlementProjectionApplier($conn, $this->jcs, static fn (): DateTimeImmutable => $now);
        $delivery = new DraftIntentFencedDeliveryService($conn, $this->jcs, static function () use (&$now): DateTimeImmutable {
            return $now;
        });

        // 1. Accepted o4 on assignment 7 loses response during 7 -> 8 transition; Flex restored before q4
        $w1 = $delivery->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-old-7', 10, 30);
        self::assertCount(1, $w1);
        self::assertSame(1, $w1[0]['fence_token']);

        $now = $now->modify('+45 seconds');
        $w2 = $delivery->claimBatchWithLease(self::ACCOUNT_ID, self::COMPANY_A, 'worker-recovery', 10, 30);
        self::assertCount(1, $w2);
        self::assertSame(2, $w2[0]['fence_token']);
        self::assertSame('uncertain', $w2[0]['delivery_state']);

        // Stale task for assignment 7 is stopped before any write
        $writes = 0;
        $paused = $delivery->deliverClaimedIntent(
            claimed: $w2[0],
            context: new DraftDeliveryContext(
                workerId: 'worker-recovery',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_A,
                f3DeliveryEnabled: true,
                configuredLeaderMode: 'command',
                backgroundDelegationApproved: false,
                assignmentEpoch: 8,
                mappingVersion: 2,
                crmPolicyEpoch: 3,
                aifinaPolicyEpoch: 3,
                appSeatEpoch: 6,
                roleEpoch: 1,
                appGrantEpoch: 1,
            ),
            externalSender: static function () use (&$writes): array {
                ++$writes;

                return [];
            },
            reconciler: static fn (): array => [],
        );
        self::assertFalse($paused['allowed']);
        self::assertSame(0, $writes);

        // 2. Active scope moves to assignment 8 + post-restore generations (Flex gen 2, Aifina writer epoch 2)
        $scope8 = $this->baseScope([
            'assignmentEpoch' => 8,
            'sourceLineageId' => 'lin_aifina_restored_002',
            'sourceDbWriterEpoch' => 2,
            'consumerRestoreGeneration' => 2,
        ]);

        $_ = $applier->beginStagingBuild(self::BUILD_EPOCH_8, $scope8);

        $rowA_r13 = $this->makeRow(self::DOC_A, 'RUB', '1000000', '500000', '500000', 'PARTIAL', 'r13');
        $rowB_r10 = $this->makeRow(self::DOC_B, 'RUB', '250000', '0', '250000', 'UNPAID', 'r10');

        // Old cursor for assignment 7 is rejected
        $oldAssignmentScope = $this->baseScope(['assignmentEpoch' => 7]);
        try {
            $_ = $applier->applySnapshotPage(
                $this->makeSnapshotJson($oldAssignmentScope, 'snap_old7_000001', 'r13', 130, [$rowA_r13, $rowB_r10], true, null),
                $scope8,
                self::BUILD_EPOCH_8,
            );
            self::fail('Old assignment 7 cursor must be rejected on assignment 8');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.assignment_changed', $e->context['contractCode'] ?? null);
            self::assertTrue($e->context['cursorStopped'] ?? false);
        }

        // Old Flex consumerRestoreGeneration=1 (pre-restore) is rejected
        $oldConsumerGenScope = $scope8;
        $oldConsumerGenScope['consumerRestoreGeneration'] = 1;
        try {
            $_ = $applier->applySnapshotPage(
                $this->makeSnapshotJson($oldConsumerGenScope, 'snap_oldgen_0001', 'r13', 130, [$rowA_r13, $rowB_r10], true, null),
                $scope8,
                self::BUILD_EPOCH_8,
            );
            self::fail('Pre-restore consumerRestoreGeneration=1 must be rejected');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.generation_mismatch', $e->context['contractCode'] ?? null);
        }

        // Old Aifina sourceDbWriterEpoch=1 (pre-restore) is rejected
        $oldSourceGenScope = $scope8;
        $oldSourceGenScope['sourceDbWriterEpoch'] = 1;
        try {
            $_ = $applier->applySnapshotPage(
                $this->makeSnapshotJson($oldSourceGenScope, 'snap_oldsrc_0001', 'r13', 130, [$rowA_r13, $rowB_r10], true, null),
                $scope8,
                self::BUILD_EPOCH_8,
            );
            self::fail('Pre-restore sourceDbWriterEpoch=1 must be rejected');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.generation_mismatch', $e->context['contractCode'] ?? null);
        }

        // 3. Proven recovery: reconcile single link d + single q4 (idempotent), then publish new r13 snapshot & tail on 8
        $reconciled = $delivery->applyFencedOutcome(
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_A,
            intentId: self::INTENT_O4,
            workerId: 'worker-recovery',
            expectedFenceToken: 2,
            nextDeliveryState: 'delivered_awaiting_posting',
            nextLinkState: 'reconciled',
            preDispatchAborted: false,
            targetDocId: self::DOC_D,
            cmdReceiptId: self::RCP_Q4,
            errorCode: null,
        );
        self::assertTrue($reconciled['applied']);
        self::assertSame(1, $conn->reconciledLinkCount);
        self::assertSame(1, $conn->reconciledReceiptCount);

        // Fresh snapshot r12 + verified tail r13 on assignment 8
        $rowA_r12 = $this->makeRow(self::DOC_A, 'RUB', '1000000', '700000', '300000', 'PARTIAL', 'r12');
        $snap8 = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope8, 'snap_ep8_0000001', 'r12', 220, [$rowA_r12, $rowB_r10], true, null),
            $scope8,
            self::BUILD_EPOCH_8,
        );
        self::assertTrue($snap8['complete']);

        $tail8 = $applier->applyChangePage(
            $this->makeChangeJson($scope8, 220, 230, [$this->makeUpsertEvent('evt_ep8_r13_0001', null, 230, $rowA_r13)], false, 'cur_ep8_r13_0001'),
            $scope8,
            self::BUILD_EPOCH_8,
        );
        self::assertSame(1, $tail8['appliedCount']);
        self::assertTrue($tail8['complete']);

        $pub8 = $applier->verifyAndPublishBuildStrict(
            self::BUILD_EPOCH_8,
            $scope8,
            [$rowA_r13, $rowB_r10],
            'r13',
            true,
        );
        self::assertSame('published', $pub8['state']);
        self::assertSame('750000', $pub8['totalsByCurrency'][0]['due']['minor']);

        // 4. Rollback verification: withdraw projection -> serving closed, fallback to settlement.snapshot.v2
        $withdrawn = $applier->withdrawProjection(
            self::BUILD_EPOCH_8,
            self::ACCOUNT_ID,
            self::COMPANY_A,
            'rollback_verification_c62b',
            'aifina.subscription.reconciliation_required',
            3,
            true,
        );
        self::assertSame('withdrawn', $withdrawn['state']);
        self::assertSame(2, $withdrawn['deletedRows']);
        self::assertSame('settlement.snapshot.v2', $withdrawn['rollbackSupportedTo']);

        $afterWithdraw = $applier->readProjection($scope8, $now->getTimestamp(), true);
        self::assertFalse($afterWithdraw['summaryVisible']);
        self::assertSame('settlement.snapshot.v2', $afterWithdraw['rollbackSupportedTo']);
    }

    #[Test]
    public function c62b_blockers_01_to_04_fail_closed_dual_entrypoint_version_parity_atomic_tx_and_audit_context(): void
    {
        $now = new DateTimeImmutable('2026-12-28T10:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemorySwitchoverProjectionConnection($this->jcs);
        $applier = new DealSettlementProjectionApplier($conn, $this->jcs, static fn (): DateTimeImmutable => $now);

        $scope7 = $this->baseScope();
        $rowA12 = $this->makeRow(self::DOC_A, 'RUB', '1000000', '700000', '300000', 'PARTIAL', 'r12');
        $rowB10 = $this->makeRow(self::DOC_B, 'RUB', '250000', '0', '250000', 'UNPAID', 'r10');

        // Prepare baseline published r11 and a complete staging build on r12
        $_ = $applier->beginStagingBuild(self::BUILD_R11_ACTIVE, $scope7);
        $rowA11 = $this->makeRow(self::DOC_A, 'RUB', '1000000', '400000', '600000', 'PARTIAL', 'r11');
        $_ = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope7, 'snap_blk_r11_001', 'r11', 110, [$rowA11, $rowB10], true, null),
            $scope7,
            self::BUILD_R11_ACTIVE,
        );
        $_ = $applier->verifyAndPublishBuildStrict(self::BUILD_R11_ACTIVE, $scope7, [$rowA11, $rowB10], 'r11', true);

        $_ = $applier->beginStagingBuild(self::BUILD_R13_VERIFIED, $scope7);
        $_ = $applier->applySnapshotPage(
            $this->makeSnapshotJson($scope7, 'snap_blk_r12_001', 'r12', 120, [$rowA12, $rowB10], true, null),
            $scope7,
            self::BUILD_R13_VERIFIED,
        );

        // C62B-BLK-01: omitted, null, or false hasDocPrimaryRead MUST fail closed with 403 on BOTH entry points
        $scopeMissingPerm = $scope7;
        unset($scopeMissingPerm['hasDocPrimaryRead']);
        $scopeNullPerm = $scope7;
        $scopeNullPerm['hasDocPrimaryRead'] = null;
        $scopeFalsePerm = $scope7;
        $scopeFalsePerm['hasDocPrimaryRead'] = false;

        foreach ([$scopeMissingPerm, $scopeNullPerm, $scopeFalsePerm] as $badPermScope) {
            foreach ([true, false] as $useStrict) {
                try {
                    if ($useStrict) {
                        $_ = $applier->verifyAndPublishBuildStrict(self::BUILD_R13_VERIFIED, $badPermScope, [$rowA12, $rowB10], 'r12', true);
                    } else {
                        $_ = $applier->verifyAndPublishBuild(self::BUILD_R13_VERIFIED, $badPermScope, [$rowA12, $rowB10], 'r12', true);
                    }
                    self::fail('Expected 403 fail-closed when hasDocPrimaryRead is missing/null/false');
                } catch (DomainProblem $e) {
                    self::assertSame(403, $e->httpStatus());
                    self::assertSame('aifina.subscription.inactive', $e->context['contractCode'] ?? null);
                    self::assertSame('permission_revoked', $e->context['mismatchKind'] ?? null);
                    self::assertSame(0, $e->context['publishedEffects'] ?? null);
                    self::assertSame(3, $e->context['policyEpoch'] ?? null);
                    self::assertSame(5, $e->context['permissionVersion'] ?? null);
                    self::assertSame(7, $e->context['assignmentEpoch'] ?? null);
                    self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
                }
            }
        }

        // C62B-BLK-02: BOTH verifyAndPublishBuild AND verifyAndPublishBuildStrict MUST reject stale assignmentEpoch (7->8),
        // policyEpoch, permissionVersion, mappingVersion, and restore generations with 409 and publishedEffects=0
        $staleCases = [
            ['assignmentEpoch' => 8, 'expectedCode' => 'aifina.subscription.stale_cursor'],
            ['policyEpoch' => 4, 'expectedCode' => 'aifina.subscription.stale_cursor'],
            ['permissionVersion' => 6, 'expectedCode' => 'aifina.subscription.stale_cursor'],
            ['mappingVersion' => 3, 'expectedCode' => 'aifina.subscription.stale_cursor'],
            ['consumerRestoreGeneration' => 2, 'expectedCode' => 'aifina.subscription.generation_mismatch'],
        ];
        foreach ($staleCases as $case) {
            $drifted = $scope7;
            $expectedCode = $case['expectedCode'];
            unset($case['expectedCode']);
            foreach ($case as $k => $v) {
                $drifted[$k] = $v;
            }
            foreach ([false, true] as $useStrict) {
                try {
                    if ($useStrict) {
                        $_ = $applier->verifyAndPublishBuildStrict(self::BUILD_R13_VERIFIED, $drifted, [$rowA12, $rowB10], 'r12', true);
                    } else {
                        $_ = $applier->verifyAndPublishBuild(self::BUILD_R13_VERIFIED, $drifted, [$rowA12, $rowB10], 'r12', true);
                    }
                    self::fail('Expected 409 on drifted live scope');
                } catch (DomainProblem $e) {
                    self::assertSame(409, $e->httpStatus());
                    self::assertSame($expectedCode, $e->context['contractCode'] ?? null);
                    self::assertSame(0, $e->context['publishedEffects'] ?? null);
                    self::assertSame($drifted['policyEpoch'], $e->context['policyEpoch'] ?? null);
                    self::assertSame($drifted['permissionVersion'], $e->context['permissionVersion'] ?? null);
                    self::assertSame($drifted['assignmentEpoch'], $e->context['assignmentEpoch'] ?? null);
                    self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
                }
            }
        }

        // C62B-BLK-03: builds.settlement_version (r12) != independentSettlementVersion (r13) MUST stop publication
        // and roll back the single switchover transaction so r11 remains active and staging remains staging
        foreach ([false, true] as $useStrict) {
            try {
                if ($useStrict) {
                    $_ = $applier->verifyAndPublishBuildStrict(self::BUILD_R13_VERIFIED, $scope7, [$rowA12, $rowB10], 'r13', true);
                } else {
                    $_ = $applier->verifyAndPublishBuild(self::BUILD_R13_VERIFIED, $scope7, [$rowA12, $rowB10], 'r13', true);
                }
                self::fail('Expected 409 settlement_version_mismatch when build is r12 and independent is r13');
            } catch (DomainProblem $e) {
                self::assertSame(409, $e->httpStatus());
                self::assertSame('aifina.subscription.reconciliation_required', $e->context['contractCode'] ?? null);
                self::assertSame('settlement_version_mismatch', $e->context['mismatchKind'] ?? null);
                self::assertSame('r12', $e->context['buildSettlementVersion'] ?? null);
                self::assertSame('r13', $e->context['independentSettlementVersion'] ?? null);
                self::assertSame(0, $e->context['publishedEffects'] ?? null);
            }
        }
        self::assertSame('staging', $conn->builds[self::BUILD_R13_VERIFIED]['state']);
        self::assertSame('published', $conn->builds[self::BUILD_R11_ACTIVE]['state']);

        // C62B-BLK-04: decodeAndValidateCommonEnvelope / applyChangePage / mapSqlException failures MUST include
        // policyEpoch, permissionVersion, assignmentEpoch, rollbackSupportedTo, cursorStopped=true, publishedEffects=0
        $scope8 = $this->baseScope([
            'assignmentEpoch' => 8,
            'policyEpoch' => 4,
            'permissionVersion' => 6,
            'consumerRestoreGeneration' => 2,
        ]);
        // 4a. assignment_changed (envelope 7 against live 8)
        try {
            $_ = $applier->applySnapshotPage(
                $this->makeSnapshotJson($this->baseScope(['policyEpoch' => 4, 'permissionVersion' => 6, 'assignmentEpoch' => 7, 'consumerRestoreGeneration' => 2]), 'snap_blk4_a_0001', 'r13', 200, [$rowA12], true, null),
                $scope8,
                self::BUILD_R13_VERIFIED,
            );
            self::fail('Expected 409 assignment_changed');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.assignment_changed', $e->context['contractCode'] ?? null);
            self::assertSame(4, $e->context['policyEpoch'] ?? null);
            self::assertSame(6, $e->context['permissionVersion'] ?? null);
            self::assertSame(8, $e->context['assignmentEpoch'] ?? null);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
            self::assertTrue((bool) ($e->context['cursorStopped'] ?? false));
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }

        // 4b. generation_mismatch (consumerRestoreGeneration=1 against live 2)
        try {
            $_ = $applier->applySnapshotPage(
                $this->makeSnapshotJson($this->baseScope(['policyEpoch' => 4, 'permissionVersion' => 6, 'assignmentEpoch' => 8, 'consumerRestoreGeneration' => 1]), 'snap_blk4_g_0001', 'r13', 200, [$rowA12], true, null),
                $scope8,
                self::BUILD_R13_VERIFIED,
            );
            self::fail('Expected 409 generation_mismatch');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.generation_mismatch', $e->context['contractCode'] ?? null);
            self::assertSame(4, $e->context['policyEpoch'] ?? null);
            self::assertSame(6, $e->context['permissionVersion'] ?? null);
            self::assertSame(8, $e->context['assignmentEpoch'] ?? null);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }

        // 4c. stale_cursor (policyEpoch=3 against live 4)
        try {
            $_ = $applier->applySnapshotPage(
                $this->makeSnapshotJson($this->baseScope(['policyEpoch' => 3, 'permissionVersion' => 6, 'assignmentEpoch' => 8, 'consumerRestoreGeneration' => 2]), 'snap_blk4_p_0001', 'r13', 200, [$rowA12], true, null),
                $scope8,
                self::BUILD_R13_VERIFIED,
            );
            self::fail('Expected 409 stale_cursor');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.stale_cursor', $e->context['contractCode'] ?? null);
            self::assertSame(4, $e->context['policyEpoch'] ?? null);
            self::assertSame(6, $e->context['permissionVersion'] ?? null);
            self::assertSame(8, $e->context['assignmentEpoch'] ?? null);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }

        // 4d. gap_detected (fromWatermark 130 > build last_commit_seq 120) via mapSqlException
        try {
            $_ = $applier->applyChangePage(
                $this->makeChangeJson($scope7, 130, 140, [$this->makeUpsertEvent('evt_blk4_gap_001', null, 140, $rowA12)], false, 'cur_blk4_gap_001'),
                $scope7,
                self::BUILD_R13_VERIFIED,
            );
            self::fail('Expected 409 gap_detected');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription.gap_detected', $e->context['contractCode'] ?? null);
            self::assertSame(3, $e->context['policyEpoch'] ?? null);
            self::assertSame(5, $e->context['permissionVersion'] ?? null);
            self::assertSame(7, $e->context['assignmentEpoch'] ?? null);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }

        // 4e. applyChangePage with subscriptionActive=false -> 403 inactive with full audit context
        $inactiveJson = str_replace('"subscriptionActive":true', '"subscriptionActive":false', $this->makeChangeJson($scope7, 120, 121, [], false, 'cur_blk4_inact_1'));
        try {
            $_ = $applier->applyChangePage($inactiveJson, $scope7, self::BUILD_R13_VERIFIED);
            self::fail('Expected 403 inactive');
        } catch (DomainProblem $e) {
            self::assertSame(403, $e->httpStatus());
            self::assertSame('aifina.subscription.inactive', $e->context['contractCode'] ?? null);
            self::assertSame(3, $e->context['policyEpoch'] ?? null);
            self::assertSame(5, $e->context['permissionVersion'] ?? null);
            self::assertSame(7, $e->context['assignmentEpoch'] ?? null);
            self::assertSame(0, $e->context['publishedEffects'] ?? null);
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{
     *   accountId: string,
     *   companyId: string,
     *   tenantId: string,
     *   orgId: string,
     *   externalSystem: string,
     *   role: string,
     *   directionScope: string,
     *   subscriptionId: string,
     *   subscriptionVersion: int,
     *   policyEpoch: int,
     *   permissionVersion: int,
     *   mappingVersion: int,
     *   assignmentEpoch: int,
     *   appGrantEpoch: int,
     *   sourceOriginLineageId: string,
     *   sourceLineageId: string,
     *   sourceDbWriterEpoch: int,
     *   consumerRestoreGeneration: int,
     *   hasDocPrimaryRead: bool
     * }
     */
    private function baseScope(array $overrides = []): array
    {
        /** @var array{accountId: string, companyId: string, tenantId: string, orgId: string, externalSystem: string, role: string, directionScope: string, subscriptionId: string, subscriptionVersion: int, policyEpoch: int, permissionVersion: int, mappingVersion: int, assignmentEpoch: int, appGrantEpoch: int, sourceOriginLineageId: string, sourceLineageId: string, sourceDbWriterEpoch: int, consumerRestoreGeneration: int, hasDocPrimaryRead: bool} */
        return array_merge([
            'accountId' => self::ACCOUNT_ID,
            'companyId' => self::COMPANY_A,
            'tenantId' => self::TENANT_A,
            'orgId' => self::ORG_A,
            'externalSystem' => 'aifina',
            'role' => 'sales.manager',
            'directionScope' => 'sales.deals:my',
            'subscriptionId' => self::SUB_ID,
            'subscriptionVersion' => 1,
            'policyEpoch' => 3,
            'permissionVersion' => 5,
            'mappingVersion' => 2,
            'assignmentEpoch' => 7,
            'appGrantEpoch' => 1,
            'sourceOriginLineageId' => 'lin_aifina_origin_001',
            'sourceLineageId' => 'lin_aifina_origin_001',
            'sourceDbWriterEpoch' => 1,
            'consumerRestoreGeneration' => 1,
            'hasDocPrimaryRead' => true,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function makeRow(
        string $invoiceId,
        string $currency,
        string $gross,
        string $paid,
        string $due,
        string $state,
        string $ver,
    ): array {
        return [
            'rowKey' => sprintf('%s:%s:%s:%s', self::ORG_A, self::DEAL_D, $invoiceId, $currency),
            'dealUuid' => self::DEAL_D,
            'invoiceId' => $invoiceId,
            'currency' => $currency,
            'documentStatus' => 'POSTED',
            'settlementState' => $state,
            'documentRevision' => '1',
            'settlementVersion' => $ver,
            'totalGross' => ['minor' => $gross, 'currency' => $currency],
            'paid' => ['minor' => $paid, 'currency' => $currency],
            'due' => ['minor' => $due, 'currency' => $currency],
            'openItemPresent' => true,
            'historyAvailable' => true,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function makeUpsertEvent(string $eventId, ?string $prevEventId, int $seq, array $row): array
    {
        $canonicalRow = $this->jcs->canonicalizeValue($row, true);

        return [
            'eventId' => $eventId,
            'prevEventId' => $prevEventId,
            'commitSeq' => $seq,
            'opKind' => 'UPSERT',
            'rowKey' => $row['rowKey'],
            'dealUuid' => $row['dealUuid'],
            'invoiceId' => $row['invoiceId'],
            'currency' => $row['currency'],
            'settlementVersion' => $row['settlementVersion'],
            'bodyDigest' => 'sha256:'.hash('sha256', $canonicalRow),
            'row' => $row,
            'pageIndex' => 1,
            'pageCount' => 1,
            'isIdempotentReplay' => false,
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<array<string, mixed>> $rows
     */
    private function makeSnapshotJson(
        array $scope,
        string $snapshotToken,
        string $ver,
        int $commitSeq,
        array $rows,
        bool $complete,
        ?string $nextPageCursor,
    ): string {
        $payload = [
            'contractVersion' => '1',
            'schemaVersion' => '1.0',
            'streamCode' => 'deal_settlement_projection_v1',
            'legacyExportCursorsExcluded' => true,
            'envelopeKind' => 'subscription_snapshot_page',
            'minReaderVersion' => '1.0',
            'readerVersion' => '1.0',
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
            'snapshotToken' => $snapshotToken,
            'settlementVersion' => $ver,
            'sourceTimeUtc' => '2026-12-28T09:59:00Z',
            'complete' => $complete,
            'watermark' => [
                'commitSeq' => $commitSeq,
                'tieBreakerId' => 'tb_'.$commitSeq,
                'walLsn' => '0/1A00000',
                'snapshotTxId' => 'tx_'.$commitSeq,
            ],
            'nextPageCursor' => $nextPageCursor,
            'rows' => $rows,
        ];

        return $this->jcs->canonicalizeValue($payload, true);
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<array<string, mixed>> $events
     */
    private function makeChangeJson(
        array $scope,
        int $fromSeq,
        int $toSeq,
        array $events,
        bool $hasMore,
        ?string $nextCursor,
    ): string {
        $payload = [
            'contractVersion' => '1',
            'schemaVersion' => '1.0',
            'streamCode' => 'deal_settlement_projection_v1',
            'legacyExportCursorsExcluded' => true,
            'envelopeKind' => 'subscription_change_page',
            'minReaderVersion' => '1.0',
            'readerVersion' => '1.0',
            'subscriptionActive' => true,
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
            'fromWatermark' => [
                'commitSeq' => $fromSeq,
                'tieBreakerId' => 'tb_'.$fromSeq,
                'walLsn' => '0/1A00000',
                'snapshotTxId' => 'tx_'.$fromSeq,
            ],
            'toWatermark' => [
                'commitSeq' => $toSeq,
                'tieBreakerId' => 'tb_'.$toSeq,
                'walLsn' => '0/1A00100',
                'snapshotTxId' => 'tx_'.$toSeq,
            ],
            'hasMore' => $hasMore,
            'complete' => ! $hasMore,
            'nextCursor' => $nextCursor,
            'events' => $events,
        ];

        return $this->jcs->canonicalizeValue($payload, true);
    }
}

/**
 * Explicit in-memory neighbor stub for PostgreSQL 19 projection & draft-intent RPCs (`C62b` unit tests).
 * Real PG19 verification runs separately against `postgres:19-alpine`.
 */
final class InMemorySwitchoverProjectionConnection implements ConnectionInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $builds = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $rows = [];

    /** @var array<string, array<string, array{bodyDigest: string, opKind: string}>> */
    public array $events = [];

    /** @var array<string, mixed> */
    public array $intent;

    public int $reconciledLinkCount = 0;
    public int $reconciledReceiptCount = 0;

    public function __construct(private JcsCanonicalizer $jcs)
    {
        $document = [
            'dealId' => '01940000-0000-7000-8000-000000000012',
            'currency' => 'RUB',
            'totalGross' => ['minor' => '1000000', 'currency' => 'RUB'],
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
            'admission_crm_policy_epoch' => 3,
            'admission_aifina_policy_epoch' => 3,
            'admission_mapping_version' => 2,
            'admission_assignment_epoch' => 7,
            'admission_app_seat_epoch' => 6,
            'delivery_state' => 'pending',
            'link_state' => 'pending',
            'fence_token' => 0,
            'lease_owner_id' => null,
            'locked_until' => null,
            'attempt_count' => 0,
            'cursor_seq' => 1,
            'target_doc_id' => null,
            'cmd_receipt_id' => null,
        ];
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        $bSnap = $this->builds;
        $rSnap = $this->rows;
        $eSnap = $this->events;
        try {
            return $callback($this);
        } catch (\Throwable $t) {
            $this->builds = $bSnap;
            $this->rows = $rSnap;
            $this->events = $eSnap;
            throw $t;
        }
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
        if (str_contains($query, 'aifina_projection_begin_build_v1')) {
            $bid = (string) $bindings[0];
            $this->builds[$bid] = [
                'build_id' => $bid,
                'account_id' => (string) $bindings[1],
                'company_id' => (string) $bindings[2],
                'org_id' => (string) $bindings[5],
                'external_system' => (string) $bindings[6],
                'role_scope' => (string) $bindings[7],
                'direction_scope' => (string) $bindings[8],
                'policy_epoch' => (int) $bindings[11],
                'permission_version' => (int) $bindings[12],
                'mapping_version' => (int) $bindings[13],
                'assignment_epoch' => (int) $bindings[14],
                'app_grant_epoch' => 1,
                'source_origin_lineage_id' => (string) $bindings[15],
                'source_lineage_id' => (string) $bindings[16],
                'source_db_writer_epoch' => (int) $bindings[17],
                'consumer_restore_generation' => (int) $bindings[18],
                'state' => 'staging',
                'complete' => false,
                'cursor_stopped' => false,
                'last_commit_seq' => 0,
                'last_event_id' => null,
                'last_cursor' => null,
                'snapshot_token' => null,
                'settlement_version' => null,
                'source_time_utc' => null,
            ];
            $this->rows[$bid] = [];
            $this->events[$bid] = [];

            return [(object) ['build_id' => $bid, 'state' => 'staging']];
        }

        if (str_contains($query, 'aifina_projection_bind_build_security_v1')) {
            $bid = (string) $bindings[0];
            $this->builds[$bid]['app_grant_epoch'] = (int) $bindings[3];

            return [(object) ['build_id' => $bid, 'app_grant_epoch' => (int) $bindings[3], 'expires_at' => $bindings[4], 'state' => $this->builds[$bid]['state']]];
        }

        if (str_contains($query, 'aifina_projection_apply_snapshot_page_v1')) {
            $bid = (string) $bindings[0];
            $b = &$this->builds[$bid];
            $snapToken = (string) $bindings[3];
            $commitSeq = (int) $bindings[4];
            $ver = (string) $bindings[8];
            $srcTime = (string) $bindings[9];
            $complete = $bindings[10] === 'true' || $bindings[10] === true;
            $nextCur = $bindings[11];
            if ($b['last_cursor'] !== null && $nextCur !== null && $b['last_cursor'] === $nextCur) {
                throw new RuntimeException('aifina.subscription.stale_cursor: repeated nextPageCursor');
            }
            if ($b['snapshot_token'] !== null && $b['snapshot_token'] !== $snapToken) {
                throw new RuntimeException('aifina.subscription.stale_cursor: snapshotToken changed');
            }
            /** @var list<array<string, mixed>> $rows */
            $rows = json_decode((string) $bindings[12], true, 64, JSON_THROW_ON_ERROR);
            foreach ($rows as $row) {
                $this->rows[$bid][(string) $row['rowKey']] = $row;
            }
            $b['snapshot_token'] = $snapToken;
            $b['last_commit_seq'] = max((int) $b['last_commit_seq'], $commitSeq);
            $b['settlement_version'] = $ver;
            $b['source_time_utc'] = $srcTime;
            $b['complete'] = $complete && $nextCur === null;
            $b['last_cursor'] = $nextCur;

            return [(object) ['applied_rows' => count($rows), 'complete' => $b['complete'], 'last_cursor' => $nextCur]];
        }

        if (str_contains($query, 'aifina_projection_apply_change_page_v1')) {
            $bid = (string) $bindings[0];
            $b = &$this->builds[$bid];
            $fromSeq = (int) $bindings[3];
            $toSeq = (int) $bindings[4];
            $nextCur = $bindings[8];
            $pageComplete = $bindings[9] === 'true' || $bindings[9] === true;
            if ($fromSeq > (int) $b['last_commit_seq']) {
                $b['cursor_stopped'] = true;
                throw new RuntimeException('aifina.subscription.gap_detected: commitSeq gap');
            }
            /** @var list<array<string, mixed>> $events */
            $events = json_decode((string) $bindings[10], true, 64, JSON_THROW_ON_ERROR);
            $applied = 0;
            $replayed = 0;
            $deleted = 0;
            $sawTombstone = false;
            foreach ($events as $evt) {
                $eid = (string) $evt['eventId'];
                $digest = (string) $evt['bodyDigest'];
                if (isset($this->events[$bid][$eid])) {
                    if ($this->events[$bid][$eid]['bodyDigest'] !== $digest) {
                        throw new RuntimeException('aifina.subscription.body_conflict: digest mismatch');
                    }
                    ++$replayed;
                    continue;
                }
                if ($evt['prevEventId'] !== null && $b['last_event_id'] !== null && $evt['prevEventId'] !== $b['last_event_id']) {
                    throw new RuntimeException('aifina.subscription.gap_detected: prevEventId mismatch');
                }
                $this->events[$bid][$eid] = ['bodyDigest' => $digest, 'opKind' => (string) $evt['opKind']];
                $b['last_event_id'] = $eid;
                $b['settlement_version'] = (string) $evt['settlementVersion'];
                if ($evt['opKind'] === 'UPSERT') {
                    /** @var array<string, mixed> $row */
                    $row = $evt['row'];
                    $this->rows[$bid][(string) $evt['rowKey']] = $row;
                    ++$applied;
                } elseif ($evt['opKind'] === 'TOMBSTONE_ACCESS_REVOKED') {
                    $sawTombstone = true;
                    unset($this->rows[$bid][(string) $evt['rowKey']]);
                    ++$deleted;
                    // Also purge from active published builds in same scope (C62c)
                    foreach ($this->builds as $otherId => &$other) {
                        if ($other['state'] === 'published') {
                            unset($this->rows[$otherId][(string) $evt['rowKey']]);
                            $other['complete'] = false;
                        }
                    }
                    unset($other);
                }
            }
            $b['last_commit_seq'] = max((int) $b['last_commit_seq'], $toSeq);
            $b['last_cursor'] = $nextCur;
            $b['complete'] = $pageComplete && ! $sawTombstone;

            return [(object) [
                'applied_count' => $applied,
                'replayed_count' => $replayed,
                'deleted_count' => $deleted,
                'complete' => $b['complete'],
                'last_event_id' => $b['last_event_id'],
                'last_cursor' => $nextCur,
            ]];
        }

        if (str_contains($query, 'aifina_projection_get_build_rows_v1')) {
            $bid = (string) $bindings[0];
            $out = [];
            foreach ($this->rows[$bid] ?? [] as $row) {
                $out[] = (object) [
                    'row_key' => $row['rowKey'],
                    'deal_uuid' => $row['dealUuid'],
                    'invoice_id' => $row['invoiceId'],
                    'currency' => $row['currency'],
                    'document_status' => $row['documentStatus'],
                    'settlement_state' => $row['settlementState'],
                    'document_revision' => $row['documentRevision'],
                    'settlement_version' => $row['settlementVersion'],
                    'total_gross_minor' => $row['totalGross']['minor'],
                    'paid_minor' => $row['paid']['minor'],
                    'due_minor' => $row['due']['minor'],
                    'open_item_present' => $row['openItemPresent'],
                    'history_available' => $row['historyAvailable'],
                ];
            }

            return $out;
        }

        if (str_contains($query, 'aifina_projection_publish_build_v2') || str_contains($query, 'aifina_projection_publish_build_v1')) {
            $bid = (string) $bindings[0];
            $b = &$this->builds[$bid];
            if ($b['state'] !== 'staging' || ! ((bool) $b['complete']) || (bool) $b['cursor_stopped']) {
                throw new RuntimeException('aifina.subscription.reconciliation_required: build not complete');
            }
            if (str_contains($query, 'publish_build_v2')) {
                if (
                    $b['policy_epoch'] !== (int) $bindings[3]
                    || $b['permission_version'] !== (int) $bindings[4]
                    || $b['mapping_version'] !== (int) $bindings[5]
                    || $b['assignment_epoch'] !== (int) $bindings[6]
                    || $b['app_grant_epoch'] !== (int) $bindings[7]
                ) {
                    throw new RuntimeException('aifina.subscription.stale_cursor: live epoch mismatch');
                }
                if (
                    $b['source_origin_lineage_id'] !== (string) $bindings[8]
                    || $b['source_lineage_id'] !== (string) $bindings[9]
                    || $b['source_db_writer_epoch'] !== (int) $bindings[10]
                    || $b['consumer_restore_generation'] !== (int) $bindings[11]
                ) {
                    throw new RuntimeException('aifina.subscription.generation_mismatch: live generation mismatch');
                }
            }
            foreach ($this->builds as $otherId => &$other) {
                if ($otherId !== $bid && $other['state'] === 'published') {
                    $other['state'] = 'withdrawn';
                    $other['complete'] = false;
                    $this->rows[$otherId] = [];
                }
            }
            unset($other);
            $b['state'] = 'published';

            return [(object) ['build_id' => $bid, 'state' => 'published']];
        }

        if (str_contains($query, 'aifina_projection_withdraw_v1')) {
            $bid = (string) $bindings[0];
            $purge = $bindings[5] === 'true' || $bindings[5] === true;
            $deleted = $purge ? count($this->rows[$bid] ?? []) : 0;
            if ($purge) {
                $this->rows[$bid] = [];
            }
            $this->builds[$bid]['state'] = 'withdrawn';
            $this->builds[$bid]['complete'] = false;

            return [(object) ['build_id' => $bid, 'state' => 'withdrawn', 'deleted_rows' => $deleted]];
        }

        if (str_contains($query, 'aifina_projection_read_v2') || str_contains($query, 'aifina_projection_read_v1')) {
            foreach ($this->builds as $bid => $b) {
                if ($b['state'] === 'published') {
                    return [(object) [
                        'build_id' => $bid,
                        'complete' => $b['complete'],
                        'expired' => false,
                        'settlement_version' => $b['settlement_version'],
                        'source_time_utc' => $b['source_time_utc'],
                        'staleness_seconds' => 10,
                        'rows_json' => $this->jcs->canonicalizeValue(array_values($this->rows[$bid] ?? []), true),
                    ]];
                }
            }

            return [];
        }

        if (str_contains($query, 'aifina_claim_draft_intents_v2')) {
            $now = new DateTimeImmutable((string) $bindings[3]);
            $prior = (string) $this->intent['delivery_state'];
            $lockedUntil = is_string($this->intent['locked_until']) ? new DateTimeImmutable($this->intent['locked_until']) : null;
            if ($prior === 'in_flight' && $lockedUntil !== null && $lockedUntil > $now) {
                return [];
            }
            $nextState = $prior === 'pending' ? 'in_flight' : 'uncertain';
            $this->intent['delivery_state'] = $nextState;
            $this->intent['fence_token'] = ((int) $this->intent['fence_token']) + 1;
            $this->intent['lease_owner_id'] = (string) $bindings[2];
            $this->intent['locked_until'] = (string) $bindings[4];
            $this->intent['attempt_count'] = ((int) $this->intent['attempt_count']) + 1;
            $row = $this->intent;
            $row['prior_delivery_state'] = $prior;
            $row['requires_reconciliation'] = $prior !== 'pending';

            return [(object) $row];
        }

        if (str_contains($query, 'aifina_apply_draft_fenced_outcome_v2')) {
            $expectedFence = (int) $bindings[4];
            if ($expectedFence !== (int) $this->intent['fence_token']) {
                return [(object) ['applied' => false, 'rejection_reason' => 'stale_fence_token', 'delivery_state' => $this->intent['delivery_state'], 'link_state' => $this->intent['link_state']]];
            }
            $this->intent['delivery_state'] = (string) $bindings[5];
            $this->intent['link_state'] = (string) $bindings[6];
            if ($bindings[8] !== null && $this->intent['target_doc_id'] === null) {
                $this->intent['target_doc_id'] = (string) $bindings[8];
                ++$this->reconciledLinkCount;
            }
            if ($bindings[9] !== null && $this->intent['cmd_receipt_id'] === null) {
                $this->intent['cmd_receipt_id'] = (string) $bindings[9];
                ++$this->reconciledReceiptCount;
            }

            return [(object) ['applied' => true, 'rejection_reason' => null, 'delivery_state' => $this->intent['delivery_state'], 'link_state' => $this->intent['link_state']]];
        }

        throw new RuntimeException('Unexpected SQL in C62b stub: '.$query);
    }

    public function table($table, $as = null): never { throw new RuntimeException('Unused'); }
    public function raw($value): never { throw new RuntimeException('Unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function selectOne($query, $bindings = [], $useReadPdo = true): never { throw new RuntimeException('Unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function scalar($query, $bindings = [], $useReadPdo = true): never { throw new RuntimeException('Unused'); }
    /**
     * @param array<int|string, mixed> $bindings
     * @param array<int|string, mixed> $fetchUsing
     */
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): never { throw new RuntimeException('Unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function insert($query, $bindings = []): never { throw new RuntimeException('Unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function update($query, $bindings = []): never { throw new RuntimeException('Unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function delete($query, $bindings = []): never { throw new RuntimeException('Unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function statement($query, $bindings = []): never { throw new RuntimeException('Unused'); }
    /** @param array<int|string, mixed> $bindings */
    public function affectingStatement($query, $bindings = []): never { throw new RuntimeException('Unused'); }
    public function unprepared($query): never { throw new RuntimeException('Unused'); }
    /**
     * @param array<int|string, mixed> $bindings
     * @return array<int|string, mixed>
     */
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack(): void {}
    public function transactionLevel(): int { return 0; }
    /** @return array<int, mixed> */
    public function pretend(Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'in_memory_c62b_stub'; }
}
