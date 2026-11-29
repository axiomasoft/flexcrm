# 07. Deep Research Report: Company Feed, Domain Events, Audit Logging & Notifications

Настоящий аудит фиксирует готовые к переносу в спецификацию, PostgreSQL 19 DDL и код инженерные решения для модулей CompanyFeed (схема social), EventsAudit, Notifications (схема audit) и общего шасси packages/outbox (схема integration) в макро-клетке apps/comms-social платформы FlexCRM. По пяти ключевым архитектурным развилкам приняты однозначные вердикты: (1) интеграция axiomasoft/sockit (0.1.x-dev) допускается строго за единым host-контрактом CompanyFeed\Contracts\\ при прохождении бинарного Decision Gate (G1–G6) за 5 дней до старта Phase 06, иначе автоматически активируется production-ready fallback Infrastructure/ChatomFeed/ поверх Chatom 1.0, а сводная «Моя лента» строится на **гибридной материализованной проекции social.feed_stream_entries** (расчётное снижение усиления записи в 548–2 548× относительно Fan-out-on-Write при 10 000–50 000 сотрудников); (2) governance-объявления requires_ack опираются на динамический снапшот аудитории social.feed_announcement_targets с флагом applicable_to_new_hires, абсолютно анонимные опросы (Safety \#5) — на физически разделённые feed_poll_participation и feed_poll_ballots (UUIDv4, стираемый per-poll HMAC-ключ, порог k \>= 5 без admin-override<sup>1</sup>), а унифицированный /api/v1/activity-stream — на read-only event-проекцию без единой записи в crm.crm_timeline (Safety \#8); (3) доменная шина остаётся на **Transactional Outbox (packages/outbox)** с out_of_order_deferrals, Equal Jitter \[B/2, B\]<sup>4</sup>, IntentWorker (submitting -\> uncertain) и триггерным **швом миграции на 64 детерминированных шарда NATS JetStream** ({{partition(64, 2)}} по account_hex) при устойчивых \> 200–500 events/s<sup>6</sup>; (4) иммутабельный audit.sys_audit_log проектируется без DEFAULT-партиции (обязательно для неблокирующего DETACH PARTITION CONCURRENTLY<sup>8</sup>), с zero-gap SIEM-поллингом по (tx_id, seq) + pg_snapshot_xmin(pg_current_snapshot())<sup>10</sup>, асинхронным **RFC 6962 Merkle-Tree sealing**<sup>11</sup> и 3-слойной моделью GDPR / 152-ФЗ; (5) crash-safe Laravel Reverb fan-out использует гибрид channel_broadcast (\< 100 ms до браузера) + батчевую материализацию Inbox (soc.fanout_batch_size = 500) с обязательным UNIQUE(source_event_id, recipient_id).

Критическая сверка версий стека (по состоянию на ноябрь 2026 года) выявляет два обязательных уточнения до старта реализации. **PostgreSQL 19.0 GA** вышел 19 ноября 2026 года<sup>13</sup> и поставляет нативный uuidv7() (унаследован из PG 18<sup>16</sup>), INSERT ... ON CONFLICT DO SELECT ... RETURNING, COPY TO ... WITH (FORMAT json), онлайн-дефрагментацию REPACK (CONCURRENTLY) (строго на уровне листовых таблиц, не на родительской партиционированной таблице), параллельный autovacuum индексов (autovacuum_max_parallel_workers и per-table autovacuum_parallel_workers) и автоподнятие effective_wal_level без рестарта<sup>15</sup>; при этом синтаксисы SQL/PGQ, ALTER TABLE ... MERGE/SPLIT PARTITIONS, GROUP BY ALL и FOR PORTION OF были **откачены до GA** и запрещены в миграциях<sup>19</sup>, а default_toast_compression = lz4 требует явной фиксации в конфиге и проверки сборки --with-lz4<sup>19</sup>. **PHP 8.6.0 GA** вышел 19 ноября 2026 года<sup>22</sup>, однако официальная совместимость Laravel (исправления deprecated SORT_LOCALE_STRING/strcoll(), а также PG-метод lockForNoKeyUpdate() и Long-Running Transaction Alerts) вошла только в **laravel/framework 13.44.0** (25 ноября 2026)<sup>23</sup>; следовательно, минорную версию Laravel в стеке необходимо поднять с 13.8 до **\>= 13.44.0** и учесть смену кода выхода PHP 8.6 при hard OOM с 1 на 134 в правилах перезапуска Supervisor<sup>25</sup>.

## 1. Конкурентный и SOTA-бенчмарк

Архитектура подсистем CompanyFeed, EventsAudit, Notifications и packages/outbox синтезирована на основе разбора пяти технологических кластеров и их задокументированных точек деградации.

| **Кластер** | **Эталонные продукты (2025–2026)** | **Подтверждённые сильные паттерны** | **Критические антипаттерны и узкие места** | **Применение в FlexCRM** |
|----|----|----|----|----|
| **1. Смешанные потоки (Activity Stream)** | Bitrix24 Живая лента (b_sonet_log, b_sonet_log_right, b_user_access)<sup>26</sup> | Выделенный виджет «Важное сообщение» с явным подтверждением «Я прочитал»<sup>28</sup> | Смешивание корпоративных новостей, опросов и автособытий CRM/задач в одном журнале; JOIN b_sonet_log_right × b_user_access с OR-условиями (SA/AU), деградация счётчиков b_sonet_log_counter и шум<sup>31</sup> | Физическое разделение social и crm.crm_timeline (Safety \#8); чтение сводной активности из event-проекции social.activity_stream_entries без смешения хранилищ |
| **2. Enterprise Social & Intranet Governance** | Microsoft Viva Engage, Viva Connections, SharePoint News, Viva Amplify (Workplace from Meta закрыт 01.06.2026<sup>35</sup>) | Разделение top-down коммуникаций (Boosted News: лимит 10 постов, 4 дня приоритета, даты пересмотра) и bottom-up сообществ<sup>37</sup>; 3-уровневая аналитика: Reach → Attention (dwell time) → Action<sup>40</sup> | Кросс-постинг SharePoint News в Viva Engage (GA сент.–окт. 2026) подменяет модуль комментариев и **расширяет видимость дискуссии за пределы ACL сайта SharePoint**, плюс дробит аналитику между двумя приложениями<sup>41</sup> | Мост feed_post_discussions к Chatom, жёстко наследующий ACL поверхности CompanyFeed; лимит активных pinned_until \<= 10; requires_ack с динамическим трекингом охвата |
| **3. Activity & Notification Engines** | Slack, Linear, Notion, Knock, SuprSend | Разделение Activity Feed vs Inbox (Linear автоархивирует сверх 2 000 открытых<sup>44</sup>); разделение batch-on-write (группировка по ключу) и batch-on-read (дайджесты с подавлением уже прочитанного и 3-уровневым рендерингом)<sup>44</sup> | Однородная доставка P0-блокера и emoji-реакции (критика канальной модели Linear в пользу 3 уровней срочности<sup>47</sup>); per-user циклы на каналы \> 1 000 участников и глобальный presence O(N²)<sup>48</sup>; reconnect storm без jitter<sup>48</sup> | is_mandatory_immediate = true bypass (requires_ack, security, HITL); 3 класса срочности; coalescing_key; гибридный Reverb fan-out; sliding-window антишторм в Redis<sup>49</sup> |
| **4. Event Backbone & Outbox** | Watermill SQL Forwarder<sup>50</sup>, Debezium CDC<sup>52</sup>, NATS JetStream v2.15.3, Kafka 4.4.0 KRaft<sup>54</sup> | Transactional Outbox сохраняет ACID OLTP CRUD без накладных расходов Event Sourcing<sup>55</sup>; Nats-Msg-Id дедупликация и детерминированный {{partition(N, token)}}<sup>6</sup> | Event Sourcing в бизнес-CRUD CRM (upcasting, сложный GDPR)<sup>55</sup>; Debezium CDC на 5 000 БД создаёт взрыв replication slots и переполнение WAL (pg_repslot)<sup>59</sup>; в Kafka \> 32 765 партиций упираются в vm.max_map_count = 65 530<sup>61</sup> | packages/outbox на PG 19 (FOR UPDATE SKIP LOCKED, out_of_order_deferrals, дневные партиции) + trigger-gated шов на **64 шарда NATS JetStream** |
| **5. Enterprise Compliance Audit** | Salesforce Shield<sup>62</sup>, AWS CloudTrail + S3 Object Lock<sup>64</sup>, GitHub Audit Streaming<sup>66</sup>, immudb / RFC 6962<sup>11</sup> | 2 скорости телеметрии (hot query + real-time stream в SIEM/S3 через OIDC)<sup>66</sup>; разделение tamper-evidence (цепочка дайджестов/Merkle) и tamper-resistance (S3 Object Lock COMPLIANCE)<sup>65</sup>; domain separation 0x00/0x01<sup>12</sup> | Глобальный prev_hash в PG сериализует все вставки; polling по (created_at, seq) теряет строки из-за snapshot visibility gap<sup>10</sup>; сырые ПДн в неизменяемом логе конфликтуют с GDPR Art. 17 и 152-ФЗ ст. 21<sup>71</sup> | audit.sys_audit_log на PG 19: (tx_id, seq) + pg_snapshot_xmin zero-gap watermark; асинхронный RFC 6962 Merkle-Sealer + Ed25519; DETACH CONCURRENTLY + COPY FORMAT json → WORM S3; 3-слойная модель GDPR/152-ФЗ |

### Инженерный синтез по кластерам

Антипаттерн Bitrix24 обусловлен структурой таблицы прав b_sonet_log_right: при чтении ленты выполняются сложные INNER JOIN с b_user_access по строковым префиксам (SA, AU, SG\*, DR\*) и OR-предикатам<sup>26</sup>. Официальных бенчмарков Bitrix24 в открытых источниках нет, но сам механизм смешения автособытий CRM с социальными постами при общих счётчиках b_sonet_log_counter закономерно порождает информационный шум и падение селективности индексов. В FlexCRM корпоративная лента (social) не принимает записей из CRM, а проверка видимости сведена к типизированным индексным предикатам (uuid, ltree).

Закрытие Workplace from Meta (read-only с 1 сентября 2025, полное отключение 1 июня 2026<sup>35</sup>) сделало связку Microsoft Viva Engage + SharePoint News главным корпоративным ориентиром. При этом официальная документация Microsoft по кросс-постингу SharePoint News в Viva Engage (GA осенью 2026) прямо предупреждает, что участники целевого сообщества Engage получают доступ к посту и общей ветке комментариев даже без прав на исходный сайт SharePoint<sup>41</sup>. Чтобы исключить подобную эскалацию прав, в FlexCRM канал комментариев Chatom в feed_post_discussions не имеет автономного ACL и проверяет доступ строго через политику родительской поверхности CompanyFeed.

В кластере уведомлений и real-time систем официальная документация Linear фиксирует практический потолок открытого Inbox (автоархивация свыше 2 000 записей) и отложенную отправку email-дайджестов с отменой, если пользователь уже прочитал уведомление в приложении<sup>44</sup>, а аналитические обзоры систем вроде SuprSend и Knock чётко разводят механизмы batch-on-write (склейка однотипных событий по ключу) и batch-on-read (дайджест по расписанию с 3-уровневым рендерингом: 1–3, 4–10, 11+ элементов)<sup>45</sup>. Архитектурные разборы систем масштаба Slack указывают на необходимость ухода от поштучного per-user fan-out при размере канала свыше ~1 000 участников, ограничения одного WebSocket-сервера на уровне ~50 000 подключений (и O(N²) стоимости глобального presence) и обязательного jitter при переподключении клиентов<sup>48</sup>.

В кластере комплаенс-аудита Salesforce Shield демонстрирует необходимость двухскоростной модели: почасовых/дневных архивных файлов (EventLogFile) для расследований и синхронного/потокового Real-Time Event Monitoring для алертов, дополненных долгосрочным Field Audit Trail (до 10 лет)<sup>62</sup>. AWS CloudTrail закрепляет стандарт разделения доказуемости изменений (ежечасная цепочка SHA-256 дайджестов с асимметричной подписью<sup>64</sup>) и предотвращения изменений (S3 Object Lock в режиме COMPLIANCE<sup>65</sup>), а GitHub Enterprise Cloud в ноябре 2026 расширил потоковую доставку аудита в S3 через OIDC без статических ключей (at-least-once с буферизацией пауз до 7 дней)<sup>66</sup>. Для сравнения NATS JetStream и Kafka на масштабе multi-DB флота независимых кластерных бенчмарков на 5 000 БД не найдено; в одноузловом бенчмарке разработчика на 500 msg/s при синхронных гарантиях доставки (acks=all + idempotence vs publish ack) JetStream показал p99.9/max 7–8.5 ms против 19–21.5 ms у Kafka (ускорение в 2.5–3.6×)<sup>78</sup>, а эксплуатационные обзоры подтверждают существенно меньшее потребление IOPS и отсутствие JVM у NATS<sup>79</sup>.

## 2. Блок 1: Оценка SocKit (Pre-1.0) vs Fallback на Chatom 1.0 и архитектура сводной ленты

### 2.1. Риск-анализ и матрица сравнения SocKit (0.1.x-dev) vs Chatom 1.0 Fallback

Пакет axiomasoft/sockit (0.1.x-dev, Pre-1.0 Alpha) архитектурно точно попадает в модель социальных поверхностей (10 таблиц sck\_\*, 10 fail-closed SPI, sck_outbox, sck_tombstones, 0 HTTP/UI), однако имеет незакрытые фазы upstream **P6** (real host qualification), **P7/P8** (мост комментариев) и **P9** (GDPR erasure & release sign-off), а также требует **4 upstream-PR** до выхода в production. Кандидат на fallback — axiomasoft/chatom (1.0.0, MIT, 5 382 теста) — уже готов к промышленной эксплуатации, поддерживает тип канала announcement (PluginRegistrar::channelType()), chatom-attachments, chatom-forum и поиск, но проектировался как мессенджер, а не как система с ревизиями постов и строгим стиранием content_state.

| **Критерий** | **SocKit (0.1.x-dev, адаптер Infrastructure/SocKit/)** | **Chatom 1.0 Fallback (Infrastructure/ChatomFeed/)** | **Инженерный вердикт** |
|----|----|----|----|
| **TCO разработки до Phase 06** | Средне-высокий: 4 upstream-PR + 10 fail-closed SPI + host-таблицы (feed_post_meta, feed_stream_entries, feed_announcements_ack, feed_polls, feed_post_discussions) | Низкий–средний: 0 upstream-PR; маппинг поверхностей на каналы announcement/forum, переиспользование chatom-attachments; все host-таблицы в social сохраняются без изменений | ChatomFeed страхует сроки Phase 06; при этом **chatom-poll НЕ используется для анонимных опросов** — оба драйвера обязаны опираться на host PollService ради безусловного соблюдения Safety \#5 |
| **Риски pre-1.0 миграций и API-ломок** | Высокие до тега 1.0.0: возможны изменения таблиц sck\_\*, SPI и EventEnvelope | Минимальные: зафиксированный SemVer 1.0.0, 5 382 теста | Изолируется единым CompanyFeed\Contracts\\ и consumer-owned миграциями (S21) |
| **GDPR / 152-ФЗ физическое стирание** | Блокер до слияния PR \#3 (Posts::erase + SubjectEraser) и закрытия upstream P9 | Реализуется на стороне адаптера через API очистки сообщений/вложений Chatom, но без нативного immutable-реестра ревизий | Для SocKit PR \#3 и P9 — жёсткий Release Blocker |
| **Производительность «Моей ленты»** | Без PR \#1 (Posts::readMany()) возникает N+1; с PR \#1 — \<= 3 SQL-запроса на страницу, O(1) батч-проверка аудитории | O(1) батч-чтение сообщений по ID; требует строгой логической развязки схем (0 кросс-схемных FK, гейт V3) | Поверх social.feed_stream_entries оба адаптера укладываются в \< 15 ms p95 |
| **Мост комментариев feed_post_discussions** | Средняя: sck_posts.id → feed_post_discussions(post_id, chatom_channel_id) без SQL FK + наследование ACL поверхности | Низкая (внутри Chatom), но таблица social.feed_post_discussions всё равно ведётся 1:1 для паритета обратной миграции | Единая таблица feed_post_discussions гарантирует идентичность REST/MCP и миграбельность |
| **Обратная миграция ChatomFeed -\> SocKit 1.0** | Не требуется при прямом старте на SocKit | Бесшовная 5-фазная миграция при условии, что канонические UUIDv7 post_id и group_id принадлежат host-слою social.feed_post_meta | 0 простоя и 0 потерь post_id, реакций, опросов, комментариев и feed_announcements_ack |

### 2.2. Протокол zero-downtime миграции ChatomFeed -\> SocKit 1.0

Чтобы переход с fallback-адаптера Infrastructure/ChatomFeed/ на Infrastructure/SocKit/ прошёл без даунтайма и без перепривязки внешних ссылок, закрепляется инвариант **Host-Owned Canonical Identity**: канонические post_id и group_id (UUIDv7) генерируются доменом CompanyFeed до обращения к драйверу и фиксируются в social.feed_post_meta, social.feed_stream_entries, social.feed_announcements_ack, social.feed_polls и social.feed_post_discussions, а связка с внутренним идентификатором драйвера хранится в social.feed_backend_bindings(entity_kind, canonical_id, driver, external_id).

Последовательность переключения per tenant (acc\_\<hex\>):

1.  **Schema Provision:** накат consumer-owned миграций 10 таблиц sck\_\* в схему social с ENABLE + FORCE RLS под ролью social_runtime.

2.  **Dual-Write:** активация host-декоратора CompositeDualWriteFeedPort (primary = ChatomFeed, secondary = SocKit в том же соединении PG 19), синхронно дублирующего новые посты, группы, членства и реакции в sck\_\* с сохранением канонических UUIDv7 и published_at.

3.  **Chunked Idempotent Backfill:** CLI-воркер переносит историю (sck_groups, sck_group_members, sck_surface_instances, sck_posts, sck_post_revisions, sck_reactions, sck_reaction_counts) чанками по 500 записей (ON CONFLICT DO NOTHING) с верификацией COUNT(\*) и сумм реакций; host-таблицы feed_post_meta, feed_announcements_ack, feed_polls, feed_post_discussions вообще не затрагиваются.

4.  **Shadow-Read Parity:** 5–10% чтений GET /api/v1/feed/posts фоново сверяют DTO из ChatomFeed и SocKit с требованием 0 расхождений за 24 часа.

5.  **Atomic Flip & Drain:** переключение feed.storage_driver = 'sockit' для аккаунта, перевод fallback-каналов ChatomFeed в read-only архив на 14 дней и последующая очистка.

### 2.3. Формальный Go/No-Go Decision Gate перед стартом Phase 06

Решение принимается на рубеже **Phase 06 T-5d**. Провал **любого** из шести критериев автоматически переводит Phase 06 на Infrastructure/ChatomFeed/:

| **Критерий** | **Требование (Go для SocKit)** | **Метод автоматической проверки** |
|----|----|----|
| **G1 (4 upstream-PR)** | PR \#1 (Posts::readMany), PR \#2 (OutboxResourceGuard), PR \#3 (Posts::erase + SubjectEraser), PR \#4 (не-public PG-схема) смержены и зафиксированы по SHA / tag \>= 0.2.0 | Composer lockfile + проверка Migrator::paths() = 0 vendor-путей (S21) |
| **G2 (Upstream P6)** | 100% pass host-квалификации на PG 19 под non-superuser ролью social_runtime с ENABLE + FORCE RLS и TargetWriteFence на том же соединении | Интеграционный test-suite apps/comms-social |
| **G3 (Upstream P9)** | Posts::erase() обнуляет sck_posts.body (content_state = 'erased'), чистит sck_post_revisions.body без перезаписи action и дописывает ревизию 'erase' | Негативный SQL-тест + CHECK ((body IS NOT NULL) = (content_state = 'retained')) |
| **G4 (Batch Perf)** | Posts::readMany() для 50 постов из 15 поверхностей укладывается в \<= 3 SQL-запроса (0 N+1) и p95 \< 15 ms | Query count assertion + EXPLAIN (ANALYZE, BUFFERS) |
| **G5 (OutboxRelay)** | ActionAuthorizer разрешает 'sockit.events.deliver' строго для ContextProvenance::Worker + ActorKind::Service\|System и отдаёт 403 для HTTP/User | Security negative test |
| **G6 (V1/V3/Deptrac)** | 0 таблиц sck\_\* в public; 0 кросс-схемных SQL FK; 0 импортов SocKit\\ вне Infrastructure/SocKit/ | Инспекция pg_catalog + Deptrac 0 baseline |

### 2.4. PHP 8.6 контракт CompanyFeed\Contracts\\ (Host)

Контракт полностью скрывает детали SocKit\\ и Chatom\\, использует встроенные примитивы PHP 8.6 (\SortDirection и default-значения в readonly-свойствах<sup>22</sup>) и привязывает все операции к host-генерируемому каноническому UUIDv7:

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\Modules\CompanyFeed\Contracts;\
> \
> use DateTimeImmutable;\
> use SortDirection;\
> \
> enum FeedSurfaceKind: string\
> {\
> case Company = 'company.feed';\
> case Department = 'dept.feed';\
> case Group = 'group.feed';\
> }\
> \
> enum FeedPostKind: string\
> {\
> case Post = 'post';\
> case Announcement = 'announcement';\
> case Poll = 'poll';\
> }\
> \
> enum GroupVisibility: string\
> {\
> case Public = 'public';\
> case Private = 'private';\
> case Secret = 'secret';\
> }\
> \
> final readonly class FeedActorContext\
> {\
> public function \_\_construct(\
> public string \$accountId,\
> public ?string \$companyId,\
> public string \$actorId,\
> public string \$activeRoleId,\
> /\*\* @var list\<string\> \*/\
> public array \$departmentPaths,\
> /\*\* @var list\<string\> \*/\
> public array \$activeGroupIds,\
> public bool \$isSystemWorker = false,\
> ) {}\
> }\
> \
> final readonly class PublishPostCommand\
> {\
> public function \_\_construct(\
> public string \$canonicalPostId, // Host-generated UUIDv7\
> public FeedSurfaceKind \$surfaceKind,\
> public string \$surfaceTargetId, // company_id \| department_id \| group_id\
> public FeedPostKind \$kind,\
> public string \$title,\
> public string \$bodyMarkdown,\
> public bool \$requiresAck = false,\
> public ?DateTimeImmutable \$pinnedUntil = null,\
> /\*\* @var list\<string\> \*/\
> public array \$attachmentFileIds = \[\],\
> /\*\* @var list\<array{type: string, target_id: string}\> \*/\
> public array \$mentions = \[\],\
> public ?string \$idempotencyKey = null,\
> ) {}\
> }\
> \
> final readonly class FeedPostRecord\
> {\
> public function \_\_construct(\
> public string \$postId,\
> public FeedSurfaceKind \$surfaceKind,\
> public string \$surfaceTargetId,\
> public string \$authorId,\
> public string \$title,\
> public ?string \$bodyMarkdown, // NULL when content_state = 'erased'\
> public string \$contentState, // 'retained' \| 'erased'\
> public int \$revisionNumber,\
> /\*\* @var array\<string, int\> \*/\
> public array \$reactionCounts,\
> public DateTimeImmutable \$publishedAt,\
> public ?DateTimeImmutable \$editedAt = null,\
> ) {}\
> }\
> \
> /\*\* Implemented strictly inside Infrastructure/SocKit/ or Infrastructure/ChatomFeed/ \*/\
> interface FeedPostStoragePort\
> {\
> public function publish(FeedActorContext \$ctx, PublishPostCommand \$cmd): FeedPostRecord;\
> \
> public function edit(FeedActorContext \$ctx, string \$postId, string \$title, string \$bodyMarkdown): FeedPostRecord;\
> \
> /\*\* Physical GDPR/152-FZ erasure: body = NULL, preserve past revision actions + append 'erase' revision \*/\
> public function erase(FeedActorContext \$ctx, string \$postId, string \$reason): void;\
> \
> /\*\*\
> \* O(1) batch hydration for aggregated "My Feed" (delegates to SocKit Posts::readMany() PR \#1).\
> \* @param list\<string\> \$postIds\
> \* @return array\<string, FeedPostRecord\>\
> \*/\
> public function readMany(FeedActorContext \$ctx, array \$postIds): array;\
> \
> /\*\* @return array\<string, int\> updated reaction counts \*/\
> public function toggleReaction(FeedActorContext \$ctx, string \$postId, string \$emojiCode): array;\
> }\
> \
> interface FeedGroupStoragePort\
> {\
> public function createGroup(\
> FeedActorContext \$ctx,\
> string \$canonicalGroupId,\
> string \$name,\
> ?string \$description,\
> GroupVisibility \$visibility,\
> ): string;\
> \
> public function requestJoin(FeedActorContext \$ctx, string \$groupId): void;\
> \
> public function upsertMember(FeedActorContext \$ctx, string \$groupId, string \$userId, string \$role, string \$status): void;\
> \
> public function removeMember(FeedActorContext \$ctx, string \$groupId, string \$userId, string \$reason): void;\
> \
> /\*\* @return list\<string\> active group UUIDs for member_of_group predicate \*/\
> public function listActiveGroupIds(FeedActorContext \$ctx, string \$userId): array;\
> }\
> \
> interface FeedStreamQueryPort\
> {\
> /\*\* Cross-surface "My Feed" query backed by social.feed_stream_entries + readMany() hydration \*/\
> public function queryMyFeed(\
> FeedActorContext \$ctx,\
> ?string \$cursor,\
> int \$limit = 20,\
> ?string \$searchQuery = null,\
> ?FeedPostKind \$kindFilter = null,\
> SortDirection \$direction = SortDirection::Descending,\
> ): array;\
> }

### 2.5. Архитектура сводной кросс-групповой ленты «Моя лента»

Поскольку SocKit Posts::feed() работает строго в пределах одной поверхности (company.feed, dept.feed или group.feed), для «Моей ленты» оценены три архитектуры на горизонте N = 50..50 000 сотрудников. Для количественного сравнения принята расчётная модель типичного корпоративного портала: 100 постов/день (5 общекорпоративных + 95 групповых со средним размером группы min(N, 50)).

Чистый **Fan-out-on-Read** напрямую по sck_posts (WHERE surface_id = ANY(:allowed_surfaces)) даёт 0 усиления записи, но привязывает сводные запросы к внутренней схеме SocKit (ломая паритет с ChatomFeed) и требует многотабличных джойнов с feed_post_meta, feed_announcement_targets и feed_post_mentions на каждый запрос. Чистый **Fan-out-on-Write** (feed_user_inbox, 1 строка на пару (user_id, post_id)) воспроизводит классическую celebrity-проблему социальных сетей<sup>82</sup>: по формуле 5 × N + 95 × min(N, 50) строк/день при N = 50 это 5 000 строк/день (1.83M/год, 50×), при N = 1 000 — 9 750 строк/день (3.56M/год, 98×), при N = 10 000 — 54 750 строк/день (19.98M/год, 548×), а при N = 50 000 — 254 750 строк/день (92.98M/год, 2 548× усиление записи), причём любая смена членства в группе или отделе требует тяжёлой фоновой пересборки инбоксов с риском временного ACL-дрейфа.

Выбран **гибрид — Materialized Surface Index (social.feed_stream_entries) + live member_of_group фильтр**: таблица содержит строго 1 строку на пост (100 строк/день = 36 500 строк/год при любом N), обновляется синхронно в доменной транзакции публикации/редактирования/стирания (0 read-after-write лага<sup>56</sup>), полностью независима от подложки (SocKit или ChatomFeed) и мгновенно отражает смену org_department_members и sck_group_members. Предикат видимости на чтении объединяет четыре индексных условия: surface_kind = 'company.feed' (в пределах RLS company_id), surface_kind = 'dept.feed' AND dept_path @\> ANY(:user_dept_paths) (либо пересечение ltree по иерархии), surface_kind = 'group.feed' AND group_id = ANY(:active_group_ids) (аддитивный скоуп member_of_group), а также личные упоминания через EXISTS (SELECT 1 FROM social.feed_post_mentions ...). После выборки 20 post_id выполняется O(1) батч-гидрация через FeedPostStoragePort::readMany().

#### Совмещение pinned_until, непрочитанных requires_ack, ACL-безопасного FTS и @mentions

Смешивание pinned_until \> clock_timestamp() или requires_ack в ORDER BY общей ленты ломает инварианты keyset-пагинации при истечении срока закрепления или клике «Я ознакомился»<sup>85</sup>. Поэтому при cursor IS NULL (страница 1) API возвращает детерминированную 3-секционную структуру: (1) sticky_mandatory_ack (лимит 20, requires_ack = true со статусом pending в feed_announcement_targets для текущего actor_id, сортировка published_at DESC); (2) sticky_pinned (лимит \<= 10 активных закреплений на компанию/группу по аналогии с квотой 10 Boosted News в SharePoint<sup>39</sup>, pinned_until \> clock_timestamp(), исключая ID из первой секции); (3) основной поток items со стабильным keyset-курсором WHERE (published_at, post_id) \< (:cursor_ts, :cursor_id) ORDER BY published_at DESC, post_id DESC LIMIT :limit + 1.

Для полнотекстового поиска критична особенность планировщика PostgreSQL: операторы @@ (tsvector) и %/ILIKE (pg_trgm) **не помечены как LEAKPROOF**, поэтому при активном RLS планировщик запрещает их pushdown ниже RLS-фильтра, игнорирует GIN-индексы и деградирует в Seq Scan<sup>87</sup>. Менять pg_proc.proleakproof в production недопустимо<sup>88</sup>. Проблема решается через хранимую колонку search_vector tsvector GENERATED ALWAYS AS (...) STORED с жёстко заданными словарями 'russian' и 'simple' (не зависеть от default_text_search_config<sup>91</sup>) + GIN (search_vector) + GIN (title gin_trgm_ops) для fuzzy-fallback при 0 FTS-результатах<sup>91</sup> (при апгрейде на PG 19 учесть переход FTS/pg_trgm на locale provider БД с обязательным реиндексом<sup>95</sup>) и узкую **SECURITY DEFINER функцию social.search_feed_ids_v1()**. Важный нюанс PostgreSQL: на таблице с FORCE ROW LEVEL SECURITY функция SECURITY DEFINER, принадлежащая обычному владельцу без BYPASSRLS, всё равно подчиняется RLS и не снимет блокировку GIN<sup>96</sup>. Поэтому владельцем **единственно** этой функции назначается выделенная NOLOGIN-роль social_search_definer с точечным BYPASSRLS и правом только SELECT на social.feed_stream_entries (паттерн минимального allowlist ролей<sup>98</sup>), закреплённым SET search_path = pg_catalog, social, pg_temp<sup>99</sup> и отозванным EXECUTE у PUBLIC. Функция в fail-closed режиме проверяет flexcrm.company_id/flexcrm.company_mode, явно применяет ACL-фильтры (dept_path, group_id = ANY(p_group_ids)), ищет через безопасный websearch_to_tsquery('russian', p_query) с ранжированием ts_rank(..., 2) (flag 2 = нормализация по длине<sup>92</sup>) и возвращает **только массив post_id\[\]**. Затем social_runtime (без BYPASSRLS) гидрирует тексты через FeedPostStoragePort::readMany() под полным FORCE RLS, а ts_headline() применяется строго после LIMIT<sup>92</sup>.

Структурированные упоминания кодируются в Markdown детерминированными токенами @\[user:\<uuid\>\], @\[dept:\<uuid\>\], @\[group:\<uuid\>\], @\[all\]. При сохранении MentionExtractor прогоняет каждый целевой ID через AudienceResolver: упоминание сотрудника, не состоящего в приватной группе поста, отсекается, не расширяет права доступа, не попадает в social.feed_post_mentions и не порождает уведомлений.

## 3. Блок 2: Governance requires_ack, Анонимные опросы и Унифицированный поток активности

### 3.1. Обязательное ознакомление (requires_ack, Safety \#6, \#7)

Инвариант **Safety \#6** обеспечивается на двух эшелонах: в Domain-валидаторе (отказ 422 Unprocessable Content, RFC 9457 type: "urn:flexcrm:problem:social:requires-ack-invalid-kind"<sup>102</sup>) и в PG 19 DDL ограничением CONSTRAINT chk_feed_post_meta_requires_ack CHECK (NOT requires_ack OR kind = 'announcement') (SQLSTATE 23514). В Tx0 вне транзакции БД проверяются AzGuard (soc.post.publish_company по текущей active_role_id) и Tariffler (soc.announcements.requires_ack, тир **Pro+**).

Для выполнения **Safety \#7** (PRIMARY KEY (post_id, user_id) без дублей и без повторного события soc.post.acknowledged) принципиален выбор SQL-конструкции. Новая в PG 19 команда INSERT ... ON CONFLICT DO SELECT возвращает тег INSERT 0 1 как для новой, так и для уже существующей строки, не позволяя надёжно отличить первую вставку от повтора без опоры на системную колонку xmax (использовать xmax для бизнес-корректности не рекомендуется<sup>95</sup>). Поэтому применяется атомарный single-roundtrip CTE на ON CONFLICT DO NOTHING RETURNING:

> SQL
>
> WITH ins AS (\
> INSERT INTO social.feed_announcements_ack (post_id, user_id, company_id, acknowledged_at)\
> VALUES (\$1::uuid, \$2::uuid, \$3::uuid, clock_timestamp())\
> ON CONFLICT (post_id, user_id) DO NOTHING\
> RETURNING acknowledged_at, true AS newly_acknowledged\
> ),\
> upd_target AS (\
> UPDATE social.feed_announcement_targets\
> SET status = 'acknowledged',\
> acknowledged_at = (SELECT acknowledged_at FROM ins),\
> next_reminder_at = NULL\
> WHERE post_id = \$1::uuid\
> AND user_id = \$2::uuid\
> AND status = 'pending'\
> AND EXISTS (SELECT 1 FROM ins)\
> )\
> SELECT acknowledged_at, newly_acknowledged FROM ins\
> UNION ALL\
> SELECT acknowledged_at, false AS newly_acknowledged\
> FROM social.feed_announcements_ack\
> WHERE post_id = \$1::uuid\
> AND user_id = \$2::uuid\
> AND NOT EXISTS (SELECT 1 FROM ins);

Событие soc.post.acknowledged в integration.carrier_outbox и строка в audit.sys_audit_log формируются строго при newly_acknowledged = true. При 20 конкурентных запросах ровно 1 транзакция вставит строку и эмитирует событие, остальные 19 вернут 200 OK с оригинальным acknowledged_at, 0 dead tuples и 0 дублей событий.

#### Динамическая оргструктура: Snapshot аудитории + applicable_to_new_hires

Чистый live-подсчёт по текущей оргструктуре искажает историю комплаенса (уволенный пропадает из ознакомившихся, новичок задним числом ломает закрытый приказ), а статический снапшот не доводит действующие политики ИБ/ОТ до новых сотрудников. Введена гибридная таблица **social.feed_announcement_targets** (host) со статусами pending \| acknowledged \| exempt_terminated \| exempt_transferred, управляемая полями applicable_to_new_hires, ack_deadline_at, ack_valid_until и reminder_schedule_hours (по умолчанию {24, 72, 168}) на social.feed_post_meta. При публикации FencedConsumer батчами по soc.fanout_batch_size = 500 материализует активных участников целевой поверхности в статус pending. При последующих кадровых событиях (SLO распространения \<= 60 s) FencedConsumer переводит строки уволенных (identity.membership.revoked) из pending в exempt_terminated, переведённых из отдела (org.department.member_removed) — в exempt_transferred (при этом строки acknowledged **никогда не изменяются**, сохраняя доказательную базу), а для новых сотрудников (org.department.member_added) автоматически добавляет pending по активным объявлениям с applicable_to_new_hires = true AND (ack_valid_until IS NULL OR ack_valid_until \> clock_timestamp()) и немедленно шлёт обязательное уведомление.

> SQL
>
> -- Сводка комплаенс-охвата «Ознакомлены X из Y»\
> SELECT\
> COUNT(\*) FILTER (WHERE t.status IN ('pending', 'acknowledged')) AS active_required_total,\
> COUNT(\*) FILTER (WHERE t.status = 'acknowledged') AS acknowledged_total,\
> COUNT(\*) FILTER (WHERE t.status = 'pending') AS pending_total,\
> COUNT(\*) FILTER (WHERE t.status = 'pending' AND m.ack_deadline_at \< clock_timestamp()) AS overdue_pending_total,\
> COUNT(\*) FILTER (WHERE t.status IN ('exempt_terminated', 'exempt_transferred')) AS exempted_total\
> FROM social.feed_announcement_targets t\
> JOIN social.feed_post_meta m ON m.post_id = t.post_id\
> WHERE t.post_id = \$1::uuid\
> GROUP BY m.post_id;\
> \
> -- Keyset-список не ознакомившихся для HR / ИБ-контроля\
> SELECT t.user_id, t.enrolled_at, t.reminder_count, t.last_reminded_at\
> FROM social.feed_announcement_targets t\
> WHERE t.post_id = \$1::uuid\
> AND t.status = 'pending'\
> AND t.user_id \> COALESCE(\$2::uuid, '00000000-0000-0000-0000-000000000000'::uuid)\
> ORDER BY t.user_id ASC\
> LIMIT 100;

Повторные напоминания исполняет единый WakeupDriver по парциальному индексу idx_feed_ack_targets_wakeup (next_reminder_at ASC, post_id) WHERE status = 'pending' AND next_reminder_at IS NOT NULL: берёт до 500 просроченных строк (FOR UPDATE SKIP LOCKED), инкрементирует reminder_count, сдвигает next_reminder_at на следующий шаг reminder_schedule_hours (или NULL по исчерпании), формирует детерминированный \`source_event_id = uuidv5(NS_ACK_REMINDER, post_id \|

\| ':rem:' \| \| new_reminder_count)и кладётsoc.post.ack_reminder_dueсis_mandatory_immediate = trueвintegration.carrier_outbox. Композитный ключ UNIQUE(source_event_id, recipient_id)вNotifications\` гарантирует отсутствие дублирующих напоминаний при ретраях.

### 3.2. Анонимные опросы (Safety \#5)

В корпоративных платформах (Microsoft Viva Glint, Culture Amp) принципиально различают *конфиденциальные* опросы (ответ привязан к сотруднику в БД, но скрыт агрегацией с порогом k \>= 5 и минимально допустимым k = 3, причём в Viva Glint возможен «Extreme Circumstances»-доступ администратора<sup>1</sup>) и *технически анонимные* опросы, где связь между избирателем и выбором отсутствует физически<sup>106</sup>. Для безусловного выполнения **Safety \#5** предварительная единая таблица feed_poll_votes из базового контура намеренно разделяется на две физически независимые таблицы (плюс отдельная таблица для неанонимных опросов):

1.  **social.feed_poll_participation (poll_id, user_id, voted_bucket_at)** хранит исключительно факт участия (PRIMARY KEY (poll_id, user_id)), обеспечивая проверку повторного голосования и флаг viewer_has_voted. Колонка option_id отсутствует физически, а метка времени квантуется до часа (date_trunc('hour', clock_timestamp())).

2.  **social.feed_poll_ballots (ballot_id, poll_id, option_id, ballot_token_hash, cast_bucket_at)** хранит выбранный вариант без колонки user_id. Первичный ключ ballot_id генерируется строго через **gen_random_uuid() (UUIDv4, не uuidv7())**, чтобы исключить миллисекундную корреляцию создания бюллетеня с HTTP-логом или записью участия<sup>16</sup>.

3.  **social.feed_poll_public_votes** используется строго при is_anonymous = false и защищена BEFORE INSERT триггером social.forbid_public_vote_on_anonymous_poll() (SQLSTATE 23514 при попытке вставить голос анонимного опроса).

Для поддержки обоих режимов голосования вводятся две криптографические траектории: при allow_vote_change = false (максимальная анонимность) ballot_token_hash = NULL, и после коммита даже полный дамп БД не связывает user_id с option_id; при allow_vote_change = true (разрешённый перевыбор до closes_at) на старте опроса создаётся 256-битный poll_ephemeral_secret, зашифрованный ключом PollService в social.feed_poll_ephemeral_keys, в памяти вычисляется \`ballot_token_hash = HMAC-SHA256(poll_ephemeral_secret, poll_id \|

\| ':' \| \| user_id), позволяющий перевыбирать варианты по уникальному индексу (poll_id, ballot_token_hash, option_id). В момент закрытия опроса (closes_at) WakeupDriver уничтожает секрет (ciphertext = NULL, destroyed_at = clock_timestamp()) и обнуляет ballot_token_hash = NULL\` во всех бюллетенях, делая перевыбор невозможным, а связь — математически невосстановимой.

Против side-channel атак в малых группах действуют три барьера (по стандартам k-anonymity корпоративных опросов<sup>1</sup>): (а) колонка k_anonymity_min smallint NOT NULL DEFAULT 5 CHECK (k_anonymity_min \>= 3) — пока число проголосовавших \< k_anonymity_min, REST и MCP отдают results_suppressed: true, total_voters_bucket: "\<5" и options\[\*\].vote_count = null **включая для автора опроса и администратора компании** (без admin-override); (б) запрет мгновенного Reverb-пуша по каждому голосу — агрегаты обновляются коалесцированным окном раз в 30–60 s либо шагами \>= 3 голоса после преодоления k; (в) жёсткий фильтр контрактов: доменное событие soc.poll.voted при is_anonymous = true содержит только {poll_id, company_id, is_anonymous: true, total_voters_gte_k} (0 полей voter_id/option_id), а audit.sys_audit_log пишет action = 'soc.poll.participation_recorded' с actor_json и after_diff = {"poll_id": "...", "is_anonymous": true} без option_id и ballot_id.

### 3.3. Унифицированный «Поток активности» без нарушения Safety \#8

Синхронный scatter-gather через WireClient в четыре макро-клетки на каждый GET /api/v1/activity-stream разрушает p95 и доступность, а прямая запись в crm.crm_timeline запрещена инвариантом **Safety \#8**. Единый поток реализуется через read-only event-проекцию **social.activity_stream_entries** (host, месячное партиционирование по occurred_at, ретенция 90 дней), наполняемую FencedConsumer из событий soc.post.\*, crm.\*, tsk.\*, vaulter.\*, proc.\*.

События классифицируются на personal (recipient_user_id IS NOT NULL — назначения, @mentions, шаги процессов) и company/department/group (фильтруемые по RLS company_id, dept_path и member_of_group). При приходе access.acl_revoked, identity.membership.revoked, org.department.member_removed или vaulter.node.permissions_changed консьюмер в пределах SLO \<= 60 s помечает затронутые строки revoked_at = clock_timestamp(). Для чувствительных сущностей crm.\* и vaulter.\* с динамическим ABAC перед отдачей страницы (\<= 20 элементов) выполняется батч-проверка WireClient::post('/internal/v1/access/check_batch') (Redis-кэш 15 s с инвалидацией по access.acl_revoked). Роль social_runtime не имеет никаких GRANT на схему crm, а код apps/crm-core физически отсутствует в vendor/ — нарушение Safety \#8 исключено структурно и статически (Deptrac).

## 4. Блок 3: Доменная шина событий — Transactional Outbox к NATS JetStream / Kafka

### 4.1. Event Sourcing vs Transactional Outbox в FlexCRM

Полный Event Sourcing отвергнут для OLTP-ядра FlexCRM, поскольку хранение бизнес-состояния в виде журнала событий ломает прямой реляционный CRUD, усложняет read-after-write консистентность, несовместимо с реляционными пакетами SocKit/Chatom и многократно удорожает миграции схем и физическое удаление ПДн по 152-ФЗ/GDPR<sup>55</sup>. Transactional Outbox сохраняет нормализованные таблицы PG 19 (RLS, FTS, ltree, ACID-инварианты) как единственный источник истины, гарантируя атомарность публикации событий в той же локальной транзакции<sup>55</sup>, причём операционная шина (integration.\*, ретенция 7 дней) чётко отделена от долгосрочного комплаенс-аудита (audit.sys_audit_log, 90–1 825 дней)<sup>58</sup>.

### 4.2. Закалка packages/outbox на PostgreSQL 19 (схема integration)

Все прикладные модули (social_runtime, audit_runtime, comms_runtime) работают со схемой integration строго через SECURITY DEFINER функции (владелец — non-superuser роль integration_owner, закреплённый SET search_path = pg_catalog, integration, pg_temp, отозванный EXECUTE у PUBLIC<sup>99</sup>); прямые права на таблицы integration.\* у прикладных ролей отсутствуют, сессионные pg_advisory_lock запрещены (I-6).

Жизненный цикл события проходит пять детерминированных этапов:

1.  **Запись в доменной транзакции:** модуль вызывает integration.enqueue_outbox_v1(...), вставляя строку в integration.carrier_outbox с автоматическим tx_id xid8 DEFAULT pg_current_xact_id()<sup>108</sup>.

2.  **Relay::publishPending() (вне доменной TX):** выбирает батч до 200 строк WHERE published_at IS NULL AND tx_id \< pg_snapshot_xmin(pg_current_snapshot()) ORDER BY tx_id ASC, created_at ASC LIMIT 200 FOR UPDATE SKIP LOCKED (исключая snapshot visibility gap<sup>10</sup>) и в короткой транзакции вызывает integration.appendevt(...), создающую запись в integration.events и доставки state = 'pending' в integration.deliveries по числу подписчиков.

3.  **FencedConsumer Claim & Out-of-Order Deferral:** воркер захватывает доставки (state = 'pending' AND available_at \<= clock_timestamp() либо просроченный state = 'leased' AND lease_expires_at \<= clock_timestamp()) через FOR UPDATE SKIP LOCKED, выставляя lease_token = uuidv7() и lease_expires_at = clock_timestamp() + lease_ttl (строго clock_timestamp(), не now()). Если для (consumer_name, ordering_key) существует незавершённая доставка (state IN ('pending', 'leased')) с меньшим ordering_seq, обработчик **не инкрементирует attempts** (сохраняя бюджет MAX_ATTEMPTS = 12), а увеличивает отдельный счётчик **out_of_order_deferrals** и возвращает строку в pending с Equal Jitter отсрочкой clamp(0.25s × 2^min(deferrals, 6), 0.25s, 15s). Только при out_of_order_deferrals \>= 120 (~25–30 мин, признак застрявшего в DLQ предшественника) запись уходит в dead_letter (dlq_reason = 'out_of_order_timeout').

4.  **Fenced ACK:** в одной локальной транзакции с бизнес-эффектом (и идемпотентной вставкой в integration.carrier_inbox ON CONFLICT DO NOTHING) вызывается integration.ackdelivery(created_at, delivery_id, lease_token). Функция обновляет строку строго по предикату WHERE state = 'leased' AND lease_token = p_lease_token; при возврате false (лиза перехвачена после GC/паузы) транзакция откатывается.

5.  **IntentWorker (DEFAULT_LIMIT = 1, submitting -\> uncertain) и операторский Replay:** перед внешним сетевым вызовом (вне доменной TX, инвариант I-4) намерение в integration.carrier_intents (или audit.ntf_realtime_delivery_intents) переводится в submitting с lease_expires_at и **коммитится**. При падении воркера или сетевом таймауте reconciler переводит просроченный submitting **строго в uncertain, никогда слепо в pending**<sup>110</sup>. Для каналов с идемпотентной проверкой статуса (Wire RPC, SMTP) reconciler опрашивает провайдера по idempotency_key; для идемпотентных WS-пушей (Reverb с клиентской дедупликацией по source_event_id) разрешён авто-ретрай; для неидемпотентных вебхуков требуется ручной разбор и безопасный операторский replay через integration.replay_dlq_v1(ids uuid\[\], operator_id uuid, reason text) (\<= 100 строк/вызов + обязательная запись в audit.sys_audit_log).

#### Формула Equal Jitter \[B/2, B\] и расчёт расписания (MAX_ATTEMPTS = 12)

Для FencedConsumer и ретраибельных сбоев применяется стратегия **Equal Jitter** (Marc Brooker / AWS Architecture Blog<sup>4</sup>), которая в отличие от Full Jitter гарантирует ненулевой пол охлаждения B/2 для разгрузки пулов соединений и breaker-окон (в PHP 8.6 вычисляется через встроенный clamp() и \Time\Duration<sup>22</sup>):

<img src="07_Аудит Comms-Social и Outbox FlexCRM_files/media/image1.png" style="width:6.45833in;height:0.68872in" />

Для MAX_ATTEMPTS = 12 (11 интервалов ожидания; 12-й сбой переводит доставку в dead_letter; сумма <img src="07_Аудит Comms-Social и Outbox FlexCRM_files/media/image3.png" style="width:2.16765in;height:0.21885in" /> при <img src="07_Аудит Comms-Social и Outbox FlexCRM_files/media/image2.png" style="width:0.92969in;height:0.21936in" />):

| **Сбой \#k → Попытка \#k+1** | **Профиль A (base = 1s, cap = 1800s): \[B/2, B\] (E)** | **Профиль B (base = 2s, cap = 3600s — целевой): \[B/2, B\] (E)** |
|----|----|----|
| Fail \#1 → \#2 | \[0.5s, 1.0s\] (0.8s) | \[1.0s, 2.0s\] (1.5s) |
| Fail \#2 → \#3 | \[1.0s, 2.0s\] (1.5s) | \[2.0s, 4.0s\] (3.0s) |
| Fail \#3 → \#4 | \[2.0s, 4.0s\] (3.0s) | \[4.0s, 8.0s\] (6.0s) |
| Fail \#4 → \#5 | \[4.0s, 8.0s\] (6.0s) | \[8.0s, 16.0s\] (12.0s) |
| Fail \#5 → \#6 | \[8.0s, 16.0s\] (12.0s) | \[16.0s, 32.0s\] (24.0s) |
| Fail \#6 → \#7 | \[16.0s, 32.0s\] (24.0s) | \[32.0s, 64.0s\] (48.0s) |
| Fail \#7 → \#8 | \[32.0s, 64.0s\] (48.0s) | \[64.0s, 128.0s\] (96.0s) |
| Fail \#8 → \#9 | \[64.0s, 128.0s\] (96.0s) | \[128.0s, 256.0s\] (192.0s) |
| Fail \#9 → \#10 | \[128.0s, 256.0s\] (192.0s) | \[256.0s, 512.0s\] (384.0s) |
| Fail \#10 → \#11 | \[256.0s, 512.0s\] (384.0s) | \[512.0s, 1024.0s\] (768.0s) |
| Fail \#11 → \#12 | \[512.0s, 1024.0s\] (768.0s) | \[1024.0s, 2048.0s\] (1536.0s) |
| **Суммарное окно до DLQ** | 17.1 min .. 34.1 min (E = 25.6 min) | **34.1 min .. 68.2 min (E = 51.2 min / 0.85 h)** |

#### Защита от MVCC Bloat в PG 19

Инженерный расчёт для integration.deliveries (допущение: в среднем 2.5 консьюмера на событие и 2.15 мёртвых кортежа на цикл INSERT -\> leased -\> acked с учётом 5% ретраев/отсрочек): при 200 events/s (500 deliveries/s) таблица генерирует 1 075 dead tuples/s = 64 500/мин (3.87M/час, 43.2M строк за 24 ч); при 500 events/s (1 250 deliveries/s) — 161 250/мин (9.68M/час). На непартиционированной суточной таблице дефолтный порог autovacuum (50 + 0.20 × reltuples<sup>114</sup>) ждал бы ~134 минуты (8.64M мёртвых кортежей при 200 eps) до старта очистки.

Защита строится на четырёх мерах PG 19: (1) дневное RANGE (created_at) партиционирование integration.events и integration.deliveries без DEFAULT-партиции с удалением партиций старше 7 дней через DETACH PARTITION CONCURRENTLY + DROP TABLE<sup>116</sup>; (2) установка storage-параметров строго на **каждой листовой дневной партиции** (PG запрещает WITH (...) на родительской PARTITION BY таблице): fillfactor = 70 (резерв под HOT-обновления неиндексированных attempts, out_of_order_deferrals, lease_token<sup>118</sup>), autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_threshold = 200, autovacuum_vacuum_cost_limit = 2000, autovacuum_vacuum_cost_delay = '2ms' и PG 19 autovacuum_parallel_workers = 2<sup>15</sup>; (3) парциальные индексы строго по активным строкам (WHERE state = 'pending', WHERE state = 'leased'), так что завершённые acked записи покидают рабочие B-tree<sup>118</sup>; (4) при всплеске bloat \> 40% на активной суточной партиции — онлайн PG 19 REPACK (CONCURRENTLY) integration.deliveries_y2026m11d30 (только по листовой партиции<sup>20</sup>).

### 4.3. Шов миграции на NATS JetStream / Kafka (Multi-DB флот N = 5 000 БД)

Переход с табличной доставки PG на внешний брокер включается per-account по телеметрии integration.consumer_diagnostics_v1() при устойчивых \> 200–500 events/s, отставании autovacuum или oldest_pending_age_ms \> 1 000 ms в течение 15 минут. Доменный код не меняется — подменяются только реализации EventRelay и EventConsumerPort:

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\Packages\Outbox\Contracts;\
> \
> use DateTimeImmutable;\
> \
> final readonly class DomainEventEnvelope\
> {\
> public function \_\_construct(\
> public string \$eventId, // UUIDv7 -\> Nats-Msg-Id / Kafka event_id header\
> public string \$eventType, // e.g. 'soc.post.published'\
> public string \$schemaVersion, // e.g. '1.0.0'\
> public string \$accountId, // acc\_\<hex\> binding check\
> public ?string \$companyId,\
> public string \$orderingKey, // entity_id \| company_id\
> public int \$orderingSeq,\
> public string \$traceparent,\
> public DateTimeImmutable \$occurredAt,\
> /\*\* @var array\<string, mixed\> \*/\
> public array \$payload,\
> ) {}\
> }\
> \
> interface EventPublisher\
> {\
> /\*\* Writes atomically to integration.carrier_outbox inside caller's DB transaction \*/\
> public function enqueueInTransaction(DomainEventEnvelope \$event): void;\
> }\
> \
> interface EventRelay\
> {\
> /\*\* Implemented by PgTableRelay (default) or NatsJetStreamRelay / KafkaRelay \*/\
> public function relayBatch(int \$limit = 200): int;\
> }\
> \
> interface EventConsumerPort\
> {\
> /\*\* Implemented by PgFencedConsumer (default) or NatsJetStreamConsumer / KafkaConsumer \*/\
> public function pollAndDispatch(string \$consumerName, callable \$handler, int \$batchSize = 50): int;\
> }

Фрагмент AsyncAPI 3.0 спецификации контракта<sup>120</sup>:

> YAML
>
> asyncapi: '3.0.0'\
> info:\
> title: FlexCRM Domain Events Bus\
> version: '1.0.0'\
> channels:\
> socPostPublished:\
> address: 'flexcrm.v1.evt.soc.{accountHex}.post.published'\
> parameters:\
> accountHex:\
> description: 'Hex identifier matching public.tenant_binding.account_hex'\
> messages:\
> postPublished:\
> \$ref: '#/components/messages/SocPostPublished'\
> operations:\
> sendSocPostPublished:\
> action: send\
> channel:\
> \$ref: '#/channels/socPostPublished'\
> components:\
> messages:\
> SocPostPublished:\
> contentType: application/json\
> headers:\
> type: object\
> required: \[Nats-Msg-Id, X-FlexCrm-Account-Id, X-FlexCrm-Ordering-Key, X-FlexCrm-Ordering-Seq, traceparent\]\
> properties:\
> Nats-Msg-Id: { type: string, format: uuid }\
> X-FlexCrm-Account-Id: { type: string }\
> X-FlexCrm-Ordering-Key: { type: string }\
> X-FlexCrm-Ordering-Seq: { type: integer }\
> traceparent: { type: string }\
> payload:\
> type: object\
> required: \[post_id, company_id, kind, requires_ack, surface_kind\]

#### Топология брокера для 5 000 выделенных БД (acc\_\<hex\>)

Подключение Debezium WAL CDC к 5 000 выделенным БД отклонено из-за операционного взрыва replication slots и риска неконтролируемого накопления WAL (pg_repslot) при остановке любого коннектора<sup>59</sup>. Создание 1 JetStream stream на клиента (5 000 × R=3 = 15 000 Raft-групп) перегружает кластерный Raft meta-leader<sup>122</sup>, а в Kafka схема «1 топик на аккаунт и домен» (5 000 × 5 × 3 = 75 000 партиций) пробивает дефолтный лимит ядра Linux vm.max_map_count = 65 530 (2 map area на партицию = максимум 32 765 партиций без тюнинга ОС)<sup>61</sup>.

Целевая топология — NATS JetStream (v2.15.3+<sup>54</sup>) на 64 фиксированных детерминированных шардах. Издатели публикуют в иерархический субъект со стабильным первым токеном<sup>125</sup> длиной 7 токенов (строго \< 16, укладывается в стековый массив nats-server \[32\]string без heap-аллокаций<sup>126</sup>): flexcrm.v1.evt.\<domain\>.\<account_hex\>.\<event_subpath\> (пример: flexcrm.v1.evt.soc.a1b2c3.post.published). Серверное правило Subject Mapping (flexcrm.v1.evt.\*.\*.\> → flexcrm.v1.shard.{{partition(64, 2)}}.{{wildcard(1)}}.{{wildcard(2)}}.\>, где хвостовой \> переносится без изменений<sup>127</sup>) детерминированно хеширует 2-й токен \<account_hex\> через FNV-1a 32-bit в один из 64 неизменяемых бакетов 0..63<sup>6</sup>. В кластере живут всего **64 File-Storage R=3 стрима** (FLEXCRM_EVT_S00..FLEXCRM_EVT_S63, 192 Raft-реплики) с явными лимитами --max-bytes 20G --max-age 7d --dupe-window 2m (Nats-Msg-Id = event_id)<sup>54</sup>. По оценке Synadia (несколько сотен байт на индексированный субъект; ~3–4 GB на 10M субъектов<sup>122</sup>), 5 000 аккаунтов × 40 типов событий = 200 000 субъектов займут ~70 MB RAM. Крупные Enterprise-аккаунты (\> 500 eps) изолируются в собственный NATS Account / отдельный stream серверным правилом без правок кода<sup>125</sup>. Межтенантные утечки блокируются двумя слоями: NATS JWT-правами на доменные префиксы<sup>126</sup> и обязательным AccountBindingGuard на стороне консьюмера (X-FlexCrm-Account-Id === public.tenant_binding до старта TX). Для долгоживущих TCP-подключений к NATS в PHP-стеке (php-fpm не подходит для персистентных сокетов<sup>130</sup>) используются CLI-воркеры под Supervisor (basis-company/nats<sup>130</sup>) либо тонкий Go-сайдкар-ингестер, пишущий в локальный integration.carrier_inbox нужной tenant-БД. Альтернативный вариант **Apache Kafka (KRaft 4.4+)**<sup>54</sup> использует 12 доменных топиков по 64 партиции (768 партиций суммарно, partition_key = \<account_hex\>:\<ordering_key\>) и выбирается при наличии у заказчика корпоративного Kafka Data Lake<sup>132</sup>.

Zero-loss cutover per tenant выполняется за 5 шагов: (1) включение DualPublishRelay (параллельная запись в integration.events/deliveries и NATS с Nats-Msg-Id = event_id); (2) запуск NATS-консьюмера в shadow-режиме с дедупликацией через общий integration.carrier_inbox; (3) 24-часовая сверка COUNT(DISTINCT event_id) с нулевым расхождением; (4) переключение relay_transport = 'nats_only' и дренаж pending/leased в integration.deliveries до нуля; (5) сохранение carrier_outbox (ACID-атомарность) и carrier_inbox (идемпотентность) в PG при отключении integration.deliveries.

## 5. Блок 4: Иммутабельный Compliance Audit Log (audit.sys_audit_log) на PostgreSQL 19

### 5.1. Схема, роли индексов (B-tree vs BRIN) и устранение Snapshot Visibility Gap

Таблица audit.sys_audit_log (DB-11) партиционируется по RANGE (created_at) (помесячно) и содержит поля id uuid DEFAULT uuidv7(), seq bigint GENERATED ALWAYS AS IDENTITY, created_at timestamptz(6) DEFAULT clock_timestamp(), tx_id xid8 DEFAULT pg_current_xact_id(), company_id uuid, actor_json jsonb, action, entity_type, entity_id, before_diff, after_diff, operation_id, traceparent, redaction_version, leaf_hash bytea, pii_diff_ciphertext bytea и pii_subject_key_id uuid.

Любой PRIMARY KEY или UNIQUE на партиционированной таблице в PG обязан включать ключ партиционирования created_at<sup>116</sup>. Выбор индекса требует точного понимания ограничений BRIN: по опубликованному бенчмарку на 1M строк BRIN minmax занял лишь 520 KB и ускорил диапазонную выборку с 1 330 ms (parallel seq scan) до 8.5 ms<sup>134</sup>, а по расчётной оценке для 50 000 000 строк (~650 B/строка с LZ4 TOAST, 12 строк на 8 KB страницу, ~31.8 GB heap) BRIN(created_at, seq) с pages_per_range = 32 занимает ~6.0 MB против ~1 907 MB у B-tree (~320× компактнее). Однако **BRIN является lossy-индексом без упорядоченного сканирования (amcanorder = false)**: он обслуживает только Bitmap Heap Scan + Recheck и не способен отдать ORDER BY created_at DESC, seq DESC LIMIT 50 без сортировки<sup>135</sup>. Поэтому на audit.sys_audit_log комбинируются два индекса: B-tree PRIMARY KEY (created_at, seq) (мгновенная UI keyset-пагинация GET /api/v1/audit/events и уникальность) и BRIN (created_at, seq) + BRIN (tx_id) с pages_per_range = 32, autosummarize = on<sup>135</sup> (аналитические диапазоны и верификация). Для строго append-only вставки корреляция pg_stats.correlation ≈ 1.0, поэтому достаточен minmax_ops; при появлении исторических импортов применяется minmax_multi_ops<sup>134</sup>.

#### Zero-Gap SIEM Streaming через xid8 + pg_snapshot_xmin()

Курсор polling по (created_at, seq) подвержен **Snapshot Visibility Gap**: PostgreSQL присваивает seq и clock_timestamp() до коммита транзакции<sup>10</sup>. Если T1 (tx_id = 500, seq = 101) открыта 2 секунды, а T2 (tx_id = 501, seq = 102) коммитится мгновенно, поллер, читающий WHERE (created_at, seq) \> (:ts, :seq), прочтёт seq = 102, сдвинет курсор вперёд и **навсегда пропустит seq = 101**<sup>10</sup>.

Для гарантированного zero-gap экспорта (SIEM и AuditMerkleSealer) каждая запись фиксирует 64-битный top-level ID транзакции tx_id xid8 NOT NULL DEFAULT pg_current_xact_id()<sup>108</sup>, а чтение идёт строго ниже минимального активного XID текущего снапшота pg_snapshot_xmin(pg_current_snapshot())<sup>10</sup>:

> SQL
>
> SELECT id, seq, created_at, tx_id, company_id, actor_json, action,\
> entity_type, entity_id, before_diff, after_diff, operation_id,\
> traceparent, redaction_version, leaf_hash\
> FROM audit.sys_audit_log\
> WHERE (\
> (tx_id = \$1::xid8 AND seq \> \$2::bigint)\
> OR (tx_id \> \$1::xid8)\
> )\
> AND tx_id \< pg_snapshot_xmin(pg_current_snapshot())\
> ORDER BY tx_id ASC, seq ASC\
> LIMIT 1000;

Поскольку любая «зависшая» write-транзакция удерживает pg_snapshot_xmin от продвижения<sup>10</sup>, для всех runtime-ролей принудительно выставляются idle_in_transaction_session_timeout = '15s' и transaction_timeout = '30s'<sup>137</sup>, включаются Long-Running Transaction Alerts Laravel 13.44+<sup>23</sup>, а межклеточная запись аудита идёт коротким Wire RPC POST /internal/v1/comms/append_audit_record (\< 50 ms).

### 5.2. Партиционирование, DETACH PARTITION CONCURRENTLY и холодный S3-архив

Выбрана **месячная гранулярность** RANGE (created_at) (12–60 партиций на горизонте audit.retention_days 90 / 365 / 1825 дней), избегающая перегрузки Lock Manager тысячами дневных партиций<sup>117</sup>. **Наличие DEFAULT-партиции категорически запрещено**, поскольку PostgreSQL запрещает выполнять ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY на таблице с DEFAULT-партицией<sup>8</sup>. Вместо неё maintenance-воркер audit_maint превентивно держит запас \>= 3 будущих месячных партиций (критический алерт при \< 2). Привилегии на дочерние партиции роли audit_runtime не выдаются<sup>117</sup>.

Безопасный цикл архивирования и удаления истёкшей партиции:

1.  Проверка в audit.sys_audit_merkle_seals, что все строки партиции закрыты финальным Merkle-силом.

2.  Выполнение **строго вне транзакционного блока**<sup>8</sup>: ALTER TABLE audit.sys_audit_log DETACH PARTITION audit.sys_audit_log_y2026m01 CONCURRENTLY; (удерживает на родителе только SHARE UPDATE EXCLUSIVE — ноль блокировок живых INSERT/SELECT; при обрыве сессии завершается через ... FINALIZE<sup>8</sup>).

3.  Потоковый экспорт отсоединённой таблицы через PG 19 **COPY (SELECT \* FROM audit.sys_audit_log_y2026m01 ORDER BY tx_id ASC, seq ASC) TO STDOUT WITH (FORMAT json)** (JSONL без дефектов экранирования row_to_json<sup>21</sup>; при корпоративной необходимости BI-запросов параллельно конвертируется в Parquet на воркере экспорта) с потоковым zstd-сжатием и расчётом SHA-256.

4.  Загрузка в версионированный S3-бакет с **S3 Object Lock (COMPLIANCE mode)** и датой удержания по тарифу/регуляторике<sup>65</sup>.

5.  Запись метаданных (partition_name, row_count, final_seal_seq, s3_uri, sha256_zstd_jsonl, ed25519_signature) в audit.sys_audit_archive_manifest и сверка HeadObject checksum.

6.  Мгновенный DROP TABLE audit.sys_audit_log_y2026m01; (после завершения DETACH CONCURRENTLY удаление является метаданной операцией без dead tuples, VACUUM и WAL-шторма<sup>116</sup>).

### 5.3. Tamper-Evidence без глобального write bottleneck (RFC 6962 Merkle-Tree Sealing)

Наивный глобальный hash-chain (prev_hash = SELECT hash FROM sys_audit_log ORDER BY seq DESC LIMIT 1) вынуждает сериализовать все вставки в таблицу через эксклюзивную блокировку хвостовой строки (убивая пропускную способность PG<sup>10</sup>), либо допускает ветвление цепочки при конкурентных MVCC-коммитах.

Решение полностью развязывает высококонкурентную запись и криптографическое опечатывание:

1.  **Параллельный Write Path (0 блокировок):** при вставке вычисляется самодостаточный хеш листа с префиксом domain separation 0x00 (RFC 6962<sup>11</sup>) над RFC 8785 JCS-канонизацией неизменяемых полей<sup>145</sup>: \`leaf_hash = SHA-256(0x00 \|

\| JCS({id, seq, created_at, company_id, actor_json, action, entity_type, entity_id, before_diff, after_diff, operation_id, redaction_version, pii_diff_ciphertext_b64})). 2. \*\*Асинхронный AuditMerkleSealer(каждые 60 s или 10 000 строк строго нижеpg_snapshot_xmin):\*\* строит бинарное Merkle-дерево по RFC 6962, где внутренний узел равен SHA-256(0x01 \|

\| left \| \| right)(префиксы0x00/0x01закрывают second-preimage атаку подмены листа внутренним узлом \[cite: 12, 70, 146\]), а одинокий нечётный узел поднимается без дублирования (исключая Bitcoin-уязвимостьH(x\|\|x)\[cite: 12\]). Затем вычисляется цепной хеш печатейchain_hash = SHA-256(prev_chain_hash \| \| merkle_root \| \| tx_id_min \| \| tx_id_max \| \| seq_min \| \| seq_max \| \| leaf_count), контрольная точка подписывается ключом \*\*Ed25519\*\* из внешнего KMS/HSM \[cite: 147, 148\], сохраняется в audit.sys_audit_merkle_sealsи \*\*якорится во внешний Control Plane Transparency Log / WORM S3\*\* (что детектирует даже компрометацию DBA tenant-БД \[cite: 65, 147\]). Для батча10 000строк высота дерева составляет14, а размер inclusion proof — всего 448 B + 64 BEd25519 (для1 000 000строк —640 B + 64 B). 3. \*\*Защита от мутаций в БД:\*\* REVOKE UPDATE, DELETE, TRUNCATE ON audit.sys_audit_log FROM audit_runtime, PUBLIC;+ триггерыBEFORE UPDATE OR DELETEиBEFORE TRUNCATEсRAISE EXCEPTION ... USING ERRCODE = '42501'\`.

### 5.4. Разрешение конфликта GDPR (Art. 17) / 152-ФЗ vs Audit Retention

Правовой контур на ноябрь 2026 года задаёт жёсткие рамки в обеих юрисдикциях. По 152-ФЗ: с 1 июля 2025 действует усиленная ч. 5 ст. 18 (ФЗ № 23-ФЗ) — первичный сбор и запись ПДн граждан РФ строго в БД на территории РФ<sup>149</sup>; ст. 21 устанавливает сроки уничтожения (7 рабочих дней при недостоверности/неправомерности по требованию субъекта, 10 рабочих дней при выявлении нарушения или требовании прекращения обработки, 30 дней при достижении цели/отзыве согласия, либо блокировка и уничтожение до 6 месяцев)<sup>73</sup>; Приказ РКН № 179 обязывает хранить Акт об уничтожении ПДн и выгрузку из журнала **3 года**<sup>73</sup>; Приказ РКН № 140 (с 1 сентября 2025) запрещает совместное хранение исходных и обезличенных данных<sup>153</sup>. В ЕС EDPB (Guidelines 02/2025 и отчёт CEF 2025) и NIST SP 800-88 Rev. 2 указывают, что crypto-shredding применим для удаления (включая бэкапы) только при полном уничтожении всех копий ключа (включая escrow/реплики/память), причём юридическая квалификация остаётся за контролёром, а обратимая псевдонимизация с сохранённой таблицей соответствия не признаётся удалением<sup>71</sup>.

Для FlexCRM утверждена **3-слойная комбинация**:

1.  **Слой 1 (Дефолт для всех тиров — Zero-PII + Strict Allowlist AuditRedactor):** сырые ПДн (ФИО, email, телефоны, паспорта, тексты постов, сырые IP/User-Agent) **не пишутся в audit.sys_audit_log** — все ПДн локализованы в мастер-таблицах субъекта<sup>157</sup>. actor_json содержит только непрозрачный identity_id, principal_type, active_role_id, impersonator_id и необратимые HMAC-хеши (ip_hash, user_agent_hash, с ротируемой солью по политике хранения), а в before_diff/after_diff поля вне белого списка заменяются маркером {"changed": true, "redacted": "pii_v1"} (redaction_version). После физического стирания субъекта в Identity/CRM UUID в логе утрачивает связь с физическим лицом.

2.  **Слой 2 (Enterprise Opt-In — Per-Subject Crypto-Shredding):** для регулируемых клиентов, которым необходимы полные diff ПДн-полей, чувствительный фрагмент шифруется ключом субъекта DEK_subject (KMS/HSM вне бэкапов БД) в pii_diff_ciphertext bytea. leaf_hash вычисляется по шифротексту<sup>72</sup>. Уничтожение DEK_subject при erasure делает все копии (БД, реплики, WORM S3) математически невосстановимыми без поломки Merkle-цепочки<sup>72</sup>.

3.  **Слой 3 (Правовое основание + Сертификаты Приказа РКН № 179):** сами факты безопасности и комплаенса (изменение ролей, подписание requires_ack, экспорт) удерживаются на основании GDPR Art. 17(3)(b)/(e) и п. 2, 5, 7 ч. 1 ст. 6 152-ФЗ<sup>155</sup>; каждый акт erasure фиксируется в audit.sys_erasure_certificates (без удалённых ПДн, ретенция \>= 3 лет<sup>73</sup>).

## 6. Блок 5: Движок уведомлений, Дайджесты и Crash-Safe Laravel Reverb Fan-Out

### 6.1. Модель уведомлений, предпочтения, коалесцирование и антишторм

Движок поддерживает каналы in_app, realtime_ws, email, mobile_push, webhook и делит уведомления на 3 класса срочности (адаптировано из UX-модели приоритизации внимания<sup>47</sup>): mandatory_immediate (is_mandatory_immediate = true — объявления requires_ack, алерты безопасности/отзыва ролей, HITL ConfirmationGate: безусловно обходят digest_mode и quiet_hours_json, отключить через PUT /api/v1/notifications/preferences невозможно); direct_action (@mentions, назначения задач/лидов: мгновенно в in_app/realtime_ws, для email/mobile_push уважают quiet_hours_json в IANA timezone пользователя с отложкой до quiet_end_utc); ambient_digest (посты групп, отслеживаемые комментарии, реакции: подчиняются digest_mode = instant \| hourly \| daily \| off).

Группировка однотипных событий (например, 15 комментариев в задаче → 1 обновляемое уведомление со счётчиком) реализуется паттерном batch-on-write<sup>45</sup> через парциальный уникальный индекс uq_ntf_notifications_unread_coalesce ON audit.ntf_notifications (recipient_id, coalescing_key) WHERE read_at IS NULL AND coalescing_key IS NOT NULL:

> SQL
>
> INSERT INTO audit.ntf_notifications (\
> source_event_id, latest_source_event_id, recipient_id, company_id,\
> category, urgency, is_mandatory_immediate, coalescing_key, item_count, payload_json\
> ) VALUES (\$1, \$1, \$2, \$3, \$4, \$5, false, \$6, 1, \$7)\
> ON CONFLICT (recipient_id, coalescing_key)\
> WHERE read_at IS NULL AND coalescing_key IS NOT NULL\
> DO UPDATE SET\
> item_count = audit.ntf_notifications.item_count + 1,\
> latest_source_event_id = EXCLUDED.source_event_id,\
> payload_json = jsonb_set(\
> audit.ntf_notifications.payload_json,\
> '{recent_actors}',\
> (COALESCE(audit.ntf_notifications.payload_json-\>'recent_actors', '\[\]'::jsonb) \|\| (EXCLUDED.payload_json-\>'actor'))\
> ),\
> updated_at = clock_timestamp();

Для is_mandatory_immediate = true действует ограничение CHECK (NOT is_mandatory_immediate OR coalescing_key IS NULL), гарантирующее, что критичные уведомления никогда не схлопываются. Планировщик DigestFlushWorker реализует batch-on-read по локальному времени пользователя строго по WHERE read_at IS NULL AND emailed_at IS NULL AND NOT is_mandatory_immediate (подавление уже прочитанного в in_app<sup>44</sup>) и рендерит дайджест по 3 уровням (1–3 элемента полностью, 4–10 заголовками, 11+ — топ-5 по приоритету и «+N обновлений»<sup>45</sup>). Против notification storm при массовых импортах работает Redis sliding-window лимитер<sup>49</sup> per (account_id, source_module) и per (recipient_id, category): при превышении 20 однотипных событий за 10 s или заголовке X-Bulk-Operation: true движок переключается на сводный батч без флуда в Reverb и SMTP.

### 6.2. Доказательство Crash-Safe Reverb Fan-Out и UNIQUE(source_event_id, recipient_id)

Наличие ошибочного UNIQUE(source_event_id) на ntf_realtime_delivery_intents или ntf_notifications фатально при fan-out: для события E1 на 500 сотрудников вставка 1-го получателя проходит, а строки 2..500 отбрасываются с 23505 (или ON CONFLICT DO NOTHING) — **499 сотрудников теряют уведомление**.

С композитным **UNIQUE(source_event_id, recipient_id)** и pre-ACK транзакцией (0 сетевого I/O внутри DB::transaction(), инвариант I-4) доставка выдерживает любой сбой:

1.  **Pre-ACK Tx1:** FencedConsumer в одной ACID-транзакции вставляет строки в audit.ntf_notifications (ON CONFLICT (source_event_id, recipient_id) DO NOTHING), вставляет намерения в audit.ntf_realtime_delivery_intents (ON CONFLICT (source_event_id, recipient_id) DO NOTHING) и вызывает integration.ackdelivery(...). При падении до COMMIT откатывается всё и доставка перехватывается другим воркером по истечении лиза.

2.  **Сбой Reverb на 250-м получателе из 500:** первые 2 HTTP-чанка (получатели 1..200) уже в completed; чанк 201..300, оставшийся в submitting при HTTP 502 / падении воркера, по истечении лиза уходит в uncertain и безопасно переотправляется (WebSocket-клиент дедуплицирует по source_event_id); чанки 301..500 остаются в pending и дорабатываются живым IntentWorker. Повторный запуск консьюмера для E1 создаёт 0 дублей благодаря UNIQUE(source_event_id, recipient_id).

#### Масштабирование Fan-Out на 10 000–50 000 сотрудников (SLO p95 \< 2 s на 10k)

Протокол Pusher/Reverb ограничивает HTTP POST /apps/{app_id}/events лимитом **100 каналов за вызов**<sup>160</sup> и **10 KB на payload**<sup>163</sup> (в DDL закреплён жёсткий CHECK (octet_length(payload_json::text) \<= 8192), передаётся тонкий DTO без тела поста<sup>164</sup>). Расчётная оценка времени доставки (допущения модели: 12 ms на DB-батч из 500 строк, 12 ms на HTTP POST к локальному Reverb на 100 каналов, параллельные волны ceil(tasks / 4) на 4 воркерах, без учёта деградации Redis Pub/Sub):

| **Аудитория N** | **Чистый per-user Reverb (1 воркер)** | **Чистый per-user Reverb (4 воркера)** | **Гибрид (выбран): Channel-Level Broadcast (1 HTTP) + Async Batched Inbox (4 воркера)** |
|----|----|----|----|
| 500 | 72 ms (1 DB + 5 HTTP) | 36 ms (1 DB + 2 волны HTTP) | **30–80 ms** WS push + 12 ms inbox |
| 5 000 | 720 ms (10 DB + 50 HTTP) | 192 ms (3 DB + 13 HTTP волн) | **30–80 ms** WS push + 36 ms inbox |
| **10 000 (SLO \< 2 s)** | 1 440 ms (20 DB + 100 HTTP — без запаса к SLO) | 360 ms (5 DB + 25 HTTP волн) | **30–80 ms** WS push + 60 ms inbox |
| **50 000** | 7 200 ms (**нарушение SLO**, 500 HTTP) | 1 800 ms (на грани SLO, перегрузка Redis Pub/Sub) | **30–80 ms** WS push + 300 ms inbox |

В гибридной схеме для общекорпоративных, отделовых и групповых объявлений создаётся 1 intent с delivery_mode = 'channel_broadcast' и recipient_id = scope_target_uuid на приватный канал private-acc.{acc}.company.{cid} (или .dept.{dept_id} / .group.{gid}): **1 HTTP-вызов** к Reverb (:8081) доставляет баннер requires_ack всем онлайн-сотрудникам за \< 100 ms. Параллельно воркеры нарезают аудиторию батчами soc.fanout_batch_size = 500 для записи ntf_notifications. Персональные каналы private-acc.{acc}.user.{uid} (delivery_mode = 'user_private') используются для личных упоминаний, HITL, напоминаний и обновлений бейджа непрочитанного (чанками до 100 каналов на вызов).

Production-эксплуатация Laravel Reverb (:8081) требует обязательной установки ext-uv (дефолтный ReactPHP stream_select ограничен 1 024 дескрипторами<sup>166</sup>), ulimit -n / Supervisor minfds = 65536<sup>166</sup>, выделенного Redis DB index/инстанса под REVERB_SCALING_ENABLED=true (отдельно от cache/queue<sup>167</sup>) и явного параметра 'scheme' =\> 'tls' без префикса tls:// в host (иначе RedisPubSubProvider молча не подписывается<sup>169</sup>).

### 6.3. Безопасность Reverb, отзыв прав и восстановление после сбоя

REVERB_APP_SECRET изолирован строго в apps/comms-social; другие клетки диспатчат уведомления только через Outbox или Wire RPC POST /internal/v1/comms/dispatch_notification_batch (JCS jcs-sha256-v1:, pg_try_advisory_xact_lock → 409, FlexCrm-Deadline-Remaining-Ms). Эндпоинт POST /api/v1/realtime/auth в Tx0 проверяет JWT, account_id, company_id, active_role_id и членство в группе/отделе, а клиент проходит pusher:signin для привязки сокета к user_id<sup>170</sup>. При событиях access.acl_revoked, identity.membership.revoked, org.department.member_removed или access.active_role.switched консьюмер вызывает поддерживаемый Laravel Reverb метод **POST /apps/{app_id}/users/{user_id}/terminate_connections** (UsersTerminateController<sup>162</sup>), разрывая активные сокеты пользователя за \< 5 s (внутри \<= 60 s SLO) и принуждая клиент к повторной авторизации с новой ролью.

HTTP-клиент IntentWorker защищён Circuit Breaker (Open после 5 подряд 5xx/таймаутов, Half-Open проба через 15 s<sup>5</sup>); устаревшие WS-интенты старше 5 минут закрываются статусом expired_stale без потери долговечной записи в ntf_notifications. Клиенты Echo переподключаются с jittered exponential backoff (1s..30s, 0–50% jitter<sup>48</sup>) и на reconnected запрашивают GET /api/v1/notifications?unread_only=true&after_id=:last_seen_id для ресинхронизации бейджа и пропущенных requires_ack.

## 7. Блок 6: Upstream-контракт SocKit vs Fallback и Протокол верификации

### 7.1. Спецификация 4 продуктово-нейтральных upstream-PR в axiomasoft/sockit

Ни один из предложенных PR не содержит упоминаний flexcrm или специфичных host-таблиц:

| **Proposed Upstream PR** | **Сигнатуры и компоненты (axiomasoft/sockit)** | **Точные SQL и поведенческие гарантии** |
|----|----|----|
| **PR \#1: Posts::readMany()** | Posts::readMany(ActorContext \$actor, array \$postIds): PostCollection + SurfaceAudiencePolicy::authorizeReadBatch(ActorContext \$actor, array \$surfaceRefs): array\<string, Decision\> | 1 запрос SELECT ... FROM \<schema\>.sck_posts WHERE id = ANY(\$1::uuid\[\]), 1 батч-вызов authorizeReadBatch() по уникальным surface_instance_id, 1 батч-запрос sck_reaction_counts. Запрещённые посты тихо отфильтровываются (0 утечек существования). Строго \<= 3 SQL-запроса для 1..100 ID. |
| **PR \#2: OutboxResourceGuard** | Регистрация Packman-слота sockit.outbox.resource_guard (OutboxResourceGuardInterface::acquireBatchBudget(string \$panel, int \$requested): BatchBudget) | Ограничивает батч, память и lease TTL OutboxRelay на уровне хоста без патча ядра; сохраняет fail-closed ActionAuthorizer для 'sockit.events.deliver' строго под ContextProvenance::Worker + ActorKind::Service\|System. |
| **PR \#3: Posts::erase() & SubjectEraser (P9)** | Posts::erase(ActorContext \$actor, string \$postId, ErasureReason \$reason): ErasureResult + SubjectEraser::eraseSubject(ActorContext \$actor, string \$subjectId): SubjectErasureReport | DDL sck_posts: CHECK ((body IS NOT NULL) = (content_state = 'retained')). В 1 транзакции: UPDATE sck_posts SET body = NULL, content_state = 'erased', erased_at = clock_timestamp(); UPDATE sck_post_revisions SET body = NULL WHERE post_id = \$1 (**без перезаписи action**); INSERT ревизии 'erase'; INSERT в sck_tombstones; эмит EventEnvelope (\$event-\>eventType = 'sockit.post.erased', \$event-\>payload\['post'\] = ResourceRef, 36-char UUIDv7). SubjectEraser зачищает/обезличивает следы субъекта в sck_posts, sck_post_revisions, sck_reactions, sck_group_members, sck_receipts. |
| **PR \#4: Non-public PG Schema** | Флаг --schema=\<name\> в sockit:make-panel и sockit:panel:migrations + PanelModel::schema(): string | Валидация имени схемы ^\[a-z\_\]\[a-z0-9\_\]\*\$; генерация всех 10 таблиц sck\_\*, индексов и ограничений строго в \<schema\>.sck\_\*; квалификация запросов префиксом \<schema\>.. Закрывает гейты S21 и V1. |

### 7.2. Матрица паритета Infrastructure/ChatomFeed/

| **Подсистема CompanyFeed** | **Infrastructure/SocKit/** | **Infrastructure/ChatomFeed/ (Fallback)** | **Гарантия переключения** |
|----|----|----|----|
| Поверхности (company/dept/group.feed) | sck_surface_instances + sck_groups | Каналы Chatom (announcement / forum через PluginRegistrar::channelType()) + привязка в social.feed_backend_bindings (0 кросс-схемных FK) | REST/OpenAPI/MCP оперируют только каноническими UUIDv7 |
| Посты, правки, реакции | sck_posts, sck_post_revisions, sck_reactions, sck_reaction_counts | Сообщения и реакции Chatom + social.feed_post_meta | Идентичный FeedPostRecord DTO |
| Дискуссии (комментарии) | social.feed_post_discussions(post_id, chatom_channel_id) | social.feed_post_discussions(post_id, chatom_channel_id) | 100% паритет эндпоинтов и ACL |
| requires_ack, pinned_until, «Моя лента», FTS | Host-таблицы в social | **Те же** host-таблицы в social | 0 миграции host-таблиц при переключении |
| Анонимные опросы (#5) | Host PollService (feed_polls, feed_poll_participation, feed_poll_ballots, feed_poll_ephemeral_keys) | **Тот же** host PollService (chatom-poll НЕ используется для \#5) | Безусловный паритет Safety \#5 |

### 7.3. Обязательная матрица Security / Resilience / Negative тестов (Phase 06 Sign-Off)

| **ID** | **Инвариант** | **Сценарий проверки** | **Критерий приёмки (Pass)** |
|----|----|----|----|
| **T-01** | **Safety \#5 (Anonymity & k-Threshold)** | Анонимный опрос (k_anonymity_min = 5). 4 голоса → запрос REST/MCP от обычного юзера и **админа компании**; 5-й голос → повторный запрос + инспекция integration.events, Reverb-фреймов и audit.sys_audit_log. | При \< 5: results_suppressed === true, options\[\*\].vote_count === null даже для админа. При \>= 5: 0 совпадений voter_id в REST, MCP, Outbox, Reverb и 0 связок (actor, option_id) в audit.sys_audit_log. |
| **T-02** | **Safety \#5 (Re-vote & Key Shred)** | Анонимный опрос с allow_vote_change = true: смена голоса до closes_at, затем закрытие через WakeupDriver. | Итог учитывает только новый выбор; после закрытия feed_poll_ephemeral_keys.ciphertext IS NULL, feed_poll_ballots.ballot_token_hash IS NULL, ballot_id имеет UUID version = 4; прямой INSERT в feed_poll_public_votes падает с 23514. |
| **T-03** | **Safety \#6 (Governance CHECK)** | REST POST /api/v1/feed/posts с kind='post', requires_ack=true + прямой SQL INSERT с kind='poll', requires_ack=true под social_runtime. | REST → 422 RFC 9457 urn:flexcrm:problem:social:requires-ack-invalid-kind; SQL → SQLSTATE 23514. |
| **T-04** | **Safety \#7 (PCNTL Ack Race)** | 20 параллельных PCNTL-процессов бьют POST /api/v1/feed/posts/{id}/ack для одного (post_id, user_id). | 20 ответов 200 OK с идентичным acknowledged_at; ровно 1 строка в feed_announcements_ack, 1 событие soc.post.acknowledged, 1 запись в sys_audit_log. |
| **T-05** | **Safety \#8 (Timeline Isolation)** | Статический Deptrac + публикация поста/опроса + попытка INSERT INTO crm.crm_timeline под social_runtime. | Deptrac 0 нарушений; записей в crm.crm_timeline = 0; прямой SQL → 42501. |
| **T-06** | **Outbox Out-of-Order Deferral** | В integration.deliveries приходит ordering_seq = 2 раньше 1 для одного (consumer_name, ordering_key). 5 тиков FencedConsumer, затем приходит seq = 1. | На 5 тиках attempts === 0 (MAX_ATTEMPTS = 12 не расходуется), out_of_order_deferrals === 5; после прихода seq = 1 порядок применения строго 1 -\> 2. |
| **T-07** | **IntentWorker Crash → uncertain** | Запись carrier_intents в submitting с истёкшим lease_expires_at (симуляция OOM exit 134). Запуск reconciler. | Переход строго в state = 'uncertain' (никогда слепо в pending). |
| **T-08** | **Crash-Safe Reverb (250/500)** | Рассылка 500 персональных intents; мок Reverb отдаёт 502 с 250-го получателя. Восстановление Reverb + ретрай IntentWorker + повторная доставка события. | В ntf_notifications и ntf_realtime_delivery_intents ровно 500 строк (0 дублей за счёт UNIQUE(source_event_id, recipient_id)); все 500 доставлены. |
| **T-09** | **Audit Immutability (DB-11)** | UPDATE, DELETE, TRUNCATE на audit.sys_audit_log под audit_runtime; затем подмена 1 байта after_diff под суперюзером и запуск MerkleVerifier. | Все DML под audit_runtime → 42501; MerkleVerifier указывает точный повреждённый seq. |
| **T-10** | **Audit Zero-Gap Parallel TX** | TX-A (INSERT в sys_audit_log, удержание 3 s); параллельный COMMIT TX-B (INSERT). Поллинг SIEM до и после коммита TX-A. | До коммита TX-A поллер не перескакивает через TX-A (tx_id \< pg_snapshot_xmin()); после коммита выгружает обе строки строго по (tx_id, seq) с 0 пропусков. |
| **T-11** | **Non-Blocking DETACH CONCURRENTLY** | Под нагрузкой 200 INSERT/s в текущую партицию выполнить DETACH PARTITION ... CONCURRENTLY для архивной партиции. | 0 блокировок INSERT (wait_event_type != 'Lock'), время ожидания \<= 50 ms, мгновенный DROP TABLE. |
| **T-12** | **PG 19 FORCE RLS, FTS & Role Switch** | \(a\) Запросы под social_runtime/audit_runtime без SET LOCAL flexcrm.company_id; (b) EXPLAIN ANALYZE для social.search_feed_ids_v1(); (c) переключение active_role_id с admin на viewer. | \(a\) 0 строк; (b) в плане используется Bitmap Index Scan на idx_feed_stream_fts_gin (нет Seq Scan); (c) мгновенный 403 на audit.log.view/publish_company + разрыв WS через terminate_connections за \<= 5 s. |

## 8. Блок 7: Обязательные инженерные артефакты

### 8.1. Production-Ready PostgreSQL 19 SQL DDL (social, audit, integration)

Все host-таблицы используют DEFAULT uuidv7() (кроме анонимных бюллетеней с gen_random_uuid()), ENABLE + FORCE ROW LEVEL SECURITY с InitPlan-обёрткой (SELECT current_setting(...)) (по измерениям на PG 18.6<sup>171</sup>, обёртка снижает вычисление RLS без индекса с 921 ms до 39 ms на 1M строк и не добавляет накладных расходов при наличии индекса), 0 кросс-схемных SQL FK (V3) и 0 прикладных таблиц в public (V1, S21). Storage-параметры (fillfactor, autovacuum\_\*) заданы строго на листовых таблицах и дочерних партициях.

> SQL
>
> -- =============================================================================\
> -- PREREQUISITES & ROLES (Provisioned non-superuser roles; NO SUPERUSER at runtime)\
> -- Roles expected:\
> -- social_runtime (NOBYPASSRLS), social_search_definer (NOLOGIN, BYPASSRLS - search_feed_ids_v1 ONLY),\
> -- audit_runtime (NOBYPASSRLS), audit_maint (NOBYPASSRLS), integration_owner (NOBYPASSRLS)\
> -- =============================================================================\
> CREATE SCHEMA IF NOT EXISTS social;\
> CREATE SCHEMA IF NOT EXISTS audit;\
> CREATE SCHEMA IF NOT EXISTS integration;\
> \
> -- Verify PG 19 LZ4 TOAST default for JSONB diffs (set explicitly at DB/cluster level):\
> -- ALTER DATABASE current_db SET default_toast_compression = 'lz4';\
> \
> -- =============================================================================\
> -- SCHEMA: social (CompanyFeed host tables; alongside 10 SocKit sck\_\* tables)\
> -- =============================================================================\
> \
> CREATE TABLE social.feed_post_meta (\
> post_id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NULL, -- NULL = account-wide holding announcement\
> surface_kind text NOT NULL CHECK (surface_kind IN ('company.feed', 'dept.feed', 'group.feed')),\
> surface_target_id uuid NOT NULL,\
> group_id uuid NULL,\
> dept_path ltree NULL,\
> kind text NOT NULL CHECK (kind IN ('post', 'announcement', 'poll')),\
> requires_ack boolean NOT NULL DEFAULT false,\
> applicable_to_new_hires boolean NOT NULL DEFAULT false,\
> ack_deadline_at timestamptz(6) NULL,\
> ack_valid_until timestamptz(6) NULL,\
> reminder_schedule_hours smallint\[\] NOT NULL DEFAULT '{24,72,168}',\
> pinned_until timestamptz(6) NULL,\
> author_id uuid NOT NULL,\
> published_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> -- Safety \#6: Mandatory Governance CHECK\
> CONSTRAINT chk_feed_post_meta_requires_ack CHECK (NOT requires_ack OR kind = 'announcement'),\
> CONSTRAINT chk_feed_post_meta_surface_group CHECK ((surface_kind = 'group.feed') = (group_id IS NOT NULL)),\
> CONSTRAINT chk_feed_post_meta_surface_dept CHECK ((surface_kind = 'dept.feed') = (dept_path IS NOT NULL))\
> );\
> \
> CREATE INDEX idx_feed_post_meta_company_pub ON social.feed_post_meta (company_id, published_at DESC, post_id DESC);\
> CREATE INDEX idx_feed_post_meta_pinned ON social.feed_post_meta (company_id, pinned_until ASC)\
> WHERE pinned_until IS NOT NULL;\
> \
> CREATE TABLE social.feed_backend_bindings (\
> entity_kind text NOT NULL CHECK (entity_kind IN ('post', 'group', 'surface')),\
> canonical_id uuid NOT NULL,\
> company_id uuid NULL,\
> driver text NOT NULL CHECK (driver IN ('sockit', 'chatom_feed')),\
> external_id text NOT NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> PRIMARY KEY (entity_kind, canonical_id, driver),\
> UNIQUE (entity_kind, driver, external_id)\
> );\
> \
> -- Hybrid Materialized Surface Index for cross-surface "My Feed" & ACL-safe FTS\
> CREATE TABLE social.feed_stream_entries (\
> post_id uuid PRIMARY KEY REFERENCES social.feed_post_meta(post_id) ON DELETE CASCADE,\
> company_id uuid NULL,\
> surface_kind text NOT NULL,\
> group_id uuid NULL,\
> dept_path ltree NULL,\
> kind text NOT NULL,\
> requires_ack boolean NOT NULL DEFAULT false,\
> pinned_until timestamptz(6) NULL,\
> author_id uuid NOT NULL,\
> title text NOT NULL,\
> body_plain text NULL, -- NULL on GDPR/152-FZ erasure\
> is_erased boolean NOT NULL DEFAULT false,\
> published_at timestamptz(6) NOT NULL,\
> search_vector tsvector GENERATED ALWAYS AS (\
> setweight(to_tsvector('russian', COALESCE(title, '')), 'A') \|\|\
> setweight(to_tsvector('simple', COALESCE(title, '')), 'A') \|\|\
> setweight(to_tsvector('russian', COALESCE(body_plain, '')), 'B')\
> ) STORED\
> );\
> \
> CREATE INDEX idx_feed_stream_myfeed_keyset ON social.feed_stream_entries (company_id, published_at DESC, post_id DESC)\
> WHERE NOT is_erased;\
> CREATE INDEX idx_feed_stream_group_keyset ON social.feed_stream_entries (group_id, published_at DESC, post_id DESC)\
> WHERE group_id IS NOT NULL AND NOT is_erased;\
> CREATE INDEX idx_feed_stream_dept_gist ON social.feed_stream_entries USING gist (dept_path)\
> WHERE dept_path IS NOT NULL AND NOT is_erased;\
> CREATE INDEX idx_feed_stream_fts_gin ON social.feed_stream_entries USING gin (search_vector);\
> CREATE INDEX idx_feed_stream_title_trgm ON social.feed_stream_entries USING gin (title gin_trgm_ops);\
> \
> -- Narrow SECURITY DEFINER search helper (owned by NOLOGIN BYPASSRLS role social_search_definer)\
> -- Enables GIN FTS/trgm pushdown under FORCE RLS while returning ONLY authorized post_id\[\]\
> CREATE OR REPLACE FUNCTION social.search_feed_ids_v1(\
> p_query text,\
> p_dept_paths ltree\[\],\
> p_group_ids uuid\[\],\
> p_limit integer DEFAULT 20\
> ) RETURNS TABLE (post_id uuid, rank real)\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> STABLE\
> SET search_path = pg_catalog, social, pg_temp\
> AS \$\$\
> DECLARE\
> v_mode text := nullif(current_setting('flexcrm.company_mode', true), '');\
> v_company_id uuid := nullif(current_setting('flexcrm.company_id', true), '')::uuid;\
> v_tsq tsquery;\
> v_limit integer := GREATEST(1, LEAST(COALESCE(p_limit, 20), 100));\
> BEGIN\
> IF v_mode IS DISTINCT FROM 'holding_all' AND v_company_id IS NULL THEN\
> RETURN; -- Fail closed when tenant context is absent\
> END IF;\
> \
> v_tsq := websearch_to_tsquery('russian', COALESCE(p_query, ''));\
> \
> RETURN QUERY\
> SELECT e.post_id, ts_rank(e.search_vector, v_tsq, 2)::real AS rank\
> FROM social.feed_stream_entries e\
> WHERE NOT e.is_erased\
> AND (v_mode = 'holding_all' OR e.company_id IS NULL OR e.company_id = v_company_id)\
> AND (\
> e.surface_kind = 'company.feed'\
> OR (e.surface_kind = 'group.feed' AND e.group_id = ANY(COALESCE(p_group_ids, '{}'::uuid\[\])))\
> OR (e.surface_kind = 'dept.feed' AND e.dept_path @\> ANY(COALESCE(p_dept_paths, '{}'::ltree\[\])))\
> )\
> AND e.search_vector @@ v_tsq\
> ORDER BY rank DESC, e.published_at DESC\
> LIMIT v_limit;\
> END;\
> \$\$;\
> \
> REVOKE ALL ON FUNCTION social.search_feed_ids_v1(text, ltree\[\], uuid\[\], integer) FROM PUBLIC;\
> -- ALTER FUNCTION social.search_feed_ids_v1(text, ltree\[\], uuid\[\], integer) OWNER TO social_search_definer;\
> -- GRANT EXECUTE ON FUNCTION social.search_feed_ids_v1(text, ltree\[\], uuid\[\], integer) TO social_runtime;\
> \
> CREATE TABLE social.feed_post_mentions (\
> post_id uuid NOT NULL REFERENCES social.feed_post_meta(post_id) ON DELETE CASCADE,\
> mention_type text NOT NULL CHECK (mention_type IN ('user', 'department', 'group', 'all')),\
> target_id uuid NOT NULL,\
> company_id uuid NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> PRIMARY KEY (post_id, mention_type, target_id)\
> );\
> \
> CREATE INDEX idx_feed_post_mentions_target ON social.feed_post_mentions (mention_type, target_id, post_id);\
> \
> -- Safety \#7: Lazy Idempotent Ack table\
> CREATE TABLE social.feed_announcements_ack (\
> post_id uuid NOT NULL REFERENCES social.feed_post_meta(post_id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> company_id uuid NULL,\
> acknowledged_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> PRIMARY KEY (post_id, user_id)\
> );\
> \
> CREATE INDEX idx_feed_ack_user ON social.feed_announcements_ack (user_id, acknowledged_at DESC);\
> \
> -- Dynamic target audience snapshot + WakeupDriver reminder tracking\
> CREATE TABLE social.feed_announcement_targets (\
> post_id uuid NOT NULL REFERENCES social.feed_post_meta(post_id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> company_id uuid NULL,\
> status text NOT NULL DEFAULT 'pending'\
> CHECK (status IN ('pending', 'acknowledged', 'exempt_terminated', 'exempt_transferred')),\
> enrolled_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> acknowledged_at timestamptz(6) NULL,\
> exempted_at timestamptz(6) NULL,\
> reminder_count smallint NOT NULL DEFAULT 0,\
> last_reminded_at timestamptz(6) NULL,\
> next_reminder_at timestamptz(6) NULL,\
> PRIMARY KEY (post_id, user_id)\
> ) WITH (fillfactor = 80);\
> \
> CREATE INDEX idx_feed_ack_targets_user_pending ON social.feed_announcement_targets (user_id, post_id)\
> WHERE status = 'pending';\
> CREATE INDEX idx_feed_ack_targets_wakeup ON social.feed_announcement_targets (next_reminder_at ASC, post_id)\
> WHERE status = 'pending' AND next_reminder_at IS NOT NULL;\
> \
> -- 1:1 Bridge to Chatom discussion channel (NO cross-schema FK to comms.\* - Gate V3)\
> CREATE TABLE social.feed_post_discussions (\
> post_id uuid PRIMARY KEY REFERENCES social.feed_post_meta(post_id) ON DELETE CASCADE,\
> company_id uuid NULL,\
> chatom_channel_id uuid NOT NULL UNIQUE,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()\
> );\
> \
> -- Polls (Safety \#5: physical separation replaces preliminary single feed_poll_votes)\
> CREATE TABLE social.feed_polls (\
> poll_id uuid PRIMARY KEY DEFAULT uuidv7(),\
> post_id uuid NOT NULL UNIQUE REFERENCES social.feed_post_meta(post_id) ON DELETE CASCADE,\
> company_id uuid NULL,\
> question text NOT NULL,\
> is_anonymous boolean NOT NULL DEFAULT false,\
> allow_multiple boolean NOT NULL DEFAULT false,\
> allow_vote_change boolean NOT NULL DEFAULT false,\
> k_anonymity_min smallint NOT NULL DEFAULT 5 CHECK (k_anonymity_min \>= 3),\
> closes_at timestamptz(6) NULL,\
> closed_at timestamptz(6) NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()\
> );\
> \
> CREATE TABLE social.feed_poll_options (\
> option_id uuid PRIMARY KEY DEFAULT uuidv7(),\
> poll_id uuid NOT NULL REFERENCES social.feed_polls(poll_id) ON DELETE CASCADE,\
> company_id uuid NULL,\
> position smallint NOT NULL CHECK (position \>= 1 AND position \<= 20),\
> label text NOT NULL,\
> UNIQUE (poll_id, position)\
> );\
> \
> -- Participation ledger ONLY (NO option_id column! Timestamp quantized to 1 hour)\
> CREATE TABLE social.feed_poll_participation (\
> poll_id uuid NOT NULL REFERENCES social.feed_polls(poll_id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> company_id uuid NULL,\
> voted_bucket_at timestamptz(6) NOT NULL DEFAULT date_trunc('hour', clock_timestamp()),\
> PRIMARY KEY (poll_id, user_id)\
> );\
> \
> -- Anonymous ballots (NO user_id column! UUIDv4 PK prevents timestamp correlation!)\
> CREATE TABLE social.feed_poll_ballots (\
> ballot_id uuid PRIMARY KEY DEFAULT gen_random_uuid(),\
> poll_id uuid NOT NULL REFERENCES social.feed_polls(poll_id) ON DELETE CASCADE,\
> option_id uuid NOT NULL REFERENCES social.feed_poll_options(option_id) ON DELETE CASCADE,\
> company_id uuid NULL,\
> ballot_token_hash bytea NULL, -- HMAC-SHA256 iff allow_vote_change=true; NULLed at closes_at\
> cast_bucket_at timestamptz(6) NOT NULL DEFAULT date_trunc('hour', clock_timestamp())\
> );\
> \
> CREATE INDEX idx_feed_poll_ballots_tally ON social.feed_poll_ballots (poll_id, option_id);\
> CREATE UNIQUE INDEX uq_feed_poll_ballots_revote ON social.feed_poll_ballots (poll_id, ballot_token_hash, option_id)\
> WHERE ballot_token_hash IS NOT NULL;\
> \
> CREATE TABLE social.feed_poll_ephemeral_keys (\
> poll_id uuid PRIMARY KEY REFERENCES social.feed_polls(poll_id) ON DELETE CASCADE,\
> company_id uuid NULL,\
> ciphertext bytea NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> destroyed_at timestamptz(6) NULL,\
> CONSTRAINT chk_ephemeral_key_shred CHECK ((ciphertext IS NULL) = (destroyed_at IS NOT NULL))\
> );\
> \
> CREATE TABLE social.feed_poll_public_votes (\
> poll_id uuid NOT NULL REFERENCES social.feed_polls(poll_id) ON DELETE CASCADE,\
> option_id uuid NOT NULL REFERENCES social.feed_poll_options(option_id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> company_id uuid NULL,\
> voted_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> PRIMARY KEY (poll_id, option_id, user_id)\
> );\
> \
> CREATE OR REPLACE FUNCTION social.forbid_public_vote_on_anonymous_poll() RETURNS trigger\
> LANGUAGE plpgsql AS \$\$\
> DECLARE\
> v_is_anon boolean;\
> BEGIN\
> SELECT is_anonymous INTO v_is_anon FROM social.feed_polls WHERE poll_id = NEW.poll_id;\
> IF v_is_anon IS TRUE THEN\
> RAISE EXCEPTION 'Safety \#5 violation: public vote table forbidden for anonymous poll %', NEW.poll_id\
> USING ERRCODE = '23514';\
> END IF;\
> RETURN NEW;\
> END;\
> \$\$;\
> \
> CREATE TRIGGER trg_feed_poll_public_votes_guard\
> BEFORE INSERT OR UPDATE ON social.feed_poll_public_votes\
> FOR EACH ROW EXECUTE FUNCTION social.forbid_public_vote_on_anonymous_poll();\
> \
> -- Read-only event projection for Unified Activity Stream (Safety \#8 compliant; NO DEFAULT partition!)\
> CREATE TABLE social.activity_stream_entries (\
> id uuid NOT NULL DEFAULT uuidv7(),\
> occurred_at timestamptz(6) NOT NULL,\
> company_id uuid NULL,\
> source_domain text NOT NULL,\
> source_event_id uuid NOT NULL,\
> entity_type text NOT NULL,\
> entity_id text NOT NULL,\
> visibility_scope text NOT NULL CHECK (visibility_scope IN ('personal', 'company', 'department', 'group')),\
> recipient_user_id uuid NULL,\
> group_id uuid NULL,\
> dept_path ltree NULL,\
> summary_json jsonb NOT NULL,\
> revoked_at timestamptz(6) NULL,\
> PRIMARY KEY (occurred_at, id),\
> UNIQUE (occurred_at, source_event_id, visibility_scope, recipient_user_id) NULLS NOT DISTINCT\
> ) PARTITION BY RANGE (occurred_at);\
> \
> CREATE TABLE social.activity_stream_entries_y2026m11 PARTITION OF social.activity_stream_entries\
> FOR VALUES FROM ('2026-11-01 00:00:00+00') TO ('2026-12-01 00:00:00+00');\
> \
> -- =============================================================================\
> -- SCHEMA: audit (Immutable Compliance Audit Log + Merkle Seals + Notifications)\
> -- =============================================================================\
> \
> -- DB-11: Append-only partitioned compliance audit log (NO DEFAULT partition!)\
> CREATE TABLE audit.sys_audit_log (\
> id uuid NOT NULL DEFAULT uuidv7(),\
> seq bigint GENERATED ALWAYS AS IDENTITY,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> tx_id xid8 NOT NULL DEFAULT pg_current_xact_id(),\
> company_id uuid NULL,\
> actor_json jsonb NOT NULL,\
> action text NOT NULL,\
> entity_type text NOT NULL,\
> entity_id text NOT NULL,\
> before_diff jsonb NULL,\
> after_diff jsonb NULL,\
> operation_id text NOT NULL,\
> traceparent text NULL,\
> redaction_version smallint NOT NULL DEFAULT 1,\
> leaf_hash bytea NOT NULL CHECK (octet_length(leaf_hash) = 32),\
> pii_diff_ciphertext bytea NULL, -- Optional Layer 2 crypto-shredding\
> pii_subject_key_id uuid NULL,\
> PRIMARY KEY (created_at, seq),\
> UNIQUE (created_at, id)\
> ) PARTITION BY RANGE (created_at);\
> \
> CREATE INDEX idx_sys_audit_log_brin_ts_seq ON audit.sys_audit_log\
> USING brin (created_at, seq) WITH (pages_per_range = 32, autosummarize = on);\
> CREATE INDEX idx_sys_audit_log_brin_txid ON audit.sys_audit_log\
> USING brin (tx_id) WITH (pages_per_range = 32, autosummarize = on);\
> CREATE INDEX idx_sys_audit_log_txid_seq ON audit.sys_audit_log (tx_id ASC, seq ASC);\
> CREATE INDEX idx_sys_audit_log_company_ts ON audit.sys_audit_log (company_id, created_at DESC, seq DESC);\
> CREATE INDEX idx_sys_audit_log_entity ON audit.sys_audit_log (entity_type, entity_id, created_at DESC);\
> \
> CREATE TABLE audit.sys_audit_log_y2026m11 PARTITION OF audit.sys_audit_log\
> FOR VALUES FROM ('2026-11-01 00:00:00+00') TO ('2026-12-01 00:00:00+00');\
> CREATE TABLE audit.sys_audit_log_y2026m12 PARTITION OF audit.sys_audit_log\
> FOR VALUES FROM ('2026-12-01 00:00:00+00') TO ('2027-01-01 00:00:00+00');\
> \
> CREATE OR REPLACE FUNCTION audit.forbid_audit_mutation() RETURNS trigger\
> LANGUAGE plpgsql AS \$\$\
> BEGIN\
> RAISE EXCEPTION 'audit.sys_audit_log is strictly append-only (DB-11)'\
> USING ERRCODE = '42501';\
> END;\
> \$\$;\
> \
> CREATE TRIGGER trg_sys_audit_log_no_update_delete\
> BEFORE UPDATE OR DELETE ON audit.sys_audit_log\
> FOR EACH ROW EXECUTE FUNCTION audit.forbid_audit_mutation();\
> \
> CREATE TRIGGER trg_sys_audit_log_no_truncate\
> BEFORE TRUNCATE ON audit.sys_audit_log\
> FOR EACH STATEMENT EXECUTE FUNCTION audit.forbid_audit_mutation();\
> \
> CREATE TABLE audit.sys_audit_merkle_seals (\
> seal_seq bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,\
> partition_name text NOT NULL,\
> tx_id_min xid8 NOT NULL,\
> tx_id_max xid8 NOT NULL,\
> seq_min bigint NOT NULL,\
> seq_max bigint NOT NULL,\
> leaf_count integer NOT NULL CHECK (leaf_count \> 0),\
> merkle_root bytea NOT NULL CHECK (octet_length(merkle_root) = 32),\
> prev_chain_hash bytea NOT NULL CHECK (octet_length(prev_chain_hash) = 32),\
> chain_hash bytea NOT NULL CHECK (octet_length(chain_hash) = 32),\
> signing_key_id text NOT NULL,\
> ed25519_signature bytea NOT NULL CHECK (octet_length(ed25519_signature) = 64),\
> external_anchor_ref text NULL,\
> sealed_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()\
> );\
> \
> CREATE TABLE audit.sys_audit_archive_manifest (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> partition_name text NOT NULL UNIQUE,\
> range_from timestamptz(6) NOT NULL,\
> range_to timestamptz(6) NOT NULL,\
> row_count bigint NOT NULL,\
> final_seal_seq bigint NOT NULL REFERENCES audit.sys_audit_merkle_seals(seal_seq),\
> s3_uri text NOT NULL,\
> s3_object_lock_until timestamptz(6) NOT NULL,\
> sha256_zstd_jsonl bytea NOT NULL CHECK (octet_length(sha256_zstd_jsonl) = 32),\
> ed25519_signature bytea NOT NULL CHECK (octet_length(ed25519_signature) = 64),\
> archived_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()\
> );\
> \
> CREATE TABLE audit.sys_erasure_certificates (\
> certificate_id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NULL,\
> subject_hash_sha256 bytea NOT NULL CHECK (octet_length(subject_hash_sha256) = 32),\
> legal_basis text NOT NULL,\
> erasure_method text NOT NULL,\
> affected_categories text\[\] NOT NULL,\
> operator_identity_id uuid NOT NULL,\
> merkle_anchor_seq bigint NULL,\
> retain_until timestamptz(6) NOT NULL DEFAULT (clock_timestamp() + interval '3 years'),\
> erased_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()\
> );\
> \
> CREATE TABLE audit.ntf_notifications (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> source_event_id uuid NOT NULL,\
> latest_source_event_id uuid NOT NULL,\
> recipient_id uuid NOT NULL,\
> company_id uuid NULL,\
> category text NOT NULL,\
> urgency text NOT NULL CHECK (urgency IN ('mandatory_immediate', 'direct_action', 'ambient_digest')),\
> is_mandatory_immediate boolean NOT NULL DEFAULT false,\
> coalescing_key text NULL,\
> item_count integer NOT NULL DEFAULT 1 CHECK (item_count \>= 1),\
> payload_json jsonb NOT NULL,\
> read_at timestamptz(6) NULL,\
> emailed_at timestamptz(6) NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> CONSTRAINT uq_ntf_notifications_event_recipient UNIQUE (source_event_id, recipient_id),\
> CONSTRAINT chk_ntf_mandatory_no_coalesce CHECK (NOT is_mandatory_immediate OR coalescing_key IS NULL)\
> ) WITH (fillfactor = 80, autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_threshold = 200, autovacuum_parallel_workers = 2);\
> \
> CREATE UNIQUE INDEX uq_ntf_notifications_unread_coalesce\
> ON audit.ntf_notifications (recipient_id, coalescing_key)\
> WHERE read_at IS NULL AND coalescing_key IS NOT NULL;\
> CREATE INDEX idx_ntf_notifications_inbox\
> ON audit.ntf_notifications (recipient_id, created_at DESC, id DESC);\
> CREATE INDEX idx_ntf_notifications_unread_badge\
> ON audit.ntf_notifications (recipient_id, company_id)\
> WHERE read_at IS NULL;\
> CREATE INDEX idx_ntf_notifications_digest_pending\
> ON audit.ntf_notifications (recipient_id, created_at ASC)\
> WHERE read_at IS NULL AND emailed_at IS NULL AND NOT is_mandatory_immediate;\
> \
> CREATE TABLE audit.ntf_preferences (\
> user_id uuid NOT NULL,\
> company_id uuid NULL,\
> category text NOT NULL,\
> digest_mode text NOT NULL DEFAULT 'instant'\
> CHECK (digest_mode IN ('instant', 'hourly', 'daily', 'off')),\
> channels_json jsonb NOT NULL DEFAULT '{"in_app":true,"realtime_ws":true,"email":true,"mobile_push":true}',\
> quiet_hours_json jsonb NOT NULL DEFAULT '{"enabled":false,"tz":"UTC","start":"22:00","end":"08:00"}',\
> updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> PRIMARY KEY (user_id, category)\
> );\
> \
> -- Crash-Safe Reverb Fan-Out Intents (MANDATORY UNIQUE(source_event_id, recipient_id)!)\
> CREATE TABLE audit.ntf_realtime_delivery_intents (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> source_event_id uuid NOT NULL,\
> recipient_id uuid NOT NULL,\
> company_id uuid NULL,\
> delivery_mode text NOT NULL CHECK (delivery_mode IN ('user_private', 'channel_broadcast')),\
> channel_name text NOT NULL,\
> event_name text NOT NULL,\
> payload_json jsonb NOT NULL CHECK (octet_length(payload_json::text) \<= 8192),\
> is_mandatory_immediate boolean NOT NULL DEFAULT false,\
> state text NOT NULL DEFAULT 'pending'\
> CHECK (state IN ('pending', 'submitting', 'completed', 'uncertain', 'expired_stale', 'dead_letter')),\
> attempts smallint NOT NULL DEFAULT 0,\
> lease_token uuid NULL,\
> lease_expires_at timestamptz(6) NULL,\
> available_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> expires_at timestamptz(6) NOT NULL DEFAULT (clock_timestamp() + interval '5 minutes'),\
> last_error text NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> completed_at timestamptz(6) NULL,\
> CONSTRAINT uq_ntf_rt_intents_event_recipient UNIQUE (source_event_id, recipient_id)\
> ) WITH (fillfactor = 75, autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_threshold = 200, autovacuum_parallel_workers = 2);\
> \
> CREATE INDEX idx_ntf_rt_intents_claim\
> ON audit.ntf_realtime_delivery_intents (is_mandatory_immediate DESC, available_at ASC)\
> WHERE state = 'pending';\
> CREATE INDEX idx_ntf_rt_intents_lease_expiry\
> ON audit.ntf_realtime_delivery_intents (lease_expires_at ASC)\
> WHERE state = 'submitting';\
> \
> -- =============================================================================\
> -- SCHEMA: integration (packages/outbox - accessed STRICTLY via SECURITY DEFINER)\
> -- =============================================================================\
> \
> CREATE TABLE integration.carrier_outbox (\
> event_id uuid PRIMARY KEY DEFAULT uuidv7(),\
> tx_id xid8 NOT NULL DEFAULT pg_current_xact_id(),\
> event_type text NOT NULL,\
> schema_version text NOT NULL DEFAULT '1.0.0',\
> company_id uuid NULL,\
> ordering_key text NOT NULL,\
> ordering_seq bigint NOT NULL DEFAULT 0,\
> headers_json jsonb NOT NULL DEFAULT '{}',\
> payload_json jsonb NOT NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> published_at timestamptz(6) NULL\
> ) WITH (fillfactor = 75, autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_threshold = 200);\
> \
> CREATE INDEX idx_carrier_outbox_pending ON integration.carrier_outbox (tx_id ASC, created_at ASC)\
> WHERE published_at IS NULL;\
> \
> CREATE TABLE integration.carrier_inbox (\
> consumer_name text NOT NULL,\
> event_id uuid NOT NULL,\
> processed_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> PRIMARY KEY (consumer_name, event_id)\
> );\
> \
> CREATE TABLE integration.carrier_intents (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> intent_kind text NOT NULL,\
> idempotency_key text NOT NULL UNIQUE,\
> payload_json jsonb NOT NULL,\
> state text NOT NULL DEFAULT 'pending'\
> CHECK (state IN ('pending', 'submitting', 'completed', 'uncertain', 'dead_letter')),\
> attempts smallint NOT NULL DEFAULT 0,\
> lease_token uuid NULL,\
> lease_expires_at timestamptz(6) NULL,\
> available_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> last_error_code text NULL,\
> last_error_redacted text NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp()\
> ) WITH (fillfactor = 70, autovacuum_vacuum_scale_factor = 0.02, autovacuum_vacuum_threshold = 200);\
> \
> CREATE INDEX idx_carrier_intents_claim ON integration.carrier_intents (available_at ASC)\
> WHERE state = 'pending';\
> CREATE INDEX idx_carrier_intents_submitting_exp ON integration.carrier_intents (lease_expires_at ASC)\
> WHERE state = 'submitting';\
> \
> CREATE TABLE integration.events (\
> event_id uuid NOT NULL,\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> event_type text NOT NULL,\
> schema_version text NOT NULL,\
> company_id uuid NULL,\
> ordering_key text NOT NULL,\
> ordering_seq bigint NOT NULL,\
> headers_json jsonb NOT NULL,\
> payload_json jsonb NOT NULL,\
> PRIMARY KEY (created_at, event_id)\
> ) PARTITION BY RANGE (created_at);\
> \
> CREATE TABLE integration.events_y2026m11d30 PARTITION OF integration.events\
> FOR VALUES FROM ('2026-11-30 00:00:00+00') TO ('2026-12-01 00:00:00+00');\
> \
> -- Partitioned parent (storage parameters applied per leaf daily partition!)\
> CREATE TABLE integration.deliveries (\
> id uuid NOT NULL DEFAULT uuidv7(),\
> created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> event_id uuid NOT NULL,\
> event_created_at timestamptz(6) NOT NULL,\
> consumer_name text NOT NULL,\
> ordering_key text NOT NULL,\
> ordering_seq bigint NOT NULL,\
> state text NOT NULL DEFAULT 'pending'\
> CHECK (state IN ('pending', 'leased', 'acked', 'dead_letter')),\
> attempts smallint NOT NULL DEFAULT 0,\
> out_of_order_deferrals integer NOT NULL DEFAULT 0,\
> lease_token uuid NULL,\
> lease_expires_at timestamptz(6) NULL,\
> available_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),\
> acked_at timestamptz(6) NULL,\
> dlq_reason text NULL,\
> last_error_redacted text NULL,\
> PRIMARY KEY (created_at, id),\
> UNIQUE (created_at, consumer_name, event_id)\
> ) PARTITION BY RANGE (created_at);\
> \
> -- Leaf daily partition WITH HOT fillfactor & aggressive PG 19 autovacuum tuning\
> CREATE TABLE integration.deliveries_y2026m11d30 PARTITION OF integration.deliveries\
> FOR VALUES FROM ('2026-11-30 00:00:00+00') TO ('2026-12-01 00:00:00+00')\
> WITH (\
> fillfactor = 70,\
> autovacuum_vacuum_scale_factor = 0.02,\
> autovacuum_vacuum_threshold = 200,\
> autovacuum_vacuum_cost_limit = 2000,\
> autovacuum_vacuum_cost_delay = 2,\
> autovacuum_parallel_workers = 2\
> );\
> \
> CREATE INDEX idx_deliveries_claim ON integration.deliveries (consumer_name, available_at ASC, created_at ASC)\
> WHERE state = 'pending';\
> CREATE INDEX idx_deliveries_expired_lease ON integration.deliveries (consumer_name, lease_expires_at ASC)\
> WHERE state = 'leased';\
> CREATE INDEX idx_deliveries_ordering_inflight ON integration.deliveries (consumer_name, ordering_key, ordering_seq ASC)\
> WHERE state IN ('pending', 'leased');\
> CREATE INDEX idx_deliveries_dlq ON integration.deliveries (consumer_name, created_at DESC)\
> WHERE state = 'dead_letter';\
> \
> CREATE OR REPLACE FUNCTION integration.appendevt(\
> p_event_id uuid,\
> p_event_type text,\
> p_schema_version text,\
> p_company_id uuid,\
> p_ordering_key text,\
> p_ordering_seq bigint,\
> p_headers jsonb,\
> p_payload jsonb,\
> p_consumers text\[\]\
> ) RETURNS void\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> SET search_path = pg_catalog, integration, pg_temp\
> AS \$\$\
> DECLARE\
> v_now timestamptz(6) := clock_timestamp();\
> v_consumer text;\
> BEGIN\
> INSERT INTO integration.events (\
> event_id, created_at, event_type, schema_version,\
> company_id, ordering_key, ordering_seq, headers_json, payload_json\
> ) VALUES (\
> p_event_id, v_now, p_event_type, p_schema_version,\
> p_company_id, p_ordering_key, p_ordering_seq, p_headers, p_payload\
> ) ON CONFLICT DO NOTHING;\
> \
> FOREACH v_consumer IN ARRAY p_consumers LOOP\
> INSERT INTO integration.deliveries (\
> created_at, event_id, event_created_at, consumer_name, ordering_key, ordering_seq\
> ) VALUES (\
> v_now, p_event_id, v_now, v_consumer, p_ordering_key, p_ordering_seq\
> ) ON CONFLICT DO NOTHING;\
> END LOOP;\
> END;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION integration.ackdelivery(\
> p_created_at timestamptz(6),\
> p_delivery_id uuid,\
> p_lease_token uuid\
> ) RETURNS boolean\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> SET search_path = pg_catalog, integration, pg_temp\
> AS \$\$\
> DECLARE\
> v_updated integer;\
> BEGIN\
> UPDATE integration.deliveries\
> SET state = 'acked',\
> acked_at = clock_timestamp(),\
> lease_token = NULL,\
> lease_expires_at = NULL\
> WHERE created_at = p_created_at\
> AND id = p_delivery_id\
> AND state = 'leased'\
> AND lease_token = p_lease_token;\
> GET DIAGNOSTICS v_updated = ROW_COUNT;\
> RETURN v_updated = 1;\
> END;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION integration.consumer_diagnostics_v1()\
> RETURNS TABLE (\
> consumer_name text,\
> pending_count bigint,\
> leased_count bigint,\
> expired_lease_count bigint,\
> dlq_count bigint,\
> max_ooo_deferrals integer,\
> oldest_pending_age_ms double precision\
> )\
> LANGUAGE sql\
> SECURITY DEFINER\
> SET search_path = pg_catalog, integration, pg_temp\
> AS \$\$\
> SELECT\
> d.consumer_name,\
> COUNT(\*) FILTER (WHERE d.state = 'pending') AS pending_count,\
> COUNT(\*) FILTER (WHERE d.state = 'leased') AS leased_count,\
> COUNT(\*) FILTER (WHERE d.state = 'leased' AND d.lease_expires_at \< clock_timestamp()) AS expired_lease_count,\
> COUNT(\*) FILTER (WHERE d.state = 'dead_letter') AS dlq_count,\
> COALESCE(MAX(d.out_of_order_deferrals) FILTER (WHERE d.state IN ('pending','leased')), 0) AS max_ooo_deferrals,\
> COALESCE(\
> EXTRACT(EPOCH FROM (clock_timestamp() - MIN(d.created_at) FILTER (WHERE d.state = 'pending'))) \* 1000.0,\
> 0.0\
> ) AS oldest_pending_age_ms\
> FROM integration.deliveries d\
> WHERE d.state \<\> 'acked'\
> GROUP BY d.consumer_name;\
> \$\$;\
> \
> REVOKE ALL ON FUNCTION integration.appendevt(uuid,text,text,uuid,text,bigint,jsonb,jsonb,text\[\]) FROM PUBLIC;\
> REVOKE ALL ON FUNCTION integration.ackdelivery(timestamptz,uuid,uuid) FROM PUBLIC;\
> REVOKE ALL ON FUNCTION integration.consumer_diagnostics_v1() FROM PUBLIC;\
> \
> -- =============================================================================\
> -- PG 19 ENABLE + FORCE ROW LEVEL SECURITY (InitPlan RESTRICTIVE + PERMISSIVE)\
> -- =============================================================================\
> \
> DO \$\$\
> DECLARE\
> tbl text;\
> BEGIN\
> FOREACH tbl IN ARRAY ARRAY\[\
> 'social.feed_post_meta',\
> 'social.feed_backend_bindings',\
> 'social.feed_stream_entries',\
> 'social.feed_post_mentions',\
> 'social.feed_announcements_ack',\
> 'social.feed_announcement_targets',\
> 'social.feed_post_discussions',\
> 'social.feed_polls',\
> 'social.feed_poll_options',\
> 'social.feed_poll_participation',\
> 'social.feed_poll_ballots',\
> 'social.feed_poll_ephemeral_keys',\
> 'social.feed_poll_public_votes',\
> 'social.activity_stream_entries',\
> 'audit.sys_audit_log',\
> 'audit.sys_erasure_certificates',\
> 'audit.ntf_notifications',\
> 'audit.ntf_preferences',\
> 'audit.ntf_realtime_delivery_intents'\
> \] LOOP\
> EXECUTE format('ALTER TABLE %s ENABLE ROW LEVEL SECURITY;', tbl);\
> EXECUTE format('ALTER TABLE %s FORCE ROW LEVEL SECURITY;', tbl);\
> EXECUTE format($`pol`$\
> CREATE POLICY rls_company_isolation ON %s\
> AS RESTRICTIVE\
> FOR ALL\
> USING (\
> (SELECT nullif(current_setting('flexcrm.company_mode', true), '')) = 'holding_all'\
> OR (\
> (SELECT nullif(current_setting('flexcrm.company_id', true), '')) IS NOT NULL\
> AND (\
> company_id IS NULL\
> OR company_id = (SELECT nullif(current_setting('flexcrm.company_id', true), '')::uuid)\
> )\
> )\
> )\
> WITH CHECK (\
> (SELECT nullif(current_setting('flexcrm.company_mode', true), '')) = 'holding_all'\
> OR (\
> (SELECT nullif(current_setting('flexcrm.company_id', true), '')) IS NOT NULL\
> AND (\
> company_id IS NULL\
> OR company_id = (SELECT nullif(current_setting('flexcrm.company_id', true), '')::uuid)\
> )\
> )\
> );\
> $`pol`$, tbl);\
> END LOOP;\
> \
> -- Permissive role policies for social_runtime (required alongside RESTRICTIVE policies)\
> FOREACH tbl IN ARRAY ARRAY\[\
> 'social.feed_post_meta',\
> 'social.feed_backend_bindings',\
> 'social.feed_stream_entries',\
> 'social.feed_post_mentions',\
> 'social.feed_announcements_ack',\
> 'social.feed_announcement_targets',\
> 'social.feed_post_discussions',\
> 'social.feed_polls',\
> 'social.feed_poll_options',\
> 'social.feed_poll_participation',\
> 'social.feed_poll_ballots',\
> 'social.feed_poll_ephemeral_keys',\
> 'social.feed_poll_public_votes',\
> 'social.activity_stream_entries'\
> \] LOOP\
> EXECUTE format('CREATE POLICY rls_social_runtime_all ON %s AS PERMISSIVE FOR ALL TO social_runtime USING (true) WITH CHECK (true);', tbl);\
> END LOOP;\
> END \$\$;\
> \
> -- Permissive policies for audit_runtime (append-only audit + actor-scoped notifications)\
> CREATE POLICY rls_audit_log_select ON audit.sys_audit_log\
> AS PERMISSIVE FOR SELECT TO audit_runtime USING (true);\
> CREATE POLICY rls_audit_log_insert ON audit.sys_audit_log\
> AS PERMISSIVE FOR INSERT TO audit_runtime WITH CHECK (true);\
> \
> CREATE POLICY rls_erasure_cert_rw ON audit.sys_erasure_certificates\
> AS PERMISSIVE FOR SELECT TO audit_runtime USING (true);\
> CREATE POLICY rls_erasure_cert_ins ON audit.sys_erasure_certificates\
> AS PERMISSIVE FOR INSERT TO audit_runtime WITH CHECK (true);\
> \
> CREATE POLICY rls_ntf_notifications_runtime ON audit.ntf_notifications\
> AS PERMISSIVE FOR ALL TO audit_runtime\
> USING (\
> (SELECT nullif(current_setting('flexcrm.company_mode', true), '')) = 'holding_all'\
> OR recipient_id = (SELECT nullif(current_setting('flexcrm.actor_id', true), '')::uuid)\
> )\
> WITH CHECK (true);\
> \
> CREATE POLICY rls_ntf_preferences_runtime ON audit.ntf_preferences\
> AS PERMISSIVE FOR ALL TO audit_runtime\
> USING (\
> (SELECT nullif(current_setting('flexcrm.company_mode', true), '')) = 'holding_all'\
> OR user_id = (SELECT nullif(current_setting('flexcrm.actor_id', true), '')::uuid)\
> )\
> WITH CHECK (\
> (SELECT nullif(current_setting('flexcrm.company_mode', true), '')) = 'holding_all'\
> OR user_id = (SELECT nullif(current_setting('flexcrm.actor_id', true), '')::uuid)\
> );\
> \
> CREATE POLICY rls_ntf_intents_runtime ON audit.ntf_realtime_delivery_intents\
> AS PERMISSIVE FOR ALL TO audit_runtime USING (true) WITH CHECK (true);\
> \
> REVOKE UPDATE, DELETE, TRUNCATE ON audit.sys_audit_log FROM audit_runtime, PUBLIC;\
> GRANT SELECT, INSERT ON audit.sys_audit_log TO audit_runtime;

### 8.2. Mermaid-диаграммы

#### Диаграмма 1: Полная ER-диаграмма схем social, audit, integration

> Фрагмент кода
>
> erDiagram\
> social_sck_posts {\
> uuid id PK "SocKit panel table"\
> uuid surface_instance_id FK "company/dept/group.feed"\
> text body "NULL when erased"\
> text content_state "retained or erased"\
> }\
> social_feed_post_meta {\
> uuid post_id PK "Canonical UUIDv7"\
> uuid company_id "RLS nullable account-wide"\
> text surface_kind "company/dept/group.feed"\
> uuid group_id "nullable"\
> ltree dept_path "nullable"\
> text kind "post\|announcement\|poll"\
> boolean requires_ack "CHECK kind=announcement"\
> timestamptz pinned_until "nullable"\
> }\
> social_feed_backend_bindings {\
> text entity_kind PK "post\|group\|surface"\
> uuid canonical_id PK\
> text driver PK "sockit\|chatom_feed"\
> text external_id UK\
> }\
> social_feed_stream_entries {\
> uuid post_id PK\
> uuid company_id\
> uuid group_id\
> ltree dept_path\
> boolean requires_ack\
> timestamptz published_at\
> tsvector search_vector "STORED GIN"\
> }\
> social_feed_post_mentions {\
> uuid post_id PK\
> text mention_type PK "user\|department\|group\|all"\
> uuid target_id PK\
> }\
> social_feed_announcements_ack {\
> uuid post_id PK "Idempotent PK"\
> uuid user_id PK\
> timestamptz acknowledged_at "timestamptz(6)"\
> }\
> social_feed_announcement_targets {\
> uuid post_id PK\
> uuid user_id PK\
> text status "pending\|acknowledged\|exempt\_\*"\
> smallint reminder_count\
> timestamptz next_reminder_at\
> }\
> social_feed_post_discussions {\
> uuid post_id PK\
> uuid chatom_channel_id UK "Logical ref to comms, 0 SQL FK"\
> }\
> social_feed_polls {\
> uuid poll_id PK\
> uuid post_id UK\
> boolean is_anonymous "Safety \#5"\
> boolean allow_vote_change\
> smallint k_anonymity_min "Default 5, \>= 3"\
> timestamptz closes_at\
> }\
> social_feed_poll_options {\
> uuid option_id PK\
> uuid poll_id FK\
> smallint position "1..20"\
> text label\
> }\
> social_feed_poll_participation {\
> uuid poll_id PK "NO option_id column"\
> uuid user_id PK\
> timestamptz voted_bucket_at "1h quantized"\
> }\
> social_feed_poll_ballots {\
> uuid ballot_id PK "UUIDv4, NO user_id column"\
> uuid poll_id FK\
> uuid option_id FK\
> bytea ballot_token_hash "NULLed on close"\
> timestamptz cast_bucket_at "1h quantized"\
> }\
> social_feed_poll_ephemeral_keys {\
> uuid poll_id PK\
> bytea ciphertext "Shredded at closes_at"\
> timestamptz destroyed_at\
> }\
> social_activity_stream_entries {\
> timestamptz occurred_at PK "Partition key"\
> uuid id PK\
> text source_domain "social\|crm\|tasks\|vaulter"\
> uuid source_event_id\
> text visibility_scope\
> }\
> \
> audit_sys_audit_log {\
> timestamptz created_at PK "Partition key, timestamptz(6)"\
> bigint seq PK "IDENTITY"\
> uuid id UK "UUIDv7"\
> xid8 tx_id "pg_current_xact_id"\
> uuid company_id "RLS"\
> jsonb actor_json "Zero raw PII"\
> text action\
> bytea leaf_hash "SHA256(0x00 \|\| JCS)"\
> }\
> audit_sys_audit_merkle_seals {\
> bigint seal_seq PK\
> text partition_name\
> xid8 tx_id_max\
> bigint seq_max\
> bytea merkle_root "RFC 6962"\
> bytea chain_hash\
> bytea ed25519_signature\
> }\
> audit_sys_audit_archive_manifest {\
> uuid id PK\
> text partition_name UK\
> bigint final_seal_seq FK\
> text s3_uri "WORM Object Lock"\
> bytea sha256_zstd_jsonl\
> }\
> audit_sys_erasure_certificates {\
> uuid certificate_id PK\
> bytea subject_hash_sha256\
> text legal_basis\
> timestamptz retain_until "RKN \#179 \>= 3y"\
> }\
> audit_ntf_notifications {\
> uuid id PK\
> uuid source_event_id UK "Composite with recipient_id"\
> uuid recipient_id UK\
> boolean is_mandatory_immediate\
> text coalescing_key "Partial unique unread"\
> int item_count\
> }\
> audit_ntf_preferences {\
> uuid user_id PK\
> text category PK\
> text digest_mode "instant\|hourly\|daily\|off"\
> jsonb quiet_hours_json "IANA tz"\
> }\
> audit_ntf_realtime_delivery_intents {\
> uuid id PK\
> uuid source_event_id UK "UNIQUE(source_event_id, recipient_id)"\
> uuid recipient_id UK\
> text delivery_mode "user_private\|channel_broadcast"\
> text state "pending\|submitting\|completed\|uncertain"\
> uuid lease_token\
> }\
> \
> integration_carrier_outbox {\
> uuid event_id PK\
> xid8 tx_id "Watermark safe"\
> text event_type\
> text ordering_key\
> bigint ordering_seq\
> }\
> integration_events {\
> timestamptz created_at PK "Daily partition"\
> uuid event_id PK\
> text event_type\
> text ordering_key\
> bigint ordering_seq\
> }\
> integration_deliveries {\
> timestamptz created_at PK "Daily partition"\
> uuid id PK\
> uuid event_id\
> text consumer_name\
> text state "pending\|leased\|acked\|dead_letter"\
> smallint attempts "MAX 12"\
> int out_of_order_deferrals "Does NOT burn attempts"\
> uuid lease_token\
> }\
> integration_carrier_inbox {\
> text consumer_name PK\
> uuid event_id PK\
> timestamptz processed_at\
> }\
> integration_carrier_intents {\
> uuid id PK\
> text idempotency_key UK\
> text state "pending\|submitting\|completed\|uncertain"\
> uuid lease_token\
> }\
> \
> social_feed_post_meta \|\|--o\| social_sck_posts : "1:1 canonical post_id (SocKit)"\
> social_feed_post_meta \|\|--o{ social_feed_backend_bindings : "driver mapping"\
> social_feed_post_meta \|\|--\|\| social_feed_stream_entries : "My Feed & FTS projection"\
> social_feed_post_meta \|\|--o{ social_feed_post_mentions : "ACL-filtered mentions"\
> social_feed_post_meta \|\|--o{ social_feed_announcements_ack : "lazy idempotent acks"\
> social_feed_post_meta \|\|--o{ social_feed_announcement_targets : "target snapshot & reminders"\
> social_feed_post_meta \|\|--o\| social_feed_post_discussions : "1:1 Chatom bridge"\
> social_feed_post_meta \|\|--o\| social_feed_polls : "optional poll"\
> social_feed_polls \|\|--\|{ social_feed_poll_options : "1..20 options"\
> social_feed_polls \|\|--o{ social_feed_poll_participation : "who voted (no option_id)"\
> social_feed_polls \|\|--o{ social_feed_poll_ballots : "anonymous choice (no user_id)"\
> social_feed_polls \|\|--o\| social_feed_poll_ephemeral_keys : "re-vote HMAC secret"\
> audit_sys_audit_merkle_seals \|\|--o\| audit_sys_audit_archive_manifest : "anchors S3 WORM archive"\
> integration_events \|\|--o{ integration_deliveries : "logical fanout per consumer"

#### Диаграмма 2 (sequenceDiagram \#1): Публикация governance-объявления requires_ack → Fan-out Reverb → sys_audit_log → Idempotent Ack

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant C as "Client (SPA / Echo)"\
> participant API as "CompanyFeed API (Tx0/Tx1)"\
> participant PG as "PG 19 (social / audit / integration)"\
> participant RELAY as "Outbox Relay"\
> participant FC as "FencedConsumer (Notifications)"\
> participant IW as "IntentWorker (DEFAULT_LIMIT=1)"\
> participant REV as "Laravel Reverb (:8081)"\
> \
> C-\>\>API: "POST /api/v1/feed/posts (kind=announcement, requires_ack=true)"\
> Note over API: "Tx0 (outside DB tx): AzGuard(soc.post.publish_company) + Tariffler(soc.announcements.requires_ack)"\
> API-\>\>PG: "BEGIN Tx1 + SET LOCAL flexcrm.company_id, actor_id"\
> API-\>\>PG: "INSERT sck_posts + feed_post_meta (CHECK \#6) + feed_stream_entries"\
> API-\>\>PG: "INSERT integration.carrier_outbox (soc.post.published, requires_ack=true)"\
> API-\>\>PG: "INSERT audit.sys_audit_log (leaf_hash=SHA256(0x00\|\|JCS), Zero-PII)"\
> PG--\>\>API: "COMMIT Tx1 (0 network I/O inside Tx)"\
> API--\>\>C: "201 Created (canonical post_id)"\
> \
> RELAY-\>\>PG: "SELECT carrier_outbox WHERE tx_id \< pg_snapshot_xmin() FOR UPDATE SKIP LOCKED"\
> RELAY-\>\>PG: "CALL integration.appendevt(...) -\> integration.events + integration.deliveries"\
> \
> FC-\>\>PG: "Claim delivery (FOR UPDATE SKIP LOCKED, lease_token=uuidv7)"\
> FC-\>\>PG: "BEGIN Pre-ACK Tx (0 network I/O)"\
> FC-\>\>PG: "INSERT ntf_realtime_delivery_intents (channel_broadcast, UNIQUE(event_id, scope_id))"\
> FC-\>\>PG: "Batch INSERT 500/chunk -\> feed_announcement_targets + ntf_notifications (is_mandatory_immediate=true)"\
> FC-\>\>PG: "CALL integration.ackdelivery(delivery_id, lease_token) -\> true"\
> PG--\>\>FC: "COMMIT Pre-ACK Tx"\
> \
> IW-\>\>PG: "UPDATE ntf_realtime_delivery_intents SET state='submitting', lease_expires_at=... COMMIT"\
> IW-\>\>REV: "HTTP POST /apps/{id}/events (1 call -\> private-acc.{acc}.company.{cid}, \< 2KB)"\
> REV--\>\>C: "WebSocket push: mandatory requires_ack banner (\< 100ms p95)"\
> REV--\>\>IW: "200 OK"\
> IW-\>\>PG: "UPDATE ntf_realtime_delivery_intents SET state='completed'"\
> \
> C-\>\>API: "POST /api/v1/feed/posts/{id}/ack (2x duplicate click)"\
> API-\>\>PG: "CTE: INSERT feed_announcements_ack ON CONFLICT DO NOTHING RETURNING newly_acknowledged"\
> alt First acknowledgment\
> API-\>\>PG: "UPDATE feed_announcement_targets='acknowledged' + Outbox(soc.post.acknowledged) + sys_audit_log"\
> API--\>\>C: "200 OK (acknowledged_at)"\
> else Duplicate request\
> API--\>\>C: "200 OK (original acknowledged_at, 0 events, 0 dead tuples)"\
> end

#### Диаграмма 3 (sequenceDiagram \#2): Out-of-order deferral в FencedConsumer + IntentWorker submitting -\> uncertain

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant FC as "FencedConsumer"\
> participant DB as "PG 19 (integration)"\
> participant IW as "IntentWorker (DEFAULT_LIMIT=1)"\
> participant REC as "Intent Reconciler"\
> participant EXT as "External Channel (Reverb / Webhook)"\
> \
> Note over FC,DB: "Scenario A: Out-of-order event (ordering_seq=5 arrives while seq=4 is pending)"\
> FC-\>\>DB: "Claim delivery D5 (ordering_key='grp:42', ordering_seq=5, lease_token=L1)"\
> FC-\>\>DB: "Check predecessor: EXISTS(pending/leased WHERE ordering_key='grp:42' AND ordering_seq \< 5)"\
> DB--\>\>FC: "TRUE (predecessor seq=4 not acked)"\
> FC-\>\>DB: "UPDATE deliveries SET state='pending', lease_token=NULL, out_of_order_deferrals=out_of_order_deferrals+1, available_at=clock_timestamp()+EqualJitter"\
> Note over DB: "CRITICAL: attempts stays 0 (MAX_ATTEMPTS=12 NOT burned!)"\
> \
> FC-\>\>DB: "Claim & apply D4 (ordering_seq=4) -\> ackdelivery(D4)"\
> FC-\>\>DB: "Re-claim D5 (ordering_seq=5) -\> predecessor check FALSE -\> apply & ackdelivery(D5)"\
> \
> Note over IW,EXT: "Scenario B: IntentWorker crash / timeout in 'submitting' state"\
> IW-\>\>DB: "UPDATE carrier_intents SET state='submitting', lease_token=T1, lease_expires_at=clock_timestamp()+30s COMMIT"\
> IW-\>\>EXT: "HTTP POST (Idempotency-Key: jcs-sha256-v1:...) -- outside DB Tx"\
> Note over IW,EXT: "Network timeout / PHP worker OOM (exit 134) before HTTP response!"\
> REC-\>\>DB: "SELECT carrier_intents WHERE state='submitting' AND lease_expires_at \< clock_timestamp() FOR UPDATE SKIP LOCKED"\
> REC-\>\>DB: "UPDATE carrier_intents SET state='uncertain', lease_token=NULL (NEVER blind reset to 'pending'!)"\
> alt Idempotent status probe or client-deduped Reverb\
> REC-\>\>EXT: "GET status by Idempotency-Key (or safe idempotent re-dispatch)"\
> REC-\>\>DB: "UPDATE state='completed' OR schedule EqualJitter retry"\
> else Non-idempotent external webhook\
> REC-\>\>DB: "Escalate alert -\> Operator review / integration.replay_dlq_v1()"\
> end

### 8.3. Сводные таблицы Trade-Offs

#### Таблица 1: SocKit 0.1.x-dev vs Chatom 1.0 Fallback (Infrastructure/ChatomFeed/)

| **Параметр** | **SocKit (0.1.x-dev)** | **Chatom 1.0 Fallback (Infrastructure/ChatomFeed/)** |
|----|----|----|
| **Зрелость / риск срыва Phase 06** | Pre-1.0 Alpha; незакрыты P6, P7/P8, P9; 4 upstream-PR | Production 1.0.0, 5 382 теста; 0 внешних блокеров |
| **Модель данных** | 10 нативных таблиц sck\_\* (посты, ревизии, группы, реакции, tombstones) | Адаптация announcement/forum каналов Chatom + feed_backend_bindings |
| **Обратная миграция** | Не требуется | Бесшовная (Dual-Write -\> Backfill -\> Shadow-Read -\> Flip), post_id/ack/polls инвариантны |
| **Вердикт** | Целевой адаптер при 100% pass G1–G6 на Phase 06 T-5d | Автоматический fallback при отказе любого критерия G1–G6 |

#### Таблица 2: «Моя лента» — Fan-out-on-Read vs Fan-out-on-Write vs Гибрид (feed_stream_entries)

| **Параметр** | **Pure Fan-out-on-Read (sck_posts)** | **Pure Fan-out-on-Write (feed_user_inbox)** | **Гибрид: feed_stream_entries + live ACL (выбран)** |
|----|----|----|----|
| **Расчёт строк/год (100 постов/день, N = 50 000)** | 36 500 | **92 983 750** (2 548× write amp) | **36 500** (1×, не зависит от N) |
| **ACL при входе/выходе из группы** | Мгновенная консистентность | Асинхронный backfill/purge миллионов строк | Мгновенная консистентность (member_of_group + ltree) |
| **Read latency (p95) + FTS** | Деградирует на кросс-табличных джойнах | \< 5 ms, но ломается FTS и закрепления | \< 15 ms (keyset + search_feed_ids_v1() + readMany()) |
| **Независимость от бэкенда** | Низкая | Средняя | **100% независима** |

#### Таблица 3: Tamper-Evident Audit Log

| **Подход** | **Конкурентность записи в PG** | **Криптографическая доказуемость** | **Защита от скомпрометированного DBA** | **Операционная сложность** |
|----|----|----|----|----|
| **Глобальный row-by-row prev_hash** | Катастрофическая (сериализация 1 TX/раз<sup>10</sup>) | Цепочка на каждую строку | Требует внешний якорь | Низкая, но не масштабируется |
| **Асинхронный RFC 6962 Merkle-Sealer + Ed25519 Anchor (выбран)** | **100% параллельная (0 lock contention)** | O(log n) inclusion proof (448–640 B) + защита 0x00/0x01<sup>12</sup> | **Высокая** (внешний Control Plane / WORM S3 Object Lock<sup>65</sup>) | Средняя (1 фоновый воркер) |
| **Внешняя Ledger БД (immudb)** | Высокая (parallel Merkle<sup>68</sup>) | Встроенная верификация | Высокая (отдельный контур) | Высокая: новый класс БД и дублирование флота из 5 000 БД |

#### Таблица 4: Разрешение конфликта GDPR / 152-ФЗ vs Audit Retention

| **Подход** | **Совместимость с GDPR Art. 17 & EDPB 02/2025** | **Совместимость с 152-ФЗ (ст. 6, 18, 21, РКН № 140/179)** | **Влияние на Merkle-цепочку** | **Вердикт для FlexCRM** |
|----|----|----|----|----|
| **Только Zero-PII Allowlist** | Высокая: нет сырых ПДн в логе<sup>157</sup> | Высокая + RU-локализация и акт РКН № 179 (3 года)<sup>73</sup> | 0 изменений | **Слой 1 (дефолт для всех тиров)** |
| **Только Per-Subject Crypto-Shredding** | Поддерживается EDPB 02/2025 при полном уничтожении всех копий ключа<sup>71</sup> | Недостаточно без акта № 179; дорогой KMS на миллионы контактов | 0 изменений (хеш по ciphertext<sup>72</sup>) | **Слой 2 (Enterprise Opt-In для финтеха/строгого diff)** |
| **Только Legal-Basis Exemption** | Узкое толкование регуляторами, риск штрафа за избыточные ПДн<sup>155</sup> | П. 2, 5, 7 ч. 1 ст. 6 покрывают факты ИБ, но не лишние ПДн<sup>159</sup> | 0 изменений | **Слой 3 (правовое основание фактов ИБ + сертификаты № 179)** |

#### Таблица 5: Multi-DB Event Broker Seam (N = 5 000 tenant-БД)

| **Вариант** | **Ресурсы при 5 000 БД** | **Ordering & Multi-Tenancy** | **Операционный TCO** | **Порог применения** |
|----|----|----|----|----|
| **PG-native packages/outbox** | 0 доп. инфры; расчётный churn ~3.87M dead/hr на 200 eps | Строгий per-ordering_key + out_of_order_deferrals | Минимальный | Старт и до 200–500 events/s per DB |
| **NATS JetStream (64 шарда {{partition(64,2)}}) — выбран** | 64 R=3 стрима (192 Raft-реплики), ~70 MB RAM под 200k субъектов<sup>7</sup> | FIFO per account, Nats-Msg-Id dedupe, VIP account isolation<sup>54</sup> | Низкий (единый Go-бинарник без JVM<sup>54</sup>) | **Основной target-брокер при \> 200–500 eps** |
| **Apache Kafka KRaft (4.4.0)** | 12 топиков × 64 партиции = 768 партиций (без взрыва vm.max_map_count<sup>61</sup>) | Строгий per-key в партиции; нет нативного multi-tenancy<sup>79</sup> | Высокий (JVM, KRaft, ребалансировки<sup>54</sup>) | Опция при интеграции с Enterprise Data Lake |
| **Debezium WAL CDC** | 5 000 replication slots → риск переполнения WAL (pg_repslot)<sup>59</sup> | Строгий WAL commit order | Критически высокий на 5 000 БД | **Отклонено** для multi-DB флота |

### 8.4. Каталог Boundary-Free MCP-инструментов (soc.\*, audit.\*, ntf.\*)

Все инструменты исполняются строго в контексте active_role_id + company_id вызывающего пользователя без каких-либо ai.\* привилегий обхода.

| **MCP-инструмент** | **Wire-имя / Эндпоинт** | **Тип** | **HITL ConfirmationGate** | **AzGuard Capability + Scope** | **Специальные Security / Safety-гарды** |
|----|----|----|----|----|----|
| soc.list_feed | GET /api/v1/feed/posts | Read | Нет | soc.feed.enabled (Tariffler) + member_of_group | InitPlan RLS; keyset cursor; скрытие is_erased |
| soc.get_post | GET /api/v1/feed/posts/{id} | Read | Нет | member_of_group + AudienceResolver | При kind=poll + is_anonymous=true применяет \#5 и k \>= 5 |
| soc.search_feed | GET /api/v1/feed/posts?q=... | Read | Нет | soc.feed.enabled + member_of_group | social.search_feed_ids_v1() + повторная RLS-гидрация readMany() |
| soc.create_post | POST /api/v1/feed/posts | Mutate | Авто для group, HITL для dept/company | soc.post.create + member_of_group | Запрет requires_ack=true (Safety \#6 → 422); лимит вложений \<= 10 |
| soc.publish_company_announcement | POST /api/v1/feed/posts (kind=announcement, requires_ack=true) | Mutate | **ОБЯЗАТЕЛЕН (Strict HITL + предпросмотр охвата)** | soc.post.publish_company (active role!) + Tariffler soc.announcements.requires_ack (**Pro+**) | **0 ai.\* обхода!** Криптографический токен подтверждения человека; в аудите principal_type = 'agent' + confirmed_by |
| soc.acknowledge_announcement | POST /api/v1/feed/posts/{id}/ack | Mutate | **ОБЯЗАТЕЛЕН (только сам субъект)** | member_of_group / target user match | Запрещено автономное нажатие агентом за сотрудника (юридический факт); идемпотентный \#7 |
| soc.get_ack_report | GET /api/v1/feed/posts/{id}/ack-report | Read | Нет | soc.post.publish_company ∨ author | Агрегат X/Y + keyset-список pending в границах RLS company_id |
| soc.create_poll | POST /api/v1/feed/posts (kind=poll) | Mutate | HITL для company.feed | soc.post.create + soc.poll_options_max (\<= 20) | Валидирует k_anonymity_min \>= 3 (default 5), requires_ack = false (#6) |
| soc.vote_poll | POST /api/v1/feed/polls/{id}/vote | Mutate | **Запрещено автономно (Strict HITL)** | member_of_group | **Safety \#5:** при is_anonymous=true ответ содержит только {recorded: true} без voter_id и без утечки в trace/audit |
| soc.get_poll_results | GET /api/v1/feed/polls/{id}/results | Read | Нет | member_of_group | **Safety \#5:** при is_anonymous=true 0 voter_id; при \< k_anonymity_min подавляет счётчики (results_suppressed: true) даже для админа |
| soc.list_groups / soc.create_group | GET/POST /api/v1/feed/groups | Read / Mutate | Нет / Опц. | soc.group.create + Tariffler soc.groups_max (50) | Secret-группы скрыты от неучастников |
| soc.manage_group_member | POST /api/v1/feed/groups/{id}/members | Mutate | HITL при массовом удалении | soc.group.manage ∨ sck_group_members.role IN ('owner','admin') | Эмитит soc.group.member\_\*; мгновенно обновляет member_of_group |
| audit.query_events | GET /api/v1/audit/events | Read | Нет | **audit.log.view** (строго по active_role_id!) | Keyset (created_at, seq); Zero raw PII (redaction_version); InitPlan RLS |
| audit.verify_merkle_proof | GET /api/v1/audit/events/{id}/proof | Read | Нет | audit.log.view | Возвращает RFC 6962 audit path + Ed25519 STH для независимой проверки |
| audit.export_compliance_bundle | POST /api/v1/audit/exports | Mutate (Async) | **ОБЯЗАТЕЛЕН** | audit.log.view | Сам факт экспорта аудируется; выгрузка строго ниже pg_snapshot_xmin |
| ntf.list_notifications / ntf.mark_read | GET /api/v1/notifications, POST .../read | Read / Mutate | Нет | actor_id === recipient_id | Строгая изоляция RLS по flexcrm.actor_id |
| ntf.update_preferences | PUT /api/v1/notifications/preferences | Mutate | Нет | actor_id === user_id | Отклоняет попытки отключить is_mandatory_immediate каналы |

## Финальные архитектурные решения (ADR-резюме для Сессии 2)

1.  **ADR-07-01 (SocKit vs Chatom 1.0 Decision Gate):** Домен CompanyFeed изолирован за Modules\CompanyFeed\Contracts\\ с host-владением каноническими UUIDv7 (social.feed_post_meta, social.feed_backend_bindings). На рубеже Phase 06 T-5d проверяются критерии G1–G6 (4 upstream-PR + upstream P6/P9); провал любого пункта автоматически переводит релиз на Infrastructure/ChatomFeed/ с готовым 5-фазным zero-downtime планом обратной миграции на SocKit 1.0.

2.  **ADR-07-02 (Сводная «Моя лента» и RLS-совместимый FTS):** Принята гибридная проекция social.feed_stream_entries (синхронная запись в доменной TX, 3-секционная выдача sticky_mandatory_ack + sticky_pinned \<= 10 + keyset items, батч-гидрация readMany()). Для обхода LEAKPROOF-блокировки GIN под FORCE RLS поиск использует узкую SECURITY DEFINER функцию social.search_feed_ids_v1() под NOLOGIN BYPASSRLS-ролью social_search_definer с возвратом строго post_id\[\] и повторной гидрацией под social_runtime.

3.  **ADR-07-03 (Governance requires_ack — Safety \#6, \#7):** CHECK (NOT requires_ack OR kind = 'announcement') закреплён в DDL и Domain; идемпотентный ack выполняется атомарным CTE ON CONFLICT DO NOTHING RETURNING (0 dead tuples, 0 дублей событий); динамическая аудитория и WakeupDriver-напоминания (is_mandatory_immediate = true) ведутся в social.feed_announcement_targets с applicable_to_new_hires.

4.  **ADR-07-04 (Анонимные опросы — Safety \#5):** Вместо единой feed_poll_votes внедрены физически разделённые feed_poll_participation (без option_id), feed_poll_ballots (без user_id, UUIDv4 PK, квантование времени 1 ч), feed_poll_ephemeral_keys (уничтожаемый в closes_at HMAC-ключ для перевыбора) и защищённая триггером feed_poll_public_votes. Действует жёсткий порог k_anonymity_min = 5 (минимум 3) без admin-override и 0 попадания voter_id/option_id в Outbox, Reverb и sys_audit_log.

5.  **ADR-07-05 (Unified Activity Stream — Safety \#8):** GET /api/v1/activity-stream читает из партиционированной read-only проекции social.activity_stream_entries (наполняемой FencedConsumer + read-time ACL-фильтром для crm.\*/vaulter.\*). У CompanyFeed и social_runtime физически отсутствуют права и классы доступа к crm.crm_timeline.

6.  **ADR-07-06 (Закалка packages/outbox на PG 19):** Доступ к схеме integration строго через SECURITY DEFINER (SET search_path = pg_catalog, integration, pg_temp, владелец integration_owner). Внедрены дневные партиции (без DEFAULT) с хранимыми параметрами на листовых партициях (fillfactor = 70, autovacuum_vacuum_scale_factor = 0.02, PG 19 autovacuum_parallel_workers = 2), отдельный счётчик out_of_order_deferrals (не сжигающий MAX_ATTEMPTS = 12), Equal Jitter \[B/2, B\] (base = 2s, cap = 3600s), IntentWorker (DEFAULT_LIMIT = 1, submitting -\> uncertain) и REPACK (CONCURRENTLY) по листовым партициям.

7.  **ADR-07-07 (Multi-DB Шов на NATS JetStream):** При устойчивых \> 200–500 events/s или MVCC-деградации включается NatsJetStreamRelay поверх **64 фиксированных детерминированных шардов** (flexcrm.v1.evt.\*.\*.\> → flexcrm.v1.shard.{{partition(64, 2)}}.{{wildcard(1)}}.{{wildcard(2)}}.\>, File R=3, Nats-Msg-Id dedupe, проверка X-FlexCrm-Account-Id === public.tenant_binding) через 5-шаговый zero-loss cutover. Debezium CDC отклонён для 5 000 БД.

8.  **ADR-07-08 (Иммутабельный Audit Log, Zero-Gap SIEM и Merkle-Sealing):** audit.sys_audit_log партиционирован помесячно **без DEFAULT-партиции**, защищён REVOKE UPDATE, DELETE, TRUNCATE + триггерами 42501, индексирован парой B-tree PK(created_at, seq) + BRIN(created_at, seq) (pages_per_range = 32). SIEM-экспорт и асинхронный **RFC 6962 Merkle-Sealer** (0x00/0x01, Ed25519 + внешнее якорение) читают по (tx_id, seq) строго ниже pg_snapshot_xmin(pg_current_snapshot()). Холодный архив экспортируется через PG 19 COPY ... TO STDOUT WITH (FORMAT json) → zstd → WORM S3 Object Lock (COMPLIANCE).

9.  **ADR-07-09 (Разрешение конфликта GDPR / 152-ФЗ):** Утверждена 3-слойная модель: (1) Zero-PII Allowlist AuditRedactor по умолчанию; (2) Enterprise Opt-In Per-Subject Crypto-Shredding (pii_diff_ciphertext + DEK_subject в KMS вне бэкапов); (3) RU-локализация первичной БД (ч. 5 ст. 18 152-ФЗ), правовые основания ст. 6 152-ФЗ / Art. 17(3)(b) GDPR и 3-летнее хранение audit.sys_erasure_certificates (Приказ РКН № 179).

10. **ADR-07-10 (Crash-Safe Reverb Fan-Out и Уведомления):** Закреплён UNIQUE(source_event_id, recipient_id) на ntf_notifications и ntf_realtime_delivery_intents с pre-ACK записью в одной TX с ackdelivery (I-4). Гибридный fan-out (1 channel_broadcast HTTP + батчи Inbox по 500), ext-uv, выделенный Redis для scaling (с отдельным 'scheme' =\> 'tls'), Circuit Breaker и немедленный вызов POST /apps/{app_id}/users/{user_id}/terminate_connections при смене active_role_id / отзыве прав (\<= 60 s SLO).

11. **Остаточные риски и обязательные гейты приёмки:** (а) поднять laravel/framework с 13.8 до **\>= 13.44.0** ради официальной совместимости с PHP 8.6 и настроить Supervisor на exit code 134 при OOM<sup>23</sup>; (б) запретить в линтере миграций откаченные до PG 19 GA синтаксисы (MERGE/SPLIT PARTITIONS, SQL/PGQ, GROUP BY ALL, FOR PORTION OF)<sup>19</sup> и явно выставить default_toast_compression = 'lz4'<sup>19</sup>; (в) закрепить transaction_timeout = '30s' и idle_in_transaction_session_timeout = '15s' для защиты pg_snapshot_xmin от залипания<sup>10</sup>; (г) зелёное прохождение всех 12 автотестов матрицы **T-01–T-12** является безусловным Release Gate для Phase 06.

#### Источники

1.  Confidentiality Protections in Reporting - Culture Amp Support Guide, [<u>https://support.cultureamp.com/en/articles/7048386-confidentiality-protections-in-reporting</u>](https://support.cultureamp.com/en/articles/7048386-confidentiality-protections-in-reporting)

2.  How Viva Glint protects your privacy - Microsoft Learn, [<u>https://learn.microsoft.com/en-us/viva/glint/setup/viva-glint-survey-privacy</u>](https://learn.microsoft.com/en-us/viva/glint/setup/viva-glint-survey-privacy)

3.  Anonymity thresholds in employee surveys: What right vendors can do, [<u>https://www.culturemonkey.io/employee-engagement/anonymity-thresholds-in-employee-surveys/</u>](https://www.culturemonkey.io/employee-engagement/anonymity-thresholds-in-employee-surveys/)

4.  Exponential Backoff and Jitter \| AWS Architecture Blog, [<u>https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/</u>](https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/)

5.  Exponential Backoff and Retry Strategy - Sujeet Jaiswal, [<u>https://sujeet.pro/articles/exponential-backoff-retry-strategy</u>](https://sujeet.pro/articles/exponential-backoff-retry-strategy)

6.  Subject mapping \| NATS Documentation, [<u>https://docs.nats.io/learn/core-nats/subject-mapping</u>](https://docs.nats.io/learn/core-nats/subject-mapping)

7.  Partitioned Consumer Groups in NATS JetStream - Synadia, [<u>https://www.synadia.com/blog/partitioned-consumer-groups</u>](https://www.synadia.com/blog/partitioned-consumer-groups)

8.  pgsql: ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY, [<u>https://www.postgresql.org/message-id/E1lPX7q-0001lJ-NO%40gemulon.postgresql.org</u>](https://www.postgresql.org/message-id/E1lPX7q-0001lJ-NO%40gemulon.postgresql.org)

9.  Database Partitioning in PostgreSQL: Managing Large Tables, [<u>https://systemdecoded.in/articles/postgresql-partitioning-guide/</u>](https://systemdecoded.in/articles/postgresql-partitioning-guide/)

10. How Postgres sequences issues can impact your messaging, [<u>https://event-driven.io/en/ordering_in_postgres_outbox/</u>](https://event-driven.io/en/ordering_in_postgres_outbox/)

11. RFC 6962: Certificate Transparency, [<u>https://www.rfc-editor.org/info/rfc6962/</u>](https://www.rfc-editor.org/info/rfc6962/)

12. Merkle Tree Proofs — crypto-lab - GitHub Pages, [<u>https://systemslibrarian.github.io/crypto-lab-merkle-proofs/</u>](https://systemslibrarian.github.io/crypto-lab-merkle-proofs/)

13. Postgres Release Notes - All Versions - Bucardo, [<u>https://bucardo.org/postgres_all_versions.html</u>](https://bucardo.org/postgres_all_versions.html)

14. Feature Matrix - PostgreSQL, [<u>https://www.postgresql.org/about/featurematrix/</u>](https://www.postgresql.org/about/featurematrix/)

15. [<u>https://www.postgresql.org/about/news/postgresql-19-released-3449/</u>](https://www.postgresql.org/about/news/postgresql-19-released-3449/)

16. PostgreSQL 18 Features That Matter, and What PostgreSQL 19 Is, [<u>https://medium.com/@antoniodipinto/postgresql-18-features-that-matter-and-what-postgresql-19-is-adding-70e4c8bd5b7d</u>](https://medium.com/@antoniodipinto/postgresql-18-features-that-matter-and-what-postgresql-19-is-adding-70e4c8bd5b7d)

17. What's New in PostgreSQL 18 & 19 \| Postgres Edinburgh 2026, [<u>https://vyruss.org/computing/slides/postgresedi/postgresedi_oct_2026_Whats-New-in-PostgreSQL-18-and-19-Elizabeth-Christensen.pdf</u>](https://vyruss.org/computing/slides/postgresedi/postgresedi_oct_2026_Whats-New-in-PostgreSQL-18-and-19-Elizabeth-Christensen.pdf)

18. Postgresql Release Notes - November 2026 Latest Updates, [<u>https://releasebot.io/updates/postgresql</u>](https://releasebot.io/updates/postgresql)

19. PostgreSQL 19: What's Actually Shipping, What Got Cut - DevToolHub, [<u>https://devtoolhub.com/postgresql-19-whats-shipping-whats-cut/</u>](https://devtoolhub.com/postgresql-19-whats-shipping-whats-cut/)

20. PostgreSQL 19 REPACK CONCURRENTLY vs pg_repack - JusDB, [<u>https://www.jusdb.com/blog/postgresql-19-repack-concurrently-vs-pg-repack</u>](https://www.jusdb.com/blog/postgresql-19-repack-concurrently-vs-pg-repack)

21. PostgreSQL 19: CommitFest 2026-03 Part 5.4 (SQL, DEV1, DEV2), [<u>https://habr.com/en/companies/postgrespro/articles/1095076/</u>](https://habr.com/en/companies/postgrespro/articles/1095076/)

22. PHP 8.6 Release Announcement, [<u>https://www.php.net/releases/8.6/en.php</u>](https://www.php.net/releases/8.6/en.php)

23. Form Request Model Lookups and PHP 8.6 Support in Laravel 13.44, [<u>https://laravel-news.com/laravel-13-44-0</u>](https://laravel-news.com/laravel-13-44-0)

24. Laravel 13.44: Form Request Model Lookups & PHP 8.6, [<u>https://msaied.com/articles/form-request-model-lookups-and-php-86-support-in-laravel-1344</u>](https://msaied.com/articles/form-request-model-lookups-and-php-86-support-in-laravel-1344)

25. Laravel 13 on PHP 8.6: What Composer Says Today - NiharDaily, [<u>https://www.nihardaily.com/posts/laravel-13-on-php-86-what-composer-says-today</u>](https://www.nihardaily.com/posts/laravel-13-on-php-86-what-composer-says-today)

26. Ошибка после установки соц сетки - 1С-Битрикс Разработчикам, [<u>https://dev.1c-bitrix.ru/community/forums/forum6/topic51317/</u>](https://dev.1c-bitrix.ru/community/forums/forum6/topic51317/)

27. Быстро удаляем все таблицы в базе данный - Веб-студия КоЛайн, [<u>https://colain.ru/articles/infokoding/bystro-udalyaem-vse-tablitsy-v-baze-dannyy/</u>](https://colain.ru/articles/infokoding/bystro-udalyaem-vse-tablitsy-v-baze-dannyy/)

28. Виджеты \| Главная страница - База знаний Улей HRM, [<u>https://helpdesk.wehive.digital/modules/ithive.homepage/user-guide/04-razdel-glavnaya/widgets.html</u>](https://helpdesk.wehive.digital/modules/ithive.homepage/user-guide/04-razdel-glavnaya/widgets.html)

29. не игрушка. Внедрение корпоративного портала Битрикс24, [<u>https://www.intervolga.ru/blog/bitrix24/bitrix24-is-not-a-toy/</u>](https://www.intervolga.ru/blog/bitrix24/bitrix24-is-not-a-toy/)

30. Мобильное приложение Битрикс24: подробное руководство, [<u>https://delomatika.ru/blog/mobilnoe-prilozhenie-bitriks24/</u>](https://delomatika.ru/blog/mobilnoe-prilozhenie-bitriks24/)

31. 1С-Битрикс Разработчикам - Форум, [<u>https://dev.1c-bitrix.ru/support/forum/forum23/topic41917/</u>](https://dev.1c-bitrix.ru/support/forum/forum23/topic41917/)

32. Фильтры и уведомления живой ленты Битрикс24 \| TRUETECH, [<u>https://truetech.by/websites-bitrix-bitrix24/services/portal/nastrojka-zhivoj-lenty-bitriks24.html</u>](https://truetech.by/websites-bitrix-bitrix24/services/portal/nastrojka-zhivoj-lenty-bitriks24.html)

33. Ошибка после обновления - 1С-Битрикс Разработчикам, [<u>https://dev.1c-bitrix.ru/community/forums/forum23/topic41917/</u>](https://dev.1c-bitrix.ru/community/forums/forum23/topic41917/)

34. Тяжелые запросы в mysql — Admin — Форум - Linux.org.ru, [<u>https://www.linux.org.ru/forum/admin/7747037</u>](https://www.linux.org.ru/forum/admin/7747037)

35. Workplace from Meta to Viva Engage Migration After the Shutdown, [<u>https://migratetovivaengage.com/workplace-from-meta/</u>](https://migratetovivaengage.com/workplace-from-meta/)

36. Meta Discontinues Workplace – Transition to Viva Engage - Intelogy, [<u>https://www.intelogy.co.uk/blog/meta-discontinues-workplace-transition-to-viva-engage/</u>](https://www.intelogy.co.uk/blog/meta-discontinues-workplace-transition-to-viva-engage/)

37. Viva-Powered SharePoint Intranet \| EPC Group, [<u>https://www.epcgroup.net/viva-powered-intranet-sharepoint-guide-2026</u>](https://www.epcgroup.net/viva-powered-intranet-sharepoint-guide-2026)

38. The Big Reset: Goodbye Workplace by Meta, hello Viva Engage, [<u>https://engagesq.com/insights/migrate-from-workplace-by-meta-to-viva/</u>](https://engagesq.com/insights/migrate-from-workplace-by-meta-to-viva/)

39. Boost SharePoint news from organization news sites, [<u>https://support.microsoft.com/en-us/sharepoint/sites-pages/boost-sharepoint-news-from-organization-news-sites</u>](https://support.microsoft.com/en-us/sharepoint/sites-pages/boost-sharepoint-news-from-organization-news-sites)

40. Viva Engage Analytics: New Metrics Comms Teams Should Track, [<u>https://www.shortpoint.com/blog/viva-engage-analytics</u>](https://www.shortpoint.com/blog/viva-engage-analytics)

41. SharePoint News to Viva Engage Cross-Posting: What to Do, [<u>https://www.2tolead.com/insights/sharepoint-news-viva-engage-cross-posting</u>](https://www.2tolead.com/insights/sharepoint-news-viva-engage-cross-posting)

42. SharePoint News Cross-Posting to Viva Engage - Jarbas Horst, [<u>https://www.devjhorst.com/2026/09/sharepoint-news-cross-post-viva-engage.html</u>](https://www.devjhorst.com/2026/09/sharepoint-news-cross-post-viva-engage.html)

43. Cross-post SharePoint news to Viva Engage - Microsoft Support, [<u>https://support.microsoft.com/en-us/sharepoint/pages-in-sharepoint/cross-post-sharepoint-news-to-viva-engage</u>](https://support.microsoft.com/en-us/sharepoint/pages-in-sharepoint/cross-post-sharepoint-news-to-viva-engage)

44. Notifications – Linear Docs, [<u>https://linear.app/docs/notifications</u>](https://linear.app/docs/notifications)

45. How Notification Batching and Digests Actually Work (2026), [<u>https://www.suprsend.com/post/notification-batching-and-digest</u>](https://www.suprsend.com/post/notification-batching-and-digest)

46. Building a batched notification engine - Knock App, [<u>https://knock.app/blog/building-a-batched-notification-engine</u>](https://knock.app/blog/building-a-batched-notification-engine)

47. Linear's notification system treats attention as Abundant. It isn't., [<u>https://medium.com/@arjundesigns/linears-notification-system-treats-attention-as-abundant-it-isn-t-646f5f44b8ae</u>](https://medium.com/@arjundesigns/linears-notification-system-treats-attention-as-abundant-it-isn-t-646f5f44b8ae)

48. System Design: Slack — Enterprise Real-Time Messaging, [<u>https://snowan.gitbook.io/study-notes/ai-blogs/design-slack-messaging-system</u>](https://snowan.gitbook.io/study-notes/ai-blogs/design-slack-messaging-system)

49. Building a Scalable, Sub-Second Alert & Notification Engine - Reddit, [<u>https://www.reddit.com/r/softwarearchitecture/comments/1vcukbl/building_a_scalable_subsecond_alert_notification/</u>](https://www.reddit.com/r/softwarearchitecture/comments/1vcukbl/building_a_scalable_subsecond_alert_notification/)

50. Forwarder (the outbox pattern) \| Watermill \| Event-Driven in Go, [<u>https://watermill.io/advanced/forwarder/</u>](https://watermill.io/advanced/forwarder/)

51. SQL (PostgreSQL, MySQL) \| Watermill \| Event-Driven in Go, [<u>https://watermill.io/pubsubs/sql/</u>](https://watermill.io/pubsubs/sql/)

52. Event Sourcing: CDC vs. Outbox Pattern, [<u>https://marcelsud.me/en/event-sourcing-cdc-vs-outbox-pattern/</u>](https://marcelsud.me/en/event-sourcing-cdc-vs-outbox-pattern/)

53. CDC for Microservices: Event-Driven Architectures - Conduktor, [<u>https://www.conduktor.io/glossary/cdc-for-microservices-event-driven-architectures</u>](https://www.conduktor.io/glossary/cdc-for-microservices-event-driven-architectures)

54. NATS vs Kafka for Backend Messaging - Encore, [<u>https://encore.dev/articles/nats-vs-kafka?utm_source=theconsensus.dev&utm_medium=referral</u>](https://encore.dev/articles/nats-vs-kafka?utm_source=theconsensus.dev&utm_medium=referral)

55. Transactional Outbox vs. Event Sourcing: What's the Difference and, [<u>https://tacetra.com/blogs/transactional-outbox-vs-event-sourcing-whats-the-difference-and-when-should-you-use-each/</u>](https://tacetra.com/blogs/transactional-outbox-vs-event-sourcing-whats-the-difference-and-when-should-you-use-each/)

56. CQRS Pattern vs Event Sourcing: Practical Architecture Guide, [<u>https://www.alekseialeinikov.com/en/blog/topics/architecture/cqrs-pattern-and-event-sourcing</u>](https://www.alekseialeinikov.com/en/blog/topics/architecture/cqrs-pattern-and-event-sourcing)

57. The Outbox Pattern: Reliable Events Without Distributed Transactions, [<u>https://www.alekseialeinikov.com/en/blog/topics/architecture/transactional-outbox-pattern</u>](https://www.alekseialeinikov.com/en/blog/topics/architecture/transactional-outbox-pattern)

58. Transactional outbox pattern vs Event Sourcing - Stack Overflow, [<u>https://stackoverflow.com/questions/72970534/transactional-outbox-pattern-vs-event-sourcing</u>](https://stackoverflow.com/questions/72970534/transactional-outbox-pattern-vs-event-sourcing)

59. Documentation: 19: 24.1. Routine Vacuuming - PostgreSQL, [<u>https://www.postgresql.org/docs/current/routine-vacuuming.html</u>](https://www.postgresql.org/docs/current/routine-vacuuming.html)

60. Accumulation of files in pg_repslot folder in PostgreSQL + Debezium, [<u>https://stackoverflow.com/questions/76393802/accumulation-of-files-in-pg-repslot-folder-in-postgresql-debezium</u>](https://stackoverflow.com/questions/76393802/accumulation-of-files-in-pg-repslot-folder-in-postgresql-debezium)

61. Apache Kafka® KRaft Abandons the Zoo(Keeper): Part 3, [<u>https://instaclustr.medium.com/apache-kafka-kraft-abandons-the-zoo-keeper-part-3-maximum-partitions-and-conclusions-cea67fa34dd6</u>](https://instaclustr.medium.com/apache-kafka-kraft-abandons-the-zoo-keeper-part-3-maximum-partitions-and-conclusions-cea67fa34dd6)

62. An Architect's Guide to Event Monitoring - Salesforce, [<u>https://www.salesforce.com/blog/architect-guide-event-monitoring/</u>](https://www.salesforce.com/blog/architect-guide-event-monitoring/)

63. Complete Guide to Salesforce Shield, [<u>https://www.salesforceben.com/salesforce-shield/</u>](https://www.salesforceben.com/salesforce-shield/)

64. Custom implementations of CloudTrail log file integrity validation, [<u>https://docs.aws.amazon.com/awscloudtrail/latest/userguide/cloudtrail-log-file-custom-validation.html</u>](https://docs.aws.amazon.com/awscloudtrail/latest/userguide/cloudtrail-log-file-custom-validation.html)

65. How do you prove an audit log was not edited? - Safeguard.sh, [<u>https://safeguard.sh/resources/blog/prove-an-audit-log-was-not-edited-cloudtrail-digests-object-lock</u>](https://safeguard.sh/resources/blog/prove-an-audit-log-was-not-edited-cloudtrail-digests-object-lock)

66. S3 audit log streaming with OpenID Connect expands to GHE.com, [<u>https://github.blog/changelog/2026-11-19-s3-audit-log-streaming-with-openid-connect-expands-to-ghe-com/</u>](https://github.blog/changelog/2026-11-19-s3-audit-log-streaming-with-openid-connect-expands-to-ghe-com/)

67. Streaming the audit log for your enterprise - GitHub Docs, [<u>https://docs.github.com/enterprise-cloud@latest/admin/monitoring-activity-in-your-enterprise/reviewing-audit-logs-for-your-enterprise/streaming-the-audit-log-for-your-enterprise</u>](https://docs.github.com/enterprise-cloud@latest/admin/monitoring-activity-in-your-enterprise/reviewing-audit-logs-for-your-enterprise/streaming-the-audit-log-for-your-enterprise)

68. immudb - immutable database based on zero trust, SQL/Key-Value, [<u>https://github.com/codenotary/immudb</u>](https://github.com/codenotary/immudb)

69. Salesforce Event Monitoring Detection Guide, [<u>https://nhimg.org/salesforce-event-monitoring-guide</u>](https://nhimg.org/salesforce-event-monitoring-guide)

70. Building Tamper-Proof Audit Trails: A Deep Dive into Cryptographic, [<u>https://dev.to/veritaschain/building-tamper-proof-audit-trails-a-deep-dive-into-cryptographic-evidence-for-trading-disputes-26kd</u>](https://dev.to/veritaschain/building-tamper-proof-audit-trails-a-deep-dive-into-cryptographic-evidence-for-trading-disputes-26kd)

71. Proving Data Is Gone: Crypto-Shredding, Backups and the EDPB's, [<u>https://oten.com/news/proving-data-is-gone-crypto-shredding-backups-and-the-edpbs-erasure-findings</u>](https://oten.com/news/proving-data-is-gone-crypto-shredding-backups-and-the-edpbs-erasure-findings)

72. Crypto-Shredding: The Technical Foundation for Reconciling GDPR, [<u>https://veritaschain.org/blog/posts/2026-01-18-crypto-shredding-gdpr-mifid-ii-reconciliation/</u>](https://veritaschain.org/blog/posts/2026-01-18-crypto-shredding-gdpr-mifid-ii-reconciliation/)

73. Уничтожение персональных данных: как соблюсти новые, [<u>https://profkadrovik.ru/articles/office-work/unichtozhenie-personalnykh-dannykh-kak-soblyusti-novye-trebovaniya-23-m3/</u>](https://profkadrovik.ru/articles/office-work/unichtozhenie-personalnykh-dannykh-kak-soblyusti-novye-trebovaniya-23-m3/)

74. Meta Workplace Shutting Down: Impact on Businesses - Mimecast, [<u>https://www.mimecast.com/blog/meta-workplace-shutting-down/</u>](https://www.mimecast.com/blog/meta-workplace-shutting-down/)

75. Salesforce Event Monitoring Setup for Threat Detection - Flosum, [<u>https://www.flosum.com/blog/salesforce-event-monitoring-threat-detection</u>](https://www.flosum.com/blog/salesforce-event-monitoring-threat-detection)

76. CloudTrail log file integrity test - Monitoring, Logging, and Remediation, [<u>https://trustedinstitute.com/concept/aws-sysops-administrator-associate/monitoring-logging-remediation/cloudtrail-log-file-integrity/</u>](https://trustedinstitute.com/concept/aws-sysops-administrator-associate/monitoring-logging-remediation/cloudtrail-log-file-integrity/)

77. How do you stream GitHub audit and git events to your own system?, [<u>https://safeguard.sh/resources/blog/stream-github-audit-and-git-events-to-your-own-storage</u>](https://safeguard.sh/resources/blog/stream-github-audit-and-git-events-to-your-own-storage)

78. NATS JetStream vs Kafka — lightweight messaging for, [<u>https://marcinzygmunt.pl/blog/nats-jetstream-vs-kafka-lightweight-messaging-for-microservices-and-ai-agents/</u>](https://marcinzygmunt.pl/blog/nats-jetstream-vs-kafka-lightweight-messaging-for-microservices-and-ai-agents/)

79. Apache Kafka vs. NATS: Differences & Comparison \| AutoMQ Blog, [<u>https://www.automq.com/blog/apache-kafka-vs-nats-differences-amp-comparison</u>](https://www.automq.com/blog/apache-kafka-vs-nats-differences-amp-comparison)

80. PHP 8.6 & Laravel 13.43 Release Guide for Web Apps 2026, [<u>https://ideatewebsolutions.com/blog/php-8-6-laravel-13-43-release-features-upgrade-guide-2026</u>](https://ideatewebsolutions.com/blog/php-8-6-laravel-13-43-release-features-upgrade-guide-2026)

81. What's new in PHP 8.6 - stitcher.io, [<u>https://stitcher.io/blog/new-in-php-86</u>](https://stitcher.io/blog/new-in-php-86)

82. News Feed The Celebrity Problem - KodeKloud, [<u>https://notes.kodekloud.com/docs/System-Design-for-Interview-Prep/Fan-Out-One-Event-Many-Readers/News-Feed-The-Celebrity-Problem/page</u>](https://notes.kodekloud.com/docs/System-Design-for-Interview-Prep/Fan-Out-One-Event-Many-Readers/News-Feed-The-Celebrity-Problem/page)

83. Scaling Feeds: Redis, Fan-Out, and the Lady Gaga Problem, [<u>https://dev.to/doogal/scaling-feeds-redis-fan-out-and-the-lady-gaga-problem-54ml</u>](https://dev.to/doogal/scaling-feeds-redis-fan-out-and-the-lady-gaga-problem-54ml)

84. Twitter News Feed System Design Interview: Fan-Out, Celebrities, [<u>https://spacecomplexity.ai/blog/twitter-news-feed-system-design-interview</u>](https://spacecomplexity.ai/blog/twitter-news-feed-system-design-interview)

85. Keyset pagination with ordering in postgres - sql - Stack Overflow, [<u>https://stackoverflow.com/questions/77337252/keyset-pagination-with-ordering-in-postgres</u>](https://stackoverflow.com/questions/77337252/keyset-pagination-with-ordering-in-postgres)

86. Why You Should Avoid LIMIT OFFSET for Pagination in PostgreSQL, [<u>https://eagleeye.com/blog/why-you-should-avoid-limit-offset-for-pagination-in-postgresql</u>](https://eagleeye.com/blog/why-you-should-avoid-limit-offset-for-pagination-in-postgresql)

87. PostgreSQL ignores pg_trgm GIN indexes when Row Level Security, [<u>https://stackoverflow.com/questions/63008838/postgresql-ignores-pg-trgm-gin-indexes-when-row-level-security-is-enabled-and-no</u>](https://stackoverflow.com/questions/63008838/postgresql-ignores-pg-trgm-gin-indexes-when-row-level-security-is-enabled-and-no)

88. Re: GIST/GIN index not used with Row Level Security - PostgreSQL, [<u>https://www.postgresql.org/message-id/CAGrP7a3PwDYJhPe53yE6pBPPNxk2Ve4n%2BdPQMS1HcBU6swXYfA%40mail.gmail.com</u>](https://www.postgresql.org/message-id/CAGrP7a3PwDYJhPe53yE6pBPPNxk2Ve4n%2BdPQMS1HcBU6swXYfA%40mail.gmail.com)

89. Strange performance issue with a simple RLS policy : r/PostgreSQL, [<u>https://www.reddit.com/r/PostgreSQL/comments/1luo8il/strange_performance_issue_with_a_simple_rls_policy/</u>](https://www.reddit.com/r/PostgreSQL/comments/1luo8il/strange_performance_issue_with_a_simple_rls_policy/)

90. Re: GIST/GIN index not used with Row Level Security - PostgreSQL, [<u>https://www.postgresql.org/message-id/CAGrP7a2kQ5vVUE%3D46xPU1LLJJ2GuYSREWsTY49WbfPV6R0sM3g%40mail.gmail.com</u>](https://www.postgresql.org/message-id/CAGrP7a2kQ5vVUE%3D46xPU1LLJJ2GuYSREWsTY49WbfPV6R0sM3g%40mail.gmail.com)

91. Postgres Full-Text Search (2026): tsvector, GIN, Ranking, Go API, [<u>https://encore.dev/articles/postgres-full-text-search</u>](https://encore.dev/articles/postgres-full-text-search)

92. postgresql-full-text-search.md - GitHub, [<u>https://github.com/microsoft/postgres-skills/blob/main/plugin/skills/postgresql-best-practices/references/postgresql-full-text-search.md</u>](https://github.com/microsoft/postgres-skills/blob/main/plugin/skills/postgresql-best-practices/references/postgresql-full-text-search.md)

93. Postgres Full-Text Search Instead of Elasticsearch - Prisma, [<u>https://www.prisma.io/blog/you-dont-need-elasticsearch-postgres-already-has-full-text-search</u>](https://www.prisma.io/blog/you-dont-need-elasticsearch-postgres-already-has-full-text-search)

94. Postgres Full Text Search (2026): Ranking, Typos, Limits \| SevyDevy, [<u>https://www.sevydevy.com/learn/postgres-full-text-search</u>](https://www.sevydevy.com/learn/postgres-full-text-search)

95. What's New in PostgreSQL 19: REPACK CONCURRENTLY, [<u>https://www.mertozen.com/en/blog/postgresql-19-yenilikleri-repack-sequence-replication-wait</u>](https://www.mertozen.com/en/blog/postgresql-19-yenilikleri-repack-sequence-replication-wait)

96. PostgreSQL Row-Level Security \| TiDB Docs, [<u>https://docs.pingcap.com/tidbcloud/pg-row-level-security/</u>](https://docs.pingcap.com/tidbcloud/pg-row-level-security/)

97. PostgreSQL BYPASSRLS: who bypasses row-level security?, [<u>https://now-next.nl/en/insights/postgresql-bypassrls-who-bypasses-row-level-security/</u>](https://now-next.nl/en/insights/postgresql-bypassrls-who-bypasses-row-level-security/)

98. Row-Level Security Policy: Prevent RLS Bypass and Enforce Tenant, [<u>https://atlasgo.io/guides/rls-policy</u>](https://atlasgo.io/guides/rls-policy)

99. Is a SECURITY DEFINER function safe? Set search_path first, [<u>https://safeguard.sh/resources/blog/security-definer-function-search-path-postgresql</u>](https://safeguard.sh/resources/blog/security-definer-function-search-path-postgresql)

100. Why include \`pg_temp\` in \`search_path\` at all when using, [<u>https://stackoverflow.com/questions/72139306/why-include-pg-temp-in-search-path-at-all-when-using-security-definer</u>](https://stackoverflow.com/questions/72139306/why-include-pg-temp-in-search-path-at-all-when-using-security-definer)

101. Full-Text Search in PostgreSQL With EF Core - Milan Jovanović, [<u>https://milanjovanovic.tech/blog/postgresql-full-text-search-ef-core</u>](https://milanjovanovic.tech/blog/postgresql-full-text-search-ef-core)

102. Problem Details for HTTP APIs, [<u>https://greenbytes.de/tech/webdav/rfc9457.pdf</u>](https://greenbytes.de/tech/webdav/rfc9457.pdf)

103. RFC 9457: A Standard Shape for HTTP API Errors - Alex Sikand, [<u>https://alexsikand.com/blog/rfc-9457-problem-details-for-http-apis</u>](https://alexsikand.com/blog/rfc-9457-problem-details-for-http-apis)

104. PostgreSQL ON CONFLICT: upsert syntax and examples - DB Pro, [<u>https://www.dbpro.app/learn/postgres/guides/on-conflict</u>](https://www.dbpro.app/learn/postgres/guides/on-conflict)

105. PostgreSQL 19 ON CONFLICT DO SELECT - Atomic Get-or-Create, [<u>https://neon.com/postgresql/postgresql-19/on-conflict-do-select</u>](https://neon.com/postgresql/postgresql-19/on-conflict-do-select)

106. Viva Glint: Ask the Expert series - Microsoft Adoption, [<u>https://adoption.microsoft.com/files/viva/glint/ask-the-experts/Viva-Glint-Ask-the-Experts-series-Jun112024.pdf</u>](https://adoption.microsoft.com/files/viva/glint/ask-the-experts/Viva-Glint-Ask-the-Experts-series-Jun112024.pdf)

107. Viva Glint review: the licence rules and privacy settings to check, [<u>https://culturro.com/hr-software/employee-engagement/viva-glint/</u>](https://culturro.com/hr-software/employee-engagement/viva-glint/)

108. pg_current_xact_id.md - ryogrid/create_pg_super_document - GitHub, [<u>https://github.com/ryogrid/create_pg_super_document/blob/master/generated_docs/p/pg_current_xact_id.md</u>](https://github.com/ryogrid/create_pg_super_document/blob/master/generated_docs/p/pg_current_xact_id.md)

109. How to Implement the Outbox Pattern in Go and PostgreSQL, [<u>https://www.freecodecamp.org/news/how-to-implement-the-outbox-pattern-in-go-and-postgresql/</u>](https://www.freecodecamp.org/news/how-to-implement-the-outbox-pattern-in-go-and-postgresql/)

110. How Do I Implement Exponential Backoff with Jitter - Prismatic.io, [<u>https://prismatic.io/blog/how-do-i-implement-exponential-backoff-with-jitter/</u>](https://prismatic.io/blog/how-do-i-implement-exponential-backoff-with-jitter/)

111. Exponential backoff with jitter for retries · Issue \#581 · unjs/ofetch, [<u>https://github.com/unjs/ofetch/issues/581</u>](https://github.com/unjs/ofetch/issues/581)

112. A 100-Line Retry-with-Exponential-Backoff and Jitter for TypeScript, [<u>https://dev.to/gabrielanhaia/a-100-line-retry-with-exponential-backoff-and-jitter-for-typescript-38mg</u>](https://dev.to/gabrielanhaia/a-100-line-retry-with-exponential-backoff-and-jitter-for-typescript-38mg)

113. PHP 8.6 gives Laravel and async workers new runtime options, [<u>https://www.elrincondeisma.com/en/blog/php-86-laravel-workers-asincronos</u>](https://www.elrincondeisma.com/en/blog/php-86-laravel-workers-asincronos)

114. Postgres Vacuum Explained: Autovacuum, Bloat and Tuning, [<u>https://www.snowflake.com/en/blog/engineering/tuning-postgres-vacuum/</u>](https://www.snowflake.com/en/blog/engineering/tuning-postgres-vacuum/)

115. PostgreSQL bloat after VACUUM: why it happens, and how to fix it, [<u>https://www.red-gate.com/simple-talk/databases/postgresql/postgresql-bloat-after-vacuum/</u>](https://www.red-gate.com/simple-talk/databases/postgresql/postgresql-bloat-after-vacuum/)

116. Documentation: 19: 5.13. Table Partitioning - PostgreSQL, [<u>https://www.postgresql.org/docs/current/ddl-partitioning.html</u>](https://www.postgresql.org/docs/current/ddl-partitioning.html)

117. Table partitioning \| PostgreSQL Mastery \| DBHelm Learn, [<u>https://dbhelm.com/learn/postgresql/lessons/partitioning</u>](https://dbhelm.com/learn/postgresql/lessons/partitioning)

118. 5 Postgres HOT Updates & Fillfactor Tricks to Cut Bloat - Medium, [<u>https://medium.com/@jickpatel611/5-postgres-hot-updates-fillfactor-tricks-to-cut-bloat-028604904143</u>](https://medium.com/@jickpatel611/5-postgres-hot-updates-fillfactor-tricks-to-cut-bloat-028604904143)

119. PostgreSQL Index Usage and Optimization - myDBA.dev, [<u>https://mydba.dev/blog/postgres-index-usage-optimization</u>](https://mydba.dev/blog/postgres-index-usage-optimization)

120. 3.0.0 \| AsyncAPI Initiative for event-driven APIs, [<u>https://www.asyncapi.com/docs/reference/specification/v3.0.0</u>](https://www.asyncapi.com/docs/reference/specification/v3.0.0)

121. spec/examples/application-headers-asyncapi.yml at master - GitHub, [<u>https://github.com/asyncapi/spec/blob/master/examples/application-headers-asyncapi.yml</u>](https://github.com/asyncapi/spec/blob/master/examples/application-headers-asyncapi.yml)

122. How Many Subjects Should a NATS JetStream Stream Have?, [<u>https://www.synadia.com/blog/how-many-subjects-jetstream-stream</u>](https://www.synadia.com/blog/how-many-subjects-jetstream-stream)

123. Scaling and peer management - NATS Documentation, [<u>https://docs.nats.io/learn/clustering/scaling-and-peers</u>](https://docs.nats.io/learn/clustering/scaling-and-peers)

124. NATS clustering in production: five failure patterns, [<u>https://perun.au/insights/nats-clustering-production/</u>](https://perun.au/insights/nats-clustering-production/)

125. Designing NATS JetStream for per-tenant FIFO processing - Synadia, [<u>https://www.synadia.com/blog/nats-jetstream-per-tenant-fifo-processing</u>](https://www.synadia.com/blog/nats-jetstream-per-tenant-fifo-processing)

126. Designing NATS Subject Schemas - John Weldon, [<u>https://johnweldon.com/writing/nats/subject-design/</u>](https://johnweldon.com/writing/nats/subject-design/)

127. Subject-Mapped Partitions (CLI) - NATS by Example, [<u>https://natsbyexample.com/examples/jetstream/partitions/cli/</u>](https://natsbyexample.com/examples/jetstream/partitions/cli/)

128. Subject mapping and transforms \| NATS Documentation, [<u>https://docs.nats.io/learn/jetstream/subject-mapping</u>](https://docs.nats.io/learn/jetstream/subject-mapping)

129. NATS Streams Without Limits: What It Means and How to Fix It, [<u>https://www.synadia.com/insights/checks/nats-streams-without-limits</u>](https://www.synadia.com/insights/checks/nats-streams-without-limits)

130. how to integrate message broker (Nats) with laravel? - Stack Overflow, [<u>https://stackoverflow.com/questions/58686357/how-to-integrate-message-broker-nats-with-laravel</u>](https://stackoverflow.com/questions/58686357/how-to-integrate-message-broker-nats-with-laravel)

131. basis-company/nats - Packagist, [<u>https://packagist.org/packages/basis-company/</u>](https://packagist.org/packages/basis-company/)

132. Kafka vs NATS JetStream \| Blog Notes, [<u>https://blog.vitalvas.com/post/2025/11/06/kafka-vs-nats-jetstream/</u>](https://blog.vitalvas.com/post/2025/11/06/kafka-vs-nats-jetstream/)

133. Kafka vs NATS JetStream (and RabbitMQ): How to Choose - OSSeva, [<u>https://www.osseva.io/blog/kafka-vs-nats</u>](https://www.osseva.io/blog/kafka-vs-nats)

134. When Good Correlation is Not Enough - Haki Benita, [<u>https://hakibenita.com/postgresql-correlation-brin-multi-minmax</u>](https://hakibenita.com/postgresql-correlation-brin-multi-minmax)

135. PostgreSQL BRIN Indexes for Time-Ordered Tables - JusDB, [<u>https://www.jusdb.com/blog/postgresql-brin-indexes-time-ordered-tables</u>](https://www.jusdb.com/blog/postgresql-brin-indexes-time-ordered-tables)

136. Indexes in PostgreSQL — 9 (BRIN) - Postgres Professional, [<u>https://postgrespro.com/blog/pgsql/5967830</u>](https://postgrespro.com/blog/pgsql/5967830)

137. The dangers of Postgres subtransactions - PlanetScale, [<u>https://planetscale.com/blog/the-dangers-of-postgres-subtransactions</u>](https://planetscale.com/blog/the-dangers-of-postgres-subtransactions)

138. Exploring the Limitations of Postgres Partitioning: Lessons Learned, [<u>https://dev.to/nightbird07/exploring-the-limitations-of-postgres-partitioning-lessons-learned-and-best-practices-5cj9</u>](https://dev.to/nightbird07/exploring-the-limitations-of-postgres-partitioning-lessons-learned-and-best-practices-5cj9)

139. Attach and detach a partition - PolarDB - 阿里云文档 - Alibaba Cloud, [<u>https://help.aliyun.com/en/polardb/polardb-for-postgresql/attach-detach-partitions-o</u>](https://help.aliyun.com/en/polardb/polardb-for-postgresql/attach-detach-partitions-o)

140. Using ALTER TABLE DETACH PARTITION CONCURRENTLY, [<u>https://www.postgresql.org/message-id/BL0PR03MB40015668F50A4DDA59390AE5FAE32%40BL0PR03MB4001.namprd03.prod.outlook.com</u>](https://www.postgresql.org/message-id/BL0PR03MB40015668F50A4DDA59390AE5FAE32%40BL0PR03MB4001.namprd03.prod.outlook.com)

141. How to set permissions on partitioned table in Postgres (v. 15), [<u>https://stackoverflow.com/questions/79668029/how-to-set-permissions-on-partitioned-table-in-postgres-v-15</u>](https://stackoverflow.com/questions/79668029/how-to-set-permissions-on-partitioned-table-in-postgres-v-15)

142. COPY TO JSON in PostgreSQL 19: Export Tables - Chat2DB, [<u>https://chat2db.ai/resources/blog/postgres-copy-to-json</u>](https://chat2db.ai/resources/blog/postgres-copy-to-json)

143. Amazon S3 Security Part 3: Data Integrity Features - Druva, [<u>https://www.druva.com/blog/amazon-s3-security-part-3-data-integrity</u>](https://www.druva.com/blog/amazon-s3-security-part-3-data-integrity)

144. Is it safe to drop a partition just after detaching it concurrently?, [<u>https://stackoverflow.com/questions/78299366/is-it-safe-to-drop-a-partition-just-after-detaching-it-concurrently</u>](https://stackoverflow.com/questions/78299366/is-it-safe-to-drop-a-partition-just-after-detaching-it-concurrently)

145. RFC 8785: JSON Canonicalization Scheme (JCS) - hjp, [<u>https://www.hjp.at/doc/rfc/rfc8785.pdf</u>](https://www.hjp.at/doc/rfc/rfc8785.pdf)

146. Закон о персональных данных: что изменилось в 2025 году и как, [<u>https://b-152.ru/zakon-o-personalnyh-dannyh-2025</u>](https://b-152.ru/zakon-o-personalnyh-dannyh-2025)

147. Персональные данные 2026: локализация, уведомления, [<u>https://pr-cy.ru/news/p/10608-novye-trebovaniya-personal-dannye</u>](https://pr-cy.ru/news/p/10608-novye-trebovaniya-personal-dannye)

148. Уничтожение персональных данных: какие документы обязан, [<u>https://www.klerk.ru/blogs/data-sec/681468/</u>](https://www.klerk.ru/blogs/data-sec/681468/)

149. Требования законодательства к уничтожению персональных, [<u>https://www.audar-info.ru/material/catalogArticle/view/type_id/1/cat_id/1/id/87113/print/Y/</u>](https://www.audar-info.ru/material/catalogArticle/view/type_id/1/cat_id/1/id/87113/print/Y/)

150. Приказ Роскомнадзора №140 от 19.06.2025 «Об утверждении, [<u>https://hub.zlonov.ru/laws/%D0%9F%D1%80%D0%B8%D0%BA%D0%B0%D0%B7%D1%8B-%D0%A0%D0%BE%D1%81%D0%BA%D0%BE%D0%BC%D0%BD%D0%B0%D0%B4%D0%B7%D0%BE%D1%80%D0%B0/%D0%9F%D1%80%D0%B8%D0%BA%D0%B0%D0%B7-%D0%A0%D0%BE%D1%81%D0%BA%D0%BE%D0%BC%D0%BD%D0%B0%D0%B4%D0%B7%D0%BE%D1%80%D0%B0-%E2%84%96140-%D0%BE%D1%82-19.06.2025</u>](https://hub.zlonov.ru/laws/%D0%9F%D1%80%D0%B8%D0%BA%D0%B0%D0%B7%D1%8B-%D0%A0%D0%BE%D1%81%D0%BA%D0%BE%D0%BC%D0%BD%D0%B0%D0%B4%D0%B7%D0%BE%D1%80%D0%B0/%D0%9F%D1%80%D0%B8%D0%BA%D0%B0%D0%B7-%D0%A0%D0%BE%D1%81%D0%BA%D0%BE%D0%BC%D0%BD%D0%B0%D0%B4%D0%B7%D0%BE%D1%80%D0%B0-%E2%84%96140-%D0%BE%D1%82-19.06.2025)

151. Общий порядок обезличивания персональных данных, [<u>https://its.1c.ru/db/content/bizlegsup/src/4060801\_%D1%82\_%D0%BE%D0%B1%D0%B5%D0%B7%D0%BB\_%D0%BF%D0%B4\_%D0%BE%D0%B1%D1%89.htm</u>](https://its.1c.ru/db/content/bizlegsup/src/4060801_%D1%82_%D0%BE%D0%B1%D0%B5%D0%B7%D0%BB_%D0%BF%D0%B4_%D0%BE%D0%B1%D1%89.htm)

152. The Regulatory Paradox That Finally Has a Solution: Deleting Data, [<u>https://medium.com/@veritaschain/the-regulatory-paradox-that-finally-has-a-solution-deleting-data-you-cant-delete-fdf138f15e55</u>](https://medium.com/@veritaschain/the-regulatory-paradox-that-finally-has-a-solution-deleting-data-you-cant-delete-fdf138f15e55)

153. GDPR Art. 17 — Right to erasure - Compliance Audit, [<u>https://compliance-audit.info/rules/gdpr-art-17-erasure</u>](https://compliance-audit.info/rules/gdpr-art-17-erasure)

154. GDPR Erasure Without Breaking Your Data - ObjectsGrid, [<u>https://objectsgrid.com/blog/gdpr-right-to-erasure-crypto-shredding/</u>](https://objectsgrid.com/blog/gdpr-right-to-erasure-crypto-shredding/)

155. GDPR Right to Erasure \| Cryptographic Proof - TeamSync, [<u>https://teamsync.com/compliance/gdpr-art-17</u>](https://teamsync.com/compliance/gdpr-art-17)

156. [<u>https://rkn-ok.ru/baza-znanij/statya-6-152-fz-usloviya-obrabotki</u>](https://rkn-ok.ru/baza-znanij/statya-6-152-fz-usloviya-obrabotki)

157. Debug Laravel Reverb and Pusher Broadcasts Locally - Buggregator, [<u>https://buggregator.dev/features/broadcast-events</u>](https://buggregator.dev/features/broadcast-events)

158. PusherBroadcaster max channels per call limit \#42269 - GitHub, [<u>https://github.com/laravel/framework/issues/42269</u>](https://github.com/laravel/framework/issues/42269)

159. Index of /kazuko.dev-crane.com/vendor/laravel/reverb/src/Protocols, [<u>https://dev-crane.com/kazuko.dev-crane.com/vendor/laravel/reverb/src/Protocols/Pusher/Http/Controllers/?MD</u>](https://dev-crane.com/kazuko.dev-crane.com/vendor/laravel/reverb/src/Protocols/Pusher/Http/Controllers/?MD)

160. Pusher error: The data content of this event exceeds the allowed, [<u>https://stackoverflow.com/questions/73138690/pusher-error-the-data-content-of-this-event-exceeds-the-allowed-maximum-10240</u>](https://stackoverflow.com/questions/73138690/pusher-error-the-data-content-of-this-event-exceeds-the-allowed-maximum-10240)

161. Laravel Event exceeds Pusher allowed limit - php - Stack Overflow, [<u>https://stackoverflow.com/questions/51147924/laravel-event-exceeds-pusher-allowed-limit</u>](https://stackoverflow.com/questions/51147924/laravel-event-exceeds-pusher-allowed-limit)

162. Laravel Reverb, Payload too large? - Laracasts, [<u>https://laracasts.com/discuss/channels/reverb/laravel-reverb-payload-too-large</u>](https://laracasts.com/discuss/channels/reverb/laravel-reverb-payload-too-large)

163. Laravel Reverb \| Laravel 12.x - The clean stack for Artisans and agents, [<u>https://laravel.com/framework/docs/12.x/reverb</u>](https://laravel.com/framework/docs/12.x/reverb)

164. Scaling Laravel Reverb WebSockets in Production - Mohamed Said, [<u>https://msaied.com/articles/laravel-reverb-in-production-scaling-websockets-beyond-a-single-server</u>](https://msaied.com/articles/laravel-reverb-in-production-scaling-websockets-beyond-a-single-server)

165. Scaling Laravel Reverb Horizontally in Production - Mohamed Said, [<u>https://msaied.com/articles/laravel-reverb-websocket-scaling-channels-presence-and-horizontal-deployment</u>](https://msaied.com/articles/laravel-reverb-websocket-scaling-channels-presence-and-horizontal-deployment)

166. Laravel Reverb WebSocket not working with autoscaling enabled, [<u>https://stackoverflow.com/questions/79610690/laravel-reverb-websocket-not-working-with-autoscaling-enabled</u>](https://stackoverflow.com/questions/79610690/laravel-reverb-websocket-not-working-with-autoscaling-enabled)

167. Pusher Channels Docs \| How to terminate user connections, [<u>https://pusher.com/docs/channels/server_api/terminating-user-connections/</u>](https://pusher.com/docs/channels/server_api/terminating-user-connections/)

168. Supabase RLS: when (select auth.uid()) helps, measured \| Now-Next, [<u>https://now-next.nl/en/insights/supabase-rls-select-auth-uid-performance/</u>](https://now-next.nl/en/insights/supabase-rls-select-auth-uid-performance/)
