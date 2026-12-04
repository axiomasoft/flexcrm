Источники (read-only): `13_Архитектура Tenant-Миграций и RLS FlexCRM.md`, `16_Аудит CI_QA-контура FlexCRM.md`, `17_Архитектурный Аудит Инфраструктуры FlexCRM.md`.  
Стек: **PHP 8.6.0 / Laravel 13.35–13.44 / PostgreSQL 19.0 / PgBouncer 1.26.1** (срез `HEAD 276c957`; репо `axiomasoft/*` приватны — контракты опираются на код среза).

---

## 1. Tenant-миграции, RLS (PG 19), Golden Template & Fleet Waves (Отчёт 13)

### 1.1. DAG-манифест `architecture/manifests/tenant-migrations.json`
- **Схема (`tenant-migrations.schema.json`, JSON Schema 2020-12):** `schema_version: 1`, `target_pg_major: 19`, `tracking_table: {schema: "meta", table: "schema_migrations", owner_role: "tenant_meta_owner"}`, `role_contours`, `phases`, `migrations[]`.
- **Поля записи миграции:** `seq` (int ≥1), `migration_id` (`<cell>:<YYYY_MM_DD_NNNNNN_slug>`), `cell` (`meta|outbox|audit|crm|files|feed|messenger|ai|vertical`), `vertical_slug?` (`vert_*`), `phase`, `path`, `checksum_sha256` (64 hex), `target_schemas[]`, `ddl_phase` (`expand|validate|contract`), `transactional` (bool), `max_lock_timeout_ms` (100..5000, def 2000), `max_statement_timeout_ms` (1000..300000, def 30000), `depends_on[]`.
- **Инвариант «1 схема — 1 клетка-владелец» (`ClusterRoleCatalog::TENANT_ROLE_PREFIXES`, отказ от `'comms' => 'comms_social'`):**
  - `meta` → `tenant_meta` (`meta`); `outbox` → `integration` (`integration`); `audit` → `audit` (`audit`, вынесена из `feed` в `packages/audit`);
  - `crm` → `crm_core` (`crm, org, tasks`); `files` → `files` (`files`); `feed` → `feed` (`feed`); `messenger` → `messenger` (`messenger`, вкл. `msg_erasure_*`); `ai` → `ai_pxm` (`ai_pxm`); `vertical` → `vert_pack` (`vert_*`).
- **4 фазы топологического порядка (42+ базовые + `vert_*`):**
  1. `bootstrap_meta` (`seq: 1`): `packages/kernel/.../2026_01_01_000000_install_meta_schema_migrations.php`.
  2. `kernel_infra` (`seq: 2..3`): `packages/outbox` (`integration`) → `packages/audit` (`audit`).
  3. `core_cells` (`seq: 4..42`): `crm` (21, разведены дубли `000003..000006`) → `files` (7) → `messenger` (5, колонки из бывшей `feed/2026_06_06_000003` слиты в `messenger/2026_06_06_000002`) → `feed` (4) → `ai` (2, без regex `^acc_`).
  4. `vertical_packs` (`seq: 43+`): `modules/*/database/migrations/*` строго в `vert_*`.
- **`ManifestValidator`:** проверяет `seq(dep) < seq(curr)`, `target_schemas ⊆ role_contours[cell].owned_schemas`, 100% биекцию файлов миграций на диске и в манифесте + совпадение SHA-256.

### 1.2. `meta.schema_migrations` и `LaravelTenantMigrationExecutor`
- **DDL (`meta` под `tenant_meta_owner`, 0 прав у `*_runtime`/`*_worker`):** колонки `(seq UNIQUE, migration_id PK, cell_id, phase, ddl_phase, checksum_sha256 char(64), executed_by_role, execution_time_ms, applied_at)` + `ENABLE/FORCE RLS` + 4 покоммандовые политики с InitPlan (`meta.migration_cell`, `flexcrm.migration_down_authorized`) + 1 `FOR ALL TO tenant_meta_maintenance` + `GRANT MAINTAIN` на maintenance.
- **SECURITY DEFINER API (без членства `*_migrator` в `tenant_meta_owner` → V1 PASS, `SET search_path = pg_catalog, meta, pg_temp`):**
  - `meta.list_applied_migrations_v1()` и `meta.record_migration_applied_v1(...)` — проверяют `session_user ~ '_migrator$'` (иначе `42501`), детектят checksum mismatch (`P0002`); `GRANT USAGE/EXECUTE` всем 9 `*_migrator`.
- **3-уровневый запрет `public.migrations` (V3):**
  1. `config/database.php`: `meta.schema_migrations` (5 tenant-клеток), `provisioning.schema_migrations` (`central`).
  2. `KernelServiceProvider`: перехват `CommandStarting` (`migrate*`) вне `central` → `LogicException`.
  3. PG 19: `REVOKE CREATE ON SCHEMA public FROM PUBLIC`.
- **`LaravelTenantMigrationExecutor::executePending(TargetDatabaseSpec, $allowedDdlPhases, ?int $overrideLockTimeoutMs)`:**
  - Допускает БД `^(acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)$` (запрещает `flexcrm_control`).
  - Проверяет SHA-256 на диске и в `meta.schema_migrations`, проверяет `ddlPhase ∈ $allowedDdlPhases` и все `depends_on`.
  - Требует `instanceof FlexTenantMigration`, `$instance->getConnection() === null`, совпадение `cell()`.
  - Открывает соединение под `<cell>_migrator`, оборачивает транзакционные миграции в одну локальную транзакцию с `meta.record_migration_applied_v1()`.

### 1.3. `FlexTenantMigration` и `RlsPolicyBuilder` (`packages/kernel`)
- **`FlexTenantMigration` (sealed template-method):**
  - `final getConnection(): ?string { return null; }` (убивает 17 файлов с хардкодом `$connection`).
  - `final up()` / `final down()` делегируют в `runInGuardedRoleSession()` → `migrateUp(SafeMigrationConnection $db)` / `migrateDown(...)`.
  - В `down()` обязательный 4-факторный `MigrationDownGuard::assertAuthorized()`.
  - В транзакционном режиме: `SET LOCAL ROLE "<owner>"`, `SET LOCAL lock_timeout` (`clamp(100..5000ms)`), `SET LOCAL statement_timeout` (`clamp(1000..300000ms)`), `SET LOCAL search_path = pg_catalog, <owned_schemas>, pg_temp`. В нетранзакционном: `SET` + обязательный `finally { RESET ... }`.
  - `DB::listen` перехватывает любые прямые `DB::*` / `Schema::*` в обход `SafeMigrationConnection`.
