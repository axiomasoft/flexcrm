# Flow Slice 01: Provisioning (`flex1.ru` & `provision-sim`), Fleet Migrations & Cross-Account Tenancy (`E2E-01` .. `E2E-03`)

> **Parent Hub:** [S02 E2E Flows Hub](../S02-e2e-flows-and-provisioning-scenarios.md)
> **Related Specs:** [DDL 01 Control Plane](../ddl/01-control-plane.md) · [DDL 02 Org & Access](../ddl/02-org-and-access.md) · [Contracts 01 Tenancy](../contracts/01-control-plane-and-tenancy.md) · [Safety 01 Core Invariants](../safety/01-core-and-tenancy-invariants.md) · [Scenario Manifest](../../examples/manifests/scenarios/flexcrm-scenario-manifest.json)
> **Cells Involved:** `apps/control-plane` (`Provisioning`, `GlobalIdentity`, `Entitlements`), `apps/crm-core` (`OrgStructure`, `AccessControl`), `apps/office-files`, `apps/comms-social`.

---

## 1. `E2E-01`: `flex1.ru` Webhook & CLI `provision-sim` Provisioning Saga

Both production signups from `flex1.ru` (`POST /internal/v1/provisioning/accounts`, mTLS + HMAC-SHA256) and local/staging runs via `tools/bin/provision-sim run <preset>` execute the **exact same 12-state crash-safe saga** in `provisioning.cp_provisioning_sagas`. Zero shortcut seed paths exist.

### 1.1 Exact Sequence (`TX1 -> Tariffler -> WAL_LOG Clone -> tenant_binding -> Seed -> TX2`)

```mermaid
sequenceDiagram
    autonumber
    participant Trigger as flex1.ru or provision-sim
    participant CP as apps/control-plane
    participant TRF as Tariffler (entitlements)
    participant PG_CAT as PG 19 Control DB
    participant PG_CELL as PG 19 Cell Direct :5432
    participant ACC_DB as Cloned DB acc_hex

    Trigger->>CP: POST /internal/v1/provisioning/accounts (signup_key, owner, account, entitlements, scenario_preset)
    Note over CP: Tx0: verify HMAC/mTLS, stream-parse RFC 8785 JCS (UTF-16BE) over {signup_key, owner, account, entitlements, scenario_preset} excl. operation_id -> input_hash = jcs-sha256-v1
    CP->>PG_CAT: TX1: UPSERT cp_provisioning_sagas (signup_key, state=RECEIVED) + cp_identities (H1) -> COMMIT
    alt signup_key exists with different input_hash
        PG_CAT-->>Trigger: 409 signup_key_conflict (RFC 9457)
    else signup_key exists with same input_hash and state === COMPLETED
        PG_CAT-->>Trigger: 200 OK ProvisionedAccountReceipt (idempotent completed replay)
    else New admission or in-flight replay (same input_hash)
        PG_CAT-->>Trigger: 202 Accepted (saga_id, operation_id, state, status_url; webhook ACK < 200ms)
    end
    Note over CP: Async Saga Worker: acquire lease (TTL 5m, heartbeat 60s)

    CP->>TRF: Reserve plan/vertical/addon slots (funding_mode: pre_billing_stub | billium_ar, null=unlimited) + compute signed flat Ed25519 EntitlementSnapshot (policy_epoch=1)
    TRF-->>CP: Assignment receipt + signed snapshot -> state QUOTA_RESERVED
    CP->>PG_CAT: Select tenant_pg_clusters cell (database_count < 420) -> state CLUSTER_SELECTED

    Note over CP,PG_CELL: Zero open CP TX during DDL clone (direct non-pooled PDO :5432)
    CP->>PG_CELL: TemplateIntegrityVerifier::verify(template_flexcrm_vN) [live SELECT, NO ALLOW_CONNECTIONS=false]
    CP->>PG_CELL: CREATE DATABASE acc_hex TEMPLATE template_flexcrm_vN STRATEGY WAL_LOG
    Note over CP: state DB_CLONING -> POST_CLONE_HARDENED
    CP->>ACC_DB: REVOKE ALL/CREATE ON DATABASE/SCHEMA public FROM PUBLIC; GRANT cell roles
    CP->>ACC_DB: MarkerWriter::stamp() [MarkerWriter.php:35-49]: lock single template marker row in public.tenant_binding, verify template ref, UPDATE in-place -> resource_ref=account:uuid, incarnation, recovery_generation

    CP->>ACC_DB: Seed TX (org_maintenance): org_users (id=owner_identity_id), org_companies (ltree), org_departments, system acc_roles, base Vaulter Drives, Chatom spaces, org_entitlement_cache
    Note over CP: state SEEDED -> VERIFIED
    CP->>ACC_DB: PostgresBindingVerifier + V3 check (public.tenant_binding=1 account-bound row) + V4/V6 non-superuser RLS negative probe

    CP->>PG_CAT: TX2: cp_control_routes (route_state=active), cp_accounts (status=active, activated_at=now), cp_identity_accounts (is_owner=true), state=COMPLETED, emit tenancy.account.activated
    PG_CAT-->>CP: COMMIT
    Note over Trigger,CP: Caller learns activation via GET /internal/v1/provisioning/sagas/{id} or signed tenancy.account.activated webhook/event (clone+seed <= 15s p95)
```

