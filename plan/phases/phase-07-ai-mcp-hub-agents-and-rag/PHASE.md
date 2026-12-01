# Phase 07 — `apps/ai` & `central/AiMetering`: Stateless MCP Hub, `AgenTools` HITL/PII, `AgentHub`, `Vaulter-AI`, `KnowKit` RAG & M1 Core Backend MVP Gate

> **Status:** `FINALIZED — Ready for Execution` (`parallel = 1`, strict `executor != reviewer` on immutable `CANDIDATE_SHA`).
> **Milestone Marker:** **`M1 CORE BACKEND MVP GATE`** — completion of **`P7.7`** unlocks `Phase 10 --profile=m1-mvp` (`P10.1 <- [P7.7]`) with zero frontend dependency (strictly Backend & API-first).
> **Stack Floor:** PHP `^8.6` (`>=8.4 <8.7` in shared Axioma packages), Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`), PostgreSQL 19 (`ext` schema: `pgvector` persistent `halfvec(1024)`/`bit(1024)` HNSW + `hnsw.iterative_scan`, `ltree`, `btree_gist`, `pg_trgm`), Redis 7 (`AOF everysec`, `noeviction`), Laravel Reverb + Redis Streams (zero FPM-pinned SSE, zero PG `LISTEN/NOTIFY`), Packman `0.1.2` (`auto_load_migrations = false`, `S21`), `brick/math ^1.0` + `bcmath` (zero `float`).

---

Use `Application/Actions/` for single-use-case `*Action` classes with `execute()` or `__invoke()` (up to 150 lines), `Application/Services/` for coordinators (up to 300 lines), and `Infrastructure/Repositories/` for SQL/PostgreSQL/Redis persistence (up to 300 lines). Inject repository interfaces from `Application/Ports/`. Keep service providers within 80 lines.

## 1. Phase Metadata

| Parameter | Value |
|---|---|
| **Phase ID** | `Phase 07` (`phase-07-ai-mcp-hub-agents-and-rag`) — **M1 Core Backend MVP Gate** |
| **Goal** | Deliver FlexCRM's AI-native, MCP-first execution plane in `apps/ai` + `apps/central/AiMetering`: `ControLLM` Ed25519 rate cards & Wire v2 `dispatch_authorized === true && replayed === false && localCasAcquired === true` CAS + M1 base `ai_pxm` schema (`pxm_*`) & live `POST /internal/v1/proxyma/deliver-webhook` SSRF-pinned egress (`P7.1`), sole canonical stateless PHP MCP server (`knowkit/mcp-bridge` `KnowKit\Bridge\Mcp\Server\StatelessMcpServer` supporting strictly **`2026-07-28` + stateless `2025-11-25` shim**, rejecting retired/phantom `2026-03-26`) with Hybrid Progressive Discovery (8 pinned + append-only tail, `cacheScope: principal`), `AgenTools` L13 runtime with 5-contour Dual-Narrowing, 2-phase HITL `ConfirmationGate` (`#24`/`#27`, TTL `<= 300s`), 4-layer anti-prompt-injection, mandatory 152-ФЗ `ai.ai_pii_map` masking (`#26`, 0 raw PII in Redis Streams — demask strictly at authenticated delivery boundary), internal `AgentHub` Rust sidecar + `Chatom` AI bridge, `Vaulter-AI` 4 per-tenant barriers + CSPRNG run delegations, `KnowKit` persistent `halfvec(1024)` HNSW + 3-stage live ACL RAG (`AccessResolver::evaluateMany()` + `PanelAccess::decideMany()`) + Docling OCR (`<=2`/account), and the frozen M1 MCP catalog + 9-proof security gate (including live KnowKit vector purge E2E receipt & live cross-cell `messenger -> ai` webhook delivery + SSRF block + replay). |
| **Concrete Input Dependencies** | `P3.8`, `P0.7`, `P0.8`, `P4.9`, `P5.7`, `P6.6` *(exact DAG: `P7.1 <- [P3.8, P0.7, P0.8]`, `P7.2 <- [P4.9, P5.7, P6.6, P7.1]`)* |
| **Macro-Cells & Schemas** | `apps/central` (`modules/central/AiMetering`, central schema `ai_metering`), `apps/ai` (`modules/ai/{McpHub,AgentRuntime,OfficeAiBridge,KnowledgeRag,ExternalEgress}`, isolated tenant schemas `ai`, `ai_agt`, `ai_knk`, `ai_pxm` + central RO `flexcrm_catalogs.knk_cat`), adapters in `apps/files`, `apps/messenger` and `apps/feed`, `contracts/ai/`, `contracts/api/v1/mcp-catalog.generated.json`, `docker/` (`agent-hub`, `knowkit-docling`). |
| **Authoritative Specs & ADRs** | [DDL-01](../../specs/ddl/01-control-plane.md) (§5) · [DDL-06](../../specs/ddl/06-ai-commerce-verticals-ops.md) (§1) · [Contracts-06](../../specs/contracts/06-ai-mcp-commerce-verticals-ops.md) (§1–§2) · [Flows-05](../../specs/flows/05-ai-mcp-hitl-rag-and-verticals.md) (§1 `E2E-13`) · [Access-04](../../specs/access/04-endpoint-and-mcp-authorization-matrix.md) · [Safety-02](../../specs/safety/02-domain-security-and-ai-invariants.md) · [ADR-053..060](../../decisions/07-ai-mcp-rag-egress.md) · [ai.service.json](../../examples/manifests/apps/ai.service.json) |
| **Reference Configs & Schemas** | [agentools.php](../../examples/config/agentools.php) · [knowkit.php](../../examples/config/knowkit.php) · [mcp-tool-descriptor.schema.json](../../examples/contracts/mcp-tool-descriptor.schema.json) |
| **Phase GREEN Auditor** | `codex -s read-only · gpt-6.2-astra · effort=xhigh` *(100% cross-provider & strictly author-excluded from Phase 07 `Hydrogen` executors)* |

