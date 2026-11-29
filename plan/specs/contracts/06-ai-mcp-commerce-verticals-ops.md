# Contract Slice 06 — AI/MCP Gateway, ControLLM, KnowKit RAG, Commerce/Billing/AiFina, Calendar/Attendance & Verticals (`Construction` + `Proxyma`)

> **Owner Cells:** `apps/ai-gateway` (`McpHub`, `AgenTools`, `KnowKit`, `AgentHub`, `Proxyma`), `apps/control-plane` (`SaasBilling`, `AiMetering`, `Commerz Central`), `apps/crm-core` (`TenantCommerce`, `Calendar`, `Attendance`, `VerticalHost`, `Construction`)
> **Related Specs:** [S03 Hub](../S03-contracts-rest-wire-events-mcp.md) · [S01 AI/Commerce/Verticals DDL](../ddl/06-ai-commerce-verticals-ops.md) · [S02 AI/MCP & Vertical Flows](../flows/05-ai-mcp-hitl-rag-and-verticals.md) · [ADR-053..060](../../decisions/07-ai-mcp-rag-egress.md) · [ADR-061..066](../../decisions/08-billing-commerce-aifina.md) · [ADR-067..074](../../decisions/09-verticals-calendar-attendance.md).

---

## 1. Unified Stateless MCP Protocol (`apps/ai-gateway`, `knowkit/mcp-bridge`)

Sole canonical MCP host (`KnowKit\Bridge\Mcp\Server\StatelessMcpServer`; `corex-tools` `McpToolEndpoint` & `agenthub` `/mcp` disabled). Negotiates strictly **`2026-07-28`** (AAIF primary stateless protocol) and **`2025-11-25`** (12-month deprecation shim returning `Deprecation: true` & `Sunset` headers; stateless `initialize` shim; zero `Mcp-Session-Id`; `GET` SSE stream disabled; any retired interim draft revision fails closed `400 unsupported_mcp_protocol_version`). Uses unified risk enum **`read | compute_metered | mutate_reversible | mutate_irreversible | external_egress`** (`confirmation_ttl_seconds <= 300`, non-null domain capability, `idempotency_required: true` on all confirmed mutations — `L3-21`).

### 1.1 MCP HTTP Endpoints, Revision-by-Method Header Matrix (`L1-19`), MRTR, `cacheScope` & `server/discover`

- **Routes (`POST` only, `mcp-call` RateLimiter):**
  - `POST /mcp/v1`: Returns the **8 pinned non-deferred tools** (`ttlMs: 30000`, `cacheScope: "principal"`).
  - `POST /mcp/v1/readonly`: Strictly `read` risk-class subset (`cacheScope: "principal"`).
  - `POST /mcp/v1/toolset/{modules}`: Typed schemas for selected modules (`<= 25` tools hard cap, `cacheScope: "principal"`).
  - `POST /mcp/v1?mode=full_deferred`: Emits `defer_loading: true` on non-pinned tools for native deferred hosts (Anthropic `BP1` cache breakpoint strictly on last **non-deferred** tool).
- **Mandatory Headers & Revision-by-Method Parity Check (`L1-19`):**
  - `Authorization: Bearer <OAuth2.1_JWT | flx_pat_*>` (RFC 8693 `sub`/`act` delegation, RFC 8707 exact URL `aud`, RFC 9207 `iss`, or pinned Sanctum `api_key` PAT; zero token passthrough; failure → `401` + RFC 9728 `WWW-Authenticate`), allowlisted `Origin` (`403`), `Accept: application/json, text/event-stream`, `MCP-Protocol-Version: 2026-07-28 | 2025-11-25`, `FlexCrm-Deadline-Remaining-Ms`, `params._meta.traceparent`.
  - **Revision-by-Method Routing Headers (verified BEFORE AuthZ/routing; mismatch → HTTP `400 mcp_header_mismatch` / JSON-RPC `-32020`):**
    - **`2026-07-28` (Primary):** `Mcp-Method` is **required (`=== body.method`)** on ALL `POST` calls (`server/discover`, `tools/list`, `tools/call`, etc.); `Mcp-Name` is **required (`=== body.params.name`) strictly on `tools/call` ONLY** and MUST be omitted on `server/discover` and `tools/list`.
    - **`2025-11-25` (Legacy Shim):** Accepts legacy `initialize`, `notifications/initialized`, `tools/list`, and `tools/call` WITHOUT requiring `Mcp-Method`/`Mcp-Name` (if either header is provided, exact parity with the JSON-RPC body is still enforced).
- **MRTR & `cacheScope` Contract (`2026-07-28`):**
  - **Multi-Round Tool Result (MRTR):** Every tool response emits `resultType: "complete" | "input_required"`. `"complete"` denotes a finished read/execution; `"input_required"` denotes a stateless 2-phase HITL `ConfirmationGate` approval preview (`preview_id`, `expires_at`, `arguments_fingerprint`, `at1:` idempotency token) or structured elicitation.
  - **Cache Scope Taxonomy (`cacheScope`):** Closed enum **`global | tenant | principal | none`** (`global` = static server metadata / `server/discover`, `tenant` = plan/catalog descriptors, `principal` = Dual-Narrowed per-`(account_id, company_id, actor_id, active_role_id)` tool catalogs, `none` = dynamic/sensitive/HITL responses).
