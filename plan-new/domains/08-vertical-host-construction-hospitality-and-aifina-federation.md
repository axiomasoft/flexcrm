# Доменная книга 08: `VerticalHost`, эталонные нативные вертикали `Construction` и `Hospitality` и федеративная интеграция `iFina` (`aifina`) (`domains/08-vertical-host-construction-hospitality-and-aifina-federation.md`)

> **Статус:** Каноническая доменная спецификация · **100% соответствие конституции [`plan-new/DECISIONS.md`](../DECISIONS.md)** и корневой спецификации [`plan-new/04-MODULAR-TARIFFS-ACCESS-SEATS-AND-VERTICALS.md`](../04-MODULAR-TARIFFS-ACCESS-SEATS-AND-VERTICALS.md) (`ADR-N01..N04`, `ADR-N07..N09`, `ADR-N11..N12`, `ADR-N16..N24`, `ADR-N30..N32`, `ADR-N34..N35`; закрытие конфликтов `CF-01..CF-12`, `CF-14`, `CF-19`, `CF-22`).
> **Область владения:**
> - Платформенный модуль **`modules/crm/VerticalHost`** (`FlexCrm\Modules\VerticalHost\`, `flexcrm/mod-vertical-host`, PG-схемы `mod` и `integration` в части федеративных связей `aifina_*`);
> - Эталонная нативная вертикаль **`modules/verticals/Construction`** (`FlexCrm\Verticals\Construction\`, `flexcrm/vertical-construction`, PG-схема `vert_construction`, префикс `cns_*`, слоты `app:construction` + `app:construction_external`);
> - Проектировочный контур нативной вертикали **`modules/verticals/Hospitality`** (`FlexCrm\Verticals\Hospitality\`, `flexcrm/vertical-hospitality`, PG-схема `vert_hospitality`, префикс `htl_*`, слот `app:hospitality`);
> - Федеративный 1st-party sibling-модуль **`iFina`** (тех. slug **`aifina`**, `app_code: axiomasoft.aifina`, `trust_tier: first_party_sibling`, слот `app:accounting`, собственная изолированная БД PostgreSQL `iFina`).
>
> **Незыблемые инварианты (`S00–S18`, `S21`):** **0 runtime DDL** · **0 `Vertical -> Vertical` и `Core -> Vertical` импортов** · **0 cross-schema FK** · **0 `float`/`money` в деньгах и объёмах** · **0 прямых коннектов к БД `iFina`** · **0 вендорных миграций (`S21`)** · единственная tenant-таблица мест **`access.acc_app_seat_assignments`** (`CF-11`) · строго префикс GUC **`flexcrm.*`** · строго **4+4 `InitPlan` `FORCE RLS`** на `vert_<slug>.*` и **4 `InitPlan` `FORCE RLS`** на `mod.*` / `integration.*` · Wire-заголовки строго **`FlexCrm-*`** без `X-` · MCP-инструменты строго **`^(?!mcp__)[a-z][a-z0-9_]{2,63}$`** (0 точек).

---

## Оглавление

1. [Архитектура `modules/crm/VerticalHost`](#1-архитектура-modulescrmverticalhost)
   - [1.1. Трёхуровневая модель расширяемости и `app-manifest.v2`](#11-трёхуровневая-модель-расширяемости-и-app-manifestv2)
   - [1.2. Композиция с `Packman`, 0 runtime DDL и 0 `Vertical -> Vertical` импортов](#12-композиция-с-packman-0-runtime-ddl-и-0-vertical---vertical-импортов)
   - [1.3. Схема PG 19 `mod.*` (`mod.installed_apps`, `mod.seeded_artifacts`, `mod.lifecycle_events`) и 4+4 `InitPlan` RLS](#13-схема-pg-19-mod-modinstalled_apps-modseeded_artifacts-modlifecycle_events-и-44-initplan-rls)
   - [1.4. Сквозная автопроводка в 10 контуров ядра и каноническое событие `core.finance.document_ready.v1`](#14-сквозная-автопроводка-в-10-контуров-ядра-и-каноническое-событие-corefinancedocument_readyv1)
   - [1.5. Структура папок, классов и операций `modules/crm/VerticalHost`](#15-структура-папок-классов-и-операций-modulescrmverticalhost)
2. [Эталонная нативная вертикаль `modules/verticals/Construction` и контур `Hospitality`](#2-эталонная-нативная-вертикаль-modulesverticalsconstruction-и-контур-hospitality)
   - [2.1. Полная структура папок и классов `modules/verticals/Construction`](#21-полная-структура-папок-и-классов-modulesverticalsconstruction)
   - [2.2. Полная схема PG 19 `vert_construction` (`cns_*`) и 4+4 `InitPlan` RLS](#22-полная-схема-pg-19-vert_construction-cns_-и-44-initplan-rls)
   - [2.3. Операции `Construction`: объекты, сметы 421/пр, наряды, акты КС-2/КС-3 и внешние подрядчики (`app:construction_external`)](#23-операции-construction-объекты-сметы-421пр-наряды-акты-кс-2кс-3-и-внешние-подрядчики-appconstruction_external)
   - [2.4. Проектировочный контур `modules/verticals/Hospitality` (`vert_hospitality`, `WITHOUT OVERLAPS`, шахматка и тарифы)](#24-проектировочный-контур-modulesverticalshospitality-vert_hospitality-without-overlaps-шахматка-и-тарифы)
3. [Бесшовная федеративная интеграция `iFina` (`aifina`, `trust_tier: first_party_sibling`, слот `app:accounting`)](#3-бесшовная-федеративная-интеграция-ifina-aifina-trust_tier-first_party_sibling-слот-appaccounting)
   - [3.1. Архитектура изоляции БД, единый манифест `axiomasoft.aifina` и `FederatedModule`](#31-архитектура-изоляции-бд-единый-манифест-axiomasoftaifina-и-federatedmodule)
   - [3.2. Единый SSO, делегация активной роли/компании и мгновенный отзыв](#32-единый-sso-делегация-активной-роликомпании-и-мгновенный-отзыв)
   - [3.3. Встраивание UI через `AppPlacements` в сделки, контрагентов, акты КС-2 и глобальное меню](#33-встраивание-ui-через-appplacements-в-сделки-контрагентов-акты-кс-2-и-глобальное-меню)
   - [3.4. Сопоставление внешних `EntityRef` (`aifina.invoice`, `aifina.act_reconciliation`, `aifina.posting_journal`)](#34-сопоставление-внешних-entityref-aifinainvoice-aifinaact_reconciliation-aifinaposting_journal)
   - [3.5. Сохранение N−1 `AiFinaExportPort` (pull/ack курсора сч. 62) и двусторонняя сверка без повторных проводок](#35-сохранение-n1-aifinaexportport-pullack-курсора-сч-62-и-двусторонняя-сверка-без-повторных-проводок)
   - [3.6. Закреплённые федеративные MCP-инструменты `aifina_*`](#36-закреплённые-федеративные-mcp-инструменты-aifina_)
4. [Матрица верификации, `VerticalComplianceSuite` и CI-гейты](#4-матрица-верификации-verticalcompliancesuite-и-ci-гейты)

---

## 1. Архитектура `modules/crm/VerticalHost`

`VerticalHost` — это платформенный хост-модуль клетки `apps/crm`, который выступает единой точкой оркестрации для **всех трёх уровней расширяемости FlexCRM** (`blueprint_pack`, `native_vertical`, `external_app`). Модуль инкапсулирует адаптацию к вендорному движку `axiomasoft/packman-modules` + `axiomasoft/packman-panels`, управление жизненным циклом инсталляций в схеме `mod`, разрешение UI-слотов `AppPlacements`, AOT-компиляцию манифестов и федеративный шлюз для sibling-приложений (`iFina`).

### 1.1. Трёхуровневая модель расширяемости и `app-manifest.v2`

Все отраслевые решения, шаблоны и внешние приложения описываются единым каноническим контрактом **`contracts/_shared/app-manifest.v2.schema.json`** (`manifest_schema_version = "2.0"`).

```mermaid
flowchart TB
    MANIFEST["app-manifest.v2.schema.json<br/>(единый AOT/Marketplace манифест)"]

    subgraph T1["Tier 1: blueprint_pack (0 PHP · 0 DDL)"]
        BP["JSON-пакет: SmartProcesses +<br/>воронки Boards + роботы Automation +<br/>шаблоны Typst .typ"]
        BP_DB[("smart_process.*<br/>leakproof slots")]
        BP --> BP_DB
    end

    subgraph T2["Tier 2: native_vertical (1st-Party PHP 8.6 · 0 runtime DDL)"]
        NV["modules/verticals/Construction<br/>modules/verticals/Hospitality<br/>modules/verticals/Accounting"]
        NV_DB[("vert_<slug>.* в Golden Template<br/>4+4 FORCE RLS · 0 cross-schema FK")]
        NV --> NV_DB
    end

    subgraph T3["Tier 3: external_app (3A first_party_sibling · 3B verified_partner)"]
        EXT["iFina (slug: aifina, слот app:accounting)<br/>+ будущие verified_partner приложения"]
        EXT_DB[("Собственная изолированная БД iFina<br/>0 прямых коннектов · Proxyma mTLS+HMAC")]
        EXT --> EXT_DB
    end

    MANIFEST --> T1 & T2 & T3

    subgraph VH["modules/crm/VerticalHost (apps/crm)"]
        REG["AOT VerticalRegistry<br/>(bootstrap/cache/verticals.php)"]
        LIFE["AppLifecycleService<br/>(mod.installed_apps · 3-way SHA-256)"]
        PACK["PackmanVerticalAdapter<br/>(композиция, 0 extends)"]
        PL["PlacementResolver<br/>(Install ∩ Tariff ∩ AppSeat ∩ Role ∩ Target)"]
        SSO["SiblingSsoDelegationService<br/>(OAuth 2.1 + RFC 8707 + Ed25519)"]
    end

    T1 & T2 & T3 --> REG & LIFE & PL
    T2 --> PACK
    T3 --> SSO
```

#### Критерий выбора и эскалации между уровнями

| Критерий | Tier 1: `blueprint_pack` | Tier 2: `native_vertical` | Tier 3A: `first_party_sibling` (`iFina`) | Tier 3B: `verified_partner` |
|---|---|---|---|---|
| **Код в `apps/crm`** | **0 строк PHP** | `modules/verticals/<Vertical>` (`FlexCrm\Verticals\*`) | Только декларативный дескриптор `FederatedModule` + шлюз в `VerticalHost` | Только манифест в `Marketplace` + `Proxyma` egress |
| **Схема / БД** | `smart_process.*` в `acc_<hex>` | Выделенная схема `vert_<slug>` в `acc_<hex>` (в Golden Template) | **Собственная БД `iFina`** (изолированный кластер PG) | Внешняя БД партнёра за `Proxyma` |
| **Runtime DDL** | **0** | **0** (только сидинг метаданных) | **0** | **0** |
| **Основание для эскалации** | Базовый уровень: карточки, Канбан, роботы, согласования, Typst | Требуется хотя бы 1 из 3: (1) PG 19 constraints (`WITHOUT OVERLAPS`, `EXCLUDE USING gist`, `ltree`, ledger); (2) тяжёлые доменные валидаторы (`421/пр` в `bwrap`, ФНС XML `691@`/`970@`); (3) портал `per_seat_standalone` (`assigned_object`) или высокоплотный UI-холст | Автономный крупный 1st-party продукт со своей Главной книгой/СУБД, встраиваемый под единую оболочку и единый счёт `OrderGroup #1` | Внешний независимый вендор с OAuth 2.1 + RFC 8707, `OrderGroup #2..N` и политикой `always_confirm` в MCP |
| **Слоты лицензирования** | `plan:base` или `app:<slug>` | `app:<slug>` (`per_seat_subset`) + опционально `app:<slug>_external` (`per_seat_standalone`) | `app:accounting` (`hybrid_base_plus_seats`) | `app:<partner_slug>` |

#### Обязательные инварианты валидации `app-manifest.v2.json` на этапе сборки (`ManifestCompiler`)
1. `licensing.owner_bypass_forbidden === true` — владелец аккаунта **никогда** не обходит `AppSeat` (`CF-11`, `ADR-N21`).
2. Для `delivery_tier === 'native_vertical'`: обязательны блоки `database` (`schema_name ~ ^vert_[a-z][a-z0-9_]{1,30}$`, `rls_posture === 'enable_force_rls_4_permissive_4_restrictive'`, `zero_runtime_ddl === true`), `php_entrypoints` (`composition_over_inheritance === true`) и `rest_prefix` (`^/api/v1/apps/[a-z][a-z0-9-]{1,30}$`).
3. Для `delivery_tier === 'external_app'`: обязателен блок `external_runtime` (`auth_strategy`, `webhook_endpoint_profile`, `pii_policy`, `external_mcp` с `transport === 'streamable_http'` и `pinned_tools`, где каждый тул имеет `schema_sha256` и имя `^(?!mcp__)[a-z][a-z0-9_]{2,63}$`).
4. Все `permissions.catalog[*].key` строго 3-сегментные `<module>.<resource>.<action>`, все `entity_types[*].type_key` строго `<slug>.<entity>` **без** утечки технического префикса `vert_` или `cns_`.

---

### 1.2. Композиция с `Packman`, 0 runtime DDL и 0 `Vertical -> Vertical` импортов

#### Строгая композиция поверх `axiomasoft/packman-*` (0 `extends`)
Нативная вертикаль реализует **чистый без-I/O контракт Ring 1** `FlexCrm\Sdk\Verticals\VerticalModule` и не имеет права наследоваться ни от `Packman\*`, ни от хостовых классов `FlexCrm\Modules\*`. Всю стыковку с реальным вендорным SPI выполняет единый адаптер композиции `FlexCrm\Modules\VerticalHost\Infrastructure\Packman\PackmanVerticalAdapter`:

| Реальный вендорный SPI (`Packman\*`) | Делегирование из `PackmanVerticalAdapter` | Гарантия |
|---|---|---|
| `Packman\Modules\Contracts\Definition\ModuleRegistrar` | Регистрирует AOT-дескрипторы из `bootstrap/cache/verticals.php` | 0 сканирования ФС в рантайме (`~0.37 мс` в OPcache) |
| `Packman\Modules\Contracts\Lifecycle\ModuleActivationGate` | Проверяет `TariffGate::snapshot()` + `mod.installed_apps` + `entitlements.apps.manage` | Fail-closed при отсутствии слота `app:<slug>` |
| `Packman\Modules\Contracts\Lifecycle\EnableHook` / `UpgradeHook` | Делегирует в `VerticalLifecycleHook` (3-way SHA-256 сидинг в `mod.seeded_artifacts`) | **0 DDL** (`CREATE`/`ALTER`/`DROP` физически невозможны под ролью `crm_core_runtime`) |
| `Packman\Modules\Contracts\Lifecycle\DisableHook` / `PurgeHook` | Перевод в `suspended_readonly` / экспорт архива S3 / проверка `inspectPurgeBlockers()` | Защита первички 402-ФЗ (5 лет) и ПДн 152-ФЗ (`S12`) |
| `Packman\Modules\Contracts\Entities\EntityRegistryHook` | Регистрирует `VerticalEntityTypeContributor` во всех 10 контурах ядра | 0 правок в `Access`, `DocumentVault`, `EntityDiscussions` |
| `Packman\Panels\Contracts\Registry\PanelPlugin` + `PanelAdmissionGate` | Монтирует `native_packman_panel` через `PlacementResolver` | Скрытие панелей у сотрудников без личного `AppSeat` |

#### Механизм Zero Runtime DDL
1. Все таблицы каждой нативной вертикали (`vert_construction.*`, `vert_hospitality.*`, `vert_accounting.*`) упакованы в offline SchemaSet `vert-<slug>` и зарегистрированы в топологическом DAG **`architecture/manifests/tenant-migrations.json`** (`ADR-N34`).
2. При деплое релиза мигратор (`crm_core_migrator`) раскатывает пустые схемы `vert_<slug>` в Golden Template и во все существующие БД `acc_<hex>` (с записью в `meta.schema_migrations`).
3. Подключение вертикали клиентом (`InstallAppAction`) работает под непривилегированной ролью `crm_core_runtime` (не имеет прав `CREATE` на БД/схемы) и выполняет **только DML**:
   - переводит запись в `mod.installed_apps` (`available -> provisioning_seed -> active`);
   - запускает идемпотентный 3-way SHA-256 сидинг ролевых пресетов (`TenantPermissionCatalogSynchronizer`), дефолтных представлений (`SavedViews`), шаблонов Typst и настроек (`CoreSettings`) с фиксацией контрольных сумм в `mod.seeded_artifacts`.
4. При обновлении версии вертикали (`UpgradeAppAction`) сравниваются `vendor_payload_sha256` и `current_payload_sha256`: неизменённые клиентом артефакты обновляются автоматически, кастомизированные сохраняются неприкосновенными (права `RiskClass::Critical` никогда не добавляются молча в существующие роли).

#### Жёсткие статические барьеры изоляции (`0 Vertical -> Vertical` и `0 Core -> Vertical`)
- **Deptrac 3.0** (`--report-uncovered --fail-on-uncovered`):
  - Слой `Vertical:Construction` видит **только** `Packages:Kernel`, `Packages:Sdk`, и публичные контракты Ring 1 (`FlexCrm\Sdk\*`).
  - Запрещены любые зависимости `Vertical:<A> -> Vertical:<B>`, `Modules:* -> Vertical:*` (за исключением `VerticalHost`, который читает только `FlexCrm\Sdk\Verticals\VerticalModule` через DI-тег контейнера).
- **PHPStan L8/L9 (`ForbidVerticalInheritanceAndCrossImportRule` `->nonIgnorable()`):**
  - Запрещает `extends` от любого класса `Packman\*` или `FlexCrm\Modules\*` внутри `modules/verticals/**`;
  - Запрещает любые строковые литералы `'cns_object'`, `'vertical_object'`, `'vertical_record'`, `'cns.*'` внутри `modules/crm/**`, `modules/files/**`, `modules/messenger/**`, `modules/feed/**`, `modules/ai/**`.
- **Единственный канал межвертикального и финансового обмена:** канонические Outbox-события уровня Ring 1 (в частности, **`core.finance.document_ready.v1`**) и универсальные контракты `EntityAuthority` / `Relations`.

---

### 1.3. Схема PG 19 `mod.*` (`mod.installed_apps`, `mod.seeded_artifacts`, `mod.lifecycle_events`) и 4+4 `InitPlan` RLS

> **Критичное правило (`CF-11`):** Схема `mod` хранит **только** жизненный цикл инсталляций приложений/вертикалей, сидированные артефакты и журнал переходов. Пофамильные назначения лицензий хранятся **исключительно** в единой таблице **`access.acc_app_seat_assignments`** (`access.acc_seat_pool_caps`). Создание таблиц `mod.app_seat_assignments` или `org.mod_vertical_seat_assignments` запрещено.

```sql
-- =============================================================================
-- TENANT DATA PLANE (DB: acc_<hex>, schema: mod, owner: crm_core_owner, runtime: crm_core_runtime)
-- 0 cross-schema FK · 4 InitPlan FORCE RLS policies · GUC строго flexcrm.*
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS mod;

CREATE TABLE mod.installed_apps (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    app_code                text COLLATE "C" NOT NULL
        CHECK (app_code ~ '^[a-z][a-z0-9_]{1,31}\.[a-z][a-z0-9_]{1,47}$'),
    slug                    text COLLATE "C" NOT NULL
        CHECK (slug ~ '^[a-z][a-z0-9_]{1,30}$'),
    delivery_tier           text COLLATE "C" NOT NULL
        CHECK (delivery_tier IN ('blueprint_pack', 'native_vertical', 'external_app')),
    trust_tier              text COLLATE "C" NOT NULL
        CHECK (trust_tier IN ('first_party_native', 'first_party_sibling', 'verified_partner')),
    tariff_slot             text COLLATE "C" NOT NULL
        CHECK (tariff_slot ~ '^(plan:base|app:[a-z0-9_]{2,31})$'),
    companion_external_slot text COLLATE "C"
        CHECK (companion_external_slot IS NULL OR companion_external_slot ~ '^app:[a-z0-9_]{2,31}_external$'),
    lifecycle_state         text COLLATE "C" NOT NULL DEFAULT 'available'
        CHECK (lifecycle_state IN (
            'available', 'provisioning_seed', 'active',
            'grace_over_quota', 'suspended_readonly',
            'offboarding_export', 'archived_pending_purge', 'purged'
        )),
    installed_version       text COLLATE "C" NOT NULL,
    seed_checksum_sha256    char(64) NOT NULL,
    service_principal_id    uuid,                    -- для external_app (без FK в access)
    webhook_secret_enc      bytea,                   -- XChaCha20-Poly1305 PAE, для external_app
    webhook_prev_secret_enc bytea,                   -- dual-window rotation секрета Standard Webhooks 1.0
    webhook_secret_kid      text COLLATE "C",
    offboard_archive_s3_uri text,
    purge_eligible_after    timestamptz,             -- минимальная дата с учётом 402-ФЗ/323-ФЗ
    manifest_snapshot       jsonb NOT NULL,          -- канонический снимок app-manifest.v2
    installed_by            uuid NOT NULL,
    installed_at            timestamptz NOT NULL DEFAULT now(),
    updated_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, app_code),
    UNIQUE (account_id, slug)
);

CREATE INDEX idx_mod_installed_apps_active_lookup
    ON mod.installed_apps (account_id, lifecycle_state, tariff_slot)
    INCLUDE (slug, delivery_tier, trust_tier, installed_version);

CREATE TABLE mod.seeded_artifacts (
    id                     uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id             uuid NOT NULL,
    installed_app_id       uuid NOT NULL REFERENCES mod.installed_apps(id) ON DELETE CASCADE,
    artifact_kind          text COLLATE "C" NOT NULL
        CHECK (artifact_kind IN (
            'role_preset', 'saved_view', 'smart_process', 'board_pipeline',
            'automation_rule', 'typst_template', 'settings_defaults', 'placement_binding'
        )),
    artifact_key           text COLLATE "C" NOT NULL,
    target_entity_ref      text COLLATE "C",         -- напр. 'views.saved_view:<uuid>' (0 cross-schema FK)
    vendor_version         text COLLATE "C" NOT NULL,
    vendor_payload_sha256  char(64) NOT NULL,        -- эталон поставщика на момент сидинга
    current_payload_sha256 char(64) NOT NULL,        -- текущее состояние у клиента (3-way merge)
    is_user_customized     boolean GENERATED ALWAYS AS (vendor_payload_sha256 <> current_payload_sha256) STORED,
    synced_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, installed_app_id, artifact_kind, artifact_key)
);

CREATE TABLE mod.lifecycle_events (
    id                uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id        uuid NOT NULL,
    installed_app_id  uuid NOT NULL REFERENCES mod.installed_apps(id) ON DELETE RESTRICT,
    from_state        text COLLATE "C" NOT NULL,
    to_state          text COLLATE "C" NOT NULL,
    operation_id      uuid NOT NULL,
    idempotency_key   text COLLATE "C" NOT NULL,
    actor_id          uuid NOT NULL,
    reason_code       text COLLATE "C" NOT NULL,
    details_json      jsonb NOT NULL DEFAULT '{}'::jsonb,
    occurred_at       timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, idempotency_key)
);

CREATE INDEX idx_mod_lifecycle_events_app_time
    ON mod.lifecycle_events (account_id, installed_app_id, occurred_at DESC);

-- 4 раздельные InitPlan FORCE RLS политики на каждой таблице схемы mod
DO $$
DECLARE
    tbl text;
BEGIN
    FOREACH tbl IN ARRAY ARRAY['installed_apps', 'seeded_artifacts', 'lifecycle_events'] LOOP
        EXECUTE format('ALTER TABLE mod.%I ENABLE ROW LEVEL SECURITY', tbl);
        EXECUTE format('ALTER TABLE mod.%I FORCE ROW LEVEL SECURITY', tbl);

        EXECUTE format(
            'CREATE POLICY p_mod_%1$s_sel ON mod.%1$I AS PERMISSIVE FOR SELECT TO crm_core_runtime
             USING (account_id = (SELECT access.ctx_account_id()))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_mod_%1$s_ins ON mod.%1$I AS PERMISSIVE FOR INSERT TO crm_core_runtime
             WITH CHECK (account_id = (SELECT access.ctx_account_id()))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_mod_%1$s_upd ON mod.%1$I AS PERMISSIVE FOR UPDATE TO crm_core_runtime
             USING (account_id = (SELECT access.ctx_account_id()))
             WITH CHECK (account_id = (SELECT access.ctx_account_id()))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_mod_%1$s_del ON mod.%1$I AS PERMISSIVE FOR DELETE TO crm_core_runtime
             USING (account_id = (SELECT access.ctx_account_id()))', tbl
        );
    END LOOP;
END $$;

REVOKE ALL ON SCHEMA mod FROM PUBLIC;
REVOKE ALL ON mod.installed_apps, mod.seeded_artifacts, mod.lifecycle_events FROM PUBLIC;
GRANT USAGE ON SCHEMA mod TO crm_core_runtime, crm_core_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON mod.installed_apps, mod.seeded_artifacts TO crm_core_runtime;
GRANT SELECT, INSERT ON mod.lifecycle_events TO crm_core_runtime;
GRANT SELECT, UPDATE ON mod.installed_apps TO crm_core_worker;
GRANT SELECT, INSERT ON mod.lifecycle_events TO crm_core_worker;
```

#### Автомат жизненного цикла инсталляции (0 удалённых данных при даунгрейде)
```mermaid
stateDiagram-v2
    [*] --> available
    available --> provisioning_seed: InstallAppAction<br/>(проверка TariffGate + 3-way seed, 0 DDL)
    provisioning_seed --> active: Сидинг завершён
    active --> grace_over_quota: Даунгрейд мест (14 дней грейс,<br/>0 потерянных данных)
    grace_over_quota --> active: Самоисцеление храповика<br/>(grace_excess_seats = 0)
    grace_over_quota --> suspended_readonly: Истекли 14д при purchased_seats = 0<br/>или неоплата
    active --> suspended_readonly: DisableAppAction / Billing suspended
    suspended_readonly --> active: Re-enable / Оплата
    suspended_readonly --> offboarding_export: StartOffboardExportAction<br/>(выгрузка архива в S3)
    offboarding_export --> archived_pending_purge: Архив готов +<br/>расчёт purge_eligible_after (402-ФЗ)
    archived_pending_purge --> purged: PurgeAppDataJob<br/>(inspectPurgeBlockers() == 0 + PITR S12)
```

#### Обязательный паттерн 4+4 `InitPlan` RLS для всех таблиц `vert_<slug>.*`
В фазе `Tx1` `FlexCrmGucTransactionInitializer` на основе верифицированного `TariffGate` + `access.acc_app_seat_assignments` + `mod.installed_apps` выставляет локальные GUC:
- `flexcrm.read_verticals` — CSV-список slug вертикалей, где у актора есть право чтения (включая состояния `active`, `grace_over_quota`, `read_only_over_quota`, `suspended_readonly`);
- `flexcrm.write_verticals` — CSV-список slug вертикалей, где инсталляция в `active`/`grace_over_quota` И у актора есть не-заблокированное место (`status = 'active'`) соответствующего слота `app:<slug>` (или `app:<slug>_external`).

На **каждой** таблице схемы `vert_<slug>.*` действуют строго **8 политик** (генерируемых `RlsPolicyBuilder::applyVerticalPolicies()`):
- **4 `PERMISSIVE` политики** (`p_<tbl>_org_{sel,ins,upd,del}`): `account_id = (SELECT access.ctx_account_id()) AND company_id = ANY((SELECT access.ctx_visible_company_ids()))` (на `INSERT`: `company_id = (SELECT NULLIF(current_setting('flexcrm.active_company_id', true), '')::uuid)`).
- **4 `RESTRICTIVE` политики** (`r_<tbl>_vert_{sel,ins,upd,del}`):
  - `SELECT`: `'<slug>' = ANY((SELECT string_to_array(COALESCE(current_setting('flexcrm.read_verticals', true), ''), ',')))`;
  - `INSERT` / `UPDATE` / `DELETE`: `'<slug>' = ANY((SELECT string_to_array(COALESCE(current_setting('flexcrm.write_verticals', true), ''), ',')))`.

Это гарантирует, что даже ошибка на уровне PHP-репозитория или прямой SQL-запрос не сможет записать строку в `vert_<slug>.*` без активного `AppSeat` и без активной инсталляции.

---

### 1.4. Сквозная автопроводка в 10 контуров ядра и каноническое событие `core.finance.document_ready.v1`

#### 10 контуров автоматической интеграции (`VerticalEntityTypeContributor`)
При регистрации `VerticalEntityTypeContributor` (`FlexCrm\Sdk\Verticals\VerticalEntityTypeContributor`) с каноническим `EntityTypeKey` `<slug>.<entity>` (например, `construction.site`, `construction.ks2_act`, `hospitality.reservation`) `VerticalHost` автоматически подключает сущность во все 10 платформенных контуров без единой правки ядра:
1. **`EntityAuthority` (`apps/crm`)** — пакетные `entities.resolve_access_batch`, `entities.exists_batch`, `entities.get_summary_batch` (до 100 шт., уважение `WireDeadlineBudget >= 201ms` caller, анти-оракул `hidden == not_found`).
2. **`Vaulter` (`apps/files`)** — автосоздание корневой папки объекта по `DriveProfile` + синхронизация прав (`Principal-Group URN` + `files.entity_acl_mirrors`) + удержание `LegalHoldPolicy` (402-ФЗ).
3. **`Chatom` (`apps/messenger`)** — привязанный тред обсуждения (`DiscussionProfile`), отображение `RedactedEntityBadge` для коллег с `plan:base` без `AppSeat` (без утечки коммерческих/сметных полей), перевод подписок в `suspended_by_seat` при отзыве места без потери `last_read_message_id`.
4. **`SocKit` (`apps/feed`)** — публикация доменных событий активности в ленту сущности/проекта с фильтрацией по ACL.
5. **`Relations` (`apps/crm`)** — универсальные связи сущности вертикали со сделками (`sales.deal`), компаниями (`sales.company`), проектами (`projects.project`) и внешними `EntityRef` (`aifina.invoice`, `aifina.posting_journal`).
6. **`Tasks` (`apps/crm`)** — привязка задач и поручений к любому объекту вертикали.
7. **`Workflows / Approvals` (`apps/crm`)** — запуск графов согласования `DagEngine` (напр., маршрут подписания КС-2: Прораб → ПТО → ГИП → Финдир).
8. **`SavedViews` (`apps/crm`)** — пользовательские фильтры/колонки с 4-контурным FLS anti-oracle.
9. **`GlobalSearch` (`apps/crm`)** — анти-оракульная индексация в `access.entity_field_search_index` строго по `field_key = ANY($unmaskedReadableFields)`.
10. **`Audit` (`apps/feed`) + 152-ФЗ Privacy Orchestrator** — аудит мутаций и обработка права на удаление по `PrivacyRetentionSpec` (`cascade_delete` | `pseudonymize_pii_keep_ledger` | `immutable_statutory_hold`).

#### Каноническое кросс-вертикальное и финансовое событие `core.finance.document_ready.v1`
Единственный разрешённый способ передачи первичных коммерческих/отраслевых документов из `Construction` (КС-2/КС-3), `Hospitality` (фолио выезда), `Commerce` (счета/акты) и `Accounting` (УПД 5.03) в `Accounting` и/или федеративную **`iFina` (`aifina`)** — публикация канонического Outbox-события `core.finance.document_ready.v1` из Ring 1 (`packages/sdk`):

```php
<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Events\Finance;

use DateTimeImmutable;
use FlexCrm\Sdk\Entities\EntityRef;

enum FinanceDocumentKind: string
{
    case Ks2Act = 'ks2_act';
    case Ks3Certificate = 'ks3_certificate';
    case HospitalityFolio = 'hospitality_folio';
    case CommercialInvoice = 'commercial_invoice';
    case Upd503 = 'upd_503';
    case Ukd502Correction = 'ukd_502_correction';
    case CreditMemo = 'credit_memo';
}

enum VatRateCode: string
{
    case Exempt149_2_26 = 'vat_exempt_149_2_26';
    case Vat22 = 'vat_22';          // ОСНО с 01.01.2026 (425-ФЗ)
    case Vat10 = 'vat_10';
    case Vat0 = 'vat_0';
    case UsnNoVat = 'usn_no_vat';
    case UsnVat5 = 'usn_vat_5';
    case UsnVat7 = 'usn_vat_7';
}

final readonly class FinanceDocumentLineV1
{
    /**
     * Строго 0 float: деньги в целых минорных единицах (копейки), количества в decimal string numeric(18,6).
     */
    public function __construct(
        public int $lineNo,
        public string $itemCode,
        public string $description,
        public string $okeiUnitCode,         // напр. '055' (м2), '796' (шт), '356' (ч)
        public string $quantityFixed6,       // строка '^\-?[0-9]{1,12}\.[0-9]{6}$'
        public int $unitPriceNetMinor,       // копейки без НДС
        public int $netMinor,                // копейки без НДС
        public VatRateCode $vatRateCode,
        public int $vatMinor,                // копейки НДС (распределены по Гамильтону)
        public int $grossMinor,              // строго netMinor + vatMinor
        public ?string $costCenterCode = null,
        public ?string $analyticProjectRef = null, // напр. 'construction.site:<uuid>'
    ) {}
}

final readonly class FinanceDocumentReadyV1
{
    public const string EVENT_TYPE = 'core.finance.document_ready.v1';
    public const string SCHEMA_VERSION = '1.0';

    /**
     * @param non-empty-list<FinanceDocumentLineV1> $lines
     * @param list<EntityRef> $relatedEntityRefs
     */
    public function __construct(
        public string $operationId,                // UUIDv7: единый ключ реконсиляции (S05/S06)
        public string $idempotencyKey,             // SHA-256(acc|comp|sourceRef|rev|kind)
        public string $accountId,
        public string $companyId,                  // юрлицо-эмитент в холдинге
        public string $sourceModuleSlug,           // 'construction' | 'hospitality' | 'commerce' | 'accounting'
        public EntityRef $sourceEntityRef,         // напр. 'construction.ks2_act:<uuid>'
        public int $documentRevision,              // 1, 2, ... (при >1 iFina делает корректировку/сторно, НЕ дубль)
        public ?EntityRef $supersedesEntityRef,    // для УКД 5.02 / корректировочного КС-2
        public FinanceDocumentKind $documentKind,
        public string $documentNumber,
        public DateTimeImmutable $documentDate,
        public string $accountingDirection,        // 'receivable_sale' (сч. 62) | 'payable_purchase' (сч. 60)
        public EntityRef $counterpartyCompanyRef,  // 'sales.company:<uuid>'
        public string $counterpartyInn,            // 10 или 12 цифр
        public ?string $counterpartyKpp,
        public string $currency,                   // 'RUB'
        public int $totalNetMinor,                 // === SUM(lines.netMinor)
        public int $totalVatMinor,                 // === SUM(lines.vatMinor)
        public int $totalGrossMinor,               // === totalNetMinor + totalVatMinor
        public array $lines,
        public array $relatedEntityRefs = [],      // напр. ['sales.deal:<uuid>', 'construction.site:<uuid>']
        public ?string $signedXmlVaultFileRef = null, // 'files.file:<uuid>' (УКЭП XML 691@ / 970@)
        public ?string $documentJcsSha256 = null,  // RFC 8785 JCS контрольный хеш документа
    ) {}
}
```

> **Инвариант арифметики `core.finance.document_ready.v1`:** `OutboxPublisher` в `VerticalHost` перед записью события в Outbox обязан валидировать:
> 1. $\sum \text{line.netMinor} === \text{totalNetMinor}$;
> 2. $\sum \text{line.vatMinor} === \text{totalVatMinor}$;
> 3. $\forall \text{line}:\ \text{line.grossMinor} === \text{line.netMinor} + \text{line.vatMinor}$ и $\text{totalGrossMinor} === \text{totalNetMinor} + \text{totalVatMinor}$;
> 4. `documentJcsSha256` вычислен над RFC 8785 JCS каноническим представлением без дубликатов ключей (**S02**).

---

### 1.5. Структура папок, классов и операций `modules/crm/VerticalHost`

```text
modules/crm/VerticalHost/
├── composer.json                                     # flexcrm/mod-vertical-host
└── src/
    ├── VerticalHostModule.php                        # FlexCrm\Sdk\ModuleManifest
    ├── Domain/
    │   ├── Entities/
    │   │   ├── InstalledApp.php
    │   │   ├── SeededArtifact.php
    │   │   ├── AppLifecycleEvent.php
    │   │   └── ExternalEntityLink.php                # сопоставление локальных и внешних EntityRef (aifina.*)
    │   ├── ValueObjects/
    │   │   ├── AppCode.php
    │   │   ├── AppLifecycleState.php
    │   │   ├── PlacementMatchContext.php
    │   │   └── ResolvedPlacement.php
    │   ├── Events/
    │   │   ├── AppInstalledV1.php
    │   │   ├── AppLifecycleChangedV1.php
    │   │   └── ExternalSessionRevokedV1.php
    │   └── Contracts/                                # чистые ролевые имена без *Port/*Interface
    │       ├── InstalledAppRepository.php
    │       ├── SeededArtifactRepository.php
    │       ├── ExternalEntityLinkRepository.php
    │       ├── VerticalRegistry.php
    │       └── SiblingTokenIssuer.php
    ├── Application/
    │   ├── Actions/
    │   │   ├── InstallAppAction.php                  # #[Operation], #[ExposeRest], #[ExposeWire]
    │   │   ├── UpgradeAppAction.php
    │   │   ├── DisableAppAction.php
    │   │   ├── StartOffboardExportAction.php
    │   │   ├── IssueSiblingLaunchTokenAction.php     # 60s single-use iframe launch_token
    │   │   └── RevokeSiblingSessionsAction.php       # мгновенный отзыв при смене роли / снятии AppSeat
    │   ├── Queries/
    │   │   ├── ListInstalledAppsQuery.php            # #[Operation], #[ExposeRest], #[ExposeMcp]
    │   │   ├── ResolvePlacementsQuery.php            # GET /api/v1/ui/placements?slot=&entity_ref=
    │   │   └── ResolveExternalEntityLinksQuery.php
    │   └── Services/
    │       ├── PlacementResolver.php                 # 5-факторное пересечение в Tx0 + Redis {ui:<acc>}
    │       ├── ThreeWaySeedSynchronizer.php          # SHA-256 3-way merge без runtime DDL
    │       ├── SiblingSsoDelegationService.php       # OAuth 2.1 + RFC 8707 + RFC 8693 + Ed25519
    │       └── FinanceDocumentOutboxBridge.php       # валидация и публикация core.finance.document_ready.v1
    ├── Infrastructure/
    │   ├── Persistence/
    │   │   ├── PgInstalledAppRepository.php
    │   │   ├── PgSeededArtifactRepository.php
    │   │   └── PgExternalEntityLinkRepository.php
    │   ├── Packman/
    │   │   ├── PackmanVerticalAdapter.php            # композиция с Packman\Modules\* и Packman\Panels\*
    │   │   └── CompiledVerticalRegistry.php          # чтение bootstrap/cache/verticals.php
    │   ├── Federation/
    │   │   ├── AiFinaFederatedModule.php             # реализация FlexCrm\Sdk\Federation\FederatedModule
    │   │   ├── ProxymaSiblingGateway.php             # mTLS + HMAC + Standard Webhooks 1.0 через Proxyma
    │   │   ├── AiFinaOutboxDispatcher.php            # S05/S06 диспетчер с fencing и reconciliation
    │   │   ├── AiFinaReconciliationConsumer.php      # входящие aifina.*.v1
    │   │   └── LegacyAiFinaExportFacade.php          # N-1 адаптер AiFinaExportPort (pull/ack сч. 62)
    │   └── Security/
    │       ├── VerticalHostPermissionCatalog.php     # FlexCrm\Sdk\Access\PermissionCatalogContributor
    │       └── Ed25519SiblingTokenIssuer.php
    └── Presentation/                                 # 0 ручных контроллеров: только DTO-проекторы SDUI/OpenAPI
        └── SduiPayloadSanitizer.php                  # прогон SDUI-ответов external_app через FieldPolicyEnforcer
```

---

## 2. Эталонная нативная вертикаль `modules/verticals/Construction` и контур `Hospitality`

### 2.1. Полная структура папок и классов `modules/verticals/Construction`

Нативная вертикаль «Строительство и СМР» (`app_code: axiomasoft.construction`, `slug: construction`, `delivery_tier: native_vertical`, `trust_tier: first_party_native`) является эталоном Tier 2. Она использует два лицензионных слота:
- **`app:construction`** (`per_seat_subset`, `requires_base_seat`) — внутренние инженеры ПТО, прорабы, руководители проектов, сметчики;
- **`app:construction_external`** (`per_seat_standalone`, `standalone_external_allowed`) — внешние субподрядчики и инженеры технадзора (не расходуют `plan:base`, жёстко ограничены `DataScope::AssignedObject` на конкретный `construction.site:<uuid>`).

```text
modules/verticals/Construction/
├── composer.json                                     # flexcrm/vertical-construction, PSR-4 FlexCrm\Verticals\Construction\
├── manifest/
│   └── app-manifest.v2.json                          # канонический манифест (валидируется ManifestCompiler)
├── migrations/
│   └── vert-construction/                            # offline SchemaSet vert-construction (0 runtime DDL)
│       ├── 2026_01_01_000100_create_vert_construction_schema.php
│       └── 2026_01_01_000200_apply_vert_construction_rls.php
├── templates/
│   ├── ks2_act.typ                                   # печатная форма КС-2 (Typst)
│   └── ks3_certificate.typ                           # печатная форма КС-3 (Typst)
└── src/
    ├── ConstructionModule.php                        # implements FlexCrm\Sdk\Verticals\VerticalModule (0 extends!)
    ├── Domain/
    │   ├── Entities/
    │   │   ├── ConstructionSite.php                  # объект / иерархия WBS (ltree)
    │   │   ├── Estimate.php                          # смета 421/пр (ГЭСН / ФЕР / БИМ / РИМ)
    │   │   ├── EstimateItem.php                      # расценка сметы (0 float: bigint + numeric(18,6))
    │   │   ├── WorkOrder.php                         # наряд-задание на выполнение СМР
    │   │   ├── WorkOrderProgress.php                 # фиксация факта выполнения (фото/объём/журнал КС-6а)
    │   │   ├── Ks2Act.php                            # акт о приёмке выполненных работ КС-2
    │   │   ├── Ks2Line.php                           # строка КС-2 с контролем перевыполнения сметы
    │   │   ├── Ks3Certificate.php                    # справка о стоимости КС-3 (накопительный итог)
    │   │   └── SiteContractorAssignment.php          # допуск внешнего подрядчика (app:construction_external)
    │   ├── ValueObjects/
    │   │   ├── SiteWbsPath.php                       # валидация ltree пути объекта
    │   │   ├── EstimateMethodology.php               # 'bim_421pr' | 'rim_421pr' | 'commercial'
    │   │   ├── EstimateValidationReport.php          # вердикт AgentHub::SmetaValidator
    │   │   ├── KsDocumentStatus.php                  # draft -> in_approval -> signed -> edo_sent -> accepted -> cancelled
    │   │   └── ContractorRoleKind.php                # 'subcontractor' | 'technical_supervision' | 'designer_supervision'
    │   ├── Policies/
    │   │   ├── EstimateVolumeGuard.php               # запрет закрытия КС-2 сверх сметного объёма без доп. сметы
    │   │   └── Ks3CumulativeCalculator.php           # точный расчёт на brick/math (0 float)
    │   └── Contracts/
    │       ├── SiteRepository.php
    │       ├── EstimateRepository.php
    │       ├── WorkOrderRepository.php
    │       ├── Ks2ActRepository.php
    │       ├── Ks3CertificateRepository.php
    │       ├── SiteContractorRepository.php
    │       ├── SmetaValidatorRunner.php              # мост в Rust AgentHub::SmetaValidator (bwrap)
    │       └── Fns691XmlBuilder.php                  # генератор формализованного XML ФНС 691@
    ├── Application/
    │   ├── Actions/
    │   │   ├── CreateSiteAction.php
    │   │   ├── UpdateSiteWbsAction.php
    │   │   ├── ImportEstimateAction.php
    │   │   ├── ValidateEstimate421PrAction.php       # #[ExposeMcp(name: 'construction_validate_estimate_421pr')]
    │   │   ├── ApproveEstimateAction.php
    │   │   ├── CreateWorkOrderAction.php
    │   │   ├── SubmitWorkOrderProgressAction.php     # доступен в т.ч. app:construction_external по assigned_object
    │   │   ├── AcceptWorkOrderProgressAction.php     # приёмка прорабом / технадзором
    │   │   ├── GenerateKs2ActAction.php              # #[ExposeMcp(name: 'construction_generate_ks2_ks3')] (HITL)
    │   │   ├── GenerateKs3CertificateAction.php
    │   │   ├── FinalizeKs2ActAction.php              # блокировка 402-ФЗ + публикация core.finance.document_ready.v1
    │   │   ├── DispatchKs2Edo691Action.php           # отправка УКЭП XML 691@ через Proxyma (S04/S05)
    │   │   └── AssignExternalContractorAction.php    # привязка app:construction_external к construction.site:<uuid>
    │   ├── Queries/
    │   │   ├── ListSitesQuery.php                    # #[ExposeMcp(name: 'construction_list_sites')]
    │   │   ├── GetSiteDashboardQuery.php
    │   │   ├── GetEstimateDetailsQuery.php
    │   │   ├── ListWorkOrdersQuery.php
    │   │   └── GetKs2Ks3SummaryQuery.php             # #[ExposeMcp(name: 'construction_get_ks2_ks3_summary')]
    │   └── Services/
    │       └── ConstructionFinanceDocumentMapper.php # трансляция Ks2Act/Ks3Certificate -> FinanceDocumentReadyV1
    ├── Infrastructure/
    │   ├── Persistence/
    │   │   ├── PgSiteRepository.php
    │   │   ├── PgEstimateRepository.php
    │   │   ├── PgWorkOrderRepository.php
    │   │   ├── PgKs2ActRepository.php
    │   │   ├── PgKs3CertificateRepository.php
    │   │   └── PgSiteContractorRepository.php
    │   ├── Validators/
    │   │   └── AgentHubSmetaValidatorRunner.php      # вызов Rust AgentHub::SmetaValidator в bwrap (Tx0, S04)
    │   ├── Edo/
    │   │   └── Fns691XmlGenerator.php
    │   ├── Sdk/
    │   │   ├── ConstructionPermissionCatalog.php     # PermissionCatalogContributor (права, FLS, пресеты ролей)
    │   │   ├── ConstructionEntityTypeContributor.php # 10 контуров ядра (construction.site, .estimate, .work_order, .ks2_act, .ks3_certificate)
    │   │   ├── ConstructionSettingsContributor.php   # CoreSettings JSON Schema 2020-12
    │   │   └── ConstructionLifecycleHook.php         # 3-way сидинг + inspectPurgeBlockers() по 402-ФЗ
    └── Presentation/                                 # 0 ручных контроллеров; только Typst data mapper
        └── KsTypstContextBuilder.php
```

---

### 2.2. Полная схема PG 19 `vert_construction` (`cns_*`) и 4+4 `InitPlan` RLS

Все таблицы схемы `vert_construction` размещены в `acc_<hex>`, раскатаны offline SchemaSet `vert-construction`, содержат **0 cross-schema FK** (ссылки на `sales.company`, `sales.deal`, `projects.project`, `files.file` хранятся как валидируемые UUID/EntityRef без межсхемных FK), **0 `float`/`money` колонок** (только `bigint` копейки и `numeric(18,6)`).

```sql
-- =============================================================================
-- SCHEMA: vert_construction (DB: acc_<hex>, SchemaSet: vert-construction, 0 runtime DDL)
-- =============================================================================
CREATE EXTENSION IF NOT EXISTS ltree;
CREATE SCHEMA IF NOT EXISTS vert_construction;

-- 1. Объекты строительства и WBS-иерархия (объект -> корпус -> секция -> этаж)
CREATE TABLE vert_construction.cns_sites (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    parent_site_id          uuid REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    wbs_path                ltree NOT NULL,
    code                    text COLLATE "C" NOT NULL,
    name                    text NOT NULL,
    site_kind               text COLLATE "C" NOT NULL
        CHECK (site_kind IN ('project_site', 'building', 'section', 'floor', 'zone')),
    status                  text COLLATE "C" NOT NULL DEFAULT 'planning'
        CHECK (status IN ('planning', 'active', 'suspended', 'commissioning', 'completed', 'archived')),
    address_text            text,
    cadastral_number        text COLLATE "C",
    customer_company_id     uuid,                    -- ссылка на sales.company (0 cross-schema FK)
    deal_id                 uuid,                    -- ссылка на sales.deal
    project_space_id        uuid,                    -- автосвязка с projects.project
    contract_budget_minor   bigint NOT NULL DEFAULT 0 CHECK (contract_budget_minor >= 0),
    internal_cost_cap_minor bigint NOT NULL DEFAULT 0 CHECK (internal_cost_cap_minor >= 0), -- FLS: Hidden для external!
    currency                char(3) NOT NULL DEFAULT 'RUB',
    planned_start_date      date,
    planned_end_date        date,
    owner_user_id           uuid NOT NULL,
    department_id           uuid,
    dept_path               ltree,
    created_at              timestamptz NOT NULL DEFAULT now(),
    updated_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, code),
    CONSTRAINT chk_cns_sites_dates CHECK (planned_end_date IS NULL OR planned_start_date IS NULL OR planned_end_date >= planned_start_date)
);

CREATE INDEX idx_cns_sites_wbs_gist ON vert_construction.cns_sites USING GIST (company_id, wbs_path gist_ltree_ops(siglen=128));
CREATE INDEX idx_cns_sites_company_status ON vert_construction.cns_sites (account_id, company_id, status);

-- 2. Сметы (Приказ Минстроя РФ № 421/пр: БИМ / РИМ / коммерческие)
CREATE TABLE vert_construction.cns_estimates (
    id                          uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id                  uuid NOT NULL,
    company_id                  uuid NOT NULL,
    site_id                     uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    estimate_number             text COLLATE "C" NOT NULL,
    revision_no                 integer NOT NULL DEFAULT 1 CHECK (revision_no >= 1),
    title                       text NOT NULL,
    methodology                 text COLLATE "C" NOT NULL
        CHECK (methodology IN ('rim_421pr', 'bim_421pr', 'commercial')),
    price_level_quarter         text COLLATE "C" NOT NULL, -- напр. '2026-Q4'
    status                      text COLLATE "C" NOT NULL DEFAULT 'draft'
        CHECK (status IN ('draft', 'validating', 'validation_failed', 'approved', 'superseded', 'archived')),
    validation_421pr_status     text COLLATE "C" NOT NULL DEFAULT 'pending'
        CHECK (validation_421pr_status IN ('pending', 'passed', 'passed_with_warnings', 'failed')),
    validation_report_json      jsonb NOT NULL DEFAULT '{}'::jsonb,
    validated_at                timestamptz,
    source_file_id              uuid,                      -- files.file (GGE XML / ARPS / XLSX)
    total_direct_cost_minor     bigint NOT NULL DEFAULT 0 CHECK (total_direct_cost_minor >= 0),
    total_overhead_minor        bigint NOT NULL DEFAULT 0 CHECK (total_overhead_minor >= 0),
    total_estimated_profit_minor bigint NOT NULL DEFAULT 0 CHECK (total_estimated_profit_minor >= 0),
    total_net_minor             bigint NOT NULL DEFAULT 0 CHECK (total_net_minor >= 0),
    vat_rate_code               text COLLATE "C" NOT NULL DEFAULT 'vat_22',
    total_vat_minor             bigint NOT NULL DEFAULT 0 CHECK (total_vat_minor >= 0),
    total_gross_minor           bigint NOT NULL DEFAULT 0 CHECK (total_gross_minor = total_net_minor + total_vat_minor),
    internal_margin_minor       bigint NOT NULL DEFAULT 0, -- FLS: Hidden для подрядчиков и рядовых прорабов
    currency                    char(3) NOT NULL DEFAULT 'RUB',
    created_by                  uuid NOT NULL,
    approved_by                 uuid,
    approved_at                 timestamptz,
    created_at                  timestamptz NOT NULL DEFAULT now(),
    updated_at                  timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, site_id, estimate_number, revision_no)
);

CREATE INDEX idx_cns_estimates_site ON vert_construction.cns_estimates (account_id, company_id, site_id, status);

-- 3. Позиции сметы (расценки ГЭСН/ФЕР/материалы/механизмы)
CREATE TABLE vert_construction.cns_estimate_items (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    estimate_id             uuid NOT NULL REFERENCES vert_construction.cns_estimates(id) ON DELETE CASCADE,
    section_code            text COLLATE "C" NOT NULL,
    line_no                 integer NOT NULL CHECK (line_no >= 1),
    normative_code          text COLLATE "C" NOT NULL,     -- напр. 'ГЭСН06-01-001-01'
    item_kind               text COLLATE "C" NOT NULL
        CHECK (item_kind IN ('work', 'material', 'machinery', 'equipment', 'transport')),
    name                    text NOT NULL,
    okei_unit_code          text COLLATE "C" NOT NULL,
    unit_label              text NOT NULL,
    quantity                numeric(18,6) NOT NULL CHECK (quantity > 0),
    unit_price_net_minor    bigint NOT NULL CHECK (unit_price_net_minor >= 0),
    overhead_bps            integer NOT NULL DEFAULT 0 CHECK (overhead_bps BETWEEN 0 AND 100000),
    profit_bps              integer NOT NULL DEFAULT 0 CHECK (profit_bps BETWEEN 0 AND 100000),
    line_net_minor          bigint NOT NULL CHECK (line_net_minor >= 0),
    internal_unit_cost_minor bigint NOT NULL DEFAULT 0 CHECK (internal_unit_cost_minor >= 0), -- FLS: Hidden для external
    closed_quantity_cumul   numeric(18,6) NOT NULL DEFAULT 0 CHECK (closed_quantity_cumul >= 0),
    UNIQUE (estimate_id, line_no),
    CONSTRAINT chk_cns_estimate_item_not_overclosed CHECK (closed_quantity_cumul <= quantity)
);

CREATE INDEX idx_cns_estimate_items_estimate ON vert_construction.cns_estimate_items (account_id, company_id, estimate_id);

-- 4. Наряды-задания на СМР (внутренние бригады и внешние субподрядчики)
CREATE TABLE vert_construction.cns_work_orders (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    site_id                 uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    estimate_id             uuid NOT NULL REFERENCES vert_construction.cns_estimates(id) ON DELETE RESTRICT,
    order_number            text COLLATE "C" NOT NULL,
    title                   text NOT NULL,
    status                  text COLLATE "C" NOT NULL DEFAULT 'issued'
        CHECK (status IN ('draft', 'issued', 'in_progress', 'submitted_for_acceptance', 'accepted', 'rejected', 'closed')),
    contractor_company_id   uuid,                          -- sales.company субподрядчика (NULL для хозспособа)
    assignee_user_id        uuid NOT NULL,                 -- внутренний прораб или external user
    supervisor_user_id      uuid NOT NULL,                 -- принимающий инженер ПТО / технадзор
    planned_start_date      date NOT NULL,
    planned_end_date        date NOT NULL,
    planned_amount_minor    bigint NOT NULL DEFAULT 0 CHECK (planned_amount_minor >= 0),
    created_at              timestamptz NOT NULL DEFAULT now(),
    updated_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, order_number),
    CONSTRAINT chk_cns_wo_dates CHECK (planned_end_date >= planned_start_date)
);

CREATE INDEX idx_cns_work_orders_site_status ON vert_construction.cns_work_orders (account_id, company_id, site_id, status);

-- 5. Журнал выполнения работ по наряду (КС-6а / фотофиксация / предъявление объёмов)
CREATE TABLE vert_construction.cns_work_order_progress (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    site_id                 uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    work_order_id           uuid NOT NULL REFERENCES vert_construction.cns_work_orders(id) ON DELETE RESTRICT,
    estimate_item_id        uuid NOT NULL REFERENCES vert_construction.cns_estimate_items(id) ON DELETE RESTRICT,
    reported_date           date NOT NULL,
    reported_quantity       numeric(18,6) NOT NULL CHECK (reported_quantity > 0),
    accepted_quantity       numeric(18,6) CHECK (accepted_quantity IS NULL OR (accepted_quantity >= 0 AND accepted_quantity <= reported_quantity)),
    acceptance_status       text COLLATE "C" NOT NULL DEFAULT 'submitted'
        CHECK (acceptance_status IN ('submitted', 'accepted', 'partially_accepted', 'rejected')),
    evidence_file_ids       uuid[] NOT NULL DEFAULT ARRAY[]::uuid[], -- файлы в Vaulter (фото/исполнительные схемы)
    submitted_by            uuid NOT NULL,
    reviewed_by             uuid,
    reviewed_at             timestamptz,
    review_comment          text,
    included_in_ks2_id      uuid,                          -- ссылка на cns_ks2_acts после включения
    created_at              timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX idx_cns_wo_progress_order ON vert_construction.cns_work_order_progress (account_id, company_id, work_order_id, acceptance_status);

-- 6. Акты о приёмке выполненных работ КС-2 (402-ФЗ immutable_statutory_hold >= 5 лет)
CREATE TABLE vert_construction.cns_ks2_acts (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    site_id                 uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    estimate_id             uuid NOT NULL REFERENCES vert_construction.cns_estimates(id) ON DELETE RESTRICT,
    act_number              text COLLATE "C" NOT NULL,
    revision_no             integer NOT NULL DEFAULT 1 CHECK (revision_no >= 1),
    supersedes_ks2_id       uuid REFERENCES vert_construction.cns_ks2_acts(id) ON DELETE RESTRICT,
    accounting_direction    text COLLATE "C" NOT NULL
        CHECK (accounting_direction IN ('receivable_sale', 'payable_purchase')),
    counterparty_company_id uuid NOT NULL,                 -- заказчик (сч. 62) или субподрядчик (сч. 60)
    period_start            date NOT NULL,
    period_end              date NOT NULL,
    act_date                date NOT NULL,
    status                  text COLLATE "C" NOT NULL DEFAULT 'draft'
        CHECK (status IN ('draft', 'in_approval', 'signed_internal', 'edo_dispatched', 'accepted_final', 'superseded', 'voided')),
    total_net_minor         bigint NOT NULL DEFAULT 0 CHECK (total_net_minor >= 0),
    vat_rate_code           text COLLATE "C" NOT NULL DEFAULT 'vat_22',
    total_vat_minor         bigint NOT NULL DEFAULT 0 CHECK (total_vat_minor >= 0),
    total_gross_minor       bigint NOT NULL DEFAULT 0 CHECK (total_gross_minor = total_net_minor + total_vat_minor),
    currency                char(3) NOT NULL DEFAULT 'RUB',
    edo_format_code         text COLLATE "C" NOT NULL DEFAULT 'fns_691_ks2',
    edo_package_id          text COLLATE "C",
    signed_xml_file_id      uuid,                          -- УКЭП XML в Vaulter под statutory_402fz
    pdf_file_id             uuid,                          -- Typst PDF в Vaulter
    document_jcs_sha256     char(64),                      -- RFC 8785 JCS контрольный хеш после финализации
    finance_operation_id    uuid,                          -- operation_id события core.finance.document_ready.v1
    statutory_hold_until    timestamptz,                   -- act_date + 5 лет (ст. 29 402-ФЗ)
    created_by              uuid NOT NULL,
    finalized_by            uuid,
    finalized_at            timestamptz,
    created_at              timestamptz NOT NULL DEFAULT now(),
    updated_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, act_number, revision_no),
    CONSTRAINT chk_cns_ks2_period CHECK (period_end >= period_start)
);

CREATE INDEX idx_cns_ks2_site_status ON vert_construction.cns_ks2_acts (account_id, company_id, site_id, status);

-- 7. Строки акта КС-2
CREATE TABLE vert_construction.cns_ks2_lines (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    ks2_act_id              uuid NOT NULL REFERENCES vert_construction.cns_ks2_acts(id) ON DELETE CASCADE,
    estimate_item_id        uuid NOT NULL REFERENCES vert_construction.cns_estimate_items(id) ON DELETE RESTRICT,
    line_no                 integer NOT NULL CHECK (line_no >= 1),
    normative_code          text COLLATE "C" NOT NULL,
    work_name               text NOT NULL,
    okei_unit_code          text COLLATE "C" NOT NULL,
    quantity                numeric(18,6) NOT NULL CHECK (quantity > 0),
    unit_price_net_minor    bigint NOT NULL CHECK (unit_price_net_minor >= 0),
    line_net_minor          bigint NOT NULL CHECK (line_net_minor >= 0),
    line_vat_minor          bigint NOT NULL CHECK (line_vat_minor >= 0),
    line_gross_minor        bigint NOT NULL CHECK (line_gross_minor = line_net_minor + line_vat_minor),
    UNIQUE (ks2_act_id, line_no)
);

-- 8. Справки о стоимости выполненных работ КС-3 (накопительный итог по объекту и периоду)
CREATE TABLE vert_construction.cns_ks3_certificates (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    site_id                 uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    certificate_number      text COLLATE "C" NOT NULL,
    accounting_direction    text COLLATE "C" NOT NULL
        CHECK (accounting_direction IN ('receivable_sale', 'payable_purchase')),
    counterparty_company_id uuid NOT NULL,
    period_start            date NOT NULL,
    period_end              date NOT NULL,
    certificate_date        date NOT NULL,
    status                  text COLLATE "C" NOT NULL DEFAULT 'draft'
        CHECK (status IN ('draft', 'in_approval', 'accepted_final', 'voided')),
    included_ks2_ids        uuid[] NOT NULL CHECK (cardinality(included_ks2_ids) >= 1),
    cumulative_since_start_minor bigint NOT NULL CHECK (cumulative_since_start_minor >= 0),
    cumulative_ytd_minor    bigint NOT NULL CHECK (cumulative_ytd_minor >= 0),
    period_net_minor        bigint NOT NULL CHECK (period_net_minor >= 0),
    period_vat_minor        bigint NOT NULL CHECK (period_vat_minor >= 0),
    period_gross_minor      bigint NOT NULL CHECK (period_gross_minor = period_net_minor + period_vat_minor),
    currency                char(3) NOT NULL DEFAULT 'RUB',
    pdf_file_id             uuid,
    statutory_hold_until    timestamptz,
    created_by              uuid NOT NULL,
    created_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, certificate_number)
);

-- 9. Привязка внешних подрядчиков и технадзора к объекту (app:construction_external)
CREATE TABLE vert_construction.cns_site_contractors (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    site_id                 uuid NOT NULL REFERENCES vert_construction.cns_sites(id) ON DELETE RESTRICT,
    contractor_company_id   uuid NOT NULL,                 -- sales.company внешнего подрядчика
    external_user_id        uuid NOT NULL,                 -- владелец места app:construction_external
    contractor_role_kind    text COLLATE "C" NOT NULL
        CHECK (contractor_role_kind IN ('subcontractor', 'technical_supervision', 'designer_supervision')),
    allowed_wbs_subtree     ltree,                         -- опциональное сужение до корпуса/секции
    status                  text COLLATE "C" NOT NULL DEFAULT 'active'
        CHECK (status IN ('active', 'suspended', 'revoked')),
    assigned_by             uuid NOT NULL,
    assigned_at             timestamptz NOT NULL DEFAULT now(),
    revoked_at              timestamptz,
    UNIQUE (account_id, site_id, external_user_id)
);

CREATE INDEX idx_cns_site_contractors_user
    ON vert_construction.cns_site_contractors (account_id, external_user_id, status)
    INCLUDE (site_id, company_id, allowed_wbs_subtree);

-- =============================================================================
-- 4 PERMISSIVE + 4 RESTRICTIVE InitPlan FORCE RLS на всех 9 таблицах vert_construction
-- =============================================================================
DO $$
DECLARE
    tbl text;
BEGIN
    FOREACH tbl IN ARRAY ARRAY[
        'cns_sites', 'cns_estimates', 'cns_estimate_items',
        'cns_work_orders', 'cns_work_order_progress',
        'cns_ks2_acts', 'cns_ks2_lines', 'cns_ks3_certificates',
        'cns_site_contractors'
    ] LOOP
        EXECUTE format('ALTER TABLE vert_construction.%I ENABLE ROW LEVEL SECURITY', tbl);
        EXECUTE format('ALTER TABLE vert_construction.%I FORCE ROW LEVEL SECURITY', tbl);

        -- 4 PERMISSIVE: изоляция аккаунта и видимых компаний холдинга
        EXECUTE format(
            'CREATE POLICY p_%1$s_org_sel ON vert_construction.%1$I AS PERMISSIVE FOR SELECT TO crm_core_runtime
             USING (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_%1$s_org_ins ON vert_construction.%1$I AS PERMISSIVE FOR INSERT TO crm_core_runtime
             WITH CHECK (account_id = (SELECT access.ctx_account_id())
                AND company_id = (SELECT NULLIF(current_setting(''flexcrm.active_company_id'', true), '''')::uuid))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_%1$s_org_upd ON vert_construction.%1$I AS PERMISSIVE FOR UPDATE TO crm_core_runtime
             USING (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))
             WITH CHECK (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_%1$s_org_del ON vert_construction.%1$I AS PERMISSIVE FOR DELETE TO crm_core_runtime
             USING (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))', tbl
        );

        -- 4 RESTRICTIVE: гейт активной вертикали + AppSeat (app:construction или app:construction_external)
        EXECUTE format(
            'CREATE POLICY r_%1$s_vert_sel ON vert_construction.%1$I AS RESTRICTIVE FOR SELECT TO crm_core_runtime
             USING (''construction'' = ANY((SELECT string_to_array(COALESCE(current_setting(''flexcrm.read_verticals'', true), ''''), '',''))))', tbl
        );
        EXECUTE format(
            'CREATE POLICY r_%1$s_vert_ins ON vert_construction.%1$I AS RESTRICTIVE FOR INSERT TO crm_core_runtime
             WITH CHECK (''construction'' = ANY((SELECT string_to_array(COALESCE(current_setting(''flexcrm.write_verticals'', true), ''''), '',''))))', tbl
        );
        EXECUTE format(
            'CREATE POLICY r_%1$s_vert_upd ON vert_construction.%1$I AS RESTRICTIVE FOR UPDATE TO crm_core_runtime
             USING (''construction'' = ANY((SELECT string_to_array(COALESCE(current_setting(''flexcrm.write_verticals'', true), ''''), '',''))))
             WITH CHECK (''construction'' = ANY((SELECT string_to_array(COALESCE(current_setting(''flexcrm.write_verticals'', true), ''''), '',''))))', tbl
        );
        EXECUTE format(
            'CREATE POLICY r_%1$s_vert_del ON vert_construction.%1$I AS RESTRICTIVE FOR DELETE TO crm_core_runtime
             USING (''construction'' = ANY((SELECT string_to_array(COALESCE(current_setting(''flexcrm.write_verticals'', true), ''''), '',''))))', tbl
        );
    END LOOP;
END $$;

-- Неизменяемость принятых КС-2 (402-ФЗ ст. 29): запрет DELETE/подмены сумм после accepted_final
CREATE OR REPLACE FUNCTION vert_construction.guard_finalized_ks2_immutability()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.status = 'accepted_final' THEN
        IF TG_OP = 'DELETE' THEN
            RAISE EXCEPTION 'construction.ks2_statutory_hold_delete_forbidden: act % is under 402-FZ retention until %',
                OLD.id, OLD.statutory_hold_until USING ERRCODE = 'P0001';
        END IF;
        IF NEW.total_net_minor <> OLD.total_net_minor
           OR NEW.total_vat_minor <> OLD.total_vat_minor
           OR NEW.total_gross_minor <> OLD.total_gross_minor
           OR NEW.document_jcs_sha256 IS DISTINCT FROM OLD.document_jcs_sha256 THEN
            RAISE EXCEPTION 'construction.ks2_finalized_immutable: create revision/UKD instead of mutating act %',
                OLD.id USING ERRCODE = 'P0001';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_guard_finalized_ks2_immutability
    BEFORE UPDATE OR DELETE ON vert_construction.cns_ks2_acts
    FOR EACH ROW EXECUTE FUNCTION vert_construction.guard_finalized_ks2_immutability();

REVOKE ALL ON SCHEMA vert_construction FROM PUBLIC;
GRANT USAGE ON SCHEMA vert_construction TO crm_core_runtime, crm_core_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA vert_construction TO crm_core_runtime;
GRANT SELECT, UPDATE ON vert_construction.cns_ks2_acts, vert_construction.cns_estimates TO crm_core_worker;
```

---

### 2.3. Операции `Construction`: объекты, сметы 421/пр, наряды, акты КС-2/КС-3 и внешние подрядчики (`app:construction_external`)

Все операции исполняются через единый `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`, `ADR-N03`) с атрибутами `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` непосредственно на классах `*Action` / `*Query` (`#[\NoDiscard]`).

