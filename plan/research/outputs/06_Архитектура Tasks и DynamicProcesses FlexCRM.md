# 06. Deep Research Report: Dynamic Tasks, Approvals, Workflows & Smart Processes

Архитектурно-инженерный аудит модулей modules/crm-core/Tasks и modules/crm-core/DynamicProcesses (схема tasks внутри макро-клетки apps/crm-core на PostgreSQL 19, PHP 8.6, Laravel 13.8) фиксирует четыре однозначных инженерных решения, готовых к прямому переносу в спецификации и DDL. Во-первых, в shootout хранения Smart Processes и кастомных полей задач побеждает **Стратегия C (Zero-DDL Metadata + 4 статические типизированные индексные проекции proc_idx_text, proc_idx_num, proc_idx_ts, proc_idx_uuid)** поверх канонического JSONB-документа: она удерживает константный след O(1) в системном каталоге PostgreSQL 19 (5 таблиц данных/индексов и 18 статических индексов независимо от числа сущностей), гарантирует 0 runtime DDL (структурное соблюдение Safety \#19), полную идентичность Golden Template DB, tools/bin/db verify и rolling cp_fleet_migrations на 5 000 БД, штатную работу ENABLE + FORCE RLS под непривилегированной ролью crm_core_runtime и расчётный p95 фильтрации/канбана 22–65 ms на 1 000 000 записей (ниже SLO \< 150 ms)<sup>1</sup>.

Во-вторых, оркестрация динамических процессов и многошаговых согласований (sequential \| parallel_all \| parallel_any \| weighted quorum) строится на **лёгком DB-backed DAG Workflow Engine** с иммутабельными версиями (proc_versions), триггерным пиннингом запущенных экземпляров (proc_instances.version_id, Safety \#22), статическим 10-правильным GraphValidator (Safety \#20), безопасным не-Turing-complete JSON AST DSL условий (с прямым запретом symfony/expression-language после серии DoS-уязвимостей 2026 года CVE-2026-109449, CVE-2026-134791 и CVE-2026-133760<sup>3</sup>) и единым платформенным WakeupDriver (sys_wakeups) на табличных лизах с clock_timestamp(), WHERE EXISTS fencing и fair CROSS JOIN LATERAL ... FOR UPDATE SKIP LOCKED без сессионных pg_advisory_lock (I-6)<sup>6</sup>. Шов роста к внешнему **Temporal** закладывается через порты WorkflowRuntimePort / WorkflowSignalPort с маршрутизацией по proc_versions.engine = 'db_dag' \| 'temporal' и активируется триггерно только при появлении \> 10 многонедельных кросс-клеточных саг, поскольку PHP SDK Temporal требует отдельного Go-супервизора RoadRunner + gRPC для воркеров и не работает нативно внутри stateless PHP-FPM<sup>10</sup>.

В-третьих, ядро задач объединяет статическую реляционную модель tsk_tasks с композицией версионируемых схем полей (tsk_task_types + proc_field_schemas), stage-dependent валидацией в StateMachine::fire (Safety \#2), ацикличностью FS\|SS\|FF\|SF зависимостей через транзакционный pg_advisory_xact_lock + PG 19 WITH RECURSIVE ... CYCLE (Safety \#1)<sup>6</sup>, DST-устойчивой instance-first генерацией RRULE с дедупликацией через нативный PG 19 INSERT ... ON CONFLICT DO SELECT ... RETURNING (old.id IS NULL) (Safety \#4)<sup>15</sup> и строгой привязкой закрытия/KPI к assignee_id (Safety \#3). **Оговорка по источникам и данным:** независимые опубликованные бенчмарки проприетарных хранилищ Bitrix24 (b_crm_dynamic_items\_\*), Asana и ClickUp отсутствуют в открытом доступе; количественные оценки латентности, каталога и объёма в shootout Стратегий A/B/C получены расчётным инженерным моделированием, откалиброванным по опубликованным тестам PostgreSQL 18/19 (включая релиз PG 19 GA от 19 ноября 2026 года<sup>15</sup>) для B-Tree, GIN jsonb_path_ops, relcache и RLS InitPlan<sup>2</sup>.

## 1. Конкурентный и SOTA-бенчмарк (9 эталонных систем)

Инженерный анализ девяти эталонных систем выявляет фундаментальное разделение архитектур хранения и оркестрации. Платформы с пользовательским runtime DDL (Bitrix24 SPA, Odoo Studio, EspoCRM) минимизируют латентность простых выборок внутри одиночной инсталляции, но создают ACCESS EXCLUSIVE очереди блокировок, рассинхрон метаданных и неуправляемый дрейф схем при multi-tenant fleet-обновлениях<sup>22</sup>. Классический нетипизированный EAV (Jira customfieldvalue) деградирует на сложных фильтрах при 150M+ строк<sup>26</sup>. Для DB-per-account + fleet-управления оптимальна комбинация метаданных с синхронными типизированными индексными проекциями (Salesforce MT_Indexes / MT_Unique_Indexes + JSONB-документ Notion/Odoo fields.Properties) и транзакционного DB-оркестратора с single-TX коммитом шага, истории, таймеров и outbox (паттерн PG-движков вроде QuantumBPM) при семантике версионного пиннинга из Temporal и Camunda 8<sup>1</sup>.

| **Эталонная система** | **Схема хранения и движок исполнения** | **Пределы масштабирования и узкие места** | **Паттерны для переноса в FlexCRM** | **Фатальные антипаттерны (запрещено в FlexCRM)** |
|----|----|----|----|----|
| **1. Bitrix24 Tasks, Smart Processes (SPA) & BizProc** | Роли задач: RESPONSIBLE_ID, ACCOMPLICES, AUDITORS<sup>33</sup>. SPA: b_crm_dynamic_type + динамические b_crm_dynamic_items\_\<id\>, \_index, \_\<UF_NAME\> + b_user_field<sup>23</sup>. Пайплайн Factory → Operation (Add/Update/Delete/Copy/Conversion, 15 шагов)<sup>23</sup>. Роботы (линейные по стадиям) vs BizProc (b_bp_workflow_state, b_bp_task)<sup>35</sup>. | Взрыв числа физических таблиц (1 основная + 1 индексная + N таблиц множественных UF на каждый SPA) разрушает однородность схем<sup>23</sup>. Накопление «зависших» строк в b_bp_workflow_state требует отдельных агентов очистки<sup>38</sup>. | 1\) 4-ролевой контур задачи (автор / ответственный / соисполнители / наблюдатели) с жёсткой изоляцией KPI на assignee_id. 2) Конвейер Operation (тариф → права → валидаторы → pre/post-хуки → outbox/workflow)<sup>23</sup>. 3) Разделение лёгких стадийных переходов и полного DAG-оркестратора<sup>37</sup>. | 1\) Runtime DDL таблиц b_crm_dynamic_items\_\<id\> на каждый Smart Process<sup>23</sup>. 2) Низкоуровневый \$item-\>save() в обход Operation (нарушение консистентности прав/индексов — закрыто Safety \#2)<sup>23</sup>. 3) Незакрываемые инстансы БП без TTL/SLA<sup>38</sup>. |
| **2. Jira** | Issue Types, Workflow Schemes (статусы + переходы с Conditions, Validators, Post-functions, Screens), Field Configuration Schemes<sup>42</sup>. Кастомные поля в EAV (issue + customfield + customfieldvalue)<sup>27</sup>. | По опыту эксплуатации крупных инсталляций customfieldvalue достигает 150M+ строк, замедляя мульти-полевые запросы множественными join<sup>26</sup>. Комбинаторная сложность 6 ортогональных схем на проект<sup>43</sup>. | 1\) Трёхфазная архитектура перехода FSM: Condition (AzGuard + роль), Validator (stage-dependent required fields), Post-function (outbox после коммита)<sup>42</sup>. 2) Привязка workflow к типу задачи<sup>44</sup>. | 1\) Глобальный нетипизированный EAV-монолит для значений полей<sup>26</sup>. 2) Матрица из 6 слабосвязанных схем на проект — в FlexCRM схема полей и процесс привязаны напрямую к tsk_task_types / proc_custom_entities. |
| **3. Linear & Plane** | **Linear:** локальный браузерный sync-engine поверх компактной реляционной модели (Issues, Cycles, Views)<sup>46</sup>. **Plane:** PostgreSQL-схема с CycleIssue (partial unique constraint), IssueRelation, сохранёнными IssueView<sup>47</sup>. | **Linear:** фиксированные статусы ограничивают адаптацию под отраслевые регламенты. **Plane:** уязвимость GHSA-7q7r-mrr4-2wwx (IssueRelation.bulk_create без проверки границ проекта) и конфликты bulk_create на partial unique constraints<sup>47</sup>. | 1\) Быстрые Saved Views с детерминированной keyset-пагинацией и группировкой канбана. 2) Спринты/циклы (tsk_sprints) с partial unique на 1 активный спринт. 3) Базовый 6-статусный FSM поверх произвольных колонок tsk_stages. | 1\) Привязка tsk_task_dependencies без проверки границ company_id и видимости (GHSA-7q7r-mrr4-2wwx<sup>47</sup>). 2) Массовые вставки без ON CONFLICT и транзакционного контроля квот<sup>48</sup>. |
| **4. ClickUp & Asana** | **ClickUp:** кастомные поля, шаблоны задач с ремаппингом относительных дедлайнов от якорной даты<sup>49</sup>, встроенные Approvals. **Asana:** Task-centric модель с multi-homing (одна задача в нескольких проектах одновременно)<sup>51</sup>. | **Asana:** при multi-homing задача несёт жёсткую единую структурную позицию across projects, порождая конфликты организации и владения<sup>54</sup>. **ClickUp:** публичных бенчмарков БД нет; на практике глубокие иерархии списков усложняют индексацию. | 1\) Иерархические шаблоны с относительными дедлайнами (+N рабочих часов/дней от даты запуска)<sup>49</sup>. 2) Первоклассные Approvals. 3) Полиморфная привязка tsk_task_targets вместо дублирования задач<sup>54</sup>. | 1\) Безусловный multi-homing в N проектов с неоднозначным наследованием прав (в FlexCRM 1 project_id + tsk_task_targets + аддитивный member_of_group). 2) Копирование задач вместо ссылок (дрейф состояния)<sup>54</sup>. |
| **5. Odoo Studio & EspoCRM Entity Manager** | **Odoo:** метаданные ir.model/ir.model.fields (генерируют DDL) + тип fields.Properties в JSONB-словаре по company_id<sup>32</sup>. **EspoCRM:** JSON-метаданные сущностей (Base/Base Plus, customPrefix), Record Locking (v10.0), Transactional Save, пересборка схемы Rebuild через DDL<sup>57</sup>. | ALTER TABLE требует ACCESS EXCLUSIVE, блокируя даже SELECT в FIFO-очереди за длинным отчётом<sup>24</sup>. В EspoCRM фиксируются рассинхроны метаданных и физических таблиц при сбоях Rebuild<sup>22</sup>. | 1\) Архетипы сущностей и префиксы пользовательских/вертикальных слагов против коллизий<sup>58</sup>. 2) Эволюция Odoo к JSONB fields.Properties для динамических свойств без DDL<sup>32</sup>. 3) Механизм блокировки редактирования записи на время согласования (is_locked<sup>57</sup>). | 1\) Runtime CREATE TABLE/ALTER TABLE из UI администратора в multi-tenant флоте<sup>22</sup>. 2) Выполнение DDL в одном пуле/роли с пользовательскими запросами. |
| **6. Notion Databases & Airtable** | **Notion:** таблица blocks на PostgreSQL (UUIDv4, type, properties, content\[\]), отделение идентичности от типа, before/after валидация в TX + асинхронное индексирование<sup>28</sup>. **Airtable:** связанные таблицы, формулы, rollups, lookups<sup>62</sup>. | **Notion:** вычисление прав обходом content\[\] вверх неэффективно и неоднозначно при множественных родителях<sup>28</sup>; бессхемный JSONB требует строгой валидации в приложении<sup>61</sup>. **Airtable:** жёсткие тарифные потолки на Base — 1k Free, 50k Team, 125k Business, 500k Enterprise<sup>63</sup>. | 1\) Стабильный UUIDv7 и отделение хранимого JSONB-документа от представлений sys_saved_views<sup>61</sup>. 2) Транзакционная валидация before/after перед коммитом<sup>28</sup>. 3) Bounded retrieval с keyset-пагинацией<sup>61</sup>. | 1\) Обход графа контента для вычисления ACL вместо плоского company_id + AzGuard<sup>28</sup>. 2) Невалидируемый JSONB без строгой схемы типов<sup>61</sup>. 3) Жёсткое ограничение объёма сущности на уровне рабочей базы<sup>65</sup>. |
| **7. Salesforce Custom Objects (UDD)** | Universal Data Dictionary (MT_Objects, MT_Fields, MT_Data со строковыми flex-колонками Value0..ValueN, \_MT_Clob\*) + синхронные типизированные pivot-таблицы (MT_Indexes с case-folded StringValue / NumValue / DateValue, MT_Unique_Indexes, MT_Relationships, MT_Name_Denorm)<sup>1</sup>. | Синхронная запись в pivot-индексы увеличивает write amplification и требует специализированного компилятора запросов для трансляции предикатов в join/semi-join<sup>1</sup>. | **Базовый эталон для Блока 3:** 1) Zero-DDL создание сущностей и полей<sup>1</sup>. 2) Узкие типизированные индексные проекции (case-folded text, native numeric/ts/uuid)<sup>1</sup>. 3) Partial unique-индекс для гарантии уникальности кастомных полей (аналог MT_Unique_Indexes)<sup>1</sup>. | 1\) Хранение значений в 500 строковых flex-колонках с TO_NUMBER/TO_DATE на чтении (в PG 19 канонический JSONB-документ чище и компактнее<sup>1</sup>). 2) Полная перезапись всех pivot-строк при изменении одного поля вместо дифф-обновления. |
| **8. Temporal** | Event-sourced детерминированный replay, Worker Versioning (Pinned vs AutoUpgrade, Continue-as-New апгрейд), сигналы, таймеры, идемпотентные activities<sup>31</sup>. PHP SDK требует Go-супервизора RoadRunner для воркеров и gRPC для клиента<sup>10</sup>. | Высокая операционная цена (Temporal Server + visibility store + отдельный пул long-lived RoadRunner-процессов с риском утечек static-состояния PHP<sup>13</sup>). Избыточен для внутриклеточных согласований. | 1\) Политика Pinned версионирования по умолчанию для бегущих инстансов (Safety \#22)<sup>31</sup>. 2) Разделение детерминированного оркестратора и идемпотентных side-effect команд (Wire/Outbox с JCS operation_id). 3) Формальный порт WorkflowRuntimePort / WorkflowSignalPort. | 1\) Внедрение Temporal + RoadRunner на старте при PHP-FPM стеке<sup>10</sup>. 2) Недетерминированный сетевой I/O внутри оркестратора без фиксации шага. |
| **9. Camunda 8 (Zeebe) & n8n** | **Camunda 8:** Raft-брокер Zeebe + JVM-стек (Operate, Tasklist, Optimize, Identity) + Elasticsearch/OpenSearch, BPMN-токены, Incidents с retry, миграция версий<sup>29</sup>. **n8n:** Node.js DAG-исполнитель (Single vs Redis Queue mode)<sup>72</sup>. | **Camunda 8:** тяжёлый операционный контур и обязательная синхронизация minor/patch всех компонентов с версии 8.8.0<sup>30</sup>. **n8n:** по вендорскому бенчмарку на c5.large Single mode при 200 VU даёт 38% ошибок (34 s), Queue mode на c5.4xlarge держит 162 RPS (0% ошибок), но на бинарной нагрузке на c5.large падает (87% ошибок)<sup>72</sup>. | 1\) Токенная модель параллельных веток (proc_tokens)<sup>29</sup>. 2) Таблица proc_incidents с диагностикой и ручным retry/skip<sup>29</sup>. 3) Single-TX коммит шага + истории + таймеров + outbox в PostgreSQL (подход PG-движков вроде QuantumBPM<sup>30</sup>). | 1\) Вторичный кластер Elasticsearch/Raft для базовых CRM-процессов<sup>30</sup>. 2) Синхронный сетевой I/O в транзакции БД (нарушение I-4). 3) Протаскивание бинарных файлов в JSONB-контексте (только file_ref → Vaulter v_node<sup>72</sup>). |

## 2. Блок 1. Динамические типы задач и схемы пользовательских полей

Модель динамических типов задач реализует принцип **«статическое реляционное ядро + версионируемая композиция схемы полей»**. Базовые атрибуты, участвующие в планировании, правах, зависимостях, тайм-трекинге и KPI (title, status, priority, project_id, stage_id, sprint_id, author_id, assignee_id, due_at, started_at, completed_at, estimated_minutes), закреплены нативными колонками в tasks.tsk_tasks. Отраслевые и корпоративные типы задач («Заявка на закупку», «Согласование договора», «Строительный наряд» из вертикали Construction) регистрируются в tasks.tsk_task_types и ссылаются на общую с Smart Processes схему полей tasks.proc_field_schemas, а значения хранятся в tsk_tasks.custom_data jsonb NOT NULL DEFAULT '{}' с синхронной дифф-проекцией индексируемых полей в proc_idx\_{text,num,ts,uuid} (owner_kind = 'task', scope_id = task_type_id).

Наследование типов строится **не на PostgreSQL Table Inheritance**, а на **материализованной композиции схемы** глубиной не более 1 уровня (tsk_task_types.parent_type_id может ссылаться только на корневой тип с parent_type_id IS NULL; инвариант обеспечивается триггером trg_tsk_task_types_depth). Новый сервис FieldSchemaResolver сливает поля родительской и дочерней proc_field_schemas, запрещая менять field_type унаследованного field_key и разрешая только ужесточение is_required, расширение required_on_statuses и переопределение UI-порядка. Вертикальные типы (source = 'vertical') используют непрозрачный префикс ext.\<vertical_key\>.\<slug\> (соблюдая ChassisProductLiteralTest) и регистрируются в существующих таблицах packman-modules (mod_modules, mod_records) для безопасного трекинга владения записями при обновлениях и удалении модулей.

### 2.1. Типизация, валидация и индексирование 14 типов пользовательских полей

Каждое поле в tasks.proc_field_defs фиксирует неизменяемый после публикации field_type, строгую валидацию входного JSON в FieldValueValidator (запрет неявных приведений "123" → 123) и детерминированное отображение в Zero-DDL индексные проекции.

