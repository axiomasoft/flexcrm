# 00. Синтез брифа, аудита `HEAD = 47ff495` и 20 инженерных исследований (`plan-new/`)

> **Статус документа:** Каноническая входная точка нового плана модернизации и развития **FlexCRM (`plan-new/`)**.
> **Базовый срез репозитория:** `HEAD = 47ff495` (включая аудит `276c957` из `audit/ench/` + разбор дельты из 22 коммитов `276c957..47ff495` + прямая верификация всех 18 локальных репозиториев `.private-vendor/*`).
> **Кооперация моделей при проектировании:** **Gemini 4 Carbon (High)** (координация и синтез) · **Hydrogen** (механическая инвентаризация кодовой базы и подготовка карт `old -> new`) · **Claude Opus 5.5 (High)** (глубокая проработка шасси, развязки клеток и эталонных PHP 8.6 контрактов Core SDK) · **Gemini 4 Neon (High/XHigh)** (PG 19 миграции, InitPlan RLS, конкурентность, тарифная математика) · **Codex GPT-6.2 Astra (High)** (кросс-провайдерный архитектурный консилиум и адверсариальная верификация).

---

## 1. Стратегическое видение продукта и требования владельца (`brief.txt` + `audit/ench/brief.txt`)

1. **Масштаб системы («Цифровой офис» класса Bitrix24 / amoCRM нового поколения, AI-native / MCP-first):**
   - Система изначально закладывается под гигантский масштаб функциональности: горизонтальное ядро CRM и Цифрового офиса (оргструктура холдингов, мульти-компании, продажи, воронки, универсальные задачи и проекты, доски Kanban/Scrum/Gantt, корпоративный диск и онлайн-офис документов/таблиц `Vaulter*`, корпоративный мессенджер `Chatom`, лента и живые события `SocKit`, календарь, учёт рабочего времени ТК РФ, B2B-коммерция `Commerz`, конструкторы пользовательских полей/карточек/смарт-процессов, стадийные роботы/триггеры и DAG-согласования) + десятки подключаемых отраслевых решений (Строительство, Отели/PMS, Бухгалтерия, Клиники, Логистика и др.).
   - Фокус текущего этапа — **100% надёжный Backend, БД, Core SDK и API (REST OpenAPI 3.1 + межклеточный Wire RPC + 100% исполнимый MCP + Realtime WebSockets)** без фронтенда, но с полными серверными метаданными UI (`CardLayout`, `SavedViews`, JSON Schema настроек, `AppPlacements`), чтобы будущий единый фронтенд рендерил любые модули, вертикали и внешние сервисы без хардкода.

2. **Права доступа и гибкая настройка компаний — ключевое конкурентное преимущество:**
   - То, что хуже всего реализовано в Bitrix24 и amoCRM, во FlexCRM является **главной архитектурной фишкой**:
     - Двухуровневая мультитенантность: физически выделенная БД PostgreSQL 19 `acc_<hex>` на каждый клиентский аккаунт (L1) + дерево компаний/юрлиц и подразделений `ltree` внутри аккаунта (L2), при этом один глобальный пользователь (например, приходящий бухгалтер или руководитель группы) бесшовно состоит в нескольких аккаунтах (`H1–H4`).
     - Сочетание системных шаблонов ролей и **полноценных пользовательских динамических ролей**, которые администратор компании создаёт сам, наделяет гранулярными правами из плагинного каталога модулей (`PermissionCatalogContributor`), привязывает к конкретным узлам оргструктуры (компании, филиалу, отделу) или конкретным ресурсам (проекту, воронке, папке/диску) и назначает сотрудникам.
     - Модель **единственной активной роли в сессии (`ActiveRole`, `|active_roles| = 1`)** с мгновенным переключением контекста («сейчас работаю как Бухгалтер», «сейчас как Администратор») без смешения полномочий, плюс 4-контурный Field-Level Security (FLS) и принудительный PostgreSQL 19 `ENABLE + FORCE ROW LEVEL SECURITY` с `InitPlan`.

