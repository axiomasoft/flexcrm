CREATE TABLE tasks.proc_idx_text (
    company_id uuid NOT NULL,
    owner_kind text NOT NULL CHECK (owner_kind IN ('task','sp_record')),
    owner_id uuid NOT NULL,
    scope_id uuid NOT NULL,
    field_id uuid NOT NULL,
    value_ord smallint NOT NULL DEFAULT 0 CHECK (value_ord >= 0),
    val_norm text NOT NULL CHECK (length(val_norm) <= 255),
    is_unique boolean NOT NULL,
    is_trgm_indexed boolean NOT NULL,
    PRIMARY KEY (company_id, owner_kind, owner_id, field_id, value_ord),
    FOREIGN KEY (company_id, field_id) REFERENCES tasks.proc_field_defs (company_id, id) ON DELETE CASCADE
);
CREATE INDEX proc_idx_text_lookup ON tasks.proc_idx_text (company_id, owner_kind, scope_id, field_id, val_norm text_pattern_ops, owner_id DESC);
CREATE UNIQUE INDEX proc_idx_text_unique ON tasks.proc_idx_text (company_id, owner_kind, scope_id, field_id, val_norm) WHERE is_unique;
CREATE INDEX proc_idx_text_trgm ON tasks.proc_idx_text USING gin (val_norm ext.gin_trgm_ops) WHERE is_trgm_indexed;

CREATE TABLE tasks.proc_idx_num (
    company_id uuid NOT NULL,
    owner_kind text NOT NULL CHECK (owner_kind IN ('task','sp_record')),
    owner_id uuid NOT NULL,
    scope_id uuid NOT NULL,
    field_id uuid NOT NULL,
    val_num numeric(24,4) NOT NULL,
    val_meta text NOT NULL DEFAULT '' CHECK (val_meta = '' OR val_meta COLLATE "C" ~ '^[A-Z]{3}$'),
    is_unique boolean NOT NULL,
    PRIMARY KEY (company_id, owner_kind, owner_id, field_id),
    FOREIGN KEY (company_id, field_id) REFERENCES tasks.proc_field_defs (company_id, id) ON DELETE CASCADE
);
CREATE INDEX proc_idx_num_lookup ON tasks.proc_idx_num (company_id, owner_kind, scope_id, field_id, val_num DESC, owner_id DESC);
CREATE UNIQUE INDEX proc_idx_num_unique ON tasks.proc_idx_num (company_id, owner_kind, scope_id, field_id, val_num, val_meta) WHERE is_unique;

CREATE TABLE tasks.proc_idx_ts (
    company_id uuid NOT NULL,
    owner_kind text NOT NULL CHECK (owner_kind IN ('task','sp_record')),
    owner_id uuid NOT NULL,
    scope_id uuid NOT NULL,
    field_id uuid NOT NULL,
    val_ts timestamptz NOT NULL,
    is_unique boolean NOT NULL,
    PRIMARY KEY (company_id, owner_kind, owner_id, field_id),
    FOREIGN KEY (company_id, field_id) REFERENCES tasks.proc_field_defs (company_id, id) ON DELETE CASCADE
);
CREATE INDEX proc_idx_ts_lookup ON tasks.proc_idx_ts (company_id, owner_kind, scope_id, field_id, val_ts DESC, owner_id DESC);
CREATE UNIQUE INDEX proc_idx_ts_unique ON tasks.proc_idx_ts (company_id, owner_kind, scope_id, field_id, val_ts) WHERE is_unique;

CREATE TABLE tasks.proc_idx_uuid (
    company_id uuid NOT NULL,
    owner_kind text NOT NULL CHECK (owner_kind IN ('task','sp_record')),
    owner_id uuid NOT NULL,
    scope_id uuid NOT NULL,
    field_id uuid NOT NULL,
    value_ord smallint NOT NULL DEFAULT 0 CHECK (value_ord >= 0 AND value_ord < 20),
    val_uuid uuid NOT NULL,
    val_kind text NOT NULL,
    is_unique boolean NOT NULL,
    PRIMARY KEY (company_id, owner_kind, owner_id, field_id, value_ord),
    FOREIGN KEY (company_id, field_id) REFERENCES tasks.proc_field_defs (company_id, id) ON DELETE CASCADE
);
CREATE INDEX proc_idx_uuid_lookup ON tasks.proc_idx_uuid (company_id, owner_kind, scope_id, field_id, val_uuid, owner_id DESC);
CREATE UNIQUE INDEX proc_idx_uuid_unique ON tasks.proc_idx_uuid (company_id, owner_kind, scope_id, field_id, val_kind, val_uuid) WHERE is_unique;
