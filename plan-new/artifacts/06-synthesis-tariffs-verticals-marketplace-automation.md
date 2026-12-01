# Wave 1 Engineering Synthesis R3: Модульная тарификация (#9), VerticalHost SDK (#10), Автоматизация и Маркетплейс (#20)

## 0. Стратегический вектор (`brief.txt`) и дефекты текущего среза

### 0.1. Продуктово-архитектурный вектор
1. **Ближайший горизонт (1st-Party Core + Verticals + Sibling Services):** основные отраслевые решения разрабатываются внутри контура компании (`Tier 1 BlueprintPack` и `Tier 2 NativeVertical` в `modules/verticals/<Name>`), а собственные тяжёлые внешние пакеты с отдельными БД — прежде всего финансово-учётная/биллинговая система **`iFina` / `AiFina`** (аналог 1С/ERP) и смежные внутренние сервисы — интегрируются как **Federated 1st-Party Sibling Apps** под **единой бесшовной оболочкой FlexCRM**. Пользователь видит единый интерфейс, сквозную навигацию (`AppPlacements`), единые права (`AzGuard` + `AppSeat`) и единый счёт (`Co-Terming`), не ощущая границ между монолитом `apps/crm` и внешними БД `iFina`.
2. **Дальний горизонт без переделки ядра (Open Marketplace Ready):** все швы расширения (`VerticalHost SDK`, манифесты, `AppPlacements`, `OAuth 2.1 + Proxyma`, федерация MCP, `Commerz order_groups`) проектируются с нулевым доверием к внешнему коду (0 байт стороннего PHP/JS в процессе/DOM хоста), чтобы открытие `Tier 3 ExternalApp` для сторонних партнёров не потребовало ни одной правки ядра.

### 0.2. Дефекты текущей кодовой базы, подлежащие устранению
- **`TariffCatalog.php:12,24-39` и `TarifflerAccountEntitlementSeeder.php:42,151-155`:** захардкожены `TIERS = ['solo', 'smb_pro', 'enterprise']` и заглушка `funding_mode === 'pre_billing_stub'`; конфиг `apps/central/config/tariffler.php` использует коннект `'central'` вместо канонического `'control_plane'`.
- **`architecture/manifests/tariff-catalog.json`:** дубликаты ключей (`vaulter.collab` vs `vaulter.collab.enabled`, `vaulter.sheets` vs `vaulter.sheets.enabled`, `attendance.enabled` vs `attendance.core.enabled`) и конфликт на `enterprise` (`ai.mcp.enabled: false` при `mcp.write.enabled: true`).
- **`AcquireSeatAction.php:21,33` и `AssignVerticalSlotAction.php`:** плоская метрика `QuotaMetrics::SEAT_METRIC`, хардкод ролей `['company_owner', 'company_admin']`, включение вертикали на весь аккаунт без `purchased_seats`, без `transferAppSeat` и без каскада при деактивации сотрудника.
- **Split-brain в `packages/kernel`:** сосуществуют два несовместимых `TariffGatePort` (`FlexChassis\Kernel\Entitlements\TariffGatePort` и `FlexChassis\Kernel\Ports\TariffGatePort`) без `requireAppSeat()` и без различения `Read` / `Mutate`.
- **Загрязнение ядра отраслевыми литералами:** строительная роль `CnsSubcontractorViewer` зашита в `SystemRoleCatalogDefinition.php:33`, литералы `'vertical_object'`/`'cns_object'` — в `FilesEntityAclConsumer.php:29`, а безликий `'vertical_record'` в `EntityReference.php:11` роняет `WireEntityAclAuthority.php:62` с HTTP 503.
- **Слепое пятно статического анализа и инверсия слоёв:** `FlexCrm\Verticals\*` выпадает из `tools/deptrac/layers.yaml`; системные примитивы заперты внутри доменных модулей (`WakeupDriver` в `modules/crm/Tasks` $\to$ поднять в `sys.wakeups`, `ExternalEgress`/Proxyma в `modules/ai` $\to$ поднять в `sys.egress`, `DynamicProcesses`/`DagEngine` в `modules/crm` $\to$ поднять в `core.workflows`).

---

## 1. Модульная тарификация, Per-Seat/Per-App лицензии и калькулятор (#9)

### 1.1. Двухплоскостная модель, ортогональные слоты и граница тарификации UX
- **Плоскость 1 — Control Plane (`apps/central`, PG 19 `flexcrm_control`, коннект `'control_plane'`):** владеет иммутабельным каталогом (`entitlements.cp_catalog_*`, сидируемым из GitOps-манифеста `architecture/manifests/tariff-catalog.v2.json` с синхронизацией в `trf_*` и `cmz_*`), пулами мест `cp_account_seat_pools`, реестром аллокаций `cp_seat_allocations`, котировками `cp_pricing_quotes`, подпиской Ed25519 снапшотов, AR-биллингом `Billium` (`billium_*`), витриной `Commerz` (`cmz_*`, без `commerz-subscriptions`) и пулами `ControLLM` (`cllm_*`).
- **Плоскость 2 — Tenant Data Plane (`apps/crm`, PG 19 `acc_<hex>`, схема `access.*`):** хранит локальную проекцию лимитов пулов `access.acc_seat_pool_caps` и пофамильных назначений `access.acc_app_seat_assignments` под `ENABLE + FORCE ROW LEVEL SECURITY`, защищённую монотонной эпохой `app_seat_epoch` и Ed25519-подписью `custody_proof` каждой строки.
- **4 типа ортогональных слотов (`slot_key`) и 4 класса квот:**
  - `base:plan` — пул активных сотрудников аккаунта (прогрессивная шкала) + всё горизонтальное ядро CRM и Цифрового офиса (контакты, компании, сделки, задачи, оргструктура, мессенджер Chatom, диск Vaulter, лента SocKit, универсальные карточки связей).
  - `app:<slug>` — отраслевые и специализированные приложения (`app:construction`, `app:accounting`, `app:hotel`, `app:ifina`). **Граница тарификации (урок Odoo):** чтение универсальных карточек-превью (статус, базовый бейдж, общие треды и файлы по ACL) включено в `base:plan` для всех сотрудников без скрытых доплат; слот `app:<slug>` лицензирует **только вход в специализированное рабочее место вертикали** (шахматка, смета, учётный регистр) и **доменные мутации**.
  - `addon:<slug>` — ресурсные и функциональные пакеты аккаунта (`addon:storage_10gb`, `addon:extra_company`, `addon:compliance_archive`).
  - `pool:<slug>` — расходуемые пакеты (`pool:ai_credits_1m` в `ControLLM`, признание выручки `upon_consumption`).
  - **Классы квот:** Class A — булевы флаги фич в снапшоте (`*.enabled`); Class B — пользовательские места (авторитетная сериализация в Control Plane); Class C — лимиты записей в tenant-БД под `pg_try_advisory_xact_lock` (отвязаны от числа сотрудников!); Class D — байты `Vaulter` и кредиты `ControLLM`.

### 1.2. Четыре режима лицензирования и храповик вместимости
Каждый компонент задаёт пару `(licensing_mode, seat_dependency)`:
1. **`per_seat_subset` (`requires_base_seat`):** подмножество штата CRM (напр., 10 прорабов из 100 сотрудников). Инвариант в `active`: $0 \le \text{assigned\_seats} \le \text{purchased\_seats} \le \text{base\_purchased\_seats}$.
2. **`per_seat_standalone` (`standalone_external_allowed`):** внешние подрядчики, технадзор, аудиторы без расхода `base:plan`. Инвариант: $0 \le \text{assigned\_seats} \le \text{purchased\_seats}$ (может превышать `base_purchased_seats`).
3. **`account_flat` (`none`):** на весь аккаунт без пофамильных мест.
4. **`hybrid_base_plus_seats` (`requires_base_seat` | `standalone_external_allowed`):** абонентская база модуля `flat_fee_minor` + плата за каждое место.

**Храповик вместимости (`grace_excess_seats`):** в таблице пула действует `CHECK (assigned_seats <= purchased_seats + grace_excess_seats)`, где `grace_excess_seats > 0` допустимо только в `grace_over_quota` / `read_only_over_quota`. При даунгрейде $10 \to 5$ выставляется `purchased_seats = 5`, `grace_excess_seats = GREATEST(0, assigned_seats - 5)` и `pool_state = 'grace_over_quota'`. Выдача новых мест требует `pool_state = 'active' AND assigned_seats < purchased_seats`; при откреплении лишних мест `grace_excess_seats` сжимается до `0`, автоматически возвращая пул в `active`.

### 1.3. PostgreSQL 19 DDL: Control Plane (`entitlements.*`) и Tenant Plane (`access.*`)

```sql
-- =============================================================================
-- PLANE 1: CONTROL PLANE (DB: flexcrm_control, connection: 'control_plane')
-- =============================================================================
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE SCHEMA IF NOT EXISTS entitlements;

CREATE TABLE entitlements.cp_catalog_versions (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    version_number integer NOT NULL UNIQUE CHECK (version_number > 0),
    schema_version text NOT NULL DEFAULT '2.0' CHECK (schema_version = '2.0'),
    manifest_sha256 char(64) NOT NULL UNIQUE,
    status text NOT NULL CHECK (status IN ('draft', 'published', 'archived')),
    published_at timestamptz,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX uq_cp_catalog_versions_single_published
    ON entitlements.cp_catalog_versions ((status))
    WHERE status = 'published';

CREATE TABLE entitlements.cp_catalog_components (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    catalog_version_id uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE RESTRICT,
    slot_key text NOT NULL CHECK (slot_key ~ '^(base:plan|app:[a-z0-9_]+|addon:[a-z0-9_]+|pool:[a-z0-9_]+)$'),
    component_kind text NOT NULL CHECK (component_kind IN ('base_plan', 'app_module', 'resource_addon', 'usage_pool')),
    title_ru text NOT NULL,
    licensing_mode text NOT NULL CHECK (licensing_mode IN (
        'per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats'
    )),
    seat_dependency text NOT NULL CHECK (seat_dependency IN (
        'requires_base_seat', 'standalone_external_allowed', 'none'
    )),
    tax_category text NOT NULL DEFAULT 'ru_registry_software_license' CHECK (tax_category IN (
        'ru_registry_software_license', 'taxable_standard_service', 'usage_metered_pool'
    )),
    revenue_recognition text NOT NULL DEFAULT 'ratable_over_period' CHECK (revenue_recognition IN (
        'ratable_over_period', 'upon_consumption'
    )),
    UNIQUE (catalog_version_id, slot_key),
    CONSTRAINT chk_component_licensing_dependency CHECK (
        (licensing_mode = 'per_seat_subset' AND seat_dependency = 'requires_base_seat') OR
        (licensing_mode = 'per_seat_standalone' AND seat_dependency = 'standalone_external_allowed') OR
        (licensing_mode = 'account_flat' AND seat_dependency = 'none') OR
        (licensing_mode = 'hybrid_base_plus_seats' AND seat_dependency IN ('requires_base_seat', 'standalone_external_allowed'))
    )
);

CREATE TABLE entitlements.cp_component_editions (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    component_id uuid NOT NULL REFERENCES entitlements.cp_catalog_components(id) ON DELETE RESTRICT,
    edition_code text NOT NULL CHECK (edition_code ~ '^[a-z0-9_]+$'),
    currency char(3) NOT NULL DEFAULT 'RUB',
    billing_cycles text[] NOT NULL DEFAULT ARRAY['monthly', 'quarterly', 'annual'],
    flat_fee_minor bigint NOT NULL DEFAULT 0 CHECK (flat_fee_minor >= 0),
    tier_mode text NOT NULL CHECK (tier_mode IN ('flat_unit', 'graduated', 'volume', 'none')),
    min_qty integer NOT NULL DEFAULT 1 CHECK (min_qty >= 0),
    max_qty integer CHECK (max_qty IS NULL OR max_qty >= min_qty),
    unit_step integer NOT NULL DEFAULT 1 CHECK (unit_step >= 1),
    features_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    limits_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    trf_plan_version_id uuid,
    cmz_sku_id uuid,
    UNIQUE (component_id, edition_code)
);

CREATE TABLE entitlements.cp_price_bands (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    edition_id uuid NOT NULL REFERENCES entitlements.cp_component_editions(id) ON DELETE CASCADE,
    qty_range int4range NOT NULL,
    unit_price_minor bigint NOT NULL CHECK (unit_price_minor >= 0),
    CONSTRAINT chk_qty_range_lower_positive CHECK (lower(qty_range) >= 1),
    EXCLUDE USING gist (edition_id WITH =, qty_range WITH &&)
);

CREATE TABLE entitlements.cp_cycle_discounts (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    catalog_version_id uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
    billing_cycle text NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
    months_multiplier integer NOT NULL CHECK (months_multiplier IN (1, 3, 12)),
    discount_bps integer NOT NULL DEFAULT 0 CHECK (discount_bps BETWEEN 0 AND 10000),
    UNIQUE (catalog_version_id, billing_cycle)
);

CREATE TABLE entitlements.cp_bundle_discounts (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    catalog_version_id uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id) ON DELETE CASCADE,
    bundle_code text NOT NULL,
    min_distinct_apps integer NOT NULL CHECK (min_distinct_apps >= 2),
    eligible_slot_pattern text NOT NULL DEFAULT '^app:',
    discount_bps integer NOT NULL CHECK (discount_bps BETWEEN 1 AND 5000),
    priority integer NOT NULL DEFAULT 100,
    UNIQUE (catalog_version_id, bundle_code)
);

CREATE TABLE entitlements.cp_feature_key_aliases (
    legacy_key text PRIMARY KEY,
    canonical_key text NOT NULL CHECK (canonical_key ~ '^[a-z0-9_]+(\.[a-z0-9_]+)+\.enabled$'),
    deprecated_in text NOT NULL DEFAULT '2.0'
);

INSERT INTO entitlements.cp_feature_key_aliases (legacy_key, canonical_key) VALUES
    ('vaulter.collab', 'vaulter.collab.enabled'),
    ('vaulter.sheets', 'vaulter.sheets.enabled'),
    ('attendance.enabled', 'attendance.core.enabled')
ON CONFLICT (legacy_key) DO NOTHING;

CREATE TABLE entitlements.cp_account_seat_pools (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id uuid NOT NULL,
    trf_space_id uuid NOT NULL,
    slot_key text NOT NULL,
    edition_code text NOT NULL,
    licensing_mode text NOT NULL CHECK (licensing_mode IN (
        'per_seat_subset', 'per_seat_standalone', 'hybrid_base_plus_seats'
    )),
    seat_dependency text NOT NULL CHECK (seat_dependency IN (
        'requires_base_seat', 'standalone_external_allowed'
    )),
    pool_state text NOT NULL DEFAULT 'active' CHECK (pool_state IN (
        'active', 'grace_over_quota', 'read_only_over_quota', 'suspended'
    )),
    purchased_seats integer NOT NULL CHECK (purchased_seats >= 0),
    min_committed_seats integer NOT NULL DEFAULT 0 CHECK (min_committed_seats >= 0),
    grace_excess_seats integer NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
    assigned_seats integer NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
    app_seat_epoch bigint NOT NULL DEFAULT 1 CHECK (app_seat_epoch >= 1),
    grace_started_at timestamptz,
    grace_ends_at timestamptz,
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, slot_key),
    CONSTRAINT chk_pool_capacity_invariant CHECK (
        assigned_seats <= purchased_seats + grace_excess_seats
    ),
    CONSTRAINT chk_grace_excess_only_in_over_quota CHECK (
        (grace_excess_seats = 0) OR (pool_state IN ('grace_over_quota', 'read_only_over_quota'))
    )
);

CREATE OR REPLACE FUNCTION entitlements.enforce_subset_base_seat_cap()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    v_base_purchased integer;
    v_max_app_subset integer;
BEGIN
    IF NEW.slot_key = 'base:plan' THEN
        SELECT COALESCE(MAX(purchased_seats), 0)
          INTO v_max_app_subset
          FROM entitlements.cp_account_seat_pools
         WHERE account_id = NEW.account_id
           AND slot_key <> 'base:plan'
           AND seat_dependency = 'requires_base_seat'
           AND pool_state = 'active';

        IF NEW.pool_state = 'active' AND NEW.purchased_seats < v_max_app_subset THEN
            RAISE EXCEPTION 'base_seats_below_subset_app_pool: base=% < max_subset_app=%',
                NEW.purchased_seats, v_max_app_subset
                USING ERRCODE = '23514';
        END IF;
    ELSIF NEW.seat_dependency = 'requires_base_seat' AND NEW.pool_state = 'active' THEN
        SELECT purchased_seats
          INTO v_base_purchased
          FROM entitlements.cp_account_seat_pools
         WHERE account_id = NEW.account_id
           AND slot_key = 'base:plan';

        IF v_base_purchased IS NULL OR NEW.purchased_seats > v_base_purchased THEN
            RAISE EXCEPTION 'subset_app_exceeds_base_seats: slot=% app=% > base=%',
                NEW.slot_key, NEW.purchased_seats, COALESCE(v_base_purchased, 0)
                USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_enforce_subset_base_seat_cap
    BEFORE INSERT OR UPDATE ON entitlements.cp_account_seat_pools
    FOR EACH ROW EXECUTE FUNCTION entitlements.enforce_subset_base_seat_cap();

CREATE TABLE entitlements.cp_seat_allocations (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    pool_id uuid NOT NULL REFERENCES entitlements.cp_account_seat_pools(id) ON DELETE RESTRICT,
    account_id uuid NOT NULL,
    slot_key text NOT NULL,
    user_id uuid NOT NULL,
    trf_allocation_id uuid,
    seat_ordinal integer NOT NULL CHECK (seat_ordinal >= 1),
    state text NOT NULL CHECK (state IN (
        'reserved_lease', 'active', 'blocked_over_quota', 'released'
    )),
    is_pinned boolean NOT NULL DEFAULT false,
    custody_proof bytea NOT NULL,
    signing_kid text NOT NULL,
    idempotency_key text NOT NULL,
    lease_expires_at timestamptz,
    assigned_by uuid NOT NULL,
    assigned_at timestamptz NOT NULL DEFAULT now(),
    released_at timestamptz,
    release_reason text,
    UNIQUE (account_id, idempotency_key)
);

CREATE UNIQUE INDEX uq_cp_seat_active_user_slot
    ON entitlements.cp_seat_allocations (account_id, slot_key, user_id)
    WHERE state IN ('reserved_lease', 'active', 'blocked_over_quota');

CREATE INDEX idx_cp_seat_lease_sweeper
    ON entitlements.cp_seat_allocations (lease_expires_at)
    WHERE state = 'reserved_lease';

CREATE TABLE entitlements.cp_pricing_quotes (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id uuid,
    catalog_version_id uuid NOT NULL REFERENCES entitlements.cp_catalog_versions(id),
    base_revision_id uuid,
    quote_jcs_hash char(64) NOT NULL,
    currency char(3) NOT NULL DEFAULT 'RUB',
    billing_cycle text NOT NULL CHECK (billing_cycle IN ('monthly', 'quarterly', 'annual')),
    tax_regime text NOT NULL CHECK (tax_regime IN (
        'vat_exempt_149_2_26', 'vat_22', 'vat_0', 'usn_no_vat', 'usn_vat_5', 'usn_vat_7'
    )),
    proration_anchor_at timestamptz,
    effective_at timestamptz NOT NULL,
    subtotal_net_minor bigint NOT NULL,
    discount_minor bigint NOT NULL DEFAULT 0,
    proration_net_minor bigint NOT NULL DEFAULT 0,
    vat_minor bigint NOT NULL DEFAULT 0,
    total_payable_minor bigint NOT NULL,
    request_payload jsonb NOT NULL,
    breakdown_payload jsonb NOT NULL,
    status text NOT NULL DEFAULT 'locked' CHECK (status IN ('locked', 'consumed', 'expired')),
    expires_at timestamptz NOT NULL,
    consumed_invoice_id uuid,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX idx_cp_pricing_quotes_account_active
    ON entitlements.cp_pricing_quotes (account_id, status, expires_at);

-- =============================================================================
-- PLANE 2: TENANT DATA PLANE (DB: acc_<hex>, schema: access)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS access;

CREATE TABLE access.acc_seat_pool_caps (
    account_id uuid NOT NULL,
    slot_key text NOT NULL CHECK (slot_key ~ '^(base:plan|app:[a-z0-9_]+)$'),
    edition_code text NOT NULL,
    seat_dependency text NOT NULL CHECK (seat_dependency IN ('requires_base_seat', 'standalone_external_allowed')),
    pool_state text NOT NULL CHECK (pool_state IN (
        'active', 'grace_over_quota', 'read_only_over_quota', 'suspended'
    )),
    purchased_seats integer NOT NULL CHECK (purchased_seats >= 0),
    grace_excess_seats integer NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
    assigned_seats integer NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
    app_seat_epoch bigint NOT NULL CHECK (app_seat_epoch >= 1),
    grace_ends_at timestamptz,
    synced_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, slot_key),
    CONSTRAINT chk_tenant_pool_cap CHECK (assigned_seats <= purchased_seats + grace_excess_seats)
);

ALTER TABLE access.acc_seat_pool_caps ENABLE ROW LEVEL SECURITY;
ALTER TABLE access.acc_seat_pool_caps FORCE ROW LEVEL SECURITY;

CREATE POLICY p_acc_seat_pool_caps_tenant_isolation
    ON access.acc_seat_pool_caps AS PERMISSIVE FOR ALL TO flexcrm_tenant_app
    USING (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid));

CREATE TABLE access.acc_app_seat_assignments (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id uuid NOT NULL,
    user_id uuid NOT NULL,
    slot_key text NOT NULL,
    cp_allocation_id uuid NOT NULL UNIQUE,
    seat_ordinal integer NOT NULL CHECK (seat_ordinal >= 1),
    is_pinned boolean NOT NULL DEFAULT false,
    status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'blocked_over_quota')),
    custody_proof bytea NOT NULL,
    signing_kid text NOT NULL,
    assigned_epoch bigint NOT NULL CHECK (assigned_epoch >= 1),
    assigned_by uuid NOT NULL,
    assigned_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, slot_key, user_id),
    FOREIGN KEY (account_id, slot_key)
        REFERENCES access.acc_seat_pool_caps (account_id, slot_key)
        ON DELETE RESTRICT
);

CREATE INDEX idx_acc_app_seats_user_lookup
    ON access.acc_app_seat_assignments (account_id, user_id)
    INCLUDE (slot_key, status, seat_ordinal, custody_proof, signing_kid, assigned_epoch);

CREATE INDEX idx_acc_app_seats_slot_priority
    ON access.acc_app_seat_assignments (account_id, slot_key, is_pinned DESC, seat_ordinal ASC);

ALTER TABLE access.acc_app_seat_assignments ENABLE ROW LEVEL SECURITY;
ALTER TABLE access.acc_app_seat_assignments FORCE ROW LEVEL SECURITY;

CREATE POLICY p_acc_app_seat_assignments_tenant_isolation
    ON access.acc_app_seat_assignments AS PERMISSIVE FOR ALL TO flexcrm_tenant_app
    USING (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid));

CREATE TABLE access.acc_seat_mutation_outbox (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id uuid NOT NULL,
    event_type text NOT NULL CHECK (event_type IN (
        'seat.custody.confirmed', 'seat.custody.released', 'seat.custody.transferred'
    )),
    app_seat_epoch bigint NOT NULL,
    payload jsonb NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    dispatched_at timestamptz
);

ALTER TABLE access.acc_seat_mutation_outbox ENABLE ROW LEVEL SECURITY;
ALTER TABLE access.acc_seat_mutation_outbox FORCE ROW LEVEL SECURITY;

CREATE POLICY p_acc_seat_outbox_tenant_isolation
    ON access.acc_seat_mutation_outbox AS PERMISSIVE FOR ALL TO flexcrm_tenant_app
    USING (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid));

GRANT SELECT, INSERT, UPDATE, DELETE ON
    access.acc_seat_pool_caps,
    access.acc_app_seat_assignments,
    access.acc_seat_mutation_outbox
TO flexcrm_tenant_app;
```

