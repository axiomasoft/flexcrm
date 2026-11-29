# Flow Slice 02: 6-Stage Authz Pipeline, Active Role Switching & Tariff/Quota Mutations (`E2E-04` .. `E2E-06`)

> **Parent Hub:** [S02 E2E Flows Hub](../S02-e2e-flows-and-provisioning-scenarios.md)
> **Related Specs:** [DDL 02 Org & Access](../ddl/02-org-and-access.md) · [Access 01 Tariffs & Quotas](../access/01-tariff-catalog-and-quotas.md) · [Access 02 RBAC/ABAC & Role Switch](../access/02-rbac-abac-and-role-switching.md) · [Contracts 02 Org/Access/Tariffs](../contracts/02-org-access-and-tariffs.md) · [Safety 01 Core Invariants](../safety/01-core-and-tenancy-invariants.md)
> **Cells Involved:** `apps/control-plane` (`Entitlements`), `apps/crm-core` (`AccessControl`, `OrgStructure`), `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`.

---

## 1. `E2E-04`: 6-Stage Fail-Closed Tx0/Tx1 Request Pipeline

Every authenticated API, Wire RPC, Queue job, and MCP request executes **Architecture A (Tx0 Prepare + Tx1 Fence & RLS)**. `AzGuard::authorize()` runs strictly at `DB::transactionLevel() === 0` (eliminating `invalid_configuration.authority_transaction`, 2× PG backend RAM overhead, and deterministic PgBouncer transaction-pool deadlocks).

```mermaid
sequenceDiagram
    autonumber
    participant Client as API / Queue / MCP Caller
    participant Boundary as ContextRequestBoundary + SafeTenantRuntime
    participant Redis as Redis 7 (tenant + central)
    participant Az as Tx0 Pipeline (Tariffler + AzGuard + FLS)
    participant PG as PG 19 acc_hex (cell_runtime NOBYPASSRLS)

    Client->>Boundary: Request (Bearer Ed25519 Assertion, X-Company-Id, X-Active-Role-Id)
    Note over Boundary,Az: === Tx0: Outer Write Handler at DB::transactionLevel() === 0 (Short BEGIN READ ONLY for AuthZ) ===
    Boundary->>Redis: Stage 1: Verify Ed25519 Assertion + revocation epochs + bind L1 acc_hex & L2 org_scope
    Boundary->>Redis: Stage 2: MGET ent:snap:v1:{acc} & ent:kill:v1:{acc}:{feat} (Ed25519 verify; fallback org_entitlement_cache: expires_at=+300s write ceiling, read_stale_until=+900s read ceiling)
    alt Feature blocked by Tariffler (exemptsSuperAdmin = false)
        Az-->>Client: 403 tariff_feature_disabled (RFC 9457 + upgrade_hint)
    else Invalid Ed25519 signature or unknown key_id
        Az-->>Client: 403 entitlement_unverifiable
    else Snapshot past expires_at (>300s write) or read_stale_until (>900s read)
        Az-->>Client: 503 entitlement_snapshot_stale
    end

    Az->>PG: Stage 3: Dedicated short BEGIN READ ONLY (access.begin_authz_read_ctx): verify single active role (acc_active_role_sessions, DSD |active_roles|=1) + AI Dual-Narrowing if MCP
    alt Active role revoked/archived
        Az-->>Client: 403 role_inactive (returns switchable_roles[], NO silent fallback)
    end
    Az->>Az: Stage 4: AzGuard::authorize() [CacheKeySaltProvider SHA-256] + FieldPolicyEnforcer Write & Query Anti-Oracle Guard
    alt Hidden/Masked field in ?filter/?sort/?agg
        Az-->>Client: 400 invalid_query_field (identical to nonexistent field)
    end
    Az->>Az: Stage 5: PreResolvedOrgScopeCompiler (N=0 deny, N=1 eq, 2..500 =ANY, >500 closure) + Resource/DMS ACL

    Note over Boundary,PG: === Tx1: TenantSqlTransaction (Single Connection, Zero Network/File I/O) ===
    Boundary->>PG: BEGIN; [SET TRANSACTION ISOLATION LEVEL if needed]
    Boundary->>PG: 1-RTT CTE: verify public.tenant_binding + SET LOCAL 6 GUCs (account_id, company_id, company_mode, visible_company_ids, actor_id, active_role_id, active_role_slug)
    Boundary->>PG: SELECT access.verify_epoch_fence_v1(actor_id, company_id, expected_epoch) [SECURITY DEFINER over acc_epoch_fence]
    alt Any epoch/session drift since Tx0
        PG-->>Boundary: ROLLBACK -> 403 authorization_stale_revoked (or 1 Wire retry -> 409 wire_policy_epoch_changed)
    end
    Boundary->>PG: Stage 6: Execute Domain SQL under PG 19 ENABLE+FORCE RLS (InitPlan + leading company_id Index Cond) + Outbox -> COMMIT
    Boundary->>Az: Post-Query FLS Recursive Allowlist Projector (Model::toArray banned)
    Boundary-->>Client: 200/201 Projected JsonResource
```