- **`SafeMigrationConnection`:** перед каждым DDL проверяет `current_user === expectedOwnerRole`; в фазе `Expand` блокирует `DROP COLUMN|TABLE`, `ALTER COLUMN ... TYPE`, `RENAME`; предоставляет `createIndexConcurrentlyIdempotent()` (проверяет `pg_index.indisvalid`, при `false` делает `DROP INDEX CONCURRENTLY` и перестраивает).
- **`RlsPolicyBuilder` (PG 19 InitPlan 4-policy RLS):**
  - Режимы: `companyScoped()`, `accountScoped()`, `workerLeaseScoped(accountCol, accountGuc, ?leaseGuc)`, `appendOnlyWorm()`, `readOnlyForRuntime()`, `asLeafPartition()`, `forRuntimeRoles()` (запрещает `public`, `*_owner`, `*_migrator`, `*_maintenance`), `withMaintenanceRole('<prefix>_maintenance')` (автовыводит `<prefix>_runtime`, `<prefix>_worker`).
  - Предикат InitPlan (1 вычисление на запрос + защита от `''` → `22P02`): `("col" = (SELECT NULLIF(current_setting('guc', true), '')::uuid))`.
  - `apply()` генерирует: `ENABLE + FORCE RLS`, `REVOKE ALL FROM PUBLIC`, `GRANT MAINTAIN TO <maint>`, `REVOKE TRUNCATE` (для `asLeafPartition()` — `REVOKE ALL` у runtime/worker; для WORM — только `SELECT, INSERT`), ровно **4 покоммандовые политики** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING + WITH CHECK`, `FOR DELETE USING`; для WORM/RO запрещённые ветки = `false`) + **1 `FOR ALL TO <maint> USING (true) WITH CHECK (true)`**.
  - Инварианты PG 19: ведущая колонка RLS-фильтра в B-Tree индексе; все `VIEW` обязаны иметь `WITH (security_invoker = true)`; 0 `TO PUBLIC` (`polroles = '{0}'`); 0 `btree_gist` на `inet/cidr`.

### 1.4. `AuditSchema` V1 Fix (`SECURITY DEFINER` + `MAINTAIN`)
- **Проблема HEAD:** `AuditSchema.php:18-23,227-229` требовал членства `*_migrator ∈ *_maintenance` и отдавал владение `audit.sys_audit_log` роли `*_maintenance`, ломая V1 (ровно 1 членство `*_migrator ∈ *_owner`) и WORM.
- **Решение (`seq = 3`, схема `audit`, владелец `audit_owner`):**
  1. `audit.sys_audit_log` (`PARTITION BY RANGE (recorded_at)`, PK `(recorded_at, id)` с `uuidv7()`), владелец `audit_owner`. `GRANT SELECT, INSERT` → `audit_runtime, audit_worker`; `GRANT MAINTAIN` → `audit_maintenance` (`VACUUM/ANALYZE/REINDEX/REPACK (CONCURRENTLY)` без владения).
  2. WORM-триггер `trg_sys_audit_log_worm` (`BEFORE UPDATE OR DELETE FOR EACH ROW`, автоматически наследуется дочерними партициями в PG 19) → `SECURITY DEFINER audit.prevent_worm_mutation_v1()` (`ERRCODE = '55000'`).
  3. **`audit.ensure_partition_v1(date)`** (`SECURITY DEFINER`, `GRANT EXECUTE` → `audit_maintenance, audit_migrator`): `CREATE TABLE (LIKE ...)` + `CHECK` на границы месяца + `ENABLE/FORCE RLS` + `REVOKE ALL FROM PUBLIC, runtime, worker` + `GRANT MAINTAIN` + 5 политик V5 на листовой партиции → `ATTACH PARTITION` (только `SHARE UPDATE EXCLUSIVE` на родителе!) → `DROP CONSTRAINT` временного `CHECK`.
  4. **`audit.assert_partition_detachable_v1(part_name, pitr_window DEFAULT '35 days')`** (`SECURITY DEFINER`): проверяет S12 — `upper_bound < clock_timestamp() - pitr_window`, `public.tenant_binding.legal_hold_active = false`, отсутствие активных `audit.legal_holds` (иначе `55000`).
  5. Отсоединение выполняется вне транзакции (т.к. `DETACH CONCURRENTLY` запрещён в транзакции / PL/pgSQL — `SQLSTATE 25001`) через `PartitionLifecycleManager` под `audit_migrator → SET ROLE audit_owner`.

### 1.5. Исправления 48 миграций, `public.tenant_binding` и полный `RoleMatrixVerifier`
- Закрыты все 15 классов дефектов `HEAD 276c957`: 17 `$connection` + 2 `^acc_` в `apps/ai` + 4 дубля в `crm` + переплетение `feed↔messenger↔audit` + 5 `FOR ALL` таблиц (`crm_quote_snapshots`, `crm_marketing_*`) + 8 таблиц без `UPDATE/DELETE` (`msg_erasure_*`, `webhook_*`, `doc_templates*`) + 13 миграций без `MigrationDownGuard`/`SET LOCAL ROLE` + 21 незадекларированная таблица + `meta.schema_migrations` + 5 GUC (`comms.erasure_job`, `comms.erasure_lease`, `flexcrm.active_role_slug`, `meta.migration_cell`, `flexcrm.migration_down_authorized`) + 7 central-миграций в `FlexControlMigration` (`cp_owner`, `provisioning.schema_migrations`).
- **`public.tenant_binding` (singleton `binding_id = 1`):** `plane_kind IN ('tenant_template', 'tenant_data')`, `resource_ref` строго `^template:template_flexcrm_v[0-9]+$` или `^account:<uuid>$` (единый формат вместо `pg:<uuid>` в `tools/bin/db:62`), `template_version`, `schema_digest char(64)`, `legal_hold_active`.
- **`RoleMatrixVerifier` (0 `LIMIT 1`):** полный SQL-скан 100% пользовательских схем и отношений (`r, p, v, m, f`) × всех ролей `_(owner|migrator|maintenance|runtime|worker)$` — ловит `rolsuper/rolbypassrls/rolcreaterole/rolcreatedb`, `CREATE` на схеме или `TRUNCATE/TRIGGER/MAINTAIN` у runtime/worker, доступ runtime к `meta`, прямые DML-гранты на `relispartition = true`, `UPDATE/DELETE` на `audit.sys_audit_log` и `VIEW` без `security_invoker=true`.

### 1.6. `BuildTemplateCommand`, `SchemaDigest` и Zero-Downtime Fleet Waves
- **`apps/central/config/provisioning.php`:** `provisioning.template.{prefix, host, port, admin_connection, clone_strategy ('WAL_LOG'), precreate_partitions_months (3), ed25519_private_key_b64, ed25519_public_key_b64}`. Удалён хардкод `port === 5432` (работают 55432 и 5432).
- **Конвейер `flexcrm:template:build {version}` (9 шагов, откат `DROP DATABASE` при ошибке):**
  1. `CREATE DATABASE template_flexcrm_vN TEMPLATE template0 ENCODING 'UTF8' STRATEGY WAL_LOG` (вне транзакции).
  2. `GrantsApplier::bootstrapDatabaseHygieneAndExtensions()` (`REVOKE CREATE ON public`, расширения, `public.tenant_binding`).
  3. `LaravelTenantMigrationExecutor::executePending()` (все 4 фазы, включая **пустые схемы `vert_*`** — биллинг включает слоты без DDL в рантайме).
  4. `PartitionLifecycleManager::ensureFuturePartitions(+3 мес)` для всех 5 партиционированных таблиц (`crm.crm_timeline_entries`, `audit.sys_audit_log`, `integration.events`, `integration.deliveries`, `ai_pxm.cllm_metering_records`).
  5. `GrantsApplier::applyCanonicalGrants()` (`ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner`).
  6. `CatalogVerifier::verifyAllOrFail()` (V1–V8) + `RoleMatrixVerifier::verifyFullCatalogOrFail()`.
  7. **`SchemaDigestCalculator::computeAndSign()`:** интроспекция живого `pg_catalog` (`pg_namespace`, `pg_class`, `pg_attribute`, `pg_index`, `pg_constraint`, `pg_policy`, `pg_proc`, `pg_auth_members`) → канонический JSON → SHA-256 + подпись **Ed25519** → запись в `public.tenant_binding` (`template:template_flexcrm_vN`).
  8. `pg_terminate_backend` + `ALTER DATABASE ... WITH IS_TEMPLATE = true ALLOW_CONNECTIONS = false`.
  9. Регистрация `READY` в `flexcrm_control.provisioning.golden_templates`.
- **Пост-клон `acc_<hex>`:** `CREATE DATABASE ... TEMPLATE` не копирует DB-level `GRANT CONNECT` — сервис провижининга сразу выполняет `REVOKE ALL ON DATABASE ... FROM PUBLIC`, выдаёт `GRANT CONNECT` рабочим ролям, пишет `account:<uuid>` в `public.tenant_binding` и сверяет `SchemaDigest`.
- **Fleet Waves (Expand → Validate → Contract):**
  - 4 канареечные волны: **W1** (1%, c=4) → **W2** (+9%, c=16) → **W3** (+40%, c=32) → **W4** (+50%, c=48); расчётное чистое время метаданного Expand (`T_tx = 180 мс`): **5.6 с** на 1 000 БД, **55.9 с** на 10 000 БД; между волнами 5-мин bake window.
  - Pre-flight сверка `SchemaDigest == v(N-1)`, троттлинг по WAL lag `< 64 МБ`, claim через `FOR UPDATE SKIP LOCKED`, post-flight сверка `SchemaDigest == signed vN`.
  - При `SQLSTATE 55P03` / `40P01`: немедленный rollback, до 5 ретраев с backoff `500ms * 2^attempt + jitter(50..300ms)` и ступенчатым `lock_timeout` `1000..2000ms`; далее `DEFERRED_LOCK_CONTENTION` с логом `pg_blocking_pids()`.
  - **Circuit Breaker:** W1 — стоп при **1-й ошибке**; W2–W4 — стоп при `error_rate > 1.0%`.
- **`PartitionLifecycleManager::detachExpiredPartitions()`:** в autocommit под `SET ROLE <owner>` (`lock_timeout=2000ms`, `statement_timeout=120000ms`, `finally { RESET }`) сначала доводит `inhdetachpending = true` через `DETACH PARTITION ... FINALIZE`, затем проверяет `assert_partition_detachable_v1()` (S12) и запускает `DETACH PARTITION ... CONCURRENTLY`.

---

## 2. Трёхуровневый анти-деградационный CI/QA-контур (Отчёт 16)

### 2.1. Покрытие 300/300 тестов (0 дублей, 0 SQLite, 0 `markTestSkipped`) и 3 уровня
- **Проблема HEAD:** `gate` запускал 52/300 файлов (17.33%), 248 (82.67%) в слепой зоне; 15 тестов шасси гонялись ×6; 10 тестов на SQLite; сессионный `pg_advisory_lock(..., 0)` в `GuardedPostgresProvisioner`; `markTestSkipped` нарушал S18.
- **Структура корневого `phpunit.xml` (удалены все 6 `apps/*/phpunit-unit.xml`):**
  - 8 непересекающихся prod/QA сьютов: `unit-packages` (43), `unit-modules` ($M_u$), `unit-apps` (8), `unit-tools` (5), `integration-packages` (13), `integration-modules` ($169 - M_u$), `feature-apps` (61), `integration-tools` (1) = **300/300** + `nightly-stress` (`tests/Nightly`).
  - Жёсткие флаги: `failOnEmptyTestSuite="true"`, `failOnSkipped="true"`, `failOnIncomplete="true"`, `failOnRisky="true"`, `failOnWarning/Notice/Deprecation/PhpunitDeprecation="true"`, `enforceTimeLimit="true"` (2s/15s/60s), логирование `junit.xml` + `otr.xml`.
  - **`OrphanedTestFileCheck` (шаг 02):** проверяет биекцию всех `*Test.php` и сьютов `phpunit.xml` и блокирует любые локальные `phpunit*.xml*`.
- **Параллельный PG 19 без `pg_advisory_lock`:**
  - `tools/bin/db prepare-template` до старта ParaTest: собирает `template_flexcrm_<hash>` под `flexcrm_migrator`, создаёт непривилегированную `flexcrm_app` (`NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS`, DML без `TRUNCATE`), прогоняет `VACUUM FREEZE ANALYZE` + `CatalogVerifier V1–V8`, чистит брошенные `flexcrm_w_%` (>30 мин), закрывает коннекты (`pg_terminate_backend`) и ставит `IS_TEMPLATE true ALLOW_CONNECTIONS false`.
  - Каждый воркер ParaTest по `TEST_TOKEN` в autocommit клонирует `CREATE DATABASE flexcrm_w_<token>_<slot> TEMPLATE template_flexcrm_<hash> STRATEGY = WAL_LOG`, отдаёт приложению DSN под `flexcrm_app` и регистрирует `DROP DATABASE IF EXISTS ... WITH (FORCE)` (на тестовом кластере `max_prepared_transactions = 0`).
  - 10 SQLite-тестов и `TenantTxIsolationOrderLivePgTest` переведены на PG 19 под `#[RequiresLiveResource(LiveResource::Postgres19)]` → при недоступности `LiveResourceUnavailableDefectException` (0 skip).
  - Субъект провижининга в `tools/bin/db:62` выровнен на `account:<uuid>` (`AccountSubjectRef`) под `ProvisionSimVerifier.php:74`.
- **14 шагов `tools/bin/gate` по 3 уровням:**
  - **Tier 1 `pr-fast` (<120 с):** шаги `01` `runtime-preflight` (PHP ≥8.6, 0 rogue vendors) → `02` `orphan-tests-guard` → `03` `workspace-check` → `04` `prod-doctor` → `05` `composer-deps` (ShipMonk 1.8.4) → `06` `deptrac-arch` → `07` `phpstan-and-facts` → `08` `contract-parity` (`oasdiff breaking` + Opis JSON Schema 2.6 + MCP 2026-03-26 W9) → `09` `unit-tests-100pct` (0 DB/Net, sinkhole `TestEnvironment`) → `10` `impact-smoke` (`tools/bin/impact` по `CallEdge` + `modules.json`).
  - **Tier 2 `full` (<5 мин):** шаги `01–09` + `11` `db-template-and-rls` (`prepare-template` + `verify-catalog` V1–V8 + `provision-sim`) → `12` `live-tests-100pct` (все 300/300 файлов кумулятивно) → `13` `evidence-attest` (`capabilities.lock.json` + DSSE Ed25519 receipt).
  - **Tier 3 `nightly` (≤20 мин):** всё из `full` + шаг `14` `nightly-qualification` (20-conn PG 19 concurrency stress, Fault Matrix F01–F15, KnowKit backpressure, MCP Indirect Prompt Injection Red-Team, `oci-verify`).

### 2.2. PHPStan 2.3.7 Level 8/9 + 10 новых правил (0-baseline)
- **4 этапа миграции Level 5 → 8/9:**
  1. Включить `tests/` в `paths`, подключить `phpstan/phpstan-phpunit ^2.0.13`, `larastan/larastan ^3.13` (`checkOctaneCompatibility: true`, `checkModelProperties: true`, `noEnvCallsOutsideOfConfig: true`) и все 10 правил с **0-baseline**.
  2. `L5 → L6`: автоматизация тайпхинтов через `rector/rector ^2.8` (PHP 8.6) + закрытие iterable/DTO.
  3. `L6 → L7`: подключение `phpstan/phpstan-strict-rules ^2.0.12` (`booleansInConditions`, `closureUsesThis`, запрет `==`).
  4. `L7 → L8` по всему монорепо (`reportUnmatchedIgnoredErrors: true`) + **Level 9** на `packages/*` и слои `Domain`/`Contracts`.
- **10 кастомных правил (`tools/phpstan/Rules/*`, все с `RuleErrorBuilder->identifier(...)`, 0-baseline):**
  1. `NoControllerInInfrastructureRule` (`flexcrm.arch.noControllerInInfra`): запрет `Controller|Route|Request|McpToolContributor` в `*\Infrastructure\*`.
  2. `NoRawProblemExceptionRule` (`flexcrm.arch.noRawProblemException`): все `*Problem` обязаны наследовать `DomainProblem`.
  3. `NoHardcodedRoleSlugRule` (`flexcrm.arch.noHardcodedRoleSlug`): бан `'company_owner'`, `'company_admin'`, `'super_admin'`, `'account_owner'` вне `#[RoleBootstrapSeeder]`.
  4. `NoHardcodedEntityTypeListRule` (`flexcrm.arch.noHardcodedEntityTypes`): бан литеральных массивов/`match` из ≥2 слагов сущностей вне `EntityTypeContributor`.
  5. `NoFloatInMoneyOrSchemaRule` (`flexcrm.arch.noFloatInMoneyOrSchema`): бан `float` (native/PHPDoc, рекурсивно через `TypeTraverser`) в DTO денег/квот/тарифов/схем.
  6. `NoDirectSplAutoloadRule` (`flexcrm.arch.noDirectSplAutoload`): бан `spl_autoload_(un)register`.
  7. `NoGlobalNamespaceClassRule` (`flexcrm.arch.noGlobalNamespaceClass`): бан неанонимных классов без namespace (миграции — анонимные классы).
  8. `NoS17BusinessLiteralsInPackagesRule` (`flexcrm.arch.noS17InPackages`): бан бизнес-префиксов (`crm_`, `msg_`, `feed_`, `deal`, `hotel`, `clinic`, `construction`, `FlexCrm\Modules\`, `FlexCrm\Verticals\`) в `packages/*`.
  9. `RequireAppSeatOnVerticalEntrypointRule` (`flexcrm.arch.verticalRequiresAppSeat`): обязательный `#[RequiresAppSeat]` на контроллерах/Wire/MCP в `FlexCrm\Verticals\*`.
  10. `BanMarkTestSkippedAndSqliteRule` (`flexcrm.qa.noSkipOrSqlite`): бан `markTestSkipped()`, `markTestIncomplete()` и `'sqlite'|':memory:'|'pdo_sqlite'` в `tests/`.

### 2.3. Ремонт всех 9 AST-коллекторов, `ExportAstFactsRule` и `PgTableReferenceScanner`
- Все 9 коллекторов переведены на PHPStan 2.3 `Scope&DependencyTracker` (`trackFileDependency` на JSON/YAML манифесты) + `ManifestsResultCacheMetaExtension`:
  1. **`CallEdgeCollector`:** удаление regex `~/modules/(?:[^/]+)/([^/]+)/~` → `ManifestPathResolver` по longest-prefix из `modules.json` (после нормализации 4 плоских модулей); незарегистрированный путь → `unregistered_module_path`.
  2. **`SqlTableAccessCollector`** *(бывш. `EloquentTableAccessCollector`)*: перехватывает `Model::$table`, `DB::table/from`, `Builder::join*`, `DB::select/selectOne/scalar/cursor/insert/update/delete/statement/unprepared/raw`, `ConnectionInterface::*`, `PDO::prepare/query/exec`; резолвит через `Type::getConstantStrings()` + `InterpolatedString`/`Concat` → `PgTableReferenceScanner::scan()`; неразрешимый SQL → fail-closed `dynamic_sql_unverifiable: true`.
  3. **`RlsMigrationCollector`:** сканирует `database/migrations/*` и `*Schema` / `SchemaInstallerInterface` (вкл. `AuditSchema::install()`); парсит `String_`, `InterpolatedString`, циклы `foreach`; фиксирует как включение (`ENABLE_RLS`, `FORCE_RLS`, `CREATE_POLICY`), так и ослабление (`DISABLE_RLS`, `NO_FORCE_RLS`, `DROP_POLICY`, `BYPASSRLS`).
  4. **`McpToolBindingCollector`:** собирает `#[ExposeMcp]`, `McpToolContributor`, `OperationDefinition`; JCS SHA-256 `contract_hash` по дереву DTO, 1:1 сверка W9 с `mcp-tools.json`, JSON Schema 2020-12 и annotations (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`).
  5. **`TariffGateCollector`:** `#[RequiresTariffFeature]`, `#[RequiresQuota]` (4 класса квот), `#[RequiresAppSeat(slot: ...)]`.
  6. **`AzGuardPermissionCollector`:** `#[RequiresPermission]` и вызовы AzGuard против `contracts/<cell>/permissions.json`.
  7. **`CapabilityUseCollector`:** `#[ProvidesCapability('id')]` (prod) + `#[CoversCapability('id', mode: EvidenceMode::*)]` (`tests/`).
  8. **`ContainerPortBindingCollector`:** биндинг порта модуля $M$ строго внутри $M$; проверка отсутствия мутабельного request-state в `singleton()`.
  9. **`WireHandlerBindingCollector`:** маршрутизация и идемпотентность подписчиков относительно `contracts/<cell>/asyncapi.yaml`.
- **`ExportAstFactsRule`:**
  - Исправлен `ownsPrefix` → `ownsTableStrict`: точное совпадение по `owned_tables` либо `$table === $p || str_starts_with($table, $p . '_')` (чинит ложное срабатывание `"sys_saved_view"`).
  - Инициализирует все 6 клеток из `cells.json` (вкл. `messenger.json`, `feed.json`).
  - Защита от PHPStan Issue #15659 (частичный анализ директории): запись на диск разрешена только при `FLEX_EXPORT_AST_FACTS=1`, `!$node->isOnlyFilesAnalysis()` и полноте маркеров всех 6 клеток.
- **`PgTableReferenceScanner` (`packages/kernel`, чистый PHP 8.6 без C-ext `libpg_query`):** однопроходный лексер — отсекает `--`, вложенные `/* /* */ */`, `'...'` (`''`, `E'\\'`), `$$...$$`/`$tag$...$tag$`; pre-pass вычитает имена CTE (отличая `WITH RECURSIVE` от `WITH CHECK`/`WITH TIME ZONE`/`WITH ORDINALITY`), но сканирует тела CTE (вкл. пишущие `WITH ... AS (DELETE FROM ...)`); стек скобок подавляет ложные `FROM` в `EXTRACT/TRIM/SUBSTRING/OVERLAY/POSITION/IS [NOT] DISTINCT FROM`; фильтрует встроенные SRF (`unnest`, `generate_series`, `jsonb_*`) и системные схемы; классифицирует `WRITE` (`INSERT/UPDATE/DELETE/MERGE/COPY`, отличая `FOR UPDATE` / `ON UPDATE`), `DDL` (`CREATE/ALTER/DROP/LOCK/TRUNCATE`), `READ` (`FROM` со списками через запятую, `JOIN`, `USING`, `REFERENCES`).

### 2.4. Deptrac 3.0, `tools/composer.json`, ремонт 3 гейтов и аттестация `evidence_tier`
- **Автономный `tools/composer.json` + `tools/composer.lock` (`config.platform.php = "8.6.0"`, `allow-plugins: false`):** удаляется `packages/kernel/vendor/`, `Makefile` и `compose.scenarios.yaml` переводятся на `php8.6` и `tools/vendor/bin/*`. Пакеты: `phpstan/phpstan 2.3.7`, `larastan ^3.13`, `deptrac ^3.0`, `shipmonk/composer-dependency-analyser ^1.8.4`, `rector ^2.8`, `nikic/php-parser ^5.9`, `opis/json-schema ^2.6`, `phpunit ^13.4.8` + `paratest ^7.30.0` (или переходная пара `12.5.11` + `7.17.0`).
- **Deptrac 3.0 (`tools/deptrac/layers.yaml`, флаги `--report-uncovered --fail-on-uncovered`):**
  - 4 плоских модуля переносятся в `modules/<cell>/<Module>/{src,tests}`; прямая связь `apps/feed → modules/messenger` переводится на `FlexCrm\Contracts\Messenger\*` + `packages/wire`, удаляется хак `CellAssertions.php:51-55`.
  - Покрывает 16 слоёв: `SharedContracts`, `ChassisKernel`, `ChassisRuntimeWireOutbox`, `ChassisTesting`, `AxiomaSdk`, `Module{Contracts,Domain,Application,Infrastructure,Presentation}`, `Vertical{Contracts,Domain,Application,Infrastructure,Presentation}`, `AppCompositionRoot`, `FrameworkAndVendor` + автогенератор межмодульной/межклеточной изоляции из `modules.json`.
- **Ремонт 3 упавших гейтов HEAD:**
  1. `workspace facts-check`: детерминированная JCS-генерация всех 6 `ast-facts/*.json` (`facts-sync`) + сверка SHA-256 через буфер `.build/ast-facts-verify/`.
  2. `workspace check`: вместо `service_provider_max_loc: 80` (ломал 87-строчный `TenantRuntimeServiceProvider`) — AST-метрики: `CC <= 3` на метод, 0 БД/сети/`env()` в `register()`, ≤60 императивных инструкций, потолок 160 LOC.
  3. `prod-doctor`: поиск `legacy MinIO image` ограничен прод-путями (`apps/`, `deploy/`, `docker/`, `compose.prod.yaml`, `.github/workflows/`, исключены `tools/bin/*`); вместо `pm.max_requests = 1` — проверка PHP ≥8.6, `session.upload_progress.enabled = 0`, диапазон `pm.max_requests` и `ConnectionHygieneMiddleware`.
- **Авто-аттестация `evidence_tier` (Ранг 1→5) и 4 Contract Compliance Suites (`packages/testing/src/Compliance/`):**
  - `EvidenceAttestor` (шаг 13) компилирует `capabilities.lock.json` из артефактов CI: **1** (`declared_in_catalog`: schema valid) → **2** (`contract_locked`: `contracts-verify` + `contract_hash`) → **3** (`bound_live`: `#[ProvidesCapability]` + порт/Wire/MCP + 0 достижимых `NotImplementedProblem`) → **4** (`tested_with_double`: passed в `otr.xml`, 0 skip, `#[CoversCapability(ContractDouble)]`) → **5** (`verified_in_live_env`: passed `#[CoversCapability(LiveEnv)]` на PG 19 + V1–V8 PASS + Redis 7 + S3).
  - Выходная квитанция: **in-toto Statement v1**, каноникализация **RFC 8785 (JCS)** → **DSSE v1.0 PAE** → `sodium_crypto_sign_detached` (**Ed25519**) → `release-receipt.dsse.json`.
  - **4 сьюта:** `ModuleComplianceSuite` (12 модулей), `VerticalComplianceSuite` (наследует `ModuleComplianceSuite`, сценарий 100 базовых + 10 construction / 2 accounting / 15 hotels, `AppSeatQuotaExceededProblem`, Ed25519-снапшот тарифа, отключение `ExtensionRef`), `McpOperationParityTest` (6 клеток, MCP 2026-03-26, `structuredContent` + `TextContent` + `isError: true`), `FlsAntiOracleTestCase` (6 анти-оракульных векторов: Projection, Filter, Sort, Aggregate/Search, Write/Constraint 403 без утечки `23505`/`23503`, AI/RAG Context).
  - Внедрение разбито на **6 атомарных PR** (PR1 тулчейн/3 гейта → PR2 плоские модули/Deptrac → PR3 9 коллекторов/SQL-сканер/V1–V8 → PR4 300/300 тестов/PG template → PR5 10 правил/PHPStan L8/9 → PR6 Compliance Suites/DSSE).

---

## 3. Production Runtime, Docker Supply-Chain, PgBouncer 1.26.1 & 152-ФЗ OTel (Отчёт 17)

### 3.1. PHP 8.6 FPM (`pm.max_requests = 950..1050`) + 6 инвариантов гигиены под `axiomasoft/tenant` v1
- **Обоснование отказа от `pm.max_requests = 1`:** в PHP-FPM (`fpm_main.c` / `main.c`) `php_request_shutdown()` после каждого запроса полностью уничтожает `$GLOBALS`, `CE_STATIC_MEMBERS`, контейнер Laravel, `SafeTenantRuntime` и ZendMM-кучу (`shutdown_memory_manager()`). Респаун на каждом запросе (временный workaround для старых PHP под CVE-2026-109619) режет потолок 8-ядерного узла с **~940 RPS до ~491 RPS** (−47.8%; переход даёт **+91.6% RPS** и в 1000× меньше `fork()`).
- **Пулы FPM (`zz-flexcrm-prod.conf`):**
  - `pm = static`: `central-http` (16 / 1024M), `crm-http` (40 / 2176M), `files-http` (24 / 1408M), `messenger-http` (32 / 1792M).
  - `pm = dynamic`: `feed-http`, `ai-http` (`max_children=20, start=6, min=4, max=10` / 1152M).
  - Джиттер в `entrypoint-prod.sh`: `FPM_MAX_REQUESTS=$((950 + RANDOM % 101))` (`950..1050`); `process_control_timeout = 25s`, `request_terminate_timeout = 30s`, `request_slowlog_timeout = 5s`.
  - Circuit breaker `ReverbRealtimePublisher` перенесён в **APCu SHM** (`SystemSharedState`, доступ к `apcu_*` в доменном коде запрещён PHPStan).
  - `TestGuardConfig` и `LaravelDestructiveGuard` отключены в `apps/*/bootstrap/app.php` при `APP_ENV === 'production'`.
  - `JcsCanonicalizer` переписан без `ini_set('serialize_precision', ...)` (зафиксировано `php_admin_value[serialize_precision] = -1`).
- **6 ключевых инвариантов гигиены (закрывают все 10 физических векторов утечки уровня ОС-процесса в PHP-FPM):**
  1. **`PDO::ATTR_PERSISTENT => false`** + Redis `persistent => false` (с префиксом `acc:{account_id}:`) во всех 6 клетках.
  2. **Неизменяемые `php_admin_value`/`php_admin_flag`:** `session.upload_progress.enabled=off`, `fatal_error_backtraces=0` (митигация CVE-2026-109618/109619), `memory_limit=256M` (+ потолок тела **8 MiB** на Edge Proxy), `opcache.validate_timestamps=0`, `opcache.protect_memory=1`, `zend.exception_ignore_args=On`, `LC_ALL=C.UTF-8`.
  3. **Запрет мутаций процесса (`disable_functions` + PHPStan):** `ini_set,ini_alter,putenv,apache_setenv,register_tick_function,dl,exec,passthru,shell_exec,system,popen,proc_open,pcntl_exec` (защита от `php.bugs #25926` JIT UAF и мутации `environ`/локали).
  4. **`ConnectionHygiene::assertIdle($app)`:** проверяет отсутствие активного фрейма `SafeTenantRuntime` и открытых транзакций (`transactionLevel() > 0` или `$pdo->inTransaction()`), иначе `RuntimePoisonedException`.
  5. **`ConnectionHygiene::resetAll($app)`:** `forgetScopedInstances()`, принудительный `rollBack(0)` + `DB::purge($name)`, дренаж `while (openssl_error_string() !== false) {}`, рекурсивная зачистка per-request `/tmp/req_<128bit_hex>` (0700), проверка `getcwd()` и `umask()`.
  6. **Контролируемый `exit(75)` (`EX_TEMPFAIL`) после `fastcgi_finish_request()`** в `finalizeRequestOrExit75()` исключительно при `RuntimePoisonedException` / ошибке очистки (клиент не получает `502 Bad Gateway`, FPM-мастер заменяет воркер).

