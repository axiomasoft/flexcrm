# Flow Slice 04: Dual-Contour Outbox, Reverb Fan-Out, Entity Discussions, Company Feed, WORM Audit & Erasure (`E2E-10` .. `E2E-12`)

> **Parent Hub:** [S02 E2E Flows Hub](../S02-e2e-flows-and-provisioning-scenarios.md)
> **Related Specs:** [DDL 05 Comms, Social & Audit](../ddl/05-comms-social-audit.md) · [Contracts 05 Comms/Social/Reverb/Audit](../contracts/05-comms-social-reverb-audit.md) · [Safety 02 Domain Invariants](../safety/02-domain-security-and-ai-invariants.md) · [Safety 04 Anti-Decay CI](../safety/04-anti-decay-ci-and-laravel-runtime.md)
> **Cells Involved:** `apps/comms-social` (`Messenger`, `EntityDiscussions`, `CompanyFeed`, `EventsAudit`, `Notifications`, Laravel Reverb `:8081`), `apps/crm-core`, `apps/office-files`, `apps/ai-gateway`.

---

## 1. `E2E-10`: Dual-Contour Outbox, Dirty-Set `ZMPOP` & Crash-Safe Reverb Fan-Out

At `N = 5,000` tenant DBs, naive 1-second polling burns 20,000 QPS. FlexCRM routes all intra-account (`acc_<hex>.integration`) and cross-plane (`flexcrm_control.integration`) events through a **sharded Redis 7 Dirty-Account ZSET** paired with `FencedConsumer` and crash-safe pre-ACK Reverb intent persistence (`UNIQUE(source_event_id, recipient_id)`).

```mermaid
sequenceDiagram
    autonumber
    participant Prod as Producer Cell (Tx1 in acc_hex)
    participant INT as acc_hex.integration (SECURITY DEFINER)
    participant ZSET as Redis 7 Dirty-Set ZSET (ZMPOP)
    participant Relay as OutboxRelay & FencedConsumer
    participant NTF as comms-social (Notifications + Audit)
    participant IW as IntentWorker (DEFAULT_LIMIT=1)
    participant REV as Laravel Reverb :8081 (ext-uv, Redis Scaling)

    Prod->>INT: Tx1: domain write + integration.publish_event_v1() [mandatory ordering_seq, producer_cell, routing_scope, actor_type, ordering_key, payload_sha256] -> carrier_outbox (tx_id xid8) -> COMMIT
    Prod--)ZSET: DB::afterCommit(): non-blocking 50ms ZADD NX outbox:dirty:shard_N {now, account_hex}
    Note over ZSET: ReconciliationSweeper (300s safety net, 16.7 QPS across 5k DBs) backfills any missed hints

    Relay->>ZSET: Lua ZMPOP (MAX_BATCH=50, MAX_SLICE_MS=1500, 30s inflight lease)
    Relay->>INT: Poll carrier_outbox WHERE tx_id < pg_snapshot_xmin(pg_current_snapshot()) FOR UPDATE SKIP LOCKED (limit 200) -> integration.appendevt() into daily events/deliveries (NO DEFAULT)
    Relay->>NTF: FencedConsumer leases delivery (lease_token) & validates envelope (ordering_seq, actor_type, payload_sha256)
    alt Out-of-order ordering_seq detected
        Relay->>INT: Defer delivery: out_of_order_deferrals++ (NEVER increments attempts!), Equal Jitter 0.25s..15s (DLQ only at >= 120 deferrals ~25-30m)
    else In-order delivery
        NTF->>NTF: Tx1 (ZERO network I/O): INSERT carrier_inbox + UPSERT audit.ntf_notifications (UNIQUE(source_event_id, recipient_id)) + INSERT audit.ntf_realtime_delivery_intents (UNIQUE(source_event_id, recipient_id), intent_acl_version, payload <= 8192B) + integration.ackdelivery(created_at, id, lease_token) -> COMMIT
    end

    Note over IW,REV: Post-ACK Crash-Safe Push with Live acl_version Fence (L3-12)
    IW->>NTF: TxA: Claim intent FOR UPDATE SKIP LOCKED -> verify live acl_version === intent_acl_version -> state=submitting, lease_token, lease_expires_at -> COMMIT
    alt Live acl_version rotated (> intent_acl_version) or subscription revoked
        IW->>NTF: TxA: Mark intent state=superseded_acl_rotated (ABORT stale v1 push — ZERO bytes sent to old channel!)
    else Current ACL generation matches
        IW->>REV: Outside TX: HTTP POST /apps/{appId}/events (FlexCrmChannelNamer channel, <= 8192B pointer/DTO)
        alt HTTP 200 OK
            IW->>NTF: TxB: UPDATE state=published, published_at=now() -> COMMIT
        else Worker OOM (PHP 8.6 exit 134) / Crash / Timeout while submitting
            Note over IW,NTF: Watchdog transitions expired submitting -> strictly state=uncertain (NEVER blind reset to pending!)
            Note over IW,NTF: Reconciler re-checks live acl_version before any retry (stale v1 -> superseded_acl_rotated, 0 bytes!); current intents retry idempotently (client dedupes by source_event_id); > 5m -> expired_stale
        end
    end
```

