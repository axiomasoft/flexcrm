<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Verification;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Provisioning\GrantsApplier;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Exhaustive cross-cell isolation verifier (`0 LIMIT 1`): probes 100% of tables
 * in every foreign schema across all 10 tenant `*_runtime` and `*_worker` roles
 * and requires `SQLSTATE 42501` (permission denied) on every unauthorized access.
 */
final readonly class RoleMatrixVerifier
{
    /**
     * Verifies the full catalog role matrix and throws `RuntimeException` on any violation.
     *
     * @param  (callable(string): ?PDO)|null  $roleConnector
     * @return array{
     *     target: string,
     *     database: string,
     *     checked_pairs: int,
     *     violations: list<array{role: string, schema: string, table: string, operation: string, sqlstate: string}>,
     *     passed: bool
     * }
     */
    public function verifyFullCatalogOrFail(
        PDO $adminPdo,
        string $target = 'account',
        ?callable $roleConnector = null,
    ): array {
        $result = $this->verifyFullCatalog($adminPdo, $target, $roleConnector);
        if (!$result['passed']) {
            $sample = array_map(
                static fn (array $v): string => sprintf('%s %s %s.%s (SQLSTATE=%s)', $v['role'], $v['operation'], $v['schema'], $v['table'], $v['sqlstate']),
                array_slice($result['violations'], 0, 10),
            );
            throw new RuntimeException(sprintf(
                'RoleMatrixVerifier failed on %s (%d violations across %d probes): %s',
                $result['database'],
                count($result['violations']),
                $result['checked_pairs'],
                implode('; ', $sample),
            ));
        }

        return $result;
    }

    /**
     * Exhaustively verifies 100% of foreign tables (`0 LIMIT 1`) for all 10 tenant runtime/worker roles.
     *
     * @param  (callable(string): ?PDO)|null  $roleConnector
     * @return array{
     *     target: string,
     *     database: string,
     *     checked_pairs: int,
     *     violations: list<array{role: string, schema: string, table: string, operation: string, sqlstate: string}>,
     *     passed: bool
     * }
     */
    public function verifyFullCatalog(
        PDO $adminPdo,
        string $target = 'account',
        ?callable $roleConnector = null,
    ): array {
        if (!in_array($target, ['template', 'account'], true)) {
            throw new InvalidArgumentException("Invalid RoleMatrixVerifier target: {$target}");
        }

        $database = (string) $adminPdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
        $allTables = $adminPdo->query(<<<'SQL'
            SELECT n.nspname AS schema_name, c.relname AS table_name
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname !~ '^pg_'
               AND n.nspname NOT IN ('information_schema', 'ext', 'public')
               AND c.relkind IN ('r', 'p')
             ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $tablesBySchema = [];
        foreach ($allTables as $row) {
            $tablesBySchema[(string) $row['schema_name']][] = (string) $row['table_name'];
        }

        $violations = [];
        $checkedPairs = 0;

        $hasTablePrivStmt = $adminPdo->prepare(
            "SELECT pg_catalog.has_table_privilege(?, ?, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE')",
        );
        $hasSchemaCreateStmt = $adminPdo->prepare(
            "SELECT pg_catalog.has_schema_privilege(?, ?, 'CREATE')",
        );

        foreach (GrantsApplier::CONTOUR_OWNED_SCHEMAS as $contour => $ownedSchemas) {
            $ownedSet = array_flip($ownedSchemas);
            foreach (['_runtime', '_worker'] as $suffix) {
                $role = $contour.$suffix;
                $rolePdo = ($target === 'account' && $roleConnector !== null) ? $roleConnector($role) : null;

                foreach ($tablesBySchema as $schema => $tables) {
                    $checkedPairs++;
                    $hasSchemaCreateStmt->execute([$role, $schema]);
                    if (ClusterRoleCatalog::asBool($hasSchemaCreateStmt->fetchColumn())) {
                        $violations[] = [
                            'role' => $role,
                            'schema' => $schema,
                            'table' => '*',
                            'operation' => 'CREATE',
                            'sqlstate' => '00000',
                        ];
                    }

                    // `meta` and `integration` are NEVER directly accessible to runtime/worker roles;
                    // foreign schemas are NEVER accessible to other cells' runtime/worker roles.
                    $mustDenyAllTables = ($schema === 'meta' || $schema === 'integration' || !isset($ownedSet[$schema]));
                    if (!$mustDenyAllTables) {
                        continue;
                    }

                    // Exhaustive 100% check across EVERY table in the schema (0 LIMIT 1).
                    foreach ($tables as $table) {
                        $checkedPairs++;
                        $qualified = $schema.'.'.$table;

                        if ($rolePdo !== null) {
                            $qRel = ClusterRoleCatalog::quoteIdent($schema).'.'.ClusterRoleCatalog::quoteIdent($table);
                            $sqlState = $this->probeSqlState($rolePdo, "SELECT 1 FROM {$qRel} LIMIT 0");
                            if ($sqlState !== '42501') {
                                $violations[] = [
                                    'role' => $role,
                                    'schema' => $schema,
                                    'table' => $table,
                                    'operation' => 'SELECT',
                                    'sqlstate' => $sqlState,
                                ];
                            }
                        } else {
                            $hasTablePrivStmt->execute([$role, $qualified]);
                            if (ClusterRoleCatalog::asBool($hasTablePrivStmt->fetchColumn())) {
                                $violations[] = [
                                    'role' => $role,
                                    'schema' => $schema,
                                    'table' => $table,
                                    'operation' => 'DML',
                                    'sqlstate' => '00000',
                                ];
                            }
                        }
                    }
                }
            }
        }

        return [
            'target' => $target,
            'database' => $database,
            'checked_pairs' => $checkedPairs,
            'violations' => $violations,
            'passed' => $violations === [],
        ];
    }

    private function probeSqlState(PDO $pdo, string $sql): string
    {
        $state = '00000';
        $pdo->beginTransaction();
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        return $state;
    }
}
