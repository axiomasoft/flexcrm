<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Feature;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexCrm\Modules\DocumentVault\Application\Actions\PlaceLegalHoldAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\PlaceLegalHoldInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReleaseLegalHoldAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReleaseLegalHoldInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\RequestNodesErasureAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\RequestNodesErasureInput;
use FlexCrm\Modules\DocumentVault\Application\Consumers\FilesErasureOrchestrationConsumer;
use FlexCrm\Modules\DocumentVault\Application\Consumers\LegalHoldReleasedReevalConsumer;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodesErasureStatusInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodesErasureStatusQuery;
use FlexCrm\Modules\DocumentVault\Application\Services\CryptoShreddingAndPitrPurgeService;
use FlexCrm\Modules\DocumentVault\Application\Services\Rkn179ActGenerator;
use FlexCrm\Modules\DocumentVault\Contracts\BlobDeletion;
use FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\ErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmSubjectEnumerator;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldPlacement;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

final class Erasure152FzVs402FzPitrS12Test extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string SUBJECT_ID = '01950000-0000-7000-8000-000000000010';
    private const string PLACER_ID = '01950000-0000-7000-8000-000000000020';
    private const string RELEASER_ID = '01950000-0000-7000-8000-000000000021';
    private const string APPROVER_ID = '01950000-0000-7000-8000-000000000022';
    private const string CONTRACT_BLOB_ID = '01950000-0000-7000-8000-000000000031';
    private const string QUESTIONNAIRE_BLOB_ID = '01950000-0000-7000-8000-000000000032';

    public function testEndToEnd152FzVs402FzTwoPhaseErasurePitrS12BarrierAndRkn179(): void
    {
        $store = new InMemoryErasureAndHoldStore();
        $s3 = new InMemoryS3ObjectDeletion();
        $now = new DateTimeImmutable('2026-12-04T07:00:00+00:00');

        // Seed 2 subject documents: (1) contract under 402-FZ, (2) free questionnaire
        $store->seedBlobPointer(self::CONTRACT_BLOB_ID, self::COMPANY_ID, [self::SUBJECT_ID], 's3/contract.enc', 'v1-contract');
        $store->seedBlobPointer(self::QUESTIONNAIRE_BLOB_ID, self::COMPANY_ID, [self::SUBJECT_ID], 's3/anketa.enc', 'v1-anketa');
        $s3->objects['s3/contract.enc@v1-contract'] = 'encrypted-contract';
        $s3->objects['s3/anketa.enc@v1-anketa'] = 'encrypted-anketa';

        $placeHold = new PlaceLegalHoldAction($store);
        $holdOut = $placeHold->execute(
            new PlaceLegalHoldInput(
                scopeType: 'node',
                scopeId: self::CONTRACT_BLOB_ID,
                holdCategory: '402fz_accounting_primary',
                legalBasisCode: 'fz402_art29',
                reason: 'Accounting contract retention mandatory under 402-FZ Art. 29.',
                retentionYears: 5,
            ),
            $this->makeContext(self::PLACER_ID, 'at1:place-contract-001'),
            $now,
        );

        $enumerator = new FlexCrmSubjectEnumerator(erasureJobs: $store);
        $requestErasure = new RequestNodesErasureAction($store, $store, $enumerator);
        $erasureConsumer = new FilesErasureOrchestrationConsumer($requestErasure);

        $runId = '01950000-0000-7000-8000-000000000500';
        $erasureConsumer->handle(new ConsumedDelivery(1, new EventEnvelope(
            eventId: '01950000-0000-7000-8000-000000000501',
            eventType: 'core.entity.erasure_requested.v1',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'crm.contact',
            originScopeId: self::SUBJECT_ID,
            actorId: self::PLACER_ID,
            payload: [
                'company_id' => self::COMPANY_ID,
                'erasure_request_id' => $runId,
                'subject_person_id' => self::SUBJECT_ID,
                'legal_basis' => '152fz_art21_ch3',
                'deadline_at' => '2026-12-18T00:00:00+00:00',
            ],
            occurredAt: $now,
        )));

        $job = $store->findByOrchestratorRunId(self::ACCOUNT_ID, $runId);
        self::assertNotNull($job);
        self::assertSame('awaiting_pitr_horizon', $job['state']);

        // Contract: blocked_by_legal_hold, DEK & S3 preserved, hidden from search/AI
        $contractBp = $store->blobPointers[self::CONTRACT_BLOB_ID];
        self::assertNotNull($contractBp['dek_wrapped']);
        self::assertTrue($contractBp['search_hidden']);
        self::assertArrayHasKey('s3/contract.enc@v1-contract', $s3->objects);

        // Questionnaire: Phase 1 DEK crypto-shredded immediately
        $anketaBp = $store->blobPointers[self::QUESTIONNAIRE_BLOB_ID];
        self::assertNull($anketaBp['dek_wrapped']);
        self::assertSame('0/1000000', $anketaBp['dek_shred_lsn']);
        self::assertTrue($anketaBp['search_hidden']);

        $purgeService = new CryptoShreddingAndPitrPurgeService($store, $store, $s3, new Rkn179ActGenerator());

        // NEGATIVE S12: Before pitr_safe_after -> 0 calls to S3 DeleteObject
        $beforeHorizon = $now->modify('+1 hour');
        $earlyResult = $purgeService->processPendingPurges($beforeHorizon, '0/2000000');
        self::assertSame(0, $earlyResult->purgedCount);
        self::assertSame(0, $s3->deleteCalls);
        self::assertArrayHasKey('s3/anketa.enc@v1-anketa', $s3->objects);

        // NEGATIVE S12: Even after pitr_safe_after, if cluster pitr_oldest_recoverable_lsn <= dek_shred_lsn -> 0 calls
        $afterHorizon = $now->modify('+169 hours');
        $unrecoveredResult = $purgeService->processPendingPurges($afterHorizon, '0/1000000');
        self::assertSame(0, $unrecoveredResult->purgedCount);
        self::assertSame(0, $s3->deleteCalls);

        // POSITIVE: Once NOW() > pitr_safe_after AND pitr_oldest_recoverable_lsn > dek_shred_lsn -> S3 DeleteObject + HeadObject=404 -> s3_purged + RKN 179
        $purgedResult = $purgeService->processPendingPurges($afterHorizon, '0/2000000');
        self::assertSame(1, $purgedResult->purgedCount);
        self::assertSame(1, $s3->deleteCalls);
        self::assertSame(1, $s3->existsCalls);
        self::assertArrayNotHasKey('s3/anketa.enc@v1-anketa', $s3->objects);
        self::assertArrayHasKey('s3/contract.enc@v1-contract', $s3->objects);
        self::assertSame(['files.erasure.completed.v1'], $purgedResult->outboxEvents);

        // Verify GetNodesErasureStatusQuery returns RKN No. 179 artifacts
        $statusQuery = new GetNodesErasureStatusQuery($store);
        $status = $statusQuery->execute(
            new GetNodesErasureStatusInput((string) $job['id']),
            $this->makeContext(self::PLACER_ID, null),
        );
        self::assertSame('partially_completed_blocked_by_hold', $status->state);
        self::assertNotNull($status->rkn179LogExtract);
        self::assertSame('179', $status->rkn179LogExtract['rkn_order']);
        self::assertSame(3, $status->rkn179LogExtract['retention_years']);
        self::assertNotNull($status->rkn179ActNodeId);

        // Release legal hold by another actor -> LegalHoldReleasedReevalConsumer -> pending_eval
        $releaseHold = new ReleaseLegalHoldAction($store);
        $releaseHold->execute(
            new ReleaseLegalHoldInput(
                holdId: $holdOut->legalHoldId,
                dualControlApproverId: self::APPROVER_ID,
                releaseReason: 'Statutory retention period elapsed and verified by compliance.',
            ),
            $this->makeContext(self::RELEASER_ID, 'at1:release-contract-002'),
        );

        $reeval = new LegalHoldReleasedReevalConsumer($store);
        $reeval->handle(new ConsumedDelivery(2, new EventEnvelope(
            eventId: '01950000-0000-7000-8000-000000000502',
            eventType: 'files.legal_hold.released.v1',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'files.legal_hold',
            originScopeId: $holdOut->legalHoldId,
            actorId: self::RELEASER_ID,
            payload: ['legal_hold_id' => $holdOut->legalHoldId],
            occurredAt: $afterHorizon,
        )));

        $afterReeval = $statusQuery->execute(
            new GetNodesErasureStatusInput((string) $job['id']),
            $this->makeContext(self::PLACER_ID, null),
        );
        $contractItem = array_values(array_filter(
            $afterReeval->items,
            static fn (array $item): bool => $item['target_id'] === self::CONTRACT_BLOB_ID,
        ))[0];
        self::assertSame('pending_eval', $contractItem['state']);
    }

    public function testS04RefusesS3PurgeInsideActiveDatabaseTransaction(): void
    {
        $store = new InMemoryErasureAndHoldStore();
        $s3 = new InMemoryS3ObjectDeletion();
        $openTxDb = $this->createMock(ConnectionInterface::class);
        $openTxDb->method('transactionLevel')->willReturn(1);

        $service = new CryptoShreddingAndPitrPurgeService(
            $store,
            $store,
            $s3,
            new Rkn179ActGenerator(),
            $openTxDb,
        );

        try {
            $_ = $service->processPendingPurges(new DateTimeImmutable('2026-12-12T00:00:00+00:00'), '0/2000000');
            self::fail('Expected S04 transaction_active_during_io rejection.');
        } catch (DomainProblem $problem) {
            self::assertSame(503, $problem->httpStatus());
            self::assertSame('files.transaction_active_during_io', $problem->errorCode);
            self::assertSame(0, $s3->deleteCalls);
        }
    }

    public function testMigrationEnforcesNoDeletePolicyRlsAndSodCheckAndGinIndex(): void
    {
        $migrationPath = dirname(__DIR__, 5)
            .'/apps/files/database/migrations/2026_12_04_000001_create_files_legal_holds_erasure_and_blob_pointers.php';
        self::assertFileExists($migrationPath);
        $sqlSource = (string) file_get_contents($migrationPath);

        // No FOR DELETE RLS policy on files.legal_holds, and DELETE revoked + trigger guard
        self::assertStringNotContainsString('FOR DELETE ON files.legal_holds', $sqlSource);
        self::assertStringNotContainsString('FOR ALL TO office_files_maintenance', $sqlSource);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE ON TABLE files.legal_holds TO office_files_runtime, office_files_worker', $sqlSource);
        self::assertStringContainsString('CONSTRAINT chk_legal_hold_sod CHECK', $sqlSource);
        self::assertStringContainsString('released_by_user_id <> placed_by_user_id', $sqlSource);
        self::assertStringContainsString('BEFORE DELETE ON files.legal_holds', $sqlSource);
        self::assertStringContainsString('USING gin (subject_person_ids)', $sqlSource);
        self::assertStringContainsString("forTable('erasure_jobs')", $sqlSource);
        self::assertStringContainsString("forTable('erasure_job_items')", $sqlSource);
    }

    private function makeContext(string $actorId, ?string $idempotencyKey): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: UuidV7::fromString('01950000-0000-7000-8000-000000000099'),
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'addon:compliance_archive'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000200'),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }
}

