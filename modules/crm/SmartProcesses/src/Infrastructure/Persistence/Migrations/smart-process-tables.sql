CREATE TABLE tasks.proc_field_schemas (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    owner_kind text NOT NULL CHECK (owner_kind IN ('task_type', 'smart_process')),
    code text NOT NULL,
    name text NOT NULL,
    schema_version integer NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
    is_locked boolean NOT NULL DEFAULT false,
    UNIQUE (company_id, id),
    UNIQUE (company_id, owner_kind, code)
);
CREATE TABLE tasks.proc_field_defs (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    schema_id uuid NOT NULL,
    field_key text NOT NULL CHECK (field_key COLLATE "C" ~ '^[a-z][a-z0-9_]{1,62}$'),
    field_type text NOT NULL CHECK (field_type IN (
        'string','text','integer','decimal','money_minor','boolean','date','timestamptz',
        'enum','multi_enum','user_ref','dept_ref','entity_ref','file_ref'
    )),
    is_required boolean NOT NULL DEFAULT false,
    required_on_statuses text[] NOT NULL DEFAULT '{}',
    is_indexed boolean NOT NULL DEFAULT false CHECK (NOT is_indexed OR field_type <> 'text'),
    is_unique boolean NOT NULL DEFAULT false CHECK (NOT is_unique OR (is_indexed AND field_type NOT IN (
        'text','multi_enum','boolean','money_minor','dept_ref','file_ref'
    ))),
    is_trgm_indexed boolean NOT NULL DEFAULT false CHECK (NOT is_trgm_indexed OR (is_indexed AND field_type = 'string')),
    index_state text NOT NULL DEFAULT 'none' CHECK (index_state IN ('none','backfilling','ready','dropping')),
    index_generation uuid,
    default_value_json jsonb,
    validation_rules jsonb NOT NULL DEFAULT '{}',
    options_json jsonb NOT NULL DEFAULT '[]',
    UNIQUE (company_id, id),
    UNIQUE (schema_id, field_key),
    FOREIGN KEY (company_id, schema_id) REFERENCES tasks.proc_field_schemas (company_id, id) ON DELETE CASCADE
);
CREATE TABLE tasks.proc_custom_entities (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    slug text NOT NULL CHECK (slug COLLATE "C" ~ '^[a-z][a-z0-9_]{0,62}$' AND slug <> 'entity'),
    name text NOT NULL,
    plural_name text,
    icon text,
    field_schema_id uuid NOT NULL,
    default_proc_def_id uuid,
    source text NOT NULL DEFAULT 'custom' CHECK (source IN ('custom','vertical')),
    vertical_key text,
    allow_kanban boolean NOT NULL DEFAULT true,
    is_lockable boolean NOT NULL DEFAULT false,
    is_archived boolean NOT NULL DEFAULT false,
    permission_keys text[] GENERATED ALWAYS AS (ARRAY[
        'sp.' || slug || '.view', 'sp.' || slug || '.create', 'sp.' || slug || '.edit',
        'sp.' || slug || '.delete', 'sp.' || slug || '.move_stage'
    ]) STORED,
    CHECK ((source = 'vertical') = (vertical_key IS NOT NULL)),
    UNIQUE (company_id, id),
    UNIQUE (company_id, slug),
    UNIQUE (company_id, field_schema_id),
    FOREIGN KEY (company_id, field_schema_id) REFERENCES tasks.proc_field_schemas (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, default_proc_def_id) REFERENCES tasks.proc_definitions (company_id, id)
);
CREATE TABLE tasks.proc_entity_stages (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    entity_def_id uuid NOT NULL,
    slug text NOT NULL CHECK (slug COLLATE "C" ~ '^[a-z][a-z0-9_]{0,62}$'),
    name text NOT NULL,
    stage_kind text NOT NULL CHECK (stage_kind IN ('initial','active','won','lost','cancelled')),
    sort_order integer NOT NULL,
    required_field_keys text[] NOT NULL DEFAULT '{}',
    allowed_next_stage_ids uuid[] NOT NULL DEFAULT '{}',
    on_enter_proc_def_id uuid,
    UNIQUE (entity_def_id, slug),
    UNIQUE (company_id, entity_def_id, id),
    FOREIGN KEY (company_id, entity_def_id) REFERENCES tasks.proc_custom_entities (company_id, id) ON DELETE CASCADE,
    FOREIGN KEY (company_id, on_enter_proc_def_id) REFERENCES tasks.proc_definitions (company_id, id)
);
CREATE UNIQUE INDEX proc_entity_initial_stage ON tasks.proc_entity_stages (entity_def_id) WHERE stage_kind = 'initial';
CREATE TABLE tasks.proc_records (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    company_id uuid NOT NULL,
    entity_def_id uuid NOT NULL,
    stage_id uuid NOT NULL,
    title text NOT NULL,
    owner_id uuid NOT NULL,
    department_id uuid,
    active_proc_inst_id uuid,
    data jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(data) = 'object'),
    is_locked boolean NOT NULL DEFAULT false,
    version integer NOT NULL DEFAULT 1 CHECK (version >= 1),
    archived_at timestamptz,
    FOREIGN KEY (company_id, entity_def_id) REFERENCES tasks.proc_custom_entities (company_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, entity_def_id, stage_id) REFERENCES tasks.proc_entity_stages (company_id, entity_def_id, id) ON DELETE RESTRICT,
    FOREIGN KEY (company_id, active_proc_inst_id) REFERENCES tasks.proc_instances (company_id, id) ON DELETE SET NULL (active_proc_inst_id)
);
CREATE INDEX proc_records_active ON tasks.proc_records (company_id, entity_def_id, id) INCLUDE (stage_id) WHERE archived_at IS NULL;

-- The existing Tasks SavedViews target uses this name.
CREATE VIEW tasks.proc_entity_records WITH (security_invoker = true) AS
    SELECT r.* FROM tasks.proc_records r
    JOIN tasks.proc_custom_entities e ON e.company_id = r.company_id AND e.id = r.entity_def_id
    WHERE r.archived_at IS NULL AND NOT e.is_archived;
REVOKE ALL ON tasks.proc_entity_records FROM PUBLIC;
GRANT SELECT ON tasks.proc_entity_records TO crm_core_runtime;
