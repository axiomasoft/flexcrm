<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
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

        // 1. CreateProjectFromTemplateAction writes project (acl_epoch=1, provisioning_state='provisioning') + outbox intent in Tx1
        $created = $createAction->execute(
            new CreateProjectFromTemplateInput(
                code: 'PRJ-ALPHA',
                title: 'Alpha Platform Workspace',
                kind: 'scrum',
                visibility: 'private',
                templateKey: 'scrum_team',
            ),
            $ownerCtx,
        );

        self::assertSame('provisioning', $created->provisioningState);
        self::assertSame(1, $created->aclEpoch);
        self::assertCount(4, $created->principalGroupUrns);
        self::assertCount(1, $state['outboxRows']);
        self::assertSame('ensure_project_spaces', $state['outboxRows'][0]['event_type']);

        // 2. ProjectOutboxWorker claims fenced outbox intent outside TX (S04/S06), calls Drive/Chat/Feed Wire, marks 'ready'
        $provisionedCalls = [];
        $provisioner = $this->createRecordingProvisioner($provisionedCalls);
        $orchestrator = new ProjectProvisioningOrchestrator($provisioner, $state['projects']);
        $worker = new ProjectOutboxWorker($orchestrator, $state['projects']);

        // Simulate a crashed prior lease that expired -> must move strictly to 'uncertain', NEVER 'pending' (S06)
        $staleId = KernelUuidV7::generate();
        $state['outboxRows'][] = [
            'id' => $staleId,
            'account_id' => self::ACCOUNT_ID,
            'company_id' => self::COMPANY_ID,
            'project_id' => $created->projectId,
            'event_type' => 'ensure_project_spaces',
            'operation_id' => KernelUuidV7::generate(),
            'idempotency_key' => 'stale-lease-1',
            'ordering_seq' => 1,
            'payload_jcs' => '{}',
            'state' => 'leased',
            'attempts' => 1,
            'lease_token' => KernelUuidV7::generate(),
            'fencing_token' => 1,
            'expired' => true,
        ];

        $batchStats = $worker->processBatch(
            db: $state['outboxConnection'],
            workerId: 'crm-projects-worker-1',
            limit: 10,
            leaseTtlSeconds: 30,
            budget: WireDeadlineBudget::start(2000),
        );

        self::assertSame(1, $batchStats['expired_to_uncertain']);
        self::assertSame(1, $batchStats['claimed']);
        self::assertSame(1, $batchStats['published']);
        self::assertCount(3, $provisionedCalls);

        $readyProject = $state['projects']->findById($created->projectId);
        self::assertNotNull($readyProject);
        self::assertSame('ready', $readyProject->provisioningState);

        // 3. ManageProjectMembersAction inside simulated Tx1 bumps acl_epoch -> 2 and defers Redis delta until commit
        $txOpen = true;
        $memberOut = $manageMembers->execute(
            new ManageProjectMembersInput(
                projectId: $created->projectId,
                mutation: 'add',
                userId: self::GUEST_ID,
                projectRole: 'external_guest',
                guestScope: 'assigned_or_followed_only',
            ),
            $ownerCtx,
        );
        self::assertSame(2, $memberOut->aclEpoch);
        self::assertSame('urn:flex:project:'.$created->projectId.':guest', $memberOut->principalUrn);
        self::assertCount(0, $redisMessages, 'Redis acl:principal:sync must wait until TX commit.');

        $txOpen = false;
        foreach ($afterCommitQueue as $cb) {
            $cb();
        }
        $afterCommitQueue = [];
        self::assertCount(1, $redisMessages);
        self::assertSame(AclEpochDeltaPublisher::REDIS_CHANNEL, $redisMessages[0]['channel']);

        // 4. BindProjectDepartmentAction bumps acl_epoch -> 3 and emits ltree URN delta
        $deptOut = $bindDept->execute(
            new BindProjectDepartmentInput(
                projectId: $created->projectId,
                mutation: 'bind',
                deptPath: 'hq.delivery',
                includeSubdepartments: true,
                defaultProjectRole: 'project_moderator',
            ),
            $ownerCtx,
        );
        self::assertSame(3, $deptOut->aclEpoch);
        self::assertSame('urn:flex:org:dept:hq.delivery', $deptOut->departmentUrn);
        self::assertCount(2, $redisMessages);

        // 5. Link entities (1 hidden from guests, 1 exposed to guests) and verify GetProjectQuery + ProjectSpaceCardProjector
        $hiddenId = '0194f3a0-9001-7000-8000-000000000001';
        $exposedId = '0194f3a0-9002-7000-8000-000000000002';
        $ignored1 = $linkEntity->execute(new LinkEntityToProjectInput($created->projectId, 'sp.contract', $hiddenId, false), $ownerCtx);
        $ignored2 = $linkEntity->execute(new LinkEntityToProjectInput($created->projectId, 'sp.milestone', $exposedId, true), $ownerCtx);
        unset($ignored1, $ignored2);

        $listOut = $listQuery->execute(new ListProjectsInput(), $ownerCtx);
        self::assertCount(1, $listOut->items);

        $guestCtx = $this->makeContext(self::GUEST_ID, 'extranet.partner');
        // Fail-closed: unbound ProjectAssignedEntityReader returns [] -> guest sees 0 links
        $unboundGuestCard = $getQuery->execute(new GetProjectInput($created->projectId), $guestCtx);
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
            new GetProjectInput($created->projectId),
            $guestCtx,
        );
        self::assertSame('external_guest', $guestCard->effectiveProjectRole);
        self::assertCount(1, $guestCard->visibleEntityLinks);
        self::assertSame($exposedId, $guestCard->visibleEntityLinks[0]['entity_id']);

        $projectEntity = $state['projects']->findById($created->projectId);
        self::assertNotNull($projectEntity);
        $projected = $projector->projectCard(
            project: $projectEntity,
            ctx: $ownerCtx,
            directMember: $state['members']->findMember($created->projectId, self::OWNER_ID),
            departmentBindings: $state['departments']->listByProject($created->projectId),
            entityLinks: $state['links']->listByProject($created->projectId),
        );
        self::assertNotNull($projected);
        self::assertCount(2, $projected['entity_links']);

        // 6. Verify all 5 `projects_*` MCP tools compile cleanly in SdkManifestBridge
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
            $createAction = new CreateProjectFromTemplateAction($pgRepo);
            $transitionAction = new TransitionProjectStatusAction($pgRepo);
            $ctx = $this->makeContext(self::OWNER_ID, 'hq.legal');

            $createdId = null;
            try {
                $runtimePdo->beginTransaction();
                $this->applyPgGucs($runtimePdo, self::ACCOUNT_ID, self::COMPANY_ID, self::OWNER_ID, 'hq.legal');
                $out = $createAction->execute(
                    new CreateProjectFromTemplateInput(code: 'PRJ-HOLD-PG', title: 'Legal Hold PG Check'),
                    $ctx,
                );
                $createdId = $out->projectId;

                // Transition active -> legal_hold succeeds (WITH CHECK allows new status = 'legal_hold')
                $held = $transitionAction->execute(
                    new TransitionProjectStatusInput($createdId, 'legal_hold', 1),
                    $ctx,
                );
                self::assertSame('legal_hold', $held->status);
                $runtimePdo->commit();

                // Subsequent UPDATE and DELETE under crm_core_runtime MUST affect 0 rows due to RLS USING (... AND "status" <> 'legal_hold')
                $runtimePdo->beginTransaction();
                $this->applyPgGucs($runtimePdo, self::ACCOUNT_ID, self::COMPANY_ID, self::OWNER_ID, 'hq.legal');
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
                if ($createdId !== null) {
                    $adminPdo->beginTransaction();
                    $adminPdo->exec('SET LOCAL ROLE crm_core_owner');
                    $cleanup = $adminPdo->prepare('DELETE FROM projects.projects WHERE id = ?::uuid');
                    $cleanup->execute([$createdId]);
                    $adminPdo->commit();
                }
            }
        }

        // 3. Deterministic RLS-enforcing repository + Action guard verification
        $state = $this->createRlsAndOutboxFixtureState();
        $createAction = new CreateProjectFromTemplateAction($state['projects']);
        $transitionAction = new TransitionProjectStatusAction($state['projects']);
        $updateAction = new UpdateProjectAction($state['projects']);
        $ctx = $this->makeContext(self::OWNER_ID, 'hq.legal');

        $created = $createAction->execute(new CreateProjectFromTemplateInput(code: 'PRJ-LH', title: 'Statutory Hold'), $ctx);
        $transitioned = $transitionAction->execute(new TransitionProjectStatusInput($created->projectId, 'legal_hold', 1), $ctx);
        self::assertSame('legal_hold', $transitioned->status);

        // UPDATE blocked under legal_hold
        try {
            $ignored = $updateAction->execute(new UpdateProjectInput($created->projectId, 2, title: 'Illegal Edit'), $ctx);
            unset($ignored);
            self::fail('Expected UpdateProjectAction to fail when status = legal_hold.');
        } catch (DomainProblem $problem) {
            self::assertSame('projects.legal_hold_immutable', $problem->errorCode);
        }

        // Direct repository UPDATE and DELETE blocked by RLS `status <> 'legal_hold'` predicate
        self::assertFalse(($state['deleteAttempt'])($created->projectId));
        try {
            $heldEntity = $state['projects']->findById($created->projectId);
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
        $createAction = new CreateProjectFromTemplateAction($state['projects']);
        $ownerCtx = $this->makeContext(self::OWNER_ID, 'hq.delivery');
        $created = $createAction->execute(new CreateProjectFromTemplateInput(code: 'PRJ-FENCE', title: 'Fencing Loss Check'), $ownerCtx);
        $state['projects']->markProvisioningState($created->projectId, 'ready');

        $eventId = (string) $state['outboxRows'][0]['id'];
        $staleLeaseToken = KernelUuidV7::generate();

        $failingProvisioner = new class implements ProjectWorkspaceProvisioner {
            public function ensureEntityDrive(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $seedFolders = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                throw new DomainProblem(\FlexChassis\Kernel\Problem\ProblemCategory::Unavailable, 'projects.non_retryable_fail', 'Fatal error', retryable: false);
            }

            public function ensureProjectSpace(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $memberUserIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                return ['space_id' => $project->chatSpaceId, 'created' => false];
            }

            public function ensureProjectFeedGroup(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $initialMemberIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                return ['group_id' => $project->feedGroupId, 'created' => false];
            }
        };

        $fencedOutConn = new class($created->projectId, $eventId, $staleLeaseToken, self::ACCOUNT_ID, self::COMPANY_ID) implements ConnectionInterface {
            public function __construct(
                private readonly string $projectId,
                private readonly string $eventId,
                private readonly string $leaseToken,
                private readonly string $accountId,
                private readonly string $companyId,
            ) {}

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
                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                if (str_contains((string) $query, 'FOR UPDATE SKIP LOCKED')) {
                    return [[
                        'id' => $this->eventId,
                        'account_id' => $this->accountId,
                        'company_id' => $this->companyId,
                        'project_id' => $this->projectId,
                        'event_type' => 'ensure_project_spaces',
                        'operation_id' => KernelUuidV7::generate(),
                        'idempotency_key' => 'fence-loss',
                        'ordering_seq' => 1,
                        'payload_jcs' => '{}',
                        'state' => 'leased',
                        'attempts' => 1,
                        'lease_token' => $this->leaseToken,
                        'fencing_token' => 1,
                        'traceparent' => null,
                    ]];
                }

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                return true;
            }

            public function update($query, $bindings = []): int
            {
                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                // Simulate 0 rows affected on CAS settlement because another worker superseded the fencing_token
                return 0;
            }

            public function unprepared($query): bool
            {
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

        $worker = new ProjectOutboxWorker(
            new ProjectProvisioningOrchestrator($failingProvisioner, $state['projects']),
            $state['projects'],
        );

        $report = $worker->processBatch($fencedOutConn, 'stale-worker-1', 10, 30, WireDeadlineBudget::start(2000));
        self::assertSame(1, $report['claimed']);
        self::assertSame(0, $report['dead_lettered']);
        self::assertSame(0, $report['retried']);
        self::assertSame(0, $report['uncertain']);

        $projectAfter = $state['projects']->findById($created->projectId);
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

    /**
     * @param list<string> $provisionedCalls
     */
    private function createRecordingProvisioner(array &$provisionedCalls): ProjectWorkspaceProvisioner
    {
        return new class($provisionedCalls) implements ProjectWorkspaceProvisioner {
            /**
             * @param list<string> $callsRef
             */
            public function __construct(private array &$callsRef) {}

            public function ensureEntityDrive(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $seedFolders = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                $this->callsRef[] = 'drive:'.$project->driveId;

                return ['drive_id' => $project->driveId, 'root_node_id' => $project->driveId];
            }

            public function ensureProjectSpace(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $memberUserIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                $this->callsRef[] = 'chat:'.$project->chatSpaceId;

                return ['space_id' => $project->chatSpaceId, 'created' => true];
            }

            public function ensureProjectFeedGroup(Project $project, string $accountId, string $actorUserId, string $operationId, string $idempotencyKey, int $remainingBudgetMs, array $initialMemberIds = [], array $principalGroupUrns = [], ?string $traceparent = null): array
            {
                $this->callsRef[] = 'feed:'.$project->feedGroupId;

                return ['group_id' => $project->feedGroupId, 'created' => true];
            }
        };
    }

    /**
     * @return array{
     *     projects: ProjectRepository,
     *     members: ProjectMemberRepository,
     *     departments: ProjectDepartmentBindingRepository,
     *     links: ProjectEntityLinkRepository,
     *     outboxRows: list<array<string, mixed>>,
     *     outboxConnection: ConnectionInterface,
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

        $outboxConn = new class($outboxRows) implements ConnectionInterface {
            private int $txDepth = 0;

            /** @param list<array<string, mixed>> $rows */
            public function __construct(private array &$rows) {}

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
                return null;
            }

            public function scalar($query, $bindings = [], $useReadPdo = true): mixed
            {
                return null;
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                if (str_contains((string) $query, 'FOR UPDATE SKIP LOCKED')) {
                    [$limit, $workerId, $leaseToken] = $bindings;
                    $claimed = [];
                    foreach ($this->rows as &$row) {
                        if (count($claimed) >= (int) $limit) {
                            break;
                        }
                        if ($row['state'] === 'pending') {
                            $row['state'] = 'leased';
                            $row['attempts'] = ((int) $row['attempts']) + 1;
                            $row['worker_id'] = (string) $workerId;
                            $row['lease_token'] = (string) $leaseToken;
                            $row['fencing_token'] = ((int) $row['fencing_token']) + 1;
                            $claimed[] = (object) $row;
                        }
                    }

                    return $claimed;
                }

                return [];
            }

            public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): Generator
            {
                yield from [];
            }

            public function insert($query, $bindings = []): bool
            {
                return true;
            }

            public function update($query, $bindings = []): int
            {
                return 0;
            }

            public function delete($query, $bindings = []): int
            {
                return 0;
            }

            public function statement($query, $bindings = []): bool
            {
                return true;
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $sql = (string) $query;
                if (str_contains($sql, "SET state = 'uncertain'") && str_contains($sql, 'lease_expires_at')) {
                    $moved = 0;
                    foreach ($this->rows as &$row) {
                        if ($row['state'] === 'leased' && ($row['expired'] ?? false) === true) {
                            $row['state'] = 'uncertain';
                            ++$moved;
                        }
                    }

                    return $moved;
                }

                if (str_contains($sql, "SET state = 'published'")) {
                    [$eventId, $leaseToken, $fencingToken] = $bindings;
                    foreach ($this->rows as &$row) {
                        if ($row['id'] === $eventId && $row['state'] === 'leased' && $row['lease_token'] === $leaseToken && (int) $row['fencing_token'] === (int) $fencingToken) {
                            $row['state'] = 'published';
                            $row['lease_token'] = null;

                            return 1;
                        }
                    }

                    return 0;
                }

                if (str_contains($sql, 'SET state = ?')) {
                    [$nextState, , , $errorCode, $errorDetail, $eventId, $leaseToken, $fencingToken] = $bindings;
                    foreach ($this->rows as &$row) {
                        if ($row['id'] === $eventId && $row['state'] === 'leased' && $row['lease_token'] === $leaseToken && (int) $row['fencing_token'] === (int) $fencingToken) {
                            $row['state'] = (string) $nextState;
                            $row['last_error_code'] = (string) $errorCode;
                            $row['last_error_detail'] = (string) $errorDetail;

                            return 1;
                        }
                    }
                }

                return 0;
            }

            public function unprepared($query): bool
            {
                return true;
            }

            public function prepareBindings(array $bindings): array
            {
                return $bindings;
            }

            public function transaction(Closure $callback, $attempts = 1): mixed
            {
                ++$this->txDepth;
                try {
                    return $callback($this);
                } finally {
                    $this->txDepth = max(0, $this->txDepth - 1);
                }
            }

            public function beginTransaction(): void
            {
                ++$this->txDepth;
            }

            public function commit(): void
            {
                $this->txDepth = max(0, $this->txDepth - 1);
            }

            public function rollBack($toLevel = null): void
            {
                $this->txDepth = 0;
            }

            public function transactionLevel(): int
            {
                return $this->txDepth;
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
            'outboxConnection' => $outboxConn,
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
