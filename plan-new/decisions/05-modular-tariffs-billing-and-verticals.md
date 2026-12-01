# Кластер 05: Модульные Тарифы, Per-Seat Лицензии Приложений, Биллинг и Вертикали (ADR-N20 … ADR-N25, ADR-N39)

`plan-new/decisions/05-modular-tariffs-billing-and-verticals.md` · ADR-N20 … ADR-N25, ADR-N39

---

## 0. Карта кластера

| ADR | Суть решения | Клетка и модуль-владелец | Ключевые правила | Закрывает |
|---|---|---|---|---|
| **N20** | `EntitlementSnapshot v2` и единственный реестр мест `access.acc_app_seat_assignments` с `custody_proof` | `central/Entitlements`, `crm/Access` | S02, S07, S08, S11 | CF-11, CF-12 |
| **N21** | Сериализованная выдача и атомарный `transferAppSeat` при 10/10, без обхода для `company_owner` | `central/Entitlements`, `crm/Access` | S01, S04, S05, S06, S09 | CF-11 |
| **N22** | `TariffPriceCalculator` на `brick/math`, построчный `tax_code` (0% ст. 149 НК РФ / 22% НДС / УСН), метод Гамильтона, `quote_jcs_hash` на 15 мин | `central/Billing` | S02, S03, S05, S21 | — |
| **N23** | 14-дневный `grace_over_quota`, затем `read_only_excess` только для избыточных мест, без удаления данных | `crm/Access`, `central/Billing` | S06, S12 | — |
| **N24** | 3-уровневый `app-manifest.v2` и посадочный шов под отдельно разрабатываемую `iFina` (`aifina`, слот `app:accounting` в статусе `reserved_seam`) | `crm/AppPlacements`, `central/Billing`, `modules/verticals/*` | S11, S13, S16, S17, S21 | CF-22 |
| **N25** | Стадийные роботы `Automation` (`causation_depth <= 8`) отдельно от графового `Workflows` (`DagEngine`) | `crm/Automation`, `crm/Workflows` | S03, S04, S05, S06 | — |
| **N39** | Отказ от хрупкой проверки `seat_ordinal <= purchased`; привязка `custody_proof` к `(account_id, slot_key, user_id, assignment_id, pool_epoch)` и адресный перевод только избыточных мест в `read_only_excess` | `central/Entitlements`, `crm/Access` | S02, S08, S11, S12 | CF-11 |

```mermaid
flowchart LR
  subgraph CENTRAL["apps/central · БД flexcrm_control"]
    TF["Tariffler · прайс-бук"]
    CALC["TariffPriceCalculator · brick/math"]
    CMZ["Commerz · checkout и документы"]
    BLM["Billium · подписки, цикл, dunning, AiFinaExportPort N-1"]
    CLM["ControLLM · AI-метеринг"]
    ENT["Entitlements · пулы, гранты, снапшоты v2"]
  end
  subgraph CRM["apps/crm · БД acc_hex"]
    ACC["Access · access.acc_app_seat_assignments + access.acc_seat_pool_caps"]
    MOD["mod.installed_apps"]
    PLC["AppPlacements · federated_shell_mfe + @flexcrm/ui-kit"]
    AUT["Automation · стадийные роботы"]
    WF["Workflows · DagEngine"]
    VRT["modules/verticals · схемы vert_slug"]
  end
  IFN[("Шов под iFina / aifina · внешний post-release трек, mock в Phase 09-10")]
  TF --> CALC --> CMZ --> BLM
  CLM --> BLM
  BLM -->|"изменение подписки"| ENT
  ENT -->|"EntitlementSnapshot v2 · Ed25519 + JCS"| ACC
  ACC <-->|"Wire · reserve, transfer, release"| ENT
  MOD --> PLC
  ACC --> PLC
  PLC -. "FederatedModuleContract + SiblingSsoDelegation" .-> IFN
  BLM -. "AiFinaExportPort pull/acknowledge N-1" .-> IFN
  AUT -->|"WorkflowStarter"| WF
  VRT --> MOD
```

### 0.1. Словарь слотов, фич и состояний

| Объект | Формат / допустимые значения | Примеры |
|---|---|---|
| Слот базового тарифа | `plan:base` | `plan:base` |
| Слоты приложений, аддонов и пакетов | `^(app\|addon\|pack):[a-z][a-z0-9_]{1,47}$` (полный паттерн: `^(plan:base\|(app\|addon\|pack):[a-z][a-z0-9_]{1,47})$`) | `app:construction`, `app:construction_external`, `app:accounting` (`reserved_seam`), `addon:extra_storage`, `pack:ai_tokens_1m` |
| Ключ фичи (`features`) | `^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,31}\.enabled$` (`boolean`) | `workflows.dag.enabled`, `audit.immutable_log.enabled` |
| Ключ лимита (`limits`) | `^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,31}\.(limit\|days)$` (`integer >= 0 \| null`) | `files.storage_gb.limit`, `audit.retention.days`, `automation.rules_per_board.limit` |
| Статус места (`acc_app_seat_assignments.status`) | `active` · `read_only_excess` · `revoked` | — |
| Состояние пула (`acc_seat_pool_caps.pool_state` / `slots.*.state`) | `active` · `grace_over_quota` · `over_quota_enforced` · `suspended_unpaid` | — |
| Состояние биллинга (`billing_state`) | `active` · `trial` · `grace_over_quota` · `past_due_grace` · `suspended_unpaid` | — |
| Режим лицензирования (`licensing_mode`) | `per_seat_subset` · `per_seat_standalone` · `account_flat` · `hybrid_base_plus_seats` · `free` · `included_in_tariff` | — |

Подслот `app:construction:external_seat` запрещён. Используется только плоский `app:construction_external`.

---

## 1. ADR-N20 — `EntitlementSnapshot v2` и единственная tenant-таблица `access.acc_app_seat_assignments` с `custody_proof`

**Статус:** принято. **Связи:** N16 (7 контуров доступа, `access.verify_epoch_fence_v1`), N21, N23, N39, CF-11, CF-12.

### 1.1. Контекст

1. Ранние варианты предлагали три разных таблицы мест (CF-11): `org.mod_vertical_seat_assignments`, `mod.app_seat_assignments` и `access.acc_app_seat_assignments`. Несколько источников правды приводят к расхождению подсчёта, перепродаже мест (oversell) и дублированию RLS-политик.
2. Попытка положить в подписанный снапшот матрицу «пользователь × приложение» (до 5000 пользователей) раздувает снапшот до сотен КиБ, требует переподписи при каждой выдаче места и не помещается в быстрый кэш и заголовки.
3. Контуру `UserAppSeat` (ADR-N16) нужна дешёвая проверка в `Tx0` и эпохальный забор в `Tx1` без синхронного вызова `central` на каждый HTTP-запрос.
4. Лимит, записанный в tenant-БД, должен быть криптографически подтверждён `central`, чтобы скомпрометированная клетка или администратор с прямым SQL-доступом не могли поднять себе квоту.

### 1.2. Решение — канонические инварианты

- Модель **двухплоскостная**:
  - **плоскость A (`central`)** — коммерческая правда: компактный подписанный **Ed25519 + RFC 8785 JCS** `EntitlementSnapshot v2` размером **< 16 KiB**. В нём содержатся только агрегаты пулов (`base_plan` и `slots` для `app:<slug>`, `addon:<slug>`, `pack:<slug>`), булевы флаги `features` и числовые ограничения `limits`;
  - **плоскость B (`crm`, модуль `Access`, `modules/crm/Access`, `FlexCrm\Modules\Access\`)** — пофамильные назначения: **единственная** tenant-таблица `access.acc_app_seat_assignments` и таблица квот пулов `access.acc_seat_pool_caps` с Ed25519 `custody_proof` и счётчиком `pool_epoch`.
- Инсталляции приложений хранятся отдельно в `mod.installed_apps`; пофамильных мест там нет.
- **Запрещены:** дубли `org.mod_vertical_seat_assignments` и `mod.app_seat_assignments`, матрица пользователей внутри `EntitlementSnapshot v2`.

### 1.3. Контракт `EntitlementSnapshot v2`

Контракт описан в `plan-new/examples/contracts/entitlement-snapshot.v2.schema.json` (`additionalProperties: false` на всех уровнях). Поля `user_id`, `users`, `assignments` отсутствуют по построению.

Подпись `signature_ed25519` (base64url длиной 86–88 символов, 64 сырых байта) вычисляется над RFC 8785 JCS-канонизацией JSON-объекта без поля `signature_ed25519`. Дубли ключей JSON отвергаются при парсинге (S02). Монотонность обеспечивается полями `incarnation`, `snapshot_revision`, `policy_epoch`: принимающая сторона отклоняет любой снапшот с `snapshot_revision <= сохранённого` при том же `incarnation`.

```json
{
  "schema_version": 2,
  "account_id": "0192f3a0-7c1e-7b4a-9d10-5c2e8f1a0001",
  "incarnation": 1,
  "snapshot_revision": 311,
  "policy_epoch": 19,
  "issued_at": "2026-12-01T15:00:00Z",
  "expires_at": "2026-12-01T15:15:00Z",
  "stale_until": "2026-12-02T15:00:00Z",
  "billing_state": "grace_over_quota",
  "base_plan": {
    "slot_key": "plan:base",
    "plan_code": "business_pro",
    "purchased_seats": 25,
    "grace_excess_seats": 0,
    "pool_epoch": 12,
    "grace_ends_at": null
  },
  "slots": {
    "app:construction": {
      "licensing_mode": "per_seat_subset",
      "purchased_seats": 10,
      "grace_excess_seats": 0,
      "pool_epoch": 44,
      "state": "active",
      "grace_ends_at": null
    },
    "app:construction_external": {
      "licensing_mode": "per_seat_standalone",
      "purchased_seats": 40,
      "grace_excess_seats": 0,
      "pool_epoch": 7,
      "state": "active",
      "grace_ends_at": null
    },
    "app:accounting": {
      "licensing_mode": "per_seat_subset",
      "purchased_seats": 3,
      "grace_excess_seats": 2,
      "pool_epoch": 9,
      "state": "grace_over_quota",
      "grace_ends_at": "2026-12-15T09:00:00Z"
    },
    "pack:ai_tokens_1m": {
      "licensing_mode": "account_flat",
      "purchased_seats": null,
      "grace_excess_seats": 0,
      "pool_epoch": 1,
      "state": "active",
      "grace_ends_at": null
    }
  },
  "features": {
    "workflows.dag.enabled": true,
    "audit.immutable_log.enabled": true
  },
  "limits": {
    "files.storage_gb.limit": 500,
    "audit.retention.days": 1825,
    "automation.rules_per_board.limit": 50
  },
  "key_id": "ent-2026-11",
  "signature_ed25519": "base64url-86-88-chars-ed25519-signature"
}
```

**Разделение `expires_at` и `stale_until` (S11 fail-closed):**

- До `expires_at` — штатный кэш Redis (`{ent:<accountId>}`), обновление в фоне не требуется.
- Между `expires_at` и `stale_until` — кэш считается устаревшим, запускается асинхронное обновление из `central`, текущие операции продолжаются.
- После `stale_until`, при невалидной подписи или при откате `snapshot_revision` — **мутации запрещены (HTTP 403, fail-closed)**, чтение сохраняется. Ошибки `DomainProblem`: `entitlements.snapshot_stale`, `entitlements.snapshot_signature_invalid`, `entitlements.snapshot_rollback`.

**Бюджет размера (`SnapshotSizeBudget`):** общий JCS-конверт при выпуске не превышает **16 384 Б** (иначе `entitlements.snapshot_too_large` при публикации каталога, целевой запас для ~48 слотов и ~160 фич/лимитов укладывается в ~14,1 KiB).

**DTO в `packages/sdk` (`FlexCrm\Sdk\Entitlements`, Кольцо 1, 0 I/O):**

```php
<?php
declare(strict_types=1);

namespace FlexCrm\Sdk\Entitlements;

enum BillingState: string
{
    case Active = 'active';
    case Trial = 'trial';
    case GraceOverQuota = 'grace_over_quota';
    case PastDueGrace = 'past_due_grace';
    case SuspendedUnpaid = 'suspended_unpaid';
}

enum LicensingMode: string
{
    case PerSeatSubset = 'per_seat_subset';
    case PerSeatStandalone = 'per_seat_standalone';
    case AccountFlat = 'account_flat';
    case HybridBasePlusSeats = 'hybrid_base_plus_seats';
    case Free = 'free';
    case IncludedInTariff = 'included_in_tariff';
}

enum SlotPoolState: string
{
    case Active = 'active';
    case GraceOverQuota = 'grace_over_quota';
    case OverQuotaEnforced = 'over_quota_enforced';
    case SuspendedUnpaid = 'suspended_unpaid';
}

final readonly class BasePlanPool
{
    public function __construct(
        public string $planCode,
        public int $purchasedSeats,
        public int $graceExcessSeats,
        public int $poolEpoch,
        public ?\DateTimeImmutable $graceEndsAt = null,
    ) {}
}

final readonly class SlotPool
{
    public function __construct(
        public SlotKey $slotKey,
        public LicensingMode $licensingMode,
        public ?int $purchasedSeats,
        public int $graceExcessSeats,
        public int $poolEpoch,
        public SlotPoolState $state,
        public ?\DateTimeImmutable $graceEndsAt = null,
    ) {}
}

final readonly class EntitlementSnapshot
{
    /**
     * @param array<string, SlotPool>  $slots
     * @param array<string, bool>      $features
     * @param array<string, ?int>      $limits
     */
    public function __construct(
        public int $schemaVersion,
        public string $accountId,
        public int $incarnation,
        public int $snapshotRevision,
        public int $policyEpoch,
        public \DateTimeImmutable $issuedAt,
        public \DateTimeImmutable $expiresAt,
        public \DateTimeImmutable $staleUntil,
        public BillingState $billingState,
        public BasePlanPool $basePlan,
        public array $slots,
        public array $features,
        public array $limits,
        public string $keyId,
        public string $signatureEd25519,
        public string $canonicalUnsignedJcs,
    ) {}
}
```

**Ролевые интерфейсы модуля `Access` (без суффиксов `*Port`/`*Interface`):**

| Интерфейс | Где объявлен | Реализация |
|---|---|---|
| `EntitlementSnapshotVerifier` | `modules/crm/Access/src/Domain/Contracts/` | `SodiumEntitlementSnapshotVerifier` (`sodium_crypto_sign_verify_detached`, ротация ключей по `key_id`) |
| `TariffGate` (контур `AccountTariff`) | `packages/sdk` (контракт) / `modules/crm/Access/src/Infrastructure/` | `SnapshotTariffGate` (Redis `{ent:<accountId>}`, проверка Ed25519 при промахе кэша) |
| `AppSeatRepository` | `modules/crm/Access/src/Domain/Contracts/` | `PgAppSeatRepository` |
| `SeatCustody` (клиент к `central`) | `modules/crm/Access/src/Application/Contracts/` | `WireSeatCustody` |

### 1.4. Формат `custody_proof`

В таблице `access.acc_app_seat_assignments` поле `custody_proof` имеет тип `bytea NOT NULL CHECK (octet_length(custody_proof) = 64)` — это сырая 64-байтная подпись **Ed25519** (подписанная ключом `signing_kid` в `central`), вычисленная над каноническим JCS-документом привязки места:

```json
{
  "account_id": "0192f3a0-7c1e-7b4a-9d10-5c2e8f1a0001",
  "assignment_id": "0192f3b5-11c0-7a80-b122-9100aa110022",
  "pool_epoch": 44,
  "slot_key": "app:construction",
  "user_id": "0192f3a1-4400-7001-8000-000000000007"
}
```

Все 5 компонентов (`account_id`, `slot_key`, `user_id`, `assignment_id` = `id` строки, `pool_epoch`) хранятся в явных типизированных колонках `acc_app_seat_assignments`. Хранение 64-байтной подписи отдельно от реляционных полей исключает проблему нормализации JSONB и позволяет верифицировать строку в `Tx0` и в фоновом аудите `CustodyProofAuditJob` за один вызов `sodium_crypto_sign_verify_detached`.

### 1.5. Схемы БД и эталонная миграция RLS

**Tenant (`acc_<hex>`, схема `access`, владелец `crm/Access`, роль-владелец `crm_core_owner`)** — соответствует эталонной миграции `plan-new/examples/migrations/2026_08_01_000002_create_access_app_seat_assignments_and_rls.php` (`FlexTenantMigration`):

```sql
CREATE TABLE access.acc_seat_pool_caps (
    account_id         uuid NOT NULL,
    slot_key           text COLLATE "C" NOT NULL
        CONSTRAINT ck_seat_pool_slot_key CHECK (slot_key ~ '^(plan:base|(app|addon|pack):[a-z][a-z0-9_]{1,47})$'),
    licensing_mode     text COLLATE "C" NOT NULL
        CONSTRAINT ck_seat_pool_mode CHECK (licensing_mode IN ('per_seat_subset', 'per_seat_standalone', 'account_flat', 'hybrid_base_plus_seats', 'free', 'included_in_tariff')),
    purchased_seats    integer NOT NULL CHECK (purchased_seats >= 0),
    grace_excess_seats integer NOT NULL DEFAULT 0 CHECK (grace_excess_seats >= 0),
    assigned_seats     integer NOT NULL DEFAULT 0 CHECK (assigned_seats >= 0),
    pool_state         text COLLATE "C" NOT NULL DEFAULT 'active'
        CONSTRAINT ck_seat_pool_state CHECK (pool_state IN ('active', 'grace_over_quota', 'over_quota_enforced', 'suspended_unpaid')),
    grace_ends_at      timestamptz NULL,
    pool_epoch         bigint NOT NULL DEFAULT 1 CHECK (pool_epoch >= 1),
    policy_epoch       bigint NOT NULL CHECK (policy_epoch >= 1),
    snapshot_revision  bigint NOT NULL CHECK (snapshot_revision >= 1),
    updated_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, slot_key),
    CONSTRAINT ck_pool_capacity CHECK (assigned_seats <= purchased_seats + grace_excess_seats)
);

