# S02. End-to-End Cross-Cell Flows & Provisioning Scenarios (Master Hub)

> **Purpose:** Canonical execution hub tracing all **16 end-to-end cross-cell flows (`E2E-01`..`E2E-16`)** across FlexCRM's 5 macro-cells (`apps/control-plane`, `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`), enforcing the strict **Tx0 / Tx1 Zero-I/O-in-TX execution law**, **sync Wire depth `k <= 2`**, and **Dual-Contour Outbox routing**.
> **Stack Baseline:** PHP `^8.6` (PHP-FPM + Nginx, `pm.max_requests=1`, 0 Octane/Fibers), Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`), PostgreSQL 19 (28 cluster roles, `ext` schema, `ENABLE + FORCE RLS` except `Billium` `ENABLE` without `FORCE`), Redis 7 (3 stores, `AOF everysec`, `noeviction`), Laravel Reverb (`:8081`), Packman `0.1.2` (`auto_load_migrations = false`), Node `>= 26.13.1` + `libatomic1`, Zero-AGPL S3 (SeaweedFS / Ceph RGW), ClamAV `>= 1.5.5`.
> **Navigation:** [System Architecture](../01-SYSTEM-ARCHITECTURE.md) · [Data & Tenancy](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [Access & Tariffs](../03-ACCESS-TARIFFS-AND-ROLES.md) · [AI/MCP & Verticals](../04-AI-MCP-AND-EXTENSIBILITY.md) · [S01 DDL & RLS](./S01-database-ddl-and-rls-matrix.md) · [S03 Contracts](./S03-contracts-rest-wire-events-mcp.md) · [S04 Access & ACL](./S04-access-tariffs-roles-and-dms-acl.md) · [S05 Safety & PRs](./S05-safety-invariants-quotas-and-upstream-prs.md)

---

## 1. Master Catalog of All 16 E2E Cross-Cell Flows (`E2E-01` .. `E2E-16`)

| Flow ID | Title | Participating Macro-Cells & Sidecars | Execution Pattern | Target Latency / SLA | Detailed Slice |
|---|---|---|---|---|---|
| **`E2E-01`** | `flex1.ru` Webhook & CLI `provision-sim` Account Provisioning Saga + 4 Presets | `control-plane` -> PG 19 (`WAL_LOG`) -> `crm-core` / `office-files` / `comms-social` seed | 12-state saga (`TX1 -> Tariffler -> Clone -> Hardening -> Seed -> TX2`), `#32` `DROP DATABASE WITH (FORCE)` | Clone+Seed `<= 15s` p95; watchdog resume `<= 15m`; P1 alert `> 1h` | [01-provisioning-and-tenancy-scenarios.md (§1–§2)](./flows/01-provisioning-and-tenancy-scenarios.md) |
| **`E2E-02`** | Golden Template Rotation, Canary Fleet Rolling Migrations & Backup Generation Fencing | `control-plane` -> PG 19 Primary/Standby -> `pgBackRest` -> External `RecoveryAnchor` | Expand/Backfill/Contract waves (`1% -> 10% -> 100%`), `WAIT FOR LSN`, logical rep `>50 GB` | Online DDL 5k DBs `~2.1m`; JIT dormant `<= 15s`; `>50 GB` cutover `<= 15s` | [01-provisioning-and-tenancy-scenarios.md (§3)](./flows/01-provisioning-and-tenancy-scenarios.md) |
| **`E2E-03`** | Cross-Account Identity Switch (`Н1–Н4`) & `<= 60s` Dual-Contour Revocation | `control-plane/GlobalIdentity` -> Redis 7 (3 stores) -> `crm-core` / `comms-social` | Shared IdP session + 45s Ed25519 Account Access Assertion (0 CP DB hits on hot path) | Switch `<= 120ms` p95; local revoke `<= 30s`; global revoke `<= 45s` (`<= 60s` SLA) | [01-provisioning-and-tenancy-scenarios.md (§4)](./flows/01-provisioning-and-tenancy-scenarios.md) |
| **`E2E-04`** | 6-Stage Fail-Closed Request Pipeline (Architecture A: Tx0 + Tx1 Fence & RLS) | Any Tenant Cell (`crm-core`, `office-files`, `comms-social`, `ai-gateway`) + Redis 7 + PG 19 | Tx0 `AzGuard` (`tx=0`) + Ed25519 `EntitlementSnapshot` -> Tx1 6-GUC CTE + `acc_epoch_fence` + `FORCE RLS` | Authz overhead `<= 8ms` p95; list 500k rows `< 150ms` p95; 0 CP DB RTT | [02-auth-role-switch-and-tariff-changes.md (§1)](./flows/02-auth-role-switch-and-tariff-changes.md) |
| **`E2E-05`** | Active Role Switch (`POST /api/v1/auth/switch-role`) & Cross-Cell Fan-Out | `crm-core` -> `comms-social` (Reverb) + `office-files` (Collab/Sheets) + `ai-gateway` (McpHub) | DSD `\|active_roles\|=1` Tx1 commit -> `ActiveRoleSwitched` fan-out (`terminate_connections`, `pv++`, HITL cancel) | Switch HTTP `<= 80ms` p95; WS/Collab/MCP revocation `<= 5s` (0 leaked bytes) | [02-auth-role-switch-and-tariff-changes.md (§2)](./flows/02-auth-role-switch-and-tariff-changes.md) |
| **`E2E-06`** | Tariffler Upgrade/Downgrade (`policy_epoch`), 14d Grace & Class B/C Quota Races | `control-plane/Entitlements` <-> `crm-core` + `office-files` + `comms-social` + `ai-gateway` | Ed25519 snapshot push + 14d `grace_over_quota` (0 auto-delete) + Class B 3-phase custody + Class C local lock | Epoch fan-out `<= 5s`; Class B Wire `<= 150ms` p95; Class C local TX `<= 10ms` | [02-auth-role-switch-and-tariff-changes.md (§3)](./flows/02-auth-role-switch-and-tariff-changes.md) |
| **`E2E-07`** | Omnichannel Conversation -> Request -> Lead/Deal -> `Commerz` B2B Quote Sync | `comms-social` -> `crm-core/Crm` <-> `crm-core/TenantCommerce` | Queue-First intake -> atomic JCS `RequestConversionService` -> unidirectional `QuoteSyncPort` (22% VAT, FX lock) | Webhook ACK `< 200ms`; conversion TX `<= 60ms` p95; timeline p95 `< 50ms` | [03-crm-tasks-approvals-and-dms.md (§1)](./flows/03-crm-tasks-approvals-and-dms.md) |
| **`E2E-08`** | Dynamic Task, DAG Cycle Guard (`#1`) & Weighted-Quorum Approval w/ Attendance OOO | `crm-core/{Tasks,DynamicProcesses,Attendance,OrgStructure}` + `tasks.sys_wakeups` | `pg_advisory_xact_lock` + PG 19 `WITH RECURSIVE CYCLE` + late-binding OOO deputy + `FOR UPDATE` quorum/SLA race | Task/vote TX `<= 50ms` p95; `sys_wakeups` SLA lag `< 30s` | [03-crm-tasks-approvals-and-dms.md (§2)](./flows/03-crm-tasks-approvals-and-dms.md) |
| **`E2E-09`** | Vaulter Entity Drive, Dual-Track PDF Render, 402-ФЗ Legal Hold (`423`), Live `pv` & `MeetingPairService` | `crm-core` <-> `office-files` + S3 + ClamAV + Typst/LO + Hocuspocus/Univer | `v_node_ancestors` + `NodeDeletionGuard` (`423`) + 4-vector `pv` fencing + single-TX `MeetingPairService` (GIST `#9`) | Typst render `~150ms`; OOXML+LO `<= 60s` cap; collab revoke `<= 5s`; pair TX `<= 40ms` | [03-crm-tasks-approvals-and-dms.md (§3)](./flows/03-crm-tasks-approvals-and-dms.md) |
| **`E2E-10`** | Dual-Contour Outbox -> Redis 7 Dirty-Set `ZMPOP` -> `FencedConsumer` -> Crash-Safe Reverb Fan-Out | All 5 Cells -> `integration` schema -> Redis 7 ZSET -> `comms-social` -> Reverb `:8081` | `SECURITY DEFINER` publish -> `afterCommit` ZSET -> `MAX_ATTEMPTS=12` + `out_of_order_deferrals` -> `UNIQUE(source_event_id, recipient_id)` | Dirty-Set relay p95 `< 500ms` (5k DBs); 10k Reverb broadcast p95 `< 2s` | [04-comms-feed-reverb-and-audit.md (§1)](./flows/04-comms-feed-reverb-and-audit.md) |
| **`E2E-11`** | Lazy Entity Discussion Provisioning, 3-Tier ACL Sync, `v{acl_version}` Rotation & `internal_whisper` Barrier | `crm-core` <-> `comms-social/{EntityDiscussions,Messenger}` + Proxyma + Reverb | `pg_advisory_xact_lock` + PG 19 `ON CONFLICT DO SELECT` + `FOR SHARE`/`FOR NO KEY UPDATE` rotation + 4-layer whisper barrier | Fast-path ACL `< 5ms`; Wire L3 `<= 150ms`; 0-byte WS revoke `<= 5s` | [04-comms-feed-reverb-and-audit.md (§2)](./flows/04-comms-feed-reverb-and-audit.md) |
| **`E2E-12`** | Company Feed `requires_ack`, Anonymous Poll (`k >= 5`), WORM Audit + RFC 6962 Merkle & 6-Phase GDPR/152-ФЗ Erasure | `comms-social/{CompanyFeed,EventsAudit,Notifications}` <-> `office-files` + `ai-gateway` | `#6`/`#7` CTE ack bypassing digests + physical ballot split `#5` + `pg_snapshot_xmin` Merkle seal + fail-closed 6-phase erasure (`423`) | Feed page p95 `< 50ms`; Merkle seal every `60s`/10k rows; HR ack target sync `<= 60s` | [04-comms-feed-reverb-and-audit.md (§3)](./flows/04-comms-feed-reverb-and-audit.md) |
| **`E2E-13`** | AI/MCP Progressive Discovery, Dual-Narrowing, 152-ФЗ PII Mask/Demask, ControLLM CAS, 2-Phase HITL & KnowKit RAG | `ai-gateway` <-> `control-plane/AiMetering` + `crm-core` / `office-files` / `comms-social` + `AgentHub` | 8 pinned + tail hydration (`>92%` cache hit) + 4-layer FIDES IFC + `dispatch_authorized===true && replayed===false && localCasAcquired===true` + boundary demask + HITL TTL 300s + 3-stage live ACL RAG | MCP discovery `<= 50ms`; streaming demask `<= 48B` buf; HITL commit TX `<= 80ms` | [05-ai-mcp-hitl-rag-and-verticals.md (§1)](./flows/05-ai-mcp-hitl-rag-and-verticals.md) |
| **`E2E-14`** | Pre-PSP Refund Freeze (`BilliumPaymentGateway::refund()` -> `Tariffler` D6 Freeze -> PSP -> Void/Reissue + 54-FZ + UKD) | `control-plane/{SaasBilling,Entitlements}` -> External PSP + KKT (54-FZ FFD 1.2) | Immutable `cmz_order_events` `paid_at` -> `trf_grant_freezes` pre-PSP -> atomic D6 replacement + live hold/freeze migration + durable Tx2 54-FZ/UKD intents | Pre-PSP freeze TX `<= 50ms`; 0 PSP calls on exhausted grant; `Unknown` held for `AbsenceCertificate` | [05-ai-mcp-hitl-rag-and-verticals.md (§2)](./flows/05-ai-mcp-hitl-rag-and-verticals.md) |
| **`E2E-15`** | SaaS Billing & Metering Loop (`Tariffler BillableFeed` -> `Billium usage.fact.v2` -> UPD 5.03 -> `AccountingMapper` -> `AiFina`) | `control-plane/{AiMetering,Entitlements,SaasBilling}` -> External `AiFina` GL | 15m completeness grace + Ed25519 `metering.usage.window_closed` -> `unit='credit'` Group B -> 5 `AccountingFactCategory` (`sourceFactRef`) -> daily Acc 62 `delta===0` | Completeness grace `15m`; draft grace `24h`; T+1 `03:00 UTC` Acc 62 recon `delta === 0` | [05-ai-mcp-hitl-rag-and-verticals.md (§3)](./flows/05-ai-mcp-hitl-rag-and-verticals.md) |
| **`E2E-16`** | Construction Vertical E2E (Object -> Request -> WO -> KS-2 Anti-Overbilling -> 421/пр Smeta -> UKЭP & `Proxyma` Joint Claim) | `crm-core/Construction` <-> `office-files` (Sheets/Templates/Hold) + `ai-gateway` (`AgentHub`/`Proxyma`) | Ordered `FOR NO KEY UPDATE` KS-2 trigger + atomic render+hold receipt + CF-Safe Worktree + client UKЭP + narrow `SECURITY DEFINER` `ai_pxm.claim_send_locked_v1` Joint Claim + `unknown_reconcile` | KS-2 sign TX `<= 60ms` (0 overbilling/deadlocks); 421/пр async `202`; 0 duplicate EDO POSTs | [05-ai-mcp-hitl-rag-and-verticals.md (§4)](./flows/05-ai-mcp-hitl-rag-and-verticals.md) |

