# Domain 04. Корпоративный мессенджер, контекстные обсуждения, лента компании, шина событий и аудит

> **Статус:** **Finalized Domain Specification (Post-Research, Verified vs Live Packages).**  
> Финализировано по итогам Deep Research `R07`/`R08`, прямого аудита исходного кода `axiomasoft/chatom` (`1.0.0`), `axiomasoft/sockit` (`0.1.x-dev`), `knowkit/chatom`, `agentools/chatom`, `packman` (`0.1.2`) и закреплено решениями [`ADR-003`](../decisions/01-chassis-packages-corex.md), [`ADR-023`](../decisions/03-access-roles-tariffs.md) и [`ADR-045`–`ADR-052`](../decisions/06-comms-messenger-feed-audit.md) в [`../DECISIONS.md`](../DECISIONS.md).  
> **Детальные аспектные срезы:** [DDL & RLS `comms`/`social`/`audit`](../specs/ddl/05-comms-social-audit.md) · [Конвенции RLS](../specs/ddl/00-conventions-and-rls-templates.md) · [E2E-потоки и Reverb](../specs/flows/04-comms-feed-reverb-and-audit.md) · [REST/Wire/Events/MCP](../specs/contracts/05-comms-social-reverb-audit.md) · [Тарифы и ACL](../specs/access/03-dms-vaulter-and-entity-acl.md) · [Матрица MCP](../specs/access/04-endpoint-and-mcp-authorization-matrix.md) · [Safety & Upstream PRs](../specs/safety/03-upstream-packages-pr-blueprint.md).

---

## 1. Владение, макро-клетка, PG-схемы и верифицированные контракты пакетов

| Параметр | Зафиксированный стандарт |
|---|---|
| **Макро-клетка и стек** | `apps/comms-social` · PHP `^8.6` (Supervisor перезапуск по OOM exit `134`) · Laravel `^13.44` (`dont-discover: ["*"]`, `withEvents(discover: false)`, `lockForNoKeyUpdate()`) · PG 19 (`ext` schema, `uuidv7()`, `ON CONFLICT DO SELECT`, `COPY ... FORMAT json`, `REPACK (CONCURRENTLY)` на листьях; запрещены `SQL/PGQ`, `MERGE/SPLIT PARTITIONS`, `GROUP BY ALL`, `FOR PORTION OF`) · Redis 7 (`AOF everysec, noeviction`, TTL на 100% эфемерных ключей) · **Laravel Reverb** (`:8081`, `ext-uv`, `minfds >= 65536`, выделенная БД Redis, `scheme => tls` без префикса `tls://`) · Zero-AGPL S3 + ClamAV `>= 1.5.5` |
| **Внутренние модули** | `modules/comms-social/{Messenger,EntityDiscussions,CompanyFeed,EventsAudit,Notifications}` |
| **PG-схемы и роли** | `comms` (`Messenger`, `EntityDiscussions`, `Webhooks`), `social` (`CompanyFeed`), `audit` (`EventsAudit`, `Notifications`), шина `integration` (`packages/outbox`, только `SECURITY DEFINER` под `integration_owner`). Фиксированные роли клетки: `comms_social_{owner,migrator,maintenance,runtime,worker}` (`runtime`/`worker` — `NOBYPASSRLS`) + владелец definer-хелпера `org_tree_reader` (`social.search_feed_ids_v1(...)`) |
| **Пакеты Axioma** | `packman` (`0.1.2`), `tenant*` (`1.0.0`), `chatom` (**`"1.0.0"`**, 36 таблиц в 3 статических пространствах) + `chatom-{attachments,poll,voice-message,webhooks}`, `agentools/chatom`, `knowkit/chatom`, `sockit` (`0.1.0`: `posts`, `groups`, `reactions`, host `rls_mode='enforced'` после `P0.6`), `laravel/reverb` |
| **Границы Deptrac & Gates** | `apps/{crm-core,office-files,ai-gateway}` отсутствуют в `vendor/`; `S21` (`packman.schema.auto_load_migrations = false`, 0 путей приватных вендоров в `Migrator::paths()`); `V1` (0 прикладных объектов в `public`, кроме `public.tenant_binding`); `V3` (0 кросс-схемных PG FK); `V5` версионирован по capability/`rls_mode` для `sck_*`; `O1–O8` (0 `ALTER TABLE` на `chatom_*`) |

### Верифицированные контракты `Chatom 1.0.0` (`ADR-045`, PR `P0.6`)
- **3 статических пространства (`config/chatom.php`, `config:cache`-safe, `id_strategy = uuid7`):**
  1. `MessengerSpace` (`chatom_msg_*`, участники включены по умолчанию — метода `withMembers()` в реальном `Space.php` нет).
  2. `EntityDiscussionsSpace` (`chatom_ent_*`, `withoutMembers()` — доступ динамически проверяется по ACL родительской сущности).
  3. `OmnichannelSpace` (`chatom_omni_*`, `withoutMembers()` — внешние каналы TG/WA/Email/Telephony/Webchat).