### 3.2. `compose.prod.yaml`: 6 `<cell>-scheduler`, воркеры, Edge Proxy и 4-контурная сеть
- **Принцип 1 процесс = 1 контейнер**, 100% сервисов с `read_only: true`, `cap_drop: [ALL]`, `no-new-privileges:true`, `pids_limit: 256`, `deploy.resources.limits`, `healthcheck:` (Liveness ≠ Readiness).
- **6 отказоустойчивых планировщиков `<cell>-scheduler` (`php artisan schedule:work`):**
  - Восстанавливают все 9 регламентов (`outbox:reconcile`, `audit:partitions:ensure`, `audit:merkle:seal`, `files:gc:sweep`, `notifications:consume`, `comms:intents:reconcile`, `comms:webhooks:*`, `comms:erasure:advance`, `social:events:consume`; потоковые `FencedConsumer` выносятся в отдельные воркеры либо 50s-батчи с `withoutOverlapping(2)`).
  - В `packages/runtime` включается Laravel 13.35+ **`Schedule::alwaysOnOneServer()`** + **`Schedule::useCache('redis_locks')`**, при этом дефолтный `CACHE_STORE=redis` (куда пишет `schedule:interrupt`), а все `Schedule::call` обязаны иметь `->name('...')` (проверяется в CI через `schedule:list --json`).