---

## 2. Universal Execution Law: Tx0 / Tx1 Zero-I/O-in-TX & Sync Wire Depth `k <= 2`

Every mutating HTTP, Wire RPC, Queue job, Wakeup tick, and MCP `tools/call` across all 16 flows obeys four non-negotiable platform laws enforced by PHPStan (`W4`, `W12`), Deptrac (`Contracts -> []`), `LocalPortTransactionGuard`, and `WireClient::refuseInsideTransaction()`:

1. **Strict Tx0 / Tx1 Split (Architecture A — Zero 2nd Read-Only DB Connection):**
   - **Tx0 (`DB::transactionLevel() === 0`, 0 DB write locks held):** Identity verification, `SafeTenantRuntime` L1/L2 frame admission, local Ed25519 `EntitlementSnapshot` check (`TariffEntitlementRestriction(exemptsSuperAdmin: false)`), `AzGuard::authorize()` (executing its read-only authority lookup inside a dedicated short `BEGIN READ ONLY` `TenantSqlTransaction::readOnly()` / narrow `SECURITY DEFINER` `access.begin_authz_read_ctx(...)` setting the 6 verified GUCs, keeping the outer write handler at `transactionLevel() === 0` to avoid `authority_transaction` and PgBouncer transaction-pool deadlocks), RFC 8785 JCS canonicalization (`jcs-sha256-v1:<64hex>` in `varchar(96)` rejecting duplicate JSON keys and lone surrogates), pre-TX `WireClient` calls (`#[\NoDiscard]`, `FlexCrm-Deadline-Remaining-Ms`), `Tariffler::prepare*()`, ClamAV/S3 staging, and DNS resolution.
   - **Tx1 (`TenantSqlTransaction`, single PG 19 connection, short `< 100ms` lock hold):** Optional `SET TRANSACTION ISOLATION LEVEL` **first** (prevents SQLSTATE `25001`), 1-RTT 6-GUC + `public.tenant_binding` CTE (`flexcrm.{account_id,company_id,company_mode,visible_company_ids,actor_id,active_role_id}` + `flexcrm.active_role_slug` + `vaulter.tenant_id` in `office-files`), `pg_try_advisory_xact_lock` (busy -> immediate `409 command_in_progress`, 0 session `pg_advisory_lock`), narrow `SECURITY DEFINER` `access.verify_epoch_fence_v1()` check against `access.acc_epoch_fence` (0 raw `access.*` grants on non-crm runtime roles; drift -> rollback + `403 authorization_stale_revoked` or 1 retry / `409 wire_policy_epoch_changed`), domain mutations (`StateMachine::fire`, `TimelineWriter`, `access.consume_entity_quota_v1()` / `consume_account_quota_v1()`), atomic `integration.publish_event_v1()` / `carrier_intents` / `sys_wakeups`, COMMIT. Commands mutating `azg_*`/`acc_*` enter `AzGuard`'s joint host/authority root from `transactionLevel() === 0` and initialize the 6-GUC RLS context inside that root before first protected access. **ZERO HTTP, Redis, S3, ClamAV, PSP, KKT, LLM, or `fsync` I/O inside Tx1.**
   - **Post-COMMIT (Tx2 / Async):** `DB::afterCommit()` non-blocking `50ms` `ZADD NX` hint to Redis 7 Dirty-Account ZSET, `FencedConsumer` / `IntentWorker` external dispatch, Reverb broadcasts, and `ReceiptStore` `fsync`.
