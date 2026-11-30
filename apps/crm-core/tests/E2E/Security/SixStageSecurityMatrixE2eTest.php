<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Security;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Roles\SuperAdminRole;
use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Tests\Support\WireFixture;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\ControlPlane\Tests\Feature\GlobalIdentity\IdentityFeatureHarness;
use FlexCrm\ControlPlane\Tests\Feature\Provisioning\ProvisioningPgFixture;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\AccountOverrideService;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\PersonalAccessTokens;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\AccessControl\AccessHttpPostgresTestCase;
use FlexCrm\Tools\ProvisionSim\PresetRegistry;
use FlexCrm\Tools\ProvisionSim\ProvisionSimTeardown;
use FlexCrm\Tools\ProvisionSim\ProvisionSimTenantHttp;
use FlexCrm\Tools\ProvisionSim\TariffAndRoleProbe;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Storage\CommandJournal;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

require_once dirname(__DIR__, 2).'/Feature/AccessControl/RoleAntiEscalationGuardTest.php';
require_once dirname(__DIR__, 5).'/apps/control-plane/tests/Feature/GlobalIdentity/IdentityInvariantsH1H4Test.php';
require_once dirname(__DIR__, 5).'/tools/provision-sim/src/PresetRegistry.php';

abstract class SecurityHttpTestCase extends AccessHttpPostgresTestCase
{
    protected const string TRACE = '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01';
    protected const string SWITCH = '/api/v1/auth/switch-role';
    protected const string ROLES = '/api/v1/access/roles';

    private bool $started = false;
    private string $namespace;

    protected function setUp(): void {}

    protected function startSecurity(): void
    {
        $this->started = true;
        $this->namespace = 'flexcrm:p37:'.bin2hex(random_bytes(16)).':';
        parent::setUp();
        $info = $this->redis()->command('info', ['server']);
        $version = is_array($info) ? ($info['redis_version'] ?? null) : null;
        self::assertIsString($version, 'The fixture requires a live Redis server.');
        self::assertSame('7', explode('.', $version)[0]);
    }

    protected function tearDown(): void
    {
        if ($this->started) {
            parent::tearDown();
        }
    }

    protected function configureRuntime(Application $app): void
    {
        $app['config']->set([
            'database.redis.options.prefix' => $this->namespace,
            'azguard.cache.namespace' => $this->namespace,
            'azguard.cache.signing_key' => bin2hex(random_bytes(32)),
        ]);
    }

    protected function redis(string $name = 'central'): RedisConnection
    {
        return $this->app->make('redis')->connection($name);
    }

    protected function warmEntitlement(): void
    {
        $row = $this->admin->table('org.org_entitlement_cache')->where('account_id', self::ACCOUNT)->sole();
        $snapshot = new SignedSnapshot($row->payload_jcs, $row->ed25519_sig);
        self::assertTrue((bool) $this->redis()->setex('ent:snap:v1:'.self::ACCOUNT, 300, $snapshot->envelope(new JcsCanonicalizer())));
    }

    protected function session(): Builder
    {
        return $this->admin->table('access.acc_active_role_sessions')->where('principal_id', self::ACTOR)
            ->where('company_id', self::COMPANY)->where('channel', 'web_session');
    }

    protected function assign(string $role, string $actor = self::ACTOR): string
    {
        $id = UuidV7::generate();
        $this->admin->table('access.acc_user_role_assignments')->insert([
            'id' => $id, 'company_id' => self::COMPANY, 'principal_type' => 'user', 'principal_id' => $actor, 'role_id' => $role,
        ]);

        return $id;
    }

    protected function activeProof(): OrgAccessProof
    {
        $session = $this->session()->sole();
        $role = $this->admin->table('access.acc_roles')->where('id', $session->active_role_id)->sole();
        $permissions = $this->admin->table('access.acc_role_permissions')->where('role_id', $role->id)
            ->where('effect', 'allow')->pluck('permission_key')->all();
        $access = $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')
            ->where('principal_id', self::ACTOR)->where('company_id', self::COMPANY)->value('access_epoch');
        $policy = $this->admin->table('org.org_entitlement_cache')->where('account_id', self::ACCOUNT)->value('policy_epoch');

        return new OrgAccessProof(self::ACCOUNT, self::COMPANY, self::ACTOR, $role->id, 'spa', self::ACTOR,
            (int) $access, (int) $policy, $this->epoch(), $permissions, sessionEpoch: (int) $session->session_epoch,
            roleRevision: (int) $role->role_revision, sessionKey: $session->session_key);
    }

