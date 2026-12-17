<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Entitlements;

use Closure;
use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Testing\GuardedPostgresProvisioner;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\TestGuardConfig;
use FlexChassis\Testing\TestRunJournal;
use FlexCrm\Modules\Entitlements\Application\Services\SnapshotLifecycleService;
use FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\FlexCrmUsageTransitionGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSigner;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\TarifflerAssignmentCommands;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;

final class TarifflerSchemaAndS21Test extends TestCase
{
    public function test_schema_is_host_owned_and_keeps_vendor_migrations_unregistered(): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app, $db] = $fixture->boot();
            self::assertSame(1, $app['config']->get('tariffler.digest_version'));
            self::assertFalse($app['config']->get('tariffler.auto_load_migrations'));
            self::assertInstanceOf(FlexCrmUsageTransitionGuard::class, $app->make(UsageTransitionGuard::class));
            self::assertFalse($app['config']->get('tariffler.migrations.auto_load_migrations'));
            self::assertFalse($app['config']->get('packman.schema.auto_load_migrations'));
            self::assertInstanceOf(
                $app['config']->get('tariffler.authority.verifier'),
                $app->make(\Tariffler\Core\Contracts\AuthorityVerifier::class),
            );
            foreach ($app->make(Migrator::class)->paths() as $registered) {
                self::assertDoesNotMatchRegularExpression('~(?:^|/)(?:vendor/axiomasoft|\.private[^/]*)(?:/|$)~', $registered);
            }

            $tables = $db->table('information_schema.tables')->where('table_schema', 'entitlements')
                ->where('table_type', 'BASE TABLE')->pluck('table_name')->all();
            self::assertEqualsCanonicalizing([
                'trf_spaces', 'trf_commands', 'trf_authority_heads', 'trf_plans', 'trf_features',
                'trf_plan_versions', 'trf_plan_terms', 'trf_assignments', 'trf_assignment_revisions', 'trf_overrides',
                'trf_meters', 'trf_pools', 'trf_pool_bindings', 'trf_consents', 'trf_pool_balances', 'trf_grants',
                'trf_binding_windows', 'trf_consent_windows', 'trf_movements', 'trf_decision_snapshots', 'trf_reservations',
                'trf_reservation_parts', 'trf_stream_windows', 'trf_window_work', 'trf_usage_revisions',
                'trf_usage_allocations', 'trf_resolutions', 'trf_window_sources', 'trf_source_inputs',
                'trf_source_attestations', 'trf_outbox_sequences', 'trf_outbox', 'trf_window_manifests',
                'trf_seat_allocations', 'trf_gauge_samples', 'trf_window_series', 'trf_coverages',
                'trf_pool_binding_pools', 'trf_capacity_allocations',
                'cp_signing_keys', 'cp_entitlement_epoch_heads', 'cp_entitlement_snapshots', 'trf_grant_freezes',
                'cp_vertical_catalog', 'cp_entitlement_outbox',
            ], $tables);
            self::assertSame(0, $db->scalar(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_class AS c
                JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
                SQL));
            self::assertSame('uuid', $db->table('information_schema.columns')->where('table_schema', 'entitlements')
                ->where('table_name', 'trf_spaces')->where('column_name', 'id')->value('data_type'));
            self::assertSame(0, $db->scalar(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_constraint AS c
                JOIN pg_catalog.pg_class AS src ON src.oid = c.conrelid
                JOIN pg_catalog.pg_class AS dst ON dst.oid = c.confrelid
                WHERE c.contype = 'f' AND src.relnamespace <> dst.relnamespace
                SQL));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_table_privilege('cp_runtime', 'entitlements.trf_authority_heads', 'UPDATE')"));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_table_privilege('cp_worker', 'entitlements.trf_authority_heads', 'INSERT')"));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_function_privilege('cp_runtime', 'entitlements.trf_ref_key(jsonb)', 'EXECUTE')"));
            self::assertFalse($db->scalar("SELECT pg_catalog.has_schema_privilege('cp_worker', 'entitlements', 'CREATE')"));
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    public function test_failed_host_migration_restores_the_original_role_and_default_connection(): void
    {
        $this->withFixture(function (Application $app, PostgresConnection $db, EntitlementsDatabaseFixture $fixture): void {
            $default = $app['db']->getDefaultConnection();
            $app['events']->listen(MigrationStarted::class, static function () use ($app): void {
                $migrator = $app['db']->connection('control_plane');
                self::assertSame('cp_migrator', $migrator->scalar('SELECT session_user'));
                throw new RuntimeException('Interrupt host migration.');
            });
            try {
                $fixture->migrate(EntitlementsDatabaseFixture::QUOTA);
                self::fail('Migration was not interrupted.');
            } catch (RuntimeException $error) {
                self::assertSame('Interrupt host migration.', $error->getMessage());
            }
            self::assertSame($default, $app['db']->getDefaultConnection());
            $worker = $app->make(CentralDatabase::class)->verifiedControlPlane();
            self::assertNotSame($db, $worker);
            self::assertSame('cp_worker', $worker->scalar('SELECT session_user'));
            self::assertSame('cp_worker', CentralConnection::database(direct: true)->scalar('SELECT session_user'));
        });
    }

    public function test_both_connections_require_the_configured_database_login_and_schema_path(): void
    {
        $this->withFixture(function (Application $app, PostgresConnection $db): void {
            $connector = $app->make(CentralDatabase::class);
            self::assertSame($app['db']->connection('central'), $connector->verified());
            self::assertNotSame($db, $connector->verified());
            self::assertSame('cp_worker', $db->scalar('SELECT session_user'));
            foreach ([
                $connector->verified(...),
                $connector->verifiedControlPlane(...),
                static fn () => $connector->verifiedControlPlane(direct: true),
            ] as $verify) {
                $connection = $verify();
                $name = $connection->getDatabaseName();
                $pdo = $connection->getPdo();
                try {
                    $connection->setDatabaseName($name.'_other');
                    self::assertIdentityRejected($verify);
                    $connection->setDatabaseName($name);
                    $connection->setPdo($app['db']->connection('pgsql')->getPdo());
                    self::assertIdentityRejected($verify);
                } finally {
                    $connection->setDatabaseName($name)->setPdo($pdo);
                }

                $connection->transaction(static function () use ($connection, $verify): void {
                    $connection->statement('SET LOCAL search_path TO entitlements, public, pg_temp');
                    self::assertIdentityRejected($verify);
                });
                self::assertSame($pdo, $verify()->getPdo());
            }
        });
    }

    public function test_neither_connection_accepts_a_tenant_marker(): void
    {
        $this->withFixture(function (Application $app): void {
            $connector = $app->make(CentralDatabase::class);
            self::assertIdentityRejected($connector->verified(...));
            self::assertIdentityRejected($connector->verifiedControlPlane(...));
            self::assertIdentityRejected(static fn () => $connector->verifiedControlPlane(direct: true));
        }, tenantMarker: true);
    }

    public function test_usage_transitions_only_authorize_their_own_table_on_the_active_write_connection(): void
    {
        $this->withFixture(function (Application $app, PostgresConnection $db): void {
            $usage = $app->make(UsageTransitionGuard::class);
            $guard = $app->make(StateMachineSqlGuard::class);
            $direct = CentralConnection::database(direct: true);
            $legacy = $app->make(CentralDatabase::class)->verified();
            $windows = static fn (PostgresConnection $tx) => $tx->table('entitlements.trf_stream_windows')
                ->whereRaw('false')->update(['status' => 'open']);
            $reservations = static fn (PostgresConnection $tx) => $tx->table('entitlements.trf_reservations')
                ->whereRaw('false')->update(['state' => 'held']);

            foreach ([
                [$usage->reopenWindows(...), $direct, $windows, $reservations, 'trf_reservations.state'],
                [$usage->casReservation(...), $db, $reservations, $windows, 'trf_stream_windows.status'],
            ] as [$transition, $tx, $allowed, $denied, $column]) {
                $unexpected = static fn () => self::fail('An untrusted transaction received a transition token.');
                $legacy->transaction(static function () use ($transition, $legacy, $tx, $unexpected): void {
                    foreach ([$legacy, $tx] as $invalid) {
                        try {
                            $transition($invalid, $unexpected);
                            self::fail('A foreign connection or Tx0 was accepted.');
                        } catch (RuntimeException $error) {
                            self::assertStringContainsString('verified control plane', $error->getMessage());
                        }
                    }
                });
                $tx->transaction(static function () use ($transition, $tx, $allowed, $denied, $column, $guard): void {
                    try {
                        $transition($tx, static function () use ($tx, $allowed, $denied, $guard): void {
                            self::assertTrue($guard->isActive($tx));
                            self::assertSame($guard->currentToken($tx), $tx->scalar("SELECT current_setting('chassis.fsm_guard_token')"));
                            self::assertSame(0, $allowed($tx));
                            $denied($tx);
                        });
                        self::fail('The usage guard authorized a different table.');
                    } catch (DirectStateMutationException $error) {
                        self::assertStringContainsString($column, $error->getMessage());
                    }
                    self::assertFalse($guard->isActive($tx));
                    self::assertSame('', $tx->scalar("SELECT current_setting('chassis.fsm_guard_token', true)"));
                    $transition($tx, static fn () => self::assertSame(0, $allowed($tx)));
                    self::assertFalse($guard->isActive($tx));
                    self::assertSame('', $tx->scalar("SELECT current_setting('chassis.fsm_guard_token', true)"));
                    try {
                        $allowed($tx);
                        self::fail('An unguarded write was accepted.');
                    } catch (DirectStateMutationException $error) {
                        self::assertStringContainsString('protected state', $error->getMessage());
                    }
                });
            }
        });
    }

    public function test_catalog_publication_rolls_back_as_one_guarded_worker_transaction(): void
    {
        $this->withFixture(function (Application $app, PostgresConnection $db): void {
            $seeder = $app->make(TariffCatalogSeeder::class);
            $guard = $app->make(StateMachineSqlGuard::class);
            $store = $app->make(CatalogStore::class);
            self::assertSame($db, $store->connection());
            self::assertSame($db->getPdo(), $store->connection()->getPdo());
            $app['config']->set('tariffler.connection', 'central');
            try {
                $seeder->seed();
                self::fail('A second catalog connection was accepted.');
            } catch (RuntimeException $error) {
                self::assertSame('Catalog seeding requires the verified Tariffler connection.', $error->getMessage());
            } finally {
                $app['config']->set('tariffler.connection', 'control_plane');
            }

            $armed = true;
            $app['events']->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$armed, $guard, $db): void {
                if (!$armed || $event->connection !== $db || $db->transactionLevel() !== 1 || !$guard->isActive($db)) {
                    return;
                }
                $armed = false;
                self::assertSame(1, $db->table('trf_plan_versions')->where('state', 'published')->count());
                self::assertSame(1, $db->table('trf_commands')->where('result_code', 'succeeded')->count());
                self::assertSame($guard->currentToken($db), $db->scalar("SELECT current_setting('chassis.fsm_guard_token')"));
                // Only the native publication is authorized, even inside its transaction.
                $db->table('entitlements.trf_stream_windows')->whereRaw('false')->update(['status' => 'open']);
            });
            try {
                $seeder->seed();
                self::fail('The plan publication guard authorized a different table.');
            } catch (DirectStateMutationException $error) {
                self::assertStringContainsString('trf_stream_windows.status', $error->getMessage());
            }
            self::assertFalse($armed);
            self::assertSame(0, $db->transactionLevel());
            self::assertFalse($guard->isActive($db));
            self::assertSame('', (string) $db->scalar("SELECT current_setting('chassis.fsm_guard_token', true)"));
            $tables = ['trf_spaces', 'trf_plans', 'trf_features', 'trf_plan_versions', 'trf_plan_terms', 'trf_commands'];
            foreach ($tables as $table) {
                self::assertSame(0, $db->table($table)->count(), $table);
            }

            $versions = $seeder->seed();
            self::assertSame(array_keys($app->make(TariffCatalog::class)->versions), array_keys($versions));
            self::assertSame(1, $db->table('trf_spaces')->count());
            self::assertSame(count($versions), $db->table('trf_plans')->count());
            self::assertSame(count($versions), $db->table('trf_plan_versions')->where('state', 'published')->count());
            self::assertGreaterThan(0, $db->table('trf_plan_terms')->count());
            self::assertSame($versions, $seeder->seed());
            self::assertSame(count($versions), $db->table('trf_commands')->count());
            self::assertFalse($guard->isActive($db));
            self::assertSame('', (string) $db->scalar("SELECT current_setting('chassis.fsm_guard_token', true)"));
        });
    }

    public function test_command_digest_preserves_receipts_and_rejects_reuse_with_changed_payload(): void
    {
        $this->withFixture(function (Application $app, PostgresConnection $db): void {
            $journal = $app->make(CommandJournal::class);
            $versions = static fn (): array => $db->table('trf_commands')->selectRaw('digest_version, count(*) AS total')
                ->groupBy('digest_version')->pluck('total', 'digest_version')->all();
            self::assertSame([], $versions());
            $published = $app->make(TariffCatalogSeeder::class)->seed();
            $space = new Ref('tariffler', 'space', $app['config']->string('tariffler.space_id'));
            $source = new Ref('flexcrm', 'service', 'central');
            $command = static fn (string $bytes): CommandIdentity => CommandIdentity::fromPayload(
                $space, $source, 'record_storage_sample', 'sample-1', ['active_bytes_str' => $bytes],
            );
            $original = $command('42');
            $receipt = $journal->run($original, static fn (): CommandEffect => new CommandEffect(body: ['bytes' => '42']));
            self::assertFalse($receipt->replayed);
            $row = static fn (): array => (array) $db->table('trf_commands')->where('operation_key', 'sample-1')->sole();
            $before = $row();
            self::assertSame(1, $before['digest_version']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $before['input_digest']);
            self::assertSame($original->inputDigest, $before['input_digest']);
            $unexpected = static fn (): never => self::fail('Journal callback ran twice.');
            $replay = $journal->run($command('42'), $unexpected);
            self::assertTrue($replay->replayed);
            self::assertSame($receipt->resultBody, $replay->resultBody);
            self::assertSame(CommandResultCode::IdempotencyConflict, $journal->run($command('43'), $unexpected)->resultCode);
            self::assertSame($before, $row());
            self::assertSame([1 => count($published) + 1], $versions());
        });
    }

    public function test_snapshot_and_assignment_share_the_transaction_and_roll_back_together(): void
    {
        $this->withFixture(function (Application $app, PostgresConnection $db, EntitlementsDatabaseFixture $fixture): void {
            $versions = $app->make(TariffCatalogSeeder::class)->seed();
            $db = $fixture->migrate(EntitlementsDatabaseFixture::WIRE);
            $account = UuidV7::generate();
            $space = $app['config']->string('tariffler.space_id');
            $actor = new Ref('flexcrm', 'service', 'provisioning');
            $db->table('provisioning.cp_accounts')->insert([
                'id' => $account, 'slug' => 'snapshot-rollback', 'signup_key' => $account,
                'tenant_resource_ref' => 'snapshot-rollback', 'owner_identity_id' => UuidV7::generate(),
                'org_mode' => 'single', 'base_plan_version' => 'solo@1', 'status' => 'active',
            ]);
            $maintenance = $app['db']->connection('p31_maintenance');
            $head = [
                'space_id' => $space, 'authority_ref' => (new Ref('flexcrm', 'authority', 'global_identity'))->key(),
                'stream_scope_ref' => (new Ref('flexcrm', 'account', $account))->key(), 'epoch' => 1,
                'observed_through' => 1, 'stream_gap' => false, 'blocked' => false, 'proof_policy_version' => '1',
            ];
            $maintenance->table('entitlements.trf_authority_heads')->insert([
                $head + ['head_kind' => 'stream', 'scope_key' => '*'],
                $head + ['head_kind' => 'subject', 'scope_key' => $actor->key()],
            ]);
            $grant = $app->make(SnapshotAuthorityGrants::class)->forAccount($db, $account, 'snapshot-rollback');
            $service = $app->make(SnapshotLifecycleService::class);
            $app['config']->set('tariffler.connection', 'central');
            try {
                $service->mutate($grant, static fn () => self::fail('Snapshot mutation used a different connection.'));
                self::fail('Snapshot mutation accepted the legacy connection.');
            } catch (LogicException $error) {
                self::assertSame('Snapshot export requires the verified Tariffler connection.', $error->getMessage());
            } finally {
                $app['config']->set('tariffler.connection', 'control_plane');
            }
            $db->transaction(static function () use ($service, $grant): void {
                try {
                    $service->mutate($grant, static fn () => self::fail('Nested snapshot mutation ran.'));
                    self::fail('An existing transaction was accepted.');
                } catch (LogicException $error) {
                    self::assertSame('Entitlement export requires Tx0.', $error->getMessage());
                }
            });
            $epoch = $db->table('trf_spaces')->value('policy_epoch');
            $directory = sys_get_temp_dir().'/entitlements-'.bin2hex(random_bytes(8));
            mkdir($directory, 0700);
            try {
                $kid = $app['config']->string('tariffler.snapshot_signer.active_key_id');
                $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
                $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
                file_put_contents($directory.'/keys.json', json_encode([
                    'active' => $kid, 'keys' => [$kid => base64_encode($seed)],
                ], JSON_THROW_ON_ERROR));
                sodium_memzero($seed);
                $app['config']->set('tariffler.snapshot_signer.keys_dir', $directory);
                $maintenance->table('entitlements.cp_signing_keys')->insert([
                    'key_id' => $kid, 'purpose' => 'entitlement_snapshot', 'public_key_hex' => bin2hex($public),
                    'secret_ref' => 'secret://fixture/keys.json', 'status' => 'active', 'activated_at' => CommandJournal::now($db),
                ]);
                $commands = $app->make(TarifflerAssignmentCommands::class);
                $service->mutate($grant, static function ($tx, Closure $write) use ($db, $commands, $grant, $versions, $actor, $public): void {
                    self::assertSame($db, $tx);
                    $commands->assign(
                        $tx, $grant->spaceId, $grant->accountId, 'base:plan', 'base:plan', $versions['solo'],
                        CommandJournal::now($tx), 100, 0, 'snapshot-rollback', $actor, $actor,
                    );
                    $signed = $write();
                    self::assertSame('solo@1', $signed->claims()->slots->{'base:plan'}->plan_version);
                    self::assertTrue(sodium_crypto_sign_verify_detached(
                        hex2bin($signed->signature), Ed25519SnapshotSigner::DOMAIN.$signed->payload, $public,
                    ));
                    self::assertSame(1, $tx->table('cp_entitlement_snapshots')->count());
                    self::assertSame(1, $tx->table('cp_entitlement_outbox')->count());
                    throw new RuntimeException('Abort after signing.');
                });
                self::fail('The snapshot mutation did not roll back.');
            } catch (RuntimeException $error) {
                self::assertSame('Abort after signing.', $error->getMessage());
            } finally {
                if (is_file($directory.'/keys.json')) {
                    unlink($directory.'/keys.json');
                }
                rmdir($directory);
            }
            self::assertSame(0, $db->transactionLevel());
            self::assertSame($epoch, $db->table('trf_spaces')->value('policy_epoch'));
            self::assertSame(0, $db->table('trf_commands')->where('operation_key', 'snapshot-rollback')->count());
            foreach (['trf_assignments', 'trf_assignment_revisions', 'cp_entitlement_epoch_heads', 'cp_entitlement_snapshots', 'cp_entitlement_outbox'] as $table) {
                self::assertSame(0, $db->table($table)->count(), $table);
            }
        });
    }

    private static function assertIdentityRejected(Closure $verify): void
    {
        try {
            $verify();
            self::fail('A connection with a mismatched identity was accepted.');
        } catch (RuntimeException $error) {
            self::assertMatchesRegularExpression('/configured (restricted control database|identity)/', $error->getMessage());
        }
    }

    private function withFixture(Closure $test, bool $tenantMarker = false): void
    {
        $fixture = new EntitlementsDatabaseFixture();
        try {
            [$app, $db] = $fixture->boot($tenantMarker);
            $test($app, $db, $fixture);
        } finally {
            try {
                $fixture->close();
            } finally {
                HandleExceptions::flushState($this);
            }
        }
    }

    public function test_unit_explicit_module_boot_binds_the_host_spis_with_s21_enabled(): void
    {
        try {
            $app = EntitlementsDatabaseFixture::application();
            self::assertFalse($app['config']->get('packman.schema.auto_load_migrations'));
            self::assertInstanceOf(
                $app['config']->get('tariffler.authority.verifier'),
                $app->make(\Tariffler\Core\Contracts\AuthorityVerifier::class),
            );
            self::assertInstanceOf(
                \FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport::class,
                $app->make(\Tariffler\Quotas\Contracts\BillingRouteSupport::class),
            );
            self::assertInstanceOf(
                \FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence::class,
                $app->make(\Tariffler\Quotas\Contracts\DeliveryEvidence::class),
            );
            self::assertInstanceOf(
                \FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder::class,
                $app->make(\FlexCrm\Modules\Entitlements\Application\TariffCatalogSeeder::class),
            );
            self::assertSame([], $app->make(Migrator::class)->paths());
        } finally {
            HandleExceptions::flushState($this);
        }
    }

    public function test_tariffler_configuration_can_be_cached(): void
    {
        $key = 'APP_CONFIG_CACHE';
        $prior = getenv($key);
        $priorEnv = $_ENV[$key] ?? null;
        $priorServer = $_SERVER[$key] ?? null;
        $file = tempnam(sys_get_temp_dir(), 'p31-config-');
        self::assertIsString($file);
        unlink($file);
        putenv($key.'='.$file);
        $_ENV[$key] = $_SERVER[$key] = $file;
        try {
            $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $kernel = $app->make(Kernel::class);
            self::assertSame(0, $kernel->call('config:cache'), $kernel->output());
            $cached = require $file;
            self::assertSame('control_plane', $cached['tariffler']['connection']);
            self::assertSame(1, $cached['tariffler']['digest_version']);
            self::assertSame('entitlements', $cached['tariffler']['schema']);
            self::assertFalse($cached['tariffler']['migrations']['auto_load_migrations']);
            self::assertFalse($cached['packman']['schema']['auto_load_migrations']);
            $cachedApp = require dirname(__DIR__, 3).'/bootstrap/app.php';
            $cachedApp->make(Kernel::class)->bootstrap();
            self::assertTrue($cachedApp->configurationIsCached());
            self::assertInstanceOf(
                $cached['tariffler']['authority']['verifier'],
                $cachedApp->make(\Tariffler\Core\Contracts\AuthorityVerifier::class),
            );
            self::assertFalse($cachedApp['config']->get('packman.schema.auto_load_migrations'));
        } finally {
            HandleExceptions::flushState($this);
            if (is_file($file)) {
                unlink($file);
            }
            putenv($prior === false ? $key : $key.'='.$prior);
            if ($priorEnv === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $priorEnv;
            }
            if ($priorServer === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $priorServer;
            }
        }
    }
}