---

## 2. Non-Negotiable Release-Blocker Invariants

1. **Sole Canonical Stateless MCP Hub (`ADR-053`, `ADR-054`):** One PHP MCP server on `knowkit/mcp-bridge` `StatelessMcpServer` (`POST`-only, zero `Mcp-Session-Id`, `corex-tools` `McpToolEndpoint` & external `agenthub` `/mcp` banned), strict 2-segment `<module>.<verb>_<noun>` (wire `.` → `_`), recursive case-insensitive boundary-free + zero-float schema lint (`W9`), Hybrid Progressive Discovery (8 pinned tools + append-only tail, zero `cache_control` on `defer_loading: true`).
2. **5-Contour Dual-Narrowing & 2-Phase HITL (`#18`, `#24`, `#25`, `#27`, `#28`, `ADR-055`):** Tx0 intersection `Tariff(Account) ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole(Company) ∩ ResourceACL` (`exemptsSuperAdmin = false`, zero `ai.*` wildcard, SoD `publisher != editor`, marketing `#18` physically unregistered); HITL TTL `<= 300s`, separated `at1:` `IdempotencyKey` + RFC 8785 JCS `sha-256:<64hex>` `ArgumentsFingerprint`, `pg_try_advisory_xact_lock` → `409 command_in_progress`, cross-user `Initiator ∩ Approver` (never escalates).
3. **4-Layer Anti-Prompt-Injection & Mandatory 152-ФЗ PII Masking (`#26`, `ADR-056`):** PhantomLint/ECMA-376 → `Phase::ContextData` + nonce XML → FIDES monotonic taint latch (`403 tainted_control_flow_denied`) → EchoLeak Markdown image strip; non-bypassable `ai.ai_pii_map` inside RF tenant DB (`ENABLE + FORCE RLS`), 3-stage RU FIO/checksum/NER detection, 48B `StreamingPiiDemasker`, RU LLM routing when PII non-empty.
4. **Isolated Schemas, `ControLLM` CAS & `AgentHub` Isolation (`ADR-057`, `ADR-059`, `ADR-060`):** Physical split `ai` / `ai_agt` / `ai_knk` eliminates `agentools`/`knowkit` `outbox`/`inbox` collision; zero `float`; Ed25519 rate cards + 15-state PG FSM trigger; mandatory `$result->replayed === false` AND `ai.ai_llm_dispatch_guards` local CAS before paid LLM dispatch; LLM SSE NEVER routes through `Proxyma`; `AgentHub` internal-only (`bwrap --unshare-all --new-session`).
5. **`Vaulter-AI` 4 Barriers & Live-ACL Grounded RAG (`ADR-057`, `ADR-058`):** Shared `vaulter` DB connection + dual GUC + 4 per-tenant barriers around process-global `VaulterPluginActivationGate` + CSPRNG `v_ai_run_delegations <= 900s` (`random_bytes(32)`, never `uuidv7()`) + Redis Streams/Reverb (zero PG `LISTEN/NOTIFY`); persistent `ext.halfvec(1024)`/`bit(1024)` HNSW + `SET LOCAL hnsw.iterative_scan = relaxed_order` + 3-stage real-time ACL trimming + Docling OCR `<= 2`/account.
6. **Zero IO in TX (`W4`) & `S21`:** Zero LLM/Wire/OCR/Reverb calls inside `DB::transaction()`; `packman.schema.auto_load_migrations = false` (`0` vendor paths in `Migrator::paths()`).

---