3. **Прагматичная стратегия Core SDK и расширяемости (Internal-First сейчас, External-Ready на вырост):**
   - В ближайшем горизонте все базовые модули и отраслевые решения разрабатываются **внутри команды (1st-party)** — поэтому Core SDK обязан быть максимально чистым, быстрым (OPcache AOT-компиляция `~0.37 мс`, ноль лишней сериализации внутри одной клетки) и лишённым бюрократии публичного стора на старте.
   - Одновременно границы контрактов (`ModuleManifest`, `OperationDefinition`, `EntityTypeRegistry`, `AppPlacements`, OAuth 2.1 + `Proxyma` webhooks + федеративный MCP) закладываются так, чтобы **без переделки ядра**:
     1. Подключать собственные крупные продукты на **отдельных базах данных** — прежде всего аналог 1С / учётную и биллинговую систему **`iFina` (`AiFina`)**, `FlexCMS` и другие внутренние сервисы — **под единой оболочкой CRM** (пользователь видит единый интерфейс, единый вход, единые карточки/вкладки, сквозные связи сущностей `aifina.*` и общие бизнес-процессы).
     2. В будущем при желании открыть безопасный out-of-process контур (`Tier 3 ExternalApp`) для внешних интеграторов и партнёрского маркетплейса.

4. **Модульная тарификация и пер-пользовательский калькулятор (модель amoCRM + Per-App Seats):**
   - Отказ от жёстких 3 тиров: базовый план определяет общий пул сотрудников аккаунта (например, **100 базовых мест**), а поверх него независимыми пулами докупаются персональные места на отраслевые и специализированные приложения (**10 мест «Строительство»**, **2 места «Бухгалтерия / iFina»**, **15 мест «Отель»**), пакеты ресурсов (`addon:storage`, `addon:extra_company`) и пулы AI-токенов (`ControLLM`).
   - Точный калькулятор цены `TariffPriceCalculator` на `brick/math` (`0` `float`, co-terming к единой дате расчётного цикла, посекундная прорация, НДС 22% методом наибольших остатков Гамильтона, 15-минутная фиксация котировки) + runtime-проверка персональной лицензии `AppSeat` без лазеек для `company_owner` и без удаления данных при даунгрейде (14 дней `grace_over_quota` → excess-only read-only).

5. **Механическая исполнимость плана для дешёвых моделей (`0%` пространства для импровизации):**
   - План в `plan-new/` проектируется так, чтобы исполнитель вообще не принимал архитектурных решений: в `specs/` и `examples/` зафиксированы **точные пути папок, точные имена классов и интерфейсов, полные сигнатуры методов и конструкторов, точные таблицы/колонки/индексы/RLS-политики PG 19, полная таблица переименований `old -> new` и готовые эталонные файлы кода**, а каждая карточка в `phases/` содержит закрытый `§2 Locked Write Set` (список удаляемых, перемещаемых, изменяемых и создаваемых файлов с точностью до пути) и быстрый `< 2s` локальный гейт верификации.

---

## 2. Критические находки ревизии `HEAD = 47ff495` (сверх базового аудита `276c957`)

1. **Дельта `276c957..47ff495` (22 коммита `P7.1b..P9.7`, преимущественно `fast mode`):**
   - На диске уже присутствуют все 20 модулей из `modules.json` + вертикаль `modules/verticals/Construction` (52 файла) и первичный шов `AiFina` (`contracts/central/aifina-accounting-fact.v1.schema.json`, `contracts/central/aifina-asyncapi.yaml`, миграция `2026_01_01_000023_create_control_plane_aifina_cursors_and_reconciliation_tables.php`).
   - Однако проверка `HEAD = 47ff495` (см. [`artifacts/02-head-47ff495-mechanical-codebase-map.md`](artifacts/02-head-47ff495-mechanical-codebase-map.md) и [`artifacts/03-head-47ff495-migrations-and-composers.md`](artifacts/03-head-47ff495-migrations-and-composers.md)) выявила, что поздние модули усугубили старые болезни ядра:
     - В `apps/ai/database/migrations/` добавлены 6 миграций **без `MigrationDownGuard` и без `SET LOCAL ROLE`** (`2026_07_03_*`, `2026_07_05_*`, `2026_07_06_*`, `2026_12_01_000001`), причём таблица `ai.ai_catalog_mounts` создаётся **дважды** в разных миграциях (`2026_07_06_000002` и `2026_12_01_000001`)!
     - В `apps/crm/database/migrations/` уже **10 миграций используют дефектный `FOR ALL` RLS**, а дублирующиеся таймстампы размножились (`000003` ×2, `000004` ×2, `000009` ×2).
     - В `apps/central/bootstrap/providers.php`, `apps/crm/bootstrap/providers.php` и `apps/files/bootstrap/providers.php` размножились ручные `spl_autoload_register` и анонимные/глобальные классы прямо внутри bootstrap-файлов.
     - Во всех `apps/feed` и `apps/messenger` сохраняется перекрёстный импорт PSR-4 (`Audit\*\Webhooks` внутри `modules/messenger`, `Messenger\*\Erasure` внутри `modules/feed`) и загрузка `Chatom*` внутри `apps/feed`.