- **HTTP Admission vs Activation Contract (`L3-14`):** `POST /internal/v1/provisioning/accounts` strictly measures and acknowledges **durable admission** (`202 Accepted` with `saga_id`, `operation_id`, `state`, and `status_url` in `< 200ms`); completed replays of identical `signup_key` + matching `input_hash` return **`200 OK`** with full `ProvisionedAccountReceipt` (`state = 'COMPLETED'`, `account_id`, `incarnation`, `activated_at`, `policy_epoch`); divergent replays return **`409 signup_key_conflict`**. Activation is exposed strictly through `GET /internal/v1/provisioning/sagas/{id}` and the `tenancy.account.activated` event — the initial `POST` never blocks for clone/seed (`201` retired).

### 1.2 12-State Machine, Failure Paths & Safety `#32` Compensation

- **States (`provisioning.cp_provisioning_sagas.state`):** `RECEIVED` -> `QUOTA_RESERVED` -> `CLUSTER_SELECTED` -> `DB_CLONING` -> `POST_CLONE_HARDENED` -> `SEEDED` -> `VERIFIED` -> `ACTIVATED` -> `COMPLETED`; failure states: `RETRY_CLEANUP`, `COMPENSATING`, `FAILED_COMPENSATED`.
- **Retry & Clean-Room Compensation (`#32` — Zero Half-Baked DB Patching):**
  - Any failure in `DB_CLONING`..`VERIFIED` when `attempt_count < 3` transitions to `RETRY_CLEANUP`:
    1. Pre-check physical fence, database OID verification, original claim & incarnation match, atomic exclusion of concurrent activation, plus 0 `pg_prepared_xacts`, 0 replication slots, and 0 subscriptions referencing `acc_<hex>` (`PR-T2` `dropUnactivated()`).
    2. Execute `DROP DATABASE IF EXISTS acc_<hex> WITH (FORCE)` via direct PDO (`:5432`, `activated_at IS NULL` strictly enforced — NO `PgDumpArchiveStore` required for unactivated DBs).
    3. Increment `attempt_count`, schedule backoff (`next_retry_at`), transition back to `DB_CLONING`.
  - When `attempt_count === 3` fails (or on fatal validation/capacity error in `QUOTA_RESERVED`/`CLUSTER_SELECTED`), transition to `COMPENSATING`:
    1. Drop unactivated `acc_<hex>` via `DROP DATABASE IF EXISTS acc_<hex> WITH (FORCE)` (`activated_at IS NULL` assertion).
    2. Release `Tariffler` slot reservations (`capacity_released = true` in `tenant_pg_resources`) and mark `cp_accounts.status = 'failed'`.
    3. Commit `FAILED_COMPENSATED` and emit operational alert.
