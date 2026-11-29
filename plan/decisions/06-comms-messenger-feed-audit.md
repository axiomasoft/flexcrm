# Architecture Decision Records — Comms, Messenger, Feed & Audit (`ADR-045` – `ADR-052`)

> **Scope:** Macro-cell `apps/comms-social` (`modules/comms-social/{Messenger,EntityDiscussions,CompanyFeed,EventsAudit,Notifications}`, schemas `comms`, `social`, `audit`) + shared transactional event backbone `packages/outbox` (`integration` schema) inside dedicated tenant DBs `acc_<hex>`.
> **Canonical Convergence Baseline:** PHP `^8.6` (Supervisor `autorestart` handles PHP 8.6 hard OOM exit `134`; `>=8.4 <8.7` in shared Axioma packages), Laravel `^13.44` (upgraded from `^13.8` baseline; `dont-discover: ["*"]`, `withEvents(discover: false)`, `lockForNoKeyUpdate()`), PostgreSQL 19.0 GA (`ext` schema: `pgvector`, `ltree`, `btree_gist`, `pg_trgm`; `default_toast_compression = 'lz4'`; `idle_in_transaction_session_timeout = '15s'`; `transaction_timeout = '30s'`; native `uuidv7()`, `ON CONFLICT DO SELECT`, `COPY FORMAT json`, leaf `REPACK (CONCURRENTLY)`, `xid8`/`pg_snapshot_xmin()`), Redis 7 (`AOF everysec`, `noeviction`, 100% TTL on ephemeral keys), Laravel Reverb (`:8081`, `ext-uv`, `minfds >= 65536`, explicit `/broadcasting/user-auth`), Zero-AGPL S3 (`If-None-Match: "*"`, strict `GC >= 217h > 168h + 48h`), ClamAV `>= 1.5.5`, Packman `0.1.2` (`auto_load_migrations = false`, `S21`), `SocKit` `rls_mode = 'enforced'` post-`P0.6`, zero cross-schema SQL FKs (`V3`), unified `comms_social_{owner,migrator,maintenance,runtime,worker}` roles + 6-GUC `TenantSqlTransaction`, Backend & API-first.
> **Related Plan Documents:** [System Architecture](../01-SYSTEM-ARCHITECTURE.md) · [Data & Tenancy](../02-DATA-AND-TENANCY-TOPOLOGY.md) · [Access & Tariffs](../03-ACCESS-TARIFFS-AND-ROLES.md) · [Comms, Feed, Events & Audit Domain](../domains/04-communications-feed-events-and-audit.md) · [Phase 06 Roadmap](../phases/phase-06-comms-messenger-feed-events-audit/PHASE.md) · [CRM, Tasks & Processes ADRs](05-crm-tasks-processes.md)

---

## Decision Index

