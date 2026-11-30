# FlexCRM Execution Roster, Multi-Agent Swarm Protocol & `/goal` Orchestrator Launch Prompt

> **Program:** FlexCRM Backend & API-First Monorepo (`apps/{central,crm,files,comms,ai}`) + 19 Axioma Ecosystem Packages (**77 mechanical tasks**, `P0.1..P10.4`).
> **Companion Indexes:** [`README.md`](README.md) · [`05-MASTER-ROADMAP-AND-EXECUTION.md`](05-MASTER-ROADMAP-AND-EXECUTION.md) · [`DECISIONS.md`](DECISIONS.md) · [`decisions/01-chassis-packages-corex.md`](decisions/01-chassis-packages-corex.md) (`ADR-010`, `ADR-075`) · [`specs/S01`](specs/S01-database-ddl-and-rls-matrix.md) · [`specs/S02`](specs/S02-e2e-flows-and-provisioning-scenarios.md) · [`specs/S03`](specs/S03-contracts-rest-wire-events-mcp.md) · [`specs/S04`](specs/S04-access-tariffs-roles-and-dms-acl.md) · [`specs/S05`](specs/S05-safety-invariants-quotas-and-upstream-prs.md) · [`specs/safety/04-anti-decay-ci-and-laravel-runtime.md`](specs/safety/04-anti-decay-ci-and-laravel-runtime.md)
> **Governance Lineage (`ADR-010` + `ADR-075`):** Builds on Edufy `packs-int` v6.0 (`CANDIDATE_SHA` no-amend lifecycle, true OS `:ro` `bwrap`/Docker review sandboxes, Mandatory Double Review) + `FLEX-2` (**Adversarial Verifier** `<10%` FP cap, author-excluded **Phase GREEN Auditor**, **`D6` 5 Hard Stop Triggers**, L0–L3 zero-noise context discipline) and enforces **`ADR-075`**: **100% cross-provider model routing** (`Hydrogen`/`Sol` executors → `Astra`/`Neon` reviewers, ZERO `Astra`/`Neon` executors), **Stage 0 `swissknifeman` `context-scout` pre-flight**, **Anti-Review-Loop (`MAX_REVIEW_ROUNDS = 1`, rare cap `2`, `round3 == 0%`)**, and **Stage 3 `retrospective-tune` self-healing plan-effectiveness loop**.

---

## 1. Cross-Provider Model Roster & Strict `executor != reviewer` Law (`ADR-075`)