### Key Pipeline Guarantees & SLA Targets

| Stage | Mechanical Enforcement | Target Latency / SLA |
|---|---|---|
| **Stage 1–2 (Identity & Tariff, `L3-16`)** | Single Redis `MGET` (`EX 300` flat Ed25519 snapshot + `EX 300` kill-switch); single-flight `SET NX EX 3` pull on miss; L3 `org.org_entitlement_cache` fallback enforces **separate signed deadlines**: writes/mutations past **`expires_at` (`issued_at + 300s`)** fail closed with **`503 entitlement_snapshot_stale`**; reads survive up to **`read_stale_until` (`issued_at + 900s` = `15m`)** emitting `X-Entitlement-Cache-State: stale` and fail closed with **`503 entitlement_snapshot_stale`** beyond `900s`. Signature/key verification failure returns distinct **`403 entitlement_unverifiable`**. | `<= 2ms` p95 (0 CP DB queries) |
| **Stage 3–4 (Active Role & FLS)** | `CacheKeySaltProvider` (`PR-A1`) mixes `(account_id, company_id, principal_type, principal_id, active_role_id, role_revision, policy_epoch, access_epoch, org_scope_epoch, agent_id, tool_allowlist_hash)` into `PermissionSetCache::key()` (zero Odoo `#283301` cross-role poisoning). FLS Anti-Oracle inspects `?filter`/`?sort`/`?group_by`/`?distinct`/`?agg` AST recursively; `hidden` and `masked` fields return the exact same `400 invalid_query_field` as nonexistent fields. | `<= 4ms` p95 |
| **Stage 5–6 (Tx1 Fence & RLS)** | `access.acc_epoch_fence` PK `FOR SHARE` lookup `< 0.2ms`. Runtime RLS uses zero `OR` (`company_id = ANY((SELECT ...))` InitPlan + Index Cond, `0.06–0.31ms` for 1 company; `13–35ms` for 50–200 companies; `< 150ms` p95 on 500k deals). Stored generated `LEAKPROOF` columns (`email_lower`, `phone_e164`) preserve index pushdown under RLS. | `< 150ms` p95 (500k rows) |

---

## 2. `E2E-05`: Active Role Switch & Cross-Cell Revocation Fan-Out

FlexCRM enforces ANSI/INCITS 359 Dynamic Separation of Duty (**`|active_roles(session)| === 1`**). Switching from `company_admin` to `accountant` must immediately revoke elevated access across **all 4 tenant cells** — including already-open WebSockets, collaborative document editors, and AI/MCP sessions — with **zero leaked bytes**.

