# Доменная книга 06: Мессенджер, Уведомления, Лента, Аудит, 152-ФЗ Erasure и Laravel Reverb (`apps/messenger` & `apps/feed`)

> **Файл:** `domains/06-messenger-notifications-feed-audit-and-reverb.md`  
> **Клетки:** `apps/messenger` (`flexcrm/app-messenger`) и `apps/feed` (`flexcrm/app-feed`)  
> **Модули:** `modules/messenger/{Messenger,Notifications}` и `modules/feed/{Feed,Audit}`  
> **Каноническая база:** `plan-new/DECISIONS.md` (`ADR-N01..N12`, `ADR-N28..N36`, `CF-01..CF-22`) · `artifacts/10-deep-research-11-cell-topology.md` · `artifacts/05-synthesis-entity-messenger-access-settings.md`  
> **Статус:** Нормативная спецификация. При расхождениях между ранними отчётами и `DECISIONS.md` действует верховный канон `DECISIONS.md`.

---

## 1. Архитектура двух клеток и точная двухуровневая структура папок

Консилиум закрепляет **6 физически изолированных макро-клеток** (`central`, `crm`, `files`, `messenger`, `feed`, `ai`) (`ADR-N07`). Откат к объединённой клетке `comms` запрещён: `messenger` (stateful WebSocket/Reverb, latency-sensitive переписка и омниканал) и `feed` (read-heavy корпоративная лента, outbox relay, WORM-аудит, Outbound Webhooks, 152-ФЗ Erasure) имеют несовместимые профили нагрузки, разные доверенные зоны секретов и полностью дизъюнктные PG-схемы, роли и Redis-пространства.

```mermaid
flowchart TB
    subgraph CELL_MSG["Клетка: apps/messenger (flexcrm/app-messenger, App\\)"]
        direction TB
        M_NTF["modules/messenger/Notifications\nFlexCrm\\Modules\\Notifications\\\nSchema: notifications"]
        M_MSG["modules/messenger/Messenger\nFlexCrm\\Modules\\Messenger\\\nSchema: messenger"]
        REVERB["Laravel Reverb (:8081, ext-uv)\nRedis DB 4 (messenger_reverb_)\nRedis Lua Circuit Breaker"]
        M_MSG -->|depends_on| M_NTF
        M_MSG <--> REVERB
        M_NTF <--> REVERB
    end

    subgraph CELL_FEED["Клетка: apps/feed (flexcrm/app-feed, App\\)"]
        direction TB
        M_FEED["modules/feed/Feed\nFlexCrm\\Modules\\Feed\\\nSchema: feed (pure SocKit, 0 Chatom)"]
        M_AUDIT["modules/feed/Audit\nFlexCrm\\Modules\\Audit\\\nSchemas: audit (+ Webhooks, Erasure),\nintegration (SECURITY DEFINER API)"]
        M_AUDIT -->|depends_on: FeedSubjectErasure| M_FEED
    end

    CELL_FEED -- "Wire RPC: messenger.notifications.dispatch_batch\n(announcement fanout <= 50)" --> CELL_MSG
    CELL_FEED -- "Wire RPC: messenger.erasure.{purge_subject,get_status}" --> CELL_MSG
    CELL_MSG -- "Wire RPC: crm.access.*, crm.entities.*, files.*" --> OTHER_CELLS["crm / files / central"]
    CELL_FEED -- "Wire RPC: ai.proxyma.deliver_webhook,\nfiles.nodes.request_erasure,\nai.knowkit.purge_subject" --> AI_FILES["ai / files / crm / central"]
```

### 1.1 Точная двухуровневая структура директорий (`ADR-N08`)

По закону `ADR-N08` все модули располагаются строго на глубине `modules/<cell>/<Module>/src/{Domain,Application,Infrastructure,Presentation}` без плоских `modules/{messenger,notifications,feed,audit}/src` и без привязки имени клетки внутри PHP namespace.

