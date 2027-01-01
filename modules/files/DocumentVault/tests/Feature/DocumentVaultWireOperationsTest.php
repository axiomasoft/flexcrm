<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Tests\Feature;

use DateTimeImmutable;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Outbox\Contracts\ConsumedDelivery;
use Flex\Wire\Client\WireDeadlineBudget;
use Flex\Wire\Client\WireDeadlineClass;
use Flex\Wire\Signing\InMemoryRingNonceStore;
use Flex\Wire\Signing\KeyRingInterface;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\Signing\WireKey;
use Flex\Wire\Signing\WireSignatureVerifier;
use Flex\Wire\WireError;
use Flex\Wire\WireOperation;
use Flex\Wire\WireOutcome;
use Flex\Wire\WireProtocol;
use Flex\Wire\WireRequest;
use Flex\Wire\WireResult;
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
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmNodeDeletionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesDomainProblemMapper;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Operations\OperationContext;
use Flex\Sdk\ValueObjects\UuidV7;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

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
    private const string HITL_SECRET = 'e81-hitl-test-signing-secret-32b';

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
        $persSess = $createSession->execute(new CreateUploadSessionInput($persDrive->driveId, 1024, 'note.txt', 'text/plain', callerService: 'crm'), $this->makeContext('rest'));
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

        // HITL negative tests: MoveNodeAction and UpdateNodeGrantAction without valid signed at1: fail closed (428)
        $move = new MoveNodeAction($repo, $repo, confirmationSecret: self::HITL_SECRET);
        try {
            $_ = $move->execute(new MoveNodeInput($persNodeId, $ent->driveId), $userCtx);
            self::fail('Expected HITL confirmation requirement on MoveNodeAction.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }

        $grant = new UpdateNodeGrantAction($repo, $repo, confirmationSecret: self::HITL_SECRET);
        foreach ([null, 'at1:approval-123456'] as $badToken) {
            try {
                $_ = $grant->execute(new UpdateNodeGrantInput($persNodeId, 'org_user', self::OTHER_USER_ID, 'viewer', null, $badToken), $userCtx);
                self::fail('Expected HITL confirmation requirement on UpdateNodeGrantAction.');
            } catch (DomainProblem $problem) {
                self::assertSame('files.confirmation_required', $problem->errorCode);
                self::assertSame(428, $problem->httpStatus());
            }
        }

        // Valid signed at1: ticket passes HITL
        $grantTicket = FlexCrmDrivePermissionGuard::issueSignedConfirmationTicket(
            ctx: $userCtx,
            operationId: UpdateNodeGrantAction::OPERATION_ID,
            payload: [
                'node_id' => strtolower($persNodeId),
                'subject_kind' => 'org_user',
                'subject_id' => strtolower(self::OTHER_USER_ID),
                'grant_role' => 'viewer',
                'external_share_ttl_iso' => null,
            ],
            signingSecret: self::HITL_SECRET,
        );
        $grantResult = $grant->execute(new UpdateNodeGrantInput($persNodeId, 'org_user', self::OTHER_USER_ID, 'viewer', null, $grantTicket), $userCtx);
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

        // Each query file also declares its input item types.
        $resolveQuery = new ResolveFilesAccessBatchQuery($repo);
        $summaryQuery = new GetFilesSummaryBatchQuery($repo);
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

        $accessOut = $resolveQuery->execute(new ResolveFilesAccessBatchInput($accessItems), $ctx);
        self::assertCount(100, $accessOut->results);
        self::assertTrue($accessOut->results[0]->visible);
        self::assertFalse($accessOut->results[60]->visible); // hidden personal node
        self::assertFalse($accessOut->results[90]->visible); // non-existent node
        // Anti-oracle indistinguishability: hidden and non-existent produce identical shapes
        self::assertSame($accessOut->results[60]->allowedActions, $accessOut->results[90]->allowedActions);
        self::assertSame($accessOut->results[60]->aclVersion, $accessOut->results[90]->aclVersion);
        self::assertSame($accessOut->results[60]->lifecycleState, $accessOut->results[90]->lifecycleState);

        // RedactedEntityBadge automatically applied for plan:base-only caller (without forceRedactedBadge: true)
        $baseSummaryOut = $summaryQuery->execute(new GetFilesSummaryBatchInput($summaryItems), $ctx);
        self::assertCount(50, $baseSummaryOut->items);
        self::assertTrue($baseSummaryOut->items[0]->redactedBadge);
        self::assertSame('Protected File', $baseSummaryOut->items[0]->title);
        self::assertNull($baseSummaryOut->items[0]->subtitle);
        self::assertNull($baseSummaryOut->items[0]->statusBadge);

        // Caller with addon:storage receives unredacted preview card
        $fullCtx = $this->makeContext('wire', 'crm', slots: ['plan:base', 'addon:storage']);
        $fullSummaryOut = $summaryQuery->execute(new GetFilesSummaryBatchInput($summaryItems), $fullCtx);
        self::assertCount(50, $fullSummaryOut->items);
        self::assertFalse($fullSummaryOut->items[0]->redactedBadge);
        self::assertSame('file-1.pdf', $fullSummaryOut->items[0]->title);
        self::assertSame('application/pdf', $fullSummaryOut->items[0]->subtitle);
        self::assertSame('active', $fullSummaryOut->items[0]->statusBadge);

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

        $searchOut = (new SearchNodesQuery($repo))->execute(new SearchNodesInput('Contract_2026', $ent->driveId), $ctx);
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
        $transferConsumer = new FilesEntityCompanyTransferConsumer($repo, $repo);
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
        $archivedConsumer = new FilesEntityArchivedConsumer($repo, $repo);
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

    public function testWireProtocolFlexCrmHeadersSignedErrorsAndDeadlineBudget(): void
    {
        $nowMs = 1_795_975_200_000;
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/cells.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $cells = array_column($manifest['cells'], 'id');
        $headers = new WireHeaderConfig(
            prefix: 'FlexCrm',
            localCell: 'files',
            cells: $cells,
            controlPlaneCell: 'central',
        );
        $keys = new class implements KeyRingInterface {
            public function signingKey(string $issuerCell): WireKey
            {
                return $this->verificationKey($issuerCell, 'active');
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'active'
                    ? new WireKey('active', hash('sha256', 'wire-test-key/'.$issuerCell, true))
                    : null;
            }
        };
        $callerProtocol = new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'crm', $cells, 'central'),
            $keys,
            static fn (): int => $nowMs,
        );
        $receiverProtocol = new WireProtocol(
            $headers,
            $keys,
            static fn (): int => $nowMs,
            nonceStore: new InMemoryRingNonceStore(),
        );
        $op = new WireOperation('files.nodes.get_meta_batch', 'POST', '/internal/v1/files/nodes/get-meta-batch', mutation: false);

        // 1. Caller WireDeadlineBudget >= 201ms (CF-14)
        try {
            $_ = WireDeadlineBudget::start(200, static fn (): int => 0)->outboundMs(WireDeadlineClass::Standard);
            self::fail('Caller Wire budget < 201ms must fail.');
        } catch (WireError $error) {
            self::assertSame('deadline_exceeded', $error->errorCode);
            self::assertSame(504, $error->status);
        }
        self::assertSame(151, WireDeadlineBudget::start(201, static fn (): int => 0)->outboundMs(WireDeadlineClass::Standard));

        // 2. Signed request with FlexCrm-* headers verifies cleanly
        $ctx = WireContext::fromClaims([
            'account_id' => self::ACCOUNT_ID,
            'incarnation' => 'inc-1',
            'scope_id' => self::COMPANY_ID,
            'scope_mode' => ScopeMode::Scoped->value,
            'actor_id' => self::USER_ID,
            'active_role_id' => self::ROLE_ID,
            'active_role_slug' => 'files_user',
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issuer_cell' => 'crm',
            'audience_cell' => 'files',
            'issued_at_unix_ms' => $nowMs,
            'nonce' => '0000000000000001',
            'hop_count' => 0,
        ], $headers);

        $signedReq = $callerProtocol->request(
            $op,
            $ctx,
            '01950000-0000-7000-8000-000000000301',
            null,
            '{"node_ids":["01950000-0000-7000-8000-000000000070"]}',
            201,
            '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        );
        self::assertArrayHasKey('FlexCrm-Signature', $signedReq->headers);
        self::assertArrayHasKey('FlexCrm-Context', $signedReq->headers);
        $verifiedCall = $receiverProtocol->verifyRequest($signedReq, $op);
        self::assertSame('crm', $verifiedCall->context->issuerCell);

        // 3. Unsigned request -> 401 invalid_signature with signed Wire rejection (FlexCrm-Signature)
        $unsignedHeaders = $signedReq->headers;
        unset($unsignedHeaders['FlexCrm-Signature']);
        $unsignedReq = new WireRequest($signedReq->method, $signedReq->path, $unsignedHeaders, $signedReq->body);
        try {
            $_ = $receiverProtocol->verifyRequest($unsignedReq, $op);
            self::fail('Unsigned Wire request must be rejected.');
        } catch (WireError $error) {
            self::assertSame(401, $error->status);
            $rejection = $receiverProtocol->rejectRequest($unsignedReq, $error);
            self::assertSame(401, $rejection->status);
            self::assertNotEmpty($rejection->headers['FlexCrm-Signature'] ?? null);
            $receipt = $callerProtocol->verifyResponse($unsignedReq, 'files', $rejection);
            self::assertSame(WireOutcome::NotApplied, $receipt->result->outcome);
        }

        // 4. Stale/expired Wire context -> 401 stale_context with signed rejection
        $staleReceiver = new WireProtocol(
            $headers,
            $keys,
            static fn (): int => $nowMs + WireSignatureVerifier::MAX_SKEW_MS + 5_000,
            nonceStore: new InMemoryRingNonceStore(),
        );
        $freshReqForStale = $callerProtocol->request(
            $op,
            $ctx,
            '01950000-0000-7000-8000-000000000302',
            null,
            '{"node_ids":["01950000-0000-7000-8000-000000000070"]}',
            201,
            '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        );
        try {
            $_ = $staleReceiver->verifyRequest($freshReqForStale, $op);
            self::fail('Expired Wire context must be rejected.');
        } catch (WireError $error) {
            self::assertSame('stale_context', $error->errorCode);
            $rejection = $staleReceiver->rejectRequest($freshReqForStale, $error);
            self::assertSame(401, $rejection->status);
            self::assertNotEmpty($rejection->headers['FlexCrm-Signature'] ?? null);
        }

        // 5. Signed 4xx and 5xx Wire responses carry FlexCrm-Signature and verify cleanly
        foreach ([
            new WireError('blocked_by_legal_hold', 423, 'Active 402-FZ LegalHold.'),
            new WireError('wire_unavailable', 503, 'Temporary downstream fault.', true, 5),
        ] as $idx => $err) {
            $req = $callerProtocol->request(
                $op,
                $ctx,
                sprintf('01950000-0000-7000-8000-00000000031%d', $idx),
                null,
                '{"node_ids":["01950000-0000-7000-8000-000000000070"]}',
                250,
                '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            );
            $call = $receiverProtocol->verifyRequest($req, $op);
            $resp = $receiverProtocol->response($call, $receiverProtocol->failure($err, $call->traceparent));
            self::assertSame($err->status, $resp->status);
            self::assertNotEmpty($resp->headers['FlexCrm-Signature'] ?? null);
            $receipt = $callerProtocol->verifyResponse($req, 'files', $resp);
            self::assertSame($err->status, $receipt->result->status);
            self::assertSame($err->errorCode, $receipt->result->problem?->error_code ?? null);
        }

        // 6. ExposeWire attributes on all 5 DocumentVault operations instantiate cleanly
        foreach ([
            GetNodeMetaBatchQuery::class,
            DetachNodePointersAction::class,
            CopyNodeToEntityDriveAction::class,
            CreateUploadSessionAction::class,
            BindBlobPointerAction::class,
        ] as $opClass) {
            $attrs = (new ReflectionClass($opClass))->getAttributes(ExposeWire::class);
            self::assertCount(1, $attrs);
            self::assertInstanceOf(ExposeWire::class, $attrs[0]->newInstance());
        }
    }

    public function testJcsIdempotencyReplayAndConflictForSessionBindAndCopy(): void
    {
        $repo = new InMemoryVaultRepo();
        $driveAction = new EnsureEntityDriveAction($repo);
        $wireCtx = $this->makeContext('wire', 'messenger', idempotencyKey: 'idem-bind-1');
        $ent = $driveAction->execute(new EnsureEntityDriveInput('entity_drive', 'crm.deal', self::ENTITY_ID), $wireCtx);
        $sha = str_repeat('c', 64);

        // 1. create_session JCS replay & conflict
        $createSession = new CreateUploadSessionAction($repo, $repo);
        $s1 = $createSession->execute(new CreateUploadSessionInput($ent->driveId, 4096, 'doc.pdf', 'application/pdf', null, $sha, 'messenger', 'client-key-1'), $wireCtx);
        $s2 = $createSession->execute(new CreateUploadSessionInput($ent->driveId, 4096, 'doc.pdf', 'application/pdf', null, $sha, 'messenger', 'client-key-1'), $wireCtx);
        self::assertSame($s1->uploadId, $s2->uploadId);
        self::assertSame($s1->uploadToken, $s2->uploadToken);
        try {
            $_ = $createSession->execute(new CreateUploadSessionInput($ent->driveId, 8192, 'doc.pdf', 'application/pdf', null, $sha, 'messenger', 'client-key-1'), $wireCtx);
            self::fail('Expected 409 idempotency_conflict on mismatched create_session payload.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.idempotency_conflict', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // 2. bind_pointer JCS replay & conflict
        $repo->markScanCompleted(self::ACCOUNT_ID, self::COMPANY_ID, $s1->uploadId, 'clean', $sha, '01950000-0000-7000-8000-000000000401', 'blobs/doc.enc');
        $bind = new BindBlobPointerAction($repo, $repo);
        $nodeId = '01950000-0000-7000-8000-000000000402';
        $revId = '01950000-0000-7000-8000-000000000403';
        $b1 = $bind->execute(new BindBlobPointerInput($s1->uploadId, $nodeId, $revId, 'messenger', 'messenger.message', self::ENTITY_ID, $sha), $wireCtx);
        $b2 = $bind->execute(new BindBlobPointerInput($s1->uploadId, $nodeId, $revId, 'messenger', 'messenger.message', self::ENTITY_ID, $sha), $wireCtx);
        self::assertSame($b1->vaulterRef, $b2->vaulterRef);
        try {
            $_ = $bind->execute(new BindBlobPointerInput($s1->uploadId, '01950000-0000-7000-8000-000000000404', $revId, 'messenger', 'messenger.message', self::ENTITY_ID, $sha), $wireCtx);
            self::fail('Expected 409 idempotency_conflict on mismatched bind_pointer payload.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.idempotency_conflict', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }

        // 3. copy_to_entity_drive JCS replay & conflict
        $srcNodeId = '01950000-0000-7000-8000-000000000405';
        $repo->seedFileNode($ent->driveId, $srcNodeId, 'source.pdf', '01950000-0000-7000-8000-000000000406', 'messenger', self::ENTITY_ID, 'entity_drive');
        $targetDrive = $driveAction->execute(new EnsureEntityDriveInput('project_drive', 'projects.project', self::PROJECT_ID), $wireCtx);
        $copy = new CopyNodeToEntityDriveAction($repo, $repo);
        $copyCtx = $this->makeContext('wire', 'messenger', idempotencyKey: 'idem-copy-1');
        $c1 = $copy->execute(new CopyNodeToEntityDriveInput($srcNodeId, $targetDrive->driveId, newName: 'copy.pdf'), $copyCtx);
        $c2 = $copy->execute(new CopyNodeToEntityDriveInput($srcNodeId, $targetDrive->driveId, newName: 'copy.pdf'), $copyCtx);
        self::assertSame($c1->nodeId, $c2->nodeId);
        try {
            $_ = $copy->execute(new CopyNodeToEntityDriveInput($srcNodeId, $targetDrive->driveId, newName: 'other.pdf'), $copyCtx);
            self::fail('Expected 409 idempotency_conflict on mismatched copy_to_entity_drive payload.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.idempotency_conflict', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
    }

    public function testPromotePersonalNodeConditionalOnTaintMergedPaginationAndDeletionGuardFailClosed(): void
    {
        $repo = new InMemoryVaultRepo();
        $driveAction = new EnsureEntityDriveAction($repo);
        $userCtx = $this->makeContext('rest');
        $pers = $driveAction->execute(new EnsureEntityDriveInput('personal_drive', 'org.user', self::USER_ID), $userCtx);
        $proj = $driveAction->execute(new EnsureEntityDriveInput('project_drive', 'projects.project', self::PROJECT_ID), $userCtx);

        // 1. PromotePersonalNodeAction ConditionalOnTaint
        $cleanNode = '01950000-0000-7000-8000-000000000501';
        $taintedNode = '01950000-0000-7000-8000-000000000502';
        $repo->seedFileNode($pers->driveId, $cleanNode, 'clean.pdf', '01950000-0000-7000-8000-000000000511', 'files', self::USER_ID, 'personal_drive', self::USER_ID);
        $repo->seedFileNode($pers->driveId, $taintedNode, 'tainted.pdf', '01950000-0000-7000-8000-000000000512', 'files', self::USER_ID, 'personal_drive', self::USER_ID);

        $promote = new PromotePersonalNodeAction($repo, $repo, confirmationSecret: self::HITL_SECRET);
        $cleanOut = $promote->execute(new PromotePersonalNodeInput($cleanNode, $proj->driveId, tainted: false), $userCtx);
        self::assertSame('files.node.moved.v1', $cleanOut->outboxEvent);

        try {
            $_ = $promote->execute(new PromotePersonalNodeInput($taintedNode, $proj->driveId, tainted: true), $userCtx);
            self::fail('Expected 428 confirmation_required when tainted=true without ticket.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.confirmation_required', $problem->errorCode);
            self::assertSame(428, $problem->httpStatus());
        }

        $promoteTicket = FlexCrmDrivePermissionGuard::issueSignedConfirmationTicket(
            ctx: $userCtx,
            operationId: PromotePersonalNodeAction::OPERATION_ID,
            payload: [
                'node_id' => strtolower($taintedNode),
                'target_drive_id' => strtolower($proj->driveId),
                'target_parent_id' => null,
                'new_name' => null,
            ],
            signingSecret: self::HITL_SECRET,
        );
        $taintedOut = $promote->execute(new PromotePersonalNodeInput($taintedNode, $proj->driveId, confirmationToken: $promoteTicket, tainted: true), $userCtx);
        self::assertSame(0, $taintedOut->s3CopiesPerformed);

        // 2. FilesEntityMergedConsumer cursor pagination (> 100 items -> 250 items)
        $srcDealId = '01950000-0000-7000-8000-000000000520';
        $dstDealId = '01950000-0000-7000-8000-000000000521';
        $srcDealDrive = $driveAction->execute(new EnsureEntityDriveInput('entity_drive', 'crm.deal', $srcDealId), $userCtx);
        $dstDealDrive = $driveAction->execute(new EnsureEntityDriveInput('entity_drive', 'crm.deal', $dstDealId), $userCtx);

        $seededIds = [];
        for ($i = 1; $i <= 250; ++$i) {
            $nid = sprintf('01950000-0000-7000-8000-000000001%03x', $i);
            $repo->seedFileNode($srcDealDrive->driveId, $nid, "merged-{$i}.pdf", '01950000-0000-7000-8000-000000000599', 'crm', $srcDealId, 'entity_drive');
            $seededIds[] = $nid;
        }
        (new FilesEntityMergedConsumer($repo, $repo))->handle($this->makeDelivery('core.entity.merged.v1', [
            'company_id' => self::COMPANY_ID,
            'entity_type' => 'crm.deal',
            'source_entity_id' => $srcDealId,
            'target_entity_id' => $dstDealId,
        ]));
        foreach ($seededIds as $nid) {
            self::assertSame($dstDealDrive->driveId, $repo->nodes[$nid]['drive_id']);
        }

        // 3. FlexCrmNodeDeletionGuard fails closed when repositories are null
        $guard = new FlexCrmNodeDeletionGuard();
        try {
            $guard->assertCanDelete(self::ACCOUNT_ID, self::COMPANY_ID, $dstDealDrive->driveId, [$seededIds[0]]);
            self::fail('Expected FlexCrmNodeDeletionGuard to fail closed when repositories are null.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.legal_hold_custody_unavailable', $problem->errorCode);
            self::assertSame(423, $problem->httpStatus());
        }

        try {
            (new FilesEntityArchivedConsumer($repo))->handle($this->makeDelivery('core.entity.deleted.v1', [
                'company_id' => self::COMPANY_ID,
                'entity_type' => 'crm.deal',
                'entity_id' => $dstDealId,
            ]));
            self::fail('Expected FilesEntityArchivedConsumer to fail closed when repositories are null.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.legal_hold_custody_unavailable', $problem->errorCode);
            self::assertSame(423, $problem->httpStatus());
        }

        try {
            (new FilesEntityCompanyTransferConsumer($repo))->handle($this->makeDelivery('core.entity.company_transferred.v1', [
                'from_company_id' => self::COMPANY_ID,
                'to_company_id' => '01950000-0000-7000-8000-000000000088',
                'entity_type' => 'crm.deal',
                'entity_id' => $dstDealId,
            ]));
            self::fail('Expected FilesEntityCompanyTransferConsumer to fail closed when repositories are null.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.legal_hold_custody_unavailable', $problem->errorCode);
            self::assertSame(423, $problem->httpStatus());
        }
    }

    /**
     * @param list<string> $slots
     */
    private function makeContext(
        string $channel = 'rest',
        ?string $callerCell = null,
        ?int $deadlineNs = null,
        array $slots = ['plan:base'],
        ?string $idempotencyKey = null,
    ): OperationContext {
        return new OperationContext(
            appId: 'files',
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeScopeId: UuidV7::fromString(self::COMPANY_ID),
            scopeMode: 'company',
            visibleScopeIds: [self::COMPANY_ID],
            actorId: UuidV7::fromString(self::USER_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            scopePath: 'root.sales',
            licensedAppSlots: $slots,
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-000000000010'),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadline: $deadlineNs ?? ((int) hrtime(true) + 10_000_000_000),
            channel: $channel,
            callerApp: $callerCell,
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

    /** @var array<string, array{jcs: string, result: array<string, mixed>}> */
    private array $sessionIdempotency = [];

    /** @var array<string, array{jcs: string, result: array<string, mixed>}> */
    private array $bindIdempotency = [];

    /** @var array<string, array{jcs: string, result: array<string, mixed>}> */
    private array $copyIdempotency = [];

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
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']));

        if ($afterId !== null && $afterId !== '') {
            $items = array_values(array_filter(
                $items,
                static fn (array $n): bool => strcmp((string) $n['id'], $afterId) > 0,
            ));
        }

        $page = array_slice($items, 0, $limit);
        $nextCursor = count($items) > $limit && $page !== [] ? (string) $page[count($page) - 1]['id'] : null;

        return ['items' => $page, 'next_cursor' => $nextCursor];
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

    public function copyCowNode(
        string $accountId,
        string $companyId,
        string $sourceNodeId,
        string $targetDriveId,
        ?string $targetParentId,
        string $actorUserId,
        ?string $newName = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
    ): array {
        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $cacheKey = $accountId.':'.$idempotencyKey;
            if (isset($this->copyIdempotency[$cacheKey])) {
                if ($this->copyIdempotency[$cacheKey]['jcs'] !== $jcsDigest) {
                    throw DocumentVaultProblems::fromCode('idempotency_conflict', 409, detail: 'Idempotency key reused with different copy_to_entity_drive payload.');
                }

                return $this->copyIdempotency[$cacheKey]['result'];
            }
        }

        $src = $this->nodes[$sourceNodeId];
        $id = sprintf('01950000-0000-7000-8000-%012x', ++$this->seq);
        $copy = $src;
        $copy['id'] = $id;
        $copy['node_id'] = $id;
        $copy['drive_id'] = $targetDriveId;
        $copy['parent_id'] = $targetParentId;
        $copy['drive_profile'] = $this->drives[$targetDriveId]['drive_profile'] ?? 'entity_drive';
        if ($newName !== null) {
            $copy['name'] = $newName;
        }
        $this->nodes[$id] = $copy;

        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $this->copyIdempotency[$accountId.':'.$idempotencyKey] = ['jcs' => $jcsDigest, 'result' => $copy];
        }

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
        ?string $jcsDigest = null,
        int $ttlSeconds = 7_200,
    ): array {
        $idemKey = $accountId.':'.$callerService.':'.$clientUploadKey;
        if ($jcsDigest !== null && isset($this->sessionIdempotency[$idemKey])) {
            if ($this->sessionIdempotency[$idemKey]['jcs'] !== $jcsDigest) {
                throw DocumentVaultProblems::fromCode('idempotency_conflict', 409, detail: 'Idempotency key reused with different create_session payload.');
            }

            return $this->sessionIdempotency[$idemKey]['result'];
        }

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
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $ttlSeconds),
        ];
        $this->sessions[$id] = $record;
        if ($jcsDigest !== null) {
            $this->sessionIdempotency[$idemKey] = ['jcs' => $jcsDigest, 'result' => $record];
        }

        return $record;
    }

    public function findByToken(string $accountId, string $companyId, string $uploadToken): ?array
    {
        return $this->sessions[$uploadToken] ?? null;
    }

    public function advanceOffset(
        string $accountId,
        string $companyId,
        string $uploadId,
        int $expectedOffset,
        int $nextOffset,
        ?string $hashState = null,
        ?string $dekWrappedB64 = null,
        ?string $partStorageKey = null,
    ): void {
        $this->sessions[$uploadId]['received_bytes'] = $nextOffset;
        $this->sessions[$uploadId]['hash_state'] = $hashState;
        if ($dekWrappedB64 !== null) {
            $this->sessions[$uploadId]['dek_wrapped'] = $dekWrappedB64;
        }
        if ($partStorageKey !== null) {
            $this->sessions[$uploadId]['part_storage_keys'] ??= [];
            $this->sessions[$uploadId]['part_storage_keys'][] = $partStorageKey;
            $this->sessions[$uploadId]['part_storage_entries'] ??= [];
            $this->sessions[$uploadId]['part_storage_entries'][] = ['key' => $partStorageKey, 'offset' => $expectedOffset];
        }
    }

    public function markScanCompleted(
        string $accountId,
        string $companyId,
        string $uploadId,
        string $scanStatus,
        string $sha256Plain,
        string $blobId,
        string $storageKey,
        ?string $dekWrappedB64 = null,
        ?string $keyId = null,
        ?string $cryptoIdentity = null,
    ): array {
        $this->sessions[$uploadId]['scan_status'] = $scanStatus;
        $this->sessions[$uploadId]['sha256_plain'] = $sha256Plain;
        $this->sessions[$uploadId]['blob_id'] = $blobId;
        $this->sessions[$uploadId]['storage_key'] = $storageKey;
        if ($dekWrappedB64 !== null) {
            $this->sessions[$uploadId]['dek_wrapped'] = $dekWrappedB64;
        }
        if ($cryptoIdentity !== null) {
            $this->sessions[$uploadId]['crypto_identity'] = $cryptoIdentity;
        }

        return $this->sessions[$uploadId];
    }

    public function bindPointer(
        string $accountId,
        string $companyId,
        string $uploadId,
        string $nodeId,
        string $revisionId,
        string $ownerCell,
        string $ownerEntityType,
        string $ownerEntityId,
        ?string $expectedSha256 = null,
        ?string $idempotencyKey = null,
        ?string $jcsDigest = null,
    ): array {
        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $cacheKey = $accountId.':'.$idempotencyKey;
            if (isset($this->bindIdempotency[$cacheKey])) {
                if ($this->bindIdempotency[$cacheKey]['jcs'] !== $jcsDigest) {
                    throw DocumentVaultProblems::fromCode('idempotency_conflict', 409, detail: 'Idempotency key reused with different bind_pointer payload.');
                }

                return $this->bindIdempotency[$cacheKey]['result'];
            }
        }

        $blobId = (string) ($this->sessions[$uploadId]['blob_id'] ?? $uploadId);
        $result = [
            'blob_id' => $blobId,
            'vaulter_ref' => sprintf('vaulter:%s:%s:%s', $accountId, $blobId, $nodeId),
        ];

        if ($idempotencyKey !== null && $jcsDigest !== null) {
            $this->bindIdempotency[$accountId.':'.$idempotencyKey] = ['jcs' => $jcsDigest, 'result' => $result];
        }

        return $result;
    }
}