    protected function select(OrgAccessProof $proof): Selection
    {
        $slug = $this->admin->table('access.acc_roles')->where('id', $proof->roleId)->value('code');
        self::assertIsString($slug);

        return $this->selection($this->scopeRef([
            'actorId' => $proof->actorId, 'companyId' => $proof->companyId, 'activeRoleId' => $proof->roleId,
            'activeRoleSlug' => $slug, 'orgEpoch' => (string) $proof->orgEpoch,
        ]));
    }

    protected function requestAs(OrgAccessProof $proof, string $method, string $uri, array $data = [], array $headers = []): Response
    {
        $request = Request::create($uri, $method, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $data, JSON_THROW_ON_ERROR));
        $request->headers->add($headers + ['Idempotency-Key' => UuidV7::generate(), 'traceparent' => self::TRACE]);
        $request->attributes->set(OrgAccessProof::class, $proof);

        return $this->dispatch($request, $this->select($proof));
    }

    protected function inRole(OrgAccessProof $proof, Closure $work): mixed
    {
        $request = Request::create('/api/v1/access/explain');
        $request->attributes->set(OrgAccessProof::class, $proof);
        $this->app->instance('request', $request);

        return $this->app->make(TenantRuntime::class)->run($this->select($proof), new Purpose('tenant:http'), $work);
    }

    protected function switchTo(string $target): array
    {
        $proof = $this->activeProof();

        return self::json($this->requestAs($proof, 'POST', self::SWITCH, [
            'company_id' => self::COMPANY, 'role_id' => $target,
        ], ['X-Active-Role-Id' => $proof->roleId]), 200);
    }

    protected function allowRoleAdministration(): void
    {
        $this->admin->table('access.acc_roles')->where('id', self::ROLE)->update(['scope_ceiling' => 'company', 'hierarchy_rank' => 20]);
        foreach (['access.role.view', 'access.role.manage', 'access.assignment.manage'] as $permission) {
            $this->putGrant(self::ROLE, $permission);
        }
    }
}

final class SixStageSecurityMatrixE2eTest extends SecurityHttpTestCase
{
    private const string COMPANY_CREATE = '/api/v1/org/companies';
    private const array NEW_COMPANY = ['name' => 'Unlicensed Company', 'kind' => 'legal_entity'];

    private bool $withSuperAdmin = false;
    /** @var list<string> */
    private array $keyDirectories = [];

    protected function configureRuntime(Application $app): void
    {
        parent::configureRuntime($app);
        if ($this->withSuperAdmin) {
            $app->make(AzGuard::class)->configurePanel('crm', static fn (PanelBuilder $panel) => $panel->roles([SuperAdminRole::class]));
        }
    }

    #[Group('unit')]
    public function test_registry_keeps_exact_limits_and_projects_role_and_slot_fixtures(): void
    {
        $registry = new PresetRegistry();
        $solo = $registry->get('solo_basic', 'm1-mvp');
        $holding = $registry->get('holding_construction_ent', 'm1-mvp');
        $cross = $registry->get('cross_account_accountant', 'm1-mvp');
        self::assertCount(9, $solo['system_roles']);
        self::assertSame('5', $solo['quota_overrides']['org.seats.max']);
        self::assertSame(['plan' => 'solo@1'], $solo['accounts'][0]['tariff_slots']);
        self::assertArrayHasKey('crm.deals.max', $holding['quota_overrides']);
        self::assertNull($holding['quota_overrides']['crm.deals.max']);
        self::assertSame(['plan', 'app:construction', 'app:tenant_commerce', 'app:attendance'],
            array_keys($holding['accounts'][0]['tariff_slots']));
        $members = array_column($holding['accounts'][0]['members'], null, 'key');
        self::assertSame('company_admin', $members['cfo']['company_role']);
        self::assertSame(['accountant', 'cns_project_director'], $members['cfo']['additional_roles']);
        self::assertSame(['enterprise@1', 'smb_pro@1'], array_column(array_column($cross['accounts'], 'plan'), 'base_plan_version'));
    }

