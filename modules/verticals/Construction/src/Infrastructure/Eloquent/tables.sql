CREATE TABLE vert_construction.cns_objects (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    code text NOT NULL,
    name text NOT NULL,
    object_kind text NOT NULL DEFAULT 'construction',
    status text NOT NULL DEFAULT 'draft',
    is_special_status_pp223 boolean NOT NULL DEFAULT false,
    is_hazardous_complex boolean NOT NULL DEFAULT false,
    crm_deal_id uuid,
    customer_crm_company_id uuid,
    vaulter_drive_id uuid,
    chatom_channel_id uuid,
    contract_amount_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (contract_amount_excl_vat_minor >= 0),
    default_vat_rate_bps smallint NOT NULL DEFAULT 2200 CHECK (default_vat_rate_bps IN (0,500,700,1000,2000,2200)),
    UNIQUE (company_id, code)
);

CREATE TABLE vert_construction.cns_wbs_nodes (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    path ext.ltree NOT NULL,
    cost_code text NOT NULL,
    cost_type text NOT NULL,
    budget_limit_minor bigint NOT NULL DEFAULT 0 CHECK (budget_limit_minor >= 0),
    FOREIGN KEY (company_id, object_id) REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, object_id, id)
);
CREATE INDEX idx_cns_wbs_nodes_path ON vert_construction.cns_wbs_nodes USING gist (company_id, object_id, path);

CREATE TABLE vert_construction.cns_intercompany_contracts (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    counterparty_l2_company_id uuid NOT NULL CHECK (counterparty_l2_company_id <> company_id),
    role_side text NOT NULL CHECK (role_side IN ('gc', 'subcontractor')),
    mirror_contract_id uuid,
    gc_service_fee_bps smallint NOT NULL DEFAULT 0 CHECK (gc_service_fee_bps BETWEEN 0 AND 5000),
    retention_bps smallint NOT NULL DEFAULT 0 CHECK (retention_bps BETWEEN 0 AND 5000),
    FOREIGN KEY (company_id, object_id) REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, object_id, id)
);

CREATE TABLE vert_construction.cns_estimates (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    estimate_code text NOT NULL,
    version_no integer NOT NULL DEFAULT 1 CHECK (version_no >= 1),
    method text NOT NULL CHECK (method IN ('bim_smr', 'bim_elements', 'rim')),
    normative_base text NOT NULL,
    status text NOT NULL DEFAULT 'draft' CHECK (status IN
        ('draft','imported','validating','validation_failed','validated','in_review','approved_immutable','rejected','superseded')),
    total_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (total_excl_vat_minor >= 0),
    total_vat_minor bigint NOT NULL DEFAULT 0 CHECK (total_vat_minor >= 0),
    total_incl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (total_incl_vat_minor = total_excl_vat_minor + total_vat_minor),
    vat_rate_bps smallint NOT NULL DEFAULT 2200 CHECK (vat_rate_bps IN (0,500,700,1000,2000,2200)),
    validation_report_json jsonb,
    legal_hold_id uuid,
    legal_hold_until timestamptz,
    FOREIGN KEY (company_id, object_id) REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, object_id, id),
    UNIQUE (company_id, object_id, estimate_code, version_no)
);
CREATE UNIQUE INDEX uq_cns_approved_estimate ON vert_construction.cns_estimates (company_id, object_id, estimate_code)
    WHERE status = 'approved_immutable';

CREATE TABLE vert_construction.cns_estimate_sections (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    estimate_id uuid NOT NULL,
    parent_section_id uuid CHECK (parent_section_id <> id),
    code text NOT NULL,
    sort_order integer NOT NULL DEFAULT 0,
    subtotal_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (subtotal_excl_vat_minor >= 0),
    FOREIGN KEY (company_id, estimate_id) REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, estimate_id, parent_section_id)
        REFERENCES vert_construction.cns_estimate_sections (company_id, estimate_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, estimate_id, id)
);

