<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

use FlexChassis\Kernel\Database\FlexTenantMigration;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\LaravelTenantMigrationExecutor;
use Illuminate\Database\ConnectionInterface;
use LogicException;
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
}
