<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use InvalidArgumentException;
use PDO;
use Throwable;

final class PostgresSchemaPrivilegeBootstrapper
{
    /**
     * @param  array<string, string>  $schemasByOwnerPrefix
     * @param  list<string>  $partitionedSchemas
     */
    public function bootstrap(
        PDO $dbaPdo,
        array $schemasByOwnerPrefix = ClusterRoleCatalog::TENANT_SCHEMA_OWNERS,
        array $partitionedSchemas = ClusterRoleCatalog::PARTITIONED_TENANT_SCHEMAS,
    ): void {
        PostgresRoleProvisioner::assertDbaSession($dbaPdo);
        self::ensureGrantsApplierLoaded();

        $startedTx = !$dbaPdo->inTransaction();
        if ($startedTx) {
            $dbaPdo->beginTransaction();
        }
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");

            foreach ($schemasByOwnerPrefix as $schema => $prefix) {
                if (!in_array($prefix, ClusterRoleCatalog::CELL_PREFIXES, true)) {
                    throw new InvalidArgumentException("Unknown cell role prefix: {$prefix}");
                }
                $qSchema = ClusterRoleCatalog::quoteIdent($schema);
                $owner = ClusterRoleCatalog::quoteIdent($prefix.'_owner');
                $migrator = ClusterRoleCatalog::quoteIdent($prefix.'_migrator');
                $maintenance = ClusterRoleCatalog::quoteIdent($prefix.'_maintenance');
                $runtime = ClusterRoleCatalog::quoteIdent($prefix.'_runtime');
                $worker = ClusterRoleCatalog::quoteIdent($prefix.'_worker');

                $dbaPdo->exec("CREATE SCHEMA IF NOT EXISTS {$qSchema} AUTHORIZATION {$owner}");
                $dbaPdo->exec("REVOKE ALL ON SCHEMA {$qSchema} FROM PUBLIC");
                $dbaPdo->exec("GRANT USAGE, CREATE ON SCHEMA {$qSchema} TO {$owner}, {$migrator}");
                $dbaPdo->exec("GRANT USAGE ON SCHEMA {$qSchema} TO {$maintenance}, {$runtime}, {$worker}, flexcrm_archiver, flexcrm_replicator");
                $dbaPdo->exec("REVOKE USAGE, UPDATE ON ALL SEQUENCES IN SCHEMA {$qSchema} FROM flexcrm_archiver");

                foreach ([$owner, $migrator] as $creator) {
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE ALL ON TABLES FROM PUBLIC");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE USAGE, UPDATE ON SEQUENCES FROM flexcrm_archiver");

                    if ($schema === 'identity') {
                        GrantsApplier::restrictIdentityDefaults($dbaPdo, $creator);
                    } elseif (!in_array($schema, ['integration', 'cp_integration'], true)) {
                        $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$runtime}, {$worker}, {$maintenance}");
                        $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT USAGE, SELECT ON SEQUENCES TO {$runtime}, {$worker}, {$maintenance}");
                    } else {
                        // Integration outbox tables are mutated strictly via SECURITY DEFINER APIs.
                        $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE ALL ON TABLES FROM {$runtime}, {$worker}");
                        $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$maintenance}");
                    }
                }

                if ($schema === 'identity') {
                    GrantsApplier::applyIdentityGrants($dbaPdo);
                }

                if (in_array($schema, $partitionedSchemas, true)) {
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} REVOKE ALL ON TABLES FROM PUBLIC");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} REVOKE USAGE, UPDATE ON SEQUENCES FROM flexcrm_archiver");
                }
            }

            // Bounded cross-cell schema USAGE strictly for narrow SECURITY DEFINER RPC invocation (0 raw table grants).
            $plane2Callers = 'crm_core_runtime, crm_core_worker, crm_core_maintenance, '
                .'office_files_runtime, office_files_worker, office_files_maintenance, '
                .'messenger_runtime, messenger_worker, messenger_maintenance, '
                .'feed_runtime, feed_worker, feed_maintenance, '
                .'ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance';
            foreach (['org', 'access', 'integration'] as $sharedSchema) {
                if (isset($schemasByOwnerPrefix[$sharedSchema])) {
                    $qShared = ClusterRoleCatalog::quoteIdent($sharedSchema);
                    $dbaPdo->exec("GRANT USAGE ON SCHEMA {$qShared} TO {$plane2Callers}");
                }
            }
            if (isset($schemasByOwnerPrefix['ai_pxm'])) {
                $dbaPdo->exec('GRANT USAGE ON SCHEMA "ai_pxm" TO crm_core_runtime, crm_core_worker');
            }

            if ($startedTx) {
                $dbaPdo->commit();
            }
        } catch (Throwable $failure) {
            if ($startedTx && $dbaPdo->inTransaction()) {
                $dbaPdo->rollBack();
            }
            throw $failure;
        }
    }

    private static function ensureGrantsApplierLoaded(): void
    {
        if (!class_exists(GrantsApplier::class)) {
            $path = dirname(__DIR__, 6).'/tools/db-verify/src/GrantsApplier.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
    }
}
