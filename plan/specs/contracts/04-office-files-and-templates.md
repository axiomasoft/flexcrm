# Contract Slice 04 — Digital Office DMS, Vaulter, Sheets, Templates & Legal Holds (`apps/office-files`)

> **Owner Cell:** `apps/office-files` (`Vaulter*`, `DocumentTemplates`, `LegalHold`; PG 19 schema `files` — 74 `v_*` tables + host extensions)
> **Related Specs:** [S03 Hub](../S03-contracts-rest-wire-events-mcp.md) · [S01 Office-Files DDL](../ddl/04-office-files.md) · [S04 DMS & Entity ACL](../access/03-dms-vaulter-and-entity-acl.md) · [ADR-027..034](../../decisions/04-dms-vaulter-office.md) · [vaulter.php](../../examples/config/vaulter.php).

---

## 1. REST v1 API Surface (`/api/v1/{drives,files,docs,sheets,templates,legal-holds}/*`)

Every transaction executes the dual-GUC `TenantSqlTransaction` CTE setting BOTH `flexcrm.*` AND `vaulter.tenant_id = flexcrm.company_id`. Zero-AGPL S3 CAS (SeaweedFS / Ceph RGW / RU S3) enforces `If-None-Match: "*"` conditional PUT; `clamd >= 1.5.5` runs fail-closed outside DB TX; 4 MiB seekable `ext-sodium` `SegmentedSecretStreamCipher` (`VAULTER-SECRETSTREAM-1\0` 23-byte header) encrypts all blobs (0 permanent presigned URLs, `directUrl()` blocked).

