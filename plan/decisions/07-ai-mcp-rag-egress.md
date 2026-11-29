# Architecture Decision Records — AI Gateway, MCP Hub, Grounded RAG, Metering & Governed Egress (`ADR-053` .. `ADR-060`)

> **Scope:** `apps/ai-gateway` (`ai`, `ai_agt`, `ai_knk`, `ai_pxm` in tenant DB `acc_<hex>`), `apps/control-plane` (`ai_metering` in `flexcrm_control`), central read-only `flexcrm_catalogs`, and the internal `AgentHub` Rust sidecar.
> **Related Specs:** [04-AI-MCP-AND-EXTENSIBILITY.md](../04-AI-MCP-AND-EXTENSIBILITY.md) · [01-SYSTEM-ARCHITECTURE.md](../01-SYSTEM-ARCHITECTURE.md) · [02-DATA-AND-TENANCY-TOPOLOGY.md](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [03-ACCESS-TARIFFS-AND-ROLES.md](../03-ACCESS-TARIFFS-AND-ROLES.md) · [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) · [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) · [Billing ADRs](./08-billing-commerce-aifina.md) · [Verticals & Office ADRs](./09-verticals-calendar-attendance.md)

## Decision Index

| ADR | Decision Summary | Primary Cell / Plane | Target Phases |
|---|---|---|---|
| [ADR-053](#adr-053-unified-stateless-php-mcp-hub-on-knowkitmcp-bridge-packman-mcp-slot-and-operationinvoker) | Unified Stateless PHP MCP Hub on `knowkit/mcp-bridge` (**`2026-07-28` primary + `2025-11-25` 12-month shim**, phantom `2026-03-26` dropped, `Mcp-Method`/`Mcp-Name` anti-spoofing `400`/`-32020`, MRTR `resultType`, widened `cacheScope`), deprecating `corex-tools` `McpToolEndpoint` + Packman MCP Slot & `OperationInvoker` | `apps/ai-gateway` | `P0.5`, `P0.8`, `P7.1`, `P7.2` |
| [ADR-054](#adr-054-canonical-2-segment-mcp-tool-naming-boundary-free-schema-lint-and-hybrid-progressive-tool-discovery) | Canonical 2-segment MCP tool naming (`<module>.<verb>_<noun>`), recursive zero-float boundary-free schema lint & Hybrid Progressive Tool Discovery (8 pinned + append-only tail hydration) | `apps/ai-gateway`, all tool-contributing cells | `P0.5`, `P7.2`, `P7.3` |
| [ADR-055](#adr-055-5-contour-dual-narrowing-authz-and-2-phase-hitl-confirmationgate) | 5-contour Dual-Narrowing Authz & 2-Phase HITL `ConfirmationGate` (`#24`, `#27`, TTL `300s`, `at1:` + JCS `sha-256:<hex>`, cross-user `Initiator ∩ Approver`, marketing `#18` unregistered) | `apps/ai-gateway`, `apps/crm-core`, `apps/office-files` | `P0.5`, `P3.4`, `P7.3`, `P7.4` |
| [ADR-056](#adr-056-4-layer-anti-prompt-injection-defense-and-mandatory-152-fz-aiai_pii_map-masking-gateway) | 4-Layer Anti-Prompt-Injection Defense (PhantomLint/ECMA-376 → `Phase::ContextData`/Nonced XML → FIDES Taint Latch → EchoLeak Sanitizer) & Mandatory 152-ФЗ `ai.ai_pii_map` Masking Gateway (48B streaming demasker, RU LLM routing) | `apps/ai-gateway`, `apps/office-files`, `apps/comms-social` | `P0.5`, `P7.1`, `P7.3`, `P7.4` |
| [ADR-057](#adr-057-isolated-ai-schemas-and-agentools-l13-upgrade-with-csprng-run-delegations) | Isolated AI Schemas (`ai`, `ai_agt`, `ai_knk`, `ai_pxm` eliminating `outbox`/`inbox` collision) & `AgenTools` L13 Upgrade (`OpenAiCompatibleTransport`, `v_ai_run_delegations <= 900s` CSPRNG) | `apps/ai-gateway`, `apps/office-files`, `apps/comms-social` | `P0.4`, `P0.5`, `P7.1`, `P7.5` |
| [ADR-058](#adr-058-grounded-multi-resolution-rag-persistent-pgvector-hnsw-3-stage-live-acl-and-fair-queued-ocr) | Grounded Multi-Resolution RAG (`KnowKit` R0/R1/R2 + persistent `halfvec(1024)`/`bit(1024)` HNSW + `hnsw.iterative_scan`, 3-Stage live ACL via `AccessResolver` & `DiscloseEvidenceTool`, host `ai.ai_catalog_mounts`, Docling OCR `<=2`/account) | `apps/ai-gateway`, `apps/office-files`, `flexcrm_catalogs` | `P0.5`, `P7.5`, `P7.6`, `P9.5` |
| [ADR-059](#adr-059-controllm-standalone-ai-metering-and-wire-v2-split-phase-cas-dispatch) | `ControLLM` Standalone AI Metering (`ai_metering.cllm_*`, Ed25519 rate cards, 15-state PG trigger ledger, `OutputClampingCalculator`, Wire v2 split-phase **`dispatch_authorized === true && replayed === false && localCasAcquired === true`** CAS) | `apps/control-plane`, `apps/ai-gateway` | `P0.1`, `P0.7`, `P7.1`, `P7.7` |
| [ADR-060](#adr-060-agenthub-rust-sidecar-and-proxyma-governed-outbound-egress) | `AgentHub` Rust Sidecar (internal-only, PAMWS, `bwrap --unshare-all --new-session`, `Idempotency-Key` & `traceparent`) & `Proxyma` Governed Outbound Egress (`ai_pxm.pxm_*`, GCRA, SSRF pinning, GOST mTLS, never for LLM SSE) | `apps/ai-gateway`, `apps/crm-core` (verticals) | `P0.5`, `P0.8`, `P7.6`, `P9.6` |

```mermaid
flowchart LR
    Client["External MCP / API / Chatom Client"] --> Hub["apps/ai-gateway: StatelessMcpServer (knowkit/mcp-bridge)"]
    Hub --> Tx0["Tx0 5-Contour Dual-Narrowing + FIDES Taint Guard"]
    Tx0 --> Ops["OperationInvoker (JSON Schema 2020-12 + Boundary-Free Lint)"]
    Ops --> PII["152-FZ PII Masking Gateway (ai.ai_pii_map + 48B FSM)"]
    PII --> Cllm["ControLLM Wire v2 Reserve + authorize_dispatch CAS"]
    Cllm -->|"LLM Streams (never Proxyma)"| LLM["Native Anthropic / OpenAiCompatible / AgentHub PAMWS"]
    Ops -->|"Governed HTTP Egress"| Pxm["Proxyma (ai_pxm.pxm_*, GCRA, SSRF Pin, GOST mTLS)"]
    Ops -->|"Mutate / Egress"| HITL["2-Phase HITL ConfirmationGate (TTL 300s, at1: + JCS)"]
    Ops -->|"Knowledge Queries"| RAG["KnowKit R0/R1/R2 (ai_knk + flexcrm_catalogs + 3-Stage Live ACL)"]
    PII -->|"Live Run Events"| Reverb["Laravel Reverb / Redis Streams (+ ai_stream_events Cursor)"]
```

---

## ADR-053: Unified Stateless PHP MCP Hub on `knowkit/mcp-bridge`, Packman MCP Slot, and `OperationInvoker`

#### Status
Accepted (Frozen for `Phase 00` / `Phase 07` — M1 Core Backend MVP)

#### Context
FlexCRM exposes 100–300+ CRM, Tasks, Vaulter Office, Communications, Knowledge, Commerce, and Vertical operations to both internal AgenTools agents and external MCP clients (Claude Desktop/Code, IDE agents, enterprise connectors) under PHP-FPM + Nginx (`pm.max_requests=1`, zero Octane/Fibers) and PgBouncer transaction pooling. Two legacy MCP endpoints exist in the Axioma ecosystem (`corex/packages/tools` `McpToolEndpoint` hardcoded to `2025-11-25` and `agenthub`'s internal Rust `/mcp` on `2025-03-26`), while live `knowkit/mcp-bridge` `StatelessMcpServer.php:14` currently contains a pre-PR bug hardcoding a non-existent `PROTOCOL_VERSION = '2026-03-26'` (official MCP spec history is `2024-11-05`, `2025-03-26`, `2025-06-18`, `2025-11-25`, **`2026-07-28`**). Running multiple competing MCP endpoints or accepting phantom protocol strings creates authentication drift, header-spoofing hazards, duplicated JSON schemas, and inconsistent authorization enforcement.

#### Decision
1. **Sole Canonical MCP Server (`knowkit/mcp-bridge`) — Dual-Era Normalization:** Standardize `apps/ai-gateway` on `knowkit/mcp-bridge` (`StatelessMcpServer`) over HTTP `POST`-only endpoints (`GET` SSE stream disabled per stateless profile), supporting **strictly two canonical protocol revisions** with zero server-side session state (`Mcp-Session-Id` forbidden; phantom `2026-03-26` **dropped** and rejected):
   - **Primary Stateless `2026-07-28` (AAIF):** Removes `initialize` handshake and `Mcp-Session-Id`; introduces `server/discover` (`capabilities.tools.listChanged: false`, `resources.subscribe: false`, extensions `ru.axioma.flexcrm/hitl-two-phase` and `ru.axioma.flexcrm/progressive-discovery`), Multi Round-Trip Requests (**MRTR `resultType: "complete" | "input_required"`**), mandatory **`Mcp-Method`** and **`Mcp-Name`** HTTP routing headers with **anti-spoofing verification** (`Mcp-Method === body.method` AND `Mcp-Name === body.params.name`; any mismatch fails closed with HTTP **`400`** / JSON-RPC **`-32020`** **BEFORE** invoking `OperationInvoker`), top-level cache hints (`ttlMs: 30000` and widened **`cacheScope: "global" | "tenant" | "principal" | "none"`**, emitting `"principal"` on authenticated `/mcp/v1` responses), W3C `traceparent` in `params._meta`, and JSON Schema 2020-12.
   - **Stateless `2025-11-25` Legacy Shim (12-Month Deprecation Window):** Accepts stateless `initialize` handshake without minting `Mcp-Session-Id`, mapping seamlessly to the exact same fail-closed Tx0 auth and `OperationInvoker` pipeline.
2. **Deprecation & Internal Isolation:** Deprecate `corex-tools` `McpToolEndpoint` (replacing it with `CorexOperationToMcpContributor`). Permanently restrict `agenthub`'s built-in `/mcp` (`2025-03-26`) to internal sidecar diagnostics; it is never routed through Ingress.
3. **Single `OperationDescriptor` + `OperationInvoker` Pipeline (`RDY-04` Isolation):** Every domain operation defines one canonical `OperationDescriptor` bound to an Application Use-Case. External REST (`/api/v1`, OpenAPI 3.1), external MCP (`/mcp/v1`), and internal AgenTools `ToolPort` execute strictly through the unified `OperationInvoker` (`corex-operations` pattern) + `ToolPolicy::{discover,invoke}` + `ToolExecutionGuard` + compiled JSON Schema 2020-12 runtime validator + `contract_hash` (`sha-256:<64 hex>` of RFC 8785 JCS) fencing, with `RDY-04` isolating budget keys by `ActorKind` (`user | agent | system`) + `delegationRunId`.
4. **Packman MCP Slot Registration (`R2-N04`):** Domain cells (`apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`, and `VerticalHost` modules) register `ToolContributorInterface` / `McpToolContributor` implementations exclusively into the unified Packman slot **`knowkit.mcp.tools`** (compiled deterministically via Packman `0.1.2` with `dont-discover: ["*"]`). `vaulter-ai` joins via `VaulterOfficeMcpContributor` wrapping `OfficeToolDescriptorRegistry` and `OfficeToolPort` (7 Office Protocol v1 ops mapped to `vaulter.*`, capping mutations to `text.replace_exact@1`, `text.insert_block@1`, `text.delete_block@1`, `sheet.fill_formula@1`, and allowing zero AI writes on live `journal` Sheets).
5. **Perimeter Authentication:** Enforce OAuth 2.1 Bearer JWTs validated in Tx0 against exact RFC 8707 MCP URL `aud`, RFC 9207 `iss`, CIMD (DCR deprecated, zero token passthrough), strict `Origin` allowlist (mismatch → HTTP `403`), `FlexCrm-Deadline-Remaining-Ms` propagation, and RFC 9728 `WWW-Authenticate: resource_metadata` on HTTP `401`.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/knowkit`: live `StatelessMcpServer.php:14` currently carries the pre-PR bug `PROTOCOL_VERSION = '2026-03-26'` (a non-existent MCP revision), restricts `cacheScope` to `'tenant'|'catalog'` (missing `'global'|'principal'|'none'`), nests `cache`, lacks `2025-11-25` stateless `initialize` shim, lacks `Mcp-Method`/`Mcp-Name` anti-spoofing verification (`400`/`-32020`), lacks MRTR `resultType: "complete" | "input_required"`, `traceparent`, `ToolContributorInterface` (Packman Slot `knowkit.mcp.tools`), and calls `CanonicalToolRegistry::listTools()` **without `$context`** (unfiltered). All fixed upstream by **`PR-KNK-2`** in `P0.5`.
- Verified in `~/projects/packages/corex`: `McpToolEndpoint.php:40` hardcodes `PROTOCOL = '2025-11-25'`, and `OperationInvoker` treats `requestSchema` as unvalidated metadata. Resolved by **`PR-CRX-1`** in `P0.8`.
- Verified in `~/projects/packages/vaulter-ai`: All 6 packages cap `"php": ">=8.4 <8.6"` and unconditionally call `loadMigrationsFrom()`/`loadRoutesFrom()` in `OfficeServiceProvider` and `DocumentsAiServiceProvider`. Resolved by **`PR-VAI-1`** and **`PR-VAI-2`** in `P0.4`.
- MCP domain/policy/quota rejections MUST return `CallToolResult{isError: true, structuredContent: ...}` (never protocol-level JSON-RPC errors), except transport/schema/header/epoch contract failures (`-32700`, `-32600`, `-32601`, `-32602`, `-32020`).

#### Rejected Alternatives
- **Dual MCP Servers (`corex-tools` + `knowkit/mcp-bridge`):** Guarantees divergent schemas, authz bypasses, and duplicated tool maintenance.
- **Exposing `agenthub` `/mcp` Directly:** Rust sidecar has zero access to FlexCRM tenant DBs, AzGuard active roles, Tariffler snapshots, or 152-ФЗ `ai.ai_pii_map`.
- **Stateful MCP Sessions (`Mcp-Session-Id` + Long-Lived `GET` SSE):** Breaks PHP-FPM `pm.max_requests=1` process isolation, starves worker pools, and complicates horizontal scaling behind stateless L7 Ingress.

#### Affected Cells & Phases
- **Cells:** `apps/ai-gateway` (hub owner), `apps/crm-core`, `apps/office-files`, `apps/comms-social` (Packman slot contributors).
- **Phases & Tasks:** `Phase 00` (`P0.4`, `P0.5`, `P0.8`), `Phase 07` (`P7.1`, `P7.2`), `Phase 09` (`P9.5`).

---

## ADR-054: Canonical 2-Segment MCP Tool Naming, Boundary-Free Schema Lint, and Hybrid Progressive Tool Discovery

#### Status
Accepted (Frozen for `Phase 00` / `Phase 07` — supersedes 3-segment draft names from earlier vertical research)

#### Context
With 100–300+ enterprise operations across CRM, Tasks, Vaulter, Chatom, Feed, Commerce, Calendar, Attendance, and Verticals, naive full-catalog injection into LLM `tools[]` degrades tool-selection accuracy above ~50 tools and consumes `73,100`–`210,700` equivalent input tokens across a 10-turn session. Conversely, dynamic prefix mutation destroys Anthropic/provider Prompt Caching (dropping hit rates to `35–60%`). Additionally, inconsistent 2- vs 3-segment tool names and leaked tenant/actor parameters in tool schemas enable cross-tenant parameter tampering and float rounding corruption.

#### Decision
1. **Canonical 2-Segment Naming & Bijective Wire Transform:**
   - Every tool MUST use a strict 2-segment canonical name `<module>.<verb>_<noun>` matching `^[a-z][a-z0-9]{1,15}\.[a-z][a-z0-9_]{2,47}$` across frozen module prefixes (`crm`, `tasks`, `proc`, `sp`, `org`, `access`, `vaulter`, `office`, `comms`, `soc`, `ntf`, `audit`, `flex`, `kb`, `commerce`, `construction`, `cal`, `att`, `entitlements`, `billing`).
   - Wire name for MCP JSON-RPC and LLM Function Calling applies bijective `.` → `_` (`^[a-z][a-z0-9]{1,15}_[a-z][a-z0-9_]{2,47}$`, max `64` chars), e.g., `construction.list_objects` → `construction_list_objects`, `soc.acknowledge_announcement` → `soc_acknowledge_announcement`. All 3-segment draft names from R11 (e.g., `construction.objects.list`) are normalized to 2-segment form.
   - Same-risk CRUD may consolidate (Linear `save_*` pattern), while `read`, `prepare`, and `commit` phases MUST ALWAYS remain distinct tools.
2. **Strict Recursive Boundary-Free & Zero-Float Schema Lint:**
   - `CanonicalToolRegistry` lints every registered `OperationDescriptor` at build/CI time and runtime, rejecting:
     - Any boundary parameter (`tenantId`, `tenant_id`, `accountId`, `account_id`, `companyId`, `company_id`, `actorId`, `actor_id`, `activeRoleId`, `active_role_id`, `scope`, `grants`, `hostScopeHash`) in **any casing** (`camelCase` or `snake_case`) and at **any nesting depth** (root, nested objects, `$defs`, `allOf`/`oneOf`/`anyOf`, array items) → `400 boundary_parameter_forbidden` / CI failure.
     - Missing `additionalProperties: false` on any object schema.
     - Any JSON Schema `type: "number"` / floating-point money, token, credit, or quantity field (`non_integer_number` → JSON-RPC `-32602` / HTTP `422`).
     - Any description outside `10..512` chars or containing invisible Unicode (`U+200B..U+200F`, BiDi overrides, Unicode Tags).
3. **Hybrid Progressive Tool Discovery (`8 Pinned + Append-Only Tail Hydration`):**
   - `PromptCacheCompilerInterface` (`knowkit/context-compilers`) compiles an immutable cached prefix of **8 non-deferred tools** sorted deterministically by `wire_name`:
     - **3 Meta-Tools:** `flex_discover_tools`, `flex_describe_tool`, `flex_invoke_deferred` (or native `tool_search_tool_bm25_20251119`/`tool_search` with `defer_loading: true` on the remaining authorized subset for Claude 4.5+ / GPT-5.4+ / Gemini 3.6+).
     - **5 Pinned Role-Core Tools (`L3-33`):** Selected statically per `active_role_id` cohort from canonical registered read tools in `contracts/06` (e.g., Sales cohort: `crm.get_entity_summary`, `crm.get_timeline`, `crm.search_entities`, `kb.search_chunks`, `tasks.search_tasks` → wire names **`crm_get_entity_summary`, `crm_get_timeline`, `crm_search_entities`, `kb_search_chunks`, `tasks_search_tasks`**) delivering `0 RTT` for the highest-frequency actions.
   - **Append-Only Tail Hydration:** `flex_discover_tools(query, module?, limit=5)` searches **strictly** inside the principal's pre-filtered `Tariff ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole` catalog (zero existence leak of disabled verticals or unauthorized tools). Hydrated schemas (3–5) append to `messages[]` tail as `tool_result`/`tool_reference`, never mutating `tools[]`.
   - **Prompt Cache Breakpoint Discipline (`tools → system → messages`):**
     - `BP1`: Last **non-deferred** tool in `tools[]` (TTL `1h`/`5m`). **FORBIDDEN** to place `cache_control` on any `defer_loading: true` tool (triggers Anthropic HTTP `400`, Claude Code `#30920`).
     - `BP2`: Last static `system[]` block (TTL `1h`, zero volatile timestamps/UUIDs/usernames so cache shares across role cohort).
     - `BP3`: Stable history anchor after 1st tool hydration (TTL `5m`, append-only, zero synthetic whitespace rewrite — VS Code `#323642` guard).
     - `BP4`: Penultimate completed turn / last `tool_result` (TTL `5m`; longer TTL always precedes shorter TTL).
     - Claude models MUST route over native `Anthropic\Transport` (OpenAI-compatible Anthropic endpoints strip `cache_control`).
   - **External MCP Entrypoints:** `POST /mcp/v1` (3 meta + 5 pinned read-tools, `ttlMs: 30000`, `cacheScope: "principal"`), `POST /mcp/v1/readonly` (`ToolRiskClass::Read` only), `POST /mcp/v1/toolset/{modules}` (hard cap `<= 25` tools/mount), and `POST /mcp/v1?mode=full_deferred`.
   - **Economics (10-turn model, 2k system + 320 tok/tool):** Turn 1 stays constant at `4,560` tokens regardless of 100/200/300 catalog size; 10-turn total = `12,428` eq. input tokens (**-83.0%** vs Naive-100, **-94.1%** vs Naive-300, **-52.2%** vs Dynamic Prefix) with `>92%` cache hit rate.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/knowkit`: `CanonicalToolRegistry::FORBIDDEN_BOUNDARY_FIELDS` currently checks **only** top-level camelCase `['tenantId','actorId','scope','grants','hostScopeHash']` (missing `accountId`, `companyId`, `activeRoleId`, `snake_case`, and nested schemas), and `validateValue()` skips `boolean`, `object`, and nested floats. `McpToolCatalogLayer` also calls non-standard `tools/index` and `tools/schemas`. Fixed in **`PR-KNK-2`** (`P0.5`).
- Blocking CI gates `schema-boundary-and-jcs-lint` and `prompt-cache-stability-test` assert byte-identical `tools[] + system[]` up to `BP1/BP2`, zero `cache_control` on deferred tools, and `cache_read_input_tokens > 0` across turns 2–10.

#### Rejected Alternatives
- **Naive Full Catalog in `tools[]`:** Burns `73k–211k` eq. input tokens per 10 turns and collapses tool-selection precision beyond ~50 tools.
- **Pure 3 Meta-Tools Only:** Adds 1–2 extra LLM RTTs to every routine CRM lookup and breaks typed client rendering in external MCP hosts.
- **Dynamic Mutating `tools[]` Prefix:** Invalidates provider Prompt Cache on every discovery (`35–60%` hit rate) and clashes with stateless MCP `2026-07-28`.

#### Affected Cells & Phases
- **Cells:** `apps/ai-gateway` (registry & compiler), `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/control-plane` (schema compliance).
- **Phases & Tasks:** `Phase 00` (`P0.5`), `Phase 07` (`P7.2`, `P7.3`), `Phase 09` (`P9.5`).

---

## ADR-055: 5-Contour Dual-Narrowing Authz and 2-Phase HITL `ConfirmationGate`

#### Status
Accepted (Frozen for `Phase 03` / `Phase 07` — Mandatory Safety Invariants `#18`, `#24`, `#27`)

#### Context
Autonomous or semi-autonomous AI agents executing mutations inside a multi-company L2 holding with switchable active roles (`|active_roles| = 1`, ANSI/INCITS 359 DSD) face four classic exploit vectors: (1) privilege escalation via unioning user roles or approving under a superior's elevated role; (2) workflow-bypass exploits (HubSpot MCP class) where an AI mutation triggers outbound marketing campaigns; (3) TOCTOU/OCC race conditions between prepare preview and human approval; and (4) concurrent duplicate commits under network retries.

#### Decision
1. **5-Contour Fail-Closed Dual-Narrowing (Tx0, `DB::transactionLevel() === 0`):**
   - Every tool discovery and invocation computes the strict set intersection prior to parsing arguments or opening a DB transaction:
     $$\text{EffectiveAccess} = \text{Tariff}(\text{Account}) \cap \text{AgentRole} \cap \text{ToolAllowlist} \cap \text{UserActiveRole}(\text{Company}) \cap \text{ResourceACL}$$
   - `TariffEntitlementRestriction::exemptsSuperAdmin()` MUST return `false` (even `company_owner` cannot invoke unpaid AI/vertical tools).
   - **Zero Wildcards & Agent SoD:** `ai.*` and `ai.**` are banned across JSON Schema, PHP validators, and PG `CHECK` constraints (`required_domain_capability !~ '\*'`). Agent governance capabilities split into `ai.agent.view`, `ai.agent.manage`, `ai.agent.publish`, `ai.ledger.view`, and `ai.hitl.approve_delegated`, with DB `CHECK` enforcing `status <> 'published' OR (publisher_identity_id IS NOT NULL AND publisher_identity_id IS DISTINCT FROM last_editor_identity_id)`.
2. **Marketing `#18` & Financial Blocklist Physically Unregistered:**
   - Marketing campaign scheduling/broadcast tools (`#18`) and direct PSP/AiFina financial mutation tools are **physically absent** from `CanonicalToolRegistry` in v1 (not merely flag-hidden).
   - Every AI-originated domain outbox event carries the closed Outbox field **`actor_type === 'ai_agent'`** (`R2-N01`); outbound marketing and auto-egress workflow listeners in `apps/crm-core` and `apps/comms-social` deterministically ignore `actor_type === 'ai_agent'` events.
3. **2-Phase HITL `ConfirmationGate` (`#24`, `#27`, TTL `300s`):**
   - Mandatory for all `ToolRiskClass::MutateIrreversible`, `ToolRiskClass::ExternalEgress`, and policy-flagged `MutateReversible` operations.
   - **State Machine (`ai.ai_hitl_approval_overlays` + `ai_agt.confirmation_previews`):**
     `INTENT_RECEIVED` → (`REJECTED_TX0` | `PREPARED_AWAITING_HITL` [AES-256-GCM+AAD encrypted payload, OCC `expected_entity_version`, DB `CHECK (expires_at <= created_at + INTERVAL '300 seconds')`]) → (`EXPIRED` | `REJECTED_BY_HUMAN` | `INVALIDATED_POLICY_DRIFT` | `APPROVED_ISSUING_PROOF`) → (`REJECTED_APPROVER_AUTHZ` | `COMMITTING_TX1` [zero network/file I/O]) → (`CONFLICT_OCC_DRIFT` [`409`] | `CONFLICT_IN_PROGRESS` [`409`] | `COMMITTED_AT1_CACHED` [24h replay] | `FAILED_TERMINAL`).
   - **Idempotency (`at1:`) & RFC 8785 JCS Fingerprint (`sha-256:<64 hex>`):**
     - Caller supplies `at1:` `IdempotencyKey` (`^at1:[A-Za-z0-9_-]{8,128}$` in `_meta["dev.agentools/action"]["idempotency_key"]`).
     - Server canonicalizes `(canonical_name, contract_hash, company_id, initiator_actor_id, initiator_active_role_id, demasked_args)` via **RFC 8785 JCS** (UTF-16 key sort, zero whitespace, zero float, rejecting lone surrogates `U+DEAD` and BOM) into `args_fingerprint` (`^sha-256:[0-9a-f]{64}$`).
     - Commit acquires transaction-scoped **`pg_try_advisory_xact_lock(hashtextextended(lock_key, 0))`** (PgBouncer-safe; busy → HTTP `409 command_in_progress`), verifies `expected_entity_version` via conditional `UPDATE ... WHERE id=$1 AND version=$expected` (0 rows → rollback + `409`/`isError:true OCC_VERSION_DRIFT`), caches commit outcome for 24h (`{replayed: true}` on identical retry; mutated args → `403 confirmation_args_mismatch`).
4. **Cross-User Approval Without Privilege Escalation:**
   - When `approver_actor_id !== initiator_actor_id`, `ConfirmationAuthorizer` requires: (a) approver holds the exact `required_domain_capability` in `approver_active_role_id` within matching `company_id` `ltree` scope; AND (b) approver holds `ai.hitl.approve_delegated`.
   - Execution context via `ApprovedCommandContextResolver` / `CommitAuthorizer` runs strictly under **`InitiatorActiveRole ∩ ApproverActiveRole ∩ AgentRole ∩ Tariff ∩ ResourceACL`** (preventing a junior initiator from borrowing a director's higher privileges). For editing another user's Vaulter document, `vaulter.prepare_patch` routes through `v_document_suggestions` tracked changes.
5. **Role Switch & `policy_epoch` Drift Fencing:**
   - `POST /api/v1/auth/switch-role` or any `policy_epoch`/`tariff_epoch` bump synchronously revokes pending `ai_hitl_approval_overlays` and `v_ai_run_delegations`, writes `source_fences` + `source_invalidation_receipts`, returns HTTP `409 context_role_switched` on internal threads (forcing an isolated thread fork), `403 invalidated_policy_drift` on stale approvals, and HTTP `403` / JSON-RPC `-32602` (`ROLE_OR_POLICY_EPOCH_DRIFT`) on stateless MCP calls.

#### Real-Code Verification / Constraints
- Verified in `~/projects/edufy/.private/agentools-platform`: real `IdempotencyKey` (`^at1:[A-Za-z0-9_-]{8,128}$`) is caller-generated, whereas JCS argument digest is `ArgumentsFingerprint` (`^sha-256:[0-9a-f]{64}$` — hyphenated `sha-256:`, NOT `at1:<b64url>`). `ai.ai_hitl_approval_overlays` stores both `at1_idempotency_key` and `args_fingerprint` in separate validated columns.
- Verified in `0009_confirmation.sql`: `confirmation_proofs.channel` `CHECK` currently allows only `('ui','voice')`, blocking `'api'` and `'mcp'`. Resolved in **`PR-AGT-4`** (`P0.5`).
- Verified SQL regex typo in earlier draft (`!~ '\'`) corrected to `required_domain_capability !~ '\*'`.

#### Rejected Alternatives
- **MCP MRTR `elicitation/create` for HITL Commits:** Designed for missing parameter collection; lacks audit-bound 2-phase commit, OCC fencing, and cross-user capability intersection.
- **Executing Commit Under Approver's Active Role:** Enables vertical privilege escalation via approval social engineering.
- **Session-Level `pg_advisory_lock`:** Unsafe under PgBouncer `pool_mode = transaction` (leaks locks across pooled clients).

#### Affected Cells & Phases
- **Cells:** `apps/ai-gateway` (`ConfirmationGate`, `BoundaryGuard`), `apps/crm-core` (`switch-role` epoch hook, `actor_type === 'ai_agent'` egress suppression filter), `apps/office-files` (`ApprovedCommandContextResolver`, `v_document_suggestions`).
- **Phases & Tasks:** `Phase 00` (`P0.5`), `Phase 03` (`P3.4`, `P3.5`), `Phase 04` (`P4.6`), `Phase 07` (`P7.3`, `P7.4`).

---

## ADR-056: 4-Layer Anti-Prompt-Injection Defense and Mandatory 152-FZ `ai.ai_pii_map` Masking Gateway

#### Status
Accepted (Frozen for `Phase 07` — Mandatory Compliance & Security Release Gate)

#### Context
Enterprise CRM agents process adversarial untrusted content (client emails, PDFs with white-on-white instructions, Excel formulas, external chats) alongside Russian Personal Data governed by 152-ФЗ, 23-ФЗ (RF data localization), 420-ФЗ (turnover fines up to 1–3% / 500M RUB), 421-ФЗ (Art. 272.1 UK RF), and RKN Order #140 (eff. `2025-09-01`, requiring physical separation of raw and anonymized data plus anonymization audit logs). Probabilistic prompt-injection classifiers alone fail against paraphrasing and zero-click exfiltration (EchoLeak CVE-2025-32711), and unmasked prompts sent to foreign LLMs violate RF law.

#### Decision
1. **4-Layer Deterministic Anti-Prompt-Injection Defense (Outside the Probabilistic LLM):**
   - **Layer 1 — Ingest Sanitization & Hidden-Channel Detection:** `knowkit-worker` and `agenthub-ingest` (sandboxed in `bwrap`) execute PhantomLint render-vs-text-layer verification on PDFs (stripping white-on-white, zero-alpha, `<3pt`, off-page text, PDF annotations/JS/metadata, stamping `taint_flags = ['hidden_text_detected']`), ECMA-376 stripping on DOCX/XLSX (hidden sheets/rows/cols/comments/tracked-changes; separating formulas from evaluated values via `calamine`/`quick-xml`), and HTML/Chatom sanitization (stripping HTML comments, `display:none`, zero-width `U+200B..U+200F`, BiDi overrides `U+202A..U+202E`, Unicode Tags `U+E0000..U+E007F`).
   - **Layer 2 — Structural Isolation & Spotlighting:** Untrusted content enters strictly via AgenTools `Phase::ContextData` (never concatenated into system directives), wrapped in an XML-escaped per-request cryptographic nonce envelope `<untrusted_context nonce="..." source="..." integrity="U_EXTERNAL_UNTRUSTED">` with auxiliary Datamarking.
   - **Layer 3 — FIDES Information-Flow Control (IFC) Taint Latch & Quarantined LLM:** Product lattice `(Integrity, Confidentiality)` with `T_SYSTEM ⊑ T_USER_DIRECT ⊑ U_INTERNAL_CONTENT ⊑ U_EXTERNAL_UNTRUSTED`. Reading any untrusted chunk monotonically latches `ai.ai_agent_runs_overlay.taint_integrity_level` (and `ai.ai_taint_sessions`). `BoundaryGuard` enforces FIDES **P-T (Trusted-Action)** and **P-F (Permitted-Flow)**: `external_egress` or `mutate_irreversible` outside initial Plan-Then-Execute `trusted_intent_classes` → deterministic `403 tainted_control_flow_denied`; inside trusted intent → forced 2-phase HITL + red provenance banner + P-F recipient validation (blocking exfiltration to addresses extracted from untrusted content). Batch email/PDF extraction runs on a **Quarantined tool-less LLM** (`tools: []`, strict JSON schema, CaMeL/Map-Reduce pattern) writing structured outputs to `payload_refs`.
   - **Layer 4 — EchoLeak Output Sanitizer & External MCP Supply-Chain Pinning:** `DisclosurePolicy` + streaming Output Sanitizer strips all inline/reference Markdown images (`![alt](https://example.invalid/pixel.png)`, `![alt][ref]`), external URLs with arbitrary query strings, and `<img/iframe/link>` HTML tags; only opaque internal `artifact-ref v2` tokens pass (strict CSP, zero URL unfurling). External MCP connectors pin RFC 8785 JCS SHA-256 of `(name, description, inputSchema)`; hash drift auto-quarantines the tool until manual security review.
2. **Mandatory 152-ФЗ `ai.ai_pii_map` Masking Gateway & RU LLM Routing:**
   - Implemented as a non-bypassable fail-closed decorator on `LlmPort` for ALL interactive and autonomous agent calls.
   - **Storage Isolation (RKN Order #140):** `ai.ai_pii_map` resides **exclusively** inside RF Tenant DB `acc_<hex>` (`ENABLE + FORCE RLS`, AES-256-GCM+AAD `account_id|company_id|scope_id|placeholder_key|kms_key_version`, default TTL `30d`, DB CHECK `<= 90d`). Raw PII is never written to `flexcrm_control`, Redis, AgentHub, LLM logs, or OTel spans (`OtelSpanProcessor` and Monolog scrub `pii_raw`/`demasked`/`plaintext` + regex guard).
   - **Session Unlinkability & Art. 21 Erasure:** Per-session `session_blind_hmac = HKDF(tenant_pii_hmac_key, scope_id)` defeats cross-session correlation at providers. `subject_erasure_hmac = HMAC-SHA256(tenant_erasure_key, category || ':' || canonical_norm)` + `(source_entity_type, source_entity_id)` enables instant 152-ФЗ Art. 21 erasure.
   - **3-Stage Hybrid Detection:**
     1. *CRM/Org Structured Seeding (PHP):* ACL-scoped `crm_contacts`, `org_users`, and deal participants inflected across all 6 Russian grammatical cases + initials via `wapmorgan/morphos` into an Aho-Corasick trie.
     2. *Deterministic Checksum Validators (PHP):* INN-12 (FL/IP, dual-weight checksum; INN-10 legal entities NOT masked), SNILS (`>001-001-998`, `mod 101`), RF Passport (10 digits + contextual anchor), PAN (Luhn), FL bank accounts (`40817`/`40820`/`42301`), phones, emails.
     3. *Local RF CPU NER + Morphology Sidecar:* Offline `Natasha`/`slovnet` + `pymorphy3` (zero egress) lemmatizing Russian FIO to nominative so all cases/initials map to one slot (`p042`); `ООО`/`АО`/`ПАО` remain unmasked.
   - **RU LLM Routing Policy:** Whenever `egress_pii_mode = 'rf_local_only'` OR when `ai_pii_map` is non-empty under tenant sovereign-routing policy (default for regulated RF accounts with detected personal data), requests route **strictly to RF-hosted LLM endpoints**; masked cross-border egress (`masked_egress`) is allowed only when explicitly opted in by the account AND verified 100% masked with zero residual PII regex hits.
   - **48B Placeholder Contract & Streaming Demasker:** ASCII `<= 48B`: `[[PII:<TYPE>:<SLOT>(:<CASE>)?]]` (`^\[\[PII:[A-Z_]{2,16}:[a-z][0-9]{3,6}(?::[a-z]{3,5})?\]\]$`). `StreamingPiiDemasker` FSM holds a `<= 48B` lookahead buffer handling 1-byte chunk splits, nested `[[[[PII:...]]]]`, forged/unknown tokens (drops 1 byte, never probes other sessions), and `morphos` inflection synthesis. `PiiToolArgumentDemasker` demasks tool args strictly within `(company_id, session_id)` (unknown token → `400 unknown_pii_placeholder`), computes JCS `args_fingerprint` on demasked values, and masks tool outputs via `maskStructured()`.

#### Real-Code Verification / Constraints
- Verified in `~/projects/edufy/.private/agentools-platform`: `Plugins/Phase.php` contains ONLY `Phase::ContextData` and `Phase::CheckedDisclosure` (no `Phase::SystemPolicy`). `PR-AGT-4` (`P0.5`) adds `IntegrityLevel` metadata directly onto `Phase::ContextData`.
- Verified `DisclosurePolicy`: enforces `($sensitive && $mode !== DisclosureMode::Buffered)`. Masking PII **before** LLM/disclosure ensures live streams contain only safe placeholders until `StreamingPiiDemasker` restores authorized PII on the trusted tenant edge.
- Blocking CI gates `indirect-injection-adversarial-harness` (0% unauthorized `external_egress`/`mutate_irreversible`, 0% EchoLeak URL/image leaks) and `pii-152fz-leak-and-sse-fuzzer` (500 Russian FIO × 6 cases, 1–100B chunk fuzzing, 0 raw PII in logs/OTel).

#### Rejected Alternatives
- **Disabling PII Masking for Autonomous Agents (Salesforce Agentforce Pattern):** Direct violation of 152-ФЗ / 420-ФЗ / RKN Order #140.
- **Probabilistic XPIA Classifiers or Spotlighting Alone:** Consistently bypassed by paraphrasing and EchoLeak reference-style Markdown exfiltration.
- **Storing `ai_pii_map` in Control Plane DB or Shared Redis:** Breaks single-tenant physical isolation and RKN Order #140 separation guarantees.

#### Affected Cells & Phases
- **Cells:** `apps/ai-gateway` (masker, FIDES guard, sanitizer), `apps/office-files` (PhantomLint/Docling ingest), `apps/comms-social` (Chatom/Feed strict CSP, zero unfurling, `U_INTERNAL_CONTENT` tagging).
- **Phases & Tasks:** `Phase 00` (`P0.5`), `Phase 07` (`P7.1`, `P7.3`, `P7.4`, `P7.6`).

---

## ADR-057: Isolated AI Schemas and `AgenTools` L13 Upgrade With CSPRNG Run Delegations

#### Status
Accepted (Frozen for `Phase 00` / `Phase 07`)

#### Context
Direct source verification of `agentools-platform` (`agentools-postgres`) and `knowkit` (`knowkit/core`) revealed a critical silent DDL collision: **both** packages create unprefixed tables named `outbox` and `inbox`, with incompatible primary key types (`text` in AgenTools vs `kk_ulid` `char(26)` in KnowKit). Furthermore, `agentools/platform-laravel` targets Laravel `^12.0`, ships a leaked Edufy host file (`Host/EducationApi.php`), and only ships `Anthropic\Transport`. Meanwhile, asynchronous office/agent runs (`vaulter-ai` `ResumeOfficeRun`) need bounded, revocable user delegation without storing raw auth tokens inside `v_ai_run_inputs`.

#### Decision
1. **4 Isolated AI Schemas Inside Each Tenant DB (`acc_<hex>`):**
   - Physically segregate AI tables into four dedicated schemas owned by `ai_gateway_owner` (`migrator`: `ai_gateway_migrator`; runtime/worker: `ai_gateway_runtime` / `ai_gateway_worker` `NOBYPASSRLS`), eliminating the `outbox`/`inbox` collision and enabling independent schema evolution:
     - **`ai`:** Host overlays (UUIDv7 PKs, `ENABLE + FORCE RLS` via unified `flexcrm.*` GUCs): `ai_pii_map`, `ai_rag_source_bindings`, `ai_catalog_mounts`, `v_ai_run_delegations`, `ai_agent_definitions_overlay`, `ai_agent_runs_overlay`, `ai_llm_dispatch_guards`, `ai_hitl_approval_overlays`, `ai_stream_events`, `ai_tool_policies`, `ai_taint_sessions`, `ai_tool_dedupe`.
     - **`ai_agt`:** `agentools/platform-postgres` (40+ unprefixed `text`-PK tables: `agentools_events`, `confirmation_previews`, `confirmation_proofs`, `confirmation_consumed_tokens`, `action_submissions`, `source_fences`, `source_invalidation_receipts`, `source_tombstones`, `payload_refs`, `outbox`, `inbox`), protected by host `ENABLE + FORCE RLS` mapping `tenant_id` to `flexcrm.company_id`.
     - **`ai_knk`:** `knowkit/core` + `knowkit/pgvector` + `knowkit/answer` (64 unprefixed `kk_ulid` `char(26)` tables including `lexical_documents`, `vector_documents_halfvec`, `vector_documents_binary`, `resolution_artifacts`, `tombstones`, `outbox`, `inbox`), protected by host `ENABLE + FORCE RLS`.
     - **`ai_pxm`:** 32 `pxm_*` tables (`axiomasoft/proxyma-core`) scoped by `tenant_key = <account_id>:<company_id>` for same-DB transactional joint claims (see [ADR-060](#adr-060-agenthub-rust-sidecar-and-proxyma-governed-outbound-egress)).
   - All migrations live under standard Laravel PHP `database/migrations/` with `packman.schema.auto_load_migrations = false` (`S21` gate).
2. **`AgenTools` Laravel 13 Upgrade & Neutralization (`PR-AGT-1..4` in `P0.5`):**
   - Bump `agentools/platform-laravel` to `laravel/framework: ^12.0 || ^13.0` (cells run `^13.44`) and PHP `>=8.4 <8.7`; delete Edufy artifact `packages/agentools-laravel/src/Host/EducationApi.php` and `dev-main` constraint in `agentools-testing`.
   - Implement `OpenAiCompatibleTransport` in `agentools-model-adapter` against `AgenToolsPlatform\Core\Models\ModelTransport` for OpenAI, AgentHub, and RF self-hosted models while preserving native `Anthropic\Transport` for Claude Prompt Caching.
3. **Bounded CSPRNG Async Run Delegations (`ai.v_ai_run_delegations <= 900s`):**
   - Raw user bearer tokens MUST NEVER be stored in `files.v_ai_run_inputs` (`encrypted_request`) or `v_ai_runs`.
   - Generate a 256-bit secret strictly via `random_bytes(32)` (**never `uuidv7()`**, which exposes timestamp and provides only 62 random bits); store `secret_sha256` (`bytea(32)`) alongside `(run_id, run_kind, actor_id, identity_id, active_role_id, policy_epoch, tariff_epoch, allowed_tool_scope_hash, max_uses 1..16)` with DB `CHECK (expires_at > created_at AND expires_at <= created_at + INTERVAL '900 seconds')`.
   - Raw secret travels exclusively inside the encrypted Redis job envelope. Worker acquires `SELECT ... FOR UPDATE` in Tx0, validates `hash_equals`, `revoked_at IS NULL`, `expires_at > now()`, `uses_count < max_uses`, and live `policy_epoch`/`tariff_epoch`. Expiry NEVER auto-renews: run transitions to `waiting_user_reauth_delegation` and notifies the client over **Laravel Reverb / Redis Streams** (with durable `ai.ai_stream_events` HTTP cursor fallback `?after_seq=N`; Centrifugo `>= 6.9` remains a trigger-gated seam only if raw HTTP SSE exceeds `> 200` concurrent non-WS clients).

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/vaulter-ai`: `OfficeCoreSchema.php:351-361` confirms `v_ai_dispatches` lacks `company_id`/`tenant_id` (joined via `v_ai_owner_routes(proposal_id)` until `PR-VAI-3` adds `company_id` + `RunDelegationStoreInterface`). `ChatEventWakeup::notify()` currently invokes `SELECT pg_notify()` even when an external bus is configured and `subscribe()` blocks an FPM worker — `PR-VAI-4` (`P0.4`) suppresses `pg_notify` (incompatible with PgBouncer transaction pooling) and routes live updates via Redis Streams / Laravel Reverb.
- Verified in `~/projects/packages/vaulter/packages/core`: `VaulterPluginActivationGate` is process-global and replaced with a per-tenant resolver in `P0.4`.
- All host RLS policies in `ai`, `ai_agt`, `ai_knk` follow the unified `TenantSqlTransaction` `flexcrm.*` GUC pattern (superseding draft `app.company_id` naming).

#### Rejected Alternatives
- **Single Flat `ai` Schema for Host + AgenTools + KnowKit:** Immediately fails DDL migration due to duplicate `outbox` and `inbox` table names and incompatible ID types.
- **Using `uuidv7()` as Delegation Secret or Auto-Renewing Expired Delegations:** Weak entropy (`62` bits) and silent privilege persistence after role/epoch changes.
- **Holding PHP-FPM Workers Open for 25s SSE + PG `LISTEN/NOTIFY`:** Exhausts FPM worker pools and breaks silently behind PgBouncer transaction pooling.

#### Affected Cells & Phases
- **Cells:** `apps/ai-gateway` (4 schemas, AgenTools runtime), `apps/office-files` (`vaulter-ai` delegation & wakeup), `apps/comms-social` (Laravel Reverb push).
- **Phases & Tasks:** `Phase 00` (`P0.4`, `P0.5`), `Phase 07` (`P7.1`, `P7.5`).

---

## ADR-058: Grounded Multi-Resolution RAG, Persistent `pgvector` HNSW, 3-Stage Live ACL, and Fair-Queued OCR

#### Status
Accepted (Frozen for `Phase 00` / `Phase 07` / `Phase 09`)

#### Context
Enterprise RAG in FlexCRM must search tenant Vaulter Office files, contracts, Chatom threads, and shared normative catalogs (СНиП/ГОСТ/ГЭСН/421/пр) without leaking documents after an ACL revocation or suffering vector index RAM exhaustion. Source-code verification of `knowkit/pgvector` uncovered a severe production blocker: `PdoVectorSearch.php` lacks persistent HNSW indexes, executes a full exact scan first, and runs `CREATE TEMP TABLE` + runtime `CREATE INDEX USING hnsw` on every query. Additionally, `knowkit` `catalog_mounts` enforces a same-DB foreign key that cannot span `acc_<hex>` → `flexcrm_catalogs`, `DiscloseEvidenceTool` checks ACLs at KB level rather than source level, and KnowKit's observed Docling benchmark measured `19.08s p50/page` (`capacity-observed.v1.json`, `6.4×` slower than illustrative `3s/page` estimates).

#### Decision
1. **Strict Engine Boundaries:**
   - Transactional CRM/Tasks data (amounts, stages, balances) → live PG 19 SQL/FTS via `crm.*`/`tsk.*` (NEVER indexed into vector RAG).
   - Live editable Vaulter rich-text → `vaulter-ai` `files.v_ai_text_blocks` (GIN simple, `900s` `read_token`).
   - Binary/Office files (PDF/scans/DOCX/XLSX/MD), contracts, transcripts, Chatom threads → `ai_knk` (`KnowKit` R0/R1/R2 multi-resolution distillation + `lexical_documents` GIN + `@@ATOM_N@@` citations).
   - Shared normative catalogs (СНиП/ГОСТ/ГЭСН/421/пр) → central read-only DB `flexcrm_catalogs` (schema `knk_cat`, zero PII, RO role `catalog_ro_runtime`).
2. **Persistent Fixed-Dimension `pgvector` HNSW & PG 19 Iterative Scan (`PR-KNK-3`):**
   - Eliminate per-query temp-table HNSW builds in `knowkit/pgvector` and deploy persistent fixed-dimension HNSW indexes (`m=16, ef_construction=64`, extension in `ext` schema):
     - Standard tenant DBs (`<= 500k` chunks): **`ext.halfvec(1024)`** (`ext.halfvec_cosine_ops`, `2,324B/pair`, 3 tuples/8KB page, `0.27 GiB/100k`, `2.72 GiB/1M` — `2.82×` smaller than `f32`).
     - Large tenants (`> 500k` chunks) & central `flexcrm_catalogs` (`5M+` chunks): **`bit(1024)`** (`binary_quantize`, `ext.bit_hamming_ops`, `404B/pair`, 20 tuples/page, `0.41 GiB/1M`, `2.04 GiB/5M`) + `halfvec(1024)` top-100 rescore.
   - Every ANN query runs with `SET LOCAL hnsw.iterative_scan = 'relaxed_order'`, `hnsw.max_scan_tuples = 20000`, `hnsw.scan_mem_multiplier = 2`. PG 19 tables configure `default_toast_compression = lz4`, `autovacuum_parallel_workers = 4`, leaf-only `REPACK (CONCURRENTLY)` (requires PK + `max_repack_replication_slots`), and `pg_plan_advice`/`pg_stash_advice` to prevent `ef_search` sequential-scan cliffs (`2.5ms → 365ms`).
3. **3-Stage Hybrid Real-Time ACL Trimming (Zero Permission Lag, Zero Existence Oracle):**
   - **Stage 1 (SQL Pre-Filter + RLS + Iterative Scan):** Join `ai.ai_rag_source_bindings` (`knowkit_revision_id char(26)` `kk_ulid` → `company_id, drive_id, folder_ltree, org_scope_ltree, source_system, source_entity_id, acl_epoch, taint_level`) under `ENABLE + FORCE RLS` + `hnsw.iterative_scan = 'relaxed_order'`, retrieving `K_raw = min(K * 4, 80)`.
   - **Stage 2 (Pre-Rerank Online Batch ACL Check, `L2-29`):** Before reranker or LLM sees any snippet, execute live **`Vaulter\Drive\Access\AccessResolver::evaluateMany($actor, $nodes)`** (checking `Ability::View`) + **`AzGuard\Contracts\Panels\PanelAccess::decideMany($requests)`** for `(actor_id, active_role_id, company_id)` via `BatchAclFilterInterface` (`PR-KNK-4`), silently dropping revoked/tombstoned chunks without exposing hidden match counts.
   - **Stage 3 (JIT Citation Disclosure Re-Check):** `DiscloseEvidenceTool` re-checks live per-source `AccessResolver` + `tombstones` immediately prior to emitting `@@ATOM_N@@` in `agentools.ai-citation v3`, logging `source_invalidation_receipts` on revocation.
4. **Host-Owned Cross-DB `ai.ai_catalog_mounts`:**
   - Replace KnowKit's same-DB FK `catalog_mounts` with tenant-local `ai.ai_catalog_mounts` (`catalog_code`, `remote_catalog_tenant_ulid`, `remote_catalog_kb_ulid`, `pinned_snapshot_ulid`, `manifest_digest`, `tariff_feature_key`, `max_disclosure_mode`). `FederatedRagRetriever` verifies Tariffler entitlement, dispatches PII-stripped query vectors/terms to `flexcrm_catalogs` under `catalog_ro_runtime`, merges via RRF, and tags chunks `CURATED_CATALOG_RO`.
5. **Fair-Queued Docling OCR (`<= 2` Workers/Account):**
   - Split Redis queues into `rag-ingest-fast` (text/MD/DOCX) and `rag-ingest-ocr` (scanned PDFs) governed by a Redis token bucket capping **`<= 2` concurrent OCR workers per account**.
   - Enforce hard ingestion caps: `max_file_size = 20_971_520` (20 MiB), `max_num_pages = 100` (`>100p` routed to `rag-ingest-bulk`), `images_scale = 1.0` (200 DPI cap), cgroup `2.0 GiB` RSS/worker.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/knowkit`: `001_pgvector_schema.sql` lacks persistent HNSW indexes; `PdoVectorSearch.php` runs exact scan + temp HNSW build (`PR-KNK-3` mandatory blocker). `002_layers_artifacts_graph.sql` enforces same-DB FK on `catalog_mounts`. `DiscloseEvidenceTool` checks KB-level ACL only (`PR-KNK-4`).
- **Capacity Calibration Constraint:** KnowKit's real `capacity-observed.v1.json` measured Docling 2.148.0 at **`19.08s p50/page`** (`0.0525 p/s`, `959 MiB` peak RSS), and `largePrefilter` (4,096 sources) took `17.19s`. OCR worker pool sizing and SLAs MUST calibrate to `~19s/page` (or warm persistent worker amortization), never illustrative `3s/page` assumptions.
- Blocking CI gates `realtime-acl-revocation-test` and `pgvector-explain-and-constraints-gate` verify `EXPLAIN (ANALYZE, BUFFERS)` HNSW `Index Scan` and immediate zero-leak revocation.

#### Rejected Alternatives
- **Pure Pre-Filtering Without Live Batch/JIT Checks:** Creates a permission-lag window where recently revoked confidential files leak into LLM answers.
- **Pure Post-Filtering Without `hnsw.iterative_scan`:** Produces silent empty top-K results when a user has access to a narrow folder slice.
- **`vector(1536)` `float32` Indexes:** `6,420B/pair`, 1 tuple/8KB page (`7.67 GiB/1M`), forcing premature RAM eviction and `365ms+` sequential-scan cliffs.
- **Duplicating СНиП/ГОСТ/ГЭСН Vectors Into Every Tenant DB:** Multiplies storage and re-indexing cost across 500–5,000 tenant databases.

#### Affected Cells & Phases
- **Cells:** `apps/ai-gateway` (`ai_knk`, `FederatedRagRetriever`, OCR workers), `apps/office-files` (`AccessResolver`, `v_outbox` ingest), `flexcrm_catalogs` (central RO DB).
- **Phases & Tasks:** `Phase 00` (`P0.5`), `Phase 07` (`P7.5`, `P7.6`), `Phase 09` (`P9.5`).

---

## ADR-059: `ControLLM` Standalone AI Metering and Wire v2 Split-Phase CAS Dispatch

#### Status
Accepted (Frozen for `Phase 00` / `Phase 07` / `Phase 08`)

#### Context
AI inference incurs variable external token costs with mid-flight network drop risk, retry double-spend hazards, and regulatory/commercial requirements for zero hidden auto-upgrades and exact integer accounting. Placing network I/O inside `DB::transaction()` exhausts PgBouncer pools, while trusting a retried reservation response (`replayed: true`) causes duplicate paid LLM dispatches.

#### Decision
1. **Standalone `axiomasoft/controllm` Package in `flexcrm_control.ai_metering`:**
   - Bootstrap `axiomasoft/controllm` as a standalone product-neutral repo (`P0.7`, `base_sha: null`, PHP `^8.6`, zero legacy strings) and deploy its schema `ai_metering` in `flexcrm_control` (`cp_owner` / `cp_runtime`):
     - `cllm_rate_cards`: PureEdDSA **Ed25519**-signed `RateCardSnapshot` (zero HMAC) with PG `EXCLUDE USING gist` on `tstzrange(valid_from, valid_until, '[)')` preventing overlapping active pricing windows.
     - `cllm_metering_records`: **15-state PG ledger** (`reserve_pending`, `reserve_denied`, `reserved`, `dispatching`, `settle_pending`, `overdraft_pending`, `release_pending`, `refund_pending`, `settled`, `settled_conservative`, `reconciled_overdraft`, `unknown`, `abandoned_unknown`, `platform_absorbed`, `released`) guarded by `BEFORE UPDATE` trigger `cllm_metering_records_enforce_transitions()` (terminal states immutable; `platform_absorbed` reachable strictly from `unknown | abandoned_unknown`).
     - `cllm_external_effect_intents` (distinct `external_{reserve,dispatch,capture,overdraft,release,refund}_key`), `cllm_policy_accounts` (`UnknownPolicyGuard` locked `FOR UPDATE`, `lock_timeout = 2s`), and `cp_ai_budget_routes`.
   - **Zero-Float Math:** All calculations use `ext-bcmath` / `brick/math ^1.0` (`billable_credits_minor NUMERIC(38,0)`, COGS `NUMERIC(30,8)`, preflight caps `<= 10^15` micros and `<= 10^28` credit minor).
2. **`OutputClampingCalculator` & Zero Hidden Auto-Upgrades:**
   - Before reservation, `OutputClampingCalculator` clamps `visible_tokens + reasoning_tokens <= hardMax` against the signed `RateCardSnapshot` and per-agent `max_credits_per_run` (`NUMERIC(38,0)`). Exhausted grants halt with RFC 9457 `402 ai-credits-exhausted` unless explicit `trf_consents` overdraft is enabled (never silent tier upgrades).
3. **Wire v2 Split-Phase & Mandatory Double-Spend CAS Guard (Zero I/O Inside DB TX):**
   1. `budget_preview` → `reserve_v2` (following Tariffler `PR-7` split-phase + `D6` total physical lock order) → `cllm_metering_records(state = 'reserved')`.
   2. `authorize_dispatch(reservation_id, attempt_key)` → returns `{dispatch_authorized: bool, replayed: bool}`.
   3. **Mandatory 3-Part Paid-Call Guard (`L3-35`):** Strictly BEFORE acquiring the local CAS or initiating ANY physical paid provider call, assert **`$result->dispatchAuthorized === true`** FIRST, and enforce all three conjunctive predicates: **`$result->dispatchAuthorized === true && $result->replayed === false && $localCasAcquired === true`**, where `$localCasAcquired` is atomic tenant PG CAS on `ai.ai_llm_dispatch_guards` (`UPDATE ... SET dispatch_state = 'dispatching' WHERE company_id = $1 AND reservation_id = $2 AND attempt_key = $3 AND dispatch_state = 'authorized'`, `rowCount === 1`). Fresh denial (`$result->dispatchAuthorized === false`) immediately marks `dispatch_state = 'denied'` and aborts with strictly **`0` paid LLM calls** (`402 ai_credits_exhausted`); `$result->replayed === true` OR CAS `rowCount === 0` marks `'aborted_replayed'`, aborts paid LLM dispatch, and reconciles the existing intent.
   4. Stream masked prompt to LLM/AgentHub **strictly outside `DB::transaction()`** → write `ReceiptStore::persist()` (atomic filesystem `fsync` outside TX with `pinned_receipt_sha256`, `physical_call_id`, `dispatch_fence`) → call Wire v2 `capture_v2` or `record_overdraft_v2`.
   5. **Mid-Flight Crash / TCP Drop Recovery:** `SweepReservations` expires ONLY `held` reservations (never `dispatching`). Dropped calls mark `cllm_metering_records` and `ai.ai_llm_dispatch_guards` = `'unknown'`; an async reconciler queries AgentHub (`Idempotency-Key`) / provider API and executes idempotent `capture_v2` or `release_v2`.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/tariffler`: `UsageStore.php:68` throws `LogicException` if called inside an open TX (`outsideTransaction()`); `PR-7` (`P0.1`) adds `prepare*()`/`executePrepared*()` split-phase methods and `D6` total physical lock ordering (`advisory_xact_lock → reservations → pools/balances → grants → pool_bindings → sublimits → consent_windows → outbox`) tested under 20 concurrent connections with zero deadlocks.
- `apps/control-plane` outage behavior: paid LLM and `compute_metered` calls fail closed (`503 billing_unavailable`); read-only MCP continues within cached signed `EntitlementSnapshot` bounds.
- Blocking CI gate `controllm-cas-and-unknown-recovery-test` proves strictly **`0` paid LLM calls on fresh denial (`dispatch_authorized: false, replayed: false`)**, strictly **`1` LLM call under mocked `dispatch_authorized: true, replayed: true` retries**, and exact idempotent recovery from `unknown`.

#### Rejected Alternatives
- **Post-Hoc Usage Metering Without Pre-Reserve:** Exposes FlexCRM to unbounded concurrent credit-exhaustion bursts.
- **Dispatching LLM Calls Inside `DB::transaction()`:** Causes PgBouncer pool starvation and unbilled/double-billed provider calls on TX rollback.
- **Auto-Upgrading Customer Plans on Credit Exhaustion (HubSpot Breeze Pattern):** Unacceptable financial/legal surprise for RU B2B buyers.

#### Affected Cells & Phases
- **Cells:** `apps/control-plane` (`ai_metering`, `Tariffler` Wire v2), `apps/ai-gateway` (`ai.ai_llm_dispatch_guards`, `ReceiptStore`).
- **Phases & Tasks:** `Phase 00` (`P0.1`, `P0.7`), `Phase 07` (`P7.1`, `P7.7`), `Phase 08` (`P8.3` — BillableFeed relay, see [ADR-063](./08-billing-commerce-aifina.md#adr-063-tariffler-billablefeed-to-billium-usagefactv2-and-e2e-14-pre-psp-refund-freeze)).

---

## ADR-060: `AgentHub` Rust Sidecar and `Proxyma` Governed Outbound Egress

#### Status
Accepted (Frozen for `Phase 00` / `Phase 07` / `Phase 09`)

#### Context
FlexCRM requires two distinct infrastructure capabilities at the AI and external-integration boundary: (1) high-throughput stateless LLM inference routing and memory-safe sandboxed binary/estimate parsing (`calamine`, `quick-xml`, `docling-ocr`); and (2) governed, SSRF-hardened, rate-limited, circuit-broken outbound HTTP egress with atomic transactional joint claim and Russian GOST TLS mTLS support for external MCP connectors, webhooks, and construction EDO/expertiza gateways. Conflating long-lived streaming LLM SSE connections with buffered transactional HTTP egress causes socket timeouts, memory spikes, and connection starvation.

#### Decision
1. **`AgentHub` Rust Sidecar (Internal-Only Stateless Compute & Ingest Plane):**
   - Deploy `AgentHub` (Rust Edition 2024, Axum 0.8, SQLx 0.8, dedicated sidecar PG DB with 15 tables) strictly on the internal VPC network with **zero access** to FlexCRM tenant DBs, CRM RBAC, or raw unmasked PII. Legacy `/mcp` (`2025-03-26`) stays disabled externally.
   - **PAMWS Inference Routing:** Routes PII-masked prompts over `POST /v1/chat/completions`, `/v1/responses`, and `/v1/documents/analyze` using PAMWS (`w_7d=0.65`, `w_5h=0.35`, `urgency_cap=3.5`, `max_5h=0.94`, `max_7d=0.96`, `WarmWorkerRegistry` `300s` TTL, HTTP pricing fallback), authenticated via `Authorization: Bearer sk-agenthub-<key>.<secret>` (`TenantPrincipal`).
   - **Hardened Bubblewrap Sandbox (`PR-AH1` in `P0.5`):** Upgrade `BwrapProfile::Ingest` to enforce **`bwrap --unshare-all --new-session --cap-drop ALL --clearenv`** plus seccomp filter and disjoint read-only `/in` & writable `/staging` mounts for all `agenthub-ingest` parsing (`.xlsx/.xls/.xlsb/.gge/.xml/.pdf`).
   - **Idempotency & Tracing (`Idempotency-Key` + `traceparent`):** Every FlexCRM dispatch MUST pass `Idempotency-Key: <intent_id>` (deduplicated by `UNIQUE(tenant_id, idempotency_key)` in `execution_jobs`, cleanly reconciling server-generated UUIDv4 `execution_jobs.id` via `GET /v1/jobs/by-idempotency/{key}`) and propagate W3C `traceparent` into Rust `tracing` spans and `execution_jobs`.
2. **`Proxyma` Governed Outbound Egress (`ai_pxm.pxm_*` — Strictly Never for LLM SSE):**
   - Deploy `axiomasoft/proxyma-core` (32 `pxm_*` tables, Packman `0.1.2`, `auto_load_migrations = false`) into tenant schema **`ai_pxm`** inside `acc_<hex>`, scoped by `tenant_key = <account_id>:<company_id>`. Co-locating `ai_pxm` in `acc_<hex>` enables true single-DB atomic **Joint Claim** (`ClaimSend::claimSendLocked()` + `OwnerAuthority` + `SqlConnectionParticipant` + `CommitLatch`) with tenant `vert_construction.cns_external_submissions` and `ai.*` dispatch guards (see [ADR-070](./09-verticals-calendar-attendance.md#adr-070-421pr-smeta-pipeline-and-proxyma-external-egress-with-client-side-ukep)).
   - **Traffic Governance:** Dual microsecond GCRA (`reserve_debt`/`send_debt`) + UTC `pxm_quota_windows` + `429`/WAF-`403` cooldown (`Retry-After` clamped `1..86400s`, fallback `60s`), 4-scope Circuit Breaker (`pxm_route_health`, `pxm_route_target_health`, `pxm_target_health`, `pxm_profile_health`), `CredentialHolds` on `407`, and `ProbeCoordinator::claim()` single-flight half-open probes (`1..300s` lease).
   - **SSRF & GOST mTLS Hardening:** `DestinationPolicy` resolves DNS strictly outside `DB::transaction()`, enforces port allowlist `[80, 443]`, and blocks private/reserved/CGNAT/ULA/link-local/IPv4-mapped IPv6 ranges unless explicitly allowlisted in `$privateTargets`. `PhysicalHttpTransport` pins the resolved IP via `CURLOPT_CONNECT_TO` + `CURLOPT_RESOLVE`, sets `CURLOPT_FOLLOWLOCATION = false` (`MAXREDIRS = 0`), forbids `ProxyProtocol::Socks5h`, verifies CA bundle SHA-256 via `origin_bundles`/`proxy_bundles` (Russian Trusted Root CA), and adds client mTLS (`CURLOPT_PROXY_SSLCERT`/`CURLOPT_PROXY_SSLKEY` in `PR-PX1` / `P0.8`) for internal `gost-egress-gateway` (Nginx + CryptoPro CSP 5.0).
   - **Hard Prohibition — Never for LLM SSE:** `Proxyma`'s `PhysicalHttpTransport` is a buffered request/response cURL transport and is **strictly forbidden** for long-lived LLM SSE streaming calls. LLM streaming routes directly through native `Anthropic\Transport` / `OpenAiCompatibleTransport` / `AgentHub` PAMWS (protected by `ControLLM` CAS and client-facing Laravel Reverb / Redis Streams).

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/agenthub`: `pamws.rs` defaults match verbatim; `execution_jobs.id` is server-generated UUIDv4 (`DEFAULT gen_random_uuid()`) with `UNIQUE(tenant_id, idempotency_key)`; `bwrap_cmd.rs` currently omits `--unshare-all`, `--new-session`, and `--seccomp`; `crates/` currently lacks W3C `traceparent` propagation. Fixed in `P0.5` (`PR-AH1`).
- Verified in `~/projects/packages/proxyma`: `TlsOptions` ALREADY implements `origin_bundles` and `proxy_bundles` (`CURLOPT_CAINFO`/`CURLOPT_PROXY_CAINFO` + SHA-256), whereas `pinnedCertificateSha256` fails closed with `LogicException` (line 199) and proxy client mTLS (`CURLOPT_PROXY_SSLCERT/KEY`) is missing; `composer.json` pins `packman` `0.1.1` and `php: ^8.4`. Fixed in `P0.8` (`PR-PX1`: PHP `>=8.4 <8.7`, Packman `0.1.2`, PHPStan `^2.3`, mTLS cert options, optional `CURLOPT_PINNEDPUBLICKEY`).
- All SQL `OwnerAuthority` implementations MUST also implement `Proxyma\Contracts\Admission\SqlConnectionParticipant`.

#### Rejected Alternatives
- **Routing LLM Token SSE Streams Through Proxyma:** Buffered cURL execution breaks incremental token delivery, holds slots across multi-minute generations, and conflicts with `StreamingPiiDemasker`.
- **Direct Guzzle/cURL Calls Without Proxyma:** Exposes SSRF DNS-rebinding attacks, drops shared `429` cooldowns, and prevents atomic rollback on joint credit/submission reservation failure.
- **Running `agenthub-ingest` Without `--unshare-all --new-session`:** Leaves residual namespace/TIOCSTI escape surface when parsing untrusted client PDFs and Excel files.

#### Affected Cells & Phases
- **Cells:** `apps/ai-gateway` (`AgentHub` client, `ai_pxm` egress plane), `apps/crm-core` (`vert_construction` `ConstructionOwnerAuthority` via `ai_pxm`).
- **Phases & Tasks:** `Phase 00` (`P0.5`, `P0.8`), `Phase 07` (`P7.6`), `Phase 09` (`P9.4`, `P9.6`).
