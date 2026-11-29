# Phase 00: Runtime Alignment & Upstream Package PRs

## 1. Phase Metadata

| Field | Value |
|---|---|
| **Phase ID** | `Phase 00` (`P0`) |
| **Objective** | Align all 19 Axioma ecosystem repositories to the frozen target stack (`PHP ^8.6` in `apps/*`/`billium`/`controllm`, `>=8.4 <8.7` with PHP 8.4 syntax compatibility in shared packages; `Laravel ^13.44`; `PostgreSQL 19`; `Packman 0.1.2`; `brick/math ^1.0`; `Node.js >= 26.13.1 + libatomic1`), land every product-agnostic upstream SPI/PR under the **Zero-Workaround Upstream Mandate**, bootstrap standalone `controllm`, pass the 4-stage `RDY-02/05/08` + 5-cell `S21` lockset dry-run, and freeze 40-hex SHAs in `private-packages.json`. |
| **Dependencies** | `—` (Root phase. Pre-requisite: capture `${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}/preflight-baseline.json` under `.repositories.*` with clean `base_sha` for all 19 pre-existing repos, pinned `.phase00_receipt_pubkey_sha256`, and `.repositories.controllm = {"status": "created_in_P0.7", "base_sha": null, "created_sha": null}`). |
| **Touched Repositories** | 17 repos in `~/projects/packages/{packman,tenant,azguard,tariffler,vaulter,vaulter-collaboration,vaulter-sheets,vaulter-editor-pro,vaulter-ai,billium,commerz,chatom,sockit,knowkit,agenthub,corex,proxyma}` + `/home/vostrikov/projects/edufy/.private/agentools-platform` + new `~/projects/packages/controllm` (created in `P0.7`). **Zero product code in `flexcrm` except the frozen `P0.8` lockset, signed `release-receipt.json`, and locked receipt verifier (`tools/bin/verify-phase00-release-receipt`).** |
| **Parallelism Policy** | `P0.1..P0.6` execute in parallel across disjoint external repos; `P0.7` depends on `[P0.1]` (`P0.7a` M1 co-install + `controllm` under `--profile=m1-mvp`; `P0.7a + P0.7b` Stage 2 billing features under `--profile=full`); `P0.8` converges `[P0.1..P0.7]`. |
| **Governance** | Strict cross-provider `executor != reviewer` (`Hydrogen -> Astra-RO`, `Sol -> Neon :ro archive`), `swissknifeman context-scout` (`gpt-6.1-terra`, fallback `hydrogen-medium`), `MAX_REVIEW_ROUNDS = 1` + `retrospective-tune`, immutable `CANDIDATE_SHA`, symbolic-branch `--ff-only` merges, Supervisor Post-Convergence Tag Operation (`B15`), zero `set +e` / `php -r 'assert'`. |
| **Status** | `EXECUTION READY — Research #14 Absorbed (14/14) · Zero-Workaround Upstream Mandate Active` |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=high` or `agy (:ro git archive) · gemini-4-neon-high` *(ordinary phase `effort=high`, strictly author-excluded from executors `Hydrogen` & `Sol` per `N04`)* |

---

## 2. Canonical References & Non-Negotiable Phase Invariants

### Primary References
- [`specs/safety/03-upstream-packages-pr-blueprint.md`](../../specs/safety/03-upstream-packages-pr-blueprint.md) (19-repo live-verified PR blueprint, Zero-Workaround `Q1..Q4` mandate, 4-stage `RDY-02/05/08` pipeline & 15 rejected Report 13 hallucinations `D-01..D-15`)
- [`specs/safety/04-anti-decay-ci-and-laravel-runtime.md`](../../specs/safety/04-anti-decay-ci-and-laravel-runtime.md) (Laravel `>=13.44`, `S21`, runtime & CI laws)
- [`decisions/01-chassis-packages-corex.md`](../../decisions/01-chassis-packages-corex.md) (`ADR-001`, `ADR-002` Strategy C / Packman `0.1.2` / `CoreX` ban / `14/14` absorbed)
- [`artifacts/packages-ecosystem-audit.md`](../../artifacts/packages-ecosystem-audit.md) (Live disk SHA & code audit baseline)

### Non-Negotiable Invariants
1. **Zero-`flexcrm`-String Law (`I-8` / `W3`):** **0** occurrences of `flexcrm`, `FlexCrm`, `edufy`, `school_id`, `EducationApi`, `construction`, `smeta`, or `402-fz` in `~/projects/packages/*` or `.private/agentools-platform`. Enforced statically via Packman `ZeroLeakageGate` (`P0.6`) and every card's bash gate.
2. **Owner's Zero-Workaround Upstream Mandate (`Q1..Q4`):** Deliver clean, product-agnostic SPIs upstream instead of host-side crutches (`BindingVerifier::verify(BindingVerificationInput)` + registrar `FacetAccess` factory + runtime vs management verifier + existing `RecoveryAnchor`/`ArchiveStore` aliases in `tenant`; `DynamicRoleSource` (`ProvidesGrants` + `FiltersQueries`) in `azguard`; `DriveContext` `NodeDeletionGuard` with pre-lookup trusted tenant context + public `EnumeratingAzGuardPermissionDriver` + read-only break-glass + `ContentProtectionPolicy` + `WakeupTransport` in `vaulter*`; `CatalogMountResolver`/`EvidenceAclChecker` + parameterized `ext` pgvector schema in `knowkit`; extensible `ConfirmationChannel` in `agentools`; `ddl_mode: 'schema_set_managed'` + 18 gates + pre-TX `delete()`/`setDefault()` preserving composite `scope_key` in `packman`; `ChannelNamer`/`MessagePurge` in `chatom`; opt-in `rls_mode` + historical revision erasure in `sockit`). Use real per-package PSR-4 roots and `#[Spi(kind: SpiKind::Implement, since: '...')]` — NEVER `Axioma\*` or bare `#[Spi]`.
3. **Unified Runtime Floor & PHP 8.4 Syntax Discipline:** Shared Axioma packages (`>=8.4 <8.7`) MUST stay **PHP 8.4 syntax compatible** (no `#[\NoDiscard]`, `clone($this, [...])`, `\Time\Duration`, `SortDirection`, or readonly property defaults — permitted ONLY in `^8.6`-only `billium`, `controllm`, and the 5 `apps/*`). Shared packages declare `"laravel/framework"` / `"illuminate/*": "^12.0 || ^13.0"`, `"phpstan/phpstan": "^2.3"`, `"axiomasoft/packman*": "0.1.2"`, PG `19` CI, `Pdo\Pgsql::ATTR_DISABLE_PREPARES`, `PDO::ATTR_PERSISTENT => false`, `cache.serializable_classes = false`, and zero `"platform": {"php": "8.3.0"}`.
4. **4-Stage Release Pipeline (`RDY-02`, `RDY-05`, `RDY-08`, `B15`):**
   - **`RDY-08`:** Every repo in `P0.1..P0.8` executes its **declared test runner** (`vendor/bin/pest` for Pest repos; `vendor/bin/phpunit` for PHPUnit repos; `./bin/test-pg` for `sockit`; `pytest` for `python/knowkit-worker`; `cargo test` for `agenthub`) across BOTH unit and PostgreSQL lanes with `--fail-on-skipped --fail-on-incomplete --fail-on-deprecation --fail-on-risky`.
   - **`RDY-05` & Supervisor Post-Convergence Tag Operation (`B15`):** At `P0.8` convergence, re-run Packman's **18-gate** suite (using `P0.6`'s immutable Packman SHA) across all PHP producer packages (`artifact_kind == "composer"`), dispatch `agenthub` verification via `artifact_kind == "cargo_oci"`, qualify all 5 FlexCRM cells **plus representative FlexCMS & Edufy consumer fixtures** on candidate SHAs (`"conflict": {"axiomasoft/corex": "*"}`, `0` `dev-main`, `0` inline `type: package`, `0` `axiomasoft/corex*`), and execute the **Supervisor Post-Convergence Tag Operation** cutting stable tags (`tariffler v0.1.0`, etc.) on the reviewed integrated candidate SHAs **only after** cold Stage 3 qualification passes and **before** running the peeled-tag verifier.
   - **`RDY-02`:** `P0.8` emits Ed25519-signed `release-receipt.json` + frozen `architecture/manifests/private-packages.json` (`.repositories[]` schema) verified cryptographically by locked `tools/bin/verify-phase00-release-receipt` against supervisor-pinned `--expected-pubkey-sha256` and candidate-bound `--junit-dir` (including 1-byte tamper rejection).
5. **`S21` Migration Control & Upstream BC:** Upstream `packman/packages/schema/config/packman-schema.php` **KEEPS `'auto_load_migrations' => true` by default** (`D-06` BC protection). All 5 leaking upstream providers (`tariffler` × 3 at real paths without `/Laravel/` in `P0.1`, `vaulter-ai` × 2 at `packages/core/src/OfficeServiceProvider.php:138` & `packages/documents/src/DocumentsAiServiceProvider.php:91` in `P0.4`) guard `loadMigrationsFrom()` via `config('packman.schema.auto_load_migrations', true) === true`, enforced by Packman's 17th gate `MigrationLoadingGate` and runtime `S21` (`0` paths matching `vendor/{axiomasoft,knowkit,agentools}/*` or `.private/*` in `Migrator::paths()`).
6. **Research #14 Closure & 15 Rejected Report 13 Hallucinations (`D-01..D-15`):** Research #14 is **14/14 Absorbed**; executors MUST obey [`safety/03 §6`](../../specs/safety/03-upstream-packages-pr-blueprint.md) rejecting `Axioma\*`, bare `#[Spi]`, omitting `pg_temp` (CVE-2018-1058), 2nd-conn `AuthorityConnectionResolver` (PgBouncer deadlock), upstream default `auto_load_migrations = false`, fake on-disk `controllm`, stale `tariffler` WIP worktrees, wrong `billium` counts / omitted `LedgerPrivileges.php`, fake `proxyma` `btree_gist` audit, and phantom MCP `2026-03-26`.

---

## 3. Concrete Task DAG (`P0.1 .. P0.8`)

```mermaid
flowchart LR
    P01["P0.1: Tariffler\nPHP 8.6 + S21 Real Paths + D6 + PR-1..9"] --> P07["P0.7: Commerz + Billium\n+ ControLLM Bootstrap"]
    P01 --> P08["P0.8: CoreX RDY-04 + Proxyma\n+ 5-Cell RDY-02/05/08 Dry-Run"]
    P02["P0.2: Tenant PR-T0..T2C\nSearchPath + Drop + Pooling + SPIs"] --> P08
    P03["P0.3: AzGuard PR-A0..A4\nLength-Prefixed Salt + DynamicRoleSource"] --> P08
    P04["P0.4: Vaulter 5 Repos\nUUID + DriveContext 423 + WSTG + Wakeup"] --> P08
    P05["P0.5: AgenTools + KnowKit\n+ AgentHub L13/MCP 2026-07-28/HNSW"] --> P08
    P06["P0.6: Chatom + SocKit RLS\n+ Packman 17th/18th Gates"] --> P08
    P07 --> P08
```

| ID | Mechanical Task Card | Repositories (Total = 19) | Concrete Deps | Executor | Independent Reviewer (`executor != reviewer`) |
|---|---|---|---|---|---|
| `P0.1` | [`P0.1-tariffler-php86-s21-d6-pr1-pr9.md`](./P0.1-tariffler-php86-s21-d6-pr1-pr9.md) | `packages/tariffler` (1) | `—` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P0.2` | [`P0.2-tenant-search-path-drop-and-pooling-prs.md`](./P0.2-tenant-search-path-drop-and-pooling-prs.md) | `packages/tenant` (1) | `—` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P0.3` | [`P0.3-azguard-php86-cache-salt-and-spi-prs.md`](./P0.3-azguard-php86-cache-salt-and-spi-prs.md) | `packages/azguard` (1) | `—` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P0.4` | [`P0.4-vaulter-family-php86-uuid-legalhold-s21-prs.md`](./P0.4-vaulter-family-php86-uuid-legalhold-s21-prs.md) | `packages/vaulter{,-collaboration,-sheets,-editor-pro,-ai}` (5) | `—` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P0.5` | [`P0.5-ai-stack-l13-mcp-pgvector-agenthub-prs.md`](./P0.5-ai-stack-l13-mcp-pgvector-agenthub-prs.md) | `.private/agentools-platform`, `packages/{knowkit,agenthub}` (3) | `—` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P0.6` | [`P0.6-comms-social-packman-alignment-prs.md`](./P0.6-comms-social-packman-alignment-prs.md) | `packages/{chatom,sockit,packman}` (3) | `—` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` |
| `P0.7` | [`P0.7-monetization-commerz-billium-controllm-bootstrap.md`](./P0.7-monetization-commerz-billium-controllm-bootstrap.md) | `packages/{commerz,billium,controllm}` (3) | `P0.1` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` |
| `P0.8` | [`P0.8-corex-proxyma-lockset-s21-dry-run.md`](./P0.8-corex-proxyma-lockset-s21-dry-run.md) | `packages/{corex,proxyma}` (2) + 5-cell dry-run | `P0.1..P0.7` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` |

---

## 4. Executable Phase 00 Exit Gate

Zero `set +e`, zero bare `! grep`, zero `php -r 'assert'`, strict `.repositories.controllm` baseline verification, explicit 3-outcome neutrality scan restricted to the 19 declared repos, and real cryptographic Ed25519 + live-tree verification via `tools/bin/verify-phase00-release-receipt` (including 1-byte tamper test):

```bash
#!/usr/bin/env bash
set -euo pipefail

: "${FLEXCRM_PROFILE:?FLEXCRM_PROFILE must be set explicitly (m1-mvp|full)}"
case "$FLEXCRM_PROFILE" in m1-mvp|full) ;; *) echo "Invalid FLEXCRM_PROFILE: $FLEXCRM_PROFILE" >&2; exit 1 ;; esac

FLEXCRM_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." 2>/dev/null && pwd || pwd)"
SUPERVISOR_STATE_DIR="${FLEXCRM_SUPERVISOR_STATE_DIR:-/var/lib/flexcrm-supervisor}"
PKG_ROOT="${AXIOMA_PACKAGES_ROOT:-/home/vostrikov/projects/packages}"
AGENTOOLS_ROOT="${AGENTOOLS_PLATFORM_ROOT:-/home/vostrikov/projects/edufy/.private/agentools-platform}"
BASELINE_JSON="${BASELINE_JSON:-${SUPERVISOR_STATE_DIR}/preflight-baseline.json}"
JUNIT_DIR="${PHASE00_JUNIT_DIR:-${SUPERVISOR_STATE_DIR}/phase-00/junit}"
LOCK_MANIFEST="${LOCK_MANIFEST:-${FLEXCRM_ROOT}/architecture/manifests/private-packages.json}"
RELEASE_RECEIPT="${RELEASE_RECEIPT:-${FLEXCRM_ROOT}/storage/hybrid/flexcrm/phase-00/release-receipt.json}"
RECEIPT_PUBKEY="${RECEIPT_PUBKEY:-${FLEXCRM_ROOT}/architecture/keys/phase00-release-receipt.pub}"

# Explicit 3-outcome tracked-file negative scanner (ZERO bare '! grep' under set -e!)
assert_no_repo_matches() {
  local repo_dir="$1" label="$2" grep_flags="$3" pattern="$4"; shift 4
  local -a files=()
  mapfile -d '' -t files < <(git -C "$repo_dir" ls-files -z -- "$@")
  if [ "${#files[@]}" -eq 0 ]; then
    echo "EMPTY TRACKED INPUT ($label in $repo_dir)" >&2
    exit 1
  fi
  local i=0 rc=0
  while [ "$i" -lt "${#files[@]}" ]; do
    local -a batch=("${files[@]:$i:200}")
    rc=0
    (cd "$repo_dir" && grep "$grep_flags" -- "$pattern" "${batch[@]}") || rc=$?
    case "$rc" in
      0) echo "FORBIDDEN MATCH ($label in $repo_dir)" >&2; exit 1 ;;
      1) ;;
      *) echo "GREP ERROR ($label in $repo_dir, rc=$rc)" >&2; exit "$rc" ;;
    esac
    i=$((i + 200))
  done
}

# 1. Verify runtime toolchain (PHP 8.6, required extensions, Node >= 26.13.1 + libatomic1, PG 19 /var/lib/postgresql/19/)
php -r 'if (PHP_VERSION_ID < 80600 || PHP_VERSION_ID >= 80700) { fwrite(STDERR, "PHP 8.6 required\n"); exit(1); }'
php -r '$req = ["pdo_pgsql","pgsql","bcmath","sodium","zip","xmlreader","libxml","mbstring","zlib","intl","gd","exif","sockets","pcntl"]; foreach ($req as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing ext: $e\n"); exit(1); } }'
node -e 'const [a,b,c]=process.versions.node.split(".").map(Number); if (a<26||(a===26&&(b<13||(b===13&&c<1)))) process.exit(1);'
ldconfig -p | grep -Fq 'libatomic.so.1'
psql "$TEST_PG_DSN" -tAc "SELECT current_setting('server_version_num')::int >= 190000 AND current_setting('data_directory') ~ '^/var/lib/postgresql/19/';" | grep -qx 't'

# 2. Verify preflight baseline (.repositories.controllm!) + post-P0.7 controllm created_sha & all 19 declared repos clean
DECLARED_PKG_REPOS=(
  packman tariffler tenant azguard
  vaulter vaulter-collaboration vaulter-sheets vaulter-editor-pro vaulter-ai
  knowkit agenthub chatom sockit commerz billium controllm proxyma corex
)
for repo in "${DECLARED_PKG_REPOS[@]}"; do
  test -d "$PKG_ROOT/$repo/.git"
  test -z "$(git -C "$PKG_ROOT/$repo" status --porcelain)"
done
test -d "$AGENTOOLS_ROOT/.git"
test -z "$(git -C "$AGENTOOLS_ROOT" status --porcelain)"

CONTROLLM_HEAD="$(git -C "$PKG_ROOT/controllm" rev-parse HEAD)"
jq -e --arg csha "$CONTROLLM_HEAD" '
  .repositories.controllm.status == "created_in_P0.7"
  and (.repositories.controllm | has("base_sha") and .base_sha == null)
  and (.repositories.controllm.created_sha | test("^[0-9a-f]{40}$"))
  and (.repositories.controllm.created_sha == $csha)
' "$BASELINE_JSON" >/dev/null

# 3. Verify peeled tariffler v0.1.0 tag + strict 3-outcome neutrality/namespace/platform scans on the 19 declared repos ONLY
TARIFFLER_HEAD="$(git -C "$PKG_ROOT/tariffler" rev-parse HEAD)"
TARIFFLER_TAG_COMMIT="$(git -C "$PKG_ROOT/tariffler" rev-parse --verify -q 'refs/tags/v0.1.0^{commit}')"
test "$TARIFFLER_TAG_COMMIT" = "$TARIFFLER_HEAD"

NEUTRAL_REGEX='(flexcrm|edufy|school_id|educationapi|construction|smeta|402-fz)'
for repo in "${DECLARED_PKG_REPOS[@]}"; do
  if [ "$repo" = "agenthub" ]; then
    assert_no_repo_matches "$PKG_ROOT/$repo" "product-neutrality" "-niIE" "$NEUTRAL_REGEX" \
      '*.rs' '*.toml' '*.json'
  else
    assert_no_repo_matches "$PKG_ROOT/$repo" "product-neutrality" "-niIE" "$NEUTRAL_REGEX" \
      '*.php' '*.sql' '*.json' '*.ts'
    assert_no_repo_matches "$PKG_ROOT/$repo" "axioma-namespace" "-nIE" '^\s*namespace\s+Axioma\\' '*.php'
  fi
done
assert_no_repo_matches "$AGENTOOLS_ROOT" "product-neutrality" "-niIE" "$NEUTRAL_REGEX" \
  'packages/*.php' 'packages/*.sql' 'packages/*.json' 'packages/*.ts'
assert_no_repo_matches "$AGENTOOLS_ROOT" "axioma-namespace" "-nIE" '^\s*namespace\s+Axioma\\' 'packages/*.php'
assert_no_repo_matches "$AGENTOOLS_ROOT" "php-830-pin" "-nIE" '"php":[[:space:]]*"8\.3\.0"' 'packages/*/composer.json'
assert_no_repo_matches "$PKG_ROOT/knowkit" "php-830-pin" "-nIE" '"php":[[:space:]]*"8\.3\.0"' 'composer.json' 'packages/*/composer.json'

