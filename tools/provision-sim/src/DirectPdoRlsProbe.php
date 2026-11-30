<?php

declare(strict_types=1);

namespace FlexCrm\Tools\ProvisionSim;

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
        if ($username === '' || $username === 'postgres') {
            throw new RuntimeException('DirectPdoRlsProbe requires an explicit non-default PostgreSQL role.');
        }

        return new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, (string) $port, $database, $sslmode),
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
        foreach (['FLEXCRM_ROLE_PASSWORD_'.$upper, 'FLEXCRM_PG_'.$upper.'_PASSWORD', 'TEST_ROLE_PASSWORD_'.$upper] as $key) {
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
     * @param  array{host: string, port: int|string, sslmode: string, runtime_username: string, runtime_password: string, owner_username: string, owner_password: string}  $connectionSpec
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function probeDatabase(string $database, array $connectionSpec, array $context): array
    {
        $runtimePdo = self::openPdo($connectionSpec['host'], $connectionSpec['port'], $database, $connectionSpec['runtime_username'], $connectionSpec['runtime_password'], $connectionSpec['sslmode']);
        $ownerPdo = self::openPdo($connectionSpec['host'], $connectionSpec['port'], $database, $connectionSpec['owner_username'], $connectionSpec['owner_password'], $connectionSpec['sslmode']);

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

        foreach (['crm_core_runtime' => $runtimePdo, 'crm_core_owner' => $ownerPdo] as $role => $pdo) {
            $empty = $this->assertEmptyGucsFailClosed($pdo, $role, $context['department_a_id'] ?? null);
            $failures = array_merge($failures, $empty['failures']);
            $leaks += $empty['leaks'];

            if (($context['company_a_id'] ?? null) !== null && ($context['company_b_id'] ?? null) !== null) {
                $cross = $this->assertCrossCompanyIsolation($pdo, $role, $context);
                $failures = array_merge($failures, $cross['failures']);
                $leaks += $cross['leaks'];
            }
        }

        $targetCompany = $context['company_b_id'] ?? ($context['company_a_id'] ?? null);
        $explain = $this->verifyInitPlanAndIndexScan($runtimePdo, (string) $context['account_id'], (string) $context['actor_id'], is_string($targetCompany) ? $targetCompany : null);
        $failures = array_merge($failures, $explain['failures']);

        return [
            'ok' => $leaks === 0 && $failures === [] && $explain['initplan_verified'] && $explain['subplan_count'] === 0,
            'rls_leaks' => $leaks,
            'initplan_verified' => $explain['initplan_verified'],
            'index_scan_verified' => $explain['index_scan_verified'],
            'subplan_count' => $explain['subplan_count'],
            'roles_probed' => ['crm_core_runtime', 'crm_core_owner'],
            'explain_summary' => $explain['summary'],
            'failures' => $failures,
        ];
    }

    /** @return array{leaks: int, failures: list<string>} */
    private function assertEmptyGucsFailClosed(PDO $pdo, string $role, mixed $probeDeptId): array
    {
        return $this->inRolledBackTx($pdo, function () use ($pdo, $role, $probeDeptId): array {
            $leaks = 0;
            $failures = [];
            $pdo->exec("
                SELECT pg_catalog.set_config('flexcrm.account_id', '', true),
                       pg_catalog.set_config('flexcrm.company_id', '', true),
                       pg_catalog.set_config('flexcrm.actor_id', '', true),
                       pg_catalog.set_config('flexcrm.active_role_id', '', true),
                       pg_catalog.set_config('flexcrm.company_mode', '', true),
                       pg_catalog.set_config('flexcrm.visible_company_ids', '', true)
            ");

            foreach (['org.org_departments', 'org.org_settings', 'org.org_company_members'] as $table) {
                $count = (int) $pdo->query("SELECT count(*) FROM {$table}")->fetchColumn();
                if ($count !== 0) {
                    $leaks += $count;
                    $failures[] = sprintf('%s: empty GUCs leaked %d rows from %s.', $role, $count, $table);
                }
            }

            if (is_string($probeDeptId) && $probeDeptId !== '') {
                $upd = $pdo->prepare('UPDATE org.org_departments SET name = ? WHERE id = ?');
                $upd->execute(['rls_probe_update', $probeDeptId]);
                $del = $pdo->prepare('DELETE FROM org.org_departments WHERE id = ?');
                $del->execute([$probeDeptId]);
                if ($upd->rowCount() + $del->rowCount() !== 0) {
                    ++$leaks;
                    $failures[] = sprintf('%s: empty GUCs allowed UPDATE/DELETE on org.org_departments.', $role);
                }
            }

            $blocked = $this->expectPrivilegeOrRlsRejection(
                $pdo,
                "INSERT INTO org.org_settings (id, scope_level, setting_key, value_json, is_sensitive)
                 VALUES ('0194f3a0-ffff-7000-8000-000000000991'::uuid, 'account', 'rls.probe.deny', '{}'::jsonb, false)",
                'sp_empty_insert',
            );
            if (!$blocked) {
                ++$leaks;
                $failures[] = sprintf('%s: INSERT into org.org_settings succeeded under empty GUCs.', $role);
            }

            return ['leaks' => $leaks, 'failures' => $failures];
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
            ")->execute([$context['account_id'], $companyB, $context['actor_id'], '{'.$companyB.'}']);

            foreach (['org.org_departments', 'org.org_settings'] as $table) {
                $stmt = $pdo->prepare("SELECT count(*) FROM {$table} WHERE company_id = ?");
                $stmt->execute([$companyA]);
                $count = (int) $stmt->fetchColumn();
                if ($count !== 0) {
                    $leaks += $count;
                    $failures[] = sprintf('%s: Company B read %d Company A rows from %s.', $role, $count, $table);
                }
            }

            $ownStmt = $pdo->prepare('SELECT count(*) FROM org.org_departments WHERE company_id = ?');
            $ownStmt->execute([$companyB]);
            if ((int) $ownStmt->fetchColumn() === 0) {
                $failures[] = sprintf('%s: Company B saw 0 of its own departments.', $role);
            }

            $blockedInsert = $this->expectPrivilegeOrRlsRejection(
                $pdo,
                "INSERT INTO org.org_settings (id, scope_level, company_id, setting_key, value_json, is_sensitive)
                 VALUES ('0194f3a0-ffff-7000-8000-000000000992'::uuid, 'company', ?, 'rls.probe.cross', '{}'::jsonb, false)",
                'sp_cross_insert',
                [$companyA],
            );
            $upd = $pdo->prepare('UPDATE org.org_departments SET name = ? WHERE company_id = ?');
            $upd->execute(['cross_hijack', $companyA]);
            $del = $pdo->prepare('DELETE FROM org.org_departments WHERE company_id = ?');
            $del->execute([$companyA]);

            if (!$blockedInsert || $upd->rowCount() + $del->rowCount() !== 0) {
                ++$leaks;
                $failures[] = sprintf('%s: cross-company write on Company A bypassed RLS.', $role);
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

            $filter = $companyId !== null
                ? 'WHERE company_id = '.$pdo->quote($companyId).' AND deleted_at IS NULL'
                : 'WHERE deleted_at IS NULL';
            $sql = "EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) SELECT id, company_id, name FROM org.org_departments {$filter}";

            $defaultStats = $this->inspectPlanTree(json_decode((string) $pdo->query($sql)->fetchColumn(), true, flags: JSON_THROW_ON_ERROR));
            $pdo->exec("SELECT pg_catalog.set_config('enable_seqscan', 'off', true)");
            $indexStats = $this->inspectPlanTree(json_decode((string) $pdo->query($sql)->fetchColumn(), true, flags: JSON_THROW_ON_ERROR));

            $initPlanVerified = $defaultStats['initplan_count'] > 0 && $indexStats['initplan_count'] > 0;
            $indexScanVerified = $indexStats['index_node_types'] !== [];
            $subPlanCount = $defaultStats['subplan_count'] + $indexStats['subplan_count'];

            if (!$initPlanVerified) {
                $failures[] = 'EXPLAIN plan did not hoist RLS GUC checks into an InitPlan node.';
            }
            if ($subPlanCount > 0) {
                $failures[] = sprintf('EXPLAIN plan contained %d per-row SubPlan node(s).', $subPlanCount);
            }
            if (!$indexScanVerified) {
                $failures[] = 'EXPLAIN plan did not select an Index Scan / Bitmap Index Scan under RLS.';
            }

            return [
                'initplan_verified' => $initPlanVerified,
                'index_scan_verified' => $indexScanVerified,
                'subplan_count' => $subPlanCount,
                'summary' => [
                    'default_node_types' => $defaultStats['node_types'],
                    'index_node_types' => $indexStats['index_node_types'],
                    'initplan_count' => $defaultStats['initplan_count'],
                ],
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

    /** @param list<mixed> $params */
    private function expectPrivilegeOrRlsRejection(PDO $pdo, string $sql, string $savepoint, array $params = []): bool
    {
        $pdo->exec('SAVEPOINT '.$savepoint);
        try {
            $pdo->prepare($sql)->execute($params);
            $pdo->exec('RELEASE SAVEPOINT '.$savepoint);

            return false;
        } catch (PDOException $e) {
            $pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);
            $pdo->exec('RELEASE SAVEPOINT '.$savepoint);

            return $e->getCode() === '42501';
        }
    }

    /**
     * @param  array<mixed>  $plan
     * @return array{initplan_count: int, subplan_count: int, node_types: list<string>, index_node_types: list<string>}
     */
    private function inspectPlanTree(array $plan): array
    {
        $initPlans = 0;
        $subPlans = 0;
        $nodeTypes = [];
        $indexTypes = [];

        $walk = static function (array $node) use (&$walk, &$initPlans, &$subPlans, &$nodeTypes, &$indexTypes): void {
            $rel = $node['Parent Relationship'] ?? null;
            if ($rel === 'InitPlan') {
                ++$initPlans;
            } elseif ($rel === 'SubPlan') {
                ++$subPlans;
            }
            $type = $node['Node Type'] ?? null;
            if (is_string($type)) {
                $nodeTypes[] = $type;
                if (in_array($type, ['Index Scan', 'Index Only Scan', 'Bitmap Index Scan'], true)) {
                    $indexTypes[] = $type;
                }
            }
            foreach ($node['Plans'] ?? [] as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };

        $rootPlan = $plan[0]['Plan'] ?? $plan;
        if (is_array($rootPlan)) {
            $walk($rootPlan);
        }

        return [
            'initplan_count' => $initPlans,
            'subplan_count' => $subPlans,
            'node_types' => array_values(array_unique($nodeTypes)),
            'index_node_types' => array_values(array_unique($indexTypes)),
        ];
    }
}