- **Типы каналов и тенантинг:** в `ChannelTypeDefinition::fromReader()` нет ключа `'preset'` (встроены только `messaging`, `direct`, `team`, `support`); типы `company_direct`, `group_dm`, `team_public`, `team_private`, `entity_bound`, `omnichannel`, `announcement` объявляются полным конфигом через `PluginRegistrar::channelType()`. Реальный SPI контекста — **`Chatom\Spaces\Contracts\TenantContext`** (изолирует кэш/WS/очереди, 0 `tenant_id` в SQL). L2-изоляция компаний холдинга обеспечивается `ENABLE + FORCE RLS` на всех host-таблицах `comms.msg_*` (единые GUC `TenantSqlTransaction`: `flexcrm.{account_id,company_id,company_mode,visible_company_ids,actor_id,active_role_id}`) и политикой `org.cross_company_dm_enabled` (`openDirect` UUIDv5 holding DM vs `company_direct` UUIDv5 company DM; переключение `true → false` замораживает прежние `holding_dm`).
- **Vaulter pointer-only custody и 5-стадийный fail-closed медиа-конвейер (`ADR-045`):** Tx0 ACL/квота (`<= 100 MB` файлы, `<= 25 MB` голосовые) → стриминг в Zero-AGPL S3 CAS (`If-None-Match: "*"`, дедуп только при `clean` на актуальных базах AV) → ClamAV `>= 1.5.5` `zINSTREAM` (ошибка/`ECANCELED`/таймаут → fail-closed `503 malware_scan_unavailable`) → worker-only `ffprobe`/`ffmpeg` (строго 1 аудиопоток, 64 пика waveform, `0.2..300s`) → авторизованная выдача `GET /api/v1/comms/attachments/{id}` (HTTP Range `206`, Nginx `X-Accel-Redirect` + `nosniff`, без вечных presigned URL).
- **AI-слоты и хост-прунер (`ADR-048`):** реальная схема `chatom_*_agent_reply_slots`/`agent_reply_changes` использует `state IN ('pending','committed')`, `updated_at` (без `finalized_at`) и FK `slot_id ON DELETE RESTRICT`. Host `RetentionPruner` (через `PluginRegistrar::prunerDefinition()`) чистит `agent_reply_changes` до `agent_reply_slots` (`> 24h`, батчами по 1,000 с паузой 100 мс) + PG 19 `REPACK (CONCURRENTLY)` на листьях. `KnowKitDurableAgentHandler::streaming()` возвращает `false`; потоковый рост относится к стримящим обработчикам `AgenTools`. В `P0.6` патчатся `chatom` PHP `>=8.4 <8.7`, Packman `0.1.2` и публичный `Messages::purge()`.

### Верифицированный `SocKit` Decision Gate G1–G6, Post-`P0.6` `rls_mode='enforced'` и fallback `ChatomFeed` (`ADR-048`, PR `P0.6`, `L1-06`, `L1-17`, `L2-32`)
- **Host-owned канонический ID:** `CompanyFeed` изолирован за `CompanyFeed\Contracts\{FeedPostStoragePort,FeedGroupStoragePort,FeedStreamQueryPort}`; канонические UUIDv7 `post_id`/`group_id` хранятся в host-таблицах `social.feed_post_meta` + `social.feed_backend_bindings`.
- **Post-`P0.6` `rls_mode = 'enforced'` (`L1-06`, `L2-32`):** апстрим `P0.6` вводит опцию `rls_mode: 'disabled' | 'enforced'` (сохраняя `'disabled'` как upstream BC-дефолт для обратной совместимости с прежним `ReadinessCatalog.php:36`). Хост FlexCRM (`config/sockit.php`) задаёт **`rls_mode => 'enforced'`** и разворачивает тенантные политики **`ENABLE + FORCE RLS`** на всех 10 таблицах **`social.sck_*`** (наряду со 100% `ENABLE + FORCE RLS` на host `social.feed_*` и `social.activity_stream_entries`; `V5` и `data-ownership.json` версионированы по capability и выбранному `rls_mode`). Счётчики `comments_count` и `last_comment_seq` живут исключительно в `social.feed_post_meta`.
- **Бинарный гейт G1–G6 (Phase 06 T-5d):** `SocKit` допускается в продакшен только при прохождении всех гейтов G1–G6 (включая `sockit:doctor` и кросс-компанейский негативный тест под `comms_social_runtime` при `rls_mode = 'enforced'`) и закрытии PR в `P0.6`: `PR #1 Posts::readMany()` (поверх `AudienceGate::readMany()`), **`PR #2 OutboxResourceGuard`** (SPI проверки владельца ресурса в `OutboxRelay.php:178-183`), `PR #3 Posts::erase()` (атомарный перевод текущей строки в `erased` с `body = NULL` **и редактирование `body` и `media_refs` всех исторических ревизий в `sck_post_revisions`** с сохранением бессодержательных аудит-метаданных, `L1-17`) и `PR #4 rls_mode='enforced'`. При провале любого критерия G1–G6 автоматически подключается **`Infrastructure/ChatomFeed/`** поверх `Chatom 1.0.0` с 0 изменений в host-таблицах/REST/MCP/Events и 5-фазным планом обратной миграции без даунтайма (анонимные опросы всегда обслуживает host `PollService`, никогда `chatom-poll`).

