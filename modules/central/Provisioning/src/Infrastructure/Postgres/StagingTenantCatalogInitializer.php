<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use Closure;
use FlexCrm\Modules\Provisioning\Application\Services\TemplateHygienePolicy;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Initializes the staging Golden Template database (`ext` extensions, `public.tenant_binding`
 * table + RLS + grants, schema privileges) and runs ordered tenant-cell migrations.
 */
final readonly class StagingTenantCatalogInitializer
{
    public function __construct(
        private ClusterRoleBootstrapper $roles = new ClusterRoleBootstrapper(),
        private TemplateHygienePolicy $policy = new TemplateHygienePolicy(),
    ) {}

    /** @param list<string> $extensions @param array<string, string> $marker */
    public function initialize(PDO $stagingPdo, string $stagingDb, array $extensions, array $marker): void
    {
        $qStaging = ClusterRoleCatalog::quoteIdent($stagingDb);
        $stagingPdo->exec("GRANT CONNECT ON DATABASE {$qStaging} TO crm_core_migrator, office_files_migrator, messenger_migrator, feed_migrator, ai_gateway_migrator");
        $stagingPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
        $stagingPdo->exec('CREATE SCHEMA IF NOT EXISTS ext');
        foreach ($extensions as $ext) {
            $this->policy->assertExtensionAllowed($ext);
            $stagingPdo->exec('CREATE EXTENSION IF NOT EXISTS '.ClusterRoleCatalog::quoteIdent($ext).' SCHEMA ext');
        }
        $stagingPdo->exec('REVOKE ALL ON SCHEMA ext FROM PUBLIC');
        $allRoles = implode(', ', array_map(ClusterRoleCatalog::quoteIdent(...), array_keys(ClusterRoleCatalog::roleDefinitions())));
        $stagingPdo->exec("GRANT USAGE ON SCHEMA ext TO {$allRoles}");
        $publicReaders = 'crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, '
            .'office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator, '
            .'messenger_runtime, messenger_worker, messenger_maintenance, messenger_migrator, '
            .'feed_runtime, feed_worker, feed_maintenance, feed_migrator, '
            .'ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, ai_gateway_migrator, '
            .'cp_owner, cp_migrator, cp_maintenance, org_tree_reader, flexcrm_archiver, flexcrm_replicator';
        $stagingPdo->exec("GRANT USAGE ON SCHEMA public TO {$publicReaders}");
        $this->roles->bootstrapDatabaseSchemaPrivileges($stagingPdo);

        $stagingPdo->beginTransaction();
        try {
            $stagingPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");
            self::createBinding($stagingPdo, $marker);
            $stagingPdo->commit();
        } catch (Throwable $failure) {
            if ($stagingPdo->inTransaction()) {
                $stagingPdo->rollBack();
            }
            throw $failure;
        }
    }

    /** @param array{protocol: string, owner_id: string, resource_ref: string, incarnation: string, recovery_generation: string} $marker */
    public static function createBinding(PDO $stagingPdo, array $marker, bool $signed = false): void
    {
        $stagingPdo->exec(<<<'SQL'
            CREATE TABLE public.tenant_binding (
                singleton           boolean      PRIMARY KEY DEFAULT true,
                protocol            varchar(128) NOT NULL,
                owner_id            varchar(128) NOT NULL,
                resource_ref        varchar(128) NOT NULL,
                incarnation         varchar(128) NOT NULL,
                recovery_generation varchar(128) NOT NULL,
                CONSTRAINT chk_tenant_binding_singleton CHECK (singleton)
            );
            ALTER TABLE public.tenant_binding OWNER TO cp_owner;
            ALTER TABLE public.tenant_binding ENABLE ROW LEVEL SECURITY;
            CREATE POLICY p_tenant_binding_select ON public.tenant_binding
                AS PERMISSIVE FOR SELECT
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
                   office_files_runtime, office_files_worker, office_files_maintenance,
                   messenger_runtime, messenger_worker, messenger_maintenance,
                   feed_runtime, feed_worker, feed_maintenance,
                   ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                   cp_migrator, cp_maintenance, org_tree_reader, flexcrm_archiver, flexcrm_replicator
                USING (true);
            CREATE POLICY p_tenant_binding_update ON public.tenant_binding
                AS PERMISSIVE FOR UPDATE TO cp_migrator, cp_owner USING (true) WITH CHECK (true);
            SQL);
        if ($signed) {
            $stagingPdo->exec(<<<'SQL'
                ALTER TABLE public.tenant_binding
                    ADD COLUMN binding_id smallint GENERATED ALWAYS AS (CASE WHEN singleton THEN 1::smallint END) STORED,
                    ADD COLUMN account_id uuid GENERATED ALWAYS AS (
                        CASE WHEN resource_ref LIKE 'account:%' THEN substring(resource_ref, 9)::uuid END
                    ) STORED,
                    ADD COLUMN plane_kind text GENERATED ALWAYS AS (
                        CASE WHEN resource_ref LIKE 'account:%' THEN 'tenant_data' ELSE 'tenant_template' END
                    ) STORED,
                    ADD COLUMN legal_hold_active boolean NOT NULL DEFAULT false,
                    ADD COLUMN template_version integer CHECK (template_version >= 1),
                    ADD COLUMN schema_digest char(64) CHECK (schema_digest ~ '^[0-9a-f]{64}$'),
                    ADD COLUMN schema_digest_signature text,
                    ADD COLUMN signing_kid text,
                    ADD CONSTRAINT chk_tenant_binding_resource CHECK (
                        resource_ref ~ '^template:template_flexcrm_v[1-9][0-9]*$'
                        OR resource_ref = 'account:' || account_id::text AND account_id IS NOT NULL
                    ),
                    ADD CONSTRAINT chk_tenant_binding_signature CHECK (
                        num_nonnulls(template_version, schema_digest, schema_digest_signature, signing_kid) IN (0, 4)
                        AND (schema_digest_signature IS NULL OR schema_digest_signature ~ '^[A-Za-z0-9_-]{86}$')
                        AND (signing_kid IS NULL OR btrim(signing_kid) <> '')
                    );
                SQL);
        }
        $stagingPdo->prepare('INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, ?, ?, ?, ?, ?)')
            ->execute([$marker['protocol'], $marker['owner_id'], $marker['resource_ref'], $marker['incarnation'], $marker['recovery_generation']]);
        $stagingPdo->exec('REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC');
        $stagingPdo->exec(<<<'SQL'
            GRANT SELECT ON TABLE public.tenant_binding
                TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
                   office_files_runtime, office_files_worker, office_files_maintenance,
                   messenger_runtime, messenger_worker, messenger_maintenance,
                   feed_runtime, feed_worker, feed_maintenance,
                   ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                   org_tree_reader, flexcrm_archiver, flexcrm_replicator;
            GRANT SELECT, UPDATE ON TABLE public.tenant_binding TO cp_migrator, cp_owner;
            GRANT SELECT ON TABLE public.tenant_binding TO cp_maintenance;
            SQL);
    }

    /** @param list<array<string, mixed>> $orderedMigrations */
    public function runOrderedMigrations(string $stagingDb, callable $dbConnector, array $orderedMigrations, ?Closure $disconnect = null): void
    {
        foreach ($orderedMigrations as $step) {
            $cell = $step['cell'];
            $prefix = ClusterRoleCatalog::TENANT_ROLE_PREFIXES[$cell]
                ?? throw new InvalidArgumentException("Invalid tenant migration cell: {$cell}");
            $migratorRole = $prefix.'_migrator';
            $migratorPdo = $dbConnector($stagingDb, $migratorRole);
            self::assertConnectedTo($migratorPdo, $stagingDb, $migratorRole);
            try {
                if (isset($step['runner'])) {
                    ($step['runner'])($migratorPdo, $stagingDb);
                } elseif (isset($step['paths']) && $step['paths'] !== []) {
                    foreach ($step['paths'] as $path) {
                        if (!is_file($path)) {
                            throw new RuntimeException("Migration file does not exist: {$path}");
                        }
                        if (!str_ends_with($path, '.sql')) {
                            throw new RuntimeException("Non-SQL migration {$path} requires an explicit runner closure.");
                        }
                        $sql = file_get_contents($path);
                        if (!is_string($sql)) {
                            throw new RuntimeException("Cannot read migration SQL file: {$path}");
                        }
                        $migratorPdo->exec($sql);
                    }
                }
                foreach ($step['sql'] ?? [] as $sql) {
                    $migratorPdo->exec($sql);
                }
            } finally {
                if ($disconnect !== null) {
                    $disconnect($migratorPdo);
                }
                unset($migratorPdo);
            }
        }
    }

    public static function assertConnectedTo(PDO $pdo, string $database, ?string $expectedRole = null): void
    {
        $row = $pdo->query('SELECT pg_catalog.current_database() AS db, current_user AS role')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['db'] !== $database) {
            throw new RuntimeException("Expected PostgreSQL connection to {$database}.");
        }
        if ($expectedRole !== null && $row['role'] !== $expectedRole) {
            throw new RuntimeException("Expected connection role {$expectedRole}; got {$row['role']}.");
        }
    }
}