- **Разделение очередей:** `6x <cell>-worker-fast` (`acl,wire-intents,outbox,notifications`, `--timeout=25`, `stop_grace_period: 35s`) и `files-worker-heavy` / `ai-worker-heavy` (`--timeout=120`, `stop_grace_period: 135s`).
- **Пробы:** HTTP liveness `php-fpm-healthcheck` (`/fpm-ping`), readiness через `edge-proxy` `GET /ready` (`/tmp/draining` + PgBouncer + Redis, кэш APCu 2 с); воркеры/планировщики — `ProgressHeartbeat` (`/tmp/heartbeat.<role>.json` раз в 10 с) + `artisan runtime:progress-check <role> --max-age=45|75|150`; Reverb — `/up` + контроль расхождения каналов `/apps/{appId}/channels`.
- **`agent-hub` (Rust + `bwrap`):** сохраняет `cap_drop: [ALL]` (0 ambient caps, иначе `bwrap` падает), получает узкий `seccomp:./docker/seccomp/agent-hub-bwrap.json` (unprivileged userns) и `BWRAP_BIND_EXISTING_PROC=true` (`--bind /proc /proc`).
- **Edge Proxy (Caddy 2.9+ с `caddy-ratelimit`; либо Envoy 1.36+ для multi-node; Nginx ≤1.29 запрещён из-за 5 RCE вкл. CVE-2026-123007):**
  - TLS 1.3, прямой FastCGI на `<cell>-http:9000` (без Nginx внутри PHP-контейнеров), жёсткий `404` RFC 9457 на `/internal/*`, `/fpm-status*`, `/fpm-ping*`, `/metrics*`.
  - Rate-limit: `auth` 20 req/min, `api`/`mcp` 600 req/min; лимиты тела: JSON API `8MB`, `/mcp` `4MB`, TUS `/api/v1/files/tus/*` `10GB` потоково (`flush_interval -1`).
  - L7 sticky routing (HRW consistent hash): `/collab/docs/*` → `vaulter-collab-hub:1234` по `query docId` / `X-Document-Id`; `/collab/sheets/*` → `vaulter-sheets-realtime:3000` по `unitId` / `X-Unit-Id`. Все ошибки шлюза — RFC 9457 `application/problem+json`.
