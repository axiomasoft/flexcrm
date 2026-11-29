# Архитектурная спецификация: 2-уровневая мультиарендность, кросс-аккаунтная идентичность (Н1–Н4), провижининг из flex1.ru и zero-downtime fleet-миграции FlexCRM на PostgreSQL 19

Настоящая спецификация разблокирует 02-DATA-AND-TENANCY-TOPOLOGY.md, domains/01-provisioning-tenancy-and-org.md и генерацию исполнимых задач Phase 02 для стека PHP ^8.6 / Laravel ^13.8 / PostgreSQL 19 (релиз 19.0 от 19.11.2026<sup>1</sup>) / Redis 7 / PHP-FPM поверх axiomasoft/tenant (1.0.x-dev). Архитектура задаёт расчётный предел плотности **500 БД acc\_\<hex\> на 1 primary-узел PostgreSQL 19** (128 ГБ RAM / 32 vCPU / NVMe), масштабирование до 5,000 БД через 10 независимых клеточных кластеров (tenant_pg_clusters) и поэтапный пулинг: Stage 0 без демона на 1–50 БД -\> Stage 1 с PgBouncer \>= 1.26.1 или Yandex Odyssey \>= 1.5.0 на 50–500 БД -\> Stage 2 с multi-cell маршрутизацией и локальным Unix-socket пулером на каждом хосте PHP-FPM (снимает ~3.2–3.4 мс на запрос оверхеда pm.max_requests=1 по практическим замерам PHP-FPM + PgBouncer<sup>2</sup>).

Аудит предварительного шаблона L2 RLS выявил два критических блокера производительности и корректности. Во-первых, условие с OR (current_setting('flexcrm.company_mode') = 'holding_all') в единой политике \*\_runtime мешает планировщику PostgreSQL гарантированно проталкивать предикат company_id в Index Cond и способно вызывать деградацию в Seq Scan<sup>5</sup>; в целевом дизайне политика \*\_runtime не содержит OR и проверяет company_id = ANY((SELECT ...)::uuid\[\]) по предвычисленному GUC-массиву flexcrm.visible_company_ids, тогда как режим system вынесен в отдельную политику для ролей \*\_maintenance и \*\_migrator. Во-вторых, включение FORCE ROW LEVEL SECURITY вызывает сбой pg_dump под ролью владельца (row_security = off по умолчанию прерывает дамп и оставляет неполный файл<sup>7</sup>) и бесконечную рекурсию при самообращении через SECURITY DEFINER от имени владельца таблицы<sup>5</sup>; поэтому в топологию введены выделенные не-прикладные роли с BYPASSRLS строго под SELECT (flexcrm_archiver для PgDumpArchiveStore, flexcrm_replicator для переноса \> 50 ГБ, org_tree_reader с NOLOGIN для резолва дерева org_companies), а все расширения (ltree, btree_gist, pg_trgm, vector) вынесены в схему ext для безусловного прохождения CI-гейта V1 по чистоте public.

## 0. Конкурентный и SOTA-бенчмарк production-архитектур

Выбор двухплоскостной модели FlexCRM (Control Plane flexcrm_control + L1 DB-per-account acc\_\<hex\> + L2 RLS внутри БД аккаунта) соотнесён с документированными ограничениями и эксплуатационными практиками промышленных SaaS-платформ.

| **Платформа / Стек** | **Топология и изоляция** | **Практические пределы и ключевой механизм масштабирования** | **Выводы для FlexCRM** |
|----|----|----|----|
| **Odoo Online / Odoo.sh** | Строгий DB-per-tenant на PostgreSQL; в Odoo.sh добавлена OS-контейнеризация и вертикальные узлы до 256 vCPU<sup>9</sup> | В руководствах по тюнингу Odoo рекомендуется держать max_connections в диапазоне 50–200, вводить PgBouncer в transaction-режиме при \>= 30 воркерах или множестве БД, выносить LISTEN/cron мимо пулера и снижать autovacuum_vacuum_scale_factor до 0.05–0.02<sup>11</sup> | Прямой аналог L1 FlexCRM; подтверждает обязательность разделения pooled runtime vs direct non-pooled соединений и агрессивного autovacuum |
| **Salesforce Pods** | Shared-schema внутри изолированных pod-ов (десятки тысяч orgs на pod) с метаданными изоляции<sup>15</sup> | Масштабирование добавлением независимых pod-ов ограничивает радиус поражения (blast radius)<sup>15</sup> | Принцип клеточного ограничения blast radius перенесён на уровень PG-кластеров (\<= 500 БД на клетку) |
| **Slack Cells + Enterprise Grid** | Workspace shards (клетки) для отказоустойчивости; Enterprise Grid объединяет рабочие пространства под глобальным IdP (SAML/SCIM) и мгновенной ревокацией<sup>16</sup> | Data plane спроектирован автономно от control plane, чтобы сбой плоскости управления не останавливал обработку запросов<sup>20</sup> | Эталон разделения flexcrm_control и acc\_\<hex\> с 0 запросами к Control Plane в hot path |
| **Shopify Pods + Ghostferry** | Шардинг по pod-ам (изолированная БД, кэш и очередь на pod; stateless-приложение маршрутизируется через control plane)<sup>21</sup> | Живой перенос магазинов между pod-ами через Ghostferry: батч-копирование + чтение бинлога + краткая блокировка записи на cutover + атомарное переключение таблицы маршрутов<sup>22</sup> | Прямой прообраз переноса БД \> 50 ГБ через PG 19 Logical Replication и cutover по cp_control_routes |
| **Linear** | Shared-DB / shared-schema + клиентский sync-engine<sup>25</sup> | Миграции выполняются за O(1), но отсутствует физическая изоляция по БД и сложнее выборочное восстановление<sup>25</sup> | Не закрывает контрактную L1-изоляцию FlexCRM, но подтверждает необходимость оркестратора O(N) fleet-миграций до выхода на 50+ БД<sup>25</sup> |
| **Bitrix24 Cloud** | Облачный SaaS на распределённой инфраструктуре (Яндекс Облако, VK Cloud, Селектел) с шардированием БД и Redis/Valkey<sup>29</sup> | Публичных независимых бенчмарков внутренней плотности БД/шардов и постмортемов лимитов Bitrix24 в открытых источниках нет; известны лишь общие сведения о вертикальном и горизонтальном шардировании | Используется только как функциональный ориентир; расчёты плотности не опираются на недокументированные метрики |
| **Nile / Neon / Crunchy Bridge** | Nile виртуализирует тенантов в модифицированном PG; Neon разделяет compute/storage со встроенным PgBouncer (до 10,000 клиентских коннектов на compute); Gadget/Crunchy применяют logical replication + PAUSE/RESUME PgBouncer (switchover за 3 с)<sup>32</sup> | Внешний пулер и строгий preflight позволяют выполнять переключение БД за секунды без обрыва клиентских транзакций<sup>34</sup> | Подход preflight + короткий drain/freeze + атомарное переключение маршрута заложен в runbook переноса БД |

### Сравнение пулеров соединений для multi-DB PostgreSQL 19

Оценка пулеров проведена по официальной документации PgBouncer и Yandex Odyssey, а также по опубликованным вендорным бенчмаркам Supabase (Supavisor). Независимых сравнительных бенчмарков всех трёх пулеров именно на PostgreSQL 19.0 на момент аудита не опубликовано.