final class InMemoryS3ObjectDeletion implements BlobObjectDeletion
{
    /** @var array<string, string> */
    public array $objects = [];
    public int $deleteCalls = 0;
    public int $existsCalls = 0;

    public function delete(BlobDeletion $blob): void
    {
        ++$this->deleteCalls;
        unset($this->objects[$blob->objectKey.'@'.$blob->version]);
    }

    public function exists(BlobDeletion $blob): bool
    {
        ++$this->existsCalls;

        return isset($this->objects[$blob->objectKey.'@'.$blob->version]);
    }
}

final class InMemoryErasureAndHoldStore implements LegalHoldRepository, ErasureJobRepository
{
    /** @var array<string, array<string, mixed>> */
    public array $blobPointers = [];

    /** @var array<string, array<string, mixed>> */
    public array $holds = [];

    /** @var array<string, array<string, mixed>> */
    public array $jobs = [];

    /** @var array<string, array<string, mixed>> */
    public array $items = [];

    private int $seq = 0;

    public function seedBlobPointer(string $id, string $companyId, array $subjectIds, string $s3Key, string $s3Version): void
    {
        $this->blobPointers[$id] = [
            'id' => $id,
            'account_id' => '01950000-0000-7000-8000-000000000001',
            'company_id' => $companyId,
            'blob_id' => $id,
            'subject_person_ids' => $subjectIds,
            'dek_wrapped' => 'wrapped-dek-bytes',
            'dek_shred_lsn' => null,
            's3_disk' => 's3',
            's3_object_key' => $s3Key,
            's3_version_id' => $s3Version,
            'custody_verified_at' => '2026-12-04T06:00:00+00:00',
            'search_hidden' => false,
        ];
    }

