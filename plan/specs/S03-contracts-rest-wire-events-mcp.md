# S03 — Global Contract Specification Hub (REST v1, Internal Wire, AsyncAPI Events, Laravel Reverb & MCP)

> **Scope & Authority:** Single canonical contract boundary across all 5 FlexCRM macro-cells (`apps/control-plane`, `apps/crm-core`, `apps/office-files`, `apps/comms-social`, `apps/ai-gateway`). Backend & API-first; zero frontend contract leakage.
> **Stack Baseline:** PHP `^8.6` (cells) / `>=8.4 <8.7` (shared Axioma packages), Laravel `^13.44` (upgraded from `13.8`; `dont-discover: ["*"]`, `withEvents(discover: false)`), PostgreSQL 19 (`ext.{vector,ltree,btree_gist,pg_trgm}`, native `uuidv7()`), Redis 7 (`AOF everysec`, `noeviction`), Laravel Reverb (`:8081`), Packman `0.1.2` (`auto_load_migrations = false`), Node `>= 26.13.1` + `libatomic1`, Zero-AGPL S3 (SeaweedFS / Ceph RGW / RU S3), ClamAV `>= 1.5.5`.
> **Cross-References:** [S01 DDL & RLS](S01-database-ddl-and-rls-matrix.md) · [S02 E2E Flows](S02-e2e-flows-and-provisioning-scenarios.md) · [S04 Access, Tariffs & ACL](S04-access-tariffs-roles-and-dms-acl.md) · [S05 Safety & Upstream PRs](S05-safety-invariants-quotas-and-upstream-prs.md) · [DECISIONS.md](../DECISIONS.md) · [Sanctum Config](../examples/config/sanctum.php) · [Wire Config](../examples/config/flexcrm_wire.php) · [Reverb Config](../examples/config/reverb.php).

---

## 1. Contract Slice Map (Modular Ownership)

| Slice | Owning Macro-Cells | Contract Surface Covered |
|---|---|---|
| [01-control-plane-and-tenancy.md](contracts/01-control-plane-and-tenancy.md) | `apps/control-plane` | `ProvisionAccountCommand` & `ProvisionedAccountReceipt`, `GlobalIdentity` Sanctum/Fortify headless auth (`/sanctum/csrf-cookie`, `/api/v1/auth/{login,logout,two-factor-challenge,forgot-password,reset-password,tokens}`, 0 `/register`) & switch-account/revoke REST/Wire, `cp.entitlements.*` / `cp.quotas.*` Wire ops, `tenancy.*` & `identity.*` events |
| [02-org-access-and-tariffs.md](contracts/02-org-access-and-tariffs.md) | `apps/crm-core` (`OrgStructure`, `AccessControl`) + `control-plane` Auth | `/api/v1/org/*`, `/api/v1/access/*`, `/api/v1/auth/{me,accounts,switch-account,switch-role}`, `/api/v1/search`, `/api/v1/{imports,exports}/*`, Wire `/internal/v1/access/{evaluate,check_batch}` (`<=150ms`), `org.*`/`access.*`/`entitlements.*` events, `org.*`/`access.*`/`entitlements.*` MCP tools |
| [03-crm-tasks-processes.md](contracts/03-crm-tasks-processes.md) | `apps/crm-core` (`Crm`, `Tasks`, `DynamicProcesses`) | `/api/v1/{crm,tasks,processes,smart-processes,views}/*`, Wire ops & intra-cell PHP `Contracts/`, `crm.*`/`tsk.*`/`proc.*`/`sp.*`/`core.*` events, `crm.*`/`tasks.*`/`proc.*`/`sp.*` MCP tools |
| [04-office-files-and-templates.md](contracts/04-office-files-and-templates.md) | `apps/office-files` (`Vaulter*`, `DocumentTemplates`) | `/api/v1/{files,drives,docs,sheets,templates,legal-holds}/*`, Wire ops, Node 26 sidecars (`:1234`, `:3100`, `:3101`), `files.*`/`vaulter.*` events, `vaulter.*`/`office.*` MCP tools, stream grants & `X-Accel-Redirect` |
| [05-comms-social-reverb-audit.md](contracts/05-comms-social-reverb-audit.md) | `apps/comms-social` (`Chatom`, `SocKit`, `Audit`, `Notifications`, `Webhooks`, `Reverb`) | `/api/v1/{comms,discussions,feed,groups,polls,notifications,audit,erasure,realtime,webhooks}/*`, inbound `/webhooks/omni/*`, Wire ops, canonical Laravel Reverb channel taxonomy, `comms.*`/`soc.*`/`ntf.*`/`audit.*`/`webhook.*` events, `comms.*`/`soc.*`/`ntf.*`/`audit.*` MCP tools |
| [06-ai-mcp-commerce-verticals-ops.md](contracts/06-ai-mcp-commerce-verticals-ops.md) | `apps/ai-gateway`, `apps/control-plane` (`SaasBilling`), `apps/crm-core` (`TenantCommerce`, `Calendar`, `Attendance`, `VerticalHost`, `Construction`) | MCP **`2026-07-28`** (primary stateless) + **`2025-11-25`** (12-month deprecation shim) JSON-RPC + `server/discover` + `Mcp-Method`/`Mcp-Name` check + MRTR + `cacheScope` + 8 pinned tools + `ConfirmationGate`, `ControLLM` Wire v2, `KnowKit` RAG/erasure Wire, `TenantCommerce`/`SaasBilling`/`AiFina` 5-cat/10-kind exports, `Calendar`/`Attendance` (12 `cal.*`, 13 `att.*` MCP), `VerticalHost`/`Construction` (17 `construction.*` MCP) & `Proxyma` egress |

---

## 2. Zero-Collision Global Namespace Registry

Every REST prefix, Internal Wire prefix, AsyncAPI event prefix, Reverb channel pattern, and 2-segment MCP module prefix is partitioned strictly by owning macro-cell. CI gate `W6`/`static-arch` fails builds on any prefix overlap or unregistered route/event/tool.