2. **Sync Wire Depth `k <= 2` Law:**
   - Synchronous cross-cell Wire chains are capped at **depth `k <= 2`** (`availability = 0.9995^2 = 99.90%`, P99 `~56ms`; `k = 3` degrades to `99.85%` / `~84ms` and is forbidden).
   - Read listings NEVER perform N+1 cross-cell Wire ACL calls (`~600ms` for 50 items); they query local Outbox ACL projections (`files.crm_entity_acl_entries`, `comms.msg_entity_subscriptions`, `~1.8ms` P95) and fall back to at most 1 batched RPC (`<= 200` refs, `<= 150ms` budget) on stale epochs or writes.
   - Heavy 3-hop paths (e.g., `crm-core -> ai-gateway -> office-files` for 421/пр smeta validation or DOCX/PDF batch rendering) MUST break synchronously at hop 1 (`HTTP 202 Accepted` + `integration` Outbox / `sys_wakeups`).
3. **Zero-Shared-TX Default Inside Multi-Module Cells (`apps/crm-core`) & Narrow Cross-Schema `SECURITY DEFINER` Seam (`L3-11`):**
   - Intra-cell `Local*Adapter` calls enforce `LocalPortTransactionGuard::refuseInsideTransaction()` identically to `WireClient`, keeping every module extractable via a 1-line DI binding swap.
   - Only narrowly allowlisted **core** atomic pairs in `architecture/manifests/in-tx-allowlist.json` (`#[InTransactionPort]`: `MeetingPairService` `Calendar <-> Crm`, `Crm <-> TenantCommerce` `QuoteSyncPort`) share Tx1 — and **zero** `#[InTransactionPort]` or raw cross-schema DML exemptions are permitted for `modules/verticals/*` (`W12`).
   - For the Construction `Proxyma` Joint Claim (`E2E-16`), `ConstructionOwnerAuthority` locks `vert_construction.cns_external_submissions FOR UPDATE` inside its own transaction and invokes the explicitly owned narrow **`SECURITY DEFINER`** database routine **`ai_pxm.claim_send_locked_v1(...)`** (`SET search_path = pg_catalog, ai_pxm, pg_temp`, `EXECUTE` granted narrowly to `crm_core_runtime`/`crm_core_worker`; **0 direct table grants on `ai_pxm.*`**). This keeps raw foreign-schema table access 100% denied (`SQLSTATE 42501` under `V6`) and preserves zero vertical cross-table DML exemptions (`W12`).
