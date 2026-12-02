<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use PDO;

/**
 * Thin backward-compatible facade for PostgreSQL 19 cluster role, schema privilege,
 * and SECURITY DEFINER bootstrap operations.
 */
final class ClusterRoleBootstrapper
{
    /** @var list<string> */
    public const array CELL_PREFIXES = ClusterRoleCatalog::CELL_PREFIXES;

    /** @var list<string> */
    public const array UTILITY_ROLES = ClusterRoleCatalog::UTILITY_ROLES;

    /** @var list<string> */
    public const array PARTITIONED_TENANT_SCHEMAS = ClusterRoleCatalog::PARTITIONED_TENANT_SCHEMAS;

    /** @var array<string, string> */
    public const array TENANT_SCHEMA_OWNERS = ClusterRoleCatalog::TENANT_SCHEMA_OWNERS;

    /** @var array<string, string> */
    public const array CONTROL_SCHEMA_OWNERS = ClusterRoleCatalog::CONTROL_SCHEMA_OWNERS;

    public function __construct(
        private readonly PostgresRoleProvisioner $roles = new PostgresRoleProvisioner(),
        private readonly PostgresSchemaPrivilegeBootstrapper $schemas = new PostgresSchemaPrivilegeBootstrapper(),
        private readonly PostgresDefinerBootstrapper $definers = new PostgresDefinerBootstrapper(),
    ) {}

    /** @return array<string, array<string, mixed>> */
    public static function roleDefinitions(): array
    {
        return ClusterRoleCatalog::roleDefinitions();
    }

    /** @return list<string> */
    public static function loginRoleNames(): array
    {
        return ClusterRoleCatalog::loginRoleNames();
    }

    /**
     * @param  array<string, string>  $loginPasswords
     * @return array{roles_provisioned: int, cell_roles: int, utility_roles: int, password_encryption: string}
     */
    public function bootstrapClusterRoles(PDO $dbaPdo, #[\SensitiveParameter] array $loginPasswords): array
    {
        return $this->roles->provision($dbaPdo, $loginPasswords);
    }

    /**
     * @param  array<string, string>  $schemasByOwnerPrefix
     * @param  list<string>  $partitionedSchemas
     */
    public function bootstrapDatabaseSchemaPrivileges(
        PDO $dbaPdo,
        array $schemasByOwnerPrefix = self::TENANT_SCHEMA_OWNERS,
        array $partitionedSchemas = self::PARTITIONED_TENANT_SCHEMAS,
    ): void {
        $this->schemas->bootstrap($dbaPdo, $schemasByOwnerPrefix, $partitionedSchemas);
    }

    /**
     * @param  array<string, string>  $ownerOverrides
     * @param  array<string, list<string>>  $executeGrants
     * @param  list<string>  $preInstallSqlStatements
     * @param  list<string>  $definerGrantSchemas
     */
    public function bootstrapDefinerFunctions(
        PDO $dbaPdo,
        array $ownerOverrides = [],
        array $executeGrants = [],
        array $preInstallSqlStatements = [],
        array $definerGrantSchemas = ['org', 'access', 'tasks', 'files', 'messenger', 'notifications', 'feed', 'office_ops'],
    ): void {
        $this->definers->bootstrap($dbaPdo, $ownerOverrides, $executeGrants, $preInstallSqlStatements, $definerGrantSchemas);
    }

    public static function assertDbaSession(PDO $pdo): void
    {
        PostgresRoleProvisioner::assertDbaSession($pdo);
    }

    public static function quoteIdent(string $identifier): string
    {
        return ClusterRoleCatalog::quoteIdent($identifier);
    }
}