- **4-контурная Zero-Trust сеть и развод `messenger`/`feed`:**
  1. `net-edge` (`internal: false`): только `edge-proxy`.
  2. `net-mesh` (`internal: true`, 0 прямого доступа к БД без `net-data`): `6x <cell>-http`, `reverb`, `vaulter-collab-hub`, `vaulter-sheets-*`, `agent-hub`, `knowkit-docling`, `otel-collector`.
  3. `net-data` (`internal: true`, 0 выхода в интернет): `schedulers`, `workers`, `pgbouncer`, `postgres:19.0`, `redis:7.4`, `clamav:1.5.5` (плюс `http`/collab на порт `pgbouncer:6432`).
  4. `net-egress` (`internal: false`): только `proxyma` (L7 allowlist proxy `:3128` для `agent-hub` и webhook-воркеров) и `clamav-freshclam`.
  - Физически разведены секреты и роли: `/run/secrets/messenger` (`messenger_app`) ≠ `/run/secrets/feed` (`feed_app`).

### 3.3. Dockerfile (`cell-slim` vs `cell-files-heavy`) и Supply-Chain (SHA-256 + Cosign)
- **Multi-stage граф (`docker/app.Dockerfile`, 7 стадий):** `base-php` → `artifact-fetcher` → `frontend-builder` (Node 26.13.1 не попадает в prod) / `composer-prod` (`--no-dev --classmap-authoritative`, 0 `tools/`/`phpunit`) → **`cell-slim`** (~515 МБ, −77% от ~2.26 ГБ; 19 из 20 PHP-сервисов) → **`cell-files-heavy`** (~1.31 ГБ; **единственно `files-worker-heavy`**) + `dev-tools`.
- **Изоляция и чистота:**
  - Позитивный `ALLOWED_MODULES` вместо инвертированного `find ! -name` (`messenger` и `feed` не пересекаются); `curl` удаляется из финального `cell-slim`; `UID/GID 10001:10001`; `STOPSIGNAL SIGQUIT` для FPM (`SIGTERM` для CLI heavy).
  - В `cell-files-heavy` удалён дубль `apt libreoffice-*-nogui`: ставится ровно **1 копия** `/opt/libreoffice26.2/program/soffice` из `.deb` + `/usr/local/bin/typst` (`0.13.1`, не уязвим к wasmi UAF 0.14.0–0.14.1) + запуск с `-env:UserInstallation=file:///tmp/lo_${JOB_UUID}` под `read_only: true`.
