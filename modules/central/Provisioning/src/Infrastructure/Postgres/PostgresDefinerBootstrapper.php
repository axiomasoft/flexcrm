<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use PDO;
use Throwable;

final class PostgresDefinerBootstrapper
{
    /**
     * @param  array<string, string>  $ownerOverrides
     * @param  array<string, list<string>>  $executeGrants
     * @param  list<string>  $preInstallSqlStatements
     * @param  list<string>  $definerGrantSchemas
     */
    public function bootstrap(
        PDO $dbaPdo,
        array $ownerOverrides = [],
        array $executeGrants = [],
        array $preInstallSqlStatements = [],
        array $definerGrantSchemas = ['org', 'access', 'tasks', 'files', 'messenger', 'notifications', 'feed', 'office_ops'],
    ): void {
        PostgresRoleProvisioner::assertDbaSession($dbaPdo);

        foreach (ClusterRoleCatalog::DEFINER_POLICIES as $signature => [$owner, $callers]) {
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
                $schemaList = implode(', ', array_map(ClusterRoleCatalog::quoteIdent(...), $tempSchemas));
                $dbaPdo->exec("GRANT CREATE ON SCHEMA {$schemaList} TO org_tree_reader");
            }

            $failed = false;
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
                        $dbaPdo->exec("ALTER {$kind} {$signature} OWNER TO ".ClusterRoleCatalog::quoteIdent($targetOwner));
                    }

                    $dbaPdo->exec("REVOKE ALL ON {$kind} {$signature} FROM PUBLIC");

                    $callers = $executeGrants[$signature] ?? $executeGrants[$shortKey] ?? [];
                    if ($callers !== []) {
                        $quotedCallers = implode(', ', array_map(ClusterRoleCatalog::quoteIdent(...), $callers));
                        $dbaPdo->exec("GRANT EXECUTE ON {$kind} {$signature} TO {$quotedCallers}");
                    }
                }
                $dbaPdo->exec("SELECT pg_catalog.set_config('search_path', ".$dbaPdo->quote((string) $searchPath).", true)");
            } catch (Throwable $failure) {
                $failed = true;
                throw $failure;
            } finally {
                if ($tempSchemas !== []) {
                    try {
                        $schemaList = implode(', ', array_map(ClusterRoleCatalog::quoteIdent(...), $tempSchemas));
                        $dbaPdo->exec("REVOKE CREATE ON SCHEMA {$schemaList} FROM org_tree_reader");
                    } catch (Throwable $cleanupFailure) {
                        if (!$failed) {
                            throw $cleanupFailure;
                        }
                    }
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
}
