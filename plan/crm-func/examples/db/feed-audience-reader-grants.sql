-- Привилегированный этап Central Provisioning, отдельно от feed_migrator.
-- Штатное владение и ACL фиксирует ClusterRoleCatalog для новых шаблонов.
BEGIN;
SET LOCAL search_path=pg_catalog,pg_temp;
DO $audience$
DECLARE signature regprocedure;
    ddl text;
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$' OR current_setting('server_version_num')::integer/10000<>19 THEN
        RAISE EXCEPTION 'Проверка прав Feed ожидает PostgreSQL 19 *_test';
    END IF;
    FOREACH signature IN ARRAY ARRAY[
        'feed.can_read_feed_audience_v1(uuid,text,ext.ltree,uuid)'::regprocedure,
        'feed.feed_department_matches_v1(uuid,uuid,ext.ltree)'::regprocedure,
        'feed.feed_announcement_audience_v1(uuid)'::regprocedure
    ] LOOP
        SELECT pg_get_functiondef(p.oid) INTO STRICT ddl FROM pg_proc p
        WHERE p.oid=signature AND p.proowner='org_tree_reader'::regrole AND p.prosecdef;
        -- security_invoker views разворачивают исходный SELECT *, хотя предикаты
        -- используют только физические колонки, уже доступные org_tree_reader.
        ddl := replace(ddl,'org.org_department_members','org.department_members');
        ddl := replace(ddl,'org.org_departments','org.departments');
        ddl := replace(ddl,'org.org_company_members','org.company_members');
        ddl := replace(ddl,'org.org_users','org.users');
        EXECUTE ddl;
    END LOOP;
END
$audience$;
SET LOCAL ROLE org_tree_reader;
GRANT EXECUTE ON FUNCTION feed.feed_department_matches_v1(uuid,uuid,ext.ltree) TO feed_owner,feed_worker;
GRANT EXECUTE ON FUNCTION feed.feed_announcement_audience_v1(uuid) TO feed_worker;
COMMIT;