```text
apps/
├── messenger/                                  # Composer: flexcrm/app-messenger | PSR-4: App\
│   ├── bootstrap/
│   │   ├── app.php                             # DB_DATABASE=messenger, search_path=messenger,notifications,integration,ext,pg_temp
│   │   └── providers.php                       # Chatom*, Messenger*, Reverb*, Notifications*, MessengerFeaturesServiceProvider
│   ├── config/
│   │   ├── database.php                        # Redis prefix='messenger_', cache/default DB 0, central DB 1, sess DB 2, reverb_state DB 4
│   │   ├── reverb.php                          # Scaling channel: flexcrm:messenger:reverb
│   │   └── runtime.php                         # CellRuntimeBindings (cells из compiled manifest, S17)
│   ├── database/migrations/                    # Выполняет строго messenger_migrator
│   │   ├── 2026_06_01_000001_create_messenger_chatom_three_spaces_tables.php
│   │   ├── 2026_06_01_000002_create_messenger_host_msg_tables_and_rls.php
│   │   ├── 2026_06_02_000001_create_messenger_entity_discussions_tables.php
│   │   ├── 2026_06_05_000001_create_notifications_and_realtime_intents_tables.php
│   │   └── 2026_06_06_000001_create_messenger_erasure_executions_and_policies.php
│   ├── routes/console.php                      # notifications:consume, messenger:intents:reconcile, messenger:retention:prune
│   ├── composer.json
│   └── service.json
│
└── feed/                                       # Composer: flexcrm/app-feed | PSR-4: App\
    ├── bootstrap/
    │   ├── app.php                             # DB_DATABASE=feed, search_path=feed,audit,integration,ext,pg_temp
    │   ├── providers.php                       # Строго 4 провайдера: CompanyFeedServiceProvider, SocKitBindings, EventsAuditServiceProvider, FeedFeaturesServiceProvider
    │   ├── ErasureBindings.php                 # Audit/Erasure + FeedSubjectErasure + Wire клиенты (0 Chatom/Reverb)
    │   └── FeedFeaturesServiceProvider.php     # CellRuntimeBindings (cell='feed', peers=['crm','files','messenger','ai'])
    ├── config/
    │   ├── broadcasting.php                    # Автономный ['default' => 'null', ...] (без require modules/notifications)
    │   ├── database.php                        # Redis prefix='feed_', без reverb_state DB 4
    │   └── runtime.php
    ├── database/migrations/                    # Выполняет строго feed_migrator
    │   ├── 2026_06_03_000001_create_feed_sockit_panel_tables.php
    │   ├── 2026_06_03_000002_create_feed_host_posts_polls_activity_and_rls.php
    │   ├── 2026_06_04_000001_create_audit_worm_partitioned_log_and_merkle_tables.php
    │   ├── 2026_06_06_000001_create_audit_erasure_jobs_and_receipts_tables.php
    │   └── 2026_06_06_000002_create_audit_outbound_webhooks_and_dlq_tables.php
    ├── routes/console.php                      # audit:*, feed:*, integration:*, outbox:reconcile
    ├── composer.json                           # 0 пакетов axiomasoft/chatom*
    └── service.json

modules/
├── messenger/
│   ├── Messenger/                              # Composer: flexcrm/mod-messenger | PSR-4: FlexCrm\Modules\Messenger\
│   │   ├── composer.json
│   │   ├── src/
│   │   │   ├── Domain/
│   │   │   │   ├── Contracts/                  # Чистые ролевые имена без суффиксов: EntityAclAuthority, RealtimeBroker, ...
│   │   │   │   ├── Discussions/                # DiscussionAccessState (4-фазный автомат), EntityChannel, EntitySubscription
│   │   │   │   ├── Omnichannel/                # MessageVisibility (internal_only, internal_whisper, external_client), SecurityTaint
│   │   │   │   └── Erasure/                    # Локальные доменные модели участника erasure
│   │   │   ├── Application/
│   │   │   │   ├── Actions/                    # *Action::execute(Input, OperationContext): Output (#[\NoDiscard], #[Operation], #[Expose*])
│   │   │   │   ├── Queries/                    # *Query::execute(...) (#[\NoDiscard])
│   │   │   │   ├── Services/                   # EnsureEntityDiscussionService, ChannelAuthorizationService, ...
│   │   │   │   └── Contracts/                  # Прикладные порты без *Port/*Interface
│   │   │   ├── Infrastructure/
│   │   │   │   ├── Acl/                        # UniversalEntityAclAuthority (Tx0)
│   │   │   │   ├── Chatom/                     # Адаптеры 3 пространств Chatom (msg/ent/omni)
│   │   │   │   ├── Outbox/                     # FencedConsumers (18 событий, без фильтра producerCell !== 'comms')
│   │   │   │   ├── Realtime/                   # ResilientReverbRealtimePublisher + Redis Lua CB
│   │   │   │   ├── Omnichannel/                # OmnichannelEgressWorker (S05 -> Proxyma)
│   │   │   │   ├── Erasure/                    # MessengerSubjectErasureHandler (локальная очистка messenger + notifications + Reverb)
│   │   │   │   └── Repositories/               # PgEntityChannelRepository, PgEntitySubscriptionRepository, ...
│   │   │   └── Presentation/
│   │   │       ├── Http/
│   │   │       │   ├── Controllers/            # RealtimeSyncController и тонкие адаптеры OperationPipeline
│   │   │       │   └── Middleware/             # RequireMessengerTariff, RequireOmnichannelWebhookEntitlement (перенесены из Erasure!)
│   │   │       ├── Wire/                       # EntityDiscussionWireController, MessengerErasureWireController
│   │   │       └── Broadcasting/               # Маршрутизация каналов через ChannelAuthorizationService
│   │   └── tests/{Unit,Integration}/
│   │
│   └── Notifications/                          # Composer: flexcrm/mod-notifications | PSR-4: FlexCrm\Modules\Notifications\
│       ├── composer.json
│       ├── src/
│       │   ├── Domain/
│       │   │   ├── Contracts/                  # DigestMailer, NotificationRepository, PreferenceStore
│       │   │   └── Entities/                   # Notification, DigestBucket, EmailIntent
│       │   ├── Application/
│       │   │   ├── Actions/                    # DispatchNotificationBatchAction, MarkNotificationReadAction, ...
│       │   │   ├── Queries/                    # ListInboxNotificationsQuery, GetQuietHoursQuery, ...
│       │   │   └── Services/                   # DigestDeliveryPipeline
│       │   ├── Infrastructure/
│       │   │   ├── Outbox/                     # NotificationEvents (принимает feed и messenger)
│       │   │   ├── Workers/                    # NotificationOutboxWorker (FaultIsolatedWorkerLoop), DigestMailerWorker
│       │   │   └── Repositories/               # PgNotifications, PgDigestBuckets, PgEmailIntents, PgGroupMembersRef
│       │   └── Presentation/
│       │       ├── Http/
│       │       └── Wire/                       # NotificationDispatchWireController (/internal/v1/notifications/dispatch-batch)
│       └── tests/{Unit,Integration}/
│
└── feed/
    ├── Feed/                                   # Composer: flexcrm/mod-feed | PSR-4: FlexCrm\Modules\Feed\
    │   ├── composer.json                       # 0 axiomasoft/chatom
    │   ├── src/
    │   │   ├── Domain/
    │   │   │   ├── Contracts/                  # CompanyFeedStore, FeedSubjectErasure, PollRepository
    │   │   │   └── ValueObjects/               # FeedRichDocument (~20 LOC замена MessageDocument::fromPlainText)
    │   │   ├── Application/
    │   │   │   ├── Actions/                    # PublishFeedPostAction (Tx1=SocKit вне внешней Tx -> Tx2 проекция), VotePollAction, ...
    │   │   │   ├── Queries/                    # ListFeedQuery, GetPollResultsQuery, GetAckReportQuery
    │   │   │   └── Services/                   # FeedAnnouncementFanoutService
    │   │   ├── Infrastructure/
    │   │   │   ├── SocKit/                     # SocKitPostStore, SocKitGate (G1-G6 зелёные), SocKitBindings
    │   │   │   ├── Outbox/                     # FeedEventConsumer, SckOutboxRelay
    │   │   │   ├── Jobs/                       # FeedAnnouncementFanoutJob (<=50 user_id -> Wire messenger.notifications.dispatch_batch)
    │   │   │   ├── Erasure/                    # LocalFeedSubjectErasure (реализует FeedSubjectErasure для Audit/Erasure)
    │   │   │   ├── Providers/                  # Единый CompanyFeedServiceProvider (дубль удалён)
    │   │   │   └── Repositories/               # PgFeedEvents (без импорта OutboundWebhookOutboxConsumer), PgFeedPolls
    │   │   └── Presentation/
    │   │       ├── Http/
    │   │       └── Wire/
    │   └── tests/{Unit,Integration}/
    │
    └── Audit/                                  # Composer: flexcrm/mod-audit | PSR-4: FlexCrm\Modules\Audit\
        ├── composer.json
        ├── src/
        │   ├── Domain/
        │   │   ├── Contracts/                  # AuditLogRepository, MerkleRootSealer, WebhookDeliveryGateway, ErasureCellClient
        │   │   └── Models/                     # AuditRecord, MerkleRoot, ErasureJob, WebhookSubscription
        │   ├── Application/
        │   │   ├── Actions/                    # AppendAuditRecordAction, SealMerkleRootAction
        │   │   ├── Queries/                    # QueryAuditEventsQuery, VerifyMerkleProofQuery
        │   │   ├── Webhooks/                   # Перенесено из modules/messenger (Actions, Services, Contracts, DeliveryResult)
        │   │   └── Erasure/                    # Перенесено из modules/feed (6-фазный оркестратор 152-ФЗ)
        │   ├── Infrastructure/
        │   │   ├── Repositories/               # AuditSchema (SECURITY DEFINER + PG 19 MAINTAIN), PgAuditLog, PgMerkleRoots
        │   │   ├── Transport/                  # PostgresOutboxEventPublisher, NatsJetStreamEventPublisher (декларативный роутинг outbox)
        │   │   ├── Webhooks/                   # AesWebhookSecretCipher, OutboundWebhookOutboxConsumer, OutboundWebhookWorker, WireProxymaWebhookDelivery, PgWebhook*Store, OutboundWebhookBindings
        │   │   └── Erasure/                    # WireErasureMessenger, WireErasureFiles, WireKnowKitSubjectPurge, PgErasureJobs/Receipts/Certificates
        │   └── Presentation/
        │       ├── Http/
        │       │   ├── AuditController.php
        │       │   ├── Webhooks/               # WebhookController
        │       │   └── Erasure/                # ErasureController
        │       └── Wire/                       # /internal/v1/audit/append-record, /internal/v1/erasure/erase-subject-data
        └── tests/{Unit,Integration}/
```

### 1.2 Каноны нейминга, графа зависимостей, ролей и ошибок для обеих клеток (`DECISIONS.md`)

