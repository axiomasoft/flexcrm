# S03.4 — Plane 2 DDL платформенного кольца CRM (`settings`, `entities`, `views`, `projects`, `boards`, `mod`, `smart_process`, `workflows`)

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

#### C. Платформенное кольцо: `settings`, `entities`, `views`, `projects`, `boards`, `mod` (`wave_01`)

```sql
-- =============================================================================
-- WAVE 01: settings, entities, views, projects, boards, mod (Owner: crm_core_owner)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS settings AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS entities AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS views    AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS projects AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS boards   AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS mod      AUTHORIZATION crm_core_owner;

-- 1. settings.* (ADR-N13: 7-уровневый каскад, PAE XChaCha20-Poly1305 секреты, locked_by_parent)
CREATE TABLE settings.settings_epochs (
    account_id    uuid        PRIMARY KEY,
    current_epoch bigint      NOT NULL DEFAULT 1 CHECK (current_epoch >= 1),
    updated_at    timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE settings.module_settings (
    id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id           uuid        NOT NULL,
    module_key           text        NOT NULL CHECK (module_key ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$'),
    setting_key          text        NOT NULL CHECK (setting_key ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){2,4}$'),
    scope_level          text        NOT NULL CHECK (scope_level IN ('account', 'company', 'department', 'active_role', 'user')),
    scope_id             text        NOT NULL CHECK (length(scope_id) BETWEEN 1 AND 128),
    scope_path           ext.ltree   NULL,
    sensitivity          text        NOT NULL CHECK (sensitivity IN ('public', 'internal', 'secret')),
    value_jsonb          jsonb       COMPRESSION lz4 NULL,
    encrypted_ciphertext bytea       NULL,
    encrypted_dek        bytea       NULL,
    kek_id               text        NULL,
    secret_meta_jsonb    jsonb       NULL,
    locked               boolean     NOT NULL DEFAULT false,
    schema_version       integer     NOT NULL DEFAULT 1,
    version              bigint      NOT NULL DEFAULT 1,
    updated_by           uuid        NOT NULL,
    updated_via_role_id  uuid        NOT NULL,
    created_at           timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at           timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT uq_settings_scope UNIQUE (account_id, setting_key, scope_level, scope_id),
    CONSTRAINT chk_settings_no_user_lock CHECK (NOT (scope_level = 'user' AND locked = true)),
    CONSTRAINT chk_settings_ltree_presence CHECK (
        (scope_level IN ('company', 'department') AND scope_path IS NOT NULL) OR
        (scope_level NOT IN ('company', 'department') AND scope_path IS NULL)
    ),
    CONSTRAINT chk_settings_secret_isolation CHECK (
        (sensitivity <> 'secret' AND value_jsonb IS NOT NULL AND encrypted_ciphertext IS NULL AND encrypted_dek IS NULL) OR
        (sensitivity = 'secret'  AND value_jsonb IS NULL AND octet_length(encrypted_ciphertext) >= 42
         AND octet_length(encrypted_dek) = 73 AND secret_meta_jsonb ?& ARRAY['is_set', 'fingerprint_last4', 'hmac_sha256'])
    )
);
CREATE INDEX idx_settings_module_snapshot
    ON settings.module_settings (account_id, module_key, scope_level)
    INCLUDE (setting_key, scope_id, scope_path, value_jsonb, secret_meta_jsonb, locked, version)
    WHERE scope_level <> 'user';
CREATE INDEX idx_settings_user_overrides
    ON settings.module_settings (account_id, scope_id, module_key)
    WHERE scope_level = 'user';
CREATE INDEX idx_settings_scope_path_gist
    ON settings.module_settings USING gist (scope_path ext.gist_ltree_ops(siglen=64));

CREATE TABLE settings.module_settings_history (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    setting_id        uuid        NOT NULL,
    setting_key       text        NOT NULL,
    scope_level       text        NOT NULL,
    scope_id          text        NOT NULL,
    sensitivity       text        NOT NULL CHECK (sensitivity IN ('public', 'internal', 'secret')),
    old_value_jsonb   jsonb       COMPRESSION lz4 NULL,
    new_value_jsonb   jsonb       COMPRESSION lz4 NULL,
    secret_audit_meta jsonb       NULL,
    changed_by        uuid        NOT NULL,
    changed_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT chk_history_secret_zero_leakage CHECK (
        sensitivity <> 'secret' OR (old_value_jsonb IS NULL AND new_value_jsonb IS NULL AND secret_audit_meta ? 'hmac_sha256')
    )
);

-- 2. entities.* (ADR-N11, ADR-N12)
CREATE TABLE entities.entity_type_catalog (
    catalog_id          uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id          uuid        NOT NULL,
    entity_type         text        COLLATE "C" NOT NULL CHECK (entity_type ~ '^sp\.[a-z][a-z0-9_]{1,39}$'),
    owner_cell          text        COLLATE "C" NOT NULL DEFAULT 'crm' CHECK (owner_cell IN ('central', 'crm', 'files', 'messenger', 'feed', 'ai')),
    owner_module        text        COLLATE "C" NOT NULL DEFAULT 'smart_processes',
    title_singular      text        NOT NULL,
    title_plural        text        NOT NULL,
    tariff_slot         text        COLLATE "C" NULL,
    requires_app_seat   boolean     NOT NULL DEFAULT false,
    capabilities_json   jsonb       COMPRESSION lz4 NOT NULL CHECK (jsonb_typeof(capabilities_json) = 'object'),
    lifecycle_status    text        COLLATE "C" NOT NULL DEFAULT 'active' CHECK (lifecycle_status IN ('active', 'retired', 'purged')),
    schema_version      bigint      NOT NULL DEFAULT 1,
    created_by_actor_id uuid        NOT NULL,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    retired_at          timestamptz NULL,
    CONSTRAINT chk_catalog_seat_slot CHECK (NOT requires_app_seat OR (tariff_slot IS NOT NULL AND tariff_slot <> '')),
    UNIQUE (company_id, entity_type)
);
CREATE INDEX idx_entities_catalog_lookup ON entities.entity_type_catalog (company_id, lifecycle_status, entity_type);

CREATE TABLE entities.entity_relations (
    relation_id         uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id          uuid        NOT NULL,
    from_entity_type    text        COLLATE "C" NOT NULL CHECK (from_entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    from_entity_id      uuid        NOT NULL,
    to_entity_type      text        COLLATE "C" NOT NULL CHECK (to_entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    to_entity_id        uuid        NOT NULL,
    relation_type_key   text        COLLATE "C" NOT NULL DEFAULT 'related',
    forward_label       text        NULL,
    reverse_label       text        NULL,
    relation_state      text        COLLATE "C" NOT NULL DEFAULT 'active' CHECK (relation_state IN ('active', 'archived')),
    created_by_actor_id uuid        NOT NULL,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT chk_rel_no_self_loop CHECK (NOT (from_entity_type = to_entity_type AND from_entity_id = to_entity_id)),
    UNIQUE (company_id, from_entity_type, from_entity_id, to_entity_type, to_entity_id, relation_type_key)
);
CREATE INDEX idx_entities_rel_from ON entities.entity_relations (company_id, relation_state, from_entity_type, from_entity_id);
CREATE INDEX idx_entities_rel_to   ON entities.entity_relations (company_id, relation_state, to_entity_type, to_entity_id);

CREATE TABLE entities.search_documents (
    id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id       uuid        NOT NULL,
    entity_type      text        COLLATE "C" NOT NULL,
    entity_id        uuid        NOT NULL,
    owner_actor_id   uuid        NULL,
    dept_path        ext.ltree   NULL,
    title_trgm       text        NOT NULL,
    tsv_public       tsvector    NOT NULL,
    tsv_restricted   tsvector    NULL,
    fls_contour_keys text[]      NOT NULL DEFAULT '{}',
    updated_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, entity_type, entity_id)
);
CREATE INDEX idx_search_docs_tsv_pub  ON entities.search_documents USING gin (tsv_public);
CREATE INDEX idx_search_docs_tsv_res  ON entities.search_documents USING gin (tsv_restricted);
CREATE INDEX idx_search_docs_trgm     ON entities.search_documents USING gin (title_trgm ext.gin_trgm_ops);
CREATE INDEX idx_search_docs_company  ON entities.search_documents (company_id, entity_type, updated_at DESC);

-- 3. views.* (SavedViews, вынесено из Tasks)
CREATE TABLE views.saved_views (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id        uuid        NOT NULL,
    entity_type       text        COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    owner_actor_id    uuid        NOT NULL,
    is_shared_company boolean     NOT NULL DEFAULT false,
    title             text        NOT NULL,
    view_type         text        COLLATE "C" NOT NULL DEFAULT 'list' CHECK (view_type IN ('board', 'list', 'gantt', 'calendar', 'scrum_backlog')),
    creator_timezone  text        NOT NULL DEFAULT 'Europe/Moscow',
    filter_ast        jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{"combinator":"and","items":[]}'::jsonb,
    sort_spec         jsonb       NOT NULL DEFAULT '[]'::jsonb,
    display_fields    jsonb       NOT NULL DEFAULT '[]'::jsonb,
    version           bigint      NOT NULL DEFAULT 1,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_saved_views_lookup ON views.saved_views (company_id, entity_type, owner_actor_id);

CREATE TABLE views.saved_view_shares (
    view_id       uuid        NOT NULL REFERENCES views.saved_views(id) ON DELETE CASCADE,
    company_id    uuid        NOT NULL,
    principal_urn text        NOT NULL,
    access_level  text        NOT NULL CHECK (access_level IN ('read', 'edit')),
    PRIMARY KEY (view_id, principal_urn)
);

-- 4. projects.* (ProjectSpaces, ADR-N14: автосвязка Drive/Chat/Feed + Principal-Group URN)
CREATE TABLE projects.projects (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id         uuid        NOT NULL,
    code               varchar(32) NOT NULL,
    title              text        NOT NULL,
    kind               text        NOT NULL CHECK (kind IN ('project', 'workgroup', 'scrum', 'extranet')),
    visibility         text        NOT NULL DEFAULT 'private' CHECK (visibility IN ('private', 'internal_company', 'public_portal')),
    status             text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'on_hold', 'completed', 'archived', 'legal_hold')),
    drive_id           uuid        NOT NULL, -- Детерминированный UUIDv5 для apps/files (0 cross-schema FK)
    chat_space_id      uuid        NOT NULL, -- Детерминированный UUIDv5 для apps/messenger
    feed_group_id      uuid        NOT NULL, -- Детерминированный UUIDv5 для apps/feed
    provisioning_state text        NOT NULL DEFAULT 'provisioning' CHECK (provisioning_state IN ('provisioning', 'ready', 'degraded')),
    acl_epoch          bigint      NOT NULL DEFAULT 1 CHECK (acl_epoch >= 1),
    features           jsonb       NOT NULL DEFAULT '{}'::jsonb,
    scrum_config       jsonb       NOT NULL DEFAULT '{}'::jsonb,
    custom_fields      jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    owner_user_id      uuid        NOT NULL,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, code)
);
CREATE INDEX idx_projects_company_status ON projects.projects (company_id, status, id);

CREATE TABLE projects.project_members (
    project_id        uuid        NOT NULL REFERENCES projects.projects(id) ON DELETE CASCADE,
    company_id        uuid        NOT NULL,
    user_id           uuid        NOT NULL,
    project_role      text        NOT NULL CHECK (project_role IN ('project_owner', 'project_moderator', 'project_member', 'external_guest')),
    guest_scope       text        NOT NULL DEFAULT 'assigned_or_followed_only' CHECK (guest_scope IN ('project_wide', 'assigned_or_followed_only')),
    required_app_seat varchar(64) NULL,
    joined_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (project_id, user_id)
);
CREATE INDEX idx_project_members_user ON projects.project_members (company_id, user_id, project_id);

CREATE TABLE projects.project_department_bindings (
    project_id             uuid      NOT NULL REFERENCES projects.projects(id) ON DELETE CASCADE,
    company_id             uuid      NOT NULL,
    dept_path              ext.ltree NOT NULL,
    include_subdepartments boolean   NOT NULL DEFAULT true,
    default_project_role   text      NOT NULL DEFAULT 'project_member',
    PRIMARY KEY (project_id, dept_path)
);

CREATE TABLE projects.project_entity_links (
    project_id              uuid        NOT NULL REFERENCES projects.projects(id) ON DELETE CASCADE,
    company_id              uuid        NOT NULL,
    entity_type             text        COLLATE "C" NOT NULL,
    entity_id               uuid        NOT NULL,
    expose_summary_to_guests boolean    NOT NULL DEFAULT false,
    linked_at               timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (project_id, entity_type, entity_id)
);

-- 5. boards.* (BoardEngine + LexoRank Base-62 COLLATE "C", CF-17, ADR-N14)
CREATE TABLE boards.boards (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id         uuid        NOT NULL,
    project_id         uuid        NULL, -- Opaque ref to projects.projects(id), 0 cross-schema FK
    owner_user_id      uuid        NULL, -- Заполнено для column_mode = 'personal_plan'
    title              text        NOT NULL,
    entity_type        text        COLLATE "C" NOT NULL,
    column_mode        text        NOT NULL CHECK (column_mode IN ('stage_backed', 'board_custom', 'personal_plan')),
    sub_group_by_field text        NULL,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT chk_personal_plan_owner CHECK ((column_mode = 'personal_plan') = (owner_user_id IS NOT NULL AND project_id IS NULL))
);
CREATE INDEX idx_boards_company_entity ON boards.boards (company_id, entity_type, column_mode);

CREATE TABLE boards.board_columns (
    id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id           uuid        NOT NULL,
    board_id             uuid        NOT NULL REFERENCES boards.boards(id) ON DELETE CASCADE,
    title                text        NOT NULL,
    backed_stage_id      uuid        NULL,
    rank_key             text        COLLATE "C" NOT NULL CHECK (rank_key ~ '^[0-9A-Za-z]{1,128}$'),
    wip_limit_soft       integer     NULL CHECK (wip_limit_soft IS NULL OR wip_limit_soft > 0),
    wip_limit_hard       integer     NULL CHECK (wip_limit_hard IS NULL OR wip_limit_hard > 0),
    is_default_unplanned boolean     NOT NULL DEFAULT false,
    is_terminal_done     boolean     NOT NULL DEFAULT false,
    auto_mutations       jsonb       NOT NULL DEFAULT '[]'::jsonb
);
CREATE INDEX idx_board_columns_order ON boards.board_columns (company_id, board_id, rank_key COLLATE "C");

CREATE TABLE boards.board_card_positions (
    board_id        uuid        NOT NULL REFERENCES boards.boards(id) ON DELETE CASCADE,
    company_id      uuid        NOT NULL,
    column_id       uuid        NOT NULL REFERENCES boards.board_columns(id) ON DELETE CASCADE,
    entity_type     text        COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$'),
    entity_id       uuid        NOT NULL,
    sprint_id       uuid        NULL,
    rank_key        text        COLLATE "C" NOT NULL CHECK (rank_key ~ '^[0-9A-Za-z]{1,128}$'),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (board_id, entity_type, entity_id)
) WITH (autovacuum_parallel_workers = 2);
-- Без UNIQUE(column_id, rank_key): конкурентный сброс использует 2-байтный jitter + tie-breaker entity_id ASC!
CREATE INDEX idx_board_card_positions_rank
    ON boards.board_card_positions (company_id, board_id, column_id, rank_key COLLATE "C" ASC, entity_id ASC);

CREATE TABLE boards.entity_dependencies (
    id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id       uuid        NOT NULL,
    from_entity_type text        COLLATE "C" NOT NULL,
    from_entity_id   uuid        NOT NULL,
    to_entity_type   text        COLLATE "C" NOT NULL,
    to_entity_id     uuid        NOT NULL,
    dep_type         varchar(2)  NOT NULL CHECK (dep_type IN ('FS', 'SS', 'FF', 'SF')),
    lag_work_minutes integer     NOT NULL DEFAULT 0,
    UNIQUE (company_id, from_entity_type, from_entity_id, to_entity_type, to_entity_id, dep_type)
);

-- 6. mod.* (Единый реестр установленных приложений Tier 1/2/3A iFina/3B, CF-11)
CREATE TABLE mod.installed_apps (
    id                       uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id               uuid        NOT NULL,
    cp_app_id                uuid        NOT NULL,
    app_code                 text        NOT NULL CHECK (app_code ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
    delivery_tier            text        NOT NULL CHECK (delivery_tier IN ('blueprint_pack', 'native_vertical', 'external_app')),
    trust_tier               text        NOT NULL CHECK (trust_tier IN ('first_party_core', 'first_party_vertical', 'first_party_sibling', 'verified_partner')),
    tariff_slot              varchar(64) NOT NULL CHECK (tariff_slot ~ '^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$'),
    installed_version        text        NOT NULL,
    lifecycle_state          text        NOT NULL CHECK (lifecycle_state IN (
        'provisioning_seed', 'trialing', 'active', 'grace_over_quota', 'suspended_readonly', 'offboarding_export', 'archived_pending_purge', 'revoked'
    )),
    requires_app_seat        boolean     NOT NULL DEFAULT true,
    service_principal_id     uuid        NULL,
    webhook_secret_enc       bytea       NULL,
    webhook_prev_secret_enc  bytea       NULL,
    webhook_secret_rot_until timestamptz NULL,
    manifest_snapshot        jsonb       COMPRESSION lz4 NOT NULL,
    seed_checksum_sha256     char(64)    NOT NULL CHECK (seed_checksum_sha256 ~ '^[0-9a-f]{64}$'),
    installed_by_user_id     uuid        NOT NULL,
    trial_ends_at            timestamptz NULL,
    purge_eligible_after     timestamptz NULL,
    installed_at             timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at               timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, app_code)
);

CREATE TABLE mod.seeded_artifacts (
    id                     uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id             uuid        NOT NULL,
    app_code               text        NOT NULL,
    artifact_kind          text        NOT NULL CHECK (artifact_kind IN (
        'role_preset', 'default_setting', 'smart_process', 'pipeline', 'typst_template',
        'task_template', 'approval_workflow', 'saved_view', 'drive_profile', 'automation_rule'
    )),
    artifact_logical_key   text        NOT NULL,
    target_entity_uuid     uuid        NOT NULL,
    vendor_payload_sha256  char(64)    NOT NULL,
    current_payload_sha256 char(64)    NOT NULL,
    seeded_in_version      text        NOT NULL,
    updated_at             timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, app_code, artifact_kind, artifact_logical_key)
);

CREATE TABLE mod.lifecycle_events (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    app_code        text        NOT NULL,
    from_state      text        NULL,
    to_state        text        NOT NULL,
    event_type      text        NOT NULL,
    actor_user_id   uuid        NULL,
    correlation_id  uuid        NOT NULL,
    idempotency_key text        NOT NULL,
    payload         jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    occurred_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, idempotency_key)
);
```

