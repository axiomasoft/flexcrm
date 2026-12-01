# Phase 07: Полировка прикладных модулей CRM (`Sales`, `Tasks`, `Workflows + Automation`, `Calendar`, `Attendance`, `Commerce`) и 100% исполнимый MCP

> **Каталог в репозитории:** `plan-new/phases/phase-07-crm-domain-modules-polish/`
> **Верховный канон:** [`plan-new/DECISIONS.md`](../../DECISIONS.md) (`ADR-N01..N48`, `CF-01..CF-22`, `S00..S21`) · [`plan-new/domains/04-sales-tasks-workflows-automation-calendar-attendance-commerce.md`](../../domains/04-sales-tasks-workflows-automation-calendar-attendance-commerce.md) · [`plan-new/specs/S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md`](../../specs/S04-OPERATIONS-REST-WIRE-EVENTS-AND-MCP-MATRIX.md)
> **Входная точка DAG:** зелёный проход `E6.6` (завершение Phase 06: 7-контурный `Access` поверх `AzGuard`, динамические роли, 4-контурный FLS, `EntitlementSnapshot v2`, `access.acc_app_seat_assignments`, `TariffPriceCalculator`, единый `ConfirmationGate`).
> **Выходная точка DAG:** разблокировка `E9.1` (`VerticalHost SDK`, после `E7.3` и `E7.5`) и `E9.3` (`Hospitality`, после `E7.4`).

---

## 1. Цель фазы и сквозные инварианты

Phase 07 завершает приведение всех 6 прикладных бизнес-модулей клетки `apps/crm` к единому архитектурному стандарту:

1. **Единый движок операций (`ADR-N03`, `CF-05`):** 100% бизнес-сценариев реализуются строго один раз в `Application/Actions/<VerbNoun>Action::execute()` и `Application/Queries/<Get|List|SearchNoun>Query::execute()` с `#[\NoDiscard]` и атрибутами `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[RequiresPermission]`, `#[RequiresEntitlement]`. Выходные контракты `contracts/crm/{openapi.yaml,wire.json,asyncapi.yaml,mcp-tools.json}`, `architecture/manifests/crm.json` и `apps/crm/bootstrap/cache/flex_manifest.php` пересобираются `ManifestCompiler`.
2. **Жёсткий стандарт нейминга (`ADR-N08`, `ADR-N09`, `CF-02..CF-09`):**
   - 2-уровневая раскладка `modules/crm/<Module>/src/{Domain,Application,Infrastructure,Presentation}`, PSR-4 `FlexCrm\Modules\<Module>\`, Composer `flexcrm/mod-<slug>`.
   - Чистые ролевые имена контрактов в `Domain/Contracts/` без `*Port` и `*Interface`.
   - Имена MCP-тулов строго по маске `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<= 64` симв., **0 точек**).
   - Ошибки строго через `FlexChassis\Kernel\Problem\DomainProblem` (`<domain>.<snake_reason>`).
3. **PG 19 и нулевой сетевой I/O в транзакции (`S04`, `S07`, `S08`, `S09`, `CF-06..CF-08`):**
   - Схемы строго по владельцу (`sales`, `tasks`, `workflows`, `calendar`, `attendance`, `commerce`), 0 cross-schema FK, GUC строго `flexcrm.*`, 4 раздельные покоммандовые политики `RlsPolicyBuilder` с `(SELECT current_setting(...))` (`InitPlan`), листовые партиции с `REVOKE ALL` для runtime-роли.
   - 0 сетевого I/O внутри PG-транзакций (`in-tx-allowlist.json` == `[]`), внешние эффекты — через Outbox (`integration.events`, `FencedConsumer`) и Wire (`FlexCrm-*` без `X-`, бюджет `>= 201ms` / `>= 151ms`, HMAC-подпись всех 2xx/4xx/5xx).
4. **Анти-оракул, FLS, OCC и точная математика (`0` `float`):**
   - Мутации защищены OCC `If-Match: "v<int>"` (`409 version_conflict`) и идемпотентностью PG 19 `INSERT ... ON CONFLICT DO SELECT`.
   - Время в `Tasks` — целые секунды (`DurationSeconds`); время в `Attendance` — целые минуты (`WorkMinutes`); деньги и НДС 2026 в `Commerce` — `Brick\Math\BigDecimal` (`RoundingMode::HalfUp`) и рациональная пара `(vat_rate_num, vat_rate_den)`.

---

## 2. Матрица карточек Phase 07 и порядок слияния (`parallel = 1`)

> **Дисциплина интеграции (`06-REFACTORING-ROADMAP-AND-EXECUTION-DAG.md` §2):** чтобы исключить конфликты в `contracts/crm/*`, `architecture/manifests/crm.json`, `composer.lock` и `tenant-migrations.json`, ветки карточек интегрируются в `main` строго последовательно (`git merge --ff-only` неизменяемого `CANDIDATE_SHA`).

| ID | Карточка | Модули / Схемы | Зависимости | Операции (`S04` + `domains/04`) | MCP-тулы (`<=64`, 0 точек) | Исполнитель | Ревьюер (`executor != reviewer`) |
|---|---|---|---|---|---|---|---|
| **`E7.1`** | [`E7.1-sales-module-polish-pipelines-deals-timeline-async-pair-and-mcp.md`](E7.1-sales-module-polish-pipelines-deals-timeline-async-pair-and-mcp.md) | `Sales` (`sales.*`) | `E6.6` | 23 публичных + 2 внутренних (`SyncDealQuoteSnapshotAction`, `FinalizeDealWonAction`) | **22** (9R / 9M / 4H) | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| **`E7.2`** | [`E7.2-tasks-module-polish-cycle-dag-rrule-kpi-and-mcp.md`](E7.2-tasks-module-polish-cycle-dag-rrule-kpi-and-mcp.md) | `Tasks` (`tasks.*`) | `E6.6` | 15 публичных + 1 внутренний (`SpawnTasksFromEventAction`) | **14** (4R / 9M / 1H) | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| **`E7.3`** | [`E7.3-workflows-dag-approvals-and-stage-automation-robots-engine.md`](E7.3-workflows-dag-approvals-and-stage-automation-robots-engine.md) | `Workflows` + `Automation` (`workflows.*`) | `E7.1`, `E7.2` | 14 публичных + 4 внутренних (`Dispatch/Resume/Callback`) | **13** (`8` `workflows_*` + `5` `automation_*`: 6R / 2M / 5H) | `agy/gemini-4-carbon-high` | `codex/gpt-6.2-astra (high)` |
| **`E7.4`** | [`E7.4-calendar-work-calendars-and-attendance-tk-rf-t13-polish-and-mcp.md`](E7.4-calendar-work-calendars-and-attendance-tk-rf-t13-polish-and-mcp.md) | `Calendar` (`calendar.*`) + `Attendance` (`attendance.*`) | `E7.2` | `Calendar`: 13 публичных + 2 календарных (`RU_FEDERAL`); `Attendance`: 18 публичных | **31** (`13` `calendar_*` [6R/4M/3H] + `18` `attendance_*` [7R/4M/7H]) | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |
| **`E7.5`** | [`E7.5-commerce-commerz-b2b-quotes-deal-sync-and-mcp.md`](E7.5-commerce-commerz-b2b-quotes-deal-sync-and-mcp.md) | `Commerce` (`commerce.*`) | `E7.1` | 11 публичных + 1 внутренний (`AutoIssueOrderOnDealWonAction`) | **11** (5R / 2M / 4H) | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` |

> **Примечание о сверке счётчиков `S04` и `domains/04`:**
> - В `Tasks`: каноническая матрица `S04` (§1.3) закрепляет `14` MCP-инструментов `tasks_*` (4 Read + 9 Mutate включая `tasks_create_task_template` + 1 HITL `tasks_delete_task`), тогда как `projects_list` принадлежит модулю `Projects` (`E5.4`), что исключает дублирование имён и циклы DAG.
> - В `Workflows + Automation`: `S04` (§1.2) добавляет `workflows_create_draft_from_prompt` (8 тулов `workflows_*` + REST/Wire `workflows.executions.signal`), а `domains/04` (§3.1/§3.3) добавляет 5 тулов `automation_*`; оба набора объединяются в `E7.3` (итого `13` MCP-тулов).
> - В `Calendar` и `Attendance`: `S04` (§1.3) расширяет первичный список `domains/04` до полного каталога `13` (`calendar_*`) + `18` (`attendance_*`) MCP-тулов. Все карточки `E7.1..E7.5` реализуют полный надмножественный набор из `S04` + `domains/04`.

---

## 3. Критерии закрытия Phase 07 (Phase Exit Gate)

Перед переходом к Phase 08 / Phase 09 (`E9.1`, `E9.3`) на финальном коммите `E7.5` обязательны:
1. `php tools/bin/naming-lint` → exit `0` (0 `*Port`/`*Interface` в `modules/crm/{Sales,Tasks,Workflows,Calendar,Attendance,Commerce}`, 0 точек в MCP-именах, 0 `X-FlexCrm-*`, 0 `app.*` GUC).
2. `php tools/bin/manifest-compile --cell=crm --verify` → exit `0`; 100% соответствие сгенерированных `contracts/crm/{openapi.yaml,wire.json,asyncapi.yaml,mcp-tools.json}` и `architecture/manifests/crm.json`.
3. `vendor/bin/phpstan analyse --level=8` (0 новых ошибок, 0 подавлений) и `vendor/bin/deptrac analyse` (100% соблюдение DAG `Calendar -> Tasks/Attendance`, `Sales -> Workflows -> Commerce`, и изоляция `axiomasoft/commerz` за 5 ACL-контрактами в `Commerce/Infrastructure/Commerz/`).
4. `FLEXCRM_PROFILE=m1-mvp tools/bin/gate --mode=full --receipt-out=/tmp/gate-p07.json` → exit `0` (`0` skipped/incomplete в `*Test.php`, 12 шагов, все `in-tx-allowlist.json` == `[]`).