final class EntitlementsDatabaseFixture
{
    private const array ENTITLEMENTS = [
        '2026_01_01_000010_create_control_plane_entitlements_tariffler_tables.php',
        '2026_01_01_000011_create_control_plane_entitlements_host_tables.php',
        '2026_12_17_000001_expand_entitlements_tariffler_funding_contract.php',
        '2026_12_17_000002_allow_tariffler_binding_runtime_lock.php',
    ];
    public const array QUOTA = ['2026_01_01_000013_allow_runtime_quota_wire_commands.php'];
    public const array WIRE = [
        '2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php',
        '2026_01_01_000012_wire_entitlement_snapshot_runtime.php',
        ...self::QUOTA,
    ];

    private Application $app;
    private ?GuardedPostgresProvisioner $provisioner = null;
    private ?string $database = null;
    private ?DatabaseManager $manager = null;

    /** @return array{Application, \Illuminate\Database\PostgresConnection} */
    public function boot(bool $tenantMarker = false): array
    {
        $guard = TestGuardConfig::forPrefix('flexcrm');
        $host = self::env('TEST_PGHOST');
        $port = self::env('TEST_PGPORT');
        $guard->assertEnvironmentAndHost($host);
        $user = self::env('TEST_PGUSERNAME');
        $password = getenv('TEST_PGPASSWORD') ?: '';
        $admin = (new PostgresAdmin($host, $port, self::env('TEST_PGMAINTENANCE_DB'), $user, $password))->catalog();
        $name = 'flexcrm_test_'.$guard->runId().'_cp';
        $this->provisioner = new GuardedPostgresProvisioner($guard, $admin, new TestRunJournal($guard));
        $this->provisioner->create($name);
        $this->database = $name;
        $dbAdmin = (new PostgresAdmin($host, $port, $name, $user, $password))->catalog()->pdo();
        $dbAdmin->exec('ALTER DATABASE "'.$name.'" OWNER TO cp_owner');
        $dbAdmin->exec('CREATE SCHEMA integration AUTHORIZATION cp_owner');
        $dbAdmin->exec('GRANT USAGE, CREATE ON SCHEMA integration TO cp_migrator');
        $dbAdmin->exec('CREATE SCHEMA provisioning AUTHORIZATION cp_owner');
        $dbAdmin->exec('GRANT USAGE, CREATE ON SCHEMA provisioning TO cp_migrator');

        $app = self::application();
        $this->app = $app;
        foreach (['pgsql' => 'cp_runtime', 'control_plane' => 'cp_worker', 'central' => 'cp_worker', 'p31_maintenance' => 'cp_maintenance'] as $key => $role) {
            $base = $key === 'control_plane' ? $key : 'central';
            $app['config']->set('database.connections.'.$key, array_replace(
                $app['config']->get('database.connections.'.$base),
                [
                    'url' => null, 'host' => $host, 'port' => $port, 'database' => $name,
                    'username' => $role, 'password' => self::env('FLEXCRM_DB_PASSWORD_'.strtoupper($role)),
                ],
            ));
        }
        $this->manager = $app->make(DatabaseManager::class);
        TestCase::assertSame('control_plane', $app['config']->get('tariffler.connection'));

        $db = $this->migrate(self::ENTITLEMENTS);
        if ($tenantMarker) {
            $dbAdmin->exec('CREATE TABLE public.tenant_binding (singleton boolean PRIMARY KEY)');
        }

        return [$app, $db];
    }

