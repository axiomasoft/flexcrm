<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use PDO;
use RuntimeException;

/**
 * Computes deterministic PostgreSQL 19 catalog fingerprints:
 * 1. `calculateHex()` / `calculateBinary()`: 7-surface structural & behavioral `schema_digest`
 *    (relations, columns, constraints, policies, indexes, functions, triggers).
 * 2. `calculateTenantPostgresCatalogHash()`: canonical `tenant-postgres` `SchemaCatalogueSerializer`
 *    v1 SHA-256 hash stored in `provisioning.tenant_pg_templates.schema_hash`.
 */
final class SchemaDigestCalculator
{
    private const string DIGEST_SQL = <<<'SQL'
        WITH ns AS (
            SELECT oid, nspname
              FROM pg_catalog.pg_namespace
             WHERE nspname !~ '^pg_' AND nspname NOT IN ('information_schema', 'ext')
        ), rel AS (
            SELECT c.*, nspname
              FROM pg_catalog.pg_class c
              JOIN ns ON ns.oid = c.relnamespace
             WHERE c.relkind IN ('r', 'p', 'v', 'm', 'S', 'f')
        ), surfaces AS (
            SELECT pg_catalog.jsonb_build_array(
                'relation', nspname, relname, relkind, pg_catalog.pg_get_userbyid(relowner),
                relrowsecurity, relforcerowsecurity, reloptions,
                pg_catalog.pg_get_expr(relpartbound, oid),
                CASE WHEN relkind = 'v' THEN pg_catalog.pg_get_viewdef(oid) END
            ) AS line
              FROM rel
            UNION ALL
            SELECT pg_catalog.jsonb_build_array(
                'attribute', nspname, relname, a.attnum, a.attname,
                pg_catalog.format_type(a.atttypid, a.atttypmod),
                a.attnotnull, a.attgenerated, pg_catalog.pg_get_expr(d.adbin, d.adrelid)
            )
              FROM rel
              JOIN pg_catalog.pg_attribute a ON a.attrelid = rel.oid
              LEFT JOIN pg_catalog.pg_attrdef d ON d.adrelid = rel.oid AND d.adnum = a.attnum
             WHERE a.attnum > 0 AND NOT a.attisdropped
            UNION ALL
            SELECT pg_catalog.jsonb_build_array(
                'constraint', nspname, relname, c.conname, c.contype, pg_catalog.pg_get_constraintdef(c.oid)
            )
              FROM rel
              JOIN pg_catalog.pg_constraint c ON c.conrelid = rel.oid
            UNION ALL
            SELECT pg_catalog.jsonb_build_array(
                'policy', schemaname, tablename, policyname, permissive, cmd, roles, qual, with_check
            )
              FROM pg_catalog.pg_policies
              JOIN ns ON nspname = schemaname
            UNION ALL
            SELECT pg_catalog.jsonb_build_array(
                'index', nspname, relname, pg_catalog.pg_get_indexdef(i.indexrelid)
            )
              FROM rel
              JOIN pg_catalog.pg_index i ON i.indrelid = rel.oid
            UNION ALL
            SELECT pg_catalog.jsonb_build_array(
                'function', nspname, p.proname, pg_catalog.pg_get_functiondef(p.oid), p.proconfig, p.prosecdef
            )
              FROM ns
              JOIN pg_catalog.pg_proc p ON p.pronamespace = ns.oid
             WHERE p.prokind IN ('f', 'p', 'w')
            UNION ALL
            SELECT pg_catalog.jsonb_build_array(
                'trigger', nspname, relname, pg_catalog.pg_get_triggerdef(t.oid)
            )
              FROM rel
              JOIN pg_catalog.pg_trigger t ON t.tgrelid = rel.oid
             WHERE NOT t.tgisinternal
        )
        SELECT pg_catalog.encode(
            pg_catalog.sha256(
                pg_catalog.convert_to(
                    COALESCE(
                        pg_catalog.string_agg(line::text, E'\n' ORDER BY line::text COLLATE "C"),
                        ''
                    ),
                    'UTF8'
                )
            ),
            'hex'
        ) AS schema_digest
          FROM surfaces
        SQL;

