<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Tests\Feature;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexCrm\Modules\Collab\Application\Actions\AddDocumentCommentAction;
use FlexCrm\Modules\Collab\Application\Actions\AddMcpDocumentCommentInput;
use FlexCrm\Modules\Collab\Application\Actions\ApplyDocumentProposalAction;
use FlexCrm\Modules\Collab\Application\Actions\ApplyDocumentProposalInput;
use FlexCrm\Modules\Collab\Application\Actions\BumpPermissionVersionAction;
use FlexCrm\Modules\Collab\Application\Actions\CommitDocumentProposalAction;
use FlexCrm\Modules\Collab\Application\Actions\CommitDocumentProposalInput;
use FlexCrm\Modules\Collab\Application\Actions\CreateCollabDocumentAction;
use FlexCrm\Modules\Collab\Application\Actions\CreateCollabDocumentInput;
use FlexCrm\Modules\Collab\Application\Actions\ProposeDocumentEditAction;
use FlexCrm\Modules\Collab\Application\Actions\ProposeMcpDocumentEditInput;
use FlexCrm\Modules\Collab\Application\Consumers\CollabSessionFenceConsumer;
use FlexCrm\Modules\Collab\Application\Consumers\RevocationEpochInvalidationConsumer;
use FlexCrm\Modules\Collab\Application\Dtos\BumpPermissionVersionInput;
use FlexCrm\Modules\Collab\Application\Dtos\ListDocumentCommentsInput;
use FlexCrm\Modules\Collab\Application\Queries\DescribeDocumentInput;
use FlexCrm\Modules\Collab\Application\Queries\DescribeDocumentQuery;
use FlexCrm\Modules\Collab\Application\Queries\GetDocumentReadSnapshotInput;
use FlexCrm\Modules\Collab\Application\Queries\GetDocumentReadSnapshotQuery;
use FlexCrm\Modules\Collab\Application\Queries\GetProposalStatusInput;
use FlexCrm\Modules\Collab\Application\Queries\GetProposalStatusQuery;
use FlexCrm\Modules\Collab\Application\Queries\ListDocumentCommentsQuery;
use FlexCrm\Modules\Collab\Application\Queries\ReadDocumentExcerptInput;
use FlexCrm\Modules\Collab\Application\Queries\ReadDocumentExcerptQuery;
use FlexCrm\Modules\Collab\Application\Queries\SearchDocumentContentInput;
use FlexCrm\Modules\Collab\Application\Queries\SearchDocumentContentQuery;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionRunner;
use FlexCrm\Modules\DocumentVault\Application\Consumers\FilesAclPrincipalSyncConsumer;
use FlexCrm\Modules\DocumentVault\Application\Consumers\FilesEntityAclSyncConsumer;
use FlexCrm\Modules\DocumentVault\Application\Queries\EvaluateFilesAclBatchInput;
use FlexCrm\Modules\DocumentVault\Application\Queries\EvaluateFilesAclBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

final class HybridAclSyncAndCollabWireTest extends TestCase
{
    private const string ACCOUNT_ID = '01950000-0000-7000-8000-000000000001';
    private const string COMPANY_ID = '01950000-0000-7000-8000-000000000002';
    private const string USER_ID = '01950000-0000-7000-8000-000000000003';
    private const string REVOKED_USER_ID = '01950000-0000-7000-8000-000000000099';
    private const string ROLE_ID = '01950000-0000-7000-8000-000000000004';
    private const string DRIVE_ID = '01950000-0000-7000-8000-000000000010';
    private const string NODE_ID = '01950000-0000-7000-8000-000000000011';
    private const string PROPOSAL_ID = '01950000-0000-7000-8000-000000000022';

