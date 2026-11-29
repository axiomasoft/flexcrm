# Flow Slice 05: AI/MCP HITL & RAG, Reference Vertical Construction & SaaS Billing (`E2E-13` .. `E2E-16`)

> **Parent Hub:** [S02 E2E Flows Hub](../S02-e2e-flows-and-provisioning-scenarios.md)
> **Related Specs:** [DDL 06 AI/Commerce/Verticals](../ddl/06-ai-commerce-verticals-ops.md) · [Contracts 06 AI/MCP/Verticals](../contracts/06-ai-mcp-commerce-verticals-ops.md) · [Access 04 MCP Matrix](../access/04-endpoint-and-mcp-authorization-matrix.md) · [Safety 02 Domain/AI Invariants](../safety/02-domain-security-and-ai-invariants.md) · [Safety 03 Upstream PRs](../safety/03-upstream-packages-pr-blueprint.md)
> **Cells Involved:** `apps/ai-gateway` (`McpHub`, `AgentRuntime`, `OfficeAiBridge`, `KnowledgeRag`, `ExternalEgress`), `apps/control-plane` (`AiMetering`, `Entitlements`, `SaasBilling`), `apps/crm-core` (`VerticalHost`, `modules/verticals/Construction`, `Crm`, `DynamicProcesses`), `apps/office-files` (`DocumentVault`, `Spreadsheets`, `DocumentTemplates`), `apps/comms-social` (Reverb).

---

## 1. `E2E-13`: AI / MCP Progressive Discovery, PII 152-ФЗ, ControLLM CAS, HITL & RAG

`apps/ai-gateway` exposes one canonical stateless MCP server (`knowkit/mcp-bridge` `KnowKit\Bridge\Mcp\Server\StatelessMcpServer`: strictly **`2026-07-28`** primary + stateless **`2025-11-25`** deprecation shim; any other interim/retired revision rejected `400 unsupported_mcp_protocol_version`) backed by `OperationInvoker` (REST == MCP), strict 2-segment canonical names `<module>.<verb>_<noun>` (wire `.` -> `_`), Boundary-Free closed typed schemas (rejecting `tenantId`/`accountId`/`companyId`/`actorId`/`activeRoleId`/`scope`/`grants`/`hostScopeHash` in any casing or nesting after `$defs` resolution, plus rejecting `float` money), and isolated tenant schemas (`ai`, `ai_agt`, `ai_knk`, `ai_pxm`).