4. **Retry & Concurrency Discipline:**
   - Retries on transient PG serialization/deadlock/lock-timeout (`40001`, `40P01`, `55P03`) execute strictly **outside** the idempotency transaction (`RetryableTransactionException` passthrough in `WireKernel`).
   - Clients NEVER automatically retry `409 command_in_progress` without jittered backoff; `IntentWorker` NEVER resets expired `submitting` leases back to `pending` (strictly transitions `submitting -> uncertain` for reconciliation).

---

## 3. Dual-Contour Outbox vs Cross-Plane Routing Topology

FlexCRM separates **Contour A (Intra-Account)** messaging inside `acc_<hex>.integration` from **Contour B (Cross-Plane)** messaging between `flexcrm_control` and `acc_<hex>`, coordinated by a sharded Redis 7 Dirty-Account ZSET (`ZMPOP`) so 5,000 tenant DBs run with ~8 outbox worker processes (`p95 < 500ms`) instead of 20,000 QPS naive polling.

```mermaid
flowchart TB
    subgraph Plane1["Plane 1: Control Plane (flexcrm_control)"]
        CP_APP["apps/control-plane\n(Provisioning / GlobalIdentity / Entitlements / Billing / ControLLM)"]
        CP_OUT["integration.events & carrier_intents\n(Downlink Outbox: epoch_bumped, account.activated, revoke)"]
        CP_WIRE["WireClient Downlink\n(FlexCrm-Context + HMAC-SHA256 + JCS v1)"]
        CP_APP -->|"Tx1 atomic write"| CP_OUT
        CP_OUT -->|"IntentWorker (submitting -> uncertain)"| CP_WIRE
    end

    subgraph RedisBus["Redis 7 Coordination (AOF everysec, noeviction)"]
        ZSET["Dirty-Account ZSET\noutbox:dirty:shard_N (ZADD NX 50ms afterCommit)"]
        PUBSUB["Control Pub/Sub & Reverb Scaling\n(policy_epoch, vaulter:collab:control, Reverb)"]
        SWEEP["ReconciliationSweeper\n(300s safety net, 16.7 QPS across 5k DBs)"]
    end

    subgraph Plane2["Plane 2: Dedicated Tenant DB (acc_hex, 17 schemas)"]
        CELL_PROD["Producer Cell Tx1\n(crm-core / office-files / comms-social / ai-gateway)"]
        INT_SEC["integration.publish_event_v1()\n(SECURITY DEFINER, verifies session_user)"]
        T_OUT["acc_hex.integration\n(carrier_outbox xid8 -> events / deliveries daily partitions)"]
        UPLINK["Contour B Uplink\n(routing_scope = cross_plane -> carrier_intents 3-phase custody)"]
        FENCED["FencedConsumer\n(MAX_ATTEMPTS = 12, out_of_order_deferrals, Equal Jitter)"]
        CELL_CONS["Consumer Cell Tx1\n(Local ACL Projection / Audit / Reverb Pre-ACK Intents)"]

        CELL_PROD -->|"Atomic in Tx1"| INT_SEC
        INT_SEC --> T_OUT
        T_OUT -->|"Contour A: Intra-Account"| FENCED
        T_OUT -->|"Contour B: Uplink (StorageGauge, SeatRelease, Billing)"| UPLINK
        FENCED -->|"ackdelivery + carrier_inbox + domain effect"| CELL_CONS
    end

    CELL_PROD -. "afterCommit() ZADD NX" .-> ZSET
    SWEEP -. "missed hints" .-> ZSET
    ZSET -->|"Lua ZMPOP (MAX_BATCH=50, SLICE<=1500ms)"| FENCED
    CP_WIRE -->|"POST /internal/v1/* (k <= 2)"| CELL_CONS
    UPLINK -->|"Signed WireClient (k <= 2)"| CP_APP
    CP_APP -. "afterCommit() epoch/kill push" .-> PUBSUB
    CELL_CONS -. "IntentWorker post-COMMIT push" .-> PUBSUB
```