### 1.4. `EntitlementSnapshot` v2 (Ed25519 + JCS) и единый `TariffGatePort`
- **Компактность и автономность:** снапшот хранит только агрегаты уровня аккаунта и пулов слотов (`7 983 байта` в RFC 8785 JCS / `1 096 байт` в gzip на 25 слотах, 85 фичах, 32 лимитах; лимит `< 16 KiB`; TTL 5 мин, окно автономного `stale_until` 15 мин). Пофамильные назначения читаются за O(1) из версионированного по эпохе Redis-хеша `ent:seats:{account_id}:{app_seat_epoch}` (fallback на `access.acc_app_seat_assignments`).
- **Двусторонняя криптографическая верификация в `TariffGatePort::requireAppSeat()`:**
  1. Проверка Ed25519 подписи самого снапшота (`alg: Ed25519`, `canonicalization: RFC8785-JCS`) и `now < stale_until`.
  2. Проверка активности `billing_state` и наличия слота `appSlot` в `snapshot.slots`.
  3. Для per-seat режимов — загрузка записи места актора и проверка Ed25519 подписи `custody_proof` открытым ключом Control Plane над канонической строкой:
     `"seat_v2|" . $accountId . "|" . $userId . "|" . $slotKey . "|" . $cpAllocationId . "|" . $seatOrdinal`
  4. Если `seat_dependency === 'requires_base_seat'` — проверка валидного `base:plan` `custody_proof` у актора.
  5. Проверка `seat.status === 'blocked_over_quota' || slot.state === 'read_only_over_quota'`: при `AccessIntent::Mutate` возвращается `403 Over-Quota Read-Only Mode`, при `AccessIntent::Read` доступ разрешён.
  6. Проверка потолка `seat_ordinal <= snapshot.slots[appSlot].purchased_seats + snapshot.slots[appSlot].grace_excess_seats` (делает невозможной активацию 11-го места при квоте 10 даже при прямом взломе tenant-БД).

#### Точная JSON Schema `entitlement-snapshot.v2.schema.json`
```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://schemas.flex1.ru/entitlements/entitlement-snapshot.v2.schema.json",
  "title": "FlexCRM Ed25519 EntitlementSnapshot v2",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "schema_version", "snapshot_id", "account_id", "space_id",
    "issued_at", "expires_at", "stale_until", "policy_epoch", "app_seat_epoch",
    "funding_mode", "billing_state", "grace_state", "base_plan",
    "slots", "features", "limits", "signature"
  ],
  "properties": {
    "schema_version": { "const": "2.0" },
    "snapshot_id": { "type": "string", "format": "uuid" },
    "account_id": { "type": "string", "format": "uuid" },
    "space_id": { "type": "string", "format": "uuid" },
    "issued_at": { "type": "string", "format": "date-time" },
    "expires_at": { "type": "string", "format": "date-time" },
    "stale_until": { "type": "string", "format": "date-time" },
    "policy_epoch": { "type": "integer", "minimum": 1 },
    "app_seat_epoch": { "type": "integer", "minimum": 1 },
    "funding_mode": {
      "type": "string",
      "enum": ["trial_sponsored", "billium_ar", "billium_b2b_net_terms", "internal_comp"]
    },
    "billing_state": {
      "type": "string",
      "enum": [
        "trial", "provisional_b2b", "active", "past_due",
        "grace_over_quota", "read_only_over_quota", "suspended", "cancelled"
      ]
    },
    "grace_state": {
      "type": "object",
      "additionalProperties": false,
      "required": ["mode", "ends_at", "over_quota_slots", "over_quota_apps"],
      "properties": {
        "mode": { "type": "string", "enum": ["none", "payment_dunning", "seat_over_quota", "read_only_enforced"] },
        "ends_at": { "type": ["string", "null"], "format": "date-time" },
        "over_quota_slots": {
          "type": "array",
          "items": { "type": "string", "pattern": "^(base:plan|app:[a-z0-9_]+)$" },
          "uniqueItems": true
        },
        "over_quota_apps": {
          "type": "array",
          "items": { "type": "string", "pattern": "^app:[a-z0-9_]+$" },
          "uniqueItems": true
        }
      }
    },
    "base_plan": {
      "type": "object",
      "additionalProperties": false,
      "required": [
        "edition_code", "catalog_version", "billing_cycle",
        "anchor_at", "current_period_end", "purchased_seats",
        "grace_excess_seats", "min_committed_seats"
      ],
      "properties": {
        "edition_code": { "type": "string" },
        "catalog_version": { "type": "integer", "minimum": 1 },
        "billing_cycle": { "type": "string", "enum": ["monthly", "quarterly", "annual"] },
        "anchor_at": { "type": "string", "format": "date-time" },
        "current_period_end": { "type": "string", "format": "date-time" },
        "purchased_seats": { "type": "integer", "minimum": 0 },
        "grace_excess_seats": { "type": "integer", "minimum": 0 },
        "min_committed_seats": { "type": "integer", "minimum": 0 }
      }
    },
    "slots": {
      "type": "object",
      "propertyNames": { "pattern": "^(app|addon|pool):[a-z0-9_]+$" },
      "additionalProperties": {
        "type": "object",
        "additionalProperties": false,
        "required": ["kind", "edition", "state", "licensing_mode", "seat_dependency"],
        "properties": {
          "kind": { "type": "string", "enum": ["app", "addon", "pool"] },
          "edition": { "type": "string" },
          "state": {
            "type": "string",
            "enum": ["active", "grace_over_quota", "read_only_over_quota", "suspended"]
          },
          "licensing_mode": {
            "type": "string",
            "enum": ["per_seat_subset", "per_seat_standalone", "account_flat", "hybrid_base_plus_seats"]
          },
          "seat_dependency": {
            "type": "string",
            "enum": ["requires_base_seat", "standalone_external_allowed", "none"]
          },
          "purchased_seats": { "type": "integer", "minimum": 0 },
          "grace_excess_seats": { "type": "integer", "minimum": 0 },
          "quantity": { "type": "integer", "minimum": 1 }
        }
      }
    },
    "features": {
      "type": "object",
      "propertyNames": { "pattern": "^[a-z0-9_]+(\\.[a-z0-9_]+)+\\.enabled$" },
      "additionalProperties": { "type": "boolean" }
    },
    "limits": {
      "type": "object",
      "propertyNames": { "pattern": "^quota\\.[a-z0-9_.]+$" },
      "additionalProperties": { "type": "string", "pattern": "^[0-9]{1,38}$" }
    },
    "signature": {
      "type": "object",
      "additionalProperties": false,
      "required": ["alg", "kid", "canonicalization", "sig"],
      "properties": {
        "alg": { "const": "Ed25519" },
        "kid": { "type": "string", "minLength": 4 },
        "canonicalization": { "const": "RFC8785-JCS" },
        "sig": { "type": "string", "pattern": "^[A-Za-z0-9_-]{86}$" }
      }
    }
  }
}
```

#### Единый PHP 8.6 интерфейс `TariffGatePort`
```php
<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Contracts\Entitlements;

use Brick\Math\BigInteger;

enum AccessIntent: string
{
    case Read = 'read';
    case Mutate = 'mutate';
}

final readonly class AppSeatAccessDecision
{
    public function __construct(
        public bool $allowed,
        public string $slotKey,
        public string $edition,
        public bool $isOverQuotaGrace = false,
        public bool $isReadOnlyDegraded = false,
        public ?string $denialCode = null,
    ) {}
}

interface TariffGatePort
{
    public function snapshot(string $accountId): VerifiedEntitlementSnapshotV2;

    public function hasFeature(string $accountId, string $canonicalFeatureKey): bool;

    public function requireFeature(string $accountId, string $canonicalFeatureKey): void;

    public function limitValue(string $accountId, string $quotaKey): BigInteger;

    public function requireBaseSeat(
        string $accountId,
        string $actorId,
        AccessIntent $intent = AccessIntent::Mutate,
    ): void;

    public function requireAppSeat(
        string $accountId,
        string $actorId,
        string $appSlot,
        AccessIntent $intent = AccessIntent::Mutate,
    ): AppSeatAccessDecision;

    public function evaluateAppSeat(
        string $accountId,
        string $actorId,
        string $appSlot,
        AccessIntent $intent = AccessIntent::Mutate,
    ): AppSeatAccessDecision;
}
```

### 1.5. Сериализация выдачи мест, `transferAppSeat` (10/10) и `SeatAllocationPort`
- **Протокол межплоскостной координации (без распределённого 2PC):** Control Plane под `SELECT ... FOR UPDATE` выделяет 30-секундный лиз `reserved_lease` с `seat_ordinal`, подписью `custody_proof` и инкрементом `app_seat_epoch`, после чего `apps/crm` атомарно записывает строку в `access.acc_app_seat_assignments` + `access.acc_seat_mutation_outbox`, обновляет Redis `ent:seats:{acc}:{epoch}` и подтверждает лиз `confirmSeatLease(allocationId)`. Воркер `reconcileSeatCustody` каждые 5 минут убирает протухшие `reserved_lease`, подтверждает закоммиченные гранты при сетевых потерях и сверяет подписи.
- **Канонический порядок блокировок против deadlock (`40P01`):**
  ```sql
  SELECT * FROM entitlements.cp_account_seat_pools
   WHERE account_id = $1 AND slot_key = ANY($2)
   ORDER BY (slot_key <> 'base:plan'), slot_key COLLATE "C"
   FOR UPDATE;
  ```
- **Нативная идемпотентность PG 19 без холостой перезаписи:**
  ```sql
  INSERT INTO entitlements.cp_seat_allocations (...)
  VALUES (...)
  ON CONFLICT (account_id, idempotency_key) DO SELECT FOR UPDATE
  RETURNING *;
  ```
- **Атомарная пересадка `transferAppSeat` при заполненном пуле 10/10:** в одной транзакции Control Plane захватывает `base:plan` и `appSlot` `FOR UPDATE`, проверяет активный `base:plan` у `toUserId` (при `requires_base_seat`), переводит запись `fromUserId` в `released` (`release_reason = 'transferred_to_peer'`) и вставляет запись `toUserId` с **тем же `seat_ordinal`**, новым `custody_proof` и `app_seat_epoch + 1`, оставляя `assigned_seats = 10` неизменным (0 мс окна `9/10` и 0 ложных `402`).
- **Деактивация vs Заморозка:** `org.user.suspended` блокирует вход, но сохраняет места; `org.user.deactivated` запускает сагу `releaseAllUserSeats`, каскадно освобождая `base:plan` и все `app:*` (и сжимая `grace_excess_seats`). Одиночный `releaseBaseSeat` при живых `requires_base_seat` модулях отклоняется с `409 active_subset_app_seats_attached`.

