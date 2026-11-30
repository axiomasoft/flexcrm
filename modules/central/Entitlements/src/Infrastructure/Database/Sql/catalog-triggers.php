<?php

declare(strict_types=1);

return <<<'SQL'
    CREATE FUNCTION trf_guard_plan_version() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
    DECLARE
        base_state text;
    BEGIN
        IF TG_OP = 'DELETE' THEN
            IF OLD.state = 'draft' THEN
                RETURN OLD;
            END IF;
            RAISE EXCEPTION 'Published plan versions are immutable' USING ERRCODE = '55000';
        END IF;

        IF TG_OP = 'UPDATE' AND OLD.state <> 'draft' THEN
            IF OLD.state = 'published' AND NEW.state = 'retired' AND NEW.retired_at IS NOT NULL
                AND (to_jsonb(NEW) - 'state' - 'retired_at') = (to_jsonb(OLD) - 'state' - 'retired_at') THEN
                RETURN NEW;
            END IF;
            RAISE EXCEPTION 'Published plan versions are immutable' USING ERRCODE = '55000';
        END IF;

        IF (TG_OP = 'INSERT' AND NEW.state <> 'draft') OR NEW.state = 'retired' THEN
            RAISE EXCEPTION 'Invalid plan version transition' USING ERRCODE = '55000';
        END IF;

        IF NEW.base_version_id IS NOT NULL AND (
            TG_OP = 'INSERT' OR (NEW.space_id, NEW.base_version_id, NEW.state)
                IS DISTINCT FROM (OLD.space_id, OLD.base_version_id, OLD.state)
        ) THEN
            EXECUTE format('SELECT state FROM %I.%I WHERE space_id = $1 AND id = $2 FOR SHARE', TG_TABLE_SCHEMA, TG_TABLE_NAME)
                INTO base_state USING NEW.space_id, NEW.base_version_id;
            IF base_state IS DISTINCT FROM 'published' THEN
                RAISE EXCEPTION 'Base version must be published in the same space' USING ERRCODE = '23503';
            END IF;
        END IF;

        IF TG_OP = 'INSERT' THEN
            NEW.draft_token := gen_random_uuid();
        ELSE
            IF NEW.draft_token IS DISTINCT FROM OLD.draft_token THEN
                RAISE EXCEPTION 'Draft token is immutable' USING ERRCODE = '55000';
            END IF;
            IF (NEW.space_id, NEW.id, NEW.plan_id, NEW.version, NEW.base_version_id)
                IS DISTINCT FROM (OLD.space_id, OLD.id, OLD.plan_id, OLD.version, OLD.base_version_id) THEN
                NEW.draft_revision := greatest(NEW.draft_revision, OLD.draft_revision + 1);
            ELSIF NEW.draft_revision < OLD.draft_revision THEN
                RAISE EXCEPTION 'Draft revision cannot decrease' USING ERRCODE = '55000';
            END IF;
        END IF;
        RETURN NEW;
    END
    $$;

    CREATE TRIGGER trf_guard_plan_version BEFORE INSERT OR UPDATE OR DELETE ON trf_plan_versions
        FOR EACH ROW EXECUTE FUNCTION trf_guard_plan_version();

    CREATE FUNCTION trf_guard_plan_term() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
    DECLARE
        parent_state text;
        advance_revision text := format(
            'UPDATE %I.%I SET draft_revision = draft_revision + 1 WHERE space_id = $1 AND id = $2',
            TG_TABLE_SCHEMA, TG_ARGV[0]
        );
    BEGIN
        IF TG_OP <> 'INSERT' THEN
            EXECUTE format('SELECT state FROM %I.%I WHERE space_id = $1 AND id = $2 FOR NO KEY UPDATE', TG_TABLE_SCHEMA, TG_ARGV[0])
                INTO parent_state USING OLD.space_id, OLD.version_id;
            IF parent_state IS DISTINCT FROM 'draft' THEN
                RAISE EXCEPTION 'Published plan terms are immutable' USING ERRCODE = '55000';
            END IF;
            EXECUTE advance_revision USING OLD.space_id, OLD.version_id;
        END IF;

        IF TG_OP = 'DELETE' THEN
            RETURN OLD;
        END IF;

        IF TG_OP = 'INSERT' OR (NEW.space_id, NEW.version_id) IS DISTINCT FROM (OLD.space_id, OLD.version_id) THEN
            EXECUTE format('SELECT state FROM %I.%I WHERE space_id = $1 AND id = $2 FOR NO KEY UPDATE', TG_TABLE_SCHEMA, TG_ARGV[0])
                INTO parent_state USING NEW.space_id, NEW.version_id;
            IF parent_state IS NULL THEN
                RAISE EXCEPTION 'Term parent version must exist in the same space' USING ERRCODE = '23503';
            END IF;
            IF parent_state <> 'draft' THEN
                RAISE EXCEPTION 'Published plan terms are immutable' USING ERRCODE = '55000';
            END IF;
            EXECUTE advance_revision USING NEW.space_id, NEW.version_id;
        END IF;
        IF TG_OP = 'INSERT' OR (NEW.space_id, NEW.feature_id) IS DISTINCT FROM (OLD.space_id, OLD.feature_id) THEN
            -- Create a new row version so an editor with an older snapshot cannot miss this reference.
            EXECUTE format('UPDATE %I.%I SET handler_version = handler_version WHERE space_id = $1 AND id = $2', TG_TABLE_SCHEMA, TG_ARGV[1])
                USING NEW.space_id, NEW.feature_id;
        END IF;
        RETURN NEW;
    END
    $$;

    CREATE TRIGGER trf_guard_plan_term BEFORE INSERT OR UPDATE OR DELETE ON trf_plan_terms
        FOR EACH ROW EXECUTE FUNCTION trf_guard_plan_term(trf_plan_versions, trf_features);

    CREATE FUNCTION trf_guard_plan_truncate() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
    BEGIN
        RAISE EXCEPTION 'Catalog history cannot be truncated' USING ERRCODE = '55000';
    END
    $$;

    CREATE TRIGGER trf_guard_plan_truncate BEFORE TRUNCATE ON trf_plan_terms
        FOR EACH STATEMENT EXECUTE FUNCTION trf_guard_plan_truncate();

    CREATE FUNCTION trf_guard_feature_definition() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
    DECLARE
        referenced boolean;
    BEGIN
        EXECUTE format('SELECT EXISTS (SELECT 1 FROM %1$I.%2$I WHERE space_id = $1 AND feature_id = $2)
            OR EXISTS (SELECT 1 FROM %1$I.%3$I WHERE space_id = $1 AND feature_id = $2)', TG_TABLE_SCHEMA, TG_ARGV[0], TG_ARGV[1])
            INTO referenced USING OLD.space_id, OLD.id;
        IF referenced THEN
            RAISE EXCEPTION 'Referenced feature definitions are immutable' USING ERRCODE = '55000';
        END IF;
        RETURN NEW;
    END
    $$;

    CREATE TRIGGER trf_guard_feature_definition BEFORE UPDATE ON trf_features
        FOR EACH ROW WHEN (OLD.* IS DISTINCT FROM NEW.*)
        EXECUTE FUNCTION trf_guard_feature_definition(trf_plan_terms, trf_overrides);

    CREATE FUNCTION trf_lock_override_feature() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
    BEGIN
        -- Serialize new override references with feature definition edits as for plan terms.
        EXECUTE format('UPDATE %I.%I SET handler_version = handler_version WHERE space_id = $1 AND id = $2', TG_TABLE_SCHEMA, TG_ARGV[0])
            USING NEW.space_id, NEW.feature_id;
        RETURN NEW;
    END
    $$;

    CREATE TRIGGER trf_lock_override_feature BEFORE INSERT OR UPDATE OF space_id, feature_id ON trf_overrides
        FOR EACH ROW EXECUTE FUNCTION trf_lock_override_feature(trf_features);
    SQL;
