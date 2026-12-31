<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexCMS\Outbox\DirtySet\RuntimePoisonedException;
use FlexCMS\Runtime\ConnectionHygiene;
use FlexCMS\Testing\PostgresAdmin;
use FlexCMS\Testing\ProvisioningScenarioTestCase;
use FlexCMS\Testing\TestGuardConfig;
use FlexCrm\Modules\Identity\Infrastructure\IdentityEvents;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3ObjectStore;
use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3RecoveryAnchor;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Str;
use RuntimeException;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Exceptions\RecoveryUnsupported;

final class ControlPlaneDdlAndS3AnchorTest extends ProvisioningScenarioTestCase
{
    protected function guardConfig(): TestGuardConfig
    {
        return TestGuardConfig::forPrefix('flexcrm');
    }

    private const array MIGRATIONS = [
        '2026_01_01_000001_create_control_plane_provisioning_and_identity_tables',
        '2026_01_01_000002_wrap_tenant_postgres_catalog_tables',
        '2026_01_01_000003_add_global_identity_auth_state',
        '2026_01_01_000010_create_control_plane_entitlements_tariffler_tables',
        '2026_01_01_000011_create_control_plane_entitlements_host_tables',
        '2026_01_01_000012_wire_entitlement_snapshot_runtime',
        '2026_01_01_000013_allow_runtime_quota_wire_commands',
        '2026_01_01_000020_create_control_plane_billing_billium_tables_and_rls',
        '2026_01_01_000021_create_control_plane_tax_seller_profiles_table',
        '2026_01_01_000022_create_control_plane_central_commerz_ord01_tables',
        '2026_01_01_000023_create_control_plane_aifina_cursors_and_reconciliation_tables',
        '2026_07_01_000001_create_control_plane_ai_metering_tables',
        '2026_07_01_000002_create_billable_feed_checkpoints',
        '2026_12_01_000604_create_entitlements_catalog_v2_and_seat_pools',
        '2026_12_01_000605_create_pricing_quotes_billing_rls_and_ai_metering',
        '2026_12_16_000001_create_account_reservations',
        '2026_12_16_000002_create_checkout_orders',
        '2026_12_16_000003_create_identity_registration_challenges',
        '2026_12_17_000001_expand_entitlements_tariffler_funding_contract',
        '2026_12_17_000002_allow_tariffler_binding_runtime_lock',
        '2026_12_18_000001_add_identity_invitation_issuer_context',
        '2026_12_18_000002_install_control_plane_outbox',
    ];