2. **Прямая верификация 18 пакетов `.private-vendor/*` ([`artifacts/01-live-private-vendor-spi-catalog.md`](artifacts/01-live-private-vendor-spi-catalog.md)):**
   - Подтверждены 100% реальные пакеты, провайдеры, атрибуты и 800+ публичных PHP-интерфейсов всех 18 локальных репозиториев (`AzGuard\*`, `Packman\*`, `Tariffler\*`, `Billium\*`, `Commerz\*`, `ControLLM\*`, `Tenant\*`, `Vaulter\*`, `Chatom\*`, `SocKit\*`, `KnowKit\*`, `AgenToolsPlatform\*`, `Proxyma\*`). Ни один интерфейс в `plan-new/` не опирается на догадки внешнего Deep Research.
3. **Восполнение исследований #11 и #12:**
   - Так как в `audit/ench/research/outputs/` файлы `11_*.md` и `12_*.md` оказались дубликатами `17` и `14`, глубокая инженерная проработка тем **#11** (завершение сплита `messenger`/`feed` и топология клеток) и **#12** (пофайловые патчи 19 P0/P1 багов шасси `packages/*` и очистка S17) выполнена напрямую по исходному коду `HEAD = 47ff495` моделями **Claude Opus 5.5 High** и **Gemini 4 Carbon High** (см. `artifacts/10-*` и `artifacts/11-*`).

---

## 3. Карта поглощённых исследований и артефактов ревизии (`plan-new/artifacts/`)

| Артефакт в `plan-new/artifacts/` | Покрытые источники | Содержание (Zero-Noise срез) |
|---|---|---|
| [`01-live-private-vendor-spi-catalog.md`](artifacts/01-live-private-vendor-spi-catalog.md) | 18 репо `.private-vendor/*` | Точные Composer-пакеты, PSR-4, ServiceProviders, атрибуты, все реальные PHP-интерфейсы и vendor-миграции |
| [`02-head-47ff495-mechanical-codebase-map.md`](artifacts/02-head-47ff495-mechanical-codebase-map.md) | `HEAD = 47ff495` (`modules/*`, `packages/*`, `contracts/*`) | Пофайловый реестр всех контроллеров в `Infrastructure/`, всех `*Problem`/`*Exception`, всех интерфейсов `*Port`/`*Interface`, всех MCP-файлов и шва `AiFina` |
| [`03-head-47ff495-migrations-and-composers.md`](artifacts/03-head-47ff495-migrations-and-composers.md) | 64 миграции + 29 `composer.json` + 6 `providers.php` | Точная матрица `$connection`, `MigrationDownGuard`, `SET LOCAL ROLE`, `FOR ALL` RLS багов и ручных автозагрузчиков |
| [`04-synthesis-core-sdk-naming-ops.md`](artifacts/04-synthesis-core-sdk-naming-ops.md) | Deep Research `#01`, `#02`, `#03` | Кольцо 0 шасси vs `packages/sdk`, `ModuleManifest`, канонический стандарт нейминга, единый `OperationDefinition` (REST + Wire + MCP) и 14 коллизий `#1–#3` |
| [`05-synthesis-entity-messenger-access-settings.md`](artifacts/05-synthesis-entity-messenger-access-settings.md) | Deep Research `#05`, `#06`, `#07`, `#08` | `EntityTypeRegistry`, `EntityAuthority` Wire RPC, 4-фазный автомат подписок Мессенджера, 7-контурный Access SDK + динамические роли + FLS, 6-уровневый `CoreSettings` и 10 коллизий `#5–#8` |
| [`06-synthesis-tariffs-verticals-marketplace-automation.md`](artifacts/06-synthesis-tariffs-verticals-marketplace-automation.md) | Deep Research `#09`, `#10`, `#20` + `brief.txt` | Двухплоскостные тарифы (`base:plan` + `app:*` per-seat), `EntitlementSnapshot` v2, `TariffPriceCalculator`, `VerticalHost` SDK, стадийные Роботы/Триггеры, `AppPlacements` и федерация с `iFina`/`AiFina` |
| [`07-synthesis-crm-workspaces-boards-files.md`](artifacts/07-synthesis-crm-workspaces-boards-files.md) | Deep Research `#14`, `#15`, `#19` | Декомпозиция `crm` (`Sales`, `Tasks`, `Workflows`, `SmartProcesses`, `ProjectSpaces`, `BoardEngine`, `ConstructorSDK`) и полировка `files` (13+ Wire-методов, Control/Data-Plane, 152-ФЗ vs 402-ФЗ) |
| [`08-synthesis-ai-mcp-axioma-packages.md`](artifacts/08-synthesis-ai-mcp-axioma-packages.md) | Deep Research `#04`, `#18` | Производственная AI-клетка (`McpHub`, Progressive Discovery, 2-фазный HITL, Taint Lattice, 152-ФЗ PII, `KnowKit` `halfvec(1024)`, `OfficeAiBridge`) и 7 слотов `Packman` AOT |
| [`09-synthesis-migrations-ci-prod-runtime.md`](artifacts/09-synthesis-migrations-ci-prod-runtime.md) | Deep Research `#13`, `#16`, `#17` | DAG `tenant-migrations.json`, `FlexTenantMigration` + `RlsPolicyBuilder`, 100% запуск 300+ тестов в `gate`, PHPStan L8/9 + 9 AST-коллекторов, `pm.max_requests=950..1050`, 6 `*-scheduler`, PgBouncer 1.26 |
| `10-deep-research-11-cell-topology.md` | Промпт `#11` + живой код `messenger`/`feed` | Полная развязка `messenger` и `feed` (14 точек рассинхрона, роли, схемы, контракты, удаление `apps/comms` и `Chatom` из `feed`) |
| `11-deep-research-12-chassis-hardening.md` | Промпт `#12` + живой код `packages/*` | Пофайловые патчи всех 19 P0/P1 багов надёжности `packages/{kernel,runtime,wire,outbox,testing}` и ликвидация всех 7 утечек S17 |
| `12-codex-astra-architectural-council.md` | Консилиум Codex GPT-6.2 Astra | Независимая кросс-провайдерная сверка и разрешение архитектурных развилок + правила анти-дрейфа для дешёвых моделей |