| Ось | Канон `messenger` (`Messenger`, `Notifications`) | Канон `feed` (`Feed`, `Audit`) |
|---|---|---|
| **Composer пакетов** | `flexcrm/app-messenger`, `flexcrm/mod-messenger`, `flexcrm/mod-notifications` | `flexcrm/app-feed`, `flexcrm/mod-feed`, `flexcrm/mod-audit` |
| **PSR-4 модулей** | `FlexCrm\Modules\Messenger\`, `FlexCrm\Modules\Notifications\` | `FlexCrm\Modules\Feed\`, `FlexCrm\Modules\Audit\` |
| **PG 19 схемы (1:1)** | `messenger`, `notifications` | `feed`, `audit`, `integration` |
| **PG 19 роли (10 из 33)** | `messenger_{owner,migrator,maintenance,runtime,worker}` | `feed_{owner,migrator,maintenance,runtime,worker}` |
| **PG `search_path`** | `messenger,notifications,integration,ext,pg_temp` | `feed,audit,integration,ext,pg_temp` |
| **Cross-cell `USAGE`** | `['public','ext','org','access','integration']` (0 прав на `feed`/`audit`) | `['public','ext','org','access','integration']` (0 прав на `messenger`/`notifications`) |
| **Redis префикс** | `messenger_` (cache/default DB 0, central DB 1, sess DB 2, `reverb_state` DB 4) | `feed_` (cache/default DB 0, central DB 1, sess DB 2; `reverb_state` удалена) |
| **Секреты** | `/run/secrets/messenger/{wire,entitlements,cas,omnichannel,reverb_app_secret}` | `/run/secrets/feed/{wire,entitlements,audit,erasure,webhooks,polls}` |
| **Очереди** | `messenger:{messages,omnichannel,realtime-intents,notifications-dispatch,erasure-purge}` | `feed:{social-fanout,audit-merkle-seal,erasure-152fz,webhooks-outbound,tenant-outbox-relay}` |
| **Deptrac DAG** | `Notifications -> []`; `Messenger -> [Notifications]` | `Feed -> []`; `Audit -> [Feed]` *(только контракт `FeedSubjectErasure`)* |
| **Модель ошибок** | Единый `FlexChassis\Kernel\Problem\DomainProblem` (`<domain>.<snake_reason>`) + `ProblemProjector` | Единый `FlexChassis\Kernel\Problem\DomainProblem` (включая замену локального `WebhookProblem`) |
| **Wire заголовки** | `FlexCrm-*` без `X-` (`FlexCrm-Context`, `FlexCrm-Signature`, `FlexCrm-Content-Digest`, `FlexCrm-Operation-Id`, `FlexCrm-Idempotency-Key`, `FlexCrm-Deadline-Remaining-Ms`, `FlexCrm-Replayed`, `FlexCrm-Contract-Hash` + `traceparent`), обязательная HMAC-подпись 4xx/5xx | То же |

---

## 2. Полное устранение 14 точек рассинхрона сплита `comms`

Незавершённый сплит `comms -> messenger + feed` оставил перекрёстные PSR-4 маппинги, общие PG-роли `comms_social_*`, `Chatom` внутри `apps/feed` и cross-schema SQL. Ниже — полная матрица закрытия всех **14 точек рассинхрона** (с учётом двухуровневой раскладки `ADR-N08`).

| # | Артефакт и фактический дефект | Каноническое устранение |
|---|---|---|
| **1** | Брошенная директория `apps/comms/` (`storage/runs/*/logs/laravel.log`) на диске | Удалить `rm -rf apps/comms`; добавить проверку в `tools/bin/sync-cells --check`: множество директорий в `apps/*` строго равно `cells[].id` в `architecture/manifests/cells.json`. |
| **2a** | `modules/messenger/.../composer.json`: коллизия имени пакета с `apps/messenger/composer.json` и 3 PSR-4 строки для `FlexCrm\Modules\Audit\*\Webhooks\` | Переименовать пакет в `"flexcrm/mod-messenger"`; раскладка `modules/messenger/Messenger/`; удалить `Audit\*\Webhooks` из PSR-4; перенести 23 файла `Webhooks` в `modules/feed/Audit/src/*/Webhooks/`. |
| **2b** | `apps/messenger/composer.json`: маппит `Audit\*\Webhooks` и напрямую автолоадит `Audit\Domain` и `Audit\Infrastructure\Security` из `modules/audit` | Удалить все 5 строк `FlexCrm\Modules\Audit\*`; оставить только `App\`, `FlexCrm\Modules\Messenger\`, `FlexCrm\Modules\Notifications\` (через path-репозитории `flexcrm/mod-messenger`, `flexcrm/mod-notifications`). |
| **2c** | `RequireMessengerTariff.php` и `RequireOmnichannelWebhookEntitlement.php` ошибочно лежат в `Presentation/Http/Erasure/` | Перенести в `modules/messenger/Messenger/src/Presentation/Http/Middleware/`, обновить namespace и импорты в маршрутах `Messenger`. |
| **2d** | `SignedCommsEntitlements.php` (общий верификатор Ed25519 тарифа) лежит в `messenger/Webhooks` под namespace `Audit\Infrastructure\Webhooks\Repositories` | Извлечь нейтральный `FlexChassis\Runtime\Entitlements\RedisSignedEntitlementGate` в `packages/runtime` (конфигурируется `allowedKeys` и `secretDir` клетки); удалить `SignedCommsEntitlements.php`. |
| **3a** | `modules/feed/.../composer.json` требует `"axiomasoft/chatom": "^1.0"` и маппит `FlexCrm\Modules\Messenger\*\Erasure\` | Переименовать пакет в `"flexcrm/mod-feed"`; раскладка `modules/feed/Feed/`; удалить зависимость `axiomasoft/chatom`; перенести 21 файл `Erasure` в `modules/feed/Audit/src/*/Erasure/` со сменой namespace на `FlexCrm\Modules\Audit\*\Erasure`. |
| **3b** | `apps/feed/composer.json` тянет 4 пакета `axiomasoft/chatom*`, содержит их path-репозитории и автолоадит `Messenger`, `Notifications`, `Audit\*\Webhooks`, `Messenger\*\Erasure` | Удалить 4 пакета `axiomasoft/chatom*` из `require` и `repositories`; оставить в автолоаде только `App\`, `FlexCrm\Modules\Feed\`, `FlexCrm\Modules\Audit\`. |
| **3c** | `apps/feed/bootstrap/providers.php`, `config/chatom.php`, `config/broadcasting.php` грузят `Chatom*ServiceProvider`, `MessengerAccess`, дубль `CompanyFeedServiceProvider` и `modules/notifications/config/broadcasting.php` | Удалить 4 `Chatom*ServiceProvider` и `MessengerAccess` (заменить на `FeedAccess`); слить дубль `CompanyFeedServiceProvider` в один; удалить `apps/feed/config/chatom.php`; сделать `apps/feed/config/broadcasting.php` автономным (`default => 'null'`). |
| **4** | `architecture/manifests/modules.json` и Deptrac содержат циклы (`Notifications -> Audit`, `Messenger -> Audit`, `Feed -> Messenger, Notifications`), `namespace_aliases` и regex-исключения | Зафиксировать ациклический intra-cell DAG (`Notifications -> []`, `Messenger -> [Notifications]`, `Feed -> []`, `Audit -> [Feed]`); удалить `namespace_aliases` из `modules.json` и `modules.schema.json`; очистить `tools/deptrac/modules-{messenger,feed}.yaml`. |
| **5** | `NatsJetStreamEventPublisher`, `PostgresOutboxEventPublisher` и `PgFeedEvents` напрямую импортируют `WebhookControl` / `OutboundWebhookOutboxConsumer` и фильтруют `producerCell === 'comms'` | После переноса `Webhooks` в `modules/feed/Audit` ввести декларативный контракт маршрутизации outbox в `packages/outbox` (`audit.webhook_outbound`), убрать прямые импорты консьюмера из `PgFeedEvents` и транспортов, проверять `producerCell` против разрешённых tenant-клеток из `cells.json`. |
| **6a** | `apps/feed/bootstrap/FeedFeaturesServiceProvider.php` импортирует `ChatomBindings`, `CommsRuntimeBindings`, `FlexCrmChannelNamer`, `PgMemberlessChat`, `CommsEventConsumer`, `ReverbRealtimePublisher`, `RedisRealtimeSessions` | Полностью переписать на `CellRuntimeBindings::register($app, cell: 'feed', peers: ['crm','files','messenger','ai'])`, `FeedEventConsumer` (консьюмер `'feed'`), и биндинги `Audit` + `Webhooks` + `Erasure`. Ноль импортов `Chatom`/`Messenger`/`Notifications`. |
| **6b** | `apps/feed/bootstrap/ErasureBindings.php` импортирует `Messenger\*\Erasure`, `CommsRuntimeBindings`, `Chatom\Messages`, `ReverbRealtimePublisher`, читает `reverb_state` Redis и `/run/secrets/comms/erasure` | Перевести на `FlexCrm\Modules\Audit\*\Erasure`, локальный `FeedSubjectErasure` и Wire-клиенты `WireErasureMessenger`, `WireErasureFiles`, `WireKnowKitSubjectPurge`; ключи читать из `/run/secrets/feed/erasure`; удалить `Chatom\Messages` и `reverb_state`. |
| **6c** | `apps/messenger/bootstrap/providers.php` и `CommsRuntimeBindings.php` импортируют `AuditProcessScope`, `AuditActiveSession`, `PgAuditEpochFence` из `modules/audit`; `apps/messenger/routes/console.php` держит `comms:webhooks:*` | Вынести 3 нейтральных класса в `packages/runtime` (`CellProcessScope`) и `packages/wire` (`WireActiveSession`, `PgAccessEpochFence`); удалить `CommsRuntimeBindings` (заменить на `CellRuntimeBindings`); перенести `audit:webhooks:*` в `apps/feed/routes/console.php`. |
| **7** | `apps/{feed,messenger}/config/database.php`, `apps/messenger/bootstrap/app.php`, `config/reverb.php` делят `DB_DATABASE=comms`, `search_path=comms,social,audit,integration`, Redis-префикс `comms_`, а `apps/feed` подключает `reverb_state` | Разделить строго: `messenger` (`DB_DATABASE=messenger`, `search_path=messenger,notifications,integration,ext,pg_temp`, Redis `messenger_`, Reverb channel `flexcrm:messenger:reverb`) vs `feed` (`DB_DATABASE=feed`, `search_path=feed,audit,integration,ext,pg_temp`, Redis `feed_`, без `reverb_state`). |
| **8** | `apps/{messenger,feed}/service.json` и `config/runtime.php` делят `role_prefix: "comms_social"`, `/run/secrets/comms`, `queue_namespace: "comms"`, Wire issuer `'comms'` | Присвоить `messenger` (`role_prefix: "messenger"`, `/run/secrets/messenger`, `queue_namespace: "messenger"`, без `webhooks`) и `feed` (`role_prefix: "feed"`, `/run/secrets/feed`, `queue_namespace: "feed"`, без `chatom*`). |
| **9** | Единый каталог контрактов `contracts/comms/{openapi.yaml,asyncapi.yaml,wire.json,mcp-tools.json}` | Разделить на `contracts/messenger/*` (25 REST-маршрутов, 6 inbound + 7 outbound Wire, 10 AsyncAPI-каналов, 14 MCP-тулов) и `contracts/feed/*` (21 REST-маршрут, 2 inbound + 11 outbound Wire, 24 AsyncAPI-канала, 16 MCP-тулов); удалить `contracts/comms/`. |
| **10** | `contracts/_shared/{wire-envelope,outbox-event}.schema.json` допускают `["central","crm","files","comms","ai"]` | Заменить enum на `["central","crm","files","messenger","feed","ai"]` (синхронизируется из `cells.json`); пример `soc.poll.voted` переключить на `"producer_cell": "feed"`. |
| **11** | `WireHeaderConfig`, `integration_schema_installer.php`, `ClusterRoleCatalog` хардкодят `'comms'` / `comms_social_*`; `NotificationEvents` ждёт `'comms'`; `PgNotificationEvents::forTargets()` читает `social.feed_announcement_targets` | В `packages/*` (`WireHeaderConfig`, `IntegrationSchemaInstaller`) передать `$cells` и `$roleToCellMap` через DI/аргументы (`S17`); `ClusterRoleCatalog` перевести на 33 фиксированные роли (6×5 + 3); `NotificationEvents` перевести на `producerCell === 'feed'`; вынести чтение `feed_announcement_targets` в `FeedAnnouncementFanoutJob` (`feed-worker`), передающий `recipient_ids[]` чанками `<=50` по Wire `messenger.notifications.dispatch_batch`; `can_subscribe_realtime_scope_v1('group', ...)` перевести на локальную проекцию `notifications.ntf_group_members_ref`. |
| **12** | Отсутствуют `architecture/generated/ast-facts/{messenger,feed}.json` (нарушение `S14`) | Прогнать все 9 AST-коллекторов для `apps/messenger` и `apps/feed`, сгенерировать и закоммитить оба файла, привязать проверку свежести к `cells.json`. |
| **13** | `architecture/manifests/capabilities.json` смешивает `/internal/v1/comms` и привязывает `webhooks` к `messenger` | Разделить: `wire.messenger.discussions_and_notifications` (`/internal/v1/messenger`, `/internal/v1/notifications`, включая `messenger.erasure.*`) и `wire.feed.audit_and_erasure` (`/internal/v1/audit`, `/internal/v1/erasure`, `webhooks.feed.outbound`). |
| **14** | `docker/app.Dockerfile` пакует `audit` в `messenger` и все 4 модуля в `feed`; `compose.prod.yaml` задаёт `comms_social_*`; `CellAssertions.php` содержит `if ($service['id'] === 'feed')` | В `app.Dockerfile`: `messenger` получает только `modules/messenger/*`, `feed` — только `modules/feed/*`. В `compose.prod.yaml`: раздельные роли, секреты, очереди. В `CellAssertions.php`: удалить оба исключения для `feed`. |

### 2.1 Расплетение миграций и 4-фазный Zero-Downtime Cutover

Старая миграция `2026_06_06_000003_add_comms_worker_checkpoints.php` полностью расформировывается: ноль cross-schema `ALTER TABLE` или `CREATE POLICY`.
- **Новые аккаунты (`template_flexcrm_v(N+1)`):** `apps/messenger/database/migrations/` (5 миграций, исполняет `messenger_migrator`) создают `messenger.chatom_*`, `messenger.msg_*`, `messenger.msg_entity_*`, `messenger.msg_realtime_publish_intents`, `messenger.msg_erasure_executions` и `notifications.*`; `apps/feed/database/migrations/` (5 миграций, исполняет `feed_migrator`) создают `feed.sck_*`, `feed.feed_*`, `feed.activity_stream_entries`, `audit.sys_audit_*`, `audit.audit_merkle_*`, `audit.sys_erasure_*`, `audit.webhook_*`.
- **Существующие БД `acc_<hex>` (4 фазы Expand-and-Contract):**
  1. **Expand:** провижининг 10 новых ролей `messenger_*`, `feed_*` рядом с `comms_social_*`; временный dual-issuer `'comms' + 'messenger'/'feed'` в `integration.publish_event_v1()` и `WireHeaderConfig`; монтирование `/run/secrets/{messenger,feed}` и новых очередей.
  2. **Migrate Data & Schemas (`SET LOCAL lock_timeout = '2s'`):** в одной транзакции на `acc_<hex>` (при остановленном `erasure:advance` для завершения активных lease до 30s): `CREATE SCHEMA notifications AUTHORIZATION messenger_owner`; перенос `audit.ntf_* -> notifications.*`; перенос `comms.msg_erasure_{jobs,receipts} -> audit.sys_erasure_{jobs,receipts}`; перенос `comms.webhook_* -> audit.*`; `ALTER SCHEMA comms RENAME TO messenger`; `ALTER SCHEMA social RENAME TO feed`; перевод всех партиций `audit.sys_audit_log` и `integration.*` на `feed_maintenance`/`feed_owner`; пересоздание RLS-политик и проверка `GrantsApplier` + `RoleMatrixVerifier` (полная `5×16` матрица, гарантирующая `SQLSTATE 42501` при любом cross-cell доступе).
  3. **Rolling Cutover:** переключение контейнеров в `compose.prod.yaml` (`stop_grace_period: 30s` для мягкого reconnect Reverb) и одноразовый drain legacy-очереди `comms:*` и `integration.deliveries WHERE consumer_name = 'comms'` до `COUNT(*) = 0`.
  4. **Contract:** удаление `comms_social_*` из `publish_event_v1()`, `WireHeaderConfig`, отзыв `CONNECT`, `DROP ROLE comms_social_*`, удаление `/run/secrets/comms`.

### 2.2 Обязательные CI-гейты (`G-CELL-01 .. G-CELL-08`)

1. `G-CELL-01` (`tools/bin/sync-cells --check`): `cells.json` как единый SoT для `apps/*`, `contracts/_shared/*`, `architecture/schemas/*`, `data-ownership.json`, `app.Dockerfile`, `compose.prod.yaml`.
2. `G-CELL-02`: попарная дизъюнктность `owned_schemas`, `wire_prefixes`, `redis_prefix`, `secrets_dir`, `queue_namespace`, `module_dirs`.
3. `G-CELL-03` (`CellAssertions.php`): нулевые исключения автолоадинга, запрет `namespace_aliases`, `0` пакетов `axiomasoft/chatom*` в `apps/feed/composer.lock`.
4. `G-CELL-04`: ацикличность DAG в `modules.json` (Kahn sort) и `0` нарушений Deptrac 3.0.
5. `G-CELL-05`: чистота шасси `packages/*` от продуктовых имён клеток и PG-ролей (`S17`).
6. `G-CELL-06`: полная `5×16` PG-матрица в `RoleMatrixVerifier` (`SQLSTATE 42501` на чужие схемы) и отсутствие `comms_social_*`.
7. `G-CELL-07`: наличие и свежесть `architecture/generated/ast-facts/{messenger,feed}.json` (`S14`).
8. `G-CELL-08`: отсутствие `contracts/comms/`, валидность `contracts/{messenger,feed}/*`, зелёные гейты `G1..G6` в `sockit:doctor --json` и `driver === 'sockit'`.

---

## 3. Универсальная привязка обсуждений к `EntityRef`, 4-фазный автомат подписок и `read_only_merged`

### 3.1 Контракты `packages/sdk` (`EntityRef`, `DiscussionProfile`, `EntityAuthority`)

К любой доменной сущности ядра, вертикали или смарт-процесса (`sp.<slug>`) обсуждение привязывается универсально через `EntityRef` (`FlexCrm\Sdk\`, `0 I/O`, `ADR-N11`, `ADR-N12`):
- **`EntityTypeKey`**: `<domain>.<entity>` (`^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$`, `5..65` байт ASCII; для смарт-процессов префикс `sp.`).
- **`EntityRef`**: `(EntityTypeKey $type, string $id)` (UUIDv7, канонический URI `entity://<type>/<id>`).
- **`DiscussionProfile`**: `autoCreateOnEntityCreate` (`ProvisioningMode`: `lazy_on_first_activity` | `eager_on_create`), `defaultParticipantRoles` (например `['responsible', 'observers']`), `externalGuestPolicy` (`forbidden` | `explicit_invite_only` | `subcontractor_portal`), `archiveOnEntityClose`, `historyVisibility` (`shared` | `joined`), `supportsExternalOmnichannel`, `supportsThreads`, `supportsVoiceAndPolls`.
- **`EntityTypeDescriptor`**: содержит `$ownerCell`, `$ownerModule`, `$tariffSlot`, `$requiresAppSeat`, `$supportsDiscussions`, `$discussionProfile` (при `requiresAppSeat = true` обязателен непустой `$tariffSlot`). Типы ядра и вертикалей компилируются AOT в `bootstrap/cache/entity_registry_static.php`; типы `sp.*` резолвятся runtime через `entities.entity_type_catalog` (`0` DDL).

Межклеточная проверка прав и метаданных сущности выполняется строго через **`EntityAuthority`** (`POST /internal/v1/<cell>/entities/{resolve-access-batch|exists-batch|get-summary-batch}`, батч до 100 `EntityRef`):
- **Заголовки и подпись:** каноничные `FlexCrm-*` (без `X-`), RFC 8785 JCS + `FlexCrm-Signature` (и обязательная подпись всех 4xx/5xx ответов).
- **Таймауты (`CF-14`):** отказ от хардкодного `clamp(30ms, 150ms)`; используется штатный убывающий дедлайн родителя `WireDeadlineBudget` (`>= 201ms` на caller, `>= 151ms` на receiver, `150ms` — целевой p99 SLO и резерв на завершение, fail-closed `503` при провале).
- **Анти-оракул и AppSeat:** предфильтрация `requiresAppSeat && !in_array($tariffSlot, $actor->userAppSeats)` выполняется в памяти за `0 ms`. Ответ `resolve_access_batch` с `exists = false` и `lifecycle_state = 'not_found_or_denied'` делает неразличимыми несуществующую сущность, запрет ACL и отсутствие `AppSeat`. Поддерживается `min_acl_version` (Zanzibar Zookie / PG 19 `WAIT` по LSN на репликах).

### 3.2 Транзакционный пайплайн `EnsureEntityDiscussion` (`Tx0 -> Tx1 -> [recheck -> Tx2]`)

`UniversalEntityAclAuthority` и `EnsureEntityDiscussionService` строго соблюдают `S04` (ни одного внешнего Wire/Redis I/O внутри транзакции БД):

1. **Фаза `Tx0` (вне транзакции БД):**
   - `UniversalEntityAclAuthority::evaluate(provisioning: true)`: чтение 4 эпох в Redis (`msg:{accountId}:acl:{acc_ep, u_ep:{actorId}, e_ep:...}`) → проверка `SignedEntityCapability` (`TTL <= 45s`) → кеш решений в Redis (`60s` allow / `10s` deny, ключ `msg:{acc}:acl:dec:{accEp}:{companyId}:{actorId}:{activeRoleId}:{uEp}:{type}:{id}:{eEp}`) → при промахе подписанный Wire RPC `entities.resolve_access_batch` к `$descriptor->ownerCell`.
2. **Фаза `Tx1` (короткая локальная транзакция в PG 19 под ролью `messenger_runtime`):**
   - Установка канонических GUC `flexcrm.*` (`flexcrm.account_id`, `flexcrm.active_company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_user_id`, `flexcrm.active_role_id`, `flexcrm.org_scope_ltree`) и проверка epoch fence.
   - `findForShare` канала `messenger.msg_entity_channels`; при отсутствии — создание Chatom Space + upsert канала с `authority_cell`, `tariff_slot`, `requires_app_seat`, `history_visibility`.
   - Если решение получено из кеша (`!$decision->isFromFreshRpc`) и либо подписка не `active`, либо `channel.authority_acl_version > decision.authority_acl_version`, ставится флаг `recheck_required`. Иначе выполняется CAS-обновление подписки `activateOrRestoreCas`.
3. **Фаза перепроверки и `Tx2` (только при `recheck_required`):**
   - Вне транзакции вызывается `evaluate(..., forceFreshRpc: true)`.
   - В `Tx2` при `ALLOW` выполняется `activateOrRestoreCas`; при `DENY` фиксируется отказное состояние (`recordDeniedState`) и выбрасывается `DomainProblem` (`messenger.entity_access_denied`).

### 3.3 4-фазный автомат подписок (`active`, `suspended_by_role`, `suspended_by_seat`, `revoked`)

Старый поглощающий флаг `is_revoked = true` ликвидирован (он навсегда блокировал пользователя после временного переключения роли или переназначения лицензии `AppSeat`).

```mermaid
stateDiagram-v2
    [*] --> Active: "Open / Provision\n(Authority == ALLOW)"
    [*] --> SuspendedByRole: "Open\n(DENY_ROLE_MISMATCH)"
    [*] --> SuspendedBySeat: "Open\n(DENY_SEAT_MISSING)"
    [*] --> Revoked: "Open\n(DENY_ENTITY_FORBIDDEN)"

    Active --> SuspendedByRole: "access.active_role.switched\nили Open (DENY_ROLE_MISMATCH)"
    Active --> SuspendedBySeat: "entitlements.app_seat.revoked\n(совпадение tariff_slot)"
    Active --> Revoked: "Wire/Outbox entity_acl_revoked\n[acl_version++]"

    SuspendedByRole --> Active: "Смена роли обратно / Open\n(Fresh Authority == ALLOW)\n[сохраняет last_read, is_muted, visible_from]"
    SuspendedByRole --> SuspendedBySeat: "app_seat.revoked"
    SuspendedByRole --> Revoked: "entity_acl_revoked"

    SuspendedBySeat --> Active: "entitlements.app_seat.granted / Open\n(Fresh Authority == ALLOW)"
    SuspendedBySeat --> Revoked: "entity_acl_revoked"

    Revoked --> Active: "Push re-grant / Open (Fresh Authority == ALLOW)\n[если history_visibility = 'joined',\nCAS сдвигает visible_from_message_id]"
```

**Защита от гонок (CAS в `activateOrRestoreCas`):**
```sql
INSERT INTO messenger.msg_entity_subscriptions (...)
VALUES (...)
ON CONFLICT (channel_id, actor_id) DO UPDATE
SET access_state = 'active',
    last_verified_role_id = EXCLUDED.last_verified_role_id,
    regranted_at_acl_version = GREATEST(
        COALESCE(messenger.msg_entity_subscriptions.regranted_at_acl_version, 0),
        :effective_acl_version
    ),
    visible_from_message_id = CASE
        WHEN messenger.msg_entity_subscriptions.access_state = 'revoked'
         AND :history_visibility = 'joined'
        THEN :channel_last_message_id
        ELSE messenger.msg_entity_subscriptions.visible_from_message_id
    END,
    updated_at = now()
WHERE COALESCE(messenger.msg_entity_subscriptions.revoked_at_acl_version, 0) <= :effective_acl_version
RETURNING *;
```
- **Инвариант `joined` vs `shared`:** при возврате из `suspended_by_role` / `suspended_by_seat` `visible_from_message_id` и `last_read_message_id` **не затираются**; при повторном допуске из `revoked` в режиме `joined` водяной знак видимости сдвигается на `:channel_last_message_id`, отсекая переписку периода отзыва (включая `list_messages` и `search_messages`).

### 3.4 Режим `read_only_merged` при слиянии сущностей (`CF-15`, `ADR-N28`)

При получении события `core.entity.merged.v1` (`{source_ref, target_ref, merge_operation_id, surviving_acl_version}`) консьюмер `EntityMergedDiscussionConsumer` **никогда не объединяет историю сообщений** двух сущностей и не открывает историю источника новым участникам цели:
1. Канал источника (`source_ref`) в `messenger.msg_entity_channels` переводится в `channel_state = 'read_only_merged'` с заполнением `merged_into_entity_id` и `merged_into_channel_id` (с перекрёстной ссылкой в UI на канал-приёмник).
2. Отправка новых сообщений, whisper-заметок и омниканал-ответов в канал со статусом `read_only_merged` запрещена (`DomainProblem` `messenger.channel_read_only_merged`).
3. Чтение архивного канала источника остаётся доступным **исключительно** тем пользователям, чей ACL прошёл проверку по целевой/исходной сущности — никакого автоматического расширения видимости без проверки `EntityAuthority`.

### 3.5 PG 19 DDL и канонический 4-политичный InitPlan RLS (`CF-07`, `CF-08`)

Все таблицы `messenger` и `notifications` защищаются `ENABLE + FORCE ROW LEVEL SECURITY` и **4 раздельно-покоммандными политиками** (`SELECT`, `INSERT`, `UPDATE`, `DELETE`) через `RlsPolicyBuilder` с некоррелированным `(SELECT current_setting('flexcrm.*', true))` (`InitPlan`):
- **`messenger.msg_entity_channels`**: `binding_id uuid PK DEFAULT uuidv7()`, `company_id uuid NOT NULL`, `company_path extensions.ltree NOT NULL`, `entity_type text COLLATE "C" NOT NULL` (формат `^[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}$`), `entity_id uuid NOT NULL`, `space_id uuid NOT NULL`, `authority_cell text COLLATE "C" NOT NULL DEFAULT 'crm'`, `tariff_slot text COLLATE "C" NULL`, `requires_app_seat boolean NOT NULL DEFAULT false`, `authority_acl_version bigint NOT NULL DEFAULT 0`, `history_visibility text COLLATE "C" NOT NULL DEFAULT 'shared'` (`CHECK IN ('shared','joined')`), `channel_state text COLLATE "C" NOT NULL DEFAULT 'active'` (`CHECK IN ('active','read_only_merged','archived','erased')`), `merged_into_entity_id uuid NULL`, `merged_into_channel_id uuid NULL REFERENCES messenger.msg_entity_channels(binding_id)`, `UNIQUE (company_id, entity_type, entity_id)`.
- **`messenger.msg_entity_subscriptions`**: `id uuid PK DEFAULT uuidv7()`, `company_id`, `company_path extensions.ltree`, `channel_id REFERENCES messenger.msg_entity_channels`, `actor_id`, `access_state` (`active | suspended_by_role | suspended_by_seat | revoked`), `last_verified_role_id`, `granted_at_acl_version`, `revoked_at_acl_version`, `regranted_at_acl_version`, `visible_from_message_id`, `last_read_message_id`, `is_muted`, `notification_level` (`all | mentions_only | none`). Ограничение `CHECK (access_state <> 'revoked' OR revoked_at_acl_version IS NOT NULL)`. Частичный индекс фанаута `idx_entity_subs_active_fanout (channel_id, notification_level) WHERE access_state = 'active' AND is_muted = false`.
- **`messenger.wire_inbox_fences`** (`S01`): `PRIMARY KEY (caller_cell, request_nonce)`, `rpc_method`, `received_at`, `expires_at` (очистка батчами + PG 19 `REPACK (CONCURRENTLY)`).
- **18 FencedConsumers (без фильтра `producerCell !== 'comms'`):** `core.entity.acl_changed.v1`, `crm.deal.acl_changed`, `core.entity.merged.v1`, `core.entity.company_transferred.v1`, `access.acl.changed`, `access.active_role.switched`, `entitlements.app_seat.revoked`, `entitlements.app_seat.granted`, `entitlements.policy_epoch.bumped`, `identity.revocation_epoch.bumped`, `tenancy.account.suspended`, `core.entity.created.v1`, `comms.message.posted.v1`, `comms.message.mentioned.v1`, `comms.thread.replied.v1`, `comms.omnichannel.inbound_received.v1`, `comms.session.revoked`, `files.upload.scan_completed.v1`.

---

## 4. Четырёхрубежный барьер `internal_whisper` перед `Proxyma`

В омниканал-обсуждениях любая внутренняя заметка (`internal_whisper`) или обычное внутреннее сообщение (`internal_only`) гарантированно не могут утечь внешнему клиенту через `ai/Proxyma` благодаря **4 независимым рубежам**:

```mermaid
flowchart LR
    subgraph T1["Рубеж 1: PG 19 Schema Barrier"]
        MSG["messenger.msg_messages\nvisibility IN ('internal_only',\n'internal_whisper','external_client')\nUNIQUE (id, visibility)\nTrigger: immutable visibility (42501)"]
        EGR["messenger.msg_omnichannel_egress_intents\nCHECK (message_visibility = 'external_client')\nFK (message_id, message_visibility) ->\nmsg_messages(id, visibility) ON DELETE RESTRICT"]
        MSG --> EGR
    end
    subgraph T2["Рубеж 2: API & Scope Separation"]
        API_W["Action: PostWhisperNote\nScope: messenger.whisper"]
        API_E["Action: SendExternalReply\nScope: messenger.omnichannel.reply_external"]
    end
    subgraph T3["Рубеж 3: Outbox Worker S05"]
        WRK["OmnichannelEgressWorker\nlease -> Wire ai.proxyma.*\nidempotency_key -> sent/uncertain"]
    end
    subgraph T4["Рубеж 4: MCP HITL & Taint"]
        HITL["ConfirmationGate / elicitation\nALWAYS_REQUIRED + security_taint"]
    end

    T2 --> T1
    EGR --> WRK --> PROXYMA["ai / ExternalEgress (Proxyma)"]
    T4 -.-> API_E
```

1. **Рубеж БД (необходяемый схемный замок):**
   - Таблица `messenger.msg_messages` содержит `visibility` (`internal_only | internal_whisper | external_client`), `security_taint` (`internal_verified | untrusted_external`), составной ключ `UNIQUE (id, visibility)` и триггер `trg_forbid_message_visibility_mutation`, выбрасывающий `SQLSTATE 42501` при любой попытке `UPDATE visibility`.
   - Таблица `messenger.msg_omnichannel_egress_intents` содержит `CHECK (message_visibility = 'external_client')` и составной `FOREIGN KEY (message_id, message_visibility) REFERENCES messenger.msg_messages (id, visibility) ON DELETE RESTRICT`. Запись интента на отправку сообщения с `internal_whisper` или `internal_only` физически невозможна на уровне ядра PostgreSQL 19.
2. **Рубеж API / Action и полномочий:** раздельные классы `*Action`, DTO и скоупы AzGuard (`messenger.whisper` для внутренних заметок vs `messenger.omnichannel.reply_external` для внешнего ответа).
3. **Рубеж воркера (`S04`/`S05`/`S06`):** `OmnichannelEgressWorker` работает по таблице `msg_omnichannel_egress_intents` с состояниями `pending | leased | sent | uncertain | failed_permanent | suppressed_suspended`, `lease_token`, `lease_expires_at`, `idempotency_key`, `provider_message_id`. Внешний вызов в `ai/Proxyma` всегда выполняется вне транзакции БД.
4. **Рубеж вложений (`apps/files`) и AI/MCP HITL:** при привязке файла (`files.blobs.bind_pointer`) в `apps/files` передаётся флаг `external_share_allowed = (visibility === 'external_client')` и проверяется статус ClamAV `clean`. MCP-тул `messenger_omnichannel_send_external_reply` (и привязка вложений в `external_client`) требует `ConfirmationGate` (`HitlPolicy::ALWAYS_REQUIRED`, `elicitation/create`, `mode: form`), а входящие от клиента тексты маркируются `_meta.security_taint = 'untrusted_external'` и изолируются Spotlighting.

---

## 5. Батчевый `NotificationOutboxWorker` и конвейер `DigestMailer` (`S05`)

Модуль `modules/messenger/Notifications` владеет схемой `notifications` под ролями `messenger_{owner,migrator,maintenance,runtime,worker}` (выведен из `audit` и очищен от SQL-чтений `feed.*`).

### 5.1 Схема `notifications` и межклеточный фанаутинг из `Feed`

- **Таблицы:** `notifications.ntf_notifications`, `notifications.ntf_preferences`, `notifications.ntf_realtime_delivery_intents`, `notifications.ntf_group_members_ref` (`account_id, company_id, group_id, user_id, state`, обновляется с LWW по `revision` из событий `soc.group.member_{joined,left}`), `notifications.ntf_digest_buckets`, `notifications.ntf_email_intents`.
- **Локальная функция авторизации WS-подписки:** `notifications.can_subscribe_realtime_scope_v1(text, uuid)` (`org_tree_reader` + вызов от `messenger_runtime`) читает исключительно `org.*` и `notifications.ntf_group_members_ref`, без доступа к `feed.*`.
- **Межклеточный фанаутинг объявлений:** `FeedAnnouncementFanoutJob` в `feed-worker` курсорно читает `feed.feed_announcement_targets` пачками `<= 50` `user_id` (с учётом лимита `soc.fanout_batch_size` из тарифа) и вызывает Wire endpoint `POST /internal/v1/notifications/dispatch-batch` (`messenger.notifications.dispatch_batch`), который идемпотентно (по `source_event_id + recipient_id`) создаёт уведомления и интенты Reverb.

### 5.2 `NotificationOutboxWorker` (`FaultIsolatedWorkerLoop`)

Воркер очереди уведомлений работает в режиме изоляции сбоев по арендаторам/батчам:
- Выбор батча через `FOR UPDATE SKIP LOCKED LIMIT 150`.
- При получении полного батча (`150` записей) — пауза `0 ms` (немедленная следующая итерация, до `~4286 evt/s` на воркер); при пустой выборке — адаптивный `jitter 50..500 ms`.
- Строго соблюдаются границы `S04` (внешний push/Reverb/SMTP I/O только за пределами БД-транзакции) и `S06` (lease fencing).

### 5.3 Конвейер `DigestMailer` (`S05`)

```mermaid
sequenceDiagram
    autonumber
    participant Prefs as "CoreSettings SDK\n(Quiet Hours & TZ)"
    participant W as "DigestDeliveryPipeline (S05)"
    participant DB as "PG 19 (notifications.* & messenger.*)"
    participant Mail as "External SMTP / Mailer"

    W->>Prefs: Read user quiet hours & timezone (Redis cfg)
    Note over W,DB: Tx1: Persist Intent & Scrub Revoked Subscriptions
    W->>DB: SELECT/LOCK ntf_digest_buckets WHERE status='collecting' AND flush_after_at <= now()
    W->>DB: Scrub items where entity_subscription.access_state <> 'active'
    alt Bucket empty after scrubbing
        W->>DB: UPDATE ntf_digest_buckets SET status='suppressed_empty'
    else Has active items
        W->>DB: INSERT ntf_email_intents (state='leased', idempotency_key=sha256(acc:user:window), lease_token, lease_expires_at)
        W->>DB: UPDATE ntf_digest_buckets SET status='intent_created'
    end
    Note over W,Mail: Outside DB Transaction (S04)
    W->>Mail: Send rendered digest (with idempotency_key)
    Note over W,DB: Tx2: Finalize or Retain Uncertain (S05/S06)
    alt 2xx Delivered (provider_message_id)
        W->>DB: UPDATE ntf_email_intents SET state='sent', sent_at=now(), provider_message_id=...
        W->>DB: UPDATE ntf_digest_buckets SET status='flushed'
    else Network timeout / Uncertain
        W->>DB: UPDATE ntf_email_intents SET state='uncertain', next_retry_at=... (Reconcile loop)
    end
```

---

## 6. Laravel Reverb (`:8081`), изоляция `{accountId}` и Redis Lua Circuit Breaker

Согласно `ADR-N29` и `CF-13`, **Laravel Reverb (`:8081`, `ext-uv`, `nofile=65536`)** закреплён как единственный production WebSocket-брокер текущего плана (с контрактом `RealtimeBroker` для возможного trigger-gated расширения, без развёртывания Centrifugo в текущем плане и строго с **0 PostgreSQL `LISTEN/NOTIFY`** для 100% совместимости с PgBouncer 1.26.1 `transaction` mode).

### 6.1 Изоляция `{accountId}`, авторизация каналов и курсорное дочитывание

- **Identity & Auth:** `ChannelAuthorizationService` (заменяет 168 строк старого `channels.php`) реализует `authorizeUserSession`, `authorizeEntityChannel` и `authorizeCompanyPresence`, возвращая идентификатор присутствия строго вида `"{$accountId}:{$principal->actorId}"`. `RealtimeSyncController::authenticateUser` подписывает `pusher:signin` через HMAC-SHA256 от `"{$socketId}::user::{$userDataJson}"` секретом из `/run/secrets/messenger/reverb_app_secret`.
- **Account-Scoped Redis:**
  - Клетка `messenger` использует Redis DB `4` (префикс `messenger_reverb_`), канал масштабирования Reverb `flexcrm:messenger:reverb`. Клетка `feed` не имеет доступа к DB `4`.
  - Все доменные ключи в Redis имеют строгий префикс аккаунта `msg:{accountId}:*` (`acl:acc_ep`, `acl:u_ep:{actorId}`, `acl:e_ep:...`, `acl:dec:...`, `ws:ep:{actorId}`, `unread:{actorId}:{companyId}` hash `{channelId}, _total, _mentions`, `suspended`). Lua-скрипт инкремента эпох принудительно проверяет префикс `msg:<accountId>:` и при несовпадении возвращает ошибку `ERR CROSS_ACCOUNT_KEY_VIOLATION` (`nextEpoch = max(currentEpoch + 1, candidate)`).
- **Курсорное восстановление и AI-стриминг:**
  - Pre-ACK интенты хранятся в `messenger.msg_realtime_publish_intents` и `notifications.ntf_realtime_delivery_intents` (таблицы с ограниченными правами для `messenger_runtime`).
  - После реконнекта клиент восстанавливает пропущенные события через `ProjectOfficeStream` и bootstrap endpoint (`/api/v1/comms/sync/bootstrap` / `/api/v1/messenger/realtime/sync`).
  - Для частых потоковых кадров AI-агентов используются Redis Streams wakeup (`ADR-N29`).
- **Принудительный разрыв сессий:** `terminateActorConnections(string $accountId, string $actorId)` вызывается по событию `comms.session.revoked`, смене эпохи отзыва (`identity.revocation_epoch.bumped`) и в Фазе 2 152-ФЗ Erasure.

### 6.2 3-фазный Redis Lua Circuit Breaker (`ResilientReverbRealtimePublisher`)

Запрещённый in-memory PHP circuit breaker (`DECISIONS.md` §1) заменён разделяемым 3-фазным автоматом в Redis (`CLOSED -> OPEN -> HALF_OPEN`):
- **Ключ состояния:** `msg:sys:cb:reverb_primary` (в пространстве `messenger_` Redis).
- **Пороги:** `failureThreshold = 5`, `openWindowMs = 15_000`, `probeLeaseMs = 3_000`.
- **Атомарность:** все проверки перехода и инкременты сбоев выполняются атомарными Lua-скриптами `CHECK_LUA` и `FAILURE_LUA`. В состоянии `OPEN` публикация мгновенно проваливается без ожидания TCP-таймаута Reverb, а интент остаётся в таблице `*_realtime_publish_intents` для доотправки воркером после восстановления канала (`HALF_OPEN` probe -> `CLOSED`).

---

## 7. `SocKit` корпоративная лента и автономные опросы (`modules/feed/Feed`)

В результате сплита модуль `modules/feed/Feed` (схема `feed`, роли `feed_{owner,migrator,maintenance,runtime,worker}`) полностью очищен от 4 пакетов `axiomasoft/chatom*`, `ChatomFeedStore`, `MessengerAccess` и дублирующего `CompanyFeedServiceProvider`.

### 7.1 Нативный протокол `SocKit\Operations` (`Tx1` + `Tx2` без `Chatom`)

Причина прежней поломки (`SocKitGate G5 => false`) заключалась в вызове `$store->publish()` внутри внешней транзакции `$this->transaction->run(...)`, тогда как `SocKit\Operations\Internal\Envelope\Envelope` и `SocKit\Posts::readMany()` жёстко требуют `transactionLevel() === 0` (владея собственной транзакцией квитанций `feed.sck_receipts` и локального outbox `feed.sck_outbox`).

Каноническая схема публикации в `PublishFeedPostAction`:
1. **`Tx1` (строго вне внешней транзакции БД):** `SocKitPostStore` вызывает `SocKit\Posts::create()` с `CommandKey`, который атомарно записывает `feed.sck_posts`, `feed.sck_post_revisions`, `feed.sck_receipts` и событие создания поста в `feed.sck_outbox`. Форматирование plain-text выполняется локальным VO `FeedRichDocument::fromPlainText()` (~20 LOC).
2. **`Tx2` (локальная транзакция проекции):** идемпотентный `INSERT ... ON CONFLICT (post_id) DO NOTHING` в host-таблицы `feed.feed_post_meta`, `feed.feed_stream_entries`, `feed.feed_announcement_targets` (для объявлений с подтверждением прочтения `feed.feed_announcements_ack`) и публикация доменного события через `integration.publish_event_v1()`.
3. **Гарантия `S05` при падении между `Tx1` и `Tx2`:** ретранслятор `sck_outbox` в `feed-worker` догоняет `Tx2` идемпотентно (eventual consistency `<= 1s`), исключая «осиротевшие» посты без записи в ленте. В результате `SocKitGate G1..G6` стабильно зелёные, а `feed.feed_backend_bindings` закреплён ограничением `CHECK (driver = 'sockit')`.

### 7.2 Автономный движок опросов (`FeedPolls`)

Опросы в ленте (`FeedPolls`) работают полностью автономно от `axiomasoft/chatom-poll` на собственных таблицах схемы `feed`:
- `feed.feed_polls`, `feed.feed_poll_options`, `feed.feed_poll_participation`, `feed.feed_poll_ballots`, `feed.feed_poll_ephemeral_keys` (криптоключи бюллетеней из `/run/secrets/feed/polls/`), `feed.feed_poll_public_votes`.
- Поддерживаются REST-операции `/api/v1/polls`, `/{poll}/vote`, `/{poll}/results`, фоновое закрытие по расписанию (`feed:polls:close`) и событие `soc.poll.voted` (`producer_cell: "feed"`).

---

## 8. WORM-журнал `Audit`, Merkle-корни, `SECURITY DEFINER`/`MAINTAIN`, Outbound Webhooks и 152-ФЗ Erasure (`modules/feed/Audit`)

Модуль `modules/feed/Audit` объединяет compliance- и event-контур клетки `apps/feed`: WORM-аудит, Outbound Webhooks (перенесены из `modules/messenger`) и оркестратор 152-ФЗ Erasure (перенесён из `modules/feed`), а клетка `feed` владеет схемой `integration` (доступной остальным клеткам через `SECURITY DEFINER` API `integration.publish_event_v1()`).

### 8.1 WORM-журнал с Merkle-корнями и `SECURITY DEFINER` / `MAINTAIN` (`ADR-N34`)

- **Таблицы схемы `audit`:** `audit.sys_audit_log` (партиционированный WORM-журнал без `UPDATE`/`DELETE` для прикладных ролей), `audit.sys_audit_append_receipts`, `audit.sys_audit_encryption_intents`, `audit.sys_audit_outbox_pending`, `audit.sys_audit_transport_state`, `audit.audit_merkle_roots`, `audit.sys_audit_seal_intent`, `audit.audit_merkle_members`, `audit.sys_audit_archive_intents`, `audit.sys_audit_archive_manifest`, `audit.sys_audit_wire_commands`.
- **Merkle-запечатывание и S3-архив:** регулярная задача `audit:merkle:seal` формирует криптографические деревья Merkle (`audit.audit_merkle_roots` / `audit.audit_merkle_members`), подписывая корни и манифесты S3-архива ключом Ed25519 из `/run/secrets/feed/audit/` (`FEED_AUDIT_SIGNING_KEY_DIR`).
- **Владение партициями, `SECURITY DEFINER` и PG 19 `MAINTAIN` (`ADR-N34`, `S07`, `S09`):**
  - В кластере PG 19 `*_migrator` **не входит** в `*_maintenance`. Все партиции `audit.sys_audit_log` (а также `integration.events_*`, `integration.deliveries_*`) принадлежат роли `feed_maintenance`, что даёт право на `DETACH PARTITION CONCURRENTLY` (с обязательным фенсингом активных транзакций `S09`) и обслуживание через PG 19 привилегию **`MAINTAIN`** (`audit:partitions:ensure`, `integration:partitions:{ensure,detach-expired}`).
  - Развязка `AuditSchema` и `CatalogVerifier` V1 выполнена через функции **`SECURITY DEFINER`** с принудительно закреплённым `SET search_path = pg_catalog, audit, ext, pg_temp` (`S07`).

### 8.2 Outbound Webhooks (`Audit/Webhooks`)

- **Таблицы в схеме `audit`:** `audit.webhook_subscriptions` (включая `operator_id`, зашифрованный секрет `AesWebhookSecretCipher` на ключах `/run/secrets/feed/webhooks/`), `audit.webhook_deliveries` (`operation_id`, `attempt_headers`, `dispatch_after`, индекс `webhook_expired`), `audit.webhook_dlq`.
- **Интеграция с Outbox без прямых импортов:** `PostgresOutboxEventPublisher`, `NatsJetStreamEventPublisher` и `PgFeedEvents` больше не импортируют `OutboundWebhookOutboxConsumer` или `WebhookControl`. Маршрутизация идёт декларативно через контракт `packages/outbox` (`audit.webhook_outbound`), а `OutboundWebhookOutboxConsumer` принимает события из реестра `WebhookControl::EVENT_TYPES` от **всех 5 tenant-клеток** из `cells.json` (`crm`, `files`, `messenger`, `feed`, `ai`).
- **Доставка через `ai/Proxyma`:** `OutboundWebhookWorker` (`audit:webhooks:consume`, `audit:webhooks:schedule`) выполняет исходящую доставку во внешний мир строго вне транзакции БД через подписанный Wire RPC `ai.proxyma.deliver_webhook` (`WireProxymaWebhookDelivery`), с тарификацией через нейтральный `RedisSignedEntitlementGate` / `TariffGate`.

### 8.3 Оркестратор 152-ФЗ Subject Erasure (`Audit/Erasure`)

6-фазный оркестратор живёт в `modules/feed/Audit/src/*/Erasure/` (`audit.sys_erasure_jobs`, `audit.sys_erasure_receipts`, `audit.sys_erasure_certificates`) и координирует удаление ПДн строго через intra-cell порты и подписанные Wire RPC (ноль прямого SQL в `messenger.*`, `files.*`, `ai.*`):
1. **Phase 1 (Preflight, `txLevel = 0`):** проверка локальной готовности `audit`/`feed`, секретов `/run/secrets/feed/erasure/` и готовности Wire endpoints в `messenger`, `files`, `ai`.
2. **Phase 2 (Messenger + Notifications + Reverb):** Wire `POST /internal/v1/messenger/erasure/purge-subject` (`messenger.erasure.purge_subject`, `operation_id = job_id`). Клетка `messenger` отзывает Redis-сессии и рвёт Reverb WS (`terminateActorConnections`), затем батчами под `SET LOCAL messenger.erasure_job` чистит 3 пространства `messenger.chatom_{msg,ent,omni}_*`, `messenger.msg_*` и `notifications.ntf_*`, фиксируя идемпотентность в `messenger.msg_erasure_executions`.
3. **Phase 3 (Files / 402-ФЗ Legal Hold):** Wire `POST /internal/v1/files/nodes/request-erasure`. При наличии 402-ФЗ первички/LegalHold `files` возвращает удержанные артефакты (`blocked_by_legal_hold` по `ADR-N27`).
4. **Phase 4 (Локальный Feed):** вызов intra-cell контракта `FeedSubjectErasure` (`audit.erasure_job` в `feed_worker`), редактирующего/очищающего `feed.sck_posts`, `sck_post_revisions`, `feed_post_meta`, `feed_stream_entries`, `feed_poll_*`, `feed_announcement_*`.
5. **Phase 5 (AI RAG / PII Map):** Wire `POST /internal/v1/knowkit/erasure/purge-subject` с HMAC-хешем субъекта.
6. **Phase 6 (Reconciliation, Crypto-Shredding, Merkle Anchor и Приказ РКН № 179):** опрос `get_status` до терминальных квитанций всех клеток; запись события `audit.erasure.completed` + листа `ERASURE` в WORM `audit.sys_audit_log` (не перезаписывая исторические листья Merkle!), крипто-шреддинг DEK после прохождения окна PITR (`S12`), якорение в `audit.audit_merkle_roots` и выпуск подписанных Ed25519 `audit.sys_erasure_certificates` и `audit.sys_erasure_receipts` (Акт об уничтожении ПДн — 10 реквизитов, Выгрузка из журнала — 5 реквизитов, хранение 3 года).

---

## 9. Канонический реестр Wire RPC и MCP-инструментов (`CF-09`, `CF-10`)

Все MCP-инструменты автогенерируются из атрибута `#[ExposeMcp]` на `*Action`/`*Query` (`ADR-N03`) и строго подчиняются формату `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, `<= 64` символов, **0 точек** — `CF-09`).

