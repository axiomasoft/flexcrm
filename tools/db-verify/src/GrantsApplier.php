<?php

declare(strict_types=1);

namespace FlexCrm\DbVerify;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Single source of truth for PostgreSQL 19 cluster/database ACL declarations and idempotent
 * grant application across `control`, `template`, and `account` targets.
 *
 * Shared directly by `RoleMatrixVerifier` and `CatalogVerifier` so declared permissions and
 * verified permissions never drift.
 */
final class GrantsApplier
{
    /** @var list<string> */
    public const array UTILITY_ROLES = ['org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator'];

    /** @var list<string> */
    public const array PARTITIONED_TENANT_SCHEMAS = ['crm', 'feed', 'audit', 'integration'];

    /** @var array<string, list<string>> */
    public const array CROSS_CELL_SCHEMA_USAGE = [
        'crm_core' => ['public', 'ext', 'org', 'access', 'integration', 'ai_pxm'],
        'office_files' => ['public', 'ext', 'org', 'access', 'integration'],
        'messenger' => ['public', 'ext', 'org', 'access', 'integration'],
        'feed' => ['public', 'ext', 'org', 'access', 'integration'],
        'ai_gateway' => ['public', 'ext', 'org', 'access', 'integration'],
    ];

    /**
     * Tables where runtime/worker DML is narrower than schema-wide SELECT/INSERT/UPDATE/DELETE.
     *
     * @var list<array{
     *     role: string,
     *     table: string,
     *     forbid_insert: bool,
     *     allow_update_columns?: list<string>,
     *     allow_select?: bool
     * }>
     */
    public const array RESTRICTED_TABLE_GRANTS = [
        ['role' => 'crm_core_runtime', 'table' => 'crm.operation_intents', 'forbid_insert' => true, 'allow_select' => false],
        ['role' => 'crm_core_worker', 'table' => 'crm.operation_intents', 'forbid_insert' => true, 'allow_select' => false],
        ['role' => 'crm_core_maintenance', 'table' => 'crm.operation_intents', 'forbid_insert' => true, 'allow_select' => false],
        [
            'role' => 'crm_core_runtime',
            'table' => 'org.org_users',
            'forbid_insert' => true,
            'allow_select' => true,
            'allow_update_columns' => ['full_name', 'avatar_url', 'phone', 'locale', 'timezone', 'last_seen_at', 'updated_at'],
        ],
        ['role' => 'crm_core_runtime', 'table' => 'org.org_tree_meta', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'crm_core_worker', 'table' => 'org.org_tree_meta', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'crm_core_runtime', 'table' => 'org.org_dept_closure', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'crm_core_worker', 'table' => 'org.org_dept_closure', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'crm_core_runtime', 'table' => 'org.org_entitlement_cache', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'crm_core_worker', 'table' => 'tasks.sys_wakeups', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'office_files_runtime', 'table' => 'files.ref_org_users', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'office_files_runtime', 'table' => 'files.ref_acc_roles', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'office_files_runtime', 'table' => 'files.ref_org_companies', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'office_files_runtime', 'table' => 'files.ref_org_departments', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'office_files_runtime', 'table' => 'files.ref_org_members', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'office_files_runtime', 'table' => 'files.crm_entity_acl_entries', 'forbid_insert' => true, 'allow_select' => true],
        ['role' => 'office_files_runtime', 'table' => 'files.doc_legal_holds', 'forbid_insert' => false, 'allow_select' => true],
        ['role' => 'office_files_worker', 'table' => 'files.doc_legal_holds', 'forbid_insert' => false, 'allow_select' => true],
        ['role' => 'messenger_runtime', 'table' => 'messenger.msg_realtime_publish_intents', 'forbid_insert' => false, 'allow_select' => true],
        ['role' => 'messenger_runtime', 'table' => 'messenger.msg_omnichannel_delivery_log', 'forbid_insert' => false, 'allow_select' => true],
        ['role' => 'messenger_runtime', 'table' => 'notifications.ntf_realtime_delivery_intents', 'forbid_insert' => false, 'allow_select' => true],
    ];

