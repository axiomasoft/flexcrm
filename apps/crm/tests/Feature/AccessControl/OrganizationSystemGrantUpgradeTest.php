<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use App\Tenancy\SpaAssertionHttpAdmission;
use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Runtime\Tenancy\TenantBindingAdapter;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgScopeResourceMatcher;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use FlexCrm\Modules\Access\Infrastructure\Seeders\OrganizationSystemGrantUpgradeSeeder;
use FlexCrm\Modules\Access\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantAccessInitialSeeder;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Exceptions\Verification\BindingMismatch;

require_once __DIR__.'/AzGuardRealSpiPipelineTest.php';
require_once dirname(__DIR__, 5).'/modules/central/Provisioning/src/Infrastructure/TenantAccessInitialSeeder.php';

#[Group('pg-integration')]
final class OrganizationSystemGrantUpgradeTest extends AccessPipelinePostgresCase
{
    private const string SOURCE = '56f3dc362fbf395b';
    private const array KEYS = [
        'org.department.view', 'org.member.view', 'org.department.create', 'org.department.edit', 'org.department.delete',
    ];

    private const string ROLE_VIEW = '2fbec8cfd25b378d';
    private const array MEMBER_FIELDS = [
        'org.member.invite' => [
            'read_write' => ['delivery_email', 'target_role_id', 'department_id', 'expires_in_seconds', 'reason'],
            'read_only' => ['id', 'company_id', 'status', 'expires_at', 'etag', 'delivery_status', 'operationId', 'accepted_by_identity_id'],
        ],
        'org.member.edit' => [
            'read_write' => ['user_id'],
            'read_only' => ['previewRef', 'membershipETag', 'companyId', 'currentVersion', 'canRemove', 'reasons', 'impact',
                'impact.roleCount', 'impact.departmentCount', 'impact.headCount', 'roles'],
        ],
    ];

    private Connection $maintenance;
    private CompiledPermissionCatalog $catalog;

    private ?string $keyDirectory = null;

