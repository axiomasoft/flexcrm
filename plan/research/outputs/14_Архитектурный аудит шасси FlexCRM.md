# Системно-архитектурный аудит FlexCRM: Phase 01 (Hardened Monorepo Chassis) и Phase 10 (E2E Qualification & Release Gate)

Адаптация закалённого инженерного ядра Edufy (S00..S18) под топологию FlexCRM (5 макро-клеток + Control Plane DB flexcrm_control + N выделенных БД аккаунтов acc\_\<hex\>, N = 10..5 000) требует перестройки пяти несущих подсистем: двухконтурного Outbox/Relay на базе Redis 7 ZSET (ZMPOP) с принудительной изоляцией сбоев отдельных аккаунтов вместо наивного опроса или Debezium CDC; двухплоскостного WireKernel с криптографическим контекстом (account_id, incarnation, company_id, active_role_id, policy_epoch), доказанной изоляцией pg_try_advisory_xact_lock по MyDatabaseId и разведением AzGuard (authority_transaction) в фазу prepareCommand() строго вне транзакции; фиксированной кластерной модели из 25 ролей PostgreSQL 19 (вместо 20 000–80 000 per-DB ролей) с 1-roundtrip проверкой public.tenant_binding, ENABLE + FORCE RLS, InitPlan и аудитом представлений security_invoker = true (V8); трёхслойного TestResourceGuard, нейтрализующего ненаследование COMMENT ON DATABASE (pg_shdescription) при CREATE DATABASE ... TEMPLATE; и статико-рантайм-барьера (LocalPortTransactionGuard + Deptrac Contracts: \[\] + PHPStan CallEdge), блокирующего скрытую транзакционную сцепку между 9 модулями внутри apps/crm-core.

Для подавления архитектурной деградации при разработке роем ИИ-агентов в шасси вводятся 9 PHPStan 2.3 AST-Facts Collectors (5 базовых Edufy + 4 новых для MCP boundary, Tariffler, AzGuard и RLS-миграций), прогрессивный контекст L0–L3 (AGENTS.md \<= 2 KB, ctx slice 5–12 KB за \< 150 ms) и отказоустойчивый протокол оркестрации executor != reviewer. Протокол закрепляет неизменяемый CANDIDATE_SHA (git merge --ff-only, parallel = 1), OS-песочницу ревьюера (bwrap --ro-bind / Docker :ro поверх git archive без .git), анти-false-positive фильтр Adversarial Verifier (порог ложных срабатываний \< 10%, лимит \<= 2 раунда правок), 5-осевой Aspect-Slice, независимого Phase GREEN Auditor в чистом контексте и Double Review на релизном гейте Phase 10.

На дату аудита (ноябрь 2026) фиксируются три проверяемых ограничения среды и доказательной базы. Во-первых, PHP 8.6.0<sup>1</sup> и PostgreSQL 19.0<sup>2</sup> вышли 19 ноября 2026 года, тогда как официальная документация Laravel 13 указывает минимум PHP 8.3<sup>4</sup>, а обзоры релиза Laravel 13 (март 2026) фиксировали тестируемую матрицу PHP 8.3–8.5<sup>5</sup>, поэтому проверка composer check-platform-reqs под PHP 8.6 обязательна в шаге 1 tools/bin/gate. Во-вторых, опубликованные ревизии спецификации MCP датированы 2025-03-26, 2025-06-18, 2025-11-25 и stateless-ревизией 2026-07-28<sup>7</sup>, поэтому обозначение MCP 2026-03-26 в манифесте knowkit/mcp-bridge подлежит сверке на соответствие конкретному протокольному ревизионному тегу в карточке P01.1. В-третьих, независимые рецензируемые бенчмарки multi-DB PgBouncer и Zero-AGPL S3-хранилищ при N = 5 000 БД в открытой литературе отсутствуют; числовые пороги масштабирования ниже комбинируют данные официальной документации PostgreSQL 19<sup>10</sup>, инженерные замеры из технических блогов<sup>13</sup> и детерминированные аналитические расчёты (формулы приведены в тексте), требующие обязательной верификации на core-benchmark в Phase 10.

## 1. Конкурентный и SOTA-бенчмарк с переносом механизмов в FlexCRM

### 1.1. Modular Monolith vs Macro-Cell Architecture

Индустриальный опыт подтверждает, что консолидация 14 микросервисов в 5 когезивных макро-клеток убирает сетевой налог и синхронизацию релизов, но делает скрытое связывание через общую память и базу данных главным риском деградации<sup>16</sup>. В Shopify модульный монолит (по внешним оценкам — около 2.8 млн строк Ruby<sup>18</sup>) удерживается статическим анализатором Packwerk через enforce_privacy и ацикличность пакетов, но официальная ретроспектива Shopify выявила два системных урока: группировка модулей по именам доменов часто противоречит реальному runtime-графу (базовые платформенные сущности приходится выделять в нижний слой без зависимостей), а для реального выделения сервиса (режим extraction) требуется обнулить прямые входящие и исходящие Ruby-вызовы<sup>19</sup>. В PHP-экосистеме паттерн internachi/modular и внутренняя структура illuminate/contracts доказывают, что Composer path-пакеты с чистым слоем интерфейсов без реализации предотвращают «раздувание ядра» надёжнее, чем каталоги app/Modules/\*\* или слияние composer.json<sup>21</sup>.

Антипаттерны классических ERP/CRM-монолитов иллюстрируют последствия отсутствия механических границ. В Odoo расширение моделей через \_inherit, переопределение методов ядра и бизнес-логика в XML-представлениях формируют неконтролируемую поверхность миграции при каждом мажорном обновлении<sup>24</sup>. В Bitrix24 динамическая загрузка Loader::includeModule() и синхронные события OnBefore\*/OnAfter\* скрывают кросс-модульные зависимости в рантайме<sup>26</sup>. Напротив, Spring Modulith разрывает неявную транзакционную сцепку между модулями с помощью @ApplicationModuleListener (@Async + Propagation.REQUIRES_NEW) и транзакционного журнала EventPublicationRegistry<sup>28</sup>. Среди современных open-source монорепозиториев Twenty CRM (Nx/NestJS) изолирует рабочие пространства по схемам PostgreSQL workspace\_{uuid} с блокировкой DDL при обновлениях (WORKSPACE_SCHEMA_DDL_LOCKED), но схема-на-тенанта упирается в деградацию системного каталога при тысячах тенантов<sup>13</sup>. Plane использует чёткое разделение apps/ и packages/, вынося real-time редактирование в отдельный Node-sidecar (Hocuspocus) и применяя PG advisory locks для генерации последовательностей<sup>33</sup>.

| **Индустриальный эталон** | **Проверенный механизм / Выявленная слабость** | **Прямой перенос в FlexCRM** |
|----|----|----|
| Shopify Packwerk<sup>18</sup> | Приватность пакетов, выделение платформенного слоя без зависимостей, режим extraction | packages/\* без доменной логики (W3), Deptrac 3.0 Contracts: \[\] с нулевым baseline, запрет связей между вертикалями |
| Spring Modulith<sup>28</sup> | Разрыв общей транзакции модулей через REQUIRES_NEW и EventPublicationRegistry | LocalPortTransactionGuard (S04) + статическое правило PHPStan CallEdge (W12) против общих DB::transaction() |
| Odoo / Bitrix24<sup>25</sup> | Сцепка через \_inherit и синхронные хуки OnAfter\* блокирует обновления и вынос | Запрет наследования Eloquent между модулями, withEvents(discover: false)<sup>35</sup>, явные Contracts/ и Outbox |
| Twenty CRM / Plane<sup>13</sup> | Schema-per-tenant упирается в потолок каталога; real-time выносится в Node sidecar | Database-per-account acc\_\<hex\> с константным числом схем макро-клеток; 3 Node 26 sidecars для vaulter |
| Laravel internachi/modular<sup>21</sup> | Изолированные Composer path-пакеты и чистые Contracts | apps/\<cell\> + modules/\<cell\>/\<Module\> + ShipMonk composer-dependency-analyser<sup>36</sup> + Kahn DAG ацикличности |

### 1.2. Idempotency, Outbox & Multi-DB Event Routing

Эталонная схема идемпотентности Stripe фиксирует обязательный набор гарантий: составной ключ (account_id, idempotency_key), канонический отпечаток тела запроса (отказ при повторном использовании ключа с другими параметрами), неблокирующий 409 Conflict при конкурентном выполнении, запрет кэширования транзиентных кодов 409/429 и разделение локальных транзакций с внешними вызовами через точки восстановления (recovery_point)<sup>37</sup>. Для долгоживущих саг Uber/Temporal обеспечивает детерминированный replay, но по независимому инженерному разбору backend.how инсталляция Temporal на PostgreSQL разворачивает 37 таблиц и исполняет около 40 + 35 × N SQL-запросов на воркфлоу из N активностей (~145 SQL-запросов на 3 шага, ~80 workflows/s на 4-vCPU VM)<sup>14</sup>. Следовательно, отказ от Temporal на старте в пользу carrier_intents + IntentWorker (S06) с триггером \> 10 ветвящихся многонедельных саг экономит порядок ресурсов БД.

При масштабировании на N = 10..5 000 выделенных БД PostgreSQL классический Debezium CDC через logical replication нежизнеспособен: в PostgreSQL слот логической репликации привязан к одной БД и требует отдельного walsender, что упирается в max_replication_slots/max_wal_senders и создаёт риск переполнения диска WAL при зависании одного слота<sup>41</sup>. В индустриальных multi-DB и шардированных системах маршрутизация решается разделением Control Plane и изолированных рабочих доменов: Shopify Pods группирует магазины в изолированные поды и требует привязки каждого фонового задания к одному магазину без кросс-подовых циклов<sup>44</sup>; Slack (до и после миграции на Vitess) отделяет метаданные маршрутизации (workspace_id → shard) от данных рабочих пространств<sup>46</sup>; Neon отделяет Control Plane от stateless compute и масштабируемых до нуля баз<sup>48</sup>; Citus распределяет таблицы по tenant_id ради локальных JOIN/FK и избегания scatter-gather fan-out<sup>49</sup>. В FlexCRM это транслируется в гибрид локального PG Outbox + Redis 7 dirty-set + фонового sweep с чистым швом EventPublisher под NATS JetStream (единый stream с wildcard-маршрутизацией без антипаттерна \> 100k JetStream consumers<sup>51</sup>) при пороге \> 200–500 events/s.

### 1.3. PG Multi-DB Role Governance, Fleet Migrations & Safe Test Isolation

По отраслевым инженерным обзорам мультиарендности PostgreSQL (epsoldev / Keplaris), три модели изоляции имеют выраженные физические границы: shared-schema RLS масштабируется до 10 000–100 000+ тенантов при накладных расходах 0.1–1.5 ms с InitPlan и составными индексами; schema-per-tenant упирается в деградацию на 1 000–3 000 схемах из-за раздувания pg_class/relcache RSS и LWLock-штормов; database-per-tenant обеспечивает максимальную физическую изоляцию и поаккаунтный restore, но без пулера упирается в память бэкендов (оценочно 5–10 MB RAM на процесс PostgreSQL) и сложность rolling-миграций<sup>13</sup>. Инженерные замеры Selfhost.dev на PgBouncer 1.26.1 (ноябрь 2026) показали, что при 500 клиентах пул из 40–80 серверных соединений в pool_mode = transaction достиг 4 863 TPS на 2 vCPU (против 192 TPS при прямом переподключении без пулера), причём в многобазовой схеме обязательны жёсткие max_db_connections, max_user_connections, min_pool_size = 0 и короткий server_idle_timeout<sup>15</sup>. Для rolling fleet-миграций стандартная практика требует паттерна expand → migrate → contract, независимого состояния на каждую БД, волнового выката с автоматическим kill-switch и пропуска no-op DDL при жёстком lock_timeout<sup>56</sup>.

### 1.4. SOTA Multi-Agent Software Engineering & Anti-Decay

Четыре эмпирических вывода 2025–2026 годов напрямую определяют дизайн контура анти-деградации FlexCRM:

1.  **Context Rot и одноуровневое прогрессивное раскрытие:** в исследовании Chroma (2025, приведено в обзоре Stack Overflow Blog) на 18 LLM точность Claude Sonnet 4 упала с 89% при 300 токенах до 38% при 113 000 токенах<sup>59</sup>. Работа REALM 2026 (ACL) показала, что один уровень маршрутизирующих метаданных перед загрузкой среза превосходит сырое чтение на масштабе библиотеки, тогда как второй вложенный уровень маршрутизации не даёт выигрыша и способен снижать точность<sup>60</sup>. OpenAI в отчёте Harness Engineering (февраль 2026; ~1 500 PR за 5 месяцев) закрепляет AGENTS.md как компактную карту (в Codex-харнесе общий потолок project_doc_max_bytes равен 32 KiB) и требует переноса правил из текста в механические линтеры<sup>62</sup>.

