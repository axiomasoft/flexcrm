<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexCrm\Modules\Projects\Application\Actions\BindProjectDepartmentAction;
use FlexCrm\Modules\Projects\Application\Actions\BindProjectDepartmentInput;
use FlexCrm\Modules\Projects\Application\Actions\CreateProjectFromTemplateAction;
use FlexCrm\Modules\Projects\Application\Actions\CreateProjectFromTemplateInput;
use FlexCrm\Modules\Projects\Application\Actions\LinkEntityToProjectAction;
use FlexCrm\Modules\Projects\Application\Actions\LinkEntityToProjectInput;
use FlexCrm\Modules\Projects\Application\Actions\ManageProjectMembersAction;
use FlexCrm\Modules\Projects\Application\Actions\ManageProjectMembersInput;
use FlexCrm\Modules\Projects\Application\Actions\TransitionProjectStatusAction;
use FlexCrm\Modules\Projects\Application\Actions\TransitionProjectStatusInput;
use FlexCrm\Modules\Projects\Application\Actions\UpdateProjectAction;
use FlexCrm\Modules\Projects\Application\Actions\UpdateProjectInput;
use FlexCrm\Modules\Projects\Application\Queries\GetProjectInput;
use FlexCrm\Modules\Projects\Application\Queries\GetProjectQuery;
use FlexCrm\Modules\Projects\Application\Queries\ListProjectsInput;
use FlexCrm\Modules\Projects\Application\Queries\ListProjectsQuery;
use FlexCrm\Modules\Projects\Application\Services\AclEpochDeltaPublisher;
use FlexCrm\Modules\Projects\Application\Services\ProjectProvisioningOrchestrator;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectAssignedEntityReader;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectDepartmentBindingRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectEntityLinkRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectWorkspaceProvisioner;
use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectDepartmentBinding;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;
use FlexCrm\Modules\Projects\Infrastructure\Outbox\ProjectOutboxWorker;
use FlexCrm\Modules\Projects\Infrastructure\Persistence\PgProjectRepository;
use FlexCrm\Modules\Projects\Infrastructure\ProjectsModuleManifest;
use FlexCrm\Modules\Projects\Presentation\Projection\ProjectSpaceCardProjector;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ProjectsRlsAndOutboxIntegrationTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-8001-7000-8000-000000000001';

    private const string COMPANY_ID = '0194f3a0-8002-7000-8000-000000000002';

    private const string OWNER_ID = '0194f3a0-8003-7000-8000-000000000003';

    private const string MEMBER_ID = '0194f3a0-8004-7000-8000-000000000004';

    private const string GUEST_ID = '0194f3a0-8005-7000-8000-000000000005';

    public function test_create_project_writes_outbox_and_bumps_acl_epoch(): void
    {
        $state = $this->createRlsAndOutboxFixtureState();
        /** @var list<array{channel: string, payload: string}> $redisMessages */
        $redisMessages = [];
        $txOpen = false;
        /** @var list<Closure(): void> $afterCommitQueue */
        $afterCommitQueue = [];

        $deltaPublisher = new AclEpochDeltaPublisher(
            redisPublish: static function (string $channel, string $payload) use (&$redisMessages, &$txOpen): void {
                self::assertFalse($txOpen, 'S04: Redis acl:principal:sync publish MUST NOT execute inside an open PG transaction.');
                $redisMessages[] = ['channel' => $channel, 'payload' => $payload];
            },
            afterCommitScheduler: static function (Closure $work, Closure $defer) use (&$txOpen, &$afterCommitQueue): void {
                if (! $txOpen) {
                    $work();

                    return;
                }
                $afterCommitQueue[] = $work;
            },
        );

        $createAction = new CreateProjectFromTemplateAction($state['projects']);
        $manageMembers = new ManageProjectMembersAction($state['projects'], $state['members'], $deltaPublisher);
        $bindDept = new BindProjectDepartmentAction($state['projects'], $state['departments'], $deltaPublisher);
        $linkEntity = new LinkEntityToProjectAction($state['projects'], $state['links']);
        $listQuery = new ListProjectsQuery($state['projects']);
        $getQuery = new GetProjectQuery($state['projects'], $state['members'], $state['departments'], $state['links']);
        $projector = new ProjectSpaceCardProjector();

        $ownerCtx = $this->makeContext(self::OWNER_ID, 'hq.delivery');

        $create = new CreateProjectFromTemplateInput(code: 'PRJ-ALPHA', title: 'Alpha Platform Workspace');
        $previous = getenv('FLEXCRM_PROJECT_CREATION');
        try {
            putenv('FLEXCRM_PROJECT_CREATION=off');
            $this->assertNoLegacyMutation(fn () => $createAction->execute($create, $ownerCtx), 'projects.creation_disabled');
            putenv('FLEXCRM_PROJECT_CREATION=on');
            $this->assertNoLegacyMutation(fn () => $createAction->execute($create, $ownerCtx));
        } finally {
            putenv($previous === false ? 'FLEXCRM_PROJECT_CREATION' : 'FLEXCRM_PROJECT_CREATION='.$previous);
        }
        self::assertSame([], $state['outboxRows']);

        $created = $this->seedProject($state['projects']);
        self::assertSame('provisioning', $created->provisioningState);
        self::assertSame(1, $created->aclEpoch);
        self::assertCount(4, $created->principalGroupUrns());
        self::assertCount(1, $state['outboxRows']);
        self::assertSame('ensure_project_spaces', $state['outboxRows'][0]['event_type']);

        // Legacy SDK calls without a canonical membership command cannot write even during provisioning.
        $this->assertNoLegacyMutation(fn () => $manageMembers->execute(
            new ManageProjectMembersInput($created->id, 'add', self::GUEST_ID, 'external_guest'), $ownerCtx));
        $this->assertNoLegacyMutation(fn () => (new UpdateProjectAction($state['projects']))->execute(
            new UpdateProjectInput($created->id, 1, title: 'Unsafe edit'), $ownerCtx));
        $this->assertNoLegacyMutation(fn () => (new TransitionProjectStatusAction($state['projects']))->execute(
            new TransitionProjectStatusInput($created->id, 'archived', 1), $ownerCtx));
        self::assertNull($state['members']->findMember($created->id, self::GUEST_ID));
        self::assertCount(1, $state['outboxRows']);

        // Seed an existing legacy workspace for guest projections and department deltas.
        $state['members']->upsertMember(new ProjectMember(KernelUuidV7::generate(), $created->id,
            self::COMPANY_ID, self::GUEST_ID, 'external_guest'));
        $txOpen = true;
        $deptOut = $bindDept->execute(
            new BindProjectDepartmentInput(
                projectId: $created->id,
                mutation: 'bind',
                deptPath: 'hq.delivery',
                includeSubdepartments: true,
                defaultProjectRole: 'project_moderator',
            ),
            $ownerCtx,
        );
        self::assertSame(2, $deptOut->aclEpoch);
        self::assertSame('urn:flex:org:dept:hq.delivery', $deptOut->departmentUrn);
        self::assertCount(0, $redisMessages, 'Redis publication must wait until commit.');
        $txOpen = false;
        foreach ($afterCommitQueue as $cb) {
            $cb();
        }
        self::assertCount(1, $redisMessages);
        self::assertSame(AclEpochDeltaPublisher::REDIS_CHANNEL, $redisMessages[0]['channel']);

        // Link entities (1 hidden from guests, 1 exposed to guests) and verify GetProjectQuery + ProjectSpaceCardProjector
        $hiddenId = '0194f3a0-9001-7000-8000-000000000001';
        $exposedId = '0194f3a0-9002-7000-8000-000000000002';
        $ignored1 = $linkEntity->execute(new LinkEntityToProjectInput($created->id, 'sp.contract', $hiddenId, false), $ownerCtx);
        $ignored2 = $linkEntity->execute(new LinkEntityToProjectInput($created->id, 'sp.milestone', $exposedId, true), $ownerCtx);
        unset($ignored1, $ignored2);

        $listOut = $listQuery->execute(new ListProjectsInput(), $ownerCtx);
        self::assertCount(1, $listOut->items);

        $guestCtx = $this->makeContext(self::GUEST_ID, 'extranet.partner');
        // Fail-closed: unbound ProjectAssignedEntityReader returns [] -> guest sees 0 links
        $unboundGuestCard = $getQuery->execute(new GetProjectInput($created->id), $guestCtx);
        self::assertSame('external_guest', $unboundGuestCard->effectiveProjectRole);
        self::assertCount(0, $unboundGuestCard->visibleEntityLinks);

        // Server-side ProjectAssignedEntityReader resolves assigned keys; expose_summary_to_guests=false remains hidden
        $serverScopedGetQuery = new GetProjectQuery(
            projects: $state['projects'],
            members: $state['members'],
            departmentBindings: $state['departments'],
            entityLinks: $state['links'],
            assignedEntityReader: new class($exposedId, $hiddenId) implements ProjectAssignedEntityReader {
                public function __construct(
                    private readonly string $exposedId,
                    private readonly string $hiddenId,
                ) {}

                public function listAssignedOrFollowedEntityKeys(Project $project, OperationContext $ctx, array $links): array
                {
                    return ['sp.milestone:'.$this->exposedId, 'sp.contract:'.$this->hiddenId];
                }
            },
        );
        $guestCard = $serverScopedGetQuery->execute(
            new GetProjectInput($created->id),
            $guestCtx,
        );
        self::assertSame('external_guest', $guestCard->effectiveProjectRole);
        self::assertCount(1, $guestCard->visibleEntityLinks);
        self::assertSame($exposedId, $guestCard->visibleEntityLinks[0]['entity_id']);

        $projectEntity = $state['projects']->findById($created->id);
        self::assertNotNull($projectEntity);
        $projected = $projector->projectCard(
            project: $projectEntity,
            ctx: $ownerCtx,
            directMember: $state['members']->findMember($created->id, self::OWNER_ID),
            departmentBindings: $state['departments']->listByProject($created->id),
            entityLinks: $state['links']->listByProject($created->id),
        );
        self::assertNotNull($projected);
        self::assertCount(2, $projected['entity_links']);

        // Verify all 5 `projects_*` MCP tools compile cleanly in SdkManifestBridge
        if (function_exists('mb_convert_encoding') && class_exists(SdkManifestBridge::class)) {
            $bridge = new SdkManifestBridge();
            $specs = $bridge->bridgeManifests([new ProjectsModuleManifest()], 'crm');
            $compiler = new ManifestCompiler();
            $compiled = $compiler->compile($specs, $bridge->makeCompilerConfig('crm', '/tmp/proj-c', '/tmp/proj-m.php'));
            self::assertSame(5, $compiled->mcpToolsCount);
            foreach ([
                'projects_list',
                'projects_get',
                'projects_create_from_template',
                'projects_manage_members',
                'projects_link_entity',
            ] as $toolName) {
                self::assertStringContainsString('"'.$toolName.'"', $compiled->mcpToolsJson);
            }
        }
    }

    public function test_rls_blocks_update_and_delete_when_legal_hold(): void
    {
        // 1. Inspect exact PG 19 migration DDL + 4-policy InitPlan RLS SQL
        $migration = require dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_03_000004_create_projects_schema.php';
        /** @var list<string> $emittedSql */
        $emittedSql = [];
        $recordingConn = $this->createSqlRecordingConnection($emittedSql);
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $recordingConn, new RlsPolicyBuilder($recordingConn, 'projects'));

        $joinedSql = implode("\n", $emittedSql);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $joinedSql);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $joinedSql);
        self::assertStringContainsString('"status" <> \'legal_hold\'', $joinedSql);
        self::assertStringContainsString('OPERATOR(ext.@>)', $joinedSql);
        self::assertStringContainsString('OPERATOR(ext.=)', $joinedSql);
        self::assertStringContainsString('(SELECT current_user)', $joinedSql);
        self::assertStringNotContainsString('pg_catalog.current_user', $joinedSql);
        self::assertStringNotContainsString('LISTEN ', $joinedSql);
        self::assertStringNotContainsString('NOTIFY ', $joinedSql);

        foreach (['projects', 'project_members', 'project_department_bindings', 'project_entity_links', 'outbox_events'] as $table) {
            self::assertStringContainsString('ON "projects"."'.$table.'"', $joinedSql);
            foreach (['FOR SELECT', 'FOR INSERT', 'FOR UPDATE', 'FOR DELETE'] as $cmd) {
                self::assertStringContainsString($cmd, $joinedSql);
            }
        }

        // 2. Live PG 19 `crm_core_runtime` execution when provisioned
        $livePdos = $this->tryConnectLivePg19();
        if ($livePdos !== null) {
            [$adminPdo, $runtimePdo] = $livePdos;
            $adminConn = $this->wrapPdo($adminPdo);
            $adminPdo->beginTransaction();
            try {
                $adminPdo->exec('SET LOCAL ROLE crm_core_owner');
                $upTenant->invoke($migration, $adminConn, new RlsPolicyBuilder($adminConn, 'projects'));
                $adminPdo->commit();
            } catch (\Throwable $e) {
                if ($adminPdo->inTransaction()) {
                    $adminPdo->rollBack();
                }
                throw $e;
            }

            $runtimeConn = $this->wrapPdo($runtimePdo);
            $pgRepo = new PgProjectRepository($runtimeConn);
            $runtimePdo->beginTransaction();
            try {
                $this->applyPgGucs($runtimePdo, self::ACCOUNT_ID, self::COMPANY_ID, self::OWNER_ID, 'hq.legal');
                $createdId = $this->seedProject($pgRepo)->id;
                $transition = $runtimePdo->prepare("UPDATE projects.projects SET status = 'legal_hold' WHERE id = ?::uuid");
                $transition->execute([$createdId]);
                self::assertSame(1, $transition->rowCount());

                // Subsequent UPDATE and DELETE under crm_core_runtime MUST affect 0 rows due to RLS USING (... AND "status" <> 'legal_hold')
                $updStmt = $runtimePdo->prepare("UPDATE projects.projects SET title = 'Tampered' WHERE id = ?::uuid");
                $updStmt->execute([$createdId]);
                self::assertSame(0, $updStmt->rowCount(), 'PG 19 RLS FOR UPDATE USING must block updates on legal_hold projects.');

                $delStmt = $runtimePdo->prepare('DELETE FROM projects.projects WHERE id = ?::uuid');
                $delStmt->execute([$createdId]);
                self::assertSame(0, $delStmt->rowCount(), 'PG 19 RLS FOR DELETE USING must block deletes on legal_hold projects.');
                $runtimePdo->rollBack();
            } finally {
                if ($runtimePdo->inTransaction()) {
                    $runtimePdo->rollBack();
                }
            }
        }

        $state = $this->createRlsAndOutboxFixtureState();
        $created = $this->seedProject($state['projects'], 'legal_hold');
        try {
            $created->assertMutable();
            self::fail('Expected an immutable project.');
        } catch (DomainProblem $problem) {
            self::assertSame('projects.legal_hold_immutable', $problem->errorCode);
        }

        // Direct repository UPDATE and DELETE blocked by RLS `status <> 'legal_hold'` predicate
        self::assertFalse(($state['deleteAttempt'])($created->id));
        try {
            $heldEntity = $state['projects']->findById($created->id);
            self::assertNotNull($heldEntity);
            $state['projects']->updateWithOutbox($heldEntity, 2, self::ACCOUNT_ID, KernelUuidV7::generate(), 'idem-blocked', 'core.entity.updated.v1', []);
            self::fail('Expected RLS-enforcing repository update to reject legal_hold row.');
        } catch (DomainProblem $problem) {
            self::assertSame('projects.version_conflict_or_locked', $problem->errorCode);
        }
    }

    public function test_outbox_worker_skips_degraded_and_counters_when_fencing_token_lost(): void
    {
        $state = $this->createRlsAndOutboxFixtureState();
        $created = $this->seedProject($state['projects']);
        $event = (object) $state['outboxRows'][0];
        $event->attempts = 1;
        $event->lease_token = KernelUuidV7::generate();
        $event->fencing_token = 1;
        $event->state = 'leased';
        $event->payload_digest = JcsDigest::ofCanonical((new JcsCanonicalizer())->canonicalize($event->payload_jcs, true))->value;

        $failingProvisioner = $this->createMock(ProjectWorkspaceProvisioner::class);
        $failingProvisioner->expects(self::once())->method('ensureEntityDrive')
            ->willReturnCallback(static function () use ($state, $created): never {
                // A concurrent generation already published ready. This worker subsequently loses its response.
                $state['projects']->markProvisioningState($created->id, 'ready');
                throw new \RuntimeException('Late response from a superseded generation.');
            });
        $claim = $this->createMock(Builder::class);
        $claim->expects(self::once())->method('where')->with([
            'id' => $event->id, 'company_id' => $event->company_id, 'account_id' => $event->account_id,
            'project_id' => $created->id, 'operation_id' => $event->operation_id, 'payload_digest' => $event->payload_digest,
            'state' => 'leased', 'lease_token' => $event->lease_token, 'fencing_token' => 1,
        ])->willReturnSelf();
        $claim->expects(self::once())->method('whereRaw')->with('lease_expires_at > clock_timestamp()')->willReturnSelf();
        $claim->expects(self::once())->method('update')->willReturn(0);
        $fencedOutConn = $this->createMock(ConnectionInterface::class);
        $fencedOutConn->method('transactionLevel')->willReturn(0);
        $fencedOutConn->method('transaction')->willReturnCallback(fn (Closure $work) => $work($fencedOutConn));
        $fencedOutConn->method('affectingStatement')->willReturn(0);
        $fencedOutConn->expects(self::once())->method('select')->with(self::stringContains('FOR UPDATE SKIP LOCKED'))->willReturn([$event]);
        $fencedOutConn->expects(self::once())->method('table')->with('projects.outbox_events')->willReturn($claim);

        $worker = new ProjectOutboxWorker(
            new ProjectProvisioningOrchestrator($failingProvisioner, $state['projects']),
            $state['projects'],
        );

        $report = $worker->processBatch($fencedOutConn, 'stale-worker-1', 10, 30, WireDeadlineBudget::start(2000));
        self::assertSame(1, $report['claimed']);
        self::assertSame(0, $report['dead_lettered']);
        self::assertSame(0, $report['retried']);
        self::assertSame(0, $report['uncertain']);

        $projectAfter = $state['projects']->findById($created->id);
        self::assertNotNull($projectAfter);
        self::assertSame('ready', $projectAfter->provisioningState, 'Stale worker losing its fence MUST NOT overwrite ready state with degraded.');
    }

    private function makeContext(string $actorId, string $ltree): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'single',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString($actorId),
            activeRoleId: null,
            orgScopeLtree: $ltree,
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: 'idem-'.bin2hex(random_bytes(6)),
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }

    private function assertNoLegacyMutation(Closure $execute, string $code = 'projects.canonical_command_required'): void
    {
        try {
            $ignored = $execute();
            unset($ignored);
            self::fail('Legacy command must reject the mutation.');
        } catch (DomainProblem $problem) {
            self::assertSame($code, $problem->errorCode);
        }
    }

    private function seedProject(ProjectRepository $projects, string $status = 'active'): Project
    {
        $id = KernelUuidV7::generate();
        $project = new Project($id, self::COMPANY_ID, 'PRJ-ALPHA', 'Alpha Platform Workspace', 'scrum', 'private',
            $status, KernelUuidV7::generate(), KernelUuidV7::generate(), KernelUuidV7::generate(), 'provisioning',
            1, 1, self::OWNER_ID);
        $owner = new ProjectMember(KernelUuidV7::generate(), $id, self::COMPANY_ID, self::OWNER_ID, 'project_owner', 'project_wide');

        return $projects->createWithOutbox($project, $owner, self::ACCOUNT_ID, KernelUuidV7::generate(), 'seed-'.$id, [
            'project_id' => $id, 'version' => 1, 'acl_epoch' => 1, 'status' => $status, 'actor_id' => self::OWNER_ID,
            'member_user_ids' => [self::OWNER_ID], 'member_grants' => [self::OWNER_ID => $owner->id],
            'children' => ['files' => KernelUuidV7::generate(), 'messenger' => KernelUuidV7::generate(), 'feed' => KernelUuidV7::generate()],
        ]);
    }

    /**
     * @return array{
     *     projects: ProjectRepository,
     *     members: ProjectMemberRepository,
     *     departments: ProjectDepartmentBindingRepository,
     *     links: ProjectEntityLinkRepository,
     *     outboxRows: list<array<string, mixed>>,
     *     deleteAttempt: Closure(string): bool
     * }
     */
    private function createRlsAndOutboxFixtureState(): array
    {
        /** @var array<string, Project> $projectsMap */
        $projectsMap = [];
        /** @var array<string, array<string, ProjectMember>> $membersMap */
        $membersMap = [];
        /** @var array<string, array<string, ProjectDepartmentBinding>> $deptsMap */
        $deptsMap = [];
        /** @var array<string, array<string, ProjectEntityLink>> $linksMap */
        $linksMap = [];
        /** @var list<array<string, mixed>> $outboxRows */
        $outboxRows = [];

        $membersRepo = new class($membersMap) implements ProjectMemberRepository {
            /** @param array<string, array<string, ProjectMember>> $map */
            public function __construct(private array &$map) {}

            public function findMember(string $projectId, string $userId): ?ProjectMember
            {
                return $this->map[$projectId][$userId] ?? null;
            }

            public function listByProject(string $projectId): array
            {
                return array_values($this->map[$projectId] ?? []);
            }

            public function upsertMember(ProjectMember $member): ProjectMember
            {
                $this->map[$member->projectId][$member->userId] = $member;

                return $member;
            }

            public function removeMember(string $projectId, string $userId): bool
            {
                if (! isset($this->map[$projectId][$userId])) {
                    return false;
                }
                unset($this->map[$projectId][$userId]);

                return true;
            }
        };

        $deptsRepo = new class($deptsMap) implements ProjectDepartmentBindingRepository {
            /** @param array<string, array<string, ProjectDepartmentBinding>> $map */
            public function __construct(private array &$map) {}

            public function listByProject(string $projectId): array
            {
                return array_values($this->map[$projectId] ?? []);
            }

            public function upsertBinding(ProjectDepartmentBinding $binding): ProjectDepartmentBinding
            {
                $this->map[$binding->projectId][$binding->deptPath] = $binding;

                return $binding;
            }

            public function removeBinding(string $projectId, string $deptPath): bool
            {
                if (! isset($this->map[$projectId][$deptPath])) {
                    return false;
                }
                unset($this->map[$projectId][$deptPath]);

                return true;
            }
        };

        $linksRepo = new class($linksMap) implements ProjectEntityLinkRepository {
            /** @param array<string, array<string, ProjectEntityLink>> $map */
            public function __construct(private array &$map) {}

            public function listByProject(string $projectId): array
            {
                return array_values($this->map[$projectId] ?? []);
            }

            public function upsertLink(ProjectEntityLink $link): ProjectEntityLink
            {
                $this->map[$link->projectId][$link->entityKey()] = $link;

                return $link;
            }

            public function removeLink(string $projectId, string $entityType, string $entityId): bool
            {
                $key = $entityType.':'.strtolower($entityId);
                if (! isset($this->map[$projectId][$key])) {
                    return false;
                }
                unset($this->map[$projectId][$key]);

                return true;
            }
        };

        $projectsRepo = new class($projectsMap, $membersRepo, $outboxRows) implements ProjectRepository {
            /**
             * @param array<string, Project> $projectsMap
             * @param list<array<string, mixed>> $outboxRows
             */
            public function __construct(
                private array &$projectsMap,
                private readonly ProjectMemberRepository $membersRepo,
                private array &$outboxRows,
            ) {}

            public function createWithOutbox(Project $project, ProjectMember $ownerMember, string $accountId, string $operationId, string $idempotencyKey, array $outboxPayload, ?string $traceparent = null): Project
            {
                $this->projectsMap[$project->id] = $project;
                $this->membersRepo->upsertMember($ownerMember);
                $this->outboxRows[] = [
                    'id' => KernelUuidV7::generate(),
                    'account_id' => $accountId,
                    'company_id' => $project->companyId,
                    'project_id' => $project->id,
                    'event_type' => 'ensure_project_spaces',
                    'operation_id' => $operationId,
                    'idempotency_key' => $idempotencyKey,
                    'ordering_seq' => 1,
                    'payload_jcs' => json_encode($outboxPayload, JSON_THROW_ON_ERROR),
                    'state' => 'pending',
                    'attempts' => 0,
                    'lease_token' => null,
                    'fencing_token' => 0,
                    'traceparent' => $traceparent,
                    'expired' => false,
                ];

                return $project;
            }

            public function findById(string $projectId): ?Project
            {
                return $this->projectsMap[$projectId] ?? null;
            }

            public function listVisible(?string $status = null, ?string $kind = null, int $limit = 50, ?string $afterId = null, array $companyIds = []): array
            {
                $allowed = [];
                foreach ($companyIds as $companyId) {
                    if (is_string($companyId) && $companyId !== '') {
                        $allowed[strtolower($companyId)] = true;
                    }
                }
                if ($allowed === []) {
                    return [];
                }

                $res = [];
                foreach ($this->projectsMap as $p) {
                    if (! isset($allowed[strtolower($p->companyId)])) {
                        continue;
                    }
                    if ($status !== null && $p->status !== $status) {
                        continue;
                    }
                    if ($kind !== null && $p->kind !== $kind) {
                        continue;
                    }
                    if ($afterId !== null && $afterId !== '' && strcmp($p->id, $afterId) <= 0) {
                        continue;
                    }
                    $res[] = $p;
                }
                usort($res, static fn (Project $left, Project $right): int => $left->id <=> $right->id);

                return array_slice($res, 0, max(1, min(50, $limit)));
            }

            public function updateWithOutbox(Project $updated, int $expectedVersion, string $accountId, string $operationId, string $idempotencyKey, string $eventType, array $outboxPayload, ?string $traceparent = null): Project
            {
                $current = $this->projectsMap[$updated->id] ?? null;
                // Enforces PG 19 RLS FOR UPDATE USING ("status" <> 'legal_hold') + OCC
                if ($current === null || $current->status === 'legal_hold' || $current->version !== $expectedVersion) {
                    throw new DomainProblem(
                        \FlexChassis\Kernel\Problem\ProblemCategory::Conflict,
                        'projects.version_conflict_or_locked',
                        'Project version conflict or mutation blocked by legal_hold RLS.',
                    );
                }
                $this->projectsMap[$updated->id] = $updated;
                $this->outboxRows[] = [
                    'id' => KernelUuidV7::generate(),
                    'account_id' => $accountId,
                    'company_id' => $updated->companyId,
                    'project_id' => $updated->id,
                    'event_type' => $eventType,
                    'operation_id' => $operationId,
                    'idempotency_key' => $idempotencyKey,
                    'ordering_seq' => $updated->version,
                    'payload_jcs' => json_encode($outboxPayload, JSON_THROW_ON_ERROR),
                    'state' => 'pending',
                    'attempts' => 0,
                    'lease_token' => null,
                    'fencing_token' => 0,
                    'traceparent' => $traceparent,
                    'expired' => false,
                ];

                return $updated;
            }

            public function bumpAclEpochWithOutbox(string $projectId, string $accountId, string $operationId, string $idempotencyKey, string $eventType, callable $payloadBuilder, ?string $traceparent = null, ?callable $inTxMutation = null): Project
            {
                $current = $this->projectsMap[$projectId] ?? null;
                if ($current === null || $current->status === 'legal_hold') {
                    throw new DomainProblem(
                        \FlexChassis\Kernel\Problem\ProblemCategory::Conflict,
                        'projects.acl_epoch_bump_rejected',
                        'Blocked by legal_hold RLS.',
                    );
                }
                if ($inTxMutation !== null) {
                    $inTxMutation();
                }
                $next = new Project(
                    id: $current->id,
                    companyId: $current->companyId,
                    code: $current->code,
                    title: $current->title,
                    kind: $current->kind,
                    visibility: $current->visibility,
                    status: $current->status,
                    driveId: $current->driveId,
                    chatSpaceId: $current->chatSpaceId,
                    feedGroupId: $current->feedGroupId,
                    provisioningState: $current->provisioningState,
                    aclEpoch: $current->aclEpoch + 1,
                    version: $current->version + 1,
                    ownerUserId: $current->ownerUserId,
                    features: $current->features,
                    scrumConfig: $current->scrumConfig,
                    customFields: $current->customFields,
                );
                $this->projectsMap[$projectId] = $next;
                $payload = $payloadBuilder($next->aclEpoch);
                $this->outboxRows[] = [
                    'id' => KernelUuidV7::generate(),
                    'account_id' => $accountId,
                    'company_id' => $next->companyId,
                    'project_id' => $next->id,
                    'event_type' => $eventType,
                    'operation_id' => $operationId,
                    'idempotency_key' => $idempotencyKey,
                    'ordering_seq' => $next->aclEpoch,
                    'payload_jcs' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'state' => 'pending',
                    'attempts' => 0,
                    'lease_token' => null,
                    'fencing_token' => 0,
                    'traceparent' => $traceparent,
                    'expired' => false,
                ];

                return $next;
            }

            public function markProvisioningState(string $projectId, string $provisioningState): void
            {
                $current = $this->projectsMap[$projectId] ?? null;
                if ($current === null || $current->status === 'legal_hold') {
                    throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::NotFound, 'projects.project_not_found', 'Not found');
                }
                $this->projectsMap[$projectId] = new Project(
                    id: $current->id,
                    companyId: $current->companyId,
                    code: $current->code,
                    title: $current->title,
                    kind: $current->kind,
                    visibility: $current->visibility,
                    status: $current->status,
                    driveId: $current->driveId,
                    chatSpaceId: $current->chatSpaceId,
                    feedGroupId: $current->feedGroupId,
                    provisioningState: $provisioningState,
                    aclEpoch: $current->aclEpoch,
                    version: $current->version,
                    ownerUserId: $current->ownerUserId,
                    features: $current->features,
                    scrumConfig: $current->scrumConfig,
                    customFields: $current->customFields,
                );
            }
        };

        $deleteAttempt = static function (string $projectId) use (&$projectsMap): bool {
            $current = $projectsMap[$projectId] ?? null;
            // Enforces PG 19 RLS FOR DELETE USING ("status" <> 'legal_hold')
            if ($current === null || $current->status === 'legal_hold') {
                return false;
            }
            unset($projectsMap[$projectId]);

            return true;
        };

        return [
            'projects' => $projectsRepo,
            'members' => $membersRepo,
            'departments' => $deptsRepo,
            'links' => $linksRepo,
            'outboxRows' => &$outboxRows,
            'deleteAttempt' => $deleteAttempt,
        ];
    }

    /**
     * @param list<string> $emittedSql
     */
    private function createSqlRecordingConnection(array &$emittedSql): ConnectionInterface
    {
        return new class($emittedSql) implements ConnectionInterface {
            /** @param list<string> $sqlRef */
            public function __construct(private array &$sqlRef) {}

            public function table($table, $as = null)
            {
                throw new \RuntimeException('Unused');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->sqlRef[] = (string) $query;

                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                $this->sqlRef[] = (string) $query;

                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->sqlRef[] = (string) $query;

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                $this->sqlRef[] = (string) $query;

                return true;
            }

            public function update($query, $bindings = []): int
            {
                $this->sqlRef[] = (string) $query;

                return 1;
            }

            public function delete($query, $bindings = []): int
            {
                $this->sqlRef[] = (string) $query;

                return 1;
            }

            public function statement($query, $bindings = []): bool
            {
                $this->sqlRef[] = (string) $query;

                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $this->sqlRef[] = (string) $query;

                return 1;
            }

            public function unprepared($query): bool
            {
                $this->sqlRef[] = (string) $query;

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                return $callback($this);
            }

            public function beginTransaction(): void {}

            public function commit(): void {}

            public function rollBack($toLevel = null): void {}

            public function transactionLevel(): int
            {
                return 0;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return 'acc_test';
            }
        };
    }

    /**
     * @return ?array{0: PDO, 1: PDO}
     */
    private function tryConnectLivePg19(): ?array
    {
        $dsn = getenv('FLEXCRM_TEST_PG_DSN');
        if (! is_string($dsn) || trim($dsn) === '') {
            return null;
        }
        $rawAdminUser = getenv('FLEXCRM_TEST_PG_ADMIN_USER');
        $adminUser = ($rawAdminUser !== false && $rawAdminUser !== '') ? $rawAdminUser : 'postgres';
        $rawAdminPass = getenv('FLEXCRM_TEST_PG_ADMIN_PASSWORD');
        $adminPass = $rawAdminPass !== false ? $rawAdminPass : '';
        $rawRuntimeUser = getenv('FLEXCRM_TEST_PG_RUNTIME_USER');
        $runtimeUser = ($rawRuntimeUser !== false && $rawRuntimeUser !== '') ? $rawRuntimeUser : 'crm_core_runtime';
        $rawRuntimePass = getenv('FLEXCRM_TEST_PG_RUNTIME_PASSWORD');
        $runtimePass = $rawRuntimePass !== false ? $rawRuntimePass : '';

        try {
            $admin = new PDO($dsn, $adminUser, $adminPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $runtime = new PDO($dsn, $runtimeUser, $runtimePass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            return [$admin, $runtime];
        } catch (PDOException) {
            return null;
        }
    }

    private function applyPgGucs(PDO $pdo, string $accountId, string $companyId, string $actorId, string $ltree): void
    {
        $stmt = $pdo->prepare(
            "SELECT
                pg_catalog.set_config('flexcrm.account_id', ?, true),
                pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                pg_catalog.set_config('flexcrm.actor_user_id', ?, true),
                pg_catalog.set_config('flexcrm.org_scope_ltree', ?, true)",
        );
        $stmt->execute([$accountId, $companyId, $companyId, $actorId, $ltree]);
    }

    private function wrapPdo(PDO $pdo): ConnectionInterface
    {
        return new class($pdo) implements ConnectionInterface {
            public function __construct(private readonly PDO $pdo) {}

            public function table($table, $as = null)
            {
                throw new \RuntimeException('Unused');
            }

            public function raw($value)
            {
                return $value;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                $rows = $this->select($query, $bindings, $useReadPdo);

                return $rows[0] ?? null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                $stmt = $this->pdo->prepare((string) $query);
                $stmt->execute($this->prepareBindings($bindings));

                return $stmt->fetchColumn();
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $stmt = $this->pdo->prepare((string) $query);
                $stmt->execute($this->prepareBindings($bindings));

                return $stmt->fetchAll(PDO::FETCH_OBJ);
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                foreach ($this->select($query, $bindings, $useReadPdo) as $row) {
                    yield $row;
                }
            }

            public function insert($query, $bindings = []): bool
            {
                return $this->statement($query, $bindings);
            }

            public function update($query, $bindings = []): int
            {
                return $this->affectingStatement($query, $bindings);
            }

            public function delete($query, $bindings = []): int
            {
                return $this->affectingStatement($query, $bindings);
            }

            public function statement($query, $bindings = []): bool
            {
                $stmt = $this->pdo->prepare((string) $query);

                return $stmt->execute($this->prepareBindings($bindings));
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $stmt = $this->pdo->prepare((string) $query);
                $stmt->execute($this->prepareBindings($bindings));

                return $stmt->rowCount();
            }

            public function unprepared($query): bool
            {
                $this->pdo->exec((string) $query);

                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return array_map(static fn (mixed $v): mixed => is_bool($v) ? ($v ? 'true' : 'false') : $v, $bindings);
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                $own = ! $this->pdo->inTransaction();
                if ($own) {
                    $this->pdo->beginTransaction();
                }
                try {
                    $res = $callback($this);
                    if ($own && $this->pdo->inTransaction()) {
                        $this->pdo->commit();
                    }

                    return $res;
                } catch (\Throwable $e) {
                    if ($own && $this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw $e;
                }
            }

            public function beginTransaction(): void
            {
                $this->pdo->beginTransaction();
            }

            public function commit(): void
            {
                $this->pdo->commit();
            }

            public function rollBack($toLevel = null): void
            {
                $this->pdo->rollBack();
            }

            public function transactionLevel(): int
            {
                return $this->pdo->inTransaction() ? 1 : 0;
            }

            public function pretend(Closure $callback): array
            {
                return [];
            }

            public function getDatabaseName(): string
            {
                return 'acc_test';
            }
        };
    }
}