| Поверхность | Клетка `messenger` (`Messenger`, `Notifications`) | Клетка `feed` (`Feed`, `Audit`) |
|---|---|---|
| **Inbound Wire RPC** (`/internal/v1/*`, заголовки `FlexCrm-*`, бюджет `>= 151ms` receiver) | • `POST /internal/v1/messenger/ensure-entity-channel` (`messenger.channels.ensure_entity`)<br>• `POST /internal/v1/messenger/revoke-entity-channel-access` (`messenger.channels.revoke_access`)<br>• `POST /internal/v1/messenger/entities/exists-batch` (`messenger.entities.exists_batch`)<br>• `POST /internal/v1/notifications/dispatch-batch` (`messenger.notifications.dispatch_batch`)<br>• `POST /internal/v1/messenger/erasure/purge-subject` (`messenger.erasure.purge_subject`)<br>• `GET /internal/v1/messenger/erasure/{erasure_job_id}` (`messenger.erasure.get_status`) | • `POST /internal/v1/audit/append-record` (`feed.audit.append_record`)<br>• `POST /internal/v1/erasure/erase-subject-data` (`feed.erasure.erase_subject_data`) |
| **Outbound Wire RPC** (бюджет `>= 201ms` caller) | `cp.entitlements.get_signed_snapshot`, `crm.access.evaluate`, `crm.access.check_batch`, `crm.crm.resolve_inbound_conversation`, `files.uploads.create_session`, `files.blobs.bind_pointer`, `files.acl.evaluate_batch` (и универсальный `entities.resolve_access_batch` в целевую клетку) | `cp.entitlements.get_signed_snapshot`, `crm.access.evaluate`, `crm.access.check_batch`, `files.acl.evaluate_batch`, `files.nodes.request_erasure`, `files.nodes.get_erasure_status`, `ai.knowkit.purge_subject`, `ai.proxyma.deliver_webhook`, `messenger.erasure.purge_subject`, `messenger.erasure.get_status`, `messenger.notifications.dispatch_batch` |
| **Канонические MCP-тулы** (`<domain>_<verb>_<noun>`, 0 точек) | **Messenger:** `messenger_discussion_ensure_or_get`, `messenger_discussion_list_messages`, `messenger_discussion_get_thread_replies`, `messenger_discussion_search_messages`, `messenger_discussion_post_internal_message`, `messenger_discussion_post_whisper_note`, `messenger_omnichannel_send_external_reply` *(HITL ALWAYS_REQUIRED)*, `messenger_omnichannel_list_channels`, `messenger_discussion_bind_attachment`, `messenger_discussion_toggle_reaction`, `messenger_discussion_mark_read`, `messenger_space_get_unread_summary`, `messenger_channel_list`, `messenger_direct_open`, `messenger_poll_create`<br>**Notifications:** `notifications_inbox_list`, `notifications_inbox_mark_read`, `notifications_subscriptions_get_entity_state`, `notifications_subscriptions_update_entity_mute`, `notifications_preferences_get_quiet_hours`, `notifications_preferences_update_quiet_hours` | **Feed:** `feed_posts_list`, `feed_post_get`, `feed_posts_search`, `feed_post_create`, `feed_announcement_publish`, `feed_announcement_acknowledge`, `feed_ack_report_get`, `feed_groups_list`, `feed_group_create`, `feed_group_manage_member`, `feed_poll_create`, `feed_poll_vote`, `feed_poll_results_get`<br>**Audit:** `audit_events_query`, `audit_merkle_proof_verify`, `audit_compliance_bundle_export` |