```php
<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Contracts\Entitlements;

enum SeatReleaseReason: string
{
    case AdminManualRevoke = 'admin_manual_revoke';
    case TransferredToPeer = 'transferred_to_peer';
    case UserDeactivated = 'user_deactivated';
    case OverQuotaCleanup = 'over_quota_cleanup';
    case LeaseExpired = 'lease_expired';
}

enum SeatPoolState: string
{
    case Active = 'active';
    case GraceOverQuota = 'grace_over_quota';
    case ReadOnlyOverQuota = 'read_only_over_quota';
    case Suspended = 'suspended';
}

final readonly class SeatCustodyGrant
{
    public function __construct(
        public string $allocationId,
        public string $accountId,
        public string $slotKey,
        public string $userId,
        public int $seatOrdinal,
        public int $appSeatEpoch,
        public string $custodyProofBase64Url,
        public string $signingKid,
        public SeatPoolState $poolState = SeatPoolState::Active,
        public int $leaseTtlSeconds = 30,
    ) {}
}

final readonly class UserDeactivationReleaseSummary
{
    /** @param list<string> $releasedSlots */
    public function __construct(
        public string $accountId,
        public string $userId,
        public array $releasedSlots,
        public int $newAppSeatEpoch,
    ) {}
}

interface SeatAllocationPort
{
    #[\NoDiscard('SeatCustodyGrant must be persisted to tenant projection and confirmed')]
    public function assignBaseSeat(
        string $accountId,
        string $userId,
        string $actorId,
        string $idempotencyKey,
    ): SeatCustodyGrant;

    public function releaseBaseSeat(
        string $accountId,
        string $userId,
        string $actorId,
        SeatReleaseReason $reason,
        string $idempotencyKey,
    ): int;

    #[\NoDiscard('SeatCustodyGrant must be persisted to tenant projection and confirmed')]
    public function assignAppSeat(
        string $accountId,
        string $userId,
        string $appSlot,
        string $actorId,
        string $idempotencyKey,
    ): SeatCustodyGrant;

    public function releaseAppSeat(
        string $accountId,
        string $userId,
        string $appSlot,
        string $actorId,
        SeatReleaseReason $reason,
        string $idempotencyKey,
    ): int;

    #[\NoDiscard('Transferred SeatCustodyGrant must update tenant projection')]
    public function transferAppSeat(
        string $accountId,
        string $fromUserId,
        string $toUserId,
        string $appSlot,
        string $actorId,
        string $idempotencyKey,
    ): SeatCustodyGrant;

    public function releaseAllUserSeats(
        string $accountId,
        string $userId,
        string $actorId,
        string $idempotencyKey,
    ): UserDeactivationReleaseSummary;

    public function confirmSeatLease(string $accountId, string $allocationId): void;

    public function reconcileSeatCustody(string $accountId): ReconcileSeatReport;
}
```

### 1.6. `TariffPriceCalculator` (`brick/math`): формулы, прорация и НДС 22% по Гамильтону
1. **Базовая месячная стоимость компонента $M(q) \in \mathbb{Z}_{\ge 0}$ (в копейках без НДС)** при количестве $q \in [q_{\min}, q_{\max}]$, абонентской базе $F = \text{flat\_fee\_minor}$ и прогрессивных ступенях $[a_b, b_b]$ со ставкой $u_b$:
   $$M_{\text{graduated}}(q) = F + \sum_{b:\, a_b \le q} \left(\min(q, b_b) - a_b + 1\right) \cdot u_b$$
   *(для `flat_unit`: $F + q \cdot u_1$; для `volume`: $F + q \cdot u_b$ при $q \in [a_b, b_b]$; для `none`: $F$).*
2. **Дисконтированная стоимость полного периода $P_{\text{cycle}}(i) \in \mathbb{Q}$ (`BigRational`)** с множителем цикла $m \in \{1, 3, 12\}$, бандл-скидкой $d_{\text{bundle}}(i) \in [0, 5000]$ б.п. (на `app:*`: 500 б.п. от 2 вертикалей, 1000 б.п. от 3+) и скидкой цикла $d_{\text{cycle}} \in \{0, 500, 1500\}$ б.п.:
   $$P_{\text{cycle}}(i) = M_i(q_i) \cdot m \cdot \frac{10000 - d_{\text{bundle}}(i)}{10000} \cdot \frac{10000 - d_{\text{cycle}}}{10000}$$
3. **Co-Terming и посекундная прорация в момент $t_{\text{eff}} \in [T_{\text{start}}, T_{\text{end}})$:**
   $$f_{\text{rem}} = \frac{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(t_{\text{eff}})}{\operatorname{epoch}(T_{\text{end}}) - \operatorname{epoch}(T_{\text{start}})} \in \mathbb{Q} \cap (0, 1]$$
   - Для изменяемых слотов `ratable_over_period` формируются строки с `discountable = false` (от уже дисконтированной цены, исключая двойное применение промо-купонов): кредит неиспользованного времени строго от фактически выставленного/оплаченного дебета $x_i^{\text{credit}} = - D_{\text{billed}, i} \cdot f_{\text{rem}}$ (если предыдущий счёт не оплачен — он аннулируется `void` без кредитования неоплаченного времени) и новый дебет $x_i^{\text{debit}} = + P_{\text{cycle}}^{\text{new}}(i) \cdot f_{\text{rem}}$.
   - Пулы `upon_consumption` (`pool:ai_credits_1m`) начисляются целиком без умножения на $f_{\text{rem}}$.
4. **Знаковое распределение копеек методом Гамильтона (`MoneyAmount::allocateSignedRationals`, 0 коп. дрейфа):**
   - Для вектора рациональных сумм строк $x_i = n_i / d_i \in \mathbb{Q}$ ($d_i > 0$) целевой итог нетто равен $T_{\text{net}} = \operatorname{round\_half\_up}\left(\sum_{i=1}^m x_i\right)$.
   - Поскольку `BigInteger::quotientAndRemainder($n, $d)` в `brick/math` усекает частное к нулю, математический пол к $-\infty$ вычисляется явно: если $n_i < 0$ и $r_i \neq 0$, то $\lfloor x_i \rfloor = q_i - 1$ и неотрицательный остаток $\rho_i = (r_i + d_i)/d_i \in (0, 1)$; иначе $\lfloor x_i \rfloor = q_i$ и $\rho_i = r_i / d_i \in [0, 1)$.
   - Разность $K = T_{\text{net}} - \sum_{i=1}^m \lfloor x_i \rfloor \in \{0 \dots m\}$ раздаётся по $+1$ копейке первым $K$ строкам по убыванию $(\rho_i, |x_i|, \text{lineKey})$.
   - Аналогично целевой НДС $T_{\text{vat}} = \operatorname{round\_half\_up}\left(T_{\text{net}} \cdot \frac{\text{rate}}{100}\right)$ (для `vat_22`: ставка 22% по 425-ФЗ с 01.01.2026) распределяется по облагаемым строкам методом Гамильтона, гарантируя $\sum \text{net}_i = T_{\text{net}}$, $\sum \text{vat}_i = T_{\text{vat}}$, $\text{gross}_i = \text{net}_i + \text{vat}_i$ для ФЛК XML УПД 5.03 и чеков 54-ФЗ.
   - **Контрольный инвариант (апгрейд на 15-й день, $f_{\text{rem}} = 3331/6480$, `vat_22`):** сумма 5 прорационных строк при построчном `HALF_UP` даёт `1 855 697` коп. (+1 коп. дрейфа), а по Гамильтону (`K = 3`: +1 коп. строкам с остатками `79/81`, `68/81`, `50/81`) — ровно **`1 855 696` коп. нетто + `408 253` коп. НДС 22% = `2 263 949` коп. брутто (0 коп. дрейфа)**.
5. **Фиксация котировки (15 мин):** `calculate(..., lockQuote: true)` сохраняет запись в `entitlements.cp_pricing_quotes` с SHA-256 от RFC 8785 JCS (`quote_jcs_hash`) и `base_revision_id`; `consumeLockedQuote()` отвергает просроченную или смещённую котировку (`409 pricing_quote_expired_or_stale`).

```php
<?php

declare(strict_types=1);

namespace Modules\Central\SaasBilling\Contracts;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use DateTimeImmutable;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Annual = 'annual';
}

enum TaxRegime: string
{
    case VatExempt149_2_26 = 'vat_exempt_149_2_26'; // "Без НДС" (Реестр ПО РФ, пп. 26 п. 2 ст. 149 НК РФ)
    case Vat22 = 'vat_22';                         // ОСНО 22% (с 01.01.2026, 425-ФЗ)
    case Vat0 = 'vat_0';                           // Экспорт 0%
    case UsnNoVat = 'usn_no_vat';                  // УСН освобождение (до 20 млн руб.)
    case UsnVat5 = 'usn_vat_5';                    // УСН 5% без вычета
    case UsnVat7 = 'usn_vat_7';                    // УСН 7% без вычета
}

final readonly class MoneyAmount
{
    public function __construct(
        public BigInteger $minor,
        public string $currency = 'RUB',
    ) {}

    public static function ofKopeks(int|string $kopeks): self
    {
        return new self(BigInteger::of($kopeks), 'RUB');
    }

    /**
     * @param non-empty-list<int|BigInteger> $weights
     * @return non-empty-list<self>
     */
    #[\NoDiscard]
    public function allocate(array $weights): array;

    /**
     * @param array<string, BigRational> $signedRationalMinorByKey
     * @return array<string, self>
     */
    #[\NoDiscard]
    public static function allocateSignedRationals(
        array $signedRationalMinorByKey,
        string $currency = 'RUB',
    ): array;
}

final readonly class RequestedAppSelection
{
    public function __construct(
        public string $slotKey,
        public string $editionCode,
        public int $seats,
    ) {}
}

final readonly class RequestedAddonSelection
{
    public function __construct(
        public string $slotKey,
        public string $editionCode = 'standard',
        public int $quantity = 1,
    ) {}
}

final readonly class TariffQuoteRequest
{
    /**
     * @param list<RequestedAppSelection> $apps
     * @param list<RequestedAddonSelection> $addons
     */
    public function __construct(
        public string $basePlanEdition,
        public int $baseSeats,
        public array $apps,
        public array $addons,
        public BillingCycle $billingCycle,
        public TaxRegime $taxRegime = TaxRegime::VatExempt149_2_26,
        public ?string $accountId = null,
        public ?string $promoCode = null,
        public ?DateTimeImmutable $effectiveAt = null,
        public bool $lockQuote = false,
    ) {}
}

final readonly class QuoteLineItem
{
    public function __construct(
        public string $lineKey,
        public string $slotKey,
        public string $lineKind, // recurring | proration_credit | proration_debit | one_time_pool
        public string $descriptionRu,
        public int $quantity,
        public MoneyAmount $unitBaseMinor,
        public MoneyAmount $discountMinor,
        public MoneyAmount $netMinor,
        public MoneyAmount $vatMinor,
        public MoneyAmount $grossMinor,
        public bool $discountable = false,
        public ?string $prorationFractionRational = null,
    ) {}
}

final readonly class TariffQuoteBreakdown
{
    /**
     * @param list<QuoteLineItem> $recurringCycleLines
     * @param list<QuoteLineItem> $immediatePayableLines
     * @param list<string> $warnings
     */
    public function __construct(
        public int $catalogVersion,
        public BillingCycle $billingCycle,
        public TaxRegime $taxRegime,
        public DateTimeImmutable $effectiveAt,
        public ?DateTimeImmutable $coTermPeriodEnd,
        public array $recurringCycleLines,
        public array $immediatePayableLines,
        public MoneyAmount $recurringCycleNet,
        public MoneyAmount $recurringCycleGross,
        public MoneyAmount $immediateNetDelta,
        public MoneyAmount $immediateVatDelta,
        public MoneyAmount $immediateGrossPayable,
        public string $quoteJcsHash,
        public ?string $lockedQuoteId = null,
        public ?DateTimeImmutable $quoteExpiresAt = null,
        public array $warnings = [],
    ) {}
}

interface TariffPriceCalculator
{
    #[\NoDiscard]
    public function calculate(TariffQuoteRequest $request): TariffQuoteBreakdown;

    #[\NoDiscard]
    public function consumeLockedQuote(
        string $quoteId,
        string $accountId,
        string $expectedJcsHash,
    ): TariffQuoteBreakdown;
}
```

### 1.7. Даунгрейд без удаления данных и связка `SaasBilling` (`Tariffler` + `Billium` + `Commerz` + `ControLLM` + `AiFina`)
- **Даунгрейд мест (`grace_over_quota` 14д $\to$ `blocked_over_quota`):** при снижении квоты (напр., `app:construction` $10 \to 5$ при 10 назначенных прорабах) слот переходит в 14-дневный `grace_over_quota` (`grace_excess_seats = 5`): все 10 сотрудников продолжают работать, закрыта только выдача 11-го места. Если за 14 суток админ не открепил лишних людей через мастер (с учётом приоритета `is_pinned DESC, seat_ordinal ASC`), ровно 5 незакреплённых мест с наибольшими `seat_ordinal` переводятся в `blocked_over_quota` (200 на чтение, 403 на мутации), остальные 5 продолжают штатную запись, **удаляется 0 байт данных**.
- **Оркестратор `Modules\Central\SaasBilling` (снятие `pre_billing_stub`):**
  - Заменяет `pre_billing_stub` на `funding_mode`: `'trial_sponsored'` (14д триал через `trf_grants`), `'billium_ar'` (оплаченная подписка), `'billium_b2b_net_terms'` (постоплата юрлиц по договору; при просрочке счёта за новый mid-cycle аддон откатывается только ревизия этого аддона в `trf_assignment_revisions`, базовые 100 мест не страдают).
  - **Налоги, 54-ФЗ и ЭДО РФ 2026:** SaaS-лицензии из Реестра ПО РФ идут со ставкой **«Без НДС»** (пп. 26 п. 2 ст. 149 НК РФ, без слов «техническая поддержка» в предмете SKU; внедрение/консалтинг выделяются отдельной строкой с НДС 22%). B2B-безнал по счёту ИНН/КПП освобождён от ККТ (п. 9 ст. 2 54-ФЗ); карта/СБП формируют чеки ФФД 1.2 (`Предоплата 100%` при оплате $\to$ `Полный расчёт` с тегом 1215 при закрытии периода; при перерасчёте в кредит баланса чек не бьётся; `Возврат прихода` — строго после заморозки гранта `trf_grant_freezes` в порядке блокировок D6 и сверки остатка в `ControLLM`). Закрывающие ЭДО: **УПД 5.03** (приказ ФНС № ЕД-7-26/970@ со строкой 5б, статус 1 с НДС / статус 2 без НДС) и **УКД 5.02** (приказ ФНС № ЕД-1-26/29@).
  - **Шов к `AiFina`:** `Billium` публикует в Outbox иммутабельное событие `SubledgerJournalReadyV1` (разделяя `ratable_over_period` и `upon_consumption`), которое `AccountingMapper` транслирует в главную книгу `AiFina` без прямых зависимостей кода. Роль БД приложения в `flexcrm_control` не должна иметь `SUPERUSER`/`BYPASSRLS`/владения таблицами `billium_*` (плюс добавить `FORCE RLS`).

### 1.8. Каталог REST / Wire / MCP тарификации и биллинга
- **REST & Wire эндпоинты:**
  - `POST /billing/quotes` $\to$ `TariffPriceCalculator::calculate()` (расчёт сметы и опциональный 15-мин lock в `cp_pricing_quotes`).
  - `POST /billing/amendments/checkout` $\to$ `consumeLockedQuote()` + создание Subscription Amendment и AR Invoice в `Billium`.
  - `POST /seats/assign`, `POST /seats/revoke`, `POST /seats/transfer` (`apps/crm`) $\leftrightarrow$ Wire RPC в `apps/central`: `acquireAppSeat`, `releaseAppSeat`, `transferAppSeat`, `releaseAllUserSeats`, `confirmSeatLease`, `reconcileSeatCustody`.
- **MCP-инструменты (профиль `2026-03-26`, запрет автосписания денег ИИ-агентом):**

| MCP-инструмент | Плоскость | `readOnly` / `destructive` / `idempotent` | Гейт / HITL | Назначение |
|---|---|---|---|---|
| `tariffs.get_catalog` | Central | `true / false / true` | `ai.mcp.enabled` | Каталог базовых планов, редакций `app:*`, `price_bands`, аддонов и скидок |
| `tariffs.get_subscription_usage` | Central + Tenant | `true / false / true` | `entitlements.read` | План, цикл, `grace_state`, `purchased/assigned/grace_excess_seats`, остатки ГБ и AI-кредитов |
| `tariffs.calculate_quote` | Central | `true / false / true` | Pure-расчёт | Копеечная смета конфигурации или дозакупки $N$ мест с прорацией и НДС (`TariffQuoteBreakdown`) |
| `tariffs.list_app_seat_assignments` | Tenant | `true / false / true` | `entitlements.seats.read` | Постраничный реестр назначений по `slot_key`, `status`, `is_pinned`, `user_id` |
| `tariffs.assign_app_seat` | Tenant $\leftrightarrow$ Central | `false / false / true` | **HITL Elicitation** | Идемпотентная выдача места `base:plan` или `app:<slug>`, возврат остатка и `app_seat_epoch` |
| `tariffs.revoke_app_seat` | Tenant $\leftrightarrow$ Central | `false / true / true` | **HITL Elicitation** | Снятие лицензии с сотрудника (сжимает `grace_excess_seats` при грейсе) |
| `tariffs.transfer_app_seat` | Tenant $\leftrightarrow$ Central | `false / false / true` | **HITL Elicitation** | Атомарный перенос места `from_user_id` $\to$ `to_user_id` (включая 10/10) |
| `tariffs.resolve_over_quota_seats` | Tenant $\leftrightarrow$ Central | `false / true / true` | **HITL Elicitation** | Массовое открепление выбранных excess-мест для вывода слота из over-quota |
| `billing.create_amendment_draft` | Central | `false / false / true` | **HITL + No Auto-Charge** | Лочит котировку (15 мин), создаёт черновик счёта и возвращает `checkout_url` для оплаты человеком |
| `billing.list_invoices_and_documents` | Central | `true / false / true` | `billing.invoices.read` | Реестр счетов `Billium`, статусов оплаты, чеков 54-ФЗ, УПД 5.03 и УКД 5.02 |

---

## 2. Платформа отраслевых решений `VerticalHost SDK` (#10)

### 2.1. Три уровня поставки и граница `SmartProcesses` vs `NativeVertical` vs `ExternalApp` (`iFina`)

