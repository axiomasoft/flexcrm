<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Organization;

use App\Operations\AuthorizedProjectRead;
use App\Tenancy\FlexCrmTenantSqlTransaction;
use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\DynamicPermissionRegistrar;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexChassis\Kernel\Database\IsolationLevel;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactChange;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactResult;
use FlexCrm\Modules\Organization\Contracts\DepartmentAdmission;
use FlexCrm\Modules\Organization\Contracts\DepartmentImpact;
use FlexCrm\Modules\Organization\Contracts\DepartmentTreeService;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg-integration')]
final class DepartmentImpactParityTest extends OrgHttpPostgresTestCase
{
    private array $operator;
    private array $employee;
    private string $project;
    private string $invited;

    protected function entitlementPolicy(): SnapshotPolicy
    {
        return new SnapshotPolicy('active', 'none', 'holding', null,
            ['base:plan' => ['state' => 'active', 'plan_version' => 'enterprise@1']],
            ['projects.core.enabled' => true, 'tasks.processes.enabled' => true], []);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $pair = sodium_crypto_sign_keypair();
        $jcs = new JcsCanonicalizer();
        $payload = [
            'schema_version' => 2, 'key_id' => 'impact', 'account_id' => self::ACCOUNT, 'policy_epoch' => 1,
            'billing_state' => 'active', 'base_plan' => ['purchased_seats' => 10],
            'features' => ['projects.core.enabled' => true, 'tasks.processes.enabled' => true],
            'expires_at' => gmdate('c', time() + 300), 'stale_until' => gmdate('c', time() + 600),
        ];
        $signature = sodium_crypto_sign_detached(SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$jcs->canonicalizeValue($payload),
            sodium_crypto_sign_secretkey($pair));
        $payload['signature_ed25519'] = sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->app->instance(SignedTariffGate::class, new SignedTariffGate(['impact' => sodium_crypto_sign_publickey($pair)],
            function (string $account) use ($jcs, $payload): string {
                self::assertSame(self::ACCOUNT, $account);
                self::assertSame(0, $this->app['db']->connection('tenant')->transactionLevel());

                return $jcs->canonicalizeValue($payload);
            }));
        sodium_memzero($pair);
        $this->controlPlane(static fn () => self::fail('Unexpected external command.'));
        $this->operator = $this->role(self::ACTOR, 'org_operator', [
            'org.department.view' => [], 'org.department.edit' => [], 'projects.project.view' => [], 'tsk.task.view' => [],
        ]);
        $this->employee = $this->role($this->member, 'project_reader', ['projects.project.view' => []]);
        $this->admin->table('org.org_department_members')->insert([
            'id' => UuidV7::generate(), 'company_id' => self::COMPANY, 'department_id' => $this->departments[0],
            'user_id' => $this->member, 'role' => 'member', 'is_primary' => true,
        ]);
        $this->project = $this->project();
        $this->invited = $this->project();
        $this->invite($this->invited);
    }

    private function role(string $user, string $slug, array $grants): array
    {
        $role = UuidV7::generate();
        $this->admin->transaction(function () use ($role, $slug, $grants): void {
            $this->bindFixtureScope($this->admin);
            $this->app->make(DynamicPermissionRegistrar::class)->register($this->admin, self::ACCOUNT, array_keys($grants));
            $this->insertAccessRole($role, $slug, $grants);
        });

        return $this->insertWebSession($role, $user) + compact('user', 'role', 'slug', 'grants');
    }

    private function project(
        string $company = self::COMPANY,
        string $owner = self::ACTOR,
        ?string $department = null,
        string $status = 'active',
    ): string {
        $id = UuidV7::generate();
        $this->admin->table('projects.projects')->insert([
            'id' => $id, 'company_id' => $company, 'code' => substr($id, -12), 'title' => 'Projection fixture',
            'kind' => 'project', 'visibility' => 'private', 'owner_user_id' => $owner, 'status' => $status,
            'drive_id' => UuidV7::generate(), 'chat_space_id' => UuidV7::generate(), 'feed_group_id' => UuidV7::generate(),
        ]);
        $this->admin->table('projects.project_department_bindings')->insert([
            'project_id' => $id, 'company_id' => $company,
            'dept_path' => $this->admin->table('org.org_departments')->where('id', $department ?? $this->departments[0])->value('path'),
        ]);

        return $id;
    }