- **`server/discover` Response:**
  ```json
  {
    "resultType": "complete",
    "cacheScope": "global",
    "supportedProtocolVersions": ["2026-07-28", "2025-11-25"],
    "deprecatedProtocolVersions": {
      "2025-11-25": { "deprecationWindowMonths": 12, "replacement": "2026-07-28" }
    },
    "serverInfo": { "name": "flexcrm-mcp-hub", "version": "1.0.0" },
    "capabilities": {
      "tools": { "listChanged": false },
      "resources": { "subscribe": false },
      "extensions": {
        "ru.axioma.flexcrm/hitl-two-phase": { "version": "1.0", "ttlSeconds": 300, "mrtr": true },
        "ru.axioma.flexcrm/progressive-discovery": { "version": "1.0" }
      }
    }
  }
  ```

### 1.2 Eight Pinned Non-Deferred Tools & Progressive Discovery (`flex.*` & `kb.*`)

Every session starts with **exactly 8 deterministically sorted non-deferred tools** (3 meta-tools + 5 role-cohort read tools; remaining filtered tools load via append-only tail hydration with zero prompt-cache prefix mutation and zero existence leak of unpaid/unauthorized tools):

| # | Canonical Name | Wire Name | Role / Group | Guard & Behavior |
|---|---|---|---|---|
| 1 | `flex.discover_tools` | `flex_discover_tools` | Pinned Meta (All) | Searches strictly pre-filtered `Tariff ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole` catalog (`limit <= 5`) |
| 2 | `flex.describe_tool` | `flex_describe_tool` | Pinned Meta (All) | Returns full JSON Schema 2020-12 + `_meta["ru.axioma.flexcrm/contractHash"]` + `riskClass` |
| 3 | `flex.invoke_deferred` | `flex_invoke_deferred` | Pinned Meta (All) | Invokes hydrated tool by `wire_name` + `contract_hash` fencing; enforces identical Tx0 Dual-Narrowing & HITL |
| 4–8 | *5 Role-Core Read Tools* (e.g. Sales cohort: `crm.get_entity_summary`, `crm.get_timeline`, `crm.search_entities`, `kb.search_chunks`, `tasks.search_tasks`) | `crm_get_entity_summary`, `crm_get_timeline`, `crm_search_entities`, `kb_search_chunks`, `tasks_search_tasks` | Pinned Core (Per Role Cohort) | 0-RTT read access for top-5 daily tools; all outputs 152-FZ PII masked via tenant `ai.ai_pii_map` |

- **Knowledge / RAG MCP Tools (`kb.*` — 3 Read Tools):** `kb.search_chunks` (`kb_search_chunks` — 3-stage hybrid ACL + `SET LOCAL hnsw.iterative_scan = relaxed_order`), `kb.disclose_evidence` (`kb_disclose_evidence` — Stage 3 JIT live `AccessResolver` + tombstone re-check revealing `@@ATOM_N@@`), `kb.search_catalogs` (`kb_search_catalogs` — PII-stripped RO search against `flexcrm_catalogs` via host `ai.ai_catalog_mounts`).

### 1.3 2-Phase HITL `ConfirmationGate`, Sessions & Realtime Stream API (`/api/v1/ai/*`)

```mermaid
stateDiagram-v2
    [*] --> INTENT_RECEIVED
    INTENT_RECEIVED --> REJECTED_TX0: "Dual-Narrowing or FIDES deny"
    INTENT_RECEIVED --> PREPARED_AWAITING_HITL: "AES-256-GCM+AAD + OCC ver (TTL 300s)"
    PREPARED_AWAITING_HITL --> EXPIRED: "TTL > 300s"
    PREPARED_AWAITING_HITL --> REJECTED_BY_HUMAN
    PREPARED_AWAITING_HITL --> INVALIDATED_POLICY_DRIFT: "switch-role or epoch bump"
    PREPARED_AWAITING_HITL --> APPROVED_ISSUING_PROOF: "POST /ai/confirmations/{id}/approve"
    APPROVED_ISSUING_PROOF --> COMMITTING_TX1: "advisory xact lock + Initiator ∩ Approver"
    COMMITTING_TX1 --> CONFLICT_OCC_DRIFT: "HTTP 409"
    COMMITTING_TX1 --> COMMITTED_AT1_CACHED: "24h at1: + sha-256: replay"
```

- **REST Endpoints:**
  - `POST /api/v1/ai/confirmations/{previewId}/approve` & `/reject`: Verifies approver holds exact target domain capability (0 `ai.*` wildcard) + `ai.hitl.approve_delegated` if `approver != initiator`; commits under `InitiatorActiveRole ∩ ApproverActiveRole ∩ AgentRole ∩ Tariff ∩ ResourceACL` with caller `at1:` `IdempotencyKey` + `sha-256:<64hex>` JCS `ArgumentsFingerprint` (24h replay cache).
  - `POST /api/v1/ai/sessions/{id}/messages`: Dispatches AgenTools run (creates 256-bit `random_bytes(32)` `v_ai_run_delegations` secret, TTL `<= 900s`, zero user tokens in `v_ai_run_inputs`). Returns `run_id` + Reverb channel `private-acc.{account_hex}.ai.session.{session_id}` carrying **strictly masked PII tokens (`[[PII:...]]`, ZERO raw PII in Redis/Reverb per `#26` & `L3-05`; demasked strictly at authenticated delivery boundary after verifying live session + active role + delegation)** (or Centrifugo `>= 6.9` `/connection/uni_sse` JWT `TTL 300s` strictly if Trigger-Gated Seam activates at `> 200` concurrent non-WS HTTP SSE clients).
  - `GET /api/v1/ai/sessions/{id}/events?after_seq=N`: Durable HTTP cursor fallback over `ai_stream_events` (persists masked tokens only; demasks at authenticated response boundary).
  - `CRUD /api/v1/ai/agents`, `POST /api/v1/ai/agents/{id}/publish` (SoD DB `CHECK`: `publisher !== last_editor`), `GET /api/v1/ai/ledger/usage`, `GET /api/v1/ai/catalogs`.
