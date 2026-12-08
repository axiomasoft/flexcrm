<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\E2E;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\PostgresIdentity;
use FlexCrm\Modules\Sales\Application\Conversation\Actions\ResolveInboundConversationAction;
use FlexCrm\Modules\Sales\Domain\Conversation\ConversationChannel;
use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use FlexCrm\Modules\SmartProcesses\Application\Wakeups\Services\IndexBackfillHandler;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ExecuteWakeupAction;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupClaimer;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Http\Request;
use Packman\Context\Data\ScopeRef;
use Packman\Data\Laravel\JsonDocuments;
use Packman\Panels\SavedViews\Contracts\SavedViewRepository;
use Packman\Panels\SavedViews\Data\SaveViewInput;
use Packman\Panels\SavedViews\Data\ViewContext;
use Packman\Panels\SavedViews\Data\ViewScope;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__).'/Feature/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
#[Group('Phase04E2E')]
final class Phase04CrmTasksProcessesE2ETest extends AccessHttpPostgresTestCase
{
    use Phase04TariffCases, Phase04WorkerCases;

    protected function entitlementPolicy(): SnapshotPolicy
    {
        $plan = $this->qualificationPlan();

        return new SnapshotPolicy('active', 'none', $plan === 'solo' ? 'single' : 'holding', null, [
            'base:plan' => ['state' => 'active', 'plan_version' => $plan.'@1'],
        ], [
            'org.holding_mode' => $plan !== 'solo',
            'tasks.processes.enabled' => true,
            'tasks.recurrence_dependencies_kpi' => true,
            'tasks.dynamic_workflows' => true,
            'tasks.approvals' => true,
            'attributes.entities.custom_create' => $plan !== 'solo',
        ], [
            'crm.contacts.max' => '100',
            'crm.deals.max' => '100',
            'crm.pipelines.max' => '100',
            'tasks.dependency_graph_max_edges' => '500',
            'attributes.entities.custom_create' => match ($plan) {'solo' => '0', 'smb_pro' => '5', default => null},
        ]);
    }

