# Contract Slice 02 — Organization Structure, Access Control, Active Role & Tariffs

> **Owner Cells:** `apps/crm-core` (`OrgStructure`, `AccessControl`, schemas `org`, `access`) + `apps/control-plane` (`GlobalIdentity`, `Entitlements`)
> **Related Specs:** [S03 Hub](../S03-contracts-rest-wire-events-mcp.md) · [Slice 01 Control Plane](01-control-plane-and-tenancy.md) · [S01 Org & Access DDL](../ddl/02-org-and-access.md) · [S02 Auth & Role Switch Flows](../flows/02-auth-role-switch-and-tariff-changes.md) · [S04 Access, Tariffs & Roles](../S04-access-tariffs-roles-and-dms-acl.md) · [ADR-019..026](../../decisions/03-access-roles-tariffs.md) · [sanctum.php](../../examples/config/sanctum.php).

---

## 1. REST v1 API Surface (`/api/v1/auth/*`, `/api/v1/org/*`, `/api/v1/access/*`, `/api/v1/search`, `/api/v1/{imports,exports}/*`)

All mutations require `Idempotency-Key` + RFC 8785 JCS `input_hash`, run **Tx0 `AzGuard::authorize()`** at `DB::transactionLevel() === 0`, and execute **Tx1 `TenantSqlTransaction`** (`SET LOCAL flexcrm.{account_id,company_id,company_mode,visible_company_ids,actor_id,active_role_id}`) + `access.acc_epoch_fence` check. All responses pass `FieldPolicyEnforcer::projectRead()` (zero `Model::toArray()`).

### 1.1 Unified Auth, Sanctum/Fortify Session & Active-Role Switching (`/sanctum/csrf-cookie`, `/api/v1/auth/*`)

Full IdP auth payloads & cookie rules live in [Slice 01 §2](01-control-plane-and-tenancy.md) and [sanctum.php](../../examples/config/sanctum.php) (**ZERO `/register` endpoints** per `D40`/`Н4`; zero PATs in browser `localStorage`).

| Method & Path | Owning Cell | Contract & Error Semantics |
|---|---|---|
| `GET /sanctum/csrf-cookie` | `control-plane` | Sanctum SPA CSRF cookie bootstrap (`EnsureFrontendRequestsAreStateful`, explicit `CORS_ALLOWED_ORIGINS`, `supports_credentials = true`) |
| `POST /api/v1/auth/{login,logout,two-factor-challenge,forgot-password,reset-password}` | `control-plane` | Headless `Laravel Fortify` (`views => false`, `ResetPassword::createUrlUsing()` trusted SPA reset URL, `auth-login` limiter): `HttpOnly; Secure; SameSite=Lax` `flexcrm_session` cookie (explicit `session.store = 'flexcrm_session'` -> Redis 7 DB 2 prefix `sess:`), TOTP 2FA challenge, password reset with strict **anti-enumeration `200 OK`** on `/forgot-password`; **0 `/register`** (`D40`) |
| `GET / POST / DELETE /api/v1/auth/tokens` | `control-plane` | Scoped Sanctum PAT / API key management (`flx_pat_*`, global ceiling `129600m` = 90d, `24h` default at issuance, server-to-server & external MCP only) pinned to immutable `principal_type = 'api_key'` + `(account_id, company_id, active_role_id)` |
| `GET /api/v1/auth/me` | `control-plane` (edge) + `crm-core` (context enrich) | Returns `{identity, active_account_id, active_company_id, company_mode, active_role: {id, code, revision, scope_ceiling}, session_epoch, switchable_roles[], ui_capabilities_hash}` |
| `GET /api/v1/auth/accounts` | `control-plane` | Lists all active L1 account memberships (`cp_identity_accounts`, Н1) |
| `POST /api/v1/auth/switch-account` | `control-plane` | `{account_id, company_id?}` → mints fresh 45s Ed25519 Account Access Assertion (details in [Slice 01](01-control-plane-and-tenancy.md)) |
| `POST /api/v1/auth/switch-role` | `apps/crm-core` | Request: `{company_id, role_id}`. Enforces ANSI/INCITS 359 DSD (`\|active_roles\| = 1`). Tx0 checks H1 membership, `org.holding_mode` (if non-root company), non-revoked assignment & non-archived role. Tx1 upserts `acc_active_role_sessions` (`session_epoch++`, clears `invalidated_at`), writes `azg_audit_log`, emits `access.active_role.switched`. Returns `{company_id, active_role_id, role_code, role_revision, session_epoch, company_mode, ui_capabilities_hash}`. Errors: `403 role_switch_forbidden_for_api_key` (pinned API key), `403 no_active_role_in_company`, `403 role_inactive` (+ `switchable_roles[]`), `409 active_role_mismatch` (header `X-Active-Role-Id`/`X-Company-Id` mismatch), `409 active_role_selection_required` (>1 roles, no default). |

