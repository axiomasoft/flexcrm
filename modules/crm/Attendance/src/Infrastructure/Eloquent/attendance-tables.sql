CREATE TABLE office_ops.att_production_calendar_years (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid,
    calendar_year smallint NOT NULL,
    workweek_days smallint NOT NULL CHECK (workweek_days IN (5,6)),
    workdays smallint NOT NULL CHECK (workdays BETWEEN 0 AND 366),
    shortened_days smallint NOT NULL CHECK (shortened_days BETWEEN 0 AND workdays),
    norm_40h_minutes integer NOT NULL CHECK (norm_40h_minutes >= 0),
    decree_number text NOT NULL,
    UNIQUE NULLS NOT DISTINCT (company_id, calendar_year, workweek_days)
);

CREATE TABLE office_ops.att_production_calendar_days (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid,
    work_date date NOT NULL,
    workweek_days smallint NOT NULL CHECK (workweek_days IN (5,6)),
    day_kind text NOT NULL CHECK (day_kind IN ('workday','weekend','federal_holiday','regional_holiday',
        'transferred_weekend','transferred_workday','pre_holiday')),
    pre_holiday boolean NOT NULL DEFAULT false,
    norm_40h_minutes smallint NOT NULL CHECK (norm_40h_minutes BETWEEN 0 AND 480),
    UNIQUE NULLS NOT DISTINCT (company_id, workweek_days, work_date)
);

CREATE TABLE office_ops.att_work_schedules (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    name varchar(160) NOT NULL,
    schedule_type text NOT NULL CHECK (schedule_type IN ('fixed','shift','summed','part_time')),
    control_mode text NOT NULL CHECK (control_mode IN ('both_marks','start_only')),
    workweek_days smallint NOT NULL CHECK (workweek_days IN (5,6)),
    weekly_norm_minutes smallint NOT NULL CHECK (weekly_norm_minutes BETWEEN 60 AND 2400 AND weekly_norm_minutes % 5 = 0),
    fte_bps smallint NOT NULL DEFAULT 10000 CHECK (fte_bps BETWEEN 1 AND 10000),
    accounting_period text CHECK (accounting_period IN ('month','quarter','year')),
    norm_reduction_policy text CHECK (norm_reduction_policy IN ('exclude_absences','calendar_norm')),
    summed_ot_method text CHECK (summed_ot_method IN ('period_total')),
    is_company_default boolean NOT NULL DEFAULT false,
    is_archived boolean NOT NULL DEFAULT false,
    CHECK (schedule_type <> 'summed' OR
        (accounting_period IS NOT NULL AND norm_reduction_policy IS NOT NULL AND summed_ot_method IS NOT NULL)),
    UNIQUE (company_id,id)
);

CREATE UNIQUE INDEX uq_att_active_default ON office_ops.att_work_schedules (company_id)
    WHERE is_company_default AND NOT is_archived;

CREATE TABLE office_ops.att_schedule_assignments (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    schedule_id uuid NOT NULL,
    target_kind text NOT NULL CHECK (target_kind IN ('user','department')),
    target_id uuid NOT NULL,
    effective_period daterange NOT NULL CHECK (NOT isempty(effective_period) AND NOT lower_inf(effective_period)),
    sout_hazard_class text CHECK (sout_hazard_class IN ('1','2','3.1','3.2','3.3','3.4','4')),
    FOREIGN KEY (company_id,schedule_id) REFERENCES office_ops.att_work_schedules (company_id,id) ON DELETE RESTRICT,
    EXCLUDE USING gist (company_id WITH =, target_kind WITH =, target_id WITH =, effective_period WITH &&)
);