| Method & Path | AzGuard / Vaulter Gate | Key Contract Rules & Error Codes |
|---|---|---|
| `CRUD /api/v1/drives` | `EnumeratingAzGuardPermissionDriver` (`Vaulter\Drive\Contracts\Access\PermissionDriver`; `personal \| company \| crm_entity \| vertical_object`) | `DeleteDrive` checks `NodeDeletionGuard` (`423 legal_hold_active`); `PurgeDriveStepAction` carries trusted tenant ref and establishes `SET LOCAL` via parameterized `SELECT set_config(...)` BEFORE querying `$drive` (`$drive->tenant_id`), distinguishing unverifiable lookup from completed purge |
| `CRUD /api/v1/files/nodes/{folders,files,documents}` | `AccessResolver::evaluateMany()` / `can()` (`active_role_id`) | Limited Access via `inherit_grants = false` + `v_node_ancestors` (`crosses_boundary`); all 5 deletion paths (`TrashNode`, `PurgeNode`, `DeleteDrive`, `PurgeDriveStep`, `DeleteRevision`) return **`423 legal_hold_active`** under 402-ФЗ Legal Hold |
| `POST /api/v1/files/uploads/{stage,tus,complete}` | `canCreateIn()` + `StorageGauge` | 8 MiB TUS / S3 Direct Multipart `<= 5 GiB`; idempotency keys on `Idempotency-Key` + composite JCS metadata & streamed SHA-256 content digest checked BEFORE `expires_at`; `stage()` & `Vaulter\Media\Content\ClamAvContentScanner` `zINSTREAM` scan run outside PG TX; over-quota → `402 quota_storage_exceeded` (`storage.legal_hold_bytes` excluded from operational write-block!), oversized → `413 file_size_exceeded`, ClamAV outage → `503 malware_scan_unavailable`; S3 GC grace strictly `> PITR + 48h` (`217h` min for `168h` PITR) |
| `GET /api/v1/files/{id}/stream` & `GET /api/v1/files/stream/{grantToken}` | Online `Ability::Download` + `active_role_id` + `scan_status='clean'` | Issues short-lived **`stream_grant` (`TTL 1..300s`)**; supports HTTP `206 Partial Content` Range via `EncryptedReadStream` (segment math accounts for 23-byte header) using `ContextRequestBoundary::send()` |
| `GET /api/v1/files/{id}/capabilities`, `PUT / DELETE /api/v1/files/{id}/grants`, `POST /api/v1/files/{id}/restrict-inheritance` | `Ability::ManagePermissions` | Mutates `v_node_grants` / `inherit_grants=false`, maintains `v_node_ancestors`, bumps 4-vector `v_collaboration_permission_versions` & pushes Redis `vaulter:collab:control` |
| `POST /api/v1/docs/{id}/collab-token` | `vaulter.collab` (`exemptsSuperAdmin: false`) + `Ability::View\|Edit` | Issues HS256 JWT (`TTL <= 300s`) embedding 4-vector `pv` (`drive:`, `node:`, `subject:`, `global`) for `@vaulter/collaboration-hub` (`:1234`) |
| `POST /api/v1/docs/{id}/docx/{import,export}` & `GET/POST /api/v1/docs/{id}/suggestions` | `Ability::Edit` / `View` | `RunDocxExchangeJob` invokes embedded `@vaulter/editor-pro-docx` CLI via `symfony/process` after `DocxZipArchiveGuard` (XXE/Zip-Bomb/External-Rel check) |
| `POST /api/v1/sheets/{id}/collab-token` | `vaulter.sheets` (`exemptsSuperAdmin: false`) | Issues HS256 JWT (`TTL <= 300s`, 4-vector `pv`) for `@vaulter/sheets-realtime` (`:3101`) |
| `POST /api/v1/sheets/{id}/commands` | `vaulter.sheets` + `Ability::Edit` | Supports `exact_base \| rebase_cells \| revalidate_by_id`; RFC 8785 JCS SHA-256 computed outside TX; custom-formula CF conflict → **`409 cf_shift_gate_custom_formula`** (opt-in `policy: "detach_conflicting_cf"`) |
| `POST /api/v1/sheets/{id}/exchange/{import,export}` & `GET /api/v1/sheets/{id}/projection` | `vaulter.sheets` + `Ability::View\|Edit` | `exchange.formats` (`list<string>`); mandatory CSV CWE-1236 formula-injection defense (`formula_injection_defense: true`, non-disableable); `/projection` reads `v_sheets_projection_*` via `ReadCellProjection` |
| `CRUD /api/v1/templates` & `POST /api/v1/templates/{id}/render` | `vaulter.doc_templates_pdf` (`exemptsSuperAdmin: false`) | Dual-track zero-AGPL render: Typst (Apache-2.0) + Node 26 Safe Declarative OOXML AST Merge + hardened LibreOffice `>= 26.2.7` (`--network none`, `MacroSecurityLevel=4`); returns `vaulter:{nodeId}:{revisionId}:{blobRef}` |
| `GET / POST /api/v1/legal-holds`, `POST /api/v1/legal-holds/{id}/release`, `GET /api/v1/files/{id}/legal-holds` | `office_files.compliance.legal_hold` | Writes `files.doc_legal_holds` (402-ФЗ ст. 29 / НК РФ ст. 23); PG trigger blocks physical `DELETE`, shortening retention, or premature release |

### 1.1 Stream Grant & Nginx `X-Accel-Redirect` Delivery Contract

- **Internal Delivery Block (`location ^~ /_internal_files/`):** `internal; alias /var/lib/vaulter/delivery/; disable_symlinks on; if_modified_since off; max_ranges 1; sendfile on; tcp_nopush on; aio threads; open_file_cache off;`
- **PHP Encrypted Stream Pool (`location ~ ^/api/v1/files/stream/`):** Dedicated `php8.6-fpm-stream.sock`, `fastcgi_buffering off; fastcgi_read_timeout 300s; gzip off;`
- **Mandatory `always` Response Security Headers (both blocks):**
  - `Cache-Control: private, no-store` · `Pragma: no-cache` · `X-Content-Type-Options: nosniff` · `Content-Security-Policy: default-src 'none'; sandbox` · `Referrer-Policy: no-referrer` · `Strict-Transport-Security: max-age=63072000; includeSubDomains`
