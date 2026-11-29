# Contract Slice 01 — Control Plane, Provisioning & Global Identity (`apps/control-plane`)

> **Owner Cell:** `apps/control-plane` (`Provisioning`, `GlobalIdentity`, `Entitlements`) · **DB:** `flexcrm_control` (`provisioning`, `identity`, `entitlements`, `integration`)
> **Related Specs:** [S03 Hub](../S03-contracts-rest-wire-events-mcp.md) · [Slice 02 Org/Access/Tariffs](02-org-access-and-tariffs.md) · [S01 Control Plane DDL](../ddl/01-control-plane.md) · [S02 Provisioning Flows](../flows/01-provisioning-and-tenancy-scenarios.md) · [ADR-011..018](../../decisions/02-tenancy-provisioning-org.md) · [sanctum.php](../../examples/config/sanctum.php) · [provision-account.command.schema.json](../../examples/contracts/provision-account.command.schema.json) · [entitlement-snapshot.schema.json](../../examples/contracts/entitlement-snapshot.schema.json).

---

## 1. Provisioning Command & Receipt Contract (`flex1.ru` & `provision-sim`)

Zero public `/register` endpoints exist inside FlexCRM (`D40` / `Н4`). Every tenant account (`acc_<hex>`) is provisioned exclusively via signed HMAC-SHA256 / mTLS `POST /internal/v1/provisioning/accounts` called either by `flex1.ru` checkout or `tools/bin/provision-sim`.

### 1.1 `POST /internal/v1/provisioning/accounts` (`ProvisionAccountCommand`, `L3-13`, `L3-14`, `L3-15`)

- **Auth & Headers:** mTLS client certificate (`flex1.ru` / `provision-sim`) + `FlexCrm-Context-Sig` + `Idempotency-Key` (= `signup_key`) + `X-FlexCrm-Content-Digest` (`jcs-sha256-v1:<64hex>`) + `traceparent`.
- **RFC 8785 JCS Idempotency (`L3-13`):** Canonicalize strictly **`{signup_key, owner, account, entitlements, scenario_preset}`** (explicitly including `scenario_preset` and every seed-affecting input; strictly excluding `operation_id`) per RFC 8785 (UTF-16-BE key sort, zero whitespace, reject lone surrogates & non-finite numbers) → SHA-256 `input_hash` (`varchar(96)` `jcs-sha256-v1:<64hex>`).
- **Admission vs Replay HTTP Contract (`L3-14`):**
  - New durable admission (TX1 committed in `< 200ms` webhook SLA) or replay while saga is still in-flight (same `signup_key` + matching `input_hash`) → **`202 Accepted`** returning durable admission receipt (`saga_id`, `operation_id`, `signup_key`, `state`, `status_url`).
  - Replay after completion (same `signup_key` + matching `input_hash` + `state === "COMPLETED"`) → **`200 OK`** returning full `ProvisionedAccountReceipt` (`account_id`, `incarnation`, `activated_at`, `policy_epoch`).
  - Divergent replay (same `signup_key` + differing `input_hash`, e.g., changed `scenario_preset` or `display_name`) → **`409 signup_key_conflict`** (RFC 9457 `urn:flexcrm:error:signup_key_conflict`).
  - Activation is exposed strictly through `GET /internal/v1/provisioning/sagas/{id}` polling and/or the `tenancy.account.activated` event — the initial `POST` never blocks across DB clone/seed.
