# 08. Deep Research Report: Corporate Messenger & Entity-Bound Discussions

Подсистема корпоративного мессенджера и контекстных обсуждений сущностей FlexCRM реализуется в макро-клетке apps/comms-social (модули modules/comms-social/Messenger и modules/comms-social/EntityDiscussions, PG-схема comms, L1 DB-per-account acc\_\<hex\>) поверх пакета axiomasoft/chatom версии "1.0.0" и Laravel Reverb (:8081). Архитектура опирается на 3 статических функциональных Space с изолированными префиксами таблиц (chatom_msg\_\*, chatom_ent\_\*, chatom_omni\_\*) в схеме comms без ALTER vendor-таблиц (O1–O8), строгую L2-изоляцию компаний холдинга через host-таблицы с ENABLE + FORCE ROW LEVEL SECURITY под ролью comms_runtime, серверно-принудительную live-ревокацию WebSocket через ротацию имени канала v\<acl_version\> в связке с UsersTerminateController, модель последовательных дельт (last_message_seq - last_read_seq) и разреженных подписок comms.msg_entity_subscriptions (удерживающую расчёт бейджа в пределах SLO \< 50 ms при 50 000 доступных сделок), 4-уровневый структурный барьер для омниканальных internal_whisper, Pre-Retrieval Dual-Narrowing для KnowKitDurableAgentHandler и fail-closed оркестратор стирания 152-ФЗ/GDPR с обработкой HTTP 423 Locked (Legal Hold 402-ФЗ).

Ключевое ограничение протокола Pusher v7 и Laravel Reverb подтверждено спецификацией протокола и кодом сервера: событие pusher:unsubscribe существует исключительно в направлении Client → Server<sup>1</sup>, поэтому сервер не способен точечно отписать один сокет от одного private-канала без разрыва всех соединений пользователя через POST /apps/{appId}/users/{userId}/terminate_connections<sup>4</sup>. Опора только на клиентское событие disposition = 'clear' оставляет окно утечки при задержке или модификации клиента; гарантировать 0 байт новых сообщений после отзыва прав позволяет исключительно серверная ротация имени канала по acl_version с сериализацией в PostgreSQL 19 (FOR SHARE vs FOR NO KEY UPDATE), дополненная terminate_connections при смене active_role_id. Второе системное ограничение — Chatom\Tenancy\TenantContext не добавляет company_id/tenant_id в SQL, а в пакете отсутствуют pruner для chatom\_\*\_agent_reply_changes, TTL/retention и subject-level GDPR orchestrator: эти контуры реализуются в host-слое comms.msg\_\* с выделением продуктово-нейтральных SPI в кандидаты upstream-PR. Оценочные профили памяти и блоата (Redis ~67.2 MB, Reverb ~195–391 MB, дельты AI ~60.35 GB/год без pruner) являются инженерными расчётами с явно зафиксированными допущениями и подлежат верификации нагрузочным прогоном на PHP 8.6 + PostgreSQL 19 в рамках Phase 06<sup>6</sup>.

## Конкурентный и SOTA-бенчмарк эталонных систем

Инженерный разбор восьми референсных продуктов (объединяющих семь запрошенных архитектурных классов) фиксирует модели данных, протоколы WS, синхронизацию ACL, омниканальные паттерны и подтверждённые антипаттерны, заблокированные в FlexCRM.

