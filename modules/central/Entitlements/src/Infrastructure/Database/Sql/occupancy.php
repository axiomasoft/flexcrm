<?php

declare(strict_types=1);

return <<<'SQL'
    ALTER TABLE trf_stream_windows
        ADD COLUMN series_revision_digest text CHECK (series_revision_digest ~ '^[0-9a-f]{64}$');

    CREATE TABLE trf_seat_allocations (
        space_id uuid NOT NULL,
        id uuid NOT NULL,
        pool_id uuid NOT NULL,
        member_ref jsonb NOT NULL,
        acquired_at timestamptz NOT NULL,
        released_at timestamptz,
        acquire_key text NOT NULL CHECK (acquire_key <> ''),
        release_key text CHECK (release_key <> ''),
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, pool_id, id),
        FOREIGN KEY (space_id, pool_id) REFERENCES trf_pool_balances(space_id, pool_id),
        CHECK ((released_at IS NULL) = (release_key IS NULL)),
        CHECK (released_at >= acquired_at)
    );

    CREATE UNIQUE INDEX trf_seat_active_member ON trf_seat_allocations(space_id, pool_id, member_ref)
        WHERE released_at IS NULL;

    ALTER TABLE trf_movements ADD CONSTRAINT trf_movement_seat
        FOREIGN KEY (space_id, pool_id, seat_id) REFERENCES trf_seat_allocations(space_id, pool_id, id),
        ADD CONSTRAINT trf_movement_seat_pool
        CHECK (seat_id IS NULL OR (pool_id IS NOT NULL AND grant_id IS NULL));

    ALTER TABLE trf_source_inputs ADD CONSTRAINT trf_input_gauge_position
        UNIQUE (space_id, input_partition, source_seq, gauge_sample_id),
        ADD CONSTRAINT trf_input_gauge_outcome CHECK ((outcome = 'gauge') = (gauge_sample_id IS NOT NULL));

    CREATE TABLE trf_gauge_samples (
        space_id uuid NOT NULL,
        id uuid NOT NULL,
        series_ref text NOT NULL CHECK (series_ref <> ''),
        meter_id uuid NOT NULL,
        sample_key text NOT NULL CHECK (sample_key <> ''),
        revision integer NOT NULL CHECK (revision > 0),
        predecessor_id uuid,
        predecessor_digest text,
        input_partition text NOT NULL,
        source_seq numeric(38,0) NOT NULL CHECK (source_seq > 0),
        observation_seq numeric(38,0) NOT NULL CHECK (observation_seq > 0 AND observation_seq <= source_seq),
        event_at timestamptz NOT NULL,
        state text NOT NULL,
        byte_level numeric(38,0),
        correction_ref jsonb,
        digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, series_ref, sample_key, revision),
        UNIQUE (space_id, series_ref, sample_key, event_at, id, digest),
        UNIQUE (space_id, input_partition, source_seq, id),
        FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id),
        FOREIGN KEY (space_id, series_ref, sample_key, event_at, predecessor_id, predecessor_digest)
            REFERENCES trf_gauge_samples(space_id, series_ref, sample_key, event_at, id, digest),
        FOREIGN KEY (space_id, input_partition, source_seq, id)
            REFERENCES trf_source_inputs(space_id, input_partition, source_seq, gauge_sample_id)
            DEFERRABLE INITIALLY DEFERRED,
        CHECK ((revision = 1 AND state = 'active' AND num_nonnulls(predecessor_id, predecessor_digest) = 0)
            OR (revision > 1 AND num_nonnulls(predecessor_id, predecessor_digest) = 2)),
        CHECK ((state = 'active' AND byte_level IS NOT NULL AND byte_level >= 0)
            OR (state = 'retracted' AND byte_level IS NULL))
    );

    CREATE UNIQUE INDEX trf_gauge_predecessor ON trf_gauge_samples(space_id, predecessor_id)
        WHERE predecessor_id IS NOT NULL;

    CREATE INDEX trf_gauge_event_order ON trf_gauge_samples(space_id, series_ref, event_at, source_seq);

    ALTER TABLE trf_source_inputs ADD CONSTRAINT trf_input_gauge_sample
        FOREIGN KEY (space_id, input_partition, source_seq, gauge_sample_id)
            REFERENCES trf_gauge_samples(space_id, input_partition, source_seq, id)
            DEFERRABLE INITIALLY DEFERRED;

    CREATE TRIGGER trf_gauge_samples_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_gauge_samples
        FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();

    CREATE TABLE trf_window_series (
        space_id uuid NOT NULL,
        window_id uuid NOT NULL,
        series_ref text NOT NULL CHECK (series_ref <> ''),
        meter_id uuid NOT NULL,
        source_ref jsonb NOT NULL,
        basis_ref text NOT NULL CHECK (basis_ref <> ''),
        metric text NOT NULL CHECK (metric IN ('time_weighted_avg', 'peak', 'latest')),
        dirty boolean NOT NULL DEFAULT true,
        revision_digest text CHECK (revision_digest ~ '^[0-9a-f]{64}$'),
        pending_input_windows jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(pending_input_windows) = 'array'),
        PRIMARY KEY (space_id, window_id, series_ref),
        FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id),
        FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id)
    );

    CREATE INDEX trf_window_series_lookup ON trf_window_series(space_id, series_ref, window_id);

    ALTER TABLE trf_pool_bindings ADD UNIQUE (space_id, id, meter_id);

    CREATE TABLE trf_pool_binding_pools (
        space_id uuid NOT NULL,
        binding_id uuid NOT NULL,
        priority integer NOT NULL CHECK (priority >= 0),
        pool_id uuid NOT NULL,
        meter_id uuid NOT NULL,
        PRIMARY KEY (space_id, binding_id, priority),
        UNIQUE (space_id, binding_id, pool_id),
        FOREIGN KEY (space_id, binding_id, meter_id) REFERENCES trf_pool_bindings(space_id, id, meter_id) ON DELETE CASCADE,
        FOREIGN KEY (space_id, pool_id, meter_id) REFERENCES trf_pools(space_id, id, meter_id)
    );

    CREATE INDEX trf_pool_binding_pools_lookup ON trf_pool_binding_pools (space_id, binding_id, priority, pool_id);

    CREATE TABLE trf_capacity_allocations (
        id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
        space_id uuid NOT NULL,
        pool_id uuid NOT NULL,
        holder_ref text NOT NULL CHECK (holder_ref <> ''),
        operation_key varchar(191) NOT NULL CHECK (operation_key <> ''),
        amount_minor numeric(38,0) NOT NULL CHECK (amount_minor > 0 AND amount_minor < 'Infinity'::numeric),
        version bigint NOT NULL DEFAULT 1 CHECK (version > 0),
        state text NOT NULL CHECK (state IN ('held', 'released')),
        released_operation_key varchar(191) CHECK (released_operation_key <> ''),
        created_at timestamptz NOT NULL DEFAULT now(),
        released_at timestamptz CHECK (released_at >= created_at),
        UNIQUE (space_id, pool_id, holder_ref, operation_key),
        FOREIGN KEY (space_id, pool_id) REFERENCES trf_pools (space_id, id),
        CHECK ((state = 'released') = (released_at IS NOT NULL)),
        CHECK ((state = 'released') = (released_operation_key IS NOT NULL))
    );

    CREATE UNIQUE INDEX trf_capacity_active_holder ON trf_capacity_allocations(space_id, pool_id, holder_ref)
        WHERE state = 'held';
    SQL;
