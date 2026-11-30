<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Builds immutable PostgreSQL 19 Golden Template databases (`template_flexcrm_vN`) via a
 * staging `_build` database, pre-seeding `public.tenant_binding`, enforcing S21 migration hygiene,
 * locking `CONNECT` while preserving `ALLOW_CONNECTIONS = true` (`FM-25`), and registering in
 * `provisioning.tenant_pg_templates`.
 */
final readonly class GoldenTemplateBuilder
{
    /** @var list<string> */
    private const array DEFAULT_EXTENSIONS = ['ltree', 'btree_gist', 'pg_trgm', 'vector'];

    /** @var list<string> */
    private const array VENDOR_MIGRATION_PATTERNS = [
        '~(?:^|/)(?:vendor/(?:axiomasoft|knowkit|agentools)/|\.private(?:-vendor)?/)~i',
    ];

    public function __construct(
        private ClusterRoleBootstrapper $roles = new ClusterRoleBootstrapper(),
        private SchemaDigestCalculator $digest = new SchemaDigestCalculator(),
    ) {}

    /**
     * Builds, verifies, locks, and registers `template_flexcrm_v{N}` without mutating any live template in place.
     *
     * @param  callable(string, ?string): PDO  $dbConnector  Connects directly (:5432) to ($database, $roleOrNull)
     * @param  list<array{
     *     cell: string,
     *     paths?: list<string>,
     *     sql?: list<string>,
     *     runner?: Closure(PDO, string): void
     * }>  $orderedMigrations
     * @param  array{
     *     template_db_name?: ?string,
     *     template_id?: ?string,
     *     recovery_generation?: ?string,
     *     incarnation?: ?string,
     *     ownership_comment?: ?string,
     *     retire_previous?: bool,
     *     auto_load_migrations?: bool,
     *     migrator_paths?: list<string>,
     *     definer_owners?: array<string, string>,
     *     definer_execute_grants?: array<string, list<string>>,
     *     pre_install_definers?: list<string>,
     *     extensions?: list<string>,
     *     signing_key?: ?array{key_id: string, secret_key_base64url: string},
     *     catalog_verifier?: ?Closure(PDO, string, bool): array<string, mixed>,
     *     disconnect?: ?Closure(PDO): void
     * }  $options
     * @return array{
     *     template_id: string,
     *     version: int,
     *     db_name: string,
     *     staging_db_name: string,
     *     schema_hash: string,
     *     schema_digest: string,
     *     schema_digest_binary: string,
     *     marker: array{protocol: string, owner_id: string, resource_ref: string, incarnation: string, recovery_generation: string},
     *     manifest: array<string, mixed>,
     *     verification: array<string, mixed>
     * }
     */
    public function build(
        PDO $dbaPdo,
        PDO $controlPdo,
        callable $dbConnector,
        int $version,
        array $orderedMigrations = [],
        array $options = [],
    ): array {
        if ($version < 1) {
            throw new InvalidArgumentException("Template version must be >= 1; got {$version}.");
        }
        if ($dbaPdo->inTransaction() || $controlPdo->inTransaction()) {
            throw new RuntimeException('GoldenTemplateBuilder must run outside open database transactions.');
        }

        self::assertS21Compliance(
            (bool) ($options['auto_load_migrations'] ?? false),
            $options['migrator_paths'] ?? [],
            $orderedMigrations,
        );
        ClusterRoleBootstrapper::assertDbaSession($dbaPdo);

        $targetDb = self::resolveTemplateDbName($version, $options['template_db_name'] ?? null);
        $stagingDb = $targetDb.'_build';
        if (strlen($stagingDb) > 63) {
            throw new InvalidArgumentException("Staging template database name exceeds 63 bytes: {$stagingDb}");
        }

        $existsStmt = $dbaPdo->prepare('SELECT 1 FROM pg_catalog.pg_database WHERE datname = ?');
        $existsStmt->execute([$targetDb]);
        if ($existsStmt->fetchColumn() !== false) {
            throw new RuntimeException("Active template {$targetDb} already exists; templates must never be mutated in place.");
        }

        $templateId = $options['template_id'] ?? self::generateUuidV7();
        $incarnation = $options['incarnation'] ?? self::generateUuidV7();
        $recoveryGeneration = $options['recovery_generation'] ?? bin2hex(random_bytes(16));
        self::assertHex32($recoveryGeneration);

        $ownershipComment = $options['ownership_comment'] ?? null;
        $extensions = $options['extensions'] ?? self::DEFAULT_EXTENSIONS;
        $retirePrevious = (bool) ($options['retire_previous'] ?? true);

        // Recreate only the disposable `_build` staging database.
        $qStaging = ClusterRoleBootstrapper::quoteIdent($stagingDb);
        $qTarget = ClusterRoleBootstrapper::quoteIdent($targetDb);
        self::terminateConnections($dbaPdo, $stagingDb);
        $dbaPdo->exec("DROP DATABASE IF EXISTS {$qStaging} WITH (FORCE)");
        $dbaPdo->exec(
            "CREATE DATABASE {$qStaging} WITH TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER 'builtin' BUILTIN_LOCALE 'PG_UNICODE_FAST'",
        );
        $dbaPdo->exec("ALTER DATABASE {$qStaging} SET default_toast_compression = 'lz4'");
        if (is_string($ownershipComment) && $ownershipComment !== '') {
            $dbaPdo->exec("COMMENT ON DATABASE {$qStaging} IS ".$dbaPdo->quote($ownershipComment));
        }

        $stagingPdo = $dbConnector($stagingDb, null);
        self::assertConnectedTo($stagingPdo, $stagingDb);

        $marker = [
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => 'template:'.$targetDb,
            'incarnation' => $incarnation,
            'recovery_generation' => $recoveryGeneration,
        ];

        try {
            $this->initializeStagingCatalog($stagingPdo, $stagingDb, $extensions, $marker);

            if (($options['pre_install_definers'] ?? []) !== []) {
                $this->roles->bootstrapDefinerFunctions(
                    $stagingPdo,
                    $options['definer_owners'] ?? [],
                    $options['definer_execute_grants'] ?? [],
                    $options['pre_install_definers'],
                );
            }

            $this->runOrderedMigrations($stagingPdo, $stagingDb, $dbConnector, $orderedMigrations);

            $this->roles->bootstrapDefinerFunctions(
                $stagingPdo,
                $options['definer_owners'] ?? [],
                $options['definer_execute_grants'] ?? [],
            );

            $this->enforceBaselineObjectGrants($stagingPdo);

            if (isset($options['catalog_verifier'])) {
                $stagingVerify = ($options['catalog_verifier'])($stagingPdo, 'template', true);
                if (($stagingVerify['passed'] ?? false) !== true) {
                    throw new RuntimeException('Staging template failed catalog verification: '.json_encode($stagingVerify, JSON_THROW_ON_ERROR));
                }
            } else {
                $this->assertBuiltInTemplateInvariants($stagingPdo, $targetDb);
            }

            $schemaDigestHex = $this->digest->calculateHex($stagingPdo);
            $schemaDigestBinary = hex2bin($schemaDigestHex);
            if ($schemaDigestBinary === false || strlen($schemaDigestBinary) !== 32) {
                throw new RuntimeException('Invalid schema_digest binary output.');
            }
            $schemaHash = $this->digest->calculateTenantPostgresCatalogHash($stagingPdo);
        } finally {
            if ($stagingPdo->inTransaction()) {
                $stagingPdo->rollBack();
            }
            if (isset($options['disconnect'])) {
                ($options['disconnect'])($stagingPdo);
            }
            unset($stagingPdo);
        }

        // Terminate any residual backend on staging before atomic rename.
        self::terminateConnections($dbaPdo, $stagingDb);
        $dbaPdo->exec("ALTER DATABASE {$qStaging} RENAME TO {$qTarget}");
        if (is_string($ownershipComment) && $ownershipComment !== '') {
            $dbaPdo->exec("COMMENT ON DATABASE {$qTarget} IS ".$dbaPdo->quote($ownershipComment));
        }

        // FM-25: Keep ALLOW_CONNECTIONS = true so TemplateIntegrityVerifier connects live; restrict CONNECT to mgmt roles.
        $dbaPdo->exec("ALTER DATABASE {$qTarget} WITH IS_TEMPLATE = true ALLOW_CONNECTIONS = true");
        $dbaPdo->exec("REVOKE CONNECT, TEMPORARY ON DATABASE {$qTarget} FROM PUBLIC");
        $dbaPdo->exec("GRANT CONNECT ON DATABASE {$qTarget} TO cp_migrator, cp_maintenance");

        $liveVerification = ['passed' => true];
        $livePdo = $dbConnector($targetDb, null);
        self::assertConnectedTo($livePdo, $targetDb);
        try {
            if (isset($options['catalog_verifier'])) {
                $liveVerification = ($options['catalog_verifier'])($livePdo, 'template', false);
                if (($liveVerification['passed'] ?? false) !== true) {
                    throw new RuntimeException('Finalized template failed catalog verification: '.json_encode($liveVerification, JSON_THROW_ON_ERROR));
                }
            } else {
                $this->assertBuiltInTemplateInvariants($livePdo, $targetDb, verifyTemplateFlags: true);
                $liveVerification = [
                    'passed' => true,
                    'public_tables' => ['tenant_binding'],
                    'template_marker_rows' => 1,
                    'template_allow_connections' => true,
                    'violations' => 0,
                ];
            }
        } finally {
            if (isset($options['disconnect'])) {
                ($options['disconnect'])($livePdo);
            }
            unset($livePdo);
        }

        $this->registerTemplate($controlPdo, $templateId, $version, $targetDb, $schemaHash, $retirePrevious);

        $manifestPayload = [
            'template_id' => $templateId,
            'template_version' => $version,
            'db_name' => $targetDb,
            'canonical_schema_sha256' => $schemaHash,
            'schema_digest' => $schemaDigestHex,
        ];
        $manifest = $this->buildManifest($manifestPayload, $options['signing_key'] ?? null);

        return [
            'template_id' => $templateId,
            'version' => $version,
            'db_name' => $targetDb,
            'staging_db_name' => $stagingDb,
            'schema_hash' => $schemaHash,
            'schema_digest' => $schemaDigestHex,
            'schema_digest_binary' => $schemaDigestBinary,
            'marker' => $marker,
            'manifest' => $manifest,
            'verification' => $liveVerification,
        ];
    }

    /**
     * Retires and drops a superseded template ONLY after >= 24h retention and 0 active sagas/attempts.
     */
    public function retireTemplate(
        PDO $controlPdo,
        PDO $dbaPdo,
        int $version,
        DateTimeImmutable $retiredAt,
        ?DateTimeImmutable $now = null,
    ): bool {
        if ($dbaPdo->inTransaction() || $controlPdo->inTransaction()) {
            throw new RuntimeException('Template retirement must run outside transactions.');
        }
        ClusterRoleBootstrapper::assertDbaSession($dbaPdo);

        $now ??= new DateTimeImmutable();
        if (($now->getTimestamp() - $retiredAt->getTimestamp()) < 86400) {
            return false;
        }

        $tplStmt = $controlPdo->prepare('SELECT id, status, db_name FROM provisioning.tenant_pg_templates WHERE version = ?');
        $tplStmt->execute([$version]);
        $template = $tplStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($template) || $template['status'] !== 'retired') {
            return false;
        }

        $sagaStmt = $controlPdo->prepare(<<<'SQL'
            SELECT count(*) FROM provisioning.cp_provisioning_sagas
             WHERE template_version = ? AND state NOT IN ('COMPLETED', 'FAILED_COMPENSATED')
            SQL);
        $sagaStmt->execute([$version]);
        if ((int) $sagaStmt->fetchColumn() > 0) {
            return false;
        }

        $attemptStmt = $controlPdo->prepare(<<<'SQL'
            SELECT count(*) FROM provisioning.tenant_pg_provision_attempts
             WHERE template_version = ? AND status IN ('accepted', 'running', 'uncertain')
            SQL);
        $attemptStmt->execute([$version]);
        if ((int) $attemptStmt->fetchColumn() > 0) {
            return false;
        }

        $dbName = (string) $template['db_name'];
        $qDb = ClusterRoleBootstrapper::quoteIdent($dbName);
        self::terminateConnections($dbaPdo, $dbName);
        $dbaPdo->exec("ALTER DATABASE {$qDb} IS_TEMPLATE false");
        $dbaPdo->exec("DROP DATABASE IF EXISTS {$qDb} WITH (FORCE)");

        return true;
    }

    /**
     * @param  list<string>  $extensions
     * @param  array{protocol: string, owner_id: string, resource_ref: string, incarnation: string, recovery_generation: string}  $marker
     */
    private function initializeStagingCatalog(PDO $stagingPdo, string $stagingDb, array $extensions, array $marker): void
    {
        $qStaging = ClusterRoleBootstrapper::quoteIdent($stagingDb);
        $stagingPdo->exec("REVOKE ALL ON DATABASE {$qStaging} FROM PUBLIC");
        $stagingPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');

        $stagingPdo->exec('CREATE SCHEMA IF NOT EXISTS ext');
        foreach ($extensions as $ext) {
            if ($ext === 'citext') {
                throw new InvalidArgumentException('citext extension is forbidden (V8).');
            }
            $qExt = ClusterRoleBootstrapper::quoteIdent($ext);
            $stagingPdo->exec("CREATE EXTENSION IF NOT EXISTS {$qExt} SCHEMA ext");
        }
        $stagingPdo->exec('REVOKE ALL ON SCHEMA ext FROM PUBLIC');

        $all28Roles = implode(', ', array_map(
            ClusterRoleBootstrapper::quoteIdent(...),
            array_keys(ClusterRoleBootstrapper::roleDefinitions()),
        ));
        $stagingPdo->exec("GRANT USAGE ON SCHEMA ext TO {$all28Roles}");

        $publicReaders = [
            'crm_core_runtime', 'crm_core_worker', 'crm_core_maintenance', 'crm_core_migrator',
            'office_files_runtime', 'office_files_worker', 'office_files_maintenance', 'office_files_migrator',
            'comms_social_runtime', 'comms_social_worker', 'comms_social_maintenance', 'comms_social_migrator',
            'ai_gateway_runtime', 'ai_gateway_worker', 'ai_gateway_maintenance', 'ai_gateway_migrator',
            'cp_owner', 'cp_migrator', 'cp_maintenance',
            'org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator',
        ];
        $stagingPdo->exec('GRANT USAGE ON SCHEMA public TO '.implode(', ', $publicReaders));

        $this->roles->bootstrapDatabaseSchemaPrivileges($stagingPdo);

        $stagingPdo->beginTransaction();
        try {
            $stagingPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");
            $stagingPdo->exec('SET LOCAL ROLE cp_owner');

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
                ALTER TABLE public.tenant_binding ENABLE ROW LEVEL SECURITY;
                CREATE POLICY p_tenant_binding_select ON public.tenant_binding
                    AS PERMISSIVE FOR SELECT
                    TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
                       office_files_runtime, office_files_worker, office_files_maintenance,
                       comms_social_runtime, comms_social_worker, comms_social_maintenance,
                       ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                       org_tree_reader, flexcrm_archiver, flexcrm_replicator
                    USING (true);
                SQL);

            $insert = $stagingPdo->prepare(<<<'SQL'
                INSERT INTO public.tenant_binding (
                    singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation
                ) VALUES (true, ?, ?, ?, ?, ?)
                SQL);
            $insert->execute([
                $marker['protocol'],
                $marker['owner_id'],
                $marker['resource_ref'],
                $marker['incarnation'],
                $marker['recovery_generation'],
            ]);

            $stagingPdo->exec('REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC');
            $stagingPdo->exec(<<<'SQL'
                GRANT SELECT ON TABLE public.tenant_binding
                    TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
                       office_files_runtime, office_files_worker, office_files_maintenance,
                       comms_social_runtime, comms_social_worker, comms_social_maintenance,
                       ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                       org_tree_reader, flexcrm_archiver, flexcrm_replicator;
                GRANT SELECT, UPDATE ON TABLE public.tenant_binding TO cp_migrator, cp_owner;
                SQL);
            $stagingPdo->exec('RESET ROLE');

            $stagingPdo->commit();
        } catch (Throwable $failure) {
            if ($stagingPdo->inTransaction()) {
                $stagingPdo->rollBack();
            }
            throw $failure;
        }
    }

    /**
     * @param  callable(string, ?string): PDO  $dbConnector
     * @param  list<array{cell: string, paths?: list<string>, sql?: list<string>, runner?: Closure(PDO, string): void}>  $orderedMigrations
     */
    private function runOrderedMigrations(
        PDO $stagingPdo,
        string $stagingDb,
        callable $dbConnector,
        array $orderedMigrations,
    ): void {
        foreach ($orderedMigrations as $step) {
            $cell = $step['cell'];
            if (!in_array($cell, ClusterRoleBootstrapper::CELL_PREFIXES, true) || $cell === 'cp') {
                throw new InvalidArgumentException("Invalid tenant migration cell prefix: {$cell}");
            }
            $migratorRole = $cell.'_migrator';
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
                unset($migratorPdo);
            }
        }

        // Keep unused parameter check silent if future hooks inspect staging directly.
        unset($stagingPdo);
    }

    private function enforceBaselineObjectGrants(PDO $stagingPdo): void
    {
        $stagingPdo->beginTransaction();
        try {
            $schemas = array_keys(ClusterRoleBootstrapper::TENANT_SCHEMA_OWNERS);
            foreach ($schemas as $schema) {
                $qSchema = ClusterRoleBootstrapper::quoteIdent($schema);
                $stagingPdo->exec("REVOKE ALL ON ALL TABLES IN SCHEMA {$qSchema} FROM PUBLIC");
                $stagingPdo->exec("GRANT SELECT ON ALL TABLES IN SCHEMA {$qSchema} TO flexcrm_archiver, flexcrm_replicator");
                $stagingPdo->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA {$qSchema} TO flexcrm_archiver, flexcrm_replicator");
            }
            $stagingPdo->commit();
        } catch (Throwable $failure) {
            if ($stagingPdo->inTransaction()) {
                $stagingPdo->rollBack();
            }
            throw $failure;
        }
    }

    private function assertBuiltInTemplateInvariants(PDO $pdo, string $targetDb, bool $verifyTemplateFlags = false): void
    {
        $publicTables = $pdo->query(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
             ORDER BY c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        if ($publicTables !== ['tenant_binding']) {
            throw new RuntimeException('public schema must contain strictly tenant_binding; found: '.implode(',', $publicTables));
        }

        $markerRows = (int) $pdo->query('SELECT count(*) FROM public.tenant_binding')->fetchColumn();
        if ($markerRows !== 1) {
            throw new RuntimeException("public.tenant_binding must have exactly 1 row; found {$markerRows}.");
        }

        $badViews = $pdo->query(<<<'SQL'
            SELECT n.nspname || '.' || c.relname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
               AND (
                   c.relkind = 'm'
                   OR (c.relkind = 'v' AND NOT ('security_invoker=true' = ANY(coalesce(c.reloptions, ARRAY[]::text[]))))
               )
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        if ($badViews !== []) {
            throw new RuntimeException('Views without security_invoker=true or materialized views detected (FM-11): '.implode(', ', $badViews));
        }

        $badDefiners = $pdo->query(<<<'SQL'
            SELECT n.nspname || '.' || p.proname
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE p.prosecdef
               AND n.nspname NOT IN ('pg_catalog', 'information_schema', 'ext')
               AND (
                   pg_catalog.has_function_privilege('public', p.oid, 'EXECUTE')
                   OR NOT EXISTS (
                       SELECT 1 FROM unnest(coalesce(p.proconfig, ARRAY[]::text[])) cfg
                        WHERE cfg ~ '^search_path=pg_catalog\s*,(?:.*,)?\s*pg_temp$'
                   )
               )
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        if ($badDefiners !== []) {
            throw new RuntimeException('Unsafe SECURITY DEFINER routine detected (FM-13): '.implode(', ', $badDefiners));
        }

        $bannedTypes = $pdo->query(<<<'SQL'
            SELECT n.nspname || '.' || c.relname || '.' || a.attname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid
              JOIN pg_catalog.pg_type t ON t.oid = a.atttypid
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
               AND a.attnum > 0 AND NOT a.attisdropped AND t.typname IN ('float4', 'float8', 'citext')
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        if ($bannedTypes !== []) {
            throw new RuntimeException('Banned column types detected (V8): '.implode(', ', $bannedTypes));
        }

        if ($verifyTemplateFlags) {
            $dbRow = $pdo->query('SELECT datistemplate, datallowconn FROM pg_catalog.pg_database WHERE datname = current_database()')
                ->fetch(PDO::FETCH_ASSOC);
            if (!is_array($dbRow) || !in_array($dbRow['datistemplate'], [true, 't'], true)
                || !in_array($dbRow['datallowconn'], [true, 't'], true)) {
                throw new RuntimeException("Template {$targetDb} must have datistemplate = true and datallowconn = true (FM-25).");
            }
        }
    }

    private function registerTemplate(
        PDO $controlPdo,
        string $templateId,
        int $version,
        string $targetDb,
        string $schemaHash,
        bool $retirePrevious,
    ): void {
        $controlPdo->beginTransaction();
        try {
            if ($retirePrevious) {
                $retire = $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'retired' WHERE version <> ? AND status = 'ready'");
                $retire->execute([$version]);
            }

            $upsert = $controlPdo->prepare(<<<'SQL'
                INSERT INTO provisioning.tenant_pg_templates (id, version, status, db_name, schema_hash)
                VALUES (?, ?, 'ready', ?, ?)
                ON CONFLICT (version) DO UPDATE
                    SET status = 'ready', db_name = EXCLUDED.db_name, schema_hash = EXCLUDED.schema_hash
                SQL);
            $upsert->execute([$templateId, $version, $targetDb, $schemaHash]);
            $controlPdo->commit();
        } catch (Throwable $failure) {
            if ($controlPdo->inTransaction()) {
                $controlPdo->rollBack();
            }
            throw $failure;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{key_id: string, secret_key_base64url: string}|null  $signingKey
     * @return array<string, mixed>
     */
    private function buildManifest(array $payload, ?array $signingKey): array
    {
        $encodedPayload = $this->digest->encodeSortedJson($payload);
        $manifest = [
            'payload' => $payload,
            'digest' => hash('sha256', $encodedPayload),
        ];

        if ($signingKey !== null) {
            $secret = base64_decode(strtr($signingKey['secret_key_base64url'], '-_', '+/'), strict: true);
            if (!is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                throw new InvalidArgumentException('Invalid Ed25519 signing secret key.');
            }
            $signature = sodium_crypto_sign_detached("tenant-template-manifest/v1\0".$encodedPayload, $secret);
            $manifest['trusted_key_id'] = $signingKey['key_id'];
            $manifest['signature'] = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
        }

        return $manifest;
    }

    /**
     * @param  list<string>  $migratorPaths
     * @param  list<array<string, mixed>>  $orderedMigrations
     */
    private static function assertS21Compliance(bool $autoLoadMigrations, array $migratorPaths, array $orderedMigrations): void
    {
        if ($autoLoadMigrations) {
            throw new RuntimeException('S21 violation: packman.schema.auto_load_migrations must be false.');
        }
        $paths = $migratorPaths;
        foreach ($orderedMigrations as $step) {
            foreach ($step['paths'] ?? [] as $path) {
                $paths[] = $path;
            }
        }
        foreach ($paths as $path) {
            $normalized = str_replace('\\', '/', $path);
            foreach (self::VENDOR_MIGRATION_PATTERNS as $pattern) {
                if (preg_match($pattern, $normalized) === 1) {
                    throw new RuntimeException("S21 violation: vendor migration path forbidden: {$path}");
                }
            }
        }
    }

    private static function resolveTemplateDbName(int $version, ?string $override): string
    {
        $name = $override ?? "template_flexcrm_v{$version}";
        if (preg_match('/\A(?:template_flexcrm_v[0-9]+|flexcrm_test_[0-9a-f]{8}_tpl_v[0-9]+)\z/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid golden template database name: {$name}");
        }

        return $name;
    }

    private static function terminateConnections(PDO $dbaPdo, string $database): void
    {
        $stmt = $dbaPdo->prepare(<<<'SQL'
            SELECT pg_catalog.pg_terminate_backend(pid)
              FROM pg_catalog.pg_stat_activity
             WHERE datname = ? AND pid <> pg_catalog.pg_backend_pid()
            SQL);
        $stmt->execute([$database]);
    }

    private static function assertConnectedTo(PDO $pdo, string $database, ?string $expectedRole = null): void
    {
        $row = $pdo->query('SELECT pg_catalog.current_database() AS db, current_user AS role')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['db'] !== $database) {
            throw new RuntimeException("Expected PostgreSQL connection to {$database}.");
        }
        if ($expectedRole !== null && $row['role'] !== $expectedRole) {
            throw new RuntimeException("Expected connection role {$expectedRole}; got {$row['role']}.");
        }
    }

    private static function assertHex32(string $value): void
    {
        if (preg_match('/\A[0-9a-f]{32}\z/', $value) !== 1) {
            throw new InvalidArgumentException("Expected 32-hex recovery_generation; got {$value}.");
        }
    }

    private static function generateUuidV7(): string
    {
        $ms = (int) floor(microtime(true) * 1000.0);
        $bytes = random_bytes(16);
        $bytes[0] = chr(($ms >> 40) & 0xff);
        $bytes[1] = chr(($ms >> 32) & 0xff);
        $bytes[2] = chr(($ms >> 24) & 0xff);
        $bytes[3] = chr(($ms >> 16) & 0xff);
        $bytes[4] = chr(($ms >> 8) & 0xff);
        $bytes[5] = chr($ms & 0xff);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
