<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

abstract class AccessHttpPostgresTestCase extends OrgHttpPostgresTestCase
{
    /** @param list<string> $extraPermissions */
    protected function accessRequest(string $method, string $path, array $input = [], array $headers = [],
        array $extraPermissions = [], ?string $raw = null,
    ): Response {
        $request = Request::create($path, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: $raw ?? json_encode((object) $input, JSON_THROW_ON_ERROR));
        $request->headers->add($headers + ['Idempotency-Key' => UuidV7::generate()]);
        $session = $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)
            ->where('active_role_id', self::ROLE)->first();
        $revision = (int) $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision');
        $epoch = (int) $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')
            ->where('principal_id', self::ACTOR)->where('company_id', $this->activeCompany)->value('access_epoch');
        $permissions = $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)
            ->where('effect', 'allow')->pluck('permission_key')->all();
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            $this->accountId, $this->activeCompany, self::ACTOR, self::ROLE, 'spa', self::ACTOR, $epoch, 1, $this->epoch(),
            [...$permissions, ...$extraPermissions], sessionEpoch: (int) $session->session_epoch,
            roleRevision: $revision, sessionKey: $session->session_key,
        ));

        return $this->dispatch($request, $this->tenantSelection(self::ACTOR, $this->activeCompany));
    }

    protected function putGrant(string $role, string $key, array $grant = []): void
    {
        [$module, $entity, $action] = explode('.', $key);
        $this->admin->table('access.acc_role_permissions')->updateOrInsert(['role_id' => $role, 'permission_key' => $key], [
            'company_id' => self::COMPANY, 'module_key' => $module, 'entity_key' => $entity, 'action' => $action,
            'data_scope' => $grant['data_scope'] ?? 'company',
            'field_policy_json' => json_encode((object) ($grant['field_policy'] ?? ['default_mode' => 'read_write']), JSON_THROW_ON_ERROR),
            'condition_json' => json_encode((object) ($grant['condition'] ?? []), JSON_THROW_ON_ERROR),
            'stage_scope_json' => json_encode((object) ($grant['stage_scope'] ?? []), JSON_THROW_ON_ERROR),
        ]);
    }

    protected function accessProblem(Response $response, int $status, string $code): void
    {
        self::assertSame($code, self::json($response, $status)['error_code']);
    }
}

