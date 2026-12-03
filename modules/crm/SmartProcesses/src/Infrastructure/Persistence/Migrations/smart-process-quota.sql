-- Dedicated overload for this quota. The existing four-argument consumer retains
-- its operation allowlist and grants for the other cells.
CREATE FUNCTION access.consume_entity_quota_v1(p_delta integer, p_limit numeric)
RETURNS numeric LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, access, pg_temp AS $$
DECLARE
    v_account uuid := NULLIF(current_setting('flexcrm.account_id', true), '')::uuid;
    v_company uuid := NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;
    v_metric constant text := 'attributes.entities.custom_create';
    v_cached_limit numeric;
    v_count numeric;
BEGIN
    IF v_account IS NULL OR v_company IS NULL OR NOT v_company = ANY(
        COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), '')::uuid[], '{}'::uuid[]))
    THEN
        RAISE EXCEPTION 'quota_company_scope_denied' USING ERRCODE = '42501';
    END IF;
    IF p_delta IS NULL OR p_delta NOT IN (-1, 1)
        OR (p_limit IS NOT NULL AND p_limit NOT IN (0, 5))
    THEN
        RAISE EXCEPTION 'quota_invalid_quantity' USING ERRCODE = '22023';
    END IF;
    IF NOT pg_try_advisory_xact_lock(hashtextextended('quota:' || v_company::text || ':' || v_metric, 6051)) THEN
        RAISE EXCEPTION 'command_in_progress' USING ERRCODE = '55P03';
    END IF;

    SELECT CASE WHEN jsonb_exists(payload_json -> 'limits', v_metric)
        THEN (payload_json -> 'limits' ->> v_metric)::numeric ELSE 0 END INTO v_cached_limit
    FROM org.org_entitlement_cache WHERE id = 1 AND account_id = v_account;
    IF p_delta > 0 AND least(p_limit, v_cached_limit) = 0 THEN
        RAISE EXCEPTION 'tariff_feature_disabled' USING ERRCODE = '42501';
    END IF;

    INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count)
    VALUES (v_company, v_metric, 0)
    ON CONFLICT (company_id, metric_key) DO NOTHING;
    SELECT current_count + p_delta INTO STRICT v_count FROM access.acc_quota_counters
    WHERE company_id = v_company AND metric_key = v_metric FOR UPDATE;
    IF p_delta > 0 AND v_count > least(p_limit, v_cached_limit) THEN
        RAISE EXCEPTION 'quota_exceeded' USING ERRCODE = 'P0001';
    END IF;
    UPDATE access.acc_quota_counters SET current_count = v_count, updated_at = clock_timestamp()
    WHERE company_id = v_company AND metric_key = v_metric;
    RETURN v_count;
END;
$$;
REVOKE ALL ON FUNCTION access.consume_entity_quota_v1(integer, numeric) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION access.consume_entity_quota_v1(integer, numeric) TO crm_core_runtime;