    public function testIntakeThroughAProjectedRecordAndSavedView(): void
    {
        $this->controlPlane(static fn () => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->grantJourney();
        $deal = $this->convertInboundRequest();
        $this->priceAndMoveDeal($deal);
        $task = $this->submitLinkedTask($deal);
        $this->assertApprovalKeepsItsPublishedVersion($task);
        $this->createProjectedRecordAndSavedView();

        $foreign = $this->tenant(function () use ($deal, $task): array {
            $database = $this->app->make(ScopedDatabasePort::class);

            return $database->run(fn (): array => [
                $database->connection()->table('crm.crm_deals')->where('id', $deal)->count(),
                $database->connection()->table('tasks.tsk_tasks')->where('id', $task)->count(),
            ]);
        }, $this->foreignUser, $this->foreignCompany);
        self::assertSame([0, 0], $foreign);
    }

    public function testActiveRoleSwitchReprojectsFinancialFieldsImmediately(): void
    {
        $this->controlPlane(static fn () => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->grantJourney();
        $deal = $this->convertInboundRequest();
        foreach ([
            'company_admin' => ['default_mode' => 'read_write'],
            'sales_manager' => ['default_mode' => 'read_only', 'fields' => ['amount_minor' => ['mode' => 'hidden']]],
            'accountant' => ['default_mode' => 'read_only'],
        ] as $code => $policy) {
            $role = UuidV7::generate();
            $this->insertAccessRole($role, $code, ['crm.deal.view' => ['fields' => $policy]]);
            $this->admin->table('access.acc_user_role_assignments')->insert([
                'company_id' => self::COMPANY, 'principal_type' => 'user', 'principal_id' => self::ACTOR, 'role_id' => $role,
            ]);
            $switched = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/auth/switch-role',
                ['company_id' => self::COMPANY, 'role_id' => $role]), 200);
            self::assertSame($role, $switched['active_role_id']);
            $read = self::json($this->asActor(self::ACTOR, 'GET', '/api/v1/crm/deals/'.$deal), 200)['data'];
            self::assertSame($deal, $read['id']);
            self::assertSame($code !== 'sales_manager', array_key_exists('amount_minor', $read));
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function tenantTables(): iterable
    {
        foreach ([
            'crm' => ['crm_conversations', 'crm_requests', 'crm_deals', 'crm_deal_items', 'crm_timeline', 'crm_timeline_targets'],
            'tasks' => ['tsk_tasks', 'tsk_task_targets', 'tsk_dependencies', 'proc_instances', 'proc_versions',
                'proc_approval_steps', 'proc_approval_assignments', 'proc_custom_entities', 'proc_records', 'proc_idx_text',
                'proc_idx_num', 'proc_idx_ts', 'proc_idx_uuid', 'sys_saved_views'],
        ] as $schema => $tables) {
            foreach ($tables as $table) {
                yield $schema.'.'.$table => [$schema, $table, 'crm_core_runtime'];
            }
        }
        yield 'worker projections' => ['tasks', 'proc_idx_text', 'crm_core_worker'];
        yield 'worker wakeups' => ['tasks', 'sys_wakeups', 'crm_core_worker'];
    }

    #[DataProvider('tenantTables')]
    public function testFixedRolesCannotBypassRlsOrCreateSchemaObjects(string $schema, string $table, string $role): void
    {
        $pdo = $role === 'crm_core_runtime' ? $this->runtimePdo() : $this->workerPdo();
        $check = $pdo->prepare(<<<'SQL'
            SELECT c.relrowsecurity AND c.relforcerowsecurity AND NOT r.rolsuper AND NOT r.rolbypassrls
                AND NOT pg_catalog.has_schema_privilege(current_user, n.oid, 'CREATE')
                AND NOT pg_catalog.pg_has_role(current_user, c.relowner, 'MEMBER')
            FROM pg_catalog.pg_class c
            JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_catalog.pg_roles r ON r.rolname = current_user
            WHERE n.nspname = ? AND c.relname = ?
            SQL);
        $check->execute([$schema, $table]);
        self::assertSame(true, $check->fetchColumn(), $role.' on '.$schema.'.'.$table);
    }

    public function testUnlicensedAccountHealthIsDeniedToTheCompanyOwner(): void
    {
        $this->controlPlane(static fn () => throw new \LogicException('Unplanned identity Wire lookup.'));
        foreach (['crm.company.create', 'crm.company.view', 'crm.deal.view'] as $permission) {
            $this->putGrant(self::ROLE, $permission);
        }
        $company = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/crm/companies', [
            'name' => 'Customer health', 'entity_kind' => 'other',
        ]), 201)['data']['id'];
        $this->accessProblem($this->asActor(self::ACTOR, 'GET',
            '/api/v1/crm/analytics/health?crm_company_id='.$company), 403, 'tariff_feature_disabled');
    }

    private function convertInboundRequest(): string
    {
        $inbound = $this->tenant(function (): array {
            $database = $this->app->make(ScopedDatabasePort::class);
            $resolve = $this->app->make(ResolveInboundConversationAction::class);

            return $database->run(fn (): array => $resolve->execute($database->connection(), self::COMPANY,
                new InboundConversation(ConversationChannel::Email, 'phase04-'.UuidV7::generate(), new DateTimeImmutable())));
        });
        $claim = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/crm/conversations/claim-next'), 200)['data'];
        self::assertSame($inbound['id'], $claim['id']);
        self::assertSame(self::ACTOR, $claim['assigned_user_id']);

        $requestPipeline = $this->salesPipeline('request');
        $this->salesPipeline('deal');
        self::assertFalse(self::json($this->asActor(self::ACTOR, 'PUT', '/api/v1/crm/settings/lead-mode', [
            'mode' => 'graceful_drain',
        ]), 200)['data']['enabled']);
        $request = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/crm/requests', [
            'subject' => 'Inbound order', 'intake_channel' => 'email', 'pipeline_id' => $requestPipeline,
        ]), 201)['data'];
        $this->tenant(function () use ($request, $claim): void {
            $database = $this->app->make(ScopedDatabasePort::class);
            $database->run(function () use ($database, $request, $claim): void {
                self::assertSame(1, $database->connection()->table('crm.crm_requests')->where('id', $request['id'])
                    ->update(['conversation_id' => $claim['id']]));
            });
        });
        $conversion = ['version' => $request['version'], 'company_name' => 'Mercury Customer', 'contact_name' => 'New Contact'];
        $path = '/api/v1/crm/requests/'.$request['id'].'/convert';
        $converted = self::json($this->asActor(self::ACTOR, 'POST', $path, $conversion, 'inbound-convert'), 200)['data'];
        self::assertSame('deal', $converted['entity_type']);
        self::assertSame($converted, self::json($this->asActor(self::ACTOR, 'POST', $path, array_reverse($conversion), 'inbound-convert'), 200)['data']);
        $customer = $this->admin->table('crm.crm_requests')->where('id', $request['id'])->sole();
        self::assertSame('converted', $customer->status);
        self::assertTrue($this->admin->table('crm.crm_contact_company')->where('crm_company_id', $customer->converted_company_id)
            ->where('crm_contact_id', $customer->converted_contact_id)->exists());

        return $converted['entity_id'];
    }

    private function priceAndMoveDeal(string $id): void
    {
        $base = '/api/v1/crm/deals/'.$id;
        $deal = self::json($this->asActor(self::ACTOR, 'GET', $base), 200)['data'];
        self::json($this->asActor(self::ACTOR, 'PUT', $base.'/items', [
            'version' => $deal['version'], 'items' => [[
                'name' => 'VAT item', 'quantity' => '1', 'unit_price_minor' => '12200', 'tax_mode' => 'included', 'tax_rate_code' => 'vat_22',
            ]],
        ]), 200);
        $item = $this->admin->table('crm.crm_deal_items')->where('deal_id', $id)->sole();
        self::assertSame('2200', (string) $item->line_tax_minor);
        self::assertSame('10000', (string) $item->line_net_minor);
        self::assertSame('12200', (string) $item->line_total_minor);

        $priced = self::json($this->asActor(self::ACTOR, 'GET', $base), 200)['data'];
        $next = $this->admin->table('crm.crm_stages')->where('pipeline_id', $deal['pipeline_id'])->where('code', 'next')->value('id');
        $moved = self::json($this->asActor(self::ACTOR, 'POST', $base.'/stage', [
            'version' => $priced['version'], 'stage_id' => $next,
        ]), 200)['data'];
        self::assertSame($next, $moved['stage_id']);
        $target = ['entity_type' => 'deal', 'entity_id' => $id];
        $note = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/crm/timeline', $target + ['body' => 'Stage reviewed']), 201)['data'];
        $timeline = self::json($this->asActor(self::ACTOR, 'GET', '/api/v1/crm/timeline?'.http_build_query($target)), 200);
        self::assertContains($note['id'], array_column($timeline['data'], 'id'));
    }

    private function submitLinkedTask(string $deal): string
    {
        $project = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/tasks/projects', ['name' => 'Orders', 'code' => 'ORD']), 201)['data']['id'];
        $input = ['title' => 'Review deal', 'project_id' => $project, 'requires_acceptance' => true, 'assignee_id' => self::ACTOR];
        $task = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/tasks/tasks', $input), 201)['data']['id'];
        $next = self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/tasks/tasks', array_replace($input, ['title' => 'Deliver order'])), 201)['data']['id'];
        $this->tenant(function () use ($task, $deal): void {
            $database = $this->app->make(ScopedDatabasePort::class);
            $database->run(fn () => $database->connection()->table('tasks.tsk_task_targets')->insert([
                'company_id' => self::COMPANY, 'task_id' => $task, 'target_type' => 'deal', 'target_id' => $deal,
            ]));
        });
        self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/tasks/'.$task.'/dependencies', [
            'successor_task_id' => $next, 'dependency_type' => 'FS',
        ]), 201);
        $this->accessProblem($this->asActor(self::ACTOR, 'POST', '/api/v1/tasks/'.$next.'/dependencies', [
            'successor_task_id' => $task, 'dependency_type' => 'FS',
        ]), 422, 'tsk_dependency_cycle_detected');
        self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/tasks/'.$task.'/start'), 200);
        $this->accessProblem($this->asActor($this->member, 'POST', '/api/v1/tasks/'.$task.'/submit'), 403, 'tsk_assignee_only');
        self::assertSame('review', self::json($this->asActor(self::ACTOR, 'POST', '/api/v1/tasks/'.$task.'/submit'), 200)['data']['status']);

        return $task;
    }

    private function assertApprovalKeepsItsPublishedVersion(string $task): void
    {
        $voters = [$this->member, $this->createMember(), $this->createMember()];
        $base = '/api/v1/processes';
        $definition = self::json($this->asActor(self::ACTOR, 'POST', $base.'/definitions', [
            'slug' => 'deal_approval', 'kind' => 'task_approval',
        ]), 201)['data']['id'];
        $graph = [
            'nodes' => [
                ['id' => 'start', 'type' => 'start'],
                ['id' => 'approval', 'type' => 'approval', 'topology' => 'quorum', 'quorum_weight' => 3,
                    'approvers' => [
                        ['type' => 'user', 'user_id' => $voters[0], 'weight' => 1],
                        ['type' => 'user', 'user_id' => $voters[1], 'weight' => 2],
                        ['type' => 'user', 'user_id' => $voters[2], 'weight' => 1],
                    ]],
                ['id' => 'end', 'type' => 'end'],
            ],
            'edges' => [['from' => 'start', 'to' => 'approval'], ['from' => 'approval', 'to' => 'end']],
        ];
        $draft = $base.'/drafts/'.$definition;
        $publish = $base.'/definitions/'.$definition.'/publish';
        self::json($this->asActor(self::ACTOR, 'PUT', $draft, ['revision' => 0, 'graph' => $graph]), 200);
        self::assertSame(403, $this->asActor(self::ACTOR, 'POST', $publish, ['revision' => 1])->getStatusCode());
        $version1 = self::json($this->asActor($voters[0], 'POST', $publish, ['revision' => 1]), 200)['data'];
        $instance = self::json($this->asActor(self::ACTOR, 'POST', $base.'/definitions/'.$definition.'/start', [
            'subject_type' => 'task', 'subject_id' => $task,
        ]), 201)['data'];
        self::assertSame('waiting_approval', $instance['status']);

        self::json($this->asActor(self::ACTOR, 'PUT', $draft, ['revision' => 1, 'graph' => $graph]), 200);
        $version2 = self::json($this->asActor($voters[0], 'POST', $publish, ['revision' => 2]), 200)['data'];
        self::assertSame(2, (int) $version2['version_no']);
        self::assertNotSame($version2['id'], $version1['id']);

        $step = $this->admin->table('tasks.proc_approval_steps')->where('instance_id', $instance['id'])->sole();
        $assignments = $this->admin->table('tasks.proc_approval_assignments')->where('approval_step_id', $step->id)->orderBy('order_no')->get();
        self::assertCount(3, $assignments);
        foreach ([$assignments[0], $assignments[1]] as $i => $assignment) {
            $decision = self::json($this->asActor($assignment->effective_user_id, 'POST', $base.'/approvals/'.$step->id.'/approve', [
                'assignment_id' => $assignment->id,
            ]), 200)['data'];
            self::assertSame($i === 0 ? 'pending' : 'approved', $decision['status']);
        }

        $settled = $this->admin->table('tasks.proc_instances')->where('id', $instance['id'])->sole();
        self::assertSame($version1['id'], $settled->version_id);
        self::assertSame('completed', $settled->status);
    }

    private function createProjectedRecordAndSavedView(): void
    {
        $base = '/api/v1/smart-processes';
        self::json($this->asActor(self::ACTOR, 'POST', $base.'/entities', [
            'slug' => 'orders', 'name' => 'Order review', 'fields' => [['key' => 'reference', 'type' => 'string']],
        ]), 201);
        foreach (['view', 'create'] as $ability) {
            $this->putGrant(self::ROLE, 'sp.orders.'.$ability);
        }
        $record = self::json($this->asActor(self::ACTOR, 'POST', $base.'/orders/records', [
            'title' => 'Reviewed order', 'data' => ['reference' => 'Order 42'],
        ]), 201)['data'];
        $this->backfillReferenceIndex($base);
        $indexed = $this->admin->table('tasks.proc_idx_text')->where('owner_id', $record['id'])->sole();
        self::assertSame('order 42', $indexed->val_norm);
        $views = $this->app->make(SavedViewRepository::class);
        $previousRequest = $this->app->make('request');
        [$request] = $this->actorRequest(self::ACTOR, 'POST', '/api/v1/views');
        $this->app->instance('request', $request);
        try {
            $reference = $this->tenant(fn () => $views->save(new ViewContext(new ScopeRef(self::ACCOUNT), 'user', self::ACTOR),
                new SaveViewInput(null, '0', new ViewScope('sp.orders', null, 'user', self::ACTOR),
                    'table', ['en' => 'Reviewed orders'], JsonDocuments::capture(['version' => 'saved-view/1']))));
        } finally {
            $this->app->instance('request', $previousRequest);
        }
        self::assertSame(self::COMPANY, $reference->scope->workspaceId);
        self::assertSame('sp.orders', $reference->scope->entityHandle);
    }

    private function grantJourney(): void
    {
        foreach ([
            'crm.conversation.edit', 'crm.pipeline.manage', 'crm.request.create', 'crm.request.edit', 'crm.request.convert_direct',
            'crm.deal.create', 'crm.deal.view', 'crm.deal.edit', 'crm.deal.move_stage',
            'crm.company.create', 'crm.contact.create', 'tsk.project.manage', 'tsk.task.create',
            'tsk.task.edit', 'tsk.task.submit', 'proc.definition.edit', 'proc.definition.publish', 'proc.approval.decide', 'sp.entity.create',
        ] as $permission) {
            $this->putGrant(self::ROLE, $permission);
        }
    }

    private function salesPipeline(string $type): string
    {
        $pipeline = $this->admin->table('crm.crm_pipelines')->insertGetId([
            'company_id' => self::COMPANY, 'entity_type' => $type, 'code' => $type, 'name' => ucfirst($type), 'is_default' => true,
        ]);
        foreach (['first', 'next'] as $sort => $code) {
            $this->admin->table('crm.crm_stages')->insert([
                'company_id' => self::COMPANY, 'pipeline_id' => $pipeline, 'code' => $code, 'name' => ucfirst($code),
                'semantics' => 'open', 'win_probability' => $sort * 10, 'default_forecast_category' => 'pipeline', 'sort_order' => $sort,
            ]);
        }

        return $pipeline;
    }

    private function createMember(): string
    {
        $actor = UuidV7::generate();
        $this->admin->table('org.org_users')->insert(['id' => $actor, 'full_name' => 'Approver', 'email' => $actor.'@example.test']);
        $this->admin->table('org.org_company_members')->insert(['company_id' => self::COMPANY, 'user_id' => $actor]);
        $this->insertWebSession(self::ROLE, $actor);

        return $actor;
    }

    private function asActor(string $actor, string $method, string $path, array $input = [], ?string $key = null): Response
    {
        [$request, $role] = $this->actorRequest($actor, $method, $path, $input, $key);

        return $this->dispatch($request, $this->selection($this->scopeRef([
            'actorId' => $actor, 'activeRoleId' => $role->id, 'activeRoleSlug' => $role->code, 'orgEpoch' => (string) $this->epoch(),
        ])));
    }

    /** @return array{Request, \stdClass} */
    private function actorRequest(string $actor, string $method, string $path, array $input = [], ?string $key = null): array
    {
        $session = $this->admin->table('access.acc_active_role_sessions')->where('principal_id', $actor)->sole();
        $role = $this->admin->table('access.acc_roles')->where('id', $session->active_role_id)->sole();
        $epoch = $this->admin->table('access.acc_epoch_fence')->where('company_id', self::COMPANY)
            ->where('principal_type', 'user')->where('principal_id', $actor)->value('access_epoch');
        $permissions = $this->admin->table('access.acc_role_permissions')->where('role_id', $role->id)
            ->where('effect', 'allow')->pluck('permission_key')->all();
        $request = Request::create($path, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $input, JSON_THROW_ON_ERROR));
        $request->headers->set('Idempotency-Key', $key ?? UuidV7::generate());
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            self::ACCOUNT, self::COMPANY, $actor, $role->id, 'spa', $actor, (int) $epoch, 1, $this->epoch(), $permissions,
            sessionEpoch: (int) $session->session_epoch, roleRevision: (int) $role->role_revision, sessionKey: $session->session_key,
        ));

        return [$request, $role];
    }

    private function workerPdo(): PDO
    {
        $pdo = new PDO("pgsql:host={$this->host};port={$this->port};dbname={$this->database};connect_timeout=5",
            'crm_core_worker', self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        PostgresIdentity::verify($pdo, $this->database, 'crm_core_worker', restricted: true);

        return $pdo;
    }
}