```mermaid
sequenceDiagram
    autonumber
    participant Client as Web/API Client
    participant CRM as apps/crm-core (AccessControl)
    participant OUT as integration Outbox + Redis ZSET
    participant COMMS as apps/comms-social (Reverb :8081)
    participant FILES as apps/office-files (Collab + Sheets)
    participant AI as apps/ai-gateway (McpHub + AgenTools)

    Client->>CRM: POST /api/v1/auth/switch-role (company_id, role_id = accountant)
    Note over CRM: Tx0: verify H1 membership, org.holding_mode if non-root, active non-revoked assignment, non-archived role
    CRM->>CRM: Tx1: UPSERT access.acc_active_role_sessions (active_role_id=accountant, session_epoch++, invalidated_at=NULL)
    CRM->>CRM: Tx1: bump access.acc_epoch_fence + write azg_audit_log (role.switched) + publish ActiveRoleSwitched (access.active_role.switched) -> COMMIT
    CRM-->>Client: 200 OK (active_role_id, role_code, role_revision, session_epoch, company_mode, ui_capabilities_hash)

    Note over OUT,AI: === Cross-Cell Asynchronous + Push Fan-Out (Target <= 5s, 0 Leaked Bytes) ===
    OUT->>COMMS: FencedConsumer: ActiveRoleSwitched (account_id, company_id, actor_id, session_epoch)
    COMMS->>COMMS: INCR Redis acl:u_ep:{actor_id} + DEL unread:badge:{actor_id}:* + enqueue disposition=clear
    COMMS->>COMMS: HTTP POST /apps/{appId}/users/{reverbUserKey}/terminate_connections (UsersTerminateController)
    Note over COMMS: Open Reverb sockets disconnected; client reconnects via jittered backoff + POST /api/v1/comms/sync/bootstrap

    OUT->>FILES: FencedConsumer: ActiveRoleSwitched
    FILES->>FILES: Tx1: UPDATE v_collaboration_permission_versions SET version=version+1 WHERE scope_key = subject:{actor_id}
    FILES->>FILES: afterCommit: HSET vaulter:collab:pv:{company_id} (TTL 360s) + PUBLISH vaulter:collab:control
    Note over FILES: Hocuspocus :1234 & Univer :3101 close live rooms with WS 4403 FORBIDDEN (shouldConnect=false); late edits rejected HTTP 409 STALE_PERMISSION_VERSION

    OUT->>AI: FencedConsumer: ActiveRoleSwitched
    AI->>AI: Tx1: UPDATE ai_hitl_approval_overlays SET status=invalidated_policy_drift WHERE initiator_actor_id=actor_id AND status=prepared_awaiting_hitl
    AI->>AI: Tx1: Revoke v_ai_run_delegations + write agentools source_fences & source_invalidation_receipts
    AI->>AI: Invalidate McpHub tools/list principal cache (forces rebuild under accountant role)
    Note over AI: Active agent thread returns HTTP 409 context_role_switched (requires isolated fork); MCP call returns 403 / -32602 ROLE_OR_POLICY_EPOCH_DRIFT
```

### Channel-Specific Role Switch & Failure Matrix

| Client / Channel | Role Binding Semantics | Failure / Revocation Behavior |
|---|---|---|
| **Web / SPA** | Authoritative in `acc_active_role_sessions`; requests pass `X-Company-Id` + `X-Active-Role-Id` | Header mismatch -> `409 active_role_mismatch`. 0 roles -> `403 no_active_role_in_company`. `>1` roles without session & no `is_default` -> `409 active_role_selection_required`. Active role revoked -> trigger sets `invalidated_at = clock_timestamp()` -> `403 role_inactive` + `switchable_roles[]`. |
| **API Key** | Pinned strictly to 1 `(company_id, role_id)` (partial unique index) | `POST /api/v1/auth/switch-role` -> `403 role_switch_forbidden_for_api_key`. |
| **OAuth 2.1 JWT** | Short-lived JWT (`<= 15m`) embeds `(company_id, active_role_id, session_epoch)` | Switch executes RFC 8693 Token Exchange revoking prior `jti`. |
| **Queue Jobs (`QueueContextBoundary`)** | Carries HMAC-signed `ExtensionRef('flexcrm:org_scope', ...)` with `active_role_id`, `role_revision`, `access_epoch` | Worker re-verifies live assignment in Tx0 + `access.verify_epoch_fence_v1()` in Tx1 -> throws fail-closed `RoleRevokedException` if switched/revoked. |
| **Last `company_owner` Lockout Race** | `DEFERRABLE INITIALLY DEFERRED` constraint trigger `acc_ura_prevent_last_owner_trg` (`SECURITY DEFINER`, `pg_advisory_xact_lock`, checks non-expiring owner) | Concurrent revocation of last 2 `company_owner`s: strictly 1 succeeds; 2nd rolls back with `P0001` mapped to RFC 9457 `403 lockout_prevented_last_company_owner`. |
| **Delegated Admin Escalation** | `RoleAdministrationService` (Tx0 + Tx1 revalidation inside `AzGuard` joint authority root) | Admin cannot grant perm/scope/FLS above own active role, cannot edit own active role, cannot assign/revoke role with lower `hierarchy_rank` (`company_admin` cannot call `wsp.member.remove` on `company_owner`). |