- **Events (`ai.*`):** `ai.confirmation.{prepared,approved,rejected,expired}`, `ai.run.{started,completed,failed,waiting_reauth}`, `ai.tool.audited`, `ai.rag.{document_upserted,document_deleted}`, `ai.erasure.completed`, `ai.egress.circuit_opened`.

---

## 2. ControLLM Wire v2, AgentHub Sidecar & KnowKit Wire Contracts

### 2.1 `ControLLM` Wire v2 (`apps/ai-gateway` → `apps/control-plane`, `/internal/v1/ai-metering/*`, `txLevel === 0`)

All credits & limits use decimal strings (`NUMERIC(38,0)` / `NUMERIC(30,8)` — **0 `float`**). Ed25519 `RateCardSnapshot` + `OutputClampingCalculator`.

| Wire Endpoint (`POST /internal/v1/ai-metering/...`) | Contract & Double-Spend Invariant |
|---|---|
| `budget-preview` | Dry-run cost & grant availability check against `Tariffler` `FiniteGrants` + `trf_consents` |
| `reserve-v2` | Creates `cllm_metering_records(state='reserved')` under D6 lock order; returns `{reservation_id, clamped_max_output_tokens}` |
| `authorize-dispatch` | `{reservation_id, attempt_key}` → `{dispatch_authorized: bool, replayed: bool}`. **MANDATORY 3-PART GUARD (`L3-35`):** Caller MUST assert **`dispatch_authorized === true && replayed === false && localCasAcquired === true`** (bound to `(reservation_id, attempt_key)` on `ai.ai_llm_dispatch_guards (authorized -> dispatching)`, `rowCount === 1`) before ANY paid LLM/AgentHub call! Fresh denial (`dispatch_authorized === false`) aborts immediately with **0 paid provider calls** (`402 ai_credits_exhausted`). |
| `capture-v2` / `record-overdraft-v2` | Finalizes actual token usage after `ReceiptStore::persist()` (`fsync` outside TX); emits `metering.credits.{threshold_80,threshold_95,exhausted}` |
| `release-v2` / `refund-v2` / `renew-v2` / `status-v2` | Releases unused holds (sweeper releases ONLY `held`, never `dispatching`); reconciles `unknown` mid-flight drops; `refund-v2` respects `trf_grant_freezes` (E2E-14) |

### 2.2 `AgentHub` Rust Sidecar HTTP & `KnowKit` Internal Wire

- **`AgentHub` HTTP (Internal VPC, 152-ФЗ PII-masked payloads only, `Authorization: Bearer sk-agenthub-<key>.<secret>`, `Idempotency-Key: <intent_id>`, `traceparent`):** `POST /v1/chat/completions`, `POST /v1/responses`, `POST /v1/documents/analyze` (`sync|async|sse`, `bwrap --unshare-all --new-session`), `POST /v1/files`, `GET /v1/jobs/{id}`, `GET /v1/jobs/{id}/result`, `POST /v1/jobs/{id}/cancel`.
- **`KnowKit` Wire (`apps/ai-gateway`, `/internal/v1/knowkit/*`):**
  - `POST /internal/v1/knowkit/rag/search-federated`: `{query_text, top_k, include_catalogs, source_filters}` → 3-stage ACL-filtered chunks + `CURATED_CATALOG_RO` hits (`halfvec(1024)`/`bit(1024)` persistent HNSW).
  - **`POST /internal/v1/knowkit/erasure/purge-subject` (`L3-32`):** `{erasure_job_id, subject_erasure_hmac, source_refs[]}` → returns per-cell receipt `{erasure_op_id, status: "accepted" | "completed", purged_chunk_count, purged_pii_rows}` (tombstones & deletes RAG chunks + `ai_pii_map` rows per 152-ФЗ St. 21; emits terminal `ai.erasure.completed` upon async completion before RKN `#179` cert issuance).
  - `POST /internal/v1/knowkit/catalogs/verify-mount`: Validates `manifest_digest` & Tariffler feature entitlement against `flexcrm_catalogs` via `CatalogMountResolver` & `EvidenceAclChecker`.

---

## 3. TenantCommerce, SaaS Billing (`Billium`) & `AiFina` Export Contracts

### 3.1 REST, Wire & Events (`control-plane` vs `crm-core`)