#### Потоки исполнения ключевых доменов `Construction`
1. **Объекты и WBS (`CreateSiteAction`, `UpdateSiteWbsAction`, `ListSitesQuery`):**
   - Автоматически создаёт связанный `ProjectSpace` (через `Projects` Outbox/Wire), папку объекта в `Vaulter` (`DriveProfile`) и канал объекта в `Chatom` (`DiscussionProfile`).
   - Поле `internal_cost_cap_minor` защищено FLS: `Hidden` для `app:construction_external` и рядовых прорабов, `ReadOnly` для инженера ПТО, `ReadWrite` для руководителя проекта и финансового директора.
2. **Валидация смет по Приказу Минстроя 421/пр (`ValidateEstimate421PrAction`):**
   - **Строгое соблюдение S04 (0 I/O в транзакции БД):** в `Tx0` загружается файл сметы (GGE XML / ARPS / XLSX) из `Vaulter` и запускается изолированный Rust-валидатор **`AgentHub::SmetaValidator`** внутри песочницы **`bwrap`** (проверяет структуру разделов, коэффициенты накладных расходов и сметной прибыли по 421/пр, индексы пересчёта БИМ/РИМ, контрольные суммы позиций в точной десятичной арифметике).
   - В `Tx1` результат (`validation_421pr_status`, `validation_report_json`) атомарно фиксируется в `vert_construction.cns_estimates` и `cns_estimate_items` с пересчётом НДС методом Гамильтона (0 `float`).
