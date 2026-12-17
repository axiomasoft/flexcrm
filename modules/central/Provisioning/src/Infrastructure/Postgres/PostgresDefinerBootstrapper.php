<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use PDO;
use RuntimeException;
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

                $this->reconcileLegacyRealtimeFunction($dbaPdo);
                $this->bindRealtimeReads($dbaPdo);
                $this->bindFeedAnnouncementReads($dbaPdo);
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

    /** The invoker views select unrelated columns the Feed definer must never receive. */
    private function bindFeedAnnouncementReads(PDO $pdo): void
    {
        $routine = $pdo->query(<<<'SQL'
            SELECT p.prosrc, l.lanname, p.prosecdef, p.provolatile
              FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_language l ON l.oid = p.prolang
             WHERE p.oid = to_regprocedure('feed.feed_announcement_audience_v1(uuid)')
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($routine)) {
            return;
        }

        $tables = [
            'org.org_users' => 'org.users',
            'org.org_company_members' => 'org.company_members',
            'org.org_department_members' => 'org.department_members',
            'org.org_departments' => 'org.departments',
        ];
        $original = strtr($routine['prosrc'], array_flip($tables));
        if ($routine['lanname'] !== 'plpgsql' || !$routine['prosecdef'] || $routine['provolatile'] !== 's'
            || !hash_equals('e68cb7521a2fed4ca534bd7254aed25680801508e9e33b9fa83db220ccd609f9', hash('sha256', $original))) {
            throw new RuntimeException('Unexpected Feed announcement audience function body.');
        }

        $find = $pdo->prepare(<<<'SQL'
            SELECT requested.name FROM (VALUES (?::text, 1), (?::text, 2)) requested(name, priority)
            JOIN pg_catalog.pg_class c ON c.oid = to_regclass(requested.name)
            WHERE c.relkind IN ('r','p') ORDER BY requested.priority LIMIT 1
            SQL);
        foreach ($tables as $old => $current) {
            $find->execute([$current, $old]);
            $physical = $find->fetchColumn();
            if ($physical !== $current && $physical !== $old) {
                throw new RuntimeException("Missing physical Feed audience relation {$current}.");
            }
            $tables[$old] = $physical;
        }
        $body = strtr($original, $tables);
        if ($body !== $routine['prosrc']) {
            $pdo->exec('CREATE OR REPLACE FUNCTION feed.feed_announcement_audience_v1(p_post uuid)
                RETURNS TABLE(user_id uuid) LANGUAGE plpgsql STABLE SECURITY DEFINER
                SET search_path = pg_catalog, feed, ext, pg_temp AS '.$pdo->quote($body));
        }
    }

    /** Bind only the signed-in actor and audience projections on the owning base tables. */
    private function bindRealtimeReads(PDO $pdo): void
    {
        $routine = $pdo->query(<<<'SQL'
            SELECT p.prosrc, l.lanname
              FROM pg_catalog.pg_proc p JOIN pg_catalog.pg_language l ON l.oid = p.prolang
             WHERE p.oid = to_regprocedure('notifications.can_subscribe_realtime_scope_v1(text,uuid)')
            SQL)->fetch(PDO::FETCH_ASSOC);
        if (!is_array($routine)) {
            return;
        }

        // Versions 51 and 53 kept the N−1 names as SELECT * invoker views.
        // Using those views inside this definer would require access to their entire projection.
        $relations = [
            'org.org_users' => ['org.users', 'id, status, seat_state, deleted_at'],
            'org.org_company_members' => ['org.company_members', 'user_id, deleted_at, company_id'],
            'org.org_department_members' => ['org.department_members', 'department_id, company_id, user_id'],
            'org.org_departments' => ['org.departments', 'id, company_id, deleted_at'],
            'notifications.ntf_group_members_ref' => ['notifications.group_members_ref', 'company_id, group_id, user_id, state'],
        ];
        $originalNames = [];
        foreach ($relations as $old => [$current]) {
            $originalNames[$current] = $old;
        }
        $original = strtr($routine['prosrc'], $originalNames);
        $published = [
            'sql' => '96683068690aebf3fec3f2a3fc52e7c56bf0788c96f08f0945c289ce13d63ab7',
            'plpgsql' => '0fdaf77127d9754aa88286bb8f8213179bff261206dc771599a5c6e210665685',
        ];
        $language = $routine['lanname'];
        if (!isset($published[$language]) || !hash_equals($published[$language], hash('sha256', $original))) {
            throw new RuntimeException('Unexpected Notifications audience function body.');
        }

        $pdo->exec('GRANT USAGE ON SCHEMA org, notifications TO org_tree_reader');
        $physical = [];
        $find = $pdo->prepare(<<<'SQL'
            SELECT requested.name FROM (VALUES (?::text, 1), (?::text, 2)) requested(name, priority)
            JOIN pg_catalog.pg_class c ON c.oid = to_regclass(requested.name)
            WHERE c.relkind IN ('r','p') ORDER BY requested.priority LIMIT 1
            SQL);
        foreach ($relations as $old => [$current, $columns]) {
            $find->execute([$current, $old]);
            $name = $find->fetchColumn();
            if ($name !== $current && $name !== $old) {
                throw new RuntimeException("Missing physical audience relation {$current}.");
            }
            $pdo->exec("GRANT SELECT ({$columns}) ON {$name} TO org_tree_reader");
            $physical[$old] = $name;
        }

        $body = strtr($original, $physical);
        if ($body !== $routine['prosrc']) {
            $pdo->exec("CREATE OR REPLACE FUNCTION notifications.can_subscribe_realtime_scope_v1(p_type text, p_resource uuid)
                RETURNS boolean LANGUAGE {$language} STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS ".$pdo->quote($body));
        }
    }

    /** Earlier Messenger journals installed the approved audience function in Audit under the DBA. */
    private function reconcileLegacyRealtimeFunction(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            DO $upgrade$
            DECLARE
                legacy oid := to_regprocedure('audit.can_subscribe_realtime_scope_v1(text,uuid)');
                canonical oid := to_regprocedure('notifications.can_subscribe_realtime_scope_v1(text,uuid)');
                old_body_sha constant text := '96683068690aebf3fec3f2a3fc52e7c56bf0788c96f08f0945c289ce13d63ab7';
                wrapper constant text := 'SELECT notifications.can_subscribe_realtime_scope_v1(p_type, p_resource)';
            BEGIN
                IF legacy IS NULL THEN RETURN; END IF;
                IF canonical IS NOT NULL AND EXISTS (
                    SELECT FROM pg_catalog.pg_proc WHERE oid = legacy AND NOT prosecdef AND prosrc = wrapper
                ) THEN RETURN; END IF;
                IF NOT EXISTS (
                    SELECT FROM pg_catalog.pg_proc p WHERE p.oid = legacy AND p.prosecdef
                     AND p.proowner = 'org_tree_reader'::regrole AND p.prorettype = 'boolean'::regtype
                     AND pg_catalog.encode(pg_catalog.sha256(pg_catalog.convert_to(p.prosrc, 'UTF8')), 'hex') = old_body_sha
                     AND NOT EXISTS (
                        SELECT FROM pg_catalog.aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a
                         WHERE a.grantee NOT IN ('org_tree_reader'::regrole, 'messenger_runtime'::regrole)
                     )
                ) THEN
                    RAISE EXCEPTION 'Unrecognized legacy Realtime function or ACL' USING ERRCODE = '55000';
                END IF;
                IF canonical IS NULL THEN
                    ALTER FUNCTION audit.can_subscribe_realtime_scope_v1(text,uuid) SET SCHEMA notifications;
                ELSIF NOT EXISTS (
                    SELECT FROM pg_catalog.pg_proc WHERE oid = canonical AND prosecdef AND prorettype = 'boolean'::regtype
                     AND proowner IN ('org_tree_reader'::regrole, 'messenger_owner'::regrole)
                ) THEN
                    RAISE EXCEPTION 'Conflicting Notifications audience function' USING ERRCODE = '55000';
                END IF;
                EXECUTE format('CREATE OR REPLACE FUNCTION audit.can_subscribe_realtime_scope_v1(p_type text, p_resource uuid)
                    RETURNS boolean LANGUAGE sql STABLE SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS %L', wrapper);
                ALTER FUNCTION audit.can_subscribe_realtime_scope_v1(text,uuid) OWNER TO org_tree_reader;
                REVOKE ALL ON FUNCTION audit.can_subscribe_realtime_scope_v1(text,uuid) FROM PUBLIC;
                GRANT EXECUTE ON FUNCTION audit.can_subscribe_realtime_scope_v1(text,uuid) TO messenger_runtime;
            END $upgrade$;
            SQL);
    }

}
