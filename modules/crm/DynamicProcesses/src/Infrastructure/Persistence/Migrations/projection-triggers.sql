CREATE FUNCTION tasks.proc_lock_field_schema(p_schema uuid, p_exclusive boolean)
RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    v_key bigint := hashtextextended('proc.fields:' || p_schema::text, 4801);
BEGIN
    IF p_schema IS NULL THEN
        RETURN;
    END IF;
    IF NOT (CASE WHEN p_exclusive THEN pg_try_advisory_xact_lock(v_key)
                 ELSE pg_try_advisory_xact_lock_shared(v_key) END) THEN
        RAISE EXCEPTION 'proc_schema_index_in_progress' USING ERRCODE = '55P03';
    END IF;
END;
$$;

CREATE FUNCTION tasks.proc_clear_projections(p_company uuid, p_kind text, p_owner uuid, p_field uuid)
RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
    DELETE FROM tasks.proc_idx_text WHERE company_id = p_company AND owner_kind = p_kind AND owner_id = p_owner AND (p_field IS NULL OR field_id = p_field);
    DELETE FROM tasks.proc_idx_num WHERE company_id = p_company AND owner_kind = p_kind AND owner_id = p_owner AND (p_field IS NULL OR field_id = p_field);
    DELETE FROM tasks.proc_idx_ts WHERE company_id = p_company AND owner_kind = p_kind AND owner_id = p_owner AND (p_field IS NULL OR field_id = p_field);
    DELETE FROM tasks.proc_idx_uuid WHERE company_id = p_company AND owner_kind = p_kind AND owner_id = p_owner AND (p_field IS NULL OR field_id = p_field);
END;
$$;

CREATE FUNCTION tasks.proc_project_field(p_kind text, p_owner uuid, p_scope uuid, f tasks.proc_field_defs, p_value jsonb)
RETURNS void LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    v_values jsonb;
    v_num text;
    v_meta text := '';
    v_text text := p_value #>> '{}';
