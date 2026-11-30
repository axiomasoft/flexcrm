<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Tenancy;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Testing\TestGuardConfig;
use FlexCrm\Modules\GlobalIdentity\Application\Ed25519AssertionIssuer;
use FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityService;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\MembershipService;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use FlexCrm\Tools\ProvisionSim\PresetProjectionGenerator;
use FlexCrm\Tools\ProvisionSim\PresetRegistry;
use FlexCrm\Tools\ProvisionSim\ProvisionSimRunner;
use FlexCrm\Tools\ProvisionSim\ProvisionSimTeardown;
use FlexCrm\Tools\ProvisionSim\ProvisionSimVerifier;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

require_once dirname(__DIR__, 5).'/packages/testing/tests/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $root = dirname(__DIR__, 5);
    $map = [
        'FlexCrm\\Modules\\Provisioning\\Infrastructure\\ProvisioningWireCodec' => '/modules/control-plane/Provisioning/src/Presentation/Http/ProvisionAccountRequest.php',
        'FlexCrm\\Modules\\Provisioning\\Contracts\\ProvisioningProblem' => '/modules/control-plane/Provisioning/src/Contracts/ProvisionAccountCommand.php',
    ];
    if (isset($map[$class])) {
        require_once $root.$map[$class];

        return;
    }

    $prefixes = [
        'FlexCrm\\Tools\\ProvisionSim\\' => '/tools/provision-sim/src/',
        'FlexCrm\\DbVerify\\' => '/tools/db-verify/src/',
        'FlexCrm\\Modules\\Provisioning\\' => '/modules/control-plane/Provisioning/src/',
        'FlexCrm\\Modules\\GlobalIdentity\\' => '/modules/control-plane/GlobalIdentity/src/',
        'FlexCrm\\Modules\\OrgStructure\\' => '/modules/crm-core/OrgStructure/src/',
    ];
    foreach ($prefixes as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $root.$dir.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    }
});

/**
 * End-to-end verification of K1-K5, H1-H4, #38 and #40 using the canonical
 * cross_account_accountant simulation preset across 2 physical databases (acc_alpha + acc_beta).
 */
final class CrossAccountAccountantE2eTest extends TestCase
{
    #[Group('unit')]
    public function test_cross_account_accountant_preset_definition_and_drift_free_projection(): void
    {
        $registry = new PresetRegistry();
        $m1 = $registry->get('cross_account_accountant', PresetRegistry::PROFILE_M1_MVP);
        $full = $registry->get('cross_account_accountant', PresetRegistry::PROFILE_FULL);

        self::assertSame(2, $m1['db_count']);
        self::assertCount(2, $m1['accounts']);
        self::assertSame('pre_billing_stub', $m1['funding_mode']);
        self::assertSame('billium_ar', $full['funding_mode']);

        $shared = $m1['shared_actors'][0]['memberships'];
        self::assertSame('accountant_viewer', $shared['acc_alpha']['company_role']);
        self::assertSame('account_admin', $shared['acc_beta']['company_role']);

        $check = (new PresetProjectionGenerator($registry, dirname(__DIR__, 5).'/tools/provision-sim/presets'))
            ->check(PresetRegistry::PROFILE_M1_MVP);
        self::assertTrue($check['ok'], 'Preset JSON projections drifted from PresetRegistry.');
    }

    #[Group('unit')]
    public function test_all_presets_produce_valid_provision_account_commands(): void
    {
        $registry = new PresetRegistry();
        foreach ([PresetRegistry::PROFILE_M1_MVP, PresetRegistry::PROFILE_FULL] as $profile) {
            foreach ($registry->all($profile) as $presetName => $preset) {
                foreach ($preset['accounts'] as $idx => $spec) {
                    $payload = $registry->buildCommandPayload(
                        $preset,
                        $spec,
                        UuidV7::generate(),
                        'sim:'.$presetName.':'.$idx.':a1b2c3d4',
                        'a1b2c3d4-'.$idx,
                        true,
                    );
                    $canonical = ProvisioningWireCodec::canonical(json_encode($payload, JSON_THROW_ON_ERROR));
                    $command = ProvisioningWireCodec::fromCanonical($canonical);
                    self::assertSame($presetName, $command->scenarioPreset);
                    self::assertTrue($command->isSimResource);
                }
            }
        }
    }

