<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\DealSettlementProjectionApplier;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C62a unit/regression suite (`Z301`, `Z303`, C61a/b/c contract @ aifina@ece8a7f4).
 *
 * Explicit neighbor stubs:
 * - InMemoryProjectionConnection simulates PostgreSQL 19 `integration.aifina_projection_*_v1`
 *   functions with real transactional rollback semantics for fast PHPUnit runs.
 * - Real PostgreSQL 19 DDL, `FORCE RLS`, `S08` tenant binding, and `SECURITY DEFINER` RPC
 *   execution are verified separately against ephemeral `postgres:19-alpine` (`verify_c62a_pg19.php`).
 */
final class DealSettlementProjectionApplierC62aTest extends TestCase
{
    private const string ACCOUNT_ID = '01940000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01940000-0000-7000-8000-000000000002';
    private const string TENANT_ID = 'ten_01J00000000000000000000001';
    private const string ORG_ID = 'org_01J00000000000000000000001';
    private const string SUB_ID = 'sub_01J9Z8K4M2N6P8Q0R2S4T6V001';
    private const string DEAL_UUID = '01940000-0000-7000-8000-000000000012';
    private const string INV_A = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V183';
    private const string INV_B = 'doc_01J9Z8K4M2N6P8Q0R2S4T6V184';
    private const string BUILD_1 = '01940000-0000-7000-8000-00000000b001';
    private const string BUILD_2 = '01940000-0000-7000-8000-00000000b002';
    private const string BUILD_3 = '01940000-0000-7000-8000-00000000b003';
    private const string DIGEST_R12 = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
    private const string DIGEST_R13 = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';
    private const string DIGEST_DEL = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';