- **Anti-Smuggling Proxy Guard:** Every external `proxy_pass` block sets `proxy_ignore_headers X-Accel-Redirect X-Accel-Expires X-Accel-Limit-Rate X-Accel-Buffering;`.

---

## 2. Internal Wire RPCs (`/internal/v1/office-files/*`, `txLevel === 0`)

| Wire Endpoint (`POST`) | Operation ID | Callers | Request / Response Summary |
|---|---|---|---|
| `POST /internal/v1/office-files/drives/ensure-entity-drive` | `office-files.drives.ensure_entity_drive` | `crm-core` (`Crm`, `Construction`) | `{profile: "crm_entity"\|"vertical_object", entity_type, entity_id, seed_folders[]}` → `{drive_id, root_node_id}` (e.g., `01_ПД_РД..06_ЭДО_Квитанции`) |
| `POST /internal/v1/office-files/uploads/create-session` | `office-files.uploads.create_session` | `comms-social` | Provisions staged upload token for chat/feed attachment without copying blobs |
| `POST /internal/v1/office-files/blobs/bind-pointer` | `office-files.blobs.bind_pointer` | `comms-social` | Binds uploaded blob pointer returning composite `vaulter:{nodeId}:{revisionId}:{blobRef}` |
| `POST /internal/v1/office-files/acl/bump-permission-version` | `office-files.acl.bump_permission_version` | `crm-core`, `control-plane` | `{scope_vector: "drive"\|"node"\|"subject"\|"global", target_id}` → increments `v_collaboration_permission_versions` + publishes Redis `vaulter:collab:control` (`4403` immediate WS revoke) |
| `POST /internal/v1/office-files/acl/evaluate-batch` | `office-files.acl.evaluate_batch` | `ai-gateway` (RAG Stage 2/3), `comms-social` | `{node_ids: uuid[], ability: "view"\|"download"\|"edit"}` (`<= 200`) → `{allowed_ids: uuid[], acl_lsn: string}` (strict `active_role_id`) |
| `POST /internal/v1/office-files/templates/render-from-snapshot` | `office-files.templates.render_from_snapshot` | `crm-core` (`Crm`, `Attendance` T-13, `Construction` KS-2/KS-3) | **`L3-04` Atomic Render + 402-ФЗ Hold (`R2-N02`):** `{template_code, output_formats: ["docx"\|"xlsx"\|"pdf"], idempotency_key: "jcs-sha256-v1:...", legal_hold_policy?: {enabled: true, basis_code: "fz402_art29"\|"nk_art23"\|"repair_5y"\|"oks_permanent"\|"gph_50y"\|"t13_standard_5y"\|"t13_hazardous_50y", reporting_year: int, retention_years: int, hold_until: date-time}, snapshot: object}` (`t13_standard_5y` = `5` years, `t13_hazardous_50y` = `50` years for Attendance T-13) → admits `202 Accepted` `{render_job_id}`; worker commits revision AND immutable `files.doc_legal_holds` in **ONE atomic Tx1** (lock order `T->D->TreeLock->N->F->R->H`) BEFORE publishing `files.render.completed` (`{vaulter_ref: "vaulter:{nodeId}:{revisionId}:{blobRef}", sha256, bytes_size, legal_hold_id, hold_until}`)! Source records remain pending (`pending_sign` for KS-2) until receiving the idempotent held-artifact receipt. |
| `POST /internal/v1/office-files/legal-holds/place` | `office-files.legal_hold.place` | `crm-core`, `control-plane` | Retroactively places immutable 402-ФЗ hold on existing uploaded `{node_id, revision_id?, basis_code, hold_until}` (`doc_legal_holds` target/drive/basis frozen on update) |
| `POST /internal/v1/office-files/legal-holds/evaluate-batch` | `office-files.legal_hold.evaluate_batch` | `crm-core` (`VerticalHost::onPurge`) | `{drive_profile, entity_ids[]}` → `{held_node_ids[]}` (`onPurge` aborts with `423` if non-empty) |
| `POST /internal/v1/office-files/documents/get-read-snapshot` | `office-files.documents.get_read_snapshot` | `ai-gateway` (`vaulter-ai`) | Returns bounded excerpt (`<= 20` rows / `16 KiB`) + `read_token` (`TTL <= 900s`) after live ACL check |
| `POST /internal/v1/office-files/documents/apply-proposal` | `office-files.documents.apply_proposal` | `ai-gateway` (`ConfirmationGate` commit) | Applies approved `v_ai_proposals` patch (`text.replace_exact@1` only on live `journal`; 0 AI writes on live Sheets) |
| `POST /internal/v1/office-files/nodes/request-erasure` | `office-files.nodes.request_erasure` | `comms-social` (152-ФЗ St. 21) | **`L3-32` Per-Cell Terminal Status:** Returns **`202 Accepted` `{erasure_id, status: "accepted"}`** when async blob/revision purge is queued (resolves via `vaulter.erasure.completed` event & `GET /internal/v1/office-files/nodes/erasure/{erasure_id}`), **`200 OK` `{erasure_id, status: "completed", purged_at}`** once terminal purge finishes, OR **`423 legal_hold_active` `{erasure_id, status: "legally_held", held_artifacts[]}`** when 402-ФЗ statutory hold wins. Coordinator MUST NOT issue RKN `#179` certificate while status is `accepted`! |
| `GET /internal/v1/office-files/nodes/erasure/{erasure_id}` | `office-files.nodes.get_erasure_status` | `comms-social` (152-ФЗ coordinator reconciliation) | Returns current per-cell erasure state `{erasure_id, status: "accepted"\|"completed"\|"legally_held", purged_at?, held_artifacts[]}` for crash-safe reconciliation alongside `vaulter.erasure.completed` |
| `POST /internal/v1/office-files/entities/exists-batch` | `office-files.entities.exists_batch` | `crm-core` (`integrity_sweep_relations`) | Batch existence check (`<= 500` node IDs) |

