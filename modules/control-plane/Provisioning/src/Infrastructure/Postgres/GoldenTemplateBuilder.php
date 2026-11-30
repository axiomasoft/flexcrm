<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use Closure;
use DateTimeImmutable;
use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\DbVerify\GrantsApplier;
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
        self::ensureDbVerifyLoaded();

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

        if ($orderedMigrations === []) {
            throw new InvalidArgumentException('At least one ordered tenant migration is required.');
        }
        self::assertSameCluster($controlPdo, $dbaPdo);

        $template = $this->loadTemplate($controlPdo, $version);
        if ($template !== null && ($template['status'] !== 'building' || $template['db_name'] !== $targetDb)) {
            throw new RuntimeException("Template version {$version} is already registered.");
        }

        $verify = $options['catalog_verifier'] ?? (new CatalogVerifier())->verify(...);
        $qStaging = ClusterRoleBootstrapper::quoteIdent($stagingDb);
        $qTarget = ClusterRoleBootstrapper::quoteIdent($targetDb);
        $physical = $this->physicalTemplate($dbaPdo, $targetDb);
        $templateId = $template['id'] ?? $options['template_id'] ?? self::generateUuidV7();

        if ($physical === null) {
            $staging = $this->physicalTemplate($dbaPdo, $stagingDb);
            $canRename = $template !== null && $staging !== null
                && $this->matchesPhysical($staging, $template, $version);
            if (!$canRename) {
                if ($staging !== null || $template !== null) {
                    throw new RuntimeException("Unverified or in-progress staging database {$stagingDb}.");
                }
                $marker = [
                    'protocol' => 'tenant-postgres/v1',
                    'owner_id' => 'tenant-postgres',
                    'resource_ref' => 'template:v'.$version,
                    'incarnation' => $options['incarnation'] ?? self::generateUuidV7(),
                    'recovery_generation' => $options['recovery_generation'] ?? bin2hex(random_bytes(16)),
                ];
                self::assertHex32($marker['recovery_generation']);
                $dbaPdo->exec(
                    "CREATE DATABASE {$qStaging} WITH TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER 'builtin' BUILTIN_LOCALE 'PG_UNICODE_FAST' ALLOW_CONNECTIONS false",
                );
                try {
                    $dbaPdo->exec("REVOKE ALL ON DATABASE {$qStaging} FROM PUBLIC");
                    $dbaPdo->exec("ALTER DATABASE {$qStaging} SET default_toast_compression = 'lz4'");
                    $ownershipComment = $options['ownership_comment'] ?? null;
                    if (is_string($ownershipComment) && $ownershipComment !== '') {
                        $dbaPdo->exec("COMMENT ON DATABASE {$qStaging} IS ".$dbaPdo->quote($ownershipComment));
                    }
                    $dbaPdo->exec("ALTER DATABASE {$qStaging} ALLOW_CONNECTIONS true");

                    $stagingPdo = $dbConnector($stagingDb, null);
                    try {
                        self::assertConnectedTo($stagingPdo, $stagingDb);
                        self::assertSameCluster($stagingPdo, $dbaPdo);
                        $this->initializeStagingCatalog($stagingPdo, $stagingDb, $options['extensions'] ?? self::DEFAULT_EXTENSIONS, $marker);
                        if (($options['pre_install_definers'] ?? []) !== []) {
                            $this->roles->bootstrapDefinerFunctions(
                                $stagingPdo,
                                $options['definer_owners'] ?? [],
                                $options['definer_execute_grants'] ?? [],
                                $options['pre_install_definers'],
                            );
                        }
                        $this->runOrderedMigrations($stagingDb, $dbConnector, $orderedMigrations, $options['disconnect'] ?? null);
                        $this->roles->bootstrapDefinerFunctions(
                            $stagingPdo,
                            $options['definer_owners'] ?? [],
                            $options['definer_execute_grants'] ?? [],
                        );

                        // Applies final ACLs, removing the temporary staging CONNECT grants.
                        (new GrantsApplier())->apply($stagingPdo, 'template');
                        $this->assertVerification($verify($stagingPdo, 'template', true));
                        $schemaHash = $this->digest->calculateTenantPostgresCatalogHash($stagingPdo);
                        $stagingPhysical = $this->physicalTemplate($dbaPdo, $stagingDb);
                        if ($stagingPhysical === null) {
                            throw new RuntimeException("Missing staging physical catalog metadata for {$stagingDb}.");
                        }
                        $identity = [
                            'id' => $templateId,
                            'version' => $version,
                            'target' => $targetDb,
                            'oid' => (string) $stagingPhysical['oid'],
                            'schema_hash' => $schemaHash,
                            'marker' => $marker,
                        ];
                        $dbaPdo->exec("ALTER DATABASE {$qStaging} SET flexcrm.template_identity = "
                            .$dbaPdo->quote(json_encode($identity, JSON_THROW_ON_ERROR)));
                    } finally {
                        if ($stagingPdo->inTransaction()) {
                            $stagingPdo->rollBack();
                        }
                        if (isset($options['disconnect'])) {
                            ($options['disconnect'])($stagingPdo);
                        }
                        unset($stagingPdo);
                    }
                    $insert = $controlPdo->prepare(<<<'SQL'
                        INSERT INTO provisioning.tenant_pg_templates (id, version, status, db_name, schema_hash)
                        VALUES (?, ?, 'building', ?, ?)
                        SQL);
                    $insert->execute([$templateId, $version, $targetDb, $schemaHash]);
                    $template = $this->loadTemplate($controlPdo, $version);
                } catch (Throwable $failure) {
                    // Only this invocation created staging. Preserve it once publication intent is recorded.
                    if ($this->loadTemplate($controlPdo, $version) === null) {
                        $dbaPdo->exec("DROP DATABASE {$qStaging}");
                    }
                    throw $failure;
                }
            }

            $dbaPdo->beginTransaction();
            try {
                $dbaPdo->exec("ALTER DATABASE {$qStaging} RENAME TO {$qTarget}");
                $dbaPdo->exec("ALTER DATABASE {$qTarget} WITH IS_TEMPLATE true ALLOW_CONNECTIONS true");
                $dbaPdo->commit();
            } catch (Throwable $failure) {
                $dbaPdo->rollBack();
                throw $failure;
            }
            $physical = $this->physicalTemplate($dbaPdo, $targetDb);
        }

        if ($physical === null || $template === null || !$this->matchesPhysical($physical, $template, $version)) {
            throw new RuntimeException("Database {$targetDb} has no matching publication intent.");
        }

        $schemaHash = $template['schema_hash'];
        $marker = $physical['identity']['marker'];
        $livePdo = $dbConnector($targetDb, null);
        try {
            self::assertConnectedTo($livePdo, $targetDb);
            self::assertSameCluster($livePdo, $dbaPdo);
            $liveVerification = $verify($livePdo, 'template', false);
            $this->assertVerification($liveVerification);
            $liveMarker = $livePdo->query('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding')
                ->fetch(PDO::FETCH_ASSOC);
            if ($liveMarker !== $marker || !hash_equals($schemaHash, $this->digest->calculateTenantPostgresCatalogHash($livePdo))) {
                throw new RuntimeException("Database {$targetDb} no longer matches its verified build.");
            }
            $schemaDigestHex = $this->digest->calculateHex($livePdo);
            $schemaDigestBinary = hex2bin($schemaDigestHex);
            if ($schemaDigestBinary === false) {
                throw new RuntimeException('Failed to decode computed schema_digest hex.');
            }
        } finally {
            if (isset($options['disconnect'])) {
                ($options['disconnect'])($livePdo);
            }
            unset($livePdo);
        }

        $this->registerTemplate($controlPdo, $dbaPdo, $template, $version);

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

        self::assertSameCluster($controlPdo, $dbaPdo);
        // Retention is measured using the cluster clock and the timestamp stored at publication.
        $controlPdo->beginTransaction();
        try {
            $template = $this->loadTemplate($controlPdo, $version, lock: true);
            if ($template === null || !in_array($template['status'], ['retired', 'dropping'], true)) {
                return false;
            }
            $dbName = self::resolveTemplateDbName($version, $template['db_name']);
            $physical = $this->physicalTemplate($controlPdo, $dbName);
            if ($physical === null && $template['status'] === 'dropping') {
                $stmt = $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'dropped' WHERE id = ?");
                $stmt->execute([$template['id']]);
                $controlPdo->commit();

                return true;
            }
            if ($physical === null || !$this->matchesPhysical($physical, $template, $version)
                || !$physical['past_retention'] || ($template['status'] === 'retired' && !$physical['is_template'])) {
                return false;
            }

            $inUse = $controlPdo->prepare(<<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM provisioning.cp_provisioning_sagas
                     WHERE template_version = ? AND state NOT IN ('COMPLETED', 'FAILED_COMPENSATED')
                    UNION ALL
                    SELECT 1 FROM provisioning.tenant_pg_provision_attempts
                     WHERE template_version = ? AND status IN ('accepted', 'running', 'uncertain')
                )
                SQL);
            $inUse->execute([$version, $version]);
            if ($inUse->fetchColumn()) {
                return false;
            }

            // PendingPool takes the same row lock and admits work only while status is ready.
            $stmt = $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'dropping' WHERE id = ?");
            $stmt->execute([$template['id']]);
            $controlPdo->commit();
        } finally {
            if ($controlPdo->inTransaction()) {
                $controlPdo->rollBack();
            }
        }

        $physical = $this->physicalTemplate($dbaPdo, $dbName);
        if ($physical === null || !$this->matchesPhysical($physical, $template, $version) || !$physical['past_retention']) {
            return false;
        }
        $qDb = ClusterRoleBootstrapper::quoteIdent($dbName);
        $dbaPdo->exec("ALTER DATABASE {$qDb} WITH IS_TEMPLATE false ALLOW_CONNECTIONS false");
        $dbaPdo->exec("DROP DATABASE {$qDb}");
        $stmt = $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'dropped' WHERE id = ? AND status = 'dropping'");
        $stmt->execute([$template['id']]);

        return true;
    }

    /**
     * @param  list<string>  $extensions
     * @param  array{protocol: string, owner_id: string, resource_ref: string, incarnation: string, recovery_generation: string}  $marker
     */
    private function initializeStagingCatalog(PDO $stagingPdo, string $stagingDb, array $extensions, array $marker): void
    {
        $qStaging = ClusterRoleBootstrapper::quoteIdent($stagingDb);
        $stagingPdo->exec("GRANT CONNECT ON DATABASE {$qStaging}
            TO crm_core_migrator, office_files_migrator, comms_social_migrator, ai_gateway_migrator");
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
                       comms_social_runtime, comms_social_worker, comms_social_maintenance,
                       ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
                       cp_migrator, cp_maintenance, org_tree_reader, flexcrm_archiver, flexcrm_replicator
                    USING (true);
                CREATE POLICY p_tenant_binding_update ON public.tenant_binding
                    AS PERMISSIVE FOR UPDATE
                    TO cp_migrator, cp_owner
                    USING (true)
                    WITH CHECK (true);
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
                GRANT SELECT ON TABLE public.tenant_binding TO cp_maintenance;
                SQL);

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
        string $stagingDb,
        callable $dbConnector,
        array $orderedMigrations,
        ?Closure $disconnect = null,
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
                if ($disconnect !== null) {
                    $disconnect($migratorPdo);
                }
                unset($migratorPdo);
            }
        }
    }

    private function assertVerification(array $report): void
    {
        $checks = array_column($report['assertions'] ?? [], 'passed', 'gate');
        if (($report['passed'] ?? false) !== true || count($checks) !== 8
            || array_diff_key(array_fill_keys(['V1', 'V2', 'V3', 'V4', 'V5', 'V6', 'V7', 'V8'], true), $checks) !== []
            || array_filter($checks, static fn (mixed $value): bool => $value !== true) !== []) {
            throw new RuntimeException('Template catalog verification failed: '.json_encode($report, JSON_THROW_ON_ERROR));
        }
    }

    private function loadTemplate(PDO $pdo, int $version, bool $lock = false): ?array
    {
        $sql = 'SELECT id, status, db_name, schema_hash FROM provisioning.tenant_pg_templates WHERE version = ?';
        $stmt = $pdo->prepare($sql.($lock ? ' FOR UPDATE NOWAIT' : ''));
        $stmt->execute([$version]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function physicalTemplate(PDO $pdo, string $database): ?array
    {
        $stmt = $pdo->prepare(<<<'SQL'
            SELECT d.oid, d.datistemplate AS is_template,
                   (SELECT substr(setting, length('flexcrm.template_identity=') + 1) FROM unnest(s.setconfig) setting
                     WHERE setting LIKE 'flexcrm.template_identity=%') AS identity,
                   COALESCE((SELECT substr(setting, length('flexcrm.template_retired_at=') + 1)::timestamptz <= clock_timestamp() - interval '24 hours'
                     FROM unnest(s.setconfig) setting WHERE setting LIKE 'flexcrm.template_retired_at=%'), false) AS past_retention
              FROM pg_catalog.pg_database d
              LEFT JOIN pg_catalog.pg_db_role_setting s ON s.setdatabase = d.oid AND s.setrole = 0
             WHERE d.datname = ?
            SQL);
        $stmt->execute([$database]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['identity'] = json_decode($row['identity'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);

        return $row;
    }

    private function matchesPhysical(array $physical, array $template, int $version): bool
    {
        $identity = $physical['identity'];
        $marker = is_array($identity) ? ($identity['marker'] ?? null) : null;

        return is_array($identity)
            && is_array($marker)
            && ($identity['oid'] ?? null) === (string) $physical['oid']
            && ($identity['id'] ?? null) === $template['id']
            && ($identity['version'] ?? null) === $version
            && ($identity['target'] ?? null) === $template['db_name']
            && ($identity['schema_hash'] ?? null) === $template['schema_hash']
            && ($marker['protocol'] ?? null) === 'tenant-postgres/v1'
            && ($marker['owner_id'] ?? null) === 'tenant-postgres'
            && ($marker['resource_ref'] ?? null) === 'template:v'.$version
            && is_string($marker['incarnation'] ?? null) && $marker['incarnation'] !== ''
            && is_string($marker['recovery_generation'] ?? null)
            && preg_match('/\A[0-9a-f]{32}\z/', $marker['recovery_generation']) === 1;
    }

    private static function assertSameCluster(PDO $controlPdo, PDO $dbaPdo): void
    {
        if ($controlPdo === $dbaPdo) {
            return;
        }
        $sql = 'SELECT system_identifier FROM pg_catalog.pg_control_system()';
        if ($controlPdo->query($sql)->fetchColumn() !== $dbaPdo->query($sql)->fetchColumn()) {
            throw new RuntimeException('Template publication requires the control catalog and DBA connection on the same cluster.');
        }
    }

    private function registerTemplate(PDO $controlPdo, PDO $dbaPdo, array $template, int $version): void
    {
        $retiredDbQuoted = null;
        $controlPdo->beginTransaction();
        try {
            $controlPdo->exec('LOCK TABLE provisioning.tenant_pg_templates IN SHARE ROW EXCLUSIVE MODE NOWAIT');
            $current = $this->loadTemplate($controlPdo, $version, lock: true);
            if ($current !== $template || $current['status'] !== 'building') {
                throw new RuntimeException('Template publication intent changed during verification.');
            }
            $latest = $controlPdo->query(<<<'SQL'
                SELECT id, version, db_name
                  FROM provisioning.tenant_pg_templates
                 WHERE status IN ('ready', 'retired', 'dropping', 'dropped')
                 ORDER BY version DESC LIMIT 1
                SQL)->fetch(PDO::FETCH_ASSOC);
            if (is_array($latest) && (int) $latest['version'] >= $version) {
                throw new RuntimeException('A newer template version has already been published.');
            }

            $previous = $controlPdo->query(<<<'SQL'
                SELECT id, version, db_name, schema_hash
                  FROM provisioning.tenant_pg_templates
                 WHERE status = 'ready' ORDER BY version DESC LIMIT 1 FOR UPDATE NOWAIT
                SQL)->fetch(PDO::FETCH_ASSOC);
            if (is_array($previous)) {
                $previousVersion = (int) $previous['version'];
                $database = self::resolveTemplateDbName($previousVersion, $previous['db_name']);
                $physical = $this->physicalTemplate($controlPdo, $database);
                if ($physical === null || !$physical['is_template'] || !$this->matchesPhysical($physical, $previous, $previousVersion)) {
                    throw new RuntimeException('The ready predecessor does not match its physical template identity.');
                }
                $timestamp = $controlPdo->query('SELECT clock_timestamp()::text')->fetchColumn();
                $qPreviousDb = ClusterRoleBootstrapper::quoteIdent($database);
                $retireGucSql = 'ALTER DATABASE '.$qPreviousDb.' SET flexcrm.template_retired_at = '.$dbaPdo->quote((string) $timestamp);
                if ($controlPdo === $dbaPdo) {
                    $controlPdo->exec($retireGucSql);
                } else {
                    $dbaPdo->exec($retireGucSql);
                    $retiredDbQuoted = $qPreviousDb;
                }
                $retire = $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'retired' WHERE id = ?");
                $retire->execute([$previous['id']]);
            }
            $ready = $controlPdo->prepare("UPDATE provisioning.tenant_pg_templates SET status = 'ready' WHERE id = ?");
            $ready->execute([$template['id']]);
            $controlPdo->commit();
        } catch (Throwable $failure) {
            if ($controlPdo->inTransaction()) {
                $controlPdo->rollBack();
            }
            if ($retiredDbQuoted !== null) {
                try {
                    $dbaPdo->exec("ALTER DATABASE {$retiredDbQuoted} RESET flexcrm.template_retired_at");
                } catch (Throwable) {
                }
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

    private static function ensureDbVerifyLoaded(): void
    {
        $root = dirname(__DIR__, 6);
        foreach ([
            CatalogVerifier::class => $root.'/tools/db-verify/src/CatalogVerifier.php',
            GrantsApplier::class => $root.'/tools/db-verify/src/GrantsApplier.php',
        ] as $class => $file) {
            if (!class_exists($class) && is_file($file)) {
                require_once $file;
            }
        }
    }

    private static function resolveTemplateDbName(int $version, ?string $override): string
    {
        $name = $override ?? "template_flexcrm_v{$version}";
        if (CatalogVerifier::templateBindingReference($name) !== 'template:v'.$version) {
            throw new InvalidArgumentException("Invalid golden template database name: {$name}");
        }

        return $name;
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
