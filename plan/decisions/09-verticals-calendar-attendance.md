# Architecture Decision Records — `VerticalHost`, `vert_construction`, Corporate Calendar & RU Attendance (`ADR-067` .. `ADR-074`)

> **Scope:** `apps/crm-core` (`VerticalHost`, `modules/verticals/Construction` → `vert_construction`, `Calendar` + `Attendance` → `office_ops` in tenant DB `acc_<hex>`), plus cross-cell integrations with `apps/office-files` (`vaulter-sheets`, `DocumentTemplates`, `NodeDeletionGuard`) and `apps/ai-gateway` (`AgentHub`, `KnowKit`, `Proxyma`).
> **Related Specs:** [06-vertical-apps-and-construction-reference.md](../domains/06-vertical-apps-and-construction-reference.md) · [03-digital-office-dms-vaulter-calendar-attendance.md](../domains/03-digital-office-dms-vaulter-calendar-attendance.md) · [01-SYSTEM-ARCHITECTURE.md](../01-SYSTEM-ARCHITECTURE.md) · [02-DATA-AND-TENANCY-TOPOLOGY.md](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) · [Phase 09](../phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) · [AI/MCP ADRs](./07-ai-mcp-rag-egress.md) · [Billing ADRs](./08-billing-commerce-aifina.md)

## Decision Index

