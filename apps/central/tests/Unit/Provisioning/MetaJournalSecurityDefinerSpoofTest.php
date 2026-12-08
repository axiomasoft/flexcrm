<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\LaravelTenantMigrationExecutor;
use Illuminate\Database\ConnectionInterface;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MetaJournalSecurityDefinerSpoofTest extends TestCase
{
    public function test_bootstrap_meta_migration_enforces_security_definer_42501_and_p0002_guards(): void
    {
        $root = dirname(__DIR__, 5);
        $path = $root.'/apps/crm/database/migrations/2026_01_01_000001_create_tenant_meta_journal_and_binding.php';
        $sql = (string) file_get_contents($path);

        self::assertStringContainsString('SECURITY DEFINER', $sql);
        self::assertStringContainsString('SET search_path = pg_catalog, meta, pg_temp', $sql);
        self::assertStringContainsString("IF session_user !~ '_migrator\$'", $sql);
        self::assertStringContainsString("WHEN 'crm_core_migrator'     THEN ARRAY['meta', 'crm', 'vertical']", $sql);
        self::assertStringContainsString("WHEN 'ai_gateway_migrator'   THEN ARRAY['ai']", $sql);
        self::assertStringContainsString("pg_catalog.split_part(p_migration_id, ':', 1) <> p_cell_id", $sql);
        self::assertStringContainsString("USING ERRCODE = '42501'", $sql);
        self::assertStringContainsString("USING ERRCODE = 'P0002'", $sql);
        self::assertStringContainsString('ALTER TABLE meta.schema_migrations ENABLE ROW LEVEL SECURITY;', $sql);
        self::assertStringContainsString('ALTER TABLE meta.schema_migrations FORCE ROW LEVEL SECURITY;', $sql);
        self::assertStringContainsString('GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE meta.schema_migrations TO crm_core_maintenance;', $sql);
        self::assertStringContainsString('REVOKE ALL ON FUNCTION meta.record_migration_applied_v1(integer, text, text, text, text, char(64), integer) FROM PUBLIC;', $sql);
        self::assertStringContainsString('REVOKE ALL ON FUNCTION meta.list_applied_migrations_v1() FROM PUBLIC;', $sql);

        // Runtime/worker roles must never receive EXECUTE on meta.*_v1 or privileges on meta.schema_migrations.
        self::assertStringNotContainsString('GRANT EXECUTE ON FUNCTION meta.record_migration_applied_v1(integer, text, text, text, text, char(64), integer) TO crm_core_runtime', $sql);
        self::assertStringNotContainsString('GRANT SELECT ON TABLE meta.schema_migrations TO crm_core_runtime', $sql);
    }

    public function test_executor_rejects_non_flex_tenant_migration_and_non_null_connection(): void
    {
        $entry = [
            'migration_id' => 'crm:2026_01_01_000001_test',
            'cell' => 'crm',
            'ddl_phase' => 'expand',
            'transactional' => true,
        ];

        try {
            LaravelTenantMigrationExecutor::assertMigrationInstanceMatchesManifest(new \stdClass(), $entry);
            self::fail('Expected LogicException for non-FlexTenantMigration.');
        } catch (LogicException $e) {
            self::assertStringContainsString(FlexTenantMigration::class, $e->getMessage());
        }

        $badConn = new class extends FlexTenantMigration {
            protected $connection = 'pgsql';

            public function cell(): string { return 'crm'; }

            protected function ownerRole(): string { return 'crm_core_owner'; }

            protected function targetSchema(): string { return 'meta'; }

            protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void {}

            protected function downTenant(ConnectionInterface $db): void {}
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('$connection === null');
        LaravelTenantMigrationExecutor::assertMigrationInstanceMatchesManifest($badConn, $entry);
    }

    public function test_registered_vertical_migrations_match_their_host_schema_and_role(): void
    {
        $root = dirname(__DIR__, 5);
        $manifest = json_decode((string) file_get_contents($root.'/architecture/manifests/tenant-migrations.json'), true, flags: JSON_THROW_ON_ERROR);
        $modules = json_decode((string) file_get_contents($root.'/architecture/manifests/modules.json'), true, flags: JSON_THROW_ON_ERROR);
        $byPath = array_column($modules['modules'], null, 'path');
        $roles = $manifest['role_contours']['crm_core'];
        $hosts = [];
        foreach ($manifest['migrations'] as $entry) {
            if ($entry['cell'] !== 'vertical') {
                continue;
            }

            $modulePath = dirname(ManifestValidator::originalPath($entry['path']), 3);
            self::assertArrayHasKey($modulePath, $byPath);
            $package = $byPath[$modulePath];
            $migration = require $root.'/'.$entry['path'];
            LaravelTenantMigrationExecutor::assertMigrationInstanceMatchesManifest($migration, $entry, $package, $roles);
            $hosts[$entry['vertical_slug']] = $package['cell'];
        }

        self::assertSame('crm', $hosts['construction']);
        self::assertSame('crm', $hosts['hospitality']);
    }

    #[DataProvider('invalidVerticalOwners')]
    public function test_vertical_registration_cannot_authorize_another_host_schema_or_phase(
        array $entryOverrides,
        array $moduleOverrides,
        array $roleOverrides,
    ): void {
        $root = dirname(__DIR__, 5);
        $manifest = json_decode((string) file_get_contents($root.'/architecture/manifests/tenant-migrations.json'), true, flags: JSON_THROW_ON_ERROR);
        $modules = json_decode((string) file_get_contents($root.'/architecture/manifests/modules.json'), true, flags: JSON_THROW_ON_ERROR);
        $entry = array_find($manifest['migrations'], static fn (array $entry): bool => ($entry['vertical_slug'] ?? '') === 'hospitality');
        $byPath = array_column($modules['modules'], null, 'path');
        $modulePath = dirname(ManifestValidator::originalPath($entry['path']), 3);
        self::assertArrayHasKey($modulePath, $byPath);
        $module = $byPath[$modulePath];
        $migration = require $root.'/'.$entry['path'];

        $this->expectException(LogicException::class);
        LaravelTenantMigrationExecutor::assertMigrationInstanceMatchesManifest(
            $migration,
            array_replace($entry, $entryOverrides),
            array_replace($module, $moduleOverrides),
            array_replace($manifest['role_contours']['crm_core'], $roleOverrides),
        );
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>}> */
    public static function invalidVerticalOwners(): array
    {
        return [
            'foreign journal cell' => [['cell' => 'files'], [], []],
            'host as journal cell' => [['cell' => 'crm', 'phase' => 'core_cells'], [], []],
            'core phase' => [['phase' => 'core_cells'], [], []],
            'other vertical' => [['vertical_slug' => 'construction', 'target_schemas' => ['vert_construction']], [], []],
            'foreign target' => [['target_schemas' => ['vert_construction']], [], []],
            'foreign package path' => [[], ['path' => 'modules/verticals/Construction'], []],
            'core package' => [[], ['kind' => 'core'], []],
            'foreign host' => [[], ['cell' => 'files'], []],
            'foreign owner role' => [[], [], ['owner' => 'office_files_owner']],
        ];
    }

    public function test_executor_fails_closed_when_legacy_public_migrations_exists(): void
    {
        $root = dirname(__DIR__, 5);
        $manifest = json_decode((string) file_get_contents($root.'/architecture/manifests/tenant-migrations.json'), true, 512, JSON_THROW_ON_ERROR);

        $pdo = new class extends \PDO {
            public function __construct() {}

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                return new class($query) extends \PDOStatement {
                    public function __construct(private readonly string $query) {}

                    public function fetch(int $mode = \PDO::FETCH_DEFAULT, int $cursorOrientation = \PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        if (str_contains($this->query, 'current_database()')) {
                            return [
                                'db' => 'acc_0123456789abcdef',
                                'login_role' => 'crm_core_migrator',
                                'pg_major' => 19,
                            ];
                        }

                        return false;
                    }

                    public function fetchColumn(int $column = 0): mixed
                    {
                        return str_contains($this->query, "to_regclass('public.migrations')") ? true : false;
                    }
                };
            }
        };

        $executor = new LaravelTenantMigrationExecutor();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Legacy public.migrations table detected');
        $executor->executePending(
            roleConnector: static fn (string $db, string $role): \PDO => $pdo,
            database: 'acc_0123456789abcdef',
            manifest: $manifest,
            workspaceRoot: $root,
        );
    }
}