- **Activated DB Deletion Guard:** Once `cp_accounts.activated_at IS NOT NULL`, `dropUnactivated()` hard-refuses. Deletion is strictly routed through `tenant-postgres` `LifecycleJournal` after verified `PgDumpArchiveStore` dump under `flexcrm_archiver` (exit code `0`, SHA-256 verified, stored off-node per Safety `#29`).
- **Watchdog & SLA Targets:**
  - Clone (`WAL_LOG`) + harden + seed + verify: **`<= 15s` p95** (`<= 5s` clone on NVMe, `<= 10s` seed + verify).
  - Lease TTL `5 min`, heartbeat `60s`. Watchdog scans `WHERE state NOT IN ('COMPLETED','FAILED_COMPENSATED') AND lease_expires_at < now()` every `60s` via `FOR UPDATE SKIP LOCKED` -> auto-resume SLA **`<= 15 min`**, P1 alert at **`> 1h`**.

---

## 2. Four Concrete `provision-sim` Presets & 4-Factor `TestResourceGuard`

`tools/bin/provision-sim` invokes the live `ProvisionAccountCommand` pipeline (marking `cp_accounts.is_sim_resource = true`, mapping M1 / Phase 03 pre-billing runs to `funding_mode: "pre_billing_stub"` and Stage 2 / Phase 08 billing runs to `funding_mode: "billium_ar"`, and encoding unlimited capacities strictly as `null` — never `"-1"`) and supports `run <preset>`, `verify <account_id>`, and `teardown <account_id>`.

| Preset Name | L1 DB Topology | L2 Org Structure | `Tariffler` Plan, Slots & Quotas | Identity / Role Configuration | Mandatory Post-Provision Verification (`provision-sim verify`) |
|---|---|---|---|---|---|
| **`solo_basic`** | 1 DB (`acc_<16hex>_sim_<8hex>`) | `org_mode = single`, 1 company, 1 root dept | `slot='plan'` `solo`; `org.holding_mode=false`, `org.companies.max=1`, `org.seats.max=5`, `storage.gb.max=10`, `crm.deals.max=1000`; `vaulter.{collab,sheets}=false`, all `app:*` disabled | 1 `company_owner` | `POST /api/v1/org/companies` (2nd company) -> `403 tariff_feature_disabled`; `POST /api/v1/docs/{id}/collab-token` -> `403`; `public.tenant_binding` valid; `V3` (`public.tenant_binding` = 1 account-bound row); `signup_key` admit `202` (`saga_id`+`status_url`) / completed replay `200` (`account_id`+`incarnation`) / conflict `409 signup_key_conflict`. |
| **`smb_pro`** | 1 DB (`acc_<16hex>_sim_<8hex>`) | `org_mode = single`, 1 company, **5 `ext.ltree` departments** (2 levels) | `slot='plan'` `smb_pro`; `org.seats.max=50`, `org.companies.max=3`, `storage.gb.max=100`, `crm.deals.max=50000`; `tasks.{dynamic_workflows,approvals}=true`, `vaulter.{collab,sheets,doc_templates_pdf}=true`, `soc.announcements.requires_ack=true`, basic AI credits | 6 users across `company_owner`, `company_admin`, `department_head`, `sales_manager`, `accountant`, `employee` (with N:M dept memberships) | `TenantRlsNegativeVerifier` under `crm_core_runtime`; `department_head` sees led subtree only; `accountant` FLS hides `margin` edits & sees only `contract_signed/invoice/won` deal stages. |
| **`holding_construction_ent`** | 1 DB (`acc_<16hex>_sim_<8hex>`) *(multi-company holding)* | `org_mode = holding`, **3-company `ext.ltree` tree** (`Holding Root -> GC Alpha + Subcontractor Beta`), 8 depts | `slot='plan'` `enterprise`; `org.holding_mode=true`, `org.companies.max=25`, `storage.gb.max=500`, `crm.deals.max=null` (unlimited); **`slot='app:construction'`** (`vert.construction.*`), **`slot='app:tenant_commerce'`** (`commerce.*`), **`slot='app:attendance'`** (`attendance.*`) | Custom cloned roles + multi-role user (`company_admin` + `accountant` + `cns_project_director`) + `cns_subcontractor_viewer` | Cross-company L2 RLS isolation (`42501`/0 rows); `POST /api/v1/auth/switch-role` swaps capabilities immediately; `cns_subcontractor_viewer` sees 0 rows in `cns_estimates*`; vertical activation `<= 200ms` with 0 runtime DDL. |
| **`cross_account_accountant`** | **2 separate DBs** (`acc_<16hex>_sim_<8hex>` x2) | `acc_alpha` (holding) + `acc_beta` (`smb_pro` independent company) | Distinct `Tariffler` plans/epochs per account (`enterprise` on `acc_alpha`, `smb_pro` on `acc_beta`) | **Single `cp_identities.id` (`Н1`)** linked via `cp_identity_accounts` to BOTH `acc_alpha` and `acc_beta` (`org_users.id === cp_identities.id`), same email/phone (`Н2/Н3`), invited via different `delivery_email` (`Н4`) | `POST /api/v1/auth/switch-account` swaps L1 DB routing cleanly; removing user from `acc_alpha` blocks `acc_alpha` in `<= 30s` while `acc_beta` stays 100% live (`#38`, `К1–К5`). |