3. **Наряды и журнал выполнения (`CreateWorkOrderAction`, `SubmitWorkOrderProgressAction`, `AcceptWorkOrderProgressAction`):**
   - Внешний субподрядчик (с местом `app:construction_external`) предъявляет выполненный объём и загружает фотофиксацию в `Vaulter` (`SubmitWorkOrderProgressAction`).
   - Инженер ПТО или технадзор подтверждает объём (`AcceptWorkOrderProgressAction`), после чего строка становится доступной для включения в акт КС-2.
4. **Акты КС-2 и справки КС-3 (`GenerateKs2ActAction`, `FinalizeKs2ActAction`, `DispatchKs2Edo691Action`, `GenerateKs3CertificateAction`):**
   - `GenerateKs2ActAction` агрегирует принятые строки `cns_work_order_progress`, проверяет `EstimateVolumeGuard` (`closed_quantity_cumul + qty <= estimate_item.quantity` под `FOR UPDATE` на строках `cns_estimate_items`), формирует КС-2 и переводит на маршрут согласования `Workflows`.
   - `FinalizeKs2ActAction` (после прохождения маршрута согласования) вычисляет `document_jcs_sha256`, устанавливает `statutory_hold_until = act_date + interval '5 years'` (402-ФЗ), ставит legal hold на файлы в `Vaulter`, рендерит PDF через `Typst` и в той же транзакции `Tx1` записывает каноническое Outbox-событие **`core.finance.document_ready.v1`** (`accounting_direction = 'receivable_sale'` для заказчика по сч. 62 или `'payable_purchase'` для субподрядчика по сч. 60).
   - `DispatchKs2Edo691Action` формирует формализованный XML по приказу ФНС **№ ЕД-7-26/691@** (КС-2 в ЭДО) и отправляет через контур `Proxyma` (S04/S05).
