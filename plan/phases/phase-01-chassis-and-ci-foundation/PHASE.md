# Phase 01: Hardened Monorepo Chassis & Anti-Decay CI

## 1. Phase Metadata

| Field | Value |
|---|---|
| **Phase ID** | `Phase 01` (`P1`) |
| **Objective** | Bootstrap the zero-legacy 5-macro-cell FlexCRM monorepo (`control-plane`, `crm-core`, `office-files`, `comms-social`, `ai-gateway`), product-neutral chassis `packages/{kernel,wire,outbox,runtime,testing}` implementing `S00..S18` + `S21`, the hardened 19-container (`29.25 GiB`) Docker Hybrid + SeaweedFS stack with OCI SPDX SBOM / SLSA v1, and the blocking 12-step Anti-Decay CI (`tools/bin/gate`, `W1..W12`, `V1..V8`, 0-baseline Deptrac, ShipMonk, Larastan, `oasdiff`, 9 PHPStan 2.3 AST-Facts Collectors, L0–L3 `ctx`, 3-layer `TestResourceGuard`). |
| **Dependencies** | [`Phase 00` (`P0.8`)](../phase-00-runtime-and-upstream-prs/P0.8-corex-proxyma-lockset-s21-dry-run.md) (frozen 19-repo 40-hex SHAs in `architecture/manifests/private-packages.json`, green PHP 8.6 / Laravel `^13.44` / `S21` dry-run). |
| **Touched Paths** | `flexcrm` monorepo: `apps/{control-plane,crm-core,office-files,comms-social,ai-gateway}`, `packages/{kernel,wire,outbox,runtime,testing}`, `contracts/_shared/`, `architecture/{manifests,schemas,generated}/`, `docker/`, `tools/`, `compose*.yaml`, `Makefile`, `AGENTS.md`. |
| **Parallelism Policy** | Strictly **`parallel = 1`** inside `flexcrm` monorepo (sequential concrete DAG `P1.1 -> ... -> P1.7`). |
| **Governance** | Strict cross-provider `executor != reviewer` (`Hydrogen -> Astra-RO`, `Sol -> Neon :ro archive`), `swissknifeman context-scout` (`gpt-6.1-terra`, fallback `hydrogen-low`), `MAX_REVIEW_ROUNDS = 1` + `retrospective-tune`, immutable `CANDIDATE_SHA`, symbolic-branch `--ff-only` merges, zero `set +e` / zero bare `! grep` / zero `php -r 'assert'`. Fresh-context **`Phase GREEN Auditor`** MUST be author-excluded (`agy (:ro git archive) · gemini-4-neon-high` or `codex -s read-only · gpt-6.2-astra · effort=high`, ordinary phase `effort=high` excluding executors `Hydrogen` and `Sol` per `L4-19` / `N04`). |
| **Status** | `EXECUTION READY — All 7 mechanical task cards P1.1..P1.7 locked` |
| **Phase GREEN Auditor** | `agy (:ro git archive) · gemini-4-neon-high` or `codex -s read-only · gpt-6.2-astra · effort=high` *(ordinary phase `effort=high`, strictly author-excluded from executors `Hydrogen` & `Sol` per `L4-19` / `N04`)* |

---

## 2. Canonical References & Non-Negotiable Phase Invariants

### Primary References
- [`decisions/01-chassis-packages-corex.md`](../../decisions/01-chassis-packages-corex.md) (`ADR-001..ADR-010`)
- [`specs/safety/01-core-and-tenancy-invariants.md`](../../specs/safety/01-core-and-tenancy-invariants.md) (`I-1..I-10`, `S00..S18`, `S21`, `FM-01..FM-28`)
- [`specs/safety/04-anti-decay-ci-and-laravel-runtime.md`](../../specs/safety/04-anti-decay-ci-and-laravel-runtime.md) (Laravel `>=13.44`, 3-layer `TestResourceGuard`, 12-step `gate`, 9 Collectors, 19-container Compose)
- [`specs/ddl/00-conventions-and-rls-templates.md`](../../specs/ddl/00-conventions-and-rls-templates.md) (1-RTT 6-GUC `TenantSqlTransaction` CTE, 4-factor `down()` guard, `V1..V8`)