    protected function tearDown(): void
    {
        try {
            if ($this->keyDirectory !== null) {
                unlink($this->keyDirectory.'/verification.json');
                rmdir($this->keyDirectory);
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function setUp(): void
    {
        $this->startPostgres();
        $this->admin->statement('GRANT CONNECT ON DATABASE "'.$this->database.'" TO crm_core_maintenance');
        $this->app['config']->set('database.connections.tenant_direct', array_replace(
            $this->app['config']->get('database.connections.tenant_direct'), [
                'host' => $this->host, 'port' => $this->port, 'database' => $this->database, 'sslmode' => 'prefer',
                'username' => 'crm_core_maintenance', 'password' => self::liveValue('FLEXCRM_DB_PASSWORD_CRM_CORE_MAINTENANCE'),
            ],
        ));
        $this->maintenance = $this->app['db']->connection('tenant_direct');
        $this->catalog = CompiledPermissionCatalog::fromArray(json_decode(
            file_get_contents(dirname(__DIR__, 5).'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR,
        ));
        $this->app->instance(CompiledPermissionCatalog::class, $this->catalog);
        $this->app->instance(VerticalRegistry::class, new CompiledVerticalRegistry());
        $canonical = new JcsCanonicalizer();
        $pair = sodium_crypto_sign_keypair();
        $payload = [
            'schema_version' => 2, 'key_id' => 'department', 'account_id' => self::ACCOUNT, 'policy_epoch' => 1,
            'billing_state' => 'active', 'base_plan' => ['purchased_seats' => 10], 'features' => ['org.holding_mode' => true],
            'limits' => ['org.departments.max' => 10],
            'expires_at' => gmdate('c', time() + 300), 'stale_until' => gmdate('c', time() + 600),
        ];
        $signature = sodium_crypto_sign_detached(SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$canonical->canonicalizeValue($payload),
            sodium_crypto_sign_secretkey($pair));
        $payload['signature_ed25519'] = sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->app->instance(SignedTariffGate::class, new SignedTariffGate(['department' => sodium_crypto_sign_publickey($pair)],
            static function (string $account) use ($canonical, $payload): string {
                self::assertSame(self::ACCOUNT, $account);

                return $canonical->canonicalizeValue($payload);
            }));
        sodium_memzero($pair);
    }

    public function test_original_account_receives_both_stages_in_one_epoch(): void
    {
        $this->assertUpgrade(self::SOURCE, ['company_owner' => 7, 'company_admin' => 7, 'department_head' => 2]);
    }

    public function test_department_account_receives_only_member_grants(): void
    {
        $this->assertUpgrade('d0168c77ec16855d', ['company_owner' => 2, 'company_admin' => 2]);
    }

    public function test_role_view_account_receives_only_member_grants(): void
    {
        $this->assertUpgrade(self::ROLE_VIEW, ['company_owner' => 2, 'company_admin' => 2]);
    }

    public function test_already_upgraded_release_catalogs_advance_only_the_policy_epoch(): void
    {
        $this->seedAccount();
        self::assertSame('0092628bcb15cad5d56d5752083a58660f4895909801a7df264337a2d6544559', $this->catalog->catalogSha256);
        $owner = $this->roleId('company_owner');
        $admin = $this->roleId('company_admin');
        // Construct a historical fixture through the existing guarded seed context.
        $this->withSeedContext(function () use ($owner, $admin): void {
            $grants = $this->maintenance->table('access.acc_role_permissions');
            self::assertSame(1, (clone $grants)->where('role_id', $owner)
                ->where('permission_key', 'org.member.invite')->delete());
            self::assertSame(1, (clone $grants)->where('role_id', $admin)
                ->where('permission_key', 'org.department.view')->update(['effect' => 'deny']));
            // The new inspector preset must not expand an existing, narrower Files policy.
            $custom = '{"default_mode":"hidden","fields":{"name":{"mode":"read_write"}}}';
            self::assertSame(1, (clone $grants)->where('role_id', $owner)
                ->where('permission_key', 'files.objects.write')
                ->update(['field_policy_json' => $custom, 'fls_overrides' => $custom]));
        });
        $epoch = $this->admin->table('access.acc_account_epochs')->where('account_id', self::ACCOUNT);
        $policy = 1;
        foreach ([
            '86b034049644c3e8', // Last Organization member grant release.
            '48a0a3fa7de80047', // F2.2.
            '951a824c56000a02', // F2.5.
            'c883641fd155ead7', // F2.3.
            '4fc403b0d53c9811', // F2.4.
            'c3920f41d42dc684', // F3.1.
            'ab098e0a575d2369', // F3.2.
            'faf96ebf2e733aad', // F3.3.
            'c91884292802faa5', // F3.4.
            'ce8a6dde48f7b3ab', // F4.1.
        ] as $source) {
            $epoch->update(['catalog_hash' => $source]);
            $before = $this->snapshot();
            $this->upgrade();
            $this->assertEpoch(++$policy, $this->catalog->epochTag);
            $after = $this->snapshot();
            self::assertNotSame($before['acc_account_epochs'], $after['acc_account_epochs']);
            unset($before['acc_account_epochs'], $after['acc_account_epochs']);
            self::assertSame($before, $after);
            $again = $this->snapshot();
            $this->upgrade();
            self::assertSame($again, $this->snapshot());
        }
        $epoch->update(['catalog_hash' => 'c883641fd155ead8']);
        $this->rejectUpgrade('Unapproved Department upgrade source catalog');
        $this->assertEpoch($policy, 'c883641fd155ead8');
    }

    public function test_document_catalog_cannot_roll_back_to_the_inspector_release(): void
    {
        $seeder = $this->app->make(OrganizationSystemGrantUpgradeSeeder::class);
        $select = new \ReflectionMethod($seeder, 'upgradeKeys');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unapproved Department upgrade source catalog.');
        $select->invoke($seeder, $this->catalog->epochTag, 'ab098e0a575d2369aaddc07b566f664bc4352d09731347d7530f4ff7443287c3');
    }

    /** @param array<string, int> $increments */
    private function assertUpgrade(string $source, array $increments): void
    {
        $this->seedAccount(legacy: true);
        $this->admin->table('access.acc_account_epochs')->where('account_id', self::ACCOUNT)
            ->update(['catalog_hash' => $source]);
        $this->assertRoleChanges($increments);
        $this->assertEpoch(2, $this->catalog->epochTag);
        $this->assertMemberGrants();
        $after = $this->snapshot();
        $this->upgrade();
        self::assertSame($after, $this->snapshot());
    }

    private function assertMemberGrants(): void
    {
        $rows = $this->admin->table('access.acc_role_permissions')->whereIn('permission_key', array_keys(self::MEMBER_FIELDS))->get();
        self::assertCount(4, $rows);
        foreach (self::MEMBER_FIELDS as $key => $modes) {
            $entry = $this->catalog->get($key);
            self::assertTrue($entry->sensitive);
            self::assertSame(['company'], $entry->supportedScopes);
            self::assertSame([], $entry->legacyAliases);
            self::assertSame([...$modes['read_write'], ...$modes['read_only']], $entry->flsFields);
            $fields = [];
            foreach ($modes as $mode => $names) {
                $fields += array_fill_keys($names, ['mode' => $mode]);
            }
            foreach (['company_owner', 'company_admin'] as $code) {
                $grant = $rows->where('permission_key', $key)->where('role_id', $this->roleId($code))->sole();
                self::assertSame([self::ACCOUNT, 'allow', 'company'], [$grant->account_id, $grant->effect, $grant->data_scope]);
                self::assertEquals(['default_mode' => 'hidden', 'fields' => $fields],
                    json_decode($grant->field_policy_json, true, flags: JSON_THROW_ON_ERROR));
                self::assertSame($grant->field_policy_json, $grant->fls_overrides);
            }
        }
    }

    public function test_new_account_owner_admin_and_head_use_the_published_panel_fields_and_scopes(): void
    {
        $this->seedAccount();
        $this->assertMemberGrants();
        $before = $this->snapshot();
        $this->upgrade();
        self::assertSame($before, $this->snapshot());
        foreach (['company_owner', 'company_admin'] as $code) {
            $this->asRole($this->session($code), function (): void {
                $facts = ['company_id' => self::COMPANY];
                foreach (self::MEMBER_FIELDS as $key => $fields) {
                    $decision = $this->pipeline()->prepare($key, [...$fields['read_write'], ...$fields['read_only'], 'secret'],
                        feature: 'plan:base', resource: $facts);
                    self::assertSame('company', $decision->dataScope);
                    self::assertSame([self::COMPANY], $decision->companyScopeIds);
                    self::assertSame(FieldPolicyMode::Hidden, $decision->fields->mode('secret'));
                    foreach ($fields['read_only'] as $field) {
                        self::assertSame(FieldPolicyMode::ReadOnly, $decision->fields->mode($field));
                    }
                    foreach ($fields['read_write'] as $field) {
                        self::assertSame(FieldPolicyMode::ReadWrite, $decision->fields->mode($field));
                    }
                }
                $view = $this->pipeline()->prepare('org.department.view', ['id', 'name', 'version', 'hasChildren', 'secret'], feature: 'plan:base', resource: $facts);
                self::assertSame('company', $view->dataScope);
                self::assertSame([self::COMPANY], $view->companyScopeIds);
                foreach (['id', 'name', 'version', 'hasChildren'] as $field) {
                    self::assertSame(FieldPolicyMode::ReadOnly, $view->fields->mode($field));
                }
                self::assertSame(FieldPolicyMode::Hidden, $view->fields->mode('secret'));
                $created = $this->pipeline()->prepare('org.department.create', ['id', 'name', 'parent_id'], feature: 'plan:base',
                    input: ['name' => 'North', 'parent_id' => null], resource: $facts);
                self::assertSame(FieldPolicyMode::ReadOnly, $created->fields->mode('id'));
                self::assertSame(FieldPolicyMode::ReadWrite, $created->fields->mode('name'));
                self::assertSame('company', $created->dataScope);
                $edit = $this->pipeline()->prepare('org.department.edit', ['user_id', 'member_role', 'impact', 'impact.memberCount'], feature: 'plan:base',
                    input: ['user_id' => $this->member, 'member_role' => 'head'], resource: $facts);
                self::assertSame(FieldPolicyMode::ReadOnly, $edit->fields->mode('impact.memberCount'));
                $close = $this->pipeline()->prepare('org.department.delete', ['status', 'impact', 'impact.lostPermissions'], feature: 'plan:base',
                    input: ['status' => 'closed'], resource: $facts);
                self::assertSame(FieldPolicyMode::ReadOnly, $close->fields->mode('impact.lostPermissions'));
                self::assertTrue(self::allowsRow($view, $facts));
                self::assertFalse(self::allowsRow($view, ['company_id' => $this->foreignCompany]));
                $this->pipeline()->execute($view, function (Connection $db): void {
                    self::assertSame(2, $db->table('org.org_departments')->where('company_id', self::COMPANY)->count());
                    self::assertFalse($db->table('org.org_departments')->where('company_id', $this->foreignCompany)->exists());
                });
            });
        }

        $this->admin->table('org.org_department_members')->insert([
            'id' => UuidV7::generate(), 'company_id' => self::COMPANY, 'department_id' => $this->departments[0],
            'user_id' => self::ACTOR, 'role' => 'head', 'is_primary' => true,
        ]);
        $this->asRole($this->session('department_head'), function (): void {
            $own = ['company_id' => self::COMPANY, 'department_id' => $this->departments[0]];
            $other = ['company_id' => self::COMPANY, 'department_id' => $this->departments[1]];
            $member = $this->pipeline()->prepare('org.member.view', ['full_name', 'email'], feature: 'plan:base', resource: $own);
            self::assertSame('department_tree', $member->dataScope);
            self::assertSame(FieldPolicyMode::ReadOnly, $member->fields->mode('full_name'));
            self::assertSame(FieldPolicyMode::Hidden, $member->fields->mode('email'));
            self::assertSame('department_tree', $this->pipeline()->prepare('org.department.view', ['id'], feature: 'plan:base', resource: $own)->dataScope);
            self::assertTrue(self::allowsRow($member, $own));
            self::assertFalse(self::allowsRow($member, $other));
            $this->denied(fn () => $this->pipeline()->prepare('org.department.create', ['name'], feature: 'plan:base', input: ['name' => 'Root']));
            foreach (self::MEMBER_FIELDS as $key => $fields) {
                $this->denied(fn () => $this->pipeline()->prepare($key, $fields['read_only'], feature: 'plan:base', resource: $own));
            }
        });
    }

    public function test_legacy_account_seed_keeps_existing_deny_empty_custom_fls_scopes_and_rejects_stale_proof(): void
    {
        $this->seedAccount(legacy: true);
        $neighbor = UuidV7::generate();
        $this->admin->table('access.acc_roles')->insert([
            'id' => $neighbor, 'company_id' => $this->foreignCompany, 'account_id' => self::ACCOUNT,
            'code' => 'company_admin', 'slug' => 'south_admin', 'name' => 'South', 'scope_ceiling' => 'company',
        ]);
        $roleId = $this->roleId('company_admin');
        $this->withSeedContext(function () use ($roleId): void {
            foreach ([
                'org.department.view' => ['allow', 'company', '{"fields":{"id":{"mode":"read_only"}}}'],
                'org.department.delete' => ['deny', 'company', '{}'],
                'org.member.view' => ['allow', 'company', '{}'],
                'org.department.edit' => ['allow', 'department_tree', '{"explicit_deny":["name"]}'],
            ] as $key => [$effect, $scope, $policy]) {
                [, $entity, $action] = explode('.', $key);
                $this->maintenance->table('access.acc_role_permissions')->insert([
                    'account_id' => self::ACCOUNT, 'role_id' => $roleId, 'module_key' => 'org', 'entity_key' => $entity,
                    'action' => $action, 'permission_key' => $key, 'effect' => $effect, 'data_scope' => $scope,
                    'field_policy_json' => $policy,
                ]);
            }
        });
        $token = $this->spaSession($roleId);
        (new PgEpochFenceRepository($this->maintenance))->ensureSubjectEpoch(self::ACCOUNT, self::ACTOR);
        $proof = $this->asSpa($token, function (AccessProof $proof) use ($roleId): void {
            self::assertSame($roleId, $proof->roleId());
            self::assertTrue($proof->allows('org.departments.read'));
            self::assertFalse($proof->allows('org.department.create'));
            self::assertFalse($proof->allows('org.member.invite'));
            $this->assertCustomGrants();
            $this->denied(fn () => $this->pipeline()->prepare('org.department.create', ['name'], feature: 'plan:base'));
        });
        $identity = $this->roleIdentities();
        $original = $this->admin->table('access.acc_role_permissions')->orderBy('id')->get()->keyBy('id');
        $assignments = $this->admin->table('access.acc_user_role_assignments')->orderBy('id')->get();
        $sessions = $this->admin->table('access.acc_active_role_sessions')->orderBy('id');
        $priorSessions = $sessions->get();
        $this->assertRoleChanges(['company_owner' => 7, 'company_admin' => 3, 'department_head' => 2]);
        self::assertEquals($priorSessions, $sessions->get());
        $this->assertEpoch(2, $this->catalog->epochTag);
        self::assertFalse($this->admin->table('access.acc_role_permissions')->where('role_id', $neighbor)->exists());
        self::assertSame($identity, $this->roleIdentities());
        self::assertEquals($assignments, $this->admin->table('access.acc_user_role_assignments')->orderBy('id')->get());
        self::assertEquals($original, $this->admin->table('access.acc_role_permissions')->whereIn('id', $original->keys())->orderBy('id')->get()->keyBy('id'));
        $this->asSpa($token, function (AccessProof $stale) use ($proof): void {
            self::assertSame($proof->roleRevision(), $stale->roleRevision());
            $this->denied(fn () => $this->pipeline()->prepare('org.department.view', ['id'], feature: 'plan:base'), 'role_inactive');
        });
        $switch = self::json($this->switchRole($token, $roleId), 200);
        self::assertSame($roleId, $switch['active_role_id']);
        self::assertSame($proof->sessionEpoch() + 1, $switch['session_epoch']);
        self::assertSame($proof->roleRevision() + 3, $switch['role_revision']);
        $event = $this->admin->table('integration.events')->where('event_type', 'access.active_role.switched')->sole();
        $payload = json_decode($event->payload_jcs, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$roleId, $roleId], [$payload['old_role_id'], $payload['new_role_id']]);
        self::assertEquals($priorSessions->where('session_key', '!=', $proof->sessionKey())->values(),
            $sessions->where('session_key', '!=', $proof->sessionKey())->get());
        $this->asSpa($token, function (AccessProof $fresh) use ($proof, $switch): void {
            self::assertSame($proof->sessionKey(), $fresh->sessionKey());
            self::assertSame($proof->accessEpoch() + 1, $fresh->accessEpoch());
            self::assertSame($switch['role_revision'], $fresh->roleRevision());
            self::assertSame($switch['session_epoch'], $fresh->sessionEpoch());
            self::assertTrue($fresh->allows('org.departments.read'));
            self::assertTrue($fresh->allows('org.department.create'));
            self::assertTrue($fresh->allows('org.member.invite'));
            self::assertFalse($fresh->allows('org.department.delete'));
            $request = $this->app['request'];
            $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $proof);
            $this->denied(fn () => $this->pipeline()->prepare('org.department.view', ['id'], feature: 'plan:base'), 'role_inactive');
            $request->attributes->set(AccessProof::REQUEST_ATTRIBUTE, $fresh);
            $this->assertCustomGrants();
            $create = $this->pipeline()->prepare('org.department.create', ['name'], feature: 'plan:base', input: ['name' => 'North']);
            self::assertSame(FieldPolicyMode::ReadWrite, $create->fields->mode('name'));
            $this->pipeline()->execute($create, function (Connection $db) use ($create): void {
                $epochs = new PgEpochFenceRepository($db);
                $check = static fn (int $policy): array => $epochs->verifyEpochFence(
                    self::ACCOUNT, self::COMPANY, self::ACTOR, $create->activeRoleId, 1, $policy, 1, 1, $create->sessionId,
                );
                self::assertSame('policy_epoch', $check(1)['stale_dimension']);
                self::assertTrue($check(2)['matched']);
            });
        });
        $after = $this->snapshot();
        $this->upgrade();
        self::assertSame($after, $this->snapshot());
    }

    public function test_a_revoked_assignment_cannot_switch_back_after_the_upgrade(): void
    {
        $this->seedAccount(legacy: true);
        $roleId = $this->roleId('company_admin');
        $token = $this->spaSession($roleId);
        $assignment = $this->admin->table('access.acc_user_role_assignments')->where('role_id', $roleId);
        self::assertSame(1, $assignment->update(['revoked_at' => now()]));
        $sessions = $this->admin->table('access.acc_active_role_sessions')->orderBy('id');
        $before = $sessions->get();
        $this->upgrade();
        self::assertEquals($before, $sessions->get());
        self::assertSame('access.role_inactive', self::json($this->switchRole($token, $roleId), 403)['error_code']);
        self::assertNotNull($assignment->sole()->revoked_at);
        self::assertFalse($this->admin->table('integration.events')->where('event_type', 'access.active_role.switched')->exists());
    }

    public function test_an_expired_web_session_cannot_be_renewed_by_switching_roles(): void
    {
        $this->seedAccount(legacy: true);
        $roleId = $this->roleId('company_admin');
        $token = $this->spaSession($roleId);
        $session = $this->admin->table('access.acc_active_role_sessions')->where('active_role_id', $roleId);
        self::assertSame(1, $session->update(['expires_at' => now()->subSecond()]));
        $before = $session->sole();
        $this->upgrade();
        self::assertEquals($before, $session->sole());
        self::assertSame('access.role_inactive', self::json($this->switchRole($token, $roleId), 403)['error_code']);
        $after = $this->admin->table('access.acc_active_role_sessions')->where('id', $before->id)->sole();
        self::assertSame($before->expires_at, $after->expires_at);
        self::assertSame($before->session_epoch, $after->session_epoch);
        self::assertFalse($this->admin->table('integration.events')->where('event_type', 'access.active_role.switched')->exists());
    }

    public function test_catalog_seeder_lineage_limits_the_upgrade_to_absent_uncustomized_keys(): void
    {
        $this->seedCatalogRoles(bound: true);
        $id = $this->roleId('system_company_admin');
        $this->admin->table('access.acc_role_preset_lineage')->where('role_id', $id)->update([
            'customized_keys' => '["org.department.delete"]',
        ]);
        $this->withSeedContext(function (): void {
            $this->maintenance->table('access.acc_role_permissions')->insert([
                'role_id' => $this->roleId('system_account_owner'), 'module_key' => 'org', 'entity_key' => 'department',
                'action' => 'delete', 'permission_key' => 'org.department.delete', 'effect' => 'deny', 'data_scope' => 'company',
            ]);
        });
        $identity = $this->roleIdentities();
        $prior = $this->admin->table('access.acc_role_permissions')->get()->keyBy('id');
        self::assertNotEmpty($prior);
        $this->assertRoleChanges(['system_account_owner' => 6, 'system_company_admin' => 6, 'system_department_head' => 2]);
        $this->assertEpoch(8, $this->catalog->epochTag);
        self::assertSame($id, $this->roleId('system_company_admin'));
        self::assertEquals($prior, $this->admin->table('access.acc_role_permissions')->whereIn('id', $prior->keys())->get()->keyBy('id'));
        self::assertSame($identity, $this->roleIdentities());
        self::assertSame(10, $this->admin->table('access.acc_role_permissions')->whereIn('permission_key', self::KEYS)
            ->where('account_id', self::ACCOUNT)->where('role_id', '!=', self::ROLE)->count());
        $this->asRole($this->session('system_company_admin'), function (): void {
            $view = $this->pipeline()->prepare('org.department.view', ['name', 'version'], feature: 'plan:base');
            self::assertSame(FieldPolicyMode::ReadOnly, $view->fields->mode('version'));
            $this->denied(fn () => $this->pipeline()->prepare('org.department.delete', ['status'], feature: 'plan:base'));
        });
    }

    public function test_member_upgrade_preserves_preset_lineage_customizations_denies_and_explicit_grants(): void
    {
        $this->seedCatalogRoles(bound: true);
        $this->admin->table('access.acc_account_epochs')->where('account_id', self::ACCOUNT)
            ->update(['catalog_hash' => self::ROLE_VIEW]);
        $id = $this->roleId('system_company_admin');
        $this->admin->table('access.acc_role_preset_lineage')->where('role_id', $id)->update([
            'last_synced_hash' => 'bad3fd53f1c46e0b6d0f842d5af428eeac3d6e022aca517eddfc91e1db26fd07',
            'customized_keys' => '["org.member.edit"]',
        ]);
        $this->withSeedContext(function (): void {
            $this->maintenance->table('access.acc_role_permissions')->insert([
                'role_id' => $this->roleId('system_account_owner'), 'module_key' => 'org', 'entity_key' => 'member',
                'action' => 'invite', 'permission_key' => 'org.member.invite', 'effect' => 'deny', 'data_scope' => 'company',
            ]);
            $this->maintenance->table('access.acc_role_permissions')->insert([
                'account_id' => self::ACCOUNT, 'role_id' => $this->roleId('system_account_owner'),
                'module_key' => 'org', 'entity_key' => 'member', 'action' => 'edit', 'permission_key' => 'org.member.edit',
                'effect' => 'allow', 'data_scope' => 'company', 'field_policy_json' => '{"fields":{"user_id":{"mode":"read_only"}}}',
            ]);
        });
        $identity = $this->roleIdentities();
        $lineage = $this->snapshot()['acc_role_preset_lineage'];
        $prior = $this->admin->table('access.acc_role_permissions')->get()->keyBy('id');
        self::assertNotEmpty($prior);
        $this->assertRoleChanges(['system_company_admin' => 1]);
        $this->assertEpoch(8, $this->catalog->epochTag);
        self::assertSame($id, $this->roleId('system_company_admin'));
        self::assertEquals($prior, $this->admin->table('access.acc_role_permissions')->whereIn('id', $prior->keys())->get()->keyBy('id'));
        self::assertSame($identity, $this->roleIdentities());
        self::assertSame($lineage, $this->snapshot()['acc_role_preset_lineage']);
        self::assertSame(2, $this->admin->table('access.acc_role_permissions')->whereIn('permission_key', array_keys(self::MEMBER_FIELDS))
            ->where('account_id', self::ACCOUNT)->where('role_id', '!=', self::ROLE)->count());
        $this->asRole($this->session('system_company_admin'), function (): void {
            $invite = $this->pipeline()->prepare('org.member.invite', ['status'], feature: 'plan:base');
            self::assertSame(FieldPolicyMode::ReadOnly, $invite->fields->mode('status'));
            $this->denied(fn () => $this->pipeline()->prepare('org.member.edit', ['user_id'], feature: 'plan:base'));
        });
    }

    public function test_unbound_catalog_roles_stay_invisible_even_with_lineage_and_assignments(): void
    {
        $this->seedCatalogRoles(bound: false);
        $id = $this->roleId('system_account_owner');
        self::assertNull($this->admin->table('access.acc_roles')->where('id', $id)->sole()->account_id);
        self::assertTrue($this->admin->table('access.acc_role_preset_lineage')->where('role_id', $id)->where('account_id', self::ACCOUNT)->exists());
        $this->assertRuntimeInvisible($id);
        $this->rejectUpgrade('Unbound Department role');
        $this->assertRuntimeInvisible($id);
        $this->withSeedContext(function () use ($id): void {
            $this->maintenance->table('access.acc_user_role_assignments')->insert([
                'company_id' => self::COMPANY, 'principal_id' => self::ACTOR, 'principal_type' => 'user', 'role_id' => $id,
            ]);
            $this->maintenance->table('access.acc_role_permissions')->insert([
                'account_id' => self::ACCOUNT, 'role_id' => $id, 'module_key' => 'tasks', 'entity_key' => 'task',
                'action' => 'view', 'permission_key' => 'tasks.task.view', 'effect' => 'allow', 'data_scope' => 'company',
            ]);
        });
        $this->assertRuntimeInvisible($id);
        $this->rejectUpgrade('Unbound Department role');
        $this->assertRuntimeInvisible($id);
        $this->assertEpoch(7, self::SOURCE);
    }

    public function test_unknown_lineage_and_similar_system_code_are_not_proof_of_a_preset(): void
    {
        $this->seedCatalogRoles(bound: true);
        $lineage = $this->admin->table('access.acc_role_preset_lineage')->where('preset_key', 'system.department_head');
        $lineage->update(['last_synced_hash' => str_repeat('0', 64)]);
        $this->rejectUpgrade('Conflicting Department preset lineage');
        $lineage->delete();
        $this->rejectUpgrade('Unverified Department role identity');
    }

    public function test_foreign_tenant_bad_signature_unknown_catalog_and_duplicate_identity_cannot_advance_the_epoch(): void
    {
        $this->seedAccount(legacy: true);
        $cache = $this->app['cache']->store('central');
        $key = 'tenant-route:v1:'.self::ACCOUNT;
        $record = $cache->get($key);
        $cache->put($key, ['resource_ref' => 'account:'.UuidV7::generate()] + $record);
        $this->rejectUpgrade('Active tenant route');
        $missingExpiry = $record;
        unset($missingExpiry['signed_route']['expires_at']);
        $cache->put($key, $missingExpiry);
        $this->rejectUpgrade('Active tenant route');
        $invalid = $record;
        $invalid['signed_route']['route_revision'] = 'altered';
        $cache->put($key, $invalid);
        $before = $this->snapshot();
        try {
            $this->upgrade();
            self::fail('Invalid route signature accepted.');
        } catch (BindingMismatch) {
            self::assertSame($before, $this->snapshot());
        }
        $cache->put($key, $record);
        $epoch = $this->admin->table('access.acc_account_epochs')->where('account_id', self::ACCOUNT);
        $epoch->update(['catalog_hash' => '059025e09da5e5ba']);
        $this->rejectUpgrade('Unapproved Department upgrade source catalog');
        $epoch->update(['catalog_hash' => self::SOURCE]);
        $this->withSeedContext(function (): void {
            $this->insertPreset('system.department_head');
        });
        $this->rejectUpgrade('Missing or ambiguous Department system role');
        $this->assertEpoch(1, self::SOURCE);
    }

    public function test_mixed_origins_are_rejected_without_changing_assignments_or_grants(): void
    {
        $this->withSeedContext(function (): void {
            $this->maintenance->table('access.acc_account_epochs')->insert([
                'account_id' => self::ACCOUNT, 'policy_epoch' => 1, 'catalog_hash' => self::SOURCE,
            ]);
            $this->insertPreset('system.account_owner', 'company_owner');
            $this->insertPreset('system.company_admin', 'company_admin');
            $this->insertPreset('system.department_head');
            $role = $this->maintenance->table('access.acc_roles')->where('code', 'system_department_head')->sole();
            $this->maintenance->table('access.acc_role_preset_lineage')->insert([
                'role_id' => $role->id, 'account_id' => self::ACCOUNT, 'preset_key' => 'system.department_head',
                'last_synced_hash' => '16377bf1a722953db34cfd44eb8b270d547652eaf963627b21027f0a2f482c3f',
            ]);
        });
        $this->rejectUpgrade('Mixed Department role origins');
    }

    public function test_the_upgrade_requires_the_installed_binding_function_and_pinned_configuration(): void
    {
        $this->seedAccount(legacy: true);
        $this->admin->statement('ALTER FUNCTION public.hold_tenant_binding_v1() RESET search_path');
        $this->rejectUpgrade('Unexpected tenant binding lock function');
        $this->admin->statement('ALTER FUNCTION public.hold_tenant_binding_v1() RENAME TO unavailable_for_upgrade');
        $this->rejectUpgrade('Required tenant binding lock function is unavailable');
    }

    public function test_a_marker_change_between_route_verification_and_the_first_lock_is_rejected(): void
    {
        $this->seedAccount(legacy: true);
        $events = clone $this->maintenance->getEventDispatcher();
        $events->listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            if ($event->connection === $this->maintenance) {
                self::assertTrue($event->connection->getRawPdo()->inTransaction());
                self::assertSame(1, $this->admin->table('public.tenant_binding')->where('singleton', true)
                    ->update(['recovery_generation' => str_repeat('a', 32)]));
            }
        });
        $this->maintenance->setEventDispatcher($events);
        $this->rejectUpgrade('Maintenance tenant binding changed or expired');
        self::assertSame(str_repeat('a', 32), $this->admin->table('public.tenant_binding')->sole()->recovery_generation);
    }

