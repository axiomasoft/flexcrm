# Architectural Decision Records: Access Control, Roles, Tariffs & Quotas (ADR-019 .. ADR-026)

> **Scope:** Authoritative ADRs governing FlexCRM's 6-stage fail-closed access pipeline (`AzGuard` + PG 19 RLS), `Tariffler` orthogonal slots & enforcement classes (A–D), Ed25519 `EntitlementSnapshot`, hybrid system + DB dynamic roles, single-active-role Dynamic Separation of Duty (DSD), 4-contour anti-oracle Field-Level Security (FLS), zero-deletion over-quota governance, and unified local Class C quota counters.
> **Related Documents:** [03-ACCESS-TARIFFS-AND-ROLES.md](../03-ACCESS-TARIFFS-AND-ROLES.md) · [Domain 05: Monetization & Tariffs](../domains/05-monetization-tariffs-billing-commerce-aifina.md) · [Phase 03 Plan](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) · [ADR-027..034 (DMS & Office-Files)](./04-dms-vaulter-office.md)

## Index

| ADR | Decision Title | Primary Owner Cells |
|---|---|---|
| [ADR-019](#adr-019-6-stage-fail-closed-access-pipeline-with-strict-tx0tx1-split-banning-2nd-azguard-read-only-db-connection-against-pgbouncer-deadlock) | 6-Stage Fail-Closed Access Pipeline with Strict Tx0/Tx1 Split | All 5 cells, `packages/kernel` |
| [ADR-020](#adr-020-tariffler-orthogonal-slots-plan-app-addon-trf_overrides--4-enforcement-classes-ad-across-37-real-trf_-tables) | Tariffler Orthogonal Slots & 4 Enforcement Classes (A–D) Across 37 Real `trf_*` Tables | `apps/control-plane`, all tenant cells |
| [ADR-021](#adr-021-ed25519-signed-entitlementsnapshot-300s-redis-ttl--policy_epoch-pubsub--15m-max-stale-fallback--503-fail-closed-403-feature--402-quota) | Ed25519 Signed `EntitlementSnapshot` (`300s` Redis TTL, `15m` Max-Stale → `503`; `403`/`402`) | `apps/control-plane`, all tenant cells |
| [ADR-022](#adr-022-hybrid-azguard-system--db-dynamic-roles-databasedynamicrolesource-sql-scope-compilation-on-filtersaccessqueries-per-real-spi-tariffentitlementrestrictionexemptssuperadmin-false) | Hybrid `AzGuard` System + DB Dynamic Roles, `FiltersAccessQueries` & `TariffEntitlementRestriction` | `apps/crm-core` (`AccessControl`) |
| [ADR-023](#adr-023-multi-role-dynamic-separation-of-duty-active_roles--1-activerolegrantcondition-pr-a1-cachekeysaltprovider--cross-cell-activeroleswitched-fan-out) | Multi-Role DSD (`|active_roles| = 1`), `PR-A1` Cache Salt & Cross-Cell Fan-Out | `apps/crm-core`, `office-files`, `comms-social`, `ai-gateway` |
| [ADR-024](#adr-024-4-contour-field-level-security-fieldpolicyenforcer-anti-oracle--split-stored-generated-leakproof-search-columns-under-rls) | 4-Contour FLS Anti-Oracle Enforcer & Split Stored Generated `LEAKPROOF` Search Columns | `apps/crm-core`, `apps/ai-gateway` |
| [ADR-025](#adr-025-zero-deletion-over-quota--period-end-downgrade-governance-14-day-grace-402-фз-legal_hold_bytes-split-in-storagegauge) | Zero-Deletion Over-Quota, 14-Day Grace & 402-ФЗ `legal_hold_bytes` Split | `apps/control-plane`, `crm-core`, `office-files` |
| [ADR-026](#adr-026-unified-class-c-local-quota-counter-table-accessacc_quota_counters-under-pg_try_advisory_xact_lock--pg-19-on-conflict-do-select-for-update) | Unified Class C Counter (`access.acc_quota_counters`) Under `pg_try_advisory_xact_lock` + PG 19 `ON CONFLICT DO SELECT FOR UPDATE` | `apps/crm-core` (`AccessControl`, `Crm`, `Tasks`) |

```mermaid
flowchart LR
    S1["Stage 1 (Tx0): Identity H1 + SafeTenantRuntime L1/L2"] --> S2["Stage 2 (Tx0): Ed25519 EntitlementSnapshot + TariffRestriction"]
    S2 --> S3["Stage 3 (Tx0): Single Active Role DSD + AI Dual-Narrowing"]
    S3 --> S4["Stage 4 (Tx0): AzGuard RBAC/ABAC + FiltersAccessQueries + FLS AST"]
    S4 --> S5["Stage 5 (Tx0): Resource/Stage/Vaulter ACL + PreparedAuthorization"]
    S5 --> TX1["Tx1 Entry: 1-RTT CTE SET LOCAL 6 flexcrm.* GUCs + FOR SHARE acc_epoch_fence"]
    TX1 --> S6["Stage 6 (Tx1): PG 19 ENABLE+FORCE RLS + Post-Query FLS projectRead()"]
```

---

## ADR-019: 6-Stage Fail-Closed Access Pipeline with Strict Tx0/Tx1 Split (Banning 2nd AzGuard Read-Only DB Connection Against PgBouncer Deadlock)

#### Status
Accepted — Frozen canonical execution architecture across all 5 macro-cells (PHP `^8.6`, Laravel `^13.44` upgraded from `13.8` baseline, PostgreSQL 19, PgBouncer transaction pooling).

#### Context
FlexCRM enforces physical L1 isolation (dedicated PG 19 database `acc_<hex>` per account) and logical L2 isolation (multi-company holding structures in `org.org_companies`), plus Tariffler feature/quota gates, single-active-role RBAC/ABAC, FLS, and AI Dual-Narrowing. All application traffic runs under non-superuser PostgreSQL roles (`*_runtime`, `*_worker` with `NOBYPASSRLS`) behind PgBouncer (`pool_mode = transaction`, bounded `default_pool_size = P` per logical DB) with a strict **zero network I/O inside `DB::transaction()`** invariant. Meanwhile, `axiomasoft/azguard` refuses to execute authorization reads inside an already-open DB transaction (`authority_transaction`), raising the architectural question of whether to split authorization before Tx1 (Architecture A) or open a second read-only DB connection for AzGuard inside Tx1 (Architecture B).

#### Decision
Adopt **Architecture A — a 6-Stage Fail-Closed Access Pipeline with a strict Tx0 / Tx1 split**, and **permanently ban** opening a second read-only AzGuard DB connection inside an open transaction:

1. **Tx0 (`DB::transactionLevel() === 0` on outer handler; authenticated `BEGIN READ ONLY` path `L2-04`):**
   - **Authenticated Tx0 Read Path (`L2-04`):** Because `access.acc_active_role_sessions`, `acc_user_role_assignments`, `acc_role_permissions`, and `azg_*` are protected by `ENABLE + FORCE RLS`, Tx0 authorization reads run inside a dedicated short `BEGIN READ ONLY` transaction initialized via `TenantSqlTransaction::readOnly()` / narrow `SECURITY DEFINER` **`access.begin_authz_read_ctx(...)`** setting the 6 verified transaction-local GUCs on a clean pooled connection (leaving the outer write handler at `DB::transactionLevel() === 0`, zero write locks, zero 2nd concurrent DB connection).
   - **Stage 1 — Identity & Tenant Boundary:** Verify global identity membership `cp_identity_accounts` (H1), bind L1 DB `acc_<hex>` via `SafeTenantRuntime` (runtime verifier checking signed route + local `public.tenant_binding` `owner_id='tenant-postgres'` / `resource_ref` / `incarnation` with 0 central PG queries), and resolve L2 `company_id` + `company_mode` (`scoped | holding_subtree | holding_all`).
   - **Stage 2 — Central Tariff & Module Gate:** Verify locally cached Ed25519 `EntitlementSnapshot` ([ADR-021](#adr-021-ed25519-signed-entitlementsnapshot-300s-redis-ttl--policy_epoch-pubsub--15m-max-stale-fallback--503-fail-closed-403-feature--402-quota)) and run `TariffEntitlementRestriction(exemptsSuperAdmin: false)`.
   - **Stage 3 — Active Role Filter & AI Dual-Narrowing:** Resolve single active role (`|active_roles| = 1`, [ADR-023](#adr-023-multi-role-dynamic-separation-of-duty-active_roles--1-activerolegrantcondition-pr-a1-cachekeysaltprovider--cross-cell-activeroleswitched-fan-out)) from `access.acc_active_role_sessions`. For MCP/AI principals (RFC 8693 `sub` + `act`), compute strict Dual-Narrowing: `Tariff(Account) ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole(Company) ∩ ResourceACL`.
   - **Stage 4 — Hybrid RBAC + ABAC:** Run `AzGuard::authorize()` (or `PanelAccess::decideMany()` for batch gates, `L2-29`) using `DatabaseDynamicRoleSource`, `PreResolvedOrgScopeCompiler` (`FiltersAccessQueries`), and `FieldPolicyEnforcer` (write-guard & anti-oracle query AST guard, [ADR-024](#adr-024-4-contour-field-level-security-fieldpolicyenforcer-anti-oracle--split-stored-generated-leakproof-search-columns-under-rls)).
   - **Stage 5 — Resource & Hierarchical ACL:** Evaluate `data_scope`, `member_of_group`, `stage_scope_json`, Vaulter ACL (`AccessResolver::evaluateMany()`, [ADR-027](./04-dms-vaulter-office.md#adr-027-hierarchical-dms-acl-reject-upstream-explicit-deny-pr-v1-adopt-limited-access-inherit_grants--false--closure-table-filesv_node_ancestors-crosses_boundary--pg-19-wait-for-lsn)), and 402-ФЗ Legal Hold ([ADR-031](./04-dms-vaulter-office.md#adr-031-402-фз-legal-hold-via-host-filesdoc_legal_holds--upstream-nodedeletionguard-spi-http-423-lock-order-tdtreelocknfrh--explicit-set-local-fix-inside-purgedrivestepaction-tenancywithout)), producing an immutable `PreparedAuthorization` DTO (`policy_epoch`, `access_epoch`, `org_scope_epoch`, `active_role_id`, `role_revision`, `ResolvedFieldPolicy`, compiled `AccessPredicate`).
2. **Tx1 (`TenantSqlTransaction::run()`, and Joint Authority Root for `azg_*`/`acc_*` writes `L2-05`):**
   - **Authority Writes (`L2-05`):** Commands mutating `azg_*` / `acc_*` (role switch, grant/revoke assignments, custom role mutations) MUST enter `AzGuard`'s joint host/authority root from **`DB::transactionLevel() === 0`**, initialize the 6-GUC RLS context inside that root before the first protected access, and perform host mutation + `access.acc_epoch_fence` bump + outbox insert inside that single root (never opening an outer host `DB::transaction()` around AzGuard writes).
   - **Standard Domain Writes:** Execute optional `SET TRANSACTION ISOLATION LEVEL` strictly **first** (preventing SQLSTATE `25001`), followed by **one 1-roundtrip CTE** executing `SET LOCAL` for all 6 canonical GUCs: `flexcrm.account_id`, `flexcrm.company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids` (computed via 3-arg `org.resolve_visible_companies(actor_id, company_id, company_mode)` owned by `org_tree_reader` `NOLOGIN BYPASSRLS`, `L2-12`), `flexcrm.actor_id`, and `flexcrm.active_role_id`.
   - Execute narrow `SECURITY DEFINER` **`access.verify_epoch_fence_v1(p_actor_id, p_company_id, p_expected_epoch)`** (`L2-10`, callable by all tenant `*_runtime`/`*_worker` roles with zero raw `access.*` table grants) verifying `access.acc_epoch_fence`, `acc_roles.role_revision`, `acc_active_role_sessions.invalidated_at IS NULL`, and `azg_subject_revisions`. Any mismatch rolls back Tx1 and returns **`403 authorization_stale_revoked`**.
   - **Stage 6 — PG 19 RLS Defense-in-Depth & Post-Query FLS:** Every tenant table enforces `ENABLE + FORCE ROW LEVEL SECURITY` with **4 command-specific Template A policies** (NEVER `FOR ALL` with visible-set `USING`, cast `::uuid[]` strictly OUTSIDE the scalar subquery `L2-01`/`L2-06`):
     ```sql
     -- FOR SELECT:
     USING (company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
     -- FOR INSERT (WITH CHECK) / FOR UPDATE (USING & WITH CHECK) / FOR DELETE (USING):
     (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
     ```
     System bypass policies (`flexcrm.company_mode = 'system'`) are granted strictly `TO <cell>_maintenance, <cell>_migrator` — **never** `*_runtime` or `*_worker`. All read responses exit through `FieldPolicyEnforcer::projectRead()`.
3. **Keep `authority_transaction` Armed:** Retain AzGuard's open-transaction guard as a fail-fast regression tripwire in CI and production.

#### Real-Code Verification / Constraints
- Verified in `azguard/packages/storage/src/Internal/StorageReadSession.php:372-375` and `Storage.php:99-112`: throws `InvalidConfigurationException::failing('authority_transaction', ...)` when reading or writing inside an unrecognized open TX (confirming both `L2-04` and `L2-05`).
- Verified in `azguard/packages/storage/src/Internal/StorageRegistry.php:24`: resolves `$database->connection()` statically at boot → requires product-neutral upstream **`PR-A2`** (`ConnectionResolverInterface`, `P0.3`, registered in `AzGuardOptions.php` & `config.schema.json`) so Tx0 routes `DatabaseSource` and `azg_audit_log` to the active `acc_<hex>` connection.
- Verified in `packman-panels`: BOTH `SqlSavedViewRepository::delete()` AND `setDefault()` must invoke authorization prior to opening their write transactions (`P0.6`, `L1-14`).
- PHP 8.6 + PgBouncer requires `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true` + SCRAM-SHA-256. Runtime roles (`*_runtime`, `*_worker`) enforce `NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`, `REVOKE TRUNCATE`, `statement_timeout=5s/30s`, `lock_timeout=1s/2s`.
- Any SQL helper invoked in RLS policies MUST be `LANGUAGE sql STABLE PARALLEL SAFE` with **no `SECURITY DEFINER`** and **no `SET search_path`** (avoiding PG planner inlining loss from `0.30 ms` to `1,920–4,600 ms`).

#### Rejected Alternatives
- **Architecture B (2nd read-only AzGuard DB connection inside Tx1):** Doubles PostgreSQL backend RAM (`500` concurrent requests → `1,000` backends, `~7.5 GB` vs `~3.75 GB`), causes a **100% deterministic PgBouncer pool deadlock** under `pool_mode = transaction` when `P` concurrent requests hold Tx1 connections and exhaust `default_pool_size = P` while waiting indefinitely for slot `P+1`, breaks MVCC read-your-own-writes, and violates zero network I/O inside `DB::transaction()` on cache miss.
- **External ReBAC Cluster (Zanzibar / SpiceDB / OpenFGA):** Degrades SQL `ORDER BY`/`LIMIT` list queries (`pg_rebac` benchmark at 0.1% visibility filled 13% of `k=20` in `73.7 ms` vs `6.7 ms` SQL; `count(*)` `3.4 s` on 500k rows; `89×` mirror bloat `302 MB → 26.9 GB`), introduces eventual consistency, and breaks physical DB-per-account isolation across 500–5,000 tenants.
- **`corex-access` `#[PolicyOnly]` / Ad-Hoc Flat SQL RBAC:** Bypasses formal restriction/fencing guarantees and hardcodes single `users.department_id`.
- **Salesforce Materialized Share Tables:** Triggers cascade recalc storms during org restructures and suffers ownership skew (`>10k` rows/owner).

#### Affected Cells & Phases
- **Cells:** `apps/control-plane`, `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`, `packages/kernel`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.3`, `P0.6`), [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.2`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.4`, `P3.5`, `P3.7`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.1..P10.4`).

---

## ADR-020: Tariffler Orthogonal Slots (`plan`, `app:*`, `addon:*`, `trf_overrides`) & 4 Enforcement Classes (A–D) Across 37 Real `trf_*` Tables

#### Status
Accepted — Frozen canonical monetization/entitlement model (corrects earlier 29-table estimate to verified 37 real `trf_*` tables and unifies feature key prefixes).

#### Context
FlexCRM runs a single Max Codebase and Golden Template DB (`template_flexcrm_vN`) where plans (`solo`, `smb_pro`, `enterprise`), vertical apps (`Construction`, `TenantCommerce`, `Attendance`), add-ons (AI packs, storage, extra seats, compliance archive), and operator kill-switches must compose cleanly with bitemporal effective dates without combinatorial plan explosion or hot-path queries against `flexcrm_control`.

#### Decision
1. **Control-Plane Schema Placement:** Deploy `axiomasoft/tariffler` (`0.1.0`) exclusively in `flexcrm_control` schema `entitlements` across all **37 real `trf_*` tables** (`core`: 10, `quotas`: 26, `sponsorship`: 1) plus host tables `cp_signing_keys`, `cp_entitlement_epoch_heads`, `cp_entitlement_snapshots`, `trf_grant_freezes`, `cp_vertical_catalog`, and `cp_entitlement_outbox`.
2. **4 Orthogonal Priority Slots (`trf_assignment_revisions` + `trf_overrides`):**
   - `slot = 'plan'` (priority `100`): `solo → smb_pro → enterprise` (`base_version_id` inheritance).
   - `slot = 'app:*'` (priority `200`): `app:construction`, `app:tenant_commerce`, `app:attendance`.
   - `slot = 'addon:*'` (priority `300`): `addon:ai_pack`, `addon:storage`, `addon:seats_extra`, `addon:compliance_archive`.
   - `trf_overrides` (priority `1000`): `local_block | narrow_limit | replace_rule` (kill-switches, dunning suspension, `provision-sim` fixtures).
3. **4 Enforcement Classes (A–D) & Unified Feature Keys:**
   - **Class A (Boolean Feature Flags):** Evaluated from locally verified Ed25519 `EntitlementSnapshot` ([ADR-021](#adr-021-ed25519-signed-entitlementsnapshot-300s-redis-ttl--policy_epoch-pubsub--15m-max-stale-fallback--503-fail-closed-403-feature--402-quota)) via `TariffEntitlementRestriction(exemptsSuperAdmin: false)` with **0 CP DB RTT** on hot path. Canonical key namespaces: `org.*`, `crm.*`, `tasks.*`, `vaulter.*`, `comms.*`, `soc.*`, `ai.*`, `commerce.*` (resolving D05 `commerce.*` vs R10 `tcom.*` under `slot='app:tenant_commerce'`), `vert.construction.*` (`slot='app:construction'`), `attendance.*` (`slot='app:attendance'`), `mcp.write.enabled`.
   - **Class B (Occupancy / Capacity — `org.seats.max`, `org.companies.max`, `ai.agents.max`, `vert.construction.objects.max`):** Synchronous Wire RPC to CP `SeatOccupancy` (`trf_seat_allocations`) + `PR-6 PoolMode::Capacity` (`trf_capacity_allocations`) + `PR-7` split-phase `prepare*()`/`executePrepared*()` under D6 total physical lock order; 0 calls on reads; fail-closed `503` on CP outage.
   - **Class C (High-Cardinality Entity Caps — `crm.deals.max`, `crm.contacts.max`, `crm.pipelines.max`, `org.departments.max`, `tasks.templates.max`, `tasks.max_coassignees`):** Limit (`CoverageDecision::$limitMinor`, nonnegative decimal string or **`null`** for unlimited — retiring `"-1"` everywhere, `L2-28`) pulled from signed snapshot; counter enforced locally in tenant DB `access.acc_quota_counters` via narrow `SECURITY DEFINER` `access.consume_entity_quota_v1(...)` ([ADR-026](#adr-026-unified-class-c-local-quota-counter-table-accessacc_quota_counters-under-pg_try_advisory_xact_lock--pg-19-on-conflict-do-select-for-update)) — 0 rows in CP DB.
   - **Class D (Consumable & Gauge — `storage.gb.max`, `ai.credits.monthly`, `ai.credits.topup_pool`, `ai.overdraft_consent`, `vert.construction.smeta_runs.monthly`):** `StorageGauge` (`storage.active_bytes` vs `storage.legal_hold_bytes`, [ADR-025](#adr-025-zero-deletion-over-quota--period-end-downgrade-governance-14-day-grace-402-фз-legal_hold_bytes-split-in-storagegauge)) + `ControLLM` 2-phase Wire v2 (`budget_preview → reserve_v2 → authorize_dispatch [dispatch_authorized === true && replayed === false && localCasAcquired === true] → capture_v2 / record_overdraft_v2 / release_v2 / refund_v2`) + `PR-3` ordered multi-pool spillover, `PR-4` hierarchical sublimits, and `PR-9` pre-PSP refund freeze (`trf_grant_freezes`).

#### Real-Code Verification / Constraints
- Live inspection of `~/projects/packages/tariffler` confirmed **37 `trf_*` tables** across 8 migrations (`core` 10, `quotas` 26, `sponsorship` 1), superseding the earlier 29-table estimate in `domains/05` and `phase-03/PHASE.md`.
- **Phase 00 Blockers (`P0.1`):** All 5 actual `tariffler` manifests (root + 4 subpackages: `core`, `quotas`, `sponsorship`, **`testkit`** — NOT `laravel`, `L1-05`) currently restrict `"php": ">=8.4 <8.6"`, and `TarifflerServiceProvider.php:33`, `QuotasServiceProvider.php:28`, `SponsorshipServiceProvider.php:19` unconditionally call `$this->loadMigrationsFrom(...)` (violating CI gate `S21`, `packman.schema.auto_load_migrations = false`) — fixed via neutral `PR-0`.
- Verified `PolicyView.php:57` opens `REPEATABLE READ READ ONLY` TX (`LogicException` if `transactionLevel() !== 0`); `CoverageDecision::$limitMinor` is `?string` (`NUMERIC(38,0)` — zero `float`, accepting strictly nonnegative decimal strings for `Limited` and **`null`** for `RuleState::Unlimited`, retiring `"-1"` everywhere per `L2-28`).
- Confirmed missing upstream capabilities scheduled in `P0.1`: `PR-1` (`FeatureEvaluation::$attributes`), `PR-2` (`DecideAccess::decideMany()`), `PR-3` (`trf_pool_binding_pools`), `PR-4` (sublimits `coveragePath`), `PR-5` (`FundingCalendar` quarterly/annual), `PR-6` (`PoolMode::Capacity` + `trf_capacity_allocations`), `PR-7` (split-phase `prepare*()`/`executePrepared*()` + D6 lock order: `pg_advisory_xact_lock → trf_reservations → trf_pools/balances → trf_grants → trf_pool_bindings/windows → ancestor_sublimit → trf_consent_windows → outbox`), `PR-8` (`SignedSnapshotExporter`), `PR-9` (refund freeze / atomic `voidGrant` + `issueGrant` reissue).

#### Rejected Alternatives
- **Calling `DecideAccess::decide()` Directly on Every Tenant Request:** Saturates CP connection pool under `REPEATABLE READ`, adds cross-DB RTT to every API call, and makes CP a hard SPOF for all CRM reads.
- **Flat Non-Orthogonal Plan SKU Matrix:** Causes `O(2^N)` SKU explosion across verticals and add-ons and entangles renewal/cancellation lifecycles.
- **Centralizing Class C Entity Counts in `flexcrm_control`:** Leaks millions of tenant CRM records into CP DB and demands cross-DB 2PC.
- **Using `commerz-subscriptions` in Control Plane:** Conflicts with `billium-schedule` + Tariffler bitemporal revisions; strictly banned in `apps/control-plane` by Deptrac/Composer CI.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`Entitlements`, `SaasBilling`, `AiMetering`), `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.1`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.1`, `P3.3`, `P3.7`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.1`), [Phase 08](../phases/phase-08-commerce-billing-aifina-seam/PHASE.md) (`P8.2..P8.6`), [Phase 09](../phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) (`P9.3`).

---

## ADR-021: Ed25519 Signed `EntitlementSnapshot` (`300s` Redis TTL + `policy_epoch` Pub/Sub + `15m` Max-Stale Fallback → `503` Fail-Closed; `403` Feature / `402` Quota)

#### Status
Accepted — Frozen canonical contract resolving R03 vs R10 TTL, envelope, and HTTP status discrepancies.

#### Context
Tenant cells need zero-RTT local entitlement evaluation that cannot be forged by a compromised tenant DB/worker, invalidates sub-second on `trf_overrides` kill-switches or downgrades, avoids Redis `noeviction` memory exhaustion across 5,000 accounts, eliminates webhook truncation bugs (Stripe `#280`), and fails closed predictably when Control Plane is unreachable.

#### Decision
1. **Atomic Snapshot Materialization & Ed25519 Signing:**
   - Every Tariffler mutation atomically bumps `entitlements.cp_entitlement_epoch_heads.policy_epoch++`, computes the **complete** account entitlement matrix in one call via `DecideAccess::decideMany()` (`PR-2`), serializes to **RFC 8785 JCS** (UTF-16-BE key sort, ASCII keys, **0 floats**, nonnegative decimal string encoding for finite `NUMERIC(38,0)` `limit_minor` fields and **`null`** for unlimited — retiring `"-1"` everywhere, `L2-28`), signs with **PureEdDSA Ed25519 (RFC 8032)** using domain separation and rotatable `entitlements.cp_signing_keys` (`active | verify_only | revoked`, `>= 7d` overlap), and persists to `entitlements.cp_entitlement_snapshots`.
   - Flat canonical schema (`entitlement.snapshot.v1`, `L3-09`, `L3-16`): `{schema_version, account_id, policy_epoch, issued_at, write_expires_at, read_expires_at, account_billing_state, grace, slots, features, limits, pool_states, key_id, signature_ed25519}` — where `account_billing_state` explicitly includes **`grace_over_quota`** alongside `active | downgrade_scheduled | read_only_over_quota | read_only_suspended | archived_export_only`.
2. **3-Tier Distribution, Separate Write/Read Deadlines & Same-Epoch Renewal (0 I/O Inside DB TX, `L3-16`):**
   - **L1/L2 Redis 7 (`noeviction`):** Post-commit outbox (`trf_outbox`) writes the signed snapshot to Redis with **finite `TTL = 300s`** (preventing unbounded `noeviction` OOM) and broadcasts **`policy_epoch` Pub/Sub invalidation** (`entitlements.policy_epoch.bumped`) to flush cell caches and notify long-lived daemons (Laravel Reverb, Vaulter Hocuspocus/Univer, `McpHub`). Cold misses serialize via single-flight `SET NX EX 3`.
   - **L3 Tenant DB Fallback (`org.org_entitlement_cache`):** Updated via anti-rollback `UPSERT` accepting `EXCLUDED.policy_epoch > org_entitlement_cache.policy_epoch` **OR same-epoch signed renewal** (`EXCLUDED.policy_epoch = org_entitlement_cache.policy_epoch` ONLY when policy content digest is identical and `EXCLUDED.issued_at > org_entitlement_cache.issued_at` with valid Ed25519 signature, preventing unchanged snapshots from aging out). Every cell locally verifies Ed25519 signature, `key_id`, `account_id`, and monotonic `policy_epoch` before trust.
   - **Separate Signed Write (`300s`) & Read (`900s` = `15m`) Deadlines → Fail-Closed `503`:** If CP and Redis are unreachable, a cryptographically valid L3 snapshot authorizes mutations strictly up to **`write_expires_at` (`300s`)** and reads strictly up to **`read_expires_at` (`900s` / `15m`)** (`X-Entitlement-Cache-State: stale`). Past the applicable deadline, requests fail closed with **`HTTP 503 entitlement_snapshot_stale`**. Any tampered signature or `account_id` mismatch fails immediately with **`HTTP 403 entitlement_unverifiable`**.
3. **Standardized Denial Codes (RFC 9457 `application/problem+json` + MCP `2026-07-28` / `2025-11-25`, `L2-40`):**
   - Disabled feature/vertical/override (`Class A` / `local_block`) → **`HTTP 403 tariff_feature_disabled`** (`exemptsSuperAdmin: false`).
   - Exceeded quota / exhausted credits / over-quota write freeze (`Class B/C/D`, including `crm.deals.max`, `crm.contacts.max`, `crm.pipelines.max`) → single canonical code **`HTTP 402 quota_exceeded`** (body carries `quota_class`, `feature_key`, `limit_minor`, `current_minor`, `requested_delta`, `policy_epoch`, `upgrade_hint`).
   - Burst rate limit → **`HTTP 429 rate_limit_exceeded`**.
   - MCP tools NEVER return JSON-RPC protocol errors for tariff/quota denials; they emit `CallToolResult{isError: true, structuredContent: {problem_type, category, isRetryable: false, ...}}`.

#### Real-Code Verification / Constraints
- `CoverageDecision::$limitMinor` in real `tariffler` is `?string` (`NUMERIC(38,0)`), confirming limits MUST be JSON decimal strings (correcting R10's unsafe JSON integer draft that loses precision above `2^53`).
- Redis 7 runs `--appendonly yes --appendfsync everysec --maxmemory-policy noeviction` — finite `300s` TTL on snapshot keys is non-negotiable for cluster stability.
- Ed25519 public keys are distributed via immutable deployment config / central keyset (never loaded from tenant DB), ensuring forged `org.org_entitlement_cache` rows are rejected unconditionally.
- Requires `P0.1` `PR-2` (`decideMany`) and `PR-8` (`SignedSnapshotExporter`).

#### Rejected Alternatives
- **No-TTL Redis Keys + 24h Stale Window (R10 draft):** Risks Redis `noeviction` OOM across 5,000 accounts and permits up to 24h of unbilled mutations after suspension during partitions.
- **30s Hard-Fail Window Returning `403` on CP Blips (R03 draft):** Conflates transient 1-minute CP maintenance with RBAC denial and triggers client retry storms.
- **HMAC-SHA256 Shared Secret:** Placing the signing secret in tenant cells lets any compromised worker mint forged `Enterprise` snapshots.
- **Incremental Feature Delta Webhooks:** Vulnerable to out-of-order delivery, missed resets, and 10-item truncation (Stripe `#280`).

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`Entitlements`, `Provisioning`), `apps/crm-core` (`OrgStructure`, `AccessControl`), `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`, `packages/kernel`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.1`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.2`, `P3.7`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.3`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.1`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.1`).

---

## ADR-022: Hybrid `AzGuard` System + DB Dynamic Roles (`DatabaseDynamicRoleSource`, SQL Scope Compilation on `FiltersAccessQueries` per Real SPI, `TariffEntitlementRestriction(exemptsSuperAdmin: false)`)

#### Status
Accepted — Frozen RBAC/ABAC integration aligned 100% with verified real `AzGuard\*` package contracts.

#### Context
FlexCRM ships 8 immutable system roles (`company_owner`, `company_admin`, `department_head`, `sales_manager`, `employee`, `accountant`, `external_auditor`, `ai_agent_service`) while allowing customers to clone-to-customize roles per company with 8 hierarchical scopes (`none < own < coassignee < department < department_tree < company < holding_subtree < holding_all`), N:M department memberships (`org.org_department_members`), pipeline stage restrictions (`stage_scope_json`), delegated-admin anti-escalation rules, and SQL list filtering via `Visibility::visibleTo()`. Live source verification of `~/projects/packages/azguard` uncovered critical SPI discrepancies in initial research drafts that must be baked into the canonical design.

#### Decision
1. **Hybrid System + Custom Role Storage (`access` schema, `ENABLE + FORCE RLS`):**
   - Store system (`is_system = true`, `company_id IS NULL`) and company-custom (`is_system = false`, `cloned_from_role_id`) roles in `access.acc_roles`, permission rules in `access.acc_role_permissions` (denormalized `company_id` synced by trigger for zero-subquery RLS; `CHECK` banning `ai.*`/`ai.**` wildcards on HITL/domain permissions; `stage_scope_json`, `field_policy_json`, `condition_json`), and assignments in `access.acc_user_role_assignments` (immutable `company_id`/`user_id` via `BEFORE UPDATE` trigger; transfers implemented as revoke-and-create, `L2-14`), alongside the 7 native `azg_*` tables synced strictly via AzGuard's joint host/authority root entered from `DB::transactionLevel() === 0` (`L2-05`, never raw SQL triggers writing into `azg_*`).
   - **Clone-to-Customize & Anti-Escalation:** System roles are locked by `acc_roles_protect_system_trg` and `acc_role_permissions_guard_trg` (`app.allow_system_seed = 'on'` restricted to seeders). `RoleAdministrationService` enforces AWS IAM Permissions Boundaries invariants (Tx0 + joint authority root): granted permission `∈ EffectivePerms(Actor) ∩ TariffEnabled(Account)`, `scope_rank(target) <= scope_rank(actor)`, `fls_rank(target, f) <= fls_rank(actor, f)`, no self-active-role edits, no modifying/removing principals with `target.hierarchy_rank < actor.hierarchy_rank`, and `ai.agent.publish` enforces `publisher ≠ last_editor` SoD.
   - **Concurrency-Safe Last-Owner Lockout Guard (`L2-14`):** `acc_ura_prevent_last_owner_trg` (`CONSTRAINT TRIGGER ... DEFERRABLE INITIALLY DEFERRED`, `SECURITY DEFINER` under narrow guard role) acquires `pg_advisory_xact_lock(hashtextextended('acc:owner_lockout:' || company_id, 0))`, requires at least one non-expiring `company_owner` (`expires_at IS NULL`) or guaranteed successor before accepting expiry/revocation, fences both affected principals on revocation/re-grant, and rejects removing/revoking the last active `company_owner` of a non-deleted company (`P0001 lockout_prevented.last_company_owner`).
2. **Real-SPI `AzGuard\*` Wiring (`L2-29`, `L4-32`):**
   - `DatabaseDynamicRoleSource` implements `P0.3`'s **`DynamicRoleSource`** (`AzGuard\Contracts\Sources\ProvidesGrants` + `FiltersQueries`), loading grants from `access.acc_role_permissions` carrying `role_id`, `data_scope`, `stage_scope`, and `condition` inside `Grant::of(..., fields: [...])`.
   - **SQL Scope Compilation Strictly on `FiltersAccessQueries`:** `PreResolvedOrgScopeCompiler` implements `AzGuard\Contracts\Authorization\FiltersAccessQueries::predicate(AccessRequest, string $resourceType, EvaluationContext, Grant|RoleContribution|null): AccessPredicate` on a `GrantCondition` / `Policy` (prohibition on `FiltersQueries::contextsCovering()` is scoped strictly to conditions/restrictions, `L4-32`). Batch checks use `AzGuard\Contracts\Panels\PanelAccess::decideMany($requests)` (`L2-29`).
   - **N:M Department Resolution & 4-Tier Adaptive SQL Compilation:**
     - Priority: explicit `assignment.department_id` → else `condition_json.dept_membership_filter` (`lead_only` default for `department_head` / `department_tree`, `primary_only`, `any_membership`).
     - `N = 0` → `AccessPredicate::deny()` (`1 = 0`).
     - `N = 1` → `AccessPredicate::eq('department_id', $id)` (guards against PG single-element `= ANY` planner bug `#17922`).
     - `2 <= N <= 500` → `AccessPredicate::in('department_id', $ids)` compiled via **`PR-A3`** (`PredicateCompiler`) to `= ANY($1::uuid[])` (1 bind parameter, PG 19 nbtree SAOP + Skip Scan).
     - `N > 500` or 100% company coverage → `eq('company_id', $cid)` or `exists('departmentClosure', in('ancestor_id', $roots))` over `org.org_dept_closure` / `access.acc_node_ancestors`.
3. **Tariff Restriction Above SuperAdmin:**
   - `TariffEntitlementRestriction implements AzGuard\Contracts\Authorization\Restriction, FiltersAccessQueries` returns **`exemptsSuperAdmin(): false`** unconditionally so `company_owner` / `SuperAdmin` can never bypass Tariffler feature flags or `local_block` overrides, returning `RestrictionResult::pass()` or `RestrictionResult::deny('tariff_feature_disabled')` (strict `snake_case`).

#### Real-Code Verification / Constraints
Live audit of `~/projects/packages/azguard` verified 6 mandatory constraints superseding earlier drafts:
1. Root namespace is **`AzGuard\*`** (not `AxiomaSoft\AzGuard\*`).
2. Context interface is **`AzGuard\Contracts\Authorization\EvaluationContext`** (no `AuthorizationContext`, no `->extension()`; active tenant/role/org scope is injected via request-scoped `CurrentAccessContext` service).
3. `ProvidesGrants` declares `grants(SubjectRef, array $scopes, EvaluationContext): iterable` (no `grantsFor()` or `GrantSet`).
4. `FiltersQueries::contextsCovering()` returns `?AssignmentScopeSelection` with a hard 1,000-ref `selection_budget` (`ReadAttempt.php:582-594`) and **cannot** return `AccessPredicate` — hence SQL scope compilation MUST live on `FiltersAccessQueries::predicate()`.
5. `RestrictionResult` provides `pass()` (not `allow()`) and `deny(string $reason)` (1 argument, regex `/\A[a-z][a-z0-9]*(_[a-z0-9]+)*\z/`; dotted codes throw `InvalidSourceContributionException`).
6. `AccessPredicate::all(self ...$predicates)` / `any(self ...$predicates)` are variadic, and `PredicateCompiler.php:252` emits N-bind `whereIn()` — requiring **`PR-A3`** (`= ANY($1::type[])`) and **`PR-A0`** (root `composer.json` `<8.7`) in `P0.3`.

#### Rejected Alternatives
- **In-Place Mutation of System Roles:** Breaks platform upgrades, audit baselines, and deterministic `provision-sim` verification.
- **Returning Department Scopes via `FiltersQueries::contextsCovering()`:** Violates real SPI return type and trips the 1,000-ref `selection_budget` on large enterprise org trees.
- **Embedding `ltree` `<@` Operator Inside `AccessPredicate`:** Unsupported across portable `AccessPredicate` ops and adds lossy GiST overhead on high-churn CRM tables.
- **`TariffEntitlementRestriction::exemptsSuperAdmin(): true`:** Lets `company_owner` bypass paid verticals (`app:construction`, `app:tenant_commerce`) and holding-mode paywalls.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`AccessControl`, `OrgStructure`), `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.3`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.4`, `P3.5`, `P3.6`, `P3.7`).

---

## ADR-023: Multi-Role Dynamic Separation of Duty (`|active_roles| = 1`), `ActiveRoleGrantCondition`, `PR-A1` `CacheKeySaltProvider` & Cross-Cell `ActiveRoleSwitched` Fan-Out

#### Status
Accepted — Frozen canonical session/role-switching invariant across HTTP, API keys, OAuth 2.1, Queues, WebSockets, Vaulter, and MCP.

#### Context
Enterprise users routinely hold multiple orthogonal role assignments in the same company (e.g., `company_admin` + `accountant`). Unioning all assigned roles (Bitrix24/Odoo model) breaks Separation of Duty (SoD), exposes confidential fields/stages across roles, corrupts audit attribution, and causes cross-role permission cache poisoning (Odoo `#283301`).

#### Decision
1. **Strict Dynamic Separation of Duty (`|active_roles(session)| = 1`):**
   - Model session role activation after ANSI/INCITS 359 DSD & AWS STS `AssumeRole`. Every active session binds to **exactly one** role in `access.acc_active_role_sessions` (`UNIQUE (session_key, channel)` across `web_session | api_key | oauth_token | ws_reverb | mcp_session | queue_job`). Assigned roles are **never** OR-merged.
2. **`ActiveRoleGrantCondition` & Upstream `PR-A1` (`CacheKeySaltProvider`):**
   - `ActiveRoleGrantCondition implements GrantCondition, FiltersAccessQueries` checks `$grant->fields()['role_id'] === $ctx->activeRoleId` inside `allows(Grant|RoleContribution, AccessRequest, EvaluationContext): bool`.
   - Upstream **`PR-A1`** adds product-neutral `CacheKeySaltProvider` to `axiomasoft/azguard`, mixing a canonical SHA-256 salt `(account_id, company_id, principal_type, principal_id, active_role_id, role_revision, policy_epoch, access_epoch, org_scope_epoch, agent_id, tool_allowlist_hash)` into `PermissionSetCache::key()`. Eliminates cross-role cache poisoning without O(N) Redis `DEL` scans.
3. **Deterministic Role Switching & Revocation (`POST /api/v1/auth/switch-role`):**
   - Tx0 validates H1 membership, `org.holding_mode` (when switching to a non-root company), active non-revoked assignment, and non-archived role.
   - Tx1 upserts `access.acc_active_role_sessions` (`session_epoch++`, clears `invalidated_at`), writes `role.switched` to `azg_audit_log`, and emits outbox event `ActiveRoleSwitched` (`access.active_role.switched`).
   - On assignment revocation or role archival/deletion, triggers `acc_ura_change_trg` and `acc_roles_invalidate_sessions_trg` immediately stamp `invalidated_at = now()`, `session_epoch++`, and bump `access.acc_epoch_fence.access_epoch++`. Subsequent calls fail closed with **`403 role_inactive`** + `switchable_roles[]` — **never** silently falling back to `is_default`.
4. **4-Channel Propagation & Cross-Cell Fan-Out:**
   - **Web/SPA:** `acc_active_role_sessions` is authoritative; `X-Active-Role-Id`/`X-Company-Id` mismatch → `409 active_role_mismatch`; 0 roles → `403 no_active_role_in_company`; `>1` roles with no session and no single `is_default` → `409 active_role_selection_required`.
   - **API Key / OAuth 2.1:** `api_key` is pinned to strictly 1 `(company_id, role_id)` (partial unique index; `switch-role` → `403 role_switch_forbidden_for_api_key`). OAuth JWT (`<=15m`) carries `(company_id, active_role_id, session_epoch)`; switch uses RFC 8693 exchange revoking prior `jti`.
   - **Queues (`QueueContextBoundary`):** Propagates `ExtensionRef('flexcrm:org_scope', {account_id, company_id, principal_type, principal_id, active_role_id, assignment_id, role_revision, policy_epoch, access_epoch})`; workers re-verify live assignment in Tx0 + `revalidateCommand()` in Tx1 (`RoleRevokedException` fail-closed).
   - **Cross-Cell `ActiveRoleSwitched` Fan-Out:**
     - `apps/comms-social` (Laravel Reverb): emits `session.role_switched` and drops privileged WS channel subscriptions immediately.
     - `apps/office-files` (Vaulter): bumps `subject:<user_uuid>` in `v_collaboration_permission_versions` + publishes `vaulter:collab:control` ([ADR-029](./04-dms-vaulter-office.md#adr-029-sub-second-live-revocation-across-hocuspocus-v4-1234--univer-sheets-3101-via-4-vector-v_collaboration_permission_versions-redis-vaultercollabcontrol--server-side-pv-fencing-http-409)), disconnecting Hocuspocus & Univer rooms with `4403`.
     - `apps/ai-gateway` (`McpHub`): returns `403 mcp_delegation_revoked`, invalidates session `tools/list`, and cancels pending HITL `ConfirmationGate` requests.

#### Real-Code Verification / Constraints
- Verified in `azguard/packages/core/src/Authorization/Internal/Cache/PermissionSetCache.php:77–92`: `key()` caches raw `Grant|RoleContribution` sets keyed by `[namespace, $revision, $generation, $subject, $tenant, $contexts, $source, $readMode, $authority]` (explicitly never a decision cache). Because `DatabaseDynamicRoleSource::grants()` scopes returned grants to `active_role_id` under `Volatility::Stable`/`Request`, switching `company_admin → accountant` **still poisons the raw grant cache** unless `PR-A1` (`CacheKeySaltProvider`) salts the cache key.
- Verified `Grant::of()` stores metadata in `$grant->fields()` (no `->meta()`); `GrantCondition::allows()` takes 3 arguments.
- CI Gate 3 explicitly warms cache as `company_admin`, switches to `accountant`, and asserts `crm.deal.delete` returns `403`, Reverb WS drops, Vaulter `pv` increments, and MCP `tools/list` rebuilds.

#### Rejected Alternatives
- **OR-Union of All Assigned Roles:** Violates SoD, leaks admin permissions during accounting work, and renders FLS/stage scoping meaningless for multi-hat users.
- **Silent Fallback to `is_default` Role on Revocation:** Causes unannounced authority switches mid-session, risking accidental mutations under an unintended role.
- **Redis Pattern `DEL` on Role Switch:** Introduces O(N) blocking scans and cross-session invalidation races for users logged in on multiple devices.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`AccessControl`), `apps/office-files` (`DocumentVault`, `OfficeCollab`), `apps/comms-social` (`Reverb`, `Notifications`), `apps/ai-gateway` (`McpHub`), `packages/kernel`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.3`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.4..P3.7`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.2`, `P5.3`), [Phase 06](../phases/phase-06-comms-messenger-feed-events-audit/PHASE.md) (`P6.5`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.2`).

---

## ADR-024: 4-Contour Field-Level Security (`FieldPolicyEnforcer` Anti-Oracle + Split Stored Generated `LEAKPROOF` Search Columns Under RLS)

#### Status
Accepted — Frozen canonical FLS & RLS-safe search specification (152-FZ PII & OWASP API3:2023 CWE-915 defense).

#### Context
Commercial CRM and HR records contain sensitive fields (`cost_price`, `margin`, `salary`, `contact.phone`, `company.inn`, `discount_pct` cap) that vary per active role. Naive response masking is trivially defeated by Mass Assignment (`PATCH`) and query-planner binary-search oracles (extracting `margin` in 14 requests, `salary` in 23 requests, `amount` in 27 requests, `INN` in 34 requests, and `argmax` via `?sort` in 1 request). Furthermore, under PostgreSQL 19 RLS, non-`LEAKPROOF` expressions (`lower()`, `LIKE`, `pg_trgm ILIKE`) inhibit index pushdown (`0.21 ms → 45 ms`).

#### Decision
1. **Immutable `ResolvedFieldPolicy` & 4-Contour `FieldPolicyEnforcer`:**
   - Compute `ResolvedFieldPolicy` once in Tx0 from `acc_role_permissions.field_policy_json` under strict linear rank **`Hidden(0) < Masked(1) < ReadOnly(2) < ReadWrite(3)`** (intersection across AI Dual-Narrowing or scopes = `min()`). Enforce across **all 4 contours**:
     - **Contour 1 — Pre-Hydration Write Guard:** Inspects raw input payload in `FormRequest`/Action before model hydration; any field with `mode < ReadWrite` or exceeding `max_write_value` (e.g., `discount_pct > 15`) fails with **`403 field_write_forbidden`** (closes CWE-915).
     - **Contour 2 — Recursive Allowlist Read Projector (`projectRead()`):** Direct `Model::toArray()` and `Model::toJson()` are **banned** on FLS entities (PHPStan gate); `JsonResource` outputs pass through `FieldPolicyEnforcer::projectRead()`, which physically omits `Hidden` keys and applies deterministic masking (`phone_last4`, etc.) on `Masked` keys.
     - **Contour 3 — Query Planner Anti-Oracle Guard:** `?filter`, `?sort`, `?group_by`, `?distinct`, and `?agg` accept **strictly `mode >= ReadOnly`** — rejecting **both `Hidden` AND `Masked`** fields. Recursively walks `$and`/`$or`/`$nor`, dot-paths, and JSONB paths. Hidden fields and nonexistent fields return the **identical `400 invalid_query_field`** error (blocking schema probing).
     - **Contour 4 — MCP / RAG Redaction:** Confidential fields (`salary`, `cost_price`, `margin`, `passport`, `bank_account`) are banned from `ai_knk` vector embeddings; chunks store `(account_id, company_id, department_id, group_id, sensitivity_tier)` filtered **pre-retrieval** before HNSW similarity scoring; all MCP responses and structured logs pass `projectRead()` with Dual-Narrowed policy.
2. **Split Stored Generated `LEAKPROOF` Search Columns Under PG 19 RLS:**
   - Normalized lookup columns (`email_lower`, `phone_e164`) MUST be `GENERATED ALWAYS AS (...) STORED` backed by composite B-tree `(company_id, email_lower)` and `text_pattern_ops` (`~>=~`/`~<~`) so queries remain `LEAKPROOF` and push cleanly into indexes under RLS.
   - Full-text search splits into **`search_vector_public`** vs **`search_vector_pii`** (stored generated `tsvector`); financial/HR secrets (`salary`, `cost_price`, `margin`) are **never** indexed in any FTS vector. Query builders target `search_vector_pii` only when the actor holds `mode >= ReadOnly` on all PII-indexed columns.

#### Real-Code Verification / Constraints
- Verified PostgreSQL 19 `pg_proc.proleakproof = false` for `lower()`, `LIKE`, and `pg_trgm ILIKE`, causing `~214×` latency regression (`0.21 ms → 45 ms`) under RLS without stored generated columns.
- `access.acc_role_permissions.field_policy_json` enforces `CHECK (jsonb_typeof(field_policy_json) = 'object')` supporting `default_mode`, `explicit_deny[]`, per-field `{mode, max_write_value, mask_strategy}`, and glob `patterns[]`.
- CI Gate 4 runs automated anti-oracle fuzzing over `?sort`, `?filter`, `$or`, nested paths, `?distinct`, `?agg`, FTS, and `PATCH` asserting symmetric `400 invalid_query_field` and `403 field_write_forbidden`.

#### Rejected Alternatives
- **Permitting `?filter`/`?sort` on `Masked` Fields:** Enables exact value exfiltration via binary-search range predicates in `14..34` requests and single-request `argmax` leaks.
- **Distinct Error Codes (`403 field_hidden` vs `400 unknown_field`):** Leaks schema existence of hidden custom/confidential attributes.
- **Single Combined `search_vector`:** Leaks hidden PII/salary/margin tokens through full-text search hit membership.
- **Per-Role PostgreSQL Column `GRANT SELECT (col)`:** Incompatible with dynamic tenant-defined custom roles and the 28-role fixed PG 19 cluster model.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`AccessControl`, `Crm`, `OrgStructure`, `Tasks`), `apps/ai-gateway` (`KnowledgeRag`, `McpHub`).
- **Phases / Tasks:** [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.4`, `P3.5`, `P3.7`), [Phase 04](../phases/phase-04-crm-core-tasks-dynamic-processes/PHASE.md) (`P4.1..P4.9`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.3`, `P7.7`).

---

## ADR-025: Zero-Deletion Over-Quota & Period-End Downgrade Governance (14-Day Grace, 402-ФЗ `legal_hold_bytes` Split in `StorageGauge`)

#### Status
Accepted — Frozen canonical lifecycle policy for upgrades, downgrades, dunning, and 402-ФЗ WORM storage compliance.

#### Context
Tenants upgrade mid-cycle, schedule downgrades, expire vertical/add-on slots, exceed seat/company/entity/storage quotas, or enter dunning. Automatic record purging (Bitrix24 50-day Free purge) violates Russian statutory 5-year primary document retention (402-ФЗ ст. 29 / НК РФ ст. 23). Mid-cycle negative proration breaks Russian UPD 5.03 / UKD / 54-FZ accounting invariants. Counting legally immutable 402-ФЗ Legal Hold files inside operational storage caps creates a compliance deadlock where tenants cannot delete held files to clear an over-quota write-block.

#### Decision
1. **Absolute Zero-Auto-Deletion Guarantee:** No downgrade, over-quota condition, add-on expiry, or unpaid suspension may **ever** automatically delete tenant records or files. All violations degrade strictly to Restricted Write / Read-Only while keeping read, export, and billing/remediation endpoints open.
2. **Asymmetric Upgrade / Downgrade Proration:**
   - **Mid-Cycle Upgrade:** Immediate activation with calendar-day `ROUND_HALF_UP` kopek proration via `ext-bcmath` (`brick/money`, 0 `float`, `proration_delta_minor > 0`), granting delta AI credits `max(0, new_credits - old_credits)` (blocks upgrade/downgrade credit arbitrage).
   - **Voluntary Downgrade:** Scheduled strictly for `current_period_end` (`downgrade_scheduled`) in `billium-schedule` — **zero** mid-cycle negative invoices or UKD. On rollover, excess usage enters a **14-day `grace_over_quota`** window before deterministic auto-freeze.
3. **Deterministic 7-Scenario Over-Quota Matrix:**
   - **`org.companies.max`:** Primary company (`org.org_companies.is_primary = true`, partial unique index) remains writable; excess companies transition to `quota_freeze_status = 'read_only_over_quota'` (`402 quota_exceeded`), read/export preserved under L2 RLS, workers paused.
   - **`org.seats.max`:** Excess members transition to `org.org_company_members.seat_state = 'frozen_over_quota'` preserving authorship/audit history; deterministic auto-keep priority: `company_owner` (**never frozen**, enforced by `CHECK (NOT (is_company_owner AND seat_state = 'frozen_over_quota'))`) → `company_admin` (`created_at ASC`) → others (`last_active_at DESC`); admin reconciles via `POST /api/v1/org/seats/reconcile`.
   - **`storage.gb.max` (402-ФЗ `StorageGauge` Split):** `StorageGauge` tracks **two disjoint meters**: `storage.active_bytes` (operational files) vs `storage.legal_hold_bytes` (blobs pinned by active `files.doc_legal_holds`, [ADR-031](./04-dms-vaulter-office.md#adr-031-402-фз-legal-hold-via-host-filesdoc_legal_holds--upstream-nodedeletionguard-spi-http-423-lock-order-tdtreelocknfrh--explicit-set-local-fix-inside-purgedrivestepaction-tenancywithout)). Operational upload blocks (`402 quota_exceeded`; `413` max file size) evaluate strictly `storage.active_bytes` so 402-ФЗ WORM retention never deadlocks quota recovery (downloads & non-held deletes remain open; held deletes return `423 Locked`).
   - **`crm.deals.max` (Class C):** `POST`/import/unarchive blocked (`402 quota_exceeded`); `PATCH`/stage close (`won`/`lost`)/archive/delete remain open.
   - **Disabled `app:*` Vertical Slot:** Transitions to `archive_read` + `POST /api/v1/exports/vertical/{slot}` (90d for readers, indefinite for `company_owner`); writes return `403 tariff_feature_disabled`; MCP omits write tools.
   - **`ai.credits`:** Hard stop (`402 quota_exceeded`) unless `ai.overdraft_consent` active up to cap; 80%/95% alerts + `X-AI-Credits-Remaining-Minor`.
   - **Unpaid Dunning:** `D+0/3/7/10` notifications → `D+14 read_only_suspended` (`402 quota_exceeded` on domain writes; billing/export whitelisted) → `D+90 archived_export_only`.

#### Real-Code Verification / Constraints
- Verified `Tariffler\Quotas\Meters\StorageGauge` (`recordGauge`, `aggregate`, `trf_gauge_samples`) natively computes BCMath `byte_seconds`, `time_weighted_avg`, `peak`, and `latest` per meter key — supporting separate `storage.active_bytes` and `storage.legal_hold_bytes` series without core schema hacks.
- Canonical tenant org table names are `org.org_companies` and `org.org_company_members` (superseding R10's draft `org.companies`/`org.users`).
- Quarterly/annual cadences require `P0.1` `PR-5` (`FundingCalendar`). Phase 03 runs autonomously with `provision-sim` (`funding_mode = 'none'`) + `NullBillingHookAdapter`, activating `billium-schedule` in Phase 08 with 0 line changes in `apps/crm-core` (enforced by Deptrac).

#### Rejected Alternatives
- **Automatic Data Purge After Grace (Bitrix24 50-Day Rule):** Violates 402-ФЗ ст. 29 / НК РФ ст. 23 statutory retention and causes irreversible tenant data loss.
- **Immediate Mid-Cycle Negative Proration (Stripe Default):** Generates mid-period Russian UKD and 54-FZ return receipts on every plan adjustment, complicating Account 62 GL reconciliation.
- **Single Combined `storage.total_bytes` Quota Gate:** Permanently locks out tenants whose 402-ФЗ Legal Hold archive exceeds a downgraded tier's storage cap.
- **Unordered Seat Freezing Without `company_owner` Pin:** Can lock out the sole account owner authorized to upgrade or reconcile seats.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`Entitlements`, `SaasBilling`), `apps/crm-core` (`OrgStructure`, `Crm`), `apps/office-files` (`DocumentVault`), `apps/ai-gateway`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.1`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.3`, `P3.7`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.1`, `P5.2`), [Phase 08](../phases/phase-08-commerce-billing-aifina-seam/PHASE.md) (`P8.2..P8.6`).

---

## ADR-026: Unified Class C Local Quota Counter Table (`access.acc_quota_counters`) Under `pg_try_advisory_xact_lock` + PG 19 `ON CONFLICT DO SELECT FOR UPDATE`

#### Status
Accepted — Frozen canonical Class C counter design unifying R03 `access.acc_quota_counters` and R10 `org.org_entity_quota_counters`.

#### Context
High-cardinality Class C entity limits (`crm.deals.max`, `crm.contacts.max`, `crm.pipelines.max`, `org.departments.max`, `tasks.templates.max`, `tasks.max_coassignees`) cannot reside in `flexcrm_control` and cannot execute unserialized `SELECT COUNT(*)` inside concurrent `POST`/import requests without bypassing caps or causing table-level lock storms on `crm.crm_deals`. Earlier drafts proposed two separate counter tables (`access.acc_quota_counters` in R03 vs `org.org_entity_quota_counters` in R10).

#### Decision
1. **Single Canonical Table (`access.acc_quota_counters`, `ENABLE + FORCE RLS`) & Narrow `SECURITY DEFINER` Operations (`L2-10`, `L2-27`):**
   - Consolidate into `access.acc_quota_counters` in every tenant DB `acc_<hex>` (owned by `crm_core_owner`, migrated by `crm_core_migrator`):
     - `company_id UUID NOT NULL` (active L2 `company_id` — retiring the unwriteable zero-UUID RLS sentinel; any account-wide counter uses an explicit scope column and dedicated `access.consume_account_quota_v1(...)`),
     - `metric_key VARCHAR(64) NOT NULL`,
     - `current_count BIGINT NOT NULL DEFAULT 0 CHECK (current_count >= 0)`,
     - `reconciled_at TIMESTAMPTZ NULL`,
     - `last_drift_delta BIGINT NOT NULL DEFAULT 0`,
     - `updated_at TIMESTAMPTZ NOT NULL DEFAULT now()`,
     - `PRIMARY KEY (company_id, metric_key)`.
   - All tenant `*_runtime`/`*_worker` roles (including `comms_social_runtime` for `CreateGroup` `soc.groups_max`) invoke the narrow `SECURITY DEFINER` routine **`access.consume_entity_quota_v1(p_company_id uuid, p_metric_key text, p_limit_minor bigint, p_delta bigint)`** (`SET search_path = pg_catalog, access, pg_temp`), preserving zero raw cross-schema table grants (`V6`) and keeping quota reservation atomic inside the writing cell's Tx1.
2. **Atomic Non-Blocking Increment Protocol (`LocalEntityCapGuard`):**
   - **Tx0:** Read `limit_minor` (`?string`, `NUMERIC(38,0)`) for `metric_key` from locally verified `EntitlementSnapshot` ([ADR-021](#adr-021-ed25519-signed-entitlementsnapshot-300s-redis-ttl--policy_epoch-pubsub--15m-max-stale-fallback--503-fail-closed-403-feature--402-quota)). If unlimited (**`null`**, retiring `"-1"`, `L2-28`), bypass counter lock.
   - **Tx1:**
     1. Acquire non-blocking `pg_try_advisory_xact_lock(hashtextextended('quota:' || company_id || ':' || metric_key, 0))` inside `access.consume_entity_quota_v1(...)`. If already held by a concurrent bulk mutation, fail fast with **`HTTP 409 command_in_progress`** (zero lock queue buildup under `lock_timeout = 1s`, zero locks on domain tables like `crm.crm_deals`).
     2. Atomically ensure & lock the counter row in a single PG 19 statement:
        ```sql
        INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count)
        VALUES ($1, $2, 0)
        ON CONFLICT (company_id, metric_key) DO SELECT FOR UPDATE;
        ```
     3. Validate `current_count + $delta <= $limit` (rollback + uniform **`402 quota_exceeded`** on breach, `L2-40`), then update with PG 19 **`UPDATE ... SET current_count = current_count + $delta, updated_at = now() RETURNING OLD.current_count, NEW.current_count`**.
   - Archive/delete decrements execute `GREATEST(0, current_count - $delta)` inside the same mutation transaction.
3. **Index-Only Drift Reconciler:** Scheduled `crm_core_worker` job runs every 6h / nightly using index-only scans per `metric_key`, updating `last_drift_delta = actual - current_count`, `current_count = actual`, `reconciled_at = now()`, and raising alerts whenever `|last_drift_delta| > 0`.

#### Real-Code Verification / Constraints
- Relies on verified PostgreSQL 19 native SQL syntax: `INSERT ... ON CONFLICT DO SELECT FOR UPDATE` and `UPDATE ... RETURNING OLD.*, NEW.*` (eliminating multi-statement upsert races and extra `SELECT` roundtrips).
- Enforces platform invariant `pg_try_advisory_xact_lock → 409 command_in_progress` and respects `crm_core_runtime` `lock_timeout = 1s`.
- CI Gate 5 runs `2×10,000` parallel Class C imports against `crm.deals.max = 5000` and asserts committed count `<= 5000` with zero overcommits or deadlocks.

#### Rejected Alternatives
- **Live `SELECT COUNT(*)` Inside Every `POST`:** Non-serializable under `READ COMMITTED` (allows arbitrary concurrent cap bypass) and imposes O(N) scan cost per insert.
- **Blocking `pg_advisory_xact_lock` Without `try`:** Queues PHP-FPM workers behind bulk imports until `lock_timeout` / Nginx 504 instead of clean `409 command_in_progress` backpressure.
- **Dual Counter Tables (`access.acc_quota_counters` + `org.org_entity_quota_counters`):** Splits schema ownership, duplicates RLS policies, and doubles reconciler complexity.
- **Redis-Only Counters:** Loses transactional atomicity with PostgreSQL rollbacks and drifts on Redis failover.

#### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`AccessControl`, `Crm`, `OrgStructure`, `Tasks`), `apps/control-plane` (`Entitlements`).
- **Phases / Tasks:** [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.3`, `P3.4`, `P3.7`), [Phase 04](../phases/phase-04-crm-core-tasks-dynamic-processes/PHASE.md) (`P4.1`, `P4.3`, `P4.5`).
