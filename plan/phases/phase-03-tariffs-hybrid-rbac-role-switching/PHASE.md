# Phase 03: Central Tariff Kernel & Hybrid Access / Role-Switching (`P3.1..P3.7`)

> **Status:** `FINALIZED — Ready for Swarm Execution` | **Stack:** PHP `^8.6`, Laravel `^13.44` (`dont-discover: ["*"]`), PG 19 (`ENABLE+FORCE RLS`, `ON CONFLICT DO SELECT FOR UPDATE`), Redis 7 (`noeviction`), Packman `0.1.2` (`auto_load_migrations = false`, `S21`), `axiomasoft/tariffler 0.1.0` (37 `trf_*`), `axiomasoft/azguard` (`AzGuard\*`).

## 1. Phase Metadata

| Field | Value |
|---|---|
| **Phase ID** | `Phase 03` (`P3`, Milestone **M1 Core Backend MVP** — unblocks Phases 04, 05, 06, 08) |
| **Objective** | Build FlexCRM's end-to-end 6-stage fail-closed authorization and entitlement pipeline: central `Tariffler` kernel in `apps/control-plane/Entitlements` (**37 real `trf_*` tables** + 6 host tables, orthogonal slots `plan`/`app:*`/`addon:*`/`trf_overrides`, Ed25519 RFC 8785 JCS `EntitlementSnapshot` with `300s` Redis TTL + `policy_epoch` Pub/Sub + `15m` max-stale → `503`, Quota Classes A–D incl. unified tenant `access.acc_quota_counters` & 14-day zero-deletion `grace_over_quota` downgrade) + hybrid `AzGuard\*` RBAC/ABAC in `apps/crm-core/AccessControl` (7 `azg_*` + 8 `acc_*` tables, **9 immutable clone-to-customize system roles**, strict Tx0/Tx1 split via `access.acc_epoch_fence` `FOR SHARE` with **0 second DB connection**, ANSI/INCITS 359 DSD `|active_roles| = 1` with `PR-A1` `CacheKeySaltProvider`, 4-contour anti-oracle `FieldPolicyEnforcer`, `ActiveRoleSwitched` fan-out, and `<= 150ms` Wire `/internal/v1/access/{evaluate,check_batch}`). |
| **Concrete Entry Dependencies** | [`P2.8`](../phase-02-control-plane-provisioning-tenancy/P2.8-provision-sim-cli-and-multidb-rls-e2e-suite.md) (and [`P2.6`](../phase-02-control-plane-provisioning-tenancy/P2.6-org-structure-ltree-holding-depts-and-rls.md) for `P3.4`) |
| **Macro-Cells & Packages** | `apps/control-plane` (`Entitlements`, `Provisioning`), `apps/crm-core` (`AccessControl`, `OrgStructure`), `packages/kernel` (`TariffGatePort`), `contracts/{control-plane,crm-core,api/v1}`, `architecture/manifests/tariff-catalog.json`, `tools/bin/provision-sim` |
| **Parallelism** | Strictly **`parallel = 1`** inside `flexcrm` monorepo |
| **Executors & Reviewers** | `P3.1, P3.3, P3.4` (`Hydrogen-High`) & `P3.2, P3.5, P3.7` (`Hydrogen-XHigh`) → `codex -s read-only · gpt-6.2-astra` (`xhigh` on `P3.5, P3.7`; `high` on `P3.1..P3.4`); `P3.6` (`Sol-High`) → `agy (:ro git archive) · gemini-4-neon-high`; `swissknifeman context-scout` (`gpt-6.1-terra`, fallback `hydrogen-low`); `MAX_REVIEW_ROUNDS = 1` + `retrospective-tune` |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=xhigh` or `agy (:ro git archive) · gemini-4-neon-xhigh` *(strictly author-excluded from executors `Hydrogen` & `Sol`)* |

---

## 2. Canonical Specs & Architectural Invariants

- **Specs:** [DDL 01 Control Plane](../../specs/ddl/01-control-plane.md) (§3 `entitlements`) · [DDL 02 Org & Access](../../specs/ddl/02-org-and-access.md) (§3 `access`) · [Flow 02 Auth, Role Switch & Tariffs](../../specs/flows/02-auth-role-switch-and-tariff-changes.md) · [Access 01 Tariffs & Quotas](../../specs/access/01-tariff-catalog-and-quotas.md) · [Access 02 RBAC/ABAC & Role Switch](../../specs/access/02-rbac-abac-and-role-switching.md) · [Contract 02 Org/Access/Tariffs](../../specs/contracts/02-org-access-and-tariffs.md) · [Safety 01](../../specs/safety/01-core-and-tenancy-invariants.md)
- **ADRs & Examples:** [ADR-019..ADR-026](../../decisions/03-access-roles-tariffs.md) · [config/tariffler.php](../../examples/config/tariffler.php) · [config/azguard.php](../../examples/config/azguard.php) · [Migration 000003](../../examples/migrations/2026_01_01_000003_create_tenant_access_dynamic_roles_and_quotas.php) · [entitlement-snapshot.schema.json](../../examples/contracts/entitlement-snapshot.schema.json)

### Non-Negotiable Phase 03 Invariants
1. **Authenticated Tx0 Read, Joint Authority Write Root via `TransactionContextInitializer` & Tx1 Fence (`ADR-019`, `FM-06`, `L2-04`, `L2-05`, `R2-03`):**
   - **Tx0 Authority Read (`L2-04`, `R2-03`):** `AzGuard::authorize()` and `Visibility::visibleTo()` are invoked directly from outer `DB::transactionLevel() === 0` (**ZERO host-opened unrecognized read TX before calling AzGuard!**; `authority_transaction` stays armed). Inside AzGuard's own `BEGIN READ ONLY` `StorageReadSession`, `P0.3`'s **`AzGuard\Contracts\Storage\TransactionContextInitializer`** SPI (`storages.default.transaction_initializer`) initializes all **7 verified `flexcrm.*` GUCs** (`account_id`, `company_id`, `company_mode`, `visible_company_ids`, `actor_id`, `active_role_id`, `active_role_slug`) so forced RLS on `azg_*`/`acc_*` sees authorized rows cleanly on a fresh pooled connection.
   - **Tx1 Fence:** Ordinary domain writes run ONE indexed `SELECT ... FROM access.acc_epoch_fence FOR SHARE` (or `access.verify_epoch_fence_v1(...)` in non-`crm-core` cells) on the **same single DB connection** (**banning a 2nd read-only AzGuard DB connection**).
   - **Authority Writes (`L2-05`, `R2-03`):** Commands mutating `azg_*` / `acc_*` enter `AzGuard`'s joint host/authority root from `DB::transactionLevel() === 0`; `P0.3`'s `TransactionContextInitializer` initializes all **7 GUCs** inside AzGuard's own write root (`Storage/Internal/Storage.php:302` **BEFORE `lockPanel($panel)`**) and commits host mutation + `acc_epoch_fence` bump + outbox insert atomically in that single root.
2. **Tariff Strictly Above `SuperAdmin` (`ADR-020`, `ADR-022`):** `TariffEntitlementRestriction` returns `exemptsSuperAdmin(): false` and denies with **1-arg `snake_case`** `RestrictionResult::deny('tariff_feature_disabled')` (0 dots) → HTTP `403 tariff_feature_disabled`. Quota violations → **`402 quota_exceeded`**; burst rates → `429 rate_limit_exceeded`.
3. **Ed25519 `EntitlementSnapshot` & Zero Hot-Path CP Queries (`ADR-021`):** RFC 8785 JCS payload with decimal string `limit_minor` (`null` for unlimited — retiring `"-1"` sentinel, 0 floats), Redis `TTL = 300s` + instant `policy_epoch` Pub/Sub + L3 `org.org_entitlement_cache` anti-rollback fallback (`max_stale = 15m`; `> 15m` → fail-closed **`503 entitlement_snapshot_stale`**; bad sig → `403 entitlement_unverifiable`).
4. **Verified Real `AzGuard\*` SPIs & DSD (`ADR-022`, `ADR-023`, `L4-32`):** Namespace `AzGuard\*`; `DatabaseDynamicRoleSource` implements `P0.3`'s `DynamicRoleSource` (`ProvidesGrants` + `FiltersQueries`), whereas `GrantCondition`, `Restriction`, and `Policy` compile SQL query filtering strictly via **`FiltersAccessQueries::predicate()`** (NEVER `FiltersQueries::contextsCovering()` on conditions/restrictions/policies!); `|active_roles(session)| === 1` (`ActiveRoleGrantCondition` + `PR-A1` `CacheKeySaltProvider` + `PR-A2` dynamic connection resolver + `PR-A3` `= ANY($1::uuid[])`); multi-tab `X-FlexCrm-Active-Role` mismatch → `409 active_role_mismatch`; revoked active role → `403 role_inactive` (0 silent fallback).
5. **4-Contour FLS Anti-Oracle, Live Search Binding & Unified Class C Counters (`ADR-024`, `ADR-025`, `ADR-026`, `L4-11`):** `FieldPolicyEnforcer` binds to `P2.7`'s `SearchReadProjectorPort`, guards writes (`403`), allowlist-projects reads (bans `Model::toArray()`), rejects hidden AND masked fields identically (`400 invalid_query_field`) in `?filter`/`?sort`/`?agg`, and pairs with split `LEAKPROOF` search columns. Class C limits serialize locally on `access.acc_quota_counters` via PG 19 `ON CONFLICT DO SELECT FOR UPDATE` (`useReadPdo: false`) + `pg_try_advisory_xact_lock`. Downgrade enforces 14-day zero-deletion `grace_over_quota` (`storage.active_bytes` split from `storage.legal_hold_bytes`).

---

## 3. Concrete Task DAG (`P3.1 .. P3.7`, `parallel = 1`)

```mermaid
flowchart LR
    P31["P3.1: Tariffler 37 Tables, Slots & SPIs"] --> P32["P3.2: Ed25519 Snapshot, Epoch Sync & Middleware"]
    P32 --> P33["P3.3: Quotas Classes B/C/D & 14d Grace"]
    P32 --> P34["P3.4: Access Schema, 7 azg_* & 9 System Roles"]
    P34 --> P35["P3.5: Hybrid AzGuard Pipeline, DSD & 4-Contour FLS"]
    P35 --> P36["P3.6: Access REST API, Switch-Role Fan-Out & Wire"]
    P33 --> P37["P3.7: 6-Stage Security Matrix & provision-sim Upgrade"]
    P36 --> P37
