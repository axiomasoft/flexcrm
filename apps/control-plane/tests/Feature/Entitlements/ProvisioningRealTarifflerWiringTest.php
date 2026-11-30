<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Entitlements;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\ControlPlane\Tests\Feature\Provisioning\ProvisioningPgFixture;
use FlexCrm\ControlPlane\Tests\Feature\Provisioning\ProvisioningTestInput;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotExportService;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\PolicyEpochPublisher;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotStore;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\TarifflerAssignmentCommands;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\TarifflerSnapshotPolicy;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\OrgStructure\Infrastructure\Entitlements\TenantEntitlementCacheRepository;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeedingPort;
use FlexCrm\Modules\Provisioning\Infrastructure\TarifflerEntitlementSeedingAdapter;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Redis\Connections\Connection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;

require_once __DIR__.'/Ed25519SnapshotCryptoAndStalenessTest.php';
require_once dirname(__DIR__).'/Provisioning/ProvisionSagaIdempotencyTest.php';

#[Group('provisioning_pg')]
final class ProvisioningRealTarifflerWiringTest extends TestCase
{
    public function test_saga_seeds_native_slots_and_a_verified_tenant_cache_then_materializes_a_kill_switch(): void
    {
        $fixture = ProvisioningPgFixture::open();
        try {
            $app = $fixture->app;
            $root = dirname(__DIR__, 5);
            require_once $root.'/modules/control-plane/Entitlements/src/Infrastructure/EntitlementsServiceProvider.php';
            require_once $root.'/modules/control-plane/Provisioning/src/Infrastructure/TarifflerEntitlementSeedingAdapter.php';
            $app->register(EntitlementsServiceProvider::class);
            $manager = $app->make(DatabaseManager::class);
            $config = $app->make('config');
            $central = $config->get('database.connections.control_plane');
            $config->set('database.connections.central', $central);
            $config->set('database.connections.p32_keys', array_replace($central, [
                'username' => 'cp_maintenance', 'password' => $this->rolePassword('CP_MAINTENANCE'),
            ]));
            $config->set('tariffler.snapshot_signer.keys_dir', $fixture->keys->directory);
            $space = $config->get('tariffler.space_id');
            $centralDb = $manager->connection('central');
            $maintenance = $manager->connection('p32_keys');
            $app->make(TariffCatalogSeeder::class)->seed();

            $keyId = SnapshotTestKeys::KEY;
            $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
            $pair = sodium_crypto_sign_seed_keypair($seed);
            $public = sodium_crypto_sign_publickey($pair);
            $mount = $fixture->keys->directory.'/keys.json';
            file_put_contents($mount, json_encode(['active' => $keyId, 'keys' => [$keyId => base64_encode($seed)]], JSON_THROW_ON_ERROR));
            chmod($mount, 0600);
            sodium_memzero($seed);
            sodium_memzero($pair);
            $maintenance->table('entitlements.cp_signing_keys')->insert([
                'key_id' => $keyId, 'purpose' => 'entitlement_snapshot', 'public_key_hex' => bin2hex($public),
                'secret_ref' => 'secret://p32-test/keys.json', 'status' => 'active', 'activated_at' => new DateTimeImmutable('-1 day'),
            ]);

            $jcs = new JcsCanonicalizer();
            $signer = new Ed25519SnapshotSigner($jcs);
            $database = new CentralDatabase($manager);
            $store = new SnapshotStore($jcs);
            $redis = new SnapshotPublicationRecorder($centralDb);
            $publisher = new PolicyEpochPublisher($redis, $jcs, new NullLogger(), $database);
            $snapshots = new SnapshotExportService(
                $database, new TarifflerSnapshotPolicy($app->make(EntitlementReader::class), $app->make(CatalogStore::class)),
                $store, $signer, $publisher, $config,
            );
            $grant = static function (string $operation, string $account) use ($centralDb, $space): AuthorityGrant {
                $now = CommandJournal::now($centralDb);

                return new AuthorityGrant($space, $account, 'service', 'provisioning', 'decide', null, null,
                    1, 1, $now, $now->modify('+50 seconds'), hash('sha256', $operation));
            };
            $adapter = new TarifflerEntitlementSeedingAdapter(
                $database, $app->make(TariffCatalog::class), $store, $app->make(TarifflerAssignmentCommands::class),
                $snapshots, $publisher, $space, $grant,
            );
            $app->instance(EntitlementSeedingPort::class, $adapter);
            $body = $this->scenario();
            $admission = $fixture->admit($body);
            $account = $centralDb->table('provisioning.cp_provisioning_sagas')->where('id', $admission['saga_id'])->value('account_id');
            self::assertIsString($account);
            $this->seedAuthority($maintenance, $space, $account);

            self::assertSame(1, $fixture->watchdog()->tick(id: $admission['saga_id']));
            $completed = $fixture->status($admission['saga_id']);
            self::assertSame('COMPLETED', $completed['state']);
            self::assertSame(1, $fixture->physicalCount($completed['db_name']));
            $subject = new Ref('flexcrm', 'account', $account);
            $slots = $centralDb->table('entitlements.trf_assignment_revisions')->where('space_id', $space)
                ->whereRaw('subject_key = (?::jsonb)::text AND upper_inf(known)', [$subject->key()])->pluck('slot')->all();
            self::assertEqualsCanonicalizing(['plan', 'app:construction', 'addon:ai_pack'], $slots);
            self::assertSame(1, $centralDb->table('entitlements.trf_overrides')->where('space_id', $space)
                ->whereRaw('target_key = (?::jsonb)::text AND upper_inf(known)', [$subject->key()])->count());

            $config->set('database.connections.p32_tenant', array_replace($central, [
                'database' => $completed['db_name'], 'username' => 'crm_core_worker', 'password' => $this->rolePassword('CRM_CORE_WORKER'),
            ]));
            $tenant = $manager->connection('p32_tenant');
            $route = $centralDb->table('provisioning.cp_control_routes')->where('account_id', $account)->first();
            $scope = new ScopeContext(
                'flexcrm', $account, $route->incarnation, null, ScopeMode::System, [], null, null,
                SchemaSearchPath::from(['org', 'pg_temp']), extensionGucs: ['vaulter.tenant_id' => null], scopeGucNoun: 'company',
                binding: new TenantBindingExpectation('account:'.$account, $route->incarnation, $route->recovery_generation),
            );
            $cache = new TenantEntitlementCacheRepository(static fn () => [$tenant, $scope, $completed['db_name']]);
            $seeded = $cache->find($account);
            $publicDir = $fixture->keys->directory.'/public';
            mkdir($publicDir, 0700);
            file_put_contents($publicDir.'/keys.json', json_encode([
                'keys' => [$keyId => ['status' => 'active', 'public_key' => base64_encode($public)]],
            ], JSON_THROW_ON_ERROR));
            try {
                $verifier = new Ed25519SnapshotVerifier($jcs, new FileSecrets($publicDir), new NullLogger());
                $claims = $verifier->verify($account, $seeded->payload_jcs, $seeded->ed25519_sig, $seeded->key_id);
                self::assertSame(1, $claims->policy_epoch);
                self::assertTrue($claims->features->{'vert.construction.enabled'});
                self::assertSame('900719925474099300', $claims->limits->{'crm.deals.max'});

                $this->blockConstruction($app->make(SetOverride::class), $centralDb, $space, $subject);
                $next = $snapshots->export($grant($body['operation_id'], $account));
                $updated = $verifier->verify($account, $next->payload, $next->signature);
                self::assertSame(2, $updated->policy_epoch);
                self::assertFalse($updated->features->{'vert.construction.enabled'});
                self::assertContains('vert.construction.enabled', $redis->publications[1]['event']->blocked_features);
                self::assertSame(2, $centralDb->table('entitlements.cp_entitlement_outbox')->whereNotNull('published_at')->count());
                self::assertTrue($cache->store($account, $updated, $next->payload, $next->signature));
                self::assertFalse($cache->store($account, $claims, $seeded->payload_jcs, $seeded->ed25519_sig));
                self::assertSame(2, (int) $cache->find($account)->policy_epoch);
            } finally {
                unlink($publicDir.'/keys.json');
                rmdir($publicDir);
            }
            $this->exerciseCompensation($fixture, $centralDb, $maintenance, $space, $adapter);
        } finally {
            if (isset($manager)) {
                foreach (['p32_tenant', 'p32_keys', 'central'] as $name) {
                    $manager->purge($name);
                }
            }
            if (isset($mount)) {
                unlink($mount);
            }
            $fixture->close();
        }
    }