    private function invite(string $id): void
    {
        $this->admin->table('projects.project_members')->insert([
            'project_id' => $id, 'company_id' => self::COMPANY, 'user_id' => $this->member, 'project_role' => 'project_member',
        ]);
    }

    private function admitted(array $session, Closure $work): mixed
    {
        $actor = $session['user'];
        $access = $this->admin->table('access.acc_epoch_fence')->where('principal_id', $actor)
            ->where('company_id', self::COMPANY)->where('principal_type', 'user')->value('access_epoch');
        $proof = new OrgAccessProof(self::ACCOUNT, self::COMPANY, $actor, $session['role'], 'spa', $actor,
            (int) $access, 1, $this->epoch(), array_keys($session['grants']), sessionEpoch: 1,
            roleRevision: $session['revision'], sessionKey: $session['key']);
        $request = Request::create('/_department_impact_fixture');
        $request->attributes->set(OrgAccessProof::class, $proof);
        $this->app->instance('request', $request);
        $selection = $this->selection($this->scopeRef([
            'actorId' => $actor, 'activeRoleId' => $session['role'], 'activeRoleSlug' => $session['slug'],
            'orgEpoch' => (string) $this->epoch(),
        ]));

        return $this->app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:http'), static fn () => $work($proof));
    }

    private function forecast(IsolationLevel $isolation = IsolationLevel::Serializable, ?string $closeChild = null): DepartmentImpactResult
    {
        return $this->admitted($this->operator, function (OrgAccessProof $proof) use ($isolation, $closeChild): DepartmentImpactResult {
            $grant = $this->app->make(DepartmentAdmission::class)->prepare($proof, 'org.department.view', ['id']);
            return $this->app->make(FlexCrmTenantSqlTransaction::class)->run(function (Connection $db) use ($proof, $grant, $closeChild) {
                $grant->revalidate();
                $query = $db->table('org.org_departments as d')->orderBy('d.id');
                $grant->restrict($query, 'd');
                $departments = $query->select(['d.id', 'd.head_user_id', 'd.path'])
                    ->selectRaw('(extract(epoch from d.updated_at) * 1000000)::bigint AS version')->get()
                    ->map(static fn (object $row): array => (array) $row)->all();
                self::assertCount($closeChild === null ? 2 : 3, $departments);
                $members = $db->table('org.org_department_members')->where('company_id', self::COMPANY)
                    ->where('user_id', $this->member)
                    ->get(['user_id', 'department_id', 'role', 'is_primary'])
                    ->map(static fn (object $row): array => (array) $row)->all();
                $after = array_map(fn (array $row): array => $row['department_id'] === $this->departments[0]
                    ? ['department_id' => $this->departments[1]] + $row : $row, $members);
                $nodes = array_column($departments, null, 'id');
                $affected = $this->departments;
                if ($closeChild !== null) {
                    unset($nodes[$this->departments[0]]);
                    $label = substr(strrchr($nodes[$closeChild]['path'], '.'), 1);
                    $nodes[$closeChild]['path'] = $nodes[$this->departments[1]]['path'].'.'.$label;
                    $affected[] = $closeChild;
                    sort($affected, SORT_STRING);
                }
                $delta = new DepartmentImpactChange(self::COMPANY, $closeChild === null ? 'reassign' : 'close', $proof->orgEpoch(),
                    $departments, array_values($nodes), $members, $after, [$this->member]);
                self::assertSame($affected, $delta->affectedDepartmentIds());
                try {
                    $impact = $this->app->make(DepartmentImpact::class)->project($proof, $delta);
                } catch (DomainProblem $failure) {
                    self::assertNull($db->scalar("SELECT NULLIF(current_setting('flexcrm.org_scope_ltree',true),'')", [], false));
                    throw $failure;
                }
                self::assertSame(self::ACTOR, $db->scalar("SELECT current_setting('flexcrm.actor_id')", [], false));
                self::assertNull($db->scalar("SELECT NULLIF(current_setting('flexcrm.org_scope_ltree',true),'')", [], false));

                return $impact;
            }, $isolation);
        });
    }

