# S03.5 — Plane 2 DDL прикладных модулей CRM (`sales`, `tasks`, `calendar`, `attendance`, `commerce`) и вертикалей (`vert_construction`, `vert_hospitality`)

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

#### E. `sales`, `tasks`, `calendar`, `attendance`, `commerce` (`wave_02`)

```sql
-- =============================================================================
-- WAVE 02 (CRM Business): sales, tasks, calendar, attendance, commerce
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS sales      AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS tasks      AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS calendar   AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS attendance AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS commerce   AUTHORIZATION crm_core_owner;

-- 1. sales.* (бывш. crm.*, без тавтологии префиксов)
CREATE TABLE sales.companies (
    id            uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id    uuid        NOT NULL,
    owner_user_id uuid        NOT NULL,
    dept_path     ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    title         text        NOT NULL,
    inn           varchar(12) NULL,
    kpp           varchar(9)  NULL,
    custom_fields jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    version       bigint      NOT NULL DEFAULT 1,
    created_at    timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at    timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_sales_companies_company ON sales.companies (company_id, inn);

CREATE TABLE sales.contacts (
    id            uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id    uuid        NOT NULL,
    owner_user_id uuid        NOT NULL,
    dept_path     ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    full_name     text        NOT NULL,
    email_norm    text        NULL,
    phone_e164    text        NULL,
    custom_fields jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    version       bigint      NOT NULL DEFAULT 1,
    created_at    timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at    timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_sales_contacts_company ON sales.contacts (company_id, email_norm, phone_e164);

CREATE TABLE sales.pipelines (
    id          uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id  uuid        NOT NULL,
    code        text        NOT NULL,
    title       text        NOT NULL,
    lead_mode   text        NOT NULL DEFAULT 'optional' CHECK (lead_mode IN ('disabled', 'optional', 'mandatory')),
    UNIQUE (company_id, code)
);

CREATE TABLE sales.stages (
    id          uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id  uuid        NOT NULL,
    pipeline_id uuid        NOT NULL REFERENCES sales.pipelines(id) ON DELETE CASCADE,
    code        text        NOT NULL,
    title       text        NOT NULL,
    semantics   text        NOT NULL CHECK (semantics IN ('open', 'closing_approval_pending', 'won', 'lost')),
    sort_order  integer     NOT NULL DEFAULT 100,
    UNIQUE (pipeline_id, code)
);

CREATE TABLE sales.deals (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id      uuid        NOT NULL,
    pipeline_id     uuid        NOT NULL REFERENCES sales.pipelines(id) ON DELETE RESTRICT,
    stage_id        uuid        NOT NULL REFERENCES sales.stages(id) ON DELETE RESTRICT,
    client_company_id uuid      NULL REFERENCES sales.companies(id) ON DELETE SET NULL,
    owner_user_id   uuid        NOT NULL,
    dept_path       ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    title           text        NOT NULL,
    amount_minor    bigint      NOT NULL DEFAULT 0 CHECK (amount_minor >= 0),
    amount_currency char(3)     NOT NULL DEFAULT 'RUB',
    custom_fields   jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    version         bigint      NOT NULL DEFAULT 1,
    closed_at       timestamptz NULL,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_sales_deals_company_stage ON sales.deals (company_id, pipeline_id, stage_id, id);

CREATE TABLE sales.deal_quote_snapshots (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id         uuid        NOT NULL,
    deal_id            uuid        NOT NULL REFERENCES sales.deals(id) ON DELETE CASCADE,
    commerce_quote_id  uuid        NOT NULL,
    total_net_minor    bigint      NOT NULL CHECK (total_net_minor >= 0),
    total_vat_minor    bigint      NOT NULL CHECK (total_vat_minor >= 0),
    total_gross_minor  bigint      NOT NULL CHECK (total_gross_minor = total_net_minor + total_vat_minor),
    currency           char(3)     NOT NULL DEFAULT 'RUB',
    snapshot_json      jsonb       COMPRESSION lz4 NOT NULL,
    synced_at          timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE sales.timeline_entries (
    id           uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
    company_id   uuid        NOT NULL,
    entity_type  text        COLLATE "C" NOT NULL,
    entity_id    uuid        NOT NULL,
    actor_id     uuid        NULL,
    entry_kind   text        NOT NULL,
    payload_json jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    occurred_at  timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (occurred_at, id)
) PARTITION BY RANGE (occurred_at);
CREATE INDEX idx_sales_timeline_entity ON sales.timeline_entries (company_id, entity_type, entity_id, occurred_at DESC);

CREATE TABLE sales.marketing_consents (
    id           uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id   uuid        NOT NULL,
    contact_id   uuid        NOT NULL REFERENCES sales.contacts(id) ON DELETE CASCADE,
    channel      text        NOT NULL CHECK (channel IN ('email', 'sms', 'messenger', 'voice')),
    status       text        NOT NULL CHECK (status IN ('granted', 'revoked')),
    legal_basis  text        NOT NULL,
    recorded_at  timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, contact_id, channel)
);

-- 2. tasks.*
CREATE TABLE tasks.tasks (
    id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id          uuid        NOT NULL,
    project_id          uuid        NULL, -- Opaque ref to projects.projects(id)
    sprint_id           uuid        NULL,
    parent_task_id      uuid        NULL REFERENCES tasks.tasks(id) ON DELETE SET NULL,
    stage_id            uuid        NULL,
    creator_user_id     uuid        NOT NULL,
    assignee_user_id    uuid        NULL,
    dept_path           ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    title               text        NOT NULL,
    status              text        NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'in_progress', 'review', 'done', 'cancelled')),
    priority            smallint    NOT NULL DEFAULT 2 CHECK (priority BETWEEN 1 AND 4),
    due_at              timestamptz NULL,
    estimated_seconds   integer     NOT NULL DEFAULT 0 CHECK (estimated_seconds >= 0),
    logged_seconds      integer     NOT NULL DEFAULT 0 CHECK (logged_seconds >= 0),
    custom_fields       jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    version             bigint      NOT NULL DEFAULT 1,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at          timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_tasks_company_assignee ON tasks.tasks (company_id, assignee_user_id, status, due_at);

CREATE TABLE tasks.time_logs (
    id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id       uuid        NOT NULL,
    task_id          uuid        NOT NULL REFERENCES tasks.tasks(id) ON DELETE CASCADE,
    user_id          uuid        NOT NULL,
    duration_seconds integer     NOT NULL CHECK (duration_seconds > 0),
    logged_on        date        NOT NULL,
    note             text        NULL,
    created_at       timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- 3. calendar.* (включая производственный календарь РФ — владелец Calendar по CF-18, ADR-N15)
CREATE TABLE calendar.work_calendars (
    id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id           uuid        NOT NULL,
    calendar_code        text        NOT NULL CHECK (calendar_code ~ '^[A-Z0-9_-]{2,32}$'),
    title                text        NOT NULL,
    standard_week_minutes integer    NOT NULL DEFAULT 2400 CHECK (standard_week_minutes > 0),
    timezone             text        NOT NULL DEFAULT 'Europe/Moscow',
    UNIQUE (company_id, calendar_code)
);

CREATE TABLE calendar.work_calendar_exceptions (
    calendar_id     uuid        NOT NULL REFERENCES calendar.work_calendars(id) ON DELETE CASCADE,
    company_id      uuid        NOT NULL,
    exception_on    date        NOT NULL,
    day_kind        text        NOT NULL CHECK (day_kind IN ('holiday', 'weekend_transfer_workday', 'shortened_preholiday', 'regional_holiday')),
    work_minutes    integer     NOT NULL CHECK (work_minutes BETWEEN 0 AND 1440),
    PRIMARY KEY (calendar_id, exception_on)
);

CREATE TABLE calendar.resource_bookings (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id      uuid        NOT NULL,
    resource_id     uuid        NOT NULL,
    event_id        uuid        NOT NULL,
    slot            tstzrange   NOT NULL CHECK (NOT isempty(slot)),
    status          text        NOT NULL DEFAULT 'confirmed' CHECK (status IN ('tentative', 'confirmed', 'cancelled')),
    CONSTRAINT ex_calendar_resource_no_overlap
        EXCLUDE USING gist (company_id WITH =, resource_id WITH =, slot WITH &&)
        WHERE (status = 'confirmed')
);

-- 4. attendance.* (Табель Т-13 по отклонениям, потребление calendar.work_calendars)
CREATE TABLE attendance.work_schedules (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id        uuid        NOT NULL,
    work_calendar_id  uuid        NOT NULL, -- Opaque ref to calendar.work_calendars(id)
    title             text        NOT NULL,
    weekly_minutes    integer     NOT NULL DEFAULT 2400 CHECK (weekly_minutes BETWEEN 60 AND 3600),
    pattern_json      jsonb       NOT NULL
);

CREATE TABLE attendance.employee_schedule_assignments (
    id                 uuid      PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id         uuid      NOT NULL,
    employee_member_id uuid      NOT NULL,
    schedule_id        uuid      NOT NULL REFERENCES attendance.work_schedules(id) ON DELETE RESTRICT,
    effective_period   daterange NOT NULL CHECK (NOT isempty(effective_period)),
    CONSTRAINT ex_att_employee_schedule_no_overlap
        EXCLUDE USING gist (company_id WITH =, employee_member_id WITH =, effective_period WITH &&)
);

CREATE TABLE attendance.timesheet_periods (
    id            uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id    uuid        NOT NULL,
    period_month  date        NOT NULL CHECK (date_trunc('month', period_month) = period_month),
    status        text        NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'locked', 'exported_t13')),
    t13_node_id   uuid        NULL, -- Vaulter PDF/A-2b node under LegalHold
    locked_at     timestamptz NULL,
    UNIQUE (company_id, period_month)
);

CREATE TABLE attendance.timesheet_rows (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id         uuid        NOT NULL,
    period_id          uuid        NOT NULL REFERENCES attendance.timesheet_periods(id) ON DELETE CASCADE,
    employee_member_id uuid        NOT NULL,
    worked_minutes     integer     NOT NULL DEFAULT 0 CHECK (worked_minutes >= 0),
    absence_codes_json jsonb       NOT NULL DEFAULT '[]'::jsonb, -- Коды Б/19, Р/14 защищены FLS attendance.absence.view_medical_code
    UNIQUE (period_id, employee_member_id)
);

-- 5. commerce.* (Commerz ACL, налоги 2026: рациональная ставка НДС 22%, 0 float)
CREATE TABLE commerce.cmz_orders (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id        uuid        NOT NULL,
    deal_id           uuid        NULL, -- Opaque ref to sales.deals(id)
    order_number      text        NOT NULL,
    status            text        NOT NULL CHECK (status IN ('draft', 'quoted', 'issued', 'paid', 'cancelled', 'refunded')),
    shipment_tax_date date        NOT NULL,
    currency          char(3)     NOT NULL DEFAULT 'RUB',
    total_net_minor   bigint      NOT NULL CHECK (total_net_minor >= 0),
    total_vat_minor   bigint      NOT NULL CHECK (total_vat_minor >= 0),
    total_gross_minor bigint      NOT NULL CHECK (total_gross_minor = total_net_minor + total_vat_minor),
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, order_number)
);

CREATE TABLE commerce.cmz_order_lines (
    id              uuid          PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id      uuid          NOT NULL,
    order_id        uuid          NOT NULL REFERENCES commerce.cmz_orders(id) ON DELETE CASCADE,
    line_no         integer       NOT NULL CHECK (line_no >= 1),
    title           text          NOT NULL,
    qty_fixed6      numeric(18,6) NOT NULL CHECK (qty_fixed6 > 0),
    unit_minor      bigint        NOT NULL CHECK (unit_minor >= 0),
    vat_rate_num    smallint      NOT NULL CHECK (vat_rate_num >= 0), -- напр. 22 (НДС 22%), 5, 7, 0
    vat_rate_den    smallint      NOT NULL CHECK (vat_rate_den > 0),  -- напр. 100 или 122
    net_minor       bigint        NOT NULL CHECK (net_minor >= 0),
    vat_minor       bigint        NOT NULL CHECK (vat_minor >= 0),
    gross_minor     bigint        NOT NULL CHECK (gross_minor = net_minor + vat_minor),
    UNIQUE (order_id, line_no)
);
```