CREATE TABLE access.acc_app_seat_assignments (
    id               uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id       uuid NOT NULL,
    user_id          uuid NOT NULL,
    slot_key         text COLLATE "C" NOT NULL,
    allocation_id    uuid NOT NULL UNIQUE,
    seat_ordinal     integer NOT NULL CHECK (seat_ordinal >= 1),
    is_pinned        boolean NOT NULL DEFAULT false,
    status           text COLLATE "C" NOT NULL DEFAULT 'active'
        CONSTRAINT ck_app_seat_status CHECK (status IN ('active', 'read_only_excess', 'revoked')),
    pool_epoch       bigint NOT NULL CHECK (pool_epoch >= 1),
    signing_kid      text COLLATE "C" NOT NULL,
    custody_proof    bytea NOT NULL CHECK (octet_length(custody_proof) = 64),
    assigned_by      uuid NOT NULL,
    assigned_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    revoked_at       timestamptz NULL,
    FOREIGN KEY (account_id, slot_key) REFERENCES access.acc_seat_pool_caps (account_id, slot_key) ON DELETE RESTRICT
);

CREATE UNIQUE INDEX uq_acc_active_user_slot
    ON access.acc_app_seat_assignments (account_id, user_id, slot_key)
    WHERE status IN ('active', 'read_only_excess');

CREATE INDEX idx_app_seats_grace_rank
    ON access.acc_app_seat_assignments (account_id, slot_key, is_pinned DESC, seat_ordinal ASC, id ASC)
    WHERE status IN ('active', 'read_only_excess');
```

**RLS (4 покоммандовые политики `InitPlan` через `$rls->gucUuidExpr('flexcrm.account_id')` + `ENABLE/FORCE ROW LEVEL SECURITY` + служебная политика для `crm_core_maintenance`):**

```sql
ALTER TABLE access.acc_seat_pool_caps ENABLE ROW LEVEL SECURITY;
ALTER TABLE access.acc_seat_pool_caps FORCE  ROW LEVEL SECURITY;
REVOKE ALL ON TABLE access.acc_seat_pool_caps FROM PUBLIC;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE access.acc_seat_pool_caps TO crm_core_runtime, crm_core_worker;
GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE access.acc_seat_pool_caps TO crm_core_maintenance;