    public function testHybridPrincipalUrnAclSyncUpdatesMirrorViaCasPublishesDeltaAndDisconnectsWs(): void
    {
        $mirrors = [];
        $memberships = [];
        $redisDeltas = [];
        $disconnected = [];

        $pvService = new FourVectorPermissionVersionService(
            redisPublisher: static function (string $channel, array $delta) use (&$redisDeltas): void {
                $redisDeltas[] = ['channel' => $channel, 'delta' => $delta];
            },
            wsDisconnectHandler: static function (string $acc, string $cmp, array $users, array $pv) use (&$disconnected): void {
                $disconnected[] = ['users' => $users, 'pv' => $pv];
            },
        );

        $entityConsumer = new FilesEntityAclSyncConsumer(
            casMirrorUpdater: static function (array $input) use (&$mirrors): array {
                $key = $input['entity_type'].':'.$input['entity_id'];
                $current = $mirrors[$key]['acl_version'] ?? 0;
                if ($input['previous_acl_version'] !== $current || $input['new_acl_version'] <= $current) {
                    return ['applied' => false, 'current_acl_version' => $current, 'vector' => ['rev_epoch' => 1, 'role_epoch' => 1, 'seat_policy_epoch' => 1, 'acl_epoch' => 1]];
                }
                $mirrors[$key] = ['acl_version' => $input['new_acl_version'], 'principal_urns' => $input['principal_urns']];

                return ['applied' => true, 'current_acl_version' => $input['new_acl_version'], 'vector' => ['rev_epoch' => 1, 'role_epoch' => 1, 'seat_policy_epoch' => 1, 'acl_epoch' => $input['new_acl_version']]];
            },
            pvService: $pvService,
            membershipSyncer: static function (string $acc, string $cmp, array $urns, array $added, array $revoked) use (&$memberships): void {
                foreach ($urns as $urn) {
                    foreach ($added as $uid) {
                        $memberships[$urn][$uid] = true;
                    }
                    foreach ($revoked as $uid) {
                        unset($memberships[$urn][$uid]);
                    }
                }
            },
        );

        $projectUrn = 'urn:flex:project:'.self::DRIVE_ID.':member';
        $entityConsumer->handle($this->makeDelivery('core.entity.acl_changed.v1', [
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'entity_type' => 'projects.project',
            'entity_id' => self::DRIVE_ID,
            'previous_acl_version' => 0,
            'new_acl_version' => 1,
            'principal_urns' => [$projectUrn],
            'added_actor_ids' => [self::USER_ID],
            'revoked_actor_ids' => [self::REVOKED_USER_ID],
        ]));

        self::assertSame(1, $mirrors['projects.project:'.self::DRIVE_ID]['acl_version']);
        self::assertTrue($memberships[$projectUrn][self::USER_ID] ?? false);
        self::assertArrayNotHasKey(self::REVOKED_USER_ID, $memberships[$projectUrn]);
        self::assertCount(1, $redisDeltas);
        self::assertSame(FourVectorPermissionVersionService::PRINCIPAL_SYNC_CHANNEL, $redisDeltas[0]['channel']);
        self::assertSame([self::REVOKED_USER_ID], $disconnected[0]['users']);

        // Principal sync consumer also processes access.assignment.revoked.v1
        $principalConsumer = new FilesAclPrincipalSyncConsumer(
            principalUpdater: static fn (): array => [
                'applied' => true,
                'vector' => ['rev_epoch' => 1, 'role_epoch' => 2, 'seat_policy_epoch' => 1, 'acl_epoch' => 2],
                'revoked_user_ids' => [self::REVOKED_USER_ID],
            ],
            pvService: $pvService,
        );
        $principalConsumer->handle($this->makeDelivery('access.assignment.revoked.v1', [
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'principal_urn' => $projectUrn,
            'actor_user_id' => self::REVOKED_USER_ID,
            'acl_epoch' => 3,
        ]));
        self::assertCount(2, $redisDeltas);
    }