## 3. Task Execution DAG (`P7.1 .. P7.7`, `parallel = 1`, M1 Core Backend MVP Gate)

```mermaid
flowchart LR
    PR1["P3.8 + P0.7 (Prereqs)"] --> P71["P7.1: ControLLM & Wire v2 CAS"]
    PR2["P4.9 + P5.7 + P6.6"] --> P72["P7.2: Stateless MCP Hub & Discovery"]
    P71 --> P72
    P71 --> P73["P7.3: AgentRuntime, HITL & 152-FZ PII"]
    P72 --> P73
    P73 --> P74["P7.4: AgentHub Sidecar & Chatom AI Bridge"]
    P72 --> P75["P7.5: OfficeAiBridge (Vaulter-AI 4 Barriers)"]
    P73 --> P75
    P72 --> P76["P7.6: KnowKit RAG, halfvec HNSW & Live ACL"]
    P74 --> P77["P7.7: Unified MVP MCP Catalog & M1 Gate"]
    P75 --> P77
    P76 --> P77
```

| Task ID | Task Card | Concrete Dependencies | Executor | Independent Reviewer (`executor != reviewer`) | Core Deliverable |
|---|---|---|---|---|---|
| **`P7.1`** | [P7.1-ai-metering-controllm-rate-cards-and-wire-v2-cas.md](./P7.1-ai-metering-controllm-rate-cards-and-wire-v2-cas.md) | `P3.8, P0.7, P0.8` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | `ai_metering.cllm_*` 15-state PG FSM, Ed25519 rate cards, `OutputClampingCalculator`, Wire v2 CAS + M1 base `ai_pxm` schema & live `POST /internal/v1/proxyma/deliver-webhook` |
| **`P7.2`** | [P7.2-mcp-hub-stateless-server-and-progressive-discovery.md](./P7.2-mcp-hub-stateless-server-and-progressive-discovery.md) | `P4.9, P5.7, P6.6, P7.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | `knowkit/mcp-bridge` `StatelessMcpServer` (`2026-07-28` + `2025-11-25` shim, rejecting `2026-03-26`), header matrix, `CanonicalToolRegistry` lint, Packman slot, 8-pinned Progressive Discovery (`cacheScope: principal`) |
| **`P7.3`** | [P7.3-agent-runtime-dual-narrowing-hitl-and-152fz-pii.md](./P7.3-agent-runtime-dual-narrowing-hitl-and-152fz-pii.md) | `P7.1, P7.2` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` | Isolated `ai` + `ai_agt` schemas, `AgenTools` L13, 5-contour Dual-Narrowing, 2-phase HITL (`300s`, `at1:`+JCS), 4-layer anti-injection, 152-ФЗ PII gateway |
| **`P7.4`** | [P7.4-agenthub-rust-sidecar-and-chatom-ai-bridge.md](./P7.4-agenthub-rust-sidecar-and-chatom-ai-bridge.md) | `P7.3, P6.6` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | `AgentHub` Rust sidecar (`bwrap --unshare-all --new-session`, PAMWS, `Idempotency-Key`, `traceparent`), `OpenAiCompatibleTransport` + native Anthropic `BP1..BP4`, `agentools/chatom` AI bridge |
| **`P7.5`** | [P7.5-office-ai-bridge-vaulter-ai-4barriers-and-reverb-stream.md](./P7.5-office-ai-bridge-vaulter-ai-4barriers-and-reverb-stream.md) | `P5.7, P7.2, P7.3` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | Shared `vaulter` DB + dual GUC, 4 per-tenant runtime barriers, CSPRNG `v_ai_run_delegations <= 900s`, Redis Streams + Reverb push, `office.*` MCP |
| **`P7.6`** | [P7.6-knowledge-rag-knowkit-halfvec-ocr-and-live-acl.md](./P7.6-knowledge-rag-knowkit-halfvec-ocr-and-live-acl.md) | `P5.7, P6.6, P7.2` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | Isolated `ai_knk` + `ai_catalog_mounts`, persistent `halfvec(1024)`/`bit(1024)` HNSW + `iterative_scan`, Docling OCR `<=2`/account, 3-stage live ACL |
| **`P7.7`** | [P7.7-unified-mvp-mcp-catalog-and-m1-security-gate.md](./P7.7-unified-mvp-mcp-catalog-and-m1-security-gate.md) | `P7.4, P7.5, P7.6` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=xhigh` | **M1 Core MVP Gate:** frozen `mcp-catalog.generated.json`, 4 JSON Schema/Cache lints, full 9-proof M1 AI/MCP/PII/RAG/CAS/KnowKit-purge/live-webhook-SSRF E2E security suite |

---

## 4. Executable Phase 07 & M1 Core Backend MVP Exit Gate

```bash
set -euo pipefail
TEST_RUN_ID="p7_m1_exit_$(date +%s)"
OUT="storage/hybrid/flexcrm/P7"
mkdir -p "$OUT"/{db,isolation}

