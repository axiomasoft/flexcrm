# S05 — Safety Invariants, Quotas, Upstream PRs & Anti-Decay CI (Global Hub)

> **Aspect Axis 5 of 5:** Unifies all non-negotiable engineering safety invariants, failure-mode countermeasures, operational quota ceilings, upstream Axioma package PR blueprints, and anti-decay CI/runtime discipline into a single fail-closed governance baseline for FlexCRM (`Backend & API-first`, 5 macro-cells, PHP `^8.6`, Laravel `^13.44`, PG `19`, Redis `7`, Laravel Reverb, Packman `0.1.2`).
> **Context-Hygiene Contract:** This hub owns the global taxonomy, cross-cutting summary tables, and defense-in-depth topology. Detailed row-by-row verification matrices, live-verified line numbers, and CI/runtime blueprints live in the 4 modular slices under [`safety/`](#6-granular-slice-index--blocking-gates) — open only the exact slice required for your active `PX.Y` card.
> **Related Specs & ADRs:** [S01 DB/RLS](S01-database-ddl-and-rls-matrix.md) · [S02 Flows](S02-e2e-flows-and-provisioning-scenarios.md) · [S03 Contracts/MCP](S03-contracts-rest-wire-events-mcp.md) · [S04 Access/Tariffs/ACL](S04-access-tariffs-roles-and-dms-acl.md) · [Master ADRs](../DECISIONS.md) · [Master Roadmap](../05-MASTER-ROADMAP-AND-EXECUTION.md)

---

## 1. Defense-in-Depth Safety Pipeline

```mermaid
flowchart LR
    UP["Phase 00: Upstream PRs\n(19 Repos, 0 flexcrm Strings,\nPHP >=8.4 <8.7, L13.44, S21)"]
    CI["Static Anti-Decay CI\n(12-Step Gate, W1..W12, Packman 18 Gates,\n9 AST Collectors, Deptrac 0-Debt)"]
    DB["PG 19 & Multi-DB Guards\n(28 Cluster Roles, FORCE RLS,\nCanonical V1..V8, 4-Factor TestResourceGuard)"]
    DOM["Domain & AI Security\n(Dual-Narrowing, HITL, 152-FZ,\n402-FZ, E2E-14, GIST, KS-2)"]
    REL["Release Gate P10.4\n(6-Block Acceptance Harness,\nOCI SBOM + SLSA v1, Double Review)"]

    UP --> CI
    CI --> DB
    DB --> DOM
    DOM --> REL
```

---

## 2. Unified Invariant Taxonomy (Zero Range Grouping, Zero Unmapped Requirements)

Every engineering requirement inherited from `from-edufy-agent.md`, Edufy `core-ench` + `packs-int` v6.0, `FLEX-2` (functional baseline & postmortems), and Deep Research `R01–R14` is canonically registered below with **zero range grouping** in its owning slice — including individual per-invariant rows for **`К1`, `К2`, `К3`, `К4-M1`, `К4-FULL`, `К5`** (`L3-40`, `B06`), every **`#1..#50`**, every **`S00..S18` + `S21`**, and canonical assertion-ID bindings for **`V1..V8`**:

| Invariant Family | ID Range | Total Individual Rows | Primary Risk Surface | Owning Verification Slice |
|---|---|---:|---|---|
| **Core Architecture Invariants** | `I-1 .. I-10` | 10 | 5-cell boundary, Clean Arch, RLS day-1, zero I/O in TX, JCS/idempotency, K8s/PgBouncer readiness, S3 custody (`217h`), neutral chassis, L0–L3 AI context, `FLEX-2` anti-blockers | [`safety/01-core-and-tenancy-invariants.md`](safety/01-core-and-tenancy-invariants.md) |
| **Edufy Hardened Chassis Specs** | `S00 .. S18` + `S21` | 20 | Swarm execution contract, Wire contention/JCS/deadlines (`budget_ms - 50 > 150`, caller `>= 201ms`, receiver `>= 151ms`), 3-phase custody (`S05` tenant intent before CP call), Outbox deferrals/`IntentWorker`, 28 PG roles, `TenantSqlTransaction`, table leases, container hardening, BFF/S3 custody, static gates, AST-facts (incl. `modules/verticals/*`), supply chain, `S21` vendor migration ban (`vendor/{axiomasoft,knowkit,agentools}/*`) | [`safety/01-core-and-tenancy-invariants.md`](safety/01-core-and-tenancy-invariants.md) & [`safety/04-anti-decay-ci-and-laravel-runtime.md`](safety/04-anti-decay-ci-and-laravel-runtime.md) |
| **Cross-Account Identity & Red Zone** | `Н1..Н4` (4) · **`К1`, `К2`, `К3`, `К4-M1`, `К4-FULL`, `К5` (6 individual rows, `L3-40`, `B06`)** · `D40` (1) | 11 | Single cross-DB key `identity_id`, ban auto-merge by phone/email, non-unique phone/INN, invite email as transport only; individual `К1..К5` assertions/owners/evidence IDs (L1 DB/Redis/WS, L2 RLS, signed Queue/Wire/Actor, **`К4-M1`** tenant PITR `recovery_generation` vs **`К4-FULL`** `FinancialAdmissionTokenPitrTest` in `P8.2`, fail-closed/0-CP-query hot path); zero `/register` in CRM | [`safety/01-core-and-tenancy-invariants.md`](safety/01-core-and-tenancy-invariants.md) |
| **Postmortem & Governance Rules** | `P11.2`, `P17.1`, `D6`, `RDY-02/04/05/08` | 10 | Multi-DB wipe prevention (single 4-factor conjunctive `TestResourceGuard`, zero `is_sim_resource` bypass), ban monolithic JSON context rot (L0–L3 `ctx`), 5 `D6` Hard Stop triggers, CoreX `principal_type` budget-key separation | [`safety/01-core-and-tenancy-invariants.md`](safety/01-core-and-tenancy-invariants.md) & [`safety/04-anti-decay-ci-and-laravel-runtime.md`](safety/04-anti-decay-ci-and-laravel-runtime.md) |
| **Chassis & Multi-DB Failure Modes** | `FM-01 .. FM-28` | 28 | Multi-DB outbox starvation, poison-worker, cross-account Wire replay (`incarnation` + unified `FlexCrm-Context`), Tx0 `BEGIN READ ONLY` + AzGuard joint write root, `COMMENT ON DATABASE` non-inheritance, `ALLOW_CONNECTIONS=false` template verifier trap, `bwrap` `:ro` sandbox, `docker --load` SBOM drop | [`safety/01-core-and-tenancy-invariants.md`](safety/01-core-and-tenancy-invariants.md) |
| **`FLEX-2` Platform Invariants** | `#29 .. #43` | 15 | Stateless containers, `TenantContext`-only scoping, `signup_key` idempotency (`409 signup_key_conflict`), saga `DROP` compensation, `TenantStorage::disk()`, `Н1/Н2/Н4`/`К1..К5`/`<=60s` SSO revoke, immutable FX, `bigint` money, 4-col FX `UNIQUE`, ODbL ban | [`safety/01-core-and-tenancy-invariants.md`](safety/01-core-and-tenancy-invariants.md) |
| **`FLEX-2` Domain Safety Invariants** | `#1 .. #28`, `#44 .. #50` | 35 | Tasks DAG/FSM/KPI/RRULE (`#1..#4`), Social polls `k>=5`/ack/timeline (`#5..#8`), Calendar GIST/DST/secrets (`#9..#13`), Marketing consent/RFC 8058/AI ban (`#14..#18`), Smart Processes zero-DDL/graph/pinning (`#19..#23`), AI HITL/JCS/152-FZ zero raw PII in Redis (`#24..#28`), Attendance TK RF/zero-surveillance/`geo_ip_control_enabled`/T-13 `НН` 0-min (`#44..#50`) | [`safety/02-domain-security-and-ai-invariants.md`](safety/02-domain-security-and-ai-invariants.md) |
| **Deep Research Domain Security** | `DS-01 .. DS-15` | 15 | 402-ФЗ Legal Hold `PurgeDriveStepAction` pre-lookup `set_config`, 152-ФЗ RKN #83110/St.21, 4-layer prompt-injection defense, 5-contour Dual-Narrowing + unified risk enum, `dispatch_authorized && !replayed && localCAS`, `E2E-14` serialized grant lock + Tx2 54-FZ intents, RU 22% VAT & original fiscal line `taxPoint`, KS-2 anti-overbilling trigger + `ai_pxm.claim_send_locked_v1`, `att_absences` GIST, `message_kind='internal_whisper'`, `k>=5` unattributable polls, Reverb `acl_version` late-intent fence, CSV CWE-1236, DOCX zip-bomb, WORM Merkle audit | [`safety/02-domain-security-and-ai-invariants.md`](safety/02-domain-security-and-ai-invariants.md) |

---

## 3. Operational Quota Ceilings & Safety Thresholds

Full commercial plan/slot limits (Classes A–D, `Solo`/`SMB Pro`/`Enterprise` matrix, `null` unlimited, canonical `402 quota_exceeded`, and `access.consume_{entity,account}_quota_v1`) are canonically owned by [`S04` / `access/01-tariff-catalog-and-quotas.md`](access/01-tariff-catalog-and-quotas.md). The non-negotiable safety quotas (`#16..#23`) and platform operational safety ceilings enforced outside commercial plan tables are pinned here:

| Quota / Threshold Key | Canonical Value / Rule | Class / Enforcement Point | Owning Task |
|---|---|---|---|
| `#16` `ai.mcp_calls_per_hour` | `1,000` / PAT | Class D / Rate · `McpHub` `CanonicalToolRegistry::call` (`429 rate_limit_exceeded`) | `P7.2` |
| `#17` `ai.tool_calls_per_day` | `5,000` / PAT | Class D / Rate · `McpHub` `CanonicalToolRegistry::call` (`429 rate_limit_exceeded`) | `P7.2` |
| `#18` `ai.agents_max` (`ai.agents.max`) | `1` (solo) / `5` (pro) / `50` (ent) | Class B · `Tariffler` `PoolMode::Capacity` (`402 quota_exceeded`) | `P7.3` |
| `#19` `ai.confirm_token_ttl_minutes` | `5 min` (`300s` hard ceiling) | Ops Security · `ConfirmationGate::prepare` (`CHECK <= 300s`) | `P7.3` |
| `#20` `ai.tool_dedupe_ttl_hours` | `24 h` | Ops Security · `ai_tool_dedupe` (`at1:` replay retention) | `P7.3` |
| `#21` `intl.dadata_requests_per_day` | `1,000` / `10,000` / `50,000` / company | Class D / Rate · `AddressSuggestProvider` via `Proxyma` (`429 rate_limit_exceeded`) | `P4.1` |
| `#22` `att.work_schedules_max` (`attendance.work_schedules.max`) | `20` (solo/pro) / `100` (ent) / company | Class C · `WorkScheduleService::createSchedule` (`402 quota_exceeded`) | `P9.2` |
| `#23` `att.timesheet_history_months` (`attendance.timesheet_history_months`) | `"12"` (solo) / `"36"` (pro) / **`null`** (ent unlimited, `L2-28`) | Class A / Param · `TimesheetService::getPeriod` (`403 tariff_feature_disabled`) | `P9.2` |
| **Cell Autovacuum Ceiling** | `autovacuum_max_workers >= 10`, `vacuum_scale_factor = 0.02`, lag alert `> 24h` | PG 19 cell ops profile (`compose.prod.yaml`) | `P1.6`, `P2.3` |
| **Tenant Cell Move Threshold** | `<= 50 GB` `pg_dump`/`pg_restore -j` (`<= 30m` downtime); `> 50 GB` PG 19 logical replication (`flexcrm_replicator` + unconditional `REFRESH SEQUENCES`) | `control-plane/Provisioning` runbook | `P2.3`, `P2.4` |
| **`storage_mb` Accounting Drift** | Incremental `StorageGauge` (`storage.active_bytes` separate from `storage.legal_hold_bytes`) + nightly reconciliation, drift `<= 1%` | `office-files` + `control-plane/Entitlements` | `P3.3`, `P5.2` |
| **Provisioning Saga & Revoke SLO** | Saga resume `<= 15 min` (alert `> 1h`); SSO + Reverb WS revoke `<= 60s` (`<= 5s` WS kick target) | `control-plane` + `comms-social` | `P2.2`, `P2.4`, `P6.5` |
| **Sync Secret & FX Retention** | CalDAV/external sync secret rotation `180d` soft / alert `> 365d`; FX retention `>= 3y` (retries `5/15/60m`); `geo_cities` clone budget `<= 200,000` rows | `crm-core/Calendar` + `TenantCommerce` | `P4.1`, `P9.1` |
| **Attendance Statutory Constants** | `att.auto_close_threshold_hours = 16`, `att.correction_grace_hours = 72` | `crm-core/Attendance` global ops constants | `P9.2` |
| **S3 GC vs PITR Retention Law (`L1-16`, `L3-43`)** | **`GC_retention_hours > PITR_window_hours + 48h`** (strict inequality → minimum whole-hour setting **`217h`** at `168h` PITR; test rejects `216h` and accepts `217h`!) | `S12` · `S3GcRetentionMathTest` | `P1.6`, `P5.1` |

---

## 4. Upstream Ecosystem PR Summary & Zero-`flexcrm`-String Law

- **Total Ecosystem Scope:** **19 repositories** — **17** in `~/projects/packages/*` + **1** private candidate (`/home/vostrikov/projects/edufy/.private/agentools-platform`) + **1** new standalone repository (`~/projects/packages/controllm`, created in `P0.7` with `base_sha: null`, `status: "created_in_P0.7"`).
- **Hard Product-Neutrality Law (`I-8` / `W3` / `ADR-002`):** **ZERO (`0`) lines containing `flexcrm`, `FlexCrm`, `edufy`, `school_id`, or vertical literals (`construction`, `smeta`, `ks2`, `402-fz`)** are permitted anywhere inside `~/projects/packages/*`, `.private/agentools-platform`, or monorepo `packages/*`. Enforced mechanically by `ZeroLeakageGate` (explicit 3-outcome scanner — 0 bare `! grep` under `set -e`, `L1-28`) and `ChassisProductLiteralTest`. Every upstream fix is strictly a reusable SPI, version alignment, schema parameterization, or bug fix shared across FlexCRM, FlexCMS, and Edufy.
- **Phase 00 Execution Summary (`P0.1 .. P0.8`):** `P0.1..P0.6` execute in parallel across independent external repositories; `P0.7` splits into M1-blocking **`P0.7a`** (`controllm` + `commerz` `brick/math ^1.0` co-install + **`billium` `PR-0`** schema relocation & 151-table RLS) vs Stage 2 `full` **`P0.7b`** (`billium` `PR-1`/`PR-2` & `commerz` `ORD-01`, `L1-26`); `P0.8` reruns Packman's 18-gate suite against immutable candidate SHAs + Stage 3 cold qualification across all 5 FlexCRM cells plus isolated FlexCMS/Edufy fixtures before tagging stable releases (`L1-32`) and freezing 40-hex SHAs into `architecture/manifests/private-packages.json`.
- **Zero-AGPL / Zero-Royalty / CVE Hard Bans (CI Enforced):** `minio/minio`, `dunglas/mercure`, `garage` (failed 8-racer `If-None-Match` CAS TOCTOU), `xlsx` (CVE-2023-30533 / CVE-2024-22363), `mammoth` (CVE-2025-11849), `@tiptap-pro/*`, `@univerjs-pro/*`, `docx-templates`, commercial `docxtemplater`, Gotenberg, WeasyPrint, OpenStreetMap ODbL / public Nominatim.
- **Research #14 Closure (`14/14 Absorbed`):** Report `14` ([`../research/14-package-ecosystem-customization-and-corex-flexcms-convergence.txt`](../research/14-package-ecosystem-customization-and-corex-flexcms-convergence.txt)) is closed and fully absorbed in [`safety/03-upstream-packages-pr-blueprint.md`](safety/03-upstream-packages-pr-blueprint.md) (including all 15 explicitly rejected Report 13 hallucinations, `Q1..Q4` placement laws, Packman 18 gates, and `"conflict": {"axiomasoft/corex": "*"}`).

---

## 5. Mandatory Anti-Decay CI & Release Gate Summary

| Gate Layer | Mechanical Standard | Failure Mode Blocked | Detail Slice |
|---|---|---|---|
| **Laravel Runtime Boot** | Laravel `^13.44`, PHP `^8.6`, `dont-discover: ["*"]`, `withEvents(discover: false)`, `cache.serializable_classes = false`, `S21` `auto_load_migrations = false` (`vendor/{axiomasoft,knowkit,agentools}/*` = 0, `L1-33`), `ServiceProvider <= 80 LOC` | Undeterministic boot, un-RLS'd vendor tables, RCE on `APP_KEY` leak | [`safety/04`](safety/04-anti-decay-ci-and-laravel-runtime.md) |
| **12-Step `tools/bin/gate`** | `W1..W12`, canonical `V1..V8` (with assertion IDs), `S21`, Packman **18 gates** (`L1-38`), 9 PHPStan 2.3 AST-Facts Collectors (including `modules/verticals/*`, `L3-27`), Larastan `noImplicitQueryBuilderCall: true`, ShipMonk `1.8.4`, 0-baseline vertical+horizontal Deptrac (`Contracts -> []`), pinned `oasdiff breaking --fail-on ERR` | Architectural drift, cross-module TX leaks, MCP boundary spoofing, silent API breaks | [`safety/04`](safety/04-anti-decay-ci-and-laravel-runtime.md) |
| **Hardened Runtime & Supply Chain** | 19-container `29.25 GiB` root `compose.prod.yaml` (shared `office-files-worker` `1792M` admission limit: `3×256M` PHP + `2×384M` Typst/LO + `256M` OS; ClamAV `3584M`, `L3-42`), `read_only`, `cap_drop: [ALL]`, `nocopy` + `flock`, dir-mount secrets, `libatomic1`, BuildKit OCI SPDX SBOM + SLSA v1 (ban `--load`) | Copy-up races, stale rotated secrets, ClamAV OOM, unattested prod images | [`safety/04`](safety/04-anti-decay-ci-and-laravel-runtime.md) |
| **Release Acceptance & Swarm** | Child-process 6-block `flexcrm-acceptance.sh` (0 `set +e`, 0 `php assert`, unified `FLEXCRM_PROFILE`), immutable multi-repo `CANDIDATE_SHA` manifest (`git merge --ff-only`), `bwrap`/Docker `:ro` reviewer sandbox, `executor != reviewer`, 3-state Double Review on `P10.4` | Test theater, self-grading AI loops, post-signature commit tampering | [`safety/04`](safety/04-anti-decay-ci-and-laravel-runtime.md) |

---

## 6. Granular Slice Index & Blocking Gates

| Slice File | Exact Responsibility | Primary Phases |
|---|---|---|
| [`safety/01-core-and-tenancy-invariants.md`](safety/01-core-and-tenancy-invariants.md) | Complete individual verification tables for `I-1..I-10`, Edufy `S00..S18` + `S21`, `Н1..Н4`, **individual `К1`, `К2`, `К3`, `К4-M1`, `К4-FULL`, `К5` rows (`L3-40`, `B06`)**, `#29..#43`, `P11.2`/`P17.1`, and 28 deterministic chassis/multi-DB failure modes (`FM-01..FM-28`) | `P01`, `P02`, `P03`, `P10` |
| [`safety/02-domain-security-and-ai-invariants.md`](safety/02-domain-security-and-ai-invariants.md) | Complete individual verification tables for all 35 remaining `FLEX-2` invariants (`#1..#28`, `#44..#50`) and 15 Deep Research domain/AI/financial/compliance security groups (`DS-01..DS-15`) | `P04`, `P05`, `P06`, `P07`, `P08`, `P09`, `P10` |
| [`safety/03-upstream-packages-pr-blueprint.md`](safety/03-upstream-packages-pr-blueprint.md) | Per-repository live-verified PR blueprint across all 19 ecosystem repos (`~/projects/packages/*` + `.private/agentools-platform` + new `controllm`), exact verified paths & line numbers, Pest vs PHPUnit runners, Stage 3 FlexCMS/Edufy fixtures, `P0.1..P0.8` mapping, and Research #14 Closure (`14/14 Absorbed`) | `P00` (`P0.1..P0.8`), `P02`–`P09` |
| [`safety/04-anti-decay-ci-and-laravel-runtime.md`](safety/04-anti-decay-ci-and-laravel-runtime.md) | Laravel `>=13.44` + PHP 8.6 + Reverb/Queue/Migration discipline, single 4-factor conjunctive `TestResourceGuard`, 12-step `tools/bin/gate` (`W1..W12`, canonical `V1..V8` assertion-ID registry, `S21`, Packman 18 gates), 9 PHPStan 2.3 Collectors (`modules/verticals/*`), L0–L3 `ctx`, 19-container `29.25 GiB` Docker + OCI SBOM/SLSA v1, 6-block `flexcrm-acceptance.sh` | `P01`, `P10` (enforced on all `P01..P10` PRs) |
