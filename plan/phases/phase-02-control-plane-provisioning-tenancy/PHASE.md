# Phase 02: Control Plane, Provisioning Trigger & 2-Level Tenancy (`P2.1..P2.8`)

> **Status:** `FINALIZED — Ready for Swarm Execution` | **Stack:** PHP `^8.6`, Laravel `^13.44` (`dont-discover: ["*"]`), PG 19 (`ext` schema, native `uuidv7()`), Redis 7 (`AOF everysec`, `noeviction`), Packman `0.1.2` (`auto_load_migrations = false`, `S21`), Zero-AGPL S3.

## 1. Phase Metadata

| Field | Value |
|---|---|
| **Phase ID** | `Phase 02` (`P2`, Milestone **M1 Core Backend MVP**) |
| **Objective** | Deliver Control Plane (`apps/control-plane`: `Provisioning`, `GlobalIdentity`) and 2-level tenancy + organization core (`apps/crm-core`: `OrgStructure`): 8 real `tenant_pg_*` + 7 `cp_*` + 7 `identity.cp_*` tables, external `S3RecoveryAnchor`/`S3ArchiveStore` (`#29`), Global Identity `Н1–Н4` (`D40` zero `/register`, 45s Ed25519 assertions, `<=60s` dual-contour revocation `#38`), Golden Template `template_flexcrm_vN` (`WAL_LOG`, `REVOKE CONNECT`, 28 fixed PG 19 cluster roles, `FleetMigrationRunner`), crash-safe 12-state `ProvisionAccountCommand` saga (`#31`/`#32`), `SafeTenantRuntime` L1 + L2 `ExtensionRef` + 1-RTT 6-GUC CTE, `org` schema (`ltree`, N:M depts, `ENABLE+FORCE RLS`), `/api/v1/org/*` + `/api/v1/auth/*`, and `tools/bin/provision-sim` (4 presets under 4-factor `TestResourceGuard`). |
| **Concrete Entry Dependency** | [`P1.7`](../phase-01-chassis-and-ci-foundation/PHASE.md) (`tools/bin/gate`, 9 AST collectors, `TestResourceGuard`, 5 cells booted) |
| **Macro-Cells & Packages** | `apps/control-plane`, `apps/crm-core`, `packages/runtime`, `contracts/{control-plane,crm-core,api/v1}`, `tools/bin/provision-sim` |
| **Parallelism** | Strictly **`parallel = 1`** inside `flexcrm` monorepo |
| **Executors & Reviewers** | `P2.1` (`Hydrogen-High`) & `P2.2..P2.5` (`Hydrogen-XHigh`) → `codex -s read-only · gpt-6.2-astra` (`xhigh` on `P2.4, P2.5`; `high` on `P2.1..P2.3`); `P2.6..P2.8` (`Sol-High`) → `agy (:ro git archive) · gemini-4-neon` (`xhigh` on `P2.8`; `high` on `P2.6, P2.7`); `swissknifeman context-scout` (`gpt-6.1-terra`, fallback `hydrogen-low`); `MAX_REVIEW_ROUNDS = 1` + `retrospective-tune` |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=xhigh` or `agy (:ro git archive) · gemini-4-neon-xhigh` *(strictly author-excluded from executors `Hydrogen` & `Sol`)* |

---

## 2. Canonical Specs & Architectural Invariants

- **Specs:** [DDL 00 Conventions & RLS](../../specs/ddl/00-conventions-and-rls-templates.md) · [DDL 01 Control Plane](../../specs/ddl/01-control-plane.md) · [DDL 02 Org & Access](../../specs/ddl/02-org-and-access.md) · [Flow 01 Provisioning & Tenancy](../../specs/flows/01-provisioning-and-tenancy-scenarios.md) · [Contract 01 Control Plane](../../specs/contracts/01-control-plane-and-tenancy.md) · [Contract 02 Org/Access](../../specs/contracts/02-org-access-and-tariffs.md) · [Safety 01 Core Invariants](../../specs/safety/01-core-and-tenancy-invariants.md) · [Safety 04 CI & Runtime](../../specs/safety/04-anti-decay-ci-and-laravel-runtime.md)
- **ADRs & Examples:** [ADR-011..ADR-018](../../decisions/02-tenancy-provisioning-org.md) · [config/tenant.php](../../examples/config/tenant.php) · [Migration 000001](../../examples/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php) · [Migration 000002](../../examples/migrations/2026_01_01_000002_create_tenant_org_and_rls_helpers.php) · [provision-account.command.schema.json](../../examples/contracts/provision-account.command.schema.json)

### Non-Negotiable Phase 02 Invariants
1. **Two-Plane Multi-DB & 28 Cluster Roles (`ADR-011`, `ADR-012`, `S07`, `L2-03`):** `flexcrm_control` (`public` = 0 tables) + dedicated `acc_<hex>` (`public` = ONLY `public.tenant_binding` with `singleton boolean PK` + `varchar(128)` fields, pre-seeded in `template_flexcrm_vN` with **exact cardinality = 1 trusted template marker row** `owner_id = 'tenant-postgres'`, updated in-place on clone by `MarkerWriter`, verified by `V1`/`V3`). 25 cell roles (5 cells × `{owner,migrator,maintenance,runtime,worker}`) + 3 narrow `BYPASSRLS` utility roles (`org_tree_reader`, `flexcrm_archiver`, `flexcrm_replicator`) — **zero per-DB roles**.
2. **Golden Template Safety (`ADR-015`, `FM-25`):** Active `template_flexcrm_vN` uses `IS_TEMPLATE true` + `REVOKE CONNECT FROM PUBLIC; GRANT CONNECT TO flexcrm_provisioner, cp_migrator;` — **NEVER `ALLOW_CONNECTIONS = false`** (breaks live `TemplateIntegrityVerifier`). Clones execute `CREATE DATABASE ... STRATEGY WAL_LOG` via direct `:5432` PDO outside any TX.
3. **1-RTT 7-GUC CTE & Zero-`OR` InitPlan RLS (`ADR-014`, `S08`, `#30`, `#37`, `L2-08`):** `TenantSqlTransaction::run()` sets optional `SET TRANSACTION ISOLATION LEVEL` first (preventing SQLSTATE `25001`), then sets `search_path` (`pg_temp` last) + all **7 canonical `flexcrm.*` GUCs** (`account_id`, `company_id`, `company_mode`, `visible_company_ids` via `org.resolve_visible_companies()` owned by `org_tree_reader`, `actor_id`, `active_role_id`, **`active_role_slug`**). All L2 tables enforce `ENABLE + FORCE RLS` + zero-`OR` InitPlan; `system` policy strictly `TO *_maintenance, *_migrator`.
4. **Cross-Account Identity `Н1–Н4` & `D40` (`ADR-016`, `#34–#38`, `#40`):** `org_users.id === cp_identities.id` (`Н1`); 0 auto-merge by email/phone (`Н2`); 0 `UNIQUE` on `phone` (`Н3`); invites transport-only + 0 `/register` (`Н4`/`D40`); 3 strictly separated Redis 7 stores (`facilities.session = false`); 45s Ed25519 assertions; `<= 60s` dual-contour revocation (`#38`); 0 CP DB queries for `locale` (`#40`).
5. **Crash-Safe Provisioning (`ADR-017`, `ADR-018`, `#29`, `#31`, `#32`):** RFC 8785 JCS `signup_key` idempotency (`409 signup_key_conflict` on payload drift); 3-retry clean-room `DROP DATABASE WITH (FORCE)` compensation for unactivated DBs; stateless `S3RecoveryAnchor` + `S3ArchiveStore`; 4-factor exit-`99` `TestResourceGuard`.

