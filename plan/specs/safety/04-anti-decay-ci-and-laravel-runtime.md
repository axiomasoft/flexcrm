# S05.4 — Anti-Decay CI, Laravel Runtime Discipline, Docker & Release Harness

> **Parent Hub:** [`S05-safety-invariants-quotas-and-upstream-prs.md`](../S05-safety-invariants-quotas-and-upstream-prs.md) · **Related ADRs:** [`ADR-001`, `ADR-003..ADR-010`](../../decisions/01-chassis-packages-corex.md) · **Related Slices:** [`safety/01` Core & Tenancy](01-core-and-tenancy-invariants.md) · [`safety/03` Upstream PRs](03-upstream-packages-pr-blueprint.md)
> **Scope:** Complete production runtime discipline for Laravel `>=13.44` / PHP `8.6` / Laravel Reverb / Queues / Migrations, single 4-factor conjunctive multi-DB `TestResourceGuard`, 12-step `tools/bin/gate` (`W1..W12`, Packman **18 gates**, canonical `V1..V8` assertion-ID registry, `S21`, Deptrac, ShipMonk, Larastan, `oasdiff`), 9 PHPStan 2.3 AST-Facts Collectors (covering `modules/verticals/*`), L0–L3 progressive agent context, 19-container `29.25 GiB` hardened root `compose.prod.yaml` (embedded Typst/LO in `office-files-worker`, ClamAV `3584M`) + BuildKit OCI SPDX SBOM/SLSA v1, and the 6-block child-process `flexcrm-acceptance.sh` release harness.

---

## 1. Laravel `>=13.44`, PHP `8.6`, Reverb, Queue & Migration Runtime Discipline

### 1.1 Deterministic Laravel Boot & PHP `8.6` Safety Rules

| Runtime Axis | Frozen Canonical Rule | Enforcement / Gate |
|---|---|---|
| **PHP & Laravel Floor** | PHP `^8.6` in all 5 `apps/*`, `billium`, `controllm` (`>=8.4 <8.7` in shared Axioma packages); **Laravel `^13.44`** (upgraded from `^13.8` for PHP 8.6 GA, `lockForNoKeyUpdate()`, Supervisor OOM exit `134`). Required extensions: `pdo_pgsql`, `pgsql`, `bcmath`, `sodium`, `zip`, `xmlreader`, `libxml`, `mbstring`, `zlib`, `intl`, `gd`, `exif`, `sockets`, `pcntl`. | `composer check-platform-reqs`, `B02_PHP_RUNTIME_INVARIANTS` |
| **Zero Auto-Discovery (`W2`)** | Every `apps/*/composer.json` sets `"extra": {"laravel": {"dont-discover": ["*"]}}`; `bootstrap/providers.php` registers providers explicitly in deterministic order; `Service::configure()` sets `withEvents(discover: false)`, `cache.serializable_classes = false` (blocks `APP_KEY` RCE), and `TRUSTED_PROXY=local` (RFC1918/loopback CIDR only, never `*`). | `W2` (`static-arch/run.php`), `BootTest` |
| **PHP 8.6 Driver & `#[\NoDiscard]` (`W5`)** | Use `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true` exclusively (deprecated `PDO::PGSQL_*` banned); consume all `#[\NoDiscard]` returns (`WireClient::call()`, `flock()` in `init-storage.php`). | `W5` (PHPStan 2.3), `B02` |
| **Process Model & Poison Safety** | PHP-FPM + Nginx (`SIGQUIT`, `pm.max_requests = 1` for tenant poison isolation); CLI workers (`SIGTERM`, `SafeTenantRuntime` exits `75` on `RuntimePoisoned`/open-TX leak, Supervisor respawns). **Octane / Swoole / RoadRunner / PHP Fibers BANNED in MVP** (`SafeTenantRuntime` throws `ConcurrentEntry`). | `FM-02`, `DockerHardeningSmokeTest` |
| **Thin ServiceProviders (`W8`)** | Every `<Module>ServiceProvider` strictly `<= 80 LOC`; zero business logic in `boot()`/`register()`; zero DB/network I/O during boot; bind SPIs in DI container (never closures inside `config/*.php`, preserving `config:cache`). | `W8` (`ProviderSizeGate`), `BootTest` |
| **Composer Path Roots & Private Fetch (`L3-27`, `L1-33`)** | Zero root Laravel/`artisan`; `apps/<cell>/composer.json` resolves path-repos from each cell's registered module inventory strictly across `../../packages/*`, `../../modules/<cell>/*`, **`../../modules/verticals/*`** (e.g. `modules/verticals/Construction` for `apps/crm-core`, `L3-27`), and BFS-closed allowed private packages (explicit SemVer in `options.versions`, NEVER `'dev-main'`). Never run `composer update --lock`. `fetch-private` enforces 5 fail-closed checks (path-traversal/symlink escape, missing commit without `--allow-remote-fallback`, dirty source `--strict-clean-source`, wrong `HEAD`/dirty checkout in `--check`, `(subdir, package_name)` parity). | `W1`, `fetch-private --check`, ShipMonk `1.8.4` |

### 1.2 Laravel Migrations & `S21` Vendor Migration Governance (`L1-33`)

- **Standard Laravel PHP Migrations:** All schema DDL lives in `database/migrations/YYYY_MM_DD_HHMMSS_*.php` (`Illuminate\Database\Migrations\Migration`), combining `Schema::create()` with `DB::unprepared()` for PostgreSQL 19 command-specific `ENABLE + FORCE ROW LEVEL SECURITY`, InitPlan policies (`= ANY((SELECT ...)::uuid[])`), triggers, `EXCLUDE USING gist`, `ext.ltree`, `halfvec(1024)` HNSW, and single-TX `SECURITY DEFINER` routines.
- **`S21` Zero Vendor Migration Leaks (`L1-33`):** `RuntimeServiceProvider::register()` AND `$this->app->booting(...)` force `config()->set('packman.schema.auto_load_migrations', false)`. After upstream `P0.1` (`tariffler` × 3 providers) and `P0.4` (`vaulter-ai` × 2 providers), `VendorMigrationLeakTest` boots every cell, derives monitored package directories from the frozen Composer inventory, and asserts **`0` paths matching `vendor/axiomasoft/*`, `vendor/knowkit/*`, `vendor/agentools/*`, or `.private/*`** in `app('migrator')->paths()`.
- **4-Factor `down()` Guard (Forward-Only Wrappers):** Destructive `down()` in clean-install test migrations requires ALL 4 conjunctive factors simultaneously: (1) `OwnerAdmission` capability flag, (2) `*_DB_DISPOSABLE=1`, (3) `current_database() === '<prefix>_clean_' . $TEST_RUN_ID`, (4) `pg_catalog.shobj_description(oid, 'pg_database') === '<prefix>-test-run:' . $TEST_RUN_ID`.
- **Single ACL Source of Truth (`L4-25`):** `tools/bin/db grants` and `tools/bin/db matrix` read the exact same ACL declaration (critical for `Billium` `RuntimeGrants` & `REVOKE ALL` on `billium_feed_bootstrap_pin_auth`), allocated against **one single guarded DB run ID** and verified idempotently across `2x` consecutive `db grants` runs followed by `db verify --catalog=<file>`.