| **Параметр** | **PgBouncer \>= 1.26.1** | **Yandex Odyssey \>= 1.5.0** | **Supavisor (Supabase)** |
|----|----|----|----|
| **Архитектура и масштабирование CPU** | C, однопоточный event-loop; распараллеливание по ядрам через so_reuseport = 1 + \[peers\] для форвардинга CancelRequest<sup>37</sup> | C, многопоточный пул воркеров (workers N) + корутины; нативное масштабирование TLS и маршрутизации по ядрам<sup>40</sup> | Elixir/OTP, кластерный multi-tenant прокси с хранением конфигурации пулов в PostgreSQL<sup>43</sup> |
| **Потребление RAM** | Оценочно ~2 МБ на 1,000 клиентов (обычно \< 50 МБ на процесс)<sup>37</sup> | Стек корутины (coroutine_stack_size + 1 guard page) \* page_size (~16–36 КБ на корутину)<sup>41</sup> | Оценочно ~10 МБ на 1,000 клиентов; по тесту вендора Supabase: 7.8 ГБ RAM при 1,003,200 соединений и 20,000 QPS на 2 узлах по 64 vCPU<sup>37</sup> |
| **Динамический routing N БД** | Wildcard \* = host=... + очистка через autodb_idle_timeout и pool_idle_timeout (добавлен в 1.26.0)<sup>3</sup> | database default { user default { ... } } + периодическая сборка мусора неиспользуемых маршрутов<sup>42</sup> | Динамический старт пулов по записям из БД конфигурации без рестарта<sup>43</sup> |
| **Online reload / restart** | SIGHUP/RELOAD; в 1.26.0 удалён -R, rolling restart выполняется через so_reuseport = 1<sup>3</sup> | SIGHUP (версионный reload; ограничение issue \#1665: системный поток приостанавливает accept на время чтения файла с диска<sup>48</sup>); SIGUSR2 online restart требует TCP-only (без Unix-сокетов)<sup>49</sup> | Rolling / blue-green обновление узлов кластера<sup>43</sup> |
| **Совместимость с PG 18/19 и безопасность** | В 1.26.1 закрыты CVE-2026-107350 (обход SCRAM вторым StartupMessage), CVE-2026-107349 и CVE-2026-107348; в 1.26.0 включён трекинг search_path для PG 18+, но в 1.26.1 зафиксированы баги трекинга search_path с обходом через ignore_startup_parameters = search_path<sup>3</sup> | Нативные pool_cancel yes, pool_rollback yes, scram-sha-256, pool_reserve_prepared_statement<sup>47</sup>; не синхронизирует search_path между TX — требуется SET LOCAL в транзакции | Broadcast prepared statements по пулу; по заявлению вендора ~90% throughput локального PgBouncer на pgbench<sup>43</sup> |
| **Роль в архитектуре FlexCRM** | **Базовый выбор Stage 1 (50–500 БД)** и **локальный Unix-socket sidecar на хостах PHP-FPM в Stage 2** (строго \>= 1.26.1) | **Базовый выбор на узле PG-клетки в Stage 1B / Stage 2** при высокой интенсивности TLS-рукопожатий | **Опционально в Stage 2B (2,000–5,000+ БД)** при переходе к единому кластерному прокси поверх 10+ клеток |

## 1. Матрица масштабирования DB-per-Account на PG 19 (10 -\> 5,000 БД) и поэтапный пулинг

### 1.1 Расчётная модель ресурсов 1 primary-узла PostgreSQL 19

В модели Single Max Codebase каждая БД acc\_\<hex\> содержит 13 прикладных схем (org, access, crm, tasks, office_ops, commerce, files, comms, social, audit, ai, vert\_\*, integration), схему расширений ext и public.tenant_binding. Исходя из механики хранения PostgreSQL 18/19 (около 350 системных файлов в base/\<dboid\> на пустой БД с включёнными по умолчанию контрольными суммами страниц<sup>51</sup>, отдельные файлы на каждую таблицу, индекс, TOAST и форки \_fsm/\_vm<sup>52</sup>, хранение pgstat в разделяемой памяти dshash<sup>54</sup> и ~5–15 МБ базового RSS процесса бэкенда без кэша отношений<sup>37</sup>), расчётная инженерная модель<sup>4</sup> для ~220 таблиц, ~550 индексов и ~140 TOAST-объектов на БД задаёт следующие ориентиры (подлежат калибровке нагрузочным тестом после завершения схемы Phase 02): около 1,050 файлов (~22 МБ) на свежеклонированной БД, около 1,450 файлов на активной БД после формирования \_fsm/\_vm, около 1.2 МБ pgstat dshash на затронутую после рестарта БД и ~20 МБ среднего RSS на прогретый бэкенд с RelCache/CatCache.

Для расчёта параметров postgresql.conf и лимитов Linux на 1 primary-узел PostgreSQL 19 применяются следующие формулы (опора на документацию PostgreSQL 19 по памяти, блокировкам, autovacuum и файловым дескрипторам<sup>57</sup>):

<img src="02_Архитектура Мультиарендности и Провижининга FlexCRM_files/media/image3.png" style="width:6.45833in;height:0.50029in" />

<img src="02_Архитектура Мультиарендности и Провижининга FlexCRM_files/media/image2.png" style="width:6.45833in;height:0.69521in" />

<img src="02_Архитектура Мультиарендности и Провижининга FlexCRM_files/media/image6.png" style="width:6.45833in;height:0.69521in" />

<img src="02_Архитектура Мультиарендности и Провижининга FlexCRM_files/media/image1.png" style="width:6.45833in;height:0.57826in" />

<img src="02_Архитектура Мультиарендности и Провижининга FlexCRM_files/media/image4.png" style="width:6.45833in;height:0.57826in" />

<img src="02_Архитектура Мультиарендности и Провижининга FlexCRM_files/media/image5.png" style="width:6.45833in;height:0.76668in" />

В формуле памяти блокировок учтено, что в PostgreSQL 19 дефолт max_locks_per_transaction поднят с 64 до 128<sup>1</sup>, ядро выделяет по одному LOCK и по два PROCLOCK на слот (плюс локальные fast-path блокировки и резерв shared memory ~100 КБ; sizeof(LOCK) + sizeof(LOCKTAG) составляет ~168 Б на Linux, а историческая оценка документации с хэш-таблицей — ~270 Б, поэтому 350 Б даёт консервативный верхний запас<sup>61</sup>). В PostgreSQL 18/19 autovacuum_max_workers изменяется через SIGHUP без рестарта, но ограничен статическим autovacuum_worker_slots<sup>65</sup>. Параметр max_files_per_process задаёт размер LRU-кэша открытых дескрипторов на один бэкенд, а не жёсткий лимит отказа<sup>59</sup>.

### 1.2 Матрица плотности и ресурсов (10 / 100 / 500 / 2,000 / 5,000 БД)

Все численные оценки ниже отражают расчётную модель на 1 primary-узел PostgreSQL 19 при max_worker_processes = 16, max_wal_senders = 16, max_prepared_transactions = 0 (aux = 32)<sup>4</sup>.

| **Метрика / Параметр (на 1 primary-узел PG 19)** | **10 БД (MVP Stage 0)** | **100 БД (Stage 1A)** | **500 БД (Stage 1B, потолок узла)** | **2,000 БД (Stage 2A)** | **5,000 БД (Stage 2B)** |
|----|----|----|----|----|----|
| **Кол-во PG-клеток (tenant_pg_clusters)** | 1 | 1 | 1 | 4 (по 500 БД) | 10 (по 500 БД) |
| **Сайзинг узла (vCPU / RAM / NVMe)** | 4 vCPU / 16 ГБ | 16 vCPU / 64 ГБ | 32 vCPU / 128 ГБ | 4 x (32 vCPU / 128 ГБ) | 10 x (32 vCPU / 128 ГБ) |
| **Оценка горячих БД на узле** | 80% (8 БД) | 40% (40 БД) | 25% (125 БД) | 20% (100 БД/узел) | 15% (75 БД/узел) |
| **shared_buffers / effective_cache_size** | 4 ГБ / 11 ГБ | 16 ГБ / 45 ГБ | 32 ГБ / 90 ГБ | 32 ГБ / 90 ГБ | 32 ГБ / 90 ГБ |
| **max_connections (оценка Backend RSS ~20 МБ)** | 120 (~2.3 ГБ) | 300 (~5.9 ГБ) | 500 (~9.8 ГБ) | 500 (~9.8 ГБ) | 500 (~9.8 ГБ) |
| **work_mem / maintenance_work_mem** | 10 МБ / 512 МБ | 16 МБ / 1 ГБ | 19 МБ / 2 ГБ | 19 МБ / 2 ГБ | 19 МБ / 2 ГБ |
| **autovacuum_worker_slots / max_workers** | 16 / 10 | 16 / 12 | 24 / 16 | 24 / 16 | 24 / 16 |
| **autovacuum_work_mem (пиковая сумма)** | 128 МБ (1.25 ГБ) | 320 МБ (3.75 ГБ) | 480 МБ (7.50 ГБ) | 480 МБ (7.50 ГБ) | 480 МБ (7.50 ГБ) |
| **autovacuum_naptime -\> интервал лаунчера** | 30 с -\> 3,000 мс | 30 с -\> 300 мс | 60 с -\> 120 мс | 60 с -\> 120 мс | 60 с -\> 120 мс |
| **autovacuum_vacuum_scale_factor / cost_limit** | 0.02 / 1000 | 0.02 / 1500 | 0.02 / 2000 | 0.02 / 2000 | 0.02 / 2000 |
| **max_locks_per_transaction -\> слоты (shmem)** | 128 -\> 21.5k (~7.2 МБ) | 256 -\> 89.1k (~30 МБ) | 256 -\> 142.3k (~48 МБ) | 256 -\> 142.3k (~48 МБ) | 256 -\> 142.3k (~48 МБ) |
| **Файлы в base/ / пустой каталог на диске** | ~13.7k / 0.2 ГБ | ~121k / 2.1 ГБ | ~575k / 10.7 ГБ | ~565k / 10.7 ГБ | ~555k / 10.7 ГБ |
| **Оценка pgstat dshash shmem (worst-case)** | ~12 МБ | ~120 МБ | ~600 МБ | ~600 МБ | ~600 МБ |
| **max_files_per_process / LimitNOFILE / fs.file-max** | 1,000 / 65,536 / 524k | 2,000 / 65,536 / 1.5M | 4,096 / 131,072 / 5M | 4,096 / 131,072 / 5M | 4,096 / 131,072 / 5M |
| **WAL / Checkpoint / PITR (pgBackRest \>= 2.59.0)** | max_wal_size=4GB, checkpoint=15m, archive-async=y | max_wal_size=8GB, bundle=y, block=y | max_wal_size=16GB, bundle=y, block=y, process-max=8 | 4 независимых stanza (1 stanza = 1 клетка) | 10 независимых stanza (1 stanza = 1 клетка) |
| **Слой пулинга** | Нет (Direct PG 19) | PgBouncer \>= 1.26.1 | PgBouncer (so_reuseport) или Odyssey 1.5 | Odyssey 1.5 / PgBouncer + Local Socket Pooler | Odyssey 1.5 / Supavisor + Local Socket Pooler |

Превышение порога в 500 БД на одном узле PostgreSQL 19 создаёт нелинейную операционную деградацию. При размещении 2,000 или 5,000 БД на одном сервере число файлов в base/ достигает ~2.26 млн и ~5.65 млн (раздувая dentry-кэш ОС, число fsync при checkpoint и время построения манифестов бэкапа), pgstat dshash вырастает до ~2.34–5.86 ГБ, лаунчер autovacuum при naptime=60s запускает проверку каждые 30 мс и 12 мс соответственно<sup>4</sup>, минимальный пул в 1 соединение на БД требует 2,000–5,000 бэкендов, а отказ узла или физический PITR затрагивает 100% клиентской базы<sup>4</sup>.

### 1.3 Профиль postgresql.conf и PITR (pgBackRest \>= 2.59.0) для PG 19

Для Docker-контейнеров PostgreSQL 18/19 том обязан монтироваться строго в /var/lib/postgresql с PGDATA=/var/lib/postgresql/19/docker и shm_size \>= 40g на 128 ГБ узле (дефолтные 64 МБ /dev/shm в Docker приводят к падению при росте разделяемой памяти)<sup>68</sup>. Перед повышением max_locks_per_transaction на primary параметр обязан быть поднят на всех hot standby, иначе репликация остановится с паузой recovery<sup>57</sup>.

> Ini, TOML
>
> \# /etc/postgresql/19/flexcrm-cell.conf (профиль 128 GB RAM / 32 vCPU / NVMe, до 500 БД)\
> data_directory = '/var/lib/postgresql/19/docker'\
> listen_addresses = '0.0.0.0'\
> port = 5432\
> max_connections = 500\
> superuser_reserved_connections = 10\
> max_worker_processes = 16\
> max_prepared_transactions = 0\
> \
> \# Память и планировщик\
> shared_buffers = '32GB'\
> huge_pages = try\
> effective_cache_size = '90GB'\
> work_mem = '19MB'\
> hash_mem_multiplier = 2.0\
> maintenance_work_mem = '2GB'\
> autovacuum_work_mem = '480MB'\
> temp_file_limit = '20GB'\
> jit = off \# PG 19 default: off, исключает спайки в OLTP\
> default_toast_compression = 'lz4' \# PG 19 default\
> \
> \# PG 18/19 AIO и дисковый I/O (NVMe)\
> io_method = 'io_uring' \# fallback: 'worker' (io_min_workers=4, io_max_workers=16)\
> effective_io_concurrency = 64\
> random_page_cost = 1.1\
> max_files_per_process = 4096\
> \
> \# Блокировки и статистика\
> max_locks_per_transaction = 256 \# Поднимать на standby строго ДО primary\
> max_pred_locks_per_transaction = 128\
> deadlock_timeout = '1s'\
> log_lock_waits = on \# PG 19 default\
> stats_fetch_consistency = 'none' \# Без кэширования снимков pg_stat при мониторинге 500 БД\
> \
> \# Autovacuum (PG 19 scoring + параллельный vacuum индексов)\
> autovacuum = on\
> track_counts = on\
> autovacuum_worker_slots = 24 \# Статический резерв слотов (PG 18+)\
> autovacuum_max_workers = 16 \# Меняется через SIGHUP \<= autovacuum_worker_slots\
> autovacuum_max_parallel_workers = 2 \# PG 19: параллельная обработка индексов\
> autovacuum_naptime = '60s' \# 60s / 500 DB = 120ms/DB без перегрузки лаунчера\
> autovacuum_vacuum_scale_factor = 0.02\
> autovacuum_vacuum_threshold = 50\
> autovacuum_analyze_scale_factor = 0.02\
> autovacuum_analyze_threshold = 50\
> autovacuum_vacuum_cost_delay = '1ms'\
> autovacuum_vacuum_cost_limit = 2000\
> autovacuum_freeze_score_weight = 1.5 \# PG 19: приоритет anti-wraparound\
> log_autovacuum_min_duration = '1s'\
> log_autoanalyze_min_duration = '5s' \# PG 19: раздельный лог долгих ANALYZE\
> \
> \# WAL, Checkpoint, Репликация и PITR\
> wal_level = 'replica' \# PG 19 автоматически активирует effective_wal_level='logical' при создании слота\
> wal_compression = 'zstd'\
> max_wal_size = '16GB'\
> min_wal_size = '4GB'\
> checkpoint_timeout = '15min'\
> checkpoint_completion_target = 0.9\
> max_wal_senders = 16\
> max_replication_slots = 32\
> max_slot_wal_keep_size = '50GB' \# Защита диска от брошенного логического слота\
> wal_sender_shutdown_timeout = '30s' \# PG 19: ограничение ожидания реплик при остановке\
> archive_mode = on\
> archive_command = 'pgbackrest --stanza=cell01 archive-push %p'\
> archive_timeout = 60

Для физического PITR на узле с ~575,000 мелких файлов целевым инструментом выступает pgBackRest \>= 2.59.0 (поддержка PostgreSQL 19 добавлена с 2.59.0<sup>71</sup>). Опции repo1-bundle=y (упаковка мелких файлов в бандлы для исключения сотен тысяч S3 PUT-запросов), repo1-block=y (блочные инкременты) и archive-async=y (асинхронная пакетная выгрузка WAL через локальный spool) обязательны<sup>73</sup>. При альтернативном использовании WAL-G обязательны WALG_WITHOUT_FILES_METADATA=true (снижает расход RAM при \> 100k файлов) и database composer mode для частичного восстановления<sup>78</sup>.

> Ini, TOML
>
> \# /etc/pgbackrest/pgbackrest.conf (1 stanza на 1 PG-клетку)\
> \[global\]\
> repo1-type=s3\
> repo1-path=/pgbackrest/cell01\
> repo1-s3-bucket=flexcrm-pg-backups\
> repo1-cipher-type=aes-256-cbc\
> repo1-retention-full=4\
> repo1-retention-diff=14\
> repo1-bundle=y\
> repo1-block=y\
> compress-type=zst\
> compress-level=3\
> process-max=8\
> archive-async=y\
> spool-path=/var/spool/pgbackrest\
> archive-push-queue-max=40GiB\
> archive-push-batch-size=1GiB\
> start-fast=y\
> \
> \[cell01\]\
> pg1-path=/var/lib/postgresql/19/docker\
> pg1-port=5432\
> pg1-socket-path=/var/run/postgresql

### 1.4 Поэтапный план пулинга, измеримые триггеры и снятие цены pm.max_requests=1

#### Stage 0 (MVP, 1–50 БД): прямой PostgreSQL 19 без пулера и гигиена Laravel 13.8

В День 1 демон пулера не разворачивается, но приложение с первого коммита соблюдает 6 инвариантов совместимости с pool_mode = transaction:

1.  На всех runtime-соединениях выставлены Pdo\Pgsql::ATTR_DISABLE_PREPARES =\> true (актуальная константа PHP 8.5/8.6 взамен deprecated PDO::PGSQL_ATTR_DISABLE_PREPARES<sup>79</sup>) и PDO::ATTR_PERSISTENT =\> false (исключает утечки открытых транзакций, search_path и сессионных блокировок<sup>2</sup>).

2.  Все контекстные GUC (search_path, flexcrm.\*) задаются пакетированным SELECT pg_catalog.set_config(..., true) строго внутри транзакции TenantSqlTransaction и после опционального SET TRANSACTION ISOLATION LEVEL<sup>81</sup>.

3.  Сессионные pg_advisory_lock запрещены (гейт V3); допустимы только транзакционные pg_try_advisory_xact_lock / pg_advisory_xact_lock<sup>82</sup>.

4.  Запрещены LISTEN/NOTIFY и сессионные TEMP TABLE на runtime-соединениях (временные таблицы — только ON COMMIT DROP внутри TX).

5.  Внутри открытых транзакций БД запрещён любой внешний сетевой I/O (HTTP, Redis, S3, SMTP; гейт V4).

6.  Логические каналы DSN разделены с Дня 1 в config/database.php (в Stage 0 все три указывают на порт 5432, в Stage 1 первые два без изменения кода переводятся на порт пулера 6432): tenant_http (DB_TENANT_HTTP_PORT, роль crm_runtime), tenant_queue (DB_TENANT_QUEUE_PORT, роль crm_queue_runtime) и tenant_direct (DB_TENANT_DIRECT_PORT, всегда прямой порт 5432 под \*\_migrator / \*\_maintenance / flexcrm_archiver для CREATE/DROP DATABASE, DDL, pg_dump и logical replication).

> PHP
>
> // config/database.php (фрагмент Stage 0..2 connection hygiene для Laravel 13.8 + PHP 8.6)\
> 'tenant_http' =\> \[\
> 'driver' =\> 'tenant-guarded-pgsql',\
> 'host' =\> env('DB_TENANT_HTTP_HOST', '127.0.0.1'),\
> 'port' =\> (int) env('DB_TENANT_HTTP_PORT', 5432), // Stage 1 -\> 6432; Stage 2 -\> unix socket\
> 'username' =\> env('DB_TENANT_HTTP_USER', 'crm_runtime'),\
> 'password' =\> env('DB_TENANT_HTTP_PASSWORD'),\
> 'charset' =\> 'utf8',\
> 'sslmode' =\> env('DB_TENANT_HTTP_SSLMODE', 'require'),\
> 'options' =\> \[\
> \PDO::ATTR_PERSISTENT =\> false,\
> \PDO::ATTR_EMULATE_PREPARES =\> false,\
> \Pdo\Pgsql::ATTR_DISABLE_PREPARES =\> true,\
> \PDO::ATTR_ERRMODE =\> \PDO::ERRMODE_EXCEPTION,\
> \],\
> \],\
> 'tenant_direct' =\> \[\
> 'driver' =\> 'pgsql',\
> 'host' =\> env('DB_TENANT_DIRECT_HOST', '127.0.0.1'),\
> 'port' =\> (int) env('DB_TENANT_DIRECT_PORT', 5432), // СТРОГО без пулера!\
> 'username' =\> env('DB_TENANT_DIRECT_USER', 'org_migrator'),\
> 'password' =\> env('DB_TENANT_DIRECT_PASSWORD'),\
> 'charset' =\> 'utf8',\
> 'sslmode' =\> 'verify-full',\
> 'options' =\> \[\
> \PDO::ATTR_PERSISTENT =\> false,\
> \Pdo\Pgsql::ATTR_DISABLE_PREPARES =\> true,\
> \],\
> \],

**Измеримые триггеры включения Stage 1 (достаточно срабатывания любого одного):** число активных БД acc\_\<hex\> на узле достигло **50**; пик соединений в pg_stat_activity превысил **65%** от max_connections на окне 5 мин; темп новых подключений превысил **80 conn/sec**; веб-слой масштабирован до **\>= 2 хостов PHP-FPM** (суммарно \> 100 воркеров).

#### Stage 1 (50–500 БД): PgBouncer \>= 1.26.1 и Yandex Odyssey \>= 1.5.0

Чтобы исключить взрыв соединений (pool_size x N_databases) на 500 БД, жёстко фиксируется min_pool_size = 0, малый default_pool_size = 6 для HTTP и 2 для queue-воркеров, reserve_pool_size = 2, max_db_connections = 10 (внимание: в PgBouncer max_db_connections = 0 означает **отсутствие лимита**, а не запрет подключений<sup>38</sup>!) и короткие таймауты сворачивания простаивающих бэкендов и пулов (server_idle_timeout = 45, autodb_idle_timeout = 300, pool_idle_timeout = 600<sup>3</sup>). Доступ к template_flexcrm_vN закрывается на уровне самого PostgreSQL 19 через ALLOW_CONNECTIONS = false (и отсутствие CONNECT у runtime-ролей).

> Ini, TOML
>
> \# /etc/pgbouncer/pgbouncer-cell01.ini (PgBouncer \>= 1.26.1, Stage 1)\
> \[databases\]\
> ; Wildcard-маршрутизация для всех acc\_\<hex\> (template-БД запечатаны через PG ALLOW_CONNECTIONS=false)\
> \* = host=127.0.0.1 port=5432 max_db_connections=10\
> \
> \[users\]\
> ; Разделение квот HTTP-трафика и фоновых очередей предотвращает starvation HTTP\
> crm_runtime = pool_size=6 reserve_pool_size=2 max_user_connections=360 query_wait_timeout=15\
> crm_queue_runtime = pool_size=2 reserve_pool_size=1 max_user_connections=90 query_wait_timeout=30\
> \
> \[pgbouncer\]\
> listen_addr = 0.0.0.0\
> listen_port = 6432\
> unix_socket_dir = /run/pgbouncer\
> unix_socket_mode = 0660\
> so_reuseport = 1\
> peer_id = 1\
> \
> auth_type = scram-sha-256\
> auth_file = /etc/pgbouncer/userlist.txt\
> server_tls_sslmode = prefer\
> client_tls_sslmode = require\
> client_tls_cert_file = /etc/pgbouncer/tls/server.crt\
> client_tls_key_file = /etc/pgbouncer/tls/server.key\
> \
> pool_mode = transaction\
> max_client_conn = 10000\
> default_pool_size = 6\
> min_pool_size = 0\
> reserve_pool_size = 2\
> reserve_pool_timeout = 1.0\
> max_db_connections = 10\
> max_db_client_connections = 200\
> \
> ; Агрессивное освобождение спящих БД и пулов (против pool_size \* N)\
> server_idle_timeout = 45\
> server_lifetime = 3600\
> autodb_idle_timeout = 300\
> pool_idle_timeout = 600\
> client_idle_timeout = 120\
> client_login_timeout = 15\
> \
> ; Совместимость с PG 19 + ATTR_DISABLE_PREPARES и обход багов search_path в PgBouncer 1.26.0/1.26.1\
> max_prepared_statements = 0\
> disable_pqexec = 1\
> server_reset_query = DISCARD ALL\
> server_reset_query_always = 0\
> ignore_startup_parameters = extra_float_digits, search_path\
> application_name_add_host = 1\
> \
> \[peers\]\
> ; При запуске 2..4 процессов PgBouncer с so_reuseport=1 на многоядерном узле\
> 1 = host=/run/pgbouncer-p1 port=6432\
> 2 = host=/run/pgbouncer-p2 port=6432

При высокой доле TLS-рукопожатий (\> 500 conn/sec на клетку) вместо нескольких процессов PgBouncer разворачивается многопоточный Yandex Odyssey \>= 1.5.0 (конфиг использует только верифицированные директивы Odyssey<sup>41</sup>; для online restart через SIGUSR2 используются строго TCP-листенеры без unix_socket_dir<sup>49</sup>).

> Terraform
>
> \# /etc/odyssey/odyssey-cell01.conf (Yandex Odyssey \>= 1.5.0)\
> daemonize no\
> pid_file "/run/odyssey/odyssey.pid"\
> locks_dir "/run/odyssey/locks"\
> \
> workers 4\
> resolvers 2\
> cache_coroutine 2048\
> coroutine_stack_size 8\
> readahead 8192\
> nodelay yes\
> keepalive 15\
> bindwith_reuseport yes\
> client_max 15000\
> client_max_routing 256\
> \
> listen {\
> host "0.0.0.0"\
> port 6432\
> backlog 4096\
> tls "require"\
> tls_cert_file "/etc/odyssey/tls/server.crt"\
> tls_key_file "/etc/odyssey/tls/server.key"\
> client_login_timeout 15000\
> }\
> \
> storage "pg19_cell01" {\
> type "remote"\
> host "127.0.0.1"\
> port 5432\
> server_max_routing 16\
> }\
> \
> storage "local" {\
> type "local"\
> }\
> \
> database "console" {\
> user "odyssey_admin" {\
> authentication "scram-sha-256"\
> password "\<managed_admin_secret\>"\
> storage "local"\
> pool "session"\
> }\
> }\
> \
> \# Явная блокировка template-БД на уровне роутера (дополняет PG ALLOW_CONNECTIONS=false)\
> database "template_flexcrm_v1" {\
> user default {\
> authentication "block"\
> storage "pg19_cell01"\
> pool "transaction"\
> }\
> }\
> \
> \# Динамическая маршрутизация всех acc\_\<hex\>\
> database default {\
> user "crm_runtime" {\
> authentication "scram-sha-256"\
> password "\<managed_runtime_secret\>"\
> storage "pg19_cell01"\
> pool "transaction"\
> pool_size 6\
> pool_timeout 15000\
> pool_ttl 45\
> pool_discard no\
> pool_cancel yes\
> pool_rollback yes\
> pool_reserve_prepared_statement no\
> client_max 200\
> }\
> user "crm_queue_runtime" {\
> authentication "scram-sha-256"\
> password "\<managed_queue_secret\>"\
> storage "pg19_cell01"\
> pool "transaction"\
> pool_size 2\
> pool_timeout 30000\
> pool_ttl 45\
> pool_discard no\
> pool_cancel yes\
> pool_rollback yes\
> pool_reserve_prepared_statement no\
> client_max 100\
> }\
> }

#### Stage 2 (500–5,000 БД): Multi-Cell Routing и снятие цены pm.max_requests=1

**Измеримые триггеры выделения новой PG-клетки (tenant_pg_clusters) и перехода в Stage 2:** заполнение текущей клетки достигло **\>= 420 БД** (84% от потолка 500) или \>= 500,000 файлов в base/; p95 утилизации IOPS/CPU узла превышает **70%** в течение 7 дней; суммарный трафик PHP-FPM при pm.max_requests=1 превышает **300 req/s** на один пулер.

При pm.max_requests=1 каждый HTTP-запрос создаёт новое PDO-соединение. По данным профилирования PHP-FPM + PostgreSQL (Gold Lapel), прямое подключение стоит ~3.5 мс (TCP ~0.1 мс, fork() бэкенда ~0.5 мс, TLS ~1.5 мс, SCRAM-SHA-256 ~1.0 мс плюс startup), тогда как локальный Unix-socket к пулеру укладывается в **0.1–0.3 мс** (~0.2 мс с выдачей прогретого бэкенда, экономия ~3.2–3.4 мс на запрос<sup>2</sup>). По расчётной модели, на 1,500 RPS прямое подключение сжигает ~2.7 vCPU на одних рукопожатиях<sup>4</sup>.

> Фрагмент кода
>
> flowchart LR\
> FPM\["PHP-FPM Worker (pm.max_requests=1)"\] --\>\|"Unix Socket (/run/pgbouncer, 0.1-0.3ms, no TLS)"\| LP\["Local PgBouncer Sidecar (per FPM host)"\]\
> LP --\>\|"Persistent TLS + SCRAM Pool (server_tls_sslmode=verify-full)"\| CP1\["Cell 01 Odyssey / PgBouncer (port 6432)"\]\
> LP --\>\|"Persistent TLS + SCRAM Pool"\| CP2\["Cell 02..10 Odyssey / PgBouncer (port 6432)"\]\
> CP1 --\>\|"Transaction Pool (\<=500 PG conns)"\| PG1\["PG 19 Cell 01 (\<=500 acc\_\* DBs)"\]\
> CP2 --\>\|"Transaction Pool (\<=500 PG conns)"\| PG2\["PG 19 Cell 02..10 (\<=500 acc\_\* DBs)"\]\
> MIG\["Fleet Migrator / Provisioner / pg_dump"\] --\>\|"Direct Non-Pooled PDO (port 5432)"\| PG1\
> MIG --\>\|"Direct Non-Pooled PDO (port 5432)"\| PG2

В **Stage 2A** (полное сохранение poison-safety tenant v1 и pm.max_requests=1) на каждом веб-хосте работает локальный PgBouncer sidecar без TCP-листенера (listen_addr не задан, только unix_socket_dir = /run/pgbouncer, unix_socket_mode = 0660, pool_mode = transaction, min_pool_size = 0, server_idle_timeout = 30). Sidecar принимает локальные подключения от www-data и держит переиспользуемые зашифрованные каналы (server_tls_sslmode = verify-full, server_tls_ca_file = /etc/pgbouncer/ca.crt) до клеточных пулеров по клеткам (cell01..cell10). В **Stage 2B** (эволюция axiomasoft/tenant v2) возможен переход на pm.max_requests = 500 с механизмом PoisonExitTrap: воркер переиспользуется только при подтверждённом cleanRestore === true (0 открытых TX, пустой WeakMap, чистый контейнер); при любом флаге PoisonMonitor воркер посылает себе SIGQUIT после завершения текущего ответа.

## 2. Дизайн Upstream-PR PR-T1 в axiomasoft/tenant и L2 OrgScopeFacility

### 2.1 Продуктово-нейтральная спецификация PR-T1 (DatabaseFacility Multi-Schema)

Изменение PR-T1 в axiomasoft/tenant-postgres и axiomasoft/tenant-laravel не содержит упоминаний FlexCRM, компаний или холдингов и полностью переиспользуется в FlexCMS. Статический конфиг хоста config/tenant.php дополняется декларативной секцией search_path:

> PHP
>
> // config/tenant.php (статическая конфигурация хоста — никогда не читается из tenant route payload)\
> 'facilities' =\> \[\
> 'database' =\> \[\
> 'driver_guard' =\> 'tenant-guarded-pgsql',\
> 'connection' =\> 'tenant',\
> 'binding_table' =\> 'public.tenant_binding',\
> 'search_path' =\> \[\
> 'schemas' =\> \['org', 'access', 'crm', 'tasks', 'office_ops', 'commerce', 'files', 'comms', 'social', 'audit', 'ai', 'integration', 'ext'\],\
> 'include_public' =\> false, // default: true если schemas пуст (100% обратная совместимость)\
> 'append_pg_temp_last' =\> true, // обязательная защита от pg_temp shadowing\
> 'apply_mode' =\> 'session', // 'session' \| 'skip_if_role_default'\
> \],\
> \],\
> \],

Драйвер tenant-guarded-pgsql сохраняет обязательное вырезание ключей url, read, write, connect_via\_\*, server_options, search_path и schema из динамического массива подключения тенанта, принимая схему поиска исключительно через неизменяемый объект SchemaSearchPath из статического конфига хоста. Валидатор проверяет каждое имя строго по regex /^\[a-z\_\]\[a-z0-9\_\]{0,62}\$/, отвергает любые системные имена с префиксом pg\_\* и information_schema, экранирует идентификаторы через Pdo\Pgsql::escapeIdentifier()<sup>79</sup> и принудительно дописывает pg_temp **последним** элементом (без явного pg_temp PostgreSQL ищет временную схему первой, что позволяет подменять таблицы и функции<sup>85</sup>). Схема pg_catalog в список не включается, поэтому PostgreSQL всегда неявно ищет pg_catalog первой<sup>86</sup>.

PostgresBindingVerifier::verify() обязан исполнять все три проверки полностью квалифицированными именами независимо от активного search_path:

1.  SELECT rolsuper, rolbypassrls, rolcreatedb, rolcreaterole, rolreplication FROM pg_catalog.pg_roles WHERE rolname = current_user; — все 5 флагов обязаны быть false.

2.  SELECT pg_catalog.has_table_privilege(current_user, 'public.tenant_binding', 'INSERT, UPDATE, DELETE, TRUNCATE'); — обязан вернуть false.

3.  SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding; — ровно 1 строка, protocol = 'tenant.binding/1', owner_id = 'tenant-postgres', точное совпадение resource_ref, incarnation и recovery_generation.

В DatabaseFacility::restore() перед сбросом выполняется проверка открытых транзакций (poison-on-restore при previous()-\>kind === 'missing' && transactionLevel() \> 0), затем сброс SET search_path TO pg_catalog, pg_temp; (если сокет переиспользуется) и purge()/disconnect() тенантного соединения.

> PHP
>
> \<?php\
> declare(strict_types=1);\
> \
> namespace Axiomasoft\TenantPostgres\Config;\
> \
> final readonly class SchemaSearchPath\
> {\
> private const string IDENTIFIER_REGEX = '/^\[a-z\_\]\[a-z0-9\_\]{0,62}\$/';\
> \
> /\*\* @param list\<string\> \$schemas \*/\
> public function \_\_construct(\
> public array \$schemas,\
> public bool \$includePublic = false,\
> public bool \$appendPgTempLast = true,\
> ) {\
> if (\$schemas === \[\] && !\$includePublic) {\
> throw new \InvalidArgumentException('Search path must contain at least one schema or public.');\
> }\
> \$seen = \[\];\
> foreach (\$schemas as \$schema) {\
> if (!preg_match(self::IDENTIFIER_REGEX, \$schema)) {\
> throw new \InvalidArgumentException("Invalid schema identifier: {\$schema}");\
> }\
> if (str_starts_with(\$schema, 'pg\_') \|\| \$schema === 'information_schema') {\
> throw new \InvalidArgumentException("Reserved schema forbidden in config list: {\$schema}");\
> }\
> if (isset(\$seen\[\$schema\])) {\
> throw new \InvalidArgumentException("Duplicate schema in search_path: {\$schema}");\
> }\
> \$seen\[\$schema\] = true;\
> }\
> }\
> \
> public function toSqlLiteral(\PDO \$pdo): string\
> {\
> \$parts = array_map(\
> static fn (string \$s): string =\> \$pdo instanceof \Pdo\Pgsql\
> ? \$pdo-\>escapeIdentifier(\$s)\
> : '"' . str_replace('"', '""', \$s) . '"',\
> \$this-\>schemas,\
> );\
> if (\$this-\>includePublic && !in_array('public', \$this-\>schemas, true)) {\
> \$parts\[\] = '"public"';\
> }\
> if (\$this-\>appendPgTempLast) {\
> \$parts\[\] = 'pg_temp';\
> }\
> return implode(', ', \$parts);\
> }\
> }

### 2.2 Контракт OrgScopeExtensionDecoder и OrgScopeFacility (product-stage)

Контекст Level 2 передаётся через Selection::tenant($`isolationIdentity,\lbrack`$orgExt\]) (Selection::central() расширений не принимает) в виде ExtensionRef(type: 'flexcrm:org_scope', version: 1, required: true, refs: ...). Все 5 пар ключей укладываются в лимиты axiomasoft/tenant (1..16 camelCase пар, длина значения \<= 48 Б):

