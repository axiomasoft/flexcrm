<?php

declare(strict_types=1);

return <<<'SQL'
    ALTER TABLE trf_stream_windows
        ADD COLUMN sealed_out_through numeric(38,0) CHECK (sealed_out_through >= 0),
        ADD COLUMN input_watermark_at timestamptz CHECK (input_watermark_at >= ends_at);

    CREATE TABLE trf_window_sources (
        space_id uuid NOT NULL,
        window_id uuid NOT NULL,
        input_partition text NOT NULL CHECK (input_partition <> ''),
        source_ref jsonb NOT NULL,
        PRIMARY KEY (space_id, input_partition),
        UNIQUE (space_id, window_id, input_partition, source_ref),
        FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id)
    );

    CREATE TABLE trf_source_inputs (
        space_id uuid NOT NULL,
        window_id uuid NOT NULL,
        input_partition text NOT NULL CHECK (input_partition <> ''),
        source_ref jsonb NOT NULL,
        source_seq numeric(38,0) NOT NULL CHECK (source_seq > 0),
        input_digest text NOT NULL CHECK (input_digest ~ '^[0-9a-f]{64}$'),
        fact_revision_id uuid,
        gauge_sample_id uuid,
        outcome text NOT NULL CHECK (outcome <> ''),
        PRIMARY KEY (space_id, input_partition, source_seq),
        FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id),
        FOREIGN KEY (space_id, window_id, input_partition, source_ref)
            REFERENCES trf_window_sources(space_id, window_id, input_partition, source_ref),
        FOREIGN KEY (space_id, fact_revision_id) REFERENCES trf_usage_revisions(space_id, id),
        CHECK (num_nonnulls(fact_revision_id, gauge_sample_id) <= 1)
    );

    CREATE UNIQUE INDEX trf_source_inputs_fact ON trf_source_inputs (space_id, window_id, fact_revision_id)
        WHERE fact_revision_id IS NOT NULL;

    CREATE TABLE trf_source_attestations (
        space_id uuid NOT NULL,
        window_id uuid NOT NULL,
        input_partition text NOT NULL CHECK (input_partition <> ''),
        source_ref jsonb NOT NULL,
        generation integer NOT NULL CHECK (generation > 0),
        first_seq numeric(38,0),
        last_seq numeric(38,0),
        count numeric(38,0) NOT NULL,
        digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
        watermark timestamptz NOT NULL,
        repair_ref jsonb,
        PRIMARY KEY (space_id, window_id, input_partition, generation),
        FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id),
        FOREIGN KEY (space_id, window_id, input_partition, source_ref)
            REFERENCES trf_window_sources(space_id, window_id, input_partition, source_ref),
        CHECK ((count = 0 AND first_seq IS NULL AND last_seq IS NULL)
            OR (count > 0 AND first_seq IS NOT NULL AND last_seq IS NOT NULL
                AND first_seq > 0 AND count = last_seq - first_seq + 1))
    );

    CREATE TABLE trf_outbox_sequences (
        space_id uuid NOT NULL,
        window_id uuid NOT NULL,
        out_through numeric(38,0) NOT NULL DEFAULT 0 CHECK (out_through >= 0),
        PRIMARY KEY (space_id, window_id),
        FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id)
    );

    CREATE TABLE trf_outbox (
        space_id uuid NOT NULL,
        id uuid NOT NULL,
        window_id uuid NOT NULL,
        out_seq numeric(38,0) NOT NULL CHECK (out_seq > 0),
        line_key text NOT NULL,
        source_ref jsonb NOT NULL,
        fact_id text NOT NULL CHECK (fact_id = line_key),
        export_revision numeric(38,0) NOT NULL CHECK (export_revision > 0),
        usage_revision_id uuid NOT NULL,
        mapping_ref text NOT NULL,
        quantity numeric(38,0) NOT NULL CHECK (quantity >= 0),
        payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object'),
        digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
        ack_digest text CHECK (ack_digest ~ '^[0-9a-f]{64}$'),
        ack_receipt text CHECK (ack_receipt <> ''),
        ack_conflicted boolean NOT NULL DEFAULT false,
        CHECK ((ack_digest IS NULL) = (ack_receipt IS NULL)),
        CHECK (ack_conflicted OR ack_digest IS NULL OR ack_digest = digest),
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, window_id, out_seq),
        UNIQUE (space_id, source_ref, fact_id, export_revision),
        FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id),
        FOREIGN KEY (space_id, usage_revision_id) REFERENCES trf_usage_revisions(space_id, id)
    );

    CREATE INDEX trf_outbox_window_lines ON trf_outbox (space_id, window_id, line_key, export_revision DESC);

    CREATE TABLE trf_window_manifests (
        space_id uuid NOT NULL,
        window_id uuid NOT NULL,
        generation integer NOT NULL CHECK (generation > 0),
        prior_digest text CHECK (prior_digest ~ '^[0-9a-f]{64}$'),
        zero_billable boolean NOT NULL,
        bills_count numeric(38,0) NOT NULL CHECK (bills_count >= 0 AND bills_count <= out_through),
        out_through numeric(38,0) NOT NULL,
        effective_revisions_digest text NOT NULL CHECK (effective_revisions_digest ~ '^[0-9a-f]{64}$'),
        digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
        payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object'),
        PRIMARY KEY (space_id, window_id, generation),
        FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id),
        CHECK ((generation = 1) = (prior_digest IS NULL)),
        CHECK (zero_billable = (out_through = 0))
    );

    CREATE FUNCTION trf_guard_source_attestation_update() RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
    DECLARE published_generation integer;
    BEGIN
        SELECT CASE WHEN sealed_out_through IS NOT NULL THEN generation ELSE 0 END INTO STRICT published_generation
            FROM trf_stream_windows WHERE space_id = OLD.space_id AND id = OLD.window_id FOR NO KEY UPDATE;
        IF OLD.generation <> published_generation + 1
            OR ROW(OLD.space_id, OLD.window_id, OLD.input_partition, OLD.generation, OLD.source_ref)
                IS DISTINCT FROM ROW(NEW.space_id, NEW.window_id, NEW.input_partition, NEW.generation, NEW.source_ref)
            OR NEW.last_seq IS NULL OR NEW.watermark < OLD.watermark
            OR (OLD.last_seq IS NOT NULL AND (NEW.first_seq IS DISTINCT FROM OLD.first_seq OR NEW.last_seq <= OLD.last_seq)) THEN
            RAISE EXCEPTION 'Only a pending source attestation can extend its range' USING ERRCODE = '55000';
        END IF;
        RETURN NEW;
    END;
    $$;

    CREATE TRIGGER trf_window_sources_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_window_sources
        FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();

    CREATE TRIGGER trf_source_inputs_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_source_inputs
        FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();

    CREATE FUNCTION trf_guard_outbox_ack() RETURNS trigger
        LANGUAGE plpgsql SET search_path = pg_catalog, entitlements, pg_temp AS $$
    BEGIN
        IF TG_OP = 'INSERT' THEN
            IF NEW.ack_digest IS NOT NULL OR NEW.ack_receipt IS NOT NULL OR NEW.ack_conflicted THEN
                RAISE EXCEPTION 'Outbox delivery evidence must follow publication' USING ERRCODE = '55000';
            END IF;
        ELSIF (to_jsonb(NEW) - ARRAY['ack_digest', 'ack_receipt', 'ack_conflicted'])
                  IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['ack_digest', 'ack_receipt', 'ack_conflicted'])
            OR (OLD.ack_conflicted AND NOT NEW.ack_conflicted)
            OR (OLD.ack_receipt IS NOT NULL AND (OLD.ack_digest, OLD.ack_receipt)
                IS DISTINCT FROM (NEW.ack_digest, NEW.ack_receipt)) THEN
            RAISE EXCEPTION 'Outbox lines and their recorded acknowledgements are immutable' USING ERRCODE = '55000';
        END IF;
        RETURN NEW;
    END;
    $$;

    CREATE TRIGGER trf_outbox_guard_ack BEFORE INSERT OR UPDATE ON trf_outbox
        FOR EACH ROW EXECUTE FUNCTION trf_guard_outbox_ack();

    CREATE TRIGGER trf_outbox_immutable BEFORE DELETE OR TRUNCATE ON trf_outbox
        FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();

    CREATE TRIGGER trf_window_manifests_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_window_manifests
        FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();

    CREATE TRIGGER trf_source_attestations_extend BEFORE UPDATE ON trf_source_attestations
        FOR EACH ROW EXECUTE FUNCTION trf_guard_source_attestation_update();
    CREATE TRIGGER trf_source_attestations_immutable BEFORE DELETE OR TRUNCATE ON trf_source_attestations
        FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
    SQL;
