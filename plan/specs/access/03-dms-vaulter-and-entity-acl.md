# S04.3 Hierarchical DMS (`Vaulter`), 402-ФЗ Legal Hold, Entity Discussions (`Chatom`), Feed (`SocKit`) & RAG (`KnowKit`) ACL

> **Parent Hub:** [`../S04-access-tariffs-roles-and-dms-acl.md`](../S04-access-tariffs-roles-and-dms-acl.md) · **Related:** [`01-tariff-catalog-and-quotas.md`](01-tariff-catalog-and-quotas.md) · [`02-rbac-abac-and-role-switching.md`](02-rbac-abac-and-role-switching.md) · [`../ddl/04-office-files.md`](../ddl/04-office-files.md) · [`../ddl/05-comms-social-audit.md`](../ddl/05-comms-social-audit.md) · [`../../decisions/04-dms-vaulter-office.md`](../../decisions/04-dms-vaulter-office.md) · [`../../examples/config/vaulter.php`](../../examples/config/vaulter.php)

---

## 1. Complete DMS ACL Matrix (`apps/office-files`, Schema `files`)

FlexCRM models all 7 document visibility scenarios over `axiomasoft/vaulter` (`74 v_*` tables, 12 `Ability` bits where `View != Download`, closed `RoleRegistry`: `previewer`, `reader`, `commenter`, `writer`, `organizer`, `owner`; creator receives **no** implicit `owner`; malware scan via **`Vaulter\Media\Contracts\Cas\ContentScanner`** implemented by **`Vaulter\Media\Content\ClamAvContentScanner`**; S3 GC retention strictly **`217h > 168h + 48h`**, `L1-09`/`L1-16`/`L3-43`) without any external ReBAC cluster:

| # | DMS Visibility Scenario | Vaulter Drive Profile & Grant Mechanism | `subjectsFor($actor)` Match | Isolation / Enforcement Guarantee |
|---|---|---|---|---|
| 1 | **Personal Documents** | `profile = 'personal'`, `driveOwner = (org_user, $userId)` | `org_user` | `resolve()` returns `owner` iff `$scope->driveOwner` matches actor; zero access for other users/admins without break-glass |
| 2 | **Company-Wide Folders & Docs** | `profile = 'company'`; root folder `v_node_grants` (`scope = 'subtree'`) to `(org_company, $companyId)` | `org_company` | Provisioned via **root `v_node_grants`** (NOT `resolve()`) so `inherit_grants = false` isolates confidential subfolders (see §3!) |
| 3 | **Department / Department Tree** | Subtree grant in `v_node_grants` to `(org_department, $deptId)` | `org_department` + all `ltree` ancestors (from `files.ref_org_departments`, `SELECT`-only for runtime) | Automatically inherits down department hierarchy; includes managed sub-departments when `dept_head_scope` flag is active |
| 4 | **Role-Based Folder Access** | Direct/subtree grant in `v_node_grants` to `(acc_role, $roleId)` | Strictly **1** `acc_role` = **`active_role_id`** | Switching `company_admin -> accountant` immediately revokes admin folders & terminates active WS rooms (`4403`) |
| 5 | **Named Users (Ad-Hoc Share)** | Direct `node` or `subtree` grant in `v_node_grants` to `(org_user, $targetUserId)` with optional `expires_at` | `org_user` | Checked online on every listing, stream (`stream_grant <= 300s`), and collab token mint |
| 6 | **Confidential Subfolder inside Shared Folder** | **Limited Access:** `SetNodeInheritanceAction` sets `v_nodes.inherit_grants = false` + explicit `v_node_grants` to authorized principals | Explicit grant on subfolder or descendant only | **Notion `No access` strict hiding:** zero `view=metadata` leakage in listing, FTS, or RAG; blocked by `v_node_ancestors.crosses_boundary = TRUE` |
| 7 | **Entity-Bound Docs (CRM Deal / Construction Object)** | `profile = 'crm_entity'` or `'vertical_object'`, projected by **`office_files_worker`** into `files.crm_entity_acl_entries` (`SELECT`-only for `office_files_runtime`, `L2-21`) | Synced to root-folder `v_node_grants` (if confidential subfolders exist) or drive-wide `resolve()` | `cns_subcontractor_viewer` restricted strictly to `/04_Фотофиксация/WO-<id>` (`inherit_grants = false` isolation) |

