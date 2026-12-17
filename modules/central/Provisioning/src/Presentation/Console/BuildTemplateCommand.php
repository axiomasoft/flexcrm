<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Presentation\Console;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Domain\Migrations\ManifestValidator;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\LaravelTenantMigrationExecutor;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\TemplateMigrationWorkers;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ConsoleDirectPdoHelper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\ClusterRoleBootstrapper;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\SchemaDigestCalculator as TemplateCatalogHash;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\StagingTemplateProvisioner;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresTemplateCatalogRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Provisioning\GrantsApplier;
use FlexCrm\Modules\Provisioning\Infrastructure\Provisioning\PartitionLifecycleManager;
use FlexCrm\Modules\Provisioning\Infrastructure\Templates\SchemaDigestCalculator;
use FlexCrm\Modules\Provisioning\Infrastructure\Verification\CatalogVerifier;
use FlexCrm\Modules\Provisioning\Infrastructure\Verification\RoleMatrixVerifier;
use Illuminate\Console\Command;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * 9-step Artisan command building, verifying, signing, sealing, and registering an
 * immutable PostgreSQL 19 Golden Template database (`template_flexcrm_vN`, `ADR-N34`).
 */
final class BuildTemplateCommand extends Command
{
    protected $signature = 'flexcrm:template:build
        {version? : Target integer template version}
        {--template-version= : Target integer template version (legacy alias)}
        {--template-db= : Explicit target template database name}
        {--manifest=architecture/manifests/tenant-migrations.json : Path to tenant-migrations.json}
        {--signing-kid=template-k1 : Ed25519 signing key identifier}
        {--json : Emit JSON result}';

    /** @var list<string> */
    protected $aliases = ['cp:template:build'];

    protected $description = 'Build, verify (V1-V8 + RoleMatrix), sign (Ed25519), seal, and register a PG 19 Golden Template';