### 1.3 Queues, Redis 7 Stores & Laravel Reverb Runtime Discipline (`L1-21`, `L1-23`, `L3-31`)

- **3 Strictly Separated Redis 7 Stores (`--appendonly yes --appendfsync everysec --maxmemory-policy noeviction`):**
  1. `cache.default` (DB 0, listed in `tenant.cache_stores`, tenant-prefixed; `cache:clear` never touches sessions).
  2. `central` (DB 1, listed in `tenant.central_cache_stores`, **`count === 1`** asserted at boot by `TenantQueueRegistrar.php:119`).
  3. **`session.store => 'flexcrm_session'`** (explicit named cache store on Redis **DB 2** with prefix **`sess:`**, `L1-21`; `file` sessions on `tmpfs` banned; `noeviction` mandatory to protect `Schedule::alwaysOnOneServer()` mutexes).
- **Queue & Worker Invariants (`TenantQueueRegistrar.php:99-105`):**
  - `queue.connections.database.after_commit === false` and `queue.connections.sync.after_commit === false` (fail-closed boot check).
  - `queue.failed.database === 'central'`.
  - Every tenant-scoped job wraps `QueueContextBoundary` and registers in `QueueRegistry` with HMAC-SHA256-signed scalar-only payloads (`<= 64` keys, `<= 16 KiB` — **0 serialized Eloquent models**).
  - Before every dequeued job, `ConnectionHygiene::resetAll()` runs `RESET ALL` + `pg_advisory_unlock_all()`; if `transactionLevel() > 0` on root exit -> `RuntimePoisoned` + `exit(75)`.
  - Worker/scheduler liveness verified via `php artisan runtime:progress-check <role>` (`ProgressHeartbeat`); HTTP cells expose `/up` and `/ready` (`integration.consumer_diagnostics_v1()`).
- **Laravel Reverb (`apps/comms-social`, `:8081`):** `REVERB_SCALING_ENABLED=true`, Redis 7 pub/sub, `ext-uv`, `ulimit nofile: 65536`; `REVERB_APP_SECRET` mounted **solely** in `apps/comms-social`; explicit **`/broadcasting/user-auth`** (`pusher:signin` binding server-derived user key before any protected subscription) registered alongside `/broadcasting/auth` & `/api/v1/realtime/auth` (`L1-23`); wired behind `Chatom\Realtime\Contracts\BroadcastDriver` + `BroadcastWakeup`; BOTH pre-ACK intent tables (`comms.msg_realtime_publish_intents` and `audit.ntf_realtime_delivery_intents`) enforce the exact 2-column key **`UNIQUE(source_event_id, recipient_id)`** (`L3-31`, mutually exclusive `deliver`/`clear`, zero HTTP `UPDATE`/`DELETE`) with `acl_version` late-intent fencing (`L3-12`); single canonical channel builder `chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}` & `private-acc.{account_hex}.*`; Centrifugo `>= 6.9` remains trigger-gated solely for `> 200` concurrent non-WS SSE streams.

### 1.4 Single 4-Factor Conjunctive Multi-DB `TestResourceGuard` (`P11.2`, `L3-10`, `L4-09`)

Because PG 19 `CREATE DATABASE ... TEMPLATE` does **not** copy `COMMENT ON DATABASE` (`pg_shdescription`), `datacl`, or `ALTER DATABASE SET`, `TestResourceGuard` enforces **ONE identical 4-factor conjunctive (`AND`) shared ownership predicate across EVERY destructive entry point** (`migrate:fresh`, `TRUNCATE`, `DROP DATABASE`, `provision-sim teardown`, `test-reaper`, flows, and manifests — **ZERO `is_sim_resource` OR-bypass**!):

