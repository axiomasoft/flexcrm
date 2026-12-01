# 01. Эталонная архитектура Ядра FlexCRM и Core SDK (`packages/sdk` + `FlexChassis`)

> **Назначение документа:** Полная архитектурная спецификация целевого ядра монорепозитория FlexCRM, контрактов Core SDK, топологии 6 макро-клеток и 27 модулей, единого конвейера операций (`REST OpenAPI 3.1 + Wire RPC + MCP`), реестра сущностей, системы ошибок `DomainProblem` и модели расширяемости для внутренних вертикалей и внешних 1st-party систем на отдельных БД (`iFina` / `aifina`).
> **Связанные реестры:** [`DECISIONS.md`](DECISIONS.md) (`ADR-N01..ADR-N15`, `ADR-N24`) · [`specs/S01-CORE-SDK-PHP-CONTRACTS.md`](specs/S01-CORE-SDK-PHP-CONTRACTS.md) · [`examples/sdk/`](examples/sdk/) · [`examples/modules/`](examples/modules/).

---

## 1. Двухкольцевая архитектура Ядра (Ring 0 `FlexChassis` + Ring 1 `FlexCrm\Sdk`)

Главная причина архитектурной деградации на `HEAD = 47ff495` (21 контроллер внутри `Infrastructure/`, 54 несовместимых класса `*Problem`, 2 исполнимых MCP-инструмента из 133+, 10 захардкоженных списков типов сущностей, ручные `spl_autoload_register` в `bootstrap/providers.php` и 7 утечек продуктовых литералов в `packages/*`) состояла в отсутствии **тонкого, без-I/O продуктового SDK-кольца** между нейтральным инфраструктурным шасси и прикладными модулями.

Целевая архитектура вводит строгое двухкольцевое разделение:

```mermaid
flowchart TB
    subgraph R0["Кольцо 0: Доменно-нейтральное Шасси (packages/{kernel,wire,outbox,runtime,testing} · FlexChassis\\* · S17: 0 строк FlexCRM)"]
        K["packages/kernel\nScopeContext · TenantSqlTransaction (1-RTT CTE)\nStateMachine + SqlGuard · FlexTenantMigration + RlsPolicyBuilder\nDomainProblem + ProblemCategory · MoneyAmount (brick/math)"]
        W["packages/wire\nJcsCanonicalizer (RFC 8785) · WireProtocol (Signed 2xx/4xx/5xx)\nWireKernel · WireClient · WireDeadlineBudget (150ms reserve)"]
        O["packages/outbox\nTransactional Outbox (Partitioned PG 19)\nFencedConsumer · IntentWorker (S05) · Redis DirtySet"]
        RT["packages/runtime\nCellBootstrap · SafeTenantRuntime · ConnectionHygiene\nOperationPipeline (Tx0 -> Tx1 -> Tx0) · ManifestCompiler · SchemaCompiler"]
        TST["packages/testing\nTestResourceGuard (4-factor) · GuardedPostgresProvisioner\nArch & Compliance Suites"]
    end

    subgraph R1["Кольцо 1: Чистый продуктовый Core SDK (packages/sdk · axiomasoft/flex-sdk · FlexCrm\\Sdk\\* · СТРОГО 0 I/O)"]
        SDK_M["ModuleManifest · VerticalModuleContract · FederatedModuleContract"]
        SDK_OP["#[Operation] · #[ExposeRest] · #[ExposeWire] · #[ExposeMcp]\n#[RequiresEntitlement] · #[RequiresPermission] · #[FromRoute] · #[FromQuery]\nOperationContext · IdempotencyPolicy · HitlPolicy"]
        SDK_ENT["EntityTypeKey (<domain>.<entity>) · EntityRef · EntityTypeDescriptor\nEntityCapabilityProfile (Discussion · Drive · Audit · Search · Erasure)"]
        SDK_ACC["PermissionCatalogContributor · PermissionDefinition · RolePresetDefinition\nFieldAccessMode · ResourceScopeDescriptor"]
        SDK_SET["ModuleSettingsContributor · SettingDefinition · SettingsScopeLevel\nCascadeEvaluator (pure PHP)"]
        SDK_UI["AppPlacementDescriptor · SavedViewAst · CustomFieldDescriptor"]
    end

    subgraph CELLS["Кольцо 2: 6 Макро-клеток (apps/*) и Прикладные модули (modules/<cell>/<Module>) + Вертикали (modules/verticals/<Name>)"]
        C_CP["apps/central\nProvisioning · Identity · Entitlements · Billing · AiMetering"]
        C_CRM["apps/crm\nPlatform: Organization · Access · Settings · EntityDirectory · SavedViews · Projects · Boards · SmartProcesses · Workflows · VerticalHost\nDomain: Sales · Tasks · Calendar · Attendance · Commerce\nVerticals: Construction · Hospitality"]
        C_FILES["apps/files\nDocumentVault · Collab · Spreadsheets · DocumentTemplates"]
        C_MSG["apps/messenger\nMessenger · Notifications (+ Reverb WS)"]
        C_FEED["apps/feed\nFeed · Audit (WORM + Outbound Webhooks)"]
        C_AI["apps/ai\nMcpHub · AgentRuntime · KnowledgeRag · OfficeAiBridge · ExternalEgress"]
    end

    subgraph SIBLING["Кольцо 3: Федеративные 1st-Party Системы на своей БД и Внешние Приложения"]
        IFINA["iFina (tech slug: aifina · slot: app:accounting)\nfirst_party_sibling · Своя БД учёта/проводки\nВстроена в единый UI через AppPlacements + Wire/Outbox + MCP"]
    end

    W --> K
    O --> K
    RT --> K
    RT --> W
    RT --> O
    SDK_M -. "Чистые типы и мосты в точке сборки" .-> RT
    CELLS --> R1
    CELLS --> R0
    IFINA <-->|"Signed Wire / Proxyma / Outbox / AppPlacements / MCP"| CELLS
```