#[Group('pg-integration')]
final class RoleAntiEscalationGuardTest extends AccessHttpPostgresTestCase
{
    private const string ROLES = '/api/v1/access/roles';
    private const string ASSIGNMENTS = '/api/v1/access/assignments';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin->table('access.acc_roles')->where('id', self::ROLE)->update(['scope_ceiling' => 'company', 'hierarchy_rank' => 20]);
        foreach (['access.role.view', 'access.role.manage', 'access.assignment.manage'] as $permission) {
            $this->putGrant(self::ROLE, $permission);
        }
        $this->putGrant(self::ROLE, 'org.member.view', ['field_policy' => [
            'default_mode' => 'read_only', 'fields' => ['salary' => ['mode' => 'hidden']],
        ]]);
        $this->putGrant(self::ROLE, 'ai.agent.view');
        $this->controlPlane(static fn (): array => throw new \LogicException('Unplanned identity Wire lookup.'));
    }

    public function test_delegated_administration_enforces_all_bounds_and_publishes_changes(): void
    {
        $source = UuidV7::generate();
        $owner = UuidV7::generate();
        $protectedAssignment = UuidV7::generate();
        $this->insertAccessRole($source, 'template', []);
        $this->admin->table('access.acc_roles')->where('id', $source)->update(['scope_ceiling' => 'company']);
        $this->admin->table('access.acc_roles')->insert([
            'id' => $owner, 'code' => 'company_owner', 'name' => 'Owner', 'is_system' => true,
            'scope_ceiling' => 'holding_all', 'hierarchy_rank' => 10,
        ]);
        $this->admin->table('access.acc_user_role_assignments')->insert([
            'id' => $protectedAssignment, 'principal_type' => 'user', 'principal_id' => $this->member,
            'role_id' => $owner, 'company_id' => self::COMPANY,
        ]);

        self::assertContains(self::ROLE, array_column(self::json($this->accessRequest('GET', self::ROLES), 200)['data'], 'id'));
        self::assertSame($source, self::json($this->accessRequest('GET', self::ROLES.'/'.$source), 200)['id']);
        $version = $this->panelVersion();
        $cloned = self::json($this->accessRequest('POST', self::ROLES.'/'.$source.'/clone', [
            'code' => 'delegated', 'name' => 'Delegated',
        ]), 201);
        $role = $cloned['role_id'];
        $endpoint = self::ROLES.'/'.$role.'/permissions';
        $grant = ['permission_key' => 'org.member.view', 'data_scope' => 'company',
            'field_policy' => ['default_mode' => 'read_only', 'fields' => ['salary' => ['mode' => 'hidden']]]];

        $this->accessProblem($this->accessRequest('PUT', self::ROLES.'/'.self::ROLE.'/permissions', ['permissions' => []]),
            403, 'role_self_escalation_forbidden');
        $this->accessProblem($this->accessRequest('DELETE', self::ROLES.'/'.$owner), 403, 'system_role_immutable');
        $this->accessProblem($this->accessRequest('POST', self::ASSIGNMENTS, ['user_id' => $this->member, 'role_id' => $owner]),
            403, 'hierarchy_rank_escalation_forbidden');
        $this->accessProblem($this->accessRequest('DELETE', self::ASSIGNMENTS.'?assignment_id='.$protectedAssignment),
            403, 'hierarchy_rank_escalation_forbidden');
        $this->accessProblem($this->accessRequest('PUT', $endpoint, ['scope_ceiling' => 'holding_all', 'permissions' => [$grant]]),
            403, 'scope_ceiling_exceeded');
        $this->accessProblem($this->accessRequest('PUT', $endpoint, ['permissions' => [array_replace($grant, ['data_scope' => 'holding_all'])]]),
            403, 'scope_ceiling_exceeded');
        $this->accessProblem($this->accessRequest('PUT', $endpoint, ['permissions' => [array_replace($grant, [
            'field_policy' => ['default_mode' => 'read_only'],
        ])]]), 403, 'field_policy_ceiling_exceeded');
        foreach (['org.company.edit', 'ai.agent.view'] as $permission) {
            $this->accessProblem($this->accessRequest('PUT', $endpoint, [
                'permissions' => [['permission_key' => $permission, 'data_scope' => 'company']],
            ]), 403, 'permission_ceiling_exceeded');
        }
        foreach (['ai.*', 'ai.**'] as $permission) {
            $this->accessProblem($this->accessRequest('PUT', $endpoint, [
                'permissions' => [['permission_key' => $permission, 'data_scope' => 'company']],
            ]), 422, 'validation_failed');
        }
        $this->accessProblem($this->accessRequest('PUT', $endpoint, raw: '{"permissions":[],"permissions":[]}'), 400, 'invalid_json');
        $this->accessProblem($this->accessRequest('PUT', $endpoint, raw: '{"permissions":[{"permission_key":"org.member.view",'
            .'"data_scope":"company","field_policy":{"fields":{"amount":{"mode":"read_write","max_write_value":1.25}}}}]}'),
            400, 'invalid_json');
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'like', 'access.%')->count());
        self::assertSame($version + 1, $this->panelVersion());

        $grant['condition'] = ['publisher_not_editor' => true, 'task_accept_author_only' => true];
        $grant['stage_scope'] = ['default' => ['visible_stages' => ['won'], 'move_transitions' => (object) []]];
        $this->putGrant(self::ROLE, 'org.member.view', $grant);
        self::json($this->accessRequest('PUT', $endpoint, ['permissions' => [$grant]]), 200);
        $saved = $this->admin->table('access.acc_role_permissions')->where('role_id', $role)->sole();
        self::assertEquals($grant['condition'], json_decode($saved->condition_json, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(['won'], json_decode($saved->stage_scope_json, true, flags: JSON_THROW_ON_ERROR)['default']['visible_stages']);
        $assignment = self::json($this->accessRequest('POST', self::ASSIGNMENTS, ['user_id' => $this->member, 'role_id' => $role]), 201);
        self::assertContains($assignment['assignment_id'], array_column(self::json($this->accessRequest('GET', self::ASSIGNMENTS), 200)['data'], 'id'));
        self::assertSame(204, $this->accessRequest('DELETE', self::ASSIGNMENTS.'?assignment_id='.$assignment['assignment_id'])->getStatusCode());
        self::assertSame(204, $this->accessRequest('DELETE', self::ROLES.'/'.$role)->getStatusCode());
        self::assertTrue((bool) $this->admin->table('access.acc_roles')->where('id', $role)->value('is_archived'));
        self::assertNotNull($this->admin->table('access.acc_user_role_assignments')->where('id', $assignment['assignment_id'])->value('revoked_at'));
        self::assertEqualsCanonicalizing([
            'access.role.created', 'access.role.updated', 'access.assignment.granted', 'access.assignment.revoked', 'access.role.archived',
        ], $this->admin->table('integration.events')->where('event_type', 'like', 'access.%')->pluck('event_type')->all());
        self::assertSame($version + 5, $this->panelVersion());
    }

    public function test_concurrent_target_change_is_revalidated_in_tx1(): void
    {
        $role = UuidV7::generate();
        $this->insertAccessRole($role, 'delegated', []);
        $this->admin->table('access.acc_roles')->where('id', $role)->update(['scope_ceiling' => 'company']);
        $version = $this->panelVersion();
        $changed = false;
        $this->app['db']->listen(function (QueryExecuted $query) use ($role, &$changed): void {
            if (!$changed && $query->connectionName === 'tenant' && str_contains($query->sql, 'hashtextextended(?, 6051)')) {
                $changed = true;
                $this->admin->table('access.acc_roles')->where('id', $role)->update(['hierarchy_rank' => 10]);
            }
        });
        $this->accessProblem($this->accessRequest('PUT', self::ROLES.'/'.$role.'/permissions', ['permissions' => []]),
            409, 'authorization_changed');
        self::assertTrue($changed);
        self::assertSame(0, $this->admin->table('integration.events')->where('event_type', 'access.role.updated')->count());
        self::assertSame($version, $this->panelVersion());
    }

    private function panelVersion(): int
    {
        return (int) $this->admin->table('access.azg_panel_state')->where('panel', 'crm')->value('version');
    }
}