---

## 3. `E2E-06`: Tariffler Upgrade/Downgrade, Class B Custody & Class C Races

### 3.1 Tariff Upgrade / Scheduled Downgrade, Signed Renewal & 14-Day Zero-Deletion Grace (`L3-15`, `L3-16`)

```mermaid
sequenceDiagram
    autonumber
    participant Admin as Company Owner / Billing
    participant CP as apps/control-plane (Entitlements + SaasBilling)
    participant REDIS as Redis 7 (central + Pub/Sub)
    participant CRM as apps/crm-core (Tenant DB)
    participant FILES as apps/office-files (Collab/Sheets)

    alt Mid-Cycle Upgrade (solo -> smb_pro)
        Admin->>CP: Upgrade plan (immediate calendar-day ROUND_HALF_UP kopek proration via bcmath)
        CP->>CP: Tx1: Tariffler trf_assignment_revisions + delta AI credits max(0, new-old) + policy_epoch++
        CP->>CP: Build flat RFC 8785 JCS EntitlementSnapshot (decimal string limits or null=unlimited, policy_digest, expires_at=+300s, read_stale_until=+900s) + PureEdDSA Ed25519 sign -> cp_entitlement_snapshots + trf_outbox
        CP->>REDIS: afterCommit: SET ent:snap:v1:{acc} (EX 300) + SET ent:epoch:v1:{acc} (EX 86400) + PUBLISH policy_epoch
        CP->>CRM: Contour B Downlink Wire: sync_snapshot -> UPSERT org.org_entitlement_cache (new_epoch > current OR same-epoch renewal with identical policy_digest AND newer issued_at)
    else Periodic Same-Epoch Signed Renewal (Unchanged Policy)
        CP->>CP: Re-sign identical policy_digest at same policy_epoch with fresh issued_at, expires_at=+300s, read_stale_until=+900s
        CP->>CRM: Downlink refresh -> accepted ONLY if EXCLUDED.policy_digest === current.policy_digest AND EXCLUDED.issued_at > current.issued_at (prevents cache timeout without weakening rollback defense!)
    else Voluntary Downgrade (enterprise -> solo)
        Admin->>CP: Schedule downgrade -> billium-schedule marks downgrade_scheduled for current_period_end (0 mid-cycle negative UKD)
        Note over CP,CRM: At current_period_end: Tariffler flips slot, policy_epoch++, detects current > new limits -> sets account_billing_state = grace_over_quota (14 days)
        CP->>CRM: Downlink flat snapshot (grace_until = +14d, account_billing_state = grace_over_quota, grace_state = grace_over_quota)
        Note over CRM: Days 1..14: Banner + POST /api/v1/org/seats/reconcile open; ZERO automatic deletion of client data!
        Note over CRM: Day 15 (if still over quota): Deterministic auto-freeze (company_owner NEVER frozen; extra companies -> read_only_over_quota; excess seats -> frozen_over_quota; disabled app:* -> archive_read + export)
        CP->>FILES: Pub/Sub policy_epoch -> if vaulter.collab/sheets disabled, bump global pv -> WS 4403 terminate rooms
    end
```

