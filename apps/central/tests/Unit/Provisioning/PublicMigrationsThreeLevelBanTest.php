<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Unit\Provisioning;

use FlexChassis\Kernel\KernelServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\LaravelTenantMigrationExecutor;
use FlexCrm\Modules\Provisioning\Infrastructure\Provisioning\GrantsApplier;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;

final class PublicMigrationsThreeLevelBanTest extends TestCase
{
    public function test_level_1_all_six_cells_configure_non_public_migrations_tables(): void
    {
        $root = dirname(__DIR__, 5);
        $centralConfig = (string) file_get_contents($root.'/apps/central/config/database.php');
        self::assertStringContainsString("'migrations' => 'provisioning.schema_migrations'", $centralConfig);

        foreach (['crm', 'files', 'messenger', 'feed', 'ai'] as $cell) {
            $cellConfig = (string) file_get_contents($root."/apps/{$cell}/config/database.php");
            self::assertStringContainsString(
                "'migrations' => 'meta.schema_migrations'",
                $cellConfig,
                "Expected meta.schema_migrations in apps/{$cell}/config/database.php",
            );
            self::assertStringNotContainsString("'table' => 'migrations'", $cellConfig);
        }
    }

    public function test_level_2_artisan_migrate_is_blocked_outside_central(): void
    {
        foreach (['crm', 'files', 'messenger', 'feed', 'ai'] as $tenantCell) {
            foreach (['migrate', 'migrate:fresh', 'migrate:rollback', 'migrate:install'] as $cmd) {
                try {
                    KernelServiceProvider::assertArtisanCommandAllowed($cmd, $tenantCell);
                    self::fail("Expected LogicException for {$cmd} in {$tenantCell}.");
                } catch (LogicException $e) {
                    self::assertStringContainsString($cmd, $e->getMessage());
                }
            }
        }

        // Control plane `central` and non-migrate commands in tenant cells remain allowed.
        KernelServiceProvider::assertArtisanCommandAllowed('migrate', 'central');
        KernelServiceProvider::assertArtisanCommandAllowed('migrate:status', 'central');
        KernelServiceProvider::assertArtisanCommandAllowed('cache:clear', 'crm');
        $this->addToAssertionCount(1);
    }

    public function test_level_3_bootstrap_revokes_public_create_and_executor_rejects_control_db(): void
    {
        $executedSql = [];
        $pdo = new class($executedSql) extends PDO {
            /** @param list<string> $log */
            public function __construct(private array &$log) {}

            public function inTransaction(): bool
            {
                return false;
            }

            public function beginTransaction(): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }

            public function exec(string $statement): int|false
            {
                $this->log[] = $statement;

                return 0;
            }
        };

        (new GrantsApplier())->bootstrapDatabaseHygieneAndExtensions($pdo, 'template_flexcrm_v1');
        self::assertContains('REVOKE CREATE ON SCHEMA public FROM PUBLIC', $executedSql);
        $joinedSql = implode("\n", $executedSql);
        self::assertStringContainsString('CREATE SCHEMA IF NOT EXISTS "meta" AUTHORIZATION "crm_core_owner"', $joinedSql);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS public.tenant_binding', $joinedSql);
        self::assertStringContainsString('ALTER TABLE public.tenant_binding OWNER TO crm_core_owner;', $joinedSql);

        // Executor strictly rejects flexcrm_control and system databases via regex filter.
        foreach (['flexcrm_control', 'postgres', 'template0', 'template1', 'flexcrm_test_1122aabb_cp'] as $forbiddenDb) {
            try {
                LaravelTenantMigrationExecutor::assertDatabaseAllowed($forbiddenDb);
                self::fail("Expected LogicException for forbidden database {$forbiddenDb}.");
            } catch (LogicException $e) {
                self::assertStringContainsString($forbiddenDb, $e->getMessage());
            }
        }

        LaravelTenantMigrationExecutor::assertDatabaseAllowed('acc_0123456789abcdef');
        LaravelTenantMigrationExecutor::assertDatabaseAllowed('template_flexcrm_v1');
        LaravelTenantMigrationExecutor::assertDatabaseAllowed('flexcrm_test_1122aabb_tpl_v1');
    }
}
