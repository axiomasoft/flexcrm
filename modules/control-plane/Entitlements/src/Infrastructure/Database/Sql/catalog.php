<?php

declare(strict_types=1);

return <<<'SQL'
    CREATE TABLE trf_spaces (
        id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
        seller_namespace text NOT NULL,
        seller_type text NOT NULL,
        seller_external_id text NOT NULL,
        environment text NOT NULL,
        namespace text NOT NULL,
        space_key text NOT NULL,
        policy_epoch bigint NOT NULL DEFAULT 0 CHECK (policy_epoch >= 0),
        last_policy_recorded_at timestamptz(6),
        UNIQUE (seller_namespace, seller_type, seller_external_id, environment, namespace, space_key)
    );

    CREATE FUNCTION trf_ref_key(ref_value jsonb) RETURNS text
        LANGUAGE sql IMMUTABLE STRICT
        SET search_path = pg_catalog, pg_temp
        RETURN CASE WHEN jsonb_typeof(ref_value -> 'namespace') = 'string' AND ref_value ->> 'namespace' <> ''
            AND jsonb_typeof(ref_value -> 'type') = 'string' AND ref_value ->> 'type' <> ''
            AND jsonb_typeof(ref_value -> 'external_id') = 'string' AND ref_value ->> 'external_id' <> ''
            THEN jsonb_object(
                ARRAY['namespace', 'type', 'external_id'],
                ARRAY[ref_value ->> 'namespace', ref_value ->> 'type', ref_value ->> 'external_id']
            )::text
        END;

    CREATE TABLE trf_commands (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        source_ref jsonb NOT NULL,
        source_key text GENERATED ALWAYS AS (trf_ref_key(source_ref)) STORED,
        command_kind text NOT NULL,
        operation_key text NOT NULL,
        input_digest text NOT NULL,
        digest_version integer NOT NULL DEFAULT 1,
        result_code text NOT NULL CHECK (result_code IN ('succeeded', 'rejected', 'idempotency_conflict', 'busy')),
        result_ref text,
        result_body jsonb NOT NULL DEFAULT '{}',
        recorded_at timestamptz NOT NULL,
        policy_epoch bigint CHECK (policy_epoch > 0),
        PRIMARY KEY (space_id, source_key, command_kind, operation_key)
    );

    CREATE UNIQUE INDEX trf_commands_policy_epoch
        ON trf_commands (space_id, policy_epoch) WHERE policy_epoch IS NOT NULL;

    CREATE INDEX trf_commands_policy_time
        ON trf_commands (space_id, recorded_at, policy_epoch) WHERE policy_epoch IS NOT NULL;

    CREATE TABLE trf_authority_heads (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        authority_ref jsonb NOT NULL,
        stream_scope_ref jsonb NOT NULL,
        authority_key text GENERATED ALWAYS AS (trf_ref_key(authority_ref)) STORED,
        stream_scope_key text GENERATED ALWAYS AS (trf_ref_key(stream_scope_ref)) STORED,
        head_kind text NOT NULL CHECK (head_kind IN ('stream', 'subject')),
        scope_key text NOT NULL,
        epoch bigint NOT NULL CHECK (epoch >= 0),
        observed_through bigint NOT NULL CHECK (observed_through >= 0),
        stream_gap boolean NOT NULL,
        blocked boolean NOT NULL,
        proof_policy_version text NOT NULL,
        PRIMARY KEY (space_id, authority_key, stream_scope_key, head_kind, scope_key)
    );

    CREATE TABLE trf_plans (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        id uuid NOT NULL,
        plan_key text NOT NULL,
        family_key text NOT NULL,
        title text NOT NULL,
        retired_at timestamptz,
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, plan_key)
    );

    CREATE INDEX trf_plans_family ON trf_plans (space_id, family_key, plan_key);

    CREATE TABLE trf_features (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        id uuid NOT NULL,
        feature_key text NOT NULL,
        definition_version integer NOT NULL CHECK (definition_version > 0),
        kind text NOT NULL CHECK (kind IN ('boolean', 'metered')),
        requires_context boolean NOT NULL,
        handler_id text NOT NULL,
        handler_version text NOT NULL,
        config_schema_ref jsonb NOT NULL,
        config_schema_version text NOT NULL,
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, feature_key, definition_version),
        UNIQUE (space_id, id, feature_key)
    );

    CREATE TABLE trf_plan_versions (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        id uuid NOT NULL,
        plan_id uuid NOT NULL,
        version integer NOT NULL CHECK (version > 0),
        state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'published', 'retired')),
        draft_revision integer NOT NULL DEFAULT 1 CHECK (draft_revision > 0),
        draft_token uuid NOT NULL,
        base_version_id uuid,
        terms_digest text,
        published_at timestamptz,
        published_by jsonb,
        retired_at timestamptz,
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, plan_id, version),
        FOREIGN KEY (space_id, plan_id) REFERENCES trf_plans (space_id, id) ON DELETE RESTRICT,
        FOREIGN KEY (space_id, base_version_id) REFERENCES trf_plan_versions (space_id, id) ON DELETE RESTRICT,
        CHECK (base_version_id IS DISTINCT FROM id),
        CHECK (
            (state = 'draft' AND terms_digest IS NULL AND published_at IS NULL AND published_by IS NULL AND retired_at IS NULL)
            OR (state IN ('published', 'retired') AND terms_digest ~ '^[0-9a-f]{64}$' AND terms_digest IS NOT NULL
                AND published_at IS NOT NULL AND published_by IS NOT NULL
                AND ((state = 'published' AND retired_at IS NULL) OR (state = 'retired' AND retired_at >= published_at AND retired_at IS NOT NULL)))
        )
    );

    CREATE TABLE trf_plan_terms (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        id uuid NOT NULL,
        version_id uuid NOT NULL,
        feature_id uuid NOT NULL,
        feature_key text NOT NULL,
        rule_state text NOT NULL CHECK (rule_state IN ('denied', 'enabled', 'limited', 'unlimited')),
        limit_minor numeric(38, 0),
        meter_policy_ref jsonb,
        params_json jsonb CHECK (jsonb_typeof(params_json) = 'object'),
        schema_version text,
        override_policy text NOT NULL CHECK (override_policy IN ('forbidden', 'narrow_only', 'allowed')),
        origin_version_id uuid NOT NULL,
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, version_id, feature_key),
        FOREIGN KEY (space_id, feature_id, feature_key) REFERENCES trf_features (space_id, id, feature_key) ON DELETE RESTRICT,
        FOREIGN KEY (space_id, version_id) REFERENCES trf_plan_versions (space_id, id) ON DELETE RESTRICT,
        FOREIGN KEY (space_id, origin_version_id) REFERENCES trf_plan_versions (space_id, id) ON DELETE RESTRICT,
        CHECK (
            (rule_state = 'limited' AND limit_minor IS NOT NULL AND limit_minor >= 0 AND limit_minor < 'Infinity'::numeric)
            OR (rule_state IN ('denied', 'enabled', 'unlimited') AND limit_minor IS NULL)
        )
    );

    CREATE INDEX trf_plan_terms_feature ON trf_plan_terms (space_id, feature_id, version_id);

    CREATE TABLE trf_assignments (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        id uuid NOT NULL,
        assignment_key text NOT NULL,
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, assignment_key)
    );

    CREATE TABLE trf_assignment_revisions (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        id uuid NOT NULL,
        assignment_id uuid NOT NULL,
        revision integer NOT NULL CHECK (revision > 0),
        segment integer NOT NULL CHECK (segment > 0),
        subject_ref jsonb NOT NULL,
        subject_key text GENERATED ALWAYS AS (trf_ref_key(subject_ref)) STORED NOT NULL,
        service_context text,
        context_key text GENERATED ALWAYS AS (coalesce(service_context, '')) STORED NOT NULL,
        slot text NOT NULL,
        plan_version_id uuid NOT NULL,
        agreement_ref jsonb,
        agreement_revision text,
        component_ref jsonb,
        priority integer NOT NULL DEFAULT 0,
        funding_mode text NOT NULL CHECK (funding_mode IN ('none', 'direct', 'self_pay')),
        included_basis_ref jsonb,
        overage_basis_ref jsonb,
        payer_ref jsonb,
        valid tstzrange NOT NULL,
        known int8range NOT NULL,
        closed_by_revision integer CHECK (closed_by_revision > revision),
        recorded_at timestamptz NOT NULL,
        evidence_ref jsonb NOT NULL,
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, assignment_id, revision, segment),
        FOREIGN KEY (space_id, assignment_id) REFERENCES trf_assignments (space_id, id) ON DELETE RESTRICT,
        FOREIGN KEY (space_id, plan_version_id) REFERENCES trf_plan_versions (space_id, id) ON DELETE RESTRICT,
        CHECK (service_context <> ''),
        CHECK (NOT isempty(valid) AND lower_inc(valid) AND isfinite(lower(valid))
            AND NOT upper_inc(valid) AND (upper_inf(valid) OR isfinite(upper(valid)))),
        CHECK (NOT isempty(known) AND lower(known) IS NOT NULL AND lower(known) > 0),
        CHECK (funding_mode <> 'none' OR (agreement_ref IS NULL AND agreement_revision IS NULL
            AND component_ref IS NULL AND included_basis_ref IS NULL AND overage_basis_ref IS NULL AND payer_ref IS NULL)),
        CHECK ((overage_basis_ref IS NULL AND payer_ref IS NULL)
            OR (trf_ref_key(overage_basis_ref) IS NOT NULL AND trf_ref_key(payer_ref) IS NOT NULL)),
        EXCLUDE USING gist (space_id WITH =, subject_key WITH =, context_key WITH =,
            (CASE WHEN slot = 'plan' THEN 'base:plan' ELSE slot END) WITH =, valid WITH &&, known WITH &&)
    );

    CREATE TABLE trf_overrides (
        space_id uuid NOT NULL REFERENCES trf_spaces (id) ON DELETE RESTRICT,
        id uuid NOT NULL,
        override_key text NOT NULL,
        revision integer NOT NULL CHECK (revision > 0),
        segment integer NOT NULL CHECK (segment > 0),
        target_ref jsonb NOT NULL,
        target_key text GENERATED ALWAYS AS (trf_ref_key(target_ref)) STORED NOT NULL,
        service_context text,
        context_key text GENERATED ALWAYS AS (coalesce(service_context, '')) STORED NOT NULL,
        feature_id uuid NOT NULL,
        slot text GENERATED ALWAYS AS (CASE WHEN action = 'local_block' THEN action ELSE action || ':' || assignment_id::text END) STORED NOT NULL,
        priority integer NOT NULL DEFAULT 0,
        assignment_id uuid,
        action text NOT NULL CHECK (action IN ('local_block', 'narrow_limit', 'replace_rule')),
        value jsonb,
        authority_ref jsonb NOT NULL,
        evidence_ref jsonb NOT NULL,
        valid tstzrange NOT NULL,
        known int8range NOT NULL,
        closed_by_revision integer CHECK (closed_by_revision > revision),
        recorded_at timestamptz NOT NULL,
        PRIMARY KEY (space_id, id),
        UNIQUE (space_id, override_key, revision, segment),
        FOREIGN KEY (space_id, assignment_id) REFERENCES trf_assignments (space_id, id) ON DELETE RESTRICT,
        FOREIGN KEY (space_id, feature_id) REFERENCES trf_features (space_id, id) ON DELETE RESTRICT,
        CHECK (service_context <> ''),
        CHECK (NOT isempty(valid) AND lower_inc(valid) AND isfinite(lower(valid))
            AND NOT upper_inc(valid) AND (upper_inf(valid) OR isfinite(upper(valid)))),
        CHECK (NOT isempty(known) AND lower(known) IS NOT NULL AND lower(known) > 0),
        CHECK ((action = 'local_block' AND value IS NULL)
            OR (action <> 'local_block' AND assignment_id IS NOT NULL AND value IS NOT NULL)),
        EXCLUDE USING gist (space_id WITH =, target_key WITH =, context_key WITH =, feature_id WITH =,
            slot WITH =, priority WITH =, valid WITH &&, known WITH &&)
    );
    SQL;