    public function test_a_busy_binding_refuses_the_upgrade_before_any_grant_or_epoch_write(): void
    {
        $this->seedAccount(legacy: true);
        $before = $this->snapshot();
        $this->admin->beginTransaction();
        try {
            self::assertSame(1, $this->admin->table('public.tenant_binding')->where('singleton', true)
                ->update(['recovery_generation' => str_repeat('b', 32)]));
            $this->upgrade();
            self::fail('Upgrade accepted a locked binding.');
        } catch (RuntimeException $error) {
            self::assertSame('Tenant binding is busy.', $error->getMessage());
            self::assertSame('55P03', $error->getPrevious()?->getCode());
        } finally {
            $this->admin->rollBack();
        }
        self::assertSame($before, $this->snapshot());
    }

    public function test_the_binding_is_held_even_after_the_policy_write_until_commit(): void
    {
        $this->seedAccount(legacy: true);
        $blocked = false;
        $events = clone $this->maintenance->getEventDispatcher();
        $events->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$blocked): void {
            if ($event->connection === $this->maintenance && str_contains($event->sql, 'INSERT INTO access.acc_account_epochs')) {
                $this->admin->beginTransaction();
                try {
                    $this->admin->statement('LOCK TABLE public.tenant_binding IN ROW EXCLUSIVE MODE NOWAIT');
                    self::fail('Marker update lock accepted during upgrade.');
                } catch (QueryException $error) {
                    self::assertSame('55P03', $error->getCode());
                    $blocked = true;
                } finally {
                    $this->admin->rollBack();
                }
            }
        });
        $this->maintenance->setEventDispatcher($events);
        $this->upgrade();
        self::assertTrue($blocked);
        $this->assertEpoch(2, $this->catalog->epochTag);
        $this->admin->transaction(function (): void {
            $this->admin->statement('LOCK TABLE public.tenant_binding IN ROW EXCLUSIVE MODE NOWAIT');
        });
    }

    public function test_expiry_after_the_epoch_write_rolls_back_all_changes(): void
    {
        $this->seedAccount(legacy: true);
        $cache = $this->app['cache']->store('central');
        $key = 'tenant-route:v1:'.self::ACCOUNT;
        $record = $cache->get($key);
        $route = $record['signed_route'];
        unset($route['signature']);
        $expiresAt = time() + 2;
        [$record['signed_route'], $publicKey] = $this->signedRoute(['expires_at' => $expiresAt] + $route);
        $this->app->instance(TenantBindingAdapter::class, new TenantBindingAdapter(['test' => $publicKey]));
        $cache->put($key, $record);
        $wroteEpoch = false;
        $events = clone $this->maintenance->getEventDispatcher();
        $events->listen(QueryExecuted::class, function (QueryExecuted $event) use (&$wroteEpoch, $expiresAt): void {
            if ($event->connection === $this->maintenance && str_contains($event->sql, 'INSERT INTO access.acc_account_epochs')) {
                $pdo = $event->connection->getRawPdo();
                self::assertTrue($pdo->inTransaction());
                $wroteEpoch = true;
                $pdo->prepare('SELECT pg_sleep(GREATEST(0, ?::bigint - EXTRACT(EPOCH FROM clock_timestamp()) + 0.02))')
                    ->execute([$expiresAt]);
            }
        });
        $this->maintenance->setEventDispatcher($events);
        $this->rejectUpgrade('Maintenance tenant binding changed or expired');
        self::assertTrue($wroteEpoch);
    }

    public function test_a_busy_account_epoch_refuses_a_second_upgrade_without_waiting(): void
    {
        $this->seedAccount(legacy: true);
        $before = $this->snapshot();
        $this->admin->beginTransaction();
        try {
            $this->admin->table('access.acc_account_epochs')->where('account_id', self::ACCOUNT)->lockForUpdate()->sole();
            $this->upgrade();
            self::fail('Upgrade accepted a locked epoch.');
        } catch (QueryException $error) {
            self::assertSame('55P03', $error->getCode());
            self::assertStringContainsString('FOR UPDATE NOWAIT', $error->getSql());
        } finally {
            $this->admin->rollBack();
        }
        self::assertSame($before, $this->snapshot());
    }

    public function test_a_failure_after_the_epoch_write_rolls_back_the_grants_and_all_revisions(): void
    {
        $this->seedAccount(legacy: true);
        $pdo = $this->maintenance->getPdo();
        $events = clone $this->maintenance->getEventDispatcher();
        $events->listen(QueryExecuted::class, function (QueryExecuted $event) use ($pdo): void {
            if ($event->connection === $this->maintenance && str_contains($event->sql, 'INSERT INTO access.acc_account_epochs')) {
                self::assertSame($pdo, $event->connection->getPdo());
                self::assertTrue($pdo->inTransaction());
                self::assertSame(2, $pdo->query('SELECT policy_epoch FROM access.acc_account_epochs')->fetchColumn());
                self::assertSame($this->catalog->epochTag, $pdo->query('SELECT catalog_hash FROM access.acc_account_epochs')->fetchColumn());
                throw new RuntimeException('Injected rollback after epoch update.');
            }
        });
        $this->maintenance->setEventDispatcher($events);
        $this->rejectUpgrade('Injected rollback after epoch update');
        self::assertFalse($pdo->inTransaction());
        $this->assertEpoch(1, self::SOURCE);
    }

    private function spaSession(string $roleId): string
    {
        $this->admin->table('org.org_companies')->where('id', self::COMPANY)->update(['is_primary' => true]);
        $session = $this->admin->transaction(fn (): array => $this->insertWebSession($roleId, self::ACTOR));
        $this->admin->table('access.acc_active_role_sessions')->where('id', $session['session'])->update([
            'session_key' => hash('sha256', 'spa:'.self::ACCOUNT.':'.self::ACTOR),
        ]);

        $pair = sodium_crypto_sign_keypair();
        $this->keyDirectory = sys_get_temp_dir().'/department-'.bin2hex(random_bytes(8));
        mkdir($this->keyDirectory, 0700);
        file_put_contents($this->keyDirectory.'/verification.json', json_encode([
            'keys' => ['test' => base64_encode(sodium_crypto_sign_publickey($pair))],
        ], JSON_THROW_ON_ERROR));
        $this->app['config']->set('auth_idp.verification_key_directory', $this->keyDirectory);
        $encode = static fn (string $bytes): string => sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $jcs = new JcsCanonicalizer();
        $data = $encode($jcs->canonicalizeValue(['alg' => 'EdDSA', 'kid' => 'test', 'typ' => 'account-access+jwt'])).'.'
            .$encode($jcs->canonicalizeValue([
                'iss' => $this->app['config']->get('auth_idp.issuer', 'https://id.flex1.ru'), 'aud' => self::ACCOUNT,
                'sub' => self::ACTOR, 'jti' => UuidV7::generate(), 'iat' => time(), 'exp' => time() + 300,
                'rev_epoch' => 1, 'acc_rev_epoch' => 1,
            ]));
        $signature = sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);

        return $data.'.'.$encode($signature);
    }

    private function asSpa(string $token, Closure $check): AccessProof
    {
        $request = Request::create('/api/v1/access/roles');
        $request->headers->set('FlexCrm-Company-Id', self::COMPANY);
        $this->app->instance('request', $request);
        $selection = $this->app->make(SpaAssertionHttpAdmission::class)->admit($request, $token);
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $this->app->make(TenantRuntime::class)->run($selection, new Purpose('tenant:http'), fn () => $check($proof));

        return $proof;
    }

    private function switchRole(string $token, string $roleId): Response
    {
        $request = Request::create('/api/v1/auth/switch-role', 'POST',
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode(['company_id' => self::COMPANY, 'role_id' => $roleId], JSON_THROW_ON_ERROR));
        $request->headers->add([
            'Authorization' => 'Bearer '.$token, 'Idempotency-Key' => UuidV7::generate(),
            'FlexCrm-Company-Id' => self::COMPANY, 'FlexCrm-Active-Role' => $roleId,
        ]);

        return $this->app->make(HttpKernel::class)->handle($request);
    }

    private function seedCatalogRoles(bool $bound): void
    {
        if ($bound) {
            $this->withSeedContext(function (): void {
                foreach (['system.account_owner', 'system.company_admin', 'system.department_head'] as $preset) {
                    $this->insertPreset($preset);
                }
            });
        }
        $this->app->make(SystemRoleCatalogSeeder::class)->run();
        $this->admin->table('access.acc_account_epochs')->insert([
            'account_id' => self::ACCOUNT, 'policy_epoch' => 7, 'catalog_hash' => self::SOURCE,
        ]);
    }

    private function insertPreset(string $key, ?string $code = null): void
    {
        $preset = $this->catalog->presets[$key];
        $this->maintenance->table('access.acc_roles')->insert([
            'account_id' => self::ACCOUNT, 'code' => $code ?? $preset['role_code'], 'archetype' => $preset['role_code'],
            'name' => $preset['name'], 'is_system' => true, 'scope_ceiling' => $preset['scope_ceiling'],
            'hierarchy_rank' => $preset['hierarchy_rank'],
        ]);
    }

    private function assertRuntimeInvisible(string $roleId): void
    {
        $db = $this->runtimePdo();
        $db->beginTransaction();
        try {
            $db->prepare("SELECT set_config('flexcrm.account_id', ?, true), set_config('flexcrm.company_id', ?, true),
                set_config('flexcrm.visible_company_ids', ?, true), set_config('flexcrm.company_mode', 'scoped', true)")
                ->execute([self::ACCOUNT, self::COMPANY, '{'.self::COMPANY.'}']);
            $read = $db->prepare('SELECT count(*) FROM access.acc_roles WHERE id=?');
            $read->execute([$roleId]);
            self::assertSame(0, $read->fetchColumn());
        } finally {
            $db->rollBack();
        }
    }

    private function rejectUpgrade(string $reason): void
    {
        $before = $this->snapshot();
        try {
            $this->upgrade();
            self::fail('Unexpected upgrade.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    /** @param array<string, int> $increments */
    private function assertRoleChanges(array $increments): void
    {
        $before = $this->admin->table('access.acc_roles')->get()->keyBy('id');
        self::assertSame(0, $this->app->make(Kernel::class)->call('db:seed', [
            '--database' => 'tenant_direct', '--class' => OrganizationSystemGrantUpgradeSeeder::class,
        ]));
        foreach ($this->admin->table('access.acc_roles')->get() as $row) {
            $prior = $before[$row->id];
            $added = $row->company_id === null ? ($increments[$row->code] ?? 0) : 0;
            self::assertSame($prior->role_revision + $added, $row->role_revision);
            if ($added === 0) {
                self::assertSame($prior->updated_at, $row->updated_at);
            }
        }
    }

    private function roleIdentities(): string
    {
        // The normal permission trigger increments role_revision and stamps updated_at.
        return $this->admin->scalar(<<<'SQL'
            SELECT jsonb_agg(to_jsonb(r) - 'role_revision' - 'updated_at' ORDER BY id)::text FROM access.acc_roles r
            SQL);
    }

    private static function allowsRow(PreparedAuthorization $grant, array $facts): bool
    {
        return OrgScopeResourceMatcher::allows(
            ['actor_id' => $grant->actorId, 'company_id' => $grant->companyId],
            ['departments' => [$grant->permission => $grant->departmentPlan],
                'visible_companies' => $grant->companyScopeIds, 'subtree_companies' => $grant->companyScopeIds],
            ['data_scope' => $grant->dataScope, 'condition' => $grant->condition, 'stage_scope' => $grant->stageScope],
            $grant->permission, (object) $facts,
        );
    }

    private function assertCustomGrants(): void
    {
        $view = $this->pipeline()->prepare('org.department.view', ['id', 'name'], feature: 'plan:base');
        self::assertSame(FieldPolicyMode::ReadOnly, $view->fields->mode('id'));
        self::assertSame(FieldPolicyMode::Hidden, $view->fields->mode('name'));
        self::assertSame(FieldPolicyMode::Hidden, $this->pipeline()->prepare('org.member.view', ['full_name'], feature: 'plan:base')->fields->mode('full_name'));
        $this->denied(fn () => $this->pipeline()->prepare('org.department.delete', ['status'], feature: 'plan:base'));
    }

    private function seedAccount(bool $legacy = false): void
    {
        $this->withSeedContext(function () use ($legacy): void {
            if (!$legacy) {
                (new TenantAccessInitialSeeder())->seed($this->maintenance->getPdo(), self::ACCOUNT, self::COMPANY, $this->member);

                return;
            }

            // N−1 AccountSeed projection, retaining the old read and switch grants without inserting any new key.
            $this->maintenance->table('access.acc_account_epochs')->insert([
                'account_id' => self::ACCOUNT, 'policy_epoch' => 1, 'catalog_hash' => self::SOURCE,
            ]);
            foreach ([
                'company_owner' => ['system_account_owner', 'Владелец аккаунта', 'holding_all', 10],
                'company_admin' => ['system_company_admin', 'Администратор компании', 'company', 20],
                'department_head' => ['system_department_head', 'Руководитель отдела', 'department_tree', 50],
            ] as $code => [$archetype, $name, $ceiling, $rank]) {
                $id = UuidV7::generate();
                $this->maintenance->table('access.acc_roles')->insert([
                    'id' => $id, 'account_id' => self::ACCOUNT, 'code' => $code, 'slug' => $code, 'name' => $name,
                    'archetype' => $archetype, 'azguard_panel' => 'crm', 'is_system' => true,
                    'scope_ceiling' => $ceiling, 'hierarchy_rank' => $rank,
                ]);
                foreach (['org.departments.read' => 'company', 'access.session.switch_role' => 'own'] as $key => $scope) {
                    [$module, $entity, $action] = explode('.', $key);
                    $this->maintenance->table('access.acc_role_permissions')->insert([
                        'account_id' => self::ACCOUNT, 'role_id' => $id, 'module_key' => $module, 'entity_key' => $entity,
                        'action' => $action, 'permission_key' => $key, 'effect' => 'allow',
                        'data_scope' => $code === 'department_head' ? 'department_tree' : $scope,
                    ]);
                }
            }
        });
        $this->assertEpoch(1, $legacy ? self::SOURCE : $this->catalog->epochTag);
    }

    private function withSeedContext(Closure $work): void
    {
        $this->maintenance->transaction(function (Connection $db) use ($work): void {
            SystemRoleCatalogSeeder::guardSeedContext($db);
            $db->selectOne("SELECT set_config('flexcrm.account_id', ?, true)", [self::ACCOUNT], false);
            $work();
        });
    }

    private function roleId(string $code): string
    {
        return $this->admin->table('access.acc_roles')->where('code', $code)->whereNull('company_id')->value('id');
    }

    private function session(string $code): array
    {
        $id = $this->roleId($code);

        $permissions = $this->admin->table('access.acc_role_permissions')->where('role_id', $id)
            ->where('account_id', self::ACCOUNT)->where('effect', 'allow')->pluck('permission_key')->all();

        return ['id' => $id, 'slug' => $code, 'permissions' => $permissions]
            + $this->admin->transaction(fn (): array => $this->insertWebSession($id, self::ACTOR));
    }

    private function denied(Closure $action, string $reason = 'authorization_denied'): void
    {
        try {
            $action();
            self::fail('Unexpected Department authorization.');
        } catch (WireError $error) {
            self::assertSame([$reason, 403], [$error->errorCode, $error->status]);
        }
    }

    private function upgrade(): void
    {
        $this->app->make(OrganizationSystemGrantUpgradeSeeder::class)->run();
    }

    private function assertEpoch(int $expected, string $hash): void
    {
        $row = $this->admin->table('access.acc_account_epochs')->where('account_id', self::ACCOUNT)->sole();
        self::assertSame([$expected, $hash], [$row->policy_epoch, $row->catalog_hash]);
    }

    private function snapshot(): array
    {
        $state = [];
        foreach (['acc_account_epochs', 'acc_subject_epochs', 'acc_roles', 'acc_role_permissions', 'acc_role_preset_lineage',
            'acc_user_role_assignments', 'acc_role_assignments', 'acc_active_role_sessions'] as $name) {
            $state[$name] = hash('sha256', (string) $this->admin->scalar("SELECT jsonb_agg(t ORDER BY t::text)::text FROM access.$name t"));
        }

        return $state;
    }
}
