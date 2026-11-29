# Contract Slice 03 — Core CRM, Tasks, Dynamic Processes, Smart Processes & Saved Views (`apps/crm-core`)

> **Owner Cell:** `apps/crm-core` (`Crm`, `Tasks`, `DynamicProcesses`, `SavedViews`; PG 19 schemas `crm`, `tasks`)
> **Related Specs:** [S03 Hub](../S03-contracts-rest-wire-events-mcp.md) · [Slice 02 Org/Access](02-org-access-and-tariffs.md) · [S01 CRM/Tasks DDL](../ddl/03-crm-tasks-processes.md) · [S02 CRM/Tasks Flows](../flows/03-crm-tasks-approvals-and-dms.md) · [ADR-035..044](../../decisions/05-crm-tasks-processes.md).

---

## 1. REST v1 API Surface (`apps/crm-core`)

All mutating endpoints enforce Laravel `FormRequest` validation, `Idempotency-Key` + RFC 8785 JCS `input_hash`, zero `float` money (`{amount_minor: string|int, currency: "RUB"}`), Tx0 `AzGuard` (`DB::transactionLevel() === 0`), Tx1 `ENABLE+FORCE RLS`, and `FieldPolicyEnforcer::projectRead()` (`JsonResource`; `Model::toArray()` banned).

### 1.1 Core CRM (`/api/v1/crm/*`)