CREATE POLICY acc_seat_pool_caps_select_rls ON access.acc_seat_pool_caps
    FOR SELECT USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY acc_seat_pool_caps_insert_rls ON access.acc_seat_pool_caps
    FOR INSERT WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY acc_seat_pool_caps_update_rls ON access.acc_seat_pool_caps
    FOR UPDATE USING      (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid))
               WITH CHECK (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY acc_seat_pool_caps_delete_rls ON access.acc_seat_pool_caps
    FOR DELETE USING (account_id = (SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid));
CREATE POLICY acc_seat_pool_caps_maint_rls ON access.acc_seat_pool_caps
    AS PERMISSIVE FOR ALL TO crm_core_maintenance USING (true) WITH CHECK (true);
-- Аналогичный набор политик (acc_app_seat_assignments_{select,insert,update,delete,maint}_rls) наложен на access.acc_app_seat_assignments.
```

Репозитории `Access` никогда не выполняют физический `DELETE` из `acc_app_seat_assignments`: отзыв места всегда переводит строку в `status = 'revoked'` с заполнением `revoked_at`, сохраняя историю назначений.

**Control Plane (`flexcrm_control`, схема `entitlements`):**

```sql
CREATE TABLE entitlements.ent_snapshots (
    account_id        uuid        NOT NULL,
    incarnation       integer     NOT NULL CHECK (incarnation >= 1),
    snapshot_revision bigint      NOT NULL CHECK (snapshot_revision >= 1),
    policy_epoch      bigint      NOT NULL CHECK (policy_epoch >= 1),
    payload_jcs       bytea       NOT NULL CHECK (octet_length(payload_jcs) < 16384),
    signature_ed25519 bytea       NOT NULL CHECK (octet_length(signature_ed25519) = 64),
    key_id            text        NOT NULL,
    issued_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at        timestamptz NOT NULL,
    stale_until       timestamptz NOT NULL,
    PRIMARY KEY (account_id, incarnation, snapshot_revision)
);

CREATE TABLE entitlements.ent_seat_pools (
    account_id      uuid    NOT NULL,
    slot_key        text    NOT NULL,
    licensing_mode  text    NOT NULL,
    purchased_seats integer NOT NULL CHECK (purchased_seats >= 0),
    used_seats      integer NOT NULL DEFAULT 0 CHECK (used_seats >= 0), -- может превышать purchased_seats в grace/over_quota
    pool_epoch      bigint  NOT NULL DEFAULT 1 CHECK (pool_epoch >= 1),
    next_ordinal    integer NOT NULL DEFAULT 1 CHECK (next_ordinal >= 1),
    PRIMARY KEY (account_id, slot_key)
);
```

```mermaid
erDiagram
  ACC_SEAT_POOL_CAPS ||--o{ ACC_APP_SEAT_ASSIGNMENTS : "лимит и pool_epoch"
  ENT_SEAT_POOLS ||--o{ ENT_SEAT_GRANTS : "аллокации"
  ENT_SNAPSHOTS ||--|{ ACC_SEAT_POOL_CAPS : "синхронизация квот"
  ENT_SEAT_GRANTS ||--o| ACC_APP_SEAT_ASSIGNMENTS : "64B Ed25519 custody_proof"
  ACC_SEAT_POOL_CAPS {
    uuid account_id PK
    text slot_key PK
    int purchased_seats
    int grace_excess_seats
    int assigned_seats
    text pool_state
    bigint pool_epoch
    bigint snapshot_revision
  }
  ACC_APP_SEAT_ASSIGNMENTS {
    uuid id PK
    uuid user_id
    text slot_key
    uuid allocation_id UK
    int seat_ordinal
    bool is_pinned
    text status
    bigint pool_epoch
    bytea custody_proof
  }
  ENT_SEAT_POOLS {
    uuid account_id PK
    text slot_key PK
    int purchased_seats
    int used_seats
    bigint pool_epoch
  }
  ENT_SEAT_GRANTS {
    uuid allocation_id PK
    uuid assignment_id
    uuid operation_id UK
    text state
    int seat_ordinal
    bigint pool_epoch
  }
  ENT_SNAPSHOTS {
    uuid account_id PK
    int incarnation PK
    bigint snapshot_revision PK
    bytea payload_jcs
  }
```

### 1.6. Эпохальный забор

- Любое изменение состава или статуса мест в слоте (выдача, перенос, перевод в `read_only_excess`, отзыв) в той же `Tx1` инкрементирует `pool_epoch = pool_epoch + 1` в `access.acc_seat_pool_caps` и записывает актуальный `pool_epoch` в строку назначения.
- `AzGuard` в `Tx0` кэширует решение контура `UserAppSeat` с ключом `(slot_key, pool_epoch)`.
- В `Tx1` вызывается `access.verify_epoch_fence_v1(...)` с эпохой из `Tx0`. При расхождении — откат и `access.epoch_fence_stale` (`retryable: true`).

### 1.7. Отвергнутые альтернативы

| Альтернатива | Причина отказа |
|---|---|
| Матрица «пользователь × приложение» в снапшоте | Размер `O(N)` (5000 польз. → сотни КиБ), переподпись на каждую выдачу |
| `org.mod_vertical_seat_assignments` для каждой вертикали | Отдельная таблица на вертикаль, импорт `Core -> Vertical` (CF-11) |
| `mod.app_seat_assignments` | Смешивает факт инсталляции модуля и пофамильные лицензии (CF-11) |
| JWT RS256 вместо Ed25519 + JCS | Нет детерминированной канонизации (S02), больший размер подписи, медленнее верификация |
| Синхронная проверка в `central` на каждый запрос | +1 RTT, `central` становится точкой отказа для всех клеток |
| Лимиты только в tenant-БД без подписи | Подделка лимита при SQL-компрометации, потеря коммерческой правды |
| `custody_proof` в `jsonb` | Нормализация чисел и порядка ключей ломает проверку подписи |

### 1.8. Критерии приёмки

- [ ] `SingleSeatRegistryTest`: сырой SQL-коллектор (S14) находит ровно одну таблицу `*seat_assignments` — `access.acc_app_seat_assignments`; 0 упоминаний `org.mod_vertical_seat_assignments` и `mod.app_seat_assignments`.
- [ ] `SnapshotSizeBudgetTest`: фикстура максимального каталога после JCS `< 16 384` байт; превышение бюджета при выпуске → `entitlements.snapshot_too_large`.
- [ ] `EntitlementSnapshotV2SchemaTest`: проверка по `entitlement-snapshot.v2.schema.json` (`additionalProperties: false`, обязательные `slots`, `stale_until`, `grace_excess_seats`, `pool_epoch`); ключи `user_id`, `users`, `assignments` отвергаются.
- [ ] `SnapshotTamperTest`: изменение одного байта → `entitlements.snapshot_signature_invalid`; откат `snapshot_revision` → `entitlements.snapshot_rollback`; дубль ключа в JSON → отказ на парсинге (S02).
- [ ] `JcsRfc8785VectorsTest`: контрольные векторы RFC 8785 проходят байт в байт.
- [ ] `AppSeatRlsTest`: 4 покоммандовые `InitPlan`-политики + `_maint_rls`, `ENABLE + FORCE ROW LEVEL SECURITY`, в `EXPLAIN` виден `InitPlan`; без GUC `flexcrm.account_id` возвращается 0 строк.
- [ ] `CustodyProofLengthAndVerifyTest`: проверка `octet_length(custody_proof) = 64` и верификация Ed25519 по кортежу `(account_id, slot_key, user_id, assignment_id, pool_epoch)`.
- [ ] `EpochFenceTest`: устаревший `pool_epoch` → `access.epoch_fence_stale`, повтор успешен.
- [ ] `SnapshotStaleFailClosedTest`: до `expires_at` — штатная работа; после `stale_until` мутации получают 403 `entitlements.snapshot_stale`, чтение работает (S11).

---

## 2. ADR-N21 — Сериализованная выдача и атомарный `transferAppSeat` при 10/10 без обхода для `company_owner`

**Статус:** принято. **Связи:** N16, N18 (защита последнего владельца, anti-lockout), N20, N31 (`ConfirmationGate`), N39, S01, S04, S05, S06, S09.

### 2.1. Контекст

1. **Гонка на 9/10.** Два администратора одновременно выдают последнее место; без сериализации пул переполняется до 11/10.
2. **Перекрёстные блокировки.** Выдача приложения требует активного `plan:base` у пользователя; разный порядок блокировки слотов порождает взаимоблокировки (deadlock).
3. **Перенос «снять, потом выдать» при 10/10.** Между снятием с сотрудника A и выдачей сотруднику B свободное место может перехватить третья операция.
4. **Обход для владельца.** Хардкод `'company_owner'` и `'company_admin'` нарушает 7-контурную модель доступа и искажает биллинг.
5. **Неопределённые исходы.** Вызов `central` по Wire может оборваться по таймауту уже после `COMMIT` в `flexcrm_control` (S05, S06).

### 2.2. Решение — канонические инварианты

- Выдача **сериализуется в Control Plane** блокировкой `ORDER BY (slot_key <> 'plan:base'), slot_key FOR UPDATE` и PG 19 `INSERT ... ON CONFLICT DO SELECT FOR UPDATE RETURNING`.
- Перенос `transferAppSeat` при заполнении 10/10 **атомарен**: `used_seats` остаётся `10`, третьему участнику место не отдаётся.
- Oversell невозможен ни при каком уровне конкуренции.
- **Обхода для `company_owner` нет:** владелец получает доступ к приложению только через запись в `access.acc_app_seat_assignments`.

### 2.3. Порядок блокировок и ограждение повторов в `central`

**Глобальный порядок:** сначала `plan:base`, затем остальные слоты в лексикографическом порядке. Выражение `(slot_key <> 'plan:base')` даёт `false` только для `plan:base`, а `false` сортируется перед `true`.

```sql
-- Wire-приёмник: POST /internal/v1/entitlements/seat-pools/reserve-seat
BEGIN;
SET LOCAL lock_timeout = '100ms';            -- неблокирующий режим (S01) в пределах бюджета приёмника >= 151 мс

-- 1. Блокировка пулов в глобальном порядке
SELECT slot_key, purchased_seats, used_seats, pool_epoch
FROM entitlements.ent_seat_pools
WHERE account_id = $1 AND slot_key = ANY($2::text[])   -- {'plan:base', 'app:construction'}
ORDER BY (slot_key <> 'plan:base'), slot_key
FOR UPDATE;

-- 2. Ограждение повторов по FlexCrm-Operation-Id (PG 19)
INSERT INTO entitlements.ent_seat_grants
       (allocation_id, account_id, slot_key, user_id, assignment_id, operation_id, request_hash, state, reserved_until)
VALUES (uuidv7(), $1, $3, $4, $5, $6, $7, 'reserved', clock_timestamp() + interval '15 minutes')
ON CONFLICT (operation_id) DO SELECT FOR UPDATE
RETURNING allocation_id, assignment_id, request_hash, state, seat_ordinal, pool_epoch, (xmax = 0) AS inserted;
-- inserted = false и request_hash совпал -> повтор: вернуть сохранённый грант с FlexCrm-Replayed: true
-- inserted = false и request_hash другой -> ROLLBACK + entitlements.idempotency_conflict

-- 3. Инвариант: место приложения выдаётся только при живом plan:base у того же пользователя
--    (проверка в ent_seat_grants; иначе entitlements.base_seat_required)

-- 4. Условный инкремент: oversell невозможен на уровне SQL
UPDATE entitlements.ent_seat_pools
SET used_seats = used_seats + 1,
    pool_epoch = pool_epoch + 1,
    next_ordinal = next_ordinal + 1
WHERE account_id = $1 AND slot_key = $3 AND used_seats < purchased_seats
RETURNING next_ordinal - 1 AS seat_ordinal, pool_epoch;
-- 0 строк -> ROLLBACK + entitlements.seat_pool_exhausted

UPDATE entitlements.ent_seat_grants
SET seat_ordinal = $8, pool_epoch = $9
WHERE allocation_id = $10;
COMMIT;
-- Вне транзакции: подпись Ed25519 custody_proof над JCS(account_id, slot_key, user_id, assignment_id, pool_epoch)
```

```sql
CREATE TABLE entitlements.ent_seat_grants (
    allocation_id  uuid        PRIMARY KEY,
    account_id     uuid        NOT NULL,
    slot_key       text        NOT NULL,
    user_id        uuid        NOT NULL,
    assignment_id  uuid        NOT NULL,
    operation_id   uuid        NOT NULL UNIQUE,
    request_hash   bytea       NOT NULL,
    state          text        NOT NULL CHECK (state IN ('reserved', 'confirmed', 'released', 'uncertain')),
    seat_ordinal   integer,
    pool_epoch     bigint,
    reserved_until timestamptz,
    FOREIGN KEY (account_id, slot_key) REFERENCES entitlements.ent_seat_pools (account_id, slot_key)
);

CREATE UNIQUE INDEX ent_seat_grants_live_uq
    ON entitlements.ent_seat_grants (account_id, slot_key, user_id)
    WHERE state IN ('reserved', 'confirmed', 'uncertain');
```

**Атомарный перенос** (`POST /internal/v1/entitlements/seat-pools/transfer-seat`, одна транзакция):

1. Заблокировать пулы в глобальном порядке `ORDER BY (slot_key <> 'plan:base'), slot_key FOR UPDATE`.
2. Выполнить ограждение повторов по `operation_id`.
3. `SELECT ... FOR UPDATE` грантов пользователя A по переносимым слотам.
4. Проверить, что у пользователя B нет живых грантов в этих слотах (иначе `entitlements.seat_already_assigned`) и есть `plan:base` (либо базовое место переносится в том же вызове).
5. Увеличить `pool_epoch = pool_epoch + 1` в `ent_seat_pools` при сохранении `used_seats` неизменным.
6. **Сначала** перевести грант A в `released`, **затем** вставить грант B с **тем же `seat_ordinal`**, новым `assignment_id` и новым `pool_epoch` (частичный уникальный индекс проверяется построчно).
7. После `COMMIT` `central` подписывает новый 64-байтный `custody_proof` для `(account_id, slot_key, to_user_id, new_assignment_id, new_pool_epoch)`.

Окна, в котором место свободно, нет: конкурирующий запрос ждёт на блокировке строки пула и получает отказ `entitlements.seat_pool_exhausted`.

### 2.4. Конвейер на стороне tenant (S04 + S05)

Поскольку таблица `access.acc_app_seat_assignments` требует `custody_proof bytea NOT NULL CHECK (octet_length(custody_proof) = 64)` и допустимые статусы `('active', 'read_only_excess', 'revoked')`, предварительное намерение (S05) фиксируется до внешнего Wire-вызова в журнале намерений/outbox (`access.acc_seat_allocation_intents` + `outbox`), без вставки неподписанной строки в `acc_app_seat_assignments`:

| Шаг | Где | Что делает |
|---|---|---|
| `Tx0` | вне БД | `AzGuard`: право `access.app_seats.manage`, проверка последнего владельца (ADR-N18), проверка актуальности снапшота (`stale_until`) |
| `Tx1a` | `acc_<hex>` | Запись намерения `operation_id`, `new_assignment_id` (UUIDv7), `from_user_id`, `to_user_id`, `slot_keys` в `acc_seat_allocation_intents` + outbox |
| `Tx0` | вне БД | Wire `transfer-seat` в `central` с `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms` (S03) → получение `allocation_id`, `seat_ordinal`, `pool_epoch`, `signing_kid`, 64-байтного `custody_proof` |
| `Tx1b` | `acc_<hex>` | **Одна транзакция:** проверка `custody_proof` и `pool_epoch`; строка A → `status = 'revoked'`, `revoked_at = clock_timestamp()`; вставка строки B (`id = new_assignment_id`, `status = 'active'`, `custody_proof`, `pool_epoch`, `seat_ordinal` от A); обновление `pool_epoch` в `acc_seat_pool_caps`; intent → `applied`; outbox `access.app_seat.transferred.v1` |
| Сверка | воркер | `SeatCustodyReconciler` (outbox-воркер с fencing-токеном, S06) повторяет вызов с тем же `operation_id`, пока намерение не перейдёт в `applied` или `rejected` |

Обратная сверка в `central`: гранты в `reserved` с истёкшим `reserved_until` опрашиваются через `POST /internal/v1/access/app-seats/get-by-operation`. Если в tenant назначение `active` — грант переводится в `confirmed`. Если `rejected` — в `released` и `used_seats - 1`. Если tenant недоступен — грант переходит в `uncertain` и удерживается (S06).

```mermaid
sequenceDiagram
  autonumber
  actor Admin as Администратор
  participant CRM as crm · TransferAppSeatAction
  participant TDB as acc_hex · access
  participant CP as central · Entitlements
  participant CDB as flexcrm_control · entitlements
  participant REC as SeatCustodyReconciler
  Admin->>CRM: transfer A на B, слот app:construction, пул 10 из 10
  CRM->>CRM: Tx0 · AzGuard, проверка последнего владельца, снапшот
  CRM->>TDB: Tx1a · intent operation_id и new_assignment_id в outbox
  CRM->>CP: Wire transfer-seat · FlexCrm-Operation-Id
  CP->>CDB: lock пулов ORDER BY plan base первым · FOR UPDATE
  CP->>CDB: INSERT ON CONFLICT DO SELECT FOR UPDATE · fence
  CP->>CDB: грант A released, грант B reserved с тем же seat_ordinal, pool_epoch плюс 1
  CP-->>CRM: signing_kid и 64B Ed25519 custody_proof
  CRM->>TDB: Tx1b · A revoked, вставка B active с custody_proof, pool_epoch плюс 1
  alt таймаут или обрыв
    REC->>CP: повтор с тем же operation_id
    CP-->>REC: FlexCrm-Replayed true · тот же грант и custody_proof
    REC->>TDB: Tx1b · финализация
  end
  TDB-->>CP: outbox app_seat.transferred.v1 · грант confirmed
```

### 2.5. Сценарии и контракты

```php
<?php
declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexCrm\Sdk\Operations\{Operation, ExposeRest, ExposeWire, ExposeMcp, OperationContext};

#[Operation(key: 'access.app_seats.transfer', mutates: true)]
#[ExposeRest(method: 'POST', path: '/api/v1/access/app-seats/transfer')]
#[ExposeWire(path: '/internal/v1/access/app-seats/transfer')]
#[ExposeMcp(name: 'access_transfer_app_seat', confirmation: true)] // ConfirmationGate, ADR-N31
final readonly class TransferAppSeatAction
{
    public function __construct(
        private AppSeatRepository $seats,
        private SeatCustody $custody,
        private OwnerLockoutGuard $lockout,
    ) {}

    #[\NoDiscard]
    public function execute(TransferAppSeatInput $in, OperationContext $ctx): TransferAppSeatOutput
    {
        // Конвейер Tx0 -> Tx1a -> Tx0 (Wire) -> Tx1b
    }
}

final readonly class TransferAppSeatInput
{
    /** @param non-empty-list<SlotKey> $slotKeys */
    public function __construct(
        public string $fromUserId,
        public string $toUserId,
        public array $slotKeys,
    ) {}
}

final readonly class TransferAppSeatOutput
{
    /** @param list<AppSeatView> $seats */
    public function __construct(public array $seats, public bool $replayed, public int $poolEpoch) {}
}
```

Остальные сценарии модуля `Access`: `AssignAppSeatAction`, `RevokeAppSeatAction`, `PinAppSeatAction`, `ListAppSeatsQuery`, `GetAppSeatByOperationQuery`.

| Канал | Имя |
|---|---|
| Wire в `central` | `POST /internal/v1/entitlements/seat-pools/reserve-seat` · `…/transfer-seat` · `…/release-seat` · `…/confirm-seat` |
| Wire в `crm` | `POST /internal/v1/access/app-seats/assign` · `…/transfer` · `…/revoke` · `…/get-by-operation` |
| MCP | `access_assign_app_seat`, `access_transfer_app_seat`, `access_revoke_app_seat`, `access_list_app_seats` |

**Ошибки (`DomainProblem`, `urn:flexcrm:error:<domain>:<reason>`):**

| `errorCode` | HTTP | `retryable` | `context` |
|---|---|---|---|
| `entitlements.seat_pool_exhausted` | 409 | false | `slot_key`, `purchased_seats`, `used_seats` |
| `entitlements.seat_pool_contended` | 409 | true | `slot_key` (сработал `lock_timeout`) |
| `entitlements.base_seat_required` | 409 | false | `user_ref` |
| `entitlements.seat_already_assigned` | 409 | false | `slot_key` |
| `entitlements.idempotency_conflict` | 422 | false | — |
| `access.last_owner_lockout` | 409 | false | — |
| `access.epoch_fence_stale` | 409 | true | — |

### 2.6. Владелец без обхода

- Контур `UserAppSeat` **не знает ролей**: владелец получает доступ к приложению только через активное место в `access.acc_app_seat_assignments`.
- `tools/bin/naming-lint` и правило PHPStan запрещают литералы `'company_owner'` и `'company_admin'` в путях доступа.
- Защита от потери последнего владельца (ADR-N18): в аккаунте всегда остаётся минимум один пользователь с ролью владельца и активным `plan:base` (`is_pinned = true`). Перенос или отзыв его базового места отклоняется под блокировкой `FOR UPDATE` строк владельцев, пока не появится другой закреплённый владелец.
- Перенос **места приложения** (не `plan:base`) от владельца при 10/10 разрешён: владелец теряет доступ к этому приложению.

### 2.7. Отвергнутые альтернативы

| Альтернатива | Причина отказа |
|---|---|
| Оптимистичный счётчик с ретраями | Голодание (starvation) при конкуренции, oversell при отставании реплики |
| `SERIALIZABLE` на весь поток | Шторм ретраев; смешение с внешним I/O нарушает S04 |
| Сессионные `pg_advisory_lock` | Запрещены (S09), не совместимы с PgBouncer в режиме `transaction` |
| `FOR UPDATE` без глобального порядка | Взаимоблокировки на смешанных наборах слотов |
| `FOR UPDATE SKIP LOCKED` на пулах | Ложный «пул исчерпан» при обычной конкуренции |
| Перенос как `revoke` + `assign` | Окно для перехвата места при 10/10, потеря атомарности |
| Обход для `company_owner` | Ломает биллинг и 7-контурную модель доступа |
| Подсчёт квот только в tenant-БД | Отсутствие коммерческой правды и риск подделки лимита |

### 2.8. Критерии приёмки

- [ ] `SeatPoolOversellConcurrencyTest`: пул 10, занято 9, 200 параллельных выдач разным пользователям → ровно 1 успех, 199 `entitlements.seat_pool_exhausted`, `used_seats = 10`.
- [ ] `SeatLockOrderingDeadlockTest`: 500 смешанных выдач и переносов по 3 слотам в случайном порядке → прирост `pg_stat_database.deadlocks = 0`.
- [ ] `TransferAtFullPoolTest`: 10/10, перенос A → B параллельно с 50 выдачами другим → перенос успешен, все 50 исчерпаны, наблюдатель не видит ни `used_seats != 10`, ни > 10 `active` в tenant.
- [ ] `TransferBumpsPoolEpochAndCustodyTest`: у B новый `custody_proof` с инкрементированным `pool_epoch`, тот же `seat_ordinal`, что был у A.
- [ ] `ReplayFenceTest`: повторный `operation_id` → тот же грант и `FlexCrm-Replayed: true`; тот же `operation_id` с другим телом → `entitlements.idempotency_conflict`.
- [ ] `CompanyOwnerNoBypassTest`: владелец без места `app:construction` получает 403; статический скан находит 0 литералов `'company_owner'` и `'company_admin'` в путях доступа.
- [ ] `LastOwnerLockoutConcurrencyTest`: два владельца одновременно переносят базовые места друг друга → минимум один владелец сохраняет активный `plan:base`.
- [ ] `CustodyUncertainOutcomeTest`: обрыв Wire после `COMMIT` в `central` → `SeatCustodyReconciler` сходится без потери мест; грант в итоге `confirmed` либо `released`.
- [ ] `SignedErrorResponsesTest`: все 4xx и 5xx от `seat-pools/*` подписаны HMAC.
- [ ] Бенчмарк (S18): p99 `reserve-seat` ≤ 150 мс при 200 RPS на аккаунт, зафиксирован в квитанции gate.

---

## 3. ADR-N22 — `TariffPriceCalculator` на `brick/math`, построчный `tax_code`, распределение по Гамильтону, `quote_jcs_hash` на 15 минут

**Статус:** принято. **Связи:** N20 (перевыпуск снапшота после оплаты), N23 (кредиты при даунгрейде), N33 (финансовый барьер `ControLLM`), S02, S03, S05, S21.

### 3.1. Контекст

1. Вычисления с плавающей точкой (`float`) и построчное округление дают расхождение «сумма строк ≠ итог счёта» на 1–2 копейки, что недопустимо для УПД и счёта-фактуры.
2. Покупка модулей и аддонов в середине месяца требует co-terming к единой дате цикла, чтобы аккаунт не дробил счета.
3. Позиции прайс-бука имеют разный налоговый режим: лицензии реестрового ПО освобождаются от НДС по ст. 149 НК РФ (`0%`), тогда как сервисы, внедрение или услуги продавца облагаются ставкой `22%` НДС либо режимом УСН продавца. Поэтому налоговая ставка (`tax_code`) должна рассчитываться построчно.
4. Между показом корзины и оплатой цена может измениться: клиент подтверждает точную зафиксированную котировку через `quote_jcs_hash`, а не передаёт сумму с клиента.

### 3.2. Решение — канонические инварианты

- **`TariffPriceCalculator` на `brick/math`**: точные дроби `BigRational`, затем перевод в целые минорные единицы (`bigint *_minor`). **0 `float`**.
- **Co-terming** всех подписок, модулей и аддонов аккаунта к единому якорю расчётного цикла; **прорация посекундная**.
- **Построчный `tax_code`**:
  - `0%` (ст. 149 НК РФ, `vat_0_art149_nk`) для лицензий реестрового ПО;
  - `22%` (`vat_22`, `vat_rate_bp = 2200`) или ставка УСН продавца (`usn_exempt` / `usn_5` / `usn_7` по версионированному расписанию) для сервисов и нелицензионных позиций.
- **Распределение копеек по Гамильтону** (метод наибольших остатков) применяется к нетто строк и отдельно внутри каждой налоговой группы по `tax_code` для налога строк.
- **15-минутный `quote_jcs_hash`** (`qh1:` + SHA-256 от RFC 8785 JCS документа котировки).
- Связка в `modules/central/Billing`: **`Tariffler` + `Commerz` + `Billium` + `ControLLM`**.

### 3.3. Роли компонентов связки

| Компонент (`.private-vendor/*`) | Роль | Ролевой интерфейс в `modules/central/Billing/src/Domain/Contracts/` | Адаптер |
|---|---|---|---|
| **Tariffler** | Версионированный прайс-бук: SKU ↔ слоты `plan/app/addon/pack`, `tax_code`, цены в минорных единицах | `PriceBook` | `TarifflerPriceBook` |
| **Commerz** | Checkout, заказ, закрывающие документы (счёт, УПД, корректировка) | `CheckoutGateway` | `CommerzCheckoutGateway` |
| **Billium** | Подписки, якорь цикла, продления, платежи, dunning, источник событий для перевыпуска снапшота; хост N−1 `AiFinaExportPort` | `SubscriptionLedger` | `BilliumSubscriptionLedger` |
| **ControLLM** | Учёт расхода AI (`ai_metering`), пакеты `pack:ai_tokens_*`, перерасход в конце периода | `UsageMeter` | `ControLlmUsageMeter` |

По правилу S21 ни одна вендорная миграция `Tariffler`, `Commerz`, `Billium` или `ControLLM` не загружается (`loadMigrationsFrom()` запрещён). Все таблицы схемы `billing.*` создаются исключительно миграциями FlexCRM; вендорные FQCN (`.private-vendor/*`) не переименовываются.

### 3.4. Алгоритм расчёта

**Посекундная прорация к якорю цикла.** Моменты `t_eff`, `t_start`, `t_end` заданы в UTC с точностью до секунды:

$$\text{net}^{exact}_i = \text{unit\_price\_minor}_i \cdot \text{qty}_i \cdot \frac{t_{end} - t_{eff}}{t_{end} - t_{start}} \in \mathbb{Q}$$

**Распределение по Гамильтону (`HamiltonApportioner`):**

1. Для группы точных долей $q_i \in \mathbb{Q}$ вычисляется итог $T = \operatorname{round}_{HALF\_UP}(\sum q_i)$.
2. $f_i = \lfloor q_i \rfloor$, остаток $R = T - \sum f_i$, где $0 \le R \le n$.
3. Индексы сортируются по убыванию дробной части $\{q_i\}$, при равенстве — по возрастанию `line_no`. Первые $R$ строк получают +1 минорную единицу.
4. Гарантии: $\sum \text{line}_i = T$ и $|\text{line}_i - q_i| < 1$.

**Построчный `tax_code` и НДС.** Для каждой строки `PriceBook` возвращает `tax_code` (например, `vat_0_art149_nk` → `0 bp` для лицензий реестрового ПО; `vat_22` → `2200 bp` для сервисов; режимы УСН продавца определяются в `TaxSchedule` по дате расчёта и профилю продавца). Группировка по `(tax_code, vat_rate_bp)` гарантирует, что сумма налога по строкам одной ставки точно равна налогу от суммы нетто этой группы: $\text{vat}^{exact}_i = \text{net}_i \cdot \text{rate\_bp}_i / 10000$. В режиме `inclusive` нетто выделяется как $\text{net}^{exact} = \text{gross} \cdot 10000 / (10000 + \text{rate\_bp})$.

**Кредиты при даунгрейде** оформляются отдельным корректировочным документом со своей прорацией и отдельным применением Гамильтона (отрицательные и положительные суммы не смешиваются).

**Контрольный вектор (ставка 22%, 3 строки по 10 001 коп. нетто):**

| Строка | Точный НДС, коп. | `floor` | Дробь | Гамильтон | Наивное округление каждой строки |
|---|---|---|---|---|---|
| 1 | 2200,22 | 2200 | 0,22 | **2201** | 2200 |
| 2 | 2200,22 | 2200 | 0,22 | 2200 | 2200 |
| 3 | 2200,22 | 2200 | 0,22 | 2200 | 2200 |
| **Σ** | 6600,66 → **6601** | 6600 | R = 1 | **6601** | 6600 (ошибка 1 коп.) |

```php
<?php
declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Pricing;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

final readonly class HamiltonApportioner
{
    /**
     * @param non-empty-list<BigRational> $exact точные неотрицательные доли строк
     * @return list<int> целые минорные единицы, сумма = round_half_up(Σ exact)
     */
    #[\NoDiscard]
    public function apportion(array $exact): array
    {
        $sum = array_reduce($exact, static fn (BigRational $c, BigRational $q) => $c->plus($q), BigRational::zero());
        $target = $sum->toScale(0, RoundingMode::HALF_UP)->toBigInteger();

        $floors = [];
        $fracs = [];
        $acc = BigInteger::zero();
        foreach ($exact as $i => $q) {
            $f = $q->getNumerator()->quotient($q->getDenominator());
            $floors[$i] = $f;
            $fracs[$i] = $q->minus(BigRational::of($f));
            $acc = $acc->plus($f);
        }

        $order = array_keys($exact);
        usort($order, static fn (int $a, int $b) => $fracs[$b]->compareTo($fracs[$a]) ?: $a <=> $b);

        $remainder = $target->minus($acc)->toInt();
        foreach (array_slice($order, 0, $remainder) as $i) {
            $floors[$i] = $floors[$i]->plus(1);
        }

        return array_map(static fn (BigInteger $v) => $v->toInt(), $floors);
    }
}

final readonly class TariffPriceCalculator
{
    public const string VERSION = 'tpc-2.0.0';

    public function __construct(
        private PriceBook $priceBook,
        private TaxSchedule $taxes,
        private HamiltonApportioner $hamilton,
    ) {}

    #[\NoDiscard]
    public function quote(PriceQuoteRequest $request): PriceQuote
    {
        // 1) цены и tax_code из PriceBook (minor int) -> 2) BigRational-прорация к якорю
        // 3) Гамильтон по net -> 4) Гамильтон по налогу внутри каждой группы tax_code -> 5) gross = net + vat (int)
    }
}
```

### 3.5. Котировка и `quote_jcs_hash`

```json
{
  "schema": "flexcrm.price-quote.v1",
  "quote_id": "0192f3b1-0000-7000-8000-000000000001",
  "account_id": "0192f3a0-7c1e-7b4a-9d10-5c2e8f1a0001",
  "currency": "RUB",
  "vat_mode": "exclusive",
  "price_book_version": "pb-2026-11-20",
  "calculator_version": "tpc-2.0.0",
  "cycle": {
    "anchor": "2026-11-15T00:00:00Z",
    "start": "2026-11-15T00:00:00Z",
    "end": "2026-12-15T00:00:00Z"
  },
  "lines": [
    {
      "line_no": 1,
      "sku": "app.construction.seat.m",
      "slot_key": "app:construction",
      "tax_code": "vat_0_art149_nk",
      "qty": 2,
      "unit_price_minor": 190000,
      "proration": { "num": 1198800, "den": 2592000 },
      "net_minor": 175750,
      "vat_rate_bp": 0,
      "vat_minor": 0,
      "gross_minor": 175750
    },
    {
      "line_no": 2,
      "sku": "service.onboarding.pack",
      "slot_key": null,
      "tax_code": "vat_22",
      "qty": 1,
      "unit_price_minor": 500000,
      "proration": { "num": 1, "den": 1 },
      "net_minor": 500000,
      "vat_rate_bp": 2200,
      "vat_minor": 110000,
      "gross_minor": 610000
    }
  ],
  "totals": { "net_minor": 675750, "vat_minor": 110000, "gross_minor": 785750 },
  "issued_at": "2026-12-01T15:12:00Z",
  "expires_at": "2026-12-01T15:27:00Z"
}
```

- `quote_jcs_hash = "qh1:" + base64url(SHA-256(JCS(document)))`.
- Клиент подтверждает котировку парой `(quote_id, quote_jcs_hash)`.
- Сервер повторно хеширует **сохранённые JCS-байты** и пересчитывает котировку по текущему прайс-буку.

```sql
CREATE TABLE billing.bil_price_quotes (
    quote_id              uuid        PRIMARY KEY,
    account_id            uuid        NOT NULL,
    quote_jcs             bytea       NOT NULL,
    quote_jcs_hash        bytea       NOT NULL CHECK (octet_length(quote_jcs_hash) = 32),
    price_book_version    text        NOT NULL,
    calculator_version    text        NOT NULL,
    currency              char(3)     NOT NULL CHECK (currency = 'RUB'),
    net_total_minor       bigint      NOT NULL,
    vat_total_minor       bigint      NOT NULL,
    gross_total_minor     bigint      NOT NULL CHECK (gross_total_minor = net_total_minor + vat_total_minor),
    issued_at             timestamptz NOT NULL DEFAULT clock_timestamp(),
    expires_at            timestamptz NOT NULL,
    status                text        NOT NULL CHECK (status IN ('open', 'consumed', 'expired', 'superseded')),
    consumed_operation_id uuid        UNIQUE,
    CONSTRAINT quote_ttl_15m CHECK (expires_at - issued_at = interval '15 minutes')
);
-- RLS: 4 политики по flexcrm.account_id (S08); денежные колонки строго bigint *_minor
```

**Подтверждение (`ConfirmCheckoutAction`) по S04 и S05:**

1. `Tx1`: проверка `clock_timestamp() < expires_at` (часы БД), фиксация намерения `billing.bil_checkouts(operation_id, quote_id, state='intent')`.
2. `Tx0`: `Commerz` создаёт заказ и закрывающий документ, `Billium` — подписку и платёжную транзакцию (всё внешнее I/O вне транзакции БД).
3. `Tx1`: финализация заказа и outbox `billing.subscription.changed.v1`, по которому `Entitlements` выпускает новый `EntitlementSnapshot v2`.

Платёжные сценарии при вызове через MCP проходят через `ConfirmationGate` (ADR-N31).

| Сценарий | Wire / MCP |
|---|---|
| `CreatePriceQuoteAction` | `POST /internal/v1/billing/price-quotes/create` · `billing_create_price_quote` |
| `ConfirmCheckoutAction` | `POST /internal/v1/billing/checkouts/confirm` · `billing_confirm_checkout` (HITL) |
| `GetPriceQuoteQuery` | `billing_get_price_quote` |

| `errorCode` | HTTP | Причина |
|---|---|---|
| `billing.quote_expired` | 409 | `now() >= expires_at` |
| `billing.quote_hash_mismatch` | 422 | `quote_jcs_hash` не совпал с сохранёнными байтами |
| `billing.quote_stale` | 409 | прайс-бук, `tax_code` или версия калькулятора изменились |
| `billing.quote_already_consumed` | 409 | повтор с другим `operation_id` |

```mermaid
flowchart TD
  REQ["PriceQuoteRequest · слоты, qty, effective_at"] --> PB["PriceBook · Tariffler · minor int и tax_code"]
  PB --> PR["Прорация · BigRational · секунды до anchor"]
  PR --> HN["Гамильтон · net по строкам"]
  HN --> VAT["TaxSchedule · 0% ст.149 / 22% / УСН"]
  VAT --> HV["Гамильтон · налог по группам tax_code"]
  HV --> DOC["Документ котировки"]
  DOC --> JCS["JCS RFC 8785 · SHA-256 · qh1"]
  JCS --> STORE[("billing.bil_price_quotes · TTL 15 мин")]
  STORE --> CHK{"Подтверждение · хеш, TTL, пересчёт"}
  CHK -->|"ok"| CMZ["Commerz · заказ и УПД"]
  CMZ --> BLM["Billium · подписка и платёж"]
  BLM --> ENT["Entitlements · новый снапшот v2"]
  CHK -->|"истекла или изменилась"| ERR["billing.quote_expired или quote_stale"]
  CLM["ControLLM · usage"] -->|"перерасход в конце периода"| PR
```

### 3.6. Отвергнутые альтернативы

| Альтернатива | Причина отказа |
|---|---|
| `float` или `round()` в PHP | Ошибки двоичного представления, запрет на `float` в расчётах |
| `bcmath` на строках | Отсутствует `BigRational`, преждевременное округление долей прорации |
| Единая захардкоженная ставка НДС 22% на все SKU | Неверно для лицензий реестрового ПО (0% по ст. 149 НК РФ) и УСН-продавцов |
| Округление НДС в каждой строке независимо | `Σ line_vat != T_vat` (вектор 6600 против 6601) |
| НДС только на итог документа | В УПД требуется точный налог по каждой строке |
| Банковское округление (`HALF_EVEN`) | Не соответствует практике расчётов в рублях |
| Подневная прорация | Неоднозначна для месяцев 28–31 дня |
| Отдельный цикл на каждый модуль | Дробление счетов и усложнение dunning |
| Котировка без TTL или не по JCS | Устаревшие цены, недетерминированный хеш (S02) |

### 3.7. Критерии приёмки

- [ ] `NoFloatInBillingRule` (PHPStan, 0-baseline): 0 типов `float`, float-литералов, `round()`, `floor()`, `number_format()` в `modules/central/Billing` и в ценообразовании `Entitlements`.
- [ ] `MoneyColumnTypeRule` (сырой SQL-коллектор): все денежные колонки имеют тип `bigint *_minor`.
- [ ] `TaxCodePerLineTest`: смешанная корзина из реестрового ПО (`vat_0_art149_nk`, 0%) и сервисов (`vat_22`, 22% / УСН) считает налог строго по группам `tax_code`.
- [ ] `HamiltonPropertyTest` ($10^5$ случайных корзин): $\sum \text{line\_net} = T_{net}$, $\sum \text{line\_vat} = T_{vat}$, $|\text{line} - \text{exact}| < 1$, детерминированность при перестановке входа.
- [ ] `HamiltonGoldenVectorsTest`: 3 × 10 001 → 2201 / 2200 / 2200; контрольная котировка §3.5 → 175 750 (`0%`) + 500 000 / 110 000 (`22%`).
- [ ] `ProrationCycleLengthsTest`: циклы 28, 29, 30 и 31 день; покупка в первую и последнюю секунду цикла.
- [ ] `QuoteTtlTest`: 14:59 — успех; ровно 15:00 — `billing.quote_expired` (по часам БД).
- [ ] `QuoteIntegrityTest`: изменённый байт → `quote_hash_mismatch`; смена прайс-бука → `quote_stale`; повтор с тем же `operation_id` → реплей ответа.
- [ ] `VendorMigrationsZeroTest` (S21): 0 миграций из `.private-vendor/*` в журнале.
- [ ] `ContractN1CompareTest` (S13): хеши контрактов `billing.*` (включая `AiFinaExportPort`) совпадают с одобренными N−1.

---

## 4. ADR-N23 — 14-дневный `grace_over_quota`, затем `read_only_excess` только для избыточных мест, без удаления данных

**Статус:** принято. **Связи:** N20, N21, N22, N28 (`suspended_by_seat` в обсуждениях), N27 и S12 (удаление только после custody/PITR), N39.

### 4.1. Контекст

1. При даунгрейде (например, 10 → 5 мест) или просрочке оплаты жёсткое удаление или холодная архивация данных приложения нарушают сохранность бизнес-данных и требования 402-ФЗ.
2. Случайный выбор или отбор по последнему входу непредсказуем и легко обходится.
3. Блокировка всего приложения целиком наказывает пользователей, которые остались в пределах оплаченного лимита `purchased_seats`.

### 4.2. Решение — канонические инварианты

- Данные в `vert_<slug>`, `sales`, `tasks`, `files` и остальных схемах сохраняются **безусловно** (`0 DELETE`).
- Предоставляется **14-дневный `grace_over_quota`**, после которого **только избыточные** места (сверх `purchased_seats` в порядке `is_pinned DESC, seat_ordinal ASC, id ASC`) переводятся в статус **`read_only_excess`**.
- Оставшиеся оплаченные места (`purchased_seats`) остаются в статусе **`active`** без малейшей блокировки.
- Пользователь со статусом `read_only_excess` работает в приложении только на чтение и экспорт; базовый доступ по `plan:base` сохраняется.

### 4.3. Автоматы состояний

```mermaid
stateDiagram-v2
  direction LR
  state "Пул слота (acc_seat_pool_caps.pool_state)" as POOL {
    [*] --> active
    active --> grace_over_quota: снапшот, assigned_seats больше purchased_seats
    grace_over_quota --> active: апгрейд, оплата или отзыв лишних мест
    grace_over_quota --> over_quota_enforced: 14 дней истекли, now >= grace_ends_at
    over_quota_enforced --> active: апгрейд или оплата, мгновенное восстановление
    active --> suspended_unpaid: dunning исчерпан, неоплата
    grace_over_quota --> suspended_unpaid: неоплата всего аккаунта
    over_quota_enforced --> suspended_unpaid: неоплата всего аккаунта
    suspended_unpaid --> active: оплата счёта
  }
  state "Место пользователя (acc_app_seat_assignments.status)" as SEAT {
    [*] --> seat_active: custody_proof проверен
    seat_active --> read_only_excess: день 14, только rn больше purchased_seats
    read_only_excess --> seat_active: апгрейд purchased_seats, порядок is_pinned DESC, seat_ordinal ASC
    seat_active --> revoked: отзыв или перенос, pool_epoch плюс 1
    read_only_excess --> revoked: отзыв администратором, pool_epoch плюс 1
  }
```

**Правила:**

| Правило | Содержание |
|---|---|
| 14-дневное окно | `grace_ends_at = grace_started_at + 14 days`, рассчитывается по часам БД; количество допустимых сверхлимитных мест отражено в `grace_excess_seats` |
| Без сброса таймера | Повторный даунгрейд в рамках уже открытого эпизода **не сдвигает** `grace_ends_at` до полного возврата пула в `active` |
| Действия внутри окна | Администратор может докупить места (N22), вручную отозвать лишние места или закрепить (`is_pinned = true`) приоритетных сотрудников (не более `purchased_seats`) |
| Неоплата (`suspended_unpaid`) | По окончании dunning Billium переводит неоплаченный слот `app:*` в `suspended_unpaid` (`purchased_seats = 0`). При неоплате `plan:base` весь аккаунт переходит в read-only (чтение и экспорт разрешены; удаление данных возможно только после расторжения договора и PITR-карантина по S12) |
| Последний владелец | Его закреплённое `plan:base` защищено от вытеснения; `central` не выпускает `plan:base purchased_seats = 0` для активного аккаунта |

### 4.4. Применение квоты на 14-й день и восстановление

`EnforceSeatQuotaAction` запускается по применению `EntitlementSnapshot v2` и периодически каждые 5 минут через `crm-scheduler` (`Schedule::alwaysOnOneServer()`, ADR-N36). Воркер защищён fencing-токеном (S06).

```sql
BEGIN;
SET LOCAL lock_timeout = '100ms';

SELECT purchased_seats, grace_excess_seats, assigned_seats, pool_state, grace_ends_at, pool_epoch
FROM access.acc_seat_pool_caps
WHERE account_id = $acc AND slot_key = $slot
FOR UPDATE;

-- Исполняется только если pool_state = 'grace_over_quota' AND clock_timestamp() >= grace_ends_at
WITH ranked AS (
    SELECT id,
           row_number() OVER (ORDER BY is_pinned DESC, seat_ordinal ASC, id ASC) AS rn
    FROM access.acc_app_seat_assignments
    WHERE account_id = $acc AND slot_key = $slot AND status IN ('active', 'read_only_excess')
)
UPDATE access.acc_app_seat_assignments a
SET status = 'read_only_excess',
    pool_epoch = $next_epoch
FROM ranked r
WHERE a.id = r.id
  AND r.rn > $purchased_seats
  AND a.status = 'active';
-- Важно: строки с rn <= $purchased_seats НЕ затрагиваются и остаются в status = 'active'

UPDATE access.acc_seat_pool_caps
SET pool_state = 'over_quota_enforced',
    pool_epoch = $next_epoch,
    updated_at = clock_timestamp()
WHERE account_id = $acc AND slot_key = $slot;
-- outbox: entitlements.grace_over_quota.enforced.v1
COMMIT;
```

Инвариант ёмкости `ck_pool_capacity CHECK (assigned_seats <= purchased_seats + grace_excess_seats)` соблюдается на всём жизненном цикле: в `assigned_seats` учитываются все незавершённые места (`active` + `read_only_excess`), а `grace_excess_seats` снижается по мере ручного отзыва `read_only_excess` мест или их автоматического возврата в `active` при увеличении `purchased_seats`. Новая выдача места при `pool_state IN ('grace_over_quota', 'over_quota_enforced')` запрещена, пока `assigned_seats >= purchased_seats`.

**Восстановление:** при апгрейде `purchased_seats` или отзыве других мест строки `read_only_excess` возвращаются в `active` в том же детерминированном порядке `is_pinned DESC, seat_ordinal ASC, id ASC` (см. индекс `idx_app_seats_grace_rank`), с обновлением `pool_epoch` и при необходимости переподписью `custody_proof` под новый `pool_epoch`.

### 4.5. Семантика `read_only_excess`

| Поверхность | Место `read_only_excess` | Место `active` в том же пуле |
|---|---|---|
| Контур `UserAppSeat` (N16) | `SeatMode::ReadOnly` | `SeatMode::Full` (без ограничений) |
| `*Query` слота | Разрешено (с учётом FLS N19) | Разрешено |
| `*Action` слота | Отказ `entitlements.seat_read_only_excess` (HTTP 403, `retryable: false`, `context.slot_key`) | Разрешено |
| MCP | Мутирующие тулы слота скрыты из `tools/list` (N30), тулы чтения доступны | Все тулы по роли и FLS |
| Экспорт | Разрешён (переносимость данных) | Разрешён |
| Обсуждения (N28) | Канал в `suspended_by_seat`, чтение истории сохранено | Полный доступ |
| Роботы `Automation` от имени пользователя | `paused_by_seat` (N25) | Исполняются штатно |
| `plan:base` и общие сущности ядра | Доступны без изменений | Доступны без изменений |
| Данные `vert_<slug>`, `app:*` | Сохраняются полностью, 0 `DELETE` | Сохраняются полностью |

**Уведомления** (модуль `notifications`, клетка `messenger`): `entitlements.grace_over_quota.started.v1`, `…reminder.v1` (дни 7, 12, 13), `…enforced.v1`, `…resolved.v1`.

### 4.6. Отвергнутые альтернативы

| Альтернатива | Причина отказа |
|---|---|
| Немедленная блокировка при даунгрейде | Не даёт клиенту окна на докупку мест или выбор остающихся |
| Случайный или LRU-выбор | Непредсказуемо, обходится фиктивным входом |
| Блокировка приложения для всех пользователей | Блокирует оплаченные `active` места (прямое нарушение N39) |
| Удаление или холодный архив данных при даунгрейде | Нарушает S12 и 402-ФЗ, необратимая потеря данных |
| Только UI-баннеры без технического ограничения | Бессрочный oversell и утечка выручки |

### 4.7. Критерии приёмки

- [ ] `GraceOverQuotaLifecycleTest` (управляемые часы БД): в «день 13, 23:59:59» все места `active`; в «день 14, 00:00:00» ровно `assigned_seats - purchased_seats` мест переходят в `read_only_excess`, а оставшиеся `purchased_seats` мест гарантированно остаются `active`.
- [ ] `GraceNoResetTest`: повторный даунгрейд на 5-й день не сдвигает `grace_ends_at`.
- [ ] `DowngradeNoDataLossTest`: число строк во всех схемах `vert_<slug>`, `sales`, `tasks`, `files` до и после даунгрейда идентично; прирост `n_tup_del = 0`.
- [ ] `ReadOnlyExcessSemanticsTest`: для пользователя `read_only_excess` `*Query` → 200, `*Action` → 403 `entitlements.seat_read_only_excess`, мутирующие MCP-тулы скрыты, экспорт работает; для пользователя `active` того же пула `*Action` → 200.
- [ ] `UpgradeRestoresSeatsTest`: после оплаты избыточные места возвращаются в `active` в порядке `is_pinned DESC, seat_ordinal ASC, id ASC`.
- [ ] `NonPaymentAccountReadOnlyTest`: перевод `plan:base` в `suspended_unpaid` → чтение и экспорт доступны, мутации закрыты.
- [ ] `EnforceIdempotencyTest`: два конкурирующих воркера → ровно один переход, второй видит устаревший fencing-токен / новое состояние пула.

---

## 5. ADR-N24 — 3-уровневый `app-manifest.v2` и посадочный шов под отдельно разрабатываемую `iFina` (`aifina`)

**Статус:** принято. **Связи:** N11 (`EntityTypeRegistry`), N14 (`SmartProcesses`), N30 (`McpHub`), N34 (Golden Template, DAG миграций), N36 (сети), N38 (двухэтапная поставка MCP), S13, S16, S17, S21, CF-22.

### 5.1. Контекст

1. Расширения CRM делятся на три класса: декларативные шаблоны смарт-процессов, нативные вертикали (`Construction`, `Hospitality`) и внешние приложения. Runtime `CREATE SCHEMA` и `ALTER TABLE` в production-БД запрещены (S07).
2. **`iFina` (`aifina`)** — 1st-party учётная система со своей БД и своими требованиями 402-ФЗ. **Сама система `iFina` разрабатывается отдельно и в текущий цикл реализации (`Phase 00..11`) НЕ входит; конкретная боевая стыковка с живой `iFina` вынесена в отдельный post-release трек после разработки `iFina`.**
3. При этом в `Phase 00..11` под `iFina` в CRM и `central` должен быть заложен **100% готовый посадочный шов (Seam)**, полностью проверяемый на mock-провайдере, чтобы подключение готовой `iFina` не потребовало переделки ядра, прав, биллинга или оболочки.
4. На `HEAD` в `CanonicalToolRegistry.php:21` присутствует жёсткий regex-бан `aifina` (CF-22), а в `Billing` действует контракт `AiFinaExportPort` (S13, N−1 совместимость).

### 5.2. Решение — канонические инварианты

- Единый манифест `app-manifest.v2.schema.json` описывает три уровня расширяемости:
  - **Tier 1 `blueprint_pack`** — 0 PHP, 0 DDL;
  - **Tier 2 `native_vertical`** — код в `modules/verticals/<Vertical>/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Verticals\<Vertical>\`, Composer `flexcrm/vertical-<slug>`, схема `vert_<slug>` в Golden Template без runtime DDL;
  - **Tier 3 `external_app`** — `trust_tier = first_party_sibling` (для 1st-party систем уровня `iFina` / `aifina` на собственной БД) и `verified_partner`.
- В `Phase 00..11` для `iFina` закладывается **100% готовый посадочный шов**:
  1. Контракт `FederatedModuleContract` в `packages/sdk` (Кольцо 1, 0 I/O).
  2. Контракт тихой SSO-делегации `SiblingSsoDelegation` (`trust_tier = first_party_sibling`, EdDSA JWT, TTL ≤ 300 с).
  3. Слоты оболочки `AppPlacements` (`modules/crm/AppPlacements`) с рендерером **`federated_shell_mfe`** под общий `@flexcrm/ui-kit` (без чужеродного `iframe` с общими cookie).
  4. Зарезервированный тарифный слот **`app:accounting`** в статусе **`reserved_seam`**.
  5. Сохранение N−1 контракта **`AiFinaExportPort::pull()` / `AiFinaExportPort::acknowledge()`** в `Billing` (S13).
  6. Замена жёсткого regex-бана `aifina` в `CanonicalToolRegistry.php:21` на манифестный механизм **`FederatedMcpNamespaceMount`** в `McpHub`, верифицируемый в `Phase 09–10` на mock-провайдере.
- **Запрещены:** разработка самой `iFina` внутри монорепо CRM, требование живого бэкенда `iFina` для прохождения гейтов `Phase 09–11`, дублирующая вертикаль `Accounting`, runtime DDL в проде, прямое подключение CRM к БД `iFina`, хардкод `aifina` в нейтральном шасси `packages/{kernel,wire,outbox,runtime,testing}` (S17).

### 5.3. Три уровня расширяемости

| Аспект | Tier 1 `blueprint_pack` | Tier 2 `native_vertical` | Tier 3 `external_app` (вкл. шов под `iFina`) |
|---|---|---|---|
| Код | 0 PHP | `modules/verticals/<Vertical>/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Verticals\<Vertical>\`, Composer `flexcrm/vertical-<slug>` | Внешний продукт (отдельный репозиторий и цикл разработки) |
| Данные | `entities.entity_type_catalog` (`sp.<slug>`), доски, стадии, поля | Схема `vert_<slug>` в `acc_<hex>` | Собственная изолированная БД приложения |
| DDL | 0 | Только миграции DAG `tenant-migrations.json`; схема уже есть в Golden Template | 0 в FlexCRM |
| Установка | Запись в `mod.installed_apps` + применение шаблона | Запись в `mod.installed_apps` + пул мест | `mod.installed_apps` + `integration.*` связь + манифест федерации |
| Слоты | `addon:<slug>` или без слота | `app:<slug>` (`app:construction`, `app:construction_external`) | `app:accounting` (`reserved_seam` в Phase 00..11 до подключения живой `iFina`) |
| Доверие | Декларативная валидация схемы | Код-ревью + Deptrac + gate | `first_party_sibling` (`aifina`) / `verified_partner` |

**Различия уровней доверия Tier 3:**

| Возможность | `first_party_sibling` (`aifina` seam) | `verified_partner` |
|---|---|---|
| Внутренний Wire (`/internal/v1/*`, HMAC `FlexCrm-Signature`) | Разрешён со служебными ключами на пару сервисов | Запрещён (только публичный REST, вебхуки и OAuth) |
| SSO-делегация (`SiblingSsoDelegation`) | Тихая делегация без экрана согласия (EdDSA, `exp - iat <= 300`) | Явное согласие администратора |
| Федерация MCP в `McpHub` | `FederatedMcpNamespaceMount` по манифесту и лицензии | По отдельному одобрению с префиксом партнёра |
| UI-рендерер в `AppPlacements` | `federated_shell_mfe` (единый `@flexcrm/ui-kit` + SRI) | `sandboxed_frame` |
| Поставка | Подписанный OCI-образ + аттестация (S16) | Подписанный OCI + ревью маркетплейса |

### 5.4. `app-manifest.v2.schema.json` и манифест шва `app:accounting`

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "urn:flexcrm:schema:app-manifest:v2",
  "type": "object",
  "additionalProperties": false,
  "required": ["manifest_version", "slug", "kind", "version", "publisher", "display"],
  "properties": {
    "manifest_version": { "const": 2 },
    "slug":       { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,62}$" },
    "kind":       { "enum": ["blueprint_pack", "native_vertical", "external_app"] },
    "version":    { "type": "string", "pattern": "^\\d+\\.\\d+\\.\\d+$" },
    "publisher":  { "type": "string" },
    "slot_status":{ "enum": ["active", "reserved_seam"] },
    "display":    { "type": "object", "required": ["title_ru"], "properties": { "title_ru": { "type": "string" } } },
    "slots":      { "type": "array", "items": { "type": "string", "pattern": "^(plan:base|(app|addon|pack):[a-z][a-z0-9_]{1,47})$" } },
    "features":   { "type": "object", "propertyNames": { "pattern": "^[a-z][a-z0-9_]{1,23}\\.[a-z][a-z0-9_]{1,31}\\.enabled$" } },
    "placements": { "type": "array", "items": { "$ref": "#/$defs/placement" } },
    "blueprint":  { "$ref": "#/$defs/blueprint" },
    "vertical":   { "$ref": "#/$defs/vertical" },
    "external":   { "$ref": "#/$defs/external" }
  },
  "allOf": [
    { "if": { "properties": { "kind": { "const": "blueprint_pack" } } },
      "then": { "required": ["blueprint"], "not": { "anyOf": [ { "required": ["vertical"] }, { "required": ["external"] } ] } } },
    { "if": { "properties": { "kind": { "const": "native_vertical" } } },
      "then": { "required": ["vertical", "slots"] } },
    { "if": { "properties": { "kind": { "const": "external_app" } } },
      "then": { "required": ["external", "slots"] } }
  ],
  "$defs": {
    "placement": {
      "type": "object", "additionalProperties": false,
      "required": ["point", "renderer", "requires_slot"],
      "properties": {
        "point":         { "type": "string", "pattern": "^(nav\\.main|entity\\.tab:[a-z]+\\.[a-z_]+|entity\\.action:[a-z]+\\.[a-z_]+|dashboard\\.widget|settings\\.section)$" },
        "renderer":      { "enum": ["native", "federated_shell_mfe", "sandboxed_frame"] },
        "requires_slot": { "type": "string" },
        "ui_kit":        { "type": "string" },
        "integrity":     { "type": "string", "pattern": "^sha384-" }
      }
    },
    "blueprint": {
      "type": "object", "additionalProperties": false,
      "properties": {
        "entity_types": { "type": "array" },
        "boards": { "type": "array" },
        "robots": { "type": "array" },
        "roles": { "type": "array" },
        "settings_defaults": { "type": "object" }
      }
    },
    "vertical": {
      "type": "object", "additionalProperties": false,
      "required": ["composer", "schema", "migrations_dag_node"],
      "properties": {
        "composer": { "type": "string", "pattern": "^flexcrm/vertical-[a-z0-9-]+$" },
        "schema": { "type": "string", "pattern": "^vert_[a-z][a-z0-9_]+$" },
        "migrations_dag_node": { "type": "string" }
      }
    },
    "external": {
      "type": "object", "additionalProperties": false,
      "required": ["trust_tier", "sso", "contract_hash"],
      "properties": {
        "trust_tier":    { "enum": ["first_party_sibling", "verified_partner"] },
        "sso":           { "type": "object", "required": ["audience", "max_ttl_seconds"],
                           "properties": { "audience": { "type": "string" }, "max_ttl_seconds": { "type": "integer", "maximum": 300 } } },
        "wire":          { "type": "object" },
        "events":        { "type": "object", "properties": { "publishes": { "type": "array" }, "consumes": { "type": "array" } } },
        "mcp_tools":     { "type": "array", "items": { "type": "string", "pattern": "^(?!mcp__)[a-z][a-z0-9_]{2,63}$" } },
        "contract_hash": { "type": "string" }
      }
    }
  }
}
```

**Декларация посадочного шва `iFina` (`aifina`) в `Phase 00..11`:**

```json
{
  "manifest_version": 2,
  "slug": "aifina",
  "kind": "external_app",
  "version": "0.0.0-seam",
  "publisher": "axiomasoft",
  "slot_status": "reserved_seam",
  "display": { "title_ru": "iFina · Бухгалтерия" },
  "slots": ["app:accounting"],
  "placements": [
    { "point": "nav.main", "renderer": "federated_shell_mfe", "ui_kit": "@flexcrm/ui-kit", "requires_slot": "app:accounting", "integrity": "sha384-..." },
    { "point": "entity.tab:sales.deal", "renderer": "federated_shell_mfe", "ui_kit": "@flexcrm/ui-kit", "requires_slot": "app:accounting", "integrity": "sha384-..." },
    { "point": "dashboard.widget", "renderer": "federated_shell_mfe", "ui_kit": "@flexcrm/ui-kit", "requires_slot": "app:accounting", "integrity": "sha384-..." }
  ],
  "external": {
    "trust_tier": "first_party_sibling",
    "sso": { "audience": "aifina", "max_ttl_seconds": 300 },
    "wire": { "receive": ["/internal/v1/accounting/facts/ingest"], "call": ["/internal/v1/commerce/invoices/get-batch"] },
    "events": {
      "consumes": ["commerce.invoice.issued.v1", "commerce.payment.received.v1", "access.app_seat.revoked.v1"],
      "publishes": ["accounting.document.posted.v1", "accounting.document.rejected.v1"]
    },
    "mcp_tools": ["aifina_get_account_balance", "aifina_list_posted_documents", "aifina_create_payment_order"],
    "contract_hash": "sha256:..."
  }
}
```

Эталонные примеры других уровней: Tier 2 `Construction` (`modules/verticals/Construction`, схема `vert_construction`, слоты `app:construction` и `app:construction_external`), `Hospitality` (`modules/verticals/Hospitality`, схема `vert_hospitality`); Tier 1 `event_agency` (`sp.event`, доски, роботы-шаблоны, 0 PHP).

### 5.5. Golden Template и границы зависимостей

- Каждая tenant-БД разворачивается из Golden Template, где все схемы `vert_<slug>` заранее созданы миграциями DAG (ADR-N34). Включение вертикали сводится к записи в `mod.installed_apps` и инициализации пула мест; роли `*_runtime` и `*_worker` не имеют прав `CREATE` на БД (S07).
- Импорты `Vertical -> Vertical` и `Core Module -> Vertical` запрещены. Вертикали регистрируются через дескрипторы `packages/sdk` (`VerticalDescriptor`, `PermissionCatalogContributor`, `ModuleSettingsContributor`).
- Правило S17: в `packages/{kernel,wire,outbox,runtime,testing}/src/` не должно быть ни одного продуктового литерала (`aifina`, `flexcrm`, `vaulter`, `comms`, `cns`, `company_id`). Все федеративные контракты живут в `packages/sdk`, а реализации — в `apps/crm`, `apps/central` и `apps/ai`.

### 5.6. `FederatedModuleContract`, `SiblingSsoDelegation` и `AppPlacements` (`federated_shell_mfe`)

```php
<?php
declare(strict_types=1);

namespace FlexCrm\Sdk\Federation; // Кольцо 1, 0 I/O

enum TrustTier: string
{
    case FirstPartySibling = 'first_party_sibling';
    case VerifiedPartner   = 'verified_partner';
}

enum SlotLifecycleStatus: string
{
    case Active       = 'active';
    case ReservedSeam = 'reserved_seam';
}

enum PlacementRenderer: string
{
    case Native            = 'native';
    case FederatedShellMfe = 'federated_shell_mfe';
    case SandboxedFrame    = 'sandboxed_frame';
}

final readonly class FederatedModuleContract
{
    /**
     * @param list<PlacementDescriptor>     $placements
     * @param list<WireOperationDescriptor> $wireOperations
     * @param list<string>                  $publishedEvents   '<domain>.<entity>.<event>.v<N>'
     * @param list<string>                  $consumedEvents
     * @param list<string>                  $mcpTools          '^(?!mcp__)[a-z][a-z0-9_]{2,63}$'
     */
    public function __construct(
        public string $slug,
        public TrustTier $trustTier,
        public SlotKey $requiredSlot,
        public SlotLifecycleStatus $slotStatus,
        public array $placements,
        public array $wireOperations,
        public array $publishedEvents,
        public array $consumedEvents,
        public array $mcpTools,
        public string $contractHash,
    ) {}
}

interface SiblingSsoDelegation
{
    #[\NoDiscard]
    public function issueDelegatedToken(SiblingTokenRequest $request): SiblingDelegatedToken;
}
```

`AppPlacements` (модуль оболочки в `apps/crm`) предоставляет `ListPlacementsQuery`. Точка встраивания возвращается только при одновременном выполнении условий:

1. Приложение зарегистрировано и включено в `mod.installed_apps` (для `reserved_seam` в UI показывается только при наличии подключённого провайдера / тестовой фикстуры).
2. `TariffGate` подтверждает активный слот (`app:accounting`).
3. У текущего пользователя статус места в `access.acc_app_seat_assignments` равен `active` (при `read_only_excess` выдаются только read-only точки).

При рендерере **`federated_shell_mfe`** оболочка CRM монтирует микрофронтенд внутри единого `@flexcrm/ui-kit` с проверкой SRI (`sha384-...`) и передаёт ему короткоживущий делегированный токен `SiblingSsoDelegation` — без `iframe` и без доступа к сессионным cookie CRM.

### 5.7. SSO-делегация, N−1 `AiFinaExportPort` в `Billing` и `FederatedMcpNamespaceMount`

**Делегированный токен (`SiblingSsoDelegation`):** выпускается модулем `identity` в `central` через token exchange (алгоритм EdDSA, `exp - iat <= 300`):

```json
{
  "iss": "urn:flexcrm:central",
  "aud": "aifina",
  "sub": "user:0192...",
  "acc": "0192f3a0-...",
  "cmp": "0192...",
  "rol": "role:0192...",
  "seat": { "slot_key": "app:accounting", "pool_epoch": 9 },
  "iat": 1796137200,
  "exp": 1796137500,
  "jti": "..."
}
```

При отсутствии живого места в `app:accounting` токен не выпускается (fail-closed, S11). Событие `access.app_seat.revoked.v1` аннулирует сессии с меньшим `pool_epoch`.

**N−1 контракт `AiFinaExportPort` в `Billing`:**

- Существующий публичный контракт **`AiFinaExportPort::pull()`** и **`AiFinaExportPort::acknowledge()`** сохраняется в `Billing` на всё окно совместимости N−1 (S13) поверх таблицы сверки `integration.int_federated_facts`.
- Хеш контракта в `contracts/` сверяется на каждом прогоне CI с одобренным N−1.
- Если в кодовой базе остались следы интерфейса в нейтральном шасси `packages/kernel`, он переносится в `packages/sdk` с сохранением алиаса совместимости для `Billing` без нарушения S17.
- Удаление устаревшего N−1 адаптера допускается не ранее N+1 при нулевой телеметрии вызовов.

**Таблица сверки фактов (S05, S06):**

```sql
CREATE TABLE integration.int_federated_facts (
    operation_id   uuid        PRIMARY KEY,
    account_id     uuid        NOT NULL,
    app_slug       text        NOT NULL CHECK (app_slug ~ '^[a-z][a-z0-9_]{1,62}$'),
    direction      text        NOT NULL CHECK (direction IN ('outbound', 'inbound')),
    fact_type      text        NOT NULL,
    entity_ref     text        NOT NULL,
    payload_hash   bytea       NOT NULL CHECK (octet_length(payload_hash) = 32),
    state          text        NOT NULL CHECK (state IN ('pending', 'acked', 'posted', 'rejected', 'uncertain')),
    attempts       integer     NOT NULL DEFAULT 0,
    updated_at     timestamptz NOT NULL DEFAULT clock_timestamp()
);
-- 4 InitPlan RLS-политики по flexcrm.account_id; DELETE запрещён; 'uncertain' удерживается (S06)
```

**`FederatedMcpNamespaceMount` в `McpHub` (`CanonicalToolRegistry.php:21`):**

- Жёсткий regex-бан `aifina` в `CanonicalToolRegistry.php:21` заменяется манифестным механизмом `FederatedMcpNamespaceMount` (ADR-N38, `Phase 10`).
- Тулы пространства имён `aifina_*` монтируются из `FederatedModuleContract`, только если у аккаунта активен слот `app:accounting` (при подключённом провайдере) и у пользователя место `active` (при `read_only_excess` — только тулы чтения). Мутирующие тулы (`aifina_create_payment_order`) прикрыты `ConfirmationGate` (ADR-N31).
- В `Phase 00..11` весь шов (`FederatedModuleContract`, `AppPlacements` `federated_shell_mfe`, `SiblingSsoDelegation`, `FederatedMcpNamespaceMount`, `AiFinaExportPort::pull()/acknowledge()`) тестируется на **mock-провайдере** `first_party_sibling`. Живая стыковка с системой `iFina` выполняется отдельным треком после разработки самой `iFina`.

```mermaid
sequenceDiagram
  autonumber
  actor U as Пользователь
  participant SH as crm · AppPlacements
  participant AZ as AzGuard · TariffGate и UserAppSeat
  participant ID as central · SiblingSsoDelegation
  participant MOCK as Mock-провайдер Phase 09-10 / живая iFina post-release
  U->>SH: запрос точек встраивания app:accounting
  SH->>AZ: проверка слота app:accounting и статуса места
  AZ-->>SH: разрешено, pool_epoch 9
  SH->>ID: issueDelegatedToken, aud aifina
  ID-->>SH: EdDSA токен, exp <= 300 с, claim seat
  SH->>MOCK: federated_shell_mfe в @flexcrm/ui-kit с SRI и токеном
  MOCK->>MOCK: проверка подписи, aud, exp, pool_epoch
  Note over SH,MOCK: В Phase 00..11 проверяется на mock-провайдере; живая iFina подключается отдельным треком
  SH-)MOCK: Outbox и AiFinaExportPort pull/acknowledge
```

### 5.8. Отвергнутые альтернативы

| Альтернатива | Причина отказа |
|---|---|
| Разработка самой `iFina` внутри монорепо CRM или блокировка Phase 09–11 на живом бэкенде `iFina` | Нарушает разделение дорожных карт и БД (402-ФЗ); достаточно 100% готового шва и mock-проверок |
| Прямой DSN, FDW или общая реплика к БД `iFina` | Ломает изоляцию владения и RLS |
| Дублирующая нативная вертикаль `Accounting` | Создаёт второй источник бухгалтерской правды |
| `iframe` с общими сессионными cookie | CSRF, блокировка сторонних cookie, разрыв UX с `@flexcrm/ui-kit` |
| Runtime DDL для вертикалей | Запрещено (S07), приводит к дрейфу схем |
| Немедленное удаление `AiFinaExportPort` | Ломает N−1 совместимость (S13) |
| Сохранение жёсткого regex-бана `aifina` в `CanonicalToolRegistry` | Блокирует федерацию тулов для лицензированных мест (CF-22) |

### 5.9. Критерии приёмки

- [ ] `AppManifestV2SchemaTest`: все манифесты проходят схему; `blueprint_pack` с `vertical` или `external` отвергается; слот `app:accounting` со статусом `reserved_seam` валиден.
- [ ] `NoRuntimeDdlTest`: сырой SQL-коллектор находит 0 `CREATE SCHEMA`, `ALTER TABLE`, `CREATE TABLE` вне миграций; у `*_runtime` и `*_worker` нет `CREATE`.
- [ ] `GoldenTemplateVerticalSchemasTest`: в шаблоне созданы все `vert_<slug>` из манифестов (`vert_construction`, `vert_hospitality`).
- [ ] Deptrac 3.0: 0 нарушений `Vertical -> Vertical` и `Modules -> Verticals`.
- [ ] `ChassisNeutralityTest` (S17): 0 вхождений `aifina` и других продуктовых литералов в `packages/{kernel,wire,outbox,runtime,testing}/src`.
- [ ] `IfinaSeamPlacementAndSsoMockTest`: с mock-провайдером `first_party_sibling` проверяются `FederatedModuleContract`, `federated_shell_mfe` (`@flexcrm/ui-kit`), `SiblingSsoDelegation` (`aud`, `exp <= 300`, отзыв места закрывает сессию) — без зависимости от живой `iFina`.
- [ ] `FederatedMcpMountMockTest`: `CanonicalToolRegistry` не содержит жёсткого бана `aifina`; без `app:accounting` виден 0 тулов `aifina_*`, с `active` местом и mock-провайдером видны все тулы, при `read_only_excess` — только тулы чтения.
- [ ] `AiFinaExportPortN1ContractTest` (S13): сигнатуры `AiFinaExportPort::pull()` и `acknowledge()` и хеш контракта в `Billing` совпадают с одобренными N−1.
- [ ] `FederatedFactReconciliationTest`: потеря, дубль и задержка фактов в `int_federated_facts` сходятся по `operation_id`, состояние `uncertain` сохраняется (S06).
- [ ] `RemoteModuleAttestationTest` (S16): МФЕ-бандл без валидной OCI-аттестации и SRI не монтируется.

---

## 6. ADR-N25 — Стадийные роботы `Automation` с `causation_depth <= 8` отдельно от графового `Workflows` (`DagEngine`)

**Статус:** принято. **Связи:** N08 (`DynamicProcesses -> SmartProcesses + Workflows`), N12 (события `core.entity.*.v1`), N14 (`Boards`), N23 (`paused_by_seat`), N31 (`ConfirmationGate`), S03, S04, S05, S06.

### 6.1. Контекст

1. Объединение простых стадийных роботов и длительных многошаговых согласований в один движок делает простые триггеры тяжёлыми, а сложные графы согласований — хрупкими.
2. Роботы работают на всех досках `Boards` (проекты, спринты, «Мой план», смарт-процессы). Каскадные срабатывания «робот A → поле → робот B → стадия → робот A» приводят к зацикливанию.
3. Длительные согласования живут неделями и должны допускать будущую миграцию на Temporal без переписывания прикладного кода.

### 6.2. Решение — канонические инварианты

- **`Automation`** — лёгкие триггеры и роботы на всех досках `Boards`, с **5 рубежами защиты от циклов** и пределом **`causation_depth <= 8`**.
- **`Workflows`** — графовый движок согласований `DagEngine` (`DagEngineRuntime`) за интерфейсом `WorkflowRuntime` с чистым швом к Temporal.

### 6.3. Разграничение `Automation` и `Workflows`

| Характеристика | `Automation` | `Workflows` |
|---|---|---|
| Модель | Правило «триггер → условия → действия» на стадии или доске | Ориентированный ациклический граф (DAG) узлов |
| Время жизни | Миллисекунды–секунды (плюс отложенные таймеры) | Часы–месяцы |
| Состояние | Без состояния, кроме журнала исполнения | Экземпляр, токены узлов, таймеры, задачи людей |
| Участие людей | Нет (допустимы уведомления) | Задачи согласования по роли или узлу оргдерева |
| Связь | Может запускать процесс через `WorkflowStarter` | Не вызывает `Automation` напрямую, публикует доменные события |

### 6.4. Модель `Automation` и 5 рубежей защиты от циклов

**Триггеры:** `stage.entered`, `stage.left`, `field.changed`, `entity.created`, `schedule.relative`.

**Условия:** декларативные параметризованные JSON-предикаты без сырых SQL-фрагментов (S17).

**Действия:** `set_field`, `move_stage`, `create_task`, `add_comment`, `send_notification` (через `OperationPipeline`), `call_webhook` (строго через outbox, S04/S05), `start_workflow` (`WorkflowStarter`), `ai_suggest` (через `ConfirmationGate` для опасных эффектов).

Если место владельца правила переведено в `read_only_excess`, исполнение правил от его имени переходит в состояние `paused_by_seat`.

**Причинный конверт:**

```json
{
  "correlation_id": "0192...",
  "causation_id": "evt:0192...",
  "causation_depth": 3,
  "causation_trail": ["r:0192a...|sales.deal:0192f...", "r:0192b...|sales.deal:0192f...", "r:0192c...|tasks.task:0193..."]
}
```

**5 рубежей защиты от циклов:**

| № | Рубеж | Механизм | Отказ |
|---|---|---|---|
| 1 | Предел глубины | `causation_depth <= 8`; на 9-м шаге действие отменяется с записью в аудит | `automation.causation_depth_exceeded` |
| 2 | Повтор в цепочке | Пара `(rule_id, entity_ref)` уже в `causation_trail` → пропуск | `automation.causation_cycle_detected` |
| 3 | Подавление эха | Изменения от `robot:<rule_id>` не триггерят то же правило; no-op запись не порождает `field.changed` | — (тихо) |
| 4 | Лимит частоты на сущность | Token bucket в Redis Lua `{auto:<accountId>}` (по умолчанию ≤ 20/мин на `entity_ref`) | `automation.rate_limited` (`retryable: true`) |
| 5 | Предохранитель аккаунта | > 50 срабатываний рубежей 1–2 за 5 минут → правила-участники получают `suspended_loop_suspected` + уведомление владельцу | `automation.rule_suspended` |

Идемпотентность: `UNIQUE (rule_id, trigger_event_id)` в журнале исполнения.

### 6.5. Модель `Workflows` / `DagEngine` и шов к Temporal

**Узлы:** `start`, `approval`, `parallel_split`, `join` (`all` | `any` | `quorum k-of-n`), `condition`, `timer`, `action`, `sub_workflow`, `end`.

**Валидация публикации:** проверка ацикличности алгоритмом Кана (`workflows.definition_cyclic`), достижимость `end` из каждого узла, закрытый словарь узлов. Опубликованная версия неизменяема.

**Исполнение:** выборка готовых узлов через `SELECT ... FOR UPDATE SKIP LOCKED` (S01), короткие `Tx1` с fencing-токеном узла, внешние эффекты через outbox (S04, S05).

```php
<?php
declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

interface WorkflowRuntime
{
    #[\NoDiscard] public function start(WorkflowStart $start): WorkflowInstanceRef;
    #[\NoDiscard] public function signal(WorkflowInstanceRef $ref, WorkflowSignal $signal): SignalReceipt;
    #[\NoDiscard] public function cancel(WorkflowInstanceRef $ref, string $reason): CancelReceipt;
    #[\NoDiscard] public function describe(WorkflowInstanceRef $ref): WorkflowInstanceView;
}
// По умолчанию: DagEngineRuntime (PG 19, схема workflows).
// TemporalWorkflowRuntime подключается по пороговым метрикам без изменения контракта.
```

**Таблицы (`workflows`):** `wf_definitions`, `wf_instances`, `wf_node_runs`, `wf_human_tasks`, `wf_timers` с 4 `InitPlan` RLS-политиками; таблицы `Automation` регистрируются в `architecture/manifests/tenant-migrations.json` в соответствии с DAG владения модулей.

| Модуль | Сценарии | MCP |
|---|---|---|
| `Automation` | `CreateAutomationRuleAction`, `ListAutomationRulesQuery` | `automation_create_rule` |
| `Workflows` | `PublishWorkflowDefinitionAction`, `StartWorkflowInstanceAction`, `CompleteApprovalTaskAction` | `workflows_start_instance`, `workflows_complete_approval` |

```mermaid
flowchart TD
  EV["Событие core.entity.*.v1 · из outbox"] --> SEL["Automation · выбор правил стадии или доски"]
  SEL --> B1{"Рубеж 1 · causation_depth не больше 8"}
  B1 -->|"нет"| X1["automation.causation_depth_exceeded · аудит"]
  B1 -->|"да"| B2{"Рубеж 2 · rule и entity_ref нет в trail"}
  B2 -->|"повтор"| X2["automation.causation_cycle_detected"]
  B2 -->|"нет"| B3{"Рубеж 3 · не эхо собственного robot"}
  B3 -->|"эхо"| X3["тихий пропуск"]
  B3 -->|"нет"| B4{"Рубеж 4 · token bucket на сущность"}
  B4 -->|"превышен"| X4["automation.rate_limited"]
  B4 -->|"ok"| ACT["Действие через OperationPipeline · actor robot · depth плюс 1"]
  ACT --> B5["Рубеж 5 · счётчик 1-2 · предохранитель аккаунта"]
  ACT -->|"start_workflow"| WS["WorkflowStarter"]
  WS --> DAG["Workflows · DagEngineRuntime"]
  DAG --> N1["approval · человек"]
  DAG --> N2["parallel_split и join all, any, quorum"]
  DAG --> N3["timer и action через outbox"]
  DAG -. "шов WorkflowRuntime" .-> TMP["TemporalWorkflowRuntime"]
  ACT --> EV2["Новое событие · causation_depth плюс 1"]
  EV2 --> EV
```

### 6.6. Отвергнутые альтернативы

| Альтернатива | Причина отказа |
|---|---|
| Единый BPMN-движок на всё | Высокие задержки на простых стадийных роботах |
| Полный BPMN 2.0 | Избыточная сложность валидатора и UI |
| Внедрение Temporal с первого дня | Лишняя операционная поверхность при достаточности `DagEngineRuntime` |
| Встраивание роботов в `Boards` | Нарушает принцип «1 схема = 1 владелец» и отрывает смарт-процессы |
| Только лимит глубины без `trail` и rate limit | Не ловит короткие циклы за 2–3 шага и шторм на одной сущности |
| Синхронное исполнение роботов в HTTP-запросе | Блокирует пользователя и смешивает внешние вебхуки с `Tx1` (S04) |

### 6.7. Критерии приёмки

- [ ] `CausationDepthLimitTest`: пинг-понг правил → ровно 8 исполнений, 9-е отклонено с `automation.causation_depth_exceeded`.
- [ ] `CausationCycleDetectedTest`: цикл A → B → A остановлен на 3-м шаге.
- [ ] `SelfEchoSuppressionTest` и `NoOpWriteNoEventTest`: эхо и пустая перезапись не порождают цикл.
- [ ] `RuleRateLimitTest`: 21-е срабатывание в минуту на одну сущность → `automation.rate_limited`.
- [ ] `LoopCircuitBreakerTest`: срабатывание рубежа 5 переводит правила в `suspended_loop_suspected` и отправляет уведомление.
- [ ] `RobotsOnAllBoardsTest`: роботы работают на досках проекта, спринта, «Моего плана» и смарт-процесса.
- [ ] `WebhookOutsideTxTest` (S04): `call_webhook` исполняется только outbox-воркером.
- [ ] `DagAcyclicityPublishTest`: циклическое определение → `workflows.definition_cyclic`.
- [ ] `DagJoinSemanticsTest`: `all`, `any`, `quorum 2-of-3`, включая отмену лишних веток.
- [ ] `WorkflowVersionPinningTest`: публикация v2 не затрагивает живые экземпляры v1.
- [ ] `WorkflowRuntimeContractTest`: проходит на `DagEngineRuntime`, контракт переносим на Temporal.
- [ ] Deptrac: `Automation` зависит от `Workflows` исключительно через `WorkflowStarter`.

---

## 7. ADR-N39 — Инвариант машины состояний мест при даунгрейде: криптопривязка `custody_proof` к `pool_epoch` и адресный `read_only_excess`

**Статус:** принято. **Связи:** N20, N21, N23, S02, S08, S11, S12.

### 7.1. Контекст и проблема ранней модели

При даунгрейде квоты (например, `10 -> 5`) в разреженных пулах, где ранее уже происходили отзывы и переназначения, возникают два критических дефекта при наивной реализации:

1. **Хрупкая проверка `seat_ordinal <= purchased_seats`.** После отзыва ранних сотрудников с номерами 1..5 у оставшихся 5 оплаченных сотрудников номера равны `6..10`. Проверка `seat_ordinal <= 5` ошибочно блокирует абсолютно легитимные оплаченные места.
2. **Риск replay отозванной строки и массовая блокировка пула.** Если `custody_proof` не привязан к `pool_epoch`, старую подписанную строку можно повторно активировать после отзыва; а если на 14-й день просрочки блокировать весь слот вместо избыточных назначений, страдают оплаченные `active` места.

### 7.2. Решение — канонические инварианты

1. **Отказ от проверки `seat_ordinal <= purchased_seats`.** Поле `seat_ordinal` в `access.acc_app_seat_assignments` является исключительно детерминированным тай-брейкером порядка вытеснения (`ORDER BY is_pinned DESC, seat_ordinal ASC, id ASC`), а не границей валидности активного места.
2. **Криптопривязка `custody_proof` к `pool_epoch`.** Подпись Ed25519 `custody_proof` связывает кортеж **`(account_id, slot_key, user_id, assignment_id, pool_epoch)`**. Отзыв любого места или перенос в слоте инкрементирует `pool_epoch` в `access.acc_seat_pool_caps`, делая невозможным replay старой строки со старым `pool_epoch`.
3. **Адресный `read_only_excess` на 14-й день.** По истечении `grace_ends_at` статус `read_only_excess` выставляется **только** избыточным назначениям (с рангом `rn > purchased_seats`). Оплаченные места с `rn <= purchased_seats` остаются `active` и продолжают полноценно работать.
4. **Согласованность со схемой `EntitlementSnapshot v2`.** Снапшот передаёт `slots`, `stale_until`, `grace_excess_seats`, `pool_epoch` и состояния пула `active` / `grace_over_quota` / `over_quota_enforced` / `suspended_unpaid`.

### 7.3. Критерии приёмки

- [ ] `SparseOrdinalDowngradeTest`: выданы места 1..10, затем места 1..5 отозваны (остались `seat_ordinal` 6..10), после чего выполнен даунгрейд `purchased_seats = 5` → все 5 оставшихся мест с `seat_ordinal` 6..10 остаются `active` без перехода в `grace_over_quota` или `read_only_excess`.
- [ ] `CustodyProofEpochReplayBlockedTest`: попытка восстановить/подставить отозванную строку `acc_app_seat_assignments` с прежним `custody_proof` и устаревшим `pool_epoch` отклоняется верификатором (`custody_proof` не сходится с текущим `pool_epoch` и/или `assignment_id`).
- [ ] `SelectiveReadOnlyExcessDay14Test`: при 10 активных местах и даунгрейде до 5 на 14-й день просрочки ровно 5 мест получают `read_only_excess`, а ровно 5 оплаченных мест продолжают исполнять мутирующие `*Action` со статусом `active`.

---

## 8. Трассировка правил S00–S21, закрытых конфликтов и финальный гейт

### 8.1. Трассировка правил `S01..S21`

| Правило | N20 | N21 | N22 | N23 | N24 | N25 | N39 |
|---|---|---|---|---|---|---|---|
| S01 неблокирующие блокировки и fence повторов | | `lock_timeout`, `ON CONFLICT DO SELECT` | | `lock_timeout` | | `SKIP LOCKED` | |
| S02 JCS RFC 8785, отказ от дублей ключей | снапшот v2, `custody_proof` | `request_hash` | `quote_jcs_hash` | | `contract_hash` | `definition_jcs` | кортеж `custody_proof` |
| S03 монотонные дедлайны, `#[\NoDiscard]` | | Wire дедлайн | калькулятор, `quote` | | | `WorkflowRuntime` | |
| S04 I/O вне транзакций БД | | `Tx1a` → Wire → `Tx1b` | checkout `Commerz`/`Billium` | | факты | вебхуки | |
| S05 намерение до эффекта, сверка по `operation_id` | | intent + outbox | `bil_checkouts` | | `int_federated_facts` | журнал исполнения | |
| S06 fencing воркеров, сохранение `uncertain` | | `SeatCustodyReconciler` | | `EnforceSeatQuotaAction` | `uncertain` факты | планировщик | |
| S07 фиксированные роли PG 19 | роли `crm_core_*` | | | | 0 `CREATE` у runtime/worker | | |
| S08 `tenant_binding`, GUC, `InitPlan` RLS | 4 политики `InitPlan` | | `bil_price_quotes` | | `int_federated_facts` | `wf_*` | RLS на `acc_app_seat_assignments` |
| S09 без сессионных `pg_advisory_lock` | | блокировка строк пула | | блокировка строки пула | | | |
| S11 fail-closed | `stale_until` | | | | `SiblingSsoDelegation` | | запрет replay старой эпохи |
| S12 удержание данных до custody/PITR | | | | 0 `DELETE` при даунгрейде | | | сохранность оплаченных и данных |
| S13 сравнение с N−1 | контракт снапшота | Wire контракты | `billing.*` | | `AiFinaExportPort` | | |
| S16 OCI-аттестации | | | | | `federated_shell_mfe` + SRI | | |
| S17 нейтральное шасси | `TariffGate` в `sdk` | | | | `aifina` вне шасси | JSON-предикаты без SQL | |
| S18 бенчмарки | верификация снапшота | p99 `reserve-seat` | пропускная способность | | | p99 планировщика | |
| S21 0 вендорных миграций | | | `Tariffler`, `Commerz`, `Billium`, `ControLLM` | | | | |

### 8.2. Закрытие конфликтов реестра

| Конфликт | Решение в Кластере 05 |
|---|---|
| **CF-11** (три таблицы мест) | N20, N21, N39 → единственная tenant-таблица `access.acc_app_seat_assignments` + `access.acc_seat_pool_caps`; инсталляции отдельно в `mod.installed_apps` |
| **CF-12** (подслоты и ключи фич) | §0.1, N20 → плоский `app:construction_external`, слоты `plan:base` и `(app\|addon\|pack):<slug>`, раздельные карты `features` (`*.enabled`) и `limits` (`*.(limit\|days)`) |
| **CF-22** (бан `aifina` vs шов под отдельно разрабатываемую `iFina`) | N24 → в `Phase 00..11` закладывается 100% готовый шов (`FederatedModuleContract`, `AppPlacements` `federated_shell_mfe`, `app:accounting` в статусе `reserved_seam`, N−1 `AiFinaExportPort::pull()/acknowledge()` в `Billing`, `FederatedMcpNamespaceMount` на mock-провайдере); живая стыковка с `iFina` — отдельный трек после её разработки |

### 8.3. Финальная проверка кластера

```bash
FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate.json
```

Условие приёмки: зелёное прохождение всех 12 шагов `gate`, 100% исполнение всех обнаруженных `*Test.php`, 0 skipped и 0 incomplete (S13, S18, ADR-N35).
