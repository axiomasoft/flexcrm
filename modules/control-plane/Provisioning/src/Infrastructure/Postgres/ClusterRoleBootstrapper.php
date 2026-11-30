<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\DbVerify\GrantsApplier;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Idempotently provisions the 28 fixed PostgreSQL 19 cluster roles and executes
 * the privileged DBA bootstrap pass for default privileges and SECURITY DEFINER ownership.
 */
final class ClusterRoleBootstrapper
{
    /** @var list<string> */
    public const array CELL_PREFIXES = ['cp', 'crm_core', 'office_files', 'comms_social', 'ai_gateway'];

    /** @var list<string> */
    public const array UTILITY_ROLES = ['org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator'];

    /** @var list<string> */
    public const array PARTITIONED_TENANT_SCHEMAS = ['crm', 'social', 'audit', 'integration'];

    /** @var array<string, string> */
    public const array TENANT_SCHEMA_OWNERS = [
        'org' => 'crm_core',
        'access' => 'crm_core',
        'crm' => 'crm_core',
        'tasks' => 'crm_core',
        'office_ops' => 'crm_core',
        'commerce' => 'crm_core',
        'vert_construction' => 'crm_core',
        'files' => 'office_files',
        'comms' => 'comms_social',
        'social' => 'comms_social',
        'audit' => 'comms_social',
        'integration' => 'comms_social',
        'ai' => 'ai_gateway',
        'ai_agt' => 'ai_gateway',
        'ai_knk' => 'ai_gateway',
        'ai_pxm' => 'ai_gateway',
    ];

    /** @var array<string, string> */
    public const array CONTROL_SCHEMA_OWNERS = [
        'provisioning' => 'cp',
        'identity' => 'cp',
        'entitlements' => 'cp',
        'billing' => 'cp',
        'ai_metering' => 'cp',
        'integration' => 'cp',
    ];

    private const array TENANT_RUNTIME_CALLERS = [
        'crm_core_runtime',
        'crm_core_worker',
        'office_files_runtime',
        'office_files_worker',
        'comms_social_runtime',
        'comms_social_worker',
        'ai_gateway_runtime',
        'ai_gateway_worker',
    ];

    private const array DEFINER_POLICIES = [
        'org.resolve_visible_companies(uuid,uuid,text)' => ['org_tree_reader', [...self::TENANT_RUNTIME_CALLERS, 'crm_core_maintenance']],
        'org.trg_org_tree_bump_epoch()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'org.trg_org_departments_closure_insert_fn()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'org.trg_org_departments_closure_reparent_fn()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_roles_invalidate_sessions()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_roles_check_company_change()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_ura_check_role_company()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_role_permissions_guard()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_ura_prevent_last_owner()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.trg_acc_ura_change()' => ['org_tree_reader', ['crm_core_owner', 'crm_core_migrator']],
        'access.init_tenant_tx_ctx_v1(uuid,uuid,text,uuid,uuid,text,text,uuid,text)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'access.verify_epoch_fence_v1(text,uuid,text,text,uuid,bigint,bigint,bigint)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'access.consume_entity_quota_v1(text,text,numeric,numeric)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'access.consume_account_quota_v1(text,text,numeric,numeric)' => ['org_tree_reader', self::TENANT_RUNTIME_CALLERS],
        'tasks.claim_wakeup_batch_v1(text,text[],integer,integer)' => ['org_tree_reader', ['crm_core_worker']],
        'tasks.renew_wakeup_lease_v1(uuid,text,bigint,integer)' => ['org_tree_reader', ['crm_core_worker']],
        'tasks.complete_wakeup_v1(uuid,text,bigint,text,timestamp with time zone,text)' => ['org_tree_reader', ['crm_core_worker']],
        'files.extend_legal_hold_v1(uuid,timestamp with time zone,smallint,text)' => ['org_tree_reader', ['office_files_runtime', 'office_files_worker']],
        'files.release_expired_legal_hold_v1(uuid,text)' => ['org_tree_reader', ['office_files_runtime', 'office_files_worker']],
        'files.break_glass_release_legal_hold_v1(uuid,uuid,uuid,text,text)' => ['org_tree_reader', ['office_files_maintenance']],
        'social.can_read_feed_audience_v1(uuid,text,ext.ltree,uuid)' => ['org_tree_reader', ['comms_social_runtime', 'comms_social_worker']],
        'social.search_feed_ids_v1(text,ext.ltree[],uuid[],integer)' => ['org_tree_reader', ['comms_social_runtime', 'comms_social_worker']],
    ];