    private function exerciseCompensation(
        ProvisioningPgFixture $fixture, PostgresConnection $db, PostgresConnection $maintenance, string $space,
        TarifflerEntitlementSeedingAdapter $adapter,
    ): void {
        $body = $this->scenario();
        $admission = $fixture->admit($body);
        $saga = $db->table('provisioning.cp_provisioning_sagas')->where('id', $admission['saga_id']);
        $account = $saga->value('account_id');
        self::assertIsString($account);
        $this->seedAuthority($maintenance, $space, $account);
        $command = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
        $adapter->reserve($command, $account);
        $adapter->reserve($command, $account);
        self::assertSame(1, $db->table('entitlements.cp_entitlement_snapshots')->where('account_id', $account)->count());
        self::assertSame(1, $saga->update(['state' => 'COMPENSATING']));
        $adapter->release($command->operationId, $account);
        $adapter->release($command->operationId, $account);

        $subject = (new Ref('flexcrm', 'account', $account))->key();
        self::assertSame(0, $db->table('entitlements.trf_assignment_revisions')->where('space_id', $space)
            ->whereRaw('subject_key = (?::jsonb)::text AND upper_inf(known)', [$subject])->count());
        self::assertSame(0, $db->table('entitlements.trf_overrides')->where('space_id', $space)
            ->whereRaw('target_key = (?::jsonb)::text AND upper_inf(known)', [$subject])->count());
        self::assertSame(2, (int) $db->table('entitlements.cp_entitlement_epoch_heads')->where('account_id', $account)->value('policy_epoch'));
    }