- **Funding Mode & Unlimited Parity (`L3-15`):** `ProvisionAccountCommand` and Tariffler assignments enforce the closed 2-value enum **`funding_mode: pre_billing_stub | billium_ar`** (`pre_billing_stub` for Phase 03 / M1 pre-billing & `provision-sim` without Billium; `billium_ar` for Stage 2 / Phase 08 live SaaS billing; any other funding mode is rejected). Unlimited capacity is represented strictly as **`null`** (`limitMinor = null` mapping natively to `Tariffler` `RuleState::Unlimited`; `"-1"` sentinels are banned).
- **Mandatory `L3-16` Verification Matrix:** Test write-deadline rejection (`> expires_at = 300s` -> `503 entitlement_snapshot_stale`), stale read window (`300s..900s` with `X-Entitlement-Cache-State: stale`) and read rejection (`> read_stale_until = 900s` -> `503 entitlement_snapshot_stale`), signature tamper (`403 entitlement_unverifiable`), same-epoch renewal acceptance (identical `policy_digest` + newer `issued_at`) vs rejection (divergent `policy_digest` or older `issued_at`), downgrade to `grace_over_quota`, and epoch rollback rejection (`EXCLUDED.policy_epoch < current`).

### 3.2 Over-Quota Zero-Deletion Matrix (7 Deterministic Scenarios)

| Quota / State | Blocked Action & RFC 9457 `error_code` | Preserved Operations (Never Deleted!) |
|---|---|---|
| `org.companies.max` exceeded | Writes on non-primary companies -> `402 quota_company_frozen` (`read_only_over_quota`) | Primary company writable; frozen companies retain read & export under L2 RLS; background workers paused. |
| `org.seats.max` exceeded | Excess users -> `frozen_over_quota` (`402 quota_seats_exceeded` / `403 seat_frozen`) | Auto-keep order: `company_owner` (DB `CHECK` forbids freezing) -> `company_admin` (`created_at ASC`) -> others (`last_active_at DESC`). Authorship/audit preserved; admin reconciles via `POST /api/v1/org/seats/reconcile`. |
| `storage.gb.max` exceeded | New uploads -> `402 quota_storage_exceeded` | Downloads & non-held deletes open. `storage.legal_hold_bytes` (402-ФЗ WORM) is tracked in a separate `StorageGauge` series from `storage.active_bytes` so Legal Hold never deadlocks quota recovery. |
| `crm.deals.max` (Class C) | `POST` / import / unarchive -> `402 quota_exceeded` | `PATCH`, stage moves to `won`/`lost`, archive, and delete remain open. |
| Disabled `slot='app:*'` | Domain writes -> `403 tariff_feature_disabled`; MCP hides write tools | `archive_read` + `POST /api/v1/exports/vertical/{slot}` (`90d` readers, indefinite `company_owner`). |
| `ai.credits` exhausted | Paid LLM calls -> `402 ai_credits_exhausted` (unless explicit `trf_consents` overdraft up to cap) | 80%/95% alerts + `X-AI-Credits-Remaining-Minor` header; zero silent auto-upgrade. |
| `read_only_suspended` (D+14 unpaid) | All domain writes -> `402 account_suspended` (Dunning D+0/3/7/10; D+90 -> `archived_export_only`) | Billing portal payment & data export endpoints whitelisted. |

### 3.3 Class B `SeatOccupancy` `S05` 3-Phase Custody (`L3-01`) vs Class C `acc_quota_counters` Race Handling