| **field_type** | **Хранение в jsonb (custom_data / data)** | **Правила валидации (validation_rules jsonb)** | **Таблица проекции (is_indexed = true)** | **Нормализация значения в проекции** | **Поддержка is_unique** |
|----|----|----|----|----|----|
| string | JSON string (UTF-8 NFC, \<= 1000 симв.) | min_len, max_len, regex (bounded PCRE), trim | proc_idx_text | lower(left(trim(val), 255)); опц. gin_trgm_ops (is_trgm_indexed) | Да (WHERE is_unique) |
| text | JSON string (\<= 65536 симв.) | min_len, max_len; запрет B-Tree индекса | Не индексируется в B-Tree | — | Нет |
| integer | JSON integer (int64) | min, max, step | proc_idx_num | val::numeric(24,4) | Да |
| decimal | JSON string "1234.5600" (без IEEE-754 float drift) | min, max, scale (0..4) | proc_idx_num | val::numeric(24,4) | Да |
| money_minor | Объект {"amount_minor": int64, "currency": "RUB"} | min_minor, max_minor, ISO-4217 allowed_currencies\[\] | proc_idx_num + валюта в val_meta | amount_minor::numeric(24,4) (точно до 9.22e18) | Нет |
| boolean | JSON boolean (true/false) | Строго bool | proc_idx_num | 1 / 0 | Нет |
| date | ISO-8601 "YYYY-MM-DD" | min_date, max_date, валидный календарь | proc_idx_ts | \`(val |  |
| 'T00:00:00Z')::timestamptz\` | Да |  |  |  |  |
| timestamptz | RFC 3339 UTC "YYYY-MM-DDTHH:MM:SSZ" | min_ts, max_ts, приведение к UTC при записи | proc_idx_ts | Нативный timestamptz (UTC) | Да |
| enum | Код опции (JSON string) | Принадлежность options\[\].code (active = true) | proc_idx_text | Точный код option.code | Да |
| multi_enum | Массив уникальных кодов \["a","b"\] (\<= 50) | Все элементы в options\[\].code, min_items, max_items | proc_idx_text (value_ord = 0..N-1) | Отдельная строка на каждый код | Нет |
| user_ref | UUID string | Активный пользователь в company_id (Tx0 Contract) | proc_idx_uuid | Нативный uuid | Да |
| dept_ref | UUID string | Отдел в org.org_departments (Tx0 Contract) | proc_idx_uuid | Нативный uuid | Нет |
| entity_ref | Объект {"entity_type": "crm_deal", "id": "\<uuid\>"} | allowed_entity_types\[\] + проверка в Tx0 Contract | proc_idx_uuid (val_uuid, val_kind = entity_type) | Нативный uuid | Да (в паре с val_kind) |
| file_ref | UUID v_node в Vaulter (или массив до 20 UUID) | Существование v_node и право чтения в Tx0 (Vaulter Contract) | proc_idx_uuid (value_ord = 0..N-1) | Нативный uuid | Нет |

### 2.2. Stage-Dependent Validation, привязка к процессам, packman-panels и Tariffler

Обязательность пользовательских полей при переходе задачи проверяется по двум декларативным уровням: на уровне типа задачи через proc_field_defs.required_on_statuses text\[\] (например, ARRAY\['review', 'done'\]) и на уровне канбан-колонки через tsk_stages.required_field_keys text\[\]. Pre-transition валидатор внутри существующего StateMachine::fire (Safety \#2) проверяет объединённый снимок \`current_custom_data \|

\| incoming_patch и при нарушении атомарно отклоняет переход с HTTP \*\*422 Unprocessable Content\*\* (Content-Type: application/problem+json, RFC 9457 \[cite: 73, 74, 75\]), возвращая массив errors\[\]с JSON-указателямиpointer: "#/custom_data/\<field_key\>"и кодомrequired_for_transition\`.

Автоматический запуск согласований настраивается через tsk_task_types.default_proc_def_id и proc_trigger_mode (manual \| on_create \| on_enter_review): при выполнении условия в той же транзакции создаётся proc_instance с пиннингом current_published_version_id, связываемый с tsk_tasks.proc_instance_id, а при on_enter_review задача автоматически переводится в waiting до завершения согласования. Колонки tsk_stages поддерживают как общий набор проекта (task_type_id IS NULL), так и специализированные канбан-воронки конкретного типа задачи (task_type_id = \<uuid\>) с маппингом auto_status. Для совместимости с переиспользуемым packman-panels (sys_saved_view_scopes, sys_saved_views) каждое сохранённое представление регистрируется в скоупе (tasks:project:\<project_id\>, tasks:type:\<task_type_id\> или sp:entity:\<entity_def_id\>), ссылается в filter_json/sort_json/group_by на ключи cf.\<field_key\> (канбан-группировка разрешена для индексируемых enum, user_ref, dept_ref, boolean), а тарифные гейты Tariffler проверяются строго в Tx0: tasks.dynamic_workflows (Pro+ — публикация/запуск DAG), tasks.approvals (Pro+ — создание/запуск согласований), tasks.recurrence_dependencies_kpi (Pro+ — RRULE, DAG-связи, KPI), attributes.entities.custom_create (Pro: \<= 5 / Enterprise: unlimited — создание proc_custom_entities, при превышении HTTP 402/403 RFC 9457 tariff_quota_exceeded).

## 3. Блок 2. Конфигурируемый движок многошаговых согласований

Движок согласований является первоклассным узлом approval_step внутри DynamicProcesses и одновременно доступен через внутренний Wire RPC crm-core.tasks.trigger_approval_chain (создающий proc_instance вида task_approval).

### 3.1. Топологии шагов и математика досрочного завершения кворума

Все четыре корпоративные топологии (sequential, parallel_all, parallel_any, quorum) унифицируются взвешенной моделью на паре таблиц tasks.proc_approval_steps (агрегат шага в раунде round_no) и tasks.proc_approval_assignments (слоты согласующих с целым весом weight \>= 1). Классическое одиночное согласование (single из предварительного контура) является частным случаем sequential с N = 1, Q = 1. Для активного шага с порогом кворума Q = quorum_weight \>= 1 и множеством активных слотов A (слоты delegated_out и escalated_out передают свой вес созданному слоту-преемнику; слоты auto_skipped_duplicate засчитываются в approved) определяются набранный вес «За» и максимально возможный оставшийся вес:

<img src="06_Архитектура Tasks и DynamicProcesses FlexCRM_files/media/image2.png" style="width:6.45833in;height:0.80567in" />

Параметризация топологий не требует ветвления логики подсчёта: sequential активирует ровно один слот с минимальным order_no в pending при w_a = 1, Q = N (первый отказ немедленно нарушает достижимость Q); parallel_all активирует все N слотов сразу с w_a = 1, Q = N; parallel_any активирует все N слотов с w_a = 1, Q = 1; quorum активирует все N слотов с произвольными w_a \>= 1 и 1 \<= Q \<= sum(w_a). После фиксации каждого голоса под SELECT ... FROM tasks.proc_approval_steps WHERE id = \$1 FOR UPDATE выполняется short-circuit оценка: если W_app \>= Q, шаг переходит в approved, оставшиеся pending слоты отменяются (cancelled_short_circuit), связанные sys_wakeups отменяются и токен DAG уходит по порту approved; иначе если W_app + W_rem \< Q, кворум математически недостижим, шаг немедленно переходит в rejected_rework или rejected_final с отменой остальных слотов и sys_wakeups; иначе при sequential активируется слот order_no + 1 (и ставится его SLA-wakeup), а при параллельных топологиях шаг остаётся в pending.

| **Сценарий топологии** | **Веса слотов \[w_i\]** | **Порог Q** | **Состояния слотов** | **W_app** | **W_rem** | **Итог оценки** |
|----|----|----|----|----|----|----|
| sequential (1 из 1) | \[1\] | 1 | \["approved"\] | 1 | 0 | STEP_APPROVED (short-circuit) |
| parallel_all (3 из 3, 1 отказ) | \[1, 1, 1\] | 3 | \["approved", "rejected", "pending"\] | 1 | 1 | STEP_REJECTED (1 + 1 \< 3, слот 3 отменён) |
| quorum (2 из 3, 1 отказ) | \[1, 1, 1\] | 2 | \["rejected", "pending", "pending"\] | 0 | 2 | STILL_WAITING (0 + 2 \>= 2) |
| quorum (2 из 3, 2 отказа) | \[1, 1, 1\] | 2 | \["rejected", "rejected", "pending"\] | 0 | 1 | STEP_REJECTED (0 + 1 \< 2) |
| weighted quorum (CFO=2, Legal=1, PM=1) | \[2, 1, 1\] | 3 | \["approved", "pending", "approved"\] | 3 | 1 | STEP_APPROVED (3 \>= 3, Legal отменён) |
| weighted quorum (отказ CFO=2) | \[2, 1, 1\] | 3 | \["rejected", "pending", "pending"\] | 0 | 2 | STEP_REJECTED (0 + 2 \< 3, вето CFO) |

### 3.2. Безопасный не-Turing-complete DSL условий переходов

Применение symfony/expression-language, eval() или строковых парсеров выражений **запрещено**: в 2026 году в symfony/expression-language опубликованы три серьёзные DoS-уязвимости (по бюллетеням Symfony CNA и базам уязвимостей: CVE-2026-109449, CVSS 8.7 — краш процесса PHP при освобождении неограниченно вложенного дерева AST<sup>4</sup>; CVE-2026-134791, CVSS 8.7 — квадратичный лексер на незакрытых комментариях /\*, подвешивающий процесс на 9–34 секунды<sup>3</sup>; CVE-2026-133760 — экспоненциальная проверка вложенных коротких тернаров<sup>5</sup>), а неосторожная регистрация функций открывает вектор RCE.

Условные ветвления (condition_branch и условные шаги вроде amount_minor \> 500_000_00) хранятся и вычисляются исключительно в виде **типизированного JSON AST (SafeExprAst)**, статически проверяемого GraphValidator при публикации. Разрешены только логические (and, or, not), сравнительные (eq, neq, gt, gte, lt, lte, in, not_in, contains_any, is_null, is_not_null) и ограниченные арифметические (add, sub, mul над int64/decimal без деления на переменную и возведения в степень) операторы. Операндами выступают литералы и строго allowlisted пути контекста (entity.\*, task.\*, initiator.dept_id, initiator.role_slugs, instance.round_no). Жёсткие лимиты защиты от DoS (depth \<= 8, nodes \<= 64, размер массива в in \<= 100) гарантируют линейное время вычисления O(\|V\|) в новом SafeExprEvaluator без регулярных выражений и вызовов методов PHP-объектов.

> JSON
>
> {\
> "op": "and",\
> "args": \[\
> { "op": "gt", "left": { "var": "entity.custom_data.amount_minor" }, "right": { "lit": 50000000 } },\
> { "op": "in", "left": { "var": "entity.custom_data.cost_center" }, "right": { "lit": \["capex", "construction"\] } }\
> \]\
> }

### 3.3. Динамическое разрешение согласующих, N:M отделы, SoD и дедупликация

Новый сервис ApproverResolver выполняется по принципу **late binding** в момент активации шага (до открытия write-транзакции, строго соблюдая инвариант I-4 — 0 межмодульных вызовов внутри DB::transaction()) через Contracts модулей OrgStructure, AccessControl и Attendance. Поскольку членство сотрудников в org.org_department_members имеет мощность N:M, контекстный отдел инициатора определяется детерминированным приоритетом: сначала явный department_id на задаче или записи Smart Process (если пользователь входит в него в текущем company_id), затем запись org_department_members с is_primary = true внутри company_id; при отсутствии is_primary среди нескольких отделов в той же компании политика ambiguous_dept_policy = 'fail' открывает инцидент APPROVER_DEPT_AMBIGUOUS, а 'deterministic_first' выбирает минимальный department_id с записью предупреждения в аудит шага.

Стратегия initiator_dept_head запрашивает через OrgStructure Contract цепочку предков отдела по ltree (org_departments.path @\> \$initiator_dept_path ORDER BY nlevel(path) DESC)<sup>78</sup>. Уровень пропускается и обход поднимается к родителю (nlevel - 1), если head_user_id IS NULL, руководитель неактивен/уволен либо срабатывает политика SoD (forbid_self_approval = true и head_user_id IN (initiator_id, task.author_id)). При достижении корня компании без подходящего руководителя срабатывает fallback_approver_rule (например, роль company_ceo из acc_roles), а если и fallback пуст — авто-одобрение запрещено и создаётся proc_incidents (NO_ELIGIBLE_APPROVER). Прочие стратегии поддерживаются симметрично: explicit_user проверяет активность пользователя в company_id; role_in_company извлекает всех активных носителей role_slug из acc_roles (подчиняя их заданной топологии parallel_any/parallel_all/quorum); entity_field_user читает UUID из системного или user_ref поля сущности; dept_deputy выбирает org_department_members(role = 'deputy') с fallback на initiator_dept_head.

Правило дедупликации повторяющегося согласующего (dedupe_policy) предотвращает бюрократические двойные подписи одного лица внутри одного раунда round_no: при skip_subsequent (дефолт), если пользователь U уже проголосовал approved на более раннем шаге того же proc_instance в текущем раунде, его слот всё равно записывается в proc_approval_assignments со статусом approved, acting_mode = 'auto_skipped_duplicate' и ссылкой на первичный шаг, мгновенно участвуя в пересчёте W_app без разрыва аудиторского следа. Режим keep_all сохраняет обязательность повторного голосования (критично для финальных финансовых контрольных точек), а require_escalated_other поднимает слот на руководителя выше по ltree.

### 3.4. Замещение Out-of-Office, ручное делегирование, Rework-циклы и SLA-гонки

Перед материализацией proc_approval_assignments ApproverResolver вызывает Attendance Contract (att_absences) для всего списка original_user_id. Если у сотрудника активно отсутствие с флагом замещения, effective_user_id выбирается по цепочке приоритетов: att_absences.deputy_user_id → org_department_members(role = 'deputy') → руководитель выше по ltree (с транзитивным обходом глубиной \<= 3 и множеством visited\[\] против цикла отпусков A → B → A). В строке proc_approval_assignments одновременно сохраняются original_user_id, effective_user_id, acting_mode = 'ooo_deputy' и absence_ref_id, что при голосовании формирует неизменяемый аудит «acted_by_user_id действовал по замещению за original_user_id». Дополнительно подписка на outbox-событие att.absence.activated позволяет опционально перемаршрутизировать уже открытые pending-слоты.

Ручное делегирование (POST /api/v1/processes/approvals/{stepId}/delegate) допускается при allow_delegation = true для effective_user_id активного слота (или роли с wfl.approval.force_delegate). Циклы A → B → A и длинные цепочки пресекаются проверкой массива delegation_chain_ids uuid\[\] (delegate_id = ANY(delegation_chain_ids) или cardinality \>= 3 → RFC 9457 422 approval_delegation_cycle / approval_delegation_depth_exceeded). В Tx0 AzGuard проверяет, что делегат обладает требуемой capability шага (required_delegate_capability) и не нарушает SoD (delegate_id \<\> initiator_id). Старый слот закрывается в delegated_out, а новый получает тот же weight, исходный original_user_id, нового effective_user_id, acting_mode = 'delegated' и расширенный delegation_chain_ids.

Возврат на доработку (reject_to_rework vs reject_final) реализован строго append-only без перезаписи прошлых решений: каждый цикл доработки инкрементирует proc_instances.current_round_no (при превышении max_rework_rounds, по умолчанию 10, процесс завершается как rejected с 422 rework_limit_exceeded). При повторной отправке (task.submit или сигнал rework_resubmitted) политика rework_policy = 'restart_all' запускает всю цепочку с round_no + 1, сохраняя предыдущие строки proc_approval_steps как неизменяемую историю; политика 'resume_from_rejecting_step' оставляет валидными ранее одобренные шаги до отклонившего узла (если не изменены критичные поля из invalidate_on_fields_changed\[\]) и создаёт новый proc_approval_steps с round_no + 1, начиная с отклонившего шага.

Дедлайн SLA в рабочих часах вычисляется новым детерминированным сервисом BusinessCalendarSlaCalculator поверх производственного календаря РФ из Calendar Contract (holidays\[\], предпраздничные shortened_days\[\] со сдвигом конца дня на -1ч, рабочие переносы transfer_workdays\[\]) и расписания компании (tz_name, work_start, work_end). Верифицированный пример: старт 2026-05-08T16:00+03:00 (предпраздничная пятница до 17:00), SLA +240 рабочих минут (4ч), выходные 05-09/05-10, праздник 05-11 → точный дедлайн 2026-05-12T12:00+03:00 (1ч в пятницу + 3ч во вторник с 09:00). При активации слота в одной TX ставятся wakeups по лестнице SLA: T1 (напр. 75% SLA — wfl_approval_reminder), T2 (100% SLA — wfl_approval_escalate: notify_superior \| escalate_up_ltree \| auto_delegate \| auto_reject \| open_incident), T3 (150% SLA — жёсткий таймаут/инцидент). Гонка «решение пользователя vs срабатывание WakeupDriver» исключается единым каноническим порядком блокировок proc_instances → proc_approval_steps FOR UPDATE → proc_approval_assignments → sys_wakeups: если пользователь коммитит решение первым, транзакция инкрементирует proc_approval_steps.version и переводит связанные sys_wakeups в cancelled, а воркер после разблокировки видит несовпадение status/version (плюс WHERE EXISTS fence на собственном лизе) и тихо завершает wakeup как obsolete; если первым коммитит WakeupDriver с escalate_up_ltree, старый слот получает escalated_out, а опоздавший HTTP-запрос пользователя получает 409 Conflict (approval_slot_escalated).

## 4. Блок 3. Smart Processes и Custom Entities: Архитектурный Shootout на PostgreSQL 19

Хранилище Smart Processes (50 сущностей × 50 полей, до 500k–1M записей на крупный аккаунт) жёстко ограничено платформенной архитектурой FlexCRM: **DB-per-account (acc\_\<hex\>)**, клонирование из **Golden Template DB (template_flexcrm_vN)**, батчевые rolling fleet-миграции cp_fleet_migrations на 100–5 000 БД (lock_timeout = 2s, statement_timeout = 60s), верификатор tools/bin/db verify, **ENABLE + FORCE RLS** под непривилегированной ролью crm_core_runtime и **PgBouncer transaction pooling**.

PostgreSQL 19 (GA 19 ноября 2026<sup>15</sup>) меняет баланс стратегий рядом ключевых свойств: нативный uuidv7() исключает случайные разбиения листьев B-Tree<sup>79</sup>; подсистема асинхронного I/O (io_min_workers/io_max_workers) ускоряет bitmap heap scan и vacuum (в официальных бенчмарках PG 18+ до 3×)<sup>19</sup>; B-Tree skip scan расширяет применимость составных индексов<sup>81</sup>; параллельный autovacuum индексов и streaming reads для GIN снижают накопление bloat<sup>19</sup>; REPACK (CONCURRENTLY) заменяет VACUUM FULL/CLUSTER без блокировки читателей и писателей на фазе копирования (с ACCESS EXCLUSIVE только на финальный swap, требуя lock_timeout и слоты max_repack_replication_slots)<sup>19</sup>; pg_plan_advice/pg_stash_advice позволяют фиксировать деградировавшие планы без деплоя<sup>15</sup>; JIT отключён по умолчанию, а дефолт max_locks_per_transaction поднят с 64 до 128<sup>15</sup>. Одновременно сохраняются два фундаментальных ограничения PG: прямое создание B-Tree индекса на VIRTUAL generated column не поддерживалось в PG 18.6<sup>85</sup> (и не заявлено в релиз-нотах PG 19<sup>19</sup>), а приведение JSONB-строки к timestamptz остаётся STABLE, требуя кастомных IMMUTABLE обёрток для expression-индексов<sup>87</sup>.

### 4.1. Инженерный анализ трёх стратегий

**Стратегия A (Pure JSONB + Partial Expression B-Tree + GIN jsonb_path_ops на одной таблице proc_entity_records)** ломается на масштабе 50 Smart Processes × 8 индексируемых полей (403 индекса на **одной** таблице). Во-первых, планировщик PostgreSQL на каждом запросе проверяет предикаты WHERE entity_def_id = ... всех сотен partial-индексов (линейный рост Planning Time, по механике аналогичный проверке сотен/тысяч constraint-предикатов, которая в опубликованных тестах TimescaleDB давала 50–200 ms на ~2 880 чанках<sup>89</sup>), что по расчётной оценке добавляет 18–30 ms чистого планирования к каждому запросу. Во-вторых, partial-индексы матчится на этапе планирования и **игнорируются в generic prepared plans** при параметризованном WHERE entity_def_id = \$1, провоцируя падение в Seq Scan<sup>90</sup>. В-третьих, GIN jsonb_path_ops не ускоряет сортировки и диапазоны, а по эмпирическому бенчмарку на 1M строк при совпадении 2.5% записей ускоряет поиск лишь в 1.5× (262 ms против 347 ms у jsonb_ops, против 2.8 ms на редких тегах)<sup>20</sup>. При этом Стратегия A всё равно требует привилегированного асинхронного DDL-воркера для CREATE INDEX CONCURRENTLY, плодя до 2 000 000 дивергентных объектов индексов на флоте из 5 000 БД.

**Стратегия B (Hybrid EAV + Managed Concurrent DDL cst\_\<slug\> через fld_ddl_ops)** даёт лучшую сырую скорость одиночной горячей таблицы и наименьший дисковый объём (по тестам PG 17/18 чтение отдельной нативной колонки на крупных документах превосходило JSONB 0.49 ms против 146 ms и писало 231 B WAL против 7 947 B<sup>21</sup>). Однако она фундаментально несовместима с операционной моделью FlexCRM. Почти любая форма ALTER TABLE (включая метаданный 1ms ADD COLUMN) запрашивает ACCESS EXCLUSIVE, что при наличии длинного аналитического SELECT запускает FIFO lock queue death spiral, блокируя все новые SELECT и истощая пул PgBouncer за секунды<sup>24</sup>. CREATE INDEX CONCURRENTLY невозможен в транзакции, требует прямого/session-соединения под привилегированной ролью и при сбое оставляет INVALID индексы<sup>7</sup>. Главное — на флоте из 5 000 БД каждая БД получает уникальный набор таблиц cst\_\<slug\> (+700 строк pg_class, ~4 600 pg_attribute, 100–200 динамических RLS-политик на аккаунт), разрушая Golden Template DB, tools/bin/db verify и превращая системную миграцию Smart Processes из 5 000 однородных операций в **до 250 000 динамических ALTER TABLE**, каждый из которых рискует упасть по lock_timeout = 2s.

**Стратегия C (Zero-DDL Metadata + 4 статические типизированные индексные проекции proc_idx_text, proc_idx_num, proc_idx_ts, proc_idx_uuid)** переносит проверенную модель Salesforce MT_Indexes / MT_Unique_Indexes<sup>1</sup> на PostgreSQL 19, заменяя строковые flex-колонки каноническим jsonb документом в proc_entity_records. Внутри той же транзакции записи вычисляется дифф изменённых индексируемых полей и выполняется точечный upsert/delete в 4 статические узкие таблицы (одновременно обслуживающие и кастомные поля tsk_tasks). След в системном каталоге строго константен (O(1) — 5 таблиц, 18 индексов, ~22–31 строка pg_class с учётом TOAST и 5 пар статических RLS-политик на любом числе сущностей и полей), Planning Time удерживается на уровне \< 0.5 ms, схема 100% идентична Golden Template на всех 5 000 БД, а crm_core_runtime вообще не нуждается в DDL-привилегиях. Компромиссом является ~2.1× больший дисковый объём относительно Стратегии B и write amplification при первичной вставке (1 основная + K узких pivot-строк; при апдейте одного поля обновляется лишь 1+1 строка), что полностью контролируется PG 19 параллельным autovacuum и онлайн-дефрагментацией REPACK (CONCURRENTLY)<sup>19</sup>.

### 4.2. Сводная матрица сравнения по 10 критериям (расчётная модель на PG 19)

**Параметры аналитической модели:** 50 Smart Processes × 50 полей (8 индексируемых, в среднем 6 заполненных на запись); масштабы N = 100 000 (горячая сущность 20 000 записей) и N = 1 000 000 (горячая сущность 250 000 записей); строка основной таблицы ~800 B (JSONB, 25 полей + 24 B заголовок + 15% page overhead) или ~600 B (нативные колонки); строка pivot ~110 B + два B-Tree индекса ~96 B/запись с PG 13+ дедупликацией; калибровка латентности по опубликованным тестам PG 18/19 (RLS InitPlan + composite index: 0.1–1.5 ms<sup>2</sup>; B-Tree 1M/10M lookup: \< 1 ms<sup>20</sup>; GIN jsonb_path_ops на 2.5% совпадений: 262 ms, вставка 1M строк с 5 индексами: 12.1 s против 1.9 s только с PK<sup>20</sup>).

| **\#** | **Инженерный критерий** | **Стратегия A (Pure JSONB + Partial Expr + GIN)** | **Стратегия B (Hybrid EAV + Managed Concurrent DDL cst\_\<slug\>)** | **Стратегия C (Zero-DDL Metadata + Typed Index Projections proc_idx\_\*)** |
|----|----|----|----|----|
| **1** | **Фильтр 2–4 полей + ORDER BY custom_date DESC + Keyset (расчётный p95, 100k / 1M)** | 28–55 ms / **95–190 ms** (планирование 18–30 ms; риск \> 150 ms и падения в Seq Scan при generic plan<sup>90</sup>) | **4–12 ms** / **15–42 ms** (планирование 0.3–0.4 ms, нативный B-Tree + BitmapAnd) | **6–18 ms** / **22–65 ms** (планирование 0.4–0.5 ms, Index-Only Scan по proc_idx_ts + EXISTS semi-join; с запасом \< 150 ms) |
| **2** | **Агрегация канбана (GROUP BY stage_id, COUNT(\*), SUM(amount), расч. 100k / 1M)** | 35–75 ms / 140–320 ms (распаковка/парсинг JSONB по каждой строке<sup>21</sup>) | 8–18 ms / 35–75 ms (нативное сканирование колонки) | 12–28 ms / 55–120 ms (Index-Only Scan INCLUDE(val_num) + Hash Join с INCLUDE(stage_id)) |
| **3** | **Диск и Write Amp (расчёт на 100k / 1M записей, 6 инд. полей)** | 143 MB / 1 431 MB; тяжёлая запись (GIN на 25 ключей + проверка 400 предикатов<sup>20</sup>) | 95 MB / 946 MB; мин. запись (0.8–3 ms), возможны HOT updates | 204 MB / 2 041 MB; 1.8–6.5 ms на insert (на update 1 поля — 1+1 строка); bloat снимается PG 19 REPACK (CONCURRENTLY)<sup>84</sup> |
| **4** | **Каталог PG 19 (pg_class / pg_attribute / pg_statistic) и relcache (50 SP × 50 полей)** | +406 / ~825 / ~415; 403 индекса на 1 таблице бьют по Planning Time | +700 / ~4 600 / ~3 100; рост relcache и давление каталога на shared_buffers<sup>2</sup> | **~22–31 / ~120 / ~45 — строго O(1) константа** при 5, 50 или 500 Smart Processes |
| **5** | **Golden Template DB, cp_fleet_migrations (5 000 БД) и tools/bin/db verify** | **Нарушает:** до 2M дивергентных индексов на флоте, дрейф хеша схемы | **Ломает критически:** до 250k динамических ALTER TABLE на флоте, дрейф таблиц/колонок/RLS | **Идеально (100%):** идентичный DDL во всех 5 000 БД и Golden Template, db verify по точному хешу |
| **6** | **ENABLE + FORCE RLS и непривилегированная роль crm_core_runtime** | 1 стат. политика, но для CREATE INDEX требуется отдельный привилегированный DDL-воркер | Требует генерации 100–200 динамических RLS-политик + роли \*\_migrator в runtime | **Статические RLS-политики** с InitPlan в миграциях ядра; crm_core_runtime **никогда не имеет DDL-прав**<sup>2</sup> |
| **7** | **PgBouncer transaction pooling и блокировки (ACCESS EXCLUSIVE)** | CREATE INDEX CONCURRENTLY вне транзакции, риск INVALID индексов<sup>93</sup> | ALTER TABLE берёт ACCESS EXCLUSIVE → FIFO lock queue death spiral<sup>24</sup>; CONCURRENTLY требует session-mode | **0 блокировок DDL, 100% транзакционный DML**, полная совместимость с PgBouncer transaction pooling<sup>6</sup> |
| **8** | **Смена типа поля, удаление, откат, pg_dump/восстановление** | Пересоздание expression-индексов; падения casts на грязных JSONB-данных | Перезапись таблицы под ACCESS EXCLUSIVE, риск «осиротевших» таблиц (как в EspoCRM<sup>22</sup>) | Мгновенная смена метаданных; асинхронный backfill в proc_idx\_\* через WakeupDriver батчами по 1 000 строк; однородный pg_dump |
| **9** | **Уникальность кастомных полей и multi_enum** | UNIQUE partial expression index (только скаляры, без multi_enum + DDL) | UNIQUE B-Tree (скаляры); для multi_enum нужна отдельная junction-таблица (как в Bitrix24<sup>23</sup>) | Нативный partial UNIQUE INDEX WHERE is_unique = true на proc_idx\_\*; multi_enum нативно через value_ord<sup>1</sup> |
| **10** | **Авто-генерация REST API, RBAC sp.\<slug\>.\*, события и MCP sp.\*** | Хрупкий генератор SQL-expressions и casts под разные типы JSONB | Динамические имена таблиц/колонок в SQL (риск SQLi, дрейфа метаданных и ORM) | Единый статический репозиторий + SavedViewQueryCompiler с allowlist proc_field_defs; права sp.\<slug\>.move_stage, события sp.\<slug\>.created / cst.\<slug\>.stage_changed и MCP sp.\* из метаданных |

### 4.3. Однозначный архитектурный вердикт и пороги эскалации

Для MVP и основного production-диапазона (до 500k–1M записей Smart Process на аккаунт) утверждается **Стратегия C (Zero-DDL Metadata + 4 статические типизированные индексные проекции proc_idx\_{text,num,ts,uuid})**. Пайплайн fld_ddl_ops и динамические таблицы cst\_\<slug\> **не внедряются**, что структурно гарантирует Safety \#19 («0 пользовательского DDL») и сохраняет 100% однородность флота. При включении is_indexed = true на существующем поле запускается Zero-Downtime Backfill: (1) index_state переводится в 'backfilling', а новые/обновляемые записи сразу синхронно пишут в proc_idx\_\*; (2) WakeupDriver (wakeup_type = 'sp_index_backfill') keyset-батчами по 1 000 строк (id \> \$last_id, бюджет \<= 50 ms/батч) дописывает проекции через INSERT ... ON CONFLICT DO UPDATE; (3) по завершении index_state переводится в 'ready', открывая фильтрацию/сортировку в SavedViewQueryCompiler. Выключение индекса переводит поле в 'dropping' и батчами удаляет строки из proc_idx\_\*. События sp.\<slug\>.created и cst.\<slug\>.stage_changed сохраняют канонические имена контракта packages/outbox, а вертикальные Smart Processes (source = 'vertical') дополнительно трекаются в packman-modules (mod_records).

Измеримым порогом для Enterprise escape hatch считается превышение **1 000 000 записей в одной сущности Smart Process** ИЛИ устойчивая деградация p95 канбан-агрегации (Q2) **\> 150 ms на протяжении 7 дней**. На Уровне 1 (без DDL-дрейфа) включается статическая таблица инкрементальных счётчиков tasks.proc_entity_stage_stats (обновляется в транзакции StageTransitioner, чтение канбана \< 2 ms). На Уровне 2 (при \> 2M записей в одной сущности) выделяется read-only материализованная проекция в изолированной схеме sp_olap (исключённой из хеша tools/bin/db verify ядра tasks) под управлением \*\_migrator с lock_timeout = 2s.

## 5. Блок 4. Лёгкий DB-backed DAG Workflow Engine, WakeupDriver и шов к Temporal

Ядро DynamicProcesses реализует транзакционный DB-backed оркестратор на PostgreSQL 19 (single-TX коммит состояния, токенов, шагов, wakeups и outbox-намерений<sup>30</sup>), строго соблюдающий инвариант I-4 (0 сетевого/файлового I/O внутри DB::transaction()) без внешних брокеров на старте.

### 5.1. Таксономия узлов DAG и статический GraphValidator (Safety \#20)

Иммутабельный граф в proc_versions.graph_json (schema_version: 1, graph_hash = sha256(jcs(graph_json)) по RFC 8785<sup>95</sup>) поддерживает 11 типов узлов: trigger, condition_branch, approval_step, create_task_from_template, move_entity_stage, wait_event, wait_timer, emit_outbox_command, parallel_fork, parallel_join, end. Публикация (POST /api/v1/processes/definitions/{id}/publish, право wfl.definition.publish — разделение обязанностей с wfl.definition.edit) допускается исключительно после прохождения всех 10 правил GraphValidator (при провале — RFC 9457 422 с массивом violations\[\]):

| **\#** | **Правило GraphValidator** | **Алгоритм статической проверки** | **Код ошибки RFC 9457** |
|----|----|----|----|
| **1** | **Структурная валидность и allowlist узлов** | JSON Schema, уникальность node.id, принадлежность к 11 типам узлов, корректность выходных портов (out, true/false, approved/rejected_rework/rejected_final). | WFL_GRAPH_SCHEMA_INVALID |
| **2** | **Потолок ресурсов (Class C)** | nodes \<= 100, edges \<= 200, максимальная глубина ацикличного пути depth \<= 30, fan-out одного parallel_fork \<= 10. | WFL_GRAPH_QUOTA_EXCEEDED |
| **3** | **Ровно 1 trigger и \>= 1 end** | count(type='trigger') == 1, in_degree(trigger) == 0; count(type='end') \>= 1, out_degree(end) == 0. | WFL_GRAPH_ROOT_OR_END_INVALID |
| **4** | **Достижимость и отсутствие тупиков** | Forward BFS от trigger покрывает 100% узлов; Backward BFS от всех end покрывает 100% узлов. | WFL_GRAPH_UNREACHABLE_OR_DEADEND |
| **5** | **Ацикличность DAG + контролируемый Rework** | После исключения рёбер edge_kind = 'rework' граф обязан пройти топологическую сортировку Кана (\` | sorted |
| **6** | **Баланс parallel_fork / parallel_join** | Проверка SP-структуры (dominator/postdominator): у каждого fork ровно один парный join (join.fork_node_id = fork.id), все ветки сходятся строго в свой join (запрет перекрёстных рёбер и выхода мимо join), join_mode IN ('all','any','quorum'). | WFL_GRAPH_FORK_JOIN_UNBALANCED |
| **7** | **Валидация SafeExprAst и типов** | Проверка глубины AST \<= 8, узлов \<= 64, совместимости типов операндов с proc_field_schemas целевой сущности. | WFL_GRAPH_EXPR_INVALID |
| **8** | **Ссылочная целостность метаданных** | Проверка существования в company_id: role_slug в acc_roles, template_id в tsk_templates, target_stage_id в proc_entity_stages/tsk_stages, entity_def_id в proc_custom_entities. | WFL_GRAPH_REF_NOT_FOUND |
| **9** | **Allowlist команд emit_outbox_command** | Разрешены только зарегистрированные внутренние команды/события (уведомления, Chatom, Wire-команды); запрет произвольных внешних URL. | WFL_GRAPH_COMMAND_FORBIDDEN |
| **10** | **Запрет рекурсии триггеров между процессами** | Статический граф Trigger → Effect по всем опубликованным proc_definitions в company_id: любой цикл (A триггерит B, B триггерит A) блокирует публикацию (дополнительно runtime-ограничитель causation_depth \<= 5 в proc_instances). | WFL_GRAPH_TRIGGER_RECURSION |

### 5.2. Пиннинг версий (Safety \#22), токены исполнения и Equal Jitter

При старте proc_instances.version_id фиксируется на proc_definitions.current_published_version_id, а триггер PG 19 trg_proc_instances_pin_version BEFORE UPDATE блокирует любое последующее изменение version_id или engine. Новая публикация переводит предыдущую версию в retired (сохраняя её иммутабельной через trg_proc_versions_immutable для доживающих инстансов), а новые запуски идут на свежую published версию<sup>29</sup>.

Параллельные ветки отслеживаются таблицей tasks.proc_tokens: узел parallel_fork переводит родительский токен в waiting_join и порождает K дочерних токенов (branch_index = 0..K-1). При достижении parallel_join под SELECT ... FROM tasks.proc_tokens WHERE id = \$parent_token_id FOR UPDATE инкрементируется arrived_branches; при выполнении условия join_mode (all/any/quorum) родительский токен возобновляется, а при any оставшиеся активные дочерние токены и их sys_wakeups каскадно отменяются. Локальные детерминированные шаги исполняются внутри короткой транзакции с лимитом max_inline_hops = 10 за тик (далее продолжение переносится в sys_wakeups с due_at = clock_timestamp()). Узлы с внешними эффектами (emit_outbox_command, кросс-клеточный WireClient) в TX1 переводят proc_steps.status в 'dispatched', вычисляют RFC 8785 JCS idempotency_key = sha256(jcs({instance_id, step_id, round_no, attempt_no, payload}))<sup>95</sup> и кладут намерение в packages/outbox (carrier_outbox); сетевая доставка идёт вне TX, а результат фиксируется в TX2 строго по WHERE id = \$step_id AND fencing_token = \$expected AND status = 'dispatched'.

Транзиентные ошибки регистрируются в tasks.proc_incidents и перепланируются через sys_wakeups (wakeup_type = 'wfl_incident_retry') по алгоритму **Equal Jitter** (base = 5 s, cap = 900 s, максимум 8 попыток)<sup>97</sup>:

<img src="06_Архитектура Tasks и DynamicProcesses FlexCRM_files/media/image1.png" style="width:6.45833in;height:0.68872in" />

Формула даёт окна \[2.5–5.0 s\] на 1-й попытке, \[5.0–10.0 s\] на 2-й, \[20–40 s\] на 4-й, \[80–160 s\] на 6-й и \[320–640 s\] на 8-й, гарантируя минимальную разгрузочную паузу expo/2 при сглаживании thundering herd<sup>97</sup>. По исчерпании 8 попыток или при невосстановимой бизнес-ошибке инцидент переходит в open_manual для ручного retry / skip_step / cancel_instance (паттерн Camunda Operate<sup>29</sup>).

### 5.3. Единый платформенный WakeupDriver (sys_wakeups)

Таблица tasks.sys_wakeups консолидирует все отложенные задачи аккаунта acc\_\<hex\> (полный запрет per-module cron): tsk_recurrence_materialize, tsk_kpi_reconcile, wfl_step_resume, wfl_timer_fire, wfl_incident_retry, wfl_approval_reminder, wfl_approval_escalate, sp_index_backfill, sp_index_drop, crm_rotten_check, cal_reminder_fire, cal_recurrence_expand, cal_booking_hold_expire, att_shift_autoclose_16h.

Вместо неэффективной проверки OR (status = 'leased' AND lease_expires_at \< clock_timestamp()) (вынуждающей читать heap-строки всех активных лизов с прошедшим due_at) вводится единая индексная колонка **available_at**: при создании (pending) available_at = due_at, а при захвате лиза (leased) available_at = lease_expires_at = clock_timestamp() + lease_ttl (исходный due_at сохраняется неизменным для метрики лага). Это переводит выборку в чистый диапазонный Index Scan по (wakeup_type, available_at ASC, id ASC) WHERE status IN ('pending', 'leased'). Защита от голодания типов при всплеске одного класса задач (например, 10 000 напоминаний календаря) достигается без WindowAgg и без контенции пустых батчей (row_number() OVER + SKIP LOCKED в отдельном CTE страдает от простоя воркеров и полного скана очереди<sup>101</sup>) через **CROSS JOIN LATERAL с per-type квотами и FOR UPDATE SKIP LOCKED внутри LATERAL**<sup>8</sup>:

> SQL
>
> -- Fair batch claim (PgBouncer-ready, 0 pg_advisory_lock, 0 WindowAgg, 0 OR-predicate)\
> WITH type_quotas(wakeup_type, max_items) AS (\
> VALUES\
> ('wfl_approval_escalate', 10),\
> ('wfl_step_resume', 15),\
> ('wfl_timer_fire', 10),\
> ('wfl_approval_reminder', 5),\
> ('wfl_incident_retry', 5),\
> ('tsk_recurrence_materialize', 5),\
> ('sp_index_backfill', 5),\
> ('cal_reminder_fire', 10),\
> ('cal_booking_hold_expire', 5),\
> ('cal_recurrence_expand', 5),\
> ('crm_rotten_check', 5),\
> ('att_shift_autoclose_16h', 5)\
> ),\
> claimed AS (\
> SELECT w.id\
> FROM type_quotas q\
> CROSS JOIN LATERAL (\
> SELECT sw.id\
> FROM tasks.sys_wakeups sw\
> WHERE sw.status IN ('pending', 'leased')\
> AND sw.wakeup_type = q.wakeup_type\
> AND sw.available_at \<= clock_timestamp()\
> ORDER BY sw.available_at ASC, sw.id ASC\
> LIMIT q.max_items\
> FOR UPDATE OF sw SKIP LOCKED\
> ) w\
> )\
> UPDATE tasks.sys_wakeups sw\
> SET status = 'leased',\
> lease_owner = \$1,\
> lease_token = nextval('tasks.sys_wakeups_lease_seq'),\
> lease_expires_at = clock_timestamp() + make_interval(secs =\> \$2),\
> available_at = clock_timestamp() + make_interval(secs =\> \$2),\
> attempts = sw.attempts + 1,\
> updated_at = clock_timestamp()\
> FROM claimed c\
> WHERE sw.id = c.id\
> RETURNING sw.\*;

Обработчик открывает per-company TenantSqlTransaction (SET LOCAL ROLE crm_core_runtime, SET LOCAL flexcrm.company_id = \$wakeup.company_id) и защищает доменную мутацию жёстким **WHERE EXISTS fence** по активному табличному лизу<sup>9</sup> (повторно проверяемому при переводе wakeup в done):

> SQL
>
> -- Пример fenced-мутации доменного состояния + закрытия лиза в одной TX\
> UPDATE tasks.proc_approval_steps s\
> SET status = 'escalated_failed', version = s.version + 1, resolved_at = clock_timestamp()\
> WHERE s.id = \$step_id\
> AND s.status = 'pending'\
> AND s.version = \$expected_version\
> AND EXISTS (\
> SELECT 1 FROM tasks.sys_wakeups w\
> WHERE w.id = \$wakeup_id\
> AND w.status = 'leased'\
> AND w.lease_owner = \$worker_id\
> AND w.lease_token = \$lease_token\
> AND w.lease_expires_at \> clock_timestamp()\
> );\
> \
> UPDATE tasks.sys_wakeups\
> SET status = 'done', completed_at = clock_timestamp(), updated_at = clock_timestamp()\
> WHERE id = \$wakeup_id\
> AND status = 'leased'\
> AND lease_owner = \$worker_id\
> AND lease_token = \$lease_token\
> AND lease_expires_at \> clock_timestamp();\
> -- Если затронуто 0 строк -\> ROLLBACK транзакции (лиз протух и перехвачен)

Телеметрия экспортирует per-type wakeup_lag_seconds = max(extract(epoch from clock_timestamp() - due_at)) (порог алерта \> 30 s для SLA/таймеров и \> 300 s для рекуррентности), wakeup_expired_lease_reclaims_total и wakeup_dead_letter_total. В облаке работает пул воркеров с опциональным Redis PUBLISH nudge; в boxed-профиле тот же WakeupDriver прозрачно деградирует в режим local_sweep (единый планировщик раз в 5–10 с), исполняющий ровно те же fenced SQL-запросы.

### 5.4. Формальный шов миграции к внешнему Temporal (Trigger-Gated)

На старте Temporal **не внедряется**: для PHP его воркеры работают исключительно через отдельный Go-сервер RoadRunner и gRPC, что нарушает простоту stateless PHP-FPM стека и требует контроля утечек памяти long-lived процессов<sup>10</sup>. Активация шва триггерится строго при достижении **\> 10 продуктовых многонедельных кросс-клеточных саг** (с распределёнными компенсациями между crm-core, billing, vaulter, edms и внешними ERP).

С Дня 1 в modules/crm-core/DynamicProcesses/Contracts/ фиксируются два порта: WorkflowRuntimePort (startInstance, cancelInstance, describeInstance) и WorkflowSignalPort (signalApprovalDecision, signalDomainEvent, signalExternalCallback). Выбор реализации идёт по иммутабельному полю proc_versions.engine IN ('db_dag', 'temporal'), копируемому в proc_instances.engine (рядом с external_workflow_id, external_run_id). Стратегия сосуществования не требует миграции живых процессов: все старые proc_instances доживают на DbDagRuntimeAdapter (Safety \#22), а новые версии с engine = 'temporal' маршрутизируются в TemporalRuntimeAdapter с политикой VersioningBehavior::Pinned<sup>31</sup>. Все вызовы доменных модулей (Tasks, Crm, Vaulter) из обоих движков проходят через единый контракт packages/wire с детерминированным RFC 8785 JCS ключом \`operation_id = 'wf1:' \|

\| sha256(jcs({instance_id, node_id, round_no, action, input}))\`<sup>95</sup>, поэтому подключение Temporal требует **0 строк изменений** в доменных модулях.

## 6. Блок 5. Ядро задач: DAG-зависимости, Чек-листы, Шаблоны, RRULE, Приёмка и KPI

### 6.1. DAG-зависимости (tsk_task_dependencies, FS\|SS\|FF\|SF, Safety \#1)

Таблица tasks.tsk_task_dependencies хранит направленные связи (predecessor_task_id → successor_task_id) с dependency_type IN ('FS', 'SS', 'FF', 'SF'), lag_minutes (отрицательный = lead time) и ограничением CHECK (predecessor_task_id \<\> successor_task_id). В условиях READ COMMITTED две параллельные транзакции (TX1: A→B, TX2: B→A) не видят незакоммиченных вставок друг друга и могут совместно образовать цикл. Для PgBouncer transaction pooling<sup>6</sup> перед проверкой графа и квоты захватывается детерминированный **транзакционный** advisory lock компании (автоматически освобождается на COMMIT/ROLLBACK, без запрещённого сессионного pg_advisory_lock и нестабильного hashtext()<sup>7</sup>), а обход использует нативную конструкцию PG 19 WITH RECURSIVE ... CYCLE<sup>14</sup>:

> SQL
>
> -- 1. Сериализация мутаций графа зависимостей компании (время удержания ~1-3 ms, PgBouncer-safe)\
> SELECT pg_advisory_xact_lock(\
> ('x' \|\| substr(md5('tsk_dep:' \|\| \$company_id::text), 1, 16))::bit(64)::bigint\
> );\
> \
> -- 2. Проверка принадлежности обеих задач company_id + проверка Class C квоты \<= 500 рёбер/проект\
> -- (выполняется под тем же xact-локом — исключает гонку превышения лимита 500!)\
> \
> -- 3. Проверка ацикличности: достижим ли predecessor ($`1)изsuccessor(`$<!-- -->2)?\
> WITH RECURSIVE reach(task_id, depth) AS (\
> SELECT d.successor_task_id, 1\
> FROM tasks.tsk_task_dependencies d\
> WHERE d.company_id = \$company_id\
> AND d.predecessor_task_id = \$successor_task_id\
> UNION ALL\
> SELECT d.successor_task_id, r.depth + 1\
> FROM tasks.tsk_task_dependencies d\
> JOIN reach r ON d.predecessor_task_id = r.task_id\
> WHERE d.company_id = \$company_id\
> AND r.depth \< 100\
> )\
> CYCLE task_id SET is_cycle USING path\
> SELECT EXISTS (\
> SELECT 1 FROM reach WHERE task_id = \$predecessor_task_id\
> ) AS would_create_cycle;

При would_create_cycle = true запись отклоняется до INSERT с RFC 9457 422 tsk_dependency_cycle_detected. Каскадный сдвиг дат (auto_schedule_dag = true на проекте, лимит \<= 200 задач за операцию) выполняется в топологическом порядке: FS сдвигает S.planned_start_at \>= add_work_minutes(P.due_at, lag); SS — S.planned_start_at \>= add_work_minutes(P.planned_start_at, lag); FF — S.due_at \>= add_work_minutes(P.due_at, lag); SF — S.due_at \>= add_work_minutes(P.planned_start_at, lag). При удалении промежуточной задачи B в цепочке A → B → C по умолчанию срабатывает ON DELETE CASCADE (с публикацией tsk.dependency.unlinked); при явном флаге bridge_dependencies = true под тем же pg_advisory_xact_lock для пар FS/FS предварительно создаются транзитивные рёбра A → C с суммарным lag_A_B + lag_B_C (с перепроверкой квоты 500 и ON CONFLICT DO NOTHING).

### 6.2. Чек-листы и иерархические шаблоны (tsk_templates, tsk_template_children)

Квота чек-листа tasks.max_checklist_items = 200 проверяется транзакционно под SELECT id FROM tasks.tsk_tasks WHERE id = \$task_id FOR UPDATE + COUNT(\*) \< 200 (превышение → 422 quota_exceeded); отмечать пункты вправе assignee_id, coassignee и author_id (watcher → 403). Иерархические шаблоны tsk_templates (source = 'manual' \| 'vertical', вертикальные трекаются в packman-modules.mod_records) описывают дерево узлов в tsk_template_children (depth \<= 5, nodes \<= 100, относительные смещения relative_start_offset_min / relative_due_offset_min, calendar_mode = 'business' \| 'calendar', checklist_items_json, intra_dependencies_json). При сохранении шаблона TemplateGraphValidator отклоняет циклы как в parent_node_key, так и в intra_dependencies_json.

Атомарная материализация (crm-core.tasks.create_from_template) исполняется в два этапа: (1) в Tx0 загружается шаблон, разрешаются динамические правила исполнителей и читаются скалярные плейсхолдеры целевой сущности ({{target.title}}, {{target.number}}, {{anchor_date}}) через её Contract с подстановкой строго в SafePlaceholderInterpolator (0 eval/Twig) и расчётом абсолютных дат через BusinessCalendarSlaCalculator; (2) в единой DB::transaction() с pg_advisory_xact_lock вставляются все tsk_tasks, tsk_checklist_items, tsk_task_dependencies, tsk_task_targets и outbox-события tsk.task.created.

### 6.3. Instance-First Recurrence (tsk_recurrence_rules + rlanvin/php-rrule, Safety \#4)

Модель Instance-First материализует предстоящие задачи на ops-окно tasks.recurrence_window_days = 30 в tasks.tsk_tasks силами WakeupDriver (wakeup_type = 'tsk_recurrence_materialize'). Поскольку в PHP 8.1+ изменилось поведение DateTime::setTime на осеннем переводе DST, а rlanvin/php-rrule без разделения плавающего времени и таймзоны привязывает DTSTART к UTC Z<sup>16</sup>, правило хранит раздельно rfc5545_rrule (строго без Z/TZID), IANA tz_name, wall_time time и anchor_local_date date. Генератор выполняет шаги последовательно:

1.  php-rrule итерирует календарные даты строго в UTC на полночь (\`DTSTART = anchor_local_date \|

\| 'T00:00:00Z') в окне (materialized_until, today_in_tz + 30 days\], полностью изолируя библиотеку от DST<sup>16</sup>. 2. Для каждой даты DвDateTimeZone(\$tz_name)собирается(D, wall_time): весенний несуществующий разрыв сдвигается вперёд на первый валидный локальный момент, осенний дубль детерминированно берёт первое наступление до перевода стрелок; occurrence_key = YYYY-MM-DD'T'HH24:MI. 3. Дедупликация выполняется атомарно нативной конструкцией PostgreSQL 19 ON CONFLICT DO SELECT\[cite: 15, 17, 106\] с отличием вставки от уже существующей строки через PG 18/19OLDвRETURNING\[cite: 17, 81\] (а неxmax = 0, который одинаково равен 0\` для новой и немодифицированной старой строки!):

> SQL
>
> INSERT INTO tasks.tsk_tasks (company_id, recurrence_rule_id, occurrence_key, task_type_id, title, author_id, assignee_id, due_at, custom_data)\
> VALUES (\$1, \$2, \$3, \$4, \$5, \$6, \$7, \$8, \$9)\
> ON CONFLICT (company_id, recurrence_rule_id, occurrence_key)\
> WHERE recurrence_rule_id IS NOT NULL\
> DO SELECT\
> RETURNING id, (old.id IS NULL) AS was_inserted;

4.  При правках соблюдается Safety \#4: режим this_only ставит tsk_tasks.recurrence_detached = true только на редактируемом экземпляре; режим future_template инкрементирует rule_version и **никогда не трогает** прошлые (due_at \<= now()), запущенные (status \<\> 'open') и отсоединённые (recurrence_detached = true) задачи, пересобирая лишь будущие нетронутые open-экземпляры. Пауза/возобновление при catchup_policy = 'skip_missed' сдвигает materialized_until до GREATEST(materialized_until, current_date_in_tz), предотвращая лавину просроченных задач; удаление правила переводит его в status = 'deleted' с сохранением всех созданных задач.

### 6.4. FSM задач, соисполнители, приёмка, таймеры и KPI (Safety \#2, \#3)

Единственным путём изменения tsk_tasks.status (open \| in_progress \| waiting \| review \| done \| cancelled) является StateMachine::fire (включая перемещение по колонкам tsk_stages.auto_status и вызовы MCP/Workflow; верифицируется PHPStan ast-facts + SingleWritePathTest). Гарды переходов жёстко разделяют роли: task.submit (in_progress → review) и task.complete (in_progress → done, только при requires_acceptance = false) разрешены **строго actor_id === task.assignee_id** (соисполнитель, автор и наблюдатель получают 403 tsk_assignee_only); task.accept (review → done) и task.reject (review → in_progress, rework_count++, обязателен reject_reason) разрешены **строго actor_id === task.author_id OR AzGuard::has('tsk.task.accept')**. Соисполнители (tsk_task_coassignees, квота \<= 20 под FOR UPDATE задачи) вправе закрывать чек-лист и трекать время, но полностью исключены из закрытия и KPI; наблюдатели (tsk_task_watchers) получают только чтение и уведомления.

Конкурентный старт таймеров защищён частичным уникальным индексом uq_tsk_timers_one_active_per_user ON tasks.tsk_timers (company_id, user_id) WHERE stopped_at IS NULL (второй параллельный старт без auto_stop_previous = true возвращает 409 Conflict). Остановка таймера атомарно закрывает tsk_timers.stopped_at, вставляет строку tasks.tsk_time_logs и публикует tsk.timelog.added в packages/outbox (строго read-only потребитель Attendance для аналитики ТК РФ). Агрегат tasks.tsk_user_performance_daily (PRIMARY KEY (company_id, user_id, stat_date)) ведётся **исключительно по user_id = tsk_tasks.assignee_id**: в транзакции StateMachine::fire обновляются submitted_count, completed_count, completed_on_time_count (completed_at \<= due_at), completed_overdue_count и rework_reject_count (метрики: on_time_rate = completed_on_time_count / NULLIF(completed_count, 0), rework_rate = rework_reject_count / NULLIF(submitted_count, 0)), а logged_seconds учитывается по tsk_time_logs.user_id отдельно от assignee_kpi.

## 7. Блок 6. Saved Views, Компиляция динамических запросов и Протокол верификации

### 7.1. SavedViewQueryCompiler и Keyset Pagination под RLS и AzGuard

Поскольку существующий Visibility::visibleTo() не поддерживает LIKE, ltree, рекурсивные CTE и raw SQL, новый компонент SavedViewQueryCompiler разделяет запрос на **Tx0 (резолвинг скоупов безопасности)** и **Tx1 (единый параметризованный SQL под PG 19 RLS InitPlan)**. В Tx0 AzGuard для active_role_id определяет data_scope (none \| own \| department \| department_tree \| company \| holding_tree): для department/department_tree OrgStructure Contract возвращает плоский массив visible_user_ids uuid\[\] (или visible_dept_ids uuid\[\] при \> 500 сотрудниках, разрешая ltree полностью внутри OrgStructure без кросс-схемных join); для аддитивного скоупа member_of_group SocKit Contract возвращает actor_group_ids uuid\[\], преобразуемые в actor_group_project_ids uuid\[\] по tsk_projects.group_id; для holding_tree OrgStructure Contract отдаёт holding_company_ids uuid\[\] для SET LOCAL flexcrm.holding_company_ids.

AST фильтров/сортировок из sys_saved_views валидируется по строгому allowlist (системные колонки + proc_field_defs текущего типа/сущности со статусом index_state = 'ready'); любые литералы биндятся строго PDO-параметрами ($`1..`$N), операторы prefix/contains экранируют %/\_ и маппятся на val_norm LIKE \$p ESCAPE '\\ (text_pattern_ops) или ILIKE по gin_trgm_ops. В Tx1 накладываются два слоя защиты: PG 19 ENABLE + FORCE RLS с InitPlan (0.1–1.5 ms по бенчмаркам RLS<sup>2</sup>) и ActiveRoleGrantCondition ∨ member_of_group ∨ участие в задаче (assignee_id, author_id, coassignees, watchers). Каждый фильтр по кастомному полю компилируется в коррелированный EXISTS по proc_idx\_{text,num,ts,uuid} (PG 19 трансформирует его в Semi-Join по составному B-Tree индексу):

> SQL
>
> AND EXISTS (\
> SELECT 1 FROM tasks.proc_idx_num n\
> WHERE n.company_id = r.company_id AND n.owner_kind = 'sp_record'\
> AND n.scope_id = r.entity_def_id AND n.field_id = \$field_amount_id\
> AND n.owner_id = r.id AND n.val_num \>= \$min_amount\
> )\
> AND EXISTS (\
> SELECT 1 FROM tasks.proc_idx_text tx\
> WHERE tx.company_id = r.company_id AND tx.owner_kind = 'sp_record'\
> AND tx.scope_id = r.entity_def_id AND tx.field_id = \$field_tags_id\
> AND tx.owner_id = r.id AND tx.val_norm = ANY(\$tags_arr)\
> )

Для **Keyset Pagination по nullable колонкам** (где стандартное сравнение кортежей (col, id) \< (\$1, \$2) теряет NULL-строки из-за трёхзначной логики SQL, а одного NULLS LAST недостаточно<sup>107</sup>) применяются два детерминированных паттерна. Для nullable системных дат (tsk_tasks.due_at) используется составной expression-индекс на COALESCE(due_at, '-infinity'::timestamptz) DESC, id DESC с идентичным COALESCE в WHERE и ORDER BY, удерживая все строки в одном непрерывном диапазоне индекса<sup>107</sup>. Для nullable кастомных полей Стратегии C (ORDER BY cf.contract_date DESC NULLS LAST), где proc_idx_ts является разреженной (sparse), base64url-курсор кодирует {"phase": "non_null" \| "null", "val": "...", "id": "\<uuidv7\>"}: Phase 1 идёт строго по B-Tree proc_idx_ts (company_id, owner_kind, scope_id, field_id, val_ts DESC, owner_id DESC) с не-NULL seek (p.val_ts, p.owner_id) \< (\$c_val, \$c_id) до LIMIT 50; если Phase 1 вернула K \< 50 строк, Phase 2 добирает 50 - K записей с пустым полем через proc_entity_records r WHERE NOT EXISTS (SELECT 1 FROM tasks.proc_idx_ts p WHERE ... AND p.owner_id = r.id) AND r.id \< \$c_id ORDER BY r.id DESC (анти-джойн оптимизирован в PG 19 для NOT NULL ключей<sup>108</sup>).

### 7.2. Демаркация существующих контрактов Axioma/FlexCRM и новых компонентов, интеграция VerticalHost

Во избежание смешения существующих пакетов и нового кода Сессия 2 строго соблюдает следующую границу ответственности:

| **Категория** | **Существующие контракты (из контекста FlexCRM / Axioma)** | **Новые компоненты модулей Tasks и DynamicProcesses** |
|----|----|----|
| **Хранение представлений и владения** | axiomasoft/packman 0.1.2: packman-panels (sys_saved_view_scopes, sys_saved_views), packman-modules (mod_modules, mod_records) | SavedViewQueryCompiler, RLS-расширение на sys_saved_views, трекинг вертикальных записей в mod_records |
| **Доступ, транзакции и тарифы** | TenantSqlTransaction, AzGuard, Visibility::visibleTo(), ActiveRoleGrantCondition, Tariffler, acc_roles | Гранулярные проверки sp.\<slug\>.\*, Tx0-резолвинг member_of_group и holding_tree |
| **FSM, процессы и планировщик** | StateMachine::fire, StageTransitioner, GraphValidator, WakeupDriver, packages/outbox (carrier_outbox), packages/wire (WireClient) | SafeExprEvaluator, ApproverResolver, BusinessCalendarSlaCalculator, DbDagRuntimeAdapter, WorkflowRuntimePort, WorkflowSignalPort, FieldSchemaResolver, FieldValueValidator, TemplateGraphValidator, SafePlaceholderInterpolator |
| **Сквозные модули и MCP** | OrgStructure (org_companies, org_departments, org_department_members), Attendance (att_absences), Calendar, SocKit, Chatom, Vaulter (v_node), VerticalHost, knowkit/mcp-bridge, AgenTools, CanonicalToolRegistry, McpScopeAuthenticator, ConfirmationGate, ai_pii_map | TasksVerticalRegistryContract, DynamicProcessesVerticalRegistryContract, TargetMetadataResolverContract, 15 Boundary-Free MCP-обработчиков (tsk.\*, wfl.\*, sp.\*) |

Отраслевые вертикали (например, modules/verticals/Construction) подключаются строго через декларативные контракты TasksVerticalRegistryContract::registerBlueprint (регистрирует verticalKey, taskTypes\[\], taskTemplates\[\], allowedTargetTypes\[\] вроде cns_work_order и адаптер TargetMetadataResolverContract) и DynamicProcessesVerticalRegistryContract::registerTemplates (регистрирует шаблоны цепочек согласования и Smart Processes в proc_templates с source = 'vertical'), фиксируя владение в packman-modules (mod_modules, mod_records). При этом ядро Tasks/DynamicProcesses не содержит ни единого упоминания конкретной отрасли (гейт ChassisProductLiteralTest), а установка шаблона POST /api/v1/processes/templates/{id}/install создаёт лишь proc_definitions (current_published_version_id IS NULL) и proc_drafts, **никогда не публикуя** proc_versions (Safety \#23).

### 7.3. Обязательная матрица Security / Concurrency / Negative тестов (Phase 04)

| **Группа / Гейт** | **Тест-кейс** | **Механика выполнения (PCNTL / PHPUnit / SQL)** | **Критерий приёмки (Release Blocker)** |
|----|----|----|----|
| **Concurrency — Safety \#1** | Параллельное добавление A→B и B→A в tsk_task_dependencies | 2 pcntl_fork процесса с барьером одновременного старта в разных TX | Ровно 1 процесс получает 201, второй — 422 tsk_dependency_cycle_detected; в БД 0 циклов |
| **Concurrency — SLA Race** | Параллельное POST .../approve vs WakeupDriver wfl_approval_escalate | 2 pcntl_fork процесса на один proc_approval_steps | Ровно 1 исход побеждает: либо решение принято и wakeup=obsolete, либо эскалация прошла и HTTP=409; 0 двойных переходов |
| **Concurrency — Timers** | Параллельный старт 2 таймеров одного user_id на разных задачах | 2 pcntl_fork процесса POST /tasks/{id}/timers/start | Ровно 1 201, второй 409 (отлов 23505 по uq_tsk_timers_one_active_per_user) |
| **Concurrency — Publish** | Одновременная публикация 2 версий одного proc_definition | 2 pcntl_fork процесса POST /processes/definitions/{id}/publish | Сериализация FOR UPDATE; строго 1 published версия, предыдущая retired, второй запрос 409 |
| **Safety \#2** | Единственный мутатор FSM (SingleWritePathTest + PHPStan ast-facts) | Статический анализ AST + runtime-тест прямого апдейта статуса | 0 нарушений PHPStan; 100% смен статусов задач, версий, инстансов, согласований и стадий SP идут через StateMachine::fire |
| **Safety \#3** | Соисполнитель: запрет submit/complete и исключение из KPI | HTTP submit/complete от coassignee; закрытие от assignee; аудит tsk_user_performance_daily | Соисполнитель получает 403 tsk_assignee_only; чек-лист/время доступны; KPI начисляется строго assignee_id |
| **Safety \#4** | Правка RRULE + переход DST (Europe/Berlin) | Материализация через весенний и осенний DST + правка future_template | Прошлые и отсоединённые инстансы неизменны; wall_time (09:00) сохраняется; повторный тик не создаёт дублей |
| **Safety \#19** | Запрет runtime DDL под crm_core_runtime | Создание SP + 10 полей + смена типа + индексация; аудит pg_stat_statements и db verify | 0 DDL-команд в runtime; tools/bin/db verify возвращает идентичный хеш схемы |
| **Safety \#20** | Negative-набор GraphValidator | 10 невалидных графов (цикл без rework, дисбаланс fork/join, глубина AST \> 8, рекурсия триггеров A↔B, несуществующая роль) | Все 10 отклоняются 422 WFL_GRAPH\_\*; 0 строк в proc_versions |
| **Safety \#21** | MCP-мутации стадий строго через StageTransitioner + HITL | Вызов sp.move_record_stage с companyId в args, без HITL и без обязательного поля стадии | companyId отклонён CanonicalToolRegistry; без HITL выдан challenge; без required-поля StageTransitioner отдаёт 422 |
| **Safety \#22** | Пиннинг proc_instances.version_id | Запуск на v1 → publish v2 → прямой SQL UPDATE proc_instances SET version_id = v2 | Инстанс завершается по v1; прямой SQL падает по исключению триггера trg_proc_instances_pin_version |
| **Safety \#23** | Не-автопубликация шаблонов и AI-черновиков | POST /processes/templates/{id}/install и MCP wfl.create_draft_from_prompt | Созданы proc_definitions (current_published_version_id IS NULL) + proc_drafts; 0 строк в proc_versions |
| **RLS Isolation** | Кросс-компанийная и приватная изоляция под crm_core_runtime | SET LOCAL ROLE crm_core_runtime, переключение company_id/actor_id на всех 36 таблицах + sys_saved_views | 0 утечек между компаниями; чужие личные views невидимы, owner_id IS NULL видимы только своей компании; EXPLAIN подтверждает InitPlan + Index Cond<sup>2</sup> |

## 8. Блок 7. Production-Ready Инженерные артефакты (DDL, Mermaid, Edge Cases, MCP)

### 8.1. Полный production-ready SQL DDL для PostgreSQL 19 (схема tasks)

DDL рассчитан на PostgreSQL 19 (DEFAULT uuidv7(), ENABLE + FORCE ROW LEVEL SECURITY, раздельные политики SELECT vs INSERT/UPDATE/DELETE с InitPlan SET LOCAL без избыточного вычисления предикатов, 0 кросс-схемных SQL FK — гейт V3, 0 pg_advisory_lock). Переменная flexcrm.holding_company_ids передаётся в TenantSqlTransaction в формате PG-массива '{uuid1,uuid2}'.

> SQL
>
> -- ============================================================================\
> -- FlexCRM Schema: tasks (PostgreSQL 19 \| Modules: Tasks + DynamicProcesses)\
> -- 36 domain/platform tables + Part H packman-panels RLS hardening.\
> -- Zero cross-schema SQL FKs (Gate V3). ENABLE + FORCE RLS on every table.\
> -- ============================================================================\
> CREATE SCHEMA IF NOT EXISTS tasks;\
> \
> -- ============================================================================\
> -- PART A: SHARED FIELD SCHEMAS & FIELD DEFINITIONS (Strategy C: Zero-DDL)\
> -- ============================================================================\
> \
> CREATE TABLE tasks.proc_field_schemas (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> owner_kind text NOT NULL CHECK (owner_kind IN ('task_type', 'smart_process')),\
> code text NOT NULL,\
> name text NOT NULL,\
> schema_version integer NOT NULL DEFAULT 1 CHECK (schema_version \>= 1),\
> is_locked boolean NOT NULL DEFAULT false,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, owner_kind, code)\
> );\
> \
> CREATE TABLE tasks.proc_field_defs (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> schema_id uuid NOT NULL REFERENCES tasks.proc_field_schemas(id) ON DELETE CASCADE,\
> field_key text NOT NULL CHECK (field_key ~ '^\[a-z\]\[a-z0-9\_\]{1,62}\$'),\
> label text NOT NULL,\
> field_type text NOT NULL CHECK (field_type IN (\
> 'string', 'text', 'integer', 'decimal', 'money_minor', 'boolean',\
> 'date', 'timestamptz', 'enum', 'multi_enum',\
> 'user_ref', 'dept_ref', 'entity_ref', 'file_ref'\
> )),\
> is_required boolean NOT NULL DEFAULT false,\
> required_on_statuses text\[\] NOT NULL DEFAULT '{}',\
> is_indexed boolean NOT NULL DEFAULT false,\
> is_trgm_indexed boolean NOT NULL DEFAULT false,\
> is_unique boolean NOT NULL DEFAULT false,\
> index_state text NOT NULL DEFAULT 'none' CHECK (index_state IN ('none', 'backfilling', 'ready', 'dropping')),\
> default_value_json jsonb,\
> validation_rules jsonb NOT NULL DEFAULT '{}'::jsonb,\
> options_json jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> sort_order smallint NOT NULL DEFAULT 0,\
> is_archived boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (schema_id, field_key),\
> CHECK (NOT (is_unique AND field_type IN ('text', 'multi_enum', 'boolean', 'money_minor', 'dept_ref', 'file_ref'))),\
> CHECK (NOT (is_indexed AND field_type = 'text')),\
> CHECK (NOT (is_trgm_indexed AND field_type \<\> 'string')),\
> CHECK (NOT is_unique OR is_indexed)\
> );\
> CREATE INDEX idx_proc_field_defs_schema ON tasks.proc_field_defs (company_id, schema_id, sort_order);\
> \
> -- ============================================================================\
> -- PART B: WORKFLOW TEMPLATES, DEFINITIONS, DRAFTS & IMMUTABLE VERSIONS\
> -- ============================================================================\
> \
> CREATE TABLE tasks.proc_templates (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> slug text NOT NULL CHECK (slug ~ '^\[a-z\]\[a-z0-9.\_-\]{1,100}\$'),\
> name text NOT NULL,\
> description text,\
> kind text NOT NULL CHECK (kind IN ('task_approval', 'dag_workflow', 'smart_process')),\
> source text NOT NULL DEFAULT 'manual' CHECK (source IN ('system', 'manual', 'vertical')),\
> vertical_key text,\
> blueprint_json jsonb NOT NULL,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, slug),\
> CHECK ((source = 'vertical') = (vertical_key IS NOT NULL))\
> );\
> \
> CREATE TABLE tasks.proc_definitions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> slug text NOT NULL CHECK (slug ~ '^\[a-z\]\[a-z0-9.\_-\]{1,100}\$'),\
> name text NOT NULL,\
> description text,\
> kind text NOT NULL CHECK (kind IN ('task_approval', 'dag_workflow', 'smart_process')),\
> source_template_id uuid REFERENCES tasks.proc_templates(id) ON DELETE SET NULL,\
> trigger_event text,\
> trigger_entity_scope_id uuid,\
> trigger_filter_ast jsonb,\
> current_published_version_id uuid,\
> is_active boolean NOT NULL DEFAULT true,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, slug)\
> );\
> CREATE INDEX idx_proc_definitions_trigger\
> ON tasks.proc_definitions (company_id, trigger_event, trigger_entity_scope_id)\
> WHERE is_active = true AND current_published_version_id IS NOT NULL;\
> \
> CREATE TABLE tasks.proc_versions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> definition_id uuid NOT NULL REFERENCES tasks.proc_definitions(id) ON DELETE RESTRICT,\
> version_no integer NOT NULL CHECK (version_no \>= 1),\
> status text NOT NULL CHECK (status IN ('draft', 'published', 'retired')),\
> engine text NOT NULL DEFAULT 'db_dag' CHECK (engine IN ('db_dag', 'temporal')),\
> graph_json jsonb NOT NULL,\
> graph_hash text NOT NULL, -- RFC 8785 JCS SHA-256 hex\
> validation_digest text NOT NULL, -- Strictly generated by GraphValidator (Safety \#20)\
> max_rework_rounds smallint NOT NULL DEFAULT 10 CHECK (max_rework_rounds BETWEEN 1 AND 25),\
> published_by uuid,\
> published_at timestamptz,\
> retired_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (definition_id, version_no),\
> CHECK (status \<\> 'published' OR (published_by IS NOT NULL AND published_at IS NOT NULL))\
> );\
> CREATE UNIQUE INDEX uq_proc_versions_one_published\
> ON tasks.proc_versions (company_id, definition_id)\
> WHERE status = 'published';\
> \
> ALTER TABLE tasks.proc_definitions\
> ADD CONSTRAINT fk_proc_def_current_version\
> FOREIGN KEY (current_published_version_id) REFERENCES tasks.proc_versions(id) ON DELETE RESTRICT;\
> \
> CREATE TABLE tasks.proc_drafts (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> definition_id uuid NOT NULL REFERENCES tasks.proc_definitions(id) ON DELETE CASCADE,\
> base_version_id uuid REFERENCES tasks.proc_versions(id) ON DELETE SET NULL,\
> graph_json jsonb NOT NULL,\
> trigger_config jsonb NOT NULL DEFAULT '{}'::jsonb,\
> origin text NOT NULL DEFAULT 'studio_ui' CHECK (origin IN ('studio_ui', 'template_install', 'ai_prompt')),\
> last_validation jsonb,\
> revision integer NOT NULL DEFAULT 1,\
> updated_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, definition_id)\
> );\
> \
> -- ============================================================================\
> -- PART C: SMART PROCESSES (Custom Entities, Stages, Records & 4 Typed Pivots)\
> -- ============================================================================\
> \
> CREATE TABLE tasks.proc_custom_entities (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> slug text NOT NULL CHECK (slug ~ '^\[a-z\]\[a-z0-9\_\]{1,62}\$'),\
> name text NOT NULL,\
> plural_name text NOT NULL,\
> icon text,\
> field_schema_id uuid NOT NULL REFERENCES tasks.proc_field_schemas(id) ON DELETE RESTRICT,\
> default_proc_def_id uuid REFERENCES tasks.proc_definitions(id) ON DELETE SET NULL,\
> source text NOT NULL DEFAULT 'custom' CHECK (source IN ('custom', 'vertical')),\
> vertical_key text,\
> allow_kanban boolean NOT NULL DEFAULT true,\
> is_lockable boolean NOT NULL DEFAULT false,\
> is_archived boolean NOT NULL DEFAULT false,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, slug),\
> CHECK ((source = 'vertical') = (vertical_key IS NOT NULL))\
> );\
> \
> CREATE TABLE tasks.proc_entity_stages (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> entity_def_id uuid NOT NULL REFERENCES tasks.proc_custom_entities(id) ON DELETE CASCADE,\
> slug text NOT NULL CHECK (slug ~ '^\[a-z\]\[a-z0-9\_\]{1,62}\$'),\
> name text NOT NULL,\
> stage_kind text NOT NULL DEFAULT 'active' CHECK (stage_kind IN ('initial', 'active', 'won', 'lost', 'cancelled')),\
> sort_order smallint NOT NULL DEFAULT 0,\
> color_hex text CHECK (color_hex IS NULL OR color_hex ~ '^#\[0-9A-Fa-f\]{6}\$'),\
> required_field_keys text\[\] NOT NULL DEFAULT '{}',\
> allowed_next_stage_ids uuid\[\],\
> on_enter_proc_def_id uuid REFERENCES tasks.proc_definitions(id) ON DELETE SET NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (entity_def_id, slug)\
> );\
> CREATE INDEX idx_proc_entity_stages_def ON tasks.proc_entity_stages (company_id, entity_def_id, sort_order);\
> \
> CREATE TABLE tasks.proc_entity_records (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> entity_def_id uuid NOT NULL REFERENCES tasks.proc_custom_entities(id) ON DELETE RESTRICT,\
> stage_id uuid NOT NULL REFERENCES tasks.proc_entity_stages(id) ON DELETE RESTRICT,\
> title text NOT NULL,\
> owner_id uuid NOT NULL,\
> department_id uuid,\
> active_proc_inst_id uuid,\
> data jsonb NOT NULL DEFAULT '{}'::jsonb,\
> is_locked boolean NOT NULL DEFAULT false,\
> version integer NOT NULL DEFAULT 1,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> archived_at timestamptz\
> );\
> CREATE INDEX idx_proc_entity_records_kanban\
> ON tasks.proc_entity_records (company_id, entity_def_id, stage_id, id DESC)\
> WHERE archived_at IS NULL;\
> CREATE INDEX idx_proc_entity_records_owner\
> ON tasks.proc_entity_records (company_id, entity_def_id, owner_id, id DESC)\
> WHERE archived_at IS NULL;\
> CREATE INDEX idx_proc_entity_records_stage_cover\
> ON tasks.proc_entity_records (company_id, entity_def_id, id) INCLUDE (stage_id)\
> WHERE archived_at IS NULL;\
> \
> -- Strategy C: 4 Static Zero-DDL Typed Index Projections (shared by Smart Processes & Tasks)\
> \
> CREATE TABLE tasks.proc_idx_text (\
> company_id uuid NOT NULL,\
> owner_kind text NOT NULL CHECK (owner_kind IN ('task', 'sp_record')),\
> scope_id uuid NOT NULL,\
> owner_id uuid NOT NULL,\
> field_id uuid NOT NULL REFERENCES tasks.proc_field_defs(id) ON DELETE CASCADE,\
> value_ord smallint NOT NULL DEFAULT 0 CHECK (value_ord \>= 0),\
> val_norm text NOT NULL CHECK (length(val_norm) \<= 255),\
> is_unique boolean NOT NULL DEFAULT false,\
> is_trgm_indexed boolean NOT NULL DEFAULT false,\
> PRIMARY KEY (company_id, owner_kind, owner_id, field_id, value_ord),\
> CHECK (NOT (is_unique AND value_ord \> 0))\
> );\
> CREATE INDEX idx_proc_idx_text_lookup\
> ON tasks.proc_idx_text (company_id, owner_kind, scope_id, field_id, val_norm text_pattern_ops, owner_id DESC);\
> CREATE UNIQUE INDEX uq_proc_idx_text_unique_val\
> ON tasks.proc_idx_text (company_id, owner_kind, scope_id, field_id, val_norm)\
> WHERE is_unique = true;\
> CREATE INDEX idx_proc_idx_text_trgm\
> ON tasks.proc_idx_text USING gin (val_norm gin_trgm_ops)\
> WHERE is_trgm_indexed = true;\
> \
> CREATE TABLE tasks.proc_idx_num (\
> company_id uuid NOT NULL,\
> owner_kind text NOT NULL CHECK (owner_kind IN ('task', 'sp_record')),\
> scope_id uuid NOT NULL,\
> owner_id uuid NOT NULL,\
> field_id uuid NOT NULL REFERENCES tasks.proc_field_defs(id) ON DELETE CASCADE,\
> val_num numeric(24,4) NOT NULL,\
> val_meta text,\
> is_unique boolean NOT NULL DEFAULT false,\
> PRIMARY KEY (company_id, owner_kind, owner_id, field_id)\
> );\
> CREATE INDEX idx_proc_idx_num_range_sort\
> ON tasks.proc_idx_num (company_id, owner_kind, scope_id, field_id, val_num DESC, owner_id DESC);\
> CREATE INDEX idx_proc_idx_num_agg_cover\
> ON tasks.proc_idx_num (company_id, owner_kind, scope_id, field_id, owner_id) INCLUDE (val_num);\
> CREATE UNIQUE INDEX uq_proc_idx_num_unique_val\
> ON tasks.proc_idx_num (company_id, owner_kind, scope_id, field_id, val_num)\
> WHERE is_unique = true;\
> \
> CREATE TABLE tasks.proc_idx_ts (\
> company_id uuid NOT NULL,\
> owner_kind text NOT NULL CHECK (owner_kind IN ('task', 'sp_record')),\
> scope_id uuid NOT NULL,\
> owner_id uuid NOT NULL,\
> field_id uuid NOT NULL REFERENCES tasks.proc_field_defs(id) ON DELETE CASCADE,\
> val_ts timestamptz NOT NULL,\
> is_unique boolean NOT NULL DEFAULT false,\
> PRIMARY KEY (company_id, owner_kind, owner_id, field_id)\
> );\
> CREATE INDEX idx_proc_idx_ts_range_sort\
> ON tasks.proc_idx_ts (company_id, owner_kind, scope_id, field_id, val_ts DESC, owner_id DESC);\
> CREATE UNIQUE INDEX uq_proc_idx_ts_unique_val\
> ON tasks.proc_idx_ts (company_id, owner_kind, scope_id, field_id, val_ts)\
> WHERE is_unique = true;\
> \
> CREATE TABLE tasks.proc_idx_uuid (\
> company_id uuid NOT NULL,\
> owner_kind text NOT NULL CHECK (owner_kind IN ('task', 'sp_record')),\
> scope_id uuid NOT NULL,\
> owner_id uuid NOT NULL,\
> field_id uuid NOT NULL REFERENCES tasks.proc_field_defs(id) ON DELETE CASCADE,\
> value_ord smallint NOT NULL DEFAULT 0 CHECK (value_ord \>= 0),\
> val_uuid uuid NOT NULL,\
> val_kind text NOT NULL DEFAULT '',\
> is_unique boolean NOT NULL DEFAULT false,\
> PRIMARY KEY (company_id, owner_kind, owner_id, field_id, value_ord),\
> CHECK (NOT (is_unique AND value_ord \> 0))\
> );\
> CREATE INDEX idx_proc_idx_uuid_lookup\
> ON tasks.proc_idx_uuid (company_id, owner_kind, scope_id, field_id, val_uuid, owner_id DESC);\
> CREATE UNIQUE INDEX uq_proc_idx_uuid_unique_val\
> ON tasks.proc_idx_uuid (company_id, owner_kind, scope_id, field_id, val_kind, val_uuid)\
> WHERE is_unique = true;\
> \
> -- ============================================================================\
> -- PART D: WORKFLOW RUNTIME, TOKENS, STEPS, APPROVALS & INCIDENTS\
> -- ============================================================================\
> \
> CREATE TABLE tasks.proc_instances (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> definition_id uuid NOT NULL REFERENCES tasks.proc_definitions(id) ON DELETE RESTRICT,\
> version_id uuid NOT NULL REFERENCES tasks.proc_versions(id) ON DELETE RESTRICT,\
> engine text NOT NULL DEFAULT 'db_dag' CHECK (engine IN ('db_dag', 'temporal')),\
> external_workflow_id text,\
> external_run_id text,\
> status text NOT NULL CHECK (status IN (\
> 'running', 'waiting_approval', 'waiting_event', 'completed', 'rejected', 'failed', 'cancelled'\
> )),\
> subject_type text NOT NULL,\
> subject_id uuid NOT NULL,\
> initiator_id uuid NOT NULL,\
> initiator_dept_id uuid,\
> current_round_no smallint NOT NULL DEFAULT 1 CHECK (current_round_no \>= 1),\
> causation_depth smallint NOT NULL DEFAULT 0 CHECK (causation_depth BETWEEN 0 AND 5),\
> parent_instance_id uuid REFERENCES tasks.proc_instances(id) ON DELETE SET NULL,\
> context_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> started_at timestamptz NOT NULL DEFAULT now(),\
> finished_at timestamptz,\
> version integer NOT NULL DEFAULT 1,\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_proc_instances_subject ON tasks.proc_instances (company_id, subject_type, subject_id, status);\
> CREATE INDEX idx_proc_instances_active ON tasks.proc_instances (company_id, status, updated_at DESC)\
> WHERE status IN ('running', 'waiting_approval', 'waiting_event');\
> \
> ALTER TABLE tasks.proc_entity_records\
> ADD CONSTRAINT fk_sp_record_active_proc_inst\
> FOREIGN KEY (active_proc_inst_id) REFERENCES tasks.proc_instances(id) ON DELETE SET NULL;\
> \
> -- Safety \#22 Guard: proc_instances.version_id & engine are strictly immutable\
> CREATE OR REPLACE FUNCTION tasks.fn_guard_proc_instance_immutability()\
> RETURNS trigger LANGUAGE plpgsql AS \$\$\
> BEGIN\
> IF NEW.version_id IS DISTINCT FROM OLD.version_id THEN\
> RAISE EXCEPTION 'Safety \#22 violation: proc_instances.version_id is immutable (instance=%)', OLD.id\
> USING ERRCODE = 'check_violation';\
> END IF;\
> IF NEW.engine IS DISTINCT FROM OLD.engine THEN\
> RAISE EXCEPTION 'proc_instances.engine is immutable (instance=%)', OLD.id\
> USING ERRCODE = 'check_violation';\
> END IF;\
> RETURN NEW;\
> END;\
> \$\$;\
> CREATE TRIGGER trg_proc_instances_pin_version\
> BEFORE UPDATE ON tasks.proc_instances\
> FOR EACH ROW EXECUTE FUNCTION tasks.fn_guard_proc_instance_immutability();\
> \
> -- Guard: published/retired proc_versions graph is immutable\
> CREATE OR REPLACE FUNCTION tasks.fn_guard_proc_version_immutability()\
> RETURNS trigger LANGUAGE plpgsql AS \$\$\
> BEGIN\
> IF OLD.status IN ('published', 'retired') AND (\
> NEW.graph_json IS DISTINCT FROM OLD.graph_json OR\
> NEW.graph_hash IS DISTINCT FROM OLD.graph_hash OR\
> NEW.engine IS DISTINCT FROM OLD.engine\
> ) THEN\
> RAISE EXCEPTION 'Published/retired proc_versions graph is immutable (version=%)', OLD.id\
> USING ERRCODE = 'check_violation';\
> END IF;\
> RETURN NEW;\
> END;\
> \$\$;\
> CREATE TRIGGER trg_proc_versions_immutable\
> BEFORE UPDATE ON tasks.proc_versions\
> FOR EACH ROW EXECUTE FUNCTION tasks.fn_guard_proc_version_immutability();\
> \
> CREATE TABLE tasks.proc_tokens (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> instance_id uuid NOT NULL REFERENCES tasks.proc_instances(id) ON DELETE CASCADE,\
> parent_token_id uuid REFERENCES tasks.proc_tokens(id) ON DELETE CASCADE,\
> fork_node_id text,\
> branch_index smallint NOT NULL DEFAULT 0,\
> current_node_id text NOT NULL,\
> status text NOT NULL CHECK (status IN ('active', 'waiting', 'waiting_join', 'joined', 'completed', 'cancelled')),\
> arrived_branches smallint NOT NULL DEFAULT 0,\
> expected_branches smallint NOT NULL DEFAULT 1,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_proc_tokens_instance ON tasks.proc_tokens (company_id, instance_id, status);\
> \
> CREATE TABLE tasks.proc_steps (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> instance_id uuid NOT NULL REFERENCES tasks.proc_instances(id) ON DELETE CASCADE,\
> token_id uuid NOT NULL REFERENCES tasks.proc_tokens(id) ON DELETE CASCADE,\
> node_id text NOT NULL,\
> node_type text NOT NULL,\
> round_no smallint NOT NULL DEFAULT 1,\
> status text NOT NULL CHECK (status IN (\
> 'pending', 'dispatched', 'waiting', 'completed', 'failed', 'skipped', 'cancelled'\
> )),\
> fencing_token bigint NOT NULL DEFAULT 1,\
> idempotency_key text NOT NULL, -- RFC 8785 JCS SHA-256\
> input_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> output_json jsonb,\
> started_at timestamptz NOT NULL DEFAULT now(),\
> completed_at timestamptz,\
> UNIQUE (instance_id, token_id, node_id, round_no),\
> UNIQUE (company_id, idempotency_key)\
> );\
> CREATE INDEX idx_proc_steps_instance ON tasks.proc_steps (company_id, instance_id, started_at DESC);\
> \
> CREATE TABLE tasks.proc_approval_steps (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> instance_id uuid NOT NULL REFERENCES tasks.proc_instances(id) ON DELETE CASCADE,\
> step_id uuid NOT NULL REFERENCES tasks.proc_steps(id) ON DELETE CASCADE,\
> node_id text NOT NULL,\
> round_no smallint NOT NULL DEFAULT 1 CHECK (round_no \>= 1),\
> topology text NOT NULL CHECK (topology IN ('sequential', 'parallel_all', 'parallel_any', 'quorum')),\
> quorum_weight integer NOT NULL CHECK (quorum_weight \>= 1),\
> total_weight integer NOT NULL CHECK (total_weight \>= quorum_weight),\
> rework_policy text NOT NULL DEFAULT 'restart_all' CHECK (rework_policy IN ('restart_all', 'resume_from_rejecting_step')),\
> allow_delegation boolean NOT NULL DEFAULT true,\
> forbid_self_approval boolean NOT NULL DEFAULT true,\
> status text NOT NULL CHECK (status IN (\
> 'pending', 'approved', 'rejected_rework', 'rejected_final', 'escalated_failed', 'cancelled'\
> )),\
> sla_due_at timestamptz,\
> version integer NOT NULL DEFAULT 1,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> resolved_at timestamptz,\
> UNIQUE (step_id)\
> );\
> CREATE INDEX idx_proc_approval_steps_active\
> ON tasks.proc_approval_steps (company_id, status, sla_due_at)\
> WHERE status = 'pending';\
> \
> CREATE TABLE tasks.proc_approval_assignments (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> approval_step_id uuid NOT NULL REFERENCES tasks.proc_approval_steps(id) ON DELETE CASCADE,\
> order_no smallint NOT NULL DEFAULT 1,\
> original_user_id uuid NOT NULL,\
> effective_user_id uuid NOT NULL,\
> acted_by_user_id uuid,\
> acting_mode text NOT NULL DEFAULT 'direct' CHECK (acting_mode IN (\
> 'direct', 'ooo_deputy', 'delegated', 'escalated', 'auto_skipped_duplicate'\
> )),\
> absence_ref_id uuid,\
> delegation_chain_ids uuid\[\] NOT NULL DEFAULT '{}',\
> weight integer NOT NULL DEFAULT 1 CHECK (weight \>= 1),\
> status text NOT NULL CHECK (status IN (\
> 'queued', 'pending', 'approved', 'rejected_rework', 'rejected_final',\
> 'delegated_out', 'escalated_out', 'cancelled_short_circuit'\
> )),\
> decision_comment text,\
> sla_due_at timestamptz,\
> activated_at timestamptz,\
> decided_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CHECK (cardinality(delegation_chain_ids) \<= 3)\
> );\
> CREATE INDEX idx_proc_approval_inbox\
> ON tasks.proc_approval_assignments (company_id, effective_user_id, sla_due_at NULLS LAST)\
> WHERE status = 'pending';\
> CREATE INDEX idx_proc_approval_assignments_step\
> ON tasks.proc_approval_assignments (company_id, approval_step_id, order_no);\
> \
> CREATE TABLE tasks.proc_incidents (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> instance_id uuid NOT NULL REFERENCES tasks.proc_instances(id) ON DELETE CASCADE,\
> step_id uuid REFERENCES tasks.proc_steps(id) ON DELETE CASCADE,\
> error_code text NOT NULL,\
> error_message text NOT NULL,\
> details_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> status text NOT NULL CHECK (status IN ('retrying', 'open_manual', 'resolved', 'cancelled')),\
> retry_count smallint NOT NULL DEFAULT 0 CHECK (retry_count \>= 0),\
> max_retries smallint NOT NULL DEFAULT 8,\
> next_retry_at timestamptz,\
> resolved_by uuid,\
> resolved_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_proc_incidents_open\
> ON tasks.proc_incidents (company_id, status, created_at DESC)\
> WHERE status IN ('retrying', 'open_manual');\
> \
> -- ============================================================================\
> -- PART E: CORE TASKS MODULE (Types, Projects, Stages, Sprints, DAG, RRULE, KPI)\
> -- ============================================================================\
> \
> CREATE TABLE tasks.tsk_task_types (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> slug text NOT NULL CHECK (slug ~ '^\[a-z\]\[a-z0-9.\_-\]{1,100}\$'),\
> name text NOT NULL,\
> parent_type_id uuid REFERENCES tasks.tsk_task_types(id) ON DELETE RESTRICT,\
> field_schema_id uuid REFERENCES tasks.proc_field_schemas(id) ON DELETE RESTRICT,\
> default_proc_def_id uuid REFERENCES tasks.proc_definitions(id) ON DELETE SET NULL,\
> proc_trigger_mode text NOT NULL DEFAULT 'manual' CHECK (proc_trigger_mode IN ('manual', 'on_create', 'on_enter_review')),\
> requires_acceptance boolean NOT NULL DEFAULT false,\
> source text NOT NULL DEFAULT 'custom' CHECK (source IN ('system', 'custom', 'vertical')),\
> vertical_key text,\
> is_archived boolean NOT NULL DEFAULT false,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, slug),\
> CHECK (parent_type_id IS DISTINCT FROM id),\
> CHECK ((source = 'vertical') = (vertical_key IS NOT NULL))\
> );\
> \
> -- Guard: max 1-level inheritance on tsk_task_types (root -\> child)\
> CREATE OR REPLACE FUNCTION tasks.fn_guard_task_type_depth()\
> RETURNS trigger LANGUAGE plpgsql AS \$\$\
> DECLARE\
> parent_has_parent boolean;\
> has_children boolean;\
> BEGIN\
> IF NEW.parent_type_id IS NOT NULL THEN\
> SELECT (t.parent_type_id IS NOT NULL) INTO parent_has_parent\
> FROM tasks.tsk_task_types t WHERE t.id = NEW.parent_type_id;\
> IF COALESCE(parent_has_parent, false) THEN\
> RAISE EXCEPTION 'tsk_task_types inheritance depth cannot exceed 1 level (type=%)', NEW.id\
> USING ERRCODE = 'check_violation';\
> END IF;\
> SELECT EXISTS (SELECT 1 FROM tasks.tsk_task_types c WHERE c.parent_type_id = NEW.id) INTO has_children;\
> IF has_children THEN\
> RAISE EXCEPTION 'Cannot assign parent to task type that already has child types (type=%)', NEW.id\
> USING ERRCODE = 'check_violation';\
> END IF;\
> END IF;\
> RETURN NEW;\
> END;\
> \$\$;\
> CREATE TRIGGER trg_tsk_task_types_depth\
> BEFORE INSERT OR UPDATE OF parent_type_id ON tasks.tsk_task_types\
> FOR EACH ROW EXECUTE FUNCTION tasks.fn_guard_task_type_depth();\
> \
> CREATE TABLE tasks.tsk_projects (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> code text NOT NULL CHECK (code ~ '^\[A-Z0-9\_-\]{2,16}\$'),\
> name text NOT NULL,\
> description text,\
> owner_id uuid NOT NULL,\
> department_id uuid,\
> group_id uuid, -- Logical SocKit group ref (additive member_of_group scope)\
> default_task_type_id uuid REFERENCES tasks.tsk_task_types(id) ON DELETE SET NULL,\
> auto_schedule_dag boolean NOT NULL DEFAULT false,\
> status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'archived')),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, code)\
> );\
> CREATE INDEX idx_tsk_projects_group ON tasks.tsk_projects (company_id, group_id) WHERE group_id IS NOT NULL;\
> \
> CREATE TABLE tasks.tsk_stages (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> project_id uuid NOT NULL REFERENCES tasks.tsk_projects(id) ON DELETE CASCADE,\
> task_type_id uuid REFERENCES tasks.tsk_task_types(id) ON DELETE CASCADE,\
> name text NOT NULL,\
> auto_status text NOT NULL CHECK (auto_status IN ('open', 'in_progress', 'waiting', 'review', 'done', 'cancelled')),\
> required_field_keys text\[\] NOT NULL DEFAULT '{}',\
> sort_order smallint NOT NULL DEFAULT 0,\
> color_hex text CHECK (color_hex IS NULL OR color_hex ~ '^#\[0-9A-Fa-f\]{6}\$'),\
> wip_limit smallint CHECK (wip_limit IS NULL OR wip_limit \> 0),\
> created_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_tsk_stages_project ON tasks.tsk_stages (company_id, project_id, task_type_id, sort_order);\
> \
> CREATE TABLE tasks.tsk_sprints (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> project_id uuid NOT NULL REFERENCES tasks.tsk_projects(id) ON DELETE CASCADE,\
> name text NOT NULL,\
> goal text,\
> status text NOT NULL DEFAULT 'planned' CHECK (status IN ('planned', 'active', 'closed')),\
> starts_at timestamptz NOT NULL,\
> ends_at timestamptz NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CHECK (ends_at \> starts_at)\
> );\
> CREATE UNIQUE INDEX uq_tsk_sprints_one_active\
> ON tasks.tsk_sprints (company_id, project_id)\
> WHERE status = 'active';\
> \
> CREATE TABLE tasks.tsk_templates (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> slug text NOT NULL CHECK (slug ~ '^\[a-z\]\[a-z0-9.\_-\]{1,100}\$'),\
> name text NOT NULL,\
> description text,\
> task_type_id uuid REFERENCES tasks.tsk_task_types(id) ON DELETE SET NULL,\
> source text NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'vertical')),\
> vertical_key text,\
> payload_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, slug),\
> CHECK ((source = 'vertical') = (vertical_key IS NOT NULL))\
> );\
> \
> CREATE TABLE tasks.tsk_template_children (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> template_id uuid NOT NULL REFERENCES tasks.tsk_templates(id) ON DELETE CASCADE,\
> node_key text NOT NULL CHECK (node_key ~ '^\[a-zA-Z0-9\_-\]{1,64}\$'),\
> parent_node_key text,\
> task_type_id uuid REFERENCES tasks.tsk_task_types(id) ON DELETE SET NULL,\
> title_template text NOT NULL,\
> description_template text,\
> priority text NOT NULL DEFAULT 'normal' CHECK (priority IN ('low', 'normal', 'high', 'urgent')),\
> assignee_rule_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> relative_start_offset_min integer NOT NULL DEFAULT 0,\
> relative_due_offset_min integer NOT NULL DEFAULT 480 CHECK (relative_due_offset_min \>= relative_start_offset_min),\
> calendar_mode text NOT NULL DEFAULT 'business' CHECK (calendar_mode IN ('business', 'calendar')),\
> checklist_items_json jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> custom_data_template_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> intra_dependencies_json jsonb NOT NULL DEFAULT '\[\]'::jsonb,\
> sort_order smallint NOT NULL DEFAULT 0,\
> UNIQUE (template_id, node_key),\
> CHECK (parent_node_key IS DISTINCT FROM node_key)\
> );\
> \
> CREATE TABLE tasks.tsk_recurrence_rules (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> project_id uuid REFERENCES tasks.tsk_projects(id) ON DELETE SET NULL,\
> task_type_id uuid NOT NULL REFERENCES tasks.tsk_task_types(id) ON DELETE RESTRICT,\
> template_id uuid REFERENCES tasks.tsk_templates(id) ON DELETE SET NULL,\
> title_template text NOT NULL,\
> payload_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> rfc5545_rrule text NOT NULL, -- Floating rule without Z/TZID\
> tz_name text NOT NULL, -- IANA TZ\
> wall_time time NOT NULL,\
> anchor_local_date date NOT NULL,\
> until_local_date date,\
> materialized_until date NOT NULL,\
> catchup_policy text NOT NULL DEFAULT 'skip_missed' CHECK (catchup_policy IN ('skip_missed', 'create_latest')),\
> status text NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'paused', 'completed', 'deleted')),\
> rule_version integer NOT NULL DEFAULT 1,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_tsk_recurrence_active\
> ON tasks.tsk_recurrence_rules (company_id, materialized_until)\
> WHERE status = 'active';\
> \
> CREATE TABLE tasks.tsk_tasks (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> project_id uuid REFERENCES tasks.tsk_projects(id) ON DELETE SET NULL,\
> stage_id uuid REFERENCES tasks.tsk_stages(id) ON DELETE SET NULL,\
> sprint_id uuid REFERENCES tasks.tsk_sprints(id) ON DELETE SET NULL,\
> parent_task_id uuid REFERENCES tasks.tsk_tasks(id) ON DELETE SET NULL,\
> task_type_id uuid NOT NULL REFERENCES tasks.tsk_task_types(id) ON DELETE RESTRICT,\
> proc_instance_id uuid REFERENCES tasks.proc_instances(id) ON DELETE SET NULL,\
> recurrence_rule_id uuid REFERENCES tasks.tsk_recurrence_rules(id) ON DELETE SET NULL,\
> occurrence_key text,\
> recurrence_detached boolean NOT NULL DEFAULT false,\
> title text NOT NULL,\
> description text,\
> status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'in_progress', 'waiting', 'review', 'done', 'cancelled')),\
> priority text NOT NULL DEFAULT 'normal' CHECK (priority IN ('low', 'normal', 'high', 'urgent')),\
> requires_acceptance boolean NOT NULL DEFAULT false,\
> author_id uuid NOT NULL,\
> assignee_id uuid NOT NULL, -- STRICT KPI & submit/complete owner (Safety \#3)\
> department_id uuid,\
> custom_data jsonb NOT NULL DEFAULT '{}'::jsonb,\
> planned_start_at timestamptz,\
> due_at timestamptz,\
> started_at timestamptz,\
> submitted_at timestamptz,\
> completed_at timestamptz,\
> estimated_minutes integer CHECK (estimated_minutes IS NULL OR estimated_minutes \>= 0),\
> rework_count smallint NOT NULL DEFAULT 0 CHECK (rework_count \>= 0),\
> needs_reassignment boolean NOT NULL DEFAULT false,\
> version integer NOT NULL DEFAULT 1,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> CHECK (parent_task_id IS DISTINCT FROM id),\
> CHECK ((recurrence_rule_id IS NULL) = (occurrence_key IS NULL))\
> );\
> CREATE UNIQUE INDEX uq_tsk_tasks_recurrence_occurrence\
> ON tasks.tsk_tasks (company_id, recurrence_rule_id, occurrence_key)\
> WHERE recurrence_rule_id IS NOT NULL;\
> CREATE INDEX idx_tsk_tasks_project_stage\
> ON tasks.tsk_tasks (company_id, project_id, stage_id, id DESC);\
> CREATE INDEX idx_tsk_tasks_sprint\
> ON tasks.tsk_tasks (company_id, sprint_id, status, id DESC)\
> WHERE sprint_id IS NOT NULL;\
> CREATE INDEX idx_tsk_tasks_parent\
> ON tasks.tsk_tasks (company_id, parent_task_id)\
> WHERE parent_task_id IS NOT NULL;\
> CREATE INDEX idx_tsk_tasks_proc_inst\
> ON tasks.tsk_tasks (company_id, proc_instance_id)\
> WHERE proc_instance_id IS NOT NULL;\
> CREATE INDEX idx_tsk_tasks_assignee_status_due\
> ON tasks.tsk_tasks (company_id, assignee_id, status, COALESCE(due_at, '-infinity'::timestamptz) DESC, id DESC);\
> CREATE INDEX idx_tsk_tasks_due_keyset\
> ON tasks.tsk_tasks (company_id, COALESCE(due_at, '-infinity'::timestamptz) DESC, id DESC)\
> WHERE status NOT IN ('done', 'cancelled');\
> CREATE INDEX idx_tsk_tasks_type_status\
> ON tasks.tsk_tasks (company_id, task_type_id, status, id DESC);\
> \
> CREATE TABLE tasks.tsk_task_targets (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> target_type text NOT NULL CHECK (target_type ~ '^\[a-z\]\[a-z0-9\_\]{1,62}\$'),\
> target_id uuid NOT NULL,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, task_id, target_type, target_id)\
> );\
> CREATE INDEX idx_tsk_task_targets_reverse ON tasks.tsk_task_targets (company_id, target_type, target_id);\
> \
> CREATE TABLE tasks.tsk_task_coassignees (\
> company_id uuid NOT NULL,\
> task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> added_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, task_id, user_id)\
> );\
> CREATE INDEX idx_tsk_coassignees_user ON tasks.tsk_task_coassignees (company_id, user_id, task_id);\
> \
> CREATE TABLE tasks.tsk_task_watchers (\
> company_id uuid NOT NULL,\
> task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> added_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, task_id, user_id)\
> );\
> CREATE INDEX idx_tsk_watchers_user ON tasks.tsk_task_watchers (company_id, user_id, task_id);\
> \
> CREATE TABLE tasks.tsk_checklist_items (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> title text NOT NULL,\
> is_completed boolean NOT NULL DEFAULT false,\
> completed_by_user_id uuid,\
> completed_at timestamptz,\
> sort_order smallint NOT NULL DEFAULT 0,\
> created_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE INDEX idx_tsk_checklist_task ON tasks.tsk_checklist_items (company_id, task_id, sort_order);\
> \
> CREATE TABLE tasks.tsk_task_dependencies (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> project_id uuid REFERENCES tasks.tsk_projects(id) ON DELETE SET NULL,\
> predecessor_task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> successor_task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> dependency_type text NOT NULL DEFAULT 'FS' CHECK (dependency_type IN ('FS', 'SS', 'FF', 'SF')),\
> lag_minutes integer NOT NULL DEFAULT 0,\
> created_by uuid NOT NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> UNIQUE (company_id, predecessor_task_id, successor_task_id),\
> CHECK (predecessor_task_id \<\> successor_task_id)\
> );\
> CREATE INDEX idx_tsk_deps_successor ON tasks.tsk_task_dependencies (company_id, successor_task_id);\
> CREATE INDEX idx_tsk_deps_project ON tasks.tsk_task_dependencies (company_id, project_id);\
> \
> CREATE TABLE tasks.tsk_timers (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> started_at timestamptz NOT NULL DEFAULT now(),\
> stopped_at timestamptz,\
> note text,\
> CHECK (stopped_at IS NULL OR stopped_at \>= started_at)\
> );\
> CREATE UNIQUE INDEX uq_tsk_timers_one_active_per_user\
> ON tasks.tsk_timers (company_id, user_id)\
> WHERE stopped_at IS NULL;\
> CREATE INDEX idx_tsk_timers_task ON tasks.tsk_timers (company_id, task_id, started_at DESC);\
> \
> CREATE TABLE tasks.tsk_time_logs (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> task_id uuid NOT NULL REFERENCES tasks.tsk_tasks(id) ON DELETE CASCADE,\
> user_id uuid NOT NULL,\
> timer_id uuid REFERENCES tasks.tsk_timers(id) ON DELETE SET NULL,\
> started_at timestamptz NOT NULL,\
> ended_at timestamptz NOT NULL,\
> duration_seconds integer NOT NULL CHECK (duration_seconds \> 0 AND duration_seconds \<= 86400),\
> source text NOT NULL CHECK (source IN ('timer', 'manual')),\
> comment text,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> CHECK (ended_at \>= started_at)\
> );\
> CREATE INDEX idx_tsk_time_logs_user_date ON tasks.tsk_time_logs (company_id, user_id, started_at DESC);\
> CREATE INDEX idx_tsk_time_logs_task ON tasks.tsk_time_logs (company_id, task_id, started_at DESC);\
> \
> CREATE TABLE tasks.tsk_user_performance_daily (\
> company_id uuid NOT NULL,\
> user_id uuid NOT NULL, -- STRICTLY tsk_tasks.assignee_id (Safety \#3)\
> stat_date date NOT NULL,\
> assigned_count integer NOT NULL DEFAULT 0 CHECK (assigned_count \>= 0),\
> submitted_count integer NOT NULL DEFAULT 0 CHECK (submitted_count \>= 0),\
> completed_count integer NOT NULL DEFAULT 0 CHECK (completed_count \>= 0),\
> completed_on_time_count integer NOT NULL DEFAULT 0 CHECK (completed_on_time_count \>= 0),\
> completed_overdue_count integer NOT NULL DEFAULT 0 CHECK (completed_overdue_count \>= 0),\
> active_overdue_snapshot integer NOT NULL DEFAULT 0 CHECK (active_overdue_snapshot \>= 0),\
> rework_reject_count integer NOT NULL DEFAULT 0 CHECK (rework_reject_count \>= 0),\
> logged_seconds integer NOT NULL DEFAULT 0 CHECK (logged_seconds \>= 0),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> PRIMARY KEY (company_id, user_id, stat_date)\
> );\
> \
> -- ============================================================================\
> -- PART F: UNIFIED PLATFORM WAKEUP DRIVER (sys_wakeups)\
> -- ============================================================================\
> \
> CREATE SEQUENCE tasks.sys_wakeups_lease_seq AS bigint START WITH 1 INCREMENT BY 1 CACHE 50;\
> \
> CREATE TABLE tasks.sys_wakeups (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NOT NULL,\
> wakeup_type text NOT NULL CHECK (wakeup_type IN (\
> 'tsk_recurrence_materialize', 'tsk_kpi_reconcile',\
> 'wfl_step_resume', 'wfl_timer_fire', 'wfl_incident_retry',\
> 'wfl_approval_reminder', 'wfl_approval_escalate',\
> 'sp_index_backfill', 'sp_index_drop',\
> 'crm_rotten_check',\
> 'cal_reminder_fire', 'cal_recurrence_expand', 'cal_booking_hold_expire',\
> 'att_shift_autoclose_16h'\
> )),\
> dedupe_key text NOT NULL,\
> entity_type text NOT NULL,\
> entity_id uuid NOT NULL,\
> due_at timestamptz NOT NULL, -- Immutable logical fire time (for lag metrics)\
> available_at timestamptz NOT NULL, -- = due_at when pending; = lease_expires_at when leased\
> payload_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'leased', 'done', 'cancelled', 'obsolete', 'dead_letter')),\
> lease_owner text,\
> lease_token bigint,\
> lease_expires_at timestamptz,\
> attempts smallint NOT NULL DEFAULT 0,\
> max_attempts smallint NOT NULL DEFAULT 10,\
> last_error text,\
> completed_at timestamptz,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now()\
> );\
> CREATE UNIQUE INDEX uq_sys_wakeups_active_dedupe\
> ON tasks.sys_wakeups (company_id, wakeup_type, dedupe_key)\
> WHERE status IN ('pending', 'leased');\
> CREATE INDEX idx_sys_wakeups_fair_claim\
> ON tasks.sys_wakeups (wakeup_type, available_at ASC, id ASC)\
> WHERE status IN ('pending', 'leased');\
> CREATE INDEX idx_sys_wakeups_entity_cancel\
> ON tasks.sys_wakeups (company_id, entity_type, entity_id)\
> WHERE status IN ('pending', 'leased');\
> \
> -- ============================================================================\
> -- PART G: ENABLE + FORCE ROW LEVEL SECURITY (Split SELECT vs Write InitPlan)\
> -- ============================================================================\
> \
> DO \$\$\
> DECLARE\
> tbl text;\
> all_tables text\[\] := ARRAY\[\
> 'proc_field_schemas', 'proc_field_defs', 'proc_templates', 'proc_definitions',\
> 'proc_versions', 'proc_drafts', 'proc_custom_entities', 'proc_entity_stages',\
> 'proc_entity_records', 'proc_idx_text', 'proc_idx_num', 'proc_idx_ts', 'proc_idx_uuid',\
> 'proc_instances', 'proc_tokens', 'proc_steps', 'proc_approval_steps',\
> 'proc_approval_assignments', 'proc_incidents',\
> 'tsk_task_types', 'tsk_projects', 'tsk_stages', 'tsk_sprints',\
> 'tsk_templates', 'tsk_template_children', 'tsk_recurrence_rules', 'tsk_tasks',\
> 'tsk_task_targets', 'tsk_task_coassignees', 'tsk_task_watchers', 'tsk_checklist_items',\
> 'tsk_task_dependencies', 'tsk_timers', 'tsk_time_logs', 'tsk_user_performance_daily',\
> 'sys_wakeups'\
> \];\
> BEGIN\
> FOREACH tbl IN ARRAY all_tables LOOP\
> EXECUTE format('ALTER TABLE tasks.%I ENABLE ROW LEVEL SECURITY;', tbl);\
> EXECUTE format('ALTER TABLE tasks.%I FORCE ROW LEVEL SECURITY;', tbl);\
> \
> -- SELECT: active company OR holding_tree array (evaluated once via InitPlan)\
> EXECUTE format($`p`$\
> CREATE POLICY rls_sel\_%1\$s ON tasks.%1\$I\
> FOR SELECT TO crm_core_runtime\
> USING (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> OR (\
> (SELECT COALESCE(NULLIF(current_setting('flexcrm.company_mode', true), ''), 'single')) = 'holding_tree'\
> AND company_id = ANY((SELECT NULLIF(current_setting('flexcrm.holding_company_ids', true), '')::uuid\[\]))\
> )\
> );\
> $`p`$, tbl);\
> \
> -- INSERT / UPDATE / DELETE: strictly bound to active company_id (no cross-company writes)\
> EXECUTE format($`p`$\
> CREATE POLICY rls_ins\_%1\$s ON tasks.%1\$I\
> FOR INSERT TO crm_core_runtime\
> WITH CHECK (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> );\
> $`p`$, tbl);\
> \
> EXECUTE format($`p`$\
> CREATE POLICY rls_upd\_%1\$s ON tasks.%1\$I\
> FOR UPDATE TO crm_core_runtime\
> USING (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> )\
> WITH CHECK (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> );\
> $`p`$, tbl);\
> \
> EXECUTE format($`p`$\
> CREATE POLICY rls_del\_%1\$s ON tasks.%1\$I\
> FOR DELETE TO crm_core_runtime\
> USING (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> );\
> $`p`$, tbl);\
> END LOOP;\
> END \$\$;\
> \
> -- Dedicated worker sweep policy ONLY on sys_wakeups (worker claims batch, then runs per-company Tx as crm_core_runtime)\
> CREATE POLICY rls_worker_sweep_sys_wakeups ON tasks.sys_wakeups\
> FOR ALL TO crm_core_worker\
> USING (true)\
> WITH CHECK (true);\
> \
> -- Least-privilege runtime grants (ZERO DDL privileges for runtime/worker roles)\
> GRANT USAGE ON SCHEMA tasks TO crm_core_runtime, crm_core_worker;\
> GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA tasks TO crm_core_runtime;\
> GRANT USAGE, SELECT ON SEQUENCE tasks.sys_wakeups_lease_seq TO crm_core_runtime, crm_core_worker;\
> GRANT SELECT, UPDATE ON TABLE tasks.sys_wakeups TO crm_core_worker;\
> \
> -- ============================================================================\
> -- PART H: PACKMAN-PANELS RLS HARDENING MIGRATION (applied over packman tables)\
> -- Assumes tasks.sys_saved_view_scopes & tasks.sys_saved_views installed by packman-panels\
> -- ============================================================================\
> \
> ALTER TABLE tasks.sys_saved_view_scopes ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE tasks.sys_saved_view_scopes FORCE ROW LEVEL SECURITY;\
> CREATE POLICY rls_all_sys_saved_view_scopes ON tasks.sys_saved_view_scopes\
> FOR ALL TO crm_core_runtime\
> USING (company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid))\
> WITH CHECK (company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid));\
> \
> ALTER TABLE tasks.sys_saved_views ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE tasks.sys_saved_views FORCE ROW LEVEL SECURITY;\
> CREATE POLICY rls_sel_sys_saved_views ON tasks.sys_saved_views\
> FOR SELECT TO crm_core_runtime\
> USING (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> AND (\
> owner_id IS NULL\
> OR owner_id = (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid)\
> )\
> );\
> CREATE POLICY rls_mod_sys_saved_views ON tasks.sys_saved_views\
> FOR ALL TO crm_core_runtime\
> USING (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> AND (\
> owner_id IS NULL -- shared views additionally gated by AzGuard 'core.view.manage_shared' in Tx0\
> OR owner_id = (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid)\
> )\
> )\
> WITH CHECK (\
> company_id = (SELECT NULLIF(current_setting('flexcrm.company_id', true), '')::uuid)\
> AND (\
> owner_id IS NULL\
> OR owner_id = (SELECT NULLIF(current_setting('flexcrm.actor_id', true), '')::uuid)\
> )\
> );

### 8.2. Mermaid-диаграммы (ERD, State Machines, End-to-End Sequence)

#### Полная ER-диаграмма (Tasks + DynamicProcesses + переиспользуемый packman + логические связи)

> Фрагмент кода
>
> erDiagram\
> proc_field_schemas \|\|--o{ proc_field_defs : "defines fields"\
> proc_field_schemas \|\|--o{ tsk_task_types : "extends task"\
> proc_field_schemas \|\|--o{ proc_custom_entities : "defines SP"\
> \
> proc_templates \|\|--o{ proc_definitions : "cloned as draft"\
> proc_definitions \|\|--o\| proc_drafts : "mutable draft"\
> proc_definitions \|\|--o{ proc_versions : "immutable snapshots"\
> proc_versions \|\|--o{ proc_instances : "pinned version (Safety \#22)"\
> proc_instances \|\|--o{ proc_tokens : "parallel branches"\
> proc_instances \|\|--o{ proc_steps : "node executions"\
> proc_steps \|\|--o\| proc_approval_steps : "approval aggregate"\
> proc_approval_steps \|\|--o{ proc_approval_assignments : "approver votes"\
> proc_instances \|\|--o{ proc_incidents : "errors & retries"\
> \
> proc_custom_entities \|\|--o{ proc_entity_stages : "pipeline stages"\
> proc_custom_entities \|\|--o{ proc_entity_records : "SP records"\
> proc_entity_stages \|\|--o{ proc_entity_records : "current stage"\
> proc_instances \|o--o{ proc_entity_records : "active workflow"\
> proc_definitions \|o--o{ proc_custom_entities : "default workflow"\
> proc_definitions \|o--o{ tsk_task_types : "auto approval"\
> \
> proc_entity_records \|\|--o{ proc_idx_typed_4 : "Strategy C (text\|num\|ts\|uuid)"\
> tsk_tasks \|\|--o{ proc_idx_typed_4 : "Strategy C (text\|num\|ts\|uuid)"\
> proc_field_defs \|\|--o{ proc_idx_typed_4 : "typed projection"\
> \
> tsk_projects \|\|--o{ tsk_stages : "kanban columns"\
> tsk_projects \|\|--o{ tsk_sprints : "sprints"\
> tsk_projects \|\|--o{ tsk_tasks : "contains"\
> tsk_task_types \|\|--o{ tsk_tasks : "types task"\
> tsk_stages \|o--o{ tsk_tasks : "places on board"\
> tsk_sprints \|o--o{ tsk_tasks : "assigns sprint"\
> proc_instances \|o--o{ tsk_tasks : "tracks workflow"\
> \
> tsk_templates \|\|--o{ tsk_template_children : "tree blueprint"\
> tsk_templates \|o--o{ tsk_recurrence_rules : "recurrence template"\
> tsk_recurrence_rules \|o--o{ tsk_tasks : "materializes (Safety \#4)"\
> \
> tsk_tasks \|\|--o{ tsk_task_targets : "polymorphic targets"\
> tsk_tasks \|\|--o{ tsk_task_coassignees : "coassignees (cap 20)"\
> tsk_tasks \|\|--o{ tsk_task_watchers : "watchers"\
> tsk_tasks \|\|--o{ tsk_checklist_items : "checklist (cap 200)"\
> tsk_tasks \|\|--o{ tsk_task_dependencies : "DAG edges (cap 500)"\
> tsk_tasks \|\|--o{ tsk_timers : "1 active per user"\
> tsk_tasks \|\|--o{ tsk_time_logs : "logged work"\
> tsk_tasks }o..\|\| tsk_user_performance_daily : "KPI strictly assignee_id"\
> \
> sys_saved_view_scopes \|\|--o{ sys_saved_views : "packman-panels views"\
> mod_modules \|\|--o{ mod_records : "packman-modules ownership"\
> sys_wakeups }o..o{ proc_approval_steps : "SLA reminder & escalate"\
> sys_wakeups }o..o{ tsk_recurrence_rules : "30d materialization"\
> sys_wakeups }o..o{ proc_incidents : "Equal Jitter retry"\
> \
> tsk_task_targets }o..\|\| EXT_CRM_VAULTER_VERTICALS : "logical via Contracts (0 SQL FK)"\
> tsk_projects }o..o\| EXT_SOCKIT_GROUPS : "logical group_id (member_of_group)"\
> proc_approval_assignments }o..o\| EXT_ATTENDANCE_ABSENCES : "OOO deputy via Contracts"\
> proc_instances }o..\|\| EXT_ORG_STRUCTURE_LTREE : "dept head & holding via Contracts"\
> tsk_time_logs }o..\|\| EXT_ATTENDANCE_RO : "tsk.timelog.added (outbox RO)"\
> tsk_tasks }o..o\| EXT_CHATOM_CHANNELS : "context chat via outbox"

#### Диаграммы состояний (stateDiagram-v2, все переходы через StateMachine::fire)

> Фрагмент кода
>
> stateDiagram-v2\
> direction LR\
> state "tsk_tasks FSM (Safety \#2 & \#3)" as TaskFSM {\
> \[\*\] --\> open : "create"\
> open --\> in_progress : "start / stage (auto_status)"\
> open --\> cancelled : "cancel"\
> in_progress --\> waiting : "block / start_approval"\
> waiting --\> in_progress : "unblock / approval_done"\
> in_progress --\> review : "submit (assignee_id ONLY + stage fields)"\
> in_progress --\> done : "complete (assignee_id ONLY, req_accept=false)"\
> review --\> done : "accept (author_id OR tsk.task.accept)"\
> review --\> in_progress : "reject (rework_count++, reason)"\
> in_progress --\> cancelled : "cancel"\
> waiting --\> cancelled : "cancel"\
> review --\> cancelled : "cancel"\
> done --\> \[\*\]\
> cancelled --\> \[\*\]\
> }
>
> Фрагмент кода
>
> stateDiagram-v2\
> direction LR\
> state "proc_versions FSM (Safety \#20 & \#22)" as VerFSM {\
> \[\*\] --\> draft : "save proc_drafts"\
> draft --\> published : "publish (wfl.definition.publish + GraphValidator OK)"\
> published --\> retired : "newer version published (in-flight pinned)"\
> retired --\> \[\*\]\
> }
>
> Фрагмент кода
>
> stateDiagram-v2\
> direction LR\
> state "proc_instances FSM" as InstFSM {\
> \[\*\] --\> running : "start (pin version_id)"\
> running --\> waiting_approval : "enter approval_step"\
> running --\> waiting_event : "enter wait_event / wait_timer"\
> waiting_approval --\> running : "step approved / rework resubmitted"\
> waiting_event --\> running : "signal / wakeup fired"\
> waiting_approval --\> rejected : "rejected_final / max_rework_rounds"\
> running --\> completed : "reach end node"\
> running --\> failed : "fatal error / incident abandoned"\
> waiting_approval --\> cancelled : "manual cancel"\
> waiting_event --\> cancelled : "manual cancel"\
> running --\> cancelled : "manual cancel"\
> completed --\> \[\*\]\
> rejected --\> \[\*\]\
> failed --\> \[\*\]\
> cancelled --\> \[\*\]\
> }
>
> Фрагмент кода
>
> stateDiagram-v2\
> direction LR\
> state "proc_approval_steps FSM" as ApprFSM {\
> \[\*\] --\> pending : "resolve approvers + schedule SLA"\
> pending --\> approved : "W_app \>= quorum_weight (short-circuit)"\
> pending --\> rejected_rework : "W_app + W_rem \< Q (mode=rework)"\
> pending --\> rejected_final : "W_app + W_rem \< Q (mode=final)"\
> pending --\> escalated_failed : "SLA hard breach + no fallback"\
> pending --\> cancelled : "instance cancelled / parallel_any won"\
> approved --\> \[\*\]\
> rejected_rework --\> \[\*\]\
> rejected_final --\> \[\*\]\
> escalated_failed --\> \[\*\]\
> cancelled --\> \[\*\]\
> }

#### Сквозной сценарий (sequenceDiagram): сделка → согласование (OOO + кворум + rework) → шаблон задач → SLA-эскалация

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant CRM as "Crm (StageTransitioner)"\
> participant Outbox as "Outbox / Wire"\
> participant DP as "DynamicProcesses"\
> participant Org as "OrgStructure Contract"\
> participant Att as "Attendance Contract"\
> participant UI as "Approver / Initiator UI"\
> participant Tasks as "Tasks Module"\
> participant Wakeup as "WakeupDriver (sys_wakeups)"\
> \
> CRM-\>\>Outbox: "Emit crm.deal.stage_changed (Tx1 commit)"\
> Outbox-\>\>DP: "Trigger matched proc_definition"\
> DP-\>\>DP: "Create proc_instance (pin current_published_version_id)"\
> DP-\>\>Org: "Tx0: resolve initiator_dept_head (ltree + SoD)"\
> Org--\>\>DP: "Approvers: CFO(w=2), HeadA(w=1), Legal(w=1)"\
> DP-\>\>Att: "Tx0: findActiveAbsences(\[CFO, HeadA, Legal\])"\
> Att--\>\>DP: "HeadA on vacation -\> deputy=DeputyB (absence_ref_id)"\
> DP-\>\>DP: "Tx2: insert proc_approval_steps (quorum Q=3, round=1)"\
> DP-\>\>Wakeup: "Tx2: register SLA reminder & escalate wakeups"\
> \
> UI-\>\>DP: "CFO votes reject_to_rework (reason='Fix budget')"\
> DP-\>\>DP: "Lock step FOR UPDATE: W_app=0, W_rem=2 \< Q=3 -\> rejected_rework"\
> DP-\>\>Wakeup: "Cancel round=1 pending wakeups"\
> UI-\>\>DP: "Initiator updates deal & submits rework (round_no=2)"\
> DP-\>\>DP: "Create new approval_step (round=2, preserve round=1 history)"\
> UI-\>\>DP: "DeputyB (acting_mode=ooo_deputy for HeadA) approves (+1)"\
> UI-\>\>DP: "CFO approves (+2) -\> W_app=3 \>= Q=3 (short-circuit)"\
> DP-\>\>DP: "Cancel Legal slot & SLA wakeups; advance DAG token"\
> \
> DP-\>\>Tasks: "Wire RPC: crm-core.tasks.create_from_template (idempotency_key)"\
> Tasks-\>\>Tasks: "Tx: lock dep graph + materialize tree + work-day due_at"\
> Tasks--\>\>DP: "Root task_id + child IDs"\
> DP-\>\>DP: "Complete proc_instance (emit wfl.instance.completed)"\
> \
> Note over Wakeup,DP: "Subsequent approval step breaches 100% business-hour SLA"\
> Wakeup-\>\>Wakeup: "Fair LATERAL claim (available_at) + lease_token + clock_timestamp()"\
> Wakeup-\>\>DP: "Fire wfl_approval_escalate (lock step FOR UPDATE + check version)"\
> DP-\>\>Org: "Resolve superior up ltree"\
> DP-\>\>DP: "Mark old slot escalated_out; create escalated slot + new SLA"\
> DP-\>\>Wakeup: "Fenced update done (WHERE lease_owner & lease_token & expires \> clock_timestamp())"

### 8.3. Матрица граничных случаев и конкурентности

| **\#** | **Сценарий / Гонка** | **Точка отказа без защиты** | **Детерминированный механизм разрешения в FlexCRM** | **HTTP / Код исхода** |
|----|----|----|----|----|
| **1** | **Гонка создания цикла A→B и B→A в tsk_task_dependencies** | Под READ COMMITTED оба WITH RECURSIVE видят ацикличный граф и коммитят цикл | \`pg_advisory_xact_lock(md5('tsk_dep:' |  |
| company_id))сериализует мутации графа (~1–3 ms), затем PG 19WITH RECURSIVE ... CYCLE\`<sup>6</sup> | TX1: 201, TX2: 422 tsk_dependency_cycle_detected |  |  |  |
| **2** | **Гонка «решение согласующего vs SLA-эскалация WakeupDriver»** | Двойной переход токена или перезапись решения эскалацией | Канонический порядок блокировок proc_instances → proc_approval_steps FOR UPDATE; проверка status = 'pending' AND version = \$v; отмена sys_wakeups в TX + WHERE EXISTS fence | Победитель коммитит; проигравший: obsolete (воркер) или 409 approval_slot_escalated (HTTP) |
| **3** | **Смена org_departments.head_user_id во время бегущего согласования** | Пропажа активного слота или нарушение аудита | Late binding срабатывает при активации шага; открытый слот сохраняет прежнего активного руководителя до ручного force_reresolve или round_no + 1 | Без сбоя; аудит-событие wfl.approval.rerouted при ручном переназначении |
| **4** | **Увольнение/деактивация assignee_id или единственного согласующего** | Зависший proc_instance или задача без субъекта submit/complete | Подписка на outbox org.user.deactivated: батчевая авто-эскалация открытых слотов на deputy/ltree (либо proc_incidents APPROVER_DEACTIVATED); для задач флаг needs_reassignment = true + уведомление author_id | wfl.incident.opened / уведомление; 0 вечных зависаний |
| **5** | **Одновременная публикация 2 версий одного proc_definition** | Конфликт version_no или два published индекса | SELECT ... FROM tasks.proc_definitions WHERE id = \$1 FOR UPDATE + uq_proc_versions_one_published + проверка proc_drafts.revision | TX1: 200, TX2: 409 draft_revision_conflict |
| **6** | **Превышение квот Class C (20 соисп. / 200 чек-лист / 500 рёбер)** | Частичная запись или обход лимита при гонке | Проверка счётчика под FOR UPDATE родительской tsk_tasks или pg_advisory_xact_lock графа; полный ROLLBACK при превышении | 422 quota_exceeded (RFC 9457 с quota_key, limit, current) |
| **7** | **Цикл делегирования A → B → A или каскад отпусков A(OOO) → B(OOO) → A** | Бесконечная рекурсия в delegate или ApproverResolver | delegation_chain_ids uuid\[\] (CHECK cardinality \<= 3), проверка delegate_id = ANY(delegation_chain_ids) и множество visited\[\] при обходе att_absences | 422 approval_delegation_cycle / proc_incidents OOO_CHAIN_CYCLE |
| **8** | **Переход DST (весенний разрыв / осенний дубль) в RRULE** | Сдвиг времени на ±1ч или дублирование задачи<sup>16</sup> | Итерация календарных дат php-rrule в UTC 00:00Z + сборка (local_date, wall_time) в DateTimeZone(\$tz_name) + PG 19 ON CONFLICT DO SELECT RETURNING (old.id IS NULL)<sup>16</sup> | Стабильный wall_time, 0 дублей |

### 8.4. Каталог Boundary-Free MCP-инструментов (tsk.\*, wfl.\*, sp.\*)

Все инструменты регистрируются в CanonicalToolRegistry (knowkit/mcp-bridge 2026-03-26 + AgenTools) с соблюдением четырёх безусловных правил: (1) tenantId, accountId, companyId, actorId, activeRoleId, grants **строго запрещены** в JSON Schema аргументов LLM (контекст передаётся только из McpScopeAuthenticator); (2) супер-ключ ai.\* запрещён — каждый инструмент требует персональной capability активной роли в AzGuard (Tx0); (3) до передачи описаний задач, комментариев, полей согласования и proc_entity_records.data во внешнюю LLM выполняется локальная токенизация ПДн по 152-ФЗ через ai_pii_map; (4) мутации высокого риска проходят 2-фазный HITL ConfirmationGate (TTL 5 мин, RFC 8785 JCS дедупликация at1:\<sha256\> на 24ч).

| **MCP-инструмент** | **Wire / Внутренний вызов** | **Режим** | **HITL ConfirmationGate** | **AzGuard Capability** | **Жёсткие Safety-ограничения** |
|----|----|----|----|----|----|
| tsk.search_tasks | SavedViewQueryCompiler (read) | Read | Нет | tsk.task.read | RLS + ActiveRoleGrantCondition + member_of_group; вывод маскируется ai_pii_map |
| tsk.get_task | TasksQueryService::get | Read | Нет | tsk.task.read | Маскирование ПДн в description и custom_data до отправки в LLM |
| tsk.create_task | TaskCommandService::create | Mutate | Опц. (по политике) | tsk.task.create | Валидация proc_field_schemas; запрет произвольного status (только open) |
| tsk.create_from_template | crm-core.tasks.create_from_template | Mutate | Да (если \> 5 задач) | tsk.task.create | Проверка квот DAG (500) и чек-листов (200); 0 raw-плейсхолдеров |
| tsk.submit_task | StateMachine::fire(submit) | Mutate | **Да (TTL 5m, at1:)** | tsk.task.update | **Safety \#2 & \#3:** строго actor_id === assignee_id (соисполнитель → 403); проверка required-полей |
| tsk.accept_task | StateMachine::fire(accept) | Mutate | **Да (TTL 5m, at1:)** | tsk.task.accept (или author_id) | **Safety \#2 & \#3:** только author_id ∨ tsk.task.accept; KPI строго по assignee_id |
| tsk.reject_task | StateMachine::fire(reject) | Mutate | **Да (TTL 5m, at1:)** | tsk.task.accept (или author_id) | Обязателен reject_reason; инкремент rework_count через StateMachine::fire |
| tsk.link_dependency | DependencyService::link | Mutate | Нет | tsk.task.update | **Safety \#1:** pg_advisory_xact_lock + WITH RECURSIVE ... CYCLE + квота 500 |
| wfl.list_pending_approvals | ApprovalInboxQuery::list | Read | Нет | wfl.approval.read | Только слоты с effective_user_id === actor_id; PII-маскирование |
| wfl.create_draft_from_prompt | DraftService::saveFromAi | Mutate | Нет (draft-only) | wfl.definition.edit | **Safety \#20 & \#23:** пишет **СТРОГО в proc_drafts** (origin='ai_prompt'); dry-run GraphValidator; **НИКОГДА не вызывает publish** |
| wfl.submit_approval_decision | ApprovalService::decide | Mutate | **Да (TTL 5m, at1:)** | wfl.approval.decide | **Safety \#2:** строго через StateMachine::fire; проверка effective_user_id, SoD и FOR UPDATE |
| wfl.delegate_approval | ApprovalService::delegate | Mutate | **Да (TTL 5m, at1:)** | wfl.approval.delegate | Защита от цикла delegation_chain_ids, глубины \<= 3, SoD и границ полномочий |
| sp.search_records | SavedViewQueryCompiler (read) | Read | Нет | sp.\<slug\>.read | Allowlist полей proc_field_defs (index_state='ready'), 2-фазный keyset cursor, PII-маскирование |
| sp.create_record | SmartProcessRecordService::create | Mutate | Опц. | sp.\<slug\>.create | Валидация 14 типов + синхронный upsert proc_idx\_\*; 0 DDL (Safety \#19) |
| sp.move_record_stage | StageTransitioner::move | Mutate | **Да (TTL 5m, at1:)** | sp.\<slug\>.move_stage | **Safety \#2 & \#21:** строго через StageTransitioner → StateMachine::fire; проверка allowed_next_stage_ids и required_field_keys; запрет прямого UPDATE stage_id |

## Финальные архитектурные решения (ADR-резюме для Сессии 2)

1.  **ADR-01 (Хранилище Smart Processes — Стратегия C):** утвердить Zero-DDL Metadata + 4 статические типизированные индексные проекции (proc_idx_text, proc_idx_num, proc_idx_ts, proc_idx_uuid) поверх канонического jsonb для proc_entity_records и tsk_tasks. Пайплайн fld_ddl_ops и runtime-таблицы cst\_\<slug\> не внедряются (константный каталог PG 19 O(1), 100% идентичность Golden Template / db verify / cp_fleet_migrations на 5 000 БД, структурное соблюдение Safety \#19). Escape hatch активируется при \> 1M записей в одной сущности или p95 агрегации \> 150 ms за 7 дней (proc_entity_stage_stats → read-only схема sp_olap).

2.  **ADR-02 (Динамические типы задач):** реализовать tsk_task_types (триггер глубины наследования \<= 1) с композицией proc_field_schemas / proc_field_defs (14 строго валидируемых типов), stage-dependent валидацией внутри StateMachine::fire, авто-запуском default_proc_def_id и трекингом вертикальных сущностей в packman-modules (mod_modules, mod_records).

3.  **ADR-03 (Безопасный DSL условий):** запретить symfony/expression-language и eval(). Внедрить типизированный не-Turing-complete JSON AST SafeExprEvaluator (depth \<= 8, nodes \<= 64, время O(\|V\|)) со статической проверкой типов в GraphValidator.

4.  **ADR-04 (Движок согласований):** реализовать унифицированный взвешенный кворум (sequential \| parallel_all \| parallel_any \| quorum) с досрочным завершением (W_app \>= Q и W_app + W_rem \< Q), обходом ltree вверх при пустом руководителе или SoD-коллизии, детерминированным разрешением N:M отделов (explicit → is_primary), OOO-замещением из Attendance (att_absences), контролем циклов делегирования (delegation_chain_ids, глубина \<= 3) и append-only раундами round_no (restart_all vs resume_from_rejecting_step).

5.  **ADR-05 (DB-backed DAG + Пиннинг версий):** реализовать транзакционный оркестратор (proc_versions, proc_instances, proc_tokens, proc_steps, proc_incidents с Equal Jitter) с 10-правильным GraphValidator (Safety \#20) и PG-триггерами иммутабельности trg_proc_instances_pin_version (Safety \#22) и trg_proc_versions_immutable. Сетевой I/O в DB::transaction() запрещён (I-4); внешние вызовы идут через packages/outbox / WireClient с RFC 8785 JCS idempotency_key (I-5).

6.  **ADR-06 (Единый WakeupDriver):** консолидировать все таймеры, SLA, рекуррентность, ретраи и фоновые задачи других модулей в tasks.sys_wakeups с индексной колонкой available_at, табличными лизами на clock_timestamp(), WHERE EXISTS fence (I-6, 0 сессионных pg_advisory_lock), fair-выборкой через CROSS JOIN LATERAL ... FOR UPDATE SKIP LOCKED и деградацией в local_sweep для boxed-профиля.

7.  **ADR-07 (Шов к внешнему Temporal):** зафиксировать порты WorkflowRuntimePort / WorkflowSignalPort, поле proc_versions.engine = 'db_dag' \| 'temporal' и идемпотентные Wire-команды с JCS operation_id. Не внедрять Temporal/RoadRunner до триггера **\> 10 многонедельных кросс-клеточных саг**; при активации применять VersioningBehavior::Pinned при параллельном доживании старых инстансов на db_dag.

8.  **ADR-08 (DAG зависимостей задач — Safety \#1):** сериализовать мутации tsk_task_dependencies через PgBouncer-совместимый \`pg_advisory_xact_lock(md5('tsk_dep:' \|

\| company_id)), проверять ацикличность через PG 19 WITH RECURSIVE ... CYCLEи соблюдать Class C квоту500рёбер на проект. 9. \*\*ADR-09 (Instance-First Recurrence — Safety \#4):\*\* изолироватьrlanvin/php-rruleна чистых календарных датах UTC00:00Zс последующей сборкой(local_date, wall_time)в IANAtz_name, дедуплицировать вставки через PG 19 INSERT ... ON CONFLICT DO SELECT RETURNING (old.id IS NULL)и сохранять неизменность прошлых/отсоединённых задач. 10. \*\*ADR-10 (FSM, Таймеры и KPI — Safety \#2, \#3):\*\* замкнуть все смены статусов наStateMachine::fire(PHPStanast-facts+SingleWritePathTest), ограничить submit/completeиtsk_user_performance_dailyстрогоassignee_id, а tsk_timers— partial unique indexWHERE stopped_at IS NULL. 11. \*\*ADR-11 (SavedViewQueryCompilerи RLS):\*\* резолвитьltree, holding_company_idsиSocKitгруппыmember_of_groupв Tx0; компилировать AST фильтровsys_saved_viewsв параметризованныеEXISTSпоproc_idx\_\*с 2-фазной keyset-пагинацией для nullable кастомных полей иCOALESCE-индексами для nullable дат под раздельными SELECT/INSERT,UPDATE,DELETEполитикамиENABLE + FORCE RLS InitPlanна всех 36 таблицах +sys_saved_views. 12. \*\*ADR-12 (Вертикали, Tarifflerи MCP):\*\* подключать вертикали черезTasksVerticalRegistryContract/proc_templatesбез авто-публикации (Safety \#23,ChassisProductLiteralTest), гейтировать фичи в Tx0 через Tariffler, а все MCP-инструменты проводить через Boundary-Free CanonicalToolRegistry, 152-ФЗ ai_pii_map, 2-фазный ConfirmationGate (at1:, TTL 5m), StageTransitioner(Safety \#21) и draft-only ограничение дляwfl.create_draft_from_prompt\`.

### Критерии приёмки и остаточные риски

| **Категория** | **Описание критерия / риска** | **Обязательная мера контроля / митигации** |
|----|----|----|
| **Критерий приёмки (Performance)** | p95 sys_saved_views (2–4 кастомных фильтра + сортировка по nullable дате + RLS + AzGuard) на синтетике 500k SP-записей и 1M задач \< 150 ms | Нагрузочный тест Phase 04 под SET LOCAL ROLE crm_core_runtime с проверкой EXPLAIN (ANALYZE, BUFFERS) на InitPlan + Index Scan и фиксацией критичных планов через PG 19 pg_stash_advice при дрейфе<sup>2</sup> |
| **Критерий приёмки (Safety & Concurrency)** | 100% зелёный прогон матрицы раздела 7.3 (4 PCNTL-теста гонок, Safety \#1–#4, \#19–#23, RLS на 36 таблицах + sys_saved_views, ChassisProductLiteralTest, 0 baseline Deptrac) | Автоматический релиз-гейт CI/CD; любой провал блокирует выпуск |
| **Остаточный риск \#1 (Write Amp / Bloat proc_idx\_\*)** | Рост индексов и мёртвых кортежей в proc_idx\_\* при массовых импортах/апдейтах на аккаунтах \> 500k записей | Дифф-обновление только изменённых полей; регламентная онлайн-дефрагментация PG 19 REPACK (CONCURRENTLY) с lock_timeout = 2s на swap и контролем max_repack_replication_slots (с учётом ограничения не-MVCC-безопасности для старых снапшотов<sup>84</sup>) |
| **Остаточный риск \#2 (Массовое увольнение / перестройка оргструктуры)** | Деактивация руководителя с сотнями активных proc_approval_assignments | Обработчик org.user.deactivated ставит батчевую эскалацию в sys_wakeups (по 50 слотов на тик), исключая длинные блокировки и таймауты HTTP |
| **Остаточный риск \#3 (Широкие department_tree массивы в Tx0)** | При \> 10 000 сотрудников в поддереве массив visible_user_ids раздувает план запроса | При count(visible_user_ids) \> 500 SavedViewQueryCompiler автоматически переключается на фильтрацию по department_id = ANY(\$visible_dept_ids) |
| **Остаточный риск \#4 (PG 19 max_locks_per_transaction)** | В PG 19 изменилась аллокация локов (дефолт вырос с 64 до 128, прежние лимиты нужно удваивать<sup>15</sup>); материализация шаблона на 100 задач + 4 pivot-таблицы потребляет больше слотов локов | Зафиксировать в конфигурации кластера PG 19 max_locks_per_transaction \>= 256 и жёсткий лимит \<= 100 задач в одном шаблоне<sup>15</sup> |

#### Источники

1.  Platform Multitenant Architecture \| Get Started with Fundamentals, [<u>https://architect.salesforce.com/docs/architect/fundamentals/guide/platform-multitenant-architecture.html</u>](https://architect.salesforce.com/docs/architect/fundamentals/guide/platform-multitenant-architecture.html)

2.  PostgreSQL RLS vs Schema-per-Tenant Benchmarks 2026, [<u>https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026</u>](https://epsoldev.com/blogs/postgresql-rls-vs-schema-per-tenant-benchmarks-2026)

3.  CVE-2026-134791 Unclosed Comments Make the Lexer ... - Symfony, [<u>https://symfony.com/blog/cve-2026-134791-unclosed-comments-make-the-lexer-of-expressionlanguage-quadratic-letting-untrusted-expressions-hold-a-process</u>](https://symfony.com/blog/cve-2026-134791-unclosed-comments-make-the-lexer-of-expressionlanguage-quadratic-letting-untrusted-expressions-hold-a-process)

4.  CVE-2026-109449: Unbounded Nesting in the Expression Parser, [<u>https://symfony.com/blog/cve-2026-109449-unbounded-nesting-in-the-expression-parser-lets-untrusted-expressions-crash-the-process</u>](https://symfony.com/blog/cve-2026-109449-unbounded-nesting-in-the-expression-parser-lets-untrusted-expressions-crash-the-process)

5.  Posts about Security Advisories (Official Symfony Blog), [<u>https://symfony.com/blog/category/security-advisories</u>](https://symfony.com/blog/category/security-advisories)

6.  pgBouncer: Transaction vs Session Pooling - UpSystems.net, [<u>https://upsystems.net/blog/pgbouncer-transaction-vs-session-pooling</u>](https://upsystems.net/blog/pgbouncer-transaction-vs-session-pooling)

7.  PostgreSQL Advisory Locks: Patterns, Pitfalls \| JusDB Blog, [<u>https://www.jusdb.com/blog/postgresql-advisory-locks-patterns-pitfalls</u>](https://www.jusdb.com/blog/postgresql-advisory-locks-patterns-pitfalls)

8.  Storing PQXDH Kyber Prekeys on a Messaging Server - Lupyd., [<u>https://blogs.lupyd.com/blog/storing-pqxdh-kyber-prekeys/</u>](https://blogs.lupyd.com/blog/storing-pqxdh-kyber-prekeys/)

9.  How to build a project-management API in Node.js with NestJS, [<u>https://dev.to/nestjs/how-to-build-a-project-management-api-in-nodejs-with-nestjs-permissions-races-sse-5c4k</u>](https://dev.to/nestjs/how-to-build-a-project-management-api-in-nodejs-with-nestjs-permissions-races-sse-5c4k)

10. Worker - RoadRunner, [<u>https://docs.roadrunner.dev/docs/workflow-engine/worker</u>](https://docs.roadrunner.dev/docs/workflow-engine/worker)

11. Temporal Client - PHP SDK, [<u>https://docs.temporal.io/develop/php/client/temporal-client</u>](https://docs.temporal.io/develop/php/client/temporal-client)

12. Temporal PHP-SDK Host Process plugin for Roadrunner - GitHub, [<u>https://github.com/temporalio/roadrunner-temporal</u>](https://github.com/temporalio/roadrunner-temporal)

13. PHP Microservices With RoadRunner: High-Performance, [<u>https://andrej.prus.dev/blog/php-microservices-with-roadrunner-high-performance-worker-pattern-explained</u>](https://andrej.prus.dev/blog/php-microservices-with-roadrunner-high-performance-worker-pattern-explained)

14. 19: 7.8. WITH Queries (Common Table Expressions) - PostgreSQL, [<u>https://www.postgresql.org/docs/current/queries-with.html</u>](https://www.postgresql.org/docs/current/queries-with.html)

15. PostgreSQL 19 New Features Every API Developer Should Know, [<u>https://apidog.com/blog/postgresql-19-new-features-api-developers/</u>](https://apidog.com/blog/postgresql-19-new-features-api-developers/)

16. Daylight Savings Time issue with PHP 8.1 \#120 - GitHub, [<u>https://github.com/rlanvin/php-rrule/issues/120</u>](https://github.com/rlanvin/php-rrule/issues/120)

17. Documentation: 19: INSERT - PostgreSQL, [<u>https://www.postgresql.org/docs/current/sql-insert.html</u>](https://www.postgresql.org/docs/current/sql-insert.html)

18. PostgreSQL 19 features I'm excited about - Bytebase, [<u>https://www.bytebase.com/blog/postgres-19-features-im-excited-about/</u>](https://www.bytebase.com/blog/postgres-19-features-im-excited-about/)

19. Documentation: 19: E.1. Release 19 - PostgreSQL, [<u>https://www.postgresql.org/docs/current/release-19.html</u>](https://www.postgresql.org/docs/current/release-19.html)

20. PostgreSQL Indexes: Which Type to Use (10M-Row Benchmark), [<u>https://www.alekseialeinikov.com/en/blog/topics/data/postgres-index-types-which-to-use-btree-gin-brin-benchmark</u>](https://www.alekseialeinikov.com/en/blog/topics/data/postgres-index-types-which-to-use-btree-gin-brin-benchmark)

21. JSON vs JSONB in PostgreSQL: Size and Speed Measured \| iMasters, [<u>https://imasters.com/banco-de-dados/jsonb-can-be-larger-and-slower-than-json-in-postgresql-benchmark-shows</u>](https://imasters.com/banco-de-dados/jsonb-can-be-larger-and-slower-than-json-in-postgresql-benchmark-shows)

22. Rebuild backend not working - Error while rebuilding database, [<u>https://forum.espocrm.com/forum/bug-reports/43671-rebuild-backend-not-working-error-while-rebuilding-database</u>](https://forum.espocrm.com/forum/bug-reports/43671-rebuild-backend-not-working-error-while-rebuilding-database)

23. Описание - Bitrix24: Книга разработчика, [<u>https://bx24devbook.website.yandexcloud.net/Modul_CRM/Smart_processy/Opisanie.html</u>](https://bx24devbook.website.yandexcloud.net/Modul_CRM/Smart_processy/Opisanie.html)

24. PostgreSQL ACCESS EXCLUSIVE Lock: What It Blocks and Why, [<u>https://pgfence.com/blog/postgres-access-exclusive-lock/</u>](https://pgfence.com/blog/postgres-access-exclusive-lock/)

25. Postgres ALTER TABLE Lock Queues Can Block Every Read, [<u>https://operatex.dev/blog/postgres-lock-queues-metadata-only-alter-outage</u>](https://operatex.dev/blog/postgres-lock-queues-metadata-only-alter-outage)

26. Why SysOps, DevOps don't like to add custom fields on large, [<u>https://community.atlassian.com/forums/discussion/1313834/why-sysops-devops-dont-like-to-add-custom-fields-on-large-instances-of-jira</u>](https://community.atlassian.com/forums/discussion/1313834/why-sysops-devops-dont-like-to-add-custom-fields-on-large-instances-of-jira)

27. Design Patterns for Relational Databases - GeeksforGeeks, [<u>https://www.geeksforgeeks.org/system-design/design-patterns-for-relational-databases/</u>](https://www.geeksforgeeks.org/system-design/design-patterns-for-relational-databases/)

28. The data model behind Notion's flexibility, [<u>https://www.notion.com/blog/data-model-behind-notion</u>](https://www.notion.com/blog/data-model-behind-notion)

29. Migrate Your Agentic Processes Without Disruption Using Process, [<u>https://camunda.com/blog/2026/01/migrate-your-agentic-processes-without-disruption-using-process-instance-migration/</u>](https://camunda.com/blog/2026/01/migrate-your-agentic-processes-without-disruption-using-process-instance-migration/)

30. Camunda Alternative: QuantumBPM vs Camunda 8, [<u>https://quantumbpm.com/camunda-alternative</u>](https://quantumbpm.com/camunda-alternative)

31. Roll out and pin Workflows \| Temporal Documentation, [<u>https://docs.temporal.io/production-deployment/worker-deployments/worker-versioning/roll-out-and-pin</u>](https://docs.temporal.io/production-deployment/worker-deployments/worker-versioning/roll-out-and-pin)

32. ORM API — Odoo 20.0 documentation, [<u>https://www.odoo.com/documentation/20.0/developer/reference/backend/orm.html</u>](https://www.odoo.com/documentation/20.0/developer/reference/backend/orm.html)

33. Приложение для Битрикс24 "Лаборатория роботов", [<u>https://kosas.ru/manuals/course1/contents/</u>](https://kosas.ru/manuals/course1/contents/)

34. Классы::TypeTable - 1С-Битрикс, [<u>https://dev.1c-bitrix.ru/api_d7/bitrix/crm/dynamic/lib/typetable.php</u>](https://dev.1c-bitrix.ru/api_d7/bitrix/crm/dynamic/lib/typetable.php)

35. Обновления Битрикс24 от 15.10.2025г. Новые функции, [<u>https://dts.business/2025/10/15/new-update-ot-15-10-25/</u>](https://dts.business/2025/10/15/new-update-ot-15-10-25/)

36. Бизнес-процесс по своей сущности в коробочном Битрикс24, [<u>https://dev.1c-bitrix.ru/community/blogs/dev_bx/a-business-process-is-basically-in-a-box-bitrix24.php</u>](https://dev.1c-bitrix.ru/community/blogs/dev_bx/a-business-process-is-basically-in-a-box-bitrix24.php)

37. Роботы vs бизнес-процессы в Битрикс24: когда что использовать, [<u>https://habr.com/ru/companies/otus/articles/1018096/</u>](https://habr.com/ru/companies/otus/articles/1018096/)

38. Бизнес-процессы - 1С-Битрикс Разработчикам - История версий, [<u>https://dev.1c-bitrix.ru/docs/versions.php?lang=ru&module=bizproc</u>](https://dev.1c-bitrix.ru/docs/versions.php?lang=ru&module=bizproc)

39. Удаляем зависшие RPA-процессы в коробке Битрикс24 - TenChat, [<u>https://tenchat.ru/media/4717495-udalyayem-zavisshiye-rpaprotsessy-v-korobke-bitriks24</u>](https://tenchat.ru/media/4717495-udalyayem-zavisshiye-rpaprotsessy-v-korobke-bitriks24)

40. Роботы и бизнес-процессы Битрикс24: выбор - Sabitov Systems, [<u>https://sabitovsystems.ru/blog/posts/bitrix24-robots-vs-business-processes.html</u>](https://sabitovsystems.ru/blog/posts/bitrix24-robots-vs-business-processes.html)

41. Building Custom Data Entities in Bitrix24: A Developer's Guide, [<u>https://truetech.dev/websites-bitrix-bitrix24/services/crm/razrabotka-kastomnykh-tipov-crm-sushchnostej-bitriks24.html</u>](https://truetech.dev/websites-bitrix-bitrix24/services/crm/razrabotka-kastomnykh-tipov-crm-sushchnostej-bitriks24.html)

42. Configure advanced work item workflows - Atlassian Support, [<u>https://support.atlassian.com/jira-cloud-administration/docs/configure-advanced-issue-workflows/</u>](https://support.atlassian.com/jira-cloud-administration/docs/configure-advanced-issue-workflows/)

43. Is there kind of a flow chart of how you go about building a project, [<u>https://community.atlassian.com/forums/discussion/912296/is-there-kind-of-a-flow-chart-of-how-you-go-about-building-a-project-from-scratch</u>](https://community.atlassian.com/forums/discussion/912296/is-there-kind-of-a-flow-chart-of-how-you-go-about-building-a-project-from-scratch)

44. Jira Workflows and Custom Fields Guide 2026, [<u>https://kokil.com.np/blog/jira-workflows-and-custom-fields</u>](https://kokil.com.np/blog/jira-workflows-and-custom-fields)

45. Configuration, Management, and Automation Jira Jargon, [<u>https://www.jirastrategy.com/wp-content/uploads/2025/07/Jira-Jargon-LinkedIn-Learning.pdf</u>](https://www.jirastrategy.com/wp-content/uploads/2025/07/Jira-Jargon-LinkedIn-Learning.pdf)

46. How Linear's Sync Engine Works: The Architecture Behind, [<u>https://daily.dev/posts/s3vvxcqaa</u>](https://daily.dev/posts/s3vvxcqaa)

47. Cross-Workspace Issue Metadata Disclosure and Parent ... - GitHub, [<u>https://github.com/makeplane/plane/security/advisories/GHSA-7q7r-mrr4-2wwx</u>](https://github.com/makeplane/plane/security/advisories/GHSA-7q7r-mrr4-2wwx)

48. cycle: concurrent add-issue requests cause IntegrityError ... - GitHub, [<u>https://github.com/makeplane/plane/issues/9630/linked_closing_reference?reference_location=REPO_ISSUES_INDEX</u>](https://github.com/makeplane/plane/issues/9630/linked_closing_reference?reference_location=REPO_ISSUES_INDEX)

49. Template with relative dates : r/clickup - Reddit, [<u>https://www.reddit.com/r/clickup/comments/1m5turb/template_with_relative_dates/</u>](https://www.reddit.com/r/clickup/comments/1m5turb/template_with_relative_dates/)

50. How To Template Tasks In ClickUp (2026 updated version) - YouTube, [<u>https://www.youtube.com/watch?v=MlV9m4o0wKk</u>](https://www.youtube.com/watch?v=MlV9m4o0wKk)

51. How to Create a Cross-Functional Project in Asana \| Vantage, [<u>https://www.vantageos.tech/blog/create-cross-functional-project-in-asana</u>](https://www.vantageos.tech/blog/create-cross-functional-project-in-asana)

52. Asana Task Management: A Complete 2026 Guide \| Chronodesk, [<u>https://chronodesk.io/blog/asana-task-management/</u>](https://chronodesk.io/blog/asana-task-management/)

53. How Asana uses Asana: Security incident response, [<u>https://asana.com/zh-tw/inside-asana/engineering-security-incident-response</u>](https://asana.com/zh-tw/inside-asana/engineering-security-incident-response)

54. What Is Task Mirroring in Project Management? - Taskpend, [<u>https://taskpend.com/blog/what-is-task-mirroring</u>](https://taskpend.com/blog/what-is-task-mirroring)

55. Gestiona todo tu equipo desde una sola app Workforce - Odooly, [<u>https://odooly.com/?lang=es</u>](https://odooly.com/?lang=es)

56. Custom fields : new fields in model or add properties? - Odoo, [<u>https://www.odoo.com/forum/help-1/custom-fields-new-fields-in-model-or-add-properties-251933</u>](https://www.odoo.com/forum/help-1/custom-fields-new-fields-in-model-or-add-properties-251933)

57. Record locking - EspoCRM Documentation, [<u>https://docs.espocrm.com/general/record-locking/</u>](https://docs.espocrm.com/general/record-locking/)

58. Entity Manager - EspoCRM Documentation, [<u>https://docs.espocrm.com/administration/entity-manager/</u>](https://docs.espocrm.com/administration/entity-manager/)

59. espocrm/espocrm \| DeepWiki, [<u>https://deepwiki.com/espocrm/espocrm/1-overview</u>](https://deepwiki.com/espocrm/espocrm/1-overview)

60. PostgreSQL: How a 1ms ALTER TABLE Can Freeze Your Entire, [<u>https://medium.com/@Monika_Yadav/postgresql-how-a-1ms-alter-table-can-freeze-your-entire-application-79f419833a73</u>](https://medium.com/@Monika_Yadav/postgresql-how-a-1ms-alter-table-can-freeze-your-entire-application-79f419833a73)

61. How Notion Stores Pages, Blocks and Databases, [<u>https://www.benjamindickman.com/blog/how-notion-stores-pages-blocks-and-databases/</u>](https://www.benjamindickman.com/blog/how-notion-stores-pages-blocks-and-databases/)

62. Airtable Use Cases: Real Examples and Setup Guides - Data Fetcher, [<u>https://datafetcher.com/use-cases</u>](https://datafetcher.com/use-cases)

63. How scalable is Airtable? - Bold Tech Blog, [<u>https://blog.boldtech.dev/how-scalable-is-airtable/</u>](https://blog.boldtech.dev/how-scalable-is-airtable/)

64. Airtable Record Limits in 2026: Every Cap and Which One Breaks First, [<u>https://infolobby.com/blog/airtable-record-limits-when-to-move-to-a-database</u>](https://infolobby.com/blog/airtable-record-limits-when-to-move-to-a-database)

65. Airtable Data Limit Reached: 3 Common Solutions - NocoBase, [<u>https://www.nocobase.com/blog/airtable-data-limit-reached-3-common-solutions/</u>](https://www.nocobase.com/blog/airtable-data-limit-reached-3-common-solutions/)

66. Multi Tenant Architecture - developer.force.com, [<u>https://developer.salesforce.com/ja/wiki/multi_tenant_architecture</u>](https://developer.salesforce.com/ja/wiki/multi_tenant_architecture)

67. README.md - temporalio/temporal-worker-controller - GitHub, [<u>https://github.com/temporalio/temporal-worker-controller/blob/main/README.md</u>](https://github.com/temporalio/temporal-worker-controller/blob/main/README.md)

68. Upgrade on Continue-as-New \| Temporal Documentation, [<u>https://docs.temporal.io/production-deployment/worker-deployments/worker-versioning/upgrade-on-continue-as-new</u>](https://docs.temporal.io/production-deployment/worker-deployments/worker-versioning/upgrade-on-continue-as-new)

69. Deploy a Serverless Worker on GCP Cloud Run - Temporal docs, [<u>https://docs.temporal.io/production-deployment/worker-deployments/serverless-workers/cloud-run</u>](https://docs.temporal.io/production-deployment/worker-deployments/serverless-workers/cloud-run)

70. 8.8 Release announcements - Camunda 8 Docs, [<u>https://docs.camunda.io/docs/reference/announcements-release-notes/880/880-announcements/</u>](https://docs.camunda.io/docs/reference/announcements-release-notes/880/880-announcements/)

71. AKITI Bridge: Formio and Camunda 8 workflow platform, [<u>https://www.akiti-bridge.com/</u>](https://www.akiti-bridge.com/)

72. The n8n scalability benchmark - n8n Blog, [<u>https://blog.n8n.io/the-n8n-scalability-benchmark/</u>](https://blog.n8n.io/the-n8n-scalability-benchmark/)

73. CVE-2026-109449 Symfony Expression Language - Denial of Service, [<u>https://panop.io/threat-heartbeat/CVE-2026-109449/</u>](https://panop.io/threat-heartbeat/CVE-2026-109449/)

74. CVE-2026-134791: symfony/expression-language Vulnerability - Strix, [<u>https://www.strix.ai/cve/CVE-2026-134791</u>](https://www.strix.ai/cve/CVE-2026-134791)

75. [<u>https://www.postgresql.org/docs/current/ltree.html</u>](https://www.postgresql.org/docs/current/ltree.html)

76. Senior Engineer Database Answers - Madhusudansingh Rathore, [<u>https://themadhu.dev/Database/senior_engineer_database_answers/</u>](https://themadhu.dev/Database/senior_engineer_database_answers/)

77. PostgreSQL vs MySQL: Which Database Should You Choose in, [<u>https://www.bytebase.com/blog/postgres-vs-mysql/</u>](https://www.bytebase.com/blog/postgres-vs-mysql/)

78. Top 30 PostgreSQL Interview Questions and Answers \[2026\], [<u>https://www.secondtalent.com/interview-guide/postgresql/</u>](https://www.secondtalent.com/interview-guide/postgresql/)

79. PostgreSQL 18 Features That Matter, and What PostgreSQL 19 Is, [<u>https://medium.com/@antoniodipinto/postgresql-18-features-that-matter-and-what-postgresql-19-is-adding-70e4c8bd5b7d</u>](https://medium.com/@antoniodipinto/postgresql-18-features-that-matter-and-what-postgresql-19-is-adding-70e4c8bd5b7d)

80. Postgresql Release Notes - November 2026 Latest Updates, [<u>https://releasebot.io/updates/postgresql</u>](https://releasebot.io/updates/postgresql)

81. PostgreSQL 19 on ClickHouse Managed Postgres, from day one, [<u>https://clickhouse.com/blog/postgresql-19-on-clickhouse-managed-postgres-from-day-one</u>](https://clickhouse.com/blog/postgresql-19-on-clickhouse-managed-postgres-from-day-one)

82. PostgreSQL 18 - VIRTUAL Generated Columns - Hashrocket, [<u>https://hashrocket.com/blog/posts/postgresql-18-virtual-generated-columns</u>](https://hashrocket.com/blog/posts/postgresql-18-virtual-generated-columns)

83. Postgres 18: no indexes on virtual generated columns - DBGorilla, [<u>https://www.dbgorilla.com/learn/postgres/why-cant-i-index-a-virtual-generated-column-in-postgres-18/</u>](https://www.dbgorilla.com/learn/postgres/why-cant-i-index-a-virtual-generated-column-in-postgres-18/)

84. Re: create index on a jsonb timestamp field? - PostgreSQL, [<u>https://www.postgresql.org/message-id/8b5563be3bf7f0ae9826b223b61fa22d%40lerctr.org</u>](https://www.postgresql.org/message-id/8b5563be3bf7f0ae9826b223b61fa22d%40lerctr.org)

85. Create timestamp index from JSON on PostgreSQL - Stack Overflow, [<u>https://stackoverflow.com/questions/29757374/create-timestamp-index-from-json-on-postgresql</u>](https://stackoverflow.com/questions/29757374/create-timestamp-index-from-json-on-postgresql)

86. Query Planning Overhead with Many Chunks (And How to Fix It), [<u>https://dev.to/philip_mcclarence_2ef9475/query-planning-overhead-with-many-chunks-and-how-to-fix-it-1n9j</u>](https://dev.to/philip_mcclarence_2ef9475/query-planning-overhead-with-many-chunks-and-how-to-fix-it-1n9j)

87. Documentation: 19: 11.8. Partial Indexes - PostgreSQL, [<u>https://www.postgresql.org/docs/current/indexes-partial.html</u>](https://www.postgresql.org/docs/current/indexes-partial.html)

88. PostgreSQL JSONB Performance Guide: Indexing & Query, [<u>https://daily.dev/posts/postgresql-jsonb-performance-guide-indexing-query-optimization-xk88zladc</u>](https://daily.dev/posts/postgresql-jsonb-performance-guide-indexing-query-optimization-xk88zladc)

89. Postgres ALTER TABLE Lock Queue: Why Reads Time Out, [<u>https://kodekloud.com/blog/postgres-alter-table-lock/</u>](https://kodekloud.com/blog/postgres-alter-table-lock/)

90. Postgres: is there an exhaustive list of causes that make \`CREATE, [<u>https://stackoverflow.com/questions/77236198/postgres-is-there-an-exhaustive-list-of-causes-that-make-create-index-concurre</u>](https://stackoverflow.com/questions/77236198/postgres-is-there-an-exhaustive-list-of-causes-that-make-create-index-concurre)

91. PostgreSQL CREATE INDEX CONCURRENTLY – ohne Lock auf, [<u>https://mibeon.com/docs/postgresql/indexes/concurrently-erstellen/</u>](https://mibeon.com/docs/postgresql/indexes/concurrently-erstellen/)

92. RFC 8785: JSON Canonicalization Scheme (JCS), [<u>https://www.rfc-editor.org/info/rfc8785/</u>](https://www.rfc-editor.org/info/rfc8785/)

93. IETF Agent Audit Trails: What Is Actually Standardised - AgenticRail, [<u>https://agenticrail.nz/blog/ietf-agent-audit-trail/</u>](https://agenticrail.nz/blog/ietf-agent-audit-trail/)

94. Exponential Backoff and Jitter \| AWS Architecture Blog, [<u>https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/</u>](https://aws.amazon.com/blogs/architecture/exponential-backoff-and-jitter/)

95. What is exponential backoff? Formula, jitter and examples, [<u>https://webhookrelay.com/glossary/exponential-backoff/</u>](https://webhookrelay.com/glossary/exponential-backoff/)

96. A 100-Line Retry-with-Exponential-Backoff and Jitter for TypeScript, [<u>https://dev.to/gabrielanhaia/a-100-line-retry-with-exponential-backoff-and-jitter-for-typescript-38mg</u>](https://dev.to/gabrielanhaia/a-100-line-retry-with-exponential-backoff-and-jitter-for-typescript-38mg)

97. Exponential Backoff and Retry Strategy - Sujeet Jaiswal, [<u>https://sujeet.pro/articles/exponential-backoff-retry-strategy</u>](https://sujeet.pro/articles/exponential-backoff-retry-strategy)

98. [<u>https://hatchet.run/blog/multi-tenant-queues</u>](https://hatchet.run/blog/multi-tenant-queues)

99. High CPU: dequeue query at 100ms polling with 860k queued jobs, [<u>https://github.com/janbjorge/pgqueuer/issues/667</u>](https://github.com/janbjorge/pgqueuer/issues/667)

100. Changelog \| OpenWA, [<u>https://docs.open-wa.org/changelog</u>](https://docs.open-wa.org/changelog)

101. PostgreSQL Advisory Locks: Session vs Transaction Lifetime, [<u>https://www.refontelearning.com/blog/postgres-advisory-lock-lifetime</u>](https://www.refontelearning.com/blog/postgres-advisory-lock-lifetime)

102. Support for floating/local time · Issue \#75 · rlanvin/php-rrule - GitHub, [<u>https://github.com/rlanvin/php-rrule/issues/75</u>](https://github.com/rlanvin/php-rrule/issues/75)

103. [<u>https://chat2db.ai/resources/blog/keyset-pagination-postgres-guide</u>](https://chat2db.ai/resources/blog/keyset-pagination-postgres-guide)

104. PostgreSQL 19: part 5.1 (QPT) or CommitFest 2026-03, [<u>https://postgrespro.com/blog/pgsql/5973412</u>](https://postgrespro.com/blog/pgsql/5973412)