CREATE TABLE vert_construction.cns_estimate_items (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    estimate_id uuid NOT NULL,
    section_id uuid NOT NULL,
    wbs_node_id uuid,
    position_no integer NOT NULL CHECK (position_no >= 1),
    qty numeric(18,4) NOT NULL CHECK (qty >= 0 AND qty <> 'NaN'),
    approved_co_delta_qty numeric(18,4) NOT NULL DEFAULT 0 CHECK (approved_co_delta_qty <> 'NaN'),
    ozp_base_minor bigint NOT NULL DEFAULT 0 CHECK (ozp_base_minor >= 0),
    em_base_minor bigint NOT NULL DEFAULT 0 CHECK (em_base_minor >= 0),
    zpm_base_minor bigint NOT NULL DEFAULT 0 CHECK (zpm_base_minor BETWEEN 0 AND em_base_minor),
    mat_base_minor bigint NOT NULL DEFAULT 0 CHECK (mat_base_minor >= 0),
    ozp_cur_minor bigint NOT NULL DEFAULT 0 CHECK (ozp_cur_minor >= 0),
    em_cur_minor bigint NOT NULL DEFAULT 0 CHECK (em_cur_minor >= 0),
    zpm_cur_minor bigint NOT NULL DEFAULT 0 CHECK (zpm_cur_minor BETWEEN 0 AND em_cur_minor),
    mat_cur_minor bigint NOT NULL DEFAULT 0 CHECK (mat_cur_minor >= 0),
    direct_cur_minor bigint NOT NULL DEFAULT 0 CHECK (direct_cur_minor = ozp_cur_minor + em_cur_minor + mat_cur_minor),
    fot_cur_minor bigint NOT NULL DEFAULT 0 CHECK (fot_cur_minor = ozp_cur_minor + zpm_cur_minor),
    nr_cur_minor bigint NOT NULL DEFAULT 0 CHECK (nr_cur_minor >= 0),
    sp_cur_minor bigint NOT NULL DEFAULT 0 CHECK (sp_cur_minor >= 0),
    total_cur_minor bigint NOT NULL DEFAULT 0 CHECK (total_cur_minor = direct_cur_minor + nr_cur_minor + sp_cur_minor),
    CHECK (qty + approved_co_delta_qty >= 0),
    FOREIGN KEY (company_id, estimate_id, section_id)
        REFERENCES vert_construction.cns_estimate_sections (company_id, estimate_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, wbs_node_id) REFERENCES vert_construction.cns_wbs_nodes (company_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, estimate_id, id)
);

CREATE TABLE vert_construction.cns_estimate_resources (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    estimate_item_id uuid NOT NULL,
    resource_type text NOT NULL,
    ksr_code text NOT NULL,
    price_source text NOT NULL,
    norm_per_unit numeric(18,7) NOT NULL CHECK (norm_per_unit >= 0 AND norm_per_unit <> 'NaN'),
    qty_total numeric(18,7) NOT NULL CHECK (qty_total >= 0 AND qty_total <> 'NaN'),
    index_gosr numeric(18,7) CHECK (index_gosr > 0 AND index_gosr <> 'NaN'),
    ka_quote_date date,
    ka_supplier_inn text,
    FOREIGN KEY (company_id, estimate_item_id) REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT
);

CREATE TABLE vert_construction.cns_estimate_coefficients (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    estimate_id uuid NOT NULL,
    estimate_item_id uuid,
    apply_target text NOT NULL,
    factor_value numeric(18,7) NOT NULL CHECK (factor_value > 0 AND factor_value <> 'NaN'),
    legal_basis text NOT NULL,
    FOREIGN KEY (company_id, estimate_id) REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, estimate_id, estimate_item_id)
        REFERENCES vert_construction.cns_estimate_items (company_id, estimate_id, id) ON DELETE RESTRICT
);

CREATE TABLE vert_construction.cns_change_orders (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7() CHECK (id <> '00000000-0000-0000-0000-000000000000'),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    estimate_id uuid NOT NULL,
    co_number text NOT NULL,
    status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','in_approval','approved','rejected','cancelled')),
    delta_amount_excl_vat_minor bigint NOT NULL DEFAULT 0,
    item_deltas_json jsonb NOT NULL DEFAULT '{}',
    FOREIGN KEY (company_id, object_id, estimate_id)
        REFERENCES vert_construction.cns_estimates (company_id, object_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, estimate_id, co_number)
);

CREATE TABLE vert_construction.cns_requests (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    request_kind text NOT NULL CHECK (request_kind IN ('material','subcontract')),
    title text NOT NULL,
    status text NOT NULL DEFAULT 'draft',
    budget_checked boolean NOT NULL DEFAULT false,
    has_over_budget_items boolean NOT NULL DEFAULT false,
    commerz_order_id uuid,
    FOREIGN KEY (company_id, object_id) REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT
);

