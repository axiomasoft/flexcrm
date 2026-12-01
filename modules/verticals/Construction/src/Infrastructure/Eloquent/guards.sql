CREATE FUNCTION vert_construction.verify_ks_items_headroom(p_company_id uuid, p_act_direction text, p_item_ids uuid[])
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    item record;
    base_used numeric;
    total_used numeric;
BEGIN
    IF p_company_id IS DISTINCT FROM NULLIF(current_setting('flexcrm.company_id', true), '')::uuid THEN
        RAISE EXCEPTION 'CNS_TENANT_SCOPE_REQUIRED' USING ERRCODE = '42501';
    END IF;
    -- A fresh snapshot after acquiring each item lock is required for the aggregate.
    IF current_setting('transaction_isolation') <> 'read committed' THEN
        RAISE EXCEPTION 'CNS_HEADROOM_REQUIRES_READ_COMMITTED' USING ERRCODE = '25000';
    END IF;

    FOR item IN SELECT id, estimate_id, qty, approved_co_delta_qty
        FROM vert_construction.cns_estimate_items
        WHERE company_id = p_company_id AND id = ANY(p_item_ids)
        ORDER BY id ASC FOR NO KEY UPDATE
    LOOP
        IF EXISTS (
            SELECT 1 FROM vert_construction.cns_ks_act_lines l
            JOIN vert_construction.cns_ks_acts a ON (a.company_id, a.id) = (l.company_id, l.ks_act_id)
            LEFT JOIN vert_construction.cns_change_orders co ON (co.company_id, co.id) = (l.company_id, l.change_order_id)
            WHERE l.company_id = p_company_id AND l.estimate_item_id = item.id
                AND a.act_direction = p_act_direction
                AND (a.status = 'pending_sign' OR a.signed_at IS NOT NULL)
                AND l.change_order_id IS NOT NULL
                AND (co.id IS NULL OR co.status <> 'approved' OR co.estimate_id <> item.estimate_id)
        ) THEN
            RAISE EXCEPTION 'CNS_CHANGE_ORDER_NOT_APPROVED' USING ERRCODE = '23514';
        END IF;

        SELECT COALESCE(sum(l.accepted_qty) FILTER (WHERE l.change_order_id IS NULL), 0),
            COALESCE(sum(l.accepted_qty), 0)
        INTO base_used, total_used
        FROM vert_construction.cns_ks_act_lines l
        JOIN vert_construction.cns_ks_acts a ON (a.company_id, a.id) = (l.company_id, l.ks_act_id)
        WHERE l.company_id = p_company_id AND l.estimate_item_id = item.id
            AND a.act_direction = p_act_direction
            AND (a.status = 'pending_sign' OR a.signed_at IS NOT NULL);
        IF base_used > item.qty THEN
            RAISE EXCEPTION 'CNS_CHANGE_ORDER_REQUIRED' USING ERRCODE = '23514';
        END IF;
        IF total_used > item.qty + item.approved_co_delta_qty THEN
            RAISE EXCEPTION 'CNS_OVERBILLING_LIMIT_EXCEEDED' USING ERRCODE = '23514';
        END IF;
    END LOOP;
END;
$$;

CREATE FUNCTION vert_construction.check_ks_act_headroom(p_company_id uuid, p_act_id uuid, p_direction text)
RETURNS void LANGUAGE sql SET search_path = pg_catalog, pg_temp AS $$
    SELECT vert_construction.verify_ks_items_headroom(p_company_id, p_direction, ARRAY(
        SELECT DISTINCT estimate_item_id FROM vert_construction.cns_ks_act_lines
        WHERE company_id = p_company_id AND ks_act_id = p_act_id ORDER BY estimate_item_id
    ));
$$;