### Scaling, Backoff & Trigger Seam Targets (`E2E-10`)

- **Throughput & Latency:** Dirty-Set relay p95 **`< 500ms`** at 5,000 DBs (`~8` workers); scope announcements (`channel_broadcast`) push 10k online Reverb users in **`30–80ms`** (`< 2s` p95 including async 500-row Inbox batching).
- **Retry & MVCC Protection:** `FencedConsumer` uses `MAX_ATTEMPTS = 12` with **Equal Jitter `[B/2, B]`** (`base = 2s, cap = 3600s`, total DLQ window `34.1–68.2 min`); operator DLQ replay `integration.replay_dlq_v1()` capped at `<= 100`/call + audit entry. Leaf partitions of `integration.events`/`deliveries` use `fillfactor = 70`, `autovacuum_vacuum_scale_factor = 0.02`, `autovacuum_parallel_workers = 2`, daily drop `> 7d` via `DETACH PARTITION CONCURRENTLY`, and PG 19 `REPACK (CONCURRENTLY)` at `> 40%` bloat.
- **Reverb Circuit Breaker & Thundering Herd:** Opens after 5 consecutive 5xx/timeouts (Half-Open `15s`); client reconnect uses jittered exponential backoff (`1–30s`, `0–50%` jitter) + batched `POST /api/v1/comms/sync/bootstrap` + `GET /api/v1/notifications?unread_only=true&after_id=...`.
- **NATS JetStream Trigger Seam (Not MVP):** Activated per-account from `integration.consumer_diagnostics_v1()` at sustained `> 200–500 eps` or `oldest_pending_age_ms > 1000ms` for 15m -> 64 File-Storage R=3 streams (`FLEXCRM_EVT_S00..S63`, `FNV-1a` over `<account_hex>`).

---

## 2. `E2E-11`: Lazy Entity Discussion, 3-Tier ACL, `v{acl_version}` Rotation & 4-Layer Whisper Barrier

`apps/comms-social` runs 3 static `Chatom` spaces in schema `comms` (`MessengerSpace` `chatom_msg_*`, `EntityDiscussionsSpace` `chatom_ent_*` `withoutMembers()`, `OmnichannelSpace` `chatom_omni_*` `withoutMembers()`) with **0 `ALTER TABLE`** on vendor tables (`O1–O8`).

### 2.1 Race-Free Lazy Provisioning & 3-Tier Fast-Path ACL + 0-Byte `v{acl_version}` Rotation