- **Верифицированные SHA-256 (`docker/artifacts.lock`, `curl --proto '=https' --tlsv1.3` + `sha256sum -c`, fail-closed):**
  - `php:8.6-fpm-trixie`: `sha256:0659ea0018b61bb1b5fe714c6deaff80910703e6d82f764023d7582b43e13dbd`
  - `node-v26.13.1-linux-x64.tar.xz`: `5c063e46bab0fbc1c17cc445d7ff129cbdcd0471be6ed83b6ab864f8143bc864` (`arm64`: `89e1853138db51e8b82d3e98ba9c0d3f2956a28e5e55ea1b7e12d25aae92d5dd`)
  - `postgres:19.0-trixie`: `sha256:4ea94de574c17f0372722806c949757050fbb1cd7648410fe45d6bba275cc00e`
  - `pgbouncer-1.26.1.tar.gz`: `00886a2994b4844cd37110970df777772cfc42a74c400522c82fba509a3f42d9`
  - `clamav/clamav:1.5.5-debian13-slim`: `sha256:85f35b3eee903dbd96c5ca250c5aa13d230d97987c0f876f7d46f001f9414239`
  - `redis:7.4-bookworm`: `sha256:663092a3c4fb6b7281053a6e6a9e6faad7c7cb0b61f41654fbaddece1a6bfa1d`
  - `LibreOffice_26.2.7.2_Linux_x86-64_deb.tar.gz` (208 МБ), `typst 0.13.1`, `composer 2.8.6`: строго через `LO_SHA256`/`TYPST_SHA256`/`COMPOSER_SHA256` из `docker/artifacts.lock`.