---

## 4. Структура целевого плана `plan-new/` (максимальная детализация)

Для исключения любой двусмысленности `plan-new/` строится в 6 взаимосвязанных эшелонов:

1. **Корневые сводные спецификации (`plan-new/00..06` + `README.md` + `DECISIONS.md`)** — полная сквозная картина, покрывающая все 6 целевых документов из `audit/ench/NEXT_SESSION_PROMPT.md` + дополнительный бриф `audit/ench/brief.txt`:
   - `00-BRIEF-AND-RESEARCH-SYNTHESIS.md` *(этот файл)*
   - `01-TARGET-ARCHITECTURE-AND-CORE-SDK.md` — эталонное ядро, Кольцо 0 (`FlexChassis\*`) + Кольцо 1 (`packages/sdk` `FlexCrm\Sdk\*`), `ModuleManifest`, `OperationDefinition`, `EntityTypeRegistry`, `PermissionCatalogContributor`, `ModuleSettingsContributor`, `VerticalModuleContract`, `FederatedAppContract` (`iFina`/`AiFina`), `DomainProblem`, финальная топология клеток и пакетов.
   - `02-NAMING-AND-CLEAN-CODE-STANDARD.md` — канонический словарь нейминга, шаблон папок каждого модуля, жёсткие правила чистого кода и сводная карта переименований `old -> new`.
   - `03-MCP-AND-AI-COMPLETE-CATALOG.md` — единый stateless MCP-контракт, `McpHub`, Progressive Discovery, 5D-сужение прав, 2-фазный HITL, Taint Lattice, 152-ФЗ PII Gateway, `KnowKit` RAG и 100% сводный каталог всех исполнимых MCP-инструментов с привязкой 1-к-1 к классам операций.
   - `04-MODULAR-TARIFFS-ACCESS-SEATS-AND-VERTICALS.md` — плагинная ролевая система (пользовательские роли, орг-дерево, ресурсные привязки, `ActiveRole`, 4-contour FLS) + двухплоскостная модульная тарификация (базовые места + per-user лицензии приложений + `TariffPriceCalculator` + `EntitlementSnapshot` v2) + `VerticalHost` + интеграционная оболочка `iFina` (`AiFina`).
   - `05-RELIABILITY-MIGRATIONS-CI-AND-PROD-RUNTIME.md` — закрытие всех 19 багов шасси, сплита `messenger`/`feed`, 9 Wire-дыр `files`, единый DAG tenant-миграций + PG 19 InitPlan RLS, 100% покрытие тестов в `gate`, PHPStan L8+, ремонт 9 AST-коллекторов и production runtime (`pm.max_requests`, `*-scheduler`, PgBouncer, Docker slim/heavy).
   - `06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md` — граф фаз `Phase 00..11` (57 механических задач `E0.1..E11.4`), стратегия бесполомкового пошагового рефакторинга монорепозитория на `HEAD = 47ff495`, матрица верификации и точка входа.
   - `DECISIONS.md` + `decisions/01..08-*.md` — верховная конституция замороженных архитектурных решений (`ADR-N01..ADR-N37`) и матрица закрытия всех межочётных конфликтов (`CF-01..CF-22`).

