-- F4.2: в зарегистрированном cal.reminder.fire маршрутизировать по entity_type.
-- Wakeup содержит только owner_id и версию сигнала, без закрытого содержимого.
SET LOCAL ROLE crm_core_owner;
CREATE POLICY personal_reminder_lease_owner_read ON tasks.wakeups FOR SELECT TO crm_core_owner USING (
    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
    AND wakeup_type = 'cal.reminder.fire' AND entity_type = 'cal.personal_reminder'
);
CREATE POLICY personal_reminder_lease_owner_lock ON tasks.wakeups FOR UPDATE TO crm_core_owner USING (
    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
    AND wakeup_type = 'cal.reminder.fire' AND entity_type = 'cal.personal_reminder'
) WITH CHECK (false);

CREATE FUNCTION tasks.lock_personal_reminder_wakeup_v1(
    p_company uuid, p_id uuid, p_reminder uuid, p_owner uuid, p_version bigint, p_lease_owner text, p_lease_token bigint
) RETURNS boolean LANGUAGE sql VOLATILE SECURITY INVOKER
SET search_path = pg_catalog, tasks, pg_temp
BEGIN ATOMIC
    SELECT EXISTS (SELECT FROM tasks.wakeups w WHERE w.company_id = p_company AND w.id = p_id
        AND w.wakeup_type = 'cal.reminder.fire' AND w.entity_type = 'cal.personal_reminder'
        AND w.entity_id = p_reminder AND w.status = 'leased' AND w.lease_owner = p_lease_owner
        AND w.lease_token = p_lease_token AND w.lease_expires_at > clock_timestamp()
        AND w.payload_json @> jsonb_build_object('owner_id', p_owner, 'version', p_version)
        FOR NO KEY UPDATE NOWAIT);
END;
REVOKE ALL ON FUNCTION tasks.lock_personal_reminder_wakeup_v1(uuid,uuid,uuid,uuid,bigint,text,bigint) FROM PUBLIC;

CREATE POLICY fire_personal_reminder_owner_read ON calendar.personal_reminders FOR SELECT TO crm_core_owner USING (
    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
);
CREATE POLICY fire_personal_reminder_owner_update ON calendar.personal_reminders FOR UPDATE TO crm_core_owner USING (
    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND state = 'scheduled'
) WITH CHECK (
    company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) AND state = 'fired'
);
CREATE FUNCTION calendar.fire_personal_reminder_v1(
    p_company uuid, p_reminder uuid, p_owner uuid, p_version bigint,
    p_wakeup uuid, p_lease_owner text, p_lease_token bigint
) RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER
SET search_path = pg_catalog, calendar, pg_temp
AS $fire$
DECLARE
    cid uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
    aid uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
BEGIN
    IF SESSION_USER <> 'crm_core_worker' OR cid IS NULL OR aid IS NULL OR p_company IS DISTINCT FROM cid
        OR cid <> ALL(COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))
        OR NOT EXISTS (SELECT FROM public.tenant_binding b WHERE b.singleton AND b.protocol='tenant.binding/1'
            AND b.owner_id='tenant-postgres' AND b.resource_ref = 'account:'||aid::text) THEN
        RAISE EXCEPTION 'tenant_scope_mismatch' USING ERRCODE = '42501';
    END IF;
    IF NOT tasks.lock_personal_reminder_wakeup_v1(p_company,p_wakeup,p_reminder,p_owner,p_version,p_lease_owner,p_lease_token) THEN
        RETURN false;
    END IF;
    WITH candidate AS (
        SELECT r.id FROM calendar.personal_reminders r WHERE r.company_id=p_company AND r.id=p_reminder
            AND r.owner_id=p_owner AND r.version=p_version AND r.wakeup_id=p_wakeup
            AND r.state='scheduled' AND r.fire_at <= clock_timestamp()
        FOR NO KEY UPDATE NOWAIT
    )
    UPDATE calendar.personal_reminders r SET state='fired', fired_at=clock_timestamp(), version=r.version+1, updated_at=clock_timestamp()
    FROM candidate c WHERE r.company_id=p_company AND r.id=c.id;
    RETURN FOUND;
END
$fire$;
REVOKE ALL ON FUNCTION calendar.fire_personal_reminder_v1(uuid,uuid,uuid,bigint,uuid,text,bigint) FROM PUBLIC, crm_core_runtime;
GRANT EXECUTE ON FUNCTION calendar.fire_personal_reminder_v1(uuid,uuid,uuid,bigint,uuid,text,bigint) TO crm_core_worker;
RESET ROLE;