```mermaid
sequenceDiagram
    autonumber
    participant Agent as MCP Client / Agent Session
    participant MCP as apps/ai-gateway (McpHub + AgenTools)
    participant PII as 152-FZ PII Gateway (ai.ai_pii_map)
    participant CLLM as control-plane (ControLLM + Tariffler)
    participant LLM as Native Anthropic / AgentHub (RU Egress)
    participant RAG as KnowKit RAG (ai_knk + flexcrm_catalogs)
    participant DOM as Target Cell (crm-core / office-files)

    Note over Agent,MCP: 1. Discovery & 5-Contour Dual-Narrowing (Tx0, L3-20, L1-19)
    Agent->>MCP: POST /mcp/v1 (server/discover + tools/list, OAuth 2.1 RFC 8707; 2026-07-28: Mcp-Method on all POST, Mcp-Name on tools/call only)
    MCP->>MCP: Dual-Narrowing: Tariff(Account) intersect AgentRole intersect ToolAllowlist intersect UserActiveRole(Company) intersect ResourceACL
    MCP-->>Agent: 8 Pinned Non-Deferred Tools (3 meta + 5 role-core; BP1/BP2 Prompt Cache >92% hit) + ttlMs 30000, cacheScope principal
    Note over Agent,MCP: Additional tools hydrated append-only via flex_discover_tools -> messages[] tail (0 cache prefix mutation, 0 unpaid tool existence leak)

    Note over Agent,RAG: 2. Federated RAG + 3-Stage Live ACL Trimming + 4-Layer Anti-Injection
    MCP->>RAG: Stage 1: SQL pre-filter (ai_rag_source_bindings + SET LOCAL hnsw.iterative_scan=relaxed_order, halfvec(1024)/bit(1024)) + PII-stripped query to RO flexcrm_catalogs (ai_catalog_mounts)
    RAG->>DOM: Stage 2: Pre-rerank batch live ACL (Vaulter AccessResolver::evaluateMany + AzGuard PanelAccess::decideMany under active_role_id) -> silently drop revoked chunks
    RAG->>MCP: Stage 3: DiscloseEvidenceTool JIT re-check -> wrap untrusted text in XML nonce Phase::ContextData + latch FIDES taint=U_EXTERNAL_UNTRUSTED

    Note over MCP,LLM: 3. 152-FZ PII Masking + ControLLM Split-Phase Wire v2 CAS (L3-35) + Boundary Demask (L3-05)
    MCP->>PII: 3-stage mask (CRM morphos + checksums INN-12/SNILS/PAN + offline RF NER) -> [[PII:PERSON:p042:dat]] in ai.ai_pii_map (HKDF per-session, AES-256-GCM+AAD)
    MCP->>CLLM: Wire v2 (Tx0): OutputClampingCalculator -> budget_preview -> reserve_v2 -> authorize_dispatch(reservation_id, attempt_key)
    CLLM-->>MCP: {dispatch_authorized: bool, replayed: bool}
    MCP->>MCP: Mandatory Double-Spend & Denial Guard: assert dispatch_authorized === true AND replayed === false AND local PG CAS ai_llm_dispatch_guards (authorized -> dispatching, rowCount === 1)
    alt dispatch_authorized === false (fresh denial)
        MCP-->>Agent: ABORT immediately with ZERO paid LLM calls -> 402 ai_credits_exhausted / denial receipt
    else replayed === true OR localCasAcquired === false
        MCP-->>Agent: ABORT duplicate paid LLM call & reconcile existing intent (0 double-spend)
    else All 3 guards passed (dispatch_authorized && !replayed && localCasAcquired)
        MCP->>LLM: Outside TX: Stream masked prompt (RU-localized LLM if ai_pii_map non-empty; native Anthropic Transport preserves BP1-BP4 cache)
        LLM-->>MCP: Streaming chunks -> Output Sanitizer (strip EchoLeak Markdown images & HTML) -> persist/fan out MASKED tokens ONLY to Redis Streams / Reverb / ai_stream_events (ZERO raw PII in Redis!)
        MCP->>Agent: Authenticated Delivery Boundary ONLY: verify live session + active_role_id + delegation -> 48B StreamingPiiDemasker unmasks to authorized client (revoked session -> 0 bytes!)
        MCP->>CLLM: ReceiptStore::persist() fsync outside TX -> capture_v2 / record_overdraft_v2 (TCP drop -> unknown -> async reconciler)
    end

    Note over Agent,DOM: 4. 2-Phase HITL ConfirmationGate (TTL 300s, at1: + sha-256: JCS, Zero Escalation)
    Agent->>MCP: tools/call mutate (e.g. crm_move_deal_stage, Mcp-Name=crm_move_deal_stage, _meta idempotency_key = at1:...)
    MCP->>MCP: FIDES P-T/P-F check (if U_EXTERNAL_UNTRUSTED outside trusted_intent -> 403 tainted_control_flow_denied)
    MCP->>PII: PiiToolArgumentDemasker (strictly same company+session; unknown token -> 400) -> JCS args_fingerprint (sha-256:...)
    MCP->>MCP: Phase 1 Prepare (Tx1): INSERT ai_hitl_approval_overlays (status=prepared_awaiting_hitl, expected_entity_version OCC, TTL <= 300s) -> return structuredContent preview + diff (MRTR input_required)
    Agent->>MCP: Phase 2 Human Approve: POST /api/v1/ai/confirmations/{preview_id}/approve
    MCP->>MCP: Tx0: Verify approver exact domain capability (0 ai.* wildcard!) + ai.hitl.approve_delegated (if cross-user) + policy_epoch unchanged
    MCP->>DOM: Tx1 (under InitiatorActiveRole intersect ApproverActiveRole intersect AgentRole intersect Tariff intersect ResourceACL): pg_try_advisory_xact_lock + consume proof + conditional UPDATE WHERE version=expected -> COMMIT (24h at1: replay)
```

### Critical Failure & Security Controls (`E2E-13`)

