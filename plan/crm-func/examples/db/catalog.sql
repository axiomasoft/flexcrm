\set ON_ERROR_STOP on
\pset tuples_only on
\pset format unaligned
BEGIN READ ONLY;
SET LOCAL search_path = pg_catalog;
DO $guard$
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19 THEN
        RAISE EXCEPTION 'Каталог ожидает PostgreSQL 19 и базу *_test';
    END IF;
END
$guard$;

WITH relations AS (
    SELECT c.oid, n.nspname AS schema, c.relname AS name, c.relkind AS kind,
        pg_get_userbyid(c.relowner) AS owner, c.relrowsecurity AS rls,
        c.relforcerowsecurity AS force_rls, c.reloptions AS options,
        c.relispartition AS is_partition, c.relacl::text AS acl
    FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
    WHERE n.nspname NOT LIKE 'pg_%' AND n.nspname <> 'information_schema'
      AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
)
SELECT jsonb_build_object(
    'kind', 'relation', 'schema', r.schema, 'name', r.name, 'relkind', r.kind,
    'owner', r.owner, 'rls', r.rls, 'force_rls', r.force_rls, 'options', r.options,
    'partition', r.is_partition, 'partition_key', pg_get_partkeydef(r.oid), 'acl', r.acl,
    'partition_parent', (SELECT inhparent::regclass::text FROM pg_inherits WHERE inhrelid = r.oid AND r.is_partition),
    'columns', COALESCE((SELECT jsonb_agg(jsonb_build_object(
        'name', a.attname, 'type', format_type(a.atttypid, a.atttypmod),
        'nullable', NOT a.attnotnull, 'default', pg_get_expr(d.adbin, d.adrelid),
        'identity', NULLIF(a.attidentity, ''), 'generated', NULLIF(a.attgenerated, ''),
        'collation', CASE WHEN a.attcollation <> 0 THEN a.attcollation::regcollation::text END,
        'acl', a.attacl::text
    ) ORDER BY a.attnum) FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
    WHERE a.attrelid = r.oid AND a.attnum > 0 AND NOT a.attisdropped), '[]'::jsonb),
    'constraints', COALESCE((SELECT jsonb_agg(jsonb_build_object(
        'name', c.conname, 'type', c.contype, 'definition', pg_get_constraintdef(c.oid),
        'validated', c.convalidated, 'enforced', c.conenforced, 'deferrable', c.condeferrable,
        'deferred', c.condeferred, 'target', CASE WHEN c.contype = 'f' THEN c.confrelid::regclass::text END
    ) ORDER BY c.conname, c.contype) FROM pg_constraint c WHERE c.conrelid = r.oid), '[]'::jsonb),
    'indexes', COALESCE((SELECT jsonb_agg(jsonb_build_object(
        'name', idx.relname, 'definition', pg_get_indexdef(i.indexrelid), 'unique', i.indisunique,
        'valid', i.indisvalid, 'ready', i.indisready
    ) ORDER BY idx.relname) FROM pg_index i JOIN pg_class idx ON idx.oid = i.indexrelid
    WHERE i.indrelid = r.oid), '[]'::jsonb),
    'policies', COALESCE((SELECT jsonb_agg(jsonb_build_object(
        'name', p.polname, 'command', p.polcmd, 'permissive', p.polpermissive,
        'roles', ARRAY(SELECT CASE WHEN x = 0 THEN 'public' ELSE pg_get_userbyid(x) END FROM unnest(p.polroles) x ORDER BY 1),
        'using', pg_get_expr(p.polqual, p.polrelid), 'with_check', pg_get_expr(p.polwithcheck, p.polrelid)
    ) ORDER BY p.polname) FROM pg_policy p WHERE p.polrelid = r.oid), '[]'::jsonb),
    'triggers', COALESCE((SELECT jsonb_agg(jsonb_build_object('name', t.tgname, 'enabled', t.tgenabled,
        'definition', pg_get_triggerdef(t.oid)) ORDER BY t.tgname) FROM pg_trigger t
    WHERE t.tgrelid = r.oid AND NOT t.tgisinternal), '[]'::jsonb),
    'view', CASE WHEN r.kind IN ('v', 'm') THEN pg_get_viewdef(r.oid) END,
    'view_dependencies', CASE WHEN r.kind IN ('v', 'm') THEN ARRAY(
        SELECT DISTINCT d.refobjid::regclass::text FROM pg_rewrite w JOIN pg_depend d ON d.objid = w.oid
        WHERE w.ev_class = r.oid AND d.classid = 'pg_rewrite'::regclass AND d.refclassid = 'pg_class'::regclass
          AND d.refobjid <> r.oid ORDER BY 1
    ) END
)::text
FROM relations r
ORDER BY r.schema, r.name;

SELECT to_regclass('meta.schema_migrations') IS NOT NULL AS has_tenant_journal,
       to_regclass('provisioning.schema_migrations') IS NOT NULL AS has_control_journal \gset
\if :has_tenant_journal
    SELECT jsonb_build_object('kind', 'tenant_migration', 'seq', seq, 'migration_id', migration_id,
        'cell', cell_id, 'phase', phase, 'ddl_phase', ddl_phase, 'role', executed_by_role,
        'checksum_sha256', trim(checksum_sha256))::text
    FROM meta.schema_migrations ORDER BY seq;
\endif
\if :has_control_journal
    SELECT jsonb_build_object('kind', 'control_migration', 'migration_id', migration)::text
    FROM provisioning.schema_migrations ORDER BY id;
\endif
COMMIT;