### 1.2 Organization Structure (`/api/v1/org/*` — `apps/crm-core`)

| Method & Path | AzGuard Capability | Tariffler Gate / Key Invariant |
|---|---|---|
| `GET /api/v1/org/companies` / `GET /api/v1/org/companies/tree` | `org.company.view` | Returns `ext.ltree` holding hierarchy visible under `flexcrm.visible_company_ids`; `holding_all` allowed ONLY when `active_role` has `holding_tree` AND `org.holding_mode === true` |
| `POST /api/v1/org/companies` | `org.company.create` | Tx0 checks `org.holding_mode === true` (`403 tariff_feature_disabled`, `exemptsSuperAdmin: false`) + Wire `cp.quotas.acquire_capacity(org.companies.max)` (`402 quota_exceeded`); non-unique INN/KPP/OGRN allowed |
| `PATCH /api/v1/org/companies/{id}` | `org.company.edit` | Moving subtree acquires `pg_try_advisory_xact_lock(hashtextextended('flexcrm:org_tree:companies', 0))` (`409 command_in_progress`), rejects cycle (`NOT (target <@ moving)`), bumps `org.org_tree_meta.org_epoch++` |
| `POST / DELETE /api/v1/org/companies/{id}/members` | `org.member.edit` | Manages `org_company_members` (decoupled from RBAC role assignments) |
| `GET / POST / PATCH /api/v1/org/departments` & `GET /departments/tree` | `org.department.{view,create,edit}` | Class C cap `org.departments.max` (`null` = unlimited) checked locally in Tx1 via `access.consume_entity_quota_v1()` (`402 quota_exceeded`); `ltree` move under advisory xact lock |
| `POST / PATCH / DELETE /api/v1/org/departments/{id}/members` | `org.department.edit` | N:M `org_department_members` (`member \| head \| deputy`), single `is_primary = true` per `(company_id, user_id)` |
| `GET /api/v1/org/users` | `org.member.view` | FLS enforces `salary: hidden` for non-owner roles; `id === cp_identities.id` (Н1) |
| `POST /api/v1/org/invitations` | `org.member.invite` | `S05` order (`L3-01`): commits durable tenant seat-acquisition intent (`operation_id` + input digest) in Tx1 BEFORE calling `cp.quotas.acquire_seat` (`402 quota_seats_exceeded`) + `cp.identity.issue_invitation`; zero auto-merge (Н2/Н4) |
| `DELETE /api/v1/org/members/{userId}` | `wsp.member.remove` | Anti-escalation prevents `company_admin` removing `company_owner`; last-`company_owner` protected by `DEFERRABLE` trigger (`403 lockout_prevented_last_company_owner`). Sets `org_users.status='removed'`, clears local Redis (`<= 30s`), calls `cp.identity.revoke_membership` (`<= 60s`) & `cp.quotas.release_seat` outside TX |
| `POST /api/v1/org/seats/reconcile` | `wsp.member.remove` | Deterministic seat unfreeze/freeze reconciliation after downgrade (`company_owner` never frozen) |
| `GET / PATCH /api/v1/org/settings` | `org.settings.{view,edit}` | `org_settings` guarded by `scope_level` + `user_id` `WITH CHECK`; includes `org.cross_company_dm_enabled` |