1. **Layer 1 (Unit Network Isolation):** `phpunit-unit.xml` pins `DB_HOST=127.0.0.1`, `DB_PORT=1`, `REDIS_HOST=127.0.0.1`, `REDIS_PORT=1`, bans `DB_URL`/`REDIS_URL`/cached config, and isolates storage into `runs/<TEST_RUN_ID>`.
2. **Layer 2 (Post-Clone Tagging & Shared 4-Factor Conjunctive Exit-99 Ownership Predicate):** Every test/sim run generates `TEST_RUN_ID` (`<8hex>` from UUIDv7) and pins disposable tenant sim/test DB names to ONE canonical regex **`^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$`** (control/template harness DBs use the same `TEST_RUN_ID`-tagged ownership comment under `GuardedPostgresProvisioner`). `GuardedPostgresProvisioner` executes `COMMENT ON DATABASE "<db>" IS 'flexcrm-test-run:<id>:kind=<cp|template|account>:pid=<pid>';` immediately after `CREATE DATABASE` (outside TX) and appends the DB name to `/tmp/flexcrm-test-runs/<id>.ndjson` with `fsync`. Before ANY `migrate:fresh`, `TRUNCATE`, or `DROP DATABASE`, the shared ownership predicate `assertOwnedDestructiveTarget()` MUST verify **ALL 4 factors simultaneously (`AND`)**:
   - **Factor 1:** `APP_ENV === 'testing'` *(hard-banned in `local`, `staging`, `production`, or unset `APP_ENV`!)*
   - **Factor 2:** Target DB name matches single canonical regex **`^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$`** (or run-scoped `flexcrm_test_<TEST_RUN_ID>_(cp|tpl_v[0-9]+)` harness DB)
   - **Factor 3:** Independently verified physical `pg_catalog.shobj_description(oid, 'pg_database')` matches `flexcrm-test-run:<TEST_RUN_ID>:*` *(NO `is_sim_resource` bypass!)*
   - **Factor 4:** Target DB host matches the single allowlist environment variable **`FLEXCRM_TEST_ALLOWED_DB_HOSTS`**.
   - **Explicit Per-Entrypoint CLI Confirmation vs Dead-PID Reaper Rule (`L3-10`):**
     - **Interactive / CLI entrypoints (`provision-sim teardown`, migration `down()`):** require ALL 4 shared ownership factors **PLUS** explicit per-entrypoint confirmation (`--confirm-db=<exact_db_name>` or `FLEXCRM_CONFIRM_DESTRUCTIVE_DB === <exact_db_name>`), never substituting confirmation for any of Factors 1–4.
     - **Automated crash-safe reaper (`tools/bin/test-reaper --older-than=120m`):** enforces Factors 1, 2, 4 + verified physical `pg_shdescription LIKE 'flexcrm-test-run:%:pid=%'` + **verified dead PID / terminated CI job AND age `> 120m`** (never dropping a live PID's DB and never accepting `is_sim_resource` as a bypass!).
   - Failing ANY required factor throws `UnsafeDatabaseTargetException` and exits with code **`99`** before sending destructive SQL. `TestResourceGuardNegativeTest` independently removes each factor one at a time and asserts exit `99`. Template teardown runs `ALTER DATABASE "<tpl>" IS_TEMPLATE false` + `DROP DATABASE "<tpl>" WITH (FORCE)`.
3. **Layer 3 (Crash-Safe Lifecycle Traps):** `register_shutdown_function`, `SIGINT`/`SIGTERM` handlers, and `trap cleanup EXIT` trigger bounded cleanup under the exact same shared ownership predicate, backed by `tools/bin/test-reaper --older-than=120m` for orphaned dead-PID runs.

---

## 2. 12-Step Anti-Decay `tools/bin/gate`, `W1..W12`, Packman 18 Gates, Canonical `V1..V8` & Deptrac

```mermaid
flowchart LR
    S1["1. Preflight + S21 + AST SHA\n(5s / 5s)"]
    S2["2. W1..W12 + Packman 18 Gates\n+ ProviderSize + Kahn DAG (8s / 12s)"]
    S3["3. ShipMonk 1.8.4\n(6s / 15s)"]
    S4["4. Deptrac 3.0\nVert + Horiz (18s / 45s)"]
    S5["5. PHPStan 2.3 + Larastan\n+ 9 Collectors (45s / 130s)"]
    S6["6. Opis Schema +\nPinned oasdiff (10s / 18s)"]
    S7["7. static-arch/run.php\n+ docs-check (8s / 12s)"]
    S8["8. Unit Tests\n127.0.0.1:1 (20s / 45s)"]
    S9["9. PG 19 db verify\nCanonical V1..V8 x 3 (25s / 40s)"]
    S10["10. db matrix 4x4 +\nRLS + Provisioning (95s / 220s)"]
    S11["11. Acceptance Harness\n+ Fault F01..F15 (60s / 240s)"]
    S12["12. Docker Lint + OCI SBOM\n+ SLSA v1 + release-admit (30s / 180s)"]
    OK["GREEN Signed Evidence\n(PR-Fast: 5.50m / Full: 16.03m)"]

    S1 --> S2 --> S3 --> S4 --> S5 --> S6 --> S7 --> S8 --> S9 --> S10 --> S11 --> S12 --> OK
```

**Fail-Closed `tools/bin/impact` Rule (`L3-27`):** Computes affected cells from `git diff --name-only "$BASE_SHA..$CANDIDATE_SHA"` + `composer.json` + `service.json` + `ast-facts` resolved across each cell's registered module roots (**including `modules/verticals/*`** for `apps/crm-core`). Automatically escalates to `--mode=full` (`16.03 min`) whenever `packages/*`, `contracts/_shared/*`, `tools/*`, `docker/*`, `architecture/schemas/*`, or root manifests change, when `ast-facts` SHA freshness fails, or when `impact` exits non-zero.

### 2.1 Static Anti-Decay Gate Catalog (`W1 .. W12`, `S21` & Packman 18 Gates)

| Gate | Scope | Fail-Closed Invariant Checked | Executor Tool |
|---|---|---|---|
| **W1** | Monorepo Topology | 0 root Laravel/`artisan`; ban `app/Modules/**`; 0 `axiomasoft/corex*` in `apps/*/composer.json` (while permitting exact `"conflict": {"axiomasoft/corex": "*"}` / `"conflict": {"axiomasoft/commerz-subscriptions": "*"}`, `L4-14`); valid `service.json` across 5 cells | `tools/bin/workspace check` |
| **W2** | Laravel 13.44 Boot | `extra.laravel.dont-discover: ["*"]` in all 5 `apps/*`; `withEvents(discover: false)`; `cache.serializable_classes = false` | `tools/tests/static-arch/run.php` |
| **W3** | Product-Neutral Chassis | 0 domain logic & 0 product/vertical literals (`flexcrm`, `edufy`, `school_id`, `construction`, `smeta`, `ks2`, `402-fz`) in `packages/*` & upstream repos via explicit 3-outcome scanner (0 bare `! grep` under `set -e`) | `ChassisProductLiteralTest`, Packman **18-gate** `ZeroLeakageGate` (`L1-38`) |
| **W4** | Zero TX I/O (`S04`) | 0 `WireClient`, HTTP, S3, ClamAV, Redis pub/sub calls inside `DB::transaction()` / `TenantSqlTransaction::run()` | PHPStan `CallEdgeCollector` + Runtime Guard |
| **W5** | PHP 8.6 Safety | Mandatory consumption of `#[\NoDiscard]` (`WireReceipt`, `flock()`); ban deprecated `PDO::PGSQL_*` (require `Pdo\Pgsql::ATTR_DISABLE_PREPARES`) | PHPStan 2.3 |
| **W6** | Vendor Encapsulation | `Tariffler\*`, `AzGuard\*`, `Vaulter\*`, `Billium\*`, `Commerz\*`, `Chatom\*`, `SocKit\*`, `KnowKit\*`, `AgenTools\*`, `Proxyma\*`, `Illuminate\Database\Eloquent\*` permitted ONLY in `Infrastructure/` | Deptrac 3.0 `tools/deptrac/layers.yaml` |
| **W7** | Contracts & `oasdiff` | Opis JSON Schema 2.6 validation (no external `$ref` SSRF) + pinned `oasdiff breaking --fail-on ERR` comparing against separately approved immutable N−1 baseline contracts (`jq -e` asserting `.base_operations > 0`, `.compared_operations > 0`, `.breaking == 0`, `.errors == 0`, `L4-26`) | `tools/bin/contracts compat --base-dir` |
| **W8** | Providers, DAG & Deps | `<Module>ServiceProvider <= 80 LOC` (`ProviderSizeGate`); acyclic module `composer.json` require graph (Kahn DAG); 0 shadow/unused/dev-in-prod dependencies | `static-arch/run.php` + ShipMonk `1.8.4` |
| **W9** | MCP Boundary | 0 `tenantId`/`accountId`/`companyId`/`actorId`/`activeRoleId`/`scope`/`grants`/`hostScopeHash` (case-normalized after local `$ref` resolution) & 0 `float` in MCP tool DTOs/schemas | `McpToolBindingCollector` |
| **W10** | Authz & Tariff | 100% mutating REST/Wire/MCP handlers enforce `AzGuard` strictly outside host write TX (`inside_tx_closure === false`, using Tx0 `BEGIN READ ONLY` or AzGuard joint write root) and valid `Tariffler` keys (or explicit `#[PublicEndpoint]`/`#[SystemInternalOnly]`) | `AzGuardPermissionCollector` + `TariffGateCollector` |
| **W11** | Schema Ownership | Eloquent/`DB::table()` accesses only tables owned by its module's PG schema; `noImplicitQueryBuilderCall: true` | `EloquentTableAccessCollector` + Larastan `3.13.0` |
| **W12** | Cross-Module TX & RLS (`L3-11`) | 0 unauthorized cross-module `DB::transaction()` (`LocalPortTransactionGuard`, narrow `#[InTransactionPort]` allowlist `MeetingPairService`, **0 raw vertical cross-table DML exceptions** — `Construction` Joint Claim invokes narrow `SECURITY DEFINER` **`ai_pxm.claim_send_locked_v1(...)`** behind an owner-neutral interface!); 0 tenant `CREATE TABLE` without command-specific `ENABLE + FORCE RLS` & InitPlan | `CallEdgeCollector` + `RlsMigrationCollector` |
| **S21** | Vendor Migrations (`L1-33`, `L1-38`) | `packman.schema.auto_load_migrations === false`; **0 paths matching `vendor/axiomasoft/*`, `vendor/knowkit/*`, `vendor/agentools/*`, or `.private/*`** in `app('migrator')->paths()` + Packman **18-gate** `MigrationLoadingGate` | `VendorMigrationLeakTest`, Packman 18-gate profile |

### 2.2 Canonical PostgreSQL 19 3-Target Registry (`tools/bin/db verify V1..V8` & `db matrix`, `L3-40`, `L3-41`)

> **Single Canonical `V1..V8` Assertion Registry (`L3-40`):** Every simulator manifest (`flexcrm-scenario-manifest.json`), `tools/bin/db verify --catalog=<file>` run, and release receipt MUST bind BOTH the gate label (`V1..V8`) AND its canonical machine-readable `assertion_id` below — eliminating any label-to-property drift!

| Gate | Canonical `assertion_id` | PG 19 System-Catalog / Active Audit Invariant | `flexcrm_control` | `template_flexcrm_vN` | Cloned `acc_<hex>` |
|---|---|---|---|---|---|
| **V1** | `v1_cluster_roles` | **28 Cluster Roles & Hardening:** 0 `SUPERUSER`/`BYPASSRLS`/`CREATEROLE` on 25 cell roles; `BYPASSRLS` strictly restricted to `('org_tree_reader', 'flexcrm_archiver', 'flexcrm_replicator')`; SCRAM-SHA-256; role-level `statement_timeout`/`lock_timeout`/`idle_in_transaction_session_timeout`; `REVOKE TRUNCATE`; no write privs on `public.tenant_binding`; dual `ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner` **AND `FOR ROLE <cell>_migrator`** for `flexcrm_archiver`/`flexcrm_replicator`; 0 HTTP `UPDATE`/`DELETE` on `comms.msg_realtime_publish_intents` & `msg_omnichannel_delivery_log`; 0 direct runtime/worker `UPDATE`/`DELETE` on `files.doc_legal_holds`; 0 direct worker `INSERT`/`UPDATE`/`DELETE` on `tasks.sys_wakeups` (`L2-19`, `L2-22`, `L2-26`, `L2-36`, `L2-37`) | Pass | Pass | Pass |
| **V2** | `v2_db_datacl_template` | **DB `datacl` & Template Lock:** `PUBLIC` stripped of `CONNECT`/`TEMP`; `CONNECT` granted only to plane roles; active `template_flexcrm_vN` uses `datistemplate = true` + `REVOKE CONNECT FROM PUBLIC; GRANT CONNECT TO <mgmt_role>` (preserving live `TemplateIntegrityVerifier`, NEVER `ALLOW_CONNECTIONS=false`!) | `cp_*` only | `datistemplate=true` + mgmt-only `CONNECT` | Plane 2 roles only |
| **V3** | `v3_public_marker_fk_locks` | **`public` Cleanliness, Template Marker Cardinality, Zero Cross-Schema FKs & Transaction-Only Locks (`L2-03`, `L2-38`, `L3-41`):** `public` catalog audit + 0 cross-schema `pg_constraint (contype='f')` + static `NoSessionAdvisoryLockRule` + instrumented `pg_try_advisory_xact_lock` + post-commit same-backend `SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()` == 0 + 0 idle-runtime/worker advisory locks (explicitly allowing `Tenant\Postgres\RecoveryOperator` dedicated management connection per `L2-38`). **Exact `public.tenant_binding` cardinality (`L2-03`, `L3-41`):** `MarkerWriter.php:42` updates 1 pre-seeded template marker row in-place with the opaque `PendingPool.php:90` `pg:<uuid>` `resource_ref` (NEVER synthesized `account:<uuid>`!). | `0` tables/functions in `public` | Strictly `public.tenant_binding` (**exact cardinality = `1` trusted template marker row**: `owner_id='tenant-postgres'`, `resource_ref='template:template_flexcrm_vN'`) | Strictly `public.tenant_binding` (**`1` account-bound row**: `owner_id='tenant-postgres'`, opaque `resource_ref='pg:<uuid>'` matching signed route) |
| **V4** | `v4_rls_posture_tx_io` | **Manifest-Driven RLS Posture (`data-ownership.json`, `pg_class`) & Zero TX I/O (`L1-06`, `L2-30`, `L2-32`, `L2-36`, `L2-38`):** Driven from `data-ownership.json` rejecting ANY missing or undeclared table! `relrowsecurity = true AND relforcerowsecurity = true` on all tenant business tables (incl. ALL 17 physical `cns_*`); **152 production `billing.billium_*`** tables (`58 A + 60 B + 5 C + 1 D1 + 3 D2a + 2 D2b + 20 D3 + 3 D4`) `ENABLE` without `FORCE` (`rls-exceptions.json`); `social.sck_*` capability-versioned by `rls_mode` (post-`P0.6` FlexCRM host `rls_mode = 'enforced'` asserts **`relrowsecurity AND relforcerowsecurity`** on `social.sck_*`!). Runtime zero-IO-inside-TX interceptor enforced on all tenant request paths (preserving `RecoveryOperator` management fence, `L2-38`). | All except 152 `Billium` `ENABLE`-only allowlist | 100% expected tenant tables (incl. `sck_*` under `rls_mode='enforced'`; excl. `org_tree_meta`/`org_entitlement_cache`) | 100% expected tenant tables (matching `data-ownership.json` & `rls_mode='enforced'`) |
| **V5** | `v5_rls_policies_initplan` | **Command-Specific Policies, InitPlan & Leading Indexes (`pg_policies`, `L2-01`, `L2-06`, `L2-07`, `L2-08`, `L2-35`):** 0 `USING (true)` write policies; command-specific `FOR SELECT` (visible set) vs `FOR INSERT`/`UPDATE`/`DELETE` (active company — never `FOR ALL` with visible-set `USING`!); scalar cast outside subquery `= ANY((SELECT ...)::uuid[])`; `company_id`-leading PK/UNIQUE/B-tree indexes; positive-allowlist fail-closed `cns_subcontractor_viewer` `RESTRICTIVE` policies across ALL 17 physical `cns_*` tables failing closed on `NULL`, empty, OR unknown non-empty `flexcrm.active_role_slug` | Pass | Pass | Pass |
| **V6** | `v6_db_matrix_cross_schema` | **Live `db matrix` (4×4 Cross-Schema Probe) & Effective Cross-Cell ACL Audit (`L2-10`, `L2-36`, `L3-11`):** Catalog `has_table_privilege`/`has_schema_privilege` audit + active `SELECT`/`INSERT`/`UPDATE`/`DELETE`/`TRUNCATE`/DDL under every `*_runtime`/`*_worker` LOGIN role against all foreign schemas -> `100%` SQLSTATE `42501`. Cross-schema atomic ops (9-arg `access.init_tenant_tx_ctx_v1`, 8-arg `access.verify_epoch_fence_v1`, 4-arg `numeric(38,0)` `access.consume_{entity,account}_quota_v1`, and **`ai_pxm.claim_send_locked_v1`** for Construction Joint Claim) execute strictly via narrowly granted `SECURITY DEFINER` routines with **0 direct foreign-table DML grants**! | `cp_runtime` isolation | Verified in mgmt window | 4×4 Plane 2 matrix + read-only `public.tenant_binding` + `ai_pxm.claim_send_locked_v1` positive/negative test |
| **V7** | `v7_secdef_search_path` | **`SECURITY DEFINER` Token-Validated `search_path` (`pg_proc`, `L2-36`):** Every token of `p.proconfig`'s `search_path` for every non-system `p.prosecdef = true` pins `pg_catalog` FIRST, `pg_temp` LAST, and **EVERY middle token validated against the closed trusted schema allowlist** (accepting Billium's `pg_catalog, pg_temp` AND host `pg_catalog, <trusted_schema>, ..., pg_temp`; NEVER `public` or unknown schemas!) AND `NOT has_function_privilege('public', oid, 'EXECUTE')` | `0` violations | `0` violations | `0` violations |
| **V8** | `v8_views_hygiene_digest` | **Views, PG 19 Hygiene & Deterministic `schema_digest` (`L2-36`):** Every `VIEW` (`relkind='v'`) has `'security_invoker=true' = ANY(reloptions)`; `0` `MATERIALIZED VIEW` (`relkind='m'`); `0` `float`/`real`/`double precision`/`citext`; `0` `btree_gist` indexes on `inet`/`cidr`; `0` `DEFAULT` partitions on `RANGE` tables; `schema_digest` hashes relations, columns, constraints, policies, **standalone indexes, function bodies, and triggers** | `0` violations | `0` violations | `0` violations |