| Plane / Surface | Endpoints & Wire Ops | Key Invariants |
|---|---|---|
| **Central Storefront & SaaS Billing (`apps/control-plane`)** | `GET /api/v1/store/catalog`, `POST /api/v1/store/checkout` (`Commerz Central` `ORD-01` `UNIQUE(cart_id, placement_id)`, **ZERO `commerz-subscriptions`**!); `GET /api/v1/billing/{invoices,summary}`, `GET /api/v1/billing/closing-docs/{id}/download`, `POST /api/v1/billing/webhooks/{psp}`, `POST /api/v1/billing/subscriptions/schedule-downgrade`, `POST /api/v1/billing/overdraft-consent`; Wire `POST /internal/v1/billing/{issue-closing-document,get-account-summary}` | Billium schema `billing` (**152 production `billium_*` tables**, `ENABLE` **without `FORCE`** RLS using GUCs `billium.{installation_ref,seller_ref,environment}`, contract revisions `2027-01` + `2026-12` + `2026-10`); `FinancialAdmissionToken` (`0 < expiresAt - now <= 300s`, outside DB via `FileSecrets`); RU VAT **22%** (`2200 bps`, `22/122`, 425-ФЗ 2026-01-01; refunds strictly reference original fiscal line & stored `taxPoint` snapshot per `L3-37`), UPD 5.03 row 5b, FFD 1.2 (`1209=4`), E2E-14 pre-PSP refund freeze + serialized D6 hold migration + Tx2 durable 54-FZ/UKD intents (`L3-02`/`L3-03`) |
| **TenantCommerce (`apps/crm-core`, schema `commerce`, `slot='app:tenant_commerce'`)** | `CRUD /api/v1/commerce/{products,price-lists,quotes,orders}`, `POST /api/v1/commerce/quotes/{id}/{stage,renegotiate,approve,convert}`, `POST /api/v1/commerce/orders/{id}/changes` | 113 `cmz_*` (`0 tenant_id`) + `tcom_company_stores` (`ENABLE+FORCE RLS`) + immutable `tcom_order_fx_snapshots`; `paid_at` strictly from `cmz_order_events`; feature flags unified on `commerce.{catalog,b2b_quotes,inventory,shipping,promotions,subscriptions}.enabled` |
| **Events (`L3-36`)** | **`metering.usage.window_closed`** *(canonical public event mapped explicitly from internal Tariffler `BillableFeed` window close; Ed25519 + `empty_window_proof_digest` — empty batch != 0 usage!)*, `billing.invoice.issued`, `billing.payment.{succeeded,refunded}`, `billing.closing_doc.issued`, `billing.aifina.fact_emitted` (`billing/{env}/{sellerRef}/accounting-facts`); `commerce.quote.{requested,staged,approved,converted}`, `commerce.order.{placed,paid,fulfilled,changed}` | `BillableFeedRelay` subscribes strictly to `metering.usage.window_closed` and ingests `usage.fact.v2` (`unit='credit'`, spec `2027-01`) |

### 3.2 `Billium` → `AiFina` 5-Category / 10-Kind Accounting Fact Contract (`L3-36`)

- **Endpoints:** AsyncAPI 3.0 push `billing.aifina.fact_emitted` + cursor pull `GET /api/v1/aifina/facts?seller_ref=...&after_seq=...` + `GET /api/v1/aifina/reconciliation/account-62` (`delta === 0` kopeks, no simultaneous non-zero Dr 62.01 & Cr 62.02).
- **Verified Envelope (`AccountingFactEnvelope::SCHEMA_V1 = 'billium.accounting.fact.v1'`):** Strictly positive `money.minor > 0` (`bigint`/string, 0 float); idempotent on `UNIQUE (seller_ref, source_fact_ref)`.
- **Frozen Versioned `sourceFactRef` Derivation & All 10 Byte-Level CI Golden Vectors (`L3-36`):**
  - Formula: **`sourceFactRef = 'fact:' || fact_kind || ':' || substr(encode(sha256(jcs(version, installation_ref, seller_ref, environment, fact_kind, source_entity_id, posting_seq)), 'hex'), 1, 32)`** (RFC 8785 JCS object with UTF-16BE sorted keys `{"environment", "fact_kind", "installation_ref", "posting_seq", "seller_ref", "source_entity_id", "version"}`).
  - Push, cursor pull (`GET /api/v1/aifina/facts`), and replay MUST produce byte-identical `sourceFactRef` values across all 10 `AccountingFactKind` values. Fixed test context for all 10 golden vectors below: `version = 1`, `installation_ref = "inst:flexcrm-ru-01"`, `seller_ref = "seller:ooo-flexcrm"`, `environment = "prod"`.

| # | `AccountingFactCategory` (5 Disjoint) | `AccountingFactKind` (10 Concrete Kinds) | Golden `source_entity_id` | `posting_seq` | Verified `sourceFactRef` Golden Vector | RU GL Mapping Summary |
|---:|---|---|---|---:|---|---|
| 1 | `cash_in` | `payment.captured` | `0194f3a4-0000-7000-8000-000000000501` | `1` | `fact:payment.captured:d852df359fbb23ea3ad6c2dfdd58284e` | `Дт 51(57.03) / Кт 62.02(62.01)` + advance VAT `Дт 76.АВ / Кт 68.02` (КВО 02) |
| 2 | `cash_out` | `refund.succeeded` | `0194f3a4-0000-7000-8000-000000000502` | `1` | `fact:refund.succeeded:bb4143520e44a2ef45787864261b637b` | `Дт 62.02(62.01) / Кт 51(57.03)` + VAT deduction `Дт 68.02 / Кт 76.АВ` (КВО 22) |
| 3 | `receivable` | `invoice.issued` | `0194f3a4-0000-7000-8000-000000000503` | `1` | `fact:invoice.issued:464b15adfa644b808b5afa5d1696e210` | `Дт 62.01 / Кт 90.01(98.01)` + `Дт 90.03(98.01) / Кт 68.02` (UPD 5.03 row 5b) |
| 4 | `receivable` | `credit_note.issued` | `0194f3a4-0000-7000-8000-000000000504` | `1` | `fact:credit_note.issued:87e5341c0f4f8f6c3edd7eb96c526c6d` | Storno / UKD; prior-year UKD strictly via `91.01`/`91.02` (ПБУ 22/2010) |
| 5 | `receivable` | `write_off.recorded` | `0194f3a4-0000-7000-8000-000000000505` | `1` | `fact:write_off.recorded:c24b66ba005a875260a3de77f2bb4a29` | Bad-debt write-off (`Дт 91.02 / Кт 62.01` or reserve `63`) |
| 6 | `noncash_allocation` | `allocation.applied` | `0194f3a4-0000-7000-8000-000000000506` | `1` | `fact:allocation.applied:588f55db423c17d3a0e2974df2790cab` | Advance offset `Дт 62.02 / Кт 62.01` + `Дт 68.02 / Кт 76.АВ` (КВО 22); retro-bonus `76.05` |
| 7 | `noncash_allocation` | `allocation.reversed` | `0194f3a4-0000-7000-8000-000000000507` | `2` | `fact:allocation.reversed:d61cc52cf7aafc9c4e7a9c0c874ffc06` | Reversal of advance offset (`Дт 62.01 / Кт 62.02` + `76.АВ` restoration) |
| 8 | `noncash_exposure` | `exposure.over_refund` | `0194f3a4-0000-7000-8000-000000000508` | `1` | `fact:exposure.over_refund:5333e2f2079c1cc49fd6f564b1474665` | Exposure ledger tracking (0 VAT impact) |
| 9 | `noncash_exposure` | `exposure.over_capture` | `0194f3a4-0000-7000-8000-000000000509` | `1` | `fact:exposure.over_capture:d3c92fbd9b1da137344ed885b6b9eb07` | Exposure ledger tracking (0 VAT impact) |
| 10 | `noncash_exposure` | `exposure.discrepancy` | `0194f3a4-0000-7000-8000-000000000510` | `1` | `fact:exposure.discrepancy:d5cf6d7fe45120844cb8bbd64f094373` | Exposure ledger tracking (0 VAT impact) |

