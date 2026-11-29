# Архитектурный блюпринт VerticalHost и эталонной вертикали vert_construction (FlexCRM)

Настоящая спецификация задаёт production-grade двухуровневую архитектуру подключаемых отраслевых приложений FlexCRM: универсальный хостовый механизм VerticalHost поверх Packman 0.1.2, Tariffler, AzGuard, Vaulter, Chatom и KnowKit, а также полный доменный, расчётный, интеграционный и БД-блюпринт эталонной строительной вертикали vert_construction для PHP 8.6 / Laravel 13.8, PostgreSQL 19 и MCP 2026-03-26. Архитектура реализует модель Single Max Codebase с аддитивными PG-схемами vert\_\<slug\> в Golden Template DB (без runtime DDL при активации/отключении слота в Tariffler), нулевое загрязнение ядра (ChassisProductLiteralTest, горизонтальный Deptrac, гейт V3 без кросс-схемных PG FK), двухуровневую изоляцию L1/L2 (company_id + ENABLE и FORCE ROW LEVEL SECURITY с InitPlan-политиками), строго точную арифметику (bigint minor + numeric(18,4) / numeric(18,7) + rust_decimal, 0 float), запрет HTTP/DNS/секретов в SQL-транзакциях (CommitLatch) и бесшовный вынос переросших вертикалей в независимые Solution Applications (apps/vertical-\<slug\>).

Доменный контур vert_construction откалиброван под действующую нормативную базу РФ на ноябрь 2026 года: Методику Минстроя РФ № 421/пр в редакции Приказа № 42/пр от 30.01.2026<sup>1</sup>, нормативы накладных расходов № 812/пр и сметной прибыли № 774/пр в редакции Приказов № 209/пр и № 210/пр от 06.04.2026 (действуют с 20.10.2026)<sup>4</sup>, базовую ставку НДС 22% с 01.01.2026 по 425-ФЗ<sup>7</sup>, XML-схемы Главгосэкспертизы .gge версии 3.01<sup>9</sup>, электронный формат КС-2 по Приказу ФНС № ЕД-7-26/691@<sup>12</sup> и обязательный Legal Hold первичных документов по ст. 29 402-ФЗ и Приказу Росархива № 236<sup>14</sup>. Главные предрелизные оговорки (Phase 0): требуется пять продуктово-нейтральных \[UPSTREAM PR\] (включая квалификацию proxyma-core на PHP 8.6 / PG 19 / Packman 0.1.2, проектор v_sheets_projection\_\* и Vaulter NodeDeletionGuard), а оценки накладных расходов OPcache/RAM калибруются по сторонним бенчмаркам Laravel 13 на PHP 8.4/8.5<sup>16</sup>, поскольку независимые замеры именно для связки PHP 8.6 + Packman 0.1.2 отсутствуют. Новые таблицы/поля помечены \[NEW/PROPOSED\], доработки разделяемых пакетов — \[UPSTREAM PR\].

## 1. Конкурентный бенчмарк (Vertical Platforms + Global & RU Construction/421/пр)

### 1.1. Платформы отраслевых расширений: Odoo vs Salesforce 2GP vs Bitrix24

Анализ промышленных экосистем расширений выявляет четыре типовых источника деградации мультитенантных CRM при росте числа вертикалей: расширение базовых таблиц ядра через наследование колонок, неконтролируемые каскадные удаления с потерей данных, отсутствие бюджетных квот (governor limits) и смешение no-code сущностей со сложными доменами.