### 2.3 Clean Architecture 0-Baseline Deptrac 3.0 & Packman 18-Gate Profile (`L1-38`)

- **Vertical (`tools/deptrac/layers.yaml`, `skip_violations: {}`):**
  - `Contracts -> []` (strictly pure interfaces, scalar/readonly DTOs, exceptions — zero `Domain`, `packages/*`, or vendor imports).
  - `Domain -> [Contracts, ChassisKernel]`
  - `Application -> [Domain, Contracts, ChassisKernel]`
  - `Infrastructure -> [Application, Domain, Contracts, ChassisKernel, ChassisRuntimeWireOutbox, VendorDomainPackages]`
  - `Presentation -> [Application, Domain, Contracts, Infrastructure, ChassisKernel]`
- **Horizontal Acyclic DAG (`tools/deptrac/modules-crm-core.yaml`, `skip_violations: {}`):**
  - `Org -> Access -> Crm -> {Tasks, Commerce} -> OfficeOps -> VerticalHost -> Vertical_<Name>_Internal` (each vertical gets a generated isolated layer -> **0 vertical-to-vertical imports**, **0 imports of sibling `*_Internal`**).
- **Reused Built-In Packman PHPStan Rules & 18-Gate Profile (`L1-38`):** Include `vendor/axiomasoft/packman-modules/extension.neon` (9 rules: `NoSetWithoutLocalRule`, `NoSessionAdvisoryLockRule`, `NoListenNotifyRule`, `NoTempTableRule`, `NoSqlPrepareRule`, `NoEvalRule`, `NoForeignPrefixSqlRule`, `NoFsOutsideModuleRule`, `NoDirectSystemTableWriteRule`) and enforce Packman's full **18-gate profile** (16 built-in gates + #17 `MigrationLoadingGate` + #18 `ZeroLeakageGate`, asserting exact executed gate IDs in qualification receipts).