- **Role Switch / Policy Drift (`switch-role`):** Immediately invalidates pending `ai_hitl_approval_overlays` (`invalidated_policy_drift` -> `403`) and `v_ai_run_delegations` (256-bit `random_bytes(32)`, TTL `<= 900s`, NO auto-renew on expiry -> `waiting_user_reauth_delegation`), forces agent thread fork (`409 context_role_switched`), and rejects stale MCP calls (`403` / `-32602 ROLE_OR_POLICY_EPOCH_DRIFT`).
- **OCC & Concurrency Races:** Entity version drift before Phase 2 approve returns `409` / MCP `isError: true` (`OCC_VERSION_DRIFT`, `action_required: "re_prepare"`). Concurrent `at1:` commit hits `pg_try_advisory_xact_lock` -> `409 command_in_progress`.
- **Zero-PII Realtime Streaming & Authenticated Boundary Demasking (`L3-05`):** MVP persists and fans out **strictly masked PII tokens (`[[PII:...]]`)** via **Laravel Reverb** + Redis Streams (`vaulter:ai:stream:*`, TTL `1h`) and durable `ai_stream_events` HTTP cursor fallback (`GET /api/v1/ai/sessions/{id}/events?after_seq=N`) — **zero raw PII ever enters Redis**, zero FPM-pinned SSE, and zero PG `LISTEN/NOTIFY`. The `48B StreamingPiiDemasker` runs **strictly at the authenticated delivery boundary** after checking the caller's live session, `active_role_id`, and non-revoked delegation (verified by inspecting Redis contents, reconnect cursor history, and revoked-session delivery). Centrifugo `>= 6.9` (`/connection/uni_sse`) activates strictly on trigger (`> 200` concurrent non-WS HTTP SSE clients).
- **4-Layer Anti-Injection & SoD:** Layer 1 PhantomLint (strips white-on-white/<3pt/hidden PDF text & Excel hidden sheets); Layer 2 XML nonce `Phase::ContextData`; Layer 3 FIDES monotonic taint latch + Quarantined tool-less LLM for batch untrusted docs; Layer 4 EchoLeak Markdown image/URL strip + external MCP JCS description pin. Agent publish enforces DB `CHECK (publisher_identity_id IS DISTINCT FROM last_editor_identity_id)` and all agent outbox events tag `actor_type = 'ai_agent'` (blocking v1 outbound marketing/auto-egress).

---

## 2. `E2E-14`: Pre-PSP Refund Freeze (`Billium` -> `Tariffler` -> PSP -> 54-ФЗ)

`E2E-14` prevents credit/refund arbitrage when a tenant requests a full or partial refund of a paid SaaS plan/AI pack order. All financial quota checks and atomic grant freezes execute **inside `BilliumPaymentGateway::refund()` strictly BEFORE any external PSP API call**, with serialized per-grant replacement + atomic migration of live holds/freezes (`L3-02`), durable Tx2 54-FZ/UKD intents (`L3-03`), and per-line `taxPoint` fiscalization (`L3-37`).