```mermaid
sequenceDiagram
    autonumber
    participant Client as API / WS Client
    participant COMMS as apps/comms-social (EntityDiscussions)
    participant REDIS as Redis 7 (acl:u_ep / acl:e_ep / dec)
    participant CRM as apps/crm-core (ACL Authority)
    participant REV as Laravel Reverb :8081

    Note over Client,CRM: 1. 3-Tier Fast-Path ACL Check in Tx0 (Zero DB Locks)
    Client->>COMMS: POST /api/v1/comms/discussions/{entityType}/{entityId}/messages
    COMMS->>COMMS: L1: Verify signed X-Entity-Cap (45s TTL, role_epoch >= acl:u_ep, acl_ver >= local)
    alt L1 miss -> check L2 Redis Epoch Decision Cache
        COMMS->>REDIS: GET acl:dec:{cmp}:{uid}:{role}:{u_ep}:{etype}:{eid}:{e_ep} (EX 60 ALLOW / EX 10 DENY)
    end
    alt L2 miss -> L3 Wire RPC (<= 150ms deadline, fail-closed 503)
        COMMS->>CRM: POST /internal/v1/{crm|tasks|vaulter}/access/evaluate (active_role_id, check not archived -> 409 entity_archived)
        CRM-->>COMMS: allow + initial_subscribers[]
    end

    Note over COMMS: 2. Race-Free Lazy Channel Provisioning (0 Orphans under 5-way concurrent first comments)
    COMMS->>COMMS: Fast-path lock-free SELECT comms.msg_entity_channels
    alt Channel does not exist yet (Cold Path)
        COMMS->>COMMS: Tx1: pg_advisory_xact_lock(hashtextextended('comms:ent_ch:' || cmp || ':entity_discussions:' || etype || ':' || eid, 0))
        COMMS->>COMMS: Double-check SELECT -> winner calls EntityDiscussionsSpace::createChannel()
        COMMS->>COMMS: PG 19 INSERT INTO comms.msg_entity_channels ... ON CONFLICT (company_id, space_key, entity_type, entity_id) DO SELECT RETURNING id, chatom_channel_id, acl_version, (OLD.id IS NULL) AS created [useReadPdo: false]
        COMMS->>COMMS: Seed msg_entity_subscriptions + emit comms.entity_discussion.created
    end

    Note over COMMS,REV: 3. Message Send (FOR SHARE) vs Concurrent ACL Revoke (FOR NO KEY UPDATE + v{acl_version} Rotation + Late-Intent Fence)
    par Concurrent Message Send
        COMMS->>COMMS: Tx1: SELECT acl_version FROM msg_entity_channels WHERE id=$1 FOR SHARE -> write chatom_ent_messages + msg_search_index + msg_realtime_publish_intents (UNIQUE(source_event_id, recipient_id), intent_acl_version=acl_ver, reverb_channel=FlexCrmChannelNamer: private-chatom.tenant.{account_hex}.ent.{ch}.v{acl_ver}, metadata pointer only for sensitive threads) -> COMMIT
    and Concurrent Entity ACL Revoke (crm.deal.acl_changed / access.acl_revoked)
        COMMS->>COMMS: Tx1: UPDATE msg_entity_channels SET acl_version = acl_version + 1 WHERE ... (FOR NO KEY UPDATE) + mark revoked msg_entity_subscriptions.is_revoked=true -> COMMIT
        COMMS->>REDIS: afterCommit: INCR acl:e_ep:{etype}:{eid}
        COMMS->>REV: Emit comms.channel.rotated (0 message payload!) on old v1 + disposition=clear (distinct source_event_id) on private-acc.{account_hex}.user.{revoked_uid}
        Note over COMMS,REV: L3-12 Fence: IntentWorker checks live acl_version on BOTH pending AND uncertain intents before Reverb POST — any pre-revoke v1 intent is aborted (superseded_acl_rotated, 0 bytes sent to v1!). Authorized clients fetch message bodies via authenticated POST /api/v1/comms/sync/bootstrap re-checking live session/role/acl_version.
    end
```

- **Unified Channel Builder & Delivery Identity (`L3-31`):** `FlexCrmChannelNamer` is the sole builder for enqueue, authorization, rotation, and delivery: bare **`chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`** (`{space} ∈ {msg, ent, omni}`, wire `private-` / `presence-`). Both `msg_realtime_publish_intents` and `ntf_realtime_delivery_intents` enforce **`UNIQUE (source_event_id, recipient_id)`** (matching client deduplication on `source_event_id`; `clear`/rotation signals allocate distinct `source_event_id`s).
- **Late-Intent Fence Verification (`L3-12`):** Qualification holds a pre-revoke `v1` publish intent in `pending`/`uncertain`, rotates the entity channel to `v2`, resumes `IntentWorker`, and asserts **zero message content bytes** arrive on the already-open `v1` socket (even when the modified test client ignores `disposition='clear'`).
- **Anti-Disclosure `@mention` & Two-Phase FTS:** Async `MentionFanOutJob` batch-checks ACL; unauthorized `@user` is never granted CRM `OBSERVERS` access and receives 0 notifications (only author gets ephemeral `comms.mention.no_access_warning`). `comms.msg_search_index` runs Phase 1 RLS candidate fetch (`LIMIT K*4`, cap 200) -> Phase 2 live batch ACL check (`active_role_id`) **before** `ts_headline` (zero snippet/existence oracle).
- **L2 Holding DM Guard:** When `org.cross_company_dm_enabled = false`, `openCompanyDirect()` creates `company_direct` (`UUIDv5(NS_FLEXCRM_COMPANY_DM, "$cmp|min|max")`, strict L2 RLS); toggling `true -> false` freezes existing `holding_dm` (`is_frozen = true`).

