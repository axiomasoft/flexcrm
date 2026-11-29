# Architectural Decision Records: Tenancy, Provisioning, RLS & Global Identity (`ADR-011` – `ADR-018`)

> **Scope:** Two-plane DB-per-account isolation, 500-DB/cell density cap, `search_path`/`ext`/`public.tenant_binding` (`PR-T1`), staged PG 19 connection pooling (`PR-T2B`/`PR-T2C`), unified 6-GUC `TenantSqlTransaction` + zero-`OR` InitPlan RLS, Golden Template + canary fleet migrations, cross-account Global Identity (`Н1–Н4`), four-way `recovery_generation` fencing (`#29`), and crash-safe `ProvisionAccountCommand` saga + `provision-sim` (`#32`).
> **Related Docs:** [Data & Tenancy Topology](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [Provisioning, Tenancy & Org Domain](../domains/01-provisioning-tenancy-and-org.md) · [Chassis & CoreX ADRs (`ADR-001`–`ADR-010`)](./01-chassis-packages-corex.md) · [Access, Tariffs & Roles](../03-ACCESS-TARIFFS-AND-ROLES.md)

---

## Index

| ID | Title | Status |
|---|---|---|
| [ADR-011](#adr-011-two-plane-db-per-account-tenancy-500-dbcell-cap--corex-tenancy-ban) | Two-Plane DB-per-Account Tenancy (`flexcrm_control` + `acc_<hex>`), 500-DB/Cell Cap & `corex-tenancy` Ban | Accepted |
| [ADR-012](#adr-012-multi-schema-search_path-pr-t1-dedicated-ext-schema--strict-publictenant_binding-v1) | Multi-Schema `search_path` (`PR-T1`), Dedicated `ext` Schema & Strict `public.tenant_binding` (`V1`) | Accepted |
| [ADR-013](#adr-013-staged-connection-pooling-stage-0---1---2a2b--pr-t2bpr-t2c-hostport-decoupling) | Staged Connection Pooling (`Stage 0 -> 1 -> 2A/2B`) & `PR-T2B`/`PR-T2C` Host/Port Decoupling | Accepted |
| [ADR-014](#adr-014-unified-6-guc-tenantsqltransaction-cte--zero-or-initplan-enableforce-rls-via-orgresolve_visible_companies) | Unified 6-GUC `TenantSqlTransaction` CTE & Zero-`OR` InitPlan `ENABLE+FORCE RLS` | Accepted |
| [ADR-015](#adr-015-golden-template-db-wal_log-revoke-connect--expandbackfillcontract-canary-fleet-migrations--schema_digest) | Golden Template DB (`WAL_LOG`, `REVOKE CONNECT`), Canary Fleet Migrations & `schema_digest` | Accepted |
| [ADR-016](#adr-016-cross-account-global-identity-н1н4-central-idp-45s-ed25519-assertions--60s-dual-contour-revocation) | Cross-Account Global Identity (`Н1–Н4`), Central IdP, 45s Ed25519 Assertions & `<=60s` Revocation | Accepted |
| [ADR-017](#adr-017-four-way-recovery_generation-fencing--external-recoveryanchor--s3-archivestore-29) | Four-Way `recovery_generation` Fencing & External `RecoveryAnchor` / S3 `ArchiveStore` (`#29`) | Accepted |
| [ADR-018](#adr-018-crash-safe-provisionaccountcommand-saga-32--toolsbinprovision-sim-scenario-matrix) | Crash-Safe `ProvisionAccountCommand` Saga (`#32`) & `tools/bin/provision-sim` Scenario Matrix | Accepted |

---

## ADR-011: Two-Plane DB-per-Account Tenancy, 500-DB/Cell Cap & `corex-tenancy` Ban

### Status
Accepted

### Context
FlexCRM requires contractual Level-1 physical isolation per SaaS customer account (per-account PITR, offboarding `pg_dump` export, zero cross-account catcache/data contamination) alongside Level-2 holding hierarchies (Holding → Legal Entity → Branch) inside each account. Conversely, packing 2,000–5,000 databases onto a single PostgreSQL node causes non-linear kernel and catalog degradation: `2.26M–5.65M` files in `base/` (dentry cache exhaustion, checkpoint `fsync` storms), `pgstat` dshash bloat (`2.34–5.86 GB`), autovacuum launcher waking every `12–30 ms`, and a `100%` blast radius.

### Decision
1. **Two-Plane Database Topology (Zero Control-Plane Queries on Tenant Hot Paths):**
   - **Plane 1 (`flexcrm_control`):** Hosted exclusively by `apps/control-plane` across **6 schemas** (`provisioning`, `identity`, `entitlements`, `billing`, `ai_metering`, `integration`) with **0 tables in `public`**.
   - **Plane 2 (`acc_<hex>`):** Dedicated PostgreSQL 19 database per SaaS account (cloned from `template_flexcrm_vN`), holding `public` (**strictly `public.tenant_binding`**), `ext` (extensions only, 0 tables), and **16 application/vertical/integration schemas** (`org`, `access`, `crm`, `tasks`, `office_ops`, `commerce`, `files`, `comms`, `social`, `audit`, `ai`, `ai_agt`, `ai_knk`, `ai_pxm`, `vert_construction`, `integration`; extensible per vertical `vert_<slug>`).
   - **Data-Plane Autonomy (Slack Cells / Shopify Pods):** Tenant HTTP requests execute **zero SQL queries against `flexcrm_control`**; routing, revocation epochs, and Ed25519-signed `EntitlementSnapshot` payloads resolve from local Redis 7 (`redis-central` / `redis-tenant`) with local DB fallback (`org.org_entitlement_cache`).
2. **Hard 500-DB / PG 19 Cell Density Cap & Deterministic Sizing:**
   - Cap each PG 19 primary cell (`tenant_pg_clusters`) at **500 `acc_<hex>` databases** on `32 vCPU / 128 GB RAM / NVMe` (`shared_buffers = 32 GB`, `effective_cache_size = 90 GB`, `max_connections = 500`, `work_mem = 19 MB`, `autovacuum_worker_slots = 24`, `autovacuum_max_workers = 16`, `autovacuum_naptime = 60s` → `120 ms` interval, `max_locks_per_transaction = 256` raised on standbys before primary, `io_method = 'io_uring'`, `wal_compression = 'zstd'`, `~575k` `base/` files, `~600 MB` `pgstat` dshash).
   - Trigger automatic provisioning of a new cell at **`>= 420` DBs (`84%` capacity)** OR **`>= 500k` files in `base/`**. Scale horizontally: **4 cells @ 2,000 DBs**, **10 cells @ 5,000 DBs**.
   - Backup strictly 1 `pgBackRest >= 2.59.0` stanza per cell (`repo1-type=s3`, `repo1-cipher-type=aes-256-cbc`, `repo1-bundle=y`, `repo1-block=y`, `compress-type=zst`, `archive-async=y`, `process-max=8`).
3. **Hard Ban on `axiomasoft/corex-tenancy`:**
   - Use `axiomasoft/tenant`, `axiomasoft/tenant-laravel`, and `axiomasoft/tenant-postgres` (`runtime_profile = 'laravel-pg-database'`). `axiomasoft/corex-tenancy` is permanently banned.

### Real-Code Verification / Constraints
- Verified real PSR-4 namespaces in `~/projects/packages/tenant`: `Tenant\*` (`packages/core`), `Tenant\Laravel\*` (`packages/laravel`), `Tenant\Postgres\*` + `Tenant\Exceptions\*` (`packages/postgres`) — NOT `Axiomasoft\Tenant\*`.
- Verified `~/projects/packages/tenant` currently pins `"php": ">=8.4 <8.6"` across all 4 `composer.json` manifests; unblocked in **`PR-T0`** (`P0.2`) to `">=8.4 <8.7"`.
- Verified real `tenant-postgres` migrations (`2026_10_29_000001..000007`) install **8 tables** (`tenant_pg_clusters`, `tenant_pg_templates`, `tenant_pg_resources`, `tenant_pg_operations`, `tenant_pg_provision_attempts`, `tenant_pg_control`, `tenant_pg_lifecycle_operations`, `tenant_pg_lifecycle_outbox`) via `tenant_pg_catalog` (`search_path = provisioning`).
- Control-plane migration order MUST run `identity` → `provisioning` (+ 8 `tenant_pg_*` tables) → deferred cross-schema FKs (`identity.cp_identity_accounts.account_id -> provisioning.cp_accounts.id`).

### Rejected Alternatives
- *Shared single-DB multi-tenancy (Linear/Salesforce model):* Fails contractual L1 physical isolation, per-account PITR, and clean offboarding dumps.
- *Schema-per-workspace in one PG DB (Twenty anti-pattern):* Catcache/relcache RSS exhaustion and `LWLock` storms at 1,000–3,000 schemas.
- *Packing 2,000–5,000 DBs onto 1 PG node:* 2.26M–5.65M files, multi-GB `pgstat` dshash, 12ms autovacuum thrashing, 100% blast radius.
- *`axiomasoft/corex-tenancy`:* Duplicates 19 `root_*` tables and hardcodes a rigid `company|branch|partner` enum.

### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`Provisioning`, `GlobalIdentity`), `apps/crm-core` (`OrgStructure`), all Plane 2 cells (`office-files`, `comms-social`, `ai-gateway`).
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.2`), [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.1`–`P2.8`).

---

## ADR-012: Multi-Schema `search_path` (`PR-T1`), Dedicated `ext` Schema & Strict `public.tenant_binding` (`V1`)

### Status
Accepted

### Context
Each `acc_<hex>` database hosts 16 application/vertical/integration schemas plus PG extensions (`ltree`, `btree_gist`, `pg_trgm`, `vector`). Real-code inspection of `axiomasoft/tenant-laravel` revealed that `TenantFacilitiesRegistrar.php:85,108` explicitly rejects `search_path` in database config and hardcodes `(new PostgresConnector)->connect([...$config, 'search_path' => 'public'])`, while `TenantFacilitiesOptions.php:33-36` and `config.schema.json:26-29` strictly require `facilities.database` to be a `boolean` (`TenantOptions.php:38` calls `rejectUnknownKeys()`). Meanwhile, placing extensions or application tables in `public` violates `V1` and invites `pg_temp` object-shadowing attacks if `pg_temp` is not pinned last.

### Decision
1. **Upstream `PR-T1` — Top-Level `database_search_path` (Preserving `facilities.database: bool`):**
   - Add an optional, backward-compatible top-level key `database_search_path` in `TenantOptions` + `config.schema.json` (keeping `facilities.database: bool` intact to honor `#[Api(since: '1.0')]`).
   - Validate via immutable `SchemaSearchPath`: every schema name must match `/^[a-z_][a-z0-9_]{0,62}$/`, reject `pg_*` and `information_schema`, escape identifiers via `Pdo\Pgsql::escapeIdentifier()`, omit explicit `pg_catalog` (so PostgreSQL searches `pg_catalog` implicitly first), and force **`pg_temp` strictly last** (preventing `CREATE TEMP TABLE` shadowing of `org.org_departments` — tested by `T07`).
   - Apply `database_search_path` inside `TenantFacilitiesRegistrar.php:108`'s `tenant-guarded-pgsql` connector **AND** re-apply per transaction via `pg_catalog.set_config('search_path', $1, true)` inside `TenantSqlTransaction` (mandatory for PgBouncer transaction pooling!).
   - `DatabaseFacility.php:27` and `ResourceDescriptor` continue stripping `search_path`/`schema` from dynamic tenant route payloads (zero route-injected schema switching).
2. **Dedicated `ext` Schema (0 Tables):**
   - Install `ltree`, `btree_gist`, `pg_trgm`, and `vector` strictly into `SCHEMA ext` (`citext` banned).
   - Execute `REVOKE ALL ON SCHEMA ext FROM PUBLIC;` and grant `USAGE ON SCHEMA ext` explicitly to cluster cell/utility roles.
3. **Strict `public.tenant_binding` (`V1`) & `BindingVerifier` Adapter:**
   - `public` schema in every `acc_<hex>` contains **strictly 1 table**: `public.tenant_binding` (`singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton)`, `protocol text NOT NULL`, `owner_id text NOT NULL`, `resource_ref text NOT NULL`, `incarnation text NOT NULL`, `recovery_generation text NOT NULL`), plus its indexes/TOAST and **0 functions**.
   - Execute `REVOKE CREATE ON SCHEMA public FROM PUBLIC` and `REVOKE CREATE ON DATABASE acc_<hex> FROM PUBLIC` (required by `PostgresBindingVerifier.php:76`).
   - Bind a host `BindingVerifier` container adapter that unwraps `ResourceDescriptor->route` (passed by `TenantFacilitiesRegistrar.php:105-106`) into `PhysicalAccess` (expected by `PostgresBindingVerifier.php:35`).

### Real-Code Verification / Constraints
- **Verified Code Catch #1:** `DatabaseFacility.php:27` does NOT run `SET search_path TO public` — it only strips dynamic route keys; the hardcoded `'search_path' => 'public'` lives at `TenantFacilitiesRegistrar.php:108`.
- **Verified Code Catch #2:** `PostgresBindingVerifier.php:58`, `MarkerWriter.php:35`, and `RecoveryOperator.php:118` already pin `SET search_path TO public` on their own short-lived PDOs and qualify `public.tenant_binding` — unaffected by multi-schema runtime `search_path`.
- **Verified Code Catch #3:** Real `MarkerWriter.php:42` defines `public.tenant_binding` with `singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton)` and all-`text` binding columns (`incarnation` = UUIDv7 string, `recovery_generation` = 32-hex string — NOT `bigint`).
- **Verified Code Catch #4:** `TenantFacilitiesRegistrar.php:105-106` passes `ResourceDescriptor` to `BindingVerifier::verify()`, whereas `PostgresBindingVerifier.php:35` takes `PhysicalAccess`; the host adapter closes this type gap cleanly.

### Rejected Alternatives
- *Changing `facilities.database` from `bool` to `array`:* Breaks `#[Api(since: '1.0')]` schema validation (`TenantFacilitiesOptions.php:33-36`).
- *Installing extensions or app tables into `public`:* Fails `V1` and mixes platform binding proof with domain tables.
- *Accepting `search_path` in dynamic tenant route payloads:* Creates schema-injection surface.
- *Omitting `pg_temp` at the tail of `search_path`:* PostgreSQL implicitly prepends `pg_temp` ahead of app schemas, allowing temp-table shadowing attacks (`T07`).

### Affected Cells & Phases
- **Cells:** Upstream `axiomasoft/tenant*`, all 4 Plane 2 cells (`apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`), `tools/db-verify/`.
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.2`), [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.1`, `P2.2`, `P2.3`).

---

## ADR-013: Staged Connection Pooling (`Stage 0 -> 1 -> 2A/2B`) & `PR-T2B`/`PR-T2C` Host/Port Decoupling

### Status
Accepted

### Context
With PHP-FPM `pm.max_requests = 1` (enforced for strict tenant memory poison isolation), opening a direct TCP + TLS + SCRAM-SHA-256 PostgreSQL connection per request costs `~3.5 ms` (`TCP 0.1 + fork 0.5 + TLS 1.5 + SCRAM 1.0`) and scales poorly past 50 DBs (`192 TPS` direct vs `4,863 TPS` under PgBouncer transaction pooling at 500 clients). However, running a pooler daemon at 1–50 DBs adds unnecessary Day-1 operational overhead, while real-code inspection uncovered that `PostgresFactory.php:127-141` and `RecoveryOperator.php:108-114` hard-assert `$route['host'] === $catalog['host']` and `(int)$route['port'] === (int)$catalog['port']` — which blocks both Stage 1 PgBouncer (port 6432 vs direct 5432) and Stage 2 multi-cell hosts!

### Decision

```mermaid
flowchart TD
    FPM["PHP-FPM Worker (pm.max_requests=1)"] --> S0["Stage 0 (1-50 DBs): Direct PG 19 (:5432, 6 pooling invariants Day-1)"]
    FPM --> S1["Stage 1 (50-500 DBs): PgBouncer >=1.26.1 / Odyssey >=1.5.0 (:6432) + PR-T2B"]
    FPM --> S2A["Stage 2A (500-5,000 DBs): Local Unix-Socket Sidecar (/run/pgbouncer 0660) + PR-T2C"]
    S2A --> CELL["Multi-Cell PG 19 (cell01..cell10, <=500 DBs/cell, TLS verify-full)"]
    S1 --> PG1["PG 19 Primary (:5432, tenant_direct for DDL/pg_dump/verify)"]
    S0 --> PG1
```

1. **Stage 0 (1–50 DBs, MVP):** Direct PG 19 (`:5432`), zero pooler daemon, **enforcing all 6 transaction-pooling hygiene invariants from Day 1**:
   - `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true` (PHP 8.5/8.6 constant replacing deprecated `PDO::PGSQL_ATTR_DISABLE_PREPARES`), `PDO::ATTR_PERSISTENT => false`, `PDO::ATTR_EMULATE_PREPARES => false`.
   - `pg_catalog.set_config(..., true)` strictly inside `TenantSqlTransaction` (0 session `SET`).
   - Zero session `pg_advisory_lock`, zero `LISTEN/NOTIFY`, zero session `TEMP TABLE` (`packman-modules` PHPStan rules + `V3`).
   - Zero network/file I/O inside open TX (`V4`).
   - Three logical Laravel DSN channels in `config/database.php`: `tenant_http` (`tenant-guarded-pgsql`, `<cell>_runtime`), `tenant_queue` (`tenant-guarded-pgsql`, `<cell>_worker`), and `tenant_direct` (`pgsql`, always `:5432`, `sslmode = 'verify-full'` for DDL/migrations/`pg_dump`/binding verification).
2. **Stage 1 (50–500 DBs):** Triggered by ANY of: `>= 50` DBs/node, peak `pg_stat_activity > 65%` of `max_connections` (5m window), `> 80 conn/sec`, or `>= 2` PHP-FPM hosts (`> 100` workers).
   - Deploy **PgBouncer `>= 1.26.1`** (closes CVE-2026-107350/107349/107348; `pool_mode=transaction`, `so_reuseport=1` + `[peers]`, `min_pool_size=0`, `default_pool_size=6`, `max_db_connections=10` [NEVER `0` = unlimited!], `autodb_idle_timeout=300`, `pool_idle_timeout=600`, `max_prepared_statements=0`, `disable_pqexec=1`, `ignore_startup_parameters=extra_float_digits, search_path` bypassing 1.26.0/1.26.1 `search_path` tracking bugs).
   - Switch to **Yandex Odyssey `>= 1.5.0`** when TLS handshakes exceed `> 500 conn/sec` per cell (TCP-only `listen` for `SIGUSR2` online reload; avoid `SIGHUP` stall issue #1665; explicit `authentication "block"` on `template_flexcrm_vN`).
   - Isolate per-user pool quotas for `<cell>_runtime` (HTTP) vs `<cell>_worker` (Queue) so worker bursts never starve HTTP.
3. **Stage 2A (500–5,000 DBs, Keeping `pm.max_requests = 1`):**
   - Multi-cell routing (`cell01..cell10`, `<= 500` DBs/cell) plus a **Local PgBouncer Sidecar** on every PHP-FPM host over Unix domain socket `/run/pgbouncer` (mode `0660`, zero TCP listener) maintaining persistent `TLS verify-full` server pools to cell poolers.
   - Cuts per-request connect latency from `~3.5 ms` to **`0.1–0.3 ms`**, saving `~3.2–3.4 ms/req` and `~2.7 vCPU` at `1,500 RPS` without sacrificing `pm.max_requests = 1` poison safety.
4. **Stage 2B (2,000–5,000+ DBs, Optional `tenant` v2):** Optional Supavisor cluster proxy across `10+` cells and optional `pm.max_requests = 500` gated by upstream **`PR-T3`** `PoisonExitTrap` (reuse worker strictly if `cleanRestore === true`; else `SIGQUIT` immediately after response).
5. **Upstream `PR-T2B` & `PR-T2C` (Mandatory Host/Port Decoupling in `tenant-postgres`):**
   - **`PR-T2B` (Before Stage 1 / 50 DBs):** Decouple pooled runtime port (`6432`) from direct verification/management port (`5432`) inside `PostgresFactory::frozenRoute()` (`PostgresFactory.php:127-141`).
   - **`PR-T2C` (Before Stage 2 / 420 DBs):** Support per-`cluster_id` host/port lookup in `PostgresFactory`, `TemplateIntegrityVerifier`, `TemplateClonePostgreSQLManager`, `LifecycleJournal`, and `RecoveryOperator` (`RecoveryOperator.php:108-114`).

### Real-Code Verification / Constraints
- Verified `PostgresFactory.php:127-141` and `RecoveryOperator.php:108-114` hard-assert `$route['host'] === $catalog['host']` and `(int)$route['port'] === (int)$catalog['port']`; Stage 0 passes untouched, while Stage 1/2 require `PR-T2B`/`PR-T2C` (tracked in `P0.2` backlog).
- Verified `PgBouncer` setting `max_db_connections = 0` means *unlimited*, not disabled — config linter enforces `1 <= max_db_connections <= 20`.
- Verified `tenant_direct` must bypass poolers unconditionally for DDL, `pg_dump`, logical replication, and `TemplateIntegrityVerifier`.

### Rejected Alternatives
- *Persistent PHP PDO connections (`PDO::ATTR_PERSISTENT => true`):* Leaks open transactions, GUCs, and locks across tenant requests.
- *Pooling DDL / `pg_dump` / logical replication through PgBouncer:* Breaks session-level DDL locks and replication protocol.
- *Raising `pm.max_requests > 1` without `PoisonExitTrap`:* Risks cross-tenant in-memory state bleed after dirty frame restore.

### Affected Cells & Phases
- **Cells:** Upstream `axiomasoft/tenant-postgres`, `infra/docker/`, all 5 macro-cells (`config/database.php`).
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.2`), [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.1`, `P2.3`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.2` pool-bleed `T01`).

---

## ADR-014: Unified 6-GUC `TenantSqlTransaction` CTE & Zero-`OR` InitPlan `ENABLE+FORCE RLS` via `org.resolve_visible_companies()`

### Status
Accepted

### Context
Inside each `acc_<hex>` database, FlexCRM enforces Level-2 isolation across Holding → Legal Entity → Branch hierarchies (`org.org_companies`, `ext.ltree`) and N:M departments (`org.org_departments`, `org.org_department_members`). Three PostgreSQL RLS failure modes routinely ruin SaaS systems: (1) adding `OR (current_setting('flexcrm.company_mode') = 'holding_all')` inside RLS policies destroys B-tree Index Cond pushdown and forces full Seq Scans, (2) evaluating `EXISTS (...)` subqueries per row slows queries by `2–3` orders of magnitude (`130–204 ms` vs `0.057–0.307 ms` on 1M rows), and (3) querying `org.org_companies` inside a `FORCE RLS` policy triggers infinite recursion.

### Decision
1. **L2 Org Model & Real `tenant` SPI Wiring:**
   - `org.org_companies` stores `ext.ltree` (`gist_ltree_ops(siglen=64)` + B-tree), non-unique RU `inn(12)`/`kpp(9)`/`ogrn(15)`. `org.org_department_members` models N:M department membership (`member|head|deputy`) with partial unique single `is_primary = true` per `(company_id, user_id)` (eliminating `corex-access`'s single `department_id` flaw). Subtree moves execute under `pg_try_advisory_xact_lock` (seed `6053`) → cycle guard → single atomic `UPDATE` → increment `org.org_tree_meta.org_epoch`. Downgrades over `org.companies.max` never delete data: immediate `403` on new creates + 14-day `grace_until`, then excess non-primary companies transition to `is_read_only = true`.
   - Wire L2 scope via real `Selection::tenant($identity, new ProfileRef('laravel-pg-database', 1), [$orgExt], $binding)` carrying `ExtensionRef(type: 'flexcrm:org_scope', version: 1, required: true, refs: [companyId, companyMode, activeRoleId, orgEpoch, actorId])` (`Validate.php:36` key `<= 48 B`, value `<= 128 B`).
   - Implement `OrgScopeFacility` against real `Tenant\Contracts\Runtime\Facility` (`prepare`, `activate`, `restore`, `verify`; stage `'product'` via `ParticipantDeclaration`) and `OrgScopeExtensionDecoder` against `Tenant\Contracts\Context\ExtensionDecoder`. `holding_all` mode is admitted **only** when `active_role_id` carries `holding_tree` scope **AND** `org.holding_mode === true`.
2. **Unified 6-GUC `TenantSqlTransaction` 1-RTT CTE:**
   - Strictly **AFTER** optional `SET TRANSACTION ISOLATION LEVEL` (preventing SQLSTATE `25001`), execute one 1-roundtrip CTE verifying singleton `public.tenant_binding` (`resource_ref`/`incarnation`/`recovery_generation`) while setting `search_path`, `statement_timeout`, and the **6 canonical `flexcrm.*` GUCs** (`is_local = true`):
     1. `flexcrm.account_id` (`uuid`)
     2. `flexcrm.company_id` (`uuid` or `''`)
     3. `flexcrm.company_mode` (`'scoped' | 'holding_subtree' | 'holding_all' | 'system'`)
     4. `flexcrm.visible_company_ids` (`uuid[]` — precomputed via `org.resolve_visible_companies(p_actor_id uuid, p_root_company_id uuid, p_mode text)`)
     5. `flexcrm.actor_id` (`uuid`, global `identity_id`)
     6. `flexcrm.active_role_id` (`uuid`, single active role `|active_roles| = 1`, DSD)
   - In `apps/office-files`, the same CTE ALSO sets `vaulter.tenant_id = flexcrm.company_id` (`VaulterDatabase`/`RlsPolicyBuilder` compatibility), and `FlexCrmLegalHoldDeletionGuard` explicitly restores `SET LOCAL` when invoked out of `PurgeDriveStepAction`'s `Tenancy::without()`.
3. **Non-Recursive `org.resolve_visible_companies()` & Zero-`OR` InitPlan `ENABLE+FORCE RLS`:**
   - `org.resolve_visible_companies(p_actor_id uuid, p_root_company_id uuid, p_mode text) RETURNS uuid[]` is `STABLE SECURITY DEFINER`, owned by `org_tree_reader` (`NOLOGIN BYPASSRLS`, `SELECT`-only on `org_companies`, `org_company_members`, `org_tree_meta`), pinned to `SET search_path = pg_catalog, org, ext, pg_temp` (`V2`). Zero `FORCE RLS` self-recursion.
   - Canonical runtime policy on all company-scoped tables (`ENABLE + FORCE ROW LEVEL SECURITY`, zero `OR`, guarantees PostgreSQL `InitPlan` + B-tree `Index Cond` / SAOP):
     ```sql
     CREATE POLICY <tbl>_runtime_isolation ON <tbl> AS PERMISSIVE FOR ALL TO <cell>_runtime, <cell>_worker
       USING (company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))))
       WITH CHECK (
         company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
         AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[])))
       );
     CREATE POLICY <tbl>_system_isolation ON <tbl> AS PERMISSIVE FOR ALL TO <cell>_maintenance, <cell>_migrator
       USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
       WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
     ```
   - **4 PG 19 RLS Security & Performance Hardening Rules:**
     1. Every `UNIQUE` index on company-scoped tables MUST lead with `company_id` (prevents cross-company `ON CONFLICT` existence oracle — PG 18.7+/19 CVE-2026-120145).
     2. Never filter via non-`LEAKPROOF` functions (`lower(email)`); index and query `GENERATED ALWAYS AS (...) STORED` columns (`email_normalized`).
     3. Every `VIEW` declares `WITH (security_invoker = true)`; zero `MATERIALIZED VIEW` (`V6`).
     4. Every `pgvector` HNSW query over RLS tables executes `SET LOCAL hnsw.iterative_scan = relaxed_order;` (`pgvector >= 0.8.0`).
   - **`org.org_settings` Audit Fix:** `WITH CHECK` MUST repeat exact `scope_level`/`user_id` ownership predicates (`user` scope locked to `user_id = actor_id`), closing the cross-user settings injection defect caught during audit.

### Real-Code Verification / Constraints
- **Verified SPI Rewrite:** `SafeTenantRuntime` already enforces per-frame fresh `Facility` instances via `WeakMap`, calls `verify()` on **restore** (auto-poisoning on exception via `ContextRestoreFailed` → `ProcessBoundary` FPM `SIGKILL` / CLI `exit(70)`), runs `ExtensionDecoder::validate()` strictly **after** `product`-stage facilities (`SafeTenantRuntime.php:168-192`), and `GuardedConnection` already leases `GenerationGuard` on `beginTransaction()` to detect `FrameLeak`.
- **Verified Performance Benchmark:** Zero-`OR` InitPlan `= ANY(...)` yields `0.057–0.307 ms` (1 company) and `13–35 ms` (50–200 companies) vs `130–204 ms` for `EXISTS` SubPlan on 1M rows; verified by CI test `T15` (`EXPLAIN` asserts both `InitPlan` and `Index Cond`).
- Converged all GUC names to `flexcrm.*` (superseding earlier `app.*` drafts in R01/R14) and ensured `org.org_invitations` is included under `V5`.

### Rejected Alternatives
- *`OR company_mode = 'holding_all'` inside runtime RLS:* Defeats index pushdown and degrades to Seq Scan.
- *`ltree <@` directly inside every business table's RLS policy:* Denormalizes `path` onto every table, causes massive write amplification on company moves, and risks non-`LEAKPROOF` barrier stalls.
- *`EXISTS` subquery against membership table in RLS:* `2–3` orders of magnitude slower on 1M-row tables.
- *Granting `system` RLS bypass to `*_runtime`:* Allows SQL injection or bug to self-escalate via `SET LOCAL flexcrm.company_mode = 'system'` (blocked by `T14`).

### Affected Cells & Phases
- **Cells:** `apps/crm-core` (`OrgStructure`, `AccessControl`, all domain schemas), `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`.
- **Phases:** [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.2`, `P2.3`, `P2.5`, `P2.6`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.4`, `P3.5`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.1`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.2`).

---

## ADR-015: Golden Template DB (`WAL_LOG`, `REVOKE CONNECT`) + Expand/Backfill/Contract Canary Fleet Migrations & `schema_digest`

### Status
Accepted

### Context
Cloning new accounts (`acc_<hex>`) via PG's legacy `STRATEGY = FILE_COPY` triggers two full cluster checkpoints per signup, stalling active OLTP workloads and failing clean standby replication. Meanwhile, mutating active template DBs in place corrupts concurrent signups, naive big-bang fleet migrations lock thousands of DBs simultaneously, and real-code inspection revealed a critical trap in setting `ALLOW_CONNECTIONS = false` on active templates: `TemplateIntegrityVerifier.php:124,136-155` connects live to `template_flexcrm_vN` on every `qualify()` / `createOrVerify()` call, and PostgreSQL rejects even superusers when `ALLOW_CONNECTIONS = false`.

### Decision
1. **Immutable Golden Template Rotation (`WAL_LOG` + `REVOKE CONNECT`, NEVER `ALLOW_CONNECTIONS=false`):**
   - Never mutate active `template_flexcrm_vN` in place. Build `template_flexcrm_v{N+1}_build` → apply ordered Laravel migrations (`packman.schema.auto_load_migrations = false`) as `<cell>_migrator` → run `db verify (V1..V8)` → compute deterministic `target_schema_digest` → sign Ed25519 `TemplateManifest` → rename to `template_flexcrm_v{N+1}`.
   - Protect active templates via **`REVOKE CONNECT ON DATABASE template_flexcrm_vN FROM PUBLIC; GRANT CONNECT TO <mgmt_role>;`** plus explicit pooler `authentication "block"` (PgBouncer/Odyssey). **DO NOT set `ALLOW_CONNECTIONS = false`** on active templates (only permitted on quarantined source DBs awaiting offboarding drop).
   - Clone accounts via `CREATE DATABASE acc_<hex> TEMPLATE template_flexcrm_vN STRATEGY WAL_LOG` (zero global checkpoints, clean WAL replication to standbys). Flip `tenant_pg_templates` (`version` unsigned integer, `status = 'ready'`); drop `vN` after 24h and 0 active sagas.
2. **Expand / Backfill / Contract Canary Fleet Migrations (`cp_fleet_migrations` & `cp_schema_states`):**
   - Every schema change follows strict **`expand -> backfill -> contract`** with application code compatible with both `N` and `N-1`.
   - Rollout executes in gated waves: **`canary_1` (`1%`, 15m soak) → `canary_10` (`10%`, 30m soak) → `rolling_100` (`100%`)** (scaling to `1% -> 5% -> 25% -> 100%` at `C = 4..16` per cell, auto-throttled to `C = 1` when cell IOPS `> 70%`).
   - Automatic kill-switch pauses the fleet on **`> 1%` DB errors**, **`> 5%` lock timeouts** (`lock_timeout = 2s`, SQLSTATE `55P03` rollback + jitter retry), **`> 30%` p99 latency spike**, or **`> 2 s` standby replication lag**. No-op DDL is skipped. Dormant accounts (`dormant_behind`) run JIT migration (`<= 15 s` budget, else `503 Retry-After: 5`).
3. **Deterministic `schema_digest` Drift Detector:**
   - Compute `pg_catalog.sha256` over sorted `\n`-delimited catalog rows covering ALL non-system `pg_class` (`relkind IN ('r','p','v','S')` + `relrowsecurity` + `relforcerowsecurity`), `pg_attribute` (`format_type` + `attnotnull`), `pg_constraint` (`pg_get_constraintdef`), and `pg_policies` (`permissive`, `cmd`, `roles`, `qual`, `with_check`). Persisted in `cp_fleet_migrations.target_schema_digest` and `cp_schema_states.schema_digest` (`bytea(32)`).
4. **Cross-Cell Account Move Protocols (PG 19):**
   - **Protocol A (`<= 50 GB`, freeze `<= 30 m`):** Lock fleet DDL → `route_state = 'draining'` (30s) → `'frozen'` (`503`) → `pg_terminate_backend` + `REVOKE CONNECT` → `pg_dump -U flexcrm_archiver -Fd -j 4 --compress=zstd:3 --statistics --no-owner --no-acl` → `pg_restore -j 4 --statistics --exit-on-error` → re-apply grants + stamp `public.tenant_binding` (`incarnation_new` UUIDv7) → verify `schema_digest` + PG 19 `WAIT FOR LSN` on target standby → atomic `cp_control_routes` flip → 72h source quarantine (`ALLOW_CONNECTIONS = false`) → archive & drop.
   - **Protocol B (`> 50 GB`, cutover `<= 15 s`):** PG 19 Logical Replication (`wal_level = 'replica'` auto-promotes `effective_wal_level = 'logical'`) as `flexcrm_replicator`: `CREATE PUBLICATION flexcrm_move_pub FOR ALL TABLES EXCEPT (TABLE public.tenant_binding), ALL SEQUENCES WITH (publish_generated_columns = 'stored')` → parallel binary subscription → freeze at lag `< 1 MB` → wait `latest_end_lsn >= src_lsn` → **unconditional `ALTER SUBSCRIPTION flexcrm_move_sub REFRESH SEQUENCES`** (compensating for PG 19's 32-value sequence WAL cache; never re-run while worker active) → wait `srsubstate = 'r'` → drop subscription → atomic `cp_control_routes` flip → 72h source quarantine.

### Real-Code Verification / Constraints
- **Confirmed Already Built in `tenant-postgres`:** `TemplateClonePostgreSQLManager.php:64` ALREADY executes `STRATEGY WAL_LOG`, and `TemplateManifest.php:64-66` ALREADY verifies detached Ed25519 signatures (`sodium_crypto_sign_verify_detached`) — removed from `PR-T2` scope.
- **Verified Bug Caught in Earlier Research:** `TemplateIntegrityVerifier.php:124,136-155` opens a live connection to `template_flexcrm_vN` to recompute `SchemaCatalogueSerializer::hash()`, which crashes if `ALLOW_CONNECTIONS = false`.
- **Verified `SchemaCatalogueSerializer` Gap:** `tenant-postgres`'s serializer omits partitioned tables (`'p'`), views (`'v'`), `relrowsecurity`/`relforcerowsecurity`, and `pg_policies` — closed by FlexCRM's deterministic `schema_digest`.
- **Verified Type Alignment:** `cp_fleet_migrations.template_version` and `cp_schema_states.current_template_version` use `integer` (`unsignedInteger` matching `tenant_pg_templates.version`), and `last_incarnation` uses `varchar(128)` (UUIDv7 string).

### Rejected Alternatives
- *`STRATEGY = FILE_COPY`:* Forces two full checkpoints per signup and stalls concurrent cell traffic.
- *`ALLOW_CONNECTIONS = false` on active template:* Breaks `TemplateIntegrityVerifier` live verification.
- *Big-bang fleet migration:* Unbounded blast radius and lock storms across 500 DBs/cell.
- *Skipping `REFRESH SEQUENCES` on PG 19 logical replication move:* Causes sequence rollback/PK collisions due to PG's 32-value sequence WAL cache.

### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`Provisioning`), `tools/db-verify/`, all Plane 2 cell migrators.
- **Phases:** [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.2`, `P2.4`, `P2.8`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.2` `FleetMigrationCanaryAbortTest`).

---

## ADR-016: Cross-Account Global Identity (`Н1–Н4`), Central IdP, 45s Ed25519 Assertions & `<=60s` Dual-Contour Revocation

### Status
Accepted

### Context
Real-world Russian SMB/holding workflows require one individual (e.g., an outsourced accountant or holding director) to work seamlessly across multiple separate `acc_<hex>` accounts (`N:M` mapping) without logging out, while removing that person from `acc_1` must revoke access to `acc_1` within `<= 60 s` (even during an async outbox outage) without interrupting their live session in `acc_2`. Meanwhile, Laravel 13.3+ issue `#59515` showed `SESSION_CONNECTION` mutating shared `CacheRepository` instances, and running `artisan cache:clear` wipes sessions if session and cache share a Redis store.

### Decision
1. **Cross-Account Global Identity Invariants (`Н1–Н4`, `D40`):**
   - Global identities live in `flexcrm_control.identity.cp_identities` (`id` UUIDv7, Argon2id password hash, `global_revocation_epoch`) with N:M links in `identity.cp_identity_accounts`.
   - **`Н1`:** `acc_<hex>.org.org_users.id === cp_identities.id` (NO `DEFAULT uuidv7()` on `org_users.id`; sole cross-DB link key).
   - **`Н2`:** Absolute prohibition on automatic account/user merging or linking by email or phone.
   - **`Н3`:** `phone` has **NO `UNIQUE` constraint anywhere** (`cp_identities`, `org_users`, `crm_contacts`); `email` uses case-insensitive partial unique index on `GENERATED STORED` `email_normalized WHERE deleted_at IS NULL`.
   - **`Н4` / `D40`:** **Zero public `/register` endpoints inside CRM.** `org_invitations.delivery_email` is delivery transport only; accepting an invite binds the currently authenticated `cp_identities.id`.
   - Support impersonation (`identity.cp_impersonation_grants`) enforces DB-level 4-eyes (`support_identity_id <> approved_by_identity_id`) and hard max 4h TTL (`CHECK (expires_at <= created_at + interval '4 hours')`).
2. **Central IdP (`facilities.session = false`) & 3 Strictly Isolated Redis 7 Stores:**
   - Configure `tenant.facilities.session = false` with `shared.session = {owner: 'control-plane/GlobalIdentity', purpose: 'cross-account SSO'}`.
   - Maintain **3 strictly isolated Redis 7 stores** (`--appendonly yes --appendfsync everysec --maxmemory-policy noeviction`):
     1. `cache.default` → `redis-tenant` (Redis DB 0, prefix `t:{account_id}:`, managed by `CacheFacility`).
     2. `tenant.central_cache_stores` → `['redis-central']` (Redis DB 1, prefix `cp:`, **exact count === 1** required by `TenantQueueRegistrar.php:119`; stores revocation epochs, control routes, Ed25519 pubkeys, signed `EntitlementSnapshot`).
     3. `session.store` (`SESSION_STORE=redis-session`) → `redis-session` (Redis DB 2, prefix `sess:`, owned by `GlobalIdentity`, immune to `cache:clear` and Laravel `#59515`).
   - Per-device OAuth 2.1 refresh tokens (`identity.cp_refresh_tokens`) track `token_family_id`; reuse of any already-rotated token immediately revokes all sessions for the identity and bumps `global_revocation_epoch`.
3. **45s Ed25519 Account Access Assertions & `<= 60 s` Dual-Contour Revocation:**
   - `GlobalIdentity` mints short-lived **Ed25519 Account Access Assertions** (`TTL = 45 s`, pinned `EdDSA` algorithm, proactively refreshed every `35 s` or on `POST /api/v1/identity/switch-account`). Plane 2 cells verify assertions locally using cached Ed25519 public keys — **zero CP DB queries on tenant HTTP hot paths**.
   - **Dual-Contour Revocation (`<= 60 s` SLA even if Outbox is down):**
     - *Tenant Contour (`<= 30 s`):* `DELETE /api/v1/org/members/{userId}` sets `org.org_users.status = 'removed'` and deletes `t:{account_id}:user:{id}:state` (strict TTL `<= 30 s`) → blocks `acc_1` in `<= 30 s` while `acc_2` stays unaffected.
     - *Control-Plane Contour (`<= 45 s`):* Global logout / membership removal bumps `cp_revocation_epochs` and stops assertion refresh → existing assertion expires fail-closed in `<= 45 s`.
     - *Realtime & Queues:* Laravel Reverb disconnects revoked sockets on epoch drop (`<= 60 s`); queued tenant jobs use built-in `QueueRegistry` + `ScalarPayload` HMAC-SHA256 (`SecretRef >= 32 B`, `<= 64` keys, `<= 16 KB`) and reject revoked actors via `admit()` (`RevokedActorException`, test `T03`). Streamed downloads execute via `ContextRequestBoundary::send()` (`T08`).

### Real-Code Verification / Constraints
- Verified `TenantQueueRegistrar.php:99-105,119`: strictly asserts `count(central_cache_stores) === 1`, `queue.failed.database == 'central'`, `queue.connections.database.after_commit === false`, and `sync.after_commit === false`.
- Verified `QueueRegistry.php` + `ScalarPayload.php`: already implement HMAC-SHA256 signing and scalar payload admission — host configures `QueueRegistry` directly rather than duplicating queue signing.
- Verified `ContextRequestBoundary.php:39-65`: `handle()` rejects `StreamedResponse`/`BinaryFileResponse` with `TenantFailure('unsupported_capability')`; `send()` streams inside the active frame and cleans session/auth state in `finally`.
- Verified negative tests `T02` (Redis isolation + `cache:clear` preserves `shared.session`), `T03` (queue HMAC tamper + revoked actor), `T08` (`ContextRequestBoundary::send()`), `T10` (`Н2`/`Н3` duplicate phone & invite acceptance).

### Rejected Alternatives
- *Tenant-scoped session store (`facilities.session = true`):* Breaks cross-account SSO switching and forces separate logins per `acc_<hex>`.
- *Querying `flexcrm_control` on every tenant HTTP request:* Creates a Control-Plane SPOF and latency bottleneck.
- *Long-lived JWTs (`15m–24h`) without short tenant state TTL:* Violates `<= 60 s` revocation SLA under async outbox outage.
- *Auto-linking users by matching email or phone:* Classic account-takeover and shared-phone collision vector (`Н2`/`Н3`).

### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`GlobalIdentity`), `apps/crm-core` (`OrgStructure`), `apps/comms-social` (`Reverb`), all Plane 2 cells.
- **Phases:** [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.1`, `P2.5`, `P2.6`, `P2.7`), [Phase 06](../phases/phase-06-comms-messenger-feed-events-audit/PHASE.md) (`P6.2`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.2` `T02`/`T03`/`T08`/`T10`).

---

## ADR-017: Four-Way `recovery_generation` Fencing & External `RecoveryAnchor` / S3 `ArchiveStore` (`#29`)

### Status
Accepted

### Context
After a physical PostgreSQL Point-in-Time Recovery (PITR) on `flexcrm_control` or a tenant cell, restored databases roll back to an older WAL timeline. If stale PHP-FPM workers, queued jobs, or an out-of-date snapshot continue executing against a rolled-back DB, the platform suffers split-brain execution and duplicate external side effects (duplicate Billium charges, webhook replays, double email/SMS dispatches). Additionally, Safety Invariant `#29` prohibits storing durable operational state on ephemeral container local filesystems, whereas `tenant-postgres`'s default `FileRecoveryAnchor` and `PgDumpArchiveStore` rely on local POSIX `flock` / `0700` directories.

### Decision
1. **Four-Way `recovery_generation` Fencing (Exact `varchar(128)` / 32-Hex Type):**
   - Every tenant binding check compares four independent generation stamps (all `varchar(128)` / `text` holding a 32-hex cryptographic token matching real `FileRecoveryAnchor.php:27` and `RecoveryOperator.php:125-126` — **NOT `bigint`**):
     1. External `RecoveryAnchor` (stored strictly outside PGDATA and outside the pgBackRest backup cohort).
     2. `flexcrm_control.provisioning.tenant_pg_control.recovery_generation` (singleton row `id = 1`).
     3. `flexcrm_control.provisioning.cp_control_routes.recovery_generation`.
     4. `acc_<hex>.public.tenant_binding.recovery_generation`.
   - Any mismatch immediately rejects traffic with **`503 FENCED_RECOVERY_GENERATION`** and halts tenant workers (`T09`).
2. **External `RecoveryAnchor` & S3 `ArchiveStore` SPI Implementations (Safety `#29`):**
   - Replace local-disk `FileRecoveryAnchor` with a stateless-container-safe **`S3RecoveryAnchor`** (or consensus KV store) implementing `tenant-postgres`'s public `#[Spi]` `RecoveryAnchor` contract via Zero-AGPL S3 conditional `PutObject` (`If-Match` / `If-None-Match`), preserving the exact 32-hex generation format and write-ahead `entries` map.
   - Replace local-disk `PgDumpArchiveStore` with **`S3ArchiveStore`** implementing `tenant-postgres`'s public `#[Spi]` `ArchiveStore` contract: streams `pg_dump -U flexcrm_archiver` (non-superuser `BYPASSRLS`, `SELECT`-only) through a dedicated ephemeral scratch PVC (or streaming pipe), verifies exit code `0` and SHA-256 digest, and uploads to Zero-AGPL S3 (`GC_retention_hours > PITR_window_hours + 48h`) before `LifecycleJournal` admits any activated DB drop.
3. **Mandatory 6-Step Physical PITR Disaster Recovery Runbook:**
   1. Drain and stop PHP-FPM, queue workers, and schedulers (`SIGQUIT` / `SIGTERM`).
   2. Restore `flexcrm_control` or cell PG 19 via `pgbackrest restore --delta` into `/var/lib/postgresql/19/docker`.
   3. Advance external `RecoveryAnchor` (`advance($oldGen) -> G_new`).
   4. Update `tenant_pg_control.recovery_generation = G_new` and mark affected `cp_control_routes.route_state = 'fenced'`.
   5. Quarantine incomplete outbox/billing/webhook records in `[PITR_target - 5m, now]` for external gateway reconciliation; stamp `public.tenant_binding.recovery_generation = G_new` via `RecoveryOperator::complete()` + `reopen()`, then flip `cp_control_routes.route_state = 'active'`.
   6. Resume traffic; any stale snapshot carrying `G_old != G_new` hard-fails `verifyBinding()`.

### Real-Code Verification / Constraints
- Verified `FileRecoveryAnchor.php:27` generates 32-hex strings and `RecoveryOperator.php:125-126` writes `varchar(128)` UUIDv7 `incarnation`/`route_revision` and 32-hex `recovery_generation`; corrected DDL in `cp_control_routes`, `cp_schema_states`, and `public.tenant_binding` from `bigint` to `varchar(128)`/`text`.
- Verified both `RecoveryAnchor` and `ArchiveStore` are exposed as public `#[Spi]` interfaces in `axiomasoft/tenant-postgres`, allowing clean DI binding without forking `tenant-postgres`.
- Verified negative test `T09` injects stale `recovery_generation` and asserts `503 FENCED_RECOVERY_GENERATION` and worker quarantine.

### Rejected Alternatives
- *Storing `RecoveryAnchor` inside PGDATA or on ephemeral container disk:* Restored alongside PGDATA during PITR (defeating fencing) or lost on container reschedule (violates Safety `#29`).
- *Using `bigint` sequence for `recovery_generation`:* Incompatible with `tenant-postgres` real schema (`varchar(128)` 32-hex token) and risks non-unique rollover after restore.
- *Resuming workers immediately after PITR without fencing:* Re-dispatches already-processed payments and webhooks.

### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`Provisioning`), all Plane 2 cells (`TenantBindingVerifier`), `infra/backup/`.
- **Phases:** [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.2`, `P2.4`, `P2.8`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.2` `T09` + DR drill).

---

## ADR-018: Crash-Safe `ProvisionAccountCommand` Saga (`#32`) & `tools/bin/provision-sim` Scenario Matrix

### Status
Accepted

### Context
Account provisioning from `flex1.ru` (or CLI) spans external Tariffler quota reservation, PG 19 `CREATE DATABASE ... TEMPLATE`, post-clone privilege hardening, multi-schema initial seeding, RLS verification, and route activation. Crashes midway can leak half-built `acc_<hex>` databases, orphan cluster capacity counters, or cause non-idempotent retries to double-provision accounts. Real-code inspection confirmed `LifecycleJournal.php:320` currently executes plain `DROP DATABASE <name>` (without `WITH (FORCE)` or replication-slot/prepared-xact pre-checks) and lines `408–410` unconditionally require an `ExportRef` archive even for failed, never-activated signups.

### Decision
1. **Idempotent 12-State `ProvisionAccountCommand` Saga (`provisioning.cp_provisioning_sagas`):**
   - **RFC 8785 JCS `signup_key` Idempotency:** Canonicalize `{signup_key, owner, account, entitlements}` (excluding `operation_id`) per RFC 8785 JCS → SHA-256 `input_hash` (`bytea(32)`). Identical `(signup_key, input_hash)` returns the existing `200/202` receipt; differing `input_hash` rejects with **`409 SIGNUP_KEY_CONFLICT`**.
   - **12-State Lifecycle & Safety `#32` Compensation:**

```mermaid
stateDiagram-v2
    [*] --> RECEIVED
    RECEIVED --> QUOTA_RESERVED : "Tariffler reserve + cp_accounts"
    QUOTA_RESERVED --> CLUSTER_SELECTED : "Cell < 420 DBs"
    CLUSTER_SELECTED --> DB_CLONING : "CREATE DB STRATEGY WAL_LOG"
    DB_CLONING --> POST_CLONE_HARDENED : "REVOKE PUBLIC + tenant_binding"
    POST_CLONE_HARDENED --> SEEDED : "org + access + Vaulter + Chatom"
    SEEDED --> VERIFIED : "BindingVerifier + RLS + V1"
    VERIFIED --> ACTIVATED : "route=active + activated_at=now()"
    ACTIVATED --> COMPLETED : "Emit tenancy.account.activated"
    COMPLETED --> [*]

    DB_CLONING --> RETRY_CLEANUP : "Error & attempt < 3"
    POST_CLONE_HARDENED --> RETRY_CLEANUP : "Error & attempt < 3"
    SEEDED --> RETRY_CLEANUP : "Error & attempt < 3"
    VERIFIED --> RETRY_CLEANUP : "Error & attempt < 3"
    RETRY_CLEANUP --> DB_CLONING : "dropUnactivated WITH (FORCE) & attempt++"

    QUOTA_RESERVED --> COMPENSATING : "Fatal error"
    CLUSTER_SELECTED --> COMPENSATING : "Fatal error"
    RETRY_CLEANUP --> COMPENSATING : "attempt == 3"
    COMPENSATING --> FAILED_COMPENSATED : "DROP unactivated + release quota/capacity"
    FAILED_COMPENSATED --> [*]
```

   - **Never Patch Half-Built DBs (Safety `#32` + Upstream `PR-T2`):** Failures in `DB_CLONING`..`VERIFIED` with `attempt_count < 3` transition to `RETRY_CLEANUP`, invoke **`PR-T2` `LifecycleJournal::dropUnactivated()`** — which strictly requires `cp_accounts.activated_at IS NULL`, pre-checks `0` rows in `pg_prepared_xacts`, `0` replication slots, and `0` subscriptions, then executes `DROP DATABASE IF EXISTS acc_<hex> WITH (FORCE)` (no `ArchiveStore` export required) — and retry a clean clone. At `attempt_count == 3` (or fatal pre-clone error), `COMPENSATING` drops any unactivated DB, releases Tariffler quota and `capacity_released = true`, and terminates in `FAILED_COMPENSATED`.
   - **Activated DB Protection:** Once `activated_at IS NOT NULL`, `dropUnactivated()` hard-fails; deletion is permitted **only** via full `LifecycleJournal` offboarding after a verified `S3ArchiveStore` dump (`ADR-017`).
   - **Watchdog SLA:** `5 m` lease TTL, `60 s` heartbeat, `60 s` watchdog scan via `FOR UPDATE SKIP LOCKED` (`WHERE lease_expires_at < now()`), guaranteeing automatic resume in **`<= 15 m`** and P1 alert at **`> 1 h`**.
2. **`tools/bin/provision-sim` Production-Path Scenario Matrix:**
   - Exercises the exact production `ProvisionAccountCommand` saga (zero shortcut seeders):
     1. `provision-sim run solo_basic`: `org_mode = single`, 1 company, `org.holding_mode = false`, 5 seats / 10 GB / 1 company, verticals & `TenantCommerce` disabled; asserts `403` on 2nd company creation.
     2. `provision-sim run smb_pro`: 1 company, 5 `ltree` departments, Pro plan (dynamic tasks/approvals, Vaulter+Sheets+Collab, Chatom+SocKit, basic AI).
     3. `provision-sim run holding_construction_ent`: **2 separate DBs (`acc_alpha`, `acc_beta`)**; `acc_alpha` has 3-company `ltree` holding, Enterprise + `slot='app:construction'` + `slot='app:tenant_commerce'`, custom roles + active role switching; **1 cross-account accountant (`cp_identities.id`) linked to both DBs (`Н1`)**.
     4. `provision-sim verify <account_id>`: runs `TenantRlsNegativeVerifier` (`T01..T15`) under `<cell>_runtime`, verifies tariff `403`, `org.companies.max`, `public.tenant_binding`, and `signup_key` idempotency (`200` match / `409` conflict).
     5. `provision-sim teardown <account_id>`: gated strictly by the **4-factor `TestResourceGuard`** ([ADR-006](./01-chassis-packages-corex.md#adr-006-three-layer-testresourceguard-solving-pg-non-inheritance-of-comment-on-database-on-template-clone)) plus `S3ArchiveStore` for activated DBs.

### Real-Code Verification / Constraints
- Verified `LifecycleJournal.php:320` omits `WITH (FORCE)` and lines `408–410` mandate `ExportRef` before any DROP — directly driving **`PR-T2`** (`P0.2`) to add `dropUnactivated()` with `pg_prepared_xacts`/slots/subs pre-checks and `WITH (FORCE)`.
- Verified `cp_provisioning_sagas.template_version` aligns as `integer` (`unsignedInteger` matching `tenant_pg_templates.version`), and `cp_accounts.is_sim_resource` flags simulator accounts for the 4-factor `TestResourceGuard`.

### Rejected Alternatives
- *Resuming/patching half-seeded databases in place:* Leaves subtle partial grants, missing drives/spaces, or corrupt sequences.
- *Plain `DROP DATABASE` without `WITH (FORCE)` and pre-checks:* Hangs or fails when lingering connections remain after crash, or corrupts replication state if a slot exists.
- *Separate dev-only fixture scripts bypassing `ProvisionAccountCommand`:* Diverges from real `flex1.ru` production provisioning and hides saga bugs until launch.

### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`Provisioning`), `tools/bin/provision-sim`, upstream `axiomasoft/tenant-postgres` (`PR-T2`), all Plane 2 cells' initial seeders.
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.2`), [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.4`, `P2.8`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.1`, `P10.2`).
