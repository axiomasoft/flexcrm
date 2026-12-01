CREATE POLICY p_crm_deals_quota_reconcile ON crm.crm_deals FOR SELECT TO crm_core_owner
    USING (session_user = 'crm_core_worker' AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid));
CREATE POLICY p_crm_contacts_quota_reconcile ON crm.crm_contacts FOR SELECT TO crm_core_owner
    USING (session_user = 'crm_core_worker' AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid));
CREATE POLICY p_crm_pipelines_quota_reconcile ON crm.crm_pipelines FOR SELECT TO crm_core_owner
    USING (session_user = 'crm_core_worker' AND company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid));

CREATE FUNCTION crm.reconcile_entity_quotas(p_company uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, crm, pg_temp AS $$
DECLARE
    v_metric text;
    v_count numeric;
BEGIN
    IF session_user <> 'crm_core_worker' OR p_company IS NULL
        OR p_company IS DISTINCT FROM NULLIF(current_setting('flexcrm.company_id', true), '')::uuid
        OR NULLIF(current_setting('flexcrm.account_id', true), '')::uuid IS NULL
        OR NOT (p_company = ANY(COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], '{}'))) THEN
        RAISE EXCEPTION 'quota_company_scope_denied' USING ERRCODE = '42501';
    END IF;
    FOREACH v_metric IN ARRAY ARRAY['crm.contacts.active','crm.deals.active','crm.pipelines.active'] LOOP
        IF NOT pg_try_advisory_xact_lock(hashtextextended('quota:' || p_company::text || ':' || v_metric, 6051)) THEN
            RAISE EXCEPTION 'quota_reconciliation_busy' USING ERRCODE = '55P03';
        END IF;
        IF v_metric = 'crm.contacts.active' THEN
            SELECT count(*) INTO v_count FROM crm.crm_contacts WHERE company_id = p_company AND archived_at IS NULL;
        ELSIF v_metric = 'crm.deals.active' THEN
            SELECT count(*) INTO v_count FROM crm.crm_deals WHERE company_id = p_company AND archived_at IS NULL;
        ELSE
            SELECT count(*) INTO v_count FROM crm.crm_pipelines WHERE company_id = p_company AND archived_at IS NULL;
        END IF;
        UPDATE access.acc_quota_counters SET reconciled_at = statement_timestamp(), last_drift_delta = v_count - current_count
        WHERE company_id = p_company AND metric_key = v_metric;
    END LOOP;
END;
$$;

REVOKE ALL ON FUNCTION crm.reconcile_entity_quotas(uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION crm.reconcile_entity_quotas(uuid) TO crm_core_worker;
