> [!IMPORTANT]
> **STATUS: DEFERRED PENDING CORE REFACTOR** (2026-12-01)
> Phases `00..09` are complete in `main` (`3441c5d`) under the 6-cell architecture (`central`, `crm`, `files`, `messenger`, `feed`, `ai`).
> Heavy E2E qualification, benchmarks, OCI/SBOM attestation, and contract freeze (`P10.1..P10.4`) are intentionally deferred until after the upcoming core architecture rework (`audit/ench/research`).

# Phase 10 — End-to-End Qualification, Fault-Injection, OCI SBOM/SLSA v1 & Mandatory Double-Review Release Gate

> **Status:** `FINALIZED — Ready for Swarm Execution` (`P10.1..P10.4`, 4 mechanical release-qualification task cards).  
> **Dual-Profile Support (`FLEXCRM_PROFILE` Required — ZERO Silent Default, `L4-21`):** Every gate, receipt, and Phase 10 completion key MUST explicitly receive **`FLEXCRM_PROFILE=m1-mvp`** (`P10.1 <- [P7.7]`, closing Milestone M1 Core Backend MVP `P0.1..P7.7`) OR **`FLEXCRM_PROFILE=full`** (`P10.1 <- [P7.7, P8.6, P9.7]`, closing the full 11-phase Backend Release Gate before Frontend starts). Unset/unknown `FLEXCRM_PROFILE` fails fast (`exit 2`), and an `m1-mvp` receipt can NEVER satisfy a `full` release gate. **Both profiles enforce `skipped == 0`, `zero_test_scenarios == 0`, `missing_scenarios == 0`, and 3-State Mandatory Double Review with ZERO single-signer waivers.**

---

## 1. Phase Metadata