| ADR | Decision Summary | Primary Cell / Schema | Target Phases |
|---|---|---|---|
| [ADR-067](#adr-067-verticalhost-seam-via-composition-pre-created-schemas-ci-gates-and-extraction-thresholds) | `VerticalHost` seam via composition (`VerticalModuleContract` + separate `ExtensionPlugin`, avoiding PHP fatal `manifest()` collision), pre-created `vert_<slug>` schemas (zero runtime DDL / zero `DROP TABLE`), 6 zero-core-pollution CI gates & extraction thresholds | `apps/crm-core` (`org`, `vert_*`) | `P0.6`, `P9.3`, `P9.7` |
| [ADR-068](#adr-068-reference-vertical-vert_construction-17-physical-tables-subcontractor-rls-l2-mirroring-and-402-fz-purge-guard) | Reference vertical `vert_construction` (**17 physical `cns_*` tables** = 16 core + `cns_subcontractor_access` + 4 logical projections, `bigint`/`numeric` zero float, 4-contour command-specific fail-closed `RESTRICTIVE` subcontractor RLS, L2 holding dual-projection `cns_intercompany_contracts`, 402-ФЗ `HTTP 423` purge guard, 17 MCP tools) | `apps/crm-core` (`vert_construction`), `apps/office-files` | `P0.4`, `P9.3`, `P9.4`, `P9.7` |
| [ADR-069](#adr-069-ks-2-anti-overbilling-trigger-co-safe-composite-unique-and-cumulative-ks-3) | KS-2 anti-overbilling trigger (`ORDER BY id ASC FOR NO KEY UPDATE`, CO-safe composite `UNIQUE` with `COALESCE(change_order_id, zero_uuid)`, immutable `ks_act_id` on pending/signed lines + forward-only KS-2 FSM), KS-3 cumulative + 22% VAT + retentions | `apps/crm-core` (`vert_construction`) | `P9.4`, `P9.7` |
| [ADR-070](#adr-070-421pr-smeta-pipeline-and-proxyma-external-egress-with-client-side-ukep) | 421/пр Smeta pipeline (neutral `AgentHub` + FlexCRM RU 22% VAT / `421pr_2026` regional driver + Univer CF-Safe Worktree + KnowKit `ai.ai_catalog_mounts`) & external egress via narrow `SECURITY DEFINER` `ai_pxm.claim_send_locked_v1` + `CommitLatch` + client-side UKЭP (`unknown_reconcile`) | `apps/crm-core`, `apps/office-files`, `apps/ai-gateway` | `P0.4`, `P0.5`, `P0.8`, `P9.5`, `P9.6` |
| [ADR-071](#adr-071-corporate-calendar-two-phase-dst-recurrenceengine-partial-gist-resource-booking-and-156-fz-consents) | Corporate Calendar (`office_ops.cal_*`, 16 tables): two-phase DST `RecurrenceEngine` (`#11`, fixing `php-rrule` fold bug & DoS), partial `EXCLUDE USING gist` resource booking (`#9`, no recurring v1 `#13`) & 156-ФЗ `cal_booking_consents` | `apps/crm-core` (`office_ops`, `tasks.sys_wakeups`) | `P9.1`, `P9.7` |
| [ADR-072](#adr-072-atomic-meetingpairservice-and-3-phase-zero-io-tx-caldav-sync) | Atomic `MeetingPairService` (`cal_events → crm_activities`, `pg_try_advisory_xact_lock`, sync `TimelineWriter`) & 3-phase zero-I/O-TX CalDAV sync (`sabre/dav 4.7.1+`, JCS echo suppression, XChaCha20-Poly1305 rotation `180/365d` `#10`/`#12`) | `apps/crm-core` (`office_ops`, `crm`) | `P9.1`, `P9.7` |
| [ADR-073](#adr-073-ru-time-and-attendance-144-fz-overtime-cliff-day-session-fsm-and-confirmed-only-t-13) | RU Time & Attendance (`office_ops.att_*`, 16 tables, ТК РФ 144-ФЗ `120h/240h` cliff, 4 schedules, Art. 108/109 pauses, 16h `WakeupDriver` auto-close, 72h grace, confirmed-only T-13 with `auto_closed` = `НН` code 30 / `0` payable min `#49`, absence ≠ session `#50`) | `apps/crm-core` (`office_ops`, `tasks.sys_wakeups`), `apps/office-files` | `P9.2`, `P9.7` |
| [ADR-074](#adr-074-holding-safe-att_absences-gist-anti-overlap-and-architectural-zero-surveillance) | `att_absences` anti-overlap `EXCLUDE USING gist` including `company_id WITH =` (preventing cross-company `23P01` oracle & supporting holding dual-employment `#47`) + `geo_ip_control_enabled` / `att_employee_lna_acks` & architectural zero-surveillance (`#45`/`#46`) | `apps/crm-core` (`office_ops`) | `P9.2`, `P9.7` |

```mermaid
flowchart TD
    Core["apps/crm-core Core Contracts (org, access, crm, tasks.sys_wakeups)"]
    VH["VerticalHost (Composition: VerticalModuleContract + ExtensionPlugin)"]
    Cns["vert_construction (17 Physical cns_* Tables, FORCE + RESTRICTIVE RLS)"]
    Ops["office_ops (16 cal_* + 16 att_* Tables, FORCE RLS)"]
    Files["apps/office-files (Vaulter Sheets CF-Safe + Templates + NodeDeletionGuard 423)"]
    Ai["apps/ai-gateway (AgentHub + KnowKit Catalogs + Proxyma ai_pxm.claim_send_locked_v1)"]

    VH -->|"Unidirectional Only (6 CI Gates)"| Core
    Cns --> VH
    Ops -->|"MeetingPairService (Single TX) + WakeupDriver"| Core
    Cns -->|"Wire RPC Outside TX (Docs, Sheets, Legal Hold)"| Files
    Cns -->|"Wire RPC Outside TX (Smeta, Catalogs, Proxyma Egress)"| Ai
    Ops -->|"Wire RPC Outside TX (T-13 Render + 5y/50y Legal Hold)"| Files
```

---

## ADR-067: `VerticalHost` Seam via Composition, Pre-Created Schemas, CI Gates, and Extraction Thresholds

#### Status
Accepted (Frozen for `Phase 00` / `Phase 09`)

#### Context
FlexCRM must support deep industry verticals (starting with `vert_construction`) inside `apps/crm-core` without polluting core tables (Odoo `_inherit` anti-pattern), without triggering `AccessExclusiveLock` runtime DDL when a customer purchases a vertical, and without risking catastrophic `DROP TABLE` uninstall data loss. Real-code audit of `axiomasoft/packman` `0.1.2` revealed two critical traps: (1) `Packman\Plugins\Contracts\Registry\ExtensionPlugin` declares `manifest(): PluginManifest`, colliding fatally in PHP with `VerticalModuleContract extends ExtensionPlugin` declaring `manifest(): ModuleManifest` (`final`); and (2) `Packman` `DatabaseModuleLifecycle::enable()` executes runtime DDL and `uninstall(keepData: false)` executes `DROP TABLE` / `DROP COLUMN` on claimed schema records.

#### Decision
1. **`VerticalHost` Seam via Composition (Zero PHP Fatal Collision):**
   - `VerticalModuleContract` MUST NOT `extend ExtensionPlugin`. Each vertical uses **composition**: one class implements `VerticalModuleContract` (exposing `moduleManifest(): Packman\Modules\Data\Lifecycle\ModuleManifest` plus 8 lifecycle/integration aspects), paired with a separate `ExtensionPlugin` registration class (exposing `manifest(): PluginManifest`).
   - All `Packman\Schema\Data\Migration\SchemaSet::$name` identifiers strictly match `/^[a-z0-9-]+$/` (e.g., `vert-construction`, never `vert_construction`).
2. **Pre-Created Additive `vert_<slug>` Schemas & Non-Destructive Lifecycle:**
   - Vertical schemas (`vert_<slug>`) are pre-created in Golden Template DB (`template_flexcrm_vN`) and evolved asynchronously across the tenant fleet via `cp_fleet_migrations` (Expand-Contract, `lock_timeout = '2s'`, `statement_timeout = '30s'`, canary rings `1% → 10% → 100%`, PG 19 `REPACK (CONCURRENTLY)` on non-partitioned/leaf tables). Activation via Tariffler `slot = 'app:<slug>'` takes `< 200ms` with **zero runtime DDL**.
   - **Hard Rule (`D-PM3`):** Vertical migration paths are **NEVER** registered in `DatabaseModuleLifecycle::$migrationPaths`. `org.mod_records` (`module_name` column, never `module_slug`) records strictly logical claims (`role`, `seed`, `blueprint`), guaranteeing `DatabaseModuleLifecycle` can never run runtime DDL or `DROP TABLE`.
   - Detailed `org.mod_modules.meta->>'lifecycle_phase'` (`not_installed`, `enabling`, `enabled`, `suspended_grace` [14d read-only, writes → `402`], `disabled_readonly`, `upgrading`, `archiving`, `purged`) maps onto `mod_modules.state`. `onDisable()` freezes `DynamicProcesses` (`frozen_by_module_disable`, cancels `WakeupDriver` timers), sets Tasks/Chatom/Vaulter to read-only, hides MCP tools (`TOOL_ENTITLEMENT_DENIED`), and serves core CRM references via `VerticalTombstoneResolver::resolveSummary()` (0 HTTP `500`). `onUpgrade()` runs idempotent cursor backfill, generates non-destructive `RoleUpgradeNotice`, and seeds new `DynamicProcesses` templates strictly as **`draft`** (Invariant `#23`).
3. **OPcache Precompiled Registry & Smart Process vs Code Vertical Rubric:**
   - `dont-discover: ["*"]` + Packman 8-stage `RegistryCompiler` compiles `bootstrap/cache/modules.php` into OPcache shared memory (`validate_timestamps=0`, `memory_consumption=512`, `interned_strings_buffer=64`); `boot()` registers `< 2 KB` `VerticalDescriptor`, heavy services load via `DeferrableProvider`, and async work runs on isolated queues `vert_<slug>_{default,heavy}`.
   - **Mandatory Code Vertical Rubric:** Any single blocking criterion mandates `vert_<slug>` over no-code `DynamicProcesses`: (1) `>= 3` linked aggregates, `ltree` WBS, or `10k+` master-detail lines; (2) exact statutory integer/decimal math; (3) pessimistic PG locks/trigger invariants; (4) statutory XML/XSD, UKЭP CAdES, or 402-ФЗ Legal Hold; (5) Proxyma governed egress + `unknown_reconcile`; (6) 4-contour external-role `RESTRICTIVE` RLS or L2 intercompany mirroring; (7) sandboxed compute/AI sidecars (`AgentHub`, `KnowKit`, `vaulter-sheets`).
4. **6 Blocking Zero-Core-Pollution CI Gates:**
   1. `ChassisProductLiteralTest`: 0 occurrences of `Construction`, `cns_`, `smeta`, `ks2`, `ks3`, `421pr`, `gge`, `vert_construction` in `packages/*` or core modules.
   2. Horizontal Deptrac: `Vertical → CoreContracts & VerticalHost` ONLY (`0 Core → Vertical`, `0 VerticalA → VerticalB`).
   3. Gate `V3`: 0 cross-schema PostgreSQL foreign keys.
   4. RLS & Security Audit: 100% `ENABLE + FORCE RLS`, 0 `float`/`real`/`double precision`, `REVOKE TRUNCATE`, InitPlan verified.
   5. Packman Gate: 9 AST PHPStan rules + **18 Packman gates** (`16` base + `MigrationLoadingGate` + `ZeroLeakageGate`, `ddl_mode='schema_set_managed'`) + `auto_load_migrations = false` (`S21`) + Invariant `#23` draft-only templates.
   6. Boundary-Free MCP (exact **17** Construction MCP tools `construction.*`) & No-IO-in-TX Gate + `V6`/`W12` (zero raw cross-schema table grants).
5. **Objective Extraction Thresholds (`apps/vertical-<slug>`):**
   - Trigger 5-step zero-downtime Ingress cutover to a standalone `apps/vertical-<slug>` service (sharing the same `acc_<hex>` DB, 0 DB replication) when ANY threshold holds for **14 consecutive days**: (a) `> 25%` `crm-core` CPU/RAM or `p99 > 400ms` at `> 300 RPS`; (b) `> 800` PHP files or `> 64 MB` OPcache; (c) `> 3` vertical deploys/week; (d) dedicated crypto/SLA isolation boundary.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/packman` `0.1.2`: namespaces are `Packman\*` (NOT `AxiomaSoft\Packman\*`); `ExtensionPlugin::manifest(): PluginManifest` collides with `ModuleManifest`; `mod_records` uses `module_name`; `DatabaseModuleLifecycle::upgrade()` throws if `state !== 'enabled'` and `purged` requires `repair()` before fresh `enable()`. Handled via `VerticalModuleLifecycle` decorator + `PR-PM1` (`P0.6`).

#### Rejected Alternatives
- **Dynamic Runtime DDL on Purchase / `DROP TABLE` on Disable:** Causes 5–120s `AccessExclusiveLock` stalls, schema drift across tenant fleets, and 402-ФЗ archive destruction.
- **Odoo `_inherit` Column Injection Into Core CRM Tables:** Causes table bloat, upgrade conflicts, and makes standalone vertical extraction impossible.
- **Standalone Microservice From Day 1 per Vertical:** Wastes `180–250 MB` base pod footprint per vertical and multiplies cross-cell operational latency prematurely.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`VerticalHost`, `org.mod_*`), `apps/control-plane` (`cp_fleet_migrations`, `entitlements`).
- **Phases & Tasks:** `Phase 00` (`P0.6`), `Phase 09` (`P9.3`, `P9.7`).

---

## ADR-068: Reference Vertical `vert_construction` (17 Physical Tables, Subcontractor RLS, L2 Mirroring, and 402-FZ Purge Guard)

#### Status
Accepted (Frozen for `Phase 09`)

#### Context
Construction general contractors operate complex multi-level estimates, material procurement, daily KS-6a site progress, KS-2/KS-3 acceptance acts, external subcontractors, and multi-company L2 holdings (where General Contractor Company A subcontracts internal Sister Company B inside the same account). Leaking client contract prices or GC margins to external or internal subcontractors destroys commercial confidentiality, while accidental deletion of approved estimates or signed acts violates Federal Law 402-ФЗ Art. 29 and Rosarkhiv Order #236 (`5y`, `50y`, or permanent OKS retention).

#### Decision
1. **17-Physical-Table `vert_construction` Model vs 4 Logical Projections (`L2-35`, Zero Float, Zero Cross-Schema FKs):**
   - Schema `vert_construction` in `acc_<hex>` (owned by `crm_core_owner`, runtime `crm_core_runtime NOBYPASSRLS`, `REVOKE TRUNCATE`) comprises **17 physical `cns_*` tables** (`16` core domain tables + `cns_subcontractor_access` grant table, partitioned as **11** GC commercial hard-denied + **6** subcontractor-scoped), all with PG 19 `uuid PRIMARY KEY DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `UNIQUE(company_id, id)`, intra-schema composite FKs `(company_id, ref_id) ON DELETE RESTRICT`, and zero `float` (`bigint` kopeks, `smallint` bps, `numeric(18,4)` quantities, `numeric(18,7)` coefficients/norms):
     1. `cns_objects` (`default_vat_rate_bps DEFAULT 2200`, `is_special_status_pp223`, `is_hazardous_complex`, logical UUID refs to `crm_deals`/`crm_companies`/Vaulter/Chatom)
     2. `cns_wbs_nodes` (`path ext.ltree` GiST, `budget_limit_minor`)
     3. `cns_intercompany_contracts` (`counterparty_l2_company_id <> company_id`, `role_side ('gc'|'subcontractor')`, `gc_service_fee_bps`, `retention_bps`)
     4. **`cns_subcontractor_access`** (physical RLS grant table: `object_id`, `work_order_id`, `contractor_crm_company_id`, `access_scope ('work_order_readonly'|'work_order_ks6a_log'|'work_order_ks2_submit')`, `granted_by`, `expires_at`, `revoked_at`; partial `UQ (company_id, work_order_id, contractor_crm_company_id) WHERE revoked_at IS NULL`)
     5. `cns_estimates` (9-state FSM, `method ('bim_smr'|'bim_elements'|'rim')`, `vat_rate_bps DEFAULT 2200`, `validation_report_json`, `legal_hold_id`, `legal_hold_until`)
     6. `cns_estimate_sections`
     7. `cns_estimate_items` (hard 421/пр `CHECK`s: `zpm_base_minor <= em_base_minor`, `zpm_cur_minor <= em_cur_minor`, `direct_cur_minor = ozp_cur_minor + em_cur_minor + mat_cur_minor`, `fot_cur_minor = ozp_cur_minor + zpm_cur_minor`, `total_cur_minor = direct_cur_minor + nr_cur_minor + sp_cur_minor`, `qty + approved_co_delta_qty >= 0`)
     8. `cns_estimate_resources` (`ksr_code`, `price_source`, `norm_per_unit`, `index_gosr`, `ka_quote_date`)
     9. `cns_estimate_coefficients` (`factor_value numeric(18,7) > 0`)
     10. `cns_change_orders` (`delta_amount_excl_vat_minor`, `item_deltas_json`)
     11. `cns_requests` & 12. `cns_request_items` (procurement routed via `DynamicProcesses` → optional `TenantCommerce` order)
     13. `cns_work_orders` (`assignee_kind ('own_crew'|'external_subcontractor'|'l2_holding_subcontractor')`, `contractor_crm_company_id`, `intercompany_contract_id`)
     14. `cns_works` (KS-6a daily progress log with `qc_status ('logged'|'verified_pto'|'rejected')`)
     15. `cns_ks_acts` (8-state forward-only FSM, `act_kind ('ks2'|'ks3'|'ks2_ks3_bundle')`, `act_direction`, `retention_class ('repair_5y'|'oks_permanent'|'gph_50y')`, `legal_hold_id`)
     16. `cns_ks_act_lines` (see [ADR-069](#adr-069-ks-2-anti-overbilling-trigger-co-safe-composite-unique-and-cumulative-ks-3))
     17. `cns_external_submissions` (11-state FSM, see [ADR-070](#adr-070-421pr-smeta-pipeline-and-proxyma-external-egress-with-client-side-ukep))
   - **4 Logical Projections (NOT physical tables, `L2-35`):** `cns_ks3_certificates` (over `cns_ks_acts` where `act_kind IN ('ks3','ks2_ks3_bundle')`), `cns_daily_logs` (over `cns_works`), `cns_smeta_audit_runs` (over `cns_estimates.validation_report_json` + `ai.ai_agent_runs_overlay`), and `cns_material_balances` (computed from `cns_request_items` fulfilled procurement minus `cns_works` / `cns_estimate_resources` consumption).
2. **4-Contour Command-Specific Fail-Closed `RESTRICTIVE` Subcontractor Isolation (`cns_subcontractor_viewer`, `L2-07`, `L2-08`) & Exact 17 MCP Tools:**
   - Seed 6 clone-to-customize role templates in `access.acc_roles` on `onEnable()` (`cns_project_director`, `cns_foreman`, `cns_pto_engineer`, `cns_estimator`, `cns_procurement`, `cns_subcontractor_viewer`).
   - All **17 physical tables** enforce `ENABLE + FORCE ROW LEVEL SECURITY` with separate `PERMISSIVE` policies (`SELECT` using `flexcrm.visible_company_ids`; `INSERT`/`UPDATE`/`DELETE` strictly `flexcrm.company_id`).
   - For `cns_subcontractor_viewer`, enforce **4 deterministic isolation contours**:
     1. **Command-Specific Fail-Closed `AS RESTRICTIVE` PG Policies (`FOR SELECT`, `FOR INSERT`, `FOR UPDATE`, `FOR DELETE` — never a catch-all `FOR ALL` policy!):** Every policy fails closed whenever `flexcrm.active_role_slug` is NULL, empty `''`, or unknown (`NULLIF(pg_catalog.current_setting('flexcrm.active_role_slug', true), '') IS NOT NULL`). **11 GC commercial tables** (`cns_wbs_nodes`, `cns_intercompany_contracts`, 5 `cns_estimate*` tables, `cns_change_orders`, 2 `cns_request*` tables, `cns_external_submissions`) are hard-denied across S/I/U/D; **6 subcontractor-scoped tables** split cleanly into 3 read-only (`cns_subcontractor_access`, `cns_objects`, `cns_work_orders`: `SELECT` own active non-revoked/non-expired grant only, `INSERT`/`UPDATE`/`DELETE` hard-denied) and 3 limited-write (`cns_works` [INSERT/UPDATE only own `contractor_crm_company_id` & `qc_status='logged'`, **0 DELETE**], `cns_ks_acts` [own `subcontract_inbound`/`subcontract_outbound` in `draft|in_review`, **0 DELETE**], `cns_ks_act_lines` [via own `draft|in_review` act, **0 DELETE**]).
     2. **Vaulter ACL:** limits access strictly to `/04_Фотофиксация/WO-<id>`.
     3. **Chatom ACL:** limits access strictly to assigned WO channels.
     4. **Exact 17 Boundary-Free Construction MCP Tools (`construction.*`, `cns.*` permissions):** `McpHub` exposes the exact canonical 17 tools (`7` read, `4` reversible HITL, `2` compute-metered gated by `vert.construction.smeta_ai`, `3` irreversible HITL, `1` external egress **`construction.submit_external_package`** gated by `cns.external.submit` + `vert.construction.external_submit`), hiding estimate/budget/egress tools from `cns_subcontractor_viewer` and returning stripped object DTOs without contract amounts.
3. **L2 Holding Dual-Projection Intercompany Mirroring (`cns_intercompany_contracts`):**
   - When GC Company A awards a work order to internal Sister Company B inside the same `acc_<hex>`, outbox projection runs under a separate `TenantSqlTransaction` (`SET LOCAL flexcrm.company_id = B`, **zero `BYPASSRLS`**), projecting **only** subcontract scope and subcontract unit rates into Company B; Company A's client estimate and GC margin remain physically absent from Company B's rows. Company B's signed `subcontract_outbound` KS-2 mirrors back as `subcontract_inbound` in Company A.
4. **402-ФЗ `HTTP 423 Locked` Archive & Purge Guard (`L3-04`):**
   - Approved estimates and signed KS acts hold headroom in their existing pending states (KS-2 stays in **`pending_sign`** — zero separate unmapped intermediate FSM state!) until `office-files.templates.render_from_snapshot` (carrying mandatory `legal_hold_policy`: `repair_5y | oks_permanent | gph_50y`) atomically commits the immutable revision AND `files.doc_legal_holds` in one transaction and emits `files.render.completed`, transitioning KS-2 to `signed_locked`. `trg_cns_estimates_immutable` and `trg_cns_ks_acts_guard_fn` raise `55000 CNS_LEGAL_HOLD_402FZ` on any deletion attempt while a Legal Hold is active (`repair_5y`, `oks_permanent` [`legal_hold_until IS NULL`], or `gph_50y`).
   - `onPurge()` invokes `apps/office-files` Vaulter `NodeDeletionGuard::evaluateHoldBatch()` (backed by host table `files.doc_legal_holds` + upstream `NodeDeletionGuard` SPI across all 5 Vaulter deletion paths, `P0.4`) and checks DB holds. Any active hold rolls back `onPurge()` to `disabled_readonly` returning **`HTTP 423 Locked`**. Only when 100% clear + Dual-Control approved does `onPurge()` delete rows in 500-row reverse-dependency batches (never `TRUNCATE` / `DROP TABLE`) and clear `org.mod_records ORDER BY seq DESC`.

#### Real-Code Verification / Constraints
- Reconciles `C-1`/`C-2`/`C-3`/`C-7` & `L2-07`/`L2-08`/`L2-35`: unified runtime role `crm_core_runtime`, unified `flexcrm.*` GUCs (`flexcrm.visible_company_ids`, `flexcrm.company_id`, `flexcrm.active_role_slug`, `flexcrm.actor_crm_company_id`), host-owned `files.doc_legal_holds` paired with product-neutral `vaulter` `NodeDeletionGuard` SPI (`P0.4`), full **17-physical-table schema (`11` GC commercial hard-denied + `6` subcontractor-scoped) + 4 logical projections**, and exact **17** Construction MCP tools (`cns.*` permissions, `vert.construction.smeta_ai`, `construction.submit_external_package`).
- Tariffler gates under `slot = 'app:construction'` (`exemptsSuperAdmin: false`): `vert.construction.enabled` (Class A), `vert.construction.objects.max` (Class B), `vert.construction.smeta_ai` (Class A), `vert.construction.smeta_runs.monthly` (Class D), `vert.construction.external_submit` (Class A + Proxyma GCRA).

#### Rejected Alternatives
- **Using `BYPASSRLS` or Holding-Read Joins for Subcontractor Visibility:** Leaks GC client estimates and profit margins across legal entities.
- **Putting `v_legal_holds` Table Inside Upstream `vaulter`:** Violates zero product-specific coupling in shared upstream packages; SPI-only `NodeDeletionGuard` keeps `vaulter` generic.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`vert_construction`), `apps/office-files` (`files.doc_legal_holds`, `vertical_object` drive), `apps/comms-social` (`vertical_discussions`), `apps/ai-gateway` (MCP filtering).
- **Phases & Tasks:** `Phase 00` (`P0.4`), `Phase 09` (`P9.3`, `P9.4`, `P9.7`).

---

## ADR-069: KS-2 Anti-Overbilling Trigger, CO-Safe Composite `UNIQUE`, and Cumulative KS-3

#### Status
Accepted (Frozen for `Phase 09` — Mandatory Financial Integrity Invariant)

#### Context
In construction billing, multiple foremen or PTO engineers frequently assemble and submit overlapping KS-2 progress acts concurrently against the same estimate line items. Application-level `SELECT SUM(accepted_qty)` checks under PostgreSQL `READ COMMITTED` suffer write skew, allowing cumulative accepted quantities to exceed 100% of contract estimate quantities; naive unordered row locking causes `40P01` deadlocks; and a naive `UNIQUE(company_id, ks_act_id, estimate_item_id)` constraint blocks legally valid acts that split remaining base estimate quantity and approved Change Order (допсоглашение) overflow quantity in the same period.

#### Decision
1. **Deterministic Pessimistic Anti-Overbilling Trigger (`verify_ks_items_headroom`):**
   - `verify_ks_items_headroom(p_company_id, p_act_direction, p_item_ids)` (`SECURITY INVOKER`) locks all referenced parent `cns_estimate_items` rows strictly in **`ORDER BY id ASC FOR NO KEY UPDATE`** order, eliminating both `READ COMMITTED` write skew and `40P01` circular deadlocks under 50 concurrent signing transactions.
   - Invoked from `trg_cns_ks_act_lines_anti_overbilling` (`AFTER INSERT OR UPDATE` on `cns_ks_act_lines`) when parent act is `pending_sign` and from `trg_cns_ks_acts_status_anti_overbilling` (`AFTER UPDATE` on `cns_ks_acts`) on transition into `{pending_sign, signed_locked}`.
   - Enforces three hard invariants across all active acts (`status IN ('pending_sign', 'signed_locked', 'sent_edo', 'counterparty_signed')`) scoped by `(company_id, act_direction)`:
     1. Every non-null `change_order_id` MUST exist in `cns_change_orders` with `status = 'approved'` on the exact same `estimate_id` (else `SQLSTATE 23514`, `CNS_CHANGE_ORDER_NOT_APPROVED`).
     2. **Base Quantity Headroom:** `SUM(accepted_qty) FILTER (WHERE change_order_id IS NULL) <= item.qty` (else `SQLSTATE 23514`, `CNS_CHANGE_ORDER_REQUIRED`).
     3. **Total Quantity Headroom:** `SUM(accepted_qty) <= item.qty + item.approved_co_delta_qty` (else `SQLSTATE 23514`, `CNS_OVERBILLING_LIMIT_EXCEEDED`).
   - **Hardened Immutability, Immutable `ks_act_id` & Forward-Only KS-2 Header FSM (`L2-24`, `L3-04`):**
     - `trg_cns_ks_act_lines_guard_fn()` (`BEFORE INSERT OR UPDATE OR DELETE`) locks the target act header `FOR SHARE` and rejects any mutation when status is in `{signed_locked, sent_edo, counterparty_signed}` (`55000 CNS_KS_ACT_IMMUTABLE`). On `UPDATE` when `NEW.ks_act_id IS DISTINCT FROM OLD.ks_act_id` (or `company_id` changes), it locks **BOTH** `OLD` and `NEW` act headers in deterministic `ORDER BY id ASC FOR UPDATE`, strictly enforces **immutable `ks_act_id` on pending/signed lines** (raising `55000 CNS_KS_ACT_IMMUTABLE` whenever `OLD` status is in `{pending_sign, signed_locked, sent_edo, counterparty_signed}` or `NEW` is locked), and re-validates headroom on permitted draft moves.
     - `trg_cns_ks_acts_guard_fn()` (`BEFORE UPDATE OR DELETE`) enforces a **forward-only KS-2 header FSM** (`draft → in_review|cancelled`, `in_review → draft|pending_sign|rejected|cancelled`, `pending_sign → in_review|signed_locked|rejected|cancelled`, `signed_locked → sent_edo` [NEVER reverting `signed_locked` to editable states!], `sent_edo → counterparty_signed|rejected`; terminal `{counterparty_signed, rejected, cancelled}` have `0` outgoing transitions) plus a strict post-signature mutable field allowlist (`status` [forward-only], `legal_hold_id`, `legal_hold_until`, `updated_at` ONLY — any financial or identity edit raises `55000 CNS_KS_ACT_IMMUTABLE`). **Atomic Hold-Before-Lock (`L3-04`):** Signing uses the existing headroom-reserving **`pending_sign`** state while awaiting `office-files.templates.render_from_snapshot` until idempotent atomic held-artifact receipt **`files.render.completed`** (carrying `vaulter_ref` + `legal_hold_id`) transitions the header to **`signed_locked`** — **zero separate unmapped intermediate state** exists in the FSM!
2. **CO-Safe Composite `UNIQUE` on `cns_ks_act_lines` (`C-10` Fix):**
   - Replace naive `(company_id, ks_act_id, estimate_item_id)` uniqueness with a functional unique index:
     ```sql
     CREATE UNIQUE INDEX uq_cns_ks_act_lines_item_co
         ON vert_construction.cns_ks_act_lines (
             company_id,
             ks_act_id,
             estimate_item_id,
             COALESCE(change_order_id, '00000000-0000-0000-0000-000000000000'::uuid)
         );
     ```
   - Enables a single KS-2 act to cleanly carry one line exhausting the remaining base estimate quantity (`change_order_id IS NULL`) alongside one or more lines drawing from distinct approved Change Orders (`change_order_id = CO-1`, etc.) without violating uniqueness or bypassing either headroom check.
3. **Cumulative KS-3 + 22% VAT (425-ФЗ) + Retentions:**
   - KS-3 (`cns_ks_acts`, `act_kind IN ('ks3', 'ks2_ks3_bundle')`) persists exact `bigint` kopek totals: `cum_since_start_excl_vat_minor`, `cum_since_year_excl_vat_minor`, `period_excl_vat_minor`, `vat_rate_bps` (default **`2200`** = 22% per 425-ФЗ from `2026-01-01`; `2000` permitted strictly for corrective acts referencing pre-2026 periods), `period_vat_minor`, `period_incl_vat_minor`, `retention_minor`, `advance_offset_minor`, `gc_fee_minor`, and `net_payable_minor`.
   - DB `CHECK` constraints enforce `period_incl_vat_minor = period_excl_vat_minor + period_vat_minor` and `net_payable_minor = period_incl_vat_minor - retention_minor - advance_offset_minor - gc_fee_minor`.
   - Mandatory golden regression vector: `100,000,000` kop excl. VAT → `22,000,000` kop VAT (22%) → `122,000,000` kop incl. VAT → `6,100,000` retention (5%) → `36,600,000` advance offset (30%) → `4,880,000` GC fee (4%) → **`74,420,000` kop (`744,200.00 ₽`)** net payable.

#### Real-Code Verification / Constraints
- Laravel `^13.44` provides native `lockForNoKeyUpdate()` aligned with PG 19 `FOR NO KEY UPDATE` (allowing concurrent FK child reads without blocking unrelated references).
- `SQLSTATE 23514` (`CNS_OVERBILLING_LIMIT_EXCEEDED` / `CNS_CHANGE_ORDER_REQUIRED`) maps cleanly to RFC 9457 HTTP `409 Conflict`.
- Concurrency CI test runs 50 parallel DB connections signing KS-2 acts against a single `estimate_item_id`, asserting zero overbilling and zero `40P01` deadlocks.

#### Rejected Alternatives
- **Application-Level `SUM()` Check Under `READ COMMITTED`:** Deterministically fails under concurrent KS-2 submission due to MVCC snapshot write skew.
- **Unordered `FOR UPDATE` Locking or Table-Level Locks:** Causes `40P01` deadlocks or serializes unrelated construction objects.
- **Naive `UNIQUE(company_id, ks_act_id, estimate_item_id)`:** Prevents booking base remainder + Change Order overflow within the same billing period.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`vert_construction`), `apps/office-files` (KS-2/KS-3 Typst/DOCX rendering via Wire outside TX).
- **Phases & Tasks:** `Phase 09` (`P9.4`, `P9.7`), `Phase 10` (`P10.2`).

---

## ADR-070: 421/pr Smeta Pipeline and `Proxyma` External Egress With Client-Side UKEP

#### Status
Accepted (Frozen for `Phase 00` / `Phase 09`)

#### Context
Construction estimates in Russia must comply with Minstroy Order 421/пр (rev. 42/пр `30.01.2026`), 812/пр (rev. 209/пр) & 774/пр (rev. 210/пр eff. `20.10.2026`), 22% VAT (425-ФЗ), `.gge` v3.01 XML/XSD, and FNS `ЕД-7-26/691@` — and must be editable interactively in `vaulter-sheets` without corrupting conditional formatting (Univer `#1659`). Real-code audits revealed that `agenthub`'s existing `SmetaValidator`/`SmetaRepairExecutor` only validates flat LLM audit JSON at stale `20%` VAT with 6-decimal `BoundedDecimal` (not 7-decimal 421/пр BIM/RIM or Univer patches), while `vaulter-sheets` already implements `PublishCellProjection` and CSV CWE-1236 defense. Meanwhile, external submission to Diadoc, SBIS, Glavgosexpertiza ECPE, and EIS 44-ФЗ requires legally binding client-side UKЭP signatures (63-ФЗ) and strict zero-duplicate dispatch semantics.

#### Decision
1. **421/пр (2026) Smeta Pipeline (`AgentHub` Upgrade + Univer CF-Safe Worktree + KnowKit `catalog_mounts`):**
   - **Exact 421/пр BIM/RIM Math (`numeric(18,7)`, Zero Float):** Combined coefficients and resource quantities round to **7 decimal places** (`ROUND_HALF_UP`); `ПЗ = ОЗП + ЭМ + МАТ` (`ЗПМ <= ЭМ`, never double-counted); `ФОТ = ОЗП + ЗПМ`; NR (812/пр) & SP (774/пр) computed per line from current FOT with configurable `nr_sp_rate_mode` (`scale_2|integer|scale_7`); KA quote freshness `<= 6 months` (`<= 12 months` for PP #223 special-status equipment until `31.12.2026`); banned legacy MDS `0.7`/`0.9` coefficients; `22%` VAT. Verified against golden BIM (`291,126,459` kop) and RIM (`264,862,323` kop) calculation vectors.
   - **Remediation of `agenthub` Real-Code Gaps & Neutrality Boundary (`PR-AH1` in `P0.5` + Regional Driver in `P9.4`/`P9.5`, `Q1`, `L1-27`):** Upstream `agenthub` remains **100% jurisdiction-neutral** (widening `BoundedDecimal` from `{1,6}` to `{1,7}`, adding generic preset loading & validation interfaces, CWE-1236 formula-injection scanner in `xlsx_normalizer`, and `bwrap --unshare-all --new-session`, verified by neutral fixtures), while dated RU 22% VAT and `421pr_2026` BIM/RIM + `.gge` v3.01 XSD presets and deterministic `vaulter-sheets` cell patches live strictly in FlexCRM's regional driver (`modules/verticals/Construction` / `ai-gateway`, never relying on raw LLM self-repair loops).
   - **Univer CF-Safe Worktree (`vaulter-sheets` `PR-VS1`):** Consume existing `PublishCellProjection` (`v_sheets_projection_*`) and non-disableable CSV CWE-1236 defense (`D-VS1`). Route value/formula repairs via `value_only_safe` (`SetRangeValues`, `<= 2,500` cells/batch, `<= 10k` cells/cmd, `<= 32 MiB` snapshot) and structural row insertions/deletions via the **CF-Safe Worktree Protocol** (snapshot CF rules → RefRange shift → clear CF → mutate → restore CF → HITL diff).
   - **Normative RAG (`ai.ai_catalog_mounts`):** Mount read-only normative bases (`mnt_rf_421pr_2026`, `mnt_rf_812_774_2026`, `mnt_rf_fsnb2022_gesn`, `mnt_rf_snip_gost`) from central `flexcrm_catalogs` via `KnowKit` `CatalogMountResolver` SPI with zero per-tenant vector duplication (see [ADR-058](./07-ai-mcp-rag-egress.md#adr-058-grounded-multi-resolution-rag-persistent-pgvector-hnsw-3-stage-live-acl-and-fair-queued-ocr)).
2. **Governed External Egress (Narrow `SECURITY DEFINER` `ai_pxm.claim_send_locked_v1` + `CommitLatch` + Client-Side UKЭP + `unknown_reconcile`, `L3-11`):**
   - **Client-Side UKЭP Signing (63-ФЗ):** UKЭP private keys NEVER touch FlexCRM servers. Users sign via CryptoPro Browser Plugin / DSS / HSM; the detached CAdES-BES / CAdES-X Long Type 1 signature is stored in `cns_external_submissions.signature_blob_ref` (`signature_cert_thumbprint`) and verified cryptographically **before** entering `hitl_pending` (also exposed via strict-HITL MCP tool **`construction.submit_external_package`**).
   - **HITL + Single-TX Narrow `SECURITY DEFINER` Joint Claim (`ai_pxm.claim_send_locked_v1`, `L3-11`):** Following AgenTools 2-phase HITL `ConfirmationGate`, a single tenant PG transaction in `acc_<hex>` locks `cns_external_submissions FOR UPDATE` and invokes the narrow `SECURITY DEFINER` routine **`ai_pxm.claim_send_locked_v1(...)`** (`SET search_path = pg_catalog, ai_pxm, pg_temp`, owned by `ai_gateway_owner`, `EXECUTE` granted narrowly to `crm_core_runtime`/`crm_core_worker` with **0 raw table grants on `ai_pxm.*`**, preserving `V6` & `W12`!), atomically verifying `flexcrm.account_id`/`flexcrm.company_id`, checking `ai_pxm.pxm_budgets` GCRA (e.g., SBIS `<= 10 req/min`: `emission_interval = 6,000,000 µs`, `burst = 3`, `burst_window = 18s`) + 4-scope Circuit Breaker, and minting `pxm_permits(status = 'authorized')` (`tenant_key = <account_id>:<company_id>`).
   - **`CommitLatch` & Single-Shot Dispatch:** `CommitLatch` (outermost TX level 0, non-serializable/non-cloneable) enforces **zero HTTP, DNS, or secret decryption inside DB TX**. Post-commit `PhysicalHttpTransport` dispatches once with SSRF IP pinning (`CURLOPT_RESOLVE`/`CURLOPT_CONNECT_TO`), `CURLOPT_FOLLOWLOCATION = false`, zero `SOCKS5h`, `origin_bundles` (Russian Trusted Root CA), and client mTLS (`PR-PX1`) to internal `gost-egress-gateway` (Nginx + CryptoPro CSP 5.0) for GOST TLS endpoints.
   - **Strict `unknown_reconcile` No-Auto-Retry Rule:** Any timeout or worker crash post-authorization transitions `cns_external_submissions.status` to **`unknown_reconcile`**. Automated re-`POST` is **hard-banned** (preventing duplicate legally signed acts/submissions); recovery uses strictly read-only `construction.reconcile_submission` (`reconcile_proxyma_submission` via `pxm_reconcile_cursors`) resolving to `reconciled_confirmed` or `reconciled_not_found`.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/agenthub`: `smeta_validator.rs`, `repair.rs`, `smeta-auditor-421pr.toml` (`vat_rate="0.20"`), `smeta_audit_result.v1.schema.json` (`{1,6}` decimals) confirm `D-AH1..D-AH5` (`PR-AH1` in `P0.5`).
- Verified in `~/projects/packages/vaulter-sheets`: `PublishCellProjection` (`SheetsModule.php:57,58,115`) and CSV CWE-1236 (`csv.ts:41-49`) ALREADY exist (`D-VS1`); only the CF-Safe Worktree RefRange helper is required in `P0.4`.
- Verified in `~/projects/packages/proxyma`: `origin_bundles`/`proxy_bundles` already exist (`D-PX1`); `ConstructionOwnerAuthority` implements `OwnerAuthority` + `SqlConnectionParticipant` (`D-PX3`) delegating its in-TX claim exclusively to narrow `SECURITY DEFINER` **`ai_pxm.claim_send_locked_v1(...)`** (`0` raw `ai_pxm.*` table grants for `crm_core_runtime`/`crm_core_worker` under `V6`/`W12`, `L3-11`); client mTLS cert options added in `PR-PX1` (`P0.8`).

#### Rejected Alternatives
- **Relying on LLM JSON Self-Repair for 421/пр Math:** Floating/probabilistic LLM arithmetic fails Glavgosexpertiza kopek tolerances.
- **Direct Row Mutations on Univer Sheets With Conditional Formatting:** Fragments CF rules (Univer `#1659`).
- **Auto-Retrying Timed-Out `POST` Calls to Diadoc/SBIS/GGE/EIS:** Creates duplicate legally binding financial/expertiza submissions.
- **Server-Side UKЭP Private Key Custody:** Violates 63-ФЗ key-holder control requirements.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`vert_construction`), `apps/office-files` (`vaulter-sheets`), `apps/ai-gateway` (`AgentHub`, `KnowKit`, `ai_pxm` Proxyma).
- **Phases & Tasks:** `Phase 00` (`P0.4`, `P0.5`, `P0.8`), `Phase 09` (`P9.4`, `P9.5`, `P9.6`).

---

## ADR-071: Corporate Calendar Two-Phase DST `RecurrenceEngine`, Partial GiST Resource Booking, and 156-FZ Consents

#### Status
Accepted (Frozen for `Phase 09` — Safety Invariants `#9`, `#11`, `#13`)

#### Context
Corporate scheduling across Russian and international timezones encounters severe subtle failure modes: `rlanvin/php-rrule` in zoned mode triggers PHP 8.1+ `timelib` fall-back fold bugs (`#120`, picking the 2nd hour instead of the 1st), lacks floating DTSTART (`#75`), and accepts CPU-exhausting RRULE DoS payloads; PostgreSQL 19 temporal `WITHOUT OVERLAPS` lacks partial `WHERE` predicate support (and `FOR PORTION OF` was omitted in PG 19.0), preventing audit retention of cancelled bookings; and Russian Federal Law 156-ФЗ (eff. `2025-09-01`) prohibits bundling external guest personal-data consent into terms acceptance, carrying KoAP Art. 13.11 fines up to `1.5M RUB`.

#### Decision
1. **16-Table `office_ops.cal_*` Schema & `WakeupDriver`:**
   - Deploy 16 tables (12 base + 4 aux) in `office_ops` (`acc_<hex>`, `ENABLE + FORCE RLS` via unified `flexcrm.*` GUCs under `crm_core_runtime`, explicit `SchemaSet` prerequisite on `org`, zero `float`, UUIDv7 PKs, stored `email_normalized` avoiding non-`LEAKPROOF` `lower()` under RLS). All background work (reminders, horizon extension, hold expiry, sync, rotation audit) executes strictly through unified `tasks.sys_wakeups` (`WakeupDriver`, 0 per-module cron).
2. **Two-Phase DST-Safe `RecurrenceEngine` (`#11`) & RRULE Firewall:**
   - **Phase 1:** Expand candidate local wall-clock occurrences via `rlanvin/php-rrule` in **synthetic UTC** (`+26h` `UNTIL` pad).
   - **Phase 2:** Resolve each wall-clock `(Y,M,D,h,m,s)` against the event's IANA timezone using `DateTimeZone::getTransitions($ts - 86400, $ts + 86400)` + round-trip verification:
     - *Spring-Forward GAP:* `rfc5545_omit` skips non-existent wall times without consuming `COUNT` (explicit single events / DTSTART shift forward with `dst_adjusted = true`).
     - *Fall-Back FOLD:* Deterministically selects `min(utc_pre, utc_post)` (`fold = 0`, pre-transition offset per RFC 5545 §3.3.5).
   - **RRULE Firewall:** Allow only `DAILY|WEEKLY|MONTHLY|YEARLY` (`SECONDLY/MINUTELY/HOURLY` → `422 cal_rrule_dos_or_invalid`), `INTERVAL 1..1000`, `COUNT <= 10000`, `BYxxx <= 64`, forbid `COUNT + UNTIL`, `MAX_CANDIDATE_STEPS = 5000`, `MAX_INSTANCES = 1000`.
   - **`this_and_following` Split & tzdata Sync:** Clamp master M1 with UTC `UNTIL = prev_occ`, spawn M2 (`new ical_uid`, shared `series_root_id`, `COUNT = max(1, N - K)`), and re-parent metadata overrides via `overridden_fields[]`. Synchronize container PHP (`0.system`) and PG 19 (`--with-system-tzdata`), triggering future-only re-materialization on `cal_events.tzdata_version` change. Maintain a 12-month rolling horizon `[max(dtstart, now - 30d), now + 366d]` extended by `WakeupDriver` `cal.horizon.extend` (reads beyond 12m capped at `<= 93d` lazy in-memory).
3. **PG 19 Partial `EXCLUDE USING gist` Resource Booking (`#9`) & v1 No-Recurring Guard (`#13`):**
   - Enforce zero double-booking at the storage layer via `ext.btree_gist`:
     ```sql
     CONSTRAINT excl_cal_resource_bookings_no_overlap
         EXCLUDE USING gist (resource_id WITH =, slot WITH &&)
         WHERE (status IN ('held', 'confirmed'))
     ```
     on finite half-open `[)` `tstzrange` (`NOT isempty`, `NOT lower_inf`, `NOT upper_inf`).
   - Map `SQLSTATE 23P01` via `ResourceBookingConflictMapper` → RFC 9457 `409 Conflict` (`cal_resource_slot_conflict`) stripping PG `DETAIL` (zero leakage of conflicting meeting identity). Expire stale `held` rows via `WakeupDriver` (`cal.resource_booking.expire_hold`) plus hot-path self-healing inside TX on collision.
   - **v1 No-Recurring Guard (`#13`):** Reject recurring resource booking requests with `422 cal_resource_recurring_not_supported_v1` while staging nullable `event_instance_id` and `booking_group_id` columns for v2 per-instance GiST booking (180d window).
4. **FreeBusy Sweep-Line, Public Booking, and 156-ФЗ `cal_booking_consents`:**
   - `O((N+M) log(N+M))` sweep-line (`K <= 20` participants, `<= 62d` window; `view_busy` SQL projects strictly timestamps/slot/transparency/status; `[-120m, +120m]` buffer pre-fetch fixing Cal.com `#29532`; `Fixed_intersection ∩ RR_union` fixing Cal.com `#29797`; integer weighted RR compensation).
   - Public URLs use 256-bit CSPRNG `public_token` (never `uuidv7()`, never embedding `company_id`), resolved via narrow `SECURITY DEFINER` `office_ops.resolve_public_booking_token(p_token)` → standard `TenantSqlTransaction` (unknown → unified `404`; OWASP API4 Redis rate limits `60/m` IP+token, `300/m` token, max `5` active holds → `429 + Retry-After`). Two-phase `cal_booking_holds` (`600s` TTL, partial GIST on `assigned_host_user_id` fixing Cal.com `#24519`).
   - External guests (`is_external_guest = true`) require a separate unchecked **156-ФЗ PDn consent checkbox** persisted to immutable `cal_booking_consents` (`pdn_consent_version`, `pdn_consent_text_sha256`, `guest_ip_masked`, 3-year Rosarkhiv #236 retention), enforced by DB `CHECK (NOT (status = 'confirmed' AND is_external_guest) OR consent_id IS NOT NULL)`.

#### Real-Code Verification / Constraints
- Verified PG 19.0 temporal feature matrix: `WITHOUT OVERLAPS` does not support partial `WHERE` predicates and `FOR PORTION OF` is absent in PG 19.0, confirming `ext.btree_gist` partial `EXCLUDE USING gist` as the canonical mechanism.
- Unified with `C-1`/`C-2`/`C-5`: `office_ops` uses `crm_core_runtime` and unified `flexcrm.visible_company_ids` / `flexcrm.company_id` GUCs, with `SchemaSet::$prerequisiteSets` declaring dependency on `org`.

#### Rejected Alternatives
- **Direct Zoned `rlanvin/php-rrule`:** Produces `+1h` errors on fall-back DST, corrupts `COUNT` on spring gaps, and permits RRULE DoS.
- **PG 19 `WITHOUT OVERLAPS` or `SERIALIZABLE` SSI Without GiST:** Cannot exclude cancelled/expired audit rows (`WITHOUT OVERLAPS`) or causes false `40001` aborts on non-overlapping bookings of the same room (SSI).
- **Boolean Consent Column on Ephemeral `cal_booking_holds`:** Destroys 156-ФЗ legal proof upon hold expiration/cleanup.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Calendar` in `office_ops`, `tasks.sys_wakeups`), `apps/comms-social` (`cal.reminder.fired` → Reverb WS).
- **Phases & Tasks:** `Phase 09` (`P9.1`, `P9.7`).

---

## ADR-072: Atomic `MeetingPairService` and 3-Phase Zero-I/O-TX CalDAV Sync

#### Status
Accepted (Frozen for `Phase 09` — Safety Invariants `#10`, `#12`)

#### Context
CRM meetings represent a single user action that must stay strongly consistent across both `office_ops.cal_events` and `crm.crm_activities` + `crm_timeline`. Asynchronous queue-based pairing creates visible deal/calendar drift and lost timeline entries (Bitrix24 failure mode), while naive cross-table updates trigger `40P01` deadlocks between Deal UI and Calendar UI. Externally, bidirectional CalDAV/Google/MS Graph synchronization risks infinite echo-loops (when servers reformat `.ics` and change ETags), PgBouncer pool exhaustion if HTTP runs inside DB transactions, and credential compromise if sync secrets are stored weakly or never rotated.

#### Decision
1. **Atomic `MeetingPairService` (`cal_events → crm_activities` + Sync `TimelineWriter`):**
   - Execute meeting creation/updates inside a **single PostgreSQL 19 transaction** via zero-baseline Deptrac contracts `Crm\Contracts\{MeetingActivitySyncPort,TimelineWriterPort}` (zero cross-schema PG FK).
   - Acquire transaction-scoped **`pg_try_advisory_xact_lock(9010, sha256_int4)`** (never `hashtext()`, never session-level lock under PgBouncer; contention immediately returns RFC 9457 `409 command_in_progress`).
   - Enforce strict deterministic row-lock ordering: **`office_ops.cal_events FOR UPDATE` ALWAYS BEFORE `crm.crm_activities FOR UPDATE`**, eliminating `40P01` deadlocks.
   - Enforce same-company L2 integrity (`cal_calendars.company_id === crm_entity.company_id`, else `422 cross_company_pairing_forbidden`), synchronously write `crm_timeline`/`crm_timeline_targets`, and retain live calendar events & room bookings when a CRM deal is deleted/archived (detaching the reference unless explicit `cancel_linked_meetings = true`).
2. **3-Phase Zero-I/O-in-TX External Sync (`sabre/dav 4.7.1+`, JCS Echo Suppression `#10`):**
   - **Stage 1 — Pull (Strictly Outside TX):** CalDAV RFC 4791/6578 `DAV:sync-collection` + `calendar-multiget` (falling back to `PROPFIND` + ETag on `403`/`410`, or `getctag` for non-RFC-6578 servers like Zimbra). v1.1 adapters: Google (`singleEvents = false`, strictly `PATCH` — never `PUT` — on `_R` sub-series) and MS Graph (`Prefer: IdType="ImmutableId"`, `nextLink` duplicate-ID circuit-breaker, `10s` Redis webhook debounce).
   - **Stage 2 — Local Reconcile (Inside TX, Zero Network I/O):** Acquire `pg_try_advisory_xact_lock(9020, conn_key)`. Compute RFC 8785 JCS canonical hash `jcs-sha256-v1:<sha256>` over normalized event semantics; suppress echo loops whenever `incoming_hash === last_synced_hash || etag === last_pushed_etag` (`#10`). Execute idempotent `UPSERT` on `cal_sync_event_map(connection_id, external_uid)` (PG 19 `ON CONFLICT DO SELECT FOR UPDATE`), field-level 3-way merge (`remote_wins_with_audit` default), and preserve verbatim `raw_ical`.
   - **Stage 3 — Outbound Push (Strictly Outside TX):** Claim `cal_sync_outbound_intents` (`FOR UPDATE SKIP LOCKED` → `in_flight`), commit TX, then execute HTTP `PUT` with `If-Match` (HTTP `412 Precondition Failed` triggers Stage 1 pull).
   - **Embedded CalDAV Server:** Expose `/caldav/*` and `/.well-known/caldav` via `sabre/dav 4.7.1+` (`FlexCrmCaldavBackend implements SyncSupport`, backed by monotonic `cal_calendar_changes.sync_token_seq` and Argon2id app-passwords pinned to `(account_id, company_id, user_id, active_role_id)`).
3. **XChaCha20-Poly1305 Credentials & 180d/365d Rotation Audit (`#12`):**
   - Encrypt remote sync credentials in `cal_sync_connections` using `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt` (24-byte random nonce, `AAD = account_id|connection_id|secret_key_version`, preventing cross-row ciphertext transplant).
   - Daily `WakeupDriver` `cal.sync.secret_rotation_audit` transitions `rotation_status` to `soft_due` at `>= 180d` and `overdue_alert` + `CRITICAL` audit event in `audit.sys_audit_log` at `> 365d` (`#12`).

#### Real-Code Verification / Constraints
- Mandatory Phase 09 CI cards `EC-11` (parallel deal/calendar edit → `409 command_in_progress`, 0 deadlocks), `EC-12` (CalDAV reformatting echo-loop suppression), `EC-13` (Google `_R` `PATCH` / Graph `nextLink` breaker), and `EC-14` (`180d`/`365d` rotation audit).
- PG 19 `ON CONFLICT DO SELECT FOR UPDATE` syntax verified in Phase 0 PG 19 CI image (`C-9`).

#### Rejected Alternatives
- **Queue-Based Eventual Consistency for Deal/Calendar Pairing:** Causes split timeline history and orphan meetings under worker retries.
- **ETag-Only Echo Detection:** Triggers infinite sync ping-pong whenever CalDAV servers canonicalize or reorder `.ics` properties on write.
- **HTTP `PUT` Inside Open DB Transactions:** Starves PgBouncer transaction pools and causes split-brain when local commit fails after remote write succeeds.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`office_ops`, `crm`, `tasks.sys_wakeups`), `apps/comms-social` (`audit.sys_audit_log`).
- **Phases & Tasks:** `Phase 09` (`P9.1`, `P9.7`).

---

## ADR-073: RU Time and Attendance 144-FZ Overtime Cliff, Day Session FSM, and Confirmed-Only T-13

#### Status
Accepted (Frozen for `Phase 09` — Safety Invariants `#44`, `#49`, `#50`)

#### Context
Russian labor law imposes strict statutory timekeeping rules: Federal Law 144-ФЗ (eff. `2026-09-01`) introduces a conditional `120h → 240h` annual overtime cliff (requiring collective agreement + SOUT hazard class `<= 3.2`, mandatory Art. 185.1 medical-exam day above 120h, and strictly `×2.0` overtime pay from hour 121+); Order #588н, Art. 95, Art. 104, Art. 108/109, and RF Govt Decrees #1466 (2026) & #1187 (2027) govern norm reductions, night/holiday splits, and unpaid vs paid pauses; and 402-ФЗ requires immutable T-13 timesheet archives (`5y` standard / `50y` hazardous SOUT 3.1–4). Conflating auto-closed sessions, absences, or CRM task timelogs into T-13 fabricates payroll hours and triggers labor-inspection penalties.

#### Decision
1. **16-Table `office_ops.att_*` Schema (Zero Float, Tariffler `slot = 'app:attendance'`):**
   - Deploy 16 tables (7 base + 9 aux) in `office_ops` gated by `attendance.core.enabled`, `att.timesheet_history_months`, and `att.work_schedules_max`. All durations/ratios are strictly integer (`weekly_norm_minutes % 5 = 0` per Order #588н, `fte_bps` `1..10000`, integer minutes).
   - Enforce `ENABLE + FORCE RLS` under `crm_core_runtime` and unified `flexcrm.*` GUCs. On the 2 hybrid federal/company tables (`att_production_calendar_years`, `att_production_calendar_days`), split policies explicitly into `FOR SELECT` (`company_id IS NULL OR company_id = ANY(...)`) and separate `FOR INSERT`/`FOR UPDATE`/`FOR DELETE` (`company_id = ...`) avoiding redundant `OR` evaluation (`C-11`).
2. **4 Schedules, Versioned 2026/2027 Production Calendars, and 144-ФЗ `120h/240h` Cliff:**
   - Support 4 schedules (`fixed`, `shift`, `summed` [Art. 104 with `norm_reduction_policy` & `summed_ot_method`], `part_time` [Art. 95 pre-holiday clamp `max(0, floor(base * fte_bps / 10000) - 60)` — no negative carryover]), resolved by deterministic priority: (1) user direct assignment → (2) deepest `org_departments` `ltree` ancestor (`is_primary = true`) → (3) `is_company_default = true`, guarded by `att_schedule_assignments` GIST non-overlap.
   - Seed versioned `att_production_calendar_{years,days}` distinguishing `federal_holiday`, `regional_holiday` (Art. 6), `transferred_weekend`, `transferred_workday`, and `pre_holiday` (`-60m`), including Decree #1466 (2026: 247 workdays, 4 pre-holidays, `118,320m` 40h norm; 30.12 full day) and Decree #1187 (2027: 6-day skips Saturday transfers; Sat before weekend `<= 300m` Art. 95 p.3).
   - **144-ФЗ `att_overtime_ytd_ledger`:** Daily cap `240m` (4h); annual cap `7,200m` (120h) or up to `14,400m` (240h) **strictly iff** `collective_agreement_240h_enabled = true` AND `sout_hazard_class <= '3.2'` (`3.3`/`3.4` hard-capped `7,200m`). Exceeding `7,200m` sets generated `medical_exam_day_entitled = true` (Art. 185.1) AND forces strictly `×2.0` (`overtime_150_minutes = 0`) from hour 121+ (golden vector: `ytd_before = 7140m` + `180m` → `overtime_150 = 60m`, `overtime_200 = 120m`).
3. **Day Session FSM (`#44`), Art. 108/109 Pauses, 16h Auto-Close, 72h Grace, Confirmed-Only T-13 (`#49`), Absence ≠ Session (`#50`):**
   - `att_day_sessions` transitions exclusively via `StateMachine::fire` (`#44`) across 5 states (`open | auto_closed | pending_confirmation | confirmed | rejected`) with partial `UNIQUE(company_id, user_id) WHERE status = 'open'` and orthogonal `is_paused`.
   - Separate child table `att_day_pauses` (`pause_kind IN ('unpaid_meal_108', 'paid_special_109')`, partial `UNIQUE(session_id) WHERE ended_at IS NULL`) prevents duplicate open pauses.
   - **Both** `both_marks` and `start_only` modes transition to `pending_confirmation` (never directly to `confirmed`). `WakeupDriver` fires `att.day.auto_close` at `started_at + 16h` → `auto_closed`. Self-service edits are allowed within `72h` grace (`att_correction_requests`); post-grace edits require `att.correction.approve` while month is open.
   - **Confirmed-Only T-13 (`#49`, `L3-39`):** Strictly `status = 'confirmed'` enters payable hours in `att_timesheet_daily` and Form T-13 exports (`unconfirmed_excluded_from_payable_hours: true`). Frozen rule for `auto_closed`: (1) the day row **appears** in Form T-13, (2) displays marker **`НН` (code 30)**, and (3) accrues strictly **`0` payable minutes** until manually corrected and confirmed (or superseded by `revision_no + 1` after month close). Overnight shifts anchor `work_date` to shift start local date and split across `00:00` and `22:00–06:00` into mutually exclusive buckets (`Я/Н`, `РВ/Н`) enforced by `chk_att_ts_no_double_count`.
   - **Locked Month Immutability & Atomic Hold Export (`L3-04`, `R2-N02`):** `att_timesheet_locks` rejects direct edits (`423 att_timesheet_period_locked`); retro-corrections create `revision_no + 1` (`is_correcting = true`), mapping `att_timesheet_locks.retention_policy` (`standard_5y | hazardous_50y`) explicitly to the renderer's canonical `legal_hold_policy` codes **`t13_standard_5y`** (`5` years) or **`t13_hazardous_50y`** (`50` years for SOUT 3.1–4) inside `office-files.templates.render_from_snapshot` so Vaulter commits the T-13 XLSX+PDF/A revision AND `files.doc_legal_holds` in one atomic transaction prior to `files.render.completed`, and exporting `att_payroll_export_batches` (`flexcrm.payroll.timesheet.v1`) to `AiFina` / `1С:ЗУП 3.1` (without duplicating raw SNILS in `office_ops`).
   - **Strict Decoupling (`#50`):** `att_absences` NEVER spawns `att_day_sessions`. `tsk.timelog.added|updated|deleted` projects strictly read-only into `att_task_timelog_summaries` with **zero effect** on T-13.

#### Real-Code Verification / Constraints
- `ActiveRoleGrantCondition` immediately rescinds `att.{day_session.confirm,correction.approve,absence.approve,schedule.manage,timesheet.view_others,timesheet.export}` on role switch (including Phase 2 of pending HITL `ConfirmationGate` — CI test `EC-15`).
- Verified golden vectors: overnight holiday shift `2026-02-22 20:00 → 2026-02-23 08:00 MSK` (`240m Я/Н` + `420m РВ/Н` = `660m`, 0 double-count); 144-ФЗ `120h` cliff; `0.1 FTE` pre-holiday clamp (`0m`).

#### Rejected Alternatives
- **Auto-Including `auto_closed` Sessions in T-13:** Fabricates 16-hour shifts into payroll when employees forget to clock out (`#49`).
- **Storing Pauses as JSONB Array Inside `att_day_sessions`:** Permits concurrent double-pause clicks to corrupt open-pause state.
- **Feeding CRM Task Timelogs Into HR Timesheets (Bitrix24 Anti-Pattern):** Causes statutory double-counting and labor-code violations (`#50`).

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Attendance` in `office_ops`, `tasks.sys_wakeups`), `apps/office-files` (T-13 `ru_t13_okud_0301008_v1` render + 5y/50y Legal Hold).
- **Phases & Tasks:** `Phase 09` (`P9.2`, `P9.7`).

---

## ADR-074: Holding-Safe `att_absences` GiST Anti-Overlap and Architectural Zero-Surveillance

#### Status
Accepted (Frozen for `Phase 09` — Safety Invariants `#45`, `#46`, `#47`, `C-6`)

#### Context
Two high-stakes legal and security hazards threaten Time & Attendance deployments inside L2 Russian holdings: (1) an anti-overlap GiST exclusion constraint keyed solely on `(user_id, period)` fails under L2 holding internal dual-employment (`внутреннее совместительство`, where one `identity_id` works across Company A and Company B in the same `acc_<hex>`) AND opens a cross-company **`SQLSTATE 23P01` existence oracle** allowing an admin in Company A to probe an employee's private sick-leave dates in Company B despite `ENABLE + FORCE RLS`; and (2) intrusive employee surveillance (screenshots, keyloggers, webcam, cursor tracking) exposes both FlexCRM and tenants to severe ТК РФ / 152-ФЗ / 156-ФЗ legal liability and violates core product ethics.

#### Decision
1. **Holding-Safe Partial `EXCLUDE USING gist` Including `company_id WITH =` (`#47`, `C-6` Fix):**
   - Enforce absence non-overlap strictly scoped to **`(company_id, user_id, period)`** via non-`DEFERRABLE` partial GiST exclusion on finite half-open `[)` `daterange`:
     ```sql
     CONSTRAINT excl_att_absences_no_overlap
         EXCLUDE USING gist (
             company_id WITH =,
             user_id WITH =,
             period WITH &&
         ) WHERE (status = 'approved')
     ```
   - Including `company_id WITH =` simultaneously: (a) prevents cross-company `23P01` oracle probing across L2 legal entities; and (b) legally permits an employee holding dual employment across Company A and Company B to record independent approved vacations/sick leaves per employer entity.
   - **Atomic Art. 124 + Art. 120 Split & Art. 125 Recall (Zero `DEFERRABLE` Penalty):** When an `own_illness` sick leave overlaps an approved `vacation`/`additional_vacation`, the command atomically transitions the original absence to `status = 'superseded'` and inserts disjoint approved segments linked via `parent_absence_id`, excluding Art. 112/Art. 6 holidays from restored days (golden vector: vacation `[2026-06-08, 2026-06-23)` + sick leave `[2026-06-11, 2026-06-16)` → `restore_days = 4` excluding `12.06` → 3 disjoint segments `[06-08, 06-11)`, `[06-11, 06-16)`, `[06-16, 06-27)`). `sick_leave_reason = 'child_care'` never extends/splits vacation. Art. 125 recall requires written `document_ref`, validates the 14-day indivisible portion, and respects protected classes.
2. **Opt-In Geo/IP LNA Compliance Gate (`#45`, `L3-17`, `L3-38`):**
   - `att_tenant_compliance_settings.geo_ip_control_enabled` defaults to **`false`** and is guarded by DB `CHECK chk_att_compliance_lna_required` prohibiting `true` unless all 5 legal compliance artifacts are present (`lna_policy_version`, `lna_document_ref` in Vaulter, `lna_disclaimer_accepted_by`, `lna_disclaimer_accepted_at`, `rkn_notification_confirmed_at`; missing → RFC 9457 snake_case `422 att_compliance_lna_required`; explicit geo-capture/policy endpoints normalize strictly to canonical snake_case RFC 9457 error codes **`att_geo_consent_required`** / **`att_geo_disabled`** — zero dotted codes!).
   - Requires individual 156-ФЗ employee acknowledgment in `att_employee_lna_acks` (missing or revoked ack records `geo_zone_verdict = 'skipped_no_ack'`, captures zero geo, and NEVER blocks clock-in). Stores only zone verdict + masked IP (`/24`, `/48`) + XChaCha20-encrypted raw geo automatically purged by `WakeupDriver` `att.compliance.purge_raw_geo` with a **hard maximum retention ceiling of `24h`** (`raw_geo_purge_at <= created_at + interval '24 hours'`).
3. **Absolute Architectural Zero-Surveillance Ban (`#46`):**
   - FlexCRM enforces an **absolute architectural ban** on employee surveillance: **zero** tables, columns, feature flags, config keys, API endpoints, MCP tools, or client hooks for screenshots, screen recording, keystroke logging, webcam capture, mouse/cursor activity metering, or active window-title tracking.
   - Enforced continuously by blocking CI gate `ArchitectureForbiddenTermsTest` + PG schema audit + Deptrac (`EC-23`).

#### Real-Code Verification / Constraints
- Directly resolves conflict `C-6` from R12 audit (adding `company_id WITH =` to `excl_att_absences_no_overlap`).
- Non-`DEFERRABLE` partial GiST preserves full index performance and `ON CONFLICT` compatibility while keeping full audit history via `status = 'superseded'` + `parent_absence_id`.
- Blocking CI tests `EC-18`, `EC-19`, `EC-23`, and `EC-24` verify Art. 124+120 split, `child_care` non-extension, LNA `422`, zero surveillance terms, and cross-company RLS isolation (`42501` / zero `23P01` oracle).

#### Rejected Alternatives
- **Excluding `company_id` From `att_absences` GiST Constraint:** Breaks L2 holding dual-employment and leaks private medical/absence dates across legal entities via `23P01` collision errors.
- **In-Place `UPDATE period` or `DEFERRABLE` GiST on Art. 124 Split:** Destroys original approved order audit trail and incurs `DEFERRABLE` GiST verification overhead.
- **Feature-Flagged Surveillance ("Opt-In Screenshots/Activity Score"):** Contradicts FlexCRM's privacy-by-architecture guarantee and introduces unacceptable 152-ФЗ / ТК РФ exposure (`#46`).

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`Attendance` in `office_ops`, `tasks.sys_wakeups`).
- **Phases & Tasks:** `Phase 09` (`P9.2`, `P9.7`), `Phase 10` (`P10.2`).