### Single Conjunctive 4-Factor `TestResourceGuard` (`L3-10` — Prevents `P11.2` Dev-DB Wipe Repeat)

`provision-sim teardown`, `test-reaper`, and every destructive test/simulated-account DB drop (`migrate:fresh`, `TRUNCATE`, `DROP DATABASE`) execute the **exact same single conjunctive 4-factor predicate** (`TestResourceGuard::assertOwnedDestructiveTarget()`). **NO `local`/`staging` environment bypass and NO `is_sim_resource` `OR`-bypass exist.** All 4 factors MUST hold simultaneously, else abort immediately with exit code **`99`** before issuing any destructive SQL:
1. **`APP_ENV === 'testing'`** (hard-banned in `local`, `staging`, and `production`; tearing down non-testing simulated accounts MUST use standard archived offboarding via `LifecycleJournal` + `PgDumpArchiveStore`).
2. **Allowlisted Target Host:** Target DB host matches explicit allowlist env **`FLEXCRM_TEST_ALLOWED_DB_HOSTS`** (e.g., `127.0.0.1,localhost,postgres`).
3. **Independently Verified Physical DB Ownership (Conjunctive, NO `OR`):** Target physical DB name matches **`^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$`** **AND** live `pg_shdescription` (`shobj_description(oid, 'pg_database')` stamped post-clone by `GuardedPostgresProvisioner` via `COMMENT ON DATABASE "<db>" IS 'flexcrm-test-run:<TEST_RUN_ID>:kind=<cp|template|account>:pid=<pid>'`, because PG `CREATE DATABASE TEMPLATE` does NOT inherit database comments) matches the active `flexcrm-test-run:<TEST_RUN_ID>` prefix. (`cp_accounts.is_sim_resource === true` is an **additional** `provision-sim` precondition, never an alternative to physical name + `pg_shdescription` proof.)
4. **Per-Entrypoint Ownership Confirmation:** Interactive CLI `provision-sim teardown` requires explicit `--confirm-db=<exact_db_name>` matching target `database_name`; unattended `test-reaper` requires a verified dead-PID ownership receipt matching the `pid=<pid>` recorded in `pg_shdescription` and `/tmp/flexcrm-test-runs/<TEST_RUN_ID>.ndjson`.

> **Mandatory Negative Fixtures:** Every destructive entry point (`provision-sim teardown`, `test-reaper`, test harness) runs negative fixtures asserting exit code `99` on `APP_ENV=local`, `APP_ENV=staging`, non-allowlisted host (absent from `FLEXCRM_TEST_ALLOWED_DB_HOSTS`), missing/mismatched `pg_shdescription`, and `is_sim_resource=true` without a DB name matching `^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$` and post-clone database comment.

---

## 3. `E2E-02`: Golden Template Rotation, Canary Fleet Migrations & DR Fencing

### 3.1 Golden Template Rotation (`template_flexcrm_vN -> vN+1`)

Active templates are **never mutated in place**.