- **Commerce & Billing MCP Tools (10 Tools — Unified Risk Enum `L3-21`):**
  - *`read` (5, `ttl: null`):* `commerce.search_catalog`, `commerce.get_quote`, `commerce.list_orders`, `billing.get_account_balance`, `billing.list_invoices`.
  - *`mutate_reversible` / `mutate_irreversible` HITL `<= 300s` (5, `idempotency_required: true`):* `commerce.create_quote_request` (`mutate_reversible`), `commerce.stage_quote` (`mutate_reversible`), `commerce.submit_quote_for_approval` (`mutate_reversible`), `commerce.convert_quote_to_order` (`mutate_irreversible`, `at1:` dedupe), `commerce.create_draft_order` (`mutate_reversible`). *(PSP refunds, `FinancialAdmissionToken`, & AiFina writes excluded from MCP!)*

---

## 4. Calendar & RU Attendance (`apps/crm-core`, schema `office_ops`)

### 4.1 REST v1, CalDAV, Events & Wakeups (`L3-17`, `L3-38`, `L3-39`)

- **Calendar REST & CalDAV:** `CRUD /api/v1/calendars`, `PUT /api/v1/calendars/{id}/shares`, `CRUD /api/v1/calendar/events`, `POST /api/v1/calendar/events/{id}/rsvp`, `GET /api/v1/calendar/free-busy` (`<= 20` users, `<= 62d`), `CRUD /api/v1/calendar/resources`, `POST /api/v1/calendar/bookings` (PG GIST `[)` `#9`; recurring blocked `#13` → `422 cal_resource_recurring_not_supported_v1`; `23P01` → `409 cal_resource_slot_conflict` stripped detail), `CRUD /api/v1/calendar/sync-connections` (`XChaCha20-Poly1305` `#12`), `GET /api/v1/public/booking/{token}/slots`, `POST /api/v1/public/booking/{token}/{hold,confirm}` (156-ФЗ `cal_booking_consents`, `429 cal_booking_rate_limited`), `/caldav/*` + `/.well-known/caldav`.
- **Attendance REST (`slot='app:attendance'`, ТК РФ 144-ФЗ, ZERO surveillance `#46`, `L3-38`, `L3-39`):**
  - Endpoints: `CRUD /api/v1/attendance/schedules`, `POST /api/v1/attendance/days/{start,pause,resume,stop,confirm,reject}` (`StateMachine::fire` `#44`; 16h `WakeupDriver` auto-close), `POST /api/v1/attendance/corrections` (72h grace → `422 att_correction_grace_expired`), `POST /api/v1/attendance/absences` (`EXCLUDE USING gist` WITH **`company_id WITH =`** `#47` → `409 att_absence_overlap`; never spawns `att_day_sessions` `#50`), `GET /api/v1/attendance/timesheets`, `POST /api/v1/attendance/timesheets/export-t13` (Wire `office-files.templates.render_from_snapshot` `ru_t13_okud_0301008_v1` with explicit `legal_hold_policy` enum codes **`t13_standard_5y`** [`5` years] | **`t13_hazardous_50y`** [`50` years] per `R2-N02`, locked month → `423 att_timesheet_period_locked`).
  - **Unified Geo/IP & LNA Compliance (`L3-38`, `#45`, `#46`):** Setting is strictly **`att_tenant_compliance_settings.geo_ip_control_enabled`** (`DEFAULT false`, protected by DB `CHECK chk_att_compliance_lna_required` requiring LNA version, Vaulter doc ref, disclaimer, and RKN notice date → `422 att_compliance_lna_required`). Per-employee 156-ФЗ consent is stored strictly in **`att_employee_lna_acks`**: absent or revoked employee consent skips geo capture **without blocking work-day start**, and captured raw geo coordinates are automatically purged within **24 hours** via `WakeupDriver`. 144-ФЗ 240h annual overtime cap requires BOTH `collective_agreement_240h_enabled = true` AND workplace SOUT class `<= 3.2` (default cap 120h / 7,200m). `#46` zero-surveillance is verified over actual accepted, stored, and emitted payloads (zero screenshot/keylogger/webcam/idle-cursor fields).
  - **Frozen T-13 `auto_closed` Rule (`L3-39`, `#49`):** An `auto_closed` work-day session **DOES appear** in T-13 with absence/unconfirmed code **`НН` (code 30)** and strictly **`0` payable worked minutes** (`unconfirmed_excluded_from_payable_hours: true`, `payable_minutes: 0`). Only `status = 'confirmed'` sessions contribute worked hours (`Я`/`Н`/`РВ`) to payable totals! After manager correction + confirmation within 72h grace (or a locked-month `revision_no + 1` revision), the T-13 row transitions from `НН` (`0` payable min) to confirmed code + exact integer minutes.