    #[Group('unit')]
    public function test_float_overrides_are_rejected_before_encoding_the_command(): void
    {
        $registry = new PresetRegistry();
        $preset = $registry->get('solo_basic', 'm1-mvp');
        $preset['quota_overrides']['org.seats.max'] = 5.0;
        $this->expectException(\InvalidArgumentException::class);
        $registry->buildCommandPayload($preset, $preset['accounts'][0], UuidV7::generate(), 'p37-float-test', 'p37');
    }

    #[Group('e2e')]
    #[Group('pg-integration')]
    public function test_company_owner_is_blocked_by_the_plan_and_unpurchased_construction_slot(): void
    {
        $this->withSuperAdmin = true;
        $this->startSecurity();
        $this->addOwnerAuthority();
        $this->admin->table('access.azg_role_grants')->insert([
            'panel' => 'crm', 'role' => 'superadmin', 'tenant_key' => TenantRef::of('account', self::ACCOUNT)->key(),
            'tenant_type' => 'account', 'tenant_id' => self::ACCOUNT, 'context_key' => 'global',
            'subject_type' => 'user', 'subject_id' => self::ACTOR,
            'meta' => json_encode(['role_id' => self::ROLE], JSON_THROW_ON_ERROR),
        ]);
        $snapshot = $this->signedPolicy(new DateTimeImmutable(), 'solo', [
            'org.holding_mode' => false, 'vert.construction.enabled' => false, 'vaulter.collab' => false,
        ]);
        $this->writeSnapshot($snapshot);
        $this->redis()->setex('ent:snap:v1:'.self::ACCOUNT, 300, $snapshot->envelope(new JcsCanonicalizer()));
        $proof = $this->activeProof();

        $response = $this->requestAs($proof, 'POST', self::COMPANY_CREATE, self::NEW_COMPANY);
        $body = self::json($response, 403);
        self::assertSame('tariff_feature_disabled', $body['error_code']);
        self::assertSame('org.holding_mode', $body['feature_key']);
        self::assertSame('base:plan', $body['required_slot']);
        self::assertNotEmpty($body['upgrade_hint']);
        self::assertFalse($this->admin->table('org.org_companies')->where('name', self::NEW_COMPANY['name'])->exists());

        $this->inRole($proof, function (): void {
            try {
                $this->app->make(AccessPipelinePort::class)->prepare('cns.estimate.view', ['id'],
                    feature: 'vert.construction.enabled', collection: true);
                self::fail('The owner crossed the unpurchased construction gate.');
            } catch (WireError $error) {
                self::assertSame([403, 'tariff_feature_disabled'], [$error->status, $error->errorCode]);
            }
        });
    }

    #[Group('e2e')]
    #[Group('pg-integration')]
    public function test_tenant_cache_tampering_and_signed_expiry_fail_closed_during_control_plane_outage(): void
    {
        $this->startSecurity();
        $this->addOwnerAuthority();
        // Keep the genuine signing and HTTP transport, with a localhost sinkhole for the outage.
        $protocol = (new WireFixture())->protocol();
        $this->app->instance(WireProtocol::class, $protocol);
        $this->app->instance(WireClient::class, new WireClient($protocol,
            new CurlWireTransport(['control-plane' => 'http://127.0.0.1:1'], curl_init(...), curl_exec(...)),
            $this->app['db']->getConnections(...)));
        $current = $this->signedPolicy(new DateTimeImmutable(), 'enterprise', ['org.holding_mode' => true]);
        $this->writeSnapshot($current, tamper: true);
        $this->accessProblem($this->requestAs($this->activeProof(), 'POST', self::COMPANY_CREATE, self::NEW_COMPANY), 403, 'entitlement_unverifiable');

        // Only this test's prefixed single-flight key is removed between the probes.
        $this->redis()->del('ent:refresh:'.self::ACCOUNT);
        $expired = $this->signedPolicy(new DateTimeImmutable('-901 seconds'), 'enterprise', ['org.holding_mode' => true]);
        $this->writeSnapshot($expired);
        $this->accessProblem($this->requestAs($this->activeProof(), 'GET', '/api/v1/access/explain?capability=org.company.create'), 503, 'entitlement_snapshot_stale');
        self::assertFalse($this->admin->table('org.org_companies')->where('name', self::NEW_COMPANY['name'])->exists());
    }

