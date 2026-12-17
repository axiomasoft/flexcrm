-- Пример привилегированного шага Central Provisioning для проверенного tenant-маркера.
-- Вызывается до допуска нового рантайма и отдельно от подключения cell migrator.
BEGIN;
SET LOCAL ROLE cp_owner;
SET LOCAL search_path = pg_catalog, pg_temp;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '10s';

DO $binding_guard$
BEGIN
    IF current_database() !~ '^[a-z0-9_]+_test$'
        OR current_setting('server_version_num')::integer / 10000 <> 19
        OR NOT EXISTS (
            SELECT FROM pg_class c
            WHERE c.oid = 'public.tenant_binding'::regclass
                AND c.relowner = 'cp_owner'::regrole AND c.relrowsecurity
        ) OR NOT EXISTS (
            SELECT FROM public.tenant_binding
            WHERE singleton AND protocol='tenant.binding/1' AND owner_id='tenant-postgres'
        ) THEN
        RAISE EXCEPTION 'Ожидается PostgreSQL 19, база *_test и штатный tenant marker под cp_owner';
    END IF;
    IF NOT pg_try_advisory_xact_lock(6051, 23) THEN
        RAISE EXCEPTION 'Занята блокировка tenant migration' USING ERRCODE='55P03';
    END IF;
END
$binding_guard$;

GRANT SELECT (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation)
    ON public.tenant_binding TO crm_core_owner;
GRANT SELECT (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation)
    ON public.tenant_binding TO feed_owner;

DROP POLICY IF EXISTS crm_operation_intent_binding ON public.tenant_binding;
CREATE POLICY crm_operation_intent_binding ON public.tenant_binding
    FOR SELECT TO crm_core_owner USING (singleton);
DROP POLICY IF EXISTS feed_publication_binding ON public.tenant_binding;
CREATE POLICY feed_publication_binding ON public.tenant_binding
    FOR SELECT TO feed_owner USING (singleton);
COMMIT;
