# Flow Slice 03: CRM Intake to B2B Quote, Dynamic Tasks/Approvals, Vaulter DMS, Legal Hold & Meeting Pairing (`E2E-07` .. `E2E-09`)

> **Parent Hub:** [S02 E2E Flows Hub](../S02-e2e-flows-and-provisioning-scenarios.md)
> **Related Specs:** [DDL 03 CRM & Tasks](../ddl/03-crm-tasks-processes.md) · [DDL 04 Office Files](../ddl/04-office-files.md) · [Access 03 DMS ACL](../access/03-dms-vaulter-and-entity-acl.md) · [Contracts 03 CRM/Tasks](../contracts/03-crm-tasks-processes.md) · [Contracts 04 Office Files](../contracts/04-office-files-and-templates.md) · [Safety 02 Domain Invariants](../safety/02-domain-security-and-ai-invariants.md)
> **Cells Involved:** `apps/crm-core` (`Crm`, `TenantCommerce`, `Tasks`, `DynamicProcesses`, `Calendar`, `Attendance`, `OrgStructure`), `apps/office-files` (`DocumentVault`, `OfficeCollab`, `Spreadsheets`, `DocumentTemplates`), `apps/comms-social` (`Messenger`, `EntityDiscussions`).

---

## 1. `E2E-07`: Omnichannel Intake -> Request -> Lead/Deal -> `Commerz` B2B Quote Sync

This flow decouples transport threads (`crm_conversations`), unqualified commercial intake (`crm_requests`), optional `crm_leads` (`crm.lead_mode = false` default, zero conditional DDL), revenue pipelines (`crm_deals`), and unidirectional B2B quoting (`commerce.cmz_*` via `Crm\Contracts\QuoteSyncPort`, zero cross-schema SQL FKs).

```mermaid
sequenceDiagram
    autonumber
    participant Ext as External Channel (TG / WA / Email / Form)
    participant COMMS as apps/comms-social (OmnichannelSpace)
    participant CRM as apps/crm-core/Crm
    participant TCOM as apps/crm-core/TenantCommerce (Commerz)
    participant FILES as apps/office-files (Vaulter)

    Ext->>COMMS: Inbound webhook (HMAC verify < 200ms -> Queue-First 200 OK)
    COMMS->>CRM: Wire RPC resolve_inbound (Tx0 outside TX; H2 no auto-merge, H3 non-unique phone)
    CRM->>CRM: Tx1: UPSERT crm_conversations (match_confidence exact/fuzzy/none) + create crm_requests (status=new) + TimelineWriter -> COMMIT
    CRM-->>COMMS: conversation_id, request_id

    Note over CRM: Agent pulls queue via POST /conversations/claim-next (FOR UPDATE SKIP LOCKED) or claims (optimistic version)
    Note over CRM: POST /api/v1/crm/requests/{id}/convert (Idempotency-Key + RFC 8785 JCS input_hash)
    CRM->>CRM: Tx0: AzGuard + EntitlementSnapshot (crm.deals.max) + DuplicateMatcher (ACL-aware masked restricted hints)
    CRM->>CRM: Tx1: pg_try_advisory_xact_lock -> crm_idempotency_keys -> access.consume_entity_quota_v1() [PG 19 ON CONFLICT DO SELECT FOR UPDATE]
    alt crm.lead_mode === true
        CRM->>CRM: Tx1: StateMachine::fire (request->converted) + create crm_leads + crm_stage_history + crm_timeline (partitioned, NO DEFAULT)
    else crm.lead_mode === false (Default Direct Mode)
        CRM->>CRM: Tx1: StateMachine::fire (request->converted) + create crm_deals + crm_contact_company (ON CONFLICT DO SELECT) + crm_stage_history + TimelineWriter + publish crm.deal.created
    end
    CRM-->>FILES: Contour A Outbox: crm.deal.created -> provision Vaulter crm_entity Drive + sync files.crm_entity_acl_entries

    Note over CRM,TCOM: Unidirectional B2B Quote Sync (slot = app:tenant_commerce)
    TCOM->>TCOM: b2b_quote_requests -> b2b_staged_quotes -> b2b_negotiated_quotes (brick/money, 0 float, RU 22% VAT 22/122)
    TCOM->>CRM: #[InTransactionPort] QuoteSyncPort::attachSyncedQuoteItems() [locks crm_deals FOR UPDATE first]
    CRM->>CRM: Tx1: Set amount_mode=synced_quote, primary_quote_id, tcom_deal_quote_links (is_synced=true), replace crm_deal_items, lock fx_snapshot_locked=true, TimelineWriter -> COMMIT
    Note over CRM: Direct PUT /deals/{id}/items now rejected: 409 deal_items_locked_by_synced_quote
    TCOM->>TCOM: Convert quote -> cmz_orders + immutable commerce.tcom_order_fx_snapshots (FSBU 27/2021)
    CRM->>CRM: StateMachine::fire (deal -> won, set commerz_order_id). Reopen won->open now hard-blocked: 409 deal_locked_by_order
```