---

## 3. Nine PHPStan 2.3 AST-Facts Collectors & L0–L3 Agent Context

### 3.1 All 9 PHPStan 2.3 Collectors (`tools/phpstan/ast-facts.neon`, `L3-27`)

All 9 collectors implement `PHPStan\Collectors\Collector<TNode, TValue>` returning IPC-safe scalars/arrays, aggregated in the main process by `ExportAstFactsRule implements Rule<CollectedDataNode>` into `architecture/generated/ast-facts/<cell>.json` (`schema_version: "flexcrm.ast-facts.v2"`) via `AstFactsErrorFormatter`. Any analysis error or `W9..W12` violation switches output to `TableErrorFormatter`, marks `coverage.status = "partial"`, and exits `1` without corrupting the JSON artifact. **Freshness Root Resolution (`L3-27`):** Step 1 resolves source roots dynamically from each cell's registered module manifest (covering `apps/<cell>`, `modules/<cell>/*`, AND **`modules/verticals/*`** for `apps/crm-core`) and hashes sorted `(relative_path, git_blob_sha)` from `git ls-tree -r HEAD <resolved_roots>` in **`< 15 ms`** without booting PHPStan — guaranteeing that a Construction-only change under `modules/verticals/Construction` invalidates `crm-core` AST facts and runs vertical isolation gates.