---

## 3. Concrete Task DAG (`P2.1 .. P2.8`, `parallel = 1`)

```mermaid
flowchart LR
    P21["P2.1: CP Provisioning & Identity DDL + S3 Anchor"] --> P22["P2.2: GlobalIdentity H1-H4 & Revocation"]
    P21 --> P23["P2.3: Golden Template, 28 Roles & Fleet Runner"]
    P21 --> P25["P2.5: SafeTenantRuntime L1/L2 & 6-GUC CTE"]
    P23 --> P25
    P25 --> P26["P2.6: OrgStructure ltree, Depts & RLS"]
    P22 --> P24["P2.4: ProvisionAccountCommand 12-State Saga"]
    P23 --> P24
    P26 --> P24
    P22 --> P27["P2.7: Org REST API, H4 Invites & Account Switch"]
    P26 --> P27
    P24 --> P28["P2.8: provision-sim (4 Presets) & RLS E2E"]
    P27 --> P28
```

| Task ID | Task Card | Concrete Deps | Executor | Independent Reviewer | Core Deliverable |
|---|---|---|---|---|---|
| `P2.1` | [`P2.1-control-plane-provisioning-identity-ddl-and-anchor.md`](./P2.1-control-plane-provisioning-identity-ddl-and-anchor.md) | `P1.7` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | 8 `tenant_pg_*` + 7 `cp_*` (`provisioning`), 7 `cp_*` (`identity`), 4-factor `down()`, `S3RecoveryAnchor` & `S3ArchiveStore` (`#29`) |
| `P2.2` | [`P2.2-global-identity-h1-h4-central-idp-and-revocation.md`](./P2.2-global-identity-h1-h4-central-idp-and-revocation.md) | `P2.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | `Н1–Н4`, `D40` 0 `/register`, 3 Redis 7 stores (`facilities.session=false`), 45s Ed25519 assertions, `<=60s` revocation (`#38`) |
| `P2.3` | [`P2.3-golden-template-28-cluster-roles-and-fleet-runner.md`](./P2.3-golden-template-28-cluster-roles-and-fleet-runner.md) | `P2.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | `template_flexcrm_vN` (`WAL_LOG`, `REVOKE CONNECT`), 28 PG 19 roles, pre-seeded 1-row `public.tenant_binding`, canary `FleetMigrationRunner`, `schema_digest` |
| `P2.4` | [`P2.4-provision-account-command-saga-and-compensation.md`](./P2.4-provision-account-command-saga-and-compensation.md) | `P2.2`, `P2.3`, `P2.6` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` | `flex1.ru` webhook + Wire RPC, 12-state saga (`signup_key` JCS `#31`) on `P2.6`-migrated template, `DROP DATABASE WITH (FORCE)` compensation (`#32`), `ProvisionedAccountReceipt` |
| `P2.5` | [`P2.5-safe-tenant-runtime-l2-extensionref-and-6-guc-cte.md`](./P2.5-safe-tenant-runtime-l2-extensionref-and-6-guc-cte.md) | `P2.1`, `P2.3` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` | `laravel-pg-database` + `PR-T1` `database_search_path`, `PR-T2C` runtime signed-route/local-marker verifier (0 CP SQL), `ExtensionRef` `flexcrm:org_scope`, per-frame `Facility` + poison-on-restore, `ContextRequestBoundary::send()`, `QueueContextBoundary`, 1-RTT 7-GUC CTE (incl. `flexcrm.active_role_slug`) |
| `P2.6` | [`P2.6-org-structure-ltree-holding-depts-and-rls.md`](./P2.6-org-structure-ltree-holding-depts-and-rls.md) | `P2.5` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | `org` schema migrations (`org_users`, `org_companies` `ltree` non-unique INN/KPP/OGRN, `org_departments`, N:M `org_department_members`, `org_company_members`, `org_invitations`, fixed `org_settings` `WITH CHECK`, `org_entitlement_cache`, `mod_*`), zero-`OR` InitPlan `ENABLE+FORCE RLS` |
| `P2.7` | [`P2.7-org-rest-api-h4-invites-and-account-switcher.md`](./P2.7-org-rest-api-h4-invites-and-account-switcher.md) | `P2.2`, `P2.6` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | `/api/v1/org/*`, `/api/v1/auth/{me,accounts,switch-account,tokens}`, `SearchReadProjectorPort` + fail-closed `NullSearchReadProjector` (rebound to live `FieldPolicyEnforcer` in `P3.5`), `Н4` transport-only invites, local `locale` 0 CP queries (`#40`), OpenAPI 3.1 |
| `P2.8` | [`P2.8-provision-sim-cli-and-multidb-rls-e2e-suite.md`](./P2.8-provision-sim-cli-and-multidb-rls-e2e-suite.md) | `P2.4`, `P2.7` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-xhigh` | `tools/bin/provision-sim` (registry-generated 4-preset projection: `solo_basic`, `smb_pro`, `holding_construction_ent`, `cross_account_accountant`; `^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$`), `verify`, `teardown` (strict 4-factor conjunctive `TestResourceGuard` on `FLEXCRM_TEST_RUN_ID`/`FLEXCRM_TEST_ALLOWED_DB_HOSTS` + `--confirm-db`), direct PDO RLS negatives under `crm_core_runtime` + `EXPLAIN (ANALYZE, BUFFERS)` |

---

## 4. Executable Phase 02 Exit Gate

```bash
#!/usr/bin/env bash
set -euo pipefail
export APP_ENV=testing
export FLEXCRM_TEST_ALLOWED_DB_HOSTS="${FLEXCRM_TEST_ALLOWED_DB_HOSTS:-127.0.0.1,localhost}"
export FLEXCRM_TEST_RUN_ID="$(php -r 'echo bin2hex(random_bytes(4));')"

# 1. Verify PG 19 control plane & golden template catalogs with EXPLICIT db catalog --out=<file> -> db verify --catalog=<file> (L4-25!)
OUT_DIR="$(mktemp -d "/tmp/flexcrm-p2-gate-${FLEXCRM_TEST_RUN_ID}.XXXXXX")"
trap 'rm -rf "$OUT_DIR"' EXIT
for target in control template; do
  CAT_FILE="${OUT_DIR}/catalog-${target}.json"
  tools/bin/db catalog --target="$target" --out="$CAT_FILE"
  test -s "$CAT_FILE"
  if [ "$target" = "control" ]; then
    tools/bin/db verify --target=control --catalog="$CAT_FILE" --json | jq -e '.passed == true and .public_objects == 0 and .violations == 0' >/dev/null
  else
    tools/bin/db verify --target=template --catalog="$CAT_FILE" --json | jq -e '.passed == true and .public_tables == ["tenant_binding"] and .template_marker_rows == 1 and .violations == 0' >/dev/null
  fi
done

# 2. Verify preset projection matches provisioning registry (N02), run ALL 4 canonical presets under ^acc_<16hex>_sim_<8hex>$ (B05), verify & teardown
tools/bin/provision-sim presets --check --json | jq -e '.in_sync == true' >/dev/null
PRESETS="$(jq -r '.presets[]' tools/provision-sim/presets/manifest.json)"
jq -e '(.presets | sort) == ["cross_account_accountant","holding_construction_ent","smb_pro","solo_basic"]' tools/provision-sim/presets/manifest.json >/dev/null
for preset in $PRESETS; do
  OUT_JSON="$(tools/bin/provision-sim run "$preset" --json)"
  echo "$OUT_JSON" | jq -e '.ok == true and (.account_ids | length >= 1)' >/dev/null
  for ACC_ID in $(echo "$OUT_JSON" | jq -r '.account_ids[]'); do
    DB_NAME="$(echo "$OUT_JSON" | jq -er --arg id "$ACC_ID" '.accounts[] | select(.account_id == $id) | .db_name')"
    printf '%s' "$DB_NAME" | grep -Eq "^acc_[0-9a-f]{16}_sim_${FLEXCRM_TEST_RUN_ID}$"
    tools/bin/provision-sim verify "$ACC_ID" --json \
      | jq -e '.ok == true and .public_extra_objects == 0 and .rls_leaks == 0 and .binding_verified == true and .cp_hotpath_queries == 0' >/dev/null
    tools/bin/provision-sim teardown "$ACC_ID" --confirm-db="$DB_NAME" --json | jq -e '.dropped == true' >/dev/null
  done
done

# 3. Full Phase 02 integration, RLS negative, H1-H4 identity, and saga compensation suite (0 skipped)
tools/bin/suite --cells=control-plane,crm-core --scenarios=provisioning,rls,identity,runtime-poison --json \
  | jq -e '.passed == true and .skipped == 0 and .assertions > 0' >/dev/null

# 4. Anti-decay CI gate (W1..W12, S21, Deptrac 0-baseline, ShipMonk, PHPStan + 9 collectors, immutable N-1 oasdiff)
tools/bin/gate --mode=full
```

### Definition of Done (DoD)
- All 8 cards [`P2.1`](./P2.1-control-plane-provisioning-identity-ddl-and-anchor.md)..[`P2.8`](./P2.8-provision-sim-cli-and-multidb-rls-e2e-suite.md) pass independent `:ro` review (`executor != reviewer`), have `skipped === 0`, and merge `--ff-only`.
- Exit gate above is 100% green: 4 presets created/verified/torn down cleanly, 0 cross-account/cross-company leaks under `crm_core_runtime` and table owner (`FORCE RLS`), 0 `/register` routes, 0 CP queries for `locale` (`#40`), 0 vendor migration leaks (`S21`).