    private function read(array $session, string $project): array
    {
        return $this->admitted($session, fn () => $this->app->make(AuthorizedProjectRead::class)->execute($project));
    }

    public function test_owner_reads_agree_before_and_after_the_last_department_grant_is_removed(): void
    {
        self::assertSame($this->project, $this->read($this->employee, $this->project)['projectId']);
        self::assertSame($this->invited, $this->read($this->employee, $this->invited)['projectId']);
        $result = $this->forecast();
        self::assertSame([$this->project], $result->projectIds);
        self::assertSame([], $result->unassignedTaskIds);
        self::assertSame(['projects.project.view'], $result->inheritedPermissions);
        self::assertSame($result->fingerprint, $this->forecast()->fingerprint);
        $this->admin->table('org.org_department_members')->where('user_id', $this->member)
            ->update(['department_id' => $this->departments[1]]);
        self::assertSame($this->invited, $this->read($this->employee, $this->invited)['projectId']);
        try {
            $this->read($this->employee, $this->project);
            self::fail('A private project survived removal of its last grant.');
        } catch (DomainProblem $e) {
            self::assertSame(404, $e->httpStatus());
        }
    }

    public function test_an_additional_proven_role_pin_and_new_direct_invitation_change_the_confirmation(): void
    {
        $initial = $this->forecast();
        $pinned = $this->role($this->member, 'second_reader', ['projects.project.view' => ['scope' => 'department']]);
        $this->admin->table('access.acc_user_role_assignments')->where('id', $pinned['assignment'])
            ->update(['department_id' => $this->departments[0]]);
        $secondary = $this->forecast();
        self::assertSame([], $secondary->projectIds);
        self::assertFalse(hash_equals($initial->fingerprint, $secondary->fingerprint));
        $this->admin->table('org.org_department_members')->where('user_id', $this->member)
            ->update(['department_id' => $this->departments[1]]);
        self::assertSame($this->project, $this->read($pinned, $this->project)['projectId']);
        $this->admin->table('org.org_department_members')->where('user_id', $this->member)
            ->update(['department_id' => $this->departments[0]]);
        $this->admin->table('access.acc_active_role_sessions')->where('id', $pinned['session'])->update(['invalidated_at' => now()]);
        $again = $this->forecast();
        self::assertSame([$this->project], $again->projectIds);
        $this->invite($this->project);
        $direct = $this->forecast();
        self::assertSame([], $direct->projectIds);
        self::assertFalse(hash_equals($again->fingerprint, $direct->fingerprint));
    }