- **OCI-верификация (`verify-oci-attestations.sh`):** `crane digest --platform` → `cosign verify` + `verify-attestation --type slsaprovenance1` + `--type cyclonedx` с локальным `--trusted-root` + отказ при наличии `phpunit/phpstan/psalm` в SBOM.

### 3.4. PgBouncer 1.26.1, `DatabaseConfigFactory` и Graceful Shutdown
- **PgBouncer ≥1.26.1 (обязательно: закрывает SCRAM auth bypass CVE-2026-107350 на wildcard `*` + DoS CVE-2026-107349/48):**
  - `pool_mode = transaction`, wildcard `* = host=postgres port=5432`, `auth_type = scram-sha-256` (`auth_query`), TLS 1.3 с обеих сторон (`server_tls_sslmode = verify-full`).
  - `max_prepared_statements = 200`, `server_reset_query =` (пусто — `SET LOCAL` сбрасывается сам), `pool_idle_timeout = 300`, `autodb_idle_timeout = 600`, `server_idle_timeout = 45`, `idle_transaction_timeout = 15`, `transaction_timeout = 60`, `query_wait_timeout = 15`.
  - Квотирование `max_user_connections` на каждую роль (автовытеснение самого старого idle-сервера той же роли между БД `acc_*`); для rolling-перезапуска вместо удалённого в 1.26 `-R` используется `so_reuseport = 1` + `[peers]` (квоты делятся на число пиринговых процессов).
  - **Сайзинг (SV_Cap ≤ 85% `PG max_connections`, 10 МБ/бэкенд PG):**
    - **100 БД:** 1 PgB (~45 МБ), `max_client_conn=1500`, SV_Cap 170 / PG 200, узел 32 ГБ RAM (8 vCPU).
    - **1 000 БД:** 2 PgB `so_reuseport` (~102 МБ), `max_client_conn=4000`, SV_Cap 340 / PG 400 (`central:15, crm:55, files:28, messenger:37, feed:18, ai:17` ×2), узел 96 ГБ RAM (16–24 vCPU).
    - **5 000 БД:** 4 PgB или 2 шарда × 2500 (~230 МБ), `max_client_conn=10000`, SV_Cap 680 / PG 800 (~6.8 ГБ бэкендов), узел 256 ГБ RAM (48–64 vCPU).
  - **PG 19 `postgresql.conf`:** `jit = off`, `default_toast_compression = lz4`, `ssl_min_protocol_version = 'TLSv1.3'`, `log_lock_waits = on`, `idle_in_transaction_session_timeout = '15s'`.