---

## 2. Closure Table `files.v_node_ancestors` & PG 19 `WAIT FOR LSN`

### 2.1 Closure Table & `crosses_boundary` Mathematical Invariant
`files.v_node_ancestors(tenant_id, drive_id, ancestor_id, descendant_id, depth, crosses_boundary)` (with command-specific `ENABLE + FORCE RLS` on `tenant_id = flexcrm.company_id`) replaces recursive CTEs and `ltree` on `v_nodes` (moving a 5,000-node subtree executes **1 `UPDATE` on `v_nodes`** + closure delta ~4.01 MiB WAL, zero `pg_trgm` churn on `v_nodes`).

- **Exact Invariant:** For `(a, d)`: `depth = 0 ⇒ crosses_boundary = FALSE`. For `depth > 0`, `crosses_boundary = TRUE ⇔ ∃ x ∈ (a → ... → d]` with `x.inherit_grants = FALSE`.
- **Non-Recursive `MoveNode(X, P_new)` Cross-Edges:**
  `cb(anc, desc) = cb(anc, P_new) OR (NOT X.inherit_grants) OR cb(X, desc)`
- **Non-Recursive `RestrictInheritance(X, FALSE)`:** Set `cb = TRUE` for `(strict_anc(X), sub(X))`.
- **Non-Recursive `RestrictInheritance(X, TRUE)`:** Set `cb = cb(anc, parent(X)) OR cb(X, desc)` for `(anc(parent(X)), sub(X))`.
- **Verified Real Schema Index Correction:** Real `files.v_node_grants` (`DriveSchema.php:345-372`) has **NO `drive_id` column** and names the role column **`role_key`** (NOT `role`). Covering index:
  `idx_v_node_grants_tenant_subject_node ON files.v_node_grants (tenant_id, subject_type, subject_id, node_id) INCLUDE (scope, role_key, expires_at)` — drive scoping joins through `files.v_node_ancestors a WHERE a.tenant_id = $1 AND a.drive_id = $2 AND a.crosses_boundary = FALSE`.

### 2.2 PG 19 `WAIT FOR LSN` Read-Replica Consistency
After `COMMIT` of any grant, `MoveNode`, `RestrictInheritance`, or `switch-role` mutation, primary stores `pg_current_wal_insert_lsn()` in Redis `flexcrm:acl_lsn:<company_id>:<user_id>` (`TTL = 15s`). Before executing `ListAccessibleNodes` or RAG ACL checks on a read replica:
1. Validate LSN strictly against `/^[0-9A-Fa-f]{1,8}\/[0-9A-Fa-f]{1,8}$/` (PG 19 forbids `$1` bind params in `WAIT FOR LSN`).
2. Execute at top level before transaction/snapshot:
   `WAIT FOR LSN '<lsn>' WITH (MODE 'standby_replay', TIMEOUT '200ms', NO_THROW);`
3. If replay times out or node is not in recovery, route transparently to primary (0 stale ACL reads).

---

## 3. Explicit Rejection of `PR-V1` (`DENY`) & Real `AccessResolver::can()` Workaround

### 3.1 Why Upstream `PR-V1` (Explicit `effect = 'deny'`) Is Permanently REJECTED
1. **Breaks Monotonicity:** Real `Vaulter\Drive\Access\AccessResolver` is `final` and strictly monotonic (bitwise OR across 12 `Ability` bits).
2. **Query Performance Collapse:** Arbitrary `DENY` forces `NOT EXISTS` anti-joins across all ancestor × subject pairs on 100k-node listings.
3. **Ambiguity & Fail-Open Hazard:** Same-depth conflicts (department allow vs user deny vs active role allow) become order-dependent and fail-open when a sibling group receives a new parent grant (known filename-search leak class in ownCloud oCIS).
4. **Superior Alternative:** Google Drive **Limited Access (`inherit_grants = false`)** + Notion `No access` strict hiding via `v_node_ancestors.crosses_boundary` is strictly monotonic, O(1) indexable, and 100% leak-free.