| Method & Path | AzGuard Capability | Key Contract Rules, FSM & Error Codes |
|---|---|---|
| `GET / POST / PATCH / DELETE /api/v1/crm/companies` | `crm.company.{view,create,edit,delete}` | Non-unique INN/KPP/OGRN allowed; archive with open deals requires `crm.company.archive_with_deals` |
| `CRUD /api/v1/crm/companies/{id}/requisites` & `bank-accounts` | `crm.company.edit` | FLS governs `inn`/`kpp`/`bank_account` per active role (`accountant` RW, `sales_manager` RO) |
| `POST /api/v1/crm/companies/merge` & `POST /api/v1/crm/contacts/merge` | `crm.{entity}.{edit,delete}` | Manual merge only (Н2 bans auto-merge); >2,000 timeline refs triggers async `crm.timeline.backfill_requested` |
| `CRUD /api/v1/crm/contacts` & `POST /contacts/{id}/companies` | `crm.contact.{view,create,edit,delete}` | Class C cap `crm.contacts.max` (`null` = unlimited) via `access.consume_entity_quota_v1()` (`402 quota_exceeded`) |
| `CRUD /api/v1/crm/requests`, `POST /requests/{id}/{convert,stage}` | `crm.request.*` | Strictly via `StateMachine::fire`; `convert` creates Deal (+ Contact/Company) atomically (`crm.request.convert_direct`) |
| `CRUD /api/v1/crm/leads`, `POST /leads/{id}/convert` | `crm.lead.*` | `POST /leads` returns **`409 lead_mode_disabled`** when `crm.lead_mode = false` (`GET` remains read-only archive/drain) |
| `PUT /api/v1/crm/settings/lead-mode` | `crm.pipeline.manage` | `{mode: "enabled"\|"graceful_drain"\|"batch_convert_to_deals"}` |
| `CRUD /api/v1/crm/deals`, `POST /deals/{id}/stage` | `crm.deal.{view,create,edit,delete,move_stage}` | Class C cap `crm.deals.max` (`402 quota_exceeded`); stage moves strictly via `StageTransitioner` (`stage_scope_json`); reopen `won -> open` requires `crm.deal.reopen`, `pipeline.allow_reopen = true`, `reopen_reason`, AND `commerz_order_id IS NULL` (**`409 deal_locked_by_order`**) |
| `PUT /api/v1/crm/deals/{id}/items` & `CRUD /deals/{id}/quotes` | `crm.deal.edit` | `PUT /items` returns `409 deal_items_locked_by_synced_quote` when deal is in `synced_quote` mode (unidirectional `TenantCommerce` Quote → Deal) |
| `GET / POST /api/v1/crm/timeline`, `PATCH /timeline/{id}`, `POST /timeline/{id}/hide` | `crm.{entity}.{view,edit}` | Keyset pagination (`LIMIT 51`), `?include_related=contacts,company`; `finance_restricted` requires `crm.timeline.view_finance`; `PATCH` restricted to notes; `SocKit` forbidden from writing directly (Safety #8) |
| `CRUD /api/v1/crm/{pipelines,stages,sources,lost-reasons,activities,relations}` | `crm.pipeline.manage` / `crm.{entity}.edit` | `crm.pipelines.max` Class C cap; `crm_relations` enforces cardinality under advisory lock seed `6052` |
| `GET /api/v1/crm/conversations`, `POST /conversations/{claim-next,{id}/claim,{id}/convert}` | `crm.conversation.edit` | `claim-next` uses `FOR UPDATE SKIP LOCKED`; `{id}/claim` enforces optimistic `version` (`409 occ_version_drift`) |
| `GET /api/v1/crm/analytics/{forecast,rotten,funnel,health}` & `POST /companies/{id}/health-override` | `crm.deal.view` | `health` gated by `crm.account_health.enabled` (`403 tariff_feature_disabled`, `exemptsSuperAdmin: false`) |

### 1.2 Tasks, Approvals, Dynamic Processes, Smart Processes & Saved Views

| Method & Path | AzGuard Capability | Key Contract Rules, Strategy C & Error Codes |
|---|---|---|
| `CRUD /api/v1/tasks/{projects,stages,sprints,task-types,tasks,templates,recurrence}` | `tsk.task.*` / `tsk.project.manage` | `tasks.recurrence_dependencies_kpi` gates recurrence/dependencies/KPI; additive `member_of_group` scope (`tsk_projects.group_id`) |
| `POST /api/v1/tasks/{id}/{submit,accept,reject,complete,cancel}` | `tsk.task.{edit,accept}` | Sole mutator `StateMachine::fire` (#2). `submit`/`complete` strictly **`actor_id === task.assignee_id`** (`403 tsk_assignee_only`; `complete` requires `requires_acceptance = false`). `accept`/`reject` requires `author_id === actor_id \|\| AzGuard::has('tsk.task.accept')`; `reject` requires `reject_reason` |
| `POST / DELETE /api/v1/tasks/{id}/{coassignees,watchers,checklist,dependencies}` | `tsk.task.edit` | Caps: `tasks.max_coassignees = 20`, `tasks.max_checklist_items = 200`, `tasks.dependency_graph_max_edges = 500` (`422 quota_exceeded`); DAG cycle via `WITH RECURSIVE ... CYCLE` under advisory lock (**`422 tsk_dependency_cycle_detected`**); `checklist` toggle forbidden for `watcher` (`403`) |
| `POST /api/v1/tasks/{id}/timers/{start,stop}` & `GET /api/v1/tasks/kpi/performance` | `tsk.task.{edit,view}` | Concurrent active timer without `auto_stop_previous=true` → `409`; KPI strictly attributes to `assignee_id` |
| `CRUD /api/v1/processes/{definitions,drafts,templates}` & `POST /templates/{id}/install` | `proc.definition.{view,edit}` | Gated by `tasks.dynamic_workflows`; template install is **draft-only** (Safety #23) |
| `POST /api/v1/processes/definitions/{id}/publish` | `proc.definition.publish` | Strict SoD (`publisher !== last_editor`); `GraphValidator` enforces `nodes <= 100`, `edges <= 200`, `depth <= 30`, `fork <= 10` (**`422 wfl_graph_quota_exceeded`**); running `proc_instances` remain trigger-pinned to immutable `version_id` |
| `POST /api/v1/processes/approvals/{stepId}/{approve,reject,delegate}` | `proc.approval.{decide,delegate}` | Gated by `tasks.approvals`; `StateMachine::fire` + `effective_user_id === actor_id` + delegation cycle check (`depth <= 3`) |
| `GET /api/v1/processes/incidents` & `POST /incidents/{id}/{retry,skip,cancel}` | `proc.definition.edit` | Manual recovery of failed workflow nodes without bypassing `StateMachine::fire` |
| `CRUD /api/v1/smart-processes/entities` | `sp.entity.{create,manage}` | **Zero-DDL Strategy C** (Safety #19: writes `proc_custom_entities` + `proc_field_schemas`, ZERO runtime `CREATE TABLE`/`ALTER TABLE`!); gated by `attributes.entities.custom_create` (`0 / 5 / unlimited`) |
| `CRUD /api/v1/smart-processes/{slug}/records` & `POST /{slug}/records/{id}/stage` | `sp.<slug>.{view,create,edit,delete,move_stage}` | Synchronous typed `proc_idx_{text,num,ts,uuid}` upsert; stage transition via `StageTransitioner` |
| `GET / POST / PATCH / DELETE /api/v1/views` | `core.view.manage_shared` (for shared) | `packman-panels` `sys_saved_views` (composite `scope_key` preserved, `workspace_id = company_id::text`) + `SavedViewQueryCompiler` (pre-TX authorize on BOTH `delete()` and `setDefault()` per `P0.6`; FLS anti-oracle enforced on filter/sort) |

---

## 2. Internal Wire RPCs & Intra-Cell PHP `Contracts/`

### 2.1 Cross-Cell Wire RPCs Exposed by `apps/crm-core` (`/internal/v1/*`, `txLevel === 0`)

| Wire Endpoint (`POST`) | Operation ID | Callers | Summary Contract |
|---|---|---|---|
| `POST /internal/v1/crm/{search-entities,get-entity-summary,get-timeline,check-duplicates,get-analytics}` | `crm-core.crm.*` (Read) | `ai-gateway`, `office-files` | Tx0 AzGuard + FLS + keyset pagination; returns masked/projected DTOs |
| `POST /internal/v1/crm/{create-request,append-timeline-entry,create-activity,convert-request,convert-lead,move-deal-stage,update-deal-items,attach-quote-items,merge-entities,claim-conversation}` | `crm-core.crm.*` (Mutate) | `ai-gateway`, `comms-social` | Enforces JCS `Idempotency-Key`, `pg_try_advisory_xact_lock` (`409 command_in_progress`), `StageTransitioner` / `StateMachine::fire`, `actor_type` |
| `POST /internal/v1/crm/resolve-inbound-conversation` | `crm-core.crm.resolve_inbound_conversation` | `comms-social` (Omnichannel webhook) | Resolves inbound external contact/channel without auto-merging identities (Н2/Н3) |
| `POST /internal/v1/tasks/{create-from-template,trigger-approval-chain}` | `crm-core.tasks.*` | `ai-gateway`, verticals | Enforces template caps & `proc_versions` pinning |
| `POST /internal/v1/processes/signal-instance` | `crm-core.processes.signal_instance` | `ai-gateway`, `office-files`, webhooks | Resumes waiting workflow node idempotently (`wf1:` JCS key) |
| `POST /internal/v1/entities/exists-batch` | `crm-core.entities.exists_batch` | `office-files`, `comms-social`, `integrity_sweep_relations` | Accepts up to `500` `{entity_type, entity_id}` refs; returns `{existing_ids[], orphaned_ids[]}` |

### 2.2 Intra-Cell PHP `Contracts/` (Same DB, Deptrac Acyclic DAG — 0 Cross-Module SQL)

- `Crm\Contracts\QuoteSyncPort::attachSyncedQuoteItems()` — called by `TenantCommerce`.
- `Calendar\Contracts\MeetingPairService` ↔ `Crm\Contracts` — single PG TX creating `cal_events` + `crm_activities` + sync `TimelineWriter`.
- `DynamicProcesses\Contracts\{WorkflowRuntimePort, WorkflowSignalPort}` — `startInstance`, `cancelInstance`, `describeInstance`, `signalApprovalDecision`, `signalDomainEvent`, `signalExternalCallback`.
- `Tasks\Contracts\{TasksVerticalRegistryContract, TargetMetadataResolverContract}` & `DynamicProcesses\Contracts\DynamicProcessesVerticalRegistryContract` — vertical task types (`ext.<vertical_key>.<slug>`), blueprints & draft-only templates (`packman-modules` `mod_records`).

---

## 3. Domain Events (`crm.*`, `tsk.*`, `proc.*`, `sp.*`, `core.*`)

> **Reconciliation Note:** Workflow events standardize strictly on **`proc.*`** and Smart Process events on **`sp.<slug>.*`** (legacy draft aliases `wfl.*` and `cst.<slug>.*` are retired and never emitted).

| Prefix | Canonical Event Names | Ordering Key | Downstream Consumers |
|---|---|---|---|
| **`crm.*`** | `crm.{company,contact,request,lead,deal}.{created,updated,archived}`, `crm.{company,contact}.merged`, `crm.request.converted`, `crm.lead.converted`, `crm.deal.{stage_changed,won,lost,acl_changed,owner_changed}`, `crm.activity.{created,completed}`, `crm.record.deleted`, `crm.timeline.backfill_requested`, `crm.lead_mode.batch_convert_requested` | `crm:{entity}:{id}` | `office-files` (provision `crm_entity` drive, update `crm_entity_acl_entries`), `comms-social` (entity channel, Reverb kanban, Audit), `ai-gateway` (`KnowKit` RAG), `TenantCommerce` |
| **`tsk.*`** | `tsk.task.{created,assigned,status_changed,submitted_for_review,accepted,rejected,completed,overdue,deleted}`, `tsk.timelog.{added,updated,deleted}`, `tsk.coassignee.{added,removed}`, `tsk.dependency.{linked,unlinked}`, `tsk.recurrence.instance_created` | `tsk:task:{id}` | `Attendance` (consumes `tsk.timelog.*` strictly read-only), `comms-social` (notifications, Reverb, Audit), `ai-gateway` |
| **`proc.*`** | `proc.draft.saved`, `proc.version.published`, `proc.instance.{started,completed,cancelled}`, `proc.approval.{assigned,decided,rerouted}`, `proc.incident.opened` | `proc:inst:{id}` | `comms-social` (approval inbox Reverb & notifications, Audit), `VerticalHost` |
| **`sp.*`** | `sp.<slug>.{created,updated,stage_changed,deleted}` | `sp:{slug}:{id}` | `comms-social` (Audit, discussions), `ai-gateway` (`KnowKit` RAG) |
| **`core.*`** | `core.saved_view.{created,updated,deleted}` | `core:view:{id}` | `comms-social` (Audit) |

- **Unified 36-Type `tasks.sys_wakeups` Registry:** Zero per-module cron jobs; all 36 registered wakeup types (CRM/Tasks/Proc/Calendar/Attendance/Social incl. `soc.ack_reminder`: `crm_rotten_check`, `crm_request_sla`, `crm_timeline_partition_ensure`, `crm_relations_integrity_sweep`, `crm_analytics_rollup`, `crm_forecast_eod`, `crm_quota_reconcile`, `crm_health_override_expire`, `crm_account_health_recalc`, `tsk_recurrence_tick`, `tsk_overdue_check`, `proc_sla_timeout`, etc.) run through bounded `WakeupDriver` claim/renew/complete helpers under `crm_core_worker`.

---

## 4. Boundary-Free MCP Tool Catalog (`crm.*`, `tasks.*`, `proc.*`, `sp.*` — 31 Tools)

> **Reconciliation & Schema Notes (`L3-21`, `L3-22`, `L3-24`, `L3-33`):** MCP module prefixes standardize on 2-segment **`crm.*`**, **`tasks.*`**, **`proc.*`**, **`sp.*`** (retiring draft `tsk.*`/`wfl.*` tool prefixes). Uses unified risk taxonomy **`read | compute_metered | mutate_reversible | mutate_irreversible | external_egress`** (`confirmation_ttl_seconds <= 300`, non-null domain capability, `idempotency_required: true` on every confirmed mutation). All 5 role-pinned tools are strictly **`read`** (`pinned: false` on all mutating tools!). Every schema enforces closed typed nested objects, zero boundary fields, zero `float` money, and 152-FZ PII masking via `ai.ai_pii_map`.

### 4.1 Core CRM (`crm.*` — 15 Tools)

| Canonical Name | Wire Name | Risk Class | HITL Confirm (`<= 300s`) | AzGuard Capability & Guard |
|---|---|---|---|---|
| `crm.search_entities` | `crm_search_entities` | `read` | No (`ttl: null`) | `crm.{entity}.view` + FLS + PII mask |
| `crm.get_entity_summary` | `crm_get_entity_summary` | `read` | No (`ttl: null`) | `crm.{entity}.view` + FLS + PII mask |
| `crm.get_timeline` | `crm_get_timeline` | `read` | No (`ttl: null`) | `crm.{entity}.view` + visibility scope + PII mask |
| `crm.check_duplicates` | `crm_check_duplicates` | `read` | No (`ttl: null`) | `crm.{company\|contact}.view`; restricted matches stay opaque |
| `crm.get_analytics` | `crm_get_analytics` | `read` | No (`ttl: null`) | `crm.deal.view` (+ `crm.account_health.enabled` for health) |
| `crm.create_request` | `crm_create_request` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `crm.request.create`; `actor_type='ai_agent'`, `pinned: false` |
| `crm.append_timeline_note` | `crm_append_timeline_note` | `mutate_reversible` | **Mandatory HITL (`requires_confirmation: true`, `<= 300s`, `at1:`)** | `crm.{entity}.edit` via `TimelineWriter` (Safety #8); audited `actor_type='ai_agent'`, `idempotency_required: true` (`L3-22`) |
| `crm.create_activity` | `crm_create_activity` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `crm.{entity}.edit` (+ `MeetingPairService` for meetings) |
| `crm.convert_request` | `crm_convert_request` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `crm.request.edit` + `crm.deal.create` |
| `crm.convert_lead` | `crm_convert_lead` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `crm.lead.edit` + `crm.deal.create` |
| **`crm.move_deal_stage`** | `crm_move_deal_stage` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | **`pinned: false`** (5 pinned tools are strictly `read`!), **`required_capability: crm.deal.move_stage`** (+ `crm.deal.reopen` on `won -> open`); `StageTransitioner` (`L3-24`: retires legacy example `crm.update_deal_stage`/`crm.deal.edit`/`pinned: true`; edit-only role MUST be denied discovery & execution!) |
| `crm.update_deal_items` | `crm_update_deal_items` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `crm.deal.edit`; blocked in `synced_quote` mode |
| `crm.attach_quote_items` | `crm_attach_quote_items` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `crm.deal.edit` + `commerce.quote.view` |
| `crm.merge_entities` | `crm_merge_entities` | `mutate_irreversible` | **Mandatory Strict HITL (`<= 300s`, Н2)** | `crm.{entity}.{edit,delete}` |
| `crm.claim_conversation` | `crm_claim_conversation` | `mutate_reversible` | **Mandatory HITL (`requires_confirmation: true`, `<= 300s`, `at1:`)** | `crm.conversation.edit` (optimistic `version`, `idempotency_required: true`, single conversation claim for actor — `L3-22`) |

### 4.2 Tasks, Dynamic Processes & Smart Processes (`tasks.*`, `proc.*`, `sp.*` — 16 Tools)

| Canonical Name | Wire Name | Risk Class | HITL Confirm (`<= 300s`) | AzGuard Capability & Safety Guard |
|---|---|---|---|---|
| `tasks.search_tasks` | `tasks_search_tasks` | `read` | No (`ttl: null`) | `tsk.task.view`; `SavedViewQueryCompiler` + `member_of_group` + PII mask |
| `tasks.get_task` | `tasks_get_task` | `read` | No (`ttl: null`) | `tsk.task.view`; PII-masked `description` & `custom_data` |
| `tasks.create_task` | `tasks_create_task` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `tsk.task.create`; validates `proc_field_schemas`, status=`open` |
| `tasks.create_from_template` | `tasks_create_from_template` | `mutate_reversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `tsk.task.create`; DAG (`500`) & checklist (`200`) caps (bulk `> 5` strictly gated `#24`) |
| `tasks.toggle_checklist_item` | `tasks_toggle_checklist_item` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `tsk.task.edit`; `assignee`/`coassignee`/`author` only (`watcher` → `403`) |
| `tasks.submit_task` | `tasks_submit_task` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `tsk.task.edit`; **strictly `actor_id === assignee_id`** (#2/#3) |
| `tasks.accept_task` | `tasks_accept_task` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `tsk.task.accept` or `author_id`; KPI to `assignee_id` |
| `tasks.reject_task` | `tasks_reject_task` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `tsk.task.accept` or `author_id`; requires `reject_reason` |
| `tasks.link_dependency` | `tasks_link_dependency` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `tsk.task.edit`; cycle check + 500-edge cap (#1) |
| `proc.list_pending_approvals` | `proc_list_pending_approvals` | `read` | No (`ttl: null`) | `proc.approval.view`; strictly `effective_user_id === actor_id` |
| `proc.create_draft_from_prompt` | `proc_create_draft_from_prompt` | `mutate_reversible` | `#24-EX` *(isolated unexecuted draft only)* | `proc.definition.edit`; writes ONLY `proc_drafts` (`origin='ai_prompt'`), NEVER publishes (#20/#23) |
| `proc.submit_approval_decision` | `proc_submit_approval_decision` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `proc.approval.decide`; `StateMachine::fire` + SoD + `FOR UPDATE` |
| `proc.delegate_approval` | `proc_delegate_approval` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `proc.approval.delegate`; cycle & depth `<= 3` guard |
| `sp.search_records` | `sp_search_records` | `read` | No (`ttl: null`) | `sp.<slug>.view`; `index_state='ready'` allowlist + keyset cursor |
| `sp.create_record` | `sp_create_record` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `sp.<slug>.create`; 14 field types + sync `proc_idx_*`; 0 DDL (#19) |
| `sp.move_record_stage` | `sp_move_record_stage` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | `sp.<slug>.move_stage`; strictly `StageTransitioner` (#2/#21) |