    /** Explicit identity table grants from the central migrations. */
    public const array IDENTITY_GRANTS = [
        'cp_identities_pat' => ['cp_runtime' => ['SELECT', 'INSERT', 'UPDATE (revoked_at, last_used_at, updated_at)']],
        'cp_identities_invitations' => ['cp_runtime' => ['SELECT', 'INSERT', 'UPDATE']],
        'cp_identities_password_resets' => [
            'cp_runtime' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
            'cp_worker' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        ],
        'cp_identities_rest_commands' => ['cp_runtime' => ['SELECT', 'INSERT']],
        'cp_identities_wire_commands' => ['cp_runtime' => ['SELECT', 'INSERT', 'UPDATE']],
    ];

    /** @var array<string, list<string>> */
    public const array MATRIX_CELL_OWNED_SCHEMAS = [
        'crm_core' => ['org', 'access', 'crm', 'tasks', 'office_ops', 'commerce', 'vert_construction'],
        'office_files' => ['files'],
        'messenger' => ['messenger', 'notifications'],
        'feed' => ['feed', 'audit'],
        'ai_gateway' => ['ai', 'ai_agt', 'ai_knk', 'ai_pxm'],
    ];

    private readonly string $rootDir;

    public function __construct(?string $rootDir = null)
    {
        $this->rootDir = $rootDir ?? dirname(__DIR__, 3);
    }

    /**
     * Returns the single shared ACL declaration parsed from repository architecture manifests.
     *
     * @return array{
     *     cluster_roles: array<string, mixed>,
     *     cell_prefixes: list<string>,
     *     role_templates: list<array<string, mixed>>,
     *     utility_roles: list<string>,
     *     trusted_cell_roles: list<string>,
     *     runtime_worker_roles: list<string>,
     *     database_connect_roles: array{control: list<string>, template: list<string>, account: list<string>},
     *     planes: array<string, mixed>,
     *     exceptions: list<array<string, mixed>>,
     *     cross_cell_schema_usage: array<string, list<string>>,
     *     restricted_tables: list<array<string, mixed>>,
     *     public_binding_readers: list<string>,
     *     trusted_schemas: list<string>
     * }
     */
    public function declaration(): array
    {
        $ownership = self::readJson($this->rootDir.'/architecture/manifests/data-ownership.json');
        $exceptions = self::readJson($this->rootDir.'/architecture/manifests/rls-exceptions.json')['exceptions'] ?? [];

        $clusterRoles = $ownership['cluster_roles'] ?? [];
        $prefixes = $clusterRoles['cell_prefixes'] ?? [];
        $templates = $clusterRoles['cell_role_templates'] ?? [];

        $trustedCellRoles = [];
        $runtimeWorkerRoles = [];
        foreach ($prefixes as $prefix) {
            foreach ($templates as $template) {
                $role = $prefix.$template['suffix'];
                $trustedCellRoles[] = $role;
                if (in_array($template['suffix'], ['_runtime', '_worker'], true)) {
                    $runtimeWorkerRoles[] = $role;
                }
            }
        }

        $plane2Roles = array_values(array_filter(
            $trustedCellRoles,
            static fn (string $role): bool => !str_starts_with($role, 'cp_'),
        ));
        $controlRoles = array_values(array_filter(
            $trustedCellRoles,
            static fn (string $role): bool => str_starts_with($role, 'cp_'),
        ));

        $publicReaders = array_values(array_merge(
            array_values(array_filter(
                $plane2Roles,
                static fn (string $role): bool => str_ends_with($role, '_runtime')
                    || str_ends_with($role, '_worker')
                    || str_ends_with($role, '_maintenance'),
            )),
            self::UTILITY_ROLES,
        ));

        $controlSchemas = array_column($ownership['planes']['control_plane']['schemas'] ?? [], 'schema');
        $tenantSchemas = array_column($ownership['planes']['tenant_plane']['schemas'] ?? [], 'schema');
        $trustedSchemas = array_values(array_unique(array_merge(['ext'], $controlSchemas, $tenantSchemas)));

        return [
            'cluster_roles' => $clusterRoles,
            'cell_prefixes' => $prefixes,
            'role_templates' => $templates,
            'utility_roles' => self::UTILITY_ROLES,
            'trusted_cell_roles' => $trustedCellRoles,
            'runtime_worker_roles' => $runtimeWorkerRoles,
            'database_connect_roles' => [
                'control' => $controlRoles,
                'template' => ['cp_migrator', 'cp_maintenance'],
                'account' => $plane2Roles,
            ],
            'planes' => $ownership['planes'],
            'exceptions' => $exceptions,
            'cross_cell_schema_usage' => self::CROSS_CELL_SCHEMA_USAGE,
            'restricted_tables' => self::RESTRICTED_TABLE_GRANTS,
            'public_binding_readers' => $publicReaders,
            'trusted_schemas' => $trustedSchemas,
        ];
    }