| Owning Macro-Cell | REST `/api/v1/*` & Ingress Prefixes | Internal Wire `/internal/v1/*` | AsyncAPI Event Prefixes | Laravel Reverb Channels (`:8081`) | Canonical MCP Modules (`<mod>.<verb>_<noun>`) |
|---|---|---|---|---|---|
| **`apps/control-plane`** | `/sanctum/csrf-cookie`, `/api/v1/auth/{login,logout,logout-all,refresh,two-factor-challenge,forgot-password,reset-password,tokens,me,accounts,switch-account}`, `/api/v1/identity/*`, `/api/v1/store/*`, `/api/v1/billing/*`, `/api/v1/aifina/*` *(0 `/register` endpoints per `D40`!)* | `/internal/v1/provisioning/*`, `/internal/v1/identity/*`, `/internal/v1/entitlements/*`, `/internal/v1/quotas/*`, `/internal/v1/billing/*`, `/internal/v1/ai-metering/*` | `tenancy.*`, `identity.*`, `entitlements.*`, `metering.*`, `billing.*` | *(none directly; pushes epoch/revocation to `comms-social`)* | `entitlements.*` (2 read), `billing.*` (2 read) *(0 CP write tools exposed)* |
| **`apps/crm-core`** | `/api/v1/auth/switch-role`, `/api/v1/org/*`, `/api/v1/access/*`, `/api/v1/search`, `/api/v1/imports/*`, `/api/v1/exports/*`, `/api/v1/crm/*`, `/api/v1/tasks/*`, `/api/v1/processes/*`, `/api/v1/smart-processes/*`, `/api/v1/views/*`, `/api/v1/commerce/*`, `/api/v1/calendars*`, `/api/v1/calendar/*`, `/api/v1/public/booking/*`, `/caldav/*`, `/.well-known/caldav`, `/api/v1/attendance/*`, `/api/v1/verticals*`, `/api/v1/apps/construction/*` | `/internal/v1/org/*`, `/internal/v1/access/*`, `/internal/v1/crm/*`, `/internal/v1/tasks/*`, `/internal/v1/processes/*`, `/internal/v1/entities/exists-batch` | `org.*`, `access.*`, `crm.*`, `tsk.*`, `proc.*`, `sp.*`, `core.*`, `commerce.*`, `cal.*`, `att.*`, `vert.*`, `cns.*` | *(emits outbox; fan-out via `comms-social` to `private-acc.{account_hex}.{company,dept,group,user}.*`)* | `org.*` (10), `access.*` (5), `crm.*` (15), `tasks.*` (9), `proc.*` (4), `sp.*` (3), `commerce.*` (8), `cal.*` (12), `att.*` (13), `construction.*` (17) |
| **`apps/office-files`** | `/api/v1/drives/*`, `/api/v1/files/*`, `/api/v1/docs/*`, `/api/v1/sheets/*`, `/api/v1/templates/*`, `/api/v1/legal-holds/*` (+ Nginx internal `/_internal_files/*`) | `/internal/v1/office-files/*` | `vaulter.*`, `files.*` | *(dedicated Node WS sidecars `:1234` & `:3101`; NOT on Reverb)* | `vaulter.*` (7), `office.*` (7) |
| **`apps/comms-social`** | `/api/v1/comms/*`, `/api/v1/discussions/*`, `/api/v1/feed/*`, `/api/v1/groups/*`, `/api/v1/polls/*`, `/api/v1/notifications/*`, `/api/v1/audit/*`, `/api/v1/erasure/*`, `/broadcasting/user-auth`, `/broadcasting/auth` (`/api/v1/realtime/auth` alias), `/api/v1/webhooks/*`, `/webhooks/omni/*` | `/internal/v1/comms/*` | `comms.*`, `soc.*`, `ntf.*`, `audit.*`, `webhook.*` | `private-acc.{account_hex}.{user,company,dept,group,webchat}.*`, `presence-acc.{account_hex}.company.*`, `private-chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`, `presence-chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}` | `comms.*` (11), `soc.*` (13), `ntf.*` (3), `audit.*` (3) |
| **`apps/ai-gateway`** | `/mcp/v1`, `/mcp/v1/readonly`, `/mcp/v1/toolset/{modules}`, `/api/v1/ai/*` | `/internal/v1/knowkit/*`, `/internal/v1/construction-ai/*`, `/internal/v1/proxyma/*` | `ai.*` | `private-acc.{account_hex}.ai.session.{session_id}` *(Reverb MVP; Centrifugo `>= 6.9` trigger-gated seam only at `>200` non-WS SSE clients)* | `flex.*` (3 meta), `kb.*` (3 RAG) *(also hosts `StatelessMcpServer` proxy for all 150 tools)* |

### Cross-Report Naming Reconciliations (Frozen)

| Conflict Found in Research | Frozen Canonical Standard | Deprecated / Banned Alias |
|---|---|---|
| Wire URL `/internal/wire/v1/*` (R01/R14) vs `/internal/v1/*` (R02/R03/R07) | **`/internal/v1/*`** everywhere | `/internal/wire/v1/*` |
| Workflow events `wfl.*` (R06) vs `proc.*` (R05); SP `cst.<slug>.*` vs `sp.<slug>.*` | Events: **`proc.*`** & **`sp.<slug>.*`**; MCP: **`tasks.*`**, **`proc.*`**, **`sp.*`** | `wfl.*`, `cst.<slug>.*`, `tsk.*` in MCP |
| Role/tariff events `auth.role.switched`, `acc.role.revoked`, `tariff.features.changed` | **`access.active_role.switched`**, **`access.assignment.revoked`**, **`entitlements.policy_epoch.bumped`** | `auth.role.*`, `acc.role.*`, `tariff.*` |
| Social/Notification MCP `soc.acknowledge_post` vs `soc.acknowledge_announcement`; `ntf.list_unread` vs `ntf.list_notifications` | **`soc.acknowledge_announcement`**, **`ntf.list_notifications`** | `soc.acknowledge_post`, `ntf.list_unread` |
| Construction MCP 3-segment `construction.objects.list` (R11) vs 2-segment (D06) | Strictly 2-segment **`construction.<verb>_<noun>`** (all 17 tools preserved) | Any 3-segment MCP name |
| Reverb channels missing `{account_hex}` in R08 | Mandatory **`{account_hex}`** in every Reverb channel (`private-acc.{account_hex}.*`, `chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`) | `private-user.{uid}`, `private-chatom.{space}.*` |
| Commerce feature flags `tcom.*.enabled` vs `commerce.*.enabled` | **`commerce.*`** (`slot = 'app:tenant_commerce'`) | `tcom.*.enabled` |
| MCP protocol version drift across draft specs | **`2026-07-28`** (primary stateless AAIF) + **`2025-11-25`** (12-month deprecation shim) | Any interim draft date |

