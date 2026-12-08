<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Testing\TestGuardConfig;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Raw-PDO RLS, InitPlan, and index-usage probe bypassing Laravel ORM/Tenancy hooks.
 *
 * Probes crm_core_runtime (NOBYPASSRLS) and crm_core_owner (FORCE ROW LEVEL SECURITY)
 * to confirm fail-closed empty GUC behavior, cross-company isolation, and InitPlan plans.
 */
final class DirectPdoRlsProbe
{
    public static function openPdo(
        string $host,
        int|string $port,
        string $database,
        string $username,
        string $password,
        string $sslmode = 'disable',
    ): PDO {
        if (!TestGuardConfig::validHost($host) || !ctype_digit((string) $port) || (int) $port < 1 || (int) $port > 65535
            || preg_match('/\A[a-z_][a-z0-9_]{0,62}\z/', $database) !== 1
            || !in_array($sslmode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)
            || $username === '' || $username === 'postgres') {
            throw new RuntimeException('DirectPdoRlsProbe requires an explicit non-default PostgreSQL role.');
        }

        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s;connect_timeout=5', $host, (string) $port, $database, $sslmode),
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
    }

    public static function resolveRolePassword(string $role, string $default = ''): string
    {
        $upper = strtoupper($role);
        foreach (['FLEXCRM_DB_PASSWORD_'.$upper, 'FLEXCRM_ROLE_PASSWORD_'.$upper, 'FLEXCRM_PG_'.$upper.'_PASSWORD', 'TEST_ROLE_PASSWORD_'.$upper] as $key) {
            $val = getenv($key);
            if ($val !== false) {
                return (string) $val;
            }
        }

        return $default;
    }

    public static function requireEnv(string $primary, ?string $fallback = null): string
    {
        foreach ([$primary, $fallback] as $name) {
            if ($name !== null && is_string($val = getenv($name)) && trim($val) !== '') {
                return trim($val);
            }
        }
        throw new RuntimeException(sprintf('Required environment variable "%s" is not set.', $primary));
    }

    public static function envOr(string $name, string $default): string
    {
        return is_string($val = getenv($name)) && trim($val) !== '' ? trim($val) : $default;
    }