### Key Failure Modes, Math & SLA Targets (`E2E-07`)

- **Duplicate Convert Race (`T-CONC-01`):** `pg_try_advisory_xact_lock(crm.advisory_key('req_conv', request_id))` -> concurrent duplicate key returns `409 command_in_progress`; completed same key + same `input_hash` returns `200` cached receipt; same key + mutated payload returns `409 idempotency_payload_mismatch`; second distinct key fails FSM guard `409 request_already_converted`.
- **Lead Mode Toggle (`true -> false`):** Never auto-converts open leads destructively (avoids Bitrix24 failure mode). Enters `graceful_drain`: `POST /leads` returns `409 lead_mode_disabled`, open leads remain readable/convertible via optional async `batch_convert_to_deals` (50/batch), and `crm_conversion_funnel_daily` preserves `flow_mode IN ('direct','via_lead')`.
- **Exact Money & VAT (`#39`, `#41`):** Zero `float`; `brick/money` (`DefaultContext`, `RoundingMode::HALF_UP`), `MoneyAllocator` (`FloorToLargestRemainder`, tie-break `(r_i DESC, sort_order ASC)`), 2026 RU VAT `22%` (`22/122` exact rational — never `18.03%`, avoiding 278.69 RUB drift on 10M RUB).
- **SLAs:** Webhook ACK `< 200ms`; `RequestConversionService` Tx1 `<= 60ms` p95; partitioned `crm_timeline` keyset pagination (`LIMIT 51`) `< 50ms` p95 on 50M rows (`< 150ms` on 200M); rotten-deal detection event-driven via `tasks.sys_wakeups` using RF 2026 Decree `#1466` work calendar (paused during blocking approvals).

---

## 2. `E2E-08`: Dynamic Task, DAG Cycle Guard (`#1`) & Weighted-Quorum Approval with OOO

Tasks (`tasks.tsk_*`) and zero-DDL Strategy C Smart Processes / Workflows (`tasks.proc_*`) enforce strict FSM single-write-path (`#2`), single-assignee KPI (`#3`), instance-first DST-safe recurrence (`#4`), zero runtime DDL (`#19`), 10-rule `GraphValidator` (`#20`), trigger-pinned process versions (`#22`), and draft-only template installs (`#23`).