    /**
     * Idempotently applies the canonical ACL declaration to the connected database and returns
     * a deterministic SHA-256 snapshot of the resulting PostgreSQL ACL catalog state.
     *
     * @return array{
     *     target: string,
     *     database: string,
     *     oid: int,
     *     acl_sha256: string,
     *     acl_count: int,
     *     state: list<array{kind: string, id: string, acl: string}>
     * }
     */
    public function apply(PDO $pdo, string $target): array
    {
        if (!in_array($target, ['control', 'template', 'account'], true)) {
            throw new InvalidArgumentException("Invalid grants target: {$target}");
        }
        if ($pdo->inTransaction()) {
            throw new RuntimeException('GrantsApplier::apply() must run outside an active transaction.');
        }

        $decl = $this->declaration();
        $dbInfo = $pdo->query('SELECT oid, datname FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()')
            ->fetch(PDO::FETCH_ASSOC);
        if (!is_array($dbInfo)) {
            throw new RuntimeException('Cannot resolve current PostgreSQL database metadata.');
        }

        $database = (string) $dbInfo['datname'];
        $oid = (int) $dbInfo['oid'];
        $qDb = self::quoteIdent($database);
        $schemas = $decl['planes'][$target === 'control' ? 'control_plane' : 'tenant_plane']['schemas'] ?? [];
        $existingSchemas = $pdo->query("SELECT nspname FROM pg_catalog.pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'")
            ->fetchAll(PDO::FETCH_COLUMN);
        $existingSchemaSet = array_flip(array_map('strval', $existingSchemas));

        $pdo->beginTransaction();
        try {
            $pdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");
            $pdo->exec("REVOKE CONNECT, TEMPORARY ON DATABASE {$qDb} FROM PUBLIC");

            $allowedConnect = $decl['database_connect_roles'][$target];
            $revokedConnect = array_values(array_diff(
                array_merge($decl['trusted_cell_roles'], $decl['utility_roles']),
                $allowedConnect,
            ));
            if ($revokedConnect !== []) {
                $pdo->exec("REVOKE CONNECT ON DATABASE {$qDb} FROM ".implode(', ', array_map(self::quoteIdent(...), $revokedConnect)));
            }
            $pdo->exec("GRANT CONNECT ON DATABASE {$qDb} TO ".implode(', ', array_map(self::quoteIdent(...), $allowedConnect)));

            $pdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
            $pdo->exec('REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA public FROM PUBLIC');

            if ($target !== 'control') {
                if (isset($existingSchemaSet['ext'])) {
                    $pdo->exec('REVOKE ALL ON SCHEMA ext FROM PUBLIC');
                    $allRoles = array_merge($decl['trusted_cell_roles'], $decl['utility_roles']);
                    $pdo->exec('GRANT USAGE ON SCHEMA ext TO '.implode(', ', array_map(self::quoteIdent(...), $allRoles)));
                }
                if ($this->relationExists($pdo, 'public', 'tenant_binding')) {
                    $readers = implode(', ', array_map(self::quoteIdent(...), array_values(array_unique([
                        ...$decl['public_binding_readers'],
                        'cp_maintenance',
                    ]))));
                    // The marker owner manages the column-only grants in Central Provisioning.
                    $reset = array_diff($decl['trusted_cell_roles'], ['crm_core_owner', 'feed_owner', 'messenger_owner']);
                    $allRoles = implode(', ', array_map(self::quoteIdent(...), array_merge($reset, $decl['utility_roles'])));
                    $pdo->exec('REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC');
                    $pdo->exec("REVOKE ALL ON TABLE public.tenant_binding FROM {$allRoles}");
                    $pdo->exec("GRANT SELECT ON TABLE public.tenant_binding TO {$readers}");
                    $pdo->exec('GRANT SELECT, UPDATE ON TABLE public.tenant_binding TO cp_migrator, cp_owner');
                }
            }

            $utilities = 'flexcrm_archiver, flexcrm_replicator';
            foreach ($schemas as $schemaSpec) {
                $schemaName = (string) ($schemaSpec['schema'] ?? '');
                $ownerRole = (string) ($schemaSpec['owner_role'] ?? '');
                if ($schemaName === '' || $schemaName === 'ext' || !isset($existingSchemaSet[$schemaName]) || !str_ends_with($ownerRole, '_owner')) {
                    continue;
                }

                $prefix = substr($ownerRole, 0, -6);
                $qSchema = self::quoteIdent($schemaName);
                $owner = self::quoteIdent($ownerRole);
                $migrator = self::quoteIdent($prefix.'_migrator');
                $maintenance = self::quoteIdent($prefix.'_maintenance');
                $runtime = self::quoteIdent($prefix.'_runtime');
                $worker = self::quoteIdent($prefix.'_worker');

                $pdo->exec("REVOKE ALL ON SCHEMA {$qSchema} FROM PUBLIC");
                $pdo->exec("GRANT USAGE, CREATE ON SCHEMA {$qSchema} TO {$owner}, {$migrator}");
                $pdo->exec("GRANT USAGE ON SCHEMA {$qSchema} TO {$maintenance}, {$runtime}, {$worker}, {$utilities}");

                $pdo->exec("REVOKE ALL ON ALL TABLES IN SCHEMA {$qSchema} FROM PUBLIC");
                $pdo->exec("GRANT SELECT ON ALL TABLES IN SCHEMA {$qSchema} TO {$utilities}");
                $pdo->exec("GRANT SELECT ON ALL SEQUENCES IN SCHEMA {$qSchema} TO {$utilities}");
                $pdo->exec("REVOKE USAGE, UPDATE ON ALL SEQUENCES IN SCHEMA {$qSchema} FROM flexcrm_archiver");

                $isOutboxSchema = in_array($schemaName, ['integration', 'cp_integration'], true);
                if ($schemaName === 'identity') {
                    self::applyIdentityGrants($pdo);
                } elseif (!$isOutboxSchema) {
                    $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA {$qSchema} TO {$runtime}, {$worker}, {$maintenance}");
                    $pdo->exec("REVOKE TRUNCATE ON ALL TABLES IN SCHEMA {$qSchema} FROM {$runtime}, {$worker}");
                    $pdo->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA {$qSchema} TO {$runtime}, {$worker}, {$maintenance}");
                } else {
                    $pdo->exec("REVOKE ALL ON ALL TABLES IN SCHEMA {$qSchema} FROM {$runtime}, {$worker}");
                    $pdo->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA {$qSchema} TO {$maintenance}");
                }

                foreach ([$owner, $migrator] as $creator) {
                    $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE ALL ON TABLES FROM PUBLIC");
                    $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO {$utilities}");
                    $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT ON SEQUENCES TO {$utilities}");
                    $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE USAGE, UPDATE ON SEQUENCES FROM flexcrm_archiver");
                    if ($schemaName === 'identity') {
                        self::restrictIdentityDefaults($pdo, $creator);
                    } elseif (!$isOutboxSchema) {
                        $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$runtime}, {$worker}, {$maintenance}");
                        $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT USAGE, SELECT ON SEQUENCES TO {$runtime}, {$worker}, {$maintenance}");
                    } else {
                        $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE ALL ON TABLES FROM {$runtime}, {$worker}");
                        $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$maintenance}");
                    }
                }

                if (($target !== 'control' && in_array($schemaName, self::PARTITIONED_TENANT_SCHEMAS, true))
                    || ($target === 'control' && $schemaName === 'cp_integration')) {
                    $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO {$utilities}");
                    $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} GRANT SELECT ON SEQUENCES TO {$utilities}");
                    $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} REVOKE USAGE, UPDATE ON SEQUENCES FROM flexcrm_archiver");
                }
            }

            if ($target !== 'control') {
                foreach ($decl['cross_cell_schema_usage'] as $cellPrefix => $allowedSchemas) {
                    $cellRoles = self::quoteIdent($cellPrefix.'_runtime').', '.self::quoteIdent($cellPrefix.'_worker');
                    foreach ($allowedSchemas as $sharedSchema) {
                        if (isset($existingSchemaSet[$sharedSchema])) {
                            $pdo->exec('GRANT USAGE ON SCHEMA '.self::quoteIdent($sharedSchema)." TO {$cellRoles}");
                        }
                    }
                }

                foreach ($decl['restricted_tables'] as $rule) {
                    [$schemaName, $tableName] = explode('.', $rule['table'], 2);
                    if (!$this->relationExists($pdo, $schemaName, $tableName)) {
                        continue;
                    }
                    $qRel = self::quoteIdent($schemaName).'.'.self::quoteIdent($tableName);
                    $qRole = self::quoteIdent($rule['role']);
                    self::revokeTableAndColumnGrants($pdo, $qRel, $qRole);
                    $grants = [];
                    if ($rule['allow_select'] ?? true) {
                        $grants[] = 'SELECT';
                    }
                    if (!$rule['forbid_insert']) {
                        $grants[] = 'INSERT';
                    }
                    if ($grants !== []) {
                        $pdo->exec('GRANT '.implode(', ', $grants)." ON TABLE {$qRel} TO {$qRole}");
                    }
                    if (isset($rule['allow_update_columns']) && $rule['allow_update_columns'] !== []) {
                        $cols = implode(', ', array_map(self::quoteIdent(...), $rule['allow_update_columns']));
                        $pdo->exec("GRANT UPDATE ({$cols}) ON TABLE {$qRel} TO {$qRole}");
                    }
                }
            }

            // Ensure PUBLIC cannot execute any SECURITY DEFINER function or procedure in non-system schemas.
            $secDefSigs = $pdo->query(<<<'SQL'
                SELECT p.oid::regprocedure::text AS signature
                  FROM pg_catalog.pg_proc p
                  JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                 WHERE p.prosecdef AND p.prokind IN ('f', 'p') AND n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
                 ORDER BY (p.oid::regprocedure::text) COLLATE "C"
                SQL)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($secDefSigs as $signature) {
                $pdo->exec('REVOKE ALL ON ROUTINE '.(string) $signature.' FROM PUBLIC');
            }

            $pdo->commit();
        } catch (Throwable $failure) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $failure;
        }

        $state = $this->snapshotAclState($pdo);
        $encodedState = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'target' => $target,
            'database' => $database,
            'oid' => $oid,
            'acl_sha256' => hash('sha256', $encodedState),
            'acl_count' => count($state),
            'state' => $state,
        ];
    }

    /**
     * @return list<array{kind: string, id: string, acl: string}>
     */
    public function snapshotAclState(PDO $pdo): array
    {
        $rows = $pdo->query(<<<'SQL'
            SELECT kind, id, coalesce(acl, '') AS acl
              FROM (
                  SELECT 'database' AS kind, datname AS id, datacl::text AS acl
                    FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()
                  UNION ALL
                  SELECT 'column', n.nspname || '.' || c.relname || '.' || a.attname, a.attacl::text
                    FROM pg_catalog.pg_attribute a
                    JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
                    JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                   WHERE a.attacl IS NOT NULL AND a.attnum > 0 AND NOT a.attisdropped
                     AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'schema', nspname, nspacl::text
                    FROM pg_catalog.pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'relation', n.nspname || '.' || c.relname, c.relacl::text
                    FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                   WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'function', p.oid::regprocedure::text, p.proacl::text
                    FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                   WHERE n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
                  UNION ALL
                  SELECT 'default', pg_catalog.pg_get_userbyid(d.defaclrole) || ':' || n.nspname || ':' || d.defaclobjtype::text, d.defaclacl::text
                    FROM pg_catalog.pg_default_acl d
                    LEFT JOIN pg_catalog.pg_namespace n ON n.oid = d.defaclnamespace
              ) s
             ORDER BY kind COLLATE "C", id COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): array => [
            'kind' => (string) $row['kind'],
            'id' => (string) $row['id'],
            'acl' => (string) $row['acl'],
        ], $rows);
    }

    public static function restrictIdentityDefaults(PDO $pdo, string $creator): void
    {
        // Global grants are additive with schema grants, so clear both scopes.
        foreach (['', ' IN SCHEMA identity'] as $scope) {
            $pdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator}{$scope} REVOKE ALL ON TABLES FROM cp_runtime, cp_worker");
        }
    }

    public static function applyIdentityGrants(PDO $pdo): void
    {
        $pdo->exec('REVOKE TRUNCATE ON ALL TABLES IN SCHEMA identity FROM cp_runtime, cp_worker');
        foreach (self::IDENTITY_GRANTS as $table => $roles) {
            $relation = 'identity.'.self::quoteIdent($table);
            $stmt = $pdo->prepare('SELECT pg_catalog.to_regclass(?) IS NOT NULL');
            $stmt->execute([$relation]);
            if (!$stmt->fetchColumn()) {
                continue;
            }
            self::revokeTableAndColumnGrants($pdo, $relation, 'cp_runtime, cp_worker');
            foreach ($roles as $role => $privileges) {
                $pdo->exec('GRANT '.implode(', ', $privileges)." ON TABLE {$relation} TO {$role}");
            }
        }
    }

    private static function revokeTableAndColumnGrants(PDO $pdo, string $relation, string $roles): void
    {
        $pdo->exec("REVOKE ALL ON TABLE {$relation} FROM {$roles}");
        $stmt = $pdo->prepare(<<<'SQL'
            SELECT pg_catalog.string_agg(pg_catalog.quote_ident(attname), ', ' ORDER BY attnum)
              FROM pg_catalog.pg_attribute
             WHERE attrelid = pg_catalog.to_regclass(?) AND attnum > 0 AND NOT attisdropped
            SQL);
        $stmt->execute([$relation]);
        $columns = $stmt->fetchColumn();
        if (is_string($columns)) {
            $pdo->exec("REVOKE ALL ({$columns}) ON TABLE {$relation} FROM {$roles}");
        }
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

    /**
     * @return array<string, mixed>
     */
    public static function readJson(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException("Missing manifest file: {$path}");
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException("Invalid JSON manifest in {$path}");
        }

        return $decoded;
    }

    public static function quoteIdent(string $identifier): string
    {
        if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $identifier) !== 1) {
            throw new InvalidArgumentException("Unsafe PostgreSQL identifier: {$identifier}");
        }

        return '"'.$identifier.'"';
    }
}
