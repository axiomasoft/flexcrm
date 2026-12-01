# S03.2 — Plane 1 DDL управляющей БД `flexcrm_control` (`apps/central`)

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 2. Plane 1 — База данных `flexcrm_control` (`apps/central`)

**Коннект:** `control_plane` (runtime/worker через PgBouncer `:6432`; migrator напрямую `:5432`).  
**Единый владелец всех 9 схем:** `cp_owner` (`cp_migrator`, `cp_maintenance`, `cp_runtime`, `cp_worker`).  
**Гигиена:** `REVOKE CREATE ON SCHEMA public FROM PUBLIC`; `0` прикладных таблиц в `public`.

### 2.1. Реестр 9 схем `flexcrm_control`

| Схема | Владелец | Назначение | Ключевые таблицы |
|---|---|---|---|
| `ext` | `cp_owner` | Расширения PG 19 | `pgcrypto`, `btree_gist`, `ltree` |
| `meta` | `cp_owner` | Журнал миграций Control Plane | `meta.schema_migrations` |
| `provisioning` | `cp_owner` | Кластеры PG 19, Golden Templates, жизненный цикл `acc_<hex>` | `tenant_pg_clusters`, `tenant_pg_resources`, `golden_templates`, `tenant_pg_lifecycle_operations`, `tenant_pg_lifecycle_outbox` |
| `identity` | `cp_owner` | Глобальная идентичность, сессии, PAT, `rev_epoch` | `users`, `account_memberships`, `sessions`, `personal_access_tokens`, `revocation_epochs` |
| `entitlements` | `cp_owner` | Модульный каталог v2, пулы мест, аллокации, Ed25519 снапшоты v2, котировки, `Tariffler` | `cp_signing_keys`, `cp_catalog_versions`, `cp_catalog_components`, `cp_component_editions`, `cp_price_bands`, `cp_cycle_discounts`, `cp_bundle_discounts`, `cp_feature_key_aliases`, `cp_account_seat_pools`, `cp_seat_allocations`, `cp_entitlement_epoch_heads`, `cp_entitlement_snapshots`, `cp_pricing_quotes`, `cp_entitlement_outbox`, `cp_billable_feed_checkpoints`, `trf_grant_freezes`, `trf_*` |
| `billing` | `cp_owner` | `Billium` AR, `Commerz` витрина, профили продавцов РФ, сверка `iFina`/`AiFina` | `cp_tax_seller_profiles`, `billium_document_delivery`, `cmz_orders`, `cmz_order_groups`, `cmz_fiscal_lines`, `cmz_billing_intents`, `cmz_refunds`, `cp_aifina_export_cursors`, `cp_aifina_facts`, `cp_aifina_reconciliation_runs` |
| `ai_metering` | `cp_owner` | 15-state леджер `ControLLM`, квоты, прайс-листы, квитанции | `cllm_policy_accounts`, `cllm_rate_cards`, `cllm_metering_records`, `cllm_usage_receipts`, `cllm_external_effect_intents`, `cp_ai_budget_routes` |
| `marketplace` | `cp_owner` | Витрина приложений (Tier 1/2/3A `iFina`/3B), версии манифестов, учёт триалов | `cp_marketplace_apps`, `cp_marketplace_app_versions`, `cp_app_trial_ledger`, `cp_marketplace_installations` |
| `integration` | `cp_owner` | Шасси Outbox / Wire Replay Fence | `events`, `deliveries`, `consumer_checkpoints`, `worker_leases`, `wire_commands` |

### 2.2. Точный PostgreSQL 19 DDL ключевых таблиц `flexcrm_control`

#### A. Схемы `ext`, `meta` (миграционный журнал) и `provisioning`