    private function scenario(): array
    {
        $body = ProvisioningTestInput::payload();
        $body['scenario_preset'] = 'holding_construction_ent';
        $body['account']['org_mode'] = 'holding';
        $body['account']['initial_companies'] = [
            ['code' => 'holding', 'name' => 'Holding', 'kind' => 'holding_root', 'is_primary' => true],
            ['code' => 'builder', 'parent_code' => 'holding', 'name' => 'Builder', 'kind' => 'legal_entity'],
        ];
        $body['entitlements'] = [
            'base_plan_version' => 'holding_enterprise@2026-01', 'funding_mode' => 'pre_billing_stub',
            'vertical_slots' => ['app:construction'], 'addon_slots' => ['addon:ai_pack'],
            'quota_overrides' => (object) ['crm.deals.max' => '900719925474099300'],
        ];

        return $body;
    }

    private function seedAuthority(PostgresConnection $maintenance, string $space, string $account): void
    {
        $fields = [
            'space_id' => $space, 'authority_ref' => (new Ref('flexcrm', 'authority', 'global_identity'))->key(),
            'stream_scope_ref' => (new Ref('flexcrm', 'account', $account))->key(), 'epoch' => 1, 'observed_through' => 1,
            'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1',
        ];
        $maintenance->table('entitlements.trf_authority_heads')->insert([
            $fields + ['head_kind' => 'stream', 'scope_key' => '*'],
            $fields + ['head_kind' => 'subject', 'scope_key' => (new Ref('flexcrm', 'service', 'provisioning'))->key()],
        ]);
    }

    private function blockConstruction(SetOverride $override, PostgresConnection $db, string $space, Ref $account): void
    {
        $name = 'p32:construction:local-block';
        $source = new Ref('flexcrm', 'service', 'test-control-plane');
        $feature = $db->table('entitlements.trf_features')->where('space_id', $space)
            ->where('feature_key', 'vert.construction.enabled')->value('id');
        $now = CommandJournal::now($db);
        $input = SetOverride::input($account, $feature, OverrideAction::LocalBlock, $now, null, $source, $source);
        $proof = new AdminProof($source, $source, $space, SetOverride::ACTION, $name, $name,
            AdminProof::digest($source, $source, $space, SetOverride::ACTION, $name, $name, 0, $input), $now->modify('+30 seconds'));
        $result = $override->override(
            $space, $name, $account, $feature, OverrideAction::LocalBlock, $now, null, 0, $name, $proof, $source, $source,
        );
        self::assertNotNull($result->resultRef, $result->rejection ?? '');
    }

    private function rolePassword(string $role): string
    {
        $password = getenv('FLEXCRM_DB_PASSWORD_'.$role);
        self::assertIsString($password, 'Phase 10 requires passwords for the fixed PostgreSQL roles.');
        self::assertNotSame('', $password);

        return $password;
    }
}

final class SnapshotPublicationRecorder extends Connection
{
    public array $publications = [];

    public function __construct(private readonly PostgresConnection $database) {}

    public function createSubscription($channels, \Closure $callback, $method = 'subscribe')
    {
        throw new \LogicException('Unexpected Redis subscription.');
    }

    public function eval(string $script, int $keyCount, string ...$arguments): int
    {
        TestCase::assertSame(0, $this->database->transactionLevel());
        TestCase::assertStringContainsString("redis.call('PUBLISH', 'entitlements.policy_epoch.bumped'", $script);
        $this->publications[] = ['event' => json_decode($arguments[$keyCount + 3], flags: JSON_THROW_ON_ERROR)];

        return 1;
    }
}