    public function blocksDeletion(string $company, string $drive, array $nodes): bool
    {
        return false;
    }

    public function place(ScopeContext $scope, LegalHoldPlacement $hold): string
    {
        return '01950000-0000-7000-8000-000000000999';
    }

    public function placeHold(
        string $accountId,
        string $companyId,
        string $scopeType,
        string $scopeId,
        string $holdCategory,
        string $legalBasisCode,
        string $reason,
        string $placedByUserId,
        ?DateTimeImmutable $retainUntil = null,
        ?string $externalRef = null,
    ): array {
        $id = sprintf('01950000-0000-7000-8000-%012x', ++$this->seq);
        $this->holds[$id] = [
            'id' => $id,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'hold_category' => $holdCategory,
            'legal_basis_code' => $legalBasisCode,
            'reason' => $reason,
            'status' => 'active',
            'placed_by_user_id' => $placedByUserId,
            'retain_until' => $retainUntil?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
        ];

        return $this->holds[$id];
    }

    public function evaluateBatch(string $accountId, string $companyId, array $targets): array
    {
        $out = [];
        foreach ($targets as $target) {
            $key = $target['target_type'].':'.$target['target_id'];
            $holdIds = [];
            $cats = [];
            foreach ($this->holds as $hold) {
                if ($hold['status'] === 'active' && $hold['scope_id'] === $target['target_id']) {
                    $holdIds[] = $hold['id'];
                    $cats[] = $hold['hold_category'];
                }
            }
            $out[$key] = [
                'held' => $holdIds !== [],
                'hold_ids' => $holdIds,
                'hold_categories' => $cats,
                'max_retain_until' => null,
            ];
        }

        return $out;
    }

