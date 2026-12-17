-- Проверка старого и расширенного marker без чтения его значений.
BEGIN;
SET LOCAL search_path = pg_catalog, pg_temp;
SELECT set_config('flexcrm.audit_marker_grants', :'expected_grants', true) IS NOT NULL AS audit_ready \gset
DO $verify$
DECLARE
    expected_grants boolean := current_setting('flexcrm.audit_marker_grants')::boolean;
    actual_grants record;
    expected_read boolean;
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR NOT EXISTS (SELECT FROM pg_class WHERE oid = 'public.tenant_binding'::regclass
            AND relowner = 'cp_owner'::regrole AND relrowsecurity) THEN
        RAISE EXCEPTION 'Проверка прав ожидает штатный tenant marker в *_test';
    END IF;
    IF EXISTS (
        SELECT FROM (VALUES
            ('crm_core_migrator','cp_owner'),('crm_core_owner','cp_owner'),
            ('crm_core_runtime','cp_owner'),('crm_core_worker','cp_owner'),
            ('crm_core_runtime','crm_core_owner'),('crm_core_worker','crm_core_owner'),
            ('feed_migrator','cp_owner'),('feed_owner','cp_owner'),('feed_runtime','cp_owner'),('feed_worker','cp_owner'),
            ('feed_runtime','feed_owner'),('feed_worker','feed_owner'),
            ('office_files_migrator','cp_owner'),('office_files_owner','cp_owner'),
            ('office_files_runtime','cp_owner'),('office_files_worker','cp_owner'),
            ('office_files_runtime','office_files_owner'),('office_files_worker','office_files_owner')
        ) AS role_pairs(member_role,target_role)
        WHERE pg_has_role(member_role,target_role,'MEMBER')
            OR pg_has_role(member_role,target_role,'USAGE') OR pg_has_role(member_role,target_role,'SET')
    ) THEN
        RAISE EXCEPTION 'Обнаружено наследование или возможность переключения на привилегированную роль';
    END IF;
    FOR actual_grants IN
        SELECT r.role_name, a.attname
        FROM (VALUES ('crm_core_owner'), ('feed_owner')) AS r(role_name)
        CROSS JOIN pg_attribute a
        WHERE a.attrelid = 'public.tenant_binding'::regclass AND a.attnum > 0 AND NOT a.attisdropped
    LOOP
        expected_read := expected_grants AND actual_grants.attname IN ('singleton','protocol','owner_id','resource_ref','incarnation','recovery_generation');
        IF has_column_privilege(actual_grants.role_name, 'public.tenant_binding', actual_grants.attname, 'SELECT')
                IS DISTINCT FROM expected_read
            OR has_column_privilege(actual_grants.role_name, 'public.tenant_binding', actual_grants.attname, 'INSERT,UPDATE,REFERENCES')
            OR has_table_privilege(actual_grants.role_name, 'public.tenant_binding', 'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,TRIGGER') THEN
            RAISE EXCEPTION 'Неожиданное право marker для %/%', actual_grants.role_name, actual_grants.attname;
        END IF;
    END LOOP;
    IF (SELECT count(*) FROM pg_policy WHERE polrelid='public.tenant_binding'::regclass
        AND polname IN ('crm_operation_intent_binding','feed_publication_binding'))
        <> (CASE WHEN expected_grants THEN 2 ELSE 0 END) THEN
        RAISE EXCEPTION 'Неожиданный набор политик tenant marker';
    END IF;
    IF EXISTS (SELECT FROM pg_policy WHERE polrelid='public.tenant_binding'::regclass
        AND polname IN ('crm_operation_intent_binding','feed_publication_binding')
        AND (polcmd <> 'r' OR pg_get_expr(polqual,polrelid) <> 'singleton' OR polwithcheck IS NOT NULL
            OR polroles <> ARRAY[(CASE WHEN polname = 'crm_operation_intent_binding'
                THEN 'crm_core_owner'::regrole ELSE 'feed_owner'::regrole END)::oid])) THEN
        RAISE EXCEPTION 'Лишняя команда или роль в политике tenant marker';
    END IF;
END
$verify$;
SELECT c.relacl, c.relrowsecurity, c.relforcerowsecurity,
    (SELECT jsonb_agg(jsonb_build_array(p.polname,p.polcmd,p.polpermissive,p.polroles,
        pg_get_expr(p.polqual,p.polrelid),pg_get_expr(p.polwithcheck,p.polrelid)) ORDER BY p.polname)
    FROM pg_policy p WHERE p.polrelid=c.oid AND p.polname NOT IN ('crm_operation_intent_binding','feed_publication_binding')),
    (SELECT jsonb_agg(jsonb_build_array(a.attname,
        (SELECT jsonb_agg(jsonb_build_array(x.grantor,x.grantee,x.privilege_type,x.is_grantable)
            ORDER BY x.grantor,x.grantee,x.privilege_type)
        FROM aclexplode(a.attacl) x WHERE NOT (
            x.grantor='cp_owner'::regrole AND x.grantee IN ('crm_core_owner'::regrole,'feed_owner'::regrole)
            AND x.privilege_type='SELECT' AND NOT x.is_grantable))) ORDER BY a.attnum)
    FROM pg_attribute a WHERE a.attrelid=c.oid AND a.attnum>0 AND NOT a.attisdropped)
FROM pg_class c WHERE c.oid='public.tenant_binding'::regclass;
ROLLBACK;