1. **Build:** `flexcrm_provisioner` creates empty `template_flexcrm_vN_plus_1_build` (`LOCALE_PROVIDER='builtin'`, `BUILTIN_LOCALE='PG_UNICODE_FAST'`, `ENCODING='UTF8'`).
2. **Migrate (`S21` compliant) & Seed Trusted Template Marker (`L3-41`):** Run ordered PHP migrations (`database/migrations/*.php`, `packman.schema.auto_load_migrations = false`) under cell `*_migrator` roles across all 17 schemas + `ext` (`ltree`, `btree_gist`, `pg_trgm`, `vector`), and create `public.tenant_binding` (owned by `cp_owner`) seeded with **exact cardinality = 1 trusted template marker row** (`singleton = true`, `protocol = 'tenant.binding/1'`, `owner_id = 'tenant-postgres'`, `resource_ref = 'template:template_flexcrm_vN_plus_1'`, `incarnation = <template-uuidv7>`, `recovery_generation = <32-hex>`). On every clone, real `MarkerWriter.php:35-49` locks that exact singleton row, validates it equals the trusted template marker, and updates it **in-place** to `resource_ref = 'account:<uuid>'` while keeping `owner_id = 'tenant-postgres'`.
3. **Verify & Sign:** Execute `tools/bin/db verify` (`V1..V8`: **`V3`** enforces `flexcrm_control.public` = 0 tables, `template_flexcrm_vN.public.tenant_binding` = **1 trusted template marker row**, and cloned `acc_<hex>.public.tenant_binding` = **1 account-bound row**; `V4` enforces `ENABLE + FORCE RLS` on all tenant tables; 0 cross-schema FKs; 0 `btree_gist` on `inet/cidr`; deterministic `schema_digest` hashing `pg_class` + `relrowsecurity`/`relforcerowsecurity` + `pg_attribute` + `pg_constraint` + `pg_index` + `pg_proc` + `pg_trigger` + `pg_policies`). Sign Ed25519 `TemplateManifest`.
4. **Harden & Cutover:** Rename to `template_flexcrm_vN_plus_1`. Execute `REVOKE CONNECT FROM PUBLIC; GRANT CONNECT TO flexcrm_provisioner, cp_migrator;` and block on PgBouncer/Odyssey.
   > **Critical Invariant:** Do **NOT** set `ALLOW_CONNECTIONS = false` on active `template_flexcrm_vN`! `TemplateIntegrityVerifier` connects live to the template DB on every `qualify()` / `createOrVerify()` call; `ALLOW_CONNECTIONS = false` rejects even superusers.
5. **Flip & Retire:** Atomically flip `provisioning.tenant_pg_templates` (`status = 'ready'` on `vN+1`, `'retired'` on `vN`). Drop `template_flexcrm_vN` only after `>= 24h` AND `0` active sagas referencing `vN`.

### 3.2 Canary Fleet Rolling Migration (`cp_fleet_migrations`)

All schema changes follow **Expand -> Backfill -> Contract** (app code compatible with schema `N` and `N-1`).

```mermaid
flowchart LR
    TPL["Phase 0: Build & Verify\ntemplate_flexcrm_vN+1 (V1..V8)"] --> W0["Wave 0: canary_1\n(1% active DBs, 15m soak)"]
    W0 --> G1{"Auto-Guard OK?\nerr<=1%, p99<=+30%,\nstandby lag<=2s"}
    G1 -->|"No"| PAUSE["Auto-Pause + Alert\n(status = paused)"]
    G1 -->|"Yes"| W1["Wave 1: canary_10\n(10% DBs, 30m soak)"]
    W1 --> G2{"Auto-Guard OK?"}
    G2 -->|"No"| PAUSE
    G2 -->|"Yes"| W2["Wave 2: rolling_100\n(max_concurrency_cell=4,\nthrottled to 1 if IOPS>70%)"]
    W2 --> DORM{"Dormant DB wakes?"}
    DORM -->|"status = dormant_behind"| JIT["JIT Migration <= 15s\n(else 503 Retry-After: 5)"]
    W2 --> DONE["Verify schema_digest\n-> cp_schema_states = synced"]
```

- **Lock & Timeout Discipline:** Each tenant migration runs on direct `:5432` (NEVER through PgBouncer transaction pooler) under `*_migrator` (`lock_timeout = 2s`, `statement_timeout = 60s`). SQLSTATE `55P03` (lock timeout) rolls back cleanly, increments `cp_schema_states.lock_timeout_retries`, and retries with jitter.
- **Throughput Target (5,000 DBs across 10 cells):** Online Expand DDL completes in `~2.1 min`; `CREATE INDEX CONCURRENTLY` (`$withinTransaction = false`) completes in `~13.0 min`.

### 3.3 Backup Generation Fencing & Cross-Cell Account Move

