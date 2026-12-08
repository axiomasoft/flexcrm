<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Feature;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Writer\OutboxWriter;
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
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\PgErasureJobRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgLegalHoldRepository;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class Erasure152FzVs402FzPitrS12Test extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string OTHER_COMPANY_ID = '01950000-0000-7000-8000-000000000009';
    private const string SUBJECT_ID = '01950000-0000-7000-8000-000000000010';
    private const string PLACER_ID = '01950000-0000-7000-8000-000000000020';
    private const string RELEASER_ID = '01950000-0000-7000-8000-000000000021';
    private const string APPROVER_ID = '01950000-0000-7000-8000-000000000022';
    private const string CONTRACT_BLOB_ID = '01950000-0000-7000-8000-000000000031';
    private const string QUESTIONNAIRE_BLOB_ID = '01950000-0000-7000-8000-000000000032';
    private const string DIRECT_NODE_ID = '01950000-0000-7000-8000-000000000033';
    private const string DIRECT_NODE_BLOB_ID = '01950000-0000-7000-8000-000000000034';
    private const string OTHER_COMPANY_BLOB_ID = '01950000-0000-7000-8000-000000000035';

    /** @param list<string> $expectedShreddedIds */
    #[DataProvider('subjectInventoryCases')]
    public function testSubjectErasureUsesTheActionInventory(string $seededSubjectId, string $expectedState, array $expectedShreddedIds): void
    {
        $store = new InMemoryErasureAndHoldStore();
        $store->seedBlobPointer(self::QUESTIONNAIRE_BLOB_ID, self::COMPANY_ID, [$seededSubjectId], 's3/anketa.enc', 'v1-anketa');
        $request = new RequestNodesErasureAction($store, $store, new FlexCrmSubjectEnumerator());
        $runId = '01950000-0000-7000-8000-000000000500';

        $result = $request->execute(
            new RequestNodesErasureInput(
                orchestratorRunId: $runId,
                subjectPersonId: self::SUBJECT_ID,
                legalBasis: '152fz_art21_ch3',
                statutoryDeadlineAt: '2026-12-18T00:00:00+00:00',
            ),
            $this->makeContext(self::PLACER_ID, $runId),
            new DateTimeImmutable('2026-12-04T07:00:00+00:00'),
        );

        self::assertSame($expectedState, $result->state);
        self::assertSame($expectedState, $store->findByOrchestratorRunId(self::ACCOUNT_ID, $runId)['state'] ?? null);
        self::assertSame($expectedShreddedIds, $result->shreddedTargetIds);
    }

    /** @return array<string, array{string, string, list<string>}> */
    public static function subjectInventoryCases(): array
    {
        return [
            'matching blob' => [self::SUBJECT_ID, 'awaiting_pitr_horizon', [self::QUESTIONNAIRE_BLOB_ID]],
            'no matching blob' => [self::PLACER_ID, 'nothing_matched', []],
        ];
    }

    public function testAclOnlyEnumeratorRequiresAnInventorySourceForErasure(): void
    {
        $enumerator = new FlexCrmSubjectEnumerator();

        self::assertContains(
            ['kind' => 'org_user', 'id' => self::PLACER_ID],
            $enumerator->enumerate($this->makeContext(self::PLACER_ID, null)),
        );

        $this->expectException(LogicException::class);
        $_ = $enumerator->enumerateDataSubjectTargets(self::ACCOUNT_ID, self::SUBJECT_ID);
    }

    #[DataProvider('missingPurgeProofCases')]
    public function testPitrPurgeRetainsTheVersionWhenProofIsIncomplete(?string $disk, ?string $omittedHoldTarget): void
    {
        $store = new InMemoryErasureAndHoldStore();
        $s3 = new InMemoryS3ObjectDeletion();
        $s3->objects['s3/anketa.enc@v1-anketa'] = 'encrypted-anketa';
        $store->seedBlobPointer(self::QUESTIONNAIRE_BLOB_ID, self::COMPANY_ID, [self::SUBJECT_ID], 's3/anketa.enc', 'v1-anketa', self::DIRECT_NODE_ID);

        $now = new DateTimeImmutable('2026-12-04T07:00:00+00:00');
        $runId = '01950000-0000-7000-8000-000000000500';
        $request = new RequestNodesErasureAction($store, $store, new FlexCrmSubjectEnumerator());
        $job = $request->execute(
            new RequestNodesErasureInput(
                orchestratorRunId: $runId,
                subjectPersonId: self::SUBJECT_ID,
                legalBasis: '152fz_art21_ch3',
                statutoryDeadlineAt: '2026-12-18T00:00:00+00:00',
                pitrHorizonHours: 1,
            ),
            $this->makeContext(self::PLACER_ID, $runId),
            $now,
        );
        self::assertSame([self::QUESTIONNAIRE_BLOB_ID], $job->shreddedTargetIds);

        $store->blobPointers[self::QUESTIONNAIRE_BLOB_ID]['s3_disk'] = $disk;
        $store->omitHoldEvaluationFor = $omittedHoldTarget;
        $purge = (new CryptoShreddingAndPitrPurgeService($store, $store, $s3))
            ->processPendingPurges($now->modify('+2 hours'), '0/2000000');

        self::assertSame(0, $purge->purgedCount);
        self::assertSame(1, $purge->skippedByS12Barrier);
        self::assertSame([], $s3->calls);
        self::assertSame('encrypted-anketa', $s3->objects['s3/anketa.enc@v1-anketa'] ?? null);
        $pending = $store->findById(self::ACCOUNT_ID, $job->erasureJobId);
        self::assertSame('awaiting_pitr_horizon', $pending['state'] ?? null);
        self::assertSame('dek_shredded', $pending['items'][0]['state'] ?? null);
        self::assertArrayNotHasKey('claim_lease_token', $pending['items'][0]);
    }

    /** @return array<string, array{?string, ?string}> */
    public static function missingPurgeProofCases(): array
    {
        return [
            'legacy disk' => ['s3', null],
            'blank disk' => ['', null],
            'absent disk' => [null, null],
            'missing live LegalHold result for linked node' => ['vaulter_s3', 'node:'.self::DIRECT_NODE_ID],
        ];
    }

    public function testEndToEnd152FzVs402FzTwoPhaseErasurePitrS12BarrierAndRkn179(): void
    {
        $store = new InMemoryErasureAndHoldStore();
        $s3 = new InMemoryS3ObjectDeletion();
        $jcs = new JcsCanonicalizer();
        $now = new DateTimeImmutable('2026-12-04T07:00:00+00:00');

        // Seed 3 subject documents across 2 companies + 1 explicit node-targeted blob:
        // (1) contract in COMPANY_ID under 402-FZ
        // (2) free questionnaire in COMPANY_ID
        // (3) cross-company contract in OTHER_COMPANY_ID under 402-FZ
        // (4) direct node-targeted blob in COMPANY_ID
        $store->seedBlobPointer(self::CONTRACT_BLOB_ID, self::COMPANY_ID, [self::SUBJECT_ID], 's3/contract.enc', 'v1-contract');
        $store->seedBlobPointer(self::QUESTIONNAIRE_BLOB_ID, self::COMPANY_ID, [self::SUBJECT_ID], 's3/anketa.enc', 'v1-anketa');
        $store->seedBlobPointer(self::OTHER_COMPANY_BLOB_ID, self::OTHER_COMPANY_ID, [self::SUBJECT_ID], 's3/other-contract.enc', 'v1-other');
        $store->seedBlobPointer(self::DIRECT_NODE_BLOB_ID, self::COMPANY_ID, [], 's3/direct-node.enc', 'v1-node', self::DIRECT_NODE_ID);

        $s3->objects['s3/contract.enc@v1-contract'] = 'encrypted-contract';
        $s3->objects['s3/anketa.enc@v1-anketa'] = 'encrypted-anketa';
        $s3->objects['s3/anketa.enc@unverified-version'] = 'unverified-anketa';
        $s3->objects['s3/other-contract.enc@v1-other'] = 'encrypted-other';
        $s3->objects['s3/direct-node.enc@v1-node'] = 'encrypted-node';

        $placeHold = new PlaceLegalHoldAction($store, $jcs);

        // Place hold in COMPANY_ID
        $retainUntil = $now->modify('+5 years');
        $placeReason1 = 'Accounting contract retention mandatory under 402-FZ Art. 29.';
        $placeDigest1 = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'scope_type' => 'node',
            'scope_id' => self::CONTRACT_BLOB_ID,
            'hold_category' => '402fz_accounting_primary',
            'legal_basis_code' => 'fz402_art29',
            'reason' => $placeReason1,
            'retain_until' => $retainUntil->format(DATE_ATOM),
            'external_ref' => null,
        ]))->value;
        $placeTicket1 = 'at1:place-contract-001';
        $store->issueTicket(self::ACCOUNT_ID, self::PLACER_ID, 'files.legal_hold.place', $placeDigest1, $placeTicket1, $now->modify('+5 minutes'));

        $holdOut = $placeHold->execute(
            new PlaceLegalHoldInput(
                scopeType: 'node',
                scopeId: self::CONTRACT_BLOB_ID,
                holdCategory: '402fz_accounting_primary',
                legalBasisCode: 'fz402_art29',
                reason: $placeReason1,
                retentionYears: 5,
                confirmationToken: $placeTicket1,
            ),
            $this->makeContext(self::PLACER_ID, 'idem-place-contract-001'),
            $now,
        );

        // Place cross-company hold in OTHER_COMPANY_ID
        $placeReason2 = 'Cross-company accounting hold mandatory under 402-FZ Art. 29.';
        $placeDigest2 = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::OTHER_COMPANY_ID,
            'scope_type' => 'node',
            'scope_id' => self::OTHER_COMPANY_BLOB_ID,
            'hold_category' => '402fz_accounting_primary',
            'legal_basis_code' => 'fz402_art29',
            'reason' => $placeReason2,
            'retain_until' => $retainUntil->format(DATE_ATOM),
            'external_ref' => null,
        ]))->value;
        $placeTicket2 = 'at1:place-other-001';
        $store->issueTicket(self::ACCOUNT_ID, self::PLACER_ID, 'files.legal_hold.place', $placeDigest2, $placeTicket2, $now->modify('+5 minutes'));

        $otherHoldOut = $placeHold->execute(
            new PlaceLegalHoldInput(
                scopeType: 'node',
                scopeId: self::OTHER_COMPANY_BLOB_ID,
                holdCategory: '402fz_accounting_primary',
                legalBasisCode: 'fz402_art29',
                reason: $placeReason2,
                retentionYears: 5,
                confirmationToken: $placeTicket2,
            ),
            $this->makeContext(self::PLACER_ID, 'idem-place-other-001', self::OTHER_COMPANY_ID),
            $now,
        );
        self::assertSame('active', $otherHoldOut->status);

        $enumerator = new FlexCrmSubjectEnumerator(erasureJobs: $store);
        $requestErasure = new RequestNodesErasureAction($store, $store, $enumerator, $jcs);
        $erasureConsumer = new FilesErasureOrchestrationConsumer($requestErasure);

        $runId = '01950000-0000-7000-8000-000000000500';
        $outbox = new OutboxWriter(jcs: $jcs);
        $subject = EntityRef::of('crm.contact', self::SUBJECT_ID);
        $erasureConsumer->handle($this->makeDelivery('01950000-0000-7000-8000-000000000511', $outbox->buildEnvelope(
            eventId: '01950000-0000-7000-8000-000000000501',
            eventType: 'core.entity.erasure_requested.v1',
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'company',
            originScopeId: self::COMPANY_ID,
            actorType: 'human',
            actorId: self::PLACER_ID,
            activeRoleId: '01950000-0000-7000-8000-000000000099',
            orderingKey: 'entity:'.$subject->toUrn(),
            orderingSeq: 1,
            revision: 0,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            payload: [
                'entity_type' => $subject->type->value,
                'entity_id' => $subject->id->value,
                'entity_urn' => $subject->toUrn(),
                'company_id' => self::COMPANY_ID,
                'erasure_request_id' => $runId,
                'subject_person_id' => self::SUBJECT_ID,
                'node_ids' => [self::DIRECT_NODE_ID],
                'legal_basis' => '152fz_art21_ch3',
                'deadline_at' => '2026-12-18T00:00:00+00:00',
            ],
            schemaVersion: 1,
            occurredAt: $now,
        )));

        $job = $store->findByOrchestratorRunId(self::ACCOUNT_ID, $runId);
        self::assertNotNull($job);
        self::assertSame('awaiting_pitr_horizon', $job['state']);

        // Replay with divergent payload on same orchestrator_run_id -> 409 idempotency_payload_mismatch
        try {
            $_ = $requestErasure->execute(
                new RequestNodesErasureInput(
                    orchestratorRunId: $runId,
                    subjectPersonId: self::SUBJECT_ID,
                    legalBasis: 'conflicting_legal_basis',
                    statutoryDeadlineAt: '2026-12-18T00:00:00+00:00',
                    nodeIds: [self::DIRECT_NODE_ID],
                ),
                $this->makeContext(self::PLACER_ID, $runId),
                $now,
            );
            self::fail('Expected 409 idempotency_payload_mismatch for divergent erasure replay.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('files.idempotency_payload_mismatch', $problem->errorCode);
        }

        // Contract & cross-company contract: blocked_by_legal_hold, DEK & S3 preserved, hidden from search/AI
        foreach ([self::CONTRACT_BLOB_ID, self::OTHER_COMPANY_BLOB_ID] as $heldId) {
            $bp = $store->blobPointers[$heldId];
            self::assertNotNull($bp['dek_wrapped']);
            self::assertTrue($bp['search_hidden']);
        }
        self::assertArrayHasKey('s3/contract.enc@v1-contract', $s3->objects);
        self::assertArrayHasKey('s3/other-contract.enc@v1-other', $s3->objects);

        // Questionnaire AND direct node-targeted blob: Phase 1 DEK crypto-shredded immediately
        foreach ([self::QUESTIONNAIRE_BLOB_ID, self::DIRECT_NODE_BLOB_ID] as $shredId) {
            $bp = $store->blobPointers[$shredId];
            self::assertNull($bp['dek_wrapped']);
            self::assertSame('0/1000000', $bp['dek_shred_lsn']);
            self::assertTrue($bp['search_hidden']);
        }

        $purgeService = new CryptoShreddingAndPitrPurgeService($store, $store, $s3);

        self::assertIsString($job['pitr_safe_after']);
        $pitrSafeAfter = new DateTimeImmutable($job['pitr_safe_after']);

        // NEGATIVE S12: Before pitr_safe_after -> 0 calls to S3 DeleteObject
        $beforeHorizon = $pitrSafeAfter->modify('-1 hour');
        $earlyResult = $purgeService->processPendingPurges($beforeHorizon, '0/2000000');
        self::assertSame(0, $earlyResult->purgedCount);
        self::assertSame(0, $s3->deleteCalls);
        self::assertArrayHasKey('s3/anketa.enc@v1-anketa', $s3->objects);

        // NEGATIVE S12: Even after pitr_safe_after, if cluster pitr_oldest_recoverable_lsn <= dek_shred_lsn -> 0 calls
        $afterHorizon = $pitrSafeAfter->modify('+1 hour');
        $unrecoveredResult = $purgeService->processPendingPurges($afterHorizon, '0/1000000');
        self::assertSame(0, $unrecoveredResult->purgedCount);
        self::assertSame(0, $s3->deleteCalls);

        // NEGATIVE S12 (B09 Proof #1): Mismatched custody_receipt_version_id blocks S3 DeleteObject (fail-closed)
        $store->blobPointers[self::QUESTIONNAIRE_BLOB_ID]['custody_receipt_version_id'] = 'stale-version';
        $store->blobPointers[self::DIRECT_NODE_BLOB_ID]['custody_receipt_version_id'] = null;
        $badCustodyResult = $purgeService->processPendingPurges($afterHorizon, '0/2000000');
        self::assertSame(0, $badCustodyResult->purgedCount);
        self::assertSame(0, $s3->deleteCalls);
        // Leases must be released back to dek_shredded
        foreach ($store->items as $it) {
            if (in_array($it['target_id'], [self::QUESTIONNAIRE_BLOB_ID, self::DIRECT_NODE_ID], true)) {
                self::assertSame('dek_shredded', $it['state']);
            }
        }

        // Restore valid custody receipt versions
        $store->blobPointers[self::QUESTIONNAIRE_BLOB_ID]['custody_receipt_version_id'] = 'v1-anketa';
        $store->blobPointers[self::DIRECT_NODE_BLOB_ID]['custody_receipt_version_id'] = 'v1-node';

        // POSITIVE: Once NOW() > pitr_safe_after AND pitr_oldest_recoverable_lsn > dek_shred_lsn AND custody matches
        // -> S3 DeleteObject + HeadObject=404 -> s3_purged + persisted RKN 179 act + files.erasure.completed.v1
        $purgedResult = $purgeService->processPendingPurges($afterHorizon, '0/2000000');
        self::assertSame(2, $purgedResult->purgedCount);
        self::assertSame(2, $s3->deleteCalls);
        self::assertSame(2, $s3->existsCalls);
        self::assertSame([
            'delete:s3/anketa.enc@v1-anketa',
            'head:s3/anketa.enc@v1-anketa',
            'delete:s3/direct-node.enc@v1-node',
            'head:s3/direct-node.enc@v1-node',
        ], $s3->calls);
        self::assertArrayNotHasKey('s3/anketa.enc@v1-anketa', $s3->objects);
        self::assertSame('unverified-anketa', $s3->objects['s3/anketa.enc@unverified-version'] ?? null);
        self::assertArrayNotHasKey('s3/direct-node.enc@v1-node', $s3->objects);
        self::assertArrayHasKey('s3/contract.enc@v1-contract', $s3->objects);
        self::assertArrayHasKey('s3/other-contract.enc@v1-other', $s3->objects);
        self::assertSame(['files.erasure.completed.v1'], $purgedResult->outboxEvents);
        self::assertContains('files.erasure.completed.v1', $store->outboxEvents);
        self::assertCount(1, $store->rknActs);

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
        self::assertArrayHasKey($status->rkn179ActNodeId, $store->rknActs);

        // Release legal hold by another actor -> consume #[\NoDiscard] return -> LegalHoldReleasedReevalConsumer -> pending_eval
        $releaseHold = new ReleaseLegalHoldAction($store, $jcs);
        $releaseReason = 'Statutory retention period elapsed and verified by compliance.';
        $releaseDigest = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => self::ACCOUNT_ID,
            'hold_id' => $holdOut->legalHoldId,
            'dual_control_approver_id' => self::APPROVER_ID,
            'release_reason' => $releaseReason,
        ]))->value;
        $releaseTicket = 'at1:release-contract-002';
        $store->issueTicket(self::ACCOUNT_ID, self::RELEASER_ID, 'files.legal_hold.release', $releaseDigest, $releaseTicket, $afterHorizon->modify('+5 minutes'));

        $releaseOut = $releaseHold->execute(
            new ReleaseLegalHoldInput(
                holdId: $holdOut->legalHoldId,
                dualControlApproverId: self::APPROVER_ID,
                releaseReason: $releaseReason,
                confirmationToken: $releaseTicket,
            ),
            $this->makeContext(self::RELEASER_ID, 'idem-release-contract-002'),
            $afterHorizon,
        );
        self::assertSame('released', $releaseOut->status);
        self::assertSame('files.legal_hold.released.v1', $releaseOut->outboxEvent);

        $reeval = new LegalHoldReleasedReevalConsumer($store);
        $reeval->handle($this->makeDelivery('01950000-0000-7000-8000-000000000512', $outbox->buildEnvelope(
            eventId: '01950000-0000-7000-8000-000000000502',
            eventType: 'files.legal_hold.released.v1',
            producerCell: 'files',
            routingScope: 'intra_account',
            accountId: self::ACCOUNT_ID,
            scopeId: self::COMPANY_ID,
            originScopeType: 'entity',
            originScopeId: $holdOut->legalHoldId,
            actorType: 'human',
            actorId: self::RELEASER_ID,
            activeRoleId: '01950000-0000-7000-8000-000000000099',
            orderingKey: 'files:legal_hold:'.$holdOut->legalHoldId,
            orderingSeq: 2,
            revision: 2,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            payload: [
                'legal_hold_id' => $holdOut->legalHoldId,
                'account_id' => self::ACCOUNT_ID,
                'company_id' => self::COMPANY_ID,
                'scope_type' => 'node',
                'scope_id' => self::CONTRACT_BLOB_ID,
                'released_by_user_id' => self::RELEASER_ID,
                'dual_control_approver_id' => self::APPROVER_ID,
                'released_at' => $afterHorizon->format(DATE_ATOM),
            ],
            schemaVersion: 1,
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

    public function testRkn179ActGeneratorFailsClosedWithoutPersistentActNodeWriter(): void
    {
        $generator = new Rkn179ActGenerator();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('persistent actNodeWriter');
        $_ = $generator->generate(
            ['id' => '01950000-0000-7000-8000-000000000900', 'account_id' => self::ACCOUNT_ID],
            [],
            [],
            new DateTimeImmutable('2026-12-04T07:00:00+00:00'),
        );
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
            null,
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

        self::assertStringNotContainsString('FOR DELETE ON files.legal_holds', $sqlSource);
        self::assertStringNotContainsString('FOR ALL TO office_files_maintenance', $sqlSource);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE ON TABLE files.legal_holds TO office_files_runtime, office_files_worker', $sqlSource);
        self::assertStringContainsString('CONSTRAINT chk_legal_hold_sod CHECK', $sqlSource);
        self::assertStringContainsString("status <> 'released' AND released_by_user_id IS NULL", $sqlSource);
        self::assertStringContainsString('released_by_user_id <> placed_by_user_id', $sqlSource);
        self::assertStringContainsString('BEFORE DELETE ON files.legal_holds', $sqlSource);
        self::assertStringContainsString('USING gin (subject_person_ids)', $sqlSource);
        self::assertStringContainsString('custody_receipt_version_id', $sqlSource);
        self::assertStringContainsString('claim_lease_token', $sqlSource);
        self::assertStringContainsString("forTable('erasure_jobs')", $sqlSource);
        self::assertStringContainsString("forTable('erasure_job_items')", $sqlSource);
    }

    #[Group('live-postgres')]
    public function testLivePostgres19MigrationRlsSodOutboxS12BarrierAndWorkerFencing(): void
    {
        [$dsn, $runtimePass, $workerPass, $migratorPass] = $this->resolveLivePgConfig();

        $archiverPass = getenv('FLEXCRM_DB_PASSWORD_FLEXCRM_ARCHIVER');
        self::assertIsString($archiverPass);
        self::assertNotSame('', $archiverPass);

        $migratorPdo = new PDO($dsn, 'office_files_migrator', $migratorPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $runtimePdo = new PDO($dsn, 'office_files_runtime', $runtimePass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $workerPdo = new PDO($dsn, 'office_files_worker', $workerPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        self::assertStringEndsWith('_test', (string) $runtimePdo->query('SELECT current_database()')->fetchColumn());
        self::assertGreaterThanOrEqual(190000, (int) $runtimePdo->query('SHOW server_version_num')->fetchColumn());
        self::assertSame('office_files_runtime', $runtimePdo->query('SELECT current_user')->fetchColumn());
        self::assertSame('office_files_worker', $workerPdo->query('SELECT current_user')->fetchColumn());

        $this->ensureLiveErasureSchema($this->wrapPdoAsConnection($migratorPdo));

        $runtimeDb = $this->wrapConnectionAsManager($this->wrapPdoAsConnection($runtimePdo));
        $workerConnection = $this->wrapPdoAsConnection($workerPdo);
        $workerDb = $this->wrapConnectionAsManager($workerConnection);

        $otherWorkerPdo = new PDO($dsn, 'office_files_worker', $workerPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $otherWorker = new PgErasureJobRepository($this->wrapConnectionAsManager($this->wrapPdoAsConnection($otherWorkerPdo)));
        $archiver = new PDO($dsn, 'flexcrm_archiver', $archiverPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertSame('flexcrm_archiver', $archiver->query('SELECT current_user')->fetchColumn());

        $accountId = (string) Str::uuid7();
        $companyA = (string) Str::uuid7();
        $companyB = (string) Str::uuid7();
        $subjectId = (string) Str::uuid7();
        $placerId = (string) Str::uuid7();
        $releaserId = (string) Str::uuid7();
        $approverId = (string) Str::uuid7();
        $roleId = (string) Str::uuid7();

        $heldBlobId = (string) Str::uuid7();
        $freeBlobId = (string) Str::uuid7();
        $nodeId = (string) Str::uuid7();
        $nodeBlobId = (string) Str::uuid7();
        $crossCompanyBlobId = (string) Str::uuid7();
        $driveId = (string) Str::uuid7();
        $rootNodeId = (string) Str::uuid7();
        $folderId = (string) Str::uuid7();
        $childNodeId = (string) Str::uuid7();
        $childBlobId = (string) Str::uuid7();

        $events = static function (string $eventType) use ($archiver, $accountId): array {
            $statement = $archiver->prepare(<<<'SQL'
                SELECT payload_jcs
                FROM integration.events
                WHERE account_id = ?::uuid AND producer_cell = 'files' AND event_type = ?
                SQL);
            $statement->execute([$accountId, $eventType]);

            return array_map(
                static fn (string $payload): array => json_decode($payload, true, flags: JSON_THROW_ON_ERROR),
                $statement->fetchAll(PDO::FETCH_COLUMN),
            );
        };

        $inCompanyA = static function (callable $query) use ($runtimeDb, $accountId, $companyA): mixed {
            return $runtimeDb->connection()->transaction(static function (PostgresConnection $tx) use ($query, $accountId, $companyA): mixed {
                $tx->selectOne(<<<'SQL'
                    SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                           pg_catalog.set_config('flexcrm.company_id', ?, true),
                           pg_catalog.set_config('flexcrm.company_mode', 'company', true),
                           pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)
                    SQL, [$accountId, $companyA, '{'.$companyA.'}']);

                return $query($tx);
            });
        };

        $now = DateTimeImmutable::createFromTimestamp(time());
        $jcs = new JcsCanonicalizer();
        $s3 = new InMemoryS3ObjectDeletion();
        $s3->objects['s3/live-held.enc@v-live-held'] = 'cipher-held';
        $s3->objects['s3/live-cross.enc@v-live-cross'] = 'cipher-cross';
        $s3->objects['s3/live-free.enc@v-live-free'] = 'cipher-free';
        $s3->objects['s3/live-node.enc@v-live-node'] = 'cipher-node';

        // Seed test rows under runtime/worker RLS contexts
        $seedBlob = static function (
            PDO $pdo,
            string $acc,
            string $comp,
            string $blobId,
            array $subjects,
            string $s3Key,
            string $s3Ver,
            ?string $custodyVer,
            ?string $targetNodeId = null,
        ): void {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'company', true), pg_catalog.set_config('flexcrm.visible_company_ids', ?, true), pg_catalog.set_config('vaulter.tenant_id', ?, true)")
                    ->execute([$acc, $comp, '{'.$comp.'}', $comp]);
                $stmt = $pdo->prepare(<<<'SQL'
                    INSERT INTO files.blob_pointers (
                        id, account_id, company_id, blob_id, node_id, owner_cell,
                        owner_entity_type, owner_entity_id, sha256_plain, byte_size,
                        mime_type, scan_status, dek_wrapped, subject_person_ids,
                        s3_disk, s3_object_key, s3_version_id, custody_receipt_version_id, custody_verified_at
                    ) VALUES (
                        ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, 'files',
                        'files.node', ?::uuid, ?, 128,
                        'application/pdf', 'clean', decode('deadbeef', 'hex'), ?::uuid[],
                        'vaulter_s3', ?, ?, ?, clock_timestamp()
                    )
                    SQL);
                $stmt->execute([
                    $blobId,
                    $acc,
                    $comp,
                    $blobId,
                    $targetNodeId,
                    $targetNodeId ?? $blobId,
                    str_repeat('a', 64),
                    '{'.implode(',', $subjects).'}',
                    $s3Key,
                    $s3Ver,
                    $custodyVer,
                ]);
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        };

        $seedBlob($runtimePdo, $accountId, $companyA, $heldBlobId, [$subjectId], 's3/live-held.enc', 'v-live-held', 'v-live-held');
        $seedBlob($runtimePdo, $accountId, $companyA, $freeBlobId, [$subjectId], 's3/live-free.enc', 'v-live-free', 'v-live-free');
        $seedBlob($runtimePdo, $accountId, $companyA, $nodeBlobId, [], 's3/live-node.enc', 'v-live-node', 'v-live-node', $nodeId);
        $seedBlob($runtimePdo, $accountId, $companyB, $crossCompanyBlobId, [$subjectId], 's3/live-cross.enc', 'v-live-cross', 'v-live-cross');

        // Also seed v_drives / v_nodes / v_node_ancestors if Vaulter core tables exist in this DB
        $hasNodesTree = (bool) $migratorPdo->query("SELECT pg_catalog.to_regclass('files.v_node_ancestors') IS NOT NULL")->fetchColumn();
        if ($hasNodesTree) {
            $s3->objects['s3/live-child.enc@v-live-child'] = 'cipher-child';
            $runtimePdo->beginTransaction();
            try {
                $runtimePdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'company', true), pg_catalog.set_config('flexcrm.visible_company_ids', ?, true), pg_catalog.set_config('vaulter.tenant_id', ?, true)")
                    ->execute([$accountId, $companyA, '{'.$companyA.'}', $companyA]);
                $runtimePdo->prepare("INSERT INTO files.v_drives (id, tenant_id, profile, owner_type, owner_id, name, root_node_id) VALUES (?::uuid, ?::uuid, 'company', 'org_company', ?::uuid, 'Live Test Drive', ?::uuid)")
                    ->execute([$driveId, $companyA, $companyA, $rootNodeId]);
                $runtimePdo->prepare("INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, profile, kind, name, name_key) VALUES (?::uuid, ?::uuid, ?::uuid, NULL, 'company', 'folder', 'root', 'root')")
                    ->execute([$rootNodeId, $companyA, $driveId]);
                $runtimePdo->prepare("INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, profile, kind, name, name_key) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'company', 'folder', 'sub', 'sub')")
                    ->execute([$folderId, $companyA, $driveId, $rootNodeId]);
                $runtimePdo->prepare("INSERT INTO files.v_nodes (id, tenant_id, drive_id, parent_id, profile, kind, name, name_key) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'company', 'file', 'child', 'child')")
                    ->execute([$childNodeId, $companyA, $driveId, $folderId]);
                $runtimePdo->commit();
            } catch (\Throwable $e) {
                if ($runtimePdo->inTransaction()) {
                    $runtimePdo->rollBack();
                }
                throw $e;
            }
            $seedBlob($runtimePdo, $accountId, $companyA, $childBlobId, [], 's3/live-child.enc', 'v-live-child', 'v-live-child', $childNodeId);
        }

        $pgHoldRepo = new PgLegalHoldRepository($runtimeDb);
        $pgJobRepoRuntime = new PgErasureJobRepository($runtimeDb);
        $pgJobRepoWorker = new PgErasureJobRepository($workerDb);

        // Issue HITL tickets in files.hitl_confirmation_tickets & place holds via PlaceLegalHoldAction
        $issuePgTicket = static function (PDO $pdo, string $acc, string $actor, string $op, string $digest, string $token): void {
            $pdo->beginTransaction();
            try {
                $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)")->execute([$acc]);
                $pdo->prepare(<<<'SQL'
                    INSERT INTO files.hitl_confirmation_tickets (
                        id, account_id, actor_user_id, operation_id, ticket_hash, payload_digest, expires_at
                    ) VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, clock_timestamp() + interval '5 minutes')
                    SQL)->execute([(string) Str::uuid7(), $acc, $actor, $op, hash('sha256', $token), $digest]);
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        };

        $placeAction = new PlaceLegalHoldAction($pgHoldRepo, $jcs);
        $retainUntil = $now->modify('+5 years');
        $placeReason = 'Live PG 402-FZ primary accounting retention hold.';
        $placeDigestA = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => $accountId,
            'company_id' => $companyA,
            'scope_type' => 'node',
            'scope_id' => $heldBlobId,
            'hold_category' => '402fz_accounting_primary',
            'legal_basis_code' => 'fz402_art29',
            'reason' => $placeReason,
            'retain_until' => $retainUntil->format(DATE_ATOM),
            'external_ref' => null,
        ]))->value;
        $ticketA = 'at1:live-place-a-'.bin2hex(random_bytes(4));
        $issuePgTicket($runtimePdo, $accountId, $placerId, 'files.legal_hold.place', $placeDigestA, $ticketA);

        $placedA = $placeAction->execute(
            new PlaceLegalHoldInput('node', $heldBlobId, '402fz_accounting_primary', 'fz402_art29', $placeReason, retainUntilIso: $retainUntil->format(DATE_ATOM), confirmationToken: $ticketA),
            $this->makeContext($placerId, 'live-idem-a', $companyA, $accountId, $roleId),
            $now,
        );
        self::assertSame('active', $placedA->status);

        // Place cross-company hold in companyB
        $placeDigestB = JcsDigest::ofCanonical($jcs->canonicalizeValue([
            'account_id' => $accountId,
            'company_id' => $companyB,
            'scope_type' => 'node',
            'scope_id' => $crossCompanyBlobId,
            'hold_category' => 'litigation',
            'legal_basis_code' => 'lit_402',
            'reason' => $placeReason,
            'retain_until' => null,
            'external_ref' => null,
        ]))->value;
        $ticketB = 'at1:live-place-b-'.bin2hex(random_bytes(4));
        $issuePgTicket($runtimePdo, $accountId, $placerId, 'files.legal_hold.place', $placeDigestB, $ticketB);
        $placedB = $placeAction->execute(
            new PlaceLegalHoldInput('node', $crossCompanyBlobId, 'litigation', 'lit_402', $placeReason, confirmationToken: $ticketB),
            $this->makeContext($placerId, 'live-idem-b', $companyB, $accountId, $roleId),
            $now,
        );
        self::assertSame('active', $placedB->status);

        $placedEvents = $events('files.legal_hold.placed.v1');
        self::assertCount(2, $placedEvents);
        foreach ($placedEvents as $payload) {
            self::assertSame($accountId, $payload['account_id']);
            self::assertSame('node', $payload['scope_type']);
        }
        self::assertEqualsCanonicalizing(
            [[$placedA->legalHoldId, $companyA, $heldBlobId], [$placedB->legalHoldId, $companyB, $crossCompanyBlobId]],
            array_map(static fn (array $payload): array => [
                $payload['legal_hold_id'], $payload['company_id'], $payload['scope_id'],
            ], $placedEvents),
        );

        // §5 Negative Test #5: Direct DELETE & TRUNCATE from files.legal_holds under office_files_runtime MUST fail (42501)
        $runtimePdo->beginTransaction();
        try {
            $runtimePdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.company_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'company', true), pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)")
                ->execute([$accountId, $companyA, '{'.$companyA.'}']);
            $this->assertPgRejects($runtimePdo, "DELETE FROM files.legal_holds WHERE id = '{$placedA->legalHoldId}'::uuid", '42501');
            $this->assertPgRejects($runtimePdo, 'TRUNCATE files.legal_holds', '42501');

            // Blocker 6 DB CHECK SoD bypass rejection: status = 'released' with released_by_user_id = NULL -> 23514
            $this->assertPgRejects($runtimePdo, "UPDATE files.legal_holds SET status = 'released', released_by_user_id = NULL WHERE id = '{$placedA->legalHoldId}'::uuid", '23514');
            // §5 Negative Test #1: DB CHECK SoD rejection when released_by_user_id = placed_by_user_id -> 23514
            $this->assertPgRejects($runtimePdo, "UPDATE files.legal_holds SET status = 'released', released_by_user_id = placed_by_user_id, dual_control_approver_id = '{$approverId}'::uuid, release_reason = 'Attempting SoD bypass directly in SQL!' WHERE id = '{$placedA->legalHoldId}'::uuid", '23514');
        } finally {
            $runtimePdo->rollBack();
        }

        // Atomic Phase 1 erasure: enumerates across companyA & companyB + explicit nodeId
        $requestAction = new RequestNodesErasureAction(
            $pgJobRepoRuntime,
            $pgHoldRepo,
            new FlexCrmSubjectEnumerator(erasureJobs: $pgJobRepoRuntime),
            $jcs,
        );
        $runId = (string) Str::uuid7();
        $erasureInput = new RequestNodesErasureInput(
            orchestratorRunId: $runId,
            subjectPersonId: $subjectId,
            legalBasis: '152fz_art21',
            statutoryDeadlineAt: $now->modify('+10 days')->format(DATE_ATOM),
            nodeIds: $hasNodesTree ? [$nodeId, $childNodeId] : [$nodeId],
            pitrHorizonHours: 168,
        );
        $erasureContext = $this->makeContext($placerId, 'live-erasure-'.bin2hex(random_bytes(4)), $companyA, $accountId, $roleId);
        $erasureOut = $requestAction->execute($erasureInput, $erasureContext, $now);
        $replay = $requestAction->execute($erasureInput, $erasureContext, $now);
        self::assertSame($erasureOut->erasureJobId, $replay->erasureJobId);

        self::assertSame('awaiting_pitr_horizon', $erasureOut->state);
        self::assertContains($heldBlobId, $erasureOut->blockedTargetIds);
        self::assertContains($crossCompanyBlobId, $erasureOut->blockedTargetIds);
        self::assertContains($freeBlobId, $erasureOut->shreddedTargetIds);
        self::assertContains($nodeId, $erasureOut->shreddedTargetIds);
        self::assertNotNull($erasureOut->dekShredLsn);

        $nodeDek = $inCompanyA(static fn (PostgresConnection $tx): ?object => $tx->selectOne(
            'SELECT dek_wrapped IS NULL AS shredded, dek_shred_lsn::text FROM files.blob_pointers WHERE account_id = ?::uuid AND company_id = ?::uuid AND id = ?::uuid',
            [$accountId, $companyA, $nodeBlobId],
        ));
        self::assertNotNull($nodeDek);
        self::assertTrue($nodeDek->shredded);
        self::assertNotNull($nodeDek->dek_shred_lsn);

        // A later LSN alone cannot bypass the time horizon.
        $aheadLsn = $this->incrementPgLsn($erasureOut->dekShredLsn);
        self::assertSame([], $pgJobRepoWorker->claimPitrReadyItems($now, $aheadLsn, 100, $accountId));

        self::assertSame(1, $inCompanyA(static fn (PostgresConnection $tx): int => $tx->update(
            "UPDATE files.erasure_jobs SET pitr_safe_after = clock_timestamp() - interval '1 hour' WHERE account_id = ?::uuid AND id = ?::uuid",
            [$accountId, $erasureOut->erasureJobId],
        )));

        // Passing the time horizon alone cannot bypass the LSN check.
        self::assertSame([], $pgJobRepoWorker->claimPitrReadyItems($now, $erasureOut->dekShredLsn, 100, $accountId));

        $custodyBlobIds = $hasNodesTree ? [$freeBlobId, $nodeBlobId, $childBlobId] : [$freeBlobId, $nodeBlobId];
        $changeCustody = static function (bool $restore) use ($inCompanyA, $accountId, $companyA, $freeBlobId, $custodyBlobIds): void {
            $inCompanyA(static function (PostgresConnection $tx) use ($restore, $accountId, $companyA, $freeBlobId, $custodyBlobIds): void {
                foreach ($custodyBlobIds as $blobId) {
                    self::assertSame(1, $tx->update(
                        'UPDATE files.blob_pointers SET custody_receipt_version_id = CASE WHEN ?::boolean THEN s3_version_id ELSE ?::text END WHERE account_id = ?::uuid AND company_id = ?::uuid AND id = ?::uuid',
                        [$restore ? 'true' : 'false', $blobId === $freeBlobId ? 'wrong-ver' : null, $accountId, $companyA, $blobId],
                    ));
                }
            });
        };
        $changeCustody(false);
        self::assertSame([], $pgJobRepoWorker->claimPitrReadyItems($now, $aheadLsn, 100, $accountId));
        $changeCustody(true);

        // NEGATIVE S12 (live SQL B09 Proof #3): live folder_subtree LegalHold blocks childNodeId claim
        $placedSubtree = null;
        if ($hasNodesTree) {
            $subtreeDigest = JcsDigest::ofCanonical($jcs->canonicalizeValue([
                'account_id' => $accountId,
                'company_id' => $companyA,
                'scope_type' => 'folder_subtree',
                'scope_id' => $folderId,
                'hold_category' => 'tax_audit',
                'legal_basis_code' => 'nk_art23',
                'reason' => 'Tax audit hold on parent folder blocks subtree child purge.',
                'retain_until' => null,
                'external_ref' => null,
            ]))->value;
            $ticketSubtree = 'at1:live-subtree-'.bin2hex(random_bytes(4));
            $issuePgTicket($runtimePdo, $accountId, $placerId, 'files.legal_hold.place', $subtreeDigest, $ticketSubtree);
            $placedSubtree = $placeAction->execute(
                new PlaceLegalHoldInput('folder_subtree', $folderId, 'tax_audit', 'nk_art23', 'Tax audit hold on parent folder blocks subtree child purge.', confirmationToken: $ticketSubtree),
                $this->makeContext($placerId, 'live-idem-subtree', $companyA, $accountId, $roleId),
                $now,
            );
        }

        // POSITIVE S12 + Fencing: worker 1 claims freeBlobId and nodeId (NOT childNodeId blocked by folder_subtree!),
        // and concurrent worker 2 claims 0 items because items are fenced in state = 's3_purging' with lease token!
        $worker1Claims = $pgJobRepoWorker->claimPitrReadyItems($now, $aheadLsn, 100, $accountId);
        $claimedTargetIds = array_column($worker1Claims, 'target_id');
        self::assertContains($freeBlobId, $claimedTargetIds);
        self::assertContains($nodeId, $claimedTargetIds);
        if ($hasNodesTree) {
            self::assertNotContains($childNodeId, $claimedTargetIds);
        }
        foreach ($worker1Claims as $claim) {
            self::assertNotEmpty($claim['claim_lease_token']);
            self::assertSame($claim['s3_version_id'], $claim['custody_receipt_version_id']);
        }
        // The second worker sees the persisted leases on a separate connection.
        self::assertSame([], $otherWorker->claimPitrReadyItems($now, $aheadLsn, 100, $accountId));

        // Release leases on worker1Claims, release subtree hold if present, and run full CryptoShreddingAndPitrPurgeService!
        foreach ($worker1Claims as $claim) {
            $pgJobRepoWorker->releaseItemClaimLease($accountId, (string) $claim['item_id'], (string) $claim['claim_lease_token']);
        }
        $releaseAction = new ReleaseLegalHoldAction($pgHoldRepo, $jcs);
        $releaseHold = function (string $holdId, string $reason) use (
            $releaseAction, $jcs, $runtimePdo, $issuePgTicket, $accountId, $companyA, $releaserId, $approverId, $roleId, $now,
        ): void {
            $digest = JcsDigest::ofCanonical($jcs->canonicalizeValue([
                'account_id' => $accountId,
                'hold_id' => $holdId,
                'dual_control_approver_id' => $approverId,
                'release_reason' => $reason,
            ]))->value;
            $ticket = 'at1:live-release-'.bin2hex(random_bytes(4));
            $issuePgTicket($runtimePdo, $accountId, $releaserId, 'files.legal_hold.release', $digest, $ticket);
            $released = $releaseAction->execute(
                new ReleaseLegalHoldInput($holdId, $approverId, $reason, $ticket),
                $this->makeContext($releaserId, 'live-release-'.$holdId, $companyA, $accountId, $roleId),
                $now,
            );
            self::assertSame('released', $released->status);
        };
        if ($placedSubtree !== null) {
            $releaseHold($placedSubtree->legalHoldId, 'Subtree test audit hold released after verification.');
        }

        $livePurgeService = new CryptoShreddingAndPitrPurgeService(
            $pgJobRepoWorker,
            new PgLegalHoldRepository($workerDb),
            $s3,
            db: $workerConnection,
        );
        $livePurgeResult = $livePurgeService->processPendingPurges($now, $aheadLsn, 100, $accountId);

        $expectedPurgedCount = $hasNodesTree ? 3 : 2;
        self::assertSame($expectedPurgedCount, $livePurgeResult->purgedCount);
        self::assertSame(['files.erasure.completed.v1'], $livePurgeResult->outboxEvents);
        self::assertSame($expectedPurgedCount, $s3->deleteCalls);
        self::assertSame($expectedPurgedCount, $s3->existsCalls);
        self::assertSame([
            's3/live-held.enc@v-live-held' => 'cipher-held',
            's3/live-cross.enc@v-live-cross' => 'cipher-cross',
        ], $s3->objects);

        $completedEvents = $events('files.erasure.completed.v1');
        self::assertCount(1, $completedEvents);
        $completed = $completedEvents[0];
        self::assertSame($accountId, $completed['account_id']);
        self::assertSame($erasureOut->erasureJobId, $completed['erasure_job_id']);
        self::assertSame($runId, $completed['orchestrator_run_id']);
        self::assertSame($subjectId, $completed['subject_person_id']);
        self::assertSame('partially_completed_blocked_by_hold', $completed['state']);

        $acts = $inCompanyA(static fn (PostgresConnection $tx): array => $tx->select(
            'SELECT act_node_id FROM files.rkn179_destruction_acts WHERE account_id = ?::uuid AND erasure_job_id = ?::uuid',
            [$accountId, $erasureOut->erasureJobId],
        ));
        self::assertCount(1, $acts);
        self::assertSame($acts[0]->act_node_id, $completed['rkn179_act_node_id']);

        $purgeReplay = $livePurgeService->processPendingPurges($now, $aheadLsn, 100, $accountId);
        self::assertSame(0, $purgeReplay->purgedCount);
        self::assertSame([], $purgeReplay->outboxEvents);
        self::assertSame($expectedPurgedCount, $s3->deleteCalls);
        self::assertSame($expectedPurgedCount, $s3->existsCalls);
        self::assertSame($completedEvents, $events('files.erasure.completed.v1'));

        $releaseHold($placedA->legalHoldId, 'Statutory retention period elapsed and verified by compliance.');
        $releasedEvents = $events('files.legal_hold.released.v1');
        $expectedHoldIds = $placedSubtree === null
            ? [$placedA->legalHoldId]
            : [$placedA->legalHoldId, $placedSubtree->legalHoldId];
        self::assertEqualsCanonicalizing($expectedHoldIds, array_column($releasedEvents, 'legal_hold_id'));
        foreach ($releasedEvents as $payload) {
            self::assertSame($accountId, $payload['account_id']);
            self::assertSame($companyA, $payload['company_id']);
            self::assertSame($releaserId, $payload['released_by_user_id']);
            self::assertSame($approverId, $payload['dual_control_approver_id']);
        }
    }

    private function ensureLiveErasureSchema(PostgresConnection $migrator): void
    {
        $state = $migrator->selectOne(<<<'SQL'
            SELECT pg_catalog.to_regclass('files.blob_pointers') IS NOT NULL AS pointers,
                   pg_catalog.to_regclass('files.legal_holds') IS NOT NULL AS holds,
                   pg_catalog.to_regclass('files.erasure_jobs') IS NOT NULL AS jobs,
                   pg_catalog.to_regclass('files.erasure_job_items') IS NOT NULL AS items,
                   pg_catalog.to_regclass('files.hitl_confirmation_tickets') IS NOT NULL AS tickets,
                   pg_catalog.to_regclass('files.rkn179_destruction_acts') IS NOT NULL AS acts,
                   pg_catalog.to_regprocedure('files.list_pitr_pending_tenants_v1(uuid)') IS NOT NULL AS tenant_discovery,
                   EXISTS (
                       SELECT FROM pg_catalog.pg_attribute
                       WHERE attrelid = pg_catalog.to_regclass('files.blob_pointers')
                         AND attname = 'custody_receipt_version_id' AND NOT attisdropped
                   ) AS custody_receipt,
                   EXISTS (
                       SELECT FROM pg_catalog.pg_attribute
                       WHERE attrelid = pg_catalog.to_regclass('files.erasure_job_items')
                         AND attname = 'claim_lease_token' AND NOT attisdropped
                   ) AS claim_fencing
            SQL);
        $present = array_filter((array) $state);
        if (count($present) === count((array) $state)) {
            return;
        }
        self::assertSame([], array_keys($present), 'The isolated database has a partial or incompatible E8.3 schema.');

        $migrator->transaction(function (PostgresConnection $tx): void {
            $tx->statement('SET LOCAL ROLE office_files_owner');
            $migration = require dirname(__DIR__, 5)
                .'/apps/files/database/migrations/2026_12_04_000001_create_files_legal_holds_erasure_and_blob_pointers.php';
            $rls = new RlsPolicyBuilder($tx, 'files');
            (new \ReflectionMethod($migration, 'upTenant'))->invoke($migration, $tx, $rls);
        });
    }

    #[Group('live-postgres')]
    #[DataProvider('nodeClaimCases')]
    public function testLivePostgresClaimsEveryPointerOrNoneForOneNodeItem(string $secondPointer): void
    {
        [$dsn, $runtimePass, $workerPass, $migratorPass] = $this->resolveLivePgConfig();
        $runtime = $this->wrapPdoAsConnection(new PDO($dsn, 'office_files_runtime', $runtimePass));
        $connectWorker = function () use ($dsn, $workerPass): PgErasureJobRepository {
            $connection = $this->wrapPdoAsConnection(new PDO($dsn, 'office_files_worker', $workerPass));
            $connection->statement("SET statement_timeout = '2s'");

            return new PgErasureJobRepository($this->wrapConnectionAsManager($connection));
        };
        self::assertStringEndsWith('_test', $runtime->getDatabaseName());
        self::assertGreaterThanOrEqual(190000, (int) $runtime->selectOne('SHOW server_version_num')->server_version_num);

        $migrator = new PDO($dsn, 'office_files_migrator', $migratorPass);
        $this->ensureLiveErasureSchema($this->wrapPdoAsConnection($migrator));

        $accountId = (string) Str::uuid7();
        $companyId = (string) Str::uuid7();
        $jobId = (string) Str::uuid7();
        $nodeId = (string) Str::uuid7();
        $driveId = (string) Str::uuid7();
        $firstPointerId = (string) Str::uuid7();
        $secondPointerId = (string) Str::uuid7();
        $worker = $connectWorker();
        $otherWorker = $connectWorker();
        $now = new DateTimeImmutable();
        $bindScope = static function (PostgresConnection $tx) use ($accountId, $companyId): void {
            $tx->selectOne(
                <<<'SQL'
                SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_mode', 'company', true),
                       pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                       pg_catalog.set_config('vaulter.tenant_id', ?, true)
                SQL,
                [$accountId, $companyId, '{'.$companyId.'}', $companyId],
            );
        };

        $runtime->transaction(function (PostgresConnection $tx) use (
            $bindScope, $accountId, $companyId, $jobId, $nodeId, $driveId, $firstPointerId, $secondPointerId, $secondPointer,
        ): void {
            $bindScope($tx);
            $tx->insert(
                <<<'SQL'
                INSERT INTO files.erasure_jobs (
                    id, account_id, orchestrator_run_id, legal_basis, statutory_deadline_at, state, pitr_safe_after
                ) VALUES (?, ?, ?, '152fz_art21', now() + interval '1 day', 'awaiting_pitr_horizon', now() - interval '1 hour')
                SQL,
                [$jobId, $accountId, (string) Str::uuid7()],
            );
            $tx->insert(
                <<<'SQL'
                INSERT INTO files.erasure_job_items (account_id, erasure_job_id, target_type, target_id, state, dek_shred_lsn)
                VALUES (?, ?, 'node', ?, 'dek_shredded', '0/10')
                SQL,
                [$accountId, $jobId, $nodeId],
            );
            foreach ([
                [$firstPointerId, 'files.node', $nodeId, 'version-one', 'version-one'],
                [$secondPointerId, 'files.drive', $driveId, 'version-two', $secondPointer === 'missing custody' ? null : 'version-two'],
            ] as [$pointerId, $ownerType, $ownerId, $version, $receiptVersion]) {
                $tx->insert(
                    <<<'SQL'
                    INSERT INTO files.blob_pointers (
                        id, account_id, company_id, blob_id, node_id, owner_cell, owner_entity_type, owner_entity_id,
                        sha256_plain, byte_size, mime_type, scan_status, dek_shred_lsn, s3_disk, s3_object_key,
                        s3_version_id, custody_receipt_version_id, custody_verified_at
                    ) VALUES (?, ?, ?, ?, ?, 'files', ?, ?, ?, 128, 'application/pdf', 'clean', '0/10',
                              'vaulter_s3', ?, ?, ?, CASE WHEN ?::text IS NULL THEN NULL ELSE now() END)
                    SQL,
                    [
                        $pointerId, $accountId, $companyId, (string) Str::uuid7(), $nodeId, $ownerType, $ownerId,
                        str_repeat('a', 64), 's3/claim-regression.enc', $version, $receiptVersion, $receiptVersion,
                    ],
                );
            }
            if ($secondPointer === 'held') {
                $tx->insert(
                    <<<'SQL'
                    INSERT INTO files.legal_holds (
                        account_id, company_id, scope_type, scope_id, hold_category, legal_basis_code, reason, placed_by_user_id
                    ) VALUES (?, ?, 'entity_drive', ?, 'tax_audit', 'nk_art23', 'Keep the second pointer under active hold.', ?)
                    SQL,
                    [$accountId, $companyId, $driveId, (string) Str::uuid7()],
                );
            }
        });

        if ($secondPointer !== 'ready') {
            self::assertSame([], $worker->claimPitrReadyItems($now, '0/20', 1, $accountId));

            return;
        }

        $runtime->transaction(function (PostgresConnection $tx) use ($bindScope, $jobId, $otherWorker, $now, $accountId): void {
            $bindScope($tx);
            self::assertNotNull($tx->selectOne('SELECT id FROM files.erasure_job_items WHERE erasure_job_id = ? FOR UPDATE', [$jobId]));
            self::assertSame([], $otherWorker->claimPitrReadyItems($now, '0/20', 1, $accountId));
        });

        $claims = $worker->claimPitrReadyItems($now, '0/20', 1, $accountId);
        self::assertCount(2, $claims);
        self::assertEqualsCanonicalizing([$firstPointerId, $secondPointerId], array_column($claims, 'blob_pointer_id'));
        self::assertSame([$nodeId, $nodeId], array_column($claims, 'target_id'));
        self::assertSame($claims[0]['item_id'], $claims[1]['item_id']);
        self::assertNotEmpty($claims[0]['claim_lease_token']);
        self::assertSame($claims[0]['claim_lease_token'], $claims[1]['claim_lease_token']);
        self::assertSame([], $otherWorker->claimPitrReadyItems($now, '0/20', 1, $accountId));
    }

    /** @return array<string, array{string}> */
    public static function nodeClaimCases(): array
    {
        return [
            'two eligible versions' => ['ready'],
            'second version lacks custody' => ['missing custody'],
            'second version is held' => ['held'],
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function resolveLivePgConfig(): array
    {
        $dsn = getenv('FILES_RLS_TEST_DSN');
        $runtimePass = getenv('FILES_RLS_TEST_PASSWORD') ?: getenv('FLEXCRM_DB_PASSWORD_OFFICE_FILES_RUNTIME') ?: getenv('DB_PASSWORD');
        $workerPass = getenv('FILES_WORKER_TEST_PASSWORD') ?: getenv('FLEXCRM_DB_PASSWORD_OFFICE_FILES_WORKER') ?: $runtimePass;
        $migratorPass = getenv('FILES_MIGRATOR_TEST_PASSWORD') ?: getenv('FLEXCRM_DB_PASSWORD_OFFICE_FILES_MIGRATOR') ?: $runtimePass;

        if (! is_string($dsn) || $dsn === '') {
            $host = getenv('FLEXCRM_DB_ACCOUNT_HOST') ?: getenv('DB_HOST');
            $port = getenv('FLEXCRM_DB_ACCOUNT_PORT') ?: getenv('DB_PORT') ?: '5432';
            $dbName = getenv('FLEXCRM_DB_ACCOUNT_DATABASE') ?: getenv('DB_DATABASE');
            $sslmode = getenv('FLEXCRM_DB_ACCOUNT_SSLMODE') ?: getenv('DB_SSLMODE') ?: 'prefer';
            $user = getenv('DB_USERNAME');
            if (is_string($host) && $host !== '' && is_string($dbName) && $dbName !== '' && $port !== '1' && $user !== 'unit_sinkhole') {
                $dsn = "pgsql:host={$host};port={$port};dbname={$dbName};sslmode={$sslmode}";
            }
        }

        if (! is_string($dsn) || $dsn === '' || ! is_string($runtimePass) || $runtimePass === '') {
            throw new RuntimeException('An isolated PG 19 test DSN (FILES_RLS_TEST_DSN or DB_HOST/DB_DATABASE) and runtime password are required.');
        }

        return [
            $dsn,
            $runtimePass,
            is_string($workerPass) && $workerPass !== '' ? $workerPass : $runtimePass,
            is_string($migratorPass) && $migratorPass !== '' ? $migratorPass : $runtimePass,
        ];
    }

    private function wrapPdoAsConnection(PDO $pdo): PostgresConnection
    {
        $dbName = (string) $pdo->query('SELECT current_database()')->fetchColumn();
        $conn = new PostgresConnection($pdo, $dbName, '', [
            'driver' => 'pgsql',
            'name' => 'pgsql',
            'database' => $dbName,
        ]);
        $conn->setTransactionManager(new DatabaseTransactionsManager());

        return $conn;
    }

    private function wrapConnectionAsManager(PostgresConnection $conn): DatabaseManager
    {
        $app = new Container();
        $factory = new \Illuminate\Database\Connectors\ConnectionFactory($app);

        return new class($app, $factory, $conn) extends DatabaseManager {
            public function __construct($app, $factory, private readonly PostgresConnection $conn)
            {
                parent::__construct($app, $factory);
            }

            public function connection($name = null)
            {
                return $this->conn;
            }
        };
    }

    private function assertPgRejects(PDO $pdo, string $sql, string $expectedSqlState): void
    {
        $pdo->exec('SAVEPOINT test_reject');
        try {
            $pdo->exec($sql);
            self::fail('PostgreSQL allowed a prohibited SQL statement: '.$sql);
        } catch (PDOException $failure) {
            self::assertSame($expectedSqlState, $failure->getCode(), $sql.': '.$failure->getMessage());
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT test_reject');
            $pdo->exec('RELEASE SAVEPOINT test_reject');
        }
    }

    private function incrementPgLsn(string $lsn): string
    {
        if (preg_match('/\A([0-9a-fA-F]{1,8})\/([0-9a-fA-F]{1,8})\z/', trim($lsn), $m) !== 1) {
            return 'FFFFFFFF/FFFFFFFF';
        }
        $hi = (int) hexdec($m[1]);
        $lo = (int) hexdec($m[2]) + 1;
        if ($lo > 0xffffffff) {
            ++$hi;
            $lo = 0;
        }

        return sprintf('%X/%X', $hi, $lo);
    }

    private function makeDelivery(string $deliveryId, EventEnvelope $envelope): ConsumedDelivery
    {
        $occurredAt = $envelope->occurredAt->format(DATE_ATOM);

        return new ConsumedDelivery(
            deliveryId: $deliveryId,
            deliveryCreatedAtRaw: $occurredAt,
            eventId: $envelope->eventId,
            eventCreatedAtRaw: $occurredAt,
            leaseToken: $deliveryId,
            workerFencingToken: 1,
            attempts: 1,
            outOfOrderDeferrals: 0,
            envelope: $envelope,
        );
    }

    private function makeContext(
        string $actorId,
        ?string $idempotencyKey,
        string $companyId = self::COMPANY_ID,
        string $accountId = self::ACCOUNT_ID,
        string $roleId = '01950000-0000-7000-8000-000000000099',
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString($accountId),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: UuidV7::fromString($roleId),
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

    /** @var list<string> */
    public array $calls = [];

    public function delete(BlobDeletion $blob): void
    {
        ++$this->deleteCalls;
        $objectVersion = $blob->objectKey.'@'.$blob->version;
        $this->calls[] = 'delete:'.$objectVersion;
        unset($this->objects[$objectVersion]);
    }

    public function exists(BlobDeletion $blob): bool
    {
        ++$this->existsCalls;
        $objectVersion = $blob->objectKey.'@'.$blob->version;
        $this->calls[] = 'head:'.$objectVersion;

        return isset($this->objects[$objectVersion]);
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

    /** @var array<string, array{actor_user_id: string, operation_id: string, payload_digest: string, expires_at: DateTimeImmutable, consumed: bool}> */
    public array $tickets = [];

    /** @var array<string, array{digest: string, response: array<string, mixed>, expires_at: DateTimeImmutable}> */
    public array $idempotency = [];

    /** @var array<string, array<string, mixed>> */
    public array $rknActs = [];

    /** @var list<string> */
    public array $outboxEvents = [];

    public ?string $omitHoldEvaluationFor = null;

    private int $seq = 0;

    public function seedBlobPointer(
        string $id,
        string $companyId,
        array $subjectIds,
        string $s3Key,
        string $s3Version,
        ?string $nodeId = null,
    ): void {
        $this->blobPointers[$id] = [
            'id' => $id,
            'account_id' => '01950000-0000-7000-8000-000000000001',
            'company_id' => $companyId,
            'blob_id' => $id,
            'node_id' => $nodeId,
            'subject_person_ids' => $subjectIds,
            'dek_wrapped' => 'wrapped-dek-bytes',
            'dek_shred_lsn' => null,
            's3_disk' => 'vaulter_s3',
            's3_object_key' => $s3Key,
            's3_version_id' => $s3Version,
            'custody_receipt_version_id' => $s3Version,
            'custody_verified_at' => '2026-12-04T06:00:00+00:00',
            'search_hidden' => false,
        ];
    }

    public function issueTicket(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $token,
        DateTimeImmutable $expiresAt,
    ): void {
        $this->tickets[$accountId.'|'.hash('sha256', $token)] = [
            'actor_user_id' => strtolower($actorUserId),
            'operation_id' => $operationId,
            'payload_digest' => $payloadDigest,
            'expires_at' => $expiresAt,
            'consumed' => false,
        ];
    }

    public function verifyAndConsumeConfirmation(
        string $accountId,
        string $actorUserId,
        string $operationId,
        string $payloadDigest,
        string $confirmationToken,
        DateTimeImmutable $now,
    ): bool {
        $key = $accountId.'|'.hash('sha256', $confirmationToken);
        $ticket = $this->tickets[$key] ?? null;
        if ($ticket === null
            || $ticket['consumed']
            || $ticket['actor_user_id'] !== strtolower($actorUserId)
            || $ticket['operation_id'] !== $operationId
            || ! hash_equals($ticket['payload_digest'], $payloadDigest)
            || $ticket['expires_at'] <= $now) {
            return false;
        }

        $this->tickets[$key]['consumed'] = true;

        return true;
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
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $refNow = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $existing = $this->idempotency['place|'.$accountId.'|'.$idempotencyKey] ?? null;
            if ($existing !== null && $existing['expires_at'] > $refNow) {
                if (! hash_equals($existing['digest'], $jcsDigest)) {
                    throw DocumentVaultProblems::fromCode('idempotency_payload_mismatch', 409);
                }

                return $existing['response'];
            }
        }

        if ($confirmationToken !== null
            && ! $this->verifyAndConsumeConfirmation(
                $accountId,
                $placedByUserId,
                'files.legal_hold.place',
                (string) $jcsDigest,
                $confirmationToken,
                $refNow,
            )) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428);
        }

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
        $this->outboxEvents[] = 'files.legal_hold.placed.v1';

        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $this->idempotency['place|'.$accountId.'|'.$idempotencyKey] = [
                'digest' => $jcsDigest,
                'response' => $this->holds[$id],
                'expires_at' => $refNow->modify('+7 days'),
            ];
        }

        return $this->holds[$id];
    }

    public function evaluateBatch(string $accountId, string $companyId, array $targets): array
    {
        $out = [];
        foreach ($targets as $target) {
            $key = $target['target_type'].':'.$target['target_id'];
            if ($key === $this->omitHoldEvaluationFor) {
                continue;
            }

            $holdIds = [];
            $cats = [];
            foreach ($this->holds as $hold) {
                if ($hold['status'] === 'active'
                    && $hold['account_id'] === $accountId
                    && $hold['company_id'] === $companyId
                    && $hold['scope_id'] === $target['target_id']) {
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
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
        ?DateTimeImmutable $now = null,
        ?string $activeRoleId = null,
        ?string $traceparent = null,
        ?string $confirmationToken = null,
    ): array {
        $refNow = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $existing = $this->idempotency['release|'.$accountId.'|'.$idempotencyKey] ?? null;
            if ($existing !== null && $existing['expires_at'] > $refNow) {
                if (! hash_equals($existing['digest'], $jcsDigest)) {
                    throw DocumentVaultProblems::fromCode('idempotency_payload_mismatch', 409);
                }

                return $existing['response'];
            }
        }

        if ($confirmationToken !== null
            && ! $this->verifyAndConsumeConfirmation(
                $accountId,
                $releasedByUserId,
                'files.legal_hold.release',
                (string) $jcsDigest,
                $confirmationToken,
                $refNow,
            )) {
            throw DocumentVaultProblems::fromCode('confirmation_required', 428);
        }

        $hold = $this->holds[$holdId] ?? throw DocumentVaultProblems::fromCode('legal_hold_not_found', 404);
        if (strcasecmp((string) $hold['placed_by_user_id'], $releasedByUserId) === 0
            || strcasecmp($dualControlApproverId, $releasedByUserId) === 0) {
            throw DocumentVaultProblems::fromCode('sod_violation', 403);
        }

        $this->holds[$holdId]['status'] = 'released';
        $this->holds[$holdId]['released_by_user_id'] = $releasedByUserId;
        $this->holds[$holdId]['dual_control_approver_id'] = $dualControlApproverId;
        $this->holds[$holdId]['release_reason'] = $releaseReason;
        $this->holds[$holdId]['released_at'] = '2026-12-12T00:00:00+00:00';
        $this->outboxEvents[] = 'files.legal_hold.released.v1';

        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $this->idempotency['release|'.$accountId.'|'.$idempotencyKey] = [
                'digest' => $jcsDigest,
                'response' => $this->holds[$holdId],
                'expires_at' => $refNow->modify('+24 hours'),
            ];
        }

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
                    'node_id' => $bp['node_id'] ?? null,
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
                $this->mutateMatchingBlobs($tid, static function (array &$bp) use ($lsn): void {
                    $bp['dek_wrapped'] = null;
                    $bp['dek_shred_lsn'] = $lsn;
                    $bp['subject_person_ids'] = [];
                    $bp['search_hidden'] = true;
                });
            } elseif (isset($blockedById[$tid])) {
                $this->items[$itemId]['state'] = 'blocked_by_legal_hold';
                $this->items[$itemId]['blocking_hold_ids'] = $blockedById[$tid];
                $this->mutateMatchingBlobs($tid, static function (array &$bp): void {
                    $bp['search_hidden'] = true;
                });
            }
        }

        $this->jobs[$erasureJobId]['state'] = $shredIds !== [] ? 'awaiting_pitr_horizon' : 'blocked_by_legal_hold';
        $this->jobs[$erasureJobId]['pitr_safe_after'] = $pitrSafeAfter?->format(DATE_ATOM);

        return $this->jobs[$erasureJobId] + ['dek_shred_lsn' => $lsn];
    }

    public function executePhase1Atomically(
        string $accountId,
        string $defaultCompanyId,
        string $actorUserId,
        string $orchestratorRunId,
        ?string $subjectPersonId,
        array $explicitNodeIds,
        string $legalBasis,
        DateTimeImmutable $statutoryDeadlineAt,
        int $pitrHorizonHours,
        string $jcsDigest,
        ?string $idempotencyKey,
        DateTimeImmutable $now,
        Closure $enumerateSubjectTargets,
        Closure $evaluateCompanyHolds,
    ): array {
        $existing = $this->findByOrchestratorRunId($accountId, $orchestratorRunId);
        if ($existing !== null) {
            if (! hash_equals((string) ($existing['jcs_digest'] ?? ''), $jcsDigest)) {
                throw DocumentVaultProblems::fromCode('idempotency_payload_mismatch', 409);
            }

            return $existing;
        }

        if ($subjectPersonId !== null && $this->hasActiveJobForSubject($accountId, $subjectPersonId)) {
            throw DocumentVaultProblems::fromCode('erasure_already_in_progress', 409);
        }

        $targets = [];
        $seen = [];
        if ($subjectPersonId !== null) {
            foreach ($enumerateSubjectTargets($accountId, $subjectPersonId) as $t) {
                $k = $t['target_type'].':'.strtolower($t['target_id']);
                if (! isset($seen[$k])) {
                    $seen[$k] = true;
                    $targets[] = [
                        'target_type' => $t['target_type'],
                        'target_id' => strtolower($t['target_id']),
                        'company_id' => strtolower((string) ($t['company_id'] ?? $defaultCompanyId)),
                        'node_id' => isset($t['node_id']) ? strtolower((string) $t['node_id']) : null,
                    ];
                }
            }
        }
        foreach ($explicitNodeIds as $nid) {
            $nidLower = strtolower($nid);
            $k = 'node:'.$nidLower;
            if (! isset($seen[$k])) {
                $seen[$k] = true;
                $companyForNode = $defaultCompanyId;
                foreach ($this->blobPointers as $bp) {
                    if ($bp['node_id'] === $nidLower) {
                        $companyForNode = $bp['company_id'];
                        break;
                    }
                }
                $targets[] = [
                    'target_type' => 'node',
                    'target_id' => $nidLower,
                    'company_id' => strtolower($companyForNode),
                    'node_id' => $nidLower,
                ];
            }
        }

        $job = $this->createJobWithItems([
            'account_id' => $accountId,
            'orchestrator_run_id' => $orchestratorRunId,
            'subject_person_id' => $subjectPersonId,
            'legal_basis' => $legalBasis,
            'statutory_deadline_at' => $statutoryDeadlineAt->format(DATE_ATOM),
            'state' => $targets === [] ? 'nothing_matched' : 'awaiting_pitr_horizon',
            'jcs_digest' => $jcsDigest,
        ], $targets);

        if ($targets === []) {
            return $job + ['items' => [], 'dek_shred_lsn' => null];
        }

        $evalByCompany = [];
        foreach ($targets as $t) {
            $evalByCompany[$t['company_id']][] = ['target_type' => $t['target_type'], 'target_id' => $t['target_id']];
        }
        $holdResults = [];
        foreach ($evalByCompany as $cid => $companyTargets) {
            foreach ($evaluateCompanyHolds($accountId, $cid, $companyTargets) as $k => $v) {
                $holdResults[$k] = $v;
            }
        }

        $shredTargets = [];
        $blockedItems = [];
        foreach ($targets as $t) {
            $ev = $holdResults[$t['target_type'].':'.$t['target_id']] ?? ['held' => false, 'hold_ids' => []];
            if ($ev['held']) {
                $blockedItems[] = [
                    'target_type' => $t['target_type'],
                    'target_id' => $t['target_id'],
                    'blocking_hold_ids' => $ev['hold_ids'],
                ];
            } else {
                $shredTargets[] = [
                    'target_type' => $t['target_type'],
                    'target_id' => $t['target_id'],
                ];
            }
        }

        $pitrSafeAfter = $shredTargets !== [] ? $now->modify(sprintf('+%d hours', $pitrHorizonHours)) : null;
        $updated = $this->shredPhase1InTransaction($accountId, (string) $job['id'], $shredTargets, $blockedItems, $pitrSafeAfter);

        return ($this->findById($accountId, (string) $job['id']) ?? $updated) + ['dek_shred_lsn' => $updated['dek_shred_lsn']];
    }

    public function claimPitrReadyItems(
        DateTimeImmutable $now,
        string $pitrOldestRecoverableLsn,
        int $limit = 100,
        ?string $accountId = null,
    ): array {
        $claimed = [];
        $lease = sprintf('01950000-0000-7000-9900-%012x', ++$this->seq);
        foreach ($this->items as $itemId => $item) {
            if ($item['state'] !== 'dek_shredded') {
                continue;
            }
            $job = $this->jobs[$item['erasure_job_id']];
            $matchedBps = [];
            foreach ($this->blobPointers as $bp) {
                if (($item['target_type'] === 'blob_pointer' && $bp['id'] === $item['target_id'])
                    || ($item['target_type'] === 'node' && $bp['node_id'] === $item['target_id'])) {
                    $matchedBps[] = $bp;
                }
            }
            if ($matchedBps === []) {
                continue;
            }
            $this->items[$itemId]['state'] = 's3_purging';
            $this->items[$itemId]['claim_lease_token'] = $lease;
            foreach ($matchedBps as $bp) {
                $claimed[] = [
                    'item_id' => $item['id'],
                    'account_id' => $item['account_id'],
                    'erasure_job_id' => $item['erasure_job_id'],
                    'target_type' => $item['target_type'],
                    'target_id' => $item['target_id'],
                    'dek_shred_lsn' => $item['dek_shred_lsn'],
                    'pitr_safe_after' => $job['pitr_safe_after'],
                    'blob_pointer_id' => $bp['id'],
                    'blob_id' => $bp['blob_id'],
                    'node_id' => $bp['node_id'],
                    'company_id' => $bp['company_id'],
                    's3_disk' => $bp['s3_disk'],
                    's3_object_key' => $bp['s3_object_key'],
                    's3_version_id' => $bp['s3_version_id'],
                    'custody_receipt_version_id' => $bp['custody_receipt_version_id'],
                    'custody_verified_at' => $bp['custody_verified_at'],
                    'claim_lease_token' => $lease,
                ];
            }
        }

        return array_slice($claimed, 0, $limit);
    }

    public function markItemS3Purged(
        string $accountId,
        string $itemId,
        DateTimeImmutable $purgedAt,
        ?string $claimLeaseToken = null,
    ): void {
        $this->items[$itemId]['state'] = 's3_purged';
        $this->items[$itemId]['purged_at'] = $purgedAt->format(DATE_ATOM);
        unset($this->items[$itemId]['claim_lease_token']);
    }

    public function releaseItemClaimLease(
        string $accountId,
        string $itemId,
        ?string $claimLeaseToken = null,
    ): void {
        if (isset($this->items[$itemId]) && $this->items[$itemId]['state'] === 's3_purging') {
            $this->items[$itemId]['state'] = 'dek_shredded';
            unset($this->items[$itemId]['claim_lease_token']);
        }
    }

    public function persistRkn179Act(
        string $accountId,
        array $signedActDocument,
        array $logExtractJsonb,
        ?string $erasureJobId = null,
    ): string {
        $actNodeId = sprintf('01950000-0000-7000-9500-%012x', ++$this->seq);
        $this->rknActs[$actNodeId] = [
            'account_id' => $accountId,
            'act_node_id' => $actNodeId,
            'signed_act' => $signedActDocument,
            'log_extract' => $logExtractJsonb,
        ];

        return $actNodeId;
    }

    public function completeJobWithRkn179(
        string $accountId,
        string $erasureJobId,
        array $logExtractJsonb,
        string $actNodeId,
        DateTimeImmutable $completedAt,
    ): array {
        if (! isset($this->rknActs[$actNodeId])) {
            throw new LogicException('RKN act must be persisted.');
        }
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
        $this->outboxEvents[] = 'files.erasure.completed.v1';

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

    /**
     * @param callable(array<string, mixed>&): void $mutator
     */
    private function mutateMatchingBlobs(string $targetId, callable $mutator): void
    {
        foreach ($this->blobPointers as $bpId => &$bp) {
            if ($bpId === $targetId || ($bp['node_id'] ?? null) === $targetId) {
                $mutator($bp);
            }
        }
        unset($bp);
    }
}