php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check

BASE_CONTRACTS_DIR="$(mktemp -d)"
trap 'rm -rf "$BASE_CONTRACTS_DIR"' EXIT
tools/bin/extract-contracts-baseline --baseline=storage/hybrid/flexcrm/preflight-baseline.json --out="$BASE_CONTRACTS_DIR"
php tools/bin/contracts compat --base-dir="$BASE_CONTRACTS_DIR" --out="$OUT/contracts-compat.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' "$OUT/contracts-compat.json"

php tools/bin/contracts doubles --owner=ai
php tools/bin/contracts doubles --owner=central
(cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress && ../vendor/bin/deptrac analyse --config-file=modules-ai.yaml --no-progress && ../vendor/bin/deptrac analyse --config-file=modules-central.yaml --no-progress)
php tools/tests/static-arch/run.php
for s in ai central; do
  php tools/bin/isolation "$s" --out="$OUT/isolation"
  php tools/tests/isolation-gate.php "$OUT/isolation/$s.json"
done

(cd apps/ai && php artisan mcp:catalog:lint --json > "../../$OUT/mcp-lint.json")
jq -e '.errors == 0 and .boundary_violations == 0 and .float_violations == 0 and (.tools_count | type == "number" and . > 0)' "$OUT/mcp-lint.json"

TEST_RUN_ID="$TEST_RUN_ID" DB_TEST_OUT="$OUT/db" tools/bin/db catalog --cell=ai --out="$OUT/db/ai-catalog.json"
test -s "$OUT/db/ai-catalog.json"
TEST_RUN_ID="$TEST_RUN_ID" DB_TEST_OUT="$OUT/db" tools/bin/db verify --cell=ai --catalog="$OUT/db/ai-catalog.json"
TEST_RUN_ID="${TEST_RUN_ID}_cp" DB_TEST_OUT="$OUT/db" tools/bin/db catalog --cell=central --out="$OUT/db/cp-catalog.json"
test -s "$OUT/db/cp-catalog.json"
TEST_RUN_ID="${TEST_RUN_ID}_cp" DB_TEST_OUT="$OUT/db" tools/bin/db verify --cell=central --catalog="$OUT/db/cp-catalog.json"
TEST_RUN_ID="$TEST_RUN_ID" tools/bin/db matrix --cell=ai
TEST_RUN_ID="${TEST_RUN_ID}_suite" tools/bin/suite --cell=ai --out="$OUT/suite-ai.json"
TEST_RUN_ID="${TEST_RUN_ID}_cp_suite" tools/bin/suite --cell=central --filter="AiMetering" --out="$OUT/suite-cp.json"
jq -e '.skipped == 0 and .failed == 0 and .passed > 0' "$OUT/suite-ai.json"
jq -e '.skipped == 0 and .failed == 0 and .passed > 0' "$OUT/suite-cp.json"
```

### Definition of Done (Phase 07 / M1 Core Backend MVP Gate)
- All 7 task cards (`P7.1..P7.7`) reach `APPROVED` by independent cross-provider reviewer `codex -s read-only · gpt-6.2-astra` (`effort=xhigh` on `P7.3, P7.7`; `effort=high` on `P7.1, P7.2, P7.4..P7.6`, `executor != reviewer`) on immutable `CANDIDATE_SHA` (`--ff-only`, zero `amend`).
- Full M1 9-proof security suite (`boundary-free`, `Dual-Narrowing`, `2-phase HITL`, `4-layer prompt-injection`, `152-ФЗ PII zero-leak in LLM + Redis Streams`, `live RAG ACL revocation` via `AccessResolver::evaluateMany()` + `PanelAccess::decideMany()`, `ControLLM dispatch_authorized && !replayed && localCasAcquired CAS`, **live KnowKit vector purge E2E receipt** closing `P6.6 -> P7.6 -> P7.7`, and **live cross-cell `messenger -> ai POST /internal/v1/proxyma/deliver-webhook` delivery + SSRF block + idempotent replay** closing `P6.6 -> P7.1 -> P7.7`) passes with `skipped == 0`, `0%` bypass, `0` leaked PII, and `0` breaking contract changes; MCP negotiates strictly `2026-07-28` + `2025-11-25` shim and rejects `2026-03-26`.
- **M1 Milestone Ready:** Core backend across `central`, `crm`, `files`, `messenger`, `feed`, and `ai` can proceed directly to `Phase 10` under `FLEXCRM_PROFILE=m1-mvp` (in parallel with Stage 2 `Phase 08`/`Phase 09`).