    public function calculateHex(PDO $pdo): string
    {
        $statement = $pdo->query(self::DIGEST_SQL);
        $digest = $statement === false ? false : $statement->fetchColumn();
        if (!is_string($digest) || preg_match('/\A[a-f0-9]{64}\z/', $digest) !== 1) {
            throw new RuntimeException('Failed to compute deterministic PostgreSQL schema_digest.');
        }

        return $digest;
    }

    public function calculateBinary(PDO $pdo): string
    {
        $raw = hex2bin($this->calculateHex($pdo));
        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException('Failed to decode schema_digest bytes.');
        }

        return $raw;
    }

    /**
     * Produces the exact canonical `format_version = 1` SHA-256 hash expected by
     * `Tenant\Postgres\Internal\Database\TemplateIntegrityVerifier`.
     */
    public function calculateTenantPostgresCatalogHash(PDO $pdo): string
    {
        return hash('sha256', $this->encodeSortedJson($this->tenantPostgresCatalogue($pdo)));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function encodeSortedJson(array $payload): string
    {
        return json_encode(
            $this->sortRecursively($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantPostgresCatalogue(PDO $pdo): array
    {
        $relations = $pdo->query(<<<'SQL'
            SELECT n.nspname AS schema_name, c.relname AS table_name,
                   c.relpersistence AS persistence, c.relreplident AS replica_identity
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relkind = 'r'
               AND n.nspname NOT IN ('pg_catalog', 'information_schema')
               AND n.nspname NOT LIKE 'pg_toast%'
             ORDER BY n.nspname COLLATE "C", c.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        $columnsByRelation = $this->rowsByRelation($pdo->query(<<<'SQL'
            WITH rel AS (
                SELECT c.oid, n.nspname AS schema_name, c.relname AS table_name
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relkind = 'r'
                   AND n.nspname NOT IN ('pg_catalog', 'information_schema')
                   AND n.nspname NOT LIKE 'pg_toast%'
            )
            SELECT rel.schema_name, rel.table_name,
                   a.attname AS name, a.attnum AS ordinal, pg_catalog.format_type(a.atttypid, a.atttypmod) AS type_name,
                   NOT a.attnotnull AS nullable, pg_catalog.pg_get_expr(d.adbin, d.adrelid, false) AS default_expression,
                   a.attidentity AS identity_kind, a.attgenerated AS generated_kind,
                   CASE WHEN coll.oid IS NULL THEN NULL ELSE coll.collnamespace::regnamespace::text || '.' || coll.collname END AS collation_name
              FROM rel
              JOIN pg_catalog.pg_attribute a ON a.attrelid = rel.oid AND a.attnum > 0 AND NOT a.attisdropped
              LEFT JOIN pg_catalog.pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
              LEFT JOIN pg_catalog.pg_collation coll ON coll.oid = a.attcollation AND a.attcollation <> 0
             ORDER BY rel.schema_name COLLATE "C", rel.table_name COLLATE "C", a.attnum
            SQL)->fetchAll(PDO::FETCH_ASSOC));
        $constraintsByRelation = $this->rowsByRelation($pdo->query(<<<'SQL'
            WITH rel AS (
                SELECT c.oid, n.nspname AS schema_name, c.relname AS table_name
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relkind = 'r'
                   AND n.nspname NOT IN ('pg_catalog', 'information_schema')
                   AND n.nspname NOT LIKE 'pg_toast%'
            )
            SELECT rel.schema_name, rel.table_name,
                   con.conname AS name, con.contype AS type, pg_catalog.pg_get_constraintdef(con.oid, false) AS definition,
                   con.convalidated AS validated, con.condeferrable AS deferrable, con.condeferred AS initially_deferred
              FROM rel
              JOIN pg_catalog.pg_constraint con ON con.conrelid = rel.oid
             ORDER BY rel.schema_name COLLATE "C", rel.table_name COLLATE "C", con.conname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC));
        $indexesByRelation = $this->rowsByRelation($pdo->query(<<<'SQL'
            WITH rel AS (
                SELECT c.oid, n.nspname AS schema_name, c.relname AS table_name
                  FROM pg_catalog.pg_class c
                  JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                 WHERE c.relkind = 'r'
                   AND n.nspname NOT IN ('pg_catalog', 'information_schema')
                   AND n.nspname NOT LIKE 'pg_toast%'
            )
            SELECT rel.schema_name, rel.table_name,
                   i.relname AS name, pg_catalog.pg_get_indexdef(i.oid, 0, false) AS definition,
                   idx.indisvalid AS valid, idx.indisready AS ready
              FROM rel
              JOIN pg_catalog.pg_index idx ON idx.indrelid = rel.oid
              JOIN pg_catalog.pg_class i ON i.oid = idx.indexrelid
             ORDER BY rel.schema_name COLLATE "C", rel.table_name COLLATE "C", i.relname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC));

        $schemas = [];
        foreach ($relations as $relation) {
            $schema = (string) $relation['schema_name'];
            $table = (string) $relation['table_name'];
            $key = $schema."\0".$table;
            $schemas[$schema]['name'] = $schema;
            $schemas[$schema]['tables'][] = [
                'name' => $table,
                'persistence' => (string) $relation['persistence'],
                'replica_identity' => (string) $relation['replica_identity'],
                'columns' => array_map(static fn (array $col): array => [
                    'name' => (string) $col['name'],
                    'ordinal' => (string) $col['ordinal'],
                    'type' => (string) $col['type_name'],
                    'nullable' => ClusterRoleCatalog::asBool($col['nullable']),
                    'default' => $col['default_expression'],
                    'identity' => (string) $col['identity_kind'],
                    'generated' => (string) $col['generated_kind'],
                    'collation' => $col['collation_name'],
                ], $columnsByRelation[$key] ?? []),
                'constraints' => array_map(static fn (array $con): array => [
                    'name' => (string) $con['name'],
                    'type' => (string) $con['type'],
                    'definition' => (string) $con['definition'],
                    'validated' => ClusterRoleCatalog::asBool($con['validated']),
                    'deferrable' => ClusterRoleCatalog::asBool($con['deferrable']),
                    'initially_deferred' => ClusterRoleCatalog::asBool($con['initially_deferred']),
                ], $constraintsByRelation[$key] ?? []),
                'indexes' => array_map(static fn (array $idx): array => [
                    'name' => (string) $idx['name'],
                    'definition' => (string) $idx['definition'],
                    'valid' => ClusterRoleCatalog::asBool($idx['valid']),
                    'ready' => ClusterRoleCatalog::asBool($idx['ready']),
                ], $indexesByRelation[$key] ?? []),
            ];
        }

        $extensions = array_map(static fn (array $ext): array => [
            'name' => (string) $ext['name'],
            'schema' => (string) $ext['schema_name'],
            'version' => (string) $ext['version'],
        ], $pdo->query(<<<'SQL'
            SELECT e.extname AS name, n.nspname AS schema_name, e.extversion AS version
              FROM pg_catalog.pg_extension e
              JOIN pg_catalog.pg_namespace n ON n.oid = e.extnamespace
             ORDER BY e.extname COLLATE "C"
            SQL)->fetchAll(PDO::FETCH_ASSOC));

        return [
            'format_version' => 1,
            'extensions' => $extensions,
            'schemas' => array_values($schemas),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    private function rowsByRelation(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['schema_name']."\0".$row['table_name']][] = $row;
        }

        return $grouped;
    }

    private function sortRecursively(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map($this->sortRecursively(...), $value);
        }
        ksort($value, SORT_STRING);

        return array_map($this->sortRecursively(...), $value);
    }
}