| Параметр | Tier 1: `BlueprintPack` | Tier 2: `NativeVertical` (1st-Party) | Tier 3: `ExternalApp` (3A: Sibling `iFina` / 3B: Partner) |
|---|---|---|---|
| **Примеры** | Автосервис, салон красоты, юр. бюро, ремонт | Строительство (`cns_`), Отели/PMS (`htl_`), Бухгалтерия CRM (`acc_`), Клиники (`med_`) | **3A (1st-Party Sibling DB):** `iFina` / `AiFina` (ERP/1С-аналог). **3B (3rd-Party):** телефония, скоринг, ОТА |
| **Артефакт** | JSON-манифест + схемы `SmartProcesses` + воронки + роботы + шаблоны `.typ` (0 строк PHP) | PHP 8.6 модуль `modules/verticals/<Name>` + offline `SchemaSet` `vert-<kebab>` | Манифест + сервис на отдельной БД/хосте + `AppPlacements` (SDUI / `sandboxed_frame` / MCP Apps `ui://`) |
| **Хранение данных** | Штатные таблицы `SmartProcesses` в `acc_<hex>` | Выделенная PG 19 схема `vert_<slug>` в `acc_<hex>` (`FORCE RLS`, 0 cross-schema FK) | Собственная БД сервиса (`iFina` DB / БД партнёра) + связи `EntityRef` и кастомные поля CRM |
| **Runtime DDL** | **0** (`INSERT` метаданных с 3-way hash) | **0** (схема раскатана заранее в Golden Template; установка пишет только сиды) | **0** (регистрация OAuth 2.1 / mTLS клиента, подписок `Proxyma` и маршрута MCP) |
| **Инварианты БД** | Валидации полей `SmartProcesses` | Полная мощь PG 19 (`EXCLUDE USING gist`, `WITHOUT OVERLAPS`, `ltree`, целочисленный Ledger) | Внутри собственной СУБД сервиса (`iFina` subledger/GL) |

**Правило выбора между `SmartProcesses` (Tier 1) и `NativeVertical` (Tier 2):** решение остаётся на **Tier 1 `BlueprintPack`**, если достаточно карточек, стадий Канбана, роботов, согласований, задач и печатных форм Typst. Эскалация в **Tier 2 `NativeVertical`** происходит тогда и только тогда, когда требуется хотя бы одно из трёх: (1) жёсткие реляционные ограничения PG 19 (`EXCLUDE USING gist`, `WITHOUT OVERLAPS`, `ltree`, неизменяемый Ledger); (2) тяжёлые доменные валидаторы/протоколы (`AgentHub::SmetaValidator` 421/пр, XML ФНС 691@/970@, двусторонний ОТА); (3) внешний портал `per_seat_standalone` со скоупом `assigned_object` либо высокоплотный нативный холст (шахматка/смета). Если же система является отдельным крупным продуктом со своей СУБД (как **`iFina` / `AiFina`**), она интегрируется как **Tier 3A Federated Sibling App** поверх тех же контрактов `AppPlacements` + Outbox + MCP + `TariffGatePort`, выглядя для пользователя частью единого окна CRM.

### 2.2. Исполнение `VerticalHost`, двухконтурный RLS-гейт и сквозная проводка 10 подсистем
- **OPcache-реестр и композиция с Packman:** на этапе сборки `composer dump-verticals` компилирует валидированные манифесты в `bootstrap/cache/verticals.php` (O(1) чтение из разделяемой памяти OPcache). Вертикаль реализует чистый `VerticalModuleContract` и оборачивается в `PackmanVerticalAdapterPlugin` **строго композицией без `extends`**.
- **Двухконтурный гейт лицензий (`owner_bypass_forbidden = true`):**
  1. **App Layer (`VerticalAccessGate`):** проверяет Ed25519 снапшот слота `app:<slug>`, статус `active` инсталляции и наличие валидного места `AppSeat` у текущего субъекта — **включая `company_owner` без исключений** (`403 APP_SEAT_REQUIRED`).
  2. **DB Kernel Layer (PG 19 `RESTRICTIVE` RLS):** менеджер транзакций при старте каждой транзакции выставляет `SET LOCAL flex.read_verticals = '...'` и `SET LOCAL flex.write_verticals = '...'` по пересечению активных вертикалей тенанта, выданного пользователю места `AppSeat` и активной роли `ActiveRole` (при смене активной компании холдинга с `comp_a` на `comp_b` GUC вертикали сбрасывается). Каждая таблица `vert_<slug>.*` несёт поверх оргструктурных `PERMISSIVE` политик 4-командный `RESTRICTIVE` барьер (`polpermissive = false`).
- **Автопроводка `VerticalEntityTypeContributor` в 10 контуров ядра (0 правок в коде Core):**
  1. `EntityAclAuthority` по `aclAuthorityPermission` (устраняет 503 на `EntityRef('<slug>.<entity>', $id)`).
  2. `Vaulter` — автосоздание дерева папок и `LegalHoldPolicy` по `DriveProfileSpec`.
  3. `Chatom` — автосоздание треда и допуск внешних мест (`allowExternalSeatParticipants`) по `DiscussionProfileSpec`; для коллег в общем чате без `AppSeat` батч-резолвер отдаёт `RedactedEntityBadge` (`accessible: false`, без названия объекта и сумм).
  4. `SocKit` — публикация событий в таймлайн и ленту.
  5. `Relations` — граф связей через `EntityRef('<slug>.<entity>', $id)`.
  6. `Tasks` — привязка поручений к отраслевым объектам.
  7. `Approvals` — маршруты согласования (`supportsApprovals`).
  8. `SavedViews` — пользовательские реестры и фильтры.
  9. `GlobalSearch` — индексация с учётом ACL и `AppSeat`.
  10. `Audit` и оркестратор 152-ФЗ (`applyPersonalDataErasure()` по `PrivacyRetentionSpec`: разделение маркетингового удаления `cascade_delete`, псевдонимизации закрытых фолио `pseudonymize_pii_keep_ledger` и законного удержания первички по ст. 29 № 402-ФЗ / № 323-ФЗ `immutable_statutory_hold`).

### 2.3. Полные PHP 8.6 контракты `VerticalHost SDK`

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Core\Contracts\Verticals;

use FlexCrm\Core\Contracts\Access\PermissionCatalogContributor;
use FlexCrm\Core\Contracts\Entities\EntityAclDecision;
use FlexCrm\Core\Contracts\Entities\EntityRef;
use FlexCrm\Core\Contracts\Operations\OperationContributor;
use FlexCrm\Core\Contracts\Security\SecurityActor;
use FlexCrm\Core\Contracts\Settings\ModuleSettingsContributor;

enum DeliveryTier: string
{
    case BlueprintPack = 'blueprint_pack';
    case NativeVertical = 'native_vertical';
    case ExternalApp = 'external_app';
}

enum LicensingMode: string
{
    case PerSeatSubset = 'per_seat_subset';
    case PerSeatStandalone = 'per_seat_standalone';
    case AccountFlat = 'account_flat';
    case Hybrid = 'hybrid';
}

enum VerticalLifecycleState: string
{
    case Available = 'available';
    case ProvisioningSeed = 'provisioning_seed';
    case Active = 'active';
    case GraceOverQuota = 'grace_over_quota';
    case SuspendedReadonly = 'suspended_readonly';
    case OffboardingExport = 'offboarding_export';
    case ArchivedPendingPurge = 'archived_pending_purge';
    case Purged = 'purged';
}

enum ErasureStrategy: string
{
    case CascadeDelete = 'cascade_delete';
    case PseudonymizePiiKeepLedger = 'pseudonymize_pii_keep_ledger';
    case ImmutableStatutoryHold = 'immutable_statutory_hold';
}

enum LegalHoldPolicy: string
{
    case None = 'none';
    case ContractTerm = 'contract_term';
    case Statutory402 = 'statutory_402fz';
    case Medical323 = 'medical_323fz';
}

final readonly class DriveProfileSpec
{
    /** @param list<non-empty-string> $folderTreeTemplate */
    public function __construct(
        public string $profileKey,
        public bool $autoProvisionFolder,
        public LegalHoldPolicy $legalHoldPolicy,
        public array $folderTreeTemplate = [],
    ) {}
}

final readonly class DiscussionProfileSpec
{
    public function __construct(
        public bool $enabled,
        public bool $autoCreateThread,
        public bool $allowExternalSeatParticipants = false,
    ) {}
}

final readonly class PrivacyRetentionSpec
{
    public function __construct(
        public ErasureStrategy $erasureStrategy,
        public int $statutoryRetentionDays = 0,
    ) {}
}

interface VerticalEntityTypeContributor
{
    /** Формат строго <slug>.<entity>, например construction.site или hotel.reservation */
    public string $typeKey { get; }
    public string $aclAuthorityPermission { get; }
    public ?DriveProfileSpec $driveProfile { get; }
    public ?DiscussionProfileSpec $discussionProfile { get; }
    public PrivacyRetentionSpec $privacyRetention { get; }
    public bool $searchable { get; }
    public bool $auditable { get; }
    public bool $supportsSavedViews { get; }
    public bool $supportsApprovals { get; }

    public function evaluateRecordAcl(SecurityActor $actor, EntityRef $ref, string $capability): EntityAclDecision;

    public function applyPersonalDataErasure(EntityRef $subjectRef, \DateTimeImmutable $requestedAt): void;
}

final readonly class VerticalLicensingSpec
{
    public bool $ownerBypassForbidden = true;

    /** @param list<non-empty-string> $standaloneSeatRoles */
    public function __construct(
        public LicensingMode $mode,
        public int $minSeats = 1,
        public ?int $maxSeats = null,
        public ?int $maxSeatsBasisPointsOfBase = null,
        public array $standaloneSeatRoles = [],
        public ?string $standaloneTariffSubslot = null,
        public int $gracePeriodDays = 14,
    ) {}
}

final readonly class VerticalDatabaseSpec
{
    public bool $enableForceRls = true;
    public bool $zeroRuntimeDdl = true;

    /** @param list<non-empty-string> $requiredPgExtensions */
    public function __construct(
        public string $schemaName,
        public string $schemaSetName,
        public string $tablePrefix,
        public array $requiredPgExtensions = [],
    ) {}
}

final readonly class VerticalBlueprintPack
{
    /**
     * @param list<non-empty-string> $smartProcessDefinitions
     * @param list<non-empty-string> $pipelineTemplates
     * @param list<non-empty-string> $typstDocumentTemplates
     * @param list<non-empty-string> $taskTemplates
     * @param list<non-empty-string> $approvalWorkflows
     * @param list<non-empty-string> $savedViews
     */
    public function __construct(
        public array $smartProcessDefinitions = [],
        public array $pipelineTemplates = [],
        public array $typstDocumentTemplates = [],
        public array $taskTemplates = [],
        public array $approvalWorkflows = [],
        public array $savedViews = [],
    ) {}
}

final readonly class UiSlotMount
{
    /** @param list<non-empty-string> $targetEntityTypes */
    public function __construct(
        public string $slotKey,
        public string $componentOrResourceUri,
        public string $requiredPermission,
        public array $targetEntityTypes = [],
    ) {}
}

interface VerticalUiSlotContributor
{
    /** @return list<UiSlotMount> */
    public function mounts(): array;
}

interface VerticalManifest
{
    public string $manifestSchemaVersion { get; }
    public string $slug { get; }
    public string $version { get; }
    public DeliveryTier $deliveryTier { get; }
    public string $tariffSlot { get; }
    public ?string $restPrefix { get; }
    public VerticalLicensingSpec $licensing { get; }
    public ?VerticalDatabaseSpec $database { get; }
    /** @var list<non-empty-string> */
    public array $publishesCoreEvents { get; }
    /** @var list<non-empty-string> */
    public array $subscribesCoreEvents { get; }
    /** @var list<non-empty-string> */
    public array $ragCatalogMounts { get; }
    /** @var list<non-empty-string> */
    public array $proxymaEgressProfiles { get; }
    /** @var list<non-empty-string> */
    public array $agentHubCapabilities { get; }
}

interface VerticalLifecycleContext
{
    public string $accountId { get; }
    public string $holdingId { get; }
    public string $rootCompanyId { get; }
    public string $actorUserId { get; }
    public string $installedVersion { get; }
    public ?string $previousVersion { get; }
    public string $correlationId { get; }
}

interface VerticalExportWriter
{
    /** @param iterable<int, array<string, scalar|array<array-key, mixed>|null>> $rows */
    public function writeJsonLines(string $datasetName, iterable $rows): int;

    public function attachVaultNode(string $archiveRelativePath, string $vaulterNodeId): void;
}

interface VerticalLifecycleHook
{
    public function onInstall(VerticalLifecycleContext $ctx): void;
    public function onUpgrade(VerticalLifecycleContext $ctx): void;
    public function onSuspend(VerticalLifecycleContext $ctx, string $reasonCode): void;
    public function onResume(VerticalLifecycleContext $ctx): void;
    public function onOffboardExport(VerticalLifecycleContext $ctx, VerticalExportWriter $writer): void;

    /** @return list<EntityRef> Активные удержания (Legal Hold / 402-ФЗ), блокирующие физический DELETE строк */
    public function inspectPurgeBlockers(VerticalLifecycleContext $ctx, \DateTimeImmutable $asOf): array;
}

/**
 * КАТЕГОРИЧЕСКИ ЗАПРЕЩЕНО наследовать (extends) классы Packman!
 * Адаптация выполняется строго композицией в PackmanVerticalAdapterPlugin.
 */
interface VerticalModuleContract
{
    public string $slug { get; }

    public function manifest(): VerticalManifest;
    public function permissions(): PermissionCatalogContributor;
    public function settings(): ?ModuleSettingsContributor;
    /** @return list<VerticalEntityTypeContributor> */
    public function entityTypes(): array;
    public function operations(): OperationContributor;
    public function uiSlots(): ?VerticalUiSlotContributor;
    public function blueprintPack(): ?VerticalBlueprintPack;
    public function lifecycleHook(): ?VerticalLifecycleHook;
}
```

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\VerticalHost\Packman;

use Axioma\Packman\Contracts\ExtensionPlugin;
use Axioma\Packman\Contracts\Panel;
use FlexCrm\Core\Contracts\Verticals\VerticalModuleContract;
use FlexCrm\Modules\Crm\VerticalHost\Runtime\VerticalHostRegistrar;
use Illuminate\Contracts\Container\Container;

final readonly class PackmanVerticalAdapterPlugin implements ExtensionPlugin
{
    public function __construct(
        private VerticalModuleContract $contract,
        private VerticalHostRegistrar $registrar,
    ) {}

    public function getId(): string
    {
        return 'vertical:' . $this->contract->slug;
    }

    public function register(Container $container): void
    {
        $this->registrar->registerCompiledContract($this->contract, $container);
    }

    public function boot(Panel $panel): void
    {
        $this->registrar->mountUiSlots($this->contract, $panel);
    }
}
```