| **Критерий** | **Odoo (Modular Addons)** | **Salesforce AppExchange (2GP Managed Packages)** | **Bitrix24 (SPA / Маркет)** | **Архитектурное решение FlexCRM (VerticalHost)** |
|----|----|----|----|----|
| **Изоляция схемы и данных** | Плоская схема public; \_inherit добавляет колонки прямо в таблицы ядра (res_partner, purchase_order), вызывая table bloat и риски при апгрейдах<sup>18</sup> | Жёсткая изоляция неймспейса (ns\_\_Object\_\_c); несколько 2GP-пакетов могут разделять один namespace, но смена namespace после привязки невозможна<sup>21</sup> | Автогенерируемые таблицы b_crm_dynamic_items\_{ENTITY_TYPE_ID} на каждый Smart Process + пользовательские поля UF<sup>23</sup> | Выделенная аддитивная PG-схема vert\_\<slug\> в acc\_\<hex\>; 0 колонок в ядре; 0 кросс-схемных PG FK (гейт V3); ENABLE + FORCE RLS по company_id |
| **Граф зависимостей и защита контрактов** | Явный depends в \_\_manifest\_\_.py; циклические зависимости и несовпадение версий блокируют установку и апгрейд<sup>25</sup> | Git как источник правды; строгие правила Manageability и Ancestry предотвращают поломку ядра и обратную несовместимость<sup>22</sup> | Слабая типизация связей SPA с CRM; внешние вертикали работают через REST/вебхуки, где на часть API-операций не срабатывают роботы<sup>29</sup> | Ациклический граф PluginGraphCompiler (сортировка Кана + транзитивное владение предков); однонаправленный Deptrac (Vertical → Core Contracts) |
| **Жизненный цикл и Uninstall / Purge** | ir.model.data отслеживает созданные записи; uninstall необратимо выполняет DROP TABLE/COLUMN и вызывает крайне медленные FK-каскады на миллионах строк<sup>18</sup>; дефекты \_process_end при \_inherit приводили к удалению колонок при апгрейде (Odoo \#49354)<sup>19</sup> | Неразрушаемые апгрейды версий; задокументированный пробел 2GP — выпущенную (promoted) версию пакета невозможно пометить deprecated или скрыть от установки по прямой ссылке<sup>31</sup> | Удаление маркет-приложения оставляет осиротевшие UF-поля и ломает туннели воронок | Runtime DROP TABLE запрещён; onDisable() замораживает REST, MCP и воркеры без битых экранов; onPurge() блокируется Vaulter NodeDeletionGuard (HTTP 423) и чистит записи по mod_records.seq DESC без FK-каскадов |
| **Ресурсные лимиты (Governors) и масштаб** | Отсутствуют; тяжёлые модули конкурируют за общий воркер и БД, порождая лаги и таймауты<sup>18</sup> | Per-transaction лимиты (100/200 SOQL, 150 DML, 6/12 MB heap, 10/60 с CPU); сертифицированные пакеты получают отдельные лимиты до 11× (1 100 SOQL, 1 650 DML), но делят общий CPU-лимит (типовая причина ошибок CPQ при стеке Flows)<sup>32</sup> | Облачный REST API: Leaky Bucket 2 req/s (порог 50) или 5 req/s (порог 250 на Enterprise), 60 с/запрос, 420 с накопленного времени за 10 мин, 50 вызовов в batch и 50 записей/страница<sup>36</sup> | Многослойное квотирование: Tariffler (Class A/B/D), Proxyma GCRA + max_inflight, vaulter-sheets (10k ячеек/команда, 32 MiB snapshot), запрет I/O в TX, шов выноса в apps/vertical-\<slug\> |

### 1.2. Строительный софт: Global SOTA vs РФ стандарты (421/пр, 1С:УСО, ГРАНД-Смета, ЭДО)

Мировой рынок строительного ПО разделён на финансово-контрактные платформы управления проектами (Procore), полевые системы дефектовки и технадзора (PlanRadar) и инструменты для жилого домостроения (Buildertrend)<sup>38</sup>. Российский цикл строительства при этом жёстко детерминирован нормативным ценообразованием Минстроя РФ, первичными формами Госкомстата № 100, электронным актированием ФНС/ЕИС и архивным законодательством<sup>12</sup>.

| **Измерение** | **Global SOTA (Procore / PlanRadar / Buildertrend)** | **Российский стек (1С:УСО / ГРАНД-Смета / Smeta.ru / ЕЦПЭ / ЭДО)** | **Проекция на vert_construction** |
|----|----|----|----|
| **Иерархия проекта и бюджета** | Procore: Project → WBS (Cost Codes, Cost Types, Sub-jobs) → Locked Original Budget → Prime Contract vs Commitments (PO/Subcontracts) → Change Events → CCO/PCCO<sup>43</sup> | Объект ОКС → ССРСС / ОСР → Локальные сметные расчёты (ЛСР) по разделам → Допсоглашения к смете<sup>46</sup> | cns_objects + cns_wbs_nodes (ltree) \[NEW/PROPOSED\] + версионируемые cns_estimates (approved_immutable) + cns_change_orders |
| **Изоляция субподрядчика** | Procore: флаг Private на Prime Contract/Commitments, гранулярные права Allow non-admin to view SOV, Invoice Contact<sup>49</sup>; PlanRadar: бесплатные аккаунты субподрядчиков только по назначенным тикетам<sup>38</sup>; Buildertrend: Sub Portal с approved CO и RFI<sup>53</sup> | В 1С:УСО изолированный портал субподрядчика обычно отсутствует; обмен файлами Excel/PDF по почте и ЭДО создаёт рассинхрон и риск утечки маржи генподрядчика | Четырёхконтурная изоляция cns_subcontractor_viewer (PG RESTRICTIVE RLS + Vaulter ACL + Chatom ACL + фильтрация MCP) и L2-холдинговое зеркалирование cns_intercompany_contracts \[NEW/PROPOSED\] |
| **Сметное ценообразование** | Коммерческие BOQ / Schedule of Values (SOV) без государственного нормирования расхода ресурсов<sup>44</sup> | Приказ Минстроя № 421/пр (ред. от 30.01.2026 № 42/пр: срок ценовых документов КА ≤6 мес., для оборудования спецобъектов ПП № 223 — ≤12 мес. до 31.12.2026; п. 161(4) директивные сроки)<sup>2</sup>; БИМ (ФЕР/ТЕР) и РИМ (ФСНБ-2022/ГЭСН + ФГИС ЦС + ФСБЦ/ФСЭМ-2022 × ГОСР)<sup>55</sup>; НР 812/пр (ред. 209/пр) и СП 774/пр (ред. 210/пр от 06.04.2026, вст. 20.10.2026) от ФОТ = ОЗП + ЗПМ<sup>4</sup>; НДС 22% с 01.01.2026 (425-ФЗ; порог УСН 20 млн руб. — по данным публикации Habr, заморожен законом № 228-ФЗ до конца 2028 г.<sup>7</sup>) | Нормализованные таблицы cns_estimates\* + vaulter-sheets (Univer 1.5.2) + Rust AgentHub (SmetaValidator / SmetaGuardrail / SmetaRepairExecutor на rust_decimal) + KnowKit catalog_mounts |
| **Учёт факта и актирование** | Field Daily Logs (фото, погода, чек-листы в Buildertrend/PlanRadar) → Progress Billing / Draw Schedules<sup>38</sup> | Постановление Госкомстата № 100: КС-6а (журнал учёта) → КС-2 (акт приёмки по позициям сметы) → КС-3 (накопительно с начала стройки и с начала года + удержания: гарантийный депозит 5%, зачёт аванса, генподрядный %)<sup>42</sup> | cns_work_orders + cns_works (КС-6а) + cns_ks_acts / cns_ks_act_lines с конкурентно-безопасным триггером анти-переактирования (FOR NO KEY UPDATE), рендеринг DOCX/PDF/XML (ЕД-7-26/691@) |
| **Внешняя экспертиза, ЭДО и архив** | ERP-коннекторы (QuickBooks, Viewpoint, CMiC) и e-signature<sup>38</sup> | .gge XML v3.01 в ЕЦПЭ Главгосэкспертизы<sup>9</sup>; Диадок (/V3/PostMessage с operationId, ≤40 док.)<sup>65</sup>, СБИС (СБИС.ЗаписатьКомплект, ≤10 req/min)<sup>66</sup>, ЕИС (44-ФЗ, ≤20 раб. дней)<sup>41</sup>; УКЭП CAdES-BES / CAdES-X Long Type 1<sup>67</sup>; архив по ст. 29 402-ФЗ и Приказу № 236 (≥5 лет / постоянно для ОКС / 50–75 лет для ГПХ)<sup>14</sup> | Proxyma (OwnerAuthority Joint Claim, CommitLatch, SSRF IP pinning, Russian Trusted Root CA / ГОСТ TLS-шлюз, GCRA, unknown_reconcile) + Vaulter NodeDeletionGuard Legal Hold (HTTP 423) |

## 2. Архитектура VerticalHost (Codebase/Schema Model, Smart Process vs Vertical Rubric)

### 2.1. Сравнительная матрица моделей развёртывания (10–30 вертикалей × N БД аккаунтов)

Выбор модели развёртывания для 10–30 вертикалей поверх N выделенных клиентских БД acc\_\<hex\> определяет скорость активации подписок, риск DDL-блокировок в рантайме и плотность упаковки PHP-FPM процессов.

| **Критерий оценки** | **Модель 1: Single Max Codebase + аддитивные PG-схемы vert\_\<slug\> в Golden Template DB (Выбор FlexCRM)** | **Модель 2: Динамическая загрузка пакетов / Runtime DDL при покупке** | **Модель 3: Независимые Solution Applications (apps/vertical-\<slug\> к общей acc\_\<hex\>)** |
|----|----|----|----|
| **Латентность активации в Tariffler** | **\<200 мс** (включение флага слота + onEnable() сидинг записей; 0 DDL) | **5–120 с** (пересборка autoload/OPcache + CREATE SCHEMA/TABLE в боевой БД, риск lock timeout) | **\<500 мс** (включение слота + маршрутизация на готовый пул контейнеров) |
| **Риск DDL-блокировок в рантайме** | **Нулевой** (все схемы уже в Golden Template DB; эволюция идёт асинхронно через cp_fleet_migrations) | **Высокий** (AccessExclusiveLock в момент покупки/даунгрейда, частичные откаты) | **Нулевой** в рантайме (эволюция схем идёт через тот же флот cp_fleet_migrations) |
| **Потребление RAM / OPcache** | Среднее (растёт с числом вертикалей; контролируется bootstrap/cache/modules.php и DeferrableProvider) | Непредсказуемое (сброс OPcache на живых воркерах, фрагментация shared memory, private COW-память) | **Оптимальное по изоляции** (OPcache контейнера держит только SDK + 1 вертикаль, но добавляется базовый overhead пода ~180–250 MB) |
| **Сложность управления флотом (cp_fleet_migrations)** | Низкая (единый иммутабельный образ crm-core, синхронизированный с Golden Template DB) | Критически высокая (матрица версий пакетов per-tenant, дрейф схем между тысячами acc\_\<hex\>) | Средняя (независимый CI/CD контейнера вертикали; обязательна обратная совместимость Expand-Contract) |
| **Blast Radius (радиус отказа)** | Общий пул PHP-FPM crm-core (смягчается выделенными очередями и выносом I/O в AgentHub/Proxyma) | Критический (ошибка миграции или autoloader роняет весь узел) | **Минимальный** (сбой или OOM в apps/vertical-construction не затрагивает ядро CRM) |
| **Оптимальная зона применения** | **1–25 вертикалей** со стандартной нагрузкой и MVP-фаза запуска | **Отвергнуто** для multi-DB SaaS | **Выделение тяжёлых вертикалей** (FLEX-2 D37/D39), превысивших измеримые пороги выноса |

### 2.2. Контроль RAM, OPcache, Boot Time и Rolling Fleet Migrations

Независимых бенчмарков для связки PHP 8.6 + Packman 0.1.2 на момент аудита нет, поэтому бюджеты памяти и старта калибруются по эмпирическим замерам модульного Laravel 13. По данным бенчмарка сообщества разработчиков модульных систем Laravel 13 (PHP 8.4), чтение per-module JSON-манифестов на каждый запрос размещает метаданные в PHP request heap (**+10–12 MB RAM на каждый PHP-FPM воркер** на любом масштабе), тогда как предкомпиляция реестра в единый PHP-файл, целиком кэшируемый в shared memory OPcache, ускоряет boot до **2.4×** на 200 модулях<sup>16</sup>. По замерам автора пакета laravel-queue-prefork на крупном модульном Laravel 13 приложении (PHP 8.5, 5 600–6 390 PHP-файлов, 348 моделей), скомпилированный код занимает **~158 MB** в сегменте OPcache 256 MB, а наследование прогретого сегмента OPcache prefork-воркерами экономит ~200 MB PSS на каждый дополнительный воркер и сокращает его готовность с 1.1–1.5 с до 0.2 с<sup>17</sup>. В релизе PHP 8.6.0 (19.11.2026) дополнительно устранены проблемы с opcache.interned_strings_buffer = 0 в ZTS-потоках и перезаписью preloaded JIT-функций после рестарта<sup>69</sup>.

Контроль ресурсов в apps/crm-core при росте до 30 вертикалей обеспечивается пятью инженерными мерами:

1.  **Атомарная предкомпиляция реестра (Packman):** при dont-discover: \["\*"\] в composer.json закрытый 8-стадийный RegistryCompiler (Entity → EntityField → Permissions → Api → Filament → Menu → Routes → Workflow) и PluginGraphCompiler (сортировка Кана) на этапе сборки образа создают единый иммутабельный bootstrap/cache/modules.php, полностью размещаемый в shared memory OPcache (opcache.validate_timestamps=0, opcache.memory_consumption=512, opcache.interned_strings_buffer=64, opcache.max_accelerated_files=32531) без единого stat() или json_decode() в рантайме.

2.  **Ленивая загрузка провайдеров и маршрутов:** в boot() VerticalHost регистрирует только легковесные мета-дескрипторы (VerticalDescriptor, \<2 KB на вертикаль). Тяжёлые доменные сервисы (генераторы .gge/XML, калькуляторы 421/пр, Wire-клиенты AgentHub/Proxyma) объявляются как DeferrableProvider и инстанцируются только при реальном вызове маршрута /api/v1/apps/\<slug\>/\* или воркера очереди. Маршруты компилируются в bootstrap/cache/routes-v7.php под middleware TariffEntitlementRestriction(slot: 'app:\<slug\>', exemptsSuperAdmin: false).

3.  **Изоляция фоновых очередей:** каждая вертикаль маршрутизирует фоновые задачи в собственные очереди vert\_\<slug\>\_default и vert\_\<slug\>\_heavy, предотвращая голодание базовых очередей crm_default и workflows.

4.  **Безопасные флотные миграции (cp_fleet_migrations):** при packman.schema.auto_load_migrations = false все миграции SchemaSet(scope: Tenant, lifecycle: Module) обязаны соблюдать строго аддитивный паттерн Expand-Contract (CREATE TABLE IF NOT EXISTS, ADD COLUMN ... DEFAULT, CREATE INDEX CONCURRENTLY, ADD CONSTRAINT ... NOT VALID + VALIDATE CONSTRAINT). Раннер выставляет SET lock_timeout = '2s'; SET statement_timeout = '30s';, сначала обновляет Golden Template DB (flexcrm_template_vN), затем катит изменения кольцами (ring_0: canary 1% → ring_1: 10% → ring_2: 100%) с экспоненциальным backoff при таймауте блокировки. Для онлайн-устранения table bloat после массовых удалений применяется команда PostgreSQL 19 REPACK (CONCURRENTLY), не требующая длительного AccessExclusiveLock<sup>71</sup>.

5.  **Измеримые пороги выноса в apps/vertical-\<slug\> (FLEX-2 D37/D39):** вертикаль выносится в отдельное Solution Application при устойчивом (14 дней подряд) превышении любого из четырёх порогов: (a) потребление CPU/RAM маршрутами /api/v1/apps/\<slug\>/\* \> **25%** кластера apps/crm-core либо p99 latency \> **400 мс** при \> **300 RPS**; (b) объём кода вертикали \> **800 PHP-файлов** или \> **64 MB** OPcache; (c) релизная каденция вертикали \> **3 деплоев в неделю**; (d) наличие специфичной системной/криптографической зависимости или отдельного SLA.

> Фрагмент кода
>
> flowchart TD\
> subgraph CP\["apps/control-plane (flexcrm_control PG 19)"\]\
> TRF\["Tariffler Entitlements (slot = 'app:\*')"\]\
> FLT\["cp_fleet_migrations (Expand-Contract Runner)"\]\
> GTPL\["Golden Template DB (public + vert\_\* schemas)"\]\
> end\
> \
> subgraph TP_CORE\["apps/crm-core (Single Max Codebase)"\]\
> VH\["VerticalHost + Packman RegistryCompiler (OPcache)"\]\
> CORE\["Core Modules (Org, Access, Crm, Tasks, DynamicProcesses)"\]\
> V_A\["modules/verticals/Construction (In-Process)"\]\
> V_B\["modules/verticals/OtherVertical (In-Process)"\]\
> VH --\>\|"TariffEntitlementRestriction + ActiveRole"\| V_A\
> VH --\>\|"TariffEntitlementRestriction + ActiveRole"\| V_B\
> V_A --\>\|"Core Contracts ONLY (Deptrac)"\| CORE\
> V_B --\>\|"Core Contracts ONLY (Deptrac)"\| CORE\
> end\
> \
> subgraph TP_EXTRACTED\["apps/vertical-construction (Extraction Seam D37/D39)"\]\
> EXT_HOST\["Standalone VerticalHost Slim Runtime"\]\
> EXT_MOD\["modules/verticals/Construction (Extracted)"\]\
> EXT_HOST --\> EXT_MOD\
> end\
> \
> subgraph CELLS\["Digital Office and AI Cells (Wire HTTP / RFC 8785 JCS)"\]\
> OFF\["apps/office-files (Vaulter, NodeDeletionGuard, vaulter-sheets)"\]\
> COM\["apps/comms-social (Chatom msg_entity_channels)"\]\
> AIG\["apps/ai-gateway (KnowKit MCP 2026-03-26, catalog_mounts, AgentHub bwrap)"\]\
> PXM\["Proxyma Egress Engine (pxm\_\* + OwnerAuthority + CommitLatch)"\]\
> end\
> \
> subgraph TENANT_DB\["Tenant PG 19 DB (acc_hex)"\]\
> SCH_CORE\["Core Schemas (crm, access, tsk, mod_modules, mod_records)"\]\
> SCH_CNS\["Schema vert_construction (16 tables, ENABLE+FORCE RLS, 0 cross-FK)"\]\
> SCH_PXM\["Schema proxyma (32 pxm\_\* tables)"\]\
> end\
> \
> TRF --\>\|"Signed Entitlement Token / Sync"\| VH\
> TRF --\>\|"Signed Entitlement Token / Sync"\| EXT_HOST\
> FLT --\>\|"Additive DDL (lock_timeout=2s)"\| TENANT_DB\
> GTPL -.-\>\|"CREATE DATABASE TEMPLATE"\| TENANT_DB\
> \
> CORE --\> SCH_CORE\
> V_A --\> SCH_CNS\
> EXT_MOD -.-\>\|"Post-Extraction Cutover (Zero DB Replication)"\| SCH_CNS\
> V_A --\>\|"Wire HTTP (Out-of-TX)"\| OFF\
> V_A --\>\|"Wire HTTP (Out-of-TX)"\| COM\
> V_A --\>\|"Wire HTTP (Out-of-TX)"\| AIG\
> V_A --\>\|"Joint Claim TX + CommitLatch"\| PXM\
> PXM --\> SCH_PXM

### 2.3. Рубрика выбора: Smart Process (cst\_\<slug\>) vs Полная вертикаль (vert\_\<slug\>)

Практика Bitrix24 показывает, что перенос сложных транзакционных доменов в no-code смарт-процессы ведёт к падению производительности, фрагментации отчётности и неспособности гарантировать строгие инварианты на больших объёмах данных<sup>73</sup>. Выбор между cst\_\<slug\> и vert\_\<slug\> в FlexCRM определяется формальной рубрикой: совпадение **хотя бы по одному блокирующему критерию** однозначно требует реализации полноценной вертикали vert\_\<slug\>.

| **Критерий** | **No-Code Smart Process (cst\_\<slug\>)** | **Полная кодовая вертикаль (vert\_\<slug\>)** | **Вес критерия** |
|----|----|----|----|
| **Реляционная сложность** | 1 плоская сущность с 4–8 стадиями и ссылками на crm_deals/crm_companies<sup>74</sup> | ≥3 связанных агрегата, иерархии ltree (WBS/разделы смет), мастер-деталь таблицы на десятки тысяч строк | **Блокирующий** для vert\_\<slug\> |
| **Финансовая и доменная математика** | Простые суммы/формулы без конкурентных ограничений | Точная арифметика bigint/numeric по госметодикам (421/пр, 812/пр, 774/пр, накопительный КС-3, НДС 22% с вычетами) | **Блокирующий** для vert\_\<slug\> |
| **Конкурентные БД-инварианты** | Достаточно optimistic locking версии карточки | Нужны пессимистичные блокировки PG (FOR NO KEY UPDATE) и триггерные инварианты (анти-переактирование КС-2) | **Блокирующий** для vert\_\<slug\> |
| **Регуляторные форматы и Legal Hold** | Стандартные файлы и DOCX-шаблоны | Строгие XSD/XML-форматы (.gge v3.01, ФНС ЕД-7-26/691@), УКЭП CAdES, принудительный Legal Hold 402-ФЗ (NodeDeletionGuard HTTP 423) | **Блокирующий** для vert\_\<slug\> |
| **Внешние транзакционные шлюзы** | Простые вебхуки | Идемпотентная отправка через Proxyma (OwnerAuthority Joint Claim, GCRA, ГОСТ TLS, протокол unknown_reconcile) | **Блокирующий** для vert\_\<slug\> |
| **Изоляция внешних ролей** | Внутренние пользователи с правами на стадии | Четырёхконтурный RESTRICTIVE RLS для контрагентов (cns_subcontractor_viewer) и L2-холдинговое зеркалирование | **Блокирующий** для vert\_\<slug\> |
| **Вычислительные AI/MCP-инструменты** | Стандартные CRUD-инструменты поверх метаданных | Сайдкары в песочнице (AgentHub Rust SmetaValidator в bwrap), KnowKit catalog_mounts, HITL-патчи vaulter-sheets | **Блокирующий** для vert\_\<slug\> |
| **Монетизация** | Входит в базовый тариф CRM | Отдельный продаваемый слот Tariffler (slot = 'app:\<slug\>') с квотами Class B/D | Решающий |
| **Типовые сценарии** | Онбординг дилера, сервисный тикет, простая заявка на закупку<sup>74</sup> | Строительство (vert_construction), МИС, MES, TMS, девелопмент/ДДУ | Эталон |

## 3. VerticalModuleContract и жизненный цикл (Enable/Disable/Downgrade/Purge + Legal Hold)

### 3.1. Формальный PHP-контракт VerticalModuleContract (8 обязательных аспектов)

Каждая вертикаль в modules/verticals/\<PascalName\> реализует VerticalModuleContract поверх Packman (ExtensionPlugin + ModuleManifest). Валидность контракта, отсутствие циклов в PluginGraphCompiler и строго однонаправленные зависимости проверяются на этапе сборки RegistryCompiler и в CI.

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\VerticalHost\Contracts;\
> \
> use AxiomaSoft\Packman\Modules\Contracts\ModuleManifest;\
> use AxiomaSoft\Packman\Plugins\Contracts\ExtensionPlugin;\
> use AxiomaSoft\Packman\Schema\SchemaSet;\
> use DateTimeImmutable;\
> \
> /\*\*\
> \* Единый контракт отраслевой вертикали FlexCRM (8 обязательных аспектов).\
> \* Зависимость строго однонаправленная: modules/verticals/\<Vertical\> -\> Core Contracts.\
> \*/\
> interface VerticalModuleContract extends ExtensionPlugin\
> {\
> /\*\* 1. Идентификация, Packman-манифест и аддитивная PG-схема vert\_\<slug\> \*/\
> public function slug(): string; // e.g. 'construction'\
> public function schemaName(): string; // строго 'vert\_' . \$this-\>slug()\
> public function manifest(): ModuleManifest;\
> public function schemaSet(): SchemaSet; // SchemaSet(scope: Tenant, lifecycle: Module)\
> \
> /\*\* 2. Тарифный слот и квоты Tariffler (apps/control-plane/Entitlements) \*/\
> public function tariffDescriptor(): VerticalTariffDescriptor;\
> // Содержит: slot ('app:construction'), gateKey ('vert.construction.enabled', exemptsSuperAdmin: false),\
> // capacityKeys (\['vert.construction.objects.max'\]), consumableKeys (\['vert.construction.smeta_runs.monthly'\]),\
> // featureFlags (\['vert.construction.smeta_ai', 'vert.construction.external_submit'\])\
> \
> /\*\* 3. Clone-to-customize шаблоны ролей AzGuard (access.acc_roles + ActiveRoleGrantCondition) \*/\
> /\*\* @return list\<VerticalRoleBlueprint\> \*/\
> public function roleBlueprints(): array;\
> \
> /\*\* 4. Шаблоны DynamicProcesses (СТРОГО статус draft, Инвариант \#23 — запрет авто-публикации) \*/\
> /\*\* @return list\<VerticalProcessTemplateDraft\> \*/\
> public function processTemplateDrafts(): array;\
> \
> /\*\* 5. Профиль Vaulter Drive (ProfileProvider) и правила Legal Hold (NodeDeletionGuard SPI) \*/\
> public function vaulterDescriptor(): VerticalVaulterDescriptor;\
> // Содержит: driveProfile ('vertical_object'), defaultFolderTree, deletionGuardEndpoint, retentionClasses\
> \
> /\*\* 6. Chatom Entity Space ('vertical_discussions') и ACL-резолвер сущностей \*/\
> public function chatomDescriptor(): VerticalChatomDescriptor;\
> // Содержит: entitySpace ('vertical_discussions'), entityTypes (\['cns_object', 'cns_request', 'cns_work_order'\]),\
> // aclResolverClass (VerticalEntityAclResolver::class)\
> \
> /\*\* 7. MCP-инструменты (Progressive Tool Discovery) и KnowKit catalog_mounts \*/\
> public function aiDescriptor(): VerticalAiDescriptor;\
> // Содержит: mcpContributorClass (McpToolContributor::class, prefix 'construction.\*'),\
> // catalogMountIds (\['mnt_rf_421pr_2026', 'mnt_rf_812_774_2026', 'mnt_rf_fsnb2022_gesn', 'mnt_rf_snip_gost'\])\
> \
> /\*\* 8. Lifecycle Hooks (DatabaseModuleLifecycle) и межклеточные Wire/Event контракты \*/\
> public function onEnable(VerticalLifecycleContext \$ctx): void;\
> public function onUpgrade(VerticalLifecycleContext \$ctx, string \$fromVersion, string \$toVersion): UpgradeReport;\
> public function onSuspendGrace(VerticalLifecycleContext \$ctx, DateTimeImmutable \$graceUntil): void;\
> public function onDisable(VerticalLifecycleContext \$ctx): FreezeReport;\
> public function onArchive(VerticalLifecycleContext \$ctx): ArchiveManifest;\
> public function onPurge(VerticalLifecycleContext \$ctx, PurgeAuthorization \$auth): PurgeResult;\
> \
> /\*\* @return list\<WireEventSubscription\> \*/\
> public function wireContracts(): array; // Контракты crm-core \<-\> office-files / comms-social / ai-gateway\
> \
> /\*\* Read-only резолвер исторических ссылок при disabled_readonly (0 HTTP 500 в базовой CRM) \*/\
> public function tombstoneResolver(): VerticalTombstoneResolver;\
> }

### 3.2. Машина состояний жизненного цикла вертикали (DatabaseModuleLifecycle)

Базовая таблица mod_modules в Packman ограничивает state набором CHECK (state IN ('enabled', 'disabled', 'archived', 'purged')). Чтобы сохранить совместимость с DatabaseModuleLifecycle без изменения upstream-ограничения, детальная фаза жизненного цикла фиксируется в mod_modules.meta-\>\>'lifecycle_phase' \[NEW/PROPOSED\] с жёстким соответствием колонке mod_modules.state:

| **Фаза жизненного цикла (meta.lifecycle_phase) \[NEW/PROPOSED\]** | **Базовый mod_modules.state** | **REST /api/v1/apps/\<slug\>/\*** | **MCP construction.\*** | **Воркеры и DynamicProcesses** | **Исторические ссылки в crm_deals / Tasks / Vaulter / Chatom** |
|----|----|----|----|----|----|
| not_installed | *(нет строки)* | 404 Not Found | Скрыты (tools/list) | Нет | Нет |
| enabling | disabled | 503 Initializing | Скрыты | Нет | Нет |
| enabled | enabled | Полный доступ (AzGuard + RLS) | Доступны по active_role_id | Активны | Полный доступ |
| suspended_grace | enabled | Только GET; мутации → 402 Payment Required | Только readOnlyHint: true | Новые запуски заблокированы; открытые согласования завершаются | Read-only (баннер продления) |
| disabled_readonly | disabled | 403 FeatureDisabled (кроме архивного экспорта) | Полностью скрыты (Progressive Discovery) | Заморожены; таймеры WakeupDriver сняты | Работают через VerticalTombstoneResolver (0 HTTP 500) |
| upgrading | disabled | 503 Upgrading | Скрыты | На паузе | Read-only tombstone |
| archiving | archived | 403 ModuleArchiving | Скрыты | Остановлены | Только чтение архивного манифеста |
| purged | purged | 410 Gone | Скрыты | Остановлены | Tombstone «Удалено по запросу тенанта» |

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> not_installed\
> not_installed --\> enabling : "Tariffler slot activated"\
> enabling --\> enabled : "onEnable() ok + mod_records seeded"\
> enabling --\> not_installed : "onEnable() failed (rollback mod_records)"\
> \
> enabled --\> suspended_grace : "Subscription past_due (grace 14d)"\
> suspended_grace --\> enabled : "Payment restored (same version)"\
> suspended_grace --\> disabled_readonly : "Grace expired -\> onDisable()"\
> enabled --\> disabled_readonly : "Downgrade / manual disable -\> onDisable()"\
> \
> disabled_readonly --\> upgrading : "Re-enable with version drift"\
> disabled_readonly --\> enabled : "Re-enable (same version, resume timers)"\
> upgrading --\> enabled : "onUpgrade() backfill + RoleUpgradeNotice ok"\
> upgrading --\> disabled_readonly : "onUpgrade() failed (safe rollback)"\
> \
> disabled_readonly --\> archiving : "Tenant purge requested -\> onArchive() + Legal Hold scan"\
> archiving --\> disabled_readonly : "Vaulter NodeDeletionGuard HTTP 423 (Legal Hold 402-FZ)"\
> archiving --\> purged : "0 active Legal Holds + Dual-Control -\> onPurge(seq DESC)"\
> purged --\> enabling : "Fresh re-purchase (clean installation)"

### 3.3. Механика onDisable(), onPurge() с Legal Hold 402-ФЗ и onUpgrade()

#### Безопасное отключение (onDisable())

В одной транзакции обновляется mod_modules (state = 'disabled', meta.lifecycle_phase = 'disabled_readonly', meta.disabled_at_version = currentVersion) и фиксируется аудит в mod_lifecycle_log. Tariffler аннулирует активный слот slot = 'app:construction' (инвалидация кэша через Pub/Sub \<1 с), после чего KnowKit Progressive Tool Discovery немедленно скрывает все инструменты construction.\* из tools/list, а прямые вызовы получают детерминированный отказ TOOL_ENTITLEMENT_DENIED. Открытые экземпляры DynamicProcesses с source_module = 'construction' переводятся в frozen_by_module_disable (таймеры WakeupDriver снимаются без удаления истории), задачи Tasks и каналы Chatom переходят в read-only с архивным маркером. Поскольку базовые таблицы crm_deals и crm_companies не имеют PG FK на vert_construction, рендер исторических связей в ядре обслуживается через легковесный VerticalTombstoneResolver::resolveSummary() (возвращает code, name, status, archived_badge без загрузки бизнес-логики вертикали), исключая ошибки 500 и любые DROP TABLE. Файлы в Vaulter (profile = 'vertical_object') переводятся в readonly_archived и остаются доступны для выгрузки по требованиям 402-ФЗ.

#### Очистка (onPurge()) и принуждение Vaulter NodeDeletionGuard (Legal Hold 402-ФЗ)

По ст. 29 Федерального закона № 402-ФЗ, пп. 8 п. 1 ст. 23 НК РФ и Приказу Росархива № 236 (с отсчётом срока с 1 января следующего года по п. 4.1 Инструкции № 237) первичные документы строительства подлежат обязательному хранению: минимум **5 лет** для текущего ремонта и субподряда, **постоянно** (или на срок эксплуатации) для введённых в эксплуатацию ОКС у заказчика/генподрядчика и **50/75 лет** для договоров ГПХ с физлицами, причём для электронных документов обязательно сохранять файл, УКЭП и квитанцию оператора ЭДО<sup>14</sup>. При запросе очистки VerticalHost переводит модуль в archiving и вызывает NodeDeletionGuard::evaluateHoldBatch(tenant_id, drive_profile: 'vertical_object') по Wire в apps/office-files, параллельно проверяя в БД наличие строк cns_ks_acts (status IN ('signed_locked','sent_edo','counterparty_signed') с legal_hold_until IS NULL OR legal_hold_until \> now()) и cns_estimates (status = 'approved_immutable'). При обнаружении хотя бы одного защищённого объекта NodeDeletionGuard возвращает **HTTP 423 Locked** со списком блокирующих узлов (blocking_nodes\[\], legal_basis, earliest_release_at), а VerticalHost немедленно откатывает модуль в disabled_readonly и логирует блокировку в mod_lifecycle_log (снятие блокировки допускается только по юридически зафиксированному LegalHoldOverride с двойным подтверждением при передаче архива ликвидируемой организации). Если блокировок нет, onPurge() удаляет доменные таблицы vert_construction.\* батчами по 500 строк в порядке, обратном внутрисхемным зависимостям (без TRUNCATE и тяжёлых FK-каскадов<sup>30</sup>), затем очищает сидированные записи ядра (клонированные роли, черновики процессов, ACL) строго в порядке SELECT \* FROM mod_records WHERE module_slug = 'construction' ORDER BY seq DESC и фиксирует mod_modules.state = 'purged'.

#### Повторная активация с дрейфом версий (onUpgrade(fromVersion, toVersion))

Поскольку все аддитивные DDL-миграции vert_construction продолжали применяться к БД клиента флотом cp_fleet_migrations во время простоя, onUpgrade() не выполняет DDL. Процедура идемпотентно исполняет четыре шага: (1) батчевый data-backfill новых вычисляемых/обязательных полей для исторических строк с сохранением прогресса в mod_modules.meta.upgrade_cursor; (2) вычисление diff новых разрешений AzGuard относительно кастомизированных клиентских ролей с генерацией неразрушающего уведомления RoleUpgradeNotice \[NEW/PROPOSED\] (пользовательские правки ролей не перезаписываются); (3) загрузку обновлённых шаблонов DynamicProcesses строго в статусе draft (инвариант \#23 — публикация вручную через GraphValidator); (4) выбор стратегии администратором для замороженных экземпляров процессов (разморозка или отмена).

### 3.4. Блокирующие CI-гейты нулевого загрязнения ядра

| **Идентификатор гейта** | **Инструмент / Механизм проверки** | **Инвариант (при нарушении — hard fail CI)** |
|----|----|----|
| **ChassisProductLiteralTest** | Статический AST/regex-скан по packages/\* и modules/crm-core/{OrgStructure,AccessControl,Crm,Tasks,DynamicProcesses,TenantCommerce} | **0 упоминаний** литералов Construction, cns\_, smeta, ks2, ks3, 421pr, gge, vert_construction в коде и тестах ядра |
| **Horizontal Deptrac** | deptrac.yaml со слоями CoreContracts, CoreModules, VerticalHost, VerticalConstruction | Разрешено строго VerticalConstruction → CoreContracts и VerticalHost; запрещены CoreModules → Vertical\*, VerticalA → VerticalB, Vertical → CoreImpl |
| **Гейт V3 (Zero Cross-Schema FK)** | SQL-аудит pg_constraint в тестовой БД после накатки всех SchemaSet | Число FK между разными схемами (r.relnamespace \<\> f.relnamespace) строго **=== 0** |
| **RLS & Security Audit Gate** | SQL-аудит pg_class (relrowsecurity, relforcerowsecurity) + прогон EXPLAIN и интеграционных тестов под non-superuser crm_runtime<sup>79</sup> | У 100% таблиц vert\_\* включён ENABLE + FORCE RLS, 0 колонок float/real/double precision, 0 прав TRUNCATE у crm_runtime, в планах подтверждён InitPlan без per-row Filter |
| **Packman Quality Gate** | 9 AST-правил PHPStan + 16 гейтов bin/packman gate + RegistryCompiler --verify | Отсутствие циклов в графе плагинов, packman.schema.auto_load_migrations === false, нулевой diff bootstrap/cache/modules.php, инвариант \#23 (все шаблоны процессов draft) |
| **Boundary-Free MCP & No-IO-in-TX Gate** | JSON Schema linter для всех McpToolContributor + PHPStan rule на DB::transaction | **0 полей** tenantId, companyId, actorId, roleId в inputSchema; 0 вызовов HttpClient/PhysicalHttpTransport/Wire внутри замыкания DB::transaction() |

## 4. Доменная модель Construction (ERD, State Machines, Anti-Overbilling KS-2/KS-3)

### 4.1. Полная ER-диаграмма схемы vert_construction

Схема vert_construction включает 16 таблиц (14 базовых + 2 \[NEW/PROPOSED\]: cns_wbs_nodes и cns_intercompany_contracts). Каждая таблица использует нативный uuid DEFAULT uuidv7() (PostgreSQL 18/19 RFC 9562<sup>81</sup>), обязательный ключ L2-изоляции company_id uuid NOT NULL и составные внутрисхемные FK (company_id, ref_id), исключающие ссылки между юрлицами холдинга. Все связи с базовыми модулями (crm_deals, crm_companies, v_drives, v_nodes, tsk_tasks, msg_entity_channels, pxm_operations) — логические UUID без PG FK.

> Фрагмент кода
>
> erDiagram\
> cns_objects \|\|--o{ cns_wbs_nodes : "has WBS tree (ltree)"\
> cns_objects \|\|--o{ cns_estimates : "has versioned estimates"\
> cns_objects \|\|--o{ cns_requests : "receives requests"\
> cns_objects \|\|--o{ cns_work_orders : "issues work orders"\
> cns_objects \|\|--o{ cns_works : "logs KS-6a progress"\
> cns_objects \|\|--o{ cns_ks_acts : "acts KS-2 and KS-3"\
> cns_objects \|\|--o{ cns_change_orders : "amends scope"\
> cns_objects \|\|--o{ cns_intercompany_contracts : "L2 GC-Sub mirrors"\
> \
> cns_estimates \|\|--o{ cns_estimate_sections : "contains sections"\
> cns_estimates \|\|--o{ cns_estimate_coefficients : "estimate-level coeffs"\
> cns_estimates \|\|--o{ cns_change_orders : "amended by"\
> cns_estimates \|\|--o{ cns_ks_acts : "billed against"\
> cns_estimates \|\|--o{ cns_external_submissions : "submitted as gge"\
> \
> cns_estimate_sections \|\|--o{ cns_estimate_items : "contains items"\
> cns_wbs_nodes \|\|--o{ cns_estimate_items : "maps cost code"\
> cns_estimate_items \|\|--o{ cns_estimate_resources : "decomposed into resources"\
> cns_estimate_items \|\|--o{ cns_estimate_coefficients : "item-level coeffs"\
> cns_estimate_items \|\|--o{ cns_request_items : "budget limit check"\
> cns_estimate_items \|\|--o{ cns_works : "tracks executed qty"\
> cns_estimate_items \|\|--o{ cns_ks_act_lines : "anti-overbilling lock"\
> \
> cns_requests \|\|--o{ cns_request_items : "has line items"\
> cns_work_orders \|\|--o{ cns_works : "produces site logs"\
> cns_work_orders \|\|--o{ cns_ks_acts : "closed by sub KS-2"\
> cns_ks_acts \|\|--o{ cns_ks_act_lines : "contains billed lines"\
> cns_ks_acts \|\|--o{ cns_external_submissions : "submitted to EDO/EIS"\
> cns_change_orders \|\|--o{ cns_ks_act_lines : "authorizes delta qty"\
> \
> cns_objects {\
> uuid id PK "uuidv7()"\
> uuid company_id "L2 RLS key"\
> text code "Unique per company"\
> text status "planning..archived"\
> uuid crm_deal_id "Logical ref crm_deals"\
> uuid customer_crm_company_id "Logical ref crm_companies"\
> uuid vaulter_drive_id "Logical ref v_drives"\
> uuid chatom_channel_id "Logical ref msg_entity_channels"\
> bigint contract_amount_excl_vat_minor "kopeks, 0 float"\
> smallint default_vat_rate_bps "2200 = 22 pct"\
> }\
> \
> cns_wbs_nodes {\
> uuid id PK "NEW/PROPOSED"\
> uuid company_id\
> uuid object_id FK\
> ltree path "s01.monolith.slab"\
> text cost_code\
> bigint budget_limit_minor\
> }\
> \
> cns_intercompany_contracts {\
> uuid id PK "NEW/PROPOSED L2 Holding"\
> uuid company_id "Owner L2 company"\
> uuid counterparty_l2_company_id "Sibling L2 company"\
> uuid object_id FK\
> text role_side "gc or subcontractor"\
> uuid mirror_contract_id "Logical paired UUID"\
> text status "draft..closed"\
> }\
> \
> cns_estimates {\
> uuid id PK\
> uuid company_id\
> uuid object_id FK\
> int version_no\
> uuid parent_estimate_id FK\
> text method "bim_smr\|bim_elements\|rim"\
> text normative_base "FER2001\|TER2001\|FSNB2022"\
> text status "draft..approved_immutable"\
> uuid vaulter_workbook_node_id "Logical ref vaulter-sheets"\
> bigint total_excl_vat_minor\
> bigint total_vat_minor\
> bigint total_incl_vat_minor\
> smallint vat_rate_bps "2200 default 2026"\
> }\
> \
> cns_estimate_sections {\
> uuid id PK\
> uuid company_id\
> uuid estimate_id FK\
> int sort_order\
> text code\
> text title\
> }\
> \
> cns_estimate_items {\
> uuid id PK\
> uuid company_id\
> uuid estimate_id FK\
> uuid section_id FK\
> uuid wbs_node_id FK\
> text norm_code "GESN/FER/TER/KA"\
> numeric qty "numeric(18,4)"\
> numeric approved_co_delta_qty "numeric(18,4) NEW/PROPOSED"\
> bigint direct_cur_minor\
> bigint fot_cur_minor\
> bigint nr_cur_minor\
> bigint sp_cur_minor\
> bigint total_cur_minor\
> }\
> \
> cns_estimate_resources {\
> uuid id PK\
> uuid company_id\
> uuid estimate_item_id FK\
> text resource_type "labor..transport"\
> text ksr_code "FGIS CS / KSR code"\
> text price_source "fgis_cs_direct..ka_quote"\
> numeric qty_total "numeric(18,7)"\
> bigint unit_price_cur_minor\
> bigint total_cur_minor\
> }\
> \
> cns_estimate_coefficients {\
> uuid id PK\
> uuid company_id\
> uuid estimate_id FK\
> uuid estimate_item_id FK "Nullable for global"\
> text apply_target "ozp\|em\|zpm\|mat\|nr\|sp\|all"\
> numeric factor_value "numeric(18,7)"\
> text legal_basis "421/pr p.58, 812/pr p.25"\
> }\
> \
> cns_change_orders {\
> uuid id PK\
> uuid company_id\
> uuid object_id FK\
> uuid estimate_id FK\
> text co_number\
> text status "draft..approved"\
> bigint delta_amount_excl_vat_minor\
> jsonb item_deltas_json "estimate_item_id to delta_qty"\
> }\
> \
> cns_requests {\
> uuid id PK\
> uuid company_id\
> uuid object_id FK\
> text request_type "materials..services"\
> text status "draft..fulfilled"\
> uuid process_instance_id "Logical ref DynamicProcesses"\
> uuid commerz_order_id "Logical ref TenantCommerce"\
> bigint total_requested_minor\
> }\
> \
> cns_request_items {\
> uuid id PK\
> uuid company_id\
> uuid request_id FK\
> uuid estimate_item_id FK\
> numeric requested_qty "numeric(18,4)"\
> bigint unit_price_minor\
> boolean over_budget_flag\
> }\
> \
> cns_work_orders {\
> uuid id PK\
> uuid company_id\
> uuid object_id FK\
> uuid contractor_crm_company_id "Subcontractor scope key"\
> uuid intercompany_contract_id FK "L2 holding link"\
> uuid tsk_task_id "Logical ref Tasks"\
> uuid chatom_channel_id "Logical ref Chatom"\
> text status "draft..closed"\
> bigint subcontract_amount_minor\
> }\
> \
> cns_works {\
> uuid id PK\
> uuid company_id\
> uuid object_id FK\
> uuid work_order_id FK\
> uuid estimate_item_id FK\
> uuid contractor_crm_company_id "Subcontractor scope key"\
> date work_date\
> numeric executed_qty "numeric(18,4)"\
> text qc_status "logged\|verified_pto\|rejected"\
> }\
> \
> cns_ks_acts {\
> uuid id PK\
> uuid company_id\
> uuid object_id FK\
> uuid estimate_id FK\
> uuid work_order_id FK\
> uuid contractor_crm_company_id "Subcontractor scope key"\
> text act_kind "ks2\|ks3\|ks2_ks3_bundle"\
> text act_direction "client_outbound..subcontract_outbound"\
> text status "draft..counterparty_signed"\
> bigint period_excl_vat_minor\
> bigint period_vat_minor\
> bigint retention_minor\
> bigint advance_offset_minor\
> bigint gc_fee_minor\
> bigint net_payable_minor\
> timestamptz legal_hold_until "NULL=permanent OKS"\
> }\
> \
> cns_ks_act_lines {\
> uuid id PK\
> uuid company_id\
> uuid ks_act_id FK\
> uuid estimate_item_id FK\
> uuid change_order_id FK "Required over base qty"\
> numeric accepted_qty "numeric(18,4)"\
> bigint unit_price_minor\
> bigint line_total_minor\
> }\
> \
> cns_external_submissions {\
> uuid id PK\
> uuid company_id\
> text target_entity_type "cns_estimate\|cns_ks_act\|cns_work_order"\
> uuid target_entity_id\
> text provider_code "gge_ecpe\|diadoc\|sbis\|eis_44fz\|portal_webhook"\
> text idempotency_key "Deterministic unique"\
> text payload_sha256\
> uuid pxm_operation_id "Logical ref pxm_operations"\
> uuid pxm_permit_id "Logical ref pxm_permits"\
> uuid signature_blob_ref "Logical ref Vaulter sig"\
> uuid receipt_blob_ref "Logical ref Vaulter receipt"\
> text status "draft..unknown_reconcile..accepted"\
> }

### 4.2. Конечные автоматы (строго через StateMachine::fire)

Прямое изменение колонки status минуя StateMachine::fire() запрещено PHPStan-правилом и инкапсуляцией репозиториев; каждый переход пишет доменное событие в транзакционный outbox.

#### 4.2.1. Внутренние заявки (cns_requests)

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> draft\
> draft --\> budget_checked : "run_budget_limit_check()"\
> budget_checked --\> in_approval : "start_dynamic_process(threshold_route)"\
> in_approval --\> approved : "all_approvers_signed"\
> in_approval --\> rejected : "approver_rejected"\
> rejected --\> draft : "revise_request"\
> approved --\> partially_fulfilled : "partial_po_or_delivery"\
> approved --\> fulfilled : "full_po_or_commerz_order"\
> partially_fulfilled --\> fulfilled : "remaining_delivered"\
> draft --\> cancelled : "cancel"\
> budget_checked --\> cancelled : "cancel"\
> in_approval --\> cancelled : "cancel_and_abort_process"\
> fulfilled --\> \[\*\]\
> cancelled --\> \[\*\]

#### 4.2.2. Наряды-задания (cns_work_orders)

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> draft\
> draft --\> issued : "issue_to_crew_or_subcontractor"\
> issued --\> accepted_by_contractor : "contractor_accepts_scope"\
> issued --\> cancelled : "revoke_before_start"\
> accepted_by_contractor --\> in_progress : "start_site_works"\
> in_progress --\> submitted_for_qc : "submit_checklist_and_photos"\
> submitted_for_qc --\> rework_required : "pto_qc_rejected"\
> rework_required --\> submitted_for_qc : "resubmit_after_fix"\
> submitted_for_qc --\> accepted : "pto_qc_passed"\
> accepted --\> closed : "linked_ks2_signed"\
> in_progress --\> cancelled : "terminate_work_order"\
> closed --\> \[\*\]\
> cancelled --\> \[\*\]

#### 4.2.3. Сметы 421/пр (cns_estimates)

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> draft\
> draft --\> importing : "upload_xlsx_or_gge"\
> importing --\> validating : "agenthub_parse_ok"\
> importing --\> draft : "parse_failed"\
> draft --\> validating : "trigger_smeta_validator"\
> validating --\> validation_failed : "blocking_421pr_errors"\
> validating --\> validated : "0_blocking_errors"\
> validation_failed --\> draft : "manual_edit_or_hitl_repair_patch"\
> validated --\> in_approval : "submit_for_director_approval"\
> in_approval --\> draft : "returned_for_revision"\
> in_approval --\> approved_immutable : "approved + Vaulter_Legal_Hold"\
> approved_immutable --\> superseded : "new_version_v+1_approved"\
> superseded --\> archived : "object_closed"\
> approved_immutable --\> archived : "object_closed"

#### 4.2.4. Акты КС-2 и Справки КС-3 (cns_ks_acts)

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> draft\
> draft --\> pending_pto_check : "assemble_from_ks6a_works"\
> pending_pto_check --\> draft : "pto_returned"\
> pending_pto_check --\> pending_sign : "lock_anti_overbilling_pg_trigger"\
> pending_sign --\> rejected_rework : "signatory_rejected (releases qty lock)"\
> rejected_rework --\> draft : "reopen_draft"\
> pending_sign --\> signed_locked : "internal_signed + PDF_XML + Legal_Hold_402FZ"\
> signed_locked --\> sent_edo : "proxyma_submission_confirmed"\
> sent_edo --\> counterparty_signed : "edo_titul2_received"\
> sent_edo --\> disputed : "motivated_refusal_received"\
> disputed --\> draft : "create_corrective_act_version"\
> counterparty_signed --\> \[\*\]

#### 4.2.5. Внешние отправки (cns_external_submissions)

> Фрагмент кода
>
> stateDiagram-v2\
> \[\*\] --\> draft\
> draft --\> hitl_pending : "attach_payload_and_ukep_sig"\
> hitl_pending --\> draft : "hitl_declined"\
> hitl_pending --\> claimed_tx : "HITL_approved + OwnerAuthority_JointClaim"\
> claimed_tx --\> dispatching : "CommitLatch_afterCommit"\
> dispatching --\> submitted : "HTTP_2xx_provider_ack"\
> dispatching --\> failed_retryable : "pre_send_error_or_429_5xx_before_write"\
> failed_retryable --\> claimed_tx : "bounded_backoff_new_permit"\
> dispatching --\> unknown_reconcile : "timeout_or_crash_after_authorized (NO AUTO POST)"\
> unknown_reconcile --\> reconciled_confirmed : "reconcile_found_at_provider"\
> unknown_reconcile --\> reconciled_not_found : "reconcile_verified_absent"\
> reconciled_confirmed --\> submitted : "archive_receipt_in_vaulter"\
> reconciled_not_found --\> hitl_pending : "explicit_re_submission_required"\
> submitted --\> accepted_by_provider : "positive_protocol_or_titul2"\
> submitted --\> rejected_by_provider : "negative_protocol_or_refusal"\
> accepted_by_provider --\> \[\*\]\
> rejected_by_provider --\> \[\*\]

### 4.3. Ключевые доменные алгоритмы: L2-холдинг, лимитный контроль и анти-переактирование КС-2/КС-3

#### Объекты, WBS и L2-холдинговый сценарий (Генподрядчик А ↔ Субподрядчик Б)

Создание cns_objects атомарно захватывает 1 слот квоты vert.construction.objects.max в Tariffler (Class B Capacity). После коммита SQL-транзакции асинхронный outbox-воркер по Wire создаёт в apps/office-files (Vaulter) Drive с profile = 'vertical_object' и стандартным деревом каталогов (01_ПД_РД, 02_Сметы, 03_Исполнительная_ИД, 04_Фотофиксация, 05_КС2_КС3, 06_ЭДО_Квитанции), а в apps/comms-social (Chatom) — канал entity_space = 'vertical_discussions'.

Для L2-холдинга, когда Компания А (Генподрядчик, company_id = A) и Компания Б (внутренний субподрядчик, company_id = B) работают в одной физической БД acc\_\<hex\> под жёстким ENABLE + FORCE RLS, применяется паттерн **Dual-Projection Intercompany Mirroring** без единого обхода RLS (BYPASSRLS запрещён). Администраторы А и Б связывают субподрядный договор через парную запись cns_intercompany_contracts \[NEW/PROPOSED\] (company_id = A, role_side = 'gc' и зеркало company_id = B, role_side = 'subcontractor'). При выдаче наряда cns_work_orders в Компании А outbox-процессор в отдельной транзакции под SET LOCAL flexcrm.company_id = B материализует зеркальный наряд в Компании Б, передавая **исключительно субподрядные объёмы и расценки** — смета заказчика и маржа Компании А физически отсутствуют в таблицах Компании Б. При закрытии КС-2 Компанией Б (act_direction = 'subcontract_outbound') событие зеркалирует входящий акт (act_direction = 'subcontract_inbound') в контур company_id = A для проверки ПТО Генподрядчика.

#### Лимитный контроль заявок (cns_requests → DynamicProcesses)

При переходе draft → budget_checked по каждой строке cns_request_items, привязанной к estimate_item_id, проверяются два условия: суммарный объём ранее одобренных/согласуемых заявок плюс requested_qty не превышает cns_estimate_items.qty + approved_co_delta_qty, а unit_price_minor не превышает текущую сметную цену ресурса. При нарушении выставляется over_budget_flag = true. Движок DynamicProcesses выбирает маршрут согласования по суммовому порогу и флагу превышения: до 100 000 ₽ в лимите (Прораб → ПТО), 100 000–1 000 000 ₽ (Прораб → ПТО → Снабжение), свыше 1 000 000 ₽ или при over_budget_flag = true (Прораб → ПТО → Снабжение → ГИП → Финдир). Одобренная заявка materials/equipment опционально порождает заказ в TenantCommerce (Commerz) по Wire/Contracts. Шаблон процесса поставляется в draft и публикуется администратором через GraphValidator (инвариант \#23).

#### Накопительный расчёт КС-3, НДС 22% и удержания

Справка КС-3 по Постановлению Госкомстата № 100 формируется строго в bigint (копейки) по утверждённым (signed_locked, sent_edo, counterparty_signed) актам одного объекта и договора<sup>63</sup>: графа 4 (cum_since_start_excl_vat_minor) суммирует period_excl_vat_minor с начала строительства, графа 5 (cum_since_year_excl_vat_minor) — с начала календарного года, графа 6 — за отчётный период. Для работ, принятых с 01.01.2026, применяется ставка НДС vat_rate_bps = 2200 (22% по 425-ФЗ независимо от даты договора; ставка 2000 сохраняется исключительно для корректировочных актов по работам, выполненным до 01.01.2026<sup>8</sup>). Дополнительные строки КС-3 отражают удержания<sup>60</sup>: net_payable_minor = period_incl_vat_minor - retention_minor - advance_offset_minor - gc_fee_minor. На верифицированном контрольном векторе<sup>83</sup>: период без НДС = 1 000 000.00 ₽ (100000000 коп.) → НДС 22% = 220 000.00 ₽ (22000000) → с НДС = 1 220 000.00 ₽ (122000000) → гарантийное удержание 5% = 61 000.00 ₽ (6100000) → зачёт аванса 30% = 366 000.00 ₽ (36600000) → генподрядный процент 4% = 48 800.00 ₽ (4880000) → **итого к оплате = 744 200.00 ₽ (74420000 коп.)**. Подписание акта (signed_locked) генерирует печатные формы DOCX/PDF (через DocumentTemplates) и XML КС-2 (ON_AKTREZRABP), ставит их под Legal Hold 402-ФЗ (NodeDeletionGuard) и опционально публикует событие в Billium / AiFina.

#### Математический инвариант анти-переактирования КС-2 под конкурентной нагрузкой в PG 19

Для каждой позиции сметы i из cns_estimate_items и каждого направления актирования act_direction (клиентские и субподрядные акты учитываются раздельно) на уровне БД одновременно гарантируются два инварианта:

<img src="11_Архитектура VerticalHost и vert_construction_files/media/image1.png" style="width:6.45833in;height:0.7147in" />

где <img src="11_Архитектура VerticalHost и vert_construction_files/media/image4.png" style="width:0.5555in;height:0.2201in" /> — строки всех актов в статусах {pending_sign, signed_locked, sent_edo, counterparty_signed}, а <img src="11_Архитектура VerticalHost и vert_construction_files/media/image6.png" style="width:1.52197in;height:0.21891in" /> — строки с change_order_id IS NULL. Каждая строка с change_order_id IS NOT NULL обязана ссылаться на cns_change_orders в статусе approved той же сметы; при утверждении допсоглашения StateMachine::fire(approve) в одной транзакции блокирует строки cns_estimate_items в порядке ORDER BY id ASC FOR NO KEY UPDATE и обновляет approved_co_delta_qty.

При уровне изоляции READ COMMITTED наивная проверка SELECT SUM(...) подвержена аномалии write skew: две параллельные транзакции TX1 и TX2 прочитают 80 из 100 и обе проведут по 15, получив 110 \> 100. В функции verify_ks_items_headroom() (полный DDL в разделе 7) перед суммированием выполняется пессимистический захват всех затрагиваемых родительских строк cns_estimate_items строго в детерминированном порядке ORDER BY id ASC FOR NO KEY UPDATE. В результате TX2 сериализуется на блокировке строки родительской позиции cns_estimate_items, ожидает коммита TX1, после чего в READ COMMITTED читает актуальный снимок уже с зафиксированными 95 от TX1, вычисляет 95 + 15 = 110 \> 100 и откатывается с SQLSTATE '23514' (CNS_OVERBILLING_LIMIT_EXCEEDED). Глобальный порядок сортировки ORDER BY id ASC математически исключает циклические ожидания (deadlocks) даже при пересекающихся наборах позиций в конкурирующих актах.

## 5. Сметы 421/пр (БИМ/РИМ, vaulter-sheets, AgentHub SmetaValidator, KnowKit catalog_mounts)

### 5.1. Точная математика Методики № 421/пр (БИМ и РИМ), 812/пр, 774/пр и НДС 22%

Вычисления в vert_construction и Rust-ядре AgentHub SmetaValidator выполняются без двоичной плавающей точки: количества хранятся в numeric(18,4) / numeric(18,7), коэффициенты и индексы — в numeric(18,7), денежные суммы — в bigint (копейки) в PG 19 и rust_decimal::Decimal (MidpointAwayFromZero / ROUND_HALF_UP) в Rust.

#### Нормативные формулы и правила округления (редакция 2026 года)

По п. 56 Методики № 421/пр при одновременном применении нескольких коэффициентов к условиям производства работ (например, капремонт 1.15/1.25 по п. 58 × стеснённость 1.10) результирующий коэффициент определяется перемножением с округлением **до 7 знаков после запятой**<sup>84</sup>; итоговый расход ресурсов (графа 7, Прим. 7 к Прил. 2–4) также округляется **до 7 знаков**<sup>85</sup>:

<img src="11_Архитектура VerticalHost и vert_construction_files/media/image5.png" style="width:6.45833in;height:0.77968in" />

В составе прямых затрат (ПЗ) оплата труда машинистов (ЗПМ) **уже включена в эксплуатацию машин (ЭМ)** и не прибавляется повторно<sup>86</sup>, однако суммируется с оплатой труда рабочих (ОЗП) для формирования базы начисления НР и СП — фонда оплаты труда (ФОТ)<sup>57</sup>:

<img src="11_Архитектура VerticalHost и vert_construction_files/media/image8.png" style="width:6.45833in;height:0.50029in" />

При базисно-индексном методе (БИМ — ФЕР-2001 / ТЕР-2001, Прил. 2 Формы 1 и 2<sup>88</sup>) базисные стоимости элементов позиции округляются до копеек (round_2), после чего переводятся в текущий уровень цен единым индексом к СМР (Форма 1) либо поэлементными индексами (Форма 2):

<img src="11_Архитектура VerticalHost и vert_construction_files/media/image3.png" style="width:6.45833in;height:0.58476in" />

<img src="11_Архитектура VerticalHost и vert_construction_files/media/image7.png" style="width:6.45833in;height:0.58476in" />

При ресурсно-индексном методе (РИМ — ФСНБ-2022 / ГЭСН, Прил. 3<sup>56</sup>) оплата труда рабочих и машинистов берётся по прямым сметным ценам ФГИС ЦС субъекта РФ (Приказ № 534/пр), материалы и машины с прямой ценой в сплит-форме ФГИС ЦС считаются как round_2(Q_рес × P_ФГИС_ЦС), а ресурсы без прямой цены переводятся из базисного уровня на 01.01.2022 (ФСБЦ-2022 / ФСЭМ-2022) индексами по группам однородных строительных ресурсов (ГОСР): P_ед,тек = round_2(P_баз,2022 × I_ГОСР), C_тек = round_2(Q_рес × P_ед,тек)<sup>55</sup>. Для ресурсов по конъюнктурному анализу (КА) валидатор принудительно проверяет срок давности обосновывающих документов по **п. 14 421/пр в ред. Приказа № 42/пр от 30.01.2026**: не более **6 месяцев** до даты составления сметы (или **12 месяцев** для оборудования объектов особого статуса по ПП № 223 до 31.12.2026)<sup>3</sup>.

Накладные расходы (812/пр в ред. Приказа № 209/пр) и сметная прибыль (774/пр в ред. Приказа № 210/пр от 06.04.2026, вступили в силу 20.10.2026<sup>4</sup>) начисляются от текущего ФОТ и округляются построчно до копеек<sup>86</sup>:

<img src="11_Архитектура VerticalHost и vert_construction_files/media/image2.png" style="width:6.45833in;height:0.68872in" />

Учитываются понижающие коэффициенты капремонта 0.9 к НР (п. 25 812/пр) и 0.85 к СП (п. 16 774/пр) в связке с 1.15/1.25<sup>84</sup>, коэффициенты 1.03 и 1.15 (АЭС) для особо опасных/технически сложных объектов по п. 27 и п. 27(1) 812/пр с исключениями пп. 28–29 и пп. 109, 110, 112, 113<sup>6</sup>, а также запрещаются устаревшие коэффициенты МДС 0.7/0.9<sup>92</sup>. Поскольку в сметной практике встречаются расхождения в округлении эффективной ставки R_эфф (до целых процентов в разъяснениях 812/пр–774/пр<sup>93</sup> vs до 7 знаков в графе 7 Приложений 2–4 421/пр<sup>85</sup> vs до 2 знаков), режим округления явно задаётся в cns_estimates.rounding_profile_json.nr_sp_rate_mode ('scale_2' \| 'integer' \| 'scale_7'). Лимитированные затраты (зимнее удорожание, временные здания, непредвиденные 2%/3% по п. 179 421/пр<sup>94</sup>, резерв директивных сроков по п. 161(4)<sup>3</sup>) и НДС (vat_rate_bps = 2200 с 2026 г.<sup>7</sup>) рассчитываются отдельной веткой после итогов ЛСР, а не внутри позиций<sup>88</sup>.

#### Контрольные расчётные векторы для регрессионных тестов SmetaValidator и PHP-калькулятора

| **Показатель** | **Тест-вектор 1: БИМ (ФЕР-2001, поэлементные индексы, капремонт + стеснённость, НДС 22%)** | **Тест-вектор 2: РИМ (ФСНБ-2022, ФГИС ЦС + ФСБЦ/ФСЭМ × ГОСР, НДС 22%)** |
|----|----|----|
| Входные параметры позиции | Q = 12.5000; база: ОЗП 1450.25, ЭМ 620.80 (в т.ч. ЗПМ 180.40), МАТ 3100.00; K_ОЗП = 1.15 × 1.10 = 1.2650000, K_ЭМ = K_ЗПМ = 1.25 × 1.10 = 1.3750000; инд.: ОЗП 31.45, ЭМ 12.80, МАТ 8.15 | Q = 10.0000; труд 45.5 чел.-ч × 685.40 (ФГИС ЦС); маш. 8.2 маш.-ч × (1420.00 × ГОСР 1.2450 = 1767.90), ЗПМ 740.00/ч; МАТ А 12.4 т × 8450.00 (прям.); МАТ Б 3.5 м³ × (2150.00 × ГОСР 1.1820 = 2541.30) |
| Базисные итоги (₽) | ОЗП 22 932.08, ЭМ 10 670.00 (ЗПМ 3 100.63), МАТ 38 750.00 → ПЗ 72 352.08, ФОТ 26 032.71 | *(в РИМ базис 2022 используется на уровне отдельных ресурсов без прямой цены)* |
| Текущие прямые и ФОТ (₽) | ОЗП 721 213.92, ЭМ 136 576.00 (ЗПМ 97 514.81), МАТ 315 812.50 → ПЗ 1 173 602.42, ФОТ 818 728.73 | ОЗП 311 857.00, ЭМ 144 967.80 (ЗПМ 60 680.00), МАТ 1 136 745.50 (1 047 800.00 + 88 945.50) → ПЗ 1 593 570.30, ФОТ 372 537.00 |
| НР (812/пр) и СП (774/пр) (₽) | НР (95% × 0.90 = 85.50%): 700 013.06; СП (61% × 0.85 = 51.85%): 424 510.85 → Итого ЛСР 2 298 126.33 | НР (94%): 350 184.78; СП (61% по 210/пр<sup>5</sup>): 227 247.57 → Итого ЛСР 2 171 002.65 |
| Лимитированные, НДС 22%, Итого | Зимние (1.8%) 41 366.27, Непредвид. (2%) 46 789.85 → Без НДС 2 386 282.45 (238628245 коп.), НДС 22% 524 982.14 (52498214), **С НДС 2 911 264.59 (291126459 коп.)** | Без НДС 2 171 002.65 (217100265 коп.), НДС 22% 477 620.58 (47762058), **С НДС 2 648 623.23 (264862323 коп.)** |

### 5.2. Сквозной конвейер vaulter-sheets ↔ AgentHub (bwrap) ↔ KnowKit catalog_mounts

#### Песочница AgentHub (bwrap --unshare-net) и защита парсеров

Вызов apps/ai-gateway → agenthub-ingest запускает одноразовый ingest-worker в изолированной песочнице Bubblewrap: bwrap --unshare-all --unshare-net --ro-bind /opt/agenthub/bin /bin --ro-bind /usr/lib /usr/lib --tmpfs /tmp --bind "\$WORK_DIR" /work --chdir /work --new-session --die-with-parent --seccomp 10 /bin/ingest-worker, что полностью удаляет сетевой стек (включая loopback), монтирует только рабочую директорию, блокирует TIOCSTI (--new-session) и ограничивает системные вызовы через seccomp<sup>95</sup>. Внутри парсера действуют три жёстких предохранителя: (1) защита от ZIP/OLE-бомб в calamine =0.26.1 (потоковый лимит распаковки ≤64 MiB, коэффициент сжатия ≤100:1, ≤1 000 записей ZIP, таймаут 15 с, cgroup RAM 256 MiB); (2) защита от XXE и Billion Laughs в quick-xml при чтении .gge XML v3.01 — жёсткий отказ при наличии \<!DOCTYPE или \<!ENTITY до разбора дерева элементов<sup>99</sup> (разбирается каноническая структура Construction/Object/Estimate/Sections/Section/Items/Item, TResource, TOverhead, TCoefficients, TPriceDetails, верифицируемая против официальных XSD LocalEstimateBaseIndexMethod-3_01.xsd и LocalEstimateResourceIndexMethod-3_01.xsd<sup>9</sup>); (3) детекция CWE-1236 Formula Injection в текстовых полях (ведущие =, +, -, @, \t, \r, запрещённые функции WEBSERVICE, IMPORTXML, DDE cmd\|) с обязательным экранированием апострофом ' при экспорте CSV из vaulter-sheets \[UPSTREAM PR\]<sup>101</sup>.

После валидации SmetaValidator (7-шаговый чек-лист 421/пр<sup>86</sup>) между анализом и генерацией патча включается SmetaGuardrail: он проверяет, что предлагаемый SmetaRepairExecutor ремонт затрагивает только арифметические/формульные дефекты и актуальные ставки 812/пр–774/пр и никогда самовольно не меняет проектные объёмы, шифры расценок ГЭСН/ФЕР или базовые цены без явной ссылки на источник.

#### Двусторонняя синхронизация vaulter-sheets и обход Conditional Formatting Shift Gate

Фоновый проектор vaulter-sheets (WorkbookSnapshot → 7 таблиц v_sheets_projection\_\* \[UPSTREAM PR\]) асинхронно проецирует ячейки и формулы Univer 1.5.2 в cns_estimate_items после каждого коммита ревизии воркбука. Поскольку в Univer вставка/удаление строк может фрагментировать диапазоны условного форматирования и смещать относительные ссылки при отсутствии согласованной обработки refRange<sup>104</sup>, SmetaRepairExecutor применяет двухрежимный протокол. Для правок значений и формул без изменения числа строк используется режим value_only_safe (SetRangeValues, батчами ≤2 500 ячеек при платформенном пределе 10 000 ячеек/команда), не затрагивающий Conditional Formatting Shift Gate. Для структурных вставок/удалений строк исполняется **CF-Safe Worktree Protocol**: клонирование снапшота в изолированный Worktree-черновик (\<32 MiB)<sup>106</sup>, выгрузка активных правил getConditionalFormattingRules(), расчёт смещённых диапазонов и формул через RefRange-адаптер<sup>104</sup>, временная очистка CF на листе, структурная мутация + SetRangeValues, атомарное восстановление пересчитанных правил setConditionalFormattingRule() и выдача визуального diff сметчику на HITL-подтверждение.

#### Read-only RAG через KnowKit catalog_mounts

Нормативные базы (mnt_rf_421pr_2026, mnt_rf_812_774_2026, mnt_rf_fsnb2022_gesn, mnt_rf_snip_gost) хранятся однократно в центральном read-only индексе apps/ai-gateway и монтируются в контекст SmetaValidator и MCP-инструмента construction.normatives.search_421pr строго при активном слоте slot = 'app:construction', полностью исключая дублирование векторов в клиентских БД acc\_\<hex\>.

### 5.3. Структуры JSON: отчёт валидации 421/пр и HITL-патч ремонта

> JSON
>
> {\
> "\$id": "flexcrm:construction:smeta-validation-report:v1",\
> "estimate_id": "019a2f10-8c34-7b12-9a11-4f8e12000101",\
> "estimate_version": 2,\
> "methodology_edition": "421pr_2026_01_30_42pr",\
> "nr_sp_edition": "812pr_209pr_774pr_210pr_2026_10_20",\
> "method": "rim",\
> "engine": { "name": "AgentHub::SmetaValidator", "decimal_precision": "rust_decimal_128", "bwrap_isolated": true },\
> "summary": {\
> "status": "validation_failed",\
> "blocking_errors": 2,\
> "warnings": 1,\
> "declared_total_incl_vat_minor": 265900100,\
> "recomputed_total_incl_vat_minor": 264862323,\
> "delta_minor": -1037777\
> },\
> "findings": \[\
> {\
> "finding_id": "F-001",\
> "severity": "error",\
> "code": "E421_DOUBLE_COUNT_ZPM",\
> "legal_ref": "Приказ Минстроя № 421/пр п. 6, чек-лист шаг 6",\
> "item_ref": { "section_code": "R01", "item_no": "1.4", "norm_code": "ГЭСН06-01-001-01", "sheet_cell": "L42" },\
> "expected_minor": 14496780,\
> "actual_minor": 20564780,\
> "message": "ЗПМ (60 680.00 ₽) включена в ЭМ и повторно просуммирована в прямых затратах."\
> },\
> {\
> "finding_id": "F-002",\
> "severity": "error",\
> "code": "E774_SP_RATE_MISMATCH",\
> "legal_ref": "Приказ Минстроя № 774/пр в ред. № 210/пр от 06.04.2026 (вст. 20.10.2026)",\
> "item_ref": { "section_code": "R01", "item_no": "1.4", "norm_code": "ГЭСН06-01-001-01", "sheet_cell": "N42" },\
> "expected_rate_pct": "61.00",\
> "actual_rate_pct": "65.00",\
> "message": "Норматив сметной прибыли для монолитных ЖБК обновлён с 20.10.2026 до 61%."\
> },\
> {\
> "finding_id": "F-003",\
> "severity": "warning",\
> "code": "E421_KA_PRICE_EXPIRED",\
> "legal_ref": "Приказ Минстроя № 421/пр п. 14 в ред. № 42/пр от 30.01.2026",\
> "item_ref": { "section_code": "R02", "item_no": "2.1", "norm_code": "ТЦ_20.1-КА-04", "sheet_cell": "G88" },\
> "quote_date": "2026-03-10",\
> "max_age_months": 6,\
> "message": "Обосновывающий прайс-лист КА старше 6 месяцев на дату расчёта сметы."\
> }\
> \]\
> }
>
> JSON
>
> {\
> "\$id": "flexcrm:construction:smeta-repair-patch:v1",\
> "patch_id": "019a2f15-1102-7c90-81bc-000000000099",\
> "estimate_id": "019a2f10-8c34-7b12-9a11-4f8e12000101",\
> "base_workbook_revision": 14,\
> "guardrail_verified": true,\
> "requires_hitl_approval": true,\
> "cf_shift_gate_mode": "value_only_safe",\
> "ops_cell_count": 2,\
> "operations": \[\
> {\
> "finding_id": "F-001",\
> "univer_command": "sheet.mutation.set-range-values",\
> "sheet_id": "lsr_main",\
> "range": "L42",\
> "old_formula": "=ROUND(I42+J42+K42+M42,2)",\
> "new_formula": "=ROUND(I42+J42+M42,2)",\
> "rationale": "Исключить двойной учёт ЗПМ (K42) из формулы прямых затрат"\
> },\
> {\
> "finding_id": "F-002",\
> "univer_command": "sheet.mutation.set-range-values",\
> "sheet_id": "lsr_main",\
> "range": "N42",\
> "old_value": "65",\
> "new_value": "61",\
> "rationale": "Привести норматив СП к 61% (Приказ № 210/пр от 06.04.2026)"\
> }\
> \],\
> "post_patch_preview": {\
> "new_total_excl_vat_minor": 217100265,\
> "new_vat_22_minor": 47762058,\
> "new_total_incl_vat_minor": 264862323\
> }\
> }

### 5.4. Sequence Diagram: импорт, валидация, HITL-ремонт и утверждение сметы

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant Est as "Сметчик (cns_estimator)"\
> participant Core as "apps/crm-core (vert_construction)"\
> participant Vlt as "apps/office-files (Vaulter + vaulter-sheets)"\
> participant AI as "apps/ai-gateway (KnowKit + AgentHub)"\
> participant Bwrap as "AgentHub bwrap --unshare-net (Rust)"\
> \
> Est-\>\>Vlt: "Upload .xlsx / .gge v3.01 into /02_Сметы"\
> Vlt--\>\>Core: "node_id + sha256 (Out-of-TX Wire)"\
> Core-\>\>Core: "TX1: cns_estimates(status='importing') + Outbox"\
> Core-\>\>AI: "Wire: validate_smeta(node_id, method, edition) \[Tariffler Class D smeta_runs\]"\
> AI-\>\>Vlt: "Stream raw bytes (read-only presigned)"\
> AI-\>\>Bwrap: "Spawn sandbox (no-net, seccomp, 64MiB unzip cap)"\
> Bwrap-\>\>Bwrap: "calamine / quick-xml (anti-XXE/CWE-1236) -\> SmetaValidator (rust_decimal)"\
> Bwrap--\>\>AI: "validation_report_json + normalized items/resources"\
> AI-\>\>AI: "Enrich legal refs via KnowKit catalog_mounts (421/pr, 812/pr, 774/pr)"\
> AI--\>\>Core: "Wire response: validation_report_json"\
> Core-\>\>Core: "TX2: persist cns_estimate\_\* + status='validation_failed'"\
> Core-\>\>Vlt: "Create/sync Univer 1.5.2 workbook (v_sheets_projection\_\*)"\
> \
> Est-\>\>Core: "Request AI repair proposal (SmetaGuardrail + SmetaRepairExecutor)"\
> Core-\>\>AI: "Wire: propose_repair_patch(estimate_id, findings\[\])"\
> AI-\>\>Bwrap: "Generate guardrail-checked repair_patch_json"\
> Bwrap--\>\>AI: "repair_patch_json"\
> AI--\>\>Vlt: "Create Univer Worktree Draft (CF-Safe RefRange protocol)"\
> Vlt--\>\>Est: "Show visual diff + delta_minor (HITL ConfirmationGate)"\
> \
> Est-\>\>Core: "Confirm HITL patch (at1: JCS confirmation_token)"\
> Core-\>\>Vlt: "Commit Worktree Draft -\> workbook rev+1 (\<=10k cells/cmd)"\
> Vlt--\>\>Core: "Re-projected totals synced"\
> Core-\>\>AI: "Re-run SmetaValidator -\> 0 blocking errors -\> status='validated'"\
> \
> Est-\>\>Core: "Submit -\> Director approves -\> status='approved_immutable'"\
> Core-\>\>Vlt: "Freeze workbook (read-only) + NodeDeletionGuard Legal Hold (402-FZ)"\
> Vlt--\>\>Core: "legal_hold_id persisted (subsequent edits spawn version+1)"

## 6. Управляемая отправка во внешние сервисы через Proxyma (Joint Claim, SSRF/TLS, Reconcile)

### 6.1. Интеграционный профиль внешних провайдеров РФ

| **Провайдер / Контур** | **Формат пакета и подпись УКЭП** | **Транспортные и лимитные требования** | **Идемпотентность и сверка (reconcile)** |
|----|----|----|----|
| **ЭДО Диадок (Контур)** | XML КС-2 (ON_AKTREZRABP по Приказу ФНС № ЕД-7-26/691@) + PDF КС-3 + отсоединённая УКЭП CAdES-BES / CAdES-X Long<sup>12</sup> | POST /V3/PostMessage (≤40 док./сообщ.); соблюдение Retry-After при 204 Processing и 429; TLS через публичный CA / Russian Trusted Root CA<sup>65</sup> | Query operationId = idempotency_key (повторный вызов возвращает исходный Message); сверка через GET /V6/GetMessage / GetNewEvents по CustomDocumentId<sup>65</sup> |
| **ЭДО СБИС (Saby)** | Комплект КС-2/КС-3 + отсоединённая УКЭП; заголовки X-API-Version: 2.3.1 и User-Agent<sup>66</sup> | JSON-RPC на online.sbis.ru/service/?srv=1; лимит СБИС.ЗаписатьКомплект: **≤10 req/min** (GCRA: emission_interval = 6 000 000 µs, burst = 3, burst_window = 18 с — симуляция подтвердила отклонение 4-го запроса с retry_after = 5.70 с и пропуск на t = 6.1 с<sup>66</sup>) | ИдентификаторКомплекта = idempotency_key; сверка через СБИС.СписокИзменений (фильтр ИдентификаторДокумента) и СБИС.ПрочитатьДокумент<sup>66</sup> |
| **Главгосэкспертиза (ЕЦПЭ)** | .gge XML (ЛСР БИМ/РИМ v3.01) + ВОР XML + КА XML (v4.02) + .sig УКЭП<sup>9</sup> | Загрузка в ЕЦПЭ через Russian Trusted Root CA и/или ГОСТ TLS-шлюз<sup>107</sup> | Уникальный submission_ref + проверка статуса заявления/пакета по payload_sha256 перед любым повторным POST |
| **ГИС / ЕИС (44-ФЗ)** | Документ о приёмке + приложения + УКЭП; срок реакции заказчика ≤20 раб. дней<sup>41</sup> | **Обязательный ГОСТ TLS** (КриптоПро CSP 5.0 + корневые сертификаты Минцифры)<sup>114</sup> через внутренний mTLS-прокси (proxy_bundles) | Сверка по реестровому номеру контракта, ИКЗ и external_doc_uuid в ЕИС<sup>41</sup> |
| **Порталы заказчиков / подрядчиков** | JSON/PDF/XLSX уведомления о нарядах и сметах | Строгий SSRF IP-pinning (CURLOPT_RESOLVE), allowlist в pxm_endpoints<sup>117</sup> | Заголовок Idempotency-Key + X-FlexCRM-Payload-SHA256 |

### 6.2. Контракт OwnerAuthority Joint Claim, CommitLatch, SSRF/TLS и УКЭП

#### Атомарный OwnerAuthority Joint Claim (1 SQL TX, 0 сетевого I/O)

Отправка разрешается только после прохождения AgenTools HITL ConfirmationGate и верификации загруженной отсоединённой подписи .sig (signature_blob_ref). В единой PG-транзакции (acc\_\<hex\>) TransactionCoordinator последовательно выполняет четыре действия:

1.  Захватывает строку SELECT ... FROM vert_construction.cns_external_submissions WHERE id = \$1 FOR UPDATE, проверяя допустимый статус (hitl_pending или failed_retryable), payload_sha256 и детерминированный \`idempotency_key = 'cns:sub:' \|

\| id \| \| ':' \| \| left(payload_sha256, 16). 2. Резервирует квоту Tariffler (vert.construction.external_submit) через pxm_reservationsиpxm_quota_windows. 3. Выполняет атомарную проверку GCRA в pxm_budgets (tat, send_tat, max_inflightс вычислениемclock_timestamp() строго после захвата строковой блокировки \[cite: 118\]) и проверку 4-уровневого Circuit Breaker (pxm_target_health, pxm_route_target_health, pxm_route_health, pxm_profile_health). 4. Создаёт pxm_operations→pxm_demands→pxm_permits (reserved → authorized) и переводит cns_external_submissions.status = 'claimed_tx'\`.

Барьер CommitLatch физически запрещает расшифровку pxm_encrypted_secrets, DNS-запросы и запуск ext-curl до успешного COMMIT транзакции; при откате TX квоты, GCRA tat и pxm_permits откатываются атомарно.

#### Транспортная безопасность (PhysicalHttpTransport) и российский TLS / ГОСТ TLS

PhysicalHttpTransport работает строго одноразово (CURLOPT_FOLLOWLOCATION = false, авто-ретраи выключены, SOCKS5h запрещён). Перед установлением соединения выполняется предварительный DNS-резолвинг A/AAAA: **все** возвращённые адреса проверяются против запрещённых CIDR (10.0.0.0/8, 127.0.0.0/8, 169.254.0.0/16, 172.16.0.0/12, 192.168.0.0/16, 100.64.0.0/10, ::1, fc00::/7, fe80::/10, неразрешимые хосты → fail-closed отказ), после чего разрешённые IP жёстко фиксируются на connect-time через CURLOPT_RESOLVE<sup>117</sup>. Для RSA-эндпоинтов с сертификатами НУЦ Минцифры (Russian Trusted Root CA, Russian Trusted Sub CA / 2024, отсутствующих в системных хранилищах Linux<sup>107</sup>) в pxm_route_profiles подключается origin_bundles = 'ru_mincifry_rsa_ca'. Для обязательного ГОСТ TLS (ЕИС/ГИС) трафик проксируется через изолированный шлюз gost-egress-gateway (Nginx + CryptoPro CSP 5.0<sup>113</sup>) по mTLS (proxy_bundles). Реализация SPKI/leaf пининга (pinnedCertificateSha256, который сейчас отклоняется до отправки) вынесена в \[UPSTREAM PR\].

#### Внешнее подписание УКЭП (63-ФЗ) без приватных ключей на сервере

Приватные ключи КЭП никогда не покидают контур клиента. Сервер формирует канонический XML/PDF в Vaulter, вычисляет хеш ГОСТ Р 34.11-2012 (Стрибог-256) / SHA-256 и отдаёт его на подписание во внешний клиент (КриптоПро ЭЦП Browser Plug-in или корпоративный КриптоПро DSS/HSM). Полученная отсоединённая подпись .sig формата **CAdES-BES** или **CAdES-X Long Type 1** (для долгосрочного хранения по 402-ФЗ<sup>67</sup>) загружается в Vaulter (signature_blob_ref) и проходит криптографическую сверку (целостность payload_sha256, ИНН/ОГРН, срок действия сертификата) до перевода заявки в hitl_pending.

### 6.3. Протокол неопределённости unknown_reconcile и Sequence Diagram

При сетевом таймауте, обрыве TCP или крэше воркера после pxm_permits = 'authorized' состояние доставки на стороне внешнего провайдера неизвестно. Автоматический повторный POST запрещён: pxm_permits переходит в unknown_after_authorization, а cns_external_submissions — в **unknown_reconcile**. Далее планировщик запускает строго read-only сверку reconcile_proxyma_submission по pxm_reconcile_cursors:

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant User as "Сметчик / Директор (HITL)"\
> participant Core as "vert_construction + OwnerAuthority"\
> participant PG as "Tenant PG 19 (vert_construction + pxm\_\*)"\
> participant Pxm as "Proxyma PhysicalHttpTransport (ext-curl)"\
> participant Ext as "ЭДО Диадок / СБИС / ЕЦПЭ ГГЭ"\
> participant Vlt as "Vaulter (Immutable Receipts)"\
> \
> User-\>\>Core: "Confirm HITL send (with pre-uploaded .sig in Vaulter)"\
> Core-\>\>PG: "BEGIN TX (Joint Claim)"\
> Core-\>\>PG: "SELECT cns_external_submissions FOR UPDATE"\
> Core-\>\>PG: "Check Tariffler quota + GCRA pxm_budgets (tat/inflight) + Health CB"\
> Core-\>\>PG: "INSERT pxm_permits('authorized') + UPDATE submission('claimed_tx')"\
> Core-\>\>PG: "COMMIT (CommitLatch releases barrier — 0 IO inside TX)"\
> \
> Core-\>\>Pxm: "afterCommit(): decrypt secret + DNS check + CURLOPT_RESOLVE pin"\
> Pxm-\>\>Ext: "POST /V3/PostMessage?operationId=\<idemp_key\> (TLS RU CA / GOST gw)"\
> \
> alt "HTTP 200 OK (Provider Ack)"\
> Ext--\>\>Pxm: "200 OK + external_message_id + receipt"\
> Pxm-\>\>Vlt: "Store receipt_blob_ref + Legal Hold 402-FZ"\
> Pxm-\>\>PG: "pxm_permits='completed', submission='submitted'"\
> else "TCP Timeout / Reset / Worker Crash AFTER authorized"\
> Pxm--xExt: "Timeout (delivery outcome unknown)"\
> Pxm-\>\>PG: "pxm_permits='unknown_after_authorization', submission='unknown_reconcile' (NO AUTO-POST)"\
> loop "reconcile_proxyma_submission (pxm_reconcile_cursors, read-only)"\
> Pxm-\>\>Ext: "GET /V6/GetMessage (or SBIS.СписокИзменений) by idempotency_key"\
> alt "Found at provider"\
> Ext--\>\>Pxm: "Message exists + provider_status + receipt"\
> Pxm-\>\>Vlt: "Archive receipt_blob_ref + Legal Hold 402-FZ"\
> Pxm-\>\>PG: "unknown_reconcile -\> reconciled_confirmed -\> submitted"\
> else "Verified absent after consistency window (\>15m)"\
> Ext--\>\>Pxm: "Not found in feed"\
> Pxm-\>\>PG: "unknown_reconcile -\> reconciled_not_found (human re-arm required)"\
> end\
> end\
> end

## 7. Полный PostgreSQL 19 DDL схемы vert_construction (с ENABLE + FORCE RLS)

Производительность RLS-политик спроектирована по результатам профилирования PostgreSQL 18.7 (бенчмарк Keplaris Team<sup>122</sup>): каждый индекс начинается с company_id, вспомогательные функции объявлены STABLE PARALLEL SAFE и обёрнуты в (SELECT ...) для однократного вычисления в InitPlan (исключая per-row Filter), а мультикомпанейский режим holding_read использует = ANY(array) вместо коррелированного EXISTS<sup>79</sup>. Политики PERMISSIVE разделены на SELECT / INSERT / UPDATE / DELETE во избежание избыточного OR на чтении, а RESTRICTIVE-политики cns_subcontractor_viewer блокируют как несанкционированное чтение, так и любую запись/удаление чужих или защищённых сущностей. Предполагается, что расширения ltree и btree_gist (поддерживает uuid в составных GiST-индексах) и не-суперпользовательская роль crm_runtime без BYPASSRLS<sup>80</sup> созданы в Golden Template DB.

> SQL
>
> -- ============================================================================\
> -- FlexCRM Vertical Schema: vert_construction (PostgreSQL 19)\
> -- Invariants:\
> -- 1. Native DEFAULT uuidv7() PK (PG 18/19 RFC 9562)\
> -- 2. company_id uuid NOT NULL + ENABLE & FORCE ROW LEVEL SECURITY on 100% tables\
> -- 3. ZERO cross-schema PG FK (Gate V3); intra-schema FKs use (company_id, id)\
> -- 4. ZERO float/real/double precision: bigint (minor/kopeks) + numeric(18,4)/(18,7)\
> -- 5. InitPlan-wrapped STABLE PARALLEL SAFE policies + leading company_id indexes\
> -- 6. Airtight KS-2 anti-overbilling lock (ORDER BY id ASC FOR NO KEY UPDATE)\
> -- 7. DB-level immutability & Legal Hold delete guards for approved estimates & signed KS acts\
> -- ============================================================================\
> \
> CREATE SCHEMA IF NOT EXISTS vert_construction;\
> \
> -- ----------------------------------------------------------------------------\
> -- Helper inline SQL functions (STABLE PARALLEL SAFE for InitPlan evaluation)\
> -- ----------------------------------------------------------------------------\
> CREATE OR REPLACE FUNCTION vert_construction.ctx_company_id()\
> RETURNS uuid\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid;\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION vert_construction.ctx_company_mode()\
> RETURNS text\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT COALESCE(NULLIF(current_setting('flexcrm.company_mode', true), ''), 'single');\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION vert_construction.ctx_allowed_company_ids()\
> RETURNS uuid\[\]\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT COALESCE(\
> string_to_array(NULLIF(current_setting('flexcrm.allowed_company_ids', true), ''), ',')::uuid\[\],\
> ARRAY\[\]::uuid\[\]\
> );\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION vert_construction.ctx_active_role_slug()\
> RETURNS text\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT COALESCE(NULLIF(current_setting('flexcrm.active_role_slug', true), ''), '');\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION vert_construction.ctx_actor_crm_company_id()\
> RETURNS uuid\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT NULLIF(current_setting('flexcrm.actor_crm_company_id', true), '')::uuid;\
> \$\$;\
> \
> -- ============================================================================\
> -- 1. cns_objects (Объекты строительства / стройплощадки)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_objects (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> code text NOT NULL,\
> name text NOT NULL,\
> object_kind text NOT NULL DEFAULT 'capital_construction'\
> CHECK (object_kind IN ('capital_construction', 'reconstruction', 'capital_repair', 'current_repair', 'demolition', 'heritage')),\
> status text NOT NULL DEFAULT 'planning'\
> CHECK (status IN ('planning', 'active', 'suspended', 'commissioned', 'archived')),\
> address_text text,\
> region_oktmo text,\
> is_special_status_pp223 boolean NOT NULL DEFAULT false, -- \[NEW/PROPOSED\] Приказ 42/пр от 30.01.2026 (КА 12 мес. оборудование)\
> is_hazardous_complex boolean NOT NULL DEFAULT false, -- \[NEW/PROPOSED\] п.27 812/пр (коэф. 1.03 / 1.15)\
> -- Logical cross-module UUID references (0 cross-schema PG FK)\
> crm_deal_id uuid,\
> customer_crm_company_id uuid,\
> project_director_user_id uuid,\
> vaulter_drive_id uuid,\
> chatom_channel_id uuid,\
> -- Financials strictly in bigint minor units (kopeks)\
> currency_code char(3) NOT NULL DEFAULT 'RUB',\
> contract_amount_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (contract_amount_excl_vat_minor \>= 0),\
> default_vat_rate_bps smallint NOT NULL DEFAULT 2200 CHECK (default_vat_rate_bps IN (0, 500, 700, 1000, 2000, 2200)),\
> planned_start_date date,\
> planned_end_date date,\
> commissioned_at timestamptz,\
> meta_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, code),\
> CHECK (planned_end_date IS NULL OR planned_start_date IS NULL OR planned_end_date \>= planned_start_date)\
> );\
> \
> CREATE INDEX idx_cns_objects_co_status ON vert_construction.cns_objects (company_id, status);\
> CREATE INDEX idx_cns_objects_co_deal ON vert_construction.cns_objects (company_id, crm_deal_id) WHERE crm_deal_id IS NOT NULL;\
> \
> -- ============================================================================\
> -- 2. cns_wbs_nodes \[NEW/PROPOSED\] (Иерархия WBS / Статьи затрат с ltree)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_wbs_nodes (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> path ltree NOT NULL,\
> cost_code text NOT NULL,\
> title text NOT NULL,\
> cost_type text NOT NULL DEFAULT 'smr'\
> CHECK (cost_type IN ('smr', 'materials', 'equipment', 'machinery', 'subcontract', 'overhead', 'other')),\
> budget_limit_minor bigint NOT NULL DEFAULT 0 CHECK (budget_limit_minor \>= 0),\
> is_locked boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, object_id, path),\
> UNIQUE (company_id, object_id, cost_code),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_wbs_co_obj_path_gist ON vert_construction.cns_wbs_nodes USING gist (company_id, object_id, path);\
> \
> -- ============================================================================\
> -- 3. cns_intercompany_contracts \[NEW/PROPOSED\] (L2 Холдинг: Генподряд \<-\> Субподряд)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_intercompany_contracts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> counterparty_l2_company_id uuid NOT NULL,\
> counterparty_crm_company_id uuid NOT NULL, -- Logical ref crm_companies\
> role_side text NOT NULL CHECK (role_side IN ('gc', 'subcontractor')),\
> mirror_contract_id uuid, -- Logical paired UUID in sibling L2 company_id\
> contract_number text NOT NULL,\
> status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'active', 'suspended', 'closed')),\
> gc_service_fee_bps smallint NOT NULL DEFAULT 0 CHECK (gc_service_fee_bps BETWEEN 0 AND 5000),\
> retention_bps smallint NOT NULL DEFAULT 500 CHECK (retention_bps BETWEEN 0 AND 5000),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, object_id, counterparty_l2_company_id, contract_number),\
> CHECK (company_id \<\> counterparty_l2_company_id),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_ic_co_status ON vert_construction.cns_intercompany_contracts (company_id, status);\
> \
> -- ============================================================================\
> -- 4. cns_estimates (Локальные сметы ЛСР 421/пр с версионированием и иммутабельностью)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_estimates (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> estimate_code text NOT NULL,\
> title text NOT NULL,\
> version_no integer NOT NULL DEFAULT 1 CHECK (version_no \>= 1),\
> parent_estimate_id uuid,\
> method text NOT NULL CHECK (method IN ('bim_smr', 'bim_elements', 'rim')),\
> normative_base text NOT NULL CHECK (normative_base IN ('FER2001', 'TER2001', 'FSNB2022', 'COMMERCIAL')),\
> methodology_edition text NOT NULL DEFAULT '421pr_2026_01_30_42pr',\
> nr_sp_edition text NOT NULL DEFAULT '812pr_209pr_774pr_210pr_2026_10_20',\
> price_level_quarter text NOT NULL, -- e.g. '2026-Q4'\
> status text NOT NULL DEFAULT 'draft'\
> CHECK (status IN ('draft', 'importing', 'validating', 'validation_failed', 'validated', 'in_approval', 'approved_immutable', 'superseded', 'archived')),\
> source_file_node_id uuid,\
> vaulter_workbook_node_id uuid,\
> workbook_revision integer NOT NULL DEFAULT 0,\
> rounding_profile_json jsonb NOT NULL DEFAULT '{"coeff_scale":7,"qty_scale":7,"money_scale":2,"nr_sp_rate_mode":"scale_2","rounding":"HALF_UP"}'::jsonb,\
> limited_costs_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> validation_report_json jsonb,\
> direct_cur_minor bigint NOT NULL DEFAULT 0 CHECK (direct_cur_minor \>= 0),\
> fot_cur_minor bigint NOT NULL DEFAULT 0 CHECK (fot_cur_minor \>= 0),\
> nr_cur_minor bigint NOT NULL DEFAULT 0 CHECK (nr_cur_minor \>= 0),\
> sp_cur_minor bigint NOT NULL DEFAULT 0 CHECK (sp_cur_minor \>= 0),\
> limited_cur_minor bigint NOT NULL DEFAULT 0 CHECK (limited_cur_minor \>= 0),\
> total_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (total_excl_vat_minor \>= 0),\
> vat_rate_bps smallint NOT NULL DEFAULT 2200 CHECK (vat_rate_bps IN (0, 500, 700, 1000, 2000, 2200)),\
> total_vat_minor bigint NOT NULL DEFAULT 0 CHECK (total_vat_minor \>= 0),\
> total_incl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (total_incl_vat_minor \>= 0),\
> approved_by uuid,\
> approved_at timestamptz,\
> legal_hold_id uuid,\
> legal_hold_until timestamptz, -- NULL при approved_immutable на ОКС = постоянное хранение\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, object_id, estimate_code, version_no),\
> CHECK (total_incl_vat_minor = total_excl_vat_minor + total_vat_minor),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, parent_estimate_id)\
> REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_estimates_co_obj_status ON vert_construction.cns_estimates (company_id, object_id, status);\
> CREATE UNIQUE INDEX uq_cns_estimates_active_approved\
> ON vert_construction.cns_estimates (company_id, object_id, estimate_code)\
> WHERE status = 'approved_immutable';\
> \
> -- ============================================================================\
> -- 5. cns_estimate_sections (Разделы локальной сметы)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_estimate_sections (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> estimate_id uuid NOT NULL,\
> parent_section_id uuid,\
> sort_order integer NOT NULL CHECK (sort_order \>= 0),\
> code text NOT NULL,\
> title text NOT NULL,\
> subtotal_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (subtotal_excl_vat_minor \>= 0),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, estimate_id, code),\
> FOREIGN KEY (company_id, estimate_id)\
> REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, parent_section_id)\
> REFERENCES vert_construction.cns_estimate_sections (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_est_sections_co_est ON vert_construction.cns_estimate_sections (company_id, estimate_id, sort_order);\
> \
> -- ============================================================================\
> -- 6. cns_estimate_items (Позиции ЛСР 421/пр + лимит анти-переактирования)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_estimate_items (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> estimate_id uuid NOT NULL,\
> section_id uuid NOT NULL,\
> wbs_node_id uuid,\
> position_no integer NOT NULL CHECK (position_no \>= 1),\
> norm_code text NOT NULL,\
> work_type_code text, -- Шифр вида работ по 812/пр и 774/пр (e.g. Пр/812-006.1)\
> title text NOT NULL,\
> unit_name text NOT NULL,\
> qty numeric(18,4) NOT NULL CHECK (qty \>= 0),\
> approved_co_delta_qty numeric(18,4) NOT NULL DEFAULT 0, -- \[NEW/PROPOSED\] дельта утверждённых допсоглашений\
> ozp_base_minor bigint NOT NULL DEFAULT 0 CHECK (ozp_base_minor \>= 0),\
> em_base_minor bigint NOT NULL DEFAULT 0 CHECK (em_base_minor \>= 0),\
> zpm_base_minor bigint NOT NULL DEFAULT 0 CHECK (zpm_base_minor \>= 0),\
> mat_base_minor bigint NOT NULL DEFAULT 0 CHECK (mat_base_minor \>= 0),\
> ozp_cur_minor bigint NOT NULL DEFAULT 0 CHECK (ozp_cur_minor \>= 0),\
> em_cur_minor bigint NOT NULL DEFAULT 0 CHECK (em_cur_minor \>= 0),\
> zpm_cur_minor bigint NOT NULL DEFAULT 0 CHECK (zpm_cur_minor \>= 0),\
> mat_cur_minor bigint NOT NULL DEFAULT 0 CHECK (mat_cur_minor \>= 0),\
> direct_cur_minor bigint NOT NULL DEFAULT 0 CHECK (direct_cur_minor \>= 0),\
> fot_cur_minor bigint NOT NULL DEFAULT 0 CHECK (fot_cur_minor \>= 0),\
> nr_rate_base_pct numeric(7,2) NOT NULL DEFAULT 0 CHECK (nr_rate_base_pct \>= 0),\
> nr_rate_eff_pct numeric(10,7) NOT NULL DEFAULT 0 CHECK (nr_rate_eff_pct \>= 0),\
> nr_cur_minor bigint NOT NULL DEFAULT 0 CHECK (nr_cur_minor \>= 0),\
> sp_rate_base_pct numeric(7,2) NOT NULL DEFAULT 0 CHECK (sp_rate_base_pct \>= 0),\
> sp_rate_eff_pct numeric(10,7) NOT NULL DEFAULT 0 CHECK (sp_rate_eff_pct \>= 0),\
> sp_cur_minor bigint NOT NULL DEFAULT 0 CHECK (sp_cur_minor \>= 0),\
> total_cur_minor bigint NOT NULL DEFAULT 0 CHECK (total_cur_minor \>= 0),\
> unit_price_cur_minor bigint NOT NULL DEFAULT 0 CHECK (unit_price_cur_minor \>= 0),\
> labor_hours_workers numeric(18,4) NOT NULL DEFAULT 0 CHECK (labor_hours_workers \>= 0),\
> labor_hours_machinists numeric(18,4) NOT NULL DEFAULT 0 CHECK (labor_hours_machinists \>= 0),\
> sheet_row_ref text,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, estimate_id, position_no),\
> -- Strict 421/pr anti-double-counting invariants\
> CHECK (zpm_base_minor \<= em_base_minor),\
> CHECK (zpm_cur_minor \<= em_cur_minor),\
> CHECK (direct_cur_minor = ozp_cur_minor + em_cur_minor + mat_cur_minor),\
> CHECK (fot_cur_minor = ozp_cur_minor + zpm_cur_minor),\
> CHECK (total_cur_minor = direct_cur_minor + nr_cur_minor + sp_cur_minor),\
> CHECK (qty + approved_co_delta_qty \>= 0),\
> FOREIGN KEY (company_id, estimate_id)\
> REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, section_id)\
> REFERENCES vert_construction.cns_estimate_sections (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, wbs_node_id)\
> REFERENCES vert_construction.cns_wbs_nodes (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_est_items_co_est ON vert_construction.cns_estimate_items (company_id, estimate_id, position_no);\
> CREATE INDEX idx_cns_est_items_co_wbs ON vert_construction.cns_estimate_items (company_id, wbs_node_id) WHERE wbs_node_id IS NOT NULL;\
> \
> -- ============================================================================\
> -- 7. cns_estimate_resources (Ресурсы позиций ЛСР: ГЭСН / ФГИС ЦС / ГОСР / КА)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_estimate_resources (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> estimate_item_id uuid NOT NULL,\
> resource_type text NOT NULL\
> CHECK (resource_type IN ('labor', 'machinery', 'machinist', 'material', 'equipment', 'transport')),\
> ksr_code text NOT NULL,\
> title text NOT NULL,\
> unit_name text NOT NULL,\
> price_source text NOT NULL\
> CHECK (price_source IN ('fgis_cs_direct', 'fsbc_gosr', 'fsem_gosr', 'fer_base', 'ka_quote', 'commercial')),\
> norm_per_unit numeric(18,7) NOT NULL CHECK (norm_per_unit \>= 0),\
> qty_total numeric(18,7) NOT NULL CHECK (qty_total \>= 0),\
> unit_price_base_minor bigint NOT NULL DEFAULT 0 CHECK (unit_price_base_minor \>= 0),\
> index_gosr numeric(18,7) NOT NULL DEFAULT 1.0000000 CHECK (index_gosr \> 0),\
> unit_price_cur_minor bigint NOT NULL DEFAULT 0 CHECK (unit_price_cur_minor \>= 0),\
> total_cur_minor bigint NOT NULL DEFAULT 0 CHECK (total_cur_minor \>= 0),\
> ka_quote_date date,\
> ka_supplier_inn text,\
> ka_doc_node_id uuid,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> FOREIGN KEY (company_id, estimate_item_id)\
> REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_est_res_co_item ON vert_construction.cns_estimate_resources (company_id, estimate_item_id);\
> CREATE INDEX idx_cns_est_res_co_ksr ON vert_construction.cns_estimate_resources (company_id, ksr_code);\
> \
> -- ============================================================================\
> -- 8. cns_estimate_coefficients (Коэффициенты 421/пр, 812/пр, 774/пр)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_estimate_coefficients (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> estimate_id uuid NOT NULL,\
> estimate_item_id uuid,\
> apply_target text NOT NULL CHECK (apply_target IN ('ozp', 'em', 'zpm', 'mat', 'nr', 'sp', 'labor_hours', 'all')),\
> factor_value numeric(18,7) NOT NULL CHECK (factor_value \> 0),\
> title text NOT NULL,\
> legal_basis text NOT NULL,\
> sort_order integer NOT NULL DEFAULT 0,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> FOREIGN KEY (company_id, estimate_id)\
> REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, estimate_item_id)\
> REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_est_coeff_co_est ON vert_construction.cns_estimate_coefficients (company_id, estimate_id, estimate_item_id);\
> \
> -- ============================================================================\
> -- 9. cns_change_orders (Допсоглашения / Корректировки сметных объёмов)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_change_orders (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> estimate_id uuid NOT NULL,\
> co_number text NOT NULL,\
> title text NOT NULL,\
> reason_text text NOT NULL,\
> status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'in_approval', 'approved', 'rejected', 'cancelled')),\
> delta_amount_excl_vat_minor bigint NOT NULL DEFAULT 0,\
> item_deltas_json jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> process_instance_id uuid,\
> approved_doc_node_id uuid,\
> approved_by uuid,\
> approved_at timestamptz,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, object_id, co_number),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, estimate_id)\
> REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_co_co_est_status ON vert_construction.cns_change_orders (company_id, estimate_id, status);\
> \
> -- ============================================================================\
> -- 10. cns_requests (Внутренние заявки: материалы, техника, субподряд, услуги)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_requests (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> request_number text NOT NULL,\
> request_type text NOT NULL CHECK (request_type IN ('materials', 'equipment', 'subcontract', 'services')),\
> priority text NOT NULL DEFAULT 'normal' CHECK (priority IN ('low', 'normal', 'high', 'urgent')),\
> status text NOT NULL DEFAULT 'draft'\
> CHECK (status IN ('draft', 'budget_checked', 'in_approval', 'approved', 'rejected', 'partially_fulfilled', 'fulfilled', 'cancelled')),\
> needed_by_date date NOT NULL,\
> has_over_budget_items boolean NOT NULL DEFAULT false,\
> total_requested_minor bigint NOT NULL DEFAULT 0 CHECK (total_requested_minor \>= 0),\
> process_instance_id uuid,\
> commerz_order_id uuid,\
> chatom_channel_id uuid,\
> requester_user_id uuid NOT NULL,\
> notes text,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, request_number),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_requests_co_obj_status ON vert_construction.cns_requests (company_id, object_id, status);\
> \
> -- ============================================================================\
> -- 11. cns_request_items (Позиции заявки со сверкой с лимитом сметы)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_request_items (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> request_id uuid NOT NULL,\
> estimate_item_id uuid,\
> wbs_node_id uuid,\
> title text NOT NULL,\
> unit_name text NOT NULL,\
> requested_qty numeric(18,4) NOT NULL CHECK (requested_qty \> 0),\
> fulfilled_qty numeric(18,4) NOT NULL DEFAULT 0 CHECK (fulfilled_qty \>= 0),\
> unit_price_minor bigint NOT NULL DEFAULT 0 CHECK (unit_price_minor \>= 0),\
> line_total_minor bigint NOT NULL DEFAULT 0 CHECK (line_total_minor \>= 0),\
> over_budget_flag boolean NOT NULL DEFAULT false,\
> over_budget_reason text,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> CHECK (fulfilled_qty \<= requested_qty),\
> FOREIGN KEY (company_id, request_id)\
> REFERENCES vert_construction.cns_requests (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, estimate_item_id)\
> REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, wbs_node_id)\
> REFERENCES vert_construction.cns_wbs_nodes (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_req_items_co_req ON vert_construction.cns_request_items (company_id, request_id);\
> CREATE INDEX idx_cns_req_items_co_est_item ON vert_construction.cns_request_items (company_id, estimate_item_id) WHERE estimate_item_id IS NOT NULL;\
> \
> -- ============================================================================\
> -- 12. cns_work_orders (Наряды-задания для прорабов и субподрядчиков)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_work_orders (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> wbs_node_id uuid,\
> work_order_number text NOT NULL,\
> title text NOT NULL,\
> assignee_kind text NOT NULL CHECK (assignee_kind IN ('own_crew', 'external_subcontractor', 'l2_holding_subcontractor')),\
> foreman_user_id uuid,\
> contractor_crm_company_id uuid,\
> intercompany_contract_id uuid,\
> mirror_source_wo_id uuid,\
> status text NOT NULL DEFAULT 'draft'\
> CHECK (status IN ('draft', 'issued', 'accepted_by_contractor', 'in_progress', 'submitted_for_qc', 'rework_required', 'accepted', 'closed', 'cancelled')),\
> planned_start_date date NOT NULL,\
> planned_end_date date NOT NULL,\
> actual_start_date date,\
> actual_end_date date,\
> subcontract_amount_minor bigint NOT NULL DEFAULT 0 CHECK (subcontract_amount_minor \>= 0),\
> qc_checklist_json jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> tsk_task_id uuid,\
> chatom_channel_id uuid,\
> vaulter_photo_folder_id uuid,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, object_id, work_order_number),\
> CHECK (planned_end_date \>= planned_start_date),\
> CHECK (assignee_kind = 'own_crew' OR contractor_crm_company_id IS NOT NULL),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, wbs_node_id)\
> REFERENCES vert_construction.cns_wbs_nodes (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, intercompany_contract_id)\
> REFERENCES vert_construction.cns_intercompany_contracts (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_wo_co_obj_status ON vert_construction.cns_work_orders (company_id, object_id, status);\
> CREATE INDEX idx_cns_wo_co_contractor ON vert_construction.cns_work_orders (company_id, contractor_crm_company_id) WHERE contractor_crm_company_id IS NOT NULL;\
> \
> -- ============================================================================\
> -- 13. cns_works (Журнал учёта выполненных работ КС-6а)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_works (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> work_order_id uuid,\
> estimate_item_id uuid NOT NULL,\
> contractor_crm_company_id uuid,\
> work_date date NOT NULL,\
> executed_qty numeric(18,4) NOT NULL CHECK (executed_qty \> 0),\
> qc_status text NOT NULL DEFAULT 'logged' CHECK (qc_status IN ('logged', 'verified_pto', 'rejected')),\
> verified_by uuid,\
> verified_at timestamptz,\
> photo_node_ids uuid\[\] NOT NULL DEFAULT ARRAY\[\]::uuid\[\],\
> notes text,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, work_order_id)\
> REFERENCES vert_construction.cns_work_orders (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, estimate_item_id)\
> REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_works_co_obj_date ON vert_construction.cns_works (company_id, object_id, work_date);\
> CREATE INDEX idx_cns_works_co_est_item ON vert_construction.cns_works (company_id, estimate_item_id, qc_status);\
> CREATE INDEX idx_cns_works_co_contractor ON vert_construction.cns_works (company_id, contractor_crm_company_id) WHERE contractor_crm_company_id IS NOT NULL;\
> \
> -- ============================================================================\
> -- 14. cns_ks_acts (Акты КС-2 и Справки КС-3 с Legal Hold 402-ФЗ)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_ks_acts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> estimate_id uuid NOT NULL,\
> work_order_id uuid,\
> contractor_crm_company_id uuid,\
> act_kind text NOT NULL CHECK (act_kind IN ('ks2', 'ks3', 'ks2_ks3_bundle')),\
> act_direction text NOT NULL CHECK (act_direction IN ('client_outbound', 'subcontract_inbound', 'subcontract_outbound')),\
> act_number text NOT NULL,\
> act_date date NOT NULL,\
> period_from date NOT NULL,\
> period_to date NOT NULL,\
> status text NOT NULL DEFAULT 'draft'\
> CHECK (status IN ('draft', 'pending_pto_check', 'pending_sign', 'rejected_rework', 'signed_locked', 'sent_edo', 'counterparty_signed', 'disputed')),\
> period_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (period_excl_vat_minor \>= 0),\
> vat_rate_bps smallint NOT NULL DEFAULT 2200 CHECK (vat_rate_bps IN (0, 500, 700, 1000, 2000, 2200)),\
> period_vat_minor bigint NOT NULL DEFAULT 0 CHECK (period_vat_minor \>= 0),\
> period_incl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (period_incl_vat_minor \>= 0),\
> cum_since_start_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (cum_since_start_excl_vat_minor \>= 0),\
> cum_since_year_excl_vat_minor bigint NOT NULL DEFAULT 0 CHECK (cum_since_year_excl_vat_minor \>= 0),\
> retention_minor bigint NOT NULL DEFAULT 0 CHECK (retention_minor \>= 0),\
> advance_offset_minor bigint NOT NULL DEFAULT 0 CHECK (advance_offset_minor \>= 0),\
> gc_fee_minor bigint NOT NULL DEFAULT 0 CHECK (gc_fee_minor \>= 0),\
> net_payable_minor bigint NOT NULL DEFAULT 0,\
> pdf_node_id uuid,\
> xml_691_node_id uuid,\
> retention_class text NOT NULL DEFAULT 'oks_permanent'\
> CHECK (retention_class IN ('repair_5y', 'oks_permanent', 'gph_50y')),\
> legal_hold_id uuid,\
> legal_hold_until timestamptz,\
> billium_invoice_id uuid,\
> signed_by uuid,\
> signed_at timestamptz,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, object_id, act_kind, act_direction, act_number),\
> CHECK (period_to \>= period_from),\
> CHECK (period_incl_vat_minor = period_excl_vat_minor + period_vat_minor),\
> CHECK (net_payable_minor = period_incl_vat_minor - retention_minor - advance_offset_minor - gc_fee_minor),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, estimate_id)\
> REFERENCES vert_construction.cns_estimates (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, work_order_id)\
> REFERENCES vert_construction.cns_work_orders (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_ks_acts_co_est_dir_status ON vert_construction.cns_ks_acts (company_id, estimate_id, act_direction, status);\
> CREATE INDEX idx_cns_ks_acts_co_obj_period ON vert_construction.cns_ks_acts (company_id, object_id, period_to);\
> CREATE INDEX idx_cns_ks_acts_co_contractor ON vert_construction.cns_ks_acts (company_id, contractor_crm_company_id) WHERE contractor_crm_company_id IS NOT NULL;\
> \
> -- ============================================================================\
> -- 15. cns_ks_act_lines (Строки КС-2 со строгой защитой от переактирования)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_ks_act_lines (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> ks_act_id uuid NOT NULL,\
> estimate_item_id uuid NOT NULL,\
> change_order_id uuid,\
> line_no integer NOT NULL CHECK (line_no \>= 1),\
> accepted_qty numeric(18,4) NOT NULL CHECK (accepted_qty \> 0),\
> unit_price_minor bigint NOT NULL CHECK (unit_price_minor \>= 0),\
> line_total_minor bigint NOT NULL CHECK (line_total_minor \>= 0),\
> source_work_ids uuid\[\] NOT NULL DEFAULT ARRAY\[\]::uuid\[\],\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, ks_act_id, estimate_item_id),\
> FOREIGN KEY (company_id, ks_act_id)\
> REFERENCES vert_construction.cns_ks_acts (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, estimate_item_id)\
> REFERENCES vert_construction.cns_estimate_items (company_id, id) ON DELETE RESTRICT,\
> FOREIGN KEY (company_id, change_order_id)\
> REFERENCES vert_construction.cns_change_orders (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_ks_lines_co_est_item ON vert_construction.cns_ks_act_lines (company_id, estimate_item_id, ks_act_id);\
> \
> -- ============================================================================\
> -- 16. cns_external_submissions (Управляемые внешние отправки через Proxyma)\
> -- ============================================================================\
> CREATE TABLE vert_construction.cns_external_submissions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> object_id uuid NOT NULL,\
> target_entity_type text NOT NULL CHECK (target_entity_type IN ('cns_estimate', 'cns_ks_act', 'cns_work_order')),\
> target_entity_id uuid NOT NULL,\
> provider_code text NOT NULL CHECK (provider_code IN ('gge_ecpe', 'diadoc', 'sbis', 'eis_44fz', 'portal_webhook')),\
> idempotency_key text NOT NULL,\
> payload_sha256 char(64) NOT NULL CHECK (payload_sha256 ~ '^\[0-9a-f\]{64}\$'),\
> payload_blob_ref uuid NOT NULL,\
> signature_blob_ref uuid,\
> signature_cert_thumbprint text,\
> receipt_blob_ref uuid,\
> pxm_endpoint_key text NOT NULL,\
> pxm_operation_id uuid,\
> pxm_permit_id uuid,\
> external_provider_ref text,\
> status text NOT NULL DEFAULT 'draft'\
> CHECK (status IN (\
> 'draft', 'hitl_pending', 'claimed_tx', 'dispatching', 'submitted',\
> 'accepted_by_provider', 'rejected_by_provider', 'failed_retryable',\
> 'unknown_reconcile', 'reconciled_confirmed', 'reconciled_not_found'\
> )),\
> hitl_confirmation_token_hash char(64),\
> attempt_count smallint NOT NULL DEFAULT 0 CHECK (attempt_count \>= 0),\
> last_error_code text,\
> last_error_detail text,\
> submitted_at timestamptz,\
> reconciled_at timestamptz,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, id),\
> UNIQUE (company_id, idempotency_key),\
> FOREIGN KEY (company_id, object_id)\
> REFERENCES vert_construction.cns_objects (company_id, id) ON DELETE RESTRICT\
> );\
> \
> CREATE INDEX idx_cns_ext_sub_co_status ON vert_construction.cns_external_submissions (company_id, status);\
> CREATE INDEX idx_cns_ext_sub_co_target ON vert_construction.cns_external_submissions (company_id, target_entity_type, target_entity_id);\
> CREATE INDEX idx_cns_ext_sub_reconcile ON vert_construction.cns_external_submissions (company_id, updated_at)\
> WHERE status = 'unknown_reconcile';\
> \
> -- ============================================================================\
> -- CONCURRENCY-SAFE ANTI-OVERBILLING & IMMUTABILITY TRIGGERS (PG 19)\
> -- ============================================================================\
> CREATE OR REPLACE FUNCTION vert_construction.verify_ks_items_headroom(\
> p_company_id uuid,\
> p_act_direction text,\
> p_item_ids uuid\[\]\
> ) RETURNS void\
> LANGUAGE plpgsql\
> SECURITY INVOKER\
> SET search_path = pg_catalog, vert_construction\
> AS \$\$\
> DECLARE\
> v_item record;\
> v_sum_total_qty numeric(18,4);\
> v_sum_base_qty numeric(18,4);\
> v_limit_qty numeric(18,4);\
> v_has_invalid_co boolean;\
> BEGIN\
> -- Deterministic ascending lock on parent estimate items (eliminates deadlocks & write skew)\
> FOR v_item IN\
> SELECT ei.id, ei.estimate_id, ei.qty, ei.approved_co_delta_qty\
> FROM vert_construction.cns_estimate_items ei\
> WHERE ei.company_id = p_company_id\
> AND ei.id = ANY(p_item_ids)\
> ORDER BY ei.id ASC\
> FOR NO KEY UPDATE\
> LOOP\
> -- Verify every referenced change_order_id on active lines is approved and belongs to the same estimate\
> SELECT EXISTS (\
> SELECT 1\
> FROM vert_construction.cns_ks_act_lines l\
> JOIN vert_construction.cns_ks_acts a\
> ON a.company_id = l.company_id AND a.id = l.ks_act_id\
> LEFT JOIN vert_construction.cns_change_orders co\
> ON co.company_id = l.company_id AND co.id = l.change_order_id\
> WHERE l.company_id = p_company_id\
> AND l.estimate_item_id = v_item.id\
> AND a.act_direction = p_act_direction\
> AND a.status IN ('pending_sign', 'signed_locked', 'sent_edo', 'counterparty_signed')\
> AND l.change_order_id IS NOT NULL\
> AND (co.id IS NULL OR co.status \<\> 'approved' OR co.estimate_id \<\> v_item.estimate_id)\
> ) INTO v_has_invalid_co;\
> \
> IF v_has_invalid_co THEN\
> RAISE EXCEPTION\
> 'CNS_CHANGE_ORDER_NOT_APPROVED: estimate_item_id=% references unapproved or mismatched change_order_id',\
> v_item.id\
> USING ERRCODE = '23514';\
> END IF;\
> \
> -- Recompute committed + pending_sign qty AFTER acquiring row lock\
> SELECT\
> COALESCE(SUM(l.accepted_qty), 0),\
> COALESCE(SUM(l.accepted_qty) FILTER (WHERE l.change_order_id IS NULL), 0)\
> INTO v_sum_total_qty, v_sum_base_qty\
> FROM vert_construction.cns_ks_act_lines l\
> JOIN vert_construction.cns_ks_acts a\
> ON a.company_id = l.company_id AND a.id = l.ks_act_id\
> WHERE l.company_id = p_company_id\
> AND l.estimate_item_id = v_item.id\
> AND a.act_direction = p_act_direction\
> AND a.status IN ('pending_sign', 'signed_locked', 'sent_edo', 'counterparty_signed');\
> \
> -- Invariant A: Lines without change_order_id can never exceed base estimate qty\
> IF v_sum_base_qty \> v_item.qty THEN\
> RAISE EXCEPTION\
> 'CNS_CHANGE_ORDER_REQUIRED: estimate_item_id=%, base_billed_qty=%, base_qty=%',\
> v_item.id, v_sum_base_qty, v_item.qty\
> USING ERRCODE = '23514';\
> END IF;\
> \
> -- Invariant B: Total lines (base + approved CO) can never exceed base + approved_co_delta_qty\
> v_limit_qty := v_item.qty + v_item.approved_co_delta_qty;\
> IF v_sum_total_qty \> v_limit_qty THEN\
> RAISE EXCEPTION\
> 'CNS_OVERBILLING_LIMIT_EXCEEDED: estimate_item_id=%, total_billed_qty=%, allowed_limit=% (base=% + co_delta=%)',\
> v_item.id, v_sum_total_qty, v_limit_qty, v_item.qty, v_item.approved_co_delta_qty\
> USING ERRCODE = '23514';\
> END IF;\
> END LOOP;\
> END;\
> \$\$;\
> \
> -- Guard on KS-2 lines (INSERT / UPDATE / DELETE)\
> CREATE OR REPLACE FUNCTION vert_construction.trg_fn_ks_act_lines_guard()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY INVOKER\
> SET search_path = pg_catalog, vert_construction\
> AS \$\$\
> DECLARE\
> v_company_id uuid;\
> v_act_id uuid;\
> v_act record;\
> BEGIN\
> v_company_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.company_id ELSE NEW.company_id END;\
> v_act_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.ks_act_id ELSE NEW.ks_act_id END;\
> \
> SELECT status, act_direction INTO v_act\
> FROM vert_construction.cns_ks_acts\
> WHERE company_id = v_company_id AND id = v_act_id;\
> \
> IF v_act.status IN ('signed_locked', 'sent_edo', 'counterparty_signed') THEN\
> RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: cannot % lines of signed act %', TG_OP, v_act_id\
> USING ERRCODE = '55000';\
> END IF;\
> \
> IF TG_OP \<\> 'DELETE' AND v_act.status = 'pending_sign' THEN\
> PERFORM vert_construction.verify_ks_items_headroom(\
> NEW.company_id,\
> v_act.act_direction,\
> ARRAY\[NEW.estimate_item_id\]\
> );\
> END IF;\
> \
> RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;\
> END;\
> \$\$;\
> \
> CREATE TRIGGER trg_cns_ks_act_lines_anti_overbilling\
> AFTER INSERT OR UPDATE OF accepted_qty, estimate_item_id, change_order_id\
> ON vert_construction.cns_ks_act_lines\
> FOR EACH ROW\
> EXECUTE FUNCTION vert_construction.trg_fn_ks_act_lines_guard();\
> \
> CREATE TRIGGER trg_cns_ks_act_lines_delete_guard\
> BEFORE DELETE ON vert_construction.cns_ks_act_lines\
> FOR EACH ROW\
> EXECUTE FUNCTION vert_construction.trg_fn_ks_act_lines_guard();\
> \
> -- Guard on KS-2 acts status transition & Legal Hold delete protection\
> CREATE OR REPLACE FUNCTION vert_construction.trg_fn_ks_acts_guard()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY INVOKER\
> SET search_path = pg_catalog, vert_construction\
> AS \$\$\
> DECLARE\
> v_item_ids uuid\[\];\
> BEGIN\
> IF TG_OP = 'DELETE' THEN\
> IF OLD.status IN ('signed_locked', 'sent_edo', 'counterparty_signed')\
> AND (OLD.legal_hold_until IS NULL OR OLD.legal_hold_until \> now()) THEN\
> RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ: cannot delete signed KS act % under active Legal Hold', OLD.id\
> USING ERRCODE = '55000';\
> END IF;\
> RETURN OLD;\
> END IF;\
> \
> IF OLD.status IN ('signed_locked', 'sent_edo', 'counterparty_signed')\
> AND (NEW.period_excl_vat_minor \<\> OLD.period_excl_vat_minor\
> OR NEW.period_vat_minor \<\> OLD.period_vat_minor\
> OR NEW.net_payable_minor \<\> OLD.net_payable_minor\
> OR NEW.estimate_id \<\> OLD.estimate_id) THEN\
> RAISE EXCEPTION 'CNS_KS_ACT_IMMUTABLE: financial fields locked after signing for act %', OLD.id\
> USING ERRCODE = '55000';\
> END IF;\
> \
> IF NEW.status IN ('pending_sign', 'signed_locked')\
> AND OLD.status NOT IN ('pending_sign', 'signed_locked', 'sent_edo', 'counterparty_signed') THEN\
> SELECT ARRAY_AGG(DISTINCT estimate_item_id ORDER BY estimate_item_id)\
> INTO v_item_ids\
> FROM vert_construction.cns_ks_act_lines\
> WHERE company_id = NEW.company_id AND ks_act_id = NEW.id;\
> \
> IF v_item_ids IS NOT NULL AND array_length(v_item_ids, 1) \> 0 THEN\
> PERFORM vert_construction.verify_ks_items_headroom(NEW.company_id, NEW.act_direction, v_item_ids);\
> END IF;\
> END IF;\
> RETURN NEW;\
> END;\
> \$\$;\
> \
> CREATE TRIGGER trg_cns_ks_acts_status_anti_overbilling\
> AFTER UPDATE OF status, period_excl_vat_minor, period_vat_minor, net_payable_minor, estimate_id\
> ON vert_construction.cns_ks_acts\
> FOR EACH ROW\
> EXECUTE FUNCTION vert_construction.trg_fn_ks_acts_guard();\
> \
> CREATE TRIGGER trg_cns_ks_acts_delete_legal_hold\
> BEFORE DELETE ON vert_construction.cns_ks_acts\
> FOR EACH ROW\
> EXECUTE FUNCTION vert_construction.trg_fn_ks_acts_guard();\
> \
> -- Guard on approved estimates & estimate items immutability (edits MUST create version_no + 1)\
> CREATE OR REPLACE FUNCTION vert_construction.trg_fn_estimate_immutable_guard()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY INVOKER\
> SET search_path = pg_catalog, vert_construction\
> AS \$\$\
> BEGIN\
> IF TG_OP = 'DELETE' THEN\
> IF OLD.status = 'approved_immutable'\
> AND (OLD.legal_hold_until IS NULL OR OLD.legal_hold_until \> now()) THEN\
> RAISE EXCEPTION 'CNS_LEGAL_HOLD_402FZ: cannot delete approved estimate % under active Legal Hold', OLD.id\
> USING ERRCODE = '55000';\
> END IF;\
> RETURN OLD;\
> END IF;\
> \
> IF OLD.status IN ('approved_immutable', 'superseded', 'archived') THEN\
> IF NEW.status NOT IN ('superseded', 'archived')\
> OR NEW.total_excl_vat_minor \<\> OLD.total_excl_vat_minor\
> OR NEW.total_vat_minor \<\> OLD.total_vat_minor\
> OR NEW.method \<\> OLD.method THEN\
> RAISE EXCEPTION 'CNS_ESTIMATE_IMMUTABLE: approved estimate % cannot be mutated; create version+1', OLD.id\
> USING ERRCODE = '55000';\
> END IF;\
> END IF;\
> RETURN NEW;\
> END;\
> \$\$;\
> \
> CREATE TRIGGER trg_cns_estimates_immutable\
> BEFORE UPDATE OR DELETE ON vert_construction.cns_estimates\
> FOR EACH ROW\
> EXECUTE FUNCTION vert_construction.trg_fn_estimate_immutable_guard();\
> \
> CREATE OR REPLACE FUNCTION vert_construction.trg_fn_estimate_items_immutable_guard()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY INVOKER\
> SET search_path = pg_catalog, vert_construction\
> AS \$\$\
> DECLARE\
> v_status text;\
> BEGIN\
> SELECT status INTO v_status\
> FROM vert_construction.cns_estimates\
> WHERE company_id = COALESCE(NEW.company_id, OLD.company_id)\
> AND id = COALESCE(NEW.estimate_id, OLD.estimate_id);\
> \
> IF v_status IN ('approved_immutable', 'superseded', 'archived') THEN\
> IF TG_OP = 'DELETE' OR TG_OP = 'INSERT' THEN\
> RAISE EXCEPTION 'CNS_ESTIMATE_IMMUTABLE: cannot % items of approved estimate', TG_OP\
> USING ERRCODE = '55000';\
> END IF;\
> -- Only approved_co_delta_qty and updated_at may change after estimate approval\
> IF NEW.qty \<\> OLD.qty OR NEW.total_cur_minor \<\> OLD.total_cur_minor\
> OR NEW.direct_cur_minor \<\> OLD.direct_cur_minor OR NEW.norm_code \<\> OLD.norm_code THEN\
> RAISE EXCEPTION 'CNS_ESTIMATE_IMMUTABLE: item % is locked; create estimate version+1 or change_order', OLD.id\
> USING ERRCODE = '55000';\
> END IF;\
> END IF;\
> RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;\
> END;\
> \$\$;\
> \
> CREATE TRIGGER trg_cns_estimate_items_immutable\
> BEFORE INSERT OR UPDATE OR DELETE ON vert_construction.cns_estimate_items\
> FOR EACH ROW\
> EXECUTE FUNCTION vert_construction.trg_fn_estimate_items_immutable_guard();\
> \
> -- ============================================================================\
> -- ENABLE + FORCE ROW LEVEL SECURITY + InitPlan POLICIES (ALL 16 TABLES)\
> -- ============================================================================\
> DO \$\$\
> DECLARE\
> v_tbl text;\
> v_all_tables text\[\] := ARRAY\[\
> 'cns_objects', 'cns_wbs_nodes', 'cns_intercompany_contracts',\
> 'cns_estimates', 'cns_estimate_sections', 'cns_estimate_items',\
> 'cns_estimate_resources', 'cns_estimate_coefficients', 'cns_change_orders',\
> 'cns_requests', 'cns_request_items', 'cns_work_orders', 'cns_works',\
> 'cns_ks_acts', 'cns_ks_act_lines', 'cns_external_submissions'\
> \];\
> v_subcontractor_denied_tables text\[\] := ARRAY\[\
> 'cns_wbs_nodes', 'cns_intercompany_contracts',\
> 'cns_estimates', 'cns_estimate_sections', 'cns_estimate_items',\
> 'cns_estimate_resources', 'cns_estimate_coefficients', 'cns_change_orders',\
> 'cns_requests', 'cns_request_items', 'cns_external_submissions'\
> \];\
> BEGIN\
> FOREACH v_tbl IN ARRAY v_all_tables LOOP\
> EXECUTE format('ALTER TABLE vert_construction.%I ENABLE ROW LEVEL SECURITY', v_tbl);\
> EXECUTE format('ALTER TABLE vert_construction.%I FORCE ROW LEVEL SECURITY', v_tbl);\
> \
> -- Separate PERMISSIVE policies per command (zero redundant OR branches on SELECT)\
> EXECUTE format($`pol`$\
> CREATE POLICY p_l2_company_select ON vert_construction.%I\
> AS PERMISSIVE FOR SELECT TO crm_runtime\
> USING (\
> ((SELECT vert_construction.ctx_company_mode()) = 'single'\
> AND company_id = (SELECT vert_construction.ctx_company_id()))\
> OR\
> ((SELECT vert_construction.ctx_company_mode()) = 'holding_read'\
> AND company_id = ANY((SELECT vert_construction.ctx_allowed_company_ids())))\
> )\
> $`pol`$, v_tbl);\
> \
> EXECUTE format($`pol`$\
> CREATE POLICY p_l2_company_insert ON vert_construction.%I\
> AS PERMISSIVE FOR INSERT TO crm_runtime\
> WITH CHECK (company_id = (SELECT vert_construction.ctx_company_id()))\
> $`pol`$, v_tbl);\
> \
> EXECUTE format($`pol`$\
> CREATE POLICY p_l2_company_update ON vert_construction.%I\
> AS PERMISSIVE FOR UPDATE TO crm_runtime\
> USING (company_id = (SELECT vert_construction.ctx_company_id()))\
> WITH CHECK (company_id = (SELECT vert_construction.ctx_company_id()))\
> $`pol`$, v_tbl);\
> \
> EXECUTE format($`pol`$\
> CREATE POLICY p_l2_company_delete ON vert_construction.%I\
> AS PERMISSIVE FOR DELETE TO crm_runtime\
> USING (company_id = (SELECT vert_construction.ctx_company_id()))\
> $`pol`$, v_tbl);\
> END LOOP;\
> \
> -- RESTRICTIVE Policy: cns_subcontractor_viewer NEVER accesses estimates, budgets, requests, margins, external submits\
> FOREACH v_tbl IN ARRAY v_subcontractor_denied_tables LOOP\
> EXECUTE format($`pol`$\
> CREATE POLICY p_restrict_subcontractor_deny ON vert_construction.%I\
> AS RESTRICTIVE FOR ALL TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer')\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer')\
> $`pol`$, v_tbl);\
> END LOOP;\
> END;\
> \$\$;\
> \
> -- RESTRICTIVE Policies: cns_subcontractor_viewer scoped strictly to own contractor_crm_company_id (NO DELETE)\
> CREATE POLICY p_restrict_subcontractor_objects_sel ON vert_construction.cns_objects\
> AS RESTRICTIVE FOR SELECT TO crm_runtime\
> USING (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR EXISTS (\
> SELECT 1 FROM vert_construction.cns_work_orders wo\
> WHERE wo.company_id = cns_objects.company_id\
> AND wo.object_id = cns_objects.id\
> AND wo.contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id())\
> )\
> );\
> CREATE POLICY p_restrict_subcontractor_objects_ins ON vert_construction.cns_objects\
> AS RESTRICTIVE FOR INSERT TO crm_runtime\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_objects_upd ON vert_construction.cns_objects\
> AS RESTRICTIVE FOR UPDATE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer')\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_objects_del ON vert_construction.cns_objects\
> AS RESTRICTIVE FOR DELETE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> \
> CREATE POLICY p_restrict_subcontractor_wo_sel ON vert_construction.cns_work_orders\
> AS RESTRICTIVE FOR SELECT TO crm_runtime\
> USING (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id())\
> );\
> CREATE POLICY p_restrict_subcontractor_wo_ins ON vert_construction.cns_work_orders\
> AS RESTRICTIVE FOR INSERT TO crm_runtime\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_wo_upd ON vert_construction.cns_work_orders\
> AS RESTRICTIVE FOR UPDATE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer')\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_wo_del ON vert_construction.cns_work_orders\
> AS RESTRICTIVE FOR DELETE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> \
> CREATE POLICY p_restrict_subcontractor_works_sel ON vert_construction.cns_works\
> AS RESTRICTIVE FOR SELECT TO crm_runtime\
> USING (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id())\
> );\
> CREATE POLICY p_restrict_subcontractor_works_ins ON vert_construction.cns_works\
> AS RESTRICTIVE FOR INSERT TO crm_runtime\
> WITH CHECK (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id())\
> );\
> CREATE POLICY p_restrict_subcontractor_works_upd ON vert_construction.cns_works\
> AS RESTRICTIVE FOR UPDATE TO crm_runtime\
> USING (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR (contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id()) AND qc_status = 'logged')\
> )\
> WITH CHECK (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR (contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id()) AND qc_status = 'logged')\
> );\
> CREATE POLICY p_restrict_subcontractor_works_del ON vert_construction.cns_works\
> AS RESTRICTIVE FOR DELETE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> \
> CREATE POLICY p_restrict_subcontractor_ks_sel ON vert_construction.cns_ks_acts\
> AS RESTRICTIVE FOR SELECT TO crm_runtime\
> USING (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR (contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id())\
> AND act_direction IN ('subcontract_inbound', 'subcontract_outbound'))\
> );\
> CREATE POLICY p_restrict_subcontractor_ks_ins ON vert_construction.cns_ks_acts\
> AS RESTRICTIVE FOR INSERT TO crm_runtime\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_ks_upd ON vert_construction.cns_ks_acts\
> AS RESTRICTIVE FOR UPDATE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer')\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_ks_del ON vert_construction.cns_ks_acts\
> AS RESTRICTIVE FOR DELETE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> \
> CREATE POLICY p_restrict_subcontractor_ks_lines_sel ON vert_construction.cns_ks_act_lines\
> AS RESTRICTIVE FOR SELECT TO crm_runtime\
> USING (\
> (SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer'\
> OR EXISTS (\
> SELECT 1 FROM vert_construction.cns_ks_acts a\
> WHERE a.company_id = cns_ks_act_lines.company_id\
> AND a.id = cns_ks_act_lines.ks_act_id\
> AND a.contractor_crm_company_id = (SELECT vert_construction.ctx_actor_crm_company_id())\
> AND a.act_direction IN ('subcontract_inbound', 'subcontract_outbound')\
> )\
> );\
> CREATE POLICY p_restrict_subcontractor_ks_lines_ins ON vert_construction.cns_ks_act_lines\
> AS RESTRICTIVE FOR INSERT TO crm_runtime\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_ks_lines_upd ON vert_construction.cns_ks_act_lines\
> AS RESTRICTIVE FOR UPDATE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer')\
> WITH CHECK ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> CREATE POLICY p_restrict_subcontractor_ks_lines_del ON vert_construction.cns_ks_act_lines\
> AS RESTRICTIVE FOR DELETE TO crm_runtime\
> USING ((SELECT vert_construction.ctx_active_role_slug()) \<\> 'cns_subcontractor_viewer');\
> \
> -- Privileges: strictly non-owner runtime role; REVOKE TRUNCATE (TRUNCATE bypasses RLS!)\
> GRANT USAGE ON SCHEMA vert_construction TO crm_runtime;\
> GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA vert_construction TO crm_runtime;\
> REVOKE TRUNCATE ON ALL TABLES IN SCHEMA vert_construction FROM crm_runtime;\
> GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA vert_construction TO crm_runtime;

## 8. Каталог Boundary-Free MCP-инструментов construction.\* (JSON-схемы и HITL)

Инструменты публикуются через knowkit/mcp-bridge (StatelessMcpServer, протокол MCP 2026-03-26, JSON Schema 2020-12<sup>124</sup>). В inputSchema строго запрещены параметры границ (tenantId, companyId, actorId, activeRoleId) — контекст извлекается сервером из верифицированного токена и передаётся в TenantSqlTransaction. При неактивном слоте slot = 'app:construction' или отсутствии прав у active_role_id Progressive Tool Discovery скрывает инструменты из tools/list, а прямые вызовы получают isError: true (TOOL_ENTITLEMENT_DENIED). Все 4 стандартных ToolAnnotations (readOnlyHint, destructiveHint, idempotentHint, openWorldHint) указываются явно<sup>126</sup>; согласно спецификации MCP аннотации рассматриваются клиентом как подсказки риска, а реальный контроль доступа и подтверждение выполняются сервером<sup>127</sup>.

Для всех мутирующих и критических инструментов дедупликация выполняется по каноническому ключу at1:\<sha256_hex\>, вычисляемому от объекта {tool, canonical_args, company_id, actor_id, dedupe_window}, сериализованного строго по **RFC 8785 JCS** (сортировка ключей по кодовым единицам UTF-16, форматирование чисел ECMAScript Number::toString, запрет пробелов, lone surrogates и NaN/Infinity<sup>129</sup>).

### 8.1. Сводная матрица 17 инструментов construction.\*

| **\#** | **Инструмент MCP** | **Класс** | **Тарифный ключ Tariffler** | **Разрешённые active_role_id (AzGuard)** | **Аннотации (RO / Destr / Idemp / OpenW)** | **HITL & at1: Dedupe** |
|----|----|----|----|----|----|----|
| 1 | construction.objects.list | Read | vert.construction.enabled | Все (для cns_subcontractor_viewer — урезанный DTO без сумм контракта) | true / false / true / false | Нет |
| 2 | construction.objects.get_budget_summary | Read | vert.construction.enabled | project_director, pto_engineer, estimator, procurement | true / false / true / false | Нет |
| 3 | construction.work_orders.list_assigned | Read | vert.construction.enabled | Все вкл. cns_subcontractor_viewer (строго свои наряды, 0 сметных цен заказчика) | true / false / true / false | Нет |
| 4 | construction.estimates.get_validation_report | Read | vert.construction.enabled | project_director, pto_engineer, estimator | true / false / true / false | Нет |
| 5 | construction.ks_acts.get_overbilling_headroom | Read | vert.construction.enabled | project_director, pto_engineer, estimator | true / false / true / false | Нет |
| 6 | construction.normatives.search_421pr | Read (catalog_mounts) | vert.construction.enabled | project_director, pto_engineer, estimator | true / false / true / false | Нет |
| 7 | construction.requests.create_draft | Mutate | vert.construction.enabled | project_director, foreman, pto_engineer, procurement | false / false / true / false | at1: JCS |
| 8 | construction.work_orders.create_draft | Mutate | vert.construction.enabled | project_director, pto_engineer, foreman | false / false / true / false | at1: JCS |
| 9 | construction.works.log_progress | Mutate | vert.construction.enabled | foreman, pto_engineer, cns_subcontractor_viewer (только свои WO) | false / false / true / false | at1: JCS |
| 10 | construction.ks_acts.assemble_draft | Mutate | vert.construction.enabled | project_director, pto_engineer | false / false / true / false | at1: JCS |
| 11 | construction.estimates.validate_421pr | Compute-Metered | smeta_ai + smeta_runs.monthly (Class D) | project_director, estimator, pto_engineer | false / false / true / false | at1: JCS + ControLLM |
| 12 | construction.estimates.propose_repair_patch | Compute-Metered | smeta_ai + smeta_runs.monthly (Class D) | estimator, project_director | false / false / true / false | at1: JCS (только Worktree-черновик) |
| 13 | construction.estimates.apply_repair_patch | Critical High-Stake | smeta_ai | estimator, project_director | false / true / true / false | **HITL ConfirmationGate** + at1: JCS |
| 14 | construction.estimates.approve_immutable | Critical High-Stake | vert.construction.enabled | project_director | false / true / true / false | **HITL ConfirmationGate** + Legal Hold |
| 15 | construction.ks_acts.submit_for_sign | Critical High-Stake | vert.construction.enabled | project_director, pto_engineer | false / true / true / false | **HITL ConfirmationGate** + PG lock |
| 16 | construction.external.submit_package | Critical High-Stake | external_submit + GCRA | project_director, estimator | false / true / true / true | **HITL ConfirmationGate** + УКЭП .sig + Proxyma Joint Claim |
| 17 | construction.external.reconcile_submission | Critical Read-External | external_submit | project_director, estimator | false / false / true / true | Read-only сверка unknown_reconcile (без POST) |

### 8.2. Полные Boundary-Free JSON-схемы всех 17 инструментов (JSON Schema 2020-12)

> JSON
>
> {\
> "\$schema": "https://json-schema.org/draft/2020-12/schema",\
> "slot": "app:construction",\
> "mcp_protocol": "2026-03-26",\
> "tools": \[\
> {\
> "name": "construction.objects.list",\
> "title": "Список строительных объектов",\
> "annotations": { "readOnlyHint": true, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "properties": {\
> "status": { "type": "string", "enum": \["planning", "active", "suspended", "commissioned", "archived"\] },\
> "search": { "type": "string", "maxLength": 120 },\
> "limit": { "type": "integer", "minimum": 1, "maximum": 100, "default": 25 },\
> "cursor": { "type": "string", "maxLength": 128 }\
> }\
> }\
> },\
> {\
> "name": "construction.objects.get_budget_summary",\
> "title": "Сводка бюджета WBS и закрытия КС-2/КС-3 по объекту",\
> "annotations": { "readOnlyHint": true, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["object_id"\],\
> "properties": {\
> "object_id": { "type": "string", "format": "uuid" },\
> "wbs_path_prefix": { "type": "string", "pattern": "^\[A-Za-z0-9\_\]+(\\.\[A-Za-z0-9\_\]+)\*\$" }\
> }\
> }\
> },\
> {\
> "name": "construction.work_orders.list_assigned",\
> "title": "Список назначенных нарядов-заданий",\
> "annotations": { "readOnlyHint": true, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "properties": {\
> "object_id": { "type": "string", "format": "uuid" },\
> "status": { "type": "string", "enum": \["draft", "issued", "accepted_by_contractor", "in_progress", "submitted_for_qc", "rework_required", "accepted", "closed", "cancelled"\] },\
> "limit": { "type": "integer", "minimum": 1, "maximum": 100, "default": 25 },\
> "cursor": { "type": "string", "maxLength": 128 }\
> }\
> }\
> },\
> {\
> "name": "construction.estimates.get_validation_report",\
> "title": "Получить структурированный отчёт проверки сметы 421/пр",\
> "annotations": { "readOnlyHint": true, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["estimate_id"\],\
> "properties": {\
> "estimate_id": { "type": "string", "format": "uuid" },\
> "severity_filter": { "type": "string", "enum": \["all", "error", "warning"\], "default": "all" }\
> }\
> }\
> },\
> {\
> "name": "construction.ks_acts.get_overbilling_headroom",\
> "title": "Проверить допустимый остаток объёмов к актированию КС-2",\
> "annotations": { "readOnlyHint": true, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["estimate_id", "act_direction"\],\
> "properties": {\
> "estimate_id": { "type": "string", "format": "uuid" },\
> "act_direction": { "type": "string", "enum": \["client_outbound", "subcontract_inbound", "subcontract_outbound"\] },\
> "estimate_item_ids": { "type": "array", "items": { "type": "string", "format": "uuid" }, "maxItems": 200 }\
> }\
> }\
> },\
> {\
> "name": "construction.normatives.search_421pr",\
> "title": "Поиск по нормативным базам 421/пр, 812/пр, 774/пр, ФСНБ-2022, СНиП (KnowKit catalog_mounts)",\
> "annotations": { "readOnlyHint": true, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["query"\],\
> "properties": {\
> "query": { "type": "string", "minLength": 2, "maxLength": 400 },\
> "catalogs": {\
> "type": "array",\
> "items": { "type": "string", "enum": \["mnt_rf_421pr_2026", "mnt_rf_812_774_2026", "mnt_rf_fsnb2022_gesn", "mnt_rf_snip_gost"\] },\
> "maxItems": 4\
> },\
> "top_k": { "type": "integer", "minimum": 1, "maximum": 20, "default": 5 }\
> }\
> }\
> },\
> {\
> "name": "construction.requests.create_draft",\
> "title": "Создать черновик внутренней заявки со сверкой лимита сметы",\
> "annotations": { "readOnlyHint": false, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["object_id", "request_type", "needed_by_date", "items", "idempotency_nonce"\],\
> "properties": {\
> "object_id": { "type": "string", "format": "uuid" },\
> "request_type": { "type": "string", "enum": \["materials", "equipment", "subcontract", "services"\] },\
> "priority": { "type": "string", "enum": \["low", "normal", "high", "urgent"\], "default": "normal" },\
> "needed_by_date": { "type": "string", "format": "date" },\
> "idempotency_nonce": { "type": "string", "minLength": 8, "maxLength": 64 },\
> "items": {\
> "type": "array",\
> "minItems": 1,\
> "maxItems": 100,\
> "items": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["title", "unit_name", "requested_qty", "unit_price_minor"\],\
> "properties": {\
> "estimate_item_id": { "type": "string", "format": "uuid" },\
> "wbs_node_id": { "type": "string", "format": "uuid" },\
> "title": { "type": "string", "minLength": 1, "maxLength": 300 },\
> "unit_name": { "type": "string", "minLength": 1, "maxLength": 32 },\
> "requested_qty": { "type": "string", "pattern": "^\[0-9\]{1,14}(\\.\[0-9\]{1,4})?\$" },\
> "unit_price_minor": { "type": "integer", "minimum": 0 }\
> }\
> }\
> }\
> }\
> }\
> },\
> {\
> "name": "construction.work_orders.create_draft",\
> "title": "Создать черновик наряда-задания бригаде или субподрядчику",\
> "annotations": { "readOnlyHint": false, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["object_id", "title", "assignee_kind", "planned_start_date", "planned_end_date", "idempotency_nonce"\],\
> "properties": {\
> "object_id": { "type": "string", "format": "uuid" },\
> "wbs_node_id": { "type": "string", "format": "uuid" },\
> "title": { "type": "string", "minLength": 2, "maxLength": 300 },\
> "assignee_kind": { "type": "string", "enum": \["own_crew", "external_subcontractor", "l2_holding_subcontractor"\] },\
> "contractor_crm_company_id": { "type": "string", "format": "uuid" },\
> "intercompany_contract_id": { "type": "string", "format": "uuid" },\
> "planned_start_date": { "type": "string", "format": "date" },\
> "planned_end_date": { "type": "string", "format": "date" },\
> "subcontract_amount_minor": { "type": "integer", "minimum": 0, "default": 0 },\
> "idempotency_nonce": { "type": "string", "minLength": 8, "maxLength": 64 }\
> }\
> }\
> },\
> {\
> "name": "construction.works.log_progress",\
> "title": "Зафиксировать выполненный объём работ в журнале КС-6а",\
> "annotations": { "readOnlyHint": false, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["object_id", "estimate_item_id", "work_date", "executed_qty", "idempotency_nonce"\],\
> "properties": {\
> "object_id": { "type": "string", "format": "uuid" },\
> "work_order_id": { "type": "string", "format": "uuid" },\
> "estimate_item_id": { "type": "string", "format": "uuid" },\
> "work_date": { "type": "string", "format": "date" },\
> "executed_qty": { "type": "string", "pattern": "^\[0-9\]{1,14}(\\.\[0-9\]{1,4})?\$" },\
> "photo_node_ids": { "type": "array", "items": { "type": "string", "format": "uuid" }, "maxItems": 30 },\
> "notes": { "type": "string", "maxLength": 1000 },\
> "idempotency_nonce": { "type": "string", "minLength": 8, "maxLength": 64 }\
> }\
> }\
> },\
> {\
> "name": "construction.ks_acts.assemble_draft",\
> "title": "Собрать черновик КС-2 / КС-3 из проверенных записей КС-6а",\
> "annotations": { "readOnlyHint": false, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["object_id", "estimate_id", "act_kind", "act_direction", "period_from", "period_to", "work_ids", "idempotency_nonce"\],\
> "properties": {\
> "object_id": { "type": "string", "format": "uuid" },\
> "estimate_id": { "type": "string", "format": "uuid" },\
> "work_order_id": { "type": "string", "format": "uuid" },\
> "act_kind": { "type": "string", "enum": \["ks2", "ks3", "ks2_ks3_bundle"\] },\
> "act_direction": { "type": "string", "enum": \["client_outbound", "subcontract_inbound", "subcontract_outbound"\] },\
> "period_from": { "type": "string", "format": "date" },\
> "period_to": { "type": "string", "format": "date" },\
> "work_ids": { "type": "array", "minItems": 1, "maxItems": 500, "items": { "type": "string", "format": "uuid" } },\
> "retention_bps": { "type": "integer", "minimum": 0, "maximum": 5000, "default": 500 },\
> "advance_offset_minor": { "type": "integer", "minimum": 0, "default": 0 },\
> "gc_fee_bps": { "type": "integer", "minimum": 0, "maximum": 5000, "default": 0 },\
> "idempotency_nonce": { "type": "string", "minLength": 8, "maxLength": 64 }\
> }\
> }\
> },\
> {\
> "name": "construction.estimates.validate_421pr",\
> "title": "Проверить смету по Методике Минстроя 421/пр (AgentHub Rust)",\
> "annotations": { "readOnlyHint": false, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["estimate_id"\],\
> "properties": {\
> "estimate_id": { "type": "string", "format": "uuid" },\
> "check_ka_quote_freshness": { "type": "boolean", "default": true },\
> "strict_nr_sp_edition": {\
> "type": "string",\
> "enum": \["812pr_209pr_774pr_210pr_2026_10_20", "812pr_774pr_legacy"\],\
> "default": "812pr_209pr_774pr_210pr_2026_10_20"\
> }\
> }\
> }\
> },\
> {\
> "name": "construction.estimates.propose_repair_patch",\
> "title": "Сформировать HITL-предложение ремонта сметы в Worktree vaulter-sheets",\
> "annotations": { "readOnlyHint": false, "destructiveHint": false, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["estimate_id", "finding_ids"\],\
> "properties": {\
> "estimate_id": { "type": "string", "format": "uuid" },\
> "finding_ids": { "type": "array", "minItems": 1, "maxItems": 200, "items": { "type": "string", "maxLength": 64 } },\
> "allow_structural_row_ops": { "type": "boolean", "default": false }\
> }\
> }\
> },\
> {\
> "name": "construction.estimates.apply_repair_patch",\
> "title": "Применить утверждённый HITL-патч ремонта сметы в vaulter-sheets",\
> "annotations": { "readOnlyHint": false, "destructiveHint": true, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["estimate_id", "patch_id", "expected_workbook_revision", "hitl_confirmation_token"\],\
> "properties": {\
> "estimate_id": { "type": "string", "format": "uuid" },\
> "patch_id": { "type": "string", "format": "uuid" },\
> "expected_workbook_revision": { "type": "integer", "minimum": 0 },\
> "hitl_confirmation_token": { "type": "string", "minLength": 32, "maxLength": 256 }\
> }\
> }\
> },\
> {\
> "name": "construction.estimates.approve_immutable",\
> "title": "Утвердить смету (иммутабельная фиксация + Legal Hold 402-ФЗ)",\
> "annotations": { "readOnlyHint": false, "destructiveHint": true, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["estimate_id", "expected_total_incl_vat_minor", "hitl_confirmation_token"\],\
> "properties": {\
> "estimate_id": { "type": "string", "format": "uuid" },\
> "expected_total_incl_vat_minor": { "type": "integer", "minimum": 0 },\
> "hitl_confirmation_token": { "type": "string", "minLength": 32, "maxLength": 256 }\
> }\
> }\
> },\
> {\
> "name": "construction.ks_acts.submit_for_sign",\
> "title": "Перевести акт КС-2/КС-3 на подписание с транзакционной блокировкой переактирования",\
> "annotations": { "readOnlyHint": false, "destructiveHint": true, "idempotentHint": true, "openWorldHint": false },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["ks_act_id", "expected_net_payable_minor", "hitl_confirmation_token"\],\
> "properties": {\
> "ks_act_id": { "type": "string", "format": "uuid" },\
> "expected_net_payable_minor": { "type": "integer" },\
> "hitl_confirmation_token": { "type": "string", "minLength": 32, "maxLength": 256 }\
> }\
> }\
> },\
> {\
> "name": "construction.external.submit_package",\
> "title": "Отправить подписанный УКЭП пакет в ЭДО / ГГЭ / ЕИС через Proxyma Joint Claim",\
> "annotations": { "readOnlyHint": false, "destructiveHint": true, "idempotentHint": true, "openWorldHint": true },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["submission_id", "expected_payload_sha256", "hitl_confirmation_token"\],\
> "properties": {\
> "submission_id": { "type": "string", "format": "uuid" },\
> "expected_payload_sha256": { "type": "string", "pattern": "^\[0-9a-f\]{64}\$" },\
> "hitl_confirmation_token": { "type": "string", "minLength": 32, "maxLength": 256 }\
> }\
> }\
> },\
> {\
> "name": "construction.external.reconcile_submission",\
> "title": "Сверить статус отправки в состоянии unknown_reconcile (read-only, без POST)",\
> "annotations": { "readOnlyHint": false, "destructiveHint": false, "idempotentHint": true, "openWorldHint": true },\
> "inputSchema": {\
> "type": "object",\
> "additionalProperties": false,\
> "required": \["submission_id"\],\
> "properties": {\
> "submission_id": { "type": "string", "format": "uuid" }\
> }\
> }\
> }\
> \]\
> }

## 9. Матрица граничных случаев, отказов, upstream-PR и CI-гейтов

### 9.1. Обязательная матрица 10 граничных и производственных сценариев

| **\#** | **Сценарий / Отказ** | **Инженерное решение в VerticalHost / vert_construction** | **Верифицируемый исход** |
|----|----|----|----|
| **1** | **Два инженера ПТО одновременно переводят два разных КС-2 по одной смете в pending_sign/signed, суммарно превышая cns_estimate_items.qty** | Триггер trg_cns_ks_acts_status_anti_overbilling вызывает verify_ks_items_headroom(), который захватывает строки cns_estimate_items строго по ORDER BY id ASC FOR NO KEY UPDATE до вычисления SUM(accepted_qty) и раздельно проверяет v_sum_base_qty \<= qty и v_sum_total_qty \<= qty + approved_co_delta_qty. | TX1 фиксируется; TX2 ждёт на блокировке, в READ COMMITTED видит коммит TX1 и падает с SQLSTATE 23514 (CNS_OVERBILLING_LIMIT_EXCEEDED или CNS_CHANGE_ORDER_REQUIRED, HTTP 409). 0 race condition, 0 deadlock. |
| **2** | **Истечение/отключение slot = 'app:construction' (onDisable()) при открытых согласованиях DynamicProcesses, нарядах Tasks и чатах Chatom** | onDisable() фиксирует mod_modules.state = 'disabled' (meta.lifecycle_phase = 'disabled_readonly'), переводит открытые процессы DynamicProcesses в frozen_by_module_disable (снимая таймеры WakeupDriver), переводит задачи и каналы в read-only и скрывает MCP construction.\*. | Ядро CRM отображает исторические ссылки через VerticalTombstoneResolver без HTTP 500; POST /api/v1/apps/construction/\* → 403 FeatureDisabled; файлы в Vaulter доступны read-only; 0 DROP TABLE. |
| **3** | **Запрос onPurge() при наличии в Vaulter подписанных КС-2/КС-3 или утверждённых смет под Legal Hold 402-ФЗ** | onArchive() вызывает Vaulter NodeDeletionGuard::evaluateHoldBatch() + проверяет активные legal_hold_until в cns_ks_acts и cns_estimates; на уровне БД дополнительно стоят BEFORE DELETE триггеры trg_cns_ks_acts_delete_legal_hold и trg_cns_estimates_immutable. | Vaulter возвращает **HTTP 423 Locked** со списком защищённых узлов (ст. 29 402-ФЗ / Приказ № 236); модуль откатывается в disabled_readonly, событие фиксируется в mod_lifecycle_log, 0 удалённых файлов и строк. |
| **4** | **Пользователь с active_role_id = cns_subcontractor_viewer пытается получить смету заказчика или маржу генподрядчика через REST, Vaulter, Chatom или MCP** | Четырёхконтурная защита: (1) PG 19 RESTRICTIVE RLS запрещает ALL на cns_estimates\*, cns_wbs_nodes, cns_requests\* и фильтрует cns_work_orders/cns_works/cns_ks_acts строго по contractor_crm_company_id (с полным запретом DELETE); (2) Vaulter ACL открывает только папку /04_Фотофиксация/WO-\<id\>; (3) Chatom ACL пускает только в чат назначенного наряда; (4) KnowKit скрывает сметные/финансовые MCP-инструменты. | REST → 403/пустой набор; прямой SQL под crm_runtime с flexcrm.active_role_slug='cns_subcontractor_viewer' возвращает 0 строк cns_estimates; Vaulter /02_Сметы → 403; MCP construction.estimates.\* → TOOL_ENTITLEMENT_DENIED. |
| **5** | **Загрузка .xlsx/.gge с повреждёнными формулами 812/пр и 774/пр, CWE-1236 formula injection или XXE/ZIP-бомбой** | Парсинг выполняется в AgentHub внутри bwrap --unshare-all --unshare-net --seccomp (RAM 256 MiB, лимит распаковки 64 MiB, ratio ≤100:1), quick-xml блокирует \<!DOCTYPE/\<!ENTITY<sup>99</sup>, сканер CWE-1236 блокирует опасные формулы (=, +, -, @, WEBSERVICE, DDE)<sup>101</sup>. | ZIP-бомба и XXE отвергаются с 422 Unprocessable Entity до аллокации памяти; нарушения 812/пр и 774/пр попадают в validation_report_json; CSV-экспорт vaulter-sheets экранирует рискованные префиксы апострофом '. |
| **6** | **Применение AI-патча SmetaRepairExecutor к таблице vaulter-sheets с условным форматированием (Conditional Formatting Shift Gate в Univer 1.5.2)** | Правящие ячейки патчи идут через SetRangeValues (≤2 500 ячеек/батч, сетка не сдвигается). Структурные вставки строк проходят через CF-Safe Worktree Protocol: снимок getConditionalFormattingRules() → пересчёт смещений через RefRange → мутация строк → восстановление setConditionalFormattingRule() → HITL-подтверждение<sup>104</sup>. | Правила условного форматирования не фрагментируются и сохраняют корректные относительные формулы; при превышении 32 MiB snapshot или конфликте expected_workbook_revision патч безопасно отклоняется. |
| **7** | **Сетевой таймаут Proxyma после pxm_permits = authorized при отправке .gge в ГГЭ / КС-2 в Диадок или СБИС** | PhysicalHttpTransport (без авто-ретраев) фиксирует таймаут → pxm_permits = 'unknown_after_authorization', cns_external_submissions = 'unknown_reconcile'. Конечный автомат жёстко блокирует автоматический повторный POST. | Воркер reconcile_proxyma_submission выполняет read-only сверку (GetMessage / СБИС.СписокИзменений) по idempotency_key: при нахождении документа архивирует receipt_blob_ref в Vaulter и переводит в submitted без дубликата у провайдера; при доказанном отсутствии → reconciled_not_found. |
| **8** | **L2-холдинг: Компания А (Генподрядчик) выдаёт наряд и принимает КС-2 от Компании Б (внутренний субподрядчик в той же acc\_\<hex\>) без нарушения ENABLE + FORCE RLS** | Dual-Projection Intercompany Mirroring через cns_intercompany_contracts \[NEW/PROPOSED\] + транзакционный outbox: выдача наряда в company_id = A материализует очищенный зеркальный наряд в company_id = B (только субподрядные расценки); КС-2 Компании Б зеркалируется в subcontract_inbound Компании А. | Все пользовательские запросы выполняются строго под flexcrm.company_id своей компании без BYPASSRLS; строки сметы заказчика Компании А физически недоступны в company_id = B; ПТО Компании А принимает субподрядный КС-2 в своём RLS-контуре. |
| **9** | **Повторное включение app:construction через 6 месяцев после 3 миграций и обновления шаблонов ролей/процессов (onUpgrade)** | Аддитивные миграции уже применены к vert_construction флотом cp_fleet_migrations. При re-enable VerticalHost сравнивает meta.disabled_at_version с текущей версией и запускает upgrading → onUpgrade(). | Идемпотентный data-backfill без DDL, генерация неразрушающего RoleUpgradeNotice для кастомных ролей, загрузка новых шаблонов DynamicProcesses строго в draft (#23), переход в enabled. |
| **10** | **Zero-downtime вынос переросшей вертикали modules/verticals/Construction из apps/crm-core в контейнер apps/vertical-construction** | Пятишаговый cutover: (1) сборка и прогрев apps/vertical-construction с общим SDK VerticalHost, подключённого к тем же PG 19 acc\_\<hex\>, Redis и Wire-клиентам; (2) запуск воркеров vert_construction\_\* в новом контейнере и drain/остановка этих очередей в crm-core; (3) канареечное переключение Ingress /api/v1/apps/construction/\* (1% → 10% → 100%) без репликации БД; (4) переключение upstream-роутинга knowkit/mcp-bridge для construction.\*; (5) удаление пакета из образа crm-core и пересборка bootstrap/cache/modules.php. | 0 секунд простоя, 0 миграции или репликации БД, мгновенный rollback на шаге 3 переключением Ingress обратно на crm-core. |

### 9.2. Разделение доработок: продуктово-нейтральные \[UPSTREAM PR\] vs код modules/verticals/Construction

Ни один \[UPSTREAM PR\] не имеет права содержать упоминания строительства (cns\_\*, smeta, ks2, 421/пр), что автоматически блокируется гейтом ChassisProductLiteralTest.

| **Компонент / Пакет** | **Классификация** | **Конкретный объём доработки (Product-Neutral SPI / Domain Impl)** |
|----|----|----|
| **vaulter** (apps/office-files) | **\[UPSTREAM PR\]** | Реализовать NodeDeletionGuard SPI (реестр v_legal_holds с retention_until NULL\|timestamptz, legal_basis, owner_module), возврат HTTP 423 Locked на DELETE/purge защищённых узлов и batch-endpoint evaluateHoldBatch(). |
| **vaulter-sheets** (apps/office-files) | **\[UPSTREAM PR\]** | \(1\) Реализовать фоновый проектор WorkbookSnapshot → 7 таблиц v_sheets_projection\_\*; (2) добавить CWE-1236 нейтрализацию ('-экранирование ведущих =, +, -, @, \t, \r) в CSV-экспортёр<sup>102</sup>; (3) реализовать CF-Safe Worktree Batch Helper с RefRange-сдвигом условного форматирования для структурных мутаций Univer 1.5.2<sup>104</sup>. |
| **vaulter-editor-pro / DocumentTemplates** | **\[UPSTREAM PR\]** | Добавить продуктово-нейтральный PdfRenderDriver SPI (конвертация DOCX-шаблонов с табличными merge-строками в PDF/A-1b) для печатных форм (КС-2/КС-3 и иных вертикальных документов). |
| **axiomasoft/proxyma-core** | **\[UPSTREAM PR\]** | \(1\) Квалификация совместимости с PHP 8.6 + PG 19 + Packman 0.1.2 (Phase 0); (2) снять блокировку и реализовать проверку pinnedCertificateSha256 (SPKI/leaf SHA-256 pinning); (3) поддержать origin_bundles для пользовательских CA-цепочек (Russian Trusted Root CA) и mTLS proxy_bundles для ГОСТ TLS egress-шлюза. |
| **axiomasoft/packman-modules** | **\[UPSTREAM PR\]** | Добавить батчевый очиститель ModRecordsReversePurger (ORDER BY seq DESC LIMIT 500) и валидацию ключа meta.lifecycle_phase в DatabaseModuleLifecycle. |
| **modules/verticals/Construction** | **Хостовый код вертикали** | Реализация VerticalModuleContract (ConstructionVerticalModule), PG 19 SchemaSet (vert_construction, 16 таблиц + триггеры + RLS), 5 конечных автоматов (StateMachine::fire), калькулятор 421/пр + оркестратор AgentHub (SmetaValidator/SmetaGuardrail/SmetaRepairExecutor), мапперы .gge v3.01 / ФНС ЕД-7-26/691@ / Диадок / СБИС / ЕИС, 17 MCP-инструментов construction.\*, 6 стартовых ролей AzGuard и черновики DynamicProcesses. |

### 9.3. Исполнимый план приёмки для спецификаций domains/06, 04-AI-MCP и карточек Phase 09

1.  **Phase 0 (Предрелизные \[UPSTREAM PR\]):** закрыть квалификацию proxyma-core на PHP 8.6 / PG 19 / Packman 0.1.2 и pinnedCertificateSha256, реализовать vaulter NodeDeletionGuard (HTTP 423), фоновый проектор v_sheets_projection\_\* + CWE-1236 + CF-Safe Worktree в vaulter-sheets, а также PdfRenderDriver SPI в DocumentTemplates.

2.  **Phase 09.1 (VerticalHost):** реализовать VerticalModuleContract, VerticalTombstoneResolver, машину состояний DatabaseModuleLifecycle и активировать все 6 блокирующих CI-гейтов (ChassisProductLiteralTest, Horizontal Deptrac, гейт V3, RLS Audit, Packman Gate, Boundary-Free MCP / No-IO-in-TX).

3.  **Phase 09.2 (vert_construction Core & KS-2/KS-3):** накатить DDL 16 таблиц в Golden Template DB и cp_fleet_migrations, выполнить конкурентный стресс-тест анти-переактирования (50 параллельных соединений на 1 estimate_item_id → 0 переактирований и 0 deadlocks), сквозной тест 4-контурной изоляции cns_subcontractor_viewer и тест L2-холдинга Компания А ↔ Компания Б.

4.  **Phase 09.3 (Сметы 421/пр и AI):** подключить KnowKit catalog_mounts, верифицировать тест-векторы БИМ (2 911 264.59 ₽) и РИМ (2 648 623.23 ₽) в AgentHub bwrap с точностью до копейки, протестировать HITL-патч поверх таблицы с условным форматированием и негативные security-тесты (XXE, ZIP-бомба, CWE-1236).

5.  **Phase 09.4 (Proxyma & MCP):** сконфигурировать маршруты Диадок/СБИС/ЕЦПЭ/ЕИС (вкл. GCRA 10 req/min для СБИС и Russian Trusted Root CA / ГОСТ TLS-шлюз), провести chaos-тест разрыва TCP после pxm_permits = authorized с разрешением unknown_reconcile без дубликата документа и верифицировать Progressive Tool Discovery + at1: RFC 8785 JCS дедупликацию всех 17 MCP-инструментов construction.\*.

#### Источники

1.  Приказ Минстроя России от 04.08.2020 N 421/пр (ред. от 30.01, [<u>https://www.consultant.ru/document/cons_doc_LAW_362957/</u>](https://www.consultant.ru/document/cons_doc_LAW_362957/)

2.  Обновили методику определения сметной стоимости 421/пр, [<u>https://vk.ru/wall-225686809_5465</u>](https://vk.ru/wall-225686809_5465)

3.  [<u>https://pravo.ppt.ru/prikaz/minstroy/n-42-pr-325775</u>](https://pravo.ppt.ru/prikaz/minstroy/n-42-pr-325775)

4.  Внесены изменения в две Методики: №812/пр по НР и №774/пр, [<u>https://m.vk.ru/wall-220694116_1529</u>](https://m.vk.ru/wall-220694116_1529)

5.  Минстрой обновил нормативы накладных расходов и сметной, [<u>https://m.vk.ru/wall-60758912_100002</u>](https://m.vk.ru/wall-60758912_100002)

6.  [<u>https://pravo.ppt.ru/prikaz/minstroy/n-209-pr-357229</u>](https://pravo.ppt.ru/prikaz/minstroy/n-209-pr-357229)

7.  Разъясняем изменения по налогу на добавленную стоимость с, [<u>https://www.nalog.gov.ru/rn27/news/tax_doc_news/16587614/</u>](https://www.nalog.gov.ru/rn27/news/tax_doc_news/16587614/)

8.  Как учитывать переход на ставку НДС 22% с 2026 года по, [<u>https://xn--80afxmcrip.xn--p1ai/novosti/kak-uchityvat-perekhod-na-stavku-nds-22-s-2026-goda-po-dlyashchimsya-dogovoram/</u>](https://xn--80afxmcrip.xn--p1ai/novosti/kak-uchityvat-perekhod-na-stavku-nds-22-s-2026-goda-po-dlyashchimsya-dogovoram/)

9.  Локальная смета РИМ. Версия 3.01 XML Schema Documentation, [<u>https://xsd.grandsmeta.ru/gge/version3/ls_rim_301/</u>](https://xsd.grandsmeta.ru/gge/version3/ls_rim_301/)

10. Локальная смета. Формат GGE 3.01 XML Schema Documentation, [<u>https://xsd.grandsmeta.ru/gge/version3/ls_bim_301/</u>](https://xsd.grandsmeta.ru/gge/version3/ls_bim_301/)

11. Что нового - Смета - Багира, [<u>https://sbagira.ru/help/index.php?f=whatsnew.htm</u>](https://sbagira.ru/help/index.php?f=whatsnew.htm)

12. Акт приемки выполненных работ КС-2 — Диадок, [<u>https://www.diadoc.ru/docs/forms/ks-2</u>](https://www.diadoc.ru/docs/forms/ks-2)

13. [<u>https://www.diadoc.ru/docs/forms/ks-2/structure/94</u>](https://www.diadoc.ru/docs/forms/ks-2/structure/94)

14. Срок хранения КС-2 и КС-3 в 2026 году: нормы для заказчика и, [<u>https://www.business.ru/article/7875-srok-hraneniya-ks-2-i-ks-3-v-organizacii-normativy-2026-goda-dlya-zakazchika-podryadchika-i-subpodryadchika-statbru</u>](https://www.business.ru/article/7875-srok-hraneniya-ks-2-i-ks-3-v-organizacii-normativy-2026-goda-dlya-zakazchika-podryadchika-i-subpodryadchika-statbru)

15. Сроки хранения документов: справочник и таблица 2026, [<u>https://www.archivarius.ru/stati/sroki-hraneniya-dokumentov-polnyj-spravochnik-i-tablitsa-na-2026-god/</u>](https://www.archivarius.ru/stati/sroki-hraneniya-dokumentov-polnyj-spravochnik-i-tablitsa-na-2026-god/)

16. I benchmarked Laravel's two main module systems. The result, [<u>https://www.reddit.com/r/laravel/comments/1t0pcbe/i_benchmarked_laravels_two_main_module_systems/</u>](https://www.reddit.com/r/laravel/comments/1t0pcbe/i_benchmarked_laravels_two_main_module_systems/)

17. happenv-com/laravel-queue-prefork - Packalyst, [<u>https://packalyst.com/packages/package/happenv-com/laravel-queue-prefork</u>](https://packalyst.com/packages/package/happenv-com/laravel-queue-prefork)

18. Odoo Custom Module: A Safe Lifecycle Guide - atdev.blog, [<u>https://atdev.blog/en/blog/odoo-custom-module-safe-lifecycle</u>](https://atdev.blog/en/blog/odoo-custom-module-safe-lifecycle)

19. \[13.0\] ir.model.data for mixin field not created · Issue \#49354 · odoo, [<u>https://github.com/odoo/odoo/issues/49354</u>](https://github.com/odoo/odoo/issues/49354)

20. Why Hire Odoo Developers to Streamline ERP Workflows and, [<u>https://thedatascientist.com/why-hire-odoo-developers-to-streamline-your-erp-and-workflows/</u>](https://thedatascientist.com/why-hire-odoo-developers-to-streamline-your-erp-and-workflows/)

21. Namespaces for Second-Generation Managed Packages, [<u>https://developer.salesforce.com/docs/platform/pkg2-dev/guide/sfdx-dev-dev2gp-plan-namespaces.html</u>](https://developer.salesforce.com/docs/platform/pkg2-dev/guide/sfdx-dev-dev2gp-plan-namespaces.html)

22. Salesforce 1GP vs 2GP: Key Differences & Migration Guide 2025, [<u>https://aquiva.com/blog/why-migrate-1gp-and-2gp-managed-packages-and-how-to-prepare-for-it</u>](https://aquiva.com/blog/why-migrate-1gp-and-2gp-managed-packages-and-how-to-prepare-for-it)

23. Классы::TypeTable - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/api_d7/bitrix/crm/dynamic/lib/typetable.php</u>](https://dev.1c-bitrix.ru/api_d7/bitrix/crm/dynamic/lib/typetable.php)

24. Разработка кастомных разделов Битрикс24 под ключ \| TRUETECH, [<u>https://truetech.by/websites-bitrix-bitrix24/services/portal/razrabotka-kastomnykh-razdelov-bitriks24.html</u>](https://truetech.by/websites-bitrix-bitrix24/services/portal/razrabotka-kastomnykh-razdelov-bitriks24.html)

25. How to Fix Odoo Module Dependency Error in Odoo (Complete Guide), [<u>https://www.dasolo.ai/blog/odoo-error-solutions-library-4/odoo-modulabhaengigkeitsfehler-beheben-76</u>](https://www.dasolo.ai/blog/odoo-error-solutions-library-4/odoo-modulabhaengigkeitsfehler-beheben-76)

26. Module Dependency Graph \| Odoo Apps Store, [<u>https://apps.odoo.com/apps/modules/18.0/module_dependency_graph</u>](https://apps.odoo.com/apps/modules/18.0/module_dependency_graph)

27. Getting error of dependencies while uninstalling / upgrading module.., [<u>https://www.odoo.com/forum/help-1/getting-error-of-dependencies-while-uninstalling-upgrading-module-36148</u>](https://www.odoo.com/forum/help-1/getting-error-of-dependencies-while-uninstalling-upgrading-module-36148)

28. Second-Generation Managed Packaging Developer Guide, [<u>https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/pkg2_dev.pdf</u>](https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/pkg2_dev.pdf)

29. Настройка смарт-процессов в Битрикс24 - CRM Academy, [<u>https://crmacademy.ru/blog/smart-processy-v-bitriks24</u>](https://crmacademy.ru/blog/smart-processy-v-bitriks24)

30. Slow Deletes on Large Relational Models - Odoo, [<u>https://www.odoo.com/forum/help-1/odoo-performance-discussion-slow-deletes-on-large-relational-models-301821</u>](https://www.odoo.com/forum/help-1/odoo-performance-discussion-slow-deletes-on-large-relational-models-301821)

31. Is there way to deprecate a released version of 2GP managed, [<u>https://salesforce.stackexchange.com/questions/432992/is-there-way-to-deprecate-a-released-version-of-2gp-managed-package</u>](https://salesforce.stackexchange.com/questions/432992/is-there-way-to-deprecate-a-released-version-of-2gp-managed-package)

32. Execution Governors and Limits \| Apex Developer Guide, [<u>https://developer.salesforce.com/docs/platform/apex-dev/references/apex-dev/apex-gov-limits.html</u>](https://developer.salesforce.com/docs/platform/apex-dev/references/apex-dev/apex-gov-limits.html)

33. Salesforce CPQ (Managed Package): 'Apex Governor Limit' errors, [<u>https://help.salesforce.com/s/articleView?id=000383150&language=en_US&type=1</u>](https://help.salesforce.com/s/articleView?id=000383150&language=en_US&type=1)

34. Transactional governor limits and managed packages, [<u>https://salesforce.stackexchange.com/questions/233164/transactional-governor-limits-and-managed-packages</u>](https://salesforce.stackexchange.com/questions/233164/transactional-governor-limits-and-managed-packages)

35. What is Governor Limits in Salesforce? - Intellipaat, [<u>https://intellipaat.com/blog/tutorial/salesforce-tutorial/governor-limits-in-salesforce/</u>](https://intellipaat.com/blog/tutorial/salesforce-tutorial/governor-limits-in-salesforce/)

36. Лимиты REST API \| REST API Битрикс24 и приложения для Маркет, [<u>https://apidocs.bitrix24.ru/settings/performance/limits.html</u>](https://apidocs.bitrix24.ru/settings/performance/limits.html)

37. REST API Limits \| Bitrix24 REST API and Marketplace Applications, [<u>https://apidocs.bitrix24.com/limits.html</u>](https://apidocs.bitrix24.com/limits.html)

38. The 15 Best Construction Management Software Tools in 2026, [<u>https://www.planradar.com/us/the-15-best-construction-management-software-tools-in-2026-compared-honestly/</u>](https://www.planradar.com/us/the-15-best-construction-management-software-tools-in-2026-compared-honestly/)

39. Procore vs PlanRadar: Which Fits GCC Contractors?, [<u>https://gftsys.com/construction-technology/procore-vs-planradar/</u>](https://gftsys.com/construction-technology/procore-vs-planradar/)

40. Buildertrend vs. Procore: Best Fit for Trade Contractors - Fieldwire, [<u>https://www.fieldwire.com/blog/buildertrend-vs-procore/</u>](https://www.fieldwire.com/blog/buildertrend-vs-procore/)

41. Электронное актирование в ЕИС по 44‑ФЗ - СБИС, [<u>https://saby.ru/articles/tenders/elektronnoe_aktirovanie_v_eis</u>](https://saby.ru/articles/tenders/elektronnoe_aktirovanie_v_eis)

42. Об утверждении унифицированных форм первичной учетной, [<u>https://docs.cntd.ru/document/901748877</u>](https://docs.cntd.ru/document/901748877)

43. Create a Commitment Change Order - Procore Support, [<u>https://v2.support.procore.com/product-manuals/commitments-project/tutorials/create-a-commitment-change-order-cco</u>](https://v2.support.procore.com/product-manuals/commitments-project/tutorials/create-a-commitment-change-order-cco)

44. Which Procore tools support work breakdown structure?, [<u>https://v2.support.procore.com/en-gb/faq-which-procore-tools-support-work-breakdown-structure</u>](https://v2.support.procore.com/en-gb/faq-which-procore-tools-support-work-breakdown-structure)

45. Procore Permissions and Approval Matrix - FinTruction, [<u>https://fintruction.com/procore-financial-governance</u>](https://fintruction.com/procore-financial-governance)

46. Приказ Минстроя России от 04.08.2020 N 421/пр (ред. от 30.01, [<u>https://sudact.ru/law/prikaz-minstroia-rossii-ot-04082020-n-421pr/</u>](https://sudact.ru/law/prikaz-minstroia-rossii-ot-04082020-n-421pr/)

47. Методика 421 пр \| PDF - Scribd, [<u>https://ru.scribd.com/document/989267270/%D0%9C%D0%B5%D1%82%D0%BE%D0%B4%D0%B8%D0%BA%D0%B0-421-%D0%BF%D1%80</u>](https://ru.scribd.com/document/989267270/%D0%9C%D0%B5%D1%82%D0%BE%D0%B4%D0%B8%D0%BA%D0%B0-421-%D0%BF%D1%80)

48. Формы КС в ГРАНД-Смете: КС-2, КС-3, КС-6а \| Инженерная смета, [<u>https://insmeta.ru/blog/ks-v-grand-smete</u>](https://insmeta.ru/blog/ks-v-grand-smete)

49. Permissions - Procore Support, [<u>https://v2.support.procore.com/product-manuals/commitments-project/permissions</u>](https://v2.support.procore.com/product-manuals/commitments-project/permissions)

50. Permissions - Prime Contracts - Procore Support, [<u>https://v2.support.procore.com/product-manuals/prime-contracts-project/permissions</u>](https://v2.support.procore.com/product-manuals/prime-contracts-project/permissions)

51. Commitments - Permissions Matrix - Procore Support, [<u>https://v2.support.procore.com/process-guides/permissions-matrix/project-level-commitments-permissions</u>](https://v2.support.procore.com/process-guides/permissions-matrix/project-level-commitments-permissions)

52. PlanRadar Platform Overview, [<u>https://www.planradar.com/sg/platform/</u>](https://www.planradar.com/sg/platform/)

53. Navigate Project Management - Buildertrend, [<u>https://buildertrend.com/help-article/navigating-project-management/</u>](https://buildertrend.com/help-article/navigating-project-management/)

54. Приказ Министерства строительства и жилищно-коммунального, [<u>https://www.garant.ru/products/ipo/prime/doc/413464928/</u>](https://www.garant.ru/products/ipo/prime/doc/413464928/)

55. Что такое РИМ - ресурсно индексный метод - Дженерал Смета, [<u>https://general-smeta.ru/wiki/wiki-r/2385-rim-resursno-indeksnyj-metod.html</u>](https://general-smeta.ru/wiki/wiki-r/2385-rim-resursno-indeksnyj-metod.html)

56. Практические аспекты перехода на ресурсно-индексный метод., [<u>https://gge.ru/upload/iblock/794/92acz8epmks86x2w4uprfhor2atic6dy/2_3-L.A.-Dyukarev-\_Prakticheskie-aspekty-perekhoda-na-resursno_indeksnyy-metod.-Osobennosti-proverki-dostovernosti-opredeleniya-smetnoy-stoimosti\_.pdf</u>](https://gge.ru/upload/iblock/794/92acz8epmks86x2w4uprfhor2atic6dy/2_3-L.A.-Dyukarev-_Prakticheskie-aspekty-perekhoda-na-resursno_indeksnyy-metod.-Osobennosti-proverki-dostovernosti-opredeleniya-smetnoy-stoimosti_.pdf)

57. НР и СП по методике 812/пр и 774/пр в Гранде - Компания АЙТАТ, [<u>https://www.i-tat.ru/base/335.html</u>](https://www.i-tat.ru/base/335.html)

58. Налоговая реформа 2026–2027 для IT: какие льготы выжили, где придется платить вдвое больше и что будет с «упрощенкой 1%», [<u>https://habr.com/ru/articles/1113738/</u>](https://habr.com/ru/articles/1113738/)

59. Как исчислять НДС по новым правилам с 2026 года \| ФНС России, [<u>https://www.nalog.gov.ru/rn25/news/activities_fts/16590316/</u>](https://www.nalog.gov.ru/rn25/news/activities_fts/16590316/)

60. Как подрядчику отразить гарантийное удержание по договору, [<u>https://www.buhonline.ru/forum/index?g=posts&t=714714</u>](https://www.buhonline.ru/forum/index?g=posts&t=714714)

61. В КС-3 заказчик указывает генподряд и гарантийное удержание, [<u>https://www.zarplata-online.ru/qa/175387-v-ks-3-zakazchik-ukazyvaet-genpodryad-i-garantiynoe-uderjanie</u>](https://www.zarplata-online.ru/qa/175387-v-ks-3-zakazchik-ukazyvaet-genpodryad-i-garantiynoe-uderjanie)

62. Гарантийное удержание: порядок оформления \| Экспресс-ответ, [<u>https://www.stroychet.ru/question/59962-garantiynoe-uderzhanie-poryadok-oformleniya</u>](https://www.stroychet.ru/question/59962-garantiynoe-uderzhanie-poryadok-oformleniya)

63. Постановление Госкомстата РФ от 11 ноября 1999 г. N 100 "Об, [<u>https://base.garant.ru/12117360/</u>](https://base.garant.ru/12117360/)

64. Новости, [<u>http://www.rostovexp.ru/news/-?PAGEN_1=4</u>](http://www.rostovexp.ru/news/-?PAGEN_1=4)

65. [<u>https://developer.kontur.ru/doc/diadoc-api/http/PostMessage</u>](https://developer.kontur.ru/doc/diadoc-api/http/PostMessage)

66. [<u>https://saby.ru/help/integration/api/reporting</u>](https://saby.ru/help/integration/api/reporting)

67. Форматы электронной подписи - 1С:Предприятие, [<u>https://v8.1c.ru/metod/article/formaty-elektronnoy-podpisi.htm</u>](https://v8.1c.ru/metod/article/formaty-elektronnoy-podpisi.htm)

68. Параметры подписи документа \| Документация - КриптоПро DSS, [<u>https://dss.cryptopro.ru/docs/articles/rest/signserver/structs/sigparams.html</u>](https://dss.cryptopro.ru/docs/articles/rest/signserver/structs/sigparams.html)

69. PHP 8.6.0: Downloads, Changelog, News, [<u>https://php.watch/versions/8.6/releases/8.6.0</u>](https://php.watch/versions/8.6/releases/8.6.0)

70. Does a PHP upgrade make your application faster? - Unique-P, [<u>https://unique-p.ch/en/guides/does-a-php-upgrade-make-it-faster</u>](https://unique-p.ch/en/guides/does-a-php-upgrade-make-it-faster)

71. PostgreSQL 19.0 Release Notes, [<u>https://www.postgresql.org/docs/release/19.0/</u>](https://www.postgresql.org/docs/release/19.0/)

72. 6 Powerful Enhancements in PostgreSQL 19 - Mafiree, [<u>https://www.mafiree.com/blog/postgresql-19-new-features</u>](https://www.mafiree.com/blog/postgresql-19-new-features)

73. Bitrix24 Review: Features, Pros, Cons, Pricing, and Use Cases - Lark, [<u>https://www.larksuite.com/en_us/blog/bitrix24-review</u>](https://www.larksuite.com/en_us/blog/bitrix24-review)

74. Bitrix24 smart processes: what and when to use - MakeBiz, [<u>https://makebiztechnologies.com/en/journal/bitrix24-smart-processes</u>](https://makebiztechnologies.com/en/journal/bitrix24-smart-processes)

75. Bitrix24 Features — What You Actually Get - Tech Titan, [<u>https://www.techtitan.co.in/resources/bitrix24-features/</u>](https://www.techtitan.co.in/resources/bitrix24-features/)

76. Bitrix24 Smart Processes Explained: Build Your Own CRM Workflows, [<u>https://acemagick.com/blog/bitrix24-smart-processes-explained/</u>](https://acemagick.com/blog/bitrix24-smart-processes-explained/)

77. Сроки хранения отдельных видов документов в организации, [<u>https://www.delta-i.ru/print/articles/poleznaya-informacziya/sroki-khraneniya-otdelnykh-vidov-dokumentov-v-organizatsii/</u>](https://www.delta-i.ru/print/articles/poleznaya-informacziya/sroki-khraneniya-otdelnykh-vidov-dokumentov-v-organizatsii/)

78. Сколько хранить бухгалтерские, налоговые и кадровые документы, [<u>https://www.kontur-extern.ru/info/22623-sroki_xraneniya_otchetnosti_v_organizacii</u>](https://www.kontur-extern.ru/info/22623-sroki_xraneniya_otchetnosti_v_organizacii)

79. PostgreSQL Security Audit: CIS, pgaudit & RLS Review \| JusDB, [<u>https://www.jusdb.com/databases/postgresql/security-audit</u>](https://www.jusdb.com/databases/postgresql/security-audit)

80. Postgres Row-Level Security for Multi-Tenant Node.js Apps, [<u>https://www.devya.dev/blogs/postgres-row-level-security-multi-tenant-nodejs-field-notes</u>](https://www.devya.dev/blogs/postgres-row-level-security-multi-tenant-nodejs-field-notes)

81. Documentation: 19: 9.15. UUID Functions - PostgreSQL, [<u>https://www.postgresql.org/docs/current/functions-uuid.html</u>](https://www.postgresql.org/docs/current/functions-uuid.html)

82. Постановление Российского статистического агентства № 100, [<u>https://www.data-basis.ru/images/doc/rf-fer-ter/regulations/0007_100.pdf</u>](https://www.data-basis.ru/images/doc/rf-fer-ter/regulations/0007_100.pdf)

83. [<u>unknown_url</u>](http://docs.google.com/unknown_url)

84. Коэффициенты к НР И СП по методикам 812/пр и 774/пр, [<u>https://grandsmeta82.ru/novosti/novosti-tsenoobrazovaniya/526-ponizhayushchie-k-ty-k-nr-i-sp-po-metodikam-812-pr-i-774-pr.html</u>](https://grandsmeta82.ru/novosti/novosti-tsenoobrazovaniya/526-ponizhayushchie-k-ty-k-nr-i-sp-po-metodikam-812-pr-i-774-pr.html)

85. Новая методика 421 - составление сметы по новой методике, [<u>https://academia-bti.ru/blog/891876</u>](https://academia-bti.ru/blog/891876)

86. [<u>https://cdpo-profex.ru/wp-content/uploads/2026/10/lokalnyy-smetnyy-raschet-primer-i-proverka.pdf</u>](https://cdpo-profex.ru/wp-content/uploads/2026/10/lokalnyy-smetnyy-raschet-primer-i-proverka.pdf)

87. [<u>https://agentstvotek.ru/upload/files/%D0%9F%D1%80%D0%B8%D0%BA%D0%B0%D0%B7%20%D0%BE%D1%82%2004.08.2020%20N%20421\_%D0%BF%D1%80%20(%D1%80%D0%B5%D0%B4.%20%D0%BE%D1%82%2023.01%20(1).pdf</u>](https://agentstvotek.ru/upload/files/%D0%9F%D1%80%D0%B8%D0%BA%D0%B0%D0%B7%20%D0%BE%D1%82%2004.08.2020%20N%20421_%D0%BF%D1%80%20(%D1%80%D0%B5%D0%B4.%20%D0%BE%D1%82%2023.01%20(1).pdf)

88. [<u>https://www.a-sstroy.ru/article/4462-yyy-lokalnyy-smetnyy-raschet-obrazets-i-pravila-oformleniya</u>](https://www.a-sstroy.ru/article/4462-yyy-lokalnyy-smetnyy-raschet-obrazets-i-pravila-oformleniya)

89. Загрузка файла сплит-формы с сайта ФГИС ЦС - Онлайн справка, [<u>https://help.grandsmeta.ru/resursno-indeksnyj-metod/zagruzka-fajla-split-formy-s-sajta-fgis-tss</u>](https://help.grandsmeta.ru/resursno-indeksnyj-metod/zagruzka-fajla-split-formy-s-sajta-fgis-tss)

90. Коэффициенты к накладным расходам и сметной прибыли, [<u>https://www.i-tat.ru/file/filemanag/1aa80f3c1b5dab52fff6b5e5af5a94cf.pdf</u>](https://www.i-tat.ru/file/filemanag/1aa80f3c1b5dab52fff6b5e5af5a94cf.pdf)

91. [<u>https://base.garant.ru/400499913/</u>](https://base.garant.ru/400499913/)

92. Понижающие коэффициенты к НР и СП по новым методикам, [<u>https://www.i-tat.ru/base/342.html</u>](https://www.i-tat.ru/base/342.html)

93. [<u>https://ftp.grandsmeta.ru/sub/videocourse/nakladnye-raskhody-i-smetnaya-pribyl.pdf</u>](https://ftp.grandsmeta.ru/sub/videocourse/nakladnye-raskhody-i-smetnaya-pribyl.pdf)

94. Непредвиденные в смете контракта: резерв 2, 3, 10 процентов, [<u>https://tendergos.ru/nepredvidennye-v-smete-kontrakta/</u>](https://tendergos.ru/nepredvidennye-v-smete-kontrakta/)

95. What is bubblewrap, and when should you use it to sandbox a tool?, [<u>https://safeguard.sh/resources/blog/what-is-bubblewrap-and-when-to-use-it-for-sandboxing</u>](https://safeguard.sh/resources/blog/what-is-bubblewrap-and-when-to-use-it-for-sandboxing)

96. Bubblewrap - ArchWiki - Arch Linux, [<u>https://wiki.archlinux.org/title/Bubblewrap</u>](https://wiki.archlinux.org/title/Bubblewrap)

97. OS-Level Sandboxing: Kernel Isolation for AI Agents - DEV Community, [<u>https://dev.to/uenyioha/os-level-sandboxing-kernel-isolation-for-ai-agents-3fdg</u>](https://dev.to/uenyioha/os-level-sandboxing-kernel-isolation-for-ai-agents-3fdg)

98. Sandboxing AI agents on Upsun, [<u>https://developer.upsun.com/posts/tutorials/sandboxing-ai-agents-on-upsun</u>](https://developer.upsun.com/posts/tutorials/sandboxing-ai-agents-on-upsun)

99. AsterDrive/CHANGELOG.md at master - GitHub, [<u>https://github.com/AsterCommunity/AsterDrive/blob/master/CHANGELOG.md</u>](https://github.com/AsterCommunity/AsterDrive/blob/master/CHANGELOG.md)

100. Формат представления локальных сметных расчетов созданных, [<u>https://www.i-tat.ru/file/filemanag/4c5c3ccb314b09adbc2090c19f59b680.pdf</u>](https://www.i-tat.ru/file/filemanag/4c5c3ccb314b09adbc2090c19f59b680.pdf)

101. CWE-1236: Improper Neutralization of Formula Elements in a CSV File, [<u>https://cwe.mitre.org/data/definitions/1236.html</u>](https://cwe.mitre.org/data/definitions/1236.html)

102. CWE-1236 CSV Injection: Formula Elements in CSV Files, and Fixes, [<u>https://safeguard.sh/resources/blog/cwe-1236-csv-formula-injection</u>](https://safeguard.sh/resources/blog/cwe-1236-csv-formula-injection)

103. Beware of formulas: Comma Separated Victims - Tech Blog, [<u>https://techblog.smc.it/en/2021-01-04/beware-of-formula/</u>](https://techblog.smc.it/en/2021-01-04/beware-of-formula/)

104. Conditional Formatting - Univer Office SDK, [<u>https://docs.univer.ai/guides/sheets/features/conditional-formatting</u>](https://docs.univer.ai/guides/sheets/features/conditional-formatting)

105. \[Quick Ticket\] When the Row, Column, or Cell Positions Change, the, [<u>https://github.com/dream-num/univer/issues/1659</u>](https://github.com/dream-num/univer/issues/1659)

106. univer/README.md at dev - dream-num - GitHub, [<u>https://github.com/dream-num/univer/blob/dev/README.md</u>](https://github.com/dream-num/univer/blob/dev/README.md)

107. Сертификаты Минцифры на AlmaLinux и RISH: как проверить и, [<u>https://rish.su/rukovodstvo/sertifikaty-mintsifry-na-almalinux-i-rish-kak-proverit-i-ustanovit-na-vash-server</u>](https://rish.su/rukovodstvo/sertifikaty-mintsifry-na-almalinux-i-rish-kak-proverit-i-ustanovit-na-vash-server)

108. diadocsdk-csharp/src/DiadocApi.cs at master - GitHub, [<u>https://github.com/diadoc/diadocsdk-csharp/blob/master/src/DiadocApi.cs</u>](https://github.com/diadoc/diadocsdk-csharp/blob/master/src/DiadocApi.cs)

109. PostMessagePatch (V4) \| Документация API Диадока, [<u>https://developer.kontur.ru/doc/diadoc-api/http/PostMessagePatch_V4.html</u>](https://developer.kontur.ru/doc/diadoc-api/http/PostMessagePatch_V4.html)

110. СБИС.ПрочитатьДокумент, [<u>https://saby.ru/help/integration/api/all_methods/read_doc</u>](https://saby.ru/help/integration/api/all_methods/read_doc)

111. Требования к ведомостям объемов работ, представляемым для, [<u>https://www.xn--e1aaxbnlze.xn--p1ai/upload/%D0%9F%D1%80%D0%B5%D1%81%D1%81%20%D1%86%D0%B5%D0%BD%D1%82%D1%80/%D0%9E%D0%B1%D1%83%D1%87%D0%B0%D1%8E%D1%89%D0%B8%D0%B5%20%D0%BC%D0%B0%D1%82%D0%B5%D1%80%D0%B8%D0%B0%D0%BB%D1%8B/3\_%D0%A2%D1%80%D0%B5%D0%B1%D0%BE%D0%B2%D0%B0%D0%BD%D0%B8%D1%8F\_%D0%BA\_%D0%92%D0%9E%D0%A0,\_%D0%BF%D1%80%D0%B5%D0%B4%D1%81%D1%82%D0%B0%D0%B2%D0%BB%D1%8F%D0%B5%D0%BC%D1%8B%D0%BC\_%D0%B4%D0%BB%D1%8F\_%D0%BF%D1%80%D0%BE%D0%B2%D0%B5%D0%B4%D0%B5%D0%BD%D0%B8%D1%8F\_%D0%B3%D0%BE%D1%81%D1%8D%D0%BA%D1%81%D0%BF%D0%B5%D1%80%D1%82%D0%B8%D0%B7%D1%8B.pdf</u>](https://www.xn--e1aaxbnlze.xn--p1ai/upload/%D0%9F%D1%80%D0%B5%D1%81%D1%81%20%D1%86%D0%B5%D0%BD%D1%82%D1%80/%D0%9E%D0%B1%D1%83%D1%87%D0%B0%D1%8E%D1%89%D0%B8%D0%B5%20%D0%BC%D0%B0%D1%82%D0%B5%D1%80%D0%B8%D0%B0%D0%BB%D1%8B/3_%D0%A2%D1%80%D0%B5%D0%B1%D0%BE%D0%B2%D0%B0%D0%BD%D0%B8%D1%8F_%D0%BA_%D0%92%D0%9E%D0%A0,_%D0%BF%D1%80%D0%B5%D0%B4%D1%81%D1%82%D0%B0%D0%B2%D0%BB%D1%8F%D0%B5%D0%BC%D1%8B%D0%BC_%D0%B4%D0%BB%D1%8F_%D0%BF%D1%80%D0%BE%D0%B2%D0%B5%D0%B4%D0%B5%D0%BD%D0%B8%D1%8F_%D0%B3%D0%BE%D1%81%D1%8D%D0%BA%D1%81%D0%BF%D0%B5%D1%80%D1%82%D0%B8%D0%B7%D1%8B.pdf)

112. Вступила в силу новая версия XML-схемы конъюнктурного анализа, [<u>https://xn----8sbg3airahhgbm2ca5h.xn--p1ai/vstupila-v-silu-novaya-versiya-xml-sxemyi-konyunkturnogo-analiza.html</u>](https://xn----8sbg3airahhgbm2ca5h.xn--p1ai/vstupila-v-silu-novaya-versiya-xml-sxemyi-konyunkturnogo-analiza.html)

113. TLS с ГОСТ на nginx/Apache - КриптоПро, [<u>https://cryptopro.ru/products/csp/tls/gost-nginx-apache</u>](https://cryptopro.ru/products/csp/tls/gost-nginx-apache)

114. Как настроить ГОСТ TLS при обмене с сервисами СФР СЭДО и, [<u>https://kontur.userecho.ru/knowledge-bases/51/articles/11095-kak-nastroit-gost-tls-pri-obmene-s-servisami-sfr-sedo-i-eln</u>](https://kontur.userecho.ru/knowledge-bases/51/articles/11095-kak-nastroit-gost-tls-pri-obmene-s-servisami-sfr-sedo-i-eln)

115. Настройка подключения к информационным системам, [<u>https://oepak.alregn.ru/InfSystem/EIS/instr_tls_2026.pdf</u>](https://oepak.alregn.ru/InfSystem/EIS/instr_tls_2026.pdf)

116. Настройка ГОСТ TLS-шифрования - VK WorkSpace, [<u>https://workspace.vk.ru/docs/on-premises/ru/vk-teams/for-admins/maintenance/gost</u>](https://workspace.vk.ru/docs/on-premises/ru/vk-teams/for-admins/maintenance/gost)

117. ADR-026: DNS-rebinding defence via CURLOPT_RESOLVE, [<u>https://docs.typo3.org/permalink/netresearch/nr-vault:adr-026-dns-rebinding-defence@main</u>](https://docs.typo3.org/permalink/netresearch/nr-vault:adr-026-dns-rebinding-defence@main)

118. Отозвали SSL-сертификат сайта: что делать бизнесу, [<u>https://wizardit.ru/blog/otozvali-ssl-sertifikat-saita-chto-delat-biznesu</u>](https://wizardit.ru/blog/otozvali-ssl-sertifikat-saita-chto-delat-biznesu)

119. Nginx with GOST TLS - CryptoPro - GitHub, [<u>https://github.com/CryptoPro/nginx-gost</u>](https://github.com/CryptoPro/nginx-gost)

120. Как выбрать формат электронной подписи при подписании, [<u>https://buh.ru/articles/kak-vybrat-format-elektronnoy-podpisi-pri-podpisanii-dokumentov.html</u>](https://buh.ru/articles/kak-vybrat-format-elektronnoy-podpisi-pri-podpisanii-dokumentov.html)

121. Postgres RLS Performance: What Makes a Policy Slow - Keplaris, [<u>https://keplaris.com/blogs/postgres-rls-performance</u>](https://keplaris.com/blogs/postgres-rls-performance)

122. Postgres Row-Level Security Footguns - Bytebase, [<u>https://www.bytebase.com/blog/postgres-row-level-security-footguns/</u>](https://www.bytebase.com/blog/postgres-row-level-security-footguns/)

123. Tools - Model Context Protocol, [<u>https://modelcontextprotocol.io/specification/2026-07-28/server/tools</u>](https://modelcontextprotocol.io/specification/2026-07-28/server/tools)

124. Overview - Model Context Protocol, [<u>https://modelcontextprotocol.io/specification/draft/basic</u>](https://modelcontextprotocol.io/specification/draft/basic)

125. Testing MCP Tool Annotations: Validate readOnlyHint ... - Sunpeak.ai, [<u>https://sunpeak.ai/blogs/testing-mcp-tool-annotations/</u>](https://sunpeak.ai/blogs/testing-mcp-tool-annotations/)

126. MCP tool annotations: what readOnlyHint and destructiveHint, [<u>https://crabtalk.ai/blog/mcp-tool-annotations-readonlyhint</u>](https://crabtalk.ai/blog/mcp-tool-annotations-readonlyhint)

127. MCP Tool Annotations: readOnly, destructive Hints - eSEOspace, [<u>https://eseospace.com/blog/mcp-tool-annotations/</u>](https://eseospace.com/blog/mcp-tool-annotations/)

128. RFC 8785: JSON Canonicalization Scheme (JCS) - hjp, [<u>https://www.hjp.at/doc/rfc/rfc8785.pdf</u>](https://www.hjp.at/doc/rfc/rfc8785.pdf)

129. Idea: canonical / deterministic serialization (RFC 8785 JCS) \#5297, [<u>https://github.com/nlohmann/json/issues/5297</u>](https://github.com/nlohmann/json/issues/5297)

130. rfc8785 - Hex.pm, [<u>https://hex.pm/packages/rfc8785</u>](https://hex.pm/packages/rfc8785)