    /** @var array<string, list<string>> */
    private const array ROLE_TIMEOUTS = [
        '_owner' => [],
        '_migrator' => [
            'statement_timeout' => '60s',
            'lock_timeout' => '2s',
            'idle_in_transaction_session_timeout' => '30s',
        ],
        '_maintenance' => [
            'statement_timeout' => '60s',
            'lock_timeout' => '2s',
            'idle_in_transaction_session_timeout' => '30s',
        ],
        '_runtime' => [
            'statement_timeout' => '5s',
            'lock_timeout' => '1s',
            'idle_in_transaction_session_timeout' => '10s',
            'transaction_timeout' => '30s',
        ],
        '_worker' => [
            'statement_timeout' => '30s',
            'lock_timeout' => '2s',
            'idle_in_transaction_session_timeout' => '15s',
            'transaction_timeout' => '60s',
        ],
    ];

    /**
     * Returns the canonical specification for all 28 cluster roles.
     *
     * @return array<string, array{
     *     name: string,
     *     kind: 'cell'|'utility',
     *     login: bool,
     *     inherit: bool,
     *     bypassrls: bool,
     *     replication: bool,
     *     member_of: ?string,
     *     timeouts: array<string, string>
     * }>
     */
    public static function roleDefinitions(): array
    {
        $roles = [];

        foreach (self::CELL_PREFIXES as $prefix) {
            foreach (self::ROLE_TIMEOUTS as $suffix => $timeouts) {
                $name = $prefix.$suffix;
                $roles[$name] = [
                    'name' => $name,
                    'kind' => 'cell',
                    'login' => $suffix !== '_owner',
                    'inherit' => in_array($suffix, ['_migrator', '_maintenance'], true),
                    'bypassrls' => false,
                    'replication' => false,
                    'member_of' => $suffix === '_migrator' ? $prefix.'_owner' : null,
                    'timeouts' => $timeouts,
                ];
            }
        }

        $roles['org_tree_reader'] = [
            'name' => 'org_tree_reader',
            'kind' => 'utility',
            'login' => false,
            'inherit' => false,
            'bypassrls' => true,
            'replication' => false,
            'member_of' => null,
            'timeouts' => [],
        ];
        $roles['flexcrm_archiver'] = [
            'name' => 'flexcrm_archiver',
            'kind' => 'utility',
            'login' => true,
            'inherit' => false,
            'bypassrls' => true,
            'replication' => false,
            'member_of' => null,
            'timeouts' => [],
        ];
        $roles['flexcrm_replicator'] = [
            'name' => 'flexcrm_replicator',
            'kind' => 'utility',
            'login' => true,
            'inherit' => false,
            'bypassrls' => true,
            'replication' => true,
            'member_of' => null,
            'timeouts' => [],
        ];

        return $roles;
    }

    /**
     * Returns all 22 role names that require LOGIN credentials.
     *
     * @return list<string>
     */
    public static function loginRoleNames(): array
    {
        $logins = [];
        foreach (self::roleDefinitions() as $name => $spec) {
            if ($spec['login']) {
                $logins[] = $name;
            }
        }

        return $logins;
    }

