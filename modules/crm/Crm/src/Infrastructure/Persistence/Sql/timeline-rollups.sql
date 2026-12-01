CREATE TABLE crm.crm_activity_rollups (
    company_id uuid NOT NULL, entity_type varchar(32) COLLATE "C" NOT NULL, entity_id uuid NOT NULL,
    total_activities int NOT NULL, open_activities int NOT NULL, overdue_activities int NOT NULL,
    last_activity_at timestamptz, next_activity_at timestamptz, last_inbound_at timestamptz, last_outbound_at timestamptz,
    PRIMARY KEY (company_id, entity_type, entity_id)
);

CREATE TABLE crm.crm_deal_metrics_daily (
    company_id uuid NOT NULL, metric_date date NOT NULL, pipeline_id uuid NOT NULL, source_id uuid NOT NULL,
    base_currency char(3) NOT NULL, deals_created int NOT NULL, deals_won int NOT NULL, deals_lost int NOT NULL,
    won_amount_base_minor bigint NOT NULL, lost_amount_base_minor bigint NOT NULL, avg_cycle_seconds int,
    PRIMARY KEY (company_id, metric_date, pipeline_id, source_id)
);

CREATE INDEX crm_deal_metrics_daily_date_idx ON crm.crm_deal_metrics_daily USING brin (metric_date);

CREATE TABLE crm.crm_owner_pipeline_daily (
    company_id uuid NOT NULL, metric_date date NOT NULL, pipeline_id uuid NOT NULL, stage_id uuid NOT NULL,
    owner_id uuid NOT NULL, base_currency char(3) NOT NULL, open_count int NOT NULL,
    open_amount_base_minor bigint NOT NULL, weighted_amount_base_minor bigint NOT NULL, avg_dwell_seconds bigint NOT NULL,
    PRIMARY KEY (company_id, metric_date, pipeline_id, stage_id, owner_id)
);

CREATE TABLE crm.crm_conversion_funnel_daily (
    company_id uuid NOT NULL, metric_date date NOT NULL, pipeline_id uuid NOT NULL,
    flow_mode varchar(8) NOT NULL CHECK (flow_mode IN ('direct','via_lead')),
    stage_id uuid NOT NULL, entered_count int NOT NULL, advanced_count int NOT NULL, dropped_count int NOT NULL,
    median_dwell_sec bigint,
    PRIMARY KEY (company_id, metric_date, pipeline_id, flow_mode, stage_id)
);

CREATE TABLE crm.crm_rotten_queue (
    company_id uuid NOT NULL, deal_id uuid NOT NULL, pipeline_id uuid NOT NULL, stage_id uuid NOT NULL,
    owner_id uuid NOT NULL, owner_department_id uuid, rotten_since timestamptz NOT NULL,
    severity varchar(8) NOT NULL CHECK (severity IN ('warning','critical')),
    reason_code varchar(32) NOT NULL, overdue_hours int NOT NULL CHECK (overdue_hours >= 0),
    snoozed_until timestamptz, detected_at timestamptz NOT NULL,
    PRIMARY KEY (company_id, deal_id),
    FOREIGN KEY (company_id, deal_id) REFERENCES crm.crm_deals (company_id, id) ON DELETE CASCADE
);

CREATE INDEX crm_rotten_queue_owner_idx ON crm.crm_rotten_queue (company_id, owner_id, rotten_since);

CREATE TABLE crm.crm_forecast_rollup (
    company_id uuid NOT NULL, snapshot_date date NOT NULL,
    period_type varchar(8) NOT NULL CHECK (period_type IN ('month','quarter')), period_start date NOT NULL,
    pipeline_id uuid NOT NULL, owner_id uuid NOT NULL, forecast_category varchar(16) NOT NULL,
    base_currency char(3) NOT NULL, deal_count int NOT NULL,
    unweighted_base_minor bigint NOT NULL, weighted_base_minor bigint NOT NULL,
    is_final_eod boolean NOT NULL, computed_at timestamptz NOT NULL,
    PRIMARY KEY (company_id, snapshot_date, period_type, period_start, pipeline_id, owner_id, forecast_category)
);

CREATE TABLE crm.crm_health_overrides (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(), company_id uuid NOT NULL,
    crm_company_id uuid NOT NULL,
    override_score smallint CHECK (override_score BETWEEN 0 AND 100),
    override_band varchar(8) CHECK (override_band IN ('healthy','watch','at_risk')),
    reason text NOT NULL, author_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    expires_at timestamptz NOT NULL, revoked_at timestamptz, revoked_by uuid,
    UNIQUE (company_id, crm_company_id, id),
    FOREIGN KEY (company_id, crm_company_id) REFERENCES crm.crm_companies (company_id, id) ON DELETE CASCADE,
    CHECK (override_score IS NOT NULL OR override_band IS NOT NULL),
    CHECK (expires_at > created_at AND expires_at <= created_at + interval '90 days')
);

CREATE INDEX crm_health_overrides_active_idx ON crm.crm_health_overrides
    (company_id, crm_company_id, expires_at) WHERE revoked_at IS NULL;

CREATE TABLE crm.crm_account_health (
    company_id uuid NOT NULL, crm_company_id uuid NOT NULL,
    computed_score smallint NOT NULL CHECK (computed_score BETWEEN 0 AND 100),
    engagement_score smallint NOT NULL CHECK (engagement_score BETWEEN 0 AND 100),
    pipeline_velocity_score smallint NOT NULL CHECK (pipeline_velocity_score BETWEEN 0 AND 100),
    service_friction_score smallint NOT NULL CHECK (service_friction_score BETWEEN 0 AND 100),
    commercial_payment_score smallint NOT NULL CHECK (commercial_payment_score BETWEEN 0 AND 100),
    effective_score smallint NOT NULL CHECK (effective_score BETWEEN 0 AND 100),
    effective_band varchar(8) NOT NULL CHECK (effective_band IN ('healthy','watch','at_risk')),
    active_override_id uuid, factors_jsonb jsonb NOT NULL DEFAULT '{}', computed_at timestamptz NOT NULL,
    PRIMARY KEY (company_id, crm_company_id),
    FOREIGN KEY (company_id, crm_company_id) REFERENCES crm.crm_companies (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, crm_company_id, active_override_id)
        REFERENCES crm.crm_health_overrides (company_id, crm_company_id, id)
);