    public function findHoldById(string $accountId, string $companyId, string $holdId): ?array
    {
        return $this->holds[$holdId] ?? null;
    }

    public function releaseHold(
        string $accountId,
        string $companyId,
        string $holdId,
        string $releasedByUserId,
        string $dualControlApproverId,
        string $releaseReason,
    ): array {
        $this->holds[$holdId]['status'] = 'released';
        $this->holds[$holdId]['released_by_user_id'] = $releasedByUserId;
        $this->holds[$holdId]['dual_control_approver_id'] = $dualControlApproverId;
        $this->holds[$holdId]['release_reason'] = $releaseReason;
        $this->holds[$holdId]['released_at'] = '2026-12-12T00:00:00+00:00';

        return $this->holds[$holdId];
    }

    public function findSubjectTargets(string $accountId, string $subjectPersonId): array
    {
        $out = [];
        foreach ($this->blobPointers as $bp) {
            if ($bp['dek_shred_lsn'] === null && in_array($subjectPersonId, $bp['subject_person_ids'], true)) {
                $out[] = [
                    'target_type' => 'blob_pointer',
                    'target_id' => $bp['id'],
                    'company_id' => $bp['company_id'],
                    'node_id' => null,
                ];
            }
        }

        return $out;
    }

    public function findByOrchestratorRunId(string $accountId, string $orchestratorRunId): ?array
    {
        foreach ($this->jobs as $job) {
            if ($job['orchestrator_run_id'] === $orchestratorRunId) {
                return $this->findById($accountId, $job['id']);
            }
        }

        return null;
    }

    public function findById(string $accountId, string $erasureJobId): ?array
    {
        if (! isset($this->jobs[$erasureJobId])) {
            return null;
        }
        $job = $this->jobs[$erasureJobId];
        $job['items'] = array_values(array_filter(
            $this->items,
            static fn (array $item): bool => $item['erasure_job_id'] === $erasureJobId,
        ));

        return $job;
    }

    public function hasActiveJobForSubject(string $accountId, string $subjectPersonId): bool
    {
        foreach ($this->jobs as $job) {
            if ($job['subject_person_id'] === $subjectPersonId
                && in_array($job['state'], ['awaiting_pitr_horizon', 's3_purging'], true)) {
                return true;
            }
        }

        return false;
    }

    public function createJobWithItems(array $jobData, array $items): array
    {
        $jobId = sprintf('01950000-0000-7000-9000-%012x', ++$this->seq);
        $this->jobs[$jobId] = $jobData + [
            'id' => $jobId,
            'pitr_safe_after' => null,
            'rkn179_log_extract' => null,
            'rkn179_act_node_id' => null,
            'completed_at' => null,
        ];
        foreach ($items as $item) {
            $itemId = sprintf('01950000-0000-7000-9100-%012x', ++$this->seq);
            $this->items[$itemId] = [
                'id' => $itemId,
                'account_id' => $jobData['account_id'],
                'erasure_job_id' => $jobId,
                'target_type' => $item['target_type'],
                'target_id' => $item['target_id'],
                'state' => 'pending_eval',
                'blocking_hold_ids' => [],
                'dek_shred_lsn' => null,
                'purged_at' => null,
            ];
        }

        return $this->jobs[$jobId];
    }

