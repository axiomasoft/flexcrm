<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use Closure;
use FlexCrm\Modules\Provisioning\Domain\ProvisioningSaga;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\DirectClusterConnectionFactory;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\PostgresClusterProbe;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\StagingTemplateProvisioner;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use PDO;
use RuntimeException;
use Throwable;

final readonly class TenantDatabaseCloner
{
    private const string CONNECT_ROLES = 'crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator, '
        .'office_files_runtime, office_files_worker, office_files_maintenance, office_files_migrator, '
        .'messenger_runtime, messenger_worker, messenger_maintenance, messenger_migrator, '
        .'feed_runtime, feed_worker, feed_maintenance, feed_migrator, '
        .'ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance, ai_gateway_migrator, flexcrm_archiver, flexcrm_replicator';

    private DirectClusterConnectionFactory $connections;

    public function __construct(
        private Repository $config,
        private PostCloneVerifier $verifier,
        ?DirectClusterConnectionFactory $connections = null,
    ) {
        $this->connections = $connections ?? new DirectClusterConnectionFactory($config);
    }

    public static function registerWorker(Application $app): void
    {
        ProvisioningBindings::registerWorker($app);
    }

    public static function simulationRunId(): string
    {
        if (!DirectClusterConnectionFactory::isTestingEnvironment()) {
            throw new RuntimeException('Simulation provisioning is strictly restricted to the testing environment.');
        }
        $runId = getenv('FLEXCRM_TEST_RUN_ID');
        if (!is_string($runId) || preg_match('/\A[0-9a-f]{8}\z/', $runId) !== 1) {
            throw new RuntimeException('Simulation provisioning requires a valid 8-hex FLEXCRM_TEST_RUN_ID.');
        }

        return $runId;
    }

    public function management(string $cluster): PDO
    {
        return $this->connections->management($cluster);
    }

    public function tenant(object $resource, string $profile): PDO
    {
        return $this->connections->connect($resource->cluster_id, self::accountDatabase($resource->database_name, allowSimulation: true), $profile);
    }

    public function routeRef(string $cluster, string $kind): string
    {
        return $this->connections->routeRef($cluster, $kind);
    }

    public function systemIdentifier(PDO $management): string
    {
        return PostgresClusterProbe::systemIdentifier($management);
    }

    /** @return array{pid: int, started: string} */
    public function backend(PDO $pdo): array
    {
        return PostgresClusterProbe::backend($pdo);
    }

    /** @param array{pid: int, started: string} $backend */
    public function backendIsActive(PDO $management, array $backend): bool
    {
        return PostgresClusterProbe::backendIsActive($management, $backend);
    }

    /** @param Closure(array): void $recordIntent @param Closure(string): void $recordOid @param Closure(): void $assertLease */
    public function clone(
        PDO $management, object $resource, object $template,
        Closure $recordIntent, Closure $recordOid, Closure $assertLease,
        bool $isSimResource = false,
    ): void {
        self::outsideTransaction($management);
        $database = self::accountDatabase($resource->database_name, allowSimulation: $isSimResource, requireSimulation: $isSimResource);
        if (!preg_match('/\Atemplate_flexcrm_v[1-9][0-9]*\z/', $template->db_name)
            || $template->db_name !== 'template_flexcrm_v'.$resource->template_version
            || preg_match('/\A[0-9a-f]{64}\z/', $template->schema_hash ?? '') !== 1
            || PostgresClusterProbe::database($management, $database) !== null) {
            throw new RuntimeException('Clone target or template is ineligible.');
        }

        $count = $management->query("SELECT count(*) FROM pg_catalog.pg_database WHERE datname ~ '^acc_(?:[0-9a-f]{16,32}|[0-9a-f]{16}_sim_[0-9a-f]{8})$'")->fetchColumn();
        if ((int) $count >= 500) {
            throw new RuntimeException('Physical tenant database hard cap reached.');
        }
        $templates = new StagingTemplateProvisioner();
        $physicalTemplate = $templates->physicalTemplate($management, $template->db_name);
        if ($physicalTemplate === null || !$physicalTemplate['is_template']) {
            throw new RuntimeException('Template is not published.');
        }
        $sealed = !$physicalTemplate['allow_connections'];
        if ($sealed) {
            $catalogIdentity = ['id' => $template->id, 'db_name' => $template->db_name, 'schema_hash' => $template->schema_hash];
            if (!$templates->matchesPhysical($physicalTemplate, $catalogIdentity, (int) $resource->template_version)
                || $physicalTemplate['identity']['marker']['protocol'] !== 'tenant.binding/1') {
                throw new RuntimeException('Sealed source does not match the catalog identity.');
            }
            $marker = $physicalTemplate['identity']['marker'];
        } else {
            if (($physicalTemplate['identity']['marker']['protocol'] ?? null) === 'tenant.binding/1') {
                throw new RuntimeException('The published source lost its seal.');
            }
            // Earlier published templates remained connectable. Qualify their original marker in place.
            $source = $this->connections->connect($resource->cluster_id, $template->db_name, 'management');
            $marker = $this->verifier->template($source, $template->db_name, (int) $resource->template_version, $template->schema_hash);
            $source = null;
        }
        $recordIntent($marker);
        $assertLease();

        $management->exec("CREATE DATABASE {$database} TEMPLATE {$template->db_name} STRATEGY WAL_LOG ALLOW_CONNECTIONS false");
        if ($isSimResource) {
            PostgresClusterProbe::tagSimulationDatabase($management, $database, self::simulationRunId());
        }
        $physical = PostgresClusterProbe::database($management, $database) ?? throw new RuntimeException('Clone OID is unavailable.');
        $recordOid($physical['oid']);
        $assertLease();
        $management->exec("REVOKE ALL ON DATABASE {$database} FROM PUBLIC");
        $management->exec("ALTER DATABASE {$database} ALLOW_CONNECTIONS true");

        $this->stamp($resource, $marker, $template->schema_hash, $sealed);
        $assertLease();
        $management->exec("GRANT CONNECT ON DATABASE {$database} TO ".self::CONNECT_ROLES);
    }

    /** @param Closure(): void $assertDropFence */
    public function dropUnactivated(
        PDO $management, object $account, object $resource, ?string $originalOid, array $templateMarker, Closure $assertDropFence,
    ): void {
        self::outsideTransaction($management);
        ProvisioningSaga::assertUnactivated($account);
        $assertDropFence();
        $name = self::accountDatabase($resource->database_name, allowSimulation: true);
        $physical = PostgresClusterProbe::database($management, $name);
        if ($physical === null) {
            return;
        }
        if ($originalOid === null || $originalOid !== $physical['oid'] || $physical['datistemplate'] !== false
            || $physical['owner'] !== $management->query('SELECT current_user')->fetchColumn()) {
            throw new RuntimeException('Original provisioning database OID or owner cannot be established.');
        }

        PostgresClusterProbe::assertNoDependants($management, $name, $originalOid);
        if ($physical['datallowconn'] === false) {
            $assertDropFence();
            $management->exec("REVOKE ALL ON DATABASE {$name} FROM PUBLIC");
            $management->exec("REVOKE CONNECT ON DATABASE {$name} FROM ".self::CONNECT_ROLES);
            $management->exec("ALTER DATABASE {$name} ALLOW_CONNECTIONS true");
        }
        $tenant = $this->tenant($resource, 'management');
        $tenant->exec('SET ROLE cp_owner');
        $marker = PostCloneVerifier::readMarker($tenant);
        $tenant = null;
        if ($marker !== PostCloneVerifier::expected($resource) && $marker !== $templateMarker) {
            throw new RuntimeException('Original provisioning marker could not be established.');
        }

        $assertDropFence();
        $management->exec("ALTER DATABASE {$name} ALLOW_CONNECTIONS false");
        PostgresClusterProbe::assertNoDependants($management, $name, $originalOid);
        $assertDropFence();
        $management->exec("DROP DATABASE IF EXISTS {$name} WITH (FORCE)");
    }

    /** @param array<string, string> $templateMarker */
    private function stamp(object $resource, array $templateMarker, string $expectedHash, bool $sealed): void
    {
        $tenant = $this->tenant($resource, 'management');
        $this->verifier->assertSchemaHash($tenant, $expectedHash);
        $tenant->beginTransaction();
        try {
            $tenant->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
            $tenant->exec('SET LOCAL ROLE cp_owner');
            if (PostCloneVerifier::readMarker($tenant, lock: true) !== $templateMarker) {
                throw new RuntimeException('Clone does not carry the original template marker.');
            }
            if ($sealed) {
                $this->verifier->verifySealedClone($tenant, (int) $resource->template_version, $this->config->get('tenant_postgres.template_public_keys', []));
            }
            $update = $tenant->prepare("UPDATE public.tenant_binding SET protocol = 'tenant.binding/1', resource_ref = ?, incarnation = ?, recovery_generation = ? WHERE singleton AND owner_id = 'tenant-postgres'");
            $update->execute([$resource->resource_ref, $resource->incarnation, $resource->recovery_generation]);
            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Could not stamp exactly one tenant binding.');
            }
            $tenant->commit();
        } catch (Throwable $failure) {
            if ($tenant->inTransaction()) {
                $tenant->rollBack();
            }
            throw $failure;
        }
    }

    private static function accountDatabase(string $name, bool $allowSimulation = false, bool $requireSimulation = false): string
    {
        if (!$requireSimulation && preg_match('/\Aacc_[0-9a-f]{32}\z/', $name) === 1) {
            return $name;
        }
        if ($allowSimulation && preg_match('/\Aacc_[0-9a-f]{16}_sim_([0-9a-f]{8})\z/', $name, $match) === 1
            && $match[1] === self::simulationRunId()) {
            return $name;
        }
        throw new RuntimeException('Invalid provisioning database name.');
    }

    private static function outsideTransaction(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Provisioning DDL requires autocommit.');
        }
    }
}