- **PITR Split-Brain Fencing (`recovery_generation`):** Every tenant request/worker verifies 4 generations match: external `RecoveryAnchor` (32-hex stored outside PGDATA/backup cohort, e.g., S3/consensus `RecoveryAnchor` SPI) === `tenant_pg_control.recovery_generation` === `cp_control_routes.recovery_generation` === `public.tenant_binding.recovery_generation`. Any mismatch fails closed with **`503 FENCED_RECOVERY_GENERATION`** and halts queue/billing/webhook workers until `RecoveryOperator::complete()` + `reopen()` quarantines in-flight `[PITR - 5m, now]` records and stamps `G_new`.
- **Cross-Cell Move Protocol A (`<= 50 GB`, freeze `<= 30 min`):** Lock fleet DDL (`cp_schema_states='migrating'`) -> create target DB (`PG_UNICODE_FAST`) -> `route_state='draining'` (`30s`) -> `'frozen'` (`503`) -> `REVOKE CONNECT` + `pg_terminate_backend` -> `pg_dump -U flexcrm_archiver -Fd -j 4 --compress=zstd:3 --statistics` -> `pg_restore -j 4` -> stamp `public.tenant_binding` (`incarnation_new` UUIDv7) -> verify `schema_digest` + PG 19 `WAIT FOR LSN` on target standby -> atomic `cp_control_routes` flip + Redis cache clear -> 72h source quarantine -> `PgDumpArchiveStore` + `DROP`.
- **Cross-Cell Move Protocol B (`> 50 GB`, cutover `<= 15s`):** Schema-only target DB -> source (`flexcrm_replicator`, PG 19 auto-promotes `effective_wal_level='logical'`): `CREATE PUBLICATION flexcrm_move_pub FOR ALL TABLES EXCEPT (TABLE public.tenant_binding), ALL SEQUENCES WITH (publish_generated_columns = 'stored')` -> target `CREATE SUBSCRIPTION ... (copy_data=true, streaming=parallel, binary=true, retain_dead_tuples=true)` -> at `< 1 MB` lag: `draining (5s)` -> `frozen`, revoke source runtime `CONNECT`, capture `pg_current_wal_lsn()` -> wait `latest_end_lsn >= src_lsn` -> **unconditional** `ALTER SUBSCRIPTION flexcrm_move_sub REFRESH SEQUENCES` (required due to PG 19's 32-value sequence WAL cache) -> wait `srsubstate = 'r'` -> drop subscription -> atomic `cp_control_routes` flip -> 72h source quarantine.

---

## 4. `E2E-03`: Cross-Account Identity Switch (`Н1–Н4`) & `<= 60s` Global Revocation

### 4.1 Cross-Account Identity Invariants (`Н1–Н4`) & 3 Isolated Redis 7 Stores

- **`Н1`:** `org.org_users.id === identity.cp_identities.id` (sole cross-DB link key; `org_users.id` has NO `DEFAULT`).
- **`Н2`:** Hard ban on auto-merge or auto-linking identity by email or phone.
- **`Н3`:** `phone` has NO `UNIQUE` anywhere; `email` is case-insensitive partial unique (`WHERE deleted_at IS NULL`).
- **`Н4` / `D40`:** Zero public `/register` endpoints inside CRM; `org.org_invitations.delivery_email` is delivery transport only — accepting an invite binds the currently authenticated `identity_id`.
- **3 Strictly Isolated Redis 7 Stores (`AOF everysec`, `noeviction`):**
  1. `cache.default` (`redis-tenant`, DB 0, prefix `t:{account_id}:`) — `CacheFacility` tenant data.
  2. `central` (`redis-central`, DB 1, prefix `cp:`, count === 1 per `TenantQueueRegistrar`) — revocation epochs, route maps, Ed25519 pubkeys.
  3. `session.store` (`'flexcrm_session'` named cache store in `config/cache.php` bound to `redis-session` DB 2, prefix `sess:`, `tenant.facilities.session = false`, `shared.session` owned by `control-plane/GlobalIdentity`) — prevents Laravel 13 cache flush wiping SSO sessions.

### 4.2 Switch-Account & Dual-Contour `<= 60s` Revocation Flow

```mermaid
sequenceDiagram
    autonumber
    participant Client as API Client (Accountant)
    participant IdP as control-plane/GlobalIdentity
    participant R_CENT as Redis 7 (central + session)
    participant CRM_A as crm-core (acc_alpha)
    participant CRM_B as crm-core (acc_beta)

    Note over Client,CRM_B: 1. Cross-Account Switch (0 CP DB queries on subsequent tenant requests)
    Client->>IdP: POST /api/v1/identity/switch-account (target_account_id = acc_beta)
    IdP->>IdP: Verify shared.session (redis-session) + cp_identity_accounts (status=active) + global_revocation_epoch
    IdP-->>Client: 200 OK + Ed25519 Account Access Assertion (TTL 45s, pinned EdDSA, identity_id, account_id, account_epoch)
    Client->>CRM_B: GET /api/v1/crm/deals (Bearer Assertion)
    CRM_B->>R_CENT: Local verify Ed25519 pubkey + check cp:rev:global:{id} & cp:rev:acc:{acc_beta}:{id}
    CRM_B->>CRM_B: SafeTenantRuntime enters acc_beta (0 CP DB queries) -> 200 OK

    Note over Client,CRM_B: 2. Single-Account Membership Removal (acc_alpha revoked, acc_beta stays LIVE)
    CRM_A->>CRM_A: Admin invokes DELETE /api/v1/org/members/{uid} (wsp.member.remove)
    CRM_A->>CRM_A: Tx1: org_users.status=removed + invalidate acc_active_role_sessions + emit identity.membership.revoked
    CRM_A->>R_CENT: afterCommit: DEL t:{acc_alpha}:user:{uid}:state (TTL <= 30s) + Reverb terminate_connections(acc_alpha)
    Note over CRM_A: Even if Outbox/CP link is down, acc_alpha blocks user in <= 30s!
    CRM_A->>IdP: Contour B Uplink: revoke_membership(acc_alpha, uid) -> cp_identity_accounts.status=removed, epoch++
    Client->>CRM_A: Request on acc_alpha -> 403 membership_revoked (<= 30s)
    Client->>CRM_B: Request on acc_beta -> 200 OK (unaffected)

    Note over Client,CRM_B: 3. Global Revocation (POST /api/v1/auth/logout-all or Refresh Token Reuse)
    IdP->>IdP: Tx1: cp_identities.global_revocation_epoch++, revoke all cp_idp_sessions & cp_refresh_tokens
    IdP->>R_CENT: afterCommit: SET cp:rev:global:{id} = new_epoch + Pub/Sub fan-out -> Reverb terminate all accounts
    Note over Client,CRM_B: Worst-case even under total Redis Pub/Sub outage: 45s Assertion TTL expires -> 401/403 (<= 60s SLA)
```

### 4.3 Failure & Edge-Case Handling

| Failure Scenario | Deterministic Behavior | SLA / Invariant |
|---|---|---|
| **Refresh token reuse detected** (stolen rotated token) | Immediately revoke entire `token_family_id`, revoke all `cp_idp_sessions`, bump `global_revocation_epoch++`, push Redis revocation | `<= 5s` typical, `<= 45s` worst-case (`#38`) |
| **Outbox / Control Plane unreachable during tenant `wsp.member.remove`** | Tenant commits `org_users.status = 'removed'`, drops `t:{acc}:user:{id}:state` (TTL `<= 30s`), terminates Reverb sockets for `acc_alpha`; Contour B `carrier_intents` replays to CP upon recovery | Blocked on `acc_alpha` in **`<= 30s`** without CP |
| **Support Impersonation (`cp_impersonation_grants`)** | Requires 4-eyes DB `CHECK (support_identity_id <> approved_by_identity_id)` and `CHECK (expires_at <= created_at + interval '4 hours')`; every action logs both `support_identity_id` and `target_identity_id` in `audit.sys_audit_log` | Zero silent impersonation |
| **Cross-account `identity.profile.synced` out-of-order delivery (`L3-06`)** | Cross-plane event carries strictly `{identity_id, profile_version}` (0 raw PII); tenant consumer fetches current fields via authenticated `POST /internal/v1/identity/fetch-profile` and executes LWW guard `UPDATE org.org_users SET ... WHERE id = $1 AND profile_version < $2` | Zero cross-plane PII; stale profile events safely ignored |