- **Events & Unified Wakeups:** `cal.event.{created,updated,cancelled}`, `cal.attendee.{invited,responded}`, `cal.resource.{booked,booking_released}`, `cal.reminder.fired`, `cal.sync.{completed,failed}`; `att.day.{started,paused,resumed,stopped,auto_closed,confirmed,rejected}`, `att.correction.{requested,approved,rejected}`, `att.absence.{requested,approved,rejected}`, `att.timesheet.locked`. 11 wakeup kinds registered inside the canonical 36-type `tasks.sys_wakeups` registry (0 per-module cron).

### 4.2 Boundary-Free MCP Tool Catalog (`12 cal.*` & `13 att.*` Tools — `L3-21`, `L3-22`)

> **Explicit `#24` Narrow Self-Service Policy (`#24-EX`, `L3-22`):** `cal.respond_rsvp` and `att.{start,pause,stop}_work_day` are strictly enumerated, auditable `#24-EX` self-service exceptions (actor === own subject, reach === 1, bulk === 1, zero external egress, reversible via `StateMachine::fire` / RSVP update, audited with `actor_type = 'ai_agent'`, negative-tested against actor/reach/bulk/egress violations). Every other mutating `cal.*` and `att.*` tool enforces **Mandatory HITL (`<= 300s`, `at1:`)**.

| Module | Canonical Name (`wire_name`) | Risk Class / HITL (`<= 300s`) | Tier | AzGuard & Safety Guard |
|---|---|---|---|---|
| **cal** (12) | `cal.get_free_busy` (`cal_get_free_busy`) | `read` / No (`ttl: null`) | R12 Core | `ACL >= view_busy`, `<= 20` users, `<= 62d`, zero event titles leaked |
| **cal** | `cal.list_events` (`cal_list_events`) | `read` / No (`ttl: null`) | R12 Core | `<= 93d` window; private event details masked at `view` |
| **cal** | `cal.list_resources` (`cal_list_resources`) | `read` / No (`ttl: null`) | R12 Core | `calendar.resource_booking = true` + L2 RLS |
| **cal** | `cal.list_calendars` (`cal_list_calendars`) | `read` / No (`ttl: null`) | Parity | Owned + shared + group calendars (`view_busy < view < edit`) |
| **cal** | `cal.list_booking_slots` (`cal_list_booking_slots`) | `read` / No (`ttl: null`) | Parity | Computes ±120m buffer & fixed-host RR availability |
| **cal** | `cal.create_event` (`cal_create_event`) | `mutate_reversible` / **HITL (`<= 300s`)** | R12 Core | `edit` ACL; `MeetingPairService` if `crm_entity`; RRULE DoS firewall |
| **cal** | `cal.update_event` (`cal_update_event`) | `mutate_reversible` / **HITL (`<= 300s`)** | R12 Core | `this_only \| this_and_following \| all` split/override |
| **cal** | `cal.cancel_event` (`cal_cancel_event`) | `mutate_irreversible` / **HITL (`<= 300s`)** | Parity | Cancels occurrence/series + releases linked resource holds |
| **cal** | `cal.book_resource` (`cal_book_resource`) | `mutate_reversible` / **HITL (`<= 300s`)** | R12 Core | GIST `#9`, rejects recurring `#13`, `23P01` → `409 cal_resource_slot_conflict` |
| **cal** | `cal.release_resource_booking` (`cal_release_resource_booking`) | `mutate_reversible` / **HITL (`<= 300s`)** | Parity | Owner or `cal.resource.manage`; emits `cal.resource.booking_released` |
| **cal** | `cal.respond_rsvp` (`cal_respond_rsvp`) | `mutate_reversible` / **`#24-EX`** | R12 Core | Self-service only (`actor in cal_attendees`, reach=1, 0 egress), never mutates master event |
| **cal** | `cal.share_calendar` (`cal_share_calendar`) | `mutate_irreversible` / **HITL (`<= 300s`)** | Parity | `edit` ACL on calendar; never auto-grants HR/Accountant edit on personal calendars |
| **att** (13) | `att.get_my_timesheet` (`att_get_my_timesheet`) | `read` / No (`ttl: null`) | R12 Core | `slot='app:attendance'`; self-service + `att.timesheet_history_months` |
| **att** | `att.get_team_availability` (`att_get_team_availability`) | `read` / No (`ttl: null`) | R12 Core | `att.timesheet.view_others` or dept head (`ltree`); aggregated status only (0 diagnoses) |
| **att** | `att.list_work_schedules` (`att_list_work_schedules`) | `read` / No (`ttl: null`) | Parity | Company work schedules (`att.work_schedules_max`) |
| **att** | `att.list_pending_confirmations` (`att_list_pending_confirmations`) | `read` / No (`ttl: null`) | Parity | `att.day_session.confirm` / `att.correction.approve` / `att.absence.approve` (`dtree`) |
| **att** | `att.start_work_day` / `att.pause_work_day` / `att.stop_work_day` (`att_{start,pause,stop}_work_day`) | `mutate_reversible` / **`#24-EX`** (3 tools) | Parity | Self-service `StateMachine::fire` (`#44`, reach=1, 0 egress); opt-in `geo_ip_control_enabled` requires LNA/RKN + `att_employee_lna_acks` (absent consent permits clock-in without geo, 24h purge, `#45`), 0 surveillance (`#46`) |
| **att** | `att.request_absence` (`att_request_absence`) | `mutate_reversible` / **HITL (`<= 300s`)** | R12 Core | Self-service; `[start, end+1d)`; 0 rows in `att_day_sessions` (`#50`) |
| **att** | `att.request_correction` (`att_request_correction`) | `mutate_reversible` / **HITL (`<= 300s`)** | R12 Core | Self-service within 72h grace + unlocked month |
| **att** | `att.confirm_day_session` (`att_confirm_day_session`) | `mutate_irreversible` / **HITL (`<= 300s`)** | R12 Core | `att.day_session.confirm` (`active_role_id`); `StateMachine::fire` (`#44`) |
| **att** | `att.approve_correction` (`att_approve_correction`) | `mutate_irreversible` / **HITL (`<= 300s`)** | Parity | `att.correction.approve` (`active_role_id`); open period only |
| **att** | `att.approve_absence` (`att_approve_absence`) | `mutate_irreversible` / **HITL (`<= 300s`)** | R12 Core | `att.absence.approve` + Art. 124 SickLeaveOverVacation + GIST `#47` |
| **att** | `att.export_t13` (`att_export_t13`) | `mutate_irreversible` / **HITL (`<= 300s`)** | R12 Core | `att.timesheet.export`; frozen snapshot (`auto_closed` = `НН` code 30, `0` payable min) → `office-files` atomic render + `legal_hold_policy` (`t13_standard_5y` [5y] \| `t13_hazardous_50y` [50y]) |