#### F. Вертикали в Golden Template: `vert_construction` и `vert_hospitality` (`wave_02`, `0` runtime DDL)

```sql
-- =============================================================================
-- WAVE 02 (Verticals): vert_construction, vert_hospitality (Owner: crm_core_owner)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS vert_construction AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS vert_hospitality  AUTHORIZATION crm_core_owner;

-- 1. vert_construction.* (слот app:construction / app:construction_external)
CREATE TABLE vert_construction.cns_sites (
    id            uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id    uuid        NOT NULL,
    site_path     ext.ltree   NOT NULL,
    code          varchar(32) NOT NULL,
    title         text        NOT NULL,
    status        text        NOT NULL DEFAULT 'active' CHECK (status IN ('planning', 'active', 'suspended', 'completed', 'archived')),
    budget_minor  bigint      NOT NULL DEFAULT 0 CHECK (budget_minor >= 0),
    currency      char(3)     NOT NULL DEFAULT 'RUB',
    created_at    timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, code)
);
CREATE INDEX idx_cns_sites_path ON vert_construction.cns_sites USING gist (company_id, site_path ext.gist_ltree_ops(siglen=64));

CREATE TABLE vert_construction.cns_estimates (
    id                 uuid          PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id         uuid          NOT NULL,
    site_id            uuid          NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    estimate_number    text          NOT NULL,
    minstroy_421_valid boolean       NOT NULL DEFAULT false,
    total_minor        bigint        NOT NULL CHECK (total_minor >= 0),
    currency           char(3)       NOT NULL DEFAULT 'RUB',
    vaulter_xml_node_id uuid         NULL,
    created_at         timestamptz   NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, site_id, estimate_number)
);

CREATE TABLE vert_construction.cns_ks2_acts (
    id                uuid          PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id        uuid          NOT NULL,
    site_id           uuid          NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    estimate_id       uuid          NOT NULL REFERENCES vert_construction.cns_estimates(id) ON DELETE RESTRICT,
    act_number        text          NOT NULL,
    period_on         date          NOT NULL,
    work_volume_fixed6 numeric(18,6) NOT NULL CHECK (work_volume_fixed6 >= 0),
    net_minor         bigint        NOT NULL CHECK (net_minor >= 0),
    vat_minor         bigint        NOT NULL CHECK (vat_minor >= 0),
    gross_minor       bigint        NOT NULL CHECK (gross_minor = net_minor + vat_minor),
    status            text          NOT NULL CHECK (status IN ('draft', 'submitted', 'signed_edo_691', 'voided')),
    created_at        timestamptz   NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, act_number)
);

-- 2. vert_hospitality.* (слот app:hospitality; синтез PG 19 WITHOUT OVERLAPS + частичный EXCLUDE)
CREATE TABLE vert_hospitality.htl_seasonal_rates (
    company_id    uuid      NOT NULL,
    room_type_id  uuid      NOT NULL,
    rate_plan_id  uuid      NOT NULL,
    valid_period  daterange NOT NULL CHECK (NOT isempty(valid_period)),
    nightly_minor bigint    NOT NULL CHECK (nightly_minor >= 0),
    currency_code char(3)   NOT NULL DEFAULT 'RUB',
    org_path      ext.ltree NOT NULL DEFAULT 'root'::ext.ltree,
    PRIMARY KEY (company_id, room_type_id, rate_plan_id, valid_period WITHOUT OVERLAPS)
);

CREATE TABLE vert_hospitality.htl_reservations (
    id                    uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id            uuid        NOT NULL,
    org_path              ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    property_id           uuid        NOT NULL,
    room_type_id          uuid        NOT NULL,
    room_id               uuid        NULL,
    guest_contact_ref_id  uuid        NOT NULL, -- EntityRef('sales.contact', id), 0 cross-schema FK
    commerce_order_ref_id uuid        NULL,
    stay_period           tstzrange   NOT NULL CHECK (NOT isempty(stay_period)),
    status                varchar(24) NOT NULL CHECK (status IN (
        'tentative', 'confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show', 'voided'
    )),
    total_amount_minor    bigint      NOT NULL CHECK (total_amount_minor >= 0),
    currency_code         char(3)     NOT NULL DEFAULT 'RUB',
    ota_channel_code      varchar(32) NULL,
    ota_external_id       varchar(128) NULL,
    created_at            timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT ex_htl_no_double_booking
        EXCLUDE USING gist (company_id WITH =, room_id WITH =, stay_period WITH &&)
        WHERE (room_id IS NOT NULL AND status NOT IN ('cancelled', 'no_show', 'voided'))
);
```
