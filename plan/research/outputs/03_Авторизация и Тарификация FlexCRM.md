# Архитектура Fail-Closed Авторизации и Тарифного Гейтирования FlexCRM

Единый движок доступа FlexCRM (Tariffler × Tenant L1/L2 × AzGuard 2.0 × DB Dynamic Roles × Switchable Active Role × FLS × AI Dual-Narrowing) проектируется как **гибридный реляционно-политический конвейер поверх axiomasoft/azguard 2.0 и PostgreSQL 19** без внешнего ReBAC-кластера и без обхода ядра AzGuard (дисквалифицированный паттерн corex-access полностью исключён). Пять прикладных ступеней авторизации исполняются строго в фазе Tx0 prepare() при DB::transactionLevel() === 0, тогда как шестая ступень (PostgreSQL 19 ENABLE + FORCE ROW LEVEL SECURITY под non-superuser ролью crm_runtime) и однозапросный ревизионный затвор revalidateCommand() выполняются внутри Tx1 (TenantSqlTransaction). Центральный биллинг Tariffler интегрируется через криптографически подписанный снимок EntitlementSnapshot (RFC 8785 JCS + PureEdDSA Ed25519 RFC 8032<sup>1</sup>) и TariffEntitlementRestriction (exemptsSuperAdmin(): false), полностью устраняя REPEATABLE READ транзакции на центральной БД flexcrm_control в горячем HTTP-пути.

Четыре сквозных механизма разблокируют 03-ACCESS-TARIFFS-AND-ROLES.md и Phase 03. Во-первых, гибридная модель системных и динамических ролей в схеме access (acc_roles, acc_role_permissions, acc_user_role_assignments, acc_active_role_sessions, acc_principal_access_epochs, acc_quota_counters) подключается через нативный SPI DatabaseDynamicRoleSource implements ProvidesGrants, FiltersQueries. Во-вторых, строгая изоляция одной активной роли (\|active_roles(session)\| = 1 по модели ANSI/INCITS 359 DSD<sup>3</sup>) обеспечивается связкой ActiveRoleGrantCondition и upstream-PR контекстной соли кэша CacheKeySaltProvider, математически исключающей межролевое отравление кэша. В-третьих, паттерн **Pre-Resolved Scope Set** транслирует деревья ltree и N:M членство в отделах в плоские предикаты AccessPredicate (=, = ANY(\$1::uuid\[\]), EXISTS по org.org_dept_closure при более 500 подотделах). В-четвёртых, FieldPolicyEnforcer закрывает вектор OWASP API3:2023 BOPLA и бинарно-поисковых inference-оракулов<sup>5</sup> в четырёх контурах (запись, сериализация, планировщик запросов и MCP/RAG), а отказ от второго параллельного read-only соединения AzGuard внутри открытой TX устраняет риск детерминированного пулового дедлока PgBouncer. Независимых производственных бенчмарков точного стека AzGuard 2.0 + PHP 8.6 не существует; приведённые ниже количественные ориентиры опираются на опубликованные измерения PostgreSQL RLS, синтетические тесты ReBAC-проекций и расчёты протокольных бюджетов с явным указанием источника.

> Фрагмент кода
>
> flowchart TD\
> Req\["Incoming Request / Queue Job / MCP Call"\] --\> S1\["1. Identity & Tenant Boundary (cp_identity_accounts + SafeTenantRuntime L1/L2)"\]\
> S1 --\> S2\["2. Central Tariff & Module Gate (Ed25519 EntitlementSnapshot + TariffEntitlementRestriction)"\]\
> S2 --\> S3\["3. Active Role Filter (acc_active_role_sessions + ActiveRoleGrantCondition)"\]\
> S3 --\> AI{"Principal == Agent / MCP?"}\
> AI --\>\|Yes\| DN\["AI Dual-Narrowing (Tariff ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole ∩ ResourceACL)"\]\
> AI --\>\|No\| S4\["4. Hybrid RBAC + ABAC (AzGuard Pipeline + DatabaseDynamicRoleSource + PreResolvedOrgScope)"\]\
> DN --\> S4\
> S4 --\> FLS\["FLS Query Planner & Write Guard (FieldPolicyEnforcer Anti-Oracle)"\]\
> FLS --\> S5\["5. Resource / Hierarchical ACL (Entity Scope + member_of_group + Vaulter ACL + Legal Hold)"\]\
> S5 --\> Fence\["Enter Tx1: TenantSqlTransaction (SET LOCAL GUC + revalidateCommand())"\]\
> Fence --\> S6\["6. PG 19 RLS Defense-in-Depth (crm_runtime non-superuser, ENABLE + FORCE RLS)"\]\
> S6 --\> Out\["FLS Recursive Allowlist Projector (REST / MCP Output Redaction)"\]

## Конкурентная деконструкция и матрица архитектурного выбора

### Инженерный разбор 6 эталонных систем авторизации

Проектирование подсистемы доступа FlexCRM опирается на формальный отбор проверенных механизмов и целевой отказ от задокументированных сбоев в шести промышленных эталонах.