### 1.3 Access Control & Dynamic Roles (`/api/v1/access/*` — `apps/crm-core`)

| Method & Path | AzGuard Capability | Key Contract & Anti-Escalation Invariants |
|---|---|---|
| `GET /api/v1/access/roles` / `GET /api/v1/access/roles/{id}` | `access.role.view` | Lists 8 immutable system roles (`is_system=true`, `company_id IS NULL`: `company_owner`, `company_admin`, `department_head`, `sales_manager`, `employee`, `accountant`, `external_auditor`, `ai_agent_service`) + custom cloned roles |
| `POST /api/v1/access/roles/{id}/clone` | `access.role.manage` | Clone-to-customize only (mutating `is_system=true` returns `403 system_role_immutable`) |
| `PUT /api/v1/access/roles/{id}/permissions` | `access.role.manage` | Sets `acc_role_permissions` (`data_scope`, `stage_scope_json`, `condition_json`, `field_policy_json`). Enforces 4 AWS-IAM-style anti-escalation bounds: granted perms `<= actor ∩ tariff`, `scope_rank <= actor`, `fls_rank <= actor`, cannot edit own current active role (`403 role_self_escalation_forbidden`). Bumps `role_revision++` & `access.acc_epoch_fence` |
| `DELETE /api/v1/access/roles/{id}` | `access.role.manage` | Soft-archives custom role; trigger sets `acc_active_role_sessions.invalidated_at = now()` → active users receive `403 role_inactive` (no silent fallback) |
| `GET / POST / DELETE /api/v1/access/assignments` | `access.assignment.manage` | Manages `acc_user_role_assignments` (optional `department_id` root pin); forbids touching roles with `target.hierarchy_rank < actor.hierarchy_rank` |
| `GET /api/v1/access/effective-permissions` | Self-service (active session) | Returns compiled effective permission set, `ResolvedFieldPolicy` (`Hidden < Masked < ReadOnly < ReadWrite`), and `ui_capabilities_hash` for current `(company_id, active_role_id)` |
| `GET /api/v1/access/audit` | `audit.log.view` | Keyset-paginated read of `access.azg_audit_log` (role edits, switches, revocations, denials) |

### 1.4 Global FLS-Safe Search & Chunked Async Import / Export (`/api/v1/search`, `/api/v1/imports/*`, `/api/v1/exports/*` — `apps/crm-core`)

| Method & Path | AzGuard Capability & Limiter | Key Contract, FLS & OWASP CWE-1236 Invariants |
|---|---|---|
| `GET /api/v1/search` | Authenticated actor (`api-read`) | Global FLS-safe full-text search `?q=<query>&types=deal,contact,company,task,post,file&cursor=&limit=<=50`. Phase 1 queries PG 19 `pg_trgm`/`tsvector` under active company RLS (cross-cell hits fetched at `txLevel === 0` within `<= 400ms` Wire budget); Phase 2 applies `AzGuard::checkBatch` + `FieldPolicyEnforcer::projectRead()`. Never indexes/searches `hidden`/`masked` fields (`400 invalid_query_field` anti-oracle) and applies 152-FZ PII masking prior to `ts_headline` snippet generation |
| `POST /api/v1/imports` | `<module>.import` + `Idempotency-Key` (`api-write`) | Creates chunked async CSV/XLSX import job referencing a ClamAV-clean `office-files` blob (`503 malware_scan_unavailable`). Validates column mapping against `FieldPolicyEnforcer` (`ReadWrite` only; `403 field_write_forbidden`), enforces Tariffler Class C entity caps, and dispatches bounded chunk jobs via `QueueContextBoundary` (`<= 16 KiB` scalar envelope, zero Eloquent serialization) |
| `GET /api/v1/imports/{id}`, `GET /api/v1/imports/{id}/errors`, `POST /api/v1/imports/{id}/cancel` | `<module>.import` (`api-read` / `api-write`) | Returns chunk progress `{status, processed_rows, imported_rows, failed_rows}`, keyset-paginated RFC 9457 row errors (neutralized against **OWASP WSTG 2026 CWE-1236** spreadsheet formula injection), or cancels remaining queued chunks idempotently |
| `POST /api/v1/exports` | `<module>.export` + `Idempotency-Key` (`api-write`) | Enqueues chunked async CSV/XLSX export (`?filter`/`?sort` FLS-validated; keyset-streamed strictly outside long DB TX). Projects strictly permitted columns (`hidden` excluded, `masked` exported masked) and applies mandatory **OWASP WSTG 2026 CWE-1236** neutralization on any cell starting with `=`, `+`, `-`, `@`, `\t`, or `\r` |
| `GET /api/v1/exports/{id}`, `GET /api/v1/exports/{id}/download` | `<module>.export` (`api-read`) | Tracks export status and returns a short-lived `office-files` `stream_grant` (`X-Accel-Redirect`) once complete; writes immutable WORM audit record (`audit.export.completed`) |