### 2.4. JSON Schema `vertical-manifest.v2.schema.json`

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://schemas.flexcrm.local/contracts/_shared/vertical-manifest.v2.schema.json",
  "title": "FlexCRM Vertical & Industry App Manifest v2",
  "type": "object",
  "additionalProperties": false,
  "required": [
    "manifest_schema_version", "slug", "version", "delivery_tier",
    "tariff_slot", "licensing", "display", "permissions", "entity_types", "operations"
  ],
  "properties": {
    "manifest_schema_version": { "const": "2.0" },
    "slug": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,30}$" },
    "version": { "type": "string", "pattern": "^(0|[1-9]\\d*)\\.(0|[1-9]\\d*)\\.(0|[1-9]\\d*)(-[0-9A-Za-z.-]+)?$" },
    "delivery_tier": { "type": "string", "enum": ["blueprint_pack", "native_vertical", "external_app"] },
    "tariff_slot": { "type": "string", "pattern": "^app:[a-z][a-z0-9_]{1,30}$" },
    "rest_prefix": { "type": ["string", "null"], "pattern": "^/api/v1/apps/[a-z][a-z0-9-]{1,30}$" },
    "display": {
      "type": "object",
      "additionalProperties": false,
      "required": ["title_i18n_key", "category", "icon"],
      "properties": {
        "title_i18n_key": { "type": "string" },
        "description_i18n_key": { "type": "string" },
        "category": {
          "type": "string",
          "enum": ["construction", "hospitality", "finance_accounting", "healthcare", "real_estate", "logistics", "services"]
        },
        "icon": { "type": "string" }
      }
    },
    "licensing": {
      "type": "object",
      "additionalProperties": false,
      "required": ["mode", "min_seats", "grace_period_days", "owner_bypass_forbidden"],
      "properties": {
        "mode": { "type": "string", "enum": ["per_seat_subset", "per_seat_standalone", "account_flat", "hybrid"] },
        "min_seats": { "type": "integer", "minimum": 0 },
        "max_seats": { "type": ["integer", "null"], "minimum": 1 },
        "max_seats_bps_of_base": { "type": ["integer", "null"], "minimum": 1, "maximum": 100000 },
        "standalone_seat_roles": {
          "type": "array",
          "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*$" },
          "default": []
        },
        "standalone_tariff_subslot": {
          "type": ["string", "null"],
          "pattern": "^app:[a-z][a-z0-9_]{1,30}:external_seat$"
        },
        "grace_period_days": { "type": "integer", "minimum": 0, "maximum": 90, "default": 14 },
        "owner_bypass_forbidden": { "const": true }
      }
    },
    "database": {
      "type": ["object", "null"],
      "additionalProperties": false,
      "required": ["schema_name", "schema_set_name", "table_prefix", "rls_posture", "zero_runtime_ddl"],
      "properties": {
        "schema_name": { "type": "string", "pattern": "^vert_[a-z][a-z0-9_]{1,30}$" },
        "schema_set_name": { "type": "string", "pattern": "^vert-[a-z][a-z0-9-]{1,30}$" },
        "table_prefix": { "type": "string", "pattern": "^[a-z]{3,6}_$" },
        "rls_posture": { "const": "enable_force_rls" },
        "zero_runtime_ddl": { "const": true },
        "required_pg_extensions": {
          "type": "array",
          "items": { "type": "string", "enum": ["btree_gist", "ltree", "pgcrypto"] },
          "default": []
        }
      }
    },
    "php_entrypoints": {
      "type": ["object", "null"],
      "additionalProperties": false,
      "required": ["contract_class", "extension_plugin_class", "composition_over_inheritance"],
      "properties": {
        "contract_class": { "type": "string", "pattern": "^FlexCrm\\\\Verticals\\\\[A-Z][A-Za-z0-9]*\\\\.+Contract$" },
        "extension_plugin_class": { "type": "string", "pattern": "^FlexCrm\\\\Verticals\\\\[A-Z][A-Za-z0-9]*\\\\.+Plugin$" },
        "composition_over_inheritance": { "const": true }
      }
    },
    "permissions": {
      "type": "object",
      "additionalProperties": false,
      "required": ["requires_app_seat", "catalog", "role_presets"],
      "properties": {
        "requires_app_seat": { "const": true },
        "catalog": {
          "type": "array",
          "items": {
            "type": "object",
            "additionalProperties": false,
            "required": ["key", "scope_support", "fls_fields"],
            "properties": {
              "key": { "type": "string", "pattern": "^[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*){2,4}$" },
              "scope_support": {
                "type": "array",
                "items": { "type": "string", "enum": ["own", "department", "company", "holding", "assigned_object"] }
              },
              "fls_fields": { "type": "array", "items": { "type": "string" } }
            }
          }
        },
        "role_presets": {
          "type": "array",
          "items": {
            "type": "object",
            "additionalProperties": false,
            "required": ["key", "seat_kind", "grants"],
            "properties": {
              "key": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*$" },
              "seat_kind": { "type": "string", "enum": ["internal_crm_user", "external_standalone"] },
              "grants": { "type": "array", "items": { "type": "string" } }
            }
          }
        }
      }
    },
    "entity_types": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["type_key", "table_or_process", "acl_authority_permission", "drive_profile", "discussion_profile", "privacy_retention"],
        "properties": {
          "type_key": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*$" },
          "table_or_process": { "type": "string" },
          "acl_authority_permission": { "type": "string" },
          "searchable": { "type": "boolean", "default": true },
          "auditable": { "type": "boolean", "default": true },
          "supports_saved_views": { "type": "boolean", "default": true },
          "supports_approvals": { "type": "boolean", "default": false },
          "drive_profile": {
            "type": ["object", "null"],
            "additionalProperties": false,
            "required": ["profile_key", "auto_provision_folder", "legal_hold_policy"],
            "properties": {
              "profile_key": { "type": "string" },
              "auto_provision_folder": { "type": "boolean" },
              "folder_tree_template": { "type": "array", "items": { "type": "string" } },
              "legal_hold_policy": { "type": "string", "enum": ["none", "contract_term", "statutory_402fz", "medical_323fz"] }
            }
          },
          "discussion_profile": {
            "type": ["object", "null"],
            "additionalProperties": false,
            "required": ["enabled", "auto_create_thread"],
            "properties": {
              "enabled": { "type": "boolean" },
              "auto_create_thread": { "type": "boolean" },
              "allow_external_seat_participants": { "type": "boolean", "default": false }
            }
          },
          "privacy_retention": {
            "type": "object",
            "additionalProperties": false,
            "required": ["erasure_strategy", "statutory_retention_days"],
            "properties": {
              "erasure_strategy": { "type": "string", "enum": ["cascade_delete", "pseudonymize_pii_keep_ledger", "immutable_statutory_hold"] },
              "statutory_retention_days": { "type": "integer", "minimum": 0 }
            }
          }
        }
      }
    },
    "operations": {
      "type": "object",
      "additionalProperties": false,
      "required": ["mcp_protocol_revision", "mcp_tools"],
      "properties": {
        "mcp_protocol_revision": { "const": "2026-03-26" },
        "mcp_tools": {
          "type": "array",
          "items": {
            "type": "object",
            "additionalProperties": false,
            "required": ["name", "required_permission", "read_only", "destructive", "idempotent", "boundary_free_w9"],
            "properties": {
              "name": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]{1,64}$" },
              "required_permission": { "type": "string" },
              "read_only": { "type": "boolean" },
              "destructive": { "type": "boolean" },
              "idempotent": { "type": "boolean" },
              "boundary_free_w9": { "const": true },
              "ui_resource_uri": { "type": ["string", "null"], "pattern": "^ui://[a-z0-9_.-]+/[a-z0-9_./-]+$" }
            }
          }
        }
      }
    },
    "event_wiring": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "publishes_core_contracts": {
          "type": "array",
          "items": { "type": "string", "pattern": "^core\\.[a-z0-9_]+\\.[a-z0-9_]+\\.v[1-9]\\d*$" },
          "default": []
        },
        "subscribes_core_contracts": {
          "type": "array",
          "items": { "type": "string", "pattern": "^core\\.[a-z0-9_]+\\.[a-z0-9_]+\\.v[1-9]\\d*$" },
          "default": []
        }
      }
    },
    "integrations": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "proxyma_egress_profiles": { "type": "array", "items": { "type": "string" }, "default": [] },
        "agenthub_capabilities": { "type": "array", "items": { "type": "string" }, "default": [] },
        "rag_catalog_mounts": { "type": "array", "items": { "type": "string" }, "default": [] }
      }
    },
    "blueprint_pack": {
      "type": ["object", "null"],
      "additionalProperties": false,
      "properties": {
        "smart_processes": { "type": "array", "items": { "type": "string" } },
        "pipelines": { "type": "array", "items": { "type": "string" } },
        "typst_templates": { "type": "array", "items": { "type": "string" } },
        "task_templates": { "type": "array", "items": { "type": "string" } },
        "approval_workflows": { "type": "array", "items": { "type": "string" } },
        "saved_views": { "type": "array", "items": { "type": "string" } }
      }
    },
    "external_runtime": {
      "type": ["object", "null"],
      "additionalProperties": false,
      "required": ["oauth2_grant", "webhook_endpoint_profile", "mcp_endpoint"],
      "properties": {
        "oauth2_grant": { "const": "authorization_code_pkce_2_1" },
        "webhook_endpoint_profile": { "type": "string" },
        "mcp_endpoint": { "type": "string", "format": "uri" },
        "mcp_app_csp": {
          "type": "object",
          "additionalProperties": false,
          "properties": {
            "connect_domains": { "type": "array", "items": { "type": "string" } },
            "resource_domains": { "type": "array", "items": { "type": "string" } }
          }
        }
      }
    }
  },
  "allOf": [
    {
      "if": { "properties": { "delivery_tier": { "const": "native_vertical" } } },
      "then": {
        "required": ["database", "php_entrypoints", "rest_prefix"],
        "properties": { "database": { "type": "object" }, "php_entrypoints": { "type": "object" }, "rest_prefix": { "type": "string" }, "external_runtime": { "type": "null" } }
      }
    },
    {
      "if": { "properties": { "delivery_tier": { "const": "blueprint_pack" } } },
      "then": {
        "required": ["blueprint_pack"],
        "properties": { "database": { "type": "null" }, "php_entrypoints": { "type": "null" }, "blueprint_pack": { "type": "object" }, "external_runtime": { "type": "null" } }
      }
    },
    {
      "if": { "properties": { "delivery_tier": { "const": "external_app" } } },
      "then": {
        "required": ["external_runtime"],
        "properties": { "database": { "type": "null" }, "php_entrypoints": { "type": "null" }, "external_runtime": { "type": "object" } }
      }
    }
  ]
}
```

### 2.5. PostgreSQL 19 DDL таблиц `org.mod_*` и шаблон 4-командного `RESTRICTIVE` RLS

```sql
CREATE EXTENSION IF NOT EXISTS btree_gist;

CREATE TABLE org.mod_installed_verticals (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    holding_id uuid NOT NULL,
    vertical_slug varchar(32) NOT NULL CHECK (vertical_slug ~ '^[a-z][a-z0-9_]{1,30}$'),
    delivery_tier varchar(24) NOT NULL CHECK (delivery_tier IN ('blueprint_pack', 'native_vertical', 'external_app')),
    tariff_slot varchar(40) NOT NULL CHECK (tariff_slot ~ '^app:[a-z][a-z0-9_]{1,30}$'),
    licensing_mode varchar(24) NOT NULL CHECK (licensing_mode IN ('per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid')),
    lifecycle_state varchar(32) NOT NULL CHECK (lifecycle_state IN (
        'available', 'provisioning_seed', 'active', 'grace_over_quota',
        'suspended_readonly', 'offboarding_export', 'archived_pending_purge', 'purged'
    )),
    installed_version varchar(32) NOT NULL,
    seed_checksum_sha256 char(64) NOT NULL,
    entitled_internal_seats integer NOT NULL DEFAULT 0 CHECK (entitled_internal_seats >= 0),
    entitled_external_seats integer NOT NULL DEFAULT 0 CHECK (entitled_external_seats >= 0),
    tariff_snapshot_signature bytea,
    grace_expires_at timestamptz,
    suspended_at timestamptz,
    offboard_archive_s3_uri text,
    purge_eligible_after timestamptz,
    installed_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT uq_mod_installed_vertical_slug UNIQUE (holding_id, vertical_slug)
);

CREATE TABLE org.mod_vertical_seat_assignments (
    id uuid NOT NULL DEFAULT uuidv7(),
    holding_id uuid NOT NULL,
    company_id uuid NOT NULL,
    org_path ltree NOT NULL,
    vertical_slug varchar(32) NOT NULL,
    user_id uuid NOT NULL, -- 0 cross-schema FK!
    seat_kind varchar(24) NOT NULL CHECK (seat_kind IN ('internal_crm_user', 'external_standalone')),
    bound_role_key varchar(80) NOT NULL,
    effective_period tstzrange NOT NULL DEFAULT tstzrange(now(), 'infinity', '[)'),
    assigned_by_user_id uuid NOT NULL,
    revoked_reason varchar(64),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (id),
    CONSTRAINT uq_mod_seat_active_period UNIQUE (holding_id, vertical_slug, user_id, effective_period WITHOUT OVERLAPS)
);

CREATE INDEX idx_mod_seats_lookup
    ON org.mod_vertical_seat_assignments (vertical_slug, user_id)
    WHERE upper_inf(effective_period);

CREATE TABLE org.mod_vertical_seeded_artifacts (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    holding_id uuid NOT NULL,
    vertical_slug varchar(32) NOT NULL,
    artifact_kind varchar(32) NOT NULL CHECK (artifact_kind IN (
        'role_preset', 'default_setting', 'smart_process',
        'pipeline', 'typst_template', 'task_template', 'approval_workflow', 'saved_view', 'drive_profile'
    )),
    artifact_logical_key varchar(128) NOT NULL,
    target_entity_uuid uuid NOT NULL,
    vendor_payload_sha256 char(64) NOT NULL,
    current_payload_sha256 char(64) NOT NULL,
    seeded_in_version varchar(32) NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT uq_mod_seeded_artifact UNIQUE (holding_id, vertical_slug, artifact_kind, artifact_logical_key)
);

CREATE TABLE org.mod_vertical_lifecycle_events (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    holding_id uuid NOT NULL,
    vertical_slug varchar(32) NOT NULL,
    from_state varchar(32),
    to_state varchar(32) NOT NULL,
    event_type varchar(48) NOT NULL,
    actor_user_id uuid,
    correlation_id uuid NOT NULL,
    idempotency_key varchar(128) NOT NULL,
    payload jsonb NOT NULL DEFAULT '{}'::jsonb,
    occurred_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT uq_mod_lifecycle_idempotency UNIQUE (holding_id, idempotency_key)
);

ALTER TABLE org.mod_installed_verticals ENABLE ROW LEVEL SECURITY;
ALTER TABLE org.mod_installed_verticals FORCE ROW LEVEL SECURITY;
ALTER TABLE org.mod_vertical_seat_assignments ENABLE ROW LEVEL SECURITY;
ALTER TABLE org.mod_vertical_seat_assignments FORCE ROW LEVEL SECURITY;
ALTER TABLE org.mod_vertical_seeded_artifacts ENABLE ROW LEVEL SECURITY;
ALTER TABLE org.mod_vertical_seeded_artifacts FORCE ROW LEVEL SECURITY;
ALTER TABLE org.mod_vertical_lifecycle_events ENABLE ROW LEVEL SECURITY;
ALTER TABLE org.mod_vertical_lifecycle_events FORCE ROW LEVEL SECURITY;

-- 4-командный RESTRICTIVE гейт на каждой таблице нативной схемы vert_<slug>.*
CREATE POLICY vert_gate_sel ON vert_construction.cns_sites AS RESTRICTIVE FOR SELECT TO crm_runtime
    USING ('construction' = ANY (string_to_array(coalesce(current_setting('flex.read_verticals', true), ''), ',')));
CREATE POLICY vert_gate_ins ON vert_construction.cns_sites AS RESTRICTIVE FOR INSERT TO crm_runtime
    WITH CHECK ('construction' = ANY (string_to_array(coalesce(current_setting('flex.write_verticals', true), ''), ',')));
CREATE POLICY vert_gate_upd ON vert_construction.cns_sites AS RESTRICTIVE FOR UPDATE TO crm_runtime
    USING ('construction' = ANY (string_to_array(coalesce(current_setting('flex.write_verticals', true), ''), ',')))
    WITH CHECK ('construction' = ANY (string_to_array(coalesce(current_setting('flex.write_verticals', true), ''), ',')));
CREATE POLICY vert_gate_del ON vert_construction.cns_sites AS RESTRICTIVE FOR DELETE TO crm_runtime
    USING ('construction' = ANY (string_to_array(coalesce(current_setting('flex.write_verticals', true), ''), ',')));
```

### 2.6. Zero-DDL жизненный цикл вертикали и кросс-вертикальные связи без `vertical -> vertical`
- **Машина состояний:** `available` $\to$ `provisioning_seed` (`onInstall`: 0 DDL, только `INSERT` ролей, настроек, Typst, `DriveProfile`) $\to$ `active` $\leftrightarrow$ `grace_over_quota` (14д) $\to$ `suspended_readonly` $\to$ `offboarding_export` (JSONL + PDF/A-2b + подписанные УКЭП XML в S3) $\to$ `archived_pending_purge` $\to$ `purged` (пакетный `DELETE` строк тенанта в `vert_<slug>.*` без `DROP`/`TRUNCATE` и без потери Legal Hold по `inspectPurgeBlockers()`, далее `REPACK (CONCURRENTLY)` и очистка `mod_vertical_seeded_artifacts` для чистого переустановления).
- **Идемпотентный 3-way SHA-256 merge (`onUpgrade`):** перезаписываются только артефакты, где `current_payload_sha256 === vendor_payload_sha256`; изменённые клиентом шаблоны/правила сохраняются нетронутыми, а новая вендорская версия создаётся рядом как черновик/`paused`.
- **Мгновенный `onSuspend`:** исключает вертикаль из `flex.write_verticals`, отправляет в `McpHub` сигнал `notifications/tools/list_changed` + `ttlMs: 0`, блокирует закэшированные мутирующие тулы (`isError: true`, `VERTICAL_SUSPENDED_READONLY`), а для внешних каналов (напр. ОТА в отеле) отправляет сигнал `StopSell` и буферизует летящие вебхуки в карантин `Proxyma`.
- **Кросс-вертикальная связь (0 `vertical -> vertical` и 0 `in-tx` вызовов):** модули общаются исключительно через нейтральные контракты в `FlexCrm\Core\Contracts\Events\*` поверх Transactional Outbox с дедупликацией доставки `(holding_id, event_id, subscriber_slug)`:

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Core\Contracts\Events\Finance;

use FlexCrm\Core\Contracts\Entities\EntityRef;

final readonly class FinanceLineItem
{
    public function __construct(
        public int $lineNumber,
        public string $description,
        public string $unitCodeOkei,
        public string $quantityFixed6, // Строковое представление numeric(18,6) — zero float!
        public int $unitPriceMinor,
        public int $netAmountMinor,
        public string $vatRateCode,
        public int $vatAmountMinor,
        public int $grossAmountMinor,
    ) {}
}

final readonly class FinanceDocumentReadyV1
{
    public const string CONTRACT_NAME = 'core.finance.document_ready.v1';

    /**
     * @param list<FinanceLineItem> $lines
     * @param list<string> $attachedVaulterNodeIds
     */
    public function __construct(
        public string $eventId,
        public string $holdingId,
        public string $companyId,
        public EntityRef $sourceDocumentRef,
        public EntityRef $counterpartyRef,
        public string $documentSemanticKind,
        public string $statutoryFormCode, // 'fns_691_ks2' | 'fns_970_upd_503' | 'unformalized_primary'
        public string $documentNumber,
        public \DateTimeImmutable $documentDate,
        public string $currencyCode,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public array $lines,
        public array $attachedVaulterNodeIds = [],
    ) {}
}
```

- **Статический барьер и сертификация (`VerticalComplianceSuite`):** Deptrac 3.0 с `--report-uncovered --fail-on-uncovered` разрешает слоям `Vertical_*` зависимости только от `Core_Contracts`, `Packman_Contracts` и `Allowed_Framework_Primitives` (запрещая `Core_Internal_Forbidden`, `InTx_Ports_Forbidden`, `Runtime_DDL_Forbidden` и соседние `Vertical_*`), а правило PHPStan 2.3 `ForbidVerticalInheritanceAndCrossImportRule` с флагом `->nonIgnorable()` запрещает `extends` от `Axioma\Packman\*` и `FlexCrm\*`. Все 12 тестов `VerticalComplianceSuite` обязательны в CI (включая ревизию `pg_class`/`pg_policy` на 4 PERMISSIVE + 4 RESTRICTIVE политики, 0 cross-schema FK в `pg_constraint`, 0 колонок `float4/float8/money` в `pg_attribute`, отказ 403 для `company_owner` без места и инвариант W9 boundary-free в MCP-схемах).