```sql
-- =============================================================================
-- PLANE 1: flexcrm_control | ext, meta, provisioning (Owner: cp_owner)
-- =============================================================================
REVOKE CREATE ON SCHEMA public FROM PUBLIC;

CREATE SCHEMA IF NOT EXISTS ext          AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS meta         AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS provisioning AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS identity     AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS entitlements AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS billing      AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS ai_metering  AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS marketplace  AUTHORIZATION cp_owner;
CREATE SCHEMA IF NOT EXISTS integration  AUTHORIZATION cp_owner;

CREATE EXTENSION IF NOT EXISTS pgcrypto   WITH SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS ltree      WITH SCHEMA ext;

GRANT USAGE ON SCHEMA ext TO cp_migrator, cp_maintenance, cp_runtime, cp_worker;

-- Миграционный журнал Control Plane (заменяет запрещённый public.migrations)
CREATE TABLE meta.schema_migrations (
    seq              integer     NOT NULL UNIQUE CHECK (seq >= 1),
    migration_id     text        PRIMARY KEY CHECK (migration_id ~ '^central:[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+$'),
    cell_id          text        NOT NULL DEFAULT 'central' CHECK (cell_id = 'central'),
    phase            text        NOT NULL CHECK (phase IN ('bootstrap_meta', 'kernel_infra', 'control_plane')),
    ddl_phase        text        NOT NULL DEFAULT 'expand' CHECK (ddl_phase IN ('expand', 'validate', 'contract')),
    checksum_sha256  char(64)    NOT NULL CHECK (checksum_sha256 ~ '^[0-9a-f]{64}$'),
    executed_by_role text        NOT NULL CHECK (executed_by_role = 'cp_migrator'),
    execution_time_ms integer    NOT NULL CHECK (execution_time_ms >= 0),
    applied_at       timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- Реестр Golden Templates и жизненный цикл acc_<hex>
CREATE TABLE provisioning.golden_templates (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    template_name      text        NOT NULL UNIQUE CHECK (template_name ~ '^template_flexcrm_v[0-9]+$'),
    template_version   integer     NOT NULL UNIQUE CHECK (template_version >= 1),
    pg_major           smallint    NOT NULL DEFAULT 19 CHECK (pg_major = 19),
    schema_digest      char(64)    NOT NULL CHECK (schema_digest ~ '^[0-9a-f]{64}$'),
    ed25519_sig        char(128)   NOT NULL CHECK (ed25519_sig ~ '^[0-9a-f]{128}$'),
    signing_kid        text        NOT NULL,
    status             text        NOT NULL CHECK (status IN ('building', 'ready', 'deprecated', 'retired')),
    built_at           timestamptz NOT NULL DEFAULT clock_timestamp(),
    retired_at         timestamptz
);

CREATE TABLE provisioning.tenant_pg_resources (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL UNIQUE,
    subject_ref        text        NOT NULL UNIQUE CHECK (subject_ref ~ '^account:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'),
    cluster_id         uuid        NOT NULL,
    database_name      text        NOT NULL UNIQUE CHECK (database_name ~ '^acc_[0-9a-f]{16,64}$'),
    template_version   integer     NOT NULL CHECK (template_version >= 1),
    schema_digest      char(64)    NOT NULL CHECK (schema_digest ~ '^[0-9a-f]{64}$'),
    lifecycle_state    text        NOT NULL CHECK (lifecycle_state IN (
        'provisioning', 'active', 'migrating', 'suspended', 'legal_hold', 'archived', 'purged'
    )),
    legal_hold_active  boolean     NOT NULL DEFAULT false,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at         timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_tenant_pg_resources_wave ON provisioning.tenant_pg_resources (lifecycle_state, template_version, account_id);
```

#### B. Схема `identity`

```sql
CREATE TABLE identity.users (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    email_norm      text        NOT NULL UNIQUE,
    phone_e164      text        UNIQUE,
    password_hash   text        NOT NULL,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended', 'deactivated', 'erased')),
    mfa_enforced    boolean     NOT NULL DEFAULT false,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE identity.revocation_epochs (
    account_id      uuid        NOT NULL,
    user_id         uuid        NOT NULL,
    rev_epoch       bigint      NOT NULL DEFAULT 1 CHECK (rev_epoch >= 1),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, user_id)
);

CREATE TABLE identity.personal_access_tokens (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    user_id         uuid        NOT NULL REFERENCES identity.users(id) ON DELETE RESTRICT,
    token_prefix    varchar(16) NOT NULL,
    token_sha256    char(64)    NOT NULL UNIQUE CHECK (token_sha256 ~ '^[0-9a-f]{64}$'),
    allowed_scopes  text[]      NOT NULL DEFAULT '{}',
    mcp_tool_allowlist text[]   NULL,
    expires_at      timestamptz NOT NULL,
    revoked_at      timestamptz NULL,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_pat_account_user ON identity.personal_access_tokens (account_id, user_id) WHERE revoked_at IS NULL;
```