CREATE TABLE vert_construction.cns_request_items (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    request_id uuid NOT NULL,
    estimate_item_id uuid,
    description text NOT NULL,
    requested_qty numeric(18,4) NOT NULL CHECK (requested_qty > 0 AND requested_qty <> 'NaN'),
    fulfilled_qty numeric(18,4) NOT NULL DEFAULT 0 CHECK (fulfilled_qty BETWEEN 0 AND requested_qty),
    FOREIGN KEY (company_id, request_id) REFERENCES vert_construction.cns_requests (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, estimate_item_id) REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT
);

CREATE TABLE vert_construction.cns_work_orders (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    wbs_node_id uuid,
    intercompany_contract_id uuid,
    title text NOT NULL,
    assignee_kind text NOT NULL CHECK (assignee_kind IN ('own_crew','external_subcontractor','l2_holding_subcontractor')),
    contractor_crm_company_id uuid,
    status text NOT NULL DEFAULT 'draft' CHECK (status IN
        ('draft','in_review','approved','assigned','in_progress','submitted','accepted','rejected','cancelled')),
    subcontract_amount_minor bigint NOT NULL DEFAULT 0 CHECK (subcontract_amount_minor >= 0),
    tsk_task_id uuid,
    chatom_channel_id uuid,
    vaulter_photo_folder_id uuid,
    mirror_source_company_id uuid,
    mirror_source_work_order_id uuid,
    CHECK ((mirror_source_company_id IS NULL) = (mirror_source_work_order_id IS NULL)),
    CHECK (assignee_kind <> 'external_subcontractor' OR contractor_crm_company_id IS NOT NULL),
    CHECK (assignee_kind <> 'l2_holding_subcontractor' OR intercompany_contract_id IS NOT NULL),
    FOREIGN KEY (company_id, object_id) REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, object_id, wbs_node_id)
        REFERENCES vert_construction.cns_wbs_nodes (company_id, object_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, object_id, intercompany_contract_id)
        REFERENCES vert_construction.cns_intercompany_contracts (company_id, object_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, object_id, id),
    UNIQUE (company_id, mirror_source_company_id, mirror_source_work_order_id)
);