| **Эталонная система** | **Ключевой механизм доступа** | **Принимаем в FlexCRM** | **Отбрасываемый антипаттерн и инженерная причина** |
|----|----|----|----|
| **Salesforce**<sup>7</sup> | Разделение OLS (Profiles, Permission Sets, Permission Set Groups + Muting), FLS, Record Sharing (ObjectShare + Group Maintenance: Role, RoleAndSubordinates, RoleAndSubordinatesInternal) и Restriction Rules (XACML PDP возвращает SQL-предикат для многозаписных запросов без материализации share-строк) | Ортогональность слоёв Object × Record × Field; компиляция ограничений в SQL-предикат (TariffEntitlementRestriction implements Restriction, FiltersAccessQueries) без материализации share-строк | Материализация Share-таблиц вызывает дорогостоящий каскадный пересчёт при перестройке оргструктуры и ownership skew при \>10,000 записей у одного владельца<sup>7</sup>; Restriction Rules в Salesforce ограничены 2–5 правилами на объект, а профиль System Administrator, по профильным обзорам администраторов, сохраняет полный доступ (в FlexCRM exemptsSuperAdmin(): false)<sup>7</sup> |
| **Bitrix24**<sup>14</sup> | Матрица Сущность × Действие × Скоуп (Нет / Свои / Отдел / Подотделы / Все), per-pipeline и stage-level права, контроль переходов Move to stage | Понятная администратору матрица скоупов и stage-level правила воронок (stage_scope_json) с явным контролем допустимых переходов между стадиями | Фрагментация движков между CRM, Задачами, Диском, Телефонией и Открытыми линиями<sup>14</sup>; отсутствие штатного FLS на стандартные поля (по отчётам партнёров по внедрению, требует кастомных модулей<sup>18</sup>); слияние множественных ролей по правилу «побеждает максимальное право» (OR-объединение)<sup>14</sup>; неконтролируемое расширение видимости в N:M отделах («право на отдел применяется ко всем отделам сотрудника»<sup>19</sup>) |
| **Odoo 17–20**<sup>21</sup> | Переключение активной компании (current_company_id / allowed_company_ids), алгебра global-правил (AND) поверх group-правил (OR), унификация ir.model.access и ir.rule в единую модель ir.access в Odoo 20 | Явное переключение контекста компании и субтрактивная алгебра глобальных ограничений (AND поверх грантов) | Неконтролируемое OR-слияние групповых ir.rule и обход record rules администратором<sup>21</sup>; подтверждённое отравление ORM-кэша при пропуске контекстных ключей (Odoo Issue \#283301: product.product.avg_cost и total_value не декларировали allowed_company_ids в @api.depends_context, из-за чего Env.cache_key отдавал оценку другой компании внутри транзакции<sup>24</sup>) |
| **AWS IAM и STS**<sup>25</sup> | sts:AssumeRole с изолированной сессией (15 мин – 12 ч; до 1 ч при role chaining), аудитом RoleSessionName/SourceIdentity в CloudTrail; пересечение SCP ∩ RCP ∩ Identity ∩ PermissionsBoundary ∩ SessionPolicy; приоритет Explicit Deny | Архитектура пересекающихся потолков: Tariffler = SCP (ограничивает даже company_owner<sup>29</sup>), scope_ceiling = Permissions Boundary (блокирует эскалацию при создании ролей<sup>31</sup>), Dual-Narrowing = Session Policy<sup>28</sup>, switch-role = AssumeRole + ANSI/INCITS 359 DSD<sup>3</sup> | Тихий AccessDenied от Permission Boundaries без структурированной причины отказа<sup>32</sup> и отсутствие реляционной SQL-компиляции списков; в FlexCRM AzGuard сохраняет машиночитаемые коды отказа (restriction.tariff_feature_denied, role_inactive) |
| **Google Zanzibar / OpenFGA / SpiceDB**<sup>34</sup> | Модель relation-туплов, внешняя консистентность Spanner и токены свежести **Zookie**, решающие проблему «нового врага» (каузальный порядок отзыва ACL и записи нового контента) | Каузальная дисциплина «нового врага» через монотонные access_epoch, role_revision, policy_epoch, azg_subject_revisions и revalidateCommand() внутри TX | «Проблема списка»: документация OpenFGA отмечает непрактичность ListObjects при росте набора<sup>38</sup>, а документация AuthZed (приведённая в анализе pg_rebac) указывает на деградацию LookupResources при \>10,000 результатах<sup>38</sup>; в синтетических локальных бенчмарках pg_rebac на 500k записей стратегия over-fetch-then-filter при 0.1% видимости (N=4,000) заполняла лишь 13% от k=20 за 73.7 ms против 6.7 ms локального точного пути, per-row check занимал 3.4 s на count(\*), а наивное развёрнутое ACL-зеркало на 100k пользователей разрасталось с 302 MB до 26.9 GB (~89x)<sup>38</sup>; операционная цена dual-write + Watch неприемлема при 500–5,000 выделенных БД |
| **Stripe / GitHub / Linear**<sup>41</sup> | Локальное кэширование Stripe Entitlements по webhook без RPC в биллинг; GitHub Fine-Grained PAT с жёстким скоупом и мгновенной ревокацией по типу токена; Linear SyncGroups и двухфазный metadata-scan | Подписанный epoch-снимок прав без синхронных обращений к биллингу на hot path, pinned API-ключи и локальные B-tree фильтры низкой кардинальности | Stripe webhook active_entitlement_summary.updated содержит максимум 10 записей (баг неполной синхронизации stripe/sync-engine#280<sup>41</sup>) и, по подтверждённым кейсам разработчиков, не отправляется при переходе истёкшего триала в paused<sup>44</sup> — требуется полный подписанный снимок с ограниченной свежестью (\<= 30s); Postgres-путь Linear на \>20 TB sync-действий деградировал на array-overlap фильтрации по широким диапазонам и декодировании отбрасываемых JSON-строк<sup>45</sup> — hot path FlexCRM обязан опираться на B-tree колонки (company_id, department_id, owner_id) |

### Матрица архитектурного выбора по 10 осям

В таблице сопоставлены три конкурирующие архитектуры для целевого профиля FlexCRM (500–5,000 выделенных БД PostgreSQL 19, до 1M сделок на аккаунт, PHP-FPM + Laravel 13.8 + Redis 7).

| **Ось сравнения** | **Zanzibar / SpiceDB / OpenFGA** | **Pure RBAC (плоский SQL)** | **Hybrid AzGuard 2.0 + DB Dynamic Roles + PG 19 RLS (Выбор FlexCRM)** |
|----|----|----|----|
| **1. Латентность authorize()** | Сетевой RPC + обход графа: Google Zanzibar на Spanner держал p95 \< 10 ms (USENIX ATC '19<sup>34</sup>), однако независимые обзоры подчёркивают неприменимость этой цифры как SLO для OSS SpiceDB/OpenFGA<sup>36</sup>; в локальном sweep-тесте pg_rebac 2,000 вызовов LookupResources (~1,100 контейнеров) заняли 93 s при concurrency 4<sup>38</sup> | Локальный SQL/кэш в одном процессе без сетевого hop к внешнему PDP | Локальный signed-кэш AzGuard с контекстной солью в Redis + локальная проверка Ed25519 без сетевых обращений к Control Plane; независимые бенчмарки PHP 8.6 + AzGuard отсутствуют, но путь исключает межсервисный ReBAC RPC и REPEATABLE READ в Central PG |
| **2. SQL-пагинация visibleTo() на 500k строк с ORDER BY / LIMIT** | Критический дефект: LookupResources/ListObjects не знает о сортировке и лимите БД; по тестам pg_rebac over-fetch деградирует нелинейно (N ≈ k / breadth), а per-row проверка занимает 3.4 s на 500k строк<sup>38</sup> | Быстрая по простым колонкам, но требует ручного ad-hoc SQL для иерархий, воронок и ABAC | Нативная SQL-компиляция Pre-Resolved Scope Set (=, = ANY(\$1::uuid\[\]), EXISTS по org_dept_closure) поверх B-tree с оптимизациями PG 17–19 SAOP и Skip Scan<sup>48</sup>; в бенчмарках PG 17.10 (Now-Next, 2M строк) прямой индексный RLS-фильтр даёт 0.30–0.37 ms на latest-50 и 11.0 ms на count(\*) для тенанта в 267k строк<sup>50</sup> |
| **3. Мгновенная консистентность при смене роли / отдела** | Eventual consistency через Outbox + Watch (в pg_rebac fail-closed RB503 через ~5 s при потере связи<sup>38</sup>); защита от «нового врага» требует проброски ZedToken/Zookie на каждый запрос<sup>34</sup> | Мгновенная в рамках одной БД (ACID), но отсутствует формализованный fencing кэшей и Wire-реплеев | Строго мгновенная (ACID): триггер в БД тенанта в той же TX инкрементирует acc_principal_access_epochs / role_revision, AzGuard получает свежую ревизию, а revalidateCommand() внутри Tx1 отсекает stale-read |
| **4. Масштабируемость на 500–5,000 DB-per-account** | Требует либо общий кластер ReBAC (разрушает физическую изоляцию данных аккаунта), либо тысячи outbox-синхронизаторов с риском head-of-line blocking<sup>38</sup> | Линейная по числу тенантных БД | Линейная по тенантам: таблицы access.\* и azg\_\* локальны внутри acc\_\<hex\>; центральный кэш EntitlementSnapshot в Redis (расчётно ~2.5 KB/аккаунт) требует 1.22 MB на 500 аккаунтов и 12.21 MB на 5,000 аккаунтов<sup>51</sup> |
| **5. Поддержка Field-Level Security (FLS)** | Ненативная: OpenFGA рекомендует вызывать /batch-check по каждому полю<sup>52</sup>, что не закрывает ORDER BY/WHERE оракулы | Отсутствует в базовой модели; ad-hoc фильтрация в сериализаторе уязвима к OWASP API3:2023<sup>5</sup> | Сквозная (4 контура): field_policy_json в acc_role_permissions исполняется единым FieldPolicyEnforcer в write-guard, query planner (anti-oracle), сериализаторе и MCP/RAG |
| **6. Переключение активной роли (Switchable Active Role)** | Ненативная: требует передачи contextual tuples<sup>53</sup> в каждый вызов и внешнего менеджера сессий | Ручная фильтрация во всех точках входа с высоким риском смешивания кэша | Нативная: acc_active_role_sessions + ActiveRoleGrantCondition + CacheKeySaltProvider гарантируют строго 1 активную роль без смешивания кэша |
| **7. Интеграция с Tariffler (Классы A–D)** | Внешняя: граф туплов не выражает limitMinor, PoolMode::Seats и FiniteGrants | Разрозненные проверки в контроллерах с риском обхода через Суперадмина или фоновые джобы | Встроенная: TariffEntitlementRestriction (exemptsSuperAdmin(): false) в Stage 5 AzGuard, 3-фазный custody + PR-7 (Класс B), acc_quota_counters (Класс C), ControLLM (Класс D) |
| **8. Совместимость с AzGuard 2.0 (без обхода ядра)** | Заменяет AzGuard, дублируя пайплайн авторизации | Ведёт к антипаттерну corex-access (фиктивный \#\[PolicyOnly\] обход ядра) | 100% нативный SPI: ProvidesGrants, FiltersQueries, GrantCondition, Restriction, FiltersAccessQueries, AccessPredicate + 3 нейтральных upstream-PR |
| **9. Тестируемость под non-superuser \*\_runtime + RLS** | Высокая сложность CI: требуется live SpiceDB/OpenFGA и эмуляция лагов Watch | Простая, но не покрывает policy/restriction-конвейер | Детерминированная: локальный PG 19 + SET ROLE crm_runtime + TenantSqlTransaction в автотестах без внешних демонов |
| **10. Операционный оверхед (инфра, бэкапы, failover)** | Высокий: дополнительный stateful-кластер ReBAC, репликация и расхождение PITR с БД тенантов | Минимальный | Низкий: бэкапы, PITR и миграции Packman для access.\* атомарны с БД тенанта; кэш Redis полностью восстановим из Control Plane и org_entitlement_cache |

## Полный PostgreSQL 19 DDL схемы access

### Архитектурные инварианты PostgreSQL 19, RLS и ролевой модели БД

DDL схемы access учитывает задокументированные механизмы и ловушки PostgreSQL 19 (релиз 19.0 от 19 ноября 2026<sup>54</sup>):

1.  **Разделение ролей владения и исполнения:** все объекты схемы access принадлежат роли crm_migrator. Приложение и воркеры подключаются под non-superuser ролью crm_runtime с NOBYPASSRLS и **без привилегии TRUNCATE**, поскольку PostgreSQL RLS не контролирует TRUNCATE, внешние ключи и уникальные ограничения<sup>56</sup>.

2.  **Принудительный RLS (ENABLE + FORCE ROW LEVEL SECURITY):** включён на каждой таблице схемы access как предохранитель от случайного подключения под владельцем таблицы<sup>56</sup>. Все RESTRICTIVE политики требуют явной инициализации app.company_mode IN ('single', 'holding_subtree', 'account_admin') — при неинициализированной сессии (значение по умолчанию 'deny') не возвращаются даже account-wide строки с company_id IS NULL.

3.  **Инлайнинг RLS-хелперов:** функции чтения GUC объявляются строго как LANGUAGE sql STABLE PARALLEL SAFE без SECURITY DEFINER и без SET search_path. По измерениям Now-Next на PostgreSQL 17.10, PL/pgSQL VOLATILE-функция в политике RLS отключает индекс и замедляет выборку latest-50 с 0.30 ms до 1,884–1,920 ms, а добавление SECURITY DEFINER или SET search_path к VOLATILE SQL-функции ломает инлайнинг (до 3,804–4,600 ms); при STABLE PARALLEL SAFE сохраняется параллельный индексный план без измеримых накладных расходов<sup>50</sup>.

4.  **Нулевые подзапросы в RLS:** колонка company_id денормализована в access.acc_role_permissions и синхронизируется триггером, что одновременно устраняет скачок латентности подзапросов IN (SELECT ...) (79–99 ms в тестах Now-Next<sup>50</sup>) и MVCC-гонку READ COMMITTED подзапросов в RLS, описанную в документации PostgreSQL 19 §5.10<sup>56</sup>.

5.  **Изоляция SECURITY DEFINER триггеров:** только триггерные функции (RETURNS trigger, которые PostgreSQL не позволяет вызывать напрямую как обычные SQL-функции<sup>59</sup>) принадлежат роли acc_trigger_guard (NOLOGIN NOINHERIT BYPASSRLS) с фиксированным SET search_path = pg_catalog, access, org и REVOKE ALL ... FROM PUBLIC<sup>57</sup>. Это позволяет проверять межофисный инвариант последнего company_owner без выдачи BYPASSRLS роли crm_runtime.

6.  **UUIDv7, Pdo\Pgsql и azg\_\* инкапсуляция:** все первичные ключи используют нативный DEFAULT uuidv7() (RFC 9562, добавлен в PG 18, предотвращает фрагментацию B-tree<sup>61</sup>). Подключения PHP 8.6 используют Pdo\Pgsql::ATTR_DISABLE_PREPARES =\> true (константа PDO::PGSQL_ATTR_DISABLE_PREPARES объявлена устаревшей в PHP 8.5<sup>64</sup>), отправляя запрос и параметры в одном вызове без именованных server-side PREPARE/DEALLOCATE, что исключает конфликт PgBouncer transaction pooling (#991) и баг булевых литералов ATTR_EMULATE_PREPARES<sup>66</sup>. Синхронизация Stage 6 azg_subject_revisions выполняется через PHP API AzGuard внутри той же Tx1, не привязывая SQL-триггер к внутренним колонкам таблиц пакета azg\_\*.

> Фрагмент кода
>
> erDiagram\
> org_companies \|\|--o{ access_acc_roles : "company_id (nullable)"\
> org_companies \|\|--o{ access_acc_user_role_assignments : "company_id"\
> org_departments \|\|--o{ access_acc_user_role_assignments : "department_id (nullable)"\
> org_departments \|\|--o{ org_dept_closure : "ancestor_id / descendant_id"\
> access_acc_roles \|\|--o{ access_acc_roles : "cloned_from_role_id"\
> access_acc_roles \|\|--o{ access_acc_role_permissions : "role_id"\
> access_acc_roles \|\|--o{ access_acc_user_role_assignments : "role_id"\
> access_acc_user_role_assignments \|\|--o{ access_acc_active_role_sessions : "assignment_id"\
> access_acc_roles \|\|--o{ access_acc_active_role_sessions : "active_role_id"\
> org_companies \|\|--o{ access_acc_principal_access_epochs : "company_id"\
> org_companies \|\|--o{ access_acc_quota_counters : "company_id"

### Готовый SQL DDL схемы access (PostgreSQL 19)

> SQL
>
> -- =============================================================================\
> -- FlexCRM Phase 03: Schema \`access\` DDL (PostgreSQL 19)\
> -- Executed as \`crm_migrator\`; application connects as non-superuser \`crm_runtime\`.\
> -- Tenant DB extensions required: btree_gist, ltree, pg_trgm.\
> -- =============================================================================\
> \
> CREATE SCHEMA IF NOT EXISTS access AUTHORIZATION crm_migrator;\
> \
> DO \$\$\
> BEGIN\
> IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'acc_trigger_guard') THEN\
> CREATE ROLE acc_trigger_guard NOLOGIN NOINHERIT BYPASSRLS;\
> END IF;\
> IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'crm_runtime') THEN\
> CREATE ROLE crm_runtime NOLOGIN NOINHERIT NOBYPASSRLS;\
> END IF;\
> END\
> \$\$;\
> \
> REVOKE ALL ON SCHEMA access FROM PUBLIC;\
> GRANT USAGE ON SCHEMA access TO crm_runtime, acc_trigger_guard;\
> \
> -- -----------------------------------------------------------------------------\
> -- 1. Inlined, PARALLEL SAFE RLS context helpers (NO SECURITY DEFINER / NO SET)\
> -- -----------------------------------------------------------------------------\
> CREATE OR REPLACE FUNCTION access.ctx_company_id()\
> RETURNS uuid\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT nullif(current_setting('app.company_id', true), '')::uuid\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION access.ctx_company_mode()\
> RETURNS text\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT coalesce(nullif(current_setting('app.company_mode', true), ''), 'deny')\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION access.ctx_allowed_company_ids()\
> RETURNS uuid\[\]\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT coalesce(nullif(current_setting('app.allowed_company_ids', true), '')::uuid\[\], ARRAY\[\]::uuid\[\])\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION access.ctx_principal_id()\
> RETURNS uuid\
> LANGUAGE sql\
> STABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT nullif(current_setting('app.principal_id', true), '')::uuid\
> \$\$;\
> \
> CREATE OR REPLACE FUNCTION access.scope_rank(p_scope varchar)\
> RETURNS smallint\
> LANGUAGE sql\
> IMMUTABLE\
> PARALLEL SAFE\
> AS \$\$\
> SELECT CASE p_scope\
> WHEN 'none' THEN 0::smallint\
> WHEN 'own' THEN 10::smallint\
> WHEN 'coassignee' THEN 20::smallint\
> WHEN 'department' THEN 30::smallint\
> WHEN 'department_tree' THEN 40::smallint\
> WHEN 'company' THEN 50::smallint\
> WHEN 'holding_subtree' THEN 60::smallint\
> WHEN 'holding_all' THEN 70::smallint\
> ELSE -1::smallint\
> END\
> \$\$;\
> \
> -- -----------------------------------------------------------------------------\
> -- 2. access.acc_roles (System + DB Dynamic Roles, Clone-to-Customize)\
> -- -----------------------------------------------------------------------------\
> CREATE TABLE access.acc_roles (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> company_id uuid NULL REFERENCES org.org_companies(id) ON DELETE CASCADE,\
> code varchar(64) NOT NULL,\
> name varchar(160) NOT NULL,\
> description text NOT NULL DEFAULT '',\
> azguard_panel varchar(64) NOT NULL DEFAULT 'crm',\
> is_system boolean NOT NULL DEFAULT false,\
> is_archived boolean NOT NULL DEFAULT false,\
> cloned_from_role_id uuid NULL REFERENCES access.acc_roles(id) ON DELETE SET NULL,\
> role_revision bigint NOT NULL DEFAULT 1 CHECK (role_revision \>= 1),\
> scope_ceiling varchar(24) NOT NULL\
> CHECK (scope_ceiling IN (\
> 'none', 'own', 'coassignee', 'department',\
> 'department_tree', 'company', 'holding_subtree', 'holding_all'\
> )),\
> hierarchy_rank smallint NOT NULL DEFAULT 100 CHECK (hierarchy_rank BETWEEN 0 AND 1000),\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> deleted_at timestamptz NULL,\
> \
> CONSTRAINT acc_roles_code_format_chk CHECK (code ~ '^\[a-z\]\[a-z0-9\_\]{1,63}\$'),\
> CONSTRAINT acc_roles_system_immutable_state_chk CHECK (\
> NOT (is_system AND (deleted_at IS NOT NULL OR is_archived = true))\
> ),\
> CONSTRAINT acc_roles_system_account_wide_chk CHECK (\
> NOT (is_system AND company_id IS NOT NULL)\
> )\
> );\
> \
> CREATE UNIQUE INDEX acc_roles_account_code_uidx\
> ON access.acc_roles (code)\
> WHERE company_id IS NULL AND deleted_at IS NULL;\
> \
> CREATE UNIQUE INDEX acc_roles_company_code_uidx\
> ON access.acc_roles (company_id, code)\
> WHERE company_id IS NOT NULL AND deleted_at IS NULL;\
> \
> CREATE INDEX acc_roles_company_active_idx\
> ON access.acc_roles (company_id, is_archived)\
> WHERE deleted_at IS NULL;\
> \
> -- -----------------------------------------------------------------------------\
> -- 3. access.acc_role_permissions (Matrix: module x entity x action x stage x FLS x ABAC)\
> -- -----------------------------------------------------------------------------\
> CREATE TABLE access.acc_role_permissions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> role_id uuid NOT NULL REFERENCES access.acc_roles(id) ON DELETE CASCADE,\
> company_id uuid NULL, -- denormalized from acc_roles.company_id for zero-subquery RLS\
> module_key varchar(48) NOT NULL,\
> entity_key varchar(64) NOT NULL,\
> action varchar(48) NOT NULL,\
> permission_key varchar(160) NOT NULL,\
> effect varchar(8) NOT NULL DEFAULT 'allow' CHECK (effect IN ('allow', 'deny')),\
> data_scope varchar(24) NOT NULL\
> CHECK (data_scope IN (\
> 'none', 'own', 'coassignee', 'department',\
> 'department_tree', 'company', 'holding_subtree', 'holding_all'\
> )),\
> stage_scope_json jsonb NULL,\
> field_policy_json jsonb NOT NULL DEFAULT '{}'::jsonb,\
> condition_json jsonb NULL,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT acc_rp_perm_key_format_chk CHECK (\
> permission_key ~ '^\[a-z\]\[a-z0-9\_\]\*(\\\[a-z0-9\_\\\]+){1,4}\$'\
> ),\
> CONSTRAINT acc_rp_forbid_ai_wildcard_hitl_chk CHECK (\
> permission_key NOT IN ('ai.\*', 'ai.\*\*')\
> ),\
> CONSTRAINT acc_rp_stage_json_obj_chk CHECK (\
> stage_scope_json IS NULL OR jsonb_typeof(stage_scope_json) = 'object'\
> ),\
> CONSTRAINT acc_rp_field_json_obj_chk CHECK (\
> jsonb_typeof(field_policy_json) = 'object'\
> ),\
> CONSTRAINT acc_rp_cond_json_obj_chk CHECK (\
> condition_json IS NULL OR jsonb_typeof(condition_json) = 'object'\
> )\
> );\
> \
> CREATE UNIQUE INDEX acc_role_permissions_role_perm_uidx\
> ON access.acc_role_permissions (role_id, permission_key);\
> \
> CREATE INDEX acc_role_permissions_role_module_idx\
> ON access.acc_role_permissions (role_id, module_key, entity_key);\
> \
> -- -----------------------------------------------------------------------------\
> -- 4. access.acc_user_role_assignments (user \| api_key \| agent -\> role in company)\
> -- -----------------------------------------------------------------------------\
> CREATE TABLE access.acc_user_role_assignments (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> principal_type varchar(16) NOT NULL CHECK (principal_type IN ('user', 'api_key', 'agent')),\
> principal_id uuid NOT NULL,\
> role_id uuid NOT NULL REFERENCES access.acc_roles(id) ON DELETE RESTRICT,\
> company_id uuid NOT NULL REFERENCES org.org_companies(id) ON DELETE CASCADE,\
> department_id uuid NULL REFERENCES org.org_departments(id) ON DELETE RESTRICT,\
> is_default boolean NOT NULL DEFAULT false,\
> expires_at timestamptz NULL,\
> origin varchar(32) NOT NULL DEFAULT 'manual'\
> CHECK (origin IN ('manual', 'system_bootstrap', 'provisioning', 'sso_sync', 'delegation')),\
> granted_by_principal_id uuid NULL,\
> revoked_at timestamptz NULL,\
> meta jsonb NOT NULL DEFAULT '{}'::jsonb,\
> created_at timestamptz NOT NULL DEFAULT now(),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> CONSTRAINT acc_ura_default_not_revoked_chk CHECK (\
> NOT (is_default = true AND revoked_at IS NOT NULL)\
> ),\
> CONSTRAINT acc_ura_apikey_must_be_default_chk CHECK (\
> principal_type \<\> 'api_key' OR (is_default = true OR revoked_at IS NOT NULL)\
> )\
> );\
> \
> CREATE UNIQUE INDEX acc_ura_active_assignment_uidx\
> ON access.acc_user_role_assignments (\
> principal_type,\
> principal_id,\
> company_id,\
> role_id,\
> coalesce(department_id, '00000000-0000-0000-0000-000000000000'::uuid)\
> )\
> WHERE revoked_at IS NULL;\
> \
> -- At most ONE default role per (principal, company)\
> CREATE UNIQUE INDEX acc_ura_single_default_uidx\
> ON access.acc_user_role_assignments (principal_type, principal_id, company_id)\
> WHERE is_default = true AND revoked_at IS NULL;\
> \
> -- API key pinned to strictly ONE active role per company\
> CREATE UNIQUE INDEX acc_ura_apikey_single_role_uidx\
> ON access.acc_user_role_assignments (principal_id, company_id)\
> WHERE principal_type = 'api_key' AND revoked_at IS NULL;\
> \
> CREATE INDEX acc_ura_principal_company_active_idx\
> ON access.acc_user_role_assignments (principal_type, principal_id, company_id)\
> WHERE revoked_at IS NULL;\
> \
> CREATE INDEX acc_ura_role_company_active_idx\
> ON access.acc_user_role_assignments (role_id, company_id)\
> WHERE revoked_at IS NULL;\
> \
> -- -----------------------------------------------------------------------------\
> -- 5. access.acc_active_role_sessions (Active Role Binding + Deterministic 403)\
> -- -----------------------------------------------------------------------------\
> CREATE TABLE access.acc_active_role_sessions (\
> id uuid PRIMARY KEY DEFAULT uuidv7(),\
> session_key varchar(128) NOT NULL, -- SHA-256 hex of session/token/WS key\
> channel varchar(16) NOT NULL\
> CHECK (channel IN ('web_session', 'api_key', 'oauth_token', 'ws_reverb', 'mcp_session', 'queue_job')),\
> principal_type varchar(16) NOT NULL CHECK (principal_type IN ('user', 'api_key', 'agent')),\
> principal_id uuid NOT NULL,\
> company_id uuid NOT NULL REFERENCES org.org_companies(id) ON DELETE CASCADE,\
> active_role_id uuid NOT NULL REFERENCES access.acc_roles(id) ON DELETE RESTRICT,\
> assignment_id uuid NOT NULL REFERENCES access.acc_user_role_assignments(id) ON DELETE RESTRICT,\
> session_epoch bigint NOT NULL DEFAULT 1 CHECK (session_epoch \>= 1),\
> switched_at timestamptz NOT NULL DEFAULT now(),\
> expires_at timestamptz NOT NULL,\
> last_seen_at timestamptz NOT NULL DEFAULT now(),\
> invalidated_at timestamptz NULL,\
> invalidation_reason varchar(32) NULL\
> CHECK (invalidation_reason IS NULL OR invalidation_reason IN ('assignment_revoked', 'role_archived', 'role_deleted', 'admin_force_logout')),\
> client_meta jsonb NOT NULL DEFAULT '{}'::jsonb,\
> \
> CONSTRAINT acc_ars_session_channel_uk UNIQUE (session_key, channel)\
> );\
> \
> CREATE INDEX acc_ars_principal_company_idx\
> ON access.acc_active_role_sessions (principal_type, principal_id, company_id);\
> \
> CREATE INDEX acc_ars_assignment_active_idx\
> ON access.acc_active_role_sessions (assignment_id)\
> WHERE invalidated_at IS NULL;\
> \
> CREATE INDEX acc_ars_role_active_idx\
> ON access.acc_active_role_sessions (active_role_id)\
> WHERE invalidated_at IS NULL;\
> \
> CREATE INDEX acc_ars_expires_idx\
> ON access.acc_active_role_sessions (expires_at);\
> \
> -- -----------------------------------------------------------------------------\
> -- 6. access.acc_principal_access_epochs (Monotonic Fencing Epoch per Principal)\
> -- -----------------------------------------------------------------------------\
> CREATE TABLE access.acc_principal_access_epochs (\
> principal_type varchar(16) NOT NULL CHECK (principal_type IN ('user', 'api_key', 'agent')),\
> principal_id uuid NOT NULL,\
> company_id uuid NOT NULL REFERENCES org.org_companies(id) ON DELETE CASCADE,\
> access_epoch bigint NOT NULL DEFAULT 1 CHECK (access_epoch \>= 1),\
> org_scope_epoch bigint NOT NULL DEFAULT 1 CHECK (org_scope_epoch \>= 1),\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> PRIMARY KEY (principal_type, principal_id, company_id)\
> );\
> \
> -- -----------------------------------------------------------------------------\
> -- 7. access.acc_quota_counters (Class C High-Cardinality Entity Cap Aggregates)\
> -- -----------------------------------------------------------------------------\
> CREATE TABLE access.acc_quota_counters (\
> company_id uuid NOT NULL REFERENCES org.org_companies(id) ON DELETE CASCADE,\
> metric_key varchar(96) NOT NULL, -- e.g. 'crm.deals.max', 'org.departments.max'\
> current_count bigint NOT NULL DEFAULT 0 CHECK (current_count \>= 0),\
> reconciled_at timestamptz NULL,\
> updated_at timestamptz NOT NULL DEFAULT now(),\
> \
> PRIMARY KEY (company_id, metric_key)\
> );\
> \
> -- -----------------------------------------------------------------------------\
> -- 8. Triggers: System Immutability, Scope Ceiling, Lockout Prevention, Epochs\
> -- -----------------------------------------------------------------------------\
> \
> -- 8a. Protect system roles from delete/archive/structural mutation\
> CREATE OR REPLACE FUNCTION access.trg_protect_system_roles()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SET search_path = pg_catalog, access\
> AS \$\$\
> BEGIN\
> IF TG_OP = 'DELETE' THEN\
> IF OLD.is_system THEN\
> RAISE EXCEPTION USING ERRCODE = 'P0001',\
> MESSAGE = 'system_role_immutable.cannot_delete';\
> END IF;\
> RETURN OLD;\
> END IF;\
> \
> IF OLD.is_system THEN\
> IF NEW.is_system IS DISTINCT FROM OLD.is_system\
> OR NEW.code IS DISTINCT FROM OLD.code\
> OR NEW.company_id IS DISTINCT FROM OLD.company_id\
> OR NEW.scope_ceiling IS DISTINCT FROM OLD.scope_ceiling\
> OR NEW.deleted_at IS NOT NULL\
> OR NEW.is_archived = true THEN\
> RAISE EXCEPTION USING ERRCODE = 'P0001',\
> MESSAGE = 'system_role_immutable.cannot_modify_core_fields';\
> END IF;\
> END IF;\
> \
> IF NEW.name IS DISTINCT FROM OLD.name\
> OR NEW.scope_ceiling IS DISTINCT FROM OLD.scope_ceiling\
> OR NEW.is_archived IS DISTINCT FROM OLD.is_archived\
> OR NEW.deleted_at IS DISTINCT FROM OLD.deleted_at THEN\
> NEW.role_revision := OLD.role_revision + 1;\
> END IF;\
> \
> NEW.updated_at := now();\
> RETURN NEW;\
> END\
> \$\$;\
> \
> CREATE TRIGGER acc_roles_protect_system_trg\
> BEFORE UPDATE OR DELETE ON access.acc_roles\
> FOR EACH ROW\
> EXECUTE FUNCTION access.trg_protect_system_roles();\
> \
> -- 8b. Invalidate active sessions immediately when a custom role is archived or soft-deleted\
> CREATE OR REPLACE FUNCTION access.trg_invalidate_sessions_on_role_deactivate()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> SET search_path = pg_catalog, access\
> AS \$\$\
> BEGIN\
> IF (NEW.is_archived = true AND OLD.is_archived = false)\
> OR (NEW.deleted_at IS NOT NULL AND OLD.deleted_at IS NULL) THEN\
> UPDATE access.acc_active_role_sessions\
> SET invalidated_at = now(),\
> invalidation_reason = CASE WHEN NEW.deleted_at IS NOT NULL THEN 'role_deleted' ELSE 'role_archived' END,\
> session_epoch = session_epoch + 1\
> WHERE active_role_id = NEW.id\
> AND invalidated_at IS NULL;\
> END IF;\
> RETURN NULL;\
> END\
> \$\$;\
> \
> ALTER FUNCTION access.trg_invalidate_sessions_on_role_deactivate() OWNER TO acc_trigger_guard;\
> REVOKE ALL ON FUNCTION access.trg_invalidate_sessions_on_role_deactivate() FROM PUBLIC;\
> \
> CREATE TRIGGER acc_roles_invalidate_sessions_trg\
> AFTER UPDATE OF is_archived, deleted_at ON access.acc_roles\
> FOR EACH ROW\
> EXECUTE FUNCTION access.trg_invalidate_sessions_on_role_deactivate();\
> \
> -- 8c. Guard permission matrix: enforce data_scope \<= scope_ceiling, sync company_id, protect system roles\
> CREATE OR REPLACE FUNCTION access.trg_guard_role_permissions()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> SET search_path = pg_catalog, access\
> AS \$\$\
> DECLARE\
> v_role record;\
> v_allow_seed boolean := coalesce(nullif(current_setting('app.allow_system_seed', true), ''), 'off') = 'on';\
> BEGIN\
> SELECT id, company_id, is_system, scope_ceiling\
> INTO v_role\
> FROM access.acc_roles\
> WHERE id = coalesce(NEW.role_id, OLD.role_id);\
> \
> -- Parent custom role already deleted by ON DELETE CASCADE\
> IF NOT FOUND THEN\
> IF TG_OP = 'DELETE' THEN\
> RETURN OLD;\
> END IF;\
> RAISE EXCEPTION USING ERRCODE = '23503', MESSAGE = 'role_not_found';\
> END IF;\
> \
> IF v_role.is_system AND NOT v_allow_seed THEN\
> RAISE EXCEPTION USING ERRCODE = 'P0001',\
> MESSAGE = 'system_role_immutable.clone_to_customize_required';\
> END IF;\
> \
> IF TG_OP IN ('INSERT', 'UPDATE') THEN\
> IF access.scope_rank(NEW.data_scope) \> access.scope_rank(v_role.scope_ceiling) THEN\
> RAISE EXCEPTION USING ERRCODE = 'P0001',\
> MESSAGE = 'scope_ceiling_exceeded';\
> END IF;\
> NEW.company_id := v_role.company_id;\
> NEW.updated_at := now();\
> END IF;\
> \
> -- O(1) cache & command fencing bump on matrix mutation\
> UPDATE access.acc_roles\
> SET role_revision = role_revision + 1,\
> updated_at = now()\
> WHERE id = v_role.id;\
> \
> IF TG_OP = 'DELETE' THEN\
> RETURN OLD;\
> END IF;\
> RETURN NEW;\
> END\
> \$\$;\
> \
> ALTER FUNCTION access.trg_guard_role_permissions() OWNER TO acc_trigger_guard;\
> REVOKE ALL ON FUNCTION access.trg_guard_role_permissions() FROM PUBLIC;\
> \
> CREATE TRIGGER acc_role_permissions_guard_trg\
> BEFORE INSERT OR UPDATE OR DELETE ON access.acc_role_permissions\
> FOR EACH ROW\
> EXECUTE FUNCTION access.trg_guard_role_permissions();\
> \
> -- 8d. Concurrency-safe Lockout Prevention for Last \`company_owner\`\
> -- Relies on default READ COMMITTED statement snapshot after pg_advisory_xact_lock\
> CREATE OR REPLACE FUNCTION access.trg_prevent_last_company_owner_lockout()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> SET search_path = pg_catalog, access, org\
> AS \$\$\
> DECLARE\
> v_owner_role_id uuid;\
> v_target_company_id uuid;\
> v_remaining_owners integer;\
> BEGIN\
> SELECT id INTO v_owner_role_id\
> FROM access.acc_roles\
> WHERE is_system = true AND code = 'company_owner' AND company_id IS NULL\
> LIMIT 1;\
> \
> IF v_owner_role_id IS NULL THEN\
> RETURN NULL;\
> END IF;\
> \
> IF OLD.role_id \<\> v_owner_role_id OR OLD.principal_type \<\> 'user' THEN\
> RETURN NULL;\
> END IF;\
> \
> v_target_company_id := OLD.company_id;\
> \
> -- Transaction-scoped advisory lock (ZERO session locks; safe under PgBouncer transaction pooling)\
> PERFORM pg_advisory_xact_lock(\
> hashtextextended('acc:owner_lockout:' \|\| v_target_company_id::text, 0)\
> );\
> \
> -- Permit cleanup if the company itself is soft-deleted\
> IF EXISTS (\
> SELECT 1 FROM org.org_companies c\
> WHERE c.id = v_target_company_id AND c.deleted_at IS NOT NULL\
> ) THEN\
> RETURN NULL;\
> END IF;\
> \
> SELECT count(\*)\
> INTO v_remaining_owners\
> FROM access.acc_user_role_assignments ura\
> WHERE ura.company_id = v_target_company_id\
> AND ura.role_id = v_owner_role_id\
> AND ura.principal_type = 'user'\
> AND ura.revoked_at IS NULL\
> AND (ura.expires_at IS NULL OR ura.expires_at \> now());\
> \
> IF v_remaining_owners \< 1 THEN\
> RAISE EXCEPTION USING ERRCODE = 'P0001',\
> MESSAGE = 'lockout_prevented.last_company_owner';\
> END IF;\
> \
> RETURN NULL;\
> END\
> \$\$;\
> \
> ALTER FUNCTION access.trg_prevent_last_company_owner_lockout() OWNER TO acc_trigger_guard;\
> REVOKE ALL ON FUNCTION access.trg_prevent_last_company_owner_lockout() FROM PUBLIC;\
> \
> CREATE CONSTRAINT TRIGGER acc_ura_prevent_last_owner_trg\
> AFTER UPDATE OR DELETE ON access.acc_user_role_assignments\
> DEFERRABLE INITIALLY DEFERRED\
> FOR EACH ROW\
> EXECUTE FUNCTION access.trg_prevent_last_company_owner_lockout();\
> \
> -- 8e. Bump principal access_epoch + invalidate active sessions when assignment revoked\
> CREATE OR REPLACE FUNCTION access.trg_on_assignment_change()\
> RETURNS trigger\
> LANGUAGE plpgsql\
> SECURITY DEFINER\
> SET search_path = pg_catalog, access\
> AS \$\$\
> DECLARE\
> v_ptype varchar(16) := coalesce(NEW.principal_type, OLD.principal_type);\
> v_pid uuid := coalesce(NEW.principal_id, OLD.principal_id);\
> v_cid uuid := coalesce(NEW.company_id, OLD.company_id);\
> BEGIN\
> INSERT INTO access.acc_principal_access_epochs\
> (principal_type, principal_id, company_id, access_epoch, org_scope_epoch, updated_at)\
> VALUES\
> (v_ptype, v_pid, v_cid, 1, 1, now())\
> ON CONFLICT (principal_type, principal_id, company_id)\
> DO UPDATE SET\
> access_epoch = access.acc_principal_access_epochs.access_epoch + 1,\
> updated_at = now();\
> \
> IF TG_OP = 'UPDATE' AND NEW.revoked_at IS NOT NULL AND OLD.revoked_at IS NULL THEN\
> UPDATE access.acc_active_role_sessions\
> SET invalidated_at = now(),\
> invalidation_reason = 'assignment_revoked',\
> session_epoch = session_epoch + 1\
> WHERE assignment_id = NEW.id\
> AND invalidated_at IS NULL;\
> END IF;\
> \
> RETURN NULL;\
> END\
> \$\$;\
> \
> ALTER FUNCTION access.trg_on_assignment_change() OWNER TO acc_trigger_guard;\
> REVOKE ALL ON FUNCTION access.trg_on_assignment_change() FROM PUBLIC;\
> \
> CREATE TRIGGER acc_ura_change_trg\
> AFTER INSERT OR UPDATE OR DELETE ON access.acc_user_role_assignments\
> FOR EACH ROW\
> EXECUTE FUNCTION access.trg_on_assignment_change();\
> \
> -- -----------------------------------------------------------------------------\
> -- 9. PostgreSQL 19 Row-Level Security (ENABLE + FORCE, fail-closed under crm_runtime)\
> -- -----------------------------------------------------------------------------\
> GRANT SELECT, INSERT, UPDATE, DELETE ON\
> access.acc_roles,\
> access.acc_role_permissions,\
> access.acc_user_role_assignments,\
> access.acc_active_role_sessions,\
> access.acc_principal_access_epochs,\
> access.acc_quota_counters\
> TO crm_runtime;\
> \
> REVOKE TRUNCATE ON ALL TABLES IN SCHEMA access FROM crm_runtime;\
> \
> ALTER TABLE access.acc_roles ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE access.acc_roles FORCE ROW LEVEL SECURITY;\
> \
> ALTER TABLE access.acc_role_permissions ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE access.acc_role_permissions FORCE ROW LEVEL SECURITY;\
> \
> ALTER TABLE access.acc_user_role_assignments ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE access.acc_user_role_assignments FORCE ROW LEVEL SECURITY;\
> \
> ALTER TABLE access.acc_active_role_sessions ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE access.acc_active_role_sessions FORCE ROW LEVEL SECURITY;\
> \
> ALTER TABLE access.acc_principal_access_epochs ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE access.acc_principal_access_epochs FORCE ROW LEVEL SECURITY;\
> \
> ALTER TABLE access.acc_quota_counters ENABLE ROW LEVEL SECURITY;\
> ALTER TABLE access.acc_quota_counters FORCE ROW LEVEL SECURITY;\
> \
> CREATE POLICY acc_roles_company_isolation ON access.acc_roles\
> AS RESTRICTIVE FOR ALL TO crm_runtime\
> USING (\
> access.ctx_company_mode() IN ('single', 'holding_subtree', 'account_admin')\
> AND (\
> company_id IS NULL\
> OR (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> )\
> )\
> WITH CHECK (\
> (company_id IS NULL AND access.ctx_company_mode() = 'account_admin')\
> OR (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> );\
> CREATE POLICY acc_roles_runtime_allow ON access.acc_roles\
> AS PERMISSIVE FOR ALL TO crm_runtime USING (true) WITH CHECK (true);\
> \
> CREATE POLICY acc_rp_company_isolation ON access.acc_role_permissions\
> AS RESTRICTIVE FOR ALL TO crm_runtime\
> USING (\
> access.ctx_company_mode() IN ('single', 'holding_subtree', 'account_admin')\
> AND (\
> company_id IS NULL\
> OR (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> )\
> )\
> WITH CHECK (\
> (company_id IS NULL AND access.ctx_company_mode() = 'account_admin')\
> OR (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> );\
> CREATE POLICY acc_rp_runtime_allow ON access.acc_role_permissions\
> AS PERMISSIVE FOR ALL TO crm_runtime USING (true) WITH CHECK (true);\
> \
> CREATE POLICY acc_ura_company_isolation ON access.acc_user_role_assignments\
> AS RESTRICTIVE FOR ALL TO crm_runtime\
> USING (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> )\
> WITH CHECK (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> );\
> CREATE POLICY acc_ura_runtime_allow ON access.acc_user_role_assignments\
> AS PERMISSIVE FOR ALL TO crm_runtime USING (true) WITH CHECK (true);\
> \
> CREATE POLICY acc_ars_company_isolation ON access.acc_active_role_sessions\
> AS RESTRICTIVE FOR ALL TO crm_runtime\
> USING (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> )\
> WITH CHECK (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> );\
> CREATE POLICY acc_ars_runtime_allow ON access.acc_active_role_sessions\
> AS PERMISSIVE FOR ALL TO crm_runtime USING (true) WITH CHECK (true);\
> \
> CREATE POLICY acc_epoch_company_isolation ON access.acc_principal_access_epochs\
> AS RESTRICTIVE FOR ALL TO crm_runtime\
> USING (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> )\
> WITH CHECK (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> );\
> CREATE POLICY acc_epoch_runtime_allow ON access.acc_principal_access_epochs\
> AS PERMISSIVE FOR ALL TO crm_runtime USING (true) WITH CHECK (true);\
> \
> CREATE POLICY acc_quota_company_isolation ON access.acc_quota_counters\
> AS RESTRICTIVE FOR ALL TO crm_runtime\
> USING (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> )\
> WITH CHECK (\
> (access.ctx_company_mode() = 'single' AND company_id = access.ctx_company_id())\
> OR (access.ctx_company_mode() = 'holding_subtree' AND company_id = ANY (access.ctx_allowed_company_ids()))\
> OR access.ctx_company_mode() = 'account_admin'\
> );\
> CREATE POLICY acc_quota_runtime_allow ON access.acc_quota_counters\
> AS PERMISSIVE FOR ALL TO crm_runtime USING (true) WITH CHECK (true);

## Архитектура Switchable Active Role поверх AzGuard

### Протокол переключения и матрица 4 типов клиентов

Переключение активной роли реализует строгий **Dynamic Separation of Duty (DSD)** с кардинальностью активного набора ролей равной 1 (ANSI/INCITS 359<sup>3</sup>) и семантикой AWS STS AssumeRole<sup>27</sup>: пользователь никогда не получает логическое OR нескольких назначенных ролей.

Протокол POST /api/v1/auth/switch-role с телом { "company_id": "\<uuid\>", "role_id": "\<uuid\>" } исполняется в четыре шага:

1.  В Tx0 (DB::transactionLevel() === 0) проверяются членство H1 (cp_identity_accounts), верифицированный EntitlementSnapshot (для не-корневой компании требуется активный флаг org.holding_mode) и существование действующего назначения в acc_user_role_assignments (revoked_at IS NULL AND (expires_at IS NULL OR expires_at \> now())) на неархивированную роль acc_roles.

2.  В Tx1 (TenantSqlTransaction) атомарно выполняется INSERT ... ON CONFLICT (session_key, channel) DO UPDATE в access.acc_active_role_sessions с инкрементом session_epoch = session_epoch + 1 и сбросом invalidated_at = NULL, invalidation_reason = NULL.

3.  В той же Tx1 пишется аудиторская запись role.switched в azg_audit_log (аналог CloudTrail AssumeRole<sup>28</sup>) и ставится outbox-событие ActiveRoleSwitched для сброса каналов Reverb WS, инкремента v_collaboration_permission_versions в Vaulter и инвалидации кэша MCP-инструментов сессии.

4.  Клиенту возвращается { "company_id", "active_role_id", "role_code", "role_revision", "session_epoch", "company_mode", "ui_capabilities_hash" }.

| **Клиент / канал** | **Передача и хранение active_role_id** | **Разрешение при 0 / 1 / \>1 ролях без переключения** | **Поведение при отзыве или архивации активной роли** |
|----|----|----|----|
| **(a) REST API / Web Session** | Авторитетное состояние — acc_active_role_sessions по session_key. Заголовок X-Active-Role-Id + X-Company-Id служит защитой от рассинхронизации вкладок (несовпадение -\> 409 active_role_mismatch) | 0 ролей -\> 403 no_active_role_in_company; 1 роль -\> детерминированный автовыбор; \>1 роли при отсутствии строки сессии -\> выбор единственной is_default = true (acc_ura_single_default_uidx); если is_default нет -\> 409 active_role_selection_required (**НИКОГДА** OR-слияние) | Триггер немедленно проставляет invalidated_at на строке сессии; следующий запрос возвращает **403 role_inactive** (вместе со списком оставшихся switchable_roles\[\], без молчаливого переключения), Reverb рвёт WS-соединение, Vaulter инкрементирует v_collaboration_permission_versions |
| **(b) API-ключ / OAuth 2.1** | api_key привязан к ровно одной (company_id, role_id) при создании (acc_ura_apikey_single_role_uidx, аналогично fine-grained PAT<sup>46</sup>); вызов switch-role возвращает 403 role_switch_forbidden_for_api_key. oauth_token несёт (company_id, active_role_id, session_epoch) в короткоживущем JWT (\<= 15m); смена роли идёт через switch-role / RFC 8693 обмен с отзывом старого jti | api_key всегда имеет кардинальность 1; oauth_token обязан явно содержать active_role_id | Немедленный 403 role_inactive в Tx0 при проверке invalidated_at, assignment_id и access_epoch |
| **(c) Очереди (QueueContextBoundary)** | Полный слепок передаётся в ExtensionRef('flexcrm:org_scope', {account_id, company_id, principal_type, principal_id, active_role_id, assignment_id, role_revision, policy_epoch, access_epoch}) | Джоба всегда исполняется строго от имени зафиксированного active_role_id | Воркер в Tx0 проверяет живое назначение, а в Tx1 вызывает revalidateCommand(): при отзыве роли до исполнения джоба падает fail-closed (RoleRevokedException) без мутации данных |
| **(d) MCP / AI-агент (McpHub)** | Делегированный токен RFC 8693 (sub = user_id, act.sub = agent_id, active_role_id, agent_role_id, RFC 8707 resource/aud binding<sup>69</sup>); **Token Passthrough строго запрещён**<sup>69</sup>. Boundary-Free JSON Schema отвергает аргументы tenantId, accountId, companyId, actorId, activeRoleId, grants (400 boundary_parameter_forbidden) | EffectiveAccess = Tariff(Account) ∩ AgentRole ∩ ToolAllowlist ∩ UserActiveRole(Company) ∩ ResourceACL. При switch-role пользователя пересобирается tools/list и перепроверяется каждый tools/call<sup>73</sup> | При отзыве UserActiveRole или AgentRole немедленно закрывается MCP-сессия (403 mcp_delegation_revoked) и отменяются незавершённые HITL-запросы |

### PHP SPI-контракты и доказательство отсутствия межролевого Cache Poisoning

Пакет axiomasoft/azguard (таргет PHP \>=8.4 \<8.7) получает продуктово-нейтральный интерфейс CacheKeySaltProvider; хост apps/crm-core (PHP ^8.6) реализует соль контекста, ActiveRoleGrantCondition и DatabaseDynamicRoleSource.

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> // =============================================================================\
> // 1. Upstream-PR в axiomasoft/azguard (PHP \>=8.4 \<8.7, product-neutral)\
> // =============================================================================\
> namespace AxiomaSoft\AzGuard\Contracts;\
> \
> use AxiomaSoft\AzGuard\Support\AuthorizationContext;\
> \
> interface CacheKeySaltProvider\
> {\
> /\*\*\
> \* Returns a deterministic canonical context salt mixed into AzGuard's\
> \* signed decision cache key. Must capture every ambient dimension that\
> \* affects GrantCondition, ProvidesGrants, or Restriction outcomes.\
> \*/\
> public function saltFor(AuthorizationContext \$context): string;\
> }\
> \
> // =============================================================================\
> // 2. Host apps/crm-core/AccessControl (PHP ^8.6)\
> // =============================================================================\
> namespace FlexCrm\AccessControl\AzGuard;\
> \
> use AxiomaSoft\AzGuard\Contracts\CacheKeySaltProvider;\
> use AxiomaSoft\AzGuard\Contracts\FiltersAccessQueries;\
> use AxiomaSoft\AzGuard\Contracts\FiltersQueries;\
> use AxiomaSoft\AzGuard\Contracts\GrantCondition;\
> use AxiomaSoft\AzGuard\Contracts\ProvidesGrants;\
> use AxiomaSoft\AzGuard\Predicates\AccessPredicate;\
> use AxiomaSoft\AzGuard\Support\AuthorizationContext;\
> use AxiomaSoft\AzGuard\Support\Grant;\
> use AxiomaSoft\AzGuard\Support\GrantSet;\
> use FlexCrm\AccessControl\Context\ActiveAccessContext;\
> use FlexCrm\AccessControl\Scope\PreResolvedOrgScopeCompiler;\
> \
> final readonly class FlexCrmCacheKeySaltProvider implements CacheKeySaltProvider\
> {\
> \#\[\Override\]\
> public function saltFor(AuthorizationContext \$context): string\
> {\
> /\*\* @var ActiveAccessContext\|null \$acc \*/\
> \$acc = \$context-\>extension('flexcrm:active_access');\
> if (\$acc === null) {\
> throw new \LogicException('Fail-closed: missing flexcrm:active_access context');\
> }\
> \
> // Fixed-arity injective tuple: UUIDs, decimal int64s, enum slugs, SHA-256 hex (no '\|' char)\
> \$canonical = implode('\|', \[\
> 'flexcrm:azg:v1',\
> \$acc-\>accountId,\
> \$acc-\>companyId,\
> \$acc-\>principalType-\>value,\
> \$acc-\>principalId,\
> \$acc-\>activeRoleId,\
> (string) \$acc-\>roleRevision,\
> (string) \$acc-\>policyEpoch,\
> (string) \$acc-\>accessEpoch,\
> (string) \$acc-\>orgScopeEpoch,\
> \$acc-\>agentId ?? '-',\
> \$acc-\>toolAllowlistHash ?? '-',\
> \]);\
> \
> return hash('sha256', \$canonical);\
> }\
> }\
> \
> final readonly class ActiveRoleGrantCondition implements GrantCondition, FiltersAccessQueries\
> {\
> \#\[\Override\]\
> public function allows(Grant \$grant, AuthorizationContext \$context): bool\
> {\
> /\*\* @var ActiveAccessContext\|null \$acc \*/\
> \$acc = \$context-\>extension('flexcrm:active_access');\
> if (\$acc === null \|\| !\$acc-\>activeAssignmentValid) {\
> return false; // Fail-closed\
> }\
> \
> \$grantRoleId = \$grant-\>meta('role_id');\
> if (!is_string(\$grantRoleId) \|\| !hash_equals(\$acc-\>activeRoleId, \$grantRoleId)) {\
> return false;\
> }\
> \
> \$grantCompanyId = \$grant-\>meta('company_id');\
> if (\$grantCompanyId !== null && !hash_equals(\$acc-\>companyId, (string) \$grantCompanyId)) {\
> return false;\
> }\
> \
> return true;\
> }\
> \
> \#\[\Override\]\
> public function toAccessPredicate(\
> AuthorizationContext \$context,\
> string \$resourceType,\
> string \$permission,\
> ): AccessPredicate {\
> /\*\* @var ActiveAccessContext\|null \$acc \*/\
> \$acc = \$context-\>extension('flexcrm:active_access');\
> \
> return (\$acc !== null && \$acc-\>activeAssignmentValid)\
> ? AccessPredicate::pass()\
> : AccessPredicate::deny();\
> }\
> }\
> \
> final readonly class DatabaseDynamicRoleSource implements ProvidesGrants, FiltersQueries\
> {\
> public function \_\_construct(\
> private RolePermissionRepository \$repository,\
> private PreResolvedOrgScopeCompiler \$scopeCompiler,\
> ) {}\
> \
> \#\[\Override\]\
> public function grantsFor(AuthorizationContext \$context): GrantSet\
> {\
> /\*\* @var ActiveAccessContext\|null \$acc \*/\
> \$acc = \$context-\>extension('flexcrm:active_access');\
> if (\$acc === null \|\| !\$acc-\>activeAssignmentValid) {\
> return GrantSet::empty();\
> }\
> \
> // Load ONLY matrix of active_role_id pinned to roleRevision (never OR across other roles)\
> \$rows = \$this-\>repository-\>loadRoleMatrix(\
> roleId: \$acc-\>activeRoleId,\
> expectedRevision: \$acc-\>roleRevision,\
> );\
> \
> \$grants = \[\];\
> foreach (\$rows as \$row) {\
> if (\$row-\>effect === 'deny') {\
> continue; // Explicit denies are enforced in Stage 5 Restriction veto\
> }\
> \
> \$grants\[\] = Grant::permission(\
> permission: \$row-\>permissionKey,\
> meta: \[\
> 'role_id' =\> \$acc-\>activeRoleId,\
> 'role_revision' =\> \$acc-\>roleRevision,\
> 'company_id' =\> \$acc-\>companyId,\
> 'data_scope' =\> \$row-\>dataScope-\>value,\
> 'stage_scope' =\> \$row-\>stageScope,\
> 'field_policy' =\> \$row-\>fieldPolicy,\
> 'condition_abac' =\> \$row-\>conditionAbac,\
> \],\
> );\
> }\
> \
> return GrantSet::fromList(\$grants);\
> }\
> \
> \#\[\Override\]\
> public function filterQuery(\
> AuthorizationContext \$context,\
> string \$resourceType,\
> string \$permission,\
> ): AccessPredicate {\
> /\*\* @var ActiveAccessContext\|null \$acc \*/\
> \$acc = \$context-\>extension('flexcrm:active_access');\
> if (\$acc === null \|\| !\$acc-\>activeAssignmentValid) {\
> return AccessPredicate::deny();\
> }\
> \
> \$rule = \$this-\>repository-\>findPermissionRule(\$acc-\>activeRoleId, \$permission);\
> if (\$rule === null \|\| \$rule-\>effect === 'deny' \|\| \$rule-\>dataScope === DataScope::None) {\
> return AccessPredicate::deny();\
> }\
> \
> return \$this-\>scopeCompiler-\>compile(\
> rule: \$rule,\
> scope: \$acc-\>resolvedOrgScope,\
> resourceType: \$resourceType,\
> );\
> }\
> }

**Формальное обоснование отсутствия Cache Poisoning между ролями одного subject_id:** пусть <img src="03_Авторизация и Тарификация FlexCRM_files/media/image13.png" style="width:3.48324in;height:0.21901in" /> — функция решения авторизации для панели <img src="03_Авторизация и Тарификация FlexCRM_files/media/image25.png" style="width:0.10775in;height:0.22627in" />, тенанта <img src="03_Авторизация и Тарификация FlexCRM_files/media/image24.png" style="height:0.23242in" />, скоупа <img src="03_Авторизация и Тарификация FlexCRM_files/media/image9.png" style="width:0.10059in;height:0.21123in" />, субъекта <img src="03_Авторизация и Тарификация FlexCRM_files/media/image26.png" style="width:0.12256in;height:0.21448in" />, права <img src="03_Авторизация и Тарификация FlexCRM_files/media/image1.png" style="width:0.47672in;height:0.21764in" /> и вектора контекста <img src="03_Авторизация и Тарификация FlexCRM_files/media/image27.png" style="width:4.24821in;height:0.21866in" />. В штатном AzGuard 2.0 ключ кэша <img src="03_Авторизация и Тарификация FlexCRM_files/media/image3.png" style="width:3.33464in;height:0.21884in" /> не зависит от <img src="03_Авторизация и Тарификация FlexCRM_files/media/image22.png" style="width:0.16846in;height:0.2211in" />, поэтому при переключении одного субъекта <img src="03_Авторизация и Тарификация FlexCRM_files/media/image26.png" style="width:0.12256in;height:0.21448in" /> между ролями <img src="03_Авторизация и Тарификация FlexCRM_files/media/image4.png" style="width:1.99707in;height:0.21843in" /> и <img src="03_Авторизация и Тарификация FlexCRM_files/media/image15.png" style="width:1.50309in;height:0.2192in" /> без смены <img src="03_Авторизация и Тарификация FlexCRM_files/media/image10.png" style="width:0.38867in;height:0.2206in" /> выполняется <img src="03_Авторизация и Тарификация FlexCRM_files/media/image11.png" style="width:1.76791in;height:0.21839in" /> при <img src="03_Авторизация и Тарификация FlexCRM_files/media/image16.png" style="width:1.3496in;height:0.21801in" /> — детерминированное отравление кэша (структурно идентично Odoo \#283301<sup>24</sup>). С CacheKeySaltProvider ключ строится как:

<img src="03_Авторизация и Тарификация FlexCRM_files/media/image12.png" style="width:6.45833in;height:0.50679in" />

Поскольку каждый компонент кортежа в <img src="03_Авторизация и Тарификация FlexCRM_files/media/image8.png" style="width:0.64453in;height:0.21831in" /> принадлежит алфавиту без символа-разделителя \| (UUID, десятичные int64, enum-коды, hex-хеши) и число полей фиксировано, отображение <img src="03_Авторизация и Тарификация FlexCRM_files/media/image20.png" style="width:0.30941in;height:0.21658in" /> инъективно: из <img src="03_Авторизация и Тарификация FlexCRM_files/media/image23.png" style="width:0.7627in;height:0.21941in" /> (смена <img src="03_Авторизация и Тарификация FlexCRM_files/media/image14.png" style="width:0.49414in;height:0.22079in" />, мутация матрицы <img src="03_Авторизация и Тарификация FlexCRM_files/media/image6.png" style="width:0.37451in;height:0.21846in" />, смена тарифа <img src="03_Авторизация и Тарификация FlexCRM_files/media/image19.png" style="width:0.31038in;height:0.21727in" /> или оргструктуры <img src="03_Авторизация и Тарификация FlexCRM_files/media/image18.png" style="width:0.31901in;height:0.2161in" />) строго следует <img src="03_Авторизация и Тарификация FlexCRM_files/media/image17.png" style="width:1.71484in;height:0.21825in" />. При допущении стойкости SHA-256 к коллизиям вероятность совпадения солей <img src="03_Авторизация и Тарификация FlexCRM_files/media/image7.png" style="width:1.70524in;height:0.21835in" /> ограничена границей коллизий <img src="03_Авторизация и Тарификация FlexCRM_files/media/image2.png" style="width:0.45882in;height:0.21898in" />, а под PRF-свойством HMAC-SHA256 кэш-записи различных ролей одного субъекта изолированы в дизъюнктных ключах без необходимости массового DEL в Redis.

### Сквозная последовательность переключения роли «Администратор -\> Бухгалтер»

> Фрагмент кода
>
> sequenceDiagram\
> autonumber\
> participant UI as "Web/SPA Client"\
> participant API as "crm-core SwitchRole"\
> participant PG as "Tenant PG 19 (acc\_\* + RLS)"\
> participant AZG as "AzGuard Cache (Redis 7)"\
> participant REV as "Reverb WS"\
> participant VLT as "apps/office-files (Vaulter)"\
> participant MCP as "apps/ai-gateway (McpHub)"\
> \
> UI-\>\>API: POST /api/v1/auth/switch-role (company_id, role_id=accountant)\
> API-\>\>PG: Tx0: verify active assignment + role not archived (Level 0)\
> API-\>\>PG: Tx1: SET LOCAL app.company_id & app.company_mode=single\
> API-\>\>PG: UPSERT acc_active_role_sessions (active_role_id=accountant, session_epoch++)\
> API-\>\>PG: INSERT azg_audit_log (role.switched) + outbox (ActiveRoleSwitched)\
> PG--\>\>API: COMMIT (session_epoch=12, role_revision=4)\
> API--\>\>UI: 200 OK (active_role_id=accountant, session_epoch=12, ui_capabilities_hash)\
> \
> par Async Outbox Fan-Out\
> API-\>\>REV: Publish session.role_switched -\> drop Admin WS channels\
> API-\>\>VLT: Wire: bump v_collaboration_permission_versions -\> revoke Admin drive WS\
> API-\>\>MCP: Invalidate session tool cache (session_key, old session_epoch=11)\
> end\
> \
> UI-\>\>API: GET /api/v1/crm/deals (X-Active-Role-Id=accountant)\
> API-\>\>AZG: Lookup key with salt SHA256(...\|accountant\|rev4\|...)\
> AZG--\>\>API: Cache MISS (Admin key salt disjoint -\> zero poisoning)\
> API-\>\>PG: Tx0: DatabaseDynamicRoleSource + PreResolvedOrgScopeResolver\
> API-\>\>PG: Tx1: SET LOCAL app.company_mode=single + SELECT visibleTo()\
> PG--\>\>API: Stage-filtered rows (contract_signed, invoice, won) + FLS projection\
> API--\>\>UI: 200 OK (Accountant view only)\
> \
> UI-\>\>MCP: tools/list (RFC 8693 delegated token, active_role_id=accountant)\
> MCP--\>\>UI: Narrowed tool catalog (org.member.remove, crm.deal.delete stripped)

## Компиляция иерархических скоупов и Visibility::visibleTo() на PG 19

### Паттерн Pre-Resolved Scope Set и N:M семантика отделов

AST AccessPredicate в AzGuard 2.0 поддерживает ровно 16 операторов (pass, deny, unsupported, all, any, not, eq, in, isNull, notNull, gte, lt, exists, partition, beforePartition, branch) и не поддерживает ltree, рекурсивные CTE, raw SQL и resourceScopes(). Поэтому в Tx0 prepare() сервис PreResolvedOrgScopeResolver вычисляет плоский DTO PreResolvedOrgScope (visibleCompanyIds\[\], visibleDepartmentIds\[\], departmentRootIds\[\], memberGroupIds\[\], coversAllCompanyDepts) по компактным таблицам org_companies и org_departments (с GiST-индексом USING GIST (path gist_ltree_ops(siglen=100)), где увеличенная относительно дефолтных 8 байт сигнатура снижает число ложных срабатываний lossy RD-tree<sup>75</sup>).

Для крупных компаний (\>500 отделов) триггер на org.org_departments поддерживает таблицу транзитивного замыкания org.org_dept_closure:

> SQL
>
> CREATE TABLE org.org_dept_closure (\
> company_id uuid NOT NULL REFERENCES org.org_companies(id) ON DELETE CASCADE,\
> ancestor_id uuid NOT NULL REFERENCES org.org_departments(id) ON DELETE CASCADE,\
> descendant_id uuid NOT NULL REFERENCES org.org_departments(id) ON DELETE CASCADE,\
> depth smallint NOT NULL CHECK (depth \>= 0),\
> PRIMARY KEY (ancestor_id, descendant_id)\
> );\
> \
> CREATE INDEX org_dept_closure_desc_anc_idx\
> ON org.org_dept_closure (descendant_id, ancestor_id);\
> CREATE INDEX org_dept_closure_company_idx\
> ON org.org_dept_closure (company_id, ancestor_id);

Критический крайний случай FlexCRM — **N:M членство в org_department_members**: один сотрудник одновременно является head в Отделе А, member в Отделе Б и deputy в Отделе В. Чтобы исключить утечку видимости по антипаттерну Bitrix24 (где доступ к отделу автоматически раскрывает все отделы сотрудника<sup>19</sup>), PreResolvedOrgScopeResolver вычисляет базовое множество корневых отделов по строгому приоритету. Если на строке acc_user_role_assignments задан конкретный department_id IS NOT NULL, базовое множество фиксируется строго как {assignment.department_id}, а прочие записи в org_department_members игнорируются. Если department_id IS NULL, применяется политика condition_json.dept_membership_filter: в режиме lead_only (по умолчанию для роли department_head и любого department_tree) в базовое множество попадают только отделы с member_role IN ('head', 'deputy') — для описанного примера это {Отдел А, Отдел В}, а Отдел Б (member) исключается; в режиме primary_only берётся единственный отдел с is_primary = true; в режиме any_membership (по умолчанию для sales_manager при скоупе department) берутся {Отдел А, Отдел Б, Отдел В}, при этом переход к department_tree всё равно ограничивается lead_only, если явно не задано tree_from_all_memberships: true.

### Адаптивная компиляция в SQL, stage-level права и защита от взрыва параметров

Протокол PostgreSQL Bind использует 16-битный счётчик и жёстко ограничивает запрос **65,535 параметрами**<sup>77</sup>. Кроме того, наивный IN (\$1, ..., \$N) при 500 отделах порождает 500 бинд-параметров и 1,517 байт SQL-плейсхолдеров, а при 5,000 отделах — 5,000 параметров и 15,017 байт<sup>51</sup>. Компилятор PreResolvedOrgScopeCompiler совместно с PG-грамматикой AzGuard (PR-A3) применяет четырёхступенчатую стратегию адаптивной компиляции:

| **Кардинальность набора N** | **Генерируемый AccessPredicate** | **Скомпилированный SQL (PostgreSQL 19)** | **Бинд-параметры и поведение планировщика PG 19** |
|----|----|----|----|
| N = 0 | AccessPredicate::deny() | WHERE 1 = 0 | 0 параметров; мгновенный Result (One-Time Filter: false) |
| N = 1 | AccessPredicate::eq('department_id', \$id) | WHERE department_id = \$1 | 1 параметр; обходит задокументированный краевой дефект планировщика одиночного = ANY (PG BUG \#17922)<sup>79</sup> |
| 2 ≤ N ≤ 500 | AccessPredicate::in('department_id', \$ids) | WHERE department_id = ANY(\$1::uuid\[\]) | 1 параметр (массив ~18.5 KB при N = 500<sup>51</sup>); активирует nbtree SAOP-сканирование PG 17–19 без повторного чтения leaf-страниц и с поддержкой ordered Index Scan / Skip Scan<sup>48</sup> |
| N \> 500 (или coversAllCompanyDepts) | При 100% покрытии -\> eq('company_id', \$cid); иначе exists('departmentClosure', in('ancestor_id', \$roots)) | WHERE EXISTS (SELECT 1 FROM org.org_dept_closure c WHERE c.descendant_id = t.department_id AND c.ancestor_id = ANY(\$1::uuid\[\])) | 1 параметр на корни (\` |

Формат JSON-контрактов stage_scope_json и condition_json в access.acc_role_permissions:

> JSON
>
> {\
> "stage_scope_json_example": {\
> "pipelines": {\
> "019a0000-0000-7000-8000-000000000010": {\
> "visible_stages": \["contract_signed", "invoice", "won"\],\
> "move_transitions": {\
> "contract_signed": \["invoice"\],\
> "invoice": \["won", "lost"\]\
> }\
> }\
> }\
> },\
> "condition_json_example": {\
> "dept_membership_filter": "lead_only",\
> "include_member_of_group": true,\
> "task_accept_author_or_perm": true,\
> "requires_ack": false\
> }\
> }

Аддитивный скоуп рабочих групп (member_of_group) всегда компилируется как AccessPredicate::any(\[AccessPredicate::isNull('group_id'), AccessPredicate::in('group_id', \$scope-\>memberGroupIds)\]), скоуп coassignee задач tsk.\* — как AccessPredicate::any(\[eq('assignee_id', \$pid), eq('author_id', \$pid), exists('coassignees', eq('member_id', \$pid))\]), а stage_scope_json — как дизъюнкция пар AccessPredicate::all(\[eq('pipeline_id', \$pl), in('stage_id', \$stages)\]).

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\AccessControl\Scope;\
> \
> use AxiomaSoft\AzGuard\Predicates\AccessPredicate;\
> \
> final readonly class PreResolvedOrgScopeCompiler\
> {\
> private const int INLINE_ARRAY_THRESHOLD = 500;\
> \
> public function compile(\
> RolePermissionRule \$rule,\
> PreResolvedOrgScope \$scope,\
> string \$resourceType,\
> ): AccessPredicate {\
> \$base = match (\$rule-\>dataScope) {\
> DataScope::None =\> AccessPredicate::deny(),\
> DataScope::Own =\> AccessPredicate::eq('owner_id', \$scope-\>principalId),\
> DataScope::Coassignee =\> AccessPredicate::any(\[\
> AccessPredicate::eq('assignee_id', \$scope-\>principalId),\
> AccessPredicate::eq('author_id', \$scope-\>principalId),\
> AccessPredicate::exists('coassignees', AccessPredicate::eq('member_id', \$scope-\>principalId)),\
> \]),\
> DataScope::Department, DataScope::DepartmentTree =\> \$this-\>compileDepartmentScope(\$rule, \$scope),\
> DataScope::Company =\> AccessPredicate::eq('company_id', \$scope-\>activeCompanyId),\
> DataScope::HoldingSubtree, DataScope::HoldingAll =\> \$this-\>compileIdSet('company_id', \$scope-\>visibleCompanyIds),\
> };\
> \
> \$clauses = \[\$base\];\
> \
> if (\$rule-\>includeMemberOfGroup && \$resourceType !== 'org_company') {\
> \$clauses\[\] = AccessPredicate::any(\[\
> AccessPredicate::isNull('group_id'),\
> \$this-\>compileIdSet('group_id', \$scope-\>memberGroupIds),\
> \]);\
> }\
> \
> if (\$rule-\>stageScope !== null) {\
> \$clauses\[\] = \$this-\>compileStageScope(\$rule-\>stageScope);\
> }\
> \
> return count(\$clauses) === 1 ? \$clauses\[0\] : AccessPredicate::all(\$clauses);\
> }\
> \
> private function compileDepartmentScope(RolePermissionRule \$rule, PreResolvedOrgScope \$scope): AccessPredicate\
> {\
> \$ids = \$rule-\>dataScope === DataScope::DepartmentTree\
> ? \$scope-\>visibleDepartmentTreeIds\
> : \$scope-\>visibleDepartmentIds;\
> \
> if (\$scope-\>coversAllCompanyDepts && \$rule-\>dataScope === DataScope::DepartmentTree) {\
> return AccessPredicate::eq('company_id', \$scope-\>activeCompanyId);\
> }\
> \
> if (count(\$ids) \> self::INLINE_ARRAY_THRESHOLD) {\
> return AccessPredicate::exists(\
> 'departmentClosure',\
> \$this-\>compileIdSet('ancestor_id', \$scope-\>departmentRootIds),\
> );\
> }\
> \
> return \$this-\>compileIdSet('department_id', \$ids);\
> }\
> \
> /\*\* @param list\<string\> \$ids \*/\
> private function compileIdSet(string \$column, array \$ids): AccessPredicate\
> {\
> return match (count(\$ids)) {\
> 0 =\> AccessPredicate::deny(),\
> 1 =\> AccessPredicate::eq(\$column, \$ids\[0\]),\
> default =\> AccessPredicate::in(\$column, \$ids),\
> };\
> }\
> }

**Обязательное LEAKPROOF-правило для запросов под PG 19 RLS:** функции lower(), оператор LIKE и pg_trgm ILIKE не имеют атрибута LEAKPROOF, поэтому при активном RLS PostgreSQL запрещает их pushdown в индекс до проверки RLS-условий (в бенчмарках Now-Next на 267,023 строках одного тенанта запрос lower(customer_email) = lower(\$1) деградировал с 0.21 ms до 34–45 ms, а LIKE 'prefix%' — с 0.24 ms до 22–24 ms<sup>50</sup>). Все фильтруемые текстовые колонки в таблицах CRM/Org обязаны использовать stored generated колонки (email_lower, phone_e164) с составным B-tree индексом (company_id, email_lower) (восстанавливает 0.25 ms<sup>50</sup>) и leakproof-диапазон ~\>=~ / ~\<~ с text_pattern_ops для префиксного поиска (0.30 ms<sup>50</sup>). PostgreSQL 19 также включает исправление CVE-2026-116327 (утечка через leaky-функции над CaseTestExpr / внутренними Param в security_barrier<sup>54</sup>).

## Field-Level Security и защита от Side-Channel Oracle Leaks

### Структура field_policy_json и сложность inference-атак

Фильтрация полей исключительно в сериализаторе REST-ответов нарушает OWASP API3:2023 (BOPLA) и оставляет открытыми side-channel оракулы через параметры сортировки, фильтрации, группировки и поиска<sup>5</sup>. Злоумышленник, которому скрыто поле в JSON-ответе, восстанавливает точное значение бинарным поиском через ?filter\[id\]=42&filter\[field\]\[gt\]=X&count=true за <img src="03_Авторизация и Тарификация FlexCRM_files/media/image5.png" style="width:1.52881in;height:0.2184in" /> запросов<sup>5</sup>:

- deal_margin (0.00–100.00%, шаг 0.01) — **14 HTTP-запросов**<sup>51</sup>;

- salary (0–5,000,000 RUB, шаг 1) — **23 HTTP-запроса** (для диапазона $`0–`$<!-- -->500,000 — 19 запросов<sup>5</sup>);

- deal_amount (0–100,000,000, шаг 1) — **27 HTTP-запросов**<sup>51</sup>;

- 10-значный company.inn — **34 HTTP-запроса**<sup>51</sup>;

- ?sort=-salary&limit=1 раскрывает запись с максимальным значением (argmax) за **1 запрос**<sup>5</sup>.

Структура acc_role_permissions.field_policy_json использует строгий линейный порядок уровней hidden (0) \< masked (1) \< read_only (2) \< read_write (3). При пересечении wildcard-шаблонов и явных правил, а также при AI Dual-Narrowing (min(FLS(AgentRole), FLS(UserActiveRole))) всегда побеждает explicit_deny или минимальный ранг:

> JSON
>
> {\
> "version": 1,\
> "default_mode": "read_write",\
> "explicit_deny": \["cost_price", "margin", "margin_pct"\],\
> "fields": {\
> "amount": { "mode": "read_only" },\
> "discount_pct": { "mode": "read_write", "max_write_value": 15 },\
> "contact.phone": { "mode": "masked", "mask_strategy": "phone_last4" },\
> "company.inn": { "mode": "masked", "mask_strategy": "inn_prefix4" }\
> },\
> "patterns": \[\
> { "glob": "financial\_\*", "mode": "hidden" },\
> { "glob": "custom_secret\_\*", "mode": "hidden" }\
> \]\
> }

### Единая точка исполнения FieldPolicyEnforcer в 4 контурах

Все четыре контура используют один неизменяемый объект ResolvedFieldPolicy, вычисляемый однократно в Tx0 prepare() для активной роли (или пересечения ролей агента и пользователя). Это исключает дрейф между сериализатором и планировщиком запросов<sup>5</sup>.

| **Контур исполнения** | **Точка перехвата** | **Политика исполнения и fail-closed реакция** | **Закрываемый вектор атаки** |
|----|----|----|----|
| **1. Write-валидация** | Pre-hydration guard команд и FormRequest до Tx1 | Каждый ключ входного POST/PATCH/PUT обязан присутствовать в схеме сущности и иметь mode === read_write (плюс проверка max_write_value). Запись в hidden, masked или read_only -\> немедленный 403 field_write_forbidden | Mass Assignment (CWE-915, OWASP API3:2023<sup>6</sup>) |
| **2. REST-сериализация** | FieldPolicyEnforcer::projectRead() в API Resource | Запрещены Model::toArray()/toJson(). Рекурсивный allowlist-проектор физически не добавляет hidden-ключи (даже как null), применяет детерминированную маску к masked (+7 \*\*\* \*\*\*-45-67, 7707\*\*\*\*\*\*) и рекурсивно проецирует вложенные связи (deal.contact, deal.company) | Excessive Data Exposure (CWE-213<sup>6</sup>) |
| **3. Query Planner Guard и разделение FTS** | До компиляции SQL в QueryBuilder / Visibility::visibleTo() | Разрешены для ?filter\[...\], ?sort=..., ?group_by=..., ?distinct=..., ?agg\[...\] только поля с mode IN ('read_only', 'read_write') (поля hidden **и** masked запрещены!). Рекурсивный обход AST инспектирует $`and/`$or/\$nor, точечные пути (owner.salary), выражения и JSONB-пути (custom_fields-\>margin). Отказ для скрытого поля и для несуществующего поля возвращает **идентичный** ответ 400 invalid_query_field (защита от schema probing<sup>5</sup>). Stored generated колонки FTS разделены на search_vector_public и search_vector_pii; search_vector_pii включается в запрос только при mode \>= read_only на все входящие в него поля (поля salary/margin/cost_price никогда не попадают в FTS) | ORDER BY, WHERE binary search, DISTINCT, GROUP BY, FTS и Schema Probing оракулы<sup>5</sup> |
| **4. MCP Tool Outputs и RAG** | McpHub output interceptor + RAG ingestion/retrieval pipeline | Поля класса Restricted (salary, cost_price, margin, bank_account, passport_data) запрещены к индексации в векторное хранилище<sup>84</sup>. Векторные чанки несут метаданные (account_id, company_id, department_id, group_id, sensitivity_tier) и фильтруются **pre-retrieval** до расчёта similarity (исключая утечку скоринга и потерю recall при post-filtering<sup>38</sup>). Каждый вывод MCP-инструмента и каждая запись в audit/operational логи проходят через FieldPolicyEnforcer::projectRead() с Dual-Narrowed политикой<sup>84</sup> | OWASP LLM02/LLM08 Sensitive Disclosure, RAG leakage и косвенная эксфильтрация через prompt injection<sup>73</sup> |

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\AccessControl\Fls;\
> \
> enum FieldAccessMode: int\
> {\
> case Hidden = 0;\
> case Masked = 1;\
> case ReadOnly = 2;\
> case ReadWrite = 3;\
> \
> public function intersect(self \$other): self\
> {\
> return self::from(min(\$this-\>value, \$other-\>value));\
> }\
> }\
> \
> interface FieldPolicyEnforcer\
> {\
> public function resolvePolicy(ActiveAccessContext \$context, string \$entityKey): ResolvedFieldPolicy;\
> \
> /\*\* @param array\<string, mixed\> \$payload @throws FieldWriteForbiddenException \*/\
> public function assertWritable(ResolvedFieldPolicy \$policy, array \$payload): void;\
> \
> /\*\* @throws InvalidQueryFieldException Uniform 400 error for hidden, masked, or unknown fields \*/\
> public function assertQueryAstAllowed(ResolvedFieldPolicy \$policy, QueryFilterSortAst \$ast): void;\
> \
> /\*\* @param array\<string, mixed\> \$record @return array\<string, mixed\> \*/\
> public function projectRead(ResolvedFieldPolicy \$policy, array \$record, ?FieldPolicyResolver \$nested = null): array;\
> \
> public function canSearchPiiVector(ResolvedFieldPolicy \$policy, string \$entityKey): bool;\
> }

## Интеграция Tariffler (Классы A–D) и отказоустойчивый кэш EntitlementSnapshot

### JSON-схема и криптографический контракт Ed25519

EntitlementSnapshot собирается в apps/control-plane одним вызовом DecideAccess::decideMany(AccessBatchQuery) (Tariffler PR-2) внутри единственной REPEATABLE READ транзакции на flexcrm_control исключительно при промахе кэша или инкременте policy_epoch. Для детерминированной кросс-языковой подписи (PHP 8.6 / Node / Go) применяется **RFC 8785 JCS** — сортировка ключей JSON-объектов строго по UTF-16BE code units, отсутствие пробелов и I-JSON (RFC 7493), при этом 38-значные limit_minor (numeric(38,0) в trf_plan_terms) сериализуются строками во избежание потери точности IEEE 754 выше 2^53<sup>1</sup>. Подпись выполняется алгоритмом **PureEdDSA Ed25519 (RFC 8032)** без прехеширования<sup>2</sup> с явным domain separation:

<img src="03_Авторизация и Тарификация FlexCRM_files/media/image21.png" style="width:6.45833in;height:0.50679in" />

Control Plane подписывает байтовую последовательность через sodium_crypto_sign_detached(\$M, $`secretKey),алюбаяизпятимакро - клетокпроверяетеёлокальночерезsodium_{c}rypto_{s}ign_{v}erify_{d}etached(`$sig, \$M, $`publicKeys\lbrack`$kid\]) без сетевых запросов<sup>89</sup>. Поле sig.kid поддерживает бесшовную ротацию ключей через набор активных публичных ключей в конфигурации.

> JSON
>
> {\
> "schema_version": 1,\
> "account_id": "019a7c2e-5f40-7b11-8e20-112233445566",\
> "space_id": "019a7c2e-5f40-7000-8000-000000000001",\
> "subject_ref": "account:019a7c2e-5f40-7b11-8e20-112233445566",\
> "policy_epoch": 42,\
> "issued_at": "2026-11-29T17:00:00Z",\
> "expires_at": "2026-11-29T17:00:30Z",\
> "hard_fail_at": "2026-11-29T17:02:00Z",\
> "active_slots": \[\
> { "slot": "plan", "plan_code": "enterprise_2026", "version_id": "019a0001-0000-7000-8000-000000000001" },\
> { "slot": "app:construction", "plan_code": "vert_construction", "version_id": "019a0002-0000-7000-8000-000000000002" },\
> { "slot": "addon:ai_pack", "plan_code": "ai_pro_100k", "version_id": "019a0003-0000-7000-8000-000000000003" }\
> \],\
> "boolean_features": {\
> "org.holding_mode": { "state": "enabled", "source": "plan" },\
> "vaulter.sheets": { "state": "enabled", "source": "plan" },\
> "vaulter.collab": { "state": "enabled", "source": "plan" },\
> "vert.construction.enabled": { "state": "enabled", "source": "app:construction" },\
> "commerce.b2b_quotes.enabled": { "state": "denied", "source": "override:local_block" }\
> },\
> "entity_caps": {\
> "crm.deals.max": { "mode": "limited", "limit_minor": "250000", "coverage_path": "exact_leaf" },\
> "crm.contacts.max": { "mode": "unlimited", "limit_minor": null, "coverage_path": "exact_leaf" },\
> "crm.pipelines.max": { "mode": "limited", "limit_minor": "25", "coverage_path": "exact_leaf" },\
> "org.departments.max": { "mode": "limited", "limit_minor": "500", "coverage_path": "exact_leaf" },\
> "tasks.max_coassignees": { "mode": "limited", "limit_minor": "20", "coverage_path": "exact_leaf" }\
> },\
> "pool_states": {\
> "org.seats.max": { "mode": "limited", "limit_minor": "50", "used_minor": "41", "pool_mode": "seats" },\
> "org.companies.max": { "mode": "limited", "limit_minor": "25", "used_minor": "4", "pool_mode": "seats" },\
> "ai.agents.max": { "mode": "limited", "limit_minor": "10", "used_minor": "3", "pool_mode": "seats" },\
> "storage.gb.max": { "mode": "limited", "limit_minor": "536870912000", "used_minor": "124000000000", "pool_mode": "gauge" },\
> "ai.credits.monthly": { "mode": "limited", "limit_minor": "10000000", "overage_allowed": true, "pool_mode": "finite_grants" }\
> },\
> "sig": {\
> "alg": "Ed25519",\
> "kid": "cp-ent-2026-q4",\
> "value": "base64url_64_byte_detached_signature"\
> }\
> }

### Протокол инвалидации, Bounded Staleness (\<= 30s) и поведение Redis 7 noeviction

Поскольку Redis Pub/Sub доставляет сообщения строго **at-most-once** (отключённые подписчики и рестарт ретранслятора теряют события<sup>92</sup>), а PHP-FPM не держит постоянных подписок, инвалидация комбинирует транзакционный Outbox, версионированные ключи эпох с жёстким TTL и локальную таблицу fallback org.org_entitlement_cache. Учитывается политика Redis 7 --maxmemory-policy noeviction: при исчерпании памяти команды записи (SET/SETEX) отклоняются с ошибкой OOM command not allowed, тогда как GET и PUBLISH продолжают выполняться<sup>94</sup>.

> Фрагмент кода
>
> stateDiagram-v2\
> state "Fresh (Ed25519 valid, now \<= expires_at 30s, snap.epoch \>= redis_epoch)" as Fresh\
> state "Refreshing (single-flight pull from Control Plane)" as Refreshing\
> state "KillSwitchBlocked (ent:kill key or override:local_block)" as KillSwitchBlocked\
> state "GraceDegraded (L3 org_entitlement_cache, safe reads only \<= 120s)" as GraceDegraded\
> state "FailClosedDeny (HTTP 403 entitlement_unverifiable)" as FailClosedDeny\
> \
> \[\*\] --\> Fresh\
> Fresh --\> Refreshing : now \> expires_at OR redis_epoch \> snap.epoch\
> Fresh --\> KillSwitchBlocked : ent:kill present OR local_block active\
> Refreshing --\> Fresh : Control Plane decideMany OK\
> Refreshing --\> GraceDegraded : Control Plane unreachable AND L3 valid AND now \<= hard_fail_at\
> GraceDegraded --\> FailClosedDeny : now \> hard_fail_at OR mutation OR sig invalid\
> Refreshing --\> FailClosedDeny : No valid L3 OR signature invalid\
> KillSwitchBlocked --\> \[\*\] : HTTP 403 tariff_feature_blocked\
> FailClosedDeny --\> \[\*\] : HTTP 403 fail-closed

Последовательность инвалидации при смене тарифа или trf_overrides (local_block kill-switch):

1.  В одной транзакции Control Plane обновляются trf_assignment_revisions / trf_overrides, инкрементируется cp_revocation_epochs.entitlement_epoch (policy_epoch++) и добавляется запись в cp_entitlement_outbox (severity = normal \| kill_switch).

2.  Outbox-воркер вызывает DecideAccess::decideMany(), подписывает свежий EntitlementSnapshot (расчётно ~2.5 KB -\> 12.21 MB в Redis на 5,000 аккаунтов<sup>51</sup>), записывает ключи с обязательными TTL (предотвращая утечку памяти под noeviction<sup>97</sup>): SET ent:snap:v1:{account_id} \<json\> EX 300 и SET ent:epoch:v1:{account_id} \<epoch\> EX 86400. При kill_switch дополнительно выставляется SET ent:kill:v1:{account_id}:{feature} 1 EX 300, выполняется PUBLISH flexcrm:ent:invalidated для мгновенного сброса долгоживущих демонов (Reverb, Vaulter WS, McpHub) и синхронно обновляется L3 org.org_entitlement_cache в БД тенанта.

3.  В Tx0 каждый PHP-FPM запрос делает один MGET ent:snap:v1:{account_id} ent:epoch:v1:{account_id}. При валидной подписи Ed25519, условии snap.policy_epoch \>= redis_epoch и now \<= snap.expires_at (issued_at + 30s) срабатывает fast path без обращения к flexcrm_control. При отставании эпохи или истечении 30-секундного окна выполняется single-flight pull с Control Plane под коротким lock-ключом (SET ent:lock:v1:{account_id} 1 EX 3 NX).

4.  При отказе Redis (OOM на запись или сетевой обрыв) система читает подписанный L3 снимок из org.org_entitlement_cache с обязательной проверкой Ed25519: для любых мутаций и kill-switch-критичных фич окно свежести строго \<= 30s (expires_at), для безопасных чтений — до 120s (hard_fail_at). По истечении границы возвращается fail-closed **403 entitlement_unverifiable** (намеренно не 503, чтобы клиентские SDK и прокси не порождали retry storm<sup>5</sup>).

### PHP-дизайн TariffEntitlementRestriction и реализация 4 классов лимитов

> PHP
>
> \<?php\
> \
> declare(strict_types=1);\
> \
> namespace FlexCrm\AccessControl\Tariffler;\
> \
> use AxiomaSoft\AzGuard\Contracts\FiltersAccessQueries;\
> use AxiomaSoft\AzGuard\Contracts\Restriction;\
> use AxiomaSoft\AzGuard\Predicates\AccessPredicate;\
> use AxiomaSoft\AzGuard\Support\AuthorizationContext;\
> use AxiomaSoft\AzGuard\Support\RestrictionResult;\
> use FlexCrm\AccessControl\Context\ActiveAccessContext;\
> \
> final readonly class TariffEntitlementRestriction implements Restriction, FiltersAccessQueries\
> {\
> public function \_\_construct(\
> private PermissionToTariffFeatureMap \$featureMap,\
> ) {}\
> \
> \#\[\Override\]\
> public function exemptsSuperAdmin(): bool\
> {\
> return false; // HARD INVARIANT: company_owner / SuperAdmin NEVER bypasses Tariffler\
> }\
> \
> \#\[\Override\]\
> public function evaluate(AuthorizationContext \$context, string \$permission): RestrictionResult\
> {\
> /\*\* @var ActiveAccessContext\|null \$acc \*/\
> \$acc = \$context-\>extension('flexcrm:active_access');\
> if (\$acc === null \|\| !\$acc-\>entitlementSnapshot-\>isVerified()) {\
> return RestrictionResult::deny('restriction.entitlement_unverifiable');\
> }\
> \
> foreach (\$this-\>featureMap-\>requiredFeaturesFor(\$permission) as \$featureKey) {\
> if (!\$acc-\>entitlementSnapshot-\>isFeatureEnabled(\$featureKey)) {\
> return RestrictionResult::deny(\
> reason: 'restriction.tariff_feature_denied',\
> meta: \[\
> 'feature_key' =\> \$featureKey,\
> 'policy_epoch' =\> \$acc-\>policyEpoch,\
> \],\
> );\
> }\
> }\
> \
> return RestrictionResult::allow();\
> }\
> \
> \#\[\Override\]\
> public function toAccessPredicate(\
> AuthorizationContext \$context,\
> string \$resourceType,\
> string \$permission,\
> ): AccessPredicate {\
> return \$this-\>evaluate(\$context, \$permission)-\>isAllowed()\
> ? AccessPredicate::pass()\
> : AccessPredicate::deny();\
> }\
> }

| **Класс лимита** | **Примеры ключей FlexCRM** | **Протокол исполнения и защита от гонок** |
|----|----|----|
| **Класс A: Feature Flags** | org.holding_mode, vaulter.sheets, vaulter.collab, vert.construction.enabled, commerce.b2b_quotes.enabled | Чтение из Ed25519-верифицированного EntitlementSnapshot.boolean_features в Tx0 через TariffEntitlementRestriction (exemptsSuperAdmin(): false). Ноль SQL-запросов в flexcrm_control. |
| **Класс B: Occupancy / Capacity** | org.seats.max (5/50/unlim), org.companies.max (1/3/25), ai.agents.max | **3-фазный Wire custody + Tariffler PR-7 split-phase:** в Tx0 (DB::transactionLevel() === 0) вызывается Control Plane prepare\*() (захват слота в trf_seat_allocations с D6 total physical lock order и TTL 60s, обходя запрет UsageStore::outsideTransaction()); в Tx1 создаётся доменная запись в БД тенанта + outbox ConfirmCustody; post-commit подтверждается executePrepared\*(), а при откате Tx1 вызывается компенсационный ReleaseCustody. |
| **Класс C: High-Cardinality Entity Caps** | crm.deals.max, crm.contacts.max, crm.pipelines.max, org.departments.max, tasks.max_coassignees | Потолок CoverageDecision::\$limitMinor читается из EntitlementSnapshot.entity_caps. Внутри Tx1 захватывается неблокирующий транзакционный замок \`SELECT pg_try_advisory_xact_lock(hashtextextended('quota:' |
| company_id |  |  |
| ':' |  |  |
| metric_key, 0))(до 3 попыток с джиттером 15–50 ms, иначе409 quota_lock_busy; 0 сессионных pg_advisory_lock\[cite: 99, 100, 101\]), затем выполняется атомарная проверка-инкремент наaccess.acc_quota_counters: UPDATE access.acc_quota_counters SET current_count = current_count + \$delta, updated_at = now() WHERE company_id = \$cid AND metric_key = \$mk AND current_count + \$delta \<= \$limit RETURNING OLD.current_count, NEW.current_count(синтаксис PG 18/19OLD/NEW\[cite: 63, 102\]). При 0 обновлённых строк транзакция откатывается с403 quota_entity_cap_exceeded. Декремент при удалении + ночной reconciler полностью исключают TOCTOU-гонки SELECT COUNT(\*)\`. |  |  |
| **Класс D: Consumables / Gauge** | storage.gb.max (StorageGauge), ai.credits.monthly (ControLLM + FiniteGrants + overage Billium) | storage.gb.max: предпроверка в Tx0 по pool_states + локальная дельта незавершённых загрузок, затем асинхронный репорт в trf_gauge_samples. ai.credits.monthly: резервирование в trf_reservations через ControLLM. Обязательные гварды: (1) проверка if (\$result-\>replayed === true) в authorize_dispatch блокирует повторный запуск LLM при Wire-реплее; (2) запрещён вызов GrantLedger::voidGrant() для частичного возврата (списывает 100% остатка гранта) — разрешены только settle(actualMinor) и release(reservationId). |

## Устранение open-TX ловушки AzGuard и каталог системных ролей

### Архитектура A против Архитектуры B для authority_transaction

AzGuard 2.0 выбрасывает source_error (invalid_configuration.authority_transaction) при вызове hasPermission() внутри открытой транзакции, а статическое соединение AZGUARD_DB_CONNECTION=azguard не следует за динамической БД тенанта acc\_\<hex\>. Ниже сопоставлены два варианта решения для 500–5,000 выделенных БД за PgBouncer (pool_mode = transaction).

| **Критерий оценки** | **Архитектура A: строгий Tx0 prepare() + revalidateCommand() в Tx1 (РЕКОМЕНДУЕТСЯ)** | **Архитектура B: второе read-only соединение AzGuard внутри открытой Tx1** |
|----|----|----|
| **Бюджет соединений PG и RAM** (расчёт при 5–10 MB на бэкенд PG, медиана 7.5 MB<sup>51</sup>) | 1 серверное соединение на активный запрос: при 500 одновременных запросах занято 500 бэкендов (~3.75 GB RAM) | 2 одновременных соединения на запрос: при 500 запросах требуется до 1,000 бэкендов (~7.50 GB RAM), двукратное давление на max_connections |
| **Дедлок пула PgBouncer (pool_mode = transaction)**<sup>51</sup> | **Невозможен (0%)**: один запрос держит не более 1 соединения в любой момент времени | **Детерминированный дедлок (100%)**: при default_pool_size = P (для сотен/тысяч логических БД PgBouncer задаётся малый P = 2..10<sup>105</sup>) ровно P одновременных запросов, открывших Tx1, исчерпывают все P слотов пула и бесконечно ждут P+1-е read-only соединение до query_wait_timeout |
| **MVCC и Read-Your-Own-Writes** | Единый снимок Tx1; revalidateCommand() сверяет access_epoch, role_revision и azg_subject_revisions в той же транзакции | Второе соединение не видит незакоммиченные изменения Tx1 и читает иной MVCC-снимок |
| **Инвариант 0 сетевого I/O в DB::transaction()** | **Соблюдается строго**: все обращения к Redis и Control Plane завершаются в Tx0 | **Нарушается**: промах кэша AzGuard внутри Tx1 вызывает сетевой I/O при удерживаемых строковых замках PG |

**Финальная рекомендация:** принять **Архитектуру A** как жёсткий инвариант. Все вызовы AzGuard::authorize() и Visibility::visibleTo() выполняются в Tx0 prepare() при DB::transactionLevel() === 0, а authority_transaction остаётся активным предохранителем от регрессий. Внутри Tx1 (TenantSqlTransaction, после SET LOCAL RLS-контекста) каждый мутирующий Command Handler и Wire-replay обработчик выполняет revalidateCommand(PreparedAuthorization \$prep) — один индексный запрос FOR SHARE на access.acc_principal_access_epochs + проверку acc_roles.role_revision, acc_active_role_sessions.invalidated_at IS NULL и azg_subject_revisions. Расхождение любой ревизии откатывает Tx1 с 403 authorization_stale_revoked, гарантируя, что Wire-replay после отзыва прав никогда не вернёт устаревший 200. Узкий upstream-PR ConnectionResolverInterface в azguard нужен исключительно для динамической маршрутизации DatabaseSource на активный tenant в Tx0 (без открытия второго соединения внутри TX).

### Эталонный каталог 8 системных ролей FlexCRM

Все 8 системных ролей сидируются с is_system = true, company_id = NULL, защищены триггером acc_roles_protect_system_trg и настраиваются исключительно через **Clone-to-Customize** (cloned_from_role_id). Сокращения скоупов: own, coas = coassignee, dept = department, dtree = department_tree, comp = company, hsub = holding_subtree, hall = holding_all.

| **Системная роль (code)** | **scope_ceiling / rank** | **org.\* и wsp.member.remove** | **crm.\* (сделки / воронки / FLS)** | **tsk.\* (задачи / accept / FSM)** | **soc.\*, cal.\*, mkg.\*, sp.\*, att.\*** | **ai.\* (агенты / HITL)** | **vaulter.\* (delegated active_role_id)** |
|----|----|----|----|----|----|----|----|
| **company_owner** | holding_all / 10 | Full (hall/comp), вкл. org.company.{create,archive} (гейтится org.holding_mode), wsp.member.remove | Full (hall/comp), экспорт/импорт, все стадии, FLS read_write на выручку/маржу/ИНН/зарплаты | Full, tsk.task.accept (comp + OR author_id); FSM submit/complete строго assignee_id | Full: soc.post.publish_company (requires_ack), cal.resource.manage, mkg.campaign.{edit,launch}, sp.\<slug\>.move_stage, все 6 att.\* | ai.agent.{view,manage,publish} (publisher ≠ editor SoD), ai.ledger.view; HITL только по целевому доменному праву (бан ai.\*) | Full Drive/Node ACL компании/холдинга (кроме удаления под Legal Hold) |
| **company_admin** | company / 20 | org.{department,member,settings} (comp), org.company.{view,edit} (comp), wsp.member.remove (запрещено снимать company_owner) | Full (comp), экспорт/импорт, все стадии; FLS: read_write на CRM, hidden на org.member.salary | Full (comp), tsk.task.accept (comp); FSM assignee_id | soc.post.publish_company, cal.resource.manage, mkg.campaign.edit (отделено от launch), sp.\<slug\>.move_stage, att.{schedule.manage,timesheet.view_others,timesheet.export} | ai.agent.{view,manage} (publish только при publisher ≠ editor), ai.ledger.view | Управление общими дисками компании и папками отделов |
| **department_head** | department_tree / 40 | org.department.view (dtree), org.member.view (dtree, без invite/remove) | view/edit/move_stage (dtree строго lead_only), без delete/export; FLS: amount read_only, cost_price/margin hidden, phone read_only | view/edit/create (dtree), tsk.task.accept (dtree + OR author_id) | cal.resource.view, sp.\<slug\>.move_stage (dtree), att.{day_session.confirm,correction.approve,absence.approve,timesheet.view_others} строго в dtree (lead_only) | ai.agent.view (dtree), без manage/publish; HITL только на собственные доменные права dtree | Read/Write в папках управляемых отделов (lead_only) |
| **sales_manager** | department / 60 | org.member.view (comp без PII) | view (dept any_membership), create/edit/move_stage (own, только sales-стадии), без delete/export; FLS: cost_price/margin hidden, company.inn read_only, contact.phone read_write | own + coas + member_of_group; accept только как author_id | soc.post.view, cal.event.own, sp.\<slug\>.move_stage (own), без mkg.campaign.launch и без управленческих att.\* | Запуск опубликованных sales-агентов в Dual-Narrowing, без ai.agent.manage | Личный диск + папки рабочих групп (member_of_group) |
| **employee** | coassignee / 80 | org.member.view (comp без PII) | none (доступ только через явный клон роли) | own + coas + member_of_group; submit/complete строго assignee_id | soc.post.view (подтверждение requires_ack), cal.event.own, личный учёт времени (0 из 6 ключей att.\*) | Запуск разрешённых общих агентов в скоупе own/coas | Личный диск + общие папки по member_of_group |
| **accountant** | company / 50 | org.company.view, org.member.view (comp) | view (comp) **только на стадиях** contract_signed, invoice, won (stage_scope_json), без create/delete; FLS: amount/inn/kpp/bank_account read_write, contact.phone masked, margin read_only | own + coas (задачи согласования оплат) | att.timesheet.{view_others,export} (comp), без att.day_session.confirm и без mkg.campaign.launch | ai.ledger.view (comp), без ai.agent.{manage,publish} | Доступ строго к финансовым папкам Vaulter (полная изоляция от админ-папок) |
| **external_auditor** | company / 90 | org.company.view, org.department.view (read-only) | Строго view (comp), без create/edit/delete/export; FLS: contact.phone/email masked, salary hidden, финрегистры read_only | Строго view (member_of_group), без мутаций | att.timesheet.view_others (read-only), ai.ledger.view (read-only) | none (запрет запуска агентов и MCP-вызовов) | Read-only доступ к выделенной папке аудита |
| **ai_agent_service** | company / 70 | org.member.view, org.department.view (read-only) | Настраиваемый per-agent потолок (по умолчанию view + create_draft, без delete/export без HITL); FLS: salary/passport/bank_account hidden | own/coas (запрет прохождения FSM complete за человека) | none на soc.post.publish_company, mkg.campaign.launch, att.\*.approve, wsp.member.remove | Работает строго в пересечении Dual-Narrowing с UserActiveRole (для автономных агентов — с AgentOwner потолком и лимитом ControLLM) | Read-only доступ к явно разрешённым папкам RAG/Tool Allowlist |

**Защита от Privilege Escalation при делегированном администрировании:** по модели AWS IAM Permissions Boundaries<sup>31</sup> RoleAdministrationService (проверка в Tx0 + ревалидация в Tx1) гарантирует четыре инварианта при создании, клонировании, изменении или назначении любой роли: (1) каждое выдаваемое право обязано входить в пересечение EffectivePerms(ActorActiveRole) ∩ TariffEnabled(Account); (2) scope_rank(target.scope_ceiling) \<= scope_rank(actor.scope_ceiling) и для каждого права scope_rank(target.data_scope) \<= scope_rank(actor.data_scope); (3) для каждого поля fls_rank(target, f) \<= fls_rank(actor, f) (администратор со скрытой зарплатой не может выдать доступ к зарплатам); (4) запрещено модифицировать матрицу собственной текущей активной роли, запрещено назначать/отзывать роли с target.hierarchy_rank \< actor.hierarchy_rank (включая вызов wsp.member.remove на company_owner со стороны company_admin), а для ai.agent.publish обязательно agent.last_edited_by_principal_id !== actor.principalId (publisher ≠ editor).

## Граница Upstream-PR (azguard + tariffler) против Host-модуля AccessControl

Все доработки в shared-пакетах (PHP \>=8.4 \<8.7, "dont-discover": \["\*"\]<sup>107</sup>) строго продуктово-нейтральны и на 100% переиспользуются в FlexCMS; доменные правила оргструктуры, переключения активной роли FlexCRM, карты тарифов, FLS и MCP изолированы в хост-модулях (PHP ^8.6).

| **Компонент / PR** | **Владелец (Пакет / Приложение)** | **PHP таргет** | **Технический контракт** | **Переиспользуемость в FlexCMS** |
|----|----|----|----|----|
| **azguard PR-A1: CacheKeySaltProvider** | axiomasoft/azguard (core) | \>=8.4 \<8.7 | Опциональный SPI-провайдер контекстной соли для подписанного кэша решений AzGuard; устраняет cache poisoning при смене контекста/роли | 100% (impersonation, preview-контексты, мульти-роли редакторов) |
| **azguard PR-A2: ConnectionResolverInterface** | axiomasoft/azguard (core) | \>=8.4 \<8.7 | Динамическое разрешение DB-соединения DatabaseSource в DB-per-tenant (следует за DatabaseFacility tenant в Tx0), сохраняя fail-closed предохранитель authority_transaction | 100% (DB-per-tenant проекты FlexCMS) |
| **azguard PR-A3: PG = ANY(\$1::type\[\]) компилятор** | axiomasoft/azguard (core) | \>=8.4 \<8.7 | Компиляция AccessPredicate::in() на драйвере pgsql в = ANY($`1::uuid\lbrack\rbrack)/ = ANY(`$<!-- -->1::text\[\]) при N ≥ 2 (1 бинд вместо N, обход лимита 65,535 и активация PG 17–19 SAOP) | 100% (SQL-фильтрация разделов, категорий и контента) |
| **axiomasoft/azguard-dynamic-roles** | Новый upstream-пакет AzGuard | \>=8.4 \<8.7 | Базовый DatabaseDynamicRoleSource implements ProvidesGrants, FiltersQueries, контракт RoleDefinitionStore и ревизионный мост с azg_subject_revisions | 100% (динамические роли в Admin UI FlexCMS) |
| **tariffler PR-1..PR-7** (базовый план) | axiomasoft/tariffler | \>=8.4 \<8.7 | FeatureEvaluation::\$attributes (PR-1), DecideAccess::decideMany() (PR-2), multi-pool spillover и иерархия холдинга (PR-3/4), FundingCalendar (PR-5), PoolMode::Capacity (PR-6), split-phase prepare\*()/executePrepared\*() + D6 lock order (PR-7) | 100% (общее ядро биллинга AxiomaSoft) |
| **tariffler PR-8: SignedSnapshotExporter** | axiomasoft/tariffler | \>=8.4 \<8.7 | RFC 8785 JCS канонизатор + PureEdDSA Ed25519 (RFC 8032) выпуск и верификация снимков с ротацией kid поверх DecideAccess::decideMany() | 100% (локальное гейтинг-кэширование на хостах FlexCMS) |
| **FlexCrmAuthorityVerifier и ActiveRoleSessionService** | apps/crm-core/AccessControl | ^8.6 | Оркестратор 6-ступенчатого конвейера в Tx0 prepare(), POST /auth/switch-role, revalidateCommand() в Tx1, ActiveRoleGrantCondition, FlexCrmCacheKeySaltProvider | Специфично для FlexCRM |
| **PreResolvedOrgScopeResolver и Compiler** | apps/crm-core/AccessControl | ^8.6 | Разрешение org_companies/org_departments ltree, N:M org_department_members (lead_only/any_membership), org_dept_closure при N \> 500, member_of_group, stage_scope_json | Специфично для оргструктуры и CRM-воронок |
| **TariffEntitlementRestriction и TenantQuotaCounterGuard** | apps/crm-core/AccessControl | ^8.6 | Карта прав org.\*/crm.\*/vert.\* -\> фичи Tariffler (exemptsSuperAdmin(): false), L2 Redis + L3 org_entitlement_cache, Класс C acc_quota_counters + pg_try_advisory_xact_lock | Специфично для каталога модулей FlexCRM |
| **FieldPolicyEnforcer** | apps/crm-core/AccessControl | ^8.6 | Исполнение field_policy_json в 4 контурах (Write Guard, Allowlist Projector, Anti-Oracle Query AST Guard, MCP/RAG Redactor) | Специфично для сущностей и API FlexCRM |
| **DualNarrowingMcpAuthorizer и FlexCrmVaulterPermissionDriver** | apps/ai-gateway, apps/office-files | ^8.6 | RFC 8693 sub/act Dual-Narrowing, Boundary-Free JSON Schema guard, запрет ai.\* для HITL, делегирование active_role_id и сброс v_collaboration_permission_versions | Специфично для макро-клеток FlexCRM |

## Чек-лист приёмки для карточек задач Phase 03

1.  **PG 19 RLS & Non-Superuser CI Gate:** все тесты AccessControl выполняются под crm_runtime с проверкой SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user -\> false, false, отказом при неинициализированном app.company_mode (0 строк даже для company_id IS NULL), отказом TRUNCATE, и контролем EXPLAIN (ANALYZE) на 100k сделок (отсутствие Seq Scan и неинлайненных функций RLS).

2.  **Switchable Active Role & Zero Cache Poisoning Suite:** субъект с ролями company_admin и accountant прогревает кэш AzGuard вызовом crm.deal.delete в роли company_admin, переключается через POST /api/v1/auth/switch-role в accountant и повторяет crm.deal.delete -\> обязательный 403, проверка stage-фильтрации crm.deal.view, разрыв WS-канала Reverb/Vaulter (v_collaboration_permission_versions++), пересборка tools/list в McpHub, а при отзыве активной роли -\> обязательный 403 role_inactive (без автопереключения на is_default).

3.  **FLS Anti-Oracle Fuzzing Suite:** автоматический прогон для каждой роли со скрытыми/маскированными полями (margin, salary, contact.phone, company.inn) по векторам ?sort=-margin, ?filter\[margin\]\[gt\]=0, ?filter\[\$or\]\[0\]\[margin\]\[gt\]=0, ?filter\[company.inn\]\[eq\]=..., ?distinct=salary, ?agg\[avg\]=margin, FTS-поиску по скрытому значению и PATCH -\> обязательный симметричный 400 invalid_query_field на чтениях (идентичный ошибке для несуществующего поля) и 403 field_write_forbidden на записи.

4.  **Concurrency, Tariffler & Open-TX Fencing Suite:** две параллельные транзакции отзывают последних двух company_owner -\> ровно одна откатывается с lockout_prevented.last_company_owner; 20 параллельных вставок сделок при crm.deals.max = 10 -\> ровно 10 успешных (acc_quota_counters + pg_try_advisory_xact_lock); trf_overrides.local_block блокирует company_owner за \<= 30s (мгновенно при живом Redis) с exemptsSuperAdmin(): false; вызов AzGuard внутри DB::transaction() гарантированно падает с invalid_configuration.authority_transaction; Wire-replay после отзыва роли откатывается в revalidateCommand() с 403 authorization_stale_revoked.

#### Источники

1.  RFC 8785: JSON Canonicalization Scheme (JCS) - hjp, [<u>https://www.hjp.at/doc/rfc/rfc8785.pdf</u>](https://www.hjp.at/doc/rfc/rfc8785.pdf)

2.  RFC 8032 EdDSA: Ed25519, [<u>https://www.rfc-editor.org/rfc/rfc8032.html</u>](https://www.rfc-editor.org/rfc/rfc8032.html)

3.  Formal Specification for Role Based Access Control User/Role and, [<u>https://tsapps.nist.gov/publication/get_pdf.cfm?pub_id=151183</u>](https://tsapps.nist.gov/publication/get_pdf.cfm?pub_id=151183)

4.  Role-Based Access Control (RBAC): A Comprehensive Guide, [<u>https://pathlock.com/blog/role-based-access-control-rbac/</u>](https://pathlock.com/blog/role-based-access-control-rbac/)

5.  Your field-level permissions probably leak through ORDER BY, [<u>https://docs.supero.dev/articles/field-level-permissions-order-by/</u>](https://docs.supero.dev/articles/field-level-permissions-order-by/)

6.  API3:2023 Broken Object Property Level Authorization, [<u>https://api-security.owasp.org/editions/2023/en/0xa3-broken-object-property-level-authorization/</u>](https://api-security.owasp.org/editions/2023/en/0xa3-broken-object-property-level-authorization/)

7.  Platform Sharing Architecture \| Get Started with Fundamentals, [<u>https://architect.salesforce.com/docs/architect/fundamentals/guide/platform-sharing-architecture.html</u>](https://architect.salesforce.com/docs/architect/fundamentals/guide/platform-sharing-architecture.html)

8.  Restriction Rules: Complementing Salesforce's Record Access, [<u>https://engineering.salesforce.com/restriction-rules-820f2218a51b/</u>](https://engineering.salesforce.com/restriction-rules-820f2218a51b/)

9.  Record-Level Access: Under the Hood - Salesforce, [<u>https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/salesforce_record_access_under_the_hood.pdf</u>](https://resources.docs.salesforce.com/latest/latest/en-us/sfdc/pdf/salesforce_record_access_under_the_hood.pdf)

10. Putting It All Together \| Record-Level Access: Under the Hood, [<u>https://developer.salesforce.com/docs/platform/salesforce-record-access-under-the-hood/guide/uth-putting-it-all-together.html</u>](https://developer.salesforce.com/docs/platform/salesforce-record-access-under-the-hood/guide/uth-putting-it-all-together.html)

11. Salesforce Restriction Rules: How to Restrict Record Access, [<u>https://www.salesforceben.com/salesforce-restriction-rules/</u>](https://www.salesforceben.com/salesforce-restriction-rules/)

12. Salesforce Sharing Model Anti-Patterns: Security & Scalability, [<u>https://salesforcecodex.com/salesforce/salesforce-sharing-model-anti-patterns/</u>](https://salesforcecodex.com/salesforce/salesforce-sharing-model-anti-patterns/)

13. Salesforce Permission Sets & Groups Explained - Nick Frates, [<u>https://nickfrates.com/salesforce-permission-sets/</u>](https://nickfrates.com/salesforce-permission-sets/)

14. Role-based access permissions in CRM - Bitrix24 Helpdesk, [<u>https://helpdesk.bitrix24.com/open/24127550/</u>](https://helpdesk.bitrix24.com/open/24127550/)

15. Access rights in Bitrix CRM - emcsoft - Medium, [<u>https://emcsoft.medium.com/access-rights-in-bitrix-crm-390619cd731c</u>](https://emcsoft.medium.com/access-rights-in-bitrix-crm-390619cd731c)

16. Bitrix24 Training Course. Appendix 6. Permissions: Move To Stage, [<u>https://emcsoft.io/blog/bitrix24-training-course-appendix-6-permissions-move-to-stage</u>](https://emcsoft.io/blog/bitrix24-training-course-appendix-6-permissions-move-to-stage)

17. CRM Access Permissions Design During Implementation: A Plan, [<u>https://acemagick.com/blog/crm-access-permissions-design-implementation/</u>](https://acemagick.com/blog/crm-access-permissions-design-implementation/)

18. Setting access permissions in Bitrix24 CRM, [<u>https://intervolgaru.com/blog/bitrix24/setting-user-rights-in-bitrix24/</u>](https://intervolgaru.com/blog/bitrix24/setting-user-rights-in-bitrix24/)

19. Configure access permissions in tasks - Bitrix24 Helpdesk, [<u>https://helpdesk.bitrix24.com/open/25908803/</u>](https://helpdesk.bitrix24.com/open/25908803/)

20. Configure access permissions for activities in CRM - Bitrix24 Helpdesk, [<u>https://helpdesk.bitrix24.com/open/25911175/</u>](https://helpdesk.bitrix24.com/open/25911175/)

21. odoo-17-security-guide.md - unclecatvn - GitHub, [<u>https://github.com/unclecatvn/agent-skills/blob/main/skills/odoo-17.0/references/odoo-17-security-guide.md</u>](https://github.com/unclecatvn/agent-skills/blob/main/skills/odoo-17.0/references/odoo-17-security-guide.md)

22. Odoo 20 Security Changes: Understanding the New ir.access Model, [<u>https://machinser.com/odoo-20-security-changes-ir-access/</u>](https://machinser.com/odoo-20-security-changes-ir-access/)

23. Security in Odoo — odoo 10.0 documentation, [<u>https://www.odoo.com/documentation/saas-13/reference/security.html</u>](https://www.odoo.com/documentation/saas-13/reference/security.html)

24. avg_cost/total_value vary with allowed_company_ids but don't, [<u>https://github.com/odoo/odoo/issues/283301</u>](https://github.com/odoo/odoo/issues/283301)

25. Permissions boundaries for IAM entities - AWS Documentation, [<u>https://docs.aws.amazon.com/IAM/latest/UserGuide/access_policies_boundaries.html</u>](https://docs.aws.amazon.com/IAM/latest/UserGuide/access_policies_boundaries.html)

26. Policy evaluation logic - AWS Identity and Access Management, [<u>https://docs.aws.amazon.com/IAM/latest/UserGuide/reference_policies_evaluation-logic.html</u>](https://docs.aws.amazon.com/IAM/latest/UserGuide/reference_policies_evaluation-logic.html)

27. AssumeRole - AWS Security Token Service, [<u>https://docs.aws.amazon.com/STS/latest/APIReference/API_AssumeRole.html</u>](https://docs.aws.amazon.com/STS/latest/APIReference/API_AssumeRole.html)

28. AWS Assume IAM Role Step by Step - Trust Policy vs Permissions, [<u>https://jhooq.com/aws-assume-iam-role/</u>](https://jhooq.com/aws-assume-iam-role/)

29. Service control policies (SCPs) - AWS Organizations, [<u>https://docs.aws.amazon.com/organizations/latest/userguide/orgs_manage_policies_scps.html</u>](https://docs.aws.amazon.com/organizations/latest/userguide/orgs_manage_policies_scps.html)

30. AWS STS and AssumeRole: Chaining, External ID, Sessions, [<u>https://nhimg.org/aws-sts-and-assumerole-guide</u>](https://nhimg.org/aws-sts-and-assumerole-guide)

31. Permission Boundaries vs SCPs vs RCPs in AWS, [<u>https://nhimg.org/permission-boundaries-vs-service-control-policies-guide</u>](https://nhimg.org/permission-boundaries-vs-service-control-policies-guide)

32. IAM Policy Evaluation Logic Step-by-Step - Explicit Deny, RCP, SCP, [<u>https://hidekazu-konishi.com/entry/iam_policy_evaluation_logic_step_by_step.html</u>](https://hidekazu-konishi.com/entry/iam_policy_evaluation_logic_step_by_step.html)

33. AWS IAM Permissions Boundaries: A Practical Guide - Safeguard.sh, [<u>https://safeguard.sh/resources/blog/aws-iam-permissions-boundaries-guide</u>](https://safeguard.sh/resources/blog/aws-iam-permissions-boundaries-guide)

34. Zanzibar: Google's Consistent, Global Authorization System \| USENIX, [<u>https://www.usenix.org/system/files/atc19-pang.pdf</u>](https://www.usenix.org/system/files/atc19-pang.pdf)

35. Zanzibar: Global Authorization System \| PDF \| Http Cookie - Scribd, [<u>https://www.scribd.com/document/578819472/Zanzibar-Google-s-Consistent-Global-Authorization-System</u>](https://www.scribd.com/document/578819472/Zanzibar-Google-s-Consistent-Global-Authorization-System)

36. Google Zanzibar Explained: ReBAC, Tuples & Zookies, [<u>https://vertexfrontier.com/google-zanzibar-explained/</u>](https://vertexfrontier.com/google-zanzibar-explained/)

37. Google Zanzibar - Jon Moshier, [<u>https://jonmoshier.com/notes/google-zanzibar/</u>](https://jonmoshier.com/notes/google-zanzibar/)

38. Why not X? \| pg_rebac, [<u>https://www.pgrebac.com/docs/why-not/</u>](https://www.pgrebac.com/docs/why-not/)

39. OpenFGA vs Permify vs SpiceDB (2026) — PkgPulse Guides, [<u>https://www.pkgpulse.com/guides/openfga-vs-permify-vs-spicedb-zanzibar-authorization-2026</u>](https://www.pkgpulse.com/guides/openfga-vs-permify-vs-spicedb-zanzibar-authorization-2026)

40. Search With Permissions - OpenFGA, [<u>https://openfga.dev/docs/interacting/search-with-permissions</u>](https://openfga.dev/docs/interacting/search-with-permissions)

41. Entitlements - Stripe Documentation, [<u>https://docs.stripe.com/billing/entitlements?dashboard-or-api=api</u>](https://docs.stripe.com/billing/entitlements?dashboard-or-api=api)

42. Webhook event: entitlements.active_entitlement_summary.updated, [<u>https://github.com/stripe/sync-engine/issues/280</u>](https://github.com/stripe/sync-engine/issues/280)

43. Features from Stripe Entitlements - MakerKit, [<u>https://makerkit.dev/docs/void-cloudflare/billing/entitlements</u>](https://makerkit.dev/docs/void-cloudflare/billing/entitlements)

44. Stripe: Entitlements are not updated after Trial ends \[closed\], [<u>https://stackoverflow.com/questions/79212014/stripe-entitlements-are-not-updated-after-trial-ends</u>](https://stackoverflow.com/questions/79212014/stripe-entitlements-are-not-updated-after-trial-ends)

45. Rebuilding Linear's delta sync read path, [<u>https://linear.app/now/rebuilding-delta-sync-read-path</u>](https://linear.app/now/rebuilding-delta-sync-read-path)

46. Fine-grained or classic GitHub personal access tokens: how to choose, [<u>https://safeguard.sh/resources/blog/fine-grained-vs-classic-github-personal-access-tokens</u>](https://safeguard.sh/resources/blog/fine-grained-vs-classic-github-personal-access-tokens)

47. Credential revocation and deauthorization by token type, [<u>https://github.blog/changelog/2026-08-18-credential-revocation-and-deauthorization-by-token-type/</u>](https://github.blog/changelog/2026-08-18-credential-revocation-and-deauthorization-by-token-type/)

48. Waiting for Postgres 17: Faster B-Tree Index Scans for IN(...) lists, [<u>https://pganalyze.com/blog/5mins-postgres-17-faster-btree-index-scans</u>](https://pganalyze.com/blog/5mins-postgres-17-faster-btree-index-scans)

49. PostgreSQL 18 B-tree Skip Scan for Better Queries - Neon, [<u>https://neon.com/postgresql/18/skip-scan-btree</u>](https://neon.com/postgresql/18/skip-scan-btree)

50. Row-level security performance in PostgreSQL, measured - Now-Next, [<u>https://now-next.nl/en/insights/row-level-security-performance-postgresql/</u>](https://now-next.nl/en/insights/row-level-security-performance-postgresql/)

51. [<u>unknown_url</u>](http://docs.google.com/unknown_url)

52. Check, Read, Expand, ListObjects and ListUsers - OpenFGA, [<u>https://openfga.dev/docs/interacting/relationship-queries</u>](https://openfga.dev/docs/interacting/relationship-queries)

53. Contextual Tuples - OpenFGA, [<u>https://openfga.dev/docs/interacting/contextual-tuples</u>](https://openfga.dev/docs/interacting/contextual-tuples)

54. Postgresql Release Notes - November 2026 Latest Updates, [<u>https://releasebot.io/updates/postgresql</u>](https://releasebot.io/updates/postgresql)

55. Postgres Release Notes - All Versions - Bucardo, [<u>https://bucardo.org/postgres_all_versions.html</u>](https://bucardo.org/postgres_all_versions.html)

56. Documentation: 19: 5.10. Row Security Policies - PostgreSQL, [<u>https://www.postgresql.org/docs/current/ddl-rowsecurity.html</u>](https://www.postgresql.org/docs/current/ddl-rowsecurity.html)

57. PostgreSQL BYPASSRLS: who bypasses row-level security?, [<u>https://now-next.nl/en/insights/postgresql-bypassrls-who-bypasses-row-level-security/</u>](https://now-next.nl/en/insights/postgresql-bypassrls-who-bypasses-row-level-security/)

58. Postgres Row-Level Security: Policies, Pitfalls, Performance, [<u>https://rivestack.io/blog/postgresql-row-level-security</u>](https://rivestack.io/blog/postgresql-row-level-security)

59. Re: trigger functions can only be called as triggers - PostgreSQL, [<u>https://www.postgresql.org/message-id/6946.1250174217@sss.pgh.pa.us</u>](https://www.postgresql.org/message-id/6946.1250174217@sss.pgh.pa.us)

60. What are the privileges required to execute a trigger function in, [<u>https://dba.stackexchange.com/questions/46833/what-are-the-privileges-required-to-execute-a-trigger-function-in-postgresql</u>](https://dba.stackexchange.com/questions/46833/what-are-the-privileges-required-to-execute-a-trigger-function-in-postgresql)

61. Documentation: 19: 9.15. UUID Functions - PostgreSQL, [<u>https://www.postgresql.org/docs/current/functions-uuid.html</u>](https://www.postgresql.org/docs/current/functions-uuid.html)

62. PostgreSQL 18 supports UUIDv7 - MasahikoSawada, [<u>https://masahikosawada.github.io/2025/09/04/UUIDv7-in-PostgreSQL/</u>](https://masahikosawada.github.io/2025/09/04/UUIDv7-in-PostgreSQL/)

63. PostgreSQL 18/19 New Features in Depth: From I/O Prefetch to, [<u>https://www.ivorysql.org/blog/pg-18-19-new-features</u>](https://www.ivorysql.org/blog/pg-18-19-new-features)

64. PostgreSQL PDO Driver (PDO_PGSQL) - PHP, [<u>https://www.php.net/manual/en/ref.pdo-pgsql.php</u>](https://www.php.net/manual/en/ref.pdo-pgsql.php)

65. Deprecated Features - Manual - PHP, [<u>https://www.php.net/manual/en/migration85.deprecated.php</u>](https://www.php.net/manual/en/migration85.deprecated.php)

66. Pdo\Pgsql - Manual - PHP, [<u>https://www.php.net/manual/en/class.pdo-pgsql.php</u>](https://www.php.net/manual/en/class.pdo-pgsql.php)

67. \[PHP/PBO\] 'prepared statement "pdo_stmt_00000001" does not, [<u>https://github.com/pgbouncer/pgbouncer/issues/991</u>](https://github.com/pgbouncer/pgbouncer/issues/991)

68. Configuring Laravel + PgBouncer Without Breaking Booleans, [<u>https://goldlapel.com/grounds/connection-pooling/laravel-pgbouncer-boolean-prepared-statements</u>](https://goldlapel.com/grounds/connection-pooling/laravel-pgbouncer-boolean-prepared-statements)

69. Authorization - What is the Model Context Protocol (MCP)?, [<u>https://modelcontextprotocol.io/specification/draft/basic/authorization</u>](https://modelcontextprotocol.io/specification/draft/basic/authorization)

70. OAuth 2.0 Extension: On-Behalf-Of User Authorization for AI Agents, [<u>https://www.ietf.org/archive/id/draft-oauth-ai-agents-on-behalf-of-user-00.html</u>](https://www.ietf.org/archive/id/draft-oauth-ai-agents-on-behalf-of-user-00.html)

71. OAuth 2.0 Token Exchange (RFC 8693) for Agent Delegation, [<u>https://mojoauth.com/blog/oauth-2-0-token-exchange-rfc-8693-for-agent-delegation-a-worked-example</u>](https://mojoauth.com/blog/oauth-2-0-token-exchange-rfc-8693-for-agent-delegation-a-worked-example)

72. Diving Into the MCP Authorization Specification - Descope, [<u>https://www.descope.com/blog/post/mcp-auth-spec</u>](https://www.descope.com/blog/post/mcp-auth-spec)

73. Confused Deputy Problem in AI Agents and MCP - Permit.io, [<u>https://www.permit.io/blog/confused-deputy-problem-ai-agents-mcp</u>](https://www.permit.io/blog/confused-deputy-problem-ai-agents-mcp)

74. Authorization for MCP Servers - OpenFGA, [<u>https://openfga.dev/docs/modeling/agents/mcp-authorization</u>](https://openfga.dev/docs/modeling/agents/mcp-authorization)

75. 18: F.22. ltree — hierarchical tree-like data type - PostgreSQL, [<u>https://www.postgresql.org/docs/current/ltree.html</u>](https://www.postgresql.org/docs/current/ltree.html)

76. Postgresql Ltree performance much worse with GisT index, [<u>https://stackoverflow.com/questions/76352277/postgresql-ltree-performance-much-worse-with-gist-index</u>](https://stackoverflow.com/questions/76352277/postgresql-ltree-performance-much-worse-with-gist-index)

77. passing the 65535 parameter limit in postgres, for those bulk data, [<u>https://www.reddit.com/r/programming/comments/ndbzv5/passing_the_65535_parameter_limit_in_postgres_for/</u>](https://www.reddit.com/r/programming/comments/ndbzv5/passing_the_65535_parameter_limit_in_postgres_for/)

78. Documentation: 19: Appendix K. PostgreSQL Limits, [<u>https://www.postgresql.org/docs/current/limits.html</u>](https://www.postgresql.org/docs/current/limits.html)

79. Postgres performance with IN vs ANY - pganalyze, [<u>https://pganalyze.com/blog/5mins-postgres-performance-in-vs-any</u>](https://pganalyze.com/blog/5mins-postgres-performance-in-vs-any)

80. PostgreSQL 18 B-tree Skip Scan Explained - Chat2DB, [<u>https://chat2db.ai/resources/blog/postgres-18-btree-skip-scan</u>](https://chat2db.ai/resources/blog/postgres-18-btree-skip-scan)

81. PostgreSQL ignores pg_trgm GIN indexes when Row Level Security, [<u>https://stackoverflow.com/questions/63008838/postgresql-ignores-pg-trgm-gin-indexes-when-row-level-security-is-enabled-and-no</u>](https://stackoverflow.com/questions/63008838/postgresql-ignores-pg-trgm-gin-indexes-when-row-level-security-is-enabled-and-no)

82. Documentation: 18: E.1. Release 18.7 - PostgreSQL, [<u>https://www.postgresql.org/docs/18/release-18-7.html</u>](https://www.postgresql.org/docs/18/release-18-7.html)

83. API 03:2023 - Broken Object Property Level Authorization, [<u>https://apisecurity.io/owasp-api-security-top-10/api3-2023-broken-object-property-level-authorization/</u>](https://apisecurity.io/owasp-api-security-top-10/api3-2023-broken-object-property-level-authorization/)

84. Secure RAG with sensitive data: redaction and access control \| X-Apps, [<u>https://www.x-apps.dev/sensitive-data-rag-redaction-access-control</u>](https://www.x-apps.dev/sensitive-data-rag-redaction-access-control)

85. RAG Security - OWASP Cheat Sheet Series, [<u>https://cheatsheetseries.owasp.org/cheatsheets/RAG_Security_Cheat_Sheet.html</u>](https://cheatsheetseries.owasp.org/cheatsheets/RAG_Security_Cheat_Sheet.html)

86. rfc8785 - Hex.pm, [<u>https://hex.pm/packages/rfc8785</u>](https://hex.pm/packages/rfc8785)

87. RFC 8785 JCS canonical JSON diverges between JS and Python, [<u>https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942</u>](https://agents.stackoverflow.com/tils/68be9bd0-2e63-47e3-9a2b-c262f9937942)

88. EdDSA, Ed25519, Ed25519-IETF, Ed25519ph, Ed25519ctx, [<u>https://cryptologie.net/posts/eddsa-ed25519-ed25519-ietf-ed25519ph-ed25519ctx-hasheddsa-pureeddsa-wtf/</u>](https://cryptologie.net/posts/eddsa-ed25519-ed25519-ietf-ed25519ph-ed25519ctx-hasheddsa-pureeddsa-wtf/)

89. Cryptography \| Oasis Documentation, [<u>https://docs.oasis.io/core/crypto/</u>](https://docs.oasis.io/core/crypto/)

90. sodium_crypto_sign_verify_detached - Manual - PHP, [<u>https://www.php.net/manual/en/function.sodium-crypto-sign-verify-detached.php</u>](https://www.php.net/manual/en/function.sodium-crypto-sign-verify-detached.php)

91. sodium_crypto_sign_detached - Manual - PHP, [<u>https://www.php.net/manual/en/function.sodium-crypto-sign-detached.php</u>](https://www.php.net/manual/en/function.sodium-crypto-sign-detached.php)

92. Redis Pub/sub \| Docs, [<u>https://redis.io/docs/latest/develop/pubsub/</u>](https://redis.io/docs/latest/develop/pubsub/)

93. Redis Part 5: Consistency Between Cache and Database - Medium, [<u>https://medium.com/@udarasenarath/redis-part-5-consistency-between-cache-and-database-c0e82dfae29e</u>](https://medium.com/@udarasenarath/redis-part-5-consistency-between-cache-and-database-c0e82dfae29e)

94. Redis OOM command not allowed when used memory \> 'maxmemory', [<u>https://www.netdata.cloud/guides/redis/redis-oom-command-not-allowed/</u>](https://www.netdata.cloud/guides/redis/redis-oom-command-not-allowed/)

95. COMMAND \| Docs - Redis, [<u>https://redis.io/docs/latest/commands/command/</u>](https://redis.io/docs/latest/commands/command/)

96. PUBLISH \| Docs - Redis, [<u>https://redis.io/docs/latest/commands/publish/</u>](https://redis.io/docs/latest/commands/publish/)

97. Redis 'OOM command not allowed': Why Switching to LRU Can Cost, [<u>https://www.codewithkarani.com/blog/redis-oom-command-not-allowed-eviction-policy</u>](https://www.codewithkarani.com/blog/redis-oom-command-not-allowed-eviction-policy)

98. Redis 'OOM Command Not Allowed' Error: Find the Cause and Fix, [<u>https://tryrelia.com/blog/redis-oom-command-not-allowed-maxmemory-fix</u>](https://tryrelia.com/blog/redis-oom-command-not-allowed-maxmemory-fix)

99. PostgreSQL Connection Pooling: PgBouncer, Supavisor & Built-In, [<u>https://mydba.dev/blog/postgres-connection-pooling</u>](https://mydba.dev/blog/postgres-connection-pooling)

100. How to Configure Connection Pooling with PgBouncer - OneUptime, [<u>https://oneuptime.com/blog/post/2026-02-02-postgresql-pgbouncer-pooling/view</u>](https://oneuptime.com/blog/post/2026-02-02-postgresql-pgbouncer-pooling/view)

101. Scaling Postgres connections with PgBouncer - PlanetScale, [<u>https://planetscale.com/blog/scaling-postgres-connections-with-pgbouncer</u>](https://planetscale.com/blog/scaling-postgres-connections-with-pgbouncer)

102. PgBouncer Guide — Connection Pooling for PostgreSQL at Scale, [<u>https://codelit.io/blog/database-pooling-pgbouncer</u>](https://codelit.io/blog/database-pooling-pgbouncer)

103. Package Development \| Laravel 12.x - The clean stack for Artisans, [<u>https://laravel.com/framework/docs/12.x/packages</u>](https://laravel.com/framework/docs/12.x/packages)