- **Consumed by `apps/office-files` (Pre-TX Prefetch):** `POST /internal/v1/access/fetch-entity-snapshot` (`<= 250ms`, fail-closed) refreshes `files.crm_entity_acl_entries` whenever `entityAclEpoch` in `flexcrm:org_scope` exceeds local projection.

---

## 3. Node `>= 26.13.1` Sidecars, Redis Control Channels & WS Close Codes

| Sidecar / Service | Bind Port / Transport | Protocol & Hard Isolation Contract |
|---|---|---|
| **`@vaulter/collaboration-hub`** (Hocuspocus v4 `^4.9.0`, Yjs `^13.6.33`, TipTap `^3.34.0`) | WS **`:1234`** · Loopback mgmt **`127.0.0.1:1235`** (`/livez`, `/readyz`, `/metrics`, `POST /control`) | `strict_profile = true` (zero Redis for doc state; Protocol-2 immediate PG append); Yjs `clientID` split (`[1..2^31-1]` server/AI vs `[2^31..2^32-1]` clients); L7 sticky routing by `hash(document_id)`; validates 4-vector `pv` (`HTTP 409` fenced reject on drift) |
| **`@vaulter/sheets-runtime`** (Univer OSS `1.5.2` + optional `@ironcalc/nodejs 0.9.1`) | Internal HTTP **`:3100`** | `child_process.fork` worker recycled every 50 tasks; evaluates formulas, `shiftCfResources()`, CSV CWE-1236, XLSX import/export; zero direct PG access |
| **`@vaulter/sheets-realtime`** (Univer OSS `1.5.2`) | Internal WS **`:3101`** (public WSS via `vaulter-sheets.realtime.url`) | Fenced rooms (`ROOM_PEER_LIMIT = 32`, 15s PG owner lease renewed every 5s); subscribes to Redis `vaulter:collab:control` for instant `4403` revocation |
| **`@vaulter/editor-pro-docx`** | Embedded CLI (`symfony/process` + `libatomic1`) | No daemon; invoked inside `office-files-worker` (`RunDocxExchangeJob`) with memory/timeout caps |
| **`doc-renderer-toolchain` (`L3-42`)** | **Embedded sandboxed subprocess inside `office-files-worker`** *(zero standalone renderer container; matches 19-container `29.25 GiB` topology in `office-files.service.json` & `safety/04`!)* | Typst Rust binary (Apache-2.0, `0 plugin()`) + Node 26 Safe OOXML AST Merge + hardened LibreOffice `>= 26.2.7` (`--network none`, `--read-only`, `cap-drop=ALL`, `60s` timeout, `MacroSecurityLevel=4`, `BlockUntrustedRefererLinks=true`). Peak concurrent renderer subprocess RAM is bounded and load-qualified strictly within `office-files-worker`'s container memory budget! |
| **`clamd >= 1.5.5` (`L3-42`)** | Unix domain socket / TCP `3310` (**`mem_limit: 3584M`**) | `zINSTREAM\0` 64 KiB chunk streaming; disk-backed `/tmp/scans` (never `tmpfs`), volume `/var/lib/clamav-data` (never mount over `/etc/clamav`); fail-closed `503 malware_scan_unavailable` |