### Non-Negotiable Invariants
1. **5 Macro-Cells, Zero Root Laravel (`W1`, `W2`):** Each `apps/<cell>/` is a standalone Laravel `^13.44` / PHP `^8.6` composition root (`service.json`, `composer.json/.lock`, `bootstrap/app.php` calling `Service::configure()`, `dont-discover: ["*"]`, `withEvents(discover: false)`, `cache.serializable_classes = false`). Zero root `artisan`, zero `app/Modules/**`, zero `axiomasoft/corex*` dependencies, zero sibling-cell classes in `vendor/`.
2. **Product-Neutral Chassis (`I-8`, `S17`, `W3`):** **0** domain logic or product/vertical literals (`flexcrm`, `edufy`, `school_id`, `construction`, `smeta`) in `packages/*`; tenancy parameterized via `ScopeDescriptor`; verified by `ChassisProductLiteralTest`.
3. **0-Baseline Clean Architecture & TX Guards (`ADR-007`, `W6`, `W8`, `W12`):** Vertical Deptrac `Contracts -> []`, horizontal acyclic DAG (`modules-crm-core.yaml`, Kahn verified), `<Module>ServiceProvider <= 80 LOC`, `LocalPortTransactionGuard` (`#[InTransactionPort]` allowlist with **0 exceptions** for `modules/verticals/*`), and 9 built-in `packman-modules` PHPStan rules.
4. **Target Wire & Multi-DB Outbox (`ADR-003`, `ADR-004`, `S01..S06`, `S09`):** HMAC-SHA256 `FlexCrm-Context`, streaming RFC 8785 JCS (`varchar(96)` rejecting duplicate keys), `MyDatabaseId`-isolated `pg_try_advisory_xact_lock` -> `409 command_in_progress`, `#[\NoDiscard]` `WireClient::call()` + `refuseInsideTransaction()`, 4-phase pre-TX `AzGuard` + `access.acc_epoch_fence` (0 2nd PG connection), Dual-Contour Outbox + sharded Redis 7 `ZADD NX`/`ZMPOP` dirty-set + `300s` sweep + `exit(75)` poison isolation + `FencedConsumer` (`out_of_order_deferrals`, Equal Jitter) + `IntentWorker` (`submitting -> uncertain`) + NATS seam.
5. **PG 19 28-Role Model, `S21` & 3-Layer `TestResourceGuard` (`ADR-005`, `ADR-006`, `S07`, `S08`, `S21`):** 28 fixed cluster roles (5 cell prefixes × `owner/migrator/maintenance/runtime/worker` + 3 narrow `BYPASSRLS` utility roles), `TenantSqlTransaction` (`SET TRANSACTION ISOLATION LEVEL` BEFORE 1-RTT 6-GUC CTE), `S21` (`auto_load_migrations = false` in `register()` + `booting()`), and 3-layer `TestResourceGuard` (solving `COMMENT ON DATABASE` non-inheritance on `CREATE DATABASE ... TEMPLATE`, 4-factor exit-`99` barrier).
6. **Hardened 19-Container (`29.25 GiB`) Compose & OCI Supply Chain (`ADR-008`, `S10`, `S12`, `S16`):** SeaweedFS (Apache-2.0 S3 + `If-None-Match: "*"` probe; MinIO & Garage banned), Redis 7 (`AOF everysec`, `noeviction`), PG 19 (`/var/lib/postgresql`), Node `>=26.13.1` + `libatomic1`, ClamAV `>=1.5.5` (`3584M`), Laravel Reverb (`:8081`), `read_only: true`, dir-mount `/run/secrets/<cell>:ro`, BuildKit OCI SPDX SBOM + SLSA v1 (ban `--load`).
7. **12-Step Anti-Decay CI, 9 PHPStan 2.3 Collectors & L0–L3 `ctx` (`ADR-009`, `S13..S15`):** `W1..W12`, `V1..V8`, `S21`, `oasdiff breaking`, ShipMonk `1.8.4`, Larastan `noImplicitQueryBuilderCall`, 9 AST-Facts Collectors (`<15 ms` git-tree freshness), fail-closed `impact`, `AGENTS.md <= 2 KB`, `ctx locate`/`ctx slice --compact`.

---

## 3. Concrete Task DAG (`P1.1 .. P1.7`)