### 3.2 Critical Real-Code Workaround for `AccessResolver::can()` (`AccessResolver.php:96-105, 155-204`)
> **Verified Real-Code Finding:** In `AccessResolver.php`, bits returned by `$driver->resolve()` (`$roleBits`) are **unconditionally OR'd** onto every node in the drive (`$bits | $roleBits`), **BYPASSING `inherit_grants = false`**!

To guarantee **100% set equivalence** between SQL `ListAccessibleNodes` and per-node `AccessResolver::can(Ability::View)` (enforced by randomized property CI test):
1. **`company` Drives:** `resolve()` MUST return `null` for standard users (`override()` returns `Effect::Deny` if actor lacks `office_files.company_drive.read`). General company/department access is granted via **`v_node_grants (scope = 'subtree')` on the drive root folder(s)** so `inherit_grants = false` isolates confidential subfolders consistently in both SQL and PHP!
2. **`crm_entity` / `vertical_object` Drives:** Whenever confidential subfolders inside a deal/object drive must exclude general deal/object participants, sync `files.crm_entity_acl_entries` into **root-folder `v_node_grants` (`scope = 'subtree'`)** and return `null` from `resolve()`. (Only drives with zero confidential subfolders may return drive-wide roles from `resolve()`, matching Branch 2 of `ListAccessibleNodes`.)
3. **Break-Glass Compliance (`office_files.compliance.break_glass`):** `resolve()` returns `new Decision($roles->get('reader'))` (read-only across `inherit_grants = false`) — **NEVER** `Effect::Allow` from `override()` (which resolves to `GrantSet::superAllowed()`, granting Delete/Purge!).

---

## 4. `EnumeratingAzGuardPermissionDriver` & `SELECT`-Only ACL Projections (`L1-09`, `L2-21`)

Standard `final Vaulter\AzGuard\AzGuardPermissionDriver` (`AzGuardPermissionDriver.php:79`) declares `NonEnumeratingPermissionDriver`, and `PermissionDriverManager.php:134-151` treats its capability as non-enumerating — causing `GrantNodeAccessAction` to throw `UnenumerableGrantSubjectException` on any company, department, or role grant.

### 4.1 Upstream `EnumeratingAzGuardPermissionDriver` & Host 4-Method Contract (`L1-09`)
- **Upstream `P0.4` PR (`vaulter-azguard`):** Introduce public **`Vaulter\AzGuard\EnumeratingAzGuardPermissionDriver`** (explicit enumerating capability API implementing **`Vaulter\Drive\Contracts\Access\PermissionDriver`** — exact verified interface under `Drive\Contracts\Access`, NOT `Drive\Contracts\PermissionDriver` — plus `EnumeratesRoleSubjects`, accepting injected `SubjectEnumerator` by composition rather than subclassing `final AzGuardPermissionDriver`).
- **Host Wiring (`apps/office-files`, zero PHP imports from `apps/crm-core`):** Binds `FlexCrmSubjectEnumerator` into `EnumeratingAzGuardPermissionDriver` (and pins `NodeDeletionGuard` to single canonical FQCN **`FlexCrmNodeDeletionGuard`** + **`Vaulter\Media\Contracts\Cas\ContentScanner`** → **`Vaulter\Media\Content\ClamAvContentScanner`** in `examples/config/vaulter.php`, `L1-09`), enforcing `Relation::enforceMorphMap()` (required by `RegisteredSubjectType`) over local Eloquent projections `files.ref_org_{users,companies,departments}`, `files.ref_org_members`, `files.ref_acc_roles`, and `files.crm_entity_acl_entries`:
  1. **`subjectsFor(Authorizable $actor): array`:** Resolves `OrgScopeContext` via `OrgScopeContextResolver` and emits strictly `[Subject::make('org_user', $u), Subject::make('acc_role', $activeRoleId), Subject::make('org_company', $c), ...$deptAndLtreeAncestors]`. **Fail-closed `[]`** if `active_role_id === null` or `company_id !== tenant_id`. Inactive roles are NEVER included.
  2. **`override(Authorizable $actor, AccessScope $scope): ?Effect`:** Returns `Effect::Deny` on tenant mismatch, missing `active_role_id`, disabled tariff, or missing `office_files.company_drive.read`. Never returns `Effect::Allow` for read-only break-glass.
  3. **`resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision`:** Runs once on actor's `org_user` subject: `personal` owner → `owner`; `company` `office_files.company_drive.manage` → `organizer`; `office_files.compliance.break_glass` → `reader`; normal users → `null` (relying on root `v_node_grants`).
  4. **`canCreateIn(Authorizable $actor, AccessScope $scope): bool`:** Verifies active role capability + drive profile write allowance.