CREATE FUNCTION vert_construction.trg_cns_ks_act_lines_guard_fn()
RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    target vert_construction.cns_ks_acts%ROWTYPE;
    source vert_construction.cns_ks_acts%ROWTYPE;
    locked_act vert_construction.cns_ks_acts%ROWTYPE;
    moving boolean := TG_OP = 'UPDATE' AND (OLD.company_id, OLD.ks_act_id) IS DISTINCT FROM (NEW.company_id, NEW.ks_act_id);
BEGIN
    IF TG_WHEN = 'AFTER' THEN
        SELECT * INTO STRICT target FROM vert_construction.cns_ks_acts WHERE (company_id, id) = (NEW.company_id, NEW.ks_act_id);
        IF target.status = 'pending_sign' THEN
            PERFORM vert_construction.check_ks_act_headroom(target.company_id, target.id, target.act_direction);
        END IF;
        -- Moving away from a pending header is forbidden by the BEFORE guard.
        RETURN NULL;
    END IF;

    IF moving THEN
        FOR locked_act IN SELECT * FROM vert_construction.cns_ks_acts
            WHERE (company_id, id) IN ((OLD.company_id, OLD.ks_act_id), (NEW.company_id, NEW.ks_act_id))
            ORDER BY id ASC FOR UPDATE
        LOOP
            IF (locked_act.company_id, locked_act.id) = (OLD.company_id, OLD.ks_act_id) THEN
                source := locked_act;
            ELSE
                target := locked_act;
            END IF;
        END LOOP;
        IF source.id IS NULL OR source.status = 'pending_sign' OR source.signed_at IS NOT NULL THEN
            RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
        END IF;
    ELSIF TG_OP = 'DELETE' THEN
        SELECT * INTO target FROM vert_construction.cns_ks_acts
            WHERE (company_id, id) = (OLD.company_id, OLD.ks_act_id) FOR SHARE;
    ELSE
        SELECT * INTO target FROM vert_construction.cns_ks_acts
            WHERE (company_id, id) = (NEW.company_id, NEW.ks_act_id) FOR SHARE;
    END IF;

    IF target.id IS NULL THEN
        RAISE EXCEPTION 'CNS_KS_ACT_NOT_FOUND' USING ERRCODE = '23503';
    END IF;
    IF target.signed_at IS NOT NULL OR (target.status = 'pending_sign' AND target.signing_operation_id IS NOT NULL) THEN
        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;
    IF target.act_kind = 'ks3' THEN
        RAISE EXCEPTION 'CNS_KS3_PROJECTION_ONLY' USING ERRCODE = '23514';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM vert_construction.cns_estimate_items i
        WHERE (i.company_id, i.estimate_id, i.id) = (NEW.company_id, target.estimate_id, NEW.estimate_item_id)) THEN
        RAISE EXCEPTION 'CNS_KS_ESTIMATE_ITEM_MISMATCH' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION vert_construction.trg_cns_ks_acts_guard_fn()
RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
    IF TG_WHEN = 'AFTER' THEN
        IF NEW.status IN ('pending_sign', 'signed_locked') THEN
            IF NEW.act_kind IN ('ks2', 'ks2_ks3_bundle') AND NOT EXISTS (
                SELECT 1 FROM vert_construction.cns_ks_act_lines
                WHERE (company_id, ks_act_id) = (NEW.company_id, NEW.id)
            ) THEN
                RAISE EXCEPTION 'CNS_KS_ACT_LINES_REQUIRED' USING ERRCODE = '23514';
            END IF;
            IF NEW.act_kind = 'ks3' AND EXISTS (
                SELECT 1 FROM vert_construction.cns_ks_act_lines
                WHERE (company_id, ks_act_id) = (NEW.company_id, NEW.id)
            ) THEN
                RAISE EXCEPTION 'CNS_KS3_PROJECTION_ONLY' USING ERRCODE = '23514';
            END IF;
            PERFORM vert_construction.check_ks_act_headroom(NEW.company_id, NEW.id, NEW.act_direction);
        END IF;
        RETURN NULL;
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'draft' OR NEW.signed_at IS NOT NULL THEN
            RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
        END IF;
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE' THEN
        IF OLD.signed_at IS NOT NULL OR (OLD.legal_hold_id IS NOT NULL
            AND (OLD.legal_hold_until IS NULL OR OLD.legal_hold_until > clock_timestamp())) THEN
            RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ' USING ERRCODE = '55000';
        END IF;
        RETURN OLD;
    END IF;

    IF OLD.signed_at IS NOT NULL
        AND (to_jsonb(NEW) - ARRAY['status','legal_hold_id','legal_hold_until','updated_at'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','legal_hold_id','legal_hold_until','updated_at']) THEN
        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF NEW.signed_at IS DISTINCT FROM OLD.signed_at OR (NEW.id, NEW.company_id, NEW.estimate_id, NEW.act_direction)
        IS DISTINCT FROM (OLD.id, OLD.company_id, OLD.estimate_id, OLD.act_direction) THEN
        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF NEW.status <> OLD.status AND NOT (CASE OLD.status
        WHEN 'draft' THEN NEW.status IN ('in_review','cancelled')
        WHEN 'in_review' THEN NEW.status IN ('draft','pending_sign','rejected','cancelled')
        WHEN 'pending_sign' THEN NEW.status IN ('in_review','signed_locked','rejected','cancelled')
        WHEN 'signed_locked' THEN NEW.status = 'sent_edo'
        WHEN 'sent_edo' THEN NEW.status IN ('counterparty_signed','rejected')
        ELSE false END) THEN
        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF OLD.status = 'pending_sign' AND OLD.signing_operation_id IS NOT NULL
        AND (to_jsonb(NEW) - ARRAY['status','render_job_id','render_target','vaulter_ref','legal_hold_id','legal_hold_until','updated_at'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','render_job_id','render_target','vaulter_ref','legal_hold_id','legal_hold_until','updated_at']) THEN
        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF OLD.status = 'pending_sign' AND OLD.signing_operation_id IS NOT NULL
        AND ((OLD.render_target IS NOT NULL AND NEW.render_target IS DISTINCT FROM OLD.render_target)
            OR (OLD.render_job_id IS NOT NULL AND NEW.render_job_id IS DISTINCT FROM OLD.render_job_id)) THEN
        RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF NEW.status = 'signed_locked' AND OLD.status = 'pending_sign' THEN
        IF NEW.vaulter_ref IS NULL OR NEW.legal_hold_id IS NULL
            OR (NEW.legal_hold_until IS NOT NULL AND NEW.legal_hold_until <= clock_timestamp()) THEN
            RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ' USING ERRCODE = '55000';
        END IF;
        NEW.signed_at := statement_timestamp();
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION vert_construction.trg_cns_estimate_guard_fn()
RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status = 'approved_immutable' OR (OLD.legal_hold_id IS NOT NULL
            AND (OLD.legal_hold_until IS NULL OR OLD.legal_hold_until > clock_timestamp())) THEN
            RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ' USING ERRCODE = '55000';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.status = 'approved_immutable'
        AND (to_jsonb(NEW) - ARRAY['legal_hold_id','legal_hold_until'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['legal_hold_id','legal_hold_until']) THEN
        RAISE EXCEPTION 'CNS_ESTIMATE_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF NEW.status = 'approved_immutable' AND (TG_OP = 'INSERT' OR OLD.status <> 'approved_immutable')
        AND (NEW.legal_hold_id IS NULL OR NEW.legal_hold_until <= clock_timestamp()) THEN
        RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ' USING ERRCODE = '55000';
    END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION vert_construction.trg_cns_estimate_children_guard_fn()
RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE
    old_row jsonb;
    new_row jsonb;
    parent record;
BEGIN
    IF TG_OP <> 'INSERT' THEN old_row := to_jsonb(OLD); END IF;
    IF TG_OP <> 'DELETE' THEN new_row := to_jsonb(NEW); END IF;
    IF TG_TABLE_NAME = 'cns_estimate_resources' THEN
        SELECT old_row || jsonb_build_object('estimate_id', estimate_id) INTO old_row
            FROM vert_construction.cns_estimate_items
            WHERE (company_id, id) = ((old_row->>'company_id')::uuid, (old_row->>'estimate_item_id')::uuid);
        SELECT new_row || jsonb_build_object('estimate_id', estimate_id) INTO new_row
            FROM vert_construction.cns_estimate_items
            WHERE (company_id, id) = ((new_row->>'company_id')::uuid, (new_row->>'estimate_item_id')::uuid);
    END IF;
    FOR parent IN SELECT id, status FROM vert_construction.cns_estimates WHERE (company_id, id) IN (
        ((old_row->>'company_id')::uuid, (old_row->>'estimate_id')::uuid),
        ((new_row->>'company_id')::uuid, (new_row->>'estimate_id')::uuid)
    ) ORDER BY id ASC FOR SHARE
    LOOP
        IF parent.status = 'approved_immutable' AND NOT (
            TG_TABLE_NAME = 'cns_estimate_items' AND TG_OP = 'UPDATE'
            AND (new_row - 'approved_co_delta_qty') = (old_row - 'approved_co_delta_qty')
        ) THEN
            RAISE EXCEPTION 'CNS_ESTIMATE_IMMUTABLE' USING ERRCODE = '55000';
        END IF;
    END LOOP;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;

CREATE FUNCTION vert_construction.trg_cns_capacity_guard_fn()
RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE direction text;
BEGIN
    IF (NEW.qty, NEW.approved_co_delta_qty) IS DISTINCT FROM (OLD.qty, OLD.approved_co_delta_qty) THEN
        FOREACH direction IN ARRAY ARRAY['client_outbound','subcontract_inbound','subcontract_outbound'] LOOP
            PERFORM vert_construction.verify_ks_items_headroom(NEW.company_id, direction, ARRAY[NEW.id]);
        END LOOP;
    END IF;
    RETURN NULL;
END;
$$;

CREATE FUNCTION vert_construction.trg_cns_change_order_guard_fn()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
    IF OLD.status = 'approved' THEN
        RAISE EXCEPTION 'CNS_ESTIMATE_IMMUTABLE' USING ERRCODE = '55000';
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;

REVOKE EXECUTE ON ALL FUNCTIONS IN SCHEMA vert_construction FROM PUBLIC;

CREATE TRIGGER cns_ks_lines_guard BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_ks_act_lines
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_ks_act_lines_guard_fn();
CREATE TRIGGER cns_ks_lines_headroom AFTER INSERT OR UPDATE ON vert_construction.cns_ks_act_lines
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_ks_act_lines_guard_fn();
CREATE TRIGGER cns_ks_acts_guard BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_ks_acts
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_ks_acts_guard_fn();
CREATE TRIGGER cns_ks_acts_headroom AFTER UPDATE ON vert_construction.cns_ks_acts
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_ks_acts_guard_fn();
CREATE TRIGGER cns_estimate_guard BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_estimates
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_estimate_guard_fn();
CREATE TRIGGER cns_estimate_sections_guard BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_estimate_sections
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_estimate_children_guard_fn();
CREATE TRIGGER cns_estimate_items_guard BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_estimate_items
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_estimate_children_guard_fn();
CREATE TRIGGER cns_estimate_resources_guard BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_estimate_resources
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_estimate_children_guard_fn();
CREATE TRIGGER cns_estimate_coefficients_guard BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_estimate_coefficients
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_estimate_children_guard_fn();
CREATE TRIGGER cns_capacity_guard AFTER UPDATE ON vert_construction.cns_estimate_items
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_capacity_guard_fn();
CREATE TRIGGER cns_change_order_guard BEFORE UPDATE OR DELETE ON vert_construction.cns_change_orders
    FOR EACH ROW EXECUTE FUNCTION vert_construction.trg_cns_change_order_guard_fn();