CREATE TABLE office_ops.att_day_sessions (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    user_id uuid NOT NULL,
    schedule_id uuid NOT NULL,
    work_date date NOT NULL,
    status text NOT NULL DEFAULT 'open' CHECK (status IN ('open','auto_closed','pending_confirmation','confirmed','rejected')),
    control_mode text NOT NULL CHECK (control_mode IN ('both_marks','start_only')),
    workweek_days smallint NOT NULL CHECK (workweek_days IN (5,6)),
    scheduled_minutes smallint NOT NULL CHECK (scheduled_minutes BETWEEN 0 AND 960),
    sout_hazard_class text CHECK (sout_hazard_class IN ('1','2','3.1','3.2','3.3','3.4','4')),
    is_paused boolean NOT NULL DEFAULT false,
    started_at timestamptz NOT NULL,
    stopped_at timestamptz,
    auto_close_at timestamptz NOT NULL CHECK (auto_close_at = started_at + interval '16 hours'),
    grace_deadline_at timestamptz NOT NULL CHECK (grace_deadline_at = auto_close_at + interval '72 hours'),
    worked_minutes_total smallint NOT NULL DEFAULT 0 CHECK (worked_minutes_total BETWEEN 0 AND 1440),
    geo_zone_verdict text NOT NULL DEFAULT 'disabled' CHECK (geo_zone_verdict IN ('disabled','skipped_no_ack','acknowledged')),
    checkin_ip_masked inet CHECK (masklen(checkin_ip_masked) = CASE family(checkin_ip_masked) WHEN 4 THEN 24 ELSE 48 END
        AND checkin_ip_masked = network(checkin_ip_masked)::inet),
    raw_geo_nonce bytea,
    raw_geo_ciphertext bytea,
    raw_geo_purge_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK ((status = 'open') = (stopped_at IS NULL)),
    CHECK (stopped_at IS NULL OR stopped_at BETWEEN started_at AND auto_close_at),
    CHECK (NOT is_paused OR status = 'open'),
    CHECK ((raw_geo_ciphertext IS NULL AND raw_geo_nonce IS NULL AND raw_geo_purge_at IS NULL)
        OR (raw_geo_ciphertext IS NOT NULL AND raw_geo_nonce IS NOT NULL AND octet_length(raw_geo_nonce) = 24
            AND raw_geo_purge_at IS NOT NULL AND raw_geo_purge_at <= created_at + interval '24 hours'
            AND geo_zone_verdict = 'acknowledged')),
    CHECK (checkin_ip_masked IS NULL OR geo_zone_verdict = 'acknowledged'),
    UNIQUE (company_id,id),
    FOREIGN KEY (company_id,schedule_id) REFERENCES office_ops.att_work_schedules (company_id,id) ON DELETE RESTRICT
);

CREATE UNIQUE INDEX uq_att_open_session ON office_ops.att_day_sessions (company_id,user_id) WHERE status = 'open';
CREATE INDEX idx_att_sessions_work_date ON office_ops.att_day_sessions (company_id,work_date,user_id);