    public function testCollabWireAndMcpLifecycleWithPositiveAndNegativeCases(): void
    {
        $now = 1_700_000_000;
        $ctx = $this->makeContext('wire', 'ai', 'at1:hitl-approved-1');
        $yDocMutated = false;
        $suggestions = [];
        $rooms = [];
        $comments = [];

        // 1. CreateCollabDocumentAction (create-only seeding)
        $createDoc = new CreateCollabDocumentAction(
            roomSeeder: static function (array $row) use (&$rooms): array {
                if (! isset($rooms[$row['node_id']])) {
                    $rooms[$row['node_id']] = ['node_id' => $row['node_id'], 'room_name' => $row['room_name'], 'room_generation' => 1, 'created' => true];
                }

                return $rooms[$row['node_id']];
            },
        );
        $created = $createDoc->execute(new CreateCollabDocumentInput(self::DRIVE_ID, 'Spec.docx', nodeId: self::NODE_ID), $ctx);
        self::assertSame(1, $created->roomGeneration);
        self::assertSame('files.node.created.v1', $created->outboxEvent);

        // 2. GetDocumentReadSnapshotQuery (Wire #10)
        $snapshotQuery = new GetDocumentReadSnapshotQuery(
            hubSnapshotFetcher: static fn (): array => [
                'excerpt' => 'Original clause text',
                'revision_id' => '01950000-0000-7000-8000-000000000033',
            ],
            aeadKey: 'collab-secret-key',
            clockSeconds: static fn (): int => $now,
        );
        $snap = $snapshotQuery->execute(new GetDocumentReadSnapshotInput(self::NODE_ID), $ctx);
        self::assertNotSame('', $snap->readToken);

        // 3. office_propose_document_edit -> stores RelativePosition in v_document_suggestions without mutating Y.Doc
        $proposeAction = new ProposeDocumentEditAction(
            suggestionWriter: static function (array $record) use (&$suggestions): array {
                $suggestions[$record['proposal_id']] = $record;

                return $record;
            },
            aeadKey: 'collab-secret-key',
            clockSeconds: static fn (): int => $now + 60,
        );
        $proposed = $proposeAction->execute(new ProposeMcpDocumentEditInput(
            nodeId: self::NODE_ID,
            readToken: $snap->readToken,
            targetBlockId: 'blk_1',
            expected: 'Original clause text',
            replacement: 'Updated clause text',
            yjsAnchorStart: 'relpos:start:1',
            yjsAnchorEnd: 'relpos:end:2',
            proposalId: self::PROPOSAL_ID,
        ), $ctx);
        self::assertFalse($yDocMutated);
        self::assertFalse($proposed->payload['data']['y_doc_mutated']);
        self::assertSame('relpos:start:1', $suggestions[self::PROPOSAL_ID]['yjs_anchor_start']);

        // 4. office_commit_document_proposal -> HITL + server clientID >= (1 << 33) + files.revision.committed.v1
        $commitAction = new CommitDocumentProposalAction(
            proposalReader: static fn (): array => ['node_id' => self::NODE_ID, 'legal_hold_active' => false],
            commitExecutor: static function (array $cmd) use (&$yDocMutated): array {
                $yDocMutated = true;

                return ['revision_id' => '01950000-0000-7000-8000-000000000044', 'journal_id' => '01950000-0000-7000-8000-000000000055'];
            },
        );
        $committed = $commitAction->execute(new CommitDocumentProposalInput(self::PROPOSAL_ID), $ctx);
        self::assertTrue($yDocMutated);
        self::assertGreaterThanOrEqual(1 << 33, $committed->serverClientId);
        self::assertSame('files.revision.committed.v1', $committed->outboxEvent);

        // 5. Additional MCP queries & comments
        $search = new SearchDocumentContentQuery(static fn (): array => [['block_id' => 'blk_1', 'text' => 'Updated clause text']]);
        self::assertCount(1, $search->execute(new SearchDocumentContentInput('Updated'), $ctx)->fragments);

        $describe = new DescribeDocumentQuery(static fn (): array => ['revision_id' => 'rev-2', 'headings' => [], 'suggestions_count' => 1]);
        self::assertSame(1, $describe->execute(new DescribeDocumentInput(self::NODE_ID), $ctx)->suggestionsCount);

        $excerpt = new ReadDocumentExcerptQuery(static fn (): array => ['excerpt' => 'Clause', 'revision_id' => 'rev-2'], 'collab-secret-key', clockSeconds: static fn (): int => $now);
        self::assertNotSame('', $excerpt->execute(new ReadDocumentExcerptInput(self::NODE_ID), $ctx)->readToken);

        $status = new GetProposalStatusQuery(static fn (): array => ['status' => 'committed', 'occ_revision_id' => 'rev-2', 'anchor_status' => 'active']);
        self::assertSame('committed', $status->execute(new GetProposalStatusInput(self::NODE_ID, self::PROPOSAL_ID), $ctx)->status);

        $addComment = new AddDocumentCommentAction(commentWriter: static function (array $row) use (&$comments): array {
            $comments[] = $row;

            return $row;
        });
        $addComment->execute(new AddMcpDocumentCommentInput(self::NODE_ID, 'blk_1', 'Updated clause', 'Looks good', 'relpos:comment:1'), $ctx);
        self::assertCount(1, $comments);

        $listComments = new ListDocumentCommentsQuery(commentsProvider: static fn (): array => ['data' => $comments, 'next_cursor' => null]);
        self::assertSame('active', $listComments->execute(new ListDocumentCommentsInput(self::NODE_ID), $ctx)->payload['data'][0]['anchor_status']);

        // 6. Negative cases for files.documents.apply_proposal
        $this->assertApplyProposalFails(401, 'collab.read_token_expired', $snap->readToken, $now + 901, [], $ctx);
        $this->assertApplyProposalFails(409, 'collab.occ_revision_conflict', $snap->readToken, $now + 10, ['current_revision_id' => 'rev-new'], $ctx, expectedRev: 'rev-old');
        $this->assertApplyProposalFails(409, 'collab.anchor_text_drifted', $snap->readToken, $now + 10, ['expected_anchor_text' => 'A', 'live_anchor_text' => 'B'], $ctx);
        $this->assertApplyProposalFails(423, 'collab.blocked_by_legal_hold', $snap->readToken, $now + 10, ['legal_hold_active' => true], $ctx);
    }

