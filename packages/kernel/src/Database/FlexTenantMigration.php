<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Database;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Sealed base class for tenant database migrations.
 * Enforces null $connection, target database allowlist matching, and strict
 * transaction-scoped SET LOCAL ROLE switching to the owning schema role.
 */
abstract class FlexTenantMigration extends Migration
{
    private const string IDENT_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

    /** Must remain null so the active tenant or template connection is never overridden. */
    protected $connection = null;

    /** Neutral regex for tenant, template, and run-scoped test database names. */
    public const string DEFAULT_ALLOWED_DB_PATTERN = '/\A(?:acc_[0-9a-f]{16,64}|template_[a-z][a-z0-9_]*_v[0-9]+|[a-z][a-z0-9_]*_test_[a-z0-9_]+)\z/';

    final public function up(): void
    {
        $db = $this->resolveConnection();
        $this->assertTargetDatabaseAllowed($db);
        $owner = self::assertSafeIdentifier($this->ownerRole(), 'ownerRole');
        $schema = self::assertSafeIdentifier($this->targetSchema(), 'targetSchema');

        $db->statement(sprintf('SET LOCAL ROLE "%s"', $owner));
        $db->statement("SET LOCAL lock_timeout = '5s'");
        $db->statement("SET LOCAL statement_timeout = '60s'");

        $this->upTenant($db, new RlsPolicyBuilder($db, $schema));
    }

    final public function down(): void
    {
        $db = $this->resolveConnection();
        $this->assertTargetDatabaseAllowed($db);
        $this->assertDownAllowed($db);
        $owner = self::assertSafeIdentifier($this->ownerRole(), 'ownerRole');

        $db->statement(sprintf('SET LOCAL ROLE "%s"', $owner));
        $this->downTenant($db);
    }

    /**
     * Owning cluster schema-owner role granted to the active migrator login.
     */
    abstract protected function ownerRole(): string;

    /**
     * Target PostgreSQL schema owned by this migration.
     */
    abstract protected function targetSchema(): string;

    abstract protected function upTenant(ConnectionInterface $db, RlsPolicyBuilder $rls): void;

    abstract protected function downTenant(ConnectionInterface $db): void;

    protected function allowedDatabasePattern(): string
    {
        return self::DEFAULT_ALLOWED_DB_PATTERN;
    }

    protected function migrationDownGuardConfig(): ?MigrationDownGuardConfig
    {
        return null;
    }

    protected function resolveTenantConnection(): ConnectionInterface
    {
        if (function_exists('app')) {
            $container = app();
            if (is_object($container) && method_exists($container, 'bound') && $container->bound('db')) {
                return $container->make('db')->connection('tenant_direct');
            }
        }

        if (class_exists(DB::class)) {
            return DB::connection('tenant_direct');
        }

        throw new LogicException('No tenant database connection is available.');
    }

    protected function assertDownAllowed(ConnectionInterface $db): void
    {
        $connectionName = method_exists($db, 'getName') && is_string($db->getName()) && $db->getName() !== ''
            ? $db->getName()
            : 'tenant_direct';

        MigrationDownGuard::assertAllowed(
            connection: $connectionName,
            config: $this->migrationDownGuardConfig(),
            dbConnection: $db,
        );
    }

    private function resolveConnection(): ConnectionInterface
    {
        if ($this->connection !== null) {
            throw new LogicException('FlexTenantMigration::$connection must remain null.');
        }

        return $this->resolveTenantConnection();
    }

    private function assertTargetDatabaseAllowed(ConnectionInterface $db): void
    {
        $name = method_exists($db, 'getDatabaseName') ? (string) $db->getDatabaseName() : '';
        if ($name === '') {
            $row = $db->selectOne('SELECT pg_catalog.current_database() AS db_name');
            $name = is_object($row) ? (string) ($row->db_name ?? '') : (is_array($row) ? (string) ($row['db_name'] ?? '') : '');
        }

        if ($name === '' || preg_match($this->allowedDatabasePattern(), $name) !== 1) {
            throw new LogicException(sprintf('Refusing to run tenant migration on non-tenant database "%s".', $name));
        }
    }

    private static function assertSafeIdentifier(string $identifier, string $label): string
    {
        if (preg_match(self::IDENT_PATTERN, $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid PostgreSQL identifier for %s: "%s".', $label, $identifier));
        }

        return $identifier;
    }
}