### Неприкосновенные правила зависимостей пакетов:
1. **`packages/{kernel,wire,outbox,runtime,testing}` (`FlexChassis\*`)** **НИКОГДА** не импортируют `FlexCrm\Sdk\*`, `FlexCrm\Modules\*`, `FlexCrm\Verticals\*` или доменные пакеты `.private-vendor/*` (за исключением явной интеграции инфраструктурного `axiomasoft/tenant*` внутри `packages/runtime`). Инвариант `S17` проверяется автоматически на каждом коммите.
2. **`packages/sdk` (`FlexCrm\Sdk\*`)** зависит **только** от `php: ^8.6`, `brick/math: ^1.0` и чистых типов `axiomasoft/flex-kernel` (`DomainProblem`, `ProblemCategory`, `MoneyAmount`, `ScopeContext`). Внутри `packages/sdk` физически запрещены `illuminate/support`, фасады Laravel, Eloquent, PDO, Redis, cURL, чтение файлов/env и глобальное мутабельное состояние.
3. **Связывание Кольца 1 и Кольца 0** происходит исключительно в точке сборки клетки (`CellBootstrap` в `apps/<cell>/bootstrap/app.php`), где адаптер транслирует скомпилированные дескрипторы `ModuleManifest` во входы `OperationPipeline` и `WireKernel`.
4. **Нативное подключение через Composer (`ADR-N05`):** Корневой `composer.json` и все 6 `apps/<cell>/composer.json` подключают `packages/{kernel,wire,outbox,runtime,testing,sdk}` и принадлежащие клетке `modules/<cell>/*` через стандартные Composer `path`-репозитории (`{"type": "path", "url": "../../packages/*", "options": {"symlink": true}}`). Все ручные `spl_autoload_register` и `require_once` в `bootstrap/providers.php` и `packages/runtime/src/bootstrap.php`, а также нетрекаемый каталог `packages/kernel/vendor/` **ликвидируются полностью**.

---

## 2. Финальная топология 6 макро-клеток и 27 модулей

Сохраняются 6 изолированных макро-клеток с полным устранением перекрёстной связности между `messenger` и `feed` (`ADR-N07`, `ADR-N08`). Все модули приводятся к единой двухуровневой раскладке `modules/<cell>/<Module>/src`:

| Клетка (`apps/<cell>`) | БД / Контур | Модули клетки (`modules/<cell>/<Module>`) | Схемы PG 19 (1 схема = 1 владелец) | Разрешённые пакеты `.private-vendor/*` |
|---|---|---|---|---|
| **`apps/central`** (`flexcrm/app-central`) | Plane 1 `flexcrm_control` | `Provisioning`, `Identity` *(бывш. `GlobalIdentity`)*, `Entitlements`, `Billing` *(бывш. `SaasBilling`)*, `AiMetering` | `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace`, `integration`, `meta`, `ext` | `tenant*`, `tariffler*`, `billium*`, `commerz*`, `controllm*`, `packman*`, `proxyma*` |
| **`apps/crm`** (`flexcrm/app-crm`) | Plane 2 `acc_<hex>` | **Platform Ring:** `Organization` *(бывш. `OrgStructure`)*, `Access`, `Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`, `SmartProcesses`, `Workflows`, `VerticalHost`<br>**Domain Ring:** `Sales` *(бывш. `Crm`)*, `Tasks`, `Calendar`, `Attendance`, `Commerce` *(бывш. `TenantCommerce`)*<br>**Verticals (`modules/verticals/*`):** `Construction`, `Hospitality` | `org`, `access`, `settings`, `entities`, `views`, `projects`, `boards`, `smart_process`, `workflows`, `mod`, `sales`, `tasks`, `calendar`, `attendance`, `commerce`, `vert_construction`, `vert_hospitality`, `integration`, `meta`, `ext` | `tenant*`, `azguard*`, `packman*`, `commerz*` |
| **`apps/files`** (`flexcrm/app-files`) | Plane 2 `acc_<hex>` | `DocumentVault`, `Collab` *(бывш. `OfficeCollab`)*, `Spreadsheets`, `DocumentTemplates` | `files`, `integration` *(или клеточный контур outbox)*, `ext` | `tenant*`, `packman*`, `vaulter`, `vaulter-collaboration`, `vaulter-sheets`, `vaulter-editor-pro`, `vaulter-ai` *(data tables)* |
| **`apps/messenger`** (`flexcrm/app-messenger`) | Plane 2 `acc_<hex>` | `Messenger` *(бывш. плоский `modules/messenger`)*, `Notifications` *(бывш. плоский `modules/notifications`)* | `messenger`, `notifications` | `tenant*`, `packman*`, `chatom*`, `proxyma*` *(омниканальный egress)* |
| **`apps/feed`** (`flexcrm/app-feed`) | Plane 2 `acc_<hex>` | `Feed` *(бывш. плоский `modules/feed`)*, `Audit` *(бывш. плоский `modules/audit`, включая WORM-лог и Outbound Webhooks)* | `feed`, `audit` | `tenant*`, `packman*`, `sockit*`, `proxyma*` *(webhook egress)* — **`chatom*` и `knowkit*` полностью удалены!** |
| **`apps/ai`** (`flexcrm/app-ai`) | Plane 2 `acc_<hex>` | `McpHub`, `AgentRuntime`, `KnowledgeRag`, `OfficeAiBridge`, `ExternalEgress` | `ai`, `ai_agt`, `ai_knk`, `ai_pxm` | `tenant*`, `packman*`, `knowkit*` (вкл. `mcp-bridge`), `agentools/*`, `vaulter-ai`, `agenthub`, `controllm-contracts`, `proxyma*` |

---

## 3. Каноническая внутренняя структура каждого модуля (`Adaptive Clean Slice`)

Внутри каждого `modules/<cell>/<Module>/` (и `modules/verticals/<Vertical>/`) действует единый жёсткий шаблон директорий. **У исполнителя нет права создавать произвольные папки вроде `Infrastructure/Persistence/Http/` или `Application/Wakeup` + `Application/Wakeups`:**