2. **Доменные проектные книги (`plan-new/domains/01..08-*.md`)** — детальное устройство каждого бизнес- и платформенного контура (включая `ProjectSpaces`, `BoardEngine`, `ConstructorSDK`, `Automation Robots`, `Sales`, `Files/Vaulter`, `Messenger/Feed/Audit`, `AI`, `Construction/Hospitality`, `iFina/AiFina`).

3. **Исчерпывающие механические спецификации (`plan-new/specs/S01..S06-*.md`)** — справочники без единого белого пятна для исполнителей:
   - `specs/S01-CORE-SDK-PHP-CONTRACTS.md` — точные PHP 8.6 интерфейсы, атрибуты, базовые DTO и пайплайны всех 8 подсистем Core SDK (`packages/sdk` + `packages/runtime`).
   - `specs/S02-NAMING-AND-MECHANICAL-RENAME-MAP.md` — полный пофайловый и поклассовый реестр переименований и переносов (`old path/FQCN/table/route/key -> new path/FQCN/table/route/key`).
   - `specs/S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md` — полный PostgreSQL 19 DDL всех схем, таблиц, индексов, триггеров, функций, 33 ролей кластера и 4-командных `InitPlan` RLS-политик.
   - `specs/S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md` — полные таблицы всех REST-маршрутов, межклеточных Wire-операций, Outbox-событий и 100% реестр MCP-инструментов (`OperationClass -> REST + Wire + MCP`).
   - `specs/S05-ACCESS-FLS-TARIFF-CATALOG-AND-CALCULATOR.md` — полный каталог системных и модульных capabilities, FLS-матрица, тарифный каталог `tariff-catalog.v2.json` и формулы калькулятора `TariffPriceCalculator`.
   - `specs/S06-RUNTIME-CI-AST-COLLECTORS-AND-DOCKER.md` — спецификации `FlexTenantMigration`, 9 AST-коллекторов, правил PHPStan L8/Deptrac/naming-lint, `Dockerfile` и `compose.prod.yaml`.

4. **Эталонные компилируемые примеры кода (`plan-new/examples/`, проверенные `php8.4 -l` и JSON Schema):**
   - `examples/sdk/` — эталонные файлы `packages/sdk` (`ModuleManifest.php`, `DomainProblem.php`, `ProblemCategory.php`, `FieldViolation.php`, `VerticalModuleContract.php`, `FederatedModuleContract.php`, `Attributes/OperationAttributes.php`, `Operations/OperationContext.php`, `Entity/EntityContracts.php`, `Access/AccessContracts.php`, `Settings/SettingsContracts.php`, `Placements/PlacementContracts.php`, `composer.json`).
   - `examples/modules/` — эталонный вертикальный срез доменного модуля (`MoveDealStageAction.php` с атрибутами REST+Wire+MCP, `MoveDealStageDtos.php`, `SalesModuleManifest.php`, `DealRepository.php`, `SalesProblems.php` — образец «скопируй структуру 1-в-1»).
   - `examples/verticals/` и `examples/aifina/` — эталон `ConstructionModuleManifest.php` + `construction.app-manifest.v2.json` и эталон федеративного адаптера `iFina`/`AiFina` (`AiFinaFederatedManifest.php`, `aifina.app-manifest.v2.json`).
   - `examples/migrations/`, `examples/manifests/`, `examples/contracts/`, `examples/config/` — эталонные `FlexTenantMigration.php`, `RlsPolicyBuilder.php`, миграции `sales_deals` и `acc_app_seat_assignments`, `tenant-migrations.json`, `tariff-catalog.v2.json`, JSON Schema v2 (`entitlement-snapshot`, `mcp-tool-descriptor`, `app-manifest`, `problem-details`, `wire-envelope`) и `layers.yaml`.

5. **Исполняемые фазы и механические карточки задач (`plan-new/phases/phase-00..11/EX.Y-*.md`)** — атомарные задачи с закрытым списком файлов `DELETE / MOVE / EDIT / CREATE`, точными сигнатурами классов, анти-блокерным чеклистом и быстрыми локальными гейтами.

6. **Оркестратор роя и реестр закрытия аудита (`plan-new/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md` + `plan-new/AUDIT-CLOSURE-LEDGER.md`)** — таблица маршрутизации всех задач по моделям (дешёвые/быстрые модели на механике + кросс-провайдерное ревью `Astra`/`Neon`/`Opus 5.5`, настроенные таймауты по урокам ретроспективы) и построчное доказательство закрытия 100% пунктов аудита и брифа.