---

## 5. `VerticalHost`, `Construction` (`/api/v1/apps/construction/*`) & `Proxyma` Governed Egress

### 5.1 REST v1, Wire & Events

- **`VerticalHost`:** `GET /api/v1/verticals`, `POST /api/v1/verticals/{slug}/{enable,disable}`, `POST /api/v1/exports/vertical/{slot}` (`suspended_grace` → GET-only/`402`; `disabled_readonly` → `403`; `enabling/upgrading` → `503 vertical_transitioning`; `purged` → `410 vertical_purged`; Legal Hold → `423`). Uses composition (`implements VerticalModuleContract` distinct from `ExtensionPlugin`, mandatory `version` & `rls_posture: "enable_force_rls"`, zero runtime DDL in `DatabaseModuleLifecycle`, zero `DROP TABLE`; registered module roots included in `S14` freshness/Composer checks). Schema: [vertical-manifest.schema.json](../../examples/contracts/vertical-manifest.schema.json).
- **`Construction` (`/api/v1/apps/construction/*`, `slot='app:construction'`, `exemptsSuperAdmin: false`):** `GET/POST /objects`, `GET/POST /objects/{id}/{requests,work-orders,works,estimates,ks-acts}`, `POST /requests/{id}/submit`, `POST /work-orders/{id}/transition`, `POST /estimates/{id}/{validate,propose-repair,approve}`, `POST /ks-acts/{id}/{render-pdf,sign}` (PG anti-overbilling trigger `ORDER BY id ASC FOR NO KEY UPDATE` → **`409 cns_overbilling_limit_exceeded`**; signing holds headroom in **`pending_sign`** until idempotent `files.render.completed` confirms atomic 402-ФЗ held artifact before transitioning to `signed_locked` per `L3-04`!), `POST /external-submissions`, `GET /external-submissions/{id}`. `cns_subcontractor_viewer` isolated across 4 contours (`RESTRICTIVE` command-specific fail-closed RLS, Vaulter WO folder, Chatom WO channel, KnowKit MCP hide).
- **Wire RPCs (`crm-core` → `ai-gateway`, `txLevel === 0`):**
  - `POST /internal/v1/construction-ai/analyze-smeta-421pr` (FlexCRM RU 421/пр BIM/RIM + VAT 22% driver executed via `AgentHub` `bwrap`)
  - `POST /internal/v1/construction-ai/propose-smeta-repair` (Worktree draft patch on `vaulter-sheets`, never auto-commits)
  - `POST /internal/v1/proxyma/execute-submission`: Governed outbound delivery (SBIS / Diadoc / FGIS CS / GosExpertiza) via `axiomasoft/proxyma-core` (`ai_pxm` schema, `tenant_key = "<account_id>:<company_id>"`). Executes **atomic Joint Claim (`L3-11`)** by locking `vert_construction.cns_external_submissions FOR UPDATE` and invoking narrow explicitly owned **`SECURITY DEFINER`** **`ai_pxm.claim_send_locked_v1(...)`** (`SET search_path = pg_catalog, ai_pxm, pg_temp`; **0 direct grants on `ai_pxm.*` tables** keeping `V6` & `W12` intact!) + `CommitLatch` (0 HTTP/DNS/decrypt in TX), dual GCRA (e.g., SBIS `10 req/min`, `emission_interval=6,000,000µs`, `burst=3`), 4-scope Circuit Breaker, `DestinationPolicy` SSRF IP block + `CURLOPT_CONNECT_TO`/`CURLOPT_RESOLVE` IP pinning, `FOLLOWLOCATION=false`, zero `socks5h`, CA bundle SHA-256 + mTLS client cert (`CURLOPT_PROXY_SSLCERT/KEY` for `gost-egress-gateway`). Mid-flight network drop transitions strictly to `unknown_reconcile` (NEVER auto-re-POSTs!).
  - `POST /internal/v1/proxyma/reconcile-submission` (read-only status reconciliation of `unknown_reconcile`) · `POST /internal/v1/proxyma/deliver-webhook` (governed outbound customer webhook delivery invoked by `apps/comms-social` via `packages/outbox`, registered symmetrically across `comms-social.service.json`, `ai-gateway.service.json`, and `capabilities.json` per `L3-34` — [Slice 05](05-comms-social-reverb-audit.md)) · `POST /internal/v1/proxyma/route-health`.