5. **Безопасность внешних подрядчиков (`app:construction_external`):**
   - Лицензия **`app:construction_external`** имеет режим `per_seat_standalone` (`standalone_external_allowed`) — можно выдать 35 субподрядчикам при базовом тарифе на 100 штатных сотрудников без расхода `plan:base`.
   - При назначении (`AssignExternalContractorAction`) создаётся запись в `vert_construction.cns_site_contractors` и ресурсно-привязанное назначение пресетной роли `construction.subcontractor_viewer` / `construction.subcontractor_foreman` в `access.acc_role_assignments` с `scope_kind = 'resource'`, `resource_ref = 'construction.site:<uuid>'` (`DataScope::AssignedObject`).
   - `EntityResourceScopeResolver` + 4-контурный FLS гарантируют: внешний пользователь видит **только** назначенный ему объект (и опционально поддерево `allowed_wbs_subtree`), **не видит** `internal_cost_cap_minor`, `internal_margin_minor`, `internal_unit_cost_minor`, чужие наряды и чужие КС-2; при попытке фильтровать или сортировать по скрытым полям получает `403 access.fls_oracle_blocked`.

#### Матрица операций, прав, REST/Wire и MCP-инструментов `Construction`

| Класс операции (`Application/*`) | REST / Wire URL | Право AzGuard + Слот | MCP-инструмент (`<= 64`, 0 точек) | `RO / Destr / Idemp` + HITL |
|---|---|---|---|---|
| `ListSitesQuery` | `GET /api/v1/apps/construction/sites` · `POST /internal/v1/construction/sites/list` | `construction.sites.view` · `app:construction` \| `app:construction_external` | `construction_list_sites` | `true / false / true` · Нет |
| `CreateSiteAction` | `POST /api/v1/apps/construction/sites` | `construction.sites.create` · `app:construction` | — | `false / false / true` |
| `ValidateEstimate421PrAction` | `POST /api/v1/apps/construction/estimates/{id}/validate-421pr` | `construction.estimates.validate` · `app:construction` | `construction_validate_estimate_421pr` | `false / false / true` · Нет (анализ в `bwrap`) |
| `CreateWorkOrderAction` | `POST /api/v1/apps/construction/work-orders` | `construction.work_orders.create` · `app:construction` | `construction_create_work_order` | `false / false / true` · `confirm_on_write` |
| `SubmitWorkOrderProgressAction` | `POST /api/v1/apps/construction/work-orders/{id}/progress` | `construction.work_orders.report_progress` · `app:construction` \| `app:construction_external` | — | `false / false / true` |
| `GenerateKs2ActAction` | `POST /api/v1/apps/construction/ks2-acts/generate` | `construction.ks2.generate` · `app:construction` | `construction_generate_ks2_ks3` | `false / false / true` · **HITL (`ConfirmationGate` + `at1:`)** |
| `FinalizeKs2ActAction` | `POST /api/v1/apps/construction/ks2-acts/{id}/finalize` | `construction.ks2.finalize` · `app:construction` | — (подпись строго через UI/Workflows) | `false / true / true` |
| `DispatchKs2Edo691Action` | `POST /api/v1/apps/construction/ks2-acts/{id}/dispatch-edo` | `construction.ks2.dispatch_edo` · `app:construction` | — | `false / true / true` |
| `GetKs2Ks3SummaryQuery` | `GET /api/v1/apps/construction/sites/{id}/ks-summary` | `construction.ks2.view` · `app:construction` \| `app:construction_external` | `construction_get_ks2_ks3_summary` | `true / false / true` · Нет |
| `AssignExternalContractorAction` | `POST /api/v1/apps/construction/sites/{id}/contractors` | `construction.contractors.manage` + `access.assignments.manage` · `app:construction` | — | `false / false / true` |

