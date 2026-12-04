<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Feature;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexCrm\Modules\DocumentVault\Application\Actions\BindBlobPointerAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\BindBlobPointerInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\CopyNodeToEntityDriveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CopyNodeToEntityDriveInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateFolderAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateFolderInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateUploadSessionAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateUploadSessionInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\DetachNodePointersAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\DetachNodePointersInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\MoveNodeAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\MoveNodeInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\PromotePersonalNodeAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\PromotePersonalNodeInput;
use FlexCrm\Modules\DocumentVault\Application\Actions\UpdateNodeGrantAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\UpdateNodeGrantInput;
use FlexCrm\Modules\DocumentVault\Application\Consumers\EagerEntityDriveProvisionConsumer;
use FlexCrm\Modules\DocumentVault\Application\Consumers\FilesEntityArchivedConsumer;
use FlexCrm\Modules\DocumentVault\Application\Consumers\FilesEntityCompanyTransferConsumer;
use FlexCrm\Modules\DocumentVault\Application\Consumers\FilesEntityMergedConsumer;
use FlexCrm\Modules\DocumentVault\Application\Queries\CheckFilesExistBatchInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\CheckFilesExistBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\FilesEntityRefItemDto;
use FlexCrm\Modules\DocumentVault\Application\Queries\FilesSummaryRefDto;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetFilesSummaryBatchInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetFilesSummaryBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodeMetaBatchInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodeMetaBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodeMetaInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodeMetaQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\ListFolderInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\ListFolderQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\ResolveFilesAccessBatchInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\ResolveFilesAccessBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\SearchNodesInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\SearchNodesQuery;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\UploadSessionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesDomainProblemMapper;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class DocumentVaultWireOperationsTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string USER_ID = '01950000-0000-7000-8000-000000000003';
    private const string OTHER_USER_ID = '01950000-0000-7000-8000-000000000099';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string ENTITY_ID = '01950000-0000-7000-8000-000000000020';
    private const string PROJECT_ID = '01950000-0000-7000-8000-000000000021';
    private const string DEPT_ID = '01950000-0000-7000-8000-000000000022';

    public function testEnsureEntityDriveIdempotencyForAllFourProfilesAndProjectDefaults(): void
    {
        $repo = new InMemoryVaultRepo();
        $action = new EnsureEntityDriveAction($repo);
        $ctx = $this->makeContext();

        // 1. ProjectDrive: deterministic UUIDv5 + 4 default subfolders + guest URN
        $p1 = $action->execute(new EnsureEntityDriveInput('project_drive', 'projects.project', self::PROJECT_ID, includeGuestAccess: true), $ctx);
        $p2 = $action->execute(new EnsureEntityDriveInput('project_drive', 'projects.project', self::PROJECT_ID, includeGuestAccess: true), $ctx);
        self::assertSame($p1->driveId, $p2->driveId);
        self::assertSame($p1->rootNodeId, $p2->rootNodeId);
        self::assertSame($p1->jcsDigest, $p2->jcsDigest);
        self::assertSame(FlexCrmDrivePermissionGuard::PROJECT_DEFAULT_SUBFOLDERS, $p1->seedFolders);
        self::assertSame('files.drive.ensured.v1', $p1->outboxEvent);

        // 2. CompanyDrive, PersonalDrive, EntityDrive
        $c1 = $action->execute(new EnsureEntityDriveInput('company_drive', 'org.department', self::DEPT_ID), $ctx);
        self::assertSame('company_drive', $c1->profileCode);

        $pers = $action->execute(new EnsureEntityDriveInput('personal_drive', 'org.user', self::USER_ID), $ctx);
        self::assertSame('personal_drive', $pers->profileCode);

        $ent = $action->execute(new EnsureEntityDriveInput('crm_entity', 'sales.deal', self::ENTITY_ID), $ctx);
        self::assertSame('entity_drive', $ent->profileCode);
    }

    public function testUploadSessionAndBindPointerStatusesAndSha256Guards(): void
    {
        $repo = new InMemoryVaultRepo();
        $driveAction = new EnsureEntityDriveAction($repo);
        $ctx = $this->makeContext('wire', 'messenger');
        $drive = $driveAction->execute(new EnsureEntityDriveInput('entity_drive', 'crm.deal', self::ENTITY_ID), $ctx);

        $createSession = new CreateUploadSessionAction($repo, $repo);
        $sha = str_repeat('a', 64);

        $s1 = $createSession->execute(new CreateUploadSessionInput(
            driveId: $drive->driveId,
            byteSize: 8_388_608,
            name: 'invoice.pdf',
            mimeType: 'application/pdf',
            sha256: $sha,
            callerService: 'messenger',
            clientUploadKey: 'k1',
            quotaRemainingBytes: 100_000_000,
        ), $ctx);
        $s2 = $createSession->execute(new CreateUploadSessionInput(
            driveId: $drive->driveId,
            byteSize: 8_388_608,
            name: 'invoice.pdf',
            mimeType: 'application/pdf',
            sha256: $sha,
            callerService: 'messenger',
            clientUploadKey: 'k1',
            quotaRemainingBytes: 100_000_000,
        ), $ctx);
        self::assertSame($s1->jcsDigest, $s2->jcsDigest);
        self::assertSame(4_194_304, $s1->chunkSizeBytes);

        $bindAction = new BindBlobPointerAction($repo, $repo);
        $nodeId = '01950000-0000-7000-8000-000000000050';
        $revId = '01950000-0000-7000-8000-000000000051';

        // Pending scan -> 425
        try {
            $_ = $bindAction->execute(new BindBlobPointerInput($s1->uploadId, $nodeId, $revId, 'messenger', 'messenger.message', self::ENTITY_ID, $sha), $ctx);
            self::fail('Expected 425 for pending blob scan.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.blob_scan_pending', $problem->errorCode);
            self::assertSame(425, $problem->httpStatus());
        }

        // Infected -> 422
        $repo->markScanCompleted(self::ACCOUNT_ID, self::COMPANY_ID, $s1->uploadId, 'infected', $sha, '01950000-0000-7000-8000-000000000052', 'blobs/bad');
        try {
            $_ = $bindAction->execute(new BindBlobPointerInput($s1->uploadId, $nodeId, $revId, 'messenger', 'messenger.message', self::ENTITY_ID, $sha), $ctx);
            self::fail('Expected 422 for infected blob.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.blob_infected', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // Clean + SHA mismatch -> 422
        $repo->markScanCompleted(self::ACCOUNT_ID, self::COMPANY_ID, $s1->uploadId, 'clean', $sha, '01950000-0000-7000-8000-000000000052', 'blobs/good');
        try {
            $_ = $bindAction->execute(new BindBlobPointerInput($s1->uploadId, $nodeId, $revId, 'messenger', 'messenger.message', self::ENTITY_ID, str_repeat('b', 64)), $ctx);
            self::fail('Expected 422 for SHA-256 mismatch.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.sha256_mismatch', $problem->errorCode);
            self::assertSame(422, $problem->httpStatus());
        }

        // Clean + matching SHA -> 200
        $bound = $bindAction->execute(new BindBlobPointerInput($s1->uploadId, $nodeId, $revId, 'messenger', 'messenger.message', self::ENTITY_ID, $sha), $ctx);
        self::assertStringStartsWith('vaulter:', $bound->vaulterRef);
        self::assertSame(['files.upload.scan_completed.v1', 'files.node.created.v1'], $bound->outboxEvents);

        // PersonalDrive direct link from CRM -> 403
        $persDrive = $driveAction->execute(new EnsureEntityDriveInput('personal_drive', 'org.user', self::USER_ID), $this->makeContext('rest'));
        $persSess = $createSession->execute(new CreateUploadSessionInput($persDrive->driveId, 1024, 'note.txt', 'text/plain'), $this->makeContext('rest'));
        $repo->markScanCompleted(self::ACCOUNT_ID, self::COMPANY_ID, $persSess->uploadId, 'clean', $sha, '01950000-0000-7000-8000-000000000053', 'blobs/p');
        try {
            $_ = $bindAction->execute(new BindBlobPointerInput($persSess->uploadId, $nodeId, $revId, 'crm', 'crm.deal', self::ENTITY_ID, $sha), $this->makeContext('wire', 'crm'));
            self::fail('Expected 403 when binding PersonalDrive blob from CRM.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.access_denied', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }
    }

    public function testCopyPromoteDetachAndLegalHoldAndHitlEnforcement(): void
    {
        $repo = new InMemoryVaultRepo();
        $driveAction = new EnsureEntityDriveAction($repo);
        $userCtx = $this->makeContext('rest');

        $pers = $driveAction->execute(new EnsureEntityDriveInput('personal_drive', 'org.user', self::USER_ID), $userCtx);
        $proj = $driveAction->execute(new EnsureEntityDriveInput('project_drive', 'projects.project', self::PROJECT_ID), $userCtx);
        $ent = $driveAction->execute(new EnsureEntityDriveInput('entity_drive', 'crm.deal', self::ENTITY_ID), $userCtx);

        $persNodeId = '01950000-0000-7000-8000-000000000060';
        $blobId = '01950000-0000-7000-8000-000000000061';
        $repo->seedFileNode($pers->driveId, $persNodeId, 'draft.docx', $blobId, 'files', self::USER_ID, 'personal_drive', self::USER_ID);

        // Promote from PersonalDrive -> ProjectDrive (0 S3 copy)
        $promote = new PromotePersonalNodeAction($repo, $repo);
        $promoted = $promote->execute(new PromotePersonalNodeInput($persNodeId, $proj->driveId), $userCtx);
        self::assertSame(0, $promoted->s3CopiesPerformed);
        self::assertSame($blobId, $promoted->blobId);
        self::assertSame('files.node.moved.v1', $promoted->outboxEvent);

        // Copy CoW into EntityDrive (0 S3 copy)
        $copy = new CopyNodeToEntityDriveAction($repo, $repo);
        $copied = $copy->execute(new CopyNodeToEntityDriveInput($persNodeId, $ent->driveId), $userCtx);
        self::assertSame(0, $copied->s3CopiesPerformed);
        self::assertSame($blobId, $copied->blobId);
        self::assertSame('files.node.created.v1', $copied->outboxEvent);

        // HITL negative tests: MoveNodeAction and UpdateNodeGrantAction without at1: fail
        $move = new MoveNodeAction($repo, $repo);
        try {
            $_ = $move->execute(new MoveNodeInput($persNodeId, $ent->driveId), $userCtx);
            self::fail('Expected HITL confirmation requirement on MoveNodeAction.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }

        $grant = new UpdateNodeGrantAction($repo, $repo);
        try {
            $_ = $grant->execute(new UpdateNodeGrantInput($persNodeId, 'org_user', self::OTHER_USER_ID, 'viewer'), $userCtx);
            self::fail('Expected HITL confirmation requirement on UpdateNodeGrantAction.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }

        // Valid at1: passes HITL
        $grantResult = $grant->execute(new UpdateNodeGrantInput($persNodeId, 'org_user', self::OTHER_USER_ID, 'viewer', null, 'at1:approval-123456'), $userCtx);
        self::assertSame(['files.acl.effective_permissions_changed.v1', 'files.inheritance.changed.v1'], $grantResult->outboxEvents);

        // DetachNodePointers negative tests: wrong caller_cell -> 403; LegalHold -> 423
        $detach = new DetachNodePointersAction($repo);
        $crmNodeId = '01950000-0000-7000-8000-000000000062';
        $repo->seedFileNode($ent->driveId, $crmNodeId, 'contract.pdf', $blobId, 'crm', self::ENTITY_ID, 'entity_drive');

        try {
            $_ = $detach->execute(new DetachNodePointersInput('crm', self::ENTITY_ID, [$crmNodeId]), $this->makeContext('wire', 'messenger'));
            self::fail('Expected 403 caller_cell_forbidden.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.caller_cell_forbidden', $problem->errorCode);
            self::assertSame(403, $problem->httpStatus());
        }

        $repo->legalHolds[$crmNodeId] = true;
        try {
            $_ = $detach->execute(new DetachNodePointersInput('crm', self::ENTITY_ID, [$crmNodeId]), $this->makeContext('wire', 'crm'));
            self::fail('Expected 423 blocked_by_legal_hold.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.blocked_by_legal_hold', $problem->errorCode);
            self::assertSame(423, $problem->httpStatus());
        }
    }

    public function testEntityAuthorityBatch100RedactedBadgeAntiOracleAndDeadlineBudget(): void
    {
        $repo = new InMemoryVaultRepo();
        $driveAction = new EnsureEntityDriveAction($repo);
        $ctx = $this->makeContext('wire', 'crm');
        $ent = $driveAction->execute(new EnsureEntityDriveInput('entity_drive', 'crm.deal', self::ENTITY_ID), $ctx);

        $accessItems = [];
        $summaryItems = [];
        $existIds = [];
        for ($i = 1; $i <= 100; ++$i) {
            $nid = sprintf('01950000-0000-7000-8000-%012x', $i);
            if ($i <= 50) {
                $repo->seedFileNode($ent->driveId, $nid, "file-{$i}.pdf", '01950000-0000-7000-8000-0000000000f1', 'crm', self::ENTITY_ID, 'entity_drive');
            } elseif ($i <= 75) {
                // Hidden personal drive node owned by another user -> indistinguishable from missing!
                $repo->seedFileNode($ent->driveId, $nid, "secret-{$i}.pdf", '01950000-0000-7000-8000-0000000000f2', 'files', self::OTHER_USER_ID, 'personal_drive', self::OTHER_USER_ID);
            }
            $accessItems[] = new FilesEntityRefItemDto('files.node', $nid);
            $summaryItems[] = new FilesSummaryRefDto('files.node', $nid);
            $existIds[] = $nid;
        }

        $resolveQuery = new ResolveFilesAccessBatchQuery($repo);
        $accessOut = $resolveQuery->execute(new ResolveFilesAccessBatchInput($accessItems), $ctx);
        self::assertCount(100, $accessOut->results);
        self::assertTrue($accessOut->results[0]->visible);
        self::assertFalse($accessOut->results[60]->visible); // hidden personal node
        self::assertFalse($accessOut->results[90]->visible); // non-existent node
        // Anti-oracle indistinguishability: hidden and non-existent produce identical shapes
        self::assertSame($accessOut->results[60]->allowedActions, $accessOut->results[90]->allowedActions);
        self::assertSame($accessOut->results[60]->aclVersion, $accessOut->results[90]->aclVersion);
        self::assertSame($accessOut->results[60]->lifecycleState, $accessOut->results[90]->lifecycleState);

        // RedactedEntityBadge when forceRedactedBadge / missing addon slot
        $summaryQuery = new GetFilesSummaryBatchQuery($repo);
        $summaryOut = $summaryQuery->execute(new GetFilesSummaryBatchInput($summaryItems, forceRedactedBadge: true), $ctx);
        self::assertCount(50, $summaryOut->items);
        self::assertTrue($summaryOut->items[0]->redactedBadge);
        self::assertNull($summaryOut->items[0]->subtitle);
        self::assertNull($summaryOut->items[0]->statusBadge);

        $existsQuery = new CheckFilesExistBatchQuery($repo);
        $existsOut = $existsQuery->execute(new CheckFilesExistBatchInput($existIds), $ctx);
        self::assertCount(75, $existsOut->existingIds);

        // WireDeadlineBudget < 151ms must reject
        $expiredCtx = $this->makeContext('wire', 'crm', deadlineNs: (int) hrtime(true) + 50_000_000);
        try {
            $_ = $resolveQuery->execute(new ResolveFilesAccessBatchInput([$accessItems[0]]), $expiredCtx);
            self::fail('Expected 504 deadline_exceeded when remaining budget < 151ms.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.deadline_exceeded', $problem->errorCode);
            self::assertSame(504, $problem->httpStatus());
        }
    }

    public function testQueriesConsumersAndProblemMapperWorkEndToEnd(): void
    {
        $repo = new InMemoryVaultRepo();
        $ctx = $this->makeContext('rest');
        $driveAction = new EnsureEntityDriveAction($repo);
        $ent = $driveAction->execute(new EnsureEntityDriveInput('entity_drive', 'crm.deal', self::ENTITY_ID), $ctx);

        $folderAction = new CreateFolderAction($repo, $repo);
        $folder = $folderAction->execute(new CreateFolderInput($ent->driveId, 'Contracts'), $ctx);

        $nodeId = '01950000-0000-7000-8000-000000000070';
        $repo->seedFileNode($ent->driveId, $nodeId, 'Contract_2026.pdf', '01950000-0000-7000-8000-000000000071', 'crm', self::ENTITY_ID, 'entity_drive', null, $folder->nodeId);

        $searchOut = (new SearchNodesQuery($repo))->execute(new SearchNodesInput('Contract', $ent->driveId), $ctx);
        self::assertCount(1, $searchOut->items);

        $listOut = (new ListFolderQuery($repo, $repo))->execute(new ListFolderInput($ent->driveId, $folder->nodeId), $ctx);
        self::assertCount(1, $listOut->items);

        $metaOut = (new GetNodeMetaQuery($repo, $repo))->execute(new GetNodeMetaInput($nodeId), $ctx);
        self::assertSame('Contract_2026.pdf', $metaOut->name);

        $batchMetaOut = (new GetNodeMetaBatchQuery($repo))->execute(new GetNodeMetaBatchInput([$nodeId]), $this->makeContext('wire', 'messenger'));
        self::assertCount(1, $batchMetaOut->items);

        // Consumers
        $provisionConsumer = new EagerEntityDriveProvisionConsumer($repo);
        $provisionConsumer->handle($this->makeDelivery('core.entity.created.v1', [
            'company_id' => self::COMPANY_ID,
            'entity_type' => 'projects.project',
            'entity_id' => self::PROJECT_ID,
            'drive_profile' => 'project_drive',
        ]));

        // Company transfer blocked by LegalHold
        $projDrive = $repo->findByEntity(self::ACCOUNT_ID, self::COMPANY_ID, 'projects.project', self::PROJECT_ID);
        self::assertNotNull($projDrive);
        $repo->legalHolds[(string) $projDrive['drive_id']] = true;
        $transferConsumer = new FilesEntityCompanyTransferConsumer($repo);
        try {
            $transferConsumer->handle($this->makeDelivery('core.entity.company_transferred.v1', [
                'from_company_id' => self::COMPANY_ID,
                'to_company_id' => '01950000-0000-7000-8000-000000000088',
                'entity_type' => 'projects.project',
                'entity_id' => self::PROJECT_ID,
            ]));
            self::fail('Expected 402-FZ LegalHold to block entity company transfer.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.blocked_by_legal_hold', $problem->errorCode);
            self::assertSame(423, $problem->httpStatus());
        }

        // Merged & Archived consumers
        $mergedConsumer = new FilesEntityMergedConsumer($repo, $repo);
        $mergedConsumer->handle($this->makeDelivery('core.entity.merged.v1', [
            'company_id' => self::COMPANY_ID,
            'entity_type' => 'crm.deal',
            'source_entity_id' => self::ENTITY_ID,
            'target_entity_id' => self::PROJECT_ID,
        ]));
        $archivedConsumer = new FilesEntityArchivedConsumer($repo);
        $archivedConsumer->handle($this->makeDelivery('org.employee.offboarded.v1', [
            'company_id' => self::COMPANY_ID,
            'user_id' => self::USER_ID,
        ]));

        // FilesDomainProblemMapper -> DomainProblem + ProblemProjector
        $mapper = new FilesDomainProblemMapper();
        $resp = $mapper->toRestResponse(
            new \RuntimeException('boom'),
            Request::create('/api/v1/files/test', 'GET'),
        );
        self::assertSame(500, $resp->getStatusCode());
        self::assertSame('application/problem+json', $resp->headers->get('Content-Type'));
    }

    private function makeContext(
        string $channel = 'rest',
        ?string $callerCell = null,
        ?int $deadlineNs = null,
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::USER_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: 'root.sales',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000010'),
            idempotencyKey: null,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: $deadlineNs ?? ((int) hrtime(true) + 10_000_000_000),
            channel: $channel,
            callerCell: $callerCell,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function makeDelivery(string $eventType, array $payload): ConsumedDelivery
    {
        return new ConsumedDelivery(
            deliveryId: '01950000-0000-7000-8000-000000000901',
            deliveryCreatedAtRaw: '2026-12-04T00:00:00Z',
            eventId: '01950000-0000-7000-8000-000000000902',
            eventCreatedAtRaw: '2026-12-04T00:00:00Z',
            leaseToken: '01950000-0000-7000-8000-000000000903',
            workerFencingToken: 1,
            attempts: 1,
            outOfOrderDeferrals: 0,
            envelope: new EventEnvelope(
                eventId: '01950000-0000-7000-8000-000000000902',
                eventType: $eventType,
                schemaVersion: 1,
                occurredAt: new DateTimeImmutable('2026-12-04T00:00:00Z'),
                producerCell: 'crm',
                routingScope: 'intra_account',
                accountId: self::ACCOUNT_ID,
                scopeId: self::COMPANY_ID,
                originScopeType: 'crm.deal',
                originScopeId: self::ENTITY_ID,
                actorType: 'system',
                actorId: null,
                activeRoleId: null,
                orderingKey: 'crm:entity:'.self::ENTITY_ID,
                orderingSeq: 1,
                revision: 1,
                payloadSha256: 'jcs-sha256-v1:'.str_repeat('0', 64),
                traceparent: null,
                causationId: null,
                correlationId: null,
                payload: $payload,
            ),
        );
    }
}

final class InMemoryVaultRepo implements DriveRepository, NodeRepository, UploadSessionRepository
{
    /** @var array<string, array<string, mixed>> */
    public array $drives = [];

    /** @var array<string, array<string, mixed>> */
    public array $nodes = [];

    /** @var array<string, array<string, mixed>> */
    public array $sessions = [];

    /** @var array<string, bool> */
    public array $legalHolds = [];

    private int $seq = 100;

    public function findById(string $accountId, string $companyId, string $id): ?array
    {
        return $this->nodes[$id] ?? $this->drives[$id] ?? $this->sessions[$id] ?? null;
    }

    public function findByEntity(string $accountId, string $companyId, string $entityType, string $entityId): ?array
    {
        foreach ($this->drives as $drive) {
            if ($drive['entity_type'] === $entityType && $drive['entity_id'] === strtolower($entityId)) {
                return $drive;
            }
        }

        return null;
    }

    public function ensureEntityDrive(
        string $accountId,
        string $companyId,
        string $profileCode,
        string $entityType,
        string $entityId,
        string $deterministicDriveId,
        string $rootFolderId,
        array $seedFolders = [],
        array $principalUrns = [],
        int $aclSeq = 1,
    ): array {
        if (isset($this->drives[$deterministicDriveId])) {
            return $this->drives[$deterministicDriveId];
        }

        $record = [
            'drive_id' => $deterministicDriveId,
            'id' => $deterministicDriveId,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'drive_profile' => $profileCode,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'owner_user_id' => $profileCode === 'personal_drive' ? $entityId : null,
            'root_node_id' => $rootFolderId,
            'seed_folders' => $seedFolders,
            'principal_urns' => $principalUrns,
            'acl_seq' => $aclSeq,
            'legal_hold_active' => $this->legalHolds[$deterministicDriveId] ?? false,
        ];
        $this->drives[$deterministicDriveId] = $record;

        return $record;
    }

    public function markFrozenOnOffboard(string $accountId, string $companyId, string $userId): void
    {
        foreach ($this->drives as &$drive) {
            if (($drive['owner_user_id'] ?? '') === $userId) {
                $drive['frozen'] = true;
            }
        }
    }

    public function archiveEntityDrive(string $accountId, string $companyId, string $entityType, string $entityId): void
    {
        foreach ($this->drives as &$drive) {
            if ($drive['entity_type'] === $entityType && $drive['entity_id'] === $entityId) {
                $drive['archived'] = true;
            }
        }
    }

    public function transferEntityCompany(string $accountId, string $fromCompanyId, string $toCompanyId, string $entityType, string $entityId): void
    {
        foreach ($this->drives as &$drive) {
            if ($drive['entity_type'] === $entityType && $drive['entity_id'] === $entityId) {
                $drive['company_id'] = $toCompanyId;
            }
        }
    }

    public function seedFileNode(
        string $driveId,
        string $nodeId,
        string $name,
        string $blobId,
        string $ownerCell,
        string $ownerEntityId,
        string $profile,
        ?string $ownerUserId = null,
        ?string $parentId = null,
    ): void {
        $this->nodes[$nodeId] = [
            'id' => $nodeId,
            'node_id' => $nodeId,
            'account_id' => '01950000-0000-7000-8000-000000000001',
            'company_id' => '01950000-0000-7000-8000-000000000002',
            'drive_id' => $driveId,
            'parent_id' => $parentId,
            'name' => $name,
            'kind' => 'file',
            'blob_id' => $blobId,
            'owner_cell' => $ownerCell,
            'owner_entity_id' => $ownerEntityId,
            'drive_profile' => $profile,
            'owner_user_id' => $ownerUserId,
            'mime_type' => 'application/pdf',
            'byte_size' => 1024,
            'sha256_plain' => str_repeat('a', 64),
        ];
    }

    public function findManyByIds(string $accountId, string $companyId, array $nodeIds): array
    {
        $out = [];
        foreach ($nodeIds as $id) {
            if (isset($this->nodes[$id])) {
                $out[] = $this->nodes[$id];
            }
        }

        return $out;
    }

    public function listChildren(string $accountId, string $companyId, string $driveId, ?string $folderId, ?string $afterId, int $limit): array
    {
        $items = array_values(array_filter(
            $this->nodes,
            static fn (array $n): bool => $n['drive_id'] === $driveId && ($folderId === null || ($n['parent_id'] ?? null) === $folderId),
        ));

        return ['items' => array_slice($items, 0, $limit), 'next_cursor' => null];
    }

    public function search(string $accountId, string $companyId, ?string $driveId, string $query, ?string $afterId, int $limit): array
    {
        $items = array_values(array_filter(
            $this->nodes,
            static fn (array $n): bool => ($driveId === null || $n['drive_id'] === $driveId) && str_contains(strtolower((string) $n['name']), strtolower($query)),
        ));

        return ['items' => array_slice($items, 0, $limit), 'next_cursor' => null];
    }

    public function createFolder(string $accountId, string $companyId, string $driveId, ?string $parentId, string $name, string $createdByUserId, ?string $nodeId = null): array
    {
        $id = $nodeId ?? sprintf('01950000-0000-7000-8000-%012x', ++$this->seq);
        $folder = [
            'id' => $id,
            'node_id' => $id,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'drive_id' => $driveId,
            'parent_id' => $parentId,
            'name' => $name,
            'kind' => 'folder',
            'created_by_user_id' => $createdByUserId,
        ];
        $this->nodes[$id] = $folder;

        return $folder;
    }

    public function copyCowNode(string $accountId, string $companyId, string $sourceNodeId, string $targetDriveId, ?string $targetParentId, string $actorUserId, ?string $newName = null): array
    {
        $src = $this->nodes[$sourceNodeId];
        $id = sprintf('01950000-0000-7000-8000-%012x', ++$this->seq);
        $copy = $src;
        $copy['id'] = $id;
        $copy['node_id'] = $id;
        $copy['drive_id'] = $targetDriveId;
        $copy['parent_id'] = $targetParentId;
        $copy['drive_profile'] = $this->drives[$targetDriveId]['drive_profile'] ?? 'entity_drive';
        $this->nodes[$id] = $copy;

        return $copy;
    }

    public function moveNode(string $accountId, string $companyId, string $nodeId, string $targetDriveId, ?string $targetParentId, ?string $newName = null): array
    {
        $this->nodes[$nodeId]['drive_id'] = $targetDriveId;
        $this->nodes[$nodeId]['parent_id'] = $targetParentId;
        $this->nodes[$nodeId]['drive_profile'] = $this->drives[$targetDriveId]['drive_profile'] ?? 'project_drive';
        if ($newName !== null) {
            $this->nodes[$nodeId]['name'] = $newName;
        }

        return $this->nodes[$nodeId];
    }

    public function detachPointers(string $accountId, string $companyId, string $ownerCell, string $ownerEntityId, array $pointerIds): array
    {
        foreach ($pointerIds as $id) {
            if (isset($this->nodes[$id])) {
                $this->nodes[$id]['trashed_at'] = '2026-12-04T00:00:00Z';
            }
        }

        return $pointerIds;
    }

    public function updateGrant(string $accountId, string $companyId, string $nodeId, string $subjectKind, string $subjectId, string $grantRole, ?string $externalShareTtlIso = null): array
    {
        return ['node_id' => $nodeId, 'grant_role' => $grantRole, 'external_share_ttl_iso' => $externalShareTtlIso];
    }

    public function hasActiveLegalHold(string $accountId, string $companyId, string $nodeId): bool
    {
        return $this->legalHolds[$nodeId] ?? false;
    }

    public function checkExistsBatch(string $accountId, string $companyId, array $nodeIds): array
    {
        $res = [];
        foreach ($nodeIds as $id) {
            $res[$id] = [
                'exists' => isset($this->nodes[$id]),
                'legal_hold_active' => $this->legalHolds[$id] ?? false,
            ];
        }

        return $res;
    }

    public function createSession(
        string $accountId,
        string $companyId,
        string $driveId,
        ?string $parentId,
        string $name,
        int $byteSize,
        string $mimeType,
        ?string $expectedSha256,
        string $callerService,
        string $clientUploadKey,
        string $actorUserId,
        int $chunkSizeBytes = 4_194_304,
    ): array {
        $id = sprintf('01950000-0000-7000-8000-%012x', ++$this->seq);
        $record = [
            'upload_id' => $id,
            'upload_token' => $id,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'drive_id' => $driveId,
            'byte_size' => $byteSize,
            'received_bytes' => 0,
            'expected_sha256' => $expectedSha256,
            'caller_service' => $callerService,
            'scan_status' => 'pending',
            'expires_at' => '2026-12-04T08:00:00Z',
        ];
        $this->sessions[$id] = $record;

        return $record;
    }

    public function findByToken(string $accountId, string $companyId, string $uploadToken): ?array
    {
        return $this->sessions[$uploadToken] ?? null;
    }

    public function findSessionById(string $id): ?array
    {
        return $this->sessions[$id] ?? null;
    }

    public function advanceOffset(string $accountId, string $companyId, string $uploadId, int $expectedOffset, int $nextOffset): void
    {
        $this->sessions[$uploadId]['received_bytes'] = $nextOffset;
    }

    public function markScanCompleted(string $accountId, string $companyId, string $uploadId, string $scanStatus, string $sha256Plain, string $blobId, string $storageKey, ?string $dekWrappedB64 = null, ?string $keyId = null): array
    {
        $this->sessions[$uploadId]['scan_status'] = $scanStatus;
        $this->sessions[$uploadId]['sha256_plain'] = $sha256Plain;
        $this->sessions[$uploadId]['blob_id'] = $blobId;
        $this->sessions[$uploadId]['storage_key'] = $storageKey;

        return $this->sessions[$uploadId];
    }

    public function bindPointer(string $accountId, string $companyId, string $uploadId, string $nodeId, string $revisionId, string $ownerCell, string $ownerEntityType, string $ownerEntityId, ?string $expectedSha256 = null): array
    {
        $blobId = (string) ($this->sessions[$uploadId]['blob_id'] ?? $uploadId);

        return [
            'blob_id' => $blobId,
            'vaulter_ref' => sprintf('vaulter:%s:%s:%s', $accountId, $blobId, $nodeId),
        ];
    }
}