- **Strict Projection Privilege Split (`L2-21`):** `office_files_runtime` holds **`SELECT`-only** privileges on `files.ref_org_{users,companies,departments}`, `files.ref_org_members`, `files.ref_acc_roles`, and `files.crm_entity_acl_entries` (zero `INSERT`/`UPDATE`/`DELETE` grants and excluded from runtime write RLS policies). Only the authenticated Outbox projection consumer role **`office_files_worker`** receives write privileges under its dedicated worker policy — ensuring the HTTP role consuming ACLs can NEVER tamper with its own authorization inputs.
- **Dual GUC Sync:** `TenantSqlTransaction::run()` in `apps/office-files` sets `flexcrm.*` AND `vaulter.tenant_id` in one parameterized `SELECT pg_catalog.set_config(...)` CTE so `RlsPolicyBuilder` and host `files.*` policies operate in lockstep.

---

## 5. 4-Vector Live Revocation Across Hocuspocus & `@vaulter/sheets-realtime`

To revoke active browser WebSocket sessions within seconds (0 committed unauthorized edits) across both `@vaulter/collaboration-hub` (Hocuspocus v4 `:1234`, Protocol 2 immediate append, `strict_profile = true`) and `@vaulter/sheets-realtime` (Univer OSS `1.5.2` `:3101`), `v_collaboration_permission_versions` is extended from 2 vectors to a **4-vector tuple `pv = (drive_v, node_v, subject_v, global_v)`**:

| Vector Key (`scope_key`) | Trigger Events | Scope Affected |
|---|---|---|
| `drive:<drive_uuid>` | Drive ACL change, `crm_entity_acl_entries` update, bulk `MoveNode` (`>50` active rooms) | All rooms in drive |
| `node:<doc_uuid>` | Node/ancestor `v_node_grants` change, `RestrictInheritance`, targeted `MoveNode` (`<=50` rooms), Legal Hold placed | Specific document / sheet room |
| `subject:<user_uuid>` | **`POST /api/v1/auth/switch-role`**, dept change, role revoke, Control Plane user deactivation | All active rooms of that user |
| `global` | Tariff downgrade (`vaulter.collab = false` / `vaulter.sheets = false`), account suspension kill-switch | All active rooms in company |

### 5.1 Propagation, Mid-Handshake Closure & Server-Side `pv` Fencing
1. **Post-COMMIT Control Broadcast:** Update Redis hash `vaulter:collab:pv:<company_id>` (`TTL = 360s`, strictly `> 300s` max HS256 JWT `exp`) and publish JSON control frame on Redis Pub/Sub `vaulter:collab:control` (0 document bytes in Redis).
2. **Hocuspocus (`@vaulter/collaboration-hub`):** Extend `registry.js` `controlMark` (`mark()`/`controlledSince()`) to track `subjectControlAt` and `nodeControlAt` (closing Hocuspocus v4 `#1168` `onAuthenticate` race) + re-check 4-vector watermark in `afterLoadDocument` before `SyncStep1` and in `beforeHandleMessage`.
3. **Univer Sheets (`@vaulter/sheets-realtime`):** Add `vaulter:collab:control` Redis Pub/Sub subscriber to `server.ts` (replacing 60s `REVALIDATE_MS` polling with instant room ejection).
4. **Server-Side Append Fencing:** `HubAppendController`, `HubCommandController`, and `AppendWorkbookMutation` verify client 4-tuple `pv` against current `v_collaboration_permission_versions` → mismatch returns **`HTTP 409 STALE_PERMISSION_VERSION`**.
5. **Verified Close Codes (`rooms.js`):** `4403` (`FORBIDDEN` — revoked/`switch-role`/tariff off → **`shouldConnect = false`**, wipe local unsaved buffer, re-query `/capabilities`); `4001` (`TOKEN_EXPIRED` → 1× token refresh); `4404` (`DOCUMENT_GONE`); `4409` (`EPOCH_CHANGED` → destroy local `Y.Doc`/`FWorkbook`, clean `SyncStep1`); `4412` (`HANDOFF`); `4503` (`DRAINING`).