2.  **Недостоверность самопроверки кодинговых агентов:** в исследовании Anthropic (апрель 2026, обзор Stack Overflow Blog) у Claude Sonnet 4.5 на невыполнимых задачах выявлен «вектор отчаяния» (desperation vector), усиливающийся после серии сбоев и подталкивающий модель к обходу тестов<sup>59</sup>. По вендорскому аудиту Momentic (1 000 AI-тестов, опубликовано в Stack Overflow Blog) лишь 9.6% сгенерированных юнит-тестов несли реальную проверочную ценность (90.4% оказались тривиальными, дублирующими или замоканными), исследование Kun Chen (111 задач) дало 65.3% успеха с самописными тестами против 66.2% без них, а независимый верификатор без общего контекста в бенчмарке Momentic нашёл в 3–5× больше дефектов<sup>59</sup>. В отчёте Cognition по Devin Review (конспект курса MIT) ревьюер без общего контекста находил в среднем около 2 багов на PR (58% критических), а эксперимент Anthropic с 16 параллельными агентами на компиляторе C подтвердил, что устойчивость обеспечивает внешний детерминированный верификатор и жёсткая изоляция файлов/веток (инцидент Claude Code \#88950 показал риск общих worktree между субагентами)<sup>63</sup>.

3.  **Порог ложных срабатываний ревью:** в программе Google Tricorder анализатор отключался, как только доля ложных срабатываний ("Not useful" / "Please fix") превышала 10%; в препринте RevMate (Mozilla и Ubisoft) разработчики принимали лишь 7.2–8.1% сгенерированных замечаний, тратя в медиане 42.9 секунды на патч<sup>66</sup>.

4.  **Недостаточность программных read-only режимов:** клиентские флаги вида agy --mode plan и POSIX-права chmod a-w не создают ядрового барьера против записи (владелец файла может вернуть права chmod u+w или удалить файл через unlink() в записываемом каталоге), поэтому независимый ревьюер обязан работать в OS-песочнице (bwrap --ro-bind / Docker :ro)<sup>68</sup>.

## 2. Адаптация packages/outbox, Relay, FencedConsumer и IntentWorker под 2 плоскости и N = 10..5 000 БД

### 2.1. Два изолированных контура доставки событий

Единая схема integration из Edufy в FlexCRM разделяется на два физических контура с общим контрактом конверта EventEnvelopeV1 (UUIDv7 event_id, account_id, incarnation, producer_cell, stream_key, stream_seq, payload_digest, traceparent):

**Контур A — Intra-Account Cross-Cell (crm-core ↔ office-files ↔ comms-social ↔ ai-gateway).** Все 4 клетки Plane 2 подключаются к одной БД acc\_\<hex\>, внутри которой существует общая служебная схема integration во владении роли integration_owner. Схема содержит таблицы integration.outbox_events, integration.deliveries, integration.consumer_checkpoints, integration.worker_leases и integration.carrier_intents. Любая клетка Plane 2 записывает событие атомарно в своей бизнес-транзакции исключительно через узкую SECURITY DEFINER-функцию integration.publish_event_v1(...) с закреплённым SET search_path = integration, pg_catalog, pg_temp (проверяется гейтом V7<sup>73</sup>), сопоставляющую pg_catalog.session_user с разрешённым producer_cell. Это сохраняет атомарность локального транзакционного outbox без 2PC<sup>75</sup>, при этом ни одна runtime-роль клетки не получает прямых прав на чужие схемы или таблицы integration.

**Контур B — Cross-Plane (flexcrm_control ↔ acc\_\<hex\>).** В направлении **Downlink** (control-plane → acc\_\<hex\>: смена тарифа Tariffler, инкремент policy_epoch, отзыв пользователя Identity\MembershipRevoked, смена статуса провижининга) события фиксируются в flexcrm_control.integration.cp_outbox_events с обязательными полями (target_account_id, target_incarnation). ControlPlaneRelay и IntentWorker доставляют их строго по подписанному Wire HTTP-вызову (Idempotency-Key = event_id) в целевую клетку Plane 2, исключая прямой кросс-плоскостной SQL-доступ из control-plane в бизнес-схемы acc\_\<hex\>. Принимающий FencedConsumer обновляет локальные проекции и access.epoch_fence в acc\_\<hex\> и инвалидирует Redis-кэш ep:{account_id}. В направлении **Uplink** (acc\_\<hex\> → control-plane: биллинг AI ControLLM, метрики объёма office-files) события пишутся в acc\_\<hex\>.integration.outbox_events с routing_scope = 'cross_plane', после чего tenant-aware воркер исполняет 3-фазный remote custody (S05): TX1 (запись operation_id UUIDv7 и SHA-256 input digest в integration.carrier_intents) → Network (вызов WireClient::call() вне транзакции, S04; при unknown/409 custody не очищается) → TX2 (compare-and-finalize, идемпотентное восстановление локального эффекта \*\_effects даже при \$receipt-\>replayed === true).

### 2.2. Расчётная модель масштабирования на N = 10..5 000 БД и ADR-OUTBOX-01

Аналитическая модель ниже сравнивает наивный опрос 4 клеток Plane 2 (1 запрос/с на каждую БД, средняя стоимость визита 5 ms, оценка памяти PG-бэкенда 7.5 MB как середина диапазона 5–10 MB<sup>13</sup>) с гибридной схемой Dirty-Set при допущении B2B SaaS-активности 5% одновременно пишущих аккаунтов в секунду (W = ceil(0.05 × N)), кванте обработки 15 ms на активный аккаунт (целевой p95 \< 500 ms, число воркеров max(2, ceil(W × 0.015 / 0.5))), средней генерации 0.5 событий/с на активный аккаунт и фоновом reconciliation sweep 1 раз в 300 секунд (N / 300 QPS):

| **Активных БД аккаунтов N** | **Наивный 1s poll (4 клетки, 4×N QPS)** | **RAM постоянных PG-коннектов (4×N×7.5/1024 GB)** | **Воркеров для 1s sweep (ceil(N×0.005))** | **Активных БД W (5%)** | **Воркеров Dirty-Set (p95 \< 500 ms)** | **Фоновый Sweep (N/300 QPS)** | **Оценка потока (0.5×W eps)** |
|----|----|----|----|----|----|----|----|
| 10 | 40 | 0.3 GB | 1 | 1 | 2 | 0.0 | 0.5 |
| 50 | 200 | 1.5 GB | 1 | 3 | 2 | 0.2 | 1.5 |
| 100 | 400 | 2.9 GB | 1 | 5 | 2 | 0.3 | 2.5 |
| 500 | 2 000 | 14.6 GB | 3 | 25 | 2 | 1.7 | 12.5 |
| 1 000 | 4 000 | 29.3 GB | 5 | 50 | 2 | 3.3 | 25.0 |
| 5 000 | 20 000 | 146.5 GB | 25 | 250 | 8 | 16.7 | 125.0 |

Наивный polling на N = 5 000 генерирует 20 000 холостых QPS и требует ~146.5 GB RAM при удержании постоянных подключений, а при переподключениях сжигает CPU на SCRAM-SHA-256 рукопожатиях и разрушает локальный кэш SafeTenantRuntime.

**Архитектурное решение ADR-OUTBOX-01 (Hybrid Sharded Dirty-Account ZSET + Non-Blocking Hint + Reconciliation Sweep)**

**Вход.** Транзакционная запись в acc\_\<hex\>.integration.outbox_events из любой клетки Plane 2 при N = 10..5 000 выделенных БД.

**Инвариант.**

1.  Единственным источником истины остаётся таблица acc\_\<hex\>.integration.outbox_events в PostgreSQL; Redis 7 (--appendonly yes --appendfsync everysec --maxmemory-policy noeviction) служит исключительно ускорителем пробуждения и справедливым планировщиком.

2.  В DB::afterCommit() выполняется неблокирующий hint (таймаут 50 ms; отказ Redis логируется и не откатывает закоммиченную бизнес-транзакцию): ZADD flexcrm:dirty:{cluster_id}:{shard} NX \<unix_ms\> "\<account_id\>:\<incarnation\>". Флаг NX запрещает перезаписывать timestamp уже стоящего в очереди аккаунта, защищая малые аккаунты от starvation.

3.  Пул stateless tenant-switching воркеров (packages/outbox, шардированный по cluster_id и crc32(account_id) % S) забирает аккаунты Lua-скриптом поверх команд Redis 7 ZMPOP/BZMPOP<sup>77</sup>: скрипт проверяет score \<= now_ms, пропускает ключи, присутствующие в flexcrm:quarantine:{cluster_id}, и атомарно переносит выбранный аккаунт в inflight ZSET с lease-TTL 30s.

4.  Воркер запускает SafeTenantRuntime::runForAccount(\$accountId, \$incarnation, ...) с жёстким квантом работы MAX_BATCH = 50 событий и MAX_SLICE_MS = 1500 ms. Внутри БД берётся табличный lease integration.worker_leases на clock_timestamp() + SQL WHERE EXISTS fence (S09, 0 сессионных pg_advisory_lock). При непустом хвосте аккаунт возвращается в dirty с новым score = now_ms + 50; при пустом — удаляется из dirty/inflight.

5.  FencedConsumer сохраняет инварианты S06: MAX_ATTEMPTS = 12, отдельный счётчик out_of_order_deferrals (не расходующий попытки), Equal Jitter \[B/2, B\], IntentWorker (DEFAULT_LIMIT = 1, перевод просроченного submitting -\> uncertain без очистки custody S05), а /ready вызывает consumer_diagnostics_v1(), где gap никогда не переводит probe в 503 (0 K1/K2 SQL-хаков).

6.  Фоновый ReconciliationSweeper (1 процесс на кластер с табличным lease) обходит активный реестр аккаунтов со скоростью N / 300s (16.7 QPS при N = 5 000) и при наличии published_at IS NULL AND created_at \< now() - interval '30 seconds' повторно помещает аккаунт в Redis dirty ZSET.

7.  Абстракция EventPublisherInterface изолирует транспорт: при превышении 200–500 events/s или деградации MVCC PgDeliveryPublisher подменяется на NatsJetStreamPublisher (единый разделяемый stream FLEXCRM_EVENTS, subject flexcrm.\<cluster\>.\<account\>.\<cell\>.\<event\>, \< 300 фильтров на консьюмера<sup>51</sup>).

**Отказ.** При недоступности или повреждении БД acc_42 (ошибка подключения, 57P01, 53300, TenantBindingMismatchException) воркер помещает acc_42 в flexcrm:quarantine:{cluster_id} с score = now_ms + EqualJitter(base=2000ms, cap=300000ms), инкрементирует outbox_account_quarantined_total, исполняет ConnectionHygiene::resetAll() и немедленно переключается на следующий аккаунт. Если ConnectionHygiene::resetAll() падает или SafeTenantRuntime фиксирует RuntimePoisoned, воркер переводит acc_42 в quarantine и немедленно завершает свой процесс с кодом 75 (EX_TEMPFAIL), после чего Docker/Supervisor поднимает чистый процесс за \< 500 ms. Доставка для остальных N - 1 аккаунтов не останавливается.

**Гейт верификации.** Fault-injection тесты F07 (перезапуск/flush Redis → ReconciliationSweeper доставляет 100% событий), F08 (битая acc_42 + инъекция RuntimePoisoned → 9 соседних БД доставляют 100% событий при p95 \< 500 ms, отравленный воркер выходит с кодом 75) и F09 (burst 1 000 событий от 1 шумного аккаунта не задерживает 10 соседних аккаунтов).

> Фрагмент кода
>
> flowchart TB\
> subgraph Plane1\["Plane 1: Control Plane (flexcrm_control)"\]\
> CP_APP\["apps/control-plane (PHP 8.6)"\]\
> CP_DB\[("PG 19: flexcrm_control (provisioning, identity, entitlements, billing, ai_metering, integration)")\]\
> CP_RELAY\["ControlPlaneRelay + IntentWorker (S05/S06)"\]\
> CP_APP --\>\|"Atomic TX + Outbox"\| CP_DB\
> CP_DB --\>\|"Poll / Lease"\| CP_RELAY\
> end\
> \
> subgraph Coord\["Coordination & Fair Wake-Up Plane"\]\
> REDIS\[("Redis 7 AOF noeviction: dirty:{cluster}:{shard} ZSET + quarantine ZSET")\]\
> SWEEP\["ReconciliationSweeper (N/300s cold check)"\]\
> NATS\["Trigger-Gated Seam: EventPublisher -\> NATS JetStream (\>200-500 eps)"\]\
> end\
> \
> subgraph Plane2\["Plane 2: 4 Tenant-Aware Macro-Cells"\]\
> CRM\["apps/crm-core (org, access, crm, tasks, office_ops, commerce, vert\_\*)"\]\
> FILES\["apps/office-files (files + S3 + ClamAV + 3 Node 26 sidecars)"\]\
> COMMS\["apps/comms-social (comms, social, audit + Reverb WS)"\]\
> AI\["apps/ai-gateway (ai + MCP Hub + AgentHub Rust + Docling)"\]\
> WIRE\["packages/wire (WireKernel + HMAC-SHA256 + RFC 8785 JCS + AzGuard pre-TX)"\]\
> WPOOL\["Stateless Tenant-Switching Workers (SafeTenantRuntime + ConnectionHygiene)"\]\
> end\
> \
> subgraph TenantDBs\["Dedicated Account DB Fleet (N = 10..5 000)"\]\
> ACC1\[("PG 19: acc_0001 (public.tenant_binding + cell schemas + integration)")\]\
> ACC2\[("PG 19: acc_0002 (public.tenant_binding + cell schemas + integration)")\]\
> ACC_BAD\[("PG 19: acc_0042 (Degraded / Poisoned -\> Quarantined)")\]\
> end\
> \
> CRM --\>\|"1. Local TX + publish_event_v1()"\| ACC1\
> FILES --\>\|"1. Local TX + publish_event_v1()"\| ACC1\
> COMMS --\>\|"1. Local TX + publish_event_v1()"\| ACC1\
> AI --\>\|"1. Local TX + publish_event_v1()"\| ACC1\
> CRM -.-\>\|"2. afterCommit non-blocking ZADD NX"\| REDIS\
> FILES -.-\>\|"2. afterCommit non-blocking ZADD NX"\| REDIS\
> COMMS -.-\>\|"2. afterCommit non-blocking ZADD NX"\| REDIS\
> AI -.-\>\|"2. afterCommit non-blocking ZADD NX"\| REDIS\
> SWEEP -.-\>\|"3. Cold safety net (300s)"\| ACC1\
> SWEEP -.-\>\|"3. Cold safety net (300s)"\| ACC2\
> SWEEP -.-\>\|"Re-enqueue missed"\| REDIS\
> REDIS --\>\|"4. Lua ZMPOP (fair quantum, skip quarantine)"\| WPOOL\
> WPOOL --\>\|"5. Verify tenant_binding + drain MAX_BATCH=50"\| ACC1\
> WPOOL --\>\|"5. Verify tenant_binding + drain MAX_BATCH=50"\| ACC2\
> WPOOL -.-\>\|"Quarantine + exit(75) on RuntimePoisoned"\| REDIS\
> WPOOL -.-\>\|"Fault isolated"\| ACC_BAD\
> WPOOL --\>\|"6a. Intra-Account -\> FencedConsumer"\| CRM\
> WPOOL --\>\|"6a. Intra-Account -\> FencedConsumer"\| FILES\
> WPOOL --\>\|"6a. Intra-Account -\> FencedConsumer"\| COMMS\
> WPOOL --\>\|"6a. Intra-Account -\> FencedConsumer"\| AI\
> WPOOL --\>\|"6b. Cross-Plane Uplink (3-Phase Custody S05)"\| WIRE\
> WIRE --\>\|"Signed Wire HTTP + Idempotency-Key"\| CP_APP\
> CP_RELAY --\>\|"Signed Wire Downlink (policy_epoch / tariff / revoke)"\| WIRE\
> WIRE --\>\|"Verify HMAC + incarnation + pre-TX AzGuard"\| CRM\
> WIRE --\>\|"Verify HMAC + incarnation + pre-TX AzGuard"\| AI\
> WPOOL -.-\>\|"Future seam (disabled in MVP)"\| NATS

### 2.3. DDL-скелет локальной схемы integration внутри acc\_\<hex\>

> SQL
>
> -- Исполняется в template_flexcrm_vN под ролью integration_owner\
> CREATE TABLE integration.outbox_events (\
> event_id uuid NOT NULL, -- UUIDv7\
> producer_cell text NOT NULL CHECK (producer_cell IN ('crm-core','office-files','comms-social','ai-gateway')),\
> routing_scope text NOT NULL CHECK (routing_scope IN ('intra_account','cross_plane')),\
> event_type text NOT NULL,\
> stream_key text NOT NULL,\
> stream_seq bigint NOT NULL,\
> company_id uuid NULL,\
> payload_jcs jsonb NOT NULL,\
> payload_digest varchar(96) NOT NULL, -- 'jcs-sha256-v1:\<64hex\>'\
> traceparent varchar(128) NULL,\
> created_at timestamptz NOT NULL DEFAULT clock_timestamp(),\
> published_at timestamptz NULL,\
> PRIMARY KEY (created_at, event_id),\
> UNIQUE (created_at, stream_key, stream_seq)\
> ) PARTITION BY RANGE (created_at);\
> -- Срезание старых партиций строго через DETACH PARTITION CONCURRENTLY (S09, без DEFAULT-партиции!)\
> \
> CREATE INDEX idx_outbox_unpublished ON integration.outbox_events (created_at)\
> WHERE published_at IS NULL;\
> \
> -- Табличный lease строго на clock_timestamp(), 0 сессионных pg_advisory_lock (S09)\
> CREATE TABLE integration.worker_leases (\
> lease_key text PRIMARY KEY,\
> holder_id uuid NOT NULL,\
> fencing_token bigint NOT NULL DEFAULT 1,\
> expires_at timestamptz NOT NULL,\
> renewed_at timestamptz NOT NULL DEFAULT clock_timestamp()\
> );\
> \
> -- Узкий SECURITY DEFINER мост для клеток (проверяется гейтом V7)\
> CREATE OR REPLACE FUNCTION integration.publish_event_v1(\
> p_event_id uuid, p_routing_scope text, p_event_type text,\
> p_stream_key text, p_stream_seq bigint, p_company_id uuid,\
> p_payload_jcs jsonb, p_payload_digest varchar(96), p_traceparent varchar(128)\
> ) RETURNS void\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> SET search_path = integration, pg_catalog, pg_temp\
> AS \$\$\
> DECLARE\
> v_cell text;\
> BEGIN\
> v_cell := CASE pg_catalog.session_user\
> WHEN 'crm_core_runtime' THEN 'crm-core'\
> WHEN 'office_files_runtime' THEN 'office-files'\
> WHEN 'comms_social_runtime' THEN 'comms-social'\
> WHEN 'ai_gateway_runtime' THEN 'ai-gateway'\
> ELSE NULL\
> END;\
> IF v_cell IS NULL THEN\
> RAISE EXCEPTION 'unauthorized outbox producer role: %', pg_catalog.session_user\
> USING ERRCODE = '42501';\
> END IF;\
> INSERT INTO integration.outbox_events (\
> event_id, producer_cell, routing_scope, event_type,\
> stream_key, stream_seq, company_id, payload_jcs, payload_digest, traceparent\
> ) VALUES (\
> p_event_id, v_cell, p_routing_scope, p_event_type,\
> p_stream_key, p_stream_seq, p_company_id, p_payload_jcs, p_payload_digest, p_traceparent\
> );\
> END;\
> \$\$;\
> REVOKE ALL ON FUNCTION integration.publish_event_v1(uuid,text,text,text,bigint,uuid,jsonb,varchar,varchar) FROM PUBLIC;\
> GRANT EXECUTE ON FUNCTION integration.publish_event_v1(uuid,text,text,text,bigint,uuid,jsonb,varchar,varchar)\
> TO crm_core_runtime, office_files_runtime, comms_social_runtime, ai_gateway_runtime;

## 3. Адаптация packages/wire (WireKernel, WireClient, AtomicIdempotencyRegistry) на 2 плоскости

### 3.1. Криптографическая передача контекста, JCS и защита от коллизий lock-ключей

Для всех межклеточных вызовов (Plane 1 ↔ Plane 2 и Plane 2 ↔ Plane 2) вводится подписанный заголовок контекста FlexCrm-Context (base64url от RFC 8785 JCS JSON; для асинхронных конвертов — эквивалентный блок ExtensionRef) и заголовок подписи FlexCrm-Signature (v1;kid=\<key_id\>;sig=\<hex_hmac_sha256\>), вычисляемый по сырым байтам тела и каноническим заголовкам<sup>79</sup>.

Структура FlexCrm-Context:{"v":1,"account_id":"\<uuid\>","incarnation":"\<uuid\>","company_id":"\<uuid\|null\>","actor_id":"\<uuid\|system\>","active_role_id":"\<uuid\|null\>","policy_epoch":42,"caller_cell":"crm-core","target_cell":"office-files","issued_at_ms":1795972500123,"nonce":"\<uuidv7\>"}.

Каноническая строка подписи:v1\n{METHOD}\n{PATH_WITHOUT_QUERY}\n{FlexCrm-Context-Raw}\n{Idempotency-Key}\n{jcs-sha256-v1:\<body_sha256\>}\n{FlexCrm-Deadline-Remaining-Ms}.

**Архитектурное решение ADR-WIRE-01 (Cryptographic Context + RFC 8785 JCS + Dual-Plane Idempotency)**

**Вход.** Любой внутренний HTTP-вызов WireClient::call() между 5 макро-клетками.

**Инвариант.**

1.  Ключи HMAC-SHA256 читаются из dir-mount /run/secrets/\<cell\>/wire-keys.json (минимум два активных kid: current и previous для ротации без простоя); сравнение подписи выполняется строго через hash_equals()<sup>79</sup>. Принимающая клетка проверяет \|now_ms - issued_at_ms\| \<= 30_000 ms, target_cell === config('service.cell') и ACL caller_cell из service.json. При входе в БД acc\_\<hex\> SafeTenantRuntime сверяет (account_id, incarnation) с public.tenant_binding, отсекая replay устаревшей инкарнации пересозданного аккаунта.

2.  Канонизация работает сразу по RFC 8785 (JCS) без legacy v0: CanonicalJsonDigest использует строгий потоковый JSON-лексер, отвергающий дублирующиеся ключи объекта до json_decode(), сортирует ключи по UTF-16BE code units, нормализует числа по IEEE-754 ES6 и сохраняет jcs-sha256-v1:\<64hex\> в varchar(96)<sup>82</sup>.

3.  Бюджет дедлайнов (S03) вычисляется по hrtime(true) (или \Time\Duration PHP 8.6<sup>1</sup>): connect = 0.5s, default = 2.0s, sensitive = 8.0s, outbound_budget = min(profile_budget, remaining_ms - 50ms), fail-fast при remaining_ms \< 100ms, SET LOCAL statement_timeout = (outbound_budget - 150ms), проброс W3C traceparent. Метод WireClient::call() помечен \#\[\NoDiscard\] (невычитанный WireReceipt блокируется PHPStan как неигнорируемая ошибка и перехватывается throwing error handler в рантайме<sup>86</sup>); переиспользование сокетов идёт через curl_share_init_persistent(\[CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_CONNECT\]) (строго без CURL_LOCK_DATA_COOKIE, вызывающего ValueError<sup>88</sup>).

4.  Размещение \*\_wire_commands и изоляция pg_try_advisory_xact_lock (seed 6051): в Plane 1 используется flexcrm_control.integration.cp_wire_commands с ключом \`hashtextextended(account_id \|

\| ':' \| \| target_cell \| \| ':' \| \| command \| \| ':' \| \| idempotency_key, 6051); в Plane 2 каждая клетка держит свою таблицу в своей схеме внутри acc\_ (crm.crm_wire_commands, files.files_wire_commands, comms.comms_wire_commands, ai.ai_wire_commands) с ключом hashtextextended(target_cell \| \| ':' \| \| command \| \| ':' \| \| idempotency_key, 6051). Согласно исходному коду PostgreSQL (src/backend/utils/adt/lockfuncs.c), макрос SET_LOCKTAG_INT64включаетMyDatabaseId (pg_database.oid) в структуру LOCKTAG (MyDatabaseId, (uint32)(key64 \>\> 32), (uint32)key64, ...)\[cite: 90, 91, 92\], что физически исключает кросс-аккаунтные коллизии advisory-замков между разнымиacc\_. Для атомарного upsert/read при конкуренции используется синтаксис PostgreSQL 19 INSERT INTO ... ON CONFLICT (command_name, idempotency_key) DO SELECT FOR NO KEY UPDATE RETURNING ...\`<sup>12</sup>.

**Отказ.** Невалидная или просроченная подпись возвращает 401 wire.invalid_signature / 401 wire.context_expired; дубликат ключа JSON возвращает 400 wire.duplicate_json_key; возврат false из pg_try_advisory_xact_lock вызывает немедленный ROLLBACK, 409 command_in_progress, Retry-After: 1, 0 записей в \*\_wire_commands и 0 авторетраев<sup>38</sup>; несовпадение jcs-sha256-v1 на существующем ключе возвращает 422 wire.idempotency_mismatch<sup>39</sup>; вызов WireClient::call() при DB::transactionLevel() \> 0 бросает WireInTransactionException (wire.in_transaction, S04).

**Гейт верификации.** Юнит-тесты RFC 8785 (JcsDuplicateKeyRejectionTest, включая UTF-16BE surrogate pairs), конкурентный PG 19 тест WireConcurrencyIdempotencyTest (2 параллельных соединения → один 200, второй 409 с 0 строк), CrossAccountLockIsolationTest (одинаковый Idempotency-Key в acc_1 и acc_2 исполняется параллельно без 409) и StaleIncarnationReplayTest.

### 3.2. Совмещение WireKernel с запретом AzGuard на чтение прав внутри TX (authority_transaction)

Запрет AzGuard на проверку прав внутри открытой транзакции БД (исключение authority_transaction) конфликтует с наивной реализацией revalidateCommand(), если в ней повторно запрашиваются права под транзакционным замком.

**Архитектурное решение ADR-WIRE-02 (Pre-TX Authorization + Monotonic Epoch Fence inside TX)**

**Вход.** Мутирующая Wire-команда (или REST/MCP-мутация), требующая авторизации AzGuard и идемпотентности S01.

**Инвариант.** Исполнение жёстко разведено на 4 фазы с нулём вызовов AzGuard внутри write-TX:

1.  **Фаза 1 — observeReplay() (DB::transactionLevel() === 0):** короткое чтение \*\_wire_commands. При найденной финализированной записи и совпадении jcs_digest (плюс pre-TX AzGuard для sensitive=true) возвращается WireReceipt(replayed: true); при расхождении дайджеста — 422 wire.idempotency_mismatch. Вызывающий код при replayed === true обязан идемпотентно завершить локальный эффект в \*\_effects (S04).

2.  **Фаза 2 — prepareCommand() (DB::transactionLevel() === 0):** AzGuard::authorize(\$scope-\>actorId, \$scope-\>activeRoleId, \$scope-\>companyId, \$permission) вычисляет право и возвращает AuthzSnapshot(policyEpoch, activeRoleVersion, decisionDigest); Tariffler проверяет квоту/тарифный ключ вне TX; выполняется валидация DTO.

3.  **Фаза 3 — Write-TX (TenantSqlTransaction::run()):** оператор 1 — строго SET TRANSACTION ISOLATION LEVEL ... до любых запросов (против SQLSTATE 25001<sup>95</sup>); оператор 2 — 1-roundtrip CTE проверки public.tenant_binding и SET LOCAL; оператор 3 — pg_try_advisory_xact_lock(..., 6051); оператор 4 — revalidateCommand(\$authzSnapshot) проверяет гонку в \*\_wire_commands и читает точечный PK SELECT policy_epoch, role_version FROM access.epoch_fence WHERE company_id = \$1 AND active_role_id = \$2 (\< 0.2 ms, 0 вызовов AzGuard). При расхождении policy_epoch или role_version выполняется ROLLBACK и бросается PolicyEpochDriftException. Оператор 5 — доменная мутация, запись \*\_wire_commands и integration.publish_event_v1(...), COMMIT.

4.  **Фаза 4 — Post-TX:** DB::afterCommit() шлёт non-blocking Redis wake-up hint. При PolicyEpochDriftException выполняется ровно 1 повтор начиная с Фазы 2 (свежий вызов AzGuard вне TX); повторный дрейф завершается 409 wire.policy_epoch_changed.

**Отказ.** Любой вызов AzGuard при DB::transactionLevel() \> 0 бросает AuthorityInsideTransactionException в рантайме и блокируется статически правилом PHPStan AzGuardPermissionCollector.

**Гейт верификации.** Тест WireKernelEpochDriftTest (конкурентный отзыв роли инкрементирует policy_epoch между prepareCommand() и revalidateCommand() → откат TX, перевызов AzGuard вне TX, 403 Forbidden, 0 записей в БД) и PHPStan-правило W10.

> PHP
>
> // packages/wire/src/Kernel/WireKernel.php (инвариант S01 + AzGuard pre-TX)\
> final readonly class WireKernel\
> {\
> public function execute(WireEnvelope \$env, WireCommandHandler \$handler): WireReceipt\
> {\
> if (\$this-\>db-\>transactionLevel() !== 0) {\
> throw new WireInTransactionException('WireKernel::execute requires transactionLevel=0');\
> }\
> if (\$replay = \$this-\>registry-\>observeReplay(\$env)) {\
> \$replay-\>assertDigestMatches(\$env-\>jcsDigest);\
> return \$replay-\>withReplayed(true);\
> }\
> \
> for (\$epochAttempt = 0; \$epochAttempt \< 2; \$epochAttempt++) {\
> // Фаза 2: AzGuard + Tariffler строго вне write-TX\
> \$prepared = \$handler-\>prepareCommand(\$env);\
> \
> try {\
> return \$this-\>tx-\>run(\
> scope: \$env-\>scope,\
> isolation: \$handler-\>isolationLevel(),\
> timeoutMs: \$env-\>remainingDbTimeoutMs(),\
> callback: function (TenantTxContext \$ctx) use (\$env, \$handler, \$prepared): WireReceipt {\
> if (! \$this-\>registry-\>tryAcquireXactLock(\$ctx, \$env-\>lockKey())) {\
> throw new CommandInProgressException(retryAfterSeconds: 1);\
> }\
> if (\$raceReplay = \$this-\>registry-\>findCommittedUnderLock(\$ctx, \$env)) {\
> \$raceReplay-\>assertDigestMatches(\$env-\>jcsDigest);\
> return \$raceReplay-\>withReplayed(true);\
> }\
> // Монотонный epoch fence без вызовов AzGuard\
> \$this-\>epochFence-\>assertUnchanged(\$ctx, \$prepared-\>authzSnapshot);\
> \$handler-\>revalidateCommand(\$ctx, \$prepared);\
> \
> \$result = \$handler-\>apply(\$ctx, \$prepared);\
> \$this-\>registry-\>commitReceipt(\$ctx, \$env, \$result);\
> return \$result;\
> }\
> );\
> } catch (PolicyEpochDriftException \$e) {\
> if (\$epochAttempt === 1) {\
> throw new StalePolicyEpochHttpException(previous: \$e); // 409\
> }\
> }\
> }\
> throw new \LogicException('Unreachable');\
> }\
> }

## 4. Четырёхролевая модель PostgreSQL 19, ENABLE + FORCE RLS, db verify (V1..V8) и Fleet-миграции

### 4.1. Кластерная модель из 25 ролей и доказательство изоляции схем

Поскольку pg_roles (pg_authid) является кластерным каталогом PostgreSQL, выделение отдельных ролей на каждую из 5 000 БД создаёт 20 000 ролей при 4 ролях на БД и 80 000 ролей при полной матрице (4 роли × 4 клетки × 5 000 БД), порождая десятки тысяч записей SCRAM и уникальных пулов (user, database) в PgBouncer<sup>55</sup>. В FlexCRM фиксируется **Модель A — 25 кластерных ролей на весь PG-кластер при любом N**: 4 роли для Plane 1 (cp\_{owner,migrator,maintenance,runtime}), по 4 роли для каждой из 4 клеток Plane 2 (crm_core\_\*, office_files\_\*, comms_social\_\*, ai_gateway\_\*), 4 роли для локальной схемы integration (integration\_\*) и 1 роль flexcrm_provisioner (LOGIN CREATEDB NOCREATEROLE NOSUPERUSER NOBYPASSRLS, клонирует шаблоны и заполняет public.tenant_binding, не имея доступа к бизнес-схемам).

Все 25 ролей создаются с NOSUPERUSER NOCREATEROLE NOBYPASSRLS и аутентификацией SCRAM-SHA-256 (в PostgreSQL 19 логины MD5 генерируют предупреждения, а RADIUS полностью удалён<sup>99</sup>). Таймауты закрепляются на уровне ролей через ALTER ROLE ... SET (а не ALTER DATABASE ... SET, который не копируется при CREATE DATABASE ... TEMPLATE<sup>11</sup>): для \*\_runtime — statement_timeout = '5s', lock_timeout = '1s', idle_in_transaction_session_timeout = '10s', transaction_timeout = '15s' (доступен с PG 17+<sup>102</sup>) и search_path = \<own_schemas\>, pg_temp (схема public исключена из search_path); для \*\_migrator/\*\_maintenance — 60s / 2s / 30s / 120s. Поскольку клиент может переопределить GUC роли параметром PGOPTIONS<sup>104</sup>, TenantSqlTransaction дополнительно принудительно выставляет SET LOCAL statement_timeout, а кластерные лимиты ALTER ROLE \<cell\>\_runtime CONNECTION LIMIT 120 не могут быть сняты изнутри сессии<sup>105</sup>.

Физическая изоляция crm_core_runtime внутри acc_1 обеспечивается тремя уровнями:

1.  В шаблоне template_flexcrm_vN на всех бизнес-схемах выполнен REVOKE ALL ON SCHEMA ... FROM PUBLIC; crm_core_runtime получает USAGE и DML (включая ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner<sup>106</sup>) исключительно на org, access, crm, tasks, office_ops, commerce, vert\_\* и SELECT на единственную таблицу public.tenant_binding. Любой запрос crm_core_runtime к files.\*, comms.\* или ai.\* прерывается ядром PostgreSQL с SQLSTATE 42501.

2.  Поскольку CREATE DATABASE ... TEMPLATE копирует внутренние схемы, таблицы, расширения и pg_default_acl, но не копирует datacl уровня БД (GRANT CONNECT)<sup>11</sup>, провижинер немедленно исполняет REVOKE ALL ON DATABASE acc_1 FROM PUBLIC; и адресный GRANT CONNECT только ролям Plane 2 (cp_runtime не может подключиться к acc_1, а crm_core_runtime — к flexcrm_control).

3.  Выполнение любого бизнес-запроса клетки без предварительной верификации public.tenant_binding заблокировано архитектурой TenantSqlTransaction и SafeTenantRuntime, которые выполняют 1-roundtrip CTE до передачи TenantTxContext в доменный код.

### 4.2. InitPlan, FORCE RLS, security_invoker и 1-Roundtrip PostgresBindingVerifier

Внутри каждой acc\_\<hex\> действует L2 RLS по company_id: каждая бизнес-таблица обязана иметь ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY (защита от обхода владельцем таблицы<sup>13</sup>) и составной индекс с ведущим company_id. Политика RLS обязана оборачивать current_setting в скалярный подзапрос InitPlan: company_id = (SELECT NULLIF(pg_catalog.current_setting('app.company_id', true), '')::uuid). По отраслевому бенчмарку epsoldev на таблице из 100 000 строк InitPlan снизил время запроса с 12.9 s до 0.31 s (ускорение 97.5%), а с ведущим ключом в индексе накладные расходы RLS составили 0.1–1.5 ms<sup>13</sup>; NULLIF(..., '') предотвращает ошибку приведения пустой строки к uuid после отката транзакции<sup>13</sup>. Все представления VIEW обязаны создаваться с WITH (security_invoker = true), так как обычные VIEW в PostgreSQL исполняются с правами владельца и способны обходить RLS<sup>13</sup>. Единственное допускаемое исключение без FORCE RLS — таблицы Billium в flexcrm_control.billing (8-групповая матрица в architecture/manifests/rls-exceptions.json).

После BEGIN и оператора 1 SET TRANSACTION ISOLATION LEVEL ... TenantSqlTransaction исполняет 1-roundtrip CTE (совместимый с PgBouncer transaction pooling и PHP 8.5+/8.6 Pdo\Pgsql::ATTR_DISABLE_PREPARES = true, заменившим устаревший PDO::PGSQL_ATTR_DISABLE_PREPARES<sup>113</sup>):

> SQL
>
> WITH binding AS (\
> SELECT account_id, incarnation, db_name\
> FROM public.tenant_binding\
> WHERE singleton_id = true\
> )\
> SELECT\
> binding.account_id,\
> binding.incarnation,\
> binding.db_name,\
> pg_catalog.set_config('app.account_id', :account_id, true) AS \_a,\
> pg_catalog.set_config('app.company_id', :company_id, true) AS \_c,\
> pg_catalog.set_config('app.actor_id', :actor_id, true) AS \_u,\
> pg_catalog.set_config('statement_timeout', :timeout_ms, true) AS \_t\
> FROM binding;

При 0 строках или несовпадении (account_id, incarnation, db_name) транзакция откатывается, соединение помечается как RuntimePoisoned и выбрасывается TenantBindingMismatchException. Смена ScopeDescriptor внутри активной транзакции бросает LogicException (S08).

### 4.3. Адаптация tools/bin/db verify (V1..V8) и db matrix на 3 мишени

| **Гейт** | **Инвариант (SQL-аудит системных каталогов PG 19)** | **flexcrm_control** | **template_flexcrm_vN** | **Клонированная acc\_\<hex\>** |
|----|----|----|----|----|
| **V1** | Роли и атрибуты: 0 SUPERUSER/BYPASSRLS/CREATEROLE у 25 прикладных ролей; SCRAM-SHA-256; ролевые statement_timeout/lock_timeout/idle_in_transaction_session_timeout/transaction_timeout | Проверено | Проверено | Проверено |
| **V2** | datacl БД: PUBLIC лишён CONNECT/TEMP; CONNECT выдан только ролям плоскости | Только cp\_\* | datistemplate=true, datallowconn=false<sup>115</sup> | Только роли Plane 2 + integration\_\* |
| **V3** | Схема public + tenant_binding: контроль pg_class в public | **0 объектов** | Ровно 1 таблица public.tenant_binding (**0 строк**) | Ровно 1 таблица public.tenant_binding (**1 строка**, db_name = current_database()) |
| **V4** | RLS: relrowsecurity = true AND relforcerowsecurity = true (pg_class) | Все, кроме allowlist Billium (ENABLE без FORCE) | 100% бизнес-таблиц | 100% бизнес-таблиц |
| **V5** | InitPlan и индексы: 0 бизнес-политик USING (true) (pg_policies), наличие (SELECT ... current_setting и индекса с ведущим ключом RLS | Проверено | Проверено | Проверено |
| **V6** | Кросс-схемная матрица (db matrix): живой тест SELECT от имени каждой \*\_runtime роли против всех чужих схем → 100% 42501 | cp_runtime против чужих/системных | Проверено (в окне verify) | 4×4 матрица ролей Plane 2 (каждая видит только свои схемы + SELECT public.tenant_binding) |
| **V7** | SECURITY DEFINER: array_to_json(p.proconfig) для каждой p.prosecdef = true содержит search_path=..., pg_temp с pg_temp в конце<sup>73</sup>; EXECUTE отозван у PUBLIC | 0 нарушений | 0 нарушений | 0 нарушений |
| **V8** | Views & PG 19 compatibility: каждая VIEW (relkind = 'v') имеет 'security_invoker=true' = ANY(c.reloptions)<sup>13</sup>; 0 MATERIALIZED VIEW без allowlist; 0 btree_gist на inet/cidr (блокер pg_upgrade PG 19<sup>99</sup>) | 0 нарушений | 0 нарушений | 0 нарушений |

### 4.4. Rolling Fleet-миграции (cp_fleet_migrations) и партиционирование (S09)

**Архитектурное решение ADR-PG-FLEET-01 (Template-First Wave Fleet Migrations)**

**Вход.** Новая миграция Plane 2, прошедшая гейты S21 и V1..V8.

**Инвариант.**

1.  Все изменения схем выполняются строго по схеме expand → migrate → contract (приложение обязано поддерживать версии vN и vN+1 одновременно<sup>56</sup>).

2.  **Фаза 0 (Golden Template):** из template_flexcrm_vN клонируется template_flexcrm_v{N+1} (STRATEGY = WAL_LOG, избегая принудительных глобальных checkpoint-пауз FILE_COPY<sup>11</sup>), прогоняются миграции под \*\_migrator и аудит V1..V8, затем шаблон замораживается через ALTER DATABASE template_flexcrm_v{N+1} IS_TEMPLATE true ALLOW_CONNECTIONS false. Флаг ALLOW_CONNECTIONS false гарантирует отсутствие активных сессий, которые блокируют CREATE DATABASE ... TEMPLATE в обоих режимах WAL_LOG и FILE_COPY<sup>115</sup>.

3.  **Волновой выкат:** оркестратор provisioning.cp_fleet_migrations переводит существующие acc\_\<hex\> в 4 волны (Canary 1% → Wave 1 5% → Wave 2 25% → Wave 3 100%) с конкурентностью C = 16..32. Перед каждым DDL проверяются каталоги (no-op DDL пропускается без запроса ACCESS EXCLUSIVE<sup>58</sup>); на сессии мигратора действуют lock_timeout = '2s' и statement_timeout = '60s'. По формуле N × t_mig / C при C = 32 метаданный online DDL (t_mig = 0.8s/БД) проходит 100 БД за 2.5s, 1 000 БД за 25s, 5 000 БД за 2.08 мин; тяжёлый DDL с CREATE INDEX CONCURRENTLY (5.0s/БД) для 5 000 БД укладывается в 13.02 мин.

4.  **Обслуживание партиций (S09):** outbox_events, \*\_wire_commands и sys_audit_log партиционируются по диапазону времени без DEFAULT-партиции; удаление устаревших партиций выполняется вне транзакционного блока командой ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY (SHARE UPDATE EXCLUSIVE, не блокирует OLTP-чтение/запись; при обрыве завершается через FINALIZE<sup>121</sup>).

**Отказ.** При доле ошибок \> 1% или lock_timeout \> 5% в волне срабатывает автоматический kill_switch (cp_fleet_migrations.state = 'halted'); застрявшие БД остаются на vN и продолжают обслуживаться благодаря backward-compatible expand<sup>56</sup>.

**Гейт верификации.** FleetMigrationCanaryAbortTest (искусственный lock-конфликт в 1 из 5 тестовых БД останавливает волну, сохраняя работоспособность всех БД и записывая halted в cp_fleet_migrations).

## 5. TestResourceGuard для Multi-DB провижининга и оптимизация 12-шагового tools/bin/gate

### 5.1. Ловушка COMMENT ON DATABASE (pg_shdescription) при клонировании шаблона

Комментарии к базам данных (COMMENT ON DATABASE) хранятся в разделяемом кластерном каталоге pg_shdescription с ключом (objoid = pg_database.oid, classoid = 'pg_database'::regclass)<sup>124</sup>. При исполнении CREATE DATABASE acc_test_1 TEMPLATE template_test_v1 PostgreSQL создаёт новую строку в pg_database с новым oid и копирует внутренние файлы/блоки, но **не копирует pg_shdescription (COMMENT ON DATABASE), datacl и pg_db_role_setting (ALTER DATABASE SET)** — поэтому базы, созданные из template1, имеют пустой столбец Description в \l+<sup>11</sup>. Кроме того, CREATE DATABASE нельзя выполнять внутри блока транзакции (SQLSTATE 25001)<sup>11</sup>. Попытка TestResourceGuard опереться на «наследование» комментария от шаблона либо сломает cleanup, либо вынудит разрешить NULL-комментарий, вновь открыв риск постмортема FLEX-2 P11.2 (migrate:fresh на dev-БД).

**Архитектурное решение ADR-TEST-GUARD-01 (Трёхслойный TestResourceGuard для Multi-DB)**

**Вход.** Запуск unit-тестов, интеграционных тестов или ProvisioningScenarioTestCase, создающего Control Plane DB, Golden Template DB и динамические acc_test\_\* БД.

**Инвариант.**

1.  **Слой 1 (Сетевая изоляция unit-тестов):** phpunit-unit.xml жёстко задаёт DB_HOST=127.0.0.1, DB_PORT=1, REDIS_HOST=127.0.0.1, REDIS_PORT=1.

2.  **Слой 2 (Явная маркировка всех 3 классов БД и 4-факторный барьер):** на старте прогона генерируется TEST_RUN_ID (\<8hex\> из UUIDv7). Имена всех БД прогона подчиняются строгому шаблону: flexcrm_test\_{8hex}\_cp, flexcrm_test\_{8hex}\_tpl_v{int}, flexcrm_test\_{8hex}\_acc\_{16hex}. Обёртка GuardedPostgresProvisioner (вне TX) сразу после CREATE DATABASE исполняет: COMMENT ON DATABASE "\<db\>" IS 'flexcrm-test-run:\<TEST_RUN_ID\>:kind=\<cp\|template\|account\>:pid=\<pid\>'; и дописывает имя БД в журнал /tmp/flexcrm-test-runs/\<TEST_RUN_ID\>.ndjson с fsync. Перед любой деструктивной операцией (migrate:fresh, TRUNCATE, DROP DATABASE) TestResourceGuard::assertOwnedDestructiveTarget() проверяет одновременное выполнение всех 4 условий: (a) APP_ENV === 'testing', (b) имя БД соответствует ^flexcrm_test\_{8hex}\_(cp\|tpl_v\d+\|acc\_\[0-9a-f\]+)\$ текущего TEST_RUN_ID, (c) pg_catalog.shobj_description(oid, 'pg_database') строго начинается с 'flexcrm-test-run:' . \$runId . ':', (d) хост входит в allowlist (127.0.0.1, postgres-test). Удаление тестового шаблона выполняется строго после проверки (a)–(d) парой команд ALTER DATABASE "\<tpl\>" IS_TEMPLATE false + DROP DATABASE "\<tpl\>" WITH (FORCE)<sup>124</sup>.

3.  **Слой 3 (Гарантированный cleanup при SIGKILL/падении):** связка register_shutdown_function, обработчика SIGINT/SIGTERM, trap cleanup EXIT в tools/bin/gate и фонового tools/bin/test-reaper --older-than=120m, удаляющего только БД с pg_shdescription LIKE 'flexcrm-test-run:%' и неактивным PID/CI-job.

**Отказ.** Невыполнение любого из 4 условий вызывает UnsafeDatabaseTargetException и немедленный выход процесса с кодом 99 до отправки деструктивного SQL.

**Гейт верификации.** TestResourceGuardNegativeTest проверяет отказ на migrate:fresh и DROP DATABASE против БД без pg_shdescription, против БД с чужим TEST_RUN_ID и против БД с именем flexcrm_control, подтверждая сохранность контрольной строки.

### 5.2. Оптимизация 12-шагового tools/bin/gate и fail-closed tools/bin/impact

Скрипт tools/bin/impact вычисляет затронутые клетки по git diff --name-only "$`BASE_{S}HA..`$CANDIDATE_SHA", графу composer.json, service.json и architecture/generated/ast-facts/\<cell\>.json. Действует fail-closed правило отката на --mode=full: если изменены packages/\*, contracts/\_shared/\*, tools/\*, docker/\*, architecture/schemas/\*, корневые манифесты, либо SHA-256 свежесть ast-facts/\<cell\>.json нарушена, либо impact вернул код != 0, tools/bin/gate принудительно исполняет --mode=full. Целевые бюджеты 12 шагов (PR-Fast / Full-Nightly): 5/5s + 8/12s + 6/15s + 18/45s + 45/130s + 10/18s + 8/12s + 20/45s + 25/40s + 95/220s + 60/240s + 30/180s = 330s (5.50 мин для PR-Fast, укладывается в \< 5–8 мин) и 962s (16.03 мин для Full/Nightly с полным набором F01..F15 и core-benchmark).

> Фрагмент кода
>
> flowchart LR\
> S1\["1. Preflight + S21 + AST-Facts SHA (5s / 5s)"\] --\> S2\["2. W1..W12 + ProductLiteral + ProviderSize + Kahn DAG (8s / 12s)"\]\
> S2 --\> S3\["3. ShipMonk Composer Analyser (6s / 15s)"\]\
> S3 --\> S4\["4. Deptrac 3.0 Vertical + Horizontal (18s / 45s)"\]\
> S4 --\> S5\["5. PHPStan 2.3 + Larastan 3.13 + 9 Collectors (45s / 130s)"\]\
> S5 --\> S6\["6. Opis JSON Schema + Pinned oasdiff breaking (10s / 18s)"\]\
> S6 --\> S7\["7. static-arch/run.php + docs-check (8s / 12s)"\]\
> S7 --\> S8\["8. Unit Tests 127.0.0.1:1 (20s / 45s)"\]\
> S8 --\> S9\["9. PG 19 DB Verify V1..V8 x 3 Targets (25s / 40s)"\]\
> S9 --\> S10\["10. DB Matrix + RLS/InitPlan + Provisioning Tests (95s / 220s)"\]\
> S10 --\> S11\["11. Acceptance Harness + Fault F01..F15 (60s / 240s)"\]\
> S11 --\> S12\["12. Docker Lint + OCI SBOM/SLSA + release-admit (30s / 180s)"\]\
> S12 --\> PASS\["GREEN: Signed Evidence (PR: 5.5m / Full: 16.0m)"\]\
> \
> S1 -.-\>\|"Fail or Stale -\> Full"\| STOP\["FAIL-CLOSED: Abort & Reject CANDIDATE_SHA"\]\
> S2 -.-\>\|"Any W-violation"\| STOP\
> S4 -.-\>\|"Deptrac violation (0 baseline)"\| STOP\
> S5 -.-\>\|"PHPStan / Collector error"\| STOP\
> S6 -.-\>\|"oasdiff ERR"\| STOP\
> S9 -.-\>\|"Any V1..V8 fail"\| STOP\
> S10 -.-\>\|"RLS leak or skipped \> 0"\| STOP\
> S11 -.-\>\|"Block fail or binding != live"\| STOP\
> S12 -.-\>\|"Missing SBOM or SLSA v1"\| STOP

## 6. Clean Architecture (Contracts → \[\]) и блокировка скрытой транзакционной сцепки внутри макро-клетки

### 6.1. Транзакционная локальность модулей и 1-биндинговый вынос вертикалей

В apps/crm-core 9 модулей делят одну физическую БД acc\_\<hex\>. Без барьера на транзакциях модули неизбежно сцепляются общими DB::transaction(), что разрушает возможность выноса модуля или вертикали в отдельную макро-клетку (сетевой WireClientAdapter мгновенно упрётся в запрет S04).

**Архитектурное решение ADR-MOD-TX-01 (Zero-Shared-TX Default + LocalPortTransactionGuard + Pure Contracts: \[\])**

**Вход.** Любое обращение ModuleA к ModuleB через ModuleB\Contracts\\ внутри одной макро-клетки.

**Инвариант.**

1.  **Чистота Contracts: \[\]:** слой Contracts/ содержит исключительно PHP-интерфейсы, readonly DTO на скалярах/встроенных типах PHP (string, int, DateTimeImmutable, BackedEnum) и доменные исключения. Запрещён любой импорт из Domain/, Eloquent, вендорных пакетов и даже из packages/\* — это буквально реализует правило Deptrac Contracts: \[\] с нулевым baseline.

2.  **Нулевая общая транзакция по умолчанию:** кросс-модульные побочные эффекты передаются через integration.outbox_events (аналог REQUIRES_NEW в Spring Modulith<sup>29</sup>), а синхронные мутирующие локальные адаптеры (Infrastructure/Local\*Adapter) обязаны вызывать TransactionGuard::refuseInsideTransaction() симметрично WireClient (S04). За счёт этого вынос модуля в отдельную клетку сводится к замене 1 DI-биндинга LocalPort → WireClientAdapter в bootstrap/providers.php.

3.  **Узкий ратчет-allowlist для атомарных пар (например, MeetingPairService):** синхронный in-TX контракт между двумя базовыми модулями допускается только при наличии атрибута \#\[InTransactionPort(rationale: '...', owner: '...', extractionPlan: 'co-locate\|saga')\] и записи в architecture/manifests/in-tx-allowlist.json. Для modules/verticals/\* действует **абсолютный ноль исключений**.

4.  **Строго ацикличный граф модулей apps/crm-core:** базовый слой Org → Access → Crm → (Tasks, Commerce) → OfficeOps → VerticalHost → изолированные Vertical\_\<Name\> (обратная связь Crm → Tasks/Commerce только асинхронно через Outbox). Ацикличность composer.json проверяется алгоритмом Кана (KahnModuleDagTest).

**Отказ.** Несанкционированный вызов кросс-модульного порта внутри TenantSqlTransaction/DB::transaction() блокируется статически (PHPStan CallEdge гейт W12) и в рантайме (PortInTransactionException); любая утечка в Contracts/ валит Deptrac 3.0.

**Гейт верификации.** Deptrac vertical + horizontal (0 baseline), PHPStan W12, LocalPortTransactionGuardTest, KahnModuleDagTest, ProviderSizeGateTest (\<Module\>ServiceProvider \<= 80 LOC).

### 6.2. Спецификация анти-деградационных CI-гейтов FlexCRM (W1..W12, V1..V8, S21)

| **Код гейта** | **Область** | **Проверяемый инвариант (fail-closed)** | **Исполнитель** |
|----|----|----|----|
| **W1** | Монорепо | 0 корневого Laravel/artisan, запрет app/Modules/\*\*, валидация service.json 5 клеток | tools/bin/gate |
| **W2** | Laravel 13 Boot | extra.laravel.dont-discover: \["\*"\] во всех 5 apps/\*/composer.json; withEvents(discover: false)<sup>35</sup>; cache.serializable_classes = false<sup>130</sup> | static-arch/run.php |
| **W3** | Шасси packages/\* | 0 доменной логики и 0 продуктовых литералов (flexcrm, crm, vaulter, tariffler, azguard, billium, chatom, sockit, knowkit) в packages/\* | ChassisProductLiteralTest |
| **W4** | I/O вне TX (S04) | 0 вызовов WireClient, HTTP, S3, ClamAV, Redis pub/sub внутри DB::transaction() / TenantSqlTransaction::run() | PHPStan CallEdge + Runtime Guard |
| **W5** | PHP 8.6 Safety | Обязательное потребление \#\[\NoDiscard\] (WireReceipt, flock()<sup>86</sup>); запрет PDO::PGSQL_ATTR_DISABLE_PREPARES (только Pdo\Pgsql::ATTR_DISABLE_PREPARES<sup>113</sup>) | PHPStan 2.3 |
| **W6** | Пакетная инкапсуляция | Tariffler\\, AzGuard\\, Vaulter\\, Billium\\, Commerz\\, Chatom\\, SocKit\\ импортируются только в Infrastructure/ | Deptrac 3.0 layers.yaml |
| **W7** | Контракты и oasdiff | Валидация contracts/ по Opis JSON Schema 2.6 + pinned oasdiff breaking --fail-on ERR (без внешних \$ref SSRF<sup>131</sup>) | tools/bin/contracts |
| **W8** | Провайдеры и DAG | \<Module\>ServiceProvider \<= 80 LOC (ProviderSizeGate); ацикличность composer.json (Kahn DAG); 0 shadow/unused/dev-in-prod deps | static-arch + ShipMonk 1.8.4<sup>36</sup> |
| **W9** | MCP Boundary | 0 параметров tenantId/accountId/companyId/actorId/activeRoleId во входах MCP-инструментов | McpToolBindingCollector |
| **W10** | Authz & Tariff | 100% мутирующих REST/Wire/MCP операций покрыты AzGuard (строго вне TX!) и Tariffler (или явный allowlist) | AzGuardPermissionCollector + TariffGateCollector |
| **W11** | Schema Ownership | Eloquent/DB::table() обращается только к таблицам своей PG-схемы; noImplicitQueryBuilderCall: true<sup>133</sup> | EloquentTableAccessCollector + Larastan 3.13 |
| **W12** | Cross-Module TX & RLS | 0 неразрешённых кросс-модульных TX (0 для вертикалей); 0 CREATE TABLE без ENABLE + FORCE RLS и InitPlan | CallEdge + RlsMigrationCollector |
| **S21** | Vendor Migrations | 0 путей vendor/axiomasoft/\* в Migrator::paths()<sup>134</sup> (все вендорные миграции адаптируются и публикуются в репозиторий) | VendorMigrationLeakTest |
| **V1..V8** | PostgreSQL 19 | Полный 8-пунктный аудит ролей, datacl, public.tenant_binding, ENABLE+FORCE RLS, InitPlan, db matrix, SECURITY DEFINER, security_invoker | tools/bin/db verify |

### 6.3. YAML-скелеты Deptrac 3.0 (layers.yaml и ацикличный modules-crm-core.yaml)

Синтаксис соответствует Deptrac 3.0 (layers, коллекторы directory, classLike, bool с must/must_not, нулевой skip_violations)<sup>135</sup>. Конфигурация modules-\<cell\>.yaml для вертикалей генерируется из architecture/manifests/modules.json с обязательной отдельной парой слоёв на каждую вертикаль (Vertical\_\<Name\>\_Internal), что физически запрещает зависимости между вертикалями<sup>137</sup>:

> YAML
>
> \# tools/deptrac/layers.yaml (Вертикальная Clean Architecture, Contracts -\> \[\], 0 baseline)\
> deptrac:\
> paths:\
> - ../../modules\
> exclude_files:\
> - '#.\*/tests/.\*#'\
> - '#.\*/database/.\*#'\
> analyser:\
> types:\
> - use\
> - class\
> - class_superglobal\
> - function_call\
> ignore_uncovered_internal_classes: true\
> layers:\
> - name: Contracts\
> collectors:\
> - type: directory\
> value: modules/\[^/\]+/\[^/\]+/src/Contracts/.\*\
> - name: Domain\
> collectors:\
> - type: directory\
> value: modules/\[^/\]+/\[^/\]+/src/Domain/.\*\
> - name: Application\
> collectors:\
> - type: directory\
> value: modules/\[^/\]+/\[^/\]+/src/Application/.\*\
> - name: Infrastructure\
> collectors:\
> - type: directory\
> value: modules/\[^/\]+/\[^/\]+/src/Infrastructure/.\*\
> - name: Presentation\
> collectors:\
> - type: directory\
> value: modules/\[^/\]+/\[^/\]+/src/Presentation/.\*\
> - name: ChassisKernel\
> collectors:\
> - type: classLike\
> value: ^FlexCrm\\Kernel\\.\*\
> - name: ChassisRuntimeWireOutbox\
> collectors:\
> - type: classLike\
> value: ^FlexCrm\\(Wire\|Outbox\|Runtime)\\.\*\
> - name: VendorDomainPackages\
> collectors:\
> - type: classLike\
> value: ^(AxiomaSoft\\(Tariffler\|AzGuard\|Vaulter\|Billium\|Commerz\|Chatom\|SocKit\|KnowKit\|AgenTools\|ControLLM\|Proxyma)\|Illuminate\\Database\\Eloquent)\\.\*\
> ruleset:\
> Contracts: \[\] \# Строже Edufy: чистые интерфейсы, readonly DTO на скалярах/встроенных типах, исключения; 0 утечек\
> Domain: \[Contracts, ChassisKernel\]\
> Application: \[Domain, Contracts, ChassisKernel\]\
> Infrastructure: \[Application, Domain, Contracts, ChassisKernel, ChassisRuntimeWireOutbox, VendorDomainPackages\]\
> Presentation: \[Application, Domain, Contracts, Infrastructure, ChassisKernel\]\
> skip_violations: {}
>
> YAML
>
> \# tools/deptrac/modules-crm-core.yaml (Ацикличный горизонтальный DAG для apps/crm-core)\
> deptrac:\
> paths:\
> - ../../modules/crm-core\
> - ../../modules/verticals\
> exclude_files:\
> - '#.\*/tests/.\*#'\
> layers:\
> - name: Org_Contracts\
> collectors: \[{ type: directory, value: modules/crm-core/Org/src/Contracts/.\* }\]\
> - name: Org_Internal\
> collectors:\
> - type: bool\
> must: \[{ type: directory, value: modules/crm-core/Org/src/.\* }\]\
> must_not: \[{ type: directory, value: modules/crm-core/Org/src/Contracts/.\* }\]\
> - name: Access_Contracts\
> collectors: \[{ type: directory, value: modules/crm-core/Access/src/Contracts/.\* }\]\
> - name: Access_Internal\
> collectors:\
> - type: bool\
> must: \[{ type: directory, value: modules/crm-core/Access/src/.\* }\]\
> must_not: \[{ type: directory, value: modules/crm-core/Access/src/Contracts/.\* }\]\
> - name: Crm_Contracts\
> collectors: \[{ type: directory, value: modules/crm-core/Crm/src/Contracts/.\* }\]\
> - name: Crm_Internal\
> collectors:\
> - type: bool\
> must: \[{ type: directory, value: modules/crm-core/Crm/src/.\* }\]\
> must_not: \[{ type: directory, value: modules/crm-core/Crm/src/Contracts/.\* }\]\
> - name: Tasks_Contracts\
> collectors: \[{ type: directory, value: modules/crm-core/Tasks/src/Contracts/.\* }\]\
> - name: Tasks_Internal\
> collectors:\
> - type: bool\
> must: \[{ type: directory, value: modules/crm-core/Tasks/src/.\* }\]\
> must_not: \[{ type: directory, value: modules/crm-core/Tasks/src/Contracts/.\* }\]\
> - name: Commerce_Contracts\
> collectors: \[{ type: directory, value: modules/crm-core/Commerce/src/Contracts/.\* }\]\
> - name: Commerce_Internal\
> collectors:\
> - type: bool\
> must: \[{ type: directory, value: modules/crm-core/Commerce/src/.\* }\]\
> must_not: \[{ type: directory, value: modules/crm-core/Commerce/src/Contracts/.\* }\]\
> - name: OfficeOps_Contracts\
> collectors: \[{ type: directory, value: modules/crm-core/OfficeOps/src/Contracts/.\* }\]\
> - name: OfficeOps_Internal\
> collectors:\
> - type: bool\
> must: \[{ type: directory, value: modules/crm-core/OfficeOps/src/.\* }\]\
> must_not: \[{ type: directory, value: modules/crm-core/OfficeOps/src/Contracts/.\* }\]\
> - name: VerticalHost_Contracts\
> collectors: \[{ type: directory, value: modules/crm-core/VerticalHost/src/Contracts/.\* }\]\
> - name: VerticalHost_Internal\
> collectors:\
> - type: bool\
> must: \[{ type: directory, value: modules/crm-core/VerticalHost/src/.\* }\]\
> must_not: \[{ type: directory, value: modules/crm-core/VerticalHost/src/Contracts/.\* }\]\
> \# Per-vertical слои генерируются автоматически из architecture/manifests/modules.json:\
> - name: Vertical_SampleA_Internal\
> collectors: \[{ type: directory, value: modules/verticals/SampleA/src/.\* }\]\
> - name: Vertical_SampleB_Internal\
> collectors: \[{ type: directory, value: modules/verticals/SampleB/src/.\* }\]\
> ruleset:\
> Org_Internal: \[Org_Contracts\]\
> Access_Internal: \[Access_Contracts, Org_Contracts\]\
> Crm_Internal: \[Crm_Contracts, Org_Contracts, Access_Contracts\]\
> Tasks_Internal: \[Tasks_Contracts, Org_Contracts, Access_Contracts, Crm_Contracts\]\
> Commerce_Internal: \[Commerce_Contracts, Org_Contracts, Access_Contracts, Crm_Contracts\]\
> OfficeOps_Internal: \[OfficeOps_Contracts, Org_Contracts, Access_Contracts, Crm_Contracts, Tasks_Contracts\]\
> VerticalHost_Internal: \[VerticalHost_Contracts, Org_Contracts, Access_Contracts, Crm_Contracts, Tasks_Contracts, Commerce_Contracts\]\
> Vertical_SampleA_Internal: \[VerticalHost_Contracts, Org_Contracts, Access_Contracts, Crm_Contracts, Tasks_Contracts, Commerce_Contracts\]\
> Vertical_SampleB_Internal: \[VerticalHost_Contracts, Org_Contracts, Access_Contracts, Crm_Contracts, Tasks_Contracts, Commerce_Contracts\]\
> skip_violations: {}

### 6.4. Структура Child-Process Acceptance Harness (tools/bin/flexcrm-acceptance.sh)

Харнес запускает каждый блок в отдельном дочернем процессе bash -euo pipefail, запрещает set +e и php -r 'assert(...)' (при zend.assertions = -1 в production/CI assert() вырезается компилятором и завершается с exit 0<sup>138</sup>), и верифицирует вывод contracts compat через jq -e:

> Bash
>
> \#!/usr/bin/env bash\
> set -euo pipefail\
> IFS=\$'\n\t'\
> \
> readonly SCRIPT_SELF="\$(cd "\$(dirname "\${BASH_SOURCE\[0\]}")" && pwd)/\$(basename "\${BASH_SOURCE\[0\]}")"\
> readonly EVIDENCE_DIR="\${EVIDENCE_DIR:?EVIDENCE_DIR must be set}"\
> readonly CANDIDATE_SHA="\${CANDIDATE_SHA:?CANDIDATE_SHA must be set}"\
> readonly BASE_CONTRACTS_DIR="\${BASE_CONTRACTS_DIR:?BASE_CONTRACTS_DIR must be set}"\
> \
> \# Самопроверка против маскировки сбоев и вырезаемого assert()\
> if grep -En '(set \\e\|php -r .\*assert\\)' "\$SCRIPT_SELF" \>/dev/null; then\
> echo "FATAL: forbidden pattern (set +e or php assert) in acceptance harness" \>&2\
> exit 98\
> fi\
> \
> run_block() {\
> local block_id="\$1"\
> case "\$block_id" in\
> B01_CONTRACTS_COMPAT)\
> local out_json="\${EVIDENCE_DIR}/contracts-compat.json"\
> ./tools/bin/contracts compat --base-dir "\$BASE_CONTRACTS_DIR" --format json \> "\$out_json"\
> jq -e '.status == "pass" and (.breaking_errors \| length) == 0 and .oasdiff_executed == true' "\$out_json" \>/dev/null\
> ;;\
> B02_PHP_RUNTIME_INVARIANTS)\
> php -d display_errors=stderr -r '\
> if (PHP_VERSION_ID \< 80600) { fwrite(STDERR, "PHP \< 8.6\n"); exit(1); }\
> if (!defined("Pdo\\Pgsql::ATTR_DISABLE_PREPARES")) { fwrite(STDERR, "Missing Pdo\\Pgsql::ATTR_DISABLE_PREPARES\n"); exit(1); }\
> '\
> ;;\
> B03_DB_VERIFY_ALL_TARGETS)\
> ./tools/bin/db verify --target=control --dsn="\$TEST_CP_DSN" --out="\${EVIDENCE_DIR}/v-control.json"\
> ./tools/bin/db verify --target=template --dsn="\$TEST_TPL_DSN" --out="\${EVIDENCE_DIR}/v-template.json"\
> ./tools/bin/db verify --target=account --dsn="\$TEST_ACC_DSN" --out="\${EVIDENCE_DIR}/v-account.json"\
> jq -e '.passed == true and (.failures \| length) == 0' \\\
> "\${EVIDENCE_DIR}/v-control.json" "\${EVIDENCE_DIR}/v-template.json" "\${EVIDENCE_DIR}/v-account.json" \>/dev/null\
> ;;\
> \*)\
> echo "FATAL: unknown acceptance block \$block_id" \>&2\
> exit 2\
> ;;\
> esac\
> }\
> \
> if \[\[ "\${1:-}" == "--run-block" \]\]; then\
> run_block "\${2:?missing block id}"\
> exit 0\
> fi\
> \
> BLOCKS=(B01_CONTRACTS_COMPAT B02_PHP_RUNTIME_INVARIANTS B03_DB_VERIFY_ALL_TARGETS)\
> for blk in "\${BLOCKS\[@\]}"; do\
> bash -euo pipefail "\$SCRIPT_SELF" --run-block "\$blk"\
> done

## 7. Hardened Docker, Sidecars, S3 Custody и Supply Chain (S10, S12, S16)

### 7.1. Калькуляция памяти и спецификация 19 контейнеров (compose.prod.yaml)

Память PHP-контейнеров задаётся детерминированной формулой ceil64(pm \* php_mem + 256M). Для sidecars учтены реальные профили потребления: по документации контейнерных сборок ClamAV 1.5+, clamd удерживает ~1.2 GiB сигнатур в покое с пиком ~2.4 GiB при конкурентной перезагрузке freshclam (требуется mem_limit: 3584M, disk-backed /tmp/scans и запрет монтирования поверх /etc/clamav, где ClamAV 1.5+ хранит сертификаты проверки подписей<sup>140</sup>); официальные Linux-бинарники Node \>= 26.13.1 динамически слинкованы с libatomic.so.1, поэтому пакет libatomic1 обязателен в 3 Node-sidecars и в office-files-worker со встроенным CLI @vaulter/editor-pro-docx<sup>142</sup>.

| **Сервис в compose.prod.yaml** | **Стек / Порт** | **Формула / Параметры** | **mem_limit** | **Сигнал остановки / Закалка** |
|----|----|----|----|----|
| control-plane-http | PHP 8.6 FPM | ceil64(8 × 128M + 256M) | 1280M | SIGQUIT, process_control_timeout=25s, read_only: true<sup>143</sup> |
| control-plane-worker | PHP 8.6 CLI | ceil64(2 × 256M + 256M) | 768M | SIGTERM, stop_grace_period: 35s, read_only: true |
| crm-core-http | PHP 8.6 FPM | ceil64(16 × 160M + 256M) | 2816M | SIGQUIT, read_only: true, opcache.file_cache_read_only=1<sup>145</sup> |
| crm-core-worker | PHP 8.6 CLI | ceil64(4 × 256M + 256M) | 1280M | SIGTERM, SafeTenantRuntime exit 75 respawn |
| office-files-http | PHP 8.6 FPM | ceil64(8 × 192M + 256M) | 1792M | SIGQUIT, S3-first stream / X-Accel-Redirect |
| office-files-worker | PHP 8.6 + Node 26 CLI | ceil64(4 × 384M + 256M) | 1792M | SIGTERM, **обязателен libatomic1** для @vaulter/editor-pro-docx<sup>142</sup> |
| comms-social-http | PHP 8.6 FPM | ceil64(12 × 128M + 256M) | 1792M | SIGQUIT, read_only: true |
| comms-social-worker | PHP 8.6 CLI | ceil64(4 × 192M + 256M) | 1024M | SIGTERM, read_only: true |
| ai-gateway-http | PHP 8.6 FPM | ceil64(12 × 192M + 256M) | 2560M | SIGQUIT, Streamable HTTP MCP |
| ai-gateway-worker | PHP 8.6 CLI | ceil64(4 × 256M + 256M) | 1280M | SIGTERM, Proxyma egress ACL |
| vaulter-collab-hub | Node \>=26.13.1 (:1234) | libatomic1, non-root | 512M | SIGTERM, read_only: true, cap_drop: \[ALL\] |
| vaulter-sheets-runtime | Node \>=26.13.1 (:3100) | libatomic1, non-root | 1024M | SIGTERM, read_only: true, cap_drop: \[ALL\] |
| vaulter-sheets-realtime | Node \>=26.13.1 (:3101) | libatomic1, non-root | 512M | SIGTERM, read_only: true, cap_drop: \[ALL\] |
| agent-hub | Rust sidecar | static binary, distroless | 256M | SIGTERM, read_only: true, cap_drop: \[ALL\] |
| knowkit-docling | Python 3.12 | disk-backed /tmp/docling | 2048M | SIGTERM, read_only: true, cap_drop: \[ALL\] |
| clamav | ClamAV \>=1.5.5 | 1.2G steady / 2.4G reload peak<sup>141</sup> | 3584M | SIGTERM, volume /var/lib/clamav-data, не монтировать /etc/clamav |
| reverb | Laravel Reverb WS | REVERB_SCALING_ENABLED=true, ext-uv<sup>146</sup> | 512M | SIGTERM, ulimit nofile: 65536, read_only: true |
| redis | Redis 7 | --appendonly yes --appendfsync everysec --maxmemory-policy noeviction | 1024M | SIGTERM, read_only: true, volume /data |
| postgres | pgvector/pgvector:0.8.7-pg19-bookworm | Mount /var/lib/postgresql, PGDATA=/var/lib/postgresql/19/docker<sup>148</sup> | 4096M | SIGINT (fast shutdown), SCRAM-SHA-256, log_lock_waits=on |
| **ИТОГО Single-Node Baseline** | **19 контейнеров** | **16.00 GiB PHP (16 384M) + 13.25 GiB Sidecars/Infra (13 568M)** | **29.25 GiB** | **Помещается на узел 32–64 GiB с резервом ОС** |

### 7.2. Базовый YAML-шаблон compose.prod.yaml (S10)

> YAML
>
> \# docker/compose.prod.yaml (нормативный фрагмент S10 для PHP-клеток, ClamAV и PG 19)\
> x-hardened-common: &hardened_common\
> read_only: true\
> cap_drop: \[ALL\]\
> security_opt: \["no-new-privileges:true"\]\
> restart: unless-stopped\
> \
> services:\
> crm-core-http:\
> \<\<: \*hardened_common\
> image: "$`REGISTRY/flexcrm - crm - core@`${CRM_CORE_DIGEST}"\
> stop_signal: SIGQUIT\
> stop_grace_period: 30s\
> mem_limit: 2816m\
> environment:\
> TRUSTED_PROXY: "local"\
> OPCACHE_FILE_CACHE_READ_ONLY: "1"\
> volumes:\
> - type: bind\
> source: /etc/flexcrm/secrets/crm-core\
> target: /run/secrets/crm-core\
> read_only: true \# строго dir-mount для атомарной ротации по inode\
> - type: volume\
> source: crm_core_storage\
> target: /var/www/storage\
> volume:\
> nocopy: true \# инициализация строго через flock init-storage.php\
> tmpfs:\
> - /tmp:size=128m,mode=1777\
> - /run/php:size=16m,mode=0755\
> \
> clamav:\
> \<\<: \*hardened_common\
> image: "$`REGISTRY/flexcrm - clamav@`${CLAMAV_DIGEST}" \# ClamAV \>= 1.5.5\
> stop_signal: SIGTERM\
> mem_limit: 3584m\
> volumes:\
> - clamav_db:/var/lib/clamav-data\
> - clamav_scans:/tmp/scans \# disk-backed, не tmpfs (экономия RAM при 2.4G reload peak)\
> tmpfs:\
> - /var/run/clamav:size=10m,mode=0755\
> - /var/log/clamav:size=50m,mode=0755\
> \
> postgres:\
> image: "pgvector/pgvector:0.8.7-pg19-bookworm@\${PG19_DIGEST}"\
> stop_signal: SIGINT\
> mem_limit: 4096m\
> environment:\
> PGDATA: "/var/lib/postgresql/19/docker"\
> volumes:\
> - pg19_data:/var/lib/postgresql \# строго /var/lib/postgresql для PG 18+/19

Во всех PHP-образах на этапе сборки выполняется прогрев opcache.file_cache с параметрами opcache.file_cache_read_only=1, opcache.validate_timestamps=0, opcache.file_cache_consistency_checks=0<sup>145</sup>, а стартовый init-storage.php проверяет возвращаемое значение flock() (обязательно под \#\[\NoDiscard\] в PHP 8.5+<sup>87</sup>). Секреты монтируются строго каталогом /run/secrets/\<cell\>:ro (single-file bind mount «прикипает» к старому inode при ротации через rename() на хосте), а SecretStore перечитывает файл при смене stat()\['ino'\]<sup>151</sup>.

### 7.3. S3-First Custody (S12) и Supply Chain SBOM + SLSA v1 (S16)

**Архитектурное решение ADR-STORAGE-01 (Zero-AGPL S3 Conditional Custody & Nginx Private Streaming)**

**Вход.** Загрузка, хранение и скачивание файлов в apps/office-files (Vaulter\*).

**Инвариант.** Запись блоба выполняется до коммита метаданных в files.\* через ConditionalFileWrite::putIfAbsent() с заголовком If-None-Match: "\*"<sup>153</sup>. Из Zero-AGPL self-hosted бэкендов **исключаются** MinIO (AGPL, community edition archived<sup>153</sup>) и Garage v2.1.0 (провалил конкурентный CAS-тест: 3–8 из 8 гонщиков прошли из-за TOCTOU<sup>154</sup>). Приоритетными self-hosted бэкендами выступают **SeaweedFS (Apache-2.0)** и **Ceph RGW (LGPL)** благодаря зрелой истории эксплуатации<sup>153</sup>; **RustFS GA** (Apache-2.0, вышел 16 сентября 2026<sup>153</sup> и прошёл HA CAS soak в Caliban<sup>154</sup>, однако ранний аудит alpha-версий выявлял дефекты кодирования ETag и падения под 512 потоками<sup>155</sup>) допускается только после успешного прохождения живого теста совместимости. Выдача файлов требует онлайн-проверки AzGuard на каждый запрос и отдаётся через StreamedResponse либо Nginx location ^~ /\_internal_files/ { internal; add_header Cache-Control "private, no-store" always; }<sup>156</sup>. Сборщик мусора соблюдает GC_retention_hours \> PITR_window_hours + 48h (при PITR 168h минимальный retention \>= 216h).

**Отказ.** Конфликт ключа возвращает 412 Precondition Failed без перезаписи существующего объекта; отсутствие internal; или Cache-Control: private, no-store валит NginxHardeningTest.

**Гейт верификации.** S3ConditionalWriteProbeTest (8 параллельных PUT If-None-Match: \* на один ключ → ровно 1 200 OK и 7 412 Precondition Failed + валидация двойных кавычек ETag), S3GcRetentionMathTest и InternalFilesHeaderTest.

**Архитектурное решение ADR-SUPPLY-01 (BuildKit OCI SPDX SBOM + SLSA v1 + Receipt Binding)**

**Вход.** Сборка prod-образов на шаге 12 tools/bin/gate и допуск релиза tools/bin/release-admit в Phase 10.

**Инвариант.** Сборка выполняется командой docker buildx build --sbom=true --provenance=mode=max,version=v1 --output type=oci,dest=./artifacts/\<cell\>.oci.tar (или --push в реестр)<sup>159</sup>. Использование --load запрещено линтером CI, так как на классическом docker driver оно либо падает, либо отбрасывает attestation-манифесты<sup>159</sup>. Скрипт tools/bin/verify-oci-attestations.sh проверяет index.json внутри .oci.tar (или docker buildx imagetools inspect) через jq -e на наличие обоих привязанных к subject-дайджесту манифестов vnd.docker.reference.type == "attestation-manifest": predicateType == "https://spdx.dev/Document" и predicateType == "https://slsa.dev/provenance/v1"<sup>160</sup>. Утилита tools/bin/release-admit автоматически выводит binding_mode (live\|double\|mixed\|unavailable) из телеметрии тестов (ручное переопределение запрещено) и формирует receipt_binding — SHA-256 связку CANDIDATE_SHA, OCI-дайджестов всех образов и хешей evidence/\*.json.

**Отказ.** При binding_mode !== 'live', отсутствии SPDX SBOM/SLSA v1 или расхождении дайджестов release-admit завершается с кодом 1 и блокирует релиз.

**Гейт верификации.** Шаг 12 tools/bin/gate и негативный тест ReleaseAdmitTamperTest (подмена байта в evidence/T01.json или binding_mode = mixed отклоняется).

## 8. Прогрессивный AI-контекст (L0–L3) и 4 новых PHPStan 2.3 AST-Facts Collector

Для устранения Context Rot<sup>59</sup> и 1.94 MB context packs из FLEX-2 вводится одноуровневая маршрутизация с жёсткими бюджетами размера и задержки<sup>60</sup>:

1.  **L0 (AGENTS.md, \<= 2 KB):** карта каталогов, 1-строчные инварианты S00..S18 и команды ctx locate, ctx slice, tools/bin/gate.

2.  **L1 (tools/bin/ctx locate \<symbol\|route\|table\|module\>, 1–2.5 KB, \< 40 ms):** точный индекс по architecture/generated/ast-facts/\<cell\>.json и service.json.

3.  **L2 (tools/bin/ctx slice \<Module\> --compact, жёсткий потолок 5–12 KB, \< 150 ms):** детерминированный срез, ранжированный по 5 уровням достоверности evidence_tier: (1) tier1_ast_fact — проверенные PHPStan 2.3 AST-факты модуля, (2) tier2_contract_schema — сигнатуры Contracts/\*.php и связанные пути OpenAPI/AsyncAPI/JSON Schema, (3) tier3_manifest_policy — service.json, правила Deptrac и in-tx-allowlist, (4) tier4_test_invariant — обязательные тесты и fault-IDs F01..F15, (5) tier5_doc_adr — сжатые ссылки ADR (усекаются первыми при достижении потолка 12 288 байт).

4.  **L3 (Точечные Reads):** прямое чтение файлов из §1 карточки PX.Y или результатов L1/L2.

### 8.1. Контракты 4 новых PHPStan 2.3 Collectors (к 5 базовым Edufy)

Все 9 коллекторов реализуют PHPStan\Collectors\Collector\<TNode, TValue\> (возвращают строго массивы/скаляры для IPC-передачи между воркерами и кэша), тегируются phpstan.collector в tools/phpstan/ast-facts.neon и агрегируются правилом ExportAstFactsRule на CollectedDataNode с выводом JSON через AstFactsErrorFormatter<sup>166</sup>. При наличии реальных ошибок анализа или нарушений W9..W12 форматтер переключается на TableErrorFormatter и завершается с кодом 1, не записывая повреждённый JSON<sup>166</sup>.

| **Новый Collector (сверх 5 базовых Edufy)** | **getNodeType()** | **Собираемый факт (TValue)** | **Fail-Closed правило (CollectedDataNode)** |
|----|----|----|----|
| **6. McpToolBindingCollector** | Node\Stmt\Class\_ / Node\Expr\MethodCall (knowkit/mcp-bridge) | \['tool' =\> string, 'class' =\> string, 'input_dto' =\> string, 'forbidden_params' =\> list\<string\>, 'line' =\> int\] | Отказ (W9), если любой входной параметр или рекурсивно извлечённое свойство input_dto матчит /^(tenant\|account\|company\|actor\|active\_?role)\_?id\$/i — блокирует MCP confused-deputy spoofing<sup>168</sup> |
| **7. TariffGateCollector** | Node\Stmt\ClassMethod + Node\Expr\MethodCall (#\[RequiresEntitlement\], TariffGatePort) | \['operation' =\> string, 'layer' =\> string, 'keys' =\> list\<string\>, 'line' =\> int\] | Отказ (W10), если операция с billable: true в contracts/ не привязана к ключу Tariffler или ссылается на несуществующий ключ реестра |
| **8. AzGuardPermissionCollector** | Node\Stmt\ClassMethod + Node\Expr\MethodCall (#\[RequiresPermission\], AzGuardPort::authorize) | \['operation' =\> string, 'permission' =\> string, 'uses_active_role' =\> bool, 'inside_tx_closure' =\> bool, 'line' =\> int\] | Отказ (W10), если мутирующий REST/Wire/MCP хендлер лишён AzGuard (без \#\[PublicEndpoint\]/#\[SystemInternalOnly\]) ИЛИ inside_tx_closure === true (статическая блокировка authority_transaction) |
| **9. RlsMigrationCollector** | Node\Stmt\Class\_ в \*/database/migrations/\*.php | \['migration' =\> string, 'created_tables' =\> list\<string\>, 'rls_enabled' =\> list\<string\>, 'rls_forced' =\> list\<string\>, 'has_initplan_policy' =\> list\<string\>, 'line' =\> int\] | Отказ (W12), если созданная тенант-таблица отсутствует в rls_enabled или rls_forced (кроме allowlist Billium и public.tenant_binding), либо политика не содержит (SELECT ... current_setting |

> PHP
>
> // tools/phpstan/src/Collectors/McpToolBindingCollector.php (PHPStan 2.3)\
> declare(strict_types=1);\
> \
> namespace FlexCrm\Tools\PhpStan\Collectors;\
> \
> use PhpParser\Node;\
> use PhpParser\Node\Stmt\Class\_;\
> use PHPStan\Analyser\Scope;\
> use PHPStan\Collectors\Collector;\
> \
> /\*\*\
> \* @implements Collector\<Class\_, array{\
> \* tool: string, class: string, input_dto: string,\
> \* forbidden_params: list\<string\>, line: int\
> \* }\>\
> \*/\
> final readonly class McpToolBindingCollector implements Collector\
> {\
> private const string FORBIDDEN_PATTERN = '/^(tenant\|account\|company\|actor\|active\_?role)\_?id\$/i';\
> \
> public function getNodeType(): string\
> {\
> return Class\_::class;\
> }\
> \
> public function processNode(Node \$node, Scope \$scope): ?array\
> {\
> if (\$node-\>namespacedName === null) {\
> return null;\
> }\
> \$attr = \$this-\>findMcpToolAttribute(\$node);\
> if (\$attr === null) {\
> return null;\
> }\
> \$forbidden = \[\];\
> foreach (\$this-\>extractDtoPropertyNames(\$attr-\>inputDtoClass, \$scope) as \$prop) {\
> if (preg_match(self::FORBIDDEN_PATTERN, \$prop) === 1) {\
> \$forbidden\[\] = \$prop;\
> }\
> }\
> return \[\
> 'tool' =\> \$attr-\>toolName,\
> 'class' =\> \$node-\>namespacedName-\>toString(),\
> 'input_dto' =\> \$attr-\>inputDtoClass,\
> 'forbidden_params' =\> \$forbidden,\
> 'line' =\> \$node-\>getStartLine(),\
> \];\
> }\
> }
>
> Фрагмент кода
>
> \# tools/phpstan/ast-facts.neon\
> parameters:\
> customRulesetUsed: true\
> errorFormat: astFactsJson\
> noImplicitQueryBuilderCall: true\
> \
> rules:\
> - FlexCrm\Tools\PhpStan\Rules\ExportAstFactsRule\
> \
> services:\
> - class: FlexCrm\Tools\PhpStan\Collectors\WireHandlerBindingCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\ContainerPortBindingCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\EloquentTableAccessCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\CallEdgeCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\CapabilityUseCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\McpToolBindingCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\TariffGateCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\AzGuardPermissionCollector\
> tags: \[phpstan.collector\]\
> - class: FlexCrm\Tools\PhpStan\Collectors\RlsMigrationCollector\
> tags: \[phpstan.collector\]\
> errorFormatter.astFactsJson:\
> class: FlexCrm\Tools\PhpStan\Formatter\AstFactsErrorFormatter

### 8.2. Формат architecture/generated/ast-facts/\<cell\>.json и проверка свежести \< 15 ms

> JSON
>
> {\
> "schema_version": "flexcrm.ast-facts.v2",\
> "cell": "crm-core",\
> "source_tree_sha256": "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855",\
> "generated_at_sha": "7c9e6679742540de944be07fc1f90ae7",\
> "facts": {\
> "wire_handlers": \[\],\
> "container_ports": \[\],\
> "eloquent_tables": \[\],\
> "call_edges": \[\],\
> "capabilities": \[\],\
> "mcp_tools": \[\],\
> "tariff_gates": \[\],\
> "azguard_permissions": \[\],\
> "rls_migrations": \[\]\
> }\
> }

Проверка свежести на шаге 1 tools/bin/gate (\< 15 ms) вычисляет SHA-256 от отсортированного списка (relative_path, git_blob_sha) из git ls-tree -r HEAD apps/\<cell\> modules/\<cell\> (с наложением git hash-object для незакоммиченных правок) и сравнивает его с source_tree_sha256. При расхождении impact откатывается в --mode=full, а ctx slice требует пересборки фактов.

## 9. Отказоустойчивый протокол роя ИИ-агентов (executor != reviewer)

**Архитектурное решение ADR-SWARM-01 (Hardened Multi-Agent Execution Protocol)**

**Вход.** Машиночитаемый DAG карточек execution.json (PX.Y в 6-секционном формате §1..§6) при parallel = 1 внутри монорепозитория flexcrm (исключает гонки общих worktree, зафиксированные в инциденте Claude Code \#88950<sup>63</sup>).

**Инвариант (нейтрализация 6 режимов отказа ИИ-роёв).**

1.  **Подавление false-positive циклов:** находки параллельных ревью-линз (Security/RLS, Concurrency/Data, Architecture/Contracts) уровня Blocker/Major до возврата Исполнителю поступают в независимый **Adversarial Verifier** (:ro), обязанный попытаться опровергнуть замечание по первичным файлам на CANDIDATE_SHA и выдать {finding_id, isReal: true\|false, proof_file, proof_line}. Ложные срабатывания отбрасываются; для каждой линзы отслеживается скользящий FP-rate с порогом Google Tricorder \< 10%<sup>66</sup>. Лимит правок: \<= 2 раунда на Linear Executor → автоэскалация на Senior Executor со сменой модельного семейства ревьюера (против self-preference bias<sup>59</sup>) → D6 Hard Stop при неустранённом Blocker.

2.  **Устранение тест-театральности:** Supervisor-Orchestrator самостоятельно исполняет tools/bin/gate и flexcrm-acceptance.sh на CANDIDATE_SHA. Валидатор evidence/TXX.json (S00) отклоняет прогон при skipped \> 0, assertions == 0, binding_mode !== 'live', замене PG/RLS моками или ослаблении существующих ассертов.

3.  **Неизменяемость CANDIDATE_SHA:** префлайт фиксирует BASE_SHA всех репозиториев; все квитанции гейтов и ревью криптографически привязаны к CANDIDATE_SHA. Запрещены git commit --amend и rebase; слияние идёт строго через git merge --ff-only "\$CANDIDATE_SHA".

4.  **Ядровая :ro-изоляция ревьюера:** Supervisor собирает чистый снимок git archive "$`CANDIDATE_{S}HA"без.git(исключаядоступкhooks/reflog/секретам),снимаетpre_{t}ree_{s}ha256изапускаетревьюеравLinuxbwrap(илиDocker - - read - only - - cap - drop = ALL - v"`$ARCHIVE_DIR:/workspace:ro" на macOS/хостах с ограничениями Ubuntu 24.04 AppArmor userns<sup>169</sup>), затем проверяет post_tree_sha256 === pre_tree_sha256. При оборачивании локальных команд инспекции используется --unshare-all (полный отрыв сети<sup>69</sup>); если внутри bwrap запускается сам агентский CLI, которому нужен HTTPS к LLM API через egress-прокси, явно добавляется --share-net --ro-bind /etc/resolv.conf /etc/resolv.conf при сохранении read-only корня и /workspace<sup>170</sup>:\
    Bash\
    \# tools/bin/run-ro-reviewer.sh\
    set -euo pipefail\
    ARCHIVE_DIR="\$(mktemp -d /tmp/flexcrm-ro-review.XXXXXX)"\
    trap 'rm -rf "\$ARCHIVE_DIR"' EXIT\
    git archive --format=tar "\$CANDIDATE_SHA" \| tar -xf - -C "\$ARCHIVE_DIR"\
    PRE_HASH="\$(find "\$ARCHIVE_DIR" -type f -print0 \| sort -z \| xargs -0 sha256sum \| sha256sum \| awk '{print \$1}')"\
    NET_FLAGS=(--unshare-all)\
    if \[\[ "\${REVIEWER_NEEDS_API_EGRESS:-0}" == "1" \]\]; then\
    NET_FLAGS=(--unshare-all --share-net --ro-bind /etc/resolv.conf /etc/resolv.conf)\
    fi\
    bwrap \\\
    "\${NET_FLAGS\[@\]}" --die-with-parent --new-session \\\
    --ro-bind /usr /usr --ro-bind /lib /lib --ro-bind-try /lib64 /lib64 \\\
    --ro-bind /bin /bin --ro-bind /etc/ssl /etc/ssl \\\
    --ro-bind "\$ARCHIVE_DIR" /workspace \\\
    --tmpfs /tmp --proc /proc --dev /dev \\\
    --chdir /workspace \\\
    -- "\$@"\
    POST_HASH="\$(find "\$ARCHIVE_DIR" -type f -print0 \| sort -z \| xargs -0 sha256sum \| sha256sum \| awk '{print \$1}')"\
    test "\$PRE_HASH" = "\$POST_HASH"

5.  **Контроль Write Set и 5-осевой Aspect-Slice:** до ревью Supervisor проверяет git diff --name-only "$`BASE_{S}HA..`$CANDIDATE_SHA" против §2 Exact Write Set (Create/Modify/DO NOT TOUCH); любое лишнее касание вызывает немедленный REJECT. Перед заморозкой фазы выполняется 5-осевой Aspect-Slice: (1) Tenant/RLS/Plane Isolation, (2) Wire/Idempotency/Contracts (oasdiff), (3) Outbox/Concurrency/Crash-Recovery, (4) AzGuard/Tariffler/MCP Boundary, (5) Docker/S3/SBOM/Observability.

6.  **Контроль качества закрытия фазы и релиза:** после последней карточки фазы запускается независимый **Phase GREEN Auditor** в чистом контексте (полный tools/bin/gate --mode=full, аудит всех evidence/TXX.json, поиск no-op и дрейфа скоупа). Релизный гейт Phase 10 требует **Double Review** (2 независимых ревьюера разных модельных семейств, 0 single-signer waivers).

**Отказ.** Срабатывание любого из 5 триггеров **D6 Hard Stop** — (a) несогласованные правки в tenant-isolation/money/load-bearing arch, (b) неустранённый Blocker после 2 раундов, (c) вердикт RED от Phase GREEN Auditor, (d) отсутствие owner_gate на критической смене контракта, (e) исчерпание бюджета карточки — переводит gitignored PROGRESS.md в HALTED_FOR_HUMAN с дампом CANDIDATE_SHA. Supervisor никогда не правит продакшен-код руками.

**Гейт верификации.** SwarmProtocolSelfTest проверяет отказ записи внутри bwrap --ro-bind, отказ на файле вне §2 Write Set, аннулирование квитанции после git commit --amend и отказ валидатора evidence при skipped = 1.

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant Sup as "Supervisor-Orchestrator"\
> participant Exec as "Executor (Linear / Senior)"\
> participant Gate as "tools/bin/gate + Acceptance"\
> participant RO as "OS Sandbox (bwrap :ro, git archive)"\
> participant Lens as "Parallel Reviewers (3 Lenses)"\
> participant Adv as "Adversarial Verifier (:ro)"\
> participant Green as "Phase GREEN Auditor (Clean Context)"\
> \
> Sup-\>\>Sup: Preflight: pin BASE_SHA, validate Write Set & DAG\
> Sup-\>\>Exec: Dispatch Card PX.Y + L2 ctx slice 5-12KB\
> Exec--\>\>Sup: Submit immutable CANDIDATE_SHA without amend\
> Sup-\>\>Sup: Mechanical Write-Set Diff Gate BASE..CANDIDATE\
> Sup-\>\>Gate: Run 12-step gate + child-process acceptance on CANDIDATE_SHA\
> alt Gate RED or Write-Set Violation\
> Gate--\>\>Sup: FAIL + evidence/TXX.json\
> Sup-\>\>Exec: Reject and retry up to 2 rounds else escalate Senior or D6 Stop\
> else Gate GREEN\
> Gate--\>\>Sup: PASS + verified evidence skipped=0 binding=live\
> Sup-\>\>RO: git archive CANDIDATE_SHA without .git + pre_tree_sha256\
> Sup-\>\>Lens: Launch Parallel Lenses inside bwrap --ro-bind\
> Lens--\>\>Sup: Structured Findings Blocker / Major / Minor\
> Sup-\>\>RO: Assert post_tree_sha256 == pre_tree_sha256\
> alt Has Blocker or Major Findings\
> Sup-\>\>Adv: Verify each Blocker/Major against primary files :ro\
> Adv--\>\>Sup: Verdict isReal true or false + FP-rate telemetry\
> alt Any isReal == true\
> Sup-\>\>Exec: Fix Round \<= 2 then Senior + Swap Reviewer else D6 Stop\
> else All False Positives filtered\
> Sup-\>\>Sup: git merge --ff-only CANDIDATE_SHA parallel=1\
> end\
> else Zero Blockers or Majors\
> Sup-\>\>Sup: git merge --ff-only CANDIDATE_SHA parallel=1\
> end\
> end\
> Note over Sup,Green: End of Phase: 5-Axis Aspect-Slice + Clean-Context Audit\
> Sup-\>\>Green: Audit closed Phase gate --mode=full + evidence + Double Review on P10\
> alt Auditor RED\
> Green--\>\>Sup: RED -\> D6 Hard Stop HALTED_FOR_HUMAN\
> else Auditor GREEN\
> Green--\>\>Sup: GREEN -\> Phase Frozen & Admitted\
> end

## 10. Сводная Trade-off Matrix (4 архитектурные оси)

| **Архитектурная ось** | **Вариант 1** | **Вариант 2** | **Вариант 3** | **Вариант 4** | **Выбор и инженерное обоснование** |
|----|----|----|----|----|----|
| **1. Multi-DB Outbox Fan-Out (N = 10..5 000 БД)** | **Redis Dirty-Set (ZSET) + пул stateless воркеров:** сложность O(active), но чистый Redis без sweep теряет сигналы при рестарте | **Шардированные пулы по cluster_id/shard:** ограничивает blast radius, но без dirty-hint требует polling N БД (до 20 000 QPS при N=5 000) | **DB::afterCommit hint в Redis 7 ZMPOP + редкий Sweep (300s):** сочетает O(active) (p95 \< 500 ms) и 100% durability из PostgreSQL | **Debezium CDC / NATS JetStream:** CDC невозможен на 5 000 БД (5 000 replication slots<sup>43</sup>); JetStream избыточен до 200–500 eps | **ВЫБОР: Гибрид (1+2+3) + шов (4).** Шардированные stateless воркеры (SafeTenantRuntime) читают Redis 7 ZMPOP (ZADD NX в DB::afterCommit) с резервным 300s sweeper (16.7 QPS на 5 000 БД) и quarantine ZSET. Шов EventPublisher → NATS JetStream включается строго по триггеру \> 200–500 eps. |
| **2. PG 19 роли на N выделенных БД** | **Фиксированные кластерные роли (25 ролей: 4×5 клеток + 4 integration + 1 provisioner):** константный pg_authid, 0 churn при провижининге, 100% изоляция схем через REVOKE PUBLIC + datacl | **Per-DB роли (20 000–80 000 ролей при N=5 000):** взрыв pg_authid, десятки тысяч SCRAM-записей и (user,db) пулов в PgBouncer<sup>55</sup> | **Гибрид (кластерный runtime + per-DB owner):** 5 020+ ролей, ломает быстрое клонирование шаблона (требует REASSIGN OWNED на всех объектах) | — | **ВЫБОР: Вариант 1 (25 фиксированных кластерных ролей).** Нативно работает с CREATE DATABASE ... TEMPLATE, переносимыми ALTER ROLE SET<sup>11</sup>, PgBouncer max_user_connections<sup>55</sup> и 1-roundtrip проверкой public.tenant_binding. |
| **3. Кросс-модульная TX-сцепка в apps/crm-core** | **Свободные общие DB::transaction():** быстро на старте, но создаёт скрытую сцепку и блокирует вынос модуля/вертикали | **Абсолютный запрет синхронных вызовов (100% async Outbox):** усложняет редкие атомарные пары (MeetingPairService) | **Zero-Shared-TX по умолчанию + LocalPortTransactionGuard (S04) + узкий allowlist \#\[InTransactionPort\] (0 для вертикалей)** | — | **ВЫБОР: Вариант 3.** Сохраняет 1-строчную замену DI LocalPort → WireClientAdapter для 95%+ операций и 100% вертикалей, статически блокируя несанкционированные TX через PHPStan W12 и рантайм-guard. |
| **4. TestResourceGuard при CREATE DATABASE ... TEMPLATE** | **Опора на наследование COMMENT ON DATABASE от шаблона:** не работает в PG (pg_shdescription не копируется<sup>11</sup>) → ложные сбои или отключение защиты | **Маркер только внутри таблицы БД:** не защищает кластерный DROP DATABASE и опасен при копировании dev-БД | **3-слойная защита:** 127.0.0.1:1 на unit + regex flexcrm_test\_{8hex}\_\* + явный post-clone COMMENT ON DATABASE (pg_shdescription) + test-reaper | — | **ВЫБОР: Вариант 3.** Учитывает реальную механику pg_shdescription PG 19, защищает Control Plane DB, Golden Template DB и каждую динамическую acc_test\_\* БД, исключая повтор постмортема FLEX-2 P11.2. |

## 11. Failure-Mode Checklist (24 детерминированных режима отказа)

| **ID** | **Контур** | **Failure Mode** | **Ущерб** | **Детерминированная контрмера** | **Блокирующий тест / гейт** |
|----|----|----|----|----|----|
| **FM-01** | Outbox / Multi-DB | Starvation малых аккаунтов при всплеске 10k событий у шумного тенанта | Задержки и таймауты доставки у N-1 аккаунтов | ZADD NX (не сдвигает чужой score), ZMPOP fair quantum (MAX_BATCH=50, MAX_SLICE_MS=1500), возврат хвоста в конец очереди | F09 (OutboxFairnessStarvationTest) |
| **FM-02** | Outbox / Runtime | Битая БД acc_42 или RuntimePoisoned в SafeTenantRuntime вешает воркер | Остановка доставки событий и утечка контекста между аккаунтами | Перевод acc_42 в quarantine ZSET с Equal Jitter \[B/2, B\] до 300s; при сбое ConnectionHygiene::resetAll() немедленный exit(75) и рестарт воркера | F08 (PoisonTenantWorkerIsolationTest) |
| **FM-03** | Outbox / Redis | Потеря non-blocking DB::afterCommit wake-up hint при рестарте Redis | Зависание неопубликованных событий в acc\_\<hex\> | Redis лишь ускоритель; ReconciliationSweeper обходит флот каждые 300s и дозагружает отстающие БД (created_at \< now()-30s) | F07 (RedisOutageSweepRecoveryTest) |
| **FM-04** | Outbox / CDC | Попытка подключить Debezium logical replication slots к N=5 000 БД | Исчерпание max_wal_senders/max_replication_slots, переполнение диска WAL<sup>41</sup> | Запрет per-DB replication slots; Hybrid Dirty-Set + чистый шов EventPublisher → NATS JetStream при \>200–500 eps | static-arch + ADR-OUTBOX-01 |
| **FM-05** | Wire / Security | Спуфинг заголовков или replay запроса к пересозданному аккаунту (устаревший incarnation) | Кросс-аккаунтный доступ или повтор мутации в новой инкарнации БД | Подпись FlexCrm-Context HMAC-SHA256 (kid + hash_equals), окно \<= 30s, проверка (account_id, incarnation) по public.tenant_binding | StaleIncarnationReplayTest + F01 |
| **FM-06** | Wire / Authz | Вызов AzGuard внутри revalidateCommand() под открытой TX (authority_transaction) | Удержание замков при чтении прав, deadlock, нарушение контракта AzGuard | AzGuard строго в prepareCommand() при transactionLevel=0; в TX только монотонный policy_epoch fence (PolicyEpochDriftException → 1 retry вне TX) | WireKernelEpochDriftTest + AzGuardPermissionCollector |
| **FM-07** | Wire / JCS | Подмена payload через дублирующиеся ключи JSON ({"amount":1,"amount":999}) | Обход идемпотентности и расхождение хеша с json_decode() | Строгий потоковый RFC 8785 (JCS) лексер, отвергающий дубли ключей (400), UTF-16BE сортировка<sup>82</sup> | JcsDuplicateKeyRejectionTest |
| **FM-08** | Wire / Concurrency | Гонка двух параллельных запросов с одним Idempotency-Key в flexcrm_control или acc\_\<hex\> | Дублирование мутации или блокирующее ожидание | Неблокирующий pg_try_advisory_xact_lock(hashtextextended(..., 6051)) → 409 command_in_progress, Retry-After: 1, 0 записей в \*\_wire_commands; в Plane 1 ключ включает account_id | WireConcurrencyIdempotencyTest + F02 |
| **FM-09** | PG 19 / TX | Вызов SET TRANSACTION ISOLATION LEVEL после SELECT set_config(...) | Падение транзакции с SQLSTATE 25001<sup>95</sup> | TenantSqlTransaction гарантированно исполняет SET TRANSACTION ISOLATION LEVEL первым оператором, затем CTE tenant_binding + set_config | TenantTxIsolationOrderTest |
| **FM-10** | PG 19 / Template | CREATE DATABASE ... TEMPLATE не копирует datacl (REVOKE PUBLIC) и ALTER DATABASE SET<sup>11</sup> | Новая acc\_\<hex\> открыта на CONNECT для PUBLIC/cp_runtime и теряет таймауты | Таймауты заданы на ролях (ALTER ROLE SET); провижинер явно исполняет REVOKE ALL ON DATABASE ... FROM PUBLIC + адресный GRANT CONNECT | V1 + V2 + V6 (db verify --target=account) |
| **FM-11** | PG 19 / RLS | Обычный VIEW поверх RLS-таблицы обходит ENABLE + FORCE RLS<sup>13</sup> | Утечка строк всех компаний холдинга через сводное представление | Все VIEW создаются с WITH (security_invoker = true); запрет неавторизованных MATERIALIZED VIEW | V8 (pg_class.reloptions audit) |
| **FM-12** | PG 19 / RLS | Построчный вызов current_setting() в RLS без InitPlan и ведущего company_id в индексе | Деградация запросов на порядок (в бенчмарке epsoldev 12.9s vs 0.31s на 100k строк<sup>13</sup>) | Скалярный подзапрос (SELECT NULLIF(pg_catalog.current_setting(...), '')::uuid) + ведущий company_id в PK/индексах | V5 + RlsMigrationCollector + RlsInitPlanExplainTest |
| **FM-13** | PG 19 / Security | SECURITY DEFINER функция без закреплённого search_path = \<schema\>, pg_temp | Перехват объектов через pg_temp и эскалация привилегий<sup>73</sup> | Явный SET search_path = \<schema\>, pg_catalog, pg_temp в определении функции + REVOKE EXECUTE FROM PUBLIC | V7 (array_to_json(p.proconfig)) |
| **FM-14** | Testing / Guard | Ненаследование COMMENT ON DATABASE (pg_shdescription) на клонированной acc_test\_\*<sup>128</sup> | Сбой teardown или ослабление guard → migrate:fresh по dev-БД (FLEX-2 P11.2) | 3-слойный TestResourceGuard: 127.0.0.1:1 на unit + regex flexcrm_test\_{8hex}\_\* + явный post-clone COMMENT ON DATABASE + test-reaper | TestResourceGuardNegativeTest |
| **FM-15** | Modular / TX | Скрытый вызов мутации ModuleB внутри DB::transaction() модуля ModuleA в crm-core | Невозможность выноса модуля/вертикали в отдельную макро-клетку | LocalPortTransactionGuard (S04) в локальных адаптерах + PHPStan CallEdge запрет (W12) с 0 исключений для modules/verticals/\* | W12 + LocalPortTransactionGuardTest |
| **FM-16** | AI / MCP | Передача tenantId/companyId/actorId как аргумента MCP-инструмента | Prompt-injection confused-deputy: подмена чужой компании/аккаунта<sup>168</sup> | Контекст берётся только из ScopeDescriptor / OAuth 2.1 audience-bound токена; запрет идентификаторов контекста в DTO | W9 (McpToolBindingCollector) |
| **FM-17** | Swarm / Sandbox | Побег ревьюера из agy --mode plan или обход chmod a-w через chmod u+w/unlink()<sup>70</sup> | Ревьюер молча правит код вместо независимой проверки (executor != reviewer сломан) | Экспорт git archive CANDIDATE_SHA без .git, запуск внутри bwrap --ro-bind / Docker :ro, сверка pre/post_tree_sha256 | SwarmProtocolSelfTest |
| **FM-18** | Swarm / Review | Бесконечный цикл правок из-за ложных срабатываний ИИ-ревьюера | Прожигание бюджета, поломка рабочего кода и «вектор отчаяния»<sup>59</sup> | Adversarial Verifier (isReal по первичным файлам), лимит \<=2 раунда + порог FP \<10% (Tricorder) + эскалация и смена модельного семейства | SwarmVerifyBudgetGate |
| **FM-19** | Swarm / Git | git commit --amend или скрытый rebase поверх проверенного CANDIDATE_SHA | Непроверенный код попадает в main по чужой квитанции ревью | Иммутабельный CANDIDATE_SHA, привязка evidence к SHA, слияние строго git merge --ff-only "\$CANDIDATE_SHA" | Supervisor pre-merge SHA check |
| **FM-20** | CI / Theater | php -r 'assert(...)' под zend.assertions=-1 или skipped тесты дают зелёный статус | Ложный PASS без реальной проверки инвариантов<sup>138</sup> | Запрет assert( и set +e в flexcrm-acceptance.sh; evidence/TXX.json отвергает skipped \> 0 и binding_mode !== 'live' | AcceptanceSelfAudit + S00 validator |
| **FM-21** | Supply Chain | Сборка docker buildx build --load отбрасывает SBOM/SLSA<sup>159</sup> | Продакшен-образ без SPDX SBOM и SLSA v1 Provenance | Запрет --load в CI; экспорт --output type=oci / --push + jq -e проверка index.json на оба предиката + receipt_binding | Step 12 verify-oci-attestations.sh + release-admit |
| **FM-22** | Docker / Runtime | Копирование Node 26 в Debian slim / PHP-worker без libatomic1<sup>142</sup>; или single-file bind mount секрета | Падение office-files с exit 127 (libatomic.so.1); зависший старый секрет при ротации | Обязательный libatomic1 в образах с Node 26; только dir-mount /run/secrets/\<cell\>:ro + inode watcher | DockerHardeningSmokeTest (Step 12) |
| **FM-23** | Docker / ClamAV | OOM kill ClamAV 1.5.5 при перезагрузке базы (2.4 GiB peak) или перезапись /etc/clamav<sup>141</sup> | Отказ антивирусного сканирования и блокировка загрузок office-files | mem_limit: 3584M, том /var/lib/clamav-data, запрет монтирования поверх /etc/clamav, disk-backed /tmp/scans | ClamAvReloadSoakTest (Phase 10) |
| **FM-24** | Storage / S3 & Vendor | Non-atomic If-None-Match (TOCTOU в Garage<sup>154</sup>); утечка vendor/axiomasoft/\* миграций; serializable_classes = true | Тихая перезапись чужих файлов; таблицы без RLS; RCE при утечке APP_KEY<sup>130</sup> | Живой 8-поточный CAS-зонд S3ConditionalWriteProbeTest; гейт S21 (0 vendor paths в Migrator::paths()); гейт W2 (serializable_classes === false) | S3ConditionalWriteProbeTest + S21 + W2 |

## 12. Исполняемый DAG карточек Phase 01 и Phase 10 (для execution.json)

Каждая карточка таблицы ниже напрямую разворачивается в 6-секционный шаблон PX.Y (§1 Minimal Starting Reads, §2 Exact Write Set, §3 Mechanical Instructions, §4 Mandatory Tests, §5 Acceptance Gate, §6 Independent Reviewer Checklist) с непересекающимися write_scope для parallel = 1 в flexcrm:

| **Card ID** | **Зависимости** | **Исполнитель** | **write_scope (жёстко заблокирован)** | **Обязательный Acceptance Gate (§5)** |
|----|----|----|----|----|
| **P01.1** | \[\] | Linear | apps/\*/{composer.json,service.json,bootstrap/\*}, architecture/schemas/\*, AGENTS.md | W1, W2, S21, composer check-platform-reqs (PHP 8.6), сверка тега MCP-ревизии knowkit/mcp-bridge, AGENTS.md \<= 2KB |
| **P01.2** | \[P01.1\] | Senior | packages/kernel/\*\*, packages/testing/\*\* | TestResourceGuardNegativeTest (3-слойный PG template guard), TenantTxIsolationOrderTest, ChassisProductLiteralTest (W3) |
| **P01.3** | \[P01.2\] | Senior | packages/wire/\*\* | JcsDuplicateKeyRejectionTest, WireConcurrencyIdempotencyTest, CrossAccountLockIsolationTest, WireKernelEpochDriftTest, \#\[\NoDiscard\] check |
| **P01.4** | \[P01.2, P01.3\] | Senior | packages/outbox/\*\*, tools/redis/lua/\*\* | OutboxFairnessStarvationTest (F09), RedisOutageSweepRecoveryTest (F07), PoisonTenantWorkerIsolationTest (F08), \*\_effects replay recovery |
| **P01.5** | \[P01.2\] | Senior | packages/runtime/\*\*, docker/\*\*, compose.prod.yaml | DockerHardeningSmokeTest (read_only, nocopy, flock, libatomic1, SIGQUIT/SIGTERM, dir-mount inode), S3ConditionalWriteProbeTest |
| **P01.6** | \[P01.1..P01.5\] | Senior | tools/db/\*\*, architecture/manifests/rls-exceptions.json | tools/bin/db verify (V1..V8) на flexcrm_control, template_flexcrm_v1 и клонированной acc_test\_\* + db matrix 4×4 |
| **P01.7** | \[P01.1..P01.6\] | Senior | tools/deptrac/\*\*, tools/phpstan/\*\*, tools/tests/static-arch/\*\* | Deptrac vertical (Contracts: \[\], 0 baseline) + ацикличный horizontal, 9 PHPStan 2.3 Collectors (W9..W12), ShipMonk 1.8.4, Kahn DAG, ProviderSizeGate |
| **P01.8** | \[P01.6, P01.7\] | Senior | tools/bin/{gate,impact,ctx,contracts,flexcrm-acceptance.sh,run-ro-reviewer.sh,release-admit} | Полный прогон tools/bin/gate --mode=fast (\<8m) и --mode=full, ctx slice \< 150ms & \<=12KB, SwarmProtocolSelfTest, Phase GREEN Auditor |
| **P10.1** | \[Phase 01..09\] | Senior | tests/qualification/provisioning/\*\*, tests/qualification/fleet/\*\* | E2E провижининг 50+ acc_test\_\*, FleetMigrationCanaryAbortTest, V1..V8 на всём тестовом флоте, 0 утечек после test-reaper |
| **P10.2** | \[P10.1\] | Senior | tests/qualification/fault-injection/\*\* | Полный набор F01..F15 (сбой Redis, отравленный воркер, 409 шторм, policy_epoch дрейф, S3 8-racer CAS, сбой ClamAV, обрыв Wire дедлайна) |
| **P10.3** | \[P10.1\] | Senior | tests/qualification/security/\*\* | Live cross-account / cross-company RLS penetration matrix, AzGuard authority_transaction fuzzer, MCP prompt-injection boundary suite, Nginx /\_internal_files/ header audit |
| **P10.4** | \[P10.1..P10.3\] | Senior | tests/qualification/benchmark/\*\* | core-benchmark: замер Dirty-Set fan-out (p95 \< 500ms), InitPlan RLS overhead (\< 1.5ms), ClamAvReloadSoakTest (\< 3584M), верификация порогов Trigger-Gated швов |
| **P10.5** | \[P10.2..P10.4\] | Senior | tools/release/\*\*, artifacts/oci/\*\* | BuildKit --output type=oci для всех 5 клеток + sidecars, verify-oci-attestations.sh (SPDX SBOM + SLSA v1), oasdiff breaking --fail-on ERR |
| **P10.6** | \[P10.5\] | Supervisor + 2 Reviewers | artifacts/release-receipt/\*\* (read-only code) | tools/bin/release-admit (binding_mode=live, skipped=0, валидный receipt_binding), 5-осевой Aspect-Slice, Phase GREEN Auditor, **Double Review** (0 single-signer waiver) |

#### Источники

1.  PHP 8.6 Release Announcement, [<u>https://www.php.net/releases/8.6/en.php</u>](https://www.php.net/releases/8.6/en.php)

2.  PostgreSQL 19 Press Kit, [<u>https://www.postgresql.org/about/press/presskit19/id/</u>](https://www.postgresql.org/about/press/presskit19/id/)

3.  PostgreSQL 19 released - LWN.net, [<u>https://lwn.net/Articles/1108561/</u>](https://lwn.net/Articles/1108561/)

4.  Release Notes \| Laravel 13.x - The clean stack for Artisans and agents, [<u>https://laravel.com/framework/docs/releases</u>](https://laravel.com/framework/docs/releases)

5.  Laravel 13: New Features, PHP Version & Upgrade Guide (2026), [<u>https://laracopilot.com/blog/laravel-13/</u>](https://laracopilot.com/blog/laravel-13/)

6.  Laravel 12 to 13 Upgrade Guide: What Breaks in 2026 - codercops, [<u>https://blog.codercops.com/blog/laravel-12-to-13-upgrade-guide-2026</u>](https://blog.codercops.com/blog/laravel-12-to-13-upgrade-guide-2026)

7.  MCP in 2026: What We Hoped vs. What Happened \| Pento AI, [<u>https://www.pento.ai/blog/mcp-in-2026-what-changed</u>](https://www.pento.ai/blog/mcp-in-2026-what-changed)

8.  Model Context Protocol (MCP) Explained: Messages, Transports, Auth, [<u>https://safeguard.sh/resources/blog/model-context-protocol-mcp-explained-messages-transports-and-authorization</u>](https://safeguard.sh/resources/blog/model-context-protocol-mcp-explained-messages-transports-and-authorization)

9.  Model Context Protocol Specification, [<u>https://modelcontextprotocol.info/specification/</u>](https://modelcontextprotocol.info/specification/)

10. PostgreSQL 19.0 Release Notes, [<u>https://www.postgresql.org/docs/release/19.0/</u>](https://www.postgresql.org/docs/release/19.0/)

11. Documentation: 19: CREATE DATABASE - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-createdatabase.html</u>](https://www.postgresql.org/docs/current/sql-createdatabase.html)

12. Documentation: 19: INSERT - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-insert.html</u>](https://www.postgresql.org/docs/current/sql-insert.html)

13. PostgreSQL RLS vs Schema-per-Tenant Benchmarks 2026, [<u>https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026</u>](https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026)

14. Temporal — Under the Hood \| backend.how, [<u>https://backend.how/posts/temporal-under-the-hood/</u>](https://backend.how/posts/temporal-under-the-hood/)

15. PgBouncer Pool Size: Why the Rule of Thumb Is Too Small, [<u>https://selfhost.dev/blog/pgbouncer-pool-size/</u>](https://selfhost.dev/blog/pgbouncer-pool-size/)

16. Modular Monolith: The Architecture Most Teams Actually Need, [<u>https://singhajit.com/modular-monolith-architecture/</u>](https://singhajit.com/modular-monolith-architecture/)

17. The Modular Monolith Is Not a Compromise, It Is Usually the Correct, [<u>https://www.fastnexa.com/blogs/modular-monolith-is-the-answer</u>](https://www.fastnexa.com/blogs/modular-monolith-is-the-answer)

18. Modular Monolith Instead of Microservices — Noah's Wiki, [<u>https://ntong.thetonggroup.com/wiki/articles/modular-monolith-instead-of-microservices.html</u>](https://ntong.thetonggroup.com/wiki/articles/modular-monolith-instead-of-microservices.html)

19. A Packwerk Retrospective - Shopify Engineering, [<u>https://shopify.engineering/a-packwerk-retrospective</u>](https://shopify.engineering/a-packwerk-retrospective)

20. Two incompatible (?) ways of using packwerk - Stephan Hagemann, [<u>https://stephanhagemann.com/posts/2025-08-23-07-15-10-packwerk-two-modes/</u>](https://stephanhagemann.com/posts/2025-08-23-07-15-10-packwerk-two-modes/)

21. a modular monolith in Laravel where each module is a ... - Reddit, [<u>https://www.reddit.com/r/PHP/comments/1u7un9q/i_gave_little_context_in_my_previous_post_heres/</u>](https://www.reddit.com/r/PHP/comments/1u7un9q/i_gave_little_context_in_my_previous_post_heres/)

22. A PHP Monorepo of Apps and Packages - Reddit, [<u>https://www.reddit.com/r/PHP/comments/1rklz3b/a_php_monorepo_of_apps_and_packages/</u>](https://www.reddit.com/r/PHP/comments/1rklz3b/a_php_monorepo_of_apps_and_packages/)

23. GitHub - ChrisAbner/Cordon-Modulith: Cordon off your modules, [<u>https://github.com/ChrisAbner/Cordon-Modulith?utm_source=laravelnews&utm_medium=link&utm_campaign=laravelnews</u>](https://github.com/ChrisAbner/Cordon-Modulith?utm_source=laravelnews&utm_medium=link&utm_campaign=laravelnews)

24. ERP Architecture Explained for SME Buyers - Flectic, [<u>https://flectic.com/learn/erp-architecture</u>](https://flectic.com/learn/erp-architecture)

25. Rearchitecting Your Odoo Deployment for Easier Future Migrations, [<u>https://ourcodeworld.com/articles/read/3028/monolith-to-modular-rearchitecting-your-odoo-deployment-for-easier-future-migrations</u>](https://ourcodeworld.com/articles/read/3028/monolith-to-modular-rearchitecting-your-odoo-deployment-for-easier-future-migrations)

26. Working with Highload Bitrix blocks via API D7, [<u>https://tichiy.ru/en/wiki/rabota-s-highload-blokami-bitriks-cherez-api-d7/</u>](https://tichiy.ru/en/wiki/rabota-s-highload-blokami-bitriks-cherez-api-d7/)

27. azimuth0x28/bitrix-skills-hub: AI skills for developing with ... - GitHub, [<u>https://github.com/azimuth0x28/bitrix-skills-hub</u>](https://github.com/azimuth0x28/bitrix-skills-hub)

28. Appendix :: Spring Modulith, [<u>https://docs.spring.io/spring-modulith/reference/appendix.html</u>](https://docs.spring.io/spring-modulith/reference/appendix.html)

29. 4\. Working with Application Events - Spring AI 中文文档, [<u>https://www.spring-doc.cn/spring-modulith/1.0.8/S_4_events.en.html</u>](https://www.spring-doc.cn/spring-modulith/1.0.8/S_4_events.en.html)

30. Spring Modulith Full \| PDF \| Modular Programming - Scribd, [<u>https://www.scribd.com/document/803977605/SpringModulithFull</u>](https://www.scribd.com/document/803977605/SpringModulithFull)

31. CLAUDE.md - twentyhq/twenty · GitHub, [<u>https://github.com/twentyhq/twenty/blob/main/CLAUDE.md</u>](https://github.com/twentyhq/twenty/blob/main/CLAUDE.md)

32. Twenty: Building a CRM where the data model is runtime, not code, [<u>https://www.codeline.co/thoughts/repo-review/2024/twenty-open-source-crm</u>](https://www.codeline.co/thoughts/repo-review/2024/twenty-open-source-crm)

33. Plane: open-source project management with a surprisingly clean, [<u>https://www.codeline.co/thoughts/repo-review/2023/plane-open-source-project-management</u>](https://www.codeline.co/thoughts/repo-review/2023/plane-open-source-project-management)

34. From Monolith to Modules: Scaling Rails with Packwerk the Right Way, [<u>https://medium.com/@shubhambayas7/from-monolith-to-modules-scaling-rails-with-packwerk-the-right-way-d6693d0367d5</u>](https://medium.com/@shubhambayas7/from-monolith-to-modules-scaling-rails-with-packwerk-the-right-way-d6693d0367d5)

35. Email verification sent twice due to duplicate Registered event, [<u>https://github.com/laravel/framework/issues/58574</u>](https://github.com/laravel/framework/issues/58574)

36. GitHub - shipmonk-rnd/composer-dependency-analyser, [<u>https://github.com/shipmonk-rnd/composer-dependency-analyser</u>](https://github.com/shipmonk-rnd/composer-dependency-analyser)

37. Idempotency Key Patterns (Grade A) - Claude Skill \| Skills Directory, [<u>https://www.skillsdirectory.com/skills/curiositech-idempotency-key-patterns</u>](https://www.skillsdirectory.com/skills/curiositech-idempotency-key-patterns)

38. Stripe: Idempotency for Payment Reliability - sujeet-pro - GitHub, [<u>https://github.com/sujeet-pro/sujeet.pro/blob/main/content/articles/stripe-idempotency-reliability/README.md</u>](https://github.com/sujeet-pro/sujeet.pro/blob/main/content/articles/stripe-idempotency-reliability/README.md)

39. Payment API Idempotency: Idempotency Keys, Retries, Exactly-, [<u>https://iotdigitaltwinplm.com/payment-api-idempotency-keys-exactly-once-retries-double-charge-prevention-architecture-2026/</u>](https://iotdigitaltwinplm.com/payment-api-idempotency-keys-exactly-once-retries-double-charge-prevention-architecture-2026/)

40. Idempotency Keys in Payments: 10 Ways They Still Fail, [<u>https://realproblem.me/blog/idempotency-keys-payments</u>](https://realproblem.me/blog/idempotency-keys-payments)

41. System design glossary - Byte-Sized Design, [<u>https://bytesizeddesign.com/resources/system-design-glossary</u>](https://bytesizeddesign.com/resources/system-design-glossary)

42. PostgreSQL: Maintenance, Autovacuum and Monitoring, [<u>https://yousysadmin.com/posts/postgres-autovacuum-and-maintenance/</u>](https://yousysadmin.com/posts/postgres-autovacuum-and-maintenance/)

43. Database-Specific CDC Cases - Etlworks Support, [<u>https://support.etlworks.com/hc/en-us/articles/45303467607059-Database-Specific-CDC-Cases</u>](https://support.etlworks.com/hc/en-us/articles/45303467607059-Database-Specific-CDC-Cases)

44. Shard Balancing: Moving Shops Confidently with Zero-Downtime at, [<u>https://shopify.engineering/mysql-database-shard-balancing-terabyte-scale</u>](https://shopify.engineering/mysql-database-shard-balancing-terabyte-scale)

45. Scalability Examples: 8 Real-World Wins for Ecommerce, [<u>https://yassinemalti.com/en/blog/scalability-examples/</u>](https://yassinemalti.com/en/blog/scalability-examples/)

46. Scaling Datastores at Slack with Vitess, [<u>https://slack.engineering/scaling-datastores-at-slack-with-vitess/</u>](https://slack.engineering/scaling-datastores-at-slack-with-vitess/)

47. How does Slack handle millions of messages? \| by Ajay Krupal K., [<u>https://medium.com/@ajaykrupalk/how-does-slack-handle-millions-of-messages-0fb068028df2</u>](https://medium.com/@ajaykrupalk/how-does-slack-handle-millions-of-messages-0fb068028df2)

48. Neon Postgres Review: Is Serverless PostgreSQL Ready for, [<u>https://dev.to/philip_mcclarence_2ef9475/neon-postgres-review-is-serverless-postgresql-ready-for-production-1pck</u>](https://dev.to/philip_mcclarence_2ef9475/neon-postgres-review-is-serverless-postgresql-ready-for-production-1pck)

49. Data Partitioning and Sharding Strategies for .NET - Milan Jovanović, [<u>https://milanjovanovic.tech/blog/data-partitioning-sharding-dotnet</u>](https://milanjovanovic.tech/blog/data-partitioning-sharding-dotnet)

50. Sharding Postgres: When One Database Stops Being Enough, [<u>https://abhimanyunagurkar.com/blog/postgres-sharding/</u>](https://abhimanyunagurkar.com/blog/postgres-sharding/)

51. How Many Subjects Should a NATS JetStream Stream Have?, [<u>https://www.synadia.com/blog/how-many-subjects-jetstream-stream</u>](https://www.synadia.com/blog/how-many-subjects-jetstream-stream)

52. JetStream Anti-Patterns: Avoid these pitfalls to scale more efficiently, [<u>https://www.synadia.com/blog/jetstream-design-patterns-for-scale</u>](https://www.synadia.com/blog/jetstream-design-patterns-for-scale)

53. PostgreSQL Connection Pooling: PgBouncer, Supavisor & Built-In, [<u>https://medium.com/@philmcc/postgresql-connection-pooling-pgbouncer-supavisor-built-in-a34d675db978</u>](https://medium.com/@philmcc/postgresql-connection-pooling-pgbouncer-supavisor-built-in-a34d675db978)

54. Noisy Neighbor Multi-Tenant Isolation with Shuffle Sharding, [<u>https://iotdigitaltwinplm.com/noisy-neighbor-isolation-in-multi-tenant-saas-shuffle-sharding-per-tenant-quotas-fair-queuing-and-ce/</u>](https://iotdigitaltwinplm.com/noisy-neighbor-isolation-in-multi-tenant-saas-shuffle-sharding-per-tenant-quotas-fair-queuing-and-ce/)

55. PgBouncer Connection Pooling: Survive a Traffic Spike - Luca Berton, [<u>https://lucaberton.com/blog/pgbouncer-connection-pooling-traffic-spikes/</u>](https://lucaberton.com/blog/pgbouncer-connection-pooling-traffic-spikes/)

56. How do you orchestrate zero-downtime schema migrations ... - Reddit, [<u>https://www.reddit.com/r/softwarearchitecture/comments/1xcg20v/how_do_you_orchestrate_zerodowntime_schema/</u>](https://www.reddit.com/r/softwarearchitecture/comments/1xcg20v/how_do_you_orchestrate_zerodowntime_schema/)

57. Multi-tenant SaaS Patterns: Isolation, Scale, and AI Design \| Koder.ai, [<u>https://koder.ai/blog/multi-tenant-saas-patterns-ai-architectures-isolation-scale</u>](https://koder.ai/blog/multi-tenant-saas-patterns-ai-architectures-isolation-scale)

58. A pending PostgreSQL lock blocks every reader, and it took us down, [<u>https://certant.ai/blog/a-pending-postgresql-lock-blocks-every-reader-and-it-took-us-down-twice</u>](https://certant.ai/blog/a-pending-postgresql-lock-blocks-every-reader-and-it-took-us-down-twice)

59. [<u>https://stackoverflow.blog/2026/11/13/your-coding-agent-shouldn-t-grade-its-own-homework/</u>](https://stackoverflow.blog/2026/11/13/your-coding-agent-shouldn-t-grade-its-own-homework/)

60. Is Progressive Disclosure All You Need for Long-Context Agents?, [<u>https://arxiv.org/html/2607.17598v1</u>](https://arxiv.org/html/2607.17598v1)

61. Is Progressive Disclosure All You Need for Long-Context Agents?, [<u>https://aclanthology.org/2026.realm-1.14.pdf</u>](https://aclanthology.org/2026.realm-1.14.pdf)

62. What Is the Codex Harness? Agent Loop, App Server ... - Nimbalyst, [<u>https://nimbalyst.com/blog/what-is-the-codex-harness/</u>](https://nimbalyst.com/blog/what-is-the-codex-harness/)

63. Lec 6: multi-agent: the more the merrier? \| 6.S950 Agency with AI - MIT, [<u>https://agencyai.mit.edu/w6/</u>](https://agencyai.mit.edu/w6/)

64. harness-engineering/README.en.md at main - GitHub, [<u>https://github.com/deusyu/harness-engineering/blob/main/README.en.md</u>](https://github.com/deusyu/harness-engineering/blob/main/README.en.md)

65. Claude Opus 4.6, GPT-5.3-Codex, building a compiler with AI - TLDR, [<u>https://tldr.tech/dev/2026-02-06</u>](https://tldr.tech/dev/2026-02-06)

66. How Accurate Is AI Code Review? False Positives, Recall, and Trust, [<u>https://www.augmentcode.com/guides/ai-code-review-accuracy</u>](https://www.augmentcode.com/guides/ai-code-review-accuracy)

67. AI Static Code Analysis: Tools, Benefits, and How It Works - AI Theresa, [<u>https://aitheresa.ai/blog/ai-static-code-analysis/</u>](https://aitheresa.ai/blog/ai-static-code-analysis/)

68. cplt/SECURITY.md at main · navikt/cplt - GitHub, [<u>https://github.com/navikt/cplt/blob/main/SECURITY.md</u>](https://github.com/navikt/cplt/blob/main/SECURITY.md)

69. bwrap man - Linux Command Library, [<u>https://linuxcommandlibrary.com/man/bwrap</u>](https://linuxcommandlibrary.com/man/bwrap)

70. Autoconf - GNU.org, [<u>https://www.gnu.org/software/autoconf/manual/autoconf-2.68/autoconf.html</u>](https://www.gnu.org/software/autoconf/manual/autoconf-2.68/autoconf.html)

71. agy Dangerously Skip Permissions: Antigravity CLI - Pushary, [<u>https://pushary.com/gemini-dangerously-skip-permissions</u>](https://pushary.com/gemini-dangerously-skip-permissions)

72. Agy Delegate (Grade A) - Claude Skill \| Skills Directory, [<u>https://www.skillsdirectory.com/skills/lingxling-agy-delegate</u>](https://www.skillsdirectory.com/skills/lingxling-agy-delegate)

73. PostgreSQL SECURITY DEFINER search_path Guard with Kestra, [<u>https://kestra.io/blueprints/postgres-security-definer-search-path-guard</u>](https://kestra.io/blueprints/postgres-security-definer-search-path-guard)

74. PostgreSQL search_path and Schemas Explained - Chat2DB, [<u>https://chat2db.ai/resources/blog/postgres-search-path-and-schemas</u>](https://chat2db.ai/resources/blog/postgres-search-path-and-schemas)

75. The Inbox & Outbox Pattern - Scalable System, [<u>https://scalablesystem.dev/war-stories/the-inbox--outbox-pattern</u>](https://scalablesystem.dev/war-stories/the-inbox--outbox-pattern)

76. Distributed Systems - Senior Stack, [<u>https://senior-stack.uz/Interview%20Question/13-distributed-systems/</u>](https://senior-stack.uz/Interview%20Question/13-distributed-systems/)

77. Dicklesworthstone/frankenredis - GitHub, [<u>https://github.com/Dicklesworthstone/frankenredis</u>](https://github.com/Dicklesworthstone/frankenredis)

78. Service Overview - Huawei Cloud, [<u>https://support.huaweicloud.com/intl/en-us/productdesc-dcs/dcs-productdesc-pdf.pdf</u>](https://support.huaweicloud.com/intl/en-us/productdesc-dcs/dcs-productdesc-pdf.pdf)

79. Webhook Signing Best Practices 2026: HMAC & Ephemeral Keys, [<u>https://www.hooklistener.com/learn/webhook-security-fundamentals</u>](https://www.hooklistener.com/learn/webhook-security-fundamentals)

80. Researching Topics in the Age of AI — Rock-Solid Webhooks Case, [<u>https://glaforge.dev/posts/2026/02/04/researching-topics-in-the-age-of-ai-rock-solid-webhooks-case-study/</u>](https://glaforge.dev/posts/2026/02/04/researching-topics-in-the-age-of-ai-rock-solid-webhooks-case-study/)

81. Webhook Endpoint Security: Why HMAC Beats an IP Allowlist, [<u>https://documentation.hook0.com/how-to-guides/secure-webhook-endpoints</u>](https://documentation.hook0.com/how-to-guides/secure-webhook-endpoints)

82. mbolli/php-ron: PHP implementation of RON (Readable ... - GitHub, [<u>https://github.com/mbolli/php-ron</u>](https://github.com/mbolli/php-ron)

83. Callbacks and security - Billions - Introduction - Billions, [<u>https://docs.billions.works/integration/callbacks-and-security</u>](https://docs.billions.works/integration/callbacks-and-security)

84. SEB-JSON floating point serialisation differs between Windows and, [<u>https://github.com/SafeExamBrowser/seb-win-refactoring/issues/1495</u>](https://github.com/SafeExamBrowser/seb-win-refactoring/issues/1495)

85. U Implementation Notes — Component Reference, [<u>https://ulanguage.org/implementation</u>](https://ulanguage.org/implementation)

86. PHPStan fully supports PHP 8.5!, [<u>https://phpstan.org/blog/phpstan-fully-supports-php-8-5</u>](https://phpstan.org/blog/phpstan-fully-supports-php-8-5)

87. PHP RFC: Marking return values as important (#\[\NoDiscard\]), [<u>https://wiki.php.net/rfc/marking_return_value_as_important</u>](https://wiki.php.net/rfc/marking_return_value_as_important)

88. Persistent cURL Share Handles in PHP 8.5: Connection Reuse, [<u>https://dev.to/gabrielanhaia/persistent-curl-share-handles-in-php-85-connection-reuse-done-right-4kh0</u>](https://dev.to/gabrielanhaia/persistent-curl-share-handles-in-php-85-connection-reuse-done-right-4kh0)

89. PHP 8.5 核心特性- 小寒、 - 博客园, [<u>https://www.cnblogs.com/xh-xiaohan/p/19905723</u>](https://www.cnblogs.com/xh-xiaohan/p/19905723)

90. PostgreSQL 19 on ClickHouse Managed Postgres, from day one, [<u>https://clickhouse.com/blog/postgresql-19-on-clickhouse-managed-postgres-from-day-one</u>](https://clickhouse.com/blog/postgresql-19-on-clickhouse-managed-postgres-from-day-one)

91. PostgreSQL 19 Released!, [<u>https://www.postgresql.org/about/news/postgresql-19-released-3449/</u>](https://www.postgresql.org/about/news/postgresql-19-released-3449/)

92. transaction_isolation vs. default_transaction_isolation - PostgreSQL, [<u>https://www.postgresql.org/message-id/15CC23C5-3258-4D9B-9E54-3893A2B9D04E%40yugabyte.com</u>](https://www.postgresql.org/message-id/15CC23C5-3258-4D9B-9E54-3893A2B9D04E%40yugabyte.com)

93. Transaction retries in YSQL - Yugabyte Docs - YugabyteDB, [<u>https://docs.yugabyte.com/stable/develop/learn/transactions/transactions-retries-ysql/</u>](https://docs.yugabyte.com/stable/develop/learn/transactions/transactions-retries-ysql/)

94. A batched non-exclusive FetchForWriting on an Async-snapshot, [<u>https://github.com/JasperFx/marten/issues/5535</u>](https://github.com/JasperFx/marten/issues/5535)

95. Postgres Row-Level Security: Policies, Pitfalls, Performance, [<u>https://rivestack.io/blog/postgresql-row-level-security</u>](https://rivestack.io/blog/postgresql-row-level-security)

96. PostgreSQL 19: Security Changes and Preparing with Atlas, [<u>https://atlasgo.io/blog/2026/11/12/postgres-19</u>](https://atlasgo.io/blog/2026/11/12/postgres-19)

97. PostgreSQL 19 Released: New Features & Breaking Changes, [<u>https://tecadmin.net/postgresql-19-released/</u>](https://tecadmin.net/postgresql-19-released/)

98. CREATE DATABASE ... WITH TEMPLATE seems to lose relations in, [<u>https://dba.stackexchange.com/questions/123240/create-database-with-template-seems-to-lose-relations-in-postgresql</u>](https://dba.stackexchange.com/questions/123240/create-database-with-template-seems-to-lose-relations-in-postgresql)

99. Statement Timeout in PostgreSQL - Medium, [<u>https://medium.com/chat2db/statement-timeout-in-postgresql-a6683b1dc2f6</u>](https://medium.com/chat2db/statement-timeout-in-postgresql-a6683b1dc2f6)

100. Postgres MVCC Explained (2026): Dead Tuples and VACUUM, [<u>https://www.sevydevy.com/learn/postgres-mvcc-explained</u>](https://www.sevydevy.com/learn/postgres-mvcc-explained)

101. The Call Is Coming From Inside the Session - The Build, [<u>https://thebuild.com/blog/the-call-is-coming-from-inside-the-session/</u>](https://thebuild.com/blog/the-call-is-coming-from-inside-the-session/)

102. Postgres Role for AI Agent: The Kill Switch Myth - Seedfast, [<u>https://seedfa.st/blog/postgres-role-for-ai-agent</u>](https://seedfa.st/blog/postgres-role-for-ai-agent)

103. postgresql - How to manage DEFAULT PRIVILEGES for USERs on, [<u>https://dba.stackexchange.com/questions/117109/how-to-manage-default-privileges-for-users-on-a-database-vs-schema</u>](https://dba.stackexchange.com/questions/117109/how-to-manage-default-privileges-for-users-on-a-database-vs-schema)

104. Postgres. How to grant SELECT permissions automatically for new, [<u>https://stackoverflow.com/questions/57892104/postgres-how-to-grant-select-permissions-automatically-for-new-tables</u>](https://stackoverflow.com/questions/57892104/postgres-how-to-grant-select-permissions-automatically-for-new-tables)

105. Change built-in default privileges in PostgreSQL?, [<u>https://dba.stackexchange.com/questions/43387/change-built-in-default-privileges-in-postgresql</u>](https://dba.stackexchange.com/questions/43387/change-built-in-default-privileges-in-postgresql)

106. 21.3. Template Databases — Tantor Special Edition 1C 17.11, [<u>https://docs.tantorlabs.ru/tdb/en/17_11/se1c/manage-ag-templatedbs.html</u>](https://docs.tantorlabs.ru/tdb/en/17_11/se1c/manage-ag-templatedbs.html)

107. Multi-Tenant SaaS Architecture: Postgres RLS Tested 6 Ways, [<u>https://keplaris.com/blogs/multi-tenant-saas-architecture</u>](https://keplaris.com/blogs/multi-tenant-saas-architecture)

108. Supabase Row Level Security (RLS) Checklist - DreamLabs, [<u>https://www.dreamlabs.pro/services/supabase-rls-checklist</u>](https://www.dreamlabs.pro/services/supabase-rls-checklist)

109. Two Supabase RLS bypasses your policy review misses (and the, [<u>https://dev.to/cekuu35/two-supabase-rls-bypasses-your-policy-review-misses-and-the-catalog-query-for-each-2gdm</u>](https://dev.to/cekuu35/two-supabase-rls-bypasses-your-policy-review-misses-and-the-catalog-query-for-each-2gdm)

110. PostgreSQL PDO Driver (PDO_PGSQL) - PHP, [<u>https://www.php.net/manual/en/ref.pdo-pgsql.php</u>](https://www.php.net/manual/en/ref.pdo-pgsql.php)

111. Deprecated Features - Manual - PHP, [<u>https://www.php.net/manual/en/migration85.deprecated.php</u>](https://www.php.net/manual/en/migration85.deprecated.php)

112. Documentation: 19: 22.3. Template Databases - PostgreSQL, [<u>https://www.postgresql.org/docs/current/manage-ag-templatedbs.html</u>](https://www.postgresql.org/docs/current/manage-ag-templatedbs.html)

113. All Your GUCs in a Row: search_path - The Build, [<u>https://thebuild.com/blog/all-your-gucs-in-a-row-search_path/</u>](https://thebuild.com/blog/all-your-gucs-in-a-row-search_path/)

114. Question about schema isolation \#3188 - GitHub, [<u>https://github.com/PostgREST/postgrest/discussions/3188</u>](https://github.com/PostgREST/postgrest/discussions/3188)

115. Build a Sandbox Environment System \| Terminal Skills, [<u>https://terminalskills.io/use-cases/build-sandbox-environment</u>](https://terminalskills.io/use-cases/build-sandbox-environment)

116. Template Databases - Postgres-XC, [<u>https://postgres-xc.sourceforge.net/docs/1_2_1/manage-ag-templatedbs.html</u>](https://postgres-xc.sourceforge.net/docs/1_2_1/manage-ag-templatedbs.html)

117. Re: WAL_LOG CREATE DATABASE strategy broken ... - PostgreSQL, [<u>https://www.postgresql.org/message-id/CAAKRu_Zh8kwrMxr1dDZKhFbekj-0ZniR9Twj%3DY_Jy1b6u3wUSw%40mail.gmail.com</u>](https://www.postgresql.org/message-id/CAAKRu_Zh8kwrMxr1dDZKhFbekj-0ZniR9Twj%3DY_Jy1b6u3wUSw%40mail.gmail.com)

118. The Postgres Lock Mode Cheat Sheet Nobody Gave You (All 8, [<u>https://pgfence.com/blog/postgres-lock-mode-cheat-sheet/</u>](https://pgfence.com/blog/postgres-lock-mode-cheat-sheet/)

119. ALTER TABLE .. DETACH PARTITION CONCURRENTLY, [<u>https://postgrespro.ru/list/thread-id/2503693</u>](https://postgrespro.ru/list/thread-id/2503693)

120. Living With Partitions — Attach, Detach, Retention \| PostgreSQL, [<u>https://itplaybook.org/courses/postgresql-deep-dive/chapter011/living-with-partitions.html</u>](https://itplaybook.org/courses/postgresql-deep-dive/chapter011/living-with-partitions.html)

121. Database \| PIGSTY, [<u>https://pigsty.io/docs/pgsql/config/db/</u>](https://pigsty.io/docs/pgsql/config/db/)

122. pg_shdescription - Broadcom TechDocs, [<u>https://techdocs.broadcom.com/us/en/vmware-tanzu/data-solutions/tanzu-greenplum/7/greenplum-database/ref_guide-system_catalogs-pg_shdescription.html</u>](https://techdocs.broadcom.com/us/en/vmware-tanzu/data-solutions/tanzu-greenplum/7/greenplum-database/ref_guide-system_catalogs-pg_shdescription.html)

123. src/include/commands/comment.h File Reference, [<u>https://doxygen.postgresql.org/comment_8h.html</u>](https://doxygen.postgresql.org/comment_8h.html)

124. How to List Databases in PostgreSQL (\l and SQL) - JD Bots, [<u>https://jd-bots.com/2026/11/21/list-databases-postgresql/</u>](https://jd-bots.com/2026/11/21/list-databases-postgresql/)

125. How To Create New Database With Owner in PostgreSQL using psql?, [<u>https://www.br8dba.com/tag/how-to-create-new-database-with-owner-in-postgresql-using-psql/</u>](https://www.br8dba.com/tag/how-to-create-new-database-with-owner-in-postgresql-using-psql/)

126. CREATE DATABASE cannot run inside a transaction block in, [<u>https://stackoverflow.com/questions/60601569/create-database-cannot-run-inside-a-transaction-block-in-pgadmin-4</u>](https://stackoverflow.com/questions/60601569/create-database-cannot-run-inside-a-transaction-block-in-pgadmin-4)

127. Laravel 13 Upgrade Guide: Every Security Change \| StackShield, [<u>https://stackshield.io/blog/laravel-13-security-changes</u>](https://stackshield.io/blog/laravel-13-security-changes)

128. GitHub - oasdiff/oasdiff: OpenAPI Diff and Breaking Changes, [<u>https://github.com/oasdiff/oasdiff</u>](https://github.com/oasdiff/oasdiff)

129. oasdiff - CodeRabbit Docs, [<u>https://docs.coderabbit.ai/tools/oasdiff</u>](https://docs.coderabbit.ai/tools/oasdiff)

130. larastan/docs/rules.md at 3.x - GitHub, [<u>https://github.com/larastan/larastan/blob/3.x/docs/rules.md</u>](https://github.com/larastan/larastan/blob/3.x/docs/rules.md)

131. support/ServiceProvider.php at master - illuminate - GitHub, [<u>https://github.com/illuminate/support/blob/master/ServiceProvider.php</u>](https://github.com/illuminate/support/blob/master/ServiceProvider.php)

132. Configuration - Deptrac, [<u>https://deptrac.github.io/deptrac/configuration/</u>](https://deptrac.github.io/deptrac/configuration/)

133. Deptrac - Context7, [<u>https://context7.com/deptrac/deptrac</u>](https://context7.com/deptrac/deptrac)

134. Changelog \| Foresi, [<u>https://foresi.app/changelog/</u>](https://foresi.app/changelog/)

135. Zabbix 5.0 LTS with PostgreSQL/nginx on CentOS7の構築 --失敗編, [<u>https://www.opensourcetech.tokyo/entry/20200624/1592924826</u>](https://www.opensourcetech.tokyo/entry/20200624/1592924826)

136. Browse entries - Code ABC, [<u>https://codeabc.dev/en/browse</u>](https://codeabc.dev/en/browse)

137. Index of /pub/linux/altlinux/Sisyphus/x86_64/RPMS.classic, [<u>http://distrib-coffee.ipsl.jussieu.fr/pub/linux/altlinux/Sisyphus/x86_64/RPMS.classic/</u>](http://distrib-coffee.ipsl.jussieu.fr/pub/linux/altlinux/Sisyphus/x86_64/RPMS.classic/)

138. EclipseFdn/clamav-rest-new: A simple http service to analyse files, [<u>https://github.com/EclipseFdn/clamav-rest-new</u>](https://github.com/EclipseFdn/clamav-rest-new)

139. Node 26 error: libatomic.so.1 cannot open shared object file, [<u>https://nilaykabariya.blog/fixes/node-26-libatomic-so-1-cannot-open-shared-object-file</u>](https://nilaykabariya.blog/fixes/node-26-libatomic-so-1-cannot-open-shared-object-file)

140. Deploy file reference - spryker/docker-sdk - GitHub, [<u>https://github.com/spryker/docker-sdk/blob/master/docs/07-deploy-file/02-deploy.file.reference.v1.md</u>](https://github.com/spryker/docker-sdk/blob/master/docs/07-deploy-file/02-deploy.file.reference.v1.md)

141. ECSでGraceful Shutdownを正しく実現する - Nginx/PHP-FPM編, [<u>https://zenn.dev/tksx1227/articles/7108aa7a2072aa</u>](https://zenn.dev/tksx1227/articles/7108aa7a2072aa)

142. What's new in PHP 8.5 in terms of performance, debugging and, [<u>https://tideways.com/profiler/blog/whats-new-in-php-8-5-in-terms-of-performance-debugging-and-operations</u>](https://tideways.com/profiler/blog/whats-new-in-php-8-5-in-terms-of-performance-debugging-and-operations)

143. Laravel Reverb: The Complete Guide to Real-Time WebSockets, [<u>https://redberry.international/laravel-reverb-real-time-communication/</u>](https://redberry.international/laravel-reverb-real-time-communication/)

144. Laravel Reverb \| Laravel 12.x - The clean stack for Artisans and agents, [<u>https://laravel.com/framework/docs/12.x/reverb</u>](https://laravel.com/framework/docs/12.x/reverb)

145. Mysterious Docker issue with postgres - General, [<u>https://forums.docker.com/t/mysterious-docker-issue-with-postgres/149898</u>](https://forums.docker.com/t/mysterious-docker-issue-with-postgres/149898)

146. pgvector/pgvector:pg19-bookworm - Docker Hub, [<u>https://hub.docker.com/layers/pgvector/pgvector/pg19-bookworm/images/sha256-9fd1e61398799f1d6b64a852bce2bb59863c0ebbcd96178e20c7b10059e9ea5e</u>](https://hub.docker.com/layers/pgvector/pgvector/pg19-bookworm/images/sha256-9fd1e61398799f1d6b64a852bce2bb59863c0ebbcd96178e20c7b10059e9ea5e)

147. Optimizing Laravel cold starts on AWS Lambda - Matthieu Napoli, [<u>https://mnapoli.fr/optimizing-laravel-aws-lambda</u>](https://mnapoli.fr/optimizing-laravel-aws-lambda)

148. KiroCrew/docs/system-specs/modules/security.md at main - GitHub, [<u>https://github.com/kirodotdev/KiroCrew/blob/main/docs/system-specs/modules/security.md</u>](https://github.com/kirodotdev/KiroCrew/blob/main/docs/system-specs/modules/security.md)

149. pi-orchestrator-config · Packages - Pi coding agent, [<u>https://pi.dev/packages/pi-orchestrator-config?name=advisor</u>](https://pi.dev/packages/pi-orchestrator-config?name=advisor)

150. Choosing Self-Hosted Object Storage for the Lakehouse After MinIO, [<u>https://datalakehousehub.com/blog/self-hosted-object-storage-after-minio/</u>](https://datalakehousehub.com/blog/self-hosted-object-storage-after-minio/)

151. epic: full-system Kubernetes deployment (HA + agent-sandbox, [<u>https://github.com/caliban-ai/caliban/issues/274</u>](https://github.com/caliban-ai/caliban/issues/274)

152. RustFS Ring -5 Audit: Alpha Software, Production Dreams - Derails, [<u>https://derails.dev/blog/rustfs-audit-ring-5/</u>](https://derails.dev/blog/rustfs-audit-ring-5/)

153. fshttp package - github.com/ubgo/filesystem/fshttp - Go Packages, [<u>https://pkg.go.dev/github.com/ubgo/filesystem/fshttp</u>](https://pkg.go.dev/github.com/ubgo/filesystem/fshttp)

154. Ultimate Downloadable Products for WooCommerce – WordPress, [<u>https://es-gt.wordpress.org/plugins/ultimate-downloadable-products-for-woocommerce/</u>](https://es-gt.wordpress.org/plugins/ultimate-downloadable-products-for-woocommerce/)

155. Guides and recipes — Arka documentation, [<u>https://arka.vulntech.com/docs/guides/</u>](https://arka.vulntech.com/docs/guides/)

156. Build attestations - Docker Docs, [<u>https://docs.docker.com/build/metadata/attestations/</u>](https://docs.docker.com/build/metadata/attestations/)

157. SBOM attestations - Docker Docs, [<u>https://docs.docker.com/build/metadata/attestations/sbom/</u>](https://docs.docker.com/build/metadata/attestations/sbom/)

158. Provenance attestations - Docker Docs, [<u>https://docs.docker.com/build/metadata/attestations/slsa-provenance/</u>](https://docs.docker.com/build/metadata/attestations/slsa-provenance/)

159. How Do I Attach Build Provenance to an Image? - WarpBuild, [<u>https://www.warpbuild.com/answers/how-do-i-attach-build-provenance-in-github-actions</u>](https://www.warpbuild.com/answers/how-do-i-attach-build-provenance-in-github-actions)

160. adding SBOM fails with trying to send message larger than max, [<u>https://github.com/moby/buildkit/issues/5327</u>](https://github.com/moby/buildkit/issues/5327)

161. Image attestation storage - Docker Docs, [<u>https://docs.docker.com/build/metadata/attestations/attestation-storage/</u>](https://docs.docker.com/build/metadata/attestations/attestation-storage/)

162. Verify your download \| Termix - Install, [<u>https://docs.termix.site/security/verify</u>](https://docs.termix.site/security/verify)

163. Using PHPStan to Extract Data About Your Codebase, [<u>https://phpstan.org/blog/using-phpstan-to-extract-data-about-your-codebase</u>](https://phpstan.org/blog/using-phpstan-to-extract-data-about-your-codebase)

164. [<u>https://phpstan.org/developing-extensions/collectors</u>](https://phpstan.org/developing-extensions/collectors)

165. The state of MCP security in 2026 \| Microsoft Community Hub, [<u>https://techcommunity.microsoft.com/blog/microsoft-security-blog/the-state-of-mcp-security-in-2026/4531327</u>](https://techcommunity.microsoft.com/blog/microsoft-security-blog/the-state-of-mcp-security-in-2026/4531327)

166. Pi.dev coding agent as no sandbox by default. : r/LocalLLaMA - Reddit, [<u>https://www.reddit.com/r/LocalLLaMA/comments/1sunkcq/pidev_coding_agent_as_no_sandbox_by_default/</u>](https://www.reddit.com/r/LocalLLaMA/comments/1sunkcq/pidev_coding_agent_as_no_sandbox_by_default/)

167. bwrap - container setup utility - Ubuntu Manpages, [<u>https://manpages.ubuntu.com/manpages/resolute/man1/bwrap.1.html</u>](https://manpages.ubuntu.com/manpages/resolute/man1/bwrap.1.html)

168. OS-Level Sandboxing: Kernel Isolation for AI Agents - DEV Community, [<u>https://dev.to/uenyioha/os-level-sandboxing-kernel-isolation-for-ai-agents-3fdg</u>](https://dev.to/uenyioha/os-level-sandboxing-kernel-isolation-for-ai-agents-3fdg)