#### D. `smart_process` и `workflows` (вкл. `workflows.automation_*`) (`wave_02`)

```sql
-- =============================================================================
-- WAVE 02 (CRM): smart_process, workflows (Owner: crm_core_owner)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS smart_process AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS workflows     AUTHORIZATION crm_core_owner;

-- 1. smart_process.* (Strategy C JSONB + leakproof проекции под FORCE RLS, 0 runtime DDL)
CREATE TABLE smart_process.types (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id      uuid        NOT NULL,
    slug            text        COLLATE "C" NOT NULL CHECK (slug ~ '^[a-z][a-z0-9_]{1,39}$'),
    title           text        NOT NULL,
    lifecycle_state text        NOT NULL DEFAULT 'active' CHECK (lifecycle_state IN ('active', 'retired', 'purged')),
    schema_version  integer     NOT NULL DEFAULT 1,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, slug)
);

CREATE TABLE smart_process.fields (
    id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id       uuid        NOT NULL,
    type_id          uuid        NOT NULL REFERENCES smart_process.types(id) ON DELETE CASCADE,
    field_uid        text        COLLATE "C" NOT NULL CHECK (field_uid ~ '^f_[0-9a-z]{12,32}$'),
    field_slug       text        COLLATE "C" NOT NULL,
    field_type       text        NOT NULL CHECK (field_type IN (
        'text', 'long_text', 'integer', 'decimal_scaled', 'money', 'boolean', 'date', 'datetime',
        'date_range', 'enum_single', 'enum_multi', 'dictionary_ref', 'user_ref', 'department_ref',
        'entity_ref', 'vaulter_file', 'formula'
    )),
    is_indexed       boolean     NOT NULL DEFAULT false,
    is_unique        boolean     NOT NULL DEFAULT false,
    config_json      jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    fls_default_mode text        NOT NULL DEFAULT 'read_write' CHECK (fls_default_mode IN ('hidden', 'masked', 'read_only', 'read_write')),
    UNIQUE (type_id, field_uid),
    UNIQUE (type_id, field_slug)
);

CREATE TABLE smart_process.pipelines (
    id          uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id  uuid        NOT NULL,
    type_id     uuid        NOT NULL REFERENCES smart_process.types(id) ON DELETE CASCADE,
    title       text        NOT NULL,
    is_default  boolean     NOT NULL DEFAULT false
);

CREATE TABLE smart_process.stages (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id      uuid        NOT NULL,
    pipeline_id     uuid        NOT NULL REFERENCES smart_process.pipelines(id) ON DELETE CASCADE,
    code            text        NOT NULL,
    title           text        NOT NULL,
    semantics       text        NOT NULL CHECK (semantics IN ('open', 'won', 'lost')),
    sort_order      integer     NOT NULL DEFAULT 100,
    gate_rules_json jsonb       NOT NULL DEFAULT '{}'::jsonb,
    UNIQUE (pipeline_id, code)
);

CREATE TABLE smart_process.records (
    id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id     uuid        NOT NULL,
    type_id        uuid        NOT NULL REFERENCES smart_process.types(id) ON DELETE RESTRICT,
    pipeline_id    uuid        NOT NULL REFERENCES smart_process.pipelines(id) ON DELETE RESTRICT,
    stage_id       uuid        NOT NULL REFERENCES smart_process.stages(id) ON DELETE RESTRICT,
    owner_user_id  uuid        NOT NULL,
    dept_path      ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    title          text        NOT NULL,
    attributes     jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    version        bigint      NOT NULL DEFAULT 1,
    created_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at     timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_sp_records_company_type_stage ON smart_process.records (company_id, type_id, stage_id, id);

-- Типизированная leakproof-проекция (устраняет запрет pushdown JSONB под FORCE RLS)
CREATE TABLE smart_process.record_index_entries (
    company_id    uuid          NOT NULL,
    type_id       uuid          NOT NULL,
    record_id     uuid          NOT NULL REFERENCES smart_process.records(id) ON DELETE CASCADE,
    field_uid     text          COLLATE "C" NOT NULL,
    array_ord     smallint      NOT NULL DEFAULT 0,
    val_text      text          COLLATE "C" NULL,
    val_num       numeric(24,6) NULL,
    currency_code char(3)       NULL,
    val_ts        timestamptz   NULL,
    val_range     tstzrange     NULL,
    val_uuid      uuid          NULL,
    val_bool      boolean       NULL,
    PRIMARY KEY (company_id, type_id, field_uid, record_id, array_ord)
) WITH (autovacuum_parallel_workers = 4);
CREATE INDEX idx_sp_idx_text  ON smart_process.record_index_entries (company_id, type_id, field_uid, val_text COLLATE "C") WHERE val_text IS NOT NULL;
CREATE INDEX idx_sp_idx_num   ON smart_process.record_index_entries (company_id, type_id, field_uid, val_num) WHERE val_num IS NOT NULL;
CREATE INDEX idx_sp_idx_ts    ON smart_process.record_index_entries (company_id, type_id, field_uid, val_ts) WHERE val_ts IS NOT NULL;
CREATE INDEX idx_sp_idx_uuid  ON smart_process.record_index_entries (company_id, type_id, field_uid, val_uuid) WHERE val_uuid IS NOT NULL;
CREATE INDEX idx_sp_idx_range ON smart_process.record_index_entries USING gist (company_id, type_id, field_uid, val_range) WHERE val_range IS NOT NULL;

CREATE TABLE smart_process.record_unique_values (
    company_id uuid  NOT NULL,
    type_id    uuid  NOT NULL,
    field_uid  text  COLLATE "C" NOT NULL,
    norm_hash  bytea NOT NULL CHECK (octet_length(norm_hash) = 32),
    record_id  uuid  NOT NULL REFERENCES smart_process.records(id) ON DELETE CASCADE,
    PRIMARY KEY (company_id, type_id, field_uid, norm_hash)
);

CREATE TABLE smart_process.card_layouts (
    id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id           uuid        NOT NULL,
    entity_type          text        COLLATE "C" NOT NULL,
    pipeline_id          uuid        NULL,
    active_role_id       uuid        NULL,
    tabs_schema          jsonb       COMPRESSION lz4 NOT NULL,
    kanban_preview_fields jsonb      NOT NULL DEFAULT '[]'::jsonb,
    quick_create_fields  jsonb       NOT NULL DEFAULT '[]'::jsonb,
    guest_safe_fields    jsonb       NOT NULL DEFAULT '[]'::jsonb,
    UNIQUE NULLS NOT DISTINCT (company_id, entity_type, pipeline_id, active_role_id)
);

-- 2. workflows.* (Графовый BPM DagEngine + ECA «Роботы и триггеры» workflows.automation_*)
CREATE TABLE workflows.definitions (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id      uuid        NOT NULL,
    code            text        NOT NULL,
    title           text        NOT NULL,
    entity_type     text        COLLATE "C" NOT NULL,
    active_version  integer     NOT NULL DEFAULT 1,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('draft', 'active', 'archived')),
    UNIQUE (company_id, code)
);

CREATE TABLE workflows.executions (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id         uuid        NOT NULL,
    definition_id      uuid        NOT NULL REFERENCES workflows.definitions(id) ON DELETE RESTRICT,
    definition_version integer     NOT NULL,
    entity_type        text        COLLATE "C" NOT NULL,
    entity_id          uuid        NOT NULL,
    requester_user_id  uuid        NOT NULL,
    runtime_backend    text        NOT NULL DEFAULT 'pg_dag' CHECK (runtime_backend IN ('pg_dag', 'temporal')),
    external_run_id    text        NULL,
    state              text        NOT NULL CHECK (state IN ('running', 'waiting_approval', 'completed', 'rejected', 'cancelled', 'failed')),
    started_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    finished_at        timestamptz NULL
);
CREATE INDEX idx_wf_executions_company_entity ON workflows.executions (company_id, entity_type, entity_id, state);

CREATE TABLE workflows.approval_ballots (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    company_id        uuid        NOT NULL,
    execution_id      uuid        NOT NULL REFERENCES workflows.executions(id) ON DELETE CASCADE,
    step_key          text        NOT NULL,
    requester_user_id uuid        NOT NULL,
    approver_user_id  uuid        NOT NULL,
    delegated_from_id uuid        NULL,
    weight            smallint    NOT NULL DEFAULT 1 CHECK (weight >= 1),
    decision          text        NULL CHECK (decision IN ('approved', 'rejected', 'abstained')),
    decided_at        timestamptz NULL,
    CONSTRAINT chk_wf_sod_no_self_approve CHECK (approver_user_id <> requester_user_id),
    UNIQUE (execution_id, step_key, approver_user_id)
);

-- ECA Движок «Роботы и Триггеры» (ADR-N25, 5 рубежей анти-цикла, causation_depth <= 8)
CREATE TABLE workflows.automation_rules (
    id                     uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id             uuid        NOT NULL,
    company_id             uuid        NOT NULL,
    name                   text        NOT NULL CHECK (char_length(name) BETWEEN 1 AND 200),
    entity_type            text        COLLATE "C" NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'),
    board_id               uuid        NULL,
    stage_id               uuid        NULL,
    priority               integer     NOT NULL DEFAULT 100 CHECK (priority BETWEEN 0 AND 10000),
    rule_kind              text        NOT NULL CHECK (rule_kind IN ('stage_trigger', 'stage_robots')),
    trigger_event          text        NOT NULL CHECK (trigger_event IN (
        'stage_entered', 'field_changed', 'entity_created', 'inbound_message', 'payment_received',
        'document_signed', 'form_submitted', 'schedule_before_deadline', 'deadline_overdue',
        'external_webhook', 'vertical_event', 'workflow_completed'
    )),
    watched_fields         text[]      NOT NULL DEFAULT '{}',
    conditions_ast         jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{"op":"always_true"}'::jsonb,
    recheck_after_delay    boolean     NOT NULL DEFAULT true,
    abort_on_stage_exit    boolean     NOT NULL DEFAULT true,
    reentry_policy         text        NOT NULL DEFAULT 'once_per_correlation'
        CHECK (reentry_policy IN ('once_per_correlation', 'once_per_stage_visit', 'once_per_entity_ever')),
    delay_spec             jsonb       NOT NULL DEFAULT '{"mode":"immediate"}'::jsonb,
    actions_spec           jsonb       COMPRESSION lz4 NOT NULL DEFAULT '[]'::jsonb,
    max_ai_credits_per_run integer     NOT NULL DEFAULT 0 CHECK (max_ai_credits_per_run >= 0),
    daily_ai_credit_cap    integer     NOT NULL DEFAULT 0 CHECK (daily_ai_credit_cap >= 0),
    failure_threshold      smallint    NOT NULL DEFAULT 10 CHECK (failure_threshold BETWEEN 1 AND 100),
    consecutive_failures   smallint    NOT NULL DEFAULT 0 CHECK (consecutive_failures >= 0),
    status                 text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'paused', 'circuit_open', 'app_suspended')),
    installed_by_app_id    uuid        NULL, -- Opaque ref to mod.installed_apps(id)
    blueprint_hash         char(64)    NULL,
    created_by_user_id     uuid        NOT NULL,
    created_at             timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at             timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_auto_rules_dispatch
    ON workflows.automation_rules (company_id, entity_type, trigger_event, board_id, stage_id, priority)
    WHERE status = 'active';

CREATE TABLE workflows.automation_runs (
    id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id           uuid        NOT NULL,
    company_id           uuid        NOT NULL,
    rule_id              uuid        NOT NULL REFERENCES workflows.automation_rules(id) ON DELETE CASCADE,
    entity_ref           text        COLLATE "C" NOT NULL CHECK (entity_ref ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$'),
    board_id             uuid        NULL,
    stage_id_at_start    uuid        NULL,
    stage_transition_id  uuid        NULL,
    correlation_id       uuid        NOT NULL,
    causation_id         uuid        NOT NULL,
    causation_depth      smallint    NOT NULL CHECK (causation_depth BETWEEN 0 AND 8),
    idempotency_key      text        NOT NULL,
    status               text        NOT NULL CHECK (status IN (
        'queued', 'waiting_wakeup', 'waiting_hitl', 'waiting_callback', 'running', 'succeeded',
        'partial_failure', 'failed', 'cancelled_stage_exit', 'cancelled_condition_drift',
        'halted_loop', 'halted_max_depth', 'throttled_quota'
    )),
    current_step_idx     smallint    NOT NULL DEFAULT 0 CHECK (current_step_idx >= 0),
    wakeup_id            uuid        NULL,
    hitl_token_id        uuid        NULL,
    callback_secret_hash bytea       NULL,
    ai_credits_reserved  integer     NOT NULL DEFAULT 0,
    ai_credits_consumed  integer     NOT NULL DEFAULT 0,
    trigger_snapshot     jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    step_outputs         jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    started_at           timestamptz NOT NULL DEFAULT clock_timestamp(),
    finished_at          timestamptz NULL
);
-- 3 уникальных анти-цикл барьера PG 19 (ON CONFLICT DO SELECT FOR SHARE):
CREATE UNIQUE INDEX uq_auto_runs_stage_transition
    ON workflows.automation_runs (company_id, rule_id, entity_ref, stage_transition_id)
    WHERE stage_transition_id IS NOT NULL;
CREATE UNIQUE INDEX uq_auto_runs_idempotency
    ON workflows.automation_runs (company_id, rule_id, entity_ref, idempotency_key);
CREATE UNIQUE INDEX uq_auto_runs_correlation_antiloop
    ON workflows.automation_runs (company_id, correlation_id, rule_id, entity_ref);
CREATE INDEX idx_auto_runs_active_waits
    ON workflows.automation_runs (company_id, status, wakeup_id)
    WHERE status IN ('waiting_wakeup', 'waiting_hitl', 'waiting_callback');

CREATE TABLE workflows.automation_step_logs (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL,
    run_id          uuid        NOT NULL REFERENCES workflows.automation_runs(id) ON DELETE CASCADE,
    step_idx        smallint    NOT NULL CHECK (step_idx >= 0),
    robot_code      text        NOT NULL,
    provider_app_id uuid        NULL,
    status          text        NOT NULL CHECK (status IN (
        'succeeded', 'failed', 'skipped_condition', 'skipped_budget_exceeded',
        'waiting_hitl', 'waiting_callback', 'rejected_by_hitl', 'revoked_app'
    )),
    attempt         smallint    NOT NULL DEFAULT 1 CHECK (attempt >= 1),
    duration_ms     integer     NOT NULL DEFAULT 0 CHECK (duration_ms >= 0),
    eval_trace      jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    input_snapshot  jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    output_snapshot jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    error_code      text        NULL,
    error_detail    text        NULL,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, run_id, step_idx, attempt)
);
```