---

## 3. Frontend-Ready Production REST API Standard

FlexCRM is backend & API-first (zero frontend code or Blade views inside cells), yet exposes a complete, SPA-ready, hardened Laravel `^13.44` REST v1 contract for first-party web/mobile clients, server-to-server integrations, and external MCP hosts.

### 3.1 Authentication (`Laravel Sanctum`, Headless `Laravel Fortify` & Reverb Signed Socket Auth)

Canonical configuration & companion notes (`cors.php`, `fortify.php`, `session.php`, `RateLimiter`): [examples/config/sanctum.php](../examples/config/sanctum.php) and [examples/config/reverb.php](../examples/config/reverb.php).

- **Stateful First-Party SPA Cookie Sessions (`Laravel Sanctum`, `L1-21`):**
  - First-party browsers authenticate via `EnsureFrontendRequestsAreStateful`: bootstrap CSRF via `GET /sanctum/csrf-cookie` (`XSRF-TOKEN`), submit credentials to `POST /api/v1/auth/login`, and receive an `HttpOnly; Secure; SameSite=Lax` session cookie backed by the explicitly configured named cache store **`config/session.php` `'driver' => 'redis'`, `'store' => 'flexcrm_session'`** (referencing an explicit `flexcrm_session` store in `config/cache.php` bound to Redis connection `'flexcrm_session'` on **DB 2** with explicit prefix **`sess:`**, `tenant.facilities.session = false`). Config-cached SPA login tests verify keys land strictly in Redis DB 2 under `sess:` and survive account switches and tenant cache flushes.
  - **PHP 8.6 Cross-Site Callback Cookie Rule:** Only dedicated cross-site `POST` callback endpoints (PSP 3DS/payment returns, SAML ACS) issue explicit `SameSite=None; Secure` cookies — the primary SPA session cookie NEVER downgrades from `SameSite=Lax`.
  - **Zero Browser PAT Storage:** Personal Access Tokens / Bearer secrets MUST NEVER be stored in browser `localStorage` or `sessionStorage`.
- **Scoped Sanctum Personal Access Tokens / API Keys (`L1-20`):**
  - Managed via `/api/v1/auth/tokens` with secret-scanner prefix `flx_pat_*`. `config/sanctum.php` sets the global policy ceiling **`expiration => 129600` (90 days)** (unbounded `null` forbidden in production), while token issuance applies a **24-hour (`1440m`) default `expires_at`** whenever the caller omits an explicit TTL (allowing callers to request up to 90d without premature 24h guard cut-off).
  - Every API key binds immutable `principal_type = 'api_key'` + `(account_id, company_id, active_role_id)` and explicit `abilities[]` intersected with `Tariffler ∩ AzGuard` at Tx0. Role switching is permanently forbidden (`403 role_switch_forbidden_for_api_key`).
- **Headless `Laravel Fortify` (`views => false`, `ResetPassword::createUrlUsing()`, ZERO `/register` — `L1-22`):**
  - Powers `/api/v1/auth/{login,logout,two-factor-challenge,forgot-password,reset-password}` with TOTP 2FA and password reset.
  - Because `views => false` disables Blade routes, `ControlPlaneAuthServiceProvider::boot()` explicitly registers **`ResetPassword::createUrlUsing()`** generating links against the trusted configured SPA reset landing URL (`config('app.frontend_url') . '/reset-password?token=' . urlencode($token) . '&email=' . urlencode($user->getEmailForPasswordReset())`), while `POST /api/v1/auth/reset-password` acts strictly as the headless API token consumer.
  - `POST /api/v1/auth/forgot-password` enforces **anti-enumeration `200 OK`** (constant body & timing regardless of whether the email exists in `cp_identities`).
  - `Features::registration()` is permanently disabled — **ZERO `/register` endpoints** exist anywhere in FlexCRM (`D40` / `Н4`; accounts provision strictly via signed `flex1.ru` / `provision-sim`).
