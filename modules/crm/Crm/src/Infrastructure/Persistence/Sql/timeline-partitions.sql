CREATE FUNCTION crm.apply_timeline_table_policies(p_table name) RETURNS void
LANGUAGE plpgsql SET search_path = pg_catalog, crm, pg_temp AS $$
DECLARE
    v_account constant text := $p$(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL$p$;
    v_active constant text := $p$(SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)$p$;
    v_visible constant text := $p$company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])$p$;
    v_system constant text := $p$(SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system'$p$;
    v_runtime constant text := 'crm_core_runtime, crm_core_worker';
    v_maintenance constant text := 'crm_core_maintenance, crm_core_migrator';
    v_read text := v_account || ' AND ' || v_visible;
    v_write text := v_read || ' AND company_id = ' || v_active;
BEGIN
    EXECUTE format('ALTER TABLE crm.%I ENABLE ROW LEVEL SECURITY', p_table);
    EXECUTE format('ALTER TABLE crm.%I FORCE ROW LEVEL SECURITY', p_table);
    EXECUTE format('REVOKE ALL ON crm.%I FROM PUBLIC, %s, %s', p_table, v_runtime, v_maintenance);
    EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON crm.%I TO %s, %s', p_table, v_runtime, v_maintenance);
    EXECUTE format('GRANT SELECT ON crm.%I TO flexcrm_archiver, flexcrm_replicator', p_table);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR SELECT TO %s USING (%s)', 'p_' || p_table || '_select', p_table, v_runtime, v_read);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR INSERT TO %s WITH CHECK (%s)', 'p_' || p_table || '_insert', p_table, v_runtime, v_write);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR UPDATE TO %s USING (%s) WITH CHECK (%s)', 'p_' || p_table || '_update', p_table, v_runtime, v_write, v_write);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR DELETE TO %s USING (%s)', 'p_' || p_table || '_delete', p_table, v_runtime, v_write);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR SELECT TO %s USING (%s)', 'p_' || p_table || '_system_select', p_table, v_maintenance, v_system);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR INSERT TO %s WITH CHECK (%s)', 'p_' || p_table || '_system_insert', p_table, v_maintenance, v_system);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR UPDATE TO %s USING (%s) WITH CHECK (%s)', 'p_' || p_table || '_system_update', p_table, v_maintenance, v_system, v_system);
    EXECUTE format('CREATE POLICY %I ON crm.%I FOR DELETE TO %s USING (%s)', 'p_' || p_table || '_system_delete', p_table, v_maintenance, v_system);
END;
$$;

REVOKE ALL ON FUNCTION crm.apply_timeline_table_policies(name) FROM PUBLIC;

CREATE FUNCTION crm.ensure_timeline_partition(p_month date) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, crm, pg_temp
SET TimeZone = 'UTC' SET lock_timeout = '2s' AS $$
DECLARE
    v_start date := date_trunc('month', p_month::timestamp)::date;
    v_month date := date_trunc('month', current_date::timestamp)::date;
    v_end date := (v_start + interval '1 month')::date;
    v_parent text;
    v_child name;
BEGIN
    IF v_start IS NULL OR NOT isfinite(v_start)
        OR v_start < v_month - interval '36 months' OR v_start > v_month + interval '12 months' THEN
        RAISE EXCEPTION 'timeline_partition_outside_maintenance_window' USING ERRCODE = '22023';
    END IF;
    IF NOT pg_try_advisory_xact_lock(hashtextextended('crm.timeline.partition:' || v_start::text, 6053)) THEN
        RAISE EXCEPTION 'timeline_partition_busy' USING ERRCODE = '55P03';
    END IF;

    FOREACH v_parent IN ARRAY ARRAY['crm_timeline', 'crm_timeline_targets'] LOOP
        v_child := v_parent || to_char(v_start, '_"y"YYYY"m"MM');
        IF EXISTS (
            SELECT 1 FROM pg_inherits
            WHERE inhparent = to_regclass(format('crm.%I', v_parent))
              AND inhrelid = to_regclass(format('crm.%I', v_child)) AND NOT inhdetachpending
        ) THEN
            CONTINUE;
        END IF;
        IF to_regclass(format('crm.%I', v_child)) IS NOT NULL THEN
            RAISE EXCEPTION 'timeline_partition_name_unavailable' USING ERRCODE = '55000';
        END IF;
        EXECUTE format('CREATE TABLE crm.%I PARTITION OF crm.%I FOR VALUES FROM (%L) TO (%L)',
            v_child, v_parent, v_start::timestamptz, v_end::timestamptz);
        PERFORM crm.apply_timeline_table_policies(v_child);
    END LOOP;
END;
$$;

REVOKE ALL ON FUNCTION crm.ensure_timeline_partition(date) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION crm.ensure_timeline_partition(date) TO crm_core_maintenance, crm_core_migrator;

CREATE FUNCTION crm.ensure_timeline_horizon() RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, crm, pg_temp SET TimeZone = 'UTC' AS $$
DECLARE
    v_month date := date_trunc('month', current_date::timestamp)::date;
BEGIN
    IF session_user = 'crm_core_worker' AND (
        NULLIF(current_setting('flexcrm.account_id', true), '')::uuid IS NULL OR
        NOT COALESCE(NULLIF(current_setting('flexcrm.company_id', true), '')::uuid = ANY (
            COALESCE(NULLIF(current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[]
        ), false)
    ) THEN
        RAISE EXCEPTION 'timeline_partition_scope_denied' USING ERRCODE = '42501';
    END IF;
    FOR n IN 0..3 LOOP
        PERFORM crm.ensure_timeline_partition((v_month + n * interval '1 month')::date);
    END LOOP;
END;
$$;

REVOKE ALL ON FUNCTION crm.ensure_timeline_horizon() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION crm.ensure_timeline_horizon() TO crm_core_worker, crm_core_maintenance, crm_core_migrator;
