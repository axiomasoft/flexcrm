# Доменная архитектурная книга 04: Прикладное кольцо `apps/crm` (`Sales`, `Tasks`, `Workflows + Automation`, `Calendar`, `Attendance`, `Commerce`)

> **Файл-цель:** `domains/04-sales-tasks-workflows-automation-calendar-attendance-commerce.md`
> **Источники канона:** [`plan-new/DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md), [`plan-new/artifacts/07-synthesis-crm-workspaces-boards-files.md`](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/07-synthesis-crm-workspaces-boards-files.md), [`plan-new/artifacts/06-synthesis-tariffs-verticals-marketplace-automation.md`](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/06-synthesis-tariffs-verticals-marketplace-automation.md) (раздел 3 и матрица `C1..C8`).
> **Примечание о канонизации:** при расхождениях между исследовательскими выжимками (`06`, `07`) и конституцией [`DECISIONS.md`](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) применён замороженный канон `DECISIONS.md` (`ADR-N01..N48`, `CF-01..CF-22`). Конкретные переименования и перекладки (включая выравнивание `core.*`/`wf.*`/`cal.*`/`att.*` → `workflows`/`calendar`/`attendance`, `app.*` → `flexcrm.*`, MCP без точек и чистые ролевые интерфейсы без `*Port`/`*Interface`) явно помечены. Целевые имена PHP-классов `Actions`/`Queries`/`Services`/`Contracts`, которые не названы буквально в исходных выжимках, выведены детерминистически по правилам `DECISIONS.md` §1 и отмечены как проектные.

---

## 0. Место прикладного кольца в `apps/crm` и единые инварианты

### 0.1. Позиция в ациклическом DAG клетки `apps/crm`

Клетка **`apps/crm`** (`flexcrm/app-crm`, локальный PSR-4 `App\`) разделена на платформенное ядро (Depth 0..3), прикладное кольцо из 6 бизнес-модулей (Depth 3..5) и подключаемые сверху отраслевые вертикали (Depth 6):

```
Depth 0..3 (Platform Ring):
  CoreSettings (settings) · EntityRegistry (entities) · WakeupDriver · Organization (org)
  Access (access) · SavedViews (views) · Projects (projects) · Boards (boards) · VerticalHost (mod)
        │
        ├──▶ Depth 3: Workflows + Automation (workflows)   ──▶ Depth 3: Calendar (calendar)
        │                                                            │
        ├──▶ Depth 4: SmartProcesses (smart_process)                 │
        ├──▶ Depth 4: Tasks (tasks)  ◀───────────────────────────────┼── (производственный календарь РФ, без циклов)
        ├──▶ Depth 4: Sales (sales)  ◀───────────────────────────────┼── (закрытие сделки через Workflows)
        ├──▶ Depth 4: Attendance (attendance) ◀──────────────────────┘
        │
        ├──▶ Depth 5: Commerce (commerce) ◀── (связка со сделками Sales после Workflows)
        │
        └──▶ Depth 6: modules/verticals/* (vert_<slug>) через VerticalHost
```

### 0.2. Обязательные каноны `DECISIONS.md` для всех 6 модулей

| Ось | Канон `DECISIONS.md` | Что заменено из ранних черновиков (`06`, `07`) |
|---|---|---|
| **Раскладка и Composer** | Строго 2 уровня: `modules/crm/<Module>/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Modules\<Module>\`, пакет `flexcrm/mod-<kebab-slug>` (`ADR-N08`) | Запрещены `Infrastructure/Persistence/Http/*`, `FlexCrm\Crm\<Module>\`, плоские модули |
| **Имена модулей и схем БД** | `Sales` (`sales`), `Tasks` (`tasks`), `Workflows` (`workflows`), `Calendar` (`calendar`), `Attendance` (`attendance`), `Commerce` (`commerce`) (`ADR-N08`, `CF-06`) | Переименованы: `Crm` → `Sales`, `DynamicProcesses` → `SmartProcesses` + `Workflows`, `TenantCommerce` → `Commerce`; схемы `wf`/`cal`/`att`/`core.automation_*` → `workflows`/`calendar`/`attendance` |
| **Core SDK и CQRS без шины** | `packages/sdk` (`axiomasoft/flex-sdk`, `FlexCrm\Sdk\`, 0 I/O). Мутации: `Application/Actions/<VerbNoun>Action::execute(<VerbNoun>Input $in, OperationContext $ctx): <VerbNoun>Output` (`#[\NoDiscard]`). Чтение: `Application/Queries/<Get\|List\|SearchNoun>Query::execute(...)` (`#[\NoDiscard]`). Атрибуты `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]` прямо на классе сценария (`CF-01`, `CF-05`) | Запрещены ручные контроллеры, `*Operation`/`*CommandHandler`/`*QueryHandler`, `packages/core-sdk`, `FlexCrm\Core\Sdk\*` |
| **Контракты (интерфейсы)** | Чистые ролевые имена без суффиксов `*Port`/`*Interface` в `Domain/Contracts/` или `Application/Contracts/` (`DealRepository`, `WorkflowRuntime`, `WakeupScheduler`). Реализации: `Pg*`, `Wire*`, `Temporal*`, `Commerz*` (`CF-04`) | Запрещены `*Port` и `*Interface` внутри модулей (`packages/kernel` сохраняет `*Port` с алиасами) |
| **Ошибки** | `FlexChassis\Kernel\Problem\DomainProblem` (`errorCode` v2 `<domain>.<snake_reason>`, `urn:flexcrm:error:<domain>:<reason>`) + `ProblemProjector` (`ADR-N04`) | Удаляются `CrmProblem`, `TenantCommerceException`, `CommercePersistenceProblem` |
| **PG 19: RLS, GUC, 0 cross-schema FK** | БД `acc_<hex>`, 1 схема = 1 владелец, 0 cross-schema FK (связи через `EntityRef` / opaque UUID), `uuidv7()`, `ON CONFLICT DO SELECT`. GUC строго `flexcrm.*` (`flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`). `ENABLE + FORCE ROW LEVEL SECURITY` + **4 раздельные покоммандовые политики** (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) через `RlsPolicyBuilder` с некоррелированным `(SELECT current_setting(...))` (`InitPlan`) (`CF-07`, `CF-08`) | Запрещены `app.*` (`app.account_id`), `CREATE POLICY ... FOR ALL`, прямой `current_setting(...)` без `(SELECT ...)` |
| **OCC и Идемпотентность** | Мутации требуют `If-Match: "v<int>"` / `expected_version` → `UPDATE ... SET version = version + 1 WHERE id = $1 AND version = $2` (`0` строк → `409 version_conflict`). Идемпотентность: PG 19 `INSERT ... ON CONFLICT (...) DO SELECT FOR UPDATE RETURNING *` (`07` §1.1) | — |
| **Kanban-ранг (`Boards`)** | Вынесен в платформенную проекцию `boards.board_card_positions` (LexoRank Base-62 `COLLATE "C"`) (`CF-17`) | Запрещено хранить `kanban_rank` в таблицах `sales.*`, `tasks.*`, `sp.*` |
| **Wire HTTP RPC и S04** | URL `POST /internal/v1/<domain>/<resource>/<kebab-action>`, заголовки `FlexCrm-*` без `X-`, подпись HMAC всех 4xx/5xx, бюджет caller `>= 201ms` / receiver `>= 151ms`, 0 сетевого I/O в PG TX (`S04`, `CF-10`, `CF-14`) | Запрещены `X-FlexCrm-*`, `clamp(30, 150)`, `in-tx-allowlist.json` |
| **MCP Протокол и HITL** | `McpHub` (`POST /mcp`, профиль `2026-03-26`), имена строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, **0 точек**), автогенерация из `#[ExposeMcp]`, потолок `structuredContent` `16 КБ`, обрезка строк > 500 симв., `_fls_masked_fields`, `_untrusted_external_fields`. Единый серверный 2-фазный `ConfirmationGate` (`AgenTools`, JCS `at1:`, `AppSeat`, одноразовый билет) для MCP `elicitation` и UI CRM (`CF-09`, `CF-19`) | Запрещены точки в именах MCP (`sales.move_deal_stage`), статические JSON-описания без исполнимого класса |

---

## 1. Модуль `Sales` (`modules/crm/Sales`, бывш. `Crm`)

- **Пакет / Namespace / Схема БД:** `flexcrm/mod-sales` · `FlexCrm\Modules\Sales\` · PG 19 `sales.*`.
- **Ключевой рефакторинг с `HEAD`:**
  1. Консолидация 4 разрозненных сервис-провайдеров в единый `SalesModuleManifest` (< 80 LOC, `Packman SchemaSet`).
  2. Ликвидация legacy `CrmConversationWireController` → канонический сценарий `IngestConversationWireAction` под `OperationPipeline`.
  3. Ремонт миграций `2026_04_09_*`: приведение префикса к `sales.`, добавление `MigrationDownGuard`, `SET LOCAL ROLE`, 4 покоммандовые политики `RlsPolicyBuilder` с `InitPlan` и явным `WITH CHECK` на `flexcrm.*`.
  4. Удаление `kanban_rank` из строк `sales.*` (позиции на канбане и в личном плане хранятся в `boards.board_card_positions`).

### 1.1. Структура папок и классов (`modules/crm/Sales/src/`)

```text
modules/crm/Sales/src/
├── Domain/
│   ├── Entities/
│   │   ├── Company.php                      # Контрагент-юрлицо (sales.companies)
│   │   ├── Contact.php                      # Контактное лицо (sales.contacts)
│   │   ├── CounterpartyIdentifier.php       # Нормализованные ИНН/тел/email (sales.counterparty_identifiers)
│   │   ├── MergeRedirect.php                # Редирект слитого UUID (sales.merge_redirects)
│   │   ├── Pipeline.php                     # Воронка (sales.pipelines, lead_mode)
│   │   ├── Stage.php                        # Стадия воронки (sales.stages)
│   │   ├── LeadRequest.php                  # Буфер «Неразобранное» (sales.requests)
│   │   ├── Lead.php                         # Лид (sales.leads)
│   │   ├── Deal.php                         # Сделка (sales.deals, стадия closing_approval_pending -> won)
│   │   ├── DealQuoteSnapshot.php            # Снимок КП из Commerce (sales.deal_quote_snapshots)
│   │   ├── Activity.php                     # Дело/активность (sales.activities)
│   │   ├── TimelineEntry.php                # Запись таймлайна (sales.timeline_entries)
│   │   ├── InboxBinding.php                 # Привязка канала входящих (sales.inbox_bindings)
│   │   ├── MarketingConsent.php             # Согласие 152-ФЗ/реклама (sales.marketing_consents)
│   │   ├── MarketingSuppression.php         # Стоп-лист (sales.marketing_suppressions)
│   │   └── MarketingDeliveryIntent.php      # Намерение рассылки (sales.marketing_delivery_intents)
│   ├── Enums/
│   │   ├── LeadMode.php                     # disabled | optional | mandatory
│   │   └── DealClosingStatus.php            # open | closing_approval_pending | won | lost
│   ├── Events/
│   │   ├── EntityMergedEvent.php            # Outbox при merge (триггер read_only_merged в Chatom)
│   │   └── DealWonFinalized.php             # Outbox после WorkflowCompleted -> Tasks + Commerce
│   └── Contracts/                           # (проектные ролевые имена без *Port/*Interface)
│       ├── CompanyRepository.php
│       ├── ContactRepository.php
│       ├── DealRepository.php
│       ├── LeadRepository.php
│       ├── LeadRequestRepository.php
│       ├── PipelineRepository.php
│       ├── TimelineRepository.php
│       ├── DuplicateFinder.php
│       ├── MarketingConsentStore.php
│       └── EntityRelationGateway.php        # Запись former_employee в entities.entity_relations
├── Application/
│   ├── Actions/                             # #[\NoDiscard], #[Operation], #[Expose*]
│   │   ├── CreateRequestAction.php          # MCP: sales_create_request
│   │   ├── QualifyRequestAction.php         # MCP: sales_qualify_request
│   │   ├── CreateLeadAction.php             # MCP: sales_create_lead
│   │   ├── ConvertLeadAction.php            # MCP: sales_convert_lead [HITL]
│   │   ├── UpsertCompanyAction.php          # MCP: sales_upsert_company (ON CONFLICT DO SELECT)
│   │   ├── UpsertContactAction.php          # MCP: sales_upsert_contact (ON CONFLICT DO SELECT)
│   │   ├── CreateDealAction.php             # MCP: sales_create_deal
│   │   ├── UpdateDealAction.php             # MCP: sales_update_deal
│   │   ├── MoveDealStageAction.php          # MCP: sales_move_deal_stage [HITL]
│   │   ├── LogActivityAction.php            # MCP: sales_log_activity
│   │   ├── LinkEntitiesAction.php           # MCP: sales_link_entities
│   │   ├── RecordMarketingConsentAction.php # MCP: sales_record_marketing_consent [HITL]
│   │   ├── MergeEntitiesAction.php          # MCP: sales_merge_entities [HITL, destructiveHint, dry_run]
│   │   ├── IngestConversationWireAction.php # Wire: замена CrmConversationWireController
│   │   ├── SyncDealQuoteSnapshotAction.php  # Обработчик CommercialQuoteSyncedEvent
│   │   └── FinalizeDealWonAction.php        # Обработчик WorkflowCompleted -> won + DealWonFinalized
│   ├── Queries/
│   │   ├── GetEntityCardQuery.php           # MCP: sales_get_entity_card
│   │   ├── SearchCounterpartiesQuery.php    # MCP: sales_search_counterparties
│   │   ├── SearchRequestsQuery.php          # MCP: sales_search_requests
│   │   ├── SearchLeadsQuery.php             # MCP: sales_search_leads
│   │   ├── SearchDealsQuery.php             # MCP: sales_search_deals
│   │   ├── ListPipelinesQuery.php           # MCP: sales_list_pipelines
│   │   ├── ListTimelineQuery.php            # MCP: sales_list_timeline
│   │   ├── FindDuplicatesQuery.php          # MCP: sales_find_duplicates
│   │   └── GetPipelineAnalyticsQuery.php    # MCP: sales_get_pipeline_analytics
│   └── Services/
│       ├── DeduplicationMergeService.php
│       ├── ContactCompanyTransferService.php
│       └── DealClosingOrchestrationService.php
├── Infrastructure/
│   ├── Persistence/Pg/
│   │   ├── PgCompanyRepository.php
│   │   ├── PgContactRepository.php
│   │   ├── PgDealRepository.php
│   │   ├── PgPipelineRepository.php
│   │   ├── PgTimelineRepository.php
│   │   └── PgDuplicateFinder.php
│   ├── Outbox/
│   │   └── SalesOutboxPublisher.php
│   ├── Wire/
│   │   └── WireEntityRelationGateway.php
│   └── Migrations/
└── Presentation/
    └── Manifest/
        └── SalesModuleManifest.php          # < 80 LOC, Packman SchemaSet
```

### 1.2. Воронки, заявки, лиды, сделки, таймлайн и дубликаты

- **Воронки и режим лидов (`sales.pipelines`, `sales.stages`, `sales.requests`, `sales.leads`, `sales.deals`):**
  - Входящий поток из омниканальных каналов (`sales.inbox_bindings`, Wire `IngestConversationWireAction`) и форм поступает в буфер **«Неразобранное»** (`sales.requests`). Квалификация (`QualifyRequestAction`) переводит заявку в лид либо сразу в контакт + компанию + сделку.
  - Режим лидов определяется настройкой **`sales.pipeline.lead_mode`** (`disabled | optional | mandatory`): при `disabled` заявки конвертируются напрямую в сделки; при `mandatory` создание сделки идёт через конвертацию лида (`ConvertLeadAction`, HITL).
  - **Оркестрация закрытия сделки (`won`):** перевод сделки в финальную стадию `won` не является плоской мутацией. Сначала сделка переходит в промежуточный статус **`closing_approval_pending`**, публикует событие в Outbox для модуля **`Workflows`**; после прохождения согласования событие **`WorkflowCompleted`** финализирует статус **`won`** и эмитит **`DealWonFinalized`**, на который параллельно реагируют **`Tasks`** (создание проекта/поручений) и **`Commerce`** (выпуск `Order`/`Invoice` + Typst PDF).
  - **Смена компании у контакта:** при привязке контакта к новой компании его прошлые закрытые сделки остаются за прежней компанией, а в реестре связей (`entities.entity_relations`, каноническая схема `entities` вместо `sys` по `CF-06`) фиксируется связь типа **`former_employee`**.
- **Таймлайн и дела (`sales.activities`, `sales.timeline_entries`):**
  - `sales.timeline_entries` партиционирована **`RANGE` по месяцам**. Каждая партиция защищена `ENABLE + FORCE ROW LEVEL SECURITY` с 4-командными политиками `InitPlan`, а у runtime-роли БД выполняется `REVOKE ALL` на листовых партициях (защита от обхода RLS и от гонок detach по `S09`).
- **Дубликаты и слияние (`sales.counterparty_identifiers`, `sales.merge_redirects`):**
  - Идемпотентный upsert компаний и контактов по ИНН / телефону / email через PG 19 **`INSERT ... ON CONFLICT DO SELECT`**.
  - Поиск дубликатов (`FindDuplicatesQuery`); слияние (`MergeEntitiesAction`) требует права **`*.merge`**, предварительного `dry_run` и HITL-подтверждения, блокирует сливаемые строки строго в порядке возрастания UUID через **`lockForNoKeyUpdate()`** (исключение deadlock), пишет переадресацию в `sales.merge_redirects` и публикует **`EntityMergedEvent`** (в `messenger` тред источника переводится в `read_only_merged` без смешения истории по `CF-15`).
- **Маркетинговые согласия:** `sales.marketing_consents`, `sales.marketing_suppressions`, `sales.marketing_delivery_intents`; запись согласия — HITL-операция.
- **22 MCP-инструмента `sales` (9 Read / 9 Mutate / 4 HITL):**
  - *Read (9):* `sales_get_entity_card`, `sales_search_counterparties`, `sales_search_requests`, `sales_search_leads`, `sales_search_deals`, `sales_list_pipelines`, `sales_list_timeline`, `sales_find_duplicates`, `sales_get_pipeline_analytics`.
  - *Mutate (9):* `sales_create_request`, `sales_qualify_request`, `sales_create_lead`, `sales_upsert_company`, `sales_upsert_contact`, `sales_create_deal`, `sales_update_deal`, `sales_log_activity`, `sales_link_entities`.
  - *HITL (4):* `sales_convert_lead`, `sales_move_deal_stage`, `sales_record_marketing_consent`, `sales_merge_entities` (`destructiveHint: true`, `dry_run`).

---

## 2. Модуль `Tasks` (`modules/crm/Tasks`)

- **Пакет / Namespace / Схема БД:** `flexcrm/mod-tasks` · `FlexCrm\Modules\Tasks\` · PG 19 `tasks.*`.
- **Ключевой рефакторинг с `HEAD`:**
  1. Выделение инфраструктурно-платформенных подсистем наружу (`ADR-N14`, `ADR-N15`, `07` §1.1): `WakeupDriver` (и ликвидация дубля `Wakeup/` и `Wakeups/`), `SavedViews` (`views.*`), `Projects` (`projects.*`), `Boards` (`boards.*`), `SmartProcesses` (`smart_process.*`), `Workflows` (`workflows.*`).
  2. Вынос 7 контроллеров из `Infrastructure/Persistence/Http/*` в канонические `Application/Actions/*` и `Application/Queries/*` под `OperationPipeline`.
  3. Потребление производственного календаря РФ из модуля **`Calendar`** (Depth 3 → Depth 4, ацикличный граф без зависимости от `Attendance`).

### 2.1. Структура папок и классов (`modules/crm/Tasks/src/`)

```text
modules/crm/Tasks/src/
├── Domain/
│   ├── Entities/
│   │   ├── Task.php                         # Поручение/задача (tasks.tasks)
│   │   ├── Sprint.php                       # Спринт (tasks.sprints)
│   │   ├── Checklist.php                    # Чеклист задачи / DoD (tasks.checklists)
│   │   ├── ChecklistItem.php                # Пункт чеклиста (tasks.checklist_items)
│   │   ├── TaskDependency.php               # Зависимость FS/SS/FF/SF + lag_work_minutes
│   │   ├── TaskTemplate.php                 # Шаблон задачи / Blueprint (tasks.templates)
│   │   ├── RecurrenceRule.php               # Правило RRULE (tasks.recurrences)
│   │   ├── TimeEntry.php                    # Списание времени в секундах (tasks.time_entries)
│   │   └── MemberKpiReport.php              # Агрегат KPI участника
│   ├── Enums/
│   │   ├── TaskStatus.php
│   │   └── DependencyType.php               # FS | SS | FF | SF
│   ├── ValueObjects/
│   │   ├── DurationSeconds.php              # Целочисленное время в сек (0 float)
│   │   └── LagWorkMinutes.php               # Рабочий лаг по производственному календарю
│   └── Contracts/                           # (проектные ролевые имена)
│       ├── TaskRepository.php
│       ├── SprintRepository.php
│       ├── ChecklistRepository.php
│       ├── DependencyGraphRepository.php
│       ├── TaskTemplateRepository.php
│       ├── RecurrenceRepository.php
│       ├── TimeEntryRepository.php
│       ├── KpiCalculator.php
│       ├── WorkCalendarReader.php           # Чтение производственного календаря из Calendar
│       └── WakeupScheduler.php              # Связь с WakeupDriver (\Time\Duration)
├── Application/
│   ├── Actions/
│   │   ├── CreateTaskAction.php             # MCP: tasks_create_task
│   │   ├── UpdateTaskAction.php             # MCP: tasks_update_task
│   │   ├── TransitionTaskStatusAction.php   # MCP: tasks_transition_task_status
│   │   ├── ManageChecklistAction.php        # MCP: tasks_manage_checklist
│   │   ├── LinkDependencyAction.php         # MCP: tasks_link_dependency
│   │   ├── InstantiateTemplateAction.php    # MCP: tasks_instantiate_template
│   │   ├── ConfigureRecurrenceAction.php    # MCP: tasks_configure_recurrence
│   │   ├── LogTimeEntryAction.php           # MCP: tasks_log_time_entry
│   │   ├── DeleteTaskAction.php             # MCP: tasks_delete_task [HITL, destructiveHint]
│   │   └── SpawnTasksFromEventAction.php    # Реакция на DealWonFinalized / core.tasks.spawn_requested.v1
│   ├── Queries/
│   │   ├── SearchTasksQuery.php             # MCP: tasks_search_tasks
│   │   ├── GetTaskCardQuery.php             # MCP: tasks_get_task_card
│   │   ├── ListProjectsQuery.php            # MCP: tasks_list_projects (фасад к Projects)
│   │   ├── GetDependencyGraphQuery.php      # MCP: tasks_get_dependency_graph
│   │   └── GetMemberKpiQuery.php            # MCP: tasks_get_member_kpi
│   └── Services/
│       ├── TaskDagCycleGuardService.php
│       ├── WorkdayScheduleMathService.php   # Расчёт сроков с учётом Calendar
│       └── RecurrenceMaterializerService.php
├── Infrastructure/
│   ├── Persistence/Pg/
│   │   ├── PgTaskRepository.php
│   │   ├── PgDependencyGraphRepository.php
│   │   ├── PgTimeEntryRepository.php
│   │   └── PgKpiCalculator.php
│   ├── Calendar/
│   │   └── CalendarModuleWorkReader.php
│   ├── Recurrence/
│   │   └── RlanvinRruleEvaluator.php
│   └── Migrations/
└── Presentation/
    └── Manifest/
        └── TasksModuleManifest.php
```

### 2.2. DAG задач, RRULE, учёт времени и KPI

- **DAG задач и доски (`Boards`):**
  - Типы зависимостей между задачами: **`FS`**, **`SS`**, **`FF`**, **`SF`** (хранение рёбер в `boards.entity_dependencies` / `tasks.*` с защитой от циклов в `TaskDagCycleGuardService`).
  - Смещение **`lag_work_minutes`** рассчитывается строго в рабочих минутах поверх производственного календаря РФ (`Calendar`: рабочие, выходные, праздники, предпраздничные `-1` ч) через `WorkCalendarReader`.
  - Положение карточки на проектных досках, спринтах и в личном плане («Мой план») живёт в `boards.board_card_positions` (`LexoRank` Base-62 `COLLATE "C"`), что позволяет одной задаче лежать на разных досках с независимым рангом и без спама уведомлений при личной перестановке (`07` §2.2, `CF-17`).
- **Повторяемость (`RRULE`) и шаблоны (`TaskTemplateBlueprint`):**
  - Декларация повторений на базе стандарта RFC `RRULE` (`rlanvin/php-rrule ^3.0`), учёт `creator_timezone`, постановка отложенных запусков через `WakeupScheduler` (`WakeupDriver`, `\Time\Duration`).
  - Шаблоны задач поддерживают **`roleBinding`** (привязка к роли/ответственному), **`dag_edges`**, **`recurrence_rrule`** и **`relativeOffset`** от даты старта/сделки.
- **Чеклисты, время и KPI:**
  - Многоуровневые чеклисты (включая DoD-проверки при переходе колонок `Boards`).
  - Трекинг трудозатрат строго в **целых секундах** (0 `float`), агрегация плановых vs фактических затрат и просрочек для расчёта KPI участников (`GetMemberKpiQuery`).
- **14 MCP-инструментов `tasks` (5 Read / 8 Mutate / 1 HITL):**
  - *Read (5):* `tasks_search_tasks`, `tasks_get_task_card`, `tasks_list_projects`, `tasks_get_dependency_graph`, `tasks_get_member_kpi`.
  - *Mutate (8):* `tasks_create_task`, `tasks_update_task`, `tasks_transition_task_status`, `tasks_manage_checklist`, `tasks_link_dependency`, `tasks_instantiate_template`, `tasks_configure_recurrence`, `tasks_log_time_entry`.
  - *HITL (1):* `tasks_delete_task` (`destructiveHint: true`).

---

## 3. Модуль `Workflows` + Движок автоматизации `Automation` (`modules/crm/Workflows`)

- **Пакет / Namespace / Схема БД:** `flexcrm/mod-workflows` · `FlexCrm\Modules\Workflows\` · PG 19 `workflows.*`.
- **Архитектурное разграничение (`ADR-N25`, `06` §3.1):**
  - **Стадийная автоматизация `Automation` (лёгкий ECA-контур):** плоская модель **`Event -> Condition -> Delay -> Action[]`** (`current_step_idx`) внутри `acc_<hex>` поверх транзакционного Outbox и `WakeupDriver`, работающая **единообразно на всех досках `Boards`** (`Sales`, `Tasks`, `Projects`, `SmartProcesses`, `Verticals`) по полиморфному **`EntityRef`** (`<domain>.<entity>:<uuidv7>`).
  - **Графовые согласования `Workflows` (`DagEngine` + Temporal seam):** оркестратор многошаговых процессов с параллельными ветками, взвешенным кворумом, возвратами, замещениями OOO, проверками SoD и компенсациями. Вызывается напрямую или роботом `core.start_workflow`, а также при закрытии сделок `Sales` (`closing_approval_pending` → `WorkflowCompleted`).
  - **Выравнивание схем и GUC (`CF-06`, `CF-07`, `CF-08`, `06` C4):** в черновике `07` использовалась схема `wf.*`, в черновике `06` §3 — `core.automation_*` с `app.account_id`. По канону `DECISIONS.md` обе части используют единую схему владельца **`workflows.*`** и GUC **`flexcrm.*`** с 4-командным `RlsPolicyBuilder` (`InitPlan`). Regex `entity_ref` исправлен на `'^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*:[0-9a-fA-F-]{36}$'`.

### 3.1. Структура папок и классов (`modules/crm/Workflows/src/`)

```text
modules/crm/Workflows/src/
├── Domain/
│   ├── Entities/
│   │   ├── WorkflowDefinition.php           # workflows.definitions
│   │   ├── WorkflowDefinitionVersion.php    # workflows.definition_versions
│   │   ├── WorkflowExecution.php            # workflows.executions
│   │   ├── StepToken.php                    # workflows.step_tokens
│   │   ├── ApprovalBallot.php               # workflows.approval_ballots (взвешенный кворум)
│   │   ├── OooDelegation.php                # workflows.ooo_delegations (замещение)
│   │   ├── SodPolicy.php                    # workflows.sod_policies (requester != approver)
│   │   ├── AutomationRule.php               # workflows.automation_rules (stage_trigger | stage_robots)
│   │   ├── AutomationRun.php                # workflows.automation_runs
│   │   └── AutomationStepLog.php            # workflows.automation_step_logs
│   ├── ValueObjects/
│   │   ├── CausationEnvelope.php            # correlation_id, causation_id, MAX_CHAIN_DEPTH = 8
│   │   └── RobotStepResult.php              # StepOutcomeState, waitTokenId, maxWaitDuration
│   ├── Enums/
│   │   ├── AutomationRuleKind.php           # stage_trigger | stage_robots
│   │   ├── AutomationRunStatus.php          # queued..halted_loop, halted_max_depth, throttled_quota
│   │   └── StepOutcomeState.php             # succeeded, waiting_hitl, waiting_callback, skipped_budget_exceeded, ...
│   └── Contracts/                           # (без *Port/*Interface по CF-04)
│       ├── WorkflowRuntime.php              # Единый шов DagEngine <-> Temporal (бывш. WorkflowRuntimePort)
│       ├── WorkflowDefinitionRepository.php
│       ├── WorkflowExecutionRepository.php
│       ├── ApprovalBallotRepository.php
│       ├── OooDelegationRepository.php
│       ├── AutomationRuleRepository.php
│       ├── AutomationRunRepository.php
│       ├── RobotHandler.php                 # Замена RobotHandlerInterface; базовый AbstractCoreRobot
│       ├── EntityStageController.php        # Атомарный перевод стадии при stage_trigger
│       ├── WakeupScheduler.php              # Задержки и таймеры дедлайнов
│       ├── AiCreditBudgetGuard.php          # Двухфазный резерв в ControLLM
│       └── ExternalEgressGateway.php        # Proxyma anti-SSRF / Standard Webhooks
├── Application/
│   ├── Actions/
│   │   ├── StartWorkflowAction.php          # MCP: workflows_start_workflow
│   │   ├── SubmitApprovalDecisionAction.php # MCP: workflows_submit_approval_decision [HITL]
│   │   ├── ConfigureOooDelegationAction.php # MCP: workflows_configure_ooo_delegation [HITL]
│   │   ├── CancelExecutionAction.php        # MCP: workflows_cancel_execution [HITL, destructiveHint]
│   │   ├── CreateAutomationRuleAction.php   # MCP: automation_create_rule [HITL + dry_run_receipt_id]
│   │   ├── UpdateAutomationRuleAction.php   # MCP: automation_update_rule [HITL, destructiveHint]
│   │   ├── DispatchAutomationEventAction.php# Обработчик Outbox-триггеров (Фаза 1)
│   │   ├── ResumeAutomationWakeupAction.php # Пробуждение из WakeupDriver (Фаза 2 recheck)
│   │   ├── ResumeAutomationHitlAction.php   # Продолжение после ConfirmationGate
│   │   └── HandleRobotCallbackAction.php    # Async waitpoint callback для партнёрских роботов
│   ├── Queries/
│   │   ├── ListWorkflowDefinitionsQuery.php # MCP: workflows_list_definitions
│   │   ├── GetExecutionStatusQuery.php      # MCP: workflows_get_execution_status
│   │   ├── ListPendingApprovalsQuery.php    # MCP: workflows_list_pending_approvals
│   │   ├── ListAutomationRulesQuery.php     # MCP: automation_list_rules
│   │   ├── DryRunAutomationRuleQuery.php    # MCP: automation_dry_run_rule (receipt 15 мин)
│   │   └── ExplainAutomationRunQuery.php    # MCP: automation_explain_run (WAIT FOR LSN '1s')
│   └── Services/
│       ├── DagAcyclicityValidator.php       # WITH RECURSIVE ... CYCLE (глубина <= 64, узлов <= 200)
│       ├── SodConflictEvaluator.php         # Проверка requester != approver с учётом OOO
│       ├── TwoPhaseConditionEvaluator.php   # Фаза 1 при триггере, Фаза 2 после задержки
│       ├── AutomationAntiLoopService.php    # Координация 5 рубежей анти-цикла
│       └── RobotRegistryService.php
├── Infrastructure/
│   ├── Runtime/
│   │   ├── PgDagWorkflowRuntime.php         # Нативный PG 19 на FOR UPDATE SKIP LOCKED
│   │   └── TemporalWorkflowRuntime.php      # Адаптер temporalio/sdk-php (WorkflowIdReusePolicy::RejectDuplicate)
│   ├── Automation/
│   │   ├── RedisEntitySlidingWindow.php     # rl:auto:ent:{account_id}:{entity_ref} (>20 / 60с)
│   │   ├── TarifflerQuotaPacer.php          # Token-bucket -> IntentWorker с джиттером (Queue::route)
│   │   └── Robots/
│   │       ├── AbstractCoreRobot.php
│   │       ├── CreateTaskRobot.php          # core.create_task
│   │       ├── ChangeStageRobot.php         # core.change_stage
│   │       ├── AssignResponsibleRobot.php   # core.assign_responsible
│   │       ├── SendChatMessageRobot.php     # core.send_chat_message
│   │       ├── GenerateDocumentRobot.php    # core.generate_document (Typst в bwrap: 0 сети, 64МБ / 2с)
│   │       ├── HttpRequestProxymaRobot.php  # core.http_request (Proxyma anti-SSRF)
│   │       ├── StartWorkflowRobot.php       # core.start_workflow (мост в DagEngine)
│   │       ├── AiRunAgentRobot.php          # ai.run_agent (152-ФЗ + ControLLM + HITL)
│   │       └── PartnerAppRobotAdapter.php   # app.{vendor}_{slug}.{robot_code} (sync_webhook / async_waitpoint)
│   ├── Persistence/Pg/
│   │   ├── PgWorkflowDefinitionRepository.php
│   │   ├── PgWorkflowExecutionRepository.php
│   │   ├── PgAutomationRuleRepository.php
│   │   └── PgAutomationRunRepository.php
│   └── Migrations/
└── Presentation/
    └── Manifest/
        └── WorkflowsModuleManifest.php
```

### 3.2. Графовые согласования `Workflows` (`DagEngine` + Temporal seam)

- **Валидация графа (`DagAcyclicityValidator`):** при публикации версии маршрута выполняется проверка ацикличности через PG **`WITH RECURSIVE ... CYCLE`** (ограничения: **глубина ≤ 64**, **узлов ≤ 200**).
- **Два адаптера единого контракта `WorkflowRuntime`:**
  1. **`PgDagWorkflowRuntime`:** локальное исполнение в `acc_<hex>` на `workflows.executions`, `workflows.step_tokens`, `workflows.approval_ballots` через **`FOR UPDATE SKIP LOCKED`**.
  2. **`TemporalWorkflowRuntime`:** шов к `temporalio/sdk-php` с политикой **`WorkflowIdReusePolicy::RejectDuplicate`** для длительных саг и внешних компенсаций.
- **Логика согласований:** взвешенный кворум голосов (`approval_ballots`), делегирование на время отсутствия (`ooo_delegations`), строгий контроль разделения обязанностей **SoD** (`requester_user_id != approver_user_id` с обязательным развёртыванием цепочки OOO-заместителей).

### 3.3. Стадийная автоматизация `Automation`: Роботы, Триггеры и 5 барьеров анти-цикла

- **Два класса правил (`workflows.automation_rules.rule_kind`):**
  - **`stage_trigger`** — подписка на внешние и межмодульные события (`inbound_message`, `payment_received`, `document_signed`, `form_submitted`, `external_webhook`, `deadline_overdue`, `vertical_event`, `workflow_completed`), оценка `conditions_ast` и атомарный перевод карточки на целевой `stage_id`.
  - **`stage_robots`** — запуск на `stage_entered`, `entity_created`, `field_changed` (обязательный фильтр `watched_fields`) или `schedule_before_deadline`; последовательное исполнение `actions_spec[]` (`current_step_idx`). При изменении поля дедлайна таймер перевыставляется по **`dedupe_key = "rule:{rule_id}:ent:{entity_ref}"`**.
- **Двухфазное вычисление условий и свежие трассы:**
  - *Фаза 1:* при срабатывании триггера.
  - *Фаза 2:* после пробуждения `WakeupDriver` при `recheck_after_delay = true`; если за время задержки карточка покинула стадию (`abort_on_stage_exit = true`) → `cancelled_stage_exit`, если условия перестали выполняться → `cancelled_condition_drift`.
  - Для чтения свежих трасс на реплике в `ExplainAutomationRunQuery` используется PG 19 **`WAIT FOR LSN '<last_commit_lsn>' WITH (TIMEOUT '1s', NO_THROW)`** с fallback на primary.
- **Пять рубежей защиты от loop-бомб:**
  1. **`CausationEnvelope` (`causation_depth <= 8`):** проброс `correlation_id`, `causation_id`, `rawDepth` (`clamp(..., 0, 9)`). Превышение `8` мгновенно останавливает цепочку со статусом **`halted_max_depth`**.
  2. **Три уникальных индекса PG 19 в `workflows.automation_runs`:**
     - `uq_auto_runs_stage_transition (account_id, rule_id, entity_ref, stage_transition_id)` `WHERE stage_transition_id IS NOT NULL` — ровно 1 запуск на конкретный переход стадии;
     - `uq_auto_runs_idempotency (account_id, rule_id, entity_ref, idempotency_key)` — без сжигания XID через PG 19 `INSERT ... ON CONFLICT DO SELECT FOR SHARE RETURNING id, status`;
     - `uq_auto_runs_correlation_antiloop (account_id, correlation_id, rule_id, entity_ref)` — математический обрыв любого цикла длины $k \ge 1$ внутри `correlation_id` со статусом **`halted_loop`**.
  3. **Redis per-entity sliding window:** ключ `rl:auto:ent:{account_id}:{entity_ref}` блокирует **> 20 запусков за 60 с** (перехватывает внешние REST-петли, разрывающие `correlation_id`).
  4. **Квота аккаунта (`TarifflerQuotaPacer`):** минутный token-bucket переводит залповые импорты (например, 10k сделок) в плавный paced-дренаж `IntentWorker` с джиттером через `Queue::route()` (`throttled_quota`).
  5. **Circuit Breaker правила:** при `consecutive_failures >= failure_threshold` (по умолчанию `10`) правило переходит в статус **`circuit_open`** с уведомлением администратора.
- **Предохранители ИИ-робота `ai.run_agent`:**
  1. *152-ФЗ:* первичная запись в РФ БД `acc_<hex>` + токенизация ПДн в `PrivacyGateway` (`[[PII_PER_1]]`) для облачных LLM либо принудительный `pii_mode = 'ru_attested_only'` (локальный GPU / УЗ-1 облако РФ).
  2. *Бюджет кредитов (`ControLLM`):* двухфазный резерв по `max_ai_credits_per_run` и `daily_ai_credit_cap` (при нехватке → `skipped_budget_exceeded`).
  3. *Изоляция побочных эффектов:* в авто-режиме запрещены инструменты с `openWorldHint: true` и `destructiveHint: true`; прямая запись разрешена только в `allowed_write_fields`; внешние/опасные шаги переводят выполнение в **`waiting_hitl`** через `ConfirmationGate` (`AgenTools`), освобождая PHP-FPM воркер (при увольнении сотрудника билет подтверждения переназначается руководителю/админу).
- **12 MCP-инструментов `workflows` + `automation` (6 Read / 1 Mutate / 5 HITL):**
  - *Workflows (7: 3R / 1M / 3H):* `workflows_list_definitions`, `workflows_get_execution_status`, `workflows_list_pending_approvals`, `workflows_start_workflow`, `workflows_submit_approval_decision` [HITL], `workflows_configure_ooo_delegation` [HITL], `workflows_cancel_execution` [HITL].
  - *Automation (5: 3R / 0M / 2H):* `automation_list_rules`, `automation_dry_run_rule` (выдаёт 15-мин `dry_run_receipt_id`), `automation_explain_run`, `automation_create_rule` [HITL, требует `dry_run_receipt_id`], `automation_update_rule` [HITL, `destructiveHint: true`].

---

## 4. Модуль `Calendar` (`modules/crm/Calendar`)

- **Пакет / Namespace / Схема БД:** `flexcrm/mod-calendar` · `FlexCrm\Modules\Calendar\` · PG 19 `calendar.*`.
- **Каноническое владение производственным календарём РФ (`ADR-N15`, `CF-18`):**
  - В ранних отчётах календарь дублировался между `Attendance` (`att.production_calendars`) и `core.work_calendar_exceptions`. По `ADR-N15` и `CF-18` единственным владельцем производственного календаря РФ является модуль **`Calendar`** (`calendar.work_calendars`, `calendar.work_calendar_exceptions`, код `RU_FEDERAL`), что гарантирует ацикличность DAG (`Calendar` на Depth 3 обслуживает `Tasks` и `Attendance` на Depth 4).

### 4.1. Структура папок и классов (`modules/crm/Calendar/src/`)

```text
modules/crm/Calendar/src/
├── Domain/
│   ├── Entities/
│   │   ├── Calendar.php                     # Личный/общий календарь (calendar.calendars)
│   │   ├── CalendarEvent.php                # Событие (calendar.events, ical_sequence, origin_mutation_hash)
│   │   ├── MeetingResource.php              # Переговорная/ресурс (calendar.resources)
│   │   ├── ResourceBooking.php              # Бронь ресурса (calendar.resource_bookings)
│   │   ├── SyncChangelogEntry.php           # Журнал синхронизации (calendar.sync_changelog)
│   │   ├── WorkCalendar.php                 # Производственный календарь РФ (calendar.work_calendars)
│   │   └── WorkCalendarException.php        # Переносы, праздники, короткие дни (calendar.work_calendar_exceptions)
│   ├── ValueObjects/
│   │   ├── TimeSlotRange.php                # tstzrange(..., '[)')
│   │   └── ProductionDayClassification.php  # workday | weekend | holiday | pre_holiday_short (-1h)
│   └── Contracts/                           # (проектные ролевые имена)
│       ├── CalendarRepository.php
│       ├── EventRepository.php
│       ├── ResourceBookingRepository.php
│       ├── WorkCalendarRepository.php
│       ├── MeetingPair.php                  # Замена MeetingPairPort (разрыв in-tx-allowlist)
│       ├── WakeupScheduler.php              # Напоминания VALARM в WakeupDriver
│       └── CalDavSyncSupport.php
├── Application/
│   ├── Actions/
│   │   ├── ScheduleEventAction.php          # MCP: calendar_schedule_event (openWorldHint при внешних инвайтах)
│   │   ├── RescheduleEventAction.php        # MCP: calendar_reschedule_event
│   │   ├── BookResourceAction.php           # MCP: calendar_book_resource
│   │   ├── CancelEventAction.php            # MCP: calendar_cancel_event [HITL, destructiveHint]
│   │   └── UpsertWorkCalendarExceptionsAction.php
│   ├── Queries/
│   │   ├── ListEventsQuery.php              # MCP: calendar_list_events
│   │   ├── FindFreeSlotsQuery.php           # MCP: calendar_find_free_slots
│   │   ├── ListResourcesQuery.php           # MCP: calendar_list_resources
│   │   └── ResolveProductionCalendarRangeQuery.php # Контракт чтения для Tasks и Attendance
│   └── Services/
│       ├── EchoLoopSuppressionService.php   # ical_sequence + origin_mutation_hash
│       └── ValarmWakeupBridgeService.php
├── Infrastructure/
│   ├── Persistence/Pg/
│   │   ├── PgEventRepository.php
│   │   ├── PgResourceBookingRepository.php
│   │   └── PgWorkCalendarRepository.php
│   ├── CalDav/
│   │   └── SabreDavCalendarGateway.php      # sabre/dav ^4.7.1, SyncSupport::getChangesForCalendar(), ETag в кавычках
│   ├── Recurrence/
│   │   └── RlanvinCalendarRruleExpander.php # rlanvin/php-rrule ^3.0
│   ├── Outbox/
│   │   └── CalendarOutboxPublisher.php      # Публикация CalendarMeetingChanged с subject_ref
│   └── Migrations/
└── Presentation/
    └── Manifest/
        └── CalendarModuleManifest.php
```

### 4.2. Производственный календарь РФ, бронирование и CalDAV

- **Производственный календарь РФ (`RU_FEDERAL`):**
  - Хранит базовую сетку, постановления о переносах выходных дней, нерабочие праздничные дни (ст. 112 ТК РФ) и предпраздничные сокращённые дни (`-1` ч, ч. 1 ст. 95 ТК РФ). Для 2026 года эталон: **247 рабочих дней**, **118 выходных/праздничных**, **4 предпраздничных дня** (`1 972` ч при 40-часовой неделе).
  - Предоставляет расчёт рабочих минут/часов/дней модулям `Tasks` и `Attendance` через чистый запрос/репозиторий без обратных зависимостей.
- **Бронирование переговорных и ресурсов без двойных броней:**
  - На уровне PostgreSQL 19 действует жёсткое исключающее ограничение:
    `EXCLUDE USING gist (resource_id WITH =, slot WITH &&) WHERE (status = 'confirmed')` на интервале `tstzrange(..., '[)')`.
- **CalDAV (`sabre/dav ^4.7.1`, `rlanvin/php-rrule ^3.0`) и разрыв `in-tx-allowlist.json`:**
  - Инкрементальная синхронизация через `SyncSupport::getChangesForCalendar()` по `calendar.sync_changelog`, строгий ETag в кавычках, подавление эхо-петель через сравнение `ical_sequence` и `origin_mutation_hash`.
  - Взаимодействие с встречами переведено с прямых сетевых вызовов в транзакции (`in-tx-allowlist.json` обнулён до `[]` по правилу `S04`) на `MeetingPair` → Outbox-событие `CalendarMeetingChanged` с `subject_ref`. Напоминания `VALARM` делегируются в `WakeupDriver`.
- **7 MCP-инструментов `calendar` (3 Read / 3 Mutate / 1 HITL):**
  - *Read (3):* `calendar_list_events`, `calendar_find_free_slots`, `calendar_list_resources`.
  - *Mutate (3):* `calendar_schedule_event`, `calendar_reschedule_event`, `calendar_book_resource`.
  - *HITL (1):* `calendar_cancel_event` (`destructiveHint: true`).

---

## 5. Модуль `Attendance` (`modules/crm/Attendance`)

- **Пакет / Namespace / Схема БД:** `flexcrm/mod-attendance` · `FlexCrm\Modules\Attendance\` · PG 19 `attendance.*`.
- **Лицензирование и FLS:**
  - Доступ к функциональности проверяется через `TariffGate` (`app:attendance` в режиме `flat` или `per_seat_*`, ключ фичи `attendance.core.enabled`).
  - Отдельный FLS-контроль `attendance.absence.view_medical_code` (4-контурный `FieldPolicyEnforcer`): скрывает медицинские коды неявок **`Б/19`** (больничный) и **`Р/14`** (беременность и роды) на чтении, в фильтрации/сортировке и в ответах MCP (`_fls_masked_fields`).

### 5.1. Структура папок и классов (`modules/crm/Attendance/src/`)

```text
modules/crm/Attendance/src/
├── Domain/
│   ├── Entities/
│   │   ├── WorkSchedule.php                 # График работы (attendance.work_schedules)
│   │   ├── EmployeeScheduleAssignment.php   # Назначение графика (attendance.employee_schedule_assignments)
│   │   ├── AbsenceRequest.php               # Заявка на отсутствие (attendance.absence_requests)
│   │   ├── DayOverride.php                  # Ручная корректировка дня (attendance.day_overrides)
│   │   ├── TimesheetPeriod.php              # Расчётный период табеля (attendance.timesheet_periods)
│   │   └── TimesheetRow.php                 # Строка табеля Т-13 (attendance.timesheet_rows)
│   ├── ValueObjects/
│   │   ├── WorkMinutes.php                  # Интервалы строго в целых минутах (INT)
│   │   └── T13FormColumns.php               # Графы 1..13 унифицированной формы № Т-13
│   └── Contracts/                           # (проектные ролевые имена)
│       ├── WorkScheduleRepository.php
│       ├── ScheduleAssignmentRepository.php
│       ├── AbsenceRequestRepository.php
│       ├── DayOverrideRepository.php
│       ├── TimesheetRepository.php
│       ├── WorkCalendarReader.php           # Чтение производственного календаря из Calendar
│       ├── T13PdfRenderer.php               # Рендер t-13.typ в apps/files (Vaulter)
│       └── LegalHoldGateway.php             # Постановка удержания по 402-ФЗ/Росархиву
├── Application/
│   ├── Actions/
│   │   ├── RequestAbsenceAction.php         # MCP: attendance_request_absence
│   │   ├── AssignWorkScheduleAction.php     # MCP: attendance_assign_work_schedule [HITL]
│   │   ├── RecordDayOverrideAction.php      # MCP: attendance_record_day_override [HITL]
│   │   └── LockAndExportT13Action.php       # MCP: attendance_lock_and_export_t13 [HITL]
│   ├── Queries/
│   │   ├── GetProductionCalendarQuery.php   # MCP: attendance_get_production_calendar
│   │   ├── ListWorkSchedulesQuery.php       # MCP: attendance_list_work_schedules
│   │   ├── GetEmployeeTimesheetQuery.php    # MCP: attendance_get_employee_timesheet
│   │   └── PreviewT13SummaryQuery.php       # MCP: attendance_preview_t13_summary
│   └── Services/
│       ├── DeviationTimesheetService.php    # Табель по отклонениям
│       └── TkRfHolidayRuleService.php       # ч. 1 ст. 95 (-1 ч) и ст. 120 ТК РФ (ОТ -> В/26)
├── Infrastructure/
│   ├── Persistence/Pg/
│   │   ├── PgWorkScheduleRepository.php
│   │   ├── PgScheduleAssignmentRepository.php
│   │   ├── PgAbsenceRequestRepository.php
│   │   ├── PgDayOverrideRepository.php
│   │   └── PgTimesheetRepository.php
│   ├── Calendar/
│   │   └── CalendarModuleAdapter.php
│   ├── Files/
│   │   └── WireT13VaulterExporter.php       # Рендер t-13.typ + files.legal_hold.place (вне PG TX)
│   └── Migrations/
└── Presentation/
    └── Manifest/
        └── AttendanceModuleManifest.php
```

### 5.2. Учёт рабочего времени по ТК РФ и форма № Т-13

- **Табель по отклонениям и графы Т-13:**
  - Расчёт ведётся по методу отклонений от назначенного графика (`attendance.employee_schedule_assignments` с защитой от пересечений периодов через **`EXCLUDE USING gist` по `(employee_member_id WITH =, effective_period WITH &&)`** на `DATERANGE`).
  - Длительности и интервалы хранятся строго в **целых минутах (`INT`)** — 0 `float`.
  - Закрываемый табель формирует все **графы 1..13 унифицированной формы № Т-13**.
- **Императивные нормы ТК РФ:**
  - **Ч. 1 ст. 95 ТК РФ:** сокращение продолжительности рабочего дня на **1 час** накануне нерабочих праздничных дней (4 предпраздничных дня в календаре РФ 2026).
  - **Ст. 120 ТК РФ:** нерабочие праздничные дни, приходящиеся на период ежегодного оплачиваемого отпуска **`ОТ`**, в число календарных дней отпуска не включаются и в табеле автоматически маркируются кодом **`В/26`**.
- **Юридически значимое хранение (402-ФЗ и Росархив № 236):**
  - Операция `LockAndExportT13Action` (HITL) фиксирует период, передаёт данные для рендера **`t-13.typ`** в PDF/A-2b в клетку `apps/files` (Vaulter) и ставит **Legal Hold** (`files.legal_hold.place` вне БД-транзакции по правилу `S04`).
- **8 MCP-инструментов `attendance` (4 Read / 1 Mutate / 3 HITL):**
  - *Read (4):* `attendance_get_production_calendar`, `attendance_list_work_schedules`, `attendance_get_employee_timesheet`, `attendance_preview_t13_summary`.
  - *Mutate (1):* `attendance_request_absence`.
  - *HITL (3):* `attendance_assign_work_schedule`, `attendance_record_day_override`, `attendance_lock_and_export_t13`.

---

## 6. Модуль `Commerce` (`modules/crm/Commerce`, бывш. `TenantCommerce`)

- **Пакет / Namespace / Схема БД:** `flexcrm/mod-commerce` · `FlexCrm\Modules\Commerce\` · PG 19 `commerce.*`.
- **Ключевой рефакторинг с `HEAD`:**
  1. Переименование `TenantCommerce` → `Commerce` (`ADR-N08`), схема БД `commerce.*` (`CF-06`).
  2. Удаление `TenantCommerceException` / `CommercePersistenceProblem` → единый `DomainProblem` (`ADR-N04`).
  3. Изоляция внешнего коммерческого пакета **`axiomasoft/commerz 0.1.0`** строго за **5 ACL-контрактами** (адаптерами антикоррупционного слоя в `Infrastructure/Commerz/`).

### 6.1. Структура папок и классов (`modules/crm/Commerce/src/`)

```text
modules/crm/Commerce/src/
├── Domain/
│   ├── Entities/
│   │   ├── CommercialQuote.php              # КП (commerce.quotes)
│   │   ├── QuoteLineItem.php                # Позиция КП с (vat_rate_num, vat_rate_den)
│   │   ├── CommercialOrder.php              # Заказ клиента (commerce.orders)
│   │   ├── CommercialInvoice.php            # Счёт на оплату (commerce.invoices)
│   │   └── ClientSubscription.php           # B2B-подписка (commerce.subscriptions)
│   ├── ValueObjects/
│   │   ├── RationalVatRate.php              # Пара (vat_rate_num, vat_rate_den) на shipment_tax_date
│   │   └── MoneyLineTotals.php              # Brick\Math\BigDecimal (RoundingMode::HalfUp), net + vat == gross
│   ├── Events/
│   │   ├── CommercialQuoteSyncedEvent.php   # Синхронизация позиций -> sales.deal_quote_snapshots
│   │   └── CommercialDocumentPostedEvent.php# Проведённый документ -> вертикали / iFina (Accounting)
│   └── Contracts/                           # 5 ACL-портов к axiomasoft/commerz 0.1.0 + репозитории (проектные имена)
│       ├── CommerzCatalogGateway.php        # [ACL 1/5] Поиск товаров/услуг Commerz
│       ├── CommerzPricingGateway.php        # [ACL 2/5] Прайс-листы и расчёт цен Commerz
│       ├── CommerzStockGateway.php          # [ACL 3/5] Проверка остатков/резервов Commerz
│       ├── CommerzOrderBillingGateway.php   # [ACL 4/5] Заказы и счета Commerz
│       ├── CommerzSubscriptionGateway.php   # [ACL 5/5] Подписки Commerz
│       ├── QuoteRepository.php
│       ├── OrderRepository.php
│       └── InvoiceDocumentExporter.php      # Рендер счёта Typst PDF в apps/files
├── Application/
│   ├── Actions/
│   │   ├── CreateQuoteFromDealAction.php    # MCP: commerce_create_quote_from_deal
│   │   ├── SyncDealItemsAction.php          # MCP: commerce_sync_deal_items -> CommercialQuoteSyncedEvent
│   │   ├── IssueOrderFromQuoteAction.php    # MCP: commerce_issue_order_from_quote [HITL]
│   │   ├── GenerateInvoicePdfAction.php     # MCP: commerce_generate_invoice_pdf [HITL]
│   │   ├── ManageSubscriptionAction.php     # MCP: commerce_manage_subscription [HITL]
│   │   └── AutoIssueOrderOnDealWonAction.php# Обработчик DealWonFinalized из Sales
│   ├── Queries/
│   │   ├── SearchCatalogQuery.php           # MCP: commerce_search_catalog
│   │   ├── ResolvePriceQuery.php            # MCP: commerce_resolve_price
│   │   ├── CheckStockQuery.php              # MCP: commerce_check_stock
│   │   ├── GetQuoteQuery.php                # MCP: commerce_get_quote
│   │   └── ListOrdersQuery.php              # MCP: commerce_list_orders
│   └── Services/
│       ├── TaxRateResolverService.php       # Налоговые ставки 2026 на shipment_tax_date
│       └── DealQuoteSnapshotSyncService.php
├── Infrastructure/
│   ├── Commerz/                             # 5 ACL-адаптеров над axiomasoft/commerz 0.1.0
│   │   ├── CommerzCatalogAdapter.php
│   │   ├── CommerzPricingAdapter.php
│   │   ├── CommerzStockAdapter.php
│   │   ├── CommerzOrderBillingAdapter.php
│   │   └── CommerzSubscriptionAdapter.php
│   ├── Persistence/Pg/
│   │   ├── PgQuoteRepository.php
│   │   └── PgOrderRepository.php
│   ├── Files/
│   │   └── WireInvoiceTypstExporter.php
│   ├── Outbox/
│   │   └── CommerceOutboxPublisher.php
│   └── Migrations/
└── Presentation/
    └── Manifest/
        └── CommerceModuleManifest.php
```

### 6.2. B2B КП, счета Commerz и налоговая математика РФ 2026

- **Антикоррупционный слой над `axiomasoft/commerz 0.1.0`:**
  - Домен `Commerce` не допускает протекания внутренних моделей пакета `axiomasoft/commerz` в `Sales` или `Verticals`: вся интеграция изолирована за 5 контрактами в `Domain/Contracts/` (точное разделение на 5 ACL-портов определено в `07` §1.1, конкретные имена 5 контрактов выше приведены как проектные по 5 предметным зонам из каталога операций `commerce`).
- **Налоги РФ 2026 и точная арифметика (`brick/math`, 0 `float`):**
  - Поддерживаются ставки 2026 года: **НДС `22%`** (`22/100`), расчётный НДС **`22/122`**, **УСН `5%` / `7%`**, без НДС.
  - Ставка фиксируется рациональной парой **`(vat_rate_num, vat_rate_den)`** на дату налоговой базы **`shipment_tax_date`** (защита от ретроактивного искажения исторических КП при изменении ставки).
  - Расчёт выполняется строго на **`Brick\Math\BigDecimal`** с `RoundingMode::HalfUp` и проверкой бухгалтерского тождества **`net + vat == gross`** (для многострочного распределения долей и прорации в биллинговой связке применяется метод Гамильтона из `TariffPriceCalculator`, `ADR-N22`).
- **Синхронизация со сделкой, печать счетов и интеграция с вертикалями / `iFina`:**
  - `SyncDealItemsAction` пересчитывает КП и публикует **`CommercialQuoteSyncedEvent`**, обновляющий **`sales.deal_quote_snapshots`**.
  - При переходе сделки в `won` (событие `DealWonFinalized` из `Sales` после прохождения `Workflows`) автоматически инициируется выпуск заказа/счёта и генерация печатной формы в Typst PDF через `apps/files`.
  - Проведённые первичные и коммерческие документы публикуют **`CommercialDocumentPostedEvent`** в Outbox для вертикалей (в т.ч. `Accounting` и `iFina`).
- **10 MCP-инструментов `commerce` (5 Read / 2 Mutate / 3 HITL):**
  - *Read (5):* `commerce_search_catalog`, `commerce_resolve_price`, `commerce_check_stock`, `commerce_get_quote`, `commerce_list_orders`.
  - *Mutate (2):* `commerce_create_quote_from_deal`, `commerce_sync_deal_items`.
  - *HITL (3):* `commerce_issue_order_from_quote`, `commerce_generate_invoice_pdf`, `commerce_manage_subscription`.

---

## 7. Сводная таблица модулей и закрытых коллизий

| Модуль (`modules/crm/*`) | Composer / PSR-4 | Схема БД PG 19 | MCP-тулы (R / M / H) | Ключевые закрытые коллизии (`DECISIONS.md`) |
|---|---|---|---|---|
| **`Sales`** *(бывш. `Crm`)* | `flexcrm/mod-sales` · `FlexCrm\Modules\Sales\` | `sales.*` | **22** (9 / 9 / 4) | `CF-04`, `CF-05`, `CF-06`, `CF-08`, `CF-09`, `CF-15`, `CF-17` (`kanban_rank` вынесен в `boards.board_card_positions`) |
| **`Tasks`** | `flexcrm/mod-tasks` · `FlexCrm\Modules\Tasks\` | `tasks.*` | **14** (5 / 8 / 1) | `ADR-N14`, `ADR-N15`, `CF-17`, `CF-18` (вынос `Projects`, `Boards`, `SavedViews`, `WakeupDriver`, `SmartProcesses`, `Workflows`) |
| **`Workflows` + `Automation`** | `flexcrm/mod-workflows` · `FlexCrm\Modules\Workflows\` | `workflows.*` | **12** (6 / 1 / 5): `workflows_*` (7) + `automation_*` (5) | `ADR-N25`, `CF-06` (`wf.*` и `core.automation_*` → `workflows.*`), `CF-07`/`CF-08` (`app.*` → `flexcrm.*`), regex `EntityRef` (`06` C4) |
| **`Calendar`** | `flexcrm/mod-calendar` · `FlexCrm\Modules\Calendar\` | `calendar.*` | **7** (3 / 3 / 1) | `ADR-N15`, `CF-06` (`cal.*` → `calendar.*`), `CF-18` (владеет календарём РФ), `S04` (`allowlist == []`) |
| **`Attendance`** | `flexcrm/mod-attendance` · `FlexCrm\Modules\Attendance\` | `attendance.*` | **8** (4 / 1 / 3) | `ADR-N15`, `CF-06` (`att.*` → `attendance.*`), `CF-18` (читает календарь из `Calendar`), FLS `view_medical_code` |
| **`Commerce`** *(бывш. `TenantCommerce`)* | `flexcrm/mod-commerce` · `FlexCrm\Modules\Commerce\` | `commerce.*` | **10** (5 / 2 / 3) | `ADR-N04`, `ADR-N08`, `CF-06` (`commerce.*`), 5 ACL-контрактов к `axiomasoft/commerz 0.1.0`, НДС 2026 на `BigDecimal` |