| Parameter | Value |
|---|---|
| **Phase ID** | `Phase 10` (`phase-10-e2e-qualification-and-release-gate`) |
| **Objective** | Qualify the complete FlexCRM backend platform end-to-end under explicit `FLEXCRM_PROFILE` (`m1-mvp | full`): cold clean pin install (`mktemp -d`) + 4-preset `provision-sim` matrix (incl. `cross_account_accountant`) + Н1–Н4 + `suite --batch` receipt verification (`P10.1`), deterministic PG lock-barrier fault-injection suite (`F01..F09, F11a, F12, F14..F16` for `m1-mvp`; `F01..F10, F11a, F11b, F12..F18` for `full`) + profile-explicit `FLEX-2` / `S00..S18` / `S21` / `К1..К5` invariants + Billium 152-table 8-group RLS (`full`) + `< +5%` p95 RLS overhead (`P10.2`), cold/warm benchmarks + canonical root 21-container `32 GiB` hardened `compose.prod.yaml` + BuildKit OCI SPDX SBOM & SLSA v1 Provenance (NO `--load`) + `release-admit` + frozen `contracts/api/v1/` Frontend baseline (`P10.3`), and the unified 6-block child-process `flexcrm-acceptance.sh` harness verified via **3-State Supervisor-Owned Mandatory Double Review** on an immutable `CANDIDATE_SHA` (`P10.4`). |
| **Concrete Input Dependencies** | `FLEXCRM_PROFILE=full`: `P7.7, P8.6, P9.7` · `FLEXCRM_PROFILE=m1-mvp`: `P7.7` |
| **Parallelism** | `parallel = 1` strictly sequential: `P10.1 -> P10.2 -> P10.3 -> P10.4` |
| **Affected Scope** | Entire `flexcrm` monorepo (`apps/*`, `modules/*`, `packages/*`, `contracts/api/v1/`, `compose.prod.yaml`, `docker/`, `tools/`, `storage/hybrid/flexcrm/P10/`) + read-only 40-hex SHA & `dirty: false` audit across all **20** tracked repos (`flexcrm` + 18 pre-existing external repos + `controllm` created in `P0.7`) |
| **Canonical Specs & ADRs** | [Safety-01 Core/Tenancy/FM-01..28](../../specs/safety/01-core-and-tenancy-invariants.md) · [Safety-02 #1–#50/DS-01..15](../../specs/safety/02-domain-security-and-ai-invariants.md) · [Safety-04 Harness/Docker/SBOM](../../specs/safety/04-anti-decay-ci-and-laravel-runtime.md) · [Flow-01 Provisioning](../../specs/flows/01-provisioning-and-tenancy-scenarios.md) · [Flow-05 E2E-13..16](../../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md) · [05-MASTER-ROADMAP](../../05-MASTER-ROADMAP-AND-EXECUTION.md) |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=xhigh` *(fresh-context end-of-phase auditor of `P10.1..P10.4` task receipts & phase consistency; distinct from `P10.4` Release Double Review below)* |
| **`P10.4` Release Double Review** | `agy (:ro git archive) · gemini-4-neon-xhigh + codex -s read-only · gpt-6.2-astra · effort=xhigh` *(strictly author-excluded; dynamic escalated non-author 3rd/owner signer if Astra is in `author_history`, ZERO single-signer waivers)* |

---

## 2. Release-Blocker Invariants (ZERO Waivers)

1. **3-State Mandatory Double Review & Dynamic Escalated Signer Policy (`P10.4`, `B01`, `B02`, `M02`, `L4-02`, `L4-04`, `L4-20`, `FM-17..19`):**
   - **State 1 (6-Block Evidence Freeze — `P10.4` §5):** Supervisor executes `flexcrm-acceptance.sh --profile="${FLEXCRM_PROFILE}"` directly on immutable `CANDIDATE_SHA` into an exclusive `mktemp -d` directory (`${FROZEN_EVIDENCE_DIR}`), freezing `summary.json`, `block-1..6.{out,err,exit,sha256}`, and `evidence-digest.sha256`, and validates them immediately via `"${FLEXCRM_SUPERVISOR_TOOLS}/verify-release-gate.sh" --mode=freeze` (verifying exact 20 repo identities incl. `flexcrm`, per-repo baseline parity, `controllm.base_sha == null` creation lineage, unique blocks `[1,2,3,4,5,6]` + child digests, strict numeric types) WITHOUT requiring review receipts (eliminating release deadlock!).
   - **State 2 (Authenticated Independent Double Review on Frozen Evidence):** Supervisor dispatches BOTH eligible signers resolved dynamically from recorded `author_history` against the frozen `:ro` bundle (`git archive "$CANDIDATE_SHA"`, `0 .git`, `pre_tree_sha256 === post_tree_sha256`) + exact `${FROZEN_EVIDENCE_DIR}` and captures authenticated receipts directly into `${FLEXCRM_SUPERVISOR_STATE_DIR}` inaccessible to the executor:
     - **Standard (`codex · gpt-6.2-sol · effort=xhigh` author):** `--signer-1` = **`agy (:ro git archive) · gemini-4-neon-xhigh`** (`bwrap --ro-bind` / Docker `--read-only`) + `--signer-2` = **`codex -s read-only · gpt-6.2-astra · effort=xhigh`** (`codex -a never exec -s read-only`).
     - **Escalated (`gpt-6.2-astra` or `gemini-4-hydrogen-xhigh` in `author_history`):** Any author model is **strictly REJECTED** as a signer — e.g., if `gpt-6.2-astra` authored `P10.4`, `--signer-1` = **`agy (:ro git archive) · gemini-4-neon-xhigh`** + `--signer-2` = **explicitly authorized independent 3rd non-author / product-owner signer** (zero self-review, zero single-signer waivers!).
     - Adversarial Verifier dispositions on `NEEDS_FIXES` route **back to the reviewer** for a final `APPROVED` verdict (never straight to merge!).
   - **State 3 (Supervisor-Owned Pre-Merge Strict Validator `--mode=release` & `--ff-only` — NEVER Rerun Acceptance in a Fresh Directory!):** Supervisor runs `"${FLEXCRM_SUPERVISOR_TOOLS}/verify-release-gate.sh" --mode=release` against the **EXACT SAME frozen `${FROZEN_EVIDENCE_DIR}`** from State 1 + both `APPROVED` receipts from `${FLEXCRM_SUPERVISOR_STATE_DIR}`, re-verifying exact `(candidate_sha, base_sha, FLEXCRM_PROFILE)` parity, exact **20** tracked repos (`controllm.base_sha == null` + creation lineage, all `dirty == false`), unique block IDs strictly `[1,2,3,4,5,6]` cross-checked against `block-<n>.exit` and child evidence digests, numeric non-null metrics, and both supervisor-captured `APPROVED` receipts before permitting `git merge --ff-only "$CANDIDATE_SHA"` (zero `git commit --amend`!).
2. **Zero Failure-Masking in 6-Block `flexcrm-acceptance.sh` (`FM-20`, `S00`):**
   - Startup self-audit (`exit 98`) bans **`set +e`** and **`php -r.*assert(`** (`zend.assertions = -1`).
   - Every block runs as an isolated child process: `rc=0; bash -euo pipefail "$SCRIPT_SELF" --run-block "$n" --profile="${FLEXCRM_PROFILE}" ... >"$OUT_DIR/block-$n.out" 2>"$OUT_DIR/block-$n.err" || rc=$?; printf '%s\n' "$rc" >"$OUT_DIR/block-$n.exit"`.
   - Exact `batch.json` parsed from `tools/bin/suite --batch` stdout (never `find -mmin`/`-newer`) + cryptographic SHA-256 `receipt.json` JUnit verification; dynamic `summary.json` enforces `skipped == 0`, `zero_test_scenarios == 0`, `missing_scenarios == 0`, `receipt_failures == 0`, `receipts_verified == expected_receipts_count`, `dirty: false` across all 20 repos.
3. **3 Mandatory Astra Cross-Cutting Proofs (Profile-Complete, Zero Skips `L4-13`):**
   - **Proof #1 (Block 2):** Cold clean pin install into fresh `mktemp -d` (`pre_install_absent: true`) + PG 19 clean install with in-process PDO receipts from exact `$admin` connection + `db catalog --out=...` / `db verify --catalog=...` (`V1..V8`) + `2x` `db grants` + `db matrix` 4×4 + all 4 `provision-sim` presets (incl. `cross_account_accountant`).
   - **Proof #2 (Block 4):** Live financial crash-recovery replay drill — `F11a` (`ControLLM`/`Tariffler` live crash drill in BOTH `m1-mvp` & `full`) + `F11b` (`Billium`/`Commerz` replay + `E2E-14` Pre-PSP Refund Freeze in `full`) + 20-conn D6 deadlock chaos.
   - **Proof #3 (Block 5):** Live encrypted DMS file lifecycle (`store -> ClamAV -> decrypt stream -> 402-FZ Legal Hold 423 -> PurgeDriveStepAction pre-lookup SELECT set_config(...) -> purge`) under non-owner `office_files_runtime`.
4. **Supply Chain & Frontend Freeze (`S16`, `FM-21`, `L4-30`):** Canonical root **`compose.prod.yaml`** (21 containers = `32 GiB`), BuildKit OCI SPDX SBOM + SLSA v1 Provenance (`--sbom=true --provenance=mode=max,version=v1 --output type=oci`, **HARD BAN on `docker --load`**), auto-derived `binding_mode === 'live'` + `receipt_binding` in `release-admit`, and frozen `contracts/api/v1/{openapi.json,mcp-catalog.generated.json}` with `oasdiff breaking == 0`.

---

## 3. Task Breakdown & Concrete DAG (`P10.1 .. P10.4`)

```mermaid
flowchart LR
    P101["P10.1: Provisioning Matrix (4 Presets), Clean Pin Install & PG19 V1..V8"] --> P102["P10.2: Fault Suite (M1 vs Full), RLS & Invariants Audit"]
    P101 --> P103["P10.3: Benchmarks, Root compose.prod.yaml, OCI SBOM/SLSA & Freeze"]
    P102 --> P103
    P103 --> P104["P10.4: 6-Block Acceptance Harness & 3-State Double Review"]
```

| Task ID | Mechanical Task Card | Concrete Deps | Executor | Independent Reviewer (`executor != reviewer`) | Primary Deliverables |
|---|---|---|---|---|---|
| **`P10.1`** | [P10.1-provisioning-scenario-matrix-and-clean-install-gate.md](./P10.1-provisioning-scenario-matrix-and-clean-install-gate.md) | `P7.7, P8.6, P9.7` *(M1: `P7.7`)* | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-xhigh` | `flexcrm-scenario-manifest.json`, `verify-flexcrm-matrix.php`, `suite --batch` + `receipt.json` verification, all 4 `provision-sim` presets (incl. `cross_account_accountant`) + Н1–Н4, cold `mktemp -d` clean install, `V1..V8` & `db matrix` |
| **`P10.2`** | [P10.2-fault-injection-concurrency-rls-and-50-invariants-suite.md](./P10.2-fault-injection-concurrency-rls-and-50-invariants-suite.md) | `P10.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` | Deterministic PG lock-barrier suite (`F11a` M1 + `F11b` Full; 0 skips vs independently loaded profile manifest), profile-explicit `FLEX-2` / `S00..S18` / `S21` / `К1..К3`, **`К4-M1` (`m1-mvp`) vs `К4-M1 + К4-FULL` (`full`)**, `К5` + Billium 152-table 8-group RLS (`full`) + numeric `< +5%` p95 RLS overhead |
| **`P10.3`** | [P10.3-benchmarks-hardened-compose-oci-sbom-and-contract-freeze.md](./P10.3-benchmarks-hardened-compose-oci-sbom-and-contract-freeze.md) | `P10.1, P10.2` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-xhigh` | `core-benchmark` (numeric `jq` guards), canonical root 21-container `32 GiB` `compose.prod.yaml` & `prod-doctor` inode check, BuildKit OCI SPDX SBOM + SLSA v1 (NO `--load`), `release-admit`, frozen `contracts/api/v1/` + `extract-contracts-baseline` `oasdiff` |
| **`P10.4`** | [P10.4-unified-6block-acceptance-harness-and-double-review-gate.md](./P10.4-unified-6block-acceptance-harness-and-double-review-gate.md) | `P10.3` | `codex · gpt-6.2-sol · effort=xhigh` | `Double Review: agy (:ro git archive) · gemini-4-neon-xhigh + codex -s read-only · gpt-6.2-astra · effort=xhigh` | 6-block child-process `flexcrm-acceptance.sh` (0 `set +e`, 0 `php -r 'assert'`), 3 Astra Proofs, dual-mode supervisor validator (`--mode=freeze` in State 1 / `--mode=release` on exact frozen evidence in State 3), dynamic signer policy & `--ff-only` |

---

## 4. Executable Phase Exit Gate (State 3 Release Verification on Frozen State 1 Evidence — NEVER Rerun Acceptance!)

```bash
set -euo pipefail
: "${FLEXCRM_PROFILE:?FLEXCRM_PROFILE must be set explicitly to m1-mvp or full (zero silent default)}"
case "${FLEXCRM_PROFILE}" in
  m1-mvp|full) ;;
  *) echo "FAIL: invalid FLEXCRM_PROFILE='${FLEXCRM_PROFILE}' (expected m1-mvp|full)" >&2; exit 2 ;;
esac
: "${FLEXCRM_BASE_SHA:?FLEXCRM_BASE_SHA must be set from storage/hybrid/flexcrm/preflight-baseline.json}"
: "${CANDIDATE_SHA:?CANDIDATE_SHA must be set to the immutable 40-hex candidate commit}"
: "${FLEXCRM_SUPERVISOR_TOOLS:?FLEXCRM_SUPERVISOR_TOOLS must point to supervisor-owned validator outside candidate tree}"
: "${FROZEN_EVIDENCE_DIR:?FROZEN_EVIDENCE_DIR must point to the exact State 1 frozen evidence directory audited in State 2 (NEVER rerun acceptance in a fresh directory!)}"
: "${FLEXCRM_SUPERVISOR_STATE_DIR:?FLEXCRM_SUPERVISOR_STATE_DIR must point to supervisor-owned receipt storage inaccessible to executor}"

# Verify the exact State 1 frozen evidence directory exists and is non-empty (NEVER re-executes flexcrm-acceptance.sh!)
test -d "${FROZEN_EVIDENCE_DIR}"
test -s "${FROZEN_EVIDENCE_DIR}/summary.json"
test -s "${FROZEN_EVIDENCE_DIR}/evidence-digest.sha256"

# State 3: Supervisor-owned strict validator (--mode=release) outside candidate tree verifying THAT EXACT SAME
#          frozen evidence directory + BOTH supervisor-captured APPROVED receipts from ${FLEXCRM_SUPERVISOR_STATE_DIR}
#          (exact 20 repos incl. flexcrm, per-repo baseline parity, controllm.base_sha == null creation lineage,
#          unique block IDs [1,2,3,4,5,6] + child exit/digest cross-check, strict numeric types, dynamic signer pair)
bash "${FLEXCRM_SUPERVISOR_TOOLS}/verify-release-gate.sh" \
  --mode=release \
  --profile="${FLEXCRM_PROFILE}" \
  --base-sha="${FLEXCRM_BASE_SHA}" \
  --candidate-sha="${CANDIDATE_SHA}" \
  --baseline-file="storage/hybrid/flexcrm/preflight-baseline.json" \
  --evidence-dir="${FROZEN_EVIDENCE_DIR}" \
  --author-history="${FLEXCRM_SUPERVISOR_STATE_DIR}/p104-author-history.json" \
  --signer-1-receipt="${FLEXCRM_SUPERVISOR_STATE_DIR}/signer-1.json" \
  --signer-2-receipt="${FLEXCRM_SUPERVISOR_STATE_DIR}/signer-2.json"
```

### Definition of Done (Phase 10 — Backend Release Gate)
- **State 1 (`P10.4` `--mode=freeze`):** All 6 child blocks (`unique IDs === [1,2,3,4,5,6]`) exit `0` on immutable `CANDIDATE_SHA` under explicit `FLEXCRM_PROFILE` (`m1-mvp | full`) into frozen `${FROZEN_EVIDENCE_DIR}`, verified via `verify-release-gate.sh --mode=freeze` with dynamic `summary.json` proving `skipped == 0`, `dirty: false` across all **20** tracked repos incl. `flexcrm` (`controllm.base_sha == null` + verified `P0.7` creation lineage), exact receipt count parity, numeric non-null metrics, and `binding_mode == "live"`.
- **Phase 10 GREEN Audit (`codex -s read-only · gpt-6.2-astra · effort=xhigh`):** Fresh-context end-of-phase auditor verifies `P10.1..P10.4` task receipts, profile manifests, and phase-level consistency (distinct from `P10.4` Release Double Review).
- **State 2 & State 3 (`P10.4` Release Double Review & `--mode=release`):** Both dynamically resolved independent non-author signers (`agy (:ro git archive) · gemini-4-neon-xhigh` + `codex -s read-only · gpt-6.2-astra · effort=xhigh`, or `gemini-4-neon-xhigh` + authorized independent 3rd non-author / owner signer rejecting any escalated author in `author_history`; ZERO single-signer waivers) return authenticated `APPROVED` receipts captured in `${FLEXCRM_SUPERVISOR_STATE_DIR}` on the **EXACT SAME frozen `${FROZEN_EVIDENCE_DIR}`** (`FLEXCRM_PROFILE`, `CANDIDATE_SHA`, `evidence_digest`), verified by `${FLEXCRM_SUPERVISOR_TOOLS}/verify-release-gate.sh --mode=release` (without rerunning acceptance!) before `git merge --ff-only "$CANDIDATE_SHA"` (unlocking Frontend / `apps/web-bff` kickoff on frozen `contracts/api/v1/`).