- **Validating Request Schema (`ProvisionAccountCommand` — see [provision-account.command.schema.json](../../examples/contracts/provision-account.command.schema.json)):**
  - `funding_mode` closed 2-value enum: **`pre_billing_stub`** (Phase 03 / M1 pre-billing & `provision-sim` without Billium) | **`billium_ar`** (Stage 2 / Phase 08 Billium AR) — any other value is rejected fail-closed (`422 validation_failed`).
  - `quota_overrides` maps metric keys to exact non-negative decimal strings or **`null`** for unlimited (`RuleState::Unlimited`; legacy `"-1"` sentinel retired).
  ```json
  {
    "operation_id": "0194f3a0-0000-7000-8000-000000000001",
    "signup_key": "flex1:ord_2026_99184",
    "is_sim_resource": false,
    "owner": {
      "identity_id": null,
      "email": "ceo@acme.ru",
      "phone": "+79991234567",
      "full_name": "Ivan Petrov",
      "locale": "ru-RU",
      "timezone": "Europe/Moscow"
    },
    "account": {
      "slug": "acme-holding",
      "display_name": "Acme Holding LLC",
      "org_mode": "single",
      "default_currency": "RUB",
      "initial_companies": [
        { "code": "root", "parent_code": null, "name": "Acme LLC", "inn": "7707083893", "kpp": "770701001", "kind": "legal_entity", "is_primary": true }
      ],
      "region_cell_hint": "ru-msk-01"
    },
    "entitlements": {
      "base_plan_version": "smb_pro@2026-01",
      "billing_cycle": "monthly",
      "funding_mode": "billium_ar",
      "vertical_slots": ["app:construction"],
      "addon_slots": ["addon:storage"],
      "quota_overrides": {
        "org.seats.max": "50",
        "crm.deals.max": null
      }
    },
    "scenario_preset": "smb_pro"
  }
  ```
- **Admission Response (`202 Accepted` in `< 200ms`):**
  ```json
  {
    "saga_id": "0194f3a0-0001-7000-8000-000000000002",
    "operation_id": "0194f3a0-0000-7000-8000-000000000001",
    "signup_key": "flex1:ord_2026_99184",
    "state": "RECEIVED",
    "status_url": "/internal/v1/provisioning/sagas/0194f3a0-0001-7000-8000-000000000002"
  }
  ```
- **Completed Replay & Status Response (`ProvisionedAccountReceipt` — `200 OK` on completed replay or `GET /sagas/{id}`):**
  ```json
  {
    "saga_id": "0194f3a0-0001-7000-8000-000000000002",
    "signup_key": "flex1:ord_2026_99184",
    "state": "COMPLETED",
    "account_id": "0194f3a0-0002-7000-8000-000000000003",
    "account_hex": "0194f3a0000270008000000000000003",
    "db_name": "acc_0194f3a0000270008000000000000003",
    "cluster_id": "cell-ru-msk-01",
    "incarnation": "0194f3a0-0003-7000-8000-000000000004",
    "recovery_generation": "a1b2c3d4e5f60718293a4b5c6d7e8f90",
    "owner_identity_id": "0194f3a0-0004-7000-8000-000000000005",
    "primary_company_id": "0194f3a0-0005-7000-8000-000000000006",
    "policy_epoch": 1,
    "activated_at": "2026-11-29T18:00:05.123456Z"
  }
  ```

### 1.2 `GET /internal/v1/provisioning/sagas/{id}`

Returns current `ProvisionedAccountReceipt` plus `attempt_count` (`0..3`), `last_error_code`, `capacity_released`, and `lease_expires_at`. Saga states: `RECEIVED -> QUOTA_RESERVED -> CLUSTER_SELECTED -> DB_CLONING -> POST_CLONE_HARDENED -> SEEDED -> VERIFIED -> ACTIVATED -> COMPLETED` (failure branches: `RETRY_CLEANUP`, `COMPENSATING`, `FAILED_COMPENSATED`). Unactivated retries strictly drop half-built DBs via `DROP DATABASE WITH (FORCE)` (pre-checked 0 prepared xacts/slots/subs); live DBs (`activated_at IS NOT NULL`) can NEVER be dropped without verified `PgDumpArchiveStore` under `flexcrm_archiver`.

---

## 2. Global Identity REST v1, Laravel Sanctum/Fortify Headless Auth & Cross-Account SSO (`Н1–Н4`)

