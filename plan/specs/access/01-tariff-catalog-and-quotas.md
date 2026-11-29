# S04.1 Tariff Catalog, Orthogonal Slots, Quotas (Classes A–D) & Downgrade Policy

> **Parent Hub:** [`../S04-access-tariffs-roles-and-dms-acl.md`](../S04-access-tariffs-roles-and-dms-acl.md) · **Related:** [`../ddl/01-control-plane.md`](../ddl/01-control-plane.md) · [`../ddl/02-org-and-access.md`](../ddl/02-org-and-access.md) · [`../flows/02-auth-role-switch-and-tariff-changes.md`](../flows/02-auth-role-switch-and-tariff-changes.md) · [`../../decisions/03-access-roles-tariffs.md`](../../decisions/03-access-roles-tariffs.md) · [`../../decisions/08-billing-commerce-aifina.md`](../../decisions/08-billing-commerce-aifina.md)

---

## 1. "Single Max Codebase" & Orthogonal Slot Model (`Tariffler`)

FlexCRM deploys **one unified codebase** and **one Golden Template DB (`template_flexcrm_vN`)** containing every core module and vertical schema. Access is gated centrally in `apps/control-plane/Entitlements` (`flexcrm_control.entitlements`, **37 real `trf_*` tables**) via bitemporal `trf_assignment_revisions` (`valid tstzrange`, `known int8range`, GiST `EXCLUDE`) partitioned across **orthogonal slots** keyed by `subject_ref = Ref('flexcrm', 'account', $accountId)`:

| Slot (`trf_assignment_revisions.slot`) | Priority | Inheritance / Purpose | Unified Feature Namespace |
|---|---|---|---|
| `base:plan` *(canonical slot key; alias `plan`)* | `100` | Base CRM tier: `solo` → `smb_pro` → `enterprise` (via `base_version_id` chain) | `org.*`, `crm.*`, `tasks.*`, `vaulter.*`, `comms.*`, `soc.*`, `calendar.*`, `mkg.*`, `intl.*`, `audit.*`, `ai.*`, `mcp.*`, `storage.*` |
| `app:construction` | `200` | Paid Construction vertical (`modules/verticals/Construction`, schema `vert_construction`) | `vert.construction.*` (`enabled`, `objects.max`, `smeta_ai`, `smeta_runs.monthly`, `external_submit`) |
| `app:tenant_commerce` | `200` | Paid Tenant Commerce (`apps/crm-core/TenantCommerce`, `Commerz` `schema_scope = tenant`, schema `commerce`) | `commerce.*` (`enabled`, `catalog.enabled`, `b2b_quotes.enabled`, `inventory.enabled`, `shipping.enabled`, `promotions.enabled`, `subscriptions.enabled`, `storefront.enabled`) |
| `app:attendance` | `200` | Paid RU Time & Attendance (`office_ops.att_*`, ТК РФ 144-ФЗ / Форма Т-13) | `attendance.*` (`core.enabled`, `work_schedules.max`, `timesheet_history_months`) |
| `addon:ai_pack` | `300` | Additive AI credits, agent seats, overdraft consent | `ai.agents.max`, `ai.credits.topup_pool`, `ai.overdraft_consent` |
| `addon:storage` | `300` | Additive operational Vaulter S3 storage packs | `storage.gb.max` (`storage.active_bytes`) |
| `addon:seats_extra` | `300` | Additive user/company seat packs above base tier | `org.seats.max`, `org.companies.max` |
| `addon:compliance_archive` | `300` | Extended 402-ФЗ WORM retention & audit archive pack | `storage.legal_hold_bytes` allowance, `audit.retention_days` (`1825`) |
| `trf_overrides` | `1000` | Per-account exceptions, kill-switches, `provision-sim`, non-payment suspension | `local_block` \| `narrow_limit` \| `replace_rule` (highest precedence, never bypassed by `SuperAdmin`) |

> **Canonical Namespace Freeze:** All Tenant Commerce feature flags use `commerce.*` (replacing un-reconciled `tcom.*` drafts); Construction uses `vert.construction.*`; Attendance uses `attendance.*` (retaining legacy `FLEX-2` alias mapping `att.*` in `tariff-catalog.json`).

---

## 2. Complete Tariff Plan Matrix (`Solo` / `SMB Pro` / `Enterprise`)

Base tiers reside in `slot = 'base:plan'` (`priority = 100`). Paid verticals (`app:*`) and capacity packs (`addon:*`) compose orthogonally on top of any eligible plan. **Unlimited capacity is represented strictly as `null` across all catalogs, provisioning commands, and snapshots** — permanently retiring the `"-1"` sentinel (`L2-28`).

