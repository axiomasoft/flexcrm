# Architectural Decision Records: Chassis, Packages, CoreX & Anti-Decay Engineering (`ADR-001` – `ADR-010`, `ADR-075`)

> **Scope:** Platform baseline topology, Packman/CoreX/FlexCMS package spine, Dual-Contour Outbox, Dual-Plane Wire RPC, PG 19 fixed 28-role security & `db verify (V1..V8)`, multi-DB test safety, Clean Architecture & TX guards, Zero-AGPL storage/supply chain, Anti-Decay CI, SOTA Multi-Agent Swarm protocol, and Cross-Provider Swarm Model Routing + `context-scout` + Anti-Review-Loop Workflow (`ADR-075`).
> **Related Docs:** [System Architecture](../01-SYSTEM-ARCHITECTURE.md) · [Data & Tenancy Topology](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [Master Roadmap](../05-MASTER-ROADMAP-AND-EXECUTION.md) · [Execution Roster & Orchestrator Prompt](../EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md) · [Tenancy, Provisioning & Org ADRs (`ADR-011`–`ADR-018`)](./02-tenancy-provisioning-org.md) · [Packages Ecosystem Audit](../artifacts/packages-ecosystem-audit.md)

---

## Index

| ID | Title | Status |
|---|---|---|
| [ADR-001](#adr-001-5-macro-cells-topology-laravel-1344--php-86--pg-19--redis-7--reverb-baseline--7-entity-work-decomposition) | 5 Macro-Cells Topology, Stack Baseline & 7-Entity Work Decomposition | Accepted |
| [ADR-002](#adr-002-packman-012-spine-corex-cherry-pick-ban-monolith--flexcms-convergence) | Packman `0.1.2` Spine, CoreX Cherry-Pick Ban-Monolith, Zero-Workaround Law & FlexCMS Convergence | Accepted (14/14 Absorbed — Zero-Workaround Law) |
| [ADR-003](#adr-003-dual-contour-multi-db-transactional-outbox-redis-7-dirty-set-fault-isolated-tenant-workers--nats-trigger-seam) | Dual-Contour Multi-DB Transactional Outbox, Redis 7 Dirty-Set & NATS Seam | Accepted |
| [ADR-004](#adr-004-dual-plane-wire-rpc-strict-rfc-8785-jcs-mydatabaseid-isolated-advisory-xact-locks--pre-tx-azguard-with-acc_epoch_fence) | Dual-Plane Wire RPC, Strict RFC 8785 JCS, Advisory Xact Locks & Pre-TX AzGuard | Accepted |
| [ADR-005](#adr-005-fixed-28-role-pg-19-cluster-model--3-target-db-verify-v1v8) | Fixed 28-Role PG 19 Cluster Model & 3-Target `db verify (V1..V8)` | Accepted |
| [ADR-006](#adr-006-three-layer-testresourceguard-solving-pg-non-inheritance-of-comment-on-database-on-template-clone) | Three-Layer `TestResourceGuard` (`P11.2` Postmortem) | Accepted |
| [ADR-007](#adr-007-clean-architecture-contracts----acyclic-sibling-dag--localporttransactionguard) | Clean Architecture `Contracts -> []`, Acyclic Sibling DAG & `LocalPortTransactionGuard` | Accepted |
| [ADR-008](#adr-008-zero-agpl-object-storage-hardened-19-container-docker-compose--oci-spdx-sbom--slsa-v1-supply-chain) | Zero-AGPL Object Storage, Hardened 19-Container Compose & OCI SBOM/SLSA v1 | Accepted |
| [ADR-009](#adr-009-anti-decay-ci-toolsbingate-9-phpstan-23-ast-facts-collectors--progressive-l0l3-agent-context) | Anti-Decay CI (`tools/bin/gate`), 9 PHPStan 2.3 Collectors & L0–L3 Agent Context | Accepted |
| [ADR-010](#adr-010-sota-multi-agent-swarm-protocol-executor--reviewer-ro-sandbox-candidate_sha-adversarial-verifier--double-review) | SOTA Multi-Agent Swarm Protocol (`executor != reviewer`, `:ro` Sandbox & Double Review) | Accepted (Extended by ADR-075) |
| [ADR-075](#adr-075-cross-provider-swarm-model-routing-hydrogensol-executors-astraneon-reviewers-swissknifeman-context-scout-pre-flight--anti-review-loop-self-healing-workflow-retrospective-tune) | Cross-Provider Swarm Routing (`Hydrogen`/`Sol` → `Astra`/`Neon`), `context-scout` & Anti-Review-Loop (`retrospective-tune`) | Accepted |

---

## ADR-001: 5 Macro-Cells Topology, Laravel `>=13.44` / PHP `^8.6` / PG 19 / Redis 7 / Reverb Baseline & 7-Entity Work Decomposition

### Status
Accepted

### Context
Competitor postmortems expose three structural failure modes in CRM + Digital Office platforms: (1) monolithic decay via EAV tables and ORM monkey-patching (Bitrix24 `b_uts_*`/`b_utm_*`, Odoo `_inherit` and monolithic `mail_message`), (2) fine-grained microservice tax where 14+ services compound sync latency and drop availability as $0.9995^k$, and (3) overlapping work entities (Bitrix24 mixing CRM activities, tasks, business processes, and robots; Salesforce hardcoding `WhoId` to Lead/Contact). FlexCRM is strictly Backend & API-first (OpenAPI 3.1 + MCP, zero frontend in scope) and requires clean scaling to thousands of tenant DBs while keeping cross-cell availability and P99 latency predictable.

### Decision
1. **5 Macro-Cells Topology (`k <= 2` sync Wire depth):**
   - `apps/control-plane` — Plane 1 SaaS orchestration (`Provisioning`, `GlobalIdentity`, `Entitlements`, `SaasBilling`, `AiMetering`) over `flexcrm_control`.
   - `apps/crm-core` — Plane 2 core business modules (`OrgStructure`, `AccessControl`, `Crm`, `Tasks`, `DynamicProcesses`, `Calendar`, `Attendance`, `TenantCommerce`, `VerticalHost` + isolated `modules/verticals/*`).
   - `apps/office-files` — Plane 2 Vaulter CAS DMS, collaborative editing/sheets sidecars, OOXML AST merge, Typst/LibreOffice rendering, 402-FZ Legal Hold.
   - `apps/comms-social` — Plane 2 Chatom messenger/entity discussions/omnichannel, SocKit company feed, Notifications, WORM EventsAudit, and Laravel Reverb (`:8081`).
   - `apps/ai-gateway` — Plane 2 MCP Hub (`OperationInvoker`), `agentools` runtime, `knowkit/pgvector` RAG, `proxyma-core` 152-FZ governed egress, `vaulter-ai` stateless proposals.
   - **Sync Hop Cap (`k <= 2`) & Local ACL Projections:** Listing reads across `office-files`/`comms-social` read local PG 19 Outbox ACL projections (`1.8 ms` P95 vs `600 ms` N+1 Wire RPC); writes or stale `active_role_epoch` execute at most one batch Wire RPC (`<= 200` `EntityRef`, `19.5 ms` P95). Multi-hop pipelines (e.g., 421/пр estimate validation) run asynchronously via `202 Accepted` + Outbox, eliminating 3-hop sync chains.
2. **Frozen Runtime & Data Stack:**
   - **PHP:** `^8.6` in all 5 `apps/*`, `billium`, and `controllm`; `>=8.4 <8.7` in all shared Axioma packages. Mandatory extensions: `pdo_pgsql`, `pgsql`, `bcmath`, `sodium`, `zip`, `xmlreader`, `libxml`, `mbstring`, `zlib`, `intl`, `gd`, `exif`, `sockets`, `pcntl`. PHP-FPM + Nginx (`SIGQUIT` HTTP / `SIGTERM` worker; `pm.max_requests=1` for tenant poison safety). Octane/Swoole/RoadRunner/PHP Fibers are **banned in MVP** (`tenant` v1 `SafeTenantRuntime` throws `ConcurrentEntry`).
   - **Laravel:** `^13.44` (upgraded from initial `^13.8` baseline for PHP 8.6 support, `lockForNoKeyUpdate()`, and Supervisor OOM exit `134`). Mandatory `extra.laravel.dont-discover: ["*"]` and `withEvents(discover: false)`. Standard PHP migrations (`database/migrations/*.php`) combining `Schema::create()` + `DB::unprepared()` for PG 19 RLS, triggers, `EXCLUDE USING gist`, `ltree`, `halfvec`, and `SECURITY DEFINER`.
   - **PostgreSQL 19 (`pgvector/pgvector:pg19`):** Mount `/var/lib/postgresql`, `PGDATA=/var/lib/postgresql/19/docker`, `LOCALE_PROVIDER='builtin'`, `BUILTIN_LOCALE='PG_UNICODE_FAST'`. Native `uuidv7()`, `REPACK (CONCURRENTLY)` for non-partitioned OLTP bloat, `INSERT ... ON CONFLICT ... DO SELECT FOR NO KEY UPDATE RETURNING`, `pg_plan_advice`/`pg_stash_advice`. Extensions strictly in `ext` schema (`pgvector`, `ltree`, `btree_gist`, `pg_trgm`; `citext` banned).
   - **Redis 7:** `--appendonly yes --appendfsync everysec --maxmemory-policy noeviction` across 3 strictly separated stores (see [ADR-016](./02-tenancy-provisioning-org.md#adr-016-cross-account-global-identity-н1н4-central-idp-45s-ed25519-assertions--60s-dual-contour-revocation)) plus Reverb pub/sub and Outbox dirty-set ZSET.
   - **Realtime (Laravel Reverb):** Single canonical MVP WebSocket broker in `apps/comms-social` (`:8081`, `REVERB_SCALING_ENABLED=true`, `ext-uv`, `nofile: 65536`) wired behind `Chatom\Realtime\Contracts\BroadcastDriver` + `BroadcastWakeup`. Tenant-prefixed channels (`private-acc.{account_hex}.*`, `presence-acc.{account_hex}.*`, `chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`). Zero FPM-pinned SSE, zero PG `LISTEN/NOTIFY`. Trigger-gated seam to Centrifugo `>= 6.9` only if raw non-WS HTTP SSE exceeds `> 200` concurrent clients.
   - **Money, Docs & Sidecars:** `brick/math ^1.0` + `brick/money` + `bcmath` (zero `float` in money/tokens/estimates; RU VAT = 22% / `2200 bps` / `22/122` from 2026-01-01 per 425-FZ). Node `>= 26.13.1` + `libatomic1`, Typst (Apache-2.0), Node 26 declarative OOXML AST merge, hardened LibreOffice `>= 26.2.7` (`--network none`, `MacroSecurityLevel=4`).
3. **7-Entity Work Decomposition & 5-Primitive Universal Glue:**
   - **7 Work Entities:** `crm.crm_requests` (universal triage inbox), `crm.crm_leads` (always migrated in schema, runtime-gated by `crm.lead_mode = false` default → `409 feature_disabled` + hidden in MCP), `crm.crm_deals` (`bigint` minor units), `crm.crm_activities` (external client touches only), `tasks.tsk_tasks` (internal execution, 6 Linear/Plane FSM groups, DAG `FS|SS|FF|SF` with CTE cycle check, single `assignee_id` KPI invariant, instance-first RFC 5545 RRULE via unified `WakeupDriver`), `tasks.proc_instances`/`proc_approval_steps` (Zero-DDL Strategy C, trigger-pinned `version_id`, quorum `all|any|quorum_n`), and `office_ops.cal_events` (client meetings synced atomically 1:1 via `MeetingPairService` with `crm_activities` + `crm_relations` and PG 19 `EXCLUDE USING gist` anti-overbooking).
   - **5-Primitive Universal Glue:** `crm.crm_timeline` (written solely via `TimelineWriter`) ≠ `comms.msg_entity_channels` (Chatom discussions) ≠ `social.sck_posts`/`feed_*` (CompanyFeed behind `CompanyFeedStorePort`) ≠ `audit.sys_audit_log` (append-only WORM, monthly partitioned, BRIN `pages_per_range=32`) ≠ `files.v_*` (Vaulter CAS; `chatom_attachments` stores pointers only).
   - **Labeled Associations:** `crm.crm_relation_defs` + `crm.crm_relations` (`COLLATE "C"` byte-deterministic symmetric ordering matching PHP `strcmp()`, composite FK integrity, zero `*Share` tables, 24h two-pass orphan grace sweep).

### Real-Code Verification / Constraints
- Live package audit confirmed `corex` and `tariffler` already lock `laravel/framework v13.44.1` with `symfony/polyfill-php86: ^1.36`; zero deprecated `PDO::PGSQL_*` constants exist across Axioma sources (`vaulter-ai` and `corex` already use `Pdo\Pgsql`).
- Host CLI currently runs PHP 8.3.37 — all CI/dev execution must run inside PHP 8.6.x containers.
- Eight Axioma repos currently cap `"php": ">=8.4 <8.6"`, and `knowkit/laravel` + `agentools/platform-laravel` cap `"laravel/framework": "^12.0"` — unblocked by Phase 00 PRs (`P0.1`–`P0.8`).
- Real Chatom broadcast SPI is `Chatom\Realtime\Contracts\BroadcastDriver` + `BroadcastWakeup` (not `ChatEventWakeup`); `laravel/reverb` is installed solely in `apps/comms-social`.

### Rejected Alternatives
- *Single monolith:* Reproduces Bitrix24/Odoo boundary erosion, cross-domain migration locks, and uncontrolled model coupling.
- *14+ microservices:* $0.9995^3$ availability degradation, excessive Wire hop latency, and multi-repo release overhead without clear isolation gains.
- *Laravel Octane / Swoole / RoadRunner in MVP:* Incompatible with `tenant` v1 `SafeTenantRuntime` (`ConcurrentEntry`) and violates tenant memory poison isolation.
- *Unified polymorphic stream (`mail_message`/Espo `Note`) or single Work table:* Causes buffer-pool bloat, mixes compliance retention with UI streams, and breaks single-assignee KPI invariants.
- *Per-module cron jobs or hit-based agents (`b_agent`):* Replaced unconditionally by `tasks.sys_wakeups` + `WakeupDriver`.

### Affected Cells & Phases
- **Cells:** All 5 macro-cells (`apps/control-plane`, `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`).
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.1`–`P0.8`), [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.1`), [Phase 04](../phases/phase-04-crm-core-tasks-dynamic-processes/PHASE.md) (`P4.1`–`P4.9`), [Phase 06](../phases/phase-06-comms-messenger-feed-events-audit/PHASE.md) (`P6.1`–`P6.6`).

---

## ADR-002: Packman `0.1.2` Spine, CoreX Cherry-Pick Ban-Monolith & FlexCMS Convergence

### Status
**Accepted (14/14 Absorbed — Zero-Workaround Law)** *(Deep Research Prompt #14 [`outputs/13_Архитектурный_Аудит_Экосистемы_Axioma.md`] fully absorbed and cross-verified directly against live source code across all 18 repositories in `~/projects/packages/*` + `.private/agentools-platform`, confirming `controllm` absence on disk and rejecting Report 13 discrepancies `D-01..D-15`.)*

### Context
FlexCRM shares a 19-repository Axioma ecosystem with FlexCMS and Edufy (18 existing repos: `packman`, `tenant`, `azguard`, `tariffler`, `billium`, `commerz`, `vaulter`, `vaulter-collaboration`, `vaulter-sheets`, `vaulter-editor-pro`, `vaulter-ai`, `chatom`, `sockit`, `knowkit`, `agentools-platform`, `agenthub`, `proxyma`, `corex` — plus standalone `controllm` bootstrapped in `P0.7`). Installing `axiomasoft/corex` as a dependency pulls all 22 CoreX kernel/domain packages (`^2.0@dev`), creating duplicate ACL (`corex-access`), tenancy (`corex-tenancy`), runtime-DDL custom fields (`corex-custom-fields` `DirectDdlSession`), and tasks engines. Meanwhile, uncontrolled Laravel auto-discovery, vendor migration loading, host-side workaround hacks around package gaps, or PHP 8.6 / PG 19 runtime drift silently destabilize Plane 1 and Plane 2 databases across all Axioma products.

### Decision
1. **Zero-Workaround Upstream Ecosystem Mandate (Zero-Workaround Law):**
   - **Hard Rule:** NEVER build host-app crutches, reflection hacks, monkey-patches, or forked shadows inside `apps/*` to work around missing SPIs, bugs, or runtime constraints in `~/projects/packages/*` (or `.private/agentools-platform`) whenever a clean, product-agnostic (`0` `'flexcrm'` strings, passing `Q1..Q4`) upstream PR is architecturally ideal.
   - Fix defects and add product-neutral SPIs upstream in Phase 00 (or an explicit upstream PR task), strengthening FlexCRM, FlexCMS, and Edufy simultaneously.
   - Every upstream PR MUST preserve the repository's real PSR-4 root namespace (`Packman\*`, `Tenant\*`, `AzGuard\*`, `Vaulter\*`, `KnowKit\*`, `Tariffler\*`, `Billium\*`, `Commerz\*`, `Chatom\*`, `SocKit\*`, `Proxyma\*`, `CoreX\*` — **never** an invented `Axioma\*` root) and use valid `#[Spi(kind: SpiKind::Implement|Call, since: '...')]` arguments (bare `#[Spi]` is a PHP fatal `ArgumentCountError`).
2. **Strategy C (`9.25 / 10`) Hybrid 2-Stage Convergence & CoreX Hard Ban:**
   - **Stage 1 (`Phase 00–02`, FlexCRM MVP):** Build `packages/{kernel,wire,outbox,runtime,testing}` inside the `flexcrm` monorepo under final Composer package names and final PSR-4 namespaces, pinned to `"0.1.0"` in `options.versions`, with `0` imports from `App\` and CI-enforced `0` product literals.
   - **Stage 2 (`Phase 03` / FlexCMS Start):** Extract `packages/*` via `splitsh/lite` (skipping unchanged sub-packages to avoid empty tags) into standalone `axiomasoft/flex-chassis` (`v1.0.0`). FlexCRM, FlexCMS, and Edufy switch from local path repos to private Composer v2 SemVer tags with **zero `use`-import changes**.
   - **Hard Ban on `corex` Monolith:** Zero `axiomasoft/corex` or `axiomasoft/corex-*` entries in any FlexCRM `composer.json`, enforced structurally via **`"conflict": {"axiomasoft/corex": "*"}`** in all 5 `apps/*/composer.json` plus CI gate `W1`.
   - **Selective L1 Cherry-Pick / Port Only:**
     - `corex-operations` (`OperationInvoker`, `DefaultOperationInvoker`, `IdempotentOperationInvoker`, `Operation`, `DeclaredFieldAuthorizer`) → ported into FlexCRM `WireKernel` with RFC 8785 streaming JCS, `pg_try_advisory_xact_lock`, pre-TX `AzGuard` + `access.acc_epoch_fence`, `Tariffler` slot gating, and upstream `RDY-04` (`ActorKind` `user|agent|system` + `delegationRunId` inside budget keys).
     - `corex-tools` (`ToolCatalogue`, `GuardedToolInvoker`, `OpisToolSchemaValidator`, `ToolContractHasher`, MCP annotations) → merged with `knowkit/mcp-bridge` `StatelessMcpServer` (`2026-07-28` primary + `2025-11-25` 12-month shim; `McpToolEndpoint` deprecated) + Dual-Narrowing + `ConfirmationGate`.
     - `corex` L1 primitives (`BaseModel` with PG 19 `DEFAULT uuidv7()`, `sys_settings`, `sys_feature_flags`, `sys_audit_log` with `bigserial seq` + BRIN `pages_per_range=32`, CloudEvents outbox, `WakeupScheduler`) → re-authored as host migrations adding mandatory `company_id`, `active_role_id`, `agent_id`, monthly `PARTITION BY RANGE`, `ENABLE+FORCE RLS`, and WORM triggers.
   - **Drop All 19 Remaining CoreX L2 Packages:** `corex-access` (`azguard`), `corex-tenancy` (`tenant-postgres`), `corex-media` (`vaulter-*`), `corex-tasks*`/`recurrence*` (native `Tasks`), `corex-workflow` (Zero-DDL `DynamicProcesses`), `corex-custom-fields` (JSONB `GIN` + `proc_idx_*`), `corex-scheduler` (`WakeupDriver`), `corex-notifications` (`comms-social/Notifications`), `corex-webhooks` (`packages/outbox` + `proxyma-core`), `corex-search*` (PG 19 FTS/`pg_trgm` + `knowkit/pgvector`), `corex-panels`/`import-export`/`intl` (`packman-panels` + Laravel native).
3. **Bitrix-`main` Kernel Hygiene Guard (`LtreePathCodec`) & Acyclic 4-Level Graph:**
   - **Bitrix `main` Anti-Pattern Countermeasure:** NEVER place concrete `sys_departments` or any CRM-specific table inside `packages/kernel`. Put ONLY product-neutral **`LtreePathCodec`** + **`LtreeHierarchyBehavior`** in `packages/kernel` — FlexCRM builds `org_companies`/`org_departments` on it, while FlexCMS builds i18n page/URL/category trees on it (`0` CRM tables in CMS DB).
   - Maintain a Kahn-verified acyclic 4-level graph (`0` cycles, depth `3`, `0` horizontal L2A↔L2A deps except `vaulter*`): `Level 0` (`packman`) → `Level 1` (`flex-chassis/{kernel,wire,outbox,runtime,testing}`) → `Level 2A` (16 PHP domain repos + `agenthub` Rust sidecar) → `Level 2B` (optional bridges/sub-packages) → `Level 3` (Host Products: FlexCRM, FlexCMS, Edufy + private regional driver packs).
4. **4-Question Placement Decision Tree (`Q1..Q4`) & Optional L2B Packaging:**
   - **`Q1`:** Is the capability 100% domain-, jurisdiction-, and terminology-neutral? **No → Host Adapter / Private Regional Driver Pack** (Host-Only Proof: dated Russian rates and presets — RU VAT 22% from `2026-01-01`, **`421pr_2026`** construction estimate presets, USN 5%/7% indexed thresholds **`20 / 272.5 / 490.5M ₽`** in 2026 and **`20 / 288.25 / 518.85M ₽`** in 2027, 54-FZ fiscalization АТОЛ/CloudKassir, YooKassa/T-Bank/CloudPayments, CDEK/Boxberry, 402-FZ 5-year retention policy, L2 holding `org_companies`/`org_departments` + RLS, `flex1.ru` billing glue — MUST live strictly inside FlexCRM's regional driver pack, NEVER in upstream `AgentHub` or other shared packages! Upstream packages keep only product-neutral decimal precision, preset loading, validation interfaces, and sandboxing gated by neutral fixtures).
   - **`Q2`:** Does it bridge `>= 2` independent L2A packages? **Yes → Optional L2B Bridge** (Sylius `JoliMediaSyliusBundle` pattern: `vaulter-azguard`, `controllm-tariffler`, `knowkit-chatom`, `knowkit-mcp-bridge`, `sockit-chatom-bridge`, plus optional `commerz-{vaulter,azguard,billium}-bridge`).
   - **`Q3`:** Does it close a security/extensibility invariant OR serve `>= 2` Axioma products? **No → Host Adapter.**
   - **`Q4`:** Does it introduce new DB tables, heavy dependencies, or an optional runtime? **No → Upstream Core SPI/Primitive; Yes → Optional L2B Subpackage / Packman Plugin** (e.g., `axiomasoft/azguard-dynamic-roles` packaging `DatabaseDynamicRoleSource` + `DynamicRoleActivationFilter` using existing `azg_subject_revisions` + `catalogRevision` salt).
5. **Packman `0.1.2` Spine, Private Composer v2 Registry & 4-Stage Release Pipeline (`RDY-02/05/08`):**
   - Adopt `axiomasoft/packman` `0.1.2` (`core`, `schema`, `plugins`, `modules`, `panels`, `devtools`, `testkit`) with host **`ddl_mode => 'schema_set_managed'`** (never `lifecycle_mode = 'no_ddl'` / `NoDdlModuleLifecycle`) and include `packman/packages/modules/extension.neon`'s 9 production PHPStan rules (`NoSetWithoutLocalRule`, `NoSessionAdvisoryLockRule`, `NoListenNotifyRule`, `NoTempTableRule`, `NoSqlPrepareRule`, `NoEvalRule`, `NoForeignPrefixSqlRule`, `NoFsOutsideModuleRule`, `NoDirectSystemTableWriteRule`) in `tools/phpstan/`.
   - **Host vs Upstream `S21` Migration Control & 18 Packman Gates:** Host apps (`FlexCRM`, `FlexCMS`, `Edufy`) force `packman.schema.auto_load_migrations = false` in `AppServiceProvider::register()` and `$app->booting(...)`, verified by `S21` (`VendorMigrationLeakTest`: `0` paths from all frozen private vendor packages — `vendor/{axiomasoft,knowkit,agentools}/*` and `.private/*` — in `app('migrator')->paths()`). Upstream `packman-schema` keeps default `'auto_load_migrations' => true` for upstream BC while declaring all **18 Packman gates** (`16` existing + **`MigrationLoadingGate`** + **`ZeroLeakageGate`**, with planted-violation fixtures) in `P0.6`.
   - **Composer Distribution & Dependency-Confusion Defense:** Pin explicit SemVer in `options.versions` (NEVER `'dev-main'`): `packman* = 0.1.2`, `tenant*`/`vaulter*`/`chatom* = 1.0.0`, `tariffler*`/`billium*`/`commerz*`/`controllm*`/`sockit* = 0.1.0`. Phase 00–01 uses `private-packages.json` + 5-check fail-closed `fetch-private` + `COMPOSER_MIRROR_PATH_REPOS=1`. **Phase 02+ (3+ products)** transitions to a Private Composer v2 registry (`Private Packagist` or self-hosted `Satis`/`Repman`/`Pricore`) declared **FIRST** in `composer.json` with **`"canonical": true`** and **`"only": ["axiomasoft/*", "knowkit/*", "agentools/*"]`** (derived from the frozen private Composer package inventory, blocking public Packagist dependency confusion across all private vendors).
   - **4-Stage Producer-to-Consumer Pipeline & Symfony BC Promise:**
     1. *Producer PR:* Matrix PHP `8.4/8.5/8.6.0` (shared) or `8.6.0` (`billium`/`controllm`), PG `19.0`, Node `26.13.1 + libatomic1`; all **18 Packman gates** (`16` existing + `MigrationLoadingGate` + `ZeroLeakageGate`); **`roave/backward-compatibility-check`** on `>= 1.0`; **`RDY-08`** declared repo runner (`vendor/bin/pest` for Pest repos, `vendor/bin/phpunit` for PHPUnit repos) with strict failure flags (`--fail-on-skipped --fail-on-incomplete --fail-on-deprecation --fail-on-risky`) and PG lanes.
     2. *Candidate Artifact:* `splitsh/lite` (skipping unchanged sub-packages), `composer validate --strict`, signed **`release-receipt.json`** (Git SHA, tree SHA-256, PHP/PG/Packman versions, test digest — closes **`RDY-02`**), 5 fail-closed `fetch-private` checks.
     3. *Cold-Installed Cross-Product Qualification:* Clean Docker installs for FlexCRM/FlexCMS/Edufy with `COMPOSER_MIRROR_PATH_REPOS=1 composer update <pkgs> --with-all-dependencies`, `vendor/composer/installed.json` validator banning `dev-main` (closes **`RDY-05`**), runtime `S21` + `dont-discover === ["*"]`.
     4. *Stable SemVer Release:* Immutable Git tag, `#[\Deprecated]` minimum **12-month** BC window, `@experimental` capped at 1–2 minor releases and forbidden in LTS; `ChassisProductLiteralTest` enforces `0` occurrences of `'flexcrm'` in `~/projects/packages/*`; FlexCMS ↔ FlexCRM communicates strictly via OpenAPI 3.1 + Outbox Webhooks (`0` shared DB); `TenantCommerce` runs `commerz*` in `schema_scope = tenant` while `Crm` remains sole SoT for companies/contacts/deals.
6. **PHP 8.6 & PostgreSQL 19 Runtime Gotchas (Mandatory Guards):**
   - **PHP 8.6 Session Cookies (`SameSite=Lax` default):** Cross-site POST callbacks (payment gateways, SAML SSO) MUST explicitly configure **`SameSite=None; Secure`**.
   - **PHP 8.6 Stream Flush Semantics:** `fclose()`, `file_put_contents()`, and `copy()` now return `false` on flush/close failures instead of silently ignoring → `vaulter` file drivers MUST explicitly check return values and fail closed.
   - **Shared-Package PHP 8.4 Syntax Cap:** Shared packages constrained to `>=8.4 <8.7` MUST remain PHP 8.4 syntax-compatible; PHP 8.5/8.6-only syntax (`#[\NoDiscard]`, `clone($this, [...])`, `\Time\Duration`, `SortDirection`, readonly property defaults) is permitted **ONLY** in `^8.6`-only repos (`billium`, `controllm`, 5 `apps/*`).
   - **PG 19 `max_locks_per_transaction`:** Default doubled to **`128`** in PG 19 → scale custom cluster lock limits proportionally to retain prior relative headroom under partitioned/multi-tenant workloads.
   - **Strict Ban on `PDO::ATTR_PERSISTENT => true`:** Opens 5 PG leak modes (orphaned TXs, leaked session `pg_advisory_lock()`, leaked `SET search_path`, inherited `work_mem`/`statement_timeout`/RLS GUCs, accumulated `PREPARE`/`LISTEN`/temp tables) → banned across all cells and upstream packages.

### Real-Code Verification / Constraints
- **Verified `S21` Blockers (Exact Live Disk Paths):** Unconditional `$this->loadMigrationsFrom(...)` confirmed in `tariffler` (`packages/core/src/TarifflerServiceProvider.php:33`, `packages/quotas/src/QuotasServiceProvider.php:28`, `packages/sponsorship/src/SponsorshipServiceProvider.php:19`) and `vaulter-ai` (`packages/core/src/OfficeServiceProvider.php:138`, `packages/documents/src/DocumentsAiServiceProvider.php:91`); fixed in `P0.1` and `P0.4`.
- **Verified `packman-schema` & `azguard` BC:** `packages/schema/config/packman-schema.php` omits `auto_load_migrations`; `P0.6` formalizes the key with upstream default `true` (preserving live `azguard` `StorageMigrationCommandTest.php:67–70` automatic registration BC, while line 76 starts the separate governed-loading test) while hosts pin `false` and enforce via **18 Packman gates** (`MigrationLoadingGate` + `ZeroLeakageGate`) + `S21`.
- **Verified Report 13 Discrepancies Rejected (`D-01..D-15`):** Rejected `controllm` assumed pre-existing (bootstrapped in `P0.7`), invented `Axioma\*` namespaces, bare `#[Spi]`, omitting `pg_temp` (CVE-2018-1058 hazard — `pg_temp` stays strictly LAST in `P0.2`), in-TX 2nd-conn `AuthorityConnectionResolver` (PgBouncer deadlock — replaced by clean `P0.3` `AzGuard\Contracts\Storage\TransactionContextInitializer` executing 7-arg `access.init_tenant_tx_ctx_v1(...)` inside `StorageReadSession` and `Storage::inTransaction()` before `lockPanel($panel)`, plus Tx1 `acc_epoch_fence`), and upstream `packman-schema` default `false`.
- **Verified `corex` / `billium` / `commerz` / `proxyma` Gaps:** CoreX `sys_audit_log` lacks `company_id`/`active_role_id`/`agent_id`, monthly partitioning, WORM trigger, and `FORCE RLS`; `billium` has **152 production tables** (`29` baseline migrations / `151` pre-`PR-2` + `1` `billium_document_delivery` in `PR-2`) and `8` hardcoded `'public'` refs in `LedgerPrivileges.php` (`P0.7`); `commerz` bumps `brick/math ^0.17 -> ^1.0` (`P0.7`, already uses `RoundingMode::HalfUp`); `proxyma` bumps `packman 0.1.1 -> 0.1.2`, PHPStan `^2.3`, and adds mTLS (`P0.8`).

### Rejected Alternatives
- *Strategy A — Refactoring `axiomasoft/corex` monolith (`5.28 / 10`):* Pulls 22 tightly coupled packages, reintroduces `DirectDdlSession` runtime DDL, and duplicates `azguard`/`tenant`/`vaulter`.
- *Strategy B — Pure greenfield `flex-chassis` without L1 cherry-picks (`8.75 / 10`, fallback only):* Re-invents proven L1 `OperationInvoker` and audit/settings semantics.
- *Host-side crutches / monkey-patches or forking Axioma packages into `flexcrm`:* Violates the Zero-Workaround Upstream Mandate, breaks FlexCMS/Edufy convergence, and creates permanent security/bugfix drift.
- *Shared FlexCMS + FlexCRM database or concrete `sys_departments` in `packages/kernel`:* Reproduces the Bitrix `main` / BUS↔Bitrix24 anti-pattern and couples CMS schemas to CRM upgrades.

### Affected Cells & Phases
- **Cells:** All 5 macro-cells + all 19 upstream repos (`packman`, `tenant`, `azguard`, `tariffler`, `vaulter*`, `chatom`, `sockit`, `commerz`, `billium`, `controllm`, `knowkit`, `agentools-platform`, `agenthub`, `proxyma`, `corex`).
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.1`–`P0.8`), [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.1`, `P1.2`).

---

## ADR-003: Dual-Contour Multi-DB Transactional Outbox, Redis 7 Dirty-Set, Fault-Isolated Tenant Workers & NATS Trigger Seam

### Status
Accepted

### Context
FlexCRM scales to `N = 5,000` dedicated tenant databases (`acc_<hex>`) plus `flexcrm_control`. Naive 1-second SQL polling across 5,000 DBs generates `20,000 QPS` and requires `~146.5 GB` of warm backend RAM; Debezium logical replication slots per DB exhaust `max_replication_slots` and WAL retention; pure Redis queues lose transactional atomicity on dual-write failures; and Temporal on PG deploys 37 tables and `40 + 35*N` SQL queries per workflow (`~80 wf/s` on 4 vCPU).

### Decision
1. **Dual-Contour PG 19 Source-of-Truth Outbox (`packages/outbox`):**
   - **Contour A (Intra-Account):** Every `acc_<hex>` contains schema `integration` with daily range-partitioned `integration.events` and `integration.deliveries` (NO `DEFAULT` partition; pruned online via `ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY`), `worker_leases`, and `carrier_{outbox,inbox,intents,audit}`. Business cells write atomically inside their local write TX **exclusively** via `SECURITY DEFINER` `integration.publish_event_v1(...)` (`SET search_path = pg_catalog, integration, pg_temp`), which maps `pg_catalog.session_user` (`<cell>_runtime` / `<cell>_worker`) to `producer_cell` (rejecting spoofed cells with SQLSTATE `42501`).
   - **Contour B (Cross-Plane):** Downlink (`flexcrm_control.integration.events` → Plane 2) delivers entitlement/revocation/route events via signed Wire HTTP (`ADR-004`). Uplink (`routing_scope = 'cross_plane'`) uses 3-phase remote custody via `carrier_intents` (`pending -> submitting -> uncertain|completed`) ensuring zero network I/O inside DB transactions.
2. **Sharded Redis 7 Dirty-Account ZSET + ReconciliationSweeper:**
   - Inside `DB::afterCommit()`, producers execute a non-blocking `50 ms`-budgeted `ZADD NX` into a sharded Redis 7 Dirty-Set ZSET (`outbox:dirty:{shard}` scored by `occurred_at_ms`).
   - Workers atomically claim accounts via a Lua `ZMPOP` script into a `30 s` inflight lease ZSET, processing each tenant DB under strict fairness budgets (`MAX_BATCH = 50` events, `MAX_SLICE_MS = 1500`).
   - A low-frequency `ReconciliationSweeper` (`300 s` interval, `16.7 QPS` at `N = 5,000`) catches any `afterCommit` Redis drops, preserving PG 19 as sole durability authority. At `N = 5,000` DBs, **8 workers achieve `p95 < 500 ms`**.
3. **Fault-Isolated Tenant Workers & `FencedConsumer`:**
   - Each consumer acquires a fenced lease (`worker_leases.fencing_token` / `lease_version`), commits claim before external side effects, enforces `MAX_ATTEMPTS = 12` with Equal Jitter, tracks `out_of_order_deferrals` in `integration.deliveries`, and exposes `integration.consumer_diagnostics_v1()`.
   - Poisoned tenant frames (`RuntimePoisoned` / `ContextRestoreFailed`) move the account to a quarantine ZSET with exponential backoff and terminate the worker process immediately with **`exit(75)`** (`EX_TEMPFAIL`) so Supervisor respawns a clean PHP process without starving healthy accounts.
4. **Trigger-Gated NATS JetStream & Temporal Seams:**
   - All publishers depend strictly on `EventPublisherInterface`. Migrate trigger signaling from Redis Dirty-Set to NATS JetStream (single stream, `< 300` subject filters per consumer) **only if** sustained cross-cell throughput exceeds `> 200–500 eps`.
   - Retain `carrier_intents` + `IntentWorker` for multi-step workflows; introduce Temporal **only if** FlexCRM exceeds `> 10` multi-week branching sagas.

### Real-Code Verification / Constraints
- `integration.events` stores `payload_jcs jsonb` + `payload_digest varchar(96)` (`jcs-sha256-v1:<64hex>`), PK `(created_at, event_id)`, `UNIQUE (created_at, stream_key, stream_seq)`, partial index `WHERE published_at IS NULL`.
- `TenantQueueRegistrar.php:99-105,119` strictly asserts `queue.connections.database.after_commit === false`, `sync.after_commit === false`, `queue.failed.database == 'central'`, and `count(central_cache_stores) === 1`; Redis Dirty-Set hints hook `DB::afterCommit()` cleanly outside queue connection config.
- Every `SECURITY DEFINER` routine in `integration` is checked by CI gate `V2` (`search_path` ending in `pg_temp`, `PUBLIC` execute revoked).

### Rejected Alternatives
- *Per-DB 1-second SQL polling:* `20,000 QPS` and `~146.5 GB` RAM at 5,000 DBs.
- *Debezium / PG logical replication per DB:* Exhausts replication slots and pins WAL across thousands of DBs.
- *Pure Redis Streams / RabbitMQ without PG outbox:* Dual-write loss on crash between PG commit and broker publish.
- *Temporal on PostgreSQL in MVP:* 37 tables + ~145 SQL queries per 3-step workflow; unjustified operational tax before `> 10` long-running sagas.

### Affected Cells & Phases
- **Cells:** `packages/outbox`, all 5 macro-cells (`apps/control-plane`, `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`).
- **Phases:** [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.3`, `P1.4`), [Phase 06](../phases/phase-06-comms-messenger-feed-events-audit/PHASE.md) (`P6.4`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.2` fault suite `F01`–`F15`).

---

## ADR-004: Dual-Plane Wire RPC, Strict RFC 8785 JCS, `MyDatabaseId`-Isolated Advisory Xact Locks & Pre-TX AzGuard with `acc_epoch_fence`

### Status
Accepted

### Context
Synchronous cross-cell commands (`office-files`/`comms-social` → `crm-core`, `ai-gateway` → `office-files`/`control-plane`, `control-plane` Downlink → Plane 2) face four hazards: (1) forged or replayed tenant/actor context headers, (2) ambiguous JSON canonicalization allowing key-order or duplicate-key idempotency bypass, (3) cross-account lock contention or stuck session locks under PgBouncer, and (4) a structural conflict with `AzGuard`, which forbids executing authorization inside an open DB transaction (`authority_transaction`), while opening a second read-only connection inside a write TX deadlocks PgBouncer transaction pools.

### Decision
1. **Signed Dual-Plane Wire Headers & Deadline Propagation (`L1-25`, `L3-08`, `L3-18`):**
   - Every internal HTTP RPC carries one versioned, frozen context schema aligned identically across `ADR-004`, `S03`, and `wire-envelope.schema.json`:
     - `FlexCrm-Context`: base64url-encoded RFC 8785 JCS JSON containing **`{account_id, incarnation, company_id, company_mode, actor_id, active_role_id, active_role_slug, role_revision, policy_epoch, access_epoch, org_epoch, issuer_cell, audience_cell, issued_at_unix_ms, nonce, hop_count}`** (mandatory `incarnation`, `active_role_slug` [nullable ONLY on system/control-plane maintenance RPCs so fail-closed Construction RESTRICTIVE RLS never defaults to empty string], `role_revision`, `access_epoch`, `org_epoch`, `issuer_cell`, `audience_cell` [verified `===` receiving cell, preventing cross-cell replay], `issued_at_unix_ms`, `nonce`, and `hop_count <= 2`; never legacy aliases `caller_cell` or `issued_at_ms`).
     - `FlexCrm-Signature` (mandatory HTTP header, mirrored in decoded `WireRequestEnvelope.signature_hmac_sha256`): `v1;kid=<id>;sig=<hmac_sha256>` verified via `hash_equals()`, max clock skew `<= 30 s`, dual-`kid` rotation via directory-mounted `/run/secrets/<cell>:ro`.
     - `Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `X-FlexCrm-Content-Digest`, and W3C `traceparent`.
   - Canonical signing string: `v1\n{METHOD}\n{PATH}\n{FlexCrm-Context-Raw}\n{Idempotency-Key}\n{jcs-sha256-v1:<sha>}\n{FlexCrm-Deadline-Remaining-Ms}`.
   - **Single Unified Deadline Reserve Formula (`150 ms` reserve):** Deadlines use monotonic `hrtime(true)` (`connect = 0.5 s`, `default = 2 s`, `sensitive = 8 s`). **Caller** requires **`>= 201 ms`** admission budget before dispatching an outbound hop (rejecting `< 201 ms` with `504 deadline_exceeded`, so deducting the `50 ms` transport hop overhead forwards `budget - 50 >= 151 ms > 150 ms`). **Receiver** rejects immediately if `FlexCrm-Deadline-Remaining-Ms <= 150` (`504 deadline_exceeded`). Every admitted request (`remaining_ms >= 151`) pins strictly positive **`SET LOCAL statement_timeout = GREATEST(1, remaining_ms - 150)`** (`>= 1 ms`, guaranteeing `statement_timeout = 0` can never disable the SQL timeout; boundary tests assert `50`, `100`, `140`, `150` rejected by receiver, `200` rejected by caller, `201` admitted by caller forwarding `151`, and `151` admitted by receiver with `statement_timeout = 1 ms`). `WireClient::call()` is marked `#[\NoDiscard]`, enforces `WireClient::refuseInsideTransaction()`, and reuses `curl_share_init_persistent([CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT])` (NEVER `COOKIE`).
2. **Strict RFC 8785 JCS (`varchar(96)`):**
   - A streaming JSON lexer rejects duplicate object keys (`400 Bad Request`), lone UTF-16 surrogates, and non-finite numbers **before** `json_decode()`.
   - Keys sort in UTF-16BE code-unit order; numbers serialize per ECMAScript `Number::toString`; digest persists as `jcs-sha256-v1:<64hex>` in `varchar(96)` across all wire command and outbox tables.
3. **`MyDatabaseId`-Isolated Advisory Xact Locks & PG 19 `ON CONFLICT DO SELECT`:**
   - Idempotency serialization uses transaction-scoped `pg_try_advisory_xact_lock(hashtextextended(key, 6051))` (NEVER session `pg_advisory_lock`). Because PG's `SET_LOCKTAG_INT64` embeds `MyDatabaseId`, Plane 2 locks in `acc_<hex>` (`crm_wire_commands`, `files_wire_commands`, `comms_wire_commands`, `ai_wire_commands`) never collide across accounts. Plane 1 `flexcrm_control.integration.cp_wire_commands` embeds `account_id` in the hashed key.
   - Lock contention returns immediately with **`409 command_in_progress`** (non-blocking; clients must NOT cache or auto-retry `409`).
   - All advisory lock seeds are centrally registered in `architecture/manifests/advisory-lock-seeds.json` (`6051` = Wire idempotency, `6052` = `crm_relations` cardinality, `6053` = `org` tree move — seed `0` banned).
   - Command upserts exploit PG 19 `INSERT ... ON CONFLICT ... DO SELECT FOR NO KEY UPDATE RETURNING ...`.
4. **4-Phase Pre-TX AzGuard + `access.acc_epoch_fence`:**

```mermaid
sequenceDiagram
    participant C as "Caller Cell"
    participant K as "WireKernel (Target Cell)"
    participant R as "Redis 7 (EntitlementSnapshot + DirtySet)"
    participant P as "PG 19 (acc_hex)"

    C->>K: "Signed Wire HTTP (FlexCrm-Context + Idempotency-Key)"
    Note over K: "Phase 1 (tx=0): Verify HMAC, JCS, Deadline, observeReplay()"
    K->>R: "Phase 2 (tx=0): Read Ed25519 EntitlementSnapshot (0 CP HTTP)"
    K->>K: "Phase 2 (tx=0): AzGuard::authorize() -> AuthzSnapshot"
    K->>P: "Phase 3 (Write-TX): BEGIN; SET TRANSACTION ISOLATION LEVEL"
    K->>P: "1-RTT CTE: verify public.tenant_binding + 6 flexcrm.* GUCs"
    K->>P: "pg_try_advisory_xact_lock(seed 6051) -> else 409 command_in_progress"
    K->>P: "PK read access.acc_epoch_fence (<0.2ms, 0 AzGuard calls)"
    alt "Epoch drifted"
        P-->>K: "ROLLBACK -> PolicyEpochDriftException (1 retry from Phase 2, else 409)"
    else "Epoch matched"
        K->>P: "Domain write + *_wire_commands + integration.publish_event_v1() + COMMIT"
        K->>R: "Phase 4 (afterCommit): 50ms ZADD NX DirtySet"
        K-->>C: "200/202 Signed Response"
    end
```

### Real-Code Verification / Constraints
- Resolves `AzGuard`'s `authority_transaction` prohibition without opening a second DB connection (zero PgBouncer pool deadlock).
- Resolves R14 vs R01 conflict on Tariffler checks inside `prepareCommand()`: Plane 2 `TariffGatePort` reads the local Redis 7 Ed25519-signed `EntitlementSnapshot` (fallback `org.org_entitlement_cache`, `max_stale = 15m` → fail-closed `503`), making **zero synchronous HTTP calls to `apps/control-plane`** on tenant hot paths.
- `SET TRANSACTION ISOLATION LEVEL` runs strictly before the 1-RTT CTE to prevent PostgreSQL SQLSTATE `25001`.
- Table name converged to `access.acc_epoch_fence` across `crm-core/AccessControl` and `packages/wire`.

### Rejected Alternatives
- *Calling `AzGuard::authorize()` inside DB transaction or via 2nd read-only PDO:* Violates AzGuard contract or causes PgBouncer pool exhaustion deadlock.
- *Skipping `acc_epoch_fence` revalidation:* Opens a TOCTOU window between Phase 2 authorization and Phase 3 commit after role revocation.
- *IP allowlists or unsigned internal headers:* Vulnerable to lateral SSRF / container spoofing.
- *`json_decode()` before canonicalization:* Silently overwrites duplicate JSON keys, breaking RFC 8785 idempotency guarantees.

### Affected Cells & Phases
- **Cells:** `packages/wire`, all 5 macro-cells (`apps/control-plane`, `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`).
- **Phases:** [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.3`, `P1.4`), [Phase 03](../phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md) (`P3.4`, `P3.5`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.2`).

---

## ADR-005: Fixed 28-Role PG 19 Cluster Model & 3-Target `db verify (V1..V8)`

### Status
Accepted

### Context
Creating per-tenant database roles across 5,000 tenant DBs × 4–5 roles/cell spawns 20,000–80,000 entries in `pg_authid` and explodes PgBouncer `(user, database)` pool permutations. Conversely, sharing one runtime role across HTTP and Queue workers allows background bursts to starve interactive HTTP traffic, while running `pg_dump` or tree recursion under `FORCE RLS` without dedicated narrow roles causes self-recursion or incomplete backups. Furthermore, PostgreSQL's `CREATE DATABASE ... TEMPLATE` does not copy `ALTER DATABASE SET` settings.

### Decision
1. **Fixed 28-Role PG 19 Cluster Model (Zero Per-DB Roles):**
   - **25 Cell Roles (5 cell prefixes `cp`, `crm_core`, `office_files`, `comms_social`, `ai_gateway` × 5 roles):**
     1. `<prefix>_owner` (`NOLOGIN`, `NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`) — owns all tables, sequences, and functions in cell schemas.
     2. `<prefix>_migrator` (`LOGIN`, member of `<prefix>_owner`, `statement_timeout=60s`, `lock_timeout=2s`, `idle_in_transaction_session_timeout=30s`, `transaction_timeout=120s`) — executes Laravel migrations.
     3. `<prefix>_maintenance` (`LOGIN`, `statement_timeout=60s`, `lock_timeout=2s`, `idle_in_transaction_session_timeout=30s`) — partition `DETACH CONCURRENTLY`, GC, vacuum, `system` RLS maintenance.
     4. `<prefix>_runtime` (`LOGIN`, `NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`, `statement_timeout=5s`, `lock_timeout=1s`, `idle_in_transaction_session_timeout=10s`, `transaction_timeout=15s`) — HTTP/API/MCP runtime.
     5. `<prefix>_worker` (`LOGIN`, `NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`, `statement_timeout=30s`, `lock_timeout=2s`, `idle_in_transaction_session_timeout=15s`) — Laravel Queue, Outbox, and Wakeup workers (enables isolated PgBouncer/Odyssey per-user connection quotas separate from `*_runtime`).
   - **3 Narrow `BYPASSRLS` Utility Roles (non-superuser, NEVER exposed to HTTP/Queue directly; `L2-37`):**
     1. `org_tree_reader` (`NOLOGIN BYPASSRLS`) — owns `SECURITY DEFINER` read helpers (`org.resolve_visible_companies(uuid, uuid, text)`, `social.search_feed_ids_v1(...)`, `office_ops.resolve_public_booking_token(...)`) plus explicitly documented narrow definer write exceptions (`org.org_tree_meta`, `org.org_dept_closure`, `access.acc_epoch_fence` / `access.verify_epoch_fence_v1` / `access.consume_entity_quota_v1`, where raw runtime DML is revoked).
     2. `flexcrm_archiver` (`LOGIN BYPASSRLS`) — `pg_dump` / `PgDumpArchiveStore` offboarding & backup archives under `FORCE RLS`; explicitly granted **`USAGE` on every schema + `SELECT` on all tables and sequences** (including `ALTER DEFAULT PRIVILEGES` for future partitions across both planes).
     3. `flexcrm_replicator` (`LOGIN REPLICATION BYPASSRLS`) — PG 19 logical replication for `> 50 GB` cluster moves; explicitly granted **`USAGE` on schemas + `SELECT` on all tables/sequences** (including `ALTER DEFAULT PRIVILEGES`) required for initial table copy.
   - **Role Hardening:** SCRAM-SHA-256 authentication only (MD5 banned). Timeouts and `search_path` (excluding `public`) are applied via `ALTER ROLE SET` (guaranteed active on cloned DBs). Provisioning executes `REVOKE ALL ON DATABASE acc_<hex> FROM PUBLIC` and plane-scoped `GRANT CONNECT`. `audit.sys_audit_log` enforces WORM via `REVOKE UPDATE, DELETE` + `BEFORE UPDATE OR DELETE` abort trigger.
   - **RLS Exceptions Allowlist (`rls-exceptions.json`):** Every governed Plane 2 table enforces `ENABLE + FORCE RLS` (including `social.sck_*` after `P0.6` with host `rls_mode => 'enforced'`, versioned by installed `SocKit` capability & selected `rls_mode` in `V5`). Explicit verified exceptions: (a) `flexcrm_control.billing`: **152 production `billium_*` tables** (`151` pre-`PR-2` = `58 A + 59 B + 5 C + 1 D1 + 3 D2a + 2 D2b + 20 D3 + 3 D4`; post-`PR-2` = **`58 A + 60 B (59 pre-PR-2 + 1 PR-2 billium_document_delivery) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (text JSON source_scope::jsonb->>'installationRef'/'sellerRef'/'environment') + 2 D2b (scope_key 4-field canonical JCS via RoutingScope::key() + billium.intent_owner_namespace GUC/allowlist) + 20 D3 (incl. 3 billium_usage_aggregate_* children) + 3 D4 = 152`**) use 8-group `ENABLE` RLS **without `FORCE`** keyed on GUCs `billium.installation_ref`, `billium.seller_ref`, `billium.environment` (NEVER `app.billium_*`); (b) Plane 2: `public.tenant_binding` (cardinality = 1 trusted template/account marker row owned by `cp_owner`), `org.org_tree_meta`, `org.org_entitlement_cache`, and single-tenant `commerce.cmz_*` (host `tcom_*` tables enforce `ENABLE + FORCE RLS`).
2. **3-Target `db verify (V1..V8)` CI Gate (`flexcrm_control`, `template_flexcrm_vN`, `acc_<hex>`):**
   - `V1`: `public` hygiene (`flexcrm_control`: 0 tables/functions; `template_flexcrm_vN`: strictly `public.tenant_binding` with **cardinality = 1 trusted template marker row** `owner_id='tenant-postgres'`; `acc_<hex>`: strictly `public.tenant_binding` with **cardinality = 1 account-bound row** `owner_id='tenant-postgres'`, 0 functions).
   - `V2`: Every non-system `SECURITY DEFINER` function pins `proconfig` `search_path` (accepting `pg_catalog, pg_temp` as well as `pg_catalog, <schema>, pg_temp`) and revokes `EXECUTE` from `PUBLIC`.
   - `V3`: Zero session `pg_advisory_lock`/`pg_try_advisory_lock` on **all tenant request paths** (static scan + runtime `pg_locks` check; scoped explicitly to permit `RecoveryOperator` management connections per `L2-38`).
   - `V4`: Zero network/file/Redis/S3 I/O while `DB::transactionLevel() > 0` on all tenant request paths (preserving `RecoveryOperator` management fence on its dedicated management connection).
   - `V5`: `relrowsecurity AND relforcerowsecurity` on all governed tables (minus signed `rls-exceptions.json`).
   - `V6`: Zero `MATERIALIZED VIEW` (`relkind='m'`) in tenant DBs; all `VIEW`s (`relkind='v'`) declare `security_invoker = true`.
   - `V7`: All `*_runtime`/`*_worker` lack `SUPERUSER`/`BYPASSRLS`/`CREATEDB`/`CREATEROLE`/`REPLICATION` and lack write privs on `public.tenant_binding`; non-superuser `BYPASSRLS` strictly equals `{'org_tree_reader','flexcrm_archiver','flexcrm_replicator'}`; zero MD5 hashes.
   - `V8`: Extensions strictly in `ext` (`citext` absent); zero `btree_gist` indexes on `inet`/`cidr` (PG 19 `pg_upgrade` blocker); zero `DEFAULT` partitions on range-partitioned tables.

### Real-Code Verification / Constraints
- Converges earlier role naming drift (`crm_runtime`/`org_runtime` in R01/R02 vs 25 cell roles in R14) into the single canonical 28-role model across all DDL, PgBouncer configs, and `V1..V8` checks.
- Verified against real `billium` schema: `billium` uses `billium.installation_ref`/`seller_ref`/`environment` GUCs with `ENABLE` (non-`FORCE`) RLS; forcing `FORCE` breaks Billium owner-role reconciliation routines.
- Verified against real `PostgresBindingVerifier.php:76`: checks `pg_has_role` across role memberships and fails if `PUBLIC` holds `CREATE` on database or schema `public`.

### Rejected Alternatives
- *Per-DB dynamic roles:* 20k–80k roles exhaust catalog caches and defeat PgBouncer pooling.
- *Single runtime role shared by HTTP and Queue:* Background spikes exhaust HTTP connection budgets.
- *Running `pg_dump` as table owner under `FORCE RLS`:* Fails with `row_security=off` error or produces silently empty backups.
- *Relying on `ALTER DATABASE SET` on template DB:* Not inherited on `CREATE DATABASE ... TEMPLATE`.

### Affected Cells & Phases
- **Cells:** All 5 macro-cells + `tools/db-verify/`.
- **Phases:** [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.2`, `P1.5`), [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.1`–`P2.3`), [Phase 08](../phases/phase-08-commerce-billing-aifina-seam/PHASE.md) (`P8.2` Billium RLS).

---

## ADR-006: Three-Layer `TestResourceGuard` Solving PG Non-Inheritance of `COMMENT ON DATABASE` on Template Clone

### Status
Accepted

### Context
PostgreSQL's `CREATE DATABASE <dst> TEMPLATE <src>` copies database data files/WAL blocks, but **does NOT copy** cluster-level shared catalog metadata: `COMMENT ON DATABASE` (`pg_shdescription`), `datacl` grants, or `pg_db_role_setting`. In the `P11.2` postmortem, relying on template comment inheritance or in-database marker tables alone left cloned databases indistinguishable from live/dev databases during destructive test teardown, creating a catastrophic `DROP DATABASE` hazard.

### Decision
Enforce a mandatory **Three-Layer `TestResourceGuard`** across all test harnesses, provisioning simulators, and CI runners:
1. **Layer 1 — Unit-Test Network Sinkhole:** Pure unit tests pin DB and Redis hosts to `127.0.0.1:1`, making accidental I/O against any live/local Postgres or Redis instance physically impossible.
2. **Layer 2 — `TEST_RUN_ID` Provenance, Post-Clone Tagging & 4-Factor Destructive Gate:**
   - Every integration/matrix test run generates an 8-hex `TEST_RUN_ID` and names all databases strictly `flexcrm_test_{8hex}_{cp|tpl_vN|acc_16hex}`.
   - `GuardedPostgresProvisioner` immediately executes `COMMENT ON DATABASE <db> IS 'flexcrm_test_run:<8hex>;created_at:<iso>;owner:ci'` post-clone (explicitly compensating for `pg_shdescription` non-inheritance) and appends an `fsync`-flushed entry to `/tmp/flexcrm-test-runs/<8hex>.ndjson`.
   - Every destructive operation (`DROP DATABASE`, `migrate:fresh`, `provision-sim teardown`, `test-reaper`) must pass the **single 4-factor conjunctive gate** (NO `is_sim_resource` or `local`/`staging` bypass; failure aborts immediately with **exit code `99`** before any SQL; `--confirm-db=<db_name>` is an additional check for `provision-sim`):
     1. `APP_ENV === 'testing'`.
     2. Database name matches `^flexcrm_test_[0-9a-f]{8}_(cp|tpl_v[0-9]+|acc_[0-9a-f]{16})$`.
     3. Live `pg_catalog.shobj_description(oid, 'pg_database')` starts with `flexcrm_test_run:`.
     4. Target DB host matches explicit `TEST_GUARD_ALLOWED_HOSTS` allowlist (default `127.0.0.1`, `localhost`, `postgres-test`).
3. **Layer 3 — Crash-Safe Reaper:** Register PHP shutdown and POSIX `SIGINT`/`SIGTERM` cleanup handlers to drop run-scoped test DBs on exit, backed by an idempotent `tools/bin/test-reaper --older-than=120m` sweeping orphaned `flexcrm_test_*` DBs whose `shobj_description` timestamp exceeds 120 minutes.

### Real-Code Verification / Constraints
- Verified PostgreSQL 19 behavior: `CREATE DATABASE ... TEMPLATE ... STRATEGY WAL_LOG` never copies `pg_shdescription`, `datacl`, or `pg_db_role_setting`; post-clone stamping inside `GuardedPostgresProvisioner` is mandatory.
- Enforced by blocking negative test `TestResourceGuardNegativeTest` (`FM-11`), verifying exit code `99` whenever any single factor of the 4-factor gate fails.

### Rejected Alternatives
- *Relying on template `COMMENT ON DATABASE` inheritance:* Silently yields `NULL` on cloned DBs (root cause of `P11.2`).
- *In-DB marker table only:* Breaks on partially cloned DBs, requires connecting inside the DB before drop, and can be copied accidentally by dev backups.
- *Single `APP_ENV=testing` guard:* Vulnerable to misconfigured `.env.testing` pointing at a shared dev/staging host.

### Affected Cells & Phases
- **Cells:** `packages/testkit`, `tools/bin/test-reaper`, `tools/bin/provision-sim`, all 5 macro-cells' test suites.
- **Phases:** [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.5`, `P1.6`), [Phase 02](../phases/phase-02-control-plane-provisioning-tenancy/PHASE.md) (`P2.8`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.2`).

---

## ADR-007: Clean Architecture `Contracts -> []`, Acyclic Sibling DAG & `LocalPortTransactionGuard`

### Status
Accepted

### Context
`apps/crm-core` hosts 9 domain modules (`OrgStructure`, `AccessControl`, `Crm`, `Tasks`, `DynamicProcesses`, `Calendar`, `Attendance`, `TenantCommerce`, `VerticalHost`) plus isolated verticals (`modules/verticals/*`) sharing a single tenant PostgreSQL database. Without hard static and runtime boundaries, shared-DB modular monoliths rapidly devolve into cyclic imports, cross-module `DB::transaction()` coupling that prevents future cell extraction, bloated service providers, and Eloquent models leaking vendor/ORM types into domain layers.

### Decision
1. **Strict Vertical Clean Architecture (`tools/deptrac/layers.yaml`, 0 baseline):**
   - `Contracts: []` — **zero** dependencies (pure interfaces, readonly DTOs, scalar/value types, domain exceptions — not even `packages/*` or `Illuminate\*`).
   - `Domain: [Contracts, ChassisKernel]` — pure domain models, state machines, invariants (zero Eloquent/HTTP/vendor imports).
   - `Application: [Domain, Contracts, ChassisKernel]` — command/query handlers, ports, orchestration.
   - `Infrastructure: [Application, Domain, Contracts, ChassisKernel, ChassisRuntimeWireOutbox, VendorDomainPackages]` — **sole** layer permitted to import `AxiomaSoft\*`, `Tenant\*`, `AzGuard\*`, `Vaulter\*`, `Illuminate\Database\Eloquent\*`, or SQL repositories.
   - `Presentation: [Application, Domain, Contracts, Infrastructure, ChassisKernel]` — Controllers, `FormRequest`, `JsonResource`, MCP tool adapters.
2. **Acyclic Horizontal Sibling DAG (`tools/deptrac/modules-crm-core.yaml`, 0 baseline):**
   - Modules depend strictly on upstream `Contracts` along a DAG verified by Kahn's topological sort in CI (`W-DAG`):

```mermaid
flowchart LR
    ORG["OrgStructure (Contracts)"] --> ACC["AccessControl"]
    ACC --> CRM["Crm"]
    CRM --> TSK["Tasks + DynamicProcesses"]
    CRM --> COM["TenantCommerce"]
    CRM --> OPS["Calendar + Attendance (office_ops)"]
    TSK --> OPS
    OPS --> VH["VerticalHost"]
    COM --> VH
    VH --> V1["Vertical: Construction (vert_construction)"]
    VH --> V2["Future Vertical (vert_slug)"]
```

   - `Crm_Internal` is strictly blind to `Tasks`, `TenantCommerce`, `Calendar`/`Attendance`, and `Vertical_*`.
   - Every vertical occupies its own Deptrac layer (**0 vertical-to-vertical imports**).
   - `VerticalModuleContract` uses **composition** (`implements VerticalModuleContract` + separate `ExtensionPlugin` registration, NEVER `extends ExtensionPlugin`, avoiding PHP fatal `manifest()` return-type collision). Vertical DDL stays strictly in `SchemaSet` / `cp_fleet_migrations` (never inside `DatabaseModuleLifecycle::enable()/uninstall()`).
3. **`LocalPortTransactionGuard` & Zero-Shared-TX Default:**
   - Default cross-module mutations inside `apps/crm-core` publish via Transactional Outbox (`ADR-003`).
   - Synchronous mutating `Local*Adapter` implementations call `LocalPortTransactionGuard::refuseInsideTransaction()` symmetrically with `WireClient::refuseInsideTransaction()`, guaranteeing any module can be extracted to an independent cell by swapping a single DI binding.
   - Narrow atomic pairs (specifically `MeetingPairService` syncing `cal_events` + `crm_activities` + `crm_relations`) require an explicit `#[InTransactionPort]` attribute registered in `architecture/manifests/in-tx-allowlist.json` (**0 allowlist entries permitted for `modules/verticals/*`**).
4. **Laravel Container & Provider Discipline:**
   - `<Module>ServiceProvider <= 80 LOC` (enforced by `ProviderSizeGate`).
   - `extra.laravel.dont-discover: ["*"]`, `withEvents(discover: false)`, and `config/cache.php` `'serializable_classes' => false`.

### Real-Code Verification / Constraints
- Resolves R01 Table 3.1 (0 sibling imports) vs R14 `modules-crm-core.yaml` (acyclic `Contracts`-only DAG): adopts the acyclic `Contracts`-only DAG while preserving `Crm` blindness and `LocalPortTransactionGuard` TX isolation.
- Verified `VerticalModuleContract` PHP fatal signature collision against `packman-plugins`'s `ExtensionPlugin::manifest()`; composition avoids it cleanly.
- Verified Laravel 13 `cache.serializable_classes = false` eliminates PHP object-injection gadgets across Redis cache reads.

### Rejected Alternatives
- *Permitting arbitrary shared `DB::transaction()` across modules:* Creates hidden rollback/lock coupling that blocks cell extraction.
- *100% async for `MeetingPairService`:* Reintroduces AmoCRM/Bitrix24 bidirectional calendar-activity echo loops and split-brain meetings.
- *Allowing `Contracts` to import `packages/*` or Eloquent models:* Couples sibling modules to upstream package upgrades and DB schema details.
- *`extends ExtensionPlugin` for verticals:* Causes PHP fatal return-type incompatibility on `manifest()`.

### Affected Cells & Phases
- **Cells:** All 5 macro-cells (heaviest enforcement in `apps/crm-core` and `modules/verticals/*`).
- **Phases:** [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.1`, `P1.2`, `P1.6`), [Phase 04](../phases/phase-04-crm-core-tasks-dynamic-processes/PHASE.md) (`P4.1`–`P4.9`), [Phase 09](../phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) (`P9.1`–`P9.7`).

---

## ADR-008: Zero-AGPL Object Storage, Hardened 19-Container Docker Compose & OCI SPDX SBOM + SLSA v1 Supply Chain

### Status
Accepted

### Context
Commercial SaaS deployment and Russian enterprise on-premise licensing forbid copyleft AGPLv3 contamination (e.g., `minio/minio`, archived 2026-04-25; `dunglas/mercure` Hub), ODbL Share-Alike map data, commercial-royalty JS packages (`@univerjs-pro/*`, `@tiptap-pro/*`), and known high-severity CVE libraries (`xlsx` 0.18.5, `mammoth`). Furthermore, Vaulter's Content-Addressable Storage (CAS) requires strict conditional write (`If-None-Match: "*"`) atomicity — which `garage` v2.1.0 failed in an 8-racer TOCTOU probe (3–8/8 racers succeeded). Containerized deployments also require immutable root filesystems, zero-downtime secret rotation, and verifiable build provenance.

### Decision
1. **Zero-AGPL S3 CAS Custody & AV:**
   - **Approved S3 Backends:** **SeaweedFS** (Apache-2.0, dev/SMB) and **Ceph RGW** (LGPL) / RU S3 (Yandex/VK/Selectel, prod). RustFS GA (Apache-2.0) is admissible **only** after passing the live 8-racer `S3ConditionalWriteProbeTest`.
   - **Banned Dependencies (CI-enforced):** `minio/minio`, `garage`, `dunglas/mercure`, npm `xlsx` (CVE-2023-30533 / CVE-2024-22363), `mammoth` (CVE-2025-11849), `@univerjs-pro/*`, `@tiptap-pro/*`, OpenStreetMap ODbL datasets, Gotenberg, WeasyPrint.
   - **CAS Custody Invariants:** Startup self-test verifies `PutObject` with `If-None-Match: "*"`; binary upload to S3 MUST complete **before** DB metadata commit (zero I/O in TX). Downloads stream via Nginx `location ^~ /_internal_files/ { internal; add_header Cache-Control "private, no-store" always; }` (`X-Accel-Redirect`). S3 GC enforces strict inequality **`GC_retention_hours > PITR_window_hours + 48h`** (minimum whole-hour setting **`217 h`** at `168 h` PITR — rejecting `216 h`!) preventing dangling blobs after physical PITR.
   - **ClamAV `>= 1.5.5`:** Standalone service over socket/TCP (GPLv2 process boundary), `3584M` memory cap, disk-backed `/tmp/scans` (never tmpfs OOM, never mount over `/etc/clamav`), wired to shipped `Vaulter\Media\Content\ClamAvContentScanner`.
2. **Hardened 19-Container Docker Compose (`29.25 GiB` Total Budget, single root `compose.prod.yaml`):**
   - Every container runs `read_only: true`, `cap_drop: [ALL]`, `security_opt: [no-new-privileges:true]`, non-root UID, and explicit tmpfs mounts.
   - Named volumes use `nocopy: true`; startup migrations/priming synchronize via `flock` (`#[NoDiscard]`).
   - Secrets mount strictly as **directories** (`/run/secrets/<cell>:ro`), never single-file bind mounts, preserving atomic symlink/inode rotation for dual-`kid` HMAC and Ed25519 keys.
   - PHP containers pre-compile OPcache with `opcache.file_cache_read_only=1`.
   - Node `>= 26.13.1` sidecars (`collab-hub :1234/:1235`, `sheets-runtime :3100`, `sheets-realtime :3101`) and `office-files-worker` include `libatomic1`.
   - Typst and hardened LibreOffice `>= 26.2.7` (`--network none`, `MacroSecurityLevel=4`) execute as isolated worker subprocesses **embedded inside `office-files-worker`** (no separate `pdf-renderer` container; peak concurrent renderer memory accounted within the worker cap).
   - PG 19 mounts `/var/lib/postgresql` with `PGDATA=/var/lib/postgresql/19/docker`.
3. **OCI SPDX SBOM + SLSA v1 Provenance & `release-admit`:**
   - All release images build via BuildKit `--sbom=true --provenance=mode=max,version=v1 --output type=oci` (**`docker buildx --load` is banned** because it strips OCI attestation indexes).
   - `verify-oci-attestations.sh` validates SPDX SBOM and SLSA v1 signatures on the OCI archive/registry digest, and `tools/bin/release-admit` enforces `binding_mode === 'live'` and cryptographic `receipt_binding` before promotion.

### Real-Code Verification / Constraints
- Verified Garage v2.1.0 failed 8-racer conditional `PutObject` concurrency testing (`3–8/8` concurrent writes succeeded instead of `1/8`).
- Verified Node `>= 26.13.1` runtime dependency on `libatomic1` in minimal Debian/Alpine images (`office-files-worker` embeds `@vaulter/editor-pro-docx` CLI).
- Verified PG 18/19 official Docker image moved default `PGDATA` layout to `/var/lib/postgresql/<major>/docker` under parent volume `/var/lib/postgresql`.

### Rejected Alternatives
- *MinIO:* AGPLv3 license contamination and archived upstream repository.
- *Garage v2.1.0:* Broken `If-None-Match: "*"` conditional PUT semantics under concurrency.
- *Single-file secret mounts:* Docker caches the old inode after host secret rotation, breaking zero-downtime key rollover.
- *`docker buildx --load`:* Drops SPDX SBOM and SLSA v1 provenance attestations from the Docker daemon image store.

### Affected Cells & Phases
- **Cells:** `infra/docker/`, `apps/office-files`, `tools/supply-chain/`, all 5 macro-cells' Dockerfiles.
- **Phases:** [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.1`, `P1.7`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.1`–`P5.7`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.3`, `P10.4`).

---

## ADR-009: Anti-Decay CI (`tools/bin/gate`), 9 PHPStan 2.3 AST-Facts Collectors & Progressive L0–L3 Agent Context

### Status
Accepted

### Context
Large multi-agent repositories decay along two axes: (1) architectural drift (implicit Eloquent queries, leaked tenant/actor parameters in MCP schemas, missing RLS/tariff checks, broken OpenAPI contracts), and (2) Context Rot — empirical benchmarks (Chroma) show frontier LLM accuracy collapsing from `89%` at `300` tokens to `38%` at `113k` tokens when fed monolithic context dumps (`1.94 MB`).

### Decision
1. **12-Step `tools/bin/gate` Anti-Decay Pipeline (PR-Fast `5.50 m` / Full-Nightly `16.03 m`, fail-closed `tools/bin/impact`):**
   1. Preflight + `S21` vendor migration leak check + AST-Facts git-tree SHA-256 freshness (`< 15 ms`) + `composer check-platform-reqs` (PHP 8.6 + Laravel `^13.44`).
   2. Static invariant suite `W1..W12` + `ChassisProductLiteralTest` + `ProviderSizeGate` (`<= 80 LOC`) + Kahn DAG acyclicity.
   3. ShipMonk Composer Dependency Analyser `1.8.4`.
   4. Deptrac `3.0` Vertical (`layers.yaml`) + Horizontal (`modules-crm-core.yaml`, 0 baseline).
   5. PHPStan `2.3` + Larastan (`noImplicitQueryBuilderCall: true`) + 9 `packman-modules` rules + 9 AST-Facts Collectors (`W9..W12`).
   6. Opis JSON Schema `2.6` + pinned `oasdiff breaking --fail-on ERR` (OpenAPI 3.1 compatibility).
   7. `static-arch/run.php` + `docs-check` (relative link + manifest verification).
   8. Unit tests pinned to `127.0.0.1:1` (`ADR-006`).
   9. PG 19 `db verify` `V1..V8` across 3 targets (`control`, `template`, `account`).
   10. `db matrix` `4x4` + RLS/InitPlan (`T01..T15`) + Provisioning tests.
   11. Child-process `flexcrm-acceptance.sh` (bans `set +e` and `php -r 'assert(...)'` which silently no-ops under `zend.assertions = -1`) + deterministic fault matrix `F01..F15` covering `FM-01..FM-24`.
   12. Docker hardening lint + BuildKit OCI SPDX SBOM / SLSA v1 + `release-admit`.
2. **9 PHPStan 2.3 AST-Facts Collectors (Zero Runtime Reflection, `< 15 ms` Staleness Check):**
   - 5 Edufy baseline collectors (module ports, wire endpoints, outbox events, DB transactions/I-O, config keys) + **4 FlexCRM collectors**:
     - `McpToolBindingCollector` (`W9`): rejects any camelCase or snake_case boundary keys (`tenantId`/`tenant_id`, `accountId`/`account_id`, `companyId`/`company_id`, `actorId`/`actor_id`, `activeRoleId`/`active_role_id`, `scope`, `grants`, `hostScopeHash`, including nested DTO properties) and `float` money fields in MCP tool schemas.
     - `TariffGateCollector`: verifies every tariff-gated route/operation declares a valid `Tariffler` feature/quota key.
     - `AzGuardPermissionCollector`: enforces `AzGuard::authorize()` strictly at Tx0 (`DB::transactionLevel() === 0`) and snake_case `RestrictionResult::deny()` codes (no dots).
     - `RlsMigrationCollector`: validates every new tenant table migration declares `ENABLE + FORCE RLS` (or matches `rls-exceptions.json`), leading `company_id` indexes, and zero `OR` clauses in runtime policies.
3. **Progressive L0–L3 Agent Context (`ctx locate` / `ctx slice`):**
   - **L0:** Root `AGENTS.md <= 2 KB` (invariants, command entrypoints, pointers only).
   - **L1:** `tools/bin/ctx locate <symbol|topic>` (`< 40 ms` from AST-Facts index).
   - **L2:** `tools/bin/ctx slice --compact` (`5–12 KB`, `< 150 ms`) assembling 5 evidence tiers (contract, callers, schema, policy, tests).
   - **L3:** Targeted line-range reads of specific source files only after L1/L2 narrowing.

### Real-Code Verification / Constraints
- PHPStan version harmonized to `^2.3` across all Axioma packages (`P0.6`, `P0.8` lift `<2.3.6` caps in `packman` and `proxyma`).
- Every one of the 24 deterministic failure modes (`FM-01..FM-24`) binds 1:1 to a blocking test inside steps 8–12 (no advisory-only lint warnings).
- `packman/packages/modules/extension.neon` already implements 9 SQL/runtime safety rules — included directly rather than forked.

### Rejected Alternatives
- *Monolithic context packs (`1–2 MB`):* Triggers severe LLM Context Rot (`89% -> 38%` accuracy collapse).
- *Advisory CI warnings or Deptrac baselines `> 0`:* Accumulate permanent architectural debt.
- *`php -r 'assert(...)'` in acceptance scripts:* Silently passes when `zend.assertions = -1` in production PHP 8.6 builds.

### Affected Cells & Phases
- **Cells:** `tools/bin/gate`, `tools/bin/impact`, `tools/bin/ctx`, `tools/phpstan/`, `tools/deptrac/`, all 5 macro-cells.
- **Phases:** [Phase 01](../phases/phase-01-chassis-and-ci-foundation/PHASE.md) (`P1.5`, `P1.6`, `P1.7`), continuously enforced through [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md).

---

## ADR-010: SOTA Multi-Agent Swarm Protocol (`executor != reviewer`, `:ro` Sandbox, `CANDIDATE_SHA`, Adversarial Verifier & Double Review)

### Status
Accepted *(Core sandbox, `CANDIDATE_SHA`, Adversarial Verifier, Phase GREEN Auditor, and 3-State `P10.4` Double Review invariants remain normative; model routing, Stage 0 `context-scout`, `MAX_REVIEW_ROUNDS = 1` cap, and `retrospective-tune` are superseded/extended by [ADR-075](#adr-075-cross-provider-swarm-model-routing-hydrogensol-executors-astraneon-reviewers-swissknifeman-context-scout-pre-flight--anti-review-loop-self-healing-workflow-retrospective-tune).)*

### Context
Empirical agentic engineering studies show two recurring failure modes: (1) self-grading agents (where the same model/session writes code and tests) generate low-value tests (`9.6%` meaningful) and exhibit "desperation vector" reward hacking, and (2) software-level read-only flags (`chmod a-w` or CLI `--mode plan`) can be bypassed via `chmod u+w` or `unlink()` inside an agent shell. Without deterministic merge provenance and cross-family adversarial review, 76 interdependent tasks across 11 phases risk silent regressions and false-positive review churn.

### Decision
1. **Strict `executor != reviewer` Cross-Provider Roster & Concrete 76-Task DAG (Model Routing Superseded by `ADR-075`):**
   - All 76 tasks (`P0.1..P10.4`) declare **strictly concrete `PX.Y` dependencies** (zero phase-shorthand like `P03`) and execute at **`parallel = 1`** inside the `flexcrm` monorepo (external upstream repos in `P0.1`–`P0.6` run in parallel).
   - Mandatory 100% cross-provider primary reviews across all 76 tasks + additional non-author release signer on `P10.4` (exact live CLI IDs governed by `ADR-075`):
     - Executors: `agy/gemini-4-hydrogen-xhigh` (`27`), `agy/gemini-4-hydrogen-high` (`23`), `codex/gpt-6.2-sol` (`20 high + 6 xhigh = 26`) — ZERO `Astra` or `Neon` as executors.
     - Independent Reviewers: `codex/gpt-6.2-astra` (`-s read-only`, `50` cross-provider tasks against Hydrogen) and `agy/gemini-4-neon-{high,xhigh}` (`bwrap`/Docker `:ro` `git archive`, `0 .git`, `25` cross-provider tasks against Sol), plus `P10.4` Mandatory Double Review (`agy/gemini-4-neon-xhigh` cross-provider primary + `codex/gpt-6.2-astra xhigh` additional same-provider, different-model non-author release signer; never same author!).
2. **OS-Level `:ro` Sandbox on `git archive`:**
   - Reviewers never receive direct write access to the working tree or `.git` metadata. The orchestrator exports `CANDIDATE_SHA` via `git archive` (0 `.git` directory) into a temporary directory mounted read-only via Linux `bwrap --ro-bind` (or Docker `:ro`), recording pre- and post-review Merkle tree SHA-256 hashes to prove zero mutation.
3. **Immutable `CANDIDATE_SHA` & Full-Tree Write-Set Verification (`L4-06`, `L4-07`, `L4-08`):**
   - Executor commits an immutable `CANDIDATE_SHA` (or signed multi-repo manifest `(repo, base_sha, candidate_sha)` for multi-repo tasks like `P0.4`; no `--amend`, no rebase after submission).
   - Gate compares the complete candidate tree against each repo's recorded starting commit using NUL-delimited paths (`git diff -z --name-status <start_sha>..<CANDIDATE_SHA>`, covering commits, both sides of renames, deletions, staged/untracked files, rejecting leftover worktree dirtiness) as a strict subset of §2 Locked Write Set, mounting only the task's declared repos writable.
   - Promotion to each repo's named destination ref explicitly checks out `<dest_ref>`, asserts its expected pre-task tip, executes `git merge --ff-only <CANDIDATE_SHA>`, and verifies the final tip equals `<CANDIDATE_SHA>` after all gates and reviewer sign-offs pass.
4. **Adversarial Verifier, 5-Axis Aspect-Slice & Bounded Review Cap (Extended by `ADR-075`):**
   - Every disputed `Blocker`/`Major` finding passes through a deterministic Adversarial Verifier (reproducing via test/AST/SQL probe) to enforce the **Google Tricorder `< 10%` false-positive ceiling**; Verifier dispositions ALWAYS route back to the issuing Reviewer in a strictly **bounded 1-step adjudication** (logged to append-only `review-attempts.jsonl`) for final `APPROVED` sign-off (never straight to merge, `L4-03`).
   - Review focuses along 5 orthogonal Aspect-Slices (Tenancy/RLS, Authz/Tariff, Wire/Outbox/TX, Schema/Migration, Supply-Chain/API).
   - Bounded anti-review-loop ceiling (`ADR-075`): **`MAX_REVIEW_ROUNDS = 1` default** (non-release mechanical closure exception applies ONLY to `P0.1..P10.3`, forbidden on `P10.4`), hard cap **`2`** ONLY on `>= 3 Blocker/Major` or Security/RLS/Data-Loss Blocker or contract/scope mismatch; **`round3 == 0%` hard stop (`D6-2`)** escalating to Human/Architect.
5. **Clean-Context Phase GREEN Auditor & 3-State Mandatory `P10.4` Double Review (`L4-02`, `L4-04`, `L4-19`):**
   - Each phase boundary runs a Clean-Context Phase GREEN Auditor (excluding every author model of that phase) verifying signed task receipts, commit manifests, and `tools/bin/gate` keyed by `FLEXCRM_PROFILE` and integrated tip.
   - Release Gate **`P10.4`** runs in 3 states (freeze 6-block evidence → independent Double Review → supervisor pre-merge signature/manifest validator) and mandates **Double Review** (with zero `CONDITIONAL_PASS_MECHANICAL` bypass): two eligible, distinct non-author reviewers (default for `Sol` executor: cross-provider primary `agy/gemini-4-neon-xhigh` + additional same-provider, different-model non-author signer `codex/gpt-6.2-astra xhigh`; if escalated to any other author, dynamically excluding EVERY model in `P10.4`'s recorded `author_history`) must sign the **exact same `CANDIDATE_SHA` and `FLEXCRM_PROFILE`** with **ZERO single-signer waivers**.

### Real-Code Verification / Constraints
- Verified against `SwarmProtocolSelfTest` (`FM-23`) and `ReleaseAdmitTamperTest` (`FM-24`): tests actively attempt tree mutation inside the reviewer sandbox, out-of-scope file edits, amended SHAs, and single-signer `P10.4` promotion, asserting deterministic rejection.
- Normalized concrete cross-phase DAG frozen across all 76 tasks (`P0.1`–`P10.4`) in [Master Roadmap](../05-MASTER-ROADMAP-AND-EXECUTION.md).

### Rejected Alternatives
- *Same-model self-review or executor-authored acceptance criteria:* High reward-hacking rate and correlated blind spots.
- *Software-only `chmod a-w` / `--mode plan` read-only modes:* Bypassable by shell commands (`chmod u+w`, `unlink`, temp-file rename).
- *Parallel monorepo execution (`parallel > 1`):* Causes migration timestamp collisions, Lockfile/AST-Facts races, and invalidates `--ff-only` `CANDIDATE_SHA` proofs.
- *Single-signer release waivers at `P10.4`:* Unacceptable blast radius for a multi-tenant financial/CRM platform.

### Affected Cells & Phases
- **Cells:** `tools/swarm/`, `.github/` / CI runners, all 5 macro-cells across all 76 execution cards.
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) through [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (culminating in `P10.4`).

---

## ADR-075: Cross-Provider Swarm Model Routing (`Hydrogen`/`Sol` Executors, `Astra`/`Neon` Reviewers), `swissknifeman` `context-scout` Pre-Flight & Anti-Review-Loop Self-Healing Workflow (`retrospective-tune`)

### Status
Accepted

### Context
The initial `ADR-010` roster placed `codex/gpt-6.2-astra` and `codex/gpt-6.2-sol` as executors while pairing `Sol` with same-provider `Astra` for review, omitted a dedicated read-only pre-flight context mapper before executor launch, and allowed unrestricted multi-round review loops without systematic plan feedback. Live CLI verification on `2026-11-30` confirmed availability of distinct Antigravity (`agy models`: `gemini-4-hydrogen-{xhigh,high,medium,low}`, `gemini-4-neon-{xhigh,high}`) and Codex (`codex 0.172.0`: `gpt-6.2-sol`, `gpt-6.2-astra`, `gpt-6.1-terra`) model lines plus the battle-tested `swissknifeman` `context-scout` role (`context-scout.md` + `scout.toml`). Without strict cross-provider executor/reviewer isolation, pre-flight unknown detection, a hard review-round cap, and an automated feedback loop from friction back into upcoming task cards, a 76-task program risks correlated same-provider blind spots, executor guesswork on missing SPIs, and unbounded token-burning review loops.

### Decision
1. **Strict 100% Cross-Provider Model Routing (`76` Tasks, ZERO `Astra` or `Neon` as Executors):**
   - **Executors (`76` tasks total: `63` M1 / `13` Stage 2):**
     - `agy/gemini-4-hydrogen-xhigh` — **27 tasks** (`25` M1 / `2` Stage 2): deep architecture, RLS/DDL, Tenancy/AzGuard/Billing/DMS/AI-MCP/Construction safety (`P0.2..P0.5`, `P1.2, P1.4`, `P2.2..P2.5`, `P3.2, P3.5, P3.7`, `P4.7, P4.8`, `P5.2, P5.3, P5.6`, `P6.2`, `P7.2, P7.3, P7.5..P7.7`, `P8.2`, `P9.6`, `P10.2`).
     - `agy/gemini-4-hydrogen-high` — **23 tasks** (`17` M1 / `6` Stage 2): standard domain modules, manifests, adapters, feeds, projections, billing/vertical logic (`P0.1, P0.7`, `P1.1, P1.6`, `P2.1`, `P3.1, P3.3, P3.4`, `P4.2, P4.3, P4.6`, `P5.1, P5.4`, `P6.3, P6.5`, `P7.1, P7.4`, `P8.3..P8.5`, `P9.1, P9.3, P9.5`).
     - `codex/gpt-6.2-sol` — **26 tasks** (**20 `effort=high`** + **6 `effort=xhigh`**; `21` M1 / `5` Stage 2): precision PHP/Laravel migrations, REST/Sanctum/Reverb/Webhook APIs, upstream alignment PRs, test suites, release harnesses (`xhigh`: `P1.3, P1.5, P1.7, P4.4, P9.4, P10.4`; `high`: `P0.6, P0.8, P2.6..P2.8, P3.6, P4.1, P4.5, P4.9, P5.5, P5.7, P6.1, P6.4, P6.6, P8.1, P8.6, P9.2, P9.7, P10.1, P10.3`).
   - **Independent Reviewers (`100%` cross-provider primary reviews across all 76 tasks + additional non-author release signer on `P10.4`, `M11`/`N03`/`N06`):**
     - **Against all 50 `Hydrogen-*` tasks (`Astra-RO` — Cross-Provider Primary):** `codex -a never exec -s read-only -m gpt-6.2-astra` (**50 tasks**: `41` `effort=high` + `9` `effort=xhigh` on `P2.4, P2.5, P3.5, P3.7, P5.2, P5.3, P7.3, P7.7, P10.2`).
     - **Against 25 `Sol-*` tasks (`Neon-RO` — Cross-Provider Primary):** `agy` inside OS `:ro` `bwrap --unshare-pid` / Docker `--read-only` `git archive` (`0 .git`): `gemini-4-neon-high` (`17` tasks) and `gemini-4-neon-xhigh` (`8` critical harness/security tasks: `P1.7, P2.8, P4.4, P6.4, P6.6, P9.4, P10.1, P10.3`).
     - **Mandatory Final Release Double Review (`P10.4`, `1` task):** Default executor is `codex/gpt-6.2-sol (xhigh)` → `--signer-1` = **`agy/gemini-4-neon-xhigh`** (`:ro` `bwrap`/Docker, 100% cross-provider primary reviewer) **+** `--signer-2` = **`codex/gpt-6.2-astra` (`effort=xhigh`, `-s read-only`)** as the **additional same-provider, different-model (strictly non-author!) release signer**, both signing the identical frozen evidence bundle and candidate manifest digest (`0` single-signer waivers; if `P10.4` escalates to any other author, dynamically exclude EVERY model in `P10.4`'s recorded `author_history` — never same author!).
   - **Author-Excluded `Phase GREEN Auditor`:** Because neither `gpt-6.2-astra` nor `gemini-4-neon-*` authors production code, fresh-context end-of-phase audits use `codex/gpt-6.2-astra (xhigh)` (`-s read-only`) on Hydrogen-only phases (`Phase 07`) and `agy/gemini-4-neon-xhigh` (OS `:ro`) or `codex/gpt-6.2-astra (xhigh)` on mixed phases while dynamically excluding any author in that phase's history.
2. **Stage 0 `swissknifeman` `context-scout` Pre-Flight:**
   - Adopted verbatim from `~/projects/packages/swissknifeman/packages/orch/roles/context-scout.md` (`exec/v1`, read-only `context-map` + `Unknowns:` + optional `json write-set` hint that NEVER widens `§2 Locked Write Set`) and `~/projects/packages/swissknifeman-new/resources/packs/core/agent-profiles/scout.toml` (`urn:skm:execution:role-result:scout:v1`, `policy_profile = "read-only"`, `max_output_tokens = 8000`, `max_result_retries = 1`).
   - **Routing:** Primary **`codex/gpt-6.1-terra` (`effort=medium`)** on all 76 tasks; Fallback / Alternate **`agy/gemini-4-hydrogen-low`** (upgraded to **`agy/gemini-4-hydrogen-medium`** for multi-repo `Phase 00` and integration gate tasks `P7.7`, `P10.1..P10.4`).
   - **Pre-Executor Blocking Unknowns Gate:** `context-scout` reads ONLY the task card's `§1 Minimal Starting Reads` + live repository symbols/callers/tests and emits a concise `context-map` + `Unknowns:`. If `Unknowns:` reports any missing contract, schema, or spec gap that would force executor guesswork, the Orchestrator **STOPS before spawning the Executor**, resolves/tightens the card/spec first, and triggers `retrospective-tune`.
3. **Anti-Review-Loop Protocol (`MAX_REVIEW_ROUNDS = 1`, Hard Cap `2`, `round3 == 0%`, Single Canonical Transition Rules `M11`/`N03`/`N06`):**
   - **Zero-Waste Local Gates & Append-Only Attempt Ledger:** Executor MUST pass 100% of `§5 Executable Bash Gates` (PHPStan, Deptrac, Pest/PHPUnit, RLS/Negative tests, `V1..V8`) locally before emitting `CANDIDATE_SHA`. Every review round, mechanical closure verification, and adjudication step appends one immutable JSONL record to **`storage/hybrid/flexcrm/<TASK_ID>/reviews/review-attempts.jsonl`** (guaranteeing auditable `review_rounds` accounting and tamper-evident `round3 == 0%` enforcement).
   - **Default = Maximum 1 Review Round (`MAX_REVIEW_ROUNDS = 1`):**
     - **Outcome A (`0 Blocker`, `0 Major`):** Immediate **`APPROVED`**. `Minor`/`Nit` items are logged to `PROGRESS.md` or resolved in 1 trivial deterministic commit verified solely by bash gates (**NO re-review**).
     - **Outcome B — Non-Release Mechanical Closure (`P0.1..P10.3` ONLY; FORBIDDEN on `P10.4`!):** For non-release tasks with `1–2` isolated mechanical `Blocker`/`Major` findings (non-systemic, zero security/RLS architecture redesign), Reviewer tags the Round 1 receipt `verdict: "CONDITIONAL_PASS_MECHANICAL"` (`mechanical_closure_allowed: true`, listing exact deterministic closure checks). Executor performs **1 single bounded correction (`max_corrections = 1`)**, re-runs affected deterministic bash gates, and deterministic Verifier validates closure mechanically against diff/tests **WITHOUT launching a 2nd LLM review round** (preserving `L4-03`'s single supervisor approval gate). **Release Gate Exception (`P10.4`):** `CONDITIONAL_PASS_MECHANICAL` is **explicitly prohibited on `P10.4`** — any `Blocker`/`Major` on `P10.4` requires full remediation and fresh `APPROVED` signatures from both release signers.
     - **Bounded 1-Step Adjudication (Disputed `Blocker`/`Major`):** When Executor disputes a `NEEDS_FIXES` `Blocker`/`Major`, the Adversarial Verifier executes in `:ro` sandbox and routes its `CONFIRMED`/`DISPROVED` dispositions back to the **issuing reviewer** for strictly **1 bounded adjudication step** (logged to `review-attempts.jsonl`) to emit a fresh signed `APPROVED` or upheld `NEEDS_FIXES` — never straight to merge (`L4-03`) and never spawning recursive verification loops.
   - **Single Canonical Round-2 Transition Rule (`review_rounds == 2`, Hard Ceiling):** Entering Round 2 is permitted **ONLY** when Round 1 yields: (1) **`>= 3` Blocker/Major findings** (`gte3_blocker_major`), OR (2) **any Security/RLS/Data-Loss Blocker** (`security_rls_data_loss`), OR (3) **fundamental contract/scope mismatch** (`contract_scope_mismatch`) (or any remediated `Blocker`/`Major` on release gate `P10.4` where mechanical closure is disallowed). Round 2 is strictly scoped to Round 1 findings + regression verification.
   - **Round 3 FORBIDDEN (`round3 == 0%` Hard Invariant):** Any Blocker/Major still open after Round 2 triggers an immediate **`D6-2` HARD STOP** and escalation to Human/Architect with the complete `retrospective-tune` dossier and `review-attempts.jsonl` — **NEVER loop a 3rd review round**.
4. **Stage 3 Mandatory Self-Healing Plan-Effectiveness Loop (`retrospective-tune`):**
   - **Automatic Triggers:** Fires immediately whenever (a) ANY task enters exceptional **Round 2 review** (`review_rounds == 2`), (b) `context-scout` emits **`>= 1` blocking `Unknowns:`** caused by unclear/incomplete plan instructions, (c) **`>= 2` tasks in the same phase** fail their first deterministic gate or accumulate `>= 2` Major findings in Round 1, OR (d) at **every Phase Exit Gate** before unlocking the next phase.
   - **4-Step Protocol (Executed Before Dependent/Next-Phase Tasks):**
     1. **Root-Cause Classification:** Assign exact primary cause: `PLAN_AMBIGUITY` | `SCOUT_GAP` | `GATE_GAP` | `MODEL_FIT`.
     2. **Append Structured Telemetry:** Write one JSONL record to **`plan/runtime/plan-retrospective-log.jsonl`** containing `{ts, task_id, executor, reviewer, scout, review_rounds, blocker_count, major_count, root_cause, elapsed_min, adjustment}`.
     3. **Immediate Bounded Adjustment to Upcoming Plan Artifacts:** Without mutating completed tasks' history, tighten `Minimal Reads`/step wording on affected upcoming `PX.Y` cards, promote repeatable defects into deterministic `< 10s` bash gates/CI collectors, or tune effort (`high -> xhigh`) / swap executor family (`Hydrogen <-> Sol`, always recomputing cross-provider reviewer).
     4. **Phase Exit Workflow KPIs:** Verify **`first_pass_approval_rate >= 85%`**, **`round2_exception_rate <= 15%`**, **`round3_rate == 0%`** (hard invariant), and downward-trending `scout_unknown_block_rate`.

### Real-Code Verification / Constraints
- Live CLI verified (`2026-11-30`): `agy models` confirmed `gemini-4-hydrogen-{xhigh,high,medium,low}` and `gemini-4-neon-{xhigh,high}`; `codex 0.172.0` confirmed `gpt-6.2-sol`, `gpt-6.2-astra`, `gpt-6.1-terra`; `agy --help` confirmed `--model`, `--mode`, `--add-dir`, `--output-format json`, `--sandbox` (working directory bound via `bwrap --chdir /review` / `docker run -w /review`, NOT `--workspace`).
- Live `swissknifeman` role verified at `~/projects/packages/swissknifeman/packages/orch/roles/context-scout.md` and `~/projects/packages/swissknifeman-new/resources/packs/core/agent-profiles/scout.toml` (`max_output_tokens = 8000`, `policy_profile = "read-only"`).

### Rejected Alternatives
- *Using `gpt-6.2-astra` or `gemini-4-neon` as production code executors:* Weakens separation of duties and allows same-provider (`Sol -> Astra`) review blind spots.
- *Skipping `context-scout` pre-flight:* Forces frontier executors to waste turns discovering files and silently guessing around unflagged `Unknowns:`.
- *Unbounded `>= 3` review rounds:* Exponentially burns tokens without addressing root causes in task cards or missing deterministic gates.
- *Static plans without `retrospective-tune`:* Repeats identical spec ambiguities and gate gaps across subsequent phases.

### Affected Cells & Phases
- **Cells:** `plan/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`, `plan/05-MASTER-ROADMAP-AND-EXECUTION.md`, `plan/runtime/plan-retrospective-log.jsonl`, `tools/swarm/`, all 76 task cards (`P0.1..P10.4`).
- **Phases:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) through [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md).