    public function test_foreign_and_non_visible_projects_and_masked_assignees_do_not_affect_the_result(): void
    {
        $initial = $this->forecast();
        $foreign = $this->project($this->foreignCompany, $this->foreignUser);
        $hidden = $this->project(self::COMPANY, $this->member);
        $after = $this->forecast();
        self::assertSame([$this->project], $after->projectIds);
        self::assertSame($initial->fingerprint, $after->fingerprint);
        $serialized = json_encode($after, JSON_THROW_ON_ERROR);
        foreach ([$foreign, $hidden, $this->member, $this->foreignUser, 'Projection fixture'] as $private) {
            self::assertStringNotContainsString($private, $serialized);
        }

        $this->operator = $this->role(self::ACTOR, 'limited_operator', [
            'org.department.view' => [], 'org.department.edit' => [],
            'projects.project.view' => ['fields' => ['default_mode' => 'read_only', 'explicit_deny' => ['projectId']]],
            'tsk.task.view' => ['fields' => ['default_mode' => 'read_only', 'fields' => [
                'assignee_id' => ['mode' => 'masked', 'mask_strategy' => 'inn_tail'],
            ]]],
        ]);
        $limited = $this->forecast();
        self::assertSame([], $limited->projectIds);
        self::assertSame([], $limited->inheritedPermissions);
        $this->admin->table(TaskTable::Tasks->qualified($this->admin))->insert([
            'id' => UuidV7::generate(), 'title' => 'Assigned', 'company_id' => self::COMPANY,
            'author_id' => self::ACTOR, 'assignee_id' => $this->member, 'department_id' => $this->departments[0],
            'needs_reassignment' => true,
        ]);
        $this->invite($this->project);
        $masked = $this->forecast();
        self::assertSame([], $masked->unassignedTaskIds);
        self::assertSame($limited->fingerprint, $masked->fingerprint);
    }