`tenant.facilities.session = false`; shared IdP session lives in explicitly configured cache store `config/session.php` `'store' => 'flexcrm_session'` (`config/cache.php` store bound to Redis 7 connection `'flexcrm_session'` on `DB 2`, prefix `sess:`). Authentication uses **Laravel Sanctum** (`EnsureFrontendRequestsAreStateful` stateful SPA cookie sessions + CSRF; scoped PATs/API keys strictly for server-to-server & external MCP — global `expiration => 129600` 90d ceiling with 24h default at issuance; NEVER stored in browser `localStorage`) paired with **headless Laravel Fortify** (`views => false`, `ResetPassword::createUrlUsing()` configured trusted SPA URL, `Features::registration()` disabled). Primary session cookies strictly emit `HttpOnly; Secure; SameSite=Lax`; explicit `SameSite=None; Secure` is emitted ONLY on dedicated cross-site `POST` PSP/SAML callback endpoints per PHP 8.6. All endpoints enforce **Н1** (`org_users.id === cp_identities.id`), **Н2** (0 auto-merge by email/phone), **Н3** (0 `UNIQUE` on phone; CI partial unique on email `WHERE deleted_at IS NULL`), and **Н4/D40** (**0 `/register` endpoints**). Config: [sanctum.php](../../examples/config/sanctum.php).

| Method & Path | Auth & Limiter | Request / Key Rules | Response & Error Codes |
|---|---|---|---|
| `GET /sanctum/csrf-cookie` | Public (SPA origin allowlist) | Sanctum SPA CSRF bootstrap (`EnsureFrontendRequestsAreStateful` + `config/cors.php` `supports_credentials = true`) | `204 No Content`; sets `XSRF-TOKEN` cookie for subsequent stateful requests |
| `POST /api/v1/auth/login` | Public (`auth-login` limiter) | Headless Fortify `{email, password, device_name}`; verifies `cp_identities` (`X-XSRF-TOKEN` required for SPA) | If TOTP 2FA enabled: `200 OK {two_factor: true}`; else sets `HttpOnly; Secure; SameSite=Lax` `flexcrm_session` cookie + refresh token (`token_family_id` rotation) + `{identity_id, accounts[]}`; `401 invalid_credentials`, `429 rate_limit_exceeded` |
| `POST /api/v1/auth/two-factor-challenge` | Pending 2FA session (`auth-login`) | Headless Fortify `{code}` or `{recovery_code}`; verifies TOTP / single-use recovery code | Completes stateful `flexcrm_session` cookie + refresh family + `{identity_id, accounts[]}`; `422 validation_failed`, `429 rate_limit_exceeded` |
| `POST /api/v1/auth/forgot-password` | Public (`auth-login` limiter) | Headless Fortify `{email}`; queues signed reset link built via `ResetPassword::createUrlUsing()` (trusted SPA landing URL) via outbox if account exists | **Anti-enumeration `200 OK`** (constant body & timing regardless of email existence — zero user discovery); `429 rate_limit_exceeded` |
| `POST /api/v1/auth/reset-password` | Reset Token (`auth-login`) | Headless Fortify `{token, email, password, password_confirmation}`; updates password hash, bumps `global_revocation_epoch++` & invalidates all active sessions | `200 OK` (requires fresh login); `422 validation_failed` |
| `POST /api/v1/auth/refresh` | Refresh Token (`auth-login`) | Rotates per-device token in `cp_refresh_tokens`; reuse of already-rotated token immediately revokes entire `token_family_id` + bumps `global_revocation_epoch` | New refresh token + fresh 45s Ed25519 Account Access Assertion; `401 token_reuse_detected` |
| `POST /api/v1/auth/logout` | Session / Bearer | Headless Fortify/Sanctum revoke of current `cp_idp_sessions` row, session cookie & refresh family | `204 No Content` |
| `POST /api/v1/auth/logout-all` | Session / Bearer | Bumps `cp_revocation_epochs.global_revocation_epoch++`, terminates all sessions, revokes API keys if requested & pushes revocation (`<= 60s` SLA) | `204 No Content` |
| `GET / POST / DELETE /api/v1/auth/tokens` | Session + `Idempotency-Key` (`api-write`) | Scoped Sanctum PAT / API key lifecycle (`flx_pat_*`, global ceiling `expiration => 129600` = 90d, `24h` default applied at issuance when omitted, server-to-server & external MCP ONLY). Pins immutable `principal_type = 'api_key'` + `(account_id, company_id, active_role_id, abilities[])` | `201 Created` (plaintext returned once) / `200 OK` / `204 No Content`; API key cannot switch roles (`403 role_switch_forbidden_for_api_key`) |
| `GET /api/v1/auth/me` | Session / Assertion / PAT (`api-read`) | Merged profile (`identity_id`, `full_name`, `email`, `locale`, `profile_version`) + active `(account_id, company_id, active_role_id, session_epoch)` | `200 OK`; `401 unauthenticated` |
| `GET /api/v1/auth/accounts` | Session (`api-read`) | Lists all active `cp_identity_accounts` memberships for `identity_id` (`account_id`, `slug`, `display_name`, `status`, `last_company_id`) | `200 OK` |
| `POST /api/v1/auth/switch-account` | Session + `Idempotency-Key` (`api-write`) | `{account_id, company_id?}`; verifies active `cp_identity_accounts` membership & route `route_state = 'active'` | Issues signed **Ed25519 Account Access Assertion** (`TTL = 45s`, alg `EdDSA`, claims `{iss, sub: identity_id, aud: account_id, rev_epoch, pol_epoch, exp, jti}`) — zero CP DB queries on tenant hot path; `403 membership_revoked`, `503 fenced_recovery_generation` |
| `PATCH /api/v1/identity/profile` | Session + `Idempotency-Key` (`api-write`) | `{full_name?, phone?, locale?, timezone?}`; increments `profile_version++` and emits `identity.profile.synced` | `200 OK` (no auto-link on email/phone change — Н2) |
| `POST /api/v1/identity/invitations/accept` | Session + `Idempotency-Key` (`api-write`) | `{invitation_token}`; binds authenticated `cp_identities.id` to target tenant `org_invitations` (`delivery_email` is transport only — Н4) | `200 OK` `{account_id, company_id, org_user_id}` (`org_user_id === identity_id`); `409 invitation_already_accepted`, `410 invitation_expired` |