    public function handle(): int
    {
        $rawVersion = $this->argument('version') ?? $this->option('template-version') ?? '1';
        $version = (int) $rawVersion;
        if ($version < 1) {
            throw new InvalidArgumentException("Template version must be >= 1; got {$version}.");
        }

        $host = ConsoleDirectPdoHelper::requireEnv('DB_HOST');
        $port = ConsoleDirectPdoHelper::requireEnv('DB_PORT');
        $controlDb = ConsoleDirectPdoHelper::requireEnv('DB_DATABASE');
        $dbaUser = ConsoleDirectPdoHelper::requireEnv('DB_USERNAME');
        $dbaPassword = getenv('DB_PASSWORD');
        $sslmode = ConsoleDirectPdoHelper::resolveSslMode();

        $connect = static function (string $database, ?string $role = null) use ($host, $port, $dbaUser, $dbaPassword, $sslmode): PDO {
            $user = $role ?? $dbaUser;
            $pass = $role === null
                ? (is_string($dbaPassword) ? $dbaPassword : '')
                : (string) (getenv('FLEXCRM_DB_PASSWORD_'.strtoupper($role)) ?: '');
            if ($pass === '' && $role !== null) {
                throw new RuntimeException("Missing explicit password for role {$role}.");
            }

            return ConsoleDirectPdoHelper::connect($host, $port, $database, $user, $pass, $sslmode);
        };

        $workspace = dirname(__DIR__, 6);
        $manifestPath = (string) ($this->option('manifest') ?: 'architecture/manifests/tenant-migrations.json');
        $validator = new ManifestValidator();
        $manifest = $validator->validateFromWorkspace($workspace, $manifestPath);

        $signingSecret = getenv('FLEXCRM_TEMPLATE_SIGNING_SECRET_KEY') ?: '';
        if (!is_string($signingSecret) || $signingSecret === '') {
            throw new RuntimeException('FLEXCRM_TEMPLATE_SIGNING_SECRET_KEY is required to sign the Golden Template digest.');
        }

        $dbaPdo = $connect($controlDb, null);
        $result = self::executeBuildPipeline(
            dbaPdo: $dbaPdo,
            controlPdo: $dbaPdo,
            roleConnector: $connect,
            version: $version,
            manifest: $manifest,
            workspaceRoot: $workspace,
            signingKey: [
                'key_id' => (string) ($this->option('signing-kid') ?: 'template-k1'),
                'secret_key_base64url' => $signingSecret,
            ],
            templateDbOverride: $this->option('template-db') ?: null,
            workers: new TemplateMigrationWorkers($workspace, $manifestPath, $host, $port, $sslmode),
        );

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));
        } else {
            $this->info(sprintf(
                'Built and sealed Golden Template %s (schema_digest=%s, migrations=%d).',
                $result['db_name'],
                $result['schema_digest'],
                $result['applied_migrations'],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * Asserts the session is directly connected to PostgreSQL 19 (not PgBouncer)
     * without hardcoding port 5432 (`ADR-N34`).
     */
    public static function assertDirectPg19Session(PDO $dbaPdo): void
    {
        $row = $dbaPdo->query(<<<'SQL'
            SELECT pg_catalog.current_setting('pgbouncer.pool_mode', true) IS NULL AS is_direct,
                   pg_catalog.current_setting('server_version_num')::integer / 10000 AS pg_major
            SQL)->fetch(PDO::FETCH_ASSOC);

        $isDirect = is_array($row) && ClusterRoleCatalog::asBool($row['is_direct'] ?? false);
        $pgMajor = is_array($row) ? (int) ($row['pg_major'] ?? 0) : 0;

        if (!$isDirect) {
            throw new RuntimeException('flexcrm:template:build requires a direct PostgreSQL connection (pgbouncer.pool_mode must be NULL).');
        }
        if ($pgMajor !== 19) {
            throw new RuntimeException("flexcrm:template:build requires PostgreSQL 19; connected to major version {$pgMajor}.");
        }
    }

    /**
     * Executes the exact 9-step Golden Template build pipeline with automatic `DROP DATABASE`
     * rollback on any step failure before final registration.
     *
     * @param  callable(string, ?string): PDO  $roleConnector
     * @param  array<string, mixed>  $manifest
     * @param  array{key_id: string, secret_key_base64url: string}  $signingKey
     * @return array{
     *     version: int,
     *     db_name: string,
     *     resource_ref: string,
     *     applied_migrations: int,
     *     partitions_ensured: array<string, list<string>>,
     *     schema_digest: string,
     *     signature: string,
     *     signing_kid: string,
     *     status: string
     * }
     */
    public static function executeBuildPipeline(
        PDO $dbaPdo,
        PDO $controlPdo,
        callable $roleConnector,
        int $version,
        array $manifest,
        string $workspaceRoot,
        #[\SensitiveParameter] array $signingKey,
        ?string $templateDbOverride = null,
        GrantsApplier $grantsApplier = new GrantsApplier(),
        LaravelTenantMigrationExecutor $migrationExecutor = new LaravelTenantMigrationExecutor(),
        PartitionLifecycleManager $partitionManager = new PartitionLifecycleManager(),
        CatalogVerifier $catalogVerifier = new CatalogVerifier(),
        RoleMatrixVerifier $roleMatrixVerifier = new RoleMatrixVerifier(),
        SchemaDigestCalculator $digestCalculator = new SchemaDigestCalculator(),
        ?TemplateMigrationWorkers $workers = null,
    ): array {
        if ($version < 1) {
            throw new InvalidArgumentException("Template version must be >= 1; got {$version}.");
        }
        if ($dbaPdo->inTransaction()) {
            throw new RuntimeException('CREATE DATABASE requires autocommit outside any active transaction.');
        }

        self::assertDirectPg19Session($dbaPdo);

        $dbName = $templateDbOverride ?? "template_flexcrm_v{$version}";
        $stagingDb = $dbName.'_build';
        if (preg_match(LaravelTenantMigrationExecutor::STAGING_DATABASE_REGEX, $stagingDb) !== 1
            || !str_ends_with($dbName, '_v'.$version) || strlen($stagingDb) > 63) {
            throw new InvalidArgumentException("Invalid template database name for version {$version}: {$dbName}");
        }
        $resourceRef = 'template:template_flexcrm_v'.$version;
        $qDb = ClusterRoleCatalog::quoteIdent($dbName);
        $qStaging = ClusterRoleCatalog::quoteIdent($stagingDb);
        $templateDba = new StagingTemplateProvisioner();
        $catalog = new PostgresTemplateCatalogRepository($templateDba);
        $catalog->assertOutsideTransaction($controlPdo, $dbaPdo);
        $catalog->assertSameCluster($controlPdo, $dbaPdo);
        // Cluster DDL and the control table must commit in one local PostgreSQL transaction.
        $publication = $controlPdo === $dbaPdo ? $dbaPdo : $roleConnector((string) $controlPdo->query('SELECT current_database()')->fetchColumn(), null);
        $catalog->assertSameCluster($publication, $controlPdo);
        $createdOid = null;
        $templatePdo = null;

        try {
            $dbaPdo->exec("CREATE DATABASE {$qStaging} TEMPLATE template0 ENCODING 'UTF8' STRATEGY WAL_LOG ALLOW_CONNECTIONS false");
            $createdOid = (string) ($templateDba->physicalTemplate($dbaPdo, $stagingDb)['oid'] ?? throw new RuntimeException('Cannot establish the staging database OID.'));
            $dbaPdo->exec("REVOKE ALL ON DATABASE {$qStaging} FROM PUBLIC");
            $dbaPdo->exec("ALTER DATABASE {$qStaging} ALLOW_CONNECTIONS true");
            $templatePdo = $roleConnector($stagingDb, null);
            $marker = [
                'protocol' => 'tenant.binding/1', 'owner_id' => 'tenant-postgres', 'resource_ref' => $resourceRef,
                'incarnation' => UuidV7::generate(), 'recovery_generation' => bin2hex(random_bytes(16)),
            ];
            $grantsApplier->bootstrapDatabaseHygieneAndExtensions($templatePdo, $stagingDb, $marker);

            $applied = $workers !== null ? $workers->apply($stagingDb, $manifest) : $migrationExecutor->executePending(
                roleConnector: static fn (string $db, string $role): PDO => $roleConnector($db, $role),
                database: $stagingDb,
                manifest: $manifest,
                workspaceRoot: $workspaceRoot,
            )['applied_count'];

            // Prepare partitions using each domain’s registered cadence.
            $partitions = $partitionManager->ensureFuturePartitions($templatePdo, 3);

            // Step 5: Apply canonical grants + ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner
            $templatePdo->exec('ALTER TABLE public.tenant_binding OWNER TO cp_owner');
            (new ClusterRoleBootstrapper())->bootstrapDefinerFunctions($templatePdo, preInstallSqlStatements: [
                'GRANT USAGE ON SCHEMA org TO org_tree_reader',
                'GRANT SELECT (company_id, department_id, user_id) ON org.org_department_members TO org_tree_reader',
                'GRANT SELECT (id, company_id, path, deleted_at) ON org.org_departments TO org_tree_reader',
                'GRANT SELECT (company_id, user_id, deleted_at) ON org.org_company_members TO org_tree_reader',
                'GRANT SELECT (id, status, seat_state, deleted_at) ON org.org_users TO org_tree_reader',
            ]);
            $grantsApplier->applyCanonicalGrants($templatePdo, 'template', $marker);

            // Step 6: Verify CatalogVerifier V1-V8 and exhaustive RoleMatrixVerifier (0 LIMIT 1)
            $catalogVerifier->verifyAllOrFail($templatePdo, 'template', true);
            $roleMatrixVerifier->verifyFullCatalogOrFail($templatePdo, 'template');

            // Step 7: Compute RFC 8785 JCS SHA-256 schema_digest + Ed25519 signature -> public.tenant_binding
            $signed = $digestCalculator->computeAndSign(
                pdo: $templatePdo,
                signingKey: $signingKey,
                resourceRef: $resourceRef,
                templateVersion: $version,
                writeToBinding: true,
            );

            $templatePdo->exec('SET search_path = "$user", public');
            $catalogHash = (new TemplateCatalogHash())->calculateTenantPostgresCatalogHash($templatePdo);
            $templateId = UuidV7::generate();
            $templatePdo = null;
            self::closeDatabase($dbaPdo, $stagingDb);

            // PostgreSQL exposes the final name only when both the rename and sealing commit.
            $publication->beginTransaction();
            try {
                StagingTemplateProvisioner::recordIdentity($publication, $stagingDb, $dbName, $createdOid, $templateId, $version, $catalogHash, $marker);
                $publication->exec("ALTER DATABASE {$qStaging} RENAME TO {$qDb}");
                $publication->exec("ALTER DATABASE {$qDb} WITH IS_TEMPLATE true");
                $catalog->registerSealedTemplate($publication, $templateId, $version, $dbName, $catalogHash);
                $publication->commit();
            } catch (Throwable $failure) {
                if ($publication->inTransaction()) {
                    $publication->rollBack();
                }
                throw $failure;
            }

            return [
                'template_id' => $templateId,
                'schema_hash' => $catalogHash,
                'version' => $version,
                'db_name' => $dbName,
                'resource_ref' => $resourceRef,
                'applied_migrations' => $applied,
                'partitions_ensured' => $partitions,
                'schema_digest' => $signed['schema_digest'],
                'signature' => $signed['signature'],
                'signing_kid' => $signed['signing_kid'],
                'status' => 'READY',
            ];
        } catch (Throwable $failure) {
            $templatePdo = null;
            if ($createdOid !== null) {
                try {
                    $staging = $templateDba->physicalTemplate($dbaPdo, $stagingDb);
                    if ($staging !== null && (string) $staging['oid'] === $createdOid && !$staging['is_template']) {
                        self::closeDatabase($dbaPdo, $stagingDb);
                        $dbaPdo->exec("DROP DATABASE {$qStaging}");
                    }
                } catch (Throwable) {
                    // Preserve original build failure after best-effort cleanup.
                }
            }
            throw $failure;
        }
    }

    private static function closeDatabase(PDO $dbaPdo, string $database): void
    {
        $dbaPdo->exec('ALTER DATABASE '.ClusterRoleCatalog::quoteIdent($database).' ALLOW_CONNECTIONS false');
        $terminate = $dbaPdo->prepare('SELECT pg_catalog.pg_terminate_backend(pid, 5000) FROM pg_catalog.pg_stat_activity WHERE datname = ?');
        $terminate->execute([$database]);
    }
}