    public function testEvaluateFilesAclBatchRejectsOverLimitAndTenantMismatch(): void
    {
        $repo = $this->createStub(NodeRepository::class);
        $repo->method('findManyByIds')->willReturn([
            ['id' => self::NODE_ID, 'account_id' => self::ACCOUNT_ID, 'company_id' => self::COMPANY_ID, 'drive_profile' => 'project_drive'],
        ]);

        $query = new EvaluateFilesAclBatchQuery($repo);
        $ctx = $this->makeContext('wire', 'ai', null);

        $ok = $query->execute(new EvaluateFilesAclBatchInput([self::NODE_ID], 'view'), $ctx);
        self::assertSame([self::NODE_ID], $ok->allowedIds);

        try {
            $tooMany = array_map(
                static fn (int $i): string => sprintf('01950000-0000-7000-8000-%012d', $i),
                range(1, 41),
            );
            $_ = $query->execute(new EvaluateFilesAclBatchInput($tooMany, 'view'), $ctx);
            self::fail('Expected > 40 batch size to fail.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.invalid_batch_size', $problem->errorCode);
        }

        try {
            $_ = $query->execute(new EvaluateFilesAclBatchInput([self::NODE_ID], 'view', expectedAccountId: '01950000-0000-7000-8000-000000000999'), $ctx);
            self::fail('Expected tenant mismatch to fail.');
        } catch (DomainProblem $problem) {
            self::assertSame('files.tenant_mismatch', $problem->errorCode);
        }
    }