### 2.7. Эталонные кейсы: Строительство, Отели (PMS), Бухгалтерия + `iFina` / `AiFina`
1. **Строительство (`modules/verticals/Construction`, `vert_construction`, префикс `cns_`, слот `app:construction`):**
   - Объекты/секции на `ltree` (`cns_sites`), локальные сметы (`cns_estimates`), снабжение (`cns_supply_requests`), наряды (`cns_work_orders`), акты КС-2 и справки КС-3 (`cns_ks2_acts`, `cns_ks3_certificates`, деньги в `bigint`, объёмы в `numeric(18,6)`).
   - Штатные ПТО/прорабы — внутренние места `per_seat_subset`; внешние субподрядчики/технадзор — `per_seat_standalone` со скоупом `assigned_object`, выделенным тредом Chatom (`allow_external_seat_participants: true`) и подпапкой Vaulter (`contract_term`: `01_ПД_РД`, `02_Сметы_421пр`, `03_КС2_КС3`, `04_Исполнительная`).
   - Валидация XML смет по Методике Минстроя № 421/пр в `bwrap`-песочнице Rust-сайдкара `AgentHub::SmetaValidator` + RAG `KnowKit` (421/пр, СП/ГОСТ); печать PDF/A-2b через Typst; ЭДО КС-2 по приказу ФНС № ЕД-7-26/691@ через `Proxyma` + публикация `core.finance.document_ready.v1`.
   - **MCP-пак:** `construction.list_sites`, `construction.validate_estimate_421pr`, `construction.generate_ks2_ks3`.
2. **Отели / PMS (`modules/verticals/Hospitality`, `vert_hotel`, префикс `htl_`, слот `app:hotel`):**
   - Поскольку `WITHOUT OVERLAPS` в PG 19 не поддерживает `WHERE` (блокируя хранение `cancelled`/`no_show` в той же таблице), применяется синтез: темпоральный `PRIMARY KEY (..., valid_period WITHOUT OVERLAPS)` на сетке сезонных тарифов + частичный `EXCLUDE USING gist` с `company_id WITH =` первым полем (против covert channel между компаниями холдинга) на бронях:
     ```sql
     CREATE TABLE vert_hotel.htl_seasonal_rates (
         company_id uuid NOT NULL,
         room_type_id uuid NOT NULL,
         rate_plan_id uuid NOT NULL,
         valid_period daterange NOT NULL,
         nightly_minor bigint NOT NULL CHECK (nightly_minor >= 0),
         currency_code char(3) NOT NULL,
         org_path ltree NOT NULL,
         PRIMARY KEY (company_id, room_type_id, rate_plan_id, valid_period WITHOUT OVERLAPS)
     );

     CREATE TABLE vert_hotel.htl_reservations (
         id uuid PRIMARY KEY DEFAULT uuidv7(),
         holding_id uuid NOT NULL,
         company_id uuid NOT NULL,
         org_path ltree NOT NULL,
         property_id uuid NOT NULL,
         room_type_id uuid NOT NULL,
         room_id uuid,
         guest_contact_ref_id uuid NOT NULL,  -- EntityRef('sales.contact', id), 0 FK
         commerce_order_ref_id uuid,          -- EntityRef('commerce.order', id), 0 FK
         stay_period tstzrange NOT NULL CHECK (NOT isempty(stay_period)),
         status varchar(24) NOT NULL CHECK (status IN (
             'tentative', 'confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show', 'voided'
         )),
         total_amount_minor bigint NOT NULL CHECK (total_amount_minor >= 0),
         currency_code char(3) NOT NULL,
         ota_channel_code varchar(32),
         ota_external_booking_id varchar(128),
         created_at timestamptz NOT NULL DEFAULT now(),
         CONSTRAINT ex_htl_no_double_booking
             EXCLUDE USING gist (company_id WITH =, room_id WITH =, stay_period WITH &&)
             WHERE (room_id IS NOT NULL AND status NOT IN ('cancelled', 'no_show', 'voided'))
     );
     ```
   - При `checked_out` через Outbox создаёт задачу на уборку (`core.tasks.spawn_requested.v1`) и публикует фолио `core.finance.document_ready.v1`.
   - **MCP-пак:** `hotel.check_availability` (`ui://hotel/v1.0.0/chessboard.html` — версия вшита в URI для инвалидации кэша MCP Apps SEP-1865), `hotel.create_booking`, `hotel.checkout_folio`.
3. **Бухгалтерия CRM + федерация с `iFina` / `AiFina` (`modules/verticals/Accounting` + Sibling Service `iFina`):**
   - Внутри CRM узкий закрытый контур на 2 бухгалтеров из 100 сотрудников (`owner_bypass_forbidden: true` + `fls_fields`), приём первички по `core.finance.document_ready.v1`, выпуск формализованных УПД 5.03 (приказ ФНС № ЕД-7-26/970@ взамен отменённых с 01.01.2026 № 551@/552@), хранение УКЭП XML в Vaulter под `statutory_402fz` (`immutable_statutory_hold`, ст. 29 № 402-ФЗ).
   - **Стыковка с внешней БД `iFina` / `AiFina` под единой оболочкой CRM:** проводки и субконто передаются через типизированный Outbox-порт в отдельную БД `iFina`, а экраны сверки, баланса и биллинговых лицевых счетов `iFina` монтируются прямо в карточки компаний/сделок и боковое меню CRM через `AppPlacements` (`declarative_sdui` + `sandboxed_frame`) с единым SSO/OAuth 2.1 и проверкой места `TariffGatePort`.
   - **MCP-пак:** `accounting.ingest_source_event`, `accounting.generate_upd_970`, `accounting.reconcile_counterparty`.

---

## 3. Движок автоматизации «Роботы и Триггеры», `AppPlacements` и Безопасность (#20)

### 3.1. Архитектура `core.automation_*` (ECA в PG 19) и граница с `Workflows`
- **Лёгкий ECA-контур vs Тяжёлый DAG:** `core.automation_rules` реализует плоскую модель `Event -> Condition -> Delay -> Action[]` (`current_step_idx`) внутри `acc_<hex>` поверх транзакционного `Outbox` и `sys.wakeups` (`WakeupDriver`) **единообразно на любых досках `BoardEngine`** (`Sales`, `Tasks`, `Projects`, `SmartProcesses`, `Verticals`) по полиморфному `EntityRef` (`{namespace}.{type}:{uuid}`). Многошаговые процессы параллельного согласования с кворумами, возвратами и компенсациями изолированы в `core.workflows` (`DagEngine` с чистым портом `WorkflowOrchestratorPort` для эскалации длительных саг в `Temporal`), вызываемом роботом `core.start_workflow` и возвращающем событие `workflow_completed`.
- **Два класса правил (`rule_kind`):**
  - `stage_trigger` — подписка на внешние/межмодульные события (`inbound_message`, `payment_received`, `document_signed`, `form_submitted`, `external_webhook`, `deadline_overdue`, `vertical_event`, `workflow_completed`), проверка `conditions_ast` и атомарный перевод карточки на `stage_id`.
  - `stage_robots` — запуск на `stage_entered`, `entity_created`, `field_changed` (с обязательным фильтром `watched_fields`) или `schedule_before_deadline`; последовательное исполнение `actions_spec[]`: `core.create_task`, `core.change_stage`, `core.assign_responsible`, `core.send_chat_message`, `core.generate_document` (Typst в `bwrap`: без сети, `--root`, 64 МБ RAM / 2 с CPU), `core.http_request` (`Proxyma`), `core.start_workflow`, роботы вертикалей, `ai.run_agent` и партнёрские роботы `app.{vendor}_{slug}.{robot_code}` (`sync_webhook` / `async_waitpoint`).
- **Двухфазное вычисление `conditions_ast` на задержках `sys.wakeups`:** Фаза 1 при срабатывании триггера; Фаза 2 после пробуждения таймера (`recheck_after_delay = true`, `abort_on_stage_exit = true` $\to$ `cancelled_stage_exit` / `cancelled_condition_drift`). При изменении поля дедлайна таймер обновляется по `dedupe_key = "rule:{rule_id}:ent:{entity_ref}"`. Для чтения свежих трасс `automation.explain_run` на реплике используется PG 19 `WAIT FOR LSN '<last_commit_lsn>' WITH (TIMEOUT '1s', NO_THROW)` с fallback на primary.

### 3.2. Пять рубежей защиты от loop-бомб и безопасный AI-робот `ai.run_agent`
1. **`CausationEnvelope`:** проброс `correlation_id`, `causation_id` и `causation_depth <= 8` (превышение $\to$ `halted_max_depth`).
2. **3 уникальных барьера PG 19 в `core.automation_runs`:**
   - `uq_auto_runs_stage_transition (account_id, rule_id, entity_ref, stage_transition_id)` — ровно 1 запуск на переход стадии;
   - `uq_auto_runs_idempotency (account_id, rule_id, entity_ref, idempotency_key)` — чтение конфликта без сжигания XID через PG 19 `INSERT ... ON CONFLICT DO SELECT FOR SHARE RETURNING id, status`;
   - `uq_auto_runs_correlation_antiloop (account_id, correlation_id, rule_id, entity_ref)` — математически обрывает любой цикл длины $k \ge 1$ внутри цепочки `correlation_id` со статусом `halted_loop`.
3. **Redis per-entity sliding window:** `rl:auto:ent:{account_id}:{entity_ref}` блокирует $> 20$ запусков за 60 с (ловит внешние REST-петли, разрывающие `correlation_id`).
4. **Квота аккаунта в `Tariffler`:** минутный token-bucket переводит массовые импорты (10k сделок) в плавный paced-дренаж `IntentWorker` с джиттером (`Queue::route()` в Laravel 13).
5. **Circuit Breaker правила:** при `consecutive_failures >= failure_threshold` (10) правило переходит в `circuit_open` с алертом админу.

**Предохранители `ai.run_agent`:** (1) **152-ФЗ:** первичная запись в РФ БД `acc_<hex>` + токенизация ФИО/телефонов/ИНН/счетов в `PrivacyGateway` (`[[PII_PER_1]]`) для облачных моделей либо `pii_mode = 'ru_attested_only'` (локальный GPU / УЗ-1 облако РФ для медицины и бухгалтерии); (2) двухфазный резерв кредитов в `ControLLM` (`max_ai_credits_per_run`, `daily_ai_credit_cap` $\to$ `skipped_budget_exceeded`); (3) жёсткий блок `openWorldHint: true` и `destructiveHint: true` в авто-режиме (запись только в `allowed_write_fields`); внешние действия переводят запуск в `waiting_hitl` через `AgenTools ConfirmationService` (освобождая PHP-FPM воркер; при увольнении сотрудника токен переназначается руководителю/админу).

### 3.3. PostgreSQL 19 DDL `core.automation_*` и PHP 8.6 контракты роботов

```sql
-- PostgreSQL 19 DDL | Database: acc_<hex> | Schema: core (0 cross-schema FK, lz4, REPACK CONCURRENTLY ready)
CREATE SCHEMA IF NOT EXISTS core;

CREATE TABLE core.automation_rules (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    account_id UUID NOT NULL,
    name TEXT NOT NULL CHECK (char_length(name) BETWEEN 1 AND 200),
    entity_type TEXT NOT NULL CHECK (entity_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'),
    board_id UUID NULL,
    stage_id UUID NULL,
    priority INTEGER NOT NULL DEFAULT 100 CHECK (priority BETWEEN 0 AND 10000),
    rule_kind TEXT NOT NULL CHECK (rule_kind IN ('stage_trigger', 'stage_robots')),
    trigger_event TEXT NOT NULL CHECK (trigger_event IN (
        'stage_entered', 'field_changed', 'entity_created',
        'inbound_message', 'payment_received', 'document_signed',
        'form_submitted', 'schedule_before_deadline',
        'deadline_overdue', 'external_webhook', 'vertical_event',
        'workflow_completed'
    )),
    watched_fields TEXT[] NOT NULL DEFAULT '{}',
    conditions_ast JSONB COMPRESSION lz4 NOT NULL DEFAULT '{"op":"always_true"}'::jsonb,
    recheck_after_delay BOOLEAN NOT NULL DEFAULT true,
    abort_on_stage_exit BOOLEAN NOT NULL DEFAULT true,
    reentry_policy TEXT NOT NULL DEFAULT 'once_per_correlation'
        CHECK (reentry_policy IN ('once_per_correlation', 'once_per_stage_visit', 'once_per_entity_ever')),
    delay_spec JSONB NOT NULL DEFAULT '{"mode":"immediate"}'::jsonb,
    actions_spec JSONB COMPRESSION lz4 NOT NULL DEFAULT '[]'::jsonb,
    max_ai_credits_per_run INTEGER NOT NULL DEFAULT 0 CHECK (max_ai_credits_per_run >= 0),
    daily_ai_credit_cap INTEGER NOT NULL DEFAULT 0 CHECK (daily_ai_credit_cap >= 0),
    failure_threshold SMALLINT NOT NULL DEFAULT 10 CHECK (failure_threshold BETWEEN 1 AND 100),
    consecutive_failures SMALLINT NOT NULL DEFAULT 0 CHECK (consecutive_failures >= 0),
    status TEXT NOT NULL DEFAULT 'active'
        CHECK (status IN ('active', 'paused', 'circuit_open', 'app_suspended')),
    installed_by_app_id UUID NULL, -- Opaque ref to mod.installed_apps(id), 0 cross-schema FK
    blueprint_hash CHAR(64) NULL,
    created_by_user_id UUID NOT NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX idx_auto_rules_dispatch
    ON core.automation_rules (account_id, entity_type, trigger_event, board_id, stage_id, priority)
    WHERE status = 'active';

CREATE INDEX idx_auto_rules_app_provenance
    ON core.automation_rules (account_id, installed_by_app_id)
    WHERE installed_by_app_id IS NOT NULL;

ALTER TABLE core.automation_rules ENABLE ROW LEVEL SECURITY;
ALTER TABLE core.automation_rules FORCE ROW LEVEL SECURITY;

CREATE POLICY core_automation_rules_tenant_rls ON core.automation_rules
    USING (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid));

CREATE TABLE core.automation_runs (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    account_id UUID NOT NULL,
    rule_id UUID NOT NULL REFERENCES core.automation_rules(id) ON DELETE CASCADE,
    entity_ref TEXT NOT NULL CHECK (entity_ref ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$'),
    board_id UUID NULL,
    stage_id_at_start UUID NULL,
    stage_transition_id UUID NULL,
    correlation_id UUID NOT NULL,
    causation_id UUID NOT NULL,
    causation_depth SMALLINT NOT NULL CHECK (causation_depth BETWEEN 0 AND 8),
    idempotency_key TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN (
        'queued', 'waiting_wakeup', 'waiting_hitl', 'waiting_callback',
        'running', 'succeeded', 'partial_failure', 'failed',
        'cancelled_stage_exit', 'cancelled_condition_drift',
        'halted_loop', 'halted_max_depth', 'throttled_quota'
    )),
    current_step_idx SMALLINT NOT NULL DEFAULT 0 CHECK (current_step_idx >= 0),
    wakeup_id UUID NULL,        -- Opaque ref to sys.wakeups(id)
    hitl_token_id UUID NULL,    -- Opaque ref to AgenTools ConfirmationService
    callback_secret_hash BYTEA NULL,
    ai_credits_reserved INTEGER NOT NULL DEFAULT 0,
    ai_credits_consumed INTEGER NOT NULL DEFAULT 0,
    trigger_snapshot JSONB COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    step_outputs JSONB COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    started_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    finished_at TIMESTAMPTZ NULL
);

CREATE UNIQUE INDEX uq_auto_runs_stage_transition
    ON core.automation_runs (account_id, rule_id, entity_ref, stage_transition_id)
    WHERE stage_transition_id IS NOT NULL;

CREATE UNIQUE INDEX uq_auto_runs_idempotency
    ON core.automation_runs (account_id, rule_id, entity_ref, idempotency_key);

CREATE UNIQUE INDEX uq_auto_runs_correlation_antiloop
    ON core.automation_runs (account_id, correlation_id, rule_id, entity_ref);

CREATE INDEX idx_auto_runs_entity_lookup
    ON core.automation_runs (account_id, entity_ref, started_at DESC);

CREATE INDEX idx_auto_runs_active_waits
    ON core.automation_runs (account_id, status, wakeup_id)
    WHERE status IN ('waiting_wakeup', 'waiting_hitl', 'waiting_callback');

ALTER TABLE core.automation_runs ENABLE ROW LEVEL SECURITY;
ALTER TABLE core.automation_runs FORCE ROW LEVEL SECURITY;

CREATE POLICY core_automation_runs_tenant_rls ON core.automation_runs
    USING (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid));

CREATE TABLE core.automation_step_logs (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    account_id UUID NOT NULL,
    run_id UUID NOT NULL REFERENCES core.automation_runs(id) ON DELETE CASCADE,
    step_idx SMALLINT NOT NULL CHECK (step_idx >= 0),
    robot_code TEXT NOT NULL,
    provider_app_id UUID NULL,
    status TEXT NOT NULL CHECK (status IN (
        'succeeded', 'failed', 'skipped_condition', 'skipped_budget_exceeded',
        'waiting_hitl', 'waiting_callback', 'rejected_by_hitl', 'revoked_app'
    )),
    attempt SMALLINT NOT NULL DEFAULT 1 CHECK (attempt >= 1),
    duration_ms INTEGER NOT NULL DEFAULT 0 CHECK (duration_ms >= 0),
    eval_trace JSONB COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    input_snapshot JSONB COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    output_snapshot JSONB COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    error_code TEXT NULL,
    error_detail TEXT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (account_id, run_id, step_idx, attempt)
);

CREATE INDEX idx_auto_step_logs_run
    ON core.automation_step_logs (account_id, run_id, step_idx);

ALTER TABLE core.automation_step_logs ENABLE ROW LEVEL SECURITY;
ALTER TABLE core.automation_step_logs FORCE ROW LEVEL SECURITY;

CREATE POLICY core_automation_step_logs_tenant_rls ON core.automation_step_logs
    USING (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid));
```

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Core\Automation\Contracts;

