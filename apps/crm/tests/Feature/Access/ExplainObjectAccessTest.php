<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Access;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\DynamicPermissionRegistrar;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once dirname(__DIR__).'/AccessControl/RoleAntiEscalationGuardTest.php';

#[Group('pg19-live')]
final class ExplainObjectAccessTest extends AccessHttpPostgresTestCase
{
    private const string ASSIGNMENTS = '/api/v1/access/assignments';
    private const string EXPLAIN = '/api/v1/access/explain';
    private string $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $canonical = new JcsCanonicalizer();
        $pair = sodium_crypto_sign_keypair();
        $payload = [
            'schema_version' => 2, 'key_id' => 'f14-fixture', 'account_id' => self::ACCOUNT, 'policy_epoch' => 1,
            'billing_state' => 'active', 'base_plan' => ['purchased_seats' => 10], 'features' => ['org.holding_mode' => true, 'projects.core.enabled' => true],
            'limits' => ['org.departments.max' => (int) $this->departmentQuota()],
            'expires_at' => gmdate('c', time() + 300), 'stale_until' => gmdate('c', time() + 600),
        ];
        $signature = sodium_crypto_sign_detached(SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$canonical->canonicalizeValue($payload),
            sodium_crypto_sign_secretkey($pair));
        $payload['signature_ed25519'] = sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->app->instance(TariffGatePort::class, new SignedTariffGate(['f14-fixture' => sodium_crypto_sign_publickey($pair)],
            function (string $account) use ($canonical, $payload): string {
                self::assertSame(self::ACCOUNT, $account);
                self::assertSame(0, $this->app['db']->connection('tenant')->transactionLevel());

                return $canonical->canonicalizeValue($payload);
            }));
        sodium_memzero($pair);
        $this->app->instance(SignedTariffGate::class, $this->app->make(TariffGatePort::class));
        $this->admin->transaction(function (): void {
            $this->app->make(DynamicPermissionRegistrar::class)->register($this->admin, self::ACCOUNT,
                ['access.audit.explain', 'access.assignments.manage', 'access.roles.view', 'org.member.view', 'org.department.view', 'org.company.view']);
        });
        foreach (['access.audit.explain', 'access.assignments.manage', 'access.roles.view'] as $key) {
            $this->putGrant(self::ROLE, $key);
        }
        $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->update(['account_id' => self::ACCOUNT, 'field_policy_json' => '{"default_mode":"read_write"}']);
        $revision = $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision');
        $this->admin->table('access.acc_active_role_sessions')->where('active_role_id', self::ROLE)->update(['bound_role_revision' => $revision]);
        $this->reader = UuidV7::generate();
        $this->insertAccessRole($this->reader, 'reader', ['org.department.view' => ['fields' => [
            'default_mode' => 'read_only', 'explicit_deny' => ['amount'],
        ]]]);
        self::assertContains('access.assignments.manage', $this->app->make(\FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog::class)->keysFor('access.assignment.manage'));
        $this->controlPlane(static fn (): never => throw new \LogicException('Unplanned identity lookup.'));
    }

    protected function accessRequest(string $method, string $path, array $input = [], array $headers = [],
        array $extraPermissions = [], ?string $raw = null,
    ): \Symfony\Component\HttpFoundation\Response {
        // Each kernel dispatch must resolve a fresh controller with the current request-scoped AzGuard adapter.
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }

        return parent::accessRequest($method, $path, $input, $headers, $extraPermissions, $raw);
    }

    public function test_legacy_router_still_explains_and_mutates_without_a_precondition(): void
    {
        $path = self::EXPLAIN.'?capability=org.member.view&resource_type=org_user&resource_id='.$this->member;
        self::assertTrue(self::json($this->accessRequest('GET', $path), 200)['allowed']);
        self::assertTrue(self::json($this->accessRequest('GET', self::EXPLAIN.'?capability=org.member.view'), 200)['allowed']);
        self::assertSame('tariff_feature_disabled', self::json($this->accessRequest('GET', self::EXPLAIN.'?capability=ai.agent.view'), 200)['deny_reason']);
        self::assertContains(self::ROLE, array_column(self::json($this->accessRequest('GET', '/api/v1/access/roles'), 200)['data'], 'id'));
        $effective = self::json($this->accessRequest('GET', '/api/v1/access/effective-permissions'), 200);
        self::assertArrayHasKey('org.member.view', $effective['permissions']);
        $grant = self::json($this->accessRequest('POST', self::ASSIGNMENTS, [
            'role_id' => $this->reader, 'user_id' => $this->member,
        ]), 201);
        $revoke = $this->accessRequest('DELETE', self::ASSIGNMENTS.'?assignment_id='.$grant['assignment_id']);
        self::assertSame(204, $revoke->getStatusCode(), $revoke->getContent());
    }

    private function decision(
        string $field = 'name', ?string $subject = null, ?string $object = null, int $status = 200, ?string $role = null,
    ): array {
        $path = self::EXPLAIN.'?'.http_build_query([
            'subject_id' => $subject ?? $this->member, 'role_id' => $role ?? $this->reader, 'capability' => 'org.department.view',
            'field' => $field, 'resource_type' => 'org_department', 'resource_id' => $object ?? $this->departments[0],
        ]);
        $response = $this->accessRequest('GET', $path);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control', ''), $response->getContent());

        return self::json($response, $status);
    }

    private function preview(string $change, ?string $user = null, ?string $role = null, int $status = 200): array
    {
        $response = $this->accessRequest('POST', self::ASSIGNMENTS.'/preview', [
            'userId' => $user ?? $this->member, 'roleId' => $role ?? $this->reader, 'change' => $change, 'scope' => 'company',
        ]);
        $result = self::json($response, $status);
        if ($status === 200) {
            self::assertSame($result['ifMatch'], $response->headers->get('ETag'));
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control', ''), $response->getContent());
        }

        return $result;
    }

    public function test_preview_grant_field_acl_and_replay_after_lost_response(): void
    {
        self::assertFalse($this->decision()['allowed']);
        $preview = $this->preview('grant');
        $headers = ['If-Match' => $preview['ifMatch'], 'Idempotency-Key' => UuidV7::generate()];
        $input = ['user_id' => $this->member, 'role_id' => $this->reader];
        $receipt = self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input, $headers), 201);
        $replay = $this->accessRequest('POST', self::ASSIGNMENTS, $input, $headers);
        self::assertSame('true', $replay->headers->get('FlexCrm-Idempotency-Replayed'), $replay->getContent());
        self::assertEquals($receipt, self::json($replay, 201));
        self::assertTrue($this->decision()['allowed']);
        $hidden = $this->decision('amount');
        self::assertSame('fls_denied', $hidden['deny_reason']);
        self::assertStringNotContainsString('amount', json_encode($hidden, JSON_THROW_ON_ERROR));
        $revoke = $this->preview('revoke');
        self::assertSame($receipt['assignment_id'], $revoke['assignmentId']);
        $headers['If-Match'] = $revoke['ifMatch'];
        self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input, $headers), 409);
        $url = self::ASSIGNMENTS.'?assignment_id='.$revoke['assignmentId'];
        $headers['Idempotency-Key'] = UuidV7::generate();
        $this->admin->table('access.acc_user_role_assignments')->where('id', $revoke['assignmentId'])
            ->update(['updated_at' => $this->admin->raw('pg_catalog.clock_timestamp()')]);
        self::json($this->accessRequest('DELETE', $url, headers: $headers), 412);
        $headers['If-Match'] = $this->preview('revoke')['ifMatch'];
        self::assertSame(204, $this->accessRequest('DELETE', $url, headers: $headers)->getStatusCode());
        $replayed = $this->accessRequest('DELETE', $url, headers: $headers);
        self::assertSame(204, $replayed->getStatusCode());
        self::assertSame('true', $replayed->headers->get('FlexCrm-Idempotency-Replayed'));
        self::assertFalse($this->decision()['allowed']);
        $epochs = $this->admin->table('access.acc_subject_epochs')->where('actor_id', $this->member)->sole();
        self::assertSame(3, (int) $epochs->rev_epoch);
        self::assertSame(3, (int) $epochs->role_epoch);
        self::assertEqualsCanonicalizing(['access.assignment.granted', 'access.assignment.revoked'],
            $this->admin->table('integration.events')->where('event_type', 'like', 'access.assignment.%')->pluck('event_type')->all());
    }

    public function test_anna_cannot_recover_hidden_margin_by_subtracting_totals_after_switching_roles(): void
    {
        $manager = UuidV7::generate();
        $this->insertAccessRole($manager, 'sales_manager', ['org.department.view' => ['fields' => ['default_mode' => 'read_only']]]);
        foreach ([$manager, $this->reader] as $role) {
            self::json($this->accessRequest('POST', self::ASSIGNMENTS, ['user_id' => $this->member, 'role_id' => $role]), 201);
        }
        // The fixture projects two rows and their aggregate only when Access allows every contributing amount.
        $project = function (string $role, int $private): array {
            $rows = [];
            $amounts = [];
            foreach ([120, $private] as $index => $amount) {
                $id = $this->departments[$index];
                $rows[$index] = ['name' => 'row-'.$index];
                if ($this->decision('amount', object: $id, role: $role)['allowed']) {
                    $rows[$index]['amount'] = $amount;
                    $amounts[] = $amount;
                }
            }

            return count($amounts) === count($rows)
                ? ['rows' => $rows, 'total' => array_sum($amounts)]
                : ['rows' => $rows];
        };
        self::assertSame(891, $project($manager, 771)['total']);
        $restricted = $project($this->reader, 771);
        self::assertSame(['rows' => [['name' => 'row-0'], ['name' => 'row-1']]], $restricted);
        self::assertSame($restricted, $project($this->reader, 1999));
        self::assertSame(2119, $project($manager, 1999)['total']);
    }

    public static function projectionCases(): iterable
    {
        yield 'Анна, продажи' => ['pipeline', 'personnel_file'];
        yield 'Анна, исполнитель' => ['task', 'margin'];
        yield 'Борис, исполнитель' => ['assigned_task', 'project_history'];
        yield 'Вера, помощник' => ['comment', 'replace_revision'];
        yield 'Илья, склад' => ['reserve', 'change_price'];
        yield 'Елена, кадровик' => ['prepare_copy', 'sign_for_manager'];
        yield 'Алексей, модератор' => ['invite', 'file_history'];
    }

    /** Exercise domain projections against live decisions, without registering future domain permissions. */
    #[DataProvider('projectionCases')]
    public function test_subject_projection_discards_hidden_fields_and_late_delivery(string $allowed, string $denied): void
    {
        $this->admin->table('access.acc_role_permissions')->where('role_id', $this->reader)->update([
            'field_policy_json' => json_encode(['default_mode' => 'hidden', 'fields' => [
                $allowed => ['mode' => 'read_only'], 'id' => ['mode' => 'read_only'],
            ]], JSON_THROW_ON_ERROR),
        ]);
        $receipt = self::json($this->accessRequest('POST', self::ASSIGNMENTS, [
            'role_id' => $this->reader, 'user_id' => $this->member,
        ]), 201);
        $epoch = 0;
        $projection = [];
        $consume = function (int $eventEpoch) use (&$epoch, &$projection, $allowed, $denied): void {
            if ($eventEpoch <= $epoch) {
                return;
            }
            $epoch = $eventEpoch;
            $projection = [];
            if (!$this->decision($allowed)['allowed']) {
                return;
            }
            $projection = ['search' => [$allowed], 'event' => $allowed, 'url' => '/fixture/'.$allowed,
                'count' => 1, 'preview' => $allowed, 'cache' => [$allowed]];
            if ($this->decision($denied)['allowed']) {
                $projection['detail'] = [$denied => 771, 'total' => 900];
            }
        };
        $consume($receipt['access_epoch']);
        self::assertSame([$allowed], $projection['cache']);
        self::assertArrayNotHasKey('detail', $projection);
        self::assertStringNotContainsString($denied, json_encode($projection, JSON_THROW_ON_ERROR));
        self::assertFalse($this->decision('total')['allowed']);
        $revoke = $this->preview('revoke');
        self::assertSame(204, $this->accessRequest('DELETE', self::ASSIGNMENTS.'?assignment_id='.$receipt['assignment_id'],
            headers: ['If-Match' => $revoke['ifMatch']])->getStatusCode());
        $event = $this->admin->table('integration.events')->where('event_type', 'access.assignment.revoked')->sole();
        self::assertGreaterThan($receipt['access_epoch'], $event->revision);
        $consume($event->revision);
        $consume($receipt['access_epoch']);
        self::assertSame([], $projection);
        self::assertFalse($this->decision($allowed)['allowed']);
    }

    public function test_removing_one_grant_preserves_only_the_independent_live_assignment(): void
    {
        $input = ['role_id' => $this->reader, 'user_id' => $this->member];
        $company = self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input), 201);
        $before = $this->preview('revoke');
        $department = self::json($this->accessRequest('POST', self::ASSIGNMENTS,
            $input + ['department_id' => $this->departments[0]]), 201);
        $url = self::ASSIGNMENTS.'?assignment_id='.$company['assignment_id'];
        self::json($this->accessRequest('DELETE', $url, headers: ['If-Match' => $before['ifMatch']]), 412);
        $now = $this->preview('revoke');
        self::assertSame(['assignment'], $now['remaining']);
        self::assertSame(204, $this->accessRequest('DELETE', $url, headers: ['If-Match' => $now['ifMatch']])->getStatusCode());
        self::assertTrue($this->decision()['allowed']);
        $events = $this->admin->table('integration.events')->where('event_type', 'like', 'access.assignment.%')->orderBy('revision')->get();
        self::assertSame([1, 2, 1], $events->pluck('stream_seq')->all());
        foreach ($events as $event) {
            self::assertStringStartsWith('ordered-v2:', $event->stream_key);
            self::assertEqualsCanonicalizing(['ai', 'files', 'comms', 'events_audit'], $this->admin->table('integration.deliveries')
                ->where('event_id', $event->event_id)->pluck('consumer_name')->all());
        }
        self::assertSame(204, $this->accessRequest('DELETE', self::ASSIGNMENTS.'?assignment_id='.$department['assignment_id'])->getStatusCode());
        self::assertFalse($this->decision()['allowed']);
    }

    public function test_view_alias_preserves_existing_singular_grants(): void
    {
        $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)->where('permission_key', 'access.roles.view')
            ->update(['permission_key' => 'access.role.view', 'entity_key' => 'role']);
        $revision = $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision');
        $this->admin->table('access.acc_active_role_sessions')->where('active_role_id', self::ROLE)->update(['bound_role_revision' => $revision]);
        self::assertContains(self::ROLE, array_column(self::json($this->accessRequest('GET', '/api/v1/access/roles'), 200)['data'], 'id'));
    }

    private function administrators(string $reserve): string
    {
        $role = UuidV7::generate();
        $this->admin->table('access.acc_roles')->insert([
            'id' => $role, 'account_id' => self::ACCOUNT, 'code' => 'company_admin', 'name' => 'Admin',
            'is_system' => true, 'scope_ceiling' => 'company', 'hierarchy_rank' => 100,
        ]);
        foreach ([$this->member, $reserve] as $user) {
            $this->admin->table('access.acc_user_role_assignments')->insert([
                'id' => UuidV7::generate(), 'principal_type' => 'user', 'principal_id' => $user,
                'role_id' => $role, 'company_id' => self::COMPANY,
            ]);
        }

        return $role;
    }

    public function test_two_concurrent_admin_revocations_share_a_company_fence(): void
    {
        $role = $this->administrators(self::ACTOR);
        $first = $this->preview('revoke', $this->member, $role);
        $second = $this->preview('revoke', self::ACTOR, $role);
        $revoke = fn (array $change) => $this->accessRequest('DELETE', self::ASSIGNMENTS.'?assignment_id='.$change['assignmentId'],
            headers: ['If-Match' => $change['ifMatch']]);
        $peer = (new \Illuminate\Database\Connectors\PostgresConnector())->connect($this->admin->getConfig());
        $peer->beginTransaction();
        try {
            $lock = $peer->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6201))');
            $lock->execute(['acc:owner_lockout:'.self::COMPANY]);
            self::assertTrue($lock->fetchColumn());
            self::json($revoke($second), 409);
        } finally {
            $peer->rollBack();
        }
        $result = $revoke($first);
        self::assertSame(204, $result->getStatusCode(), $result->getContent());
        $this->accessProblem($revoke($second), 403, 'lockout_prevented_last_company_owner');
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'access.assignment.revoked')->count());
        self::assertSame(1, $this->admin->table('access.acc_user_role_assignments')->where('role_id', $role)->whereNull('revoked_at')->count());
    }

    public function test_acl_visibility_membership_and_missing_subject_do_not_disclose_identifiers(): void
    {
        $this->decision(subject: $this->foreignUser, status: 404);
        $this->decision(object: UuidV7::generate(), status: 404);
        $preview = $this->preview('grant');
        $this->admin->table('access.acc_resource_acls')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'org_user', 'resource_id' => $this->member,
            'subject_type' => 'user', 'subject_id' => $this->member, 'access_level' => 'read', 'granted_by' => self::ACTOR,
        ]);
        $denied = $this->decision(status: 404);
        self::assertStringNotContainsString($this->member, json_encode($denied, JSON_THROW_ON_ERROR));
        $this->preview('grant', status: 404);
        self::json($this->accessRequest('POST', self::ASSIGNMENTS, ['user_id' => $this->member, 'role_id' => $this->reader],
            ['If-Match' => $preview['ifMatch']]), 404);
        self::assertFalse($this->admin->table('integration.events')->where('event_type', 'access.assignment.granted')->exists());
    }

    public function test_hidden_subject_prevents_receipt_replay_and_unversioned_mutations(): void
    {
        $preview = $this->preview('grant');
        $headers = ['If-Match' => $preview['ifMatch'], 'Idempotency-Key' => UuidV7::generate()];
        $input = ['user_id' => $this->member, 'role_id' => $this->reader];
        $receipt = self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input, $headers), 201);
        $url = self::ASSIGNMENTS.'?assignment_id='.$receipt['assignment_id'];
        $this->admin->table('access.acc_resource_acls')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'org_user', 'resource_id' => $this->member,
            'subject_type' => 'user', 'subject_id' => $this->member, 'access_level' => 'read', 'granted_by' => self::ACTOR,
        ]);
        $this->preview('revoke', status: 404);
        $replay = $this->accessRequest('POST', self::ASSIGNMENTS, $input, $headers);
        $legacy = $this->accessRequest('POST', self::ASSIGNMENTS, $input + ['department_id' => $this->departments[0]]);
        $revoke = $this->accessRequest('DELETE', $url);
        self::assertSame([404, 404, 404], [$replay->getStatusCode(), $legacy->getStatusCode(), $revoke->getStatusCode()]);
        foreach ([$replay, $legacy, $revoke] as $denial) {
            self::assertStringNotContainsString($receipt['assignment_id'], $denial->getContent());
            self::assertStringNotContainsString($this->member, $denial->getContent());
            self::assertStringNotContainsString('access_epoch', $denial->getContent());
        }
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'like', 'access.assignment.%')->count());
        self::assertNull($this->admin->table('access.acc_user_role_assignments')->where('id', $receipt['assignment_id'])->value('revoked_at'));
    }

    public function test_hidden_assignment_identity_denies_preview_confirmation_and_replay(): void
    {
        $preview = $this->preview('grant');
        $headers = ['If-Match' => $preview['ifMatch'], 'Idempotency-Key' => UuidV7::generate()];
        $input = ['user_id' => $this->member, 'role_id' => $this->reader];
        $receipt = self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input, $headers), 201);
        $url = self::ASSIGNMENTS.'?assignment_id='.$receipt['assignment_id'];
        $this->admin->table('access.acc_role_permissions')->where('role_id', self::ROLE)
            ->where('permission_key', 'access.assignments.manage')
            ->update(['field_policy_json' => '{"default_mode":"read_write","explicit_deny":["principal_id"]}']);
        $revision = $this->admin->table('access.acc_roles')->where('id', self::ROLE)->value('role_revision');
        $this->admin->table('access.acc_active_role_sessions')->where('active_role_id', self::ROLE)->update(['bound_role_revision' => $revision]);
        $this->preview('revoke', status: 403);
        $replay = $this->accessRequest('POST', self::ASSIGNMENTS, $input, $headers);
        $legacy = $this->accessRequest('POST', self::ASSIGNMENTS, $input + ['department_id' => $this->departments[0]]);
        $revoke = $this->accessRequest('DELETE', $url);
        self::assertSame([403, 403, 403], [$replay->getStatusCode(), $legacy->getStatusCode(), $revoke->getStatusCode()]);
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'like', 'access.assignment.%')->count());
        self::assertNull($this->admin->table('access.acc_user_role_assignments')->where('id', $receipt['assignment_id'])->value('revoked_at'));
    }

    public function test_uncommitted_freeze_of_reserve_admin_is_busy_then_last_effective_admin_is_protected(): void
    {
        $reserve = UuidV7::generate();
        $this->admin->table('org.org_users')->insert(['id' => $reserve, 'full_name' => 'Seat reserve', 'email' => 'reserve@example.test']);
        $this->admin->table('org.org_company_members')->insert(['company_id' => self::COMPANY, 'user_id' => $reserve]);
        $role = $this->administrators($reserve);
        $preview = $this->preview('revoke', $this->member, $role);
        $url = self::ASSIGNMENTS.'?assignment_id='.$preview['assignmentId'];
        $revoke = fn () => $this->accessRequest('DELETE', $url, headers: ['If-Match' => $preview['ifMatch']]);
        $peer = (new \Illuminate\Database\Connectors\PostgresConnector())->connect(array_replace(
            $this->admin->getConfig(), ['username' => 'crm_core_worker', 'password' => getenv('FLEXCRM_DB_PASSWORD_CRM_CORE_WORKER')],
        ));
        $peer->beginTransaction();
        try {
            $lock = $peer->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6101))');
            $lock->execute(['org:member-removal:'.self::ACCOUNT]);
            self::assertTrue($lock->fetchColumn());
            self::json($revoke(), 409);
        } finally {
            $peer->rollBack();
        }
        $peer->beginTransaction();
        try {
            $peer->prepare("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_mode', 'holding_all', true)")
                ->execute([self::ACCOUNT]);
            $lock = $peer->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))');
            $lock->execute(['org:member-removal:'.self::ACCOUNT]);
            self::assertTrue($lock->fetchColumn());
            $freeze = $peer->prepare("UPDATE org.org_users SET seat_state = 'frozen_over_quota', seat_frozen_at = clock_timestamp(),
                revocation_epoch = revocation_epoch + 1 WHERE id = ?");
            $freeze->execute([$reserve]);
            self::assertSame(1, $freeze->rowCount());
            self::json($revoke(), 409);
            $peer->commit();
        } finally {
            if ($peer->inTransaction()) {
                $peer->rollBack();
            }
        }
        $this->accessProblem($revoke(), 403, 'lockout_prevented_last_company_owner');
        self::assertFalse($this->admin->table('integration.events')->where('event_type', 'access.assignment.revoked')->exists());
        self::assertNull($this->admin->table('access.acc_user_role_assignments')->where('id', $preview['assignmentId'])->value('revoked_at'));
    }

    public function test_diagnostic_uses_the_assignment_selected_by_role_switch_then_reselects_after_revocation(): void
    {
        $this->admin->table('access.acc_role_permissions')->where('role_id', $this->reader)->update(['data_scope' => 'department']);
        $input = ['user_id' => $this->member, 'role_id' => $this->reader];
        self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input + ['department_id' => $this->departments[1]]), 201);
        $first = self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input + [
            'department_id' => $this->departments[0], 'is_default' => true,
        ]), 201);
        self::assertTrue($this->decision()['allowed']);
        self::assertFalse($this->decision(object: $this->departments[1])['allowed']);
        $revoke = $this->accessRequest('DELETE', self::ASSIGNMENTS.'?assignment_id='.$first['assignment_id']);
        self::assertSame(204, $revoke->getStatusCode(), $revoke->getContent());
        self::assertFalse($this->decision()['allowed']);
        self::assertTrue($this->decision(object: $this->departments[1])['allowed']);
    }

    public function test_inherited_shares_change_the_precondition_but_hidden_objects_are_not_projected(): void
    {
        $department = $this->departments[0];
        $group = UuidV7::generate();
        $this->admin->table('org.org_department_members')->insert([
            'id' => UuidV7::generate(), 'department_id' => $department, 'company_id' => self::COMPANY,
            'user_id' => $this->member, 'role' => 'member', 'is_primary' => true,
        ]);
        $this->admin->table('access.acc_node_ancestors')->insert([
            'company_id' => self::COMPANY, 'resource_type' => 'group_membership', 'ancestor_id' => $group,
            'descendant_id' => $this->member, 'depth' => 1,
        ]);
        $path = $this->admin->table('org.org_departments')->where('id', $department)->value('path');
        $shares = $this->admin->table('access.acc_entity_shares');
        $add = fn (string $kind, string $key, string $object) => $shares->insert([
            'account_id' => self::ACCOUNT, 'company_id' => self::COMPANY, 'resource_ref' => 'org_department:'.$object,
            'grantee_kind' => $kind, 'grantee_id' => $key, 'permission_keys' => '{org.department.view}', 'created_by' => self::ACTOR,
        ]);
        $add('user', $this->member, UuidV7::generate());
        $preview = $this->preview('grant');
        self::assertSame([], $preview['remaining']);
        $add('dept_subtree', $path, $department);
        $input = ['user_id' => $this->member, 'role_id' => $this->reader];
        self::json($this->accessRequest('POST', self::ASSIGNMENTS, $input, ['If-Match' => $preview['ifMatch']]), 412);
        self::assertSame(['share'], $this->preview('grant')['remaining']);
        $shares->where('grantee_kind', 'dept_subtree')->delete();
        $add('project_group', $group, $department);
        self::assertSame(['share'], $this->preview('grant')['remaining']);
        self::assertFalse($this->admin->table('integration.events')->where('event_type', 'access.assignment.granted')->exists());
    }
}