```mermaid
sequenceDiagram
    autonumber
    participant Ops as Billing / Refund Request
    participant BIL as control-plane/SaasBilling (Billium + Commerz Central)
    participant TRF as control-plane/Entitlements (Tariffler)
    participant PSP as External PSP & 54-FZ KKT (FFD 1.2)

    Ops->>BIL: Initiate refund (order_id, refund_command_id, refund_lines[{fiscal_line_id, amount_minor R}])
    BIL->>BIL: Tx0: Verify FinancialAdmissionToken (TTL <= 300s, FileSecrets outside DB; PITR mismatch -> HARD BLOCK)
    BIL->>BIL: Read immutable paid_at STRICTLY from cmz_order_events (type=payment_state_changed, to=paid; NEVER mutable cmz_orders.status) & load original fiscal line taxPoint snapshots
    BIL->>TRF: Tx1 (D6 Total Physical Lock Order): check R <= (remaining - holds - active_freezes) on trf_grants
    alt Grant already consumed (R > available free balance)
        TRF-->>BIL: Insufficient free balance -> ROLLBACK
        BIL-->>Ops: PaymentDeclined (ZERO PSP calls executed!)
    else Sufficient unused balance
        TRF->>TRF: Tx1: INSERT entitlements.trf_grant_freezes (status=frozen, frozen_minor=R, UNIQUE(space_id, refund_command_id)) -> COMMIT
        Note over TRF: Concurrent AI reserve_v2 cannot spend frozen_minor R while PSP call is in flight
    end

    BIL->>PSP: Outside TX: PaymentDriver::refund() (idempotent key)
    alt PSP returns RefundStatus::Succeeded (OR later reconciled success from Unknown)
        BIL->>TRF: Tx2 (Single D6 Grant Lock, L3-02 & L3-03): Serialize grant replacement -> voidGrant(old_grant) + issueGrant(unused - R, replacedGrantId=old, expiresAt=old.expires_at) + ATOMICALLY MIGRATE all remaining live freezes & active spending holds from old_grant to replacement_grant (recompute available balance >= migrated claims) + mark this trf_grant_freezes=committed
        BIL->>BIL: Same Tx2 (Atomic, L3-03 & L3-37): INSERT uniquely keyed durable fiscal_receipt_intents (54-FZ FFD 1.2 Возврат прихода tag 1054=2 referencing original fiscal_line_id & stored taxPoint VAT snapshot!) AND ukd_issuance_intents (Billium UKD credit_note) -> COMMIT
        BIL->>PSP: Post-COMMIT IntentWorker (outside TX): dispatch 54-FZ KKT receipt & UKD idempotently (survives restart before dispatch or post-provider-accept before local ack)
        BIL-->>Ops: 200 RefundSucceeded
    else PSP returns terminal RefundStatus::Failed (in refund() or findRefund())
        BIL->>TRF: Tx2: releaseFreeze(refund_command_id) -> status=released (restores R to tenant balance on current active grant)
        BIL-->>Ops: 402/502 RefundFailed
    else PSP returns Unknown / Network Timeout
        Note over BIL,TRF: trf_grant_freezes stays LOCKED (status=frozen) — NEVER auto-released!
        BIL->>PSP: Reconciler queries PSP / ProviderAbsenceVerifier
        Note over BIL,TRF: If PSP confirms Succeeded -> route through the EXACT SAME idempotent Tx2 finalizer above (grant replace + migration + durable 54-FZ/UKD intents)! Release freeze ONLY upon cryptographic AbsenceCertificate (never on 404/timeout/canceled).
    end
```

- **Concurrent Multi-Freeze & Reverse-Order PSP Verification (`L3-02`):** Tested with two overlapping partial refunds plus an active AI `reserve_v2` hold against one grant where PSP responses arrive in reverse order; the D6 grant lock serializes replacement and atomically migrates live holds and sibling freezes onto the replacement grant with zero references to voided grants.
- **Mixed-Rate & Original `taxPoint` Fiscalization Vectors (`L3-37`):** Refund receipts and UKDs strictly inherit each line's original `DocumentTaxSnapshotPort` / `taxPoint` snapshot (NEVER guessing VAT from calendar year!). Mandatory 2026 refund test vectors cover: (a) 2025 standard-rate line (`20%`, tag `1199=1`), (b) reduced-rate line (`USN 5%` tag `1199=7`, `USN 7%` tag `1199=8`), (c) exempt line (`149-NK` / USN exempt tag `1199=6`), and (d) mixed-rate partial refund combining multiple VAT treatments in one refund command.

---

## 3. `E2E-15`: SaaS Billing, Metering Relay & `AiFina` GL Reconciliation

`apps/control-plane` runs `Billium` (`standalone-billium`, **151 baseline / 152 post-PR-2 production `billium_*` tables** in schema `billing`: `58 A + 60 B (59 pre-PR-2 + 1 PR-2 billium_document_delivery) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (source_scope::jsonb) + 2 D2b (RoutingScope::key() 4-field w/ intentOwnerNamespace) + 20 D3 + 3 D4 = 152` — Group D3 already enclosing the 3 `billium_usage_aggregate_*` snapshot child tables, and Group D4 `SELECT`-only on `billium_event_contract`, `billium_money_commit_log`, `billium_outbox_watermark`; **`ENABLE ROW LEVEL SECURITY` strictly WITHOUT `FORCE`** using GUCs `billium.installation_ref`, `billium.seller_ref`, `billium.environment`, supporting contract revisions `2027-01`, `2026-12`, and `2026-10`, and 0 `commerz-subscriptions` in Control Plane) plus central `Commerz` (`ORD-01` `cart_placements`/`order_groups` replacing unconditional `UNIQUE(cart_id)` with split-placement `UNIQUE(cart_id, placement_id)` to split multi-seller carts into independent `seller_ref` scopes and separate UPD 5.03 documents).