1. **Class B (`org.seats.max`, `org.companies.max`, `ai.agents.max`, `vert.construction.objects.max` — `S05` Durable-First 3-Phase Remote Custody, 0 CP Calls on Reads):**
   - **Phase 1 (Tenant DB Tx1 — Commit Durable Intent BEFORE Calling Control Plane):** Inside `acc_<hex>` Tx1 (`lockForUpdate`), allocate a UUIDv7 `operation_id` and compute immutable RFC 8785 JCS `input_digest` (`jcs-sha256-v1:<64hex>`), inserting a durable tenant seat-acquisition intent (`org_seat_acquisition_intents` / `org_users` with `seat_state = 'acquiring'`, `activation_operation_id = operation_id`, `input_digest`) **BEFORE** issuing any Control Plane Wire call. COMMIT Tx1 (0 network I/O).
   - **Phase 2 (Remote Call Strictly Outside DB TX, `txLevel === 0`):** Tenant cell calls Control Plane Wire `cp.quotas.acquire_seat` (`Idempotency-Key = operation_id`, `X-FlexCrm-Content-Digest = input_digest`, `Tariffler` `SeatOccupancy::acquireSeat()` / `PR-6 PoolMode::Capacity` enforcing **D6 total physical lock order** -> 0 deadlocks on 20 concurrent connections). If quota full -> `402 quota_seats_exceeded`; if CP unreachable -> fail-closed **`503 billing_authority_unavailable`**. **NEVER clear tenant custody on `timeout`, `unknown`, or `409 command_in_progress`!**
   - **Phase 3 (Tenant DB Tx2 — Compare-and-Finalize, Reconcile, or Release):**
     - On confirmed remote commit (`seat_allocation_ref` returned): Tx2 compare-and-finalizes on `(id, account_id, seat_state = 'acquiring', activation_operation_id = operation_id)` activating the member/company row and persisting `seat_allocation_ref` (0 network I/O).
     - On terminal quota denial (`402`): Tx2 marks intent `failed_quota` (0 remote release needed).
     - On **process death immediately after Control Plane remote commit** (or ambiguous `unknown`/timeout): reconciler scans persisted `seat_state = 'acquiring'` rows, replays `cp.quotas.acquire_seat` with the persisted `operation_id` + `input_digest` to resolve remote status idempotently, and either finalizes in Tx2 (if business invariants still pass) or enqueues idempotent Contour B Uplink `carrier_intents` (`cp.quotas.release_seat` keyed by `operation_id`) if local finalization fails (e.g., unique email conflict). Mandatory chaos test: kill tenant worker immediately after CP remote commit and assert deterministic reconciliation with zero orphaned seats (`L3-01`).
2. **Class C (`crm.deals.max`, `crm.contacts.max`, `crm.pipelines.max`, `org.departments.max`, `tasks.templates.max` — Local Tenant DB Serialization, 0 CP Rows):**
   - **Tx0:** Read `CoverageDecision::$limitMinor` (decimal string or `null` for unlimited — never `"-1"`) from locally verified flat Ed25519 `EntitlementSnapshot`.
   - **Tx1:** Invoke narrow `SECURITY DEFINER` **`access.consume_entity_quota_v1(p_company_id, p_metric_key, p_limit_minor, p_delta)`** (or `access.consume_account_quota_v1(...)` for account-wide counters) executing PG 19 **`INSERT INTO access.acc_quota_counters (company_id, metric_key, current_count) VALUES ($1, $2, 0) ON CONFLICT (company_id, metric_key) DO SELECT FOR UPDATE`** (`DB::selectOne(..., useReadPdo: false)` — never locks high-churn domain tables like `crm_deals`!). When `p_limit_minor IS NOT NULL` and `current_count + delta > limit_minor`, rollback -> **`402 quota_exceeded`**; otherwise increment counter (`UPDATE ... RETURNING OLD.*, NEW.*`) and insert entity atomically.
   - **Reconciliation:** Nightly / 6h `WakeupDriver` index-only reconciler compares active count vs `access.acc_quota_counters.current_count` and records `last_drift_delta` without holding long locks. Concurrency guarantee: 2×10k parallel bulk imports at cap 5,000 admit strictly `<= 5,000` rows with 0 phantom leaks and rollback-safe counters.
