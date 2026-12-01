# 02. Единый стандарт нейминга, Чистой Архитектуры и стратегия рефакторинга (`plan-new/02-NAMING-AND-CLEAN-CODE-STANDARD.md`)

> **Статус:** Нормативный документ уровня Конституции [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (`ADR-N01`..`ADR-N10`, закрытые конфликты `CF-01`..`CF-22`, инварианты `S00`..`S21`).
> **Базовый стек:** PHP `^8.6` (PHP-FPM + Nginx, без Octane/Fibers), Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`), PostgreSQL `19.0` (`DEFAULT uuidv7()`, `ENABLE + FORCE RLS`, `ltree`, `\Pdo\Pgsql::ATTR_DISABLE_PREPARES => true`), Redis `7`, `axiomasoft/packman 0.1.2` (`auto_load_migrations = false`), `opis/json-schema ^2.6`, `brick/math`, `PHPStan 2.3.1`, `Deptrac 3.0.0`, `ShipMonk composer-dependency-analyser 1.8.4`, `Rector`.
> **Приоритет источников:** при любом расхождении между отчётами Deep Research и [`DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) безоговорочно действует [`DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md).

---

## 1. Каноническая топология монорепозитория, 6 макро-клеток, двухуровневых модулей и вертикалей

### 1.1. Кольцевая структура и изоляция зависимостей

```text
flexcrm/
├── composer.json                         # flexcrm/workspace-tools (строго require-dev: phpstan, deptrac, rector, cda)
├── architecture/
│   ├── naming-baseline.json              # Временный baseline Этапа 1 (удаляется на Этапе 5)
│   └── manifests/                        # Автогенерируется Build-time ManifestCompiler:
│       ├── modules.json
│       ├── capabilities.json
│       ├── tariff-catalog.json
│       ├── data-ownership.json
│       └── tenant-migrations.json        # Топологический DAG для Golden Template и fleet-миграций
├── contracts/
│   ├── _shared/
│   │   ├── problem-details.schema.json
│   │   ├── pagination.schema.json
│   │   ├── wire-headers.schema.json
│   │   ├── cloudevents-envelope.schema.json
│   │   └── mcp-tool-descriptor.v2.schema.json
│   ├── {central,crm,files,messenger,feed,ai}/
│   │   ├── openapi.yaml                  # OpenAPI 3.1.0 (Draft 2020-12), автогенерация ops-compile
│   │   ├── asyncapi.yaml                 # AsyncAPI 3.0.0
│   │   ├── wire.json                     # Реестр Wire RPC процедур клетки
│   │   ├── mcp-tools.json                # Подписанный jcs-sha256-v1:<hex64> каталог тулов
│   │   └── schemas/                      # Переиспользуемые JSON Schema
│   └── verticals/<slug>/                 # Аналогичный комплект контрактов для вертикали
├── packages/
│   ├── kernel/                           # Кольцо 0: axiomasoft/flex-kernel (FlexChassis\Kernel\) — S17: 0 продуктовых литералов
│   ├── wire/                             # Кольцо 0: axiomasoft/flex-wire (FlexChassis\Wire\) — S17
│   ├── outbox/                           # Кольцо 0: axiomasoft/flex-outbox (FlexChassis\Outbox\) — S17
│   ├── runtime/                          # Кольцо 0: axiomasoft/flex-runtime (FlexChassis\Runtime\) — S17
│   ├── testing/                          # Кольцо 0: axiomasoft/flex-testing (FlexChassis\Testing\, require-dev) — S17
│   └── sdk/                              # Кольцо 1: axiomasoft/flex-sdk (FlexCrm\Sdk\) — 0 I/O, 0 DB, 0 Laravel, 0 FS
├── apps/
│   ├── central/                          # Клетка Control Plane (flexcrm/app-central, App\)
│   ├── crm/                              # Клетка Core CRM + Verticals (flexcrm/app-crm, App\)
│   ├── files/                            # Клетка Vaulter / Документы / Таблицы (flexcrm/app-files, App\)
│   ├── messenger/                        # Клетка Chatom / Уведомления / Webhooks (flexcrm/app-messenger, App\)
│   ├── feed/                             # Клетка Ленты / Аудита WORM (flexcrm/app-feed, App\)
│   └── ai/                               # Клетка AgentRuntime / McpHub / KnowKit RAG (flexcrm/app-ai, App\)
├── modules/
│   ├── central/<Module>/src/{Domain,Application,Infrastructure,Presentation}
│   ├── crm/<Module>/src/{Domain,Application,Infrastructure,Presentation}
│   ├── files/<Module>/src/{Domain,Application,Infrastructure,Presentation}
│   ├── messenger/<Module>/src/{Domain,Application,Infrastructure,Presentation}
│   ├── feed/<Module>/src/{Domain,Application,Infrastructure,Presentation}
│   ├── ai/<Module>/src/{Domain,Application,Infrastructure,Presentation}
│   └── verticals/<Vertical>/src/{Domain,Application,Infrastructure,Presentation}
└── tools/
    ├── bin/{workspace,naming-lint,ops-compile,gate}
    └── deptrac/{layers.yaml,cells.yaml}
```

### 1.2. Кольцо 0 (`packages/{kernel,wire,outbox,runtime,testing}`) и Кольцо 1 (`packages/sdk`)

| Слой | Путь | Composer-пакет | PSR-4 Namespace | Жёсткие инварианты |
|---|---|---|---|---|
| **Кольцо 0** | `packages/kernel` | `axiomasoft/flex-kernel` | `FlexChassis\Kernel\` | `S17`: **0** продуктовых литералов (`flexcrm`, `company_id`, `vaulter`, `comms`, `cns`, `aifina`). Хранит `DomainProblem`, `ProblemCategory`, `ProblemDetails`, `ScopeContext`, `TariffGatePort`, `TenantTransactionPort`, `ExternalIoGuard`, `AuditPort`, `Events\EventCodec`. Удаляются мёртвые `PersonalDataMarker` и `RetentionPolicy`. |
| **Кольцо 0** | `packages/wire` | `axiomasoft/flex-wire` | `FlexChassis\Wire\` | `S17`: `WireProtocol`, `WireClient`, `WireKernel`, `JcsCanonicalizer` (RFC 8785), `WireHeaderConfig`, `WireDeadlineBudget`. |
| **Кольцо 0** | `packages/outbox` | `axiomasoft/flex-outbox` | `FlexChassis\Outbox\` | `S17`: `OutboxWriter`, `FencedConsumer`, `DirtySet`, `IntentWorker`, `OutboxAuditAdapter`, `JcsValidatingEventCodec`, `Wakeup\` (`WakeupEngine`). |
| **Кольцо 0** | `packages/runtime` | `axiomasoft/flex-runtime` | `FlexChassis\Runtime\` | `S17`: `CellBootstrap` (`bootstrap/app.php <= 25 LOC`), `ManifestCompiler` + `OperationPipeline` + `SchemaCompiler` + `StrictJsonLexicalGuard`, `ProblemProjector`, `PostgresConnectionConfigFactory`, `PgTenantTransactionPort`, `ResolveTenantScopeMiddleware`. Принимает хост-политики через DI/конфиг. |
| **Кольцо 0** | `packages/testing` | `axiomasoft/flex-testing` | `FlexChassis\Testing\` | Строго `require-dev`, изолирован от prod boot: `TestResourceGuard`, `GuardedPostgresProvisioner`. |
| **Кольцо 1** | `packages/sdk` | `axiomasoft/flex-sdk` | `FlexCrm\Sdk\` | **Строго 0 I/O** (0 PDO/Redis/HTTP/FS/Laravel-фасадов; зависит только от `axiomasoft/flex-kernel` и PHP 8.6). Хранит `ModuleManifest`, `VerticalModuleContract`, `FederatedModuleContract`, `AppPlacements`, атрибуты операций (`#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[RequiresEntitlement]`, `#[RequiresPermission]`, `#[AcceptPreviousContractHash]`, `#[FromRoute]`, `#[FromQuery]`, `#[PersonalData]`), `JsonSchemaValueObject`, `EntityRef`, дескрипторы прав/настроек/событий/квот, `FlexOrgScopeDecoder` и мост `Bridge\*` в точке сборки клетки. |

### 1.3. Шесть макро-клеток (`apps/<cell>`) и Composer-изоляция

Каждая клетка разворачивается как полностью независимый сервис и контейнерный образ без исходников соседних клеток:

| Клетка (`apps/<cell>`) | Composer | Роль в системе | Подключаемые `path`-репозитории |
|---|---|---|---|
| `apps/central` | `flexcrm/app-central` | Control Plane: провижининг, глобальная идентичность, тарифы/подписи `EntitlementSnapshot v2`, AI-биллинг и SaaS-биллинг | `../../packages/*`, `.private-vendor/*`, `../../modules/central/*` |
| `apps/crm` | `flexcrm/app-crm` | Tenant Data Plane: оргструктура, права и 4-контурный FLS, продажи, задачи, календарь, учёт времени, процессы, вертикали | `../../packages/*`, `.private-vendor/*`, `../../modules/crm/*`, `../../modules/verticals/*` |
| `apps/files` | `flexcrm/app-files` | Tenant Data + Heavy Storage Plane: Vaulter, TUS 1.0, Hocuspocus/Collab, таблицы, генерация документов | `../../packages/*`, `.private-vendor/*`, `../../modules/files/*` |
| `apps/messenger` | `flexcrm/app-messenger` | Tenant Realtime/Omnichannel Plane: Chatom-чаты, дискуссии сущностей, омниканал Proxyma, вебхуки, уведомления и дайджесты | `../../packages/*`, `.private-vendor/*`, `../../modules/messenger/*` |
| `apps/feed` | `flexcrm/app-feed` | Tenant Social & Compliance Plane: корпоративная лента SocKit (посты, опросы, объявления) и WORM-аудит | `../../packages/*`, `.private-vendor/*`, `../../modules/feed/*` |
| `apps/ai` | `flexcrm/app-ai` | AI Gateway Plane: AgentRuntime, федеративный `McpHub` (`/mcp`), PII-токенизация, `KnowKit` RAG, `ExternalEgress`, `OfficeAiBridge` | `../../packages/*`, `.private-vendor/*`, `../../modules/ai/*` |

**Правила Composer-упаковки:**
1. Внутри `packages/*` и `modules/*/*` **запрещены** локальные папки `vendor/`. Нетрекаемый `packages/kernel/vendor/` и ручной `packages/runtime/src/bootstrap.php` (`spl_autoload_register`) подлежат немедленному удалению.
2. Заброшенная директория `apps/comms/` удаляется полностью. Между `apps/messenger` и `apps/feed` обеспечивается полное физическое разведение: разные Composer-зависимости, разные PG-роли/схемы, разные Redis namespace/очереди, разные секреты Wire, разные Docker-образы.
3. В `autoload_psr4.php` одной клетки физически не должно быть классов модулей другой клетки (`apps/feed` не видит классы `crm` или `messenger`).
4. Prod-сборка образа выполняет:
   `COMPOSER_MIRROR_PATH_REPOS=1 composer install --working-dir=apps/<cell> --no-dev --prefer-dist --classmap-authoritative`
5. CLI `tools/bin/workspace lock:verify-consistent` проверяет синхронность версий сторонних пакетов между всеми 6 `apps/*/composer.lock`, наличие `"php": "^8.6"`, `"dont-discover": ["*"]` и прогон `composer-dependency-analyser` на `SHADOW_DEPENDENCY` и `DEV_DEPENDENCY_IN_PROD`.

### 1.4. Каноническая раскладка двухуровневых модулей и вертикалей

Каждый модуль располагается строго на 2 уровнях глубины:
- Продуктовый модуль: **`modules/<cell>/<Module>/`** (`FlexCrm\Modules\<Module>\`, Composer `flexcrm/mod-<kebab-slug>`)
- Индустриальная вертикаль: **`modules/verticals/<Vertical>/`** (`FlexCrm\Verticals\<Vertical>\`, Composer `flexcrm/vertical-<kebab-slug>`)

Внутреннее дерево модуля (`Adaptive Clean Slice`):

```text
modules/<cell>/<Module>/                 # или modules/verticals/<Vertical>/
├── composer.json                        # <= 60 LOC; зависит только от flex-kernel, flex-sdk, модулей своей клетки (или Contracts crm для вертикалей)
├── database/
│   └── migrations/                      # Packman SchemaSet (auto_load_migrations = false)
├── resources/
│   └── schemas/                         # Дополнительные JSON Schema / Blueprints
├── tests/
│   ├── Unit/
│   ├── Contract/
│   └── Feature/
└── src/
    ├── <Module>Manifest.php             # Реализует ModuleManifest (или VerticalModuleContract); <= 250 LOC; 0 I/O и состояния
    ├── Contracts/                       # <= 120 LOC на файл; виден только модулям СВОЕЙ клетки; межмодульный шов (in-tx-allowlist.json)
    │   ├── <Role>.php                   # Чистое ролевое имя интерфейса без *Port/*Interface
    │   └── Dto/                         # final readonly DTO для межмодульных контрактов
    ├── Domain/                          # @deptrac-internal; чистый PHP 8.6 + AllowedDomainLibraries; 0 Laravel/PDO/Redis/HTTP
    │   ├── Contracts/                   # Чистые интерфейсы репозиториев и доменных контрактов (DealRepository, без *Port/*Interface)
    │   ├── Models/                      # Агрегаты и сущности (final class Deal, без суффикса Entity)
    │   ├── ValueObjects/                # final readonly class (Money, QuietHours, без VO)
    │   ├── Enums/                       # BackedEnum без суффикса Enum (DealStatus)
    │   ├── Events/                      # Доменные события (<Entity><PastParticiple>: DealStageChanged)
    │   ├── Policies/                    # final readonly class <Concept>Policy (методы can*/assert*)
    │   ├── Services/                    # final readonly class <Concept>{Calculator,Matcher,Evaluator}
    │   └── Problems/                    # Ровно 1 класс: final class <Module>Problem extends DomainProblem
    ├── Application/                     # @deptrac-internal; сценарии и координация; 0 прямого SQL/HTTP
    │   ├── Contracts/                   # Исходящие интерфейсы-шлюзы (EgressGateway, TariffGate, DigestMailer, UploadSessionStore)
    │   ├── Actions/                     # Мутации: <VerbNoun>Action::execute(<VerbNoun>Input $in, OperationContext $ctx): <VerbNoun>Output (#[\NoDiscard])
    │   ├── Queries/                     # Чтение: <Get|List|SearchNoun>Query::execute(...) (#[\NoDiscard])
    │   ├── Services/                    # Координаторы: <Concept>Service
    │   ├── Dtos/                        # final readonly class <UseCase>{Input,Output,Item}
    │   ├── Listeners/                   # <Verb><Noun>On<Event>Listener::handle()
    │   ├── Projectors/                  # <ReadModel>Projector::on<Event>()
    │   └── Jobs/                        # <Verb><Noun>Job (#[Queue], #[Tries], #[Timeout])
    ├── Infrastructure/                  # @deptrac-internal; СТРОГО исходящие (driven) адаптеры; 0 Controller/Request/Routes/Mcp!
    │   ├── Persistence/                 # Pg<Aggregate>Repository, Eloquent/<Entity>Record
    │   ├── Adapters/                    # <TechOrVendor><Contract> (ProxymaEgressGateway, WireEntityAuthority, RedisAclCache)
    │   ├── Outbox/                      # Реализации outbox-публикаторов / консьюмеров
    │   ├── Mappers/                     # Внутренние SQL-гидраторы (final readonly class)
    │   └── Providers/                   # Максимум 1 <Module>ServiceProvider.php (<= 150 LOC) только для вендорных движков
    └── Presentation/                    # @deptrac-internal; СТРОГО входящие (driving) адаптеры; запрещён импорт Infrastructure\!
        ├── Http/{Controllers,Requests,Resources,Routes}/   # Только для потоковых/нестандартных протоколов (TUS, Hocuspocus, SSE/Stream)
        ├── Wire/                        # Нестандартные Wire-адаптеры (стандартные автогенерируются из #[ExposeWire])
        ├── Mcp/                         # Нестандартные MCP-адаптеры (стандартные автогенерируются из #[ExposeMcp])
        ├── Broadcast/                   # Reverb ChannelAuthorizer
        └── Console/                     # Artisan CLI команды (напр. SyncSheetsTariffCommand)
```

**Матрица использования интерфейсов (`interface`) vs `final readonly class`:**
- **Обязателен `interface`** (чистое ролевое имя без суффиксов):
  1. Репозиторий транзакционного агрегата (`Domain/Contracts/DealRepository`, 1 на агрегат).
  2. Узкий Read-Query интерфейс (CQRS Fast-Track, `Application/Contracts/`).
  3. Межмодульный шов в `src/Contracts/` (с контролем `in-tx-allowlist.json`).
  4. Внешний сетевой/файловый I/O шлюз (точка вызова `ExternalIoGuard::assertOutsideTransaction()`).
  5. Адаптер к `.private-vendor/*` (`Vaulter*`, `Chatom`, `SocKit`, `Commerz`, `Proxyma`, `Tariffler`, `AzGuard`).
- **Строго `final readonly class` БЕЗ интерфейса:**
  1. Доменные политики и калькуляторы (`Domain/Policies/`, `Domain/Services/`).
  2. Сценарии `*Action`, `*Query`, `*Service` (`Application/{Actions,Queries,Services}/`).
  3. Внутренние SQL-гидраторы/мапперы (`Infrastructure/Mappers/`).

**Устранение ошибки `tools/deptrac/layers.yaml`:**
В старом `layers.yaml` слой `Presentation` не имел доступа к `ChassisRuntimeWireOutbox` и имел доступ к `Infrastructure`, что спровоцировало помещение 41+ транспортного файла в `Infrastructure/`. В новом `tools/deptrac/layers.yaml`:
- Шасси разделено на `ChassisTransportRuntime` (`packages/wire` + транспортная часть `packages/runtime`) и `ChassisPersistenceOutbox` (`packages/outbox` + `Database`/`Outbox` часть `packages/runtime`).
- `Presentation` получает доступ к `[Application, Domain, Contracts, ChassisKernel, FlexSdk, ChassisTransportRuntime, Framework, AllowedDomainLibraries]`.
- Ребро **`Presentation -> Infrastructure` удалено полностью**.
- Парный `tools/deptrac/cells.yaml` запрещает кросс-клеточные импорты между 6 клетками и ограничивает `modules/verticals/*` зависимостями только от `FlexSdk` и `Contracts` модулей клетки `crm` (0 импортов `Vertical -> Vertical` и `Core Module -> Vertical`).

---

## 2. Полный словарь нейминга с PCRE2-правилами (`tools/bin/naming-lint`)

### 2.1. Сводный каталог PCRE2-правил автоматического линтинга

Все правила ниже исполняются утилитой `tools/bin/naming-lint` (флаг `--strict` на Этапе 5; в переходный период допускается `architecture/naming-baseline.json`).

| ID правила | Область | Каноническая PCRE2-регулярка | Примеры нормы | Жёсткий запрет (Ban) |
|---|---|---|---|---|
| `NL-FS-001` | Путь модуля / вертикали | `^modules/(?:central\|crm\|files\|messenger\|feed\|ai\|verticals)/[A-Z][a-zA-Z0-9]+/src/(?:Contracts\|Domain\|Application\|Infrastructure\|Presentation)(?:/[A-Z][a-zA-Z0-9]+)*\.php$` | `modules/crm/Sales/src/Application/Actions/MoveDealStageAction.php` | Плоские `modules/{messenger,notifications,feed,audit}/src/...`, `Infrastructure/Persistence/Http/` |
| `NL-COMP-002` | Composer-пакеты | Шасси+SDK: `^axiomasoft/flex-(?:kernel\|wire\|outbox\|runtime\|testing\|sdk)$`<br>Клетки: `^flexcrm/app-(?:central\|crm\|files\|messenger\|feed\|ai)$`<br>Модули: `^flexcrm/mod-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$`<br>Вертикали: `^flexcrm/vertical-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$` | `axiomasoft/flex-sdk`<br>`flexcrm/app-crm`<br>`flexcrm/mod-sales`<br>`flexcrm/vertical-construction` | `flexcrm/cell-*`, `flexcrm/crm-*`, `flexcrm/messenger`, `axiomasoft/flex-core-sdk` |
| `NL-PHP-003` | PHP Namespaces | Шасси: `^FlexChassis\\(?:Kernel\|Wire\|Outbox\|Runtime\|Testing)(?:\\[A-Z][a-zA-Z0-9]*)*$`<br>SDK: `^FlexCrm\\Sdk(?:\\[A-Z][a-zA-Z0-9]*)*$`<br>Клетки: `^App(?:\\[A-Z][a-zA-Z0-9]*)*$`<br>Модули: `^FlexCrm\\Modules\\[A-Z][a-zA-Z0-9]*\\(?:Contracts\|Domain\|Application\|Infrastructure\|Presentation)(?:\\[A-Z][a-zA-Z0-9]*)*$`<br>Вертикали: `^FlexCrm\\Verticals\\[A-Z][a-zA-Z0-9]*\\(?:Contracts\|Domain\|Application\|Infrastructure\|Presentation)(?:\\[A-Z][a-zA-Z0-9]*)*$` | `FlexCrm\Sdk\Operation\Operation`<br>`FlexCrm\Modules\Sales\Domain\Models\Deal`<br>`FlexCrm\Verticals\Construction\Application\Actions\InspectSiteAction` | `FlexCrm\Crm\Tasks\`, `FlexChassis\CoreSdk\`, `FlexCrm\Kernel\`, `FlexCrm\Core\Sdk\` |
| `NL-PHP-004` | Архетипы сценариев и DTO | Action: `^[A-Z][a-zA-Z0-9]+Action$` (`::execute`)<br>Query: `^(?:Get\|List\|Search\|Check\|Resolve\|Find)[A-Z][a-zA-Z0-9]+Query$` (`::execute`)<br>Service: `^[A-Z][a-zA-Z0-9]+Service$`<br>DTO: `^[A-Z][a-zA-Z0-9]+(?:Input\|Output\|Item)$` | `MoveDealStageAction::execute()`<br>`GetDealQuery::execute()`<br>`SeatTransferService`<br>`MoveDealStageInput` / `Output` | `*Operation`, `*CommandHandler`, `*QueryHandler`, `*Handler` в `Application/`, голые глаголы без суффикса |
| `NL-PHP-005` | Анти-мусор и вендоры в ядре/домене | Запрет имён: `^(?!.*(?:Manager\|Helper\|Util\|Utils\|Common\|Base\|Handler\|Enum\|VO)$)(?!^(?:Manage\|Handle\|Do\|Perform)[A-Z])[A-Z][a-zA-Z0-9]+$`<br>Запрет вендоров в `Domain\|Application`: `/(?:Vaulter\|Chatom\|Sockit\|Proxyma\|Tariffler\|Azguard)/i` | `StageTransitionPolicy`<br>`SeatProrationCalculator`<br>`EgressGateway` | `DealManager`, `StringHelper`, `BaseService`, `DealStatusEnum`, `MoneyVO`, `ProxymaEgress` в `Application/` |
| `NL-PHP-006` | Чистые имена интерфейсов | В `packages/sdk`, `modules/**`, `modules/verticals/**`: `^(?!.*(?:Port\|Interface\|Contract)$)[A-Z][a-zA-Z0-9]+$`<br>Трейты: `^(?:Has\|Can\|InteractsWith)[A-Z][a-zA-Z0-9]+$` | `DealRepository`, `EntityAuthority`, `DigestMailer`, `TariffGate`, `EgressGateway`, `UploadSessionStore` | `DealRepositoryPort`, `DealRepositoryInterface`, `TariffGatePort` (внутри модулей), `DigestMailerPort` |
| `NL-PG-007` | PG 19 Схемы | `^(?:provisioning\|identity\|entitlements\|billing\|ai_metering\|marketplace\|integration\|meta\|ext\|org\|access\|settings\|entities\|views\|projects\|boards\|smart_process\|workflows\|sales\|tasks\|calendar\|attendance\|commerce\|mod\|files\|messenger\|notifications\|feed\|audit\|ai\|ai_agt\|ai_knk\|ai_pxm\|vert_[a-z][a-z0-9_]{1,26})$` | `sales.deals`, `views.saved_views`, `vert_construction.sites` | `sys.*`, `core.*`, `crm_platform.*`, `crm.*`, `comms.*`, `social.*`, `office_ops.*`, `public.migrations` |
| `NL-PG-008` | PG 19 Таблицы, колонки и объекты | Host-таблицы: `^(?!^(?:crm\|tsk\|org\|ntf\|sys\|core\|sp\|proc\|soc\|comms)_)[a-z][a-z0-9_]{1,31}$`<br>Вторичные объекты (`<=63` байт): `^[a-z][a-z0-9_]{1,62}(?:_pkey\|_uk\|_fk\|_chk\|_idx\|_gin_idx\|_gist_idx\|_hnsw_idx\|_trg\|_rls)$` | `sales.deals`, `tasks.wakeups`, `deals_company_id_fk`, `deals_tenant_select_rls` | `crm_deals`, `tsk_tasks`, `org_companies`, `ntf_deliveries`, `FOR ALL` политики, `pg_advisory_lock` |
| `NL-PG-009` | PG 19 Функции | `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*_v[1-9][0-9]*$` | `outbox.append_event_v1`, `access.verify_epoch_fence_v1` | `appendevt`, `ackdelivery`, `SECURITY DEFINER` без `SET search_path = pg_catalog` |
| `NL-PG-010` | PG 19 GUC и Роли | GUC: `^flexcrm\.[a-z][a-z0-9_]*$` *(+ валидируемые расширенные GUC клеток: `vaulter.tenant_id`, `messenger.erasure_job`)*<br>Роли кластера (33): `^(?:(?:cp\|crm_core\|office_files\|messenger\|feed\|ai_gateway)_(?:owner\|migrator\|maintenance\|runtime\|worker)\|org_tree_reader\|flexcrm_archiver\|flexcrm_replicator)$` | `flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.actor_user_id`, `crm_core_runtime` | `app.tenant_id`, `app.company_id`, `app.current_actor_id`, `comms_social_*`, `BYPASSRLS` у runtime/worker |
| `NL-KEY-011` | Права (`capabilities`) и Настройки | Права: `^(?:[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\|wire\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\|webhooks\.[a-z][a-z0-9_]*\.(?:inbound\|outbound))$`<br>Настройки: `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$` | `sales.deal.move_stage`, `tasks.task.assign`, `construction.site.view`, `sales.pipeline.auto_archive_days` | `wsp.*`, `tsk.*`, `mkg.*`, `att.*`, `cns.*`, `soc.*`, `crm.crm.*`, `office_files.company_drive.read`, гранты `ai.*` в пользовательских ролях |
| `NL-KEY-012` | Тарифные слоты и фичи | Слоты: `^(?:plan\|app\|addon\|pack):[a-z][a-z0-9_]*$`<br>Фичи/квоты: `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.(?:enabled\|limit\|days)$` | `plan:base`, `app:construction`, `app:construction_external`, `app:accounting`, `addon:collab`, `pack:ai_tokens_10m`, `construction.seats.limit`, `collab.core.enabled` | `app:construction:external_seat`, `vertical.construction.seats`, `vaulter.collab`, `attendance.enabled`, `core`, `base:plan` |
| `NL-EVT-013` | События Outbox / CloudEvents | Ключ: `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.v[1-9][0-9]*$`<br>CloudEvents `type`: `^io\.flexcrm\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.v[1-9][0-9]*$` | `core.entity.created.v1`, `sales.deal.stage_changed.v1`, `io.flexcrm.sales.deal.stage_changed.v1` | Версии без `.vN`, множественное число сущности, несогласованное время глагола |
| `NL-REST-014` | REST HTTP маршруты | `^/api/v1/(?:verticals/[a-z][a-z0-9-]*/)?[a-z][a-z0-9-]*(?:/(?:[a-z][a-z0-9-]*\|\{[a-z][a-zA-Z0-9]*\}))*$` | `/api/v1/sales/deals/{dealId}/move-stage`, `/api/v1/tasks/{taskId}/assign`, `/api/v1/verticals/construction/sites/{siteId}/inspect` | `/api/v1/crm/crm/...`, `/api/v1/deals/{dealId}/stage` (без глагола действия), `PUT` для частичного патча |
| `NL-WIRE-015` | Wire RPC URL и заголовки | URL: `^/internal/v1/[a-z][a-z0-9-]*/[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$`<br>Заголовки: `^FlexCrm-(?:Context\|Signature\|Content-Digest\|Operation-Id\|Idempotency-Key\|Deadline-Remaining-Ms\|Replayed\|Contract-Hash\|Caller-Cell\|Trace-Id)$` (+ `traceparent`, `tracestate`) | `POST /internal/v1/sales/deals/move-stage`<br>`FlexCrm-Signature`, `FlexCrm-Contract-Hash` | `X-FlexCrm-*`, `X-Flex-Wire-*`, `^X-`, `/operations/invoke`, `/internal/v1/crm/crm/...`, неподписанный 4xx/5xx |
| `NL-MCP-016` | Имена MCP-тулов | `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` | `sales_move_deal_stage`, `tasks_assign_task`, `construction_inspect_site`, `feed_create_poll` | Точки `sales.move_deal_stage`, слэши `/`, длина `> 64`, `mcp__*`, `comms_*`, `soc_*`, `tsk_*`, `cns_*`, `att_*`, `ntf_*`, `hotel_*` |
| `NL-ERR-017` | Коды ошибок и URN | Код: `^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$`<br>URN: `^urn:flexcrm:error:[a-z][a-z0-9_]*:[a-z][a-z0-9_]*$` | `sales.deal_not_found`, `entitlements.snapshot_stale`, `urn:flexcrm:error:sales:deal_not_found` | `crm.core.*` (3 сегмента), `FeedProblem`/`CrmProblem` с `int $status` в конструкторе |

### 2.2. Детализация правил по слоям

#### А. PHP 8.6 классы, методы и чистые контракты
1. **Сценарии мутаций и чтения (CQRS без шины):**
   - Мутации: `final readonly class <VerbNoun>Action` в `Application/Actions/` с методом:
     `#[\NoDiscard] public function execute(<VerbNoun>Input $in, OperationContext $ctx): <VerbNoun>Output`
   - Чтение: `final readonly class <Get|List|SearchNoun>Query` в `Application/Queries/` с методом:
     `#[\NoDiscard] public function execute(<Get|List|SearchNoun>Input $in, OperationContext $ctx): <Get|List|SearchNoun>Output`
   - Оркестраторы/координаторы: `final readonly class <Concept>Service` в `Application/Services/`.
   - Атрибуты SDK `FlexCrm\Sdk\Operation\*` (`#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[RequiresEntitlement]`, `#[RequiresPermission]`, `#[AcceptPreviousContractHash]`) навешиваются **непосредственно на класс `*Action`/`*Query`**; `OperationPipeline` (`packages/runtime`) и build-time `ManifestCompiler` / `ops-compile` генерируют маршруты REST/Wire/MCP без ручных контроллеров и `*McpToolContributor` классов.
2. **DTO и Value Objects:**
   - `<UseCase>Input`, `<UseCase>Output`, `<UseCase>Item`: `final readonly class` с promoted constructor properties (соблюдение однократной инициализации `readonly` в PHP 8.6), параметры REST path/query помечаются `#[FromRoute]` / `#[FromQuery]` (в Wire и MCP вся схема плоская; передача route/query ключа в REST JSON body отвергается с `400`).
   - В `Domain/` и `Contracts/` категорически запрещён тип `float` (деньги — `Money` / `BigDecimal` / `int` в минорных единицах `*_minor` + `char(3)` currency; расчёты тарифов/НДС — `brick/math`).
3. **Именование интерфейсов (закрытый конфликт `CF-04`):**
   - В `packages/sdk`, `modules/**` и `modules/verticals/**`: **строго чистые ролевые имена без суффиксов `*Port`, `*Interface`, `*Contract`**: `DealRepository`, `EntityAuthority`, `DigestMailer`, `TariffGate`, `EgressGateway`, `UploadSessionStore`.
   - Реализации несут префикс технологии или доменного адаптера: `PgDealRepository`, `WireEntityAuthority`, `RedisAclCache`, `ProxymaEgressGateway`.
   - В `packages/kernel` публичные `*Port` (`TariffGatePort`, `TenantTransactionPort`, `AuditPort`) сохраняются с версионированными алиасами ради совместимости контрактов; вендорные FQCN (`.private-vendor/*`) неприкосновенны.
4. **Единая модель ошибок (`DomainProblem`, `CF-08` / `ADR-N04`):**
   - Каждый модуль имеет ровно один `final class <Module>Problem extends DomainProblem` в `src/Domain/Problems/` с закрытым конструктором и статическими фабриками.
   - Конструктор `DomainProblem` принимает `ProblemCategory` (без HTTP-кодов в домене!), `errorCode` формата `<domain>.<snake_reason>`, `urn:flexcrm:error:<domain>:<reason>`, безопасный `context`/`extensions`, `retryable`, `invalidParams`.
   - `ProblemProjector` (`packages/runtime`) проецирует `DomainProblem` в RFC 9457 HTTP (`application/problem+json`), подписанный HMAC Wire 4xx/5xx ответ и MCP `CallToolResult(isError: true)` (кроме `InvariantViolation` 500 → JSON-RPC `-32603`).

#### Б. PostgreSQL 19: схемы, роли, таблицы, функции, GUC и RLS
1. **Схемы (строго по владельцу, 0 `sys`/`core`/`crm_platform`/`comms`, `CF-06`):**
   - БД Control Plane (`flexcrm_control`): `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace`, `integration`, `meta`, `ext`.
   - БД Tenant Data Plane (`acc_<hex>`): `org`, `access`, `settings`, `entities`, `views`, `projects`, `boards`, `smart_process`, `workflows`, `sales`, `tasks`, `calendar`, `attendance`, `commerce`, `mod`, `vert_<slug>`, `files`, `messenger`, `notifications`, `feed`, `audit`, `ai`, `ai_agt`, `ai_knk`, `ai_pxm`, `integration`, `meta`, `ext` + маркер `public.tenant_binding`.
   - `REVOKE CREATE ON SCHEMA public FROM PUBLIC`; у всех `*_runtime` и `*_worker` ролей жёстко `search_path = pg_catalog`.
2. **33 фиксированные роли кластера (`ADR-N07`, `S07`):**
   - 6 клеток (`cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway`, при необходимости унифицируемые через `ClusterRoleCatalog`) × 5 ролей (`owner`, `migrator`, `maintenance`, `runtime`, `worker`) = 30 ролей.
   - + 3 узкие служебные роли: `org_tree_reader`, `flexcrm_archiver`, `flexcrm_replicator`.
   - Запрещены общие роли `comms_social_*`, членство `*_migrator` в `*_maintenance` и `BYPASSRLS` у `*_runtime` / `*_worker`.
3. **Таблицы и колонки:**
   - Host-таблицы: чистые существительные во множественном числе `<= 32` байт без повторения префикса схемы (`sales.deals`, `tasks.tasks`, `tasks.wakeups`, `org.companies`, `messenger.channels`, `notifications.deliveries`).
   - Вендорные таблицы внутри схемы модуля-владельца сохраняют вендорный префикс (`entitlements.trf_*`, `access.azg_*`, `files.v_*`, `commerce.cmz_*`, `feed.sck_*`, `ai_agt.cllm_*`, `ai_pxm.pxm_*`) с меткой `"ownership": "vendor"` в `data-ownership.json`.
   - Исключения канона, зафиксированные в `DECISIONS.md`: единый реестр назначений мест `access.acc_app_seat_assignments` + `access.acc_seat_pool_caps`, реестр инсталляций `mod.installed_apps`, таблица токенизации ПДн `ai.ai_pii_map` и консолидированная `ai.ai_catalog_mounts`.
   - Колонки: PK `id uuid DEFAULT uuidv7()`, FK `<singular>_id`, boolean `is_* | has_* | can_*`, время `<past_participle>_at timestamptz`, дата `<noun>_on date`, деньги `<noun>_minor bigint` + `<noun>_currency char(3)`, полиморфные ссылки `subject_type text` (`<domain>.<singular_entity>`, без `\`) + `subject_id uuid`.
4. **GUC и 4-политичный InitPlan RLS (`CF-07`, `CF-08`):**
   - Строго `SET LOCAL flexcrm.*`: `flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`, `flexcrm.correlation_id` (+ валидируемые расширенные GUC клеток `vaulter.tenant_id`, `messenger.erasure_job`). Префикс `app.*` запрещён.
   - Через `RlsPolicyBuilder` для каждой tenant-таблицы создаются `ENABLE + FORCE ROW LEVEL SECURITY` и **4 раздельные политики** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`), каждая использует некоррелированный `(SELECT current_setting('flexcrm....', true))` (`InitPlan`).

#### В. Ключи прав, тарифных слотов, REST, Wire, MCP и ошибок
1. **Права (`capabilities`):** `<domain>.<singular_resource>.<action>` (`sales.deal.move_stage`, `tasks.task.assign`, `construction.site.view`). Инфраструктурные исключения: `wire.<domain>.<op>`, `webhooks.<domain>.(inbound|outbound)`. В пользовательских ролях запрещены любые гранты `ai.*`.
2. **Тарифные слоты и фичи (`CF-12`):**
   - Слоты: `(plan|app|addon|pack):<slug>` (`plan:base`, `plan:business`, `app:construction`, `app:construction_external`, `app:accounting`, `app:hospitality`, `addon:collab`, `addon:sheets`, `pack:ai_tokens_10m`).
   - Фичи и квоты (строго 3 сегмента): `<domain>.<item>.(enabled|limit|days)` (`sales.core.enabled`, `construction.seats.limit`, `files.storage_gb.limit`, `audit.retention.days`).
3. **REST API (OpenAPI 3.1):** `/api/v1/<kebab-domain>/<kebab-plural-resource>` (если ресурс совпадает с доменом, по AIP-122 ед.ч. на действии: `/api/v1/tasks/{taskId}/assign`; для вертикалей `/api/v1/verticals/<slug>/<plural-resource>`; для кастомных действий `POST .../{id}/<kebab-action>`; для частичного обновления — `PATCH`).
4. **Wire HTTP RPC (`CF-10`, `CF-14`):**
   - Пооперационные URL: `POST /internal/v1/<domain>/<resource>/<kebab-action>`.
   - Заголовки строго **`FlexCrm-*` без `X-`**: `FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Contract-Hash`, `FlexCrm-Caller-Cell`, `FlexCrm-Trace-Id` + W3C `traceparent`.
   - **Обязательная HMAC-подпись всех 4xx/5xx ответов**. Дедлайн-бюджет: caller `>= 201ms`, receiver `>= 151ms` (резерв `150ms`).
5. **MCP Protocol (`CF-09`):**
   - Имя тула: `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, `<= 64` симв., **0 точек** — совместимо с Claude Messages API / OpenAI Codex / Gemini). Логический идентификатор операции (`sales.move_deal_stage`) сохраняется в метаданных `x-flexcrm-logical-tool` или `operation_id`, но не в `name`.
   - Рекурсивный запрет граничных ключей во всех уровнях JSON Schema и `StrictJsonLexicalGuard`: `tenant_id`, `account_id`, `company_id`, `active_company_id`, `actor_id`, `actor_user_id`, `actor_type`, `active_role_id`, `scope`, `grants`, `host_scope_hash`, `policy_epoch`, `incarnation`.

---

## 3. Сводная таблица переименований «Было на `HEAD = 47ff495` → Стало в `plan-new`»

### 3.1. Пакеты, клетки, модули и вертикали

| Группа / Клетка | Было (`HEAD = 47ff495`) | Стало (`plan-new`) | Composer | Корневой PHP Namespace | `<domain>` | Статус / Действие |
|---|---|---|---|---|---|---|
| **Кольцо 0** | `packages/{kernel,wire,outbox,runtime,testing}` | без изменений *(удалить `packages/kernel/vendor/` и `runtime/src/bootstrap.php`)* | `axiomasoft/flex-{kernel,wire,outbox,runtime,testing}` | `FlexChassis\{Kernel,Wire,Outbox,Runtime,Testing}\` | `kernel`, `wire` | Очистка от S17-утечек + ремонт 19 багов |
| **Кольцо 1** | *(отсутствовал)* | `packages/sdk` | `axiomasoft/flex-sdk` | `FlexCrm\Sdk\` | `sdk` | **[NEW]** Без-I/O продуктовый Core SDK |
| **Клетки (6)** | `apps/{central,crm,files,messenger,feed,ai}` + `apps/comms` | `apps/{central,crm,files,messenger,feed,ai}` | `flexcrm/app-{central,crm,files,messenger,feed,ai}` | `App\` | `central..ai` | **Удалить `apps/comms/`**, развести `messenger` и `feed` |
| **central** | `modules/central/Provisioning` | `modules/central/Provisioning` | `flexcrm/mod-provisioning` | `FlexCrm\Modules\Provisioning\` | `provisioning` | Добавить `composer.json` и `Manifest` |
| **central** | `modules/central/GlobalIdentity` | `modules/central/Identity` | `flexcrm/mod-identity` | `FlexCrm\Modules\Identity\` | `identity` | Переименовать (убрать `Global`) |
| **central** | `modules/central/Entitlements` | `modules/central/Entitlements` | `flexcrm/mod-entitlements` | `FlexCrm\Modules\Entitlements\` | `entitlements` | Добавить `composer.json` и `Manifest` |
| **central** | `modules/central/AiMetering` | `modules/central/AiMetering` | `flexcrm/mod-ai-metering` | `FlexCrm\Modules\AiMetering\` | `ai_metering` | Добавить `composer.json` и `Manifest` |
| **central** | `modules/central/SaasBilling` | `modules/central/Billing` | `flexcrm/mod-billing` | `FlexCrm\Modules\Billing\` | `billing` | Переименовать (убрать `Saas`); сохранить N−1 `AiFinaExportPort` |
| **crm** | `modules/crm/OrgStructure` | `modules/crm/Organization` | `flexcrm/mod-organization` | `FlexCrm\Modules\Organization\` | `org` | Переименовать; вынести настройки в `Settings` |
| **crm** | `modules/crm/Access` | `modules/crm/Access` | `flexcrm/mod-access` | `FlexCrm\Modules\Access\` | `access` | Ликвидировать `SystemRoleCatalogDefinition` в пользу SPI |
| **crm** | *(внутри `OrgStructure`)* | `modules/crm/Settings` | `flexcrm/mod-settings` | `FlexCrm\Modules\Settings\` | `settings` | **[NEW]** 7-уровневый каскад + Outbox-репликация |
| **crm** | *(разбросано по 10 модулям)* | `modules/crm/EntityDirectory` | `flexcrm/mod-entity-directory` | `FlexCrm\Modules\EntityDirectory\` | `entities` | **[NEW]** `EntityAuthority`, `entity_links`, `EntityTypeRegistry` |
| **crm** | *(внутри `Tasks`)* | `modules/crm/SavedViews` | `flexcrm/mod-saved-views` | `FlexCrm\Modules\SavedViews\` | `views` | **[NEW]** Платформенный движок сохранённых представлений |
| **crm** | *(планировалось / в `Tasks`)* | `modules/crm/Projects` | `flexcrm/mod-projects` | `FlexCrm\Modules\Projects\` | `projects` | **[NEW]** `ProjectSpaces` + автосвязь Задач/Диска/Чата/Ленты |
| **crm** | *(внутри модулей)* | `modules/crm/Boards` | `flexcrm/mod-boards` | `FlexCrm\Modules\Boards\` | `boards` | **[NEW]** Универсальные доски + LexoRank Base-62 + `Automation` |
| **crm** | `modules/crm/Crm` | `modules/crm/Sales` | `flexcrm/mod-sales` | `FlexCrm\Modules\Sales\` | `sales` | **Убрать тавтологию `crm.crm.*`** |
| **crm** | `modules/crm/DynamicProcesses` | `modules/crm/SmartProcesses` + `modules/crm/Workflows` | `flexcrm/mod-smart-processes`, `flexcrm/mod-workflows` | `FlexCrm\Modules\{SmartProcesses,Workflows}\` | `smart_process`, `workflows` | **Сплит:** конструктор сущностей vs графовый BPM |
| **crm** | `modules/crm/Tasks` | `modules/crm/Tasks` | `flexcrm/mod-tasks` | `FlexCrm\Modules\Tasks\` | `tasks` | Вынести `WakeupDriver`, `SavedViews`, `WorkCalendar` |
| **crm** | `modules/crm/Calendar` | `modules/crm/Calendar` | `flexcrm/mod-calendar` | `FlexCrm\Modules\Calendar\` | `calendar` | Принять владение `work_calendars` (РФ) |
| **crm** | `modules/crm/Attendance` | `modules/crm/Attendance` | `flexcrm/mod-attendance` | `FlexCrm\Modules\Attendance\` | `attendance` | Замена префикса `att.*` → `attendance.*` |
| **crm** | `modules/crm/TenantCommerce` | `modules/crm/Commerce` | `flexcrm/mod-commerce` | `FlexCrm\Modules\Commerce\` | `commerce` | Переименовать (убрать `Tenant`) |
| **crm** | `modules/crm/VerticalHost` | `modules/crm/VerticalHost` | `flexcrm/mod-vertical-host` | `FlexCrm\Modules\VerticalHost\` | `vertical_host` | Единый `app-manifest.v2` и `AppPlacements` |
| **crm** | *(резерв)* | `modules/crm/Marketing` | `flexcrm/mod-marketing` | `FlexCrm\Modules\Marketing\` | `marketing` | Замена префикса `mkg.*` → `marketing.*` |
| **files** | `modules/files/DocumentVault` | `modules/files/DocumentVault` | `flexcrm/mod-document-vault` | `FlexCrm\Modules\DocumentVault\` | `files` | Починить PSR-4 у 2 классов `Vaulter` |
| **files** | `modules/files/OfficeCollab` | `modules/files/Collab` | `flexcrm/mod-collab` | `FlexCrm\Modules\Collab\` | `collab` | Переименовать (убрать `Office`) |
| **files** | `modules/files/Spreadsheets` | `modules/files/Spreadsheets` | `flexcrm/mod-spreadsheets` | `FlexCrm\Modules\Spreadsheets\` | `sheets` | Перенести команду из `apps/files/bootstrap/providers.php` |
| **files** | `modules/files/DocumentTemplates` | `modules/files/DocumentTemplates` | `flexcrm/mod-document-templates` | `FlexCrm\Modules\DocumentTemplates\` | `templates` | Убрать контроллеры из `Infrastructure/` |
| **messenger** | `modules/messenger` *(плоский)* | `modules/messenger/Messenger` | `flexcrm/mod-messenger` | `FlexCrm\Modules\Messenger\` | `messenger` | **Поднять на 2-й уровень** + вернуть `Erasure` из `audit` |
| **messenger** | `modules/notifications` *(плоский)* | `modules/messenger/Notifications` | `flexcrm/mod-notifications` | `FlexCrm\Modules\Notifications\` | `notifications` | **Поднять на 2-й уровень** |
| **feed** | `modules/feed` *(плоский)* | `modules/feed/Feed` | `flexcrm/mod-feed` | `FlexCrm\Modules\Feed\` | `feed` | **Поднять на 2-й уровень** |
| **feed** | `modules/audit` *(плоский)* | `modules/feed/Audit` | `flexcrm/mod-audit` | `FlexCrm\Modules\Audit\` | `audit` | **Поднять на 2-й уровень** (убрать `Erasure` в `Messenger`) |
| **ai** | `modules/ai/{AgentRuntime,ExternalEgress,McpHub,KnowledgeRag,OfficeAiBridge}` | без изменения пути | `flexcrm/mod-{agent-runtime,external-egress,mcp-hub,knowledge-rag,office-ai-bridge}` | `FlexCrm\Modules\{AgentRuntime,ExternalEgress,McpHub,KnowledgeRag,OfficeAiBridge}\` | `agents`, `egress`, `mcp`, `knowledge`, `office_ai` | Добавить `composer.json` и `Manifest`, перенести MCP в `OperationPipeline` |
| **verticals** | `modules/verticals/Construction` (+ план) | `modules/verticals/{Construction,Hospitality,Clinics,Logistics}` *(+ внешнее 1st-party `iFina` `aifina`)* | `flexcrm/vertical-{construction,hospitality,clinics,logistics}` | `FlexCrm\Verticals\{Construction,Hospitality,Clinics,Logistics}\` | `construction`, `hospitality`, `clinics`, `logistics` *(и `aifina`)* | Замена `cns.* → construction.*`, `hotel.* → hospitality.*` |

### 3.2. Схемы PostgreSQL 19 (1 схема = 1 владелец)

| БД | Было / Черновые варианты | Стало в `plan-new` (`DECISIONS.md`) | Владелец (модуль / роль) | Примечание |
|---|---|---|---|---|
| `flexcrm_control` | `public` / разрозненные | `provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `marketplace`, `integration`, `meta`, `ext` | Модули `central/*` / `cp_owner` | Переименование `billing.cp_aifina_*` с N−1 view; журнал `meta.schema_migrations` |
| `acc_<hex>` | `crm.*`, `crm_deals`, `crm_platform.*` | `sales` (`sales.deals`, ...) | `Sales` / `crm_core_owner` | Перенос через `ALTER TABLE ... SET SCHEMA` + обновляемый VIEW `crm.*` |
| `acc_<hex>` | `org.*` (`org_companies`, `org_settings`, `mod_vertical_seat_assignments`) | `org`, `settings` | `Organization`, `Settings` | Настройки вынесены в `settings`; места перенесены в `access.acc_app_seat_assignments` |
| `acc_<hex>` | `access.*` | `access` (`acc_app_seat_assignments`, `acc_seat_pool_caps`, `azg_*`) | `Access` | Единый реестр per-seat лицензий |
| `acc_<hex>` | `sys.*` / `core.*` / внутри модулей | `entities`, `views`, `projects`, `boards` | `EntityDirectory`, `SavedViews`, `Projects`, `Boards` | 0 схем `sys` и `core` |
| `acc_<hex>` | `crm_smart` / `crm_workflows` / `proc.*` / `sp.*` | `smart_process`, `workflows` | `SmartProcesses`, `Workflows` | Сплит конструктора и BPM |
| `acc_<hex>` | `tasks.*`, `calendar.*`, `attendance.*`, `commerce.*`, `mod.*` | `tasks`, `calendar`, `attendance`, `commerce`, `mod` | Одноимённые модули | В `calendar` переносится `work_calendars`; `tasks.wakeups` вместо `sys_wakeups` |
| `acc_<hex>` | *(отсутствовала / внутри `crm`)* | `vert_<slug>` (`vert_construction`, ...) | `modules/verticals/<Vertical>` | Задаётся только в Golden Template (`0` runtime DDL) |
| `acc_<hex>` | `files.*` | `files` (`files.*`, вендор `v_*`) | `DocumentVault`, `Collab`, `Spreadsheets`, `DocumentTemplates` | Разделение Data/Control Plane |
| `acc_<hex>` | `comms.*`, `audit.ntf_*` | `messenger`, `notifications` | `Messenger`, `Notifications` | Таблицы `audit.ntf_*` переносятся в схему `notifications` |
| `acc_<hex>` | `social.*`, `audit.*` | `feed`, `audit` | `Feed`, `Audit` | Переименование `social → feed`, WORM-ограничение `feed_runtime` в `audit` |
| `acc_<hex>` | `ai.*` (два конфликтных `ai_catalog_mounts`) | `ai`, `ai_agt`, `ai_knk`, `ai_pxm` | Модули `ai/*` / `ai_gateway_owner` | Консолидация дубля `ai.ai_catalog_mounts` в единую миграцию |
| `acc_<hex>` | `public.migrations`, `meta`, `ext`, `integration` | `integration`, `meta`, `ext` + маркер `public.tenant_binding` | Шасси / `Packman` | Журнал `meta.schema_migrations`; `public.migrations` ликвидируется |

### 3.3. Префиксы прав, тарифных слотов/фич и MCP-тулов

| Контур | Было (`HEAD = 47ff495` / ранние отчёты) | Стало (`plan-new`) |
|---|---|---|
| **Права (`capabilities`)** | `wsp.member.remove`, `tsk.task.*`, `mkg.campaign.*`, `att.timesheet.*`, `cns.object.view`, `soc.post.*`, `sp.entity.*`, `proc.*`, `cal.*`, `crm.crm.*`, `comms.*`, `ntf.*`, `office_files.company_drive.read` | `org.member.remove`, `tasks.task.*`, `marketing.campaign.*`, `attendance.timesheet.*`, `construction.site.view`, `feed.post.*`, `smart_process.record.*`, `workflows.*`, `calendar.*`, `sales.*`, `messenger.*`, `notifications.*`, `files.drive.view` |
| **Тарифные слоты** | `core`, `plan`, `base:plan`, `addon`, `app:construction:external_seat` | `(plan\|app\|addon\|pack):<slug>` → `plan:base`, `plan:business`, `app:construction`, `app:construction_external`, `app:accounting`, `app:hospitality`, `addon:collab`, `addon:sheets`, `pack:ai_tokens_10m` |
| **Тарифные фичи/квоты** | `vaulter.collab` + `vaulter.collab.enabled`, `vaulter.sheets` + `vaulter.sheets.enabled`, `attendance.enabled` + `attendance.core.enabled`, `vertical.construction.seats` | `<domain>.<item>.(enabled\|limit\|days)` → `collab.core.enabled`, `sheets.core.enabled`, `attendance.core.enabled`, `construction.seats.limit` |
| **MCP-тулы (`name`)** | `sales.move_deal_stage` (точка!), `crm.*`, `comms.*`, `soc.*`, `ntf.*`, `tsk.*`, `att.*`, `cns.*`, `sp.*`, `proc.*`, `cal.*`, `kb.*`, `vaulter.*`, `office.*`, `hotel.*`, бан `aifina` в `CanonicalToolRegistry` | `sales_move_deal_stage`, `messenger_*`, `feed_*`, `notifications_*`, `tasks_*`, `attendance_*`, `construction_*`, `smart_process_*`, `workflows_*`, `calendar_*`, `knowledge_*`, `files_*`, `collab_*` / `office_ai_*`, `hospitality_*`, `flex_*` (мета-тулы) + разблокированный `aifina_*` при слоте `app:accounting` |

### 3.4. Все 21 контроллер, 8 Request-ов, 7 Route-файлов и 10 MCP-контрибьюторов из `modules/**/Infrastructure/`

> Стандартные REST и Wire операции переводятся на декларативные `*Action` / `*Query` с `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` в `Application/` (обработка через `OperationPipeline`), полностью упраздняя ручные контроллеры, `FormRequest`, файлы `routes/*.php` и классы `*McpToolContributor`. Потоковые и нестандартные протокольные эндпоинты переносятся в `Presentation/`.

#### A. Контроллеры в `Infrastructure/` (все 21 на `HEAD = 47ff495`)

| # | Было (`modules/**/Infrastructure/...`) | Целевое размещение в `plan-new` |
|---|---|---|
| 1 | `modules/crm/Crm/src/Infrastructure/Consumers/CrmConversationWireController.php` | `modules/crm/Sales/src/Application/` (`*Action`/`*Query` + `#[ExposeWire]`) *(или `Presentation/Wire/` при нестандартной обработке)* |
| 2 | `modules/crm/DynamicProcesses/src/Infrastructure/Persistence/Http/WorkflowCatalogController.php` | `modules/crm/Workflows/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 3 | `modules/crm/DynamicProcesses/src/Infrastructure/Persistence/Http/WorkflowExecutionController.php` | `modules/crm/Workflows/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 4 | `modules/crm/Tasks/src/Infrastructure/Persistence/Http/ParticipantController.php` | `modules/crm/Tasks/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 5 | `modules/crm/Tasks/src/Infrastructure/Persistence/Http/PlanningController.php` | `modules/crm/Tasks/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 6 | `modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskController.php` | `modules/crm/Tasks/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 7 | `modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskDependencyController.php` | `modules/crm/Tasks/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 8 | `modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskRecurrenceController.php` | `modules/crm/Tasks/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 9 | `modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskTemplateController.php` | `modules/crm/Tasks/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 10 | `modules/files/DocumentTemplates/src/Infrastructure/Persistence/Http/DocumentTemplatesController.php` | `modules/files/DocumentTemplates/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 11 | `modules/files/DocumentTemplates/src/Infrastructure/Persistence/Http/RenderSnapshotWireController.php` | `modules/files/DocumentTemplates/src/Application/{Actions,Queries}/` (`#[ExposeWire]`) |
| 12 | `modules/files/DocumentVault/src/Infrastructure/Http/VaultDownloadController.php` | `modules/files/DocumentVault/src/Presentation/Http/Controllers/StreamVaultFileController.php` *(Data-Plane stream)* |
| 13 | `modules/files/DocumentVault/src/Infrastructure/Http/VaultTusController.php` | `modules/files/DocumentVault/src/Presentation/Http/Controllers/HandleTusUploadController.php` *(Data-Plane TUS 1.0)* |
| 14 | `modules/files/DocumentVault/src/Infrastructure/Http/VaultUploadController.php` | `modules/files/DocumentVault/src/Presentation/Http/Controllers/UploadVaultFileController.php` *(Data-Plane upload)* |
| 15 | `modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/AnchoredCommentController.php` | `modules/files/Collab/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 16 | `modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/DocxExchangeController.php` | `modules/files/Collab/src/Presentation/Http/Controllers/ExchangeDocxController.php` *(или `Application/` для async job)* |
| 17 | `modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/RevisionPinController.php` | `modules/files/Collab/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 18 | `modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/SuggestionController.php` | `modules/files/Collab/src/Application/{Actions,Queries}/` (`#[ExposeRest]`) |
| 19 | `modules/files/OfficeCollab/src/Infrastructure/Vaulter/BumpPermissionVersionController.php` | `modules/files/Collab/src/Application/Actions/BumpPermissionVersionAction.php` (`#[ExposeWire]`) |
| 20 | `modules/files/OfficeCollab/src/Infrastructure/Vaulter/CollaborationTokenController.php` | `modules/files/Collab/src/Application/Actions/IssueCollaborationTokenAction.php` (`#[ExposeRest]`) |
| 21 | `modules/files/Spreadsheets/src/Infrastructure/Runtime/SheetController.php` | `modules/files/Spreadsheets/src/Application/{Actions,Queries}/` *(потоковый bridge в `Presentation/Http/Controllers/`)* |

#### Б. Request-классы (8 HTTP + 2 смежных), Роуты (7) и MCP-контрибьюторы (10) в `Infrastructure/`
- **8 HTTP Request:** `WorkflowRequest` (`Workflows`), `TaskRequest` (`Tasks`), `AnchoredCommentRequest`, `CommentStateRequest`, `DecideSuggestionRequest`, `ProposeSuggestionRequest`, `QueueDocxRequest`, `ReviewPageRequest` (`Collab`) → **упраздняются** (входная валидация переходит в `StrictJsonLexicalGuard` + `*Input` DTO), либо для Data-Plane переносятся в `Presentation/Http/Requests/`. *(Классы-хелперы `RequestToolSlot` в `McpHub` и `SheetRequestScope` в `Spreadsheets` остаются во внутренних слоях без суффикса HTTP Request).*
- **7 Route-файлов/классов:** `process-routes.php`, `tasks-advanced-routes.php`, `DocumentTemplateRoutes.php`, `FilesVaultRoutes.php`, `EditorProRoutes.php`, `RequireFilesReviewRoute.php`, `SheetRoutes.php` → стандартные удаляются (заменяются автогенерацией `OperationPipeline` / `ManifestCompiler`), Data-Plane (`FilesVaultRoutes`, `SheetRoutes`) переносятся в `Presentation/Http/Routes/`. *(Регистратор `WireRouteRegistrar`, `FlexCrmBillingRouteSupport`, `ModelTransportRouter`, `LeakproofSearchColumnRouter` остаются техническими компонентами шасси/домена с переименованием по слоям).*
- **10 MCP-контрибьюторов в `Infrastructure/` (и 2 в `Presentation/Mcp/`):** `VaulterOfficeMcpContributor`, `AuditMcpToolContributor`, `SaasBillingReadMcpContributor`, `AttendanceMcpContributor`, `CalendarMcpContributor`, `TenantCommerceMcpContributor`, `FeedMcpToolContributor`, `MessengerMcpToolContributor`, `NotificationsMcpToolContributor`, `ConstructionMcpContributor`, а также `CrmMcpToolContributor` и `FilesMcpToolContributor` → **полностью удаляются**; их заменяет компилятор `ManifestCompiler` / `ops-compile`, собирающий `contracts/<cell>/mcp-tools.json` непосредственно из `#[ExposeMcp]` на классах `*Action`/`*Query`.

### 3.5. Все 54 класса `*Problem` и `*Exception` (`packages/**` и `modules/**`)

Единый закон (`ADR-N04`): каждый модуль содержит **ровно 1** `final class <Module>Problem extends DomainProblem` в `src/Domain/Problems/` с закрытым конструктором и статическими фабриками. Локальные `Render*Problem`, HTTP-обёртки и разрозненные исключения модулей консолидируются.

| # | Было на `HEAD = 47ff495` | Стало в `plan-new` |
|---|---|---|
| 1 | `modules/central/AiMetering/src/Domain/MeteringProblem.php` | `FlexCrm\Modules\AiMetering\Domain\Problems\AiMeteringProblem extends DomainProblem` (`ai_metering.*`) |
| 2 | `modules/central/Entitlements/src/Contracts/EntitlementProblem.php` | `FlexCrm\Modules\Entitlements\Domain\Problems\EntitlementsProblem extends DomainProblem` (`entitlements.*`) |
| 3 | `modules/central/GlobalIdentity/src/Domain/IdentityProblem.php` | `FlexCrm\Modules\Identity\Domain\Problems\IdentityProblem extends DomainProblem` (`identity.*`) |
| 4 | `modules/central/Provisioning/src/Contracts/ProvisioningProblem.php` | `FlexCrm\Modules\Provisioning\Domain\Problems\ProvisioningProblem extends DomainProblem` (`provisioning.*`) |
| 5 | `modules/central/Provisioning/src/Domain/ActivatedDatabaseDropForbiddenException.php` | Фабрика `ProvisioningProblem::activatedDatabaseDropForbidden()` (`Conflict` / `Forbidden`) |
| 6 | `modules/central/SaasBilling/src/Domain/BillingAdmissionDeniedException.php` | `FlexCrm\Modules\Billing\Domain\Problems\BillingProblem::admissionDenied()` (`EntitlementDenied` / `Forbidden`) |
| 7 | `modules/crm/Access/src/Application/AuthorityInOpenTransactionException.php` | `FlexCrm\Modules\Access\Domain\Problems\AccessControlProblem::authorityInOpenTransaction()` (`InvariantViolation`) |
| 8 | `modules/crm/Calendar/src/Domain/CalendarProblem.php` | `FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblem extends DomainProblem` (`calendar.*`) |
| 9 | `modules/crm/Crm/src/Contracts/CrmProblem.php` | `FlexCrm\Modules\Sales\Domain\Problems\SalesProblem extends DomainProblem` (`sales.*`) |
| 10 | `modules/crm/DynamicProcesses/src/Domain/Runtime/WorkflowProblem.php` | `FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblem extends DomainProblem` (`workflows.*`) |
| 11 | `modules/crm/DynamicProcesses/src/Domain/SmartProcess/SmartProcessProblem.php` | `FlexCrm\Modules\SmartProcesses\Domain\Problems\SmartProcessesProblem extends DomainProblem` (`smart_process.*`) |
| 12 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgConcurrencyException.php` | Фабрика `OrganizationProblem::concurrencyConflict()` (`Conflict`) |
| 13 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgHierarchyCycleException.php` | Фабрика `OrganizationProblem::hierarchyCycle()` (`Validation`) |
| 14 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgNotFoundException.php` | Фабрика `OrganizationProblem::nodeNotFound()` (`NotFound`) |
| 15 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgStructureException.php` | `FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblem extends DomainProblem` (`org.*`) |
| 16 | `modules/crm/OrgStructure/src/Contracts/Exceptions/OrgValidationException.php` | Фабрика `OrganizationProblem::validationFailed()` (`Validation`) |
| 17 | `modules/crm/OrgStructure/src/Contracts/HttpProblemException.php` | **Удалить** (рендеринг перенесён в `ProblemProjector`) |
| 18 | `modules/crm/OrgStructure/src/Presentation/Http/Requests/OrgProblem.php` | **Удалить** (консолидирован в `OrganizationProblem`) |
| 19 | `modules/crm/TenantCommerce/src/Domain/TenantCommerceException.php` | `FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblem extends DomainProblem` (`commerce.*`) |
| 20 | `modules/crm/TenantCommerce/src/Infrastructure/CommercePersistenceProblem.php` | Фабрика `CommerceProblem::persistenceFailure()` (`Conflict` / `InvariantViolation`) |
| 21 | `modules/crm/VerticalHost/src/Domain/VerticalPurgeHoldException.php` | Фабрика `VerticalHostProblem::purgeHoldActive()` (`LegalHoldLocked`) |
| 22 | `modules/crm/VerticalHost/src/Presentation/Http/Resources/VerticalProblem.php` | `FlexCrm\Modules\VerticalHost\Domain\Problems\VerticalHostProblem extends DomainProblem` (`vertical_host.*`) |
| 23 | `modules/feed/src/Contracts/FeedProblem.php` | `FlexCrm\Modules\Feed\Domain\Problems\FeedProblem extends DomainProblem` (`feed.*`, единый порядок аргументов `DomainProblem`) |
| 24 | `modules/files/DocumentTemplates/src/Domain/Render/RenderProblem.php` | `FlexCrm\Modules\DocumentTemplates\Domain\Problems\DocumentTemplatesProblem extends DomainProblem` (`templates.*`) |
| 25 | `modules/files/DocumentVault/src/Infrastructure/Http/RenderVaultProblem.php` | **Удалить** (заменён глобальным `ProblemProjector`) |
| 26 | `modules/files/DocumentVault/src/Infrastructure/Vaulter/RenderLegalHoldMoveProblem.php` | **Удалить** (заменён `ProblemProjector` + `DocumentVaultProblem::legalHoldLocked()`) |
| 27 | `modules/files/DocumentVault/src/Presentation/Http/Controllers/FilesProblem.php` | `FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblem extends DomainProblem` (`files.*`) |
| 28 | `modules/files/DocumentVault/src/Presentation/Http/Routes/RenderFilesProblem.php` | **Удалить** (заменён глобальным `ProblemProjector`) |
| 29 | `modules/files/Spreadsheets/src/Domain/Shared/SpreadsheetProblem.php` | `FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblem extends DomainProblem` (`sheets.*`) |
| 30 | `modules/messenger/src/Application/Webhooks/WebhookProblem.php` | Фабрики `MessengerProblem::webhook*()` (`FlexCrm\Modules\Messenger\Domain\Problems\MessengerProblem`) |
| 31 | `modules/messenger/src/Domain/MessengerProblem.php` | `FlexCrm\Modules\Messenger\Domain\Problems\MessengerProblem extends DomainProblem` (`messenger.*`, исправлен порядок аргументов конструктора) |
| 32 | `modules/verticals/Construction/src/Presentation/Http/Resources/ConstructionProblem.php` | `FlexCrm\Verticals\Construction\Domain\Problems\ConstructionProblem extends DomainProblem` (`construction.*`, перенесён из `Presentation/` в `Domain/Problems/`) |
| 33–39 | `packages/kernel`: `CrossModuleTransactionException`, `DirectStateMutationException`, `TenantBindingMismatchException`, `TenantConnectionLostException`, `TenantContextSwitchException`, `UnsafeMigrationDownException`, `InvalidTransitionException` | Наследуют `DomainProblem` (категория `InvariantViolation` / `Conflict` для `InvalidTransitionException`) с проекцией через `ProblemProjector` и сохранением N−1 алиасов/имён шасси `S17` |
| 40–48 | `packages/outbox`: `OutOfOrderDeliveryException`, `WorkerLeaseLostException`, `RuntimePoisonedException`, `CustodyCasConflictException`, `CustodyDigestMismatchException`, `InvalidIntentTransitionException`, `OutboxEnvelopeMismatchException`, `OutboxIoInTransactionException`, `OutboxTransactionRequiredException` | Наследуют `DomainProblem` (соответственно `Conflict`, `PreconditionFailed`, `InvariantViolation`) с унифицированной проекцией в `ProblemProjector` и без продуктовых литералов (`S17`) |
| 49 | `packages/testing/src/UnsafeDatabaseTargetException.php` | Сохраняется в `FlexChassis\Testing\` (строго `require-dev` тестовый гард) |
| 50–54 | `packages/wire`: `WireInTransactionException`, `WireTransportException`, `DuplicateJsonKeyException`, `CommandInProgressException`, `PolicyEpochDriftException` | Наследуют `DomainProblem` (`InvariantViolation`, `ExternalUnavailable`, `Validation`, `Conflict`, `PreconditionFailed`) и проецируются в подписанный Wire 4xx/5xx ответ через `ProblemProjector` |

---

## 4. Безопасная 5-этапная стратегия атомарного переименования (Zero-Downtime)

Рефакторинг выполняется строго по паттерну **Expand → Alias → Migrate → Contract** без остановки продакшена и с сохранением 100% прохождения тестов на каждом шаге.

### Этап 1. Санитария, Baseline и запуск `tools/bin/naming-lint`
1. Развёртывание `tools/bin/naming-lint` со всеми 17 PCRE2-правилами (`NL-FS-001`..`NL-ERR-017`) и генерацией временного `architecture/naming-baseline.json`.
2. Удаление мёртвого кода и мусора:
   - удаление заброшенного `apps/comms/`, нетрекаемого `packages/kernel/vendor/`, ручного `packages/runtime/src/bootstrap.php`;
   - очистка `apps/feed` от зависимостей `Chatom`/`Messenger\*`;
   - перенос глобальных классов из `apps/files/bootstrap/providers.php` в `Spreadsheets\Presentation\Console\SyncSheetsTariffCommand`;
   - удаление дубля `PgOrgSettingsRepository`, слияние `Wakeup/`+`Wakeups/`, исправление PSR-4 у 2 классов `Vaulter` в `DocumentVault`.
3. Введение `packages/sdk` (`axiomasoft/flex-sdk`) и `CellBootstrap` / `ManifestCompiler` в `packages/runtime`.

### Этап 2. ФС-реструктуризация, Composer, Rector AST и Deptrac 3.0
1. Перемещение плоских модулей на 2-й уровень (`git mv modules/{messenger,notifications,feed,audit}` → `modules/messenger/{Messenger,Notifications}` и `modules/feed/{Feed,Audit}`), перенос `Erasure` обратно в `Messenger`.
2. Переименование модулей (`Crm → Sales`, `OrgStructure → Organization`, `TenantCommerce → Commerce`, `OfficeCollab → Collab`, `GlobalIdentity → Identity`, `SaasBilling → Billing`), сплит `DynamicProcesses → SmartProcesses + Workflows` и выделение `Settings`, `SavedViews`, `EntityDirectory`, `Projects`, `Boards`.
3. Автоматизированный рефакторинг PHP AST через **Rector**:
   - `RenameClassRector` для смены namespace модулей и 54 классов ошибок на `<Module>Problem extends DomainProblem`;
   - удаление суффиксов `*Port`/`*Interface` в модулях/вертикалях с обновлением всех `use` и DI-биндингов;
   - перенос 21 контроллера, 8 реквестов, 7 роутов и 10 MCP-контрибьюторов из `Infrastructure/` в `*Action`/`*Query` (`OperationPipeline`) или `Presentation/`;
   - `RenameStringRector` для замены литералов `app.*` GUC на `flexcrm.*`, `X-FlexCrm-*` на `FlexCrm-*`, старых префиксов прав и MCP-имён.
4. Перевод `apps/<cell>/composer.json` на строгие локальные `path`-репозитории, проверка:
   - `tools/bin/workspace lock:verify-consistent`
   - `tools/bin/workspace manifest:compile --verify-clean`
   - `deptrac analyse --config-file=tools/deptrac/layers.yaml --report-uncovered --fail-on-uncovered --no-cache`
   - `deptrac analyse --config-file=tools/deptrac/cells.yaml --no-cache`
   - `phpstan analyse` (L8/L9, 0-baseline + 12 неигнорируемых правил `flexcrm.arch.*`).

### Этап 3. PG 19 Transactional DDL + обновляемые `VIEW WITH (security_invoker = true)`
Перенос таблиц выполняется как **метаданная операция в `pg_class`** (сохраняет `relfilenode`/OID за `~2.6 мс` без переписывания данных на диске) в одной транзакции под коротким `lock_timeout`:

```sql
BEGIN;
SET LOCAL lock_timeout = '2s';
SET LOCAL statement_timeout = '10s';

CREATE SCHEMA IF NOT EXISTS sales AUTHORIZATION crm_core_owner;

ALTER TABLE crm.crm_deals SET SCHEMA sales;
ALTER TABLE sales.crm_deals RENAME TO deals;
ALTER INDEX sales.crm_deals_pkey RENAME TO deals_pkey;

-- Обновляемый N-1 VIEW с обязательным security_invoker = true (RLS вычисляется от вызывающей роли!)
-- и WITH CASCADED CHECK OPTION для сохранения инвариантов фильтрации при INSERT/UPDATE
CREATE VIEW crm.crm_deals WITH (security_invoker = true) AS
    SELECT id, company_id, department_path, pipeline_id, stage_id, title,
           amount_minor, amount_currency, created_at, updated_at, closed_at
    FROM sales.deals
    WITH CASCADED CHECK OPTION;

-- При наличии column defaults перенести:
-- ALTER VIEW crm.crm_deals ALTER COLUMN id SET DEFAULT uuidv7();

GRANT SELECT, INSERT, UPDATE, DELETE ON crm.crm_deals TO crm_core_runtime, crm_core_worker;
GRANT SELECT, INSERT, UPDATE, DELETE ON sales.deals TO crm_core_runtime, crm_core_worker;
COMMIT;
```

**Обязательные правила Этапа 3:**
1. Запрещено `SELECT *` внутри `CREATE VIEW` — только явный список колонок.
2. `security_invoker = true` (PG 15+, стандарт PG 19) **обязателен**: гарантирует исполнение `FORCE ROW LEVEL SECURITY` на базовой таблице `sales.deals` от имени `crm_core_runtime`/`crm_core_worker`, а не владельца `crm_core_owner`.
3. Все новые/обновлённые политики на целевой таблице создаются исключительно через `RlsPolicyBuilder` (4 раздельные команды + `InitPlan` `(SELECT current_setting('flexcrm....', true))`).
4. Старые SQL-функции (`appendevt`, `ackdelivery`, `releasedelivery`, `faildelivery`) временно оставляются тонкими SQL-обёртками, делегирующими в `*_v1`.

### Этап 4. Окно совместимости N−1 контрактов (Rolling Deploy)
На время каскадного выката всех 6 клеток и клиентов поддерживается прозрачная совместимость с версией N−1:
1. **Wire HTTP RPC:**
   - `WireHeaderConfig` принимает `FlexCrm-* ?? X-FlexCrm-*`, подписывая ответ тем форматом, который ожидает вызывающий;
   - `#[AcceptPreviousContractHash(...)]` допускает ровно 1 предыдущий хеш контракта `N−1`;
   - старые пути (`/internal/v1/crm/crm/...` и др.) проксируются на канонические с инкрементом счётчика Prometheus `flexcrm_legacy_wire_calls_total{route,caller_cell}`.
2. **REST OpenAPI 3.1:** старые маршруты сохраняются с `deprecated: true` и заголовком `Sunset` (`x-sunset`), контролируются в CI утилитой `oasdiff breaking --fail-on ERR`.
3. **MCP Hub (`apps/ai`):** `tools/list` отдаёт **исключительно** канонические underscore-имена (`sales_move_deal_stage`); `tools/call` временно транслирует старые N−1 алиасы через `LegacyToolAliasMap` с метрикой `flexcrm_legacy_mcp_calls_total`.
4. **Права, тарифы и события:** `LegacyKeyAliasMap` транслирует `wsp.* → org.*`, `tsk.* → tasks.*`, `vaulter.collab → collab.core.enabled`, `AiFinaExportPort` (N−1).

### Этап 5. Contract (Окончательное запечатывание)
Критерий допуска: **`flexcrm_legacy_*_total == 0` непрерывно в течение 14 суток** в production и 100% зелёный 12-шаговый `tools/bin/gate` (включая все `354+` `*Test.php` без единого `skipped`/`incomplete`):
1. Транзакционное удаление N−1 представлений (`DROP VIEW IF EXISTS crm.crm_deals`, и др.) и тонких SQL-обёрток `appendevt`/`ackdelivery` под `SET LOCAL lock_timeout = '2s'`.
2. Удаление fallback-чтения `X-FlexCrm-*`, `LegacyKeyAliasMap`, `LegacyToolAliasMap`, deprecated REST-маршрутов и `architecture/naming-baseline.json`.
3. Переключение CI-гейта в жёсткий режим `tools/bin/naming-lint --strict` и фиксация канонического дайджеста `architecture/manifests/*.json` и `contracts/*/mcp-tools.json`.