    public function testCollabSessionFenceAndRevocationEpochConsumersAndBumpAction(): void
    {
        $runner = new class implements PermissionVersionRunner {
            public int $bumps = 0;

            public function bump(string $companyId, PermissionScope $scope): PermissionChanged
            {
                return new PermissionChanged($companyId, $scope, ++$this->bumps);
            }
        };

        $severed = [];
        $fence = new CollabSessionFenceConsumer($runner, static function (string $acc, string $cmp, array $users, int $ver) use (&$severed): void {
            $severed[] = [$users, $ver];
        });
        $fence->handle($this->makeDelivery('access.active_role.switched.v1', [
            'company_id' => self::COMPANY_ID,
            'actor_user_id' => self::USER_ID,
        ]));
        self::assertCount(1, $severed);

        $revoked = [];
        $revConsumer = new RevocationEpochInvalidationConsumer($runner, static function (string $acc, string $uid, int $epoch) use (&$revoked): void {
            $revoked[] = [$uid, $epoch];
        });
        $revConsumer->handle($this->makeDelivery('identity.revocation_epoch.bumped.v1', [
            'company_id' => self::COMPANY_ID,
            'actor_user_id' => self::USER_ID,
            'rev_epoch' => 9,
        ]));
        self::assertSame([[self::USER_ID, 9]], $revoked);

        $outboxEvents = [];
        $bumpAction = new BumpPermissionVersionAction($runner, static function (string $event, array $payload) use (&$outboxEvents): void {
            $outboxEvents[] = $event;
        });
        $res = $bumpAction->execute(new BumpPermissionVersionInput('global'), $this->makeContext('wire', 'crm', null));
        self::assertSame(['files.acl.effective_permissions_changed.v1'], $outboxEvents);
        self::assertSame(3, $res->payload['version']);
    }

    /** @param array<string, mixed> $state */
    private function assertApplyProposalFails(
        int $expectedStatus,
        string $expectedCode,
        string $readToken,
        int $clock,
        array $state,
        OperationContext $ctx,
        ?string $expectedRev = null,
    ): void {
        $action = new ApplyDocumentProposalAction(
            proposalLoader: static fn (): array => $state + ['current_revision_id' => 'rev-1'],
            hubApplier: static fn (): array => ['revision_id' => 'rev-2'],
            aeadKey: 'collab-secret-key',
            clockSeconds: static fn (): int => $clock,
        );

        try {
            $_ = $action->execute(new ApplyDocumentProposalInput(
                nodeId: self::NODE_ID,
                proposalId: self::PROPOSAL_ID,
                digest: str_repeat('a', 64),
                readToken: $readToken,
                expectedRevisionId: $expectedRev,
            ), $ctx);
            self::fail("Expected $expectedCode ($expectedStatus).");
        } catch (DomainProblem $problem) {
            self::assertSame($expectedCode, $problem->errorCode);
            self::assertSame($expectedStatus, $problem->httpStatus());
        }
    }

    /** @param array<string, mixed> $payload */
    private function makeDelivery(string $eventType, array $payload): ConsumedDelivery
    {
        return new ConsumedDelivery(
            deliveryId: '01950000-0000-7000-8000-000000000100',
            deliveryCreatedAtRaw: '2026-12-04T00:00:00Z',
            eventId: '01950000-0000-7000-8000-000000000101',
            eventCreatedAtRaw: '2026-12-04T00:00:00Z',
            leaseToken: 'lease-1',
            workerFencingToken: 1,
            attempts: 1,
            outOfOrderDeferrals: 0,
            envelope: new EventEnvelope(
                eventId: '01950000-0000-7000-8000-000000000101',
                eventType: $eventType,
                schemaVersion: 1,
                occurredAt: new DateTimeImmutable('2026-12-04T00:00:00Z'),
                producerCell: 'crm',
                accountId: self::ACCOUNT_ID,
                routingScope: 'intra_account',
                scopeType: 'company',
                scopeId: self::COMPANY_ID,
                originScopeType: 'projects.project',
                originScopeId: self::DRIVE_ID,
                correlationId: '01950000-0000-7000-8000-000000000102',
                causationId: null,
                traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
                payload: $payload,
            ),
        );
    }

    private function makeContext(string $channel, ?string $callerCell, ?string $idempotencyKey): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::USER_ID),
            activeRoleId: UuidV7::fromString(self::ROLE_ID),
            orgScopeLtree: '1.2',
            licensedAppSlots: ['plan:base', 'addon:collab'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('01950000-0000-7000-8000-0000000000dd'),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: $channel,
            callerCell: $callerCell,
        );
    }
}