```

| Task ID | Task Card | Concrete Deps | Executor | Independent Reviewer | Core Deliverable |
|---|---|---|---|---|---|
| `P3.1` | [`P3.1-entitlements-tariffler-37-tables-slots-and-spis.md`](./P3.1-entitlements-tariffler-37-tables-slots-and-spis.md) | `P2.8` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | Host migrations for **37** `trf_*` + 6 host tables (`cp_vertical_catalog`, `cp_entitlement_snapshots`, `trf_grant_freezes`, etc.), `Solo`/`SMB Pro`/`Enterprise`, slots `plan`/`app:*`/`addon:*`, `S21` 0 vendor paths |
| `P3.2` | [`P3.2-ed25519-entitlement-snapshot-epoch-sync-and-middleware.md`](./P3.2-ed25519-entitlement-snapshot-epoch-sync-and-middleware.md) | `P3.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | Ed25519 RFC 8785 JCS snapshot (string `limit_minor`), `300s` Redis TTL + `policy_epoch` Pub/Sub + `15m` max-stale → `503`, `EnsureFeatureLicensed` `403`, wire into `ProvisionAccountCommand` |
| `P3.3` | [`P3.3-quota-enforcement-classes-b-c-d-and-overquota-grace.md`](./P3.3-quota-enforcement-classes-b-c-d-and-overquota-grace.md) | `P3.2` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | Class B `SeatOccupancy` 3-phase custody, Class C `access.acc_quota_counters` PG 19 `ON CONFLICT DO SELECT FOR UPDATE`, Class D `StorageGauge` (`active_bytes` vs `legal_hold_bytes`), 14d zero-deletion `grace_over_quota` |
| `P3.4` | [`P3.4-access-schema-azguard-dynamic-roles-and-system-catalog.md`](./P3.4-access-schema-azguard-dynamic-roles-and-system-catalog.md) | `P2.6`, `P3.2` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | `access` schema (7 `azg_*` + 8 `acc_*` incl. `acc_epoch_fence` & `acc_quota_counters`), **9 immutable clone-to-customize system roles**, 5 triggers (incl. deferred last-owner), `ENABLE+FORCE RLS` |
| `P3.5` | [`P3.5-hybrid-azguard-pipeline-active-role-dsd-and-fls.md`](./P3.5-hybrid-azguard-pipeline-active-role-dsd-and-fls.md) | `P3.4` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` | Real `AzGuard\*` SPIs (`DatabaseDynamicRoleSource`, `ActiveRoleGrantCondition` on `FiltersAccessQueries::predicate()`, `TariffEntitlementRestriction(exemptsSuperAdmin: false)`), `PR-A1`/`A2`/`A3`, Tx0 + Tx1 `acc_epoch_fence FOR SHARE`, 4-contour FLS + `LEAKPROOF` search |
| `P3.6` | [`P3.6-access-rest-api-switch-role-fanout-and-explain.md`](./P3.6-access-rest-api-switch-role-fanout-and-explain.md) | `P3.5` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | `/api/v1/access/*`, `POST /api/v1/auth/switch-role` DSD (`409 active_role_mismatch`, `403 role_inactive`), `ActiveRoleSwitched` Outbox, anti-escalation guard, Wire `/internal/v1/access/{evaluate,check_batch}` `<=150ms` |
| `P3.7` | [`P3.7-six-stage-security-matrix-and-provision-sim-upgrade.md`](./P3.7-six-stage-security-matrix-and-provision-sim-upgrade.md) | `P3.3`, `P3.6` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` | `SuperAdmin` tariff/override block, `Admin ↔ Accountant` switch isolation (API/`visibleTo()`/cache/FLS), 20-conn quota race, 0 `authority_transaction`, 0 CP hot-path queries, upgraded `provision-sim verify` |

---

## 4. Executable Phase 03 Exit Gate

```bash
#!/usr/bin/env bash
set -euo pipefail
export APP_ENV=testing
export FLEXCRM_TEST_ALLOWED_DB_HOSTS="${FLEXCRM_TEST_ALLOWED_DB_HOSTS:-127.0.0.1,localhost}"
export FLEXCRM_TEST_RUN_ID="$(php -r 'echo bin2hex(random_bytes(4));')"

# 1. Verify S21 (0 vendor migration leaks across axiomasoft/knowkit/agentools/.private) across control-plane and crm-core
for cell in control-plane crm-core; do
  tools/bin/s21-check --cell="$cell" --json | jq -e '.vendor_migration_paths == 0' >/dev/null
done

# 2. Verify registry-generated preset projection (N02), run ALL 4 canonical presets under ^acc_<16hex>_sim_<8hex>$ (B05) with real Tariffler snapshots, 9 system roles & active role switching
tools/bin/provision-sim presets --check --json | jq -e '.in_sync == true' >/dev/null
jq -e '(.presets | sort) == ["cross_account_accountant","holding_construction_ent","smb_pro","solo_basic"]' tools/provision-sim/presets/manifest.json >/dev/null
for preset in $(jq -r '.presets[]' tools/provision-sim/presets/manifest.json); do
  OUT_JSON="$(tools/bin/provision-sim run "$preset" --json)"
  echo "$OUT_JSON" | jq -e '.ok == true and (.account_ids | length >= 1)' >/dev/null
  for ACC_ID in $(echo "$OUT_JSON" | jq -r '.account_ids[]'); do
    DB_NAME="$(echo "$OUT_JSON" | jq -er --arg id "$ACC_ID" '.accounts[] | select(.account_id == $id) | .db_name')"
    printf '%s' "$DB_NAME" | grep -Eq "^acc_[0-9a-f]{16}_sim_${FLEXCRM_TEST_RUN_ID}$"
    tools/bin/provision-sim verify "$ACC_ID" --json \
      | jq -e '.ok == true and .tariff_gates_verified == true and .role_switch_verified == true and .fls_anti_oracle_verified == true and .rls_leaks == 0 and .cp_hotpath_queries == 0' >/dev/null
    tools/bin/provision-sim teardown "$ACC_ID" --confirm-db="$DB_NAME" --json | jq -e '.dropped == true' >/dev/null
  done
done

# 3. Full Phase 03 security, 20-conn quota race, DSD role-switch & FLS suite (0 skipped)
tools/bin/suite --cells=control-plane,crm-core --scenarios=tariffs,quotas,rbac,role-switching,fls-anti-oracle --json \
  | jq -e '.passed == true and .skipped == 0 and .assertions > 0 and .authority_transaction_errors == 0' >/dev/null

# 4. Full anti-decay CI gate (W1..W12, V1..V8, Deptrac, ShipMonk, PHPStan + 9 collectors, oasdiff)
tools/bin/gate --mode=full
```

### Definition of Done (DoD)
- All 7 cards [`P3.1`](./P3.1-entitlements-tariffler-37-tables-slots-and-spis.md)..[`P3.7`](./P3.7-six-stage-security-matrix-and-provision-sim-upgrade.md) pass independent `:ro` review (`executor != reviewer`), have `skipped === 0`, and merge `--ff-only`.
- Exit gate above passes 100%: `SuperAdmin` blocked by tariff/override (`403`), `Admin ↔ Accountant` zero leakage across API/`visibleTo()`/cache/FLS, 20-conn quota race 0 overcommit/0 deadlocks, 0 `authority_transaction`, 0 CP hot-path queries, and `tools/bin/gate --mode=full` green.