    /**
     * Provisions all 25 cell roles and 3 narrow utility roles idempotently under a DBA/superuser connection.
     *
     * @param  array<string, string>  $loginPasswords
     * @return array{roles_provisioned: int, cell_roles: int, utility_roles: int, password_encryption: string}
     */
    public function bootstrapClusterRoles(PDO $dbaPdo, #[\SensitiveParameter] array $loginPasswords): array
    {
        self::assertDbaSession($dbaPdo);
        $encryption = (string) $dbaPdo->query('SHOW password_encryption')->fetchColumn();
        if ($encryption !== 'scram-sha-256') {
            throw new RuntimeException('PostgreSQL password_encryption must be scram-sha-256; found '.$encryption.'.');
        }

        $definitions = self::roleDefinitions();
        foreach ($definitions as $name => $spec) {
            if ($spec['login']) {
                $password = $loginPasswords[$name] ?? null;
                if (!is_string($password) || $password === '' || str_contains($password, "\0")) {
                    throw new InvalidArgumentException("Explicit non-empty SCRAM password required for LOGIN role {$name}.");
                }
            }
        }

        $startedTx = !$dbaPdo->inTransaction();
        if ($startedTx) {
            $dbaPdo->beginTransaction();
        }
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");

            foreach ($definitions as $name => $spec) {
                $quotedRole = self::quoteIdent($name);
                $attributes = [
                    $spec['login'] ? 'LOGIN' : 'NOLOGIN',
                    'NOSUPERUSER',
                    'NOCREATEDB',
                    'NOCREATEROLE',
                    $spec['inherit'] ? 'INHERIT' : 'NOINHERIT',
                    $spec['replication'] ? 'REPLICATION' : 'NOREPLICATION',
                    $spec['bypassrls'] ? 'BYPASSRLS' : 'NOBYPASSRLS',
                ];
                if ($spec['login']) {
                    $quotedPassword = $dbaPdo->quote($loginPasswords[$name]);
                    if ($quotedPassword === false) {
                        throw new RuntimeException("Failed to quote password for role {$name}.");
                    }
                    $attributes[] = 'PASSWORD '.$quotedPassword;
                }
                $attrSql = implode(' ', $attributes);
                $literalRole = $dbaPdo->quote($name);

                $dbaPdo->exec(sprintf(
                    'DO $role$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = %s) THEN CREATE ROLE %s; END IF; END $role$;',
                    $literalRole,
                    $quotedRole,
                ));
                $dbaPdo->exec("ALTER ROLE {$quotedRole} WITH {$attrSql}");

                foreach ($spec['timeouts'] as $setting => $value) {
                    $dbaPdo->exec(sprintf(
                        'ALTER ROLE %s SET %s = %s',
                        $quotedRole,
                        self::quoteIdent($setting),
                        $dbaPdo->quote($value),
                    ));
                }
            }

            $memberships = $dbaPdo->query(<<<'SQL'
                SELECT member.rolname AS member, parent.rolname AS parent, grantor.rolname AS grantor,
                       m.admin_option, m.inherit_option, m.set_option
                  FROM pg_catalog.pg_auth_members m
                  JOIN pg_catalog.pg_roles member ON member.oid = m.member
                  JOIN pg_catalog.pg_roles parent ON parent.oid = m.roleid
                  JOIN pg_catalog.pg_roles grantor ON grantor.oid = m.grantor
                SQL)->fetchAll(PDO::FETCH_ASSOC);
            $grantor = $dbaPdo->query('SELECT current_user')->fetchColumn();
            foreach ($memberships as $membership) {
                $name = $membership['member'];
                if (!isset($definitions[$name])) {
                    continue;
                }
                if ($definitions[$name]['member_of'] === $membership['parent']
                    && !self::asBool($membership['admin_option'])
                    && self::asBool($membership['inherit_option'])
                    && self::asBool($membership['set_option'])
                    && $membership['grantor'] === $grantor) {
                    continue;
                }
                $member = self::quoteIdent($name);
                // Existing roles can have names outside the fixed FlexCRM identifier policy.
                $dbaPdo->exec(sprintf(
                    'REVOKE %s FROM %s GRANTED BY %s CASCADE',
                    self::catalogIdentifier($membership['parent']),
                    $member,
                    self::catalogIdentifier($membership['grantor']),
                ));
            }
            foreach ($definitions as $name => $spec) {
                if ($spec['member_of'] !== null) {
                    $owner = self::quoteIdent($spec['member_of']);
                    $member = self::quoteIdent($name);
                    $dbaPdo->exec("GRANT {$owner} TO {$member} WITH ADMIN FALSE, INHERIT TRUE, SET TRUE");
                }
            }

            $extraBypass = $dbaPdo->query(<<<'SQL'
                SELECT rolname FROM pg_catalog.pg_roles
                 WHERE rolbypassrls AND NOT rolsuper
                   AND rolname NOT IN ('org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator')
                SQL)->fetchAll(PDO::FETCH_COLUMN);
            if ($extraBypass !== []) {
                throw new RuntimeException('Unexpected BYPASSRLS roles present: '.implode(', ', $extraBypass));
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

        return [
            'roles_provisioned' => count($definitions),
            'cell_roles' => count(self::CELL_PREFIXES) * 5,
            'utility_roles' => count(self::UTILITY_ROLES),
            'password_encryption' => $encryption,
        ];
    }

    /**
     * Executes the privileged DBA default-privilege and cross-cell schema USAGE pass on the active database.
     *
     * Installs ALTER DEFAULT PRIVILEGES for BOTH `<cell>_owner` AND `<cell>_migrator` (plus `<cell>_maintenance`
     * on partitioned schemas) so future tables, sequences, and partitions never lose least-privilege or archive grants.
     *
     * @param  array<string, string>  $schemasByOwnerPrefix  Map of schema => cell prefix (e.g. 'org' => 'crm_core')
     * @param  list<string>  $partitionedSchemas
     */
    public function bootstrapDatabaseSchemaPrivileges(
        PDO $dbaPdo,
        array $schemasByOwnerPrefix = self::TENANT_SCHEMA_OWNERS,
        array $partitionedSchemas = self::PARTITIONED_TENANT_SCHEMAS,
    ): void {
        self::assertDbaSession($dbaPdo);
        self::ensureGrantsApplierLoaded();

        $startedTx = !$dbaPdo->inTransaction();
        if ($startedTx) {
            $dbaPdo->beginTransaction();
        }
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");

            foreach ($schemasByOwnerPrefix as $schema => $prefix) {
                if (!in_array($prefix, self::CELL_PREFIXES, true)) {
                    throw new InvalidArgumentException("Unknown cell role prefix: {$prefix}");
                }
                $qSchema = self::quoteIdent($schema);
                $owner = self::quoteIdent($prefix.'_owner');
                $migrator = self::quoteIdent($prefix.'_migrator');
                $maintenance = self::quoteIdent($prefix.'_maintenance');
                $runtime = self::quoteIdent($prefix.'_runtime');
                $worker = self::quoteIdent($prefix.'_worker');

                $dbaPdo->exec("CREATE SCHEMA IF NOT EXISTS {$qSchema} AUTHORIZATION {$owner}");
                $dbaPdo->exec("REVOKE ALL ON SCHEMA {$qSchema} FROM PUBLIC");
                $dbaPdo->exec("GRANT USAGE, CREATE ON SCHEMA {$qSchema} TO {$owner}, {$migrator}");
                $dbaPdo->exec("GRANT USAGE ON SCHEMA {$qSchema} TO {$maintenance}, {$runtime}, {$worker}, flexcrm_archiver, flexcrm_replicator");
                $dbaPdo->exec("REVOKE USAGE, UPDATE ON ALL SEQUENCES IN SCHEMA {$qSchema} FROM flexcrm_archiver");

                $grantCreators = [$owner, $migrator];
                foreach ($grantCreators as $creator) {
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE ALL ON TABLES FROM PUBLIC");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator");

                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$creator} IN SCHEMA {$qSchema} REVOKE USAGE, UPDATE ON SEQUENCES FROM flexcrm_archiver");

                    if ($schema === 'identity') {
                        GrantsApplier::restrictIdentityDefaults($dbaPdo, $creator);
                    } elseif ($schema !== 'integration') {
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
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} GRANT SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator");
                    $dbaPdo->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$maintenance} IN SCHEMA {$qSchema} REVOKE USAGE, UPDATE ON SEQUENCES FROM flexcrm_archiver");
                }
            }

