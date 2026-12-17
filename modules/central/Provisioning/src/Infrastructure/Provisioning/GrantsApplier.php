<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Provisioning;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\StagingTenantCatalogInitializer;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Canonical PG 19 database hygiene, extension bootstrap, default-privilege wiring,
 * and post-clone account ACL hardening (`ADR-N34`, `S07`, `V1`, `V3`, `V8`).
 */
final readonly class GrantsApplier
{
    /** @var list<string> */
    public const array TENANT_EXTENSIONS = ['pgcrypto', 'btree_gist', 'ltree', 'pg_trgm', 'vector'];

    /** @var array<string, list<string>> */
    public const array CONTOUR_OWNED_SCHEMAS = [
        'crm_core' => [
            'meta', 'org', 'access', 'settings', 'entities', 'views',
            'projects', 'boards', 'smart_process', 'workflows', 'sales', 'crm',
            'tasks', 'calendar', 'attendance', 'office_ops', 'commerce', 'mod',
            'vert_construction', 'vert_hospitality',
        ],
        'office_files' => ['files'],
        'messenger' => ['messenger', 'notifications'],
        'feed' => ['feed', 'audit', 'integration'],
        'ai_gateway' => ['ai', 'ai_agt', 'ai_knk', 'ai_pxm'],
    ];

    /**
     * Step 2 of `flexcrm:template:build`: locks down `public` (V3 Level-3 guard),
     * installs required extensions into `ext`, and grants migrator CONNECT + schema bootstrap rights.
     *
     * @param array{protocol: string, owner_id: string, resource_ref: string, incarnation: string, recovery_generation: string}|null $templateMarker
     */
    public function bootstrapDatabaseHygieneAndExtensions(PDO $dbaPdo, string $database, ?array $templateMarker = null): void
    {
        if ($dbaPdo->inTransaction()) {
            throw new RuntimeException('bootstrapDatabaseHygieneAndExtensions() must run outside an active transaction.');
        }

        $qDb = ClusterRoleCatalog::quoteIdent($database);
        $migrators = implode(', ', array_map(ClusterRoleCatalog::quoteIdent(...), ClusterRoleCatalog::TENANT_MIGRATOR_ROLES));
        $owners = implode(', ', array_map(
            static fn (string $contour): string => ClusterRoleCatalog::quoteIdent($contour.'_owner'),
            array_keys(self::CONTOUR_OWNED_SCHEMAS),
        ));
        $allTenantRoles = $this->quotedAllTenantRoles();

        $dbaPdo->beginTransaction();
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '60s'");
            $dbaPdo->exec("REVOKE ALL ON DATABASE {$qDb} FROM PUBLIC");
            $dbaPdo->exec("GRANT CONNECT ON DATABASE {$qDb} TO {$migrators}, cp_migrator, cp_maintenance");
            $dbaPdo->exec("GRANT CREATE ON DATABASE {$qDb} TO {$owners}");

            // Level-3 ban on public.migrations (V3)
            $dbaPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
            $dbaPdo->exec('REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC');
            $dbaPdo->exec("GRANT USAGE ON SCHEMA public TO {$allTenantRoles}, cp_owner, cp_migrator, cp_maintenance, org_tree_reader, flexcrm_archiver, flexcrm_replicator");

            // Dedicated `ext` schema for all extensions (0 extensions in `public`)
            $dbaPdo->exec('CREATE SCHEMA IF NOT EXISTS ext AUTHORIZATION crm_core_owner');
            $dbaPdo->exec('REVOKE ALL ON SCHEMA ext FROM PUBLIC');
            foreach (self::TENANT_EXTENSIONS as $ext) {
                $qExt = ClusterRoleCatalog::quoteIdent($ext);
                $dbaPdo->exec("CREATE EXTENSION IF NOT EXISTS {$qExt} WITH SCHEMA ext");
            }
            $dbaPdo->exec("GRANT USAGE ON SCHEMA ext TO {$allTenantRoles}, org_tree_reader, flexcrm_archiver, flexcrm_replicator");

            // Pre-create owned schemas (including `meta`) with strict 1-schema = 1-owner mapping
            foreach (self::CONTOUR_OWNED_SCHEMAS as $contour => $schemas) {
                $qOwner = ClusterRoleCatalog::quoteIdent($contour.'_owner');
                $qMigrator = ClusterRoleCatalog::quoteIdent($contour.'_migrator');
                foreach ($schemas as $schema) {
                    $qSchema = ClusterRoleCatalog::quoteIdent($schema);
                    $dbaPdo->exec("CREATE SCHEMA IF NOT EXISTS {$qSchema} AUTHORIZATION {$qOwner}");
                    $dbaPdo->exec("REVOKE ALL ON SCHEMA {$qSchema} FROM PUBLIC");
                    $dbaPdo->exec("GRANT USAGE, CREATE ON SCHEMA {$qSchema} TO {$qOwner}, {$qMigrator}");
                    if ($schema === 'meta') {
                        $dbaPdo->exec("GRANT USAGE ON SCHEMA meta TO {$migrators}, crm_core_maintenance");
                    }
                }
            }

            if ($templateMarker !== null) {
                StagingTenantCatalogInitializer::createBinding($dbaPdo, $templateMarker, signed: true);
                // The immutable bootstrap migration grants its marker readers as crm_core_owner.
                // The builder returns the relation to its control-plane owner before publication.
                $dbaPdo->exec('ALTER TABLE public.tenant_binding OWNER TO crm_core_owner');
            } else {
                // Provision singleton `public.tenant_binding` under DBA bootstrap (owned by crm_core_owner)
                // before `REVOKE CREATE ON SCHEMA public FROM PUBLIC` blocks unprivileged DDL in `public`.
                $dbaPdo->exec(<<<'SQL'
                    CREATE TABLE IF NOT EXISTS public.tenant_binding (
                        binding_id              smallint    PRIMARY KEY DEFAULT 1 CHECK (binding_id = 1),
                        plane_kind              text        NOT NULL CHECK (plane_kind IN ('tenant_template', 'tenant_data')),
                        account_id              uuid        NULL,
                        incarnation             bigint      NOT NULL DEFAULT 1 CHECK (incarnation >= 1),
                        recovery_generation     bigint      NOT NULL DEFAULT 0 CHECK (recovery_generation >= 0),
                        resource_ref            text        NOT NULL CHECK (
                            (plane_kind = 'tenant_template' AND account_id IS NULL AND resource_ref ~ '^template:template_flexcrm_v[0-9]+$') OR
                            (plane_kind = 'tenant_data'     AND account_id IS NOT NULL AND resource_ref = 'account:' || account_id::text)
                        ),
                        template_version        integer     NOT NULL CHECK (template_version >= 1),
                        schema_digest           char(64)    NOT NULL CHECK (schema_digest ~ '^[0-9a-f]{64}$'),
                        schema_digest_signature text        NULL,
                        signing_kid             text        NULL,
                        legal_hold_active       boolean     NOT NULL DEFAULT false,
                        bound_at                timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
                        updated_at              timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp()
                    );
                    ALTER TABLE public.tenant_binding OWNER TO crm_core_owner;
                    REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC;
                    SQL);
                $bindingReaders = $this->quotedAllTenantRuntimeWorkerMaintenance().', org_tree_reader, flexcrm_archiver, flexcrm_replicator, cp_maintenance';
                $dbaPdo->exec("GRANT SELECT ON TABLE public.tenant_binding TO {$bindingReaders}");
            }

            $dbaPdo->commit();
        } catch (Throwable $e) {
            if ($dbaPdo->inTransaction()) {
                $dbaPdo->rollBack();
            }
            throw $e;
        }
    }

    public static function assertManagementLogin(string $login): void
    {
        if (!preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $login) || $login === 'postgres'
            || isset(ClusterRoleCatalog::roleDefinitions()[$login])) {
            throw new RuntimeException('Untrusted tenant binding provisioner.');
        }
    }

    /**
     * The template DBA or the verified owner of the existing clone switches to
     * the marker owner for this transaction alone.
     *
     * @param array{resource_ref:string,incarnation:string,recovery_generation:string} $expected
     */
    public function applyTenantBindingReaderGrants(
        PDO $pdo, string $database, array $expected, int $budgetMs = 10000, ?string $managementLogin = null,
    ): void {
        $template = str_starts_with($expected['resource_ref'], 'template:');
        if (!$template) {
            self::assertManagementLogin($managementLogin ?? '');
        }
        if ($pdo->inTransaction() || $budgetMs < 1) {
            throw new RuntimeException('Binding grants require a fresh connection and a positive time budget.');
        }
        $pdo->beginTransaction();
        try {
            $timeout = min(10000, $budgetMs);
            $pdo->prepare(<<<'SQL'
                SELECT pg_catalog.set_config('lock_timeout', ?, true),
                       pg_catalog.set_config('statement_timeout', ?, true),
                       pg_catalog.set_config('transaction_timeout', ?, true)
                SQL)->execute([min(2000, $timeout).'ms', $timeout.'ms', $timeout.'ms']);
            $session = $pdo->prepare(<<<'SQL'
                SELECT current_user = session_user AND current_database() = ?
                   AND current_setting('server_version_num')::integer / 10000 = 19
                   AND current_setting('pgbouncer.pool_mode', true) IS NULL
                   AND (CASE WHEN ? = 'template' THEN r.rolsuper
                             ELSE session_user = ? AND r.rolcanlogin AND d.datdba = r.oid
                                  AND NOT (r.rolsuper OR r.rolbypassrls OR r.rolcreaterole OR r.rolreplication)
                                  AND pg_catalog.pg_has_role(r.oid, 'cp_owner', 'SET')
                                  AND inet_server_port() = 5432 END)
                   AND NOT EXISTS (
                       SELECT FROM pg_catalog.pg_roles
                        WHERE rolname ~ '^(crm_core|feed)_(owner|migrator|runtime|worker)$'
                          AND pg_catalog.pg_has_role(oid, 'cp_owner', 'MEMBER,USAGE,SET')
                   )
                  FROM pg_catalog.pg_roles r
                  JOIN pg_catalog.pg_database d ON d.datname = current_database()
                 WHERE r.rolname = session_user
                SQL);
            $session->execute([$database, $template ? 'template' : 'account', $managementLogin]);
            if (!ClusterRoleCatalog::asBool($session->fetchColumn())) {
                throw new RuntimeException('Untrusted tenant binding provisioner.');
            }
            $pdo->exec('SET LOCAL ROLE cp_owner; SET LOCAL search_path = pg_catalog, pg_temp');
            $pdo->exec(<<<'SQL'
                DO $fence$
                BEGIN
                    IF NOT pg_try_advisory_xact_lock(6051, 23) THEN
                        RAISE EXCEPTION 'Tenant migration busy' USING ERRCODE = '55P03';
                    END IF;
                END
                $fence$
                SQL);
            $marker = $pdo->prepare(<<<'SQL'
                SELECT 1 FROM public.tenant_binding b
                 WHERE singleton AND protocol = 'tenant.binding/1' AND owner_id = 'tenant-postgres'
                   AND resource_ref = ? AND incarnation = ? AND recovery_generation = ?
                   AND EXISTS (SELECT FROM pg_class WHERE oid = 'public.tenant_binding'::regclass
                       AND relowner = 'cp_owner'::regrole AND relrowsecurity AND NOT relforcerowsecurity)
                 FOR UPDATE NOWAIT
                SQL);
            $marker->execute([$expected['resource_ref'], $expected['incarnation'], $expected['recovery_generation']]);
            if (!$marker->fetchColumn()) {
                throw new RuntimeException('Tenant binding does not match the direct route.');
            }
            $pdo->exec(<<<'SQL'
                GRANT SELECT (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation)
                    ON public.tenant_binding TO crm_core_owner, feed_owner;
                DROP POLICY IF EXISTS crm_operation_intent_binding ON public.tenant_binding;
                CREATE POLICY crm_operation_intent_binding ON public.tenant_binding
                    FOR SELECT TO crm_core_owner USING (singleton);
                DROP POLICY IF EXISTS feed_publication_binding ON public.tenant_binding;
                CREATE POLICY feed_publication_binding ON public.tenant_binding
                    FOR SELECT TO feed_owner USING (singleton);
                SQL);
            self::verifyTenantBindingReaderGrants($pdo);
            $pdo->commit();
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $failure;
        }
    }

    public static function verifyTenantBindingReaderGrants(PDO $pdo): void
    {
        $invalid = $pdo->query(<<<'SQL'
            SELECT r.role_name
              FROM (VALUES ('crm_core_owner', 'crm_operation_intent_binding'),
                           ('feed_owner', 'feed_publication_binding')) r(role_name, policy_name)
             WHERE has_table_privilege(r.role_name, 'public.tenant_binding', 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER,MAINTAIN')
                OR has_any_column_privilege(r.role_name, 'public.tenant_binding', 'INSERT,UPDATE,REFERENCES')
                OR EXISTS (
                    SELECT FROM pg_attribute a WHERE a.attrelid = 'public.tenant_binding'::regclass
                      AND a.attnum > 0 AND NOT a.attisdropped AND (
                          has_column_privilege(r.role_name, a.attrelid, a.attnum, 'SELECT') <>
                              (a.attname IN ('singleton','protocol','owner_id','resource_ref','incarnation','recovery_generation'))
                          OR has_column_privilege(r.role_name, a.attrelid, a.attnum, 'SELECT WITH GRANT OPTION')
                      )
                )
                OR NOT EXISTS (
                    SELECT FROM pg_policies WHERE schemaname = 'public' AND tablename = 'tenant_binding'
                      AND policyname = r.policy_name AND roles = ARRAY[r.role_name::name]
                      AND cmd = 'SELECT' AND qual = 'singleton' AND permissive = 'PERMISSIVE'
                )
            SQL)->fetchColumn();
        if ($invalid !== false) {
            throw new RuntimeException('Unexpected tenant binding reader privileges.');
        }
    }

    /**
     * Step 5 of `flexcrm:template:build`: applies canonical schema/table/sequence grants
     * and `ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner` idempotently.
     *
     * @return array{target: string, database: string, schemas_hardened: list<string>}
     */
    public function applyCanonicalGrants(PDO $dbaPdo, string $target = 'template', ?array $templateMarker = null): array
    {
        if (!in_array($target, ['template', 'account'], true)) {
            throw new InvalidArgumentException("Invalid tenant grants target: {$target}");
        }
        if ($dbaPdo->inTransaction()) {
            throw new RuntimeException('applyCanonicalGrants() must run outside an active transaction.');
        }

        $database = (string) $dbaPdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
        $qDb = ClusterRoleCatalog::quoteIdent($database);
        $existingSchemas = array_flip(array_map(
            'strval',
            $dbaPdo->query("SELECT nspname FROM pg_catalog.pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'")
                ->fetchAll(PDO::FETCH_COLUMN),
        ));

        $hardened = [];
        $dbaPdo->beginTransaction();
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '60s'");
            $dbaPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
            $owners = implode(', ', array_map(
                static fn (string $contour): string => ClusterRoleCatalog::quoteIdent($contour.'_owner'),
                array_keys(self::CONTOUR_OWNED_SCHEMAS),
            ));
            $dbaPdo->exec("REVOKE CREATE ON DATABASE {$qDb} FROM {$owners}");

            if ($target === 'account') {
                $dbaPdo->exec("REVOKE ALL ON DATABASE {$qDb} FROM PUBLIC");
                $dbaPdo->exec("REVOKE CONNECT ON DATABASE {$qDb} FROM cp_runtime, cp_worker");
                $dbaPdo->exec("GRANT CONNECT ON DATABASE {$qDb} TO ".$this->quotedAllTenantRoles().', flexcrm_archiver, flexcrm_replicator');
            }

            if ($this->relationExists($dbaPdo, 'public', 'tenant_binding')) {
                $readers = $this->quotedAllTenantRuntimeWorkerMaintenance().', org_tree_reader, flexcrm_archiver, flexcrm_replicator, cp_maintenance';
                $dbaPdo->exec('REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC');
                $dbaPdo->exec("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON TABLE public.tenant_binding FROM {$readers}");
                $dbaPdo->exec("GRANT SELECT ON TABLE public.tenant_binding TO {$readers}");
            }

            foreach (self::CONTOUR_OWNED_SCHEMAS as $contour => $schemas) {
                $qOwner = ClusterRoleCatalog::quoteIdent($contour.'_owner');
                $qMigrator = ClusterRoleCatalog::quoteIdent($contour.'_migrator');
                $qMaint = ClusterRoleCatalog::quoteIdent($contour.'_maintenance');
                $qRuntime = ClusterRoleCatalog::quoteIdent($contour.'_runtime');
                $qWorker = ClusterRoleCatalog::quoteIdent($contour.'_worker');

                foreach ($schemas as $schema) {
                    if (!isset($existingSchemas[$schema])) {
                        continue;
                    }
                    $qSchema = ClusterRoleCatalog::quoteIdent($schema);
                    $dbaPdo->exec("REVOKE ALL ON SCHEMA {$qSchema} FROM PUBLIC");
                    $dbaPdo->exec("GRANT USAGE, CREATE ON SCHEMA {$qSchema} TO {$qOwner}, {$qMigrator}");
                    $dbaPdo->exec("REVOKE ALL ON ALL TABLES IN SCHEMA {$qSchema} FROM PUBLIC");

                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$qOwner} IN SCHEMA {$qSchema} REVOKE ALL ON TABLES FROM PUBLIC");
                    $dbaPdo->exec("REVOKE TRUNCATE, REFERENCES, TRIGGER, MAINTAIN ON ALL TABLES IN SCHEMA {$qSchema} FROM {$qRuntime}, {$qWorker}");
                    $dbaPdo->exec("GRANT MAINTAIN ON ALL TABLES IN SCHEMA {$qSchema} TO {$qMaint}");

                    // Module migrations grant data access per table or column. Broad DML here would
                    // undo field protection, WORM rules and the boundaries around package tables.
                    if ($schema === 'meta') {
                        $migrators = implode(', ', array_map(ClusterRoleCatalog::quoteIdent(...), ClusterRoleCatalog::TENANT_MIGRATOR_ROLES));
                        $dbaPdo->exec("GRANT USAGE ON SCHEMA meta TO {$migrators}, {$qMaint}");
                        $dbaPdo->exec('REVOKE ALL ON ALL TABLES IN SCHEMA meta FROM '.$this->quotedAllTenantRuntimeWorker());
                    } elseif ($schema === 'integration') {
                        $dbaPdo->exec("GRANT USAGE ON SCHEMA integration TO {$qMaint}, {$qRuntime}, {$qWorker}");
                        $dbaPdo->exec('REVOKE ALL ON ALL TABLES IN SCHEMA integration FROM '.$this->quotedAllTenantRuntimeWorker());
                    } else {
                        $dbaPdo->exec("GRANT USAGE ON SCHEMA {$qSchema} TO {$qMaint}, {$qRuntime}, {$qWorker}");
                    }

                    $hardened[] = $schema;
                }
            }

            // Match the migration's owner-only queue on both fresh and upgraded accounts.
            if ($this->relationExists($dbaPdo, 'crm', 'operation_intents')) {
                $dbaPdo->exec('REVOKE ALL ON TABLE crm.operation_intents FROM crm_core_maintenance');
            }

            // Revoke direct DML on leaf partitions from runtime/worker (V8)
            $leafPartitions = $dbaPdo->query(<<<'SQL'
                SELECT n.nspname, c.relname
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relispartition = true
                   AND c.relkind IN ('r', 'p')
                   AND n.nspname !~ '^pg_'
                   AND n.nspname NOT IN ('information_schema', 'ext', 'public')
                SQL)->fetchAll(PDO::FETCH_ASSOC);
            $allRw = $this->quotedAllTenantRuntimeWorker();
            foreach ($leafPartitions as $leaf) {
                $qRel = ClusterRoleCatalog::quoteIdent((string) $leaf['nspname']).'.'.ClusterRoleCatalog::quoteIdent((string) $leaf['relname']);
                $dbaPdo->exec("REVOKE ALL ON TABLE {$qRel} FROM PUBLIC, {$allRw}");
            }

            // Revoke PUBLIC EXECUTE on all SECURITY DEFINER routines (V6)
            $secDefRoutines = $dbaPdo->query(<<<'SQL'
                SELECT p.oid::regprocedure::text
                  FROM pg_catalog.pg_proc p
                  JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                 WHERE p.prosecdef
                   AND p.prokind IN ('f', 'p')
                   AND n.nspname !~ '^pg_'
                   AND n.nspname NOT IN ('information_schema', 'ext')
                SQL)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($secDefRoutines as $sig) {
                $dbaPdo->exec('REVOKE ALL ON ROUTINE '.(string) $sig.' FROM PUBLIC');
            }

            $dbaPdo->commit();
        } catch (Throwable $e) {
            if ($dbaPdo->inTransaction()) {
                $dbaPdo->rollBack();
            }
            throw $e;
        }

        if ($target === 'template') {
            $this->applyTenantBindingReaderGrants($dbaPdo, $database,
                $templateMarker ?? throw new RuntimeException('Expected template binding required.'));
        }

        sort($hardened, SORT_STRING);

        return [
            'target' => $target,
            'database' => $database,
            'schemas_hardened' => $hardened,
        ];
    }

    /**
     * Post-clone hardening for a freshly cloned `acc_<hex>` tenant database.
     */
    public function applyPostCloneAccountGrants(PDO $dbaPdo, string $database): void
    {
        if (preg_match('/\Aacc_[0-9a-f]+\z/', $database) !== 1 && preg_match('/\Aflexcrm_test_[a-z0-9_]+\z/', $database) !== 1) {
            throw new InvalidArgumentException("Invalid account clone database name: {$database}");
        }

        $qDb = ClusterRoleCatalog::quoteIdent($database);
        $dbaPdo->exec("REVOKE ALL ON DATABASE {$qDb} FROM PUBLIC");
        $dbaPdo->exec("GRANT CONNECT ON DATABASE {$qDb} TO ".$this->quotedAllTenantRoles().', flexcrm_archiver, flexcrm_replicator');
        $this->applyCanonicalGrants($dbaPdo, 'account');
    }

    private function relationExists(PDO $pdo, string $schema, string $table): bool
    {
        $stmt = $pdo->prepare(<<<'SQL'
            SELECT 1 FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND c.relkind IN ('r', 'p')
            SQL);
        $stmt->execute([$schema, $table]);

        return $stmt->fetchColumn() !== false;
    }

    private function quotedAllTenantRoles(): string
    {
        $roles = [];
        foreach (array_keys(self::CONTOUR_OWNED_SCHEMAS) as $contour) {
            foreach (['_owner', '_migrator', '_maintenance', '_runtime', '_worker'] as $suffix) {
                $roles[] = ClusterRoleCatalog::quoteIdent($contour.$suffix);
            }
        }

        return implode(', ', $roles);
    }

    private function quotedAllTenantRuntimeWorker(): string
    {
        $roles = [];
        foreach (array_keys(self::CONTOUR_OWNED_SCHEMAS) as $contour) {
            $roles[] = ClusterRoleCatalog::quoteIdent($contour.'_runtime');
            $roles[] = ClusterRoleCatalog::quoteIdent($contour.'_worker');
        }

        return implode(', ', $roles);
    }

    private function quotedAllTenantRuntimeWorkerMaintenance(): string
    {
        $roles = [];
        foreach (array_keys(self::CONTOUR_OWNED_SCHEMAS) as $contour) {
            $roles[] = ClusterRoleCatalog::quoteIdent($contour.'_runtime');
            $roles[] = ClusterRoleCatalog::quoteIdent($contour.'_worker');
            $roles[] = ClusterRoleCatalog::quoteIdent($contour.'_maintenance');
        }

        return implode(', ', $roles);
    }
}