#### C. Схема `entitlements` (каталог v2, `cp_account_seat_pools`, `cp_seat_allocations`, `cp_entitlement_snapshots` v2, котировки)

> **Строго по `DECISIONS.md` (`CF-12` / `NL-KEY-012`):** канонический формат слотов — `^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$` (`plan:base`, `app:construction`, `app:construction_external`, `app:accounting`, `addon:collab`, `pack:ai_tokens_10m`).

```sql
CREATE TABLE entitlements.cp_signing_keys (
    key_id          text        PRIMARY KEY CHECK (key_id ~ '^flexcrm:ed25519:[0-9]{4}-[0-9]{2}:[a-z0-9_-]+$'),
    purpose         text        NOT NULL CHECK (purpose IN ('entitlement_snapshot', 'seat_custody', 'billable_feed', 'template_digest')),
    public_key_hex  char(64)    NOT NULL CHECK (public_key_hex ~ '^[0-9a-f]{64}$'),
    secret_ref      text        NOT NULL CHECK (secret_ref LIKE 'secret://%'),
    status          text        NOT NULL CHECK (status IN ('active', 'verify_only', 'revoked')),
    activated_at    timestamptz NOT NULL,
    retired_at      timestamptz CHECK (retired_at IS NULL OR retired_at >= activated_at),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE UNIQUE INDEX uq_cp_signing_keys_active_purpose
    ON entitlements.cp_signing_keys (purpose) WHERE status = 'active';

CREATE TABLE entitlements.cp_catalog_versions (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    version_number  integer     NOT NULL UNIQUE CHECK (version_number > 0),
    schema_version  text        NOT NULL DEFAULT '2.0' CHECK (schema_version = '2.0'),
    manifest_sha256 char(64)    NOT NULL UNIQUE CHECK (manifest_sha256 ~ '^[0-9a-f]{64}$'),
    status          text        NOT NULL CHECK (status IN ('draft', 'published', 'archived')),
    published_at    timestamptz,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE UNIQUE INDEX uq_cp_catalog_versions_single_published
    ON entitlements.cp_catalog_versions (status) WHERE status = 'published';

CREATE TABLE entitlements.cp_catalog_components (
    id                  uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    catalog_version_id  uuid    NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE RESTRICT,
    slot_key            text    NOT NULL CHECK (slot_key ~ '^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$'),
    component_kind      text    NOT NULL CHECK (component_kind IN ('base_plan', 'app_module', 'resource_addon', 'usage_pack')),
    title_ru            text    NOT NULL,
    licensing_mode      text    NOT NULL CHECK (licensing_mode IN (
        'per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats'
    )),
    seat_dependency     text    NOT NULL CHECK (seat_dependency IN (
        'requires_base_seat', 'standalone_external_allowed', 'none'
    )),
    tax_category        text    NOT NULL DEFAULT 'ru_registry_software_license' CHECK (tax_category IN (
        'ru_registry_software_license', 'taxable_standard_service', 'usage_metered_pool'
    )),
    revenue_recognition text    NOT NULL DEFAULT 'ratable_over_period' CHECK (revenue_recognition IN (
        'ratable_over_period', 'upon_consumption'
    )),
    UNIQUE (catalog_version_id, slot_key),
    CONSTRAINT chk_component_licensing_dependency CHECK (
        (licensing_mode = 'per_seat_subset'        AND seat_dependency = 'requires_base_seat') OR
        (licensing_mode = 'per_seat_standalone'    AND seat_dependency = 'standalone_external_allowed') OR
        (licensing_mode = 'account_flat'           AND seat_dependency = 'none') OR
        (licensing_mode = 'hybrid_base_plus_seats' AND seat_dependency IN ('requires_base_seat', 'standalone_external_allowed'))
    )
);

CREATE TABLE entitlements.cp_component_editions (
    id                  uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    component_id        uuid    NOT NULL REFERENCES entitlements.cp_catalog_components(id) ON DELETE RESTRICT,
    edition_code        text    NOT NULL CHECK (edition_code ~ '^[a-z0-9_]+$'),
    currency            char(3) NOT NULL DEFAULT 'RUB',
    billing_cycles      text[]  NOT NULL DEFAULT ARRAY['monthly', 'quarterly', 'annual'],
    flat_fee_minor      bigint  NOT NULL DEFAULT 0 CHECK (flat_fee_minor >= 0),
    tier_mode           text    NOT NULL CHECK (tier_mode IN ('flat_unit', 'graduated', 'volume', 'none')),
    min_qty             integer NOT NULL DEFAULT 1 CHECK (min_qty >= 0),
    max_qty             integer CHECK (max_qty IS NULL OR max_qty >= min_qty),
    unit_step           integer NOT NULL DEFAULT 1 CHECK (unit_step >= 1),
    features_json       jsonb   NOT NULL DEFAULT '{}'::jsonb,
    limits_json         jsonb   NOT NULL DEFAULT '{}'::jsonb,
    trf_plan_version_id uuid,
    cmz_sku_id          uuid,
    UNIQUE (component_id, edition_code)
);

CREATE TABLE entitlements.cp_price_bands (
    id                  uuid      PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    edition_id          uuid      NOT NULL REFERENCES entitlements.cp_component_editions(id) ON DELETE CASCADE,
    qty_range           int4range NOT NULL,
    unit_price_minor    bigint    NOT NULL CHECK (unit_price_minor >= 0),
    CONSTRAINT chk_qty_range_lower_positive CHECK (lower(qty_range) >= 1),
    EXCLUDE USING gist (edition_id WITH =, qty_range WITH &&)
);

CREATE TABLE entitlements.cp_cycle_discounts (
    id                  uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    catalog_version_id  uuid    NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
    billing_cycle       text    NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
    months_multiplier   integer NOT NULL CHECK (months_multiplier IN (1, 3, 12)),
    discount_bps        integer NOT NULL DEFAULT 0 CHECK (discount_bps BETWEEN 0 AND 10000),
    UNIQUE (catalog_version_id, billing_cycle)
);

CREATE TABLE entitlements.cp_bundle_discounts (
    id                    uuid    PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    catalog_version_id    uuid    NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
    bundle_code           text    NOT NULL,
    min_distinct_apps     integer NOT NULL CHECK (min_distinct_apps >= 2),
    eligible_slot_pattern text    NOT NULL DEFAULT '^app:',
    discount_bps          integer NOT NULL CHECK (discount_bps BETWEEN 1 AND 5000),
    priority              integer NOT NULL DEFAULT 100,
    UNIQUE (catalog_version_id, bundle_code)
);

CREATE TABLE entitlements.cp_feature_key_aliases (
    legacy_key    text PRIMARY KEY,
    canonical_key text NOT NULL CHECK (canonical_key ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.(enabled|limit|days)$'),
    deprecated_in text NOT NULL DEFAULT '2.0'
);

-- Пулы мест аккаунтов (авторитетная сериализация Control Plane + храповик grace_excess_seats)
CREATE TABLE entitlements.cp_account_seat_pools (
    id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id          uuid        NOT NULL,
    trf_space_id        uuid        NOT NULL,
    slot_key            text        NOT NULL CHECK (slot_key ~ '^(plan|app):[a-z][a-z0-9_]{1,47}$'),
    edition_code        text        NOT NULL,
    licensing_mode      text        NOT NULL CHECK (licensing_mode IN (
        'per_seat_subset', 'per_seat_standalone', 'hybrid_base_plus_seats'
    )),
    seat_dependency     text        NOT NULL CHECK (seat_dependency IN (
        'requires_base_seat', 'standalone_external_allowed'
    )),
    pool_state          text        NOT NULL DEFAULT 'active' CHECK (pool_state IN (
        'active', 'grace_over_quota', 'read_only_over_quota', 'suspended'
    )),
    purchased_seats     integer     NOT NULL CHECK (purchased_seats >= 0),
    min_committed_seats integer     NOT NULL DEFAULT 0 CHECK (min_committed_seats >= 0),
    grace_excess_seats  integer     NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
    assigned_seats      integer     NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
    app_seat_epoch      bigint      NOT NULL DEFAULT 1 CHECK (app_seat_epoch >= 1),
    grace_started_at    timestamptz,
    grace_ends_at       timestamptz,
    updated_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, slot_key),
    CONSTRAINT chk_pool_capacity_invariant CHECK (
        assigned_seats <= purchased_seats + grace_excess_seats
    ),
    CONSTRAINT chk_grace_excess_only_in_over_quota CHECK (
        grace_excess_seats = 0 OR pool_state IN ('grace_over_quota', 'read_only_over_quota')
    )
);
CREATE INDEX idx_cp_account_seat_pools_account ON entitlements.cp_account_seat_pools (account_id, slot_key);

CREATE OR REPLACE FUNCTION entitlements.enforce_subset_base_seat_cap_v1()
RETURNS trigger
LANGUAGE plpgsql
SET search_path = pg_catalog, entitlements, pg_temp
AS $$
DECLARE
    v_base_purchased integer;
    v_max_app_subset integer;
BEGIN
    IF NEW.slot_key = 'plan:base' THEN
        SELECT COALESCE(MAX(purchased_seats), 0)
          INTO v_max_app_subset
          FROM entitlements.cp_account_seat_pools
         WHERE account_id = NEW.account_id
           AND slot_key <> 'plan:base'
           AND seat_dependency = 'requires_base_seat'
           AND pool_state = 'active';

        IF NEW.pool_state = 'active' AND NEW.purchased_seats < v_max_app_subset THEN
            RAISE EXCEPTION 'base_seats_below_subset_app_pool: base=% < max_subset_app=%',
                NEW.purchased_seats, v_max_app_subset USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.seat_dependency = 'requires_base_seat' AND NEW.pool_state = 'active' THEN
        SELECT purchased_seats
          INTO v_base_purchased
          FROM entitlements.cp_account_seat_pools
         WHERE account_id = NEW.account_id
           AND slot_key = 'plan:base';

        IF v_base_purchased IS NULL OR NEW.purchased_seats > v_base_purchased THEN
            RAISE EXCEPTION 'subset_app_exceeds_base_seats: slot=% app=% > base=%',
                NEW.slot_key, NEW.purchased_seats, COALESCE(v_base_purchased, 0) USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;
REVOKE ALL ON FUNCTION entitlements.enforce_subset_base_seat_cap_v1() FROM PUBLIC;

CREATE TRIGGER trg_enforce_subset_base_seat_cap
    BEFORE INSERT OR UPDATE ON entitlements.cp_account_seat_pools
    FOR EACH ROW EXECUTE FUNCTION entitlements.enforce_subset_base_seat_cap_v1();

-- Реестр аллокаций мест (PG 19 ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE)
CREATE TABLE entitlements.cp_seat_allocations (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    pool_id           uuid        NOT NULL REFERENCES entitlements.cp_account_seat_pools(id) ON DELETE RESTRICT,
    account_id        uuid        NOT NULL,
    slot_key          text        NOT NULL CHECK (slot_key ~ '^(plan|app):[a-z][a-z0-9_]{1,47}$'),
    user_id           uuid        NOT NULL,
    trf_allocation_id uuid,
    seat_ordinal      integer     NOT NULL CHECK (seat_ordinal >= 1),
    state             text        NOT NULL CHECK (state IN (
        'reserved_lease', 'active', 'blocked_over_quota', 'released'
    )),
    is_pinned         boolean     NOT NULL DEFAULT false,
    custody_proof     bytea       NOT NULL CHECK (octet_length(custody_proof) = 64),
    signing_kid       text        NOT NULL REFERENCES entitlements.cp_signing_keys(key_id) ON DELETE RESTRICT,
    idempotency_key   text        NOT NULL CHECK (length(idempotency_key) BETWEEN 8 AND 160),
    lease_expires_at  timestamptz,
    assigned_by       uuid        NOT NULL,
    assigned_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    released_at       timestamptz,
    release_reason    text,
    UNIQUE (account_id, idempotency_key),
    CONSTRAINT chk_seat_release_timestamp CHECK ((state = 'released') = (released_at IS NOT NULL))
);
CREATE UNIQUE INDEX uq_cp_seat_active_user_slot
    ON entitlements.cp_seat_allocations (account_id, slot_key, user_id)
    WHERE state IN ('reserved_lease', 'active', 'blocked_over_quota');
CREATE INDEX idx_cp_seat_lease_sweeper
    ON entitlements.cp_seat_allocations (lease_expires_at)
    WHERE state = 'reserved_lease';

-- Монотонные головы эпох и подписанные Ed25519 EntitlementSnapshots v2 (< 16 KiB)
CREATE TABLE entitlements.cp_entitlement_epoch_heads (
    space_id       uuid        NOT NULL,
    account_id     uuid        NOT NULL,
    policy_epoch   bigint      NOT NULL DEFAULT 1 CHECK (policy_epoch >= 1),
    app_seat_epoch bigint      NOT NULL DEFAULT 1 CHECK (app_seat_epoch >= 1),
    updated_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (space_id, account_id)
);

CREATE TABLE entitlements.cp_entitlement_snapshots (
    id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    space_id       uuid        NOT NULL,
    account_id     uuid        NOT NULL,
    policy_epoch   bigint      NOT NULL CHECK (policy_epoch >= 1),
    app_seat_epoch bigint      NOT NULL CHECK (app_seat_epoch >= 1),
    schema_version text        NOT NULL DEFAULT 'entitlement.snapshot.v2'
        CHECK (schema_version IN ('entitlement.snapshot.v1', 'entitlement.snapshot.v2')),
    payload_jcs    text        NOT NULL CHECK (octet_length(payload_jcs) BETWEEN 2 AND 16384),
    payload_sha256 char(64)    NOT NULL CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
    key_id         text        NOT NULL REFERENCES entitlements.cp_signing_keys(key_id) ON DELETE RESTRICT,
    ed25519_sig    char(128)   NOT NULL CHECK (ed25519_sig ~ '^[0-9a-f]{128}$'),
    issued_at      timestamptz NOT NULL,
    expires_at     timestamptz NOT NULL,
    stale_until    timestamptz NOT NULL,
    CONSTRAINT chk_snapshot_ttl_bounds CHECK (expires_at > issued_at AND stale_until >= expires_at),
    UNIQUE (space_id, account_id, policy_epoch)
);
CREATE INDEX idx_cp_entitlement_snapshots_account_epoch
    ON entitlements.cp_entitlement_snapshots (account_id, policy_epoch DESC);

-- Зафиксированные котировки TariffPriceCalculator (TTL 15 мин, 0 float)
CREATE TABLE entitlements.cp_pricing_quotes (
    id                  uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id          uuid        NOT NULL,
    catalog_version_id  uuid        NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE RESTRICT,
    base_revision_id    uuid,
    quote_jcs_hash      char(64)    NOT NULL CHECK (quote_jcs_hash ~ '^[0-9a-f]{64}$'),
    currency            char(3)     NOT NULL DEFAULT 'RUB',
    billing_cycle       text        NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
    tax_regime          text        NOT NULL CHECK (tax_regime IN (
        'vat_exempt_149_2_26', 'vat_22', 'vat_0', 'usn_no_vat', 'usn_vat_5', 'usn_vat_7'
    )),
    proration_anchor_at timestamptz,
    effective_at        timestamptz NOT NULL,
    subtotal_net_minor  bigint      NOT NULL,
    discount_minor      bigint      NOT NULL DEFAULT 0,
    proration_net_minor bigint      NOT NULL DEFAULT 0,
    vat_minor           bigint      NOT NULL DEFAULT 0,
    total_payable_minor bigint      NOT NULL,
    request_payload     jsonb       COMPRESSION lz4 NOT NULL,
    breakdown_payload   jsonb       COMPRESSION lz4 NOT NULL,
    status              text        NOT NULL DEFAULT 'locked' CHECK (status IN ('locked', 'consumed', 'expired')),
    expires_at          timestamptz NOT NULL,
    consumed_invoice_id uuid,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_cp_pricing_quotes_account ON entitlements.cp_pricing_quotes (account_id, status, expires_at);

CREATE TABLE entitlements.cp_entitlement_outbox (
    id             uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id     uuid        NOT NULL,
    policy_epoch   bigint      NOT NULL CHECK (policy_epoch >= 1),
    severity       text        NOT NULL CHECK (severity IN ('normal', 'kill_switch')),
    payload_json   jsonb       COMPRESSION lz4 NOT NULL,
    published_at   timestamptz,
    created_at     timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_cp_entitlement_outbox_pending
    ON entitlements.cp_entitlement_outbox (severity, created_at) WHERE published_at IS NULL;

CREATE TABLE entitlements.cp_billable_feed_checkpoints (
    account_id     uuid        NOT NULL,
    feed_code      text        NOT NULL,
    last_seq       bigint      NOT NULL DEFAULT 0 CHECK (last_seq >= 0),
    updated_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, feed_code)
);
```