| **Ключ refs** | **Формат / Валидация** | **Макс. размер** | **Назначение** |
|----|----|----|----|
| companyId | UUIDv7 (^\[0-9a-f-\]{36}\$) или nil UUID для system | 36 Б | Активная компания или корень поддерева холдинга |
| companyMode | scoped, holding_subtree, holding_all, system | 15 Б | Режим видимости L2 RLS |
| activeRoleId | UUIDv7 или литерал system | 36 Б | Активная роль RBAC в рамках компании |
| orgEpoch | Беззнаковое целое decimal (^\[1-9\]\[0-9\]{0,19}\$) | 20 Б | Монотонная версия дерева (org.org_tree_meta.org_epoch) |
| actorId | UUIDv7 (cp_identities.id) или nil UUID для system | 36 Б | Глобальный идентификатор актора (Н1) |

Порядок исполнения в SafeTenantRuntime строго детерминирован: resource facilities (DatabaseFacility, CacheFacility) -\> verifyBinding() (PostgresBindingVerifier) -\> product facilities (OrgScopeFacility) -\> ExtensionDecoder::validate().

> PHP
>
> \<?php\
> declare(strict_types=1);\
> \
> namespace FlexCRM\OrgStructure\Tenancy;\
> \
> use Axiomasoft\Tenant\Contracts\Facility;\
> use Axiomasoft\Tenant\Contracts\FrameContext;\
> use Axiomasoft\Tenant\Contracts\Selection;\
> use Axiomasoft\Tenant\Extension\ExtensionRef;\
> use Axiomasoft\Tenant\Runtime\PoisonMonitor;\
> use Illuminate\Database\DatabaseManager;\
> \
> enum CompanyMode: string\
> {\
> case Scoped = 'scoped';\
> case HoldingSubtree = 'holding_subtree';\
> case HoldingAll = 'holding_all';\
> case System = 'system';\
> }\
> \
> final readonly class DecodedOrgScope\
> {\
> public function \_\_construct(\
> public string \$companyId,\
> public CompanyMode \$companyMode,\
> public string \$activeRoleId,\
> public int \$orgEpoch,\
> public string \$actorId,\
> ) {}\
> }\
> \
> final readonly class OrgScopeExtensionDecoder\
> {\
> private const string UUID_REGEX = '/^\[0-9a-f\]{8}-\[0-9a-f\]{4}-\[0-9a-f\]{4}-\[0-9a-f\]{4}-\[0-9a-f\]{12}\$/';\
> private const array ALLOWED_KEYS = \['companyId', 'companyMode', 'activeRoleId', 'orgEpoch', 'actorId'\];\
> \
> public function decode(ExtensionRef \$ext): DecodedOrgScope\
> {\
> if (\$ext-\>type !== 'flexcrm:org_scope' \|\| \$ext-\>version !== 1 \|\| !\$ext-\>required) {\
> throw new \InvalidArgumentException('Unsupported or non-required org_scope ExtensionRef.');\
> }\
> \$refs = \$ext-\>refs;\
> if (array_diff(array_keys(\$refs), self::ALLOWED_KEYS) !== \[\] \|\| count(\$refs) !== 5) {\
> throw new \InvalidArgumentException('Invalid keys in flexcrm:org_scope ExtensionRef.');\
> }\
> foreach (\$refs as \$k =\> \$v) {\
> if (!is_string(\$v) \|\| strlen(\$v) \> 48) {\
> throw new \InvalidArgumentException("ExtensionRef value exceeds 48B limit for key: {\$k}");\
> }\
> }\
> \$mode = CompanyMode::from(\$refs\['companyMode'\]);\
> foreach (\['companyId', 'actorId'\] as \$uuidKey) {\
> if (!preg_match(self::UUID_REGEX, \$refs\[\$uuidKey\])) {\
> throw new \InvalidArgumentException("Invalid UUID for {\$uuidKey}.");\
> }\
> }\
> if (\$refs\['activeRoleId'\] !== 'system' && !preg_match(self::UUID_REGEX, \$refs\['activeRoleId'\])) {\
> throw new \InvalidArgumentException('Invalid activeRoleId.');\
> }\
> if (!preg_match('/^\[1-9\]\[0-9\]{0,18}\$/', \$refs\['orgEpoch'\])) {\
> throw new \InvalidArgumentException('Invalid orgEpoch.');\
> }\
> \
> return new DecodedOrgScope(\
> companyId: \$refs\['companyId'\],\
> companyMode: \$mode,\
> activeRoleId: \$refs\['activeRoleId'\],\
> orgEpoch: (int) \$refs\['orgEpoch'\],\
> actorId: \$refs\['actorId'\],\
> );\
> }\
> }\
> \
> final class OrgScopeFacility implements Facility\
> {\
> private const string EXT_TYPE = 'flexcrm:org_scope';\
> private const int EXT_VERSION = 1;\
> \
> /\*\* @var \WeakMap\<object, OrgScopeFrameState\> Fresh-instance state per frame \*/\
> private \WeakMap \$frames;\
> \
> /\*\* @var list\<ResolvedOrgScope\> Стек активных контекстов для вложенных фреймов \*/\
> private array \$stack = \[\];\
> \
> public function \_\_construct(\
> private readonly DatabaseManager \$db,\
> private readonly OrgScopeExtensionDecoder \$decoder,\
> private readonly VisibleCompaniesResolver \$resolver,\
> private readonly PoisonMonitor \$poisonMonitor,\
> private readonly OrgScopeContextHolder \$holder,\
> ) {\
> \$this-\>frames = new \WeakMap();\
> }\
> \
> public function stage(): string\
> {\
> return 'product';\
> }\
> \
> public function prepare(FrameContext \$frame, Selection \$selection): void\
> {\
> if (\$selection-\>isCentral()) {\
> \$this-\>frames\[\$frame-\>token()\] = OrgScopeFrameState::central(\$this-\>holder-\>current());\
> return;\
> }\
> \
> \$ext = \$selection-\>findRequiredExtension(self::EXT_TYPE, self::EXT_VERSION);\
> \$decoded = \$this-\>decoder-\>decode(\$ext);\
> \
> if (\$decoded-\>companyMode === CompanyMode::System && PHP_SAPI !== 'cli') {\
> throw new \DomainException('flexcrm.company_mode=system is forbidden outside CLI/Worker SAPI.');\
> }\
> \
> \$this-\>frames\[\$frame-\>token()\] = OrgScopeFrameState::prepared(\
> decoded: \$decoded,\
> previousScope: \$this-\>holder-\>current(),\
> );\
> }\
> \
> public function activate(FrameContext \$frame): void\
> {\
> \$state = \$this-\>frames\[\$frame-\>token()\] ?? throw new \LogicException('Frame not prepared.');\
> if (\$state-\>isCentral) {\
> \$this-\>holder-\>set(null);\
> return;\
> }\
> \
> \$resolved = \$this-\>resolver-\>resolve(\
> accountId: \$frame-\>isolationIdentity()-\>accountId(),\
> decoded: \$state-\>decoded,\
> );\
> \
> \$state-\>markActivated(\$resolved);\
> \$this-\>stack\[\] = \$resolved;\
> \$this-\>holder-\>set(\$resolved);\
> }\
> \
> public function verify(FrameContext \$frame): void\
> {\
> \$state = \$this-\>frames\[\$frame-\>token()\] ?? null;\
> if (\$state === null \|\| (!\$state-\>isCentral && \$state-\>resolved === null)) {\
> \$this-\>poisonMonitor-\>poison('ORG_SCOPE_VERIFY_FAILED');\
> throw new \RuntimeException('OrgScopeFacility verification failed: unactivated frame.');\
> }\
> if (!\$state-\>isCentral && \$this-\>holder-\>current() !== \$state-\>resolved) {\
> \$this-\>poisonMonitor-\>poison('ORG_SCOPE_HOLDER_DRIFT');\
> throw new \RuntimeException('OrgScopeContextHolder mismatch detected.');\
> }\
> }\
> \
> public function restore(FrameContext \$frame): void\
> {\
> \$state = \$this-\>frames\[\$frame-\>token()\] ?? null;\
> try {\
> // ConnectionHygiene::resetAll() пропускает активные TX -\> обязателен явный poison-on-restore\
> \$tenantConn = \$this-\>db-\>connection('tenant');\
> if (\$frame-\>previous()-\>kind === 'missing' && \$tenantConn-\>transactionLevel() \> 0) {\
> \$this-\>poisonMonitor-\>poison('OPEN_TX_ON_RESTORE', \[\
> 'tx_level' =\> \$tenantConn-\>transactionLevel(),\
> \]);\
> try {\
> while (\$tenantConn-\>transactionLevel() \> 0) {\
> \$tenantConn-\>rollBack();\
> }\
> } finally {\
> \$this-\>db-\>purge('tenant');\
> }\
> }\
> } finally {\
> if (\$state !== null && !\$state-\>isCentral) {\
> array_pop(\$this-\>stack);\
> }\
> \$this-\>holder-\>set(\$state?-\>previousScope);\
> unset(\$this-\>frames\[\$frame-\>token()\]);\
> }\
> }\
> }

При постановке фоновой задачи QueueContextBoundary сериализует isolationIdentity и ExtensionRef('flexcrm:org_scope', 1) в конверт tenant.context/1, подписанный HMAC-SHA256 отдельным ключом очереди (QUEUE_CONTEXT_HMAC_KEY), что блокирует подмену companyId или actorId в Redis. Воркер в activate() перепроверяет активность org_users.status = 'active' и членство в companyId; при устаревании orgEpoch пересчитывает visible_company_ids, а при отзыве пользователя завершает задачу исключением RevokedActorException. Для StreamedResponse и BinaryFileResponse точка входа приложения обязана вызывать ContextRequestBoundary::send(\$request, \$kernel), чтобы restore() выполнялся строго после закрытия потока ответа.

## 3. Полный PostgreSQL 19 DDL и L2 RLS-фреймворк (схема org)

### 3.1 Роли БД (S07), чистый public (V1) и SQL DDL схемы org

Для прохождения CI-гейта V1 все расширения размещаются в схеме ext. Роли flexcrm_archiver (для pg_dump / PgDumpArchiveStore), flexcrm_replicator (для логической репликации переноса \> 50 ГБ) и org_tree_reader (NOLOGIN, владелец функции резолва дерева под FORCE RLS) являются единственными не-суперпользовательскими ролями с BYPASSRLS и ограничены строго правом SELECT — это одновременно закрывает сбой pg_dump на FORCE ROW LEVEL SECURITY<sup>7</sup> и рекурсию SECURITY DEFINER на таблице org_companies<sup>5</sup>, сохраняя NOBYPASSRLS на всех \*\_runtime ролях.