CREATE TABLE vert_construction.cns_subcontractor_access (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    work_order_id uuid NOT NULL,
    contractor_crm_company_id uuid NOT NULL,
    access_scope text NOT NULL CHECK (access_scope IN ('work_order_readonly','work_order_ks6a_log','work_order_ks2_submit')),
    granted_by uuid NOT NULL,
    expires_at timestamptz,
    revoked_at timestamptz,
    FOREIGN KEY (company_id, object_id) REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, object_id, work_order_id)
        REFERENCES vert_construction.cns_work_orders (company_id, object_id, id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX uq_cns_subcontractor_active ON vert_construction.cns_subcontractor_access
    (company_id, work_order_id, contractor_crm_company_id) WHERE revoked_at IS NULL;
CREATE INDEX idx_cns_subcontractor_objects ON vert_construction.cns_subcontractor_access
    (company_id, contractor_crm_company_id, object_id);

CREATE TABLE vert_construction.cns_works (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    work_order_id uuid NOT NULL,
    estimate_item_id uuid,
    contractor_crm_company_id uuid,
    work_date date NOT NULL,
    executed_qty numeric(18,4) NOT NULL CHECK (executed_qty > 0 AND executed_qty <> 'NaN'),
    qc_status text NOT NULL DEFAULT 'logged' CHECK (qc_status IN ('logged','verified_pto','rejected')),
    photo_node_ids uuid[] NOT NULL DEFAULT '{}',
    FOREIGN KEY (company_id, object_id, work_order_id)
        REFERENCES vert_construction.cns_work_orders (company_id, object_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, estimate_item_id) REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT
);

CREATE TABLE vert_construction.cns_ks_acts (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    estimate_id uuid NOT NULL,
    work_order_id uuid,
    contractor_crm_company_id uuid,
    act_number text NOT NULL,
    act_kind text NOT NULL CHECK (act_kind IN ('ks2','ks3','ks2_ks3_bundle')),
    act_direction text NOT NULL CHECK (act_direction IN ('client_outbound','subcontract_inbound','subcontract_outbound')),
    status text NOT NULL DEFAULT 'draft' CHECK (status IN
        ('draft','in_review','pending_sign','signed_locked','sent_edo','counterparty_signed','rejected','cancelled')),
    period_from date NOT NULL,
    period_to date NOT NULL CHECK (period_to >= period_from),
    period_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (period_excl_vat_minor >= 0),
    period_vat_minor bigint NOT NULL DEFAULT 0 CHECK (period_vat_minor >= 0),
    period_incl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (period_incl_vat_minor = period_excl_vat_minor + period_vat_minor),
    vat_rate_bps smallint NOT NULL DEFAULT 2200 CHECK (vat_rate_bps IN (0,500,700,1000,2000,2200)),
    cum_since_start_excl_vat_minor bigint NOT NULL DEFAULT 0,
    cum_since_year_excl_vat_minor bigint NOT NULL DEFAULT 0,
    retention_minor bigint NOT NULL DEFAULT 0 CHECK (retention_minor >= 0),
    advance_offset_minor bigint NOT NULL DEFAULT 0 CHECK (advance_offset_minor >= 0),
    gc_fee_minor bigint NOT NULL DEFAULT 0 CHECK (gc_fee_minor >= 0),
    net_payable_minor bigint NOT NULL DEFAULT 0 CHECK (net_payable_minor = period_incl_vat_minor - retention_minor - advance_offset_minor - gc_fee_minor),
    retention_class text NOT NULL DEFAULT 'repair_5y' CHECK (retention_class IN ('repair_5y','oks_permanent','gph_50y')),
    legal_hold_id uuid,
    legal_hold_until timestamptz,
    vaulter_ref text,
    signing_operation_id uuid,
    render_job_id uuid,
    signing_snapshot jsonb,
    render_target jsonb,
    signed_at timestamptz,
    updated_at timestamptz NOT NULL DEFAULT pg_catalog.statement_timestamp(),
    mirror_source_act_id uuid,
    CHECK (act_direction = 'client_outbound' OR work_order_id IS NOT NULL),
    FOREIGN KEY (company_id, object_id, estimate_id)
        REFERENCES vert_construction.cns_estimates (company_id, object_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, object_id, work_order_id)
        REFERENCES vert_construction.cns_work_orders (company_id, object_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, mirror_source_act_id),
    UNIQUE (company_id, signing_operation_id),
    UNIQUE (company_id, render_job_id),
    CHECK (vat_rate_bps <> 2000 OR period_to < DATE '2026-01-01')
);

CREATE TABLE vert_construction.cns_ks_act_lines (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    ks_act_id uuid NOT NULL,
    estimate_item_id uuid NOT NULL,
    change_order_id uuid,
    line_no integer NOT NULL CHECK (line_no >= 1),
    accepted_qty numeric(18,4) NOT NULL CHECK (accepted_qty > 0 AND accepted_qty <> 'NaN'),
    unit_price_minor bigint NOT NULL CHECK (unit_price_minor >= 0),
    line_total_minor bigint NOT NULL CHECK (line_total_minor >= 0),
    source_work_ids uuid[] NOT NULL DEFAULT '{}',
    FOREIGN KEY (company_id, ks_act_id) REFERENCES vert_construction.cns_ks_acts (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, estimate_item_id) REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, change_order_id) REFERENCES vert_construction.cns_change_orders (company_id, id) ON DELETE RESTRICT
);
CREATE UNIQUE INDEX uq_cns_ks_act_lines_item_co ON vert_construction.cns_ks_act_lines
    (company_id, ks_act_id, estimate_item_id, COALESCE(change_order_id, '00000000-0000-0000-0000-000000000000'::uuid));
CREATE INDEX idx_cns_ks_lines_headroom ON vert_construction.cns_ks_act_lines (company_id, estimate_item_id);

CREATE TABLE vert_construction.cns_external_submissions (
    id uuid PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id uuid NOT NULL,
    UNIQUE (company_id, id),
    object_id uuid NOT NULL,
    target_entity_type text NOT NULL,
    target_entity_id uuid NOT NULL,
    provider_code text NOT NULL CHECK (provider_code IN ('gge_ecpe','diadoc','sbis','eis_44fz','portal_webhook')),
    idempotency_key varchar(96) NOT NULL,
    payload_sha256 char(64) NOT NULL CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
    signature_blob_ref uuid,
    pxm_endpoint_key text,
    pxm_operation_id uuid,
    pxm_permit_id uuid,
    status text NOT NULL DEFAULT 'draft' CHECK (status IN
        ('draft','queued','sending','sent','accepted','rejected','failed','unknown_reconcile','reconciled','cancelled','expired')),
    FOREIGN KEY (company_id, object_id) REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,
    UNIQUE (company_id, idempotency_key)
);