    #[Group('e2e')]
    #[Group('pg-integration')]
    public function test_interactive_role_is_fenced_after_revocation_and_deactivation_and_cannot_escalate(): void
    {
        $this->startSecurity();
        $this->allowRoleAdministration();
        $proof = $this->activeProof();
        self::json($this->requestAs($proof, 'GET', self::ROLES), 200);

        $owner = UuidV7::generate();
        $this->admin->table('access.acc_roles')->insert([
            'id' => $owner, 'code' => 'company_owner', 'name' => 'Owner', 'is_system' => true,
            'scope_ceiling' => 'holding_all', 'hierarchy_rank' => 10,
        ]);
        $this->accessProblem($this->requestAs($proof, 'POST', '/api/v1/access/assignments',
            ['user_id' => $this->member, 'role_id' => $owner]), 403, 'hierarchy_rank_escalation_forbidden');
        $this->accessProblem($this->request('POST', self::SWITCH, principal: 'api_key'), 403, 'role_switch_forbidden_for_api_key');

        $this->admin->table('org.org_users')->where('id', self::ACTOR)->update(['seat_state' => 'deactivated']);
        self::json($this->requestAs($proof, 'GET', self::ROLES), 403);
        $this->admin->table('org.org_users')->where('id', self::ACTOR)->update(['seat_state' => 'active']);
        self::json($this->requestAs($this->activeProof(), 'GET', self::ROLES), 200);
        $assignment = $this->session()->value('assignment_id');
        $this->admin->table('access.acc_user_role_assignments')->where('id', $assignment)->update(['revoked_at' => now()]);
        $this->accessProblem($this->requestAs($proof, 'GET', self::ROLES), 403, 'role_inactive');
    }