# 4. Verify frozen private-packages.json (.repositories[] schema, artifact_kind, exact 18 Packman gate IDs — R2-01, R2-02, L1-38!)
jq -e --arg prof "$FLEXCRM_PROFILE" '
  (.profile == $prof)
  and (.repositories | length) == 19
  and ((.repositories | map(.id) | sort) == [
    "agenthub","agentools-platform","azguard","billium","chatom","commerz",
    "controllm","corex","knowkit","packman","proxyma","sockit","tariffler",
    "tenant","vaulter","vaulter-ai","vaulter-collaboration","vaulter-editor-pro","vaulter-sheets"
  ])
  and all(.repositories[];
    (.commit | test("^[0-9a-f]{40}$"))
    and (if .id == "agenthub" then .artifact_kind == "cargo_oci" else (.artifact_kind // "composer") == "composer" end)
    and (.packages | type == "array" and length > 0)
    and all(.packages[]; (.name | type == "string" and length > 0) and (.version | type == "string" and length > 0 and (startswith("dev-") | not)))
  )
  and (.research_14_delta_status == "absorbed_14_of_14")
  and (.dry_run.php_86_compatible == true)
  and (.dry_run.laravel_min == "13.44.0")
  and ((.dry_run.packman_gates_executed | sort) == [
    "attributes-architecture","config-composition","error-registry","extension-contract",
    "migration-loading","module-layout","naming","ownership","package-docs","package-graph",
    "php-api","provider-size","quality-ceiling","runtime-globals","schema-gate",
    "table-ownership","table-write-ownership","zero-leakage"
  ])
  and (.dry_run.s21_vendor_migration_paths == 0)
  and (.dry_run.corex_monolith_installed == false)
  and (.dry_run.corex_conflict_declared_all_cells == true)
  and (.dry_run.installed_json_zero_dev_main == true)
  and (.dry_run.stage3_consumer_fixtures | sort == ["edufy","flexcms"])
  and (.dry_run.rdy08_strict_runner == true)
  and (.dry_run.skipped_tests == 0)
' "$LOCK_MANIFEST" >/dev/null

# Real cryptographic verification (supervisor-pinned pubkey fingerprint + candidate JUnit dir + 19-repo HEAD/tree/peeled-tag + 1-byte tamper!)
EXPECTED_PUBKEY_SHA256="$(jq -er '.phase00_receipt_pubkey_sha256' "$BASELINE_JSON")"
test -d "$JUNIT_DIR"
"${FLEXCRM_ROOT}/tools/bin/verify-phase00-release-receipt" \
  --receipt="$RELEASE_RECEIPT" \
  --manifest="$LOCK_MANIFEST" \
  --pubkey="$RECEIPT_PUBKEY" \
  --expected-pubkey-sha256="$EXPECTED_PUBKEY_SHA256" \
  --junit-dir="$JUNIT_DIR" \
  --packages-root="$PKG_ROOT" \
  --agentools-root="$AGENTOOLS_ROOT" \
  --profile="$FLEXCRM_PROFILE" \
  --self-test-tamper
```

### Phase 00 Definition of Done
- All 8 cards [`P0.1`](./P0.1-tariffler-php86-s21-d6-pr1-pr9.md)..[`P0.8`](./P0.8-corex-proxyma-lockset-s21-dry-run.md) passed independent `:ro` / `read-only` review (`executor != reviewer`) and merged `--ff-only`.
- All 19 repositories clean, PHP 8.4 syntax preserved in shared packages (`>=8.4 <8.7`), Ed25519-signed `release-receipt.json` cryptographically verified by `tools/bin/verify-phase00-release-receipt` (with 1-byte tamper test passing), Packman 18-gate convergence + FlexCRM/FlexCMS/Edufy Stage 3 fixtures green, declared Pest/PHPUnit/pytest/cargo runners passing with `RDY-08` strict flags (`0` skipped/incomplete/deprecated/risky), `0` `flexcrm|edufy|school_id|educationapi|construction|smeta|402-fz` strings, and `0` `S21` leaks across `vendor/{axiomasoft,knowkit,agentools}/*` and `.private/*`. Unlocks [Phase 01 (`P1.1`)](../phase-01-chassis-and-ci-foundation/PHASE.md).