| ADR | Topic | Primary Schemas | Safety / Platform Invariants | Target Phases |
|---|---|---|---|---|
| **[ADR-045](#adr-045-chatom-100-corporate-messenger-topology-3-static-prefixed-spaces-chatom_msg_-chatom_ent_-withoutmembers-chatom_omni_-withoutmembers-l2-holding-msg_-rls--vaulter-pointer-only-attachments)** | `Chatom 1.0.0` 3-Space Topology, L2 Holding `msg_*` RLS & `Vaulter` Pointers | `comms`, `files` | `O1–O8`, `S21`, `V1`, `V3`, ClamAV Fail-Closed | `P0.6`, `P6.1`–`P6.2`, `P6.6` |
| **[ADR-046](#adr-046-race-free-lazy-entity-discussions-commsmsg_entity_channels-pg-19-on-conflict-do-select-3-tier-fast-path-acl-sync-sparse-msg_entity_subscriptions--4-layer-internal_whisper-isolation-barrier)** | Lazy Entity Discussions, 3-Tier ACL, Sparse Subs & 4-Layer Whisper Barrier | `comms` | `I-4`, `I-6`, `H2`, `H3`, Dual-Narrowing AI | `P6.1`–`P6.3`, `P6.6`, `P7.4` |
| **[ADR-047](#adr-047-canonical-mvp-realtime-engine--laravel-reverb-8081-redis-7-scaling-tenant-prefixed-channel-naming-via-custom-channelnamer-0-byte-vacl_version-rotation-usersterminatecontroller-instant-drop-on-role-switchrevoke--centrifugo-69-trigger-seam)** | Laravel Reverb (`:8081`), `ChannelNamer`, 0-Byte `v{acl_version}` & Centrifugo Seam | `comms`, `audit` | `<= 5s` 0-Byte Revoke, OOM `134`, Redis TTL | `P6.1`, `P6.5`–`P6.6`, `P7.6` |
| **[ADR-048](#adr-048-sockit-binary-gono-go-decision-gate-g1g6-behind-companyfeedstoreport--chatomfeed-fallback-with-post-p06-rls_modeenforced-on-socialsck_-and-host-socialfeed_)** | `SocKit` G1–G6 Gate, `ChatomFeed` Fallback & Post-`P0.6` `rls_mode='enforced'` | `social` | `O1–O8`, `S21`, `V3`, `V5` Capability-Versioned RLS | `P0.6`, `P6.3`, `P6.6` |
| **[ADR-049](#adr-049-hybrid-company-feed-read-model-feed_stream_entries-security-definer-socialsearch_feed_ids_v1-requires_ack-check-6-upsert-7-applicable_to_new_hires-mandatory-digest-bypass--physically-split-anonymous-polls-5-k--5-zero-admin-override)** | Hybrid Feed + `search_feed_ids_v1()`, `requires_ack` (`#6`/`#7`) & Split Polls (`#5`) | `social`, `audit` | `#5`, `#6`, `#7`, Mandatory Digest Bypass | `P6.3`–`P6.4`, `P6.6`, `P7.4` |
| **[ADR-050](#adr-050-immutable-append-only-auditsys_audit_log-monthly-range-partitions-without-default-worm-trigger-zero-gap-tx_id-seq--pg_snapshot_xmin-pg-19-copy-format-json--worm-s3-async-rfc-6962-merkle--ed25519-3-layer-152-фз-erasure)** | Immutable `sys_audit_log`, Zero-Gap `xid8`, `COPY json`, RFC 6962 Merkle & 152-ФЗ | `audit` | `DB-11`, `42501` WORM, RKN `#179`, Zero-PII | `P6.4`, `P6.6`, `P10.2` |
| **[ADR-051](#adr-051-crash-safe-notifications--reverb-fan-out-intents-uniquesource_event_id-recipient_id-submitting--uncertain-lease-fsm-read-only-activity_stream_entries-preserving-8)** | Crash-Safe Reverb Intents (`submitting → uncertain`), Outbox & `#8` Activity Stream | `audit`, `comms`, `social`, `integration` | `#8`, `I-4`, `I-6`, `S06/S07/S09`, 64-Shard NATS | `P1.4`, `P6.4`–`P6.6` |
| **[ADR-052](#adr-052-6-phase-fail-closed-gdpr--152-фз-subject-erasure-orchestrator-required_spaces-parity-postserase-bodynull-graceful-handling-of-vaulter-402-фз-http-423-locked--knowkit-vector-purge)** | 6-Phase Fail-Closed GDPR / 152-ФЗ Erasure, 402-ФЗ `423 Locked` & KnowKit Purge | `comms`, `social`, `audit`, `files`, `ai_knk` | 152-ФЗ, 402-ФЗ Art. 29, RKN `#179`, JCS Receipt | `P0.4`, `P0.6`, `P5.4`, `P6.2`–`P6.3`, `P6.6`, `P7.3`, `P10.2` |

---

## Realtime 0-Byte Revocation & Crash-Safe Intent Lifecycle (`ADR-047`, `ADR-051`)

```mermaid
stateDiagram-v2
    [*] --> pending: "Pre-ACK TX writes intent (UNIQUE source_event_id, recipient_id)"
    pending --> submitting: "Worker claims lease_token (before HTTP I/O)"
    submitting --> published: "Reverb HTTP 200 OK (after live acl_version fence)"
    submitting --> superseded_acl_rotated: "Stale acl_version detected before HTTP POST (0 bytes sent)"
    submitting --> uncertain: "Worker crash / OOM exit 134 / lease expired"
    uncertain --> published: "Idempotent reconcile (acl_version current, client dedupes by source_event_id)"
    uncertain --> superseded_acl_rotated: "Channel rotated before retry (0 bytes sent)"
    uncertain --> expired_stale: "TTL > 5m (durable Inbox preserved)"
    pending --> expired_stale: "Circuit open / TTL > 5m"
    uncertain --> dead_letter: "Unrecoverable contract error"
```

---

## ADR-045: `Chatom` `1.0.0` Corporate Messenger Topology: 3 Static Prefixed Spaces (`chatom_msg_*`, `chatom_ent_*` `withoutMembers()`, `chatom_omni_*` `withoutMembers()`), L2 Holding `msg_*` RLS & `Vaulter` Pointer-Only Attachments

### Status
Accepted — Frozen for Phase 00 (`P0.6`) & Phase 06 (`P6.1`, `P6.2`, `P6.6`).

### Context
Corporate internal messaging (DMs, group/team rooms), high-cardinality entity discussions (500k+ deals, tasks, and documents with dynamic RBAC/ABAC), and external omnichannel threads (Telegram, WhatsApp, email, webchat) have conflicting membership cardinality, autovacuum churn, and security boundaries. Creating one Chatom Space per L2 company breaks `config:cache` and multiplies `pg_class` by `N × 20`, while a single shared `chatom_*` set mixes untrusted external threads with internal DMs. Critically, real-code inspection proved `Chatom`'s `TenantContext` isolates only cache/locks/WS/jobs — it provides zero SQL `tenant_id` column.

### Decision
1. **3 Static Prefixed Spaces in PG Schema `comms` (36 Vendor `chatom_*` Tables, Zero `ALTER` per `O1–O8`):**
   - Registered statically via FQCN array in `config/chatom.php` (`config:cache`-safe, `id_strategy = uuid7`, `route.endpoints = ['presence','typing','search']`, dedicated PG connection `search_path = comms`, `packman.schema.auto_load_migrations = false` via `StepMigration` host wrappers):
     1. **`MessengerSpace`** (`messenger`, prefix `chatom_msg_*`): default membership enabled (reactions, pins, threads, polls, attachments, webhooks). Tracks unread counts via Mattermost-style sequence deltas (`last_message_seq - last_read_seq` & `last_root_message_seq - last_read_root_seq` in `comms.msg_member_watermarks` + sparse `comms.msg_thread_subscriptions`) — **1× write amplification** per message vs $O(N)$ per-recipient fan-out.
     2. **`EntityDiscussionsSpace`** (`entity_discussions`, prefix `chatom_ent_*`, `->withoutMembers()`): omits `chatom_ent_members`, polls, and webhooks; delegates ACL to source domains and unread badges to sparse `comms.msg_entity_subscriptions`.
     3. **`OmnichannelSpace`** (`omnichannel`, prefix `chatom_omni_*`, `->withoutMembers()`): strictly separates external customer threads; omits members, polls, and webhooks.
2. **L2 Holding Isolation via Host `comms.msg_*` `ENABLE + FORCE RLS`:**
   - All host queries `INNER JOIN` / `EXISTS` against `comms.msg_channel_scopes` (`visibility_scope IN ('company_dm','company_public','company_private','holding_dm','holding_shared')`) and `comms.msg_channel_company_grants` under non-superuser `comms_social_runtime` (`NOBYPASSRLS`) with InitPlan 6-GUC predicates + custom `ChannelPolicy`.
   - **`openDirect` Holding Policy:** When `org.cross_company_dm_enabled = true`, native UUIDv5 `openDirect($uA, $uB)` creates `visibility_scope = 'holding_dm'` (`company_id = NULL`, `is_cross_company = true`). When `false`, host `openCompanyDirect($cmp, $uA, $uB)` creates custom type `company_direct` keyed by `UUIDv5(NS_FLEXCRM_COMPANY_DM, "$cmp|min|max")` (`visibility_scope = 'company_dm'`, strict L2 RLS); toggling `true → false` freezes existing `holding_dm` (`is_frozen = true`).
3. **`Vaulter` Pointer-Only Attachments & 5-Stage Fail-Closed Media/Voice Pipeline:**
   - `chatom_*_attachments` stores lightweight Vaulter/CAS pointers — never binary blobs or eternal presigned S3 URLs.
   - 5-stage pipeline: (1) Tx0 pre-flight (`ChannelPolicy`, Tariffler `comms.voice_messages.enabled` Pro+, Vaulter `storage.bytes` quota, magic bytes, caps `<= 100 MB` files / `<= 25 MB` voice); (2) stream to Zero-AGPL S3 CAS (`cas/{acc_hex}/{sha256[0:2]}/{sha256}`, `If-None-Match: "*"`, dedup on `412` only if prior scan is `clean` on current AV defs, `GC > PITR + 48h`); (3) fail-closed **ClamAV `>= 1.5.5`** `zINSTREAM` (any response `!= stream: OK`, including non-NUL `COMMAND READ TIMED OUT\n` or `ECANCELED`, blocks: `FOUND` → quarantine + audit, scanner error → `503 malware_scan_unavailable`); (4) worker-only `ffprobe` (strictly 1 audio stream, `0.2s–300.0s`) + `ffmpeg` 8 kHz mono → 64 normalized waveform peaks `[0..100]`; (5) authorized `GET /api/v1/comms/attachments/{id}` (HTTP Range `206`, `ChannelPolicy` + RLS + `clean`) serving Nginx `X-Accel-Redirect: /_internal_files/{s3_cas_key}` (`internal;`, `nosniff`, `Cache-Control: private, no-store`).
4. **Two-Phase ACL-Safe FTS Sidecar (`comms.msg_search_index`) & Host AI-Slot Retention Pruner:**
   - `comms.msg_search_index` (`ENABLE + FORCE RLS`, `tsv_ru_en` STORED GIN + `body_normalized gin_trgm_ops` GIN, strictly `websearch_to_tsquery`) executes Phase 1 RLS-bounded candidate fetch (`LIMIT K * 4`, cap 200) followed by Phase 2 online batch ACL re-filter under `active_role_id` **before** generating `ts_headline` (eliminates existence/snippet oracles; MCP applies 152-ФЗ PII masking).
   - Host `Chatom\Retention\Contracts\RetentionPruner` (registered via `PluginRegistrar::prunerDefinition()`) prunes committed `agent_reply_changes` BEFORE `agent_reply_slots` (`state = 'committed' AND updated_at < cutoff`, 1,000/batch + 100 ms sleep) + PG 19 `REPACK (CONCURRENTLY)` at `> 30%` bloat.

### Real-Code Verification / Constraints
Direct source verification of `~/projects/packages/chatom` uncovered **6 hard code facts** frozen here:
1. **PHP 8.6 Blocker (`P0.6`):** `packages/core/composer.json:26` pins `"php": ">=8.4 <8.6"` — blocks installation on PHP 8.6 until bumped to `>=8.4 <8.7` (with Packman `0.1.2`, exact `"1.0.0"`).
2. **Exact Tenancy Interface:** Real SPI is `Chatom\Spaces\Contracts\TenantContext` (NOT `Chatom\Tenancy\TenantContext`).
3. **Space Membership API:** `Space` defaults `$hasMembers = true` and exposes `members(string $model)` and `withoutMembers()` — there is **NO `withMembers()` method**.
4. **Channel Types:** `ChannelTypeDefinition::fromReader()` has NO `'preset'` key; `ChannelTypePresets` defines only `messaging | direct | team | support` → register custom types (`company_direct`, `group_dm`, `team_public`, `team_private`, `entity_bound`, `omnichannel`, `announcement`) via full definitions or `PluginRegistrar::channelType()`.
5. **AI Reply Slot Schema:** Real `CreateAgentReplySlots` / `CreateAgentReplyChanges` use `state IN ('pending','committed')`, `updated_at` (NO `status`/`finalized_at`), `content json` (NOT `delta`), and `slot_id FK ON DELETE RESTRICT`.
6. **Native Sequence & Sender:** `CreateMessages` already provides `position` (`UNIQUE(channel_id, position)`) and composite `(sender_type, sender_id)`.
- Mandatory tests: `R08 T-06`, `T-07`, `T-08`.

### Rejected Alternatives
- Space-per-company (breaks `config:cache`, explodes `pg_class`).
- Single shared `chatom_*` tables (bloat + external/internal security mixing).
- Compounding `actor_id` as `"{company_id}:{user_id}"` (breaks cross-company `@mentions`, presence, and GDPR).
- Zulip $O(N)$ `UserMessage` rows; eternal presigned S3 URLs; running `ffmpeg` in PHP-FPM; fail-open AV; direct `ALTER` on `chatom_*_messages` (`O1–O8`).

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`Messenger`, `EntityDiscussions`, schema `comms`), `apps/office-files` (`Vaulter` quota/CAS), upstream `chatom`.
- **Phases:** `P0.6`, `P6.1`, `P6.2`, `P6.6`.

---

## ADR-046: Race-Free Lazy Entity Discussions (`comms.msg_entity_channels`, PG 19 `ON CONFLICT DO SELECT`), 3-Tier Fast-Path ACL Sync, Sparse `msg_entity_subscriptions` & 4-Layer `internal_whisper` Isolation Barrier

### Status
Accepted — Frozen for Phase 06 (`P6.1`, `P6.2`, `P6.3`, `P6.6`).

### Context
Eagerly creating discussion channels for 500k CRM/task/file records wastes storage and slows writes; naive lazy creation (`createChannel()` then `ON CONFLICT DO NOTHING`) creates $N-1$ orphaned `chatom_ent_channels` rows on concurrent first comments; scanning 50k accessible deals to compute unread badges breaches `< 50 ms` SLO; auto-adding `@mentioned` users to observers leaks confidential CRM records (Bitrix24 flaw); and single-endpoint boolean `private: true/false` flags (Chatwoot/Intercom) risk leaking internal operator whispers to external WhatsApp/Telegram/webchat customers.

### Decision
1. **5-Step Race-Free Lazy Provisioning (`comms.msg_entity_channels`):**
   - Canonical union `entity_type CHECK IN ('task','deal','request','lead','company','contact','document','post','ticket','work_order','vertical_record')` (`work_order` explicitly included per `L2-33`; `document` owns whole-document chat; `vaulter-editor-pro` `v_document_comment_anchors` owns inline CRDT range comments).
   - **(1) Tx0 (`DB::transactionLevel() === 0`, `I-4`):** Authorize via 3-tier `CrmEntityChannelPolicy`, fetch initial subscribers, reject archived entities (`409 entity_archived`).
   - **(2) Fast-Path `SELECT`:** Lock-free index-only hit on `(company_id, entity_type, entity_id) INCLUDE (chatom_channel_id, acl_version, status, last_message_seq)`.
   - **(3) Cold-Path Tx1 Advisory Lock:** `SELECT pg_advisory_xact_lock(hashtextextended('comms:ent_ch:' || $cmp || ':entity_discussions:' || $etype || ':' || $eid, 0))` (64-bit collision prob $2.71\times 10^{-12}$ at $K=10^4$, PgBouncer-safe `I-6`).
   - **(4) Double-Check + PG 19 `ON CONFLICT DO SELECT`:** Re-read `SELECT`; only the winner calls `EntityDiscussionsSpace::createChannel()` and runs PG 19 `INSERT INTO comms.msg_entity_channels ... ON CONFLICT (company_id, space_key, entity_type, entity_id) DO SELECT RETURNING id, chatom_channel_id, acl_version, (OLD.id IS NULL) AS created` (`DB::selectOne(..., useReadPdo: false)`).
   - **(5) Idempotent Seed & Outbox:** Populate initial `comms.msg_entity_subscriptions` + emit `comms.entity_discussion.created`. Zero orphan channels, zero SQLSTATE `23505`.
2. **3-Tier Fast-Path ACL Sync (`CrmEntityChannelPolicy`):**
   - **L1:** Signed `X-Entity-Cap` token (TTL `45s`, Ed25519/HMAC) validated against `token.role_epoch >= redis(acl:u_ep:{uid})` and `token.acl_ver >= local(acl_version)`.
   - **L2:** Redis 7 Epoch-Scoped Decision Cache `acl:dec:{cmp}:{uid}:{role}:{u_ep}:{etype}:{eid}:{e_ep}` (`EX 60` ALLOW / `EX 10` DENY) — one `INCR acl:u_ep:{uid}` O(1)-invalidates 500k cached decisions.
   - **L3:** WireClient RPC `POST /internal/v1/{crm|tasks|vaulter}/access/evaluate` in Tx0 (`FlexCrm-Deadline-Remaining-Ms <= 150ms`, fail-closed `503 acl_authority_unavailable`).
3. **Sparse `comms.msg_entity_subscriptions` & Anti-Disclosure `@mentions`:**
   - Only active participants (~150 typical, p99 ~500 rows/user) exist in `msg_entity_subscriptions`. Covering partial index `idx_msg_entity_subs_unread_badge ON (company_id, user_id) INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level) WHERE is_following = true AND is_revoked = false` computes unread badges in 8–15 PG pages (`< 50 ms` SLO), cross-checked via Redis `ent_sub_visible:{uid}:{role}:{u_ep}` (`EX 60`).
   - Async `MentionFanOutJob` batch-checks ACL: unauthorized `@user` is **never** granted access, **never** subscribed, and receives 0 notifications; only the author receives ephemeral `comms.mention.no_access_warning`.
4. **4-Layer Omnichannel `internal_whisper` Isolation Barrier (`L3-30`) + Egress Hardening:**
   - **Layer 1 (Separate Endpoints & Permissions):** `POST /api/v1/comms/omnichannel/{bindingId}/reply` (`comms.omnichannel.reply`) vs `POST /api/v1/comms/omnichannel/{bindingId}/whisper` (`comms.omnichannel.whisper`) — mirrored as distinct MCP tools `comms.send_omnichannel_reply` vs `comms.post_omnichannel_whisper`.
   - **Layer 2 (Single Canonical Immutable Discriminator `message_kind = 'internal_whisper'`):** Replace all divergent `content.kind`/`visibility` flags with **ONE canonical discriminator `message_kind = 'internal_whisper'`** from which `visibility = 'internal_only'` and `egress_eligible = false` are deterministically derived at enqueue time (rejecting unknown or inconsistent combinations everywhere).
   - **Layer 3 (PG 19 Database Hard CHECK):** `comms.msg_omnichannel_delivery_log` (installed after `comms.msg_omnichannel_bindings` with company-qualified FK, `L2-33`) enforces `CONSTRAINT chk_msg_omni_log_no_whisper CHECK (message_kind IN ('external_inbound','external_reply','template_reply'))` — rejects any `message_kind = 'internal_whisper'` row with SQLSTATE `23514`.
   - **Layer 4 (Egress & Webchat Hard-Assert):** `OmnichannelOutboundRelay`, Proxyma egress, outbound webhooks (`/api/v1/webhooks/*`), and Webchat gateway (`private-acc.{acc}.webchat.{session_id}`, never subscribed to `OmnichannelSpace`) hard-assert `message_kind !== 'internal_whisper'` and `egress_eligible === true` (0 bytes egress + P1 alert; golden whisper fixture tested across SQL, Proxyma, webhook, and webchat).
   - Egress & ingress guardrails: Queue-First webhooks (`< 200ms` `200 OK`, Standard Webhooks HMAC-SHA256 `v1,`), WA 24h window pre-flight (`now() < expires - 10s`; `< 5 min` WA media fetch via Proxyma → S3 CAS + ClamAV), TG Redis Lua GCRA (`1/s` chat, `20/min` group, `30/s` global), SSRF/DNS-rebinding defense (HTTPS only, IPv4-mapped IPv6 `::ffff:0:0/96` & NAT64 `64:ff9b::/96` extraction, block RFC1918/IMDS/CGNAT `100.64.0.0/10`/Azure `168.63.129.16`/ULA `fc00::/7`, pin IP via `CURLOPT_RESOLVE`, `CURLOPT_FOLLOWLOCATION = false`).
   - **AI Dual-Narrowing (`AudienceVisibleFloor`):** Group/entity AI triggers intersect `ACL(User, active_role) ∩ ACL(Bot) ∩ AudienceVisibleFloor` strictly *before* RAG retrieval; pre-publish citation gate aborts the entire slot on any violation (never publishes redacted prose).

### Real-Code Verification / Constraints
- Direct inspection of `~/projects/packages/chatom` (`BroadcastPrivacy.php:60-68`) confirmed user-targeted broadcasts are rejected on `withoutMembers()` spaces — therefore host `comms.msg_realtime_publish_intents` dispatches all user-targeted `clear` and `@mention` warning pushes for `EntityDiscussionsSpace` & `OmnichannelSpace`.
- Verified `KnowKitDurableAgentHandler` (`knowkit/packages/chatom`) enforces pre+post `$authorization->assertCurrent($dependencies)` (and returns `streaming() === false`).
- Mandatory tests: `R08 T-01` (5-way `pcntl_fork` first comment → 0 orphans, 0 `23505`), `T-03` (4-layer whisper barrier → `23514`, 0 Proxyma egress), `T-04` (AI `AudienceVisibleFloor`), `T-07` (SSRF `::ffff:169.254.169.254` / `100.64.0.1` / 0-TTL DNS rebinding → 0 packets).

### Rejected Alternatives
- Naive `createChannel()` + `ON CONFLICT DO NOTHING` (creates $N-1$ orphan channels).
- 32-bit `hashtext()` advisory locks; scanning 50k entity channels live for unread badges.
- Auto-adding `@mentioned` users to CRM `OBSERVERS`; single `/reply` endpoint with boolean `private` flag; post-generation citation stripping.

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`EntityDiscussions`, `Messenger`), Wire counterparties `apps/crm-core`, `apps/office-files`, `apps/ai-gateway`.
- **Phases:** `P6.1`, `P6.2`, `P6.3`, `P6.6`, `P7.4`.

---

## ADR-047: Canonical MVP Realtime Engine = Laravel Reverb (`:8081`, Redis 7 Scaling, Tenant-Prefixed Channel Naming via Custom `ChannelNamer`, 0-Byte `v{acl_version}` Rotation, `UsersTerminateController` Instant Drop on Role Switch/Revoke & Centrifugo `>=6.9` Trigger Seam)

### Status
Accepted — Frozen for Phase 06 (`P6.1`, `P6.5`, `P6.6`).

### Context
Operating multi-tenant WebSockets for 5,000 dedicated tenant DBs over a shared realtime cluster creates two severe security risks: (1) cross-tenant channel collisions if channel names omit `{account_hex}` (an active conflict caught between R07 and R08), and (2) live data leaks after ACL revocation or active-role switch because Pusher v7 `pusher:unsubscribe` is Client→Server only (a stalled or hostile client ignoring `clear` continues reading broadcasts). Simultaneously, PHP-FPM-pinned SSE exhausts workers, PG `LISTEN/NOTIFY` collapses across 5,000 DBs, and deploying Centrifugo before non-WS SSE demand exists adds unnecessary runtime sprawl.

### Decision
1. **Canonical MVP Realtime Engine = Laravel Reverb (`apps/comms-social`, `:8081`):**
   - Scales horizontally via `REVERB_SCALING_ENABLED=true` over a **dedicated** Redis 7 DB/instance (`AOF everysec`, `noeviction`; explicit `'scheme' => 'tls'` WITHOUT `tls://` prefix in host to prevent silent `RedisPubSubProvider` subscription failure).
   - Requires **`ext-uv`** (eliminating ReactPHP `stream_select`'s 1,024 FD cap), OS `ulimit -n` & Supervisor `minfds >= 65536`, Supervisor `autorestart` covering PHP 8.6 OOM exit `134`, 2–4 Reverb nodes behind sticky L7 Nginx (`/app`), and `REVERB_APP_SECRET` isolated strictly inside `apps/comms-social`.
   - Zero PHP-FPM-pinned SSE and zero PG `LISTEN/NOTIFY`; AI live run status streams over Reverb / Redis Streams.
2. **Single Tenant-Prefixed Channel Builder via Custom `Chatom\Realtime\Contracts\ChannelNamer` (`L3-31`):**
   - One canonical channel builder governs enqueue, authorization, rotation, and delivery, mandating `{account_hex}` on 100% of channels:
     - **Chatom Spaces (`ChannelNamer` returns bare names WITHOUT `private-`):** **`chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`** (auto-prefixed by `LaravelEchoBroadcastDriver` to `private-chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}` and `presence-chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`, where `{space} IN ('msg','ent','omni')`).
     - **Unified Actor Control & Notification Channel:** `private-acc.{account_hex}.user.{uid}` (single subscription receiving `disposition = 'clear'`, `comms.session.role_switched`, `comms.mention.no_access_warning`, and personal `ntf` pushes).
     - **CompanyFeed Scope Broadcasts:** `private-acc.{account_hex}.company.{cid}`, `private-acc.{account_hex}.dept.{dept_id}`, `private-acc.{account_hex}.group.{gid}`.
     - **External Webchat:** `private-acc.{account_hex}.webchat.{session_id}`.
3. **0-Byte Live Revocation (`<= 5s` SLO, Late-Intent `acl_version` Fence `L3-12` & `/broadcasting/user-auth` `L1-23`):**
   - **Explicit User-Auth Before Protected Subscriptions (`L1-23`):** Register **`POST /broadcasting/user-auth`** (`pusher:signin`) explicitly alongside `/broadcasting/auth` (`/api/v1/realtime/auth`), deriving `reverbUserKey` strictly server-side (`{account_hex}:{actor_id}` or `{account_hex}:{actor_id}:{session_id}`) and rejecting any protected channel subscription on an unsigned-in socket so server-side `UsersTerminateController` disconnect is unconditionally bound.
   - **Entity ACL Revoke & Late-Intent `acl_version` Fence (`L3-12`):** Serialized in PG 19 via `SELECT ... FROM comms.msg_entity_channels WHERE ... FOR SHARE` on message send vs `UPDATE ... SET acl_version = acl_version + 1` (`FOR NO KEY UPDATE` via Laravel `>= 13.44` `lockForNoKeyUpdate()`) on revoke. Crucially, because external Reverb HTTP POST executes after TX commit, **`IntentWorker` fences ALL `pending` AND `uncertain` intents against the CURRENT `acl_version` immediately before publishing** (and carries sensitive message content through a currently authorized fetch or aborts/expires any intent whose `acl_version < current_acl_version`). Thus a pre-revoke intent held across a `v1 → v2` rotation and resumed afterwards delivers **0 bytes** on the old `v1` socket! Old `v1` receives ONLY a 0-payload `comms.channel.rotated` control signal; revoked user receives `disposition = 'clear'`; authorized clients re-auth on `v2` (0–2000 ms jitter) and catch up via `POST /api/v1/comms/sync/bootstrap`.
   - **Active Role Switch / Membership Revoke (`UsersTerminateController` Instant Drop):** On `access.active_role.switched` or `identity.membership.revoked`: `INCR acl:u_ep:{actor_id}`, clear `unread:badge:{actor_id}:*`, emit `disposition = 'clear'`, AND invoke Reverb server-side **`POST /apps/{appId}/users/{reverbUserKey}/terminate_connections`** (`UsersTerminateController`) for immediate server-side disconnect (qualified against both unsigned-in clients and modified clients ignoring `clear`). Reconnect uses jittered exponential backoff (`1–30s`, `0–50%` jitter) + `POST /api/v1/comms/sync/bootstrap`.
4. **Presence/Typing Bounds & Trigger-Gated Centrifugo `>= 6.9` Seam:**
   - Presence `prs:{acc}:{uid}` (`EX 45`, 20s heartbeat, visibility-scoped `<= 100` contacts, 2s debounce); Typing `typ:{ch}:{uid}` (`EX 6`, throttle 1/3s, suppressed above 200 listeners). Total `comms` Redis RAM at 10k users / 500k entities: `~67.23 MB`; Reverb RAM at 10k sockets: `~195–391 MB`.
   - Hidden behind `RealtimePublisherPort`; **Centrifugo `>= 6.9`** is NOT deployed at MVP and activates ONLY if raw non-WS HTTP SSE exceeds **`> 200` concurrent clients** or Reverb memory scales past single-cluster bounds.

### Real-Code Verification / Constraints
- Direct source audit of `~/projects/packages/chatom` confirmed `DefaultChannelNamer` is `final` + `#[Internal]` (must implement public `Chatom\Realtime\Contracts\ChannelNamer` directly) and `LaravelEchoBroadcastDriver` calls `Broadcast::private($this->names->channel(...))` (auto-prepending `private-`; returning `private-` from `ChannelNamer` would double-prefix).
- Verified `laravel/framework >= 13.44` provides `lockForNoKeyUpdate()`.
- Mandatory tests: `R08 T-02` (modified WS client ignoring `clear` receives **0 bytes** after `v1 → v2` rotation and role switch), `R07 T-12` (role switch terminate `<= 5s`).

### Rejected Alternatives
- Client-only `disposition = 'clear'` (modified client keeps listening).
- Calling `terminate_connections` on single-entity revokes (drops unrelated DM sessions & causes reconnect storms).
- Tenant-unprefixed Reverb channels (cross-tenant hazard).
- PHP-FPM-pinned SSE; PG `LISTEN/NOTIFY` across 5,000 DBs; deploying Centrifugo at MVP.

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`Messenger`, `EntityDiscussions`, `Notifications`, Reverb server), `apps/ai-gateway` (live run stream publisher).
- **Phases:** `P6.1`, `P6.5`, `P6.6`, `P7.6`.

---

## ADR-048: `SocKit` Binary Go/No-Go Decision Gate (G1–G6) Behind `CompanyFeedStorePort` + `ChatomFeed` Fallback With Post-`P0.6` `rls_mode='enforced'` on `social.sck_*` and Host `social.feed_*`

### Status
Accepted — Frozen for Phase 00 (`P0.6`) & Phase 06 (`P6.3`, `P6.6`).

### Context
Direct source inspection of `axiomasoft/sockit` (`0.1.x-dev`, `proprietary`) confirmed Phases P6 (host qualification), P7/P8 (comments), and P9 (erasure/release) are still open, posing schedule risk if `CompanyFeed` couples directly to `SocKit\*`. Crucially, real-code verification also exposed **two critical defects** fixed upstream in `P0.6` (Zero-Workaround Law):
1. Legacy `SocKit\Schema\Internal\ReadinessCatalog::inspect()` **line 36** previously failed readiness (`SCHEMA_TABLE_INCOMPATIBLE`) if ANY `sck_*` table had `relrowsecurity !== false` or `relforcerowsecurity !== false` — leaving an L2 isolation gap on `social.sck_*` unless upgraded upstream with an explicit `rls_mode` option (`L1-06`, `L2-32`).
2. `SocKit\Operations\OutboxRelay::guard()` **lines 178–183** currently quarantines 100% of `posts.*`, `groups.*`, and `reactions.*` events because `$event->payload['post'] != $current->resource()`.

### Decision
1. **Hexagonal Port Isolation (`CompanyFeedStorePort`) & Host-Owned Canonical Identity:**
   - All `CompanyFeed` domain/application logic depends strictly on `CompanyFeed\Contracts\{CompanyFeedStorePort / FeedPostStoragePort, FeedGroupStoragePort, FeedStreamQueryPort}` — zero `SocKit\*` imports outside `Infrastructure/SocKit/`.
   - Host generates canonical UUIDv7 `post_id` / `group_id` in `social.feed_post_meta` and maps driver IDs via `social.feed_backend_bindings(entity_kind, canonical_id, driver IN ('sockit','chatom_feed'), external_id)`. Host owns `comments_count` & `last_comment_seq` on `social.feed_post_meta` (NEVER on `sck_posts`). Both drivers share host `PollService` (never `chatom-poll`, preserving Safety `#5`).
2. **Binary Go/No-Go Decision Gate at Phase 06 `T-5d` (`G1–G6`):**
   - Failing **ANY** criterion automatically ships `Infrastructure/ChatomFeed/` (on production `Chatom 1.0.0`) with zero changes to host tables, REST v1, MCP tools, or domain events:
     - **G1 (Upstream PRs on Immutable `P0.6` Candidate SHA; Stable `v0.1.0` Tagged Post-`P0.8`, `L1-32`):** Verified on `P0.6`'s immutable candidate SHA (NEVER cutting premature stable `v0.1.0` tags inside `P0.6`; stable `v0.1.0` tags are cut **ONLY** via the post-`P0.8` convergence supervisor tag step alongside all other producer tags after Stage 1 18-gate convergence & cold Stage 3 multi-consumer qualification!): `PR #1` `Posts::readMany()` (reusing existing `AudienceGate::readMany()` / `ResolvesAudienceInBatch` + `Reactions::summaryMany()`); `PR #2` real `OutboxResourceGuard` domain-resource owner guard SPI fixing `OutboxRelay::guard()` (`OutboxRelay.php:178-183`); `PR #3` `Posts::erase()` executing the atomic current-row transition (`body = NULL`, `content_state = 'erased'`, `erased_at`), appending `'erase'` revision, **AND redacting historical `sck_post_revisions` `body` and `media_refs`** while retaining content-free audit metadata (`L1-17`); **`PR #4` `rls_mode: 'disabled' | 'enforced'`** (upstream BC default `'disabled'`) honoring capability-aware `ReadinessCatalog` checks; plus live PG 19 qualification of existing `--schema=social` support under `comms_social_runtime`.
     - **G2 (Post-`P0.6` `rls_mode = 'enforced'` Across `social.sck_*` AND Host `social.feed_*`, `L1-06`, `L2-32`):** FlexCRM host `config/sockit.php` sets **`rls_mode => 'enforced'`** and installs tenant **`ENABLE + FORCE ROW LEVEL SECURITY`** policies on all 10 `social.sck_*` tables (scoped via `company_id` / `host_key` + `SurfaceAudiencePolicy` + `ActionAuthorizer`) alongside 100% `ENABLE + FORCE RLS` on host `social.feed_*` and `social.activity_stream_entries`. Both `V5` and `data-ownership.json` version the `sck_*` check by installed `SocKit` capability and selected `rls_mode` (keeping `'disabled'` as upstream BC default for non-RLS consumers).
     - **G3 (`S21` / `V1` / `V3`):** `packman.schema.auto_load_migrations = false`, 0 private vendor migrator paths, 0 objects in `public` (except `public.tenant_binding`), 0 cross-schema FKs.
     - **G4 (Fail-Closed SPI Wiring):** `SurfaceAudiencePolicy`, `ActionAuthorizer` (handling `'sockit.events.deliver'` under `ContextProvenance::Worker`), `MediaResolver`, `TargetWriteFence`, and `OutboxResourceGuard` fully verified.
     - **G5 (Compliance Parity):** `Posts::erase()` nulls current `body`, redacts historical `post_revisions` `body` & `media_refs`, and preserves content-free audit metadata; `requires_ack` CHECK `#6` & CTE `#7` green.
     - **G6 (Performance & Qualification):** `sockit:doctor` passes 100% under `rls_mode = 'enforced'` with cross-company negative read tests under `comms_social_runtime`; `Posts::readMany()` p95 `< 150 ms` at 100 posts/day × 50k users.
3. **5-Phase Zero-Downtime Reverse Migration (`ChatomFeed → SocKit`):**
   - If fallback ships at M1, migration later runs: (1) Provision `sck_*` → (2) `CompositeDualWriteFeedPort` → (3) 500-row Idempotent Backfill → (4) 24h 5–10% Shadow-Read Parity → (5) Atomic Flip + 14d RO drain.

### Real-Code Verification / Constraints
Direct inspection of `~/projects/packages/sockit` verified:
- Pre-`P0.6` `ReadinessCatalog.php:36` rejects RLS (`relrowsecurity !== false || relforcerowsecurity !== false`); `P0.6` adds explicit `rls_mode: 'disabled' | 'enforced'` so FlexCRM runs **`rls_mode => 'enforced'`** cleanly without retaining a host-side zero-RLS isolation gap (`L1-06`, `L2-32`).
- `OutboxRelay.php:178-183` confirmed the exact quarantine defect defining `PR #2` (`OutboxResourceGuard`).
- `MakePanelCommand` `--schema=social`, `PanelStorage::$schema`, and schema-qualified queries are **already implemented** in `0.1.x-dev`.
- `sck_posts` has NO `surface_instance_id` (uses `surface_digest` + 6 surface identity columns) and NO `comments_count`.
- `InitialSchema.php:48-59,66` defines `body_retained`, `erased`, `'erase'` revision CHECKs, and historical `post_revisions.{body,media_refs}` — all covered by `PR #3` (`L1-17`).

### Rejected Alternatives
- Direct coupling to `SocKit\*` outside `Infrastructure/SocKit/`.
- Blocking Phase 06 MVP release on unfinished SocKit P6–P9 milestones.
- Leaving `social.sck_*` without RLS in FlexCRM after `P0.6` ships `rls_mode='enforced'` (retains an unnecessary tenant-isolation gap).
- Using `chatom-poll` for anonymous feed polls (violates Safety `#5`).

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`CompanyFeed`, schema `social`), upstream `sockit`.
- **Phases:** `P0.6`, `P6.3`, `P6.6`.

---

## ADR-049: Hybrid Company Feed Read Model (`feed_stream_entries`, `SECURITY DEFINER` `social.search_feed_ids_v1()`), `requires_ack` (`CHECK #6`, `UPSERT #7`, `applicable_to_new_hires`, Mandatory Digest Bypass) & Physically Split Anonymous Polls (`#5`, `k >= 5`, Zero Admin Override)

### Status
Accepted — Frozen for Phase 06 (`P6.3`, `P6.4`, `P6.6`).

### Context
Pure Fan-out-on-Write (`feed_user_inbox`) balloons to **19.98M rows/yr (548×)** at 10k users and **92.98M rows/yr (2,548×)** at 50k users (100 posts/day) while drifting on group/dept ACL updates. Under PostgreSQL `FORCE RLS`, FTS `@@` and `pg_trgm` `%/ILIKE` are non-`LEAKPROOF`, preventing GIN index pushdown below RLS policies. Mandatory corporate compliance announcements (`requires_ack`) suffer duplicate ack events on double-clicks, omit new hires, and get swallowed by daily email digests. Single-table anonymous polls leak voter identity via DBAs, admin overrides, UUIDv7 timing correlation, or live per-vote WebSocket counters.

### Decision
1. **Hybrid Materialized Read Model (`social.feed_stream_entries`):**
   - Writes 1 row per post synchronously inside the publish TX (zero read-after-write lag, driver-agnostic across `SocKit`/`ChatomFeed`, constant **36,500 rows/yr** regardless of headcount $N$), filtered via live `member_of_group` (`sck_group_members`) / `dept_path ext.ltree` / `feed_post_mentions` + O(1) batch `readMany()`.
   - Page 1 (`cursor IS NULL`) returns deterministic 3 sections: (1) `sticky_mandatory_ack` (limit 20, `status = 'pending'`), (2) `sticky_pinned` (`<= 10` active `pinned_until > clock_timestamp()`), (3) keyset `items` `WHERE (published_at, post_id) < (:ts, :id)`.
2. **RLS-Safe GIN Search (`SECURITY DEFINER` `social.search_feed_ids_v1()`, `L2-20`, `L2-39`):**
   - Solves PG non-`LEAKPROOF` `@@`/`%` GIN blocking without mutating `pg_proc.proleakproof`: owned by narrow `NOLOGIN BYPASSRLS` role (`org_tree_reader`, `SET search_path = pg_catalog, social, org, ext, pg_temp`, `REVOKE ALL FROM PUBLIC`, `GRANT EXECUTE TO comms_social_runtime`).
   - Fails closed when `flexcrm.account_id`, `flexcrm.actor_id`, or `flexcrm.visible_company_ids` are unset; **derives/intersects department and group scope inside the helper directly from authoritative `org.org_department_members` and `social.sck_group_members`** (never trusting unverified caller arrays!), uses GIN Bitmap Index Scan (`websearch_to_tsquery('russian', ...)`), and returns **ONLY `(post_id uuid, rank numeric)`** (0 `real`/`float` everywhere, `L2-39`); `comms_social_runtime` hydrates full rows under full `ENABLE + FORCE RLS` with the identical audience predicate and runs `ts_headline` post-`LIMIT`.
3. **Governance `requires_ack` (Safety `#6`, `#7`, Dynamic Audience & Mandatory Digest Bypass):**
   - **Safety `#6`:** Domain validation (`422 urn:flexcrm:problem:social:requires-ack-invalid-kind`) + PG DDL `CHECK (NOT requires_ack OR kind = 'announcement')` (SQLSTATE `23514`). Tx0 requires active-role `soc.post.publish_company` + Tariffler `soc.announcements.requires_ack` (`Pro+`, `exemptsSuperAdmin: false`).
   - **Safety `#7`:** Single-roundtrip CTE `INSERT INTO social.feed_announcements_ack ... ON CONFLICT (post_id, user_id) DO NOTHING RETURNING acknowledged_at, true AS newly_acknowledged` + conditional `UPDATE social.feed_announcement_targets` + `UNION ALL` fallback `SELECT` — produces **0 dead tuples** and emits `soc.post.acknowledged` + audit strictly once even under 20 concurrent clicks (no `xmax` reliance).
   - **Dynamic Audience (`social.feed_announcement_targets`):** Tracks `status IN ('pending','acknowledged','exempt_terminated','exempt_transferred')`, `applicable_to_new_hires`, `ack_deadline_at`, `ack_valid_until`, and `reminder_schedule_hours = '{24,72,168}'`; reflects HR join/leave/transfer events within `<= 60s` without mutating `acknowledged` rows. `WakeupDriver` schedules `soc.ack_reminder` (registered in the canonical 36-type `tasks.sys_wakeups` list via `P4.4 → P6.3`, `L2-26`/`L4-33`) emitting deterministic `source_event_id = uuidv5(NS_ACK_REMINDER, post_id || ':rem:' || new_reminder_count)` with **`is_mandatory_immediate = true`** (bypassing `digest_mode`, `quiet_hours_json`, and coalescing).
4. **Physically Split Anonymous Polls (Safety `#5`, `k >= 5` & `1..50` Options `L2-34`/`L3-28`, Unattributable Envelope `L3-29`):**
   - `social.feed_poll_participation(poll_id, user_id, voted_bucket_at)` — **NO `option_id`**, 1-hour quantized timestamp (`date_trunc('hour', clock_timestamp())`).
   - `social.feed_poll_ballots(ballot_id, poll_id, option_id, ballot_token_hash, cast_bucket_at)` — **NO `user_id`**, **`gen_random_uuid()` UUIDv4 PK** (NOT `uuidv7()`, defeating millisecond timing side-channels).
   - `social.feed_poll_options(option_id, poll_id, position, label)` — physical ceiling **`CHECK (position BETWEEN 1 AND 50)`** (`L2-34`, supporting Enterprise's 50 options while enforcing the active plan's `soc.poll_options_max` during atomic poll write).
   - `social.feed_poll_ephemeral_keys(poll_id, ciphertext, destroyed_at)` — per-poll 256-bit key created iff `allow_vote_change = true` (`ballot_token_hash = HMAC-SHA256(secret, poll_id || ':' || user_id)`), **shredded at `closes_at`** (`ciphertext = NULL`, `ballot_token_hash = NULL`).
   - `social.feed_poll_public_votes` — non-anonymous polls only, protected by `BEFORE INSERT OR UPDATE` trigger `social.forbid_public_vote_on_anonymous_poll()` raising `23514` on anonymous polls.
   - **Side-Channel Barriers & Unattributable Envelope (`L2-34`, `L3-28`, `L3-29`):** **`k_anonymity_min smallint DEFAULT 5 CHECK (k_anonymity_min >= 5)`** enforced identically in DB, REST, MCP, and `comms-social.service.json` suppresses tallies (`results_suppressed: true`, `vote_count: null`) for 1–4 voters across REST, MCP, Reverb, exports, and privileged roles (**zero admin override**); Reverb tally pushes coalesce every 30–60s or steps `>= 3` votes after $k$; **`soc.poll.voted`** emits a strictly **unattributable Outbox envelope** (`actor_type = 'anonymous'`, `actor_id = null`, `active_role_id = null`, zero correlatable voter trace metadata) alongside zero `voter_id`/`option_id` linkage in payload and `sys_audit_log`.

### Real-Code Verification / Constraints
- Verified canonical MCP tool name `soc.acknowledge_announcement` (subject-only mandatory HITL; autonomous agents cannot acknowledge on a human's behalf) and `soc.publish_company_announcement` (mandatory HITL + reach preview, zero `ai.*` bypass).
- Verified PG 19 `ON CONFLICT DO NOTHING` CTE beats `ON CONFLICT DO SELECT` for Safety `#7` by returning exact `newly_acknowledged` with 0 dead tuples and 0 `xmax` dependence.
- Mandatory tests: `R07 T-01` (`k = 5` even for admin), `T-02` (re-vote + key shred + UUIDv4 + public-vote trigger `23514`), `T-03` (`422` & `23514`), `T-04` (20-way PCNTL ack race), `T-12` (`search_feed_ids_v1()` Bitmap Index Scan under `FORCE RLS`).

### Rejected Alternatives
- Fan-out-on-Write `feed_user_inbox` (548×–2,548× bloat + ACL drift); pure Fan-out-on-Read on `sck_posts`.
- Modifying `pg_proc.proleakproof` in production.
- Single `feed_poll_votes` table with app-level hiding; UUIDv7 PK on anonymous ballots; Viva Glint admin-override; instant per-vote WS tally broadcasts.
- Static-only or live-only compliance targets.

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`CompanyFeed`, `Notifications`, schemas `social`, `audit`), `apps/crm-core` (`OrgStructure` HR events).
- **Phases:** `P6.3`, `P6.4`, `P6.6`, `P7.4`.

---

## ADR-050: Immutable Append-Only `audit.sys_audit_log` (Monthly Range Partitions Without `DEFAULT`, WORM Trigger, Zero-Gap `(tx_id, seq) < pg_snapshot_xmin()`, PG 19 `COPY FORMAT json` → WORM S3, Async RFC 6962 Merkle + Ed25519, 3-Layer 152-ФЗ Erasure)

### Status
Accepted — Frozen for Phase 06 (`P6.4`, `P6.6`) & Phase 10 (`P10.2`).

### Context
Compliance audits across 5,000 dedicated tenant DBs require cryptographically verifiable, append-only logs that do not serialize concurrent OLTP inserts, do not lose slow parallel transactions during SIEM polling, do not stall writes during retention cleanup, and reconcile immutability with GDPR Art. 17 and Russian 152-ФЗ erasure obligations.

### Decision
1. **Monthly Range Partitioning Without `DEFAULT` (`audit.sys_audit_log`, `DB-11`):**
   - Partitioned `BY RANGE (created_at)` with **zero `DEFAULT` partition** (mandatory for non-blocking `ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY` outside TX under 200 INSERT/s). Maintenance keeps `>= 3` future monthly partitions (alert at `< 2`); retention governed by Tariffler `audit.retention_days` (`90 / 365 / 1825` days).
2. **WORM Enforcement:**
   - `ENABLE + FORCE RLS`, `REVOKE UPDATE, DELETE, TRUNCATE ON audit.sys_audit_log FROM comms_social_runtime, PUBLIC` (zero direct child-partition grants), plus `BEFORE UPDATE OR DELETE` and `BEFORE TRUNCATE` triggers unconditionally raising SQLSTATE `42501`.
3. **Dual Indexing & Zero-Gap Snapshot Polling:**
   - Schema carries `id uuid DEFAULT uuidv7()`, `seq bigint GENERATED ALWAYS AS IDENTITY`, `created_at timestamptz(6)`, `tx_id xid8 DEFAULT pg_current_xact_id()`, and `leaf_hash bytea (32B)`.
   - B-tree `PK (created_at, seq)` serves UI keyset pagination (BRIN lacks ordering: `amcanorder = false`); `BRIN (created_at, seq)` & `BRIN (tx_id)` (`pages_per_range = 32, autosummarize = on`, ~6 MB vs ~1.9 GB B-tree at 50M rows) + B-tree `(tx_id ASC, seq ASC)` accelerate SIEM & sealing.
   - Zero-gap poller queries `WHERE ((tx_id = $1 AND seq > $2) OR tx_id > $1) AND tx_id < pg_snapshot_xmin(pg_current_snapshot()) ORDER BY tx_id ASC, seq ASC` — mathematically preventing visibility gaps from long concurrent transactions (bounded by `transaction_timeout = '30s'` and `idle_in_transaction_session_timeout = '15s'`).
4. **Parallel Async RFC 6962 Merkle Sealing + Ed25519 & PG 19 `COPY FORMAT json` Cold Archive:**
   - Write path computes `leaf_hash = SHA-256(0x00 || JCS(canonical_row))` with zero global row-chaining lock.
   - Async `AuditMerkleSealer` (every 60s or 10k rows strictly `< pg_snapshot_xmin()`) constructs an RFC 6962 Merkle tree (`0x01 || left || right`, odd node promoted without `H(x||x)` duplication), chains `chain_hash`, signs with HSM/KMS **Ed25519**, stores `audit.audit_merkle_roots` (`sys_audit_merkle_seals`), and anchors externally to Control Plane Transparency Log / WORM S3 (`GET /api/v1/audit/events/{id}/proof` returns 448–640 B inclusion path + 64 B STH).
   - Cold archival verifies final Merkle seal → `DETACH PARTITION CONCURRENTLY` outside TX → PG 19 **`COPY ... TO STDOUT WITH (FORMAT json)`** → `zstd` + SHA-256 → Zero-AGPL S3 Object Lock **`COMPLIANCE`** → signed `audit.sys_audit_archive_manifest` → instant `DROP TABLE`.
5. **3-Layer GDPR Art. 17 / 152-ФЗ Resolution:**
   - **Layer 1 (Default all tiers) — Zero-PII Strict Allowlist `AuditRedactor`:** Zero raw PII (names, emails, phones, message/post bodies, raw IP/UA) enters `sys_audit_log`; records opaque UUIDs + rotatable HMAC `ip_hash`/`user_agent_hash` + `{"changed": true, "redacted": "pii_v1"}`.
   - **Layer 2 (Enterprise Opt-In) — Per-Subject Crypto-Shredding:** Sensitive diffs encrypt under external KMS/HSM `DEK_subject` (excluded from DB backups) in `pii_diff_ciphertext`; `leaf_hash` commits to ciphertext → destroying `DEK_subject` renders live DB, replicas, and WORM S3 undecryptable without invalidating Merkle proofs.
   - **Layer 3 — Statutory Basis & RKN #179 Certificates:** RU primary DB localization (152-ФЗ Art. 18(5)), lawful compliance retention (GDPR Art. 17(3)(b)/(e), 152-ФЗ Art. 6(1)(2,5,7)), and durable erasure acts retained `>= 3 years` in `audit.sys_erasure_certificates` (RKN Order #179).

### Real-Code Verification / Constraints
- Verified PG 19.0 GA natively supports `COPY ... TO STDOUT WITH (FORMAT json)`, `xid8`, `pg_current_xact_id()`, and `pg_snapshot_xmin(pg_current_snapshot())`, alongside `default_toast_compression = 'lz4'` (`--with-lz4` check at startup).
- `audit.log.view` strictly enforced on `active_role_id` across REST and MCP (`audit.query_events`, `audit.verify_merkle_proof`, `audit.export_compliance_bundle` with mandatory HITL).
- Mandatory tests: `R07 T-09` (`42501` WORM + 1-byte tamper caught by `MerkleVerifier`), `T-10` (zero-gap parallel TX SIEM polling), `T-11` (`DETACH CONCURRENTLY` under 200 INSERT/s).

### Rejected Alternatives
- Synchronous global `prev_hash` chaining (serializes all audit writes to 1 TX).
- Polling by `(created_at, seq)` (drops concurrent uncommitted transactions).
- `DEFAULT` partition (blocks `DETACH CONCURRENTLY`).
- Deploying separate `immudb` clusters across 5,000 tenant DBs; storing raw PII in immutable audit logs.

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`EventsAudit`, schema `audit`), `apps/control-plane` (external Merkle anchor).
- **Phases:** `P6.4`, `P6.6`, `P10.2`.

---

## ADR-051: Crash-Safe Notifications & Reverb Fan-Out Intents (`UNIQUE(source_event_id, recipient_id)`, `submitting → uncertain` Lease FSM, Read-Only `activity_stream_entries` Preserving `#8`)

### Status
Accepted — Frozen for Phase 01 (`P1.4`) & Phase 06 (`P6.4`, `P6.5`, `P6.6`).

### Context
Calling Reverb HTTP APIs inside `DB::transaction()` violates `I-4` and exhausts PG connections on latency spikes; keying fan-out tables on `UNIQUE(source_event_id)` silently drops 499 of 500 recipients; blindly resetting expired `submitting` intents back to `pending` causes duplicate deliveries after PHP OOM crashes (exit `134`); pushing 50k individual user Reverb requests breaches `< 2s` SLO; and allowing `CompanyFeed` to write directly into `crm.crm_timeline` violates Safety `#8`.

### Decision
1. **3-Class Notification Engine (`audit.ntf_notifications`, `audit.ntf_preferences`):**
   - `mandatory_immediate` (`requires_ack`, security/role revoke, HITL): bypasses `digest_mode` & IANA `quiet_hours_json`, cannot be disabled, and is barred from coalescing via `CHECK (NOT is_mandatory_immediate OR coalescing_key IS NULL)`.
   - `direct_action` (`@mentions`, assignments): instant in-app/WS, honors `quiet_hours_json` for email/push.
   - `ambient_digest`: honors `instant | hourly | daily | off`.
   - Batch-on-write coalescing via partial unique `(recipient_id, coalescing_key) WHERE read_at IS NULL AND coalescing_key IS NOT NULL`; Batch-on-read `DigestFlushWorker` suppresses already-read items (`WHERE read_at IS NULL AND emailed_at IS NULL AND NOT is_mandatory_immediate`, 3-tier render: 1–3 full, 4–10 headlines, 11+ top-5 + `+N`); Redis storm guard (`> 20 events/10s` or `X-Bulk-Operation: true` → summary batch).
2. **Crash-Safe Pre-ACK Intent Pattern (`audit.ntf_realtime_delivery_intents` & `comms.msg_realtime_publish_intents`, `L3-12`, `L3-31`) & Governed Outbound Webhooks (`L2-31`, `L3-34`):**
   - Pre-ACK TX atomically inserts `ntf_notifications` + `ntf_realtime_delivery_intents` (and `comms.msg_realtime_publish_intents`) — BOTH unified on delivery identity **`UNIQUE (source_event_id, recipient_id)`** with `disposition ('deliver' | 'clear')` as a non-key column (`L3-31`) — plus fenced `integration.ackdelivery(...)` with **zero network I/O (`I-4`)**.
   - **`IntentWorker` Lease FSM (`pending → submitting → published | uncertain | superseded_acl_rotated | expired_stale | dead_letter`, `R2-N03`):** Commits `submitting` + `lease_token` + `lease_expires_at` before Reverb HTTP POST (`DEFAULT_LIMIT = 1` for non-idempotent side effects). Before every publish (including `uncertain` retries), `IntentWorker` checks current `acl_version` (`L3-12`) and transitions stale-version intents to `superseded_acl_rotated` (`0` bytes delivered to revoked sockets); successful Reverb HTTP `200 OK` transitions strictly to canonical terminal state **`'published'`** (retiring `'completed'`). If a worker dies (including PHP 8.6 OOM exit `134`), lease expiry transitions **strictly `submitting → uncertain`** — NEVER blind reset to `pending`. Idempotent WS pushes reconcile safely within `expires_at` (`5m`, client dedupes by `source_event_id`); older intents mark `expired_stale` while durable `ntf_notifications` Inbox stays intact. Circuit breaker opens after 5× 5xx/timeouts (Half-Open `15s`).
   - **Governed Customer Outbound Webhooks (`comms.webhook_{subscriptions,deliveries,dlq}`, `/api/v1/webhooks/*`, `webhook.*`):** Host tables enforce `ENABLE + FORCE RLS`; delivery runs strictly outside DB TX via `FencedConsumer` → `POST /internal/v1/proxyma/deliver-webhook` with exact HMAC-SHA256 signing input `"{timestamp}.{delivery_id}.{raw_body}"` (`L1-24`, `L2-31`, `L3-34`).
   - **Hybrid Reverb Scaling (SLO p95 `< 2s` at 10k users):** Scope announcements emit 1 `channel_broadcast` intent (`<= 8192 B` DTO) → 1 Reverb HTTP call (`30–80 ms`) + async 500-row Inbox batches (`soc.fanout_batch_size = 500`); personal fan-outs chunk strictly **`<= 100` channels per Pusher/Reverb HTTP call** (hard Pusher limit; 10 KB wire cap enforced at `<= 8192 B`).
3. **Hardened `packages/outbox` Backbone (`integration` Schema) & 64-Shard NATS Seam:**
   - Accessed strictly via `SECURITY DEFINER` functions owned by `integration_owner` (`SET search_path = pg_catalog, integration, pg_temp`, 0 direct table grants, 0 `pg_advisory_lock`). `carrier_outbox` polls `tx_id < pg_snapshot_xmin()`; `FencedConsumer` tracks **`out_of_order_deferrals`** separately from `MAX_ATTEMPTS = 12` (never burns retry budget; Equal Jitter `[B/2, B]`, `base = 2s, cap = 3600s`, DLQ window `34.1–68.2 min`); daily range-partitioned `events`/`deliveries` (NO DEFAULT, 7d `DETACH CONCURRENTLY`, leaf `fillfactor = 70`, `autovacuum_parallel_workers = 2`, leaf `REPACK (CONCURRENTLY)` at `> 40%` bloat).
   - Trigger-gated **64-Shard NATS JetStream** seam (`FLEXCRM_EVT_S00..S63`, `R = 3`, FNV-1a over `account_hex`) activates per-account from `integration.consumer_diagnostics_v1()` at sustained `> 200–500 eps` or `oldest_pending_age_ms > 1000ms` for 15m.
4. **Read-Only `social.activity_stream_entries` Preserving Safety `#8`:**
   - Monthly range-partitioned (NO DEFAULT, 90d retention) event projection populated strictly by `FencedConsumer` from `soc.*`, `crm.*`, `tsk.*`, `vaulter.*`, `proc.*`. ACL revocations stamp `revoked_at` within `<= 60s`; dynamic ABAC items (`crm.*`/`vaulter.*`) batch-verify via WireClient `/internal/v1/access/check_batch` (Redis `15s` cache invalidated on `access.acl_revoked`). `comms_social_runtime` holds zero `GRANT` on schema `crm` — keeping `crm.crm_timeline` strictly isolated (`#8`).

### Real-Code Verification / Constraints
- Verified canonical MCP tool name `ntf.list_notifications` (strict RLS `actor_id === recipient_id`; preferences forbid muting `is_mandatory_immediate`).
- Verified Supervisor `autorestart` explicitly covers PHP 8.6 hard OOM exit code `134`.
- Mandatory tests: `R07 T-05` (Timeline isolation Deptrac + `42501`), `T-06` (`out_of_order_deferrals` keeps `attempts = 0`), `T-07` (`IntentWorker` OOM exit `134` → `uncertain`), `T-08` (Reverb crash mid-fanout 250/500 → 0 duplicates, 0 lost Inbox rows).

### Rejected Alternatives
- `UNIQUE(source_event_id)` (silently drops fan-out recipients).
- Blind `submitting → pending` reset; network Reverb push inside `DB::transaction()` (`I-4`).
- Pure per-user Reverb fan-out at 50k users (500 HTTP calls = 7.2s, breaches SLO).
- Burning retry `attempts` on out-of-order deliveries; direct writes from `CompanyFeed` into `crm.crm_timeline` (`#8`).
- Debezium WAL CDC across 5,000 DBs (replication slot explosion) or 1 NATS stream per tenant (15k Raft groups).

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`Notifications`, `CompanyFeed`, `EventsAudit`), shared `packages/outbox` across all 5 cells.
- **Phases:** `P1.4`, `P6.4`, `P6.5`, `P6.6`.

---

## ADR-052: 6-Phase Fail-Closed GDPR / 152-ФЗ Subject Erasure Orchestrator (`REQUIRED_SPACES` Parity, `Posts::erase` `body=NULL`, Graceful Handling of Vaulter 402-ФЗ `HTTP 423 Locked` & KnowKit Vector Purge)

### Status
Accepted — Frozen for Phase 00 (`P0.4`, `P0.6`), Phase 06 (`P6.2`, `P6.3`, `P6.6`), Phase 07 (`P7.3`) & Phase 10 (`P10.2`).

### Context
Subject erasure under GDPR Art. 17 and Russian 152-ФЗ spans 3 Chatom spaces, SocKit posts, Vaulter binary attachments, KnowKit pgvector RAG chunks, local `ai.ai_pii_map`, FTS sidecars, and live Reverb WebSockets — while Russian **402-ФЗ Art. 29** (and Tax Code Art. 120) prohibits destroying primary accounting/contract documents under 5-year Legal Hold. Ad-hoc deletion scripts leave PII retrievable in RAG vectors, silently corrupt partial state on subsystem failure, or fail fatally (or illegally delete accounting artifacts) when hitting a Legal Hold.

### Decision
Expose single idempotent Wire RPC **`POST /internal/v1/comms/erase-subject-data`** (canonical registered route per `L3-32`), state-tracked in `comms.msg_erasure_jobs` (`status IN ('preflight','preflight_failed','running','completed','completed_with_legal_holds','failed')`, `erasure_mode IN ('anonymize_business_context','full_purge')`) and append-only `comms.msg_erasure_receipts` (`REVOKE UPDATE, DELETE FROM comms_social_runtime`, persisting per-cell receipts with explicit status `accepted | completed | legally_held`), executing a strict **6-Phase Fail-Closed Protocol**:

```mermaid
flowchart LR
    P1["1. Fail-Closed Preflight (REQUIRED_SPACES + Wire + Reverb)"] -->|"Any check fails"| ABORT["503 preflight_failed (0 rows mutated)"]
    P1 -->|"All green"| P2["2. Cut Reverb WS + INCR acl:u_ep + Del Redis"]
    P2 --> P3["3. office-files/nodes/request-erasure (accepted/completed/423 held)"]
    P3 --> P4["4. Chunked 500/batch Chatom + SocKit Posts::erase (body+revisions redacted)"]
    P4 --> P5["5. Purge Sidecars + ai.ai_pii_map + knowkit/erasure/purge-subject"]
    P5 --> P6["6. Terminal Per-Cell Receipts -> Signed JCS + RKN #179 3y Cert"]
```

1. **Phase 1 — Fail-Closed Preflight (`REQUIRED_SPACES` Parity):** Verify availability & schema state across ALL `REQUIRED_SPACES` (`chatom_msg_space_state`, `chatom_ent_space_state`, `chatom_omni_space_state`), `social.sck_*` (`Posts::erase`), host `msg_*`/`feed_*` tables, `apps/office-files` (`Vaulter` `NodeDeletionGuard`), `apps/ai-gateway` (`KnowKit` purge RPC), and Reverb `UsersTerminateController`. **Any check failure aborts immediately (`preflight_failed`, HTTP `503`) with zero mutated rows.**
2. **Phase 2 — Live Session & Cache Cut:** Invoke Reverb `POST /apps/{appId}/users/{reverbUserKey}/terminate_connections`, `INCR acl:u_ep:{subject_id}`, and purge `prs:*`, `typ:*`, `unread:badge:*` Redis keys.
3. **Phase 3 — Attachments & Graceful 402-ФЗ Legal Hold (`HTTP 423 Locked`):** Invoke registered Wire RPC **`POST /internal/v1/office-files/nodes/request-erasure`** (`L3-32`), recording per-cell receipt status (`accepted` if async purge queued, transitioning to terminal `completed`, or `legally_held` on `423 Locked`):
   - On **`200 OK` (`completed`)**: unlink attachment and release CAS pointer per Vaulter GC policy (`217h > 168h + 48h`); if `200/202` returns `accepted` (purge queued), coordinator tracks async completion before Phase 6 finalization!
   - On **`423 Locked` (`legally_held`, `files.doc_legal_holds` / 402-ФЗ Art. 29):** **preserve binary intact**, log `{node_id, hold_id, retain_until, legal_basis}` into `held_artifacts[]`, anonymize uploader attribution to `deleted_user_sentinel` (`00000000-0000-7000-8000-000000000001`), and proceed cleanly (`outcome = 'completed_with_legal_holds'`).
4. **Phase 4 — Resumable Content Processing (500 rows/chunk + `checkpoint jsonb`):**
   - Chatom messages across all 3 spaces: `anonymize_business_context` rewrites `(sender_type, sender_id)` to `deleted_user_sentinel` preserving shared deal/team threads; `full_purge` purges 1:1 DM / external contact messages via host `MessagePurgeMemberV2` + `Messages::purge()` (`P0.6`).
   - CompanyFeed (`SocKit` `PR #3` `Posts::erase()` or `ChatomFeed` parity, `L1-17`): atomically transitions `sck_posts` (`body = NULL`, `content_state = 'erased'`, `erased_at = clock_timestamp()`), appends `'erase'` revision in `sck_post_revisions`, **redacts historical `sck_post_revisions` `body` and `media_refs`** while preserving content-free audit metadata, and clears `social.feed_stream_entries` (`is_erased = true`, `body_plain = NULL`).
5. **Phase 5 — Derived Indexes, `ai.ai_pii_map` & KnowKit Vector Purge:** Purge/anonymize mentions, reactions, receipts, pins, hides, AI reply slots/changes, subscriptions, watermarks, pending intents, `comms.msg_search_index`, tenant `ai.ai_pii_map`, and execute registered Wire RPC **`POST /internal/v1/knowkit/erasure/purge-subject`** (`L3-32`) removing subject RAG chunks and `halfvec(1024)` embeddings from `ai_knk`.
6. **Phase 6 — Terminal Receipt Gate, Signed Durable Receipt & RKN Order #179 Certificate:** Issue the signed RFC 8785 JCS canonical receipt (`outcome: 'completed' | 'completed_with_legal_holds'`, `subject_hash = SHA-256(salt || subject_id)`, `spaces_checked`, `cell_receipts`, `held_artifacts`, **0 raw PII**) and 3-year RKN Order #179 certificate in `audit.sys_erasure_certificates` **ONLY after every participating cell reports terminal `completed` or `legally_held`** (never while a Vaulter purge is merely `accepted`, `L3-32`). Persist in append-only `comms.msg_erasure_receipts` and write `audit.sys_audit_log` (plus Enterprise `DEK_subject` crypto-shredding per `ADR-050`).

### Real-Code Verification / Constraints
Direct inspection of `~/projects/packages/{vaulter,chatom,sockit}` locked **3 mandatory Phase 00 upstream PRs**:
1. **`P0.4` (`vaulter`):** `NodeDeletionGuard` SPI returning HTTP `423 Locked` across all 5 deletion paths, passing a trusted tenant reference into `PurgeDriveStepAction` and setting all 3 transaction-local GUCs via one parameterized `SELECT set_config(..., ..., true)` **before** looking up `$drive` (`$drive->tenant_id`), distinguishing unverifiable lookup from completed purge (`L1-08`, `L2-23`).
2. **`P0.6` (`chatom`):** `MessagePurgeMemberV2` (`blocksPurge`, `purge`) exists as an internal plugin hook, while public `Chatom\Messages\Contracts\Messages` lacks `purge()` → add public `Messages::purge()` + `SubjectErasureOrchestrator` hook (updating composite `(sender_type, sender_id)`).
3. **`P0.6` (`sockit` `PR #3`):** `InitialSchema.php:48-59,66` defines `body_retained`, `erased`, `'erase'` revision CHECKs, and historical `post_revisions.{body,media_refs}` — `Posts::erase()` redacts historical revision payloads and media references while keeping content-free audit metadata (`L1-17`).
- Mandatory test: `R08 T-05` (preflight failure returns `503` with 0 mutated rows; Vaulter `423 Locked` completes with `completed_with_legal_holds` signed JCS receipt, intact accounting file, purged KnowKit vectors, and 3-year RKN #179 certificate).

### Rejected Alternatives
- Soft-delete only (violates GDPR Art. 17 & 152-ФЗ).
- Manual CLI-only deletion scripts without fail-closed preflight or checkpoints.
- Ignoring or overriding Vaulter `423 Locked` Legal Holds (violates 402-ФЗ Art. 29 & Tax Code Art. 120).
- Omitting KnowKit RAG / `ai.ai_pii_map` purge (leaves deleted PII recoverable via MCP/AI).

### Affected Cells & Phases
- **Cells:** `apps/comms-social` (`Messenger`, `EntityDiscussions`, `CompanyFeed`, `EventsAudit`), `apps/office-files` (`Vaulter` Legal Hold), `apps/ai-gateway` (`KnowKit` RAG, `ai_pii_map`), upstream `vaulter`, `chatom`, `sockit`.
- **Phases:** `P0.4`, `P0.6`, `P5.4`, `P6.2`, `P6.3`, `P6.6`, `P7.3`, `P10.2`.