```mermaid
sequenceDiagram
    autonumber
    participant User as Task Author / Assignee
    participant TSK as crm-core/Tasks
    participant PROC as crm-core/DynamicProcesses
    participant ATT as crm-core/Attendance + OrgStructure
    participant WK as WakeupDriver (tasks.sys_wakeups)

    Note over User,TSK: 1. Dynamic Task & DAG Dependency Cycle Prevention (Safety #1)
    User->>TSK: POST /api/v1/tasks/{B}/dependencies (predecessor=A, type=FS, lag_minutes=0)
    TSK->>TSK: Tx0: AzGuard (tsk.task.edit) + validate same company & project
    TSK->>TSK: Tx1: pg_advisory_xact_lock(md5('tsk_dep:' || company_id)) -> check Class C cap <= 500 edges/project
    TSK->>TSK: Tx1: PG 19 WITH RECURSIVE ... CYCLE check from B -> A
    alt Cycle detected (even under concurrent A->B & B->A)
        TSK-->>User: ROLLBACK -> 422 tsk_dependency_cycle_detected
    else Acyclic
        TSK->>TSK: Tx1: INSERT tsk_task_dependencies + optional topological auto_schedule_dag (<=200 tasks) -> COMMIT (201)
    end

    Note over User,WK: 2. Submit Task -> Trigger Weighted-Quorum Approval with Attendance OOO Delegation
    User->>TSK: POST /api/v1/tasks/{id}/submit (ONLY actor_id === assignee_id; coassignee -> 403)
    TSK->>TSK: Tx1: StateMachine::fire (in_progress -> review) + validate proc_field_schemas stage required fields + emit tsk.task.submitted_for_review
    PROC->>ATT: Tx0 (late-binding ApproverResolver): resolve N:M dept head (explicit->is_primary->ltree walk) + Attendance::findActiveAbsences()
    Note over PROC,ATT: If Approver U1 has approved att_absences -> route to OOO deputy U2 (visit[] cycle check depth <= 3; cycle -> proc_incidents OOO_CHAIN_CYCLE)
    PROC->>PROC: Tx1: INSERT proc_instances (pinned version_id via trg_proc_instances_pin_version) + proc_approval_steps (quorum W=2/3) + proc_approval_assignments (acting_mode=ooo_deputy, absence_ref_id) + INSERT tasks.sys_wakeups (wfl_approval_escalate) -> COMMIT

    Note over User,WK: 3. Concurrent Approver Vote vs SLA Escalation Race
    par Human Vote (Deputy U2)
        User->>PROC: POST /api/v1/processes/approvals/{stepId}/approve
        PROC->>PROC: Tx1 Lock Order: proc_instances -> proc_approval_steps FOR UPDATE -> proc_approval_assignments -> sys_wakeups
        PROC->>PROC: Short-circuit check: W_app >= Q -> step=approved, cancel remaining slots (cancelled_short_circuit) + cancel sys_wakeups -> advance DAG token
    and SLA Escalation Tick
        WK->>PROC: Lease sys_wakeups (FOR UPDATE SKIP LOCKED + lease_token)
        PROC->>PROC: Tx1 Lock Order: proc_instances -> proc_approval_steps FOR UPDATE (WHERE EXISTS active lease)
        Note over PROC: Loser sees step already resolved -> marks wakeup obsolete (0 double token advance!) or HTTP returns 409 approval_slot_escalated
    end
```

### Critical Edge Cases & Failure Paths (`E2E-08`)

| Scenario | Enforcement & Outcome |
|---|---|
| **Coassignee attempts `submit`/`complete` (`#3`)** | Hard rejected `403 tsk_assignee_only`; `tsk_user_performance_daily` credits KPI exclusively to `tsk_tasks.assignee_id` (while `tsk_time_logs` tracks actual time per user and emits read-only `tsk.timelog.added` to `Attendance`). |
| **Workflow rejection & rework loop** | Never mutates prior rows: appends `round_no + 1` (default cap 10, max 25) per `rework_policy` (`restart_all` or `resume_from_rejecting_step`); `W_app + W_rem < Q` short-circuits rejection immediately and cancels remaining pending slots. |
| **Approver deactivated mid-approval (`org.user.deactivated`)** | Batched `sys_wakeups` handler (50 slots/tick) reroutes open assignments via OOO/deputy/`ltree` upward walk or opens `proc_incidents(APPROVER_DEACTIVATED)` and flags `tsk_tasks.needs_reassignment = true`. |
| **Manual delegation cycle (`A -> B -> A`) or depth `> 3`** | Rejected `422 approval_delegation_cycle` / `depth_exceeded` (enforced by `CHECK (cardinality(delegation_chain_ids) <= 3)` + SoD check). |
| **DST recurrence (`#4`) & Strategy C Smart Processes (`#19`)** | `tsk_recurrence_rules` iterates calendar dates in UTC `00:00Z`, assembles `(local_date, wall_time)` in IANA `tz_name`, deduplicates via PG 19 `INSERT ... ON CONFLICT DO SELECT RETURNING id, (OLD.id IS NULL)`. Smart Process writes sync static `proc_idx_{text,num,ts,uuid}` in Tx1 (0 `ALTER TABLE`, 0 `fld_ddl_ops`, p95 `< 150ms` at 500k records). |

---

## 3. `E2E-09`: Vaulter Entity Drive, Templates, 402-ФЗ Legal Hold, Live `pv` & `MeetingPairService`

### 3.1 Entity Drive Upload, Dual-Track PDF Render, 402-ФЗ Legal Hold (`HTTP 423`) & Live `pv` Fencing