---

## 2. Карта доменной модели и PG-схем (`comms`, `social`, `audit`, `integration`)

```mermaid
erDiagram
    CHATOM_SPACE_CHANNEL ||--o{ CHATOM_SPACE_MESSAGE : "3 static spaces msg ent omni"
    MSG_ENTITY_CHANNEL ||--|| CHATOM_SPACE_CHANNEL : "binds entity withoutMembers"
    MSG_OMNICHANNEL_BINDING ||--|| CHATOM_SPACE_CHANNEL : "binds omni withoutMembers"
    MSG_OMNICHANNEL_BINDING ||--o{ MSG_OMNICHANNEL_DELIVERY_LOG : "DB CHECK blocks whisper"
    MSG_ENTITY_CHANNEL ||--o{ MSG_REALTIME_PUBLISH_INTENT : "acl_version rotation"
    MSG_SEARCH_INDEX ||--|| CHATOM_SPACE_MESSAGE : "2-phase ACL-safe FTS"

    FEED_POST_META ||--|| FEED_STREAM_ENTRIES : "hybrid My Feed + FTS"
    FEED_POST_META ||--o{ FEED_ANNOUNCEMENTS_ACK : "idempotent UPSERT #7"
    FEED_POST_META ||--o{ FEED_ANNOUNCEMENT_TARGETS : "HR lifecycle + wakeups"
    FEED_POST_META ||--o| FEED_POST_DISCUSSION : "1:1 Chatom bridge"
    FEED_POST_META ||--o| FEED_POLL : "optional poll"
    FEED_POLL ||--o{ FEED_POLL_PARTICIPATION : "user_id without option"
    FEED_POLL ||--o{ FEED_POLL_BALLOT : "UUIDv4 without user_id #5"

    SYS_AUDIT_LOG ||--o{ AUDIT_MERKLE_ROOTS : "RFC 6962 Ed25519 seals"
    NTF_NOTIFICATION ||--o{ NTF_REALTIME_DELIVERY_INTENT : "UNIQUE event recipient"
```

Полный физический DDL, индексы, триггеры, партиционирование и RLS-политики зафиксированы в [`../specs/ddl/05-comms-social-audit.md`](../specs/ddl/05-comms-social-audit.md) и [`../specs/ddl/00-conventions-and-rls-templates.md`](../specs/ddl/00-conventions-and-rls-templates.md):

