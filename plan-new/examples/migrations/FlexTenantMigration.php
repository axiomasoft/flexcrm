<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;

/**
 * Sealed base class for ALL Plane 2 tenant migrations (`acc_<hex>` and `template_flexcrm_vN`).
 * Connects via `<cell>_migrator` (`NOINHERIT`) and switches transaction ownership via `SET LOCAL ROLE <cell>_owner`
 * (`S07`, `CatalogVerifier` V1), eliminating `$connection` hardcodes and Golden Template regex bugs (`ADR-N34`).
 */
abstract class FlexTenantMigration extends Migration
{
    /**
     * `$connection` MUST remain null so `LaravelTenantMigrationExecutor` injects `tenant_direct`.
     */
    protected $connection = null;

    /**
     * Owning cluster schema-owner role (`crm_core_owner`, `office_files_owner`,
     * `messenger_owner`, `feed_owner`, `ai_gateway_owner`), granted to `<cell>_migrator`.
     */
    abstract protected function ownerRole(): string;

    /**
     * Target schema owned by this cell (`sales`, `access`, `files`, `messenger`, `feed`, `audit`, `ai`, etc.).
     */
    abstract protected function targetSchema(): string;

    abstract protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void;

    abstract protected function downTenant(ConnectionInterface $db): void;

    final public function up(): void
    {
        $db = $this->resolveTenantDirectConnection();
        $this->assertValidTargetDatabase($db);
        $owner = $this->assertSafeIdentifier($this->ownerRole());
        $schema = $this->assertSafeIdentifier($this->targetSchema());

        $db->statement("SET LOCAL ROLE {$owner}");
        $db->statement("SET LOCAL lock_timeout = '5s'");
        $db->statement("SET LOCAL statement_timeout = '60s'");

        $this->upTenant($db, new RlsPolicyBuilder($db, $schema));
    }

    final public function down(): void
    {
        $db = $this->resolveTenantDirectConnection();
        MigrationDownGuard::assertAllowed($db->getName() ?? 'tenant_direct');
        $owner = $this->assertSafeIdentifier($this->ownerRole());

        $db->statement("SET LOCAL ROLE {$owner}");
        $this->downTenant($db);
    }

    private function resolveTenantDirectConnection(): ConnectionInterface
    {
        return app('db')->connection($this->getConnection() ?? 'tenant_direct');
    }

    private function assertValidTargetDatabase(ConnectionInterface $db): void
    {
        $row = $db->selectOne('SELECT pg_catalog.current_database() AS db_name');
        $dbName = is_object($row) ? (string) ($row->db_name ?? '') : '';

        if (preg_match('/^(?:acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)$/', $dbName) !== 1) {
            throw new UnsafeMigrationDownException("Refusing tenant DDL on non-tenant database '{$dbName}'.");
        }
    }

    private function assertSafeIdentifier(string $ident): string
    {
        if (preg_match('/^[a-z][a-z0-9_]{1,62}$/', $ident) !== 1) {
            throw new \InvalidArgumentException("Unsafe PostgreSQL identifier '{$ident}'.");
        }

        return $ident;
    }
}