```mermaid
sequenceDiagram
    autonumber
    participant Client as API / Collab Client
    participant CRM as apps/crm-core
    participant FILES as apps/office-files (Vaulter + Templates)
    participant AV_S3 as ClamAV >=1.5.5 + Zero-AGPL S3 CAS
    participant RENDER as office-files-worker (Embedded Typst / Node 26 OOXML + LO)
    participant HUB as collab-hub :1234 & sheets-realtime :3101

    Note over Client,AV_S3: 1. Staged Upload (Zero I/O in TX) + Limited Access Tree
    Client->>FILES: POST /api/v1/uploads/stage (TUS 8 MiB chunks <= 5 GiB)
    FILES->>AV_S3: Tx0: StorageGauge check -> ClamAV zINSTREAM (>=1.5.5, fail-closed) -> ext-sodium 4 MiB seekable XChaCha20-Poly1305 -> S3 PutObject (If-None-Match: "*")
    FILES->>FILES: Tx1 (SET LOCAL flexcrm.company_id & vaulter.tenant_id): BlobPins::pin (owner->blob) + v_nodes + v_node_ancestors (crosses_boundary) -> COMMIT + save WAL LSN to Redis (15s)

    Note over CRM,RENDER: 2. Dual-Track Document Render + Atomic 402-FZ Legal Hold (L3-04, L3-33)
    CRM->>FILES: Wire RPC (Tx0) office-files.templates.render_from_snapshot (idempotency_key=jcs-sha256-v1, frozen data_snapshot_jcs, legal_hold_policy={enabled:true, basis_code:fz402_art29, reporting_year:2026, retention_years:5})
    FILES->>FILES: Tx1: INSERT files.doc_render_jobs (status=queued, legal_hold_policy_json) -> COMMIT (202 Accepted; source record stays pending artifact receipt)
    FILES->>RENDER: Worker subprocess (outside TX): Track A Typst (--pdf-standard a-2b, 0 plugin()) OR Track B DocxZipArchiveGuard + Safe OOXML AST (0 eval/vm) + hardened LO >=26.2.7 (--network none, MacroSecurityLevel=4, 60s cap)
    RENDER-->>FILES: Immutable PDF/A-2b / DOCX -> ClamAV -> ext-sodium -> S3 CAS
    FILES->>FILES: Atomic Tx1 (Lock Order T->D->TreeLock->N->F->R->H): commit revision vaulter:{nodeId}:{revId}:{blobRef} AND INSERT files.doc_legal_holds (hold_until >= 2032-01-01T00:00:00Z, trigger blocks DELETE & shortening) + emit files.render.completed (with legal_hold_id) -> COMMIT

    Note over CRM,FILES: 3. Deletion Guard Enforcement (HTTP 423) & Retroactive Hold Placement
    Note over CRM,FILES: Standalone office-files.legal_hold.place remains available for retroactive holds on existing uploaded documents; statutory renders commit hold atomically in Step 2 above (zero unheld window!)
    Client->>FILES: DELETE /api/v1/nodes/{id} OR PurgeDriveStepAction (trusted tenant ref establishes SET LOCAL via set_config BEFORE looking up $drive->tenant_id)
    FILES->>FILES: FlexCrmNodeDeletionGuard checks doc_legal_holds under verified tenant context -> throws NodeLockedException (distinguishes unverifiable lookup from completed purge)
    FILES-->>Client: HTTP 423 legal_hold_active (zero rows mutated, zero S3 bytes touched)

    Note over FILES,HUB: 4. Live Room Revocation (4-Vector pv Fencing)
    FILES->>FILES: RestrictInheritance(inherit_grants=false) or ACL revoke or Legal Hold -> Tx1: update v_node_ancestors.crosses_boundary + bump v_collaboration_permission_versions (node:{doc_id} or drive:{id})
    FILES->>HUB: afterCommit: HSET vaulter:collab:pv:{company_id} (TTL 360s) + PUBLISH vaulter:collab:control
    HUB-->>Client: Close WS with 4403 FORBIDDEN (shouldConnect=false); any in-flight append/command rejected HTTP 409 STALE_PERMISSION_VERSION
```

