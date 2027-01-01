<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Tests\Integration;

use Flex\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 5).'/apps/crm/tests/Feature/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg-integration')]
final class SmartProcessProductionAccessTest extends AccessHttpPostgresTestCase
{
    private const string BASE = '/api/v1/smart-processes';

    protected function entitlementPolicy(): SnapshotPolicy
    {
        return new SnapshotPolicy('active', 'none', 'holding', null,
            ['base:plan' => ['state' => 'active', 'plan_version' => 'smb_pro@1']],
            ['attributes.entities.custom_create' => true, 'tasks.dynamic_workflows.enabled' => true],
            ['attributes.entities.custom_create' => '5']);
    }

    public function testRegisteredPermissionUsesTheLiveActiveRoleGrant(): void
    {
        $this->controlPlane(static fn () => throw new \LogicException('Unplanned identity Wire lookup.'));
        $systemRole = UuidV7::generate();
        $this->admin->table('access.acc_roles')->insert([
            'id' => $systemRole, 'code' => 'company_owner', 'name' => 'Owner',
            'is_system' => true, 'scope_ceiling' => 'holding_all', 'hierarchy_rank' => 10,
        ]);
        $systemRoles = $this->admin->table('access.acc_roles')->where('is_system', true)->orderBy('id')->get()->all();
        $this->putGrant(self::ROLE, 'sp.entity.create');
        $entity = $this->createTickets();
        $registered = $this->admin->table('access.azg_permissions')->where('panel', 'crm')->where('tenant_id', self::ACCOUNT)
            ->pluck('name')->all();
        self::assertEqualsCanonicalizing($entity['permission_keys'], $registered);
        self::assertEquals($systemRoles, $this->admin->table('access.acc_roles')->where('is_system', true)->orderBy('id')->get()->all());
        self::assertSame(0, $this->admin->table('access.acc_role_permissions')->whereIn('permission_key', $registered)->count());

        $row = ['company_id' => self::COMPANY, 'entity_def_id' => $entity['id'], 'stage_id' => $entity['stages'][0]['id'],
            'owner_id' => self::ACTOR, 'title' => 'Visible ticket',
        ];
        $hidden = $this->admin->table('tasks.proc_records')->insertGetId($row);
        $record = $this->admin->table('tasks.proc_records')->insertGetId($row);
        self::assertSame(403, $this->smartRequest('GET', '/tickets/records/'.$record)->getStatusCode());
        $this->putGrant(self::ROLE, 'sp.tickets.move_stage');
        self::json($this->smartRequest('POST', '/tickets/records/'.$hidden.'/stage', [
            'stage_id' => $entity['stages'][1]['id'], 'version' => 1,
        ]), 200);

        $observer = UuidV7::generate();
        $this->insertAccessRole($observer, 'observer', []);
        $this->putGrant($observer, 'sp.tickets.view', ['stage_scope' => [
            'default' => ['visible_stages' => [$entity['stages'][1]['id']]],
            'pipelines' => [$entity['id'] => ['visible_stages' => [$entity['stages'][0]['id']]]],
        ]]);
        $this->admin->table('access.acc_user_role_assignments')->insert([
            'company_id' => self::COMPANY, 'principal_type' => 'user', 'principal_id' => self::ACTOR, 'role_id' => $observer,
        ]);
        $result = self::json($this->request('POST', '/api/v1/auth/switch-role',
            ['company_id' => self::COMPANY, 'role_id' => $observer], ['Idempotency-Key' => 'select-observer']), 200);
        self::assertSame($observer, $result['active_role_id']);
        self::assertSame($record, self::json($this->smartRequest('GET', '/tickets/records/'.$record), 200)['data']['id']);
        self::assertSame([$record], array_column(self::json($this->smartRequest('GET', '/tickets/records?limit=1'), 200)['data'], 'id'));
        self::assertSame(
            self::json($this->smartRequest('GET', '/tickets/records/'.UuidV7::generate()), 404),
            self::json($this->smartRequest('GET', '/tickets/records/'.$hidden), 404),
        );
    }