---

## 2. Internal Wire RPCs (`apps/crm-core` Access & Org Authority)

All endpoints enforce `FlexCrm-Context` HMAC-SHA256, `FlexCrm-Deadline-Remaining-Ms`, W3C `traceparent`, and **fail-closed** (`503 acl_authority_unavailable`) on timeout/error. Callers MUST invoke strictly at `DB::transactionLevel() === 0`.

| Wire Endpoint (`POST`) | Operation ID | SLA Budget | Request Schema | Response Schema |
|---|---|---|---|---|
| `POST /internal/v1/access/evaluate` | `crm-core.access.evaluate` | **`<= 150ms` p99** | `{capability: string, resource_type: string, resource_id: uuid, expected_access_epoch?: int, action_context?: object}` *(principal/company/active_role from signed `FlexCrm-Context`)* | `{allowed: bool, deny_reason: string\|null, effective_scope: string, fls_policy_hash: string, access_epoch: int, role_revision: int, policy_epoch: int}` *(deny_reason strictly `snake_case`, 0 dots)* |
| `POST /internal/v1/access/check_batch` | `crm-core.access.check_batch` | **`<= 150ms` p99** | `{checks: [{ref_id: string, capability: string, resource_type: string, resource_id: uuid}]} (1..200 items)` | `{results: { [ref_id]: {allowed: bool, deny_reason: string\|null} }, access_epoch: int, evaluated_at: string}` *(used by `comms-social` Activity Stream / FTS Phase 2, `office-files` entity drives, and `ai-gateway` RAG Stage 2)* |
| `POST /internal/v1/access/fetch-entity-snapshot` | `crm-core.access.fetch_entity_snapshot` | `<= 250ms` p99 | `{entity_type: "crm_deal"\|"vertical_object", entity_id: uuid}` | `{entity_acl_epoch: int, entries: [{subject_type, subject_id, role_key}]}` *(syncs `files.crm_entity_acl_entries` in `apps/office-files`)* |
| `POST /internal/v1/org/get-company-tree` | `crm-core.org.get_company_tree` | `<= 100ms` p99 | `{root_company_id?: uuid}` | `{org_epoch: int, companies: [{id, parent_id, path_ltree, kind, is_read_only}]}` |
| `POST /internal/v1/org/get-user-context` | `crm-core.org.get_user_org_context` | `<= 100ms` p99 | `{user_id: uuid}` | `{org_epoch: int, status, company_ids: uuid[], department_memberships: [{department_id, member_role, is_primary, path_ltree}]}` |

---

## 3. Domain Events (`org.*`, `access.*`, `entitlements.*`)

