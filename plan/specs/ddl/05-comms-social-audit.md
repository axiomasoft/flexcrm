# DDL-05: Communications (`comms`), Company Feed (`social`), WORM Audit (`audit`) & Tenant `integration`

> **Hub:** [S01-database-ddl-and-rls-matrix.md](../S01-database-ddl-and-rls-matrix.md) | **Conventions:** [00-conventions-and-rls-templates.md](./00-conventions-and-rls-templates.md)  
> **Macro-Cell:** `apps/comms-social` (`Messenger`, `EntityDiscussions`, `CompanyFeed`, `EventsAudit`, `Notifications`) | **Owner Role:** `comms_social_owner` | **Runtime/Worker:** `comms_social_runtime`, `comms_social_worker` (`NOBYPASSRLS`, 0 cross-schema FKs `V3`, 0 `ALTER TABLE` on vendor `chatom_*` tables).  
> **Utility & Definer Grants (`L2-02`, `L2-37`):** `flexcrm_archiver` & `flexcrm_replicator` hold explicit `USAGE` + `SELECT` on all tables/sequences + `ALTER DEFAULT PRIVILEGES FOR ROLE comms_social_owner` **AND `FOR ROLE comms_social_migrator`** (+ `FOR ROLE comms_social_maintenance` on partitioned `social`, `audit`, `integration`) across `comms`, `social`, `audit`, `integration`. `org_tree_reader` definers install strictly in the privileged DBA bootstrap step ([ddl/00 §5.1](./00-conventions-and-rls-templates.md#51-privileged-dba-definer-bootstrap--complete-write-exception-table-l2-02-l2-12-l2-37)).

---

## 1. Schema `comms` (`comms-social/Messenger` + `EntityDiscussions` + `Webhooks`)

### 1.1 Vendor `chatom_*` Inventory (36 Tables Across 3 Static Prefixed Spaces, 0 `ALTER TABLE`)

Static FQCN spaces in `config/chatom.php` (`id_strategy=uuid7`, `packman.schema.auto_load_migrations=false`):
1. **`MessengerSpace` (`chatom_msg_*`, 20 tables):** 13 core (`space_state`, `channels`, `members`, `messages` [native monotonic `position`, `UNIQUE(channel_id, position)`, `UNIQUE(channel_id, sender_type, sender_id, client_message_id)`], `reactions`, `pins`, `mentions`, `receipts`, `outbox`, `outbox_deliveries`, `agent_reply_slots` [`state IN ('pending','committed')`, `updated_at`], `agent_reply_changes` [`slot_id FK RESTRICT`, `content json`, `state`], `message_hides`) + `audit_records`, `schema_registry`, `attachments`, `polls`, `poll_votes`, `webhook_endpoints`, `webhook_deliveries` *(vendor Messenger-space webhooks — strictly distinct from FlexCRM host `comms.webhook_*` in §1.3!)*.
2. **`EntityDiscussionsSpace` (`chatom_ent_*`, `withoutMembers()`, 8 active space tables):** core without `members`/`polls`/`webhooks` + `attachments`.
3. **`OmnichannelSpace` (`chatom_omni_*`, `withoutMembers()`, 8 active space tables):** core without `members`/`polls`/`webhooks` + `attachments`.

*Isolation Rule:* `chatom_*` carries 0 `company_id` columns (`Chatom\Spaces\Contracts\TenantContext` isolates cache/locks/WS/jobs only). L2 isolation is strictly enforced via mandatory `INNER JOIN`/`EXISTS` against `ENABLE + FORCE RLS` host tables `comms.msg_*` below.

### 1.2 Host `comms.msg_*` Tables (13 Tables — ALL `ENABLE + FORCE RLS`, Command-Specific Policies)

**Module Prefix Ownership (`L2-33`):** `comms-social/Messenger` owns `msg_*` including **`msg_omnichannel_*`**; `comms-social/EntityDiscussions` owns `msg_entity_*`. **Migration Order (`L2-33`):** `comms.msg_omnichannel_bindings` MUST be created **before** `comms.msg_omnichannel_delivery_log` so the company-qualified composite FK compiles cleanly.

**Nullable-Company RLS Rule (`L2-19`):** Zero `FOR ALL` loops accepting `company_id IS NULL`! Every nullable-company table below applies **command-specific** Template B (requiring verified `flexcrm.account_id IS NOT NULL` on every branch and **`flexcrm.company_mode = 'holding_all'`** for any `INSERT`/`UPDATE`/`DELETE` where `company_id IS NULL`) or a dedicated producer/worker policy where specified.

| Table | PK & Key Columns (Exact Types) | Constraints, Indexes & Command-Specific RLS |
|---|---|---|
| `msg_channel_scopes` | `chatom_channel_id uuid PK FK -> chatom_msg_channels(id) CASCADE`, `space_key text DEFAULT 'messenger' CHECK (='messenger')`, `company_id uuid NULL`, `visibility_scope text CHECK IN ('company_dm','company_public','company_private','holding_dm','holding_shared')`, `channel_kind text CHECK IN ('direct','company_direct','group_dm','team_public','team_private')`, `is_cross_company bool DEFAULT false`, `is_frozen bool DEFAULT false`, `acl_version bigint DEFAULT 1 CHECK (>=1)`, `last_message_seq/last_root_message_seq bigint DEFAULT 0`, `last_message_at timestamptz(6)`, `created_by uuid NN` | `CHECK ((visibility_scope LIKE 'company_%' AND company_id IS NOT NULL AND NOT is_cross_company) OR (visibility_scope LIKE 'holding_%' AND company_id IS NULL AND is_cross_company))`, `CHECK (last_root_message_seq <= last_message_seq)`. **RLS (`L2-19`):** `FOR SELECT` `account_id IS NOT NULL` + (`company_id = ANY ((SELECT ...)::uuid[])` OR `holding_dm` w/ non-empty visible companies OR `holding_shared` `EXISTS msg_channel_company_grants`); `FOR INSERT`/`UPDATE`/`DELETE` active `company_id` or `company_id IS NULL AND company_mode = 'holding_all'` + `system` |
| `msg_channel_company_grants` | `id uuid PK DEFAULT uuidv7()`, `chatom_channel_id uuid FK -> msg_channel_scopes CASCADE`, `company_id uuid NN`, `can_invite bool DEFAULT false`, `granted_by uuid NN`, `created_at timestamptz(6)` | `UQ (chatom_channel_id, company_id)`; `idx (company_id, chatom_channel_id)`. **RLS:** Command-specific Template A |
| `msg_member_watermarks` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NULL`, `chatom_channel_id uuid FK CASCADE`, `user_id uuid NN`, `last_read_message_id uuid`, `last_read_seq/last_read_root_seq bigint DEFAULT 0`, `last_read_at timestamptz(6)`, `unread_mentions_count int DEFAULT 0`, `notification_level text DEFAULT 'all' CHECK IN ('all','mentions_only','muted')` | `UQ (chatom_channel_id, user_id)`; covering `idx (user_id, company_id) INCLUDE (chatom_channel_id, last_read_seq, last_read_root_seq, unread_mentions_count, notification_level)`. **RLS (`ddl/00 §4.3`, `L2-19`):** `FOR SELECT` `account_id IS NOT NULL AND user_id = flexcrm.actor_id`; `FOR INSERT`/`UPDATE`/`DELETE` `account_id IS NOT NULL AND user_id = flexcrm.actor_id` AND (`company_id = flexcrm.company_id` OR (`company_id IS NULL` AND verified holding channel membership)) + `system` |
| `msg_thread_subscriptions` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NULL`, `space_key text CHECK IN ('messenger','entity_discussions','omnichannel')`, `chatom_channel_id/thread_root_id/user_id uuid NN`, `last_read_reply_seq bigint DEFAULT 0`, `unread_mentions_count int DEFAULT 0`, `is_muted bool DEFAULT false` | `UQ (chatom_channel_id, thread_root_id, user_id)`; partial `idx (user_id, company_id) WHERE is_muted = false`. **RLS (`L2-19`):** Command-specific actor + company/holding guard (identical to `msg_member_watermarks`) + `system` |
| **`msg_entity_channels`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `space_key text DEFAULT 'entity_discussions' CHECK (='entity_discussions')`, **`entity_type text CHECK IN ('task','deal','request','lead','company','contact','document','post','ticket','work_order','vertical_record')`** *(all **11** canonical types incl. `'work_order'`, `L2-33`!)*, `entity_id uuid NN`, `chatom_channel_id uuid UQ FK -> chatom_ent_channels(id) RESTRICT`, `acl_version bigint DEFAULT 1 CHECK (>=1)`, `status text DEFAULT 'active' CHECK IN ('active','archived','erased')`, `last_message_seq/active_msg_count bigint DEFAULT 0`, `last_message_at timestamptz(6)` | `UQ (company_id, space_key, entity_type, entity_id)` (PG 19 `ON CONFLICT DO SELECT` under `pg_advisory_xact_lock`); covering `idx (company_id, entity_type, entity_id) INCLUDE (chatom_channel_id, acl_version, status, last_message_seq)`. **RLS:** Command-specific Template A |
| **`msg_entity_subscriptions`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `chatom_channel_id uuid FK -> msg_entity_channels(chatom_channel_id) CASCADE`, `user_id uuid NN`, `subscription_reason text CHECK IN ('creator','owner','assignee','watcher','participant','mention','manual')`, `is_following bool DEFAULT true`, `is_revoked bool DEFAULT false`, `notification_level text DEFAULT 'all'`, `last_read_message_id uuid`, `last_read_seq bigint DEFAULT 0`, `unread_mentions_count int DEFAULT 0` | `UQ (company_id, chatom_channel_id, user_id)`; covering badge `idx_msg_entity_subs_unread_badge ON (company_id, user_id) INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level) WHERE is_following AND NOT is_revoked`. **RLS:** Command-specific Template A |
| **`msg_realtime_publish_intents`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NULL`, `source_event_id uuid NN`, `recipient_id uuid NN`, `disposition text CHECK IN ('deliver','clear')` *(mutually exclusive per event+recipient)*, `space_key text CHECK IN ('messenger','entity_discussions','omnichannel','user_control')`, `chatom_channel_id uuid`, `reverb_channel text NN` *(built strictly by unified channel builder `chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}` or `acc.{account_hex}.user.{recipient_id}`)*, `event_name text NN`, `acl_version bigint`, `payload jsonb DEFAULT '{}' CHECK (octet_length(payload::text) <= 8192)`, `status text DEFAULT 'pending' CHECK IN ('pending','submitting','published','uncertain','expired_stale','dead_letter')`, `attempts smallint DEFAULT 0`, `lease_token uuid`, `lease_expires_at/available_at/expires_at timestamptz(6)` | **`UQ (source_event_id, recipient_id)`** (exact 2-column canonical delivery & client dedupe key, `L3-31`; expired `submitting` transitions strictly to `uncertain`, NEVER blind `pending`); partial indexes `(available_at ASC) WHERE status='pending'`, `(lease_expires_at ASC) WHERE status='submitting'`. **Zero HTTP `UPDATE`/`DELETE` (`L2-19`):** **`REVOKE UPDATE, DELETE, TRUNCATE ON comms.msg_realtime_publish_intents FROM comms_social_runtime;`** — ZERO `UPDATE` or `DELETE` grants or RLS policies for `comms_social_runtime` (`FOR SELECT` & `FOR INSERT` runtime+worker; `FOR UPDATE` strictly `TO comms_social_worker` with `account_id IS NOT NULL`; `FOR DELETE` strictly `system` maintenance/migrator!) |
| **`msg_omnichannel_bindings`** *(created BEFORE delivery log, `L2-33`!)* | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `space_key DEFAULT 'omnichannel'`, `chatom_channel_id uuid UQ FK -> chatom_omni_channels RESTRICT`, `crm_conversation_id uuid UQ` (logical), `provider text CHECK IN ('telegram','whatsapp','email','telephony','webchat')`, `connector_account_id uuid NN`, `external_thread_id/external_sender_handle text NN`, `match_confidence ('exact'\|'fuzzy'\|'none')`, `session_policy`, `customer_service_window_expires_at timestamptz(6)`, `acl_version bigint DEFAULT 1`, `status ('open'\|'pending'\|'resolved'\|'archived')` | **`UQ (company_id, id)`** (target of company-qualified delivery-log FK `L2-33`!); partial `UQ (company_id, provider, connector_account_id, external_thread_id) WHERE status IN ('open','pending')`. **RLS:** Command-specific Template A |
| **`msg_omnichannel_delivery_log`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `binding_id uuid NN`, `chatom_message_id uuid`, `direction ('inbound'\|'outbound')`, `message_kind text NN`, `provider text NN`, `external_message_id text`, `external_idempotency_key text NN`, `media_group_id text`, `delivery_status text DEFAULT 'queued'`, `provider_error_{code,detail}`, `attempts smallint`, `next_retry_at/sent_at/delivered_at/read_at` | **Company-Qualified Intra-Schema FK (`L2-33`):** `FOREIGN KEY (company_id, binding_id) REFERENCES comms.msg_omnichannel_bindings(company_id, id) ON DELETE RESTRICT`; **Layer-3 Hard Whisper Barrier:** **`CHECK (message_kind IN ('external_inbound','external_reply','template_reply'))`** (SQLSTATE `23514` blocks `internal_whisper`!); `UQ (company_id, external_idempotency_key)`; partial `UQ (company_id, provider, external_message_id) WHERE external_message_id IS NOT NULL`. **Zero HTTP `UPDATE`/`DELETE` (`L2-19`):** **`REVOKE UPDATE, DELETE, TRUNCATE ON comms.msg_omnichannel_delivery_log FROM comms_social_runtime;`** — ZERO `UPDATE` or `DELETE` grants or RLS policies for `comms_social_runtime` (`FOR SELECT` & `FOR INSERT` runtime+worker on active `company_id`; `FOR UPDATE` strictly `TO comms_social_worker` on active `company_id`; `FOR DELETE` strictly `system`!) |
| `msg_search_index` | `message_id uuid PK`, `company_id uuid NULL`, `space_key`, `chatom_channel_id uuid NN`, `entity_{type,id}`, `sender_id uuid NN`, `visibility_scope text NN`, `message_visibility ('internal_team'\|'external_visible'\|'internal_whisper')`, `body_normalized text NN`, `tsv_ru_en tsvector GENERATED ALWAYS AS (to_tsvector('russian', body_normalized) \|\| to_tsvector('english', body_normalized)) STORED`, `message_created_at/updated_at` | GIN `(tsv_ru_en)`, GIN `(body_normalized ext.gin_trgm_ops)`, `(company_id, space_key, message_created_at DESC)`. **RLS (`L2-19`):** Command-specific Template B (`company_id IS NULL` writes strictly `holding_all` or `comms_social_worker` projection consumer) |
| `msg_erasure_jobs` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NULL`, `idempotency_key varchar(96) UQ`, `subject_id uuid NN`, `subject_type ('user'\|'external_contact')`, `erasure_mode ('anonymize_business_context'\|'full_purge')`, `legal_basis text NN`, `requested_by uuid NN`, `status ('preflight'\|'preflight_failed'\|'running'\|'completed'\|'completed_with_legal_holds'\|'failed')`, `spaces_checked text[]`, `inventory_snapshot/checkpoint/held_artifacts jsonb` | Fail-closed preflight before 1st write; handles Vaulter HTTP `423` 402-ФЗ holds. **RLS (`L2-19`):** Command-specific Template B (`company_id IS NULL` account-wide erasure strictly `holding_all` / authorized erasure worker) |
| **`msg_erasure_receipts`** | `id uuid PK DEFAULT uuidv7()`, `erasure_job_id uuid UQ FK -> msg_erasure_jobs RESTRICT`, `company_id uuid NULL`, `subject_hash text NN` (0 raw PII), `outcome ('completed'\|'completed_with_legal_holds')`, `canonical_payload_jcs jsonb NN`, `signature_alg DEFAULT 'ed25519-v1'`, `signature text NN`, `issued_at timestamptz(6)` | **Append-Only:** `REVOKE UPDATE, DELETE, TRUNCATE ON comms.msg_erasure_receipts FROM comms_social_runtime, comms_social_worker;`. **RLS (`L2-19`):** Command-specific `FOR SELECT` & `FOR INSERT` Template B |
| `msg_retention_policies` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `space_key`, `chatom_channel_id uuid NULL`, `retain_days int CHECK (>=1)`, `preserve_pinned bool DEFAULT true`, `files_only bool DEFAULT false`, `is_enabled bool DEFAULT true` | Partial UQs on `(company_id, space_key) WHERE chatom_channel_id IS NULL` & `(company_id, chatom_channel_id) WHERE chatom_channel_id IS NOT NULL`. **RLS:** Command-specific Template A |

### 1.3 Host Outbound Webhook Tables (`comms.webhook_*` — 3 Tables, `ENABLE + FORCE RLS`, `L2-31`)

Owned by `comms-social/EventsAudit` (prefix `webhook_`, migration order `80`, strictly independent of vendor `chatom_msg_webhook_*` tables!). All outbound HTTP dispatch runs outside PG TX via `POST /internal/v1/proxyma/deliver-webhook` (`apps/ai-gateway` `Proxyma` SSRF/IP pinning & Circuit Breaker) with exact byte-for-byte HMAC-SHA256 signing input `"{timestamp}.{delivery_id}.{raw_body}"`:

| Table | PK & Key Columns (Exact Types) | Constraints, Indexes, Grants & RLS |
|---|---|---|
| **`comms.webhook_subscriptions`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `name text NN`, `target_url text NN CHECK (target_url ~ '^https://')`, `event_types text[] NN CHECK (cardinality(event_types) >= 1)`, `active_role_id uuid NULL` (optional FLS projection scope), `signing_secret_encrypted bytea NN` (AES-256-GCM+AAD), `signing_secret_nonce bytea NN CHECK (octet_length(signing_secret_nonce) = 12)`, `previous_secret_encrypted bytea NULL`, `previous_secret_expires_at timestamptz(6) NULL`, `is_active bool DEFAULT true`, `consecutive_failures int DEFAULT 0 CHECK (>=0)`, `circuit_open_until timestamptz(6)`, `created_by uuid NN`, `created_at/updated_at timestamptz(6)` | `UQ (company_id, id)`; partial `idx (company_id, is_active) WHERE is_active = true`; `REVOKE TRUNCATE`. **RLS:** Command-specific Template A (`comms_social_runtime, comms_social_worker` + `system`) |
| **`comms.webhook_deliveries`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `subscription_id uuid NN`, `outbox_event_id uuid NN`, `event_type text NN`, **`actor_type text NN CHECK (actor_type IN ('user','ai_agent','service','system','anonymous'))`** *(closed Outbox enum; suppresses AI egress loops when `actor_type = 'ai_agent'`, `R2-N01`)*, `payload_jcs_sha256 varchar(96) NN`, `payload_json jsonb NN`, `attempt_count smallint DEFAULT 0 CHECK (attempt_count BETWEEN 0 AND 10)`, `status text DEFAULT 'pending' CHECK IN ('pending','delivering','succeeded','retrying','dead_lettered')`, `next_retry_at timestamptz(6)`, `last_http_status smallint`, `last_error_code text`, `delivered_at/dead_lettered_at/created_at/updated_at timestamptz(6)` | `UQ (company_id, id)`; company-qualified intra-schema FK `(company_id, subscription_id) -> comms.webhook_subscriptions(company_id, id) ON DELETE RESTRICT`; `UQ (company_id, subscription_id, outbox_event_id)`; partial `idx (next_retry_at ASC) WHERE status IN ('pending','retrying')`. **`REVOKE DELETE, TRUNCATE FROM comms_social_runtime, comms_social_worker`**. **RLS:** Command-specific Template A (`FOR SELECT` runtime+worker; `FOR INSERT`/`FOR UPDATE` worker + runtime manual replay + `system`) |
| **`comms.webhook_dlq`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `delivery_id uuid UQ NN`, `subscription_id uuid NN`, `outbox_event_id uuid NN`, `final_http_status smallint`, `final_error_code text NN`, `payload_jcs_sha256 varchar(96) NN`, `replayed_delivery_id uuid NULL`, `dead_lettered_at timestamptz(6) DEFAULT clock_timestamp()`, `replayed_at timestamptz(6)` | Company-qualified intra-schema FKs `(company_id, subscription_id) -> comms.webhook_subscriptions(company_id, id) ON DELETE RESTRICT` & `(company_id, delivery_id) -> comms.webhook_deliveries(company_id, id) ON DELETE RESTRICT`; `idx (company_id, dead_lettered_at DESC)`; `REVOKE TRUNCATE`. **RLS:** Command-specific Template A |

---

## 2. Schema `social` (`comms-social/CompanyFeed`)

### 2.1 Vendor `sck_*` Panel Tables (10 Tables — Capability-Versioned RLS Posture, `L2-32`)

Generated via `sockit:make-panel --schema=social --prefix=sck_ --modules=sockit.posts,sockit.groups,sockit.reactions`: `sck_surface_instances`, `sck_receipts`, `sck_outbox`, `sck_tombstones`, `sck_groups`, `sck_group_members`, `sck_posts`, `sck_post_revisions` *(historical `body` & `media_refs` redacted by `Posts::erase()`, retaining content-free audit metadata)*, `sck_reactions`, `sck_reaction_counts`.

- **Versioned RLS Posture (`L2-32`):** Controlled strictly by installed `SocKit` capability and `config/sockit.php` `rls_mode`:
  1. **Pre-`P0.6` (`rls_mode => 'disabled'`, upstream BC default):** Legacy `SocKit\Schema\Internal\ReadinessCatalog::inspect()` line 36 fails `SCHEMA_TABLE_INCOMPATIBLE` if `relrowsecurity !== false`, `relforcerowsecurity !== false`, `triggers !== 0`, or `rules !== 0`. Tables stay unmodified (0 RLS, 0 triggers, 0 rules), L2 isolated via `host_key` + `SurfaceAudiencePolicy`; `V5` asserts `disabled` flags (`ddl/00 §6`).
  2. **Post-`P0.6` FlexCRM Target (`rls_mode => 'enforced'` in `config/sockit.php`):** Upstream `P0.6` adds opt-in `rls_mode: 'disabled' | 'enforced'` and upgrades `ReadinessCatalog` to validate tenant RLS policies instead of forbidding RLS. FlexCRM sets **`rls_mode => 'enforced'`**, installs **`ENABLE + FORCE ROW LEVEL SECURITY`** with command-specific tenant policies on all 10 `social.sck_*` tables, and `V5` asserts `relrowsecurity AND relforcerowsecurity` + `>= 1` policy (`ddl/00 §6`). Host-owned `comments_count` remains on `feed_post_meta`.

### 2.2 Host `social.feed_*` & `activity_stream_entries` (14 Tables — ALL `ENABLE + FORCE RLS`, Command-Specific Template B)

Every nullable-company table below enforces **command-specific Template B (`L2-19`)**: `SELECT` requires `flexcrm.account_id IS NOT NULL` + visible company (and audience predicate on `feed_post_meta`/`feed_stream_entries` matching §2.3!); `INSERT`/`UPDATE`/`DELETE` require active `flexcrm.company_id` (or **`flexcrm.company_mode = 'holding_all'`** for account-wide `company_id IS NULL` rows!).

| Table | PK & Key Columns, Constraints & Indexes |
|---|---|
| **`feed_post_meta`** | `post_id uuid PK DEFAULT uuidv7()`, `company_id uuid NULL`, `surface_kind ('company.feed'\|'dept.feed'\|'group.feed')`, `surface_target_id uuid NN`, `group_id uuid`, `dept_path ext.ltree`, `kind ('post'\|'announcement'\|'poll')`, `requires_ack bool DEFAULT false`, `applicable_to_new_hires bool DEFAULT false`, `ack_deadline_at/ack_valid_until/pinned_until timestamptz(6)`, `reminder_schedule_hours smallint[] DEFAULT '{24,72,168}'`, **`comments_count bigint DEFAULT 0`**, `last_comment_seq bigint DEFAULT 0`, `author_id uuid NN`, `published_at/updated_at`. **Safety #6:** **`CHECK (NOT requires_ack OR kind = 'announcement')`**; surface pairing CHECKs; `(company_id, published_at DESC, post_id DESC)` |
| `feed_backend_bindings` | `PK (entity_kind ('post'\|'group'\|'surface'), canonical_id uuid, driver ('sockit'\|'chatom_feed'))`, `company_id uuid NULL`, `external_id text NN`; `UQ (entity_kind, driver, external_id)` |
| **`feed_stream_entries`** | `post_id uuid PK FK -> feed_post_meta CASCADE`, `company_id uuid NULL`, `surface_kind/group_id/dept_path/kind/requires_ack/pinned_until/author_id`, `title text NN`, `body_plain text`, `is_erased bool DEFAULT false`, `published_at`, `search_vector tsvector GENERATED ALWAYS AS (setweight(to_tsvector('russian', COALESCE(title,'')),'A') \|\| setweight(to_tsvector('simple', COALESCE(title,'')),'A') \|\| setweight(to_tsvector('russian', COALESCE(body_plain,'')),'B')) STORED`; partial B-trees, GiST `(dept_path)`, GIN `(search_vector)`, GIN `(title ext.gin_trgm_ops)`. **`FOR SELECT` RLS applies the same actor audience predicate (`company.feed` / member `dept.feed` / member `group.feed`) as `search_feed_ids_v1()` (`L2-20`)!** |
| `feed_post_mentions` | `PK (post_id FK CASCADE, mention_type ('user'\|'department'\|'group'\|'all'), target_id uuid)`, `company_id uuid NULL`; `idx (mention_type, target_id, post_id)` |
| **`feed_announcements_ack`** | `PK (post_id FK CASCADE, user_id uuid)`, `company_id uuid NULL`, `acknowledged_at timestamptz(6) DEFAULT clock_timestamp()`. **Safety #7:** idempotent CTE `INSERT ... ON CONFLICT (post_id, user_id) DO NOTHING RETURNING acknowledged_at, true AS newly_acknowledged` (0 dead tuples, 0 duplicate events). `FOR INSERT` also enforces `user_id = flexcrm.actor_id` |
| `feed_announcement_targets` | `PK (post_id FK CASCADE, user_id uuid)`, `company_id uuid NULL`, `status ('pending'\|'acknowledged'\|'exempt_terminated'\|'exempt_transferred')`, `enrolled_at/acknowledged_at/exempted_at`, `reminder_count smallint DEFAULT 0`, `last_reminded_at/next_reminder_at` (`WITH (fillfactor=80)`); WakeupDriver (`soc.ack_reminder`) `idx (next_reminder_at ASC, post_id) WHERE status='pending' AND next_reminder_at IS NOT NULL` |
| `feed_post_discussions` | `post_id uuid PK FK CASCADE`, `company_id uuid NULL`, `chatom_channel_id uuid UQ` (logical ref to `comms.msg_entity_channels`, 0 cross-schema FK `V3`) |
| **Split Anonymous Polls (Safety #5 — 6 Tables, `L2-34`)** | **`feed_polls`** (`poll_id uuid PK`, `post_id uuid UQ FK CASCADE`, `company_id`, `question`, `is_anonymous`, `allow_multiple`, `allow_vote_change`, **`k_anonymity_min smallint NOT NULL DEFAULT 5 CHECK (k_anonymity_min >= 5)`** — strictly `>= 5`, 0 admin override!, `closes_at/closed_at`); **`feed_poll_options`** (`option_id uuid PK`, `poll_id FK`, **`position smallint NOT NULL CHECK (position BETWEEN 1 AND 50)`** — supports Enterprise 50-option ceiling; lower tier limits enforced atomically in write handler!, `label`, `UQ (poll_id, position)`); **`feed_poll_participation`** (`PK (poll_id, user_id)`, `company_id`, `voted_bucket_at DEFAULT date_trunc('hour', clock_timestamp())` — **0 `option_id`!**); **`feed_poll_ballots`** (**`ballot_id uuid PK DEFAULT gen_random_uuid()` [UUIDv4!]**, `poll_id/option_id FK`, `company_id`, `ballot_token_hash bytea NULL`, `cast_bucket_at` — **0 `user_id`!**, partial `UQ (poll_id, ballot_token_hash, option_id) WHERE ballot_token_hash IS NOT NULL`); **`feed_poll_ephemeral_keys`** (`poll_id uuid PK FK`, `ciphertext bytea NULL`, `destroyed_at`, `CHECK ((ciphertext IS NULL) = (destroyed_at IS NOT NULL))` — shredded at `closes_at`); **`feed_poll_public_votes`** (`PK (poll_id, option_id, user_id)` + `BEFORE INSERT OR UPDATE` trigger raising **`23514`** if `feed_polls.is_anonymous = true`) |
| **`activity_stream_entries`** *(MONTHLY PARTITIONED)* | `PK (occurred_at, id)`, `id uuid DEFAULT uuidv7()`, `occurred_at timestamptz(6)`, `company_id`, `source_domain`, `source_event_id uuid`, `entity_type/entity_id`, `visibility_scope ('personal'\|'company'\|'department'\|'group')`, `recipient_user_id/group_id/dept_path`, `summary_json jsonb`, `revoked_at`; `PARTITION BY RANGE (occurred_at)` **NO DEFAULT**; `UQ (occurred_at, source_event_id, visibility_scope, recipient_user_id) NULLS NOT DISTINCT`. **Safety #8:** read-only projection (`comms_social_worker` writes; `comms_social_runtime` `SELECT`-only, 0 grants on `crm.*`) |

### 2.3 Hardened `social.search_feed_ids_v1()` & Identical Company-Bound Rehydration Predicate (`L2-20`, `L2-39`)

`@@` and `pg_trgm %` are non-`LEAKPROOF`, preventing GIN pushdown below `FORCE RLS`. Both `social.search_feed_ids_v1()` and `social.can_read_feed_audience_v1()` (installed strictly in the **privileged DBA bootstrap step** `ddl/00 §5.1`, owned by `org_tree_reader`, `V2`-compliant `search_path = pg_catalog, social, org, ext, pg_temp`):
- **Return `rank numeric`** (NEVER `real`, closing `L2-39` / `V8` float ban! Any existing installation returning `real` MUST `DROP FUNCTION` + recreate + re-grant or deploy versioned `_v2`).
- **Require verified `flexcrm.account_id IS NOT NULL` AND `flexcrm.actor_id IS NOT NULL`** (fail-closed on uninitialized pooled backends).
- **Use SocKit's REAL `sck_group_members` columns (`sockit/packages/groups/src/Internal/InitialSchema.php:49-55`):** **`gm.actor_ref = ('user:' || ctx.actor_id::text)`** AND **`gm.state = 'active'`** (matching SocKit's actual wire-typed `actor_ref` & `state` schema rather than any non-existent UUID member column!).
- **Enforce ONE IDENTICAL company-bound department-path predicate in BOTH search AND `FOR SELECT` RLS rehydration (`L2-20`):** `e.company_id IS NOT NULL AND ad.company_id = e.company_id AND (e.dept_path <@ ad.path OR ad.path <@ e.dept_path)` — caller-supplied `p_dept_paths` / `p_group_ids` can ONLY narrow results, NEVER escalate scope across companies or departments!

```sql
-- Installed strictly in privileged DBA bootstrap (ddl/00 §5.1): temporary GRANT CREATE -> CREATE -> ALTER OWNER -> REVOKE CREATE
CREATE OR REPLACE FUNCTION social.can_read_feed_audience_v1(
    p_company_id uuid,
    p_surface_kind text,
    p_dept_path ext.ltree,
    p_group_id uuid
) RETURNS boolean
LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = pg_catalog, social, org, ext, pg_temp AS $$
    WITH ctx AS (
        SELECT
            NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid AS account_id,
            NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid   AS actor_id,
            COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[] AS cids
    )
    SELECT EXISTS (
        SELECT 1 FROM ctx
         WHERE ctx.account_id IS NOT NULL
           AND ctx.actor_id IS NOT NULL
           AND (p_company_id IS NULL OR p_company_id = ANY(ctx.cids))
           AND (
               p_surface_kind = 'company.feed'
               OR (
                   p_surface_kind = 'dept.feed'
                   AND p_company_id IS NOT NULL
                   AND p_dept_path IS NOT NULL
                   AND EXISTS (
                       SELECT 1
                         FROM org.org_department_members dm
                         JOIN org.org_departments d
                           ON d.company_id = dm.company_id AND d.id = dm.department_id AND d.deleted_at IS NULL
                        WHERE dm.user_id = ctx.actor_id
                          AND dm.company_id = p_company_id
                          AND dm.company_id = ANY(ctx.cids)
                          AND (p_dept_path <@ d.path OR d.path <@ p_dept_path)
                   )
               )
               OR (
                   p_surface_kind = 'group.feed'
                   AND p_group_id IS NOT NULL
                   AND EXISTS (
                       SELECT 1
                         FROM social.sck_group_members gm
                        WHERE gm.group_id::uuid = p_group_id
                          AND gm.actor_ref = ('user:' || ctx.actor_id::text)
                          AND gm.state = 'active'
                   )
               )
           )
    );
$$;

CREATE OR REPLACE FUNCTION social.search_feed_ids_v1(
    p_query text,
    p_dept_paths ext.ltree[] DEFAULT NULL,
    p_group_ids uuid[] DEFAULT NULL,
    p_limit int DEFAULT 20
) RETURNS TABLE(post_id uuid, rank numeric)
LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = pg_catalog, social, org, ext, pg_temp AS $$
    WITH ctx AS (
        SELECT
            NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid AS account_id,
            NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid   AS actor_id,
            COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[] AS cids
    ),
    q AS (SELECT pg_catalog.websearch_to_tsquery('russian', p_query) AS tsq),
    actor_depts AS (
        SELECT dm.company_id, d.path
          FROM org.org_department_members dm
          JOIN org.org_departments d
            ON d.company_id = dm.company_id AND d.id = dm.department_id AND d.deleted_at IS NULL
          JOIN ctx ON ctx.account_id IS NOT NULL AND dm.user_id = ctx.actor_id AND dm.company_id = ANY(ctx.cids)
    ),
    actor_groups AS (
        SELECT gm.group_id::uuid AS group_id
          FROM social.sck_group_members gm
          JOIN ctx ON ctx.account_id IS NOT NULL
                  AND gm.actor_ref = ('user:' || ctx.actor_id::text)
                  AND gm.state = 'active'
         WHERE p_group_ids IS NULL OR gm.group_id::uuid = ANY(p_group_ids)
    )
    SELECT e.post_id, pg_catalog.ts_rank(e.search_vector, q.tsq, 2)::numeric AS rank
      FROM social.feed_stream_entries e
      CROSS JOIN ctx
      CROSS JOIN q
     WHERE ctx.account_id IS NOT NULL
       AND ctx.actor_id IS NOT NULL
       AND NOT e.is_erased
       AND (e.company_id IS NULL OR e.company_id = ANY(ctx.cids))
       AND (
           e.surface_kind = 'company.feed'
           OR (
               e.surface_kind = 'dept.feed'
               AND e.company_id IS NOT NULL
               AND e.dept_path IS NOT NULL
               AND EXISTS (
                   SELECT 1 FROM actor_depts ad
                    WHERE ad.company_id = e.company_id
                      AND (e.dept_path <@ ad.path OR ad.path <@ e.dept_path)
               )
               AND (p_dept_paths IS NULL OR e.dept_path <@ ANY(p_dept_paths))
           )
           OR (e.surface_kind = 'group.feed' AND EXISTS (SELECT 1 FROM actor_groups ag WHERE e.group_id = ag.group_id))
       )
       AND e.search_vector @@ q.tsq
     ORDER BY rank DESC, e.published_at DESC, e.post_id DESC
     LIMIT LEAST(GREATEST(p_limit, 1), 100);
$$;
ALTER FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid) OWNER TO org_tree_reader;
ALTER FUNCTION social.search_feed_ids_v1(text, ext.ltree[], uuid[], int) OWNER TO org_tree_reader;
REVOKE ALL ON FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION social.search_feed_ids_v1(text, ext.ltree[], uuid[], int) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION social.can_read_feed_audience_v1(uuid, text, ext.ltree, uuid) TO comms_social_runtime, comms_social_worker;
GRANT EXECUTE ON FUNCTION social.search_feed_ids_v1(text, ext.ltree[], uuid[], int) TO comms_social_runtime;

-- Safety #5 guard: blocks public-vote writes against any anonymous poll (SQLSTATE 23514)
CREATE OR REPLACE FUNCTION social.forbid_public_vote_on_anonymous_poll()
RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM social.feed_polls WHERE poll_id = NEW.poll_id AND is_anonymous = true) THEN
        RAISE EXCEPTION 'Cannot record identified public vote on anonymous poll %', NEW.poll_id USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_feed_poll_public_votes_guard
    BEFORE INSERT OR UPDATE ON social.feed_poll_public_votes
    FOR EACH ROW EXECUTE FUNCTION social.forbid_public_vote_on_anonymous_poll();
```

---

## 3. Schema `audit` (`comms-social/EventsAudit` + `Notifications` — 7 Tables, `ENABLE + FORCE RLS`)

All nullable-company tables in `audit` use **command-specific policies (`L2-19`)** — zero `FOR ALL` policy accepting `company_id IS NULL` for ordinary scoped requests!

1. **`audit.sys_audit_log`** *(Monthly `PARTITION BY RANGE (created_at)`, **NO DEFAULT** `V8`, WORM)*:
   - Columns: `id uuid DEFAULT uuidv7()`, `seq bigint GENERATED ALWAYS AS IDENTITY`, `created_at timestamptz(6) DEFAULT clock_timestamp()`, `tx_id xid8 DEFAULT pg_current_xact_id()`, `company_id uuid NULL`, `actor_json jsonb NN`, `action/entity_type/entity_id text NN`, `before_diff/after_diff jsonb` (zero raw PII; Layer-1 Allowlist `AuditRedactor`), `operation_id text NN`, `traceparent text`, `redaction_version smallint DEFAULT 1`, `leaf_hash bytea NN CHECK (octet_length=32)`, `pii_diff_ciphertext bytea`, `pii_subject_key_id uuid` (Layer-2 Enterprise crypto-shredding).
   - Keys & Indexes: `PK (created_at, seq)`, `UQ (created_at, id)`, `BRIN (created_at, seq) WITH (pages_per_range=32, autosummarize=on)`, `BRIN (tx_id) WITH (pages_per_range=32, autosummarize=on)`, B-tree `(tx_id ASC, seq ASC)`, `(company_id, created_at DESC, seq DESC)`.
   - **Command-Specific RLS (`L2-19`):** `FOR SELECT` Template B (`account_id IS NOT NULL` + visible company or `company_id IS NULL` for holding auditors); `FOR INSERT` requires `account_id IS NOT NULL` AND (`company_id = flexcrm.company_id` OR (`company_id IS NULL` AND (`company_mode = 'holding_all'` OR `current_user = 'comms_social_worker'`))); `UPDATE`/`DELETE`/`TRUNCATE` physically revoked + blocked by WORM triggers:
     ```sql
     CREATE OR REPLACE FUNCTION audit.trg_sys_audit_log_worm() RETURNS trigger LANGUAGE plpgsql AS $$
     BEGIN
         RAISE EXCEPTION 'audit.sys_audit_log is strictly append-only (WORM)' USING ERRCODE = '42501';
     END $$;
     CREATE TRIGGER trg_sys_audit_log_no_ud BEFORE UPDATE OR DELETE ON audit.sys_audit_log
         FOR EACH ROW EXECUTE FUNCTION audit.trg_sys_audit_log_worm();
     CREATE TRIGGER trg_sys_audit_log_no_trunc BEFORE TRUNCATE ON audit.sys_audit_log
         FOR EACH STATEMENT EXECUTE FUNCTION audit.trg_sys_audit_log_worm();
     REVOKE UPDATE, DELETE, TRUNCATE ON audit.sys_audit_log FROM comms_social_runtime, comms_social_worker, PUBLIC;
     -- Zero-gap SIEM & Merkle sealer poll (never drops slow concurrent transactions):
     -- WHERE ((tx_id = $1 AND seq > $2) OR tx_id > $1) AND tx_id < pg_snapshot_xmin(pg_current_snapshot()) ORDER BY tx_id ASC, seq ASC
     ```
2. **`audit.audit_merkle_roots`**: `seal_seq bigint GENERATED ALWAYS AS IDENTITY PK`, `partition_name text NN`, `tx_id_min/tx_id_max xid8`, `seq_min/seq_max bigint`, `leaf_count int CHECK (>0)`, `merkle_root/prev_chain_hash/chain_hash bytea CHECK (octet_length=32)`, `signing_key_id text`, `ed25519_signature bytea CHECK (octet_length=64)`, `external_anchor_ref text`, `sealed_at timestamptz(6)`. (RFC 6962 `0x00`/`0x01` domain separation; odd nodes promoted without duplication. `FOR SELECT` runtime+worker; `FOR INSERT` `comms_social_worker` only; `REVOKE UPDATE, DELETE, TRUNCATE`.)
3. `audit.sys_audit_archive_manifest`: `id uuid PK`, `partition_name text UQ`, `range_from/to`, `row_count bigint`, `final_seal_seq bigint FK -> audit_merkle_roots`, `s3_uri`, `s3_object_lock_until`, `sha256_zstd_jsonl bytea(32)`, `ed25519_signature bytea(64)`, `archived_at`. (`FOR SELECT` runtime+worker; `FOR INSERT` maintenance/worker; `REVOKE UPDATE, DELETE, TRUNCATE`.)
4. `audit.sys_erasure_certificates`: `certificate_id uuid PK`, `company_id uuid NULL`, `subject_hash_sha256 bytea(32)`, `legal_basis/erasure_method`, `affected_categories text[]`, `operator_identity_id uuid`, `merkle_anchor_seq bigint`, `retain_until timestamptz(6) DEFAULT clock_timestamp() + interval '3 years'` (RKN #179 — issued strictly upon terminal completion across all cells), `erased_at`. (`REVOKE UPDATE, DELETE, TRUNCATE`; command-specific `FOR SELECT` & `FOR INSERT` Template B.)
5. `audit.ntf_notifications` (`WITH (fillfactor=80, autovacuum_vacuum_scale_factor=0.02, autovacuum_vacuum_threshold=200, autovacuum_parallel_workers=2)`): `id uuid PK`, `source_event_id/latest_source_event_id/recipient_id uuid NN`, `company_id uuid NULL`, `category text`, `urgency ('mandatory_immediate'\|'direct_action'\|'ambient_digest')`, `is_mandatory_immediate bool DEFAULT false`, `coalescing_key text`, `item_count int DEFAULT 1 CHECK (>=1)`, `payload_json jsonb`, `read_at/emailed_at/created_at/updated_at`; **`UQ (source_event_id, recipient_id)`**, `CHECK (NOT is_mandatory_immediate OR coalescing_key IS NULL)`, partial `UQ (recipient_id, coalescing_key) WHERE read_at IS NULL AND coalescing_key IS NOT NULL`. **Command-Specific RLS (`L2-19`):** `FOR SELECT`/`FOR UPDATE (read_at)` `recipient_id = flexcrm.actor_id AND account_id IS NOT NULL`; `FOR INSERT`/`FOR UPDATE` producer policy `TO comms_social_worker` (or active company) + `system`.
6. `audit.ntf_preferences`: `PK (user_id uuid, category text)`, `company_id uuid NULL`, `digest_mode DEFAULT 'instant' CHECK IN ('instant','hourly','daily','off')`, `channels_json/quiet_hours_json jsonb`, `updated_at`. **Command-Specific RLS (`L2-19`):** `user_id = flexcrm.actor_id AND account_id IS NOT NULL` + active company / `holding_all` for `company_id IS NULL`.
7. `audit.ntf_realtime_delivery_intents` (`WITH (fillfactor=75, autovacuum_parallel_workers=2)`): `id uuid PK`, `source_event_id/recipient_id uuid NN`, `company_id uuid NULL`, `delivery_mode ('user_private'\|'channel_broadcast')`, `channel_name/event_name text NN`, `payload_json jsonb CHECK (octet_length(payload_json::text) <= 8192)`, `is_mandatory_immediate bool DEFAULT false`, `state DEFAULT 'pending' CHECK IN ('pending','submitting','completed','uncertain','expired_stale','dead_letter')`, `attempts smallint`, `lease_token/lease_expires_at/available_at/expires_at`; **`UQ (source_event_id, recipient_id)`**. **Zero HTTP `UPDATE`/`DELETE` (`L2-19`):** **`REVOKE UPDATE, DELETE, TRUNCATE ON audit.ntf_realtime_delivery_intents FROM comms_social_runtime;`** — ZERO `UPDATE` or `DELETE` grants or RLS policies for `comms_social_runtime` (`FOR INSERT` runtime+worker with `account_id IS NOT NULL` + company/`holding_all`; `FOR UPDATE` strictly `TO comms_social_worker` with `account_id IS NOT NULL`; `FOR DELETE` strictly `system`).

---

## 4. Tenant Schema `integration` (`packages/outbox`)

Zero direct table grants to runtime/worker roles (`REVOKE ALL ON ALL TABLES IN SCHEMA integration FROM PUBLIC`); accessed strictly via `SECURITY DEFINER` routines owned by `comms_social_owner` (`SET search_path = pg_catalog, integration, pg_temp`, `V2`):
- `carrier_outbox` (`fillfactor=75`): `event_id uuid PK DEFAULT uuidv7()`, **`tx_id xid8 DEFAULT pg_current_xact_id()`**, `event_type`, `schema_version DEFAULT '1.0.0'`, `company_id`, `ordering_key`, `ordering_seq bigint DEFAULT 0`, `headers_json/payload_json jsonb`, `created_at/published_at`; partial `idx (tx_id ASC, created_at ASC) WHERE published_at IS NULL`.
- `carrier_inbox`: `PK (consumer_name text, event_id uuid)`, `processed_at`.
- `carrier_intents` (`fillfactor=70`): `id uuid PK`, `intent_kind`, `idempotency_key varchar(96) UQ`, `payload_json`, `state ('pending'\|'submitting'\|'completed'\|'uncertain'\|'dead_letter')`, `attempts`, `lease_token/lease_expires_at/available_at`, `last_error_{code,redacted}`.
- `carrier_audit`: `id uuid PK`, `action`, `operator_id`, `target_ids uuid[]`, `reason`, `created_at`.
- `worker_leases`: `lease_key text PK`, `holder_id text NN`, `lease_token uuid NN`, `lease_expires_at timestamptz(6) NN`.
- **`events`** *(Daily `PARTITION BY RANGE (created_at)`, **NO DEFAULT** `V8`, 7d retention)*: `PK (created_at, event_id)`, `event_type`, `schema_version`, `company_id`, `ordering_key`, `ordering_seq`, `headers_json`, `payload_json`.
- **`deliveries`** *(Daily `PARTITION BY RANGE (created_at)`, **NO DEFAULT** `V8`, 7d retention; leaf partitions `WITH (fillfactor=70, autovacuum_vacuum_scale_factor=0.02, autovacuum_vacuum_threshold=200, autovacuum_vacuum_cost_limit=2000, autovacuum_vacuum_cost_delay=2, autovacuum_parallel_workers=2)`)*: `PK (created_at, id)`, `event_id/event_created_at`, `consumer_name`, `ordering_key`, `ordering_seq`, `state ('pending'\|'leased'\|'acked'\|'dead_letter')`, `attempts smallint DEFAULT 0`, **`out_of_order_deferrals int DEFAULT 0`** (never burns `MAX_ATTEMPTS=12`!), `lease_token/lease_expires_at/available_at/acked_at`, `dlq_reason`, `UQ (created_at, consumer_name, event_id)`.
- **Mandatory Routines:** `integration.{enqueue_outbox_v1, appendevt, ackdelivery, consumer_diagnostics_v1, replay_dlq_v1}`.

---

## 5. Laravel Migration Class Mapping (`apps/comms-social`)

| Order | Migration Class / File | Schemas | Notes |
|---|---|---|---|
| `01` | `2026_01_01_000007_create_tenant_comms_social_and_worm_audit.php` ([example](../../examples/migrations/2026_01_01_000007_create_tenant_comms_social_and_worm_audit.php)) | `comms`, `social`, `audit`, `integration` | 36 `chatom_*` + 13 `msg_*` (`work_order` CHECK; `msg_omnichannel_bindings` before `msg_omnichannel_delivery_log` w/ company-qualified FK) + **3 host `webhook_*`** (`ENABLE+FORCE`), 10 `sck_*` (capability-versioned `rls_mode='enforced'` post-`P0.6`) + 14 `feed_*` (`k>=5`, options `1..50`) + actor-derived `numeric` `search_feed_ids_v1()`, command-specific nullable RLS (`holding_all` for `NULL`), WORM `sys_audit_log` + `audit_merkle_roots` + `ntf_*`, daily partitioned `integration` |