### Routing Selection Matrix

| Path | Direction | Mechanism | Failure Recovery |
|---|---|---|---|
| **Contour A (Intra-Account Async)** | `Cell X -> Cell Y` within `acc_<hex>` | `integration.publish_event_v1()` (`SECURITY DEFINER`) -> Redis Dirty-Set `ZMPOP` -> `FencedConsumer` -> `carrier_inbox` + `ackdelivery()` | Out-of-order increments `out_of_order_deferrals` (0 burn on `MAX_ATTEMPTS=12`); DLQ replay `integration.replay_dlq_v1()` (`<= 100`/call). Trigger-gated swap to **64-shard NATS JetStream** at sustained `> 200–500 eps`. |
| **Contour B Downlink (CP -> Tenant)** | `control-plane -> acc_<hex>` | `flexcrm_control.integration.carrier_intents` -> `IntentWorker` (`DEFAULT_LIMIT=1`) -> signed `WireClient` + Redis `policy_epoch` Pub/Sub | Anti-rollback `WHERE EXCLUDED.policy_epoch > current` (or same-epoch signed renewal strictly when `EXCLUDED.policy_digest = current` AND `EXCLUDED.issued_at > current`) on `org.org_entitlement_cache`; expired `submitting` moves to `uncertain` + idempotent replay (`jcs-sha256-v1:`). |
| **Contour B Uplink (Tenant -> CP)** | `acc_<hex> -> control-plane` | **Sync Class B/D (`SeatOccupancy`, `ControLLM` Wire v2):** S05 durable tenant intent Tx1 -> pre-TX `WireClient` (`k <= 2`) -> Tx2 finalize. **Async Telemetry (`StorageGauge`):** `carrier_intents` (`routing_scope='cross_plane'`). | Sync CP outage fails closed (`503`) for Class B/D mutations; async uplink retries with Equal Jitter until CP confirms idempotency key. |
| **Sync Intra-Plane Wire (`k <= 2`)** | `Cell X -> Cell Y` in Plane 2 | Signed `WireClient` (`FlexCrm-Context`, `FlexCrm-Context-Sig`, `FlexCrm-Deadline-Remaining-Ms`, `#[\NoDiscard]`, `refuseInsideTransaction()`) | Unified `150ms` SQL reserve: caller admission floor **`201ms`** (`201 - 50 = 151ms` forwarded > `150ms` reserve), receiver rejects `<= 150ms` (`504 deadline_exceeded`), `SET LOCAL statement_timeout = budget - 150ms` (`>= 1ms`); `409 command_in_progress` on concurrent duplicate; `409 wire_policy_epoch_changed` triggers max 1 Tx0 re-prepare. |

