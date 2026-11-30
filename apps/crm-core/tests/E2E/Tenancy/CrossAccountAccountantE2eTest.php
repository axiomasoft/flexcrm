<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Tenancy;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\IdentityProblem;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\MembershipService;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningWireCodec;
use FlexCrm\Tools\ProvisionSim\PresetProjectionGenerator;
use FlexCrm\Tools\ProvisionSim\PresetRegistry;
use FlexCrm\Tools\ProvisionSim\ProvisionSimRunner;
use FlexCrm\Tools\ProvisionSim\ProvisionSimTeardown;
use FlexCrm\Tools\ProvisionSim\ProvisionSimVerifier;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Redis;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/testing/tests/bootstrap.php';

spl_autoload_register(static function (string $class): void {
    $root = dirname(__DIR__, 5);
    $map = [
        'FlexCrm\\Modules\\Provisioning\\Infrastructure\\ProvisioningWireCodec' => '/modules/control-plane/Provisioning/src/Presentation/Http/ProvisionAccountRequest.php',
        'FlexCrm\\Modules\\Provisioning\\Contracts\\ProvisioningProblem' => '/modules/control-plane/Provisioning/src/Contracts/ProvisionAccountCommand.php',
        'FlexCrm\\Modules\\GlobalIdentity\\Infrastructure\\IdentityProblem' => '/modules/control-plane/GlobalIdentity/src/Infrastructure/IdentityHttpErrors.php',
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
        $runner = new ProvisionSimRunner($root, new PresetRegistry());
        $provisioned = $runner->run('cross_account_accountant');
        self::assertTrue($provisioned['ok']);
        self::assertCount(2, $provisioned['accounts']);

        $alpha = $provisioned['accounts'][0];
        $beta = $provisioned['accounts'][1];
        $shared = $provisioned['shared_actors']['external_accountant'];
        $sharedIdentityId = (string) $shared['identity_id'];

        $verifier = new ProvisionSimVerifier($root);
        $teardown = new ProvisionSimTeardown($root);

        try {
            self::assertNotSame($alpha['db_name'], $beta['db_name']);
            self::assertNotSame($alpha['owner_identity_id'], $sharedIdentityId);
            self::assertNotSame($beta['owner_identity_id'], $sharedIdentityId);

            foreach ([$alpha['account_id'], $beta['account_id']] as $accId) {
                $v = $verifier->verify((string) $accId);
                self::assertTrue($v['ok'], implode('; ', $v['rls_failures']));
                self::assertSame(0, $v['public_extra_objects']);
                self::assertTrue($v['binding_verified']);
                self::assertSame(0, $v['cp_hotpath_queries']);
            }

            // Confirm distinct L2 roles persisted inside acc_alpha vs acc_beta for the SAME global identity ID (H1).
            $alphaRole = $this->readAccountRole((string) $alpha['db_name'], (string) $alpha['account_id'], $sharedIdentityId);
            $betaRole = $this->readAccountRole((string) $beta['db_name'], (string) $beta['account_id'], $sharedIdentityId);
            self::assertSame('accountant_viewer', $alphaRole);
            self::assertSame('account_admin', $betaRole);

            $cpApp = require $root.'/apps/control-plane/bootstrap/app.php';
            $cpApp->make(ConsoleKernel::class)->bootstrap();
            $cpDb = $cpApp->make('db')->connection('control_plane');
            $memberships = $cpApp->make(MembershipService::class);

            // K3: Both acc_alpha and acc_beta are switchable via single global identity before revocation.
            $alphaActive = $memberships->activeAccount($cpDb, $sharedIdentityId, (string) $alpha['account_id']);
            $betaActive = $memberships->activeAccount($cpDb, $sharedIdentityId, (string) $beta['account_id']);
            self::assertSame('active', $alphaActive->route_state);
            self::assertSame('active', $betaActive->route_state);

            // H3: Distinct global identity count for Elena Smirnova email is strictly 1 (zero auto-merge bugs).
            $identityMatches = $cpDb->table('identity.cp_identities')
                ->whereRaw('email_normalized = pg_catalog.lower(pg_catalog.btrim(?))', [(string) $shared['email']])
                ->whereNull('deleted_at')
                ->count();
            self::assertSame(1, $identityMatches);

            // K5: Revoke Elena's membership in acc_alpha ONLY and assert 403 / revocation epoch bump <= 30s,
            // while acc_beta remains active and queryable with 0 CP queries on hot path.
            $start = hrtime(true);
            $trace = '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
            $revoked = $memberships->revoke($sharedIdentityId, (string) $alpha['account_id'], 'member_removed', $trace);
            self::assertGreaterThan(1, $revoked['revocation_epoch']);
            try {
                Redis::connection('redis-central')->publish('identity:account-revocations', json_encode([
                    'account_id' => $alpha['account_id'],
                    'identity_id' => $sharedIdentityId,
                    'revocation_epoch' => $revoked['revocation_epoch'],
                ], JSON_THROW_ON_ERROR));
            } catch (\Throwable) {
                // Central Redis pubsub hint is best-effort when running DB-focused verification without Redis daemon.
            }
            $elapsedSec = (hrtime(true) - $start) / 1e9;
            self::assertLessThanOrEqual(30.0, $elapsedSec);

            $deniedAlpha = false;
            try {
                $memberships->activeAccount($cpDb, $sharedIdentityId, (string) $alpha['account_id']);
            } catch (IdentityProblem $e) {
                $deniedAlpha = $e->status === 403;
            }
            self::assertTrue($deniedAlpha, 'Revoked acc_alpha membership must fail closed with HTTP 403.');

            // Confirm acc_beta stays active (K5: account-scoped revocation does not lock out unrelated accounts).
            $betaStillActive = $memberships->activeAccount($cpDb, $sharedIdentityId, (string) $beta['account_id']);
            self::assertSame('active', $betaStillActive->route_state);
            self::assertSame('account_admin', $this->readAccountRole((string) $beta['db_name'], (string) $beta['account_id'], $sharedIdentityId));
        } finally {
            $teardown->teardown((string) $alpha['account_id'], (string) $alpha['db_name']);
            $teardown->teardown((string) $beta['account_id'], (string) $beta['db_name']);
        }
    }

    private function readAccountRole(string $dbName, string $accountId, string $identityId): string
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = getenv('DB_PORT') ?: '5432';
        $sslmode = getenv('DB_SSLMODE') ?: 'disable';
        $fallback = getenv('TEST_PGPASSWORD') !== false ? (string) getenv('TEST_PGPASSWORD') : (getenv('DB_PASSWORD') ?: '');
        $pass = getenv('FLEXCRM_ROLE_PASSWORD_CRM_CORE_RUNTIME') ?: $fallback;

        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, $port, $dbName, $sslmode), 'crm_core_runtime', $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->beginTransaction();
        try {
            $pdo->prepare("SELECT pg_catalog.set_config('flexcrm.account_id', ?, true), pg_catalog.set_config('flexcrm.actor_id', ?, true), pg_catalog.set_config('flexcrm.company_mode', 'holding_all', true)")
                ->execute([$accountId, $identityId]);
            $stmt = $pdo->prepare("SELECT value_json->>'role_code' FROM org.org_settings WHERE scope_level = 'user' AND user_id = ?::uuid AND setting_key = 'sim.account_role'");
            $stmt->execute([$identityId]);
            $role = (string) $stmt->fetchColumn();
            $pdo->rollBack();

            return $role;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