- **Read-After-Write Replica Consistency (`ListAccessibleNodes`):** Primary stores `pg_current_wal_insert_lsn()` in Redis `flexcrm:acl_lsn:<company_id>:<user_id>` (`TTL 15s`). Before querying a replica, validate LSN regex `^[0-9A-Fa-f]{1,8}/[0-9A-Fa-f]{1,8}$` and execute top-level `WAIT FOR LSN '<lsn>' WITH (MODE 'standby_replay', TIMEOUT '200ms', NO_THROW);` (fallback to primary on timeout).
- **Encrypted Zero-Leak Download:** `ContentDelivery::directUrl()` refuses encrypted blobs; `GET /api/v1/files/{id}/stream` checks live `Ability::Download` + `active_role_id` + `scan_status='clean'`, issues `stream_grant` (`1..300s`), and streams HTTP 206 Range via `EncryptedReadStream` (23-byte `VAULTER-SECRETSTREAM-1\0` header + 4 MiB segments) inside `ContextRequestBoundary::send()` on dedicated `php8.6-fpm-stream` pool.
- **S3 GC Strict-Inequality Invariant (`L3-43`):** `GC_retention_hours > PITR_window_hours + 48h` (strict inequality — minimum whole-hour setting is **`217h`** for a `168h` PITR window, since `217 > 168 + 48 = 216`; CI gate `S3GcRetentionMathTest` explicitly rejects `216h` and accepts `217h`). Phase 1 marks `status='deleting'`, Phase 2 deletes S3 object outside TX and asserts `!exists()`, Phase 3 removes `v_blobs` row.

### 3.2 `MeetingPairService`: Atomic Calendar <-> CRM Pairing & GIST Anti-Overbooking (`#9`, `#13`)

`Calendar` (`office_ops.cal_*`) and `Crm` (`crm.crm_activities`, `crm.crm_timeline`) co-locate in `apps/crm-core` and use an explicit `#[InTransactionPort]` allowlist entry (`architecture/manifests/in-tx-allowlist.json`) for 1:1 meeting atomicity:

1. **Tx0 (`DB::transactionLevel() === 0`):** Verify `AzGuard` (`cal.event.create` + `crm.<entity>.edit`), confirm `cal_calendars.company_id === crm_entity.company_id` (mismatch -> `422 cross_company_pairing_forbidden`), reject recurring resource booking in v1 (`422 cal_resource_recurring_not_supported_v1`, Safety `#13`), and compute two-phase DST-safe `slot` (`[)` finite `tstzrange`).
2. **Tx1 (Single PG 19 TX, Strict Lock Order):**
   - Acquire `pg_try_advisory_xact_lock(9010, sha256_int4(pair_key))` (busy -> `409 command_in_progress`, 0 deadlocks on parallel Deal UI vs Calendar UI edits).
   - Always lock `office_ops.cal_events FOR UPDATE` **before** `crm.crm_activities FOR UPDATE`.
   - Upsert `office_ops.cal_events` + `cal_event_instances` + optional `office_ops.cal_resource_bookings` (enforcing PG 19 partial `EXCLUDE USING gist (resource_id WITH =, slot WITH &&) WHERE (status IN ('held','confirmed'))` -> SQLSTATE `23P01` mapped to `409 cal_resource_slot_conflict` stripping PG `DETAIL`; expired `held` rows self-healed inside TX on collision).
   - Upsert paired `crm.crm_activities` (`calendar_event_id`) + `crm.crm_activity_targets` + synchronous `TimelineWriter` (`crm_timeline` / `crm_timeline_targets`) + `tasks.sys_wakeups` (`cal.reminder.fire`).
   - Emit `cal.event.created` & `crm.activity.created` via `integration.publish_event_v1()` -> COMMIT (`<= 40ms` p95).
3. **External CalDAV / Google / MS Graph Sync (`#10`, `#12`):** Strictly 3-phase Zero-I/O-in-TX: Stage 1 HTTP pull outside TX -> Stage 2 Tx1 reconcile (`pg_try_advisory_xact_lock(9020, conn_key)`, JCS `last_synced_hash` echo-loop suppression, PG 19 `ON CONFLICT DO SELECT FOR UPDATE`) -> Stage 3 claim `cal_sync_outbound_intents` (`FOR UPDATE SKIP LOCKED`) -> COMMIT -> HTTP `PUT` (`If-Match`) outside TX. Secrets encrypted with `XChaCha20-Poly1305` + AAD (`account_id|connection_id|version`), audited daily at 180d/365d via `sys_wakeups`.
