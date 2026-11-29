# Architectural Decision Records: Digital Office DMS, `Vaulter*`, Collab & Templates (ADR-027 .. ADR-034)

> **Scope:** Authoritative ADRs governing macro-cell `apps/office-files` (Plane 2 Tenant DB `acc_<hex>`, schema `files`, 74 active `v_*` tables + host extensions, PHP `^8.6`, Laravel `^13.44`, PG 19, Redis 7, Packman `0.1.2`, Node `>= 26.13.1` + `libatomic1`, Zero-AGPL S3, ClamAV `>= 1.5.5`).
> **Related Documents:** [Domain 03: Digital Office & DMS](../domains/03-digital-office-dms-vaulter-calendar-attendance.md) · [Phase 05 Plan](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) · [01-SYSTEM-ARCHITECTURE.md](../01-SYSTEM-ARCHITECTURE.md) · [ADR-019..026 (Access & Tariffs)](./03-access-roles-tariffs.md)

## Index

| ADR | Decision Title | Primary Owner Cells |
|---|---|---|
| [ADR-027](#adr-027-hierarchical-dms-acl-reject-upstream-explicit-deny-pr-v1-adopt-limited-access-inherit_grants--false--closure-table-filesv_node_ancestors-crosses_boundary--pg-19-wait-for-lsn) | Hierarchical DMS ACL: Reject `PR-V1`, Limited Access + Closure Table + `WAIT FOR LSN` | `apps/office-files`, `apps/ai-gateway` |
| [ADR-028](#adr-028-flexcrmvaulterpermissiondriver-active_role_id-only-local-morph-mapped-filesref_org_members--filescrm_entity_acl_entries-composition-over-final-azguardpermissiondriver-via-subjectenumerator-accounting-for-real-accessresolvercan-bypass-of-inherit_grantsfalse) | `FlexCrmVaulterPermissionDriver`, Local Morph Projections & `AccessResolver` Alignment | `apps/office-files`, `apps/crm-core` |
| [ADR-029](#adr-029-sub-second-live-revocation-across-hocuspocus-v4-1234--univer-sheets-3101-via-4-vector-v_collaboration_permission_versions-redis-vaultercollabcontrol--server-side-pv-fencing-http-409) | Sub-Second Live Revocation (Hocuspocus v4 `:1234` & Univer `:3101`) + 4-Vector `pv` Fencing | `apps/office-files`, `apps/crm-core`, `apps/control-plane` |
| [ADR-030](#adr-030-zero-agpl-s3-cas-if-none-match--clamav-155-ext-sodium-4-mib-seekable-crypto--zero-leak-streaming-delivery-streamedresponse--nginx-location--_internal_files) | Zero-AGPL S3 CAS, ClamAV `>=1.5.5`, 4 MiB Seekable Crypto & Zero-Leak Streaming Delivery | `apps/office-files`, `docker/nginx/` |
| [ADR-031](#adr-031-402-фз-legal-hold-via-host-filesdoc_legal_holds--upstream-nodedeletionguard-spi-http-423-lock-order-tdtreelocknfrh--explicit-set-local-fix-inside-purgedrivestepaction-tenancywithout) | 402-ФЗ Legal Hold (`NodeDeletionGuard` `HTTP 423`, Lock Order & `Tenancy::without()` Fix) | `apps/office-files`, `apps/crm-core` |
| [ADR-032](#adr-032-dual-track-zero-agpl-documenttemplates--pdf-engine-track-a-typst-apache-20-for-ru-statutory-formstiptap-track-b-node-26-safe-declarative-ooxml-ast-merge--hardened-libreoffice-2627-gotenberg--weasyprint-banned) | Dual-Track Zero-AGPL `DocumentTemplates` & PDF Engine (Typst + Declarative OOXML/LO) | `apps/office-files`, `apps/crm-core` |
| [ADR-033](#adr-033-vaulter-sheets-projection-reuse-publishcellprojectionreadcellprojection-cf-safe-worktree--mandatory-csv-cwe-1236-neutralization) | `vaulter-sheets` Projection Reuse, CF Shift Gate & Mandatory CSV CWE-1236 | `apps/office-files`, `apps/ai-gateway` |
| [ADR-034](#adr-034-vaulter-ai-20-table-placement-in-files-4-per-tenant-runtime-barriers-around-vaulterpluginactivationgate-dual-guc-flexcrmcompany_id--vaultertenant_id--redis-streams--reverb-replacement-of-pg-listennotify) | `vaulter-ai` 20-Table Placement, 4 Runtime Barriers, Dual GUC & Redis Streams / Reverb | `apps/office-files`, `apps/ai-gateway`, `apps/comms-social` |

```mermaid
flowchart LR
    API["apps/office-files (PHP 8.6 + Dual GUC flexcrm.* / vaulter.tenant_id)"] --> PG["PG 19 schema files (74 v_* + v_node_ancestors + doc_legal_holds)"]
    API --> AV["ClamAV >=1.5.5 (Unix zINSTREAM) + ext-sodium 4 MiB -> Zero-AGPL S3 CAS"]
    API --> REDIS["Redis 7 Control (vaulter:collab:control + pv hash + ai:stream)"]
    REDIS --> HUB["@vaulter/collaboration-hub (:1234 / :1235)"]
    REDIS --> SHEETS["@vaulter/sheets-realtime (:3101) + sheets-runtime (:3100)"]
    REDIS --> REV["Laravel Reverb (:8081) & apps/ai-gateway"]
    API --> PDF["pdf-renderer (Typst Apache-2.0 + Node 26 OOXML + Hardened LO >=26.2.7)"]
```

---

## ADR-027: Hierarchical DMS ACL: Reject Upstream Explicit `DENY` (`PR-V1`); Adopt Limited Access (`inherit_grants = false`) + Closure Table `files.v_node_ancestors` (`crosses_boundary`) + PG 19 `WAIT FOR LSN`

#### Status
Accepted — Permanently resolves Q3.1 and rejects upstream `PR-V1` explicit `DENY`.

#### Context
Enterprise DMS drives (`100k+` nodes, average depth `6.5`) require confidential subfolder isolation inside shared company/project drives, fast `5,000`-node subtree moves without index write amplification, SQL keyset-paginated listings/search with zero filename/metadata leaks, and read-your-writes consistency on read replicas immediately after ACL or role changes.

#### Decision
1. **Reject `PR-V1` (Arbitrary Explicit `effect = 'deny'` in `v_node_grants`):** Preserve `Vaulter\Drive\Access\AccessResolver`'s strictly monotonic bitwise-OR algebra across its 12 `Ability` bits (`View != Download`) and closed `RoleRegistry` (`previewer`, `reader`, `commenter`, `writer`, `organizer`, `owner`; creator receives no implicit `owner`).
2. **Adopt Limited Access (`inherit_grants = false`) + Notion-Grade Strict Hiding:** Confidential subfolders break inheritance via `inherit_grants = false` and carry explicit grants. Unauthorized actors receive zero `view=metadata` visibility across listings, trigram search, or RAG.
3. **Materialized Closure Table `files.v_node_ancestors` (`ENABLE + FORCE RLS`):**
   - Columns: `(tenant_id UUID, drive_id UUID, ancestor_id UUID, descendant_id UUID, depth SMALLINT, crosses_boundary BOOLEAN)`, `PK (tenant_id, drive_id, ancestor_id, descendant_id)`, `CHECK (depth >= 0 AND (depth = 0) = (ancestor_id = descendant_id))`, `CHECK (depth > 0 OR crosses_boundary = FALSE)`, and partial covering indexes `WHERE crosses_boundary = FALSE` (`idx_v_node_ancestors_open_anc`, `idx_v_node_ancestors_open_desc`).
   - **Mathematical Invariant:** For `depth = 0`, `crosses_boundary = FALSE`; for `depth > 0`, `crosses_boundary = TRUE` iff `∃ x ∈ (a → ... → d]` with `x.inherit_grants = FALSE`.
   - **Non-Recursive Maintenance:**
     - `MoveNode(X, P_new)` cross-edges: `cb(anc, desc) = cb(anc, P_new) OR (NOT X.inherit_grants) OR cb(X, desc)` (**1 UPDATE on `v_nodes`** + `DELETE 20k` + `INSERT 25k` closure rows = `~4.01 MiB` WAL for a 5,000-node subtree, zero churn on `v_nodes` `pg_trgm` indexes).
     - `RestrictInheritance(X, FALSE)`: set `cb = TRUE` on `(strict_anc(X), sub(X))`.
     - `RestrictInheritance(X, TRUE)`: set `cb = cb(anc, parent(X)) OR cb(X, desc)` on `(anc(parent(X)), sub(X))`.
4. **PG 19 `WAIT FOR LSN` Read-Replica Consistency:**
   - Post-COMMIT of any ACL/tree/role mutation, primary records `pg_current_wal_insert_lsn()` in Redis `flexcrm:acl_lsn:<company_id>:<user_id>` (`TTL = 15s`).
   - Before `ListAccessibleNodes` or RAG live ACL verification on a read replica, strictly validate the LSN string against `/^[0-9A-Fa-f]{1,8}\/[0-9A-Fa-f]{1,8}$/` (PG 19 forbids `$1` bind params in `WAIT FOR LSN`) and run top-level outside any transaction/snapshot:
     ```sql
     WAIT FOR LSN '<lsn>' WITH (MODE 'standby_replay', TIMEOUT '200ms', NO_THROW);
     ```
     On timeout or `not in recovery`, fall back automatically to primary.

#### Real-Code Verification / Constraints
- Verified `vaulter/packages/drive/src/Access/AccessResolver.php:57` is `final` and monotonic (`Ability.php:19-33`).
- **Critical Schema Fix vs Research 04:** Real `files.v_node_grants` (`DriveSchema.php:345-372`) has **no `drive_id` column** and uses column **`role_key`** (not `role`). Covering index MUST be `CREATE INDEX CONCURRENTLY ... ON files.v_node_grants (tenant_id, subject_type, subject_id, node_id) INCLUDE (scope, role_key, expires_at)` (`$withinTransaction = false`), and `ListAccessibleNodes` scopes `drive_id` strictly on `files.v_node_ancestors`.
- Composite GIN `ON files.v_nodes USING gin (tenant_id, name gin_trgm_ops) WHERE trashed_at IS NULL` prevents non-`LEAKPROOF` `ILIKE` degradation under RLS (requires `btree_gin` + `pg_trgm` in `ext`).
- Optional neutral upstream `PR-V2` (`NodeHierarchyIndex` SPI hooks in `MoveNodeAction`/`SetNodeInheritanceAction`); **never** `PR-V1`.

#### Rejected Alternatives
- **Upstream `PR-V1` Explicit `DENY`:** Destroys monotonicity, forces `NOT EXISTS` anti-joins across `(ancestors × subjects)` on 100k-node listings, creates ambiguous same-depth conflicts (dept allow vs user deny vs active role allow), fails open when a new sibling parent grant is added, and caused confirmed filename search leaks in ownCloud oCIS.
- **`ltree` on `files.v_nodes`:** Forces 5,000 `v_nodes` updates (`~40,000` non-HOT index writes + lossy GiST bloat) on a 5k-node move and cannot encode intermediate `inherit_grants = false` boundaries (`ltree` stays limited to `org_departments` `<10k` nodes).
- **Pure Adjacency List Recursive CTE:** Prohibitive per-candidate recursion on 100k-node trees.
- **External ReBAC (OpenFGA / SpiceDB):** `ListObjects` silent truncation (`3s` timeout), `-`/`but not` degradation, PG dual-write desync, breaks SQL keyset pagination.

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`DocumentVault`), `apps/ai-gateway` (`KnowledgeRag` `ancestor_scope_ids` refresh).
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.1`, `P5.2`, `P5.7`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.3`).

---

## ADR-028: `FlexCrmVaulterPermissionDriver` (`active_role_id` Only, Local Morph-Mapped `files.ref_org_members` / `files.crm_entity_acl_entries`, Composition Over `final AzGuardPermissionDriver` via `SubjectEnumerator`, Accounting for Real `AccessResolver::can()` Bypass of `inherit_grants=false`)

#### Status
Accepted — Frozen canonical DMS permission driver incorporating 4 verified real-code SPI corrections.

#### Context
`apps/office-files` must evaluate Vaulter ACLs under FlexCRM's single active role (`|active_roles| = 1`, [ADR-023](./03-access-roles-tariffs.md#adr-023-multi-role-dynamic-separation-of-duty-active_roles--1-activerolegrantcondition-pr-a1-cachekeysaltprovider--cross-cell-activeroleswitched-fan-out)), company/department hierarchy, and CRM/Vertical entity ACLs with **zero direct PHP imports from `apps/crm-core`** and **zero network I/O inside DB transactions**, while keeping SQL `ListAccessibleNodes` 100% set-equivalent to `AccessResolver::can()`.

#### Decision
1. **Host `FlexCrmVaulterPermissionDriver` (`implements PermissionDriver, EnumeratesRoleSubjects`):**
   - Implements all 4 verified `PermissionDriver` methods: `subjectsFor(Authorizable $actor): array`, `override(Authorizable $actor, AccessScope $scope): ?Effect`, `resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision`, and `canCreateIn(Authorizable $actor, AccessScope $scope): bool`.
   - **`active_role_id` Only:** `subjectsFor($actor)` emits `[Subject::make('org_user', $userId), Subject::make('acc_role', $activeRoleId), Subject::make('org_company', $companyId), ...$deptAncestors]` — **strictly one `acc_role` (`active_role_id`)**, excluding all inactive roles. Fails closed (`[]` / `Effect::Deny`) if `active_role_id === null` or `company_id !== tenant_id`.
2. **Zero-Import Local Morph-Mapped Projections (`files` schema, `ENABLE + FORCE RLS`):**
   - Satisfy `Vaulter\Drive\Rules\Access\RegisteredSubjectType` (`Relation::enforceMorphMap()` to concrete Eloquent models) via read-only local projection tables owned by `apps/office-files`: **`files.ref_org_members`** (and companion morph targets `files.ref_org_users`, `files.ref_acc_roles`, `files.ref_org_companies`, `files.ref_org_departments` with GiST `path ltree`), plus **`files.crm_entity_acl_entries`** `(company_id, drive_id, entity_type IN ('crm_deal','cns_object'), entity_id, acl_epoch, subject_type, subject_id, vaulter_role)` synced from `crm-core` Outbox and pre-TX `WireClient` prefetch (`crm-core.acl.fetch_entity_snapshot`, `250ms` timeout, fail-closed, 0 I/O inside DB TX).
3. **Composition Over `final AzGuardPermissionDriver` (`P0.4`):**
   - Introduce a product-neutral `SubjectEnumerator` (and `ScopedSubjectEnumerator`) SPI in `axiomasoft/vaulter-azguard` wired via **composition / constructor injection** (never subclassing `final AzGuardPermissionDriver`), replacing its `NonEnumeratingPermissionDriver` limitation.
4. **Mandatory Alignment for Real `AccessResolver::can()` Bypass of `inherit_grants = false`:**
   - Because real `AccessResolver.php:96-105, 155-204` **unconditionally ORs `$driver->resolve()` role bits onto every node in the drive even across `inherit_grants = false`**, frozen Drive Profiles (`ProfileRegistry::freeze()`) MUST follow 4 strict rules:
     - **`company` drives:** `override()` returns `Effect::Deny` if lacking `office_files.company_drive.read`; `resolve()` returns `null` for regular users (`organizer` only for `office_files.company_drive.manage`). Normal company/department access is granted via **root-folder `v_node_grants` (`scope = 'subtree'`)** so `inherit_grants = false` actually isolates confidential subfolders and `ListAccessibleNodes` matches `AccessResolver::can()`.
     - **`crm_entity` / `vertical_object` drives:** Whenever confidential subfolders inside deal/object drives must exclude participants, sync `files.crm_entity_acl_entries` into drive root `v_node_grants` (`scope = 'subtree'`) instead of `resolve()`. If drive-wide visibility via `resolve()` is explicitly chosen, `ListAccessibleNodes` Branch 2 treats `resolve()` as drive-wide so SQL and `AccessResolver::can()` never diverge.
     - **Compliance Break-Glass (`office_files.compliance.break_glass`):** Returns `new Decision($roles->get('reader'))` from `resolve()` (read-only across `inherit_grants = false`) — **never** `Effect::Allow` from `override()` (which grants `GrantSet::superAllowed()` = all 12 abilities including `Delete`/`Purge`).
     - **`personal` drives:** `resolve()` returns `owner` iff `$scope->driveOwner` equals `(org_user, $actorId)`.

#### Real-Code Verification / Constraints
- `vaulter/packages/azguard/src/AzGuardPermissionDriver.php:79` is `final` and implements `NonEnumeratingPermissionDriver` (subclassing is a PHP compile error).
- `vaulter/packages/drive/src/Contracts/PermissionDriver.php:31-64`, `AccessScope.php:14-21`, `Subject.php:27`: verified signatures use `resolve(Subject, Authorizable, AccessScope): ?Decision`, `override(Authorizable, AccessScope): ?Effect`, `subjectsFor(Authorizable): array` (no `$scope` arg — resolved via request-scoped `OrgScopeContextResolver` until upstream `ScopedSubjectEnumerator`), `canCreateIn(Authorizable, AccessScope): bool`, `Subject::make()`, and `$scope->profile` / `$scope->driveOwner`.
- `vaulter/packages/drive/src/Rules/Access/RegisteredSubjectType.php:43-56` requires real Eloquent subclasses registered in `Relation::enforceMorphMap()`.
- Randomized property test (`P5.2` / `P5.7`) proves 100% set equality between SQL `ListAccessibleNodes` and per-node `AccessResolver::can(Ability::View)`.

#### Rejected Alternatives
- **Subclassing `final AzGuardPermissionDriver` (`EnumeratingAzGuardPermissionDriver`):** Fails PHP compilation.
- **Returning General Employee Roles from `resolve()` on `company` Drives:** Leaks every `inherit_grants = false` confidential subfolder via `AccessResolver::can()` and breaks equivalence with `ListAccessibleNodes`.
- **Returning `Effect::Allow` from `override()` for Compliance Break-Glass:** Escalates auditor to `GrantSet::superAllowed()` (`Delete`/`Purge`/`ManageGrants`).
- **Importing `Crm` / `OrgStructure` Eloquent Models Into `apps/office-files`:** Violates macro-cell boundaries (blocked by Deptrac).

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`DocumentVault`), `apps/crm-core` (`OrgStructure`, `AccessControl`, `Crm` ACL outbox/Wire provider).
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.2`, `P5.7`), [Phase 09](../phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) (`P9.3`).

---

## ADR-029: Sub-Second Live Revocation Across Hocuspocus v4 (`:1234`) & Univer Sheets (`:3101`) via 4-Vector `v_collaboration_permission_versions`, Redis `vaulter:collab:control` & Server-Side `pv` Fencing (`HTTP 409`)

#### Status
Accepted — Frozen real-time collaboration revocation and `strict_profile` fencing specification.

#### Context
Live collaborative editing runs across two Node `>= 26.13.1` sidecars: `@vaulter/collaboration-hub` (Hocuspocus v4 `:1234`, loopback mgmt `127.0.0.1:1235`) and `@vaulter/sheets-realtime` (Univer OSS `1.5.2`, `:3101`). When a user switches `active_role_id` ([ADR-023](./03-access-roles-tariffs.md#adr-023-multi-role-dynamic-separation-of-duty-active_roles--1-activerolegrantcondition-pr-a1-cachekeysaltprovider--cross-cell-activeroleswitched-fan-out)), loses a node/drive grant, receives a 402-ФЗ Legal Hold, or loses `vaulter.collab`/`vaulter.sheets` entitlement, active WebSocket rooms must terminate sub-second—blocking buffered edits and mid-handshake races—while storing **zero document payload bytes** in Redis.

#### Decision
1. **4-Vector `v_collaboration_permission_versions` (`pv = (drive_v, node_v, subject_v, global_v)`):**
   - Extend upstream 2-vector (`drive:`, `global`) to 4 orthogonal scopes:
     - `drive:<drive_uuid>`: Drive ACL change, `crm_entity_acl_entries` update, bulk `MoveNode` (`>50` active rooms).
     - `node:<doc_uuid>`: Node/ancestor grant mutation, `RestrictInheritance`, targeted `MoveNode` (`<=50` rooms), Legal Hold placed.
     - `subject:<user_uuid>`: **`switch-role`** (`ActiveRoleSwitched`), department change, role revocation, user deactivation.
     - `global`: Tariff downgrade (`vaulter.collab = false` / `vaulter.sheets = false`), account kill-switch.
2. **Control-Only Redis Push (`vaulter:collab:control`, 0 Doc Bytes in Redis):**
   - Post-COMMIT, update Redis hash `vaulter:collab:pv:<company_id>` (`TTL = 360s`, strictly `> 300s` max HS256 JWT `exp` + skew) and publish JSON control frame to `vaulter:collab:control`.
   - Both `@vaulter/collaboration-hub` (`registry.js` tracking `subjectControlAt`/`nodeControlAt` + `afterLoadDocument` pre-`SyncStep1` re-check + `beforeHandleMessage` watermark check) AND `@vaulter/sheets-realtime` (upgraded from 60s `REVALIDATE_MS` polling to subscribe to `vaulter:collab:control`) immediately close affected rooms with verified WS close code **`4403`** (`FORBIDDEN`; client sets `shouldConnect = false` and wipes unsaved local buffers).
3. **Server-Side 4-Tuple `pv` Fencing (`HTTP 409`):**
   - `HubAppendController`, `HubCommandController`, and `AppendWorkbookMutation` compare the caller's 4-tuple `pv` against current `v_collaboration_permission_versions` inside the append/commit TX, rejecting stale tokens with **`HTTP 409 STALE_PERMISSION_VERSION`** (sidecar closes with `4409 EPOCH_CHANGED` / `4403 FORBIDDEN`).
4. **Strict Profile Hardening:**
   - Enforce `strict_profile = true`, L7 sticky routing `hash(document_id)`, PG writer lease `15s` (renewed `5s`), Yjs `clientID` split `[1..2^31-1]` server/AI vs `[2^31..2^32-1]` browser, `createPresenceGuard`, `drain.cache_store = 'redis'`, distinct `VAULTER_COLLAB_JWT_KEYS` (`exp <= 300s`) vs `VAULTER_COLLAB_WEBHOOK_SECRET`, and `TariffEntitlementRestriction(exemptsSuperAdmin: false)` on `POST /api/v1/collab/tokens`.

#### Real-Code Verification / Constraints
- **Phase 00 UUID Blocker (`P0.4`):** `vaulter-collaboration` `RoomOwnership.php:55` checks `(string)(int)$tenantId === $tenantId` and `StrictRoomSchema.php:86,102` declares `bigInteger` across 8 files (`StrictRoomSchema`, `CollaborationSchema`, `CollaborationHub`, `RoomOwnership`, `CommandJournal`, `CommandActor`, `HubCommandController`) — silently downgrading UUIDv7 tenants from `strict` to `standard`! Fixed in `P0.4`.
- Verified `@vaulter/collaboration-hub` (protocol 2) appends immediately via `HubAppendController` (no 60s `onStoreDocument` debounce) and `registry.js` already uses `controlMark` for `drive`/`global` (closing Hocuspocus v4 `#1168` on those scopes); `node:`/`subject:` marks and `afterLoadDocument` check are added in `P0.4`/`P5.3`.
- Verified real WS close codes (`@vaulter/collaboration-hub/src/rooms.js:5-26`): `4001` (`TOKEN_EXPIRED`), `4403` (`FORBIDDEN`), `4404` (`DOCUMENT_GONE`), `4409` (`EPOCH_CHANGED`), `4412` (`HANDOFF`), `4503` (`DRAINING`), `4413` (`TOO_LARGE`), `4429` (`RATE_LIMITED`/`TOO_MANY_*`).
- Verified `@vaulter/sheets-realtime/src/server.ts:22` currently has only 60s `REVALIDATE_MS` polling and zero Redis control subscriber — patched in `P0.4`/`P5.4`.

#### Rejected Alternatives
- **Relying on JWT Expiry (60–300s) Alone:** Leaves an active exfiltration/edit window after `switch-role` or termination.
- **Global-Only Version Bumps on User/Node Revocation:** Disconnects every unrelated editor across the company (thundering herd).
- **Storing Yjs Document State in Redis (Hocuspocus Redis Extension):** Breaks the 0-document-bytes-in-Redis security invariant and inflates Redis `noeviction` memory.

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`OfficeCollab`, `Spreadsheets`), `apps/crm-core` (`AccessControl`), `apps/control-plane` (`Entitlements`), `docker/`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.3`, `P5.4`, `P5.7`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.1`).

---

## ADR-030: Zero-AGPL S3 CAS (`If-None-Match: "*"`), ClamAV `>=1.5.5`, `ext-sodium` 4 MiB Seekable Crypto & Zero-Leak Streaming Delivery (`StreamedResponse` / Nginx `location ^~ /_internal_files/`)

#### Status
Accepted — Frozen binary custody, malware scanning, encryption-at-rest, PITR-safe GC, and zero-leak delivery architecture.

#### Context
Tenant files (up to `5 GiB` via TUS) must be stored in Zero-AGPL S3 with race-free content-addressed deduplication, fail-closed antivirus scanning, authenticated seekable encryption supporting HTTP `206 Range` streaming without full-blob decryption, PITR-safe garbage collection, and download delivery immune to presigned-URL leaks and Nginx `X-Accel-Redirect` header injection (Shopify H1 `#1027873`).

#### Decision
1. **Zero-AGPL S3 CAS & Mandatory Boot Self-Test:**
   - Primary self-hosted **SeaweedFS (Apache-2.0)** (`If-None-Match: "*"` → `412`, S3 Object Lock, `32 GiB` max object) or Enterprise **Ceph RGW (LGPL, patched `RHSA-2026:1536`)** / RU S3 (Yandex/VK/Selectel).
   - Mandatory **Startup Self-Test** executes double `PutObject` with `If-None-Match: "*"` and aborts boot unless the second call returns `HTTP 412 Precondition Failed`.
2. **Upload, AV Scan & 4 MiB Seekable Crypto Pipeline (All Network I/O Outside DB TX):**
   - **Stage:** TUS resumable (`8 MiB` chunks, `<=5 GiB`) / `Sha256ContentStore::stage()` computes server-side SHA-256 (never trusting client hash/ETag; runs `idempotencyRegistry->find()` before `expires_at`).
   - **Scan:** `ClamAvContentScanner` (`clamd >= 1.5.5`, closing `CVE-2026-20337/20338/20339/20345`; Unix socket `zINSTREAM\0`, `64 KiB` chunks; 4 GiB RAM container with `ConcurrentDatabaseReload yes`, `AlertEncryptedArchive yes`, `AlertEncryptedDoc yes`) — fail-closed on timeout / `ERROR` / `too_large` (never `clean`; infected uploads immediately `discard()`).
   - **Encrypt:** `SegmentedSecretStreamCipher` (`ext-sodium` `XChaCha20-Poly1305`, `dedup.scope = 'tenant'`, 4 MiB independent segments, 23-byte `VAULTER-SECRETSTREAM-1\0` header, `41 B/segment` overhead = `24 B` header + `17 B` tag, AAD = `$identity . pack('J', $segmentIndex)`). Segment `k` ciphertext offset = `23 + k * 4_194_345`.
   - **Commit & Pin:** `BlobStore::commitStaged()` (`If-None-Match: "*"` + `x-amz-checksum-sha256`, `412` verified via `HeadObject`) → `BlobPins::pin()` (lock order `owner → blob`).
3. **Zero-Leak Streaming Delivery & Nginx Hardening:**
   - `ContentDelivery::directUrl()` refuses encrypted blobs (`encryption_key_id !== null`). Zero permanent/public presigned URLs.
   - Encrypted downloads require online ACL (`Ability::Download` + `active_role_id`) + `scan_status = 'clean'`, issuing short-lived `stream_grant` (`TTL 1..300s`, reject `>300s` without silent clamping) streamed via `EncryptedReadStream` (HTTP `206 Range`) + `StreamedResponse` inside `ContextRequestBoundary::send()` on dedicated pool **`php8.6-fpm-stream`** (`fastcgi_buffering off; fastcgi_read_timeout 300s; gzip off;`).
   - Unencrypted ephemeral/preview artifacts use Nginx `X-Accel-Redirect` strictly on **`location ^~ /_internal_files/`** (`internal; disable_symlinks on; if_modified_since off; max_ranges 1; open_file_cache off;`) repeating all security headers with `always` (`Cache-Control: "private, no-store"`, `X-Content-Type-Options: "nosniff"`, `Content-Security-Policy: "default-src 'none'; sandbox"`, `Referrer-Policy: "no-referrer"`). All external `proxy_pass` blocks enforce `proxy_ignore_headers X-Accel-Redirect X-Accel-Expires X-Accel-Limit-Rate X-Accel-Buffering;`.
4. **KEK Rotation & PITR-Safe 3-Phase GC:**
   - KEK rotation re-wraps 32-byte `v_blobs.wrapped_dek` (`TEXT`) in batches of 500 (`ORDER BY id FOR UPDATE SKIP LOCKED`, `sodium_memzero($dek)`), 0 S3 traffic.
   - GC enforces strict inequality **`GC_retention_hours > PITR_window_hours + 48h`** (minimum **`217h`** for `168h` PITR — rejecting `216h`!): Phase 1 TX marks `status = 'deleting'` (`ref_count = 0`, `delete_after_at < now()`, no active Legal Hold); Phase 2 **outside TX** deletes S3 object (WORM returns `403`) and verifies `!exists()`; Phase 3 TX deletes `v_blobs` row.

#### Real-Code Verification / Constraints
- Verified in `vaulter/packages/media`: `ClamAvContentScanner.php:17-104` (`>=1.5.5`, `zINSTREAM\0`), `FlysystemStorageDriver.php:199` (`If-None-Match: "*"`), `SegmentedSecretStreamCipher.php` + `EncryptedReadStream.php` (23-byte `VAULTER-SECRETSTREAM-1\0` header + 4 MiB segments).
- Real `v_blobs` columns (`MediaSchema.php:87-105`): `status` (not `gc_state`), `delete_after_at` (not `unpinned_at`), `wrapped_dek TEXT` (not `BYTEA`).
- Verified `BlobStore::commitStagedRow()` (`BlobStore.php:84-131`) executes S3 `promote()` inside its blob-lock TX (while `stage()` and ClamAV scan run outside TX); keep uploads/scans strictly pre-TX and monitor `promote()` p99.
- `config/vaulter.php` enforces 11 closed keys (`VaulterOptions.php:51`, `rejectUnknownKeys()`); `dedup.scope = 'tenant'` belongs in `config/vaulter-media.php`.

#### Rejected Alternatives
- **MinIO (AGPL / archived Feb 2026) & Garage (AGPL / missing conditional PUT semantics):** Disqualified by Zero-AGPL CI gate and CAS requirements.
- **RustFS (pre-GA):** Blocked until full ETag/concurrency conformance audit passes.
- **S3 Presigned URLs for Encrypted/Protected Files:** Cannot revoke on `switch-role`, bypasses online ACL/audit, and cannot decrypt `XChaCha20-Poly1305` on the fly.
- **Global Cross-Tenant Deduplication:** Creates cross-tenant file-existence side channels and prevents per-tenant KEK isolation.

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`DocumentVault`), `docker/nginx/`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.1`, `P5.7`), [Phase 10](../phases/phase-10-e2e-qualification-and-release-gate/PHASE.md) (`P10.1`, `P10.3`).

---

## ADR-031: 402-ФЗ Legal Hold via Host `files.doc_legal_holds` + Upstream `NodeDeletionGuard` SPI (`HTTP 423`), Lock Order `T→D→TreeLock→N→F→R→H` & Explicit `SET LOCAL` Fix Inside `PurgeDriveStepAction` (`Tenancy::without()`)

#### Status
Accepted — Frozen statutory retention & deletion-guard contract (closes verified `Tenancy::without()` `FORCE RLS` fail-open bug).

#### Context
Russian statutory law (402-ФЗ ст. 29 / НК РФ ст. 23) mandates non-deletable retention of primary accounting and tax documents (УПД 5.03, КС-2/КС-3, T-13, contracts) for at least 5 full years after the reporting year. Adding `ON DELETE RESTRICT` FKs directly onto upstream `v_*` tables breaks package boundaries and creates lock-order deadlocks; meanwhile, live code inspection revealed `PurgeDriveStepAction` runs under `Tenancy::without()`, which would silently return 0 rows under `FORCE RLS` and allow deleting held files!

#### Decision
1. **Host Table `files.doc_legal_holds` (`ENABLE + FORCE RLS`, ZERO `ON DELETE RESTRICT` FKs to `v_*`):**
   - Stores `(id, company_id, drive_id, target_type IN ('drive','node','file_revision'), target_id, basis_code IN ('fz402_art29','nk_art23','hr_archive','litigation','audit'), case_reference, reporting_year, retention_years >= 5, hold_until, placed_by_user_id, placed_at, released_at, released_by_user_id, release_reason)` with active partial indexes (`WHERE released_at IS NULL`).
   - **PL/pgSQL WORM Trigger (`files.trg_doc_legal_holds_enforce()`):** Blocks physical `DELETE` (`ERRCODE 42501`), enforces statutory floor `hold_until >= make_timestamptz(reporting_year + GREATEST(5, retention_years) + 1, 1, 1, 0, 0, 0, 'UTC')` (implemented in trigger because `make_timestamptz()` is `STABLE`, not `IMMUTABLE`), makes released rows immutable, forbids shortening `hold_until`, and blocks early release of statutory holds unless explicit break-glass GUC `flexcrm.legal_hold_break_glass = 'true'` is set.
2. **Upstream `Vaulter\Drive\Contracts\NodeDeletionGuard` SPI (`P0.4`, `HTTP 423`):**
   - Invoked inside the deletion TX on **all 5 Vaulter deletion paths**: `TrashNodeAction`, `PurgeNodeAction`, `DeleteDriveAction`, **`PurgeDriveStepAction::execute()`**, and `DeleteFileRevisionAction`.
   - Host `FlexCrmLegalHoldDeletionGuard` raises `NodeLockedException` (**`HTTP 423 Locked`**). Cross-drive move of any held node also fails with `423 Locked`.
3. **Proven Deadlock-Free Global Lock Order (`T→D→TreeLock→N→F→R→H`):**
   - Strictly enforce linear rank `T(1) < D(2) < TreeLock(3) < N(4, id ASC) < F(5, id ASC) < R(6, id ASC) < H(7, id ASC)` — locking each tier (`N`, `F`, `R`, `H`) in a **separate query with `ORDER BY id ASC`** (never a combined `JOIN ... FOR UPDATE`).
   - `PlaceLegalHold` acquires `D(FOR KEY SHARE) → TreeLock(SHARED) → N/F/R(FOR KEY SHARE) → INSERT H`, closing the TOCTOU race against concurrent deletion.
4. **Mandatory Pre-Lookup `SELECT pg_catalog.set_config(...)` Inside `PurgeDriveStepAction::execute()` (`L1-08`, `L2-23`):**
   - `PurgeDriveStepAction::execute()` receives a verified trusted tenant reference (matching `$drive->tenant_id`) and establishes **all 3 transaction-local GUCs** (`flexcrm.account_id`, `flexcrm.company_id`, `vaulter.tenant_id`) via one parameterized **`SELECT pg_catalog.set_config(..., ..., true)`** **BEFORE** the first drive or `files.doc_legal_holds` lookup inside the purge transaction (retiring any late `finish()`-only context restoration, which leaves the initial `$drive` lookup invisible under `FORCE RLS`).
   - If the trusted tenant reference is null/empty or the drive lookup cannot be verified under `FORCE RLS`, `PurgeDriveStepAction::execute()` MUST fail closed (`423`/exception) — never distinguishing an invisible/unverifiable lookup as a completed purge.
   - **Mandatory Verification:** The held-drive negative test MUST execute directly through **`PurgeDriveStepAction::execute()`** under non-bypass `office_files_worker` + `FORCE RLS`, asserting `HTTP 423` / `NodeLockedException` and zero purged nodes/blobs.

#### Real-Code Verification / Constraints
- Verified `vaulter/packages/drive/src/Actions/PurgeDriveStepAction.php:62` wraps execution in `Tenancy::without(...)` — establishing all 3 GUCs via parameterized `SELECT pg_catalog.set_config(...)` in `PurgeDriveStepAction::execute()` BEFORE the first drive/hold lookup prevents `FORCE RLS` from hiding `$drive` or returning 0 rows on `files.doc_legal_holds` (**closes the fail-open 402-ФЗ breach**).
- Confirmed `NodeDeletionGuard` does not yet exist in any of the 5 deletion actions in `vaulter/packages/drive` — added in `P0.4`.
- Active held blobs are counted in `storage.legal_hold_bytes` ([ADR-025](./03-access-roles-tariffs.md#adr-025-zero-deletion-over-quota--period-end-downgrade-governance-14-day-grace-402-фз-legal_hold_bytes-split-in-storagegauge)) and exempted from 3-phase GC ([ADR-030](#adr-030-zero-agpl-s3-cas-if-none-match--clamav-155-ext-sodium-4-mib-seekable-crypto--zero-leak-streaming-delivery-streamedresponse--nginx-location--_internal_files)).

#### Rejected Alternatives
- **`ON DELETE RESTRICT` FKs from `doc_legal_holds` to `v_nodes`/`v_file_revisions`:** Couples host schema to upstream migrations, surfaces raw SQLSTATE `23503`, and introduces lock-order deadlocks (`H → N` vs `N → H`).
- **Controller-Only Legal Hold Checks:** Bypassed by background `PurgeDriveJob`, trash sweepers, and internal Wire calls.
- **Using `v_file_revisions.keep_forever = true` Alone:** Mutable boolean with no statutory retention date floor, audit basis, drive/subtree coverage, or WORM trigger.

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`DocumentVault`, `DocumentTemplates`), `apps/crm-core` (`Crm`, `Attendance`, `Construction` via `office-files.legal_hold.place` Wire RPC).
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.2`, `P5.6`, `P5.7`), [Phase 09](../phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) (`P9.3`).

---

## ADR-032: Dual-Track Zero-AGPL `DocumentTemplates` & PDF Engine (Track A: Typst Apache-2.0 for RU Statutory Forms/TipTap; Track B: Node 26 Safe Declarative OOXML AST Merge + Hardened LibreOffice `>=26.2.7`; Gotenberg & WeasyPrint Banned)

#### Status
Accepted — Permanently resolves Q3.2 under Zero-AGPL / Zero-Royalty constraints.

#### Context
FlexCRM must render pixel-accurate Russian statutory forms (УПД 5.03 ЕД-7-26/970@, КС-2/КС-3 Пост. № 100, Т-13 timesheets, invoices, estimates, ГОСТ Р 7.0.97-2016 п. 5.23 ЭП stamps, TipTap→PDF/A-2b) alongside lawyer/tenant-editable `.docx` contracts and acts with `{{vars}}` and loops — with zero AGPL/per-seat royalties, zero SSTI/RCE risk, and zero Chromium/WeasyPrint SSRF exposure.

#### Decision
1. **Dual-Track Stateless Pipeline (`apps/office-files/DocumentTemplates`):**
   - Schema `files.doc_templates`, `files.doc_template_versions`, `files.doc_render_jobs` (`ENABLE + FORCE RLS`, `UNIQUE (company_id, idempotency_key)` `jcs-sha256-v1:`, gated by `TariffEntitlementRestriction(vaulter.doc_templates_pdf, exemptsSuperAdmin: false)`):
   - **Track A (`typst_system` / `tiptap_typst` — Typst Rust CLI, Apache-2.0):** Statutory RU forms, multi-page financial/estimate tables (`table.header(repeat: true)`), ЭП stamps, and TipTap→PDF/A-2b. Invoked with `--pdf-standard a-2b --ignore-system-fonts --font-path /usr/share/fonts/flexcrm --root /work/job` (no network/disk egress). Static template validator forbids `plugin(` (blocking WASM sandbox escape class `CVE-2026-115889`) and recursion depth `> 32`. Benchmarked at `105.7 ms` (1p) / `157 ms` (500p, `0.3 ms/p` — `55.4×` faster than WeasyPrint).
   - **Track B (`ooxml_declarative` — Node 26 Safe Declarative OOXML AST Merge + Hardened LibreOffice Headless `>= 26.2.7` / `>= 26.8.2`, MPL-2.0):** Editable `.docx` contracts/acts:
     - *Pre-ingest & Pre-render Sanitizer:* `DocxZipArchiveGuard` (`<=2,000` entries, `<=50 MiB`, `<=100×` compression ratio, zero zip-slip/symlinks/XXE/encrypted OLE) + OOXML sanitizer stripping `TargetMode="External"` (except `https://`/`mailto:` hyperlinks), `r:link`, `w:attachedTemplate`, `INCLUDEPICTURE`/`INCLUDETEXT`/`LINK`/`DDE`/`DDEAUTO`, `vbaProject.bin`, `w:altChunk`, `w:object`, ActiveX.
     - *Declarative AST Merge (0 `eval`, 0 Node `vm`):* Normalizes split `<w:r><w:t>` runs; allows strictly `{{path.expr}}` (`[a-zA-Z0-9_.]+`, XML-escaped), pure formatters (`money_ru`, `date_ru`, `words_ru`), `{{#each}}` (max `50k` iterations, nesting `<=8`), `{{#if}}/{{else}}` (0 function calls), and `{{@ep_stamp signer}}`.
     - *Hardened LibreOffice Container:* `--network none`, `--read-only`, `cap-drop=ALL`, `no-new-privileges`, `tmpfs /tmp:size=512m,noexec`, cgroup RAM `1.5 GiB`, per-job `-env:UserInstallation=file:///tmp/lo_<job_id>`, baked `registrymodifications.xcu` (`MacroSecurityLevel=4`, `BlockUntrustedRefererLinks=true`), `writer_pdf_Export` (`SelectPdfVersion=2` PDF/A-2b), hard `60s` timeout, process killed per job.
2. **Frozen Snapshot & CAS Immutability:** `crm-core` transmits frozen RFC 8785 JCS `data_snapshot_jcs` + `data_snapshot_sha256` over `office-files.templates.render_from_snapshot` (0 PHP imports from `crm-core`). Rendered artifacts commit to Vaulter CAS as immutable revisions `vaulter:{nodeId}:{revisionId}:{blobRef}` (and auto-place 402-ФЗ Legal Hold when posted).
3. **Upstream Neutral SPI:** Add `Vaulter\EditorPro\Contracts\{DocumentTemplateRenderer, DocumentPdfExporter}` to `vaulter-editor-pro`.

#### Real-Code Verification / Constraints
- Verified `vaulter-editor-pro/packages/exchange/src/Security/DocxZipArchiveGuard.php:23-339` already implements ZIP bomb, XXE, and external-rel guards — reused directly on template ingest and pre-render.
- Verified `vaulter-editor-pro/packages/exchange/src/Operations/ExchangeOperations.php:1017-1019` (`buildCommandActor()`) nulls non-integer UUID `tenant_id` — fixed in `P0.4`.
- Embedded `@vaulter/editor-pro-docx` CLI (`node packages/docx/dist/cli.js`) runs inside the `office-files` PHP worker with Node `>= 26.13.1` + `libatomic1` via `symfony/process`.
- `ContentProtectionPolicy` currently resides in `vaulter-ai` (does not restrict human edits); human protected sections remain an optional `vaulter-editor-pro` extension.

#### Rejected Alternatives
- **Gotenberg:** Heavy Chromium+LO daemon footprint and severe 2026 SSRF/LFI/ExifTool CVEs (`CVE-2026-42595`, `CVE-2026-42591`, `CVE-2026-55229`, `CVE-2026-42590/42589/40281`).
- **WeasyPrint:** `55.4×` slower on 500-page tables (`8.672s`), SSRF/path-traversal CVEs (`CVE-2025-68616`, `CVE-2026-49452`, `CVE-2026-55073`), and no `.docx` output.
- **`docx-templates` (JS `eval`/`vm`):** Confirmed SSTI/RCE vector on customer-uploaded templates.
- **Commercial `docxtemplater` Paid Modules / iText / Aspose:** Violate Zero-AGPL / Zero-Royalty CI gate.

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`DocumentTemplates`, `OfficeCollab`), `apps/crm-core` (`Crm`, `Attendance` T-13, `Construction` КС-2/КС-3), `docker/`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.5`, `P5.6`, `P5.7`), [Phase 09](../phases/phase-09-office-wave15-and-vertical-construction/PHASE.md) (`P9.2`, `P9.4`).

---

## ADR-033: `vaulter-sheets` Projection Reuse (`PublishCellProjection`/`ReadCellProjection`), CF-Safe Worktree & Mandatory CSV CWE-1236 Neutralization

#### Status
Accepted — Permanently resolves Q3.3 Part 1 (correcting earlier "7 empty tables" misconception against verified `vaulter-sheets` source).

#### Context
`vaulter-sheets` (Univer OSS `1.5.2`, `@vaulter/sheets-runtime :3100` + `@vaulter/sheets-realtime :3101`) must serve fast cell-range reads to REST, MCP (`vaulter.read_sheet_range`), and KnowKit RAG without launching Univer per read, safely gate conditional formatting (CF) shifts containing custom formulas, and enforce spreadsheet formula-injection neutralization (OWASP CWE-1236) on CSV export.

#### Decision
1. **Reuse & Extend Existing `PublishCellProjection` / `ReadCellProjection` (Zero Rewrite):**
   - Retain upstream `PublishCellProjection` (`OutboxConsumer` `sheets.cell_projection`) and `ReadCellProjection` across all 7 real `v_sheets_projection_*` tables (`builds`, `heads`, `sheets`, `tables`, `columns`, `rows`, `cells`), extending with:
     - **Sparse-Sheet Bomb Caps:** Enforce `max_populated_cells = 250,000`, `max_row_idx = 1,000,000`, `max_col_idx = 16,384`, `max_cell_chars = 32,768`, iterating strictly sparse `Object.keys(cellData)`.
     - **RAG Indexing Event:** Emit `vaulter.sheets.projection_ready` on `v_outbox` after atomic `v_sheets_projection_heads` pointer swap so `knowkit-worker` indexes sheet projections directly.
     - **Online ACL Gate:** Every `ReadCellProjection::ranges()` call (REST or MCP) runs behind online `AccessResolver::can(Ability::View)` (`active_role_id` + PG 19 `WAIT FOR LSN`).
2. **CF-Safe Worktree & Explicit Custom-Formula Shift Gate:**
   - Keep existing `shiftCfResources()` in `@vaulter/sheets-runtime` (auto-shifting non-formula CF rules and blocking custom-formula CF shifts); enhance the rejection into structured **`HTTP 409 Conflict` (`CF_SHIFT_GATE_CUSTOM_FORMULA`)** detailing conflicting `{cfId, ranges, formula}` and accepting explicit user-confirmed retry flag `policy: "detach_conflicting_cf"`.
   - All 17 `WorkbookCommand` mutations execute strictly outside DB TX with RFC 8785 JCS SHA-256 idempotency, optional `@ironcalc/nodejs: 0.9.1` formula verification, and `child_process.fork` worker recycling every 50 tasks (`:3100`).
3. **Mandatory Non-Disableable CSV CWE-1236 Neutralization:**
   - Keep `formula_injection_defense: true` locked enabled in `@vaulter/sheets-runtime/src/exchange/csv.ts`; verify via security fuzz suite (OWASP CWE-1236 / ASVS 5.0 V1.2.10) that strings starting with optional whitespace + `{'=','+','-','@','\t','\r','\0'}` are escaped while numeric negative values (`CellValueType === 2`, e.g., `-42.5`) are never corrupted.

#### Real-Code Verification / Constraints
- **Phase 00 UUID Blocker (`P0.4`):** 8+ files in `vaulter-sheets` hardcode `bigint` / `?? 0` / `'0'` for `tenant_id`/`subject_id` (`sheets_{commands,exchange_jobs,exchange_admissions}.sql`, `SheetsSchema.php:55-72`, `CommitWorkbookCommand.php:331,334,407`, `AppendWorkbookMutation.php:258,260`, `ExchangeActorScope.php:25,28`, `WorkbookExchange.php:1121`, `RunWorkbookCommand.php:60,63`, `RunWorkbookExchange.php:78,81`, `LaravelWorkbookRecoveryContext.php:25`) — fixed in `P0.4` via `HostKeyColumns::sqlType()`.
- **Real Projection Schema Verified:** `v_sheets_projection_*` tables carry **no `tenant_id`** (scoped via `document_id`/`build_id`) and use 1-based `row_no`/`column_no` plus `kind`, `literal`, `formula`, `calculated`, `calc_error`, `number_format`, `display_text` (refuting Research 04's invented `row_idx`/`col_idx`/`value_type`).
- Verified already implemented upstream: `PublishCellProjection.php`, `ReadCellProjection.php`, `operation.ts:835-900` (`shiftCfResources`), `csv.ts:41-49, 282` (`formula_injection_defense: true`), `ironcalc.ts` (`@ironcalc/nodejs 0.9.1`).
- `exchange.formats` MUST be passed as a PHP `list<string>`; public WSS `vaulter-sheets.realtime.url` is separated from internal `:3101` healthcheck.

#### Rejected Alternatives
- **Building a Custom Host Projection Pipeline Against Invented Column Names:** Duplicates working upstream code and breaks on real `sheets_projection_*.sql` migrations.
- **Silently Dropping or Regex-Rewriting Custom CF Formulas on Insert/Delete:** Corrupts financial and construction estimate (`КС-2`) spreadsheets silently.
- **Making CSV CWE-1236 Defense Configurable (`false`):** Exposes users to Excel DDE/formula RCE on exported sheets.
- **Commercial `@univerjs-pro/*` or SheetJS `xlsx`:** Blocked by Zero-AGPL / Zero-Royalty CI gate.

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`Spreadsheets`), `apps/ai-gateway` (`KnowledgeRag`, `McpHub`), `docker/`.
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.4`, `P5.7`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.3`).

---

## ADR-034: `vaulter-ai` 20-Table Placement in `files`, 4 Per-Tenant Runtime Barriers Around `VaulterPluginActivationGate`, Dual GUC (`flexcrm.company_id` + `vaulter.tenant_id`) & Redis Streams / Reverb Replacement of PG `LISTEN/NOTIFY`

#### Status
Accepted — Permanently resolves Q3.3 Part 2 and harmonizes `vaulter-ai` with PgBouncer transaction pooling, `apps/ai-gateway`, and KnowKit multimodal RAG.

#### Context
`vaulter-ai` introduces 20 `v_ai_*` tables (`core`: 10, `chat`: 4, `channel`: 1, `secrets`: 1, `documents`: 4) and enforces same-connection co-location with core Vaulter tables (`AiDocumentsSchema::assertSameConnectionAsCore()`). Live source inspection revealed four critical runtime hazards: (1) `VaulterPluginActivationGate` is process-global static state; (2) `v_ai_dispatches` lacks a `tenant_id`/`company_id` column; (3) Vaulter's native `RlsPolicyBuilder` reads GUC `vaulter.tenant_id` whereas FlexCRM host tables read `flexcrm.company_id`; (4) `OfficeServiceProvider.php:217` streams SSE via PostgreSQL `LISTEN/NOTIFY`, which breaks under PgBouncer `pool_mode = transaction` and pins PHP-FPM workers.

#### Decision
1. **20-Table Placement in `files` & `v_ai_dispatches` RLS Patch:**
   - Keep all 20 `v_ai_*` tables in tenant DB `acc_<hex>` schema `files`, owned by `apps/office-files`; `apps/ai-gateway` interacts statelessly via `WireClient` (`jcs-sha256-v1:`) and `McpHub` (`OfficeAiBridge` explicit table allowlist).
   - Patch `files.v_ai_dispatches` via host migration adding `company_id UUID NOT NULL` populated by `BEFORE INSERT` trigger joining **`files.v_ai_owner_routes r ON r.proposal_id = NEW.proposal_id`** (verifying `route_tenant === flexcrm.company_id`, `ENABLE + FORCE RLS`, partial index `(company_id, state, available_at) WHERE state = 'ready'`).
   - Add host `files.v_ai_run_delegations` (`ENABLE + FORCE RLS`, `expires_at <= issued_at + interval '900 seconds'`, bound to `(company_id, initiator_user_id, active_role_id, pv_vector)` — **never** stored inside `v_ai_runs.input`).
2. **Dual GUC Lockstep (`flexcrm.company_id` + `vaulter.tenant_id`):**
   - Every `TenantSqlTransaction` / `ContextRequestBoundary` in `apps/office-files` sets **both** the 6 canonical `flexcrm.*` GUCs (`flexcrm.account_id`, `flexcrm.company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_id`, `flexcrm.active_role_id`) AND **`vaulter.tenant_id = flexcrm.company_id`** in the same 1-roundtrip CTE so native `RlsPolicyBuilder` (`v_*`) and host `files.*` policies remain locked in parity.
3. **4 Mandatory Per-Tenant Runtime Barriers Around Process-Global `VaulterPluginActivationGate`:**
   - **Barrier 1 (`ContextRequestBoundary` Lifecycle):** HTTP & Queue middleware configures `VaulterPluginActivationGate` per `company_id`, enforces `TariffEntitlementRestriction(exemptsSuperAdmin: false)`, and clears static state unconditionally in `finally`/`terminate()` (backed by `pm.max_requests = 1`).
   - **Barrier 2 (`FlexCrmAiHostPolicy`):** Enforces `inputCostMicrosPerMillion` / `outputCostMicrosPerMillion` (0 `float`), `read_token <= 900s`, excerpt cap `<= 20 rows / 16 KiB`, and mandatory non-null `active_role_id`.
   - **Barrier 3 (Fenced `CollaborationProtocolDriver` Decorators):** `FencedYjsProtocolDriver` (server Yjs `clientID ∈ [1..2^31-1]`, 4-vector `pv` check, strictly `text.replace_exact@1` on live journal docs) and `FencedUniverSheetsProtocolDriver` (zero direct AI writes to live Sheets — read-only via `v_sheets_projection_*` + proposal artifacts).
   - **Barrier 4 (`GatewayLlmPort` + `ResumableOfficeExecutor` + `ApprovedCommandContextResolver`):** Runs execute via `v_ai_run_delegations` (`<=900s`); cross-user proposal commits re-verify the initiator's live `active_role_id` and 4-vector `pv` at commit time.
4. **Redis Streams + Laravel Reverb Replacement of PG `LISTEN/NOTIFY`:**
   - Disable PG `LISTEN` SSE (`P0.4` config switch). Publish AI run events to **Redis Streams `vaulter:ai:stream:<company_id>:<run_id>` (`TTL = 1h`)** and deliver real-time updates to clients via **Laravel Reverb** (`apps/comms-social`, `:8081`) — zero PgBouncer session pinning and zero PHP-FPM exhaustion.
5. **KnowKit Multimodal RAG & Zero-Leak `DiscloseEvidenceTool` Seam:**
   - Because built-in `v_ai_text_blocks` indexes only `paragraph`/`heading` in `vaulter/rich-text`, `knowkit-worker` (IBM Docling MIT + TableFormer + Tesseract `rus,eng`) consumes `v_outbox` (`vaulter.revision.committed`, `vaulter.sheets.projection_ready`, `vaulter.node.{moved,trashed,purged}`), persists `halfvec(1024)`/`bit(1024)` HNSW vectors in `ai_knk` (`pgvector >= 0.8.2`, `SET LOCAL hnsw.iterative_scan = 'relaxed_order'`, `hnsw.max_scan_tuples = 20000`, coarse `ancestor_scope_ids` synced from `v_node_ancestors WHERE crosses_boundary = FALSE`), and `DiscloseEvidenceTool` batch-verifies every candidate `node_id` via `FlexCrmVaulterPermissionDriver` (`active_role_id` + PG 19 `WAIT FOR LSN`) prior to LLM prompt/citation assembly.

#### Real-Code Verification / Constraints
- Verified in `~/projects/packages/vaulter-ai`: `AiDocumentsSchema.php:34-47` (`assertSameConnectionAsCore()`), `OfficeCoreSchema.php:351-364` (`v_ai_dispatches` has no `tenant_id`, joins `v_ai_owner_routes(proposal_id)`, uses column `state` not `status`), `OfficeServiceProvider.php:217` (PG `LISTEN` SSE), and 2 service providers violating `S21` auto-migrations (fixed in `P0.4`).
- Verified `vaulter/packages/core/src/Modules/VaulterPluginActivationGate.php:19` & `CoreKernelRegistrar.php:149` (process-global singleton), plus `RlsPolicyBuilder.php:48` / `VaulterDatabase.php:340` (`vaulter.tenant_id` GUC).

#### Rejected Alternatives
- **Splitting `v_ai_*` Into a Separate `ai-gateway` Database:** Fails `AiDocumentsSchema::assertSameConnectionAsCore()` and breaks transactional atomicity with `v_documents` and `v_document_suggestions`.
- **Retaining PG `LISTEN/NOTIFY` SSE in PHP-FPM:** Incompatible with PgBouncer `pool_mode = transaction` and exhausts PHP-FPM workers under concurrent AI sessions.
- **Joining `v_ai_dispatches` Trigger Against `v_ai_runs` (Research 04 Draft):** Fails on real PG schema (`v_ai_dispatches` references `v_ai_owner_routes(proposal_id)` and uses column `state`).
- **Persisting Delegation Credentials Inside `v_ai_runs.input`:** Exposes short-lived auth context inside long-lived audit/run payloads.

#### Affected Cells & Phases
- **Cells:** `apps/office-files` (`DocumentVault`, `OfficeCollab`), `apps/ai-gateway` (`AgentRuntime`, `KnowledgeRag`, `McpHub`), `apps/comms-social` (`Reverb`).
- **Phases / Tasks:** [Phase 00](../phases/phase-00-runtime-and-upstream-prs/PHASE.md) (`P0.4`, `P0.5`), [Phase 05](../phases/phase-05-digital-office-dms-vaulter/PHASE.md) (`P5.1..P5.7`), [Phase 07](../phases/phase-07-ai-mcp-hub-agents-and-rag/PHASE.md) (`P7.2..P7.7`).