    /** @param list<string> $paths */
    public function migrate(array $paths): PostgresConnection
    {
        TestCase::assertContains($paths, [self::ENTITLEMENTS, self::QUOTA, self::WIRE]);
        $config = $this->app['config'];
        $process = $config->get('database.connections.control_plane');
        $migrator = $this->app->make(Migrator::class);
        $this->purgeControlPlane();
        try {
            $config->set('database.connections.control_plane', array_replace($process, [
                'username' => 'cp_migrator', 'password' => self::env('FLEXCRM_DB_PASSWORD_CP_MIGRATOR'),
            ]));
            $migrator->usingConnection('control_plane', function () use ($migrator, $paths): void {
                $db = $this->manager->connection('control_plane');
                TestCase::assertSame('cp_migrator', $db->scalar('SELECT session_user'));
                TestCase::assertSame($this->database, $db->scalar('SELECT pg_catalog.current_database()', [], false));
                if ($paths === self::ENTITLEMENTS) {
                    $migrator->getRepository()->createRepository();
                }
                $files = array_map(fn (string $file): string => $this->app->databasePath('migrations/'.$file), $paths);
                TestCase::assertSame($files, $migrator->run($files));
            });
        } finally {
            $this->purgeControlPlane();
            $config->set('database.connections.control_plane', $process);
        }

        $db = $this->app->make(CentralDatabase::class)->verifiedControlPlane();
        TestCase::assertSame($process['username'], $db->scalar('SELECT session_user', [], false));
        TestCase::assertSame($process['username'], $db->scalar('SELECT current_user', [], false));
        TestCase::assertSame($this->database, $db->scalar('SELECT pg_catalog.current_database()', [], false));
        TestCase::assertSame($db->getPdo(), CentralConnection::database()->getPdo());

        return $db;
    }

    private function purgeControlPlane(): void
    {
        $this->manager->purge('control_plane');
        $this->manager->purge('control_plane::direct');
    }

    public static function application(): Application
    {
        $cell = dirname(__DIR__, 3);
        require_once dirname($cell, 2).'/modules/central/Entitlements/src/Infrastructure/EntitlementsServiceProvider.php';
        $app = require $cell.'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, static fn (Application $app) => $app->register(EntitlementsServiceProvider::class));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function close(): void
    {
        if ($this->manager !== null) {
            foreach (array_keys($this->manager->getConnections()) as $connection) {
                $this->manager->purge($connection);
            }
        }
        if ($this->database !== null) {
            $this->provisioner?->drop($this->database, $this->database);
        }
    }

    private static function env(string $key): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException('Missing acceptance environment variable '.$key.'.');
        }

        return $value;
    }
}