Every single task in `P0.1..P10.4` enforces **100% cross-provider primary reviews** and strict separation of duties: no model family, provider, or execution session may ever act as primary reviewer for its own commit (**ZERO** `Astra` or `Neon` executors; **ZERO** same-provider executor/primary-reviewer pairs), and the orchestrator **never edits production code directly**. On the final release gate (`P10.4`, default executor `codex/gpt-6.2-sol (xhigh)`), **`agy/gemini-4-neon-xhigh (:ro)`** serves as the 100% cross-provider primary signer and **`codex/gpt-6.2-astra (xhigh, -s read-only)`** serves as the **additional same-provider, different-model non-author release signer** (both dynamically excluding every model in `P10.4`'s recorded `author_history`).

> [!IMPORTANT]
> **Supervisor Control-Plane State Boundary (`B09` / `L4-20`):** ALL supervisor-owned state — `preflight-baseline.json`, `contracts-n1-baseline.tar`, `PROGRESS.md`, `handoff.md`, `candidate-manifest.json`, `changed_files.json`, `reviews/` verdicts/receipts/`review-attempts.jsonl`, `integration/` receipts, `author_history`, signing material, pinned Ed25519 public-key fingerprints (`phase00_receipt_pubkey_sha256`), and frozen `P10.4` acceptance evidence — MUST live strictly under **`${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}`**, **OUTSIDE every executor write mount** (`/home/vostrikov/projects/flexcrm`, `/home/vostrikov/projects/packages/*`, `/home/vostrikov/projects/edufy/.private/*`). No executor ever receives read/write access to `$FLEXCRM_SUPERVISOR_STATE_DIR`.

| Role | Live Verified CLI Selector & Sandbox (`2026-11-30`) | Scope / Count | Mandate & Non-Negotiable Constraints |
|---|---|---:|---|
| **Supervisor-Orchestrator** | **Gemini 4 Hydrogen** *(orchestration control loop)* | **76** (orchestration) | Drives the 76-task DAG, runs Stage 0 `context-scout`, runs ALL acceptance gates personally on immutable `CANDIDATE_SHA`, constructs ONE immutable OS `:ro` bundle per candidate SHA (`git archive`, `0 .git`), invokes Reviewers, Adversarial/Mechanical Verifier & Phase GREEN Auditor, executes Stage 3 `retrospective-tune` (`plan/runtime/plan-retrospective-log.jsonl`), executes checked symbolic-branch `git merge --ff-only` & Post-Convergence Tag Operation (`B15`), maintains `${FLEXCRM_SUPERVISOR_STATE_DIR}` state (`PROGRESS.md`, `preflight-baseline.json`, receipts), enforces `D6` Hard Stops. **NEVER writes production task code manually.** |
| **Context Scout (`Stage 0`)** | Primary: `codex/gpt-6.1-terra` (`effort=medium`, `-s read-only`) · Fallback: `agy/gemini-4-hydrogen-low` (`agy/gemini-4-hydrogen-medium` for multi-repo `P00`, `P7.7`, `P10.*` inside `:ro` sandbox) | **76** (pre-flight) | Runs BEFORE Executor using `swissknifeman` `context-scout` `exec/v1` contract (`packages/orch/roles/context-scout.md` + `swissknifeman-new/resources/packs/core/agent-profiles/scout.toml`, `policy_profile="read-only"`, `max_output_tokens=8000`). Reads ONLY `§1 Minimal Starting Reads` + live repo files → emits `context-map` + `Unknowns:` + optional `json write-set` hint (never widens `§2`). Programmatically validated for `<= 8000` output tokens + `Unknowns:` presence; any blocking `Unknowns:` HALTS executor launch until plan/spec is clarified and `retrospective-tune` records the fix. |
| **Executor — Deep Arch / Security (`Hydrogen-XHigh`)** | `agy/gemini-4-hydrogen-xhigh` (declared repos only) | **27 tasks** (`25` M1 / `2` Stage 2) | Deep multi-file synthesis, RLS/DDL, Tenancy/AzGuard/Billing/DMS/AI-MCP/Construction safety, fault-injection (`P10.2`). Reviewed 100% cross-provider by `codex/gpt-6.2-astra` (`-s read-only`). |
| **Executor — Standard Domain / Adapters (`Hydrogen-High`)** | `agy/gemini-4-hydrogen-high` (declared repos only) | **23 tasks** (`17` M1 / `6` Stage 2) | Standard domain modules, manifests, adapters, feeds, projections, billing/vertical logic. Reviewed 100% cross-provider by `codex/gpt-6.2-astra` (`-s read-only`). |
| **Executor — Precision Code / API / Gates (`Sol-High` / `Sol-XHigh`)** | `codex/gpt-6.2-sol` (`effort=high`: **20**; `effort=xhigh`: **6**; `-s workspace-write`, declared repos only) | **26 tasks** (`21` M1 / `5` Stage 2) | Precision PHP/Laravel migrations, Wire/Testing/CI gates (`P1.3, P1.5, P1.7`), Wakeup/SavedViews (`P4.4`), Construction core (`P9.4`), REST/Sanctum/Reverb/Webhook APIs, upstream alignment (`P0.6, P0.8`), release harnesses (`P10.1, P10.3, P10.4`). Primary review 100% cross-provider by `agy/gemini-4-neon-{high,xhigh}` (`:ro` `bwrap`/Docker). |
| **Independent Primary Reviewer — Against Hydrogen (`Astra-RO`)** | `codex -a never exec --skip-git-repo-check -s read-only -m gpt-6.2-astra` (`effort=high`: **41**; `effort=xhigh`: **9** on critical security/RLS/kernel/gate cards) | **50 tasks** (+ `P10.4` 2nd signer) | 100% cross-provider primary review of every `Hydrogen-XHigh` and `Hydrogen-High` candidate inside Codex OS `-s read-only` sandbox on the unified `:ro` bundle (`0 .git`). **ZERO `Astra` production code authorship.** |
| **Independent Primary Reviewer — Against Sol (`Neon-RO`)** | `agy` (`bwrap --unshare-pid --ro-bind` / Docker `--read-only`, `0 .git`) · `gemini-4-neon-high` (**17**) / `gemini-4-neon-xhigh` (**8**) | **25 tasks** (+ `P10.4` 1st signer) | 100% cross-provider primary review of every `Sol-High` / `Sol-XHigh` candidate (`P0.6..P10.3`) inside kernel-enforced OS `:ro` archive (`0 .git`). **ZERO `Neon` production code authorship.** |
| **Release Gate (`P10.4`)** | **Mandatory Double Review:** Primary cross-provider `agy/gemini-4-neon-xhigh` (`:ro`) **+** additional same-provider, different-model non-author `codex/gpt-6.2-astra` (`effort=xhigh`, `-s read-only`) | **1 task** (`P10.4`) | Default executor is `codex/gpt-6.2-sol (xhigh)`. **RELEASE-TASK EXCEPTION (`B02` / `L4-03`):** `P10.4` NEVER advances via mechanical closure (`CONDITIONAL_PASS_MECHANICAL` forbidden) or post-approval minor fix! EVERY final `P10.4` `candidate_manifest_sha256` & `evidence_digest` MUST hold **two actual `APPROVED` receipts** (`blocker == 0 && major == 0`) from eligible distinct non-author signers dynamically excluding **EVERY model in `P10.4`'s `author_history`** (3rd-signer fallback `agy/gemini-4-hydrogen-xhigh` `:ro` ONLY if both `Astra` & `Neon` were ever author-excluded; else `D6-4` Hard Stop). |
| **Adversarial / Mechanical Closure Verifier** | `:ro` Non-Author Cross-Check (`agy/gemini-4-neon-high` for `Hydrogen/Astra` pairs; `codex/gpt-6.2-astra` `-s read-only` for `Sol/Neon` pairs) | Triggered on non-release `CONDITIONAL_PASS_MECHANICAL` or disputed `NEEDS_FIXES` | (1) On **non-release** Round 1 Outcome B (`1–2` isolated mechanical defects with `mechanical_closure_allowed: true`, **FORBIDDEN on `P10.4`**), deterministically verifies the 1 bounded correction against diff + passing bash gates **without launching Round 2 LLM review** (`MAX_REVIEW_ROUNDS = 1`). (2) On disputed `NEEDS_FIXES` `Blocker`/`Major`, runs **at most 1 bounded adjudication step per review round** (`adjudication_attempts <= 1`), attempting to disprove against primary code/DDL/SPIs/logs (`CONFIRMED \| DISPROVED`), routing dispositions **back to the issuing reviewer** for final `APPROVED` or `NEEDS_FIXES` ruling (**NEVER routes straight to merge!** `L4-03`; no infinite re-dispute loop!) and enforcing `< 10%` FP cap (`>= 10` findings sliding window). |
| **Phase GREEN Auditor** | Fresh-context `:ro` Non-Author Auditor (excludes ALL author models in that phase): **Ordinary phases `00, 01, 04, 06, 08, 09` → `effort=high`** (`codex/gpt-6.2-astra (high)` or `agy/gemini-4-neon-high :ro`); **Security / M1 / GA phases `02, 03, 05, 07, 10` → `effort=xhigh`** (`codex/gpt-6.2-astra (xhigh)` on Hydrogen-only `Phase 07`; `codex/gpt-6.2-astra (xhigh)` or `agy/gemini-4-neon-xhigh :ro` on `02, 03, 05, 10`) | **11 phases** (`Phase 00..10`) | Invoked in a **brand-new context ONLY after the closing task of a phase** (`P0.8, P1.7, P2.8, P3.7, P4.9, P5.7, P6.6, P7.7, P8.6, P9.7, P10.4` — distinct from mid-phase `retrospective-tune` and distinct on `Phase 10` from pre-merge `P10.4` Release Double Review!). Receives supervisor-owned signed receipts, manifests, diffs, `PHASE.md`, `PROGRESS.md`, `preflight-baseline.json`, `plan-retrospective-log.jsonl` KPIs, and exit evidence. Binds `GREEN` to immutable **`(phase, profile, phase_close_tips)`** verified by ancestry (`git merge-base --is-ancestor`) at release (`M13` / `L4-19`). `RED` after 1 remediation round triggers `D6-3`. |

### Profile Split Parity (`--profile=m1-mvp` vs `--profile=full`)

| Execution Profile | Phases Included | `Hydrogen-XHigh` (→ `Astra-RO`) | `Hydrogen-High` (→ `Astra-RO`) | `Sol` (`high` + `xhigh` → `Neon-RO`) | Total Tasks | Release Gate |
|---|---|---:|---:|---:|---:|---|
| **`--profile=m1-mvp`** | `P00..P07` (`59`) + `P10` (`4`) | **25** (`24` + `P10.2`) | **17** | **21** (`16 high` + `5 xhigh`; `20` `Neon-RO` + `P10.4` Double) | **63** | `P10.4` Double Review (`Neon-XHigh + Astra-XHigh`, `skipped == 0`) |
| **Stage 2 Delta** | `P08` (`6`) + `P09` (`7`) | **2** (`P8.2`, `P9.6`) | **6** (`3` + `3`) | **5** (`4 high` + `1 xhigh`) | **13** | Merges into `P10.1` for `--profile=full` |
| **`--profile=full`** | `P00..P10` (All 11 phases) | **27** | **23** | **26** (`20 high` + `6 xhigh`; `25` `Neon-RO` + `P10.4` Double) | **76** | `P10.4` Double Review (`Neon-XHigh + Astra-XHigh`, `skipped == 0`) |

---

## 2. Complete 76-Task Master Execution Matrix (`P0.1` .. `P10.4`, `ADR-075`)

> [!IMPORTANT]
> **Repository Parallelism, Context Scout & DAG Law:**
> - Inside `/home/vostrikov/projects/flexcrm`, parallelism is **strictly `parallel = 1`** across Phases `01..10` and `P0.8` (sequential candidate branches + ff-only merges, preventing lockfile/schema/manifest collisions).
> - Parallel execution is permitted **ONLY** in `Phase 00` across disjoint external package repositories with zero DAG edge: **`P0.1`, `P0.2`, `P0.3`, `P0.4`, `P0.5`, `P0.6`** may run concurrently (`parallel <= 6`). `P0.7` waits for `P0.1`; `P0.8` joins `P0.1..P0.7` and enters `flexcrm` (`parallel = 1`).
> - **Stage 0 `context-scout` Default (`swissknifeman` `context-scout`, read-only, `<= 8K` tokens):** Primary `codex/gpt-6.1-terra (medium)` on ALL 76 tasks; Fallback `agy/gemini-4-hydrogen-low` (`H-low`), upgraded to `agy/gemini-4-hydrogen-medium` (`H-med`) on multi-repo Phase 00 (`P0.1..P0.8`) and integration gate tasks (`P7.7`, `P10.1..P10.4`).
> - Every dependency below is a **concrete `PX.Y` task ID** (zero phase-shorthand, verified acyclic DAG): `P2.6 → P2.4`, `P4.4 → P6.3`, `P5.6 → P9.2`, `P7.1 → P8.5`; `P2.7` defines a fail-closed `SearchReadProjectorPort` bound to live `FieldPolicyEnforcer` in `P3.5` (zero cycle); `P6.6` qualifies the KnowKit purge consumer contract & outage path while `P7.7` verifies live successful purge after `P7.6`; `P0.7` runs `P0.7a` (`controllm` + `commerz`/`billium` `PR-0` co-install) under `--profile=m1-mvp` and adds `P0.7b` (`billium` `PR-1`/`PR-2` + `commerz` `ORD-01`) under `--profile=full`.

### Phase 00 — Runtime Alignment & Upstream Package PRs ([`PHASE.md`](phases/phase-00-runtime-and-upstream-prs/PHASE.md))

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P0.1` | [`P0.1-tariffler-php86-s21-d6-pr1-pr9.md`](phases/phase-00-runtime-and-upstream-prs/P0.1-tariffler-php86-s21-d6-pr1-pr9.md) | `Phase 00` | `packages/tariffler` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `—` | Parallel (`P0.1..P0.6`) | `M1` |
| `P0.2` | [`P0.2-tenant-search-path-drop-and-pooling-prs.md`](phases/phase-00-runtime-and-upstream-prs/P0.2-tenant-search-path-drop-and-pooling-prs.md) | `Phase 00` | `packages/tenant` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `—` | Parallel (`P0.1..P0.6`) | `M1` |
| `P0.3` | [`P0.3-azguard-php86-cache-salt-and-spi-prs.md`](phases/phase-00-runtime-and-upstream-prs/P0.3-azguard-php86-cache-salt-and-spi-prs.md) | `Phase 00` | `packages/azguard` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `—` | Parallel (`P0.1..P0.6`) | `M1` |
| `P0.4` | [`P0.4-vaulter-family-php86-uuid-legalhold-s21-prs.md`](phases/phase-00-runtime-and-upstream-prs/P0.4-vaulter-family-php86-uuid-legalhold-s21-prs.md) | `Phase 00` | `packages/vaulter{,-collaboration,-sheets,-editor-pro,-ai}` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `—` | Parallel (`P0.1..P0.6`) | `M1` |
| `P0.5` | [`P0.5-ai-stack-l13-mcp-pgvector-agenthub-prs.md`](phases/phase-00-runtime-and-upstream-prs/P0.5-ai-stack-l13-mcp-pgvector-agenthub-prs.md) | `Phase 00` | `.private/agentools-platform`, `packages/{knowkit,agenthub}` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `—` | Parallel (`P0.1..P0.6`) | `M1` |
| `P0.6` | [`P0.6-comms-social-packman-alignment-prs.md`](phases/phase-00-runtime-and-upstream-prs/P0.6-comms-social-packman-alignment-prs.md) | `Phase 00` | `packages/{chatom,sockit,packman}` | `gpt-6.1-terra (m) / H-med` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `—` | Parallel (`P0.1..P0.6`) | `M1` |
| `P0.7` | [`P0.7-monetization-commerz-billium-controllm-bootstrap.md`](phases/phase-00-runtime-and-upstream-prs/P0.7-monetization-commerz-billium-controllm-bootstrap.md) | `Phase 00` | `packages/{commerz,billium,controllm}` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P0.1` | External serial | `M1 (P0.7a: controllm + commerz/billium PR-0 co-install) / Stage 2 (P0.7b: billium PR-1/PR-2 + commerz ORD-01)` |
| `P0.8` | [`P0.8-corex-proxyma-lockset-s21-dry-run.md`](phases/phase-00-runtime-and-upstream-prs/P0.8-corex-proxyma-lockset-s21-dry-run.md) | `Phase 00` | `packages/{corex,proxyma}`, `flexcrm` | `gpt-6.1-terra (m) / H-med` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P0.1, P0.2, P0.3, P0.4, P0.5, P0.6, P0.7` | `parallel = 1` | `M1` |

### Phase 01 — Monorepo Chassis, 5 Macro-Cells & Anti-Decay CI ([`PHASE.md`](phases/phase-01-chassis-and-ci-foundation/PHASE.md))

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P1.1` | [`P1.1-monorepo-5-cells-manifests-shared-contracts.md`](phases/phase-01-chassis-and-ci-foundation/P1.1-monorepo-5-cells-manifests-shared-contracts.md) | `Phase 01` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P0.8` | `parallel = 1` | `M1` |
| `P1.2` | [`P1.2-chassis-packages-kernel.md`](phases/phase-01-chassis-and-ci-foundation/P1.2-chassis-packages-kernel.md) | `Phase 01` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P1.1` | `parallel = 1` | `M1` |
| `P1.3` | [`P1.3-chassis-packages-wire-jcs-idempotency.md`](phases/phase-01-chassis-and-ci-foundation/P1.3-chassis-packages-wire-jcs-idempotency.md) | `Phase 01` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (xhigh)` | `agy/gemini-4-neon-high (:ro)` | `P1.2` | `parallel = 1` | `M1` |
| `P1.4` | [`P1.4-chassis-packages-outbox-multidb-dirty-set.md`](phases/phase-01-chassis-and-ci-foundation/P1.4-chassis-packages-outbox-multidb-dirty-set.md) | `Phase 01` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P1.2, P1.3` | `parallel = 1` | `M1` |
| `P1.5` | [`P1.5-chassis-packages-runtime-and-testing-guard.md`](phases/phase-01-chassis-and-ci-foundation/P1.5-chassis-packages-runtime-and-testing-guard.md) | `Phase 01` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (xhigh)` | `agy/gemini-4-neon-high (:ro)` | `P1.4` | `parallel = 1` | `M1` |
| `P1.6` | [`P1.6-hardened-docker-hybrid-and-seaweedfs-compose.md`](phases/phase-01-chassis-and-ci-foundation/P1.6-hardened-docker-hybrid-and-seaweedfs-compose.md) | `Phase 01` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P1.5` | `parallel = 1` | `M1` |
| `P1.7` | [`P1.7-anti-decay-ci-gate-9-collectors-and-l0-l3-ctx.md`](phases/phase-01-chassis-and-ci-foundation/P1.7-anti-decay-ci-gate-9-collectors-and-l0-l3-ctx.md) | `Phase 01` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (xhigh)` | `agy/gemini-4-neon-xhigh (:ro)` | `P1.6` | `parallel = 1` | `M1` |

### Phase 02 — Control Plane, Provisioning Trigger & 2-Level Tenancy ([`PHASE.md`](phases/phase-02-control-plane-provisioning-tenancy/PHASE.md))

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P2.1` | [`P2.1-control-plane-provisioning-identity-ddl-and-anchor.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.1-control-plane-provisioning-identity-ddl-and-anchor.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P1.7` | `parallel = 1` | `M1` |
| `P2.2` | [`P2.2-global-identity-h1-h4-central-idp-and-revocation.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.2-global-identity-h1-h4-central-idp-and-revocation.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P2.1` | `parallel = 1` | `M1` |
| `P2.3` | [`P2.3-golden-template-28-cluster-roles-and-fleet-runner.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.3-golden-template-28-cluster-roles-and-fleet-runner.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P2.1` | `parallel = 1` | `M1` |
| `P2.4` | [`P2.4-provision-account-command-saga-and-compensation.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.4-provision-account-command-saga-and-compensation.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P2.2, P2.3, P2.6` | `parallel = 1` | `M1` |
| `P2.5` | [`P2.5-safe-tenant-runtime-l2-extensionref-and-6-guc-cte.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.5-safe-tenant-runtime-l2-extensionref-and-6-guc-cte.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P2.1, P2.3` | `parallel = 1` | `M1` |
| `P2.6` | [`P2.6-org-structure-ltree-holding-depts-and-rls.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.6-org-structure-ltree-holding-depts-and-rls.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P2.5` | `parallel = 1` | `M1` |
| `P2.7` | [`P2.7-org-rest-api-h4-invites-and-account-switcher.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.7-org-rest-api-h4-invites-and-account-switcher.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P2.2, P2.6` | `parallel = 1` | `M1` |
| `P2.8` | [`P2.8-provision-sim-cli-and-multidb-rls-e2e-suite.md`](phases/phase-02-control-plane-provisioning-tenancy/P2.8-provision-sim-cli-and-multidb-rls-e2e-suite.md) | `Phase 02` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-xhigh (:ro)` | `P2.4, P2.7` | `parallel = 1` | `M1` |

### Phase 03 — Central Tariff Kernel (`Tariffler`) & Hybrid RBAC / Role Switching (`AzGuard`) ([`PHASE.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/PHASE.md))

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P3.1` | [`P3.1-entitlements-tariffler-37-tables-slots-and-spis.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.1-entitlements-tariffler-37-tables-slots-and-spis.md) | `Phase 03` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P2.8` | `parallel = 1` | `M1` |
| `P3.2` | [`P3.2-ed25519-entitlement-snapshot-epoch-sync-and-middleware.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.2-ed25519-entitlement-snapshot-epoch-sync-and-middleware.md) | `Phase 03` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P3.1` | `parallel = 1` | `M1` |
| `P3.3` | [`P3.3-quota-enforcement-classes-b-c-d-and-overquota-grace.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.3-quota-enforcement-classes-b-c-d-and-overquota-grace.md) | `Phase 03` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P3.2` | `parallel = 1` | `M1` |
| `P3.4` | [`P3.4-access-schema-azguard-dynamic-roles-and-system-catalog.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.4-access-schema-azguard-dynamic-roles-and-system-catalog.md) | `Phase 03` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P2.6, P3.2` | `parallel = 1` | `M1` |
| `P3.5` | [`P3.5-hybrid-azguard-pipeline-active-role-dsd-and-fls.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.5-hybrid-azguard-pipeline-active-role-dsd-and-fls.md) | `Phase 03` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P3.4` | `parallel = 1` | `M1` |
| `P3.6` | [`P3.6-access-rest-api-switch-role-fanout-and-explain.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.6-access-rest-api-switch-role-fanout-and-explain.md) | `Phase 03` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P3.5` | `parallel = 1` | `M1` |
| `P3.7` | [`P3.7-six-stage-security-matrix-and-provision-sim-upgrade.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.7-six-stage-security-matrix-and-provision-sim-upgrade.md) | `Phase 03` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P3.3, P3.6` | `parallel = 1` | `M1` |
| `P3.8` | [`P3.8-arch-refactoring-actions-services-repositories.md`](phases/phase-03-tariffs-hybrid-rbac-role-switching/P3.8-arch-refactoring-actions-services-repositories.md) | `Phase 03` | `flexcrm` | — | `agy/gemini-4-neon-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P3.7` | `parallel = 1` | `M1` |

### Phase 04 — Core CRM, Dynamic Tasks & Zero-DDL Strategy C Processes ([`PHASE.md`](phases/phase-04-crm-core-tasks-dynamic-processes/PHASE.md))

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P4.1` | [`P4.1-crm-companies-requisites-contacts-m2m-and-pipelines.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.1-crm-companies-requisites-contacts-m2m-and-pipelines.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P3.8` | `parallel = 1` | `M1` |
| `P4.2` | [`P4.2-crm-requests-optional-leads-deals-and-stage-transitioner.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.2-crm-requests-optional-leads-deals-and-stage-transitioner.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P4.1` | `parallel = 1` | `M1` |
| `P4.3` | [`P4.3-crm-partitioned-timeline-activities-inbox-and-rollups.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.3-crm-partitioned-timeline-activities-inbox-and-rollups.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P4.2, P4.4` | `parallel = 1` | `M1` |
| `P4.4` | [`P4.4-unified-wakeup-driver-and-packman-saved-views.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.4-unified-wakeup-driver-and-packman-saved-views.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (xhigh)` | `agy/gemini-4-neon-xhigh (:ro)` | `P3.8` | `parallel = 1` | `M1` |
| `P4.5` | [`P4.5-tasks-core-projects-sprints-fsm-checklists-and-timelogs.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.5-tasks-core-projects-sprints-fsm-checklists-and-timelogs.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P4.2, P4.4` | `parallel = 1` | `M1` |
| `P4.6` | [`P4.6-tasks-pg19-cycle-dag-templates-and-dst-rrule.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.6-tasks-pg19-cycle-dag-templates-and-dst-rrule.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P4.5` | `parallel = 1` | `M1` |
| `P4.7` | [`P4.7-dynamic-processes-dag-engine-safe-ast-and-approvals.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.7-dynamic-processes-dag-engine-safe-ast-and-approvals.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P4.4, P4.5` | `parallel = 1` | `M1` |
| `P4.8` | [`P4.8-smart-processes-zero-ddl-strategy-c-and-projections.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.8-smart-processes-zero-ddl-strategy-c-and-projections.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P4.7` | `parallel = 1` | `M1` |
| `P4.9` | [`P4.9-crm-tasks-rest-api-mcp-contributors-and-e2e-gate.md`](phases/phase-04-crm-core-tasks-dynamic-processes/P4.9-crm-tasks-rest-api-mcp-contributors-and-e2e-gate.md) | `Phase 04` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P4.3, P4.6, P4.8` | `parallel = 1` | `M1` |

### Phase 05 — Digital Office DMS, Sheets, Collab & Templates (`Vaulter*`) ([`PHASE.md`](phases/phase-05-digital-office-dms-vaulter/PHASE.md))

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P5.1` | [`P5.1-vaulter-core-cas-sodium-clamav-and-streaming-delivery.md`](phases/phase-05-digital-office-dms-vaulter/P5.1-vaulter-core-cas-sodium-clamav-and-streaming-delivery.md) | `Phase 05` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P3.8` | `parallel = 1` | `M1` |
| `P5.2` | [`P5.2-vaulter-closure-acl-permission-driver-and-402fz-legal-hold.md`](phases/phase-05-digital-office-dms-vaulter/P5.2-vaulter-closure-acl-permission-driver-and-402fz-legal-hold.md) | `Phase 05` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P5.1` | `parallel = 1` | `M1` |
| `P5.3` | [`P5.3-vaulter-collaboration-hocuspocus-and-4vector-revocation.md`](phases/phase-05-digital-office-dms-vaulter/P5.3-vaulter-collaboration-hocuspocus-and-4vector-revocation.md) | `Phase 05` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P5.2` | `parallel = 1` | `M1` |
| `P5.4` | [`P5.4-vaulter-sheets-univer-sidecars-projections-and-csv-guard.md`](phases/phase-05-digital-office-dms-vaulter/P5.4-vaulter-sheets-univer-sidecars-projections-and-csv-guard.md) | `Phase 05` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P5.2, P5.3` | `parallel = 1` | `M1` |
| `P5.5` | [`P5.5-vaulter-editor-pro-docx-cli-and-zip-bomb-guard.md`](phases/phase-05-digital-office-dms-vaulter/P5.5-vaulter-editor-pro-docx-cli-and-zip-bomb-guard.md) | `Phase 05` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P5.2, P5.3` | `parallel = 1` | `M1` |
| `P5.6` | [`P5.6-document-templates-typst-ooxml-ast-and-hardened-libreoffice.md`](phases/phase-05-digital-office-dms-vaulter/P5.6-document-templates-typst-ooxml-ast-and-hardened-libreoffice.md) | `Phase 05` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P5.1, P5.5` | `parallel = 1` | `M1` |
| `P5.7` | [`P5.7-office-files-rest-wire-mcp-and-dms-e2e-gate.md`](phases/phase-05-digital-office-dms-vaulter/P5.7-office-files-rest-wire-mcp-and-dms-e2e-gate.md) | `Phase 05` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P5.4, P5.5, P5.6` | `parallel = 1` | `M1` |

### Phase 06 — Comms, Messenger (`Chatom`), Feed (`SocKit`), Events, Audit & Reverb ([`PHASE.md`](phases/phase-06-comms-messenger-feed-events-audit/PHASE.md))

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P6.1` | [`P6.1-chatom-three-spaces-messenger-and-vaulter-pointers.md`](phases/phase-06-comms-messenger-feed-events-audit/P6.1-chatom-three-spaces-messenger-and-vaulter-pointers.md) | `Phase 06` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P3.8, P0.6` | `parallel = 1` | `M1` |
| `P6.2` | [`P6.2-entity-discussions-acl-sync-and-whisper-barrier.md`](phases/phase-06-comms-messenger-feed-events-audit/P6.2-entity-discussions-acl-sync-and-whisper-barrier.md) | `Phase 06` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P6.1` | `parallel = 1` | `M1` |
| `P6.3` | [`P6.3-company-feed-sockit-gate-requires-ack-and-anon-polls.md`](phases/phase-06-comms-messenger-feed-events-audit/P6.3-company-feed-sockit-gate-requires-ack-and-anon-polls.md) | `Phase 06` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P4.4, P6.1` | `parallel = 1` | `M1` |
| `P6.4` | [`P6.4-events-audit-worm-partitioned-log-and-merkle-roots.md`](phases/phase-06-comms-messenger-feed-events-audit/P6.4-events-audit-worm-partitioned-log-and-merkle-roots.md) | `Phase 06` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-xhigh (:ro)` | `P3.8` | `parallel = 1` | `M1` |
| `P6.5` | [`P6.5-notifications-and-laravel-reverb-tenant-ws-intents.md`](phases/phase-06-comms-messenger-feed-events-audit/P6.5-notifications-and-laravel-reverb-tenant-ws-intents.md) | `Phase 06` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P6.1, P6.2, P6.3, P6.4` | `parallel = 1` | `M1` |
| `P6.6` | [`P6.6-comms-tariff-gating-6phase-gdpr-erasure-and-contracts.md`](phases/phase-06-comms-messenger-feed-events-audit/P6.6-comms-tariff-gating-6phase-gdpr-erasure-and-contracts.md) | `Phase 06` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-xhigh (:ro)` | `P6.2, P6.3, P6.5` | `parallel = 1` | `M1` |

### Phase 07 — AI-Native MCP Hub, Agents (`AgenTools`), Office AI, RAG (`KnowKit`), `ControLLM` & `AgentHub` ([`PHASE.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md)) — *M1 Core MVP Gate*

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P7.1` | [`P7.1-ai-metering-controllm-rate-cards-and-wire-v2-cas.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/P7.1-ai-metering-controllm-rate-cards-and-wire-v2-cas.md) | `Phase 07` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P3.8, P0.7` | `parallel = 1` | `M1` |
| `P7.2` | [`P7.2-mcp-hub-stateless-server-and-progressive-discovery.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/P7.2-mcp-hub-stateless-server-and-progressive-discovery.md) | `Phase 07` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P4.9, P5.7, P6.6, P7.1` | `parallel = 1` | `M1` |
| `P7.3` | [`P7.3-agent-runtime-dual-narrowing-hitl-and-152fz-pii.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/P7.3-agent-runtime-dual-narrowing-hitl-and-152fz-pii.md) | `Phase 07` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P7.1, P7.2` | `parallel = 1` | `M1` |
| `P7.4` | [`P7.4-agenthub-rust-sidecar-and-chatom-ai-bridge.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/P7.4-agenthub-rust-sidecar-and-chatom-ai-bridge.md) | `Phase 07` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P7.3, P6.6` | `parallel = 1` | `M1` |
| `P7.5` | [`P7.5-office-ai-bridge-vaulter-ai-4barriers-and-reverb-stream.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/P7.5-office-ai-bridge-vaulter-ai-4barriers-and-reverb-stream.md) | `Phase 07` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P5.7, P7.2, P7.3` | `parallel = 1` | `M1` |
| `P7.6` | [`P7.6-knowledge-rag-knowkit-halfvec-ocr-and-live-acl.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/P7.6-knowledge-rag-knowkit-halfvec-ocr-and-live-acl.md) | `Phase 07` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P5.7, P6.6, P7.2` | `parallel = 1` | `M1` |
| `P7.7` | [`P7.7-unified-mvp-mcp-catalog-and-m1-security-gate.md`](phases/phase-07-ai-mcp-hub-agents-and-rag/P7.7-unified-mvp-mcp-catalog-and-m1-security-gate.md) | `Phase 07` | `flexcrm` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P7.4, P7.5, P7.6` | `parallel = 1` | `M1` *(Gate)* |

### Phase 08 — Tenant Commerce (`Commerz`), SaaS Billing (`Billium`) & `AiFina` Seam ([`PHASE.md`](phases/phase-08-commerce-billing-aifina-seam/PHASE.md)) — *Stage 2*

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P8.1` | [`P8.1-tenant-commerce-commerz-b2b-quotes-and-deal-sync.md`](phases/phase-08-commerce-billing-aifina-seam/P8.1-tenant-commerce-commerz-b2b-quotes-and-deal-sync.md) | `Phase 08` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P3.7, P4.9, P5.7, P0.7b` | `parallel = 1` | `Stage 2` |
| `P8.2` | [`P8.2-saas-billing-billium-160-tables-rls-and-admission-token.md`](phases/phase-08-commerce-billing-aifina-seam/P8.2-saas-billing-billium-160-tables-rls-and-admission-token.md) | `Phase 08` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P3.7, P0.7b` | `parallel = 1` | `Stage 2` |
| `P8.3` | [`P8.3-ru-taxes-22pct-54fz-psp-drivers-and-upd-docs.md`](phases/phase-08-commerce-billing-aifina-seam/P8.3-ru-taxes-22pct-54fz-psp-drivers-and-upd-docs.md) | `Phase 08` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P8.2, P5.7` | `parallel = 1` | `Stage 2` |
| `P8.4` | [`P8.4-tariffler-billable-feed-to-billium-usage-and-replay.md`](phases/phase-08-commerce-billing-aifina-seam/P8.4-tariffler-billable-feed-to-billium-usage-and-replay.md) | `Phase 08` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P8.2, P8.3` | `parallel = 1` | `Stage 2` |
| `P8.5` | [`P8.5-central-flex1-storefront-ord01-and-pre-psp-refund-freeze.md`](phases/phase-08-commerce-billing-aifina-seam/P8.5-central-flex1-storefront-ord01-and-pre-psp-refund-freeze.md) | `Phase 08` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P7.1, P8.2, P8.3` | `parallel = 1` | `Stage 2` |
| `P8.6` | [`P8.6-accounting-mapper-aifina-export-seam-and-contracts.md`](phases/phase-08-commerce-billing-aifina-seam/P8.6-accounting-mapper-aifina-export-seam-and-contracts.md) | `Phase 08` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P8.1, P8.4, P8.5` | `parallel = 1` | `Stage 2` |

### Phase 09 — Office Wave 1.5 (`Calendar`, `Attendance`), `VerticalHost` & Reference Vertical `Construction` ([`PHASE.md`](phases/phase-09-office-wave15-and-vertical-construction/PHASE.md)) — *Stage 2*

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P9.1` | [`P9.1-calendar-dst-rrule-gist-booking-and-meeting-pair.md`](phases/phase-09-office-wave15-and-vertical-construction/P9.1-calendar-dst-rrule-gist-booking-and-meeting-pair.md) | `Phase 09` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P4.9` | `parallel = 1` | `Stage 2` |
| `P9.2` | [`P9.2-attendance-tk-rf-144fz-gist-absences-and-t13-export.md`](phases/phase-09-office-wave15-and-vertical-construction/P9.2-attendance-tk-rf-144fz-gist-absences-and-t13-export.md) | `Phase 09` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P4.9, P5.6` | `parallel = 1` | `Stage 2` |
| `P9.3` | [`P9.3-vertical-host-composition-seam-and-zero-pollution-gates.md`](phases/phase-09-office-wave15-and-vertical-construction/P9.3-vertical-host-composition-seam-and-zero-pollution-gates.md) | `Phase 09` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P4.9, P5.7, P7.7` | `parallel = 1` | `Stage 2` |
| `P9.4` | [`P9.4-vert-construction-core-16-tables-ks2-ks3-and-rls.md`](phases/phase-09-office-wave15-and-vertical-construction/P9.4-vert-construction-core-16-tables-ks2-ks3-and-rls.md) | `Phase 09` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (xhigh)` | `agy/gemini-4-neon-xhigh (:ro)` | `P9.3` | `parallel = 1` | `Stage 2` |
| `P9.5` | [`P9.5-vert-construction-421pr-smeta-agenthub-and-univer.md`](phases/phase-09-office-wave15-and-vertical-construction/P9.5-vert-construction-421pr-smeta-agenthub-and-univer.md) | `Phase 09` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-high` | `codex/gpt-6.2-astra (high)` | `P9.4, P7.7` | `parallel = 1` | `Stage 2` |
| `P9.6` | [`P9.6-proxyma-external-egress-joint-claim-and-ukep-submit.md`](phases/phase-09-office-wave15-and-vertical-construction/P9.6-proxyma-external-egress-joint-claim-and-ukep-submit.md) | `Phase 09` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (high)` | `P9.4, P9.5, P0.8` | `parallel = 1` | `Stage 2` |
| `P9.7` | [`P9.7-wave15-vertical-rest-mcp-and-e2e-qualification.md`](phases/phase-09-office-wave15-and-vertical-construction/P9.7-wave15-vertical-rest-mcp-and-e2e-qualification.md) | `Phase 09` | `flexcrm` | `gpt-6.1-terra (m) / H-low` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-high (:ro)` | `P9.1, P9.2, P9.6` | `parallel = 1` | `Stage 2` |

### Phase 10 — E2E Qualification, Fault-Injection & Double Review Release Gate ([`PHASE.md`](phases/phase-10-e2e-qualification-and-release-gate/PHASE.md)) — *M1 & Full Release Gate*

| Task ID | Task Card | Phase | Repo(s) | Context Scout | Executor | Independent Reviewer | Concrete Dependencies | Parallelism | Profile |
|---|---|---|---|---|---|---|---|---|---|
| `P10.1` | [`P10.1-provisioning-scenario-matrix-and-clean-install-gate.md`](phases/phase-10-e2e-qualification-and-release-gate/P10.1-provisioning-scenario-matrix-and-clean-install-gate.md) | `Phase 10` | `flexcrm` | `gpt-6.1-terra (m) / H-med` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-xhigh (:ro)` | `P7.7, P8.6, P9.7` *(M1: `P7.7`)* | `parallel = 1` | `M1 + Full` |
| `P10.2` | [`P10.2-fault-injection-concurrency-rls-and-50-invariants-suite.md`](phases/phase-10-e2e-qualification-and-release-gate/P10.2-fault-injection-concurrency-rls-and-50-invariants-suite.md) | `Phase 10` | `flexcrm` | `gpt-6.1-terra (m) / H-med` | `agy/gemini-4-hydrogen-xhigh` | `codex/gpt-6.2-astra (xhigh)` | `P10.1` | `parallel = 1` | `M1 + Full` |
| `P10.3` | [`P10.3-benchmarks-hardened-compose-oci-sbom-and-contract-freeze.md`](phases/phase-10-e2e-qualification-and-release-gate/P10.3-benchmarks-hardened-compose-oci-sbom-and-contract-freeze.md) | `Phase 10` | `flexcrm` | `gpt-6.1-terra (m) / H-med` | `codex/gpt-6.2-sol (high)` | `agy/gemini-4-neon-xhigh (:ro)` | `P10.1, P10.2` | `parallel = 1` | `M1 + Full` |
| `P10.4` | [`P10.4-unified-6block-acceptance-harness-and-double-review-gate.md`](phases/phase-10-e2e-qualification-and-release-gate/P10.4-unified-6block-acceptance-harness-and-double-review-gate.md) | `Phase 10` | `flexcrm` + all 19 external repos | `gpt-6.1-terra (m) / H-med` | `codex/gpt-6.2-sol (xhigh)` | **Double Review: `agy/gemini-4-neon-xhigh (:ro)` + `codex/gpt-6.2-astra (xhigh)`** | `P10.3` | `parallel = 1` | `M1 + Full` |

---

## 3. Mandatory Preflight Gate (Execute Before `P0.1`)

The Supervisor-Orchestrator **MUST** execute all 3 preflight checks cleanly before launching `P0.1` with a single explicit `FLEXCRM_PROFILE` (`m1-mvp` or `full` — **never silently defaulted**). Any failure is an immediate **`D6` Hard Stop** — **silent fallback to the author model or overwriting an existing baseline is strictly forbidden**.

### 3.1 Live Multi-Provider Availability Probe & `swissknifeman` `context-scout` Check (`ADR-075`, `B07`, `B09`)

Verify live reachability and **exact allowlisted serving model identity (`==`, NEVER prefix/substring match!)** for ALL verified CLI selectors (`codex`: `gpt-6.2-sol`, `gpt-6.2-astra`, `gpt-6.1-terra`; `agy`: `gemini-4-hydrogen-{xhigh,high,medium,low}`, `gemini-4-neon-{high,xhigh}`) using the **exact same OS `:ro` sandbox selector (`bwrap` with capability probe + `$AGY_BIN_DIR` & auth config mounts, OR hardened Docker `--read-only -w /review` fallback on `bwrap` absence OR userns/capability failure)** used for review and fallback scouting, storing ALL probe artifacts strictly under `${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}` outside every executor write mount:

```bash
set -euo pipefail
: "${FLEXCRM_PROFILE:?FLEXCRM_PROFILE must be set explicitly to m1-mvp or full}"
case "$FLEXCRM_PROFILE" in m1-mvp|full) ;; *) echo "Invalid FLEXCRM_PROFILE: $FLEXCRM_PROFILE" >&2; exit 1 ;; esac

SUPERVISOR_STATE_DIR="${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}"
case "$SUPERVISOR_STATE_DIR" in
  /home/vostrikov/projects/flexcrm|/home/vostrikov/projects/flexcrm/*|/home/vostrikov/projects/packages|/home/vostrikov/projects/packages/*|/home/vostrikov/projects/edufy/.private|/home/vostrikov/projects/edufy/.private/*)
    echo "FORBIDDEN: FLEXCRM_SUPERVISOR_STATE_DIR must reside OUTSIDE every executor write mount: $SUPERVISOR_STATE_DIR" >&2
    exit 1
    ;;
esac
mkdir -p "${SUPERVISOR_STATE_DIR}/preflight" plan/runtime
PROBE_NONCE="$(php -r 'echo bin2hex(random_bytes(8));')"

# Helper: probe real bwrap capability (userns/mount), not just binary presence (B07 / L4-15)
can_run_bwrap() {
  command -v bwrap >/dev/null 2>&1 \
    && bwrap --unshare-pid --ro-bind /usr /usr --ro-bind /bin /bin \
         --ro-bind /lib /lib --ro-bind /lib64 /lib64 -- /bin/true >/dev/null 2>&1
}

# Build read-only bwrap mounts for agy binary dir (e.g. ~/.local/bin) & auth config (never mounting live repos rw!)
AGY_BIN="$(command -v agy)"
AGY_BIN_DIR="$(dirname "$AGY_BIN")"
AGY_AUTH_MOUNTS=()
for cfg_dir in "${AGY_CONFIG_DIR:-${HOME}/.config/agy}" "${HOME}/.local/share/agy" "${HOME}/.agy"; do
  if [ -d "$cfg_dir" ]; then
    AGY_AUTH_MOUNTS+=(--ro-bind "$cfg_dir" "$cfg_dir")
  fi
done
BWRAP_USE_HOST=0
if can_run_bwrap; then
  BWRAP_USE_HOST=1
fi

# 0. Verify swissknifeman context-scout role contract files on disk (read-only, max_output_tokens=8000)
SCOUT_ROLE_MD="/home/vostrikov/projects/packages/swissknifeman/packages/orch/roles/context-scout.md"
SCOUT_PROFILE_TOML="/home/vostrikov/projects/packages/swissknifeman-new/resources/packs/core/agent-profiles/scout.toml"
test -s "$SCOUT_ROLE_MD"
test -s "$SCOUT_PROFILE_TOML"
grep -Fq 'policy_profile = "read-only"' "$SCOUT_PROFILE_TOML"
grep -Fq 'max_output_tokens = 8000' "$SCOUT_PROFILE_TOML"

# 1. Probe Codex models (gpt-6.2-sol, gpt-6.2-astra, gpt-6.1-terra): exact reply + exact allowlist model equality (==)
for model in gpt-6.2-sol gpt-6.2-astra gpt-6.1-terra; do
  EXPECTED="MODEL_READY_${model}_${PROBE_NONCE}"
  MSG_FILE="${SUPERVISOR_STATE_DIR}/preflight/reply-${model}.txt"
  EVENTS_FILE="${SUPERVISOR_STATE_DIR}/preflight/probe-${model}.jsonl"
  rm -f "$MSG_FILE" "$EVENTS_FILE"

  codex -a never exec -s read-only -m "$model" -c 'model_reasoning_effort="medium"' --ephemeral \
    --json --output-last-message "$MSG_FILE" \
    -C /home/vostrikov/projects/flexcrm \
    "Compute and reply with ONLY this exact token and nothing else: ${EXPECTED}" < /dev/null \
    > "$EVENTS_FILE"

  ACTUAL="$(tr -d '\r\n' < "$MSG_FILE")"
  test "$ACTUAL" = "$EXPECTED"
  # Fail closed unless serving model identity matches exact allowlist via equality (==, NEVER prefix/substring!)
  jq -se --arg m "$model" '
    ([ $m ]) as $allowed
    | [ .[] | (.. | objects | .model? // empty) | select(type == "string") ] as $models
    | ($models | length > 0) and ($models | all(. as $got | ($allowed | any(. == $got))))
  ' "$EVENTS_FILE" >/dev/null
done

# 2. Probe Antigravity (agy) models via the SAME OS :ro sandbox selector as Section 4.3
TMP_PROBE="$(mktemp -d /tmp/flexcrm-agy-probe.XXXXXX)"
trap 'rm -rf "$TMP_PROBE"' EXIT
printf 'probe\n' > "$TMP_PROBE/README.txt"

for agy_model in \
  gemini-4-hydrogen-xhigh gemini-4-hydrogen-high gemini-4-hydrogen-medium gemini-4-hydrogen-low \
  gemini-4-neon-high gemini-4-neon-xhigh
do
  EXPECTED_AGY="MODEL_READY_${agy_model}_${PROBE_NONCE}"
  AGY_OUT="${SUPERVISOR_STATE_DIR}/preflight/probe-${agy_model}.json"
  rm -f "$AGY_OUT"

  if [ "$BWRAP_USE_HOST" -eq 1 ]; then
    bwrap --unshare-pid --chdir /review \
      --ro-bind "$TMP_PROBE" /review \
      --ro-bind "$AGY_BIN_DIR" "$AGY_BIN_DIR" \
      "${AGY_AUTH_MOUNTS[@]}" \
      --ro-bind /usr /usr --ro-bind /bin /bin \
      --ro-bind /lib /lib --ro-bind /lib64 /lib64 --ro-bind /etc /etc \
      --setenv PATH "${AGY_BIN_DIR}:/usr/local/bin:/usr/bin:/bin" \
      --setenv HOME "$HOME" \
      --tmpfs /tmp --dev /dev --proc /proc -- \
      "$AGY_BIN" -p --model "$agy_model" --mode plan --output-format json \
      "Compute and reply with ONLY this exact token and nothing else: ${EXPECTED_AGY}" < /dev/null \
      > "$AGY_OUT"
  else
    DOCKER_AUTH_ARGS=()
    for cfg_dir in "${AGY_CONFIG_DIR:-${HOME}/.config/agy}" "${HOME}/.local/share/agy" "${HOME}/.agy"; do
      if [ -d "$cfg_dir" ]; then
        DOCKER_AUTH_ARGS+=(-v "${cfg_dir}:${cfg_dir}:ro")
      fi
    done
    docker run --rm --read-only --cap-drop ALL --security-opt no-new-privileges:true \
      --tmpfs /tmp:rw,noexec,nosuid,size=256m -e "HOME=${HOME}" \
      "${DOCKER_AUTH_ARGS[@]}" \
      -v "${TMP_PROBE}:/review:ro" -w /review \
      flexcrm-reviewer-agy:local \
      agy -p --model "$agy_model" --mode plan --output-format json \
      "Compute and reply with ONLY this exact token and nothing else: ${EXPECTED_AGY}" < /dev/null \
      > "$AGY_OUT"
  fi

  jq -e --arg exp "$EXPECTED_AGY" --arg m "$agy_model" '
    ([ $m ]) as $allowed
    | ((.response // .reply // .message // .result // "") | gsub("^[\\s\\r\\n]+|[\\s\\r\\n]+$"; "")) == $exp
    and ((.model // .metadata.model // "") as $got | ($got | type == "string") and ($allowed | any(. == $got)))
  ' "$AGY_OUT" >/dev/null
done
```

### 3.2 Atomic Immutable Program-Wide `BASE_SHA`, Pinned Key Fingerprint & Explicit N-1 Contracts Baseline (`M03`, `M04`, `M05`, `B09`)

Commit the finalized `plan/` baseline and separately approved N-1 `contracts` baseline in `/home/vostrikov/projects/flexcrm`, export **`CONTRACTS_BASELINE_SHA`** explicitly (NEVER defaulting to `HEAD`!), and run **exclusive atomic first capture** from a private `mktemp -d` (`chmod 0700`) into `${SUPERVISOR_STATE_DIR}/preflight-baseline.json` (keyed under `.repositories.*`, including `.repositories.controllm`, plus pinned `.phase00_receipt_pubkey_sha256`):
- **First capture (exclusive atomic write):** Fails closed if ANY of the 19 pre-existing repositories is dirty, OR if `~/projects/packages/controllm` already exists on disk, OR if `CONTRACTS_BASELINE_SHA` is unset/invalid, OR if parsed OpenAPI HTTP operations (`operations_count`) or parsed AsyncAPI/event entries (`events_count`) are `0` (parsing actual OpenAPI/event JSON contents — NEVER counting filenames!). Stages both `contracts-n1-baseline.tar` and `preflight-baseline.json` inside a private `0700` `mktemp -d` and links them atomically via `ln` into `$SUPERVISOR_STATE_DIR` so concurrent or re-run invocations can NEVER overwrite an existing baseline.
- **Resume path (when `preflight-baseline.json` already exists):** Validates exact 19+1 repository identities & paths, verifies recorded ancestry (`git merge-base --is-ancestor "$base_sha" HEAD`) across ALL 19 pre-existing repos, recomputes archive digest provenance (`tar_sha256` AND deterministic tree hash from `git rev-parse "${contracts_sha}:contracts"`), and validates any `null -> created` `controllm` transition against the signed `P0.7` supervisor receipt in `${SUPERVISOR_STATE_DIR}/P0.7/`!

```bash
set -euo pipefail
: "${FLEXCRM_PROFILE:?FLEXCRM_PROFILE required (m1-mvp|full)}"
SUPERVISOR_STATE_DIR="${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}"
case "$SUPERVISOR_STATE_DIR" in
  /home/vostrikov/projects/flexcrm|/home/vostrikov/projects/flexcrm/*|/home/vostrikov/projects/packages|/home/vostrikov/projects/packages/*|/home/vostrikov/projects/edufy/.private|/home/vostrikov/projects/edufy/.private/*)
    echo "FORBIDDEN supervisor dir inside executor write mount: $SUPERVISOR_STATE_DIR" >&2; exit 1 ;;
esac

FLEXCRM_ROOT="/home/vostrikov/projects/flexcrm"
PKG_ROOT="/home/vostrikov/projects/packages"
AGENTOOLS_DIR="/home/vostrikov/projects/edufy/.private/agentools-platform"
BASELINE_JSON="${SUPERVISOR_STATE_DIR}/preflight-baseline.json"
CONTRACTS_TAR="${SUPERVISOR_STATE_DIR}/contracts-n1-baseline.tar"
PHASE00_PUBKEY_FILE="${PHASE00_RECEIPT_PUBKEY:-${SUPERVISOR_STATE_DIR}/keys/phase00-release-receipt.pub}"
mkdir -p "$SUPERVISOR_STATE_DIR"

PKG_REPOS=(
  packman tenant azguard corex tariffler billium commerz
  vaulter vaulter-collaboration vaulter-sheets vaulter-editor-pro vaulter-ai
  chatom sockit agenthub knowkit proxyma
)

if [ -f "$BASELINE_JSON" ]; then
  # RESUME MODE (M03 / L4-16): Verify exact 19+1 repo identities, ancestry, archive provenance & signed controllm transition!
  jq -e '
    .schema_version == "flexcrm.preflight-baseline.v2"
    and (.flexcrm_base_sha | test("^[0-9a-f]{40}$"))
    and (.phase00_receipt_pubkey_sha256 | test("^[0-9a-f]{64}$"))
    and (.contracts_baseline.sha | test("^[0-9a-f]{40}$"))
    and (.contracts_baseline.tree_sha | test("^[0-9a-f]{40}$"))
    and (.contracts_baseline.tar_sha256 | test("^[0-9a-f]{64}$"))
    and (.contracts_baseline.operations_count > 0)
    and (.contracts_baseline.events_count > 0)
    and (.repo_counts.pre_existing == 19 and .repo_counts.created_mid_program == 1 and .repo_counts.total == 20)
    and ((.repositories | keys | sort) == [
      "agenthub","agentools-platform","azguard","billium","chatom","commerz",
      "controllm","corex","flexcrm","knowkit","packman","proxyma","sockit",
      "tariffler","tenant","vaulter","vaulter-ai","vaulter-collaboration",
      "vaulter-editor-pro","vaulter-sheets"
    ])
    and (.repositories.controllm.status == "created_in_P0.7")
    and (.repositories.controllm | has("base_sha") and .base_sha == null)
    and (.repositories.controllm.created_sha == null or (.repositories.controllm.created_sha | test("^[0-9a-f]{40}$")))
    and ([.repositories | to_entries[] | select(.key != "controllm") | (.value.base_sha | test("^[0-9a-f]{40}$")) and (.value.dirty_at_preflight == false)] | all)
  ' "$BASELINE_JSON" >/dev/null

  # Verify archive digest & git tree provenance from recorded contracts_baseline.sha
  test -f "$CONTRACTS_TAR"
  ACTUAL_TAR_SHA="$(sha256sum "$CONTRACTS_TAR" | awk '{print $1}')"
  EXPECTED_TAR_SHA="$(jq -er '.contracts_baseline.tar_sha256' "$BASELINE_JSON")"
  test "$ACTUAL_TAR_SHA" = "$EXPECTED_TAR_SHA"
  REC_CSHA="$(jq -er '.contracts_baseline.sha' "$BASELINE_JSON")"
  REC_CTREE="$(jq -er '.contracts_baseline.tree_sha' "$BASELINE_JSON")"
  test "$(git -C "$FLEXCRM_ROOT" rev-parse "${REC_CSHA}:contracts")" = "$REC_CTREE"

  # Verify exact paths & ancestry for all 19 pre-existing repos
  jq -r '.repositories | to_entries[] | select(.key != "controllm") | [.key, .value.path, .value.base_sha] | @tsv' "$BASELINE_JSON" \
    | while IFS=$'\t' read -r rkey rpath rbase; do
        test -d "$rpath/.git" || test -f "$rpath/.git"
        git -C "$rpath" merge-base --is-ancestor "$rbase" HEAD
      done

  # Verify controllm signed null -> created transition (B12 / M03)
  C_CREATED="$(jq -r '.repositories.controllm.created_sha // empty' "$BASELINE_JSON")"
  if [ -n "$C_CREATED" ]; then
    test -d "${PKG_ROOT}/controllm/.git"
    git -C "${PKG_ROOT}/controllm" merge-base --is-ancestor "$C_CREATED" HEAD
    P07_REC_SHA="$(jq -er '.repositories.controllm.p07_receipt_sha256' "$BASELINE_JSON")"
    P07_REC_PATH="${SUPERVISOR_STATE_DIR}/P0.7/integration/controllm.json"
    test -f "$P07_REC_PATH"
    test "$(sha256sum "$P07_REC_PATH" | awk '{print $1}')" = "$P07_REC_SHA"
    jq -e --arg csha "$C_CREATED" '.repo == "controllm" and .creation_mode == "new_repo" and .candidate_sha == $csha' "$P07_REC_PATH" >/dev/null
  else
    test ! -e "${PKG_ROOT}/controllm"
  fi
else
  # FIRST CAPTURE: Require explicit CONTRACTS_BASELINE_SHA (M05 — NEVER default to HEAD!), all 19 repos clean, controllm absent
  : "${CONTRACTS_BASELINE_SHA:?CONTRACTS_BASELINE_SHA must be set explicitly to an approved N-1 contracts commit SHA (NEVER default to HEAD)}"
  printf '%s' "$CONTRACTS_BASELINE_SHA" | grep -Eq '^[0-9a-f]{40}$'
  test ! -e "${PKG_ROOT}/controllm"
  test -s "$PHASE00_PUBKEY_FILE"
  PUBKEY_SHA256="$(sha256sum "$PHASE00_PUBKEY_FILE" | awk '{print $1}')"

  STAGE_DIR="$(mktemp -d "${SUPERVISOR_STATE_DIR}/.preflight-stage.XXXXXX")"
  chmod 0700 "$STAGE_DIR"
  trap 'rm -rf "$STAGE_DIR"' EXIT

  git -C "$FLEXCRM_ROOT" cat-file -e "${CONTRACTS_BASELINE_SHA}^{commit}"
  CONTRACTS_TREE_SHA="$(git -C "$FLEXCRM_ROOT" rev-parse "${CONTRACTS_BASELINE_SHA}:contracts")"
  git -C "$FLEXCRM_ROOT" archive --format=tar "$CONTRACTS_BASELINE_SHA" contracts > "${STAGE_DIR}/contracts-n1-baseline.tar"
  mkdir -p "${STAGE_DIR}/extract"
  tar -xf "${STAGE_DIR}/contracts-n1-baseline.tar" -C "${STAGE_DIR}/extract"

  # M05: Parse ACTUAL OpenAPI HTTP operation counts & AsyncAPI/event JSON entry counts (NOT filenames!)
  COUNTS_JSON="$(php -r '
    $dir = $argv[1];
    $httpMethods = ["get","put","post","delete","options","head","patch","trace"];
    $ops = 0; $evts = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || strtolower($f->getExtension()) !== "json") continue;
        $data = json_decode((string) file_get_contents($f->getPathname()), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) continue;
        if (isset($data["openapi"], $data["paths"]) && is_array($data["paths"])) {
            foreach ($data["paths"] as $pathItem) {
                if (!is_array($pathItem)) continue;
                foreach ($httpMethods as $m) {
                    if (isset($pathItem[$m]) && is_array($pathItem[$m])) $ops++;
                }
            }
        }
        if (isset($data["asyncapi"], $data["channels"]) && is_array($data["channels"])) {
            $evts += count($data["channels"]);
        } elseif (isset($data["events"]) && is_array($data["events"])) {
            $evts += count($data["events"]);
        }
    }
    echo json_encode(["operations_count" => $ops, "events_count" => $evts], JSON_THROW_ON_ERROR);
  ' "${STAGE_DIR}/extract/contracts")"
  OPS_CNT="$(printf '%s' "$COUNTS_JSON" | jq -er '.operations_count')"
  EVT_CNT="$(printf '%s' "$COUNTS_JSON" | jq -er '.events_count')"
  test "$OPS_CNT" -gt 0
  test "$EVT_CNT" -gt 0
  TAR_SHA256="$(sha256sum "${STAGE_DIR}/contracts-n1-baseline.tar" | awk '{print $1}')"

  php -r '
    $root = $argv[1]; $pkgRoot = $argv[2]; $agentoolsDir = $argv[3];
    $tmpOut = $argv[4]; $contractsSha = $argv[5]; $contractsTreeSha = $argv[6];
    $contractsTarPath = $argv[7]; $contractsTarSha = $argv[8];
    $opsCnt = (int) $argv[9]; $evtCnt = (int) $argv[10]; $pubkeySha = $argv[11];
    $pkgRepos = array_slice($argv, 12);
    $shaRe = "/\A[0-9a-f]{40}\z/";

    $readCleanRepo = static function (string $path) use ($shaRe): array {
        if (!is_dir($path . "/.git") && !is_file($path . "/.git")) {
            fwrite(STDERR, "Missing git repo: {$path}\n"); exit(1);
        }
        $sha = trim((string) shell_exec("git -C " . escapeshellarg($path) . " rev-parse HEAD"));
        if (!preg_match($shaRe, $sha)) {
            fwrite(STDERR, "Invalid 40-hex SHA for {$path}: {$sha}\n"); exit(1);
        }
        if (trim((string) shell_exec("git -C " . escapeshellarg($path) . " status --porcelain")) !== "") {
            fwrite(STDERR, "Refusing preflight capture on dirty repo: {$path}\n"); exit(1);
        }
        return ["path" => $path, "status" => "pre_existing", "base_sha" => $sha, "dirty_at_preflight" => false];
    };

    $repos = ["flexcrm" => $readCleanRepo($root)];
    foreach ($pkgRepos as $name) {
        $repos[$name] = $readCleanRepo($pkgRoot . "/" . $name);
    }
    $repos["agentools-platform"] = $readCleanRepo($agentoolsDir);
    if (file_exists($pkgRoot . "/controllm")) {
        fwrite(STDERR, "controllm path must be absent before P0.7\n"); exit(1);
    }
    $repos["controllm"] = [
        "path" => $pkgRoot . "/controllm",
        "status" => "created_in_P0.7",
        "base_sha" => null,
        "created_sha" => null,
        "p07_receipt_sha256" => null,
    ];

    $payload = [
        "schema_version" => "flexcrm.preflight-baseline.v2",
        "captured_at_utc" => gmdate("Y-m-d\\TH:i:s\\Z"),
        "flexcrm_base_sha" => $repos["flexcrm"]["base_sha"],
        "phase00_receipt_pubkey_sha256" => $pubkeySha,
        "contracts_baseline" => [
            "sha" => $contractsSha,
            "tree_sha" => $contractsTreeSha,
            "tar_path" => $contractsTarPath,
            "tar_sha256" => $contractsTarSha,
            "operations_count" => $opsCnt,
            "events_count" => $evtCnt,
        ],
        "repo_counts" => ["pre_existing" => 19, "created_mid_program" => 1, "total" => 20],
        "repositories" => $repos,
    ];
    file_put_contents($tmpOut, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  ' "$FLEXCRM_ROOT" "$PKG_ROOT" "$AGENTOOLS_DIR" "${STAGE_DIR}/preflight-baseline.json" \
    "$CONTRACTS_BASELINE_SHA" "$CONTRACTS_TREE_SHA" "$CONTRACTS_TAR" "$TAR_SHA256" \
    "$OPS_CNT" "$EVT_CNT" "$PUBKEY_SHA256" "${PKG_REPOS[@]}"

  # Atomic exclusive publication from private 0700 stage dir (fails if already created concurrently)
  ln "${STAGE_DIR}/contracts-n1-baseline.tar" "$CONTRACTS_TAR"
  ln "${STAGE_DIR}/preflight-baseline.json" "$BASELINE_JSON"
fi
```

> [!NOTE]
> Once `P0.7` integrates (`B12`), Supervisor performs a single audited update of ONLY `.repositories.controllm.created_sha` and `.repositories.controllm.p07_receipt_sha256` (transitioning `null` → verified 40-hex `P0.7` commit SHA bound to `${SUPERVISOR_STATE_DIR}/P0.7/integration/controllm.json`), leaving `.repositories.controllm.base_sha == null`, `.flexcrm_base_sha`, `.phase00_receipt_pubkey_sha256`, and `.contracts_baseline` strictly immutable for the entire program.

### 3.3 Local Toolchain, Runtime & 4-Factor Conjunctive `TestResourceGuard` Verification (`B05`)

```bash
set -euo pipefail

# PHP 8.6 + mandatory extensions (ZERO silent assert!)
php -r '
  if (version_compare(PHP_VERSION, "8.6.0", "<") || version_compare(PHP_VERSION, "8.7.0", ">=")) {
      fwrite(STDERR, "PHP ^8.6 required, got: " . PHP_VERSION . "\n"); exit(1);
  }
  $req = ["pdo_pgsql","pgsql","bcmath","sodium","zip","xmlreader","libxml","mbstring","zlib","intl","gd","exif","sockets","pcntl"];
  $missing = array_values(array_filter($req, static fn(string $e): bool => !extension_loaded($e)));
  if ($missing !== []) {
      fwrite(STDERR, "Missing PHP extensions: " . implode(", ", $missing) . "\n"); exit(1);
  }
'

composer --version
jq --version

# Docker Compose >= 2.24.4 & BuildKit
docker buildx version
COMPOSE_VER="$(docker compose version --short | sed 's/^v//')"
php -r 'if (version_compare($argv[1], "2.24.4", "<")) { fwrite(STDERR, "Docker Compose >=2.24.4 required\n"); exit(1); }' "$COMPOSE_VER"

# Bubblewrap (capability-tested) OR hardened Docker fallback; Node >= 26.13.1 + libatomic1
(command -v bwrap >/dev/null 2>&1 && bwrap --unshare-pid --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind /lib64 /lib64 -- /bin/true >/dev/null 2>&1) || docker info >/dev/null
NODE_VER="$(node -v | sed 's/^v//')"
php -r 'if (version_compare($argv[1], "26.13.1", "<")) { fwrite(STDERR, "Node >=26.13.1 required\n"); exit(1); }' "$NODE_VER"
ldconfig -p | grep -Fq 'libatomic.so.1'

# 4-Factor Conjunctive TestResourceGuard Preflight (P11.2 / B05):
# Reject unset/empty/non-testing APP_ENV, require canonical FLEXCRM_TEST_ALLOWED_DB_HOSTS & 8-hex FLEXCRM_TEST_RUN_ID.
test "${APP_ENV:-}" = "testing"
test -n "${FLEXCRM_TEST_ALLOWED_DB_HOSTS:-}"
printf '%s' "${FLEXCRM_TEST_RUN_ID:-}" | grep -Eq '^[0-9a-f]{8}$'
```

---

## 4. Exact CLI Invocation Templates, Stage 0 `context-scout`, OS `:ro` Sandbox & Context Hygiene (`ADR-075`)

### 4.1 Context-Hygiene Read Rule & Stage 0 `swissknifeman` `context-scout` Pre-Flight

- **Strict Minimal Starting Context:** Pass ONLY: (1) the target task card `PX.Y-*.md` (whose `§1 Minimal Starting Reads` enumerates the exact granular `specs/` slice, `decisions/` file, and `examples/` files), (2) Stage 0 `context-map.md` (`<= 8000` tokens) plus `tools/bin/ctx locate` / `tools/bin/ctx slice <Module> --compact` (`5–12 KB` hard cap), and (3) directly invoked SPIs, DTOs, entry points, DDL migrations, and gate scripts.
- **Hard Context Ban:** **NEVER** dump the full `plan/` directory, all 76 cards, full research reports, or monolithic JSON packs into any scout, executor, or reviewer prompt.
- **Lock Boundary:** `§1 Minimal Starting Reads` is a minimum start; **ONLY `§2 Write Set` is strictly locked** and mechanically verified against `changed_files.json`. Any optional `json write-set` hint returned by `context-scout` is advisory ONLY and **NEVER** widens `§2 Write Set`.

#### Stage 0 `context-scout` Launcher (`codex/gpt-6.1-terra medium` primary · `agy/gemini-4-hydrogen-low|medium` fallback, `M10`, `B07`, `B09`)

```bash
set -euo pipefail
: "${TASK_ID:?}" "${TASK_CARD_REL_PATH:?}" "${TARGET_REPO:?}" "${FLEXCRM_PROFILE:?}"
SUPERVISOR_STATE_DIR="${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}"
SCOUT_PROVIDER="${SCOUT_PROVIDER:-codex}" # codex | agy

# M10: Dynamically select exact agy fallback model when SCOUT_PROVIDER=agy (never leak gpt-6.1-terra!)
if [ "$SCOUT_PROVIDER" = "codex" ]; then
  SCOUT_MODEL="${SCOUT_MODEL:-gpt-6.1-terra}"
elif [ "$SCOUT_PROVIDER" = "agy" ]; then
  case "$TASK_ID" in
    P0.*|P7.7|P10.*) DEFAULT_AGY_SCOUT="gemini-4-hydrogen-medium" ;;
    *)               DEFAULT_AGY_SCOUT="gemini-4-hydrogen-low" ;;
  esac
  SCOUT_MODEL="${SCOUT_MODEL:-$DEFAULT_AGY_SCOUT}"
  case "$SCOUT_MODEL" in
    gemini-4-hydrogen-low|gemini-4-hydrogen-medium) ;;
    *) echo "Invalid agy scout model: $SCOUT_MODEL" >&2; exit 1 ;;
  esac
else
  echo "Unknown SCOUT_PROVIDER: $SCOUT_PROVIDER" >&2; exit 1
fi

SCOUT_ROLE_HOST="/home/vostrikov/projects/packages/swissknifeman/packages/orch/roles/context-scout.md"
SCOUT_OUT="${SUPERVISOR_STATE_DIR}/${TASK_ID}/scout/context-map.md"
SCOUT_RAW="${SUPERVISOR_STATE_DIR}/${TASK_ID}/scout/scout-raw.json"
SCOUT_INPUT="${SUPERVISOR_STATE_DIR}/${TASK_ID}/scout/exec-v1-input.json"
mkdir -p "$(dirname "$SCOUT_OUT")"

if [ "$SCOUT_PROVIDER" = "codex" ]; then
  CARD_PATH="/home/vostrikov/projects/flexcrm/plan/${TASK_CARD_REL_PATH}"
  ROLE_PATH="$SCOUT_ROLE_HOST"
  REPO_VIEW="$TARGET_REPO"
else
  # M10: Use sandbox-visible /plan, /skm, and /repo paths inside OS :ro sandbox!
  CARD_PATH="/plan/${TASK_CARD_REL_PATH}"
  ROLE_PATH="/skm/packages/orch/roles/context-scout.md"
  REPO_VIEW="/repo"
fi

# Structured exec/v1 JSON input matching swissknifeman context-scout.md
jq -n \
  --arg tid "$TASK_ID" \
  --arg prof "$FLEXCRM_PROFILE" \
  --arg card "$CARD_PATH" \
  --arg role "$ROLE_PATH" \
  --arg repo "$REPO_VIEW" \
  '{
    contract: "exec/v1",
    role: "context-scout",
    policy_profile: "read-only",
    max_output_tokens: 8000,
    task_id: $tid,
    profile: $prof,
    role_contract_path: $role,
    task_card_path: $card,
    repo_root: $repo
  }' > "$SCOUT_INPUT"

SCOUT_PROMPT="Execute the swissknifeman context-scout contract from ${ROLE_PATH} using this structured exec/v1 input:
$(cat "$SCOUT_INPUT")
1. Read ONLY the task card's Section 1 (Minimal Starting Reads) and directly referenced live repo files/symbols/callers/tests inside ${REPO_VIEW}.
2. NEVER edit files, run write commands, or invent unread paths/symbols.
3. Return ONLY a concise context-map ('path[:symbol] — why it matters'), mandatory 'Unknowns:' section ('- none' if none; explicitly prefix blocking spec gaps with 'BLOCKING:'), and optional advisory json write-set hint (STRICT <= 8000 output tokens total)."

if [ "$SCOUT_PROVIDER" = "codex" ]; then
  codex -a never exec \
    -s read-only \
    -m "$SCOUT_MODEL" \
    -c 'model_reasoning_effort="medium"' \
    --ephemeral \
    --json \
    --output-last-message "$SCOUT_OUT" \
    -C "$TARGET_REPO" \
    "$SCOUT_PROMPT" < /dev/null \
    > "$SCOUT_RAW"
  jq -se --arg m "$SCOUT_MODEL" '
    ([ $m ]) as $allowed
    | [ .[] | (.. | objects | .model? // empty) | select(type == "string") ] as $models
    | ($models | length > 0) and ($models | all(. as $got | ($allowed | any(. == $got))))
  ' "$SCOUT_RAW" >/dev/null
else
  AGY_BIN="$(command -v agy)"
  AGY_BIN_DIR="$(dirname "$AGY_BIN")"
  AGY_AUTH_MOUNTS=()
  DOCKER_AUTH_ARGS=()
  for cfg_dir in "${AGY_CONFIG_DIR:-${HOME}/.config/agy}" "${HOME}/.local/share/agy" "${HOME}/.agy"; do
    if [ -d "$cfg_dir" ]; then
      AGY_AUTH_MOUNTS+=(--ro-bind "$cfg_dir" "$cfg_dir")
      DOCKER_AUTH_ARGS+=(-v "${cfg_dir}:${cfg_dir}:ro")
    fi
  done
  if command -v bwrap >/dev/null 2>&1 \
    && bwrap --unshare-pid --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind /lib64 /lib64 -- /bin/true >/dev/null 2>&1; then
    bwrap --unshare-pid --chdir /repo \
      --ro-bind "$TARGET_REPO" /repo \
      --ro-bind /home/vostrikov/projects/flexcrm/plan /plan \
      --ro-bind /home/vostrikov/projects/packages/swissknifeman /skm \
      --ro-bind "$AGY_BIN_DIR" "$AGY_BIN_DIR" \
      "${AGY_AUTH_MOUNTS[@]}" \
      --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind /lib64 /lib64 --ro-bind /etc /etc \
      --setenv PATH "${AGY_BIN_DIR}:/usr/local/bin:/usr/bin:/bin" \
      --setenv HOME "$HOME" \
      --tmpfs /tmp --dev /dev --proc /proc -- \
      "$AGY_BIN" -p --model "$SCOUT_MODEL" --mode plan --output-format json "$SCOUT_PROMPT" < /dev/null \
      > "$SCOUT_RAW"
  else
    docker run --rm --read-only --cap-drop ALL --security-opt no-new-privileges:true \
      --tmpfs /tmp:rw,noexec,nosuid,size=256m -e "HOME=${HOME}" \
      "${DOCKER_AUTH_ARGS[@]}" \
      -v "${TARGET_REPO}:/repo:ro" \
      -v "/home/vostrikov/projects/flexcrm/plan:/plan:ro" \
      -v "/home/vostrikov/projects/packages/swissknifeman:/skm:ro" \
      -w /repo flexcrm-reviewer-agy:local \
      agy -p --model "$SCOUT_MODEL" --mode plan --output-format json "$SCOUT_PROMPT" < /dev/null \
      > "$SCOUT_RAW"
  fi
  jq -e --arg m "$SCOUT_MODEL" '
    ([ $m ]) as $allowed
    | ((.model // .metadata.model // "") as $got | ($got | type == "string") and ($allowed | any(. == $got)))
  ' "$SCOUT_RAW" >/dev/null
  jq -er '.response // .reply // .message // .result' "$SCOUT_RAW" > "$SCOUT_OUT"
fi

# M10: Programmatically validate <= 8000 output tokens + mandatory Unknowns: block; halt BEFORE Executor on BLOCKING:
php -r '
  $text = (string) file_get_contents($argv[1]);
  $rawPath = $argv[2];
  $estTokens = (int) ceil(max(strlen($text) / 3.5, str_word_count($text) * 1.35));
  if (trim($text) === "" || $estTokens > 8000) {
      fwrite(STDERR, "SCOUT_TOKEN_BUDGET_EXCEEDED: est_tokens={$estTokens} > 8000\n"); exit(1);
  }
  $raw = (string) file_get_contents($rawPath);
  if (preg_match("/\"output_tokens\"\s*:\s*(\d+)/", $raw, $m) && (int) $m[1] > 8000) {
      fwrite(STDERR, "SCOUT_PROVIDER_OUTPUT_TOKENS_EXCEEDED: {$m[1]} > 8000\n"); exit(1);
  }
  if (!preg_match("/^##?\s*Unknowns:|^Unknowns:/m", $text)) {
      fwrite(STDERR, "SCOUT_MISSING_UNKNOWNS_BLOCK\n"); exit(1);
  }
' "$SCOUT_OUT" "$SCOUT_RAW"

rc=0
grep -Eq '^[[:space:]]*-[[:space:]]*BLOCKING:' "$SCOUT_OUT" || rc=$?
case "$rc" in
  0) echo "SCOUT_BLOCKING_UNKNOWN: resolve ambiguity & run retrospective-tune BEFORE spawning Executor" >&2; exit 42 ;;
  1) ;;
  *) exit "$rc" ;;
esac
```

### 4.2 Stage 1 Executor CLI (`agy/gemini-4-hydrogen-{xhigh,high}` or `codex/gpt-6.2-sol`) — Strict Per-Repo Write Mounts (`B01`, `B09`)

Mount ONLY the task's explicitly declared target repository/repositories writable (`TARGET_REPO` + `EXTRA_ALLOWED_REPOS` from `§2 Write Set` — NEVER blanket `/home/vostrikov/projects/packages` and NEVER `$FLEXCRM_SUPERVISOR_STATE_DIR`!). Supervisor exports a read-only temp copy of `context-map.md` (`/tmp/flexcrm-scout-${TASK_ID}.md`) so the executor never mounts `$FLEXCRM_SUPERVISOR_STATE_DIR`. Executor **MUST pass 100% of `§5 Executable Bash Gates` (State 1 ONLY — NEVER invoking post-review State 3 signature/receipt verifiers! `B01` / `L4-02`)** before handing off `CANDIDATE_SHA`:

```bash
set -euo pipefail
: "${TASK_ID:?}" "${TASK_CARD_REL_PATH:?}" "${TARGET_REPO:?}" "${FLEXCRM_PROFILE:?}"
: "${EXECUTOR_PROVIDER:?}" # agy | codex
: "${EXECUTOR_MODEL:?}"    # agy: gemini-4-hydrogen-xhigh|gemini-4-hydrogen-high ; codex: gpt-6.2-sol
EXECUTOR_EFFORT="${EXECUTOR_EFFORT:-high}" # codex only: high | xhigh
SUPERVISOR_STATE_DIR="${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}"
SCOUT_MAP_SUP="${SUPERVISOR_STATE_DIR}/${TASK_ID}/scout/context-map.md"
test -s "$SCOUT_MAP_SUP"

SCOUT_EXPORT="$(mktemp "/tmp/flexcrm-scout-${TASK_ID}.XXXXXX.md")"
trap 'rm -f "$SCOUT_EXPORT"' EXIT
cp "$SCOUT_MAP_SUP" "$SCOUT_EXPORT"
chmod 0444 "$SCOUT_EXPORT"

ADD_DIR_ARGS=()
for extra_repo in "${EXTRA_ALLOWED_REPOS[@]:-}"; do
  [ -n "$extra_repo" ] && ADD_DIR_ARGS+=(--add-dir "$extra_repo")
done

EXEC_PROMPT="Execute task ${TASK_ID} under FLEXCRM_PROFILE=${FLEXCRM_PROFILE} from /home/vostrikov/projects/flexcrm/plan/${TASK_CARD_REL_PATH}.
0. Keep use cases in Application/Actions (*Action with execute() or __invoke(), <= 150 lines), coordinators in Application/Services (<= 300), and SQL/PostgreSQL/Redis persistence in Infrastructure/Repositories (<= 300) behind Application/Ports interfaces. Keep service providers <= 80 lines. In modules/comms use Messenger (including entity discussions and omnichannel), Feed, Audit, and Notifications.
1. Start ONLY from Stage 0 context-map (${SCOUT_EXPORT}), the card's Section 1 (Minimal Starting Reads), and tools/bin/ctx slice <Module> --compact (if present). You may read directly called SPIs, DTOs, DDL migrations, and gate scripts. NEVER scan the entire plan/ directory.
2. Modify or create ONLY paths listed in Section 2 (Write Set — STRICTLY LOCKED). Zero edits outside Write Set; zero 'flexcrm'/'edufy'/'school_id'/'construction'/'smeta'/'402-fz' strings in ~/projects/packages/* or .private/agentools-platform.
3. Follow Section 3 step-by-step, implement all Section 4 tests/invariants, and pass 100% of Section 5 Executable Bash Gates (State 1 ONLY — NEVER run post-review State 3 signature/merge verifiers!) locally BEFORE finishing.
4. Do NOT commit with --amend; leave ready for supervisor NUL-delimited tree diff and multi-repo candidate-manifest verification."

if [ "$EXECUTOR_PROVIDER" = "agy" ]; then
  case "$EXECUTOR_MODEL" in
    gemini-4-hydrogen-xhigh|gemini-4-hydrogen-high) ;;
    *) echo "Forbidden agy executor model (Astra/Neon cannot execute): $EXECUTOR_MODEL" >&2; exit 1 ;;
  esac
  (
    cd "$TARGET_REPO"
    agy -p \
      --model "$EXECUTOR_MODEL" \
      --mode accept-edits \
      --sandbox \
      --output-format json \
      "${ADD_DIR_ARGS[@]}" \
      "$EXEC_PROMPT" < /dev/null
  ) > "${SUPERVISOR_STATE_DIR}/${TASK_ID}/executor-agy.json"
elif [ "$EXECUTOR_PROVIDER" = "codex" ]; then
  case "$EXECUTOR_MODEL" in
    gpt-6.2-sol) ;;
    *) echo "Forbidden codex executor model (Astra cannot execute): $EXECUTOR_MODEL" >&2; exit 1 ;;
  esac
  case "$EXECUTOR_EFFORT" in high|xhigh) ;; *) echo "Invalid Sol effort: $EXECUTOR_EFFORT" >&2; exit 1 ;; esac
  codex -a never exec \
    -s workspace-write \
    -m "$EXECUTOR_MODEL" \
    -c "model_reasoning_effort=\"${EXECUTOR_EFFORT}\"" \
    --ephemeral \
    -C "$TARGET_REPO" \
    "${ADD_DIR_ARGS[@]}" \
    "$EXEC_PROMPT" < /dev/null
else
  echo "Unknown EXECUTOR_PROVIDER: $EXECUTOR_PROVIDER" >&2
  exit 1
fi
```

### 4.3 Immutable `:ro` Review Bundle (Build-Once Per SHA), Dynamic Reviewer Resolution & Cross-Provider Review (`B02`, `B07`, `B08`, `B09`, `M01`, `M11`)

> [!CAUTION]
> **`agy --mode plan`, local temp commits, and same-owner `chmod a-w` are NOT OS security boundaries (`Audit B2-#47`)!**
> Before EVERY independent review (`codex/gpt-6.2-astra`, `agy/gemini-4-neon-{high,xhigh}`, 3rd-signer fallback `agy/gemini-4-hydrogen-xhigh` `:ro`, `Adversarial Verifier`, or `Phase GREEN Auditor`), the Supervisor **MUST**:
> 1. **Build & Digest ONE Immutable `:ro` Bundle ONCE Per `(TASK_ID, MANIFEST_SHA256)` (`B08` / `L4-17`):** Stage into a private `mktemp -d`, extract `git archive "$candidate_sha"` for every repo in `candidate-manifest.json` (`0 .git`), extract `task-card.md` via `git show "${flexcrm_card_sha}:plan/${TASK_CARD_REL_PATH}"` (using `flexcrm_card_sha` guaranteed present even for external-only tasks like `P0.4` per `B03`!), copy supervisor-owned evidence, compute `BUNDLE_SHA256`, and atomically publish `$BUNDLE_DIR` once — **NEVER deleting or rebuilding `$BUNDLE_DIR` when dispatching concurrent/sequential signers on `P10.4` Double Review!**
> 2. **Dynamic Reviewer Resolution (`M01` / `L4-04`):** Derive `(REVIEWER_SLOT, ASSIGNED_MODEL, REVIEWER_EFFORT)` dynamically from `(TASK_ID, active_executor, author_history)`: `Hydrogen` → `astra` (`codex/gpt-6.2-astra`), `Sol` → `neon` (`agy/gemini-4-neon-{high,xhigh}`), `P10.4` → BOTH `neon` (`gemini-4-neon-xhigh`) and `astra` (`gpt-6.2-astra:xhigh`) excluding every model in `author_history`. Use the explicit **3rd-signer fallback `agy/gemini-4-hydrogen-xhigh` (`:ro`)** **ONLY** if both `Astra` AND `Neon` were ever author-excluded (and verify `agy/gemini-4-hydrogen-xhigh` is NOT in `author_history`; else immediate `D6-4` Hard Stop!).
> 3. **Codex Git-Free Archive Flag (`B08`):** Pass **`--skip-git-repo-check`** to `codex -a never exec` when `-C "$BUNDLE_DIR"` points to the git-free `:ro` archive!
> 4. **Authenticated Reviewer Identity + Joint Verdict Invariant (`M01`, `B02`, `M11`):** Verify **authenticated serving model identity** from CLI telemetry JSON (`==` exact allowlist equality, NEVER prefix match, NEVER trusting self-reported `.reviewer` text alone!), record every review attempt in append-only `${SUPERVISOR_STATE_DIR}/${TASK_ID}/reviews/review-attempts.jsonl` (rejecting replayed round numbers and `round >= 3`!), require `verdict == "APPROVED" => (blocker == 0 and major == 0)`, and for **`P10.4`** reject `CONDITIONAL_PASS_MECHANICAL` (`mechanical_closure_allowed == false` mandatory!).

```bash
set -euo pipefail
: "${TASK_ID:?}" "${TASK_CARD_REL_PATH:?}" "${FLEXCRM_PROFILE:?}"
REVIEW_ROUND="${REVIEW_ROUND:-1}"
case "$REVIEW_ROUND" in 1|2) ;; *) echo "FORBIDDEN review round > 2 (round3 == 0% invariant): $REVIEW_ROUND" >&2; exit 97 ;; esac

SUPERVISOR_STATE_DIR="${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}"
SUPERVISOR_DIR="${SUPERVISOR_STATE_DIR}/${TASK_ID}"
MANIFEST_JSON="${SUPERVISOR_DIR}/candidate-manifest.json"
ATTEMPTS_LOG="${SUPERVISOR_DIR}/reviews/review-attempts.jsonl"
mkdir -p "${SUPERVISOR_DIR}/reviews"
touch "$ATTEMPTS_LOG"

# M01: Dynamically resolve reviewer slot, model & effort from task + active_executor + author_history
# Optional SIGNER_INDEX (1|2) is used for P10.4 Double Review; all other tasks use 1.
SIGNER_INDEX="${SIGNER_INDEX:-1}"
RESOLVED_JSON="$(php -r '
  $m = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
  $tid = $argv[2];
  $idx = (int) $argv[3];
  $active = (string) ($m["active_executor"] ?? "");
  $hist = array_values(array_unique(array_map("strval", (array) ($m["author_history"] ?? []))));
  if ($active === "" || !in_array($active, $hist, true)) {
      fwrite(STDERR, "Invalid candidate-manifest author_history/active_executor\n"); exit(1);
  }
  $xhighAstra = ["P2.4","P2.5","P3.5","P3.7","P5.2","P5.3","P7.3","P7.7","P10.2","P10.4"];
  $xhighNeon  = ["P1.7","P2.8","P4.4","P6.4","P6.6","P9.4","P10.1","P10.3","P10.4"];
  $isExcluded = static fn(string $id): bool => in_array($id, $hist, true);
  $astraId = "codex/gpt-6.2-astra";
  $neonModel = in_array($tid, $xhighNeon, true) ? "gemini-4-neon-xhigh" : "gemini-4-neon-high";
  $neonId = "agy/" . $neonModel;
  $astraEffort = in_array($tid, $xhighAstra, true) ? "xhigh" : "high";
  $fallbackId = "agy/gemini-4-hydrogen-xhigh";

  $candidates = [];
  if ($tid === "P10.4") {
      // Primary cross-provider signer (idx=1) + additional non-author release signer (idx=2)
      $pool = [
          ["slot" => "neon",  "provider" => "agy",   "model" => "gemini-4-neon-xhigh", "effort" => "xhigh", "id" => "agy/gemini-4-neon-xhigh"],
          ["slot" => "astra", "provider" => "codex", "model" => "gpt-6.2-astra",       "effort" => "xhigh", "id" => "codex/gpt-6.2-astra"],
      ];
      foreach ($pool as $p) {
          if (!$isExcluded($p["id"])) $candidates[] = $p;
      }
      if (count($candidates) < 2 && !$isExcluded($fallbackId) && !$isExcluded("agy/gemini-4-hydrogen-high")) {
          $candidates[] = ["slot" => "hydrogen_fallback", "provider" => "agy", "model" => "gemini-4-hydrogen-xhigh", "effort" => "xhigh", "id" => $fallbackId];
      }
      if (count($candidates) < 2 || !isset($candidates[$idx - 1])) {
          fwrite(STDERR, "D6-4 HARD STOP: Insufficient distinct non-author signers for P10.4\n"); exit(96);
      }
      $chosen = $candidates[$idx - 1];
  } else {
      $pref = str_starts_with($active, "codex/")
          ? [
              ["slot" => "neon",  "provider" => "agy",   "model" => $neonModel,     "effort" => (in_array($tid, $xhighNeon, true) ? "xhigh" : "high"), "id" => $neonId],
              ["slot" => "astra", "provider" => "codex", "model" => "gpt-6.2-astra","effort" => $astraEffort, "id" => $astraId],
            ]
          : [
              ["slot" => "astra", "provider" => "codex", "model" => "gpt-6.2-astra","effort" => $astraEffort, "id" => $astraId],
              ["slot" => "neon",  "provider" => "agy",   "model" => $neonModel,     "effort" => (in_array($tid, $xhighNeon, true) ? "xhigh" : "high"), "id" => $neonId],
            ];
      $chosen = null;
      foreach ($pref as $p) {
          if (!$isExcluded($p["id"])) { $chosen = $p; break; }
      }
      // Explicit 3rd-signer fallback ONLY if BOTH Astra & Neon are author-excluded!
      if ($chosen === null && !$isExcluded($fallbackId) && !$isExcluded("agy/gemini-4-hydrogen-high")) {
          $chosen = ["slot" => "hydrogen_fallback", "provider" => "agy", "model" => "gemini-4-hydrogen-xhigh", "effort" => "xhigh", "id" => $fallbackId];
      }
      if ($chosen === null) {
          fwrite(STDERR, "D6-4 HARD STOP: No eligible non-author reviewer available\n"); exit(96);
      }
  }
  echo json_encode($chosen, JSON_THROW_ON_ERROR);
' "$MANIFEST_JSON" "$TASK_ID" "$SIGNER_INDEX")"

REVIEWER_SLOT="$(printf '%s' "$RESOLVED_JSON" | jq -er '.slot')"
REVIEWER_PROVIDER="$(printf '%s' "$RESOLVED_JSON" | jq -er '.provider')"
REVIEWER_MODEL="$(printf '%s' "$RESOLVED_JSON" | jq -er '.model')"
REVIEWER_EFFORT="$(printf '%s' "$RESOLVED_JSON" | jq -er '.effort')"
ASSIGNED_REVIEWER_ID="$(printf '%s' "$RESOLVED_JSON" | jq -er '.id')"

MANIFEST_SHA256="$(sha256sum "$MANIFEST_JSON" | awk '{print $1}')"
BUNDLE_DIR="${SUPERVISOR_STATE_DIR}/bundles/review-bundle-${TASK_ID}-${MANIFEST_SHA256:0:12}"
BUNDLE_DIGEST_FILE="${SUPERVISOR_DIR}/bundle-${MANIFEST_SHA256:0:12}.sha256"
VERDICT_OUT="${SUPERVISOR_DIR}/reviews/verdict-r${REVIEW_ROUND}-${REVIEWER_SLOT}-${MANIFEST_SHA256:0:12}.json"
EVENTS_OUT="${SUPERVISOR_DIR}/reviews/telemetry-r${REVIEW_ROUND}-${REVIEWER_SLOT}-${MANIFEST_SHA256:0:12}.jsonl"

# M11: Enforce strictly monotonic review rounds per (manifest, slot) via append-only review-attempts.jsonl (reject replay!)
php -r '
  $log = $argv[1]; $slot = $argv[2]; $round = (int) $argv[3];
  $maxSeen = 0;
  foreach (file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
      $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
      if (($row["kind"] ?? "") === "review" && ($row["reviewer_slot"] ?? "") === $slot) {
          $r = (int) ($row["review_round"] ?? 0);
          if ($r === $round) { fwrite(STDERR, "REPLAYED_REVIEW_ROUND: slot={$slot} round={$round}\n"); exit(97); }
          if ($r > $maxSeen) $maxSeen = $r;
      }
  }
  if ($round !== $maxSeen + 1 || $round > 2) {
      fwrite(STDERR, "NON_MONOTONIC_REVIEW_ROUND: slot={$slot} expected=" . ($maxSeen + 1) . " got={$round}\n"); exit(97);
  }
' "$ATTEMPTS_LOG" "$REVIEWER_SLOT" "$REVIEW_ROUND"

# 1. B08: Build & digest immutable :ro bundle ONCE per (TASK_ID, MANIFEST_SHA256) — zero delete/rebuild race on Double Review!
mkdir -p "${SUPERVISOR_STATE_DIR}/bundles"
if [ ! -d "$BUNDLE_DIR" ] || [ ! -s "$BUNDLE_DIGEST_FILE" ]; then
  STAGE_BUNDLE="$(mktemp -d "${SUPERVISOR_STATE_DIR}/bundles/.stage-${TASK_ID}.XXXXXX")"
  trap 'rm -rf "$STAGE_BUNDLE"' EXIT
  mkdir -p "$STAGE_BUNDLE/repos" "$STAGE_BUNDLE/evidence"
  jq -r '.repos[] | [.name, .path, .candidate_sha] | @tsv' "$MANIFEST_JSON" | while IFS=$'\t' read -r rname rpath rsha; do
    mkdir -p "$STAGE_BUNDLE/repos/$rname"
    git -C "$rpath" archive --format=tar "$rsha" | tar -xf - -C "$STAGE_BUNDLE/repos/$rname"
  done
  FLEXCRM_CSHA="$(jq -er '.flexcrm_card_sha' "$MANIFEST_JSON")"
  git -C /home/vostrikov/projects/flexcrm show "${FLEXCRM_CSHA}:plan/${TASK_CARD_REL_PATH}" > "$STAGE_BUNDLE/task-card.md"
  cp "$MANIFEST_JSON" "$STAGE_BUNDLE/evidence/candidate-manifest.json"
  cp "${SUPERVISOR_DIR}/changed_files.json" "$STAGE_BUNDLE/evidence/changed_files.json"
  cp -R "${SUPERVISOR_DIR}/gates/." "$STAGE_BUNDLE/evidence/"
  test -z "$(find "$STAGE_BUNDLE" -name '.git')"
  CALC_SHA="$( (cd "$STAGE_BUNDLE" && find . -type f | LC_ALL=C sort | xargs -d '\n' sha256sum) | sha256sum | awk '{print $1}' )"
  # Publish atomically once (if sibling signer already published concurrently, discard stage and verify existing!)
  if mv -n "$STAGE_BUNDLE" "$BUNDLE_DIR" 2>/dev/null && [ ! -d "$STAGE_BUNDLE" ]; then
    printf '%s\n' "$CALC_SHA" > "${BUNDLE_DIGEST_FILE}.tmp.$$"
    ln "${BUNDLE_DIGEST_FILE}.tmp.$$" "$BUNDLE_DIGEST_FILE" 2>/dev/null || true
    rm -f "${BUNDLE_DIGEST_FILE}.tmp.$$"
  fi
fi
BUNDLE_SHA256="$(tr -d '\r\n' < "$BUNDLE_DIGEST_FILE")"
RECOMPUTED_BUNDLE_SHA="$( (cd "$BUNDLE_DIR" && find . -type f | LC_ALL=C sort | xargs -d '\n' sha256sum) | sha256sum | awk '{print $1}' )"
test "$BUNDLE_SHA256" = "$RECOMPUTED_BUNDLE_SHA"
test -z "$(find "$BUNDLE_DIR" -name '.git')"

# 2. Snapshot pre-review (HEAD, status, full content digest) across EVERY touched live repo
snapshot_live_repos() {
  jq -r '.repos[] | [.name, .path] | @tsv' "$MANIFEST_JSON" | while IFS=$'\t' read -r rname rpath; do
    head_sha="$(git -C "$rpath" rev-parse HEAD)"
    porc_sha="$(git -C "$rpath" status --porcelain | sha256sum | awk '{print $1}')"
    tree_sha="$(git -C "$rpath" ls-files -z --cached --others --exclude-standard | LC_ALL=C sort -z | (cd "$rpath" && xargs -0 -r sha256sum) | sha256sum | awk '{print $1}')"
    printf '%s\t%s\t%s\t%s\n' "$rname" "$head_sha" "$porc_sha" "$tree_sha"
  done
}
PRE_SNAPSHOT="$(snapshot_live_repos)"

RELEASE_NOTE=""
if [ "$TASK_ID" = "P10.4" ]; then
  RELEASE_NOTE="RELEASE-TASK EXCEPTION (B02): mechanical_closure_allowed MUST be false; verdict MUST be APPROVED (only if blocker==0 && major==0) or NEEDS_FIXES (CONDITIONAL_PASS_MECHANICAL is FORBIDDEN on P10.4)."
fi
REVIEW_CONTRACT="Output strict JSON verdict ONLY: {task_id, profile, review_round: ${REVIEW_ROUND}, candidate_manifest_sha256: '${MANIFEST_SHA256}', bundle_sha256: '${BUNDLE_SHA256}', reviewer: '${ASSIGNED_REVIEWER_ID}', verdict: 'APPROVED'|'CONDITIONAL_PASS_MECHANICAL'|'NEEDS_FIXES', mechanical_closure_allowed: true|false, round2_trigger_reason: null|'gte3_blocker_major'|'security_rls_data_loss'|'contract_scope_mismatch', findings: [{id, severity: 'Blocker'|'Major'|'Minor'|'Nit', repo, file, line, claim, evidence, deterministic_check}]}. ${RELEASE_NOTE}"

# 3A. Codex Reviewer (Astra-RO): MUST pass --skip-git-repo-check inside git-free archive (B08) + --json telemetry for exact model identity check (B07/M01)
if [ "$REVIEWER_PROVIDER" = "codex" ]; then
  codex -a never exec \
    --skip-git-repo-check \
    -s read-only \
    -m "$REVIEWER_MODEL" \
    -c "model_reasoning_effort=\"${REVIEWER_EFFORT}\"" \
    --ephemeral \
    --json \
    --output-last-message "$VERDICT_OUT" \
    -C "$BUNDLE_DIR" \
    "Independent Read-Only Review Round ${REVIEW_ROUND} for ${TASK_ID} (profile=${FLEXCRM_PROFILE}).
     Inspect relative paths: task-card.md (§2 Locked Write Set & §6 Reviewer Checklist), evidence/candidate-manifest.json, evidence/changed_files.json, evidence/ (supervisor gate logs), repos/<repo>/. ${REVIEW_CONTRACT}" < /dev/null \
    > "$EVENTS_OUT"
  jq -se --arg m "$REVIEWER_MODEL" '
    ([ $m ]) as $allowed
    | [ .[] | (.. | objects | .model? // empty) | select(type == "string") ] as $models
    | ($models | length > 0) and ($models | all(. as $got | ($allowed | any(. == $got))))
  ' "$EVENTS_OUT" >/dev/null
elif [ "$REVIEWER_PROVIDER" = "agy" ]; then
  # 3B. Antigravity Reviewer (Neon-RO or 3rd-signer fallback Hydrogen-XHigh :ro) with bwrap capability probe + Docker fallback (B07)
  AGY_BIN="$(command -v agy)"
  AGY_BIN_DIR="$(dirname "$AGY_BIN")"
  AGY_AUTH_MOUNTS=()
  DOCKER_AUTH_ARGS=()
  for cfg_dir in "${AGY_CONFIG_DIR:-${HOME}/.config/agy}" "${HOME}/.local/share/agy" "${HOME}/.agy"; do
    if [ -d "$cfg_dir" ]; then
      AGY_AUTH_MOUNTS+=(--ro-bind "$cfg_dir" "$cfg_dir")
      DOCKER_AUTH_ARGS+=(-v "${cfg_dir}:${cfg_dir}:ro")
    fi
  done
  AGY_PROMPT="Independent Read-Only Review Round ${REVIEW_ROUND} for ${TASK_ID} (profile=${FLEXCRM_PROFILE}). Inspect /review/task-card.md, /review/evidence/candidate-manifest.json, /review/evidence/changed_files.json, /review/evidence/, and /review/repos/. ${REVIEW_CONTRACT}"
  if command -v bwrap >/dev/null 2>&1 \
    && bwrap --unshare-pid --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind /lib64 /lib64 -- /bin/true >/dev/null 2>&1; then
    bwrap \
      --unshare-pid --chdir /review \
      --ro-bind "$BUNDLE_DIR" /review \
      --ro-bind "$AGY_BIN_DIR" "$AGY_BIN_DIR" \
      "${AGY_AUTH_MOUNTS[@]}" \
      --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind /lib64 /lib64 --ro-bind /etc /etc \
      --setenv PATH "${AGY_BIN_DIR}:/usr/local/bin:/usr/bin:/bin" \
      --setenv HOME "$HOME" \
      --tmpfs /tmp --dev /dev --proc /proc \
      -- "$AGY_BIN" -p --model "$REVIEWER_MODEL" --mode plan --output-format json "$AGY_PROMPT" < /dev/null \
      > "$EVENTS_OUT"
  else
    docker run --rm --read-only --cap-drop ALL --security-opt no-new-privileges:true \
      --tmpfs /tmp:rw,noexec,nosuid,size=256m -e "HOME=${HOME}" \
      "${DOCKER_AUTH_ARGS[@]}" \
      -v "${BUNDLE_DIR}:/review:ro" -w /review \
      flexcrm-reviewer-agy:local \
      agy -p --model "$REVIEWER_MODEL" --mode plan --output-format json "$AGY_PROMPT" < /dev/null \
      > "$EVENTS_OUT"
  fi
  jq -e --arg m "$REVIEWER_MODEL" '
    ([ $m ]) as $allowed
    | ((.model // .metadata.model // "") as $got | ($got | type == "string") and ($allowed | any(. == $got)))
  ' "$EVENTS_OUT" >/dev/null
  jq -er '(.response // .reply // .message // .result) | if type == "string" then fromjson else . end' "$EVENTS_OUT" > "$VERDICT_OUT"
else
  echo "Unknown REVIEWER_PROVIDER: $REVIEWER_PROVIDER" >&2; exit 1
fi

# 4. Assert every touched live repo remained 100% untouched & jointly validate verdict + authenticated reviewer + counts (M01, B02, M11)
POST_SNAPSHOT="$(snapshot_live_repos)"
test "$PRE_SNAPSHOT" = "$POST_SNAPSHOT"
jq -e \
  --arg tid "$TASK_ID" \
  --arg prof "$FLEXCRM_PROFILE" \
  --arg msha "$MANIFEST_SHA256" \
  --arg bsha "$BUNDLE_SHA256" \
  --arg rev "$ASSIGNED_REVIEWER_ID" \
  --argjson rr "$REVIEW_ROUND" '
  ([.findings[] | select(.severity == "Blocker")] | length) as $blockers
  | ([.findings[] | select(.severity == "Major")] | length) as $majors
  | .task_id == $tid
  and .profile == $prof
  and .review_round == $rr
  and .candidate_manifest_sha256 == $msha
  and .bundle_sha256 == $bsha
  and .reviewer == $rev
  and (.findings | type == "array")
  and (
    (.verdict == "APPROVED" and $blockers == 0 and $majors == 0)
    or ($tid != "P10.4" and .verdict == "CONDITIONAL_PASS_MECHANICAL" and .mechanical_closure_allowed == true and ($blockers + $majors) >= 1 and ($blockers + $majors) <= 2)
    or (.verdict == "NEEDS_FIXES" and ($blockers + $majors) >= 1)
  )
  and (if $tid == "P10.4" then .mechanical_closure_allowed == false else true end)
' "$VERDICT_OUT" >/dev/null

# Append immutable attempt record to supervisor-owned review-attempts.jsonl (M11)
jq -cn \
  --arg ts "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
  --arg tid "$TASK_ID" \
  --arg slot "$REVIEWER_SLOT" \
  --arg rev "$ASSIGNED_REVIEWER_ID" \
  --arg msha "$MANIFEST_SHA256" \
  --arg verdict "$(jq -er '.verdict' "$VERDICT_OUT")" \
  --argjson rr "$REVIEW_ROUND" \
  '{ts:$ts, kind:"review", task_id:$tid, reviewer_slot:$slot, authenticated_reviewer:$rev, review_round:$rr, candidate_manifest_sha256:$msha, verdict:$verdict}' \
  >> "$ATTEMPTS_LOG"
# NOTE: Retain $BUNDLE_DIR through Double Review / deterministic / adversarial verification; remove only after task integrates or enters remediation!
```

### 4.4 Supervisor-Owned Reviewer Receipt Binding & `P10.4` State 3 Input Mapping (`B09`, `L4-20`)

After validating `$VERDICT_OUT` and the authenticated CLI model identity telemetry, the Supervisor writes an authenticated receipt in `${SUPERVISOR_STATE_DIR}/${TASK_ID}/reviews/receipt-r${REVIEW_ROUND}-${REVIEWER_SLOT}.json` binding `{task_id, profile, review_round, author_history, authenticated_reviewer, reviewer_slot, telemetry_sha256, candidate_manifest_sha256, bundle_sha256, evidence_digest, verdict, blocker_count, major_count, mechanical_closure_allowed, round2_trigger_reason, recorded_at_utc}`. The executor workspace **never** mounts or reads `${SUPERVISOR_STATE_DIR}`.

For **`P10.4` State 3 pre-merge verification**, Supervisor passes ONLY supervisor-owned paths outside the candidate tree:
- `--manifest="${SUPERVISOR_STATE_DIR}/P10.4/candidate-manifest.json"`
- `--evidence-dir="${SUPERVISOR_STATE_DIR}/P10.4/${FLEXCRM_PROFILE}/evidence"` (frozen in State 1)
- `--receipt-1="${SUPERVISOR_STATE_DIR}/P10.4/reviews/receipt-r${R1}-${SLOT_1}.json"` (`verdict == "APPROVED"`, `blocker_count == 0`, `major_count == 0`)
- `--receipt-2="${SUPERVISOR_STATE_DIR}/P10.4/reviews/receipt-r${R2}-${SLOT_2}.json"` (`verdict == "APPROVED"`, `blocker_count == 0`, `major_count == 0`, `authenticated_reviewer_1 != authenticated_reviewer_2`, neither in `author_history`)
- `--baseline="${SUPERVISOR_STATE_DIR}/preflight-baseline.json"`

### 4.5 Adversarial / Mechanical Closure Verifier & Author-Excluded Phase GREEN Auditor (`:ro`, `B02`, `M11`, `M12`, `M13`, `N04`)

- **Deterministic Mechanical Closure Verifier (Non-Release Round 1 Outcome B — FORBIDDEN on `P10.4`!):** When Round 1 on a **non-release** task (`TASK_ID != "P10.4"`) returns `verdict == "CONDITIONAL_PASS_MECHANICAL"` (`1–2` isolated mechanical `Blocker`/`Major` defects, `mechanical_closure_allowed == true`, zero security/RLS redesign), Executor executes **1 single bounded correction (`max_corrections = 1`)** producing a new candidate manifest and passing 100% of affected State 1 bash gates. The supervisor runs the deterministic Verifier against the updated diff, gate logs, and each finding's `deterministic_check`, writing `${SUPERVISOR_STATE_DIR}/${TASK_ID}/reviews/mechanical-closure-verified.json` bound to the Round 1 reviewer's pre-authorized receipt — closing the task at **`review_rounds == 1`** without launching a 2nd LLM review round while preserving `L4-03`'s single approval gate.
- **Bounded 1-Step Adversarial Verifier (invoked AT MOST ONCE per review round on disputed `NEEDS_FIXES`, `M11`):** Runs in `:ro` sandbox mounting BOTH the **retained `$BUNDLE_DIR`** at `/review:ro` AND supervisor-owned `$VERDICT_OUT` at `/verdict/review-verdict.json:ro` using a non-author cross-check model (`agy/gemini-4-neon-high` for `Hydrogen`/`Astra` pairs; `codex/gpt-6.2-astra` `--skip-git-repo-check -s read-only` for `Sol`/`Neon` pairs). Supervisor checks `review-attempts.jsonl` to enforce **`adjudication_attempts <= 1` per review round** (zero infinite re-dispute loops!), returning `{task_id, candidate_manifest_sha256, verified_findings: [{id, verdict: "CONFIRMED"|"DISPROVED", primary_evidence}], evaluated_count, disproved_count}` into `${SUPERVISOR_STATE_DIR}/${TASK_ID}/reviews/verifier-dispositions-r${REVIEW_ROUND}.json`.
  - **Single Approval Gate Rule (`L4-03`):** Dispositions NEVER authorize merge on their own! If all `Blocker`/`Major` findings are `DISPROVED`, Supervisor mounts `verifier-dispositions-r${REVIEW_ROUND}.json:ro` and routes them **back to the issuing reviewer ONCE** in `:ro` sandbox to emit a final signed `APPROVED` (with `blocker == 0 && major == 0`) or `NEEDS_FIXES` receipt. That post-adjudication ruling is **FINAL** for that round.
  - **FP Cap Denominator & Escalation Action:** `rolling_fp_rate = sum(disproved_blocker_major) / sum(evaluated_blocker_major)` across the sliding window of the last 10 adjudicated tasks (or current phase once `denominator >= 10`). If `rolling_fp_rate >= 0.10`, Supervisor MUST pause before dispatching the next task, log `FP_CALIBRATION_BREACH` in `${SUPERVISOR_STATE_DIR}/PROGRESS.md` and `plan/runtime/plan-retrospective-log.jsonl`, tighten the reviewer checklist/prompt against the disproved defect class, and record calibration sign-off before resuming.
- **Phase GREEN Auditor (invoked in a FRESH `:ro` session ONLY AFTER the closing task of every Phase `00..10`, `M12`, `M13`, `N04`):**
  - **Strict Separation from Mid-Phase Tuning & `P10.4` Double Review:** Mid-phase `retrospective-tune` NEVER invokes `Phase GREEN Auditor`; `Phase GREEN Auditor` runs **strictly at phase exit** after `P0.8, P1.7, P2.8, P3.7, P4.9, P5.7, P6.6, P7.7, P8.6, P9.7, P10.4` integrates. On `Phase 10`, the `Phase 10` Phase GREEN Audit is a post-integration cross-task/KPI audit **distinct from** pre-merge `P10.4` Release Double Review.
  - **Author Exclusion & Aligned Effort Selectors (`N04`):** Exclude **every model that authored any task in that phase**:
    - **Ordinary phases (`00, 01, 04, 06, 08, 09`):** **`effort=high`** — `codex/gpt-6.2-astra (high, -s read-only)` or `agy/gemini-4-neon-high (:ro)`.
    - **Security / M1 / GA phases (`02, 03, 05, 07, 10`):** **`effort=xhigh`** — `codex/gpt-6.2-astra (xhigh, -s read-only)` on Hydrogen-only `Phase 07`; `codex/gpt-6.2-astra (xhigh, -s read-only)` or `agy/gemini-4-neon-xhigh (:ro)` on `02, 03, 05, 10`.
  - **Mounted `:ro` Evidence Bundle:** Contains `phases/phase-XX-.../PHASE.md`, `${SUPERVISOR_STATE_DIR}/PROGRESS.md`, `${SUPERVISOR_STATE_DIR}/preflight-baseline.json`, `plan/runtime/plan-retrospective-log.jsonl`, **all supervisor-owned signed task receipts & multi-repo `candidate-manifest.json` files for that phase**, reviewed `git diff` patches vs starting SHAs, and current supervisor output of the `PHASE.md` exit gate executed under `FLEXCRM_PROFILE`.
  - **Immutable Phase-Close Ancestry Binding (`M13` / `L4-19`):** Returns `{phase, profile, phase_close_tips, status: "GREEN"|"RED", kpis: {first_pass_approval_rate, round2_exception_rate, round3_rate}, discrepancies: []}` written into `${SUPERVISOR_STATE_DIR}/phases/phase-XX-green-receipt.json`. Because later phases legitimately advance the `flexcrm` monorepo, each `Phase GREEN` receipt stays **immutable and valid** as long as at release (`P10.4`) every recorded `phase_close_tip` satisfies **`git merge-base --is-ancestor "$phase_close_tip" "$release_tip"`**, `FLEXCRM_PROFILE` matches, and no task in that phase was re-opened! (Changing `FLEXCRM_PROFILE` or re-opening a task in that phase invalidates that phase's `GREEN` receipt.)

---

## 5. 4-Stage Workflow Loop (`context-scout` → Execute → Bounded Review `MAX=1` → `retrospective-tune`), `CANDIDATE_SHA`, 3-State `P10.4` & `D6` Hard Stops

```mermaid
flowchart TD
    S0["Start Task PX.Y (Deps DONE, Record Starting SHA per Repo)"]
    S0A["Stage 0: context-scout (gpt-6.1-terra medium / agy H-low|med, exec/v1, <=8K tokens)"]
    S0B{"Blocking Unknowns:?"}
    S0C["Clarify Card/Spec + Mid-Phase retrospective-tune BEFORE Executor"]
    S1["Stage 1: Create Candidate Branch + Dispatch Hydrogen-XHigh/High or Sol-High/XHigh"]
    S2["Executor Passes 100% Local State 1 Bash Gates + NUL Tree Diff + Manifest (incl. flexcrm_card_sha)"]
    S3["State 1: Supervisor Runs Task Gates (P10.4: 6 Blocks) & Freezes Evidence Outside Executor Mount"]
    S4{"All State 1 Gates Exit 0?"}
    S5["Stage 2 (State 2): Build-Once :ro Bundle + Dynamic Non-Author Review Round 1 (P10.4: Double)"]
    S6{"Round 1 Outcome?"}
    S7A["Outcome B (Non-Release Only, 1-2 Mechanical): 1 Fix + Gates + Deterministic Verifier (NO Round 2)"]
    S7B["Bounded 1-Step Adversarial Verifier (:ro) -> Final Issuing-Reviewer Ruling"]
    S7C["STOP-THE-LINE (D6-2): Confirmed Non-Mechanical Issue Outside Round-2 Criteria"]
    S8["Exceptional Round 2 Triggered (>=3 Blocker/Major OR Security/RLS/Data-Loss OR Contract Mismatch)"]
    S8B["Mid-Phase retrospective-tune + New Candidate + Full State 1 Gates + Scoped Round 2"]
    S9{"Round 2 Verdict?"}
    S10["D6 HARD STOP (round3 == 0% Invariant — Alert Human/Architect + Save Retrospective)"]
    S11["State 3: Supervisor Pre-Merge Receipt Verifier (Outside Candidate)"]
    S12["Per-Repo Symbolic Branch Checkout + Crash-Resume / ff-only Merge + Tag Op (P0.8) + Receipt"]
    S13A{"Mid-Phase >=2 Phase Retries?"}
    S13B["Mid-Phase retrospective-tune (Log JSONL + Tune Upcoming Cards/Gates) -> Resume DAG"]
    S14{"Task Closes Phase?"}
    S15["Phase-Exit retrospective-tune + Author-Excluded Phase GREEN Auditor (Bound to phase_close_tips)"]
    S16{"Phase GREEN?"}
    S17["Advance DAG to Next Task / Phase"]

    S0 --> S0A --> S0B
    S0B -->|"Yes (BLOCKING:)"| S0C --> S0A
    S0B -->|"No"| S1 --> S2 --> S3 --> S4
    S4 -->|"Fail (Local/Gate Fix)"| S1
    S4 -->|"Pass"| S5 --> S6
    S6 -->|"Outcome A: APPROVED (0 Blocker/Major)"| S11
    S6 -->|"Outcome B: CONDITIONAL_PASS_MECHANICAL (Non-Release)"| S7A --> S11
    S6 -->|"Disputed NEEDS_FIXES (adjudication <= 1)"| S7B --> S6
    S6 -->|"Non-Mechanical 1-2 Outside Round-2 Criteria"| S7C
    S6 -->|"Confirmed Round-2 Trigger"| S8 --> S8B --> S9
    S9 -->|"APPROVED (0 Blocker/Major)"| S11
    S9 -->|"Any Blocker/Major Remains (Round 3 Forbidden)"| S10
    S11 -->|"Pass"| S12 --> S13A
    S11 -->|"Fail"| S10
    S13A -->|"Yes"| S13B --> S14
    S13A -->|"No"| S14
    S14 -->|"No (Mid-Phase Task)"| S17
    S14 -->|"Yes (Closing Task of Phase)"| S15 --> S16
    S16 -->|"GREEN"| S17
    S16 -->|"RED (After 1 Fix Round)"| S10
```

### 5.1 No-Amend Multi-Repo `CANDIDATE_SHA` Protocol, `P0.7` New-Repo Flow, Tag Op & 3-State `P10.4` Split (`B01..B04`, `B09`, `B12`, `B15`, `M11`)

1. **Stage 0 (`context-scout` Pre-Flight, `M10`):** Before opening a candidate branch for edits, Supervisor runs §4.1 `context-scout` (`codex/gpt-6.1-terra medium`, fallback `agy/gemini-4-hydrogen-low` or `agy/gemini-4-hydrogen-medium` on `P0.*`, `P7.7`, `P10.*`, structured `exec/v1` JSON, sandbox-visible `/plan` & `/skm` paths, programmatically verified `<= 8000` output tokens + `Unknowns:` block). If `Unknowns:` contains any `BLOCKING:` spec/contract gap, **STOP before spawning the Executor**, clarify the card/spec, and execute mid-phase `retrospective-tune` first.
2. **Stage 1 (Per-Repo Snapshot, Local State 1 Gates, `P0.7` New-Repo Empty-Tree Diff & Producer `candidate-manifest.json` Schema, `B01`, `B03`, `B12`):**
   - Supervisor records `(name, path, target_ref, base_sha)` for every repo declared in `§2 Write Set` AND records **`flexcrm_card_sha`** (`git -C /home/vostrikov/projects/flexcrm rev-parse HEAD`) for **EVERY** task (including external-only tasks such as `P0.4` so §4.3 always extracts the immutable task card via `git show "${flexcrm_card_sha}:plan/${TASK_CARD_REL_PATH}"`!).
   - Executor runs **§5 State 1 gates ONLY** locally (`B01` / `L4-02` — NEVER invoking post-review State 3 signature verifiers!).
   - Supervisor commits immutable candidate commit(s) (**0 `--amend`**), rejects untracked files (`git ls-files -z --others --exclude-standard`) or dirty worktrees, verifies complete NUL-delimited tree diff across every repo against `§2 Write Set` (`git diff -z --name-status --find-renames "$base_sha" "$candidate_sha"`, validating both rename sides).
   - **Expected-Absent New-Repository Creation Flow for `P0.7` (`controllm`, `B12`):** Before `P0.7`, `preflight-baseline.json` pins `.repositories.controllm = {"status": "created_in_P0.7", "base_sha": null, "created_sha": null}` and `test ! -e ~/projects/packages/controllm`. For `controllm`, Supervisor sets `creation_mode: "new_repo"` and `base_sha: "4b825dc642cb6eb9a060e54bf8d69288fbee4904"` (Git's canonical empty tree SHA), diffs with `git -C ~/projects/packages/controllm diff -z --name-status 4b825dc642cb6eb9a060e54bf8d69288fbee4904 "$candidate_sha"`, verifies 100% of created paths match `P0.7 §2` and zero product literals exist.
   - Supervisor writes `${SUPERVISOR_STATE_DIR}/${TASK_ID}/candidate-manifest.json` obeying this exact producer schema (`B03` / `L4-07`):
     ```json
     {
       "schema_version": "flexcrm.candidate-manifest.v2",
       "task_id": "P0.4",
       "profile": "full",
       "flexcrm_card_sha": "<40-hex-flexcrm-HEAD-at-task-start>",
       "active_executor": "agy/gemini-4-hydrogen-xhigh",
       "author_history": ["agy/gemini-4-hydrogen-xhigh"],
       "repos": [
         {
           "name": "vaulter",
           "path": "/home/vostrikov/projects/packages/vaulter",
           "target_ref": "main",
           "creation_mode": "existing_repo",
           "base_sha": "<40-hex-or-4b825dc642cb6eb9a060e54bf8d69288fbee4904-for-new_repo>",
           "candidate_sha": "<40-hex>",
           "tree_sha256": "<64-hex>"
         }
       ]
     }
     ```
3. **State 1 — Supervisor-Owned Gate Execution & Evidence Freeze (`B01`, `B09`):** Supervisor runs every task's §5 State 1 gate directly on the immutable candidate commits with explicit `FLEXCRM_PROFILE` (`m1-mvp` or `full`), capturing per-lane JUnit XMLs and gate logs strictly under `${SUPERVISOR_STATE_DIR}/${TASK_ID}/gates/` (outside executor write mounts). For **`P10.4`**, State 1 runs the 6 isolated acceptance blocks (`FLEXCRM_PROFILE="$FLEXCRM_PROFILE" FLEXCRM_BASE_SHA=<sha> bash tools/tests/flexcrm-acceptance.sh --profile="$FLEXCRM_PROFILE"`), runs the supervisor-owned release summary validator, and freezes the immutable evidence bundle + `evidence_digest` into `${SUPERVISOR_STATE_DIR}/P10.4/${FLEXCRM_PROFILE}/evidence/` **BEFORE** reviewer dispatch.
4. **State 2 — Bounded Review (`MAX_REVIEW_ROUNDS = 1`, Hard Cap `2`), Canonical Round-2 Transition Table & `P10.4` Release Exception (`ADR-075`, `B02`, `M01`, `M11`):**

   | Round 1 Verified Outcome | Applies To | Mandatory Supervisor Transition |
   |---|---|---|
   | **Outcome A:** `verdict == "APPROVED"` AND `blocker == 0 && major == 0` (authenticated reviewer `==` assigned reviewer) | All tasks (`P0.1..P10.4`) | Proceed directly to **State 3** (`P10.4` requires BOTH signers to emit `APPROVED` on the identical `candidate_manifest_sha256` & `evidence_digest`). Non-release `Minor`/`Nit` items are logged to `PROGRESS.md` or optionally resolved in 1 bash-verified commit; **`P10.4` RELEASE EXCEPTION (`B02`):** NEVER apply a post-approval minor fix without re-running State 1 + fresh Double Review! |
   | **Outcome B:** `verdict == "CONDITIONAL_PASS_MECHANICAL"`, `mechanical_closure_allowed == true`, `1–2` isolated mechanical `Blocker`/`Major`, zero security/RLS redesign | **Non-release tasks ONLY (`TASK_ID != "P10.4"`)** | Executor applies **1 single bounded correction (`max_corrections = 1`)** + passes State 1 gates + deterministic Closure Verifier validates diff & `deterministic_check` predicates **WITHOUT Round 2** (`review_rounds == 1`). **FORBIDDEN on `P10.4`!** |
   | **Disputed `NEEDS_FIXES`** | All tasks (`adjudication_attempts <= 1` per round) | Invoke `:ro` **Adversarial Verifier ONCE** (`M11`, recorded in `review-attempts.jsonl`, `< 10%` FP cap). Route dispositions back to issuing reviewer ONCE for final ruling (`APPROVED` with `blocker==0 && major==0`, or confirmed `NEEDS_FIXES`). Zero infinite re-dispute loops; Verifier NEVER routes straight to merge (`L4-03`). |
   | **Confirmed Round-2 Trigger:** (`>= 3` confirmed `Blocker`/`Major`) OR (any Security/RLS/Data-Loss `Blocker`) OR (fundamental contract/scope mismatch) | All tasks (hard ceiling `review_rounds == 2`) | Run mid-phase `retrospective-tune`, create NEW candidate commit/manifest (updating `author_history`), re-run ALL State 1 gates, invalidate prior receipts, and run scoped **Round 2** (`review-attempts.jsonl` enforces monotonic round `2`, rejecting replays). On `P10.4`, BOTH signers must sign the new candidate! |
   | **Confirmed Non-Mechanical `1–2` `Blocker`/`Major` Outside Round-2 Criteria** (`mechanical_closure_allowed == false` AND not a Round-2 trigger) | Non-release & `P10.4` | **EXPLICIT STOP-THE-LINE (`D6-2` / Architect escalation)** — NEVER silently force an unauthorized Round 2 or smuggle a mechanical bypass! *(On `P10.4`, any confirmed `Blocker`/`Major` that meets Round-2 criteria enters Round 2 Double Review; any other confirmed `Blocker`/`Major` halts at STOP-THE-LINE for explicit Architect remediation authorization.)* |
   | **Any Confirmed `Blocker`/`Major` After Round 2** | All tasks (`round3 == 0%`) | **IMMEDIATE `D6-2` HARD STOP** escalating full `retrospective-tune` dossier to Human/Architect (**Round 3 FORBIDDEN**). |

5. **State 3 — Trusted Pre-Merge Verifier, Symbolic-Branch Crash-Resumable `--ff-only` Integration & Post-Convergence Tag Op (`B04`, `B09`, `B12`, `B15`):**
   - Run Supervisor's trusted pre-merge receipt/signature verifier **strictly outside the candidate tree** against `${SUPERVISOR_STATE_DIR}/${TASK_ID}/reviews/` confirming eligible authenticated receipt(s) matching `(task_id, profile, review_round <= 2, author_history, candidate_manifest_sha256, evidence_digest)`.
   - Integrate **every** repo in `candidate-manifest.json` with symbolic branch verification (preventing detached HEAD!), crash-resume idempotency when the signed `candidate_sha` was already integrated before receipt persistence, and explicit `P0.7` new-repo branch creation (`B04`, `B12`):
     ```bash
     set -euo pipefail
     # Executed per repo entry {name, path, target_ref, creation_mode, base_sha, candidate_sha} from verified candidate-manifest.json
     branch="$target_ref"
     if [ "$creation_mode" = "new_repo" ]; then
       # B12: Expected-absent repository creation flow (P0.7 controllm): create refs/heads/main ONCE
       existing_ref="$(git -C "$repo_path" rev-parse --verify -q "refs/heads/${branch}" || true)"
       if [ -z "$existing_ref" ]; then
         git -C "$repo_path" update-ref "refs/heads/${branch}" "$candidate_sha" ""
         git -C "$repo_path" symbolic-ref HEAD "refs/heads/${branch}"
         git -C "$repo_path" reset --hard "$candidate_sha"
       elif [ "$existing_ref" = "$candidate_sha" ]; then
         # Crash-resume idempotency: signed tip already created on refs/heads/${branch}
         git -C "$repo_path" checkout "$branch"
       else
         echo "UNEXPECTED_NEW_REPO_TIP: ${repo_path} refs/heads/${branch}=${existing_ref} != ${candidate_sha}" >&2; exit 1
       fi
     else
       git -C "$repo_path" checkout "$branch"
       # B04: Assert symbolic destination branch (NEVER detached HEAD!)
       test "$(git -C "$repo_path" symbolic-ref -q HEAD)" = "refs/heads/${branch}"
       cur_tip="$(git -C "$repo_path" rev-parse --verify "refs/heads/${branch}")"
       if [ "$cur_tip" = "$base_sha" ]; then
         git -C "$repo_path" merge --ff-only "$candidate_sha"
       elif [ "$cur_tip" = "$candidate_sha" ]; then
         # B04: Crash-resume when signed candidate_sha was already integrated prior to receipt write
         :
       else
         echo "BRANCH_TIP_DRIFT: ${repo_path} refs/heads/${branch}=${cur_tip} expected ${base_sha} or ${candidate_sha}" >&2; exit 1
       fi
     fi
     # B04: Read back refs/heads/${branch} + symbolic HEAD + clean worktree BEFORE writing receipt
     test "$(git -C "$repo_path" symbolic-ref -q HEAD)" = "refs/heads/${branch}"
     test "$(git -C "$repo_path" rev-parse --verify "refs/heads/${branch}")" = "$candidate_sha"
     test -z "$(git -C "$repo_path" status --porcelain)"
     ```
   - Write resumable per-repo integration receipt `${SUPERVISOR_STATE_DIR}/${TASK_ID}/integration/${repo}.json`. For `P0.7` (`controllm`), immediately perform the single audited `null -> $candidate_sha` update of `.repositories.controllm.{created_sha,p07_receipt_sha256}` in `${SUPERVISOR_STATE_DIR}/preflight-baseline.json`!
   - **Supervisor Post-Convergence Tag Operation (`B15` — Phase 00 Convergence BEFORE `P0.8` Peeled-Tag Verification):** Because `P0.8`'s executor only has write access to `corex`, `proxyma`, and declared `flexcrm` paths (NEVER `P0.1..P0.7` repos!), once `P0.8`'s Stage 1 18-gate convergence AND cold Stage 3 multi-consumer dry-run (`flexcrm` 5 cells + `flexcms` + `edufy`) pass on immutable candidate SHAs, **the Supervisor itself** executes the audited Post-Convergence Tag Operation creating/verifying annotated tags on the integrated, reviewed candidate SHAs (specifically `tariffler` `refs/tags/v0.1.0^{commit} == P0.1 candidate_sha` + declared Phase 00 producer tags), records the tag receipt under `${SUPERVISOR_STATE_DIR}/phase-00/post-convergence-tags.json`, and **THEN** executes `P0.8`'s / `Phase 00`'s peeled-tag Ed25519 receipt verifier (`tools/bin/verify-phase00-release-receipt`)!
   - Only after ALL repos in the manifest have verified integration receipts does Supervisor append the profile-keyed `DONE` receipt to `${SUPERVISOR_STATE_DIR}/PROGRESS.md`, remove `$BUNDLE_DIR`, run mid-phase `retrospective-tune` if triggered (resuming the DAG cleanly without invoking `Phase GREEN Auditor`), and invoke the author-excluded `Phase GREEN Auditor` **ONLY if the task closes a phase** (`M12`)!

### 5.2 Stage 3 Mandatory Self-Healing Plan-Effectiveness Loop (`retrospective-tune` vs Phase-Exit `Phase GREEN Auditor`, `ADR-075`, `M12`)

Mid-phase **`retrospective-tune`** (tunes upcoming artifacts and **resumes the current DAG** without triggering a phase audit) is strictly separated from phase-exit **`Phase GREEN Auditor`** (invoked **ONLY after a phase's closing task**: `P0.8, P1.7, P2.8, P3.7, P4.9, P5.7, P6.6, P7.7, P8.6, P9.7, P10.4`).

Whenever **ANY** of these 4 triggers fires:
1. *(Mid-phase)* A task enters **exceptional Round 2 review** (`review_rounds == 2`), OR
2. *(Mid-phase)* `context-scout` emits `>= 1` **`BLOCKING:` `Unknowns:`** caused by unclear/incomplete plan instructions, OR
3. *(Mid-phase)* `>= 2` tasks in the same phase fail their first deterministic gate or accumulate `>= 2` Major findings in Round 1, OR
4. *(Phase-exit)* After the **closing task of a phase** integrates (mandatory telemetry audit immediately preceding `Phase GREEN Auditor`).

The Supervisor **MUST** execute the **4-Step `retrospective-tune` Protocol** BEFORE launching dependent or next-phase tasks:
1. **Root-Cause Classification** (pick exact primary cause):
   - `PLAN_AMBIGUITY` — unclear step, missing SPI signature, or conflicting spec in `PX.Y` / `specs/*`.
   - `SCOUT_GAP` — `§1 Minimal Reads` or `context-scout` omitted a key caller, schema, or fixture.
   - `GATE_GAP` — deterministic bash gate did not catch a defect that the reviewer had to find manually.
   - `MODEL_FIT` — wrong effort tier (`high` vs `xhigh`) or executor family mismatch (`Hydrogen` vs `Sol`) for this task archetype.
2. **Append Structured Telemetry Record** to **`plan/runtime/plan-retrospective-log.jsonl`** (one compact JSON object per line):
   ```json
   {"ts":"2026-11-30T20:00:00Z","task_id":"P2.4","executor":"agy/gemini-4-hydrogen-xhigh","reviewer":"codex/gpt-6.2-astra:xhigh","scout":"codex/gpt-6.1-terra:medium","review_rounds":2,"blocker_count":1,"major_count":3,"root_cause":"GATE_GAP","elapsed_min":18,"adjustment":"Added static SQL cast check to phase gate & tightened Minimal Reads in P2.5"}
   ```
3. **Apply Immediate Bounded Corrective Adjustment** to upcoming plan artifacts (**NEVER** mutating completed tasks' history):
   - Clarify ambiguous clauses or add missing slice links in affected upcoming `PX.Y` cards (`§1 Minimal Reads` / `§3 Step-by-Step`).
   - Promote repeatable review defects into a deterministic `< 10s` **Bash Gate / CI collector** so subsequent tasks catch them locally instead of spending review tokens.
   - Re-tune `context-scout` reads/tier or adjust effort (`high -> xhigh`) / swap executor family (`Hydrogen <-> Sol`, always recomputing non-author reviewer from `author_history`) for analogous upcoming tasks.
4. **Verify Workflow Quality KPIs (Checked at Every Phase Exit Gate before `Phase GREEN Auditor`):**
   - **`first_pass_approval_rate >= 85%`** (Pass on Review Round 1 or non-release Outcome B mechanical closure without Round 2)
   - **`round2_exception_rate <= 15%`**
   - **`round3_rate == 0%`** (**hard invariant**)
   - **`scout_unknown_block_rate`** trending downward phase-over-phase after `retrospective-tune` adjustments.

### 5.3 Five `D6` Hard Stop Triggers (Immediate Pipeline Pause)

| # | `D6` Hard Stop Trigger | Detection Condition | Mandatory Supervisor Action |
|---:|---|---|---|
| **1** | **Cardinal Invariant Breach** | Any violation of `tenant-isolation` (RLS / `Н1–Н4`), `money/billing` (`float`, RU VAT 22%, `E2E-14`), load-bearing architecture (`W1..W12`, `S21`), or `>0` lines of `flexcrm` in upstream repos that cannot be resolved cleanly within `§2 Write Set` | Halt immediately; mark task `BLOCKED (D6-1)` in `${SUPERVISOR_STATE_DIR}/PROGRESS.md`; escalate full diff + log paths to owner. |
| **2** | **Unresolved Verified `Blocker`/`Major` After Round 2 (`round3 == 0%`) OR Stop-the-Line Non-Mechanical Issue** | Any confirmed `Blocker`/`Major` remains open after exceptional **Review Round 2** (Round 3 forbidden by `ADR-075`), OR a confirmed non-mechanical `1–2` `Blocker`/`Major` falls outside Round-2 criteria (`M11`) | Halt immediately; append `retrospective-tune` record to `plan/runtime/plan-retrospective-log.jsonl`; mark `BLOCKED (D6-2)`; escalate full dossier to Human/Architect — NEVER loop Round 3, force an unauthorized Round 2, or waive `Blocker`. |
| **3** | **`Phase GREEN Auditor` Returns `RED`** | Fresh-context phase-exit auditor fails `PHASE.md` exit gate, finds cross-task drift, or flags `round3_rate > 0%` and remains `RED` after `1` targeted remediation round | Halt before opening next phase; mark phase `RED (D6-3)`; escalate audit report. |
| **4** | **Missing Mandatory `owner_gate` / Model / Signer** | Any verified CLI model (`codex`: `gpt-6.2-sol`, `gpt-6.2-astra`, `gpt-6.1-terra`; `agy`: `gemini-4-hydrogen-{xhigh,high,medium,low}`, `gemini-4-neon-{high,xhigh}`) or `swissknifeman` `context-scout` unavailable or fails exact `==` model check at Preflight; `P10.4` missing 2 distinct non-author signers after `author_history` exclusion; pending byte-bound schema approval | Halt immediately (`D6-4`); **ZERO silent fallback to author model** and **ZERO single-signer waivers**. |
| **5** | **Budget / Iteration Exhaustion** | Token, wall-clock, or tool-call ceiling reached mid-program | Execute clean pause: verify clean git trees, flush all receipts to `${SUPERVISOR_STATE_DIR}/PROGRESS.md`, `plan/runtime/plan-retrospective-log.jsonl` + `${SUPERVISOR_STATE_DIR}/handoff.md` with exact resume task ID and `FLEXCRM_BASE_SHA`. |

---

## 6. Hard Gate Hygiene Rules (Non-Negotiable Verification Discipline)

Every task gate (`§5`), phase exit gate (`PHASE.md`), and the 6-block release harness (`tools/tests/flexcrm-acceptance.sh`) **MUST** obey all 11 rules below:

1. **ZERO `set +e` Around Gate Blocks (`Audit B3-#1` / `FM-20`):** Wrapping functions or blocks in `set +e` silently masks failing subcommands (`false; true`). Dispatch EVERY acceptance block as an isolated child process and include a startup self-audit regex (`exit 98`) forbidding `set +e`:
   ```bash
   rc=0
   bash -euo pipefail "$SCRIPT_SELF" --run-block "$n" \
     >"$OUT_DIR/block-$n.out" 2>"$OUT_DIR/block-$n.err" || rc=$?
   printf '%s\n' "$rc" >"$OUT_DIR/block-$n.exit"
   ```
2. **ZERO `php -r 'assert(...)'`:** Production/CI PHP often sets `zend.assertions = -1`, silently turning `assert(...)` into a no-op! Always use explicit `if (...) { fwrite(STDERR, "...\n"); exit(1); }` (and ban `php -r.*assert(` in the harness startup regex).
3. **Mandatory Explicit Immutable N-1 `contracts compat --base-dir` (`L4-26`, `M05`):** NEVER invoke `contracts compat` without `--base-dir`, NEVER leave `BASE_CONTRACTS_DIR` uninitialized under `set -u`, and NEVER default `CONTRACTS_BASELINE_SHA` to `HEAD` or the candidate's own `contracts/` directory! Always extract the preflight-verified immutable N-1 `contracts` archive (`${SUPERVISOR_STATE_DIR}/contracts-n1-baseline.tar` via `${SUPERVISOR_STATE_DIR}/preflight-baseline.json`) into a fresh temp directory, record `contracts_baseline.sha` in `compat-meta.json`, and validate with frozen `jq -e`:
   ```bash
   jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' "$OUT_DIR/compat.json"
   ```
4. **Mandatory `db catalog --out=<file>` -> `db verify --catalog=<file>` & Single-Target `2x db grants` (`L4-25`, `B11`):** NEVER pass a bare `--catalog` flag to `tools/bin/db verify` and NEVER run `db grants --check`. Allocate ONE guarded DB target and 8-hex `FLEXCRM_TEST_RUN_ID` per proof: generate a nonempty catalog file (`tools/bin/db catalog --target=<t> --out=<file>` && `test -s <file>`), pass `--catalog=<file>` explicitly to `tools/bin/db verify`, apply `tools/bin/db grants` **twice** against that exact same DB/run ID comparing resulting privilege state for idempotency, and run `tools/bin/db matrix` against that exact same target.
5. **Exact `batch.json` + Full Child `receipt.json` & JUnit XML Verification (`Audit B4-#17`, `L4-27`, `M06`):** Parse the exact `batch.json` path directly from `tools/bin/suite --batch` stdout (`suite batch: passed; storage/hybrid/suite/<RUN>/batch.json`) — NEVER use `find -mmin`, `-newer`, or `cp --backup=numbered`, and NEVER skip child receipt validation! Enforce non-empty `batch_id`/`run_id`, strict PHP field types (`is_string`, `is_int`), run-local artifact paths (`realpath()` strictly inside `realpath(dirname($batchJson))`), cryptographic `sha256` match on every expected tuple's `junit.xml`, AND direct XML parse asserting `tests > 0 && failures === 0 && errors === 0 && skipped === 0`.
6. **ZERO Bare `! grep` Under `set -e` — Explicit 3-Outcome Scanner Over Non-Empty Tracked Inputs (`L4-24`):** Standalone `! grep` under `set -e` does NOT terminate Bash when forbidden text is found, and masks missing/unreadable paths! Before every negative scan, enumerate tracked files via `git ls-files -z` (asserting count `> 0`) and evaluate `grep`'s 3 exit codes explicitly (`rc=0; grep ... || rc=$?; case "$rc" in 0) exit 1;; 1) ;; *) exit "$rc";; esac`).
7. **`S21` `Migrator::paths()` Zero-Vendor Migration Check (`L1-33`):** Boot every cell (`central`, `crm`, `files`, `comms`, `ai`) with `packman.schema.auto_load_migrations = false` and assert **0** paths matching `vendor/axiomasoft/*`, `vendor/knowkit/*`, `vendor/agentools/*`, or `.private/*` in `app('migrator')->paths()` (derived from the frozen Composer package inventory).
8. **PHPStan Isolation JSON Field:** Assert `.phpstan != null and .phpstan.scanned_php_files > 0 and .phpstan.errors == 0` (NEVER the nonexistent field `.files_scanned`).
9. **BuildKit OCI Attestations (NO `docker --load`):** Build production images strictly with `docker buildx build --sbom=true --provenance=mode=max,version=v1 --output type=oci,dest=...` (or `--push`). `docker buildx --load` is strictly banned (`FM-21`) because it strips SPDX SBOM & SLSA v1 Provenance. Verify both predicates via `tools/bin/verify-oci-attestations.sh`.
10. **Single 4-Factor Conjunctive `TestResourceGuard` (`P11.2`, `L4-09`, `B05`):** Every destructive DB command (`DROP DATABASE`, `migrate:fresh`, `TRUNCATE`, `provision-sim teardown`) MUST pass ALL 4 conjunctive factors simultaneously or abort with exit code **`99`** before sending SQL: (1) `APP_ENV === 'testing'` (reject unset/`local`/`staging`/`production`), (2) DB name matches `^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$` (for simulated tenant accounts) or `^flexcrm_test_[0-9a-f]{8}_(cp|tpl_v[0-9]+)$` (for test control/template DBs) with the 8-hex suffix/segment equal to `FLEXCRM_TEST_RUN_ID`, (3) `pg_shdescription` starts with `flexcrm-test-run:<FLEXCRM_TEST_RUN_ID>`, (4) DB host is in `FLEXCRM_TEST_ALLOWED_DB_HOSTS` (with `--confirm-db` as an additional 5th CLI confirmation on teardown; ZERO `is_sim_resource` OR bypass!).
11. **Supervisor-Owned Release Validator & Non-Null Numeric `jq` (`L4-05`, `L4-21`, `L4-28`):** NEVER compare potentially null JSON fields with bare `< 5.0` in `jq` (`null < 5.0` evaluates `true` in `jq`!). ALWAYS require `(.metric | type == "number") and (.metric < 5.0)`. Validate release `summary.json` through ONE supervisor-owned validator checking explicit `--profile "$FLEXCRM_PROFILE"`, exact 20 repo keys with per-repo `base_sha`/`final_sha` (including `controllm.base_sha == null` & audited creation lineage), unique block IDs `[1,2,3,4,5,6]`, child `block-<1..6>.exit == 0` and evidence digest cross-checks, ancestry of all prior phase-close `Phase GREEN` receipts (`M13`), and profile-keyed Phase 10 completion.

---

## 7. Ready-to-Paste `/goal` Orchestrator Launch Prompt (Gemini 4 Hydrogen — `ADR-075`)

Copy and paste the fenced block below verbatim to launch the FlexCRM multi-agent execution swarm. Set `FLEXCRM_PROFILE` explicitly to `m1-mvp` (`P00..P07` + `P10`, **63 tasks**) or `full` (`P00..P10`, **76 tasks** — zero silent default), set `FLEXCRM_SUPERVISOR_STATE_DIR` outside every repo mount, and export explicit `CONTRACTS_BASELINE_SHA`.

```markdown
/goal Execute the FlexCRM Backend & API-First Master Plan (`plan/`) in `/home/vostrikov/projects/flexcrm` and the 19 Axioma ecosystem repositories (`/home/vostrikov/projects/packages/{packman,tenant,azguard,corex,tariffler,billium,commerz,vaulter,vaulter-collaboration,vaulter-sheets,vaulter-editor-pro,vaulter-ai,chatom,sockit,agenthub,knowkit,proxyma,controllm}` + `/home/vostrikov/projects/edufy/.private/agentools-platform`) under explicit `FLEXCRM_PROFILE="full"` (or `FLEXCRM_PROFILE="m1-mvp"` for `P00..P07` + `P10`), explicit `FLEXCRM_SUPERVISOR_STATE_DIR="/var/lib/flexcrm-supervisor"` (OUTSIDE every executor write mount!), and explicit approved `CONTRACTS_BASELINE_SHA`.

### 1. Your Role & Hard Authority Boundary (`ADR-010` + `ADR-075`)
You are **Gemini 4 Hydrogen**, the Supervisor-Orchestrator.
- You **NEVER** write or patch production code manually. Store ALL supervisor state (`preflight-baseline.json`, `contracts-n1-baseline.tar`, `PROGRESS.md`, `handoff.md`, `candidate-manifest.json`, `reviews/`, `review-attempts.jsonl`, `integration/`, `phases/`, signing keys/fingerprints, frozen `P10.4` evidence) strictly under `${FLEXCRM_SUPERVISOR_STATE_DIR}` outside every executor write mount (`B09`).
- Drive the concrete acyclic DAG (`P0.1..P10.4`, incl. `P2.6 -> P2.4`, `P4.4 -> P6.3`, `P5.6 -> P9.2`, `P7.1 -> P8.5`, `P0.7b -> P8.1, P8.2`) through the **4-Stage Workflow Loop**:
  - **Stage 0 (`context-scout` Pre-Flight, `M10`):** `swissknifeman` `context-scout` (`exec/v1` JSON, read-only, programmatically verified `<= 8000` output tokens + `Unknowns:`) on `codex/gpt-6.1-terra (medium)` (fallback `agy`: `gemini-4-hydrogen-medium` on `P0.*`, `P7.7`, `P10.*` and `gemini-4-hydrogen-low` otherwise, using sandbox-visible `/plan` & `/skm` paths).
  - **Stage 1 (`Execute + 100% Local State 1 Gates`, `B01`):** **`agy/gemini-4-hydrogen-xhigh` (27)**, **`agy/gemini-4-hydrogen-high` (23)**, **`codex/gpt-6.2-sol` (20 `high` + 6 `xhigh` = 26)** (**ZERO `Astra` or `Neon` executors!**) with ONLY declared repos mounted writable. Executors run ONLY §5 **State 1** gates locally (NEVER post-review State 3 signature verifiers).
  - **Stage 2 (`Bounded Review`, `MAX_REVIEW_ROUNDS = 1`, Hard Cap `2`, `round3 == 0%`):** Build & digest ONE immutable `:ro` bundle ONCE per candidate SHA (`git archive`, `0 .git`, `flexcrm_card_sha` guaranteed even on external-only tasks like `P0.4`; `codex --skip-git-repo-check`; `bwrap` capability-tested with `$AGY_BIN_DIR` + auth mounts or Docker fallback). **100% cross-provider primary reviews** (`Hydrogen-* -> codex/gpt-6.2-astra`; `Sol-* -> agy/gemini-4-neon-{high,xhigh}`). **`P10.4` Mandatory Double Review:** primary cross-provider `agy/gemini-4-neon-xhigh` + additional same-provider, different-model non-author `codex/gpt-6.2-astra (xhigh)` (explicit 3rd-signer fallback `agy/gemini-4-hydrogen-xhigh` `:ro` ONLY if both `Astra` & `Neon` are author-excluded; **RELEASE EXCEPTION `B02`:** ZERO mechanical closure and ZERO post-approval minor fix on `P10.4`!). Dynamically verify authenticated serving model identity via exact allowlist equality (`==`), monotonic `review-attempts.jsonl`, and `APPROVED => (blocker == 0 && major == 0)`.
  - **Stage 3 (`retrospective-tune`, Checked Symbolic-Branch Merge, Post-Convergence Tag Op & Phase GREEN Auditor):** Mid-phase `retrospective-tune` tunes upcoming cards/gates and **resumes the current DAG**; phase-exit **`Phase GREEN Auditor`** runs **ONLY after the closing task of a phase** (`high` on `00, 01, 04, 06, 08, 09`; `xhigh` on `02, 03, 05, 07, 10`; Phase 10 audit distinct from `P10.4` Double Review), binding immutable `(phase, profile, phase_close_tips)` verified by ancestry at release (`M12`, `M13`, `N04`).
- Enforce **`parallel = 1`** inside `/home/vostrikov/projects/flexcrm`. Parallel execution is allowed ONLY across disjoint external repos in `Phase 00` (`P0.1..P0.6`).

### 2. Minimal Starting Reads (Read These 4 Files First — Do NOT Bulk-Load All 76 Cards!)
1. `plan/README.md`
2. `plan/05-MASTER-ROADMAP-AND-EXECUTION.md`
3. `plan/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`
4. `plan/DECISIONS.md`

### 3. Mandatory Preflight Gate (Before `P0.1` — Zero Silent Fallback!)
1. **Live Multi-Provider Availability Probe & `swissknifeman` `context-scout` Check (`B07`):** Run Section 3.1 probing ALL verified CLI models through the exact same capability-tested `:ro` sandbox (`bwrap` mounting `$AGY_BIN_DIR` & auth config, OR Docker fallback on `bwrap` absence/capability failure), verifying exact allowlist model identity (`==`, NEVER prefix match) and `context-scout.md`/`scout.toml`. Any failure → **IMMEDIATE `D6-4` HARD STOP**.
2. **Exclusive Atomic Baseline & Explicit N-1 Contracts Capture (`M03`, `M04`, `M05`):** Run Section 3.2 requiring explicit `CONTRACTS_BASELINE_SHA` (NEVER `HEAD`!), parsing actual OpenAPI/event JSON entry counts, pinning `phase00_receipt_pubkey_sha256`, publishing atomically from a private `0700` `mktemp -d` into `${FLEXCRM_SUPERVISOR_STATE_DIR}/preflight-baseline.json`. On resume, verify exact 19+1 repo identities, recorded ancestry, archive digest provenance, and signed `null -> created` `controllm` transition!
3. **Local Toolchain & 4-Factor Guard Check (`B05`):** Run Section 3.3 verifying PHP `^8.6` (+ 14 extensions), Composer, Docker Compose `>= 2.24.4`, BuildKit, capability-tested `bwrap` or Docker, `jq`, Node `>= 26.13.1`, `libatomic1`, `APP_ENV=testing`, `FLEXCRM_TEST_ALLOWED_DB_HOSTS`, and 8-hex `FLEXCRM_TEST_RUN_ID`.

### 4. Mandatory 4-Stage Per-Task Execution Loop (`P0.1` .. `P10.4` per `FLEXCRM_PROFILE`)
For each DAG-unblocked task `PX.Y`:
1. **Stage 0 — `context-scout` Pre-Flight (`M10`):** Run Section 4.1 (`exec/v1`, `<= 8000` tokens verified programmatically, `Unknowns:` mandatory). Halt on any `BLOCKING:` unknown, fix card/spec + run mid-phase `retrospective-tune` first.
2. **Stage 1 — Execute + Local State 1 Gates + Manifest (`B01`, `B03`, `B12`):**
   - Dispatch exact roster Executor with ONLY declared repos writable + read-only temp copy of `context-map.md`. Executor runs **§5 State 1 ONLY** locally.
   - Commit immutable candidate commits (`0 --amend`), verify clean worktrees & NUL-delimited tree diff (`4b825dc642cb6eb9a060e54bf8d69288fbee4904` empty-tree diff for new repo `P0.7` `controllm`!), write `${FLEXCRM_SUPERVISOR_STATE_DIR}/${TASK_ID}/candidate-manifest.json` ALWAYS including **`flexcrm_card_sha`** + `active_executor` + `author_history`.
   - **State 1:** Supervisor runs ALL §5 State 1 gates directly on candidate commits, freezing evidence & JUnit XMLs under `${FLEXCRM_SUPERVISOR_STATE_DIR}`. For **`P10.4`**, State 1 runs the 6 isolated blocks + supervisor-owned validator and freezes evidence BEFORE reviewer dispatch.
3. **Stage 2 (State 2) — Bounded `:ro` Review (`B02`, `B07`, `B08`, `M01`, `M11`):**
   - Build & digest ONE immutable `:ro` bundle ONCE per candidate SHA (`0 .git`; `codex --skip-git-repo-check`), resolve non-author reviewer(s) dynamically from `author_history` (3rd-signer fallback `agy/gemini-4-hydrogen-xhigh` `:ro` ONLY if both `Astra` & `Neon` are author-excluded), verify exact `==` serving model identity, monotonic `review-attempts.jsonl`, and `APPROVED => (blocker == 0 && major == 0)`.
   - Follow §5.1 canonical Round-2 transition table: Outcome A → State 3; Outcome B (`CONDITIONAL_PASS_MECHANICAL`, **non-release tasks ONLY — FORBIDDEN on `P10.4`!**) → 1 fix + gates + deterministic closure without Round 2; Disputed `NEEDS_FIXES` → bounded 1-step `:ro` Adversarial Verifier (`adjudication_attempts <= 1`, `< 10%` FP cap) routed back to issuing reviewer ONCE for final ruling; Confirmed Round-2 trigger (`>=3 Blocker/Major` | Security/RLS/Data-Loss Blocker | contract/scope mismatch) → mid-phase `retrospective-tune` + new candidate + State 1 gates + Round 2; Confirmed non-mechanical `1–2` outside Round-2 criteria → **STOP-THE-LINE (`D6-2`)**; Any confirmed `Blocker`/`Major` after Round 2 → **IMMEDIATE `D6-2` HARD STOP (`round3 == 0%`)**.
4. **State 3 — Pre-Merge Verifier, Symbolic-Branch Integration & Post-Convergence Tag Op (`B04`, `B09`, `B12`, `B15`):**
   - Run supervisor pre-merge verifier outside candidate tree against `${FLEXCRM_SUPERVISOR_STATE_DIR}/${TASK_ID}/reviews/` (on `P10.4`, verify BOTH `APPROVED` receipts match identical `candidate_manifest_sha256` & `evidence_digest`).
   - Integrate every repo asserting `symbolic-ref HEAD == refs/heads/${branch}`, supporting crash-resume if signed tip was already integrated, creating `refs/heads/main` once for `P0.7` `controllm` (and updating `.repositories.controllm.{created_sha,p07_receipt_sha256}` in `preflight-baseline.json`), and reading back `refs/heads/${branch} == $candidate_sha`.
   - On `P0.8` after Stage 1 18-gate + Stage 3 consumer qualification pass, execute the **Supervisor Post-Convergence Tag Operation (`B15`)** tagging reviewed integrated candidate SHAs (`tariffler v0.1.0`, etc.) BEFORE running `verify-phase00-release-receipt`!
5. **Stage 3 — Mid-Phase `retrospective-tune` vs Phase-Exit `Phase GREEN Auditor` (`M12`, `M13`, `N04`):**
   - Run mid-phase `retrospective-tune` on Round 2, blocking scout `Unknowns:`, or `>= 2` phase retries (`plan/runtime/plan-retrospective-log.jsonl`), tune upcoming cards/gates, and **resume current DAG**.
   - **ONLY after a phase's closing task** (`P0.8, P1.7, P2.8, P3.7, P4.9, P5.7, P6.6, P7.7, P8.6, P9.7, P10.4`), run phase-exit `retrospective-tune` KPI check + `PHASE.md` exit gate + fresh author-excluded `Phase GREEN Auditor` (`effort=high` on `00, 01, 04, 06, 08, 09`; `effort=xhigh` on `02, 03, 05, 07, 10`), writing immutable `(phase, profile, phase_close_tips)` receipt to `${FLEXCRM_SUPERVISOR_STATE_DIR}/phases/`.

### 5. Immutable Stack & Domain Invariants (Never Compromise)
- **Stack:** PHP `^8.6` in all 5 `apps/*`, `billium`, `controllm` (`>=8.4 <8.7` PHP 8.4 syntax compatible in shared Axioma packages); Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`); PG 19 (`ext` schema: `pgvector`, `ltree`, `btree_gist`, `pg_trgm`; `citext` banned); 28 fixed PG cluster roles; Redis 7 (`AOF everysec`, `noeviction`, 3 distinct stores); Laravel Reverb (`:8081`, `/broadcasting/user-auth` + `/broadcasting/auth`); Packman `0.1.2` (`auto_load_migrations = false`, `S21` 0 `vendor/{axiomasoft,knowkit,agentools}/*` migrations, 18 gates, `ddl_mode='schema_set_managed'`); Node `>=26.13.1` + `libatomic1`; Zero-AGPL S3 (`SeaweedFS`/`Ceph RGW`, NO `minio/minio`); ClamAV `>=1.5.5`; `brick/math ^1.0`; **0 `float`** in money/credits/tokens; RU VAT `22%` (`2200 bps`) in FlexCRM regional driver; **0 lines of `flexcrm|edufy|school_id|construction|smeta|402-fz`** in `~/projects/packages/*` & `.private/agentools-platform`.
- **Laravel & Clean Arch:** Standard `database/migrations/*.php` (`Schema::create` + `DB::unprepared` for RLS/triggers/GIST/`ltree`/`halfvec`); `ServiceProvider <= 80 LOC`; `noImplicitQueryBuilderCall: true`; 0-baseline Deptrac; 9 PHPStan 2.3 AST collectors; **0 IO inside `DB::transaction()`** (`W4`); PG 19 `ENABLE + FORCE RLS` on tenant schemas (`Billium` 152-table 8-group `ENABLE` without `FORCE`: `58 A + 60 B (59+1) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (source_scope::jsonb) + 2 D2b (RoutingScope::key() scope_key) + 20 D3 + 3 D4 = 152`; `SocKit` `rls_mode => 'enforced'` on `social.sck_*`); RFC 8785 JCS `varchar(96)`; `pg_try_advisory_xact_lock -> 409 command_in_progress`; `Н1–Н4` cross-account identity (zero phone/email auto-merge); Dual-Narrowing boundary-free MCP (`2026-07-28` + `2025-11-25` shim, `<module>.<verb>_<noun>`); 2-phase HITL `ConfirmationGate` (no `ai.*`); 152-FZ PII masking (`ai_pii_map` never leaves tenant DB); 402-FZ Legal Hold `HTTP 423`; all 50 `FLEX-2` invariants (`#1–#50`); Backend & API-first (zero frontend).

### 6. Three Mandatory Cross-Cutting Proofs (Astra Proofs — Profile-Scoped in `P10.4`)
1. **Proof A (Cold Clean Install & Multi-DB Tenancy):** Isolated clean pin install into fresh `mktemp -d` (`pre_install_absent: true`) + `W1..W12` + `S21` + PG 19 clean install with in-process PDO receipts from exact `$admin` connection + explicit `db catalog --out=<file>` / `db verify V1..V8 --catalog=<file>` across `control`/`template`/`account` + single-target `2x db grants` / `db matrix 4x4` + ALL **4 provisioning presets** generated from the provisioning registry (`solo_basic`, `smb_pro`, `holding_construction_ent`, **`cross_account_accountant`**) under `^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$` & `FLEXCRM_TEST_RUN_ID` / `FLEXCRM_TEST_ALLOWED_DB_HOSTS`.
2. **Proof B (Live Financial Crash-Recovery Replay — Profile-Specific):**
   - **`m1-mvp` (`F11-M1`):** Live process-crash injection between external effect and local commit across **`ControLLM` / `Tariffler`** proving `WireResult::$replayed === false` one-shot CAS on `authorize_dispatch`, `capture_v2` -> `refund_v2` / `record_overdraft_v2`, and 20-connection D6 deadlock barrier (`0` deadlocks, `0` skipped against M1 fault/invariant manifest).
   - **`full` (`F11-FULL`):** All `F11-M1` proofs **PLUS** `Billium` / `Commerz` live crash recovery & `E2E-14` Pre-PSP Refund Freeze (`0` skipped against Full fault/invariant manifest).
3. **Proof C (Live Encrypted File Custody Under Non-Owner Runtime Role):** Full encrypted lifecycle (`store -> ClamAV >=1.5.5 -> XChaCha20-Poly1305 decrypt stream_url -> 402-FZ legal_hold HTTP 423 -> delete/purge`) executed strictly under non-owner `office_files_runtime` PG role with `ENABLE + FORCE RLS` verified.

### 7. Mandatory `/goal` Termination Criteria (NEVER Emit `<!-- GOAL_COMPLETE -->` Until ALL 4 Hold!)
1. **100% Profile-Keyed Task, Workflow KPI & Phase-Ancestry Completion (`M13`):** Every task in active `FLEXCRM_PROFILE` (`63` for `m1-mvp`, `76` for `full`) is `DONE` for that exact `FLEXCRM_PROFILE` in `${FLEXCRM_SUPERVISOR_STATE_DIR}/PROGRESS.md` with valid non-author receipts bound to final `verified_repo_shas`, `plan/runtime/plan-retrospective-log.jsonl` verifies `round3_rate == 0%` + phase KPI audits, and every phase in active `FLEXCRM_PROFILE` holds an author-excluded `Phase GREEN` receipt in `${FLEXCRM_SUPERVISOR_STATE_DIR}/phases/` whose immutable `phase_close_tips` are verified ancestors (`git merge-base --is-ancestor`) of the final release tips.
2. **Supervisor-Validated 6-Block Release Acceptance on Final Candidate (`P10.4` State 1):** `FLEXCRM_PROFILE="$FLEXCRM_PROFILE" FLEXCRM_BASE_SHA=<sha> bash tools/tests/flexcrm-acceptance.sh --profile="$FLEXCRM_PROFILE"` passed ALL 6 isolated child blocks (`block-<1..6>.exit === 0`, ZERO `set +e`, ZERO bare `! grep`, ZERO `php -r 'assert(...)'`), validated by the **supervisor-owned release validator** verifying: exact profile match, exact 20 repo keys (`flexcrm.base_sha == FLEXCRM_BASE_SHA`, `flexcrm.final_sha == CANDIDATE_SHA`, `controllm.base_sha == null` & audited 40-hex `controllm.final_sha`, all `dirty == false`), unique block IDs `[1,2,3,4,5,6]` cross-checked against child exit files and evidence digests, numeric non-null metrics (`type == "number" and . < 5.0`), `skipped == 0`, `zero_test_scenarios == 0`, `missing_scenarios == 0`, `receipt_failures == 0`, `receipts_verified > 0`, `sbom_spdx_verified == true`, `slsa_v1_verified == true`, and `release_admit.passed == true` (`binding_mode == "live"`).
3. **All 3 Profile-Appropriate Astra Cross-Cutting Proofs Verified & Archived:** Proofs A (all 4 presets), B (`F11-M1` or `F11-FULL`), and C above have passed and their cryptographic receipts live under `${FLEXCRM_SUPERVISOR_STATE_DIR}/P10.4/${FLEXCRM_PROFILE}/evidence/`.
4. **3-State Mandatory Double Review & Checked Fast-Forward Merge (`P10.4` States 2–3, `B02`, `B04`, `B09`):** Final immutable `candidate_manifest_sha256` & `evidence_digest` of `P10.4` hold BOTH supervisor-captured `APPROVED` receipts (`blocker_count == 0 && major_count == 0`, ZERO mechanical closure, ZERO post-approval edits!) from the author-history-resolved signer pair (`agy/gemini-4-neon-xhigh` + `codex/gpt-6.2-astra:xhigh` for default `Sol` executor, dynamically excluding EVERY author in `P10.4`'s `author_history`; ZERO single-signer waivers, ZERO self-review), verified by the trusted supervisor pre-merge verifier outside the candidate tree, integrated across every repo via symbolic-branch checked `git merge --ff-only` (ZERO detached HEAD, ZERO `git commit --amend`) with clean `git status --porcelain` across `flexcrm` and all 19 external repos, followed by `Phase 10` Phase GREEN Audit (`effort=xhigh`).

Only when ALL 4 termination criteria hold with verified evidence, output final summary + `<!-- GOAL_COMPLETE -->`.
```