- **Verified Collab/Sheets WebSocket Close Codes (`rooms.js`):**
  - `4001` (`TOKEN_EXPIRED`): Refresh JWT once via `POST /collab-token`; stop on HTTP `401`/`403`.
  - `4403` (`FORBIDDEN` — role switch, ACL revoke, tariff off): **NO auto-reconnect (`shouldConnect = false`)**; wipe unsaved local buffer, re-check `/capabilities`.
  - `4404` (`DOCUMENT_GONE`): Terminal unmount (trashed/purged).
  - `4409` (`EPOCH_CHANGED` / fenced reject): Destroy local `Y.Doc`/`FWorkbook`, fetch fresh metadata+JWT, clean `SyncStep1`.
  - `4412` (`HANDOFF`): Reconnect with jitter (`1–15s`) to sticky owner.
  - `4413` (`UPDATE_TOO_LARGE`/`DOCUMENT_TOO_LARGE`): Terminal payload error.
  - `4429` (`RATE_LIMITED`/`TOO_MANY_CONNECTIONS`/`TOO_MANY_ROOMS`): Backoff+jitter or capacity banner.
  - `4503` (`DRAINING`): Reconnect with jitter to surviving hub.
- **Redis 7 Control Channels (ZERO document payload bytes & ZERO raw 152-FZ PII in Redis — `L3-05`):**
  - `vaulter:collab:control` (Pub/Sub revocation push) · `vaulter:collab:pv:<company_id>` (watermark hash, TTL `360s`) · `flexcrm:acl_lsn:<company_id>:<user_id>` (read-your-writes LSN, TTL `15s`) · `vaulter:ai:stream:<company_id>:<run_id>` (AI progress Redis Stream carrying **strictly masked PII tokens `[[PII:...]]`**, TTL `1h`, demasked strictly at authenticated delivery boundary; replaces banned PG `LISTEN/NOTIFY`).

---

## 4. Domain Events (`vaulter.*` & `files.*`)

| Prefix | Canonical Event Names | Ordering Key | Consumers |
|---|---|---|---|
| **`vaulter.*`** | `vaulter.node.{created,moved,trashed,purged}`, `vaulter.revision.committed`, `vaulter.acl.effective_permissions_changed`, `vaulter.inheritance.changed`, `vaulter.sheets.projection_ready`, `vaulter.erasure.completed` | `vaulter:node:{node_id}` | `ai-gateway` (`KnowKit` OCR/RAG ingest & tombstone), `comms-social` (Audit, notifications, document discussions, erasure terminal receipt), `Construction` (`v_sheets_projection_*` consumer) |
| **`files.*`** | `files.legal_hold.{placed,released}`, `files.render.{completed,failed}` *(sole canonical render event carrying `vaulter_ref`, `legal_hold_id`, `hold_until` per `L3-33`)* | `files:node:{node_id}` | `comms-social` (Audit, render-ready notification), `crm-core` (`Attendance` T-13, `Construction` KS-2/KS-3 `pending_sign -> signed_locked`) |