| Схема | Состав таблиц | Замороженные инварианты |
|---|---|---|
| **`comms`** | 36 `chatom_{msg,ent,omni}_*` (0 `ALTER`) + 13 host-таблиц `msg_*` + **3 таблицы управляемых вебхуков `webhook_{subscriptions,deliveries,dlq}`** (`L2-31`, `L3-34`; все 16 host-таблиц `ENABLE+FORCE RLS`): `msg_channel_scopes`, `msg_channel_company_grants`, `msg_member_watermarks`, `msg_thread_subscriptions`, `msg_entity_channels`, `msg_entity_subscriptions`, `msg_realtime_publish_intents`, `msg_omnichannel_bindings`, `msg_omnichannel_delivery_log`, `msg_search_index`, `msg_erasure_jobs`, `msg_erasure_receipts`, `msg_retention_policies`, `webhook_subscriptions`, `webhook_deliveries`, `webhook_dlq` | `msg_entity_channels.entity_type` = каноническое объединение 11 типов (`task,deal,request,lead,company,contact,document,post,ticket,work_order,vertical_record`, `L2-33`); `msg_omnichannel_delivery_log` (после `msg_omnichannel_bindings` с company-qualified FK) запрещает `message_kind='internal_whisper'` через PG `CHECK` (`23514`, `L3-30`); **`msg_realtime_publish_intents` унифицирован на `UNIQUE(source_event_id, recipient_id)`** (с колонкой `disposition`, `L3-31`) и FSM `pending → submitting → published \| uncertain \| expired_stale \| dead_letter`; `msg_erasure_receipts` строго append-only |
| **`social`** | 10 `sck_*` (**`rls_mode = 'enforced'` после `P0.6` — `ENABLE+FORCE RLS`**, `L1-06`/`L2-32`) + host-таблицы (`ENABLE+FORCE RLS`): `feed_post_meta`, `feed_backend_bindings`, `feed_stream_entries`, `feed_post_mentions`, `feed_announcements_ack`, `feed_announcement_targets`, `feed_post_discussions`, 6 таблиц опросов (`feed_polls`, `feed_poll_options`, `feed_poll_participation`, `feed_poll_ballots`, `feed_poll_ephemeral_keys`, `feed_poll_public_votes`), месячно партиционированная `activity_stream_entries` (NO DEFAULT) | `#6` `CHECK (NOT requires_ack OR kind = 'announcement')`; `#7` `PK (post_id, user_id)` + CTE `ON CONFLICT DO NOTHING RETURNING`; `#5` физическое разделение `feed_poll_participation` (без `option_id`, квантование 1ч) и `feed_poll_ballots` (`gen_random_uuid()` UUIDv4, без `user_id`) + шредирование `feed_poll_ephemeral_keys` при закрытии + **`k_anonymity_min >= 5`** (`CHECK >= 5` в БД/REST/MCP/manifest, без admin-override) + **`feed_poll_options.position BETWEEN 1 AND 50`** (`L2-34`, `L3-28`) + неатрибутируемый конверт `soc.poll.voted` (`actor_type='anonymous'`, `actor_id=null`, `active_role_id=null`, `L3-29`); `#8` `activity_stream_entries` строго read-only (0 прав на `crm.crm_timeline`) |
| **`audit`** | Месячно партиционированная `sys_audit_log` (NO DEFAULT, `ENABLE+FORCE RLS`), `audit_merkle_roots` / `sys_audit_archive_manifest`, `sys_erasure_certificates` (RKN #179, 3 года), `ntf_notifications`, `ntf_preferences`, `ntf_realtime_delivery_intents` | `sys_audit_log`: WORM (`REVOKE UPDATE,DELETE,TRUNCATE` + триггеры `42501`), `PK (created_at, seq)`, `BRIN (created_at, seq)` & `BRIN (tx_id)`, zero-gap `(tx_id, seq) < pg_snapshot_xmin()`, RFC 6962 Merkle + Ed25519 + S3 Object Lock `COMPLIANCE`; `ntf_*`: `UNIQUE(source_event_id, recipient_id)` и `CHECK (NOT is_mandatory_immediate OR coalescing_key IS NULL)` |
| **`integration`** | Ежедневно партиционированные `events`, `deliveries` (NO DEFAULT, ретенция 7д, leaf `fillfactor=70`, `autovacuum_parallel_workers=2`), `carrier_{outbox,inbox,intents}`, `worker_leases` | Доступ строго через `SECURITY DEFINER` (`integration.appendevt`, `ackdelivery`, `consumer_diagnostics_v1`, `replay_dlq_v1`); `tx_id < pg_snapshot_xmin()`; отдельный счётчик `out_of_order_deferrals` не сжигает `MAX_ATTEMPTS = 12`; Equal Jitter `[B/2, B]`; `IntentWorker` (`DEFAULT_LIMIT=1`) переводит протухший `submitting` строго в `uncertain` |

---

## 3. Ключевые потоки, транспорт Realtime, шина событий и контракты

```mermaid
sequenceDiagram
    participant Caller as "User / crm-core / office-files"
    participant ED as "comms-social (EntityDiscussions)"
    participant PG as "Tenant PG 19 (comms + integration)"
    participant Relay as "IntentWorker / Outbox Relay"
    participant REV as "Laravel Reverb (:8081)"

    Caller->>ED: "POST /api/v1/comms/discussions/{type}/{id}/messages"
    ED->>Caller: "Tx0 3-Tier ACL (X-Entity-Cap -> Redis acl:u_ep -> Wire <=150ms)"
    Caller-->>ED: "Allow + acl_version"
    ED->>PG: "TX1: advisory_xact_lock + ON CONFLICT DO SELECT + FOR SHARE + append msg + intent"
    Note over ED,REV: "Zero network IO inside DB::transaction (I-4)"
    Relay->>PG: "Claim intent (submitting -> commit) + fence current acl_version"
    Relay->>REV: "Broadcast to chatom.tenant.{acc}.ent.{id}.v{acl_version}"

    Caller->>PG: "Domain Event: access.acl_revoked or access.active_role.switched"
    Relay->>PG: "TX: FOR NO KEY UPDATE acl_version++ + enqueue clear intent + ackdelivery"
    Relay->>REV: "Send clear on old v1 + UsersTerminateController on role switch (<=5s, 0 bytes leak)"
```

Полная трассировка сценариев и контрактов: [`../specs/flows/04-comms-feed-reverb-and-audit.md`](../specs/flows/04-comms-feed-reverb-and-audit.md), [`../specs/contracts/05-comms-social-reverb-audit.md`](../specs/contracts/05-comms-social-reverb-audit.md).

1. **Ленивое создание `msg_entity_channels`, 3-уровневый ACL, FTS и AI-боты (`ADR-046`, `ADR-048`):**
   - 5-шаговый безгоночный протокол: Tx0 ACL и отказ по архиву (`409 entity_archived`) → fast-path `SELECT` → `pg_advisory_xact_lock(hashtextextended(...))` → победитель создаёт канал и выполняет PG 19 `INSERT ... ON CONFLICT DO SELECT RETURNING ..., (OLD.id IS NULL)` (`useReadPdo: false`) → идемпотентные подписки `msg_entity_subscriptions` (0 сиротских каналов, 0 `23505`).
   - 3-уровневый `CrmEntityChannelPolicy`: L1 `X-Entity-Cap` (45с) → L2 Redis `acl:dec:*` с O(1) сбросом через `INCR acl:u_ep:{uid}` → L3 Wire `/internal/v1/{crm|tasks|vaulter}/access/evaluate` (`<= 150ms`, fail-closed `503`).
   - Unread-масштабирование: sequence-delta (`1×` write amp) в `MessengerSpace` и разреженный покрывающий индекс `msg_entity_subscriptions` (`< 50ms` при 50k сделок). `@mentions` никогда не добавляют неавторизованных пользователей в наблюдатели сущности.
   - Двухфазный ACL-safe FTS (`comms.msg_search_index`, строго `websearch_to_tsquery`): Фаза 1 RLS-кандидаты (`<= 200`) → Фаза 2 онлайн batch-ACL под `active_role_id` **до** `ts_headline`. AI-боты применяют Pre-Retrieval Dual-Narrowing (`AudienceVisibleFloor` + `ai.ai_pii_map` 152-ФЗ) и прерывают слот целиком при нарушении любой цитаты.
2. **Омниканальность, 4-слойный барьер `internal_whisper` (`L3-30`) и управляемые Outbound Webhooks (`L3-34`):**
   - Queue-First webhook ingress (`< 200ms`, дедупликация по верифицированному provider delivery ID, `L1-24`), `OmnichannelConnectorSpi` (TG/WA/Email/Telephony/Webchat), H2/H3 резолвинг в CRM (`/internal/v1/crm/resolve-inbound-conversation`, без авто-слияния), WA 24h окно и приоритетная загрузка медиа `< 5 мин`, TG Lua GCRA, Standard Webhooks HMAC-SHA256, SSRF IP-pinning (`CURLOPT_RESOLVE`, блок IPv4-mapped IPv6/NAT64/CGNAT/IMDS).
   - **4-слойный барьер `internal_whisper` (`L3-30`):** (1) раздельные эндпоинты `/reply` (`comms.omnichannel.reply`) vs `/whisper` (`comms.omnichannel.whisper`); (2) **единый канонический иммутабельный дискриминатор `message_kind = 'internal_whisper'`**, из которого детерминированно выводятся `visibility = 'internal_only'` и `egress_eligible = false` (отклоняя любые расходящиеся значения при постановке в очередь); (3) PG `CHECK` на `msg_omnichannel_delivery_log` (`23514`); (4) жёсткий assert в `OmnichannelOutboundRelay`, Proxyma, outbound webhooks и Webchat (`0` байт egress + P1 alert).
   - **Управляемые клиентские Outbound Webhooks (`/api/v1/webhooks/*`, `comms.webhook_{subscriptions,deliveries,dlq}`, `webhook.*`, `L1-24`, `L2-31`, `L3-34`):** гейтируются `comms.webhooks.enabled` (Pro+) и `integrations.webhook.manage`; доставляются строго вне DB TX через `packages/outbox` → Wire **`POST /internal/v1/proxyma/deliver-webhook`** (SSRF/IP-pinning, GCRA, Circuit Breaker) с побайтово фиксированным HMAC-SHA256 входом **`"{timestamp}.{delivery_id}.{raw_body}"`**, двойной ротацией секрета, DLQ и идемпотентным replay.
3. **Laravel Reverb (канонический MVP) и триггерный шов Centrifugo (`ADR-047`, `L1-23`, `L3-12`, `L3-31`):**
   - **Единый билдер каналов (`L3-31`):** кастомный публичный `ChannelNamer` используется идентично при постановке в очередь, авторизации, ротации и доставке и возвращает голые имена с обязательным tenant-префиксом **`chatom.tenant.{account_hex}.{space}.{id}.v{acl_version}`** (`{space} IN ('msg','ent','omni')`; Laravel добавляет `private-`/`presence-`); пользовательские/служебные и feed-каналы: `private-acc.{account_hex}.user.{uid}`, `private-acc.{account_hex}.{company|dept|group}.{id}`, `private-acc.{account_hex}.webchat.{session_id}`. `REVERB_APP_SECRET` изолирован строго в `apps/comms-social`.
   - **Явная аутентификация пользователя (`/broadcasting/user-auth`, `L1-23`) и `acl_version`-ограждение поздних отправок (`L3-12`):** рядом с `/broadcasting/auth` (`/api/v1/realtime/auth`) регистрируется **`POST /broadcasting/user-auth`** (`pusher:signin`) с серверной генерацией `reverbUserKey` и запретом защищённых подписок до успешного user-auth. Ротация `v{acl_version}` сериализуется в PG 19 (`FOR SHARE` vs `FOR NO KEY UPDATE`), а `IntentWorker` **ограждает каждую `pending` и `uncertain` отправку по текущему `acl_version` непосредственно перед внешним HTTP-запросом в Reverb** (устаревшие `v1`-интенты немедленно абортятся — 0 байт утечки на старый сокет; чувствительное содержимое доставляется через актуально авторизованный fetch). При смене роли/удалении вызывается серверный **`UsersTerminateController`** (`POST /apps/{appId}/users/{reverbUserKey}/terminate_connections`). `BroadcastPrivacy` на `withoutMembers()` пространствах блокирует user-targeted push внутри `Chatom`, поэтому все `clear`-доставки идут через host `msg_realtime_publish_intents` (`UNIQUE(source_event_id, recipient_id)` с колонкой `disposition`, `L3-31`). Реконнект — jittered backoff + батчевый `POST /api/v1/comms/sync/bootstrap`.
   - **Trigger-Gated Seam:** переход на **Centrifugo `>= 6.9`** активируется строго при измеренном пороге `> 200` одновременных non-WS HTTP SSE-клиентов (0 FPM-pinned SSE, 0 PG `LISTEN/NOTIFY`).
4. **Гибридная лента, governance `requires_ack`, анонимные опросы и уведомления (`ADR-049`, `ADR-051`):**
   - `social.feed_stream_entries` (36.5k строк/год при любом $N$) выдаёт 3 секции на странице 1 (`sticky_mandatory_ack`, `sticky_pinned <= 10`, keyset `items`). Поиск под `FORCE RLS` использует узкую `SECURITY DEFINER` `social.search_feed_ids_v1()` (проверяет `flexcrm.account_id`, **вычисляет/пересекает членство в отделах и группах внутри хелпера** по `org_department_members`/`sck_group_members`, возвращает `rank numeric` без `real`/`float`; гидратация под `FORCE RLS`, `L2-20`/`L2-39`).
   - `requires_ack` (`#6`/`#7`) сопровождается динамическим `feed_announcement_targets` (HR-события `<= 60s`, не мутирует `acknowledged`) + `WakeupDriver` напоминаниями `soc.ack_reminder` (`P4.4 → P6.3`, `is_mandatory_immediate = true`, обход дайджестов и `quiet_hours`).
   - Уведомления (`ADR-051`): pre-ACK запись `ntf_notifications` + `ntf_realtime_delivery_intents` (`UNIQUE(source_event_id, recipient_id)`) в одной TX с `ackdelivery`; гибридный fan-out (`channel_broadcast` `<= 8192 B` за 1 вызов Reverb `30–80ms` + батчи по 500 строк Inbox; персональные чанки `<= 100` каналов; Circuit Breaker; `> 5m` → `expired_stale`).
5. **Иммутабельный аудит, NATS-шов и 6-фазное GDPR/152-ФЗ стирание (`ADR-003`, `ADR-050`, `ADR-052`, `L3-32`):**
   - `audit.sys_audit_log` (`ADR-050`): zero-gap SIEM/Merkle-поллинг по `(tx_id, seq) < pg_snapshot_xmin()`, `AuditMerkleSealer` (60с / 10k строк, RFC 6962 + Ed25519), холодный архив (`DETACH CONCURRENTLY` → PG 19 `COPY ... FORMAT json` → zstd+SHA-256 → S3 Object Lock `COMPLIANCE`), 3-слойная совместимость с 152-ФЗ (Zero-PII allowlist `AuditRedactor` + опц. Enterprise DEK crypto-shredding + сертификаты RKN #179 на 3 года).
   - Шов брокера `packages/outbox` (`ADR-003`): при `> 200–500 eps` или `oldest_pending_age_ms > 1000ms` (15 мин) включается **64-шардовый NATS JetStream** (7-токенные subjects `flexcrm.v1.evt.<domain>.<account_hex>.<event>` → `FLEXCRM_EVT_S00..S63`, 0 изменений в домене).
   - **6-фазное fail-closed стирание (`POST /internal/v1/comms/erase-subject-data`, `ADR-052`, `L3-32`):** (1) Preflight всех 3 Spaces + Vaulter + KnowKit + Reverb (ошибка → `503`, 0 мутаций); (2) `terminate_connections` + сброс кэшей/presence; (3) Wire **`POST /internal/v1/office-files/nodes/request-erasure`** с сохранением per-cell квитанции (`accepted | completed | legally_held`; на **`423 Locked` [402-ФЗ ст. 29]** файл сохраняется, фиксируется в `held_artifacts[]`, автор заменяется на `deleted_user_sentinel`); (4) батчевое (500) стирание/анонимизация сообщений + `Posts::erase()` с редактированием исторических `post_revisions`; (5) очистка реакций/упоминаний/слотов/`msg_search_index`/`ai.ai_pii_map` + Wire **`POST /internal/v1/knowkit/erasure/purge-subject`**; (6) подписанная JCS-квитанция (`msg_erasure_receipts` + `sys_audit_log`) и сертификат РКН №179 выдаются **строго после терминального завершения всех клеток** (`completed | legally_held`).

### Сводка API и канонических 2-сегментных MCP-инструментов
Полные схемы REST v1, Wire RPC, AsyncAPI 3.0 и JSON Schema MCP: [`../specs/contracts/05-comms-social-reverb-audit.md`](../specs/contracts/05-comms-social-reverb-audit.md) и [`../specs/access/04-endpoint-and-mcp-authorization-matrix.md`](../specs/access/04-endpoint-and-mcp-authorization-matrix.md).
- **Public REST v1:** `/api/v1/comms/{direct,channels,messages,discussions,omnichannel/*/reply,omnichannel/*/whisper,attachments,sync/bootstrap}`, **`/api/v1/webhooks/{subscriptions,deliveries,deliveries/*/replay}`**, `/webhooks/omni/*`, `/api/v1/feed/{posts,posts/*/ack,polls/*/vote,groups}`, `/api/v1/activity-stream`, `/api/v1/audit/{events,events/*/proof,exports}`, `/api/v1/notifications`, `/api/v1/realtime/auth`, **`/broadcasting/user-auth`**.
- **Internal Wire (`POST /internal/v1/comms/...`):** `ensure-entity-channel`, `revoke-entity-channel-access`, `append-audit-record`, `dispatch-notification-batch`, **`erase-subject-data`** (плюс исходящий вызов `POST /internal/v1/proxyma/deliver-webhook`; JCS `jcs-sha256-v1:`, `pg_try_advisory_xact_lock` → `409`, `FlexCrm-Deadline-Remaining-Ms`).
- **AsyncAPI Events:** `comms.*`, `soc.*` (`soc.poll.voted` строго с неатрибутируемым конвертом), `ntf.*`, `audit.*`, **`webhook.*`**.
- **Канонические boundary-free MCP-инструменты (без `tenantId`/`companyId`/`actorId`/`activeRoleId`/`grants`):**
  - *Read (13):* `comms.list_channels`, `comms.read_messages`, `comms.search_messages`, `comms.get_entity_discussion`, `soc.list_feed`, `soc.get_post`, `soc.search_feed`, `soc.list_groups`, `soc.get_ack_report`, `soc.get_poll_results`, `audit.query_events`, `audit.verify_merkle_proof`, `ntf.list_notifications`.
  - *Mutate (HITL `ConfirmationGate` 5m + `at1:` JCS 24h; исключение — `comms.write_agent_reply_slot` в собственный триггерный слот и self-service `ntf.mark_read`/`ntf.update_preferences`):* `comms.post_message`, `comms.open_direct`, `comms.post_entity_comment`, `comms.post_omnichannel_whisper`, `comms.send_omnichannel_reply`, `comms.create_poll`, `comms.write_agent_reply_slot`, `soc.create_post`, `soc.publish_company_announcement` (без обхода `ai.*`), `soc.acknowledge_announcement`, `soc.create_poll`, `soc.vote_poll`, `soc.create_group`, `soc.manage_group_member`, `audit.export_compliance_bundle`.

---

## 4. Тарифы, ролевой доступ, Failure Modes и Release-Blocker инварианты

Полная матрица квот, прав и CI-гейтов: [`../specs/access/01-tariff-catalog-and-quotas.md`](../specs/access/01-tariff-catalog-and-quotas.md), [`../specs/access/02-rbac-abac-and-role-switching.md`](../specs/access/02-rbac-abac-and-role-switching.md), [`../specs/safety/02-domain-security-and-ai-invariants.md`](../specs/safety/02-domain-security-and-ai-invariants.md).

| Тарифный ключ (`Tariffler`) | Класс | Дефолт / Тир | Точка контроля (`exemptsSuperAdmin: false`) |
|---|---|---|---|
| `comms.messenger.enabled` / `soc.feed.enabled` | A | Standard+ | `TariffEntitlementRestriction` + `ActionAuthorizer` |
| `comms.voice_messages.enabled` / `comms.webhooks.enabled` / `soc.announcements.requires_ack` | A | **Pro+** | Tx0 `VoiceMessagePolicy` / `WebhookEndpointController` / `PublishPost` |
| `soc.groups_max` / `soc.post_attachments_max` / `soc.poll_options_max` | C | `50` / `10` / `10–50` *(физический потолок БД `1..50`)* | `access.consume_entity_quota_v1` + валидаторы |
| `audit.retention_days` | A / Param | `90 / 365 / 1825` | Партиционирование `sys_audit_log` + S3 Object Lock |

- **Active Role Switching (`ADR-020`, `ADR-047`):** `access.active_role.switched` инкрементирует `acl:u_ep:{uid}`, очищает бейджи, шлёт `disposition = 'clear'` и вызывает Reverb `UsersTerminateController` (`<= 5s`). Одобрение заявок в группу проверяется по `sck_group_members.role`, не глобальным ключом.
- **Обязательные 20 тест-сьютов приёмки Phase 06 (`R07 T-01..T-12`, `R08 T-01..T-08`):**
  - Анонимные опросы (`#5`, `k >= 5` даже для админа, UUIDv4 ballots, шредирование ключа, триггер `23514`); `requires_ack` (`#6` `422`/`23514`, `#7` 20-way race-free CTE ack); `#8` Deptrac + `42501` на `crm.crm_timeline`.
  - 5-way `pcntl_fork` первый комментарий сущности (0 сирот, 0 `23505`); модифицированный WS-клиент получает 0 байт после ротации `v1 → v2` и смены роли; 4-слойный барьер `internal_whisper`; AI Pre-Retrieval Dual-Narrowing (`AudienceVisibleFloor`).
  - Crash-safe Reverb 250/500 fan-out и `IntentWorker` OOM exit `134` → `uncertain`; `out_of_order_deferrals` сохраняет `attempts = 0`; `sys_audit_log` `42501` + 1-byte Merkle tamper + zero-gap `pg_snapshot_xmin()` + `DETACH CONCURRENTLY` под 200 INSERT/s; 6-фазное стирание (preflight fail `503` + Vaulter `423`); ClamAV `ECANCELED` → `503`, SSRF `::ffff:169.254.169.254`/`100.64.0.1` → 0 пакетов; ACL-safe FTS (0 `ts_headline` без прав).

---

## 5. Закрытие открытых вопросов Pre-Research (100% закрыто)

| Исходный открытый вопрос | Принятое решение и закрепление |
|---|---|
| 1. `SocKit` Pre-1.0 vs fallback, «Моя лента», партиционирование `sys_audit_log`, 10k+ fan-out | Закрыто в [`ADR-048`, `ADR-049`, `ADR-050`, `ADR-051`](../decisions/06-comms-messenger-feed-audit.md): гейт G1–G6 + `ChatomFeed` + `rls_mode='enforced'` на `social.sck_*`, `feed_stream_entries` + `search_feed_ids_v1()`, месячный `sys_audit_log` без DEFAULT + `DETACH CONCURRENTLY` + Merkle, гибридный `channel_broadcast` Reverb |
| 2. L2 RLS для `chatom_*`, мгновенная ревокация WS, GDPR-стирание, прунер AI-слотов | Закрыто в [`ADR-045`, `ADR-046`, `ADR-047`, `ADR-052`](../decisions/06-comms-messenger-feed-audit.md): 3 статических Space + RLS на `comms.msg_*`, ротация `v{acl_version}` + `/broadcasting/user-auth` + `UsersTerminateController`, 6-фазный оркестратор с Vaulter `423`, host `RetentionPruner` (`state='committed'`) |
| 3. Инвалидация WS и ACL-кэша при `POST /api/v1/auth/switch-role` | Закрыто в [`ADR-020`](../decisions/03-access-roles-tariffs.md) и [`ADR-047`](../decisions/06-comms-messenger-feed-audit.md): `INCR acl:u_ep` + `disposition='clear'` + `UsersTerminateController` + jittered `POST /comms/sync/bootstrap` |
| 4. Границы upstream-PR `Chatom` и `SocKit` | Закрыто в [`../specs/safety/03-upstream-packages-pr-blueprint.md`](../specs/safety/03-upstream-packages-pr-blueprint.md) (`P0.6` в [`phase-00`](../phases/phase-00-runtime-and-upstream-prs/PHASE.md)): PHP `<8.7` + `Messages::purge()` в `chatom`; `PR #1 readMany`, `PR #2 OutboxResourceGuard`, `PR #3 Posts::erase` (редакция исторических ревизий + `body=NULL`) + `rls_mode='enforced'` в `sockit` |