---

### 2.4. Проектировочный контур `modules/verticals/Hospitality` (`vert_hospitality`, `WITHOUT OVERLAPS`, шахматка и тарифы)

Нативная вертикаль «Отели / PMS» (`app_code: axiomasoft.hospitality`, `slug: hospitality`, `delivery_tier: native_vertical`, `trust_tier: first_party_native`, слот **`app:hospitality`** в режиме `per_seat_subset`) служит вторым эталоном Tier 2, доказывающим использование темпоральных возможностей **PostgreSQL 19** (`WITHOUT OVERLAPS` + `EXCLUDE USING gist`) и интерактивных **MCP Apps (`ui://`)**.

#### Структура папок и ключевые классы
```text
modules/verticals/Hospitality/
├── composer.json                                     # flexcrm/vertical-hospitality, PSR-4 FlexCrm\Verticals\Hospitality\
├── manifest/
│   └── app-manifest.v2.json
├── migrations/
│   └── vert-hospitality/                             # offline SchemaSet vert-hospitality (0 runtime DDL)
└── src/
    ├── HospitalityModule.php                         # implements FlexCrm\Sdk\Verticals\VerticalModule
    ├── Domain/{Entities,ValueObjects,Contracts}/     # Property, RoomType, Room, RatePlan, SeasonalRate, Reservation, Folio
    ├── Application/
    │   ├── Actions/{CreateBookingAction,AssignRoomAction,CheckInAction,PostFolioChargeAction,CheckoutFolioAction}.php
    │   └── Queries/{CheckAvailabilityQuery,GetChessboardGridQuery,GetFolioStatementQuery}.php
    └── Infrastructure/
        ├── Persistence/Pg{RatePlan,Reservation,Folio}Repository.php
        └── Sdk/{HospitalityPermissionCatalog,HospitalityEntityTypeContributor,HospitalityLifecycleHook}.php
```

#### Схема PG 19 `vert_hospitality` (`htl_*`): темпоральные тарифы `WITHOUT OVERLAPS` и анти-овербукинг шахматки

```sql
-- =============================================================================
-- SCHEMA: vert_hospitality (DB: acc_<hex>, SchemaSet: vert-hospitality, 0 runtime DDL)
-- =============================================================================
CREATE EXTENSION IF NOT EXISTS btree_gist;
CREATE SCHEMA IF NOT EXISTS vert_hospitality;

CREATE TABLE vert_hospitality.htl_properties (
    id              uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id      uuid NOT NULL,
    company_id      uuid NOT NULL,
    code            text COLLATE "C" NOT NULL,
    name            text NOT NULL,
    timezone        text COLLATE "C" NOT NULL DEFAULT 'Europe/Moscow',
    checkin_time    time NOT NULL DEFAULT '14:00:00',
    checkout_time   time NOT NULL DEFAULT '12:00:00',
    currency        char(3) NOT NULL DEFAULT 'RUB',
    UNIQUE (account_id, company_id, code)
);

CREATE TABLE vert_hospitality.htl_room_types (
    id              uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id      uuid NOT NULL,
    company_id      uuid NOT NULL,
    property_id     uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
    code            text COLLATE "C" NOT NULL,
    name            text NOT NULL,
    base_occupancy  smallint NOT NULL CHECK (base_occupancy >= 1),
    max_occupancy   smallint NOT NULL CHECK (max_occupancy >= base_occupancy),
    UNIQUE (property_id, code)
);

CREATE TABLE vert_hospitality.htl_rooms (
    id                  uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id          uuid NOT NULL,
    company_id          uuid NOT NULL,
    property_id         uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
    room_type_id        uuid NOT NULL REFERENCES vert_hospitality.htl_room_types(id) ON DELETE RESTRICT,
    room_number         text COLLATE "C" NOT NULL,
    floor_label         text COLLATE "C",
    housekeeping_status text COLLATE "C" NOT NULL DEFAULT 'clean'
        CHECK (housekeeping_status IN ('clean', 'dirty', 'inspected', 'out_of_order')),
    UNIQUE (property_id, room_number)
);

CREATE TABLE vert_hospitality.htl_rate_plans (
    id                uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id        uuid NOT NULL,
    company_id        uuid NOT NULL,
    property_id       uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
    code              text COLLATE "C" NOT NULL,
    name              text NOT NULL,
    meal_plan         text COLLATE "C" NOT NULL DEFAULT 'ro' CHECK (meal_plan IN ('ro', 'bb', 'hb', 'fb', 'ai')),
    cancellation_kind text COLLATE "C" NOT NULL DEFAULT 'flexible' CHECK (cancellation_kind IN ('flexible', 'non_refundable')),
    vat_rate_code     text COLLATE "C" NOT NULL DEFAULT 'vat_0', -- гостиничные услуги (ст. 164 НК РФ 0% / 22% доп. услуги)
    UNIQUE (property_id, code)
);

-- Сезонные тарифы: нативный PG 19 темпоральный PRIMARY KEY с WITHOUT OVERLAPS
CREATE TABLE vert_hospitality.htl_seasonal_rates (
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    room_type_id            uuid NOT NULL REFERENCES vert_hospitality.htl_room_types(id) ON DELETE RESTRICT,
    rate_plan_id            uuid NOT NULL REFERENCES vert_hospitality.htl_rate_plans(id) ON DELETE RESTRICT,
    valid_period            daterange NOT NULL CHECK (NOT isempty(valid_period) AND lower_inc(valid_period) AND NOT upper_inc(valid_period)),
    nightly_rate_minor      bigint NOT NULL CHECK (nightly_rate_minor >= 0),
    extra_guest_rate_minor  bigint NOT NULL DEFAULT 0 CHECK (extra_guest_rate_minor >= 0),
    min_stay_nights         smallint NOT NULL DEFAULT 1 CHECK (min_stay_nights >= 1),
    currency                char(3) NOT NULL DEFAULT 'RUB',
    PRIMARY KEY (company_id, room_type_id, rate_plan_id, valid_period WITHOUT OVERLAPS)
);

-- Шахматка бронирований:
-- ПОЧЕМУ частичный EXCLUDE USING gist вместо WITHOUT OVERLAPS:
-- 1) PG 19 WITHOUT OVERLAPS не поддерживает частичное условие WHERE (отменённые брони и незакреплённые room_id IS NULL);
-- 2) включение company_id в ключ EXCLUDE закрывает covert channel между юрлицами холдинга.
CREATE TABLE vert_hospitality.htl_reservations (
    id                  uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id          uuid NOT NULL,
    company_id          uuid NOT NULL,
    property_id         uuid NOT NULL REFERENCES vert_hospitality.htl_properties(id) ON DELETE RESTRICT,
    room_type_id        uuid NOT NULL REFERENCES vert_hospitality.htl_room_types(id) ON DELETE RESTRICT,
    room_id             uuid REFERENCES vert_hospitality.htl_rooms(id) ON DELETE RESTRICT, -- NULL до назначения номера
    rate_plan_id        uuid NOT NULL REFERENCES vert_hospitality.htl_rate_plans(id) ON DELETE RESTRICT,
    booking_code        text COLLATE "C" NOT NULL,
    stay_period         daterange NOT NULL CHECK (NOT isempty(stay_period) AND lower_inc(stay_period) AND NOT upper_inc(stay_period)),
    status              text COLLATE "C" NOT NULL DEFAULT 'confirmed'
        CHECK (status IN ('hold', 'confirmed', 'checked_in', 'checked_out', 'cancelled', 'no_show', 'voided')),
    guest_contact_id    uuid NOT NULL,                     -- sales.contact (0 cross-schema FK)
    payer_company_id    uuid,                              -- sales.company для B2B-броней
    adults_count        smallint NOT NULL CHECK (adults_count >= 1),
    children_count      smallint NOT NULL DEFAULT 0 CHECK (children_count >= 0),
    quoted_total_minor  bigint NOT NULL CHECK (quoted_total_minor >= 0),
    currency            char(3) NOT NULL DEFAULT 'RUB',
    ota_channel_code    text COLLATE "C",                  -- 'direct' | 'ostrovok' | 'bronevik' | ...
    ota_external_id     text COLLATE "C",
    created_by          uuid NOT NULL,
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, booking_code),
    CONSTRAINT ex_htl_reservations_no_room_overlap
        EXCLUDE USING gist (
            company_id WITH =,
            room_id WITH =,
            stay_period WITH &&
        )
        WHERE (room_id IS NOT NULL AND status NOT IN ('cancelled', 'no_show', 'voided'))
);

CREATE INDEX idx_htl_reservations_chessboard
    ON vert_hospitality.htl_reservations (account_id, company_id, property_id, status)
    INCLUDE (room_id, room_type_id, stay_period);

-- Гостевое фолио (счёт гостя/компании; при checkout публикует core.finance.document_ready.v1)
CREATE TABLE vert_hospitality.htl_folios (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    reservation_id          uuid NOT NULL REFERENCES vert_hospitality.htl_reservations(id) ON DELETE RESTRICT,
    folio_number            text COLLATE "C" NOT NULL,
    status                  text COLLATE "C" NOT NULL DEFAULT 'open'
        CHECK (status IN ('open', 'closed', 'voided')),
    total_net_minor         bigint NOT NULL DEFAULT 0,
    total_vat_minor         bigint NOT NULL DEFAULT 0,
    total_gross_minor       bigint NOT NULL DEFAULT 0 CHECK (total_gross_minor = total_net_minor + total_vat_minor),
    paid_minor              bigint NOT NULL DEFAULT 0,
    currency                char(3) NOT NULL DEFAULT 'RUB',
    finance_operation_id    uuid,                          -- operation_id события core.finance.document_ready.v1
    closed_at               timestamptz,
    created_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, folio_number)
);

CREATE TABLE vert_hospitality.htl_folio_charges (
    id                  uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id          uuid NOT NULL,
    company_id          uuid NOT NULL,
    folio_id            uuid NOT NULL REFERENCES vert_hospitality.htl_folios(id) ON DELETE RESTRICT,
    charge_date         date NOT NULL,
    service_code        text COLLATE "C" NOT NULL,         -- 'accommodation' | 'breakfast' | 'minibar' | 'spa'
    description         text NOT NULL,
    quantity            numeric(18,6) NOT NULL DEFAULT 1.000000,
    unit_price_net_minor bigint NOT NULL,
    net_minor           bigint NOT NULL,
    vat_rate_code       text COLLATE "C" NOT NULL,
    vat_minor           bigint NOT NULL,
    gross_minor         bigint NOT NULL CHECK (gross_minor = net_minor + vat_minor),
    created_by          uuid NOT NULL,
    created_at          timestamptz NOT NULL DEFAULT now()
);
```