---

## 5. Boundary-Free MCP Tool Catalog (`vaulter.*` & `office.*` — 14 Tools)

Uses unified risk enum `read | compute_metered | mutate_reversible | mutate_irreversible | external_egress` (`confirmation_ttl_seconds <= 300`, non-null domain capability, `idempotency_required: true` on confirmed mutations).

| Canonical Name | Wire Name | Risk Class | HITL Confirm (`<= 300s`) | Guard & Constraints |
|---|---|---|---|---|
| `vaulter.search_nodes` | `vaulter_search_nodes` | `read` | No (`ttl: null`) | `EnumeratingAzGuardPermissionDriver` (`active_role_id`) + `WAIT FOR LSN` |
| `vaulter.read_document_excerpt` | `vaulter_read_document_excerpt` | `read` | No (`ttl: null`) | `<= 20` rows / `16 KiB`, `read_token <= 900s`, live ACL re-check + PII mask |
| `vaulter.read_sheet_range` | `vaulter_read_sheet_range` | `read` | No (`ttl: null`) | Reads `v_sheets_projection_*` (`ReadCellProjection`) after online ACL |
| `vaulter.propose_document_edit` | `vaulter_propose_document_edit` | `mutate_reversible` | `#24-EX` *(unapplied draft suggestion only)* | Writes `v_ai_proposals` → `v_document_suggestions`; human commit only |
| `vaulter.create_folder` | `vaulter_create_folder` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `canCreateIn()` + `ConfirmationGate`, 0 `ai.*` super-rights |
| `vaulter.update_node_grant` | `vaulter_update_node_grant` | `mutate_irreversible` | **HITL (`<= 300s`, `at1:`)** | `Ability::ManagePermissions` + `ConfirmationGate` |
| `vaulter.render_template` | `vaulter_render_template` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `vaulter.doc_templates_pdf` (`exemptsSuperAdmin: false`); writes output to Drive |
| `office.search_content` | `office_search_content` | `read` | No (`ttl: null`) | Wraps Office Protocol v1 `office.search` over `v_ai_text_blocks` (GIN simple) |
| `office.read_blocks` | `office_read_blocks` | `read` | No (`ttl: null`) | Wraps `office.read` (`<= 20` rows / `16 KiB`, `read_token <= 900s`) |
| `office.describe_document` | `office_describe_document` | `read` | No (`ttl: null`) | Wraps `office.describe` (outline/metadata/sheet tabs, 0 hidden content) |
| `office.prepare_patch` | `office_prepare_patch` | `mutate_reversible` | `#24-EX` *(isolated prepare draft only)* | Wraps `office.prepare` (AES-256-GCM+AAD in `v_ai_proposal_payloads`; capped to 4 built-ins: `text.replace_exact@1`, `text.insert_block@1`, `text.delete_block@1`, `sheet.fill_formula@1`; live `journal` allows ONLY `text.replace_exact@1`; live Sheets = 0 AI writes) |
| `office.commit_patch` | `office_commit_patch` | `mutate_irreversible` | **Mandatory HITL (`<= 300s`, `at1:`)** | Wraps `office.commit` via `ApprovedCommandContextResolver` (`Initiator ∩ Approver`) |
| `office.get_proposal_status` | `office_get_proposal_status` | `read` | No (`ttl: null`) | Wraps `office.status` (`v_ai_proposals` state & OCC head check) |
| `office.verify_proposal` | `office_verify_proposal` | `read` | No (`ttl: null`) | Wraps `office.verify` (dry-run conflict & target-block verification) |