### 2.2 4-Layer Omnichannel `internal_whisper` Egress Barrier (`L3-30`)

Internal team notes inside an external customer thread (`OmnichannelSpace`) are governed by **ONE canonical immutable discriminator `message_kind = 'internal_whisper'`** (closed enum: `'external_inbound' | 'external_reply' | 'template_reply' | 'internal_whisper'`), from which **`visibility = 'internal_only'`** and **`egress_eligible = false`** are deterministically derived everywhere (unknown or inconsistent combinations fail closed at enqueue with `422 validation_failed`). Zero bytes may ever reach TG/WA/Email/Outbound Webhooks/Webchat:

1. **Layer 1 (API & RBAC Separation):** Dedicated endpoints `POST /api/v1/comms/omnichannel/{bindingId}/reply` (`comms.omnichannel.reply` -> `message_kind = 'external_reply'`) vs `POST /api/v1/comms/omnichannel/{bindingId}/whisper` (`comms.omnichannel.whisper` -> `message_kind = 'internal_whisper'`) — never a shared boolean `private: true/false`.
2. **Layer 2 (Single Canonical Discriminator):** Immutable message metadata and `msg_search_index` store strictly `message_kind = 'internal_whisper'` with derived `visibility = 'internal_only'` and `egress_eligible = false` (zero alternate discriminator keys or mismatched visibility pairs permitted).
3. **Layer 3 (PG 19 Database Constraint):** `comms.msg_omnichannel_delivery_log` enforces `CONSTRAINT chk_msg_omni_log_no_whisper CHECK (message_kind IN ('external_inbound','external_reply','template_reply'))` — any attempt to queue `message_kind = 'internal_whisper'` raises SQLSTATE `23514`.
4. **Layer 4 (Relay, Webhook & Webchat Hard-Assert):** `OmnichannelOutboundRelay`, outbound customer webhook `FencedConsumer`, `Proxyma` egress, and Webchat gateway (`private-acc.{account_hex}.webchat.{session_id}`) hard-assert `message_kind !== 'internal_whisper' && visibility === 'external' && egress_eligible === true` (violation aborts with 0 bytes sent + P1 alert). The exact same golden whisper fixture is verified across SQL, `Proxyma`, outbound webhook, and Webchat delivery.
- **Provider Hardening:** WhatsApp pre-flights `now() < customer_service_window_expires_at - 10s` (`422 whatsapp_window_closed`; `131047`/`131026` -> `failed_permanent`; `131049` -> 24h pause; WA media fetched `< 5 min` via SSRF-pinned `Proxyma` -> S3 CAS + ClamAV `>= 1.5.5`); Telegram applies Redis Lua GCRA (`1/s` chat, `20/m` group, `30/s` global).

---

## 3. `E2E-12`: Company Feed `requires_ack`, Anonymous Poll, WORM Merkle Audit & 6-Phase Erasure

### 3.1 Governance `requires_ack` Announcement (`#6`, `#7`) & Digest Bypass

`CompanyFeed` runs behind `FeedPostStoragePort` (`SocKit` primary with host **`rls_mode = 'enforced'`** installing tenant `ENABLE + FORCE RLS` on both `social.sck_*` per upstream `P0.6` and all host `social.feed_*` tables; fallback driver `Infrastructure/ChatomFeed/` swaps cleanly with 0 API/schema changes).