    public function shredPhase1InTransaction(
        string $accountId,
        string $erasureJobId,
        array $shredTargets,
        array $blockedItems,
        ?DateTimeImmutable $pitrSafeAfter,
    ): array {
        $lsn = '0/1000000';
        $shredIds = array_column($shredTargets, 'target_id');
        $blockedById = [];
        foreach ($blockedItems as $b) {
            $blockedById[$b['target_id']] = $b['blocking_hold_ids'];
        }

        foreach ($this->items as $itemId => $item) {
            if ($item['erasure_job_id'] !== $erasureJobId) {
                continue;
            }
            $tid = $item['target_id'];
            if (in_array($tid, $shredIds, true)) {
                $this->items[$itemId]['state'] = 'dek_shredded';
                $this->items[$itemId]['dek_shred_lsn'] = $lsn;
                if (isset($this->blobPointers[$tid])) {
                    $this->blobPointers[$tid]['dek_wrapped'] = null;
                    $this->blobPointers[$tid]['dek_shred_lsn'] = $lsn;
                    $this->blobPointers[$tid]['subject_person_ids'] = [];
                    $this->blobPointers[$tid]['search_hidden'] = true;
                }
            } elseif (isset($blockedById[$tid])) {
                $this->items[$itemId]['state'] = 'blocked_by_legal_hold';
                $this->items[$itemId]['blocking_hold_ids'] = $blockedById[$tid];
                if (isset($this->blobPointers[$tid])) {
                    $this->blobPointers[$tid]['search_hidden'] = true;
                }
            }
        }

        $this->jobs[$erasureJobId]['state'] = $shredIds !== [] ? 'awaiting_pitr_horizon' : 'blocked_by_legal_hold';
        $this->jobs[$erasureJobId]['pitr_safe_after'] = $pitrSafeAfter?->format(DATE_ATOM);

        return $this->jobs[$erasureJobId] + ['dek_shred_lsn' => $lsn];
    }

    public function claimPitrReadyItems(DateTimeImmutable $now, string $pitrOldestRecoverableLsn, int $limit = 100): array
    {
        $claimed = [];
        foreach ($this->items as $item) {
            if ($item['state'] !== 'dek_shredded') {
                continue;
            }
            $job = $this->jobs[$item['erasure_job_id']];
            $bp = $this->blobPointers[$item['target_id']];
            $claimed[] = [
                'item_id' => $item['id'],
                'account_id' => $item['account_id'],
                'erasure_job_id' => $item['erasure_job_id'],
                'target_type' => $item['target_type'],
                'target_id' => $item['target_id'],
                'dek_shred_lsn' => $item['dek_shred_lsn'],
                'pitr_safe_after' => $job['pitr_safe_after'],
                'blob_id' => $bp['blob_id'],
                'company_id' => $bp['company_id'],
                's3_disk' => $bp['s3_disk'],
                's3_object_key' => $bp['s3_object_key'],
                's3_version_id' => $bp['s3_version_id'],
                'custody_verified_at' => $bp['custody_verified_at'],
            ];
        }

        return array_slice($claimed, 0, $limit);
    }

    public function markItemS3Purged(string $accountId, string $itemId, DateTimeImmutable $purgedAt): void
    {
        $this->items[$itemId]['state'] = 's3_purged';
        $this->items[$itemId]['purged_at'] = $purgedAt->format(DATE_ATOM);
    }

    public function completeJobWithRkn179(
        string $accountId,
        string $erasureJobId,
        array $logExtractJsonb,
        string $actNodeId,
        DateTimeImmutable $completedAt,
    ): array {
        $hasBlocked = false;
        foreach ($this->items as $item) {
            if ($item['erasure_job_id'] === $erasureJobId && $item['state'] === 'blocked_by_legal_hold') {
                $hasBlocked = true;
            }
        }
        $this->jobs[$erasureJobId]['state'] = $hasBlocked ? 'partially_completed_blocked_by_hold' : 'completed';
        $this->jobs[$erasureJobId]['rkn179_log_extract'] = $logExtractJsonb;
        $this->jobs[$erasureJobId]['rkn179_act_node_id'] = $actNodeId;
        $this->jobs[$erasureJobId]['completed_at'] = $completedAt->format(DATE_ATOM);

        return $this->jobs[$erasureJobId];
    }

    public function requeueBlockedItemsOnHoldReleased(string $accountId, string $holdId): int
    {
        $count = 0;
        foreach ($this->items as $itemId => $item) {
            if ($item['state'] === 'blocked_by_legal_hold' && in_array($holdId, $item['blocking_hold_ids'], true)) {
                $this->items[$itemId]['state'] = 'pending_eval';
                $this->items[$itemId]['blocking_hold_ids'] = [];
                ++$count;
            }
        }

        return $count;
    }
}