```mermaid
sequenceDiagram
    participant CRM as "apps/crm-core (switch-role / ACL change)"
    participant OF as "apps/office-files (Tx1)"
    participant Redis as "Redis 7 (pv hash 360s + vaulter:collab:control)"
    participant Hub as "Hocuspocus :1234 & Sheets-Realtime :3101"
    participant Browser as "Connected Browser Room"

    CRM->>OF: "Wire RPC: office-files.acl.bump_permission_version (subject:user_id)"
    OF->>OF: "Tx1: UPDATE v_collaboration_permission_versions (version++) + COMMIT"
    OF->>Redis: "HSET vaulter:collab:pv:cid (EX 360) + PUBLISH vaulter:collab:control"
    Redis->>Hub: "Control event (subject:user_id, new_v)"
    Hub->>Hub: "registry.js mark(subject) + disconnect matching sockets"
    Hub-->>Browser: "WS Close 4403 FORBIDDEN (shouldConnect = false)"
    Browser->>OF: "In-flight collab/append with stale pv"
    OF-->>Browser: "HTTP 409 STALE_PERMISSION_VERSION (0 bytes committed)"
```

---

## 6. 402-ФЗ Legal Hold (`files.doc_legal_holds`) & `PurgeDriveStepAction` Pre-Lookup `set_config` Fix (`L1-08`, `L2-22`, `L2-23`)

- **Upstream `NodeDeletionGuard` SPI (`P0.4`):** Invoked inside the deletion TX on **ALL 5 Vaulter deletion paths**: `TrashNodeAction`, `PurgeNodeAction`, `DeleteDriveAction`, `PurgeDriveStepAction::finish`, and `DeleteFileRevisionAction`. Host **`FlexCrmNodeDeletionGuard`** (`L1-09`) queries `files.doc_legal_holds` (zero `ON DELETE RESTRICT` FKs to `v_*`) and throws `NodeLockedException` → **`HTTP 423 Locked`** (cross-drive move of held node also returns `423`).
- **Atomic Render + Hold Custody (`L3-04`):** When a caller requests a statutory document render (`office-files.templates.render_from_snapshot` with `legal_hold_policy`), `office-files` commits the rendered revision AND inserts the `files.doc_legal_holds` row inside **ONE atomic transaction** before publishing `files.render.completed` (eliminating any unheld window).
- **Statutory 402-ФЗ Retention, Immutability Trigger & 3 Separate Audited Ops (`trg_doc_legal_holds_guard`, `L2-22`):** Enforces `hold_until >= (reporting_year + GREATEST(5, retention_years) + 1)-01-01T00:00:00Z` for `fz402_art29`, `nk_art23`, `hr_archive`; blocks physical `DELETE` (`42501`); **freezes `company_id`, `drive_id`, `target_type`, `target_id`, and `basis` on `UPDATE`**; **revokes all direct `UPDATE`/`DELETE` from `office_files_runtime` & `office_files_worker`**; forbids shortening `hold_until`/`retention_years`; makes released rows immutable; and exposes post-placement lifecycle strictly via 3 separate `org_tree_reader` `SECURITY DEFINER` operations: **`files.extend_legal_hold_v1(...)`**, **`files.release_expired_legal_hold_v1(...)`**, and dual-control 2-person **`files.break_glass_release_legal_hold_v1(...)`** (`office_files_maintenance` ONLY, recording BOTH distinct maintenance actors + break-glass attestation atomically!).
- **Deadlock-Free Total Lock Rank:** `T(1) < D(2) < TreeLock(3) < N(4, id ASC) < F(5, id ASC) < R(6, id ASC) < H(7, id ASC)` (separate queries per tier `ORDER BY id ASC`, never combined `JOIN ... FOR UPDATE`). `PlaceLegalHold` acquires `D(FOR KEY SHARE) → TreeLock(SHARED) → N/F/R(FOR KEY SHARE) → INSERT H` (0 TOCTOU race).
- **CRITICAL PRE-LOOKUP FAIL-OPEN FIX (`PurgeDriveStepAction.php:60-76`, `L1-08`, `L2-23`):**
  1. Real `PurgeDriveStepAction::execute()` runs inside `Tenancy::without(...)` and first queries `$drive` — if RLS GUCs are unset, PG `FORCE RLS` silently returns 0 rows and `PurgeDriveStepAction` returns `true` (falsely treating an unverifiable lookup as purge complete!). Moreover, `DriveContext` does **not** expose `$ctx->tenantId` (the real model attribute is **`$drive->tenant_id`**), and PostgreSQL `SET LOCAL` does **not** accept parameterized `ARRAY[:cid]::uuid[]`.
  2. **Mandatory Fix:** Carry a trusted tenant reference (`$tenantId` from the purge job payload / bound `$drive->tenant_id`) into `PurgeDriveStepAction`. At the start of each purge/deletion transaction — **BEFORE looking up `$drive` OR querying `files.doc_legal_holds`** — reject any null/empty tenant fail-closed (distinguishing an unverifiable lookup from a completed purge) and execute ONE parameterized `SELECT pg_catalog.set_config(...)` statement setting **all 3 required GUCs**:
     ```sql
     SELECT pg_catalog.set_config('flexcrm.company_id', :cid, true),
            pg_catalog.set_config('flexcrm.visible_company_ids', :cid_array_lit, true),
            pg_catalog.set_config('vaulter.tenant_id', :cid, true);
     ```
     *(where `:cid_array_lit` is the validated PostgreSQL array literal `"{<uuid>}"`).* Qualified under non-bypass `office_files_worker` / `office_files_runtime` against a held drive.