- **Events:** `vert.module.{enabled,disabled,upgraded,purged}`; `cns.object.{created,status_changed,acl_changed}`, `cns.request.{submitted,approved,rejected}`, `cns.work_order.{issued,accepted}`, `cns.estimate.{validated,approved}`, `cns.ks_act.{generated,signed}`, `cns.external_submission.{authorized,accepted,rejected,unknown_reconcile}`.

### 5.2 Single-Source Canonical Construction Registry: Exact 17 `construction.*` MCP Tools, `cns.*` Permissions & `vert.construction.*` Entitlements (`L3-25`)

> **Single-Source Registry Law (`L3-25`):** All Construction MCP tools (exact set of **17** 2-segment `construction.<verb>_<noun>` tools — single source of truth across all docs & manifests!), AzGuard permissions (strictly **`cns.*`** prefix), feature flags (**`vert.construction.enabled`**, **`vert.construction.ks_acts`**, **`vert.construction.smeta_ai`**, **`vert.construction.subcontractor_portal`**, **`vert.construction.external_submit`**), and quota keys (**`vert.construction.objects.max`**, **`vert.construction.smeta_runs.monthly`**) are generated from ONE Construction registry and compared as exact sets in CI across Domain 06, `contracts/06`, `vertical-manifest.schema.json`, and `capabilities.json`. Hidden completely when `slot='app:construction'` is inactive; tested across director, subcontractor, and revoked-slot callers.

| # | Canonical Name | Wire Name | Risk Class | HITL Confirm (`<= 300s`) | Exact `cns.*` Permission & Entitlement Guard |
|---|---|---|---|---|---|
| 1 | `construction.list_objects` | `construction_list_objects` | `read` | No (`ttl: null`) | `cns.object.view`; subcontractor gets stripped DTO (0 contract amounts) |
| 2 | `construction.get_object_budget` | `construction_get_object_budget` | `read` | No (`ttl: null`) | `cns.estimate.view` (hidden from `cns_subcontractor_viewer`) |
| 3 | `construction.list_work_orders` | `construction_list_work_orders` | `read` | No (`ttl: null`) | `cns.work_order.view` (subcontractor sees strictly assigned WOs) |
| 4 | `construction.get_validation_report` | `construction_get_validation_report` | `read` | No (`ttl: null`) | `cns.estimate.view`; structured 421/пр report |
| 5 | `construction.get_overbilling_headroom` | `construction_get_overbilling_headroom` | `read` | No (`ttl: null`) | `cns.ks_act.view`; remaining qty headroom per `estimate_item_id` + CO |
| 6 | `construction.search_normatives` | `construction_search_normatives` | `read` | No (`ttl: null`) | `cns.object.view` + `KnowKit` RO `flexcrm_catalogs` (421/пр, 812/пр, 774/пр, ФСНБ-2022) |
| 7 | `construction.reconcile_submission` | `construction_reconcile_submission` | `read` | No (`ttl: null`) | `cns.external.view`; read-only external check on `unknown_reconcile` (NEVER POSTs) |
| 8 | `construction.create_request_draft` | `construction_create_request_draft` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `cns.request.create` + `at1:` JCS dedupe |
| 9 | `construction.create_work_order_draft` | `construction_create_work_order_draft` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `cns.work_order.create` + `at1:` JCS dedupe |
| 10 | `construction.log_work_progress` | `construction_log_work_progress` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `cns.work.record` (KS-6a daily log) + `at1:` JCS dedupe |
| 11 | `construction.assemble_ks2_draft` | `construction_assemble_ks2_draft` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `cns.ks_act.create` + anti-overbilling headroom check |
| 12 | `construction.validate_estimate_421pr` | `construction_validate_estimate_421pr` | `compute_metered` | Budget cap *(read-only analysis)* | `cns.estimate.validate` + `vert.construction.smeta_ai` + `vert.construction.smeta_runs.monthly` (`ControLLM`) |
| 13 | `construction.propose_smeta_repair` | `construction_propose_smeta_repair` | `compute_metered` | `#24-EX` *(unapplied draft patch only)* | `cns.estimate.validate` + `vert.construction.smeta_ai`; Worktree draft in `vaulter-sheets` (0 live apply) |
| 14 | `construction.apply_smeta_repair` | `construction_apply_smeta_repair` | `mutate_irreversible` | **Mandatory Strict HITL (`<= 300s`, `at1:`)** | `cns.estimate.edit` + CF-safe RefRange shift gate |
| 15 | `construction.approve_estimate` | `construction_approve_estimate` | `mutate_irreversible` | **Mandatory Strict HITL (`<= 300s`, `at1:`)** | `cns.estimate.approve` + atomic immutable 402-ФЗ Legal Hold |
| 16 | `construction.submit_ks_act` | `construction_submit_ks_act` | `mutate_irreversible` | **Mandatory Strict HITL (`<= 300s`, `at1:`)** | `cns.ks_act.sign` + PG anti-overbilling lock (`FOR NO KEY UPDATE`) + atomic held-artifact receipt |
| 17 | `construction.submit_external_package` | `construction_submit_external_package` | `external_egress` | **Mandatory Strict HITL (`<= 300s`, `at1:`)** | `cns.external.submit` + `vert.construction.external_submit` + UKЭP `.sig` + `ai_pxm.claim_send_locked_v1` Joint Claim + FIDES P-T/P-F |