#### D. Схема `billing` (вкл. `cp_aifina_export_cursors`, `cp_aifina_facts`, `cp_aifina_reconciliation_runs`)

```sql
CREATE TABLE billing.cp_tax_seller_profiles (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    seller_ref        text        NOT NULL UNIQUE,
    inn               varchar(12) NOT NULL CHECK (inn ~ '^[0-9]{10,12}$'),
    kpp               varchar(9)  CHECK (kpp IS NULL OR kpp ~ '^[0-9]{9}$'),
    tax_regime        text        NOT NULL CHECK (tax_regime IN ('osno_vat_22', 'usn_no_vat', 'usn_vat_5', 'usn_vat_7')),
    ru_registry_no    text,
    edo_operator_code text,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE billing.cp_aifina_export_cursors (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    installation_ref  text        NOT NULL,
    seller_ref        text        NOT NULL,
    environment       text        NOT NULL,
    consumer_id       text        NOT NULL DEFAULT 'aifina_gl_primary',
    last_exported_seq bigint      NOT NULL DEFAULT 0,
    last_acked_seq    bigint      NOT NULL DEFAULT 0 CHECK (last_acked_seq BETWEEN 0 AND last_exported_seq),
    last_fact_ref     text,
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (installation_ref, seller_ref, environment, consumer_id)
);

CREATE TABLE billing.cp_aifina_facts (
    installation_ref  text   NOT NULL,
    seller_ref        text   NOT NULL,
    environment       text   NOT NULL,
    seq               bigint GENERATED ALWAYS AS IDENTITY,
    source_fact_ref   text   NOT NULL,
    native_fact_ref   text   NOT NULL,
    payload           jsonb  COMPRESSION lz4 NOT NULL,
    PRIMARY KEY (installation_ref, seller_ref, environment, seq),
    UNIQUE (installation_ref, seller_ref, environment, source_fact_ref),
    UNIQUE (installation_ref, seller_ref, environment, native_fact_ref)
);

CREATE TABLE billing.cp_aifina_reconciliation_runs (
    id                    uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    installation_ref      text        NOT NULL,
    seller_ref            text        NOT NULL,
    environment           text        NOT NULL,
    period_start          date        NOT NULL,
    period_end            date        NOT NULL CHECK (period_end >= period_start),
    watermark_seq         bigint      NOT NULL CHECK (watermark_seq >= 0),
    currency_code         char(3)     NOT NULL DEFAULT 'RUB',
    ar_open_62_01_minor   bigint      NOT NULL CHECK (ar_open_62_01_minor >= 0),
    gl_open_62_01_minor   bigint      NOT NULL CHECK (gl_open_62_01_minor >= 0),
    ar_advances_62_02_minor bigint    NOT NULL CHECK (ar_advances_62_02_minor >= 0),
    gl_advances_62_02_minor bigint    NOT NULL CHECK (gl_advances_62_02_minor >= 0),
    delta_62_01_minor     bigint      GENERATED ALWAYS AS (ar_open_62_01_minor - gl_open_62_01_minor) STORED,
    delta_62_02_minor     bigint      GENERATED ALWAYS AS (ar_advances_62_02_minor - gl_advances_62_02_minor) STORED,
    status                text        NOT NULL CHECK (status IN ('matched', 'mismatch', 'resolved')),
    break_diagnostics     jsonb       COMPRESSION lz4 NOT NULL CHECK (jsonb_typeof(break_diagnostics) = 'array'),
    created_at            timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT chk_aifina_reconcile_matched CHECK (
        status <> 'matched' OR (
            delta_62_01_minor = 0 AND delta_62_02_minor = 0 AND break_diagnostics = '[]'::jsonb
        )
    )
);
CREATE INDEX idx_cp_aifina_reconciliation_lookup
    ON billing.cp_aifina_reconciliation_runs
    (installation_ref, seller_ref, environment, period_start, period_end, watermark_seq DESC, created_at DESC, id DESC);
```