| # | Collector Class | Origin | Collected Fact / Fail-Closed Enforcement |
|---:|---|---|---|
| 1 | `WireHandlerBindingCollector` | Edufy Base | Maps signed Wire routes/handlers to `contracts/` operations (`W7`) |
| 2 | `ContainerPortBindingCollector` | Edufy Base | Tracks live vs `Unavailable*` DI bindings for `evidence_tier` & orphan-stub checks |
| 3 | `EloquentTableAccessCollector` | Edufy Base | Extracts Eloquent `#[Table]`/`$table` & `DB::table()` calls -> enforces schema ownership (`W11`) |
| 4 | `CallEdgeCollector` | Edufy Base | Detects `DB::transaction()` closures, `WireClient`/IO edges (`W4`), `StateMachine::fire` (`#2`), cross-module TX (`W12`) |
| 5 | `CapabilityUseCollector` | Edufy Base | Tracks declared capability usage across controllers, jobs, and handlers |
| 6 | `McpToolBindingCollector` | **FlexCRM New** | Recursively inspects MCP tool input DTOs (case-normalized after `$ref` resolution) -> **fails `W9`** on `/^(tenant\|account\|company\|actor\|active_?role)_?id$/i`, `scope`, `grants`, `hostScopeHash`, or `float` |
| 7 | `TariffGateCollector` | **FlexCRM New** | Inspects `#[RequiresEntitlement]` & `TariffGatePort` -> **fails `W10`** if any `billable: true` contract lacks a valid registry key |
| 8 | `AzGuardPermissionCollector` | **FlexCRM New** | Inspects `#[RequiresPermission]` & `AzGuardPort::authorize()` -> **fails `W10`** if any mutating REST/Wire/MCP handler lacks authz OR sets `inside_tx_closure === true` (static `authority_transaction` ban) |
| 9 | `RlsMigrationCollector` | **FlexCRM New** | Inspects `*/database/migrations/*.php` -> **fails `W12`** if any created tenant table omits command-specific `ENABLE + FORCE RLS` (outside allowlist) or omits `(SELECT ... current_setting` InitPlan with outer cast |

### 3.2 Progressive L0–L3 Agent Context (`S15`, `P17.1` Cure)

- **L0 (`AGENTS.md`, `<= 2 KB`):** Directory map, 1-line `S00..S18`/`S21` invariants, and exact `ctx`/`gate` commands.
- **L1 (`tools/bin/ctx locate <symbol|route|table|module>`, `1–2.5 KB`, `< 40 ms`):** Instant lookup over `ast-facts/<cell>.json` + `service.json`.
- **L2 (`tools/bin/ctx slice <Module> --compact`, hard cap `5–12 KB`, `< 150 ms`):** Ranked by 5 `evidence_tier` levels (zero Laravel/PHPStan startup): (1) `tier1_ast_fact`, (2) `tier2_contract_schema`, (3) `tier3_manifest_policy`, (4) `tier4_test_invariant`, (5) `tier5_doc_adr` (truncated first at `12,288` bytes).
- **L3 (Targeted Reads):** Direct file reads from `PX.Y` Section 1 (`Minimal Starting Reads`) or L1/L2 pointers.
- **Drift Gate (`tools/bin/docs-check`):** Rejects stale strings (`php8.4`, `artisan test`, hardcoded `/home/...`, `minio/minio`, `dev-main`).

---

## 4. Hardened 19-Container Root `compose.prod.yaml` (`29.25 GiB`) & OCI Supply Chain (`L3-42`, `L4-30`)

### 4.1 Complete 19-Container Memory Budget (Single Root `compose.prod.yaml`, `32–64 GiB` Host)

One canonical production manifest lives at root **`compose.prod.yaml`** (`L4-30`, zero split `docker/compose.prod.yaml`). Document rendering (**Typst + hardened LibreOffice `>= 26.2.7`**) is **embedded as bounded worker subprocesses inside `office-files-worker`** governed by ONE shared admission limit (**`3` PHP workers × `256M` = `768M` + `2` concurrent Typst/LO children × `384M` = `768M` + `256M` OS overhead = `1792M` exact ceiling** — **ZERO standalone `pdf-renderer` container**, `L3-42`), and **`clamav` is strictly capped at `3584M`**. Every PHP container adheres to `ceil64(pm_max_children * php_memory_mb + 256M)` (with `office-files-worker` explicitly governed by its shared PHP + renderer admission budget), `pull_policy: never`, `read_only: true`, `cap_drop: [ALL]`, `security_opt: ["no-new-privileges:true"]`, `opcache.file_cache_read_only=1`, `volume.nocopy: true` + `flock` (`#[\NoDiscard]`) `init-storage.php` (`--network=none`, 0 secrets), and directory-mounted secrets `/run/secrets/<cell>:ro` (inode rotation verified by `prod-doctor`).