| Domain | Capability / Limit Key | `Solo` (Standard) | `SMB Pro` (Pro) | `Enterprise` |
|---|---|---|---|---|
| **Org & Holding** | `org.holding_mode` | `false` | `true` | `true` |
| | `org.companies.max` | `"1"` | `"3"` | `"25"` *(or override)* |
| | `org.seats.max` | `"5"` | `"50"` | `null` *(unlimited)* |
| | `org.departments.max` | `"5"` | `"50"` | `null` *(unlimited)* |
| **Core CRM** | `crm.pipelines.max` | `"1"` | `"10"` | `null` *(unlimited)* |
| | `crm.deals.max` | `"1000"` | `"50000"` | `null` *(unlimited)* |
| | `crm.contacts.max` | `"5000"` | `"100000"` | `null` *(unlimited)* |
| | `crm.account_health.enabled` | `false` | `false` | `true` |
| **Tasks & Studio** | `tasks.dynamic_workflows` / `tasks.approvals` | `false` | `true` | `true` |
| | `tasks.recurrence_dependencies_kpi` | `false` | `true` | `true` |
| | `tasks.templates.max` | `"10"` | `"100"` | `null` *(unlimited)* |
| | `attributes.entities.custom_create` (Smart Processes) | `false` / `"0"` | `true` / `"5"` | `true` / `null` *(unlimited)* |
| **DMS & Office** | `storage.gb.max` (`storage.active_bytes`) | `10 GB` (`"10737418240"`) | `100 GB` (`"107374182400"`) | `500 GB+` (`"536870912000"`) |
| | `vaulter.collab` (Hocuspocus TipTap) | `false` | `true` | `true` |
| | `vaulter.sheets` (Univer OSS 1.5.2) | `false` | `true` | `true` |
| | `vaulter.doc_templates_pdf` (Typst + OOXML/LO) | `false` | `true` | `true` |
| **Comms, Feed & Audit** | `comms.messenger.enabled` / `soc.feed.enabled` | `true` | `true` | `true` |
| | `comms.voice_messages.enabled` / `comms.webhooks.enabled` | `false` | `true` | `true` |
| | `soc.announcements.requires_ack` (Governance #6/#7) | `false` | `true` | `true` |
| | `soc.groups_max` | `"10"` | `"50"` | `"500"` |
| | `soc.poll_options_max` | `"20"` | `"20"` | `"50"` *(DB ceiling `1..50`)* |
| | `audit.retention_days` (`sys_audit_log` + S3 WORM) | `"90"` | `"365"` | `"1825"` (5y) |
| **Calendar & Intl** | `calendar.resource_booking` / `calendar.external_sync` | `false` | `true` | `true` |
| | `calendar.max_sync_connections` | `"0"` | `"5"` | `"25"` |
| | `intl.multicurrency` (FX snapshots) | `false` | `true` | `true` |
| **Marketing** | `mkg.emails_month` / `mkg.daily_send_limit` | `"0"` / `"0"` | `"50000"` / `"5000"` | `"250000"` / `"25000"` |
| | `mkg.senders_max` / `mkg.chain_steps_month` | `"0"` / `"0"` | `"3"` / `"200000"` | `"15"` / `"1000000"` |
| **AI & MCP** | `mcp.write.enabled` (read MCP allowed on all tiers) | `false` | `true` | `true` |
| | `ai.agents.max` (`ai.agents_max`) | `"1"` | `"5"` | `"50"` |
| | `ai.credits.monthly` (minor units, `NUMERIC(38,0)`) | `"100000"` | `"2000000"` | `"20000000"` |
| | `ai.overdraft_consent` (explicit `trf_consents`) | `false` | `opt-in` | `opt-in` |
| **Vertical Slots** | `app:construction` (`vert.construction.*`) | Add-on (`objects.max` `"5"`) | Add-on (`objects.max` `"25"`) | Add-on (`null` unlimited) |
| | `app:tenant_commerce` (`commerce.*`) | Add-on (Catalog+B2B) | Add-on (+Inv/Ship/Promo) | Add-on (+Subscriptions) |
| | `app:attendance` (`attendance.*`) | Add-on (`"12"`m history) | Add-on (`"36"`m history) | Add-on (`null` unlimited) |

### 2.1 Native `Tariffler` `RuleState` / `CoverageDecision` Limit Conversion (`L2-28`)
Real `Tariffler` (`CoverageDecision.php:35-36,48`, `PlanTermView.php:104-110`) accepts **only non-negative decimal strings** (`^(?:0|[1-9][0-9]{0,37})$`) for `RuleState::Limited` and requires `limitMinor = null` for all other states (`Denied`, `Enabled`, `Unlimited`). Passing negative strings such as `"-1"` throws immediately. Therefore FlexCRM permanently retires `"-1"` and enforces one lossless bidirectional mapping:

| Host Catalog / Snapshot Value | Native `Tariffler` `RuleState` | `CoverageDecision::$limitMinor` | Runtime Evaluation |
|---|---|---|---|
| Feature `false` (absent / denied) | `RuleState::Denied` | `null` | `403 tariff_feature_disabled` |
| Feature `true` (boolean flag) | `RuleState::Enabled` | `null` | Permitted (no numeric cap) |
| Limit `"0"` .. `"999999..."` (exact decimal string) | `RuleState::Limited` | `"<non-negative decimal>"` | Enforced via exact `brick/math` / PG **`numeric(38,0)`** comparison → **`402 quota_exceeded`** |
| Limit **`null`** (feature/slot enabled, uncapped) | **`RuleState::Unlimited`** | **`null`** | Permitted without cap (counter still reconciled; `access.consume_entity_quota_v1(..., p_limit => NULL)` skips rejection) |

---

## 3. Four Quota Classes (A–D) Enforcement Architecture

| Class | Semantics | Source of Truth | Hot-Path Enforcement | CP Outage Behavior | HTTP / RFC 9457 `error_code` |
|---|---|---|---|---|---|
| **Class A** | Boolean Feature Flags & Tier Parameters | `Tariffler` (`FeatureKind::Boolean` / `FeatureEvaluation::$attributes` via `PR-1`) | Flat signed `EntitlementSnapshot` in Redis (`expires_at = 300s`) → `EnsureFeatureLicensed` + `TariffEntitlementRestriction(exemptsSuperAdmin: false)` (0 CP RTT) | Single **`900s` (15m) hard read-stale ceiling** (`R2-45`): L3 `org.org_entitlement_cache` serves fallback up to `read_stale_until = issued_at + 900s` (`X-Entitlement-Cache-State: stale`); past `900s` → hard fail-closed **`503 entitlement_snapshot_stale`** (zero extended fallback!) | `403 tariff_feature_disabled` |
| **Class B** | Low/Mid-Cardinality Occupancy & Capacity | `Tariffler` `SeatOccupancy` (`trf_seat_allocations`) + `PR-6 PoolMode::Capacity` (`trf_capacity_allocations`) | Tenant commits durable local intent FIRST (`S05` order, `L3-01`), then calls synchronous Wire RPC to CP outside TX (`PR-7` split-phase + D6 total physical lock order; 0 calls on read path); release on deactivate/archive with outbox fallback | **Fail-Closed immediately:** `503 control_plane_unavailable` (existing active sessions untouched) | **`402 quota_exceeded`** |
| **Class C** | High-Cardinality Entity & Per-Parent Caps | Limit in `EntitlementSnapshot.limits[key]` (non-negative 38-digit decimal string or `null` unlimited); live **`numeric(38,0)`** counter in tenant DB **`access.acc_quota_counters`** / **`access.acc_account_quota_counters`** | Atomic Tx1 invocation of narrow `SECURITY DEFINER` **`access.consume_entity_quota_v1(p_operation_key text, p_metric_key text, p_delta numeric(38,0), p_limit numeric(38,0))`** or account-wide **`access.consume_account_quota_v1(p_operation_key text, p_metric_key text, p_delta numeric(38,0), p_limit numeric(38,0))`** (`L2-10`, `L2-27`, `R2-46`): uses exact **`numeric(38,0)`** domain (matching 38-digit limits), derives `company_id`/`account_id` strictly from verified transaction GUCs, binds `(p_operation_key, p_metric_key)` to an internal server-side allowlist, and enforces `flexcrm.company_mode = 'holding_all'` OR authorized `*_worker` role inside `consume_account_quota_v1`. Callable by every tenant cell runtime/worker with **0 raw `access.*` table grants** (`V6`). Uses PG 19 `INSERT ... ON CONFLICT DO SELECT FOR UPDATE` (`useReadPdo: false`) / `pg_try_advisory_xact_lock` → `409 command_in_progress`; 6h/nightly index-only reconciler records `last_drift_delta`. | Single **`900s` (15m) hard read-stale ceiling** (`R2-45`): autonomous via L3 snapshot up to `read_stale_until = 900s`; past `900s` → hard fail-closed **`503 entitlement_snapshot_stale`** | **`402 quota_exceeded`** *(all Class C caps unified — `L2-40`)* |
| **Class D** | Consumables, Gauges & Metered AI/Rate Limits | `Tariffler` `StorageGauge` (`trf_gauge_samples`), `FiniteGrants` (`trf_grants`, `trf_consents`), `ControLLM` (`cllm_*`), Redis GCRA | Storage: async `StorageGauge` samples + `uploads/stage` gate. AI: 2-phase Wire v2 (`budget_preview → reserve_v2 → authorize_dispatch [dispatch_authorized === true && replayed === false] + local CAS ai_llm_dispatch_guards + ReceiptStore fsync outside TX → capture_v2 / record_overdraft_v2 / release_v2`). Rates: Redis Lua GCRA | **Fail-Closed immediately:** `503 billing_unavailable` for paid AI/smeta compute; operational reads unaffected | **`402 quota_exceeded`** (credits/storage) · `429 rate_limit_exceeded` (rates) |

---

## 4. Complete Registry: All 23 `FLEX-2` Quota Keys + Platform Keys (Classes A–D)

### 4.1 All 23 Canonical `FLEX-2` Quota & Operational Keys Mapped to `Tariffler`

Every Class C denial emits the single canonical RFC 9457 error code **`402 quota_exceeded`** (`L2-40`), carrying `quota_class`, `feature_key`, `limit_minor`, `current_minor`, and `upgrade_hint`.

| # | `FLEX-2` Key | Canonical FlexCRM Key | Target Class | Solo / Pro / Ent Default | Enforcement Point | Denial Code |
|---|---|---|---|---|---|---|
| 1 | `tasks.max_coassignees` | `tasks.max_coassignees` | **C** | `"20"` / `"20"` / `"50"` (per task) | `TaskService::addCoassignee` (`tsk_tasks FOR UPDATE`) | `402 quota_exceeded` |
| 2 | `tasks.max_checklist_items` | `tasks.max_checklist_items` | **C** | `"200"` / `"200"` / `"500"` (per task) | `ChecklistService::addItem` (`tsk_tasks FOR UPDATE`) | `402 quota_exceeded` |
| 3 | `tasks.dependency_graph_max_edges` | `tasks.dependency_graph_max_edges` | **C** | `"500"` / `"500"` / `"2000"` (per project) | `DependencyService::link` (`pg_advisory_xact_lock`) | `402 quota_exceeded` |
| 4 | `tasks.recurrence_window_days` | `tasks.recurrence_window_days` | **A/Param** *(ops)* | `"30"` days | `RecurrenceService` + `WakeupDriver` horizon | `422` (clamped) |
| 5 | `soc.groups_max` | `soc.groups_max` | **C** | `"10"` / `"50"` / `"500"` | `CreateGroup` calls `access.consume_entity_quota_v1()` under `comms_social_runtime` (`L2-10`) | `402 quota_exceeded` |
| 6 | `soc.post_attachments_max` | `soc.post_attachments_max` | **C** | `"10"` / `"10"` / `"20"` (per post) | `PublishPost` Tx0 validator + `TariffGatedActionAuthorizer` | `402 quota_exceeded` |
| 7 | `soc.poll_options_max` | `soc.poll_options_max` | **C** | `"20"` / `"20"` / **`"50"`** (per poll) | `PollService::create` atomic write enforces active plan cap (`20` or `50`) within physical DB ceiling `CHECK (position BETWEEN 1 AND 50)` (`L2-34`); anonymous polls enforce `k >= 5` | `402 quota_exceeded` |
| 8 | `soc.fanout_batch_size` | `soc.fanout_batch_size` | **Ops Config** | `"500"` / chunk (not billable) | `CompanyFeed` fan-out worker (`config/comms-social.php`) | N/A |
| 9 | `calendar.max_sync_connections` | `calendar.max_sync_connections` | **C** | `"0"` / `"5"` / `"25"` | `CalendarSyncAdapter::connect` (`access.consume_entity_quota_v1`) | `402 quota_exceeded` |
| 10 | `calendar.max_attendees_per_event` | `calendar.max_attendees_per_event` | **C** | `"50"` / `"50"` / `"200"` | `AttendeeService::invite` (per-event cap) | `402 quota_exceeded` |
| 11 | `calendar.max_freebusy_participants` | `calendar.max_freebusy_participants` | **C** | `"20"` / `"20"` / `"50"` | `FreeBusyService::query` & `cal.get_free_busy` MCP | `402 quota_exceeded` |
| 12 | `mkg.emails_month` | `mkg.emails_month` | **D** | `"0"` / `"50000"` / `"250000"` | `Tariffler FiniteGrants` + rate-limited campaign queue | `402 quota_exceeded` |
| 13 | `mkg.senders_max` | `mkg.senders_max` | **C** | `"0"` / `"3"` / `"15"` | `SenderHealthService::create` (`access.consume_entity_quota_v1`) | `402 quota_exceeded` |
| 14 | `mkg.daily_send_limit` | `mkg.daily_send_limit` | **D / Rate** | `"0"` / `"5000"` / `"25000"` / day | Redis GCRA / Proxyma `pxm_quota_windows` | `429 rate_limit_exceeded` |
| 15 | `mkg.chain_steps_month` | `mkg.chain_steps_month` | **D** | `"0"` / `"200000"` / `"1000000"` | `mkg.email.send` workflow action metering | `402 quota_exceeded` |
| 16 | `ai.mcp_calls_per_hour` | `ai.mcp_calls_per_hour` | **D / Rate** | `"1000"` / hr (per principal/PAT) | `CanonicalToolRegistry::call` Redis sliding/GCRA | `429 rate_limit_exceeded` |
| 17 | `ai.tool_calls_per_day` | `ai.tool_calls_per_day` | **D / Rate** | `"5000"` / day (per principal/PAT) | `CanonicalToolRegistry::call` daily counter | `429 rate_limit_exceeded` |
| 18 | `ai.agents_max` | `ai.agents.max` | **B** | `"1"` / `"5"` / `"50"` | CP `PoolMode::Capacity` (`trf_capacity_allocations`) | `402 quota_exceeded` |
| 19 | `ai.confirm_token_ttl_minutes` | `ai.confirm_token_ttl_minutes` | **Ops Security** | `"5"` min (`300s`, non-loosening) | `ConfirmationGate::prepare` (DB `CHECK <= 300s`) | `410 / 403 expired` |
| 20 | `ai.tool_dedupe_ttl_hours` | `ai.tool_dedupe_ttl_hours` | **Ops Security** | `"24"` hours | `ai.ai_tool_dedupe` (`at1:` replay retention) | N/A |
| 21 | `intl.dadata_requests_per_day` | `intl.dadata_requests_per_day` | **D / Rate** | `"1000"` / `"10000"` / `"50000"` | `AddressSuggestProvider` via `Proxyma` UTC window | `429 rate_limit_exceeded` |
| 22 | `att.work_schedules_max` | `attendance.work_schedules.max` | **C** | `"20"` / `"20"` / `"100"` | `WorkScheduleService::createSchedule` (`access.consume_entity_quota_v1`) | `402 quota_exceeded` |
| 23 | `att.timesheet_history_months` | `attendance.timesheet_history_months` | **A/Param** | `"12"` / `"36"` / **`null`** *(unlimited)* | `TimesheetService::getPeriod` (slot `app:attendance`) | `403 tariff_feature_disabled` |

### 4.2 Additional Core Platform, Vertical & Commerce Keys Mapped to Classes A–D

| Key | Slot | Class | Solo / Pro / Ent | Enforcement Point |
|---|---|---|---|---|
| `org.holding_mode` | `base:plan` | **A** | `false` / `true` / `true` | `CreateCompany`, `switch-role` non-root company, holding RLS |
| `org.seats.max` | `base:plan` + `addon:seats_extra` | **B** | `"5"` / `"50"` / `null` *(unlimited)* | Tenant durable intent (`S05`) → CP `SeatOccupancy::acquireSeat` |
| `org.companies.max` | `base:plan` + `addon:seats_extra` | **B** | `"1"` / `"3"` / `"25"` | CP `PoolMode::Capacity` on `CreateCompany` |
| `org.departments.max` | `base:plan` | **C** | `"5"` / `"50"` / `null` *(unlimited)* | `access.consume_entity_quota_v1()` on `CreateDepartment` → `402 quota_exceeded` |
| `crm.pipelines.max`, `crm.deals.max`, `crm.contacts.max` | `base:plan` | **C** | `"1"/"1000"/"5000"` · `"10"/"50000"/"100000"` · `null` | `access.consume_entity_quota_v1()` → **`402 quota_exceeded`** (retires `quota_entity_cap_exceeded`, `L2-40`) |
| `crm.account_health.enabled` | `base:plan` | **A** | `false` / `false` / `true` | `EnsureFeatureLicensed` on `/api/v1/crm/analytics/health` |
| `tasks.dynamic_workflows`, `tasks.approvals`, `tasks.recurrence_dependencies_kpi` | `base:plan` | **A** | `false` / `true` / `true` | `ProcessDefinitionController`, `RecurrenceService`, `DependencyService` |
| `tasks.templates.max`, `attributes.entities.custom_create` | `base:plan` | **C** / **A+C** | `"10"/"0"` · `"100"/"5"` · `null`/`null` | `TaskTemplateService`, `SmartProcessWizard::create` (`access.consume_entity_quota_v1`; graph caps `<=100` nodes, `<=200` edges, depth `<=30`, fork `<=10`) |
| `storage.gb.max` (`storage.active_bytes` + `storage.legal_hold_bytes`) | `base:plan` + `addon:storage` | **D** | `10` / `100` / `500+` GB | `StorageGauge` (`trf_gauge_samples`) + `uploads/stage` gate (see §6) |
| `vaulter.collab`, `vaulter.sheets`, `vaulter.doc_templates_pdf` | `base:plan` | **A** | `false` / `true` / `true` | `EnsureFeatureLicensed` + WS JWT mint + `global` pv bump on revoke |
| `comms.messenger.enabled`, `comms.voice_messages.enabled`, `comms.webhooks.enabled` | `base:plan` | **A** | `true/false/false` · `true/true/true` | `Chatom` policy & `/api/v1/webhooks/*` controllers |
| `soc.feed.enabled`, `soc.announcements.requires_ack`, `audit.retention_days` | `base:plan` + `addon:compliance_archive` | **A** / **Param** | `true/false/"90"` · `true/true/"365"` · `true/true/"1825"` | `TariffGatedActionAuthorizer`, `AuditPartitionLifecycle` |
| `ai.credits.monthly`, `ai.credits.topup_pool`, `ai.overdraft_consent`, `mcp.write.enabled` | `base:plan` + `addon:ai_pack` | **D** / **A** | `"100000"/false` · `"2000000"/true` · `"20000000"/true` | `ControLLM` Wire v2 + `CanonicalToolRegistry` |
| `vert.construction.{enabled, smeta_ai, external_submit}` | `app:construction` | **A** | Per vertical plan | `VerticalHost` + `EnsureFeatureLicensed` + `TariffEntitlementRestriction` |
| `vert.construction.objects.max` | `app:construction` | **B** | `"5"` / `"25"` / `null` *(unlimited)* | CP `PoolMode::Capacity` (`trf_capacity_allocations`) |
| `vert.construction.smeta_runs.monthly` | `app:construction` | **D** | `"20"` / `"200"` / `"2000"` | `Tariffler FiniteGrants` + `ControLLM` Wire v2 |
| `commerce.{enabled, catalog.enabled, b2b_quotes.enabled, inventory.enabled, shipping.enabled, promotions.enabled, subscriptions.enabled, storefront.enabled}` | `app:tenant_commerce` | **A** | Per commerce edition | `EnsureFeatureLicensed` on `/api/v1/commerce/*` & `commerce.*` MCP |
| `attendance.core.enabled` | `app:attendance` | **A** | Per attendance slot | `EnsureFeatureLicensed` on `/api/v1/attendance/*` & `att.*` MCP |

---

## 5. Flat Ed25519 `EntitlementSnapshot` Contract & Staleness / Same-Epoch Renewal Rules (`L3-09`, `L3-16`)

Because `Tariffler::DecideAccess::decide()` opens a `REPEATABLE READ READ ONLY` transaction on `flexcrm_control`, tenant cells **never** call `Tariffler` synchronously on read or Class A/C hot paths. On every Tariffler policy mutation (or periodic TTL renewal of unchanged policy), Control Plane runs `DecideAccess::decideMany()` (`PR-2`), canonicalizes all **unsigned flat top-level fields** (every field except `signature_ed25519`) per **RFC 8785 JCS** (UTF-16-BE key sort, ASCII keys, **zero floats**, non-negative **decimal strings** for finite limits and **`null`** for unlimited), computes `policy_content_sha256` over the policy-bearing subset `{account_billing_state, org_mode, grace_until, slots, features, limits}`, signs `flexcrm:entitlement_snapshot:v1: || unsigned_jcs` using **PureEdDSA Ed25519 (RFC 8032)** with rotatable `key_id` (`entitlements.cp_signing_keys`: `active | verify_only | revoked`, ≥7d key overlap), persists `cp_entitlement_snapshots`, and publishes post-commit via `trf_outbox`.

### 5.1 Canonical Flat `EntitlementSnapshot` JSON Contract (`L3-09`, `L3-16`)

Both `GET /internal/v1/entitlements/{accountId}/snapshot` and [`../../examples/contracts/entitlement-snapshot.schema.json`](../../examples/contracts/entitlement-snapshot.schema.json) emit this **single flat JSON object** (no nested `{payload, signature}` wrapper):

```json
{
  "schema_version": 1,
  "space_id": "019a0000-0000-7000-8000-000000000001",
  "account_id": "019ab123-4567-7000-8000-000000000042",
  "policy_epoch": 42,
  "policy_content_sha256": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",
  "issued_at": "2026-11-29T18:00:00Z",
  "expires_at": "2026-11-29T18:05:00Z",
  "read_stale_until": "2026-11-29T18:15:00Z",
  "account_billing_state": "active",
  "org_mode": "holding",
  "grace_until": null,
  "slots": {
    "base:plan": {
      "state": "active",
      "plan_version": "smb_pro@2026-11",
      "effective_from": "2026-11-01T00:00:00Z",
      "effective_until": "2026-12-01T00:00:00Z"
    },
    "app:construction": {
      "state": "active",
      "plan_version": "construction_pro@2026-11",
      "effective_from": "2026-11-01T00:00:00Z",
      "effective_until": "2026-12-01T00:00:00Z"
    }
  },
  "features": {
    "org.holding_mode": true,
    "crm.account_health.enabled": false,
    "tasks.dynamic_workflows": true,
    "vaulter.collab": true,
    "vaulter.sheets": true,
    "vaulter.doc_templates_pdf": true,
    "comms.messenger.enabled": true,
    "comms.voice_messages.enabled": true,
    "comms.webhooks.enabled": true,
    "soc.feed.enabled": true,
    "soc.announcements.requires_ack": true,
    "mcp.write.enabled": true,
    "vert.construction.enabled": true,
    "vert.construction.smeta_ai": true,
    "commerce.enabled": false,
    "attendance.core.enabled": false
  },
  "limits": {
    "org.seats.max": "50",
    "org.companies.max": "3",
    "org.departments.max": "50",
    "crm.pipelines.max": "10",
    "crm.deals.max": "50000",
    "crm.contacts.max": "100000",
    "soc.groups_max": "50",
    "soc.poll_options_max": "20",
    "tasks.max_coassignees": "20",
    "storage.active_bytes": "107374182400",
    "ai.credits.monthly": "2000000",
    "attendance.timesheet_history_months": null
  },
  "signing_alg": "Ed25519",
  "key_id": "flexcrm:ed25519:2026-11:entitlements-primary",
  "signature_ed25519": "<base64-or-base64url-64-byte-ed25519-signature>"
}
```

- **Closed `account_billing_state` Enum (`L3-16`):** `"trialing" | "active" | "grace_over_quota" | "past_due_dunning" | "read_only_suspended" | "archived_export_only"` — explicitly including **`grace_over_quota`** so scheduled downgrades validate cleanly end-to-end.
- **Precision & Unlimited Rule (`L2-28`):** Every value in `limits` is either an exact non-negative decimal string (`^(?:0|[1-9][0-9]{0,37})$`, mapping to `RuleState::Limited`) or **`null`** (mapping natively to `RuleState::Unlimited` with `CoverageDecision::$limitMinor = null`). Zero JSON floats; zero `"-1"` sentinels.

### 5.2 Three-Tier Verification, Separate `expires_at` / `read_stale_until` & Same-Epoch Renewal (`L3-16`)

| Cache Layer / Condition | Signed Deadline | Behavior & Security Guarantees |
|---|---|---|
| **L1 Request Memo** | Current PHP-FPM request | Verified once in Tx0 per request (`SafeTenantRuntime` clears on request end). |
| **L2 Redis 7 (`noeviction`)** | **`expires_at = issued_at + 300s`** (`ent:snap:v1:{account_id}`, `ent:epoch:v1:{account_id}`, `ent:kill:v1:{account_id}:{feature}`) | Primary fresh window (`TTL = 300s` prevents `noeviction` OOM). Invalidated immediately on `entitlements.policy_epoch.bumped` Pub/Sub (and kill-switch channel for Reverb/Vaulter/McpHub). Refresh uses single-flight `SET NX EX 3` against `GET /internal/v1/entitlements/{account_id}/snapshot`. |
| **L3 Tenant DB (`org.org_entitlement_cache`) — Same-Epoch Renewal + Anti-Rollback (`R2-45`)** | **`read_stale_until = issued_at + 900s`** (**single `900s` hard read-stale ceiling**, zero secondary window) | UPSERT admits a verified snapshot iff:<br>1. `EXCLUDED.policy_epoch > org_entitlement_cache.policy_epoch` (policy change), **OR**<br>2. `EXCLUDED.policy_epoch = org_entitlement_cache.policy_epoch AND EXCLUDED.policy_content_sha256 = org_entitlement_cache.policy_content_sha256 AND EXCLUDED.issued_at > org_entitlement_cache.issued_at` (**same-epoch TTL renewal** of unchanged policy — prevents fallback expiry when no plan edits occur while still blocking content tampering!).<br>Between `expires_at` (`300s`) and `read_stale_until` (`900s`) during CP outage: Class A/C serve fallback with `X-Entitlement-Cache-State: stale`; **Class B & D fail closed immediately (`503`)**. |
| **Past `read_stale_until` (`> 900s`)** | `now() > read_stale_until` | **Hard Fail-Closed `503 entitlement_snapshot_stale`** (RFC 9457, `retryable: true`) for **ALL** reads and writes. Strictly **ONE `900s` ceiling** — zero 24-hour or unbounded fallback drift. |
| **Crypto / Epoch / Tamper Failure** | Any time | Invalid Ed25519 signature, revoked/unknown `key_id`, malformed JCS, `policy_epoch < cached_epoch`, or same-epoch `policy_content_sha256` mismatch → **Hard Fail-Closed `403 entitlement_unverifiable`** (`retryable: false`) + P1 security alert. |

---

## 6. `StorageGauge`: `storage.active_bytes` vs `storage.legal_hold_bytes`

`apps/office-files` samples storage consumption asynchronously into `Tariffler` `StorageGauge` (`trf_gauge_samples`, BCMath `byte_seconds`, `time_weighted_avg`, `peak`) across **two strictly separated series** (computed over `files.v_blobs` with `dedup_scope = 'tenant'`):

| Series Key | Measured Blobs | Gate Behavior at `storage.gb.max` | Rationale (402-ФЗ Compliance) |
|---|---|---|---|
| **`storage.active_bytes`** | All committed/pending blobs NOT pinned by an active row in `files.doc_legal_holds` | When `active_bytes + requested_size > limit`: `POST /api/v1/uploads/{stage,tus}` returns **`402 quota_exceeded`** (single-file limit `>5 GiB` → `413`). Downloads, reads, and normal deletes remain open so tenant can free space. | Operational storage cap; self-remediable by deleting/purging unheld files or adding `addon:storage`. |
| **`storage.legal_hold_bytes`** | Blobs referenced by any revision/node/drive with an active 402-ФЗ ст. 29 / НК РФ ст. 23 row in `files.doc_legal_holds` (`released_at IS NULL`) | **Excluded from operational upload write-block.** Tracked separately for billing (`addon:compliance_archive`) and enterprise compliance dashboards. Deletion attempts return **`423 legal_hold_active`**. | Prevents **compliance deadlock** where a tenant hits `storage.gb.max` due to undeletable statutory accounting archives (`423`) and can neither upload nor free space. |

---

## 7. 14-Day Over-Quota Zero-Deletion Downgrade Policy & Billing States

### 7.1 Zero-Deletion & Proration Invariants
1. **Hard Ban on Automatic Data Deletion:** FlexCRM **never** auto-purges client deals, contacts, messages, or documents on downgrade, trial expiry, or non-payment (explicitly rejecting Bitrix24's 50-day Free purge and complying with 402-ФЗ 5-year statutory retention).
2. **Mid-Cycle Upgrade:** Effective immediately; calendar-day kopek proration via `brick/math` / `ext-bcmath` (`ROUND_HALF_UP`, `proration_delta_minor > 0`); delta AI credits granted strictly as `max(0, new_monthly - old_monthly)` (blocks upgrade/downgrade credit arbitrage).
3. **Voluntary Downgrade:** Scheduled in `billium-schedule` for `current_period_end` (`status = 'downgrade_scheduled'`) — produces **zero mid-cycle negative invoices/UKD** (preserving Russian GL / UPD 5.03 integrity). At period boundary, if live usage exceeds target limits, account enters **14-day `grace_over_quota`** before deterministic auto-freeze.

```mermaid
stateDiagram-v2
    [*] --> trialing
    trialing --> active: "First paid invoice settled"
    trialing --> grace_over_quota: "Trial ended with over-quota usage (14d)"
    active --> active: "Mid-cycle immediate upgrade"
    active --> grace_over_quota: "Period-end downgrade exceeds limits (14d)"
    active --> past_due_dunning: "Invoice unpaid (D+0/3/7/10 alerts)"
    grace_over_quota --> active: "Tenant upgrades or reconciles within 14d"
    grace_over_quota --> read_only_suspended: "D+14 unresolved (deterministic auto-freeze)"
    past_due_dunning --> active: "Payment captured"
    past_due_dunning --> read_only_suspended: "D+14 unpaid (writes blocked, billing/export open)"
    read_only_suspended --> active: "Debt paid / quota reconciled"
    read_only_suspended --> archived_export_only: "D+90 unpaid (cold archive, 0 auto-delete)"
```

### 7.2 Deterministic 7-Scenario Over-Quota & Suspension Remediation Matrix

| # | Violated Limit / State | During 14d `grace_over_quota` | Post-14d Auto-Freeze Enforcement | Guaranteed Preservation & Remediation Path |
|---|---|---|---|---|
| 1 | `org.companies.max` | Banner + `grace_until`; no new companies (`402 quota_exceeded`) | Primary company (`org_companies.is_primary = true`) stays writable; excess companies set `quota_freeze_status = 'read_only_over_quota'` (`402 quota_exceeded`) + background workers paused | Full L2 RLS read & export preserved on frozen companies; zero deleted rows |
| 2 | `org.seats.max` | No new invites/activations (`402 quota_exceeded`) | Excess members set `seat_state = 'frozen_over_quota'` (`402 quota_exceeded`). Deterministic keep priority: (1) **`company_owner` (NEVER frozen — DB `CHECK`)** → (2) `company_admin` (`created_at ASC`) → (3) active users (`last_active_at DESC`) | Authorship/audit history intact; admin reassigns active seats via `POST /api/v1/org/seats/reconcile` |
| 3 | `storage.gb.max` | Warning alerts at 80%/95%/100% | `POST /api/v1/uploads/*` blocked (`402 quota_exceeded`) based strictly on `storage.active_bytes` | Downloads & deletion of non-held files remain open; `storage.legal_hold_bytes` never deadlocks recovery |
| 4 | `crm.deals.max` (Class C) | `POST` / import / unarchive blocked (`402 quota_exceeded`) | Remains blocked for new inserts; `PATCH`, stage close (`won`/`lost`), archive, and delete remain allowed | Tenant archives/cleans records or upgrades plan |
| 5 | Disabled `app:*` slot (`construction` / `tenant_commerce` / `attendance`) | Grace read+write until `grace_until` (or immediate on kill-switch) | Module transitions to `disabled_readonly` (`archive_read`); all mutations return `403 tariff_feature_disabled` / `402 quota_exceeded`; MCP hides vertical write tools | `POST /api/v1/exports/vertical/{slot}` open 90d for readers & **indefinitely for `company_owner`**; Legal Holds preserved |
| 6 | `ai.credits.monthly` | 80%/95% alerts + `X-AI-Credits-Remaining-Minor` | Hard stop (`402 quota_exceeded`) unless explicit `ai.overdraft_consent` (`trf_consents`) covers cap | Top-up via `addon:ai_pack` (`ai.credits.topup_pool`); zero silent auto-upgrade |
| 7 | `read_only_suspended` (D+14 unpaid) → `archived_export_only` (D+90) | Dunning notices D+0, D+3, D+7, D+10 | All domain mutations blocked (`402 quota_exceeded`); all active Reverb/Vaulter collab write tokens revoked via `global` epoch bump | Billing portal (`GET/POST /api/v1/billing/*`), invoice payment, and compliance exports remain whitelisted; **0 auto-deletion** |