    #[Group('e2e')]
    #[Group('pg-integration')]
    public function test_control_plane_admits_a_real_pinned_api_key_and_signed_oauth_assertion(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $identity): void {
            $actor = $identity->identity();
            $account = $identity->account($actor, 'p37-channel-admission');
            $token = $identity->app->make(PersonalAccessTokens::class)->issue(
                $actor, $account['account'], $account['company'], self::ROLE, 'P3.7 admission', ['identity.me'], 300,
            );
            $pat = ['Authorization' => 'Bearer '.$token['token']];
            $me = self::json($identity->call('GET', '/api/v1/auth/me', headers: $pat, spa: false), 200);
            self::assertSame($actor, $me['identity_id']);
            self::assertSame($account['account'], $me['account_id']);
            self::assertSame($account['company'], $me['company_id']);
            self::assertSame(self::ROLE, $me['active_role_id']);
            $this->accessProblem($identity->call('POST', self::SWITCH,
                ['company_id' => $account['company'], 'role_id' => UuidV7::generate()], $pat, spa: false),
                403, 'role_switch_forbidden_for_api_key');
            self::json($identity->call('GET', '/api/v1/auth/me',
                headers: ['Authorization' => 'Bearer flx_pat_'.bin2hex(random_bytes(32))], spa: false), 401);

            $identity->login();
            $session = self::json($identity->call('POST', '/api/v1/auth/switch-account', ['account_id' => $account['account']],
                ['Idempotency-Key' => $account['account']]), 200);
            $assertion = $session['assertion'];
            $audience = ['X-Account-Id' => $account['account']];
            $me = self::json($identity->call('GET', '/api/v1/auth/me',
                headers: $audience + ['Authorization' => 'Bearer '.$assertion], spa: false), 200);
            self::assertSame($actor, $me['identity_id']);
            self::assertSame($account['account'], $me['account_id']);

            [$header, $payload, $signature] = explode('.', $assertion);
            $signature[0] = $signature[0] === 'A' ? 'B' : 'A';
            self::json($identity->call('GET', '/api/v1/auth/me', headers: $audience + [
                'Authorization' => 'Bearer '.$header.'.'.$payload.'.'.$signature,
            ], spa: false), 401);
        });
    }

    #[Group('e2e')]
    #[Group('pg-integration')]
    public function test_admitted_principals_are_fenced_by_their_own_tenant_role_sessions(): void
    {
        $this->startSecurity();
        $this->allowRoleAdministration();
        $spa = $this->activeProof();
        $token = UuidV7::generate();
        $assignment = UuidV7::generate();
        $this->admin->table('access.acc_user_role_assignments')->insert([
            'id' => $assignment, 'company_id' => self::COMPANY, 'principal_type' => 'api_key',
            'principal_id' => $token, 'role_id' => self::ROLE, 'is_default' => true,
        ]);
        $apiKey = $this->seedChannelRoleSession('api_key', 'api_key', $token, $assignment, $spa);
        self::json($this->requestAs($apiKey, 'GET', self::ROLES), 200);
        $this->accessProblem($this->requestAs($apiKey, 'POST', self::SWITCH, ['company_id' => self::COMPANY, 'role_id' => self::ROLE]),
            403, 'role_switch_forbidden_for_api_key');

        $oauth = $this->seedChannelRoleSession('assertion', 'oauth_token', self::ACTOR, $this->session()->value('assignment_id'), $spa);
        self::json($this->requestAs($oauth, 'GET', self::ROLES), 200);
        self::assertSame(1, $this->admin->table('access.acc_active_role_sessions')->where('session_key', $oauth->sessionKey)
            ->update(['expires_at' => now()->subSecond()]));
        $this->accessProblem($this->requestAs($oauth, 'GET', self::ROLES), 403, 'role_inactive');
    }

    private function seedChannelRoleSession(string $type, string $channel, string $principal, string $assignment, OrgAccessProof $spa): OrgAccessProof
    {
        $session = hash('sha256', UuidV7::generate());
        $this->admin->table('access.acc_active_role_sessions')->insert([
            'session_key' => $session, 'company_id' => self::COMPANY, 'channel' => $channel,
            'principal_type' => $type === 'api_key' ? 'api_key' : 'user', 'principal_id' => $principal,
            'active_role_id' => self::ROLE, 'assignment_id' => $assignment, 'bound_role_revision' => $spa->roleRevision,
            'session_epoch' => 1, 'expires_at' => now()->addMinutes(15),
        ]);
        $epoch = $this->admin->table('access.acc_epoch_fence')->where('principal_id', $principal)
            ->where('company_id', self::COMPANY)->value('access_epoch');
        self::assertNotNull($epoch);

        return new OrgAccessProof(self::ACCOUNT, self::COMPANY, self::ACTOR, self::ROLE, $type, $principal,
            (int) $epoch, $spa->policyEpoch, $spa->orgEpoch, $spa->effectivePermissions, ['access.role.view'],
            sessionEpoch: 1, roleRevision: $spa->roleRevision, sessionKey: $session);
    }

    #[Group('e2e')]
    #[Group('pg-integration')]
    public function test_real_spa_login_matches_email_case_insensitively(): void
    {
        IdentityFeatureHarness::with(function (IdentityFeatureHarness $identity): void {
            $id = $identity->identity('matrix.accountant@example.test');
            $account = $identity->account($id, 'p37-identity');
            $loggedIn = $identity->login('MATRIX.Accountant@EXAMPLE.TEST');
            self::assertSame($id, $loggedIn['identity_id']);
            self::assertArrayHasKey('flexcrm_session', $identity->cookies);
            $reply = self::json($identity->call('POST', '/api/v1/auth/switch-account', ['account_id' => $account['account']],
                ['Idempotency-Key' => $account['account']]), 200);
            $claims = $identity->app->make(Ed25519AssertionIssuer::class)->verify($reply['assertion'], $account['account'], time());
            self::assertSame($id, $claims['sub']);
            self::assertSame($account['account'], $claims['aud']);
        });
    }

    #[Group('e2e')]
    #[Group('pg-integration')]
    public function test_tariffler_local_block_publishes_policy_epoch_and_denies_the_next_request(): void
    {
        LivePolicyEpochProbe::run();
    }

    private function addOwnerAuthority(): void
    {
        $this->admin->table('access.acc_roles')->where('id', self::ROLE)->update(['code' => 'company_owner']);
        $this->putGrant(self::ROLE, 'org.company.create');
        $this->putGrant(self::ROLE, 'cns.estimate.view');
    }

    private function signedPolicy(DateTimeImmutable $issued, string $tier, array $features): SignedSnapshot
    {
        $directory = sys_get_temp_dir().'/p37-keys-'.bin2hex(random_bytes(16));
        self::assertTrue(mkdir($directory, 0700));
        $this->keyDirectories[] = $directory;
        $key = sodium_crypto_sign_keypair();
        try {
            file_put_contents($directory.'/keys.json', json_encode(['keys' => [
                'p37-policy' => ['status' => 'active', 'public_key' => base64_encode(sodium_crypto_sign_publickey($key))],
            ]], JSON_THROW_ON_ERROR));
            $this->app['config']->set('org_structure.entitlement_public_keys', $directory);
            $this->app->forgetInstance(Ed25519SnapshotVerifier::class);
            $policy = new SnapshotPolicy('active', 'none', $tier === 'solo' ? 'single' : 'holding', null,
                ['base:plan' => ['state' => 'active', 'plan_version' => $tier.'@1']], $features, []);
            return (new Ed25519SnapshotSigner(new JcsCanonicalizer()))->sign(self::ACCOUNT, 1, $issued, $policy,
                'p37-policy', sodium_crypto_sign_secretkey($key));
        } finally {
            sodium_memzero($key);
        }
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->keyDirectories as $directory) {
                if (is_file($directory.'/keys.json')) {
                    unlink($directory.'/keys.json');
                }
                rmdir($directory);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function writeSnapshot(SignedSnapshot $snapshot, bool $tamper = false): void
    {
        $fields = $snapshot->provisioningFields();
        $claims = $snapshot->claims();
        $signature = $fields['signature'];
        if ($tamper) {
            $signature[0] = $signature[0] === '0' ? '1' : '0';
        }
        self::assertSame(1, $this->admin->table('org.org_entitlement_cache')->where('account_id', self::ACCOUNT)->update([
            'policy_epoch' => $claims->policy_epoch, 'base_plan_version' => $claims->slots->{'base:plan'}->plan_version,
            'org_mode' => $claims->org_mode, 'payload_jcs' => $fields['payload'], 'payload_json' => $fields['payload'],
            'key_id' => $fields['key_id'], 'ed25519_sig' => $signature, 'issued_at' => $fields['issued_at'],
            'expires_at' => $fields['expires_at'], 'stale_until' => $fields['stale_until'],
        ]));
    }
}