1. **Publish (`POST /api/v1/feed/posts`):** Tx0 enforces `soc.post.publish_company` (on `active_role_id`) + `Tariffler` `soc.announcements.requires_ack` (Pro+, `exemptsSuperAdmin: false`). Safety `#6` rejects non-announcement `requires_ack` in Domain (`422`) AND PG `CHECK (NOT requires_ack OR kind = 'announcement')` (`23514`). Tx1 writes `feed_post_meta`, `feed_stream_entries` (0 read-after-write lag), `feed_announcement_targets` (dynamic HR lifecycle sync `<= 60s`), and emits `soc.post.published`.
2. **Mandatory Notification Bypass:** `Notifications` creates `audit.ntf_notifications` with `urgency = 'mandatory_immediate'`, `is_mandatory_immediate = true`, `coalescing_key = NULL` (enforced by PG `CHECK (NOT is_mandatory_immediate OR coalescing_key IS NULL)`). This **unconditionally bypasses** `digest_mode` (`hourly|daily|off`) and `quiet_hours_json`, emitting a single `channel_broadcast` Reverb intent (`private-acc.{account_hex}.company.{cid}`). WakeupDriver fires `soc.post.ack_reminder_due` (`tasks.sys_wakeups` `soc.ack_reminder`) on `{24, 72, 168}` hour schedules (`source_event_id = uuidv5(NS_ACK_REMINDER, post_id || ':rem:' || count)`).
3. **Idempotent Acknowledge (`#7`, `POST /api/v1/feed/posts/{id}/ack`):** Single-roundtrip CTE `INSERT INTO social.feed_announcements_ack ... ON CONFLICT (post_id, user_id) DO NOTHING RETURNING acknowledged_at, true AS newly_acknowledged` + conditional `UPDATE feed_announcement_targets` + `UNION ALL` fallback `SELECT`. Outbox `soc.post.acknowledged` and audit record fire strictly when `newly_acknowledged === true` (0 duplicate rows/events under 20-way PCNTL race).
4. **RLS-Safe Feed FTS:** `social.search_feed_ids_v1()` (`SECURITY DEFINER`, owned by narrow `SELECT`-only `social_search_definer`) uses GIN `search_vector` (`websearch_to_tsquery`), derives/intersects group & department memberships internally from `org_department_members` and `sck_group_members`, requires verified `flexcrm.account_id`, and returns `(post_id, rank numeric)` hydrated by `social_runtime` under `FORCE RLS`. Feed Page 1 returns 3 deterministic sections: `sticky_mandatory_ack` (`<= 20`) -> `sticky_pinned` (`<= 10`) -> keyset `items`. **Safety `#8`:** `social_runtime` has 0 grants on `crm.*`; Unified Activity Stream reads `social.activity_stream_entries` only.

### 3.2 Physically Split Technically Anonymous Polls (`#5`, Hard `k >= 5` Floor — `L3-28`, `L3-29`)

- **Physical Table Split (0 `user_id` on ballot rows):**
  1. `social.feed_poll_participation (poll_id, user_id, voted_bucket_at)` — records participation only, quantized to 1-hour bucket, **NO `option_id`**.
  2. `social.feed_poll_ballots (ballot_id UUIDv4 gen_random_uuid(), poll_id, option_id, ballot_token_hash, cast_bucket_at)` — UUIDv4 PK eliminates millisecond UUIDv7 timing correlation, **NO `user_id`**.
  3. `social.feed_poll_ephemeral_keys` — stores 256-bit secret ONLY when `allow_vote_change = true` (`HMAC-SHA256(secret, poll_id || ':' || user_id)`), **cryptographically shredded at `closes_at`** (`ciphertext = NULL`, `ballot_token_hash = NULL`).
  4. `social.feed_poll_public_votes` — non-anonymous polls only; `BEFORE INSERT OR UPDATE` trigger raises `23514` if `is_anonymous = true`.
- **Hard `k >= 5` Suppression Floor & Unattributable Event Envelope:** Storage (`CHECK (k_anonymity_min >= 5)`, option position `1..50`), REST, MCP, and `comms-social.service.json` enforce a strict floor of **`k >= 5`** (default `5`; any lower configuration rejected `422` and existing rows raised to `>= 5` before serving). While `total_voters < k_anonymity_min`, `GET /api/v1/polls/{id}/results` returns `results_suppressed: true, vote_count: null` **including for poll author, `company_owner`, exports, MCP, and Reverb (zero admin override; tested for 1–4 voters)**. Reverb tally updates coalesce every `30–60s` or `>= 3` votes after `k`. Anonymous `soc.poll.voted` emits an **unattributable Outbox envelope** (`actor_type = 'anonymous'`, `actor_id = null`, `active_role_id = null`, non-correlatable trace metadata) with zero `voter_id`/`option_id` linkage in events or `sys_audit_log`.

### 3.3 Zero-Gap `audit.sys_audit_log` + RFC 6962 Merkle-Sealing & 6-Phase GDPR/152-ФЗ Erasure