```text
modules/<cell>/<Module>/
├── composer.json                          # "name": "flexcrm/mod-<slug>", PSR-4 "FlexCrm\\Modules\\<Module>\\": "src/"
├── src/
│   ├── <Module>ModuleManifest.php         # Единственная точка декларативной регистрации модуля (ModuleManifest)
│   ├── Domain/
│   │   ├── Entities/                      # Чистые доменные сущности и агрегаты (0 Eloquent, 0 HTTP)
│   │   ├── ValueObjects/                  # Неизменяемые readonly VO (PHP 8.6)
│   │   ├── Enums/                         # Backed enums состояний, типов, режимов
│   │   ├── Events/                        # Доменные события (реализуют DomainEvent)
│   │   ├── Contracts/                     # Чистые ролевые интерфейсы репозиториев и политик (напр. DealRepository)
│   │   └── Problems/                      # Статическая фабрика <Module>Problems::* (возвращает DomainProblem)
│   ├── Application/
│   │   ├── Actions/                       # 1 мутация = 1 final readonly *Action с #[Operation] + #[Expose*] и #[\NoDiscard] execute()
│   │   ├── Queries/                       # 1 чтение = 1 final readonly *Query с #[Operation] + #[Expose*] и #[\NoDiscard] execute()
│   │   ├── Dtos/                          # Неизменяемые readonly *Input и *Output DTO (источник JSON Schema 2020-12)
│   │   ├── Services/                      # Переиспользуемые координаторы прикладной логики (без дублирования Actions)
│   │   ├── Contracts/                     # Внешние прикладные контракты/шлюзы модуля (напр. QuoteSyncGateway)
│   │   └── Contributors/                  # <Module>PermissionsContributor, <Module>SettingsContributor, <Module>EntitiesContributor
│   ├── Infrastructure/
│   │   ├── Persistence/                   # Pg*Repository, SQL-проекции, #[Table('schema.table')] модели (если нужны)
│   │   ├── Wire/                          # Wire*Client / адаптеры исходящих межклеточных вызовов
│   │   ├── Consumers/                     # FencedConsumer обработчики входящих событий Outbox
│   │   ├── Vendors/                       # Изолированные адаптеры к пакетам .private-vendor/* (VendorDomainPackages)
│   │   └── Providers/                     # <Module>ServiceProvider (<= 80 LOC, только DI-биндинги интерфейсов к реализациям)
│   └── Presentation/                      # СОЗДАЁТСЯ ТОЛЬКО при наличии нестандартных потоковых протоколов!
│       ├── Streaming/                     # TUS upload, S3 stream download (DB::transactionLevel() === 0)
│       └── Realtime/                      # Reverb ChannelAuthorizer / Collab handshake
└── tests/
    ├── Unit/                              # Чистые тесты < 2s без Docker/PG/Redis/сети
    ├── Contract/                          # Валидация схем, сериализации, идемпотентности и дескрипторов
    └── Integration/                       # Живой PG 19 + RLS + конкурентность (через TestResourceGuard)
```

---

## 4. Семь столпов Core SDK (`packages/sdk` + `packages/runtime`)

### 4.1. `ModuleManifest` и AOT-компилятор `ManifestCompiler` (`ADR-N02`)
Каждый модуль объявляет ровно один `final readonly class <Module>ModuleManifest implements ModuleManifest`, возвращающий:
- идентификатор модуля (`moduleId(): string`, `cell(): string`, `ownedSchemas(): list<string>`);
- список классов операций (`operations(): list<class-string>` — ссылки на `*Action::class` и `*Query::class`);
- контрибьюторы прав (`permissions(): ?PermissionCatalogContributor`), настроек (`settings(): ?ModuleSettingsContributor`), типов сущностей (`entities(): ?EntityTypeContributor`), входящих Outbox-потребителей (`consumers(): list<ConsumerRegistration>`) и UI-слотов (`placements(): list<AppPlacementDescriptor>`);
- класс DI-провайдера (`serviceProvider(): class-string`).

