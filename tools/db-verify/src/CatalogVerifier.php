<?php

declare(strict_types=1);

namespace FlexCrm\DbVerify;

use InvalidArgumentException;
use PDO;

/**
 * Executes the canonical PostgreSQL 19 catalog verification probes (`V1..V8`) across
 * `control`, `template`, and `account` targets and computes the 7-surface `schema_digest`.
 */
final readonly class CatalogVerifier
{
    /** @var array<string, string> */
    public const array GATE_ASSERTION_IDS = [
        'V1' => 'v1_cluster_roles',
        'V2' => 'v2_db_datacl_template',
        'V3' => 'v3_public_marker_fk_locks',
        'V4' => 'v4_rls_posture_tx_io',
        'V5' => 'v5_rls_policies_initplan',
        'V6' => 'v6_db_matrix_cross_schema',
        'V7' => 'v7_secdef_search_path',
        'V8' => 'v8_views_hygiene_digest',
    ];

    public function __construct(
        private GrantsApplier $grants = new GrantsApplier(),
    ) {}

    /**
     * Verifies V1..V8 invariants on the connected PostgreSQL 19 database.
     *
     * @param  list<array{schema_name: string, table_name: string, rls_posture: string}>|null  $expectedTables
     * @return array{
     *     target: string,
     *     database: string,
     *     schema_digest: string,
     *     public_tables: list<string>,
     *     template_marker_rows: int,
     *     template_allow_connections: bool,
     *     violations: int,
     *     passed: bool,
     *     assertions: list<array{gate: string, assertion_id: string, violations: list<string>, passed: bool}>
     * }
     */
    public function verify(
        PDO $pdo,
        string $target,
        bool $isStagingBuild = false,
        ?string $expectedRefRegex = null,
        string $sockitRlsMode = 'enforced',
        ?array $expectedTables = null,
    ): array {
        if (!in_array($target, ['control', 'template', 'account'], true)) {
            throw new InvalidArgumentException("Invalid catalog verify target: {$target}");
        }
        if (!in_array($sockitRlsMode, ['disabled', 'enforced'], true)) {
            throw new InvalidArgumentException("Invalid sockit_rls_mode: {$sockitRlsMode}");
        }

        $decl = $this->grants->declaration();
        $violations = array_fill_keys(array_keys(self::GATE_ASSERTION_IDS), []);

        $this->checkV1ClusterRolesAndPrivileges($pdo, $target, $decl, $violations['V1']);
        $dbMeta = $this->checkV2DatabaseAndTemplateAcl($pdo, $target, $isStagingBuild, $decl, $violations['V2']);
        [$publicTables, $markerRows] = $this->checkV3PublicMarkerFksAndLocks($pdo, $target, $isStagingBuild, $expectedRefRegex, $violations['V3']);
        $this->checkV4AndV5RlsAndPolicies($pdo, $target, $decl, $sockitRlsMode, $expectedTables, $violations['V4'], $violations['V5']);
        $this->checkVerticalTablePosture($pdo, $violations['V4']);
        $this->checkV6CrossSchemaAndViews($pdo, $target, $decl, $violations['V6']);
        $this->checkV7SecurityDefiners($pdo, $decl['trusted_schemas'], $violations['V7']);
        $this->checkV8Hygiene($pdo, $violations['V8']);

        $schemaDigest = $this->computeSchemaDigest($pdo);

        $assertions = [];
        $totalViolations = 0;
        foreach (self::GATE_ASSERTION_IDS as $gate => $assertionId) {
            $list = array_values(array_unique($violations[$gate]));
            sort($list, SORT_STRING);
            $totalViolations += count($list);
            $assertions[] = [
                'gate' => $gate,
                'assertion_id' => $assertionId,
                'violations' => $list,
                'passed' => $list === [],
            ];
        }

        return [
            'target' => $target,
            'database' => $dbMeta['database'],
            'schema_digest' => $schemaDigest,
            'public_tables' => $publicTables,
            'template_marker_rows' => $markerRows,
            'template_allow_connections' => $dbMeta['allow_connections'],
            'violations' => $totalViolations,
            'passed' => $totalViolations === 0,
            'assertions' => $assertions,
        ];
    }

    /** @param list<string> $violations */
    private function checkVerticalTablePosture(PDO $pdo, array &$violations): void
    {
        $sql = <<<'SQL'
            WITH RECURSIVE vertical_tables AS (
                SELECT c.oid, n.nspname || '.' || c.relname AS qualified_name, c.relrowsecurity, c.relforcerowsecurity
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE left(n.nspname, 5) = 'vert_' AND c.relkind IN ('r', 'p')
            ), column_types AS (
                SELECT v.qualified_name, a.attname, a.atttypid AS type_oid
                  FROM vertical_tables v
                  JOIN pg_catalog.pg_attribute a ON a.attrelid = v.oid
                 WHERE a.attnum > 0 AND NOT a.attisdropped
                UNION ALL
                SELECT c.qualified_name, c.attname, CASE WHEN t.typtype = 'd' THEN t.typbasetype ELSE t.typelem END
                  FROM column_types c
                  JOIN pg_catalog.pg_type t ON t.oid = c.type_oid
                 WHERE t.typtype = 'd' OR (t.typcategory = 'A' AND t.typelem <> 0)
            )
            SELECT 'vertical_rls:' || v.qualified_name
              FROM vertical_tables v
             WHERE NOT v.relrowsecurity OR NOT v.relforcerowsecurity
            UNION ALL
            SELECT 'vertical_float:' || c.qualified_name || '.' || c.attname
              FROM column_types c
             WHERE c.type_oid IN ('pg_catalog.float4'::regtype, 'pg_catalog.float8'::regtype)
            UNION ALL
            SELECT 'vertical_truncate:' || v.qualified_name || ':' || r.rolname
              FROM vertical_tables v
              CROSS JOIN pg_catalog.pg_roles r
             WHERE r.rolname ~ '_(runtime|worker)$' AND pg_catalog.has_table_privilege(r.oid, v.oid, 'TRUNCATE')
            SQL;
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $violation) {
            $violations[] = (string) $violation;
        }
    }

    public static function templateBindingReference(string $database, bool $staging = false): ?string
    {
        $suffix = $staging ? '_build' : '';
        if (preg_match('/\A(?:template_flexcrm_v|flexcrm_test_[0-9a-f]{8}_tpl_v)([1-9][0-9]*)'.$suffix.'\z/', $database, $match) !== 1) {
            return null;
        }

        return 'template:v'.$match[1];
    }

    public function computeSchemaDigest(PDO $pdo): string
    {
        $sql = <<<'SQL'
            WITH ns AS (
                SELECT oid, nspname FROM pg_catalog.pg_namespace WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema', 'ext')
            ), rel AS (
                SELECT c.*, nspname FROM pg_catalog.pg_class c JOIN ns ON ns.oid = c.relnamespace WHERE relkind IN ('r', 'p', 'v', 'm', 'S', 'f')
            ), surfaces AS (
                SELECT pg_catalog.jsonb_build_array('relation', nspname, relname, relkind, pg_catalog.pg_get_userbyid(relowner), relrowsecurity, relforcerowsecurity, reloptions, pg_catalog.pg_get_expr(relpartbound, oid), CASE WHEN relkind = 'v' THEN pg_catalog.pg_get_viewdef(oid) END) AS line FROM rel
                UNION ALL SELECT pg_catalog.jsonb_build_array('attribute', nspname, relname, a.attnum, a.attname, pg_catalog.format_type(a.atttypid, a.atttypmod), a.attnotnull, a.attgenerated, pg_catalog.pg_get_expr(d.adbin, d.adrelid))
                  FROM rel JOIN pg_catalog.pg_attribute a ON a.attrelid = rel.oid LEFT JOIN pg_catalog.pg_attrdef d ON d.adrelid = rel.oid AND d.adnum = a.attnum WHERE a.attnum > 0 AND NOT a.attisdropped
                UNION ALL SELECT pg_catalog.jsonb_build_array('constraint', nspname, relname, c.conname, c.contype, pg_catalog.pg_get_constraintdef(c.oid)) FROM rel JOIN pg_catalog.pg_constraint c ON c.conrelid = rel.oid
                UNION ALL SELECT pg_catalog.jsonb_build_array('policy', schemaname, tablename, policyname, permissive, cmd, roles, qual, with_check) FROM pg_catalog.pg_policies JOIN ns ON nspname = schemaname
                UNION ALL SELECT pg_catalog.jsonb_build_array('index', nspname, relname, pg_catalog.pg_get_indexdef(i.indexrelid)) FROM rel JOIN pg_catalog.pg_index i ON i.indrelid = rel.oid
                UNION ALL SELECT pg_catalog.jsonb_build_array('function', nspname, p.proname, pg_catalog.pg_get_functiondef(p.oid), p.proconfig, p.prosecdef) FROM ns JOIN pg_catalog.pg_proc p ON p.pronamespace = ns.oid WHERE p.prokind IN ('f', 'p', 'w')
                UNION ALL SELECT pg_catalog.jsonb_build_array('trigger', nspname, relname, pg_catalog.pg_get_triggerdef(t.oid)) FROM rel JOIN pg_catalog.pg_trigger t ON t.tgrelid = rel.oid WHERE NOT t.tgisinternal
            )
            SELECT pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(COALESCE(pg_catalog.string_agg(line::text, E'\n' ORDER BY line::text COLLATE "C"), ''), 'UTF8')), 'hex') FROM surfaces
            SQL;

        return (string) $pdo->query($sql)->fetchColumn();
    }

    /**
     * @param  array<string, mixed>  $decl
     * @param  list<string>  $v1
     */
    private function checkV1ClusterRolesAndPrivileges(PDO $pdo, string $target, array $decl, array &$v1): void
    {
        $rows = $pdo->query("SELECT *, pg_catalog.array_to_string(rolconfig, ',') AS settings FROM pg_catalog.pg_roles")
            ->fetchAll(PDO::FETCH_ASSOC);
        $actual = array_column($rows, null, 'rolname');

        foreach ($decl['cell_prefixes'] as $prefix) {
            foreach ($decl['role_templates'] as $template) {
                $role = $prefix.$template['suffix'];
                $row = $actual[$role] ?? null;
                if (!is_array($row)
                    || self::asBool($row['rolcanlogin'] ?? null) !== $template['login']
                    || self::asBool($row['rolsuper'] ?? true)
                    || self::asBool($row['rolbypassrls'] ?? true)
                    || self::asBool($row['rolcreaterole'] ?? true)
                    || self::asBool($row['rolcreatedb'] ?? true)
                    || self::asBool($row['rolreplication'] ?? true)) {
                    $v1[] = "invalid_role:{$role}";
                    continue;
                }
                $settings = (string) ($row['settings'] ?? '');
                foreach ($template['timeouts'] ?? [] as $setting => $value) {
                    if (!str_contains($settings, "{$setting}={$value}")) {
                        $v1[] = "missing_timeout:{$role}:{$setting}";
                    }
                }
                if (in_array($template['suffix'], ['_runtime', '_worker'], true) && self::asBool($row['rolinherit'] ?? true)) {
                    $v1[] = "inheriting_runtime:{$role}";
                }
            }
        }

        foreach ($decl['utility_roles'] as $utility) {
            $row = $actual[$utility] ?? null;
            if (!is_array($row) || !self::asBool($row['rolbypassrls'] ?? false) || self::asBool($row['rolsuper'] ?? true)) {
                $v1[] = "invalid_utility:{$utility}";
            }
        }
        foreach ($actual as $role => $row) {
            if (str_starts_with((string) $role, 'comms_social_')) {
                $v1[] = "forbidden_legacy_role:{$role}";
            }
            if (self::asBool($row['rolbypassrls'] ?? false)
                && !self::asBool($row['rolsuper'] ?? false)
                && !in_array($role, $decl['utility_roles'], true)) {
                $v1[] = "unexpected_bypassrls:{$role}";
            }
        }

        $membershipRows = $pdo->query(<<<'SQL'
            SELECT child.rolname AS member, parent.rolname AS parent,
                   m.admin_option, m.inherit_option, m.set_option
              FROM pg_catalog.pg_auth_members m
              JOIN pg_catalog.pg_roles child ON child.oid = m.member
              JOIN pg_catalog.pg_roles parent ON parent.oid = m.roleid
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        $membershipByRole = [];
        foreach ($membershipRows as $membership) {
            $membershipByRole[$membership['member']][] = $membership;
        }
        foreach (array_merge($decl['trusted_cell_roles'], $decl['utility_roles']) as $role) {
            $memberships = $membershipByRole[$role] ?? [];
            if (!str_ends_with($role, '_migrator')) {
                if ($memberships !== []) {
                    $v1[] = "unexpected_role_membership:{$role}";
                }
                continue;
            }
            $membership = $memberships[0] ?? [];
            if (count($memberships) !== 1
                || ($membership['parent'] ?? null) !== substr($role, 0, -9).'_owner'
                || self::asBool($membership['admin_option'] ?? false)
                || !self::asBool($membership['inherit_option'] ?? false)
                || !self::asBool($membership['set_option'] ?? false)) {
                $v1[] = "invalid_migrator_membership:{$role}";
            }
        }

        if ($pdo->query('SHOW password_encryption')->fetchColumn() !== 'scram-sha-256') {
            $v1[] = 'password_encryption_not_scram';
        }

        $aclSql = <<<'SQL'
            SELECT r.rolname || ':' || n.nspname || '.' || c.relname AS violation
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              CROSS JOIN pg_catalog.pg_roles r
             WHERE r.rolname ~ '_(runtime|worker)$'
               AND c.relkind IN ('r', 'p')
               AND n.nspname !~ '^pg_'
               AND n.nspname <> 'information_schema'
               AND (
                   pg_catalog.has_table_privilege(r.oid, c.oid, 'TRUNCATE')
                   OR (n.nspname = 'public' AND c.relname = 'tenant_binding'
                       AND pg_catalog.has_table_privilege(r.oid, c.oid, 'INSERT, UPDATE, DELETE'))
               )
            UNION ALL
            SELECT 'org_users_privileged_col_update:' || col
              FROM unnest(ARRAY['is_company_owner', 'seat_state', 'seat_frozen_at', 'revocation_epoch', 'status', 'deleted_at']) AS col
             WHERE pg_catalog.to_regclass('org.org_users') IS NOT NULL
               AND pg_catalog.has_column_privilege('crm_core_runtime', pg_catalog.to_regclass('org.org_users'), col, 'UPDATE')
            UNION ALL
            SELECT 'forbidden_runtime_or_worker_dml:' || req.role_name || ':' || req.tbl
              FROM (VALUES
                  ('crm_core_runtime',     'org.org_tree_meta',                   true),
                  ('crm_core_runtime',     'org.org_dept_closure',                true),
                  ('crm_core_runtime',     'org.org_entitlement_cache',           true),
                  ('crm_core_worker',      'tasks.sys_wakeups',                   true),
                  ('office_files_runtime', 'files.ref_org_users',                 true),
                  ('office_files_runtime', 'files.ref_acc_roles',                 true),
                  ('office_files_runtime', 'files.ref_org_companies',             true),
                  ('office_files_runtime', 'files.ref_org_departments',           true),
                  ('office_files_runtime', 'files.ref_org_members',               true),
                  ('office_files_runtime', 'files.crm_entity_acl_entries',        true),
                  ('office_files_runtime', 'files.doc_legal_holds',               false),
                  ('office_files_worker',  'files.doc_legal_holds',               false),
                  ('messenger_runtime',    'messenger.msg_realtime_publish_intents',      false),
                  ('messenger_runtime',    'messenger.msg_omnichannel_delivery_log',      false),
                  ('messenger_runtime',    'notifications.ntf_realtime_delivery_intents', false)
              ) AS req(role_name, tbl, forbid_insert)
             WHERE pg_catalog.to_regclass(req.tbl) IS NOT NULL
               AND (
                   pg_catalog.has_table_privilege(req.role_name, pg_catalog.to_regclass(req.tbl), 'UPDATE')
                   OR pg_catalog.has_table_privilege(req.role_name, pg_catalog.to_regclass(req.tbl), 'DELETE')
                   OR (req.forbid_insert AND pg_catalog.has_table_privilege(req.role_name, pg_catalog.to_regclass(req.tbl), 'INSERT'))
               )
            UNION ALL
            SELECT 'cp_identities_pat_privileged_col_update:' || a.attname
              FROM pg_catalog.pg_attribute a
             WHERE pg_catalog.to_regclass('identity.cp_identities_pat') IS NOT NULL
               AND a.attrelid = pg_catalog.to_regclass('identity.cp_identities_pat')
               AND a.attnum > 0 AND NOT a.attisdropped
               AND a.attname NOT IN ('revoked_at', 'last_used_at', 'updated_at')
               AND pg_catalog.has_column_privilege('cp_runtime', a.attrelid, a.attnum, 'UPDATE')
            UNION ALL
            SELECT 'forbidden_identity_dml:' || req.role_name || ':' || req.tbl
              FROM (VALUES
                  ('cp_runtime', 'identity.cp_identities_pat',           false),
                  ('cp_worker',  'identity.cp_identities_pat',           true),
                  ('cp_runtime', 'identity.cp_identities_rest_commands', false),
                  ('cp_worker',  'identity.cp_identities_rest_commands', true)
              ) AS req(role_name, tbl, forbid_insert)
             WHERE pg_catalog.to_regclass(req.tbl) IS NOT NULL
               AND (
                   pg_catalog.has_table_privilege(req.role_name, pg_catalog.to_regclass(req.tbl), 'UPDATE')
                   OR pg_catalog.has_table_privilege(req.role_name, pg_catalog.to_regclass(req.tbl), 'DELETE')
                   OR (req.forbid_insert AND pg_catalog.has_table_privilege(req.role_name, pg_catalog.to_regclass(req.tbl), 'INSERT'))
               )
            UNION ALL
            SELECT 'utility_missing_schema_usage:' || u.rolname || ':' || n.nspname
              FROM pg_catalog.pg_roles u
              CROSS JOIN pg_catalog.pg_namespace n
             WHERE u.rolname IN ('flexcrm_archiver', 'flexcrm_replicator')
               AND n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND NOT pg_catalog.has_schema_privilege(u.oid, n.oid, 'USAGE')
            UNION ALL
            SELECT 'utility_missing_table_or_seq_select:' || u.rolname || ':' || n.nspname || '.' || c.relname
              FROM pg_catalog.pg_roles u
              CROSS JOIN pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE u.rolname IN ('flexcrm_archiver', 'flexcrm_replicator')
               AND n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND (
                   (c.relkind IN ('r', 'p') AND NOT pg_catalog.has_table_privilege(u.oid, c.oid, 'SELECT'))
                   OR (c.relkind = 'S' AND NOT pg_catalog.has_sequence_privilege(u.oid, c.oid, 'SELECT'))
                   OR (c.relkind = 'S' AND u.rolname = 'flexcrm_archiver'
                       AND pg_catalog.has_sequence_privilege(u.oid, c.oid, 'USAGE, UPDATE'))
               )
            UNION ALL
            SELECT 'utility_missing_default_privs:' || def_role.rolname || ':' || n.nspname || ':' || ot.objtype
              FROM pg_catalog.pg_namespace n
              JOIN pg_catalog.pg_roles own ON own.oid = n.nspowner
              JOIN pg_catalog.pg_roles def_role ON def_role.rolname IN (own.rolname, regexp_replace(own.rolname, '_owner$', '_migrator'))
              CROSS JOIN (VALUES ('r'), ('S')) AS ot(objtype)
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND own.rolname ~ '_owner$'
               AND NOT EXISTS (
                   SELECT 1 FROM pg_catalog.pg_default_acl d
                    WHERE d.defaclrole = def_role.oid
                      AND d.defaclnamespace = n.oid
                      AND d.defaclobjtype = ot.objtype
                      AND d.defaclacl::text LIKE '%flexcrm_archiver=%'
                      AND d.defaclacl::text LIKE '%flexcrm_replicator=%'
                      AND (? = 'control' OR ot.objtype <> 'S' OR d.defaclacl::text !~ 'flexcrm_archiver=[^/]*[Uw]')
               )
            SQL;

        $aclStmt = $pdo->prepare($aclSql);
        $aclStmt->execute([$target]);
        foreach ($aclStmt->fetchAll(PDO::FETCH_COLUMN) as $violation) {
            $v1[] = (string) $violation;
        }
    }

    /**
     * @param  array<string, mixed>  $decl
     * @param  list<string>  $v2
     * @return array{database: string, allow_connections: bool}
     */
    private function checkV2DatabaseAndTemplateAcl(PDO $pdo, string $target, bool $isStagingBuild, array $decl, array &$v2): array
    {
        $db = $pdo->query(<<<'SQL'
            SELECT datname, datistemplate, datallowconn, pg_catalog.pg_get_userbyid(datdba) AS owner
              FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()
            SQL)->fetch(PDO::FETCH_ASSOC);

        if (!is_array($db)) {
            $v2[] = 'missing_database_metadata';

            return ['database' => '', 'allow_connections' => false];
        }

        $isTemplate = self::asBool($db['datistemplate'] ?? false);
        $allowConn = self::asBool($db['datallowconn'] ?? false);
        $expectedTemplateFlag = ($target === 'template' && !$isStagingBuild);
        if ($isTemplate !== $expectedTemplateFlag || !$allowConn) {
            $v2[] = 'wrong_template_flags';
        }

        $acl = $pdo->query(<<<'SQL'
            SELECT a.privilege_type, a.grantee, r.rolname
              FROM pg_catalog.pg_database d
              CROSS JOIN LATERAL pg_catalog.aclexplode(coalesce(d.datacl, pg_catalog.acldefault('d', d.datdba))) a
              LEFT JOIN pg_catalog.pg_roles r ON r.oid = a.grantee
             WHERE d.datname = pg_catalog.current_database()
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $allowedRoles = array_merge($decl['database_connect_roles'][$target], [(string) $db['owner']]);
        foreach ($acl as $grant) {
            $isPublic = (int) $grant['grantee'] === 0;
            $priv = (string) $grant['privilege_type'];
            $rolname = $grant['rolname'];
            if (($isPublic && in_array($priv, ['CONNECT', 'TEMPORARY'], true))
                || ($priv === 'CONNECT' && !in_array($rolname, $allowedRoles, true))) {
                $v2[] = 'unexpected_database_acl:'.($rolname ?? 'PUBLIC').':'.$priv;
            }
        }

        return [
            'database' => (string) $db['datname'],
            'allow_connections' => $allowConn,
        ];
    }

    /** Independently pin the body in the catalog gate. No Central classes are loaded here. */
    private static function hasOnlyTenantBindingHold(PDO $pdo): bool
    {
        return self::asBool($pdo->query(<<<'SQL'
            SELECT count(*) = 1 AND bool_and(
                p.proname = 'hold_tenant_binding_v1' AND p.oid = pg_catalog.to_regprocedure('public.hold_tenant_binding_v1()')
                AND p.prokind = 'f' AND p.pronargs = 0 AND p.proallargtypes IS NULL
                AND p.prorettype = 'void'::regtype AND NOT p.proretset AND l.lanname = 'plpgsql'
                AND p.proowner = 'cp_owner'::regrole AND p.prosecdef AND p.provolatile = 'v' AND p.proparallel = 'u'
                AND NOT p.proisstrict AND NOT p.proleakproof AND p.prosupport = 0 AND p.procost = 100
                AND pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(p.prosrc, 'UTF8')), 'hex')
                    = '09df70a27d5268bb752a82aa5c332e53f2c10d6813a85fe8c6078e6b6af07f42'
                AND p.proconfig = ARRAY['search_path=pg_catalog, pg_temp']
                AND p.proacl = ARRAY['cp_owner=X/cp_owner'::aclitem, 'crm_core_maintenance=X/cp_owner'::aclitem]
            )
            AND pg_catalog.has_schema_privilege('crm_core_maintenance', 'public', 'USAGE')
            AND NOT pg_catalog.has_schema_privilege('cp_owner', 'public', 'CREATE')
            AND NOT EXISTS (
                SELECT FROM pg_catalog.pg_roles r
                 WHERE pg_catalog.pg_has_role('crm_core_maintenance', r.oid, 'SET')
                   AND (pg_catalog.has_schema_privilege(r.oid, 'public', 'CREATE')
                        OR pg_catalog.has_database_privilege(r.oid, current_database(), 'CREATE'))
            )
            AND pg_catalog.has_table_privilege('crm_core_maintenance', pg_catalog.to_regclass('public.tenant_binding'), 'SELECT')
            AND NOT pg_catalog.has_table_privilege('crm_core_maintenance', pg_catalog.to_regclass('public.tenant_binding'), 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER,MAINTAIN')
            AND NOT pg_catalog.has_any_column_privilege('crm_core_maintenance', pg_catalog.to_regclass('public.tenant_binding'), 'INSERT,UPDATE,REFERENCES')
            AND NOT pg_catalog.pg_has_role('crm_core_maintenance', 'cp_owner', 'MEMBER,USAGE,SET')
            AND NOT EXISTS (
                SELECT FROM pg_catalog.pg_roles WHERE NOT rolsuper AND rolname <> 'crm_core_maintenance'
                  AND pg_catalog.pg_has_role(oid, 'crm_core_maintenance', 'MEMBER,USAGE,SET')
            )
            FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_language l ON l.oid = p.prolang
            WHERE p.pronamespace = 'public'::regnamespace
            SQL)->fetchColumn());
    }

    /**
     * @param  list<string>  $v3
     * @return array{0: list<string>, 1: int}
     */
    private function checkV3PublicMarkerFksAndLocks(
        PDO $pdo,
        string $target,
        bool $isStagingBuild,
        ?string $expectedRefRegex,
        array &$v3,
    ): array {
        $publicRels = $pdo->query(<<<'SQL'
            SELECT c.relname, c.relkind, pg_catalog.pg_get_userbyid(c.relowner) AS owner,
                   c.relrowsecurity, c.relforcerowsecurity
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
             ORDER BY c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $publicTables = array_values(array_map(static fn (array $r): string => (string) $r['relname'], $publicRels));
        $publicFns = $pdo->query("SELECT p.proname FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public'")
            ->fetchAll(PDO::FETCH_COLUMN);
        if ($publicFns !== [] && ($target === 'control' || !self::hasOnlyTenantBindingHold($pdo))) {
            foreach ($publicFns as $fn) {
                $v3[] = 'public_function:'.(string) $fn;
            }
        }

        $markerRows = 0;
        if ($target === 'control') {
            if ($publicRels !== []) {
                $v3[] = 'nonempty_control_public:'.implode(',', $publicTables);
            }
        } else {
            foreach ($publicTables as $rel) {
                if ($rel !== 'tenant_binding') {
                    $v3[] = 'extra_public_rel:'.$rel;
                }
            }
            $binding = $publicRels[0] ?? null;
            if (count($publicRels) !== 1 || !is_array($binding)
                || $binding['relname'] !== 'tenant_binding'
                || $binding['owner'] !== 'cp_owner'
                || $binding['relkind'] !== 'r'
                || !self::asBool($binding['relrowsecurity'])
                || self::asBool($binding['relforcerowsecurity'])) {
                $v3[] = 'wrong_public_binding_relation';
            }
            if ($pdo->query("SELECT pg_catalog.to_regclass('public.tenant_binding')")->fetchColumn() !== null) {
                $shape = $pdo->query(<<<'SQL'
                    SELECT attname || ':' || pg_catalog.format_type(atttypid, atttypmod) ||
                           CASE WHEN attgenerated = '' THEN '' ELSE ':' || attgenerated::text END AS shape
                      FROM pg_catalog.pg_attribute
                     WHERE attrelid = pg_catalog.to_regclass('public.tenant_binding') AND attnum > 0 AND NOT attisdropped
                     ORDER BY attnum
                    SQL)->fetchAll(PDO::FETCH_COLUMN);
                $identityColumns = [
                    'singleton:boolean', 'protocol:character varying(128)', 'owner_id:character varying(128)',
                    'resource_ref:character varying(128)', 'incarnation:character varying(128)', 'recovery_generation:character varying(128)',
                ];
                $signed = $shape === [
                    ...$identityColumns, 'binding_id:smallint:s', 'account_id:uuid:s', 'plane_kind:text:s',
                    'legal_hold_active:boolean', 'template_version:integer', 'schema_digest:character(64)',
                    'schema_digest_signature:text', 'signing_kid:text',
                ];
                if (!$signed && $shape !== $identityColumns) {
                    $v3[] = 'wrong_public_binding_shape';
                } else {
                    $rows = $pdo->query('SELECT * FROM public.tenant_binding')->fetchAll(PDO::FETCH_ASSOC);
                    $markerRows = count($rows);
                    $row = $rows[0] ?? [];
                    $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
                    $refPattern = $expectedRefRegex ?? ($signed
                        ? '/\Aaccount:'.$uuid.'\z/'
                        : '/\Apg:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/');
                    $protocol = 'tenant.binding/1';
                    $reference = (string) ($row['resource_ref'] ?? '');
                    $generation = (string) ($row['incarnation'] ?? '');
                    $expectedVersion = null;
                    if ($target === 'template') {
                        $database = (string) $pdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
                        $legacyRef = self::templateBindingReference($database, $isStagingBuild);
                        $expectedVersion = $legacyRef === null ? null : substr($legacyRef, strlen('template:v'));
                        $templateRef = $signed ? 'template:template_flexcrm_v'.$expectedVersion : $legacyRef;
                        $protocol = $signed ? 'tenant.binding/1' : 'tenant-postgres/v1';
                        $refPattern = $legacyRef === null ? '/(?!)/' : '/\A'.preg_quote($templateRef, '/').'\z/';
                    }
                    $valid = $markerRows === 1 && self::asBool($row['singleton'] ?? false)
                        && ($row['protocol'] ?? null) === $protocol && ($row['owner_id'] ?? null) === 'tenant-postgres'
                        && preg_match($refPattern, $reference) === 1 && $generation !== ''
                        && preg_match('/\A[0-9a-f]{32}\z/', (string) ($row['recovery_generation'] ?? '')) === 1;
                    if ($signed) {
                        $accountId = $row['account_id'] ?? null;
                        $valid = $valid && (int) $row['binding_id'] === 1 && preg_match('/\A'.$uuid.'\z/', $generation) === 1
                            && ($target === 'template'
                                ? $row['plane_kind'] === 'tenant_template' && $accountId === null
                                : $row['plane_kind'] === 'tenant_data' && is_string($accountId) && $reference === 'account:'.$accountId);
                        $unsignedStage = $isStagingBuild && $target === 'template' && $row['template_version'] === null
                            && $row['schema_digest'] === null && $row['schema_digest_signature'] === null && $row['signing_kid'] === null;
                        $valid = $valid && ($unsignedStage || ((int) $row['template_version'] >= 1
                            && ($expectedVersion === null || (string) $row['template_version'] === $expectedVersion)
                            && preg_match('/\A[0-9a-f]{64}\z/', (string) $row['schema_digest']) === 1
                            && preg_match('/\A[A-Za-z0-9_-]{86}\z/', (string) $row['schema_digest_signature']) === 1
                            && trim((string) $row['signing_kid']) !== ''));
                    }
                    if (!$valid) {
                        $v3[] = 'invalid_tenant_binding_row_cardinality_or_values';
                    }
                }
            }
        }

        $fkAndLockSql = <<<'SQL'
            SELECT 'cross_schema_fk:' || co.conname AS violation
              FROM pg_catalog.pg_constraint co
              JOIN pg_catalog.pg_class a ON a.oid = co.conrelid
              JOIN pg_catalog.pg_class b ON b.oid = co.confrelid
             WHERE co.contype = 'f' AND a.relnamespace <> b.relnamespace
            UNION ALL
            SELECT 'idle_advisory_lock:' || a.usename
              FROM pg_catalog.pg_stat_activity a
              JOIN pg_catalog.pg_locks l USING (pid)
             WHERE a.datname = pg_catalog.current_database()
               AND a.usename ~ '_(runtime|worker)$'
               AND a.state = 'idle'
               AND l.locktype = 'advisory'
            SQL;
        foreach ($pdo->query($fkAndLockSql)->fetchAll(PDO::FETCH_COLUMN) as $violation) {
            $v3[] = (string) $violation;
        }

        return [$publicTables, $markerRows];
    }

    /**
     * @param  array<string, mixed>  $decl
     * @param  list<array{schema_name: string, table_name: string, rls_posture: string}>|null  $expectedTables
     * @param  list<string>  $v4
     * @param  list<string>  $v5
     */
    private function checkV4AndV5RlsAndPolicies(
        PDO $pdo,
        string $target,
        array $decl,
        string $sockitRlsMode,
        ?array $expectedTables,
        array &$v4,
        array &$v5,
    ): void {
        $manifestSchemas = $decl['planes'][$target === 'control' ? 'control_plane' : 'tenant_plane']['schemas'] ?? [];
        $exceptions = $decl['exceptions'];
        $bySchema = array_column($manifestSchemas, null, 'schema');

        $tables = $pdo->query(<<<'SQL'
            SELECT n.nspname AS schema, c.relname AS name, c.oid, c.relkind,
                   c.relrowsecurity AS enabled, c.relforcerowsecurity AS forced,
                   EXISTS (SELECT 1 FROM pg_catalog.pg_inherits WHERE inhrelid = c.oid) AS child
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND c.relkind IN ('r', 'p')
             ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $policiesByTable = [];
        $polRows = $pdo->query('SELECT schemaname, tablename, policyname, permissive, roles::text AS roles, cmd, qual, with_check FROM pg_catalog.pg_policies')
            ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($polRows as $polRow) {
            $policiesByTable[$polRow['schemaname'].'.'.$polRow['tablename']][] = $polRow;
        }

        $actualIndex = [];
        $exceptionTally = [];
        $idxLeadStmt = $pdo->prepare(<<<'SQL'
            SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_attribute WHERE attrelid = ?::oid AND attname = 'company_id' AND NOT attisdropped) AS has_company_id,
                   EXISTS (
                       SELECT 1 FROM pg_catalog.pg_index i
                         JOIN pg_catalog.pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
                         JOIN pg_catalog.pg_class c ON c.oid = i.indexrelid
                         JOIN pg_catalog.pg_am am ON am.oid = c.relam
                        WHERE i.indrelid = ?::oid AND am.amname = 'btree' AND a.attname = 'company_id' AND i.indisvalid
                   ) AS has_leading_idx
            SQL);

        foreach ($tables as $table) {
            if (self::asBool($table['child'])) {
                continue;
            }
            $schemaName = (string) $table['schema'];
            $tableName = (string) $table['name'];
            $key = $schemaName.'.'.$tableName;
            $actualIndex[$key] = $table;
            $schemaSpec = $bySchema[$schemaName] ?? [];

            if ($schemaSpec === [] || !self::isAllowedTable($schemaName, $tableName, $schemaSpec, $exceptions)) {
                $v4[] = "undeclared_table:{$key}";
            }

            [$enable, $force] = self::resolvePosture($schemaName, $tableName, $schemaSpec, $exceptions, $sockitRlsMode, $exceptionTally);
            $enabled = self::asBool($table['enabled']);
            $forced = self::asBool($table['forced']);
            $tablePolicies = $policiesByTable[$key] ?? [];
            if ($enabled !== $enable || $forced !== $force || ($enable && $tablePolicies === [])) {
                $v4[] = "undeclared_or_wrong_rls:{$key}";
            }

            if (!$force) {
                continue;
            }

            $commands = [];
            foreach ($tablePolicies as $policy) {
                if ($policy['cmd'] === 'ALL') {
                    if (!self::isValidSystemPolicy($policy)) {
                        $v5[] = "wrong_policy:{$key}:{$policy['policyname']}";
                    }
                    continue;
                }
                $commands[$policy['cmd']] = true;
                $qual = trim((string) ($policy['qual'] ?? ''));
                $withCheck = trim((string) ($policy['with_check'] ?? ''));
                $expression = $qual.' '.$withCheck;
                $blankWrite = $policy['cmd'] !== 'SELECT'
                    && (preg_match('/\A\(?true\)?\z/i', $qual) === 1 || preg_match('/\A\(?true\)?\z/i', $withCheck) === 1);
                if ($blankWrite || preg_match('/\(\s*SELECT\b.*(?:current_setting|visible_compan)/is', $expression) !== 1) {
                    $v5[] = "wrong_policy:{$key}:{$policy['policyname']}";
                }
            }
            // Receipt retention forbids DELETE. The queue is indexed by exact account/company.
            if ($key === 'crm.operation_intents') {
                if (count($tablePolicies) !== 3
                    || array_diff(['SELECT', 'INSERT', 'UPDATE'], array_keys($commands)) !== []
                    || array_unique(array_column($tablePolicies, 'roles')) !== ['{crm_core_owner}']) {
                    $v5[] = "wrong_operation_policies:{$key}";
                }
                if (!self::asBool($pdo->query(<<<'SQL'
                    SELECT EXISTS (
                        SELECT FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
                          JOIN pg_attribute c ON c.attrelid = i.indrelid AND c.attnum = i.indkey[1]
                         WHERE i.indrelid = 'crm.operation_intents'::regclass AND i.indisvalid AND i.indisready
                           AND a.attname = 'account_id' AND c.attname = 'company_id'
                    )
                    SQL)->fetchColumn())) {
                    $v5[] = "missing_operation_scope_index:{$key}";
                }
                continue;
            }
            if (array_diff(['SELECT', 'INSERT', 'UPDATE', 'DELETE'], array_keys($commands)) !== []) {
                $v5[] = "missing_command_policy:{$key}";
            }

            $idxLeadStmt->execute([$table['oid'], $table['oid']]);
            $idxInfo = $idxLeadStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($idxInfo) && self::asBool($idxInfo['has_company_id']) && !self::asBool($idxInfo['has_leading_idx'])) {
                $v5[] = "missing_company_leading_index:{$key}";
            }
        }

        if ($expectedTables !== null) {
            foreach ($expectedTables as $expected) {
                $key = $expected['schema_name'].'.'.$expected['table_name'];
                if (!isset($actualIndex[$key])) {
                    $v4[] = "missing_expected_table:{$key}";
                }
            }
        }

        foreach ($exceptions as $exception) {
            if (isset($bySchema[$exception['schema']])
                && ($exceptionTally[$exception['target']] ?? 0) > 0
                && $exceptionTally[$exception['target']] !== $exception['table_count']) {
                $v4[] = 'wrong_exception_count:'.$exception['target'];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $decl
     * @param  list<string>  $v6
     */
    private function checkV6CrossSchemaAndViews(PDO $pdo, string $target, array $decl, array &$v6): void
    {
        $viewViolations = $pdo->query(<<<'SQL'
            SELECT 'bad_view_or_matview:' || n.nspname || '.' || c.relname AS violation
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
               AND (
                   c.relkind = 'm'
                   OR (c.relkind = 'v' AND NOT ('security_invoker=true' = ANY(coalesce(c.reloptions, ARRAY[]::text[]))))
               )
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($viewViolations as $violation) {
            $v6[] = (string) $violation;
        }

        $manifestSchemas = $decl['planes'][$target === 'control' ? 'control_plane' : 'tenant_plane']['schemas'] ?? [];
        $schemaOwners = array_column($manifestSchemas, 'owner_role', 'schema');

        $tableGrants = $pdo->query(<<<'SQL'
            SELECT r.rolname, n.nspname, c.relname
              FROM pg_catalog.pg_roles r
              CROSS JOIN pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relkind IN ('r', 'p', 'v', 'f')
               AND n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND r.rolname ~ '_(runtime|worker)$'
               AND pg_catalog.has_table_privilege(r.oid, c.oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER')
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tableGrants as $grant) {
            $owner = $schemaOwners[$grant['nspname']] ?? null;
            if (in_array($grant['nspname'], ['integration', 'cp_integration'], true) || preg_replace('/_(runtime|worker)$/', '_owner', (string) $grant['rolname']) !== $owner) {
                $v6[] = 'foreign_table_acl:'.implode(':', [$grant['rolname'], $grant['nspname'], $grant['relname']]);
            }
        }

        $schemaGrants = $pdo->query(<<<'SQL'
            SELECT r.rolname, n.nspname,
                   pg_catalog.has_schema_privilege(r.oid, n.oid, 'CREATE') AS has_create,
                   pg_catalog.has_schema_privilege(r.oid, n.oid, 'USAGE') AS has_usage
              FROM pg_catalog.pg_roles r
              CROSS JOIN pg_catalog.pg_namespace n
             WHERE r.rolname ~ '_(runtime|worker)$'
               AND n.nspname !~ '^pg_' AND n.nspname <> 'information_schema'
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($schemaGrants as $grant) {
            $owner = $schemaOwners[$grant['nspname']] ?? null;
            $allowed = in_array($grant['nspname'], ['public', 'ext', 'org', 'access', 'integration'], true)
                || ($grant['nspname'] === 'ai_pxm' && str_starts_with((string) $grant['rolname'], 'crm_core_'))
                || preg_replace('/_(runtime|worker)$/', '_owner', (string) $grant['rolname']) === $owner;
            if (self::asBool($grant['has_create']) || (self::asBool($grant['has_usage']) && !$allowed)) {
                $v6[] = 'foreign_schema_acl:'.$grant['rolname'].':'.$grant['nspname'];
            }
        }

        if ($target !== 'control' && $pdo->query("SELECT pg_catalog.to_regclass('public.tenant_binding')")->fetchColumn() !== null) {
            if ($pdo->query("SELECT pg_catalog.to_regclass('crm.operation_intents')")->fetchColumn() !== null) {
                $this->checkOperationIntents($pdo, $v6);
            }
            $check = $pdo->prepare("SELECT pg_catalog.has_table_privilege(?, 'public.tenant_binding', 'SELECT')");
            foreach ($decl['runtime_worker_roles'] as $role) {
                if (str_starts_with($role, 'cp_') || !str_ends_with($role, '_runtime')) {
                    continue;
                }
                $check->execute([$role]);
                if (!self::asBool($check->fetchColumn())) {
                    $v6[] = "binding_not_readable:{$role}";
                }
            }
        }
    }

    /** @param list<string> $violations */
    private function checkOperationIntents(PDO $pdo, array &$violations): void
    {
        $checks = $pdo->query(<<<'SQL'
            WITH readers(role_name, policy_name) AS (
                VALUES ('crm_core_owner', 'crm_operation_intent_binding'), ('feed_owner', 'feed_publication_binding'),
                       ('messenger_owner', 'messenger_realtime_version_binding')
            ), api(routine, role_name) AS (
                VALUES ('assert_operation_intent_scope_v1', NULL),
                       ('enqueue_operation_intent_v1', 'crm_core_runtime'),
                       ('read_operation_intent_v1', 'crm_core_runtime'),
                       ('replay_operation_intent_v1', 'crm_core_runtime'),
                       ('claim_operation_intents_v1', 'crm_core_worker'),
                       ('recover_operation_intents_v1', 'crm_core_worker'),
                       ('settle_operation_intent_v1', 'crm_core_worker')
            )
            SELECT 'binding_reader:' || r.role_name
              FROM readers r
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
            UNION ALL
            SELECT 'unexpected_binding_membership:' || rolname FROM pg_roles
             WHERE rolname ~ '^(crm_core|feed|messenger)_(owner|migrator|runtime|worker)$'
               AND pg_has_role(oid, 'cp_owner', 'MEMBER,USAGE,SET')
            UNION ALL
            SELECT 'operation_intent_grants:' || rolname FROM pg_roles
             WHERE rolname ~ '_(runtime|worker)$'
               AND (has_any_column_privilege(oid, 'crm.operation_intents', 'SELECT,INSERT,UPDATE,REFERENCES')
                    OR has_table_privilege(oid, 'crm.operation_intents', 'DELETE,TRUNCATE,TRIGGER,MAINTAIN'))
            UNION ALL
            SELECT 'operation_intent_owner' FROM pg_class
             WHERE oid = 'crm.operation_intents'::regclass AND relowner <> 'crm_core_owner'::regrole
            UNION ALL
            SELECT 'operation_intent_function:' || a.routine
              FROM api a LEFT JOIN pg_proc p ON p.proname = a.routine AND p.pronamespace = 'crm'::regnamespace
             GROUP BY a.routine, a.role_name
            HAVING count(p.oid) <> 1 OR NOT bool_and(
                p.proowner = 'crm_core_owner'::regrole AND p.prosecdef = (a.role_name IS NOT NULL)
                AND p.proconfig IS NOT DISTINCT FROM ARRAY['search_path=pg_catalog, crm, pg_temp']
                AND (a.role_name IS NULL OR has_function_privilege(a.role_name, p.oid, 'EXECUTE'))
                AND NOT EXISTS (
                    SELECT FROM aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) e
                     WHERE e.grantee <> p.proowner AND (e.grantee IS DISTINCT FROM a.role_name::regrole::oid OR e.is_grantable)
                )
            )
            SQL);
        array_push($violations, ...$checks->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @param  list<string>  $trustedSchemas
     * @param  list<string>  $v7
     */
    private function checkV7SecurityDefiners(PDO $pdo, array $trustedSchemas, array &$v7): void
    {
        $functions = $pdo->query(<<<'SQL'
            SELECT n.nspname, p.proname,
                   (SELECT substr(cfg, 13) FROM unnest(p.proconfig) cfg WHERE cfg LIKE 'search_path=%' LIMIT 1) AS search_path,
                   pg_catalog.has_function_privilege('public', p.oid, 'EXECUTE') AS public_execute
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE p.prosecdef AND n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        foreach ($functions as $fn) {
            $rawPath = (string) ($fn['search_path'] ?? '');
            $tokens = $rawPath === '' ? [] : array_map('trim', explode(',', $rawPath));
            $first = array_shift($tokens);
            $last = array_pop($tokens);
            if ($first !== 'pg_catalog'
                || $last !== 'pg_temp'
                || array_diff($tokens, $trustedSchemas) !== []
                || self::asBool($fn['public_execute'])) {
                $v7[] = 'unsafe_security_definer:'.$fn['nspname'].'.'.$fn['proname'];
            }
        }
    }

    /**
     * @param  list<string>  $v8
     */
    private function checkV8Hygiene(PDO $pdo, array &$v8): void
    {
        $sql = <<<'SQL'
            SELECT 'bad_view_or_matview:' || n.nspname || '.' || c.relname AS violation
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
               AND (
                   c.relkind = 'm'
                   OR (c.relkind = 'v' AND NOT ('security_invoker=true' = ANY(coalesce(c.reloptions, ARRAY[]::text[]))))
                   OR (pg_catalog.pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT' AND EXISTS (
                       SELECT 1 FROM pg_catalog.pg_inherits i
                         JOIN pg_catalog.pg_partitioned_table p ON p.partrelid = i.inhparent
                        WHERE i.inhrelid = c.oid AND p.partstrat = 'r'
                   ))
               )
            UNION ALL
            SELECT 'banned_col_type:' || n.nspname || '.' || c.relname || '.' || a.attname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid
              JOIN pg_catalog.pg_type t ON t.oid = a.atttypid
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
               AND a.attnum > 0 AND NOT a.attisdropped AND t.typname IN ('float4', 'float8', 'citext')
            UNION ALL
            SELECT 'banned_gist_inet:' || ni.nspname || '.' || i.relname
              FROM pg_catalog.pg_index x
              JOIN pg_catalog.pg_class i ON i.oid = x.indexrelid
              JOIN pg_catalog.pg_namespace ni ON ni.oid = i.relnamespace
              JOIN pg_catalog.pg_am am ON am.oid = i.relam
              JOIN pg_catalog.pg_attribute a ON a.attrelid = i.oid
              JOIN pg_catalog.pg_type t ON t.oid = a.atttypid
              JOIN pg_catalog.pg_opclass op ON op.oid = ANY(x.indclass)
             WHERE am.amname = 'gist' AND t.typname IN ('inet', 'cidr') AND op.opcname IN ('gist_inet_ops', 'gist_cidr_ops')
            SQL;

        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $violation) {
            $v8[] = (string) $violation;
        }
    }

    /**
     * @param  array<string, mixed>  $schemaSpec
     * @param  list<array<string, mixed>>  $exceptions
     * @param  array<string, int>  $tally
     * @return array{0: bool, 1: bool}
     */
    private static function resolvePosture(
        string $schemaName,
        string $tableName,
        array $schemaSpec,
        array $exceptions,
        string $sockitRlsMode,
        array &$tally,
    ): array {
        foreach ($exceptions as $exception) {
            if ($exception['schema'] === $schemaName && fnmatch($exception['table_pattern'], $tableName)) {
                $tally[$exception['target']] = ($tally[$exception['target']] ?? 0) + 1;
                if (($exception['mode'] ?? '') === 'capability_versioned' && $sockitRlsMode === 'disabled') {
                    return [false, false];
                }

                return [(bool) $exception['enable_rls'], (bool) $exception['force_rls']];
            }
        }
        foreach ($schemaSpec['table_group_rls'] ?? [] as $group) {
            if (fnmatch((string) ($group['table_pattern'] ?? ''), $tableName)) {
                if (isset($group['enable_rls'], $group['force_rls'])) {
                    return [(bool) $group['enable_rls'], (bool) $group['force_rls']];
                }

                return self::rlsFlags((string) ($group['rls_mode'] ?? ''));
            }
        }

        return self::rlsFlags((string) ($schemaSpec['rls_mode'] ?? ''));
    }

    /**
     * @return array{0: bool, 1: bool}
     */
    private static function rlsFlags(string $mode): array
    {
        return match ($mode) {
            'enable_and_force', 'enforced' => [true, true],
            'enable_only' => [true, false],
            default => [false, false],
        };
    }

    /**
     * @param  array<string, mixed>  $schemaSpec
     * @param  list<array<string, mixed>>  $exceptions
     */
    private static function isAllowedTable(string $schemaName, string $tableName, array $schemaSpec, array $exceptions): bool
    {
        if (in_array($schemaName, ['ai_agt', 'ai_knk'], true)) {
            return true;
        }
        foreach ($exceptions as $exception) {
            if ($exception['schema'] === $schemaName && fnmatch($exception['table_pattern'], $tableName)) {
                return true;
            }
        }
        foreach ($schemaSpec['table_group_rls'] ?? [] as $group) {
            if (fnmatch((string) ($group['table_pattern'] ?? ''), $tableName)) {
                return true;
            }
        }
        foreach ($schemaSpec['key_tables'] ?? [] as $entry) {
            if (preg_match('/\A([a-z0-9_]+(?:\*)?)\s*(?:\(|$)/', (string) $entry, $match) === 1
                && fnmatch($match[1], $tableName)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private static function isValidSystemPolicy(array $policy): bool
    {
        $rawRoles = trim((string) ($policy['roles'] ?? '{}'), '{}');
        $roles = array_values(array_filter(array_map('trim', explode(',', $rawRoles)), static fn (string $r): bool => $r !== ''));
        if ($roles === []) {
            return false;
        }
        foreach ($roles as $role) {
            if (preg_match('/\A[a-z0-9_]+_(?:maintenance|migrator)\z/', $role) !== 1) {
                return false;
            }
        }
        $qual = (string) ($policy['qual'] ?? '');
        $withCheck = (string) ($policy['with_check'] ?? '');
        $pattern = '/\(\s*SELECT\b.*current_setting\s*\(\s*\'flexcrm\.company_mode\'.*\'system\'/is';

        return preg_match($pattern, $qual) === 1 && ($withCheck === '' || preg_match($pattern, $withCheck) === 1);
    }

    private static function asBool(mixed $value): bool
    {
        return in_array($value, [true, 't', 1, '1'], true);
    }
}