> **Tenant Active-Role Switch:** `POST /api/v1/auth/switch-role` executes inside `apps/crm-core` (see [Slice 02 §1.1](02-org-access-and-tariffs.md)). Zero `/register` route exists on any macro-cell (`D40`).

---

## 3. Control Plane Internal Wire RPCs (`/internal/v1/*`)

All calls require `FlexCrm-Context`, `FlexCrm-Context-Sig`, `FlexCrm-Deadline-Remaining-Ms`, W3C `traceparent`, and strictly `DB::transactionLevel() === 0` (`refuseInsideTransaction()`).

| Wire Endpoint (`POST` unless noted) | Operation ID | Callers | Request Contract | Response / SLA & Failure Mode |
|---|---|---|---|---|
| `GET /internal/v1/entitlements/{accountId}/snapshot` | `cp.entitlements.get_signed_snapshot` | Plane 2 cells (`crm-core`, `office-files`, `comms-social`, `ai-gateway`) | Path `accountId` (UUIDv7), optional `?min_epoch=<int>` | **Flat Ed25519-signed `EntitlementSnapshot` (`L3-09`, `L3-16`)** matching [entitlement-snapshot.schema.json](../../examples/contracts/entitlement-snapshot.schema.json) 1:1 (exact 17 fields, zero extra/missing): `{schema_version: 1, account_id, policy_epoch, policy_digest, issued_at, expires_at, read_stale_until, account_billing_state, grace_state, org_mode, grace_until, slots, features, limits, signing_alg: "Ed25519", key_id, signature_ed25519}` (`limits` values are exact non-negative decimal strings or `null` unlimited; `signature_ed25519` signs RFC 8785 JCS of all 16 top-level fields strictly excluding `signature_ed25519`; `expires_at = issued_at + 300s` write ceiling & Redis TTL, `read_stale_until = issued_at + 900s` read ceiling; `grace_state` in `none\|grace_over_quota\|restricted`). SLA `<= 100ms` |
| `POST /internal/v1/entitlements/sync-snapshot` | `cp.entitlements.sync_snapshot` | `crm-core`, admin ops | `{account_id, reason}` + `Idempotency-Key` | Recomputes via `Tariffler::DecideAccess::decideMany()`, bumps `policy_epoch++` (or re-signs identical `policy_digest` with newer `issued_at` for same-epoch renewal), pushes Redis + `entitlements.policy_epoch.bumped` |
| `POST /internal/v1/entitlements/assign-vertical-slot` | `cp.entitlements.assign_vertical_slot` | `crm-core` (`VerticalHost`), `flex1.ru` | `{account_id, slot: "app:construction"\|"app:tenant_commerce"\|"app:attendance", action: "assign"\|"revoke", effective_at?}` | Mutates `trf_assignment_revisions` (bitemporal GiST), returns updated flat signed `EntitlementSnapshot`; `402 slot_not_purchased`, `409 command_in_progress` |
| `POST /internal/v1/entitlements/record-storage-sample` | `cp.entitlements.record_storage_sample` | `office-files` (`StorageGauge` cron/wakeup) | `{account_id, sampled_at, active_bytes_str, legal_hold_bytes_str}` (decimal strings, 0 float) | Records 2 distinct `StorageGauge` series (`storage.active_bytes` vs `storage.legal_hold_bytes`) in `trf_gauge_samples` |
| `POST /internal/v1/quotas/acquire-seat` | `cp.quotas.acquire_seat` | `crm-core` (`OrgStructure` invite/activate, post-Tx1 durable intent per `S05`) | `{account_id, seat_holder_id: identity_id, metric_key: "org.seats.max"}` + `Idempotency-Key` (= tenant `operation_id`) | Atomic `Tariffler::SeatOccupancy::acquireSeat()` under D6 lock order; `402 quota_seats_exceeded`, `503 billing_authority_unavailable` fail-closed on CP outage |
| `POST /internal/v1/quotas/release-seat` | `cp.quotas.release_seat` | `crm-core` (`wsp.member.remove` / deactivate / compensation) | `{account_id, seat_holder_id: identity_id, metric_key: "org.seats.max"}` + `Idempotency-Key` | Releases `trf_seat_allocations` row idempotently |
| `POST /internal/v1/quotas/acquire-capacity` | `cp.quotas.acquire_capacity` | `crm-core` (`OrgStructure`, `Construction`, `ai-gateway`) | `{account_id, metric_key: "org.companies.max"\|"ai.agents.max"\|"vert.construction.objects.max", resource_id, delta: 1}` | Atomic `PoolMode::Capacity` reserve (PR-6/PR-7 split-phase); `402 quota_exceeded` |
| `POST /internal/v1/quotas/release-capacity` | `cp.quotas.release_capacity` | `crm-core`, `ai-gateway` | `{account_id, metric_key, resource_id}` | Releases capacity allocation on archive/delete |
| `POST /internal/v1/identity/fetch-profile` | `cp.identity.fetch_profile` | `crm-core` (on PII-free `identity.profile.synced`, `L3-06`) | `{account_id, identity_id, min_profile_version?}` (verified active `cp_identity_accounts` membership for caller `account_id`) | Recipient-specific authenticated profile transfer `{identity_id, profile_version, full_name, email, phone, locale, timezone}` — `403 membership_revoked` if inactive; keeps raw PII off cross-plane event buses! |
| `POST /internal/v1/identity/revoke-membership` | `cp.identity.revoke_membership` | `crm-core` (`wsp.member.remove`) | `{account_id, identity_id, reason, revoked_by_identity_id}` | Marks `cp_identity_accounts.status='revoked'`, bumps per-account revocation epoch, invalidates Redis assertion cache (`<= 60s` global SLA), emits `identity.membership.revoked` |
| `POST /internal/v1/identity/issue-invitation` | `cp.identity.issue_invitation` | `crm-core` (`POST /api/v1/org/invitations`) | `{account_id, company_id, delivery_email, target_role_id, invited_by_identity_id, expires_in_seconds}` | Issues signed single-use token (does NOT create/merge `cp_identities` — Н2/Н4); returns `{invitation_id, expires_at}` |
| `POST /internal/v1/identity/mint-assertion` | `cp.identity.mint_assertion` | Internal edge auth proxy | `{session_id, account_id}` | Short-lived 45s Ed25519 Account Access Assertion |