На этапе сборки контейнера (и в CI) команда `tools/bin/manifest-compile` проходит по всем манифестам, проверяет отсутствие коллизий маршрутов, схем, ключей прав, настроек и MCP-имён, валидирует `RecursiveBoundarySchemaValidator` (запрет `tenant_id`/`account_id`/`company_id`/`actor_id`/`float` на любой глубине JSON Schema) и генерирует:
1. Предкомпилированный OPcache-массив `apps/<cell>/bootstrap/cache/flex_manifest.php` (`0` Reflection в рантайме, оверхед `< 0.4 мс`);
2. Синхронизированные артефакты `contracts/<cell>/{openapi.yaml,wire.json,asyncapi.yaml,mcp-tools.json}` (подписанные JCS-хешем `jcs-sha256-v1:`);
3. Архитектурные манифесты `architecture/manifests/{modules,capabilities,data-ownership}.json`.

### 4.2. Единый `OperationDefinition` SDK: 1 класс сценария → REST + Wire + MCP (`ADR-N03`)
Любая бизнес-операция пишется **ровно один раз** как `*Action` или `*Query` с типизированными `readonly` DTO и декларативными атрибутами:

```php
#[Operation(
    id: 'sales.deal.move_stage',
    summary: 'Перевести сделку на целевую стадию воронки с проверкой гейтов',
    idempotency: IdempotencyPolicy::Required24h,
    hitl: HitlPolicy::AlwaysForAgent,
)]
#[ExposeRest(method: HttpMethod::Post, path: '/api/v1/sales/deals/{dealId}/move-stage')]
#[ExposeWire(path: '/internal/v1/sales/deals/move-stage', allowedCallers: ['crm', 'ai', 'messenger'])]
#[ExposeMcp(name: 'sales_move_deal_stage', destructiveHint: false, idempotentHint: true)]
#[RequiresEntitlement(slot: 'plan:base', feature: 'sales.core.enabled')]
#[RequiresPermission('sales.deal.move_stage')]
final readonly class MoveDealStageAction
{
    public function __construct(
        private DealRepository $deals,
        private StageTransitionService $transitioner,
    ) {}

    #[\NoDiscard]
    public function execute(MoveDealStageInput $input, OperationContext $ctx): MoveDealStageOutput
    {
        // Чистая прикладная логика — исполняется идентично при вызове из REST, Wire, MCP или внутри клетки!
    }
}
```

Все три внешних транспорта (`REST`, `Wire RPC`, `MCP`) маршрутизируются через единый `OperationPipeline` в `packages/runtime`:
- **Фаза `Tx0` (до открытия транзакции БД):** строгая лексическая проверка JSON (`StrictJsonLexicalGuard` — отказ при дубликатах ключей S02 и `float` в денежных полях), извлечение `ScopeContext`, проверка `EntitlementSnapshot v2` и персонального `AppSeat`, авторизация единственной активной роли в `AzGuard`, анти-оракул FLS записи, проверка 2-фазного билета `ConfirmationGate` (для HITL-вызовов), rate-limit.
- **Фаза `Tx1` (внутри `TenantSqlTransaction::run()` за 1 RTT):** `SET TRANSACTION ISOLATION LEVEL` (если задан) → 1-RTT CTE (`public.tenant_binding` + `flexcrm.*` GUC + `access.verify_epoch_fence_v1`) → неблокирующий транзакционный замок идемпотентности `at1:` JCS (`409 command_in_progress` при параллельном дубле, возврат сохранённого ответа при повторе) → вызов `execute()` → запись событий в `integration.events` (Transactional Outbox) → `COMMIT`.
- **Фаза `Tx0-post` (после `COMMIT`):** FLS Read-проекция `OutputDTO` (удаление `Hidden`, маскирование `Masked`), сериализация в формат вызывающего транспорта (JSON / подписанный Wire / MCP `structuredContent` + `TextContent`), неблокирующий сигнал в Redis Dirty-Set.