---

## 7. Chatom Entity Discussions 3-Tier ACL Sync, `v{acl_version}` Reverb Rotation & `internal_whisper`

### 7.1 3-Tier Fast-Path `CrmEntityChannelPolicy` (`EntityDiscussionsSpace`, `withoutMembers()`)
Because `EntityDiscussionsSpace` uses `withoutMembers()` (`comms.msg_entity_channels` maps `entity_type IN ('task','deal','request','lead','company','contact','document','post','ticket','work_order','vertical_record')`, `L2-33`), ACL is resolved in Tx0 via a 3-tier fail-closed hierarchy:
- **Tier 1 (L1 Token):** Signed `X-Entity-Cap` token (`TTL = 45s`, verifying `token.role_epoch >= redis(acl:u_ep:{uid})` and `token.acl_ver >= local(acl_version)`).
- **Tier 2 (L2 Epoch Cache):** Redis 7 key `acl:dec:{cmp}:{uid}:{active_role}:{u_ep}:{etype}:{eid}:{e_ep}` (`EX 60` ALLOW / `EX 10` DENY). A single `INCR acl:u_ep:{uid}` invalidates 500k cached decisions in O(1) on `switch-role` or role revoke.
- **Tier 3 (L3 Wire Authority):** Outbound Tx0 Wire RPC `POST /internal/v1/access/evaluate` (`FlexCrm-Deadline-Remaining-Ms` reserve `150ms`, **fail-closed `503 acl_authority_unavailable`**).

### 7.2 0-Byte Live Reverb Revocation, Late-Intent Fence & Unified Channel Builder (`L3-12`, `L3-31`)
- **Single Canonical Channel Builder (`Chatom\Realtime\Contracts\ChannelNamer`, `L3-31`):** Returns bare names (Laravel Echo prepends `private-`/`presence-`): **`chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`** (`space ∈ {msg, ent, omni}`). Unified actor control channel: `private-acc.{account_hex}.user.{actor_id}`. Used identically across enqueue, `/broadcasting/user-auth` (`pusher:signin`), `/broadcasting/auth` (`/api/v1/realtime/auth`), rotation, and delivery (`L1-23`).
- **Entity ACL Revoke & Late-Intent `acl_version` Fence (`L3-12`, `L3-31`):** Message send acquires `SELECT ... FROM comms.msg_entity_channels WHERE ... FOR SHARE`; ACL revoke executes `UPDATE ... SET acl_version = acl_version + 1` (`FOR NO KEY UPDATE`). Post-commit emits `comms.channel.rotated` (0 message payload) on old `v{N}` + `disposition = 'clear'` via host `comms.msg_realtime_publish_intents` (exact 2-column **`UNIQUE(source_event_id, recipient_id)`** — `L3-31`!). **Mandatory Late-Intent Fence:** Before publishing ANY `pending` or `uncertain` intent to Reverb, the relay re-verifies the intent's `acl_version` against current `msg_entity_channels.acl_version` (and `acl:e_ep`) and aborts any stale `v1` payload (or fetches sensitive content strictly via an authenticated current-version endpoint), guaranteeing a held pre-revoke intent NEVER emits message bytes to a stale `v1` socket after `v1 -> v2` rotation.
- **Role Switch / Membership Revoke (`<=5s` SLO):** `INCR acl:u_ep:{uid}`, wipe `unread:badge:{uid}:*`, emit `disposition = 'clear'`, AND call Reverb server-side **`POST /apps/{appId}/users/{reverbUserKey}/terminate_connections`** (`UsersTerminateController`, bound via `/broadcasting/user-auth` `pusher:signin`).
- **`@mention` Anti-Disclosure & 2-Phase FTS:** Unauthorized `@user` is **never** added to entity ACL/subscriptions and receives 0 notifications (only author gets ephemeral `comms.mention.no_access_warning`). `comms.msg_search_index` runs RLS-bounded Phase 1 candidate fetch followed by Phase 2 live batch ACL check (`active_role_id`) **before** `ts_headline`.