*(Billing & ControLLM Wire v2 endpoints `/internal/v1/billing/*` and `/internal/v1/ai-metering/*` are specified in [Slice 06](06-ai-mcp-commerce-verticals-ops.md).)*

---

## 4. Domain Events (`tenancy.*` & `identity.*`)

Emitted via `flexcrm_control.integration.events` (`routing_scope = 'cross_plane'`, mandatory `ordering_seq`, `producer_cell`, `actor_type`, `ordering_key`, RFC 8785 JCS `payload_sha256`, W3C `traceparent`). **Zero unmasked 152-FZ PII is permitted on any `cross_plane` event payload (`L3-06`).**

| Event Name | Ordering Key | Core Payload Fields | Primary Consumers & Idempotency Guard |
|---|---|---|---|
| `tenancy.account.activated` | `account:{account_id}` | `{account_id, db_name, cluster_id, incarnation, owner_identity_id, primary_company_id, policy_epoch}` | `flex1.ru` webhook relay, Billing onboarding, Observability |
| `tenancy.account.suspended` | `account:{account_id}` | `{account_id, reason, billing_state: "read_only_suspended"\|"archived_export_only", policy_epoch}` | All Plane 2 cells (cache flush), `comms-social` Reverb disconnect |
| `tenancy.account.moved` | `account:{account_id}` | `{account_id, old_cluster_id, new_cluster_id, incarnation, route_revision}` | Pooler/router cache refresh, `office-files`, `ai-gateway` |
| `tenancy.account.export_ready` | `account:{account_id}` | `{account_id, archive_sha256, bytes_size, expires_at}` | Offboarding notification relay |
| `identity.membership.granted` | `identity:{identity_id}` | `{account_id, identity_id, granted_at}` | Audit trail, `comms-social` directory refresh |
| `identity.membership.revoked` | `identity:{identity_id}` | `{account_id, identity_id, revocation_epoch, reason}` | `crm-core` (`org_users.status='removed'`), `office-files` (WS `4403`), `comms-social` (`UsersTerminateController`), `ai-gateway` (revoke delegations & HITL) |
| `identity.profile.synced` | `identity:{identity_id}` | **`{identity_id, profile_version}` ONLY — ZERO raw PII (`L3-06`)!** | `crm-core` fetches current profile via authenticated `POST /internal/v1/identity/fetch-profile` (scoped to active membership) and applies LWW guard (`WHERE id = :u AND profile_version < :v`) |
| `identity.revocation_epoch.bumped` | `identity:{identity_id}` | `{identity_id, global_revocation_epoch}` | Central Redis `cp:rev:{identity_id}` + all active Reverb/WS gateways (`<= 60s`) |

- **MCP Exclusion Invariant:** Zero `tenancy.*` or `identity.*` operations are exposed in `CanonicalToolRegistry`. Tenant AI agents can NEVER provision accounts, mutate global identities, or tamper with `cp_control_routes`.