CREATE TABLE office_ops.att_day_pauses (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    session_id uuid NOT NULL,
    pause_kind text NOT NULL CHECK (pause_kind IN ('unpaid_meal_108','paid_special_109')),
    started_at timestamptz NOT NULL,
    ended_at timestamptz CHECK (ended_at >= started_at),
    FOREIGN KEY (company_id,session_id) REFERENCES office_ops.att_day_sessions (company_id,id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX uq_att_open_pause ON office_ops.att_day_pauses (session_id) WHERE ended_at IS NULL;

CREATE TABLE office_ops.att_correction_requests (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    session_id uuid NOT NULL,
    requested_by uuid NOT NULL,
    proposed_stop_at timestamptz NOT NULL,
    within_grace_window boolean NOT NULL,
    retroactive boolean NOT NULL DEFAULT false,
    status text NOT NULL DEFAULT 'requested' CHECK (status IN ('requested','approved','rejected')),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    decided_by uuid,
    FOREIGN KEY (company_id,session_id) REFERENCES office_ops.att_day_sessions (company_id,id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX uq_att_pending_correction ON office_ops.att_correction_requests (company_id,session_id)
    WHERE status = 'requested';

CREATE TABLE office_ops.att_absences (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    user_id uuid NOT NULL,
    kind text NOT NULL CHECK (kind IN ('vacation','additional_vacation','sick_leave','day_off','unpaid_leave','business_trip','truancy')),
    granularity text NOT NULL DEFAULT 'full_day' CHECK (granularity IN ('full_day','partial_day')),
    period daterange NOT NULL CHECK (NOT isempty(period) AND NOT lower_inf(period) AND NOT upper_inf(period)),
    status text NOT NULL DEFAULT 'requested' CHECK (status IN ('requested','approved','rejected','cancelled','superseded')),
    sick_leave_reason text CHECK (sick_leave_reason IN ('own_illness','child_care')),
    parent_absence_id uuid,
    restored_days_credit smallint NOT NULL DEFAULT 0 CHECK (restored_days_credit >= 0),
    document_ref uuid,
    CHECK ((kind = 'sick_leave') = (sick_leave_reason IS NOT NULL)),
    UNIQUE (company_id,id),
    FOREIGN KEY (company_id,parent_absence_id) REFERENCES office_ops.att_absences (company_id,id) ON DELETE RESTRICT,
    CONSTRAINT excl_att_absences_no_overlap EXCLUDE USING gist (company_id WITH =, user_id WITH =, period WITH &&)
        WHERE (status = 'approved')
);

CREATE TABLE office_ops.att_timesheet_daily (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    user_id uuid NOT NULL,
    work_date date NOT NULL,
    revision_no integer NOT NULL CHECK (revision_no >= 1),
    worked_minutes integer NOT NULL CHECK (worked_minutes >= 0),
    day_minutes integer NOT NULL CHECK (day_minutes >= 0),
    night_minutes integer NOT NULL CHECK (night_minutes >= 0),
    holiday_day_minutes integer NOT NULL CHECK (holiday_day_minutes >= 0),
    holiday_night_minutes integer NOT NULL CHECK (holiday_night_minutes >= 0),
    overtime_150_minutes integer NOT NULL DEFAULT 0 CHECK (overtime_150_minutes >= 0),
    overtime_200_minutes integer NOT NULL DEFAULT 0 CHECK (overtime_200_minutes >= 0),
    CONSTRAINT chk_att_ts_no_double_count CHECK (
        worked_minutes = day_minutes + night_minutes + holiday_day_minutes + holiday_night_minutes
        AND overtime_150_minutes + overtime_200_minutes <= day_minutes + night_minutes),
    UNIQUE (company_id,id),
    UNIQUE (company_id,user_id,work_date,revision_no)
);

CREATE TABLE office_ops.att_timesheet_daily_codes (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    timesheet_daily_id uuid NOT NULL,
    letter_code varchar(4) NOT NULL,
    numeric_code smallint NOT NULL,
    payable_minutes integer NOT NULL CHECK (payable_minutes >= 0 AND (numeric_code <> 30 OR payable_minutes = 0)),
    UNIQUE (timesheet_daily_id,letter_code),
    FOREIGN KEY (company_id,timesheet_daily_id) REFERENCES office_ops.att_timesheet_daily (company_id,id) ON DELETE RESTRICT
);

CREATE TABLE office_ops.att_timesheet_locks (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    period_start date NOT NULL CHECK (extract(day FROM period_start) = 1),
    revision_no integer NOT NULL CHECK (revision_no >= 1),
    is_correcting boolean GENERATED ALWAYS AS (revision_no > 1) STORED,
    locked_by uuid NOT NULL,
    locked_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    retention_policy text NOT NULL CHECK (retention_policy IN ('standard_5y','hazardous_50y')),
    snapshot_hash varchar(96) NOT NULL,
    snapshot jsonb NOT NULL,
    vaulter_ref uuid,
    UNIQUE (company_id,id),
    UNIQUE (company_id,period_start,revision_no)
);

CREATE TABLE office_ops.att_payroll_export_batches (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    timesheet_lock_id uuid NOT NULL,
    target_system text NOT NULL CHECK (target_system IN ('aifina','1c_zup_enterprisedata','1c_zup_xlsx')),
    target_drive_id uuid NOT NULL,
    target_folder_node_id uuid NOT NULL,
    operation_id uuid NOT NULL UNIQUE,
    requested_by uuid NOT NULL,
    render_job_id uuid,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id,timesheet_lock_id,target_system,target_drive_id,target_folder_node_id,requested_by),
    FOREIGN KEY (company_id,timesheet_lock_id) REFERENCES office_ops.att_timesheet_locks (company_id,id) ON DELETE RESTRICT
);

CREATE TABLE office_ops.att_overtime_ytd_ledger (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    user_id uuid NOT NULL,
    calendar_year smallint NOT NULL,
    annual_cap_minutes integer NOT NULL CHECK (annual_cap_minutes IN (7200,14400)),
    overtime_150_minutes integer NOT NULL DEFAULT 0 CHECK (overtime_150_minutes BETWEEN 0 AND 7200),
    overtime_200_minutes integer NOT NULL DEFAULT 0 CHECK (overtime_200_minutes >= 0),
    ytd_overtime_total_minutes integer GENERATED ALWAYS AS (overtime_150_minutes + overtime_200_minutes) STORED,
    medical_exam_day_entitled boolean GENERATED ALWAYS AS (overtime_150_minutes + overtime_200_minutes > 7200) STORED,
    CHECK (overtime_150_minutes + overtime_200_minutes <= annual_cap_minutes),
    UNIQUE (company_id,user_id,calendar_year)
);

CREATE TABLE office_ops.att_task_timelog_summaries (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    timelog_id uuid NOT NULL,
    task_id uuid NOT NULL,
    user_id uuid NOT NULL,
    logged_seconds integer NOT NULL CHECK (logged_seconds >= 0),
    logged_at timestamptz NOT NULL,
    UNIQUE (company_id,timelog_id)
);

CREATE TABLE office_ops.att_tenant_compliance_settings (
    company_id uuid PRIMARY KEY,
    geo_ip_control_enabled boolean NOT NULL DEFAULT false,
    collective_agreement_240h_enabled boolean NOT NULL DEFAULT false,
    lna_policy_version varchar(120),
    lna_document_ref uuid,
    lna_disclaimer_accepted_by uuid,
    lna_disclaimer_accepted_at timestamptz,
    rkn_notification_confirmed_at timestamptz,
    CONSTRAINT chk_att_compliance_lna_required CHECK (NOT geo_ip_control_enabled OR
        (lna_policy_version IS NOT NULL AND length(btrim(lna_policy_version)) > 0 AND lna_document_ref IS NOT NULL
        AND lna_disclaimer_accepted_by IS NOT NULL AND lna_disclaimer_accepted_at IS NOT NULL
        AND rkn_notification_confirmed_at IS NOT NULL))
);

CREATE TABLE office_ops.att_employee_lna_acks (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    user_id uuid NOT NULL,
    lna_policy_version varchar(120) NOT NULL,
    acknowledged_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    revoked_at timestamptz CHECK (revoked_at >= acknowledged_at),
    UNIQUE (company_id,user_id,lna_policy_version)
);

CREATE FUNCTION office_ops.att_require_session_transition() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, office_ops, pg_temp AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'open' THEN
            RAISE EXCEPTION 'att_state_machine_required' USING ERRCODE = '42501';
        END IF;
    ELSIF NEW.status IS DISTINCT FROM OLD.status
        AND NULLIF(pg_catalog.current_setting('flexcrm.att_day_fsm_token', true), '') IS NULL THEN
        RAISE EXCEPTION 'att_state_machine_required' USING ERRCODE = '42501';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER trg_att_require_session_transition BEFORE INSERT OR UPDATE OF status ON office_ops.att_day_sessions
FOR EACH ROW EXECUTE FUNCTION office_ops.att_require_session_transition();