| # | Container Service | Stack / Port | Sizing Formula / Hardening Specifics | `mem_limit` | Stop Signal |
|---:|---|---|---|---:|---|
| 1 | `control-plane-http` | PHP 8.6 FPM + Nginx | `ceil64(8 * 128M + 256M)`, `process_control_timeout=25s` | `1280M` | `SIGQUIT` |
| 2 | `control-plane-worker` | PHP 8.6 CLI | `ceil64(2 * 256M + 256M)`, `stop_grace_period: 35s` | `768M` | `SIGTERM` |
| 3 | `crm-core-http` | PHP 8.6 FPM + Nginx | `ceil64(16 * 160M + 256M)`, `pm.max_requests=1` | `2816M` | `SIGQUIT` |
| 4 | `crm-core-worker` | PHP 8.6 CLI | `ceil64(4 * 256M + 256M)`, `SafeTenantRuntime` `exit(75)` respawn | `1280M` | `SIGTERM` |
| 5 | `office-files-http` | PHP 8.6 FPM + Nginx | `ceil64(8 * 192M + 256M)`, Nginx `location ^~ /_internal_files/` (`internal; private, no-store`) | `1792M` | `SIGQUIT` |
| 6 | **`office-files-worker`** | PHP 8.6 + Node 26 CLI | **Single shared admission limit (`L3-42`):** `3` PHP workers × `256M` (`768M`) + `2` concurrent Typst/LO children × `384M` (`768M`, bounded semaphore `max_concurrent_renderers=2`) + `256M` OS overhead = **`1792M` exact ceiling**; **`libatomic1` mandatory** (`@vaulter/editor-pro-docx`); hardened LO `>=26.2.7` (`--network none`, `MacroSecurityLevel=4`); 0 standalone `pdf-renderer` | **`1792M`** | `SIGTERM` |
| 7 | `comms-social-http` | PHP 8.6 FPM + Nginx | `ceil64(12 * 128M + 256M)` | `1792M` | `SIGQUIT` |
| 8 | `comms-social-worker` | PHP 8.6 CLI | `ceil64(4 * 192M + 256M)` | `1024M` | `SIGTERM` |
| 9 | `ai-gateway-http` | PHP 8.6 FPM + Nginx | `ceil64(12 * 192M + 256M)`, Stateless Streamable HTTP MCP (`2026-07-28`/`2025-11-25`) | `2560M` | `SIGQUIT` |
| 10 | `ai-gateway-worker` | PHP 8.6 CLI | `ceil64(4 * 256M + 256M)`, `Proxyma` egress ACL | `1280M` | `SIGTERM` |
| 11 | `vaulter-collab-hub` | Node `>=26.13.1` (`:1234/:1235`) | **`libatomic1`**, non-root, `strict_profile=true`, `RedisControlTransport` | `512M` | `SIGTERM` |
| 12 | `vaulter-sheets-runtime` | Node `>=26.13.1` (`:3100`) | **`libatomic1`**, non-root, Univer OSS 1.5.2 | `1024M` | `SIGTERM` |
| 13 | `vaulter-sheets-realtime` | Node `>=26.13.1` (`:3101`) | **`libatomic1`**, non-root, public WSS `realtime.url` + Redis control | `512M` | `SIGTERM` |
| 14 | `agent-hub` | Rust (`agenthub`) | Static binary, distroless, `bwrap --unshare-all --new-session` | `256M` | `SIGTERM` |
| 15 | `knowkit-docling` | Python 3.12 | Offline Docling + Tesseract RU/EN, disk-backed `/tmp/docling` | `2048M` | `SIGTERM` |
| 16 | **`clamav`** | ClamAV `>=1.5.5` | `1.2G` steady / `2.4G` reload peak; volume `/var/lib/clamav-data`; disk `/tmp/scans`; **NEVER mount `/etc/clamav`** (`L3-42`) | **`3584M`** | `SIGTERM` |
| 17 | `reverb` | Laravel Reverb (`:8081`) | `REVERB_SCALING_ENABLED=true`, `ext-uv`, `ulimit nofile: 65536`, owns `REVERB_APP_SECRET` | `512M` | `SIGTERM` |
| 18 | `redis` | Redis `7` | `--appendonly yes --appendfsync everysec --maxmemory-policy noeviction`, volume `/data` | `1024M` | `SIGTERM` |
| 19 | `postgres` | `pgvector/pgvector:pg19` | Mount `/var/lib/postgresql`, `PGDATA=/var/lib/postgresql/19/docker`, SCRAM-SHA-256, `log_lock_waits=on` | `4096M` | `SIGINT` |
| **TOTAL** | **19 Containers** | **10 PHP + 9 Sidecars/Infra** | **`16.00 GiB` PHP (`16,384M`) + `13.25 GiB` Sidecars/Infra (`13,568M`)** | **`29.25 GiB`** | Hardened |

### 4.2 BuildKit OCI SPDX SBOM + SLSA v1 Provenance (`S16`)

- **Canonical Build Command:** `docker buildx build --sbom=true --provenance=mode=max,version=v1 --output type=oci,dest=./artifacts/<cell>.oci.tar` (or `--push`). **CI linter strictly bans `--load`** (`FM-21`, which silently strips attestations) and bans secrets in `--build-arg`.
- **Attestation Verification:** `tools/bin/verify-oci-attestations.sh` inspects `index.json` via `jq -e` asserting BOTH attached `vnd.docker.reference.type == "attestation-manifest"` predicates per subject digest: `https://spdx.dev/Document` AND `https://slsa.dev/provenance/v1`.
- **Release Admission (`tools/bin/release-admit`):** Automatically computes closed enum `binding_mode` (`live | double | mixed | unavailable`) from runtime test telemetry (manual override forbidden) and produces SHA-256 `receipt_binding` linking `CANDIDATE_SHA`, all OCI image digests, and `evidence/*.json`. Fails closed (`exit 1`) on `binding_mode !== 'live'`, `skipped > 0`, missing SBOM/SLSA, or any 1-byte tamper (`ReleaseAdmitTamperTest`).

---

## 5. Child-Process 6-Block `flexcrm-acceptance.sh` Harness & `executor != reviewer` Release Gate

### 5.1 Hard Hygiene Rules & 6 Isolated Child Blocks (`P10.4`)

- **Zero Failure-Masking (`FM-20`, `L1-28`):** `tools/tests/flexcrm-acceptance.sh` executes a startup self-audit regex (`exit 98`) forbidding `set +e`, `php -r.*assert(`, and bare `! grep` under `set -e` (using explicit 3-outcome grep helpers). Every block executes in a strict child process: `rc=0; bash -euo pipefail "$SCRIPT_SELF" --run-block "$n" >"$OUT_DIR/block-$n.out" 2>"$OUT_DIR/block-$n.err" || rc=$?; printf '%s\n' "$rc" >"$OUT_DIR/block-$n.exit"`.
- **Unified Profile & Cryptographic Receipt Parity (`L4-21`, `L4-27`, `L4-28`):** One required environment variable **`FLEXCRM_PROFILE`** (`m1-mvp` for `P00..P07` vs `full` for `P00..P09`) propagates to every gate and is bound into every receipt. Both profiles enforce `skipped == 0`, `zero_test_scenarios == 0`, `missing_scenarios == 0`, non-null numeric `jq` measurements (never allowing `null < threshold`!), and cryptographic JUnit receipt verification through `suite --batch` (verifying `receipt_failures == 0`, `receipts_verified > 0`, `status === 'retained'`, `child_exit === 0`, and `sha256 === hash_file('sha256', junit.xml)`).