- **Laravel Reverb Socket User-Auth & Protected Channel Binding (`L1-23`):**
  - `apps/comms-social` registers BOTH **`POST /broadcasting/user-auth`** (Laravel's signed `pusher:signin` user-authentication exchange deriving socket user key **`{account_hex}:{actor_id}:{session_id}`** strictly server-side) AND **`POST /broadcasting/auth`** (with `/api/v1/realtime/auth` alias for private/presence channel authorization).
  - Protected `private-*` and `presence-*` channel subscriptions **fail closed (`403`)** unless the WebSocket connection has already completed signed `pusher:signin` via `/broadcasting/user-auth` and matches the authenticated socket identity — binding `UsersTerminateController::terminate_connections` forced disconnect guarantees even against modified clients.

### 3.2 Standard Production API Conventions

| Concern | Production REST v1 Standard | Error / Enforcement Contract |
|---|---|---|
| **Cursor / Keyset Pagination** | Opaque base64url keyset cursor `?cursor=<token>&limit=<1..100>` (`meta: {next_cursor, has_more, limit}`); unbounded `OFFSET` banned on transactional/audit collections | `422 validation_failed` on invalid cursor or `limit > 100` |
| **FLS-Safe Filtering & Sorting** | Allowlisted `?filter[field]=...&sort=-created_at,id` validated per `FormRequest` + `FieldPolicyEnforcer`; `hidden`/`masked`/nonexistent fields rejected identically (anti-oracle) | `400 invalid_query_field` |
| **Mutation, Callback & Upload Idempotency (`L1-24`)** | **(1) JSON REST/Wire mutations:** mandatory `Idempotency-Key` (`1..128` ASCII UUIDv7 / `at1:`) + RFC 8785 JCS `input_hash` (`varchar(96)` `jcs-sha256-v1:<64hex>`). **(2) Third-party inbound callbacks (`/webhooks/omni/*`, `/api/v1/billing/webhooks/{psp}`):** deduplicated by **verified provider delivery identity** (`UNIQUE(provider, provider_delivery_id)` extracted from signature-covered payload/headers; zero client `Idempotency-Key` required). **(3) Binary CSV/XLSX & TUS uploads (`/api/v1/files/uploads/*`, `/api/v1/imports`):** `Idempotency-Key` paired with composite JCS digest over `{canonical_metadata, streamed_content_sha256, byte_length}` (never JCS over raw binary!). | Match → `X-FlexCrm-Idempotency-Replayed: true`; drift → `409 idempotency_payload_mismatch`; lock busy → `409 command_in_progress` |
| **Optimistic Concurrency (OCC)** | `GET` emits `ETag: "v<version>"`; state-mutating `PATCH`/`PUT` accepts `If-Match` header or body `version` checked atomically in Tx1 | `409 occ_version_drift` (or `412 precondition_failed` on `If-Match` mismatch) |
| **CORS (`config/cors.php`)** | Explicit `CORS_ALLOWED_ORIGINS` allowlist + `supports_credentials = true` (NEVER `*`); explicit `allowed_headers` (`X-XSRF-TOKEN`, `Idempotency-Key`, `If-Match`, `X-Company-Id`, `X-Active-Role-Id`, `traceparent`, `Mcp-*`) & `exposed_headers` (`ETag`, `Retry-After`, `X-FlexCrm-Idempotency-Replayed`, `X-RateLimit-*`, `traceparent`) | Preflight rejected by middleware |
| **Named Laravel `RateLimiter` Buckets** | 5 Redis-backed buckets: `auth-login` (`5/min` email\|IP + `20/min` IP), `api-read` (`300/min`), `api-write` (`120/min`), `webhook-in` (`600/min` provider\|binding), `mcp-call` (`60/min` actor\|role) | RFC 9457 `429 rate_limit_exceeded` + `Retry-After` + `X-RateLimit-{Limit,Remaining,Reset}` |
| **Chunked Async CSV/XLSX Import & Export** | `/api/v1/imports/*` & `/api/v1/exports/*` (see [Slice 02](contracts/02-org-access-and-tariffs.md)): streamed via `QueueContextBoundary` (`<= 16 KiB` scalar envelopes), ClamAV scan on upload, FLS-projected columns, and **OWASP WSTG 2026 CWE-1236** neutralization of formula-injection prefixes (`=`, `+`, `-`, `@`, `\t`, `\r`) | `413 payload_too_large`, `422 validation_failed`, `503 malware_scan_unavailable` |
| **Global FLS-Safe Full-Text Search** | `GET /api/v1/search?q=...&types=...&cursor=&limit=<=50` (see [Slice 02](contracts/02-org-access-and-tariffs.md)): Phase 1 PG 19 `pg_trgm`/`tsvector` under RLS + Phase 2 online `AzGuard::checkBatch` & `FieldPolicyEnforcer` (0 `hidden`/`masked` leakage; 152-FZ PII mask before snippet highlights) | `400 invalid_query_field`, `503 acl_authority_unavailable` |
| **Structured Redacted Telemetry & Probes** | `GET /up` (process liveness, 0 external deps), `GET /ready` (PG 19 + Redis 7 + cell readiness, 0 topology/secret leak), mandatory W3C `traceparent` echo/propagation, and JSON logs with automated 152-FZ PII/token/cookie redaction | `503` on failed readiness probe |

### 3.3 Inbound & Governed Outbound Webhook Standard (`L1-24`, `L3-14`)

- **Signed Inbound Webhooks (`webhook-in` RateLimiter, Queue-First `< 200ms` Admission ACK):**
  - Covers `flex1.ru` provisioning (`POST /internal/v1/provisioning/accounts`, mTLS + HMAC-SHA256 + RFC 8785 JCS returning **`202 Accepted`** on durable admission in `< 200ms` and **`200 OK`** on completed replay; activation exposed via `GET /internal/v1/provisioning/sagas/{id}` and `tenancy.account.activated`), omnichannel connectors (`POST /webhooks/omni/{provider}/{binding_key}`), PSP / 54-FZ billing callbacks (`POST /api/v1/billing/webhooks/{psp}`), and internal Vaulter/office-files sidecar hooks.
  - Every third-party inbound callback verifies cryptographic signature (`hash_equals`) + timestamp anti-replay window (`<= 300s`), deduplicates by verified provider delivery identity into an inbox/outbox envelope, and returns `200 OK` (or `202 Accepted` for async provisioning) in `< 200ms` without executing heavy synchronous domain writes.
- **Governed Customer Outbound Webhooks (`/api/v1/webhooks/*`, owned by `apps/comms-social` — [Slice 05](contracts/05-comms-social-reverb-audit.md)):**
  - Tenant-configured event subscriptions (`/api/v1/webhooks/subscriptions`, `/deliveries`, `/deliveries/{id}/replay`) backed by `comms.webhook_{subscriptions,deliveries,dlq}` (`ENABLE+FORCE RLS`), gated by `comms.webhooks.enabled` (Pro+) and `integrations.webhook.manage`.
  - Delivered **strictly outside any DB transaction** (`DB::transactionLevel() === 0`) via `packages/outbox` (`FencedConsumer`) routed through **`Proxyma`** (`POST /internal/v1/proxyma/deliver-webhook`: `DestinationPolicy` SSRF/private/loopback/metadata IP denial, `CURLOPT_CONNECT_TO`/`CURLOPT_RESOLVE` DNS-rebinding IP pinning, `FOLLOWLOCATION=false`, TLS verification, GCRA + 4-scope Circuit Breaker).
  - **Byte-for-Byte Outbound HMAC-SHA256 Signing Contract (`L1-24`):**
    - Headers sent: `X-FlexCrm-Webhook-Timestamp` (ASCII decimal Unix seconds), `X-FlexCrm-Delivery-Id` (UUIDv7), `X-FlexCrm-Event-Type`, `X-FlexCrm-Event-Id`, `X-FlexCrm-Signature: t=<timestamp>,v1=<hex_hmac_sha256>[,v1=<prev_hex_hmac_sha256>]` (dual-secret 24h overlap), and W3C `traceparent`.
    - Exact UTF-8 signing input bytes (ASCII `.` = `0x2E`, zero added newlines/spaces):
      **`"{timestamp}.{delivery_id}.{raw_body}"`**
      where `{raw_body}` is the exact untransformed UTF-8 JSON body bytes transmitted on the wire.
    - **Canonical Verification Test Vector:**
      - `secret`: `whsec_test_flexcrm_2026_v1_0123456789abcdef`
      - `X-FlexCrm-Webhook-Timestamp`: `1795975200`
      - `X-FlexCrm-Delivery-Id`: `0194f3a3-0000-7000-8000-000000000401`
      - `raw_body`: `{"event_id":"0194f3a2-0000-7000-8000-000000000301","event_type":"crm.deal.won","data":{"deal_id":"0194f3a1-2000-7000-8000-000000000202","amount_minor":"1500000","currency":"RUB"}}`
      - `signing_input`: `1795975200.0194f3a3-0000-7000-8000-000000000401.{"event_id":"0194f3a2-0000-7000-8000-000000000301","event_type":"crm.deal.won","data":{"deal_id":"0194f3a1-2000-7000-8000-000000000202","amount_minor":"1500000","currency":"RUB"}}`
      - `X-FlexCrm-Signature`: `t=1795975200,v1=fd08652397120cad61ca5fd9b03ccadb5e6c03a6e1765efc1adb5eb717264a5f`
  - Exponential equal-jitter backoff (`MAX_ATTEMPTS = 10`), DLQ quarantine, immutable delivery log, and idempotent replay.

---

## 4. Cross-Cell Transport, Security & Wire Envelope Protocol

```mermaid
flowchart LR
    Client["API / MCP Client"] -->|"TLS + Cookie/PAT + Idempotency-Key"| Ingress["Nginx / API Gateway"]
    Ingress -->|"Tx0 AuthZ + Signed EntitlementSnapshot"| CellA["Caller Macro-Cell (PHP 8.6 / Laravel 13.44)"]
    CellA -->|"Wire HTTP POST /internal/v1/* (txLevel === 0 ONLY)"| CellB["Target Macro-Cell"]
    CellA -->|"Tx1 PG 19 INSERT integration.events"| Outbox["packages/outbox Relay"]
    Outbox -->|"AsyncAPI 3.0 EventEnvelopeV1"| Consumers["Downstream Cell FencedConsumers"]
    Consumers -->|"Post-Commit Publish (0 IO in TX)"| Reverb["Laravel Reverb (:8081, Redis 7)"]
```

### 4.1 Internal Wire HTTP Contract (`packages/wire`, `L1-25`, `L3-08`, `L3-18`)

Every synchronous cross-cell call uses `packages/wire` with `#[\NoDiscard]` return types, hard hop ceiling **`k <= 2`**, and mandatory **`refuseInsideTransaction()`** (`DB::transactionLevel() === 0` — zero network I/O inside any open PG transaction). Schema: [wire-envelope.schema.json](../examples/contracts/wire-envelope.schema.json).

| HTTP Header | Required | Exact Wire Format & Verification Rule |
|---|---|---|
| `FlexCrm-Context` | Always | Base64url-encoded **RFC 8785 JCS** JSON containing the **frozen mandatory claim set**: `{account_id, incarnation, company_id, company_mode, actor_id, active_role_id, active_role_slug, role_revision, policy_epoch, access_epoch, org_epoch, issuer_cell, audience_cell, issued_at_unix_ms, nonce, hop_count}` (`company_id`, `active_role_id`, `active_role_slug` required non-null whenever `audience_cell != "control-plane"`, nullable ONLY on account-level Control Plane RPCs; `audience_cell` verified === receiving cell; `incarnation` verified against `public.tenant_binding.incarnation`; `hop_count` `0..2`; `nonce` lowercase 16–32 hex CSPRNG; `issued_at_unix_ms` checked within `<= 30s` clock skew). Missing ANY required claim fails closed `401`/`403`! |
| `FlexCrm-Context-Sig` | Always | Mandatory on every Wire HTTP request (mapped to decoded **`WireRequestEnvelope.signature_hmac_sha256`**): `v1;kid=<key_id>;sig=<hex_hmac_sha256>` verified via `hash_equals()` over canonical string `v1\n{METHOD}\n{PATH}\n{FlexCrm-Context-Raw}\n{Idempotency-Key}\n{jcs-sha256-v1:<body_sha256>}\n{FlexCrm-Deadline-Remaining-Ms}` (`""` for `{Idempotency-Key}` on read RPCs; dual-key overlap rotation). |
| `Idempotency-Key` | All mutations | Client/caller UUIDv7 or `at1:` token (`1..128` ASCII); stored alongside `input_hash` (`varchar(96)` = `jcs-sha256-v1:<64hex>`) in cell `*_wire_commands`. |
| `FlexCrm-Deadline-Remaining-Ms` | Always | Monotonic `hrtime(true)` positive integer remaining budget governed by **ONE unified reserve formula (`RESERVE_MS = 150`, outbound hop deduction `= 50ms`)**: caller admission floor = **`201ms`** (`201 - 50 = 151ms` forwarded > `150ms` reserve; refuses outbound hop if remaining budget `< 201ms` with `504 deadline_exceeded`); receiver fail-fast floor = **`151ms`** (refuses any inbound request with `<= 150ms` with `504 deadline_exceeded`); admitted requests (`>= 151ms`) set `SET LOCAL statement_timeout = (budget_ms - 150)` guaranteeing **`statement_timeout >= 1ms`** (never `0` which disables PG timeouts! Tested on exact boundaries `50`, `100`, `140`, `150`, `151`, `200`, `201ms`). |
| `traceparent` | Always | W3C Trace Context (`00-<32hex>-<16hex>-<2hex>`); propagated end-to-end across HTTP, Wire, Outbox, Reverb, AgentHub & OTel spans. |
| `X-FlexCrm-Content-Digest` | All mutations | `jcs-sha256-v1:<64 lowercase hex>` computed via RFC 8785 JCS (UTF-16-BE key sort, reject duplicate keys, lone surrogates, non-finite numbers, and `float` money values). |

- **Concurrency & Replay Serialization (Plane 1 & Plane 2):** Target cell acquires `pg_try_advisory_xact_lock(hashtextextended(lock_key, 6051))` inside Tx1 (`lock_key` includes `account_id` in `flexcrm_control.integration.cp_wire_commands`; isolated per-DB in Plane 2 `<schema>_wire_commands`).
  - Lock busy → rollback + **`409 command_in_progress`** (`Retry-After: 1`).
  - Existing key + matching `input_hash` (`varchar(96)`) → replay cached receipt (`200`/`202`, `X-FlexCrm-Idempotency-Replayed: true`).
  - Existing key + differing `input_hash` → **`409 idempotency_payload_mismatch`**.
  - Stale `access_epoch`/`role_revision` in Tx1 `access.verify_epoch_fence_v1()` → rollback + **`403 authorization_stale_revoked`** (or 1 retry -> `409 wire_policy_epoch_changed`).

### 4.2 AsyncAPI 3.0 Outbox Event Envelope (`packages/outbox`, `L3-07`)

All asynchronous integration runs through `integration.events` (daily range-partitioned, NO `DEFAULT` partition, pruned via `DETACH PARTITION CONCURRENTLY`) via `SECURITY DEFINER` `integration.publish_event_v1()` and `FencedConsumer` (`MAX_ATTEMPTS = 12`, equal jitter backoff, DLQ quarantine). Schema: [outbox-event.schema.json](../examples/contracts/outbox-event.schema.json).

- **Required Envelope Metadata & Transport Headers (`L3-07`):**
  - Every serialized Outbox event MUST declare and validate ALL required properties: `event_id` (UUIDv7), `event_type` (`<prefix>.<aggregate>.<past_tense>`), `schema_version` (`int >= 1`), `occurred_at` (RFC 3339 UTC microsecond), `producer_cell` (`control-plane | crm-core | office-files | comms-social | ai-gateway`), `routing_scope` (`intra_account | cross_plane`), `account_id` (UUIDv7), `company_id` (UUIDv7 or `null` for account-level CP events), `origin_scope_type`, `origin_scope_id`, `actor_type` (`human | system | ai_agent | anonymous` — blocks `ai_agent` outbound egress loops and enforces unattributable anonymous polls), `actor_id` (UUIDv7 for `human`/`ai_agent`; strictly **`null`** for `system` & `anonymous`), `active_role_id` (UUIDv7 for tenant `intra_account` `human`/`ai_agent`; strictly **`null`** for `system`/`anonymous`; nullable for CP `cross_plane`), `ordering_key`, **`ordering_seq`** (`int >= 1`, monotonic per `ordering_key` driving `out_of_order_deferrals`), **`revision`** (`int >= 0`, monotonic aggregate/epoch revision enforcing downstream LWW guards), **`payload_sha256`** (`jcs-sha256-v1:<64hex>` `varchar(96)` over canonical `payload`), `traceparent` (W3C Trace Context; strictly **`null`** for `actor_type = 'anonymous'`), and `payload`.
  - Producer output and consumer input are validated against the exact same JSON Schema 2020-12 fixtures and recomputed SHA-256 digests in CI.
  - Broker/Relay Headers: `Nats-Msg-Id` (`= event_id`), `X-FlexCrm-Account-Id`, `X-FlexCrm-Ordering-Key`, `X-FlexCrm-Ordering-Seq`, `traceparent`.
- **Laravel Queue Boundary (`QueueContextBoundary`):** All tenant jobs pass scalar-only payloads (`<= 64` keys, `<= 16 KiB`), signed by `QueueRegistry` HMAC-SHA256 (`SecretRef >= 32B`), carrying `ExtensionRef('flexcrm:org_scope', ...)`. Zero Eloquent model serialization across tenant boundaries (`queue.connections.database.after_commit = false`, `queue.failed.database = central`).

### 4.3 Canonical MCP Naming, `2026-07-28` Protocol & Revision-by-Method Header Matrix (`L1-18`, `L1-19`, `L3-23`)

- **Protocol Version & Stateless Transport:** Hosted exclusively by `KnowKit\Bridge\Mcp\Server\StatelessMcpServer` (`knowkit/mcp-bridge`), standardizing strictly on **`2026-07-28` (primary stateless AAIF)** + **`2025-11-25` (12-month deprecation shim)** (`Deprecation: true` / `Sunset` headers; zero `Mcp-Session-Id`; `GET` SSE stream disabled). Any retired interim draft revision fails closed with `400 unsupported_mcp_protocol_version`.
- **Revision-by-Method Header Matrix (`L1-19`):**

| Protocol Revision | JSON-RPC Method | `Mcp-Method` Header | `Mcp-Name` Header | Failure on Missing / Mismatch |
|---|---|---|---|---|
| **`2026-07-28`** (Primary) | `server/discover` | **Required** (`=== "server/discover"`) | **Omitted** (no tool name) | HTTP `400 mcp_header_mismatch` / JSON-RPC `-32020` |
| **`2026-07-28`** (Primary) | `tools/list` | **Required** (`=== "tools/list"`) | **Omitted** (no tool name) | HTTP `400 mcp_header_mismatch` / JSON-RPC `-32020` |
| **`2026-07-28`** (Primary) | `tools/call` | **Required** (`=== "tools/call"`) | **Required** (`=== body.params.name`) | HTTP `400 mcp_header_mismatch` / JSON-RPC `-32020` |
| **`2026-07-28`** (Primary) | Other valid methods | **Required** (`=== body.method`) | **Omitted** | HTTP `400 mcp_header_mismatch` / JSON-RPC `-32020` |
| **`2025-11-25`** (Legacy Shim) | `initialize`, `notifications/initialized`, `tools/list`, `tools/call` | Optional (legacy clients omit; **if sent**, MUST equal `body.method`) | Optional (if sent on `tools/call`, MUST equal `body.params.name`) | Mismatch if sent → HTTP `400 mcp_header_mismatch` / `-32020`; emits `Deprecation: true` + `Sunset` |

- **MRTR & `cacheScope` Semantics (`2026-07-28`):**
  - **Multi-Round Tool Result (MRTR):** Tool results emit `resultType: "complete" | "input_required"` (`"input_required"` drives 2-phase HITL `ConfirmationGate` approval previews and structured elicitation without leaking state across stateless requests).
  - **Discovery & Metadata Caching (`cacheScope`):** Closed enum `global | tenant | principal | none` (`global` = static server capabilities, `tenant` = plan/catalog metadata, `principal` = Dual-Narrowed per-`(account_id, company_id, actor_id, active_role_id)` `/mcp/v1` tool lists, `none` = dynamic/sensitive/HITL responses).
- **Canonical 2-Segment Format, Derived `wire_name` & Closed Typed Nested Schemas (`L3-23`):**
  - **Canonical Name:** `<module>.<verb>_<noun>` matching `^[a-z][a-z0-9]{1,15}\.[a-z][a-z0-9_]{2,47}$` (total `<= 64` chars; **zero underscores in `<module>`**).
  - **Derived Wire Name & Mandatory `contract_hash`:** Registration deterministically **derives** `wire_name = str_replace('.', '_', $name)` (bijective single-dot to underscore, `<= 64` chars) and **derives mandatory `contract_hash`** (`sha-256:<64hex>` over RFC 8785 JCS of descriptor + resolved `input_schema`), rejecting any hand-supplied mismatch or collision at registration time.
  - **Closed Typed Nested Grammar & Case-Insensitive Boundary Check (`L3-23`):** Every object node throughout the supported JSON Schema 2020-12 grammar (`input_schema`, nested `properties`, `$defs`, `items`, `prefixItems`, `allOf`/`anyOf`/`oneOf`) MUST declare an explicit `type` (banning JSON `number`/float) and **`additionalProperties: false`**; every nested `{"type": "array"}` node MUST declare typed `items` (or closed tuple `prefixItems` paired with `items: false`); and every `const` / `enum` value MUST be strictly `string | integer | boolean | null` (zero `number`/floats or embedded objects). Registration resolves all local `#/$defs/*` references FIRST, then applies **case-insensitive normalized boundary-key checks** (`strtolower` + strip `_`/`-`) rejecting `tenantid`, `accountid`, `companyid`, `actorid`, `activeroleid`, `scope`, `grants`, `hostscopehash` in any casing or nesting (`400 boundary_parameter_forbidden` / `-32602`). Schema: [mcp-tool-descriptor.schema.json](../examples/contracts/mcp-tool-descriptor.schema.json).
- **Unified Risk Taxonomy, Dual-Narrowing & 2-Phase HITL (`L3-21`):** Every descriptor uses the single closed risk enum **`read | compute_metered | mutate_reversible | mutate_irreversible | external_egress`** across FIDES IFC, discovery, and commit, plus boolean **`requires_confirmation`**. Every call executes under `Tariff(Account) ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole(Company) ∩ ResourceACL`. Any tool with `requires_confirmation: true` (including HITL `mutate_reversible` tools such as `org.create_department`, plus all `mutate_irreversible` & `external_egress` tools) MUST declare non-null domain `required_capability` (0 `ai.*` wildcards), `idempotency_required: true`, and `confirmation_ttl_seconds` in `1..300` (with `at1:` idempotency key + `sha-256:<64hex>` JCS `ArgumentsFingerprint` 24h replay cache).

---

## 5. RFC 9457 Unified Error Taxonomy (`application/problem+json`, `L3-17`)

Every REST v1 and Internal Wire error returns `Content-Type: application/problem+json` conforming strictly to [rfc9457-problem.schema.json](../examples/contracts/rfc9457-problem.schema.json):
- **Mandatory Core Fields:** `type` (**`urn:flexcrm:error:<error_code>`**), `title`, `status`, `detail`, **`error_code`** (strictly `snake_case` matching `^[a-z][a-z0-9_]*$`, **zero dots!**), **`retryable`** (`boolean`), and `trace_id` (32 lowercase hex W3C trace ID). Zero raw SQL/PG detail leakage.
- **Optional Core & Typed Code-Specific Extensions:** `instance` (optional URI reference), `retry_after` (int seconds on retryable `409`/`429`/`503`), `quota_class` (`A|B|C|D`), `quota_key`, `feature_key`, `limit_minor` (decimal string or `null`), `used_minor` (decimal string), `policy_epoch`, `upgrade_slot`, `upgrade_hint`, `switchable_roles[]` (`403 role_inactive` / `409 active_role_selection_required`), `hold_until` / `basis_code` / `legal_hold_id` (`423`), and `violations[]` (`400`/`422`).

| HTTP | Canonical `error_code` (`snake_case`, 0 dots) | `retryable` / Category & Extensions | MCP Mapping (`2026-07-28` / `2025-11-25`) |
|---|---|---|---|
| `400` | `invalid_query_field` | `false` — FLS anti-oracle guard (identical for `hidden`, `masked`, or nonexistent fields on `?filter`/`?sort`/`?group_by`/`?distinct`/`?agg`) | JSON-RPC `-32602` |
| `400` | `boundary_parameter_forbidden`, `unknown_pii_placeholder`, `mcp_header_mismatch`, `unsupported_mcp_protocol_version` | `false` — Client injected boundary param, unknown `[[PII:...]]` token, header-to-body spoofing mismatch, or retired MCP revision | JSON-RPC `-32602` / `-32020` |
| `401` | `unauthenticated`, `assertion_expired`, `token_reuse_detected` | `false` — Missing/expired Sanctum session/PAT, OAuth 2.1 JWT, or Ed25519 Account Access Assertion (`WWW-Authenticate` RFC 9728 on MCP) | HTTP `401` |
| `402` | `quota_exceeded`, `quota_seats_exceeded`, `quota_storage_exceeded`, `quota_company_frozen`, `ai_credits_exhausted`, `account_suspended` | `false` — Class B/C/D quota violation (`quota_exceeded` canonical Class C denial) or unpaid suspension; carries `quota_class`, `quota_key`, `feature_key`, `limit_minor`, `used_minor`, `policy_epoch`, `upgrade_slot`, `upgrade_hint` | `CallToolResult{isError: true, structuredContent}` *(NEVER JSON-RPC protocol error!)* |
| `403` | `tariff_feature_disabled`, `entitlement_unverifiable`, `permission_denied`, `field_write_forbidden`, `role_inactive`, `role_switch_forbidden_for_api_key`, `authorization_stale_revoked`, `tainted_control_flow_denied`, `mcp_delegation_revoked`, `cross_company_dm_disabled`, `tsk_assignee_only`, `lockout_prevented_last_company_owner` | `false` — Tariffler Class A gate (`exemptsSuperAdmin: false`), invalid snapshot Ed25519 signature (`entitlement_unverifiable`), AzGuard RBAC/FLS/SoD/revocation, FIDES taint P-T/P-F, or role drift (`role_inactive` returns `switchable_roles[]`) | `CallToolResult{isError: true}` (`ROLE_OR_POLICY_EPOCH_DRIFT` → HTTP `403` / `-32602` `refresh_required: true`) |
| `409` | `command_in_progress` (`retryable: true`, `retry_after: 1`), `wire_policy_epoch_changed` (`retryable: true`), `idempotency_payload_mismatch`, `signup_key_conflict`, `active_role_mismatch`, `active_role_selection_required`, `context_role_switched`, `occ_version_drift`, `deal_locked_by_order`, `deal_items_locked_by_synced_quote`, `lead_mode_disabled`, `cf_shift_gate_custom_formula`, `cal_resource_slot_conflict`, `att_absence_overlap`, `cns_overbilling_limit_exceeded` | Advisory xact lock busy (`retryable: true`), JCS hash mismatch, OCC/role/GIST conflict (`23P01` stripped), or FSM state conflict | `CallToolResult{isError: true, structuredContent: {action_required}}` |
| `410` | `vertical_purged`, `invitation_expired` | `false` — Target vertical purged or invitation token expired | `CallToolResult{isError: true}` |
| `412` | `precondition_failed` | `false` — HTTP `If-Match` ETag mismatch on optimistic-concurrency `PATCH`/`PUT` | `CallToolResult{isError: true}` |
| `413` | `payload_too_large`, `file_size_exceeded` | `false` — Upload, import chunk, or OCR cap exceeded | `CallToolResult{isError: true}` |
| `422` | `validation_failed`, `non_integer_number`, `tsk_dependency_cycle_detected`, `wfl_graph_quota_exceeded`, `requires_ack_invalid_kind`, `whatsapp_window_closed`, `cal_resource_recurring_not_supported_v1`, `cal_rrule_dos_or_invalid`, `att_compliance_lna_required`, `att_correction_grace_expired` | `false` — FormRequest / JSON Schema 2020-12 / domain invariant violation (carries `violations[]`; rejects float money) | JSON-RPC `-32602` or `CallToolResult{isError: true}` |
| `423` | `legal_hold_active`, `att_timesheet_period_locked`, `cns_legal_hold_402fz` | `false` — 402-ФЗ Vaulter `NodeDeletionGuard` block (`hold_until`, `basis_code`, `legal_hold_id`) or locked monthly timesheet | `CallToolResult{isError: true}` |
| `429` | `rate_limit_exceeded`, `cal_booking_rate_limited` | `true` — Laravel `RateLimiter` (`auth-login`, `api-read`, `api-write`, `webhook-in`, `mcp-call`), Proxyma GCRA, or public booking cap (`retry_after` + `Retry-After`) | `CallToolResult{isError: true, isRetryable: true}` |
| `503` | `entitlement_snapshot_stale`, `fenced_recovery_generation`, `acl_authority_unavailable`, `billing_authority_unavailable`, `malware_scan_unavailable`, `vertical_transitioning` | `true` — Fail-closed safety fence: stale snapshot (`>300s` writes / `>900s` reads), PITR recovery generation mismatch, unreachable Tx0 ACL/CP/ClamAV | `CallToolResult{isError: true, isRetryable: true}` |
| `504` | `deadline_exceeded` | `true` — Wire deadline budget exhausted (`< 201ms` caller floor / `<= 150ms` receiver floor / SQL `statement_timeout`) | `CallToolResult{isError: true, isRetryable: true}` |

---

## 6. Contract Freeze, Laravel Validation & CI Governance (`oasdiff`)

1. **Single-Source Operation Pipeline:** Every REST route uses a Laravel `FormRequest` (strict validation, zero mass-assignment) and `JsonResource` (passing `FieldPolicyEnforcer::projectRead()` — `Model::toArray()`/`toJson()` banned by PHPStan). Every domain action binds to one `OperationDescriptor` shared across OpenAPI 3.1, MCP `CanonicalToolRegistry`, and AgenTools `ToolPort`.
2. **Contract Freeze CI Gate (Step 6 of `tools/bin/gate`):**
   - **OpenAPI 3.1 Breaking-Change Gate:** Pinned `oasdiff breaking --fail-on ERR` compares each cell's generated OpenAPI 3.1 spec against `contracts/openapi/frozen/<cell>-v1.yaml`. Removing fields, tightening request constraints, changing status/error codes, or mutating money types (`string`/`int64` minor) fails CI.
   - **JSON Schema 2020-12 & AsyncAPI 3.0 Gate:** Opis JSON Schema 2.6 validates all `examples/contracts/*.schema.json`, AsyncAPI 3.0 event schemas (recomputing canonical SHA-256 digests and verifying mandatory `ordering_seq`/`actor_type`/`payload_sha256` against producer & consumer fixtures), RFC 9457 error fixtures (402/409/423/503), and every MCP `OperationDescriptor` (closed typed nested object nodes `additionalProperties: false`, case-insensitive boundary check after local `$defs` resolution, zero `number`/float money, derived `wire_name`, mandatory derived `contract_hash = sha-256:<64hex>`).
   - **Namespace Collision Gate (`static-arch/run.php`):** Parses all 5 cells' route registries, Wire registries, AsyncAPI catalogs, Reverb channel namers, and MCP tool contributors; asserts cardinality equality (0 duplicate paths/ops/events/channels/tools).
   - **Laravel Idioms Gate:** `ProviderSizeGate` (`ServiceProvider <= 80 LOC`), `noImplicitQueryBuilderCall: true`, `W4/V4` zero-IO-inside-`DB::transaction()` runtime interceptor.