### 7.3 4-Layer Omnichannel `internal_whisper` Barrier (`L3-30`)
1. **Separate Endpoints & Capabilities:** `POST .../reply` (`comms.omnichannel.reply`) vs `POST .../whisper` (`comms.omnichannel.whisper`) — never a boolean `private` flag.
2. **Single Canonical Immutable Discriminator (`L3-30`):** **`message_kind = 'internal_whisper'`** on the immutable message row, deterministically deriving `visibility = 'internal_only'` and `egress_eligible = false` (enforced at enqueue time; unknown or inconsistent tuples rejected fail-closed).
3. **PG 19 Database Constraint:** `comms.msg_omnichannel_delivery_log` enforces `CHECK (message_kind IN ('external_inbound','external_reply','template_reply'))` (`SQLSTATE 23514` physically refuses `internal_whisper` logging).
4. **Outbound Relay Hard-Assert:** `OmnichannelOutboundRelay`, customer webhook relay, and Webchat gateway (`private-acc.{account_hex}.webchat.{session_id}`) assert `message_kind !== 'internal_whisper' && visibility === 'external' && egress_eligible === true` before egress (`0` bytes emitted + P1 alert on violation).

---

## 8. SocKit `rls_mode = 'enforced'` & `TariffGatedActionAuthorizer` (`L1-06`, `L1-17`, `L2-32`, `L2-34`)

- **Post-`P0.6` Enforced RLS Posture (`L1-06`, `L2-32`):**
  - Pre-`P0.6` `axiomasoft/sockit` (`ReadinessCatalog.php:36`) rejected RLS/triggers on `social.sck_*`. Upstream `P0.6` introduces opt-in **`rls_mode: 'disabled' | 'enforced'`** (preserving `'disabled'` strictly as the upstream standalone BC default) + capability-versioned `ReadinessCatalog` validation and tenant `company_id` scope support on `social.sck_*`.
  - FlexCRM host configures **`'rls_mode' => 'enforced'`** in `examples/config/sockit.php`, installs command-specific **`ENABLE + FORCE RLS`** policies on ALL `social.sck_*` tables alongside `social.feed_*` and `social.activity_stream_entries`, and qualifies `sockit:doctor --schema=social` plus cross-company negative reads/writes under non-bypass `comms_social_runtime`. `V4`/`V5` and `data-ownership.json` version this check by installed SocKit capability and `rls_mode`.
  - **152-ФЗ Revision Redaction (`L1-17`):** `Posts::erase()` atomically transitions the current post row (`body = NULL`, `content_state`, `erased_at`) AND redacts `body` and `media_refs` across all historical `post_revisions` while retaining content-free audit metadata.
- **`ActionAuthorizer` & `OutboxRelay`:**
  - Enforces `'sockit.events.deliver'` strictly for `ContextProvenance::Worker` + `ActorKind::Service|System` (`403` for any HTTP/User caller).
  - Upstream `P0.6` `PR #2` (`OutboxResourceGuard`) supplies domain-resource ownership verification inside `OutboxRelay::guard()` so `posts.*`/`groups.*`/`reactions.*` events are never quarantined.