    public function testSignedQuotaUsesTheDocumentedLimitKey(): void
    {
        $this->controlPlane(static fn () => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->putGrant(self::ROLE, 'sp.entity.create');
        for ($i = 1; $i <= 5; ++$i) {
            self::json($this->smartRequest('POST', '/entities', ['slug' => 'entity_'.$i, 'name' => 'Entity '.$i]), 201);
        }
        self::assertSame('quota_exceeded', self::json($this->smartRequest('POST', '/entities', ['slug' => 'entity_6', 'name' => 'Sixth']), 402)['error_code']);
    }

    public function testInitialEntryAndMoveUseTheActorsDepartmentForTheWorkflow(): void
    {
        $this->controlPlane(static fn () => throw new \LogicException('Unplanned identity Wire lookup.'));
        $this->putGrant(self::ROLE, 'sp.entity.create');
        $this->putGrant(self::ROLE, 'sp.tickets.create');
        $this->putGrant(self::ROLE, 'sp.tickets.move_stage');
        [$actorDepartment, $recordDepartment] = $this->departments;
        $this->admin->table('org.org_department_members')->insert([
            'company_id' => self::COMPANY, 'user_id' => self::ACTOR, 'department_id' => $actorDepartment, 'is_primary' => true,
        ]);
        $definition = $this->admin->table('tasks.proc_definitions')->insertGetId([
            'company_id' => self::COMPANY, 'slug' => 'stage_workflow', 'kind' => 'smart_process',
        ]);
        $version = $this->admin->table('tasks.proc_versions')->insertGetId([
            'company_id' => self::COMPANY, 'definition_id' => $definition, 'version_no' => 1,
            'status' => 'published', 'engine' => 'db_dag', 'graph_hash' => 'fixture', 'validation_digest' => 'fixture',
            'graph_json' => json_encode([
                'nodes' => [['id' => 'start', 'type' => 'start'], ['id' => 'end', 'type' => 'end']],
                'edges' => [['from' => 'start', 'to' => 'end']],
                'expression_schema' => ['initiator.department_id' => 'string'],
                'filter' => ['op' => 'eq', 'args' => [['var' => 'initiator.department_id'], ['value' => $actorDepartment]]],
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->admin->table('tasks.proc_definitions')->where('id', $definition)->update(['current_published_version_id' => $version]);
        $entity = $this->createTickets($definition);
        $record = self::json($this->smartRequest('POST', '/tickets/records', ['title' => 'Workflow ticket']), 201)['data'];
        $row = $this->admin->table('tasks.proc_records')->where('id', $record['id']);
        $instances = $this->admin->table('tasks.proc_instances')->where('subject_id', $record['id']);
        $first = $instances->sole();
        self::assertSame($first->id, $row->value('active_proc_inst_id'));
        self::assertSame($actorDepartment, $first->initiator_dept_id);

        $row->update(['department_id' => $recordDepartment]);
        self::json($this->smartRequest('POST', '/tickets/records/'.$record['id'].'/stage', [
            'stage_id' => $entity['stages'][1]['id'], 'version' => 1,
        ]), 200);
        $second = $instances->where('id', '<>', $first->id)->sole();
        self::assertSame($second->id, $row->value('active_proc_inst_id'));
        self::assertSame($actorDepartment, $second->initiator_dept_id);
    }

    private function createTickets(?string $definition = null): array
    {
        return self::json($this->smartRequest('POST', '/entities', ['slug' => 'tickets', 'name' => 'Tickets', 'stages' => [
            ['slug' => 'new', 'name' => 'New', 'kind' => 'initial', 'allowed_next' => ['closed'], 'on_enter_proc_def_id' => $definition],
            ['slug' => 'closed', 'name' => 'Closed', 'kind' => 'won', 'on_enter_proc_def_id' => $definition],
        ]]), 201)['data'];
    }

    private function smartRequest(string $method, string $path, array $input = []): Response
    {
        $session = $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)->sole();
        $role = $this->admin->table('access.acc_roles')->where('id', $session->active_role_id)->sole();
        $epoch = $this->admin->table('access.acc_epoch_fence')->where('company_id', self::COMPANY)
            ->where('principal_type', 'user')->where('principal_id', self::ACTOR)->value('access_epoch');
        $request = Request::create(self::BASE.$path, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $input, JSON_THROW_ON_ERROR));
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            self::ACCOUNT, self::COMPANY, self::ACTOR, $role->id, 'spa', self::ACTOR, (int) $epoch, 1, $this->epoch(),
            ['sp.entity.create', 'sp.tickets.create', 'sp.tickets.view', 'sp.tickets.move_stage'], sessionEpoch: (int) $session->session_epoch,
            roleRevision: (int) $role->role_revision, sessionKey: $session->session_key,
        ));

        return $this->dispatch($request, $this->selection($this->scopeRef([
            'activeRoleId' => $role->id, 'activeRoleSlug' => $role->code, 'orgEpoch' => (string) $this->epoch(),
        ])));
    }
}