    public function test_fresh_control_plane_ddl_roles_and_security_constraints(): void
    {
        [$manager, $migrator, $path, $database] = $this->freshControlPlane();
        $expected = array_slice(self::MIGRATIONS, 0, 2);
        $files = array_map(static fn (string $name): string => $path.'/'.$name.'.php', $expected);
        try {
            self::assertCount(2, $migrator->run($files));
            self::assertSame($expected, $migrator->getRepository()->getRan());
            $db = $manager->connection('pgsql');
            self::assertSame($database, $db->scalar('SELECT pg_catalog.current_database()'));
            self::assertSame(19, $db->scalar("SELECT current_setting('server_version_num')::int / 10000"));
            self::assertSame([
                'identity' => [
                    'cp_identities', 'cp_identity_accounts', 'cp_idp_sessions', 'cp_impersonation_grants',
                    'cp_oauth_clients', 'cp_refresh_tokens', 'cp_revocation_epochs',
                ],
                'provisioning' => [
                    'cp_accounts', 'cp_control_routes', 'cp_domains', 'cp_fleet_migrations', 'cp_ops_maintenance_jobs',
                    'cp_provisioning_sagas', 'cp_schema_states', 'schema_migrations', 'tenant_pg_clusters', 'tenant_pg_control',
                    'tenant_pg_lifecycle_operations', 'tenant_pg_lifecycle_outbox', 'tenant_pg_operations',
                    'tenant_pg_provision_attempts', 'tenant_pg_resources', 'tenant_pg_templates',
                ],
            ], $this->tables($db));
            $this->assertCatalogInvariants($db);
            $this->assertIdentityConstraints($db);

            $previous = $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] ?? null;
            $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] = $database;
            try {
                self::assertCount(2, $migrator->rollback($files, ['step' => 2]));
                self::assertSame(['provisioning' => ['schema_migrations']], $this->tables($db));
                self::assertSame([], $migrator->getRepository()->getRan());
            } finally {
                if ($previous === null) {
                    unset($_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB']);
                } else {
                    $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] = $previous;
                }
            }
        } finally {
            $this->disconnect($manager);
        }
    }

    public function test_complete_control_plane_migrations_are_host_owned_and_repeatable(): void
    {
        [$manager, $migrator, $path, $database] = $this->freshControlPlane();
        try {
            $paths = [$path, ...$migrator->paths()];
            self::assertSame(self::MIGRATIONS, array_keys($migrator->getMigrationFiles($paths)));
            self::assertCount(count(self::MIGRATIONS), $migrator->run($paths));
            self::assertSame(self::MIGRATIONS, $migrator->getRepository()->getRan());
            self::assertSame([], $migrator->run($paths));
            self::assertSame(self::MIGRATIONS, $migrator->getRepository()->getRan());
            $db = $manager->connection('pgsql');
            self::assertSame($database, $db->scalar('SELECT pg_catalog.current_database()'));
            self::assertSame(19, $db->scalar("SELECT current_setting('server_version_num')::int / 10000"));
            self::assertSame([
                'identity' => [
                    'cp_identities', 'cp_identities_invitations', 'cp_identities_password_resets', 'cp_identities_pat',
                    'cp_identities_rest_commands', 'cp_identities_wire_commands', 'cp_identity_accounts', 'cp_idp_sessions',
                    'cp_impersonation_grants', 'cp_oauth_clients', 'cp_refresh_tokens', 'cp_registration_challenges',
                    'cp_revocation_epochs',
                ],
                'provisioning' => [
                    'cp_account_reservations', 'cp_accounts', 'cp_control_routes', 'cp_domains', 'cp_fleet_migrations',
                    'cp_ops_maintenance_jobs', 'cp_provisioning_sagas', 'cp_schema_states', 'schema_migrations',
                    'tenant_pg_clusters', 'tenant_pg_control', 'tenant_pg_lifecycle_operations',
                    'tenant_pg_lifecycle_outbox', 'tenant_pg_operations', 'tenant_pg_provision_attempts',
                    'tenant_pg_resources', 'tenant_pg_templates',
                ],
            ], $this->tables($db));
            $this->assertCatalogInvariants($db);
            $this->assertIdentityConstraints($db);

            self::assertSame(2, $db->scalar(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_attribute
                WHERE attrelid = 'identity.cp_identities_invitations'::regclass
                  AND attname IN ('issuer_context', 'acceptance_profile') AND atttypid = 'jsonb'::regtype
                  AND NOT attnotnull AND NOT atthasdef AND attacl IS NULL
                SQL));

            $this->assertControlPlaneOutbox($db, $manager->connection('control_plane'), $path);

            // The destructive SQL guard requires the standard run-owned control database.
            self::assertSame('cp_runtime', $db->scalar('SELECT session_user'));
            try {
                $db->statement('TRUNCATE entitlements.trf_pool_bindings');
                self::fail('Runtime truncated pool bindings.');
            } catch (QueryException $failure) {
                self::assertSame('42501', $failure->getCode());
            }
        } finally {
            $this->disconnect($manager);
        }
    }

    private function assertControlPlaneOutbox(Connection $runtime, Connection $migrator, string $path): void
    {
        self::assertSame('cp_runtime', $runtime->scalar('SELECT session_user'));
        self::assertSame(2, $runtime->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_proc p
            WHERE p.pronamespace = 'cp_integration'::regnamespace
              AND p.proname IN ('publish_event_v1', 'claim_deliveries_v1')
              AND p.proowner = 'cp_owner'::regrole AND p.prosecdef
              AND has_function_privilege('cp_worker', p.oid, 'EXECUTE')
              AND has_function_privilege('cp_runtime', p.oid, 'EXECUTE') = (p.proname = 'publish_event_v1')
              AND NOT EXISTS (
                  SELECT FROM aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) acl
                  WHERE acl.grantee = 0 AND acl.privilege_type = 'EXECUTE'
              )
            SQL));
        self::assertSame(0, $runtime->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_class c
            WHERE c.relnamespace = 'cp_integration'::regnamespace AND c.relkind IN ('r', 'p')
              AND (c.relowner <> 'cp_owner'::regrole
                   OR has_table_privilege('cp_runtime', c.oid, 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE')
                   OR has_table_privilege('cp_worker', c.oid, 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE'))
            SQL));
        self::assertSame(68, $runtime->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_inherits i JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
            WHERE i.inhparent IN ('cp_integration.events'::regclass, 'cp_integration.deliveries'::regclass)
              AND pg_get_expr(c.relpartbound, c.oid) <> 'DEFAULT'
            SQL));

        $runtime->transaction(static function (Connection $db): void {
            (new IdentityEvents())->append($db, 'identity.membership.granted',
                '018f0000-0000-7000-8000-000000000002', ['membership_status' => 'active']);
        });
        try {
            $runtime->scalar(<<<'SQL'
                SELECT cp_integration.publish_event_v1(uuidv7(), 'crm', 'cross_plane', 'identity.membership.granted',
                    'identity:test', 1, uuidv7(), NULL, 'control_plane', 'test', 'system', NULL, NULL, 1,
                    '{}'::jsonb, 'jcs-sha256-v1:' || repeat('0', 64))
                SQL);
            self::fail('Central runtime published as another cell.');
        } catch (QueryException $failure) {
            self::assertSame('42501', $failure->getCode());
        }

        $migration = require $path.'/2026_12_18_000002_install_control_plane_outbox.php';
        $migrator->transaction(static function (Connection $db) use ($migration): void {
            $migration->up();
            $db->unprepared('SET LOCAL ROLE cp_owner');
            self::assertSame(1, $db->scalar(<<<'SQL'
                SELECT count(*) FROM cp_integration.events e JOIN cp_integration.deliveries d
                  ON d.event_id = e.event_id AND d.event_created_at = e.created_at
                WHERE e.producer_cell = 'central' AND e.event_type = 'identity.membership.granted'
                  AND d.consumer_name = 'comms' AND d.state = 'pending'
                SQL));
        });
    }

    private function disconnect(DatabaseManager $manager): void
    {
        foreach (array_keys($manager->getConnections()) as $name) {
            $manager->purge($name);
        }
    }

    /** @return array{DatabaseManager,Migrator,string,string} */
    private function freshControlPlane(): array
    {
        $database = 'flexcrm_test_'.$this->guardConfig()->runId().'_cp';
        $this->createDatabase($database);
        $host = $this->catalog->host();
        $port = self::environment('TEST_PGPORT');
        $admin = (new PostgresAdmin(
            $host, $port, $database, self::environment('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '',
        ))->catalog()->pdo();
        $admin->exec('ALTER DATABASE "'.$database.'" OWNER TO cp_owner');
        $admin->exec('CREATE SCHEMA cp_integration AUTHORIZATION cp_owner');
        $admin->exec('GRANT USAGE, CREATE ON SCHEMA cp_integration TO cp_migrator');
        $admin->exec('CREATE SCHEMA provisioning AUTHORIZATION cp_owner');
        $admin->exec('GRANT USAGE, CREATE ON SCHEMA provisioning TO cp_migrator');
        $admin->exec('ALTER DEFAULT PRIVILEGES FOR ROLE cp_migrator IN SCHEMA provisioning
            GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator');
        $admin->exec('GRANT CREATE ON SCHEMA public TO PUBLIC');

        $app = $this->application();
        $config = $app->make('config');
        foreach (['pgsql', 'control_plane', 'tenant_pg_catalog'] as $name) {
            $role = $name === 'pgsql' ? 'cp_runtime' : 'cp_migrator';
            $config->set("database.connections.{$name}", array_replace(
                $config->get("database.connections.{$name}"),
                ['url' => null, 'host' => $host, 'port' => $port, 'database' => $database,
                    'username' => $role, 'password' => self::environment('FLEXCRM_DB_PASSWORD_'.strtoupper($role))],
            ));
        }

        /** @var DatabaseManager $manager */
        $manager = $app->make('db');
        /** @var Migrator $migrator */
        $migrator = $app->make('migrator');
        $migrator->setConnection('control_plane');
        $migrator->getRepository()->createRepository();

        $path = $app->databasePath('migrations');
        self::assertFalse($config->get('packman.schema.auto_load_migrations'));
        self::assertFalse($config->get('packman-schema.auto_load_migrations'));
        foreach ($migrator->paths() as $registered) {
            self::assertStringNotContainsString('/vendor/', $registered);
            self::assertStringNotContainsString('/.private', $registered);
        }

        return [$manager, $migrator, $path, $database];
    }

    public function test_independent_s3_anchor_uses_durable_compare_and_swap(): void
    {
        $app = $this->application();
        $objects = $this->testStorage($app, 'anchor');
        $anchor = $app->make(RecoveryAnchor::class);
        self::assertInstanceOf(S3RecoveryAnchor::class, $anchor);

        $generation = $anchor->initialize();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $generation);
        try {
            $anchor->initialize();
            self::fail('Duplicate initialization must fail.');
        } catch (RecoveryUnsupported) {
            self::assertSame($generation, $anchor->generation());
        }

        $original = ['operationId' => (string) Str::uuid7(), 'generation' => $generation];
        $key = hash('sha256', 'test operation');
        $anchor->remember($key, $original);
        $anchor->remember($key, array_reverse($original, true));
        $cachedReader = new S3RecoveryAnchor($objects);
        self::assertSame($generation, $cachedReader->generation());
        self::assertEquals($original, $cachedReader->entries()[$key]);

        $old = $objects->get('anchor.json');
        self::assertNotNull($old['etag']);
        $rotated = $anchor->advance($generation);
        self::assertNotSame($generation, $rotated);
        self::assertContains($objects->put('anchor.json', $old['body'], 'If-Match', $old['etag']), [409, 412]);
        self::assertSame($rotated, $cachedReader->generation());
        self::assertEquals($original, $cachedReader->entries()[$key]);

        $this->expectException(RecoveryUnsupported::class);
        $anchor->advance($generation);
    }

    public function test_archive_recovery_requires_original_manifest_and_exact_sha256(): void
    {
        $app = $this->application();
        $objects = $this->testStorage($app, 'archive');
        $store = $app->make(ArchiveStore::class);
        $data = 'original archive bytes';
        $tampered = 'modified archive bytes';
        self::assertSame(strlen($data), strlen($tampered));

        foreach ([$data, $tampered] as $stored) {
            $export = (string) Str::uuid7();
            $manifest = new ArchiveManifest(
                $export, (string) Str::uuid7(), 'pg:'.Str::uuid7(), (string) Str::uuid7(),
                (string) Str::uuid7(), bin2hex(random_bytes(16)),
                $app->make('config')->get('tenant_postgres.archive.destination_ref'), hash('sha256', $data), strlen($data),
            );
            $key = 'exports/'.$export;
            self::assertSame(200, $objects->put($key.'/part-0', $stored));
            self::assertNull($store->recover($export), 'Uncommitted archive bytes must never be recoverable.');
            self::assertSame(200, $objects->put($key.'/manifest.json', json_encode(get_object_vars($manifest), JSON_THROW_ON_ERROR)));
            self::assertContains($objects->put($key.'/part-0', 'overwritten archive'), [409, 412]);
            if ($stored === $data) {
                self::assertTrue($store->verify($manifest));
                self::assertEquals($manifest, $store->recover($export));
            } else {
                self::assertFalse($store->verify($manifest));
                self::assertNull($store->recover($export), 'A digest mismatch must never confer export readiness.');
            }
        }
    }

    public function test_s3_access_is_refused_inside_a_live_database_transaction(): void
    {
        $database = 'flexcrm_test_'.$this->guardConfig()->runId().'_cp';
        $this->createDatabase($database);
        $app = $this->application();
        $this->testStorage($app, 'anchor');
        $this->testStorage($app, 'archive');
        $app->make('config')->set('database.connections.pgsql', array_replace(
            $app->make('config')->get('database.connections.pgsql'),
            ['url' => null, 'host' => $this->catalog->host(), 'port' => self::environment('TEST_PGPORT'),
                'database' => $database, 'username' => self::environment('TEST_PGUSERNAME'),
                'password' => getenv('TEST_PGPASSWORD') ?: ''],
        ));
        $db = $app->make('db')->connection('pgsql');
        $anchor = $app->make(RecoveryAnchor::class);
        $archive = $app->make(ArchiveStore::class);
        try {
            foreach ([$anchor->generation(...), fn () => $archive->recover((string) Str::uuid7())] as $read) {
                try {
                    $db->transaction($read);
                    self::fail('S3 access must be refused before sending a request.');
                } catch (RuntimePoisonedException $failure) {
                    self::assertStringContainsString('transaction', $failure->getMessage());
                }
            }
        } finally {
            $db->disconnect();
        }
    }

    private function application(): Application
    {
        $cell = dirname(__DIR__, 3);
        require_once dirname($cell, 2).'/modules/central/Provisioning/src/Infrastructure/ProvisioningServiceProvider.php';
        $app = require $cell.'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, static fn (Application $app) =>
            $app->register(ProvisioningServiceProvider::class));
        try {
            $app->make(Kernel::class)->bootstrap();
        } finally {
            restore_error_handler();
            restore_exception_handler();
        }

        return $app;
    }

    private function testStorage(Application $app, string $name): S3ObjectStore
    {
        $config = $app->make('config');
        $storage = $config->get('tenant_postgres.storage.'.$name);
        $storage['prefix'] .= '/p21-'.$this->guardConfig()->runId().'-'.bin2hex(random_bytes(6));
        $config->set('tenant_postgres.storage.'.$name, $storage);

        return new S3ObjectStore($storage, $app->make(ConnectionHygiene::class), $config->get('tenant_postgres.storage.allow_http'));
    }

    /** @return array<string, list<string>> */
    private function tables(Connection $db): array
    {
        $rows = $db->select(<<<'SQL'
            SELECT n.nspname AS schema, c.relname AS name
              FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname IN ('identity', 'provisioning') AND c.relkind IN ('r', 'p')
             ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"
            SQL);
        $tables = [];
        foreach ($rows as $row) {
            $tables[$row->schema][] = $row->name;
        }

        return $tables;
    }

    private function assertCatalogInvariants(Connection $db): void
    {
        self::assertSame(0, $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_depend d
            JOIN pg_catalog.pg_namespace n ON n.oid = d.refobjid
            WHERE d.refclassid = 'pg_catalog.pg_namespace'::regclass AND n.nspname = 'public'
            SQL));
        self::assertSame(0, $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_constraint k
            JOIN pg_catalog.pg_class source ON source.oid = k.conrelid
            JOIN pg_catalog.pg_class target ON target.oid = k.confrelid
            WHERE k.contype = 'f' AND source.relnamespace <> target.relnamespace
            SQL));
        self::assertSame(0, $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_index i
            JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
            WHERE i.indrelid = 'identity.cp_identities'::regclass AND i.indisunique AND a.attname = 'phone'
            SQL));
        self::assertSame(0, $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_namespace n
            CROSS JOIN LATERAL pg_catalog.aclexplode(n.nspacl) acl
            WHERE n.nspname = 'public' AND acl.grantee = 0 AND acl.privilege_type = 'CREATE'
            SQL));
        self::assertSame(2, $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_namespace
            WHERE nspname IN ('identity', 'provisioning') AND nspowner = 'cp_owner'::regrole
            SQL));
        self::assertSame(0, $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname IN ('identity', 'provisioning') AND c.relkind = 'r'
              AND (c.relowner <> CASE WHEN n.nspname = 'provisioning' AND c.relname = 'schema_migrations'
                                      THEN 'cp_migrator'::regrole ELSE 'cp_owner'::regrole END
                   OR has_table_privilege('cp_runtime', c.oid, 'TRUNCATE')
                   OR has_table_privilege('cp_worker', c.oid, 'TRUNCATE')
                   OR NOT has_table_privilege('flexcrm_archiver', c.oid, 'SELECT'))
            SQL));

        $wrongTypes = $db->scalar(<<<'SQL'
            SELECT count(*) FROM information_schema.columns
            WHERE table_schema = 'provisioning'
              AND (
                  (column_name IN ('incarnation', 'last_incarnation', 'route_revision', 'recovery_generation')
                     AND (data_type <> 'character varying' OR character_maximum_length <> 128))
                  OR (column_name LIKE '%template_version' AND data_type <> 'integer')
                  OR (table_name = 'tenant_pg_templates' AND column_name = 'version' AND data_type <> 'integer')
                  OR (column_name = 'idempotency_key' AND character_maximum_length <> 96)
              )
            SQL);
        self::assertSame(0, $wrongTypes);
    }

    private function assertIdentityConstraints(Connection $db): void
    {
        $db->unprepared(<<<'SQL'
            INSERT INTO identity.cp_identities (id, primary_email, full_name, phone) VALUES
                ('018f0000-0000-7000-8000-000000000001', ' support@example.test ', 'Support', '+1000000000'),
                ('018f0000-0000-7000-8000-000000000002', 'target@example.test', 'Target', '+1000000000'),
                ('018f0000-0000-7000-8000-000000000003', 'approver@example.test', 'Approver', '+1000000000');
            SQL);
        self::assertSame('support@example.test', $db->scalar(
            "SELECT email_normalized FROM identity.cp_identities WHERE full_name = 'Support'",
        ));

        $grant = <<<'SQL'
            INSERT INTO identity.cp_impersonation_grants
                (support_identity_id, target_identity_id, approved_by_identity_id, target_account_id,
                 ticket_ref, reason, created_at, expires_at)
            VALUES ('018f0000-0000-7000-8000-000000000001', '018f0000-0000-7000-8000-000000000002', ?,
                    '018f0000-0000-7000-8000-000000000004', 'ticket:42', 'test',
                    CURRENT_TIMESTAMP, CURRENT_TIMESTAMP + CAST(? AS interval))
            SQL;
        foreach ([
            ['018f0000-0000-7000-8000-000000000001', '1 hour', 'chk_cp_impersonation_4eyes'],
            ['018f0000-0000-7000-8000-000000000003', '4 hours 1 second', 'chk_cp_impersonation_max_4h'],
        ] as [$approver, $ttl, $constraint]) {
            try {
                $db->insert($grant, [$approver, $ttl]);
                self::fail('Invalid impersonation grant was accepted.');
            } catch (QueryException $failure) {
                self::assertSame('23514', $failure->getCode());
                self::assertStringContainsString($constraint, $failure->getMessage());
            }
        }
        self::assertTrue($db->insert($grant, ['018f0000-0000-7000-8000-000000000003', '4 hours']));
    }

    private static function environment(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException('Required P2.1 acceptance variable is missing: '.$name);
        }

        return $value;
    }
}