- **`DatabaseConfigFactory::make($cell)` (`packages/runtime`):** единый для всех 6 клеток — `PDO::ATTR_PERSISTENT => false`, `PDO::ATTR_EMULATE_PREPARES => false`, `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true` (PHP 8.5/8.6, 1 round-trip `PQexecParams`), `sslmode=verify-full`; 3 коннекта: `control`, `tenant` (через `pgbouncer:6432`) и `pgsql_direct` (`postgres:5432` под `<cell>_migrator`). В `BuildTemplateCommand` вместо проверки порта `5432` проверяется `SELECT current_setting('pgbouncer.pool_mode', true) IS NULL`.
- **Graceful Shutdown:**
  - `*-http`: `touch /tmp/draining` (`/ready` → 503, пауза 5 с) → **`SIGQUIT`** (т.к. `SIGTERM` в FPM делает fast shutdown!).
  - `*-scheduler`: `schedule:interrupt` + проверка `$schedule->hasBeenInterruptedSince($startedAt)` → `SIGTERM`.
  - `FencedConsumer`: `pcntl_async_signals(true)` + синхронный `DELETE FROM worker_leases` в `finally`.
  - `vaulter-collab-hub` (Hocuspocus v4, обход Issue #1168): `isDraining=true` → `await loadingDocuments` → закрытие pending-сокетов `1001 Going Away` → `await server.destroy()`.

### 3.5. 152-ФЗ OTel / Monolog Observability и 16 SLO
- **Стек:** OTLP gRPC `:4317` → `otel-collector-contrib` → **VictoriaMetrics + VictoriaLogs/Loki (`allow_structured_metadata: true`) + Grafana Tempo** (с возможностью переключения на ClickHouse/SigNoz >1000–5000 БД без правок кода).
- **7-hop корреляция W3C `traceparent` + `baggage`:** Edge → `ext-opentelemetry` PHP → Wire RPC → Outbox/Redis (**`SpanLink`** в consumer-спане) → MCP 2026-03-26 (header + `params._meta.traceparent`) → `agent-hub` → PG 19 через `opentelemetry-sqlcommenter` (`/*traceparent=...,cell=...,op=...*/`).
- **Словарь атрибутов логов/спанов:** `trace_id, span_id, cell, module, operation_id, account_id, company_id, actor_id` (строго UUID), `active_role_id, policy_epoch, wire_operation, mcp_tool` (в метриках high-cardinality поля запрещены — только через **Exemplars**).
- **2-эшелонный 152-ФЗ PII Log Scrubber:**
  1. *В процессе:* `zend.exception_ignore_args = On`, логирование SQL только с `$1, $2` без биндингов, `AiPiiMap::__debugInfo()/jsonSerialize()` → `["__redacted__" => "152FZ_AI_PII_MAP"]`, Monolog Scrubber (вырезает `Authorization/Cookie/Set-Cookie/FlexCrm-Signature/X-Api-Key`, маскирует телефоны/email/паспорта/СНИЛС).
  2. *В `otel-collector-contrib`:* `attributes/drop_auth_and_pii_map` + `redaction/152fz` (`hash_function: hmac-sha256`, ключ ≥32 байт, `summary: silent`, `db_sanitizer: enabled: true`, RE2 паттерны JWT, Bearer, СНИЛС, паспорт РФ, карты Мир/Visa/MC, телефоны РФ, email).
- **16 SLO и 5 CI-гейтов:** multi-window multi-burn-rate (Critical `14.4x` 1ч/5м, Warning `6x` 6ч/30м) для Wire RPC (`99.95%`, p99 >180/400 мс), HTTP (`99.90%`), ACL Revocation Lag (`99.99% ≤ 2 с`), Outbox lag (>5/20 с), FPM exhaustion (>80/95%), `exit(75)` rate (>0.05/0.5/с), DLQ, Collab staleness (>180/360 с), Heartbeat age, PgBouncer `cl_waiting`/`maxwait` (>0.5/1.5 с), PG lock waits / XID age (>500M/1B) / Disk (>75/85%), Redis `noeviction` (>70/85%), Reverb channel divergence (>10/25%), `bwrap` / ClamAV (>24/48 ч). 5 CI-гейтов: `prod-doctor --strict-compose`, `phpstan-runtime-hygiene.neon`, `schedule:list --json` (`onOneServer === true`), `TenantLeakCanaryTest + PiiScrubberComplianceTest`, `DockerHardeningSmokeTest + verify-oci-attestations.sh`.

---

## 4. CONFLICTS / CHECKS (Межотчётные противоречия и проверки до реализации)

| # | Узел | Конфликт / Дефект между отчётами 13, 16, 17 | Требуемое решение / Проверка |
|---|---|---|---|
| **C1** | **Имена БД-ролей клеток** | **О13:** `<prefix>_{owner,migrator,maintenance,runtime,worker}` (`crm_core_runtime`, `ai_pxm_runtime`, `integration_*`). **О16:** одна пара `flexcrm_migrator` + `flexcrm_app`. **О17:** `<cell>_app` (`crm_app`, `messenger_app`, `feed_app`, `ai_app`) + `<cell>_migrator`. | Унифицировать роли между `ClusterRoleCatalog`, `pgbouncer.ini`, `DatabaseConfigFactory` и `GuardedPostgresProvisioner`. Если в PgBouncer логинятся `<cell>_app`, проверить совместимость с V1 (`pg_auth_members`) и `RlsPolicyBuilder::forRuntimeRoles()`. |
| **C2** | **Схема `public` vs multi-schema и нумерация `CatalogVerifier` V1–V8** | **О13:** все прикладные таблицы в клеточных схемах (`crm, org, tasks, meta, ...`), в `public` **только** `public.tenant_binding` (V3); у каждой таблицы ровно 1 `FOR ALL TO *_maintenance USING (true)` (V5). **О16:** V1/V7 проверяют таблицы **в `public`**, V2 разрешает `polcmd='*'`, а V3 **безусловно запрещает** `PERMISSIVE` с `USING (true)` (сломает политику `*_maintenance` из О13!). | Принять за канон multi-schema модель и V1–V8 из **О13**, перенеся туда проверки `VIEW security_invoker=true` (V5 в О16) и `SECURITY DEFINER search_path` (V6 в О16) и явно разрешив `FOR ALL USING (true)` строго для `*_maintenance`. |
| **C3** | **Владелец и путь модуля `audit`** | **О13:** перенос из `feed` в `packages/audit` (схема `audit`, контур `audit_*`). **О16:** перенос плоского `modules/audit/` в `modules/central/Audit`. **О17:** `audit` включён в `ALLOWED_MODULES` **всех 6 клеток** в `Dockerfile`. *(В `AGENTS.md`: Feed владеет `modules/audit/`).* | Зафиксировать единого владельца и физический путь (`packages/audit` vs `modules/central/Audit` vs `modules/feed/Audit`) в `modules.json`, `data-ownership.json`, Deptrac и `Dockerfile`. |
| **C4** | **`search_path` в `DatabaseConfigFactory` (О17) vs multi-schema (О13)** | **О17** задаёт `'search_path' => 'public'` во всех клетках, но в **О13** все таблицы вынесены из `public` в клеточные схемы. | Проверить: либо 100% SQL в моделях/репозиториях schema-qualified, либо `DatabaseConfigFactory::make($cell)` задаёт клеточный `search_path` (с учётом трекинга `search_path` в PgBouncer 1.26.1). |
| **C5** | **Имена RLS GUC** | **О13:** `flexcrm.account_id`, `flexcrm.company_id`, `flexcrm.active_role_slug`, `comms.erasure_*`. **О17 (строка 1315):** `SET LOCAL app.account_id`. | Выровнять всё на `flexcrm.*` из `data-ownership.json` (**О13**). |
| **C6** | **`max_locks_per_transaction` на PG 19** | **О13:** `512` (CI-гейт требует `>= 256` из-за 2× аллокации в PG 19). **О17:** `128` в `postgresql.conf`. | Выставить `max_locks_per_transaction = 512` (**О13**) в `postgresql.conf` и заблокировать перезапись на `64` в менеджере кластера (Patroni). |
| **C7** | **Namespace шасси: `FlexCrm\*` vs `FlexChassis\*`** | **О13** (`FlexCrm\Kernel\*`) и **О17** (`FlexCrm\Runtime\*`) vs **О16** (`FlexChassis\Kernel\*`, `FlexChassis\Runtime\*`, `FlexChassis\Testing\*` в `layers.yaml` и правилах). | Сверить с фактическим `composer.json` в `packages/*` перед созданием новых классов и обновлением `tools/deptrac/layers.yaml`. |
| **C8** | **Граница `pm.max_requests` в `prod-doctor`** | **О16:** `[250, 1000]`. **О17:** джиттер `950..1050` и проверка `[250..2000]`. | Принять `[250..2000]` из **О17**, иначе половина контейнеров с джиттером `1001..1050` упадёт на `prod-doctor` из **О16**. |
| **C9** | **Путь `modules/` в `docker/app.Dockerfile` (О17)** | **О17 (строки 1176–1182)** чистит `/app/apps/${CELL}/modules/*` и не копирует корневую `/modules/`, тогда как в репо (и **О13/О16**) модули лежат в корневом `modules/` (после нормализации — `modules/<cell>/<Module>`). | Переписать `STAGE 4/5` `Dockerfile`: копировать в `composer-prod` / `cell-slim` строго разрешённые поддиректории из корневого `modules/` по позитивному `ALLOWED_MODULES`. |
| **C10** | **`disable_functions` (О17) на CLI-воркерах** | `zz-flexcrm-prod.conf` отключает `proc_open/exec/pcntl_exec` только для FPM, но `99-flexcrm-hardening.ini` общий для FPM и CLI. `files-worker-heavy` запускает `soffice`/`typst` (`proc_open`), а `FencedConsumer` — `pcntl_async_signals(true)`. | Гарантировать, что `disable_functions` с запретом `proc_open`/`pcntl_*` задаётся **только** в `zz-flexcrm-prod.conf` (FPM) и не попадает в CLI-воркеры. |
| **C11** | **Синхронизация версий PHPUnit/XSD и `BuildTemplateCommand`** | **О16:** `phpunit.xml` ссылается на XSD `12.5`, а `tools/composer.json` ставит `phpunit ^13.4.8` + `paratest ^7.30.0`. **О13 + О17:** два дополняющих фикса `BuildTemplateCommand.php:40`. | Выровнять XSD `phpunit.xml` с выбранной веткой (`13.4` или `12.5`); в `BuildTemplateCommand` совместить `config('provisioning.template')` (**О13**) и guard `current_setting('pgbouncer.pool_mode', true) IS NULL` на `pgsql_direct` (**О17**). |
| **C12** | **Баги в сниппетах и незаполненные хеши** | 1) В **О13** `RlsPolicyBuilder::assertValidGucName()` regex потерял точку `\.` (`^...*\[a-z_]` вместо `^...*\.[a-z_]`) + лишний пробел `$ isWormOrRo`. 2) В **О17** `LO_SHA256`, `TYPST_SHA256`, `COMPOSER_SHA256` требуют заполнения в `docker/artifacts.lock`; проверить совпадение multi-arch index vs platform digest `php:8.6-fpm-trixie`. 3) `axiomasoft/*` приватны — FQCN вендорных атрибутов вынести в параметры `phpstan.neon` после сверки с локальным `vendor/`. | Исправить regex и опечатку при переносе `RlsPolicyBuilder` в код; заполнить `docker/artifacts.lock` реальными SHA-256; сверить `axiomasoft/*` FQCN локально. |