use Time\Duration;

final readonly class CausationEnvelope
{
    public const int MAX_CHAIN_DEPTH = 8;

    public int $boundedDepth;

    public function __construct(
        public string $accountId,
        public string $correlationId,
        public string $causationId,
        public int $rawDepth = 0,
        public ?string $originRuleId = null,
        public bool $isDryRun = false,
    ) {
        $this->boundedDepth = clamp($this->rawDepth, 0, self::MAX_CHAIN_DEPTH + 1);
    }

    public function exceedsDepthLimit(): bool
    {
        return $this->rawDepth > self::MAX_CHAIN_DEPTH;
    }

    public function nextHop(string $newCausationId, string $ruleId): self
    {
        return new self(
            accountId: $this->accountId,
            correlationId: $this->correlationId,
            causationId: $newCausationId,
            rawDepth: $this->rawDepth + 1,
            originRuleId: $ruleId,
            isDryRun: $this->isDryRun,
        );
    }
}

enum StepOutcomeState: string
{
    case Succeeded = 'succeeded';
    case WaitingHitl = 'waiting_hitl';
    case WaitingCallback = 'waiting_callback';
    case SkippedBudget = 'skipped_budget_exceeded';
    case FailedRetryable = 'failed_retryable';
    case FailedTerminal = 'failed_terminal';
}

final readonly class RobotStepResult
{
    public bool $isTerminal;

    public function __construct(
        public StepOutcomeState $state,
        public array $outputs = [],
        public ?string $waitTokenId = null,
        public ?Duration $maxWaitDuration = null,
        public int $aiCreditsConsumed = 0,
        public ?string $errorCode = null,
    ) {
        $this->isTerminal = match ($this->state) {
            StepOutcomeState::Succeeded,
            StepOutcomeState::SkippedBudget,
            StepOutcomeState::FailedTerminal => true,
            default => false,
        };
    }
}

interface RobotHandlerInterface
{
    public string $robotCode { get; }
    public bool $supportsDryRun { get; }

    public function validateConfig(array $configPayload): void;

    public function execute(
        RobotExecutionContext $ctx,
        array $resolvedInputs,
    ): RobotStepResult;
}

abstract readonly class AbstractCoreRobot implements RobotHandlerInterface
{
    public bool $supportsDryRun = true;

    protected function normalizeEntityKey(string $rawRef): string
    {
        return $rawRef
            |> trim(...)
            |> str_replace(' ', '', ?)
            |> strtolower(...);
    }
}
```

### 3.4. Единая UI-оболочка `AppPlacements` (для 1st-Party вертикалей, `iFina`/`AiFina` и 3rd-Party Apps)
- **Как обеспечивается «единая оболочка CRM» для `iFina` и внешних сервисов (`brief.txt`):** фреймворк-независимый бэкенд-сервис `PlacementResolver` (`GET /api/v1/ui/placements?slot={slot}&entity_ref={ref}`) вычисляет пересечение:
  `InstallActive(acc, app) ∩ TariffAllows(acc, app, placement) ∩ HasAppSeat(acc, user, app) ∩ RoleHasCaps(acc, user, required_capabilities) ∩ TargetMatches(placement, entity_ref)`
  (90 сотрудникам без места вертикали вкладки и кнопки не отдаются даже в JSON API; горячий кэш `placements:{acc}:{user}:{role_epoch}:{seat_epoch}` с `Cache::touch()`).
- **8 канонических слотов:** `entity.card.tab`, `entity.card.sidebar`, `board.toolbar.action`, `navigation.sidebar.item`, `settings.module.panel`, `automation.robot.provider`, `messenger.slash_command`, `mcp.toolset`.
- **4 режима рендеринга (`render_mode`):**
  1. `declarative_sdui` — платформенно-независимое JSON-дерево дизайн-системы (`StatGroup`, `KeyValueList`, `DataTable`, `Form`, `ActionButton`, `AlertBanner`, `Timeline`), получаемое из манифеста или через `Proxyma` от бэкенда `iFina`/партнёра с центральной фильтрацией FLS (нативно работает и в Web SPA, и в iOS/Android!).
  2. `native_packman_panel` — нативные компоненты 1st-party модулей `Tier 2`.
  3. `sandboxed_frame` — строгий iframe (`allow-scripts allow-forms`, без `allow-same-origin` cookies, одноразовый 60-сек `launch_token` через PostMessage Bridge / стандарт MCP Apps SEP-1865 `ui://`) для сложных интерактивных холстов (шахматка отеля, BIM-чертежи, сложные бухгалтерские ведомости `iFina`, WebRTC-софтфон).
  4. `headless_action` — серверное действие по клику через `Proxyma`.

#### DDL витрины и установленных приложений (`cp_marketplace_*` и `mod.installed_apps`)
```sql
-- Control Plane (DB: flexcrm_control)
CREATE TABLE cp_marketplace_apps (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    app_code TEXT NOT NULL UNIQUE CHECK (app_code ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
    seller_id UUID NOT NULL,
    tier TEXT NOT NULL CHECK (tier IN ('blueprint_pack', 'native_vertical', 'external_3rd_party')),
    pricing_model TEXT NOT NULL CHECK (pricing_model IN (
        'free', 'included_in_tariff', 'per_seat_subset', 'per_seat_standalone', 'account_flat'
    )),
    published_version_id UUID NULL,
    review_status TEXT NOT NULL DEFAULT 'draft' CHECK (review_status IN ('draft', 'in_review', 'published', 'suspended')),
    ru_152fz_attested BOOLEAN NOT NULL DEFAULT false,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE cp_marketplace_app_versions (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    app_id UUID NOT NULL REFERENCES cp_marketplace_apps(id) ON DELETE CASCADE,
    version TEXT NOT NULL,
    manifest_json JSONB COMPRESSION lz4 NOT NULL,
    manifest_sha256 CHAR(64) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (app_id, version)
);

CREATE TABLE cp_app_trial_ledger (
    account_id UUID NOT NULL,
    app_code TEXT NOT NULL,
    first_trial_started_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, app_code)
);

-- Tenant Cell (DB: acc_<hex>, Schema: mod)
CREATE SCHEMA IF NOT EXISTS mod;

CREATE TABLE mod.installed_apps (
    id UUID PRIMARY KEY DEFAULT uuidv7(),
    account_id UUID NOT NULL,
    cp_app_id UUID NOT NULL,
    app_code TEXT NOT NULL,
    tier TEXT NOT NULL CHECK (tier IN ('blueprint_pack', 'native_vertical', 'external_3rd_party')),
    installed_version TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('trialing', 'active', 'past_due_grace', 'suspended', 'revoked')),
    requires_app_seat BOOLEAN NOT NULL DEFAULT true,
    purchased_seats INTEGER NULL CHECK (purchased_seats IS NULL OR purchased_seats >= 0),
    service_principal_id UUID NULL, -- Изолированный бот-принципал для фоновых вызовов
    webhook_secret_enc BYTEA NULL,
    webhook_prev_secret_enc BYTEA NULL,
    webhook_secret_rot_until TIMESTAMPTZ NULL,
    manifest_snapshot JSONB COMPRESSION lz4 NOT NULL,
    installed_by_user_id UUID NOT NULL,
    trial_ends_at TIMESTAMPTZ NULL,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    installed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (account_id, app_code)
);

ALTER TABLE mod.installed_apps ENABLE ROW LEVEL SECURITY;
ALTER TABLE mod.installed_apps FORCE ROW LEVEL SECURITY;

CREATE POLICY mod_installed_apps_tenant_rls ON mod.installed_apps
    USING (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid))
    WITH CHECK (account_id = (SELECT NULLIF(current_setting('app.account_id', true), '')::uuid));
```

#### Секции `placements` и `external_mcp` из `marketplace-app-manifest.schema.json`
```json
{
  "$defs": {
    "placementDescriptor": {
      "type": "object",
      "additionalProperties": false,
      "required": ["placement_code", "slot", "i18n_title_key", "render_mode", "access_gate"],
      "properties": {
        "placement_code": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,47}$" },
        "slot": {
          "type": "string",
          "enum": [
            "entity.card.tab", "entity.card.sidebar", "board.toolbar.action",
            "navigation.sidebar.item", "settings.module.panel",
            "automation.robot.provider", "messenger.slash_command", "mcp.toolset"
          ]
        },
        "i18n_title_key": { "type": "string" },
        "icon": { "type": "string", "maxLength": 64 },
        "priority": { "type": "integer", "minimum": 0, "maximum": 1000, "default": 100 },
        "target_filter": {
          "type": "object",
          "additionalProperties": false,
          "properties": {
            "entity_types": { "type": "array", "items": { "type": "string" } },
            "board_types": { "type": "array", "items": { "type": "string" } }
          }
        },
        "access_gate": {
          "type": "object",
          "additionalProperties": false,
          "required": ["require_app_seat", "required_capabilities"],
          "properties": {
            "require_app_seat": { "type": "boolean", "default": true },
            "required_capabilities": { "type": "array", "items": { "type": "string" } },
            "min_tariff_feature": { "type": "string" }
          }
        },
        "render_mode": {
          "type": "string",
          "enum": ["declarative_sdui", "native_packman_panel", "sandboxed_frame", "headless_action"]
        },
        "sdui_source": {
          "type": "object",
          "additionalProperties": false,
          "properties": {
            "endpoint_url": { "type": "string", "format": "uri", "pattern": "^https://" },
            "static_layout": { "type": "object" },
            "cache_ttl_seconds": { "type": "integer", "minimum": 0, "maximum": 3600, "default": 0 }
          }
        },
        "frame_source": {
          "type": "object",
          "additionalProperties": false,
          "properties": {
            "launch_url": { "type": "string", "format": "uri", "pattern": "^https://" },
            "sandbox_flags": {
              "type": "array",
              "items": { "enum": ["allow-scripts", "allow-forms", "allow-popups", "allow-downloads"] }
            },
            "height_px": { "type": "integer", "minimum": 120, "maximum": 1600 }
          }
        },
        "robot_spec": {
          "type": "object",
          "additionalProperties": false,
          "required": ["robot_code", "execution_mode", "action_url", "input_schema"],
          "properties": {
            "robot_code": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,47}$" },
            "execution_mode": { "type": "string", "enum": ["sync_webhook", "async_waitpoint"] },
            "max_wait_seconds": { "type": "integer", "minimum": 5, "maximum": 604800, "default": 86400 },
            "action_url": { "type": "string", "format": "uri", "pattern": "^https://" },
            "input_schema": { "type": "object" },
            "output_schema": { "type": "object" }
          }
        },
        "slash_command_spec": {
          "type": "object",
          "additionalProperties": false,
          "required": ["command", "handler_url"],
          "properties": {
            "command": { "type": "string", "pattern": "^/[a-z][a-z0-9_-]{1,31}$" },
            "args_hint_i18n_key": { "type": "string" },
            "handler_url": { "type": "string", "format": "uri", "pattern": "^https://" }
          }
        }
      }
    },
    "externalMcpDescriptor": {
      "type": "object",
      "additionalProperties": false,
      "required": ["transport", "endpoint_url", "resource_indicator", "namespace_prefix", "auth_strategy", "pinned_tools"],
      "properties": {
        "transport": { "const": "streamable_http" },
        "endpoint_url": { "type": "string", "format": "uri", "pattern": "^https://" },
        "resource_indicator": { "type": "string", "format": "uri" },
        "namespace_prefix": { "type": "string", "pattern": "^ext\\.[a-z0-9_]+\\.[a-z0-9_]+$" },
        "auth_strategy": {
          "type": "string",
          "enum": ["oauth2_1_client_credentials", "oauth2_1_obo_pkce", "mtls_hmac_proxyma"]
        },
        "max_call_timeout_ms": { "type": "integer", "minimum": 1000, "maximum": 25000, "default": 10000 },
        "pii_policy": {
          "type": "string",
          "enum": ["mask_strict_152fz", "deny_pii_fields", "certified_ru_processor_dpa"],
          "default": "mask_strict_152fz"
        },
        "pinned_tools": {
          "type": "array",
          "minItems": 1,
          "maxItems": 32,
          "items": {
            "type": "object",
            "additionalProperties": false,
            "required": ["name", "schema_sha256", "effective_hitl_policy"],
            "properties": {
              "name": { "type": "string", "pattern": "^[a-zA-Z0-9_-]{1,64}$" },
              "schema_sha256": { "type": "string", "pattern": "^[a-f0-9]{64}$" },
              "declared_read_only": { "type": "boolean", "default": false },
              "effective_hitl_policy": {
                "type": "string",
                "enum": ["always_confirm", "confirm_on_write", "auto_read_only_verified"]
              }
            }
          }
        }
      }
    }
  }
}
```

### 3.5. OAuth 2.1, FLS, `Proxyma`, федерация внешних MCP и Multi-Seller сплит
- **Авторизация и FLS:** `OAuth 2.1 + PKCE (S256) + RFC 8707` (TTL Access-токена 15 мин, ротация Refresh). В интерактивном режиме эффективные права равны `GrantedScopes ∩ ActiveRole(user) ∩ AppSeat(user, app) ∩ FLS(user)`; в фоновом — изолированный `AppServicePrincipal` (`service_principal_id`), где `PII_SENSITIVE` и `FINANCIAL_CONFIDENTIAL` по умолчанию `Hidden`. `FlsFieldProjector` вырезает `Hidden`-поля из JSON:API и diff-вебхуков и блокирует фильтрацию/сортировку по ним (`422 UNKNOWN_OR_RESTRICTED_FIELD`). Удаление ключа `app_grant_epoch:{acc}:{installed_app_id}` в Redis мгновенно отзывает токены и останавливает задания в очереди `Proxyma`.
- **`Proxyma` (`sys.egress`):** (1) **Send-Time Anti-SSRF:** выделенный egress-VLAN, WHATWG/RFC 3986 парсер PHP 8.6, белый список `allowed_domains`, DNS-резолв и проверка IP на сокете в момент TCP connect, блок приватных/loopback/link-local/CGNAT/metadata IPv4/IPv6 (включая `::ffff:0:0/96`) и блок 3xx редиректов; (2) **Standard Webhooks 1.0:** заголовки `webhook-id`, `webhook-timestamp` ($\pm 300$ с), `webhook-signature` (`v1,<base64>` HMAC-SHA256 по `{id}.{ts}.{body}` с 24ч передачей двойной подписи `v1,sig_new v1,sig_prev` при ротации ключа). Для собственных систем вроде **`iFina`** доступен внутренний доверенный профиль `mtls_hmac_proxyma` + `certified_ru_processor_dpa`.
- **Федерация внешних MCP (`knowkit/mcp-bridge`):** обнаружение по RFC 9728 + отдельный внешний токен по RFC 8707 (`resource` = URI внешнего MCP, **zero token passthrough**); монтирование с префиксом `ext.{vendor}_{slug}.{tool_name}`; сверка `schema_sha256` канонического `name + description + inputSchema` при `tools/list` против Tool Poisoning / Rug-Pull; отключение обратного `sampling`; недоверие к внешним хинтам (`always_confirm` в `AgenTools`, кроме прошедших аудит `auto_read_only_verified` — в т.ч. read-only тулов `iFina`).
- **Multi-Seller расщепление в `Commerz` (`order_groups`):** для будущих партнёрских приложений (Tier 3B) корзина расщепляется на `OrderGroup #1` (FlexCRM + 1st-party вертикали + `iFina`) и `OrderGroup #2..N` (партнёры с удержанием агентской комиссии `revenue_share_bps` без потерь копейки: `PlatformFeeMinor = round(LineNetMinor * RevenueShareBps / 10000)`, `PartnerNetMinor = LineNetMinor - PlatformFeeMinor`). Триал 14 дней выдаётся строго 1 раз на `(account_id, app_code)` по `cp_app_trial_ledger`.

### 3.6. Двухфазный MCP-каталог автоматизации и маркетплейса (`Receipt Handle + HITL`)
Мутирующие инструменты отвергают вызов без валидной 15-минутной квитанции симуляции/котировки (`dry_run_receipt_id` / `quote_id`), привязанной к `(account_id, user_id)`:

| Инструмент MCP | `readOnlyHint` | `destructiveHint` | `idempotentHint` | `openWorldHint` | Гейт | Роль и контракт |
|---|---|---|---|---|---|---|
| `automation.list_rules` | `true` | — | — | `false` | Авто | Фильтрация правил/триггеров по `entity_type`, `board_id`, `stage_id`, `status`, `consecutive_failures` |
| `automation.dry_run_rule` | `true` | — | — | `false` | Авто | `READ ONLY` прогон проекта правила на карточке `sample_entity_ref`, поиск циклов стадий, оценка кредитов `ControLLM`, выдача `dry_run_receipt_id` (TTL 15 мин) |
| `automation.create_rule` | `false` | `false` | `true` | `false` | **HITL** | Требует `idempotency_key` + `dry_run_receipt_id`, рендерит превью в `AgenTools` и пишет в `core.automation_rules` |
| `automation.update_rule` | `false` | `true` | `true` | `false` | **HITL** | Обновление AST условий/шагов, пауза или сброс `circuit_open` с аудитом |
| `automation.explain_run` | `true` | — | — | `false` | Авто | По `entity_ref` (`run_id`/`rule_id`) отдаёт точный `verdict_code` (`EXECUTED_OK`, `CANCELLED_STAGE_EXIT_DURING_DELAY`, `BLOCKED_BY_ANTILOOP`, `THROTTLED_BY_QUOTA` и др.) и слепок Фазы 1/2 |
| `marketplace.search_apps` | `true` | — | — | `false` | Авто | Полнотекстовый + векторный (`whereVectorSimilarTo`) поиск по витрине с фильтром `ru_152fz_attested` |
| `marketplace.describe_app` | `true` | — | — | `false` | Авто | Манифест, `oauth_scopes`, `placements`, роботы, внешние MCP и совместимость с тарифом |
| `marketplace.install_app` | `false` | `true` | `true` | `true` | **HITL** | По подтверждённому `quote_id` ставит `BlueprintPack`, включает `NativeVertical` или оформляет заказ |

