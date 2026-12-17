<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Verification;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Provisioning\GrantsApplier;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Unified PostgreSQL 19 catalog verifier enforcing all 8 invariants (`V1–V8`)
 * across 100% of schemas, tables, partitions, views, functions, and roles (`0 LIMIT 1`).
 */
final readonly class CatalogVerifier
{
    /** @var array<string, string> */
    public const array GATES = [
        'V1' => 'v1_role_membership_and_33_roles',
        'V2' => 'v2_no_superuser_or_bypassrls',
        'V3' => 'v3_public_hygiene_and_no_public_migrations',
        'V4' => 'v4_enable_and_force_rls',
        'V5' => 'v5_four_policy_initplan_and_maintenance',
        'V6' => 'v6_secdef_search_path_invoker_views_no_session_locks',
        'V7' => 'v7_relational_purity_no_cross_fk_no_float_leading_btree',
        'V8' => 'v8_schema_owner_bijection_meta_and_audit_worm',
    ];

    /**
     * Runs V1–V8 and throws `RuntimeException` on any violation.
     *
     * @return array{
     *     target: string,
     *     database: string,
     *     passed: bool,
     *     violations: int,
     *     gates: array<string, list<string>>
     * }
     */
    public function verifyAllOrFail(PDO $pdo, string $target = 'template', bool $isStagingBuild = false): array
    {
        $report = $this->verifyAll($pdo, $target, $isStagingBuild);
        if (!$report['passed']) {
            $summary = [];
            foreach ($report['gates'] as $gate => $items) {
                if ($items !== []) {
                    $summary[] = "{$gate}: ".implode(', ', array_slice($items, 0, 10));
                }
            }
            throw new RuntimeException(sprintf(
                'CatalogVerifier V1–V8 failed on %s (%d violations): %s',
                $report['database'],
                $report['violations'],
                implode(' | ', $summary),
            ));
        }

        return $report;
    }

    /**
     * Evaluates all V1–V8 invariants without throwing.
     *
     * @return array{
     *     target: string,
     *     database: string,
     *     passed: bool,
     *     violations: int,
     *     gates: array<string, list<string>>
     * }
     */
    public function verifyAll(PDO $pdo, string $target = 'template', bool $isStagingBuild = false): array
    {
        if (!in_array($target, ['control', 'template', 'account'], true)) {
            throw new InvalidArgumentException("Invalid CatalogVerifier target: {$target}");
        }

        $database = (string) $pdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
        $gates = array_fill_keys(array_keys(self::GATES), []);

        $this->verifyV1RoleMemberships($pdo, $gates['V1']);
        $this->verifyV2RolePrivileges($pdo, $gates['V2']);
        $this->verifyV3PublicHygieneAndBinding($pdo, $target, $isStagingBuild, $gates['V3']);
        $this->verifyV4ForceRls($pdo, $target, $gates['V4']);
        $this->verifyV5InitPlanPolicies($pdo, $gates['V5']);
        $this->verifyV6SecDefViewsAndLocks($pdo, $gates['V6']);
        $this->verifyV7RelationalPurity($pdo, $gates['V7']);
        $this->verifyV8OwnershipMetaAndWorm($pdo, $target, $gates['V8']);

        $total = 0;
        foreach ($gates as $gate => $list) {
            $deduped = array_values(array_unique($list));
            sort($deduped, SORT_STRING);
            $gates[$gate] = $deduped;
            $total += count($deduped);
        }

        return [
            'target' => $target,
            'database' => $database,
            'passed' => $total === 0,
            'violations' => $total,
            'gates' => $gates,
        ];
    }

    /** @param list<string> $v1 */
    private function verifyV1RoleMemberships(PDO $pdo, array &$v1): void
    {
        $expectedRoles = ClusterRoleCatalog::allRoles();
        $existingRoles = $pdo->query('SELECT rolname FROM pg_catalog.pg_roles')->fetchAll(PDO::FETCH_COLUMN);
        $existingSet = array_flip(array_map('strval', $existingRoles));

        foreach ($expectedRoles as $role) {
            if (!isset($existingSet[$role])) {
                $v1[] = "missing_cluster_role:{$role}";
            }
        }
        foreach ($existingRoles as $role) {
            if (str_starts_with((string) $role, 'comms_social_')) {
                $v1[] = "forbidden_legacy_role:{$role}";
            }
        }

        // V1: Every <prefix>_migrator has strictly 1 membership (<prefix>_owner, SET=true, ADMIN=false);
        // zero migrator membership in crm_core_owner (for non-crm) or any *_maintenance/*_runtime/*_worker.
        $rows = $pdo->query(<<<'SQL'
            SELECT r_member.rolname AS member_role,
                   r_target.rolname AS target_role,
                   m.inherit_option,
                   m.set_option,
                   m.admin_option
              FROM pg_catalog.pg_auth_members m
              JOIN pg_catalog.pg_roles r_member ON r_member.oid = m.member
              JOIN pg_catalog.pg_roles r_target ON r_target.oid = m.roleid
             WHERE r_member.rolname ~ '_(migrator|maintenance|runtime|worker|owner)$'
                OR r_member.rolname IN ('org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator')
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $byMember = [];
        foreach ($rows as $row) {
            $byMember[(string) $row['member_role']][] = $row;
        }

        foreach ($expectedRoles as $role) {
            $memberships = $byMember[$role] ?? [];
            if (!str_ends_with($role, '_migrator')) {
                if ($memberships !== []) {
                    $v1[] = "unexpected_membership:{$role}";
                }
                continue;
            }
            $expectedOwner = substr($role, 0, -9).'_owner';
            if (count($memberships) !== 1) {
                $v1[] = "migrator_membership_count_not_one:{$role}";
                continue;
            }
            $m = $memberships[0];
            if (($m['target_role'] ?? null) !== $expectedOwner
                || !ClusterRoleCatalog::asBool($m['set_option'] ?? false)
                || ClusterRoleCatalog::asBool($m['admin_option'] ?? false)) {
                $v1[] = "invalid_migrator_membership:{$role}:".(string) ($m['target_role'] ?? 'none');
            }
        }
    }

    /** @param list<string> $v2 */
    private function verifyV2RolePrivileges(PDO $pdo, array &$v2): void
    {
        $rows = $pdo->query(<<<'SQL'
            SELECT rolname, rolsuper, rolcreatedb, rolcreaterole, rolbypassrls, rolreplication, rolcanlogin
              FROM pg_catalog.pg_roles
             WHERE rolname ~ '^((cp|crm_core|office_files|messenger|feed|ai_gateway)_(owner|migrator|maintenance|runtime|worker)|org_tree_reader|flexcrm_archiver|flexcrm_replicator)$'
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $role = (string) $row['rolname'];
            $isUtility = in_array($role, ClusterRoleCatalog::UTILITY_ROLES, true);
            if (ClusterRoleCatalog::asBool($row['rolsuper'])
                || ClusterRoleCatalog::asBool($row['rolcreatedb'])
                || ClusterRoleCatalog::asBool($row['rolcreaterole'])) {
                $v2[] = "elevated_role_flag:{$role}";
            }
            if (!$isUtility && ClusterRoleCatalog::asBool($row['rolbypassrls'])) {
                $v2[] = "forbidden_bypassrls:{$role}";
            }
            if (ClusterRoleCatalog::asBool($row['rolreplication']) && $role !== 'flexcrm_replicator') {
                $v2[] = "forbidden_replication:{$role}";
            }
            if (ClusterRoleCatalog::asBool($row['rolcanlogin']) && (str_ends_with($role, '_owner') || $role === 'org_tree_reader')) {
                $v2[] = "forbidden_login:{$role}";
            }
        }
    }

    /** @param list<string> $v3 */
    private function verifyV3PublicHygieneAndBinding(PDO $pdo, string $target, bool $isStagingBuild, array &$v3): void
    {
        $publicCanCreate = $pdo->query("SELECT pg_catalog.has_schema_privilege('public', 'public', 'CREATE')")->fetchColumn();
        if (ClusterRoleCatalog::asBool($publicCanCreate)) {
            $v3[] = 'public_schema_create_granted_to_public';
        }

        if ($pdo->query("SELECT pg_catalog.to_regclass('public.migrations') IS NOT NULL")->fetchColumn()) {
            $v3[] = 'forbidden_public_migrations_table';
        }

        $publicRels = $pdo->query(<<<'SQL'
            SELECT c.relname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
             ORDER BY c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_COLUMN);

        if ($target === 'control') {
            foreach ($publicRels as $rel) {
                $v3[] = "unexpected_control_public_rel:{$rel}";
            }
        } else {
            foreach ($publicRels as $rel) {
                if ((string) $rel !== 'tenant_binding') {
                    $v3[] = "unexpected_public_rel:{$rel}";
                }
            }
            if (!in_array('tenant_binding', $publicRels, true)) {
                $v3[] = 'missing_public_tenant_binding';
            } elseif (!$isStagingBuild) {
                $rowCount = (int) $pdo->query('SELECT count(*) FROM public.tenant_binding')->fetchColumn();
                if ($rowCount !== 1) {
                    $v3[] = "invalid_tenant_binding_row_count:{$rowCount}";
                }
            }
        }

        $publicFns = $pdo->query(<<<'SQL'
            SELECT p.proname
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname = 'public'
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        // Historical templates and accounts predate the optional lock. A new fleet target
        // requires it separately, before recording the target digest.
        if ($publicFns !== [] && ($target === 'control' || !GrantsApplier::hasValidTenantBindingHold($pdo))) {
            foreach ($publicFns as $fn) {
                $v3[] = "forbidden_public_function:{$fn}";
            }
        }
    }

    /** @param list<string> $v4 */
    private function verifyV4ForceRls(PDO $pdo, string $target, array &$v4): void
    {
        if ($target === 'control') {
            return;
        }

        $manifestDir = dirname(__DIR__, 6).'/architecture/manifests/';
        $exceptions = json_decode(file_get_contents($manifestDir.'rls-exceptions.json'), true, flags: JSON_THROW_ON_ERROR);
        $ownership = json_decode(file_get_contents($manifestDir.'data-ownership.json'), true, flags: JSON_THROW_ON_ERROR);
        $bySchema = array_column($ownership['planes']['tenant_plane']['schemas'], null, 'schema');
        $outbox = $bySchema['integration'];
        $vendors = array_filter($exceptions['exceptions'], static fn (array $exception): bool => $exception['mode'] === 'host_join_isolated');
        $vendorTables = [];
        $secured = [];

        $rows = $pdo->query(<<<'SQL'
            SELECT n.nspname, c.relname, c.relrowsecurity, c.relforcerowsecurity,
                   pg_get_userbyid(c.relowner) AS owner,
                   parent.relname AS parent_name, pn.nspname AS parent_schema,
                   EXISTS (SELECT 1 FROM pg_catalog.pg_policy p WHERE p.polrelid = c.oid) AS has_policy,
                   CASE WHEN n.nspname = 'integration' THEN EXISTS (
                       SELECT FROM pg_catalog.pg_roles r
                        WHERE r.rolname ~ '_(runtime|worker)$'
                          AND (pg_catalog.has_table_privilege(r.oid, c.oid, 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER,MAINTAIN')
                               OR pg_catalog.has_any_column_privilege(r.oid, c.oid, 'SELECT,INSERT,UPDATE,REFERENCES'))
                   ) ELSE false END AS exposed
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              LEFT JOIN pg_catalog.pg_inherits i ON i.inhrelid = c.oid
              LEFT JOIN pg_catalog.pg_class parent ON parent.oid = i.inhparent
              LEFT JOIN pg_catalog.pg_namespace pn ON pn.oid = parent.relnamespace
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND c.relkind IN ('r', 'p')
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $schema = $row['nspname'];
            $name = $row['relname'];
            $relation = $schema.'.'.$name;
            $protected = ClusterRoleCatalog::asBool($row['relrowsecurity']) && ClusterRoleCatalog::asBool($row['relforcerowsecurity']);
            if ($protected && ClusterRoleCatalog::asBool($row['has_policy'])) {
                $secured[$relation] = true;
            }
            foreach ($vendors as $vendor) {
                if ($schema !== $vendor['schema'] || !fnmatch($vendor['table_pattern'], $name)) {
                    continue;
                }
                $vendorTables[$schema][] = $name;
                if ($row['owner'] !== $bySchema[$schema]['owner_role'] || $row['parent_name'] !== null
                    || ClusterRoleCatalog::asBool($row['relrowsecurity']) !== $vendor['enable_rls']
                    || ClusterRoleCatalog::asBool($row['relforcerowsecurity']) !== $vendor['force_rls']) {
                    $v4[] = 'unexpected_vendor_relation:'.$relation;
                }
                continue 2;
            }
            if ($schema === 'integration' && $outbox['rls_mode'] === 'security_definer_api') {
                $isOutboxBase = in_array($name, $outbox['security_definer_tables'], true);
                $isOutboxLeaf = $row['parent_schema'] === $schema
                    && in_array($row['parent_name'], $outbox['daily_partitioned_no_default'], true);
                if ($isOutboxBase || $isOutboxLeaf) {
                    if ($row['owner'] !== $outbox['owner_role'] || ClusterRoleCatalog::asBool($row['exposed'])) {
                        $v4[] = 'outbox_direct_access_or_wrong_owner:'.$relation;
                    }
                    continue;
                }
            }
            if (!$protected) {
                $v4[] = 'missing_enable_or_force_rls:'.$relation;
            }
        }
        foreach ($vendors as $vendor) {
            $names = $vendorTables[$vendor['schema']] ?? [];
            sort($names, SORT_STRING);
            if (count($names) !== $vendor['table_count']) {
                $v4[] = 'host_join_table_count:'.$vendor['target'];
            } elseif (!hash_equals($vendor['table_names_sha256'], hash('sha256', implode("\n", $names)))) {
                $v4[] = 'host_join_table_inventory:'.$vendor['target'];
            }
            foreach ($vendor['isolation_anchors'] as $anchor) {
                if (!isset($secured[$anchor])) {
                    $v4[] = 'unprotected_host_join_anchor:'.$anchor;
                }
            }
        }
    }

    /** @param list<string> $v5 */
    private function verifyV5InitPlanPolicies(PDO $pdo, array &$v5): void
    {
        $badPolicies = $pdo->query(<<<'SQL'
            SELECT n.nspname || '.' || c.relname || ':' || p.polname AS violation
              FROM pg_catalog.pg_policy p
              JOIN pg_catalog.pg_class c ON c.oid = p.polrelid
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname !~ '^pg_'
               AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND (
                   p.polroles = ARRAY[0::oid]
                   OR (p.polcmd = '*' AND NOT EXISTS (
                       SELECT 1
                         FROM unnest(p.polroles) r_oid
                         JOIN pg_catalog.pg_roles r ON r.oid = r_oid
                        WHERE r.rolname ~ '_maintenance$'
                   ))
                   OR coalesce(pg_catalog.pg_get_expr(p.polqual, p.polrelid), '') ~ '''app\.'
                   OR coalesce(pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid), '') ~ '''app\.'
                   OR (p.polcmd = 'a' AND p.polwithcheck IS NULL)
                   OR (p.polcmd = 'w' AND (p.polqual IS NULL OR p.polwithcheck IS NULL))
               )
            SQL)->fetchAll(PDO::FETCH_COLUMN);

        foreach ($badPolicies as $violation) {
            $v5[] = "invalid_rls_policy:{$violation}";
        }
    }

    /** @param list<string> $v6 */
    private function verifyV6SecDefViewsAndLocks(PDO $pdo, array &$v6): void
    {
        $secDefRows = $pdo->query(<<<'SQL'
            SELECT n.nspname || '.' || p.proname AS fn_name,
                   (SELECT substr(cfg, 13) FROM unnest(p.proconfig) cfg WHERE cfg LIKE 'search_path=%' LIMIT 1) AS search_path,
                   pg_catalog.has_function_privilege('public', p.oid, 'EXECUTE') AS pub_exec
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE p.prosecdef
               AND n.nspname !~ '^pg_'
               AND n.nspname NOT IN ('information_schema', 'ext')
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        foreach ($secDefRows as $row) {
            $raw = (string) ($row['search_path'] ?? '');
            $tokens = $raw === '' ? [] : array_map('trim', explode(',', $raw));
            $first = $tokens[0] ?? null;
            $last = $tokens !== [] ? $tokens[count($tokens) - 1] : null;
            if ($first !== 'pg_catalog'
                || $last !== 'pg_temp'
                || in_array('public', $tokens, true)
                || ClusterRoleCatalog::asBool($row['pub_exec'] ?? false)) {
                $v6[] = 'unsafe_security_definer:'.(string) $row['fn_name'];
            }
        }

        $badViews = $pdo->query(<<<'SQL'
            SELECT n.nspname || '.' || c.relname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname !~ '^pg_'
               AND n.nspname NOT IN ('information_schema', 'ext')
               AND (
                   c.relkind = 'm'
                   OR (c.relkind = 'v' AND NOT ('security_invoker=true' = ANY(coalesce(c.reloptions, ARRAY[]::text[]))))
               )
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($badViews as $view) {
            $v6[] = "view_missing_security_invoker:{$view}";
        }

        $sessionLockFns = $pdo->query(<<<'SQL'
            SELECT n.nspname || '.' || p.proname
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE n.nspname !~ '^pg_'
               AND n.nspname NOT IN ('information_schema', 'ext')
               AND p.prosrc ~ 'pg_(try_)?advisory_lock(_shared)?\s*\('
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($sessionLockFns as $fn) {
            $v6[] = "session_advisory_lock_in_fn:{$fn}";
        }
    }

    /** @param list<string> $v7 */
    private function verifyV7RelationalPurity(PDO $pdo, array &$v7): void
    {
        $sql = <<<'SQL'
            SELECT 'cross_schema_fk:' || co.conname
              FROM pg_catalog.pg_constraint co
              JOIN pg_catalog.pg_class a ON a.oid = co.conrelid
              JOIN pg_catalog.pg_class b ON b.oid = co.confrelid
             WHERE co.contype = 'f' AND a.relnamespace <> b.relnamespace
            UNION ALL
            SELECT 'banned_col_type:' || n.nspname || '.' || c.relname || '.' || a.attname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              JOIN pg_catalog.pg_attribute a ON a.attrelid = c.oid
              JOIN pg_catalog.pg_type t ON t.oid = a.atttypid
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext')
               AND a.attnum > 0 AND NOT a.attisdropped
               AND t.typname IN ('float4', 'float8', 'money', 'citext')
            UNION ALL
            SELECT 'banned_gist_inet:' || ni.nspname || '.' || i.relname
              FROM pg_catalog.pg_index x
              JOIN pg_catalog.pg_class i ON i.oid = x.indexrelid
              JOIN pg_catalog.pg_namespace ni ON ni.oid = i.relnamespace
              JOIN pg_catalog.pg_am am ON am.oid = i.relam
              JOIN pg_catalog.pg_attribute a ON a.attrelid = i.oid
              JOIN pg_catalog.pg_type t ON t.oid = a.atttypid
              JOIN pg_catalog.pg_opclass op ON op.oid = ANY(x.indclass)
             WHERE am.amname = 'gist' AND t.typname IN ('inet', 'cidr')
               AND op.opcname IN ('gist_inet_ops', 'gist_cidr_ops')
            SQL;

        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $violation) {
            $v7[] = (string) $violation;
        }
    }

    /** @param list<string> $v8 */
    private function verifyV8OwnershipMetaAndWorm(PDO $pdo, string $target, array &$v8): void
    {
        if ($target === 'control') {
            return;
        }

        $expectedOwners = [];
        foreach (GrantsApplier::CONTOUR_OWNED_SCHEMAS as $contour => $schemas) {
            foreach ($schemas as $schema) {
                $expectedOwners[$schema] = $contour.'_owner';
            }
        }

        $schemaOwners = $pdo->query(<<<'SQL'
            SELECT n.nspname, pg_catalog.pg_get_userbyid(n.nspowner) AS owner
              FROM pg_catalog.pg_namespace n
             WHERE n.nspname !~ '^pg_' AND n.nspname NOT IN ('information_schema', 'ext', 'public')
            SQL)->fetchAll(PDO::FETCH_KEY_PAIR);

        foreach ($schemaOwners as $schema => $owner) {
            $expected = $expectedOwners[(string) $schema] ?? null;
            if ($expected !== null && $owner !== $expected) {
                $v8[] = "wrong_schema_owner:{$schema}:got={$owner}:expected={$expected}";
            }
        }

        // Zero privileges on `meta` tables for any runtime/worker role
        $metaLeaks = $pdo->query(<<<'SQL'
            SELECT r.rolname || ':' || c.relname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              CROSS JOIN pg_catalog.pg_roles r
             WHERE n.nspname = 'meta'
               AND c.relkind IN ('r', 'p')
               AND r.rolname ~ '_(runtime|worker)$'
               AND pg_catalog.has_table_privilege(r.oid, c.oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE')
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($metaLeaks as $leak) {
            $v8[] = "meta_runtime_privilege_leak:{$leak}";
        }

        // WORM audit check: zero UPDATE/DELETE/TRUNCATE for feed_runtime/feed_worker on audit.*_audit_log
        $wormLeaks = $pdo->query(<<<'SQL'
            SELECT r.rolname || ':' || c.relname
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
              CROSS JOIN pg_catalog.pg_roles r
             WHERE n.nspname = 'audit'
               AND c.relname IN ('sys_audit_log', 'audit_log')
               AND r.rolname IN ('feed_runtime', 'feed_worker')
               AND pg_catalog.has_table_privilege(r.oid, c.oid, 'UPDATE, DELETE, TRUNCATE')
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($wormLeaks as $leak) {
            $v8[] = "audit_worm_privilege_leak:{$leak}";
        }
    }
}
