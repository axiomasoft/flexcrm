<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\E2E\Tenancy;

use FlexChassis\Testing\TestGuardConfig;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
use FlexCrm\Tools\ProvisionSim\DirectPdoRlsProbe;
use FlexCrm\Tools\ProvisionSim\PresetRegistry;
use FlexCrm\Tools\ProvisionSim\ProvisionSimRunner;
use FlexCrm\Tools\ProvisionSim\ProvisionSimTeardown;
use FlexCrm\Tools\ProvisionSim\ProvisionSimVerifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
 * Verifies physical PostgreSQL 19 RLS enforcement and InitPlan/Index query plans
 * using raw PDO connections (crm_core_runtime + crm_core_owner) bypassing Laravel ORM/Tenancy.
 */
final class DirectPdoRlsAndExplainTest extends TestCase
{
    #[Group('unit')]
    public function test_direct_pdo_probe_rejects_default_postgres_username(): void
    {
        $probe = new DirectPdoRlsProbe();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('explicit non-default PostgreSQL role');

        $probe->probeDatabase('acc_0194f3a000007000_sim_a1b2c3d4', [
            'host' => '127.0.0.1',
            'port' => '5432',
            'sslmode' => 'disable',
            'runtime_username' => 'postgres',
            'runtime_password' => '',
            'migrator_username' => 'crm_core_migrator',
            'migrator_password' => '',
        ], [
            'account_id' => '0194f3a0-0000-7000-8000-000000000001',
            'actor_id' => '0194f3a0-0000-7000-8000-000000000002',
        ]);
    }

    #[Group('pg-integration')]
    #[Group('e2e')]
    public function test_raw_pdo_rls_and_explain_initplan_across_runtime_and_owner_roles(): void
    {
        $root = dirname(__DIR__, 5);
        $runner = new ProvisionSimRunner($root, new PresetRegistry());
        $result = $runner->run('holding_construction_ent');
        self::assertTrue($result['ok']);

        $acc = $result['accounts'][0];
        $accountId = (string) $acc['account_id'];
        $dbName = (string) $acc['db_name'];

        try {
            $app = ProvisionSimTeardown::bootControlPlane($root);
            $cpDb = $app->make('db')->connection('control_plane');
            $account = ProvisionSimTeardown::account($cpDb, $accountId);
            $host = ProvisionSimTeardown::clusterHost($app, $cpDb, TestGuardConfig::forPrefix('flexcrm'), $account->cluster_id);
            $cloner = $app->make(TenantDatabaseCloner::class);
            ProvisionSimTeardown::assertPhysicalCluster($cloner, $cloner->management($account->cluster_id), $account);
            $cluster = $app->make('config')->get('provisioning.clusters.'.$account->cluster_id);

            $probe = new DirectPdoRlsProbe();
            $probeResult = $probe->probeDatabase($dbName, [
                'host' => $host,
                'port' => 5432,
                'sslmode' => $cluster['sslmode'] ?? 'verify-full',
                'runtime_username' => $cluster['runtime']['username'],
                'runtime_password' => $cluster['runtime']['password'],
                'migrator_username' => 'crm_core_migrator',
                'migrator_password' => DirectPdoRlsProbe::resolveRolePassword('crm_core_migrator', ProvisionSimTeardown::fallbackPassword()),
            ], [
                'account_id' => $accountId,
                'actor_id' => (string) $acc['owner_identity_id'],
                'company_a_id' => (string) $acc['company_ids']['company_alpha_build'],
                'company_b_id' => (string) $acc['company_ids']['company_beta_branch'],
                'department_a_id' => (string) $acc['department_ids']['yug_pmo'],
                'department_b_id' => (string) $acc['department_ids']['ural_site'],
            ]);

            self::assertTrue($probeResult['ok'], implode('; ', $probeResult['failures']));
            self::assertSame(0, $probeResult['rls_leaks']);
            self::assertTrue($probeResult['initplan_verified']);
            self::assertTrue($probeResult['index_scan_verified']);
            self::assertSame(0, $probeResult['subplan_count']);
            self::assertSame(['crm_core_runtime', 'crm_core_owner'], $probeResult['roles_probed']);
            foreach ($probeResult['empty_context_outcomes'] as $tables) {
                self::assertCount(9, $tables);
                foreach ($tables as $outcome) {
                    self::assertSame(0, $outcome['select_rows']);
                    self::assertSame('42501', $outcome['insert']['sqlstate']);
                }
            }
            self::assertSame(['org_departments', 'org_department_members'], array_keys($probeResult['explain_summary']));
            foreach ($probeResult['explain_summary'] as $plan) {
                self::assertTrue($plan['target_index_cond']);
                self::assertFalse($plan['target_seq_scan']);
                self::assertLessThan(5.0, $plan['execution_ms']);
            }

            $verifier = new ProvisionSimVerifier($root, $probe);
            $verified = $verifier->verify($accountId);
            self::assertTrue($verified['ok']);
            self::assertSame(0, $verified['public_extra_objects']);
            self::assertSame(0, $verified['rls_leaks']);
            self::assertTrue($verified['binding_verified']);
            self::assertTrue($verified['initplan_verified']);
            self::assertSame(0, $verified['cp_hotpath_queries']);
            self::assertTrue($verified['signup_key_idempotent']);
            self::assertTrue($verified['signup_key_conflict_409']);
        } finally {
            (new ProvisionSimTeardown($root))->teardown($accountId, $dbName);
        }
    }
}