BEGIN
    PERFORM tasks.proc_clear_projections(f.company_id, p_kind, p_owner, f.id);
    IF f.index_state NOT IN ('ready', 'backfilling') OR p_value IS NULL OR p_value = 'null'::jsonb THEN
        RETURN;
    END IF;
    CASE
        WHEN f.field_type IN ('string', 'enum', 'multi_enum') THEN
            v_values := CASE WHEN f.field_type = 'multi_enum' THEN p_value ELSE jsonb_build_array(p_value) END;
            IF jsonb_typeof(v_values) <> 'array' OR jsonb_array_length(v_values) > 100 OR EXISTS (
                SELECT 1 FROM jsonb_array_elements(v_values) val WHERE jsonb_typeof(val) <> 'string'
            ) THEN
                RAISE EXCEPTION 'proc_invalid_text_projection' USING ERRCODE = '23514';
            END IF;
            INSERT INTO tasks.proc_idx_text
                (company_id, owner_kind, owner_id, scope_id, field_id, value_ord, val_norm, is_unique, is_trgm_indexed)
            SELECT f.company_id, p_kind, p_owner, p_scope, f.id, ord - 1, lower(btrim(val)), f.is_unique, f.is_trgm_indexed
            FROM jsonb_array_elements_text(v_values) WITH ORDINALITY AS items(val, ord);
        WHEN f.field_type IN ('integer', 'decimal', 'money_minor', 'boolean') THEN
            CASE f.field_type
                WHEN 'money_minor' THEN
                    v_num := p_value ->> 'amount_minor';
                    v_meta := p_value ->> 'currency';
                    IF jsonb_typeof(p_value -> 'amount_minor') IS DISTINCT FROM 'number'
                        OR v_num !~ '^-?[0-9]{1,20}$' OR v_meta IS NULL OR v_meta COLLATE "C" !~ '^[A-Z]{3}$' THEN
                        RAISE EXCEPTION 'proc_invalid_money_projection' USING ERRCODE = '23514';
                    END IF;
                WHEN 'boolean' THEN
                    IF jsonb_typeof(p_value) <> 'boolean' THEN
                        RAISE EXCEPTION 'proc_invalid_boolean_projection' USING ERRCODE = '23514';
                    END IF;
                    v_num := CASE WHEN p_value = 'true'::jsonb THEN '1' ELSE '0' END;
                WHEN 'integer' THEN
                    IF jsonb_typeof(p_value) <> 'number' OR v_text !~ '^-?[0-9]{1,20}$' THEN
                        RAISE EXCEPTION 'proc_invalid_integer_projection' USING ERRCODE = '23514';
                    END IF;
                    v_num := v_text;
                ELSE
                    IF jsonb_typeof(p_value) <> 'string' OR v_text !~ '^-?[0-9]{1,20}(\.[0-9]{1,4})?$' THEN
                        RAISE EXCEPTION 'proc_invalid_decimal_projection' USING ERRCODE = '23514';
                    END IF;
                    v_num := v_text;
            END CASE;
            INSERT INTO tasks.proc_idx_num (company_id, owner_kind, owner_id, scope_id, field_id, val_num, val_meta, is_unique)
            VALUES (f.company_id, p_kind, p_owner, p_scope, f.id, v_num::numeric, v_meta, f.is_unique);
        WHEN f.field_type IN ('date', 'timestamptz') THEN
            IF jsonb_typeof(p_value) <> 'string'
                OR (f.field_type = 'date' AND v_text !~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$')
                OR (f.field_type = 'timestamptz' AND v_text !~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,6})?(Z|[+-][0-9]{2}:[0-9]{2})$')
            THEN
                RAISE EXCEPTION 'proc_invalid_temporal_projection' USING ERRCODE = '23514';
            END IF;
            INSERT INTO tasks.proc_idx_ts (company_id, owner_kind, owner_id, scope_id, field_id, val_ts, is_unique)
            VALUES (f.company_id, p_kind, p_owner, p_scope, f.id,
                    (CASE WHEN f.field_type = 'date' THEN v_text || 'T00:00:00Z' ELSE v_text END)::timestamptz, f.is_unique);
        WHEN f.field_type IN ('user_ref', 'dept_ref', 'entity_ref', 'file_ref') THEN
            v_values := CASE WHEN jsonb_typeof(p_value) = 'array' THEN p_value ELSE jsonb_build_array(p_value) END;
            IF jsonb_array_length(v_values) > 20 OR EXISTS (
                SELECT 1 FROM jsonb_array_elements(v_values) val
                WHERE (CASE WHEN f.field_type = 'entity_ref' THEN val ->> 'id' ELSE val #>> '{}' END) IS NULL
                    OR (f.field_type = 'entity_ref' AND (val ->> 'kind' IS NULL OR val ->> 'kind' COLLATE "C" !~ '^[a-z][a-z0-9_]{0,62}$'))
            ) THEN
                RAISE EXCEPTION 'proc_invalid_reference_projection' USING ERRCODE = '23514';
            END IF;
            INSERT INTO tasks.proc_idx_uuid (company_id, owner_kind, owner_id, scope_id, field_id, value_ord, val_uuid, val_kind, is_unique)
            SELECT DISTINCT ON (ref_kind, ref_id) f.company_id, p_kind, p_owner, p_scope, f.id, ord - 1, ref_id, ref_kind, f.is_unique
            FROM jsonb_array_elements(v_values) WITH ORDINALITY AS items(val, ord)
            CROSS JOIN LATERAL (
                SELECT CASE WHEN f.field_type = 'entity_ref' THEN val ->> 'kind' ELSE f.field_type END AS ref_kind,
                       (CASE WHEN f.field_type = 'entity_ref' THEN val ->> 'id' ELSE val #>> '{}' END)::uuid AS ref_id
            ) AS ref
            ORDER BY ref_kind, ref_id, ord;
        ELSE
            RAISE EXCEPTION 'proc_field_is_not_projectable' USING ERRCODE = '23514';
    END CASE;
END;
$$;

CREATE FUNCTION tasks.proc_sync_task_projections()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    v_schema uuid;
    v_previous uuid;
    f tasks.proc_field_defs%ROWTYPE;
BEGIN
    SELECT field_schema_id INTO v_schema FROM tasks.tsk_task_types WHERE company_id = NEW.company_id AND id = NEW.task_type_id;
    IF TG_OP = 'UPDATE' THEN
        SELECT field_schema_id INTO v_previous FROM tasks.tsk_task_types WHERE company_id = OLD.company_id AND id = OLD.task_type_id;
        PERFORM tasks.proc_lock_field_schema(v_previous, false);
        IF OLD.task_type_id IS DISTINCT FROM NEW.task_type_id THEN
            PERFORM tasks.proc_clear_projections(OLD.company_id, 'task', OLD.id, NULL);
        END IF;
    END IF;
    PERFORM tasks.proc_lock_field_schema(v_schema, false);
    FOR f IN SELECT d.* FROM tasks.proc_field_defs d
        JOIN tasks.proc_field_schemas s ON s.company_id = d.company_id AND s.id = d.schema_id
        WHERE d.company_id = NEW.company_id AND d.schema_id = v_schema
            AND s.owner_kind = 'task_type' AND d.index_state IN ('ready', 'backfilling')
        ORDER BY d.id
    LOOP
        PERFORM tasks.proc_project_field('task', NEW.id, NEW.task_type_id, f, NEW.custom_data -> f.field_key);
    END LOOP;
    RETURN NEW;
END;
$$;

CREATE FUNCTION tasks.proc_purge_projections()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    v_schema uuid;
BEGIN
    IF TG_ARGV[0] = 'task' THEN
        SELECT field_schema_id INTO v_schema FROM tasks.tsk_task_types WHERE company_id = OLD.company_id AND id = OLD.task_type_id;
    ELSE
        SELECT field_schema_id INTO v_schema FROM tasks.proc_custom_entities WHERE company_id = OLD.company_id AND id = OLD.entity_def_id;
    END IF;
    PERFORM tasks.proc_lock_field_schema(v_schema, false);
    PERFORM tasks.proc_clear_projections(OLD.company_id, TG_ARGV[0], OLD.id, NULL);
    RETURN OLD;
END;
$$;

CREATE FUNCTION tasks.proc_sync_record_projections()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    v_schema uuid;
    v_previous uuid;
    f tasks.proc_field_defs%ROWTYPE;
BEGIN
    IF TG_OP = 'UPDATE' THEN
        IF ROW(OLD.company_id, OLD.entity_def_id, OLD.id, OLD.data, OLD.archived_at)
            IS NOT DISTINCT FROM ROW(NEW.company_id, NEW.entity_def_id, NEW.id, NEW.data, NEW.archived_at) THEN
            RETURN NEW;
        END IF;
        IF ROW(OLD.company_id, OLD.entity_def_id, OLD.id) IS DISTINCT FROM ROW(NEW.company_id, NEW.entity_def_id, NEW.id) THEN
            SELECT field_schema_id INTO v_previous FROM tasks.proc_custom_entities
            WHERE company_id = OLD.company_id AND id = OLD.entity_def_id;
            PERFORM tasks.proc_lock_field_schema(v_previous, false);
            PERFORM tasks.proc_clear_projections(OLD.company_id, 'sp_record', OLD.id, NULL);
        END IF;
    END IF;

    SELECT field_schema_id INTO STRICT v_schema FROM tasks.proc_custom_entities
    WHERE company_id = NEW.company_id AND id = NEW.entity_def_id;
    PERFORM tasks.proc_lock_field_schema(v_schema, false);
    IF NEW.archived_at IS NOT NULL THEN
        PERFORM tasks.proc_clear_projections(NEW.company_id, 'sp_record', NEW.id, NULL);
        RETURN NEW;
    END IF;
    FOR f IN SELECT * FROM tasks.proc_field_defs WHERE company_id = NEW.company_id
        AND schema_id = v_schema AND index_state IN ('ready', 'backfilling') ORDER BY id
    LOOP
        PERFORM tasks.proc_project_field('sp_record', NEW.id, NEW.entity_def_id, f, NEW.data -> f.field_key);
    END LOOP;
    RETURN NEW;
END;
$$;

CREATE FUNCTION tasks.proc_guard_stage()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NOT EXISTS (SELECT 1 FROM tasks.proc_entity_stages s WHERE s.company_id = NEW.company_id
            AND s.entity_def_id = NEW.entity_def_id AND s.id = NEW.stage_id AND s.stage_kind = 'initial') THEN
            RAISE EXCEPTION 'proc_initial_stage_required' USING ERRCODE = '23514';
        END IF;
    ELSIF OLD.stage_id IS DISTINCT FROM NEW.stage_id AND current_user <> 'crm_core_owner' THEN
        RAISE EXCEPTION 'proc_direct_stage_mutation' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION tasks.proc_transition_record(p_company uuid, p_entity uuid, p_record uuid,
    p_from uuid, p_version integer, p_target uuid)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    v_schema uuid;
    v_record tasks.proc_records%ROWTYPE;
    v_target tasks.proc_entity_stages%ROWTYPE;
BEGIN
    SELECT field_schema_id INTO v_schema FROM tasks.proc_custom_entities
    WHERE company_id = p_company AND id = p_entity AND NOT is_archived;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'proc_transition_entity_unavailable' USING ERRCODE = '23514';
    END IF;
    PERFORM tasks.proc_lock_field_schema(v_schema, false);

    SELECT * INTO v_record FROM tasks.proc_records
    WHERE company_id = p_company AND entity_def_id = p_entity AND id = p_record AND archived_at IS NULL
    FOR UPDATE NOWAIT;
    IF NOT FOUND OR v_record.is_locked OR v_record.stage_id IS DISTINCT FROM p_from
        OR v_record.version IS DISTINCT FROM p_version THEN
        RAISE EXCEPTION 'proc_transition_record_unavailable' USING ERRCODE = '23514';
    END IF;

    SELECT * INTO v_target FROM tasks.proc_entity_stages
    WHERE company_id = p_company AND entity_def_id = p_entity AND id = p_target;
    IF NOT FOUND OR NOT EXISTS (
        SELECT FROM tasks.proc_entity_stages
        WHERE company_id = p_company AND entity_def_id = p_entity AND id = p_from
            AND p_target = ANY (allowed_next_stage_ids)
    ) THEN
        RAISE EXCEPTION 'proc_stage_transition_denied' USING ERRCODE = '23514';
    END IF;

    IF EXISTS (
        SELECT FROM (
            SELECT unnest(v_target.required_field_keys) AS field_key
            UNION
            SELECT field_key FROM tasks.proc_field_defs
            WHERE company_id = p_company AND schema_id = v_schema
                AND (is_required OR v_target.slug = ANY (required_on_statuses))
        ) required
        CROSS JOIN LATERAL (SELECT v_record.data -> required.field_key AS value) field
        WHERE field.value IS NULL OR field.value IN ('null'::jsonb, '[]'::jsonb)
            OR (jsonb_typeof(field.value) = 'string' AND btrim(field.value #>> '{}', E' \t\n\r' || chr(11)) = '')
    ) THEN
        RAISE EXCEPTION 'proc_required_custom_field' USING ERRCODE = '23514';
    END IF;

    UPDATE tasks.proc_records SET stage_id = p_target, version = p_version + 1
    WHERE company_id = p_company AND id = p_record;
END;
$$;

REVOKE ALL ON FUNCTION tasks.proc_lock_field_schema(uuid, boolean), tasks.proc_clear_projections(uuid, text, uuid, uuid),
    tasks.proc_project_field(text, uuid, uuid, tasks.proc_field_defs, jsonb), tasks.proc_sync_task_projections(),
    tasks.proc_purge_projections(), tasks.proc_sync_record_projections(), tasks.proc_guard_stage() FROM PUBLIC;
REVOKE ALL ON FUNCTION tasks.proc_transition_record(uuid, uuid, uuid, uuid, integer, uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION tasks.proc_transition_record(uuid, uuid, uuid, uuid, integer, uuid) TO crm_core_runtime;
GRANT EXECUTE ON FUNCTION tasks.proc_lock_field_schema(uuid, boolean), tasks.proc_clear_projections(uuid, text, uuid, uuid),
    tasks.proc_project_field(text, uuid, uuid, tasks.proc_field_defs, jsonb)
    TO crm_core_runtime, crm_core_worker, crm_core_maintenance, crm_core_migrator;

CREATE TRIGGER trg_tsk_tasks_sync_proc_idx AFTER INSERT OR UPDATE OF custom_data, task_type_id ON tasks.tsk_tasks
    FOR EACH ROW EXECUTE FUNCTION tasks.proc_sync_task_projections();
CREATE TRIGGER trg_tsk_tasks_purge_proc_idx AFTER DELETE ON tasks.tsk_tasks
    FOR EACH ROW EXECUTE FUNCTION tasks.proc_purge_projections('task');
CREATE TRIGGER trg_proc_records_sync_proc_idx AFTER INSERT OR UPDATE OF data, archived_at, company_id, entity_def_id, id ON tasks.proc_records
    FOR EACH ROW EXECUTE FUNCTION tasks.proc_sync_record_projections();
CREATE TRIGGER trg_proc_records_purge_proc_idx AFTER DELETE ON tasks.proc_records
    FOR EACH ROW EXECUTE FUNCTION tasks.proc_purge_projections('sp_record');
CREATE TRIGGER trg_proc_records_guard_stage BEFORE INSERT OR UPDATE OF stage_id ON tasks.proc_records
    FOR EACH ROW EXECUTE FUNCTION tasks.proc_guard_stage();