*(Таблицы вендоров `billing.billium_*` и `billing.cmz_*` располагаются в этой же схеме `billing` с `ENABLE + FORCE RLS` и 4-командной матрицей раздела 4.)*

#### E. Схемы `ai_metering`, `marketplace` и `integration`

```sql
-- ai_metering (ControLLM 15-state ledger + маршруты бюджетов)
CREATE TABLE ai_metering.cp_ai_budget_routes (
    account_id        uuid        PRIMARY KEY,
    policy_account_id uuid        NOT NULL,
    tier_code         text        NOT NULL,
    monthly_cap_minor bigint      NOT NULL CHECK (monthly_cap_minor >= 0),
    overdraft_allowed boolean     NOT NULL DEFAULT false,
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE ai_metering.cllm_metering_records (
    id                uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    operation_id      uuid        NOT NULL,
    model_id          text        NOT NULL,
    state             text        NOT NULL CHECK (state IN (
        'reserved', 'dispatched', 'captured', 'released', 'overdraft', 'reconciled'
    )),
    reserved_minor    bigint      NOT NULL CHECK (reserved_minor >= 0),
    captured_minor    bigint      NOT NULL DEFAULT 0 CHECK (captured_minor >= 0),
    input_tokens      integer     NOT NULL DEFAULT 0 CHECK (input_tokens >= 0),
    output_tokens     integer     NOT NULL DEFAULT 0 CHECK (output_tokens >= 0),
    recorded_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (recorded_at, id),
    UNIQUE (recorded_at, account_id, operation_id)
) PARTITION BY RANGE (recorded_at);
CREATE INDEX idx_cllm_metering_account ON ai_metering.cllm_metering_records (account_id, recorded_at DESC);

-- marketplace (витрина Tier 1 BlueprintPack, Tier 2 NativeVertical, Tier 3A iFina/Sibling, Tier 3B Partner)
CREATE TABLE marketplace.cp_marketplace_apps (
    id                   uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    app_code             text        NOT NULL UNIQUE CHECK (app_code ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
    seller_id            uuid        NOT NULL,
    delivery_tier        text        NOT NULL CHECK (delivery_tier IN ('blueprint_pack', 'native_vertical', 'external_app')),
    trust_tier           text        NOT NULL CHECK (trust_tier IN (
        'first_party_core', 'first_party_vertical', 'first_party_sibling', 'verified_partner'
    )),
    tariff_slot          text        NOT NULL CHECK (tariff_slot ~ '^(plan|app|addon|pack):[a-z][a-z0-9_]{1,47}$'),
    pricing_model        text        NOT NULL CHECK (pricing_model IN (
        'free', 'included_in_tariff', 'per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats'
    )),
    published_version_id uuid        NULL,
    review_status        text        NOT NULL DEFAULT 'draft' CHECK (review_status IN ('draft', 'in_review', 'published', 'suspended')),
    ru_152fz_attested    boolean     NOT NULL DEFAULT false,
    created_at           timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at           timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE marketplace.cp_marketplace_app_versions (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    app_id          uuid        NOT NULL REFERENCES marketplace.cp_marketplace_apps(id) ON DELETE CASCADE,
    version         text        NOT NULL CHECK (version ~ '^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-[0-9A-Za-z.-]+)?$'),
    manifest_json   jsonb       COMPRESSION lz4 NOT NULL,
    manifest_sha256 char(64)    NOT NULL CHECK (manifest_sha256 ~ '^[0-9a-f]{64}$'),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (app_id, version)
);

CREATE TABLE marketplace.cp_app_trial_ledger (
    account_id             uuid        NOT NULL,
    app_code               text        NOT NULL,
    first_trial_started_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, app_code)
);

CREATE TABLE marketplace.cp_marketplace_installations (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    app_id            uuid        NOT NULL REFERENCES marketplace.cp_marketplace_apps(id) ON DELETE RESTRICT,
    app_version_id    uuid        NOT NULL REFERENCES marketplace.cp_marketplace_app_versions(id) ON DELETE RESTRICT,
    status            text        NOT NULL CHECK (status IN ('trialing', 'active', 'grace_over_quota', 'suspended', 'revoked')),
    installed_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, app_id)
);
CREATE INDEX idx_cp_mp_installations_account ON marketplace.cp_marketplace_installations (account_id, status);
```

*(Схема `integration` в `flexcrm_control` идентична структуре `integration.*` шасси `packages/outbox` + `packages/wire`, приведённой в разделе 3.2.A, с владельцем `cp_owner` и ролями `cp_runtime`/`cp_worker`/`cp_maintenance`.)*

---