| **Система** | **Модель данных, WS, ACL и масштабирование** | **Паттерны для переноса в FlexCRM** | **Фатальные баги и антипаттерны (исключить)** |
|----|----|----|----|
| **Bitrix24** (Messenger + комментарии сущностей) | Связывает участников чата CRM-сущности с полем OBSERVERS: добавление в чат автоматически добавляет сотрудника наблюдателем в карточку, а снятие наблюдателя удаляет из чата<sup>7</sup>. Руководители отделов принудительно видят задачи подчинённых<sup>8</sup>. Комментарии таймлайна хранятся отдельно от IM-чатов<sup>10</sup>. | Встроенная вкладка обсуждения в карточке сделки/задачи; требование базового права чтения сущности как предусловие участия в обсуждении<sup>7</sup>; визуальное отделение внутренних комментариев от клиентских активностей<sup>11</sup>. | **Асимметричный дрейф ACL:** удаление из чата оставляет сотрудника в OBSERVERS карточки<sup>7</sup>; мутация прав сущности из мессенджера разрушает единый источник истины; избыточные уведомления наблюдателям (требующие перехвата событий очереди отправки<sup>13</sup>) и дублирование ленты между чатом задачи и CRM-таймлайном<sup>12</sup>. |
| **Slack** (Unified Grid + Flannel + Connect) | По публикациям Slack Engineering платформа мигрировала к org-wide архитектуре Unified Grid (Vitess-шардирование сообщений по channel_id, кэш Flannel, лимит 50 релевантных workspace для админов)<sup>14</sup>; по разборам API применяются условная синхронизация updated_ids<sup>15</sup> и jittered exponential backoff 1–30 s<sup>16</sup>. MPDM до 9 человек с конвертацией в приватный канал<sup>17</sup>; Slack Connect управляет кросс-организационным доступом политиками<sup>19</sup>. Presence ограничен видимой областью экрана<sup>16</sup>. | Монотонный read watermark (last_read) с клиентским дебаунсом по viewport<sup>22</sup>; идемпотентность отправки по client_message_id<sup>22</sup>; курсорный reconnection sync + gap-repair<sup>22</sup>; visibility-scoped presence вместо O(N²) fan-out<sup>16</sup>; org-переключатель org.cross_company_dm_enabled и конвертация MPDM в приватный канал<sup>17</sup>. | Изоляция кросс-компанейских чатов в разрозненных workspace-хранилищах (вызывает рассинхронизацию клиентов)<sup>14</sup>; полные boot-снимки при реконнекте (thundering herd на БД)<sup>16</sup>; включение собственных сообщений в unread_count (зафиксировано в тестах Slack Web API в отличие от unread_count_display<sup>24</sup>). |
| **Mattermost** (Multi-Team + Compliance) | Изоляция команд по TeamId<sup>25</sup>. Вычисление непрочитанных разностью Channels.TotalMsgCount - ChannelMembers.MsgCount и TotalMsgCountRoot - MsgCountRoot (Collapsed Reply Threads, без системных join/leave постов)<sup>26</sup>. Глобальные и кастомные retention-политики с флагом Preserve pinned posts (v10.10+), батч-троттлингом 100 ms<sup>30</sup> и отдельным жизненным циклом аудит-таблицы<sup>32</sup>. Compliance export (XML/EML), удаление субъекта через CLI mmctl user delete<sup>33</sup>. | Модель **sequence-delta** (last_message_seq - last_read_seq и last_root_message_seq - last_read_root_seq) с 1x write amplification при отправке; батч-троттлинг retention (100 ms) и опция сохранения пинов<sup>30</sup>; отделение retention чатов от retention аудит-лога<sup>32</sup>. | **Только CLI-удаление пользователя** (mmctl без API-оркестратора<sup>35</sup>); дефолтный soft-delete, оставляющий ПДн в БД и локальном кэше клиентов до очистки<sup>30</sup>; необратимое удаление постов без режима анонимизации автора, разрушающее целостность рабочих тредов и учётных связей<sup>33</sup>. |
| **Rocket.Chat** (Rooms/Subscriptions + Retention) | Модель подписок (Subscriptions) хранит open, unread, userMentions, groupMentions, массивы tunread\[\], tunreadUser\[\], teamId, unreadAlert<sup>37</sup>. Per-room retention поддерживает режимы Only delete files (текст остаётся + заглушка File deleted), Do not prune pinned messages и Do not prune threads/discussions<sup>39</sup>. | Раздельный учёт userMentions и groupMentions в подписке<sup>37</sup>; режим file-only pruning с tombstone-заглушкой при сохранении текста делового обсуждения<sup>39</sup>; явный UI-баннер активной политики retention<sup>41</sup>. | Рассинхронизация счётчиков unread в подписках (issue \#23977, \#40461)<sup>42</sup>; растущие массивы tunread\[\] в документе подписки<sup>37</sup>; N+1 REST-запросы счётчиков по комнатам<sup>38</sup>. |
| **Zulip** (Streams/Topics + Concurrency + Search) | Жёсткая 2-уровневая модель Stream → Topic<sup>44</sup> и фокусированный поиск по UserMessage + Message (search_tsvector) без кросс-тематического шума<sup>45</sup>. Таблица UserMessage(message_id, user_id, flags\[32-bit\]) пишет N строк на каждое сообщение (требует «soft deactivation» неактивных пользователей)<sup>45</sup>. Строгая дисциплина PG-блокировок: единый ORDER BY, явный no_key (FOR NO KEY UPDATE vs FOR UPDATE, исключающий конфликт с FK FOR KEY SHARE) и предварительная блокировка Message до UserMessage<sup>48</sup>. Local echo (local_id) и pre-send предупреждения о @all и неучастниках<sup>45</sup>. | Дисциплина PG-блокировок (FOR NO KEY UPDATE, FOR SHARE, детерминированный ORDER BY)<sup>48</sup>; предупреждение автору при @mention пользователя без доступа<sup>45</sup>; изоляция каждого обсуждения сущности как отдельного «топика» для чистого поиска; сверка local echo по client_message_id<sup>45</sup>. | **O(N) write amplification UserMessage:** отправка 1 сообщения в канал на 10 000 человек порождает 10 000 записей (10 000x усиление записи и риск блокировок/блоата)<sup>6</sup>; отсутствие no_key на update-блокировках, стопорящее FK-вставки<sup>48</sup>. |
| **amoCRM / Kommo** (Chats API amojo) | Шлюз Chats API с scope_id на пару (account, channel), подпись X-Signature (HMAC-SHA1, окно 15 мин)<sup>49</sup>. Встроенная модель **Time Window** (таймер сбрасывается входящим сообщением, по истечении блокирует свободный ввод и открывает выбор шаблона)<sup>52</sup>. Корреляция мульти-вложений через media_group_id<sup>50</sup>. По гайду интеграций API v4 имеет лимит 7 RPS с баном IP 403<sup>54</sup>. | Абстракция binding/scope_id на внешний канал; first-class трекинг 24ч окна (customer_service_window_expires_at) с превентивным переключением UI на шаблоны<sup>52</sup>; группировка мульти-вложений по media_group_id<sup>53</sup>. | **Fire-once исходящие вебхуки без ретраев** (потеря сообщений при таймауте 5 s)<sup>49</sup>; устаревший HMAC-SHA1 вместо Standard Webhooks HMAC-SHA256<sup>51</sup>; жёсткий глобальный лимит 7 RPS без GCRA-буферизации<sup>54</sup>. |
| **Intercom** (Shared Inbox + Notes) | Единое окно оператора для нескольких каналов<sup>57</sup>. Жёсткое разделение message_type: 'comment' (видит клиент) и 'note' (только админам; API отклоняет note при type: 'user')<sup>59</sup>. Явное версионирование API заголовком Intercom-Version и scoped OAuth-токены на воркспейс<sup>62</sup>. | Чёткое разделение контракта клиентской реплики и внутренней заметки с запретом клиентского актора на заметки<sup>61</sup>; единая хронологическая лента диалога и внутренних обсуждений<sup>58</sup>. | Единый REST endpoint /reply для внешних и внутренних сообщений (остаётся риск клиентской ошибки выбора message_type без раздельных маршрутов и DB-ограничений)<sup>59</sup>. |
| **Chatwoot** (Omnichannel Inbox + Captain AI) | Модель message_type (incoming=0, outgoing=1, activity=2, template=3) + булев флаг \`private: true | false\[cite: 63, 64, 65\]. Поддержка политикSingle Conversation(единый тред) иMultiple Conversations\` (новый тред после закрытия)<sup>66</sup>. Встроенный AI-агент Captain. | Настраиваемая политика single_conversation vs ticket_per_session<sup>66</sup>; сохранение machine-readable interactive.button_reply.id (закрывает дефект Chatwoot \#12030, отбрасывающего ID кнопок<sup>67</sup>). |

## Блок 1. Топология Chatom Spaces, DM, Каналы, Треды и L2-изоляция холдинга

### 1.1 Каноническая топология config/chatom.php и регистрация расширений

Все таблицы Chatom мигрируются строго через host-обёртки (packman.schema.auto_load_migrations = false, инвариант S21) в PG-схему comms (0 прикладных объектов в public, гейт V1; 0 ALTER vendor-таблиц, O1–O8). Конфигурация config/chatom.php совместима с php artisan config:cache: spaces содержит плоский список FQCN, channel_types — строго массивы (кастомные классы типов регистрируются через PluginRegistrar::channelType()), route.endpoints явно включает \['presence', 'typing', 'search'\], а каждый Space использует стратегию ID uuid7 (необходимо для детерминированного UUIDv5 openDirect(\$actorA, \$actorB)). Хост-расширение реализует Packman\Plugins\Contracts\Registry\ExtensionPlugin и Chatom\Plugins\Contracts\ChatomExtension с PluginManifest без поля name (удалённый Chatom\Plugins\Contracts\Plugin не применяется).

> PHP
>
> \<?php\
> // apps/comms-social/config/chatom.php (config:cache-safe)\
> return \[\
> 'spaces' =\> \[\
> \FlexCrm\Comms\Messenger\Spaces\MessengerSpace::class,\
> \FlexCrm\Comms\EntityDiscussions\Spaces\EntityDiscussionsSpace::class,\
> \FlexCrm\Comms\Messenger\Spaces\OmnichannelSpace::class,\
> \],\
> 'route' =\> \[\
> 'prefix' =\> 'api/v1/comms/\_chatom',\
> 'endpoints' =\> \['presence', 'typing', 'search'\],\
> \],\
> 'channel_types' =\> \[\
> 'direct' =\> \['preset' =\> 'direct'\],\
> 'company_direct' =\> \['preset' =\> 'direct'\], // кастомный класс через PluginRegistrar::channelType()\
> 'group_dm' =\> \['preset' =\> 'group_dm'\], // MPDM \<= 9 участников, конвертация в team_private\
> 'team_public' =\> \['preset' =\> 'team'\],\
> 'team_private' =\> \['preset' =\> 'team'\],\
> 'entity_bound' =\> \['preset' =\> 'entity'\], // EntityDiscussionsSpace (withoutMembers)\
> 'omnichannel' =\> \['preset' =\> 'support'\], // OmnichannelSpace (withoutMembers)\
> \],\
> \];

| **Space (space_key)** | **Префикс таблиц в comms** | **id_strategy** | **members режим** | **Включённые add-ons и возможности Chatom** | **Авторизация (ChannelPolicy)** |
|----|----|----|----|----|----|
| MessengerSpace (messenger) | chatom_msg\_\* | uuid7 | withMembers() (chatom_msg_members) | 1:1 DM (openDirect UUIDv5 / company_direct), MPDM (\<= 9 чел., конвертация в team_private), team_public/team_private, треды (thread_root_id), reply_to_id, quoted_message_id, реакции, пины, chatom-attachments, chatom-poll, chatom-voice-message (64 пика, \<= 300 s), chatom-webhooks, AI slots | MessengerChannelPolicy: членство в chatom_msg_members + L2 comms.msg_channel_scopes (+ msg_channel_company_grants) + AzGuard comms.channel.\* |
| EntityDiscussionsSpace (entity_discussions) | chatom_ent\_\* | uuid7 | **withoutMembers()** (chatom_ent_members пуста) | Контекстные обсуждения (deal, lead, ticket, company, contact, task, document, feed_post, work_order), треды, цитаты, реакции, пины, chatom-attachments, chatom-voice-message, AI slots (KnowKitDurableAgentHandler). Без chatom-poll и chatom-webhooks | CrmEntityChannelPolicy: L2 comms.msg_entity_channels + Fast-Path ACL-кэш / capability / WireClient под текущей active_role_id |
| OmnichannelSpace (omnichannel) | chatom_omni\_\* | uuid7 | withoutMembers() (ACL наследуется от очереди/сделки crm_conversations) | Внешние диалоги Telegram/WhatsApp/Email/Telephony/Webchat + internal_whisper, chatom-attachments, chatom-voice-message, AI-черновики в chatom_omni_agent_reply_slots. Без chatom-poll и chatom-webhooks | OmnichannelChannelPolicy: L2 comms.msg_omnichannel_bindings + comms.omnichannel.{read,reply,whisper} + ACL связанного crm_conversation |

### 1.2 Сравнение стратегий хранения Spaces и L2-изоляция холдинга

Так как Chatom\Tenancy\TenantContext изолирует только L1 кэш, WS и очереди, не добавляя company_id/tenant_id в SQL, сопоставлены три стратегии L2-изоляции юрлиц холдинга внутри единой БД аккаунта acc\_\<hex\>.

| **Критерий** | **Вариант A: Отдельный Space на каждое юрлицо холдинга** | **Вариант B: 3 функциональных Space в общих таблицах comms.chatom\_\* + msg_channel_scopes** | **Вариант C (Выбран): 3 функциональных Space с префиксами per-space (chatom_msg\_\*, chatom_ent\_\*, chatom_omni\_\*) в comms + host RLS-таблицы comms.msg\_\*** |
|----|----|----|----|
| Совместимость с config:cache и динамическими org_companies | **Провал:** spaces — статический плоский список FQCN; нельзя добавлять компании в runtime | Полная (3 статических FQCN) | Полная (3 статических FQCN) |
| Изоляция блоата и autovacuum при 500 000 сущностных каналов | Взрыв числа таблиц (N_companies × 20 объектов в pg_class) | **Слабая:** 500k сущностных каналов, корпоративные ЛС и омниканал делят один heap и индексы | **Максимальная:** независимые heap, индексы, REPACK (CONCURRENTLY) и скоринг autovacuum PG 19<sup>71</sup> |
| Изоляция internal_whisper и внешнего трафика | Несовместимо с общими каналами холдинга | Внешние и корпоративные сообщения в одном chatom_messages | **Физическое разделение** chatom_omni\_\* и chatom_msg\_\*; раздельные retention и GDPR-профили |
| Целостность SQL FK с host-таблицами | Сложные динамические FK | 1 полиморфный FK к chatom_channels | Прямые same-schema FK: msg_channel_scopes → chatom_msg_channels, msg_entity_channels → chatom_ent_channels, msg_omnichannel_bindings → chatom_omni_channels |
| L2 SQL-изоляция холдинга | Физическая (но ломает холдинговые ЛС) | Через INNER JOIN на RLS host-таблицы + ChannelPolicy | Через INNER JOIN на RLS host-таблицы (ENABLE + FORCE ROW LEVEL SECURITY под comms_runtime) + ChannelPolicy |

Обеспечение строгой L2-изоляции поверх таблиц chatom\_\* строится на трёх обязательных механизмах. Во-первых, PHP-FPM и воркеры подключаются к PostgreSQL 19 строго под non-superuser ролью comms_runtime (без BYPASSRLS), а middleware в начале каждой транзакции выставляет SET LOCAL GUC: flexcrm.company_id, flexcrm.company_mode ('single', 'holding_scope' или 'system_worker'), flexcrm.allowed_company_ids (CSV-список UUID компаний активного членства актора) и flexcrm.actor_id. Во-вторых, все host-репозитории при любом запросе к chatom_msg\_\*, chatom_ent\_\* и chatom_omni\_\* обязаны выполнять INNER JOIN (или EXISTS) к соответствующей RLS-защищённой таблице (comms.msg_channel_scopes, comms.msg_entity_channels, comms.msg_omnichannel_bindings), где политики используют InitPlan-обёртку (SELECT comms.current_company_id())<sup>73</sup> и работают fail-closed (0 строк при пустых GUC, SQLSTATE 42501 при неавторизованной записи<sup>75</sup>). В-третьих, все точки входа Chatom проходят через кастомные ChannelPolicy, проверяющие L2-скоуп до чтения, записи и выдачи WS-авторизации.

### 1.3 Политика холдинга org.cross_company_dm_enabled и влияние на openDirect

Нативный вызов Chatom::openDirect(\$actorA, \$actorB) вычисляет детерминированный UUIDv5 исключительно по отсортированной паре (\$actorA, \$actorB) внутри namespace Space. Подмена actor_id составной строкой "{company_id}:{user_id}" категорически исключена, поскольку разрушает единую идентичность пользователя в chatom_msg_members, @mentions, реакциях, presence и GDPR-стирании.

При org.cross_company_dm_enabled = true (дефолт для интегрированного холдинга, по паттерну Slack Unified Grid<sup>14</sup>) используется нативный openDirect(\$userUuidA, \$userUuidB), создающий ровно 1 общий ЛС на пару сотрудников во всём холдинге; в comms.msg_channel_scopes фиксируются company_id = NULL, visibility_scope = 'holding_dm', is_cross_company = true, а RLS пропускает строку при непустом flexcrm.allowed_company_ids и членстве актора. При org.cross_company_dm_enabled = false (строгая китайская стена между юрлицами) попытка открыть ЛС между сотрудниками без общего active_company_id отклоняется с HTTP 403 cross_company_dm_disabled (RFC 9457 application/problem+json<sup>76</sup>). Если же userA и userB одновременно состоят и в Компании А, и в Компании Б, host-метод openCompanyDirect(\$companyId, \$userA, \$userB) создаёт 2 раздельных ЛС на кастомном типе канала company_direct (зарегистрированном через PluginRegistrar::channelType()), вычисляя детерминированный ID канала как UUIDv5(NS_FLEXCRM_COMPANY_DM, "{\$companyId}\|" . min(\$userA, $`userB)."|".max(`$userA, \$userB)) и записывая company_id = \$companyId, visibility_scope = 'company_dm', is_cross_company = false под строгий L2 RLS. При переключении настройки true → false существующие межкомпанейские holding_dm переводятся в is_frozen = true (read-only для сохранности истории и аудита), а новые диалоги внутри одного юрлица автоматически маршрутизируются в company_direct. Командные кросс-компанейские каналы (аналог Slack Connect<sup>19</sup>) получают visibility_scope = 'holding_shared', company_id = NULL, а матрица допущенных юрлиц хранится в comms.msg_channel_company_grants(chatom_channel_id, company_id, can_invite).

### 1.4 Защищённый пайплайн chatom-attachments и chatom-voice-message

Загрузка, сканирование, медиа-обработка и отдача приватных вложений выполняются строго в пять последовательных этапов без генерации вечных presigned URL и без запуска ffmpeg/ffprobe в PHP-FPM:

1.  **Tx0 Pre-Flight (вне DB::transaction(), I-4 и authority_transaction AzGuard):** Проверка ChannelPolicy, тарифа Tariffler (comms.voice_messages.enabled для Pro+, квоты storage.bytes Vaulter), magic bytes и лимитов размера (\<= 100 MB файлы, \<= 25 MB голос).

2.  **Потоковая запись в S3 CAS (If-None-Match: "\*"):** Nginx принимает загрузку с proxy_request_buffering off<sup>78</sup>; при стриминге на лету считается SHA-256, и объект пишется в Zero-AGPL S3 по ключу cas/{account_hex}/{sha256\[0:2\]}/{sha256} с условным заголовком If-None-Match: "\*"<sup>79</sup>. Ответ 200 OK регистрирует блоб в scan_status = 'pending_scan'; 412 Precondition Failed подтверждает наличие CAS-объекта (дедупликация допустима только если существующая запись уже clean на актуальных базах сигнатур)<sup>79</sup>; 409 Conflict (гонка с удалением GC) безопасно ретраится<sup>79</sup>. Окно S3 GC зафиксировано строго GC_TTL \> PITR_WINDOW + 48 hours.

3.  **Fail-Closed антивирусное сканирование (ClamAV \>= 1.5.5):** Воркер стримит блоб в clamd по протоколу zINSTREAM (чанки с 4-байтным big-endian префиксом длины и терминатором 0x00000000, лимит StreamMaxLength)<sup>80</sup>. Клиент clamd явно обрабатывает подтверждённые аномалии демона: таймаутный ответ COMMAND READ TIMED OUT\n с \n вместо NUL<sup>81</sup> и ECANCELED при переполнении /tmp на хосте сканера даже при здоровом PING<sup>82</sup>. Любой исход кроме stream: OK блокирует публикацию: при FOUND статус переходит в infected с удалением и security-аудитом; при ошибке/недоступности clamd возвращается HTTP 503 malware_scan_unavailable<sup>82</sup>, а файл остаётся недоступным для скачивания.

4.  **Воркерное декодирование голоса (chatom-voice-message):** Только после scan_status = 'clean' worker-образ вызывает ffprobe -v quiet -print_format json -show_format -show_streams (валидирует ровно 1 audio-поток, отсутствие видео/субтитров и длительность 0.2 s \<= duration \<= 300.0 s<sup>83</sup>) и декодирует поток через ffmpeg -nostdin -v error -t 301 -i \<tmp\> -vn -sn -dn -ac 1 -ar 8000 -f s16le -acodec pcm_s16le pipe:1<sup>85</sup>. Воркер разбивает 16-bit mono PCM на ровно 64 равных окна, вычисляет нормализованные пики \[0..100\], сохраняет waveform_peaks в chatom\_\*\_attachments и переводит сообщение в ready.

5.  **Авторизованная потоковая выдача (X-Accel-Redirect / StreamedResponse):** На GET /api/v1/comms/attachments/{attachmentId} (с поддержкой HTTP Range / 206 Partial Content для перемотки голосовых<sup>87</sup>) PHP-FPM в Tx0 проверяет ChannelPolicy под текущей active_role_id, L2 RLS company_id и scan_status = 'clean', после чего возвращает пустое тело с X-Accel-Redirect: /\_internal_files/{s3_cas_key}, X-Content-Type-Options: nosniff и Cache-Control: private, no-store<sup>78</sup>. В Nginx location ^~ /\_internal_files/ защищён директивой internal; и проксирует S3 с proxy_max_temp_file_size 0; и proxy_buffering off;<sup>78</sup>; при fallback без Nginx S3-прокси используется StreamedResponse чанками по 64 KB.

## Блок 2. Контекстные обсуждения сущностей (msg_entity_channels) и Lazy Provisioning

### 2.1 Race-Free Lazy Provisioning (0 ошибок 23505 и 0 orphan-каналов)

Наивный паттерн «вызвать Chatom::createChannel(), затем INSERT INTO msg_entity_channels ... ON CONFLICT DO NOTHING» при 5 одновременных первых комментариях к новой сделке порождает 5 записей в chatom_ent_channels, из которых 4 становятся висячими orphan-каналами. Канонический протокол гарантирует создание ровно одного канала и соблюдение инвариантов I-4, I-6 и authority_transaction AzGuard:

1.  **Tx0 ACL и метаданные сущности (строго вне DB::transaction(), I-4):** Проверяются права на (entity_type, entity_id) под (actor_id, active_role_id, company_id) через Fast-Path кэш / Capability Token / WireClient (POST /internal/v1/{domain}/access/evaluate с FlexCrm-Deadline-Remaining-Ms и W3C traceparent). Одновременно извлекаются начальные подписчики (owner_id, assignee_id, watcher_ids\[\]) и флаг is_archived (при архивированной сущности возвращается HTTP 409 entity_archived).

2.  **Fast-Path чтение без блокировок (горячий путь):** Выполняется SELECT id, chatom_channel_id, acl_version, status FROM comms.msg_entity_channels WHERE company_id = \$1 AND space_key = 'entity_discussions' AND entity_type = \$2 AND entity_id = \$3. При попадании поток сразу переходит к Tx1 публикации сообщения (с блокировкой FOR SHARE).

3.  **Cold-Path ленивая инициализация (Tx1 внутри DB::transaction(), 0 сетевого I/O):** В начале транзакции захватывается 64-битный **транзакционный** advisory lock (I-6, ноль сессионных pg_advisory_lock) с помощью \`SELECT pg_advisory_xact_lock(hashtextextended('comms:ent_ch:' \|

\| \$1::text \| \| ':entity_discussions:' \| \| \$2 \| \| ':' \| \| \$3::text, 0))\[cite: 92\]. По расчёту парадокса дней рожденияK(K-1)/(2 \* 2^64)вероятность коллизии 64-битного ключа даже приK = 10 000одновременных инициализаций составляет2.71e-12(против1.16e-2у 32-битногоhashtext)<sup>6</sup>. 4. \*\*Double-Check и атомарный PG 19 ON CONFLICT DO SELECT:\*\* Под удержанным pg_advisory_xact_lockповторяетсяSELECTизcomms.msg_entity_channels. Если строка отсутствует (сюда попадает ровно 1 победитель из N конкурентных запросов), создаётся канал в EntityDiscussionsSpace (withoutMembers(), ID UUIDv7), после чего в той же транзакции выполняется нативный оператор PostgreSQL 19 INSERT ... ON CONFLICT DO SELECT\[cite: 93, 94, 95\] (в Laravel строго сuseReadPdo: false\`<sup>95</sup>):

> SQL
>
> INSERT INTO comms.msg_entity_channels (\
> company_id, space_key, entity_type, entity_id, chatom_channel_id, acl_version\
> ) VALUES (\$1, 'entity_discussions', \$2, \$3, \$4, 1)\
> ON CONFLICT (company_id, space_key, entity_type, entity_id)\
> DO SELECT\
> RETURNING id, chatom_channel_id, acl_version, (OLD.id IS NULL) AS created;

5.  **Идемпотентная фиксация подписок и пробуждение ожидающих:** При created = true в ту же транзакцию пишутся стартовые строки comms.msg_entity_subscriptions (ON CONFLICT DO NOTHING) и доменное событие comms.entity_discussion.created в OutboxWriter. После COMMIT победителя потоки 2..N пробуждаются на pg_advisory_xact_lock, обнаруживают созданную строку на double-check SELECT и **не вызывают** Chatom::createChannel() — обеспечивая 0 orphan-каналов и 0 ошибок SQLSTATE 23505. В PostgreSQL 19 для работы ON CONFLICT DO SELECT RETURNING под RLS роль comms_runtime должна проходить одновременно политики INSERT и SELECT на целевую строку<sup>75</sup>, что гарантировано политикой p_rls_msg_entity_channels. Для Wire RPC POST /internal/v1/comms/ensure_entity_channel поверх этого алгоритма применяется packages/wire lock pg_try_advisory_xact_lock на JCS-ключ идемпотентности (jcs-sha256-v1: → HTTP 409 command_in_progress при параллельном дубликате).

### 2.2 Разделение ответственности между Chatom, Vaulter и CRM

| **Контур** | **Владелец и таблицы** | **Назначение и модель** | **Границы и запреты (V3)** |
|----|----|----|----|
| **Общий чат документа** | EntityDiscussions (comms.msg_entity_channels, entity_type = 'document', chatom_ent\_\*) | Обсуждение документа в целом, согласование версий, голосовые, вложения, @mentions, AI-резюме | ACL узла v_nodes проверяется через Fast-Path / WireClient в apps/office-files; 0 SQL FK к v_nodes |
| **Inline range-комментарии и правки** | vaulter-editor-pro (apps/office-files, v_document_comment_anchors) | Привязка к диапазону ProseMirror/CRDT (from/to/mark-хэш), статусы open/resolved, accept/reject правок | Полностью независимы от Chatom; из общего чата допускается только текстовая deep-link ссылка anchor_id |
| **Внутренний чат сделки/задачи/наряда** | EntityDiscussions (comms.msg_entity_channels, entity_type IN ('deal','task','work_order',...), chatom_ent\_\*) | Внутренняя переписка команды; никогда не видна внешнему клиенту | Авто-подписки в msg_entity_subscriptions, ревокация по crm.\*/tsk.\* |
| **Клиентский диалог (Омниканал)** | Messenger (OmnichannelSpace, comms.msg_omnichannel_bindings) ↔ apps/crm-core (crm_conversations) | Двусторонние внешние сообщения (TG/WA/Email/Telephony/Webchat) + internal_whisper команды | Жёсткий 4-уровневый whisper-барьер (Блок 5); связь через WireClient / Outbox |
| **Таймлайн сделки (crm_timeline)** | apps/crm-core (TimelineWriter) | Неизменяемый бизнес-журнал карточки: стадии, звонки, письма, счета, ключевые маркеры | Потребляет comms.message.posted асинхронно; пишет только сводные/клиентские маркеры, не дублируя флуд внутреннего чата |

### 2.3 Мост комментариев к SocKit (feed_post_discussions)

Модуль CompanyFeed (PG-схема social) расположен внутри apps/comms-social, но отделён от comms горизонтальным Deptrac (Contracts-only, 0 кросс-схемных SQL FK — гейт V3). Концептуальный мост feed_post_discussions реализуется event-driven поверх comms.msg_entity_channels (entity_type = 'feed_post'). При первом комментарии CompanyFeed вызывает PHP-контракт EntityDiscussionContract::ensureChannel(companyId, 'feed_post', \$postId) либо клиент обращается к POST /api/v1/comms/discussions/feed_post/{postId}/messages с проверкой прав поста через FeedPostAccessContract. При каждой публикации или удалении комментария EntityDiscussions записывает в Outbox событие comms.message.posted / comms.message.deleted с полями active_msg_count и монотонным channel_message_seq; CompanyFeed через FencedConsumer обновляет social.sck_posts.comments_count строго при incoming_seq \> last_applied_seq (устойчивость к переупорядочиванию без кросс-схемных блокировок). При потреблении social.post.archived обсуждение переходит в msg_entity_channels.status = 'archived' (read-only); при social.post.erased запускается асинхронный purge всех сообщений канала через MessagePurgeMemberV2, очистка msg_entity_subscriptions и msg_search_index, установка status = 'erased', рассылка disposition = 'clear' в Reverb и публикация подтверждения comms.entity_discussion.erased.

## Блок 3. Синхронизация ACL, Active Role Switching и мгновенная ревокация Live Reverb WS

### 3.1 Fast-Path авторизация CrmEntityChannelPolicy

Выполнение синхронного WireClient RPC в apps/crm-core или apps/office-files на каждый POST /messages и POST /realtime/auth добавляет сетевую задержку и создаёт жёсткую связность доступности. В CrmEntityChannelPolicy реализуется 3-уровневый Fast-Path с O(1) эпохальной инвалидацией в Redis 7 (noeviction).

На уровне 1 (опциональное ускорение открытия карточки) владелец сущности выдаёт краткоживущий подписанный Capability Token (X-Entity-Cap, TTL 45 s, Ed25519/HMAC) с полями {acc, cmp, sub: actor_id, role: active_role_id, role_epoch, etype, eid, perms: \['r','w'\], acl_ver, exp}. comms-social проверяет подпись локально и обязательно сверяет token.role_epoch \>= redis(acl:u_ep:{actor_id}) и token.acl_ver \>= local(msg_entity_channels.acl_version), отбрасывая токен при любом отставании. На уровне 2 работает Epoch-Scoped Decision Cache в Redis 7: поддерживаются два счётчика эпох — пользовательская acl:u_ep:{actor_id} (INCR при access.active_role.switched, identity.membership.revoked, org.department.member_removed) и сущностная acl:e_ep:{entity_type}:{entity_id} (обновляется значением msg_entity_channels.acl_version при access.acl_revoked, crm.deal.owner_changed, crm.\*, tsk.\*, vaulter.node.permissions_changed). Ключ кэша включает обе эпохи — acl:dec:{company_id}:{actor_id}:{active_role_id}:{u_ep}:{entity_type}:{entity_id}:{e_ep} (EX 60 для ALLOW, EX 10 для DENY). Один INCR acl:u_ep:{actor_id} за O(1) мгновенно отсекает все кэшированные решения пользователя по 500 000 сущностям без SCAN/KEYS, а старые ключи испаряются по 60-секундному TTL. На уровне 3 (Cache Miss Fallback, строго в Tx0 вне DB::transaction() с учётом I-4 и authority_transaction AzGuard) выполняется синхронный WireClient RPC POST /internal/v1/{crm\|tasks\|vaulter}/access/evaluate с бюджетом FlexCrm-Deadline-Remaining-Ms \<= 150 ms и W3C traceparent. Таймаут или 5xx трактуется строго fail-closed (HTTP 503 acl_authority_unavailable).

### 3.2 Ограничения Reverb и криптографическая изоляция через Channel Rotation

Анализ протокола Pusher v7 и маршрутизатора Laravel Reverb (Factory::pusherRoutes()) фиксирует три жёстких ограничения<sup>1</sup>: pusher:unsubscribe инициируется только клиентом (Client → Server), авторизация private/presence-канала (/api/v1/realtime/auth, HMAC-SHA256 по socket_id:channel_name) проверяется однократно при подписке, а единственный серверный механизм принудительного сброса — POST /apps/{appId}/users/{userId}/terminate_connections (UsersTerminateController), разрывающий все соединения пользователя после pusher:signin на всех нодах Reverb через Redis Pub/Sub<sup>4</sup>.

| **Механизм ревокации** | **Серверное принуждение** | **Поведение при модифицированном/зависшем клиенте** | **Влияние на несвязанные чаты (DM/командные)** | **Гарантия 0 байт новых сообщений** | **Применение в FlexCRM** |
|----|----|----|----|----|----|
| Только disposition = 'clear' (клиентский unsubscribe) | Нет (кооперативный) | **Уязвим:** клиент игнорирует clear и продолжает читать новые сообщения | Нет | **Не обеспечена** | Только как вспомогательный UI-сигнал очистки локального кэша |
| UsersTerminateController (terminate_connections) | Да (разрыв TCP/WS) | **0 байт:** сокет закрыт сервером, реконнект требует реавторизации | **Высокое:** рвёт все вкладки/чаты пользователя; риск reconnect storm | **Да** (при обязательном pusher:signin) | Глобальная смена безопасности: active_role_id switch, identity.membership.revoked, блокировка, GDPR erasure |
| **Ротация имени канала по acl_version** (private-chatom.{space}.{ch_id}.v{acl_ver}) | **Да (смена адреса broadcast + HMAC на новый канал)** | **0 байт:** канал v1 навсегда замолкает; подписка на v2 отклоняется /api/v1/realtime/auth → 403 | **Нулевое:** ДМ и другие сущности не прерываются | **Да (криптографическая изоляция подписки)** | Точечный отзыв прав на сущность/канал (access.acl_revoked, crm.deal.owner_changed, vaulter.node.permissions_changed, org.department.member_removed) |

Соблюдая контракт Chatom, кастомный VersionedChannelNamer (обёртка вокруг Chatom\Realtime\Internal\DefaultChannelNamer) формирует имя Reverb-канала private-chatom.{space}.{chatom_channel_id}.v{acl_version} (~68 символов из разрешённого алфавита \[a-zA-Z0-9\_\\=@,.;\], без зарезервированного \#<sup>100</sup>). Для закрытия 10-миллисекундной гонки между коммитом сообщения и отзывом прав транзакция Tx1 POST /messages в начале берёт SELECT chatom_channel_id, acl_version, status FROM comms.msg_entity_channels WHERE chatom_channel_id = \$1 FOR SHARE (параллельные отправители не блокируют друг друга), тогда как транзакция отзыва прав выполняет UPDATE comms.msg_entity_channels SET acl_version = acl_version + 1, updated_at = now() WHERE ... RETURNING acl_version (FOR NO KEY UPDATE, строго конфликтует с FOR SHARE и сериализуется относительно всех in-flight записей сообщений). Дополнительно Relay-воркер перед HTTP POST в Reverb (/apps/{appId}/events) сверяет intent.acl_version с актуальным acl:e_ep в Redis/PG: если версия выросла между COMMIT и доставкой, событие публикуется исключительно в v{current_acl_version}.

При отзыве прав обработчик access.acl_revoked (или Wire RPC POST /internal/v1/comms/revoke_entity_channel_access) инкрементирует acl_version (v1 → v2), обновляет acl:e_ep, выставляет comms.msg_entity_subscriptions.is_revoked = true для отозванного пользователя и вставляет строку в comms.msg_realtime_publish_intents с UNIQUE(source_event_id, recipient_id, disposition) и disposition = 'clear'. Relay-воркер публикует на старый канал v1 служебный сигнал без данных сообщений (comms.channel.rotated {new_acl_version: 2}) и отправляет comms.channel.clear в персональный канал private-user.{recipient_id}. Авторизованные клиенты на v1 получают HMAC для v2 через /api/v1/realtime/auth и бесшовно переключаются; отозванный клиент на v2 получает 403, а в v1 больше никогда не поступит ни одного сообщения. Весь контур укладывается в \< 500 ms при целевом SLO \<= 5 s.

### 3.3 Переключение active_role_id («Админ → Бухгалтер»)

При выполнении POST /api/v1/auth/switch-role и потреблении access.active_role.switched ({actor_id, prev_role_id, new_role_id, new_role_epoch, session_id}) apps/comms-social выполняет строгую последовательность:

1.  Выполняет INCR acl:u_ep:{actor_id} в Redis (O(1) инвалидация всех закэшированных ACL-решений и capability-токенов старой роли) и удаляет кэш бейджа unread:badge:{actor_id}:\*.

2.  Записывает идемпотентное намерение в comms.msg_realtime_publish_intents(source_event_id, recipient_id = actor_id, disposition = 'clear', payload = {scope: 'all_entity_channels', new_role_epoch}).

3.  Публикует comms.session.role_switched (disposition = 'clear') в private-user.{actor_id}, чтобы все открытые вкладки браузера немедленно очистили состояние сущностных чатов в памяти/IndexedDB и отписались от сущностных каналов.

4.  Вызывает серверный fail-safe POST /apps/{appId}/users/{reverbUserKey}/terminate_connections (UsersTerminateController<sup>4</sup>), где reverbUserKey = "{actor_id}" при глобальной роли на пользователя либо "{actor_id}:{session_id}" при per-session роли. Клиенты переподключаются с новым active_role_id и проходят /api/v1/realtime/auth: корпоративные ЛС/каналы восстанавливаются при наличии прав, а скрытые от «Бухгалтера» сделки/документы отсекаются 403.

### 3.4 Reconnection Recovery и производственное масштабирование Reverb

При обрыве сети или рестарте ноды Reverb клиент использует jittered exponential backoff (base = 1 s, max = 30 s, jitter = 0–50%, по общепринятому паттерну защиты от reconnect storm<sup>16</sup>). После переустановки WS и pusher:signin клиент выполняет один батчевый POST /api/v1/comms/sync/bootstrap, передавая карту активных подписок {channel_id: {acl_version, after_message_id, since_revision}} (аналог conditional fetch<sup>15</sup>). Сервер для каждого канала возвращает статус revoked (немедленный локальный wipe) либо актуальный acl_version и пропущенные события с id \> after_message_id (используя временную монотонность UUIDv7<sup>101</sup>) и правки/удаления с revision \> since_revision (лимит 200 сообщений; при большем разрыве выставляется gap_repair_required: true для постраничной догрузки<sup>22</sup>). Неподтверждённые исходящие сообщения ретраятся с исходным client_message_id (UUIDv7); уникальный индекс chatom\_\*\_messages(channel_id, client_message_id) исключает дубли при таймауте HTTP после коммита или опережающем WS-эхе<sup>22</sup>.

В эксплуатации для целевого масштаба 10 000 одновременных WS-соединений обязательно расширение PHP ext-uv (по официальной документации Laravel Reverb стандартный stream_select ограничен 1 024 файловыми дескрипторами<sup>103</sup>), лимит ОС и Supervisor nofile/minfds \>= 65535<sup>103</sup>, 2–4 инстанса Reverb за L7 sticky-балансировщиком Nginx (/app) и REVERB_SCALING_ENABLED=true на **выделенном соединении Redis Pub/Sub**, изолированном от очередей и кэша<sup>99</sup>. По инженерному расчёту при допущении 20–40 KB RAM на соединение суммарная память 10 000 сокетов составляет ~195–391 MB<sup>6</sup> (подлежит замеру в нагрузочном тесте Phase 06). REVERB_APP_SECRET хранится исключительно в apps/comms-social.

## Блок 4. Unread Counters, Read Watermarks, Presence и @mention Fan-Out на масштабе

### 4.1 Решение проблемы withoutMembers() при 50 000 доступных сделок

В EntityDiscussionsSpace таблица chatom_ent_members пуста. Наивный подсчёт бейджа джойном всех 50 000 доступных директору сущностных каналов требует до 50 000 ACL-проверок и кратно нарушает SLO \< 50 ms. Вместо этого вводится разреженная таблица участия comms.msg_entity_subscriptions, содержащая только релевантные пользователю обсуждения (типичный рабочий набор ~150 строк, p99 ~500 строк).

Авто-подписка (INSERT ... ON CONFLICT DO UPDATE) срабатывает в четырёх случаях: создание сущности (crm.deal.created, tsk.task.created), назначение owner/assignee/watcher/reviewer, отправка сообщения в обсуждение или получение авторизованного @mention. Пользователь управляет notification_level IN ('all', 'mentions_only', 'muted') и is_following = false (отписка останавливает рост бейджа без потери last_read_seq). При отзыве прав (access.acl_revoked) выставляется is_revoked = true, мгновенно исключая канал из подсчёта. Частичный покрывающий индекс idx_msg_entity_subs_unread_badge на (company_id, user_id) INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level) WHERE is_following = true AND is_revoked = false упаковывает p99-выборку в 500 строк × ~120 Б ≈ 60 KB (~8–15 страниц PG по 8 KB)<sup>6</sup>. Независимый бенчмарк PG 19 на реальной базе аккаунта не проводился, однако индексный скан ~8–15 страниц в shared_buffers с Index Only Scan даёт расчётное время порядка единиц миллисекунд (устойчивый запас к SLO \< 50 ms независимо от наличия 50 000 или 500 000 сделок в CRM).

> SQL
>
> SELECT\
> COALESCE(SUM(\
> CASE WHEN s.notification_level = 'all'\
> THEN GREATEST(0, ec.last_message_seq - s.last_read_seq)\
> ELSE 0 END\
> ), 0) AS unread_messages,\
> COALESCE(SUM(s.unread_mentions_count), 0) AS unread_mentions,\
> COUNT(\*) FILTER (\
> WHERE ec.last_message_seq \> s.last_read_seq AND s.notification_level \<\> 'muted'\
> ) AS unread_discussions\
> FROM comms.msg_entity_subscriptions s\
> JOIN comms.msg_entity_channels ec\
> ON ec.chatom_channel_id = s.chatom_channel_id\
> AND ec.status = 'active'\
> WHERE s.company_id = (SELECT comms.current_company_id())\
> AND s.user_id = \$1\
> AND s.is_following = true\
> AND s.is_revoked = false\
> AND s.chatom_channel_id = ANY(\$2::uuid\[\]); -- visible_ids для текущей active_role_id

При переключении active_role_id выполняется один батчевый WireClient запрос batch_check_access для \<= 500 активных подписок пользователя, результат visible_ids кэшируется в Redis по ключу ent_sub_visible:{actor_id}:{active_role_id}:{u_ep} (EX 60), гарантируя, что бейдж не раскрывает непрочитанные по скрытым для новой роли сделкам.

### 4.2 Масштабирование Unread в MessengerSpace (1x vs 10 000x Write Amplification)

При отправке 1 сообщения в общекорпоративный канал на 10 000 человек попользовательское инкрементирование (модель UserMessage в Zulip<sup>45</sup>) создаёт 10 000 записей на 1 сообщение (10 000x write amplification<sup>6</sup>). FlexCRM реализует sequence-delta модель (паттерн Mattermost TotalMsgCount - MsgCount и TotalMsgCountRoot - MsgCountRoot<sup>26</sup>) на host-таблицах без ALTER chatom\_\* (O1–O8).

В comms.msg_channel_scopes поддерживаются монотонные last_message_seq и last_root_message_seq (растёт при thread_root_id IS NULL), а в comms.msg_member_watermarks — per-user last_read_seq, last_read_root_seq, last_read_message_id и unread_mentions_count. При отправке сообщения в Tx1 выполняется **ровно 1 UPDATE comms.msg_channel_scopes** (last_message_seq + 1, 1x write amplification), а для самого автора синхронно продвигается last_read_seq = GREATEST(last_read_seq, \$new_seq) (исключая учёт собственных сообщений как непрочитанных<sup>24</sup>). Отметка прочтения клиентом дебаунсится по фактической видимости во viewport (1–2 s<sup>22</sup>) и пишется строго монотонно (GREATEST), не позволяя устаревшему мобильному клиенту откатить курсор. Непрочитанные треды ведутся в разреженной comms.msg_thread_subscriptions только для участников конкретного треда (без растущих массивов tunread\[\]<sup>37</sup>).

### 4.3 Presence, Typing и расчётный бюджет памяти Redis 7 (noeviction)

В конфигурации Redis 7 с noeviction и AOF everysec **100% эфемерных ключей comms создаются с жёстким TTL (EX/PX)**, что исключает утечки памяти при массовых обрывах WS.

| **Контур** | **Формат ключа Redis 7** | **TTL и троттлинг** | **Защита от штормов и утечек** | **Расчётный бюджет RAM (модель: 10k юзеров, 500k сущностей)** |
|----|----|----|----|----|
| **Online Presence** | prs:{acc}:{user_id} (~240 Б/ключ) | EX 45 (heartbeat клиента каждые 20 s) | Авто-истечение при обрыве за \<= 45 s; **visibility-scoped fan-out** (\<= 100 видимых контактов по аналогии с лимитом Watchlist<sup>1</sup>, дебаунс 2 s — ноль O(N²) штормов<sup>16</sup>) | **2.29 MB** (10 000 онлайн) |
| **Typing Indicators** | typ:{channel_id}:{user_id} (~200 Б/ключ) | EX 6 (throttle 1 событие / 3 s<sup>105</sup>) | Не пишется в PG; при \> 200 активных слушателей канала broadcast typing отбрасывается (backpressure<sup>22</sup>) | **0.10 MB** (500 одновременных) |
| **ACL Decision Cache** | acl:dec:{cmp}:{uid}:{role}:{u_ep}:{etype}:{eid}:{e_ep} (~256 Б) | EX 60 (ALLOW) / EX 10 (DENY) | O(1) эпохальная инвалидация; старые ключи испаряются по TTL | **48.83 MB** (200 000 горячих пар) |
| **acl_version Cache** | acl:e_ep:{etype}:{eid} (~160 Б) | EX 3600 (обновляется при bump) | Рабочий набор 20% (100 000 горячих сущностей) | **15.26 MB** (100 000 ключей) |
| **GCRA Rate Limiters** | rl:gcra:{provider}:{scope} (~160 Б) | PX ceil(TAT - now) (1 timestamp/ключ<sup>106</sup>) | Авто-истечение после сброса burst-окна | **0.76 MB** (5 000 активных чатов) |
| **Итого comms Redis** | — | **100% ключей с TTL** | Совместимо с noeviction | **~67.23 MB** |

### 4.4 Батчевый @mention Fan-Out и Anti-Disclosure политика

Поддерживаются четыре типа упоминаний: @user:\<uuid\>, @here (онлайн-участники по prs:\*), @channel (с клиентским подтверждением при members \> 50 по паттерну Zulip<sup>45</sup> и проверкой права comms.channel.mention_all) и @dept:\<dept_uuid\> (разрешается асинхронно по org_departments ltree / WireClient батчами по 500). Воркер MentionFanOutJob (строго вне Tx1) потребляет comms.message.posted, инкрементирует unread_mentions_count в msg_member_watermarks / msg_entity_subscriptions и передаёт уведомления в соседний модуль Notifications (audit) через PHP Contract / Outbox.

В EntityDiscussionsSpace действует жёсткая **Anti-Disclosure политика**: до подписки и отправки пуша/уведомления воркер батчем проверяет ACL каждого упомянутого @user к (entity_type, entity_id). Если у @userB отсутствует право чтения сделки, система **никогда** не выдаёт ему доступ автоматически (исключая уязвимость Bitrix24<sup>7</sup>), не подписывает его и не отправляет никаких уведомлений (0 утечки существования или названия сделки). Вместо этого автору сообщения отправляется приватное эфемерное предупреждение comms.mention.no_access_warning в private-user.{author_id} со списком недоступных адресатов и возможностью выдать права вручную при наличии grant_acl.

## Блок 5. Омниканальные внешние коннекторы (Telegram, WhatsApp, Email, Телефония, Webchat)

### 5.1 Архитектура Omnichannel Bridge, Connector SPI и входящий поток (Н2/Н3)

Входящий трафик обрабатывается строго по паттерну **Queue-First**<sup>108</sup>: webhook-контроллер валидирует криптографическую подпись по сырому телу, ставит пакет в очередь и возвращает HTTP 200 OK за \< 200 ms, предотвращая шторм ретраев провайдера. Каждый внешний провайдер подключается через host-интерфейс OmnichannelConnectorSpi (в modules/comms-social/Messenger/Contracts/OmnichannelConnectorSpi.php) с пятью методами: verifyInboundSignature(RawWebhookRequest): bool, parseInboundEnvelope(RawWebhookRequest): NormalizedInboundEvent, fetchMediaStream(MediaRef, ProxymaClient): StreamResource, dispatchExternalReply(OutboundDeliveryIntent, ProxymaClient): ProviderDispatchResult и classifyProviderError(Throwable\|HttpResponse): DeliveryErrorClass.

| **Канал** | **Верификация входящего трафика** | **Ключ дедупликации** | **Специфика протокола, медиа и трединга** |
|----|----|----|----|
| **Telegram** (Bot API / Business / MTProto) | Bot API: constant-time hash_equals по X-Telegram-Bot-Api-Secret-Token<sup>110</sup>. MTProto-коннектор: изолированный session-адаптер в Proxyma с шифрованным ключом сессии и per-account flood-wait | (company_id, 'telegram', "{account_id}:{chat_id}:{message_id}") | По сторонним гайдам Bot API лимит скачивания 20 MB (загрузка 50 MB, фото 10 MB)<sup>111</sup>; обработка edited_message, edited_business_message, deleted_business_messages<sup>112</sup> |
| **WhatsApp** (Meta Cloud API) | Constant-time проверка X-Hub-Signature-256 (sha256= HMAC-SHA256 по сырому телу) + опциональный mTLS<sup>108</sup> | (company_id, 'whatsapp', wamid)<sup>108</sup> | **URL медиа истекает через ~5 минут** — высокоприоритетная немедленная выкачка воркером<sup>108</sup>; сохранение interactive.button_reply.id / list_reply.id<sup>67</sup>; 24ч окно сбрасывается **только** входящим messages, никогда statuses<sup>115</sup> |
| **Email** (Inbound SMTP/Webhook) | HMAC / Standard Webhooks (webhook-id, webhook-timestamp, webhook-signature, допуск ±5 мин)<sup>56</sup> | (company_id, 'email', normalized_rfc_message_id)<sup>117</sup> | Трединг по In-Reply-To / References + **проверка отправителя** (requester/CC, защита от инъекции чужого письма в тред)<sup>118</sup>; отсечение петель (Auto-Submitted, Precedence: bulk)<sup>117</sup> |
| **Телефония** (VoIP/SIP/PBX) | HMAC-SHA256 подпись провайдера<sup>109</sup> | (company_id, 'telephony', call_id)<sup>109</sup> | Нормализация номера в E.164 (libphonenumber-for-php, ^\\\[1-9\]\d{1,14}\$)<sup>109</sup>; выкачка аудиозаписи в S3 CAS + ClamAV (не храним протухающие URL провайдера)<sup>121</sup>; карточка звонка + краткое саммари + ссылка на транскрипт<sup>122</sup> |
| **Webchat** (Виджет сайта) | Подписанный visitor JWT (widget_id, visitor_session_id, Origin) | (company_id, 'webchat', client_message_id) | Изолированный WS-канал посетителя private-webchat.{session_id} (никогда не подписан на OmnichannelSpace и не видит internal_whisper) |

Воркер входящей очереди выполняет атомарную дедупликацию в comms.msg_omnichannel_delivery_log (ON CONFLICT DO NOTHING<sup>109</sup>), выкачивает вложения через SSRF-pinned Proxyma в S3 CAS (If-None-Match: "\*") и прогоняет их через fail-closed ClamAV \>= 1.5.5 (заражённые файлы блокируются до попадания в Chatom). Далее WireClient вызывает POST /internal/v1/crm/conversations/resolve_inbound в apps/crm-core с нормализованным контактом, строго соблюдая инварианты **🔴 Н2** (запрет авто-слияния identity по телефону/email) и **Н3** (неуникальные телефоны): 0 совпадений возвращает match_confidence = 'none' (contact_id = NULL, диалог в статусе unmatched_triage); 1 совпадение возвращает match_confidence = 'exact' с маршрутизацией по session_policy (single_conversation vs ticket_per_session<sup>66</sup>); \>= 2 совпадений по одному номеру возвращает match_confidence = 'fuzzy' и candidate_contact_ids\[\] (диалог в needs_disambiguation, авто-слияние и случайный выбор запрещены). После этого обновляется comms.msg_omnichannel_bindings (включая customer_service_window_expires_at = inbound_ts + interval '24 hours' для WhatsApp), сообщение зеркалируется в OmnichannelSpace (content.kind = 'omni.external_inbound') и асинхронно передаётся в crm_timeline через TimelineWriter.

### 5.2 Архитектурный 4-уровневый барьер internal_whisper

Чтобы полностью устранить класс уязвимостей булева флага private: false<sup>63</sup>, невозможность утечки внутренней заметки внешнему клиенту гарантируется четырьмя независимыми слоями:

1.  **Раздельные REST endpoints и команды:** внешний ответ принимается исключительно через POST /api/v1/comms/omnichannel/{bindingId}/reply (SendExternalReplyCommand, право comms.omnichannel.reply), тогда как приватная заметка — строго через POST /api/v1/comms/omnichannel/{bindingId}/whisper (PostInternalWhisperCommand, право comms.omnichannel.whisper).

2.  **Строгая типизация JSON content в chatom_omni_messages:** внешние сообщения имеют kind IN ('omni.external_inbound', 'omni.external_reply', 'omni.template_reply') и visibility = 'external', а заметки — kind = 'omni.internal_whisper' и visibility = 'internal_only'.

3.  **Жёсткий CHECK на уровне PostgreSQL 19:** таблица comms.msg_omnichannel_delivery_log (единственный источник очереди для carrier_outbox → Proxyma) содержит CHECK (message_kind IN ('external_inbound', 'external_reply', 'template_reply')). Попытка записать 'internal_whisper' отклоняется СУБД с SQLSTATE 23514 (check_violation).

4.  **Hard-Assert в Egress-воркере и Webchat-шлюзе:** OmnichannelOutboundRelay перед передачей в Proxyma перечитывает chatom_omni_messages и проверяет content.kind IN ('omni.external_reply', 'omni.template_reply') && content.visibility === 'external' (при нарушении — немедленный abort + P1 alert, 0 байт в сеть). Webchat-шлюз транслирует посетителю исключительно события с visibility === 'external'.

### 5.3 Ограничения провайдеров, GCRA, WhatsApp 24ч и SSRF/IP-Pinning

Для WhatsApp Business API перед постановкой external_reply в carrier_outbox выполняется pre-flight проверка now() \< customer_service_window_expires_at - interval '10 seconds'<sup>55</sup>; при закрытом или неизвестном окне свободный текст отклоняется с HTTP 422 whatsapp_window_closed (UI переключает оператора на утверждённый template_reply). Коды Meta 131047 (окно закрылось в полёте), 131026 (номер не в WhatsApp), 132000/132001 (шаблон или языковой тег en vs en_US не найден) и 130497 (ограничение страны) сразу переводятся в failed_permanent без бессмысленных ретраев<sup>123</sup>; 131049 (маркетинговый лимит) ставит 24ч паузу; 130429/131056 (throughput / per-recipient burst) сглаживаются GCRA<sup>125</sup>, а batch-ответы HTTP 200 OK разбираются на per-recipient ошибки<sup>123</sup>.

Для Telegram Proxyma применяет атомарный Redis Lua **GCRA** (1 timestamp TAT на ключ<sup>107</sup>): 1/s (burst 3) на индивидуальный чат, 20/min (burst 5) на группу и 30/s (burst 30) глобально на токен бота (ориентиры официального Telegram Bot FAQ<sup>112</sup>, динамически корректируемые по parameters.retry_after при HTTP 429<sup>111</sup> или до 1 000/s при allow_paid_broadcast<sup>129</sup>). Правки клиента (edited_message / edited_business_message) увеличивают revision в chatom_omni_messages с сохранением истории; deleted_business_messages<sup>112</sup> проставляет external_deleted_at без физического стирания переписки из CRM. Идемпотентность исходящих обеспечивается durable-записью в comms.msg_omnichannel_delivery_log с \`external_idempotency_key = sha256(binding_id \|

\| chatom_message_id)до вызоваProxyma (queued → dispatching → sent → delivered → read \| failed_retryable \| failed_permanent\`).

Все исходящие запросы Proxyma и chatom-webhooks защищены от SSRF и DNS Rebinding: допускается только https:// без credentials/control chars; DNS резолвится однократно до коннекта; каждый IPv4/IPv6 нормализуется с **извлечением встроенного IPv4 из IPv4-mapped IPv6 (::ffff:0:0/96) и NAT64 (64:ff9b::/96)**<sup>130</sup>; блокируются RFC 1918, loopback (127/8, ::1), link-local / cloud IMDS (169.254/16, fe80::/10), **CGNAT (100.64.0.0/10, RFC 6598)**, Azure WireServer (168.63.129.16) и ULA (fc00::/7)<sup>131</sup>; проверенный IP прибивается через **CURLOPT_RESOLVE**, а автоматические редиректы отключены (CURLOPT_FOLLOWLOCATION = false)<sup>130</sup>. Исходящие chatom-webhooks подписываются по спецификации **Standard Webhooks**: заголовки webhook-id, webhook-timestamp (Unix seconds) и webhook-signature: v1,\<base64_hmac_sha256\> над {webhook-id}.{webhook-timestamp}.{raw_body} (уникальный ключ whsec\_\* на endpoint, допуск ±5 мин, 24ч окно ротации с двумя подписями через пробел, retry + DLQ)<sup>56</sup>.

## Блок 6. Durable AI Bot Reply Slots и Fail-Closed GDPR / 152-ФЗ Subject Erasure

### 6.1 AI-боты (agentools/chatom, knowkit/chatom): Dual-Narrowing и Disclosure Guard

Нативные триггеры Chatom (MentionTrigger, CommandTrigger, DirectChannelTrigger) запускают защищённый конвейер. В Tx0 проверяются лимиты Tariffler (AI-кредиты), ControLLM и право вызывающего пользователя на канал под текущей active_role_id. Далее вычисляется эффективный ACL-контекст с обязательным учётом аудитории канала: в 1:1 DM с ботом действует ACL(InvokingUser, active_role_id) ∩ ACL(BotPrincipal); в групповых каналах MessengerSpace и обсуждениях EntityDiscussionsSpace область поиска дополнительно пересекается с **AudienceVisibleFloor** (для EntityDiscussionsSpace — привязанная сущность, вложения с ACL не уже сущности и company_public KB; для группового канала — история/вложения канала и company_public KB), что исключает попадание личных/приватных файлов вызывающего «Админа» из Vaulter в публичный ответ.

Этот предикат передаётся в KnowKitDurableAgentHandler строго как **Pre-Retrieval Filter** на уровне поиска в pgvector/FTS до формирования контекста LLM, поскольку пост-фильтрация после генерации не предотвращает пересказ секретного фрагмента моделью<sup>139</sup>. Перед отправкой промпта в apps/ai-gateway выполняется 152-ФЗ PII-маскирование с сохранением таблицы обратного соответствия ai_pii_map локально в БД acc\_\<hex\> (TTL 24ч, включается в GDPR/152-ФЗ erasure). В процессе стриминга KnowKitDurableAgentHandler обновляет chatom\_\*\_agent_reply_slots и chatom\_\*\_agent_reply_changes узлами agentools.response v1, agentools.ai-citation v3, agentools.artifact-ref v2 и agentools.action-ref v2. Второй защитный контур перед публикацией финализированного слота перепроверяет каждый source_id из agentools.ai-citation v3 против AudienceVisibleFloor: при несоответствии **отменяется весь слот целиком** (нельзя публиковать пересказ, просто скрыв цитату), а автору уходит приватное уведомление с предложением повторить запрос в 1:1 DM. Прямая запись ответа бота в собственный слот по явному вызову пользователя освобождена от ConfirmationGate, но любое предложенное действие agentools.action-ref v2 (мутация CRM/задач, отправка сообщения в другой канал или клиенту) проходит 2-фазный **ConfirmationGate** (AgenTools, TTL 5 min, JCS at1: dedupe 24 h).

### 6.2 Host-Pruner для chatom\_\*\_agent_reply_changes и Retention-движок

По инженерной модели нагрузки (2 000 AI-ответов/сутки × 60 стриминговых дельт × 1.5 KB JSON) таблица chatom\_\*\_agent_reply_changes без очистки нарастает на ~5.03 GB/месяц (~60.35 GB/год без учёта накладных расходов heap и индексов), тогда как очистка финализированных дельт старше 24 h стабилизирует объём около ~171.7 MB<sup>6</sup>. Планировщик запускает host-задачу PruneFinalizedAgentReplyChangesJob по всем трём префиксам (chatom_msg\_, chatom_ent\_, chatom_omni\_), удаляя дельты слотов со статусом completed \| failed \| cancelled и finalized_at \< now() - interval '24 hours' батчами по 1 000 строк с паузой 100 ms (паттерн троттлинга Mattermost<sup>31</sup>); при росте блоата \> 30% выполняется online-уплотнение PostgreSQL 19 REPACK (CONCURRENTLY)<sup>71</sup>. Host-движок comms.msg_retention_policies поддерживает глобальные правила per-space и переопределения per-channel (retain_days, preserve_pinned, files_only с tombstone-заглушкой<sup>30</sup>), проверяя отсутствие Legal Hold 402-ФЗ в Vaulter перед удалением каждого вложения и вызывая MessagePurgeMemberV2 с батч-паузой 100 ms.

### 6.3 Fail-Closed оркестратор стирания субъекта (152-ФЗ / GDPR + 402-ФЗ Legal Hold)

Поскольку Chatom предоставляет только per-message хук MessagePurgeMemberV2, host-оркестратор (comms.msg_erasure_jobs + comms.msg_erasure_receipts, точка входа Wire RPC POST /internal/v1/comms/erase_subject_comms_data) реализует 6-фазный crash-safe автомат, согласующий требование уничтожения ПДн при отзыве согласия (152-ФЗ ст. 21, до 30 дней<sup>142</sup>; GDPR Art. 17) с обязательным хранением первичных учётных документов не менее 5 лет после отчётного года (402-ФЗ ст. 29<sup>144</sup>; 152-ФЗ ст. 6 ч. 1 п. 2<sup>146</sup>; GDPR Art. 17(3)(b)<sup>147</sup>):

1.  **Фаза 1 — Preflight-инвентаризация (Fail-Closed):** Сверка всех 3 зарегистрированных Spaces по chatom\_\*\_space_state, msg_entity_subscriptions, msg_omnichannel_bindings и msg_search_index, а также health-проверка Vaulter (NodeDeletionGuard), KnowKit RAG purge и Reverb terminate API. Недоступность любого Space или смежного сервиса немедленно переводит задачу в preflight_failed (HTTP 503) **до мутации первой строки**; при успехе фиксируется inventory_snapshot.

2.  **Фаза 2 — Немедленное отсечение активных сессий и кэшей:** Вызов Reverb UsersTerminateController (terminate_connections), INCR acl:u_ep:{subject_id}, удаление ключей prs:\* и typ:\* субъекта из Redis.

3.  **Фаза 3 — Вложения и Legal Hold 402-ФЗ (Vaulter NodeDeletionGuard):** Для каждого вложения субъекта в chatom\_\*\_attachments отправляется WireClient RPC POST /internal/v1/vaulter/nodes/request_erasure. При 200 OK вложение отвязывается и удаляется (S3 CAS GC \> PITR + 48 h). При **HTTP 423 Locked** файл сохраняется нетронутым, в held_artifacts\[\] фиксируется {attachment_id, vaulter_node_id, legal_basis: '402_fz_art_29', hold_until, http_status: 423}, а метаданные автора загрузки обезличиваются на deleted_user_sentinel (00000000-0000-7000-8000-000000000001).

4.  **Фаза 4 — Resumable обработка сообщений через MessagePurgeMemberV2:** Курсорный проход батчами по 500 сообщений с сохранением checkpoint после каждого коммита. В режиме anonymize_business_context (рабочие каналы, EntityDiscussionsSpace, омниканальные рабочие треды) sender_id заменяется на deleted_user_sentinel с очисткой снапшота профиля и сохранением делового контекста треда (при юридическом требовании зачистки тела — purge через MessagePurgeMemberV2); в режиме full_purge (1:1 ЛС / полное стирание внешнего контакта) тело стирается через MessagePurgeMemberV2.

5.  **Фаза 5 — Очистка производных структур, AI-слотов и RAG:** Удаление/обезличивание записей субъекта в chatom\_\*\_{mentions,reactions,receipts,pins,message_hides,agent_reply_slots,agent_reply_changes}, msg_entity_subscriptions, msg_member_watermarks, msg_thread_subscriptions, msg_realtime_publish_intents, msg_search_index и локальной ai_pii_map, плюс идемпотентный WireClient вызов POST /internal/v1/knowkit/erasure/purge_subject для очистки векторных чанков RAG.

6.  **Фаза 6 — Подписанный Durable Erasure Receipt:** Формирование канонического RFC 8785 JCS-документа (outcome: 'completed' \| 'completed_with_legal_holds', spaces_verified\[\], счётчики, held_artifacts\[\], \`subject_hash = SHA-256(salt \|

\| subject_id)— 0 сырых ПДн), подпись HMAC-SHA256/Ed25519, сохранение в append-onlycomms.msg_erasure_receiptsи запись вaudit.sys_audit_log\`.

## Блок 7. Безопасный полнотекстовый поиск, Upstream-границы Chatom и Протокол верификации

### 7.1 Двухфазный ACL-Safe полнотекстовый поиск (comms.search_messages)

Инвариант O1–O8 запрещает ALTER на chatom\_\*\_messages, поэтому полнотекстовый поиск реализуется через host-сайдкар comms.msg_search_index, синхронизируемый в той же транзакции Tx1 через lifecycle-хуки Chatom и защищённый ENABLE + FORCE ROW LEVEL SECURITY под comms_runtime. Колонка tsv_ru_en вычисляется детерминированно как \`GENERATED ALWAYS AS (to_tsvector('russian'::regconfig, body_normalized) \|

\| to_tsvector('english'::regconfig, body_normalized)) STOREDс индексомGIN (tsv_ru_en)и дополнительнымGIN (body_normalized gin_trgm_ops)для нечёткого поиска и опечаток \[cite: 148, 149, 150, 151\]. Пользовательский запрос парсится исключительно черезwebsearch_to_tsquery(запрещён сыройto_tsquery\[cite: 148, 152\]); при перекосах распределенияcompany_idплан стабилизируется через PostgreSQL 19pg_plan_advice/pg_stash_advice\`<sup>71</sup>.

Запрос выполняется строго в две фазы. В **Фазе 1 (RLS-ограниченный отбор кандидатов, LIMIT K \* 4, потолок 200)** PG 19 RLS на уровне движка БД отсекает чужие юрлица холдинга (L2) и неразделённые holding_shared каналы; для MessengerSpace применяется EXISTS по chatom_msg_members; для EntityDiscussionsSpace — приоритетный pre-filter по msg_entity_subscriptions (is_revoked = false) либо поиск внутри company_id без генерации сниппетов; для OmnichannelSpace проверяется comms.omnichannel.read, а любые внешние/клиентские запросы жёстко ограничены message_visibility = 'external_visible' (полное исключение internal_whisper). В **Фазе 2 (онлайн ACL Re-Filter до ts_headline)** уникальные (entity_type, entity_id) кандидатов EntityDiscussionsSpace (до 200 шт.) проверяются за 1 батчевый вызов через Redis epoch-кэш + WireClient batch_check_access(actor_id, active_role_id, entity_refs\[\]). Все неавторизованные или только что отозванные сущности отбрасываются, и только поверх итогового top-K вычисляется дорогостоящая ts_headline<sup>148</sup>, что закрывает leakage-oracle сниппетов и существования сущности. При вызове из MCP сниппеты дополнительно проходят 152-ФЗ PII-маскирование.

### 7.2 Граница Host (apps/comms-social) vs Чистые Upstream-PR в axiomasoft/chatom

| **Компонент / Возможность** | **Размещение** | **Обоснование границы** |
|----|----|----|
| msg_channel_scopes, msg_channel_company_grants, L2 Holding RLS, openCompanyDirect, org.cross_company_dm_enabled | **Host (apps/comms-social)** | Завязано на L2-иерархию org_companies ltree, PG 19 SET LOCAL RLS и бизнес-политики холдинга FlexCRM |
| msg_entity_channels, Lazy Provisioning, CrmEntityChannelPolicy, capability/epoch кэш, msg_entity_subscriptions | **Host (apps/comms-social)** | Завязано на WireClient, AzGuard, active_role_id и сущности crm-core/office-files/SocKit |
| Omnichannel Bridge (OmnichannelConnectorSpi, Proxyma, GCRA, crm_conversations, Н2/Н3, whisper-барьер, WhatsApp 24ч) | **Host (apps/comms-social)** | Бизнес-логика CRM-диалогов, внешние провайдеры и комплаенс-инварианты FlexCRM |
| msg_search_index, Tariffler/ControLLM квоты, 152-ФЗ ai_pii_map, Vaulter Legal Hold 423, MCP-адаптеры | **Host (apps/comms-social)** | Специфично для инфраструктуры, тарификации и требований РФ |
| **Upstream PR \#1:** SubjectErasureOrchestrator SPI + resumable batch runner поверх MessagePurgeMemberV2 и chatom_space_state | **Upstream PR → axiomasoft/chatom** | Продуктово-нейтральная оркестрация стирания/анонимизации субъекта по всем Spaces без привязки к CRM/152-ФЗ |
| **Upstream PR \#2:** chatom:agents:prune-changes (--older-than, --batch, --sleep-ms) для финализированных chatom\_\*\_agent_reply_changes | **Upstream PR → axiomasoft/chatom** | Универсальное закрытие confirmed bloat-пробела пакета Chatom |
| **Upstream PR \#3:** RetentionPolicyResolver SPI + throttled batch pruner (preserve_pinned, files_only tombstone) | **Upstream PR → axiomasoft/chatom** | Универсальный TTL/retention-механизм для любых инсталляций Chatom |
| **Upstream PR \#4:** Расширяемый контекст ChannelNamer (передача epoch/version канала) + опциональный channel_message_seq хук | **Upstream PR → axiomasoft/chatom** | Позволяет реализовывать channel rotation (v\<acl_version\>) без обёртывания Internal\DefaultChannelNamer |
| **Upstream PR \#5:** Нейтральный MessageVisibility (public \| internal_only) и ExternalTransportAdapter SPI | **Upstream PR → axiomasoft/chatom** | Чистый контракт для любых внешних мессенджеров и систем поддержки |
| **Upstream PR \#6:** Матрица совместимости PHP 8.6 + Laravel 13.8 + axiomasoft/packman 0.1.2 | **Upstream PR → axiomasoft/chatom** | Безаварийное сопровождение стека без форка пакета |

### 7.3 Обязательная матрица приёмочных тестов (Phase 06)

| **ID теста** | **Категория** | **Сценарий и инъекция сбоев** | **Критерий приёмки (строгие assertions)** |
|----|----|----|----|
| **T-01** | Concurrency (pcntl_fork) | 5 параллельных процессов одновременно шлют первый комментарий POST /discussions/deal/{new_deal_id}/messages | Ровно 1 запись в msg_entity_channels, ровно 1 запись в chatom_ent_channels, **0 orphan-каналов**, **0 SQLSTATE 23505**, все 5 сообщений сохранены и доставлены |
| **T-02** | Live WS Security | 2 WS-клиента подписаны на private-chatom.ent.{id}.v1. Отзыв ACL Клиента B (и отдельно POST /auth/switch-role Админ → Бухгалтер). Клиент B **намеренно игнорирует disposition: clear** и не шлёт pusher:unsubscribe. Клиент A отправляет секретное сообщение | acl_version = 2; Клиент A бесшовно получил сообщение на v2; Клиент B получил disposition: clear (и WS-разрыв при смене роли) и **0 байт нового сообщения**; авторизация v2 для Клиента B → 403 |
| **T-03** | Omnichannel Whisper Barrier | (а) Прямой INSERT 'internal_whisper' в msg_omnichannel_delivery_log; (б) Вызов /reply с kind=omni.internal_whisper; (в) Штатная отправка через /whisper | (а) SQLSTATE 23514 (check_violation); (б) HTTP 422; (в) **0 вызовов Proxyma**, 0 событий в Webchat-канале посетителя, заметка видна операторам |
| **T-04** | AI Group Disclosure | Админ вызывает @knowkit в общем канале \#sales (где есть Junior без ACL) с вопросом о приватном договоре в Vaulter | Pre-retrieval фильтр KnowKitDurableAgentHandler исключает файл из контекста LLM; **0 токенов приватного договора** и 0 приватных ai-citation v3 в \#sales; автору уходит приватное уведомление |
| **T-05** | GDPR Erasure + 402-ФЗ Hold | (а) Отказ Vaulter на preflight; (б) Вложение субъекта под Legal Hold 402-ФЗ (Vaulter → HTTP 423) | (а) status = 'preflight_failed' (HTTP 503), **0 изменённых строк** во всех Spaces; (б) ПДн/слоты/подписки/RAG очищены, файл под 423 сохранён, uploader_id обезличен, подписанный receipt completed_with_legal_holds записан в msg_erasure_receipts и audit.sys_audit_log |
| **T-06** | PG 19 RLS & L2 Holding | Под comms_runtime выставлен companyA (плюс тест с пустыми GUC). Попытки SELECT/INSERT/UPDATE/DELETE строк companyB и company_id IS NULL по всем comms.msg\_\* + openDirect при cross_company_dm_enabled = false vs true | 0 чужих строк на SELECT, SQLSTATE 42501 на кросс-компанейскую запись и запись с пустыми GUC; при false создаются раздельные company_direct, межкомпанейский DM → 403 |
| **T-07** | Media Fail-Closed & SSRF | Загрузка EICAR + симуляция clamd disk-full (ECANCELED); регистрация webhook на http://\[::ffff:169.254.169.254\]/, http://100.64.0.1/, 0-TTL DNS rebinding | EICAR → 422 + карантин; clamd error → 503, файл не скачивается (403/404); все SSRF-цели заблокированы до connect() с 0 исходящих пакетов |
| **T-08** | ACL-Safe Search | Запрос comms.search_messages, совпадающий со словом из канала Компании Б, отозванной сделки и internal_whisper (при внешнем доступе) | Ровно 0 совпадений, 0 сгенерированных ts_headline сниппетов, задержка в пределах SLO |

## Блок 8. Обязательные инженерные артефакты (DDL, ERD, Sequence Diagrams, Edge Cases, MCP)

### 8.1 Production-Ready PostgreSQL 19 SQL DDL (Схема comms)

> SQL
>
> -- ============================================================================\
> -- FlexCRM :: apps/comms-social :: Schema \`comms\` Host Tables (PostgreSQL 19)\
> -- Invariants: V1 (0 objects in public), V3 (0 cross-schema FKs),\
> -- S21 (host migrations), O1-O8 (0 ALTER on chatom\_\* tables),\
> -- ENABLE + FORCE ROW LEVEL SECURITY under non-superuser \`comms_runtime\`\
> -- ============================================================================\
> \
> CREATE SCHEMA IF NOT EXISTS comms;\
> \
> -- Fail-closed GUC readers (wrapped in InitPlan SELECT inside RLS policies)\
> CREATE OR REPLACE FUNCTION comms.current_company_id() RETURNS uuid\
> LANGUAGE sql STABLE PARALLEL SAFE AS \$\$\
> SELECT nullif(current_setting('flexcrm.company_id', true), '')::uuid;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION comms.current_actor_id() RETURNS uuid\
> LANGUAGE sql STABLE PARALLEL SAFE AS \$\$\
> SELECT nullif(current_setting('flexcrm.actor_id', true), '')::uuid;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION comms.current_company_mode() RETURNS text\
> LANGUAGE sql STABLE PARALLEL SAFE AS \$\$\
> SELECT coalesce(nullif(current_setting('flexcrm.company_mode', true), ''), 'single');\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION comms.allowed_company_ids() RETURNS uuid\[\]\
> LANGUAGE sql STABLE PARALLEL SAFE AS \$\$\
> SELECT CASE\
> WHEN nullif(current_setting('flexcrm.allowed_company_ids', true), '') IS NULL\
> THEN ARRAY\[\]::uuid\[\]\
> ELSE string_to_array(current_setting('flexcrm.allowed_company_ids', true), ',')::uuid\[\]\
> END;\
> \$\$;\
> \
> -- ----------------------------------------------------------------------------\
> -- 1. comms.msg_channel_scopes (L2 Holding Scope & Sequence Counter for MessengerSpace)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_channel_scopes (\
> chatom_channel_id uuid PRIMARY KEY,\
> space_key text NOT NULL DEFAULT 'messenger',\
> company_id uuid NULL,\
> visibility_scope text NOT NULL,\
> channel_kind text NOT NULL,\
> is_cross_company boolean NOT NULL DEFAULT false,\
> is_frozen boolean NOT NULL DEFAULT false,\
> acl_version bigint NOT NULL DEFAULT 1,\
> last_message_seq bigint NOT NULL DEFAULT 0,\
> last_root_message_seq bigint NOT NULL DEFAULT 0,\
> last_message_at timestamptz NULL,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT chk_msg_channel_scopes_space\
> CHECK (space_key = 'messenger'),\
> CONSTRAINT chk_msg_channel_scopes_visibility\
> CHECK (visibility_scope IN (\
> 'company_dm', 'company_public', 'company_private', 'holding_dm', 'holding_shared'\
> )),\
> CONSTRAINT chk_msg_channel_scopes_kind\
> CHECK (channel_kind IN ('direct', 'company_direct', 'group_dm', 'team_public', 'team_private')),\
> CONSTRAINT chk_msg_channel_scopes_company_binding\
> CHECK (\
> (visibility_scope IN ('company_dm', 'company_public', 'company_private')\
> AND company_id IS NOT NULL AND is_cross_company = false)\
> OR\
> (visibility_scope IN ('holding_dm', 'holding_shared')\
> AND company_id IS NULL AND is_cross_company = true)\
> ),\
> CONSTRAINT chk_msg_channel_scopes_seq_nonneg\
> CHECK (acl_version \>= 1 AND last_message_seq \>= 0 AND last_root_message_seq \>= 0\
> AND last_root_message_seq \<= last_message_seq)\
> -- Same-schema FK applied in post-sync host migration:\
> -- FOREIGN KEY (chatom_channel_id) REFERENCES comms.chatom_msg_channels(id) ON DELETE CASCADE\
> );\
> \
> CREATE INDEX idx_msg_channel_scopes_company_vis\
> ON comms.msg_channel_scopes (company_id, visibility_scope, last_message_at DESC)\
> WHERE company_id IS NOT NULL;\
> \
> CREATE INDEX idx_msg_channel_scopes_holding\
> ON comms.msg_channel_scopes (visibility_scope, last_message_at DESC)\
> WHERE company_id IS NULL;\
> \
> -- ----------------------------------------------------------------------------\
> -- 2. comms.msg_channel_company_grants (Slack Connect analog for holding_shared)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_channel_company_grants (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> chatom_channel_id uuid NOT NULL REFERENCES comms.msg_channel_scopes(chatom_channel_id) ON DELETE CASCADE,\
> company_id uuid NOT NULL,\
> can_invite boolean NOT NULL DEFAULT false,\
> granted_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_msg_channel_company_grants UNIQUE (chatom_channel_id, company_id)\
> );\
> \
> CREATE INDEX idx_msg_channel_company_grants_cmp\
> ON comms.msg_channel_company_grants (company_id, chatom_channel_id);\
> \
> -- ----------------------------------------------------------------------------\
> -- 3. comms.msg_member_watermarks & msg_thread_subscriptions (O(1) seq-delta)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_member_watermarks (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NULL,\
> chatom_channel_id uuid NOT NULL REFERENCES comms.msg_channel_scopes(chatom_channel_id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> last_read_message_id uuid NULL,\
> last_read_seq bigint NOT NULL DEFAULT 0,\
> last_read_root_seq bigint NOT NULL DEFAULT 0,\
> last_read_at timestamptz NULL,\
> unread_mentions_count integer NOT NULL DEFAULT 0,\
> notification_level text NOT NULL DEFAULT 'all',\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_msg_member_watermarks UNIQUE (chatom_channel_id, user_id),\
> CONSTRAINT chk_msg_member_watermarks_nonneg\
> CHECK (last_read_seq \>= 0 AND last_read_root_seq \>= 0 AND unread_mentions_count \>= 0),\
> CONSTRAINT chk_msg_member_watermarks_notif\
> CHECK (notification_level IN ('all', 'mentions_only', 'muted'))\
> );\
> \
> CREATE INDEX idx_msg_member_watermarks_user_badge\
> ON comms.msg_member_watermarks (user_id, company_id)\
> INCLUDE (chatom_channel_id, last_read_seq, last_read_root_seq, unread_mentions_count, notification_level);\
> \
> CREATE TABLE comms.msg_thread_subscriptions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NULL,\
> space_key text NOT NULL,\
> chatom_channel_id uuid NOT NULL,\
> thread_root_id uuid NOT NULL,\
> user_id uuid NOT NULL,\
> last_read_reply_seq bigint NOT NULL DEFAULT 0,\
> unread_mentions_count integer NOT NULL DEFAULT 0,\
> is_muted boolean NOT NULL DEFAULT false,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_msg_thread_subs UNIQUE (chatom_channel_id, thread_root_id, user_id),\
> CONSTRAINT chk_msg_thread_subs_space CHECK (space_key IN ('messenger', 'entity_discussions', 'omnichannel')),\
> CONSTRAINT chk_msg_thread_subs_nonneg CHECK (last_read_reply_seq \>= 0 AND unread_mentions_count \>= 0)\
> );\
> \
> CREATE INDEX idx_msg_thread_subs_user\
> ON comms.msg_thread_subscriptions (user_id, company_id)\
> WHERE is_muted = false;\
> \
> -- ----------------------------------------------------------------------------\
> -- 4. comms.msg_entity_channels (Polymorphic Entity \<-\> EntityDiscussionsSpace)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_entity_channels (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> space_key text NOT NULL DEFAULT 'entity_discussions',\
> entity_type text NOT NULL,\
> entity_id uuid NOT NULL,\
> chatom_channel_id uuid NOT NULL UNIQUE,\
> acl_version bigint NOT NULL DEFAULT 1,\
> status text NOT NULL DEFAULT 'active',\
> last_message_seq bigint NOT NULL DEFAULT 0,\
> active_msg_count bigint NOT NULL DEFAULT 0,\
> last_message_at timestamptz NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_msg_entity_channels_entity\
> UNIQUE (company_id, space_key, entity_type, entity_id),\
> CONSTRAINT chk_msg_entity_channels_space\
> CHECK (space_key = 'entity_discussions'),\
> CONSTRAINT chk_msg_entity_channels_type\
> CHECK (entity_type IN (\
> 'deal', 'lead', 'ticket', 'company', 'contact',\
> 'task', 'document', 'feed_post', 'work_order'\
> )),\
> CONSTRAINT chk_msg_entity_channels_status\
> CHECK (status IN ('active', 'archived', 'erased')),\
> CONSTRAINT chk_msg_entity_channels_counters\
> CHECK (acl_version \>= 1 AND last_message_seq \>= 0 AND active_msg_count \>= 0)\
> -- Same-schema FK applied in post-sync host migration:\
> -- FOREIGN KEY (chatom_channel_id) REFERENCES comms.chatom_ent_channels(id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_msg_entity_channels_lookup\
> ON comms.msg_entity_channels (company_id, entity_type, entity_id)\
> INCLUDE (chatom_channel_id, acl_version, status, last_message_seq);\
> \
> -- ----------------------------------------------------------------------------\
> -- 5. comms.msg_entity_subscriptions (O(subs) unread & watermarks for withoutMembers)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_entity_subscriptions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> chatom_channel_id uuid NOT NULL REFERENCES comms.msg_entity_channels(chatom_channel_id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> subscription_reason text NOT NULL,\
> is_following boolean NOT NULL DEFAULT true,\
> is_revoked boolean NOT NULL DEFAULT false,\
> notification_level text NOT NULL DEFAULT 'all',\
> last_read_message_id uuid NULL,\
> last_read_seq bigint NOT NULL DEFAULT 0,\
> last_read_at timestamptz NULL,\
> unread_mentions_count integer NOT NULL DEFAULT 0,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT uq_msg_entity_subs UNIQUE (company_id, chatom_channel_id, user_id),\
> CONSTRAINT chk_msg_entity_subs_reason\
> CHECK (subscription_reason IN ('creator', 'owner', 'assignee', 'watcher', 'participant', 'mention', 'manual')),\
> CONSTRAINT chk_msg_entity_subs_notif\
> CHECK (notification_level IN ('all', 'mentions_only', 'muted')),\
> CONSTRAINT chk_msg_entity_subs_nonneg\
> CHECK (last_read_seq \>= 0 AND unread_mentions_count \>= 0)\
> );\
> \
> CREATE INDEX idx_msg_entity_subs_unread_badge\
> ON comms.msg_entity_subscriptions (company_id, user_id)\
> INCLUDE (chatom_channel_id, last_read_seq, unread_mentions_count, notification_level)\
> WHERE is_following = true AND is_revoked = false;\
> \
> CREATE INDEX idx_msg_entity_subs_channel_revocation\
> ON comms.msg_entity_subscriptions (chatom_channel_id, user_id)\
> WHERE is_revoked = false;\
> \
> -- ----------------------------------------------------------------------------\
> -- 6. comms.msg_realtime_publish_intents (Idempotent Reverb deliver\|clear Outbox)\
> -- Convention: recipient_id = target user_id for \`clear\` / user-scoped events;\
> -- recipient_id = chatom_channel_id for channel-scoped \`deliver\` events.\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_realtime_publish_intents (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NULL,\
> source_event_id uuid NOT NULL,\
> recipient_id uuid NOT NULL,\
> disposition text NOT NULL,\
> space_key text NOT NULL,\
> chatom_channel_id uuid NULL,\
> reverb_channel text NOT NULL,\
> event_name text NOT NULL,\
> acl_version bigint NULL,\
> payload jsonb NOT NULL DEFAULT '{}'::jsonb,\
> status text NOT NULL DEFAULT 'pending',\
> attempts smallint NOT NULL DEFAULT 0,\
> last_error text NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> published_at timestamptz NULL,\
> \
> CONSTRAINT uq_msg_rt_intents_dedup\
> UNIQUE (source_event_id, recipient_id, disposition),\
> CONSTRAINT chk_msg_rt_intents_disposition\
> CHECK (disposition IN ('deliver', 'clear')),\
> CONSTRAINT chk_msg_rt_intents_status\
> CHECK (status IN ('pending', 'published', 'dead_letter')),\
> CONSTRAINT chk_msg_rt_intents_space\
> CHECK (space_key IN ('messenger', 'entity_discussions', 'omnichannel', 'user_control')),\
> CONSTRAINT chk_msg_rt_intents_attempts\
> CHECK (attempts \>= 0)\
> );\
> \
> CREATE INDEX idx_msg_rt_intents_pending\
> ON comms.msg_realtime_publish_intents (created_at ASC)\
> WHERE status = 'pending';\
> \
> -- ----------------------------------------------------------------------------\
> -- 7. comms.msg_omnichannel_bindings (External Channel \<-\> crm_conversations \<-\> Chatom)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_omnichannel_bindings (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> space_key text NOT NULL DEFAULT 'omnichannel',\
> chatom_channel_id uuid NOT NULL UNIQUE,\
> crm_conversation_id uuid NOT NULL UNIQUE,\
> provider text NOT NULL,\
> connector_account_id uuid NOT NULL,\
> external_thread_id text NOT NULL,\
> external_sender_handle text NOT NULL,\
> match_confidence text NOT NULL DEFAULT 'none',\
> session_policy text NOT NULL DEFAULT 'single_conversation',\
> customer_service_window_expires_at timestamptz NULL,\
> acl_version bigint NOT NULL DEFAULT 1,\
> status text NOT NULL DEFAULT 'open',\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT chk_msg_omni_space\
> CHECK (space_key = 'omnichannel'),\
> CONSTRAINT chk_msg_omni_provider\
> CHECK (provider IN ('telegram', 'whatsapp', 'email', 'telephony', 'webchat')),\
> CONSTRAINT chk_msg_omni_match_conf\
> CHECK (match_confidence IN ('exact', 'fuzzy', 'none')),\
> CONSTRAINT chk_msg_omni_session_pol\
> CHECK (session_policy IN ('single_conversation', 'ticket_per_session')),\
> CONSTRAINT chk_msg_omni_status\
> CHECK (status IN ('open', 'pending', 'resolved', 'archived'))\
> -- Same-schema FK applied in post-sync host migration:\
> -- FOREIGN KEY (chatom_channel_id) REFERENCES comms.chatom_omni_channels(id) ON DELETE RESTRICT\
> );\
> \
> -- At most one active (open\|pending) binding per external thread; allows multiple historical resolved tickets\
> CREATE UNIQUE INDEX uq_msg_omni_active_thread\
> ON comms.msg_omnichannel_bindings (company_id, provider, connector_account_id, external_thread_id)\
> WHERE status IN ('open', 'pending');\
> \
> CREATE INDEX idx_msg_omni_bindings_conv\
> ON comms.msg_omnichannel_bindings (company_id, crm_conversation_id);\
> \
> -- ----------------------------------------------------------------------------\
> -- 8. comms.msg_omnichannel_delivery_log (Hard DB Whisper Barrier + Dedupe)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_omnichannel_delivery_log (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> binding_id uuid NOT NULL REFERENCES comms.msg_omnichannel_bindings(id) ON DELETE CASCADE,\
> chatom_message_id uuid NULL,\
> direction text NOT NULL,\
> message_kind text NOT NULL,\
> provider text NOT NULL,\
> external_message_id text NULL,\
> external_idempotency_key text NOT NULL,\
> media_group_id text NULL,\
> delivery_status text NOT NULL DEFAULT 'queued',\
> provider_error_code text NULL,\
> provider_error_detail text NULL,\
> attempts smallint NOT NULL DEFAULT 0,\
> next_retry_at timestamptz NULL,\
> sent_at timestamptz NULL,\
> delivered_at timestamptz NULL,\
> read_at timestamptz NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> -- STRUCTURAL ZERO-LEAK WHISPER BARRIER: 'internal_whisper' is physically rejected (SQLSTATE 23514)\
> CONSTRAINT chk_msg_omni_log_no_whisper\
> CHECK (message_kind IN ('external_inbound', 'external_reply', 'template_reply')),\
> CONSTRAINT chk_msg_omni_log_direction\
> CHECK (\
> (direction = 'inbound' AND message_kind = 'external_inbound')\
> OR\
> (direction = 'outbound' AND message_kind IN ('external_reply', 'template_reply'))\
> ),\
> CONSTRAINT chk_msg_omni_log_status\
> CHECK (delivery_status IN (\
> 'received', 'queued', 'dispatching', 'sent', 'delivered', 'read',\
> 'failed_retryable', 'failed_permanent'\
> )),\
> CONSTRAINT uq_msg_omni_log_idempotency\
> UNIQUE (company_id, external_idempotency_key)\
> );\
> \
> CREATE UNIQUE INDEX uq_msg_omni_log_provider_ext_id\
> ON comms.msg_omnichannel_delivery_log (company_id, provider, external_message_id)\
> WHERE external_message_id IS NOT NULL;\
> \
> CREATE INDEX idx_msg_omni_log_outbound_queue\
> ON comms.msg_omnichannel_delivery_log (next_retry_at ASC NULLS FIRST, created_at ASC)\
> WHERE direction = 'outbound' AND delivery_status IN ('queued', 'failed_retryable');\
> \
> -- ----------------------------------------------------------------------------\
> -- 9. comms.msg_search_index (Sidecar ACL-Safe PG 19 FTS + pg_trgm, 0 ALTER)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_search_index (\
> message_id uuid PRIMARY KEY,\
> company_id uuid NULL,\
> space_key text NOT NULL,\
> chatom_channel_id uuid NOT NULL,\
> entity_type text NULL,\
> entity_id uuid NULL,\
> sender_id uuid NOT NULL,\
> visibility_scope text NOT NULL,\
> message_visibility text NOT NULL DEFAULT 'internal_team',\
> body_normalized text NOT NULL,\
> tsv_ru_en tsvector GENERATED ALWAYS AS (\
> to_tsvector('russian'::regconfig, body_normalized)\
> \|\| to_tsvector('english'::regconfig, body_normalized)\
> ) STORED,\
> message_created_at timestamptz NOT NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT chk_msg_search_space\
> CHECK (space_key IN ('messenger', 'entity_discussions', 'omnichannel')),\
> CONSTRAINT chk_msg_search_msg_vis\
> CHECK (message_visibility IN ('internal_team', 'external_visible', 'internal_whisper')),\
> CONSTRAINT chk_msg_search_scope\
> CHECK (\
> (space_key = 'entity_discussions' AND company_id IS NOT NULL AND entity_type IS NOT NULL AND entity_id IS NOT NULL)\
> OR (space_key = 'omnichannel' AND company_id IS NOT NULL)\
> OR (space_key = 'messenger')\
> )\
> );\
> \
> CREATE INDEX idx_msg_search_tsv_gin ON comms.msg_search_index USING GIN (tsv_ru_en);\
> CREATE INDEX idx_msg_search_trgm_gin ON comms.msg_search_index USING GIN (body_normalized gin_trgm_ops);\
> CREATE INDEX idx_msg_search_company_space_time\
> ON comms.msg_search_index (company_id, space_key, message_created_at DESC);\
> \
> -- ----------------------------------------------------------------------------\
> -- 10. comms.msg_erasure_jobs & msg_erasure_receipts (Fail-Closed GDPR / 152-ФЗ)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_erasure_jobs (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NULL,\
> idempotency_key text NOT NULL UNIQUE,\
> subject_id uuid NOT NULL,\
> subject_type text NOT NULL DEFAULT 'user',\
> erasure_mode text NOT NULL,\
> legal_basis text NOT NULL,\
> requested_by uuid NOT NULL,\
> status text NOT NULL DEFAULT 'preflight',\
> spaces_checked text\[\] NOT NULL DEFAULT ARRAY\[\]::text\[\],\
> inventory_snapshot jsonb NOT NULL DEFAULT '{}'::jsonb,\
> checkpoint jsonb NOT NULL DEFAULT '{}'::jsonb,\
> held_artifacts jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> failure_reason text NULL,\
> started_at timestamptz NOT NULL DEFAULT now(),\
> completed_at timestamptz NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT chk_msg_erasure_subject_type CHECK (subject_type IN ('user', 'external_contact')),\
> CONSTRAINT chk_msg_erasure_mode CHECK (erasure_mode IN ('anonymize_business_context', 'full_purge')),\
> CONSTRAINT chk_msg_erasure_status CHECK (status IN (\
> 'preflight', 'preflight_failed', 'running',\
> 'completed', 'completed_with_legal_holds', 'failed'\
> ))\
> );\
> \
> CREATE TABLE comms.msg_erasure_receipts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> erasure_job_id uuid NOT NULL UNIQUE REFERENCES comms.msg_erasure_jobs(id) ON DELETE RESTRICT,\
> company_id uuid NULL,\
> subject_hash text NOT NULL, -- SHA-256(salt \|\| subject_id), 0 raw PII\
> outcome text NOT NULL,\
> canonical_payload_jcs jsonb NOT NULL,\
> signature_alg text NOT NULL DEFAULT 'hmac-sha256-v1',\
> signature text NOT NULL,\
> issued_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT chk_msg_erasure_receipt_outcome\
> CHECK (outcome IN ('completed', 'completed_with_legal_holds'))\
> );\
> \
> -- ----------------------------------------------------------------------------\
> -- 11. comms.msg_retention_policies (Global per-Space & per-Channel TTL rules)\
> -- ----------------------------------------------------------------------------\
> CREATE TABLE comms.msg_retention_policies (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> space_key text NOT NULL,\
> chatom_channel_id uuid NULL,\
> retain_days integer NOT NULL,\
> preserve_pinned boolean NOT NULL DEFAULT true,\
> files_only boolean NOT NULL DEFAULT false,\
> is_enabled boolean NOT NULL DEFAULT true,\
> updated_by uuid NOT NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT chk_msg_retention_space CHECK (space_key IN ('messenger', 'entity_discussions', 'omnichannel')),\
> CONSTRAINT chk_msg_retention_days CHECK (retain_days \>= 1)\
> );\
> \
> CREATE UNIQUE INDEX uq_msg_retention_global\
> ON comms.msg_retention_policies (company_id, space_key)\
> WHERE chatom_channel_id IS NULL;\
> \
> CREATE UNIQUE INDEX uq_msg_retention_channel\
> ON comms.msg_retention_policies (company_id, chatom_channel_id)\
> WHERE chatom_channel_id IS NOT NULL;\
> \
> -- ============================================================================\
> -- ENABLE + FORCE ROW LEVEL SECURITY & Fail-Closed InitPlan Policies (\`comms_runtime\`)\
> -- ============================================================================\
> ALTER TABLE comms.msg_channel_scopes ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_channel_scopes FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_channel_company_grants ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_channel_company_grants FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_member_watermarks ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_member_watermarks FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_thread_subscriptions ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_thread_subscriptions FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_entity_channels ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_entity_channels FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_entity_subscriptions ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_entity_subscriptions FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_realtime_publish_intents ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_realtime_publish_intents FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_omnichannel_bindings ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_omnichannel_bindings FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_omnichannel_delivery_log ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_omnichannel_delivery_log FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_search_index ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_search_index FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_erasure_jobs ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_erasure_jobs FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_erasure_receipts ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_erasure_receipts FORCE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_retention_policies ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE comms.msg_retention_policies FORCE ROW LEVEL SECURITY;\
> \
> -- Strict single-company L2 isolation (passes both INSERT and SELECT for PG 19 ON CONFLICT DO SELECT)\
> CREATE POLICY p_rls_msg_entity_channels ON comms.msg_entity_channels\
> FOR ALL TO comms_runtime\
> USING (company_id = (SELECT comms.current_company_id()))\
> WITH CHECK (company_id = (SELECT comms.current_company_id()));\
> \
> CREATE POLICY p_rls_msg_entity_subs ON comms.msg_entity_subscriptions\
> FOR ALL TO comms_runtime\
> USING (company_id = (SELECT comms.current_company_id()))\
> WITH CHECK (company_id = (SELECT comms.current_company_id()));\
> \
> CREATE POLICY p_rls_msg_omni_bindings ON comms.msg_omnichannel_bindings\
> FOR ALL TO comms_runtime\
> USING (company_id = (SELECT comms.current_company_id()))\
> WITH CHECK (company_id = (SELECT comms.current_company_id()));\
> \
> CREATE POLICY p_rls_msg_omni_delivery_log ON comms.msg_omnichannel_delivery_log\
> FOR ALL TO comms_runtime\
> USING (company_id = (SELECT comms.current_company_id()))\
> WITH CHECK (company_id = (SELECT comms.current_company_id()));\
> \
> CREATE POLICY p_rls_msg_channel_company_grants ON comms.msg_channel_company_grants\
> FOR ALL TO comms_runtime\
> USING (\
> company_id = (SELECT comms.current_company_id())\
> OR company_id = ANY ((SELECT comms.allowed_company_ids()))\
> )\
> WITH CHECK (company_id = (SELECT comms.current_company_id()));\
> \
> CREATE POLICY p_rls_msg_retention_policies ON comms.msg_retention_policies\
> FOR ALL TO comms_runtime\
> USING (company_id = (SELECT comms.current_company_id()))\
> WITH CHECK (company_id = (SELECT comms.current_company_id()));\
> \
> -- Dual-mode L2 + Holding policies (strictly fail-closed when session GUCs are empty)\
> CREATE POLICY p_rls_msg_channel_scopes ON comms.msg_channel_scopes\
> FOR ALL TO comms_runtime\
> USING (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND visibility_scope = 'holding_dm'\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> OR (\
> company_id IS NULL\
> AND visibility_scope = 'holding_shared'\
> AND (\
> (SELECT comms.current_company_mode()) = 'system_worker'\
> OR EXISTS (\
> SELECT 1 FROM comms.msg_channel_company_grants g\
> WHERE g.chatom_channel_id = comms.msg_channel_scopes.chatom_channel_id\
> AND g.company_id = (SELECT comms.current_company_id())\
> )\
> )\
> )\
> )\
> WITH CHECK (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND is_cross_company = true\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> );\
> \
> CREATE POLICY p_rls_msg_member_watermarks ON comms.msg_member_watermarks\
> FOR ALL TO comms_runtime\
> USING (\
> (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> )\
> AND (\
> user_id = (SELECT comms.current_actor_id())\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> WITH CHECK (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> );\
> \
> CREATE POLICY p_rls_msg_thread_subs ON comms.msg_thread_subscriptions\
> FOR ALL TO comms_runtime\
> USING (\
> (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> )\
> AND (\
> user_id = (SELECT comms.current_actor_id())\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> WITH CHECK (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> );\
> \
> CREATE POLICY p_rls_msg_search_index ON comms.msg_search_index\
> FOR ALL TO comms_runtime\
> USING (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND visibility_scope = 'holding_dm'\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> OR (\
> company_id IS NULL\
> AND visibility_scope = 'holding_shared'\
> AND (\
> (SELECT comms.current_company_mode()) = 'system_worker'\
> OR EXISTS (\
> SELECT 1 FROM comms.msg_channel_company_grants g\
> WHERE g.chatom_channel_id = comms.msg_search_index.chatom_channel_id\
> AND g.company_id = (SELECT comms.current_company_id())\
> )\
> )\
> )\
> )\
> WITH CHECK (\
> company_id = (SELECT comms.current_company_id())\
> OR (\
> company_id IS NULL\
> AND visibility_scope IN ('holding_dm', 'holding_shared')\
> AND (\
> coalesce(array_length((SELECT comms.allowed_company_ids()), 1), 0) \>= 1\
> OR (SELECT comms.current_company_mode()) = 'system_worker'\
> )\
> )\
> );\
> \
> CREATE POLICY p_rls_msg_rt_intents ON comms.msg_realtime_publish_intents\
> FOR ALL TO comms_runtime\
> USING (\
> company_id = (SELECT comms.current_company_id())\
> OR (company_id IS NULL AND (SELECT comms.current_company_mode()) IN ('holding_scope', 'system_worker'))\
> )\
> WITH CHECK (\
> company_id = (SELECT comms.current_company_id())\
> OR (company_id IS NULL AND (SELECT comms.current_company_mode()) IN ('holding_scope', 'system_worker'))\
> );\
> \
> CREATE POLICY p_rls_msg_erasure_jobs ON comms.msg_erasure_jobs\
> FOR ALL TO comms_runtime\
> USING (\
> company_id = (SELECT comms.current_company_id())\
> OR (company_id IS NULL AND (SELECT comms.current_company_mode()) IN ('holding_scope', 'system_worker'))\
> )\
> WITH CHECK (\
> company_id = (SELECT comms.current_company_id())\
> OR (company_id IS NULL AND (SELECT comms.current_company_mode()) IN ('holding_scope', 'system_worker'))\
> );\
> \
> CREATE POLICY p_rls_msg_erasure_receipts ON comms.msg_erasure_receipts\
> FOR ALL TO comms_runtime\
> USING (\
> company_id = (SELECT comms.current_company_id())\
> OR (company_id IS NULL AND (SELECT comms.current_company_mode()) IN ('holding_scope', 'system_worker'))\
> )\
> WITH CHECK (\
> company_id = (SELECT comms.current_company_id())\
> OR (company_id IS NULL AND (SELECT comms.current_company_mode()) IN ('holding_scope', 'system_worker'))\
> );\
> \
> -- Minimal runtime grants (append-only receipts)\
> GRANT USAGE ON SCHEMA comms TO comms_runtime;\
> GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA comms TO comms_runtime;\
> REVOKE DELETE, UPDATE ON comms.msg_erasure_receipts FROM comms_runtime;

### 8.2 Архитектурные диаграммы Mermaid

#### Диаграмма 1. Полная ERD связки chatom\_\* и host-таблиц comms.msg\_\*

> Фрагмент кода
>
> erDiagram\
> chatom_msg_channels {\
> uuid id PK\
> text type\
> timestamptz created_at\
> }\
> chatom_msg_members {\
> uuid channel_id FK\
> uuid user_id\
> text role\
> }\
> chatom_msg_messages {\
> uuid id PK\
> uuid channel_id FK\
> uuid thread_root_id\
> uuid client_message_id\
> jsonb content\
> bigint revision\
> }\
> chatom_ent_channels {\
> uuid id PK\
> text type\
> timestamptz created_at\
> }\
> chatom_ent_messages {\
> uuid id PK\
> uuid channel_id FK\
> uuid sender_id\
> jsonb content\
> bigint revision\
> }\
> chatom_ent_agent_reply_slots {\
> uuid id PK\
> uuid channel_id FK\
> text status\
> timestamptz finalized_at\
> }\
> chatom_ent_agent_reply_changes {\
> uuid id PK\
> uuid slot_id FK\
> jsonb delta\
> }\
> chatom_omni_channels {\
> uuid id PK\
> text type\
> timestamptz created_at\
> }\
> chatom_omni_messages {\
> uuid id PK\
> uuid channel_id FK\
> jsonb content\
> bigint revision\
> }\
> \
> msg_channel_scopes {\
> uuid chatom_channel_id PK\
> uuid company_id\
> text visibility_scope\
> bigint acl_version\
> bigint last_message_seq\
> bigint last_root_message_seq\
> }\
> msg_channel_company_grants {\
> uuid id PK\
> uuid chatom_channel_id FK\
> uuid company_id\
> boolean can_invite\
> }\
> msg_member_watermarks {\
> uuid id PK\
> uuid chatom_channel_id FK\
> uuid user_id\
> bigint last_read_seq\
> int unread_mentions_count\
> }\
> msg_entity_channels {\
> uuid id PK\
> uuid company_id\
> text entity_type\
> uuid entity_id\
> uuid chatom_channel_id UK\
> bigint acl_version\
> bigint last_message_seq\
> }\
> msg_entity_subscriptions {\
> uuid id PK\
> uuid company_id\
> uuid chatom_channel_id FK\
> uuid user_id\
> bigint last_read_seq\
> boolean is_revoked\
> }\
> msg_omnichannel_bindings {\
> uuid id PK\
> uuid company_id\
> uuid chatom_channel_id UK\
> uuid crm_conversation_id UK\
> text provider\
> timestamptz customer_service_window_expires_at\
> }\
> msg_omnichannel_delivery_log {\
> uuid id PK\
> uuid binding_id FK\
> text direction\
> text message_kind\
> text external_idempotency_key\
> text delivery_status\
> }\
> msg_realtime_publish_intents {\
> uuid id PK\
> uuid source_event_id\
> uuid recipient_id\
> text disposition\
> text status\
> }\
> msg_search_index {\
> uuid message_id PK\
> uuid company_id\
> text space_key\
> text message_visibility\
> tsvector tsv_ru_en\
> }\
> msg_erasure_jobs {\
> uuid id PK\
> uuid subject_id\
> text erasure_mode\
> text status\
> jsonb held_artifacts\
> }\
> msg_erasure_receipts {\
> uuid id PK\
> uuid erasure_job_id UK\
> text subject_hash\
> text outcome\
> text signature\
> }\
> \
> ext_crm_deals_tasks {\
> uuid entity_id "Logical ref (apps/crm-core)"\
> }\
> ext_v_nodes {\
> uuid node_id "Logical ref (apps/office-files)"\
> }\
> ext_sck_posts {\
> uuid post_id "Logical ref (schema social)"\
> }\
> ext_crm_conversations {\
> uuid conversation_id "Logical ref (apps/crm-core)"\
> }\
> \
> chatom_msg_channels \|\|--\|\| msg_channel_scopes : "1:1 L2 scope"\
> chatom_msg_channels \|\|--o{ chatom_msg_members : "has members"\
> chatom_msg_channels \|\|--o{ chatom_msg_messages : "stores"\
> msg_channel_scopes \|\|--o{ msg_channel_company_grants : "holding_shared"\
> msg_channel_scopes \|\|--o{ msg_member_watermarks : "read watermarks"\
> \
> chatom_ent_channels \|\|--\|\| msg_entity_channels : "1:1 entity bind"\
> chatom_ent_channels \|\|--o{ chatom_ent_messages : "stores"\
> chatom_ent_channels \|\|--o{ chatom_ent_agent_reply_slots : "AI slots"\
> chatom_ent_agent_reply_slots \|\|--o{ chatom_ent_agent_reply_changes : "stream deltas"\
> msg_entity_channels \|\|--o{ msg_entity_subscriptions : "O(subs) unread"\
> \
> chatom_omni_channels \|\|--\|\| msg_omnichannel_bindings : "1:1 omni bind"\
> chatom_omni_channels \|\|--o{ chatom_omni_messages : "stores"\
> msg_omnichannel_bindings \|\|--o{ msg_omnichannel_delivery_log : "no-whisper egress"\
> \
> msg_erasure_jobs \|\|--o\| msg_erasure_receipts : "signed receipt"\
> \
> msg_entity_channels }o..\|\| ext_crm_deals_tasks : "Wire/Outbox (0 SQL FK)"\
> msg_entity_channels }o..\|\| ext_v_nodes : "Wire/Outbox (0 SQL FK)"\
> msg_entity_channels }o..\|\| ext_sck_posts : "Contract/Outbox (0 SQL FK)"\
> msg_omnichannel_bindings \|\|..\|\| ext_crm_conversations : "Wire/Outbox (0 SQL FK)"\
> chatom_msg_messages \|\|..o\| msg_search_index : "tx sync hook"\
> chatom_ent_messages \|\|..o\| msg_search_index : "tx sync hook"\
> chatom_omni_messages \|\|..o\| msg_search_index : "tx sync hook"

#### Диаграмма 2. Race-Free Lazy Creation msg_entity_channels + Tx0 ACL + Outbox -\> Reverb

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant C1 as "Client 1 (POST comment)"\
> participant C2 as "Client 2 (Concurrent POST)"\
> participant API as "EntityDiscussions API (FPM)"\
> participant Cache as "Redis 7 (ACL Epoch Cache)"\
> participant CRM as "apps/crm-core (Wire RPC)"\
> participant PG as "PG 19 (comms, comms_runtime)"\
> participant Relay as "Outbox Relay Worker"\
> participant Rev as "Laravel Reverb (:8081)"\
> \
> par Concurrent First Comment on New Deal\
> C1-\>\>API: "POST /api/v1/comms/discussions/deal/{dealId}/messages"\
> and\
> C2-\>\>API: "POST /api/v1/comms/discussions/deal/{dealId}/messages"\
> end\
> \
> Note over API,CRM: "Tx0 (strictly outside DB::transaction, Invariant I-4)"\
> API-\>\>Cache: "GET acl:dec:{cmp}:{uid}:{role}:{u_ep}:deal:{dealId}:{e_ep}"\
> Cache--\>\>API: "MISS"\
> API-\>\>CRM: "Wire RPC /internal/v1/crm/access/evaluate (Deadline + traceparent)"\
> CRM--\>\>API: "200 ALLOW {write: true, subscribers: \[owner, assignee\]}"\
> API-\>\>Cache: "SET acl:dec:... EX 60"\
> \
> Note over API,PG: "Tx1: Race-Free Lazy Provisioning (Invariant I-6: xact lock only)"\
> API-\>\>PG: "BEGIN; SET LOCAL flexcrm.company_id = \$cmp"\
> API-\>\>PG: "SELECT pg_advisory_xact_lock(hashtextextended('comms:ent_ch:...', 0))"\
> Note right of PG: "C1 acquires 64-bit xact lock; C2 waits until C1 COMMIT"\
> \
> API-\>\>PG: "Double-check SELECT msg_entity_channels -\> 0 rows (C1)"\
> API-\>\>PG: "Chatom EntityDiscussionsSpace::createChannel() -\> ch_uuid7"\
> API-\>\>PG: "INSERT msg_entity_channels ... ON CONFLICT DO SELECT RETURNING (OLD.id IS NULL)"\
> API-\>\>PG: "SELECT ... FROM msg_entity_channels WHERE chatom_channel_id = ch_uuid7 FOR SHARE"\
> API-\>\>PG: "INSERT chatom_ent_messages + msg_search_index + msg_entity_subscriptions"\
> API-\>\>PG: "UPDATE msg_entity_channels SET last_message_seq = last_message_seq + 1"\
> API-\>\>PG: "INSERT msg_realtime_publish_intents + OutboxWriter(comms.message.posted)"\
> API-\>\>PG: "COMMIT (C1 releases xact lock)"\
> API--\>\>C1: "201 Created {channel_id: ch_uuid7, acl_version: 1, message_id}"\
> \
> Note right of PG: "C2 wakes up after C1 COMMIT -\> finds ch_uuid7 on double-check"\
> API-\>\>PG: "Double-check SELECT msg_entity_channels -\> FOUND ch_uuid7 (C2, 0 orphan)"\
> API-\>\>PG: "SELECT ... FOR SHARE + INSERT message + seq++ + Outbox -\> COMMIT"\
> API--\>\>C2: "201 Created {channel_id: ch_uuid7, acl_version: 1, message_id}"\
> \
> Relay-\>\>PG: "Poll pending msg_realtime_publish_intents"\
> Relay-\>\>Cache: "Verify current acl:e_ep == intent.acl_version (v1)"\
> Relay-\>\>Rev: "POST /apps/{appId}/events -\> private-chatom.ent.{ch_uuid7}.v1"\
> Rev--\>\>C1: "WS message.posted (\< 250ms p95)"\
> Rev--\>\>C2: "WS message.posted (\< 250ms p95)"

#### Диаграмма 3. Live ACL Revocation / active_role_id Switch -\> Channel Rotation + disposition clear + Reconnection Recovery

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant Admin as "Owner / Auth Service"\
> participant Bus as "Event Bus (Outbox/FencedConsumer)"\
> participant Comms as "Comms ACL Revocation Handler"\
> participant PG as "PG 19 (comms)"\
> participant Cache as "Redis 7"\
> participant Rev as "Laravel Reverb (:8081)"\
> participant AuthU as "Authorized Client A"\
> participant RevU as "Revoked / Role-Switched Client B"\
> \
> Note over AuthU,RevU: "Both subscribed to private-chatom.ent.{ch}.v1 and private-user.{uid}"\
> \
> alt Case 1 Entity ACL Revoked\
> Admin-\>\>Bus: "Emit access.acl_revoked {entity: deal, revoked_user: B}"\
> Bus-\>\>Comms: "Consume via FencedConsumer"\
> Comms-\>\>PG: "BEGIN; UPDATE msg_entity_channels SET acl_version = acl_version + 1 (FOR NO KEY UPDATE)"\
> Note right of PG: "Serializes against in-flight FOR SHARE message commits (closes 10ms race)"\
> Comms-\>\>PG: "UPDATE msg_entity_subscriptions SET is_revoked = true WHERE user_id = B"\
> Comms-\>\>PG: "INSERT msg_realtime_publish_intents (source_event_id, B, 'clear') ON CONFLICT DO NOTHING"\
> Comms-\>\>PG: "COMMIT -\> new acl_version = 2"\
> Comms-\>\>Cache: "SET acl:e_ep:deal:{id} 2 EX 3600"\
> Comms-\>\>Rev: "Broadcast channel.rotated {new_acl_version: 2} on v1 (0 msg payload)"\
> Comms-\>\>Rev: "Broadcast channel.clear on private-user.B"\
> Rev--\>\>RevU: "WS channel.clear (even if Client B ignores it, v1 is permanently silent)"\
> Rev--\>\>AuthU: "WS channel.rotated {new_acl_version: 2}"\
> AuthU-\>\>Comms: "POST /api/v1/realtime/auth (private-chatom.ent.{ch}.v2)"\
> Comms--\>\>AuthU: "200 HMAC auth -\> seamless hot-swap to v2 + unsubscribe v1"\
> RevU-\>\>Comms: "Attempt POST /api/v1/realtime/auth (private-chatom.ent.{ch}.v2)"\
> Comms--\>\>RevU: "403 Forbidden (0 bytes of new messages leaked)"\
> else Case 2 Active Role Switched Admin to Accountant\
> Admin-\>\>Bus: "Emit access.active_role.switched {actor: B, new_role: Accountant}"\
> Bus-\>\>Comms: "Consume via FencedConsumer"\
> Comms-\>\>Cache: "INCR acl:u_ep:B (O(1) invalidates all 500k entity decisions)"\
> Comms-\>\>PG: "INSERT msg_realtime_publish_intents (event_id, B, 'clear', scope: all_entity_channels)"\
> Comms-\>\>Rev: "Broadcast session.role_switched (disposition: clear) -\> private-user.B (all tabs)"\
> Comms-\>\>Rev: "POST /apps/{appId}/users/{B}/terminate_connections (UsersTerminateController)"\
> Rev--xRevU: "Server forcibly closes all WS connections of User B"\
> end\
> \
> Note over AuthU,RevU: "Reconnection Recovery (Jittered Exponential Backoff 1s..30s)"\
> RevU-\>\>Rev: "Reconnect WS + pusher:signin (new active_role_id)"\
> RevU-\>\>Comms: "POST /api/v1/comms/sync/bootstrap {channels: {ch: {v1, after_msg_id, rev}}}"\
> Comms--\>\>RevU: "{revoked: \[ch\], active: {dm1: {acl_ver: 1, delta_msgs: \[...\]}}}"\
> RevU-\>\>RevU: "Wipe ch from local UI/store; apply delta_msgs; retry pending with client_message_id"

#### Диаграмма 4. Омниканальный поток + internal_whisper + AI-бот с Disclosure-ACL

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant Ext as "External Client (TG / WA)"\
> participant Hook as "Omnichannel Webhook Ingress"\
> participant Q as "Ingress Worker + ClamAV + Proxyma"\
> participant CRM as "apps/crm-core (crm_conversations)"\
> participant Comms as "Chatom OmnichannelSpace + PG 19"\
> participant Op as "CRM Operator (UI)"\
> participant AI as "apps/ai-gateway (KnowKitDurableAgentHandler)"\
> \
> Ext-\>\>Hook: "POST /webhooks/omni/whatsapp/{binding_key} (X-Hub-Signature-256)"\
> Hook-\>\>Hook: "Constant-time HMAC verify + enqueue raw payload"\
> Hook--\>\>Ext: "200 OK (\< 200ms, prevents Meta retry storm)"\
> \
> Q-\>\>Comms: "INSERT msg_omnichannel_delivery_log (provider, wamid) ON CONFLICT DO NOTHING"\
> Q-\>\>Q: "Fetch WA media (\< 5m TTL) via SSRF-pinned Proxyma -\> S3 CAS (If-None-Match: \*)"\
> Q-\>\>Q: "Fail-closed ClamAV \>= 1.5.5 zINSTREAM scan -\> CLEAN"\
> Q-\>\>CRM: "Wire RPC /internal/v1/crm/conversations/resolve_inbound (H2/H3 no auto-merge)"\
> CRM--\>\>Q: "{crm_conversation_id, match_confidence: exact\|fuzzy\|none}"\
> Q-\>\>Comms: "Update msg_omnichannel_bindings (WA 24h window = now + 24h) + post external_inbound"\
> Q-\>\>CRM: "Outbox comms.omnichannel.message_received -\> TimelineWriter"\
> Comms--\>\>Op: "Reverb WS push: new external client message"\
> \
> Note over Op,Comms: "Private Team Whisper (4-Layer Zero-Leak Barrier)"\
> Op-\>\>Comms: "POST /api/v1/comms/omnichannel/{bindingId}/whisper"\
> Comms-\>\>Comms: "Save chatom_omni_messages (kind: omni.internal_whisper, visibility: internal_only)"\
> Note right of Comms: "NEVER touches msg_omnichannel_delivery_log (PG CHECK rejects internal_whisper)"\
> Comms--\>\>Op: "Reverb WS push to internal operators ONLY (0 bytes to Proxyma / Ext)"\
> \
> Note over Op,AI: "AI Bot Triggered (@knowkit) with Dual-Narrowing & 152-FZ PII Masking"\
> Op-\>\>Comms: "Whisper: '@knowkit проверь условия договора по клиенту'"\
> Comms-\>\>Comms: "Tx0: Check Tariffler AI credits + compute AudienceVisibleFloor + mask PII (ai_pii_map)"\
> Comms-\>\>AI: "Wire RPC -\> KnowKitDurableAgentHandler (masked prompt + Pre-Retrieval ACL predicate)"\
> AI-\>\>Comms: "Stream deltas -\> chatom_omni_agent_reply_slots / changes (agentools.response v1)"\
> Comms-\>\>Comms: "Re-verify EVERY agentools.ai-citation v3 against AudienceVisibleFloor"\
> alt Any citation narrower than channel audience\
> Comms-\>\>Comms: "ABORT & redact slot -\> send ephemeral private notice to Operator"\
> else All citations authorized\
> Comms-\>\>Comms: "Unmask PII locally -\> finalize internal_whisper AI slot + action-ref v2"\
> Comms--\>\>Op: "Reverb WS: AI draft card (sending to client requires Reply / ConfirmationGate)"\
> end

### 8.3 Матрица граничных случаев (14 критических кейсов)

| **\#** | **Граничный случай** | **Вектор риска** | **Инженерное решение и гарантия** |
|----|----|----|----|
| **1** | **Гонка создания первого комментария** (5 параллельных запросов на новую сделку) | 4 orphan-канала в chatom_ent_channels или SQLSTATE 23505 у клиентов 2..5 | Tx1 pg_advisory_xact_lock(hashtextextended(...)) до Chatom::createChannel() + double-check SELECT + PG 19 INSERT ... ON CONFLICT DO SELECT<sup>92</sup>. Ровно 1 канал, 0 orphan, 0 23505. |
| **2** | **Broadcast в момент отзыва прав (10 мс гонка)** | Сообщение коммитится на v1 одновременно с отзывом прав и улетает отозванному сокету | Tx1 отправки сообщения держит FOR SHARE на msg_entity_channels; Tx отзыва прав выполняет UPDATE ... SET acl_version = acl_version + 1 (FOR NO KEY UPDATE, конфликтует с FOR SHARE). Relay-воркер сверяет acl:e_ep перед HTTP POST в Reverb и публикует только в актуальный v2. |
| **3** | **Утечка приватного документа через AI-бота в групповом канале** | Админ просит @knowkit в \#sales резюмировать секретный файл из Vaulter; Junior читает ответ | Pre-Retrieval ACL-фильтр сужается до AudienceVisibleFloor канала<sup>139</sup>. Второй контур верифицирует каждый agentools.ai-citation v3 до финализации и при нарушении отменяет весь слот, отправляя автору подсказку перейти в 1:1 DM. |
| **4** | **Случайная отправка internal_whisper внешнему клиенту** | Ошибка UI-флага или ретрая воркера раскрывает внутреннюю заметку клиенту в WhatsApp/Telegram | 4-уровневый барьер: раздельные endpoints (/reply vs /whisper), отдельный content.kind = 'omni.internal_whisper', PG CHECK на msg_omnichannel_delivery_log (SQLSTATE 23514) и hard-assert в OmnichannelOutboundRelay. |
| **5** | **Переключение active_role_id в 1 из 2 открытых вкладок браузера** | Вкладка 1 стала «Бухгалтером», а Вкладка 2 продолжает получать WS-события сделок «Админа» | access.active_role.switched инкрементирует acl:u_ep:{actor_id}, рассылает disposition = 'clear' в private-user.{actor_id} (обе вкладки сбрасывают state) и вызывает UsersTerminateController (terminate_connections по actor_id или actor_id:session_id)<sup>4</sup>. |
| **6** | **@mention пользователя без прав на сделку** | Авто-выдача прав (дефект Bitrix24<sup>7</sup>) или утечка названия сделки через пуш | Батчевая ACL-проверка адресатов в MentionFanOutJob: пользователь без прав не подписывается и не получает уведомление; автор получает приватное mention.no_access_warning. |
| **7** | **Удаление или архивация родительской сделки/задачи/поста** | Запись в удалённую сущность или висячие unread-бейджи | Потребление crm.deal.archived/deleted, tsk.\*, social.post.erased: перевод \`msg_entity_channels.status = 'archived' |
| **8** | **GDPR/152-ФЗ стирание при активном Legal Hold 402-ФЗ (HTTP 423)** | Незаконное удаление первичного документа (штрафы ст. 120 НК РФ / 15.11 КоАП<sup>154</sup>) либо срыв 30-дневного срока 152-ФЗ<sup>143</sup> | Vaulter NodeDeletionGuard возвращает 423 Locked; оркестратор фиксирует файл в held_artifacts\[\], обезличивает uploader_id → deleted_user_sentinel, стирает остальные ПДн/слоты/RAG и выпускает подписанный partial-hold receipt completed_with_legal_holds (402-ФЗ ст. 29 / GDPR Art. 17(3)(b)<sup>145</sup>). |
| **9** | **Падение Laravel Reverb во время пика (thundering herd)** | 10 000 клиентов одновременно ломятся в /realtime/auth и за историей, роняя PG | Jittered exponential backoff (1–30 s, 0–50% jitter<sup>16</sup>); единый батчевый POST /comms/sync/bootstrap с курсорами after_message_id/revision; 2–4 ноды Reverb с ext-uv и выделенным Redis Pub/Sub<sup>99</sup>. |
| **10** | **Дубликат webhook TG/WA, протухшее медиа Meta (5 мин) и закрытое 24ч окно (131047)** | Дубли сообщений, потеря вложения клиента, бесконечные ретраи 131047 | Уникальный индекс (company_id, provider, external_message_id) (ON CONFLICT DO NOTHING<sup>109</sup>); высокоприоритетная выкачка WA-медиа до 5 мин<sup>108</sup>; pre-flight проверка customer_service_window_expires_at (обновляется только на messages, не statuses<sup>115</sup>), ошибка 131047 → failed_permanent + шаблон<sup>55</sup>. |
| **11** | **openDirect в холдинге (2 юрлица + переключение политики)** | Смешение переписки Компании А и Б при cross_company_dm_enabled = false | При true — единый UUIDv5 openDirect (holding_dm, company_id = NULL). При false — раздельный company_direct с UUIDv5(company_id, min(A,B), max(A,B)) под строгим L2 RLS; при смене true → false старые holding_dm переводятся в is_frozen = true. |
| **12** | **Разрастание chatom\_\*\_agent_reply_changes** | Расчётный рост ~60 GB/год и деградация autovacuum<sup>6</sup> | Host-pruner удаляет финализированные дельты старше 24ч батчами по 1 000 с паузой 100 ms + PG 19 REPACK (CONCURRENTLY)<sup>31</sup>; стабильный расчётный размер ~171.7 MB. |
| **13** | **Неуникальный телефон во входящем омниканале (Н2/Н3)** | Прикрепление чужой переписки или авто-слияние двух контактов | resolve_inbound при \>= 2 контактах возвращает match_confidence = 'fuzzy' + candidate_contact_ids\[\]; диалог помечается needs_disambiguation, авто-слияние запрещено (Н2). |
| **14** | **Отказ или переполнение диска ClamAV при загрузке файла** | Пропуск непроверенного вируса в корпоративный чат (fail-open) | Строгий fail-closed: ECANCELED / COMMAND READ TIMED OUT / отказ сокета → HTTP 503 malware_scan_unavailable<sup>81</sup>, файл остаётся в pending_scan и недоступен на GET /attachments/{id}. |

### 8.4 Каталог Boundary-Free MCP-инструментов (comms.\*)

Все инструменты регистрируются в CanonicalToolRegistry (knowkit/mcp-bridge 2026-03-26). **Жёсткий Boundary-Free инвариант:** поля tenantId, accountId, companyId, actorId, activeRoleId, grants полностью запрещены в JSON Schema аргументов LLM и инъецируются исключительно на стороне сервера из верифицированного контекста сессии.

| **MCP-инструмент** | **Wire / Contract имя** | **Тип** | **2-фазный HITL ConfirmationGate (AgenTools, TTL 5m, JCS at1: 24h)** | **AzGuard capability и Policy** | **152-ФЗ PII-маскировка (ai_pii_map)** | **Примечания и исключения** |
|----|----|----|----|----|----|----|
| comms.list_channels | comms.channels.list | Read | Не требуется | MessengerChannelPolicy + L2 RLS + active_role_id | Маскируются имена/темы при наличии PII | Только каналы с членством актора в текущем L2/holding scope |
| comms.read_messages | comms.messages.read | Read | Не требуется | ChannelPolicy (Messenger/Entity/Omni) под active_role_id | **Обязательна** (тело, цитаты, авторы) | Окно limit \<= 50; для Omni маркирует internal_whisper |
| comms.search_messages | comms.messages.search | Read | Не требуется | Двухфазный RLS + онлайн ACL re-filter под active_role_id | **Обязательна** до возврата ts_headline | 0 утечек по L2, отозванным сущностям и whisper |
| comms.get_entity_discussion | comms.discussions.get | Read | Не требуется | CrmEntityChannelPolicy (crm.\*/tsk.\*/vaulter.\*/soc.\*/vert.\*) под active_role_id | **Обязательна** (сообщения и авторы) | Fail-closed при 403/таймауте WireClient |
| comms.post_message | comms.messages.post | Mutate | **Обязателен** (2-фазный ConfirmationGate, TTL 5m, at1: 24h) | ChannelPolicy::canPost + L2 RLS + active_role_id | Локальная демаскировка после подтверждения | Предотвращает несанкционированный спам/раскрытие от имени пользователя |
| comms.open_direct | comms.direct.open | Mutate | **Обязателен** (ConfirmationGate) | MessengerChannelPolicy + org.cross_company_dm_enabled | Не применимо (UUID собеседника) | При cross_company_dm_enabled = false возвращает 403 для другого юрлица |
| comms.post_entity_comment | comms.discussions.post | Mutate | **Обязателен** (ConfirmationGate) | CrmEntityChannelPolicy::canPost + entity.status = active | Локальная демаскировка после подтверждения | Проходит через Race-Free Lazy Provisioning |
| comms.post_omnichannel_whisper | comms.omnichannel.whisper | Mutate | **Обязателен** (ConfirmationGate, внутренний контур) | comms.omnichannel.whisper + ACL диалога | Локальная демаскировка | Строго kind = 'omni.internal_whisper', 0 egress |
| comms.send_omnichannel_reply | comms.omnichannel.reply | Mutate | **Обязателен (High-Risk HITL ConfirmationGate)** — отправка внешнему клиенту | comms.omnichannel.reply + проверка 24ч окна WA | Локальная демаскировка + аудит внешней отправки | Блокирует автономные ответы ИИ клиенту без апрува оператора |
| comms.create_poll | comms.polls.create | Mutate | **Обязателен** (ConfirmationGate) | comms.channel.manage / canPost (MessengerSpace only) | Не применимо | Запрещён в EntityDiscussionsSpace и OmnichannelSpace |
| comms.write_agent_reply_slot | comms.agents.write_slot | Mutate (Scoped) | **ИСКЛЮЧЕНИЕ: не требуется**, строго в выделенный chatom\_\*\_agent_reply_slots при явном вызове пользователя | Dual-Narrowing + AudienceVisibleFloor + Tariffler AI credits | **Обязательна** на входе в LLM, демаскировка при записи слота | Бот пишет только в слот открытого триггера; все ai-citation v3 проходят Disclosure Gate |

## Финальные архитектурные решения (ADR-резюме для Сессии 2)

1.  **ADR-01 (3-Space префиксная топология в схеме comms):** Зафиксировать 3 статических Space в config/chatom.php (MessengerSpace → chatom_msg\_\*, EntityDiscussionsSpace с withoutMembers() → chatom_ent\_\*, OmnichannelSpace с withoutMembers() → chatom_omni\_\*), стратегия ID uuid7, route.endpoints = \['presence', 'typing', 'search'\], packman.schema.auto_load_migrations = false (S21), 0 ALTER vendor-таблиц (O1–O8), 0 объектов в public (V1), 0 кросс-схемных SQL FK (V3).

2.  **ADR-02 (L2-изоляция холдинга и openDirect):** Обеспечить fail-closed SQL-изоляцию юрлиц холдинга через host-таблицы comms.msg\_\* с ENABLE + FORCE ROW LEVEL SECURITY под non-superuser ролью comms_runtime и InitPlan SET LOCAL GUC (включая проверку непустого allowed_company_ids на всех company_id IS NULL политиках). При org.cross_company_dm_enabled = true использовать нативный UUIDv5 openDirect (holding_dm); при false — кастомный тип company_direct с UUIDv5(company_id, userA, userB) под строгим L2 RLS.

3.  **ADR-03 (Race-Free Lazy Provisioning msg_entity_channels):** Выполнять Tx0 проверку ACL (вне транзакции, I-4 и authority_transaction AzGuard), fast-path SELECT, а на cold-path — 64-битный транзакционный pg_advisory_xact_lock(hashtextextended(...)) (I-6) + double-check SELECT + Chatom::createChannel() + PG 19 INSERT ... ON CONFLICT DO SELECT RETURNING (OLD.id IS NULL) (useReadPdo: false). Результат: ровно 1 канал, 0 orphan-строк, 0 SQLSTATE 23505.

4.  **ADR-04 (Fast-Path ACL и 0-Byte Live Reverb Revocation):** Авторизацию CrmEntityChannelPolicy строить на 3-уровневом Fast-Path (Capability Token + Redis epoch-кэш acl:u_ep/acl:e_ep с O(1) инвалидацией + fail-closed WireClient fallback в Tx0). Ревокацию WS (\<= 5 s, 0 байт новых сообщений) обеспечивать **ротацией имени Reverb-канала private-chatom.{space}.{ch_id}.v{acl_version}** (сериализованной в PG 19 через FOR SHARE на отправке vs FOR NO KEY UPDATE на инкременте acl_version) + msg_realtime_publish_intents(disposition = 'clear') + **UsersTerminateController** (terminate_connections) при active_role_id switch и identity.membership.revoked. Кластер Reverb запускать строго с ext-uv, выделенным Redis Pub/Sub и L7 sticky routing.

5.  **ADR-05 (Масштабирование Unread, Presence и @mentions):** В EntityDiscussionsSpace считать бейдж по разреженной comms.msg_entity_subscriptions с покрывающим частичным индексом и visible_ids кэшем текущей роли (вместо скана 50 000 сделок). В MessengerSpace использовать sequence-delta (last_message_seq - last_read_seq + last_root_message_seq, 1x write amplification). Все ключи comms в Redis 7 (noeviction) обязаны иметь TTL; presence ограничен \<= 100 видимыми контактами. @mention пользователя без ACL к сделке не выдаёт прав и не уведомляет адресата — предупреждается только автор.

6.  **ADR-06 (Защищённый медиа-пайплайн):** Вложения и голосовые (\<= 300 s, 64 пика) писать в Zero-AGPL S3 CAS с If-None-Match: "\*" (GC \> PITR + 48 h), сканировать fail-closed через ClamAV \>= 1.5.5 (zINSTREAM) до публикации, декодировать ffprobe/ffmpeg строго в worker-образе и отдавать исключительно через X-Accel-Redirect (location ^~ /\_internal_files/ с internal;) / StreamedResponse после онлайн-проверки ChannelPolicy.

7.  **ADR-07 (Омниканальный мост и 4-уровневый Whisper-барьер):** Входящие вебхуки TG/WA/Email/Telephony/Webchat принимать Queue-First с дедупликацией (company_id, provider, external_message_id), строгим соблюдением Н2/Н3 (match_confidence: exact\|fuzzy\|none), частичным уникальным индексом активных сессий uq_msg_omni_active_thread и немедленной выкачкой 5-минутных медиа Meta. Барьер internal_whisper закрепить на 4 уровнях: раздельные endpoints, content.kind, PG CHECK на msg_omnichannel_delivery_log (SQLSTATE 23514) и hard-assert в OmnichannelOutboundRelay. Egress Proxyma и chatom-webhooks защитить Redis Lua GCRA, pre-flight проверкой 24ч окна WhatsApp (131047), Standard Webhooks HMAC-SHA256 и SSRF/IP-pinning (CURLOPT_RESOLVE, блокировка CGNAT 100.64/10, ::ffff:0:0/96, 64:ff9b::/96).

8.  **ADR-08 (AI Disclosure Guard, Host-Pruner и Boundary-Free MCP):** В KnowKitDurableAgentHandler применять Pre-Retrieval Dual-Narrowing (AudienceVisibleFloor) + перепроверку agentools.ai-citation v3 + локальное 152-ФЗ PII-маскирование (ai_pii_map). Host-pruner очищает финализированные chatom\_\*\_agent_reply_changes старше 24 h батчами по 1 000 (100 ms pause). Все MCP-инструменты comms.\* не содержат tenant/actor/role параметров в JSON Schema; мутации проходят 2-фазный ConfirmationGate (исключение — запись бота в собственный chatom\_\*\_agent_reply_slots).

9.  **ADR-09 (Fail-Closed GDPR / 152-ФЗ Erasure с 402-ФЗ Legal Hold):** Оркестратор comms.msg_erasure_jobs выполняет fail-closed preflight по всем Spaces (chatom\_\*\_space_state) и смежным клеткам до первой мутации, поддерживает режимы anonymize_business_context и full_purge поверх MessagePurgeMemberV2, фиксирует HTTP 423 Locked от Vaulter (NodeDeletionGuard, 402-ФЗ ст. 29) в held_artifacts\[\], инициирует purge в KnowKit RAG и записывает подписанный JCS-акт в append-only comms.msg_erasure_receipts и audit.sys_audit_log.

10. **ADR-10 (Двухфазный ACL-Safe FTS и Upstream-PR стратегия):** Полнотекстовый поиск строить на RLS-сайдкарe comms.msg_search_index (russian+english tsvector + pg_trgm, websearch_to_tsquery) с онлайн ACL re-filter под текущей active_role_id до вызова ts_headline. Продуктово-нейтральные механизмы (SubjectErasureOrchestrator SPI, chatom:agents:prune-changes, RetentionPolicyResolver SPI, версионируемый ChannelNamer, MessageVisibility/ExternalTransportAdapter SPI, PHP 8.6 + Packman 0.1.2 CI) оформить чистыми upstream-PR в axiomasoft/chatom.

**Критерии приёмки Сессии 2 и остаточные риски:** приёмка закрывается прохождением всех 8 наборов тестов **T-01..T-08**, подтверждением нагрузочных SLO на целевом стеке (PHP 8.6, PG 19, Reverb + ext-uv: p95 доставки \< 250 ms, ревокация WS \<= 5 s с 0 байт утечки, unread-бейдж \< 50 ms) и нулём нарушений гейтов Deptrac/V1/V3/S21/I-4/I-6/O1–O8/Н2/Н3. Остаточные риски и митигации: (1) массовый отзыв прав (например, удаление отдела на 500 человек из папки Vaulter) вызывает всплеск /api/v1/realtime/auth после channel.rotated — митигация: клиентский jitter 0–2 000 ms для фоновых каналов и O(1) Redis epoch-кэш; (2) оффлайн-клиент сохраняет ранее скачанные сообщения в локальном кэше до выхода в сеть — митигация: обязательный POST /comms/sync/bootstrap при пробуждении приложения с немедленным wipe каналов в статусе revoked; (3) дрейф схемы chatom\_\* при обновлениях — митигация: пиннинг "1.0.0" в options.versions, 0 ALTER vendor-таблиц и CI-проверка chatom:schema:sync --dry-run.

#### Источники

1.  Pusher Channels Protocol, [<u>https://pusher.com/docs/channels/library_auth_reference/pusher-websockets-protocol/</u>](https://pusher.com/docs/channels/library_auth_reference/pusher-websockets-protocol/)

2.  pusher-socket-protocol/protocol.adoc at master - GitHub, [<u>https://github.com/pusher/pusher-socket-protocol/blob/master/protocol.adoc</u>](https://github.com/pusher/pusher-socket-protocol/blob/master/protocol.adoc)

3.  [<u>https://note.hutao.me/web/websocket/Reverb-protocol.html</u>](https://note.hutao.me/web/websocket/Reverb-protocol.html)

4.  触发一个广播事件到reverb服务之后是如何转发给前端订阅的呢（上）？, [<u>https://www.cnblogs.com/YangJieCheng/p/18768267</u>](https://www.cnblogs.com/YangJieCheng/p/18768267)

5.  HTTP API Reference - Pusher Channels Docs, [<u>https://pusher.com/docs/channels/library_auth_reference/rest-api/</u>](https://pusher.com/docs/channels/library_auth_reference/rest-api/)

6.  [<u>unknown_url</u>](http://docs.google.com/unknown_url)

7.  Observers in CRM: Give access to items and create chats for, [<u>https://helpdesk.bitrix24.com/open/18395254/</u>](https://helpdesk.bitrix24.com/open/18395254/)

8.  Configure access permissions in tasks - Bitrix24 Helpdesk, [<u>https://helpdesk.bitrix24.com/open/25908803/</u>](https://helpdesk.bitrix24.com/open/25908803/)

9.  Как настроить права доступа в задачах Битрикс24, [<u>https://helpdesk.bitrix24.ru/open/27846332/</u>](https://helpdesk.bitrix24.ru/open/27846332/)

10. Таймлайн и дела в CRM: обзор методов - REST API Битрикс24, [<u>https://apidocs.bitrix24.ru/api-reference/crm/timeline/index</u>](https://apidocs.bitrix24.ru/api-reference/crm/timeline/index)

11. Карточка сделки и таймлайн — урок Битрикс24, [<u>https://doirastan.kz/uroki/bitrix24/kartochka-sdelki/</u>](https://doirastan.kz/uroki/bitrix24/kartochka-sdelki/)

12. контекст сделки в таймлайне CRM - TenChat, [<u>https://tenchat.ru/media/6256468-posledniy-kommentariy-zadachi--kontekst-sdelki-v-taymlayne-crm</u>](https://tenchat.ru/media/6256468-posledniy-kommentariy-zadachi--kontekst-sdelki-v-taymlayne-crm)

13. Уведомления в задаче - 1С-Битрикс Разработчикам, [<u>https://dev.1c-bitrix.ru/community/forums/forum23/topic109807/</u>](https://dev.1c-bitrix.ru/community/forums/forum23/topic109807/)

14. Unified Grid: How We Re-Architected Slack for Our Largest Customers, [<u>https://slack.engineering/unified-grid-how-we-re-architected-slack-for-our-largest-customers/</u>](https://slack.engineering/unified-grid-how-we-re-architected-slack-for-our-largest-customers/)

15. A reverse-engineered system design of Slack's web ... - GitHub Gist, [<u>https://gist.github.com/sshh12/4cca8d6698be3c80e9232b68586b7924</u>](https://gist.github.com/sshh12/4cca8d6698be3c80e9232b68586b7924)

16. System Design: Slack — Enterprise Real-Time Messaging, [<u>https://snowan.gitbook.io/study-notes/ai-blogs/design-slack-messaging-system</u>](https://snowan.gitbook.io/study-notes/ai-blogs/design-slack-messaging-system)

17. Manage settings and permissions for Slack Connect direct messages, [<u>https://slack.com/help/articles/360060326994-Manage-settings-and-permissions-for-Slack-Connect-direct-messages</u>](https://slack.com/help/articles/360060326994-Manage-settings-and-permissions-for-Slack-Connect-direct-messages)

18. What is direct messaging? - Slack, [<u>https://slack.com/blog/collaboration/direct-messaging-guide</u>](https://slack.com/blog/collaboration/direct-messaging-guide)

19. Manage multi-workspace channels - Slack, [<u>https://slack.com/help/articles/115004485887-Manage-multi-workspace-channels</u>](https://slack.com/help/articles/115004485887-Manage-multi-workspace-channels)

20. Manage Slack Connect channel invitation settings and permissions, [<u>https://slack.com/help/articles/1500012572621-Manage-Slack-Connect-channel-invitation-settings-and-permissions</u>](https://slack.com/help/articles/1500012572621-Manage-Slack-Connect-channel-invitation-settings-and-permissions)

21. Design a chat application: the system design interview walkthrough, [<u>https://dev.to/gowthampotureddi/design-a-chat-application-the-system-design-interview-walkthrough-36bo</u>](https://dev.to/gowthampotureddi/design-a-chat-application-the-system-design-interview-walkthrough-36bo)

22. Design Slack for mobile engineers - Sean Kim, [<u>https://seankim.dev/blog/design-slack-for-mobile-engineers/</u>](https://seankim.dev/blog/design-slack-for-mobile-engineers/)

23. How Slack Supports Billions of Daily Messages - Medium, [<u>https://medium.com/@leongjinkai/how-slack-supports-billions-of-daily-messages-explained-diagrams-e67d6f92b43b</u>](https://medium.com/@leongjinkai/how-slack-supports-billions-of-daily-messages-explained-diagrams-e67d6f92b43b)

24. Slack API Unread Messages: What Works, Tested, [<u>https://slack.green/en/blog/slack-api-unread-messages</u>](https://slack.green/en/blog/slack-api-unread-messages)

25. model package - github.com/mattermost/mattermost-server/v5/model, [<u>https://pkg.go.dev/github.com/mattermost/mattermost-server/v5/model</u>](https://pkg.go.dev/github.com/mattermost/mattermost-server/v5/model)

26. \[SOLVED\] API method to get unseen posts count - Mattermost Forum, [<u>https://forum.mattermost.com/t/solved-api-method-to-get-unseen-posts-count/2577</u>](https://forum.mattermost.com/t/solved-api-method-to-get-unseen-posts-count/2577)

27. \[Bug\]: Channel stuck on "Loading" when the window gets focus, [<u>https://github.com/mattermost/mattermost/issues/39508</u>](https://github.com/mattermost/mattermost/issues/39508)

28. model package - github.com/mattermost/mattermost-server/v6/model, [<u>https://pkg.go.dev/github.com/mattermost/mattermost-server/v6/model</u>](https://pkg.go.dev/github.com/mattermost/mattermost-server/v6/model)

29. Unsupported Legacy Releases - Mattermost Documentation, [<u>https://docs.mattermost.com/product-overview/unsupported-legacy-releases</u>](https://docs.mattermost.com/product-overview/unsupported-legacy-releases)

30. Data retention policy \| Mattermost Documentation, [<u>https://docs.mattermost.com/administration-guide/comply/data-retention-policy</u>](https://docs.mattermost.com/administration-guide/comply/data-retention-policy)

31. Compliance configuration settings - Mattermost Documentation, [<u>https://docs.mattermost.com/administration-guide/configure/compliance-configuration-settings</u>](https://docs.mattermost.com/administration-guide/configure/compliance-configuration-settings)

32. Data Retention Policy (E20) — Mattermost 5.22 documentazione, [<u>https://mattermost-docssandrospadaro.readthedocs.io/it/latest/administration/data-retention.html</u>](https://mattermost-docssandrospadaro.readthedocs.io/it/latest/administration/data-retention.html)

33. Certifications and Compliance Overview - Mattermost Documentation, [<u>https://mattermost-docssandrospadaro.readthedocs.io/en/latest/overview/compliance.html</u>](https://mattermost-docssandrospadaro.readthedocs.io/en/latest/overview/compliance.html)

34. Administrator onboarding tasks - Mattermost documentation - AWS, [<u>http://mattermost-docs-preview-pulls.s3-website-us-east-1.amazonaws.com/9077/administration-guide/upgrade/admin-onboarding-tasks.html</u>](http://mattermost-docs-preview-pulls.s3-website-us-east-1.amazonaws.com/9077/administration-guide/upgrade/admin-onboarding-tasks.html)

35. Properly delete an user from the server \#13924 - mattermost - GitHub, [<u>https://github.com/mattermost/mattermost/issues/13924</u>](https://github.com/mattermost/mattermost/issues/13924)

36. GDPR Compliance for Data Retention vs Deleting Disabled Users, [<u>https://medium.com/@mustaque.plr/dynamics-365-crm-gdpr-compliance-for-data-retention-6f8e3d298d37</u>](https://medium.com/@mustaque.plr/dynamics-365-crm-gdpr-compliance-for-data-retention-6f8e3d298d37)

37. Subscription - Rocket.Chat Developer, [<u>https://developer.rocket.chat/apidocs/subscription-schema</u>](https://developer.rocket.chat/apidocs/subscription-schema)

38. API To Retrieve Unread Count For More Then One Room At A Time, [<u>https://forums.rocket.chat/t/api-to-retrieve-unread-count-for-more-then-one-room-at-a-time/2427</u>](https://forums.rocket.chat/t/api-to-retrieve-unread-count-for-more-then-one-room-at-a-time/2427)

39. Retention Policy Settings - Rocket-Chat Documentation, [<u>https://docs.rocket.chat/docs/configure-retention-policies</u>](https://docs.rocket.chat/docs/configure-retention-policies)

40. retention-policies.md - RocketChat - GitLab, [<u>https://gitlab.ow2.org/RocketChat/docs/-/blob/f948a65002a1c9a29a19a7e105d74ea6bc6fa0ed/use-rocket.chat/workspace-administration/settings/retention-policies.md</u>](https://gitlab.ow2.org/RocketChat/docs/-/blob/f948a65002a1c9a29a19a7e105d74ea6bc6fa0ed/use-rocket.chat/workspace-administration/settings/retention-policies.md)

41. retention-policies.md - RocketChat - GitLab, [<u>https://gitlab.ow2.org/RocketChat/docs/-/blob/c73c09f4cd9176065639062a1d68465450ee3ef0/guides/administrator-guides/retention-policies.md</u>](https://gitlab.ow2.org/RocketChat/docs/-/blob/c73c09f4cd9176065639062a1d68465450ee3ef0/guides/administrator-guides/retention-policies.md)

42. Notify all users of a team or channel, show number of unread, [<u>https://github.com/RocketChat/Rocket.Chat/issues/40461</u>](https://github.com/RocketChat/Rocket.Chat/issues/40461)

43. Private message unread count 0 for normal user \#23977 - GitHub, [<u>https://github.com/RocketChat/Rocket.Chat/issues/23977</u>](https://github.com/RocketChat/Rocket.Chat/issues/23977)

44. Google Summer of Code 2026 with Zulip - Work Product - GitHub Gist, [<u>https://gist.github.com/Aadyot1/0e928a43b2db4d3c873c2abc37d1e944</u>](https://gist.github.com/Aadyot1/0e928a43b2db4d3c873c2abc37d1e944)

45. Sending messages — Zulip 8.1 documentation, [<u>https://zulip.readthedocs.io/en/8.1/subsystems/sending-messages.html</u>](https://zulip.readthedocs.io/en/8.1/subsystems/sending-messages.html)

46. PGroonga & Zulip \| PDF - Slideshare, [<u>https://pt.slideshare.net/slideshow/zpnight/79403780?nway-=</u>](https://pt.slideshare.net/slideshow/zpnight/79403780?nway-)

47. Zulip 4.0: Threaded open source team chat \| Hacker News, [<u>https://news.ycombinator.com/item?id=27149123</u>](https://news.ycombinator.com/item?id=27149123)

48. [<u>https://zulip.readthedocs.io/en/stable/subsystems/database-concurrency.html</u>](https://zulip.readthedocs.io/en/stable/subsystems/database-concurrency.html)

49. WebHooks format for chats - Kommo, [<u>https://www.kommo.com/developers/content/chats/webhooks-format/</u>](https://www.kommo.com/developers/content/chats/webhooks-format/)

50. Get chat history - Kommo for developers, [<u>https://developers.kommo.com/reference/chat-history</u>](https://developers.kommo.com/reference/chat-history)

51. Chats development - Kommo, [<u>https://www.kommo.com/developers/content/chats/development/</u>](https://www.kommo.com/developers/content/chats/development/)

52. Register a chat channel - Kommo for developers, [<u>https://developers.kommo.com/reference/register-channel</u>](https://developers.kommo.com/reference/register-channel)

53. Chats API webhooks - Kommo for developers, [<u>https://developers.kommo.com/reference/receiving-chat-webhooks</u>](https://developers.kommo.com/reference/receiving-chat-webhooks)

54. Kommo API & Integrations: Connect Kommo to Your Tools, [<u>https://logautomate.com/blog/kommo-api-integrations</u>](https://logautomate.com/blog/kommo-api-integrations)

55. Fix WhatsApp error 131047: the 24-hour window has closed - Flowella, [<u>https://knowledge.flowella.io/whatsapp/errors/error-131047</u>](https://knowledge.flowella.io/whatsapp/errors/error-131047)

56. standard-webhooks/spec/standard-webhooks.md at main - GitHub, [<u>https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md</u>](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md)

57. 5 Key Intercom Chat Features for Customer Service - Octopods, [<u>https://blog.octopods.io/top-intercom-features/</u>](https://blog.octopods.io/top-intercom-features/)

58. Intercom Integration Guide \| Common Room (Docs), [<u>https://www.commonroom.io/docs/signals/community-and-social-integrations/intercom/</u>](https://www.commonroom.io/docs/signals/community-and-social-integrations/intercom/)

59. Replying to a Conversation \| Intercom and Fin Developer Platform, [<u>https://developers.intercom.com/docs/references/1.0/rest-api/conversations/replying-to-a-conversation</u>](https://developers.intercom.com/docs/references/1.0/rest-api/conversations/replying-to-a-conversation)

60. Reply to a conversation \| Intercom and Fin Developer Platform, [<u>https://developers.intercom.com/docs/references/2.2/rest-api/conversations/reply-to-a-conversation</u>](https://developers.intercom.com/docs/references/2.2/rest-api/conversations/reply-to-a-conversation)

61. reply-to-conversation.mjs - GitHub, [<u>https://github.com/PipedreamHQ/pipedream/blob/master/components/intercom/actions/reply-to-conversation/reply-to-conversation.mjs</u>](https://github.com/PipedreamHQ/pipedream/blob/master/components/intercom/actions/reply-to-conversation/reply-to-conversation.mjs)

62. Intercom API Guide: Endpoints and Rate Limits (2026) - Activepieces, [<u>https://www.activepieces.com/blog/intercom-api-guide-endpoints-and-rate-limits-2026</u>](https://www.activepieces.com/blog/intercom-api-guide-endpoints-and-rate-limits-2026)

63. Advanced features explained \| User Guide - Chatwoot, [<u>https://www.chatwoot.com/hc/user-guide/en/categories/advanced-features-explained</u>](https://www.chatwoot.com/hc/user-guide/en/categories/advanced-features-explained)

64. Chatwoot \| WAHA - Devlikeapro, [<u>https://waha.devlike.pro/docs/apps/chatwoot/</u>](https://waha.devlike.pro/docs/apps/chatwoot/)

65. Parse whatsapp template button payload \#12030 - chatwoot - GitHub, [<u>https://github.com/chatwoot/chatwoot/issues/12030</u>](https://github.com/chatwoot/chatwoot/issues/12030)

66. Allow incoming private messages at the POST /api/v1/accounts, [<u>https://github.com/chatwoot/chatwoot/issues/13069</u>](https://github.com/chatwoot/chatwoot/issues/13069)

67. PostgreSQL 19.0 Release Notes, [<u>https://www.postgresql.org/docs/release/19.0/</u>](https://www.postgresql.org/docs/release/19.0/)

68. 6 Powerful Enhancements in PostgreSQL 19 - Mafiree, [<u>https://www.mafiree.com/blog/postgresql-19-new-features</u>](https://www.mafiree.com/blog/postgresql-19-new-features)

69. RLS Performance and Best Practices \| Supabase Knowledge Base, [<u>https://supabase.com/kb/troubleshooting/rls-performance-and-best-practices-Z5Jjwv</u>](https://supabase.com/kb/troubleshooting/rls-performance-and-best-practices-Z5Jjwv)

70. PostgreSQL RLS Performance: Fixing Slow Policies - Chat2DB - AI, [<u>https://chat2db.ai/resources/blog/postgres-rls-performance-tuning</u>](https://chat2db.ai/resources/blog/postgres-rls-performance-tuning)

71. new row violates row-level security policy: causes, fixes - Now-Next, [<u>https://now-next.nl/en/insights/postgresql-new-row-violates-row-level-security-policy/</u>](https://now-next.nl/en/insights/postgresql-new-row-violates-row-level-security-policy/)

72. Handling HTTP API Errors with Problem Details - Medium, [<u>https://medium.com/@thomsmed/handling-http-api-errors-with-problem-details-398a9967aee4</u>](https://medium.com/@thomsmed/handling-http-api-errors-with-problem-details-398a9967aee4)

73. Add a channel to multiple workspaces in your Enterprise organization, [<u>https://slack.com/help/articles/115001399587-Add-a-channel-to-multiple-workspaces-in-your-Enterprise-organization</u>](https://slack.com/help/articles/115001399587-Add-a-channel-to-multiple-workspaces-in-your-Enterprise-organization)

74. JexPY/filemanager-fastapi: Handle files? Ok. - GitHub, [<u>https://github.com/JexPY/filemanager-fastapi</u>](https://github.com/JexPY/filemanager-fastapi)

75. How to prevent object overwrites with conditional writes, [<u>https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html</u>](https://docs.aws.amazon.com/AmazonS3/latest/userguide/conditional-writes.html)

76. ClamD Protocol - ClamAV Documentation, [<u>https://docs.clamav.net/manual/Usage/ClamdProtocol.html</u>](https://docs.clamav.net/manual/Usage/ClamdProtocol.html)

77. Clamd's INSTREAM timeout responses do not honor NUL ... - GitHub, [<u>https://github.com/Cisco-Talos/clamav/issues/1946</u>](https://github.com/Cisco-Talos/clamav/issues/1946)

78. Preserve early ClamAV verdicts when INSTREAM upload closes \#292, [<u>https://github.com/pantry-pm/pantry/issues/292</u>](https://github.com/pantry-pm/pantry/issues/292)

79. How to extract duration time from ffmpeg output? - Stack Overflow, [<u>https://stackoverflow.com/questions/6239350/how-to-extract-duration-time-from-ffmpeg-output</u>](https://stackoverflow.com/questions/6239350/how-to-extract-duration-time-from-ffmpeg-output)

80. Getting format (no. of channels, samplerate) of input through pipe, [<u>https://www.reddit.com/r/ffmpeg/comments/ldkum9/getting_format_no_of_channels_samplerate_of_input/</u>](https://www.reddit.com/r/ffmpeg/comments/ldkum9/getting_format_no_of_channels_samplerate_of_input/)

81. Get waveform data from audio file using FFMPEG - Stack Overflow, [<u>https://stackoverflow.com/questions/41647492/get-waveform-data-from-audio-file-using-ffmpeg</u>](https://stackoverflow.com/questions/41647492/get-waveform-data-from-audio-file-using-ffmpeg)

82. using ffmpeg/ffprobe to create a waveform json using php, [<u>https://stackoverflow.com/questions/28860841/using-ffmpeg-ffprobe-to-create-a-waveform-json-using-php</u>](https://stackoverflow.com/questions/28860841/using-ffmpeg-ffprobe-to-create-a-waveform-json-using-php)

83. How to stream an audio file without a direct link - Stack Overflow, [<u>https://stackoverflow.com/questions/27319054/how-to-stream-an-audio-file-without-a-direct-link</u>](https://stackoverflow.com/questions/27319054/how-to-stream-an-audio-file-without-a-direct-link)

84. Issue playing videos on iOS and macOS Safari - Bug - Discourse Meta, [<u>https://meta.discourse.org/t/issue-playing-videos-on-ios-and-macos-safari/387497?tl=en</u>](https://meta.discourse.org/t/issue-playing-videos-on-ios-and-macos-safari/387497?tl=en)

85. Deconstructing the Modern SaaS Stack: A 2025 Architectural, [<u>https://medium.com/@liujingyang7/deconstructing-the-modern-saas-stack-a-2025-architectural-review-performance-analysis-43729c76fce4</u>](https://medium.com/@liujingyang7/deconstructing-the-modern-saas-stack-a-2025-architectural-review-performance-analysis-43729c76fce4)

86. 497 (X-Accel-Redirect problem with proxy_pass and proxy_set_heder), [<u>https://trac.nginx.org/nginx/ticket/497</u>](https://trac.nginx.org/nginx/ticket/497)

87. Руководство по эксплуатации - Angie Software, [<u>https://angie.software/\_downloads/53cc75bf1ce203b35b6e857e0895a072/Angie_ADC_0.5.0_operating_guide.pdf</u>](https://angie.software/_downloads/53cc75bf1ce203b35b6e857e0895a072/Angie_ADC_0.5.0_operating_guide.pdf)

88. Postgres Backend - Popoto Documentation, [<u>https://popoto.io/features/postgres-backend/</u>](https://popoto.io/features/postgres-backend/)

89. Documentation: 19: INSERT - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-insert.html</u>](https://www.postgresql.org/docs/current/sql-insert.html)

90. PostgreSQL 19 ON CONFLICT DO SELECT: get-or-create tested, [<u>https://www.nihardaily.com/posts/postgresql-19-on-conflict-do-select-get-or-create-tested</u>](https://www.nihardaily.com/posts/postgresql-19-on-conflict-do-select-get-or-create-tested)

91. PostgreSQL's row-level security error hides six different causes, [<u>https://imasters.com/banco-de-dados/postgresql-row-level-security-error-hides-six-different-causes</u>](https://imasters.com/banco-de-dados/postgresql-row-level-security-error-hides-six-different-causes)

92. reverb/src/Protocols/Pusher/Server.php at main - GitHub, [<u>https://github.com/laravel/reverb/blob/main/src/Protocols/Pusher/Server.php</u>](https://github.com/laravel/reverb/blob/main/src/Protocols/Pusher/Server.php)

93. Protocol support — socketelx v0.5.1, [<u>https://socketelx.hexdocs.pm/protocol-support.html</u>](https://socketelx.hexdocs.pm/protocol-support.html)

94. Scaling Laravel Reverb WebSockets in Production - Mohamed Said, [<u>https://msaied.com/articles/laravel-reverb-in-production-scaling-websockets-beyond-a-single-server</u>](https://msaied.com/articles/laravel-reverb-in-production-scaling-websockets-beyond-a-single-server)

95. Pusher Channels Docs \| What are channels?, [<u>https://pusher.com/docs/channels/using_channels/channels/</u>](https://pusher.com/docs/channels/using_channels/channels/)

96. PostgreSQL Gains a Built-in UUIDv7 Generation Function for, [<u>https://medium.com/@sergeyprokhorenko777/postgresql-gains-a-built-in-uuidv7-generation-function-for-primary-keys-c062c867face</u>](https://medium.com/@sergeyprokhorenko777/postgresql-gains-a-built-in-uuidv7-generation-function-for-primary-keys-c062c867face)

97. Exploring PostgreSQL 18's new UUIDv7 support - Aiven, [<u>https://aiven.io/blog/exploring-postgresql-18-new-uuidv7-support</u>](https://aiven.io/blog/exploring-postgresql-18-new-uuidv7-support)

98. Laravel Reverb \| Laravel 12.x - The clean stack for Artisans and agents, [<u>https://laravel.com/framework/docs/12.x/reverb</u>](https://laravel.com/framework/docs/12.x/reverb)

99. Laravel Reverb: Production WebSockets & Scaling - Mohamed Said, [<u>https://msaied.com/articles/laravel-reverb-in-production-scaling-websockets-auth-channels-and-presence-at-load</u>](https://msaied.com/articles/laravel-reverb-in-production-scaling-websockets-auth-channels-and-presence-at-load)

100. Why Business Messaging Apps Slow Down as Teams Grow, [<u>https://www.troopmessenger.com/blogs/why-business-messaging-apps-slow-down-as-teams-grow</u>](https://www.troopmessenger.com/blogs/why-business-messaging-apps-slow-down-as-teams-grow)

101. Which Rate Limit Algorithm for My Product? - DEV Community, [<u>https://dev.to/ttatsato/which-rate-limit-algorithm-for-my-product-n51</u>](https://dev.to/ttatsato/which-rate-limit-algorithm-for-my-product-n51)

102. README.md - neerajsinghi/ratelimit - GitHub, [<u>https://github.com/neerajsinghi/ratelimit/blob/main/README.md</u>](https://github.com/neerajsinghi/ratelimit/blob/main/README.md)

103. WhatsApp Webhooks: Setup, Security & Scaling (2026 Guide), [<u>https://chatarmin.com/en/blog/whatsapp-webhooks</u>](https://chatarmin.com/en/blog/whatsapp-webhooks)

104. CRM Call Logging Webhook Guide For HubSpot & Salesforce, [<u>https://www.coffee.ai/articles/crm-tracking-script-call-logging/</u>](https://www.coffee.ai/articles/crm-tracking-script-call-logging/)

105. Telegram Bot API: what a bot can really do - TechnoBro, [<u>https://technobro.pro/knowledge/telegram-bot-api-chto-realno-umeet-bot/</u>](https://technobro.pro/knowledge/telegram-bot-api-chto-realno-umeet-bot/)

106. Telegram Bot API: Rate Limits, File Sizes, Errors - Activepieces, [<u>https://www.activepieces.com/blog/telegram-bot-api-rate-limits-file-sizes-errors</u>](https://www.activepieces.com/blog/telegram-bot-api-rate-limits-file-sizes-errors)

107. Telegram Bot API, [<u>https://core.telegram.org/bots/api</u>](https://core.telegram.org/bots/api)

108. Build Telegram automations from Claude, ChatGPT or Cursor, [<u>https://taskjuice.ai/mcp/telegram</u>](https://taskjuice.ai/mcp/telegram)

109. multek/laravel-whatsapp-cloud - Packagist.org, [<u>https://packagist.org/packages/multek/laravel-whatsapp-cloud</u>](https://packagist.org/packages/multek/laravel-whatsapp-cloud)

110. WhatsApp Error 131047: Causes and Fixes - Lead Notifi, [<u>https://leadnotifi.com/articles/whatsapp-error-131047</u>](https://leadnotifi.com/articles/whatsapp-error-131047)

111. Verify webhook signatures - sajn, [<u>https://www.sajn.se/docs/webhooks/verify-signatures</u>](https://www.sajn.se/docs/webhooks/verify-signatures)

112. cf-mailroom Explained: Cloudflare AI Shared Inbox - AI IDE List, [<u>https://aiidelist.com/blog/what-is-cf-mailroom</u>](https://aiidelist.com/blog/what-is-cf-mailroom)

113. Learn about Email channel in Freshdesk, [<u>https://support.freshdesk.com/support/solutions/articles/50000009268-overview-of-email-channel</u>](https://support.freshdesk.com/support/solutions/articles/50000009268-overview-of-email-channel)

114. Free help desk template to build with Claude, Cursor or Lovable, [<u>https://personalsoftwarefactory.com/blueprints/help-desk</u>](https://personalsoftwarefactory.com/blueprints/help-desk)

115. Telephony Webhooks: 8 Practical Examples for Automating Your Calls, [<u>https://kavkom.com/en/articles/telephony/telephony-webhooks-8-practical-examples-for-automating-your-calls-crm-support-reminders/</u>](https://kavkom.com/en/articles/telephony/telephony-webhooks-8-practical-examples-for-automating-your-calls-crm-support-reminders/)

116. Call Recording Integration with CRM: Methods, Storage and Fixes, [<u>https://acemagick.com/blog/call-recording-integration-crm/</u>](https://acemagick.com/blog/call-recording-integration-crm/)

117. What are people using to record a call and get it transcribed ... - Reddit, [<u>https://www.reddit.com/r/CRM/comments/1v1btpg/what_are_people_using_to_record_a_call_and_get_it/</u>](https://www.reddit.com/r/CRM/comments/1v1btpg/what_are_people_using_to_record_a_call_and_get_it/)

118. WhatsApp Cloud API errors and what each one means - Ziync, [<u>https://www.ziync.com/blogs/whatsapp-business-api-errors-and-what-they-mean</u>](https://www.ziync.com/blogs/whatsapp-business-api-errors-and-what-they-mean)

119. WhatsApp Error 131047: Re-Engagement / 24h Window Fix, [<u>https://dualhook.com/docs/whatsapp-error-131047</u>](https://dualhook.com/docs/whatsapp-error-131047)

120. WhatsApp Template Rejected? The 24-Hour Window Explained, [<u>https://www.getmacha.com/blog/whatsapp-ai-agent-template-rejected-24-hour-window</u>](https://www.getmacha.com/blog/whatsapp-ai-agent-template-rejected-24-hour-window)

121. redis-gcra/vendor/perform_gcra_ratelimit.lua at master - GitHub, [<u>https://github.com/rwz/redis-gcra/blob/master/vendor/perform_gcra_ratelimit.lua</u>](https://github.com/rwz/redis-gcra/blob/master/vendor/perform_gcra_ratelimit.lua)

122. Rate limiting algorithms: token bucket, leaky bucket, sliding window, [<u>https://www.kunwar.page/chapter/076-rate-limiting-algorithms-token-bucket-leaky-bucket-sliding-window-gcra</u>](https://www.kunwar.page/chapter/076-rate-limiting-algorithms-token-bucket-leaky-bucket-sliding-window-gcra)

123. Bots FAQ - Telegram APIs, [<u>https://core.telegram.org/bots/faq</u>](https://core.telegram.org/bots/faq)

124. How to solve rate limit errors from Telegram Bot API with GramIO, [<u>https://gramio.dev/rate-limits</u>](https://gramio.dev/rate-limits)

125. Incomplete fix for CVE-2026-33399: SSRF in Wallos - GitHub, [<u>https://github.com/ellite/Wallos/security/advisories/GHSA-h4g7-xv3v-q73g</u>](https://github.com/ellite/Wallos/security/advisories/GHSA-h4g7-xv3v-q73g)

126. SSRF in \`SendWebRequestBlock\` via IPv4-mapped IPv6 / CGNAT, [<u>https://github.com/Significant-Gravitas/AutoGPT/security/advisories/GHSA-8qc5-rhmg-r6r6</u>](https://github.com/Significant-Gravitas/AutoGPT/security/advisories/GHSA-8qc5-rhmg-r6r6)

127. ip-address: misclassification of IPv4-mapped/NAT64 IPv6 ... - GitHub, [<u>https://github.com/advisories/GHSA-22jq-vg5j-6vgg</u>](https://github.com/advisories/GHSA-22jq-vg5j-6vgg)

128. Stopping SSRF Attacks: Safe Outbound Web Requests - Study Morph, [<u>https://www.studymorph.com/blog/stopping-ssrf-attacks-safely-fetch-remote-urls/</u>](https://www.studymorph.com/blog/stopping-ssrf-attacks-safely-fetch-remote-urls/)

129. Incomplete SSRF Protection in Webhook and Migration Allow-list, [<u>https://github.com/go-gitea/gitea/security/advisories/GHSA-2r5c-gw76-rh3w</u>](https://github.com/go-gitea/gitea/security/advisories/GHSA-2r5c-gw76-rh3w)

130. SSRF blocklist bypass via CGNAT range (100.64.0.0/10 ... - GitHub, [<u>https://github.com/bentoml/BentoML/issues/5644</u>](https://github.com/bentoml/BentoML/issues/5644)

131. SSRF in Laravel: The Risk Hiding in Http::get() - StackShield, [<u>https://stackshield.io/blog/laravel-ssrf-http-client-vulnerability</u>](https://stackshield.io/blog/laravel-ssrf-http-client-vulnerability)

132. What is a webhook signature? \| Svix Resources, [<u>https://www.svix.com/resources/glossary/webhook-signature/</u>](https://www.svix.com/resources/glossary/webhook-signature/)

133. Webhook Signing Best Practices 2026: HMAC & Ephemeral Keys, [<u>https://www.hooklistener.com/learn/webhook-security-fundamentals</u>](https://www.hooklistener.com/learn/webhook-security-fundamentals)

134. How can document-level authorisation in RAG prevent data leakage?, [<u>https://nhimg.org/faq/how-can-document-level-authorisation-in-rag-prevent-data-leakage/</u>](https://nhimg.org/faq/how-can-document-level-authorisation-in-rag-prevent-data-leakage/)

135. Permission-aware RAG, explained properly - iNikola, [<u>https://inikola.com/insights/permission-aware-rag-explained</u>](https://inikola.com/insights/permission-aware-rag-explained)

136. Keeping document permissions intact in RAG \| Cloudsail, [<u>https://cloudsail.com/blog/rag-document-permissions/</u>](https://cloudsail.com/blog/rag-document-permissions/)

137. Как документировать удаление данных после отзыва согласия?, [<u>https://ic-tech.ru/blog/faq/questions-152fz/kak-dokumentirovat-udalenie-personalnyh-dannyh-posle-otzyva-soglasiya/</u>](https://ic-tech.ru/blog/faq/questions-152fz/kak-dokumentirovat-udalenie-personalnyh-dannyh-posle-otzyva-soglasiya/)

138. Удаление персональных данных в 2026 году: сроки, порядок и, [<u>https://blog.nebopro.ru/blog/udalenie-personalnyx-dannyh/</u>](https://blog.nebopro.ru/blog/udalenie-personalnyx-dannyh/)

139. Статья 29. Хранение документов бухгалтерского учета, [<u>https://www.consultant.ru/document/cons_doc_LAW_122855/eb7eaf7415d317fa9daf978473137c9209c1e1d7/</u>](https://www.consultant.ru/document/cons_doc_LAW_122855/eb7eaf7415d317fa9daf978473137c9209c1e1d7/)

140. Статья 29. Хранение документов бухгалтерского учета - Гарант, [<u>https://base.garant.ru/70103036/7a69fb6632f5876efd3160114758a106/</u>](https://base.garant.ru/70103036/7a69fb6632f5876efd3160114758a106/)

141. Правомерно ли работник после увольнения требует прекратить, [<u>https://www.garant.ru/consult/account/1809988/</u>](https://www.garant.ru/consult/account/1809988/)

142. ASSESSMENT, [<u>https://transparency.mk/wp-content/uploads/2022/02/fight_money_laundering_with-personal_data_protection-3.pdf</u>](https://transparency.mk/wp-content/uploads/2022/02/fight_money_laundering_with-personal_data_protection-3.pdf)

143. Postgres Full-Text Search (2026): tsvector, GIN, Ranking, Go API, [<u>https://encore.dev/articles/postgres-full-text-search</u>](https://encore.dev/articles/postgres-full-text-search)

144. Full-Text Search in PostgreSQL With EF Core - Milan Jovanović, [<u>https://milanjovanovic.tech/blog/postgresql-full-text-search-ef-core</u>](https://milanjovanovic.tech/blog/postgresql-full-text-search-ef-core)

145. PostgreSQL 19 features I'm excited about - Bytebase, [<u>https://www.bytebase.com/blog/postgres-19-features-im-excited-about/</u>](https://www.bytebase.com/blog/postgres-19-features-im-excited-about/)

146. Сколько хранить путевые листы и накладные: сроки по каждому, [<u>https://xn--80aaccflz7bwes.xn--p1ai/blog/skolko-hranit-dokumenty-o-perevozke/</u>](https://xn--80aaccflz7bwes.xn--p1ai/blog/skolko-hranit-dokumenty-o-perevozke/)
