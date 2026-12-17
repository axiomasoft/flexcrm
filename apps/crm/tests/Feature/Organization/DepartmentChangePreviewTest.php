<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Organization;

use App\Operations\AuthorizedProjectRead;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Organization\Application\Actions\CreateDepartmentAction;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\SerializableOrgTransaction;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Support\OpaqueCursorCodec;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

#[Group('pg19-live')]
final class DepartmentChangePreviewTest extends OrgHttpPostgresTestCase
{
    private const string DEPARTMENTS = '/api/v1/org/departments';
    private const string PREVIEW = self::DEPARTMENTS.'/change-preview';

    private string $operatorRole;
    private array $operatorSession;
    private const array OPERATOR_GRANTS = [
        'org.department.view', 'org.member.view', 'org.department.edit', 'org.department.delete',
        'org.department.create', 'projects.project.view',
    ];

    protected function entitlementPolicy(): SnapshotPolicy
    {
        return new SnapshotPolicy('active', 'none', 'holding', null,
            ['base:plan' => ['state' => 'active', 'plan_version' => 'enterprise@1']],
            ['org.holding_mode' => true, 'projects.core.enabled' => true],
            ['org.departments.max' => $this->departmentQuota(), 'org.seats.max' => $this->seatQuota()]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $this->app->instance(CompiledPermissionCatalog::class, CompiledPermissionCatalog::fromArray(json_decode(
            file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR,
        )));
        $canonical = new JcsCanonicalizer();
        $pair = sodium_crypto_sign_keypair();
        $payload = [
            'schema_version' => 2, 'key_id' => 'f13-fixture', 'account_id' => self::ACCOUNT, 'policy_epoch' => 1,
            'billing_state' => 'active', 'base_plan' => ['purchased_seats' => 10], 'features' => ['org.holding_mode' => true, 'projects.core.enabled' => true],
            'limits' => ['org.departments.max' => (int) $this->departmentQuota()],
            'expires_at' => gmdate('c', time() + 300), 'stale_until' => gmdate('c', time() + 600),
        ];
        $signature = sodium_crypto_sign_detached(SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$canonical->canonicalizeValue($payload),
            sodium_crypto_sign_secretkey($pair));
        $payload['signature_ed25519'] = sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->app->instance(SignedTariffGate::class, new SignedTariffGate(['f13-fixture' => sodium_crypto_sign_publickey($pair)],
            function (string $account) use ($canonical, $payload): string {
                self::assertSame(self::ACCOUNT, $account);
                self::assertSame(0, $this->app['db']->connection('tenant')->transactionLevel());

                return $canonical->canonicalizeValue($payload);
            }));
        sodium_memzero($pair);
        self::assertSame($this->app->make(SignedTariffGate::class), $this->app->make(TariffGatePort::class));
    }

    protected function seed(): void
    {
        parent::seed();
        $this->operatorRole = UuidV7::generate();
        $this->admin->transaction(function (): void {
            $this->insertAccessRole($this->operatorRole, 'f13_operator', array_fill_keys(self::OPERATOR_GRANTS, []));
            $this->operatorSession = $this->insertWebSession($this->operatorRole, self::ACTOR);
        });
    }

    public function test_lazy_reads_do_not_project_neighbor_departments_or_employee_fields(): void
    {
        [$source, $target] = $this->departments;
        $child = $this->insertDepartment('Поддержка', $source);
        $other = $this->admin->table('org.org_departments')->where('company_id', $this->foreignCompany)->value('id');
        $this->admin->table('org.org_department_members')->insert([
            'id' => UuidV7::generate(), 'company_id' => self::COMPANY, 'department_id' => $source,
            'user_id' => $this->member, 'role' => 'member', 'is_primary' => true,
        ]);
        $roots = self::json($this->organization('GET', self::DEPARTMENTS.'?parentId=&limit=1'), 200);
        self::assertCount(1, $roots['data']);
        self::assertNotEmpty($roots['meta']['next_cursor']);
        $next = self::json($this->organization('GET', self::DEPARTMENTS.'?parentId=&limit=1&cursor='.
            rawurlencode($roots['meta']['next_cursor'])), 200);
        self::assertEqualsCanonicalizing([$source, $target], [$roots['data'][0]['id'], $next['data'][0]['id']]);
        $nodes = self::json($this->organization('GET', self::DEPARTMENTS.'?parentId='.$source), 200);
        self::assertSame([$child], array_column($nodes['data'], 'id'));
        self::assertFalse($nodes['data'][0]['hasChildren']);
        self::json($this->organization('GET', self::DEPARTMENTS.'?parentId='.$other), 404);
        self::json($this->organization('GET', self::DEPARTMENTS.'/'.$other), 404);
        $people = self::json($this->organization('GET', '/api/v1/org/users?departmentId='.$source.'&q=Mercury'), 200);
        self::assertCount(1, $people['data']);
        self::assertEquals(['member_role' => 'member', 'is_primary' => true, 'id' => $this->member,
            'full_name' => 'Mercury Member', 'status' => 'active'], $people['data'][0]);
        self::assertArrayNotHasKey('email', $people['data'][0]);
        $this->admin->table('org.org_departments')->where('id', $source)->update(['deleted_at' => now()]);
        self::json($this->organization('GET', self::DEPARTMENTS.'/'.$child), 404);
        self::assertSame([], self::json($this->organization('GET', self::DEPARTMENTS.'?q='.rawurlencode('Поддержка')), 200)['data']);
        $this->admin->table('org.org_departments')->where('id', $target)->update(['deleted_at' => now()]);
        $empty = ['data' => [], 'meta' => ['next_cursor' => null, 'prev_cursor' => null, 'has_more' => false, 'limit' => 1]];
        $codec = $this->app->make(OpaqueCursorCodec::class);
        $unusedKey = static fn () => self::fail('An empty page cannot supply a sort key.');
        foreach ([$roots['meta']['next_cursor'], $next['meta']['prev_cursor']] as $cursor) {
            self::assertNotEmpty($cursor);
            $page = self::json($this->organization('GET', self::DEPARTMENTS.'?parentId=&limit=1&cursor='.rawurlencode($cursor)), 200);
            self::assertSame($empty['data'], $page['data']);
            self::assertSame($empty['meta'], $page['meta']);
        }
        foreach ([false, true] as $previous) {
            self::assertSame($empty, $codec->page([], 1, 'f13', ['', '', $previous], $unusedKey));
        }
    }

    public function test_transfer_revokes_source_membership_once_and_reverse_command_restores_it(): void
    {
        [$source, $target] = $this->departments;
        $this->assign($source);
        $reader = UuidV7::generate();
        $this->insertAccessRole($reader, 'f13_project_reader', ['projects.project.view' => []]);
        $employee = $this->insertWebSession($reader, $this->member);
        $inheritedProject = $this->bindPrivateProject($source);
        $explicitProject = $this->bindPrivateProject($source);
        $this->admin->table('projects.project_members')->insert([
            'company_id' => self::COMPANY, 'project_id' => $explicitProject, 'user_id' => $this->member, 'project_role' => 'project_member',
        ]);
        self::assertSame($inheritedProject, $this->readProject($reader, $employee, $inheritedProject)['projectId']);
        self::assertSame($explicitProject, $this->readProject($reader, $employee, $explicitProject)['projectId']);

        $preview = $this->previewTransfer($source, $target);
        self::assertSame([$inheritedProject], $preview['impact']['affectedProjectIds']);
        self::assertSame(['projects.project.view'], $preview['impact']['lostPermissions']);
        self::assertSame([$source], $this->memberDepartments());
        $body = $this->confirmTransfer($target, $preview);
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        $path = self::DEPARTMENTS.'/'.$source.'/transfer-member';
        $receipt = self::json($this->organization('POST', $path, $body, $headers), 200);
        self::assertSame($target, $receipt['departmentId']);
        self::assertGreaterThan($preview['expectedOrgEpoch'], $receipt['orgEpoch']);
        self::assertSame([$target], $this->memberDepartments());
        try {
            $this->readProject($reader, $employee, $inheritedProject);
            self::fail('The inherited project remained visible after its last department basis was removed.');
        } catch (DomainProblem $error) {
            self::assertSame(404, $error->httpStatus());
        }
        self::assertSame($explicitProject, $this->readProject($reader, $employee, $explicitProject)['projectId']);
        $events = $this->admin->table('org.org_department_member_event_sequences')->where('user_id', $this->member)->value('last_seq');
        self::assertSame(3, (int) $events);

        $replay = $this->organization('POST', $path, $body, $headers);
        self::assertSame('true', $replay->headers->get('FlexCrm-Idempotency-Replayed'));
        self::assertSame($receipt, self::json($replay, 200));
        $otherRole = UuidV7::generate();
        $this->insertAccessRole($otherRole, 'f13_other_operator', array_fill_keys(self::OPERATOR_GRANTS, []));
        $otherSession = $this->insertWebSession($otherRole, self::ACTOR);
        $scopeConflict = self::json($this->organization('POST', $path, $body, $headers, $otherRole, $otherSession, 'f13_other_operator'), 409);
        self::assertSame('org.idempotency_key_conflict', $scopeConflict['error_code']);
        self::assertArrayNotHasKey('operationId', $scopeConflict);
        self::json($this->organization('POST', $path, array_replace($body, ['memberRole' => 'deputy']), $headers), 409);
        self::assertSame($events, $this->admin->table('org.org_department_member_event_sequences')->where('user_id', $this->member)->value('last_seq'));

        $reverse = $this->previewTransfer($target, $source);
        self::json($this->organization('POST', self::DEPARTMENTS.'/'.$target.'/transfer-member', $this->confirmTransfer($source, $reverse),
            ['Idempotency-Key' => UuidV7::generate()]), 200);
        self::assertSame([$source], $this->memberDepartments());
        self::assertSame($inheritedProject, $this->readProject($reader, $employee, $inheritedProject)['projectId']);
        self::assertSame($explicitProject, $this->readProject($reader, $employee, $explicitProject)['projectId']);
        self::assertSame(5, (int) $this->admin->table('org.org_department_member_event_sequences')->where('user_id', $this->member)->value('last_seq'));
    }

    public function test_stale_tree_and_parallel_parent_deletion_abort_a_move(): void
    {
        [$source, $parent] = $this->departments;
        $child = $this->insertDepartment('Дочерний отдел', $source);
        $get = $this->organization('GET', self::DEPARTMENTS.'/'.$source);
        $detail = self::json($get, 200);
        $input = ['change' => 'move', 'departmentId' => $source, 'parentId' => $parent, 'expectedVersion' => $detail['version']];
        self::json($this->organization('POST', self::PREVIEW, array_replace($input, ['parentId' => $child])), 409);
        self::json($this->organization('POST', self::PREVIEW, array_replace($input, ['expectedVersion' => 1])), 409);
        $preview = self::json($this->organization('POST', self::PREVIEW, $input), 200);
        $body = ['parent_id' => $parent, 'previewRef' => $preview['previewRef'], 'expectedOrgEpoch' => $preview['expectedOrgEpoch']];
        $headers = ['Idempotency-Key' => UuidV7::generate(), 'If-Match' => $get->headers->get('ETag')];
        $path = self::DEPARTMENTS.'/'.$source;

        $otherWriter = $this->pdo($this->database, self::liveValue('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
        $otherWriter->beginTransaction();
        try {
            $lock = $otherWriter->prepare('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))');
            $lock->execute([CreateDepartmentAction::lockKey(self::COMPANY)]);
            self::assertTrue($lock->fetchColumn());
            self::json($this->organization('PATCH', $path, $body, $headers), 409);
            $otherWriter->prepare('UPDATE org.org_departments SET deleted_at = pg_catalog.clock_timestamp() WHERE id = ?')->execute([$parent]);
            $otherWriter->commit();
        } finally {
            if ($otherWriter->inTransaction()) {
                $otherWriter->rollBack();
            }
        }
        self::json($this->organization('PATCH', $path, $body, ['Idempotency-Key' => UuidV7::generate(), 'If-Match' => $get->headers->get('ETag')]), 409);
        self::assertNull($this->admin->table('org.org_departments')->where('id', $source)->value('parent_id'));
        self::assertSame($source, $this->admin->table('org.org_departments')->where('id', $child)->value('parent_id'));
    }

    public function test_transfer_aborts_when_employee_membership_is_locked_or_profile_is_suspended(): void
    {
        [$source, $target] = $this->departments;
        $this->assign($source);
        $preview = $this->previewTransfer($source, $target);
        $path = self::DEPARTMENTS.'/'.$source.'/transfer-member';
        $body = $this->confirmTransfer($target, $preview);
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        $writer = $this->pdo($this->database, self::liveValue('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
        $journal = $this->admin->table('org.org_rest_wire_commands');
        $receipts = $journal->count();

        $writer->beginTransaction();
        try {
            $revoke = $writer->prepare('UPDATE org.org_company_members SET deleted_at = pg_catalog.clock_timestamp() WHERE company_id = ? AND user_id = ?');
            $revoke->execute([self::COMPANY, $this->member]);
            self::assertSame(1, $revoke->rowCount());
            self::json($this->organization('POST', $path, $body, $headers), 409);
            self::assertSame([$source], $this->memberDepartments());
        } finally {
            $writer->rollBack();
        }

        $this->suspendMember();
        self::json($this->organization('POST', $path, $body, $headers), 409);
        self::assertSame([$source], $this->memberDepartments());
        self::assertSame($preview['expectedOrgEpoch'], $this->epoch());
        self::assertSame(1, (int) $this->admin->table('org.org_department_member_event_sequences')->where('user_id', $this->member)->value('last_seq'));
        self::assertSame($receipts, $journal->count());
    }

    public function test_transfer_emits_target_event_when_existing_secondary_membership_becomes_primary(): void
    {
        [$source, $target] = $this->departments;
        $this->assign($source);
        self::json($this->organization('POST', self::DEPARTMENTS.'/'.$target.'/members',
            ['user_id' => $this->member, 'is_primary' => false], ['Idempotency-Key' => UuidV7::generate()]), 201);
        $preview = $this->previewTransfer($source, $target);
        $body = $this->confirmTransfer($target, $preview);
        $headers = ['Idempotency-Key' => UuidV7::generate()];
        $path = self::DEPARTMENTS.'/'.$source.'/transfer-member';
        $receipt = self::json($this->organization('POST', $path, $body, $headers), 200);
        self::assertSame([$target], $this->memberDepartments());
        $membership = $this->admin->table('org.org_department_members')->where('department_id', $target)->where('user_id', $this->member)->first();
        self::assertSame('member', $membership->role);
        self::assertTrue($membership->is_primary);

        $stream = $this->admin->table('integration.events')->where('stream_key', 'org:department_member:'.self::COMPANY.':'.$this->member);
        $events = $stream->orderBy('stream_seq')->get();
        self::assertSame([1, 2, 3, 4], $events->pluck('stream_seq')->map(static fn ($n): int => (int) $n)->all());
        self::assertSame('org.department_member.removed', $events[2]->event_type);
        self::assertSame('org.department_member.role_changed', $events[3]->event_type);
        $payload = json_decode($events[3]->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($target, $payload['department_id']);
        self::assertSame('member', $payload['role']);
        self::assertTrue($payload['is_primary']);
        $replay = $this->organization('POST', $path, $body, $headers);
        self::assertSame('true', $replay->headers->get('FlexCrm-Idempotency-Replayed'));
        self::assertSame($receipt, self::json($replay, 200));
        self::assertSame(4, $stream->count());
    }

    public function test_department_scope_and_field_policy_apply_before_creating_a_child(): void
    {
        [$source, $other] = $this->departments;
        $role = UuidV7::generate();
        $this->admin->transaction(function () use ($role): void {
            $this->insertAccessRole($role, 'f13_department_writer', [
                'org.department.view' => ['scope' => 'department'],
                'org.department.create' => ['scope' => 'department', 'fields' => [
                    'default_mode' => 'read_write', 'fields' => ['head_user_id' => ['mode' => 'hidden']],
                ]],
            ]);
        });
        $session = $this->insertWebSession($role, self::ACTOR);
        $this->admin->table('access.acc_user_role_assignments')->where('id', $session['assignment'])
            ->update(['department_id' => $source]);
        $this->admin->table('org.org_department_members')->insert([
            'id' => UuidV7::generate(), 'company_id' => self::COMPANY, 'department_id' => $source,
            'user_id' => self::ACTOR, 'role' => 'head', 'is_primary' => false,
        ]);
        $nodes = self::json($this->organization('GET', self::DEPARTMENTS.'?parentId=', role: $role, session: $session,
            slug: 'f13_department_writer', grants: ['org.department.view', 'org.department.create']), 200);
        self::assertSame([$source], array_column($nodes['data'], 'id'));

        $request = fn (array $body): Response => $this->createAs($role, $session, $body);
        self::json($request(['name' => 'Blocked root']), 403);
        self::json($request(['name' => 'Blocked neighbor', 'parent_id' => $other]), 403);
        self::json($request(['name' => 'Blocked protected field', 'parent_id' => $source, 'head_user_id' => $this->member]), 403);
        self::assertFalse($this->admin->table('org.org_departments')->where('name', 'like', 'Blocked%')->exists());
        $created = self::json($request(['name' => 'Scoped child', 'parent_id' => $source]), 201);
        self::assertSame($source, $created['parent_id']);
        $this->admin->table('org.org_departments')->where('id', $source)->update(['deleted_at' => now()]);
        self::json($request(['name' => 'Blocked archived parent', 'parent_id' => $source]), 404);
    }

    public function test_close_reassigns_children_and_members_before_archiving_source(): void
    {
        [$source, $target] = $this->departments;
        $child = $this->insertDepartment('Subordinate team', $source);
        $this->assign($source);
        $read = $this->organization('GET', self::DEPARTMENTS.'/'.$source);
        $detail = self::json($read, 200);
        $input = ['change' => 'close', 'departmentId' => $source, 'parentId' => $target, 'expectedVersion' => $detail['version']];
        $preview = self::json($this->organization('POST', self::PREVIEW, $input), 200);
        self::assertSame(2, $preview['impact']['departmentCount']);
        self::assertSame(1, $preview['impact']['memberCount']);
        $body = [
            'status' => 'closed', 'parent_id' => $target, 'previewRef' => $preview['previewRef'],
            'expectedOrgEpoch' => $preview['expectedOrgEpoch'],
        ];
        $headers = ['Idempotency-Key' => UuidV7::generate(), 'If-Match' => $read->headers->get('ETag')];
        $path = self::DEPARTMENTS.'/'.$source;
        $closed = self::json($this->organization('PATCH', $path, $body, $headers), 200);
        self::assertSame('closed', $closed['status']);
        self::assertGreaterThan($preview['expectedOrgEpoch'], $closed['orgEpoch']);
        self::assertSame($target, $this->admin->table('org.org_departments')->where('id', $child)->value('parent_id'));
        self::assertSame([$target], $this->memberDepartments());
        self::json($this->organization('GET', $path), 404);
        $replay = $this->organization('PATCH', $path, $body, $headers);
        self::assertSame('true', $replay->headers->get('FlexCrm-Idempotency-Replayed'));
        self::assertEquals($closed, self::json($replay, 200));
    }

    public function test_close_requires_permission_to_write_the_transferred_membership_fields(): void
    {
        [$source, $target] = $this->departments;
        $this->assign($source);
        $role = UuidV7::generate();
        $grants = array_replace(array_fill_keys(self::OPERATOR_GRANTS, []), [
            'org.department.edit' => ['fields' => [
                'default_mode' => 'read_write',
                'fields' => ['member_role' => ['mode' => 'hidden'], 'is_primary' => ['mode' => 'read_only']],
            ]],
        ]);
        $this->insertAccessRole($role, 'f13_close_restricted', $grants);
        $session = $this->insertWebSession($role, self::ACTOR);
        $detail = self::json($this->organization('GET', self::DEPARTMENTS.'/'.$source), 200);
        $input = ['change' => 'close', 'departmentId' => $source, 'parentId' => $target, 'expectedVersion' => $detail['version']];

        self::json($this->organization('POST', self::PREVIEW, $input, role: $role, session: $session,
            slug: 'f13_close_restricted'), 403);
        self::assertSame([$source], $this->memberDepartments());
        self::assertNull($this->admin->table('org.org_departments')->where('id', $source)->value('deleted_at'));
    }

    public function test_close_confirmation_aborts_when_a_non_head_employee_is_suspended_after_preview(): void
    {
        [$source, $target] = $this->departments;
        $this->assign($source);
        $child = $this->insertDepartment('Subordinate team', $source);
        $path = self::DEPARTMENTS.'/'.$source;
        $get = $this->organization('GET', $path);
        $detail = self::json($get, 200);
        self::assertNull($detail['head_user_id']);
        $input = ['change' => 'close', 'departmentId' => $source, 'parentId' => $target, 'expectedVersion' => $detail['version']];
        $preview = self::json($this->organization('POST', self::PREVIEW, $input), 200);
        $this->suspendMember();
        self::assertSame($preview['expectedOrgEpoch'], $this->epoch());
        $body = [
            'status' => 'closed', 'parent_id' => $target, 'previewRef' => $preview['previewRef'],
            'expectedOrgEpoch' => $preview['expectedOrgEpoch'],
        ];
        $headers = ['Idempotency-Key' => UuidV7::generate(), 'If-Match' => $get->headers->get('FlexCrm-Write-ETag')];
        self::json($this->organization('PATCH', $path, $body, $headers), 409);
        self::assertSame($source, $this->admin->table('org.org_departments')->where('id', $child)->value('parent_id'));
        self::assertSame([$source], $this->memberDepartments());
        self::assertNull($this->admin->table('org.org_departments')->where('id', $source)->value('deleted_at'));
    }

    public function test_suspended_employee_cannot_be_added_or_appointed_department_head(): void
    {
        [$source] = $this->departments;
        $path = self::DEPARTMENTS.'/'.$source;
        $read = $this->organization('GET', $path);
        $this->suspendMember();

        self::json($this->organization('POST', $path.'/members', ['user_id' => $this->member, 'is_primary' => false],
            ['Idempotency-Key' => UuidV7::generate()]), 404);
        self::json($this->organization('PATCH', $path, ['head_user_id' => $this->member],
            ['Idempotency-Key' => UuidV7::generate(), 'If-Match' => $read->headers->get('FlexCrm-Write-ETag')]), 404);
        self::assertSame([], $this->memberDepartments());
        self::assertNull($this->admin->table('org.org_departments')->where('id', $source)->value('head_user_id'));
    }

    public function test_secondary_assignment_cannot_overwrite_an_existing_member_outside_the_filtered_page(): void
    {
        [$source] = $this->departments;
        $path = self::DEPARTMENTS.'/'.$source.'/members';
        $body = ['user_id' => $this->member, 'member_role' => 'deputy', 'is_primary' => true];
        self::json($this->organization('POST', $path, $body, ['Idempotency-Key' => UuidV7::generate()]), 201);
        $filtered = self::json($this->organization('GET', '/api/v1/org/users?departmentId='.$source.'&q=Nobody'), 200);
        self::assertSame([], $filtered['data']);

        self::json($this->organization('POST', $path, array_replace($body, ['add_only' => true, 'member_role' => 'member', 'is_primary' => false]),
            ['Idempotency-Key' => UuidV7::generate()]), 409);
        $current = $this->admin->table('org.org_department_members')->where('department_id', $source)->where('user_id', $this->member)->first();
        self::assertSame('deputy', $current->role);
        self::assertTrue($current->is_primary);
    }

    public function test_leadership_is_independent_of_the_employee_page_and_honors_field_and_acl_rules(): void
    {
        [$source] = $this->departments;
        $this->admin->table('org.org_users')->where('id', self::ACTOR)->update(['full_name' => 'A Mercury Owner']);
        self::json($this->organization('POST', self::DEPARTMENTS.'/'.$source.'/members',
            ['user_id' => self::ACTOR, 'member_role' => 'member', 'is_primary' => false], ['Idempotency-Key' => UuidV7::generate()]), 201);
        self::json($this->organization('POST', self::DEPARTMENTS.'/'.$source.'/members',
            ['user_id' => $this->member, 'member_role' => 'deputy', 'is_primary' => true], ['Idempotency-Key' => UuidV7::generate()]), 201);
        $first = self::json($this->organization('GET', '/api/v1/org/users?departmentId='.$source.'&limit=1'), 200);
        self::assertSame([self::ACTOR], array_column($first['data'], 'id'));
        self::assertNotNull($first['meta']['next_cursor']);
        $remove = $this->organization('DELETE', self::DEPARTMENTS.'/'.$source.'/members', ['user_id' => self::ACTOR],
            ['Idempotency-Key' => UuidV7::generate()]);
        self::assertSame(204, $remove->getStatusCode());
        $this->admin->table('org.org_departments')->where('id', $source)->update(['head_user_id' => self::ACTOR]);
        $filtered = self::json($this->organization('GET', '/api/v1/org/users?departmentId='.$source.'&q=Nobody&limit=1'), 200);
        self::assertSame([], $filtered['data']);
        $path = self::DEPARTMENTS.'/'.$source.'/leadership?limit=1';
        $leaders = self::json($this->organization('GET', $path), 200);
        self::assertSame(self::ACTOR, $leaders['head']['id']);
        self::assertSame([$this->member], array_column($leaders['deputies']['data'], 'id'));

        $role = UuidV7::generate();
        $this->insertAccessRole($role, 'f13_leadership_hidden', [
            'org.department.view' => ['fields' => ['default_mode' => 'read_write', 'fields' => ['head_user_id' => ['mode' => 'hidden']]]],
            'org.member.view' => [],
        ]);
        $session = $this->insertWebSession($role, self::ACTOR);
        $this->admin->table('access.acc_resource_acls')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'org_user', 'resource_id' => $this->member,
            'subject_type' => 'role', 'subject_id' => $this->operatorRole, 'access_level' => 'read', 'granted_by' => self::ACTOR,
        ]);
        $filtered = self::json($this->organization('GET', $path, role: $role, session: $session,
            slug: 'f13_leadership_hidden', grants: ['org.department.view', 'org.member.view']), 200);
        self::assertArrayNotHasKey('head', $filtered);
        self::assertSame([], $filtered['deputies']['data']);
        self::assertNull($filtered['deputies']['meta']['next_cursor']);
    }

    public function test_hidden_ancestors_are_omitted_from_tree_detail_and_replayed_receipt(): void
    {
        [$ancestor] = $this->departments;
        $root = $this->insertDepartment('Visible root', $ancestor);
        $leaf = $this->insertDepartment('Visible leaf', $root);
        $role = UuidV7::generate();
        $this->insertAccessRole($role, 'f13_tree_writer', [
            'org.department.view' => ['scope' => 'department_tree'], 'org.department.edit' => ['scope' => 'department_tree'],
        ]);
        $session = $this->insertWebSession($role, self::ACTOR);
        $this->admin->table('access.acc_user_role_assignments')->where('id', $session['assignment'])->update(['department_id' => $root]);
        $read = fn (string $url): Response => $this->organization('GET', $url, role: $role, session: $session,
            slug: 'f13_tree_writer', grants: ['org.department.view', 'org.department.edit']);
        $roots = self::json($read(self::DEPARTMENTS.'?parentId='), 200);
        self::assertSame([$root], array_column($roots['data'], 'id'));
        self::assertArrayNotHasKey('parent_id', $roots['data'][0]);
        self::assertArrayNotHasKey('path_ltree', $roots['data'][0]);
        $tree = self::json($read(self::DEPARTMENTS.'/tree'), 200);
        self::assertSame([$root, $leaf], array_column($tree['data'], 'id'));
        self::assertArrayNotHasKey('path_ltree', $tree['data'][1]);
        self::assertSame($root, $tree['data'][1]['parent_id']);
        $path = self::DEPARTMENTS.'/'.$root;
        $detail = $read($path);
        self::assertArrayNotHasKey('path_ltree', self::json($detail, 200));
        $headers = ['Idempotency-Key' => UuidV7::generate(), 'If-Match' => $detail->headers->get('FlexCrm-Write-ETag')];
        $rename = fn (): Response => $this->organization('PATCH', $path, ['name' => 'Renamed visible root'], $headers,
            role: $role, session: $session, slug: 'f13_tree_writer', grants: ['org.department.view', 'org.department.edit']);
        $receipt = self::json($rename(), 200);
        self::assertArrayNotHasKey('parent_id', $receipt);
        self::assertArrayNotHasKey('path_ltree', $receipt);
        $replay = $rename();
        self::assertSame('true', $replay->headers->get('FlexCrm-Idempotency-Replayed'));
        self::assertSame($receipt, self::json($replay, 200));
    }

    public function test_head_only_confirmation_preserves_parent_and_rejects_a_stale_employee_status(): void
    {
        [$parent] = $this->departments;
        $id = $this->insertDepartment('Head-only department', $parent);
        $path = self::DEPARTMENTS.'/'.$id;
        $get = $this->organization('GET', $path);
        $detail = self::json($get, 200);
        $input = ['change' => 'move', 'departmentId' => $id, 'headId' => $this->member, 'expectedVersion' => $detail['version']];
        $preview = self::json($this->organization('POST', self::PREVIEW, $input), 200);
        $body = ['head_user_id' => $this->member, 'previewRef' => $preview['previewRef']];
        $headers = ['Idempotency-Key' => UuidV7::generate(), 'If-Match' => $get->headers->get('FlexCrm-Write-ETag')];
        self::json($this->organization('PATCH', $path, $body, $headers), 409);
        $body['expectedOrgEpoch'] = $preview['expectedOrgEpoch'];
        $this->suspendMember();
        self::json($this->organization('PATCH', $path, $body, $headers), 409);
        $current = $this->admin->table('org.org_departments')->where('id', $id)->first();
        self::assertNull($current->head_user_id);
        self::assertSame($parent, $current->parent_id);
    }

    public function test_confirmation_transaction_uses_an_isolated_serializable_root(): void
    {
        $transactions = $this->app->make(OrgTransaction::class);
        self::assertInstanceOf(SerializableOrgTransaction::class, $transactions);
        $this->tenant(function () use ($transactions): void {
            $isolation = fn (): string => $this->app['db']->connection('tenant')->scalar('SHOW transaction_isolation', [], false);
            self::assertSame('serializable', $transactions->runSerializable($isolation));
            $transactions->run(function () use ($transactions, $isolation): void {
                self::assertSame('read committed', $isolation());
                try {
                    $transactions->runSerializable($isolation);
                    self::fail('An existing transaction accepted a serializable confirmation.');
                } catch (DomainProblem $error) {
                    self::assertSame(409, $error->httpStatus());
                }
            });
        });
    }

    public function test_org_command_store_is_account_bound_and_not_mutable(): void
    {
        $table = $this->admin->selectOne(<<<'SQL'
            SELECT relrowsecurity, relforcerowsecurity
              FROM pg_catalog.pg_class
             WHERE oid = 'org.org_rest_wire_commands'::regclass
            SQL);
        self::assertTrue($table->relrowsecurity);
        self::assertTrue($table->relforcerowsecurity);
        $runtime = $this->runtimePdo();
        self::assertTrue($runtime->query("SELECT has_table_privilege(current_user, 'org.org_rest_wire_commands','SELECT')")->fetchColumn());
        self::assertTrue($runtime->query("SELECT has_table_privilege(current_user, 'org.org_rest_wire_commands','INSERT')")->fetchColumn());
        self::assertFalse($runtime->query("SELECT has_table_privilege(current_user, 'org.org_rest_wire_commands','UPDATE')")->fetchColumn());
        self::assertFalse($runtime->query("SELECT has_table_privilege(current_user, 'org.org_rest_wire_commands','DELETE')")->fetchColumn());
        self::assertTrue($runtime->query("SELECT has_column_privilege(current_user, 'org.org_rest_wire_commands','created_at','UPDATE')")->fetchColumn());
        self::assertFalse($runtime->query("SELECT has_column_privilege(current_user, 'org.org_rest_wire_commands','response_data','UPDATE')")->fetchColumn());
        $this->assign($this->departments[0]);
        $stored = $this->admin->table('org.org_rest_wire_commands')->value('response_data');
        self::assertIsString($stored);
        self::assertStringNotContainsString('"plain_text_token"', $stored);
        self::assertSame(0, (int) $runtime->query('SELECT count(*) FROM org.org_rest_wire_commands')->fetchColumn());

        foreach (['UPDATE org.org_rest_wire_commands SET created_at=created_at', 'DELETE FROM org.org_rest_wire_commands'] as $sql) {
            $runtime->beginTransaction();
            try {
                $bind = $runtime->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true)");
                foreach (['', UuidV7::generate()] as $otherAccount) {
                    $bind->execute([$otherAccount]);
                    self::assertSame(0, (int) $runtime->query('SELECT count(*) FROM org.org_rest_wire_commands')->fetchColumn());
                }
                $bind->execute([self::ACCOUNT]);
                self::assertSame(1, (int) $runtime->query('SELECT count(*) FROM org.org_rest_wire_commands')->fetchColumn());
                $runtime->exec($sql);
                self::fail('The command journal accepted a direct mutation.');
            } catch (\PDOException $error) {
                self::assertSame('42501', (string) $error->getCode());
            } finally {
                $runtime->rollBack();
            }
        }
    }

    private function createAs(string $role, array $session, array $body): Response
    {
        return $this->organization('POST', self::DEPARTMENTS, $body, ['Idempotency-Key' => UuidV7::generate()],
            $role, $session, 'f13_department_writer', ['org.department.create', 'org.department.view']);
    }

    private function organization(
        string $method, string $url, array $body = [], array $headers = [],
        ?string $role = null, ?array $session = null, string $slug = 'f13_operator', array $grants = self::OPERATOR_GRANTS,
    ): Response {
        $role ??= $this->operatorRole;
        $session ??= $this->operatorSession;
        $request = Request::create($url, $method, server: [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], content: json_encode((object) $body, JSON_THROW_ON_ERROR));
        $request->headers->add($headers);
        $access = $this->admin->table('access.acc_epoch_fence')->where('principal_id', self::ACTOR)
            ->where('company_id', self::COMPANY)->where('principal_type', 'user')->value('access_epoch');
        $request->attributes->set(OrgAccessProof::class, new OrgAccessProof(
            self::ACCOUNT, self::COMPANY, self::ACTOR, $role, 'spa', self::ACTOR, (int) $access, 1, $this->epoch(),
            $grants, sessionEpoch: 1, roleRevision: $session['revision'], sessionKey: $session['key'],
        ));
        $selection = $this->selection($this->scopeRef([
            'activeRoleId' => $role, 'activeRoleSlug' => $slug, 'orgEpoch' => (string) $this->epoch(),
        ]));

        return $this->dispatch($request, $selection);
    }

    private function assign(string $department): void
    {
        self::json($this->organization('POST', self::DEPARTMENTS.'/'.$department.'/members',
            ['user_id' => $this->member, 'is_primary' => true], ['Idempotency-Key' => UuidV7::generate()]), 201);
    }

    private function suspendMember(): void
    {
        $writer = $this->pdo($this->database, self::liveValue('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '');
        $suspend = $writer->prepare("UPDATE org.org_users SET status = 'suspended' WHERE id = ?");
        $suspend->execute([$this->member]);
        self::assertSame(1, $suspend->rowCount());
    }

    private function previewTransfer(string $source, string $target): array
    {
        $detail = self::json($this->organization('GET', self::DEPARTMENTS.'/'.$source), 200);

        return self::json($this->organization('POST', self::PREVIEW, [
            'departmentId' => $source, 'change' => 'reassign', 'expectedVersion' => $detail['version'],
            'userId' => $this->member, 'targetDepartmentId' => $target,
        ]), 200);
    }

    private function bindPrivateProject(string $department): string
    {
        $id = UuidV7::generate();
        $this->admin->table('projects.projects')->insert([
            'id' => $id, 'company_id' => self::COMPANY, 'code' => substr($id, -12), 'title' => 'Department transfer evidence',
            'kind' => 'project', 'visibility' => 'private', 'owner_user_id' => self::ACTOR,
            'drive_id' => UuidV7::generate(), 'chat_space_id' => UuidV7::generate(), 'feed_group_id' => UuidV7::generate(),
        ]);
        $this->admin->table('projects.project_department_bindings')->insert([
            'project_id' => $id, 'company_id' => self::COMPANY,
            'dept_path' => $this->admin->table('org.org_departments')->where('id', $department)->value('path'),
        ]);

        return $id;
    }

    private function readProject(string $role, array $session, string $project): array
    {
        $access = $this->admin->table('access.acc_epoch_fence')->where('principal_id', $this->member)
            ->where('company_id', self::COMPANY)->where('principal_type', 'user')->value('access_epoch');
        $proof = new OrgAccessProof(self::ACCOUNT, self::COMPANY, $this->member, $role, 'spa', $this->member,
            (int) $access, 1, $this->epoch(), ['projects.project.view'], sessionEpoch: 1,
            roleRevision: $session['revision'], sessionKey: $session['key']);
        $request = Request::create('/_department_project_owner_fixture');
        $request->attributes->set(OrgAccessProof::class, $proof);
        $this->app->instance('request', $request);
        $selection = $this->selection($this->scopeRef([
            'actorId' => $this->member, 'activeRoleId' => $role, 'activeRoleSlug' => 'f13_project_reader', 'orgEpoch' => (string) $this->epoch(),
        ]));

        return $this->app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:http'),
            fn (): array => $this->app->make(AuthorizedProjectRead::class)->execute($project));
    }

    private function confirmTransfer(string $target, array $preview): array
    {
        return [
            'targetDepartmentId' => $target, 'userId' => $this->member, 'memberRole' => 'member', 'isPrimary' => true,
            'previewRef' => $preview['previewRef'], 'expectedOrgEpoch' => $preview['expectedOrgEpoch'],
        ];
    }

    private function memberDepartments(): array
    {
        return $this->admin->table('org.org_department_members')->where('user_id', $this->member)->orderBy('department_id')->pluck('department_id')->all();
    }

    private function insertDepartment(string $name, string $parent): string
    {
        $id = UuidV7::generate();
        $label = OrgIdentifier::departmentLabel($id);
        $path = $this->admin->table('org.org_departments')->where('id', $parent)->value('path');
        $this->admin->table('org.org_departments')->insert([
            'id' => $id, 'company_id' => self::COMPANY, 'name' => $name, 'parent_id' => $parent,
            'label' => $label, 'path' => $path.'.'.$label,
        ]);

        return $id;
    }
}