---

## 4. Granular Flow Specifications & Verification Traceability

| Slice File | Flows Covered | Primary Safety & Invariant Gates Verified | Related DDL / Contract / Safety Slices |
|---|---|---|---|
| **[01-provisioning-and-tenancy-scenarios.md](./flows/01-provisioning-and-tenancy-scenarios.md)** | `E2E-01`, `E2E-02`, `E2E-03` | `#29–#38`, `Н1–Н4`, `К1–К5`, `V1–V8`, `S21`, 4-factor `TestResourceGuard`, `recovery_generation` fencing | [DDL 01-CP](./ddl/01-control-plane.md) · [DDL 02-Org](./ddl/02-org-and-access.md) · [Contracts 01](./contracts/01-control-plane-and-tenancy.md) · [Safety 01](./safety/01-core-and-tenancy-invariants.md) |
| **[02-auth-role-switch-and-tariff-changes.md](./flows/02-auth-role-switch-and-tariff-changes.md)** | `E2E-04`, `E2E-05`, `E2E-06` | Architecture A Tx0/Tx1, DSD `\|active_roles\|=1`, FLS Anti-Oracle, `exemptsSuperAdmin: false`, Zero Auto-Delete, D6 Lock Order | [DDL 02-Org/Access](./ddl/02-org-and-access.md) · [Access 01](./access/01-tariff-catalog-and-quotas.md) · [Access 02](./access/02-rbac-abac-and-role-switching.md) · [Contracts 02](./contracts/02-org-access-and-tariffs.md) |
| **[03-crm-tasks-approvals-and-dms.md](./flows/03-crm-tasks-approvals-and-dms.md)** | `E2E-07`, `E2E-08`, `E2E-09` | `#1–#4`, `#8–#13`, `#19–#23`, `#39`, `#41`, `#43`, `Q29`, 402-ФЗ `HTTP 423`, `v_node_ancestors`, 4-vector `pv`, `MeetingPairService` | [DDL 03-CRM/Tasks](./ddl/03-crm-tasks-processes.md) · [DDL 04-Files](./ddl/04-office-files.md) · [Access 03-DMS](./access/03-dms-vaulter-and-entity-acl.md) · [Contracts 03](./contracts/03-crm-tasks-processes.md) · [Contracts 04](./contracts/04-office-files-and-templates.md) |
| **[04-comms-feed-reverb-and-audit.md](./flows/04-comms-feed-reverb-and-audit.md)** | `E2E-10`, `E2E-11`, `E2E-12` | `#5–#8`, `DB-11`, `S06`, `S07`, `S09`, `O1–O8`, `out_of_order_deferrals`, `UNIQUE(source_event_id, recipient_id)`, 4-layer whisper, RFC 6962 Merkle, 152-ФЗ/402-ФЗ erasure | [DDL 05-Comms/Audit](./ddl/05-comms-social-audit.md) · [Contracts 05](./contracts/05-comms-social-reverb-audit.md) · [Safety 02](./safety/02-domain-security-and-ai-invariants.md) |
| **[05-ai-mcp-hitl-rag-and-verticals.md](./flows/05-ai-mcp-hitl-rag-and-verticals.md)** | `E2E-13`, `E2E-14`, `E2E-15`, `E2E-16` | `#18`, `#24–#28`, `#39`, `#41`, Dual-Narrowing, 152-ФЗ `ai_pii_map` boundary demask, FIDES IFC, `dispatch_authorized===true && replayed===false && localCasAcquired===true`, `E2E-14` Pre-PSP freeze & hold migration, 22% VAT/UPD 5.03, KS-2 anti-overbilling, `ai_pxm.claim_send_locked_v1` Joint Claim | [DDL 06-AI/Vert/Ops](./ddl/06-ai-commerce-verticals-ops.md) · [Contracts 06](./contracts/06-ai-mcp-commerce-verticals-ops.md) · [Access 04-MCP](./access/04-endpoint-and-mcp-authorization-matrix.md) · [Safety 03-PRs](./safety/03-upstream-packages-pr-blueprint.md) |

> **Qualification Manifest:** The executable scenario definitions for Phase 02 (`provision-sim`) and Phase 10 (6-block acceptance harness) bind directly to [`examples/manifests/scenarios/flexcrm-scenario-manifest.json`](../examples/manifests/scenarios/flexcrm-scenario-manifest.json).