| Event Name | Producer Cell | Ordering Key | Core Payload & Consumer Reactions |
|---|---|---|---|
| `org.company.{created,updated,archived}` | `crm-core` | `org:company:{company_id}` | `{company_id, parent_id, path_ltree, org_epoch}` → updates caches, provisions base Vaulter company drive |
| `org.department.{created,moved,archived}` | `crm-core` | `org:dept:{company_id}` | `{department_id, parent_id, path_ltree, org_epoch}` → invalidates `PreResolvedOrgScopeResolver`, `office-files` `ref_org_members` |
| `org.department_member.{added,role_changed,removed}` | `crm-core` | `org:user:{user_id}` | `{company_id, department_id, user_id, member_role, is_primary, org_epoch}` → re-syncs CRM `owner_department_id`, `office-files` `ref_org_members`, `comms-social` dept channel auth |
| `org.user.{activated,deactivated}` | `crm-core` | `org:user:{user_id}` | `{user_id, company_id, status}` → `Tasks`/`DynamicProcesses` auto-escalates open approval slots (50/tick) & flags `needs_reassignment=true`; `office-files` bumps `subject:<uid>` pv (`4403`); `comms-social` disconnects Reverb |
| `access.active_role.switched` | `crm-core` | `access:user:{user_id}` | `{company_id, user_id, old_role_id, new_role_id, role_revision, session_epoch, access_epoch}` → `comms-social` clears unread badges & calls Reverb `UsersTerminateController`; `office-files` bumps `v_collaboration_permission_versions` + Redis `vaulter:collab:control` (`4403`); `ai-gateway` writes `source_fences`, cancels pending HITL & returns `409 context_role_switched` |
| `access.role.{created,updated,archived}` | `crm-core` | `access:role:{role_id}` | `{company_id, role_id, role_revision, access_epoch}` → busts `PermissionSetCache` via `CacheKeySaltProvider` |
| `access.assignment.{granted,revoked}` | `crm-core` | `access:user:{user_id}` | `{company_id, user_id, role_id, assignment_id, access_epoch}` → revokes active session if matching active role, drops WS/Collab/MCP |
| `access.acl.changed` | `crm-core` | `access:entity:{resource_id}` | `{company_id, resource_type, resource_id, entity_acl_epoch}` → triggers `office-files` & `comms-social` `acl_version++` + `KnowKit` RAG invalidation |
| `entitlements.policy_epoch.bumped` | `control-plane` | `account:{account_id}` | `{account_id, policy_epoch, policy_digest, changed_features[], changed_slots[]}` → pushes flat signed `EntitlementSnapshot` (`expires_at=+300s`, `read_stale_until=+900s`) to Redis (`TTL 300s`) + tenant `org.org_entitlement_cache` (`EXCLUDED.policy_epoch > current` OR same-epoch renewal when `EXCLUDED.policy_digest = current AND EXCLUDED.issued_at > current`); downgrading `vaulter.collab`/`vaulter.sheets` bumps `global` pv |
| `entitlements.slot.{activated,suspended}` | `control-plane` | `account:{account_id}` | `{account_id, slot, state, policy_epoch}` → triggers `VerticalHost` freeze/enable & MCP toolset visibility refresh |
| `entitlements.overquota.entered` | `control-plane` | `account:{account_id}` | `{account_id, metric_key, quota_class, account_billing_state: "grace_over_quota", grace_until}` → enters 14-day grace (never auto-deletes data!) |

---

## 4. Boundary-Free MCP Tool Catalog (`org.*`, `access.*`, `entitlements.*` — Unified Risk Taxonomy `L3-21`)