    #[Test]
    public function z303_gap_stops_cursor_rollback_before_commit_replay_idempotency_and_tombstone(): void
    {
        $now = new DateTimeImmutable('2026-12-16T09:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryProjectionConnection();
        $applier = new DealSettlementProjectionApplier($conn, clock: static fn (): DateTimeImmutable => $now);
        $scope = $this->baseScope();

        $started = $applier->beginStagingBuild(self::BUILD_1, $scope);
        self::assertSame('staging', $started['state']);

        // Snapshot H at r11: a (paid=400000, due=600000), b (paid=0, due=250000) -> D due=850000
        $snapRes = $applier->applySnapshotPage($this->snapshotR11Json(), $scope, self::BUILD_1);
        self::assertSame(2, $snapRes['appliedRows']);
        self::assertTrue($snapRes['complete']);

        // Skip r12 and receive r13 -> gap_detected, cursor stopped, zero effects on r11 copy
        try {
            $_ = $applier->applyChangePage($this->changeR13OnlyJson(), $scope, self::BUILD_1);
            self::fail('Expected gap_detected when skipping r12');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription_gap_detected', $e->errorCode);
            self::assertSame('aifina.subscription.gap_detected', $e->context['contractCode'] ?? null);
            self::assertTrue((bool) ($e->context['cursorStopped'] ?? false));
            self::assertSame('settlement.snapshot.v2', $e->context['rollbackSupportedTo'] ?? null);
        }
        self::assertNull($conn->builds[self::BUILD_1]['last_event_id']);
        self::assertSame('400000', (string) $conn->rows[self::BUILD_1][$this->rowKey(self::INV_A)]['paid_minor']);

        // Abort build before commit after applying r12 page 1 -> transaction rolls back completely
        try {
            $_ = $applier->applyChangePage(
                $this->changeR12Json(),
                $scope,
                self::BUILD_1,
                beforeCommitFault: static function (): void {
                    throw new RuntimeException('simulated crash before commit');
                },
            );
            self::fail('Expected simulated crash before commit');
        } catch (DomainProblem $e) {
            self::assertSame('aifina.subscription_apply_failed', $e->errorCode);
            self::assertStringContainsString('simulated crash', $e->getMessage());
        }
        self::assertNull($conn->builds[self::BUILD_1]['last_event_id']);
        self::assertSame('400000', (string) $conn->rows[self::BUILD_1][$this->rowKey(self::INV_A)]['paid_minor']);
        self::assertCount(0, $conn->events[self::BUILD_1] ?? []);

        // Retry r12 page 1 -> commits atomically
        $r12 = $applier->applyChangePage($this->changeR12Json(), $scope, self::BUILD_1);
        self::assertSame(1, $r12['appliedCount']);
        self::assertSame(0, $r12['replayedCount']);
        self::assertSame('evt_r12_0001', $r12['lastEventId']);

        // Deliver r13 twice (including replay within same page) -> single update, paid=500000, due=500000, zero doubles
        $r13First = $applier->applyChangePage($this->changeR13OnlyJson(), $scope, self::BUILD_1);
        self::assertSame(1, $r13First['appliedCount']);
        self::assertSame(0, $r13First['replayedCount']);

        $r13Replay = $applier->applyChangePage($this->changeR13OnlyJson(), $scope, self::BUILD_1);
        self::assertSame(0, $r13Replay['appliedCount']);
        self::assertSame(1, $r13Replay['replayedCount']);

        $rowA = $conn->rows[self::BUILD_1][$this->rowKey(self::INV_A)];
        $rowB = $conn->rows[self::BUILD_1][$this->rowKey(self::INV_B)];
        self::assertSame(500000, $rowA['paid_minor']);
        self::assertSame(500000, $rowA['due_minor']);
        self::assertSame(250000, $rowB['due_minor']);

        // Verify parity against independent reading and publish
        $independent = [$this->rowR13A(), $this->rowR11B('r11')];
        $published = $applier->verifyAndPublishBuild(self::BUILD_1, array_merge($scope, ['hasDocPrimaryRead' => true]), $independent, 'r13', true);
        self::assertSame('published', $published['state']);
        self::assertSame('500000', $published['totalsByCurrency'][0]['paid']['minor']);
        self::assertSame('750000', $published['totalsByCurrency'][0]['due']['minor']);

        // Separate copy: TOMBSTONE_ACCESS_REVOKED removes hidden row b and clears total across D
        $_ = $applier->beginStagingBuild(self::BUILD_2, $scope);
        $_ = $applier->applySnapshotPage($this->snapshotR11Json(), $scope, self::BUILD_2);
        $_ = $applier->applyChangePage($this->changeR12Json(), $scope, self::BUILD_2);
        $_ = $applier->applyChangePage($this->changeR13OnlyJson(), $scope, self::BUILD_2);
        $del = $applier->applyChangePage($this->tombstoneBJson(), $scope, self::BUILD_2);
        self::assertSame(1, $del['deletedCount']);
        self::assertFalse($del['complete']);
        self::assertArrayNotHasKey($this->rowKey(self::INV_B), $conn->rows[self::BUILD_2]);
        self::assertFalse($conn->builds[self::BUILD_2]['complete']);
    }

    #[Test]
    public function z301_offline_90s_age_incomplete_page_currency_conflict_cursor_repeat_and_revoke(): void
    {
        $sourceTime = new DateTimeImmutable('2026-12-16T09:00:00Z', new DateTimeZone('UTC'));
        $conn = new InMemoryProjectionConnection();
        $applier = new DealSettlementProjectionApplier($conn, clock: static fn (): DateTimeImmutable => $sourceTime);
        $scope = $this->baseScope();

        $_ = $applier->beginStagingBuild(self::BUILD_1, $scope);
        $_ = $applier->applySnapshotPage($this->snapshotR12Json(), $scope, self::BUILD_1);
        $_ = $applier->verifyAndPublishBuild(self::BUILD_1, array_merge($scope, ['hasDocPrimaryRead' => true]), [$this->rowR12A(), $this->rowR11B('r12')], 'r12', true);

        // Disconnect 90 seconds after r12 -> stale_offline with stalenessSeconds=90
        $offline = $applier->readProjection($this->liveScope($scope, true), $sourceTime->getTimestamp() + 90, false);
        self::assertTrue($offline['summaryVisible']);
        self::assertSame('stale_offline', $offline['status']);
        self::assertSame(90, $offline['stalenessSeconds']);
        self::assertSame('550000', $offline['totalsByCurrency'][0]['due']['minor']);

        // Interrupt page 2 on separate build -> complete=false, cannot publish
        $_ = $applier->beginStagingBuild(self::BUILD_2, $scope);
        $page1 = $applier->applySnapshotPage($this->snapshotPage1IncompleteJson('cur_snap_page_0002'), $scope, self::BUILD_2);
        self::assertFalse($page1['complete']);

        // Repeat nextPageCursor -> stale_cursor (409)
        try {
            $_ = $applier->applySnapshotPage($this->snapshotPage1IncompleteJson('cur_snap_page_0002'), $scope, self::BUILD_2);
            self::fail('Expected stale_cursor on repeated nextPageCursor');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription_stale_cursor', $e->errorCode);
            self::assertSame('aifina.subscription.stale_cursor', $e->context['contractCode'] ?? null);
        }

        // Same invoice key with EUR instead of RUB -> body_conflict (409), zero effects
        try {
            $_ = $applier->applySnapshotPage($this->snapshotCurrencyConflictJson(), $scope, self::BUILD_2);
            self::fail('Expected body_conflict on currency mismatch');
        } catch (DomainProblem $e) {
            self::assertSame(409, $e->httpStatus());
            self::assertSame('aifina.subscription_body_conflict', $e->errorCode);
            self::assertSame('aifina.subscription.body_conflict', $e->context['contractCode'] ?? null);
        }

        // Revoke permission -> zero rows, zero summary
        $revoked = $applier->readProjection($this->liveScope($scope, false), $sourceTime->getTimestamp() + 95, true);
        self::assertFalse($revoked['summaryVisible']);
        self::assertSame('revoked', $revoked['status']);
        self::assertNull($revoked['totalsByCurrency']);
        self::assertSame([], $revoked['rows']);

        // Restore access on bumped policyEpoch & rebuild full deal D
        $newScope = $scope;
        $newScope['policyEpoch'] = 4;
        $newScope['permissionVersion'] = 4;
        $_ = $applier->beginStagingBuild(self::BUILD_3, $newScope);
        $_ = $applier->applySnapshotPage($this->snapshotR12Json(4, 4), $newScope, self::BUILD_3);
        $_ = $applier->verifyAndPublishBuild(self::BUILD_3, array_merge($newScope, ['hasDocPrimaryRead' => true]), [$this->rowR12A(), $this->rowR11B('r12')], 'r12', true);
        $restored = $applier->readProjection($this->liveScope($newScope, true), $sourceTime->getTimestamp() + 100, true);
        self::assertTrue($restored['summaryVisible']);
        self::assertSame('fresh', $restored['status']);
    }

    #[Test]
    public function rejects_legacy_stream_old_reader_tokens_duplicate_keys_body_conflict_and_epoch_mismatch(): void
    {
        $conn = new InMemoryProjectionConnection();
        $applier = new DealSettlementProjectionApplier($conn);
        $scope = $this->baseScope();
        $_ = $applier->beginStagingBuild(self::BUILD_1, $scope);

        // Legacy account_62_receivables -> 422
        $legacy = $this->envelopeSnapshot($scope, 'r11', [$this->rowR11A()]);
        $legacy['streamCode'] = 'account_62_receivables';
        $this->expectProblem(422, 'aifina.subscription.legacy_stream_rejected', fn () => $applier->applySnapshotPage($this->encode($legacy), $scope, self::BUILD_1));

        // Reader 0.9 < 1.0 -> 426
        $oldReader = $this->envelopeSnapshot($scope, 'r11', [$this->rowR11A()]);
        $oldReader['readerVersion'] = '0.9';
        $this->expectProblem(426, 'aifina.subscription.unsupported_reader_version', fn () => $applier->applySnapshotPage($this->encode($oldReader), $scope, self::BUILD_1));

        // Forbidden token field -> 422
        $withToken = $this->envelopeSnapshot($scope, 'r11', [$this->rowR11A()]);
        $withToken['accessToken'] = 'should-never-be-stored';
        $this->expectProblem(422, 'aifina.subscription.body_conflict', fn () => $applier->applySnapshotPage($this->encode($withToken), $scope, self::BUILD_1));

        // Assignment epoch 7 -> 8 -> 409
        $epochChanged = $this->envelopeSnapshot($scope, 'r11', [$this->rowR11A()]);
        $epochChanged['assignmentEpoch'] = 8;
        $this->expectProblem(409, 'aifina.subscription.assignment_changed', fn () => $applier->applySnapshotPage($this->encode($epochChanged), $scope, self::BUILD_1));

        // Consumer restore generation mismatch -> 409
        $genMismatch = $this->envelopeSnapshot($scope, 'r11', [$this->rowR11A()]);
        $genMismatch['consumerGeneration'] = ['restoreGeneration' => 2, 'outsideRollbackSnapshot' => true];
        $this->expectProblem(409, 'aifina.subscription.generation_mismatch', fn () => $applier->applySnapshotPage($this->encode($genMismatch), $scope, self::BUILD_1));

        // S02 duplicate JSON key -> 422
        $dupJson = '{"streamCode":"deal_settlement_projection_v1","streamCode":"deal_settlement_projection_v1"}';
        $this->expectProblem(422, 'aifina.subscription.body_conflict', fn () => $applier->applySnapshotPage($dupJson, $scope, self::BUILD_1));

        // Body conflict on same eventId with different bodyDigest -> 409
        $_ = $applier->applySnapshotPage($this->snapshotR11Json(), $scope, self::BUILD_1);
        $_ = $applier->applyChangePage($this->changeR12Json(), $scope, self::BUILD_1);
        $conflict = json_decode($this->changeR12Json(), true, 64, JSON_THROW_ON_ERROR);
        $conflict['events'][0]['bodyDigest'] = 'sha256:9999999999999999999999999999999999999999999999999999999999999999';
        $this->expectProblem(409, 'aifina.subscription.body_conflict', fn () => $applier->applyChangePage($this->encode($conflict), $scope, self::BUILD_1));
    }

    /**
     * @param Closure(): mixed $fn
     */
    private function expectProblem(int $status, string $code, Closure $fn): void
    {
        try {
            $_ = $fn();
            self::fail(sprintf('Expected DomainProblem %d %s', $status, $code));
        } catch (DomainProblem $e) {
            self::assertSame($status, $e->httpStatus());
            $expectedErrorCode = str_replace('aifina.subscription.', 'aifina.subscription_', $code);
            self::assertSame($expectedErrorCode, $e->errorCode);
            self::assertSame($code, $e->context['contractCode'] ?? null);
        }
    }

    /**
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
     *   sourceOriginLineageId: string,
     *   sourceLineageId: string,
     *   sourceDbWriterEpoch: int,
     *   consumerRestoreGeneration: int,
     *   readerVersion: string
     * }
     */
    private function baseScope(): array
    {
        return [
            'accountId' => self::ACCOUNT_ID,
            'companyId' => self::COMPANY_ID,
            'tenantId' => self::TENANT_ID,
            'orgId' => self::ORG_ID,
            'externalSystem' => 'EXT_DEALS',
            'role' => 'sales_manager',
            'directionScope' => 'dir_01J00000000000000000000001',
            'subscriptionId' => self::SUB_ID,
            'subscriptionVersion' => 1,
            'policyEpoch' => 3,
            'permissionVersion' => 3,
            'mappingVersion' => 3,
            'assignmentEpoch' => 7,
            'sourceOriginLineageId' => 'lin_origin_001',
            'sourceLineageId' => 'lin_gen_001',
            'sourceDbWriterEpoch' => 1,
            'consumerRestoreGeneration' => 1,
            'readerVersion' => '1.0',
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @return array{
     *   accountId: string,
     *   companyId: string,
     *   orgId: string,
     *   externalSystem: string,
     *   role: string,
     *   directionScope: string,
     *   policyEpoch: int,
     *   permissionVersion: int,
     *   assignmentEpoch: int,
     *   consumerRestoreGeneration: int,
     *   hasDocPrimaryRead: bool,
     *   accessRevoked: bool
     * }
     */
    private function liveScope(array $scope, bool $hasRead): array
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
            'hasDocPrimaryRead' => $hasRead,
            'accessRevoked' => ! $hasRead,
        ];
    }

    private function rowKey(string $invoiceId, string $currency = 'RUB'): string
    {
        return sprintf('%s:%s:%s:%s', self::ORG_ID, self::DEAL_UUID, $invoiceId, $currency);
    }

    /**
     * @return array<string, mixed>
     */
    private function rowR11A(): array
    {
        return $this->makeRow(self::INV_A, 'RUB', 'PARTIAL', 'r11', '1000000', '400000', '600000');
    }

    /**
     * @return array<string, mixed>
     */
    private function rowR12A(): array
    {
        return $this->makeRow(self::INV_A, 'RUB', 'PARTIAL', 'r12', '1000000', '700000', '300000');
    }

    /**
     * @return array<string, mixed>
     */
    private function rowR13A(): array
    {
        return $this->makeRow(self::INV_A, 'RUB', 'PARTIAL', 'r13', '1000000', '500000', '500000');
    }

    /**
     * @return array<string, mixed>
     */
    private function rowR11B(string $ver): array
    {
        return $this->makeRow(self::INV_B, 'RUB', 'UNPAID', $ver, '250000', '0', '250000');
    }

    /**
     * @return array<string, mixed>
     */
    private function makeRow(string $invoiceId, string $currency, string $state, string $ver, string $gross, string $paid, string $due): array
    {
        return [
            'rowKey' => $this->rowKey($invoiceId, $currency),
            'dealUuid' => self::DEAL_UUID,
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
            'discrepancyCode' => null,
        ];
    }

    /**
     * @param array<string, mixed> $scope
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function envelopeSnapshot(array $scope, string $ver, array $rows, bool $complete = true, ?string $nextCursor = null): array
    {
        return [
            'contractVersion' => '1',
            'schemaVersion' => '1.0',
            'envelopeKind' => 'subscription_snapshot_page',
            'streamCode' => 'deal_settlement_projection_v1',
            'legacyExportCursorsExcluded' => true,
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
            'minReaderVersion' => '1.0',
            'readerVersion' => '1.0',
            'snapshotToken' => 'snap_r11_0123456789abcdef',
            'watermark' => [
                'commitSeq' => 100,
                'tieBreakerId' => self::INV_B,
                'walLsn' => '0/1A000100',
                'snapshotTxId' => '1042:1042:',
            ],
            'settlementVersion' => $ver,
            'sourceTimeUtc' => '2026-12-16T09:00:00Z',
            'complete' => $complete,
            'totalsByCurrency' => $complete ? [['currency' => 'RUB', 'totalGross' => ['minor' => '1250000', 'currency' => 'RUB'], 'paid' => ['minor' => '400000', 'currency' => 'RUB'], 'due' => ['minor' => '850000', 'currency' => 'RUB'], 'invoiceCount' => 2]] : null,
            'rows' => $rows,
            'nextPageCursor' => $nextCursor,
        ];
    }

    private function snapshotR11Json(): string
    {
        return $this->encode($this->envelopeSnapshot($this->baseScope(), 'r11', [$this->rowR11A(), $this->rowR11B('r11')]));
    }

    private function snapshotR12Json(int $policyEpoch = 3, int $permVersion = 3): string
    {
        $scope = $this->baseScope();
        $scope['policyEpoch'] = $policyEpoch;
        $scope['permissionVersion'] = $permVersion;

        return $this->encode($this->envelopeSnapshot($scope, 'r12', [$this->rowR12A(), $this->rowR11B('r12')]));
    }

    private function snapshotPage1IncompleteJson(string $nextCursor): string
    {
        return $this->encode($this->envelopeSnapshot($this->baseScope(), 'r12', [$this->rowR12A()], false, $nextCursor));
    }

    private function snapshotCurrencyConflictJson(): string
    {
        $eurRow = $this->makeRow(self::INV_A, 'EUR', 'PARTIAL', 'r12', '1000000', '700000', '300000');

        return $this->encode($this->envelopeSnapshot($this->baseScope(), 'r12', [$eurRow], false, 'cur_snap_page_0003'));
    }

    private function changeR12Json(): string
    {
        return $this->encode($this->changeEnvelope(100, 101, [[
            'eventId' => 'evt_r12_0001',
            'prevEventId' => null,
            'commitSeq' => 101,
            'opKind' => 'UPSERT',
            'rowKey' => $this->rowKey(self::INV_A),
            'dealUuid' => self::DEAL_UUID,
            'invoiceId' => self::INV_A,
            'currency' => 'RUB',
            'settlementVersion' => 'r12',
            'bodyDigest' => self::DIGEST_R12,
            'row' => $this->rowR12A(),
            'pageIndex' => 1,
            'pageCount' => 1,
            'isIdempotentReplay' => false,
        ]]));
    }

    private function changeR13OnlyJson(): string
    {
        return $this->encode($this->changeEnvelope(101, 103, [[
            'eventId' => 'evt_r13_0002',
            'prevEventId' => 'evt_r12_0001',
            'commitSeq' => 103,
            'opKind' => 'UPSERT',
            'rowKey' => $this->rowKey(self::INV_A),
            'dealUuid' => self::DEAL_UUID,
            'invoiceId' => self::INV_A,
            'currency' => 'RUB',
            'settlementVersion' => 'r13',
            'bodyDigest' => self::DIGEST_R13,
            'row' => $this->rowR13A(),
            'pageIndex' => 1,
            'pageCount' => 1,
            'isIdempotentReplay' => false,
        ]]));
    }

    private function tombstoneBJson(): string
    {
        return $this->encode($this->changeEnvelope(103, 104, [[
            'eventId' => 'evt_del_0003',
            'prevEventId' => 'evt_r13_0002',
            'commitSeq' => 104,
            'opKind' => 'TOMBSTONE_ACCESS_REVOKED',
            'rowKey' => $this->rowKey(self::INV_B),
            'dealUuid' => self::DEAL_UUID,
            'invoiceId' => self::INV_B,
            'currency' => 'RUB',
            'settlementVersion' => 'r13',
            'bodyDigest' => self::DIGEST_DEL,
            'row' => null,
            'pageIndex' => 1,
            'pageCount' => 1,
            'isIdempotentReplay' => false,
        ]], false));
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private function changeEnvelope(int $fromSeq, int $toSeq, array $events, bool $complete = true): array
    {
        $scope = $this->baseScope();

        return [
            'contractVersion' => '1',
            'schemaVersion' => '1.0',
            'envelopeKind' => 'subscription_change_page',
            'streamCode' => 'deal_settlement_projection_v1',
            'legacyExportCursorsExcluded' => true,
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
            'minReaderVersion' => '1.0',
            'readerVersion' => '1.0',
            'fromWatermark' => ['commitSeq' => $fromSeq, 'tieBreakerId' => self::INV_A, 'walLsn' => '0/1A000100', 'snapshotTxId' => '1042:1042:'],
            'toWatermark' => ['commitSeq' => $toSeq, 'tieBreakerId' => self::INV_A, 'walLsn' => '0/1A000480', 'snapshotTxId' => '1055:1055:'],
            'complete' => $complete,
            'totalsByCurrency' => $complete ? null : null,
            'events' => $events,
            'nextCursor' => 'cur_sub_v1_0123456789abcdef',
            'hasMore' => false,
            'subscriptionActive' => true,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        return (new JcsCanonicalizer())->canonicalizeValue($payload, true);
    }
}

/**
 * In-memory stub mirroring `integration.aifina_projection_*_v1` with transaction rollback.
 * Real PostgreSQL 19 SQL/RLS verification is executed separately in `verify_c62a_pg19.php`.
 */
final class InMemoryProjectionConnection implements ConnectionInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $builds = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $rows = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $events = [];

    public function transaction(Closure $callback, $attempts = 1)
    {
        $savedBuilds = $this->builds;
        $savedRows = $this->rows;
        $savedEvents = $this->events;

        try {
            return $callback($this);
        } catch (\Throwable $e) {
            $this->builds = $savedBuilds;
            $this->rows = $savedRows;
            $this->events = $savedEvents;
            throw $e;
        }
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        if (str_contains($query, 'aifina_projection_begin_build_v1')) {
            $buildId = (string) $bindings[0];
            $this->builds[$buildId] = [
                'build_id' => $buildId,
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
                'source_origin_lineage_id' => (string) $bindings[15],
                'source_lineage_id' => (string) $bindings[16],
                'source_db_writer_epoch' => (int) $bindings[17],
                'consumer_restore_generation' => (int) $bindings[18],
                'state' => 'staging',
                'last_event_id' => null,
                'last_commit_seq' => 0,
                'last_cursor' => null,
                'settlement_version' => null,
                'source_time_utc' => null,
                'complete' => false,
                'cursor_stopped' => false,
            ];

            return [(object) ['build_id' => $buildId, 'state' => 'staging']];
        }

        if (str_contains($query, 'aifina_projection_apply_snapshot_page_v1')) {
            $buildId = (string) $bindings[0];
            $b = &$this->builds[$buildId];
            $nextCursor = $bindings[11] !== null ? (string) $bindings[11] : null;
            if ($b['last_cursor'] !== null && $nextCursor !== null && $b['last_cursor'] === $nextCursor) {
                throw new RuntimeException('aifina.subscription.stale_cursor: repeated nextPageCursor');
            }
            /** @var list<array<string, mixed>> $rows */
            $rows = json_decode((string) $bindings[12], true, 64, JSON_THROW_ON_ERROR);
            foreach ($rows as $row) {
                $invId = (string) $row['invoiceId'];
                $ccy = (string) $row['currency'];
                foreach ($this->rows[$buildId] ?? [] as $existing) {
                    if ($existing['invoice_id'] === $invId && $existing['currency'] !== $ccy) {
                        throw new RuntimeException('aifina.subscription.body_conflict: currency mismatch');
                    }
                }
                /** @var array{minor: string} $gross */
                $gross = $row['totalGross'];
                /** @var array{minor: string} $paid */
                $paid = $row['paid'];
                /** @var array{minor: string} $due */
                $due = $row['due'];
                $this->rows[$buildId][(string) $row['rowKey']] = [
                    'row_key' => (string) $row['rowKey'],
                    'deal_uuid' => (string) $row['dealUuid'],
                    'invoice_id' => $invId,
                    'currency' => $ccy,
                    'document_status' => (string) $row['documentStatus'],
                    'settlement_state' => (string) $row['settlementState'],
                    'document_revision' => (string) $row['documentRevision'],
                    'settlement_version' => (string) $row['settlementVersion'],
                    'total_gross_minor' => (int) $gross['minor'],
                    'paid_minor' => (int) $paid['minor'],
                    'due_minor' => (int) $due['minor'],
                    'open_item_present' => (bool) $row['openItemPresent'],
                    'history_available' => (bool) $row['historyAvailable'],
                ];
            }
            $complete = ($bindings[10] === 'true' || $bindings[10] === true) && $nextCursor === null;
            $b['settlement_version'] = (string) $bindings[8];
            $b['source_time_utc'] = (string) $bindings[9];
            $b['last_commit_seq'] = max((int) $b['last_commit_seq'], (int) $bindings[4]);
            $b['complete'] = $complete;
            $b['last_cursor'] = $nextCursor;

            return [(object) ['applied_rows' => count($rows), 'complete' => $complete, 'last_cursor' => $nextCursor]];
        }

        if (str_contains($query, 'aifina_projection_apply_change_page_v1')) {
            $buildId = (string) $bindings[0];
            $b = &$this->builds[$buildId];
            $fromSeq = (int) $bindings[3];
            $toSeq = (int) $bindings[4];
            $nextCursor = $bindings[8] !== null ? (string) $bindings[8] : null;
            $pageComplete = $bindings[9] === 'true' || $bindings[9] === true;
            /** @var list<array<string, mixed>> $events */
            $events = json_decode((string) $bindings[10], true, 64, JSON_THROW_ON_ERROR);
            if ($fromSeq > (int) $b['last_commit_seq']) {
                throw new RuntimeException('aifina.subscription.gap_detected: fromSeq exceeds build');
            }
            $applied = 0;
            $replayed = 0;
            $deleted = 0;
            $sawTombstone = false;
            foreach ($events as $evt) {
                $eid = (string) $evt['eventId'];
                $prev = $evt['prevEventId'] !== null ? (string) $evt['prevEventId'] : null;
                $digest = (string) $evt['bodyDigest'];
                if (isset($this->events[$buildId][$eid])) {
                    $ex = $this->events[$buildId][$eid];
                    if ($ex['body_digest'] === $digest && $ex['op_kind'] === $evt['opKind'] && $ex['currency'] === $evt['currency']) {
                        $replayed++;
                        continue;
                    }
                    throw new RuntimeException('aifina.subscription.body_conflict: conflicting redelivery');
                }
                if ($b['last_event_id'] === null ? $prev !== null : $prev !== $b['last_event_id']) {
                    throw new RuntimeException('aifina.subscription.gap_detected: broken prevEventId link');
                }
                $op = (string) $evt['opKind'];
                if ($op === 'UPSERT') {
                    /** @var array<string, mixed> $row */
                    $row = $evt['row'];
                    /** @var array{minor: string} $gross */
                    $gross = $row['totalGross'];
                    /** @var array{minor: string} $paid */
                    $paid = $row['paid'];
                    /** @var array{minor: string} $due */
                    $due = $row['due'];
                    $this->rows[$buildId][(string) $row['rowKey']] = [
                        'row_key' => (string) $row['rowKey'],
                        'deal_uuid' => (string) $row['dealUuid'],
                        'invoice_id' => (string) $row['invoiceId'],
                        'currency' => (string) $row['currency'],
                        'document_status' => (string) $row['documentStatus'],
                        'settlement_state' => (string) $row['settlementState'],
                        'document_revision' => (string) $row['documentRevision'],
                        'settlement_version' => (string) $row['settlementVersion'],
                        'total_gross_minor' => (int) $gross['minor'],
                        'paid_minor' => (int) $paid['minor'],
                        'due_minor' => (int) $due['minor'],
                        'open_item_present' => (bool) $row['openItemPresent'],
                        'history_available' => (bool) $row['historyAvailable'],
                    ];
                    $applied++;
                } elseif ($op === 'DELETE' || $op === 'TOMBSTONE_ACCESS_REVOKED') {
                    unset($this->rows[$buildId][(string) $evt['rowKey']]);
                    $deleted++;
                    if ($op === 'TOMBSTONE_ACCESS_REVOKED') {
                        $sawTombstone = true;
                    }
                }
                $this->events[$buildId][$eid] = ['body_digest' => $digest, 'op_kind' => $op, 'currency' => (string) $evt['currency']];
                $b['last_event_id'] = $eid;
                $b['settlement_version'] = (string) $evt['settlementVersion'];
            }
            $newComplete = $sawTombstone ? false : (($applied === 0 && $deleted === 0 && $replayed > 0) ? (bool) $b['complete'] : $pageComplete);
            $b['last_commit_seq'] = max((int) $b['last_commit_seq'], $toSeq);
            $b['last_cursor'] = $nextCursor ?? $b['last_cursor'];
            $b['complete'] = $newComplete;

            return [(object) ['applied_count' => $applied, 'replayed_count' => $replayed, 'deleted_count' => $deleted, 'complete' => $newComplete, 'last_event_id' => $b['last_event_id'], 'last_cursor' => $b['last_cursor']]];
        }

        if (str_contains($query, 'aifina_projection_get_build_rows_v1')) {
            $buildId = (string) $bindings[0];

            return array_map(static fn (array $r): object => (object) $r, array_values($this->rows[$buildId] ?? []));
        }

        if (str_contains($query, 'aifina_projection_publish_build_v2') || str_contains($query, 'aifina_projection_publish_build_v1')) {
            $buildId = (string) $bindings[0];
            $b = &$this->builds[$buildId];
            if ($b['state'] !== 'staging' || ! $b['complete']) {
                throw new RuntimeException('aifina.subscription.reconciliation_required: not publishable');
            }
            if (str_contains($query, 'aifina_projection_publish_build_v2')) {
                if (
                    $b['policy_epoch'] !== (int) $bindings[3]
                    || $b['permission_version'] !== (int) $bindings[4]
                    || $b['mapping_version'] !== (int) $bindings[5]
                    || $b['assignment_epoch'] !== (int) $bindings[6]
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
            foreach ($this->builds as &$other) {
                if ($other['state'] === 'published' && $other['build_id'] !== $buildId) {
                    $other['state'] = 'withdrawn';
                }
            }
            $b['state'] = 'published';

            return [(object) ['build_id' => $buildId, 'state' => 'published']];
        }

        if (str_contains($query, 'aifina_projection_read_v2') || str_contains($query, 'aifina_projection_read_v1')) {
            $isV2 = str_contains($query, 'aifina_projection_read_v2');
            $now = new DateTimeImmutable((string) $bindings[$isV2 ? 15 : 10]);
            foreach ($this->builds as $b) {
                $matches = $b['state'] === 'published'
                    && $b['policy_epoch'] === (int) $bindings[6]
                    && $b['permission_version'] === (int) $bindings[7]
                    && ($isV2
                        ? (
                            $b['mapping_version'] === (int) $bindings[8]
                            && $b['assignment_epoch'] === (int) $bindings[9]
                            && $b['source_origin_lineage_id'] === (string) $bindings[11]
                            && $b['source_lineage_id'] === (string) $bindings[12]
                            && $b['source_db_writer_epoch'] === (int) $bindings[13]
                            && $b['consumer_restore_generation'] === (int) $bindings[14]
                        )
                        : (
                            $b['assignment_epoch'] === (int) $bindings[8]
                            && $b['consumer_restore_generation'] === (int) $bindings[9]
                        ));
                if ($matches) {
                    $src = new DateTimeImmutable((string) $b['source_time_utc']);
                    $rows = [];
                    foreach ($this->rows[(string) $b['build_id']] ?? [] as $r) {
                        $ccy = (string) $r['currency'];
                        $rows[] = [
                            'rowKey' => $r['row_key'],
                            'dealUuid' => $r['deal_uuid'],
                            'invoiceId' => $r['invoice_id'],
                            'currency' => $ccy,
                            'documentStatus' => $r['document_status'],
                            'settlementState' => $r['settlement_state'],
                            'documentRevision' => $r['document_revision'],
                            'settlementVersion' => $r['settlement_version'],
                            'totalGross' => ['minor' => (string) $r['total_gross_minor'], 'currency' => $ccy],
                            'paid' => ['minor' => (string) $r['paid_minor'], 'currency' => $ccy],
                            'due' => ['minor' => (string) $r['due_minor'], 'currency' => $ccy],
                            'openItemPresent' => $r['open_item_present'],
                            'historyAvailable' => $r['history_available'],
                            'discrepancyCode' => null,
                        ];
                    }

                    return [(object) [
                        'build_id' => $b['build_id'],
                        'state' => $b['state'],
                        'complete' => $b['complete'],
                        'settlement_version' => $b['settlement_version'],
                        'source_time_utc' => $b['source_time_utc'],
                        'staleness_seconds' => max(0, $now->getTimestamp() - $src->getTimestamp()),
                        'rows_json' => json_encode($rows, JSON_THROW_ON_ERROR),
                    ]];
                }
            }

            return [];
        }

        return [];
    }

    public function table($table, $as = null): never { throw new RuntimeException('unused'); }
    public function raw($value): never { throw new RuntimeException('unused'); }
    public function selectOne($query, $bindings = [], $useReadPdo = true): never { throw new RuntimeException('unused'); }
    public function scalar($query, $bindings = [], $useReadPdo = true): never { throw new RuntimeException('unused'); }
    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): never { throw new RuntimeException('unused'); }
    public function insert($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function update($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function delete($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function statement($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function affectingStatement($query, $bindings = []): never { throw new RuntimeException('unused'); }
    public function unprepared($query): never { throw new RuntimeException('unused'); }
    public function prepareBindings(array $bindings): never { throw new RuntimeException('unused'); }
    public function beginTransaction(): never { throw new RuntimeException('unused'); }
    public function commit(): never { throw new RuntimeException('unused'); }
    public function rollBack(): never { throw new RuntimeException('unused'); }
    public function transactionLevel(): int { return 0; }
    public function pretend(Closure $callback): never { throw new RuntimeException('unused'); }
    public function getDatabaseName(): string { return 'in_memory'; }
}
