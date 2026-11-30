# Phase 06 — `apps/comms`: Messenger (`Chatom`), Entity Discussions, Company Feed (`SocKit` / Fallback), WORM Audit & Laravel Reverb WS

> **Status:** `FINALIZED — Ready for Execution` (`parallel = 1`, strict `executor != reviewer` on immutable `CANDIDATE_SHA`).
> **Stack Floor:** PHP `^8.6` (`>=8.4 <8.7` in shared Axioma packages), Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`, `lockForNoKeyUpdate()`, Supervisor OOM exit `134`), PostgreSQL 19 (`ext` schema, native `uuidv7()`, `ON CONFLICT DO SELECT`, `COPY FORMAT json`, `xid8`/`pg_snapshot_xmin()`), Redis 7 (`AOF everysec`, `noeviction`), Laravel Reverb (`:8081`, `ext-uv`, `minfds >= 65536`), Packman `0.1.2` (`auto_load_migrations = false`, `S21`), Zero-AGPL S3 (`If-None-Match: "*"`), ClamAV `>= 1.5.5`. Backend & API-first.

---

Keep four modules under `modules/comms/`: Messenger owns entity discussions and omnichannel, Feed owns company and group feeds, Audit owns event logging, and Notifications owns delivery.

Use `Application/Actions/` for single-use-case `*Action` classes with `execute()` or `__invoke()` (up to 150 lines), `Application/Services/` for coordinators (up to 300 lines), and `Infrastructure/Repositories/` for SQL/PostgreSQL/Redis persistence (up to 300 lines). Inject repository interfaces from `Application/Ports/`. Keep service providers within 80 lines.

## 1. Phase Metadata

| Parameter | Value |
|---|---|
| **Phase ID** | `Phase 06` (`phase-06-comms-messenger-feed-events-audit`) |
| **Goal** | Deliver the complete `apps/comms` macro-cell across tenant schemas `comms`, `social`, `audit`, and `integration`: 3-space `Chatom 1.0.0` messenger with Vaulter pointer-only attachments, race-free lazy `EntityDiscussions` + 4-layer `internal_whisper` barrier, `CompanyFeed` behind `CompanyFeedStorePort` (`SocKit` G1–G6 gate / `ChatomFeed` fallback) with `requires_ack` (`#6`/`#7`) and split anonymous polls (`#5`), WORM partitioned `audit.sys_audit_log` + RFC 6962 Merkle roots, crash-safe `Notifications` + Laravel Reverb `:8081` (`v{acl_version}` rotation + `UsersTerminateController`), 6-phase 152-ФЗ/402-ФЗ erasure, and 30 canonical MCP tools. |
| **Concrete Input Dependencies** | `P3.8`, `P0.6`, `P4.4` *(exact task-level DAG: `P6.1 <- [P3.8, P0.6]`, `P6.3 <- [P6.1, P4.4]`, `P6.4 <- [P3.8]`)* |
| **Macro-Cell & Schemas** | `apps/comms` (`modules/comms/{Messenger,Feed,Audit,Notifications}`), `contracts/comms/`, `contracts/api/v1/`, `docker/` (`comms-realtime`), `compose.prod.yaml`; PG 19 tenant schemas `comms`, `social`, `audit`, `integration` (`comms_social_{owner,migrator,maintenance,runtime,worker}`). |
| **Authoritative Specs & ADRs** | [DDL-05](../../specs/ddl/05-comms-social-audit.md) · [Contracts-05](../../specs/contracts/05-comms-social-reverb-audit.md) · [Flows-04](../../specs/flows/04-comms-feed-reverb-and-audit.md) · [Access-04](../../specs/access/04-endpoint-and-mcp-authorization-matrix.md) · [Safety-02](../../specs/safety/02-domain-security-and-ai-invariants.md) · [Safety-04](../../specs/safety/04-anti-decay-ci-and-laravel-runtime.md) · [ADR-045..052](../../decisions/06-comms-messenger-feed-audit.md) · [comms.service.json](../../examples/manifests/apps/comms.service.json) |
| **Reference Configs** | [chatom.php](../../examples/config/chatom.php) · [sockit.php](../../examples/config/sockit.php) · [reverb.php](../../examples/config/reverb.php) |
| **Phase GREEN Auditor** | `agy (:ro git archive) · gemini-4-neon-high` or `codex -s read-only · gpt-6.2-astra · effort=high` *(strictly author-excluded from executors `Hydrogen` & `Sol`)* |