    public function test_manager_tree_and_acl_revisions_invalidate_an_old_preview(): void
    {
        $initial = $this->forecast();
        $this->admin->table('org.org_departments')->where('id', $this->departments[1])->update(['head_user_id' => self::ACTOR]);
        $manager = $this->forecast();
        self::assertFalse(hash_equals($initial->fingerprint, $manager->fingerprint));
        $this->admin->table('org.org_tree_meta')->where('id', 1)->increment('hierarchy_epoch');
        $tree = $this->forecast();
        self::assertFalse(hash_equals($manager->fingerprint, $tree->fingerprint));

        $entry = ['company_id' => self::COMPANY, 'resource_type' => 'projects.project',
            'resource_id' => $this->project, 'access_level' => 'read', 'granted_by' => self::ACTOR];
        $this->admin->table('access.acc_resource_acls')->insert($entry + ['subject_type' => 'user', 'subject_id' => self::ACTOR]);
        $restricted = $this->forecast();
        self::assertSame([], $restricted->projectIds);
        self::assertFalse(hash_equals($tree->fingerprint, $restricted->fingerprint));
        $group = UuidV7::generate();
        $this->admin->table('access.acc_resource_acls')->insert($entry + ['subject_type' => 'group', 'subject_id' => $group]);
        $this->admin->table('access.acc_node_ancestors')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'group_membership', 'ancestor_id' => $group,
            'descendant_id' => $this->member, 'depth' => 1,
        ]);
        $restored = $this->forecast();
        self::assertSame([$this->project], $restored->projectIds);
        self::assertFalse(hash_equals($tree->fingerprint, $restored->fingerprint));
        self::assertSame($this->project, $this->read($this->employee, $this->project)['projectId']);
    }

    public function test_conflicting_writer_and_weak_snapshot_cannot_authorize_a_change(): void
    {
        $writer = $this->pdo($this->database, $this->admin->getConfig('username'), $this->admin->getConfig('password'));
        $writer->beginTransaction();
        try {
            $locked = $writer->prepare('SELECT id FROM projects.project_members WHERE project_id = ? FOR UPDATE NOWAIT');
            $locked->execute([$this->invited]);
            self::assertIsString($locked->fetchColumn());
            $this->forecast();
            self::fail('A conflicting writer went undetected.');
        } catch (QueryException $error) {
            self::assertSame('55P03', $error->errorInfo[0]);
        } finally {
            $writer->rollBack();
        }
        $this->expectException(WireError::class);
        $this->forecast(IsolationLevel::ReadCommitted);
    }

    public function test_an_expired_policy_cannot_be_confirmed(): void
    {
        $this->forecast();
        $this->admin->table('org.org_entitlement_cache')->where('id', 1)->update(['issued_at' => now()->subMinutes(3), 'expires_at' => now()->subSecond()]);
        $this->expectException(DomainProblem::class);
        $this->forecast();
    }

    public function test_missing_employee_role_proof_is_not_treated_as_an_empty_result(): void
    {
        $this->admin->table('access.acc_active_role_sessions')->where('principal_id', $this->member)
            ->update(['invalidated_at' => now()]);
        $this->expectException(WireError::class);
        $this->forecast();
    }

    private function create(array $session, ?string $parent, ?string $head = null): string
    {
        return $this->admitted($session, function (OrgAccessProof $proof) use ($parent, $head): string {
            $input = ['name' => 'New department', 'parent_id' => $parent];
            if ($head !== null) {
                $input['head_user_id'] = $head;
            }
            $facts = static function (Connection $db) use ($parent): array {
                if ($parent === null) {
                    return ['company_id' => self::COMPANY];
                }
                $row = $db->table('org.org_departments')->useWritePdo()->where('company_id', self::COMPANY)
                    ->where('id', $parent)->whereNull('deleted_at')->lock('FOR SHARE NOWAIT')
                    ->first(['id', 'company_id', 'head_user_id', 'path']);
                $ancestors = $row === null ? [] : $db->table('org.org_departments')->useWritePdo()
                    ->where('company_id', self::COMPANY)->whereNull('deleted_at')
                    ->whereRaw('path OPERATOR(ext.@>) ?::ext.ltree', [$row->path])->orderBy('id')->pluck('id')->all();

                return ['company_id' => self::COMPANY, 'department_id' => $row?->id,
                    'owner_id' => $row?->head_user_id, 'department_ancestors' => $ancestors];
            };
            $tx = $this->app->make(FlexCrmTenantSqlTransaction::class);
            $access = $this->app->make(DepartmentAdmission::class)->prepare($proof, 'org.department.create',
                array_keys($input), $tx->run($facts), $input);

            return $tx->run(function (Connection $db) use ($access, $facts, $proof, $input, $parent, $head): string {
                $access->revalidate();
                $access->assertRow($facts($db));
                $actor = new OrgActorContext(self::ACCOUNT, self::COMPANY, 'scoped', $proof->actorId(), $proof->roleId());

                return $this->app->make(DepartmentTreeService::class)
                    ->createDepartment($actor, self::COMPANY, $input['name'], $parent, headUserId: $head)->id;
            });
        });
    }

    public function test_create_requires_company_scope_for_root_and_a_live_authorized_parent_for_child(): void
    {
        $full = $this->role(self::ACTOR, 'company_creator', ['org.department.create' => []]);
        $limited = $this->role($this->member, 'branch_creator', ['org.department.create' => [
            'scope' => 'department', 'fields' => ['default_mode' => 'read_write', 'explicit_deny' => ['head_user_id']],
        ]]);
        $root = $this->create($full, null);
        $child = $this->create($limited, $this->departments[0]);
        $nodes = $this->admin->table('org.org_departments');
        self::assertTrue((clone $nodes)->where('id', $root)->whereNull('parent_id')->exists());
        self::assertSame($this->departments[0], (clone $nodes)->where('id', $child)->value('parent_id'));
        $foreign = (clone $nodes)->where('company_id', $this->foreignCompany)->value('id');
        (clone $nodes)->where('id', $root)->update(['deleted_at' => now()]);
        $count = (clone $nodes)->count();
        foreach ([[$limited, null, null], [$limited, $this->departments[1], null], [$full, $foreign, null],
            [$full, $root, null], [$limited, $this->departments[0], self::ACTOR]] as [$creator, $parent, $head]) {
            try {
                $this->create($creator, $parent, $head);
                self::fail('Created a department without permission.');
            } catch (WireError $error) {
                self::assertSame(403, $error->status);
                self::assertSame($count, (clone $nodes)->count());
            }
        }
    }

    public function test_owner_project_read_respects_field_policy_and_never_returns_internal_links(): void
    {
        $restricted = $this->role($this->member, 'private_titles', [
            'projects.project.view' => ['fields' => ['default_mode' => 'hidden', 'fields' => [
                'projectId' => ['mode' => 'read_only'],
            ]]],
        ]);
        self::assertSame(['projectId' => $this->project], $this->read($restricted, $this->project));
    }

    public function test_prepared_admission_rejects_replaced_signature_even_at_the_same_epoch(): void
    {
        $this->expectException(DomainProblem::class);
        $this->admitted($this->operator, function (OrgAccessProof $proof): void {
            $grant = $this->app->make(DepartmentAdmission::class)->prepare($proof, 'org.department.view', ['id']);
            $this->admin->table('org.org_entitlement_cache')->where('id', 1)->update(['ed25519_sig' => str_repeat('0', 128)]);
            $this->app->make(FlexCrmTenantSqlTransaction::class)->run($grant->revalidate(...));
        });
    }

    public function test_scope_is_applied_before_count_and_limit_and_replay_is_reprojected(): void
    {
        $reader = $this->role($this->member, 'limited_reader', [
            'org.department.view' => ['scope' => 'department', 'fields' => [
                'default_mode' => 'read_only', 'explicit_deny' => ['head_user_id'],
            ]],
        ]);
        $this->admitted($reader, function (OrgAccessProof $proof): void {
            $access = $this->app->make(DepartmentAdmission::class)->prepare($proof, 'org.department.view', ['id', 'head_user_id']);
            $this->app->make(FlexCrmTenantSqlTransaction::class)->run(function (Connection $db) use ($access): void {
                $access->revalidate();
                $rows = $db->table('org.org_departments as d')->orderByDesc('d.id');
                $access->restrict($rows, 'd');
                self::assertSame(1, (clone $rows)->count());
                self::assertSame([$this->departments[0]], $rows->limit(1)->pluck('d.id')->all());
                $record = ['id' => $this->departments[0], 'head_user_id' => self::ACTOR];
                self::assertSame(['id' => $this->departments[0]], $access->project($record));
            });
        });
    }

    private function operatorMembership(string $department): void
    {
        $this->admin->table('org.org_department_members')->insert([
            'id' => UuidV7::generate(), 'company_id' => self::COMPANY, 'department_id' => $department,
            'user_id' => self::ACTOR, 'role' => 'member', 'is_primary' => false,
        ]);
    }

    public function test_inherited_only_operator_sees_exactly_the_projects_available_to_their_own_reader(): void
    {
        $owner = UuidV7::generate();
        $this->admin->table('org.org_users')->insert(['id' => $owner, 'full_name' => 'Project owner',
            'email' => 'owner-'.$owner.'@example.test', 'locale' => 'kk', 'revocation_epoch' => 1]);
        $this->admin->table('org.org_company_members')->insert(['user_id' => $owner, 'company_id' => self::COMPANY]);
        $this->operatorMembership($this->departments[0]);
        $visible = $this->project(owner: $owner);
        self::assertSame($visible, $this->read($this->operator, $visible)['projectId']);
        $lost = [$this->project, $visible];
        sort($lost, SORT_STRING);
        $expected = $this->forecast();
        self::assertSame($lost, $expected->projectIds);
        $hidden = $this->project(owner: $owner, department: $this->departments[1]);
        try {
            $this->read($this->operator, $hidden);
            self::fail('The operator read a sibling branch.');
        } catch (DomainProblem $error) {
            self::assertSame(404, $error->httpStatus());
        }
        $check = $this->forecast();
        self::assertSame($lost, $check->projectIds);
        self::assertSame($expected->fingerprint, $check->fingerprint);

        $this->operatorMembership($this->departments[1]);
        self::assertSame($hidden, $this->read($this->operator, $hidden)['projectId']);
        $multiple = $this->forecast();
        self::assertSame($lost, $multiple->projectIds);
        self::assertSame($multiple->fingerprint, $this->forecast()->fingerprint);
    }

    public function test_recoverable_project_failure_restores_the_operator_scope_before_outer_rollback(): void
    {
        $this->operatorMembership($this->departments[0]);
        // PostgreSQL accepts a label longer than the Projects domain limit of 256 characters.
        $this->admin->table('projects.project_department_bindings')->where('project_id', $this->project)
            ->update(['dept_path' => str_repeat('a', 257)]);
        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('Department binding requires a valid ltree path.');
        $this->forecast();
    }

    public function test_readable_legal_hold_project_is_in_the_loss_forecast(): void
    {
        $held = $this->project(status: 'legal_hold');
        self::assertSame($held, $this->read($this->operator, $held)['projectId']);
        self::assertSame($held, $this->read($this->employee, $held)['projectId']);
        self::assertContains($held, $this->forecast()->projectIds);
        $this->admin->table('org.org_department_members')->where('user_id', $this->member)
            ->update(['department_id' => $this->departments[1]]);
        try {
            $this->read($this->employee, $held);
            self::fail('The employee retained inherited access to a project on legal hold.');
        } catch (DomainProblem $error) {
            self::assertSame(404, $error->httpStatus());
        }
    }

    private function acl(string $type, string $resource, string $subject, string $id, string $level = 'read', bool $expired = false): void
    {
        $this->admin->table('access.acc_resource_acls')->insert([
            'company_id' => self::COMPANY, 'resource_type' => $type, 'resource_id' => $resource,
            'subject_type' => $subject, 'subject_id' => $id, 'access_level' => $level,
            'granted_by' => self::ACTOR, 'expires_at' => $expired ? now()->subMinute() : null,
        ]);
    }

    private function denied(Closure $operation): void
    {
        try {
            $operation();
            self::fail('The authority check did not deny this operation.');
        } catch (WireError $error) {
            self::assertSame(403, $error->status);
        }
    }

    private function directory(array $reader, bool $visible): void
    {
        $this->admitted($reader, function (OrgAccessProof $proof) use ($visible): void {
            $admission = $this->app->make(DepartmentAdmission::class);
            $departments = $admission->prepare($proof, 'org.department.view', ['id']);
            $members = $admission->prepare($proof, 'org.member.view', ['id']);
            $this->app->make(FlexCrmTenantSqlTransaction::class)->run(function (Connection $db) use ($departments, $members, $visible): void {
                $cases = [
                    [$departments, 'org.org_departments as d', 'd', 'department_id', $this->departments[0], $this->departments[1]],
                    [$members, 'org.org_users as u', 'u', 'owner_id', $this->member, self::ACTOR],
                ];
                foreach ($cases as [$access, $table, $alias, $key, $id, $other]) {
                    $access->revalidate();
                    $query = $db->table($table)->orderByRaw($alias.'.id = ? DESC', [$id]);
                    $access->restrict($query, $alias);
                    self::assertSame($visible ? 2 : 1, (clone $query)->count());
                    self::assertSame([$visible ? $id : $other], $query->limit(1)->pluck($alias.'.id')->all());
                    $facts = ['company_id' => self::COMPANY, $key => $id];
                    if ($visible) {
                        $access->assertRow($facts);
                    } else {
                        $this->denied(fn () => $access->assertRow($facts));
                    }
                    $this->denied(fn () => $access->assertRow(['company_id' => self::COMPANY]));
                }
            });
        });
    }

    public function test_directory_acls_filter_department_and_user_counts_pages_and_individual_rows(): void
    {
        $reader = $this->role(self::ACTOR, 'directory_reader', ['org.department.view' => [], 'org.member.view' => []]);
        $this->acl('org_department', $this->departments[0], 'user', $this->member);
        $this->acl('org_user', $this->member, 'role', $this->employee['role']);
        $this->directory($reader, false);
        $group = UuidV7::generate();
        $this->acl('org_department', $this->departments[0], 'group', $group);
        $this->acl('org_user', $this->member, 'group', $group);
        $this->admin->table('access.acc_node_ancestors')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'group_membership', 'ancestor_id' => $group,
            'descendant_id' => self::ACTOR, 'depth' => 1,
        ]);
        $this->directory($reader, true);
    }

    public function test_expired_only_acl_stays_closed_until_an_active_subject_matches(): void
    {
        $reader = $this->role(self::ACTOR, 'directory_reader', ['org.department.view' => [], 'org.member.view' => []]);
        $this->acl('org_department', $this->departments[0], 'user', self::ACTOR, expired: true);
        $this->acl('org_user', $this->member, 'user', self::ACTOR, expired: true);
        $this->directory($reader, false);
        $this->operatorMembership($this->departments[1]);
        $this->acl('org_department', $this->departments[0], 'role', $reader['role']);
        $this->acl('org_user', $this->member, 'department', $this->departments[1]);
        $this->directory($reader, true);
    }

    public function test_read_acl_does_not_authorize_edit_preview_child_or_root_creation(): void
    {
        $writer = $this->role(self::ACTOR, 'directory_writer', ['org.department.create' => [], 'org.department.edit' => []]);
        $this->acl('org_department', $this->departments[0], 'user', self::ACTOR);
        $this->acl('org_company', self::COMPANY, 'role', $writer['role']);
        $this->denied(fn () => $this->forecast());
        $this->denied(fn () => $this->create($writer, $this->departments[0]));
        $this->denied(fn () => $this->create($writer, null));
        $this->denied(fn () => $this->admitted($writer, function (OrgAccessProof $proof): void {
            $facts = ['company_id' => self::COMPANY, 'department_id' => $this->departments[0]];
            $access = $this->app->make(DepartmentAdmission::class)->prepare($proof, 'org.department.edit',
                ['name'], $facts, ['name' => 'Edited']);
            $this->app->make(FlexCrmTenantSqlTransaction::class)->run(static function () use ($access, $facts): void {
                $access->revalidate();
                $access->assertRow($facts);
            });
        }));
        self::assertSame(2, $this->admin->table('org.org_departments')->where('company_id', self::COMPANY)->count());
        $this->acl('org_department', $this->departments[0], 'role', $this->operator['role'], 'write');
        self::assertSame([$this->project], $this->forecast()->projectIds);
    }

    public function test_company_view_does_not_extend_department_edit_to_the_destination(): void
    {
        $this->operator = $this->role(self::ACTOR, 'scoped_editor', [
            'org.department.view' => [], 'org.department.edit' => ['scope' => 'department'], 'projects.project.view' => [],
        ]);
        $this->operatorMembership($this->departments[0]);
        $this->denied(fn () => $this->forecast());
        $this->operatorMembership($this->departments[1]);
        self::assertSame([$this->project], $this->forecast()->projectIds);
    }

    public function test_close_requires_delete_on_source_and_edit_on_destination_and_moved_child(): void
    {
        $creator = $this->role(self::ACTOR, 'company_creator', ['org.department.create' => []]);
        $child = $this->create($creator, $this->departments[0]);
        $this->operator = $this->role(self::ACTOR, 'branch_editor', [
            'org.department.view' => [], 'org.department.delete' => [],
            'org.department.edit' => ['scope' => 'department'], 'projects.project.view' => [],
        ]);
        $this->operatorMembership($this->departments[1]);
        $this->denied(fn () => $this->forecast(closeChild: $child));
        $this->operatorMembership($child);
        self::assertSame([$this->project], $this->forecast(closeChild: $child)->projectIds);
        $this->operator = $this->role(self::ACTOR, 'scoped_delete', [
            'org.department.view' => [], 'org.department.delete' => ['scope' => 'department'],
            'org.department.edit' => [], 'projects.project.view' => [],
        ]);
        $this->denied(fn () => $this->forecast(closeChild: $child));
    }
}
