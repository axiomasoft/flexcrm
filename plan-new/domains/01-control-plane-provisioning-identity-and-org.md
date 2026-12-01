# Доменная книга 01: Control Plane, Provisioning, Identity и Organization (domains/01-control-plane-provisioning-identity-and-org.md)

> **Статус:** Нормативная доменная архитектурная книга, полностью подчинённая [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (`ADR-N01`–`ADR-N10`, `ADR-N13`, `ADR-N16`–`ADR-N21`, `ADR-N34`, `ADR-N35`, `CF-01`–`CF-12`, `CF-16`, инварианты `S00`–`S18`, `S21`), [`S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](file:///home/vostrikov/projects/flexcrm/plan-new/specs/S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) и [`S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md`](file:///home/vostrikov/projects/flexcrm/plan-new/specs/S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md).  
> **Область покрытия:** Клетка `apps/central` (модули `central/Provisioning`, `central/Identity` — бывший `GlobalIdentity`) и клетка `apps/crm` (модуль `crm/Organization` — бывший `OrgStructure`, с точным разграничением ответственности с `crm/Access` и `crm/Settings`).

---

## 1. Топология двух клеток, 2-уровневая раскладка и контракты исполнения

### 1.1. Границы клеток `apps/central` (Plane 1) и `apps/crm` (Plane 2)

Архитектура FlexCRM разделяет платформу на две физические плоскости данных и 6 макро-клеток (`central`, `crm`, `files`, `messenger`, `feed`, `ai`). Настоящая книга фиксирует фундамент платформы на стыке **Plane 1 (`apps/central`)** и **Plane 2 (`apps/crm`)**:

```mermaid
flowchart LR
    subgraph P1["Plane 1: apps/central (БД flexcrm_control · cp_owner)"]
        PRV["central/Provisioning\nсхема: provisioning\n+ meta, ext"]
        IDN["central/Identity\nсхема: identity\n(Authen + Directory)"]
        ENT["central/Entitlements\nсхема: entitlements"]
        BIL["central/Billing\nсхема: billing"]
        AIM["central/AiMetering\nсхема: ai_metering"]
    end

    subgraph P2["Plane 2: apps/crm (БД acc_<hex> / template_flexcrm_vN · crm_core_owner)"]
        TB["public.tenant_binding\n+ meta.schema_migrations"]
        ORG["crm/Organization\nсхема: org\n(Account -> Company -> Dept)"]
        ACC["crm/Access\nсхема: access\n(AzGuard, AppSeats, Anti-Lockout)"]
        SET["crm/Settings\nсхема: settings\n(7-уровневый каскад)"]
    end

    PRV -->|"Clone Golden Template\n+ public.tenant_binding\n+ meta.schema_migrations"| TB
    IDN <-->|"Wire RPC (FlexCrm-*) +\nEd25519 FlexCrm-Assertion +\nOutbox identity.*"| ORG
    IDN -->|"identity.revocation_epoch.bumped.v1\n-> access.acc_epoch_fence"| ACC
    ENT -->|"EntitlementSnapshot v2\n+ custody_proof"| ACC
    ORG <-->|"Anti-Lockout + org.seats.reconcile"| ACC
    ORG -->|"Вынесенные общие настройки"| SET
```

| Ось границы | Клетка `apps/central` (Plane 1) | Клетка `apps/crm` (Plane 2) |
|---|---|---|
| **Composer-пакет клетки** | `flexcrm/app-central` (локальный PSR-4 `App\`) | `flexcrm/app-crm` (локальный PSR-4 `App\`) |
| **Целевые модули книги** | `central/Provisioning`, `central/Identity` *(бывш. `GlobalIdentity`)* | `crm/Organization` *(бывш. `OrgStructure`)* |
| **Соседние модули в клетке** | `Entitlements`, `Billing` *(бывш. `SaasBilling`)*, `AiMetering` | `Access`, `Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`, `SmartProcesses`, `Workflows`, `VerticalHost`, `Sales`, `Tasks`, `Calendar`, `Attendance`, `Commerce`, `Verticals/*` |
| **База данных PG 19** | `flexcrm_control` (коннект `control_plane`) | `acc_<hex>` (клонируется из `template_flexcrm_vN` / `acc_template_<hash>`) |
| **Владелец схем PG 19** | `cp_owner` (все 9 схем: `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace`, `integration`, `meta`, `ext`) | `crm_core_owner` (`meta`, `ext`, `public.tenant_binding`, `integration`, `org`, `access`, `settings`, `entities`, `views`, `projects`, `boards`, `mod`, `smart_process`, `workflows`, `sales`, `tasks`, `calendar`, `attendance`, `commerce`, `vert_*`) |
| **Сетевое и SQL-разведение** | 0 прямых SQL-подключений из Plane 2; межклеточное взаимодействие исключительно через подписанный Wire RPC (`FlexCrm-*`) и Outbox | 0 прямых SQL-подключений к `flexcrm_control`; запрещены общие исходники соседних клеток в Docker-образе (`ADR-N07`) |

### 1.2. Каноническая 2-уровневая раскладка модулей и PSR-4 (`ADR-N08`, `ADR-N09`)

Каждый доменный модуль располагается строго на 2 уровнях каталога `modules/<cell>/<Module>/`, подключается через нативные Composer `path`-репозитории (полный запрет ручных `spl_autoload_register`, `ADR-N05`) и не включает имя клетки в PHP namespace (`CF-02`, `CF-03`):

| Модуль (канон) | Прежнее имя (`HEAD = 47ff495`) | Корневой путь и слои (`src/*`) | PSR-4 Namespace | Composer-пакет |
|---|---|---|---|---|
| `Provisioning` | `Provisioning` | `modules/central/Provisioning/src/{Domain,Application,Infrastructure,Presentation}` | `FlexCrm\Modules\Provisioning\` | `flexcrm/mod-provisioning` |
| `Identity` | `GlobalIdentity` | `modules/central/Identity/src/{Domain,Application,Infrastructure,Presentation}` | `FlexCrm\Modules\Identity\` | `flexcrm/mod-identity` |
| `Organization` | `OrgStructure` | `modules/crm/Organization/src/{Domain,Application,Infrastructure,Presentation}` | `FlexCrm\Modules\Organization\` | `flexcrm/mod-organization` |

**Обязательные правила внутренней композиции слоёв (`ADR-N01`–`ADR-N04`, `CF-01`, `CF-04`, `CF-05`):**
1. **Двухкольцевое ядро:** нейтральное шасси `packages/{kernel,wire,outbox,runtime,testing}` (`axiomasoft/flex-*`, PSR-4 `FlexChassis\*`, `0` продуктовых литералов по `S17`) + без-I/O продуктовый `packages/sdk` (`axiomasoft/flex-sdk`, PSR-4 `FlexCrm\Sdk\*`, `0` фасадов Laravel, `0` PDO/Redis/HTTP/FS).
2. **Единый движок операций:** стандартные мутации реализуются в `Application/Actions/<VerbNoun>Action::execute(<VerbNoun>Input $in, OperationContext $ctx): <VerbNoun>Output` (`#[\NoDiscard]`), чтения — в `Application/Queries/<Get|List|Search|VerifyNoun>Query::execute(...)` (`#[\NoDiscard]`), координаторы — в `Application/Services/*Service.php`. Атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[RequiresEntitlement]`, `#[RequiresPermission]` вешаются прямо на класс сценария и компилируются AOT-компилятором `ManifestCompiler` в `bootstrap/cache/flex_manifest.php` (`~0.37 мс` в OPcache) и `contracts/<cell>/{openapi.yaml,wire.json,asyncapi.yaml,mcp-tools.json}` поверх `OperationPipeline` (`Tx0 -> Tx1 -> Tx0`).
3. **Чистые ролевые имена интерфейсов (`CF-04`):** внутри `packages/sdk` и всех модулей (`Domain/Contracts/`, `Application/Contracts/`) запрещены суффиксы `*Port` и `*Interface` (реализации именуются `Pg*`, `Redis*`, `Wire*`). На период окна N−1 прежние контракты из `HEAD = 47ff495` (`Provisioning` — 7 `*Port`, `GlobalIdentity` — 17 `*Port`, `OrgStructure` — 24 `*Port` и 7 `*Interface`) переводятся на чистые ролевые имена через Rector AST + `class_alias`.
4. **Консолидация ошибок в `DomainProblem` (`ADR-N04`):** все локальные классы исключений (`ProvisioningProblem`, `ActivatedDatabaseDropForbiddenException`, `IdentityProblem`, `OrgConcurrencyException`, `OrgHierarchyCycleException`, `OrgNotFoundException`, `OrgStructureException`, `OrgValidationException`, `HttpProblemException`, `OrgProblem`) заменяются единым `FlexChassis\Kernel\Problem\DomainProblem` (`errorCode` формата `<domain>.<snake_reason>`, `urn:flexcrm:error:<domain>:<reason>`) и единым проектором `FlexChassis\Runtime\Problem\ProblemProjector` (RFC 9457 v2 HTTP + подписанный HMAC Wire 4xx/5xx + MCP `isError: true` + `legacy_error_code` в окне N−1).

---

## 2. Модуль `central/Provisioning`

### 2.1. Роль модуля и жизненный цикл тенантной БД `acc_<hex>`

Модуль `central/Provisioning` владеет кластерным размещением тенантов, каталогом криптографически подписанных эталонных баз **Golden Template** и отказоустойчивыми сагами создания, миграции, приостановки и архивации баз данных аккаунтов `acc_<hex>`. Пользовательский MCP-доступ к операциям модуля запрещён (`— (internal)`).

**Жизненный цикл тенантной БД (`provisioning.tenant_pg_resources.lifecycle_state`):**

```mermaid
stateDiagram-v2
    [*] --> provisioning: ProvisionAccountAction
    provisioning --> active: binding + migrations + seed OK
    provisioning --> [*]: Компенсация (DROP неактивированной БД)
    active --> migrating: Fleet migration wave
    migrating --> active: Digest verified
    active --> suspended: SuspendAccountAction
    suspended --> active: Resume (оплата / разблокировка)
    active --> legal_hold: 402-ФЗ / судебное удержание
    suspended --> legal_hold: 402-ФЗ / судебное удержание
    legal_hold --> suspended: Release Legal Hold (SoD)
    suspended --> archived: S12 Archive (0 legal_hold)
    archived --> purged: S12 PITR horizon elapsed
```

> **Жёсткий инвариант `ActivatedDatabaseDropForbidden` (`S12`):** физический `DROP DATABASE` допустим **строго** в состоянии `provisioning` (компенсирующий откат до момента активации). Как только `tenant_pg_resources.lifecycle_state` переходит в `active`, прямое удаление БД программно и ролево запрещено; вывод из эксплуатации возможен только через цепочку `suspended -> archived -> purged` после проверки `legal_hold_active = false` и истечения окна PITR.

### 2.2. Сага `ProvisionAccountAction` и `SuspendAccountAction`

#### 2.2.1. Контракт операций модуля `central/Provisioning`

| Operation ID | Класс сценария (`FQCN`) | REST Method & Path | Wire RPC Path & Callers | MCP Tool | Permission | Tariff | Idempotency & HITL | Outbox Events |
|---|---|---|---|---|---|---|---|---|
| `provisioning.account.provision` | `FlexCrm\Modules\Provisioning\Application\Actions\ProvisionAccountAction` | `POST /api/v1/provisioning/accounts` *(internal admin)* | `POST /internal/v1/provisioning/accounts/provision` (`central`) | `— (internal)` | `wire.provisioning.execute` | `system:control_plane` | `Required24h (JCS)` · `HITL: None (system)` | `provisioning.account.provisioned.v1` |
| `provisioning.account.suspend` | `FlexCrm\Modules\Provisioning\Application\Actions\SuspendAccountAction` | `POST /api/v1/provisioning/accounts/{accountId}/suspend` | `POST /internal/v1/provisioning/accounts/suspend` (`central`) | `— (internal)` | `wire.provisioning.execute` | `system:control_plane` | `Required24h (JCS)` · `HITL: None (system)` | `tenancy.account.suspended.v1` |

#### 2.2.2. Пошаговая механика саги `ProvisionAccountAction` (`S04`, `S05`, `S08`, `ADR-N34`)

Вся сага координируется через `ProvisionAccountStore`, `ProvisioningSteps` и `SagaLeaseStore` с захватом фенсированной транзакционной лизы (без сессионных `pg_advisory_lock`, `S09`) и сохранением намерения каждого шага в `provisioning.tenant_pg_lifecycle_operations` **до** выполнения внешнего DBA/SQL-эффекта (`S05`). Все тяжёлые DBA-операции (клонирование БД, подключение к новому `acc_<hex>`) выполняются строго **вне** открытых транзакций `flexcrm_control` (`S04`).

| Шаг | Исполнение (Forward Path) | Проверки и инварианты | Компенсация при сбое (Compensating Path) |
|---:|---|---|---|
| **1. Резерв намерения и выбор Golden Template** | В короткой `Tx1` на `flexcrm_control`: идемпотентная регистрация операции в `provisioning.tenant_pg_lifecycle_operations` (`operation_id`, `idempotency_key`), выбор целевого кластера из `provisioning.tenant_pg_clusters`, выбор эталона со `status = 'ready'` из `provisioning.golden_templates` (`template_name ~ '^template_flexcrm_v[0-9]+$'`, физический идентификатор ревизии шаблона `acc_template_<hash>` однозначно связан с `schema_digest`), генерация `database_name = 'acc_' || hex` и вставка `provisioning.tenant_pg_resources` со статусом `provisioning`. | Проверка `pg_major = 19`; верификация подписи `ed25519_sig` (128 hex) эталона по `entitlements.cp_signing_keys` (`purpose = 'template_digest'`, `status IN ('active','verify_only')`); сверка `golden_templates.schema_digest` (64 hex SHA-256) с топологическим DAG в `architecture/manifests/tenant-migrations.json`. Расхождение дайджеста → fail-closed `provisioning.template_digest_mismatch`. | Перевод записи в `tenant_pg_lifecycle_operations` в `compensated` / `failed`, пометка чернового ресурса `tenant_pg_resources` как отменённого, освобождение `SagaLeaseStore`. |
| **2. Клонирование Golden Template (вне транзакции CP)** | Вне транзакции `flexcrm_control` (`S04`): через `TenantDatabaseProvisioner` (`TemplateDba`) на целевом кластере PG 19 выполняется `CREATE DATABASE acc_<hex> WITH TEMPLATE <template_name> OWNER crm_core_owner STRATEGY FILE_COPY` (или WAL_LOG в зависимости от конфигурации кластера). | `template_name` проходит строгий whitelist `^template_flexcrm_v[0-9]+$`; целевая БД ещё не существует; соблюдается убывающий дедлайн `S03`. | Если БД была частично создана до обрыва сети — идемпотентный `DROP DATABASE IF EXISTS acc_<hex> WITH (FORCE)` (разрешено, т.к. `lifecycle_state = 'provisioning'`, а не `active`), фиксация компенсации в `tenant_pg_lifecycle_operations`. |
| **3. Верификация `meta.schema_migrations` и запись `public.tenant_binding`** | Под ролью `crm_core_migrator` (`SET LOCAL ROLE crm_core_owner`, прямой порт `:5432`) внутри `acc_<hex>`:<br>1) Читается `meta.schema_migrations` и вычисляется фактический SHA-256 дайджест применённых миграций всех волн `wave_00`, `wave_01`, `wave_02` — сверяется побайтово с `architecture/manifests/tenant-migrations.json` и `golden_templates.schema_digest`.<br>2) Атомарно обновляется singleton-маркер `public.tenant_binding` (`WHERE binding_id = 1 AND plane_kind = 'tenant_template'`): устанавливаются `plane_kind = 'tenant_data'`, `account_id = <uuid>`, `resource_ref = 'account:' || account_id::text`, `template_version`, `schema_digest`, `legal_hold_active = false`, `bound_at = clock_timestamp()`.<br>3) При необходимости донакатываются delta-миграции через `SECURITY DEFINER meta.record_migration_applied_v1(...)`. | Проверка `CatalogVerifier` V3/V4/V8: `public.tenant_binding` имеет ровно 1 строку (`binding_id = 1`), `plane_kind = 'tenant_data'`; `meta.schema_migrations` не содержит `checksum_sha256` drift (`ERRCODE = 'P0002'`). Если строка `tenant_binding` уже привязана к другому `account_id` → жёсткий fail-closed `TenantBindingMismatch`. | Физический `DROP DATABASE IF EXISTS acc_<hex> WITH (FORCE)` (до активации БД), откат `tenant_pg_resources` из `provisioning`, запись диагностики в `tenant_pg_lifecycle_operations`. |
| **4. Начальное сидирование тенанта и Entitlements** | В транзакции на `acc_<hex>` (под `crm_core_runtime` с валидным `SET LOCAL flexcrm.*`): создание корневой компании `org.companies` (`is_root_company = true`, `company_path = 'root'`), базового подразделения `org.departments`, членства первого владельца `org.memberships` (`status = 'active'`), системной роли `account_owner` (с правом `org.account.manage_ownership` — удовлетворяет `Anti-Lockout`), записей `access.acc_epoch_fence` (`rev_epoch = 1, policy_epoch = 1, role_epoch = 1, app_seat_epoch = 1`) и `settings.settings_epochs` (`current_epoch = 1`). В Control Plane через `AccountEntitlementSeeder` (`EntitlementSeeding`): создание пулов `entitlements.cp_account_seat_pools` (`plan:base`), выдача первого места и публикация `EntitlementSnapshot v2`. | Соблюдение 4-командного InitPlan RLS и триггера `trg_anti_lockout_role_assignments`; 0 обхода `AppSeat` для владельца (`ADR-N21`). | Освобождение зарезервированных пулов/аллокаций в `entitlements.*` (компенсирующий `state = 'released'`), `DROP DATABASE IF EXISTS acc_<hex> WITH (FORCE)` (т.к. статус ещё `provisioning`), пометка операции `compensated`. |
| **5. Активация и Outbox-публикация** | В финальной транзакции `flexcrm_control`: перевод `provisioning.tenant_pg_resources.lifecycle_state = 'active'`, завершение `tenant_pg_lifecycle_operations` (`state = 'completed'`), атомарная запись события `provisioning.account.provisioned.v1` в `integration.events` / `provisioning.tenant_pg_lifecycle_outbox` (`OutboxWriter` строго внутри `Tx1`). | После коммита шага 5 включается запрет `ActivatedDatabaseDropForbidden`: любая попытка `DROP DATABASE` блокируется. | При падении доставки Outbox — ретрай через `FencedConsumer` (`S06`); сама БД не удаляется, повторный вызов с тем же `idempotency_key` возвращает идемпотентный результат `200` (`FlexCrm-Replayed: true`). |

#### 2.2.3. Механика `SuspendAccountAction`

1. Проверяет идемпотентность (`FlexCrm-Idempotency-Key` + JCS SHA-256 в `integration.wire_commands`) и текущее состояние в `provisioning.tenant_pg_resources` (`SELECT ... FOR UPDATE`).
2. Переводит `lifecycle_state` из `'active'` в `'suspended'` (при наличии `legal_hold_active = true` сохраняет флаг удержания, не нарушая `S12`).
3. Инициирует инкремент `policy_epoch` в `entitlements.cp_entitlement_epoch_heads` и `rev_epoch` по активным участникам, записывает событие `tenancy.account.suspended.v1` в `integration.events` внутри той же транзакции `flexcrm_control`.
4. Потребители в Plane 2 переводят внешние каналы и отложенные дайджесты в `suppressed_suspended` и закрывают активные сессии Reverb/Hocuspocus без удаления пользовательских данных (`ADR-N23`).

### 2.3. Схема `provisioning` и `meta` в `flexcrm_control` (PostgreSQL 19 DDL)

В `flexcrm_control` действует строгая гигиена (`REVOKE CREATE ON SCHEMA public FROM PUBLIC`, `0` таблиц в `public`). Схемы `ext` (`pgcrypto`, `btree_gist`, `ltree`), `meta` и `provisioning` принадлежат `cp_owner`:

```sql
-- Журнал миграций Control Plane (заменяет запрещённый public.migrations)
CREATE TABLE meta.schema_migrations (
    seq               integer     NOT NULL UNIQUE CHECK (seq >= 1),
    migration_id      text        PRIMARY KEY CHECK (migration_id ~ '^central:[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+$'),
    cell_id           text        NOT NULL DEFAULT 'central' CHECK (cell_id = 'central'),
    phase             text        NOT NULL CHECK (phase IN ('bootstrap_meta', 'kernel_infra', 'control_plane')),
    ddl_phase         text        NOT NULL DEFAULT 'expand' CHECK (ddl_phase IN ('expand', 'validate', 'contract')),
    checksum_sha256   char(64)    NOT NULL CHECK (checksum_sha256 ~ '^[0-9a-f]{64}$'),
    executed_by_role  text        NOT NULL CHECK (executed_by_role = 'cp_migrator'),
    execution_time_ms integer     NOT NULL CHECK (execution_time_ms >= 0),
    applied_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- Реестр кластеров PG 19 размещения тенантов
CREATE TABLE provisioning.tenant_pg_clusters (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    cluster_code       text        NOT NULL UNIQUE CHECK (cluster_code ~ '^[a-z][a-z0-9_-]{1,47}$'),
    region_code        text        NOT NULL,
    pg_major           smallint    NOT NULL DEFAULT 19 CHECK (pg_major = 19),
    pgbouncer_dsn_ref  text        NOT NULL CHECK (pgbouncer_dsn_ref LIKE 'secret://%'),
    direct_dba_dsn_ref text        NOT NULL CHECK (direct_dba_dsn_ref LIKE 'secret://%'),
    capacity_limit     integer     NOT NULL CHECK (capacity_limit >= 1),
    allocated_count    integer     NOT NULL DEFAULT 0 CHECK (allocated_count >= 0 AND allocated_count <= capacity_limit),
    status             text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'draining', 'readonly', 'retired')),
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at         timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- Реестр криптографически подписанных Golden Templates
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

-- Реестр баз данных тенантов acc_<hex>
CREATE TABLE provisioning.tenant_pg_resources (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL UNIQUE,
    subject_ref        text        NOT NULL UNIQUE CHECK (subject_ref ~ '^account:[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'),
    cluster_id         uuid        NOT NULL REFERENCES provisioning.tenant_pg_clusters(id) ON DELETE RESTRICT,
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
CREATE INDEX idx_tenant_pg_resources_wave
    ON provisioning.tenant_pg_resources (lifecycle_state, template_version, account_id);

-- Журнал саг провижининга и компенсирующих шагов (S05)
CREATE TABLE provisioning.tenant_pg_lifecycle_operations (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL,
    resource_id        uuid        NULL REFERENCES provisioning.tenant_pg_resources(id) ON DELETE RESTRICT,
    operation_kind     text        NOT NULL CHECK (operation_kind IN ('provision', 'migrate', 'suspend', 'resume', 'archive', 'purge')),
    idempotency_key    text        NOT NULL,
    current_step       text        NOT NULL,
    state              text        NOT NULL CHECK (state IN ('pending', 'in_progress', 'completed', 'compensating', 'compensated', 'failed_retryable', 'failed_permanent')),
    lease_token        uuid        NULL,
    lease_expires_at   timestamptz NULL,
    error_code         text        NULL,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at         timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, operation_kind, idempotency_key)
);

-- Модульный outbox событий жизненного цикла БД
CREATE TABLE provisioning.tenant_pg_lifecycle_outbox (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL,
    event_type         text        NOT NULL,
    payload_json       jsonb       COMPRESSION lz4 NOT NULL,
    published_at       timestamptz NULL,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp()
);
```

**Связанные таблицы Plane 2 (`wave_00`, владелец `crm_core_owner`), обновляемые сагой провижининга:**

```sql
-- Singleton-маркер привязки БД к шаблону или аккаунту (S08, ADR-N34)
CREATE TABLE public.tenant_binding (
    binding_id        smallint    PRIMARY KEY DEFAULT 1 CHECK (binding_id = 1),
    plane_kind        text        NOT NULL CHECK (plane_kind IN ('tenant_template', 'tenant_data')),
    account_id        uuid        NULL,
    resource_ref      text        NOT NULL CHECK (
        (plane_kind = 'tenant_template' AND account_id IS NULL AND resource_ref ~ '^template:template_flexcrm_v[0-9]+$') OR
        (plane_kind = 'tenant_data'     AND account_id IS NOT NULL AND resource_ref = 'account:' || account_id::text)
    ),
    template_version  integer     NOT NULL CHECK (template_version >= 1),
    schema_digest     char(64)    NOT NULL CHECK (schema_digest ~ '^[0-9a-f]{64}$'),
    legal_hold_active boolean     NOT NULL DEFAULT false,
    bound_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

-- Единый тенантный журнал миграций (0 прав у runtime/worker; запись только через meta.record_migration_applied_v1)
CREATE TABLE meta.schema_migrations (
    seq               integer     NOT NULL UNIQUE CHECK (seq >= 1),
    migration_id      text        PRIMARY KEY CHECK (migration_id ~ '^[a-z0-9_]+\.[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+$'),
    cell_id           text        NOT NULL CHECK (cell_id IN ('crm', 'files', 'messenger', 'feed', 'ai', 'chassis')),
    phase             text        NOT NULL,
    ddl_phase         text        NOT NULL DEFAULT 'expand' CHECK (ddl_phase IN ('expand', 'validate', 'contract')),
    checksum_sha256   char(64)    NOT NULL CHECK (checksum_sha256 ~ '^[0-9a-f]{64}$'),
    executed_by_role  text        NOT NULL CHECK (executed_by_role ~ '_migrator$'),
    execution_time_ms integer     NOT NULL CHECK (execution_time_ms >= 0),
    applied_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);
```

### 2.4. Роли кластера PG 19 Control Plane и матрица RLS схемы `provisioning`

Все 5 ролей клетки `central` входят в фиксированный 33-ролевой каталог `ClusterRoleCatalog` (`S07`, верификация `V1`–`V8`): у каждой роли `NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS` и закреплённый `search_path = pg_catalog`.

| Роль PG 19 | `LOGIN` | Членство (`pg_auth_members`) | Лимиты и таймауты | Канал и область применения |
|---|---:|---|---|---|
| `cp_owner` | `NO` | — | — | Единый владелец всех 9 схем `flexcrm_control` и всех их объектов |
| `cp_migrator` | `YES` | Ровно 1: `GRANT cp_owner TO cp_migrator WITH INHERIT FALSE, SET TRUE, ADMIN FALSE` (`V1`: `0` членств в `cp_maintenance`) | `CONNECTION LIMIT 8`, `lock_timeout = '2000ms'`, `idle_in_transaction_session_timeout = '30s'` | DDL-миграции `flexcrm_control` (`SET LOCAL ROLE cp_owner`), прямой порт `5432` |
| `cp_maintenance` | `YES` | — | `CONNECTION LIMIT 8`, `idle_in_transaction_session_timeout = '60s'` | `GRANT MAINTAIN` (`VACUUM` / `REPACK CONCURRENTLY`), ротация ключей, партиции `ai_metering` |
| `cp_runtime` | `YES` | — | `statement_timeout = '15s'`, `idle_in_transaction_session_timeout = '15s'` | HTTP/Wire FPM `apps/central` через PgBouncer `:6432` (`transaction` mode) |
| `cp_worker` | `YES` | — | `statement_timeout = '60s'`, `idle_in_transaction_session_timeout = '15s'` | Саги провижининга, сборка Golden Template, биллинг, снапшоты, `aifina` |

**4-командный InitPlan RLS на таблицах `meta` и `provisioning` (`ENABLE + FORCE ROW LEVEL SECURITY`):**
*(Обозначение `[ACCT] := account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)`.)*

| Таблица | Роли DML | `FOR SELECT USING` | `FOR INSERT WITH CHECK` | `FOR UPDATE USING / WITH CHECK` | `FOR DELETE USING` | `Maintenance` (`FOR ALL`) |
|---|---|---|---|---|---|---|
| `meta.schema_migrations` | `0` прав у `cp_runtime`/`cp_worker` | `(SELECT current_setting('meta.migration_cell', true)) = cell_id` *(cp_migrator)* | `(SELECT current_setting('meta.migration_cell', true)) = cell_id` | `false` / `false` | `(SELECT current_setting('flexcrm.migration_down_authorized', true)) = '1'` | `cp_maintenance` (`true`) |
| `provisioning.golden_templates` | `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `true` | `current_user = 'cp_worker'` | `current_user = 'cp_worker'` / `current_user = 'cp_worker'` | `false` | `cp_maintenance` (`true`) |
| `provisioning.tenant_pg_clusters` | `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `true` | `current_user = 'cp_worker'` | `current_user = 'cp_worker'` / `current_user = 'cp_worker'` | `false` | `cp_maintenance` (`true`) |
| `provisioning.tenant_pg_resources` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` *(только через `purged`)* | `cp_maintenance` (`true`) |
| `provisioning.tenant_pg_lifecycle_operations` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `cp_maintenance` (`true`) |
| `provisioning.tenant_pg_lifecycle_outbox` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `cp_maintenance` (`true`) |

---

## 3. Модуль `central/Identity` (Authen + Directory, бывший `GlobalIdentity`)

### 3.1. Мульти-аккаунтная модель идентичности (инварианты H1–H4)

Один физический человек (внешний бухгалтер, руководитель группы компаний, подрядчик, сотрудник холдинга) может одновременно работать в нескольких независимых аккаунтах CRM (`acc_<hex_1>`, `acc_<hex_2>`, ...). Модель **H1–H4** обеспечивает бесшовный вход при жёсткой криптографической изоляции тенантов:

| Инвариант | Наименование | Архитектурное правило |
|---|---|---|
| **H1** | **Единый глобальный субъект** | Учётная запись (`identity.users`) создаётся один раз на человека по нормализованному `email_norm` / `phone_e164` в `flexcrm_control`. Пароль (`password_hash`), MFA-факторы (`mfa_enforced`) и глобальный статус (`active`, `suspended`, `deactivated`, `erased`) едины для всех аккаунтов. |
| **H2** | **Явное членство на уровне аккаунта** | Доступ пользователя к конкретному `account_id` определяется отдельной записью в `identity.account_memberships` (создаётся через `GrantAccountMembershipAction` или принятие приглашения `TenantInvitationAcceptor`). Наличие глобального `user_id` не даёт доступа ни к одному `acc_<hex>` без активного членства. |
| **H3** | **Изоляция сессий, PAT и отзыва по `(account_id, user_id)`** | Сессии, персональные токены `fpat_v1_*` (`identity.personal_access_tokens`), эпохи отзыва (`identity.revocation_epochs`) и активная роль привязаны к паре `(account_id, user_id)`. Отзыв членства бухгалтера в Аккаунте A инкрементирует `rev_epoch` строго для `(Account_A, user_id)` и не прерывает его легитимную работу в Аккаунте B. |
| **H4** | **Межклеточная проекция без прямого SQL** | Ни одна клетка Plane 2 не имеет учётных данных к `flexcrm_control`. Верификация подлинности, актуализация профиля и синхронизация членства идут строго через подписанные `FlexCrm-Assertion`, Wire RPC (`identity.tokens.verify_pat`, `identity.actor.get_current`) и Outbox-события `identity.*` (`S11`). |

### 3.2. Таблицы схемы `identity` в `flexcrm_control` (PG 19 DDL и 4-командный InitPlan RLS)

```sql
-- 1. Глобальные субъекты (H1)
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

-- 2. Членства пользователей в аккаунтах (H2)
CREATE TABLE identity.account_memberships (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    user_id         uuid        NOT NULL REFERENCES identity.users(id) ON DELETE RESTRICT,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('invited', 'active', 'suspended', 'revoked')),
    granted_by      uuid        NULL,
    revoked_at      timestamptz NULL,
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, user_id)
);
CREATE INDEX idx_identity_memberships_user ON identity.account_memberships (user_id, status);

-- 3. Аутентифицированные сессии пользователя в контексте аккаунта (H3)
CREATE TABLE identity.sessions (
    id                uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id        uuid        NOT NULL,
    user_id           uuid        NOT NULL REFERENCES identity.users(id) ON DELETE RESTRICT,
    session_hash      char(64)    NOT NULL UNIQUE CHECK (session_hash ~ '^[0-9a-f]{64}$'),
    issued_rev_epoch  bigint      NOT NULL CHECK (issued_rev_epoch >= 1),
    impersonated_by   uuid        NULL,
    expires_at        timestamptz NOT NULL,
    revoked_at        timestamptz NULL,
    created_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_identity_sessions_account_user
    ON identity.sessions (account_id, user_id) WHERE revoked_at IS NULL;

-- 4. Персональные токены доступа PAT fpat_v1_* (H3)
CREATE TABLE identity.personal_access_tokens (
    id                 uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id         uuid        NOT NULL,
    user_id            uuid        NOT NULL REFERENCES identity.users(id) ON DELETE RESTRICT,
    token_prefix       varchar(16) NOT NULL,
    token_sha256       char(64)    NOT NULL UNIQUE CHECK (token_sha256 ~ '^[0-9a-f]{64}$'),
    allowed_scopes     text[]      NOT NULL DEFAULT '{}',
    mcp_tool_allowlist text[]      NULL,
    expires_at         timestamptz NOT NULL,
    revoked_at         timestamptz NULL,
    created_at         timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_pat_account_user
    ON identity.personal_access_tokens (account_id, user_id) WHERE revoked_at IS NULL;

-- 5. Монотонные эпохи отзыва по паре (account_id, user_id) (H3)
CREATE TABLE identity.revocation_epochs (
    account_id      uuid        NOT NULL,
    user_id         uuid        NOT NULL,
    rev_epoch       bigint      NOT NULL DEFAULT 1 CHECK (rev_epoch >= 1),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, user_id)
);
```

*(Вспомогательные таблицы директории — `identity.invitations`, `identity.two_factor_factors`, `identity.password_resets`, `identity.impersonation_sessions` — принадлежат той же схеме `identity` под владельцем `cp_owner`, обеспечивают контракты `InvitationRepository`, `TwoFactorRepository`, `PasswordResetRepository`, `ImpersonationRepository` и подчиняются тем же правилам `ENABLE + FORCE RLS`.)*

**4-командный InitPlan RLS на схеме `identity` (`[ACCT_SET] := (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL`):**

| Таблица | Роли DML | `FOR SELECT USING` | `FOR INSERT WITH CHECK` | `FOR UPDATE USING / WITH CHECK` | `FOR DELETE USING` | `Maintenance` (`FOR ALL`) |
|---|---|---|---|---|---|---|
| `identity.users` | `cp_runtime, cp_worker`: `SELECT,INSERT,UPDATE` | `[ACCT_SET]` | `[ACCT_SET]` | `[ACCT_SET]` / `[ACCT_SET]` | `false` *(152-ФЗ стирание через `status = 'erased'`)* | `cp_maintenance` (`true`) |
| `identity.account_memberships` | `cp_runtime, cp_worker`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` *(отзыв через `status = 'revoked'`)* | `cp_maintenance` (`true`) |
| `identity.sessions` | `cp_runtime, cp_worker`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `cp_maintenance` (`true`) |
| `identity.personal_access_tokens` | `cp_runtime, cp_worker`: `SELECT,INSERT,UPDATE,DELETE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `[ACCT]` | `cp_maintenance` (`true`) |
| `identity.revocation_epochs` | `cp_runtime, cp_worker`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `cp_maintenance` (`true`) |

### 3.3. Форматы и верификация: Ed25519 `FlexCrm-Assertion`, PAT `fpat_v1_*` и OAuth 2.1

#### 3.3.1. Подписанное утверждение Ed25519 `FlexCrm-Assertion`
- **Назначение:** бессессионная передача криптографически доказанной идентичности субъекта (`SignedIdentityTokens`, `SigningKeys`) от шлюза/Control Plane к клеткам Plane 2 без обращения к `flexcrm_control` на каждый HTTP-запрос.
- **Структура и канонизация (`S02`, `S11`):** JSON-полезная нагрузка строго канонизируется по **RFC 8785 (JCS)** с лексическим запретом дубликатов ключей (`StrictJsonLexicalGuard` / `DuplicateJsonKeyException`), кодируется в Base64URL и сопровождается отсоединённой подписью **Ed25519** (64 байта / 128 hex) с идентификатором ключа `kid` (`^flexcrm:ed25519:[0-9]{4}-[0-9]{2}:[a-z0-9_-]+$`).
- **Обязательные поля assertion:** `iss` (`central`), `sub` (`user_id` UUIDv7), `account_id` (UUIDv7), `session_id` (или `pat_id`), `auth_method` (`session | pat | oauth2_1`), `rev_epoch` (`>= 1`), `iat`, `exp` (короткий TTL), `scopes[]` и `jti`.
- **Fail-closed верификация (`S11`):** приёмник проверяет подпись по локально закэшированному реестру публичных ключей (`status IN ('active', 'verify_only')`), отклоняет просроченный `exp`, неизвестный/отозванный `kid`, несовпадение `account_id` с маршрутом/привязкой БД или `assertion.rev_epoch < actual_rev_epoch` (`401 identity.assertion_invalid` / `401 identity.session_revoked`).
- **Связка с межклеточным Wire RPC (`NL-WIRE-015`):** при вызове между клетками контекст субъекта транслируется в подписанном HMAC-SHA256 конверте `FlexCrm-Context` (`wire-envelope.v2.schema.json`: `account_id`, `actor_user_id`, `active_role_id`, `licensed_app_slots`, `policy_epoch`, `rev_epoch`, `role_epoch`, `app_seat_epoch`, `deadline_remaining_ms`), без префикса `X-` (в окне N−1 `LegacyHeaderAdapter` отклоняет расхождение `FlexCrm-*` и `X-FlexCrm-*` с подписанным `400 wire.header_conflict`).

#### 3.3.2. Персональные токены доступа PAT `fpat_v1_*` и `VerifyPersonalAccessTokenQuery`
- **Формат токена:** `fpat_v1_<public_prefix>_<secret_entropy>`, где:
  - `fpat_v1_` — фиксированный версионный префикс для детекции утечек в логах/секрет-сканерах (`ErrorRedactor`);
  - `<public_prefix>` — открытый индексный префикс (сохраняется в `identity.personal_access_tokens.token_prefix`, `varchar(16)`);
  - в БД сохраняется исключительно `token_sha256 = sha256(raw_token)` (`char(64) UNIQUE`), сырой токен показывается пользователю единожды при выпуске.
- **Верификация (`identity.tokens.verify_pat`):**
  - Исполняется классом `FlexCrm\Modules\Identity\Application\Queries\VerifyPersonalAccessTokenQuery` (`Wire-only`: `POST /internal/v1/identity/tokens/verify-pat`, разрешённые вызывающие клетки: `ai`, `crm`, `files`, `messenger`, `feed`, право `wire.identity.verify_pat`, `ReadOnly (rev_epoch fence)`).
  - Проверяет по `token_sha256`: существование записи, `revoked_at IS NULL`, `expires_at > clock_timestamp()`, `identity.users.status = 'active'`, активное членство в `identity.account_memberships (account_id, user_id)`, текущую `rev_epoch` из `identity.revocation_epochs`, а также возвращает суженные границы `allowed_scopes` и `mcp_tool_allowlist` (`PatAuthorization`, 5D-сужение в `McpHub`).
  - Невалидный, истёкший или отозванный PAT немедленно отклоняется fail-closed (`401 identity.pat_invalid` без утечки причины существования токена).

#### 3.3.3. OAuth 2.1 и делегация ресурсов (RFC 8707)
- **Discovery для внешних и MCP-клиентов:** `GET /.well-known/oauth-protected-resource` (в связке с `POST /mcp` на `apps/ai`) публикует метаданные авторизационного сервера `central/Identity`, поддерживаемые скоупы и обязательность `PKCE` (S256).
- **Режимы выдачи:**
  - `oauth2_1_obo_pkce` (On-Behalf-Of с PKCE для интерактивных клиентов, MCP-хостов и федеративных приложений);
  - `oauth2_1_client_credentials` (строго для сервисных профилей egress через `Proxyma`).
- **Zero Token Passthrough (RFC 8707):** каждый access token жёстко связан с целевым `aud` (например, `https://aifina.internal.flexcrm.local` для федеративного `iFina` или URL конкретной клетки FlexCRM). Внешний токен пользователя никогда не пересылается «как есть» во внешние системы; вместо этого выпускается узкий короткоживущий токен обмена (`launch_token` TTL `60s` для SSO `AppPlacement` `iFina`) с проверкой `AppSeat` (`app:accounting`).

### 3.4. Эпохи отзыва `revocation_epoch` с SLA `<= 60s` (Redis + Fallback)

Механизм `revocation_epoch` (`RevocationProof`) гарантирует, что отзыв членства (`RevokeAccountMembershipAction`), блокировка пользователя, смена пароля или отзыв всех сессий вступают в силу по всему кластеру не позднее **60 секунд** (целевой горячий путь — **`< 250 мс`**):

1. **Авторитетная запись (Control Plane):** при любом событии отзыва в `Tx1` на `flexcrm_control` выполняется атомарный инкремент:
   ```sql
   INSERT INTO identity.revocation_epochs (account_id, user_id, rev_epoch, updated_at)
   VALUES ($1, $2, 2, clock_timestamp())
   ON CONFLICT (account_id, user_id)
   DO UPDATE SET rev_epoch = identity.revocation_epochs.rev_epoch + 1,
                 updated_at = clock_timestamp()
   RETURNING rev_epoch;
   ```
   В той же транзакции `OutboxWriter` пишет событие `identity.revocation_epoch.bumped.v1` (`account_id`, `actor_user_id`, `rev_epoch`).
2. **Горячий путь доставки (`< 250 мс`):** `FencedConsumer` `RevocationEpochInvalidationConsumer` во всех 5 клетках Plane 2 (`crm/Access`, `ai/McpHub`, `files/Collab`, `messenger/Messenger`, `feed/Audit`):
   - обновляет локальную проекцию `access.acc_epoch_fence.rev_epoch = GREATEST(rev_epoch, $new)` в `acc_<hex>`;
   - обновляет ключ Redis `rev_epoch:{<account_id>}:<user_id>` с **жёстким TTL `<= 60s`**;
   - мгновенно разрывает открытые WebSocket-сессии Laravel Reverb / Hocuspocus v4 и аннулирует активные билеты `ConfirmationGate` (`at1:`).
3. **Гарантия верхнего SLA `<= 60s` и Fallback при отказе Redis:**
   - Поскольку TTL записи `rev_epoch` в Redis строго ограничен `<= 60s`, даже при полной потере асинхронного события кэш гарантированно протухает за `<= 60s` и перезагружается из авторитетного источника.
   - При недоступности Redis или `cache miss` клетка **не доверяет** устаревшему локальному кэшу (fail-closed `S11`): выполняется синхронная проверка через Wire RPC к `central/Identity` (с соблюдением `WireDeadlineBudget >= 201ms`) и сопоставление с `access.verify_epoch_fence_v1(...)` в начале `Tx1` (`S08`). Если `actual_rev_epoch > p_expected_rev_epoch`, функция возвращает `fence_ok = false, stale_dimension = 'rev_epoch'`, и транзакция немедленно прерывается (`401` / `409 PolicyEpochDrift`).

### 3.5. Реестр всех операций и событий модуля `central/Identity`

| Operation ID | Класс сценария (`FQCN`) | REST Method & Path | Wire RPC Path & Allowed Callers | MCP Tool Name | Permission | Tariff / AppSeat | Idempotency & HITL | Публикуемые события Outbox |
|---|---|---|---|---|---|---|---|---|
| `identity.actor.get_current` | `FlexCrm\Modules\Identity\Application\Queries\GetCurrentActorQuery` | `GET /api/v1/identity/me` | `POST /internal/v1/identity/actors/get-current` (`crm`, `files`, `messenger`, `feed`, `ai`) | `identity_get_current_actor` | `identity.profile.view` | `plan:base` (`ai.mcp.enabled`) | `ReadOnly` · `HITL: None` | — |
| `identity.tokens.list_personal` | `FlexCrm\Modules\Identity\Application\Queries\ListPersonalTokensQuery` | `GET /api/v1/identity/tokens` | `POST /internal/v1/identity/tokens/list-personal` (`crm`, `ai`) | `identity_list_personal_tokens` | `identity.token.view` | `plan:base` (`ai.mcp.enabled`) | `ReadOnly` · `HITL: None` | — |
| `identity.tokens.verify_pat` | `FlexCrm\Modules\Identity\Application\Queries\VerifyPersonalAccessTokenQuery` | `— (Wire-only)` | `POST /internal/v1/identity/tokens/verify-pat` (`ai`, `crm`, `files`, `messenger`, `feed`) | `— (Wire-only)` | `wire.identity.verify_pat` | `system:control_plane` | `ReadOnly (rev_epoch fence)` · `HITL: None` | — |
| `identity.membership.grant` | `FlexCrm\Modules\Identity\Application\Actions\GrantAccountMembershipAction` | `POST /api/v1/identity/memberships` | `POST /internal/v1/identity/memberships/grant` (`crm`) | `— (REST/Wire)` | `identity.membership.manage` | `plan:base` | `Required24h (JCS)` · `HITL: None (UI/Wire)` | `identity.membership.granted.v1`, `identity.profile.synced.v1` |
| `identity.membership.revoke` | `FlexCrm\Modules\Identity\Application\Actions\RevokeAccountMembershipAction` | `DELETE /api/v1/identity/memberships/{membershipId}` | `POST /internal/v1/identity/memberships/revoke` (`crm`) | `— (REST/Wire)` | `identity.membership.manage` | `plan:base` | `Required24h (JCS)` · `HITL: None (UI/Wire)` | `identity.membership.revoked.v1`, `identity.revocation_epoch.bumped.v1` |

**Потребители событий `identity.*` (`FencedConsumer`):**
- `identity.membership.granted.v1` / `revoked.v1` / `profile.synced.v1` → `crm/Organization` (`OrgMembershipSyncConsumer`), `messenger/Messenger` (`IdentityMembershipConsumer`).
- `identity.revocation_epoch.bumped.v1` → `crm/Access`, `ai/McpHub`, `files/Collab`, `messenger/Messenger`, `feed/Audit` (`RevocationEpochInvalidationConsumer`, отзыв WS/MCP/кэша `< 250ms`).

---

## 4. Модуль `crm/Organization` (бывший `OrgStructure`)

### 4.1. Двухуровневая холдинговая модель (L1 Account → L2 Company → Department `ltree`)

Модуль `crm/Organization` (`FlexCrm\Modules\Organization\`, схема `org` в БД `acc_<hex>`) реализует иерархическую структуру группы компаний внутри одного аккаунта:

1. **Уровень L1 — Account (`acc_<hex>`, `flexcrm.account_id`):** жёсткая физическая граница тенанта (отдельная БД PostgreSQL 19, закреплённая через `public.tenant_binding`).
2. **Уровень L2 — Company / LegalEntity (`org.companies`):** юридические лица и филиалы холдинга, образующие дерево (`parent_id` + материализованный путь `company_path ext.ltree` с GiST-индексом `siglen=64`). В каждом аккаунте существует **ровно одна** корневая компания (`is_root_company = true`, гарантируется частичным уникальным индексом `uq_org_single_root_company`).
3. **Подразделения (`org.departments`):** оргструктура внутри конкретной компании L2 (`company_id`, `parent_id`, материализованный путь `dept_path ext.ltree` с GiST-индексом `siglen=128`, руководитель `head_user_id`). Запрет циклов при перемещении узла под собственное поддерево (`org.hierarchy_cycle`, заменяет legacy `OrgHierarchyCycleException`), сериализация перестроек дерева через транзакционную блокировку `pg_advisory_xact_lock` (`S09`).
4. **Участие сотрудников (`org.memberships`):** привязка `user_id` к компании `company_id` и основному отделу `primary_dept_id` (`dept_path`), с разделением типа занятости `seat_kind IN ('internal_employee', 'external_collaborator')` и статуса `status IN ('active', 'suspended', 'deactivated')`.

**Контекст видимости и записи (GUC `flexcrm.*`, `S08`, `CF-07`):**
В начале каждой `Tx1` после проверки `public.tenant_binding` и `access.verify_epoch_fence_v1()` через `SET LOCAL` фиксируются транзакционные переменные:
- `flexcrm.account_id` (`uuid`) — идентификатор аккаунта L1;
- `flexcrm.active_company_id` (`uuid`) — единственная активная компания L2, в которую разрешены операции записи (`INSERT`/`UPDATE`/`DELETE`);
- `flexcrm.company_mode` (`single | subtree | holding`) — режим чтения по холдингу;
- `flexcrm.visible_company_ids` (CSV `uuid`) — предвычисленный в `Tx0` список компаний L2, доступных субъекту;
- `flexcrm.actor_user_id` (`uuid`), `flexcrm.active_role_id` (`uuid`, инвариант `|active_roles| = 1`), `flexcrm.org_scope_ltree` (`ext.ltree`), `flexcrm.licensed_slots` (CSV `slot_key`), `flexcrm.correlation_id` (`uuid`).

### 4.2. Таблицы схемы `org`, функция `org.resolve_visible_companies_v1()` и 4-командный InitPlan RLS

```sql
-- WAVE 01: org (Owner: crm_core_owner)
CREATE SCHEMA IF NOT EXISTS org AUTHORIZATION crm_core_owner;

CREATE TABLE org.companies (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    parent_id       uuid        NULL REFERENCES org.companies(id) ON DELETE RESTRICT,
    company_path    ext.ltree   NOT NULL,
    is_root_company boolean     NOT NULL DEFAULT false,
    title           text        NOT NULL,
    inn             varchar(12) NULL,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_org_companies_path
    ON org.companies USING gist (company_path ext.gist_ltree_ops(siglen=64));
CREATE UNIQUE INDEX uq_org_single_root_company
    ON org.companies (account_id) WHERE is_root_company = true;

CREATE TABLE org.departments (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL REFERENCES org.companies(id) ON DELETE RESTRICT,
    parent_id       uuid        NULL REFERENCES org.departments(id) ON DELETE RESTRICT,
    dept_path       ext.ltree   NOT NULL,
    head_user_id    uuid        NULL,
    title           text        NOT NULL,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX idx_org_departments_company_path
    ON org.departments USING gist (company_id, dept_path ext.gist_ltree_ops(siglen=128));

CREATE TABLE org.memberships (
    id              uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NOT NULL REFERENCES org.companies(id) ON DELETE RESTRICT,
    user_id         uuid        NOT NULL,
    primary_dept_id uuid        NULL REFERENCES org.departments(id) ON DELETE SET NULL,
    dept_path       ext.ltree   NOT NULL DEFAULT 'root'::ext.ltree,
    status          text        NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'suspended', 'deactivated')),
    seat_kind       text        NOT NULL DEFAULT 'internal_employee' CHECK (seat_kind IN ('internal_employee', 'external_collaborator')),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (company_id, user_id)
);
CREATE INDEX idx_org_memberships_company_user
    ON org.memberships (company_id, user_id, status);

-- Каноническая STABLE PARALLEL SAFE функция для некоррелированного InitPlan RLS
CREATE OR REPLACE FUNCTION org.resolve_visible_companies_v1()
RETURNS uuid[]
LANGUAGE sql
STABLE
PARALLEL SAFE
SET search_path = pg_catalog, org, pg_temp
AS $$
    SELECT CASE
        WHEN NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '') IS NOT NULL THEN
            string_to_array(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ',')::uuid[]
        WHEN NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '') IS NOT NULL THEN
            ARRAY[pg_catalog.current_setting('flexcrm.active_company_id', true)::uuid]
        ELSE ARRAY[]::uuid[]
    END;
$$;
REVOKE ALL ON FUNCTION org.resolve_visible_companies_v1() FROM PUBLIC;
```

**Матрица 4-командного InitPlan RLS на схеме `org` (`RlsPolicyBuilder`, `CF-08`, `V4`, `V5`):**
*(Обозначения: `[ACCT] := account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)`, `[COMP_R] := company_id = ANY((SELECT org.resolve_visible_companies_v1()))`, `[COMP_W] := company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)`.)*

| Таблица (`ENABLE + FORCE RLS`) | Роли DML | `FOR SELECT USING` | `FOR INSERT WITH CHECK` | `FOR UPDATE USING / WITH CHECK` | `FOR DELETE USING` | `Maintenance` (`FOR ALL`) |
|---|---|---|---|---|---|---|
| `org.companies` | `crm_core_runtime, crm_core_worker` | `[ACCT] AND id = ANY((SELECT org.resolve_visible_companies_v1()))` | `[ACCT]` | `[ACCT] AND id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)` / `[ACCT]` | `false` *(архивация через `status = 'archived'`)* | `crm_core_maintenance` (`true`) |
| `org.departments` | `crm_core_runtime, crm_core_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` | `crm_core_maintenance` (`true`) |
| `org.memberships` | `crm_core_runtime, crm_core_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` | `crm_core_maintenance` (`true`) |

> **Инвариант `V7` и `V5`:** все вызовы `current_setting(...)` и `org.resolve_visible_companies_v1()` обёрнуты в некоррелированный `(SELECT ...)` (`InitPlan`); префикс `app.*` и `CREATE POLICY ... FOR ALL` для `runtime`/`worker` заблокированы гейтом `CatalogVerifier`.

### 4.3. Роль `org_tree_reader` и межклеточная изоляция оргдерева

Роль `org_tree_reader` — одна из 3 узких служебных ролей в 33-ролевом каталоге PG 19 (наряду с `flexcrm_archiver` и `flexcrm_replicator`):
- **Параметры создания:** `NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`, `ALTER ROLE org_tree_reader SET search_path = pg_catalog`.
- **Права:** исключительно `GRANT USAGE ON SCHEMA org TO org_tree_reader`, `GRANT EXECUTE ON FUNCTION org.resolve_visible_companies_v1() TO org_tree_reader` и узкое чтение read-only представления иерархии `org.v_org_tree_readonly` (`WITH (security_invoker = true)`, `V6`), без каких-либо прав записи и без доступа к другим схемам.
- **Изоляция по правилу `V1` и `ADR-N07`:** ни одна `*_migrator` роль не является членом `org_tree_reader`. Межклеточные `runtime`/`worker` роли (`office_files_*`, `messenger_*`, `feed_*`, `ai_gateway_*`) получают `USAGE ON SCHEMA org` и `EXECUTE ON FUNCTION org.resolve_visible_companies_v1()`, но **никогда** не получают прямой `SELECT` по таблицам `org.*`. Для получения оргдерева, профилей и состава подразделений внешние клетки обращаются через подписанный Wire RPC (`POST /internal/v1/org/trees/get`, `POST /internal/v1/org/members/get-profile`, `POST /internal/v1/org/members/search`) либо читают собственные денормализованные зеркала Principal-Group URN.

### 4.4. Principal-Group URN и гибридная синхронизация ACL (`CF-16`, `ADR-N14`, `ADR-N26`)

Чтобы не дублировать пофамильные списки при изменении структуры отделов и холдинга, `crm/Organization` формирует и поддерживает иерархические **Principal-Group URN**, используемые в `access.acc_resource_acls.principal_urn`, `views.saved_view_shares.principal_urn`, `files.entity_acl_mirrors.principal_urns` и `files.acl_principal_memberships`:

| Формат Principal-Group URN | Семантика и источник истины | Распространение по клеткам |
|---|---|---|
| `urn:flex:org:dept:<dept_id>:members` / `urn:flex:org:dept:<ltree>` | Участники конкретного подразделения (или всего поддерева `dept_path <@ scope_ltree`) из `org.departments` / `org.memberships` | События `org.department.created.v1`, `org.department.moved.v1`, `org.department_member.added.v1`, `org.department_member.role_changed.v1` обновляют `files.acl_principal_memberships` и `ai.ai_rag_source_bindings.acl_principals` |
| `urn:flex:org:company:<company_id>:members` | Все активные участники компании L2 (`org.memberships.status = 'active'`) | События членства `identity.membership.*` и `core.entity.company_transferred.v1` |
| `urn:flex:project:<project_id>:<role>` | Ролевые группы проектных пространств (`owner`, `moderator`, `member`, `guest` — связка `projects.project_department_bindings` на базе `dept_path ext.ltree`) | `core.entity.acl_changed.v1` → `FilesEntityAclSyncConsumer` (CAS по `acl_version`, 4-векторный `pv`-забор `< 200ms`) |

При переносе отдела (`org.department.moved.v1`) или переводе сотрудника (`org.department_member.role_changed.v1`) пересчитывается членство в URN-группах за `O(размер_отдела)`, без массовой перезаписи всех ACL-строк документов и сущностей, а инкремент эпохи `pv_acl_epoch` / `acl_version` немедленно отсекает устаревшие сессии Hocuspocus и RAG-фрагменты.

### 4.5. Перенос общих настроек в модуль `crm/Settings` и разделение с `crm/Access` (`ADR-N13`, `CF-11`)

На `HEAD = 47ff495` прежний монолитный `OrgStructure` совмещал оргструктуру, каскад настроек и часть таблиц мест. Целевая архитектура выполняет строгое разделение ответственности:

1. **Выделение общих настроек в `crm/Settings` (`FlexCrm\Modules\Settings\`, схема `settings.*`):**
   - Из `OrgStructure` переносятся и консолидируются контракты `OrgSettingsRepositoryPort`, `OrgSettingsCascadeInterface`, `SettingManifestDefaultsPort`, `SettingsCachePort`, `SettingsCipherPort` в единый платформенный модуль **`crm/Settings`** (`ADR-N13`).
   - Схема `settings` владеет таблицами `settings.settings_epochs`, `settings.module_settings` (с `scope_level IN ('account', 'company', 'department', 'active_role', 'user')`, `scope_path ext.ltree`, `locked` = `locked_by_parent`, шифрованием `secret`-полей XChaCha20-Poly1305 PAE через `encrypted_ciphertext` + `encrypted_dek` + `kek_id` + `secret_meta_jsonb` при строгом `value_jsonb IS NULL`) и WORM-историей `settings.module_settings_history` (`chk_history_secret_zero_leakage`).
   - Расчёт эффективного значения идёт по 7-уровневому каскаду `System -> Plan/App -> Account -> Company -> Department -> ActiveRole -> User` поверх декларативных схем `ModuleSettingsContributor` (JSON Schema 2020-12), с кэшем Redis `{cfg:<accountId>}` (`< 1 мс`) и событием `core.settings.changed.v1`.
2. **Консолидация пофамильных мест в `crm/Access` (`CF-11`, `ADR-N20`):**
   - Дублирующие таблицы `org.mod_vertical_seat_assignments` и `mod.app_seat_assignments` **упразднены**.
   - Единственный реестр мест в Plane 2 — `access.acc_seat_pool_caps` и `access.acc_app_seat_assignments` (с 64-байтным Ed25519 `custody_proof` из Control Plane).
   - Операция `org.seats.reconcile` (`ReconcileSeatsAction`) в `crm/Organization` оркестрирует сверку активного штата (`org.memberships`) с выданными местами в `access.acc_app_seat_assignments` и квотами Control Plane (например, при увольнении/деактивации сотрудника), требуя двухфазного HITL (`AlwaysTwoPhase SoD`) и публикуя `entitlements.app_seat.revoked.v1`.

### 4.6. Защита от блокировки последнего владельца аккаунта (`Anti-Lockout`, `ADR-N18`, `S09`)

Инвариант **Anti-Lockout** гарантирует на уровне ядра PostgreSQL 19, что аккаунт никогда не может остаться без хотя бы одного активного владельца в корневой компании — даже при конкурентных транзакциях, одновременном снятии роли двумя администраторами, редактировании состава прав роли или деактивации сотрудника:

```sql
CREATE OR REPLACE FUNCTION access.assert_account_ownership_not_locked_out_v1()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, access, org, pg_temp
AS $$
DECLARE
    v_owners integer;
BEGIN
    -- Строго транзакционная блокировка (S09: 0 сессионных pg_advisory_lock!)
    PERFORM pg_catalog.pg_advisory_xact_lock(
        pg_catalog.hashtextextended('flexcrm.access.anti_lockout_owner', 0)
    );

    SELECT COUNT(DISTINCT m.user_id) INTO v_owners
      FROM access.acc_user_role_assignments ura
      JOIN access.acc_role_permissions rp ON rp.role_id = ura.role_id
      JOIN org.memberships m ON m.user_id = ura.user_id AND m.company_id = ura.company_id
      JOIN org.companies c ON c.id = m.company_id
     WHERE rp.permission_key = 'org.account.manage_ownership'
       AND m.status = 'active'
       AND c.is_root_company = true;

    IF v_owners < 1 THEN
        RAISE EXCEPTION 'anti_lockout_violation: at least one active root company owner required'
            USING ERRCODE = '23514';
    END IF;
    RETURN NULL;
END;
$$;
REVOKE ALL ON FUNCTION access.assert_account_ownership_not_locked_out_v1() FROM PUBLIC;

CREATE CONSTRAINT TRIGGER trg_anti_lockout_role_assignments
    AFTER UPDATE OR DELETE ON access.acc_user_role_assignments
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out_v1();

CREATE CONSTRAINT TRIGGER trg_anti_lockout_role_permissions
    AFTER UPDATE OR DELETE ON access.acc_role_permissions
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW EXECUTE FUNCTION access.assert_account_ownership_not_locked_out_v1();
```

**Поведение на стыке `Organization` ↔ `Access`:**
- Отложенные (`DEFERRABLE INITIALLY DEFERRED`) constraint-триггеры срабатывают при коммите транзакции, что позволяет атомарно выполнить передачу владения (`assign` новому владельцу + `revoke` старому в одной `Tx1`), но жёстко откатывает (`SQLSTATE 23514`) любую транзакцию, оставляющую `0` активных носителей `org.account.manage_ownership` в корневой компании.
- Деактивация/приостановка сотрудника в `org.memberships` (и `RevokeAccountMembershipAction` через Wire/Outbox) предварительно проверяет этот же инвариант под `pg_advisory_xact_lock('flexcrm.access.anti_lockout_owner')` и возвращает `409 org.last_owner_lockout_forbidden` (`urn:flexcrm:error:org:last_owner_lockout_forbidden`).
- Параллельно сохраняется инвариант `ADR-N21`: статус владельца аккаунта (`org.account.manage_ownership`) **не даёт обхода** персонального `AppSeat` для платных вертикалей (`vert_*`).

### 4.7. Реестр всех операций REST / Wire / MCP и событий модуля `crm/Organization`

| Operation ID | Класс сценария (`FQCN`) | REST Method & Path | Wire RPC Path & Allowed Callers | MCP Tool Name (`<=64`, 0 точек) | Permission | Tariff / AppSeat | Idempotency & HITL Policy | Публикуемые события Outbox |
|---|---|---|---|---|---|---|---|---|
| `org.tree.get` | `FlexCrm\Modules\Organization\Application\Queries\GetOrgTreeQuery` | `GET /api/v1/org/tree` | `POST /internal/v1/org/trees/get` *(N-1: `get-company-tree`)* (`crm`, `files`, `messenger`, `feed`, `ai`) | `org_get_tree` | `org.tree.view` | `plan:base` (`ai.mcp.enabled`) | `ReadOnly` · `HITL: None` | — |
| `org.departments.list` | `FlexCrm\Modules\Organization\Application\Queries\ListDepartmentsQuery` | `GET /api/v1/org/departments` | `POST /internal/v1/org/departments/list` (`crm`, `ai`) | `org_list_departments` | `org.department.view` | `plan:base` (`ai.mcp.enabled`) | `ReadOnly` · `HITL: None` | — |
| `org.members.get_profile` | `FlexCrm\Modules\Organization\Application\Queries\GetEmployeeProfileQuery` | `GET /api/v1/org/members/{memberId}` | `POST /internal/v1/org/members/get-profile` (`crm`, `ai`, `messenger`, `feed`) | `org_get_employee_profile` | `org.member.view` | `plan:base` (`ai.mcp.enabled`) | `ReadOnly` · `HITL: None` | — |
| `org.members.search` | `FlexCrm\Modules\Organization\Application\Queries\SearchMembersQuery` | `GET /api/v1/org/members` | `POST /internal/v1/org/members/search` (`crm`, `ai`, `messenger`, `feed`) | `org_search_members` | `org.member.view` | `plan:base` (`ai.mcp.enabled`) | `ReadOnly` · `HITL: None` | — |
| `org.departments.create` | `FlexCrm\Modules\Organization\Application\Actions\CreateDepartmentAction` | `POST /api/v1/org/departments` | `POST /internal/v1/org/departments/create` (`crm`, `ai`) | `org_create_department` | `org.department.create` | `plan:base` (`ai.mcp.write_enabled`) | `Required24h (JCS)` · `HITL: ConditionalOnTaint` | `org.department.created.v1` |
| `org.departments.update` | `FlexCrm\Modules\Organization\Application\Actions\UpdateDepartmentAction` | `PATCH /api/v1/org/departments/{departmentId}` | `POST /internal/v1/org/departments/update` (`crm`, `ai`) | `org_update_department` | `org.department.edit` | `plan:base` (`ai.mcp.write_enabled`) | `Required24h (JCS + OCC)` · `HITL: ConditionalOnTaint` | `org.department.moved.v1` |
| `org.members.assign` | `FlexCrm\Modules\Organization\Application\Actions\AssignMemberAction` | `POST /api/v1/org/members/{memberId}/assign` | `POST /internal/v1/org/members/assign` (`crm`, `ai`) | `org_assign_member` | `org.member.assign` | `plan:base` (`ai.mcp.write_enabled`) | `Required24h (JCS at1:)` · `HITL: Required (<=300s)` | `org.department_member.added.v1` |
| `org.members.transfer` | `FlexCrm\Modules\Organization\Application\Actions\TransferMemberAction` | `POST /api/v1/org/members/{memberId}/transfer` | `POST /internal/v1/org/members/transfer` (`crm`, `ai`) | `org_transfer_member` | `org.member.transfer` | `plan:base` (`ai.mcp.write_enabled`) | `Required24h (JCS at1:)` · `HITL: Required (<=300s)` | `org.department_member.role_changed.v1` |
| `org.seats.reconcile` | `FlexCrm\Modules\Organization\Application\Actions\ReconcileSeatsAction` | `POST /api/v1/org/seats/reconcile` | `POST /internal/v1/org/seats/reconcile` (`crm`, `central`, `ai`) | `org_reconcile_seats` | `org.seats.manage` | `plan:base` (`ai.mcp.write_enabled`) | `Required24h (JCS at1:)` · `HITL: AlwaysTwoPhase (SoD)` | `entitlements.app_seat.revoked.v1` |

**События `crm/Organization` и переходы N−1 совместимости:**
- При переносе сущности между юрлицами холдинга L2 публикуется каноническое событие `core.entity.company_transferred.v1` (алиас `core.entity.transferred_company.v1`), потребляемое `files/DocumentVault` (`FilesEntityCompanyTransferConsumer`, с pre-flight проверкой 402-ФЗ `LegalHold`), `messenger/Messenger` (`EntityCompanyTransferredConsumer`, `< 500ms`) и `feed/Audit` (`AuditOutboxIngestionConsumer`).
- В окне N−1 (`ADR-N10`):
  - Wire-маршрут `POST /internal/v1/org/trees/get` временно проксирует прежний `get-company-tree` с метрикой `flexcrm_legacy_wire_calls_total`;
  - ключи прав `wsp.*` транслируются в `org.*` через `LegacyKeyAliasMap`;
  - 100% ответов REST, Wire и MCP используют единый `Problem Details v2` (`error_code`, `urn:flexcrm:error:<domain>:<reason>`, опциональный `legacy_error_code` в окне N−1) с обязательной HMAC-подписью `FlexCrm-Signature` на всех 4xx/5xx ответах Wire.

---

## 5. Карта механической миграции с `HEAD = 47ff495` и критерии приёмки

| Срез кодовой базы (`HEAD = 47ff495`) | Целевое состояние | Контроль CI Gate (`tools/bin/gate`) |
|---|---|---|
| `modules/central/GlobalIdentity/` (17 `*Port`, 5 чистых контрактов, `IdentityProblem`) | `modules/central/Identity/` (`FlexCrm\Modules\Identity\`, `flexcrm/mod-identity`), чистые ролевые имена контрактов, `DomainProblem` | `naming-lint`, Deptrac 3.0, PHPStan L8/L9 (0 baseline), `oasdiff` |
| `modules/central/Provisioning/` (7 `*Port`, 3 чистых порта саги, `ProvisioningProblem`, `ActivatedDatabaseDropForbiddenException`) | `modules/central/Provisioning/` (`FlexCrm\Modules\Provisioning\`, `flexcrm/mod-provisioning`), чистые ролевые контракты, `DomainProblem` | Тесты саги/компенсации, `CatalogVerifier` V1–V8, проверка `tenant-migrations.json` digest |
| `modules/crm/OrgStructure/` (24 `*Port`, 7 `*Interface`, 3 чистых контракта, 7 локальных исключений + встроенный каскад настроек) | `modules/crm/Organization/` (`FlexCrm\Modules\Organization\`, `flexcrm/mod-organization`) + выделенный `modules/crm/Settings/` (`settings.*`) + места в `access.acc_app_seat_assignments` | `EXPLAIN (FORMAT JSON)` проверка `InitPlan` на `org.*`, конкурентный тест `Anti-Lockout`, `100%` прогон `*Test.php` (`0` skipped) |