---

## 2. Non-Negotiable Release-Blocker Invariants

1. **Zero `ALTER TABLE` on Vendor Tables & Enforced `SocKit` RLS Posture (`L1-06`, `L2-32`):** `chatom_*` (36 tables across 3 static spaces) remain unmodified (`O1–O8`). For `social.sck_*` (10 tables), upstream `P0.6` introduces `rls_mode: 'disabled' | 'enforced'` (default `'disabled'` for upstream BC); FlexCRM host sets **`rls_mode => 'enforced'`** in `config/sockit.php` and installs command-specific `ENABLE + FORCE ROW LEVEL SECURITY` on `social.sck_*` alongside ALL host `comms.msg_*`, `comms.webhook_*`, `social.feed_*`, `social.activity_stream_entries`, and `audit.*` tables using unified 6-GUC `TenantSqlTransaction` (`flexcrm.*`), with `ReadinessCatalog` & `V5` versioned by installed `SocKit` capability.
2. **Real `Chatom 1.0.0` Contracts:** `options.versions = "1.0.0"`; plugins implement `Packman\Plugins\Contracts\Registry\ExtensionPlugin` + `Chatom\Plugins\Contracts\ChatomExtension`; flat FQCN `spaces` (`MessengerSpace`, `EntityDiscussionsSpace` `withoutMembers()`, `OmnichannelSpace` `withoutMembers()`); pure-array `channel_types` without `'preset'`; `Chatom\Spaces\Contracts\TenantContext`; pointer-only `Vaulter` attachments with fail-closed ClamAV `>= 1.5.5`.
3. **Entity Discussions & 4-Layer `internal_whisper` Barrier:** `comms.msg_entity_channels` (including `work_order`) provisions race-free via `pg_advisory_xact_lock(hashtextextended(...))` + PG 19 `ON CONFLICT DO SELECT`; 3-tier Fast-Path ACL (`<= 150ms` Wire RPC, fail-closed `503`); hard `/reply` vs `/whisper` endpoint split + canonical discriminator `message_kind = 'internal_whisper'` deriving `visibility = 'internal_only'` & `egress_eligible = false` + DB `CHECK` (`23514`) + relay/webchat hard-assert.
4. **Social Safety (`#5–#8`) & Governance:** `#5` physically split anonymous polls (UUIDv4 `feed_poll_ballots`, 0 `user_id`, **`k >= 5`** floor across DB/REST/MCP/manifest, `1..50` options ceiling, unattributable `soc.poll.voted` envelope, 0 admin override); `#6` DB `CHECK (NOT requires_ack OR kind = 'announcement')` + `P4.4` `soc.ack_reminder` `{24,72,168}h` wakeups; `#7` idempotent CTE `ON CONFLICT DO NOTHING RETURNING`; `#8` `comms_social_runtime` has 0 PG grants on `crm.*` (read-only `social.activity_stream_entries`); mandatory digest/quiet-hours bypass for `is_mandatory_immediate = true`.
5. **WORM Audit & Crash-Safe Reverb (`:8081`):** Monthly partitioned `audit.sys_audit_log` WITHOUT `DEFAULT` + `REVOKE` + `42501` triggers + zero-gap `(tx_id, seq) < pg_snapshot_xmin()` + async RFC 6962 Ed25519 Merkle roots + `COPY FORMAT json` cold archive. Custom `ChannelNamer` embeds `{account_hex}` on 100% of Reverb channels; explicit `/broadcasting/user-auth` (`pusher:signin`) required before protected subscriptions; `v{acl_version}` rotation serialized via `FOR SHARE` vs `lockForNoKeyUpdate()` + `acl_version` late-intent fence prior to external Reverb POST; `UsersTerminateController` instant drop (`<= 5s`); pre-ACK intents transition expired `submitting -> uncertain` cleanly.
6. **Zero IO in TX (`W4`), `S21`, Outbound Webhooks & 6-Phase Erasure:** Zero HTTP/Reverb/S3/ClamAV I/O inside `DB::transaction()`; `packman.schema.auto_load_migrations = false` (`0` vendor paths in `Migrator::paths()`); governed host `comms.webhook_{subscriptions,deliveries,dlq}` (`ENABLE + FORCE RLS`, `/api/v1/webhooks/*`, qualified in `P6.6` against a contract-verified test double of `ai.proxyma.deliver_webhook` with live cross-cell `comms -> ai` delivery + SSRF block + replay verified in `P7.7` Proof #9 after `P7.1`); fail-closed 6-phase 152-ФЗ erasure honoring Vaulter `HTTP 423 Locked` (402-ФЗ Art. 29), `Posts::erase()` (redacting current body + historical revisions), KnowKit consumer contract + outage/retry path in `P6.6` (with live successful KnowKit vector purge E2E receipt in `P7.7` after `P7.6`), per-cell receipts (`accepted | completed | legally_held`), signed JCS receipt, and 3-year RKN `#179` cert.

---

## 3. Task Execution DAG (`P6.1 .. P6.6`, `parallel = 1`)

```mermaid
flowchart LR
    P37["P3.8 + P0.6 (Prereqs)"] --> P61["P6.1: Chatom 3 Spaces & Vaulter Pointers"]
    P37 --> P64["P6.4: WORM Audit & Merkle Roots"]
    P44["P4.4: WakeupDriver (soc.ack_reminder)"] --> P63["P6.3: CompanyFeed, SocKit RLS & Polls"]
    P61 --> P62["P6.2: EntityDiscussions, ACL & Whisper"]
    P61 --> P63
    P61 --> P65["P6.5: Notifications & Reverb WS Intents"]
    P62 --> P65
    P63 --> P65
    P64 --> P65
    P62 --> P66["P6.6: Tariff Gate, Outbound Webhooks & 6-Phase Erasure"]
    P63 --> P66
    P65 --> P66
```

| Task ID | Task Card | Concrete Dependencies | Executor | Independent Reviewer (`executor != reviewer`) | Core Deliverable |
|---|---|---|---|---|---|
| **`P6.1`** | [P6.1-chatom-three-spaces-messenger-and-vaulter-pointers.md](./P6.1-chatom-three-spaces-messenger-and-vaulter-pointers.md) | `P3.8, P0.6` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-high` | `Chatom 1.0.0` 3 static spaces (`chatom_{msg,ent,omni}_*`), `comms.msg_*` RLS, holding DM guard, Vaulter pointer attachments & ClamAV |
| **`P6.2`** | [P6.2-entity-discussions-acl-sync-and-whisper-barrier.md](./P6.2-entity-discussions-acl-sync-and-whisper-barrier.md) | `P6.1` | `agy · gemini-4-hydrogen-xhigh` | `codex -s read-only · gpt-6.2-astra · effort=high` | `msg_entity_channels` lazy PG 19 `ON CONFLICT DO SELECT`, 3-tier ACL sync, sparse subs, anti-disclosure `@mentions`, 4-layer whisper barrier |
| **`P6.3`** | [P6.3-company-feed-sockit-gate-requires-ack-and-anon-polls.md](./P6.3-company-feed-sockit-gate-requires-ack-and-anon-polls.md) | `P6.1, P4.4` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | Binary `SocKit` G1–G6 gate (`rls_mode='enforced'` + `ENABLE+FORCE RLS` on `sck_*` / `ChatomFeed` fallback), `soc.ack_reminder` `{24,72,168}h`, `#5` (`k>=5`, `1..50` opts)/`#6`/`#7`/`#8`, `search_feed_ids_v1()` (`rank numeric`) |
| **`P6.4`** | [P6.4-events-audit-worm-partitioned-log-and-merkle-roots.md](./P6.4-events-audit-worm-partitioned-log-and-merkle-roots.md) | `P3.8` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-xhigh` | Monthly WORM `audit.sys_audit_log` (NO `DEFAULT`, `42501`), zero-gap `pg_snapshot_xmin()`, RFC 6962 Ed25519 Merkle, `COPY json` S3, 64-shard NATS seam |
| **`P6.5`** | [P6.5-notifications-and-laravel-reverb-tenant-ws-intents.md](./P6.5-notifications-and-laravel-reverb-tenant-ws-intents.md) | `P6.1, P6.2, P6.3, P6.4` | `agy · gemini-4-hydrogen-high` | `codex -s read-only · gpt-6.2-astra · effort=high` | Reverb `:8081` (`compose.prod.yaml`) + Redis 7 + `ext-uv`, `/broadcasting/user-auth` (`pusher:signin`), tenant `ChannelNamer`, `acl_version` late-intent fence, `UsersTerminateController`, pre-ACK intents |
| **`P6.6`** | [P6.6-comms-tariff-gating-6phase-gdpr-erasure-and-contracts.md](./P6.6-comms-tariff-gating-6phase-gdpr-erasure-and-contracts.md) | `P6.2, P6.3, P6.5` | `codex · gpt-6.2-sol · effort=high` | `agy (:ro git archive) · gemini-4-neon-xhigh` | `TariffGatedActionAuthorizer`, `comms.webhook_*` outbound webhooks, 6-phase 152-ФЗ/402-ФЗ erasure (`423` hold + KnowKit consumer contract/outage path + RKN `#179`), frozen OpenAPI/Wire/AsyncAPI + 30 MCP tools |

---

## 4. Executable Phase 06 Exit Gate

```bash
set -euo pipefail
: "${FLEXCRM_BASE_SHA:?FLEXCRM_BASE_SHA must be set from storage/hybrid/flexcrm/preflight-baseline.json}"
TEST_RUN_ID="p6_exit_$(date +%s)"
OUT="storage/hybrid/flexcrm/P6"
mkdir -p "$OUT"/{db,isolation,contracts-base}

php tools/bin/fetch-private --check
php tools/bin/workspace check
php tools/bin/contracts check
php tools/bin/contracts export --check

BASE_CONTRACTS_DIR="$(mktemp -d)"
trap 'rm -rf "$BASE_CONTRACTS_DIR"' EXIT
tools/bin/extract-contracts-baseline --baseline=storage/hybrid/flexcrm/preflight-baseline.json --out="$BASE_CONTRACTS_DIR"
php tools/bin/contracts compat --base-dir="$BASE_CONTRACTS_DIR" --out="$OUT/contracts-compat.json"
jq -e '(has("base") | not) and (.note == null) and (.base_operations > 0) and (.compared_operations > 0) and (.base_events > 0) and (.compared_events > 0) and (.breaking == 0) and (.errors == 0)' "$OUT/contracts-compat.json"

php tools/bin/contracts doubles --owner=comms
(cd tools/deptrac && ../vendor/bin/deptrac analyse --config-file=layers.yaml --no-progress && ../vendor/bin/deptrac analyse --config-file=modules-comms.yaml --no-progress)
php tools/tests/static-arch/run.php
php tools/bin/isolation comms --out="$OUT/isolation"
php tools/tests/isolation-gate.php "$OUT/isolation/comms.json"

TEST_RUN_ID="$TEST_RUN_ID" DB_TEST_OUT="$OUT/db" tools/bin/db catalog --cell=comms --out="$OUT/db/catalog.json"
test -s "$OUT/db/catalog.json"
TEST_RUN_ID="$TEST_RUN_ID" DB_TEST_OUT="$OUT/db" tools/bin/db verify --cell=comms --catalog="$OUT/db/catalog.json"
TEST_RUN_ID="$TEST_RUN_ID" tools/bin/db matrix --cell=comms
TEST_RUN_ID="${TEST_RUN_ID}_suite" tools/bin/suite --cell=comms --out="$OUT/suite.json"
jq -e '.skipped == 0 and .failed == 0 and .passed > 0' "$OUT/suite.json"
```

### Definition of Done (Phase 06)
- All 6 task cards (`P6.1..P6.6`) reach `APPROVED` by their independent reviewer (`executor != reviewer`) on immutable `CANDIDATE_SHA` (`--ff-only`, zero `amend`).
- Direct PDO tests under `comms_social_runtime` (`NOBYPASSRLS`) verify zero cross-company/cross-account leaks, `sck_*` passes `sockit:doctor` under `rls_mode='enforced'` (`ENABLE + FORCE RLS`), `#5–#8`, 4-layer whisper barrier (`23514`), 0-byte `v{acl_version}` rotation + late-intent fence, `/broadcasting/user-auth` (`pusher:signin`), `submitting -> uncertain` crash recovery, WORM `42501` + Merkle tamper detection, governed `comms.webhook_*` delivery, and 6-phase erasure with Vaulter `423 Locked` + KnowKit consumer contract & outage/retry path (live KnowKit vector purge E2E receipt verified in `P7.7`).
- Frozen `contracts/comms/` and all 30 canonical boundary-free MCP tools (`comms.*`, `soc.*`, `ntf.*`, `audit.*`) are ready for `P7.2`.