### 4.3. Универсальный `EntityTypeRegistry` и `EntityAuthority` (`ADR-N11`, `ADR-N12`)
Ликвидируются все 10 захардкоженных списков сущностей:
- Каждая сущность идентифицируется неизменяемым `EntityRef(EntityTypeKey $type, string $id)` (`sales.deal`, `tasks.task`, `projects.project`, `files.document`, `feed.post`, `construction.ks2_act`, `hospitality.reservation`, `sp.<slug>`, `aifina.invoice`).
- Через `EntityTypeDescriptor` модуль или вертикаль декларативно включает для своей сущности: контекстные обсуждения `Chatom` (`DiscussionProfile`), файловую папку `Vaulter` (`DriveProfile`), аудит и 152-ФЗ/402-ФЗ политику хранения (`RetentionProfile`), граф связей `Relations`, поиск и универсальные доски `Boards`.
- Межклеточная проверка прав и превью карточек выполняется строго у клетки-владельца через батчевый Wire-контракт `EntityAuthority` (`POST /internal/v1/<domain>/entities/{resolve-access-batch,exists-batch,get-summary-batch}`, до 100 элементов в батче, с монотонным `acl_version` и соблюдением резерва `WireDeadlineBudget` `>= 201ms`).

### 4.4. Плагинные права доступа (`PermissionCatalogContributor`) и Настройки (`ModuleSettingsContributor`)
- Ни один бизнес-модуль и ни одна вертикаль не прописываются внутри ядра `Access`: каждый модуль публикует свои права и пресеты ролей через `PermissionCatalogContributor` (адаптированный к реальному `AzGuard\Contracts\Sources\ProvidesPermissions`).
- Каждый модуль публикует JSON Schema 2020-12 своих настроек через `ModuleSettingsContributor`; каскад `System -> Plan/App -> Account -> Company -> Department -> ActiveRole -> User` с `locked_by_parent` и шифрованием секретов `XChaCha20-Poly1305` вычисляется за `< 1 мс` из кластерного Redis-снапшота `{cfg:<accountId>}` во всех 6 клетках.

### 4.5. Единый `DomainProblem` (`ADR-N04`)
Все 54 разрозненных класса исключений модулей заменяются на единый `FlexChassis\Kernel\Problem\DomainProblem`:
- хранит доменную категорию (`ProblemCategory::NotFound | Validation | Conflict | Forbidden | LicenseRequired | QuotaExceeded | PreconditionFailed | Locked | RateLimited | DependencyUnavailable`), стабильный код `<domain>.<snake_reason>` (например, `sales.deal_stage_gate_failed`), безопасный словарь параметров `context` и список нарушений полей `violations`;
- централизованно проецируется `ProblemProjector`'ом в: (а) HTTP RFC 9457 `application/problem+json` (с поддержкой N−1 адаптера v1), (б) **подписанный HMAC-SHA256** ответ Wire 4xx/5xx (устраняя баг бесконечных ретраев `502 Unknown`), (в) структурированный ответ MCP `isError: true`.

### 4.6. Модель расширяемости: `VerticalHost` + Федеративный шов `iFina` (`FederatedModuleContract`, `ADR-N24`)
Единый манифест `app-manifest.v2.schema.json` поддерживает три режима поставки под одной оболочкой CRM:
1. **`blueprint_pack` (Уровень 1):** подписанный JSON-пакет воронок, кастомных полей `SmartProcesses`, шаблонов задач, роботов стадий и печатных форм Typst (`0` строк PHP, `0` таблиц БД).
2. **`native_vertical` (Уровень 2 — основной фокус внутренних отраслевых решений):** модуль в `modules/verticals/<Name>` (`Construction`, `Hospitality`), реализующий `VerticalModuleContract`, со своей изолированной схемой `vert_<slug>` (раскатываемой заранее в Golden Template — **`0` runtime DDL**), собственными операциями REST/Wire/MCP и персональной тарификацией мест `app:<slug>`.
3. **`external_app` (Уровень 3 — собственная учётная система `iFina` на отдельной БД + будущий партнёрский маркетплейс):** реализует `FederatedModuleContract` (`trust_tier: 'first_party_sibling'` для `aifina` со слотом `app:accounting`; `verified_partner` для внешних интеграторов). Встраивается в единый интерфейс пользователя через декларативные `AppPlacements` (вкладки в карточках Сделки/Контрагента/Акта КС-2, разделы меню, действия на досках), получает делегированный контекст сессии/активной роли по OAuth 2.1 / подписанному Wire, обменивается проводками через идемпотентный Outbox/курсор (`AiFinaExportPort` N−1 совместим!) и экспонирует закреплённые по `schema_sha256` MCP-инструменты в `McpHub`.