---

## 4. `CONFLICTS & ALIGNMENT NOTES` (Расхождения между #9, #10 и #20 и каноническое выравнивание для Wave 2)

При сквозной сверке трёх исследовательских отчётов выявлены **8 архитектурных коллизий**, которые необходимо жестко унифицировать перед генерацией спецификаций Wave 2:

| № | Узел конфликта | Отчёт #9 (Тарифы) | Отчёт #10 (VerticalHost) | Отчёт #20 (Автоматизация / Market) | Каноническое решение (Alignment Standard) |
|---|---|---|---|---|---|
| **C1** | **Таблицы мест `AppSeat` в БД тенанта `acc_<hex>` (тройное дублирование!)** | `access.acc_seat_pool_caps` + `access.acc_app_seat_assignments` (с `custody_proof`, `seat_ordinal`, `is_pinned`, `assigned_epoch`) | `org.mod_vertical_seat_assignments` (`tstzrange WITHOUT OVERLAPS`, `org_path`, `bound_role_key`, но **без** `custody_proof` и `seat_ordinal`) | `mod.app_seat_assignments` (простая связка `(account_id, installed_app_id, user_id)` **без** криптографии и оргструктуры) | **Единый источник истины по местам — `access.acc_app_seat_assignments` (+ `acc_seat_pool_caps`) из #9.** Отдельные таблицы мест в `org.mod_*` и `mod.*` упразднить! Роль и `org_path`/`assigned_object` хранятся в штатном RBAC `AzGuard`, а GUC вертикали вычисляется как пересечение `VerifiedAppSeat(access.*) ∩ ActiveRoleScope(AzGuard)`. |
| **C2** | **Реестры инсталляций в тенанте и каталога в Control Plane** | `entitlements.cp_catalog_*` в `flexcrm_control` | `org.mod_installed_verticals` + `mod_vertical_seeded_artifacts` + `mod_vertical_lifecycle_events` в схеме `org` | `public.cp_marketplace_*` в `flexcrm_control`; `mod.installed_apps` в схеме `mod` | **В Tenant DB:** единая схема `mod` с таблицами `mod.installed_apps` (объединяющей lifecycle/purge/S3 колонки из #10 и `service_principal_id`/`webhook_secret_enc`/`manifest_snapshot` из #20), `mod.seeded_artifacts` и `mod.lifecycle_events`. **В Control Plane:** запретить таблицы в `public` — вынести витрину в схему `marketplace.*` со ссылкой `slot_key` на `entitlements.cp_catalog_components`. |
| **C3** | **Формат `slot_key` для внешних мест и `app_code`** | `app:construction_subcontractor` (`^app:[a-z0-9_]+$`) | Субслот через второе двоеточие `app:construction:external_seat` (**ломает CHECK-регулярку #9!**) | `app_code` вида `{vendor}.{slug}` (`flexcrm.construction`, `partner.whatsapp_ai`) | Зафиксировать плоский формат слота Tariffler **`app:<slug>` / `app:<slug>_external`** (`^[a-z0-9_]+$` после `app:`, 100% совместимо с #9), а в витрине хранить `app_code = <vendor>.<slug>` с явным маппингом на `slot_key`. |
| **C4** | **Формат `EntityRef` и синтаксический баг regex в DDL #20** | — | `<slug>.<entity>` без `vert_` (`construction.ks2_act`, `hotel.reservation`), объект `EntityRef($type, $id)` | Смешанно `vert_hotel.booking:uuid` и `sales.deal:uuid`; в DDL `core.automation_*` пропала точка в regex (`\[a-z]` вместо `\.[a-z]`) | Канонический `typeKey`: **`<slug>.<entity>`** (`sales.deal`, `construction.ks2_act`, `hotel.reservation`, `ifina.invoice`); строковая форма `EntityRef`: **`<slug>.<entity>:<uuidv7>`** (префикс БД `vert_` не протекает в доменные ссылки!). Regex в DDL исправлен на `'^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$'`. |
| **C5** | **Таксономия `DeliveryTier` (учёт `iFina` из `brief.txt`) и `licensing_mode`** | `per_seat_subset`, `per_seat_standalone`, `account_flat`, `hybrid_base_plus_seats` (`app:accounting` = `hybrid_base_plus_seats`) | `blueprint_pack`, `native_vertical`, `external_app`; `hybrid` = internal + external места; `accounting` = `per_seat_subset` | `blueprint_pack`, `native_vertical`, `external_3rd_party`; в `pricing_model` нет `hybrid`, но есть `free` и `included_in_tariff` | 1. Уровень 3 назвать **`external_app`** с полем `trust_tier: 'first_party_sibling' | 'verified_partner'` (чтобы собственная система **`iFina` / `AiFina`** на своей БД не маркировалась как `3rd_party` и получала `mtls_hmac_proxyma` + `OrderGroup #1`). 2. В `licensing_mode` зафиксировать полный enum #9 + `'free'`/`'included_in_tariff'`; связку штатных и внешних мест оформлять парой слотов (`app:construction` + `app:construction_external`), не путая с ценовым `hybrid_base_plus_seats`. |
| **C6** | **Имена GUC PostgreSQL 19, ключ L1-тенанта и InitPlan RLS (S08)** | `account_id`, `current_setting('app.account_id', true)`, роль `flexcrm_tenant_app` | `holding_id` + `company_id` + `org_path`, `current_setting('flex.holding_id', true)`, `flex.read_verticals`, роль `crm_runtime` | `account_id`, `current_setting('app.account_id', true)` (без обёртки `(SELECT ...)` для InitPlan!) | Унифицировать префикс GUC на `app.*` (`app.account_id`, `app.company_id`, `app.org_path`, `app.read_verticals`, `app.write_verticals`), зафиксировать единое имя runtime-роли БД по S07 и **во всех RLS-политиках оборачивать чтение GUC в `(SELECT NULLIF(current_setting(...), '')::uuid)`** для срабатывания PostgreSQL InitPlan (правило S08). |
| **C7** | **Два манифеста (#10 vs #20) и два UI-протокола (`MCP Apps ui://` vs `AppPlacements SDUI`)** | `tariff-catalog.v2.json` | `vertical-manifest.v2.schema.json` + `VerticalUiSlotContributor` + `MCP Apps (SEP-1865, ui://)` | `marketplace-app-manifest.schema.json` + `placements` (`declarative_sdui` + `sandboxed_frame`) + `external_mcp` (`schema_sha256`) | Объединить схемы расширений в единый **`app-manifest.v2.schema.json`** (включающий `database`, `php_entrypoints`, `entity_types` с `DriveProfile`/`DiscussionProfile`/`PrivacyRetention` и `event_wiring` из #10 + 8 слотов `placements` и `external_mcp` с `schema_sha256` из #20). В Web/Mobile оболочке CRM основной рендер — `declarative_sdui` (+ `native_packman_panel` для Tier 2), а для сложных холстов и ИИ-чата — `sandboxed_frame` / `MCP Apps ui://`. Цены брать строго из `entitlements.cp_catalog_*`. |
| **C8** | **Округление прорации (#9 vs #20), финал `grace_over_quota` и дубли MCP-тулов** | `BigRational` + метод **Гамильтона**; после 14д грейса read-only **только у excess-мест**; MCP `tariffs.*` / `billing.*` | После 14д грейса **вся вертикаль** уходит в `suspended_readonly` | Построчный `ROUND_HALF_EVEN`; даунгрейд требует ручного снятия мест заранее; дубли MCP `marketplace.calculate_install_quote` и `marketplace.assign_seats` | 1. Расчёт счетов и НДС 22% — **строго по Гамильтону (#9)**, а сплит комиссии партнёра `revenue_share_bps` (#20) — вторым шагом от аллоцированного `LineNetMinor`. 2. После 14д `grace_over_quota` переводить в `blocked_over_quota` (read-only) **только excess-места** (`is_pinned DESC, seat_ordinal ASC`), оставляя полный `suspended_readonly` только для `purchased_seats = 0` или неуплаты счёта. 3. Удалить дублирующие MCP-тулы `marketplace.calculate_install_quote` и `marketplace.assign_seats` в пользу канонических `tariffs.calculate_quote`, `billing.create_amendment_draft` и `tariffs.assign_app_seat`. |

---

## Приложение A. Эталонные JSON-структуры каталога тарифов и диагностических MCP-инструментов

### A.1. Структура `architecture/manifests/tariff-catalog.v2.json` (#9)
```json
{
  "$schema": "./tariff-catalog.v2.schema.json",
  "schema_version": "2.0",
  "catalog_version": 4,
  "currency": "RUB",
  "cycle_discounts": {
    "monthly": { "months_multiplier": 1, "discount_bps": 0 },
    "quarterly": { "months_multiplier": 3, "discount_bps": 500 },
    "annual": { "months_multiplier": 12, "discount_bps": 1500 }
  },
  "bundle_discounts": [
    {
      "bundle_code": "multi_vertical_duo",
      "min_distinct_apps": 2,
      "eligible_slot_pattern": "^app:(construction|accounting|hotel|clinic|logistics)$",
      "discount_bps": 500,
      "priority": 20
    },
    {
      "bundle_code": "multi_vertical_suite",
      "min_distinct_apps": 3,
      "eligible_slot_pattern": "^app:(construction|accounting|hotel|clinic|logistics)$",
      "discount_bps": 1000,
      "priority": 10
    }
  ],
  "base_plans": [
    {
      "slot_key": "base:plan",
      "edition_code": "business",
      "title_ru": "Бизнес CRM + Цифровой офис",
      "licensing_mode": "per_seat_subset",
      "seat_dependency": "requires_base_seat",
      "billing_cycles": ["monthly", "quarterly", "annual"],
      "flat_fee_minor": 0,
      "tier_mode": "graduated",
      "min_qty": 5,
      "max_qty": 500,
      "price_bands": [
        { "from_qty": 1, "to_qty": 20, "unit_price_minor": 120000 },
        { "from_qty": 21, "to_qty": 100, "unit_price_minor": 100000 },
        { "from_qty": 101, "to_qty": 500, "unit_price_minor": 85000 }
      ],
      "features": {
        "crm.core.enabled": true,
        "crm.automation.enabled": true,
        "messenger.core.enabled": true,
        "vaulter.core.enabled": true,
        "vaulter.collab.enabled": true,
        "vaulter.sheets.enabled": true,
        "attendance.core.enabled": true,
        "ai.mcp.enabled": true,
        "mcp.write.enabled": true
      },
      "limits": {
        "quota.crm.contacts.max": "250000",
        "quota.crm.deals.max": "100000",
        "quota.vaulter.storage.bytes": "107374182400",
        "quota.org.companies.max": "3"
      }
    }
  ],
  "app_modules": [
    {
      "slot_key": "app:construction",
      "title_ru": "Отраслевое решение: Строительство и СМР",
      "licensing_mode": "per_seat_subset",
      "seat_dependency": "requires_base_seat",
      "tax_category": "ru_registry_software_license",
      "editions": [
        {
          "edition_code": "pro",
          "flat_fee_minor": 0,
          "tier_mode": "graduated",
          "min_qty": 1,
          "max_qty": null,
          "price_bands": [
            { "from_qty": 1, "to_qty": 25, "unit_price_minor": 250000 },
            { "from_qty": 26, "to_qty": null, "unit_price_minor": 210000 }
          ],
          "features": {
            "construction.projects.enabled": true,
            "construction.ks2_ks3.enabled": true,
            "construction.site_journal.enabled": true
          },
          "limits": { "quota.construction.active_sites.max": "100" }
        }
      ]
    },
    {
      "slot_key": "app:construction_subcontractor",
      "title_ru": "Внешний портал субподрядчика / технадзора",
      "licensing_mode": "per_seat_standalone",
      "seat_dependency": "standalone_external_allowed",
      "tax_category": "ru_registry_software_license",
      "editions": [
        {
          "edition_code": "standard",
          "flat_fee_minor": 0,
          "tier_mode": "flat_unit",
          "min_qty": 1,
          "max_qty": 2000,
          "price_bands": [{ "from_qty": 1, "to_qty": null, "unit_price_minor": 49000 }],
          "features": { "construction.subcontractor_portal.enabled": true },
          "limits": {}
        }
      ]
    },
    {
      "slot_key": "app:accounting",
      "title_ru": "Бухгалтерия, Первичка и Сверки",
      "licensing_mode": "hybrid_base_plus_seats",
      "seat_dependency": "requires_base_seat",
      "tax_category": "ru_registry_software_license",
      "editions": [
        {
          "edition_code": "pro",
          "flat_fee_minor": 300000,
          "tier_mode": "flat_unit",
          "min_qty": 1,
          "max_qty": 100,
          "price_bands": [{ "from_qty": 1, "to_qty": null, "unit_price_minor": 180000 }],
          "features": {
            "accounting.subledger.enabled": true,
            "accounting.edo_upd_503.enabled": true,
            "accounting.bank_sync.enabled": true
          },
          "limits": {}
        }
      ]
    }
  ],
  "resource_addons": [
    {
      "slot_key": "addon:storage_10gb",
      "title_ru": "Пакет хранилища Vaulter (+10 ГБ)",
      "licensing_mode": "account_flat",
      "seat_dependency": "none",
      "edition_code": "standard",
      "flat_fee_minor": 0,
      "tier_mode": "flat_unit",
      "unit_price_minor": 80000,
      "limits_delta": { "quota.vaulter.storage.bytes": "10737418240" }
    }
  ],
  "usage_pools": [
    {
      "slot_key": "pool:ai_credits_1m",
      "title_ru": "Пакет ControLLM (1 000 000 AI-кредитов)",
      "licensing_mode": "account_flat",
      "seat_dependency": "none",
      "revenue_recognition": "upon_consumption",
      "edition_code": "standard",
      "tier_mode": "flat_unit",
      "unit_price_minor": 500000,
      "controllm_grant_credits": "1000000"
    }
  ]
}
```

### A.2. JSON Schema дескрипторов `automation.dry_run_rule` и `automation.explain_run` (#20)
```json
[
  {
    "name": "automation.dry_run_rule",
    "inputSchema": {
      "$schema": "https://json-schema.org/draft/2020-12/schema",
      "type": "object",
      "additionalProperties": false,
      "required": ["sample_entity_ref", "rule_draft"],
      "properties": {
        "sample_entity_ref": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$" },
        "rule_draft": { "type": "object" }
      }
    },
    "outputSchema": {
      "$schema": "https://json-schema.org/draft/2020-12/schema",
      "type": "object",
      "additionalProperties": false,
      "required": ["dry_run_receipt_id", "conditions_matched", "resolved_wakeup_at", "detected_stage_cycles", "estimated_ai_credits", "planned_steps"],
      "properties": {
        "dry_run_receipt_id": { "type": "string", "format": "uuid" },
        "conditions_matched": { "type": "boolean" },
        "resolved_wakeup_at": { "type": ["string", "null"], "format": "date-time" },
        "detected_stage_cycles": { "type": "array", "items": { "type": "string" } },
        "estimated_ai_credits": { "type": "integer", "minimum": 0 },
        "planned_steps": { "type": "array", "items": { "type": "object" } }
      }
    },
    "annotations": { "readOnlyHint": true, "openWorldHint": false }
  },
  {
    "name": "automation.explain_run",
    "inputSchema": {
      "$schema": "https://json-schema.org/draft/2020-12/schema",
      "type": "object",
      "additionalProperties": false,
      "required": ["entity_ref"],
      "properties": {
        "entity_ref": { "type": "string", "pattern": "^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$" },
        "run_id": { "type": "string", "format": "uuid" },
        "rule_id": { "type": "string", "format": "uuid" },
        "lookback_minutes": { "type": "integer", "minimum": 1, "maximum": 10080, "default": 60 }
      }
    },
    "outputSchema": {
      "$schema": "https://json-schema.org/draft/2020-12/schema",
      "type": "object",
      "additionalProperties": false,
      "required": ["verdict_code", "summary", "matched_runs", "blocking_factors"],
      "properties": {
        "verdict_code": {
          "type": "string",
          "enum": [
            "EXECUTED_OK", "RULE_PAUSED_OR_CIRCUIT_OPEN", "NO_MATCHING_TRIGGER_EVENT",
            "CONDITION_FALSE_AT_TRIGGER", "CANCELLED_STAGE_EXIT_DURING_DELAY",
            "CONDITION_FALSE_AFTER_DELAY", "BLOCKED_BY_ANTILOOP", "THROTTLED_BY_QUOTA",
            "WAITING_WAKEUP_OR_HITL", "STEP_FAILED_EXTERNAL_OR_BUDGET"
          ]
        },
        "summary": { "type": "string" },
        "matched_runs": { "type": "array", "items": { "type": "object" } },
        "blocking_factors": { "type": "array", "items": { "type": "object" } }
      }
    },
    "annotations": { "readOnlyHint": true, "openWorldHint": false }
  }
]
```