```mermaid
sequenceDiagram
    autonumber
    participant CLLM as control-plane/AiMetering (ControLLM)
    participant TRF as control-plane/Entitlements (Tariffler)
    participant RELAY as BillableFeedRelay
    participant BIL as control-plane/SaasBilling (Billium: billing schema)
    participant AIF as External AiFina GL

    Note over CLLM,TRF: 1. Window Closure with Zero Empty-Batch Billing Illusion (L3-36)
    CLLM->>TRF: Settle metered AI usage (15-state ledger, BCMath NUMERIC(38,0), 0 float)
    Note over TRF: Wait 15m completeness grace + assert open_dispatching_count === 0
    TRF->>TRF: Internal Tariffler BillableFeed closes window -> emit Ed25519-signed public event metering.usage.window_closed (producer_seq_watermark, facts_merkle_digest OR empty_window_proof_digest)
    Note over RELAY: Empty BillableFeed batch NEVER treated as 0 usage without verified empty_window_proof_digest!

    Note over RELAY,BIL: 2. BillableFeed -> Billium usage.fact.v2 -> RU 2026+ UPD 5.03
    RELAY->>BIL: Record metering.usage.window_closed in billium_feed_observation_command + ingest usage.fact.v2 (spec 2027-01, unit=credit, Group B RLS seller_ref+environment)
    Note over BIL: 24h invoice draft grace -> DatabaseOperationRunner::run() [root-only tx=0, 28 SECURITY DEFINER routines, 0 direct DML on 21 ledger tables]
    BIL->>BIL: Compute RU 2026 Tax (OSNO 22% 425-FZ / USN exempt <=20M / USN 5% or 7% / 149-NK Software Registry) via dual TaxSnapshotPort & DocumentTaxSnapshotPort (frozen per-line taxPoint)
    BIL->>BIL: Issue UPD 5.03 (mandatory row 5b from 2026-04-01, DocumentType::UniversalTransfer / Act, bigint IDENTITY legal.id) + FFD 1.2 KKT if card/B2B-SBP/B2C
    Note over BIL: Late reconciled_overdraft post-UPD: <= 500 RUB on active sub rolls forward; > 500 RUB or closed sub emits UKD

    Note over BIL,AIF: 3. Billium AR Subledger -> AiFina GL (5 Disjoint Categories & Frozen sourceFactRef, L3-36)
    BIL->>AIF: AccountingMapper emits billium.accounting.fact.v1 (AsyncAPI 3.0 push + cursor pull GET /api/v1/aifina/facts via cp_aifina_export_cursors)
    Note over AIF: Idempotent on UNIQUE(seller_ref, sourceFactRef) where sourceFactRef = fact:{kind}:{substr(sha256(jcs(version, installation_ref, seller_ref, environment, fact_kind, source_entity_id, posting_seq)), 1, 32)} across 5 AccountingFactCategory / 10 AccountingFactKind values
    Note over AIF: Period Close Lock (PBU 22/2010): closed prior-year UKD routes strictly to 91.01/91.02 (never mutates closed fiscal year)
    BIL->>AIF: T+1 03:00 UTC + Quarterly Close Gate: cp_aifina_reconciliation_runs verifies open_receivables === Dr 62.01, unallocated_advances === Cr 62.02, delta === 0 kopeks (no unfolded 62.01+62.02 pair)
```

### Financial SLA & Compliance Summary (`E2E-14` & `E2E-15`)