            // Bounded cross-cell schema USAGE strictly for narrow SECURITY DEFINER RPC invocation (0 raw table grants).
            $plane2Callers = 'crm_core_runtime, crm_core_worker, crm_core_maintenance, '
                .'office_files_runtime, office_files_worker, office_files_maintenance, '
                .'comms_social_runtime, comms_social_worker, comms_social_maintenance, '
                .'ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance';
            foreach (['org', 'access', 'integration'] as $sharedSchema) {
                if (isset($schemasByOwnerPrefix[$sharedSchema])) {
                    $qShared = self::quoteIdent($sharedSchema);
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

    /**
     * Transfers SECURITY DEFINER function ownership (including NOLOGIN BYPASSRLS `org_tree_reader`),
     * revokes PUBLIC EXECUTE, and applies explicit per-function EXECUTE grants under DBA privilege only.
     *
     * @param  array<string, string>  $ownerOverrides  Map of `schema.proname` or full `schema.proname(args)` => role
     * @param  array<string, list<string>>  $executeGrants  Map of `schema.proname` or signature => allowed roles
     * @param  list<string>  $preInstallSqlStatements  Optional DBA SQL statements executed while org_tree_reader has temp CREATE
     * @param  list<string>  $definerGrantSchemas  Schemas needing temporary CREATE grant for org_tree_reader ownership transfer
     */
    public function bootstrapDefinerFunctions(
        PDO $dbaPdo,
        array $ownerOverrides = [],
        array $executeGrants = [],
        array $preInstallSqlStatements = [],
        array $definerGrantSchemas = ['org', 'access', 'tasks', 'files', 'social', 'office_ops'],
    ): void {
        self::assertDbaSession($dbaPdo);

        foreach (self::DEFINER_POLICIES as $signature => [$owner, $callers]) {
            $ownerOverrides[$signature] ??= $owner;
            $executeGrants[$signature] ??= $callers;
        }

        $existingSchemas = $dbaPdo->query("SELECT nspname FROM pg_catalog.pg_namespace WHERE nspname NOT LIKE 'pg_%' AND nspname <> 'information_schema'")
            ->fetchAll(PDO::FETCH_COLUMN);
        $fnSchemas = $dbaPdo->query(<<<'SQL'
            SELECT DISTINCT n.nspname
              FROM pg_catalog.pg_proc p
              JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
             WHERE p.prosecdef AND n.nspname NOT IN ('pg_catalog', 'information_schema', 'ext', 'public')
            SQL)->fetchAll(PDO::FETCH_COLUMN);
        $candidateSchemas = array_values(array_unique(array_merge($definerGrantSchemas, array_map('strval', $fnSchemas))));
        $tempSchemas = array_values(array_intersect($candidateSchemas, array_map('strval', $existingSchemas)));

        $startedTx = !$dbaPdo->inTransaction();
        if ($startedTx) {
            $dbaPdo->beginTransaction();
        }
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '30s'");

            if ($tempSchemas !== []) {
                $schemaList = implode(', ', array_map(self::quoteIdent(...), $tempSchemas));
                $dbaPdo->exec("GRANT CREATE ON SCHEMA {$schemaList} TO org_tree_reader");
            }

            try {
                foreach ($preInstallSqlStatements as $sql) {
                    $dbaPdo->exec($sql);
                }

                $searchPath = $dbaPdo->query('SHOW search_path')->fetchColumn();
                $dbaPdo->exec('SET LOCAL search_path = pg_catalog');
                $functions = $dbaPdo->query(<<<'SQL'
                    SELECT p.oid::regprocedure::text AS signature,
                           p.prokind AS kind,
                           n.nspname AS schema_name,
                           p.proname AS function_name,
                           pg_catalog.pg_get_userbyid(n.nspowner) AS schema_owner,
                           pg_catalog.pg_get_userbyid(p.proowner) AS current_owner
                      FROM pg_catalog.pg_proc p
                      JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
                     WHERE p.prosecdef
                       AND p.prokind IN ('f', 'p')
                       AND n.nspname NOT IN ('pg_catalog', 'information_schema', 'ext')
                     ORDER BY n.nspname COLLATE "C", p.proname COLLATE "C"
                    SQL)->fetchAll(PDO::FETCH_ASSOC);

                foreach ($functions as $fn) {
                    $signature = (string) $fn['signature'];
                    $kind = ($fn['kind'] ?? 'f') === 'p' ? 'PROCEDURE' : 'FUNCTION';
                    $shortKey = $fn['schema_name'].'.'.$fn['function_name'];
                    $targetOwner = $ownerOverrides[$signature] ?? $ownerOverrides[$shortKey] ?? null;
                    if ($targetOwner === null && str_ends_with((string) $fn['schema_owner'], '_owner')) {
                        $targetOwner = (string) $fn['schema_owner'];
                    }

                    if ($targetOwner !== null && $targetOwner !== $fn['current_owner']) {
                        $dbaPdo->exec("ALTER {$kind} {$signature} OWNER TO ".self::quoteIdent($targetOwner));
                    }

                    $dbaPdo->exec("REVOKE ALL ON {$kind} {$signature} FROM PUBLIC");

                    $callers = $executeGrants[$signature] ?? $executeGrants[$shortKey] ?? [];
                    if ($callers !== []) {
                        $quotedCallers = implode(', ', array_map(self::quoteIdent(...), $callers));
                        $dbaPdo->exec("GRANT EXECUTE ON {$kind} {$signature} TO {$quotedCallers}");
                    }
                }
                $dbaPdo->exec("SELECT pg_catalog.set_config('search_path', ".$dbaPdo->quote((string) $searchPath).", true)");
            } finally {
                if ($tempSchemas !== []) {
                    $schemaList = implode(', ', array_map(self::quoteIdent(...), $tempSchemas));
                    $dbaPdo->exec("REVOKE CREATE ON SCHEMA {$schemaList} FROM org_tree_reader");
                }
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

    public static function assertDbaSession(PDO $pdo): void
    {
        $row = $pdo->query(<<<'SQL'
            SELECT current_setting('server_version_num')::integer AS server_version_num,
                   pg_catalog.current_database() AS database_name,
                   session_user AS session_user,
                   current_user AS current_user,
                   r.rolsuper,
                   r.rolcreaterole
              FROM pg_catalog.pg_roles r
             WHERE r.rolname = current_user
            SQL)->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            throw new RuntimeException('Cannot verify DBA session role.');
        }

        $major = intdiv((int) $row['server_version_num'], 10000);
        if ($major !== 19) {
            throw new RuntimeException("PostgreSQL 19 is required; detected version {$major}.");
        }

        $currentUser = (string) $row['current_user'];
        if (isset(self::roleDefinitions()[$currentUser])) {
            throw new RuntimeException("Cluster role {$currentUser} cannot execute privileged DBA bootstrap operations.");
        }

        if (!in_array($row['rolsuper'] ?? null, [true, 't', 1, '1'], true)) {
            throw new RuntimeException('Privileged DBA bootstrap requires a PostgreSQL superuser DBA role.');
        }
    }

    private static function asBool(mixed $value): bool
    {
        return in_array($value, [true, 't', 1, '1'], true);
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

    private static function catalogIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    public static function quoteIdent(string $identifier): string
    {
        if (preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid PostgreSQL identifier: {$identifier}");
        }

        return '"'.$identifier.'"';
    }
}