- **RLS на всех 7 таблицах `vert_hospitality.*`:** идентичная модель **4 `PERMISSIVE` + 4 `RESTRICTIVE` `InitPlan` `FORCE RLS`** (`'hospitality' = ANY(...)` по `flexcrm.read_verticals` / `flexcrm.write_verticals`).
- **Privacy 152-ФЗ vs 402-ФЗ:** `htl_reservations` и `htl_folios` используют `erasure_strategy = 'pseudonymize_pii_keep_ledger'` (`statutory_retention_days = 1825`) — ПДн гостя обезличиваются по истечении срока миграционного учёта, финансовые регистры фолио сохраняются 5 лет.
- **Канонические MCP-тулы `Hospitality` (`app:hospitality`):**
  - `hospitality_check_availability` (`RO: true`, `ui_resource_uri: "ui://hospitality/v1.0.0/chessboard.html"` — интерактивная шахматка в MCP Apps);
  - `hospitality_create_booking` (`RO: false`, `confirm_on_write` через `ConfirmationGate`, гарантированный анти-овербукинг `ex_htl_reservations_no_room_overlap` с маппингом PG SQLSTATE `23P01` в `409 hospitality.room_period_overlap`);
  - `hospitality_checkout_folio` (`RO: false`, `confirm_on_write`, закрытие фолио и публикация `core.finance.document_ready.v1`).

---

## 3. Бесшовная федеративная интеграция `iFina` (`aifina`, `trust_tier: first_party_sibling`, слот `app:accounting`)

Собственная система финансового и бухгалтерского учёта **`iFina`** (технический slug **`aifina`**, `app_code: axiomasoft.aifina`, `delivery_tier: external_app`, **`trust_tier: first_party_sibling`**, слот **`app:accounting`** в режиме `hybrid_base_plus_seats`) работает на **собственной изолированной СУБД PostgreSQL** (Главная книга, план счетов, ОСВ, банк-клиент, 1С-обмен, акты сверки), но встраивается под **единую визуальную, навигационную, ролевую, лицензионную и AI-оболочку FlexCRM**.

В компании из 100 сотрудников (100 `plan:base` + 2 `app:accounting`):
- **2 бухгалтера / финдира** работают в едином окне FlexCRM (пункт главного меню «Учёт iFina», виджеты и вкладки внутри карточек Компаний, Сделок и КС-2, плюс MCP-тулы `aifina_*`);
- **98 остальных сотрудников** не видят ни пунктов меню, ни вкладок `iFina` (они отсутствуют даже в JSON-ответе `GET /api/v1/ui/placements` и `tools/list`).

### 3.1. Архитектура изоляции БД, единый манифест `axiomasoft.aifina` и `FederatedModule`

```mermaid
flowchart TB
    subgraph Shell["Единая оболочка FlexCRM (Web SPA / Mobile / MCP)"]
        NAV["navigation.sidebar.item<br/>«Учёт iFina» (sandboxed_frame)"]
        DEAL["sales.deal · entity.card.tab<br/>«Проводки и оплаты iFina»"]
        COMP["sales.company · sidebar (SDUI) + tab<br/>«Сальдо / Сверка iFina»"]
        KS2["construction.ks2_act · tab (target_filter)<br/>«Бухучёт КС-2 и 691@ в iFina»"]
        AI["McpHub (apps/ai · knowkit/mcp-bridge)<br/>aifina_* (schema_sha256 pinned)"]
    end

    subgraph CRM["apps/crm (acc_<hex>) + apps/central (flexcrm_control)"]
        PL["PlacementResolver<br/>Install ∩ Tariff ∩ AppSeat(app:accounting) ∩ Role ∩ Target"]
        SSO["SiblingSsoDelegationService<br/>OAuth 2.1 + RFC 8707 + RFC 8693 + Ed25519"]
        LINKS["integration.aifina_entity_links<br/>(aifina.invoice / act_reconciliation / posting_journal)"]
        OUTBOX["integration.aifina_sync_intents (S05/S06)<br/>+ N-1 LegacyAiFinaExportFacade (сч. 62 pull/ack)"]
        CONS["AiFinaReconciliationConsumer<br/>(Control Totals 0 коп. дрейфа)"]
    end

    subgraph Proxyma["Proxyma (net-egress · mtls_hmac_proxyma · certified_ru_processor_dpa)"]
        PXM["Выделенный маршрут aifina_mtls_sibling<br/>mTLS + HMAC + Standard Webhooks 1.0 + Anti-SSRF"]
    end

    subgraph IFina["iFina (Отдельный сервис · Собственная изолированная БД iFina PG)"]
        IF_UI["iFina Shell Frame + SDUI Provider"]
        IF_API["iFina Federated API (idempotent by operation_id)"]
        IF_MCP["iFina Streamable HTTP MCP Server"]
        IF_DB[("Изолированная БД iFina<br/>Главная книга · Счета 60/62/68/90 · Банк-клиент")]
    end

    NAV & DEAL & COMP & KS2 --> PL
    PL --> SSO --> PXM
    OUTBOX --> PXM --> IF_API
    PXM --> IF_UI
    AI -- "RFC 8707 aud=aifina/mcp" --> PXM --> IF_MCP
    IF_UI & IF_API & IF_MCP --> IF_DB
    IF_API -- "Signed Wire/Webhooks:<br/>aifina.posting.confirmed.v1<br/>aifina.payment.reconciled.v1<br/>aifina.reconciliation.discrepancy.v1" --> CONS
    CONS --> LINKS
```

#### Железные границы изоляции БД и коммерческого биллинга
1. **0 прямых коннектов к чужой БД:** `apps/crm` и `apps/central` **никогда** не имеют DSN/учётных данных к БД `iFina`; `iFina` **никогда** не подключается к `acc_<hex>` или `flexcrm_control`. Все вызовы идут строго через внутренний mTLS-маршрут **`Proxyma`** (`aifina_mtls_sibling`, `pii_policy = 'certified_ru_processor_dpa'`).
2. **Единый биллинг (`OrderGroup #1`):** в `Commerz` подписка `app:accounting` (`iFina`) попадает в **`OrderGroup #1`** (единый счёт, Co-Terming на `anchor_at` аккаунта, 0% партнёрской комиссии, расчёт на `TariffPriceCalculator` без `float`).

#### Канонический манифест `axiomasoft.aifina` (`app-manifest.v2.json`)
```json
{
  "manifest_schema_version": "2.0",
  "app_code": "axiomasoft.aifina",
  "slug": "aifina",
  "version": "2.4.0",
  "delivery_tier": "external_app",
  "trust_tier": "first_party_sibling",
  "tariff_slot": "app:accounting",
  "companion_external_slot": null,
  "rest_prefix": null,
  "display": {
    "title_i18n_key": "apps.aifina.title",
    "description_i18n_key": "apps.aifina.description",
    "category": "finance_accounting",
    "icon": "landmark-ledger"
  },
  "licensing": {
    "mode": "hybrid_base_plus_seats",
    "min_seats": 1,
    "max_seats": null,
    "grace_period_days": 14,
    "owner_bypass_forbidden": true
  },
  "database": null,
  "php_entrypoints": null,
  "permissions": {
    "requires_app_seat": true,
    "catalog": [
      {
        "key": "aifina.ledger.read",
        "scope_support": ["company", "holding_subtree", "holding_all"],
        "fls_fields": ["balance_minor", "overdue_minor", "journal_entries"]
      },
      {
        "key": "aifina.reconciliation.read",
        "scope_support": ["company", "holding_subtree", "holding_all"],
        "fls_fields": ["reconciliation_diff_minor", "act_pdf_ref"]
      },
      {
        "key": "aifina.reconciliation.manage",
        "scope_support": ["company", "holding_subtree"],
        "fls_fields": []
      },
      {
        "key": "aifina.payments.draft",
        "scope_support": ["company"],
        "fls_fields": ["payment_amount_minor", "recipient_account"]
      },
      {
        "key": "aifina.settings.manage",
        "scope_support": ["company", "holding_all"],
        "fls_fields": []
      }
    ],
    "role_presets": [
      {
        "key": "aifina.chief_accountant",
        "seat_kind": "internal_crm_user",
        "grants": [
          "aifina.ledger.read",
          "aifina.reconciliation.read",
          "aifina.reconciliation.manage",
          "aifina.payments.draft",
          "aifina.settings.manage"
        ]
      },
      {
        "key": "aifina.accountant",
        "seat_kind": "internal_crm_user",
        "grants": [
          "aifina.ledger.read",
          "aifina.reconciliation.read",
          "aifina.reconciliation.manage",
          "aifina.payments.draft"
        ]
      },
      {
        "key": "aifina.finance_auditor",
        "seat_kind": "internal_crm_user",
        "grants": [
          "aifina.ledger.read",
          "aifina.reconciliation.read"
        ]
      }
    ]
  },
  "entity_types": [
    {
      "type_key": "aifina.invoice",
      "acl_authority_permission": "aifina.reconciliation.read",
      "searchable": true,
      "auditable": true,
      "supports_saved_views": false,
      "supports_approvals": false,
      "drive_profile": null,
      "discussion_profile": { "allow_redacted_badge_without_seat": true },
      "privacy_retention": { "erasure_strategy": "immutable_statutory_hold", "statutory_retention_days": 1825 }
    },
    {
      "type_key": "aifina.act_reconciliation",
      "acl_authority_permission": "aifina.reconciliation.read",
      "searchable": true,
      "auditable": true,
      "supports_saved_views": false,
      "supports_approvals": true,
      "drive_profile": null,
      "discussion_profile": { "allow_redacted_badge_without_seat": true },
      "privacy_retention": { "erasure_strategy": "immutable_statutory_hold", "statutory_retention_days": 1825 }
    },
    {
      "type_key": "aifina.posting_journal",
      "acl_authority_permission": "aifina.ledger.read",
      "searchable": false,
      "auditable": true,
      "supports_saved_views": false,
      "supports_approvals": false,
      "drive_profile": null,
      "discussion_profile": null,
      "privacy_retention": { "erasure_strategy": "immutable_statutory_hold", "statutory_retention_days": 1825 }
    }
  ],
  "operations": {
    "mcp_protocol_revision": "2026-03-26",
    "mcp_tools": [
      {
        "name": "aifina_get_counterparty_balance",
        "required_permission": "aifina.ledger.read",
        "read_only": true,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      },
      {
        "name": "aifina_list_ledger_entries",
        "required_permission": "aifina.ledger.read",
        "read_only": true,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      },
      {
        "name": "aifina_reconcile_invoice_status",
        "required_permission": "aifina.reconciliation.read",
        "read_only": true,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      },
      {
        "name": "aifina_create_payment_order_draft",
        "required_permission": "aifina.payments.draft",
        "read_only": false,
        "destructive": false,
        "idempotent": true,
        "boundary_free_w9": true,
        "ui_resource_uri": null
      }
    ]
  },
  "placements": [
    {
      "placement_code": "aifina_main_nav",
      "slot": "navigation.sidebar.item",
      "i18n_title_key": "apps.aifina.nav.accounting",
      "icon": "landmark-ledger",
      "priority": 40,
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "sandboxed_frame",
      "frame_source": {
        "entry_url": "https://aifina.internal.flex1.ru/embed/workspace",
        "sandbox_flags": ["allow-scripts", "allow-forms", "allow-downloads"]
      }
    },
    {
      "placement_code": "aifina_counterparty_balance_widget",
      "slot": "entity.card.sidebar",
      "i18n_title_key": "apps.aifina.widget.counterparty_balance",
      "icon": "scale",
      "priority": 20,
      "target_filter": { "entity_types": ["sales.company"] },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "declarative_sdui",
      "sdui_source": {
        "proxyma_profile": "aifina_mtls_sibling",
        "endpoint_path": "/federated/v1/sdui/counterparty-balance",
        "timeout_ms": 1500
      }
    },
    {
      "placement_code": "aifina_company_reconciliation_tab",
      "slot": "entity.card.tab",
      "i18n_title_key": "apps.aifina.tab.reconciliation",
      "icon": "file-check-2",
      "priority": 50,
      "target_filter": { "entity_types": ["sales.company"] },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.reconciliation.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "sandboxed_frame",
      "frame_source": {
        "entry_url": "https://aifina.internal.flex1.ru/embed/counterparty-reconciliation",
        "sandbox_flags": ["allow-scripts", "allow-forms", "allow-downloads"]
      }
    },
    {
      "placement_code": "aifina_deal_postings_tab",
      "slot": "entity.card.tab",
      "i18n_title_key": "apps.aifina.tab.deal_postings",
      "icon": "receipt-russian-ruble",
      "priority": 55,
      "target_filter": { "entity_types": ["sales.deal"] },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "sandboxed_frame",
      "frame_source": {
        "entry_url": "https://aifina.internal.flex1.ru/embed/deal-accounting",
        "sandbox_flags": ["allow-scripts", "allow-forms", "allow-downloads"]
      }
    },
    {
      "placement_code": "aifina_ks2_accounting_tab",
      "slot": "entity.card.tab",
      "i18n_title_key": "apps.aifina.tab.ks2_accounting",
      "icon": "building-2",
      "priority": 60,
      "target_filter": { "entity_types": ["construction.ks2_act"] },
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.ledger.read"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "sandboxed_frame",
      "frame_source": {
        "entry_url": "https://aifina.internal.flex1.ru/embed/ks2-postings",
        "sandbox_flags": ["allow-scripts", "allow-forms", "allow-downloads"]
      }
    },
    {
      "placement_code": "aifina_settings_panel",
      "slot": "settings.module.panel",
      "i18n_title_key": "apps.aifina.settings.title",
      "icon": "sliders-horizontal",
      "priority": 30,
      "access_gate": {
        "require_app_seat": true,
        "required_capabilities": ["aifina.settings.manage"],
        "min_tariff_feature": "accounting.aifina_federation.enabled"
      },
      "render_mode": "sandboxed_frame",
      "frame_source": {
        "entry_url": "https://aifina.internal.flex1.ru/embed/settings",
        "sandbox_flags": ["allow-scripts", "allow-forms"]
      }
    }
  ],
  "event_wiring": {
    "publishes_core_contracts": [
      "aifina.posting.confirmed.v1",
      "aifina.payment.reconciled.v1",
      "aifina.reconciliation.discrepancy.v1"
    ],
    "subscribes_core_contracts": [
      "core.finance.document_ready.v1",
      "billing.subledger.journal_ready.v1"
    ]
  },
  "blueprint_pack": null,
  "external_runtime": {
    "auth_strategy": "mtls_hmac_proxyma",
    "webhook_endpoint_profile": "aifina_mtls_sibling",
    "pii_policy": "certified_ru_processor_dpa",
    "external_mcp": {
      "transport": "streamable_http",
      "endpoint_url": "https://aifina.internal.flex1.ru/mcp",
      "resource_indicator": "https://aifina.internal.flex1.ru/mcp",
      "namespace_prefix": "aifina",
      "max_call_timeout_ms": 10000,
      "pinned_tools": [
        {
          "name": "aifina_get_counterparty_balance",
          "schema_sha256": "1111111111111111111111111111111111111111111111111111111111111111",
          "declared_read_only": true,
          "effective_hitl_policy": "auto_read_only_verified"
        },
        {
          "name": "aifina_list_ledger_entries",
          "schema_sha256": "2222222222222222222222222222222222222222222222222222222222222222",
          "declared_read_only": true,
          "effective_hitl_policy": "auto_read_only_verified"
        },
        {
          "name": "aifina_reconcile_invoice_status",
          "schema_sha256": "3333333333333333333333333333333333333333333333333333333333333333",
          "declared_read_only": true,
          "effective_hitl_policy": "auto_read_only_verified"
        },
        {
          "name": "aifina_create_payment_order_draft",
          "schema_sha256": "4444444444444444444444444444444444444444444444444444444444444444",
          "declared_read_only": false,
          "effective_hitl_policy": "confirm_on_write"
        }
      ]
    }
  }
}
```

