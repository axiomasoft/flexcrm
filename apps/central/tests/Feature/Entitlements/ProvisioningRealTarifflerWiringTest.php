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
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotExportService;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\AccountOverrideService;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\PolicyEpochPublisher;
use FlexCrm\Modules\Entitlements\Presentation\Snapshot\EntitlementsInternalWireController;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\TenantEntitlementCacheRepository;
use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepository;
use FlexCrm\Modules\Provisioning\Application\SagaStepExecutor;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeeder;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Domain\SagaState;
use FlexCrm\Modules\Provisioning\Infrastructure\PostCloneVerifier;
use FlexCrm\Modules\Provisioning\Infrastructure\PostgresProvisioningCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\TarifflerEntitlementSeedingAdapter;
use FlexCrm\Modules\Provisioning\Infrastructure\TenantDatabaseCloner;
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
use Tariffler\Core\Storage\CommandJournal;

require_once __DIR__.'/Ed25519SnapshotCryptoAndStalenessTest.php';
require_once dirname(__DIR__).'/Provisioning/ProvisionSagaIdempotencyTest.php';

#[Group('provisioning_pg')]
final class ProvisioningRealTarifflerWiringTest extends TestCase
{
    public function test_saga_seeds_native_slots_and_a_verified_tenant_cache_then_materializes_a_kill_switch(): void
    {
        $fixture = ProvisioningPgFixture::open(liveEntitlements: true);
        try {
            $app = $fixture->app;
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
            $database = new CentralDatabase($manager);
            self::assertSame($fixture->db, $database->verifiedControlPlane());
            self::assertNotSame($centralDb->getPdo(), $fixture->db->getPdo());
            $redis = new SnapshotPublicationRecorder($centralDb, $fixture->db);
            $publisher = new PolicyEpochPublisher($redis, $jcs, new NullLogger(), $database);
            $app->instance(PolicyEpochPublisher::class, $publisher);
            $snapshots = $app->make(SnapshotExportService::class);
            $routes = $app->make('router')->getRoutes();
            foreach ([
                'get_signed_snapshot' => 'internal/v1/entitlements/{accountId}/snapshot',
                'sync_snapshot' => 'internal/v1/entitlements/sync-snapshot',
                'assign_vertical_slot' => 'internal/v1/entitlements/assign-vertical-slot',
            ] as $operation => $uri) {
                self::assertSame($uri, $routes->getByName('cp.entitlements.'.$operation)?->uri());
            }
            self::assertInstanceOf(EntitlementsInternalWireController::class, $app->make(EntitlementsInternalWireController::class));
            $adapter = $app->make(EntitlementSeeder::class);
            self::assertInstanceOf(TarifflerEntitlementSeedingAdapter::class, $adapter);
            $body = $this->scenario();
            $funded = $body;
            $funded['entitlements']['funding_mode'] = 'billium_ar';
            try {
                $adapter->reserve(ProvisioningTestInput::decode(ProvisioningTestInput::json($funded)), SnapshotTestKeys::ACCOUNT);
                self::fail('M1 accepted the unavailable funding mode.');
            } catch (DomainProblem $problem) {
                self::assertSame('provisioning.funding_mode_unavailable', $problem->errorCode);
                self::assertSame('funding_mode_unavailable', $problem->legacyV1Code());
                self::assertFalse($problem->isRetryable());
            }
            $admission = $fixture->admit($body);
            $account = $centralDb->table('provisioning.cp_provisioning_sagas')->where('id', $admission['saga_id'])->value('account_id');
            self::assertIsString($account);

            // Activation requires the canonical route. The isolated cluster owns this clone until teardown.
            $before = $fixture->tenantDatabases();
            $fixture->awaitInitialLease($admission['saga_id']);
            self::assertSame(1, $fixture->watchdog()->tick(id: $admission['saga_id']));
            $completed = $fixture->status($admission['saga_id']);
            self::assertSame('COMPLETED', $completed['state']);
            $saga = $app->make(PostgresProvisioningCatalog::class)->refresh($admission['saga_id']);
            self::assertNotNull($saga);
            self::assertSame($account, $saga->accountId);
            $name = $this->verifyClone($fixture, $saga, simulated: false);
            self::assertSame([$name => $saga->payload['database_oid']], array_diff_assoc($fixture->tenantDatabases(), $before));
            self::assertSame($name, $completed['db_name']);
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
            self::assertNotNull($route);
            self::assertSame($name, $route->database_name);
            $resource = $app->make(ClusterPlacementRepository::class)->findResource($saga);
            self::assertSame(PostCloneVerifier::expected($resource), PostCloneVerifier::readMarker($tenant->getPdo()));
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

                $redis->available = false;
                $this->blockConstruction($app->make(AccountOverrideService::class), $centralDb, $space, $subject);
                $next = $snapshots->read($space, $account);
                $updated = $verifier->verify($account, $next->payload, $next->signature);
                self::assertSame(2, $updated->policy_epoch);
                self::assertFalse($updated->features->{'vert.construction.enabled'});
                self::assertSame(1, $centralDb->table('entitlements.cp_entitlement_outbox')->whereNull('published_at')->count());
                $redis->available = true;
                $publisher->drainPending();
                self::assertContains('vert.construction.enabled', $redis->publications[1]['event']->blocked_features);
                self::assertSame(2, $centralDb->table('entitlements.cp_entitlement_outbox')->whereNotNull('published_at')->count());
                self::assertTrue($cache->store($account, $updated, $next->payload, $next->signature));
                self::assertFalse($cache->store($account, $claims, $seeded->payload_jcs, $seeded->ed25519_sig));
                self::assertSame(2, (int) $cache->find($account)->policy_epoch);
                $this->exerciseRenewalAndCompensation($fixture, $centralDb, $space, $adapter, $snapshots, $public, $verifier);
            } finally {
                unlink($publicDir.'/keys.json');
                rmdir($publicDir);
            }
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

    private function verifyClone(ProvisioningPgFixture $fixture, ProvisioningSaga $saga, bool $simulated): string
    {
        $resource = $fixture->app->make(ClusterPlacementRepository::class)->findResource($saga);
        self::assertNotNull($resource);
        self::assertSame($fixture->cluster, $resource->cluster_id);
        self::assertSame('account:'.$saga->accountId, $resource->resource_ref);
        $hex = str_replace('-', '', $saga->accountId);
        $name = $simulated ? 'acc_'.substr($hex, 0, 16).'_sim_'.TenantDatabaseCloner::simulationRunId() : 'acc_'.$hex;
        self::assertSame($name, $resource->database_name);
        $oid = $saga->payload['database_oid'] ?? null;
        self::assertIsString($oid);
        self::assertSame($oid, $fixture->tenantDatabases()[$name] ?? null);
        if ($simulated) {
            $fixture->trackClone($name, $oid);
        }

        return $name;
    }

    private function exerciseRenewalAndCompensation(
        ProvisioningPgFixture $fixture, PostgresConnection $db, string $space,
        TarifflerEntitlementSeedingAdapter $adapter, SnapshotExportService $snapshots, string $public,
        Ed25519SnapshotVerifier $verifier,
    ): void {
        $body = $this->scenario();
        $body['is_sim_resource'] = true;
        $id = $fixture->admit($body)['saga_id'];
        $fixture->awaitInitialLease($id);
        $command = ProvisioningTestInput::decode(ProvisioningTestInput::json($body));
        $catalog = $fixture->app->make(PostgresProvisioningCatalog::class);
        $executor = $fixture->app->make(SagaStepExecutor::class);
        $saga = $catalog->claim($id);
        self::assertNotNull($saga);
        $lease = $saga->leaseOwner;
        self::assertNotNull($lease);
        $account = $saga->accountId;
        try {
            self::assertSame(SagaState::Received, $saga->state);
            $adapter->reserve($command, $account);
            $adapter->reserve($command, $account);
            self::assertSame(1, $db->table('entitlements.cp_entitlement_snapshots')->where('account_id', $account)->count());

            foreach ([SagaState::QuotaReserved, SagaState::ClusterSelected, SagaState::DbCloning, SagaState::PostCloneHardened] as $next) {
                self::assertTrue($executor->step($saga));
                $saga = $catalog->refresh($id);
                self::assertNotNull($saga);
                self::assertSame($lease, $saga->leaseOwner);
                self::assertSame($account, $saga->accountId);
                self::assertSame($next, $saga->state);
            }
            $this->verifyClone($fixture, $saga, simulated: true);
            $current = $snapshots->read($space, $account);
            $expired = $this->expireSnapshot($fixture, $db, $current, $public);
            $fresh = $adapter->snapshot($command, $account);
            self::assertNotSame($expired->signature, $fresh['signature']);
            $renewed = $verifier->verify($account, $fresh['payload'], $fresh['signature'], $fresh['key_id']);
            self::assertSame(1, $renewed->policy_epoch);
            self::assertSame($current->claims()->policy_digest, $renewed->policy_digest);
            self::assertSame($fresh['issued_at'], $renewed->issued_at);
            self::assertGreaterThan($expired->claims()->issued_at, $renewed->issued_at);
            self::assertSame(1, (int) $db->table('provisioning.cp_accounts')->where('id', $account)->value('policy_epoch'));

            $placements = $fixture->app->make(ClusterPlacementRepository::class);
            self::assertTrue($placements->advanceSaga($saga, SagaState::Compensating));
            $saga = $catalog->refresh($id);
            self::assertNotNull($saga);
            self::assertSame(SagaState::Compensating, $saga->state);
            self::assertSame($lease, $saga->leaseOwner);
            $this->assertReleaseRequiresTx0($fixture->db, $adapter, $command->operationId, $account);
            $adapter->release($command->operationId, $account);
            $commands = $db->table('entitlements.trf_commands')->count();
            $adapter->release($command->operationId, $account);
            self::assertSame($commands, $db->table('entitlements.trf_commands')->count());

            $subject = (new Ref('flexcrm', 'account', $account))->key();
            self::assertSame(0, $db->table('entitlements.trf_assignment_revisions')->where('space_id', $space)
                ->whereRaw('subject_key = (?::jsonb)::text AND upper_inf(known)', [$subject])->count());
            self::assertSame(0, $db->table('entitlements.trf_overrides')->where('space_id', $space)
                ->whereRaw('target_key = (?::jsonb)::text AND upper_inf(known)', [$subject])->count());
            self::assertSame(2, (int) $db->table('entitlements.cp_entitlement_epoch_heads')->where('account_id', $account)->value('policy_epoch'));
            self::assertSame(1, $db->table('entitlements.cp_entitlement_outbox')->where('account_id', $account)
                ->where('policy_epoch', 2)->whereNotNull('published_at')->count());
        } finally {
            $catalog->release($id, $lease);
        }
        self::assertNull($catalog->refresh($id)->leaseOwner);
    }

    private function assertReleaseRequiresTx0(
        PostgresConnection $control, TarifflerEntitlementSeedingAdapter $adapter, string $operation, string $account,
    ): void {
        $commands = $control->table('entitlements.trf_commands')->count();
        $pdo = $control->getPdo();
        $pdo->beginTransaction();
        try {
            self::assertSame(0, $control->transactionLevel());
            try {
                $adapter->release($operation, $account);
                self::fail('Compensation accepted a raw PDO transaction.');
            } catch (\RuntimeException $error) {
                self::assertSame('Provisioning entitlement work requires a verified worker in Tx0.', $error->getMessage());
            }
            self::assertTrue($pdo->inTransaction());
            self::assertSame($commands, $control->table('entitlements.trf_commands')->count());
            self::assertSame(1, (int) $control->table('entitlements.cp_entitlement_epoch_heads')
                ->where('account_id', $account)->value('policy_epoch'));
        } finally {
            $pdo->rollBack();
        }
    }

    private function expireSnapshot(
        ProvisioningPgFixture $fixture, PostgresConnection $db, SignedSnapshot $current, string $public,
    ): SignedSnapshot {
        $claims = $current->claims();
        $account = $claims->account_id;
        $policy = new SnapshotPolicy($claims->account_billing_state, $claims->grace_state, $claims->org_mode, null,
            array_map(static fn ($slot) => (array) $slot, (array) $claims->slots), (array) $claims->features, (array) $claims->limits);
        $sign = (new Ed25519SnapshotSigner(new JcsCanonicalizer()))->prepare(
            new FileSecrets($fixture->keys->directory), $claims->key_id, bin2hex($public),
        );
        $expired = $sign($account, 1, new DateTimeImmutable('-6 minutes'), $policy);
        $fields = $expired->provisioningFields();
        self::assertSame(1, $db->table('entitlements.cp_entitlement_snapshots')->where('account_id', $account)->update([
            'payload_jcs' => $fields['payload'], 'payload_sha256' => hash('sha256', $fields['payload']),
            'ed25519_sig' => $fields['signature'], 'issued_at' => $fields['issued_at'],
            'expires_at' => $fields['expires_at'], 'stale_until' => $fields['stale_until'],
        ]));

        return $expired;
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

    private function blockConstruction(AccountOverrideService $override, PostgresConnection $db, string $space, Ref $account): void
    {
        $name = 'p32:construction:local-block';
        $source = new Ref('flexcrm', 'service', 'test-central');
        $feature = $db->table('entitlements.trf_features')->where('space_id', $space)
            ->where('feature_key', 'vert.construction.enabled')->value('id');
        $now = CommandJournal::now($db);
        $input = SetOverride::input($account, $feature, OverrideAction::LocalBlock, $now, null, $source, $source);
        $proof = new AdminProof($source, $source, $space, SetOverride::ACTION, $name, $name,
            AdminProof::digest($source, $source, $space, SetOverride::ACTION, $name, $name, 0, $input), $now->modify('+30 seconds'));
        $result = $override->set(
            $account->externalId, $name, $feature, OverrideAction::LocalBlock, $now, null, 0, $name, $proof, $source, $source,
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
    public bool $available = true;

    public function __construct(private readonly PostgresConnection $database, private readonly PostgresConnection $control) {}

    public function createSubscription($channels, \Closure $callback, $method = 'subscribe')
    {
        throw new \LogicException('Unexpected Redis subscription.');
    }

    public function eval(string $script, int $keyCount, string ...$arguments): int
    {
        if (!$this->available) {
            throw new \RuntimeException('Redis is unavailable.');
        }
        TestCase::assertSame(0, $this->database->transactionLevel());
        TestCase::assertSame(0, $this->control->transactionLevel());
        TestCase::assertFalse($this->control->getPdo()->inTransaction());
        TestCase::assertStringContainsString("redis.call('PUBLISH', 'entitlements.policy_epoch.bumped'", $script);
        $this->publications[] = ['event' => json_decode($arguments[$keyCount + 3], flags: JSON_THROW_ON_ERROR)];

        return 1;
    }
}