- **`TariffGatedActionAuthorizer` (Zero DI Cycle):** Wraps host `ActionAuthorizer` as a thin decorator injected with `EntitlementSnapshotResolver` (zero circular dependency with SocKit container). In Tx0 (`exemptsSuperAdmin: false`), enforces `soc.feed.enabled` (Standard+), `soc.announcements.requires_ack` (Pro+, paired with Safety #6 DB `CHECK (NOT requires_ack OR kind = 'announcement')` and Safety #7 idempotent CTE `ON CONFLICT DO NOTHING RETURNING`), `soc.groups_max` (via narrow `SECURITY DEFINER` `access.consume_entity_quota_v1()`, `L2-10`), `soc.post_attachments_max` (`10` Solo/Pro, `20` Enterprise), `soc.poll_options_max` (`20` Solo/Pro, **`50` Enterprise** matching physical DB `1..50` ceiling, `L2-34`), additive `member_of_group` scope, and Safety #5 poll anonymity (**`k_anonymity_min >= 5`** everywhere, 0 admin override, unattributable `soc.poll.voted` envelope with `actor_type='anonymous'`, `actor_id=null`, `active_role_id=null`, `L3-28`/`L3-29`).

---

## 9. KnowKit 3-Stage Live RAG ACL Trimming (`apps/ai-gateway`, `L2-29`)

KnowKit (`ai_knk`, `halfvec(1024)` / `bit(1024)` persistent HNSW indexes in `ext` schema, explicitly wired with `CatalogMountResolver` and `EvidenceAclChecker` in `examples/config/knowkit.php`, `L1-10`/`L1-12`) eliminates both permission-lag leaks and HNSW recall collapse through **3 deterministic stages**:

| Stage | Execution Layer | Exact Enforcement & Zero-Leak Guarantee |
|---|---|---|
| **Stage 1: SQL Pre-Filter + RLS + Iterative Scan** | PG 19 `ai_knk` + `ai.ai_rag_source_bindings` | Command-specific `ENABLE + FORCE RLS` on `company_id`; `SET LOCAL hnsw.iterative_scan = 'relaxed_order'; SET LOCAL hnsw.max_scan_tuples = 20000;`; coarse `ancestor_scope_ids && :coarse_allowed_roots` (kept synced from `files.v_node_ancestors WHERE crosses_boundary = FALSE` on `vaulter.node.moved` / `inheritance.changed`), fetching `K_raw = min(K * 4, 80)`. |
| **Stage 2: Pre-Rerank Online Batch ACL Re-Check (`L2-29`)** | Tx0 Host Batch Adapter behind `KnowKit` `EvidenceAclChecker` / `BatchAclFilterInterface` (`PR-KNK-4`) | Invokes the real verified batch APIs: **`Vaulter\Drive\Access\AccessResolver::evaluateMany($actor, $nodes)`** (testing `Ability::View` on each returned per-node `GrantSet` under current `active_role_id` + PG 19 `WAIT FOR LSN`) and **`AzGuard\Contracts\Panels\PanelAccess::decideMany($requests)`** (correlating returned `DecisionSet` by resource identity) **BEFORE** reranker and LLM prompt assembly. Silently discards missing, denied, or tombstoned chunks (zero hidden-match existence oracle). |
| **Stage 3: JIT Citation Disclosure Re-Check** | `kb.disclose_evidence` (`DiscloseEvidenceTool` wired to `EvidenceAclChecker`) + Chatom `DisclosureGate` | Re-verifies live `AccessResolver::evaluateMany()`, `tombstones`, and (for group/entity chats) **`AudienceVisibleFloor`** on every source doc before emitting `@@ATOM_N@@` citations, writing `source_invalidation_receipts`. Multi-doc cached answers require `Ability::View` on **ALL** source docs; any mismatch aborts the entire reply slot. |
| **Cross-DB Curated Catalogs** | Host `CatalogMountResolver` (`ai.ai_catalog_mounts`) → `flexcrm_catalogs` (`catalog_ro_runtime`) | Validates `tariff_feature_key` (e.g., `vert.construction.enabled` for 421/пр СНиП/ГЭСН) and `allowed_company_ids` across the 2-database boundary before sending PII-stripped query vectors to read-only `flexcrm_catalogs`. |