| Block | Child-Process Scope | Mandatory Verification & Astra Cross-Cutting Proofs |
|---|---|---|
| **Block 1** | **Static, Contracts, Packman 18 Gates & `S21`** | `fetch-private --check`, `W1..W12`, Packman **18 gates**, `S21` (`0` `vendor/{axiomasoft,knowkit,agentools}/*` migrations), `contracts compat --base-dir` (approved N−1 baseline + `.base_operations > 0 and .compared_operations > 0`), Deptrac 0-baseline, ShipMonk, PHPStan + 9 Collectors (`modules/verticals/*` included; `.phpstan.scanned_php_files > 0 and .phpstan.errors == 0`) |
| **Block 2** | **Clean Pin Install & PG 19 Canonical `V1..V8` (Astra Proof #1)** | Isolated clean install into fresh `mktemp -d` (`pre_install_absent: true`) + PG 19 clean install with single guarded DB run ID, `db catalog --out=<file>` + `db verify --catalog=<file>` (canonical `V1..V8` + `assertion_id` across `control`, `template` [marker cardinality = 1], `account` [cardinality = 1]) + `db matrix` 4×4 (incl. `ai_pxm.claim_send_locked_v1` & `access.verify_epoch_fence_v1`) + `2x` idempotent `db grants` (`L4-25`) |
| **Block 3** | **All 4 Provisioning Presets & RLS (`P10.1`, `L4-39`, `B06`)** | `provision-sim` ALL **4** presets (`solo_basic`, `smb_pro`, `holding_construction_ent`, **`cross_account_accountant`**), `Н1–Н4` + individual **`К1`, `К2`, `К3`, `К4-M1`, `К5`** assertions (plus **`К4-FULL`** in `full` profile) across 2 DBs + 3 holding companies, `T01..T15` direct PDO RLS negatives, `TestResourceGuardNegativeTest` (4-factor conjunctive exit `99` on each single-factor removal) |
| **Block 4** | **Fault-Injection, Concurrency & Financial Replay (Astra Proof #2, `L4-13`)** | Deterministic PG lock-barrier suite `F01..F15`, 20-conn D6 deadlock chaos (`0` deadlocks), live **`ControLLM`/`Tariffler` crash-recovery drill (M1)** + **`E2E-14` Pre-PSP Refund Freeze & Billium/Commerz crash drill (Full)**, GIST & KS-2 50-conn signing stress |
| **Block 5** | **Encrypted DMS, AI/MCP & 152-FZ/402-FZ E2E (Astra Proof #3)** | Live encrypted file lifecycle (`store -> decrypt stream_url -> 402-FZ legal_hold 423 -> delete/purge` incl. `PurgeDriveStepAction` pre-lookup `set_config` & `217h` GC) under non-owner `office_files_runtime`/`office_files_worker`, ClamAV `>=1.5.5` soak (`3584M`), 5-contour Dual-Narrowing (150 MCP tools across 20 modules), 4-layer prompt-injection corpus (`0%` bypass), 152-FZ PII fuzzer (0 raw PII in Redis), live RAG ACL revocation (`AccessResolver::evaluateMany()` + `PanelAccess::decideMany()`), `dispatch_authorized && !replayed && localCAS` |
| **Block 6** | **Benchmarks, Hardened Root `compose.prod.yaml`, OCI SBOM/SLSA v1 & `release-admit`** | `core-benchmark` cold/warm non-null numeric `p50/p95/p99`, `compose-prod-hardening.sh` on root `compose.prod.yaml` (embedded Typst/LO load-qualified in `office-files-worker`), BuildKit OCI `--sbom=true --provenance=mode=max,version=v1`, `verify-oci-attestations.sh`, `release-admit` (`binding_mode === 'live'`, `receipt_binding` verified) |

### 5.2 Immutable Multi-Repo `CANDIDATE_SHA`, `:ro` Reviewer Sandbox & 3-State Double Review (`P10.4`)

1. **Supervisor-Owned Strict `summary.json` Validator (`L4-05`, `L4-28`):** Asserts exact 20-repo inventory (incl. `.repositories.controllm` `base_sha == null` with creation lineage), 40-hex `\A[0-9a-f]{40}\z` SHAs (`dirty: false`), unique block IDs strictly `1..6` cross-checked against child exit files & evidence digests, `FLEXCRM_PROFILE` parity, non-null numeric measurements, `skipped == 0`, `zero_test_scenarios == 0`, `missing_scenarios == 0`, `receipt_failures == 0`, `receipts_verified > 0`, `sbom_spdx_verified == true`, `slsa_v1_verified == true`, `release_admit.passed == true`.
2. **Hardened `executor != reviewer` Isolation (`FM-17..FM-19`, `L4-03`, `L4-06..L4-08`, `L4-17..L4-20`):**
   - `parallel = 1` inside `flexcrm` monorepo; NUL-delimited full tree diff vs starting commit across every touched repo; multi-repo signed candidate manifest `(repo, base_sha, candidate_sha)`; zero `git commit --amend` or rebase; checkout named destination ref, assert pre-task tip, `git merge --ff-only "$CANDIDATE_SHA"`, read back tip.
   - Reviewers execute over one supervisor-built allowlisted `:ro` bundle (0 `.git`) inside Linux `bwrap --ro-bind --unshare-pid` (or Docker `--read-only --cap-drop ALL -v ...:ro`) with verified `pre_tree_sha256 === post_tree_sha256` across all touched live repos.
   - `Blocker`/`Major` findings pass through an independent `:ro` **Adversarial Verifier** over the retained bundle and **route dispositions back to the Reviewer** for final `APPROVED` receipt (never straight to merge!). Phase GREEN Auditor strictly excludes author models (`L4-19`).
3. **3-State Final Release Gate (`P10.4`) Mandatory Double Review (`L4-02`, `L4-04`, `L4-20`):**
   - **State 1:** Execute Blocks 1–6 and freeze signed evidence bundle.
   - **State 2:** Dispatch both independent reviewers on that frozen evidence (captured into supervisor-owned storage inaccessible to the executor).
   - **State 3:** Run supervisor pre-merge cryptographic signature verifier binding signer identity, author history, task, `FLEXCRM_PROFILE`, candidate, and evidence digest.
   - Both `Gemini 4 Neon` (`:ro` sandbox) AND `GPT-6.2-Astra` (`-s read-only`) sign the final `CANDIDATE_SHA` with **ZERO single-signer waivers**. If `P10.4` escalates to `gpt-6.2-astra`, the signer pair resolves dynamically from author history to require `Gemini 4 Neon` + an explicitly authorized independent third signer (rejecting self-review by Astra, `L4-04`).