```mermaid
flowchart LR
    subgraph Audit["Zero-Gap WORM Audit & RFC 6962 Merkle Sealing"]
        W["Append-Only INSERT\naudit.sys_audit_log (monthly, NO DEFAULT)\nREVOKE UPD/DEL/TRUNC + 42501 trigger\nleaf_hash = SHA256(0x00 || JCS)\nZero raw PII (AuditRedactor)"]
        POLL["Zero-Gap Poll (SIEM & Sealer)\nWHERE (tx_id, seq) > cursor\nAND tx_id < pg_snapshot_xmin()\nORDER BY tx_id ASC, seq ASC"]
        SEAL["AuditMerkleSealer (60s / 10k rows)\nRFC 6962 Tree (0x01 || L || R)\nchain_hash + Ed25519 Signature\n-> audit.audit_merkle_roots / seals\n+ External CP Transparency Anchor"]
        ARCH["Cold Archive (>90/365/1825d)\nVerify final seal -> DETACH CONCURRENTLY\n-> PG 19 COPY JSON + zstd\n-> S3 Object Lock COMPLIANCE -> DROP"]
        W --> POLL --> SEAL --> ARCH
    end
```

#### Fail-Closed 6-Phase Subject Erasure Flow (`POST /internal/v1/comms/erase-subject-data`, `L3-32`)

All cross-cell erasure routes are generated from registered operation IDs and tracked via persisted per-cell receipts (`comms.msg_erasure_cell_receipts`: **`accepted | completed | legally_held`**) before issuing any RKN Order `#179` certificate:

| Phase | Operations & Registered Cross-Cell Wire Routes | Failure / 402-ФЗ Legal Hold & Terminal Receipt Handling |
|---|---|---|
| **1. Fail-Closed Preflight** | Verify all 3 `Chatom` Spaces (`chatom_*_space_state`), host `msg_*`, `office-files` `NodeDeletionGuard`, `knowkit/erasure/purge-subject`, and Reverb terminate API before modifying any row. | Any dependency unreachable -> `status = 'preflight_failed'`, HTTP **`503`**, **0 rows mutated**. |
| **2. Live Session & Cache Cut** | Call Reverb `UsersTerminateController::terminate_connections` (via `pusher:signin` user key), `INCR acl:u_ep:{subject_id}`, delete `prs:*` & `typ:*` keys. | Immediately severs active sockets (`<= 5s`). |
| **3. Attachments & 402-ФЗ Hold** | Wire RPC (outside TX) **`POST /internal/v1/office-files/nodes/request-erasure`** (and status check **`GET /internal/v1/office-files/nodes/erasure/{erasure_id}`**) for subject-owned attachments. | `202 Accepted` (async purge queued) records cell receipt **`accepted`** (waits for terminal `vaulter.erasure.completed` / `GET .../erasure/{erasure_id}` status check -> `completed`); `200 OK` records **`completed`**; **`423 legal_hold_active` (402-ФЗ Art. 29)** records **`legally_held`**, preserves accounting file intact in `held_artifacts[]`, and anonymizes uploader to `deleted_user_sentinel` (`00000000-0000-7000-8000-000000000001`). |
| **4. Resumable Message & Post Batches** | Process 500-row chunks with persisted `checkpoint` in `comms.msg_erasure_jobs`: `anonymize_business_context` (replace `(sender_type, sender_id)` with sentinel, preserve business thread) or `full_purge` (1:1 DM / external contact); `SocKit::Posts::erase()` atomically sets current `body = NULL` AND redacts historical `post_revisions` `body` & `media_refs` while keeping content-free audit metadata (`L1-17`). | Crash-safe resume from exact checkpoint without duplicating or skipping rows; `comms-social` records terminal cell receipt **`completed`**. |
| **5. Derived & AI/RAG Cleanup** | Purge/anonymize mentions, reactions, receipts, pins, hides, AI reply slots/changes, subscriptions, watermarks, `msg_search_index`, `ai.ai_pii_map` (`subject_erasure_hmac`), + Wire RPC **`POST /internal/v1/knowkit/erasure/purge-subject`** + Enterprise crypto-shredding of KMS `DEK_subject` (without breaking Merkle proofs!). | Tracks `ai-gateway` cell receipt (`accepted -> completed`); guarantees 0 residual PII in FTS, RAG vectors, or PII maps. |
| **6. Terminal Receipt Barrier & RKN `#179`** | **Terminal Gate:** Coordinator verifies ALL participating cells (`comms-social`, `office-files`, `ai-gateway`) hold terminal receipts (`completed` or `legally_held` — zero `accepted`/in-flight cells!). Only then commits append-only `comms.msg_erasure_receipts` (`outcome: completed \| completed_with_legal_holds`, `subject_hash = SHA-256(salt || id)`, 0 raw PII, RFC 8785 JCS + Ed25519 signature) + `audit.sys_erasure_certificates` (3-year retention per RKN Order `#179`). | Crash/restart tests at every phase boundary verify zero premature RKN `#179` certification while any cell purge remains `accepted`. |
