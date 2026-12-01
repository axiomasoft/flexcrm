# Инженерное решение исследования #11: Топология клеток, развязка `messenger` / `feed` и Contract Governance

## 1. Архитектурный Trade-Off: 6 клеток vs 5 клеток vs Гибрид

### 1.1 Критический аудит текущей реализации FlexCRM

**Что сделано правильно и подлежит сохранению:**
- **Физическое разделение контроля и данных (Plane 1 `flexcrm_control` vs Plane 2 `acc_<32hex>`):** исключает перекрёстную утечку L1-арендаторов на уровне СУБД и позволяет независимо масштабировать шарды до `cell_database_cap = 500` БД ([data-ownership.json](file:///home/vostrikov/projects/flexcrm/architecture/manifests/data-ownership.json#L10)).
- **Модель 5 фиксированных ролей на клетку (`_owner`, `_migrator`, `_maintenance`, `_runtime`, `_worker`) + `ENABLE + FORCE RLS` + `InitPlan` (`(SELECT current_setting(...))`):** строгий принцип наименьших привилегий без per-DB ролей и без `BYPASSRLS` у прикладных ролей ([ClusterRoleCatalog.php](file:///home/vostrikov/projects/flexcrm/modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php#L13-L127)).
- **Межклеточный транспорт:** подписанный Wire HTTP RPC (RFC 8785 JCS, `FlexCrm-Context-Sig`, дедлайн-резерв 150ms, `hop_count <= 2`, запрет вызова внутри открытой БД-транзакции) и Transactional Outbox (`integration.publish_event_v1()` через `SECURITY DEFINER`, без `DEFAULT`-партиции) ([wire-envelope.schema.json](file:///home/vostrikov/projects/flexcrm/contracts/_shared/wire-envelope.schema.json#L5), [integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L20-L25)).
- **Разнесение процессов `messenger-http` / `messenger-worker` / `reverb` (`ext-uv`, `nofile=65536`) отдельно от `feed-http` / `feed-worker`:** базовый контур оркестрации и образов уже заложен в [docker/app.Dockerfile](file:///home/vostrikov/projects/flexcrm/docker/app.Dockerfile#L73-L84) и [compose.prod.yaml](file:///home/vostrikov/projects/flexcrm/compose.prod.yaml#L239-L370).
- **WORM-аудит с Merkle-деревьями и Ed25519-якорением** ([AuditSchema.php](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Repositories/AuditSchema.php#L26-L230)) и **pre-ACK интенты Reverb** ([RealtimeIntentSchema.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Repositories/RealtimeIntentSchema.php#L20-L46)).

**Что сделано ошибочно / создаёт распределённый монолит и подлежит переделке:**
- **Незавершённый сплит коммита `800470a`:** разделены только директории `apps/messenger` и `apps/feed`, при этом обе клетки делят одни PG-роли `comms_social_*`, один `search_path`, один `/run/secrets/comms`, один Redis-префикс `comms_`, один Wire issuer `'comms'`, одну очередь `comms:*` и один каталог контрактов `contracts/comms/`.
- **Инвертированные PSR-4 неймспейсы и костыль `namespace_aliases`:** `FlexCrm\Modules\Audit\*\Webhooks` лежит в `modules/messenger`, `FlexCrm\Modules\Messenger\*\Erasure` — в `modules/feed`, а в [CellAssertions.php](file:///home/vostrikov/projects/flexcrm/tools/tests/Gate/CellAssertions.php#L51-L55) и [docker/app.Dockerfile](file:///home/vostrikov/projects/flexcrm/docker/app.Dockerfile#L80-L81) зашиты обходы изоляции (в образ `feed` пакуются все 4 модуля!).
- **Dual-driver шизофрения в `apps/feed`:** клетка поднимает 10 таблиц `SocKit` (`social.sck_*`) с `rls_mode='enforced'`, но одновременно тянет 4 пакета `axiomasoft/chatom*` и биндит `CompanyFeedStorePort => ChatomFeedStore` исключительно ради 1 вызова `MessageDocument::fromPlainText()` и прямого SQL-удаления `chatom_*` из `PgErasureContent` ([ChatomFeedStore.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/ChatomFeed/ChatomFeedStore.php#L24), [PgErasureContent.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Erasure/Repositories/PgErasureContent.php#L156)).
- **Скрытые кросс-схемные SQL-утечки:** `PgNotificationEvents::forTargets()` в `modules/notifications` напрямую делает `SELECT` из `social.feed_announcement_targets` и `social.feed_post_meta` ([PgNotificationEvents.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Repositories/PgNotificationEvents.php#L44-L64)), а `NotificationSchema` вешает RLS-политики на чужие таблицы `social.*` ([NotificationSchema.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Repositories/NotificationSchema.php#L14-L21)).
- **Отсутствие единого реестра клеток (`cells.json`):** список из 5 клеток с `'comms'` размазан минимум по 11 файлам шасси, схем и верификаторов (нарушение S17 и S13).

### 1.2 Сравнительная матрица вариантов топологии клеток

SOTA-бенчмарк (Slack, Shopify, Linear, Bitrix24, GitLab) показывает: физическое выделение макро-клетки оправдано, когда радикально различаются **(1) профиль нагрузки и SLA** (stateful WebSocket/Reverb + high-frequency write/read чата vs read-heavy корпоративная лента + compliance WORM/batch erasure), **(2) blast radius и доверенная зона секретов** (ключи Ed25519 для WORM-аудита и 152-ФЗ erasure, ключи AES-GCM для outbound webhooks, ключи омниканал-интеграций Telegram/WhatsApp), **(3) независимый цикл релизов и масштабирования**.

| Критерий | Вариант A: **6 чистых клеток** (`central`, `crm`, `files`, `messenger`, `feed`, `ai`) | Вариант B: 5 клеток (откат `messenger + feed → comms`) | Вариант C: Гибрид (6 клеток: `messenger` отдельно + переименовать `feed` в `platform-events` или выделить 7-ю `compliance`) |
|---|---|---|---|
| **Изоляция отказов (Blast Radius)** | **Высокая:** всплеск омниканала/Reverb/чата не деградирует WORM-аудит, Merkle-запечатывание и 152-ФЗ erasure; сбой batch-erasure/feed не роняет WS-доставку | **Низкая:** единый FPM-пул, общие воркеры и память; шторм уведомлений/чата бьёт по `audit`/`erasure` | **Высокая (6) / Максимальная (7)**, но 7-я клетка даёт лишние 2 контейнера + 5 PG-ролей ради малого RPS `audit` |
| **Профиль CPU / RAM / Runtime** | **Оптимальный:** `messenger` — stateful WS (`Reverb ext-uv`), latency-sensitive OLTP + омниканал; `feed` — read-heavy лента + периодический batch (`Merkle`, `Erasure`, `Webhooks`, `Outbox relay`) | **Смешанный:** один контейнер тащит и `Reverb`/`Chatom`, и `SocKit`, и `Audit WORM`, и `Erasure` | **Близок к A**, но 7-я клетка простаивает по CPU/RAM между окнами Merkle/Erasure |
| **Изоляция PG-ролей и секретов** | **100% чистая:** `messenger_*` не видит `audit.sys_audit_log`, `erasure-signing.json`, `webhooks` AES-ключи; `feed_*` не видит переписку `messenger.chatom_*` и ключи Telegram/WhatsApp | **Размытая:** один `comms_social_runtime` одновременно читает личные чаты, ленту, WORM-аудит и ключи омниканала + вебхуков | **Чистая**, но при 7 клетках растёт до 38 PG-ролей и +1 набор Wire-ключей |
| **Отсутствие `Chatom` в `feed`** | **Да (0 пакетов `chatom*` в `apps/feed`)** | Нет — `Chatom` и `SocKit` в одном vendor/container | Да |
| **Сложность деплоя и Docker-образов** | **Умеренная:** 6 образов, уже прописанных в `app.Dockerfile` и `compose.prod.yaml` | Ниже (-2 контейнера) | Выше: переписывать все `service.json`, `compose.prod.yaml`, `mcp-tools.json`, маршруты, CI |
| **Чистота миграций и схем БД** | **100% 1:1:** `messenger` → `{messenger, notifications}`; `feed` → `{feed, audit, integration}` | Проще физически, но смешивает 4 доменных схемы в одном `comms_social_owner` | Требует повторного рефакторинга имён клеток в контрактах и AST-фактах |
| **Соответствие `AGENTS.md` и модульной тарификации** | **100%:** `messenger` и `feed` — уже канонические ID в `AGENTS.md`, `service.schema.json`, `modules.schema.json`, `mcp-tool-descriptor.schema.json` | **Противоречит** текущему контракту `AGENTS.md`, `apps/*`, `service.schema.json`, `mcp-tool-descriptor.schema.json` | Ломает существующие ID клеток (`feed` уже закреплён в `service.schema.json` и `capabilities.json`) |
| **Затраты на межклеточные вызовы (Wire/Outbox)** | **Минимальные:** 2 редких/пакетных взаимодействия: `feed → messenger` (announcement fanout batch и 152-ФЗ erasure RPC) | 0 между `messenger` и `feed` | При 7 клетках добавляется синхронный/асинхронный hop `feed ↔ compliance` |
| **DX и скорость разработки** | **Высокая:** малый контекст клетки (`messenger` ~14.3k LOC, `feed` ~12.9k LOC), быстрые unit/deptrac прогоны | Средняя (монолитная клетка ~27.2k LOC) | Средняя (фрагментация при 7 клетках) |
| **Трудозатраты приведения к идеалу** | **~5–7 инженеро-дней** (завершение уже начатого сплита + `cells.json` + чистый `SocKit`) | **~6–8 инженеро-дней** (обратное слияние `apps/{messenger,feed} → apps/comms`, правка всех схем, Dockerfile, compose, тестов, `AGENTS.md` — при потере изоляции!) | **~10–14 инженеро-дней** (создание новой клетки + миграция всех манифестов) |

### 1.3 Доказанный выбор финальной топологии

**Финальное архитектурное решение: Вариант A — 6 чистых физически изолированных макро-клеток (`central`, `crm`, `files`, `messenger`, `feed`, `ai`).**

**Инженерное доказательство:**
1. **Обратный откат (Вариант B) экономически невыгоден и архитектурно регрессивен:** физическая структура `apps/messenger`, `apps/feed`, `compose.prod.yaml`, `docker/app.Dockerfile`, `service.schema.json`, `modules.schema.json`, `mcp-tool-descriptor.schema.json` и `tools/deptrac/modules-{messenger,feed}.yaml` **уже переведены на 6 клеток**. Откат в `comms` стоит столько же (~6–8 дн.), но уничтожает изоляцию секретов (смешивает ключи омниканала с ключами подписи WORM-аудита и 152-ФЗ erasure) и объединяет stateful Reverb/Chatom с compliance-нагрузкой.
2. **Седьмая клетка (Вариант C) избыточна:** `Audit` + `152-ФЗ Erasure` + `Outbound Webhooks` имеют событийный/compliance-профиль без WebSocket-нагрузки и органично живут в клетке `feed` (рядом с корпоративной лентой `Feed`/`SocKit` и ретранслятором `tenant-outbox-relay`), не создавая лишних контейнеров и не нарушая канонический словарь из 6 ID клеток.
3. **Низкая связность после развязки:** между `messenger` и `feed` остаются всего **два** строго типизированных межклеточных контракта (пакетная доставка уведомлений об объявлениях `feed → messenger` и оркестрация 152-ФЗ erasure `feed → messenger`), при этом **нулевое** пересечение PG-схем, ролей, секретов, Redis-префиксов и PHP-классов.

```mermaid
flowchart TB
    subgraph CP["Plane 1: flexcrm_control (PG 19)"]
        C_CENTRAL["Cell: central\nModules: GlobalIdentity, Entitlements,\nProvisioning, AiMetering, SaasBilling\nRole prefix: cp_*\nSchemas: identity, entitlements, provisioning,\nbilling, ai_metering, integration"]
    end

    subgraph TP["Plane 2: acc_<32hex> (PG 19, 33 fixed cluster roles)"]
        C_CRM["Cell: crm\nModules: OrgStructure, AccessControl,\nVerticalHost, Crm, Tasks, DynamicProcesses,\nCalendar, Attendance, TenantCommerce,\nVerticals/Construction\nRole prefix: crm_core_*\nSchemas: org, access, crm, tasks,\noffice_ops, commerce, vert_construction"]

        C_FILES["Cell: files\nModules: DocumentVault, OfficeCollab,\nSpreadsheets, DocumentTemplates\nRole prefix: office_files_*\nSchemas: files"]

        C_MSG["Cell: messenger (+ Reverb :8081)\nModules: Messenger, Notifications\nRole prefix: messenger_*\nSchemas: messenger, notifications"]

        C_FEED["Cell: feed\nModules: Feed (pure SocKit), Audit\n(WORM + Webhooks + 152-FZ Erasure)\nRole prefix: feed_*\nSchemas: feed, audit, integration (owner)"]

        C_AI["Cell: ai (+ AgentHub sidecar)\nModules: ExternalEgress (Proxyma),\nKnowledgeRag, AgentRuntime,\nOfficeAiBridge, McpHub\nRole prefix: ai_gateway_*\nSchemas: ai, ai_agt, ai_knk, ai_pxm"]

        OUTBOX[("Schema: integration\nSECURITY DEFINER API\npublish_event_v1() / FencedConsumer")]
    end

    C_CENTRAL -. "Signed Wire RPC + Contour B Outbox" .-> C_CRM
    C_MSG -- "Wire RPC: access, files, crm.resolve" --> C_CRM
    C_MSG -- "Wire RPC: uploads, blobs, acl" --> C_FILES
    C_FEED -- "Wire RPC: erasure.purge_subject" --> C_MSG
    C_FEED -- "Wire RPC: nodes.request_erasure" --> C_FILES
    C_FEED -- "Wire RPC: knowkit.purge_subject,\nproxyma.deliver_webhook" --> C_AI
    C_FEED -- "Wire RPC: access, wakeups" --> C_CRM

    C_CRM <--> OUTBOX
    C_FILES <--> OUTBOX
    C_MSG <--> OUTBOX
    C_FEED <--> OUTBOX
    C_AI <--> OUTBOX
```

---

## 2. Целевое владение: `Messenger`, `Notifications`, `Feed` (без `Chatom`), `Audit`, `Webhooks`, `152-ФЗ Erasure`

### 2.1 Критический разбор и выбор вариантов для 3 спорных подсистем

#### Узел A: `Feed` — ликвидация `ChatomFeedStore` и переход на чистый `SocKit`

**Почему возникла dual-driver шизофрения (факт из кода):**
- `PublishFeedPostAction::handle()` ([PublishFeedPostAction.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Application/Actions/PublishFeedPostAction.php#L55-L63)) вызывает `$this->store->publish($access, $post)` **внутри открытой БД-транзакции** (`$this->transaction->run(...)`).
- Реальный код `.private-vendor/sockit/packages/core/src/Operations/Internal/Envelope/Envelope.php` ([Envelope.php](file:///home/vostrikov/projects/flexcrm/.private-vendor/sockit/packages/core/src/Operations/Internal/Envelope/Envelope.php#L483-L488)) и `Posts::readMany()` ([Posts.php](file:///home/vostrikov/projects/flexcrm/.private-vendor/sockit/packages/posts/src/Posts.php#L146-L148)) **жёстко запрещают внешнюю транзакцию** (`transactionLevel() !== 0 => ProblemCode::ConfigurationInvalid`), так как `SocKit\Operations` сам владеет транзакцией квитанций (`sck_receipts`) и локального outbox (`sck_outbox`).
- Из-за этого [SocKitGate.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/SocKit/SocKitGate.php#L46) захардкодил `G5 => false`, а [CompanyFeedServiceProvider.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/CompanyFeedServiceProvider.php#L44) оставил `CompanyFeedStorePort => ChatomFeedStore`.
- При этом [ChatomFeedStore.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/ChatomFeed/ChatomFeedStore.php#L13-L34) **вообще не пишет в таблицы `chatom_*`**! Единственная причина подключения `axiomasoft/chatom` в `Feed` — строка 24: `MessageDocument::fromPlainText($post->body)->toArray()`. А `FeedPolls` уже работает на собственных PG-таблицах `feed_poll_*` и **не использует `axiomasoft/chatom-poll`**.

| Вариант для `Feed` | Надёжность / Атомарность | Чистота кода и DX | Производительность | Стоимость внедрения | Риски |
|---|---|---|---|---|---|
| **Вариант A (Рекомендованный): Чистый `SocKitPostStore` по нативному протоколу `SocKit\Operations` + идемпотентная проекция host-таблиц (`feed_post_meta`, `feed_stream_entries`)** | **Высокая (S05):** Tx1 = `SocKit\Posts::create()` с `CommandKey` (пишет `sck_posts`, `sck_post_revisions`, `sck_receipts`, `sck_outbox`), Tx2 = идемпотентный upsert `feed_post_meta` + `feed_stream_entries` + `feed_announcement_targets` + `integration.events` (догоняется ретранслятором `sck_outbox` при падении между Tx1 и Tx2) | **Максимальная:** 0 `Chatom`, G1–G6 зелёные, используется официальный `#[Api]` `SocKit\Posts` | 2 короткие локальные PG-транзакции (~2–4 мс) | **Низкая (~1.5 дня)** | Требует idempotent replay из `sck_outbox` при падении между Tx1/Tx2 (уже заложено в `SocKit`) |
| **Вариант B: Удалить `SocKit` и хранить всё только в `feed_*`** | Высокая (1 Tx) | Средняя — дублировать группы, реакции, ревизии, аудит-поверхности вручную | Выше на 1 Tx | Высокая (переписать `Groups`, `Reactions`, `Revisions`) | Выброшенная работа по интеграции `axiomasoft/sockit*` и потеря экосистемной совместимости |
| **Вариант C: Прямой SQL в `feed.sck_posts` внутри host-транзакции (как сейчас делает `FeedGroupRepository`)** | Высокая (1 Tx) | **Низкая:** обход `SocKit\Operations`, `sck_receipts` и `SocKit\Audience\AudienceGate`, использование `@Internal` классов | Максимальная | Минимальная | Хрупкость при обновлении `axiomasoft/sockit` (`0.1.0 → 1.0`), обход инвариантов SocKit |

**Решение по `Feed`:** **Вариант A** — перевести `CompanyFeedStorePort` на `SocKitPostStore`, перестроить `PublishFeedPostAction` так, чтобы `SocKit\Posts::create()` вызывался **вне** внешней транзакции (`transactionLevel() === 0`), заменить `MessageDocument::fromPlainText()` локальным VO `FeedRichDocument::fromPlainText()` (~20 LOC), удалить `ChatomFeedStore`, объединить дублирующиеся `CompanyFeedServiceProvider`, удалить все 4 пакета `axiomasoft/chatom*` и `apps/feed/config/chatom.php`. `FeedPolls` остаётся полностью автономным на таблицах `feed.feed_poll_*`.

---

#### Узел B: `Outbound Webhooks` (`webhook_subscriptions`, `webhook_deliveries`, `webhook_dlq`)

**Дефект текущего кода:** 23 файла физически лежат в `modules/messenger/src/*/Webhooks/`, но имеют неймспейс `FlexCrm\Modules\Audit\*\Webhooks\`, а `PostgresOutboxEventPublisher`, `NatsJetStreamEventPublisher` (`modules/audit`) и `PgFeedEvents` (`modules/feed`) напрямую импортируют `OutboundWebhookOutboxConsumer` и `WebhookControl` ([PostgresOutboxEventPublisher.php](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Transport/PostgresOutboxEventPublisher.php#L7-L8), [PgFeedEvents.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Repositories/PgFeedEvents.php#L11)).

| Вариант владельца `Outbound Webhooks` | Изоляция секретов и доменов | Сложность переноса | Соответствие SOTA | Риски |
|---|---|---|---|---|
| **Вариант A (Рекомендованный): `feed` / `modules/audit` (схема `audit`, таблицы `audit.webhook_*`) + egress data-plane через `ai/Proxyma`** | **Высокая:** `feed` уже владеет `integration` outbox relay и `audit` event-stream всех клеток; `messenger` полностью освобождается от AES-ключей клиентских вебхуков и Wire-вызовов в `ai/Proxyma` | **Низкая:** `git mv` 23 файлов из `modules/messenger/src/*/Webhooks` → `modules/audit/src/*/Webhooks` **без смены их текущего PSR-4 неймспейса** `FlexCrm\Modules\Audit\*\Webhooks`! | **Высокое:** Webhooks — часть Event/Integration Control Plane рядом с Audit и Outbox Relay, отдельно от чата | Потребуется переключить консьюмер на приём событий всех 5 tenant-клеток (не только `'comms'`) |
| **Вариант B: Оставить в `messenger` (переименовать в `FlexCrm\Modules\Messenger\*\Webhooks`)** | **Низкая:** мессенджер-клетка владеет подписками на события CRM, Tasks, Files, Feed и Audit; смешивание Reverb/Chat с интеграционной шиной | Средняя (переименование 23 файлов + правки всех тестов) | Слабое | При расширении `WebhookControl::EVENT_TYPES` на `crm.*`/`files.*` `messenger` превращается в интеграционный хаб |
| **Вариант C: Перенести в `ai/ExternalEgress` (рядом с `Proxyma`)** | **Средняя:** смешивает клиентский Webhook Control Plane с AI/LLM/RAG runtime, pgvector и taint-изоляцией | Высокая (переписывание миграций, ролей, маршрутов, контрактов) | Среднее | Увеличивает поверхность атаки `ai`-клетки и смешивает AI-тарифы с базовой интеграцией |

**Решение по `Outbound Webhooks`:** **Вариант A** — канонический владелец `feed` / `modules/audit` (схема `audit`: `audit.webhook_subscriptions`, `audit.webhook_deliveries`, `audit.webhook_dlq`). `OutboundWebhookOutboxConsumer` перестаёт фильтровать по `producerCell === 'comms'` и принимает события из декларативного реестра `WebhookControl::EVENT_TYPES` от любой авторизованной tenant-клетки (`crm`, `files`, `messenger`, `feed`, `ai`). Вместо прямого импорта `OutboundWebhookOutboxConsumer` из других клеток маршрутизация на консьюмер `'audit.webhook_outbound'` выполняется декларативно через конфиг/контракт `packages/outbox` (`OutboxConsumerNames::WEBHOOK_OUTBOUND` / таблица подписок в `integration`). В `messenger` остаются **только** входящие омниканал-вебхуки (`/webhooks/omni/{provider}/{binding_key}`).

---

#### Узел C: `152-ФЗ Subject Erasure Orchestrator`

**Дефект текущего кода:** 21 файл лежит в `modules/feed/src/*/Erasure/` под неймспейсом `FlexCrm\Modules\Messenger\*\Erasure`, создаёт `comms.msg_erasure_{jobs,receipts}`, напрямую лезет SQL-запросами и через `Chatom\Messages\Contracts\Messages` в таблицы `comms.chatom_*`, `comms.msg_*`, `audit.ntf_*`, `social.sck_*`, `social.feed_*`, и при финализации пишет `audit.sys_erasure_certificates` с FK на `audit.audit_merkle_roots` ([PgErasureContent.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Erasure/Repositories/PgErasureContent.php#L18-L207), [PgFinalizeErasure.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Erasure/Repositories/PgFinalizeErasure.php#L58-L80)).

| Вариант для `152-ФЗ Erasure` | Строгость изоляции клеток | Доказательность 152-ФЗ / РКН №179 | Надёжность (S04/S05) | Сложность |
|---|---|---|---|---|
| **Вариант A (Рекомендованный): Оркестратор в `feed` / `modules/audit` (схема `audit`), кросс-клеточные участники строго по Wire RPC (`<cell>.erasure.purge_subject` + `get_status`)** | **100%:** `feed` никогда не читает `messenger.*` и `notifications.*`; `messenger` сам чистит 3 пространства Chatom, `msg_*`, `ntf_*` и рвёт Reverb-сессии | **Максимальная:** `sys_erasure_jobs`, `sys_erasure_receipts` и `sys_erasure_certificates` в одной транзакции с `audit.audit_merkle_roots` | **Максимальная:** каждая клетка идемпотентно реконсилирует по `erasure_job_id` | Средняя (~2 дня на выделение `messenger.erasure.*` Wire endpoint) |
| **Вариант B: Вынести оркестратор в `central`** | Высокая, но **нарушает границу Plane 1 / Plane 2**: `central` не имеет права держать tenant PII и ходить в `acc_<hex>` напрямую | Слабее (нужен cross-plane hop к `audit.audit_merkle_roots`) | Средняя | Высокая |
| **Вариант C: Оставить прямой SQL из `feed` через `SECURITY DEFINER`** | **Нарушает S08/S13:** разрушает изоляцию схем и заставляет `feed` знать внутреннюю схему `Chatom` | Средняя | Низкая (хрупкость при смене схемы `messenger`) | Низкая |

**Решение по `152-ФЗ Erasure`:** **Вариант A** — перенос оркестратора в `modules/audit/src/*/Erasure/` (неймспейс `FlexCrm\Modules\Audit\*\Erasure`, таблицы `audit.sys_erasure_jobs`, `audit.sys_erasure_receipts`, `audit.sys_erasure_certificates`), локальная зачистка `feed.*` через intra-cell контракт `FlexCrm\Modules\Feed\Contracts\FeedSubjectErasurePort`, зачистка `messenger` + `notifications` + Reverb-сессий — строго через новый подписанный Wire RPC `messenger.erasure.purge_subject` / `messenger.erasure.get_status` (аналогично `files.nodes.request_erasure` и `ai.knowkit.purge_subject`).

---

### 2.2 Сводная таблица целевого владения 6 подсистем

| Подсистема | Целевой владелец (Клетка / Модуль) | PG 19 Схема | PG 19 Роли | Wire Префикс и Операции | Удаляемые кросс-импорты и утечки |
|---|---|---|---|---|---|
| **Messenger** (`Chatom`, `EntityDiscussions`, `Omnichannel`, `Reverb`) | `messenger` / `modules/messenger` | `messenger` *(переименована из `comms`)* | `messenger_{owner,migrator,maintenance,runtime,worker}` | `/internal/v1/messenger/*`: `messenger.channels.ensure_entity`, `messenger.channels.revoke_access`, `messenger.entities.exists_batch`, `messenger.erasure.purge_subject`, `messenger.erasure.get_status` | Удалить `Audit\*\Webhooks` из `modules/messenger`, удалить `Audit\Infrastructure\Security\*` (вынести в `packages/{runtime,wire}`), переместить `RequireMessengerTariff` и `RequireOmnichannelWebhookEntitlement` из `Presentation/Http/Erasure/` в `Presentation/Http/Middleware/` |
| **Notifications** (`ntf_*`, inbox, digest, Reverb intents) | `messenger` / `modules/notifications` | `notifications` *(вынесена из `audit`)* | `messenger_{owner,migrator,maintenance,runtime,worker}` | `/internal/v1/notifications/*`: `messenger.notifications.dispatch_batch` | Удалить `SELECT` из `social.feed_announcement_targets`/`social.feed_post_meta` в `PgNotificationEvents::forTargets()` и RLS-политики на `social.*` из `NotificationSchema`; удалить `CommsEventConsumer` из `apps/feed`; перевести `can_subscribe_realtime_scope_v1('group', ...)` на проекцию `notifications.ntf_group_members_ref` (обновляется по событиям `feed.group.member_{joined,left}`) |
| **Feed** (`SocKit`, посты, объявления, опросы, activity stream) | `feed` / `modules/feed` | `feed` *(переименована из `social`)* | `feed_{owner,migrator,maintenance,runtime,worker}` | `/internal/v1/feed/*`: `feed.entities.exists_batch` *(при необходимости)* | Удалить `ChatomFeedStore`, 4 пакета `axiomasoft/chatom*`, `apps/feed/config/chatom.php`, `ChatomBindings`, `MessengerAccess`, `Notifications\*`, `ReverbRealtimePublisher`, `PgFeedEvents → OutboundWebhookOutboxConsumer`, дубль `CompanyFeedServiceProvider` |
| **Audit** (WORM `sys_audit_log`, Merkle Ed25519, архив S3) | `feed` / `modules/audit` | `audit` *(очищена от `ntf_*`)* | `feed_{owner,migrator,maintenance,runtime,worker}` | `/internal/v1/audit/*`: `feed.audit.append_record` | Удалить прямой импорт `WebhookControl` / `OutboundWebhookOutboxConsumer` из `PostgresOutboxEventPublisher` и `NatsJetStreamEventPublisher` (заменить декларативным контрактом маршрутизации outbox); вынести `AuditProcessScope`/`AuditActiveSession`/`PgAuditEpochFence` в `packages/{runtime,wire}` |
| **Outbound Webhooks** (`webhook_subscriptions`, `deliveries`, `dlq`) | `feed` / `modules/audit` *(поддомен `Audit/Webhooks`)* | `audit` *(таблицы `audit.webhook_*`)* | `feed_{owner,migrator,maintenance,runtime,worker}` | Исходящий: `ai.proxyma.deliver_webhook`; REST: `/api/v1/webhooks/*` | `git mv` 23 файлов + `OutboundWebhookBindings` + миграции из `messenger` в `audit`/`apps/feed`; удалить зависимость от `MessengerAccess` и `ValidateTariffEntitlementStage` (заменить на `AuditAccess` + `TariffGatePort` из `packages/runtime`) |
| **152-ФЗ Subject Erasure** (оркестратор + сертификаты РКН №179) | `feed` / `modules/audit` *(поддомен `Audit/Erasure`)* | `audit` *(таблицы `audit.sys_erasure_jobs`, `sys_erasure_receipts`, `sys_erasure_certificates`)* | `feed_{owner,migrator,maintenance,runtime,worker}` | Входящий: `/internal/v1/erasure/purge-subject` (`feed.erasure.erase_subject_data`); Исходящие: `messenger.erasure.{purge_subject,get_status}`, `files.nodes.{request_erasure,get_erasure_status}`, `ai.knowkit.purge_subject` | `git mv` 21 файла из `modules/feed/src/*/Erasure` в `modules/audit/src/*/Erasure`; удалить `Chatom\Messages`, `PgErasureContent` (часть Chatom/Messenger/Notifications), `PgErasureInventory` (проверку `comms.chatom_*`), `RealtimeSessions`, `RealtimePublisherPort`, `reverb_state` из `apps/feed` |

### 2.3 Sequence-диаграмма чистого кросс-клеточного 152-ФЗ Subject Erasure

```mermaid
sequenceDiagram
    autonumber
    actor Operator as Compliance Officer / Caller
    participant Audit as "feed cell (Audit/Erasure Orchestrator)"
    participant Feed as "feed cell (FeedSubjectErasurePort)"
    participant Msg as "messenger cell (Messenger + Notifications + Reverb)"
    participant Files as "files cell (DocumentVault)"
    participant AI as "ai cell (KnowledgeRag / KnowKit)"

    Operator->>Audit: POST /api/v1/erasure/requests (or Wire feed.erasure.erase_subject_data)
    Audit->>Audit: Tx: INSERT audit.sys_erasure_jobs (phase=1, status='preflight')
    Audit-->>Operator: 202 Accepted {id, status: "preflight"}

    Note over Audit: Phase 1 (Preflight, DB txLevel=0)
    Audit->>Audit: Verify local audit.* + feed.* readiness & Ed25519/HMAC secrets
    Audit->>Msg: GET /ready + OPTIONS /internal/v1/messenger/erasure/purge-subject
    Audit->>Files: GET /ready + OPTIONS /internal/v1/files/nodes/request-erasure
    Audit->>AI: GET /ready + OPTIONS /internal/v1/knowkit/erasure/purge-subject
    Audit->>Audit: Tx checkpoint (phase=2, status='running')

    Note over Audit,Msg: Phase 2 (Session Revocation + Messenger/Notifications Purge)
    Audit->>Msg: Wire POST /internal/v1/messenger/erasure/purge-subject (operation_id=job_id)
    Msg->>Msg: Revoke Redis sessions & terminate Reverb WS (ReverbRealtimePublisher)
    Msg->>Msg: Batched purge: messenger.chatom_{msg,ent,omni}_*, msg_*, notifications.ntf_*
    Msg-->>Audit: 200/202 ErasureCellReceipt {cell: "messenger", operation_id, status, spaces_checked}
    Audit->>Audit: Tx checkpoint (cell_receipts_json.messenger, phase=3)

    Note over Audit,Files: Phase 3 (Files / Legal Hold Check)
    Audit->>Files: Wire POST /internal/v1/files/nodes/request-erasure (operation_id=job_id)
    Files-->>Audit: 200/202 ErasureCellReceipt {cell: "files", status, holds[]}
    Audit->>Audit: Tx checkpoint (cell_receipts_json.files, held_artifacts, phase=4)

    Note over Audit,Feed: Phase 4 (Local Feed Content & Derived Purge via intra-cell Port)
    Audit->>Feed: FeedSubjectErasurePort::purgeBatch(scope, job, batchSize=500)
    Feed->>Feed: Tx: redact feed.sck_posts + sck_post_revisions, feed_post_meta, feed_stream_entries, feed_poll_*, feed_announcement_*
    Feed-->>Audit: nextCheckpoint / completed
    Audit->>Audit: Tx checkpoint (phase=5)

    Note over Audit,AI: Phase 5 (AI RAG / PII Map Purge)
    Audit->>AI: Wire POST /internal/v1/knowkit/erasure/purge-subject (HMAC subject hash)
    AI-->>Audit: 200/202 ErasureCellReceipt {cell: "ai", status}
    Audit->>Audit: Tx checkpoint (status='awaiting_cell_completion', phase=6)

    Note over Audit: Phase 6 (Reconciliation + Merkle Anchor + Signed Receipt)
    loop Until messenger, files, ai receipts are terminal
        Audit->>Msg: Wire GET /internal/v1/messenger/erasure/{job_id} (if accepted)
        Audit->>Files: Wire GET /internal/v1/files/nodes/erasure/{job_id} (if accepted)
    end
    Audit->>Audit: Append WORM audit.sys_audit_log ('audit.erasure.completed') + Merkle anchor
    Audit->>Audit: Tx: INSERT audit.sys_erasure_certificates + audit.sys_erasure_receipts (Ed25519 JCS) + UPDATE job status
```

---

## 3. План ликвидации инвертированных PSR-4 неймспейсов и кросс-клеточных циклов (все 14 точек рассинхрона)

### 3.1 Полная пофайловая таблица устранения всех 14 точек рассинхрона

| Точка # | Файл / Артефакт (факт в репозитории) | Фактический дефект | Точное действие устранения |
|---|---|---|---|
| **1** | [apps/comms/](file:///home/vostrikov/projects/flexcrm/apps/comms) (`storage/runs/{1234abcd,c3242230,f33a46be}/logs/laravel.log`) | Брошенная директория старой клетки на диске | `rm -rf apps/comms` (и добавить `apps/comms` в CI denylist / проверку `cells.json`: директории в `apps/` строго равны списку `cells[].id`) |
| **2a** | [modules/messenger/composer.json](file:///home/vostrikov/projects/flexcrm/modules/messenger/composer.json#L2-L19) | Дублирование имени пакета `flexcrm/messenger` (совпадает с `apps/messenger/composer.json`); инвертированный PSR-4 для `FlexCrm\Modules\Audit\*\Webhooks\` | Переименовать пакет модуля в `"flexcrm/module-messenger"` (по аналогии с `"flexcrm/module-*"`); удалить 3 строки `FlexCrm\Modules\Audit\*\Webhooks\` из `autoload.psr-4`; переместить все 23 файла `Webhooks` в `modules/audit` (см. §3.2) |
| **2b** | [apps/messenger/composer.json](file:///home/vostrikov/projects/flexcrm/apps/messenger/composer.json#L180-L187) | Маппит `Audit\*\Webhooks` в `modules/messenger/src/*/Webhooks/` и напрямую автолоадит `Audit\Domain` и `Audit\Infrastructure\Security` из `../../modules/audit/src/` | Удалить 5 строк `FlexCrm\Modules\Audit\*` из `autoload.psr-4`; оставить только `FlexCrm\Messenger\`, `FlexCrm\Modules\Messenger\`, `FlexCrm\Modules\Notifications\` (через path-репозиторий `flexcrm/module-messenger` + `flexcrm/module-notifications` и зависимости на `packages/*`) |
| **2c** | [modules/messenger/src/Presentation/Http/Erasure/](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Presentation/Http/Erasure/RequireMessengerTariff.php#L5) (`RequireMessengerTariff.php`, `RequireOmnichannelWebhookEntitlement.php`) | 2 Messenger HTTP middleware ошибочно положены в папку и неймспейс `Presentation\Http\Erasure` | `git mv` в `modules/messenger/src/Presentation/Http/Middleware/` + смена `namespace FlexCrm\Modules\Messenger\Presentation\Http\Middleware;` + обновление импортов в роутах `Messenger` |
| **2d** | [modules/messenger/src/Infrastructure/Webhooks/Repositories/SignedCommsEntitlements.php](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Infrastructure/Webhooks/Repositories/SignedCommsEntitlements.php#L5-L16) | Общий верификатор Ed25519-снимков тарифа лежит в `messenger/Webhooks` под неймспейсом `Audit\Infrastructure\Webhooks\Repositories` | Извлечь нейтральный `FlexChassis\Runtime\Entitlements\RedisSignedEntitlementGate` (с передачей `allowedKeys` и `secretDir` из конфига клетки) в `packages/runtime`; удалить `SignedCommsEntitlements.php` |
| **3a** | [modules/feed/composer.json](file:///home/vostrikov/projects/flexcrm/modules/feed/composer.json#L9-L21) | Требует `"axiomasoft/chatom": "^1.0"` и маппит `FlexCrm\Modules\Messenger\*\Erasure\` в `src/*/Erasure/` | Удалить `"axiomasoft/chatom"`; удалить 3 строки `FlexCrm\Modules\Messenger\*\Erasure\` из `autoload.psr-4`; переименовать в `"flexcrm/module-feed"`; выполнить `git mv` 21 файла `Erasure` в `modules/audit` (см. §3.2) |
| **3b** | [apps/feed/composer.json](file:///home/vostrikov/projects/flexcrm/apps/feed/composer.json#L15-L18) и [L190-L201](file:///home/vostrikov/projects/flexcrm/apps/feed/composer.json#L190-L201) | Требует 4 пакета `axiomasoft/chatom*`, содержит их path-репозитории (L40–78) и автолоадит `Messenger`, `Notifications`, `Audit\*\Webhooks`, `Messenger\*\Erasure` | Удалить 4 пакета `axiomasoft/chatom*` из `require` и `repositories`; очистить `autoload.psr-4` строго до `FlexCrm\Feed\`, `FlexCrm\Modules\Feed\`, `FlexCrm\Modules\Audit\` |
| **3c** | [apps/feed/bootstrap/providers.php](file:///home/vostrikov/projects/flexcrm/apps/feed/bootstrap/providers.php#L5-L39), [apps/feed/config/chatom.php](file:///home/vostrikov/projects/flexcrm/apps/feed/config/chatom.php), [apps/feed/config/broadcasting.php](file:///home/vostrikov/projects/flexcrm/apps/feed/config/broadcasting.php) | Регистрирует 4 провайдера `Chatom*`, импортирует `MessengerAccess`, грузит два одноимённых `CompanyFeedServiceProvider`, тянет `modules/messenger/config/chatom.php` и `modules/notifications/config/broadcasting.php` | Удалить `Chatom*ServiceProvider` и `MessengerAccess` из `providers.php` (заменить `FeedPrincipal` на `FeedAccess`/admitted request attribute `FeedAccess::class`); слить `modules/feed/src/Infrastructure/Providers/CompanyFeedServiceProvider.php` в `modules/feed/src/CompanyFeedServiceProvider.php` и удалить дубль; `git rm apps/feed/config/chatom.php`; заменить `apps/feed/config/broadcasting.php` на автономный `['default' => 'null', ...]` |
| **4** | [architecture/manifests/modules.json](file:///home/vostrikov/projects/flexcrm/architecture/manifests/modules.json#L230-L283) + [tools/deptrac/modules-messenger.yaml](file:///home/vostrikov/projects/flexcrm/tools/deptrac/modules-messenger.yaml) + [modules-feed.yaml](file:///home/vostrikov/projects/flexcrm/tools/deptrac/modules-feed.yaml) | Цикл `Notifications → Audit`, `Messenger → Audit`, `Feed → Messenger, Notifications`; общие схемы `comms`/`audit`; костыль `namespace_aliases` | Привести граф к строгому intra-cell DAG: `Notifications(messenger): depends_on=[]`, `Messenger(messenger): depends_on=["Notifications"]`, `Feed(feed): depends_on=[]`, `Audit(feed): depends_on=["Feed"]` (для `FeedSubjectErasurePort`); удалить `namespace_aliases` из `modules.json` и `modules.schema.json`; очистить `modules-messenger.yaml` и `modules-feed.yaml` от regex-исключений |
| **5** | [NatsJetStreamEventPublisher.php](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Transport/NatsJetStreamEventPublisher.php#L7-L8), [PostgresOutboxEventPublisher.php](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Transport/PostgresOutboxEventPublisher.php#L7-L8), [PgFeedEvents.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Repositories/PgFeedEvents.php#L11) | Прямой импорт `WebhookControl` и `OutboundWebhookOutboxConsumer` из кода `messenger` + проверка `producerCell === 'comms'` | После `git mv Webhooks → modules/audit` ввести контракт `OutboxWebhookRouting` (или константу `audit.webhook_outbound` в конфиге/контракте маршрутизатора outbox); убрать прямой импорт `OutboundWebhookOutboxConsumer` из `PgFeedEvents` и `NatsJetStreamEventPublisher`/`PostgresOutboxEventPublisher`; проверять `producerCell` против разрешённых tenant-клеток из `cells.json` |
| **6a** | [apps/feed/bootstrap/FeedFeaturesServiceProvider.php](file:///home/vostrikov/projects/flexcrm/apps/feed/bootstrap/FeedFeaturesServiceProvider.php#L7-L61) | Импортирует `Chatom`, `Messenger\*` (`ChatomBindings`, `CommsRuntimeBindings`, `FlexCrmChannelNamer`, `PgMemberlessChat`, `MessengerProblemResponse`) и `Notifications\*` (`CommsEventConsumer`, `NotificationEvents`, `ReverbRealtimePublisher`, `PgNotificationEvents`, `PgNotifications`, `RedisRealtimeSessions`) | Полностью переписать на чистые биндинги `feed`: `CellRuntimeBindings::register($app, cell: 'feed', peers: ['crm', 'files', 'messenger', 'ai'])`, `FeedWorker → FeedEventConsumer` (консьюмер `'feed'`), `Audit` + `Webhooks` + `Erasure` биндинги; 0 импортов `Chatom`/`Messenger`/`Notifications` |
| **6b** | [apps/feed/bootstrap/ErasureBindings.php](file:///home/vostrikov/projects/flexcrm/apps/feed/bootstrap/ErasureBindings.php#L15-L114) | Импортирует `Messenger\*\Erasure`, `CommsRuntimeBindings`, `Chatom\Messages`, `Notifications\*`, `ReverbRealtimePublisher`, читает `reverb_state` Redis и `/run/secrets/comms/erasure` | Перевести на `FlexCrm\Modules\Audit\*\Erasure`, `FeedSubjectErasurePort`, `WireErasureMessenger` (новый Wire-клиент в `messenger`), `WireErasureFiles`, `WireKnowKitSubjectPurge`; удалить `Chatom\Messages`, `RealtimeSessions`, `ReverbRealtimePublisher`, `reverb_state`; ключи из `/run/secrets/feed/erasure` |
| **6c** | [apps/messenger/bootstrap/providers.php](file:///home/vostrikov/projects/flexcrm/apps/messenger/bootstrap/providers.php#L19-L20), [CommsRuntimeBindings.php](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Infrastructure/CommsRuntimeBindings.php#L15), [apps/messenger/routes/console.php](file:///home/vostrikov/projects/flexcrm/apps/messenger/routes/console.php#L21) | `messenger` импортирует `AuditProcessScope`, `AuditActiveSession`, `PgAuditEpochFence` из `modules/audit` | Перенести 3 универсальных класса в `packages/runtime` (`CellProcessScope`) и `packages/wire` (`WireActiveSession`, `PgAccessEpochFence`); удалить `CommsRuntimeBindings` (заменить нейтральным `CellRuntimeBindings` в `packages/runtime`); перенести `comms:webhooks:*` из `apps/messenger/routes/console.php` в `apps/feed/routes/console.php` |
| **7** | [apps/feed/config/database.php](file:///home/vostrikov/projects/flexcrm/apps/feed/config/database.php#L18-L55), [apps/messenger/config/database.php](file:///home/vostrikov/projects/flexcrm/apps/messenger/config/database.php#L18-L41), [apps/messenger/bootstrap/app.php](file:///home/vostrikov/projects/flexcrm/apps/messenger/bootstrap/app.php#L15-L18), [apps/messenger/config/reverb.php](file:///home/vostrikov/projects/flexcrm/apps/messenger/config/reverb.php#L31) | `apps/feed` делает `require modules/notifications/config/reverb-state.php`; обе клетки используют `DB_DATABASE=comms`, `search_path=comms,social,audit,integration,ext,pg_temp`, Redis-префикс `comms_` | В `apps/feed/config/database.php`: удалить `reverb_state`, установить `DB_DATABASE=feed`, `search_path=feed,audit,integration,ext,pg_temp`, Redis `prefix => 'feed_'`. В `apps/messenger/config/database.php` и `bootstrap/app.php`: установить `DB_DATABASE=messenger`, `search_path=messenger,notifications,integration,ext,pg_temp`, Redis `prefix => 'messenger_'` (с переходным dual-read окна cutover, §6.1), Reverb scaling channel `flexcrm:messenger:reverb` |
| **8** | [apps/messenger/service.json](file:///home/vostrikov/projects/flexcrm/apps/messenger/service.json), [apps/feed/service.json](file:///home/vostrikov/projects/flexcrm/apps/feed/service.json), [apps/{messenger,feed}/config/runtime.php](file:///home/vostrikov/projects/flexcrm/apps/feed/config/runtime.php#L6) | Общие `role_prefix: "comms_social"`, `comms_social_*`, `schemas: ["comms","social","audit","integration"]`, `/run/secrets/comms`, `queue_namespace: "comms"`, Wire issuer `'comms'` | Разделить полностью по §4.1: `messenger` (`role_prefix: "messenger"`, `schemas: ["messenger","notifications"]`, `/run/secrets/messenger`, `queue_namespace: "messenger"`) vs `feed` (`role_prefix: "feed"`, `schemas: ["feed","audit","integration"]`, `/run/secrets/feed`, `queue_namespace: "feed"`). Убрать `webhooks` из `apps/messenger/service.json` и перенести в `apps/feed/service.json`; убрать `chatom*` из `apps/feed/service.json` |
| **9** | [contracts/comms/](file:///home/vostrikov/projects/flexcrm/contracts/comms) (`openapi.yaml`, `asyncapi.yaml`, `wire.json`, `mcp-tools.json`) | Неразделённые контракты старой клетки `comms` | Разделить на `contracts/messenger/{openapi.yaml,asyncapi.yaml,wire.json,mcp-tools.json}` и `contracts/feed/{openapi.yaml,asyncapi.yaml,wire.json,mcp-tools.json}` (детальный сплит в §4.5); удалить `contracts/comms/` |
| **10** | [contracts/_shared/wire-envelope.schema.json](file:///home/vostrikov/projects/flexcrm/contracts/_shared/wire-envelope.schema.json#L20-L29), [contracts/_shared/outbox-event.schema.json](file:///home/vostrikov/projects/flexcrm/contracts/_shared/outbox-event.schema.json#L51-L60) | `CellName` и `producer_cell` допускают только `["central","crm","files","comms","ai"]` (также пример на L455 использует `"producer_cell": "comms"`) | Заменить enum на `["central","crm","files","messenger","feed","ai"]` (генерировать и проверять из `architecture/manifests/cells.json`, §5); обновить пример `soc.poll.voted` на `"producer_cell": "feed"` |
| **11** | [packages/wire/src/Signing/WireHeaderConfig.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Signing/WireHeaderConfig.php#L15), [packages/outbox/database/migrations/integration_schema_installer.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/database/migrations/integration_schema_installer.php#L35-L46), [ClusterRoleCatalog.php](file:///home/vostrikov/projects/flexcrm/modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php#L16-L81), [NotificationEvents.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Outbox/NotificationEvents.php#L43-L62), [PgNotificationEvents.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Repositories/PgNotificationEvents.php#L44-L86) | Шасси хардкодит `'comms'` и `comms_social_* => 'comms'` (SQLSTATE `42501` в `publish_event_v1()`); `ClusterRoleCatalog` отвергает `messenger`/`feed`; `NotificationEvents` ждёт `producerCell === 'comms'`; `PgNotificationEvents` делает прямой `SELECT` в `social.*` | Сделать `$cells` в `WireHeaderConfig` и `$roleToCellMap` в `IntegrationSchemaInstaller` **обязательными параметрами** (0 хардкода FlexCRM в `packages/*`, S17); обновить `ClusterRoleCatalog` на 33 роли (`messenger_*`, `feed_*`); в `NotificationEvents` принимать `webhook.subscription.paused`, `soc.post.published`, `soc.post.ack_reminder_due` с `producerCell === 'feed'`; вынести чтение `feed_announcement_targets` в `Feed` (передавать `recipient_ids[]` чанками <=50 в событии `feed.announcement.dispatch_batch` или через Wire `messenger.notifications.dispatch_batch`) |
| **12** | [architecture/generated/ast-facts/](file:///home/vostrikov/projects/flexcrm/architecture/generated/ast-facts) | Отсутствуют `messenger.json` и `feed.json` (есть только `ai`, `central`, `crm`, `files`) — нарушение S14 | Прогнать все 9 PHPStan 2.3 AST-коллекторов для `apps/messenger` и `apps/feed`, сгенерировать и закоммитить `architecture/generated/ast-facts/{messenger,feed}.json`, привязать проверку свежести к списку `cells.json` |
| **13** | [architecture/manifests/capabilities.json](file:///home/vostrikov/projects/flexcrm/architecture/manifests/capabilities.json#L178-L259) | Обе клетки претендуют на `/internal/v1/comms` и `comms.comms.*`; `webhooks.comms_social.outbound` привязан к `messenger` и `comms.webhook_*` | Разделить Wire-префиксы: `wire.messenger.discussions_and_notifications` → `/internal/v1/messenger` + `/internal/v1/notifications` (`messenger.*`, включая `messenger.erasure.{purge_subject,get_status}`); `wire.feed.audit_and_erasure` → `/internal/v1/audit` + `/internal/v1/erasure` (`feed.audit.append_record`, `feed.erasure.erase_subject_data`); перенести `webhooks.feed.outbound` на `owner_cell: "feed"`, таблицы `audit.webhook_*` |
| **14** | [docker/app.Dockerfile](file:///home/vostrikov/projects/flexcrm/docker/app.Dockerfile#L80-L81), [compose.prod.yaml](file:///home/vostrikov/projects/flexcrm/compose.prod.yaml#L240-L370) и [L615-L625](file:///home/vostrikov/projects/flexcrm/compose.prod.yaml#L615-L625), [tools/tests/Gate/CellAssertions.php](file:///home/vostrikov/projects/flexcrm/tools/tests/Gate/CellAssertions.php#L51-L55) и [L74-L77](file:///home/vostrikov/projects/flexcrm/tools/tests/Gate/CellAssertions.php#L74-L77) | `Dockerfile` кладёт `audit` в `messenger` и **все 4 модуля** в `feed`; `compose.prod.yaml` задаёт `comms_social_*`, `/run/secrets/comms`, `comms:*` очереди; `CellAssertions` содержит исключение, разрешающее `feed` автолоадить `modules/messenger/` | В `Dockerfile`: `messenger) ! -name messenger ! -name notifications`; `feed) ! -name feed ! -name audit`. В `compose.prod.yaml`: разделить роли (`messenger_{runtime,worker}`, `feed_{runtime,worker}`), секреты (`/run/secrets/messenger`, `/run/secrets/feed`), очереди (`messenger:*`, `feed:*`). В `CellAssertions.php`: удалить оба `if ($service['id'] === 'feed' ...)` исключения — 0 исключений между всеми 6 клетками |

### 3.2 Точные `git mv` и `git rm` команды для Webhooks, Erasure, Middleware и мёртвых файлов

```bash
# 1. Удаление брошенной директории apps/comms и legacy-контрактов comms (после генерации messenger/ и feed/)
rm -rf apps/comms
git rm -r contracts/comms

# 2. Перенос Outbound Webhooks (23 src-файла + bindings + 2 теста + миграция) из messenger -> audit (клетка feed)
#    PSR-4 неймспейс FlexCrm\Modules\Audit\{Application,Infrastructure,Presentation\Http}\Webhooks\ становится 100% нативным!
mkdir -p modules/audit/src/Application/Webhooks \
         modules/audit/src/Infrastructure/Webhooks \
         modules/audit/src/Presentation/Http/Webhooks \
         modules/audit/tests/Unit

git mv modules/messenger/src/Application/Webhooks/DeliveryResult.php                           modules/audit/src/Application/Webhooks/
git mv modules/messenger/src/Application/Webhooks/WebhookProblem.php                           modules/audit/src/Application/Webhooks/
git mv modules/messenger/src/Application/Webhooks/Actions                                      modules/audit/src/Application/Webhooks/
git mv modules/messenger/src/Application/Webhooks/Ports                                        modules/audit/src/Application/Webhooks/
git mv modules/messenger/src/Application/Webhooks/Services                                     modules/audit/src/Application/Webhooks/
git mv modules/messenger/src/Infrastructure/Webhooks/AesWebhookSecretCipher.php                modules/audit/src/Infrastructure/Webhooks/
git mv modules/messenger/src/Infrastructure/Webhooks/OutboundWebhookOutboxConsumer.php         modules/audit/src/Infrastructure/Webhooks/
git mv modules/messenger/src/Infrastructure/Webhooks/OutboundWebhookProjection.php             modules/audit/src/Infrastructure/Webhooks/
git mv modules/messenger/src/Infrastructure/Webhooks/OutboundWebhookWorker.php                 modules/audit/src/Infrastructure/Webhooks/
git mv modules/messenger/src/Infrastructure/Webhooks/WireProxymaWebhookDelivery.php            modules/audit/src/Infrastructure/Webhooks/
git mv modules/messenger/src/Infrastructure/Webhooks/Repositories/PgWebhookControlStore.php    modules/audit/src/Infrastructure/Webhooks/Repositories/
git mv modules/messenger/src/Infrastructure/Webhooks/Repositories/PgWebhookDeliveryStore.php   modules/audit/src/Infrastructure/Webhooks/Repositories/
git mv modules/messenger/src/Infrastructure/Webhooks/Repositories/PgWebhookFanoutStore.php     modules/audit/src/Infrastructure/Webhooks/Repositories/
git mv modules/messenger/src/Infrastructure/OutboundWebhookBindings.php                        modules/audit/src/Infrastructure/Webhooks/OutboundWebhookBindings.php
git mv modules/messenger/src/Presentation/Http/Webhooks/WebhookController.php                  modules/audit/src/Presentation/Http/Webhooks/
git mv modules/messenger/tests/Unit/OutboundWebhookDeliveryTest.php                            modules/audit/tests/Unit/
git mv modules/messenger/tests/Unit/WebhookControlTest.php                                     modules/audit/tests/Unit/
git mv apps/messenger/database/migrations/2026_06_06_000002_create_comms_outbound_webhooks_and_dlq_tables.php \
       apps/feed/database/migrations/2026_06_06_000002_create_audit_outbound_webhooks_and_dlq_tables.php

# 3. Перенос 152-ФЗ Erasure Orchestrator (21 src-файл + 2 теста) из feed -> audit (клетка feed)
#    Смена неймспейса: FlexCrm\Modules\Messenger\*\Erasure -> FlexCrm\Modules\Audit\*\Erasure
#    (PgErasureContent и PgErasureInventory разделяются: Chatom/Messenger часть уходит в modules/messenger Wire-участник, Feed часть -> FeedSubjectErasurePort)
mkdir -p modules/audit/src/Application/Erasure \
         modules/audit/src/Infrastructure/Erasure \
         modules/audit/src/Presentation/Http/Erasure \
         modules/audit/tests/Integration

git mv modules/feed/src/Application/Erasure/*               modules/audit/src/Application/Erasure/
git mv modules/feed/src/Infrastructure/Erasure/*            modules/audit/src/Infrastructure/Erasure/
git mv modules/feed/src/Presentation/Http/Erasure/*         modules/audit/src/Presentation/Http/Erasure/
git mv modules/feed/tests/Unit/SubjectErasureOrchestratorTest.php             modules/audit/tests/Unit/
git mv modules/feed/tests/Integration/CommsWebhookAndErasureRlsTest.php       modules/audit/tests/Integration/AuditWebhookAndErasureRlsTest.php

# 4. Перенос 2 misplaced Messenger middleware из Presentation/Http/Erasure -> Presentation/Http/Middleware
mkdir -p modules/messenger/src/Presentation/Http/Middleware
git mv modules/messenger/src/Presentation/Http/Erasure/RequireMessengerTariff.php \
       modules/messenger/src/Presentation/Http/Middleware/RequireMessengerTariff.php
git mv modules/messenger/src/Presentation/Http/Erasure/RequireOmnichannelWebhookEntitlement.php \
       modules/messenger/src/Presentation/Http/Middleware/RequireOmnichannelWebhookEntitlement.php

# 5. Вынос общих нейтральных компонентов из модулей в packages/{runtime,wire} (S17)
git mv modules/messenger/src/Infrastructure/Webhooks/Repositories/SignedCommsEntitlements.php \
       packages/runtime/src/Entitlements/RedisSignedEntitlementGate.php
git mv modules/audit/src/Infrastructure/Security/AuditProcessScope.php \
       packages/runtime/src/Tenancy/CellProcessScope.php
git mv modules/audit/src/Infrastructure/Security/AuditActiveSession.php \
       packages/wire/src/Server/WireActiveSession.php
git mv modules/audit/src/Infrastructure/Security/PgAuditEpochFence.php \
       packages/wire/src/Server/PgAccessEpochFence.php
git rm modules/messenger/src/Infrastructure/CommsRuntimeBindings.php

# 6. Удаление Chatom и дубля ServiceProvider из apps/feed и modules/feed
git rm apps/feed/config/chatom.php
git rm modules/feed/src/Infrastructure/ChatomFeed/ChatomFeedStore.php
git rm modules/feed/src/Infrastructure/Providers/CompanyFeedServiceProvider.php
```

### 3.3 Целевые `composer.json`, `bootstrap/providers.php` и Deptrac

| Файл | Точные изменения |
|---|---|
| [modules/messenger/composer.json](file:///home/vostrikov/projects/flexcrm/modules/messenger/composer.json) | `"name": "flexcrm/module-messenger"`; `autoload.psr-4` содержит **только** `"FlexCrm\\Modules\\Messenger\\": "src/"` |
| [modules/notifications/composer.json](file:///home/vostrikov/projects/flexcrm/modules/notifications/composer.json) | `"name": "flexcrm/module-notifications"`; `autoload.psr-4` — `"FlexCrm\\Modules\\Notifications\\": "src/"` |
| [modules/feed/composer.json](file:///home/vostrikov/projects/flexcrm/modules/feed/composer.json) | `"name": "flexcrm/module-feed"`; удалить `"axiomasoft/chatom"`; `autoload.psr-4` — **только** `"FlexCrm\\Modules\\Feed\\": "src/"` |
| [modules/audit/composer.json](file:///home/vostrikov/projects/flexcrm/modules/audit/composer.json) | `"name": "flexcrm/module-audit"`; `autoload.psr-4` — `"FlexCrm\\Modules\\Audit\\": "src/"` (автоматически покрывает перенесённые `Webhooks` и `Erasure`) |
| [apps/messenger/composer.json](file:///home/vostrikov/projects/flexcrm/apps/messenger/composer.json) | Удалить 5 строк `FlexCrm\Modules\Audit\*`; оставить `FlexCrm\Messenger\ => bootstrap/`, `FlexCrm\Modules\Messenger\`, `FlexCrm\Modules\Notifications\` (или подключить через path-repos `flexcrm/module-messenger`, `flexcrm/module-notifications`) |
| [apps/feed/composer.json](file:///home/vostrikov/projects/flexcrm/apps/feed/composer.json) | Удалить 4 пакета `axiomasoft/chatom*` из `require` и `repositories`; удалить 8 строк `Messenger\*`, `Notifications\*`, `Audit\*\Webhooks`; оставить **только** `FlexCrm\Feed\ => bootstrap/`, `FlexCrm\Modules\Feed\ => ../../modules/feed/src/`, `FlexCrm\Modules\Audit\ => ../../modules/audit/src/` |
| [apps/messenger/bootstrap/providers.php](file:///home/vostrikov/projects/flexcrm/apps/messenger/bootstrap/providers.php) | Заменить `AuditActiveSession` / `PgAuditEpochFence` на `FlexChassis\Wire\Server\{WireActiveSession,PgAccessEpochFence}`; сохранить провайдеры `Chatom*`, `Messenger*`, `Reverb*`, `Notifications*`, `MessengerFeaturesServiceProvider` (без `OutboundWebhookBindings`) |
| [apps/feed/bootstrap/providers.php](file:///home/vostrikov/projects/flexcrm/apps/feed/bootstrap/providers.php) | Удалить `ChatomServiceProvider`, `AttachmentsServiceProvider`, `PollServiceProvider`, `VoiceMessageServiceProvider`, `FeedInfrastructureServiceProvider`, `MessengerAccess`; оставить ровно 4 провайдера: `CompanyFeedServiceProvider`, `SocKitBindings`, `EventsAuditServiceProvider`, `FeedFeaturesServiceProvider` |
| [tools/deptrac/modules-messenger.yaml](file:///home/vostrikov/projects/flexcrm/tools/deptrac/modules-messenger.yaml) | Удалить 6 строк-костылей для `Audit\*\Webhooks` и `Messenger\*\Erasure` (L19–24); чистый DAG: `Notifications_Internal -> [Notifications_Contracts]`, `Messenger_Internal -> [Messenger_Contracts, Notifications_Contracts]` |
| [tools/deptrac/modules-feed.yaml](file:///home/vostrikov/projects/flexcrm/tools/deptrac/modules-feed.yaml) | Удалить отрицательный lookahead для `Webhooks` (L13) и 3 строки для `Messenger\*\Erasure` (L20–22); чистый DAG: `Feed_Internal -> [Feed_Contracts]`, `Audit_Internal -> [Audit_Contracts, Feed_Contracts]` *(для `FeedSubjectErasurePort`)* |

---

## 4. Разделение миграций, PG 19 ролей, схем, GUC, Redis, секретов, очередей, Docker и контрактов

### 4.1 Точная матрица разделения `messenger` vs `feed`

| Ось изоляции | Клетка `messenger` (`Messenger` + `Notifications` + `Reverb`) | Клетка `feed` (`Feed` + `Audit` + `Webhooks` + `152-ФЗ Erasure`) |
|---|---|---|
| **Cell ID / Wire `issuer_cell` / `audience_cell`** | `messenger` | `feed` |
| **PG 19 Role Prefix** | `messenger` | `feed` |
| **PG 19 Фиксированные роли (10 из 33)** | `messenger_owner` (NOLOGIN), `messenger_migrator` (INHERIT `messenger_owner`), `messenger_maintenance`, `messenger_runtime` (NOBYPASSRLS, `5s` stmt), `messenger_worker` (NOBYPASSRLS, `30s` stmt) | `feed_owner` (NOLOGIN), `feed_migrator` (INHERIT `feed_owner`), `feed_maintenance`, `feed_runtime` (NOBYPASSRLS, `5s` stmt), `feed_worker` (NOBYPASSRLS, `30s` stmt) |
| **PG 19 Схемы (владение 1:1)** | **`messenger`** (`chatom_msg_*`, `chatom_ent_*`, `chatom_omni_*`, `msg_channel_scopes`, `msg_channel_company_grants`, `msg_member_watermarks`, `msg_thread_subscriptions`, `msg_entity_channels`, `msg_entity_subscriptions`, `msg_realtime_publish_intents`, `msg_omnichannel_bindings`, `msg_omnichannel_delivery_log`, `msg_search_index`, `msg_retention_policies`, `msg_attachment_intents`, `msg_wire_commands`, `msg_erasure_executions`)<br>**`notifications`** (`ntf_notifications`, `ntf_preferences`, `ntf_realtime_delivery_intents`, `ntf_group_members_ref`, `notifications.dispatch_notification_v1`, `notifications.can_subscribe_realtime_scope_v1`) | **`feed`** (`sck_*` [10 таблиц SocKit, `rls_mode='enforced'`, `rls_role='feed_runtime'`], `feed_post_meta`, `feed_backend_bindings`, `feed_stream_entries`, `feed_post_mentions`, `feed_announcements_ack`, `feed_announcement_targets`, `feed_post_discussions`, `feed_polls`, `feed_poll_options`, `feed_poll_participation`, `feed_poll_ballots`, `feed_poll_ephemeral_keys`, `feed_poll_public_votes`, `activity_stream_entries`)<br>**`audit`** (`sys_audit_log` [WORM partitioned], `sys_audit_append_receipts`, `sys_audit_encryption_intents`, `sys_audit_outbox_pending`, `sys_audit_transport_state`, `audit_merkle_roots`, `sys_audit_seal_intent`, `audit_merkle_members`, `sys_audit_archive_intents`, `sys_audit_archive_manifest`, `sys_audit_wire_commands`, `sys_erasure_certificates`, `sys_erasure_jobs`, `sys_erasure_receipts`, `webhook_subscriptions`, `webhook_deliveries`, `webhook_dlq`)<br>**`integration`** (owner `feed_owner`, maintenance `feed_maintenance`, доступ всем клеткам строго через `SECURITY DEFINER` API) |
| **PG `search_path`** | `messenger,notifications,integration,ext,pg_temp` | `feed,audit,integration,ext,pg_temp` |
| **PG Cross-Cell `USAGE` (только для SECURITY DEFINER)** | `['public', 'ext', 'org', 'access', 'integration']` — **0 прав на `feed` и `audit`!** | `['public', 'ext', 'org', 'access', 'integration']` — **0 прав на `messenger` и `notifications`!** |
| **PG Session GUC** | Единые tenant GUC: `flexcrm.account_id`, `flexcrm.company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_id`, `flexcrm.active_role_id`.<br>Локальные erasure-участника (SET LOCAL в `messenger_worker`): `messenger.erasure_job`, `messenger.erasure_lease` | Единые tenant GUC: `flexcrm.account_id`, `flexcrm.company_id`, `flexcrm.company_mode`, `flexcrm.visible_company_ids`, `flexcrm.actor_id`, `flexcrm.active_role_id`.<br>Локальные erasure-оркестратора (SET LOCAL в `feed_worker`): `audit.erasure_job`, `audit.erasure_lease` *(заменяют `comms.erasure_*`)* |
| **Default `DB_DATABASE` (dev/local fallback)** | `messenger` (в prod: динамически `acc_<32hex>`) | `feed` (в prod: динамически `acc_<32hex>`) |
| **Redis Префиксы и DB** | `options.prefix = 'messenger_'`<br>• `cache`: DB `0`, prefix `messenger_cache_`<br>• `default`/locks: DB `0`, prefix `messenger_`<br>• `central` (read-only entitlements): DB `1`, prefix `central_`<br>• `session`: DB `2`, prefix `sess:`<br>• `reverb_state`: DB `4`, prefix `messenger_reverb_`<br>• Reverb pub/sub channel: `flexcrm:messenger:reverb` | `options.prefix = 'feed_'`<br>• `cache`: DB `0`, prefix `feed_cache_`<br>• `default`/locks: DB `0`, prefix `feed_`<br>• `central` (read-only entitlements): DB `1`, prefix `central_`<br>• `session`: DB `2`, prefix `sess:`<br>• `reverb_state`: **УДАЛЕНО** (клетка `feed` не подключается к Reverb DB `4`) |
| **Секреты (`FLEXCRM_SECRETS_DIR` и env-ключи)** | `/run/secrets/messenger/`<br>• `wire/` (`MESSENGER_WIRE_KEY_DIR`)<br>• `entitlements/keys.json` (`MESSENGER_ENTITLEMENT_KEY_DIR`)<br>• `cas/` (`MESSENGER_CAS_KEY_DIR`)<br>• `omnichannel/` (`MESSENGER_OMNICHANNEL_WEBHOOK_KEY_DIR`)<br>• `reverb_app_secret` *(или mount `/run/secrets/reverb/reverb_app_secret` для Reverb-контейнера и `messenger-worker`)* | `/run/secrets/feed/`<br>• `wire/` (`FEED_WIRE_KEY_DIR`)<br>• `entitlements/keys.json` (`FEED_ENTITLEMENT_KEY_DIR`)<br>• `audit/` (`FEED_AUDIT_SIGNING_KEY_DIR` — Ed25519 Merkle + S3 archive)<br>• `erasure/` (`FEED_ERASURE_KEY_DIR` — `erasure-subject-salt.json`, `erasure-signing.json`)<br>• `webhooks/` (`FEED_WEBHOOK_KEY_DIR` — AES-256-GCM encryption keys)<br>• `polls/` (`FEED_POLL_KEY_DIR` — ephemeral ballot keys) |
| **Очереди (`queue_namespace` и имена)** | `queue_namespace: "messenger"`<br>`messenger:messages`, `messenger:omnichannel`, `messenger:realtime-intents`, `messenger:notifications-dispatch`, `messenger:erasure-purge` | `queue_namespace: "feed"`<br>`feed:social-fanout`, `feed:audit-merkle-seal`, `feed:erasure-152fz`, `feed:webhooks-outbound`, `feed:tenant-outbox-relay` |
| **Outbox Consumer Names** | `'notifications'`, `'messenger'` *(очистка legacy `'comms'` после drain-фазы)* | `'feed'`, `'events_audit'`, `'audit.webhook_outbound'`, `'audit.erasure_receipts'` |
| **Scheduler / Console команды** | `notifications:consume`, `messenger:intents:reconcile`, `messenger:retention:prune` | `audit:partitions:ensure`, `audit:merkle:seal`, `audit:webhooks:consume`, `audit:webhooks:schedule`, `audit:erasure:advance`, `integration:partitions:ensure`, `integration:partitions:detach-expired`, `feed:events:consume`, `feed:polls:close`, `outbox:reconcile` |
| **Docker-модули (`app.Dockerfile`)** | `modules/messenger`, `modules/notifications` (2 модуля) | `modules/feed`, `modules/audit` (2 модуля) |

### 4.2 Обновление PG 19 каталога ролей и DB-верификаторов (28 → 33 фиксированные роли)

1. **[architecture/schemas/data-ownership.schema.json](file:///home/vostrikov/projects/flexcrm/architecture/schemas/data-ownership.schema.json#L24-L31):** снять хардкод `"total_fixed_roles": {"const": 28}` и `"minItems": 5, "maxItems": 5` на `cell_prefixes` → заменить на `"minimum": 1` с программной проверкой в CI: `total_fixed_roles === count(cell_prefixes) * 5 + count(narrow_utility_roles)` (`6 * 5 + 3 = 33`) и `cell_prefixes === cells.json[].db_role_prefix`.
2. **[architecture/manifests/data-ownership.json](file:///home/vostrikov/projects/flexcrm/architecture/manifests/data-ownership.json#L15-L17):**
   - `total_fixed_roles`: `33`
   - `cell_prefixes`: `["cp", "crm_core", "office_files", "messenger", "feed", "ai_gateway"]`
   - `dedicated_schema_count`: `18` (было 17; добавилась выделенная схема `notifications` + переименованы `comms → messenger` и `social → feed`).
   - `TENANT_SCHEMA_OWNERS`: `messenger => messenger_owner`, `notifications => messenger_owner`, `feed => feed_owner`, `audit => feed_owner`, `integration => feed_owner`.
3. **[ClusterRoleCatalog.php](file:///home/vostrikov/projects/flexcrm/modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php#L16-L81):**
   - `CELL_PREFIXES` = `['cp', 'crm_core', 'office_files', 'messenger', 'feed', 'ai_gateway']`.
   - `TENANT_ROLE_PREFIXES` = `['crm' => 'crm_core', 'files' => 'office_files', 'messenger' => 'messenger', 'feed' => 'feed', 'ai' => 'ai_gateway']`.
   - `PARTITIONED_TENANT_SCHEMAS` = `['crm', 'feed', 'audit', 'integration']`.
   - `DEFINER_POLICIES`: обновить `social.can_read_feed_audience_v1` / `social.search_feed_ids_v1` → `feed.*` с разрешёнными вызывающими `['feed_runtime', 'feed_worker']`; добавить `notifications.can_subscribe_realtime_scope_v1(text,uuid)` → `['org_tree_reader', ['messenger_runtime']]`.
4. **[GrantsApplier.php](file:///home/vostrikov/projects/flexcrm/tools/db-verify/src/GrantsApplier.php#L28-L91) и [CatalogVerifier.php](file:///home/vostrikov/projects/flexcrm/tools/db-verify/src/CatalogVerifier.php#L292-L294):**
   - `CROSS_CELL_SCHEMA_USAGE`: заменить `'comms_social'` на два независимых ключа `'messenger'` и `'feed'`.
   - `RESTRICTED_TABLE_GRANTS` и `CatalogVerifier.php`:
     - `('messenger_runtime', 'messenger.msg_realtime_publish_intents', false)`
     - `('messenger_runtime', 'messenger.msg_omnichannel_delivery_log', false)`
     - `('messenger_runtime', 'notifications.ntf_realtime_delivery_intents', false)`
   - `MATRIX_CELL_SCHEMAS` заменить на карту **всех** схем каждой клетки (`MATRIX_CELL_OWNED_SCHEMAS`):
     - `crm_core => ['org','access','crm','tasks','office_ops','commerce','vert_construction']`
     - `office_files => ['files']`
     - `messenger => ['messenger','notifications']`
     - `feed => ['feed','audit']`
     - `ai_gateway => ['ai','ai_agt','ai_knk','ai_pxm']`
5. **[RoleMatrixVerifier.php](file:///home/vostrikov/projects/flexcrm/tools/db-verify/src/RoleMatrixVerifier.php#L123-L327):** устранить дефект `LIMIT 1` только по 4 схемам! Вместо 4×4 `LIMIT 1` проверять **полную 5×16 матрицу** (все 10 `*_runtime`/`*_worker` ролей Plane 2 × **все** таблицы **всех** чужих схем через catalog-запрос `has_table_privilege` + live PDO-пробы на 1 представительной таблице каждой чужой схемы — итого гарантия `SQLSTATE 42501` на `messenger_* → {feed,audit}.*` и `feed_* → {messenger,notifications}.*`).
6. **[architecture/manifests/rls-exceptions.json](file:///home/vostrikov/projects/flexcrm/architecture/manifests/rls-exceptions.json#L57-L90):** обновить `social.sck_*` → `feed.sck_*`, `comms.chatom_*` → `messenger.chatom_*`.

### 4.3 Расплетение миграций `2026_06_01..2026_06_06` (особенно `2026_06_06_000003`)

Сейчас [2026_06_06_000003_add_comms_worker_checkpoints.php](file:///home/vostrikov/projects/flexcrm/apps/feed/database/migrations/2026_06_06_000003_add_comms_worker_checkpoints.php#L10-L108) в `apps/feed` нарушает границы владения, выполняя `ALTER TABLE` на `comms.webhook_*` (созданных в `apps/messenger`) и вешая RLS-политики `subject_erasure_*` на таблицы всех 3 схем (`comms.*`, `social.*`, `audit.*`).

**Целевое распределение миграций (100% локальность — ноль cross-cell `ALTER TABLE` / `CREATE POLICY`):**

- **`apps/messenger/database/migrations/` (выполняет только `messenger_migrator`):**
  1. `2026_06_01_000001_create_messenger_chatom_three_spaces_tables.php` — 36 таблиц `messenger.chatom_{msg,ent,omni}_*`.
  2. `2026_06_01_000002_create_messenger_host_msg_tables_and_rls.php` — `messenger.msg_*` + RLS для `messenger_{runtime,worker,maintenance,migrator}` + `messenger.msg_wire_commands`.
  3. `2026_06_02_000001_create_messenger_entity_discussions_tables.php` — `messenger.msg_entity_*` + RLS.
  4. `2026_06_05_000001_create_notifications_and_realtime_intents_tables.php` — `messenger.msg_realtime_publish_intents` (с триггерами) + `notifications.ntf_{notifications,preferences,realtime_delivery_intents,group_members_ref}` + `notifications.dispatch_notification_v1` + `notifications.can_subscribe_realtime_scope_v1`. **Удалены** строки `GRANT SELECT` и `CREATE POLICY` на `social.feed_*` ([NotificationSchema.php:14-21](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Repositories/NotificationSchema.php#L14-L21)).
  5. `2026_06_06_000001_create_messenger_erasure_executions_and_policies.php` *(вырезано из `2026_06_06_000003`)* — создаёт `messenger.msg_erasure_executions` (идемпотентная таблица Wire-участника erasure) и политики `subject_erasure_*` **только** для `messenger.*` (`msg_entity_channels`, `msg_entity_subscriptions`, `msg_realtime_publish_intents`, `msg_attachment_intents`) и `notifications.ntf_*`, привязанные к `messenger.erasure_job` / `messenger.erasure_lease` и роли `messenger_worker`.
- **`apps/feed/database/migrations/` (выполняет только `feed_migrator`):**
  1. `2026_06_03_000001_create_feed_sockit_panel_tables.php` — 10 таблиц `feed.sck_*` с `rls_mode='enforced'` и ролями `feed_{runtime,worker,maintenance,migrator}`.
  2. `2026_06_03_000002_create_feed_host_posts_polls_activity_and_rls.php` — `feed.feed_*` (`feed_backend_bindings.driver CHECK (driver = 'sockit')`, `feed_post_discussions.discussion_channel_id`), `feed.activity_stream_entries`, функции `feed.*` + RLS.
  3. `2026_06_04_000001_create_audit_worm_partitioned_log_and_merkle_tables.php` — `audit.sys_audit_*`, `audit.audit_merkle_*`, `audit.sys_erasure_certificates`, триггеры и владение партиций под `feed_maintenance` (заменяет `comms_social_maintenance` в [AuditSchema.php:18-229](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Repositories/AuditSchema.php#L18-L229)).
  4. `2026_06_06_000001_create_audit_erasure_jobs_and_receipts_tables.php` — `audit.sys_erasure_jobs`, `audit.sys_erasure_receipts` + колонки `requested_by`, `next_attempt_at` + индекс `sys_erasure_pending` + RLS для `feed_{runtime,worker}` (включая политики `subject_erasure_*` **только** на `feed.sck_posts`, `feed.sck_post_revisions`, `feed.feed_*`, привязанные к `audit.erasure_job` / `audit.erasure_lease`!).
  5. `2026_06_06_000002_create_audit_outbound_webhooks_and_dlq_tables.php` *(перенесена из `apps/messenger` и объединена с частью `2026_06_06_000003`)* — `audit.webhook_subscriptions` (включая `operator_id`), `audit.webhook_deliveries` (включая `operation_id`, `attempt_headers`, `dispatch_after` и индекс `webhook_expired`), `audit.webhook_dlq` + RLS для `feed_{runtime,worker}`.
  6. *(Устаревшая `2026_06_06_000003_add_comms_worker_checkpoints.php` полностью расформирована и удалена для новых шаблонов `template_flexcrm_v(N+1)`).*

### 4.4 Пошаговая спецификация Zero-Downtime cutover для существующих БД `acc_<hex>` и `compose.prod.yaml`

Для новых аккаунтов (из `template_flexcrm_v(N+1)`) применяются чистые миграции §4.3. Для **существующих** продакшен-БД `acc_<hex>` и живого кластера `compose.prod.yaml` используется 4-фазный Expand-and-Contract план без даунтайма:

1. **Фаза 1 (Expand — кластерные роли и схемы, 0 простоя):**
   - Выполнить кластерный provisioning новых 10 ролей (`messenger_*`, `feed_*`) **рядом** со старыми `comms_social_*`.
   - Обновить `integration.publish_event_v1()` так, чтобы `CASE session_user` временно принимал **и** `comms_social_{runtime,worker} => 'comms'`, **и** `messenger_* => 'messenger'`, `feed_* => 'feed'`.
   - Обновить `WireHeaderConfig` и `contracts/_shared/*` для приёма dual-issuer (`'comms'` + `'messenger'`/`'feed'`) на время rolling deploy.
   - Смонтировать новые директории секретов `/run/secrets/messenger` и `/run/secrets/feed` (с dual-kid Wire-ключами) и поднять новые очереди `messenger:*` и `feed:*`.
2. **Фаза 2 (Migrate Data & Schemas — короткое maintenance-окно per-account через `cp_fleet_migrations` / canary):**
   - В одной транзакции на БД `acc_<hex>` (`SET LOCAL lock_timeout = '2s'`):
     - `CREATE SCHEMA notifications AUTHORIZATION messenger_owner;`
     - `ALTER TABLE audit.ntf_{notifications,preferences,realtime_delivery_intents} SET SCHEMA notifications;` + пересоздать функции в `notifications.*`;
     - `ALTER TABLE comms.msg_erasure_{jobs,receipts} SET SCHEMA audit;` + `ALTER TABLE audit.msg_erasure_jobs RENAME TO sys_erasure_jobs;` + `RENAME TO sys_erasure_receipts;`;
     - `ALTER TABLE comms.webhook_{subscriptions,deliveries,dlq} SET SCHEMA audit;`;
     - `ALTER SCHEMA comms RENAME TO messenger;` + `ALTER SCHEMA social RENAME TO feed;`;
     - Передать владение объектами: `messenger`/`notifications` → `messenger_owner`, `feed`/`audit`/`integration` → `feed_owner` (`audit.sys_audit_log` и партиции → `feed_maintenance`); пересоздать RLS-политики под `messenger_*` и `feed_*`;
     - Прогнать `GrantsApplier::apply($pdo, 'account')` и `RoleMatrixVerifier::verify($pdo, 'account')`.
3. **Фаза 3 (Rolling Cutover контейнеров в `compose.prod.yaml`):**
   - Переключить `messenger-http`, `messenger-worker`, `reverb` на `DB_USERNAME=messenger_{runtime,worker}`, `FLEXCRM_SECRETS_DIR=/run/secrets/messenger`, `--queue=messenger:messages,messenger:omnichannel,messenger:realtime-intents,messenger:notifications-dispatch,messenger:erasure-purge`, Redis prefix `messenger_`.
   - Переключить `feed-http`, `feed-worker` на `DB_USERNAME=feed_{runtime,worker}`, `FLEXCRM_SECRETS_DIR=/run/secrets/feed`, `--queue=feed:social-fanout,feed:audit-merkle-seal,feed:erasure-152fz,feed:webhooks-outbound,feed:tenant-outbox-relay`, Redis prefix `feed_`.
   - Запустить одноразовый drain-воркер на legacy-очереди `comms:*` и `integration.deliveries WHERE consumer_name = 'comms'` до нуля необработанных строк.
4. **Фаза 4 (Contract — удаление legacy):**
   - Убрать `comms_social_*` из `integration.publish_event_v1()`, `WireHeaderConfig`, `contracts/_shared/*`.
   - Отозвать `CONNECT` и выполнить `DROP ROLE comms_social_{runtime,worker,maintenance,migrator,owner}` после `REASSIGN OWNED` / проверки `pg_shdepend = 0`.
   - Удалить `/run/secrets/comms` и остатки Redis-ключей `comms_*` по TTL.

### 4.5 Полное разделение контрактов `contracts/comms/*` → `contracts/messenger/*` vs `contracts/feed/*`

| Артефакт | `contracts/messenger/` | `contracts/feed/` |
|---|---|---|
| **`openapi.yaml`** (46 маршрутов из [contracts/comms/openapi.yaml](file:///home/vostrikov/projects/flexcrm/contracts/comms/openapi.yaml)) | **25 маршрутов:**<br>• Messenger (10): `/api/v1/comms/channels`, `/direct`, `/channels/{channel}/{messages,polls,watermark,attachments}`, `/messages/{message}/reactions`, `/attachments/{attachment}`, `/sync/bootstrap`<br>• Entity Discussions (4): `/api/v1/discussions/{search,badges}`, `/{entityType}/{entityId}/{messages,subscribe}`<br>• Omnichannel (3): `/api/v1/comms/omnichannel/{bindingId}/{reply,whisper}`, `/webhooks/omni/{provider}/{binding_key}`<br>• Notifications (4): `/api/v1/notifications`, `/{id}/read`, `/read-all`, `/preferences`<br>• Realtime Auth (4): `/api/v1/realtime/{auth,user-auth}`, `/broadcasting/{auth,user-auth}` | **21 маршрут:**<br>• Feed (5): `/api/v1/feed/posts`, `/posts/{post}/{ack,ack-report,reminders/reconcile}`, `/activity-stream`<br>• Groups (1): `/api/v1/groups`<br>• Polls (3): `/api/v1/polls`, `/{poll}/{vote,results}`<br>• Audit (3): `/api/v1/audit/events`, `/events/{id}/proof`, `/exports`<br>• 152-ФЗ Erasure (3): `/api/v1/erasure/requests`, `/requests/{id}`, `/receipts/{id}`<br>• Outbound Webhooks (7→6 paths): `/api/v1/webhooks/subscriptions`, `/subscriptions/{id}`, `/{id}/rotate-secret`, `/{id}/test`, `/deliveries`, `/deliveries/{id}`, `/deliveries/{id}/replay` |
| **`wire.json`** (из [contracts/comms/wire.json](file:///home/vostrikov/projects/flexcrm/contracts/comms/wire.json)) | `wire_identity: "messenger"`<br>• **Inbound (6):** `messenger.channels.ensure_entity` (`POST /internal/v1/messenger/ensure-entity-channel`), `messenger.channels.revoke_access` (`POST /internal/v1/messenger/revoke-entity-channel-access`), `messenger.entities.exists_batch` (`POST /internal/v1/messenger/entities/exists-batch`), `messenger.notifications.dispatch_batch` (`POST /internal/v1/notifications/dispatch-batch`), **+ NEW** `messenger.erasure.purge_subject` (`POST /internal/v1/messenger/erasure/purge-subject`), **+ NEW** `messenger.erasure.get_status` (`GET /internal/v1/messenger/erasure/{erasure_job_id}`)<br>• **Outbound (7):** `cp.entitlements.get_signed_snapshot`, `crm.access.evaluate`, `crm.access.check_batch`, `crm.crm.resolve_inbound_conversation`, `files.uploads.create_session`, `files.blobs.bind_pointer`, `files.acl.evaluate_batch` | `wire_identity: "feed"`<br>• **Inbound (2):** `feed.audit.append_record` (`POST /internal/v1/audit/append-record`), `feed.erasure.erase_subject_data` (`POST /internal/v1/erasure/erase-subject-data`)<br>• **Outbound (11):** `cp.entitlements.get_signed_snapshot`, `crm.access.evaluate`, `crm.access.check_batch`, `files.acl.evaluate_batch`, `files.nodes.request_erasure`, `files.nodes.get_erasure_status`, `ai.knowkit.purge_subject`, `ai.proxyma.deliver_webhook`, **+ NEW** `messenger.erasure.purge_subject`, **+ NEW** `messenger.erasure.get_status`, **+ NEW** `messenger.notifications.dispatch_batch` *(для батчевого фанаута объявлений без SQL в `feed.*`)* |
| **`asyncapi.yaml`** (34 канала из [contracts/comms/asyncapi.yaml](file:///home/vostrikov/projects/flexcrm/contracts/comms/asyncapi.yaml)) | **10 каналов (`producer_cell: "messenger"`):**<br>• `comms.message.posted`, `comms.message.deleted`, `comms.entity_discussion.created`, `comms.entity_discussion.erased` *(переходит от `feed` к `messenger`, т.к. дискуссии чистит `messenger`!)*, `comms.omnichannel.message_received`, `comms.message.pinned_to_timeline`<br>• `ntf.notification.created`, `ntf.notification.read`, `ntf.notification.cleared`, `ntf.digest.dispatched` | **24 канала (`producer_cell: "feed"`):**<br>• Feed/Soc (11): `soc.post.{published,acknowledged,mentioned,ack_reminder_due,archived,erased}`, `soc.poll.voted`, `soc.group.{created,join_requested,member_joined,member_left}`<br>• Audit (4): `audit.{event.recorded,merkle_root.sealed,export.completed,erasure.completed}`<br>• Webhooks (9): `webhook.subscription.{created,updated,secret_rotated,paused,deleted}`, `webhook.delivery.{succeeded,failed,dead_lettered,replayed}` |
| **`mcp-tools.json`** (30 инструментов из [contracts/comms/mcp-tools.json](file:///home/vostrikov/projects/flexcrm/contracts/comms/mcp-tools.json)) | **14 инструментов (`owner_cell: "messenger"`):**<br>• `comms` (11): `list_channels`, `read_messages`, `search_messages`, `get_entity_discussion`, `post_message`, `open_direct`, `post_entity_comment`, `post_omnichannel_whisper`, `send_omnichannel_reply`, `create_poll`, `write_agent_reply_slot`<br>• `ntf` (3): `list_notifications`, `mark_read`, `update_preferences` | **16 инструментов (`owner_cell: "feed"`):**<br>• `soc` (13): `list_feed`, `get_post`, `search_feed`, `list_groups`, `get_ack_report`, `get_poll_results`, `create_post`, `publish_company_announcement`, `acknowledge_announcement`, `create_poll`, `vote_poll`, `create_group`, `manage_group_member`<br>• `audit` (3): `query_events`, `verify_merkle_proof`, `export_compliance_bundle` |

---

## 5. Единый `architecture/manifests/cells.json` и устранение хардкода клеток в шасси и схемах

### 5.1 Критический аудит S17 и выбор механизма Contract Governance

**Что сейчас ошибочно:** при сплите `comms → messenger + feed` пришлось вручную править 14+ мест, потому что имена клеток и их PG-роли захардкожены в `packages/wire`, `packages/outbox`, `contracts/_shared/*`, `architecture/schemas/*`, `ClusterRoleCatalog`, `GrantsApplier`, `docker/app.Dockerfile` и `CellAssertions`.

| Вариант Governance | Детерминизм и S17 | Надёжность CI | Сложность поддержки |
|---|---|---|---|
| **Вариант A (Рекомендованный): `architecture/manifests/cells.json` как единый SoT + генератор `tools/bin/sync-cells` (`--check` в CI) + DI-передача конфигов в `packages/*`** | **100%:** `packages/*` содержит **ноль** списков клеток/ролей FlexCRM; JSON Schema enum'ы и `app.Dockerfile` фрагменты проверяются diff-free в CI | **Максимальная:** любое добавление/удаление клетки без синхронизации всех производных артефактов ломает Step 1 gate | Низкая (~1 PHP CLI-скрипт ~250 LOC) |
| **Вариант B: Читать `cells.json` из `packages/*` в runtime** | **Нарушает S17:** нейтральное шасси `packages/*` привязывается к структуре директорий FlexCRM | Средняя (не проверяет статические JSON Schema и Dockerfile) | Низкая |
| **Вариант C: Только ручные lint-тесты без генератора** | Соблюдает S17 | Средняя — разработчик всё равно правит 12 файлов вручную | Высокая (drift повторяется) |

**Выбор:** **Вариант A** — единый реестр `architecture/manifests/cells.json` + схема `architecture/schemas/cells.schema.json` + генератор/верификатор `tools/bin/sync-cells --check`.

### 5.2 JSON Schema `architecture/schemas/cells.schema.json`

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://architecture.flexcrm.internal/schemas/cells.schema.json",
  "title": "FlexCrmCellsManifest",
  "type": "object",
  "additionalProperties": false,
  "required": ["schema_version", "control_plane_cell", "utility_roles", "role_suffixes", "cells"],
  "properties": {
    "$schema": { "type": "string" },
    "schema_version": { "type": "integer", "const": 1 },
    "control_plane_cell": { "type": "string", "pattern": "^[a-z][a-z0-9-]{1,31}$" },
    "utility_roles": {
      "type": "array",
      "minItems": 1,
      "uniqueItems": true,
      "items": { "type": "string", "pattern": "^[a-z_][a-z0-9_]{1,62}$" }
    },
    "role_suffixes": {
      "type": "array",
      "const": ["_owner", "_migrator", "_maintenance", "_runtime", "_worker"]
    },
    "cells": {
      "type": "array",
      "minItems": 1,
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": [
          "id",
          "plane",
          "app_path",
          "contracts_path",
          "ast_facts_path",
          "deptrac_config",
          "module_dirs",
          "db_role_prefix",
          "owned_schemas",
          "cross_cell_schema_usage",
          "search_path",
          "redis_prefix",
          "secrets_dir",
          "queue_namespace",
          "wire_prefixes",
          "processes"
        ],
        "properties": {
          "id": { "type": "string", "pattern": "^[a-z][a-z0-9-]{1,31}$" },
          "plane": { "type": "string", "enum": ["control", "tenant"] },
          "app_path": { "type": "string", "pattern": "^apps/[a-z][a-z0-9-]{1,31}$" },
          "contracts_path": { "type": "string", "pattern": "^contracts/[a-z][a-z0-9-]{1,31}$" },
          "ast_facts_path": { "type": "string", "pattern": "^architecture/generated/ast-facts/[a-z][a-z0-9-]{1,31}\\.json$" },
          "deptrac_config": { "type": "string", "pattern": "^tools/deptrac/modules-[a-z][a-z0-9-]{1,31}\\.yaml$" },
          "module_dirs": {
            "type": "array",
            "minItems": 1,
            "uniqueItems": true,
            "items": { "type": "string", "pattern": "^modules/[a-z][a-z0-9_/-]{1,63}$" }
          },
          "db_role_prefix": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,40}$" },
          "owned_schemas": {
            "type": "array",
            "minItems": 1,
            "uniqueItems": true,
            "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,62}$" }
          },
          "cross_cell_schema_usage": {
            "type": "array",
            "uniqueItems": true,
            "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,62}$" }
          },
          "search_path": {
            "type": "array",
            "minItems": 2,
            "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,62}$" }
          },
          "redis_prefix": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,31}_$" },
          "secrets_dir": { "type": "string", "pattern": "^/run/secrets/[a-z][a-z0-9-]{1,31}$" },
          "queue_namespace": { "type": "string", "pattern": "^[a-z][a-z0-9-]{1,31}$" },
          "wire_prefixes": {
            "type": "array",
            "minItems": 1,
            "uniqueItems": true,
            "items": { "type": "string", "pattern": "^/internal/v1/[a-z0-9-]+$" }
          },
          "processes": {
            "type": "array",
            "minItems": 2,
            "uniqueItems": true,
            "items": { "type": "string", "enum": ["http", "worker", "scheduler", "realtime", "console", "sidecar"] }
          }
        }
      }
    }
  }
}
```

### 5.3 Устранение хардкода клеток в шасси `packages/*` и схемах (S17)

1. **`packages/wire/src/Signing/WireHeaderConfig.php`:** убрать дефолт `= ['central', 'crm', 'files', 'comms', 'ai']` и `= 'central'` → сделать `array $cells` и `string $controlPlaneCell` обязательными аргументами конструктора (подставляются из `config('runtime.cells')` в `packages/runtime`, который читает сгенерированный кеш-артефакт из `cells.json`).
2. **`packages/outbox/database/migrations/integration_schema_installer.php`:** удалить константу `DEFAULT_ROLE_TO_CELL_MAP` с 10 ролями FlexCRM; сделать `array $roleToCellMap` обязательным параметром `install()`/`installSql()` (отказ с `InvalidArgumentException` при пустой карте).
3. **Автоматическая синхронизация (`tools/bin/sync-cells --check`):** проверяет точное равенство с `cells.json` для:
   - `contracts/_shared/{wire-envelope,outbox-event,mcp-tool-descriptor,rfc9457-problem}.schema.json` (`$defs.CellName.enum` / `producer_cell.enum`);
   - `architecture/schemas/{service,modules,data-ownership}.schema.json` (`id.enum`, `cell.enum`, `role_prefix.enum`, `total_fixed_roles`);
   - `architecture/manifests/{data-ownership,modules,capabilities}.json` (попарная дизъюнктность `owned_schemas`, `wire_prefixes`, `redis_prefix`, `secrets_dir`, `queue_namespace`);
   - `docker/app.Dockerfile` (case-ветка упаковки `modules/` для каждой клетки совпадает с `cells[].module_dirs`);
   - `apps/*` на диске (множество директорий `apps/*` строго равно `cells[].id` — исключает `apps/comms`);
   - `architecture/generated/ast-facts/<cell>.json` (существование и свежесть для каждой клетки из `cells.json`).

---

## 6. Матрица граничных случаев, рисков миграции и CI-гейтов

### 6.1 Матрица граничных случаев и митигаций

| Граничный случай / Риск | Последствие без митигации | Инженерная митигация |
|---|---|---|
| **1. In-flight записи в `integration.deliveries` с `consumer_name = 'comms'` и `producer_cell = 'comms'`** | После переключения `FeedWorker` на `'feed'` и `NotificationEvents` на `producerCell === 'feed'` старые необработанные доставки зависнут или упадут в DLQ | В Фазе 3 cutover перед отключением legacy-воркера прогнать drain до `COUNT(*) = 0` для `consumer_name = 'comms'` в состоянии `pending/leased`; для аудита исторических записей в `integration.events` `producer_cell = 'comms'` остаётся валидным историческим значением (read-only), но запрещён для новых вставок `publish_event_v1()` после Фазы 4 |
| **2. Потеря доступа `PgNotificationEvents::forTargets()` к `feed.feed_announcement_targets`** | После разделения ролей `messenger_worker` получит `SQLSTATE 42501` при обработке `soc.post.published` | Перенести курсорное чтение `feed_announcement_targets` в `Feed` (`FeedAnnouncementFanoutJob` в `feed-worker`): он читает пачки по `<= 50` `user_id` с `tariffs->limitFor(..., 'soc.fanout_batch_size')` и вызывает Wire `messenger.notifications.dispatch_batch` (идемпотентно по `source_event_id + recipient_id`); удалить `forTargets()` из `modules/notifications` |
| **3. Авторизация WebSocket-подписки на группы `private-acc.{hex}.group.{group_id}`** | `notifications.can_subscribe_realtime_scope_v1('group', id)` раньше читал `social.sck_group_members` напрямую через `org_tree_reader` | Вариант с 0 cross-schema чтений в `feed.*`: при `soc.group.member_joined` / `soc.group.member_left` `messenger` обновляет локальную таблицу-проекцию `notifications.ntf_group_members_ref(account_id, company_id, group_id, user_id, state)` (с LWW по `revision`), и `notifications.can_subscribe_realtime_scope_v1` читает только `org.*` и `notifications.ntf_group_members_ref` |
| **4. Разрыв активных Reverb WS-сессий и потеря счетчиков непрочитанных при смене Redis-префикса `comms_ → messenger_`** | Массовый reconnect клиентов, потеря кэша unread/ACL-эпох в момент cutover | Переключение Reverb scaling channel (`flexcrm:comms:reverb → flexcrm:messenger:reverb`) выполнять в рамках rolling restart `reverb` + `messenger-http/worker` с коротким graceful drain (`stop_grace_period: 30s`); клиенты автоматически переподключаются через `/api/v1/comms/sync/bootstrap` и `/broadcasting/user-auth`, пересобирая `messenger_reverb_` state |
| **5. Активный 152-ФЗ Erasure Job в момент переноса `comms.msg_erasure_* → audit.sys_erasure_*`** | Потеря lease или частичная очистка без финализации | Перед Фазой 2 остановить `audit:erasure:advance` / `comms:erasure:advance` и дождаться завершения активных lease (`WHERE lease_until > now()`, max 30s); статус `running`/`awaiting_cell_completion` безопасно продолжится с того же `phase` и `checkpoint` после переименования таблицы |
| **6. Транзакционная граница `SocKit\Posts::create()` (G5)** | Падение между коммитом `sck_posts` (Tx1) и записью `feed_post_meta`/`feed_stream_entries` (Tx2) оставляет «осиротевший» пост без записи в ленте | `SocKit` атомарно пишет событие создания поста в `feed.sck_outbox` внутри Tx1; `feed-worker` ретранслирует `sck_outbox` и выполняет идемпотентный `INSERT ... ON CONFLICT (post_id) DO NOTHING` в `feed_post_meta` + `feed_stream_entries` + `feed_announcement_targets` + `integration.publish_event_v1()`, гарантируя eventual consistency <= 1s даже при падении PHP-процесса сразу после Tx1 |
| **7. Старые `audit.sys_audit_log` партиции, принадлежащие `comms_social_maintenance`** | После смены роли на `feed_maintenance` `DETACH CONCURRENTLY` упадёт с `must be owner of table` | В Фазе 2 выполнить цикл `ALTER TABLE audit.<partition> OWNER TO feed_maintenance` для **всех** существующих дочерних партиций `pg_inherits` от `audit.sys_audit_log` (а также `integration.events_*`, `integration.deliveries_*` → `feed_owner`/`feed_maintenance`) |

### 6.2 Обязательные CI-гейты, делающие повторный рассинхрон невозможным

| ID гейта | Проверяемый инвариант | Место исполнения | Условие провала (Fail-Closed) |
|---|---|---|---|
| **G-CELL-01** | `cells.json` Single Source of Truth | `tools/bin/sync-cells --check` (Step 1 gate) | Любое расхождение между `cells.json` и `apps/*`, `contracts/_shared/*`, `architecture/schemas/*`, `data-ownership.json`, `docker/app.Dockerfile`, `compose.prod.yaml` |
| **G-CELL-02** | Попарная дизъюнктность ресурсов клеток | `tools/bin/sync-cells --check` | Любое пересечение между клетками в `owned_schemas`, `wire_prefixes`, `redis_prefix`, `secrets_dir`, `queue_namespace`, `module_dirs` |
| **G-CELL-03** | Нулевые исключения автолоадинга и PSR-4 | `tools/tests/Gate/CellAssertions.php` (BootTest × 6 клеток) | Загрузка любого класса/пути из чужой клетки, наличие `namespace_aliases` в `modules.json`, наличие `axiomasoft/chatom*` в `apps/feed/composer.lock` |
| **G-CELL-04** | Ацикличность DAG модулей и 0 нарушений Deptrac | Kahn topological sort по `modules.json` + Deptrac 3.0 × 6 конфигов | Любое ребро `depends_on` между модулями разных клеток, любой цикл или `skip_violations > 0` |
| **G-CELL-05** | Нейтральность шасси (S17) | PHPStan / AST-правило на `packages/*` | Упоминание имён клеток (`central`, `crm`, `files`, `messenger`, `feed`, `comms`, `ai`) или PG-ролей (`*_runtime`, `*_worker`) в исходном коде `packages/*` |
| **G-CELL-06** | Полная 5×16 PG-матрица изоляции ролей (S07/S08) | `RoleMatrixVerifier` + `CatalogVerifier` (acceptance gate) | Любой `SQLSTATE != 42501` при доступе `messenger_*` к `feed`/`audit` или `feed_*` к `messenger`/`notifications`, либо наличие `comms_social_*` ролей в кластере |
| **G-CELL-07** | Полнота и свежесть AST-фактов (S14) | `tools/bin/gate` (AST step) | Отсутствие или устаревание любого из 6 файлов `architecture/generated/ast-facts/{central,crm,files,messenger,feed,ai}.json` |
| **G-CELL-08** | Полнота контрактов и SocKit Gate G1–G6 | Contract qualification + `php apps/feed/artisan sockit:doctor --json` | Наличие `contracts/comms/`, невалидность любого файла в `contracts/{messenger,feed}/*`, либо `driver !== 'sockit'` / любой проваленный gate `G1..G6` в `SocKitGate` |