    #[Group('pg-integration')]
    #[Group('e2e')]
    public function test_shared_identity_two_dbs_distinct_roles_switch_account_and_single_account_revocation(): void
    {
        $root = dirname(__DIR__, 5);
        $provisioned = (new ProvisionSimRunner($root, new PresetRegistry()))->run('cross_account_accountant');
        self::assertTrue($provisioned['ok']);
        self::assertCount(2, $provisioned['accounts']);
        [$alpha, $beta] = $provisioned['accounts'];
        $shared = $provisioned['shared_actors']['external_accountant'];
        $identity = $shared['identity_id'];
        $teardown = new ProvisionSimTeardown($root);

        try {
            self::assertNotSame($alpha['db_name'], $beta['db_name']);
            self::assertCount(3, $alpha['company_ids']);
            self::assertCount(8, $alpha['department_ids']);
            self::assertCount(1, $beta['company_ids']);
            self::assertCount(5, $beta['department_ids']);
            $app = ProvisionSimTeardown::bootControlPlane($root);
            $app->make('config')->set([
                'app.key' => 'base64:'.base64_encode(random_bytes(32)),
                'cache.default' => 'array',
                'cors.allowed_origins' => ['https://app.flex1.ru'],
                'sanctum.stateful' => ['app.flex1.ru'],
            ]);
            $app->register(GlobalIdentityServiceProvider::class);
            $app->instance(SignedIdentityTokens::class, ProvisionSimRunner::simulationSigner());
            $cpDb = $app->make('db')->connection('control_plane');
            $profile = $cpDb->table('identity.cp_identities')->where('id', $identity)->first(['primary_email', 'phone']);
            self::assertSame($shared['email'], $profile->primary_email);
            self::assertSame($shared['phone'], $profile->phone);
            self::assertEqualsCanonicalizing([$alpha['account_id'], $beta['account_id']],
                $cpDb->table('identity.cp_identity_accounts')->where('identity_id', $identity)
                    ->where('membership_status', 'active')->pluck('account_id')->all());

            $betaInvite = $shared['memberships']['acc_beta'];
            self::assertNotSame($shared['email'], $betaInvite['delivery_email']);
            $accepted = $cpDb->table('identity.cp_identities_invitations')->where('id', $betaInvite['invitation_id'])
                ->first(['accepting_identity', 'accepted_at']);
            self::assertSame($identity, $accepted->accepting_identity);
            self::assertNotNull($accepted->accepted_at);
            self::assertFalse($cpDb->table('identity.cp_identities')->where('primary_email', $betaInvite['delivery_email'])->exists());

            $password = bin2hex(random_bytes(24));
            self::assertSame(1, $cpDb->table('identity.cp_identities')->where('id', $identity)
                ->whereNull('password_hash')->update(['password_hash' => IdentityService::hash($password)]));
            $cookies = [];
            self::assertSame(204, $this->request($app, $cookies, 'GET', '/sanctum/csrf-cookie')->getStatusCode());
            $login = $this->request($app, $cookies, 'POST', '/api/v1/auth/login', [
                'email' => $shared['email'], 'password' => $password, 'device_name' => 'P2.8 acceptance',
            ]);
            self::assertSame(200, $login->getStatusCode(), (string) $login->getContent());
            self::assertSame($identity, self::body($login)['identity_id']);
            self::assertArrayHasKey('flexcrm_session', $cookies);
            $assertions = $app->make(Ed25519AssertionIssuer::class);
            $verifier = new ProvisionSimVerifier($root);

            foreach ([$alpha, $beta] as $result) {
                $accountId = $result['account_id'];
                $membership = $shared['memberships'][$result['account_key']];
                $account = ProvisionSimTeardown::account($cpDb, $accountId);
                ProvisionSimTeardown::clusterHost($app, $cpDb, TestGuardConfig::forPrefix('flexcrm'), $account->cluster_id);
                $cluster = $app->make('config')->get('provisioning.clusters.'.$account->cluster_id);
                $cloner = $app->make(TenantDatabaseCloner::class);
                $maintenance = $cloner->tenant($account, 'maintenance');
                $orgEpoch = $this->assertTenantIdentity($maintenance, $accountId, $membership, $shared);
                $maintenance = null;
                $reply = $this->switchAccount($app, $cookies, $accountId);
                self::assertSame(200, $reply->getStatusCode(), (string) $reply->getContent());
                $body = self::body($reply);
                self::assertSame($accountId, $body['account_id']);
                self::assertSame($membership['company_id'], $body['company_id']);

                $authenticate = function (string $credential) use ($assertions, $accountId, $identity): array {
                    $claims = $assertions->verify($credential, $accountId, time());
                    self::assertSame($identity, $claims['sub']);

                    return $claims;
                };
                $read = $verifier->tenantRead($cpDb, $account, $cluster, $membership['company_id'], $orgEpoch, $body['assertion'],
                    $authenticate, $membership['role_id'], $membership['company_role']);
                self::assertSame(200, $read['status'], json_encode($read['body'], JSON_THROW_ON_ERROR));
                self::assertSame(0, $read['cp_queries']);
                // Alpha's other two holding companies and every company from the other DB must be absent.
                self::assertSame([$membership['company_id']], array_column($read['body']['data'], 'id'));
            }

            $before = hrtime(true);
            $revoked = $app->make(MembershipService::class)->revoke(
                $identity, $alpha['account_id'], 'member_removed',
                '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            );
            self::assertGreaterThan(1, $revoked['revocation_epoch']);
            $denied = $this->switchAccount($app, $cookies, $alpha['account_id']);
            $allowed = $this->switchAccount($app, $cookies, $beta['account_id']);
            self::assertSame(403, $denied->getStatusCode(), (string) $denied->getContent());
            self::assertSame('membership_revoked', self::body($denied)['error_code']);
            self::assertSame(200, $allowed->getStatusCode(), (string) $allowed->getContent());
            self::assertSame($identity, $assertions->verify(self::body($allowed)['assertion'], $beta['account_id'], time())['sub']);
            self::assertLessThanOrEqual(30_000_000_000, hrtime(true) - $before);
        } finally {
            try {
                $teardown->teardown($alpha['account_id'], $alpha['db_name']);
            } finally {
                $teardown->teardown($beta['account_id'], $beta['db_name']);
            }
        }
    }

    private function assertTenantIdentity(PDO $pdo, string $accountId, array $membership, array $shared): int
    {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                pg_catalog.set_config('flexcrm.actor_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'system', true)")
                ->execute([$accountId, $shared['identity_id']]);
            $query = $pdo->prepare("SELECT u.id, u.email, u.phone, s.value_json->>'role_code' AS role
                FROM org.org_users u JOIN org.org_settings s ON s.user_id = u.id
                WHERE u.id = ? AND s.company_id = ? AND s.setting_key = 'sim.account_role'");
            $query->execute([$shared['identity_id'], $membership['company_id']]);
            self::assertSame(
                ['id' => $shared['identity_id'], 'email' => $shared['email'], 'phone' => $shared['phone'], 'role' => $membership['company_role']],
                $query->fetch(PDO::FETCH_ASSOC),
            );
            if ($membership['invitation_id'] !== null) {
                $query = $pdo->prepare('SELECT delivery_email, status, accepted_by_identity_id FROM org.org_invitations WHERE id = ?');
                $query->execute([$membership['invitation_id']]);
                self::assertSame(['delivery_email' => $membership['delivery_email'], 'status' => 'accepted',
                    'accepted_by_identity_id' => $shared['identity_id']], $query->fetch(PDO::FETCH_ASSOC));
            }

            return (int) $pdo->query('SELECT hierarchy_epoch FROM org.org_tree_meta WHERE id = 1')->fetchColumn();
        } finally {
            $pdo->rollBack();
        }
    }

    private function switchAccount(Application $app, array &$cookies, string $accountId): Response
    {
        return $this->request($app, $cookies, 'POST', '/api/v1/auth/switch-account', ['account_id' => $accountId],
            ['HTTP_IDEMPOTENCY_KEY' => UuidV7::generate()]);
    }

    private function request(Application $app, array &$cookies, string $method, string $path, array $body = [], array $headers = []): Response
    {
        $app->make('auth')->forgetGuards();
        $app->make('session')->forgetDrivers();
        $app->make('cookie')->flushQueuedCookies();
        $request = Request::create('https://id.flex1.ru'.$path, $method, [], $cookies, [], $headers + [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'https://app.flex1.ru',
            'HTTP_X_XSRF_TOKEN' => $cookies['XSRF-TOKEN'] ?? '',
        ], json_encode($body, JSON_THROW_ON_ERROR));
        $kernel = $app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($cookies[$cookie->getName()]);
            } else {
                $cookies[$cookie->getName()] = $cookie->getValue();
            }
        }

        return $response;
    }

    private static function body(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