| Control Point | Hard Rule / SLA |
|---|---|
| **PITR Replay Shield** | `FinancialAdmissionToken` (`0 < expiresAt - now <= 300s`, rotated every `120s`) stored strictly in `FileSecrets` outside `flexcrm_control`; restored DB snapshot cannot execute any of `PaymentDriver` (9 methods) or `FiscalDriver` (6 methods). |
| **Multi-Seller Split (`ORD-01`)** | `cmz_cart_placements` inserted before `cmz_order_groups`/`cmz_orders` (`UNIQUE(cart_id, placement_id)` replacing legacy `UNIQUE(cart_id)`) with `DEFERRABLE INITIALLY DEFERRED` composite FKs; splits cart into disjoint Billium `seller_ref` invoices and separate UPD 5.03 documents. |
| **Frozen `sourceFactRef` Determinism (`L3-36`)** | `'fact:' \|\| fact_kind \|\| ':' \|\| substr(encode(sha256(jcs(version, installation_ref, seller_ref, environment, fact_kind, source_entity_id, posting_seq)), 'hex'), 1, 32)`. Push, cursor pull (`GET /api/v1/aifina/facts`), and replay MUST produce byte-identical keys for all 10 `AccountingFactKind` values. |
| **Account 62 Reconciliation Gate** | Daily T+1 `03:00 UTC` + quarterly close job asserts `delta_62_01_minor === 0` and `delta_62_02_minor === 0`; any mismatch halts automated period close and opens P1 finance alert. |
| **Staged Phase Rollout Seam (`L3-15`)** | Phase 03 / M1 (`apps/crm-core`) operates with `provision-sim` (**`funding_mode = 'pre_billing_stub'`**) + `NullBillingHookAdapter`; Phase 07 adds `ControLLM` (`overdraft_enabled = false`); Phase 08 / Stage 2 enables `Billium` (`funding_mode = 'billium_ar'`) + `Commerz Central` + `AiFina` with **0 line changes in `apps/crm-core`** (Deptrac-enforced). |

---

## 4. `E2E-16`: Construction Vertical E2E (KS-2 Anti-Overbilling, 421/пр Smeta & `Proxyma` Egress)

Reference vertical `modules/verticals/Construction` (`vert_construction` **17 physical `cns_*` tables** = `16` core domain + `cns_subcontractor_access` pre-created in Golden Template DB [`11` GC commercial hard-denied + `6` subcontractor-scoped], separate from **4 logical projections** `cns_ks3_certificates`, `cns_daily_logs`, `cns_smeta_audit_runs`, `cns_material_balances`; `slot = 'app:construction'`, composition `VerticalModuleContract` + separate `ExtensionPlugin`, zero runtime DDL, zero core pollution) demonstrates the complete industrial workflow.