```mermaid
flowchart LR
    P11["P1.1: Monorepo 5 Cells\nManifests + Shared Contracts"] --> P12["P1.2: packages/kernel\n6-GUC Tx + FSM + Guards"]
    P12 --> P13["P1.3: packages/wire\nJCS + try_lock 409 + Pre-TX AzGuard"]
    P12 --> P14["P1.4: packages/outbox\nDual-Contour + Redis DirtySet"]
    P13 --> P14
    P14 --> P15["P1.5: packages/runtime & testing\nS21 + 3-Layer TestResourceGuard"]
    P15 --> P16["P1.6: Hardened Docker 19-Container\nSeaweedFS + OCI SBOM/SLSA"]
    P16 --> P17["P1.7: 12-Step CI Gate\n9 Collectors + L0-L3 ctx"]
```

| ID | Mechanical Task Card | Scope | Concrete Deps | Executor | Independent Reviewer (`executor != reviewer`) |
|---|---|---|---|---|---|
| `P1.1` | [`P1.1-monorepo-5-cells-manifests-shared-contracts.md`](./P1.1-monorepo-5-cells-manifests-shared-contracts.md) | `apps/*`, `architecture/`, `contracts/_shared/`, `tools/bin/fetch-private` | `P0.8` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P1.2` | [`P1.2-chassis-packages-kernel.md`](./P1.2-chassis-packages-kernel.md) | `packages/kernel` | `P1.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P1.3` | [`P1.3-chassis-packages-wire-jcs-idempotency.md`](./P1.3-chassis-packages-wire-jcs-idempotency.md) | `packages/wire` | `P1.2` | `codex · gpt-6.2-sol · effort=xhigh` | `agy (:ro git archive) · gemini-4-neon-high` |
| `P1.4` | [`P1.4-chassis-packages-outbox-multidb-dirty-set.md`](./P1.4-chassis-packages-outbox-multidb-dirty-set.md) | `packages/outbox` | `P1.2, P1.3` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P1.5` | [`P1.5-chassis-packages-runtime-and-testing-guard.md`](./P1.5-chassis-packages-runtime-and-testing-guard.md) | `packages/runtime`, `packages/testing`, `tools/bin/test-reaper` | `P1.4` | `codex · gpt-6.2-sol · effort=xhigh` | `agy (:ro git archive) · gemini-4-neon-high` |
| `P1.6` | [`P1.6-hardened-docker-hybrid-and-seaweedfs-compose.md`](./P1.6-hardened-docker-hybrid-and-seaweedfs-compose.md) | `docker/`, `compose*.yaml`, `Makefile`, `tools/bin/{compose-prod,verify-oci-attestations.sh}` | `P1.5` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P1.7` | [`P1.7-anti-decay-ci-gate-9-collectors-and-l0-l3-ctx.md`](./P1.7-anti-decay-ci-gate-9-collectors-and-l0-l3-ctx.md) | `tools/`, `AGENTS.md`, `apps/*/tests/{Boot,Component}/` | `P1.6` | `codex · gpt-6.2-sol · effort=xhigh` | `agy (:ro git archive) · gemini-4-neon-xhigh` |

---

## 4. Executable Phase 01 Exit Gate

```bash
#!/usr/bin/env bash
set -euo pipefail

export APP_ENV=testing
export FLEXCRM_TEST_ALLOWED_DB_HOSTS="${FLEXCRM_TEST_ALLOWED_DB_HOSTS:-127.0.0.1,localhost}"
export FLEXCRM_TEST_RUN_ID="$(php -r 'echo bin2hex(random_bytes(4));')"

# 1. Run full 12-step Anti-Decay CI gate (W1..W12, S21, Deptrac 0-baseline, ShipMonk, Larastan, 9 Collectors, V1..V8)
tools/bin/gate --mode=full --receipt-out=/tmp/p1-gate-receipt.json
jq -e '
  .passed == true
  and .s21_vendor_migration_paths == 0
  and .deptrac_violations == 0
  and .phpstan_collectors == 9
  and .phpstan_errors == 0
  and .receipt_failures == 0
  and .receipts_verified > 0
  and .skipped_tests == 0
' /tmp/p1-gate-receipt.json >/dev/null

# 2. Verify L0 AGENTS.md <= 2048 bytes, L1/L2 ctx speed/budget, and docs-check
test "$(wc -c < AGENTS.md)" -le 2048
tools/bin/ctx locate "WireClient" | jq -e '.matches | length > 0' >/dev/null
tools/bin/ctx slice "kernel" --compact > /tmp/p1-ctx-slice.txt
test "$(wc -c < /tmp/p1-ctx-slice.txt)" -le 12288
tools/bin/docs-check

# 3. Verify all 5 cells BootTest + ComponentTest under real NOSUPERUSER NOBYPASSRLS *_runtime roles & validate EVERY child receipt + JUnit XML (L4-27 / M06!)
BATCH_OUT="$(tools/bin/suite --all-cells --boot --component --batch)"
BATCH_JSON="$(printf '%s\n' "$BATCH_OUT" | sed -n 's/^suite batch: passed; //p' | tail -n 1)"
test -f "$BATCH_JSON"
php -r '
  $batchFile = realpath($argv[1]);
  if ($batchFile === false) { fwrite(STDERR, "Unresolvable batch.json\n"); exit(1); }
  $runDir = dirname($batchFile);
  $batch = json_decode((string) file_get_contents($batchFile), true, 512, JSON_THROW_ON_ERROR);
  if (!is_array($batch)) { fwrite(STDERR, "Invalid batch JSON\n"); exit(1); }
  $batchId = $batch["batch_id"] ?? null;
  $runId = $batch["run_id"] ?? null;
  if (!is_string($batchId) || trim($batchId) === "" || !is_string($runId) || trim($runId) === "") {
      fwrite(STDERR, "batch_id and run_id must be non-empty strings\n"); exit(1);
  }
  if (!isset($batch["receipts"]) || !is_array($batch["receipts"])) {
      fwrite(STDERR, "Missing receipts array\n"); exit(1);
  }
  $expectedCells = ["ai-gateway", "comms-social", "control-plane", "crm-core", "office-files"];
  $expectedSuites = ["boot", "component"];
  $expectedTuples = [];
  foreach ($expectedCells as $c) {
      foreach ($expectedSuites as $s) {
          $expectedTuples[] = "{$c}:{$s}";
      }
  }
  sort($expectedTuples);
  $seen = [];
  $seenJunitPaths = [];
  $runPrefix = rtrim($runDir, "/") . "/";
  libxml_use_internal_errors(true);
  foreach ($batch["receipts"] as $entry) {
      if (!is_array($entry) || !is_string($entry["receipt_path"] ?? null)) {
          fwrite(STDERR, "Malformed receipt entry\n"); exit(1);
      }
      $rPath = realpath($entry["receipt_path"]);
      if ($rPath === false || !is_file($rPath) || !str_starts_with($rPath, $runPrefix)) {
          fwrite(STDERR, "Child receipt missing or outside run dir: {$entry["receipt_path"]}\n"); exit(1);
      }
      $rec = json_decode((string) file_get_contents($rPath), true, 512, JSON_THROW_ON_ERROR);
      if (!is_array($rec)
          || ($rec["batch_id"] ?? null) !== $batchId
          || ($rec["run_id"] ?? null) !== $runId
          || ($rec["status"] ?? null) !== "retained"
          || !is_string($rec["cell"] ?? null) || !is_string($rec["suite"] ?? null)
          || !is_int($rec["child_exit"] ?? null) || $rec["child_exit"] !== 0
          || !is_int($rec["tests"] ?? null) || $rec["tests"] <= 0
          || !is_int($rec["failures"] ?? null) || $rec["failures"] !== 0
          || !is_int($rec["errors"] ?? null) || $rec["errors"] !== 0
          || !is_int($rec["skipped"] ?? null) || $rec["skipped"] !== 0
          || !is_string($rec["junit_path"] ?? null)
          || !is_string($rec["sha256"] ?? null) || !preg_match("/\A[0-9a-f]{64}\z/", $rec["sha256"])) {
          fwrite(STDERR, "Strict type/value violation in child receipt: {$rPath}\n"); exit(1);
      }
      $jPath = realpath($rec["junit_path"]);
      if ($jPath === false || !is_file($jPath) || !str_starts_with($jPath, $runPrefix) || isset($seenJunitPaths[$jPath])) {
          fwrite(STDERR, "JUnit artifact missing, duplicated, or outside run dir: {$rec["junit_path"]}\n"); exit(1);
      }
      $seenJunitPaths[$jPath] = true;
      if (hash_file("sha256", $jPath) !== $rec["sha256"]) {
          fwrite(STDERR, "JUnit SHA-256 mismatch: {$jPath}\n"); exit(1);
      }
      $xml = simplexml_load_file($jPath);
      if ($xml === false || !isset($xml->testsuite)) {
          fwrite(STDERR, "Invalid JUnit XML: {$jPath}\n"); exit(1);
      }
      $xmlTests = (int) $xml->testsuite["tests"];
      $xmlFail = (int) $xml->testsuite["failures"];
      $xmlErr = (int) $xml->testsuite["errors"];
      $xmlSkip = (int) $xml->testsuite["skipped"];
      if ($xmlTests <= 0 || $xmlFail !== 0 || $xmlErr !== 0 || $xmlSkip !== 0
          || $xmlTests !== $rec["tests"] || $xmlFail !== $rec["failures"] || $xmlErr !== $rec["errors"] || $xmlSkip !== $rec["skipped"]) {
          fwrite(STDERR, "JUnit XML count violation in {$jPath}: tests={$xmlTests} fail={$xmlFail} err={$xmlErr} skip={$xmlSkip}\n");
          exit(1);
      }
      $seen[] = $rec["cell"] . ":" . $rec["suite"];
  }
  sort($seen);
  if ($seen !== $expectedTuples) {
      fwrite(STDERR, "Receipt tuple mismatch: expected " . json_encode($expectedTuples) . ", got " . json_encode($seen) . "\n");
      exit(1);
  }
' "$BATCH_JSON"

# 4. Verify 3-target PG 19 V1..V8 with EXPLICIT db catalog --out=<file> -> db verify --catalog=<file>, single-target 2x db grants + db matrix (L4-25!)
for target in control template account; do
  CAT_FILE="/tmp/p1-catalog-${target}-${FLEXCRM_TEST_RUN_ID}.json"
  tools/bin/db catalog --target="$target" --out="$CAT_FILE"
  test -s "$CAT_FILE"
  tools/bin/db verify --target="$target" --catalog="$CAT_FILE" --json | jq -e '.passed == true and .violations == 0' >/dev/null
  tools/bin/db grants --target="$target" --out="/tmp/p1-grants1-${target}-${FLEXCRM_TEST_RUN_ID}.json"
  tools/bin/db grants --target="$target" --out="/tmp/p1-grants2-${target}-${FLEXCRM_TEST_RUN_ID}.json"
  diff -u "/tmp/p1-grants1-${target}-${FLEXCRM_TEST_RUN_ID}.json" "/tmp/p1-grants2-${target}-${FLEXCRM_TEST_RUN_ID}.json"
  tools/bin/db matrix --target="$target" --json | jq -e '.passed == true and .violations == 0' >/dev/null
done

# 5. Verify canonical root compose.prod.yaml & BuildKit OCI SPDX+SLSA v1
test ! -e docker/compose.prod.yaml
tools/bin/compose-prod --check
tools/bin/image build --cell=crm-core --output=oci --dest=/tmp/p1-crm-core.oci.tar
tools/bin/verify-oci-attestations.sh /tmp/p1-crm-core.oci.tar
```

### Phase 01 Definition of Done
- All 7 cards [`P1.1`](./P1.1-monorepo-5-cells-manifests-shared-contracts.md)..[`P1.7`](./P1.7-anti-decay-ci-gate-9-collectors-and-l0-l3-ctx.md) passed independent cross-provider `:ro` / `read-only` review (`gpt-6.2-astra` / `gemini-4-neon`, `executor != reviewer`) and merged `--ff-only`.
- `tools/bin/gate --mode=full` is 100% GREEN with 0 baseline debt, 0 skipped tests, 0 `flexcrm` literals in `packages/*`, verified OCI SBOM/SLSA v1, and verified 3-layer `TestResourceGuard` exit-`99` barrier. Unlocks [Phase 02 (`P2.1`)](../phase-02-control-plane-provisioning-tenancy/PHASE.md).