    /**
     * @param  array{host: string, port: int|string, sslmode: string, runtime_username: string, runtime_password: string, migrator_username: string, migrator_password: string}  $connectionSpec
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function probeDatabase(string $database, array $connectionSpec, array $context): array
    {
        $runtimePdo = self::openPdo($connectionSpec['host'], $connectionSpec['port'], $database, $connectionSpec['runtime_username'], $connectionSpec['runtime_password'], $connectionSpec['sslmode']);
        $ownerPdo = self::openPdo($connectionSpec['host'], $connectionSpec['port'], $database, $connectionSpec['migrator_username'], $connectionSpec['migrator_password'], $connectionSpec['sslmode']);

        $ownerPdo->exec('SET ROLE crm_core_owner');
        try {
            return $this->probeConnections($runtimePdo, $ownerPdo, $context);
        } finally {
            $runtimePdo = null;
            $ownerPdo = null;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function probeConnections(PDO $runtimePdo, PDO $ownerPdo, array $context): array
    {
        $failures = [];
        $leaks = 0;
        $emptyOutcomes = [];

        foreach (['crm_core_runtime' => $runtimePdo, 'crm_core_owner' => $ownerPdo] as $role => $pdo) {
            $effective = $pdo->query('SELECT rolname, rolsuper, rolbypassrls FROM pg_catalog.pg_roles WHERE rolname = current_user')
                ->fetch(PDO::FETCH_ASSOC);
            if (($effective['rolname'] ?? null) !== $role || $effective['rolsuper'] !== false || $effective['rolbypassrls'] !== false) {
                throw new RuntimeException("Unexpected effective PostgreSQL role for the {$role} RLS probe.");
            }
            $empty = $this->assertEmptyGucsFailClosed($pdo, $role, $context);
            $failures = array_merge($failures, $empty['failures']);
            $leaks += $empty['leaks'];
            $emptyOutcomes[$role] = $empty['outcomes'];

            if (($context['company_a_id'] ?? null) !== null && ($context['company_b_id'] ?? null) !== null) {
                $cross = $this->assertCrossCompanyIsolation($pdo, $role, $context);
                $failures = array_merge($failures, $cross['failures']);
                $leaks += $cross['leaks'];
            }
        }

        $targetCompany = $context['company_a_id'];
        $explain = $this->verifyInitPlanAndIndexScan($runtimePdo, (string) $context['account_id'], (string) $context['actor_id'], is_string($targetCompany) ? $targetCompany : null);
        $failures = array_merge($failures, $explain['failures']);

        return [
            'ok' => $leaks === 0 && $failures === [] && $explain['initplan_verified'] && $explain['index_scan_verified'] && $explain['subplan_count'] === 0,
            'rls_leaks' => $leaks,
            'initplan_verified' => $explain['initplan_verified'],
            'index_scan_verified' => $explain['index_scan_verified'],
            'subplan_count' => $explain['subplan_count'],
            'roles_probed' => ['crm_core_runtime', 'crm_core_owner'],
            'empty_context_outcomes' => $emptyOutcomes,
            'explain_summary' => $explain['summary'],
            'failures' => $failures,
        ];
    }

    private function assertEmptyGucsFailClosed(PDO $pdo, string $role, array $context): array
    {
        return $this->inRolledBackTx($pdo, function () use ($pdo, $role, $context): array {
            $pdo->exec("
                SELECT pg_catalog.set_config('flexcrm.account_id', '', true),
                       pg_catalog.set_config('flexcrm.company_id', '', true),
                       pg_catalog.set_config('flexcrm.actor_id', '', true),
                       pg_catalog.set_config('flexcrm.active_role_id', '', true),
                       pg_catalog.set_config('flexcrm.company_mode', '', true),
                       pg_catalog.set_config('flexcrm.visible_company_ids', '', true)
            ");
            $company = $context['company_a_id'];
            $department = $context['department_a_id'];
            $actor = $context['actor_id'];
            $id = UuidV7::generate();
            $hex = str_replace('-', '', $id);
            $cases = [
                'org_users' => ['id', $actor, "(id, email, full_name) VALUES (?, ?, 'RLS probe')", [$id, 'probe+'.$hex.'@sim.flexcrm.test']],
                'org_companies' => ['id', $company, "(id, label, path, kind, name) VALUES (?, ?, ?::ext.ltree, 'legal_entity', 'RLS probe')", [$id, 'c_'.$hex, 'c_'.$hex]],
                'org_company_members' => ['company_id', $company, '(company_id, user_id) VALUES (?, ?)', [$company, $actor]],
                'org_departments' => ['id', $department, "(id, company_id, label, path, name) VALUES (?, ?, ?, ?::ext.ltree, 'RLS probe')", [$id, $company, 'd_'.$hex, 'd_'.$hex]],
                'org_dept_closure' => ['company_id', $company, '(company_id, ancestor_id, descendant_id, depth) VALUES (?, ?, ?, 0)', [$company, $department, $department]],
                'org_department_members' => ['company_id', $company, '(id, company_id, department_id, user_id) VALUES (?, ?, ?, ?)', [$id, $company, $department, $actor]],
                'org_department_member_event_sequences' => ['company_id', $company, '(company_id, user_id, last_seq) VALUES (?, ?, 1)', [$company, $actor]],
                'org_invitations' => ['company_id', $company, "(id, company_id, delivery_email, token_hash, intended_role_id, invited_by_user_id, expires_at)
                    VALUES (?, ?, 'invite@sim.flexcrm.test', pg_catalog.decode(?, 'hex'), ?, ?, pg_catalog.now() + interval '1 hour')",
                    [$id, $company, bin2hex(random_bytes(32)), $id, $actor]],
                'org_settings' => ['company_id', $company, "(id, scope_level, setting_key, value_json, is_sensitive) VALUES (?, 'account', 'rls.probe.deny', '{}'::jsonb, false)", [$id]],
            ];

            $leaks = 0;
            $failures = $outcomes = [];
            foreach ($cases as $table => [$column, $target, $insert, $params]) {
                $relation = 'org.'.$table;
                $updateColumn = match ($table) {
                    'org_users' => 'full_name',
                    'org_department_member_event_sequences' => 'last_seq',
                    default => $column,
                };
                $outcome = [
                    'select_rows' => (int) $pdo->query("SELECT count(*) FROM {$relation}")->fetchColumn(),
                    'insert' => $this->writeOutcome($pdo, "INSERT INTO {$relation} {$insert}", $params),
                    'update' => $this->writeOutcome($pdo, "UPDATE {$relation} SET {$updateColumn} = {$updateColumn} WHERE {$column} = ?", [$target]),
                    'delete' => $this->writeOutcome($pdo, "DELETE FROM {$relation} WHERE {$column} = ?", [$target]),
                ];
                $outcomes[$table] = $outcome;
                $leaks += $outcome['select_rows'];
                if ($outcome['select_rows'] !== 0) {
                    $failures[] = "{$role}: empty context exposed rows in {$relation}.";
                }
                foreach (['insert', 'update', 'delete'] as $operation) {
                    $result = $outcome[$operation];
                    // WITH CHECK rejects an attempted insert. USING hides existing rows from UPDATE and DELETE.
                    if ($result['sqlstate'] === '42501' || ($operation !== 'insert' && $result['sqlstate'] === null && $result['affected_rows'] === 0)) {
                        continue;
                    }

                    $leaks += $result['affected_rows'] ?? 0;
                    $failures[] = "{$role}: unexpected {$operation} outcome in {$relation}: ".json_encode($result, JSON_THROW_ON_ERROR);
                }
            }

            return ['leaks' => $leaks, 'failures' => $failures, 'outcomes' => $outcomes];
        });
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{leaks: int, failures: list<string>}
     */
    private function assertCrossCompanyIsolation(PDO $pdo, string $role, array $context): array
    {
        return $this->inRolledBackTx($pdo, function () use ($pdo, $role, $context): array {
            $leaks = 0;
            $failures = [];
            $companyA = (string) $context['company_a_id'];
            $companyB = (string) $context['company_b_id'];

            $pdo->prepare("
                SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_id', ?, true),
                       pg_catalog.set_config('flexcrm.actor_id', ?, true),
                       pg_catalog.set_config('flexcrm.active_role_id', '', true),
                       pg_catalog.set_config('flexcrm.company_mode', 'single', true),
                       pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)
            ")->execute([$context['account_id'], $companyA, $context['actor_id'], '{'.$companyA.'}']);

            foreach (['org.org_departments', 'org.org_department_members', 'org.org_settings'] as $table) {
                $stmt = $pdo->prepare("SELECT count(*) FROM {$table} WHERE company_id = ?");
                $stmt->execute([$companyB]);
                $count = (int) $stmt->fetchColumn();
                if ($count !== 0) {
                    $leaks += $count;
                    $failures[] = sprintf('%s: Company A read %d Company B rows from %s.', $role, $count, $table);
                }
            }

            $ownStmt = $pdo->prepare('SELECT count(*) FROM org.org_departments WHERE company_id = ?');
            $ownStmt->execute([$companyA]);
            if ((int) $ownStmt->fetchColumn() === 0 && $role === 'crm_core_runtime') {
                $failures[] = sprintf('%s: Company A saw 0 of its own departments.', $role);
            }

            $insert = $this->writeOutcome(
                $pdo,
                "INSERT INTO org.org_settings (id, scope_level, company_id, setting_key, value_json, is_sensitive)
                 VALUES (?, 'company', ?, 'rls.probe.cross', '{}'::jsonb, false)",
                [UuidV7::generate(), $companyB],
            );
            $update = $this->writeOutcome($pdo, "UPDATE org.org_departments SET name = 'RLS probe' WHERE company_id = ?", [$companyB]);
            $delete = $this->writeOutcome($pdo, 'DELETE FROM org.org_departments WHERE company_id = ?', [$companyB]);
            if ($insert['sqlstate'] !== '42501'
                || $update !== ['sqlstate' => null, 'affected_rows' => 0]
                || $delete !== ['sqlstate' => null, 'affected_rows' => 0]) {
                ++$leaks;
                $failures[] = sprintf('%s: unexpected cross-company write outcome for Company B.', $role);
            }

            return ['leaks' => $leaks, 'failures' => $failures];
        });
    }