trait Phase04TariffCases
{
    /** @return iterable<string, array{int, int, ?string}> */
    public static function smartProcessPlans(): iterable
    {
        yield 'solo' => [0, 403, 'tariff_feature_disabled'];
        yield 'smb_pro' => [5, 402, 'quota_exceeded'];
        yield 'enterprise' => [6, 201, null];
    }

    #[DataProvider('smartProcessPlans')]
    public function testSmartProcessQuotaAndFeaturesApplyToSuperAdmin(int $allowed, int $status, ?string $problem): void
    {
        $this->controlPlane(static fn () => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->admin->table('access.acc_roles')->where('id', self::ROLE)->update(['code' => 'super_admin']);
        $this->putGrant(self::ROLE, 'sp.entity.create');
        $path = '/api/v1/smart-processes/entities';
        for ($i = 1; $i <= $allowed; ++$i) {
            self::json($this->asActor(self::ACTOR, 'POST', $path, ['slug' => 'quota_'.$i, 'name' => 'Quota '.$i]), 201);
        }

        $response = $this->asActor(self::ACTOR, 'POST', $path, ['slug' => 'quota_next', 'name' => 'Next entity']);
        $result = self::json($response, $status);
        if ($problem !== null) {
            self::assertSame($problem, $result['error_code']);
        }
    }

    private function qualificationPlan(): string
    {
        $dataset = $this->dataName();

        return in_array($dataset, ['solo', 'smb_pro', 'enterprise'], true) ? $dataset : 'enterprise';
    }
}

trait Phase04WorkerCases
{
    private function backfillReferenceIndex(string $base): void
    {
        $this->putGrant(self::ROLE, 'sp.entity.manage');
        $state = self::json($this->asActor(self::ACTOR, 'PATCH', $base.'/entities/orders/fields/reference/index', [
            'is_indexed' => true,
        ]), 200)['data'];
        self::assertSame('backfilling', $state['index_state']);

        $scope = $this->tenant(function (): ScopeContext {
            $database = $this->app->make(ScopedDatabasePort::class);

            return $database->run(fn (): ScopeContext => $database->scope());
        });
        $db = new PostgresConnection($this->workerPdo(), $this->database);
        $leases = new WakeupClaimer();
        $batch = TenantSqlTransaction::run($db, $scope, static fn (): array =>
            $leases->claim($db, 'phase04', [WakeupTypeRegistry::IndexBackfill], 1, 60));
        self::assertCount(1, $batch);
        $lease = $batch[0];
        $handler = $this->app->make(IndexBackfillHandler::class);
        TenantSqlTransaction::run($db, $scope, static function () use ($db, $scope, $lease, $handler, $leases): void {
            (new ExecuteWakeupAction($leases))->execute($db, $scope, $lease, $handler);
        });
        self::assertSame('done', $this->admin->table('tasks.sys_wakeups')->where('id', $lease->id)->value('status'));
    }
}