---

### 3.2. Единый SSO, делегация активной роли/компании и мгновенный отзыв

`SiblingSsoDelegationService` реализует бесшовный вход в `iFina` без повторного логина и **без передачи сессионного токена CRM** (**Zero Token Passthrough**).

```mermaid
sequenceDiagram
    autonumber
    participant Browser as Оболочка FlexCRM (SPA)
    participant CRM as apps/crm (VerticalHost / SiblingSsoDelegationService)
    participant Redis as Redis Cluster ({authz:<acc>})
    participant PXM as Proxyma (mTLS + HMAC)
    participant IFina as iFina (embed / API)

    Browser->>CRM: POST /api/v1/vertical-host/sibling/launch-token<br/>{app_slug: "aifina", placement_code, entity_ref}
    CRM->>CRM: Tx0: 7-контурный AccessCheck +<br/>TariffGate::requireAppSeat(app:accounting) +<br/>проверка active_role_id и active_company_id
    CRM->>Redis: Проверить app_grant_epoch:<installed_app_id>
    CRM-->>Browser: 200 OK {launch_token (Ed25519, single-use, TTL 60s),<br/>aud: "https://aifina.internal.flex1.ru", nonce}
    Browser->>IFina: postMessage({type: "flexcrm:init", launch_token, theme, locale, active_company_id})
    IFina->>PXM: Back-channel redeem(launch_token) (mTLS + RFC 8707 + PKCE/nonce)
    PXM->>CRM: POST /internal/v1/crm/vertical-host/sibling/redeem-token (FlexCrm-* headers)
    CRM->>CRM: Однократное гашение jti + выдача Ed25519 OBO AccessToken (TTL 900s)
    CRM-->>IFina: {access_token, claims: {account_id, active_company_id, visible_company_ids,<br/>actor_user_id, active_role_id, seat_allocation_id, seat_mode, 4 epochs, granted_scopes}}
    IFina-->>Browser: postMessage({type: "aifina:ready"})
```

#### Структура подписанных клеймов делегированного токена (`Ed25519`, `RFC 8707`, `RFC 8693 OBO`)
```json
{
  "iss": "https://identity.flex1.ru",
  "sub": "01960000-0000-7000-8000-000000000777",
  "aud": "https://aifina.internal.flex1.ru",
  "jti": "0196fa00-1122-7333-8444-555566667777",
  "iat": 1796131200,
  "exp": 1796132100,
  "act": { "sub": "service:crm.vertical_host" },
  "flexcrm": {
    "account_id": "01960000-0000-7000-8000-000000000042",
    "active_company_id": "01960000-0000-7000-8000-000000000201",
    "visible_company_ids": ["01960000-0000-7000-8000-000000000201"],
    "company_mode": "single",
    "active_role_id": "01960000-0000-7000-8000-000000000901",
    "tariff_slot": "app:accounting",
    "app_seat_allocation_id": "01960000-0000-7000-8000-000000008812",
    "seat_access_mode": "read_write",
    "epochs": {
      "rev_epoch": 5,
      "policy_epoch": 17,
      "role_epoch": 12,
      "app_seat_epoch": 64
    },
    "granted_scopes": [
      "aifina.ledger.read",
      "aifina.reconciliation.read",
      "aifina.reconciliation.manage",
      "aifina.payments.draft"
    ]
  }
}
```

#### Реакция на переключение компании/роли и мгновенный отзыв доступа
1. **Переключение активной компании (`flexcrm.active_company_id`) или единственной активной роли (`SwitchActiveRoleAction`):**
   - Оболочка FlexCRM вызывает `ResolvePlacementsQuery` и `IssueSiblingLaunchTokenAction` с новым контекстом.
   - Если новая активная роль сохраняет права `aifina.*` и у пользователя есть `app:accounting` — iframe получает событие `flexcrm:context_changed` с новым `launch_token` и мгновенно переключает юрлицо/права внутри `iFina` без перезагрузки страницы.
   - Если новая роль не обладает правами `aifina.*` — `PlacementResolver` исключает placement из видимых, оболочка немедленно размонтирует iframe и перенаправляет пользователя на базовый экран.
2. **Деградация в `read_only_over_quota` (день 14 грейса `ADR-N23`):**
   - Клейм `seat_access_mode` становится `"read_only_degraded"`, из `granted_scopes` автоматически вырезаются все мутирующие права (`aifina.reconciliation.manage`, `aifina.payments.draft`, `aifina.settings.manage`). Бухгалтер продолжает просматривать ОСВ и сверки без потери данных.
3. **Мгновенный отзыв (`RevokeSiblingSessionsAction`):**
   - При отзыве `app:accounting`, деактивации сотрудника (`org.user.deactivated`) или отзыве роли:
     1. Удаляется/инкрементируется ключ `{authz:<acc>}:app_grant_epoch:<installed_app_id>` в Redis Cluster.
     2. В `iFina` через `Proxyma` уходит подписанное уведомление **Standard Webhooks 1.0** (`webhook-id`, `webhook-timestamp`, `webhook-signature`) `flexcrm.sibling.session_revoked.v1` с `(account_id, actor_user_id, min_valid_app_seat_epoch, min_valid_role_epoch)`.
     3. `iFina` немедленно аннулирует локальные сессии пользователя с устаревшими эпохами и закрывает открытые сокеты/экраны.

---

### 3.3. Встраивание UI через `AppPlacements` в сделки, контрагентов, акты КС-2 и глобальное меню

Сервис **`PlacementResolver`** (`GET /api/v1/ui/placements?slot={slot}&entity_ref={ref}`) вычисляет в `Tx0` строгое 5-факторное пересечение (кэш Redis Cluster `{ui:<acc>}:placements:<user>:<company>:<role_epoch>:<seat_epoch>`):

$$\text{VisiblePlacements} = \text{InstallActive}(\text{acc}, \text{aifina}) \cap \text{TariffAllows}(\text{acc}, \text{app:accounting}) \cap \text{HasAppSeat}(\text{acc}, \text{user}, \text{app:accounting}) \cap \text{RoleHasCaps} \cap \text{TargetMatches}$$

| Точка встраивания (`slot`) | Контекст CRM (`target_filter`) | Режим рендера | Содержимое и UX-взаимодействие |
|---|---|---|---|
| **`navigation.sidebar.item`** (`aifina_main_nav`) | Глобальное левое меню FlexCRM | `sandboxed_frame` | Полноэкранный раздел «Учёт iFina» под единой шапкой и переключателем компаний FlexCRM: Главная книга, ОСВ, платёжный календарь, выписки банка, 1С-обмен. |
| **`entity.card.sidebar`** (`aifina_counterparty_balance_widget`) | Карточка контрагента `sales.company` | **`declarative_sdui`** | Нативный виджет (Web + Mobile): текущее сальдо по сч. 62/60, сумма просроченной дебиторки, дата последней оплаты, статус открытых актов сверки. JSON SDUI проходит серверный **`SduiPayloadSanitizer` (`FieldPolicyEnforcer`)** — скрытые FLS поля удаляются до отправки в браузер. |
| **`entity.card.tab`** (`aifina_company_reconciliation_tab`) | Карточка контрагента `sales.company` | `sandboxed_frame` | Вкладка «Сверка и взаиморасчёты iFina»: реестр счетов `aifina.invoice`, формирование и подписание актов сверки `aifina.act_reconciliation`, детализация по договорам. |
| **`entity.card.tab`** (`aifina_deal_postings_tab`) | Карточка сделки `sales.deal` | `sandboxed_frame` | Вкладка «Проводки и оплаты iFina»: привязанные проводки `aifina.posting_journal`, факт разноски банковских платежей, маржинальность сделки по данным бухучёта, кнопка создания черновика платежа/счёта. |
| **`entity.card.tab`** (`aifina_ks2_accounting_tab`) | Карточка акта КС-2 **`construction.ks2_act`** | `sandboxed_frame` | Вкладка «Бухучёт КС-2 в iFina»: статус отражения КС-2/КС-3 в Главной книге (`core.finance.document_ready.v1`), номер проводки, статус УПД/691@ и расчётов с заказчиком/субподрядчиком. **Ноль импортов между `Construction` и `iFina`:** связка декларативна через `target_filter.entity_types = ["construction.ks2_act"]`! |
| **`settings.module.panel`** (`aifina_settings_panel`) | Настройки модулей CRM | `sandboxed_frame` | Сопоставление юрлиц холдинга (`flexcrm.active_company_id` ↔ организации в `iFina`), маппинг статей доходов/расходов и монитор расхождений сверки. |

#### Контракт безопасности `sandboxed_frame` и PostMessage Bridge v1
- Атрибут iframe строго: `sandbox="allow-scripts allow-forms allow-downloads"` (**без `allow-same-origin`**, что исключает доступ к cookies/localStorage оболочки FlexCRM).
- Строгий `CSP frame-src https://aifina.internal.flex1.ru` и `targetOrigin` pinning при каждом `postMessage`.
- Поддерживаемые команды PostMessage Bridge:
  - `flexcrm -> aifina`: `flexcrm:init`, `flexcrm:context_changed` (смена компании/роли/темы/локали), `flexcrm:token_refresh`.
  - `aifina -> flexcrm`: `aifina:ready`, `aifina:resize_height`, `aifina:navigate_entity` (глубокий переход в карточку `sales.deal:<uuid>`, `sales.company:<uuid>`, `construction.ks2_act:<uuid>` — оболочка валидирует формат `EntityRef` перед навигацией), `aifina:toast`.

---

### 3.4. Сопоставление внешних `EntityRef` (`aifina.invoice`, `aifina.act_reconciliation`, `aifina.posting_journal`)

Чтобы внешние учётные документы из БД `iFina` бесшовно участвовали в связях (`Relations`), обсуждениях (`Chatom`), задачах (`Tasks`) и проверках доступа (`EntityAuthority`) без дублирования Главной книги в `acc_<hex>`, в схеме **`integration`** хранится лёгкая проекция ссылок **`integration.aifina_entity_links`** (PG 19, 4 `InitPlan` `FORCE RLS` политики на `flexcrm.*`, 0 cross-schema FK):

```sql
-- =============================================================================
-- SCHEMA: integration (DB: acc_<hex>, owner: crm_core_owner, runtime: crm_core_runtime)
-- =============================================================================
CREATE SCHEMA IF NOT EXISTS integration;

-- 1. Сопоставление локальных сущностей CRM/вертикалей с внешними EntityRef iFina
CREATE TABLE integration.aifina_entity_links (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    external_entity_type    text COLLATE "C" NOT NULL
        CHECK (external_entity_type IN (
            'aifina.invoice',
            'aifina.act_reconciliation',
            'aifina.posting_journal'
        )),
    external_entity_id      uuid NOT NULL,                 -- ID в собственной БД iFina
    external_entity_ref     text COLLATE "C" GENERATED ALWAYS AS (external_entity_type || ':' || external_entity_id::text) STORED,
    external_doc_number     text COLLATE "C" NOT NULL,
    external_doc_date       date NOT NULL,
    external_status         text COLLATE "C" NOT NULL,     -- 'draft' | 'posted' | 'partially_paid' | 'paid' | 'discrepancy' | 'voided'
    local_entity_ref        text COLLATE "C" NOT NULL,     -- напр. 'sales.deal:<uuid>', 'sales.company:<uuid>', 'construction.ks2_act:<uuid>'
    link_role               text COLLATE "C" NOT NULL
        CHECK (link_role IN ('primary_source', 'counterparty', 'posting_result', 'reconciliation_subject')),
    accounting_account_code text COLLATE "C",              -- напр. '62.01', '62.02', '60.01', '90.01'
    total_net_minor         bigint NOT NULL DEFAULT 0,
    total_vat_minor         bigint NOT NULL DEFAULT 0,
    total_gross_minor       bigint NOT NULL DEFAULT 0 CHECK (total_gross_minor = total_net_minor + total_vat_minor),
    currency                char(3) NOT NULL DEFAULT 'RUB',
    last_operation_id       uuid NOT NULL,
    last_synced_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, external_entity_type, external_entity_id, local_entity_ref, link_role)
);

CREATE INDEX idx_aifina_links_local_ref
    ON integration.aifina_entity_links (account_id, company_id, local_entity_ref)
    INCLUDE (external_entity_type, external_entity_id, external_doc_number, external_status, total_gross_minor);

CREATE INDEX idx_aifina_links_ext_ref
    ON integration.aifina_entity_links (account_id, company_id, external_entity_type, external_entity_id);
```

#### Поведение в `EntityAuthority` (`entities.get_summary_batch` и `RedactedEntityBadge`)
- При запросе `entities.get_summary_batch` по `aifina.invoice:<uuid>`, `aifina.act_reconciliation:<uuid>` или `aifina.posting_journal:<uuid>`:
  - **Сотрудник с `app:accounting` + правом `aifina.ledger.read` / `aifina.reconciliation.read`:** получает полное превью (номер документа, дата, статус проводки/оплаты, сумма с прогоном через `FieldPolicyEnforcer`, глубокую ссылку на соответствующий `AppPlacement` `iFina`).
  - **Сотрудник с `plan:base` без `app:accounting` (упоминание в чате сделки/задаче):** получает обезличенный **`RedactedEntityBadge`** (`{entity_ref, title: "Документ учёта iFina #...", badge_kind: "accounting_restricted", amount: null}` — 0 утечек финансовых сумм и сальдо; для `aifina.posting_journal` без права — `not_found`, анти-оракул `ADR-N12`).

---

### 3.5. Сохранение N−1 `AiFinaExportPort` (pull/ack курсора сч. 62) и двусторонняя сверка без повторных проводок

По решению **`CF-22`** и **`ADR-N24`** существующий контракт **`AiFinaExportPort`** (курсорный `pull/ack` расчётов с покупателями по счёту 62) **сохраняется на период N−1 без ломающих изменений**, но переводится на единый транзакционный Outbox-конвейер **S05/S06**, общий с прямым push-потоком `core.finance.document_ready.v1`.