```mermaid
sequenceDiagram
    autonumber
    participant PM as GIP / Foreman / Estimator
    participant CNS as crm-core/Construction (vert_construction)
    participant FILES as apps/office-files (Sheets + Templates + Hold)
    participant AI as apps/ai-gateway (AgentHub + KnowKit + Proxyma)
    participant EDO as External EDO / GGE ECPE / SBIS (GOST TLS)

    Note over PM,CNS: 1. Object -> Supply Request -> Work Order -> KS-6a Daily Log
    PM->>CNS: Create cns_objects (Class B vert.construction.objects.max) -> provision vertical_object Vaulter Drive & Chatom channel
    PM->>CNS: Submit cns_requests (budget check vs cns_wbs_nodes ltree -> DynamicProcesses approval -> optional TenantCommerce order)
    PM->>CNS: Issue cns_work_orders (linked tsk_tasks; if l2_holding_subcontractor -> Outbox Dual-Projection Mirror to Company B under SET LOCAL company_id=B, stripping GC margin!)
    PM->>CNS: Log daily progress cns_works (KS-6a, qc_status: logged -> verified_pto)

    Note over PM,AI: 2. 421/pr (2026) Smeta Audit & CF-Safe Worktree Repair (Async 202, k <= 2)
    PM->>CNS: POST /api/v1/apps/construction/estimates/{id}/validate -> 202 Accepted (Outbox breaks 3-hop chain!)
    CNS->>AI: Async Wire/Job: analyze_smeta_421pr -> AgentHub bwrap (--unshare-all --new-session --unshare-net, calamine/quick-xml) + FlexCRM RU 421/pr 2026 driver + KnowKit catalog_mounts (421/pr, 812/pr, 774/pr, FSNB-2022)
    Note over AI: Exact integer/7-dec BIM/RIM math: PZ=OZP+EM+MAT (ZPM<=EM), FOT=OZP+ZPM, VAT 22% (425-FZ), KA <=6m (<=12m PP#223)
    AI->>FILES: Propose vaulter-sheets (Univer 1.5.2) repair: value_only_safe OR CF-Safe Worktree (snapshot CF -> RefRange shift -> mutate -> restore CF -> HITL diff)

    Note over PM,FILES: 3. Concurrency-Safe KS-2 Anti-Overbilling & Atomic Held-Artifact Signing (L3-04)
    PM->>CNS: POST /api/v1/apps/construction/ks-acts/{id}/sign (50 concurrent signers test)
    CNS->>CNS: Tx1: verify_ks_items_headroom() locks cns_estimate_items ORDER BY id ASC FOR NO KEY UPDATE
    CNS->>CNS: Check A: SUM(base accepted_qty) <= qty (else 23514 cns_change_order_required); Check B: SUM(total) <= qty + approved_co_delta_qty (else 23514 cns_overbilling_limit_exceeded)
    CNS->>CNS: Compute KS-3 (bigint kopeks, VAT 2200 bps, net_payable = incl_vat - retention - advance_offset - gc_fee) -> transition to pending_sign (reserves headroom, NOT signed_locked yet!) -> COMMIT
    CNS->>FILES: Outside TX: office-files.templates.render_from_snapshot (Typst PDF/A-2b + FNS XML 691@ + mandatory legal_hold_policy: repair_5y / oks_permanent / gph_50y)
    FILES->>FILES: Atomic Tx1: commit immutable revision AND files.doc_legal_holds (HTTP 423 guard) -> emit files.render.completed (vaulter_ref, legal_hold_id, hold_until)
    FILES-->>CNS: Contour A Outbox: files.render.completed -> idempotent Tx1 verifies legal_hold_id & vaulter_ref -> transition KS act from pending_sign to signed_locked!

    Note over PM,EDO: 4. Client UKEP + Narrow SECURITY DEFINER Joint Claim (L3-11) + unknown_reconcile
    PM->>CNS: Upload client-side detached CAdES-BES/X Long .sig (63-FZ, private key NEVER on server) + pass AgenTools HITL ConfirmationGate
    CNS->>CNS: Tx1 Joint Claim (same acc_hex conn, 0 raw ai_pxm table grants -> V6 & W12 intact!): lock cns_external_submissions FOR UPDATE + invoke narrow SECURITY DEFINER ai_pxm.claim_send_locked_v1(...) [SET search_path = pg_catalog, ai_pxm, pg_temp; GCRA pxm_budgets + 4-level CB + pxm_permits(authorized)] -> CommitLatch COMMIT (0 HTTP in TX!)
    AI->>EDO: Post-COMMIT single-shot PhysicalHttpTransport (CURLOPT_RESOLVE IP pin, no redirects, Russian Trusted Root CA / gost-egress-gateway mTLS)
    alt Timeout / TCP Drop post-authorization
        AI->>CNS: Mark cns_external_submissions.status = unknown_reconcile (HARD BAN on auto-re-POST!)
        AI->>EDO: Read-only reconcile_proxyma_submission (pxm_reconcile_cursors) -> reconciled_confirmed OR reconciled_not_found
    else HTTP 200 Accepted
        AI->>CNS: Store receipt_blob_ref -> status = accepted_by_provider
    end
```

- **Subcontractor 4-Contour Isolation (`cns_subcontractor_viewer`):** (1) PG `RESTRICTIVE RLS` (command-specific `FOR SELECT/INSERT/UPDATE/DELETE`, fail-closed on missing/empty `flexcrm.active_role_slug`) denies all 11 GC commercial tables and scopes the 6 subcontractor tables (`cns_subcontractor_access`, `cns_objects`, `cns_work_orders` read-only; `cns_works`, `cns_ks_acts`, `cns_ks_act_lines` limited-write) to own `contractor_crm_company_id` (0 DELETE); (2) Vaulter ACL only `/04_Фотофиксация/WO-<id>`; (3) Chatom ACL only assigned WO channel; (4) KnowKit hides estimate/budget MCP tools.
- **Non-Destructive Lifecycle (`onDisable` / `onPurge`):** `onDisable()` never runs `DROP TABLE`; freezes workflows (`frozen_by_module_disable`), cancels `sys_wakeups`, serves CRM links via `VerticalTombstoneResolver` (0 HTTP 500). `onPurge()` invokes Vaulter `NodeDeletionGuard::evaluateHoldBatch()` -> any active 402-ФЗ Legal Hold aborts with **`HTTP 423 Locked`** and rolls back to `disabled_readonly`.
