# Architecture Decision Records — CRM Core, Tasks & Dynamic Processes (`ADR-035` – `ADR-044`)

> **Scope:** Macro-cell `apps/crm-core` (`modules/crm-core/Crm`, `modules/crm-core/Tasks`, `modules/crm-core/DynamicProcesses`, schemas `crm`, `tasks`, `access`, `commerce`) inside dedicated tenant DBs `acc_<hex>` cloned from Golden Template `template_flexcrm_vN`.
> **Canonical Convergence Baseline:** PHP `^8.6` (`>=8.4 <8.7` in shared Axioma packages), Laravel `^13.44` (upgraded from `^13.8` baseline; `dont-discover: ["*"]`, `withEvents(discover: false)`), PostgreSQL 19.0 GA (`ext` schema: `pgvector`, `ltree`, `btree_gist`, `pg_trgm`; `citext` banned; native `uuidv7()`), Redis 7 (`AOF everysec`, `noeviction`), Packman `0.1.2` (`packman.schema.auto_load_migrations = false`, Gate `S21`), Laravel PHP migrations (`database/migrations/*.php` using `Schema::create()` + `DB::unprepared()`), `ServiceProvider <= 80 LOC`, zero cross-schema SQL FKs (`V3`), zero network/file I/O inside `DB::transaction()` (`I-4`), unified 6-GUC `TenantSqlTransaction` (`flexcrm.{account_id,company_id,company_mode,visible_company_ids,actor_id,active_role_id}`) under non-superuser `crm_core_runtime` / `crm_core_worker` (`ENABLE + FORCE RLS`), Backend & API-first.
> **Related Plan Documents:** [System Architecture](../01-SYSTEM-ARCHITECTURE.md) · [Data & Tenancy](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [Access & Tariffs](../03-ACCESS-TARIFFS-AND-ROLES.md) · [CRM & Dynamic Tasks Domain](../domains/02-crm-core-and-dynamic-tasks.md) · [Phase 04 Roadmap](../phases/phase-04-crm-core-tasks-dynamic-processes/PHASE.md) · [Comms, Messenger, Feed & Audit ADRs](06-comms-messenger-feed-audit.md)

---

## Decision Index

| ADR | Topic | Primary Schemas | Safety / Platform Invariants | Target Phases |
|---|---|---|---|---|
| **[ADR-035](#adr-035-crm-intake-crm_requests-optional-crmlead_mode--false-default-graceful_drain--decoupled-1n-crm_conversations-skip-locked)** | CRM Intake (`crm_requests`), `crm.lead_mode = false`, 1:N `crm_conversations` | `crm` | `H2`, `H3`, `V3`, `T-CONC-02` | `P4.1`–`P4.3`, `P4.9`, `P6.3` |
| **[ADR-036](#adr-036-atomic-convertrequest--stagetransitioner-statemachinefire-safety-2-4-layer-stage-gates-manual-forecast-protection--multi-entity-crm_stage_history)** | Atomic `ConvertRequest`, `StageTransitioner`, 4-Layer Gates & Multi-Entity History | `crm`, `access` | `#2`, `#41`, `I-4`, `I-5`, `I-6`, `T-CONC-01/03` | `P3.3`, `P4.2`–`P4.3`, `P4.9` |
| **[ADR-037](#adr-037-hybrid-ru-counterparty-model-crm_companies-crm_company_requisites-crm_company_bank_accounts-non-unique-innkppogrnphone-per-н3-acl-masked-duplicatematcher-per-н2--split-rls-for-nullable-master-tables--crm_entity_shares)** | Hybrid RU Counterparties, Non-Unique `Н3`, Masked Dedupe `Н2`, Split RLS & Shares | `crm` | `Н2`, `Н3`, `#43`, `T-DEDUP-01`, `T-RLS-01..03` | `P3.4`, `P4.1`–`P4.2`, `P4.9` |
| **[ADR-038](#adr-038-monthly-co-partitioned-crm_timeline--crm_timeline_targets-no-default-single-write-path-timelinewriter-safety-8-q29-email-dedupe--universal-crm_relation_defscrm_relations-collate-c-2-pass-integrity-sweep)** | Co-Partitioned `crm_timeline*`, `TimelineWriter`, `Q29` & `crm_relations` (`COLLATE "C"`) | `crm` | `#8`, `Q29`, `V3`, `T-SAFE-01` | `P4.1`–`P4.3`, `P4.9`, `P6.4` |
| **[ADR-039](#adr-039-unidirectional-commerz-quote--deal-integration-manualitemssynced_quote-ru-22122-vat-locked-fx-39-exact-tie-breaking-money-allocation)** | Unidirectional `Commerz` Quote → Deal, RU `22/122` VAT, Locked FX & Allocation | `crm`, `commerce` | `#39`, `#41`, `V3`, `T-FIN-01/02` | `P0.7`, `P4.2`–`P4.3`, `P8.1`–`P8.2` |
| **[ADR-040](#adr-040-smart-processes-zero-ddl-strategy-c-jsonb--4-static-typed-projection-tables-proc_idx_textnumtsuuid-rejecting-runtime-ddl-fld_ddl_opscst_slug-preserving-golden-template--db-verify-determinism)** | Smart Processes Zero-DDL Strategy C (`proc_idx_{text,num,ts,uuid}`) | `tasks`, `org` | `#19`, `#21`, `S21`, `ChassisProductLiteralTest` | `P4.4`, `P4.6`, `P4.8`–`P4.9`, `P9.3` |
| **[ADR-041](#adr-041-bounded-json-ast-expression-evaluator-depth-8-nodes-64-hard-ban-on-symfonyexpression-language-due-to-2026-dos-cves)** | Bounded JSON AST Evaluator & Hard Ban on `symfony/expression-language` | `tasks` | `#20` (Rule #7), Zero DoS/RCE | `P1.2`, `P4.5`, `P4.9` |
| **[ADR-042](#adr-042-configurable-weighted-quorum-approvals-sequentialparallel_allparallel_anyquorum-attendance-ooo-delegation-ltree-sod-walk--db-backed-versioned-dag-engine-proc_instancesversion_id-trigger-pinned-22-temporal-trigger-seam)** | Weighted-Quorum Approvals, OOO/`ltree` SoD, DB DAG Engine & Temporal Seam | `tasks`, `office_ops` | `#2`, `#20`, `#22`, `#23`, `I-4` | `P4.5`, `P4.7`–`P4.9`, `P7.5`, `P9.2` |
| **[ADR-043](#adr-043-tasks-engine-pg-19-with-recursive--cycle-dag-dependencies-1-utc-isolated-dst-safe-rrule-4-on-conflict-do-select-assignee_id-only-submitcompletekpi-3)** | Tasks DAG (`CYCLE` `#1`), UTC-Isolated RRULE (`#4`) & `assignee_id` Guard/KPI (`#3`) | `tasks` | `#1`, `#2`, `#3`, `#4`, `I-6` | `P4.4`, `P4.7`, `P4.9`, `P9.2` |
| **[ADR-044](#adr-044-unified-wakeupdriver-taskssys_wakeups-with-expanded-check-covering-all-crmtasksproccalatt-jobs--lateral-skip-locked--where-exists-fence--packman-panels-savedviews-adapter-workspace_id--company_idtext--pre-tx-delete-authorize)** | Unified `WakeupDriver` (`sys_wakeups` Expanded CHECK) & `packman-panels` Adapter | `tasks`, `office_ops` | `I-6`, `S21`, AzGuard `Tx0`, `T-RLS-03` | `P0.6`, `P4.4`, `P4.6`, `P4.9`, `P9.1`–`P9.2` |

---

## Core Architecture Flow (`ADR-035` – `ADR-040`)

```mermaid
flowchart LR
    IN["Inbound Channels (Form/Email/Messenger/API)"] --> CONV["crm.crm_conversations (1:N, SKIP LOCKED)"]
    CONV --> REQ["crm.crm_requests (Intake & First-Response SLA)"]
    REQ -->|"Tx0 AzGuard + JCS -> Tx1 Advisory Lock + Quota"| CONV_SVC["ConvertRequest (StateMachine::fire)"]
    CONV_SVC -->|"lead_mode = false (default)"| DEAL["crm.crm_deals (manual / items / synced_quote)"]
    CONV_SVC -. "lead_mode = true (optional)" .-> LEAD["crm.crm_leads (graceful_drain on disable)"]
    LEAD -. "ConvertLead" .-> DEAL
    CMZ["commerce.b2b_*_quotes"] -->|"Unidirectional QuoteSyncPort"| DEAL
    DEAL -->|"Single Write Path #8"| TL["crm.crm_timeline* (Monthly Partitioned, No DEFAULT)"]
    SP["tasks.proc_records (JSONB) + tsk_tasks"] -->|"Sync Projection (Zero DDL #19)"| IDX["tasks.proc_idx_{text,num,ts,uuid}"]
```

---

## ADR-035: CRM Intake (`crm_requests`), Optional `crm.lead_mode = false` Default (`graceful_drain`) & Decoupled 1:N `crm_conversations` (`SKIP LOCKED`)

### Status
Accepted — Frozen for Phase 04 (`P4.1`, `P4.2`, `P4.3`, `P4.9`).

### Context
Legacy CRM designs break down at inbound commercial intake:
- Collapsing unqualified inquiries and active revenue deals into one table (Odoo `crm.lead`) pollutes pipeline forecasts and stage dwell metrics.
- Deleting unsorted entries on accept/decline (amoCRM `unsorted.delete`) destroys SLA and marketing attribution history.
- Switching lead mode off by forcibly bulk-converting open leads (Bitrix24) corrupts active revenue funnels and creates garbage deals.
- Coupling transport threads 1:1 to deals (amoCRM) breaks repeat B2B sales where one WhatsApp/Telegram/email conversation generates zero, one, or multiple deals over months.

### Decision
1. **First-Class Intake Funnel (`crm.crm_requests`):**
   - Captures all inbound demand (`intake_channel IN ('web_form','widget','email','messenger','telephony','api','internal','vertical_handoff','manual')`) with FSM `new | triage | qualified | converted | rejected | spam`, first-response SLA tracking (`sla_first_response_due_at`, `first_responded_at`, `sla_breached_at`), UTM/enrichment payloads, and partial unique `UNIQUE (company_id, intake_channel, external_ref) WHERE external_ref IS NOT NULL AND archived_at IS NULL`.
   - Enforces `chk_request_converted_fields`: `status = 'converted'` requires `converted_at IS NOT NULL` AND (`converted_lead_id IS NOT NULL` OR `converted_deal_id IS NOT NULL`).
2. **Always-Present `crm.crm_leads` with `crm.lead_mode = false` Default (`graceful_drain`):**
   - `crm.crm_leads` (FSM `open | converted | junk`) is permanently present in Golden Template DDL — zero conditional runtime DDL.
   - Controlled per company in `crm.crm_settings` (`crm.lead_mode = false` default → direct `crm_requests → crm_deals`). When disabled, `POST /api/v1/crm/leads` fails with RFC 9457 `409 lead-mode-disabled` while existing records remain readable and actionable.
   - Transitioning `true → false` defaults to **`graceful_drain`** (open leads remain convertible, exposing `open_legacy_leads_count`); optional async `batch_convert_to_deals` runs via Outbox in chunks of 50. `crm.crm_conversion_funnel_daily` preserves continuity across switches via `flow_mode IN ('direct', 'via_lead')`.
3. **Decoupled 1:N `crm.crm_conversations` with Lock-Free Contention Control:**
   - Models transport thread state (`channel_type IN ('email','chat','messenger','form','call','sms')`, `external_thread_key`, `thread_epoch`, logical `chatom_channel_id`, `match_confidence IN ('exact','fuzzy','none')`, FSM `unassigned | pending_review | assigned | linked | closed | spam`, optimistic `version`). Zero message body duplication (bodies live in `comms.chatom_omni_*` and indexed in `crm_timeline`).
   - `reopen_window_hours` (`24h` chat/messenger, `168h` email, `0h` form/call) decides whether inbound traffic reopens the active thread or spawns `thread_epoch + 1`; never auto-reopens `won`/`lost` deals.
   - Queue pull (`POST /api/v1/crm/conversations/claim-next`) executes `SELECT ... WHERE status = 'unassigned' ORDER BY priority_rank DESC, sla_due_at ASC NULLS LAST, created_at ASC FOR UPDATE SKIP LOCKED LIMIT 1` (zero lock convoy, zero double claims); direct claim (`POST /api/v1/crm/conversations/{id}/claim`) enforces optimistic `version` (`409` on conflict); round-robin locks `crm.crm_routing_cursors FOR UPDATE`.

### Real-Code Verification / Constraints
- `chatom_channel_id` is a logical UUID with zero cross-schema SQL FK to `comms` (Gate `V3`); inbound resolution occurs via Wire RPC `POST /internal/v1/crm/conversations/resolve_inbound` honoring `Н2` (no auto-merge) and `Н3` (non-unique phone/email → `needs_disambiguation`).
- Standard Laravel migration (`Schema::create()` + `DB::unprepared()` for partial unique indexes & `ENABLE + FORCE RLS` under `crm_core_runtime`); `FormRequest` + `JsonResource` on REST v1.
- Mandatory Phase 04 PCNTL test `T-CONC-02`: 10 concurrent workers pulling 5 unassigned conversations yield strictly 5 unique winners + 5× `204`; 2 workers direct-claiming the same ID yield `200` + `409`.

### Rejected Alternatives
- Merging leads and deals into a single table (Odoo `crm.lead` — pollutes revenue analytics).
- Conditional DDL creating/dropping `crm_leads` on mode toggle (breaks Golden Template determinism and `tools/bin/db verify`).
- Bitrix24 destructive mass auto-conversion when turning off lead mode.
- 1:1 thread↔deal binding or duplicating message bodies inside `crm_conversations`.

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`modules/crm-core/Crm`, schema `crm`); Wire counterparty `apps/comms-social` (`Omnichannel`).
- **Phases:** `P4.1`, `P4.2`, `P4.3`, `P4.9`, `P6.3`.

---

## ADR-036: Atomic `ConvertRequest` & `StageTransitioner` (`StateMachine::fire` Safety #2, 4-Layer Stage Gates, Manual Forecast Protection & Multi-Entity `crm_stage_history`)

### Status
Accepted — Frozen for Phase 04 (`P4.2`, `P4.3`, `P4.9`).

### Context
Two-pass non-atomic conversions (HubSpot) orphan contacts/companies when partial retries fail; direct `UPDATE stage_id` bypasses required-field gates and audit history; Salesforce silently overwrites manually adjusted win probability and forecast categories during stage moves; and R05's initial `crm_stage_history` DDL bound strictly to `deal_id`, contradicting `via_lead` conversion analytics and request/lead SLA dwell tracking.

### Decision
1. **3-Phase Atomic `ConvertRequest` / `ConvertLead` Pipeline:**
   - **Tx0 (`DB::transactionLevel() === 0`):** Run `AzGuard::authorize()` (`crm.request.edit` + `crm.deal.create`), read local Ed25519-signed `EntitlementSnapshot` (`org.org_entitlement_cache`), and compute RFC 8785 JCS `input_hash varchar(96)` (`jcs-sha256:...` with UTF-16BE key sort per `I-5`).
   - **Tx1 (`TenantSqlTransaction`, 0 network/file I/O per `I-4`):**
     1. Acquire 64-bit PgBouncer-safe `pg_try_advisory_xact_lock(crm.advisory_key('convert_req', $requestId))` where `crm.advisory_key(ns, key)` returns `('x' || substr(md5(ns || ':' || key), 1, 16))::bit(64)::bigint` (contention → `409 command_in_progress`).
     2. Check/persist `crm.crm_idempotency_keys` (`UQ(company_id, command_scope, idempotency_key)`).
     3. Enforce Class C quotas (`crm.deals.max`, `crm.contacts.max`, `crm.pipelines.max`) atomically against unified `access.acc_quota_counters` (reconciling R05's local `crm_quota_counters`) via PG 19 `INSERT ... ON CONFLICT (company_id, metric_key) DO SELECT FOR UPDATE` (`DB::selectOne(..., useReadPdo: false)` → `402 quota_exceeded` on breach).
     4. Create/link company/contact (`crm_contact_company` via PG 19 `ON CONFLICT DO SELECT`), create deal/lead, transition request status via `StateMachine::fire`, append `crm_stage_history` + `TimelineWriter`, and enqueue `crm.request.converted` into `integration.carrier_outbox`.
   - **Tx2 (Async Outbox):** Provision `Vaulter` entity drive (`profile = 'crm_entity'`), bind `comms.msg_entity_channels`, and run `crm.timeline.backfill_targets` if inherited targets exceed 200.
2. **Single Write Path `StageTransitioner` → `StateMachine::fire` (Safety #2):**
   - Sole legal mutator of `stage_id` and `status` across `crm_requests`, `crm_leads`, and `crm_deals` (enforced by `SingleWritePathTest` + PHPStan `ast-facts`). Always locks target entity `FOR UPDATE` first and checks optimistic `version` (`409 stale-version`).
   - Enforces **4-Layer `gate_config`**: (1) Pipeline transition topology (`free | sequential_forward | strict_graph` + `allowed_next_stage_ids`); (2) Required fields & record preconditions; (3) Blocking approval/workflow gate (`pending_gate_stage_id`); (4) Terminal & reopen guards (`lost` requires `lost_reason_id`; `won → open` requires `crm.deal.reopen`, `pipeline.allow_reopen = true`, `reopen_reason`, AND **`commerz_order_id IS NULL`** → `409 deal-locked-by-order`, protecting finalized orders & FX snapshots `#41`).
3. **Manual Forecast & Probability Protection:**
   - `crm_deals` persists `probability_is_manual` and `forecast_is_manual`. On `open → open` stage moves, `StageTransitioner` copies stage defaults ONLY when the respective manual flag is `false`. Terminal moves (`won` → `100 / closed_won`, `lost` → `0 / omitted`) unconditionally override.
4. **Multi-Entity Immutable `crm.crm_stage_history`:**
   - Generalized to `(entity_type IN ('request','lead','deal'), entity_id uuid)` (resolving R05's deals-only FK conflict), with partial unique `UNIQUE (company_id, entity_type, entity_id) WHERE exited_at IS NULL` and monotonic `exited_at = GREATEST(clock_timestamp(), prev.entered_at)` guaranteeing `dwell_time_seconds >= 0`.

### Real-Code Verification / Constraints
- Verified `axiomasoft/azguard` `StorageReadSession.php` throws `invalid_configuration.authority_transaction` inside open transactions — mandating Tx0 authorization (`DB::transactionLevel() === 0`) + `access.acc_epoch_fence` verification inside Tx1 (no second read-only connection, avoiding PgBouncer deadlocks).
- Verified `axiomasoft/tariffler` `CoverageDecision::$limitMinor` is `?string` (not `int`), requiring exact `bccomp`/int64 conversion (`null` = unlimited).
- Verified Laravel `>= 13.44` `DB::selectOne(..., useReadPdo: false)` prevents read-replica routing for PG 19 `ON CONFLICT DO SELECT FOR UPDATE`.
- Mandatory tests: `T-CONC-01` (double convert race), `T-CONC-03` (5-worker Class C quota race at 998/1,000), `T-SAFE-01`, `T-AUTH-01`.

### Rejected Alternatives
- 32-bit `hashtext()` advisory keys (collision probability `1.16e-04` at N=1,000 vs `2.71e-14` for 64-bit MD5 slice).
- Session-scoped `pg_advisory_lock` (banned under PgBouncer transaction pooling `I-6`).
- `COUNT(*)` over 500k deals for quota checks (full scan + race condition).
- UTF-8 key sort for JCS (violates RFC 8785 UTF-16BE canonicalization).
- Deals-only `crm_stage_history` (breaks `via_lead` funnel metrics) and silent overwrites of manual forecasts.

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Crm`, `AccessControl`, schemas `crm`, `access`), async Tx2 consumers in `apps/office-files` & `apps/comms-social`.
- **Phases:** `P3.3`, `P4.2`, `P4.3`, `P4.9`.

---

## ADR-037: Hybrid RU Counterparty Model (`crm_companies`, `crm_company_requisites`, `crm_company_bank_accounts`, Non-Unique INN/KPP/OGRN/Phone per Н3, ACL-Masked `DuplicateMatcher` per Н2) & Split RLS for Nullable Master Tables + `crm_entity_shares`

### Status
Accepted — Frozen for Phase 04 (`P4.1`, `P4.2`, `P4.9`).

### Context
Russian B2B counterparties frequently share a 10-digit INN across multiple branches with distinct 9-digit KPPs (including uppercase Latin `A-Z` in positions 5–6 per FNS SPPUNO), hold multiple multi-currency bank accounts and EDO IDs, and share switchboard phones/emails (`Н3`). Pure JSONB requisites fail indexing/validation, while flat single-table models fail multi-branch legal profiles. Meanwhile, ACL-blind duplicate scanners leak restricted PII (EspoCRM flaw), naive `FOR ALL` RLS on nullable-`company_id` template tables lets subsidiaries mutate account-wide masters, and PG `MATCH SIMPLE` composite FKs silently skip `NULL` company checks.

### Decision
1. **Hybrid 3-Table RU Counterparty Schema + Attributed M2M Channels:**
   - `crm.crm_companies`: primary indexed search attributes (`entity_kind IN ('rf_org','rf_ip','foreign','individual','other')`, `inn`, `kpp`, `ogrn`, `domain_root`, `primary_phone`, `primary_email`), client holding tree (`parent_company_id`, `root_company_id`, `hierarchy_path ext.ltree`), `is_holding_master` (`CHECK ((is_holding_master AND company_id IS NULL) OR (NOT is_holding_master AND company_id IS NOT NULL))`), local denormalized `owner_department_id` (0 cross-schema JOIN to `org`).
   - `crm.crm_company_requisites`: multiple legal presets (`rf_org | rf_ip | foreign`), RU 2026 tax regimes (`osno|usn_22|usn_10|usn_7|usn_5|usn_exempt|npd|ausn|foreign`), `default_vat_rate_code`, EDO (`2BM`/`2BE`/`2MH`), FIAS/GAR JSONB addresses (zero OSM/ODbL per Safety `#43`), signer fields, partial unique primary requisite per company.
   - `crm.crm_company_bank_accounts`: `bik(9)`, `corr_account(20)`, `settlement_account(34)`, `iban`, `swift_bic`, partial unique primary per `(requisite_id, currency)`.
   - Attributed M2M `crm.crm_contact_company` (`role_label`, `is_primary`, tenure dates) + normalized `crm.crm_contact_channels` with covering `INDEX (company_id, channel_type, normalized_value) INCLUDE (owner_type, owner_id, is_primary)` (`< 2 ms` Index-Only Scan at 2M contacts).
2. **Strict Non-Uniqueness (`Н3`) & Domain Checksums:**
   - **Zero global `UNIQUE`** on `inn`, `kpp`, `ogrn`, `primary_phone`, `primary_email`, or `crm_contact_channels.normalized_value` (unique only within one owner card). Domain enforces RF INN (10/12 checksum), OGRN/OGRNIP checksum, and KPP regex `^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$`.
3. **ACL-Masked Multi-Leg `DuplicateMatcher` & Manual Merge (`Н2`):**
   - Scans within `company_id`: Exact B-tree leg (`inn`, `inn+kpp`, `ogrn`, `domain_root`, `crm_contact_channels`) + `pg_trgm` GIN leg (`normalized_name` / `normalized_full_name`, `fastupdate = on, gin_pending_list_limit = 512`, PG 19 `autovacuum_parallel_workers = 2`, `similarity_threshold = 0.45`).
   - Partitions hits via `Visibility::visibleTo()`: invisible records return masked `{visibility: "restricted", match_score, matched_signals, owner_department_name}` with **0 PII and 0 `entity_id`**. Policies: `warn` (default) | `block` (`>= 80` → `409`) | `allow`.
   - **Zero auto-merge (`Н2`):** Manual `EntityMergeService` locks `LEAST(survivor_id, victim_id) → GREATEST(...)` (deadlock-free), snapshots both records into append-only `crm.crm_merge_audit`, soft-redirects `merged_into_id`, and emits `crm.{company,contact}.merged` (re-binding `Vaulter` drives).
4. **Split RLS on Nullable Master Tables, Parent-Sync Triggers & `crm_entity_shares`:**
   - On nullable-`company_id` master/template tables (`crm_sources`, `crm_lost_reasons`, `crm_pipelines`, `crm_stages`, `crm_companies`, `crm_company_requisites`, `crm_company_bank_accounts`): `FOR SELECT` permits `company_id IS NULL OR company_id = ANY(visible_company_ids)`; `FOR INSERT / UPDATE / DELETE` restrict `crm_core_runtime` strictly to `company_id = current_company_id`, permitting `company_id IS NULL` mutations ONLY via `company_mode = 'system'` (maintenance/migrator or audited holding-admin policy).
   - `BEFORE INSERT OR UPDATE` triggers (`trg_crm_stages_company_sync`, `trg_crm_company_requisites_company_sync`, `trg_crm_company_bank_accounts_company_sync`) raise `23514` if child `company_id IS DISTINCT FROM parent.company_id` (closing PG `MATCH SIMPLE` NULL bypass).
   - `crm.crm_entity_shares(owner_company_id, shared_with_company_id, entity_type IN ('company','contact','deal'), entity_id, access_level IN ('read','collaborate'), expires_at)` is evaluated inside `SELECT` RLS on `crm_deals`, `crm_companies`, and `crm_contacts` when holding sharing is enabled.
   - Tx0 `ScopeCompiler` always emits explicit leading `company_id`, salts Redis scope cache (60s) with `active_role_id`, and sets `SET LOCAL plan_cache_mode = force_custom_plan` for `= ANY($1::uuid[])` + PG 19 `pg_plan_advice`/`pg_stash_advice` (0 Seq Scan on 500k deals).

### Real-Code Verification / Constraints
- Direct inspection of `~/projects/packages/azguard` confirmed exact API method names are `AccessPredicate::deny()` and `AccessPredicate::all(...)` (NOT `denyAll()` / `and()` from R05 draft), and SQL query filtering MUST live on `FiltersAccessQueries` (not `FiltersQueries::contextsCovering()`).
- Closed two R05 DDL gaps: added parent-sync triggers for `crm_company_requisites` & `crm_company_bank_accounts`, and added the `crm_entity_shares` read predicate onto `crm_deals` RLS.
- Standardized department resolution across `Crm` and `Tasks` on deterministic N:M order (`explicit → is_primary → ambiguous_dept_policy`).
- Mandatory tests: `T-DEDUP-01` (Latin KPP `7707AZ001`, duplicate phone `201`, masked restricted hit), `T-RLS-01/02/03` (p95 `< 150 ms` on 500k deals, InitPlan + Index Cond, 0 Seq Scan).

### Rejected Alternatives
- Global `UNIQUE(inn)` or `UNIQUE(phone)` (breaks multi-branch RF orgs and shared numbers, violating `Н3`).
- Flat single-table companies or unvalidated pure JSONB requisites.
- GiST trgm (false positives at 2M rows) or `btree_gin` (not in base PG extension allowlist).
- Unified `FOR ALL` RLS on nullable template tables or `MATCH SIMPLE` composite FKs.
- Auto-merging detected duplicates (`Н2`) or importing OSM/ODbL address datasets (`#43`).

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Crm`, `OrgStructure`, `AccessControl`), `apps/office-files` (merge drive re-bind).
- **Phases:** `P3.4`, `P4.1`, `P4.2`, `P4.9`.

---

## ADR-038: Monthly Co-Partitioned `crm_timeline` / `crm_timeline_targets` (NO `DEFAULT`, Single Write Path `TimelineWriter` Safety #8, Q29 Email Dedupe) & Universal `crm_relation_defs`/`crm_relations` (`COLLATE "C"`, 2-Pass Integrity Sweep)

### Status
Accepted — Frozen for Phase 04 (`P4.1`, `P4.2`, `P4.3`, `P4.9`).

### Context
Activity timelines scale to 50M–200M rows per enterprise tenant DB. Partitioning by `id` defeats partition pruning on backdated/imported email threads; a `DEFAULT` partition blocks non-blocking `DETACH PARTITION CONCURRENTLY`; post-`LIMIT` ACL filtering produces "short-page" UI defects; allowing `SocKit` or external modules to write directly into `crm_timeline` compromises auditability and cell isolation (`#8`); and polymorphic relation tables suffer locale-dependent B-tree collation drift and dangling references after merges or hard purges.

### Decision
1. **Monthly Co-Partitioned `crm.crm_timeline` & `crm.crm_timeline_targets` (NO `DEFAULT`):**
   - Both partitioned `BY RANGE (occurred_at)` with **zero `DEFAULT` partition** and PG 19 native `DEFAULT uuidv7()` (reducing FPI by 99.93%, WAL by 17%, and index footprint by 23% vs UUIDv4).
   - Factory `crm.ensure_timeline_partition(p_month date)` (triggered proactively via `WakeupDriver` `crm_timeline_partition_ensure`, maintaining `>= 3` future monthly partitions) creates child pairs `crm_timeline_yYYYYmMM` / `crm_timeline_targets_yYYYYmMM` and enables `ENABLE + FORCE RLS` directly on each child partition.
   - Online retention is frozen at **36 months**; cold archival exports detached partitions to Zero-AGPL S3 Parquet/zstd manifest before `DROP TABLE`. Detach runs strictly outside transactions in order `crm_timeline_targets_yYYYYmMM → crm_timeline_yYYYYmMM` via `DETACH PARTITION CONCURRENTLY` (enterprise accounts >200M rows omit the cross-partition FK, relying on `TimelineWriter` to avoid even transient `SHARE` locks).
2. **Bounded Top-K Roll-Up Without Short Pages:**
   - `crm_timeline_targets` denormalizes `(visibility_scope, author_id, is_hidden)` with covering index `(company_id, entity_type, entity_id, occurred_at DESC, timeline_id DESC) INCLUDE (visibility_scope, author_id) WHERE is_hidden = false`.
   - Tx0 `ScopeCompiler` passes `$allowed_scopes` (`finance_restricted` requires `crm.timeline.view_finance`, `private_author` restricts `author_id = actor_id`) into pre-`LIMIT` `LATERAL` Top-K queries (`LIMIT 51` keyset cursor; p95 `< 50 ms` at 50M rows, `< 150 ms` at 200M rows).
3. **Single Write Path `TimelineWriter` (Safety #8) & Q29 Email Dedupe:**
   - `TimelineWriter` is the sole permitted writer to `crm_timeline*` (enforced by `SingleWritePathTest` + PHPStan `ast-facts` + zero DB grants to `comms_social_runtime`). Notes (`is_editable = true`, the only editable entry type) and `MeetingPairService` activities write synchronously in domain TX; cross-module/cell events (`comms.message.posted`, `tsk.*`, `vaulter.*`, `proc.*`) enter asynchronously via `FencedConsumer` (`UNIQUE (company_id, source_event_id, occurred_at) WHERE source_event_id IS NOT NULL`).
   - **Bookmark `Q29`:** `crm.crm_activities` enforces partial unique `UNIQUE (company_id, (email_meta->>'message_id')) WHERE activity_type = 'email' AND email_meta->>'message_id' IS NOT NULL AND archived_at IS NULL` preventing duplicate email ingestion across retries and CC fan-out.
4. **Universal Relation Registry (`crm.crm_relation_defs` & `crm.crm_relations`):**
   - `crm_relation_defs` defines permitted typed directional/symmetric edges and cardinality limits; `crm_relations` stores edges with **`COLLATE "C"`** on `source_type`, `relation_type`, and `target_type` (byte-order determinism across glibc/ICU locale changes and PG 19 upgrades), `chk_relations_no_self`, and partial unique `(company_id, source_type, source_id, relation_type, target_type, target_id) WHERE archived_at IS NULL`.
   - **2-Pass Integrity Sweep:** Pass 1 synchronously soft-archives edges on same-module delete + Outbox `crm.record.deleted` fan-out; Pass 2 runs weekly via `WakeupDriver` (`crm_relations_integrity_sweep`, 1,000 rows/batch) to verify target existence and archive orphans without long locks.

### Real-Code Verification / Constraints
- Verified `apps/comms-social` has zero Composer dependency on `apps/crm-core` and zero `GRANT` on schema `crm` (paired with `ADR-051`'s read-only `social.activity_stream_entries` preserving Safety `#8`).
- PG 19 GA omitted `ALTER TABLE ... MERGE/SPLIT PARTITIONS` — reinforcing strict pre-allocated monthly partitions without `DEFAULT`.
- Mandatory tests: `T-SAFE-01`, `T-RLS-03`, `Q29` duplicate email ingestion test, and `DETACH PARTITION CONCURRENTLY` smoke check.

### Rejected Alternatives
- `DEFAULT` partition (blocks `DETACH CONCURRENTLY`).
- `PARTITION BY RANGE (id)` (breaks range pruning on backdated emails).
- App-node PHP UUIDv7 generation (clock skew degrades B-tree insert locality).
- Post-`LIMIT` ACL filtering (causes short pages).
- Direct writes into `crm_timeline` from `SocKit` or `Chatom` (violates `#8`).
- Default ICU collation on polymorphic relation type strings.

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Crm`), async Outbox producers in `apps/comms-social` & `apps/office-files`.
- **Phases:** `P4.1`, `P4.2`, `P4.3`, `P4.9`, `P6.4`.

---

## ADR-039: Unidirectional `Commerz` Quote → Deal Integration (`manual|items|synced_quote`, RU 22/122 VAT, Locked FX `#39`, Exact Tie-Breaking Money Allocation)

### Status
Accepted — Frozen for Phase 00 (`P0.7`), Phase 04 (`P4.2`, `P4.3`) & Phase 08 (`P8.1`, `P8.2`).

### Context
Bidirectional quote↔deal synchronization (Salesforce) causes trigger loops and race conflicts; hard pricebook coupling breaks tenants running CRM without the paid `app:tenant_commerce` slot; PHP `float` arithmetic or approximating Russia's 2026 22% VAT (425-ФЗ) as `18.03%` creates a 278.69 RUB discrepancy on a 10M RUB contract (triggering FNS VAT deduction rejection); and mutating FX rates after deal close corrupts closed revenue accounting.

### Decision
1. **3 Deal Amount Modes (`crm_deals.amount_mode`):**
   - `manual`: top-level deal amount managed manually (zero line items required).
   - `items`: standalone line items in `crm.crm_deal_items` (`product_ref IS NULL` allowed — works without `app:tenant_commerce`).
   - `synced_quote`: driven exclusively by one active synced Commerz quote (`CHECK (amount_mode <> 'synced_quote' OR primary_quote_id IS NOT NULL)`). Direct `PUT /api/v1/crm/deals/{id}/items` returns `409 deal-items-locked-by-synced-quote`.
2. **Strictly Unidirectional `Commerz` Quote → Deal Sync (0 Cross-Schema FKs):**
   - `TenantCommerce` (`schema commerce`) pushes priced/locked quote snapshots into `Crm` via intra-cell PHP port `Crm\Contracts\QuoteSyncPort::attachSyncedQuoteItems()` or Wire RPC `crm-core.crm.attach_quote_items`.
   - `crm.crm_deal_quotes` (and host `commerce.tcom_deal_quote_links`) track 1:N quote versions per deal with partial unique `UNIQUE (company_id, deal_id) WHERE is_synced = true`, storing `(quote_kind, commerz_quote_id)` to map Commerz's 3-table B2B quote pipeline (`b2b_quote_requests`, `b2b_staged_quotes`, `b2b_negotiated_quotes`). `Crm` implements Commerz `CustomerDirectory` and optional `SellableProvider` (`variant:<uuid>`).
3. **Zero-`float` Money Math (Safety `#39`) & RU 2026 VAT Matrix (425-ФЗ, Decree #1137):**
   - All money math uses `brick/money ^0.15` (`DefaultContext`, `RoundingMode::HALF_UP`) + `brick/math ^1.0` / `bcmath` over integer minor units (`bigint`). Zero `float` permitted in money/discount/FX code (enforced by PHPStan).
   - Exact rational included-VAT extraction: `vat_22` = `22/122` (`10,000,000.00 RUB → 1,803,278.69 RUB` exact), `vat_10` = `10/110`, USN `vat_7` = `7/107`, `vat_5` = `5/105`, `vat_0` = `0`, `no_vat` = `0` (line-level rounding per RF Decree #1137). Mutually exclusive discounts (`none | percent [bps 0..10000] | fixed`) enforced by PG `CHECK`; `line_net_minor + line_tax_minor = line_total_minor` enforced by `CHECK`.
4. **Exact Tie-Breaking Money Allocation:**
   - Document-level fixed discounts allocate across lines via `MoneyAllocator` (`brick/money ^0.15` `AllocationMode::FloorToLargestRemainder`), breaking equal remainders deterministically by **`(remainder DESC, sort_order ASC)`** so `SUM(allocated_doc_disc_minor) === doc_discount_minor` across every cart.
5. **Immutable FX Snapshot Lock (`#41`):**
   - `crm_deals` stores `(currency, base_currency, fx_rate numeric(18,8), fx_rate_source, fx_rate_as_of, amount_base_minor, fx_snapshot_locked)` alongside `commerce.tcom_order_fx_snapshots`. Transitioning to `won`/`lost` or converting a quote to an order permanently locks `fx_snapshot_locked = true`.

### Real-Code Verification / Constraints
Direct source inspection of `~/projects/packages/commerz` and `brick/money ^0.15` surfaced **4 mandatory reconciliations** frozen in this ADR:
1. **`brick/math` Conflict:** `commerz/composer.json` currently pins `"brick/math": "^0.14.2 || ^0.15 || ^0.16 || ^0.17"` → **Upstream PR `P0.7`** bumps `commerz` to `brick/math ^1.0` for unified resolution in `apps/crm-core`.
2. **3-Table B2B Quote Reality:** Commerz splits B2B quotes into `b2b_quote_requests`, `b2b_staged_quotes`, `b2b_negotiated_quotes` with JSONB `priced_lines`/`locked_lines` (no relational line UUID table) and `NegotiatedQuoteStatus` values `sent | renegotiation_requested | converted | expired | rejected | superseded` (NO `accepted`/`declined`) → `crm_deal_quotes` stores `(quote_kind, commerz_quote_id)` with aligned status enum and deterministic JSONB line mapping.
3. **SellableRef Format:** Verified real `SellableProvider::key()` format is `variant:<uuid>` (NOT `cmz:variant:<uuid>`).
4. **Exact Allocation Tie-Breaker:** Verified `FloorToLargestRemainderStrategy::prioritizeIndices()` sorts by `$remainders[$b]->compareTo($remainders[$a]) ?: $a <=> $b` — i.e. **`(remainder DESC, sort_order ASC)`** (NOT `w_i DESC` as drafted in R05).
- Mandatory tests: `T-FIN-01` (10k property-based carts + `10M × 22/122 = 1,803,278.69` golden vector + 0 `float` PHPStan gate), `T-FIN-02`.

### Rejected Alternatives
- Bidirectional Quote ↔ Deal synchronization (trigger loops and split-brain totals).
- Hard single-pricebook requirement (blocks standalone CRM).
- Cross-schema SQL FK to `commerce.cmz_*` (violates `V3`).
- `float`/`double`, `AutoContext` (throws on `allocate()`), or approximate `18.03%` VAT.
- Mutable post-close FX rates (`#41`).

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Crm`, `TenantCommerce`, schemas `crm`, `commerce`), upstream `commerz`.
- **Phases:** `P0.7`, `P4.2`, `P4.3`, `P4.9`, `P8.1`, `P8.2`.

---

## ADR-040: Smart Processes Zero-DDL Strategy C (JSONB + 4 Static Typed Projection Tables `proc_idx_{text,num,ts,uuid}`; Rejecting Runtime DDL `fld_ddl_ops`/`cst_<slug>`, Preserving Golden Template & `db verify` Determinism)

### Status
Accepted — Frozen for Phase 04 (`P4.4`, `P4.6`, `P4.8`, `P4.9`).

### Context
FlexCRM's Smart Processes and extensible task types require tenant-defined custom entities and 14 strict field types (`string`, `text`, `integer`, `decimal`, `money_minor`, `boolean`, `date`, `timestamptz`, `enum`, `multi_enum`, `user_ref`, `dept_ref`, `entity_ref`, `file_ref`) with indexed filtering, sorting, uniqueness, and trigram search across 5,000 dedicated tenant DBs. Generating dynamic runtime tables (`cst_<slug>` via `fld_ddl_ops`) causes `ACCESS EXCLUSIVE` FIFO lock queues under PgBouncer transaction pooling, bloats `pg_class`/`pg_attribute` (+700/+4,600 rows per DB; 250k dynamic `ALTER`s across fleet), and destroys Golden Template equivalence and `tools/bin/db verify`. Pure JSONB with dynamic expression indexes collapses planner latency (403 indexes on 1 table, 18–30 ms planning overhead, ignored in generic plans).

### Decision
1. **Zero-DDL Strategy C Storage Engine (`schema tasks`):**
   - **Metadata:** `tasks.proc_field_schemas`, `tasks.proc_field_defs` (`index_state IN ('none','backfilling','ready','dropping')`, CHECK constraints forbidding `is_unique` on `text|multi_enum|boolean|money_minor|dept_ref|file_ref`, forbidding `is_indexed` on `text`, restricting `is_trgm_indexed` to `string`, enforcing `is_unique => is_indexed`), `tasks.proc_custom_entities`, `tasks.proc_entity_stages`.
   - **Canonical JSONB Documents:** `tasks.proc_records` (`proc_entity_records` in R06; stores canonical `data jsonb`, `stage_id`, `is_locked`, `active_proc_inst_id`) and `tasks.tsk_tasks.custom_data jsonb`.
   - **4 Static Typed Index Projection Tables** (synchronized atomically inside the same write TX for `ready`/`backfilling` fields; backfilled asynchronously in batches via `WakeupDriver` `sp_field_index_backfill` when indexing is toggled on):
     1. `tasks.proc_idx_text`: `(company_id, owner_kind IN ('task','sp_record'), owner_id, field_id, value_ord)` + `scope_id`, `val_norm text (<=255)`, `is_unique`, `is_trgm_indexed`; B-tree `text_pattern_ops`, partial unique `WHERE is_unique`, partial GIN `gin_trgm_ops WHERE is_trgm_indexed`.
     2. `tasks.proc_idx_num`: `val_num numeric(24,4)`, `val_meta text` (ISO currency for `money_minor`); covers `integer`, `decimal`, `money_minor`, `boolean (0/1)`.
     3. `tasks.proc_idx_ts`: `val_ts timestamptz` (`date` normalized to UTC `00:00:00Z`).
     4. `tasks.proc_idx_uuid`: `val_uuid uuid`, `val_kind text`; covers `user_ref`, `dept_ref`, `entity_ref`, `file_ref` (cap 20 refs/field).
2. **O(1) Catalog Guarantee, Orphan Cleanup & Escape Hatches:**
   - **O(1) PG 19 Catalog Footprint:** Strictly 5 static tables / 18 indexes (~22–31 `pg_class` rows) regardless of whether a tenant defines 5 or 500 Smart Processes. Modeled p95 at 1M records: `22–65 ms` (`< 150 ms` SLO).
   - **Orphan Projection Purge:** `AFTER DELETE` triggers on `tasks.tsk_tasks` and `tasks.proc_records` delete associated rows from all 4 `proc_idx_*` tables during physical purge / 152-ФЗ erasure.
   - **Zero-DDL Escape Hatches:** L1 static `proc_entity_stage_stats` rollup if any entity exceeds 1M rows or 7-day p95 `> 150 ms`; L2 read-only `sp_olap` analytical schema at `> 2M` rows/entity.
3. **Configurable Task Types & Vertical Decoupling:**
   - `tasks.tsk_task_types` supports materialized schema composition with max depth = 1 enforced by trigger `trg_tsk_task_types_depth` (children may tighten `is_required`/`required_on_statuses`, never alter inherited `field_type`).
   - Verticals register task types and Smart Process blueprints via `TasksVerticalRegistryContract` / `DynamicProcessesVerticalRegistryContract` + `packman-modules` `mod_records` (`record_type = 'blueprint'`) with zero vertical literals in core (`ChassisProductLiteralTest`).
   - All stage transitions (including MCP `sp.move_record_stage`) execute exclusively through `StageTransitioner` → `StateMachine::fire` (Safety `#2`, `#21`).

### Real-Code Verification / Constraints
- Direct inspection of `~/projects/packages/packman` (`packman-modules`) confirmed `mod_records.record_type` CHECK strictly allows `('table','column','index','role','permission','menu','setting','seed','blueprint','feature_flag','other')` (account-scoped, no `company_id`), mandating `record_type = 'blueprint'`.
- Enforces **Safety `#19`**: `crm_core_runtime` and `crm_core_worker` hold zero DDL privileges; CI verifies 0 runtime DDL statements in `pg_stat_statements` and byte-identical `tools/bin/db verify` schema hashes across all tenant DBs.
- Periodic defragmentation of hot `proc_idx_*` tables uses PG 19 `REPACK (CONCURRENTLY)` (`lock_timeout = 2s`).

### Rejected Alternatives
- **Strategy A (Pure JSONB + dynamic partial expression B-tree/GIN indexes):** 403 indexes on one table, 18–30 ms planning overhead, ignored by generic plans, 2M divergent indexes across fleet, p95 95–190 ms.
- **Strategy B (Runtime DDL `fld_ddl_ops` / `cst_<slug>` tables):** `ACCESS EXCLUSIVE` FIFO lock death spirals, catalog explosion, breaks Golden Template DB, `cp_fleet_migrations`, and `db verify`.
- PostgreSQL table inheritance; untyped monolithic EAV (`customfieldvalue`); unvalidated schemaless JSONB.

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`DynamicProcesses`, `Tasks`, `VerticalHost`, schemas `tasks`, `org`).
- **Phases:** `P4.4`, `P4.6`, `P4.8`, `P4.9`, `P9.3`.

---

## ADR-041: Bounded JSON AST Expression Evaluator (Depth `<=8`, Nodes `<=64`; Hard Ban on `symfony/expression-language` Due to 2026 DoS CVEs)

### Status
Accepted — Frozen for Phase 01 (`P1.2`) & Phase 04 (`P4.5`, `P4.9`).

### Context
Workflow trigger filters (`proc_definitions.trigger_filter_ast`), exclusive gateway branches, and dynamic stage/approval conditions require tenant-configurable boolean expressions. In 2026, `symfony/expression-language` was impacted by three high-severity DoS vulnerabilities — **CVE-2026-109449** (CVSS 8.7 stack crash on deep ASTs), **CVE-2026-134791** (CVSS 8.7 quadratic lexer blowup on unclosed `/*` comments), and **CVE-2026-133760** (exponential evaluation of nested short ternaries) — in addition to inherent PHP method-invocation RCE exposure.

### Decision
1. **Hard Architectural Ban:** `symfony/expression-language`, PHP `eval()`, dynamic callbacks, untrusted regex operators (ReDoS), and embedded Lua/JS sandboxes are **strictly forbidden** across all 5 macro-cells (enforced by CI Composer policy check & PHPStan).
2. **Typed Non-Turing-Complete JSON AST (`SafeExprAst` / `SafeExprEvaluator`):**
   - Evaluates declarative JSON ASTs in strict linear **`O(|V|)`** time with zero loops, zero method calls, and zero external I/O.
   - Hard structural bounds verified statically by `GraphValidator` Rule #7 AND guarded at runtime:
     - **Max AST depth `<= 8`**
     - **Max total nodes `<= 64`**
     - **Max `in` / `not_in` list size `<= 100`**
     - **Max string literal length `<= 256` bytes**
   - Strictly allowlisted operators: boolean (`and`, `or`, `not`), comparisons (`eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `in`, `not_in`, `is_null`, `is_not_null`, `starts_with`, `contains`), and exact `brick/math` numeric/money comparisons (zero `float`).
   - Static variable allowlist (`subject.*`, `initiator.*`, `context.*`, `approval.*`) type-checked against `proc_field_schemas` during publish; violations return RFC 9457 `422 WFL_GRAPH_INVALID_EXPR`.
3. **Flat Placeholder Interpolation:** `SafePlaceholderInterpolator` handles `{{variable}}` substitution in task/template strings with zero expression evaluation.

### Real-Code Verification / Constraints
- Verified zero upstream Axioma packages (`packman`, `tenant`, `azguard`, `tariffler`, `chatom`, `sockit`, `vaulter`, `commerz`) require `symfony/expression-language`.
- Enforced by `GraphValidator` Rule #7 in the mandatory 10-graph negative acceptance suite (Safety `#20`: rejects depth `9`, `65` nodes, `101`-item `in` list, type mismatch, and unknown variables → `422 WFL_GRAPH_*`).

### Rejected Alternatives
- `symfony/expression-language` (2026 DoS CVEs + RCE risk).
- PHP `eval()` (unacceptable RCE vector).
- Embedded Lua/V8/WASM runtimes (memory overhead & operational complexity inside stateless PHP-FPM).
- PCRE regex operators (catastrophic backtracking ReDoS).

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`DynamicProcesses`, `Tasks`), CI guard in `tools/`.
- **Phases:** `P1.2`, `P4.5`, `P4.9`.

---

## ADR-042: Configurable Weighted-Quorum Approvals (`sequential|parallel_all|parallel_any|quorum`, `Attendance` OOO Delegation, `ltree` SoD Walk) & DB-Backed Versioned DAG Engine (`proc_instances.version_id` Trigger-Pinned `#22`, Temporal Trigger Seam)

### Status
Accepted — Frozen for Phase 04 (`P4.5`, `P4.7`, `P4.8`, `P4.9`) & Phase 09 (`P9.2`).

### Context
Enterprise Russian approvals span sequential chains, unanimous sign-offs, first-responder approvals, and weighted committees across N:M departments, `Attendance` vacations (OOO deputies), Segregation of Duties (SoD forbidding self-approval), and multi-round rework. Deploying Camunda 8 / Zeebe (JVM + Raft + Elasticsearch) or Temporal + Go RoadRunner at MVP contradicts FlexCRM's stateless PHP-FPM runtime (`tenant` v1 `SafeTenantRuntime` bans long-lived RoadRunner/Swoole workers), while ad-hoc workflow tables corrupt running instances when definitions are edited or suffer double token advances under SLA races.

### Decision
1. **Unified Weighted-Quorum Approval Engine (`tasks.proc_approval_steps` + `tasks.proc_approval_assignments`):**
   - Single short-circuit formula handles all 4 topologies (`sequential | parallel_all | parallel_any | quorum`): let $W_{\text{app}} = \sum\{w_a : \text{approved}\}$ and $W_{\text{rem}} = \sum\{w_a : \text{pending} \lor \text{queued}\}$. If $W_{\text{app}} \ge Q$ → approve step & cancel remaining slots/wakeups (`cancelled_short_circuit`); else if $W_{\text{app}} + W_{\text{rem}} < Q$ → reject (`rejected_rework` or `rejected_final`) & cancel remaining.
   - **Late-Binding `ApproverResolver` (Tx0, `DB::transactionLevel() === 0`):** Resolves N:M departments deterministically (`explicit → is_primary → ambiguous_dept_policy`); checks `Attendance\Contracts::findActiveAbsences()` for active OOO deputies (`visited[]` cycle guard, max depth 3 → `proc_incidents(OOO_CHAIN_CYCLE)`); when `forbid_self_approval = true` (SoD) or department head is vacant/deactivated, walks upward along `OrgStructure` `ltree` path — **never** auto-approves on empty chain (opens `NO_ELIGIBLE_APPROVER` incident).
   - Manual delegation enforces `CHECK (cardinality(delegation_chain_ids) <= 3)`, cycle rejection (`422`), and immutable audit fields (`original_user_id`, `effective_user_id`, `acted_by_user_id`, `acting_mode`, `absence_ref_id`). Rework appends `round_no + 1` rows (`restart_all | resume_from_rejecting_step`, default cap 10, max 25).
   - **Canonical Lock Order (Deadlock-Free):** `proc_instances` → `proc_approval_steps FOR UPDATE` → `proc_approval_assignments` → `sys_wakeups` (+ active lease fence; loser receives `409 approval_slot_escalated` or wakeup `obsolete`).
2. **DB-Backed Versioned DAG Engine (`proc_definitions`, `proc_drafts`, `proc_versions`, `proc_instances`, `proc_tokens`, `proc_steps`, `proc_incidents`):**
   - Supports 11 node types, strict 10-rule `GraphValidator` (`422 WFL_GRAPH_*`, Safety `#20`; static caps: `nodes <= 100`, `edges <= 200`, `depth <= 30`, `fork fan-out <= 10`), SoD `wfl.definition.publish ≠ edit`, `max_inline_hops = 10` per sync tick (resumes asynchronously via `WakeupDriver`), single-TX commit of step + tokens + wakeups + outbox (zero network I/O per `I-4`), JCS step idempotency keys, and Equal Jitter incident retry (`expo = min(900, 5 * 2^(attempt-1))`, `delay = expo/2 + rand(0, expo/2)`, max 8 attempts → `open_manual`).
   - **Trigger-Pinned Version Immutability (Safety `#22` & `#23`):** `BEFORE UPDATE` trigger `trg_proc_instances_pin_version` raises `check_violation` on any modification of `proc_instances.version_id` or `engine`; `trg_proc_versions_immutable` freezes `published`/`retired` graphs. Template installation (`proc_templates`) and AI prompt-to-draft (`wfl.create_draft_from_prompt`, `origin = 'ai_prompt'`) write strictly to `proc_drafts` and NEVER auto-publish (`#23`).
3. **Trigger-Gated Temporal Seam (Not Deployed at MVP):**
   - Domain modules depend strictly on `DynamicProcesses\Contracts\{WorkflowRuntimePort, WorkflowSignalPort}` with `proc_versions.engine IN ('db_dag', 'temporal')` and JCS `operation_id = 'wf1:' || sha256(jcs(...))`.
   - Activation threshold: **`> 10` multi-week cross-cell sagas** requiring distributed compensations. In-flight `db_dag` instances complete natively while new Temporal versions run pinned (`VersioningBehavior::Pinned`) with zero domain-module code changes.

### Real-Code Verification / Constraints
- Verified `Tariffler` flags `tasks.dynamic_workflows` and `tasks.approvals` (`Pro+`, `exemptsSuperAdmin: false`) gate execution in Tx0.
- Verified `org.user.deactivated` escalates open approval slots via `sys_wakeups` in batches of 50/tick (never unbounded synchronous loops).
- Mandatory tests: Safety `#2`, `#20` (10 invalid graphs), `#22` (raw SQL `UPDATE proc_instances SET version_id` rejected by trigger), `#23` (0 `proc_versions` created on template install / AI prompt), PCNTL approval-vs-SLA race (`wfl_approval_escalate`), and PCNTL concurrent `publish` (`200` + `409`).

### Rejected Alternatives
- Deploying Camunda 8 / Zeebe (JVM + Elasticsearch + Raft) or Temporal + Go RoadRunner at MVP.
- Migrating running workflow instances onto newly published versions.
- Mutating approval step rows in place during rework rounds.
- Auto-approving when no eligible approver exists.

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`DynamicProcesses`, `OrgStructure`, `Attendance`), `apps/ai-gateway` (`wfl.*` MCP tools).
- **Phases:** `P4.5`, `P4.7`, `P4.8`, `P4.9`, `P7.5`, `P9.2`.

---

## ADR-043: Tasks Engine: PG 19 `WITH RECURSIVE ... CYCLE` DAG Dependencies (`#1`), UTC-Isolated DST-Safe RRULE (`#4`, `ON CONFLICT DO SELECT`), `assignee_id`-Only Submit/Complete/KPI (`#3`)

### Status
Accepted — Frozen for Phase 04 (`P4.4`, `P4.7`, `P4.9`).

### Context
Under PostgreSQL `READ COMMITTED`, concurrent task dependency inserts (`A→B` and `B→A`) each read a cycle-free snapshot and commit a silent cycle. Local-timezone RRULE expansion drifts across DST transitions (PHP `DateTime::setTime` autumn-fold bug + `php-rrule` UTC `DTSTART` drift), and overwriting past occurrences destroys audit history. Permitting coassignees to complete tasks or accrue completion KPIs breaks operational accountability and inflates performance dashboards.

### Decision
1. **Serialized PG 19 DAG Cycle Prevention (`tasks.tsk_task_dependencies`, Safety `#1`):**
   - Supports `FS | SS | FF | SF` + `lag_minutes` strictly scoped to the same `company_id` and `project_id` (blocking cross-tenant/project linking akin to Plane GHSA-7q7r-mrr4-2wwx).
   - Every link mutation acquires PgBouncer-safe **`pg_advisory_xact_lock(crm.advisory_key('tsk_dep', company_id::text))`** (`I-6`), enforces Class C cap **500 edges/project**, and runs PG 19 **`WITH RECURSIVE ... CYCLE successor_task_id SET is_cycle USING path`** before inserting — returning `422 tsk_dependency_cycle_detected` on cycle detection. Optional topological `auto_schedule_dag` caps at 200 tasks/pass.
2. **UTC-Isolated DST-Safe Instance-First RRULE (`tasks.tsk_recurrence_rules`, Safety `#4`):**
   - Stores floating `rfc5545_rrule` (NO `Z`/`TZID`), IANA `tz_name`, `wall_time time`, `anchor_local_date`, `materialized_until` (30-day rolling window `tasks.recurrence_window_days` via `WakeupDriver`), and `catchup_policy ('skip_missed' | 'create_latest')`.
   - `RecurrenceService` iterates calendar dates via `rlanvin/php-rrule` strictly in **UTC `00:00:00Z`**, then assembles `(local_date, wall_time)` in IANA `tz_name` (spring gap shifts to next valid local minute; autumn fold resolves deterministically to the first pre-rollback instant).
   - Deduplicates atomically using PG 19 **`INSERT INTO tasks.tsk_tasks ... ON CONFLICT (company_id, recurrence_rule_id, occurrence_key) DO SELECT RETURNING id, (OLD.id IS NULL) AS was_inserted`** (`DB::selectOne(..., useReadPdo: false)` — avoiding unreliable `xmax = 0` checks). `future_template` edits NEVER alter past (`due_at <= now()`), started (`status <> 'open'`), or detached (`recurrence_detached = true`) tasks.
3. **`assignee_id`-Only Submit/Complete & KPI Attribution (Safety `#2` & `#3`):**
   - Task FSM (`open | in_progress | waiting | review | done | cancelled`) mutates exclusively via `StateMachine::fire` (`#2`).
   - `submit` and `complete` (`requires_acceptance = false`) are restricted strictly to **`actor_id === task.assignee_id`** (coassignee, author, watcher, or admin without impersonation → `403 tsk_assignee_only`). `accept` / `reject` require `actor_id === task.author_id || AzGuard::has('tsk.task.accept')`. `checklist.toggle` allows `assignee`, `coassignee`, or `author` (watcher → `403`).
   - `tasks.tsk_user_performance_daily` attributes ALL task counts (`assigned`, `submitted`, `completed`, `on_time`, `overdue`, `rework_reject`) strictly to **`tsk_tasks.assignee_id`** (`#3`); `logged_seconds` tracks `tsk_time_logs.user_id` separately (emitting read-only `tsk.timelog.added` to `Attendance`).
   - Single active timer per user enforced via partial unique `UNIQUE (company_id, user_id) WHERE stopped_at IS NULL` on `tasks.tsk_timers` (`409` on concurrent start). Class C caps (`20` coassignees, `200` checklist items) serialize under `SELECT id FROM tsk_tasks WHERE id = $1 FOR UPDATE`.

### Real-Code Verification / Constraints
- Verified PG 19 `OLD` alias in `RETURNING` with `ON CONFLICT DO SELECT` eliminates `xmax = 0` false positives; requires Laravel `>= 13.44` `DB::selectOne(..., useReadPdo: false)`.
- Verified `Tariffler` `tasks.recurrence_dependencies_kpi` (`Pro+`, `exemptsSuperAdmin: false`) gates recurrence, dependencies, and KPI endpoints in Tx0.
- Mandatory tests: PCNTL concurrent `A→B` & `B→A` (`201` + `422`, Safety `#1`), Safety `#2` & `#3` (coassignee `403` + KPI attribution), Safety `#4` (`Europe/Berlin` spring gap + autumn fold + `future_template` immutability), PCNTL concurrent timer start (`201` + `409`).

### Rejected Alternatives
- Unserialized `WITH RECURSIVE` under `READ COMMITTED` (phantom cycle race).
- Session `pg_advisory_lock` (`I-6`) or 32-bit `hashtext()`.
- Virtual/computed recurrence instances; running `php-rrule` in local TZ; `xmax = 0` insert detection.
- Allowing coassignees to complete tasks or receive completion KPI credit; application-level timer checks.

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Tasks`, read-only `tsk.timelog.added` consumer `Attendance`).
- **Phases:** `P4.4`, `P4.7`, `P4.9`, `P9.2`.

---

## ADR-044: Unified `WakeupDriver` (`tasks.sys_wakeups` with Expanded CHECK Covering ALL CRM/Tasks/Proc/Cal/Att Jobs + `LATERAL SKIP LOCKED` + `WHERE EXISTS` Fence) & `packman-panels` `SavedViews` Adapter (`workspace_id = company_id::text` + Pre-TX Delete Authorize)

### Status
Accepted — Frozen for Phase 00 (`P0.6`), Phase 04 (`P4.4`, `P4.6`, `P4.9`) & Phase 09 (`P9.1`, `P9.2`).

### Context
Per-module cron sweeps over 500k rows across 5,000 tenant DBs violate `I-6` and saturate PG I/O; `OR (status = 'leased' AND lease_expires_at < now())` causes heap scans; `row_number() OVER ()` with `SKIP LOCKED` starves workers; and R06's initial `sys_wakeups.wakeup_type CHECK` omitted 5 CRM job categories (causing PG `23514` crashes). Concurrently, real-code inspection of `axiomasoft/packman-panels` exposed two hard incompatibilities with R06's SavedViews draft: neither `sys_saved_views` nor `sys_saved_view_scopes` has a `company_id` column (`owner_id` is `varchar(255)`), and `SqlSavedViewRepository::delete()` invokes `$this->authorize()` *inside* `$this->db()->transaction()`, colliding with AzGuard's `authority_transaction` guard.

### Decision
1. **Unified `WakeupDriver` on `tasks.sys_wakeups` (0 Per-Module Crons per `I-6`):**
   - **Single Indexed Claim Timestamp (`available_at`):** Equals `due_at` when `pending` and `lease_expires_at` when `leased` (preserving immutable `due_at` for `wakeup_lag_seconds` alerts: `> 30s` SLA/timers, `> 300s` recurrence). Table-based leases use `tasks.sys_wakeups_lease_seq` (`CACHE 50`) + `clock_timestamp()` (zero `pg_advisory_lock`).
   - **Fair Per-Type Claiming (`CROSS JOIN LATERAL ... FOR UPDATE SKIP LOCKED`):** Joins per-type quota map laterally against covering partial index `(wakeup_type, available_at ASC, id ASC) WHERE status IN ('pending','leased')`, preventing bursty analytics/backfill jobs from starving SLA/timer wakeups without `WindowAgg` locking defects.
   - **Fenced Execution (`WHERE EXISTS`):** Domain effect + `UPDATE tasks.sys_wakeups SET status = 'done'` commit atomically ONLY while `EXISTS (SELECT 1 FROM tasks.sys_wakeups WHERE id = $id AND status = 'leased' AND lease_token = $token AND lease_expires_at > clock_timestamp())` (stale workers roll back cleanly). Transparent `local_sweep` fallback serves boxed deployments.
   - **Expanded Unified `wakeup_type CHECK` Constraint:** Explicitly enumerates ALL `crm-core` job types:
     - **CRM:** `crm_rotten_check`, `crm_request_sla`, `crm_timeline_partition_ensure`, `crm_relations_integrity_sweep`, `crm_analytics_rollup`, `crm_forecast_eod`, `crm_quota_reconcile`, `crm_health_override_expire`, `crm_account_health_recalc`.
     - **Tasks & DynamicProcesses:** `tsk_overdue_check`, `tsk_recurrence_materialize`, `tsk_timer_autocap`, `wfl_step_resume`, `wfl_timer_fire`, `wfl_approval_sla`, `wfl_approval_escalate`, `wfl_incident_retry`, `wfl_user_deactivated_sweep`, `sp_field_index_backfill`, `sp_field_index_drop`.
     - **Calendar & Attendance (Wave 1.5):** `cal_event_reminder`, `cal_booking_hold_expire`, `cal_external_sync_tick`, `att_shift_close_check`, `att_timesheet_reminder`.
   - **Single Production Calendar Authority:** Drops duplicate `crm_work_calendars`; all SLA/rotten calculations call `Calendar\Contracts\BusinessCalendarContract` seeded with RF 2026 Decree #1466 (247 workdays; 4 shortened days: Apr 30, May 8, Jun 11, Nov 3; Dec 30 full day).
   - **Worker Role Isolation:** `crm_core_worker` holds `SELECT, UPDATE` ONLY on `tasks.sys_wakeups` + `sys_wakeups_lease_seq` via explicit policy `rls_worker_sweep_sys_wakeups`.
2. **`packman-panels` `SavedViews` Adapter & Upstream Pre-TX Delete Fix (`P0.6`):**
   - **Zero Vendor DDL Mutation:** Binds L2 tenancy into `packman-panels`'s actual schema via **`workspace_id = company_id::text`** (`varchar(255)`) on `tasks.sys_saved_views` and company-prefixed scope key (`"{company_id}:{scope_key}"`) on `tasks.sys_saved_view_scopes`.
   - **Text-Native PG 19 `ENABLE+FORCE RLS`:** `tasks.sys_saved_views` checks `workspace_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))` (or `= ANY(visible_company_ids::text[])` on `SELECT`) AND `(owner_id IS NULL OR owner_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')))`.
   - **Upstream PR (`P0.6`):** Refactors `SqlSavedViewRepository::delete()` to invoke `$this->authorize()` strictly **before** `$this->db()->transaction()` (eliminating AzGuard `authority_transaction` failure).
   - **`SavedViewQueryCompiler`:** Resolves `ltree`, `visible_company_ids`, and SocKit `member_of_group` in Tx0 (switching `visible_user_ids > 500` to `department_id = ANY(...)`), compiling parameterized Tx1 SQL using `EXISTS` semi-joins on `proc_idx_*`, expression index `COALESCE(due_at, '-infinity')`, and 2-phase keyset cursor (`non_null` → `null` anti-join) to avoid SQL 3-valued logic bugs on sparse custom fields (p95 `< 150 ms` on 500k SP / 1M tasks).

### Real-Code Verification / Constraints
- Direct source audit of `~/projects/packages/packman` (`packages/panels`) verified exact columns (`sys_saved_view_scopes(entity_code, scope_key)` and `sys_saved_views(workspace_id varchar(255), owner_kind varchar(64), owner_id varchar(255), config jsonb)` — **zero `company_id` column**!) and confirmed `SqlSavedViewRepository::delete()` lines 95–104 call `$this->authorize()` inside `transaction()`.
- Verified `packman-schema` `auto_load_migrations = false` (`S21`, declared explicitly in `P0.6`).
- Mandatory tests: RF 2026 Decree #1466 boundary vector (`2026-04-30 16:30` + 9 work hours → `2026-05-04 17:30:00`), fenced stale-lease rollback, `SavedViews` RLS + pre-TX delete test, and `T-RLS-03` (`< 150 ms` p95 on 1M tasks).

### Rejected Alternatives
- Per-module Laravel scheduler crons (`I-6`) or session `pg_advisory_lock`.
- `OR (status = 'leased' AND lease_expires_at < ...)` heap scans or `row_number() OVER` + `SKIP LOCKED`.
- `ALTER TABLE` adding `company_id` onto vendor `packman-panels` tables (`O1–O8`).
- `OFFSET` pagination or `(nullable_col, id) < ($1, $2)` tuple-seek cursors.
- Duplicating production calendar state in `crm_work_calendars`.

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Tasks`, `Crm`, `DynamicProcesses`, `Calendar`, `Attendance`), upstream `packman` (`packman-panels`, `packman-schema`).
- **Phases:** `P0.6`, `P4.4`, `P4.6`, `P4.9`, `P9.1`, `P9.2`.
