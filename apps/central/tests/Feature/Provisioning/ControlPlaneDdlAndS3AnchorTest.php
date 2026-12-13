<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Provisioning;

use FlexChassis\Outbox\DirtySet\RuntimePoisonedException;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Testing\PostgresAdmin;
use FlexChassis\Testing\ProvisioningScenarioTestCase;
use FlexChassis\Testing\TestGuardConfig;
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

    public function test_fresh_control_plane_ddl_roles_and_security_constraints(): void
    {
        $database = 'flexcrm_test_'.$this->guardConfig()->runId().'_cp';
        $this->createDatabase($database);
        $host = $this->catalog->host();
        $port = self::environment('TEST_PGPORT');
        $admin = (new PostgresAdmin(
            $host, $port, $database, self::environment('TEST_PGUSERNAME'), getenv('TEST_PGPASSWORD') ?: '',
        ))->catalog()->pdo();
        $admin->exec('ALTER DATABASE "'.$database.'" OWNER TO cp_owner');
        $admin->exec('CREATE SCHEMA integration AUTHORIZATION cp_owner');
        $admin->exec('GRANT USAGE, CREATE ON SCHEMA integration TO cp_migrator');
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
        self::assertCount(2, $migrator->run([$path, ...$migrator->paths()]));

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
                'cp_provisioning_sagas', 'cp_schema_states', 'tenant_pg_clusters', 'tenant_pg_control',
                'tenant_pg_lifecycle_operations', 'tenant_pg_lifecycle_outbox', 'tenant_pg_operations',
                'tenant_pg_provision_attempts', 'tenant_pg_resources', 'tenant_pg_templates',
            ],
        ], $this->tables($db));
        $this->assertCatalogInvariants($db);
        $this->assertIdentityConstraints($db);

        $previous = $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] ?? null;
        $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] = $database;
        try {
            self::assertCount(2, $migrator->rollback([$path], ['step' => 2]));
            self::assertSame([], $this->tables($db));
        } finally {
            if ($previous === null) {
                unset($_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB']);
            } else {
                $_ENV['FLEXCRM_CONFIRM_DESTRUCTIVE_DB'] = $previous;
            }
            foreach (['pgsql', 'control_plane', 'tenant_pg_catalog'] as $name) {
                $manager->disconnect($name);
            }
        }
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
        $app->make(Kernel::class)->bootstrap();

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
              AND (c.relowner <> 'cp_owner'::regrole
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