final class LivePolicyEpochProbe
{
    private const string FEATURE = 'vert.construction.enabled';
    private const string CHANNEL = 'entitlements.policy_epoch.bumped';

    public static function run(): void
    {
        $root = dirname(__DIR__, 5);
        require_once $root.'/apps/control-plane/tests/Feature/Provisioning/ProvisionSagaIdempotencyTest.php';
        require_once $root.'/tools/provision-sim/src/TariffAndRoleProbe.php';
        require_once $root.'/tools/provision-sim/src/ProvisionSimTeardown.php';
        require_once $root.'/tools/provision-sim/src/DirectPdoRlsProbe.php';

        $fixture = ProvisioningPgFixture::open(liveEntitlements: true);
        $app = $fixture->app;
        $registry = new PresetRegistry();
        $preset = $registry->get('holding_construction_ent');
        $tag = bin2hex(random_bytes(6));
        $command = $registry->buildCommandPayload($preset, $preset['accounts'][0], UuidV7::generate(), 'p37:'.$tag, $tag);
        $redis = $app->make('redis')->connection('central');
        $database = $accountId = null;
        $publicDirectory = $fixture->keys->directory.'/public';
        try {
            Assert::assertStringStartsWith('7.', $redis->command('info', ['server'])['redis_version']);
            $config = $app->make('config');
            $runtime = $config->get('database.connections.control_plane');
            $config->set('database.connections.central', $runtime);
            $config->set('database.connections.p37_keys', array_replace($runtime, [
                'username' => 'cp_maintenance', 'password' => self::required('FLEXCRM_DB_PASSWORD_CP_MAINTENANCE'),
            ]));
            $config->set('tariffler.snapshot_signer.keys_dir', $fixture->keys->directory);
            self::registerSigningKey($fixture->keys->directory, $publicDirectory, $app['db']->connection('p37_keys'));
            $app->make(TariffCatalogSeeder::class)->seed();
            $admission = $fixture->admit($command);
            Assert::assertSame(1, $fixture->watchdog()->tick(id: $admission['saga_id']));
            $receipt = $fixture->status($admission['saga_id']);
            Assert::assertSame('COMPLETED', $receipt['state']);
            $database = $receipt['db_name'];
            $accountId = $receipt['account_id'];
            $db = $app['db']->connection('central');
            $account = ProvisionSimTeardown::account($db, $accountId);
            $cluster = $config->get('provisioning.clusters.'.$account->cluster_id);
            $role = UuidV7::generate();
            $proof = new OrgAccessProof($accountId, $receipt['primary_company_id'], $account->owner_identity_id, $role, 'assertion',
                $account->owner_identity_id, 1, 1, 1, ['cns.estimate.view']);
            $space = $config->get('tariffler.space_id');

            $probe = new TariffAndRoleProbe();
            $evidence = $probe->inTenant($root, $db, $account, $cluster, function (ProvisionSimTenantHttp $http) use ($app, $db, $space, $proof, $redis, $publicDirectory): array {
                $http->app['config']->set('org_structure.entitlement_public_keys', $publicDirectory);
                $check = static fn (Application $crm) => $crm->make(TariffGatePort::class)
                    ->requireFeature($proof->accountId, self::FEATURE, true, $proof->policyEpoch);
                Assert::assertSame(1, $http->within($proof, 'company_owner', $check)->policyEpoch);
                $event = self::observe($redis, $app['config']->get('database.redis.central'), $proof->accountId,
                    static fn () => self::asApp($app, static fn () => self::block($app, $db, $space, $proof->accountId)));
                Assert::assertSame(2, $event['policy_epoch']);
                Assert::assertContains(self::FEATURE, $event['blocked_features']);
                Assert::assertSame('1', $redis->get('ent:kill:v1:'.$proof->accountId.':'.self::FEATURE));

                try {
                    $http->within($proof, 'company_owner', $check);
                    Assert::fail('The already running tenant accepted a blocked construction feature.');
                } catch (WireError $error) {
                    Assert::assertSame([403, 'tariff_feature_disabled'], [$error->status, $error->errorCode]);
                }

                return ['blocked' => true];
            });
            Assert::assertTrue($evidence['blocked']);
        } finally {
            try {
                if ($database !== null && $accountId !== null) {
                    foreach (['snap', 'epoch', 'kill-index', 'published'] as $name) {
                        $redis->del('ent:'.$name.':v1:'.$accountId);
                    }
                    $redis->del('ent:kill:v1:'.$accountId.':'.self::FEATURE, 'ent:refresh:'.$accountId);
                    $app['db']->purge('central');
                    $app['db']->purge('p37_keys');
                    ProvisionSimTeardown::dropAccount($app, $fixture->db,
                        TestGuardConfig::forPrefix('flexcrm'), $accountId, $database);
                }
            } finally {
                foreach ([$publicDirectory.'/keys.json', $fixture->keys->directory.'/keys.json'] as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
                if (is_dir($publicDirectory)) {
                    rmdir($publicDirectory);
                }
                $fixture->close();
            }
        }
    }

    private static function block(Application $app, PostgresConnection $db, string $space, string $id): void
    {
        $subject = new Ref('flexcrm', 'account', $id);
        $source = new Ref('flexcrm', 'service', 'qualification');
        $feature = $db->table('entitlements.trf_features')->where('space_id', $space)->where('feature_key', self::FEATURE)->value('id');
        $now = CommandJournal::now($db);
        $key = 'p37:construction:'.$id;
        $action = OverrideAction::LocalBlock;
        $input = SetOverride::input($subject, $feature, $action, $now, null, $source, $source);
        $kind = SetOverride::ACTION;
        $proof = new AdminProof($source, $source, $space, $kind, $key, $key,
            AdminProof::digest($source, $source, $space, $kind, $key, $key, 0, $input), $now->modify('+30 seconds'));
        $result = $app->make(AccountOverrideService::class)->set(
            $id, $key, $feature, $action, $now, null, 0, $key, $proof, $source, $source,
        );
        Assert::assertNotNull($result->resultRef, $result->rejection ?? '');
        Assert::assertTrue($db->table('entitlements.trf_overrides')->where('space_id', $space)->where('override_key', $key)->exists());
    }

    private static function observe(RedisConnection $redis, array $route, string $account, Closure $publish): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        Assert::assertIsArray($pair);
        [$parent, $child] = $pair;
        $baseline = self::subscribers($redis);
        $pid = pcntl_fork();
        if ($pid === 0) {
            fclose($parent);
            try {
                $client = new \Redis();
                $client->connect($route['host'], (int) $route['port'], 2.0);
                $password = $route['password'] ?? '';
                if (is_string($password) && $password !== '') {
                    $client->auth($password);
                }
                $client->setOption(\Redis::OPT_READ_TIMEOUT, 10.0);
                $client->subscribe([self::CHANNEL], static function (\Redis $client, string $channel, string $message) use ($child, $account): void {
                    $event = json_decode($message, true, flags: JSON_THROW_ON_ERROR);
                    if (($event['account_id'] ?? null) === $account && ($event['policy_epoch'] ?? null) === 2) {
                        fwrite($child, $message."\n");
                        $client->unsubscribe([$channel]);
                    }
                });
            } catch (\Throwable $error) {
                fwrite($child, json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR)."\n");
            } finally {
                fclose($child);
                posix_kill(getmypid(), SIGKILL);
                exit(1);
            }
        }
        fclose($child);
        if ($pid < 1) {
            fclose($parent);
            throw new \RuntimeException('Could not start the policy-epoch subscriber.');
        }
        try {
            $deadline = hrtime(true) + 2_000_000_000;
            do {
                if (self::subscribers($redis) > $baseline) {
                    $publish();
                    stream_set_timeout($parent, 5);
                    $message = fgets($parent);
                    Assert::assertIsString($message, 'No policy_epoch Pub/Sub message was delivered.');

                    return json_decode($message, true, flags: JSON_THROW_ON_ERROR);
                }
                usleep(10_000);
            } while (hrtime(true) < $deadline);

            throw new \RuntimeException('The Redis policy-epoch subscriber did not attach.');
        } finally {
            fclose($parent);
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $status);
        }
    }

    private static function subscribers(RedisConnection $redis): int
    {
        $counts = $redis->command('pubsub', ['numsub', self::CHANNEL]);

        return (int) ($counts[self::CHANNEL] ?? $counts[1] ?? 0);
    }

    private static function registerSigningKey(string $mount, string $publicDirectory, Connection $db): void
    {
        $id = 'p37-live-policy';
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $pair = sodium_crypto_sign_seed_keypair($seed);
        try {
            $public = sodium_crypto_sign_publickey($pair);
            $file = $mount.'/keys.json';
            file_put_contents($file, json_encode(['active' => $id, 'keys' => [$id => base64_encode($seed)]], JSON_THROW_ON_ERROR));
            chmod($file, 0600);
            mkdir($publicDirectory, 0700);
            file_put_contents($publicDirectory.'/keys.json', json_encode(['keys' => [
                $id => ['status' => 'active', 'public_key' => base64_encode($public)],
            ]], JSON_THROW_ON_ERROR));
            $db->table('entitlements.cp_signing_keys')->insert([
                'key_id' => $id, 'purpose' => 'entitlement_snapshot', 'public_key_hex' => bin2hex($public),
                'secret_ref' => 'secret://p37-test/keys.json', 'status' => 'active', 'activated_at' => new DateTimeImmutable('-1 day'),
            ]);
        } finally {
            sodium_memzero($seed);
            sodium_memzero($pair);
        }
    }

    private static function asApp(Application $app, Closure $work): mixed
    {
        $previous = Container::getInstance();
        $facade = Facade::getFacadeApplication();
        try {
            Container::setInstance($app);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($app);

            return $work();
        } finally {
            Container::setInstance($previous);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($facade);
        }
    }

    private static function required(string $variable): string
    {
        $value = getenv($variable);
        Assert::assertIsString($value, $variable.' must be configured for acceptance.');
        Assert::assertNotSame('', $value);

        return $value;
    }
}