#### Таблицы S05/S06 синхронизации, курсоров N−1 сч. 62 и реестра сверки (`integration.*`)
```sql
-- 2. Намерения и Outbox-журнал синхронизации с iFina (S05: intent before remote effect; S06: worker fencing + uncertain retention)
CREATE TABLE integration.aifina_sync_intents (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    operation_id            uuid NOT NULL UNIQUE,          -- ключ сквозной реконсиляции
    idempotency_key         char(64) NOT NULL,             -- SHA-256(acc|comp|sourceRef|revision|kind)
    source_event_type       text COLLATE "C" NOT NULL
        CHECK (source_event_type IN (
            'core.finance.document_ready.v1',
            'billing.subledger.journal_ready.v1',
            'legacy.account62.export.v1'
        )),
    source_entity_ref       text COLLATE "C" NOT NULL,
    document_revision       integer NOT NULL DEFAULT 1 CHECK (document_revision >= 1),
    accounting_account_code text COLLATE "C" NOT NULL,     -- '62.01' | '62.02' | '60.01' | '90.01'
    total_net_minor         bigint NOT NULL,
    total_vat_minor         bigint NOT NULL,
    total_gross_minor       bigint NOT NULL CHECK (total_gross_minor = total_net_minor + total_vat_minor),
    payload_jcs             jsonb NOT NULL,
    payload_jcs_sha256      char(64) NOT NULL,
    delivery_state          text COLLATE "C" NOT NULL DEFAULT 'pending'
        CHECK (delivery_state IN (
            'pending', 'in_flight', 'uncertain', 'delivered_awaiting_posting',
            'posted_confirmed', 'discrepancy_flagged', 'dead_letter'
        )),
    fence_token             bigint NOT NULL DEFAULT 0,     -- S06: монотонный fencing token воркера
    locked_until            timestamptz,
    attempt_count           integer NOT NULL DEFAULT 0,
    aifina_journal_entry_id uuid,                          -- заполняется при aifina.posting.confirmed.v1
    cursor_seq              bigint GENERATED ALWAYS AS IDENTITY, -- монотонный курсор для N-1 pull/ack сч. 62
    last_error_code         text COLLATE "C",
    created_at              timestamptz NOT NULL DEFAULT now(),
    updated_at              timestamptz NOT NULL DEFAULT now(),
    UNIQUE (account_id, company_id, idempotency_key)
);

CREATE INDEX idx_aifina_intents_dispatch
    ON integration.aifina_sync_intents (account_id, delivery_state, locked_until, cursor_seq);

CREATE INDEX idx_aifina_intents_account62_cursor
    ON integration.aifina_sync_intents (account_id, company_id, cursor_seq)
    WHERE accounting_account_code LIKE '62%';

-- 3. Курсоры N-1 AiFinaExportPort (pull/ack сч. 62)
CREATE TABLE integration.aifina_export_cursors (
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    stream_code             text COLLATE "C" NOT NULL DEFAULT 'account_62_receivables',
    acked_cursor_seq        bigint NOT NULL DEFAULT 0 CHECK (acked_cursor_seq >= 0),
    last_ack_operation_id   uuid,
    last_ack_receipt_sha256 char(64),
    acked_at                timestamptz,
    updated_at              timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, company_id, stream_code)
);

-- 4. Журнал ежедневной сверки контрольных сумм (Control Totals: 0 копеек расхождения)
CREATE TABLE integration.aifina_reconciliation_runs (
    id                      uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id              uuid NOT NULL,
    company_id              uuid NOT NULL,
    period_start            date NOT NULL,
    period_end              date NOT NULL,
    accounting_account_code text COLLATE "C" NOT NULL,
    crm_operation_count     integer NOT NULL,
    aifina_operation_count  integer NOT NULL,
    crm_net_minor           bigint NOT NULL,
    aifina_net_minor        bigint NOT NULL,
    crm_vat_minor           bigint NOT NULL,
    aifina_vat_minor        bigint NOT NULL,
    crm_gross_minor         bigint NOT NULL,
    aifina_gross_minor      bigint NOT NULL,
    diff_gross_minor        bigint GENERATED ALWAYS AS (crm_gross_minor - aifina_gross_minor) STORED,
    status                  text COLLATE "C" NOT NULL
        CHECK (status IN ('matched_zero_drift', 'discrepancy_detected', 'resolved')),
    missing_operation_ids   uuid[] NOT NULL DEFAULT ARRAY[]::uuid[],
    discrepancy_task_id     uuid,                          -- автосозданная задача бухгалтеру в Tasks
    executed_at             timestamptz NOT NULL DEFAULT now()
);

-- 4 раздельные InitPlan FORCE RLS политики на всех 4 таблицах integration.aifina_*
DO $$
DECLARE
    tbl text;
BEGIN
    FOREACH tbl IN ARRAY ARRAY[
        'aifina_entity_links', 'aifina_sync_intents',
        'aifina_export_cursors', 'aifina_reconciliation_runs'
    ] LOOP
        EXECUTE format('ALTER TABLE integration.%I ENABLE ROW LEVEL SECURITY', tbl);
        EXECUTE format('ALTER TABLE integration.%I FORCE ROW LEVEL SECURITY', tbl);

        EXECUTE format(
            'CREATE POLICY p_int_%1$s_sel ON integration.%1$I AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
             USING (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_int_%1$s_ins ON integration.%1$I AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
             WITH CHECK (account_id = (SELECT access.ctx_account_id())
                AND company_id = (SELECT NULLIF(current_setting(''flexcrm.active_company_id'', true), '''')::uuid))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_int_%1$s_upd ON integration.%1$I AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
             USING (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))
             WITH CHECK (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))', tbl
        );
        EXECUTE format(
            'CREATE POLICY p_int_%1$s_del ON integration.%1$I AS PERMISSIVE FOR DELETE TO crm_core_runtime
             USING (account_id = (SELECT access.ctx_account_id())
                AND company_id = ANY((SELECT access.ctx_visible_company_ids())))', tbl
        );
    END LOOP;
END $$;

REVOKE ALL ON SCHEMA integration FROM PUBLIC;
GRANT USAGE ON SCHEMA integration TO crm_core_runtime, crm_core_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON
    integration.aifina_entity_links, integration.aifina_sync_intents,
    integration.aifina_export_cursors, integration.aifina_reconciliation_runs
TO crm_core_runtime, crm_core_worker;
```

#### Сохранённый N−1 контракт `AiFinaExportPort` (pull/ack курсора сч. 62) и защита от двойных проводок
```php
<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

/**
 * N-1 сохранённый фасад (CF-22, ADR-N24) поверх integration.aifina_sync_intents + aifina_export_cursors.
 * Обеспечивает обратную совместимость pull/ack курсора сч. 62 без дублирования проводок с push-потоком.
 */
interface AiFinaExportPort
{
    /**
     * Выбирает батч неподтверждённых записей сч. 62 с cursor_seq > $afterCursorSeq.
     * Возвращает стабильные operation_id и idempotency_key из integration.aifina_sync_intents.
     */
    #[\NoDiscard]
    public function pullAccount62Batch(
        string $accountId,
        string $companyId,
        ?int $afterCursorSeq = null,
        int $limit = 100,
    ): AiFinaExportBatch;

    /**
     * Идемпотентно продвигает курсор сч. 62 только при совпадении контрольной суммы батча
     * и переводе operation_id в delivered_awaiting_posting / posted_confirmed.
     */
    #[\NoDiscard]
    public function ackAccount62Cursor(
        string $accountId,
        string $companyId,
        int $upToCursorSeq,
        string $ackOperationId,
        string $batchReceiptSha256,
    ): AiFinaCursorAckResult;
}
```

#### Пятирубежная гарантия «0 повторных проводок» (S01 + S05 + S06)
1. **Единый источник истины для Push и N−1 Pull (`aifina_sync_intents`):** и `AiFinaOutboxDispatcher` (push), и `LegacyAiFinaExportFacade` (N−1 pull/ack сч. 62) читают **одну и ту же строку** с общим `operation_id` и `idempotency_key = SHA-256(account_id | company_id | source_entity_ref | document_revision | document_kind)`. Даже если один документ попал в `iFina` и через N−1 pull, и через push-событие, `iFina` дедуплицирует его по `UNIQUE(account_id, company_id, operation_id)` / `idempotency_key` и возвращает уже существующий `aifina_journal_entry_id`.
2. **Обработка сетевых таймаутов (`uncertain` retention, S05/S06):** при обрыве HTTP/mTLS ответа от `iFina` воркер **никогда** не переотправляет `POST` вслепую. Строка переводится в `delivery_state = 'uncertain'`. Перед повторной отправкой реконсилятор вызывает идемпотентный `GET /federated/v1/operations/{operation_id}` через `Proxyma`: если проводка уже создана в БД `iFina`, CRM фиксирует `aifina_journal_entry_id` без повторного создания.
3. **Защита от split-brain воркеров (`fence_token`, S06):** `AiFinaOutboxDispatcher` захватывает пачку через `FOR UPDATE SKIP LOCKED` с инкрементом `fence_token = fence_token + 1` и передаёт `FlexCrm-Operation-Id` + `fence_token`; опоздавший воркер не может переписать более свежий статус.
4. **Корректировки без дублей (`document_revision` / УКД 5.02):** при изменении документа (`document_revision = 2`, `supersedes_entity_ref != null`) `iFina` выполняет сторно/корректировочную проводку со ссылкой на базовый `operation_id`, не создавая вторую первичную проводку.
5. **Двусторонний обратный поток и Control Totals (0 коп. дрейфа):**
   - `aifina.posting.confirmed.v1` → обновляет `aifina_sync_intents.delivery_state = 'posted_confirmed'`, создаёт/обновляет связь `aifina.posting_journal:<uuid>` в `integration.aifina_entity_links`.
   - `aifina.payment.reconciled.v1` → обновляет статус `aifina.invoice:<uuid>` (`partially_paid` / `paid`) и публикует триггер `stage_trigger: payment_received` в `Automation` (перевод сделки `Sales` на стадию «Оплачено»).
   - `aifina.reconciliation.discrepancy.v1` + ночной джоб `AiFinaControlTotalsJob` → сравнивают `COUNT(operation_id)`, `SUM(net_minor)`, `SUM(vat_minor)`, `SUM(gross_minor)` между `acc_<hex>` и `iFina` по `(company_id, accounting_account_code, period)`. При любом ненулевом `diff_gross_minor != 0` автоматически создаётся задача бухгалтеру в `Tasks` и красный алерт в виджете `aifina_counterparty_balance_widget`.

---

### 3.6. Закреплённые федеративные MCP-инструменты `aifina_*`

По решению **`CF-22`** и **`ADR-N24`** устаревший бан префикса `aifina` в `CanonicalToolRegistry.php:21` снимается и заменяется строгим многоконтурным допуском в **`McpHub`** (`apps/ai`, `knowkit/mcp-bridge`, профиль MCP `2026-03-26`):

1. **Видимость в `tools/list`:** инструменты `aifina_*` возвращаются AI-агенту и внешнему MCP-клиенту **только** при одновременном выполнении:
   - `mod.installed_apps(slug = 'aifina').lifecycle_state IN ('active', 'grace_over_quota')`;
   - в `EntitlementSnapshot v2` активна фича `accounting.aifina_federation.enabled = true` и слот `app:accounting`;
   - у текущего актора верифицирован личный `AppSeat` слота `app:accounting` (проверен Ed25519 `custody_proof` в `access.acc_app_seat_assignments`);
   - у текущей `active_role_id` есть требуемое право `aifina.*`.
2. **Изоляция токенов (Zero Token Passthrough):** при вызове `aifina_*` `McpHub` запрашивает у `SiblingSsoDelegationService` отдельный короткоживущий RFC 8707 токен с `aud = https://aifina.internal.flex1.ru/mcp` и пересылает вызов по `streamable_http` через `Proxyma` (`max_call_timeout_ms = 10000`, с соблюдением убывающего `WireDeadlineBudget`).
3. **Защита от Tool Poisoning / Rug-Pull:** перед каждым вызовом и обновлением кэша инструментов `McpHub` проверяет совпадение **`schema_sha256`** над RFC 8785 JCS канонизацией `{name, description, inputSchema}` со значением, закреплённым в `mod.installed_apps.manifest_snapshot`. При любом несовпадении инструмент мгновенно блокируется с `403 ai.federated_tool_schema_tampered` и записью в аудит. Обратный MCP `sampling` от `iFina` строго запрещён.
4. **Taint Lattice и 152-ФЗ (`ADR-N32`):** ответы `iFina` помечаются уровнем доверия `first_party_sibling` (`certified_ru_processor_dpa`), но при работе с внешним облачным LLM все ПДн физлиц (ФИО, ИНН-12) проходят через двухпроходный PII-шлюз `ai.ai_pii_map` (при открытом ИНН-10 юрлиц).

#### Каталог закреплённых MCP-инструментов `aifina_*`

| Имя MCP-инструмента | Право AzGuard + Слот | `RO / Destr / Idemp` | Политика HITL | Вход / Выход (ключевые поля, `0 float`, `boundary_free_w9`) |
|---|---|---|---|---|
| **`aifina_get_counterparty_balance`** | `aifina.ledger.read` + `app:accounting` | `true / false / true` | `auto_read_only_verified` | **In:** `counterparty_company_ref` (`sales.company:<uuid>`), `as_of_date?` (`YYYY-MM-DD`). **Out:** `receivable_62_minor`, `payable_60_minor`, `overdue_minor`, `currency`, `open_invoices[]` (`aifina.invoice:<uuid>`). |
| **`aifina_list_ledger_entries`** | `aifina.ledger.read` + `app:accounting` | `true / false / true` | `auto_read_only_verified` | **In:** `period_start`, `period_end`, `local_entity_ref?` (`sales.deal:<uuid>` \| `construction.ks2_act:<uuid>`), `account_code?`, `cursor?`, `limit` (`<= 50`). **Out:** `entries[]` (`posting_ref`: `aifina.posting_journal:<uuid>`, `debit_account`, `credit_account`, `amount_minor`, `posted_at`), `next_cursor`. |
| **`aifina_reconcile_invoice_status`** | `aifina.reconciliation.read` + `app:accounting` | `true / false / true` | `auto_read_only_verified` | **In:** `local_entity_ref` (`commerce.invoice:<uuid>` \| `construction.ks2_act:<uuid>`) или `external_entity_ref` (`aifina.invoice:<uuid>` \| `aifina.act_reconciliation:<uuid>`). **Out:** `sync_state`, `crm_gross_minor`, `aifina_gross_minor`, `paid_minor`, `diff_minor`, `posting_refs[]`, `discrepancy_reasons[]`. |
| **`aifina_create_payment_order_draft`** | `aifina.payments.draft` + `app:accounting` | `false / false / true` | **`confirm_on_write`** (2-фазный `ConfirmationGate` + `at1:` JCS hash + личный `AppSeat` аппрувера) | **In:** `idempotency_key`, `counterparty_company_ref`, `source_entity_ref?`, `amount_minor` (`int > 0`), `vat_rate_code`, `payment_purpose`, `due_date`. **Out:** `draft_payment_order_id`, `status: "draft_awaiting_human_sign"`, `aifina_deeplink_placement`. **Запрет:** ИИ-агент **никогда** не подписывает и не отправляет платёж в банк — только создаёт черновик для человека. |

---

## 4. Матрица верификации, `VerticalComplianceSuite` и CI-гейты

Каждая нативная вертикаль и федеративное приложение обязаны на 100% проходить автоматизированный набор **`VerticalComplianceSuite`** (исполняется внутри 12-шагового `tools/bin/gate`, `ADR-N35`, `0` skipped/incomplete):

| # | Проверка в `VerticalComplianceSuite` / `tools/bin/gate` | Проверяемый инвариант |
|---|---|---|
| **1** | `ManifestSchemaV2ValidationTest` | Валидация `app-manifest.v2.json` (`Construction`, `Hospitality`, `iFina`), `owner_bypass_forbidden === true`, 0 точек в MCP-именах, `<= 64` симв. |
| **2** | `ZeroRuntimeDdlTest` | Установка `InstallAppAction` и обновление `UpgradeAppAction` выполняются строго под `crm_core_runtime` (0 `CREATE/ALTER/DROP`), 3-way SHA-256 merge не затирает пользовательские правки. |
| **3** | `FourPlusFourInitPlanRlsTest` | На каждой таблице `vert_construction.*` и `vert_hospitality.*` включён `ENABLE + FORCE RLS`, ровно 4 `PERMISSIVE` + 4 `RESTRICTIVE` политики, префикс строго `flexcrm.*`, `EXPLAIN` подтверждает `InitPlan`. |
| **4** | `ZeroCrossSchemaFkAndZeroFloatTest` | AST + `pg_catalog` проверка: 0 cross-schema FK, 0 колонок `real`/`double precision`/`money`, PHPStan запрет `float` в расчётных сервисах. |
| **5** | `OwnerWithoutAppSeatDeniedTest` | Аккаунт с 100 `plan:base` и 10 `app:construction`: владелец аккаунта (`org.account.manage_ownership`) **без** личного `AppSeat` получает `403 entitlements.app_seat_required` на вход в `Construction`/`Hospitality`/`iFina`, но успешно управляет местами (`org.seats.manage`). |
| **6** | `DeptracAndStaticIsolationTest` | Deptrac 3.0 (`--report-uncovered --fail-on-uncovered`) + `ForbidVerticalInheritanceAndCrossImportRule`: 0 `extends Packman\*`, 0 `Vertical -> Vertical`, 0 `Core -> Vertical`, 0 литералов `cns_object`/`vertical_record` в ядре. |
| **7** | `Construction421PrAndKs2StatutoryTest` | Валидация сметы 421/пр в `bwrap` вне транзакции (`S04`), запрет перевыполнения сметного объёма в КС-2, запрет удаления/мутации `accepted_final` КС-2 (`402-ФЗ`), публикация `core.finance.document_ready.v1` с точным `SUM(net)+SUM(vat)=gross`. |
| **8** | `ConstructionExternalSubcontractorIsolationTest` | Внешний пользователь с `app:construction_external` (без `plan:base`) видит только привязанный `construction.site:<uuid>`, получает `403 access.fls_oracle_blocked` при попытке фильтрации по `internal_margin_minor` / `internal_cost_cap_minor`. |
| **9** | `HospitalityTemporalNoOverlapTest` | Конкурентные бронирования одного номера на пересекающиеся даты возвращают `409 hospitality.room_period_overlap` (`23P01`), отменённая бронь не блокирует повторное бронирование; `htl_seasonal_rates` отклоняет пересекающиеся сезоны (`WITHOUT OVERLAPS`). |
| **10** | `AiFinaSsoAndPlacementVisibilityTest` | В аккаунте `100 plan:base + 2 app:accounting`: 98 сотрудников получают пустой список `aifina_*` placements и `tools/list`; 2 бухгалтера получают все 6 placements (`navigation`, `sales.company`, `sales.deal`, `construction.ks2_act`, `settings`), 60s `launch_token` одноразовый, отзыв места мгновенно шлёт Standard Webhooks 1.0 и блокирует доступ. |
| **11** | `AiFinaLegacyPullAckAndNoDoublePostingTest` | N−1 `AiFinaExportPort::pullAccount62Batch` + `ackAccount62Cursor` работает поверх `integration.aifina_sync_intents`; одновременный push и pull одного КС-2, а также искусственный таймаут (`uncertain` → reconcile by `operation_id`) дают ровно **1 проводку** и **`diff_gross_minor = 0`** в Control Totals. |
| **12** | `AiFinaFederatedMcpPinningAndHitlTest` | Префикс `aifina` разрешён в `CanonicalToolRegistry` строго при наличии `app:accounting`; изменение 1 байта `inputSchema` на стороне `iFina` блокирует тул (`403 ai.federated_tool_schema_tampered`); `aifina_create_payment_order_draft` требует 2-фазный `ConfirmationGate` (`at1:`) и создаёт только черновик. |