All descriptors conform strictly to [mcp-tool-descriptor.schema.json](../../examples/contracts/mcp-tool-descriptor.schema.json):
- **Unified 5-Value Risk Taxonomy (`L3-21`):** Shared identically across `mcp-tool-descriptor.schema.json`, FIDES IFC, discovery, and `ConfirmationGate` commit: **`read | compute_metered | mutate_reversible | mutate_irreversible | external_egress`**.
- **Confirmed-Mutation Contract (`#24–#27`):** Every confirmed mutation (`mutate_reversible` with HITL, `mutate_irreversible`, `external_egress`) MUST declare a non-null domain `required_capability` (0 `ai.*` wildcards), `idempotency_required: true` (`at1:` + JCS), and `confirmation_ttl_seconds <= 300` (`30..300s` ceiling; `null` for `read`).
- **Closed Typed Schemas (`L3-23`):** All nested object nodes declare explicit `type` and `additionalProperties: false`, zero boundary parameters (`tenantId`/`accountId`/`companyId`/`actorId`/`activeRoleId`/`scope`/`grants`/`hostScopeHash` case-insensitive after `$defs` resolution), zero `float` values, derived `wire_name`, and mandatory derived `contract_hash`.

| Canonical Name | Wire Name | Risk Class | HITL Confirm (`<= 300s`) | Required Capability (`active_role_id`) & Guard |
|---|---|---|---|---|
| `org.list_companies` | `org_list_companies` | `read` | No (`ttl: null`) | `org.company.view`; scoped to `flexcrm.visible_company_ids` |
| `org.get_company_tree` | `org_get_company_tree` | `read` | No (`ttl: null`) | `org.company.view`; returns `ltree` subtree |
| `org.list_departments` | `org_list_departments` | `read` | No (`ttl: null`) | `org.department.view`; active company RLS |
| `org.list_employees` | `org_list_employees` | `read` | No (`ttl: null`) | `org.member.view`; FLS strips `salary` + 152-FZ PII mask |
| `org.get_employee_context` | `org_get_employee_context` | `read` | No (`ttl: null`) | `org.member.view`; returns dept memberships & titles (0 PII leak) |
| `org.create_department` | `org_create_department` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `org.department.create` + Class C `org.departments.max` |
| `org.assign_department_member` | `org_assign_department_member` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `org.department.edit`; validates single `is_primary` |
| `org.create_company` | `org_create_company` | `mutate_irreversible` | **HITL (`<= 300s`, `at1:`)** | `org.company.create` + `org.holding_mode === true` + CP `org.companies.max` |
| `org.invite_member` | `org_invite_member` | `external_egress` | **HITL (`<= 300s`, `at1:`)** | `org.member.invite` + S05 durable intent + CP `org.seats.max` (Н2/Н4 strict, FIDES P-T/P-F) |
| `org.deactivate_member` | `org_deactivate_member` | `mutate_irreversible` | **HITL (`<= 300s`, `at1:`)** | `wsp.member.remove`; rank check + last-owner trigger guard |
| `access.list_roles` | `access_list_roles` | `read` | No (`ttl: null`) | `access.role.view`; system + custom roles in active company |
| `access.get_effective_permissions` | `access_get_effective_permissions` | `read` | No (`ttl: null`) | Self-service; returns Dual-Narrowed effective perms for active role |
| `access.get_role_matrix` | `access_get_role_matrix` | `read` | No (`ttl: null`) | `access.role.view`; returns `stage_scope_json` + `field_policy_json` |
| `access.clone_role` | `access_clone_role` | `mutate_reversible` | **HITL (`<= 300s`, `at1:`)** | `access.role.manage`; clone-to-customize with anti-escalation bounds |
| `access.assign_user_role` | `access_assign_user_role` | `mutate_irreversible` | **HITL (`<= 300s`, `at1:`)** | `access.assignment.manage`; forbids rank escalation or self-role edit |
| `entitlements.get_account_plan` | `entitlements_get_account_plan` | `read` | No (`ttl: null`) | Self-service (reads local flat Ed25519 `EntitlementSnapshot`, 0 CP RTT) |
| `entitlements.check_quota_usage` | `entitlements_check_quota_usage` | `read` | No (`ttl: null`) | `org.settings.view` / `billing.portal.view`; returns decimal string (or `null` unlimited) `limit_minor` & `used_minor` |

- **Explicit Exclusions:** `switch-role` is NEVER exposed as an autonomous MCP tool (must be initiated explicitly by human REST call); `trf_overrides` mutations are physically excluded from tenant MCP.