> SQL
>
> -- =============================================================================\
> -- 0. Инициализация Golden Template DB (direct non-pooled PDO, superuser)\
> -- Рекомендуемый провайдер локали PG 19: LOCALE_PROVIDER='builtin', BUILTIN_LOCALE='PG_UNICODE_FAST'\
> -- =============================================================================\
> CREATE SCHEMA IF NOT EXISTS ext;\
> CREATE EXTENSION IF NOT EXISTS ltree SCHEMA ext;\
> CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;\
> CREATE EXTENSION IF NOT EXISTS pg_trgm SCHEMA ext;\
> CREATE EXTENSION IF NOT EXISTS vector SCHEMA ext;\
> \
> REVOKE CREATE ON SCHEMA public FROM PUBLIC;\
> REVOKE ALL ON SCHEMA ext FROM PUBLIC;\
> \
> -- =============================================================================\
> -- 1. Роли схемы org (4 роли S07) + 3 узкоспециализированные служебные роли\
> -- =============================================================================\
> CREATE ROLE org_owner NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;\
> CREATE ROLE org_migrator LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;\
> CREATE ROLE org_maintenance LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;\
> CREATE ROLE org_runtime LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;\
> \
> -- Специализированные роли вне HTTP/Worker runtime (только чтение):\
> CREATE ROLE org_tree_reader NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION BYPASSRLS;\
> CREATE ROLE flexcrm_archiver LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION BYPASSRLS;\
> CREATE ROLE flexcrm_replicator LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT REPLICATION BYPASSRLS;\
> \
> ALTER ROLE org_migrator SET statement_timeout = '60s';\
> ALTER ROLE org_migrator SET lock_timeout = '2s';\
> ALTER ROLE org_maintenance SET statement_timeout = '60s';\
> ALTER ROLE org_maintenance SET lock_timeout = '2s';\
> ALTER ROLE org_runtime SET statement_timeout = '5s';\
> ALTER ROLE org_runtime SET lock_timeout = '1s';\
> ALTER ROLE org_runtime SET idle_in_transaction_session_timeout = '10s';\
> ALTER ROLE org_runtime SET search_path = org, access, crm, tasks, office_ops, commerce, files, comms, social, audit, ai, integration, ext, pg_temp;\
> \
> GRANT org_owner TO org_migrator;\
> \
> CREATE SCHEMA org AUTHORIZATION org_owner;\
> REVOKE ALL ON SCHEMA org FROM PUBLIC;\
> GRANT USAGE ON SCHEMA ext TO org_owner, org_migrator, org_maintenance, org_runtime, org_tree_reader, flexcrm_archiver, flexcrm_replicator;\
> GRANT USAGE ON SCHEMA org TO org_migrator, org_maintenance, org_runtime, org_tree_reader, flexcrm_archiver, flexcrm_replicator;\
> GRANT CREATE ON SCHEMA org TO org_migrator;\
> \
> -- =============================================================================\
> -- 2. Таблицы схемы org (PostgreSQL 19, native uuidv7(), ltree + GiST)\
> -- =============================================================================\
> SET ROLE org_owner;\
> \
> -- 2.0 Монотонный счётчик эпохи дерева компаний (инвалидация кэша visible_company_ids)\
> CREATE TABLE org.org_tree_meta (\
> id smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),\
> org_epoch bigint NOT NULL DEFAULT 1,\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> INSERT INTO org.org_tree_meta (id, org_epoch) VALUES (1, 1) ON CONFLICT DO NOTHING;\
> \
> -- 2.1 Пользователи аккаунта (Н1: id === cp_identities.id; Н3: email CI partial unique, phone БЕЗ UNIQUE)\
> CREATE TABLE org.org_users (\
> id uuid PRIMARY KEY, -- БЕЗ DEFAULT: строго cp_identities.id (Н1)\
> email text NOT NULL CHECK (btrim(email) \<\> ''),\
> email_normalized text GENERATED ALWAYS AS (lower(btrim(email))) STORED,\
> phone text, -- Явно БЕЗ UNIQUE (Н3)\
> full_name text NOT NULL CHECK (btrim(full_name) \<\> ''),\
> avatar_url text,\
> locale text NOT NULL DEFAULT 'ru' CHECK (locale ~ '^\[a-z\]{2}(-\[A-Z\]{2})?\$'),\
> timezone text NOT NULL DEFAULT 'Europe/Moscow',\
> status text NOT NULL DEFAULT 'active'\
> CHECK (status IN ('invited', 'active', 'suspended', 'removed')),\
> profile_version bigint NOT NULL DEFAULT 1,\
> revocation_epoch bigint NOT NULL DEFAULT 0,\
> last_seen_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_org_users_email_active\
> ON org.org_users (email_normalized) WHERE deleted_at IS NULL;\
> CREATE INDEX idx_org_users_status_active\
> ON org.org_users (status, id) WHERE deleted_at IS NULL;\
> \
> -- 2.2 Компании / филиалы / корень холдинга (ltree + GiST; РФ ИНН/КПП/ОГРН ЯВНО БЕЗ UNIQUE)\
> CREATE TABLE org.org_companies (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> parent_company_id uuid REFERENCES org.org_companies (id) ON DELETE RESTRICT,\
> label text NOT NULL CHECK (label ~ '^c\_\[0-9a-f\]{32}\$'),\
> path ext.ltree NOT NULL,\
> kind text NOT NULL CHECK (kind IN ('holding_root', 'legal_entity', 'branch')),\
> name text NOT NULL CHECK (btrim(name) \<\> ''),\
> short_name text,\
> inn varchar(12) CHECK (inn IS NULL OR inn ~ '^\[0-9\]{10}(\[0-9\]{2})?\$'),\
> kpp varchar(9) CHECK (kpp IS NULL OR kpp ~ '^\[0-9\]{4}\[0-9A-Z\]{2}\[0-9\]{3}\$'),\
> ogrn varchar(15) CHECK (ogrn IS NULL OR ogrn ~ '^\[0-9\]{13}(\[0-9\]{2})?\$'),\
> is_holding_root boolean NOT NULL DEFAULT false,\
> is_primary boolean NOT NULL DEFAULT false,\
> is_read_only boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz,\
> CONSTRAINT uq_org_companies_label UNIQUE (label),\
> CONSTRAINT chk_org_companies_root_parent CHECK (\
> (is_holding_root = false) OR (parent_company_id IS NULL AND kind = 'holding_root')\
> )\
> );\
> CREATE UNIQUE INDEX uq_org_companies_holding_root\
> ON org.org_companies (is_holding_root) WHERE is_holding_root = true AND deleted_at IS NULL;\
> CREATE UNIQUE INDEX uq_org_companies_primary\
> ON org.org_companies (is_primary) WHERE is_primary = true AND deleted_at IS NULL;\
> CREATE INDEX idx_org_companies_path_gist\
> ON org.org_companies USING GIST (path ext.gist_ltree_ops(siglen = 64));\
> CREATE INDEX idx_org_companies_path_btree\
> ON org.org_companies USING BTREE (path);\
> CREATE INDEX idx_org_companies_parent\
> ON org.org_companies (parent_company_id) WHERE deleted_at IS NULL;\
> \
> -- 2.3 Членство пользователей в компаниях (отделено от RBAC-ролей схемы access)\
> CREATE TABLE org.org_company_members (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL REFERENCES org.org_companies (id) ON DELETE RESTRICT,\
> user_id uuid NOT NULL REFERENCES org.org_users (id) ON DELETE RESTRICT,\
> is_default boolean NOT NULL DEFAULT false,\
> joined_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz,\
> CONSTRAINT uq_org_company_members_pair UNIQUE (company_id, user_id)\
> );\
> CREATE INDEX idx_org_company_members_user\
> ON org.org_company_members (user_id, company_id) WHERE deleted_at IS NULL;\
> CREATE UNIQUE INDEX uq_org_company_members_user_default\
> ON org.org_company_members (user_id) WHERE is_default = true AND deleted_at IS NULL;\
> \
> -- 2.4 Отделы внутри компании (все индексы начинаются с company_id для Index Cond RLS)\
> CREATE TABLE org.org_departments (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL REFERENCES org.org_companies (id) ON DELETE RESTRICT,\
> parent_id uuid,\
> label text NOT NULL CHECK (label ~ '^d\_\[0-9a-f\]{32}\$'),\
> path ext.ltree NOT NULL,\
> name text NOT NULL CHECK (btrim(name) \<\> ''),\
> code text,\
> head_user_id uuid REFERENCES org.org_users (id) ON DELETE SET NULL,\
> sort_order integer NOT NULL DEFAULT 0,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz,\
> CONSTRAINT uq_org_departments_company_id UNIQUE (company_id, id),\
> CONSTRAINT uq_org_departments_company_label UNIQUE (company_id, label),\
> CONSTRAINT fk_org_departments_parent_same_company\
> FOREIGN KEY (company_id, parent_id) REFERENCES org.org_departments (company_id, id) ON DELETE RESTRICT\
> );\
> CREATE INDEX idx_org_departments_company_parent\
> ON org.org_departments (company_id, parent_id) WHERE deleted_at IS NULL;\
> CREATE INDEX idx_org_departments_company_path_gist\
> ON org.org_departments USING GIST (company_id ext.gist_uuid_ops, path ext.gist_ltree_ops(siglen = 64));\
> \
> -- 2.5 Членство пользователей в отделах (N:M, ровно 1 is_primary на пару (company_id, user_id))\
> CREATE TABLE org.org_department_members (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL REFERENCES org.org_companies (id) ON DELETE RESTRICT,\
> department_id uuid NOT NULL,\
> user_id uuid NOT NULL REFERENCES org.org_users (id) ON DELETE RESTRICT,\
> role text NOT NULL DEFAULT 'member' CHECK (role IN ('member', 'head', 'deputy')),\
> is_primary boolean NOT NULL DEFAULT false,\
> joined_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_org_dept_members_pair UNIQUE (department_id, user_id),\
> CONSTRAINT fk_org_dept_members_dept_same_company\
> FOREIGN KEY (company_id, department_id) REFERENCES org.org_departments (company_id, id) ON DELETE CASCADE\
> );\
> CREATE UNIQUE INDEX uq_org_dept_members_primary_per_company\
> ON org.org_department_members (company_id, user_id) WHERE is_primary = true;\
> CREATE INDEX idx_org_dept_members_company_user\
> ON org.org_department_members (company_id, user_id, department_id);\
> \
> -- 2.6 Приглашения (Н4: delivery_email строго транспорт доставки, не ключ связки)\
> CREATE TABLE org.org_invitations (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL REFERENCES org.org_companies (id) ON DELETE CASCADE,\
> delivery_email text NOT NULL CHECK (btrim(delivery_email) \<\> ''),\
> token_hash bytea NOT NULL UNIQUE CHECK (octet_length(token_hash) = 32),\
> intended_role_id uuid NOT NULL,\
> department_id uuid,\
> invited_by_user_id uuid NOT NULL REFERENCES org.org_users (id) ON DELETE RESTRICT,\
> accepted_by_identity_id uuid,\
> status text NOT NULL DEFAULT 'pending'\
> CHECK (status IN ('pending', 'accepted', 'revoked', 'expired')),\
> expires_at timestamptz NOT NULL,\
> accepted_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT fk_org_invitations_dept_same_company\
> FOREIGN KEY (company_id, department_id) REFERENCES org.org_departments (company_id, id) ON DELETE SET NULL\
> );\
> CREATE INDEX idx_org_invitations_company_status\
> ON org.org_invitations (company_id, status, expires_at);\
> \
> -- 2.7 Настройки с каскадом user -\> company -\> account\
> CREATE TABLE org.org_settings (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> scope_level text NOT NULL CHECK (scope_level IN ('account', 'company', 'user')),\
> company_id uuid REFERENCES org.org_companies (id) ON DELETE CASCADE,\
> user_id uuid REFERENCES org.org_users (id) ON DELETE CASCADE,\
> setting_key text NOT NULL CHECK (setting_key ~ '^\[a-z0-9\]\[a-z0-9.\_-\]{1,127}\$'),\
> value_json jsonb NOT NULL,\
> is_sensitive boolean NOT NULL DEFAULT false,\
> updated_by uuid REFERENCES org.org_users (id) ON DELETE SET NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_org_settings_scope_consistency CHECK (\
> (scope_level = 'account' AND company_id IS NULL AND user_id IS NULL) OR\
> (scope_level = 'company' AND company_id IS NOT NULL AND user_id IS NULL) OR\
> (scope_level = 'user' AND company_id IS NOT NULL AND user_id IS NOT NULL)\
> )\
> );\
> CREATE UNIQUE INDEX uq_org_settings_account ON org.org_settings (setting_key) WHERE scope_level = 'account';\
> CREATE UNIQUE INDEX uq_org_settings_company ON org.org_settings (company_id, setting_key) WHERE scope_level = 'company';\
> CREATE UNIQUE INDEX uq_org_settings_user ON org.org_settings (company_id, user_id, setting_key) WHERE scope_level = 'user';\
> \
> -- 2.8 Локальный Ed25519-снимок тарифов Tariffler (0 запросов к Control Plane в hot path)\
> CREATE TABLE org.org_entitlement_cache (\
> id smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),\
> base_plan_version text NOT NULL,\
> org_mode text NOT NULL CHECK (org_mode IN ('single', 'holding')),\
> vertical_slots jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> quotas jsonb NOT NULL DEFAULT '{}'::jsonb,\
> policy_epoch bigint NOT NULL,\
> grace_until timestamptz,\
> payload_jcs text NOT NULL,\
> signature_ed25519 bytea NOT NULL CHECK (octet_length(signature_ed25519) = 64),\
> signing_key_id text NOT NULL,\
> issued_at timestamptz NOT NULL,\
> expires_at timestamptz NOT NULL,\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> \
> -- =============================================================================\
> -- 3. Матрица GRANT / REVOKE\
> -- =============================================================================\
> REVOKE ALL ON ALL TABLES IN SCHEMA org FROM PUBLIC;\
> GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA org TO org_runtime;\
> GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA org TO org_maintenance;\
> GRANT ALL PRIVILEGES ON ALL TABLES IN SCHEMA org TO org_migrator;\
> GRANT SELECT ON ALL TABLES IN SCHEMA org TO flexcrm_archiver, flexcrm_replicator;\
> GRANT SELECT ON org.org_companies, org.org_company_members, org.org_tree_meta TO org_tree_reader;\
> \
> -- Снимок Tariffler доступен runtime строго на чтение\
> REVOKE INSERT, UPDATE, DELETE ON org.org_entitlement_cache FROM org_runtime;\
> \
> RESET ROLE;\
> \
> -- =============================================================================\
> -- 4. Безопасный резолвер дерева компаний без рекурсии FORCE RLS (V2-совместим)\
> -- =============================================================================\
> BEGIN;\
> SET LOCAL ROLE org_tree_reader;\
> \
> CREATE OR REPLACE FUNCTION org.resolve_visible_companies(\
> p_actor_id uuid,\
> p_root_company_id uuid,\
> p_mode text\
> ) RETURNS uuid\[\]\
> LANGUAGE sql\
> STABLE\
> SECURITY DEFINER\
> SET search_path = org, ext, pg_temp\
> AS \$\$\
> SELECT CASE\
> WHEN p_mode = 'scoped' THEN\
> COALESCE(ARRAY(\
> SELECT m.company_id\
> FROM org.org_company_members m\
> JOIN org.org_companies c ON c.id = m.company_id AND c.deleted_at IS NULL\
> WHERE m.user_id = p_actor_id AND m.company_id = p_root_company_id AND m.deleted_at IS NULL\
> ), '{}'::uuid\[\])\
> WHEN p_mode = 'holding_subtree' THEN\
> COALESCE(ARRAY(\
> SELECT child.id\
> FROM org.org_company_members m\
> JOIN org.org_companies root ON root.id = m.company_id AND root.deleted_at IS NULL\
> JOIN org.org_companies child ON child.path \<@ root.path AND child.deleted_at IS NULL\
> WHERE m.user_id = p_actor_id AND m.company_id = p_root_company_id AND m.deleted_at IS NULL\
> ), '{}'::uuid\[\])\
> WHEN p_mode = 'holding_all' THEN\
> COALESCE(ARRAY(\
> SELECT c.id\
> FROM org.org_companies c\
> WHERE c.deleted_at IS NULL\
> AND EXISTS (\
> SELECT 1 FROM org.org_company_members m\
> JOIN org.org_companies hr ON hr.id = m.company_id AND hr.is_holding_root = true AND hr.deleted_at IS NULL\
> WHERE m.user_id = p_actor_id AND m.deleted_at IS NULL\
> )\
> ), '{}'::uuid\[\])\
> ELSE '{}'::uuid\[\]\
> END;\
> \$\$;\
> \
> REVOKE ALL ON FUNCTION org.resolve_visible_companies(uuid, uuid, text) FROM PUBLIC;\
> GRANT EXECUTE ON FUNCTION org.resolve_visible_companies(uuid, uuid, text) TO org_runtime, org_maintenance;\
> COMMIT;

### 3.2 TenantSqlTransaction, эталонные L2 RLS-политики и анализ планов EXPLAIN

Эмпирические замеры на 1,000,000 строк (Keplaris на PG 18.7<sup>87</sup> и Now-Next на PG 17.11<sup>5</sup>; независимых замеров именно на PG 19.0 пока нет, но планировщик RLS/InitPlan/SAOP в PG 19 опирается на те же механизмы плюс оптимизации сканирования многоколоночных B-tree индексов PG 17–19<sup>88</sup>) однозначно разделяют три варианта реализации holding_subtree:

| **Подход к holding_subtree в RLS** | **План EXPLAIN (ANALYZE, BUFFERS) на 1 млн строк** | **Ориентировочная задержка (PG 17.11 / 18.7)** | **Вердикт для FlexCRM** |
|----|----|----|----|
| **(a) ltree \<@ внутри RLS-политики** | Требует денормализации company_path на все CRM-таблицы или SubPlan к org_companies; массовые переписывания при переносе филиала; риск не-LEAKPROOF операторов<sup>5</sup> | Нестабильно; дорогой write amplification | **Отклонено** (ltree работает только в org.resolve_visible_companies()) |
| **(b) EXISTS к таблице-проекции** | Seq Scan + SubPlan / hashed SubPlan, сканирование ~999k отфильтрованных строк<sup>87</sup> | 129.5–203.9 мс (latest 20), 159.8 мс (count(\*))<sup>87</sup> | **Отклонено** (деградация на 2–3 порядка) |
| **(c) GUC flexcrm.visible_company_ids (uuid\[\]) + = ANY((SELECT ...)::uuid\[\]) без OR** | InitPlan 1 + B-tree Index Cond: (company_id = ANY ((InitPlan 1).col1)) / Index Only Scan / Bitmap Heap Scan<sup>5</sup> | **0.057–0.307 мс** (1 компания), **13–35 мс** (50–200 компаний)<sup>5</sup> | **Эталон FlexCRM** |

Внутри TenantSqlTransaction опциональный SET TRANSACTION ISOLATION LEVEL всегда исполняется **строго до** SELECT pg_catalog.set_config(...), так как любой SELECT фиксирует уровень изоляции транзакции в PostgreSQL 19<sup>81</sup>. Все 6 GUC-параметров выставляются за 1 сетевой RTT:

> SQL
>
> BEGIN;\
> -- Опционально (строго первой командой после BEGIN):\
> -- SET TRANSACTION ISOLATION LEVEL REPEATABLE READ;\
> \
> SELECT\
> pg_catalog.set_config('search_path', \$1, true),\
> pg_catalog.set_config('flexcrm.account_id', \$2, true),\
> pg_catalog.set_config('flexcrm.company_id', \$3, true),\
> pg_catalog.set_config('flexcrm.company_mode', \$4, true), -- 'scoped'\|'holding_subtree'\|'holding_all'\|'system'\
> pg_catalog.set_config('flexcrm.visible_company_ids', \$5, true), -- '{uuid1,uuid2}'\
> pg_catalog.set_config('flexcrm.actor_id', \$6, true);

На всех крупных company-scoped таблицах (org_departments, org_department_members, org_invitations, crm.\*, tasks.\*, office_ops.\*, commerce.\*, files.\*, comms.\*, social.\*, ai.\*) применяется единый безальтернативный шаблон без OR (таблица org_settings является единственным документированным исключением из-за малого размера и наличия 3 частичных уникальных индексов по scope_level).

> SQL
>
> SET ROLE org_owner;\
> \
> -- 1. Эталон для всех company-scoped таблиц (пример: org.org_departments)\
> ALTER TABLE org.org_departments ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE org.org_departments FORCE ROW LEVEL SECURITY;\
> \
> -- Runtime-политика (scoped / holding_subtree / holding_all): БЕЗ OR -\> InitPlan + Index Cond\
> -- WITH CHECK всегда ограничивает запись строго одной активной company_id\
> CREATE POLICY flexcrm_dept_runtime_isolation\
> ON org.org_departments\
> AS PERMISSIVE\
> FOR ALL\
> TO org_runtime\
> USING (\
> company_id = ANY (\
> (SELECT COALESCE(\
> NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''),\
> '{}'\
> )::uuid\[\])\
> )\
> )\
> WITH CHECK (\
> company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)\
> AND company_id = ANY (\
> (SELECT COALESCE(\
> NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''),\
> '{}'\
> )::uuid\[\])\
> )\
> );\
> \
> -- System-политика: доступна СТРОГО ролям обслуживания и миграций (недоступна org_runtime)\
> CREATE POLICY flexcrm_dept_system_isolation\
> ON org.org_departments\
> AS PERMISSIVE\
> FOR ALL\
> TO org_maintenance, org_migrator\
> USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')\
> WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');\
> \
> -- 2. Политики org.org_companies (runtime видит и меняет только компании из visible_company_ids;\
> -- резолв поддерева при старте фрейма выполняется через org.resolve_visible_companies())\
> ALTER TABLE org.org_companies ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE org.org_companies FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY flexcrm_companies_runtime_isolation\
> ON org.org_companies\
> FOR ALL\
> TO org_runtime\
> USING (\
> id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid\[\]))\
> )\
> WITH CHECK (\
> (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL\
> AND (\
> id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)\
> OR parent_company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid\[\]))\
> )\
> );\
> \
> CREATE POLICY flexcrm_companies_system\
> ON org.org_companies\
> FOR ALL\
> TO org_maintenance, org_migrator\
> USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')\
> WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');\
> \
> -- 3. Политики org.org_company_members и org.org_users (без ссылок на другие таблицы -\> 0 рекурсии)\
> ALTER TABLE org.org_company_members ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE org.org_company_members FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY flexcrm_company_members_runtime\
> ON org.org_company_members\
> FOR ALL\
> TO org_runtime\
> USING (\
> user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid)\
> OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid\[\]))\
> )\
> WITH CHECK (\
> company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)\
> );\
> \
> CREATE POLICY flexcrm_company_members_system\
> ON org.org_company_members\
> FOR ALL\
> TO org_maintenance, org_migrator\
> USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')\
> WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');\
> \
> ALTER TABLE org.org_users ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE org.org_users FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY flexcrm_users_runtime_read\
> ON org.org_users\
> FOR SELECT\
> TO org_runtime\
> USING ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL);\
> \
> CREATE POLICY flexcrm_users_runtime_self_update\
> ON org.org_users\
> FOR UPDATE\
> TO org_runtime\
> USING (id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))\
> WITH CHECK (id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid));\
> \
> CREATE POLICY flexcrm_users_system\
> ON org.org_users\
> FOR ALL\
> TO org_maintenance, org_migrator\
> USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')\
> WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');\
> \
> -- 4. Политики org.org_settings (каскад account -\> company -\> user; малая таблица с частичными индексами)\
> ALTER TABLE org.org_settings ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE org.org_settings FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY flexcrm_settings_runtime_read\
> ON org.org_settings\
> FOR SELECT\
> TO org_runtime\
> USING (\
> (scope_level = 'account' AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL)\
> OR (\
> company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid\[\]))\
> AND (\
> scope_level = 'company'\
> OR (scope_level = 'user' AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))\
> )\
> )\
> );\
> \
> CREATE POLICY flexcrm_settings_runtime_write\
> ON org.org_settings\
> FOR ALL\
> TO org_runtime\
> USING (\
> company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)\
> AND (\
> scope_level = 'company'\
> OR (scope_level = 'user' AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))\
> )\
> )\
> WITH CHECK (\
> company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)\
> );\
> \
> CREATE POLICY flexcrm_settings_system\
> ON org.org_settings\
> FOR ALL\
> TO org_maintenance, org_migrator\
> USING ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')\
> WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');\
> \
> RESET ROLE;

**Ожидаемая структура плана EXPLAIN (ANALYZE, BUFFERS) в PG 19** для запроса SELECT id, name FROM org.org_departments WHERE parent_id IS NULL под org_runtime (в формате вывода InitPlan PG 17–19<sup>89</sup>): при 1 компании (scoped) планировщик строит InitPlan 1 (вычисляется 1 раз на запрос) и Index Scan using idx_org_departments_company_parent с Index Cond: ((company_id = ANY ((InitPlan 1).col1)) AND (parent_id IS NULL)); при 10–50 компаниях (holding_subtree) планировщик использует тот же InitPlan 1 с многоэлементным SAOP Index Scan (или Bitmap Index Scan + Bitmap Heap Scan), не вырождаясь в Seq Scan и не выполняя current_setting() построчно.

При разработке прикладных запросов и миграций обязателен учёт четырёх подводных камней RLS в PostgreSQL 19:

1.  ON CONFLICT DO UPDATE / RETURNING / MERGE (Table 308 документации PG 19<sup>92</sup>): ON CONFLICT DO UPDATE проверяет SELECT USING + INSERT WITH CHECK на новой строке и SELECT USING + UPDATE USING + UPDATE WITH CHECK на существующей и результирующей строках (в PG 18.7/19 закрыта CVE-2026-120145 — RLS проверяется до пользовательских WHERE<sup>93</sup>). Поскольку ограничения UNIQUE и FOREIGN KEY всегда обходят RLS<sup>94</sup>, каждый UNIQUE-индекс в company-scoped таблице обязан начинаться с company_id, исключая оракул существования чужой строки.

2.  **Не-LEAKPROOF функции:** в PG 18.7 ровно 264 из 524 булевых операторных функций pg_proc не помечены LEAKPROOF<sup>87</sup>. Пользовательские фильтры WHERE lower(email) = ... не проталкиваются под RLS barrier и вызывают Seq Scan (96.9 мс против 0.010 мс на STORED колонке по замерам Keplaris<sup>87</sup>); поэтому для поиска используются хранимые нормализованные колонки (email_normalized).

3.  **VIEW и MATERIALIZED VIEW:** все VIEW создаются строго с WITH (security_invoker = true)<sup>96</sup>; MATERIALIZED VIEW не поддерживают RLS и запрещены для company-scoped данных<sup>95</sup>.

4.  **pgvector HNSW + RLS:** векторный поиск на RLS-таблицах обязан выполнять SET LOCAL hnsw.iterative_scan = relaxed_order; (pgvector \>= 0.8.0), иначе RLS-фильтр поверх ef_search = 40 кандидатов способен обнулить выдачу<sup>99</sup>.

### 3.3 Граничные случаи оргструктуры (ltree move, single -\> holding, downgrade)

Перемещение узла компании в дереве ltree выполняется внутри TenantSqlTransaction под неблокирующей транзакционной блокировкой pg_try_advisory_xact_lock, полностью исключающей deadlock при параллельных правках дерева<sup>82</sup>:

> SQL
>
> -- Шаг 1: Захват единого lock дерева компаний (false =\> немедленный ROLLBACK + HTTP 409 RETRY_TREE_LOCKED)\
> SELECT pg_catalog.pg_try_advisory_xact_lock(\
> pg_catalog.hashtextextended('flexcrm:org_tree:companies', 0)\
> ) AS acquired;\
> \
> -- Шаг 2: Блокирующее чтение узла и нового родителя (в PHP/PLpgSQL проверяем:\
> -- moving найден AND NOT moving.is_holding_root AND target_parent найден\
> -- AND NOT (target_parent.path \<@ moving.path) -- защита от цикла!)\
> SELECT id, path, ext.nlevel(path) AS lvl, is_holding_root\
> FROM org.org_companies\
> WHERE id IN (\$1, \$2) AND deleted_at IS NULL\
> ORDER BY id\
> FOR UPDATE;\
> \
> -- Шаг 3: Перенос всего поддерева одной атомарной командой UPDATE\
> UPDATE org.org_companies AS c\
> SET\
> parent_company_id = CASE WHEN c.id = \$1 THEN \$2 ELSE c.parent_company_id END,\
> path = \$3::ext.ltree \|\| ext.subpath(c.path, \$4 - 1), -- \$3 = target_parent.path, \$4 = moving.lvl (\>= 2)\
> updated_at = now()\
> WHERE c.path \<@ \$5::ext.ltree; -- \$5 = moving.path\
> \
> -- Шаг 4: Монотонный инкремент org_epoch для мгновенной инвалидации кэша visible_company_ids\
> UPDATE org.org_tree_meta SET org_epoch = org_epoch + 1, updated_at = now() WHERE id = 1 RETURNING org_epoch;

Апгрейд single -\> holding выполняется без DDL и переноса данных: под тем же pg_try_advisory_xact_lock обновляется org.org_entitlement_cache (org_mode = 'holding'), первичная компания (is_primary = true) получает kind = 'holding_root', is_holding_root = true, инкрементируется org_epoch. При даунгрейде тарифа, когда count(active_companies) \> quotas-\>\>'companies.max', данные не удаляются: немедленно включается block-create (HTTP 403 QUOTA_COMPANIES_EXCEEDED), а в org_entitlement_cache.grace_until фиксируется 14-дневный льготный период; по его истечении фоновая задача переводит избыточные не-первичные компании (is_primary = false, от новейших к старым) в is_read_only = true (чтение и экспорт сохраняются, любые мутации возвращают HTTP 403 COMPANY_READ_ONLY_OVER_QUOTA).

## 4. Crash-Safe сага провижининга из flex1.ru, Golden Template и Backup Generation Fencing

### 4.1 SQL DDL схемы provisioning (flexcrm_control)

Порядок применения миграций в flexcrm_control: схема identity (раздел 6.1) -\> схема provisioning (ниже) -\> отложенные перекрёстные внешние ключи (cp_identity_accounts.account_id -\> cp_accounts.id).