    /** @return array{initplan_verified: bool, index_scan_verified: bool, subplan_count: int, summary: array<string, mixed>, failures: list<string>} */
    private function verifyInitPlanAndIndexScan(PDO $pdo, string $accountId, string $actorId, ?string $companyId): array
    {
        return $this->inRolledBackTx($pdo, function () use ($pdo, $accountId, $actorId, $companyId): array {
            $failures = [];
            $mode = $companyId === null ? 'holding_all' : 'single';
            $visible = $companyId === null ? '{}' : '{'.$companyId.'}';
            $pdo->prepare("
                SELECT pg_catalog.set_config('flexcrm.account_id', ?, true),
                       pg_catalog.set_config('flexcrm.company_id', ?, true),
                       pg_catalog.set_config('flexcrm.actor_id', ?, true),
                       pg_catalog.set_config('flexcrm.active_role_id', '', true),
                       pg_catalog.set_config('flexcrm.company_mode', ?, true),
                       pg_catalog.set_config('flexcrm.visible_company_ids', ?, true)
            ")->execute([$accountId, $companyId ?? '', $actorId, $mode, $visible]);

            $summary = [];
            $initPlanVerified = $indexScanVerified = true;
            $subPlanCount = 0;
            if ($companyId === null) {
                throw new RuntimeException('EXPLAIN requires a seeded company.');
            }

            $queries = [
                'org_departments' => ['SELECT id FROM org.org_departments WHERE company_id = ? AND deleted_at IS NULL ORDER BY parent_id LIMIT 1', [$companyId]],
                'org_department_members' => ['SELECT department_id FROM org.org_department_members WHERE company_id = ? AND user_id = ? ORDER BY department_id LIMIT 1', [$companyId, $actorId]],
            ];
            foreach ($queries as $relation => [$sql, $params]) {
                $statement = $pdo->prepare('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$sql);
                $statement->execute($params);
                $plan = json_decode((string) $statement->fetchColumn(), true, flags: JSON_THROW_ON_ERROR)[0];
                $stats = $this->inspectPlanTree($plan['Plan'], $relation);
                $summary[$relation] = $stats + ['execution_ms' => $plan['Execution Time']];
                $subPlanCount += $stats['subplan_count'];
                if ($stats['initplan_count'] === 0 || $stats['subplan_count'] > 0) {
                    $initPlanVerified = false;
                    $failures[] = "{$relation}: EXPLAIN did not use only InitPlans for policy subqueries.";
                }
                if (!$stats['target_index_cond'] || $stats['target_seq_scan']) {
                    $indexScanVerified = false;
                    $failures[] = "{$relation}: normal EXPLAIN plan lacked a target index condition on company_id.";
                }
                if ($plan['Execution Time'] >= 5.0) {
                    $failures[] = "{$relation}: execution took {$plan['Execution Time']} ms (expected under 5 ms).";
                }
            }

            return [
                'initplan_verified' => $initPlanVerified,
                'index_scan_verified' => $indexScanVerified,
                'subplan_count' => $subPlanCount,
                'summary' => $summary,
                'failures' => $failures,
            ];
        });
    }

    /** @template T @param callable(): T $callback @return T */
    private function inRolledBackTx(PDO $pdo, callable $callback): mixed
    {
        $pdo->beginTransaction();
        try {
            return $callback();
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /** @return array{sqlstate: ?string, affected_rows: ?int} */
    private function writeOutcome(PDO $pdo, string $sql, array $params): array
    {
        $pdo->exec('SAVEPOINT sim_rls_write');
        try {
            $statement = $pdo->prepare($sql);
            $statement->execute($params);

            return ['sqlstate' => null, 'affected_rows' => $statement->rowCount()];
        } catch (PDOException $failure) {
            return ['sqlstate' => (string) ($failure->errorInfo[0] ?? $failure->getCode()), 'affected_rows' => null];
        } finally {
            $pdo->exec('ROLLBACK TO SAVEPOINT sim_rls_write');
            $pdo->exec('RELEASE SAVEPOINT sim_rls_write');
        }
    }

    private function inspectPlanTree(array $plan, string $relation): array
    {
        $stats = ['initplan_count' => 0, 'subplan_count' => 0, 'target_index_cond' => false, 'target_seq_scan' => false];
        $walk = static function (array $node, bool $targetBitmap = false) use (&$walk, &$stats, $relation): void {
            $relationship = $node['Parent Relationship'] ?? null;
            $stats['initplan_count'] += (int) ($relationship === 'InitPlan');
            $stats['subplan_count'] += (int) ($relationship === 'SubPlan');
            $type = $node['Node Type'];
            $target = ($node['Relation Name'] ?? null) === $relation;
            if ($target && $type === 'Seq Scan') {
                $stats['target_seq_scan'] = true;
            }
            if ((($target && in_array($type, ['Index Scan', 'Index Only Scan'], true)) || ($targetBitmap && $type === 'Bitmap Index Scan'))
                && preg_match('/\bcompany_id\b/', $node['Index Cond'] ?? '') === 1) {
                $stats['target_index_cond'] = true;
            }

            foreach ($node['Plans'] ?? [] as $child) {
                $walk($child, ($targetBitmap || ($target && $type === 'Bitmap Heap Scan'))
                    && ($child['Parent Relationship'] ?? null) !== 'InitPlan'
                    && ($child['Parent Relationship'] ?? null) !== 'SubPlan');
            }
        };
        $walk($plan);

        return $stats;
    }
}
