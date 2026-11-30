# Phase 04: Core CRM, Dynamic Tasks, Approvals & Zero-DDL Smart Processes (`apps/crm`)

Use `Application/Actions/` for single-use-case `*Action` classes with `execute()` or `__invoke()` (up to 150 lines), `Application/Services/` for coordinators (up to 300 lines), and `Infrastructure/Repositories/` for SQL/PostgreSQL/Redis persistence (up to 300 lines). Inject repository interfaces from `Application/Ports/`. Keep service providers within 80 lines.

## 1. Метаданные фазы

| Поле | Значение |
|---|---|
| **ID фазы** | `Phase 04` (`P4`) |
| **Статус** | **FINALIZED — Ready for Execution (`P4.1..P4.9`)** |
| **Цель** | Реализовать бизнес-ядро макро-клетки `apps/crm` (`Crm`, `Tasks`, `DynamicProcesses`; PG 19 схемы `crm` и `tasks`, PHP `^8.6`, Laravel `^13.44`, Packman `0.1.2`, `ENABLE + FORCE RLS`): гибридные РФ-контрагенты (`crm_companies`/`_requisites`/`_bank_accounts`, не-уникальные ИНН/КПП/ОГРН `Н3`, ACL-маскируемый `DuplicateMatcher` `Н2`), контакты M2M, заявки `crm_requests`, всегда существующие `crm_leads` (`crm.lead_mode=false` + `graceful_drain`), сделки `crm_deals` (`bigint` minor + RU НДС `22/122`, `StageTransitioner` → `StateMachine::fire` `#2`), ежемесячно ко-партиционированный таймлайн `crm_timeline*` без `DEFAULT` (`TimelineWriter` `#8`, `Q29`), 1:N `crm_conversations` (`SKIP LOCKED`), аналитика и `crm_rotten_queue`, единый `WakeupDriver` (`tasks.sys_wakeups`, 36 типов, bounded worker helper), адаптер `packman-panels` `SavedViews`, задачи (DAG `WITH RECURSIVE ... CYCLE` `#1`, `assignee_id`-only `#3`, UTC-изолированный DST-safe RRULE `#4`), версионируемый DAG-движок процессов (`GraphValidator` `#20`, trigger-pinned `version_id` `#22`, `SafeExprAst` с запретом `symfony/expression-language`, кворумные согласования + OOO/`ltree` SoD, 0 авто-публикации `#23`) и **Zero-DDL Strategy C** смарт-процессы (`proc_records` + 4 статические проекции `proc_idx_{text,num,ts,uuid}`, запрет runtime DDL `#19`), REST OpenAPI 3.1 и 31 boundary-free MCP-инструмент (`crm.*`/`tasks.*`/`proc.*`/`sp.*`). |
| **Точные зависимости (`PX.Y`)** | `P4.1 ← [P3.8]`, `P4.4 ← [P3.8]`; далее по графу до `P4.9 ← [P4.3, P4.6, P4.8]`. |
| **Затрагиваемые пути** | `apps/crm`, `modules/crm/{Crm,Tasks,DynamicProcesses}`, `contracts/{crm,api/v1}`, `tools/deptrac/modules-crm.yaml`, `architecture/manifests/{modules,data-ownership,capabilities}.json`. |
| **Политика параллелизма** | Строго **`parallel = 1`** внутри монорепозитория `flexcrm`; `executor != reviewer` на каждой карточке. |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=high` or `agy (:ro git archive) · gemini-4-neon-high` *(strictly author-excluded from executors `Hydrogen` & `Sol`)* |

---

## 2. Опорные спецификации и незыблемые инварианты

- **ADRs:** [`decisions/05-crm-tasks-processes.md`](../../decisions/05-crm-tasks-processes.md) (`ADR-035..ADR-044`)
- **DDL & RLS:** [`specs/ddl/03-crm-tasks-processes.md`](../../specs/ddl/03-crm-tasks-processes.md) · [`specs/ddl/00-conventions-and-rls-templates.md`](../../specs/ddl/00-conventions-and-rls-templates.md) · [`specs/ddl/02-org-and-access.md`](../../specs/ddl/02-org-and-access.md)
- **Flows & Contracts:** [`specs/flows/03-crm-tasks-approvals-and-dms.md`](../../specs/flows/03-crm-tasks-approvals-and-dms.md) · [`specs/contracts/03-crm-tasks-processes.md`](../../specs/contracts/03-crm-tasks-processes.md)
- **Access & Safety:** [`specs/access/01-tariff-catalog-and-quotas.md`](../../specs/access/01-tariff-catalog-and-quotas.md) · [`specs/access/04-endpoint-and-mcp-authorization-matrix.md`](../../specs/access/04-endpoint-and-mcp-authorization-matrix.md) · [`specs/safety/02-domain-security-and-ai-invariants.md`](../../specs/safety/02-domain-security-and-ai-invariants.md) · [`specs/safety/04-anti-decay-ci-and-laravel-runtime.md`](../../specs/safety/04-anti-decay-ci-and-laravel-runtime.md)
- **Manifests:** [`examples/manifests/apps/crm.service.json`](../../examples/manifests/apps/crm.service.json) · [`examples/manifests/architecture/data-ownership.json`](../../examples/manifests/architecture/data-ownership.json)

### Ключевые инварианты фазы
1. **Laravel-native & PG 19:** стандартные PHP-миграции `database/migrations/*.php` (`Schema::create()` + `DB::unprepared()`), `packman.schema.auto_load_migrations = false` (`S21`), `ServiceProvider <= 80 LOC` (`W8`), 0 кросс-схемных SQL FK (`V3`), 0 сетевого/файлового I/O внутри `DB::transaction()` (`I-4`/`W4`), `ENABLE + FORCE RLS` + InitPlan на всех таблицах `crm` и `tasks` под non-superuser `crm_core_runtime`/`crm_core_worker`.
2. **Core CRM (`ADR-035..039`, `Н2`, `Н3`, `#2`, `#8`, `#39`, `#41`, `Q29`):** 0 `UNIQUE` на ИНН/КПП/ОГРН/телефоне; 3 parent `company_id`-sync триггера; `crm_entity_shares` встроен в `SELECT` RLS `crm_deals`; `crm.lead_mode=false` + `graceful_drain`; `bigint` minor + `brick/money` (RU НДС `22/122`, 0 `float`); `StageTransitioner` → `StateMachine::fire`; единый `TimelineWriter` в ежемесячные партиции без `DEFAULT`.
3. **Tasks, WakeupDriver & SavedViews (`ADR-043`, `ADR-044`, `#1..#4`, `S09`):** `tasks.sys_wakeups` с единым каноническим **36-типовым** `CHECK` (35 + `soc.ack_reminder`) + bounded `SECURITY DEFINER` хелперы (`tasks.claim_wakeup_batch_v1`, `tasks.renew_wakeup_lease_v1`, `tasks.complete_wakeup_v1`, без прямого `INSERT`/`UPDATE`/`DELETE` для `crm_core_worker`) + `LATERAL SKIP LOCKED` + `WHERE EXISTS` table lease fence + кросс-клеточный контракт `POST /internal/v1/tasks/wakeups/schedule` → `tasks.wakeup.due`; `packman-panels` `workspace_id = company_id::text` + pre-TX authorize в `delete()` и `setDefault()`; PG 19 `WITH RECURSIVE ... CYCLE` под `pg_advisory_xact_lock` (`#1`); `assignee_id`-only submit/complete/KPI (`#3`); UTC-изолированный DST-safe RRULE с PG 19 `ON CONFLICT DO SELECT` (`#4`).
4. **Dynamic & Smart Processes (`ADR-040..042`, `#19..#23`):** **Zero-DDL Strategy C** (`proc_records` JSONB + 4 статические таблицы `proc_idx_{text,num,ts,uuid}` + `AFTER DELETE` cleanup-триггеры, жёсткий бан `fld_ddl_ops`/`cst_<slug>` `#19`); 10-правильный `GraphValidator` (`#20`); `SafeExprAst` (`depth <= 8`, `nodes <= 64`, бан `symfony/expression-language`); trigger-pinned `proc_instances.version_id` (`#22`); 0 авто-публикации шаблонов (`#23`).

---

## 3. Граф и карточки задач (`P4.1 .. P4.9`)

```mermaid
flowchart LR
    P41["P4.1: Companies, Requisites, Contacts & Pipelines"] --> P42["P4.2: Requests, Leads, Deals & StageTransitioner"]
    P42 --> P43["P4.3: Timeline, Activities, Inbox & Rollups"]
    P44["P4.4: WakeupDriver & SavedViews"] --> P43
    P42 --> P45["P4.5: Tasks Core, FSM, Checklists & Timelogs"]
    P44 --> P45
    P45 --> P46["P4.6: PG19 Cycle DAG, Templates & DST RRULE"]
    P44 --> P47["P4.7: DynamicProcesses DAG, SafeAST & Approvals"]
    P45 --> P47
    P47 --> P48["P4.8: Smart Processes Zero-DDL Strategy C"]
    P43 --> P49["P4.9: REST v1, 31 MCP Tools & E2E Gate"]
    P46 --> P49
    P48 --> P49
```

| ID | Карточка задачи | Зависимости (`PX.Y`) | Executor | Independent Reviewer (`executor != reviewer`) |
|---|---|---|---|---|
| `P4.1` | [`P4.1-crm-companies-requisites-contacts-m2m-and-pipelines.md`](./P4.1-crm-companies-requisites-contacts-m2m-and-pipelines.md) | `P3.8` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` |
| `P4.2` | [`P4.2-crm-requests-optional-leads-deals-and-stage-transitioner.md`](./P4.2-crm-requests-optional-leads-deals-and-stage-transitioner.md) | `P4.1` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P4.3` | [`P4.3-crm-partitioned-timeline-activities-inbox-and-rollups.md`](./P4.3-crm-partitioned-timeline-activities-inbox-and-rollups.md) | `P4.2, P4.4` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P4.4` | [`P4.4-unified-wakeup-driver-and-packman-saved-views.md`](./P4.4-unified-wakeup-driver-and-packman-saved-views.md) | `P3.8` | `codex · gpt-6.2-sol · effort=xhigh` | `agy (:ro git archive) · gemini-4-neon-xhigh` |
| `P4.5` | [`P4.5-tasks-core-projects-sprints-fsm-checklists-and-timelogs.md`](./P4.5-tasks-core-projects-sprints-fsm-checklists-and-timelogs.md) | `P4.2, P4.4` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` |
| `P4.6` | [`P4.6-tasks-pg19-cycle-dag-templates-and-dst-rrule.md`](./P4.6-tasks-pg19-cycle-dag-templates-and-dst-rrule.md) | `P4.5` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P4.7` | [`P4.7-dynamic-processes-dag-engine-safe-ast-and-approvals.md`](./P4.7-dynamic-processes-dag-engine-safe-ast-and-approvals.md) | `P4.4, P4.5` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P4.8` | [`P4.8-smart-processes-zero-ddl-strategy-c-and-projections.md`](./P4.8-smart-processes-zero-ddl-strategy-c-and-projections.md) | `P4.7` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P4.9` | [`P4.9-crm-tasks-rest-api-mcp-contributors-and-e2e-gate.md`](./P4.9-crm-tasks-rest-api-mcp-contributors-and-e2e-gate.md) | `P4.3, P4.6, P4.8` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` |

---

## 4. Исполняемый выходной гейт фазы (Phase 04 Exit Gate)

```bash
#!/usr/bin/env bash
set -euo pipefail

: "${FLEXCRM_BASE_SHA:?FLEXCRM_BASE_SHA must be set from storage/hybrid/flexcrm/preflight-baseline.json}"
export TEST_RUN_ID="p4gate_$(date +%s)"
OUT_DIR="storage/test-evidence/${TEST_RUN_ID}"
mkdir -p "${OUT_DIR}/contracts-base"

# 1. Verify PG 19 schemas `crm` & `tasks`, RLS (V1..V8), zero vendor migration leak (S21), and Deptrac 0-baseline
tools/bin/db catalog --target=template --schemas=crm,tasks --out="${OUT_DIR}/catalog.json"
test -s "${OUT_DIR}/catalog.json"
tools/bin/db verify --catalog="${OUT_DIR}/catalog.json" --target=template --schemas=crm,tasks --json > "${OUT_DIR}/db-verify.json"
jq -e '.passed == true and .v3_cross_schema_fks == 0 and .v4_rls_violations == 0 and .v8_default_partitions == 0' "${OUT_DIR}/db-verify.json" >/dev/null
tools/bin/deptrac --cell=crm

# 2. Run full Phase 04 E2E + concurrency + negative suites under non-superuser crm_core_runtime / crm_core_worker
tools/bin/suite --cells=crm \
  --scenarios=crm-funnel,crm-dedup-rls,timeline-partitions,wakeup-saved-views,tasks-dag-rrule,approvals-safe-ast,smart-processes-strategy-c,crm-tasks-mcp-e2e \
  --json > "${OUT_DIR}/suite.json"
jq -e '.failed == 0 and .skipped == 0 and .zero_test_scenarios == 0 and .missing_scenarios == 0' "${OUT_DIR}/suite.json" >/dev/null

# 3. Extract immutable N-1 contracts via P1.7 shared helper (NEVER raw git archive or self-compare!) & verify 31 MCP descriptors
BASE_CONTRACTS_DIR="$(mktemp -d)"
trap 'rm -rf "${BASE_CONTRACTS_DIR}"' EXIT
tools/bin/extract-contracts-baseline --baseline=storage/hybrid/flexcrm/preflight-baseline.json --out="${BASE_CONTRACTS_DIR}"
tools/bin/contracts compat --base-dir="${BASE_CONTRACTS_DIR}" --cell=crm --json > "${OUT_DIR}/contracts.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0) and (.mcp_boundary_violations == 0) and (.mcp_crm_tasks_proc_sp_count == 31)' "${OUT_DIR}/contracts.json" >/dev/null
tools/bin/gate --cells=crm
```

### Definition of Done (DoD)
- Все 9 карточек `P4.1..P4.9` приняты через независимое ревью (`executor != reviewer`, `:ro` sandbox) на неизменяемом `CANDIDATE_SHA` и интегрированы `--ff-only`.
- Подтверждены все инварианты `#1..#4`, `#8`, `#19..#23`, `#39`, `#41`, `Н2`, `Н3`, `Q29`, `S09`, `S21`, `V1..V8`, `W1..W12` под `crm_core_runtime`/`crm_core_worker` с `skipped == 0`.