> SQL
>
> CREATE SCHEMA IF NOT EXISTS provisioning AUTHORIZATION cp_owner;\
> SET ROLE cp_owner;\
> \
> CREATE TABLE provisioning.cp_accounts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> slug text NOT NULL CHECK (slug ~ '^\[a-z0-9\]\[a-z0-9-\]{1,61}\[a-z0-9\]\$'),\
> signup_key text NOT NULL UNIQUE,\
> tenant_resource_ref text UNIQUE,\
> owner_identity_id uuid NOT NULL REFERENCES identity.cp_identities (id) ON DELETE RESTRICT,\
> org_mode text NOT NULL CHECK (org_mode IN ('single', 'holding')),\
> base_plan_version text NOT NULL,\
> status text NOT NULL DEFAULT 'provisioning'\
> CHECK (status IN ('provisioning', 'active', 'suspended', 'migrating', 'archiving', 'deleted', 'failed')),\
> activated_at timestamptz, -- NULL =\> БД не была живой (при откате саги допустим DROP без PgDumpArchiveStore)\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_cp_accounts_slug_active ON provisioning.cp_accounts (slug) WHERE deleted_at IS NULL;\
> \
> CREATE TABLE provisioning.cp_domains (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid NOT NULL REFERENCES provisioning.cp_accounts (id) ON DELETE RESTRICT,\
> hostname text NOT NULL,\
> hostname_normalized text GENERATED ALWAYS AS (lower(btrim(hostname))) STORED,\
> kind text NOT NULL CHECK (kind IN ('subdomain', 'custom')),\
> is_primary boolean NOT NULL DEFAULT false,\
> verification_token text,\
> verified_at timestamptz,\
> tls_status text NOT NULL DEFAULT 'pending' CHECK (tls_status IN ('pending', 'active', 'failed')),\
> created_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE UNIQUE INDEX uq_cp_domains_host ON provisioning.cp_domains (hostname_normalized);\
> CREATE UNIQUE INDEX uq_cp_domains_primary ON provisioning.cp_domains (account_id) WHERE is_primary = true;\
> \
> CREATE TABLE provisioning.cp_provisioning_sagas (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> operation_id uuid NOT NULL UNIQUE,\
> signup_key text NOT NULL UNIQUE,\
> input_hash bytea NOT NULL CHECK (octet_length(input_hash) = 32), -- SHA-256(RFC 8785 JCS)\
> payload_json jsonb NOT NULL,\
> state text NOT NULL DEFAULT 'RECEIVED'\
> CHECK (state IN (\
> 'RECEIVED', 'QUOTA_RESERVED', 'CLUSTER_SELECTED', 'DB_CLONING',\
> 'POST_CLONE_HARDENED', 'SEEDED', 'VERIFIED', 'ACTIVATED', 'COMPLETED',\
> 'RETRY_CLEANUP', 'COMPENSATING', 'FAILED_COMPENSATED'\
> )),\
> attempt_count smallint NOT NULL DEFAULT 0,\
> max_attempts smallint NOT NULL DEFAULT 3,\
> account_id uuid REFERENCES provisioning.cp_accounts (id),\
> resource_ref text,\
> cluster_id uuid,\
> template_version text,\
> database_name text,\
> last_error_code text,\
> last_error_message text,\
> lease_owner text,\
> lease_expires_at timestamptz,\
> next_retry_at timestamptz,\
> alerted_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> completed_at timestamptz\
> );\
> CREATE INDEX idx_cp_sagas_watchdog\
> ON provisioning.cp_provisioning_sagas (lease_expires_at, next_retry_at)\
> WHERE state NOT IN ('COMPLETED', 'FAILED_COMPENSATED');\
> \
> CREATE TABLE provisioning.cp_fleet_migrations (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> release_tag text NOT NULL UNIQUE,\
> phase text NOT NULL CHECK (phase IN ('expand', 'backfill', 'contract')),\
> template_version text NOT NULL,\
> target_schema_digest bytea NOT NULL CHECK (octet_length(target_schema_digest) = 32),\
> status text NOT NULL DEFAULT 'pending'\
> CHECK (status IN ('pending', 'canary_1', 'canary_10', 'rolling_100', 'paused', 'completed', 'aborted')),\
> max_concurrency_cell smallint NOT NULL DEFAULT 4 CHECK (max_concurrency_cell BETWEEN 1 AND 16),\
> iops_budget_pct smallint NOT NULL DEFAULT 70,\
> lock_timeout_ms integer NOT NULL DEFAULT 2000,\
> stats_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> completed_at timestamptz\
> );\
> \
> CREATE TABLE provisioning.cp_schema_states (\
> account_id uuid PRIMARY KEY REFERENCES provisioning.cp_accounts (id) ON DELETE CASCADE,\
> current_template_version text NOT NULL,\
> applied_release_tag text NOT NULL,\
> schema_digest bytea NOT NULL CHECK (octet_length(schema_digest) = 32),\
> drift_detected boolean NOT NULL DEFAULT false,\
> last_migration_id uuid REFERENCES provisioning.cp_fleet_migrations (id),\
> status text NOT NULL DEFAULT 'synced'\
> CHECK (status IN ('synced', 'migrating', 'failed', 'dormant_behind')),\
> lock_timeout_retries integer NOT NULL DEFAULT 0,\
> last_migrated_at timestamptz NOT NULL DEFAULT now(),\
> last_verified_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_cp_schema_states_rollout ON provisioning.cp_schema_states (applied_release_tag, status);\
> \
> CREATE TABLE provisioning.cp_control_routes (\
> account_id uuid PRIMARY KEY REFERENCES provisioning.cp_accounts (id) ON DELETE RESTRICT,\
> cluster_id uuid NOT NULL,\
> database_name text NOT NULL CHECK (database_name ~ '^acc\_\[0-9a-f\]{16,32}\$'),\
> incarnation bigint NOT NULL DEFAULT 1,\
> route_revision bigint NOT NULL DEFAULT 1,\
> recovery_generation bigint NOT NULL,\
> route_state text NOT NULL DEFAULT 'provisioning'\
> CHECK (route_state IN ('provisioning', 'active', 'draining', 'frozen', 'cutover', 'fenced', 'archived')),\
> pooler_dsn_ref text NOT NULL,\
> direct_dsn_ref text NOT NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT uq_cp_routes_cluster_db UNIQUE (cluster_id, database_name)\
> );\
> \
> RESET ROLE;

### 4.2 Детерминированный автомат саги провижининга и гарантии идемпотентности

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> RECEIVED : POST provision (signup_key + JCS hash)\
> RECEIVED --\> QUOTA_RESERVED : Tariffler reserve and cp_accounts insert\
> QUOTA_RESERVED --\> CLUSTER_SELECTED : Select cell below 420 DBs\
> CLUSTER_SELECTED --\> DB_CLONING : CREATE DATABASE TEMPLATE STRATEGY WAL_LOG\
> DB_CLONING --\> POST_CLONE_HARDENED : ALTER DB and REVOKE public and tenant_binding\
> POST_CLONE_HARDENED --\> SEEDED : Seed org_users, org_companies, entitlement_cache\
> SEEDED --\> VERIFIED : PostgresBindingVerifier and runtime RLS probe\
> VERIFIED --\> ACTIVATED : cp_control_routes active and activated_at set\
> ACTIVATED --\> COMPLETED : Emit account.provisioned and release lease\
> COMPLETED --\> \[\*\]\
> \
> DB_CLONING --\> RETRY_CLEANUP : Error and attempt_count below 3\
> POST_CLONE_HARDENED --\> RETRY_CLEANUP : Error and attempt_count below 3\
> SEEDED --\> RETRY_CLEANUP : Error and attempt_count below 3\
> VERIFIED --\> RETRY_CLEANUP : Error and attempt_count below 3\
> RETRY_CLEANUP --\> DB_CLONING : DROP DB WITH FORCE (unactivated) and attempt++\
> \
> DB_CLONING --\> COMPENSATING : Error and attempt_count reached 3\
> POST_CLONE_HARDENED --\> COMPENSATING : Error and attempt_count reached 3\
> SEEDED --\> COMPENSATING : Error and attempt_count reached 3\
> VERIFIED --\> COMPENSATING : Error and attempt_count reached 3\
> QUOTA_RESERVED --\> COMPENSATING : Fatal error\
> CLUSTER_SELECTED --\> COMPENSATING : Fatal error\
> COMPENSATING --\> FAILED_COMPENSATED : DROP DB, release Tariffler quota, capacity_released=true\
> FAILED_COMPENSATED --\> \[\*\]

**Идемпотентность по signup_key + RFC 8785 (JCS) input_hash:** из входного JSON flex1.ru формируется семантический объект {signup_key, owner, account, entitlements} (без operation_id), канонизируется по RFC 8785 (рекурсивная сортировка ключей по UTF-16-BE code units, форматирование чисел по ECMAScript Number::toString, жёсткий отказ на lone surrogates и нефинитных числах, UTF-8 без пробелов<sup>102</sup>) и хэшируется SHA-256. При повторном запросе с тем же signup_key совпадение input_hash возвращает текущий статус саги (200/202), расхождение возвращает 409 Conflict (SIGNUP_KEY_CONFLICT).

**Защита CREATE DATABASE ... TEMPLATE и выбор STRATEGY = WAL_LOG:** в PostgreSQL 19 клонирование мгновенно падает при наличии любой открытой сессии к шаблонной БД, а ALTER DATABASE и GRANT на уровне БД не наследуются<sup>106</sup>. Поэтому шаблон template_flexcrm_vN запечатывается навсегда (REVOKE CONNECT ON DATABASE template_flexcrm_vN FROM PUBLIC; ALTER DATABASE template_flexcrm_vN WITH ALLOW_CONNECTIONS = false IS_TEMPLATE = true;) и блокируется на пулере. В production используется **STRATEGY = WAL_LOG**, так как STRATEGY = FILE_COPY форсирует **два полных checkpoint** (до и после копирования), вызывая I/O-провалы на узле с сотнями БД<sup>106</sup>; для пустого шаблона ~22 МБ WAL_LOG не создаёт checkpoint-спайков и штатно реплицируется на standby<sup>107</sup> (file_copy_method = clone с STRATEGY = FILE_COPY применим только в локальных dev/CI средах на CoW-ФС XFS/Btrfs<sup>108</sup>). На шаге POST_CLONE_HARDENED прямым не-пулированным PDO (5432) выполняются REVOKE ALL ON DATABASE acc\_\<hex\> FROM PUBLIC, выдача CONNECT прикладным и служебным ролям, ALTER DATABASE и запись иммутабельной строки public.tenant_binding (protocol = 'tenant.binding/1', owner_id = 'tenant-postgres', resource_ref, incarnation = 1, recovery_generation).

**Разграничение удаления БД и watchdog SLA:** в состояниях RETRY_CLEANUP и COMPENSATING (пока cp_accounts.activated_at IS NULL) БД никогда не обслуживала живой трафик, поэтому выполняется DROP DATABASE IF EXISTS acc\_\<hex\> WITH (FORCE) **без** PgDumpArchiveStore с предварительной проверкой отсутствия prepared transactions, активных логических слотов и подписок (при их наличии DROP DATABASE WITH (FORCE) в PG 19 завершается ошибкой<sup>111</sup>). Удаление живой БД (activated_at IS NOT NULL) разрешено **исключительно** через tenant-postgres lifecycle outbox после успешного PgDumpArchiveStore под ролью flexcrm_archiver с проверкой кода возврата 0 и SHA-256 чексуммы архива<sup>8</sup>. Watchdog-планировщик каждые 60 с подбирает саги с истёкшим лизом (lease_expires_at \< now(), TTL лиза 5 мин, heartbeat 60 с) через FOR UPDATE SKIP LOCKED, обеспечивая авто-resume \<= 15 мин и P1-алерт при длительности саги \> 1 ч.

### 4.3 Контракт CLI-симулятора MVP (tools/bin/provision-sim) и TestResourceGuard

Команды симулятора полностью воспроизводят production-путь flex1.ru:

1.  provision-sim run solo_basic: создаёт ИП (org_mode=single, 1 компания, лимиты 5 мест / 10 ГБ / 1 компания), проверяет 403 на создание 2-й компании.

2.  provision-sim run smb_pro: создаёт 1 компанию, 5 отделов ltree, включает Pro-модули Vaulter/Chatom/Tasks.

3.  provision-sim run holding_construction_ent: создаёт 2 отдельные БД (acc_alpha, acc_beta), в acc_alpha — холдинг из 3 компаний (ltree), Enterprise + app:construction + app:tenant_commerce, и привязывает одного кросс-аккаунтного бухгалтера (cp_identities.id) к обеим БД (Н1).

4.  provision-sim verify \<account_id\>: запускает TenantRlsNegativeVerifier под org_runtime, проверяет 403 по тарифу, лимит companies.max, public.tenant_binding и идемпотентный повтор signup_key (200 при совпадении, 409 при конфликте).

5.  provision-sim teardown \<account_id\>: удаляет симулированный аккаунт строго через 4-факторный TestResourceGuard (один и тот же гард блокирует migrate:fresh на dev/prod-БД): (1) APP_ENV in \['local', 'testing', 'staging'\]; (2) хост БД входит в явный allowlist; (3) наличие маркера is_sim_resource = true (или тестового префикса БД flexcrm_test\_\*); (4) явный параметр подтверждения --confirm-db=\<db_name\>.

### 4.4 Backup Generation Fencing (recovery_generation + FileRecoveryAnchor)

Механизм математически исключает split-brain и повторную отправку вебхуков или платежей из БД, восстановленной из физического бэкапа (pgBackRest PITR).

> Фрагмент кода
>
> sequenceDiagram\
> participant Anchor as "FileRecoveryAnchor (External S3/Volume)"\
> participant CP as "flexcrm_control (tenant_pg_control + cp_control_routes)"\
> participant Tenant as "acc\_\<hex\> (public.tenant_binding)"\
> participant Runtime as "SafeTenantRuntime / Outbox Worker"\
> \
> Note over Anchor,Tenant: Normal state: recovery_generation = G (e.g. 7) matches everywhere\
> Runtime-\>\>Anchor: 1. Read Ed25519-signed anchor_generation (cache TTL \<= 5s)\
> Runtime-\>\>CP: 2. Read tenant_pg_control.recovery_generation & cp_control_routes\
> Runtime-\>\>Tenant: 3. PostgresBindingVerifier: SELECT recovery_generation FROM public.tenant_binding\
> alt All 4 generations match (7 == 7 == 7 == 7)\
> Runtime--\>\>Runtime: ALLOW HTTP / queue / outbox / billing dispatch\
> else Mismatch after snapshot restore (Anchor=8, Restored DB=7)\
> Runtime--\>\>Runtime: HARD FENCE -\> 503 FENCED_RECOVERY_GENERATION + halt workers\
> end

**Пошаговый DR-runbook разблокировки после PITR:**

1.  Остановить PHP-FPM, воркеры очередей и планировщики (SIGQUIT drain).

2.  Восстановить flexcrm_control или PG-клетку в новую директорию /var/lib/postgresql/19/docker через pgbackrest restore --delta<sup>112</sup>.

3.  До запуска трафика атомарно инкрементировать внешний FileRecoveryAnchor (хранится вне PGDATA на независимом S3 с Object Lock, подписан Ed25519): G_new = max(G_anchor, G_restored) + 1.

4.  Обновить provisioning.tenant_pg_control.recovery_generation = G_new и перевести затронутые маршруты cp_control_routes.route_state = 'fenced'.

5.  Поместить в карантин незавершённые записи outbox/биллинга/вебхуков за окно \[PITR_target - 5m, now\] для сверки с внешними шлюзами; затем обновить public.tenant_binding.recovery_generation = G_new и cp_control_routes.recovery_generation = G_new, route_state = 'active'.

6.  Возобновить трафик. Любой поднятый ранее снапшот имеет G_old \< G_new и не пройдёт verifyBinding().

## 5. Zero-Downtime Fleet Migrations (50 -\> 5,000 БД) и перенос аккаунтов между PG-кластерами

### 5.1 Атомарная ротация Golden Template (template_flexcrm_vN -\> vN+1)

Активный шаблон template_flexcrm_vN никогда не изменяется на месте, чтобы не срывать параллельные CREATE DATABASE ... TEMPLATE<sup>106</sup>:

1.  На каждой PG-клетке создать сборочную БД template_flexcrm_vN_plus_1_build клоном template_flexcrm_vN (STRATEGY = WAL_LOG) или с нуля из template0 (ENCODING='UTF8' LOCALE_PROVIDER='builtin' BUILTIN_LOCALE='PG_UNICODE_FAST'<sup>106</sup>).

2.  Применить DDL-манифест релиза (packman.schema.auto_load_migrations = false) через direct PDO (5432) под ролями \*\_migrator.

3.  Прогнать статические гейты V1..V7 и вычислить эталонный target_schema_digest.

4.  Закрыть все сессии, переименовать и запечатать шаблон:\
    SQL\
    ALTER DATABASE template_flexcrm_vN_plus_1_build RENAME TO template_flexcrm_vN_plus_1;\
    REVOKE CONNECT ON DATABASE template_flexcrm_vN_plus_1 FROM PUBLIC;\
    ALTER DATABASE template_flexcrm_vN_plus_1 WITH ALLOW_CONNECTIONS = false IS_TEMPLATE = true;

5.  В одной транзакции flexcrm_control переключить tenant_pg_templates.is_active = true на vN+1, переведя vN в draining.

6.  Удалить template_flexcrm_vN через 24 часа после подтверждения 0 активных саг на vN.

### 5.2 Батч-оркестратор cp_fleet_migrations и детектор дрейфа схемы

Все изменения схемы подчиняются протоколу **Expand -\> Backfill -\> Contract**<sup>114</sup>: код каждого релиза совместим со схемой N и N-1; деструктивные команды (DROP COLUMN, RENAME, смена типа, прямой SET NOT NULL без предварительного CHECK ... NOT VALID + VALIDATE CONSTRAINT) запрещены в одном релизе с кодом.

Оркестратор apps/control-plane/Provisioning/FleetMigrator раскатывает релиз по волнам canary_1 (1% БД, минимум 1, выдержка 15 мин) -\> canary_10 (10%, выдержка 30 мин) -\> rolling_100 (остаток). При доле ошибок \> 1%, росте p99 latency \> 30% или лаге physical standby \> 2 с волна автоматически ставится на паузу (status = 'paused'). Параллелизм ограничивается токен-бакетом на клетку (max_concurrency_cell = 4, снижение до 1 при дисковой нагрузке \> 70%). При SQLSTATE 55P03 (lock_timeout = 2s) оркестратор немедленно откатывает транзакцию, чтобы ACCESS EXCLUSIVE не выстроил очередь блокирующих SELECT<sup>114</sup>, и переносит БД на ретрай с джиттером (5с, 15с, 45с, 120с, 300с). Спящие аккаунты (dormant_behind, без активности \> 30 дней) обновляются фоновой волной; при внезапном входе пользователя middleware проверяет cp_schema_states.applied_release_tag \< min_app_release_tag и запускает синхронную JIT-миграцию (под pg_try_advisory_xact_lock, лимит 15 с) либо отдаёт 503 Retry-After: 5.

Детерминированный детектор дрейфа схемы (сравнивается с cp_fleet_migrations.target_schema_digest после каждой миграции и ночным аудитом):

> SQL
>
> WITH catalog_snapshot AS (\
> SELECT 'T\|' \|\| n.nspname \|\| '.' \|\| c.relname \|\| '\|' \|\| c.relkind\
> \|\| '\|rls=' \|\| c.relrowsecurity::int \|\| '\|force=' \|\| c.relforcerowsecurity::int AS sig\
> FROM pg_catalog.pg_class c\
> JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace\
> WHERE n.nspname NOT LIKE 'pg\_%' AND n.nspname \<\> 'information_schema' AND c.relkind IN ('r','p','v','S')\
> UNION ALL\
> SELECT 'C\|' \|\| n.nspname \|\| '.' \|\| c.relname \|\| '.' \|\| a.attname \|\| '\|'\
> \|\| pg_catalog.format_type(a.atttypid, a.atttypmod) \|\| '\|nn=' \|\| a.attnotnull::int\
> FROM pg_catalog.pg_attribute a\
> JOIN pg_catalog.pg_class c ON c.oid = a.attrelid\
> JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace\
> WHERE n.nspname NOT LIKE 'pg\_%' AND n.nspname \<\> 'information_schema'\
> AND c.relkind IN ('r','p') AND a.attnum \> 0 AND NOT a.attisdropped\
> UNION ALL\
> SELECT 'K\|' \|\| n.nspname \|\| '.' \|\| c.relname \|\| '.' \|\| con.conname \|\| '\|' \|\| pg_catalog.pg_get_constraintdef(con.oid)\
> FROM pg_catalog.pg_constraint con\
> JOIN pg_catalog.pg_class c ON c.oid = con.conrelid\
> JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace\
> WHERE n.nspname NOT LIKE 'pg\_%' AND n.nspname \<\> 'information_schema'\
> UNION ALL\
> SELECT 'P\|' \|\| schemaname \|\| '.' \|\| tablename \|\| '.' \|\| policyname \|\| '\|' \|\| permissive \|\| '\|' \|\| cmd\
> \|\| '\|' \|\| array_to_string(roles, ',') \|\| '\|' \|\| coalesce(qual, '') \|\| '\|' \|\| coalesce(with_check, '')\
> FROM pg_catalog.pg_policies\
> WHERE schemaname NOT LIKE 'pg\_%'\
> )\
> SELECT pg_catalog.sha256(convert_to(string_agg(sig, E'\n' ORDER BY sig), 'UTF8')) AS schema_digest\
> FROM catalog_snapshot;

### 5.3 Runbook переноса аккаунтов между PG-кластерами (\<= 50 ГБ vs \> 50 ГБ)

#### Протокол A: \<= 50 ГБ (логический pg_dump / pg_restore -j, freeze \<= 30 мин)

1.  **Preflight:** перевести cp_schema_states.status = 'migrating' (блокировка fleet DDL на время переноса), создать пустую БД acc\_\<hex\> на целевой клетке (TEMPLATE template0, LOCALE_PROVIDER='builtin' BUILTIN_LOCALE='PG_UNICODE_FAST'<sup>106</sup>), зарезервировать incarnation_new = incarnation + 1, route_revision_new = route_revision + 1.

2.  **Drain & Freeze:** cp_control_routes.route_state = 'draining' (30 с на завершение текущих TX) -\> route_state = 'frozen' (HTTP 503 Maintenance); завершить оставшиеся \*\_runtime сессии через pg_terminate_backend и отозвать CONNECT у runtime-ролей на исходной БД (оставив доступ только flexcrm_archiver — отсутствие конкурентных DDL/записей гарантирует, что worker-процессы pg_dump -j с ACCESS SHARE NOWAIT и синхронизированными снимками не получат отказ<sup>115</sup>).

3.  Параллельный перенос со статистикой планировщика (PG 18/19 --statistics<sup>115</sup>):\
    Bash\
    \# Дамп строго под flexcrm_archiver (BYPASSRLS) для обхода FORCE ROW LEVEL SECURITY\
    pg_dump -h "\$SRC_DIRECT" -p 5432 -U flexcrm_archiver -Fd -j 4 \\\
    --compress=zstd:3 --statistics --no-owner --no-acl \\\
    -f "/var/tmp/move\_\${ACC_DB}" "\${ACC_DB}"\
    \
    pg_restore -h "\$DST_DIRECT" -p 5432 -U postgres -Fd -j 4 \\\
    --statistics --exit-on-error -d "\${ACC_DB}" "/var/tmp/move\_\${ACC_DB}"

4.  **Hardening & Fencing:** пересоздать гранты ролей, обновить public.tenant_binding на целевой БД (incarnation = incarnation_new, recovery_generation = G_current), сверить schema_digest и количество строк контрольных таблиц (при наличии physical standby на целевой клетке дождаться реплея через PG 19 WAIT FOR LSN<sup>117</sup>).

5.  **Atomic Cutover:** в одной транзакции flexcrm_control обновить cp_control_routes (cluster_id = dst, incarnation = incarnation_new, route_revision = route_revision_new, route_state = 'active') и инвалидировать кэш маршрута в Redis.

6.  **Quarantine (72 ч):** на исходной клетке выполнить ALTER DATABASE acc\_\<hex\> ALLOW_CONNECTIONS = false; через 72 часа снять архив PgDumpArchiveStore и выполнить DROP DATABASE ... WITH (FORCE).

#### Протокол B: \> 50 ГБ (PG 19 Logical Replication + Sequence Sync, cutover \<= 15 с, zero split-brain)

Протокол опирается на три возможности **PostgreSQL 19**: автоматический подъём effective_wal_level = 'logical' без рестарта при wal_level = 'replica', исключение таблиц EXCEPT (TABLE public.tenant_binding) и нативную публикацию/ресинхронизацию последовательностей FOR ALL SEQUENCES / REFRESH SEQUENCES<sup>119</sup>.

> Фрагмент кода
>
> sequenceDiagram\
> participant Orch as "Move Orchestrator"\
> participant CP as "flexcrm_control (cp_control_routes)"\
> participant Src as "Source PG 19 Cell (incarnation=1)"\
> participant Dst as "Target PG 19 Cell (incarnation=2)"\
> \
> Orch-\>\>CP: 1. Lock fleet DDL (cp_schema_states=migrating)\
> Orch-\>\>Dst: 2. Provision schema-only DB + tenant_binding (incarnation=2)\
> Orch-\>\>Src: 3. CREATE PUBLICATION FOR ALL TABLES EXCEPT (public.tenant_binding), ALL SEQUENCES\
> Orch-\>\>Dst: 4. CREATE SUBSCRIPTION WITH (copy_data=true, streaming=parallel, binary=true)\
> Note over Src,Dst: Initial table+seq sync & continuous WAL streaming (zero downtime)\
> Orch-\>\>CP: 5. Lag \< 1MB -\> route_state=draining (5s) -\> frozen\
> Orch-\>\>Src: 6. Revoke runtime CONNECT, terminate sessions, capture pg_current_wal_lsn()\
> Orch-\>\>Dst: 7. Wait latest_end_lsn \>= src_lsn\
> Orch-\>\>Dst: 8. UNCONDITIONAL ALTER SUBSCRIPTION REFRESH SEQUENCES (PG 19 32-cache rule)\
> Orch-\>\>Dst: 9. Wait pg_subscription_rel srsubstate='r' -\> DISABLE & DROP SUBSCRIPTION\
> Orch-\>\>CP: 10. Atomic flip: cluster=Dst, incarnation=2, route_revision++, state=active\
> Orch-\>\>Src: 11. DROP PUBLICATION + ALTER DB ALLOW_CONNECTIONS=false (72h quarantine)
>
> SQL
>
> -- На исходной БД (под ролью flexcrm_replicator: REPLICATION + BYPASSRLS):\
> CREATE PUBLICATION flexcrm_move_pub\
> FOR ALL TABLES EXCEPT (TABLE public.tenant_binding),\
> ALL SEQUENCES\
> WITH (publish_generated_columns = 'stored');\
> \
> -- На целевой БД (после заливки чистой схемы с идентичным schema_digest):\
> CREATE SUBSCRIPTION flexcrm_move_sub\
> CONNECTION 'host=\<src_direct\> port=5432 dbname=acc\_\<hex\> user=flexcrm_replicator sslmode=verify-full'\
> PUBLICATION flexcrm_move_pub\
> WITH (copy_data = true, streaming = parallel, binary = true, retain_dead_tuples = true);\
> \
> -- НА ЭТАПЕ CUTOVER (строго ПОСЛЕ остановки записи на источнике и догона latest_end_lsn \>= src_lsn):\
> -- В PG 19 последовательности кэшируют по 32 значения до записи WAL-рекорда, поэтому проверка\
> -- pg_get_sequence_data().page_lsn не ловит дрейф внутри блока из 32 значений;\
> -- REFRESH SEQUENCES вызывается БЕЗУСЛОВНО после заморозки источника:\
> ALTER SUBSCRIPTION flexcrm_move_sub REFRESH SEQUENCES;\
> \
> -- Дождаться синхронизации (не вызывать повторный REFRESH пока воркер активен — PG 19 вернёт ошибку):\
> -- SELECT count(\*) = 0 FROM pg_subscription_rel WHERE srsubstate \<\> 'r';\
> -- SELECT sync_table_error_count, sync_seq_error_count FROM pg_stat_subscription_stats;\
> ALTER SUBSCRIPTION flexcrm_move_sub DISABLE;\
> DROP SUBSCRIPTION flexcrm_move_sub;

## 6. Протокол кросс-аккаунтной идентичности (Н1–Н4), SSO-переключения и ревокации (\<= 60 с)

### 6.1 SQL DDL схемы identity (flexcrm_control)

> SQL
>
> CREATE SCHEMA IF NOT EXISTS identity AUTHORIZATION cp_owner;\
> SET ROLE cp_owner;\
> \
> -- 1. Глобальная идентичность (Н1: единый UUIDv7; Н3: email CI partial unique, phone БЕЗ UNIQUE)\
> CREATE TABLE identity.cp_identities (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> primary_email text NOT NULL CHECK (btrim(primary_email) \<\> ''),\
> email_normalized text GENERATED ALWAYS AS (lower(btrim(primary_email))) STORED,\
> email_verified_at timestamptz,\
> phone text, -- Явно БЕЗ UNIQUE (Н3)\
> phone_verified_at timestamptz,\
> password_hash text, -- Argon2id\
> mfa_enabled boolean NOT NULL DEFAULT false,\
> full_name text NOT NULL CHECK (btrim(full_name) \<\> ''),\
> default_locale text NOT NULL DEFAULT 'ru',\
> status text NOT NULL DEFAULT 'active'\
> CHECK (status IN ('active', 'locked', 'suspended', 'deleted')),\
> profile_version bigint NOT NULL DEFAULT 1,\
> global_revocation_epoch bigint NOT NULL DEFAULT 1,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz\
> );\
> CREATE UNIQUE INDEX uq_cp_identities_email_active\
> ON identity.cp_identities (email_normalized) WHERE deleted_at IS NULL;\
> \
> -- 2. Членство идентичности в аккаунтах (1 внешний бухгалтер -\> N БД acc\_\<hex\>)\
> CREATE TABLE identity.cp_identity_accounts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> identity_id uuid NOT NULL REFERENCES identity.cp_identities (id) ON DELETE RESTRICT,\
> account_id uuid NOT NULL, -- FK на provisioning.cp_accounts(id) добавляется после создания provisioning\
> membership_status text NOT NULL DEFAULT 'active'\
> CHECK (membership_status IN ('active', 'suspended', 'removed')),\
> account_revocation_epoch bigint NOT NULL DEFAULT 1,\
> last_company_id uuid,\
> last_accessed_at timestamptz,\
> joined_at timestamptz NOT NULL DEFAULT now(),\
> removed_at timestamptz,\
> CONSTRAINT uq_cp_identity_accounts_pair UNIQUE (identity_id, account_id)\
> );\
> CREATE INDEX idx_cp_identity_accounts_identity ON identity.cp_identity_accounts (identity_id, membership_status);\
> CREATE INDEX idx_cp_identity_accounts_account ON identity.cp_identity_accounts (account_id, membership_status);\
> \
> -- 3. Сессии глобального IdP (shared.session принадлежит GlobalIdentity, tenant.facilities.session = false)\
> CREATE TABLE identity.cp_idp_sessions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> session_token_hash bytea NOT NULL UNIQUE CHECK (octet_length(session_token_hash) = 32),\
> identity_id uuid NOT NULL REFERENCES identity.cp_identities (id) ON DELETE CASCADE,\
> active_account_id uuid,\
> active_company_id uuid,\
> issued_global_epoch bigint NOT NULL,\
> device_id uuid NOT NULL,\
> ip_address inet,\
> user_agent text,\
> idle_expires_at timestamptz NOT NULL,\
> absolute_expires_at timestamptz NOT NULL,\
> revoked_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> last_seen_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_cp_idp_sessions_identity_active\
> ON identity.cp_idp_sessions (identity_id) WHERE revoked_at IS NULL;\
> \
> -- 4. OAuth 2.1 / OIDC клиенты\
> CREATE TABLE identity.cp_oauth_clients (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> account_id uuid,\
> client_id text NOT NULL UNIQUE,\
> client_secret_hash bytea,\
> name text NOT NULL,\
> redirect_uris text\[\] NOT NULL,\
> allowed_scopes text\[\] NOT NULL,\
> is_confidential boolean NOT NULL DEFAULT true,\
> is_active boolean NOT NULL DEFAULT true,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> \
> -- 5. Refresh-токены (независимая ротация per-device + reuse detection по token_family_id)\
> CREATE TABLE identity.cp_refresh_tokens (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> token_family_id uuid NOT NULL,\
> token_hash bytea NOT NULL UNIQUE CHECK (octet_length(token_hash) = 32),\
> session_id uuid NOT NULL REFERENCES identity.cp_idp_sessions (id) ON DELETE CASCADE,\
> identity_id uuid NOT NULL REFERENCES identity.cp_identities (id) ON DELETE CASCADE,\
> oauth_client_id uuid NOT NULL REFERENCES identity.cp_oauth_clients (id) ON DELETE CASCADE,\
> device_id uuid NOT NULL,\
> issued_global_epoch bigint NOT NULL,\
> parent_token_id uuid REFERENCES identity.cp_refresh_tokens (id) ON DELETE SET NULL,\
> rotated_at timestamptz,\
> revoked_at timestamptz,\
> expires_at timestamptz NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_cp_refresh_family ON identity.cp_refresh_tokens (token_family_id) WHERE revoked_at IS NULL;\
> \
> -- 6. Временный доступ техподдержки (правило 4 глаз + лимит TTL \<= 4 ч)\
> CREATE TABLE identity.cp_impersonation_grants (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> support_identity_id uuid NOT NULL REFERENCES identity.cp_identities (id),\
> target_identity_id uuid NOT NULL REFERENCES identity.cp_identities (id),\
> target_account_id uuid NOT NULL,\
> ticket_ref text NOT NULL,\
> reason text NOT NULL,\
> approved_by_identity_id uuid NOT NULL REFERENCES identity.cp_identities (id),\
> expires_at timestamptz NOT NULL,\
> revoked_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CONSTRAINT chk_impersonation_max_4h CHECK (expires_at \<= created_at + interval '4 hours'),\
> CONSTRAINT chk_impersonation_four_eyes CHECK (support_identity_id \<\> approved_by_identity_id)\
> );\
> \
> -- 7. Монотонные эпохи ревокации (глобальные, per-account-member, per-account-all)\
> CREATE TABLE identity.cp_revocation_epochs (\
> scope_type text NOT NULL CHECK (scope_type IN ('global_identity', 'account_member', 'account_all')),\
> identity_id uuid NOT NULL, -- '00000000-0000-0000-0000-000000000000' для account_all\
> account_id uuid NOT NULL, -- '00000000-0000-0000-0000-000000000000' для global_identity\
> epoch bigint NOT NULL DEFAULT 1,\
> reason text NOT NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (scope_type, identity_id, account_id)\
> );\
> \
> RESET ROLE;

### 6.2 Три изолированных Redis-стора и управление Refresh-токенами

В Laravel 13.3+ указание SESSION_CONNECTION на отдельное Redis-соединение мутирует общий CacheRepository (issue \#59515<sup>122</sup>), а php artisan cache:clear в единой БД Redis стирает сессии<sup>123</sup>. При tenant.facilities.session = false и Redis 7 (--appendonly yes --appendfsync everysec --maxmemory-policy noeviction) обязательна жёсткая изоляция 3 сторов через SESSION_STORE=redis-session:

- cache.default -\> store redis-tenant (Redis DB 0, префикс t:{account_id}: под контролем CacheFacility).

- central_cache_stores -\> store redis-central (Redis DB 1, префикс cp:; хранит cp_revocation_epochs, cp_control_routes, публичные ключи Ed25519).

- session.store -\> store redis-session (Redis DB 2, префикс sess:; shared.session GlobalIdentity).

Для OAuth/мобильных клиентов применяется per-device ротация refresh-токенов (паттерн WorkOS<sup>124</sup>): каждое устройство держит собственную цепочку token_family_id в cp_refresh_tokens, чтобы штатная ротация на смартфоне не разлогинивала ноутбук; повторное предъявление уже ротированного токена (rotated_at IS NOT NULL) трактуется как компрометация и мгновенно отзывает все сессии идентичности с инкрементом cp_identities.global_revocation_epoch.

### 6.3 Диаграммы 4 потоков кросс-аккаунтной идентичности

#### Поток (a): Приглашение нового / существующего бухгалтера (инварианты Н1–Н4)

Публичный /register отсутствует (Н4). Поле delivery_email служит только адресом доставки письма; привязка org_users.id = cp_identities.id (Н1) происходит исключительно после явной аутентификации или создания пароля по одноразовому токену без авто-слияния по email или телефону (Н2).

> Фрагмент кода
>
> sequenceDiagram\
> participant Admin as "Admin (acc_2)"\
> participant Acc2 as "Tenant DB acc_2"\
> participant Mail as "Mail Transport"\
> participant Acct as "External Accountant"\
> participant IdP as "Control Plane (GlobalIdentity)"\
> \
> Admin-\>\>Acc2: POST /org/invitations (delivery_email, company_id, role_id)\
> Acc2-\>\>Acc2: INSERT org_invitations (token_hash, status='pending') \[NO identity lookup\]\
> Acc2--\>\>Mail: Send invite link with high-entropy raw token\
> Mail--\>\>Acct: Deliver email (transport ONLY - Н4)\
> Acct-\>\>IdP: GET /invites/accept?token=...\
> alt Accountant already has shared.session (from acc_1)\
> IdP--\>\>Acct: Explicit consent screen: Join acc_2 as identity_id=X\
> Acct-\>\>IdP: POST /invites/accept (CSRF + explicit confirm)\
> else No active session\
> Acct-\>\>IdP: Sign in to existing identity OR invite-only create (NO auto-merge - Н2)\
> end\
> IdP-\>\>Acc2: Verify token_hash & expires_at -\> UPSERT org_users (id = cp_identities.id \[Н1\])\
> Acc2-\>\>Acc2: INSERT org_company_members + role assignment + mark invite accepted\
> IdP-\>\>IdP: INSERT cp_identity_accounts (identity_id, acc_2, status='active')\
> IdP--\>\>Acct: Redirect to acc_2 workspace

#### Поток (b): Мгновенное переключение acc_1 \<-\> acc_2 без повторного логина

Применяется гибридная модель (паттерн WorkOS Org Switching + Clerk short-lived token<sup>124</sup>): единая долгоживущая shared.session (HttpOnly, Secure, SameSite=Lax) и короткоживущие Ed25519-подписанные **Account Access Assertions** с жёстким TTL = 45 с (фоновое обновление каждые 35 с или при переключении аккаунта). Алгоритм проверки жёстко фиксирован (EdDSA, запрет alg: none<sup>124</sup>).

> Фрагмент кода
>
> sequenceDiagram\
> participant Browser as "Browser (shared.session cookie)"\
> participant IdP as "Control Plane (GlobalIdentity)"\
> participant RCentral as "Redis Central (DB 1)"\
> participant App as "FlexCRM Runtime (acc_2)"\
> participant DB2 as "Tenant DB acc_2"\
> \
> Browser-\>\>IdP: POST /auth/switch-account (account_id=acc_2, company_id?)\
> IdP-\>\>IdP: Verify cp_idp_sessions (not revoked, global_epoch ok)\
> IdP-\>\>IdP: Verify cp_identity_accounts (identity_id, acc_2, status='active')\
> IdP-\>\>RCentral: Fetch account_revocation_epoch & global_epoch\
> IdP-\>\>IdP: Update cp_idp_sessions.active_account_id = acc_2\
> IdP--\>\>Browser: Issue Ed25519 Account Access Assertion (TTL=45s, sub, acc=acc_2, e_glob, e_acc, pv)\
> Browser-\>\>App: GET /api/crm/deals (Bearer Assertion)\
> App-\>\>App: Verify Ed25519 signature + exp\<=45s (0 CP DB queries)\
> App-\>\>DB2: SafeTenantRuntime -\> OrgScopeFacility -\> TenantSqlTransaction\
> DB2--\>\>App: Deals (RLS filtered by visible_company_ids)\
> App--\>\>Browser: 200 OK

#### Поток (c): Отзыв доступа wsp.member.remove в acc_1 -\> блокировка \<= 60 с при сбое async fan-out

Верхняя граница отзыва \<= 60 с при сохранении живой сессии в acc_2 обеспечивается двумя независимыми контурами. Внутри acc_1 удаление немедленно выставляет org_users.status = 'removed' и удаляет ключ локального кэша t:acc_1:user:{id}:state, чей TTL жёстко ограничен **\<= 30 с** (даже при сбое Redis-инвалидации и полном падении outbox в Control Plane доступ в acc_1 закрывается не позднее 30 с). При обратном отказе (отзыв инициирован в Control Plane, а fan-out в acc_1 упал) fail-safe срабатывает через истечение **45 с** TTL Account Access Assertion, поскольку Control Plane откажет в перевыпуске токена после проверки cp_identity_accounts и cp_revocation_epochs.

> Фрагмент кода
>
> sequenceDiagram\
> participant Admin1 as "Admin (acc_1)"\
> participant DB1 as "Tenant DB acc_1"\
> participant RTenant1 as "Redis Tenant DB 0 (TTL\<=30s)"\
> participant CP as "Control Plane (GlobalIdentity)"\
> participant Acct as "External Accountant"\
> participant DB2 as "Tenant DB acc_2"\
> \
> Admin1-\>\>DB1: wsp.member.remove(identity_id)\
> DB1-\>\>DB1: UPDATE org_users SET status='removed', revocation_epoch+1; DELETE memberships; INSERT outbox\
> DB1-\>\>RTenant1: DEL t:acc_1:user:{identity_id}:state (immediate)\
> DB1--xCP: Async outbox fan-out FAILS / delayed\
> Note over Acct,DB1: Accountant calls acc_1 with still-valid 45s Assertion\
> Acct-\>\>DB1: GET /api/acc_1/deals\
> DB1-\>\>RTenant1: Check local user status (miss or \<=30s TTL expiry)\
> RTenant1-\>\>DB1: SELECT status FROM org.org_users WHERE id = actor_id\
> DB1--\>\>Acct: 403 ACCOUNT_MEMBERSHIP_REVOKED (blocked in \<= 30s despite outbox failure)\
> Note over Acct,DB2: Accountant continues working in acc_2 uninterrupted\
> Acct-\>\>DB2: GET /api/acc_2/deals (independent acc_2 Assertion & org_users.status='active')\
> DB2--\>\>Acct: 200 OK\
> Note over DB1,CP: On outbox retry: CP sets cp_identity_accounts='removed' & bumps cp_revocation_epochs

#### Поток (d): Смена email/телефона без нарушения Н2 и синхронизация с 0 запросов к CP в hot path

> Фрагмент кода
>
> sequenceDiagram\
> participant User as "User (identity_id=U)"\
> participant CP as "Control Plane (cp_identities)"\
> participant Outbox as "CP Profile Sync Worker"\
> participant DB1 as "Tenant DB acc_1"\
> participant DB2 as "Tenant DB acc_2"\
> \
> User-\>\>CP: PATCH /identity/profile (email, phone, locale)\
> CP-\>\>CP: Verify email OTP + check uq_cp_identities_email_active (409 if taken, NO merge - Н2)\
> CP-\>\>CP: UPDATE cp_identities SET ..., profile_version = profile_version + 1 WHERE id = U\
> CP-\>\>Outbox: Enqueue identity.profile.updated (identity_id=U, profile_version=V)\
> Outbox-\>\>DB1: UPDATE org.org_users SET ..., profile_version=V WHERE id=U AND profile_version \< V\
> Outbox-\>\>DB2: UPDATE org.org_users SET ..., profile_version=V WHERE id=U AND profile_version \< V\
> Note over DB1,DB2: Hot path HTTP reads org.org_users.locale locally (tenant Redis TTL 30s) -\> 0 CP queries

## 7. Матрица атак изоляции и обязательные CI-негативы (db verify / V1..V7, К1–К5)

### 7.1 Матрица 14 векторов атак изоляции

| **\#** | **Вектор атаки** | **Зона / Блокер** | **Механизм защиты в FlexCRM** | **Автоматический тест CI** |
|----|----|----|----|----|
| 1 | **Connection pool bleed** (утечка SET / search_path / GUC между TX) | К1, К2 | Все GUC и search_path только через set_config(..., true) в TenantSqlTransaction; ATTR_DISABLE_PREPARES =\> true; ATTR_PERSISTENT =\> false<sup>2</sup> | T01: две последовательные TX на одном пулированном соединении (TX2 без GUC -\> 0 строк) |
| 2 | **Redis key collision / cache:clear сносит SSO** | К1, \#37 | 3 раздельных стора (redis-tenant DB 0 с префиксом t:{acc}:, redis-central DB 1, redis-session DB 2 через SESSION_STORE<sup>122</sup>) | T02: запись ключа в acc_1 не видна в acc_2; cache:clear не удаляет shared.session |
| 3 | **Queue ExtensionRef spoofing / stale actor replay** | К2, К3 | HMAC-SHA256 подпись конверта tenant.context/1 + проверка org_users.status = 'active' в воркере | T03: подмена companyId в Redis-payload -\> SignatureMismatch; удалённый actorId -\> RevokedActorException |
| 4 | **Open-TX restore bypass** (ConnectionHygiene::resetAll() пропускает активные TX) | К1, V4 | Проверка previous()-\>kind === 'missing' && transactionLevel() \> 0 в restore() -\> PoisonMonitor::poison() + ROLLBACK + purge() | T04: незакрытый BEGIN внутри tenant-фрейма поднимает poison flag и откатывает TX |
| 5 | **Empty-GUC / Missing-TX RLS bypass** | К2, К5 | Fail-closed: NULLIF(current_setting(..., true), '') -\> '{}'::uuid\[\] (0 строк на SELECT/UPDATE/DELETE, 42501 на INSERT/UPDATE WITH CHECK)<sup>97</sup> | T05: прямой DML под org_runtime без set_config -\> 0 строк / 42501 |
| 6 | **SECURITY DEFINER search_path hijack** | V2 | Все SECURITY DEFINER функции с SET search_path = \<trusted\>, pg_temp и REVOKE ALL FROM PUBLIC в одной TX<sup>85</sup> | T06 (V2): каталог-аудит pg_proc WHERE prosecdef = true |
| 7 | **pg_temp shadowing в multi-schema search_path** (PR-T1) | V2, К1 | SchemaSearchPath запрещает pg\_\* на входе и ставит pg_temp последним<sup>85</sup> | T07: CREATE TEMP TABLE org_departments под org_runtime не перекрывает org.org_departments |
| 8 | **StreamedResponse / BinaryFileResponse early restore** | К1, К2 | Обязательный ContextRequestBoundary::send(\$request, \$kernel) удерживает фрейм до конца стрима | T08: потоковый экспорт читает БД внутри callback стрима в контексте своей компании |
| 9 | **Backup snapshot replay / split-brain** | К4, \#29 | Сверка FileRecoveryAnchor == tenant_pg_control == cp_control_routes == public.tenant_binding.recovery_generation | T09: подмена public.tenant_binding.recovery_generation = G - 1 -\> 503 FENCED_RECOVERY_GENERATION |
| 10 | **Email/Phone account takeover (нарушение Н2/Н3)** | Н1–Н4 | Запрет авто-слияния по email/phone, phone без UNIQUE, delivery_email только транспорт, 0 публичного /register | T10: инвайт на существующий email не связывает identity без аутентифицированного accept; дубль phone разрешён |
| 11 | **ON CONFLICT DO UPDATE / RETURNING / MERGE оракул** | К2 | Все UNIQUE в company-scoped таблицах начинаются с company_id; WITH CHECK привязан к активной company_id<sup>92</sup> | T11: ON CONFLICT DO UPDATE / INSERT / UPDATE в чужую company_id под org_runtime -\> 42501 / 0 строк |
| 12 | **View ownership / Materialized view RLS bypass** | К2, V6 | Все VIEW строго с security_invoker = true; 0 MATERIALIZED VIEW в tenant-схемах<sup>95</sup> | T12 (V6): каталог-аудит pg_class WHERE relkind IN ('v','m') |
| 13 | **Ролевой дрейф (BYPASSRLS, запись в public.tenant_binding, мусор в public)** | V1, V7, К1 | PostgresBindingVerifier::verify() + CI-гейты V1 и V7 (жёсткий allowlist не-runtime BYPASSRLS ролей) | T13 (V1/V7): аудит public и pg_roles + UPDATE public.tenant_binding под org_runtime -\> 42501 |
| 14 | **system mode escalation / pg_advisory_lock leak** | V3, К2 | Политика system привязана только к \*\_maintenance/\*\_migrator; PHP-запрет system в HTTP SAPI; CI-гейт V3 на pg_advisory_lock | T14 (V3): SET LOCAL flexcrm.company_mode = 'system' под org_runtime возвращает 0 строк |

### 7.2 Автоматический CI-гейт db verify (V1..V7 + прямые PDO-негативы под org_runtime)

Гейты V1, V2, V5, V6, V7 исполняются SQL-аудитом каталога (любая возвращённая строка проваливает CI); V3 проверяется статическим анализом SQL/PHP-кода на запрет вызовов pg_advisory_lock( и pg_try_advisory_lock( (кроме \*\_xact_lock) плюс SQL-проверкой pg_locks; V4 проверяется PHPUnit-перехватчиком на HTTP/Redis-клиентах, бросающим исключение при DB::connection('tenant')-\>transactionLevel() \> 0.

> SQL
>
> -- =============================================================================\
> -- ЧАСТЬ A: Каталог-гейты V1, V2, V3 (runtime), V5, V6, V7 на тестовой acc\_\<hex\>\
> -- Любая возвращённая строка =\> FAIL CI\
> -- =============================================================================\
> \
> -- V1: В схеме public строго ТОЛЬКО public.tenant_binding (и её индексы/TOAST)\
> SELECT 'V1_PUBLIC_POLLUTION' AS gate, c.relname, c.relkind\
> FROM pg_catalog.pg_class c\
> JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace\
> WHERE n.nspname = 'public'\
> AND NOT (c.relname = 'tenant_binding' AND c.relkind = 'r')\
> AND c.relkind NOT IN ('i', 't')\
> UNION ALL\
> SELECT 'V1_PUBLIC_FUNC' AS gate, p.proname, 'f'\
> FROM pg_catalog.pg_proc p\
> JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace\
> WHERE n.nspname = 'public';\
> \
> -- V2: Все SECURITY DEFINER функции имеют SET search_path с pg_temp последним и REVOKE ALL FROM PUBLIC\
> SELECT 'V2_UNSAFE_SECDEF' AS gate, n.nspname \|\| '.' \|\| p.proname AS obj\
> FROM pg_catalog.pg_proc p\
> JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace\
> WHERE p.prosecdef = true\
> AND n.nspname NOT IN ('pg_catalog', 'information_schema')\
> AND (\
> NOT EXISTS (\
> SELECT 1 FROM unnest(coalesce(p.proconfig, '{}')) cfg\
> WHERE cfg ~ '^search_path=.\*,\s\*pg_temp\$'\
> )\
> OR pg_catalog.has_function_privilege('public', p.oid, 'EXECUTE')\
> );\
> \
> -- V3 (runtime check): 0 сессионных advisory-блокировок на БД (разрешены только xact-локи)\
> SELECT 'V3_SESSION_ADVISORY_LOCK' AS gate, pid::text AS obj\
> FROM pg_catalog.pg_locks\
> WHERE locktype = 'advisory' AND database = (SELECT oid FROM pg_database WHERE datname = current_database())\
> AND virtualtransaction IS NULL;\
> \
> -- V5: Все прикладные таблицы имеют И ENABLE, И FORCE ROW LEVEL SECURITY\
> SELECT 'V5_MISSING_FORCE_RLS' AS gate, n.nspname \|\| '.' \|\| c.relname AS obj\
> FROM pg_catalog.pg_class c\
> JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace\
> WHERE n.nspname IN ('org', 'access', 'crm', 'tasks', 'office_ops', 'commerce', 'files', 'comms', 'social', 'audit', 'ai')\
> AND c.relkind IN ('r', 'p')\
> AND c.relname NOT IN ('org_tree_meta', 'org_entitlement_cache')\
> AND NOT (c.relrowsecurity AND c.relforcerowsecurity);\
> \
> -- V6: Все VIEW имеют security_invoker=true; 0 MATERIALIZED VIEW в прикладных схемах\
> SELECT 'V6_UNSAFE_VIEW' AS gate, n.nspname \|\| '.' \|\| c.relname AS obj\
> FROM pg_catalog.pg_class c\
> JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace\
> WHERE n.nspname NOT LIKE 'pg\_%' AND n.nspname \<\> 'information_schema'\
> AND (\
> c.relkind = 'm'\
> OR (c.relkind = 'v' AND NOT ('security_invoker=true' = ANY (coalesce(c.reloptions, '{}'))))\
> );\
> \
> -- V7: Runtime-роли не имеют опасных атрибутов и прав записи в public.tenant_binding;\
> -- BYPASSRLS разрешён строго allowlist служебных ролей чтения/архивации\
> SELECT 'V7_DANGEROUS_RUNTIME_ROLE' AS gate, rolname AS obj\
> FROM pg_catalog.pg_roles\
> WHERE rolname LIKE '%\_runtime'\
> AND (rolsuper OR rolbypassrls OR rolcreatedb OR rolcreaterole OR rolreplication\
> OR pg_catalog.has_table_privilege(rolname, 'public.tenant_binding', 'INSERT, UPDATE, DELETE, TRUNCATE'))\
> UNION ALL\
> SELECT 'V7_UNEXPECTED_BYPASSRLS_ROLE' AS gate, rolname AS obj\
> FROM pg_catalog.pg_roles\
> WHERE rolbypassrls = true AND rolsuper = false\
> AND rolname NOT IN ('flexcrm_archiver', 'flexcrm_replicator', 'org_tree_reader');
>
> PHP
>
> \<?php\
> declare(strict_types=1);\
> \
> namespace FlexCRM\Testing\Isolation;\
> \
> use Pdo\Pgsql;\
> use PHPUnit\Framework\Assert;\
> \
> /\*\*\
> \* Прямые PDO-негативы Красной зоны (К1-К5) строго под непривилегированной ролью org_runtime.\
> \* Требует тестовую БД с двумя компаниями (\$companyA, \$companyB) и отделами в обеих.\
> \*/\
> final class TenantRlsNegativeVerifier\
> {\
> public function verifyAll(\
> Pgsql \$runtimePdo,\
> string \$accountId,\
> string \$companyA,\
> string \$companyB,\
> string \$deptBId,\
> ): void {\
> // T05: Пустые GUC -\> fail-closed (0 строк на SELECT, SQLSTATE 42501 на INSERT)\
> \$runtimePdo-\>beginTransaction();\
> Assert::assertSame(0, (int) \$runtimePdo-\>query('SELECT count(\*) FROM org.org_departments')-\>fetchColumn());\
> \$this-\>assertSqlState42501(fn () =\> \$runtimePdo-\>exec(\
> "INSERT INTO org.org_departments (company_id, label, path, name)\
> VALUES ('{\$companyA}', 'd_00000000000000000000000000000001', 'd_00000000000000000000000000000001', 'Evil')"\
> ));\
> \$runtimePdo-\>rollBack();\
> \
> // T14: Попытка эскалации flexcrm.company_mode='system' под org_runtime -\> 0 строк\
> \$runtimePdo-\>beginTransaction();\
> \$stmt = \$runtimePdo-\>prepare("SELECT pg_catalog.set_config('flexcrm.company_mode', 'system', true)");\
> \$stmt-\>execute();\
> Assert::assertSame(0, (int) \$runtimePdo-\>query('SELECT count(\*) FROM org.org_departments')-\>fetchColumn());\
> \$runtimePdo-\>rollBack();\
> \
> // T11: В контексте companyA невозможны SELECT, UPDATE, INSERT и ON CONFLICT DO UPDATE в companyB\
> \$runtimePdo-\>beginTransaction();\
> \$this-\>bindContext(\$runtimePdo, \$accountId, \$companyA, 'scoped', "{{\$companyA}}");\
> \$stmt = \$runtimePdo-\>prepare('SELECT count(\*) FROM org.org_departments WHERE company_id = :b');\
> \$stmt-\>execute(\['b' =\> \$companyB\]);\
> Assert::assertSame(0, (int) \$stmt-\>fetchColumn(), 'Cross-company SELECT leaked!');\
> \
> \$upd = \$runtimePdo-\>prepare("UPDATE org.org_departments SET name = 'Pwned' WHERE id = :id");\
> \$upd-\>execute(\['id' =\> \$deptBId\]);\
> Assert::assertSame(0, \$upd-\>rowCount(), 'Cross-company UPDATE affected rows!');\
> \
> \$this-\>assertSqlState42501(fn () =\> \$runtimePdo-\>exec(\
> "INSERT INTO org.org_departments (company_id, label, path, name)\
> VALUES ('{\$companyB}', 'd_00000000000000000000000000000002', 'd_00000000000000000000000000000002', 'Spoofed')"\
> ));\
> \$runtimePdo-\>rollBack();\
> \
> // T07: pg_temp shadowing не перекрывает org.org_departments\
> \$runtimePdo-\>beginTransaction();\
> \$this-\>bindContext(\$runtimePdo, \$accountId, \$companyA, 'scoped', "{{\$companyA}}");\
> \$runtimePdo-\>exec('CREATE TEMP TABLE org_departments (id int) ON COMMIT DROP');\
> \$cols = \$runtimePdo-\>query("SELECT count(\*) FROM org_departments WHERE company_id = '{\$companyA}'")-\>fetchColumn();\
> Assert::assertGreaterThan(0, (int) \$cols, 'pg_temp shadowed org.org_departments!');\
> \$runtimePdo-\>rollBack();\
> \
> // T13: Попытка модификации public.tenant_binding под org_runtime -\> 42501\
> \$this-\>assertSqlState42501(fn () =\> \$runtimePdo-\>exec('UPDATE public.tenant_binding SET incarnation = 999'));\
> \
> // T15: Верификация EXPLAIN в PG 19 (InitPlan + Index Cond)\
> // На малой тестовой таблице (\<1000 строк) отключаем Seq Scan для проверки проталкивания в Index Cond;\
> // на нагрузочном стенде (\>=100k строк) проверка обязана проходить при enable_seqscan = on.\
> \$runtimePdo-\>beginTransaction();\
> \$this-\>bindContext(\$runtimePdo, \$accountId, \$companyA, 'scoped', "{{\$companyA}}");\
> \$runtimePdo-\>exec('SET LOCAL enable_seqscan = off');\
> \$plan = implode("\n", \$runtimePdo-\>query(\
> 'EXPLAIN (FORMAT TEXT) SELECT id FROM org.org_departments WHERE parent_id IS NULL'\
> )-\>fetchAll(\PDO::FETCH_COLUMN));\
> Assert::assertStringContainsString('InitPlan', \$plan, 'RLS policy failed to hoist into InitPlan!');\
> Assert::assertStringContainsString('Index Cond', \$plan, 'RLS policy failed to push company_id into Index Cond!');\
> \$runtimePdo-\>rollBack();\
> }\
> \
> private function bindContext(Pgsql \$pdo, string \$acc, string \$comp, string \$mode, string \$visibleArray): void\
> {\
> \$stmt = \$pdo-\>prepare(\
> "SELECT\
> pg_catalog.set_config('search_path', 'org, access, crm, ext, pg_temp', true),\
> pg_catalog.set_config('flexcrm.account_id', :acc, true),\
> pg_catalog.set_config('flexcrm.company_id', :comp, true),\
> pg_catalog.set_config('flexcrm.company_mode', :mode, true),\
> pg_catalog.set_config('flexcrm.visible_company_ids', :vis, true)"\
> );\
> \$stmt-\>execute(\['acc' =\> \$acc, 'comp' =\> \$comp, 'mode' =\> \$mode, 'vis' =\> \$visibleArray\]);\
> }\
> \
> private function assertSqlState42501(callable \$fn): void\
> {\
> try {\
> \$fn();\
> Assert::fail('Expected PostgreSQL SQLSTATE 42501 (insufficient_privilege / RLS violation).');\
> } catch (\PDOException \$e) {\
> Assert::assertSame('42501', (string) \$e-\>getCode(), "Unexpected SQLSTATE: {\$e-\>getMessage()}");\
> }\
> }\
> }

## 8. Граница Upstream (axiomasoft/tenant / tenant-postgres) vs FlexCRM Host

| **Компонент / Артефакт** | **Владелец (Пакет / Модуль)** | **Продуктовая нейтральность** | **Статус / PR** |
|----|----|----|----|
| Multi-schema search_path в DatabaseFacility, валидатор SchemaSearchPath (regex + pg_temp last), квалифицированный public.tenant_binding в PostgresBindingVerifier, очистка search_path в restore() | **Upstream:** axiomasoft/tenant-postgres + axiomasoft/tenant-laravel | 100% нейтральный (переиспользуем в FlexCMS) | **PR-T1 (Блокер Phase 02)** |
| Явный STRATEGY = WAL_LOG при клонировании шаблона, запечатывание ALLOW_CONNECTIONS = false, pre-check слотов/подписок перед DROP DATABASE WITH (FORCE), разделение dropUnactivated() vs archiveAndDrop() (под BYPASSRLS-архиватором) | **Upstream:** axiomasoft/tenant-postgres | 100% нейтральный (PG 16–19 best practices) | **PR-T2 (Phase 02)** |
| TenantSqlTransaction хук для пакетированного set_config и опциональный PoisonExitTrap (SIGQUIT на dirty restore для снятия pm.max_requests=1 в v2) | **Upstream:** axiomasoft/tenant + axiomasoft/tenant-laravel | 100% нейтральный | **PR-T3 (Stage 2B / v2)** |
| 8 таблиц tenant_pg\_\*, FileRecoveryAnchor, PostgresBindingVerifier, QueueContextBoundary (tenant.context/1), ContextRequestBoundary::send() | **Upstream:** axiomasoft/tenant\* (база 1.0.x-dev) | 100% нейтральный | Уже в 1.0.x-dev |
| cp_accounts, cp_domains, cp_provisioning_sagas (контракт flex1.ru, RFC 8785 JCS input_hash, 3 ретрая, watchdog \<= 15 мин, квоты Tariffler) | **Host:** apps/control-plane/Provisioning | Специфично для FlexCRM | Phase 02 |
| cp_fleet_migrations, cp_schema_states, cp_control_routes, оркестратор канареечных волн, детектор дрейфа schema_digest, runbook переноса \<= 50 ГБ / \> 50 ГБ | **Host:** apps/control-plane/Provisioning | Специфично для SLA и топологии FlexCRM | Phase 02 / Stage 1 |
| cp_identities, cp_identity_accounts, cp_idp_sessions, cp_oauth_clients, cp_refresh_tokens, cp_impersonation_grants, cp_revocation_epochs, shared.session, 45 с Ed25519 Assertion, инварианты Н1–Н4 | **Host:** apps/control-plane/GlobalIdentity | Специфично для кросс-аккаунтного SSO FlexCRM | Phase 02 |
| Таблицы org\_\* (ltree, РФ реквизиты без UNIQUE), org_tree_reader + org.resolve_visible_companies(), OrgScopeExtensionDecoder (flexcrm:org_scope/1), OrgScopeFacility, L2 ENABLE + FORCE RLS политики и org_entitlement_cache | **Host:** apps/crm-core/OrgStructure | Специфично для FlexCRM L2 | Phase 02 |
| tools/bin/provision-sim (solo_basic, smb_pro, holding_construction_ent, verify, teardown с 4-факторным TestResourceGuard) и CI-гейты V1..V7 / К1–К5 | **Host:** tools/bin + tests/Isolation | Специфично для FlexCRM | Phase 02 |

#### Источники

1.  PostgreSQL 19.0 Release Notes, [<u>https://www.postgresql.org/docs/release/19.0/</u>](https://www.postgresql.org/docs/release/19.0/)

2.  PHP-FPM and PostgreSQL Connection Exhaustion - Gold Lapel, [<u>https://goldlapel.com/grounds/connection-pooling/php-fpm-postgres-connection-exhaustion</u>](https://goldlapel.com/grounds/connection-pooling/php-fpm-postgres-connection-exhaustion)

3.  PgBouncer changelog, [<u>https://www.pgbouncer.org/changelog.html</u>](https://www.pgbouncer.org/changelog.html)

4.  [<u>unknown_url</u>](http://docs.google.com/unknown_url)

5.  infinite recursion detected in policy: causes and fixes - Now-Next, [<u>https://now-next.nl/en/insights/postgresql-infinite-recursion-detected-in-policy-for-relation/</u>](https://now-next.nl/en/insights/postgresql-infinite-recursion-detected-in-policy-for-relation/)

6.  PostgreSQL RLS Is Fail-Closed, But Is It Fast? Making django-rls, [<u>https://dev.to/dvoraj75/postgresql-rls-is-fail-closed-but-is-it-fast-making-django-rls-tenants-index-friendly-2j18</u>](https://dev.to/dvoraj75/postgresql-rls-is-fail-closed-but-is-it-fast-making-django-rls-tenants-index-friendly-2j18)

7.  Postgres Row-Level Security: Policies That Actually Work \| myDBA.dev, [<u>https://mydba.dev/blog/postgres-row-level-security-guide</u>](https://mydba.dev/blog/postgres-row-level-security-guide)

8.  Postgres row-level security: four ways it fails without an error - Feddy, [<u>https://feddy.app/blog/postgres-row-level-security-silent-failures</u>](https://feddy.app/blog/postgres-row-level-security-silent-failures)

9.  Trust Center \| Odoo, [<u>https://www.odoo.com/trust-center</u>](https://www.odoo.com/trust-center)

10. Multiple PostgreSQL servers behind Odoo - Oduist Connect, [<u>https://oduist.com/blog/odoo-experience-2025-ai-summaries-2/355-multiple-postgresql-servers-behind-odoo-356/</u>](https://oduist.com/blog/odoo-experience-2025-ai-summaries-2/355-multiple-postgresql-servers-behind-odoo-356/)

11. Odoo PostgreSQL Performance: Tuning Buffers and Workers, [<u>https://sysophost.com/blog/odoo-postgresql-performance-tuning-buffers-workers</u>](https://sysophost.com/blog/odoo-postgresql-performance-tuning-buffers-workers)

12. Odoo and PostgreSQL Performance Tuning Guide, [<u>https://cloudpepper.io/blog/optimize-odoo-and-postgresql-performance-tuning-guide/</u>](https://cloudpepper.io/blog/optimize-odoo-and-postgresql-performance-tuning-guide/)

13. Odoo Performance Tuning: PostgreSQL and Server Optimization, [<u>https://ecosire.com/blog/odoo-performance-tuning-postgresql</u>](https://ecosire.com/blog/odoo-performance-tuning-postgresql)

14. Odoo PgBouncer Guide: Session vs Transaction Pooling, [<u>https://iventureteam.com/blog/odoo-pgbouncer-guide-session-vs-transaction-pooling-for-odoo-19-20/</u>](https://iventureteam.com/blog/odoo-pgbouncer-guide-session-vs-transaction-pooling-for-odoo-19-20/)

15. patterns/reference/ops/deployment-stamps.md at main - GitHub, [<u>https://github.com/sanzgiri/patterns/blob/main/reference/ops/deployment-stamps.md</u>](https://github.com/sanzgiri/patterns/blob/main/reference/ops/deployment-stamps.md)

16. Multi-Tenant SaaS Architecture — Isolation Models and Noisy, [<u>https://systemdesigntutorial.com/m68-multi-tenant-saas.html</u>](https://systemdesigntutorial.com/m68-multi-tenant-saas.html)

17. Architecting SaaS Multi-Tenancy for Isolation and Scale - Educative.io, [<u>https://www.educative.io/newsletter/system-design/architecting-saas-multi-tenancy-for-isolation-and-scale</u>](https://www.educative.io/newsletter/system-design/architecting-saas-multi-tenancy-for-isolation-and-scale)

18. Slack Partner Pocket Guide - Salesforce, [<u>https://cloud.mail.salesforce.com/slackpartnerpocketguide</u>](https://cloud.mail.salesforce.com/slackpartnerpocketguide)

19. Slack updates and changes, [<u>https://slack.com/help/articles/115004846068-Slack-updates-and-changes</u>](https://slack.com/help/articles/115004846068-Slack-updates-and-changes)

20. How Cell-Based Architecture Enhances Modern Distributed Systems, [<u>https://www.infoq.com/articles/cell-based-architecture-distributed-systems/</u>](https://www.infoq.com/articles/cell-based-architecture-distributed-systems/)

21. Shopify's Architecture by Simon Eskildsen - João Vieira, [<u>https://vieira.pt/posts/goto17-shopify/</u>](https://vieira.pt/posts/goto17-shopify/)

22. Shard Balancing: Moving Shops Confidently with Zero-Downtime at, [<u>https://shopify.engineering/mysql-database-shard-balancing-terabyte-scale</u>](https://shopify.engineering/mysql-database-shard-balancing-terabyte-scale)

23. Shopify System Design Interview: What the Bar Actually Tests, [<u>https://spacecomplexity.ai/blog/shopify-system-design-interview</u>](https://spacecomplexity.ai/blog/shopify-system-design-interview)

24. Shopify's Petabyte-Scale MySQL Database Management - Talent500, [<u>https://talent500.com/blog/shopify-petabyte-scale-mysql-database-management/</u>](https://talent500.com/blog/shopify-petabyte-scale-mysql-database-management/)

25. Multi-Tenancy Architecture: The CEO's Guide to SaaS Economics, [<u>https://www.saasceo.com/multi-tenancy-architecture/</u>](https://www.saasceo.com/multi-tenancy-architecture/)

26. instant/client/www/\_posts/architecture.md at main - GitHub, [<u>https://github.com/instantdb/instant/blob/main/client/www/\_posts/architecture.md</u>](https://github.com/instantdb/instant/blob/main/client/www/_posts/architecture.md)

27. How to Build an App Like Linear: Architecture, Stack, and Tradeoffs, [<u>https://howworks.ai/blog/how-to-build-an-app-like-linear</u>](https://howworks.ai/blog/how-to-build-an-app-like-linear)

28. B2B SaaS Multi-Tenant Architecture: PostgreSQL RLS vs. Schema, [<u>https://metadesignsolutions.com/blog/b2b-saas-multi-tenant-architecture-postgresql-rls-nodejs-go</u>](https://metadesignsolutions.com/blog/b2b-saas-multi-tenant-architecture-postgresql-rls-nodejs-go)

29. Инженер по оптимизации высоконагруженных проектов, [<u>https://careers.bitrix24.ru/jobs/development/highload-engineer/</u>](https://careers.bitrix24.ru/jobs/development/highload-engineer/)

30. Анализ вакансий ИТ в Москве: системное администрирование, [<u>https://habr.com/ru/articles/850054/</u>](https://habr.com/ru/articles/850054/)

31. Шардинг - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=48&LESSON_ID=2690</u>](https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=48&LESSON_ID=2690)

32. Which databases avoid connection limits in serverless applications?, [<u>https://neon.com/faqs/databases-avoid-connection-limits-serverless-applications</u>](https://neon.com/faqs/databases-avoid-connection-limits-serverless-applications)

33. It is time for databases to care about customers! - Nile Postgres, [<u>https://www.thenile.dev/blog/nile-public-launch</u>](https://www.thenile.dev/blog/nile-public-launch)

34. Zero downtime Postgres upgrades using logical replication - Reddit, [<u>https://www.reddit.com/user/gadget_dev/comments/1n1oi04/zero_downtime_postgres_upgrades_using_logical/</u>](https://www.reddit.com/user/gadget_dev/comments/1n1oi04/zero_downtime_postgres_upgrades_using_logical/)

35. Nile Postgres, [<u>https://www.thenile.dev/</u>](https://www.thenile.dev/)

36. Sharding our core Postgres database (without any downtime), [<u>https://gadget.dev/blog/sharding-our-core-postgres-database-without-any-downtime</u>](https://gadget.dev/blog/sharding-our-core-postgres-database-without-any-downtime)

37. PgBouncer vs pgcat vs Supavisor 2026 — PkgPulse Guides, [<u>https://www.pkgpulse.com/guides/pgbouncer-vs-pgcat-vs-supavisor-postgresql-connection-2026</u>](https://www.pkgpulse.com/guides/pgbouncer-vs-pgcat-vs-supavisor-postgresql-connection-2026)

38. [<u>https://www.pgbouncer.org/config.html</u>](https://www.pgbouncer.org/config.html)

39. PgBouncer vs Odyssey: Choose the Right PostgreSQL Pooler, [<u>https://medium.com/@mafireedigital/pgbouncer-vs-odyssey-choose-the-right-postgresql-pooler-eec84be1278d</u>](https://medium.com/@mafireedigital/pgbouncer-vs-odyssey-choose-the-right-postgresql-pooler-eec84be1278d)

40. Mastering PostgreSQL Connection Pooling with Odyssey - Medium, [<u>https://medium.com/@jayantanand00/mastering-postgresql-connection-pooling-with-odyssey-53008942978a</u>](https://medium.com/@jayantanand00/mastering-postgresql-connection-pooling-with-odyssey-53008942978a)

41. odyssey.conf - yandex - GitHub, [<u>https://github.com/yandex/odyssey/blob/master/odyssey.conf</u>](https://github.com/yandex/odyssey/blob/master/odyssey.conf)

42. Internal structures - Odyssey, [<u>https://pg-odyssey.tech/development/internals.html</u>](https://pg-odyssey.tech/development/internals.html)

43. GitHub - supabase/supavisor: A cloud-native, multi-tenant Postgres, [<u>https://github.com/supabase/supavisor</u>](https://github.com/supabase/supavisor)

44. Supavisor: Scaling Postgres to 1 Million Connections - Supabase, [<u>https://supabase.com/blog/supavisor-1-million</u>](https://supabase.com/blog/supavisor-1-million)

45. [<u>https://pg-odyssey.tech/configuration/global.html</u>](https://pg-odyssey.tech/configuration/global.html)

46. odyssey/docs/configuration/rules.md at master - GitHub, [<u>https://github.com/yandex/odyssey/blob/master/docs/configuration/rules.md</u>](https://github.com/yandex/odyssey/blob/master/docs/configuration/rules.md)

47. [<u>https://pg-odyssey.tech/configuration/rules.html</u>](https://pg-odyssey.tech/configuration/rules.html)

48. RELOAD stalls accepting new connections while it reads config files, [<u>https://github.com/yandex/odyssey/issues/1665</u>](https://github.com/yandex/odyssey/issues/1665)

49. odyssey/docs/features/online-restart.md at master - GitHub, [<u>https://github.com/yandex/odyssey/blob/master/docs/features/online-restart.md?ref=revisit.tech</u>](https://github.com/yandex/odyssey/blob/master/docs/features/online-restart.md?ref=revisit.tech)

50. Supabase Under the Hood: PostgreSQL Architecture, Row Level, [<u>https://weboptimo.pl/en/articles/supabase-architecture-postgresql-self-hosting-deployment</u>](https://weboptimo.pl/en/articles/supabase-architecture-postgresql-self-hosting-deployment)

51. Postgres relation files, filed under base/ \| boringSQL, [<u>https://boringsql.com/posts/files-forks-and-relfilenodes/</u>](https://boringsql.com/posts/files-forks-and-relfilenodes/)

52. Database internals (part 1): notes on storage engines and PostgreSQL, [<u>https://strafo.net/blog/postgresql-internals/</u>](https://strafo.net/blog/postgresql-internals/)

53. 66.1. Database File Layout, [<u>https://access.crunchydata.com/documentation/postgresql18/18.7/storage-file-layout.html</u>](https://access.crunchydata.com/documentation/postgresql18/18.7/storage-file-layout.html)

54. [<u>https://www.postgresql.org/docs/current/runtime-config-statistics.html</u>](https://www.postgresql.org/docs/current/runtime-config-statistics.html)

55. postgres/src/include/utils/pgstat_internal.h at master - GitHub, [<u>https://github.com/postgres/postgres/blob/master/src/include/utils/pgstat_internal.h</u>](https://github.com/postgres/postgres/blob/master/src/include/utils/pgstat_internal.h)

56. Postgresql (Grade A) - Claude Skill - Skills Directory, [<u>https://www.skillsdirectory.com/skills/chrishuffman5-postgresql</u>](https://www.skillsdirectory.com/skills/chrishuffman5-postgresql)

57. [<u>https://www.postgresql.org/docs/current/runtime-config-locks.html</u>](https://www.postgresql.org/docs/current/runtime-config-locks.html)

58. [<u>https://www.postgresql.org/docs/current/runtime-config-resource.html</u>](https://www.postgresql.org/docs/current/runtime-config-resource.html)

59. All Your GUCs in a Row: max_files_per_process - The Build, [<u>https://thebuild.com/blog/all-your-gucs-in-a-row-max_files_per_process/</u>](https://thebuild.com/blog/all-your-gucs-in-a-row-max_files_per_process/)

60. [<u>https://www.postgresql.org/docs/current/runtime-config-autovacuum.html</u>](https://www.postgresql.org/docs/current/runtime-config-autovacuum.html)

61. How much shared memory does Postgresql need per, [<u>https://stackoverflow.com/questions/65079580/how-much-shared-memory-does-postgresql-need-per-max-locks-per-transaction</u>](https://stackoverflow.com/questions/65079580/how-much-shared-memory-does-postgresql-need-per-max-locks-per-transaction)

62. Understanding max_locks_per_transaction - Postgres Pro, [<u>https://postgrespro.ru/list/thread-id/2667637</u>](https://postgrespro.ru/list/thread-id/2667637)

63. [<u>https://www.postgresql.org/docs/current/routine-vacuuming.html</u>](https://www.postgresql.org/docs/current/routine-vacuuming.html)

64. Documentation: 9.1: Managing Kernel Resources - PostgreSQL, [<u>https://www.postgresql.org/docs/9.1/kernel-resources.html</u>](https://www.postgresql.org/docs/9.1/kernel-resources.html)

65. autovacuum_worker_slots parameter - PostgreSQL Documentation, [<u>https://postgresqlco.nf/doc/en/param/autovacuum_worker_slots/</u>](https://postgresqlco.nf/doc/en/param/autovacuum_worker_slots/)

66. PostgreSQL 18: Change the maximum number of autovacuum, [<u>https://www.dbi-services.com/blog/postgresql-18-change-the-maximum-number-of-autovacuum-workers-on-the-fly/</u>](https://www.dbi-services.com/blog/postgresql-18-change-the-maximum-number-of-autovacuum-workers-on-the-fly/)

67. All Your GUCs in a Row: autovacuum_naptime ... - The Build, [<u>https://thebuild.com/blog/all-your-gucs-in-a-row-autovacuumnaptime-autovacuumvacuumcostdelay-autovacuumvacuumcostlimit/</u>](https://thebuild.com/blog/all-your-gucs-in-a-row-autovacuumnaptime-autovacuumvacuumcostdelay-autovacuumvacuumcostlimit/)

68. postgres - Official Image - Docker Hub, [<u>https://hub.docker.com/\_/postgres</u>](https://hub.docker.com/_/postgres)

69. PostgreSQL in Docker for Production: Complete Guide, [<u>https://www.alekseialeinikov.com/en/blog/topics/data/postgresql-in-docker-production</u>](https://www.alekseialeinikov.com/en/blog/topics/data/postgresql-in-docker-production)

70. out of shared memory in PostgreSQL: the lock table - Now-Next, [<u>https://now-next.nl/en/insights/postgresql-out-of-shared-memory-max-locks-per-transaction/</u>](https://now-next.nl/en/insights/postgresql-out-of-shared-memory-max-locks-per-transaction/)

71. pgBackRest: PostgreSQL Backup, Restore and PITR - SimpleBackups, [<u>https://simplebackups.com/blog/pgbackrest-postgresql-backup-guide</u>](https://simplebackups.com/blog/pgbackrest-postgresql-backup-guide)

72. Releases - pgBackRest, [<u>https://pgbackrest.org/release.html</u>](https://pgbackrest.org/release.html)

73. pgBackRest vs Barman vs WAL-G: Postgres Backups Compared, [<u>https://www.kunalganglani.com/blog/postgresql-backup-tools-compared</u>](https://www.kunalganglani.com/blog/postgresql-backup-tools-compared)

74. pgBackRest with S3 — The Complete Hands-On Guide to Backup, [<u>https://shivam2003.com/posts/pgbackrest-s3-guide</u>](https://shivam2003.com/posts/pgbackrest-s3-guide)

75. pgSafe/FUNCTIONALITY_GAPS.md at main - GitHub, [<u>https://github.com/vyruss/pgSafe/blob/main/FUNCTIONALITY_GAPS.md</u>](https://github.com/vyruss/pgSafe/blob/main/FUNCTIONALITY_GAPS.md)

76. Configuration Reference - pgBackRest, [<u>https://pgbackrest.org/configuration.html</u>](https://pgbackrest.org/configuration.html)

77. Debian & Ubuntu User Guide - pgBackRest, [<u>https://pgbackrest.org/user-guide.html</u>](https://pgbackrest.org/user-guide.html)

78. PostgreSQL - WAL-G - Read the Docs, [<u>https://wal-g.readthedocs.io/PostgreSQL/</u>](https://wal-g.readthedocs.io/PostgreSQL/)

79. Pdo\Pgsql - Manual - PHP, [<u>https://www.php.net/manual/en/class.pdo-pgsql.php</u>](https://www.php.net/manual/en/class.pdo-pgsql.php)

80. PostgreSQL PDO Driver (PDO_PGSQL) - PHP, [<u>https://www.php.net/manual/en/ref.pdo-pgsql.php</u>](https://www.php.net/manual/en/ref.pdo-pgsql.php)

81. [<u>https://www.postgresql.org/docs/current/sql-set-transaction.html</u>](https://www.postgresql.org/docs/current/sql-set-transaction.html)

82. Postgres Advisory Locks: pg_advisory_xact_lock vs Row Locks, [<u>https://dteather.com/blogs/postgres-advisory-locks/</u>](https://dteather.com/blogs/postgres-advisory-locks/)

83. Postgres Advisory Locks: A Practical Guide with Examples, [<u>https://chat2db.ai/resources/blog/postgres-advisory-locks-guide</u>](https://chat2db.ai/resources/blog/postgres-advisory-locks-guide)

84. Storage - Odyssey, [<u>https://pg-odyssey.tech/configuration/storage.html</u>](https://pg-odyssey.tech/configuration/storage.html)

85. [<u>https://www.postgresql.org/docs/current/sql-createfunction.html</u>](https://www.postgresql.org/docs/current/sql-createfunction.html)

86. [<u>https://www.postgresql.org/docs/current/ddl-schemas.html</u>](https://www.postgresql.org/docs/current/ddl-schemas.html)

87. [<u>https://keplaris.com/blogs/postgres-rls-performance</u>](https://keplaris.com/blogs/postgres-rls-performance)

88. PostgreSQL 18 Released!, [<u>https://www.postgresql.org/about/news/postgresql-18-released-3142/</u>](https://www.postgresql.org/about/news/postgresql-18-released-3142/)

89. PostgreSQL 17: Part 5 or CommitFest 2024-03 - Habr, [<u>https://habr.com/en/companies/postgrespro/articles/846388/</u>](https://habr.com/en/companies/postgrespro/articles/846388/)

90. PostgreSQL RLS Performance: Fixing Slow Policies – Chat2DB, [<u>https://chat2db.ai/resources/blog/postgres-rls-performance-tuning</u>](https://chat2db.ai/resources/blog/postgres-rls-performance-tuning)

91. The planner study: a fenced HNSW ordering at every reader breadth, [<u>https://pgxn.org/dist/pg_rebac/0.3.0/docs/planner.html</u>](https://pgxn.org/dist/pg_rebac/0.3.0/docs/planner.html)

92. Documentation: 19: CREATE POLICY - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-createpolicy.html</u>](https://www.postgresql.org/docs/current/sql-createpolicy.html)

93. Documentation: 18: E.1. Release 18.7 - PostgreSQL, [<u>https://www.postgresql.org/docs/current/release-18-7.html</u>](https://www.postgresql.org/docs/current/release-18-7.html)

94. [<u>https://www.postgresql.org/docs/current/ddl-rowsecurity.html</u>](https://www.postgresql.org/docs/current/ddl-rowsecurity.html)

95. PostgreSQL row-level security for SaaS: what we measured, [<u>https://now-next.nl/en/insights/postgresql-row-level-security-multi-tenant-saas/</u>](https://now-next.nl/en/insights/postgresql-row-level-security-multi-tenant-saas/)

96. Documentation: 19: CREATE VIEW - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-createview.html</u>](https://www.postgresql.org/docs/current/sql-createview.html)

97. PostgreSQL RLS vs Schema-per-Tenant Benchmarks 2026, [<u>https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026</u>](https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026)

98. Advisors \| Supabase Docs, [<u>https://supabase.com/docs/guides/observability/advisors</u>](https://supabase.com/docs/guides/observability/advisors)

99. Top 32 Supabase Interview Questions and Answers \[2026\], [<u>https://www.secondtalent.com/interview-guide/supabase/</u>](https://www.secondtalent.com/interview-guide/supabase/)

100. Relevance Is Not Permission: Filter-First Vector Search in PostgreSQL, [<u>https://vibhorkumar.wordpress.com/2026/11/21/relevance-is-not-permission-filter-first-vector-search-in-postgresql/</u>](https://vibhorkumar.wordpress.com/2026/11/21/relevance-is-not-permission-filter-first-vector-search-in-postgresql/)

101. [<u>https://www.postgresql.org/docs/current/ltree.html</u>](https://www.postgresql.org/docs/current/ltree.html)

102. RFC 8785: JSON Canonicalization Scheme (JCS), [<u>https://www.rfc-editor.org/info/rfc8785/</u>](https://www.rfc-editor.org/info/rfc8785/)

103. Idea: canonical / deterministic serialization (RFC 8785 JCS) \#5297, [<u>https://github.com/nlohmann/json/issues/5297</u>](https://github.com/nlohmann/json/issues/5297)

104. RFC 8785 JCS canonical JSON diverges between JS and Python, [<u>https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942?tag=python&sort=hot&page=10</u>](https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942?tag=python&sort=hot&page=10)

105. canonical-json - NPM, [<u>https://www.npmjs.com/package/canonical-json</u>](https://www.npmjs.com/package/canonical-json)

106. Documentation: 19: CREATE DATABASE - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-createdatabase.html</u>](https://www.postgresql.org/docs/current/sql-createdatabase.html)

107. warmpool-macros - Lib.rs, [<u>https://lib.rs/crates/warmpool-macros</u>](https://lib.rs/crates/warmpool-macros)

108. Five Agents, One Dev Database: Clone a Postgres per Worktree, [<u>https://dev.to/gabrielanhaia/five-agents-one-dev-database-clone-a-postgres-per-worktree-with-postgres-18-je7</u>](https://dev.to/gabrielanhaia/five-agents-one-dev-database-clone-a-postgres-per-worktree-with-postgres-18-je7)

109. Nouveautés de PostgreSQL 15, [<u>https://public.dalibo.com/exports/formation/workshops/fr/ws15/150-postgresql_15.handout.html</u>](https://public.dalibo.com/exports/formation/workshops/fr/ws15/150-postgresql_15.handout.html)

110. GitHub - abd-ulbasit/pgoverlay: Instant, writable copy-on-write, [<u>https://github.com/abd-ulbasit/pgoverlay</u>](https://github.com/abd-ulbasit/pgoverlay)

111. Documentation: 19: DROP DATABASE - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-dropdatabase.html</u>](https://www.postgresql.org/docs/current/sql-dropdatabase.html)

112. Point-in-time recovery in Postgres: WAL, backups, restores, [<u>https://upclass.ai/blog/point-in-time-recovery-postgres/</u>](https://upclass.ai/blog/point-in-time-recovery-postgres/)

113. Getting Started with pgBackRest: Perform Your First Backup, [<u>https://www.commandprompt.com/blog/getting-started-with-pgbackrest-perform-your-first-backup/</u>](https://www.commandprompt.com/blog/getting-started-with-pgbackrest-perform-your-first-backup/)

114. Zero-Downtime Database Migrations in Distributed Systems, [<u>https://prasangapokharel.com.np/blog/zero-downtime-database-migrations-distributed-production-5903</u>](https://prasangapokharel.com.np/blog/zero-downtime-database-migrations-distributed-production-5903)

115. [<u>https://www.postgresql.org/docs/current/app-pgdump.html</u>](https://www.postgresql.org/docs/current/app-pgdump.html)

116. Documentation: 19: pg_restore - PostgreSQL, [<u>https://www.postgresql.org/docs/current/app-pgrestore.html</u>](https://www.postgresql.org/docs/current/app-pgrestore.html)

117. WAIT FOR LSN - PostgreSQL: Feature Description, [<u>https://www.postgresql.org/about/featurematrix/detail/wait-for-lsn/</u>](https://www.postgresql.org/about/featurematrix/detail/wait-for-lsn/)

118. Documentation: 19: 26.2. Log-Shipping Standby Servers - PostgreSQL, [<u>https://www.postgresql.org/docs/current/warm-standby.html</u>](https://www.postgresql.org/docs/current/warm-standby.html)

119. Documentation: 19: 29.7. Replicating Sequences - PostgreSQL, [<u>https://www.postgresql.org/docs/current/logical-replication-sequences.html</u>](https://www.postgresql.org/docs/current/logical-replication-sequences.html)

120. Documentation: 19: E.1. Release 19 - PostgreSQL, [<u>https://www.postgresql.org/docs/current/release-19.html</u>](https://www.postgresql.org/docs/current/release-19.html)

121. Documentation: 19: CREATE PUBLICATION - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-createpublication.html</u>](https://www.postgresql.org/docs/current/sql-createpublication.html)

122. Redis-based sessions now use the cache connection instead of the, [<u>https://github.com/laravel/framework/issues/59515</u>](https://github.com/laravel/framework/issues/59515)

123. Redis sessions prefix - Laracasts, [<u>https://laracasts.com/discuss/channels/laravel/redis-sessions-prefix</u>](https://laracasts.com/discuss/channels/laravel/redis-sessions-prefix)

124. [<u>https://workos.com/blog/multi-tenant-session-management</u>](https://workos.com/blog/multi-tenant-session-management)

125. How Clerk works \| Clerk Docs, [<u>https://clerk.com/docs/guides/how-clerk-works/overview</u>](https://clerk.com/docs/guides/how-clerk-works/overview)

126. The future of authentication is both stateful and stateless - Clerk, [<u>https://clerk.com/blog/future-of-auth-stateless-and-stateful</u>](https://clerk.com/blog/future-of-auth-stateless-and-stateful)

127. 8 SSO Best Practices for Secure, Scalable Logins - Clerk, [<u>https://clerk.com/articles/sso-best-practices-for-secure-scalable-logins</u>](https://clerk.com/articles/sso-best-practices-for-secure-scalable-logins)

128. Why PostgreSQL Row-Level Security Is the Right Approach to, [<u>https://dev.to/dvoraj75/why-postgresql-row-level-security-is-the-right-approach-to-django-multitenancy-3e1m</u>](https://dev.to/dvoraj75/why-postgresql-row-level-security-is-the-right-approach-to-django-multitenancy-3e1m)
