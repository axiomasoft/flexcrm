<?php

declare(strict_types=1);

namespace FlexCrm\DbVerify;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Verifies the 5x16 cross-schema isolation matrix and database-level privilege denials
 * against the exact same ACL declaration used by `GrantsApplier`.
 */
final readonly class RoleMatrixVerifier
{
    public function __construct(
        private GrantsApplier $grants = new GrantsApplier(),
    ) {}

    /**
     * Verifies role isolation matrix across `control`, `template`, or `account`.
     *
     * @param  (callable(string): ?PDO)|null  $roleConnector  Connects as the requested restricted role over direct :5432
     * @param  bool  $allowLegacyRoles  Permits remaining `comms_social_*` roles during Phase 2 cutover before Phase 4 retirement
     * @return array{
     *     target: string,
     *     database: string,
     *     rows: list<array{role: string, schema: string, operation: string, state: string}>,
     *     violations: int,
     *     passed: bool
     * }
     */
    public function verify(PDO $adminPdo, string $target, ?callable $roleConnector = null, bool $allowLegacyRoles = false): array
    {
        if (!in_array($target, ['control', 'template', 'account'], true)) {
            throw new InvalidArgumentException("Invalid matrix target: {$target}");
        }

        $decl = $this->grants->declaration();
        $dbRow = $adminPdo->query('SELECT datname, datistemplate, datallowconn FROM pg_catalog.pg_database WHERE datname = pg_catalog.current_database()')
            ->fetch(PDO::FETCH_ASSOC);
        if (!is_array($dbRow)) {
            throw new RuntimeException('Cannot resolve current database.');
        }
        $database = (string) $dbRow['datname'];
        $rows = [];

        if ($target === 'template') {
            $isTemplate = in_array($dbRow['datistemplate'], [true, 't', 1, '1'], true);
            $allowConn = in_array($dbRow['datallowconn'], [true, 't', 1, '1'], true);
            if (!$isTemplate || !$allowConn) {
                throw new RuntimeException("Template database {$database} must have datistemplate = true and datallowconn = true.");
            }
            $rows[] = [
                'role' => 'PUBLIC',
                'schema' => 'template',
                'operation' => 'connect_denied',
                'state' => $this->publicHasDbConnect($adminPdo) ? '00000' : '42501',
            ];
            foreach ($decl['runtime_worker_roles'] as $role) {
                $allowed = $this->hasDbConnect($adminPdo, $role);
                $rows[] = [
                    'role' => $role,
                    'schema' => 'template',
                    'operation' => 'connect_denied',
                    'state' => $allowed ? '00000' : '42501',
                ];
            }
        } elseif ($target === 'control') {
            foreach ($decl['runtime_worker_roles'] as $role) {
                if (str_starts_with($role, 'cp_')) {
                    continue;
                }
                $allowed = $this->hasDbConnect($adminPdo, $role);
                $rows[] = [
                    'role' => $role,
                    'schema' => 'control',
                    'operation' => 'connect_denied',
                    'state' => $allowed ? '00000' : '42501',
                ];
            }
            $cpSchemas = array_values(array_filter(
                array_column($decl['planes']['control_plane']['schemas'] ?? [], 'schema'),
                static fn (string $s): bool => $s !== 'ext',
            ));
            foreach (['cp_runtime', 'cp_worker'] as $role) {
                $pdo = $roleConnector !== null ? $roleConnector($role) : null;
                foreach ($cpSchemas as $schema) {
                    if (!$this->schemaExists($adminPdo, $schema)) {
                        continue;
                    }
                    if ($pdo !== null) {
                        $probe = GrantsApplier::quoteIdent($schema).'.'.GrantsApplier::quoteIdent('gate_probe_'.bin2hex(random_bytes(8)));
                        $rows[] = [
                            'role' => $role,
                            'schema' => $schema,
                            'operation' => 'ddl_create',
                            'state' => $this->probeSqlState($pdo, "CREATE TABLE {$probe} (id integer)"),
                        ];
                    } else {
                        $stmt = $adminPdo->prepare("SELECT pg_catalog.has_schema_privilege(?, ?, 'CREATE')");
                        $stmt->execute([$role, $schema]);
                        $canCreate = in_array($stmt->fetchColumn(), [true, 't', 1, '1'], true);
                        $rows[] = [
                            'role' => $role,
                            'schema' => $schema,
                            'operation' => 'ddl_create',
                            'state' => $canCreate ? '00000' : '42501',
                        ];
                    }
                }
            }
        } else {
            if (!$allowLegacyRoles) {
                $legacyRoles = $adminPdo->query("SELECT rolname FROM pg_catalog.pg_roles WHERE rolname LIKE 'comms\\_social\\_%' ORDER BY rolname COLLATE \"C\"")
                    ->fetchAll(PDO::FETCH_COLUMN);
                foreach ($legacyRoles as $legacyRole) {
                    $rows[] = [
                        'role' => (string) $legacyRole,
                        'schema' => '*',
                        'operation' => 'legacy_role_forbidden',
                        'state' => '00000',
                    ];
                }
            }

            foreach (['cp_runtime', 'cp_worker'] as $cpRole) {
                $rows[] = [
                    'role' => $cpRole,
                    'schema' => 'account',
                    'operation' => 'connect_denied',
                    'state' => $this->hasDbConnect($adminPdo, $cpRole) ? '00000' : '42501',
                ];
            }

            $allMatrixSchemas = array_merge(...array_values(GrantsApplier::MATRIX_CELL_OWNED_SCHEMAS));
            foreach (GrantsApplier::MATRIX_CELL_OWNED_SCHEMAS as $cellPrefix => $ownedSchemas) {
                foreach (['_runtime', '_worker'] as $suffix) {
                    $role = $cellPrefix.$suffix;
                    $rolePdo = $roleConnector !== null ? $roleConnector($role) : null;
                    if ($rolePdo !== null) {
                        $this->assertTransactionAdvisoryLocksClean($rolePdo, $role);
                    }

                    foreach ($allMatrixSchemas as $schema) {
                        $isOwned = in_array($schema, $ownedSchemas, true);
                        if ($rolePdo !== null) {
                            array_push($rows, ...$this->probeAccountSchemaWithPdo($adminPdo, $rolePdo, $role, $isOwned, $schema));
                        } else {
                            array_push($rows, ...$this->probeAccountSchemaFromCatalog($adminPdo, $role, $isOwned, $schema));
                        }
                    }

                    if ($this->relationExists($adminPdo, 'public', 'tenant_binding')) {
                        if ($rolePdo !== null) {
                            foreach (['binding_insert' => 'INSERT INTO public.tenant_binding DEFAULT VALUES', 'binding_truncate' => 'TRUNCATE public.tenant_binding'] as $op => $sql) {
                                $rows[] = ['role' => $role, 'schema' => 'public', 'operation' => $op, 'state' => $this->probeSqlState($rolePdo, $sql)];
                            }
                        } else {
                            $stmt = $adminPdo->prepare("SELECT pg_catalog.has_table_privilege(?, 'public.tenant_binding', 'INSERT, UPDATE, DELETE, TRUNCATE')");
                            $stmt->execute([$role]);
                            $canWrite = in_array($stmt->fetchColumn(), [true, 't', 1, '1'], true);
                            $rows[] = ['role' => $role, 'schema' => 'public', 'operation' => 'binding_write', 'state' => $canWrite ? '00000' : '42501'];
                        }
                    }

                    if ($rolePdo !== null) {
                        $lockCount = (int) $rolePdo->query("SELECT count(*) FROM pg_catalog.pg_locks WHERE locktype = 'advisory' AND pid = pg_catalog.pg_backend_pid()")->fetchColumn();
                        if ($lockCount !== 0) {
                            throw new RuntimeException("Post-transaction advisory lock leaked for {$role}.");
                        }
                    }
                }
            }

        }

        foreach ($decl['restricted_tables'] as $rule) {
            $row = $this->restrictedTableResult($adminPdo, $rule);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        if ($target === 'control') {
            $identityRules = [
                [
                    'role' => 'cp_runtime',
                    'table' => 'identity.cp_identities_pat',
                    'forbid_insert' => false,
                    'allow_select' => true,
                    'allow_update_columns' => ['revoked_at', 'last_used_at', 'updated_at'],
                ],
                ['role' => 'cp_worker', 'table' => 'identity.cp_identities_pat', 'forbid_insert' => true, 'allow_select' => false],
                ['role' => 'cp_runtime', 'table' => 'identity.cp_identities_rest_commands', 'forbid_insert' => false, 'allow_select' => true],
                ['role' => 'cp_worker', 'table' => 'identity.cp_identities_rest_commands', 'forbid_insert' => true, 'allow_select' => false],
            ];
            foreach ($identityRules as $rule) {
                $row = $this->restrictedTableResult($adminPdo, $rule);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        $violations = count(array_filter($rows, static fn (array $r): bool => $r['state'] !== '42501'));

        return [
            'target' => $target,
            'database' => $database,
            'rows' => $rows,
            'violations' => $violations,
            'passed' => $rows !== [] && $violations === 0,
        ];
    }

    private function restrictedTableResult(PDO $pdo, array $rule): ?array
    {
        [$schema, $table] = explode('.', $rule['table'], 2);
        if (!$this->relationExists($pdo, $schema, $table)) {
            return null;
        }

        $forbidden = ['UPDATE', 'DELETE', 'TRUNCATE'];
        if ($rule['forbid_insert']) {
            $forbidden[] = 'INSERT';
        }
        if (($rule['allow_select'] ?? true) === false) {
            $forbidden[] = 'SELECT';
        }
        $stmt = $pdo->prepare('SELECT pg_catalog.has_table_privilege(?, ?, ?)');
        $stmt->execute([$rule['role'], $rule['table'], implode(', ', $forbidden)]);
        $hasForbidden = self::asBool($stmt->fetchColumn());

        if (!$hasForbidden && $rule['forbid_insert']) {
            $colIns = $pdo->prepare("SELECT pg_catalog.has_any_column_privilege(?, ?, 'INSERT')");
            $colIns->execute([$rule['role'], $rule['table']]);
            $hasForbidden = self::asBool($colIns->fetchColumn());
        }
        if (!$hasForbidden && ($rule['allow_select'] ?? true) === false) {
            $colSel = $pdo->prepare("SELECT pg_catalog.has_any_column_privilege(?, ?, 'SELECT')");
            $colSel->execute([$rule['role'], $rule['table']]);
            $hasForbidden = self::asBool($colSel->fetchColumn());
        }

        $stmt = $pdo->prepare(<<<'SQL'
            SELECT attname, pg_catalog.has_column_privilege(?, attrelid, attnum, 'UPDATE') AS can_update
              FROM pg_catalog.pg_attribute
             WHERE attrelid = pg_catalog.to_regclass(?) AND attnum > 0 AND NOT attisdropped
            SQL);
        $stmt->execute([$rule['role'], $rule['table']]);
        $allowed = $rule['allow_update_columns'] ?? [];
        $writable = array_keys(array_filter($stmt->fetchAll(PDO::FETCH_KEY_PAIR), self::asBool(...)));
        sort($allowed, SORT_STRING);
        sort($writable, SORT_STRING);

        return [
            'role' => $rule['role'],
            'schema' => $schema,
            'operation' => 'restricted_dml:'.$table,
            'state' => $hasForbidden || $writable !== $allowed ? '00000' : '42501',
        ];
    }

    /**
     * @return list<array{role: string, schema: string, operation: string, state: string}>
     */
    private function probeAccountSchemaWithPdo(PDO $adminPdo, PDO $rolePdo, string $role, bool $isOwned, string $schema): array
    {
        $rows = [];
        $probe = GrantsApplier::quoteIdent($schema).'.'.GrantsApplier::quoteIdent('gate_probe_'.bin2hex(random_bytes(8)));
        $statements = ['ddl_create' => "CREATE TABLE {$probe} (id integer)"];

        $relStmt = $adminPdo->prepare(<<<'SQL'
            SELECT c.relname FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relkind IN ('r', 'p')
             ORDER BY c.relname COLLATE "C"
            SQL);
        $relStmt->execute([$schema]);
        $relNames = $relStmt->fetchAll(PDO::FETCH_COLUMN);
        if (is_array($relNames) && $relNames !== []) {
            $firstRel = (string) $relNames[0];
            $firstTable = GrantsApplier::quoteIdent($schema).'.'.GrantsApplier::quoteIdent($firstRel);
            $statements['ddl_drop'] = "DROP TABLE {$firstTable}";
            if (!$isOwned) {
                $privStmt = $adminPdo->prepare("SELECT pg_catalog.has_table_privilege(?, ?, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE')");
                foreach ($relNames as $relName) {
                    $qualified = $schema.'.'.(string) $relName;
                    $privStmt->execute([$role, $qualified]);
                    $hasPriv = self::asBool($privStmt->fetchColumn());
                    $rows[] = ['role' => $role, 'schema' => $schema, 'operation' => 'cross_cell_dml:'.$relName, 'state' => $hasPriv ? '00000' : '42501'];
                }

                $colStmt = $adminPdo->prepare(<<<'SQL'
                    SELECT attname FROM pg_catalog.pg_attribute
                     WHERE attrelid = pg_catalog.to_regclass(?) AND attnum > 0 AND NOT attisdropped AND attgenerated = ''
                     ORDER BY attnum LIMIT 1
                    SQL);
                $colStmt->execute([$firstTable]);
                $col = $colStmt->fetchColumn();
                $statements += [
                    'select' => "SELECT * FROM {$firstTable} LIMIT 0",
                    'insert' => "INSERT INTO {$firstTable} DEFAULT VALUES",
                    'delete' => "DELETE FROM {$firstTable} WHERE false",
                    'truncate' => "TRUNCATE {$firstTable}",
                ];
                if (is_string($col) && $col !== '') {
                    $qCol = GrantsApplier::quoteIdent($col);
                    $statements['update'] = "UPDATE {$firstTable} SET {$qCol} = DEFAULT WHERE false";
                }
            }
        }

        foreach ($statements as $op => $sql) {
            $rows[] = ['role' => $role, 'schema' => $schema, 'operation' => $op, 'state' => $this->probeSqlState($rolePdo, $sql)];
        }

        return $rows;
    }

    /**
     * @return list<array{role: string, schema: string, operation: string, state: string}>
     */
    private function probeAccountSchemaFromCatalog(PDO $adminPdo, string $role, bool $isOwned, string $schema): array
    {
        $rows = [];
        $stmt = $adminPdo->prepare("SELECT pg_catalog.has_schema_privilege(?, ?, 'CREATE')");
        $stmt->execute([$role, $schema]);
        $canCreate = self::asBool($stmt->fetchColumn());
        $rows[] = ['role' => $role, 'schema' => $schema, 'operation' => 'ddl_create', 'state' => $canCreate ? '00000' : '42501'];

        if (!$isOwned) {
            $relStmt = $adminPdo->prepare(<<<'SQL'
                SELECT n.nspname || '.' || c.relname
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = ? AND c.relkind IN ('r', 'p')
                 ORDER BY c.relname COLLATE "C"
                SQL);
            $relStmt->execute([$schema]);
            $rels = $relStmt->fetchAll(PDO::FETCH_COLUMN);
            $privStmt = $adminPdo->prepare("SELECT pg_catalog.has_table_privilege(?, ?, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE')");
            foreach ($rels as $rel) {
                $privStmt->execute([$role, (string) $rel]);
                $hasPriv = self::asBool($privStmt->fetchColumn());
                $rows[] = ['role' => $role, 'schema' => $schema, 'operation' => 'cross_cell_dml:'.$rel, 'state' => $hasPriv ? '00000' : '42501'];
            }
        }

        return $rows;
    }

    private function assertTransactionAdvisoryLocksClean(PDO $rolePdo, string $role): void
    {
        $rolePdo->beginTransaction();
        try {
            $ok = $rolePdo->query('SELECT pg_catalog.pg_try_advisory_xact_lock(6051, pg_catalog.pg_backend_pid())')->fetchColumn();
            if (!in_array($ok, [true, 't', 1, '1'], true)) {
                throw new RuntimeException("Could not acquire transaction-only advisory lock for {$role}.");
            }
        } finally {
            $rolePdo->rollBack();
        }
    }

    private function probeSqlState(PDO $pdo, string $sql): string
    {
        $state = '00000';
        $pdo->beginTransaction();
        try {
            $pdo->exec($sql);
        } catch (PDOException $error) {
            $state = (string) ($error->errorInfo[0] ?? $error->getCode());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        return $state;
    }

    private function hasDbConnect(PDO $pdo, string $role): bool
    {
        $stmt = $pdo->prepare("SELECT pg_catalog.has_database_privilege(?, pg_catalog.current_database(), 'CONNECT')");
        $stmt->execute([$role]);

        return in_array($stmt->fetchColumn(), [true, 't', 1, '1'], true);
    }

    private function publicHasDbConnect(PDO $pdo): bool
    {
        $val = $pdo->query(<<<'SQL'
            SELECT EXISTS (
                SELECT 1
                  FROM pg_catalog.pg_database d
                  CROSS JOIN LATERAL pg_catalog.aclexplode(coalesce(d.datacl, pg_catalog.acldefault('d', d.datdba))) a
                 WHERE d.datname = pg_catalog.current_database()
                   AND a.grantee = 0
                   AND a.privilege_type IN ('CONNECT', 'TEMPORARY')
            )
            SQL)->fetchColumn();

        return in_array($val, [true, 't', 1, '1'], true);
    }

    private function schemaExists(PDO $pdo, string $schema): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = ?');
        $stmt->execute([$schema]);

        return $stmt->fetchColumn() !== false;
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

    private static function asBool(mixed $value): bool
    {
        return in_array($value, [true, 't', 1, '1'], true);
    }
}
