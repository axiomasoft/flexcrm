# План комплексной модернизации и эталонной платформы FlexCRM (`plan-new/`)

> **Статус программы:** **ГОТОВО К МЕХАНИЧЕСКОМУ АВТОНОМНОМУ ИСПОЛНЕНИЮ (`20 / 20` исследований поглощено · `18 / 18` пакетов `.private-vendor/*` верифицировано по исходникам · `0` неразрешённых конфликтов · `57` механических карточек `E0.1..E11.4`).**
> **Базовый срез репозитория:** `HEAD = 47ff495` (`main`, включая разбор технического аудита `audit/ench/` на `276c957` + ревизию всех 22 коммитов дельты `276c957..47ff495`).
> **Архитектурный консилиум:** **Gemini 4 Carbon (High)** · **Claude Opus 5.5 (High)** · **Gemini 4 Neon (High/XHigh)** · **Codex GPT-6.2 Astra (High)** · **Gemini 4 Hydrogen**.

---

## 1. Главная суть целевой архитектуры

1. **Трёхкольцевое эталонное ядро + пакеты Axioma (Open-Core Ready):**
   - **Кольцо 0 (`packages/{kernel,wire,outbox,runtime,testing}`, `FlexChassis\*`):** 100% доменно-нейтральное инфраструктурное шасси (`S17`: `0` продуктовых литералов — префиксы инжектируются через `ChassisBrandConfig`) с полным устранением всех **19 P0/P1 багов надёжности** (подписанные `request_rejection` 4xx ответы Wire, привязка `StateMachineSqlGuard` к сущности и таблице, 1-RTT CTE транзакции с сохранением `poisoned` в `WeakMap`, ремонт `ContextRequestBoundaryMiddleware` и лиз Outbox, запечатанный `FlexTenantMigration` + `RlsPolicyBuilder`).
   - **Кольцо 0.5 (`.private-vendor/*`, собственные пакеты `axiomasoft/*`):** все 18 пакетов экосистемы (`azguard`, `tariffler`, `billium`, `commerz`, `controllm`, `vaulter*`, `chatom`, `sockit`, `notific`, `knowkit`, `agentools`, `packman`, `proxyma`, `tenant`) развиваются upstream строго в философии **Open-Core Ready** — компактное мощное самодостаточное ядро + расширяемые SPI-точки без импортов `FlexCrm\*` и без костылей в прикладных модулях.
   - **Кольцо 1 (`packages/sdk`, `axiomasoft/flex-sdk`, `FlexCrm\Sdk\*`):** чистый **без-I/O** продуктовый Core SDK (`ModuleManifest`, `VerticalModuleContract`, `FederatedModuleContract`, атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[RequiresEntitlement]`, `#[RequiresPermission]`, универсальный `EntityRef` / `EntityTypeRegistry`, `PermissionCatalogContributor`, `ModuleSettingsContributor`, `AppPlacementDescriptor`), компилируемый в OPcache (`~0.37 мс`) через `ManifestCompiler` и исполняемый через единый 3-фазный `OperationPipeline` (`Tx0 -> Tx1 -> Tx0-post`).
   - **Нативный Composer без костылей:** 100% подключение через `path`-репозитории (`flexcrm/app-<cell>`, `flexcrm/mod-<slug>`), полное удаление ручных `spl_autoload_register` в `bootstrap/providers.php` и нетрекаемого `packages/kernel/vendor/`.

2. **6 чистых макро-клеток и двухуровневые модули с каноническим неймингом:**
   - Клетки: `central`, `crm`, `files`, `messenger`, `feed`, `ai` (полностью завершён сплит `messenger` и `feed`: 33 фиксированные роли PG 19, раздельные схемы, секреты, очереди, Docker-образы и контракты; `apps/comms` и `Chatom` в `feed` удалены).
   - Единая раскладка `modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}` и чистые симметричные имена (**`AccessControl -> Access`**, `Crm -> Sales`, `OrgStructure -> Organization`, `DynamicProcesses -> SmartProcesses + Workflows`, `TenantCommerce -> Commerce`, `OfficeCollab -> Collab`, `GlobalIdentity -> Identity`, `SaasBilling -> Billing`), плюс выделенное платформенное кольцо Ядра (`Settings`, `EntityDirectory`, `SavedViews`, `Projects`, `Boards`, `SmartProcesses`, `VerticalHost`) и стадийный движок роботов `Automation`.

3. **Ключевая продуктовая фишка — гибкие права доступа `Access` и настройка компаний (сильнее amoCRM и Bitrix24):**
   - 7-контурная формула доступа в модуле `modules/crm/Access` поверх реальных SPI `AzGuard\*` и PG 19 `ENABLE + FORCE RLS` с `InitPlan`: плагинный каталог прав каждого модуля (`PermissionCatalogContributor`), **пользовательские динамические роли**, назначаемые на конкретные компании/юрлица и поддеревья отделов (`ltree`), проекты, воронки и папки документов, мгновенное переключение единственной активной роли в сессии (`|active_roles| = 1`, ключ `(account_id, session_id)`) и 4-контурный Field-Level Security (включая анти-оракул фильтрации/сортировки/поиска).

4. **Модульные тарифы с пер-пользовательскими лицензиями приложений и калькулятором:**
   - Базовый пул сотрудников (`plan:base`, например **100 базовых мест**) + независимые пулы персональных лицензий на приложения (**10 мест «Строительство» `app:construction`**, **15 мест «Отели» `app:hospitality`**, зарезервированный слот **`app:accounting` под будущую `iFina`**) + аддоны и пулы кредитов.
   - Компактный Ed25519 `EntitlementSnapshot v2` (`< 16 KiB`) + единственная tenant-таблица назначений `access.acc_app_seat_assignments` с криптографическим `custody_proof` (`pool_epoch`), атомарной пересадкой `transferAppSeat` при заполнении `10/10`, 14-дневным `grace_over_quota` (`read_only_excess` только для избыточных мест без блокировки активных!) и точным калькулятором `TariffPriceCalculator` на `brick/math` (`0` `float`, co-terming, посекундная прорация, построчный НДС по Гамильтону) в связке `Tariffler + Commerz + Billium + ControLLM`.

5. **Внутренние отраслевые вертикали сейчас + готовое посадочное место (Seam) под отдельно разрабатываемую `iFina` (`aifina`) + готовность к внешнему Маркетплейсу:**
   - Единый `app-manifest.v2.schema.json` объединяет декларативные `blueprint_pack` (0 PHP / 0 DDL), 1st-party нативные вертикали `modules/verticals/{Construction,Hospitality}` (схемы `vert_*` в Golden Template, `0` runtime DDL) и внешние сервисы на собственных БД.
   - **Сама система `iFina` (`aifina`) разрабатывается отдельно и в текущий цикл реализации не входит:** в `Phase 00..11` под неё закладывается 100% готовый универсальный шов (`FederatedModuleContract`, бесшовные `AppPlacements` `federated_shell_mfe` под общий `@flexcrm/ui-kit` без чужеродного iframe, делегированный SSO, резерв слота `app:accounting` `reserved_seam`, сохранение N−1 `AiFinaExportPort` в `Billing` и `FederatedMcpNamespaceMount` в `McpHub`, верифицируемый на mock-фикстуре), чтобы после готовности `iFina` подключить её без переделки ядра CRM.

6. **100% исполнимый MCP (262 внутрирепозиторных инструмента) и промышленная AI-клетка:**
   - Каждый из **262** внутрирепозиторных MCP-инструментов (`^(?!mcp__)[a-z][a-z0-9_]{2,63}$`, `<= 64` симв. без точек) автоматически компилируется из атрибута `#[ExposeMcp]` реального класса `*Action`/`*Query` (`0` мёртвых JSON-стабов!), обслуживается через stateless `McpHub` (`knowkit/mcp-bridge`) с Progressive Discovery (`-78%` контекста), 5-мерным сужением прав, единым 2-фазным HITL `ConfirmationGate`, защитой `Taint Lattice`, 152-ФЗ шлюзом ПДн `ai.ai_pii_map` и live-ACL RAG `KnowKit` (`halfvec(1024)`).

---

## 2. Навигация по эшелонам `plan-new/`

### Эшелон 1 — Корневые сводные книги и Конституция решений (`plan-new/` root)
| Документ | Назначение |
|---|---|
| [`00-BRIEF-AND-RESEARCH-SYNTHESIS.md`](00-BRIEF-AND-RESEARCH-SYNTHESIS.md) | Формализация брифа владельца, находок ревизии `HEAD = 47ff495` и карты 20 исследований |
| [`DECISIONS.md`](DECISIONS.md) | **Верховная архитектурная конституция:** каноны системы, реестр `ADR-N01..ADR-N37` и закрытие всех 22 межочётных коллизий (`CF-01..CF-22`) |
| [`01-TARGET-ARCHITECTURE-AND-CORE-SDK.md`](01-TARGET-ARCHITECTURE-AND-CORE-SDK.md) | Двухкольцевое ядро (`FlexChassis` + `FlexCrm\Sdk`), 6 клеток, 27 модулей, `ModuleManifest`, `OperationPipeline`, `EntityRef`, `DomainProblem` |
| [`02-NAMING-AND-CLEAN-CODE-STANDARD.md`](02-NAMING-AND-CLEAN-CODE-STANDARD.md) | Канонический словарь нейминга, PCRE2-правила `naming-lint`, шаблон папок модуля и 5-шаговая стратегия переименования |
| [`03-MCP-AND-AI-COMPLETE-CATALOG.md`](03-MCP-AND-AI-COMPLETE-CATALOG.md) | Архитектура `apps/ai` (`McpHub`, HITL, Taint, 152-ФЗ PII, `KnowKit`) и **100% каталог исполнимых MCP-инструментов** ядра, модулей, вертикалей и `iFina` |
| [`04-MODULAR-TARIFFS-ACCESS-SEATS-AND-VERTICALS.md`](04-MODULAR-TARIFFS-ACCESS-SEATS-AND-VERTICALS.md) | Плагинные роли `AzGuard` + 4-контурный FLS + двухплоскостные Per-Seat тарифы + `TariffPriceCalculator` + `VerticalHost` + единая оболочка `iFina` |
| [`05-RELIABILITY-MIGRATIONS-CI-AND-PROD-RUNTIME.md`](05-RELIABILITY-MIGRATIONS-CI-AND-PROD-RUNTIME.md) | Закрытие 19 багов шасси, сплита `messenger`/`feed`, 9 Wire-дыр `files`, DAG миграций PG 19 RLS, `100%` из `354+` тестов в `gate` и prod runtime |
| [`06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md`](06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md) | Граф 12 фаз (`Phase 00..11`) и сводная матрица всех **57 механических карточек `E0.1..E11.4`** |
| [`EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`](EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md) | **Пульт управления роем:** маршрутизация по 5 семействам моделей, рубежи `CP-1..CP-6`, закон `<= 25s` на карточку (тяжёлое — строго в конце!) и калибровка таймаутов |
| [`prompts/01-MAIN-ORCHESTRATOR-LAUNCH-PROMPT.md`](prompts/01-MAIN-ORCHESTRATOR-LAUNCH-PROMPT.md) | **Готовый промпт запуска последовательного `/goal`-оркестратора** со встроенными рубежами `CP-1..CP-6` |
| [`prompts/02-SUBAGENT-EFFICIENCY-AND-ANTIDRAG-AUDIT.md`](prompts/02-SUBAGENT-EFFICIENCY-AND-ANTIDRAG-AUDIT.md) | **Промпт самоконтроля и анти-пробуксовки** (вызывается автоматически на рубежах `CP-2..CP-5` и вручную по запросу владельца) |
| [`AUDIT-CLOSURE-LEDGER.md`](AUDIT-CLOSURE-LEDGER.md) | Построчный реестр закрытия всех пунктов аудита `audit/ench/`, брифа и финальной кросс-модельной верификации |

### Эшелон 2 — Кластеры ADR и Доменные книги
- **[`decisions/01..08-*.md`](decisions/)**: 8 книг архитектурных решений (`ADR-N01..ADR-N37` с альтернативами и инвариантами).
- **[`domains/01..08-*.md`](domains/)**: 8 доменных книг (Control Plane & Org · Access, Tariffs & Billing · Core Platform, Projects, Boards & Constructors · Sales, Tasks, Workflows, Automation, Calendar, Attendance & Commerce · Digital Office Files/Vaulter · Messenger, Notifications, Feed, Audit & Reverb · AI/MCP Hub & RAG · VerticalHost, Construction, Hospitality & `iFina` Federation).

### Эшелон 3 — Модульные механические спецификации (`plan-new/specs/` — 31 компактный срез `3–58 KB`)
- Полный маршрутный каталог см. в [`specs/README.md`](specs/README.md): спецификации `S01..S06` разбиты на **31 целевой срез** в папках [`specs/sdk/`](specs/sdk/README.md), [`specs/naming/`](specs/naming/README.md), [`specs/ddl/`](specs/ddl/README.md), [`specs/contracts/`](specs/contracts/README.md), [`specs/access/`](specs/access/README.md) и [`specs/runtime/`](specs/runtime/README.md), так что агент-исполнитель каждой карточки читает **только** `1–3` нужных файла по `10–35 KB` вместо загрузки всей документации.

### Эшелон 4 — Эталонные компилируемые образцы кода и схем (`plan-new/examples/`)
- Полный каталог см. в [`examples/README.md`](examples/README.md): проверенные `php -l` эталоны `packages/sdk`, срез модуля `Sales` (`MoveDealStageAction.php`), вертикаль `Construction`, федерация `iFina` (`AiFinaFederatedManifest.php`), `FlexTenantMigration` + `RlsPolicyBuilder`, JSON Schema 2020-12 v2 контракты, `tariff-catalog.v2.json`, `tenant-migrations.json` и `layers.yaml`.

### Эшелон 5 — 12 фаз и 57 механических карточек задач (`plan-new/phases/phase-00..11/`)
- Каждая фаза содержит `PHASE.md` и индивидуальные карточки `EX.Y-*.md` с жёсткими разделами `§0..§6` (`Minimal Starting Reads`, закрытый пофайловый `Locked Write Set`, точные символы и сигнатуры, анти-блокерный чеклист, позитивные/негативные тесты и быстрый `< 2s` локальный гейт).

### Эшелон 6 — Опорные артефакты аудита и консилиума (`plan-new/artifacts/`)
- [`01-live-private-vendor-spi-catalog.md`](artifacts/01-live-private-vendor-spi-catalog.md) .. [`12-codex-astra-architectural-council.md`](artifacts/12-codex-astra-architectural-council.md) — живой каталог 18 репозиториев `.private-vendor/*`, механическая карта `HEAD = 47ff495`, дистилляты всех 20 исследований (включая восполненные `#11` и `#12`) и заключение консилиума `Codex GPT-6.2 Astra`.
