# Кластер 08 — Миграции, PG 19 RLS, 100% CI Gate, Production Runtime и Анти-Дрейф Роя (`decisions/08-migrations-ci-runtime-and-swarm.md`)

> **Статус:** Заморожено Консилиумом (`plan-new/DECISIONS.md`).  
> **Базовый стек:** PHP `8.6.0` · Laravel `13.35–13.44` · PostgreSQL `19.0` · PgBouncer `1.26.1` · Redis `7.4` · ClamAV `1.5.5`.  
> **Охват:** `ADR-N34` .. `ADR-N37`, закрытие конфликтов `CF-07`, `CF-08`, `CF-13`, `CF-20`, `CF-21` и расхождений синтеза `C1..C12`.

---

## Сводная таблица закрытия противоречий Кластера 08 (`C1..C12` и `CF-*`)

Перед изложением каждого ADR зафиксированы итоговые канонические развязки по [DECISIONS.md](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (верховный источник истины) относительно межотчётных расхождений из [09-synthesis-migrations-ci-prod-runtime.md](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/09-synthesis-migrations-ci-prod-runtime.md):

| ID | Противоречие | Принятый канон Кластера 08 |
|---|---|---|
| **C1** | Имена ролей PG (`<prefix>_{owner,migrator,maintenance,runtime,worker}` в О13 vs `flexcrm_migrator`/`flexcrm_app` в О16 vs `<cell>_app` в О17) | **33 фиксированные роли кластера** (`DECISIONS.md`): 6 клеток (`cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway` либо унифицированные алиасы через единый `ClusterRoleCatalog`) × 5 ролей (`owner`, `migrator`, `maintenance`, `runtime`, `worker`) + 3 служебные (`org_tree_reader`, `flexcrm_archiver`, `flexcrm_replicator`). В О13 также выделены тенантные контуры `tenant_meta`, `integration`, `audit`, `ai_pxm`, `vert_pack`. `pgbouncer.ini`, `DatabaseConfigFactory` и `GuardedPostgresProvisioner` обязаны использовать единый `ClusterRoleCatalog`. |
| **C2 / CF-08** | Схема `public` + `FOR ALL` + запрет `USING (true)` в О16 vs multi-schema + 1 `FOR ALL TO *_maintenance USING (true)` в О13 | Канон — **multi-schema** (`public` содержит только `public.tenant_binding` и маркеры без прикладных таблиц) и `CatalogVerifier` **V1–V8** из О13 с переносом туда проверок `VIEW WITH (security_invoker = true)` и `SECURITY DEFINER SET search_path = ...`; политика `FOR ALL USING (true) WITH CHECK (true)` разрешена **строго** для `*_maintenance`. |
| **C3** | Путь и владелец `audit` (`packages/audit` в О13 vs `modules/central/Audit` в О16 vs `ALLOWED_MODULES` всех 6 клеток в О17 vs `AGENTS.md`: Feed владеет `modules/audit/`) | В БД схема `audit` имеет единственного владельца (`audit_owner` / контур `audit`, разведённый с `feed`). Физический путь модуля (`packages/audit` vs `modules/feed/Audit` / `modules/central/Audit`) должен быть однозначно закреплён в `modules.json`, `data-ownership.json`, Deptrac и `Dockerfile` (в `DECISIONS.md` модули приведены к 2 уровням `modules/<cell>/<Module>`, `Feed` владеет `modules/feed/` и `modules/audit/` по `AGENTS.md`, а в О13 `audit` вынесен в `packages/audit` — требуется единая запись в `modules.json`). |
| **C4** | `'search_path' => 'public'` в `DatabaseConfigFactory` (О17) vs multi-schema (О13) | Либо 100% schema-qualified SQL во всех моделях/репозиториях, либо клеточный `search_path` в `DatabaseConfigFactory::make($cell)` с учётом трекинга `search_path` в PgBouncer `1.26.1`. |
| **C5 / CF-07** | `app.*` (О17 строка 1315) vs `flexcrm.*` (О13 / `DECISIONS.md`) | Строго префикс **`flexcrm.*`** во всех транзакциях и RLS-политиках + валидируемые расширенные GUC клеток (`vaulter.*`, `messenger.*` / `comms.erasure_*`, `meta.migration_cell`). |
| **C6** | `max_locks_per_transaction = 128` (О17) vs `512` (О13) | **`max_locks_per_transaction = 512`** в PG 19 `postgresql.conf` (CI-гейт требует `>= 256` из-за 2× аллокации в PG 19), блокировка отката на `64` в Patroni. |
| **C7** | Namespace шасси `FlexCrm\Kernel\*` / `FlexCrm\Runtime\*` (О13/О17) vs `FlexChassis\*` (О16) | Канон `DECISIONS.md`: Кольцо 0 (`packages/{kernel,wire,outbox,runtime,testing}`) — **`FlexChassis\{Kernel,Wire,Outbox,Runtime,Testing}\`** (`0` продуктовых литералов `S17`); Кольцо 1 (`packages/sdk`) — **`FlexCrm\Sdk\`**. |
| **C8 / CF-20** | `pm.max_requests`: `1` на HEAD vs `[250, 1000]` (О16) vs `950..1050` / `[250..2000]` (О17) | Двухступенчатый допуск: **`1`** до прохождения `FpmPoisonReplacementTest`, затем джиттер **`950..1050`**; `prod-doctor` допускает диапазон **`[250..2000]`**. |
| **C9** | Копирование `apps/${CELL}/modules/*` в `Dockerfile` (О17) vs корневой `modules/` | `STAGE 4/5` `docker/app.Dockerfile` копирует в `composer-prod` / `cell-slim` строго разрешённые поддиректории из корневого **`modules/`** (`modules/<cell>/<Module>`) по позитивному списку `ALLOWED_MODULES`. |
| **C10** | Общий `99-flexcrm-hardening.ini` блокирует `proc_open`/`pcntl_*` для CLI-воркеров | `disable_functions` с запретом `proc_open`, `exec`, `pcntl_exec` и др. задаётся **только** в `zz-flexcrm-prod.conf` (FPM), не затрагивая CLI-контейнеры (`files-worker-heavy` для `soffice`/`typst` и `FencedConsumer` с `pcntl_async_signals(true)`). |
| **C11** | XSD PHPUnit `12.5` vs `^13.4.8`; два фикса `BuildTemplateCommand.php:40` | Выровнять XSD `phpunit.xml` под выбранную ветку (`13.4` или переходная `12.5`); в `BuildTemplateCommand` совместить `config('provisioning.template')` (О13) и guard `SELECT current_setting('pgbouncer.pool_mode', true) IS NULL` (О17). |
| **C12** | Опечатки в сниппетах О13, незаполненные SHA-256 в О17, приватные `axiomasoft/*` | В `RlsPolicyBuilder::assertValidGucName()` восстановить экранированную точку (`\.[a-z_]`) и убрать пробел в `$ isWormOrRo`; заполнить `LO_SHA256`, `TYPST_SHA256`, `COMPOSER_SHA256` в `docker/artifacts.lock`; проверить platform digest vs multi-arch index для `php:8.6-fpm-trixie`; FQCN атрибутов `axiomasoft/*` вынести в параметры `phpstan.neon` после локальной сверки с `vendor/`. |

---

## ADR-N34 — Топологический DAG миграций, `meta.schema_migrations`, `FlexTenantMigration`, `RlsPolicyBuilder`, консолидация `ai.ai_catalog_mounts` и `AuditSchema` V1

### 1. Контекст
На срезе `HEAD` (`276c957` / `47ff495`) система тенантных миграций и PostgreSQL 19 RLS нарушала модель «1 схема = 1 владелец» и стандарты безопасности `S07`, `S08`, `S09`, `S12`:
- Зафиксированы 15 классов дефектов в 48 миграциях: 17 файлов с хардкодом `$connection`, 2 миграции в `apps/ai` с regex `^acc_`, 4 дубля версий (`000003..000006`) в `crm`, переплетение `feed ↔ messenger ↔ audit` (в т.ч. `feed/2026_06_06_000003`), 5 таблиц с `FOR ALL` (`crm_quote_snapshots`, `crm_marketing_*`), 8 таблиц без политик `UPDATE/DELETE` (`msg_erasure_*`, `webhook_*`, `doc_templates*`), 13 миграций без `MigrationDownGuard` / `SET LOCAL ROLE`, 21 незадекларированная таблица, отсутствие `meta.schema_migrations`, 5 невыровненных GUC, 7 central-миграций без `FlexControlMigration`.
- **Конфликт `ai.ai_catalog_mounts` (`CF-21`):** на `HEAD = 47ff495` существовали два разных `CREATE TABLE ai.ai_catalog_mounts` (`2026_07_06` и `2026_12_01`), ломающие чистый прогон и воспроизводимость схемы.
- **Нарушение `V1` в `AuditSchema`:** `AuditSchema.php:18-23,227-229` требовал членства `*_migrator ∈ *_maintenance` и отдавал владение `audit.sys_audit_log` роли `*_maintenance`, что нарушало `V1` (ровно 1 членство `*_migrator ∈ *_owner`) и ослабляло WORM-инвариант.
- В `tools/bin/db:62` формат субъекта провижининга (`pg:<uuid>`) расходился с `ProvisionSimVerifier.php:74` (`account:<uuid>`), а `BuildTemplateCommand` завязывался на хардкод `port === 5432`.

### 2. Контракты и архитектура

#### 2.1. Топологический DAG `architecture/manifests/tenant-migrations.json`
- **JSON Schema 2020-12 (`tenant-migrations.schema.json`):** корневые поля `schema_version: 1`, `target_pg_major: 19`, `tracking_table: {schema: "meta", table: "schema_migrations", owner_role: "tenant_meta_owner"}`, `role_contours`, `phases`, `migrations[]`.
- **Контракт записи миграции:**
  - `seq` (`int >= 1`), `migration_id` (`<cell>:<YYYY_MM_DD_NNNNNN_slug>`),
  - `cell` (`meta|outbox|audit|crm|files|feed|messenger|ai|vertical`), `vertical_slug?` (`vert_*`),
  - `phase`, `path`, `checksum_sha256` (64 hex), `target_schemas[]`,
  - `ddl_phase` (`expand|validate|contract`), `transactional` (`bool`),
  - `max_lock_timeout_ms` (`100..5000`, default `2000`), `max_statement_timeout_ms` (`1000..300000`, default `30000`), `depends_on[]`.
- **Инвариант «1 схема — 1 клетка-владелец» (`ClusterRoleCatalog`, отказ от `'comms' => 'comms_social'`):**
  - `meta` → `tenant_meta` (`meta`); `outbox` → `integration` (`integration`); `audit` → `audit` (`audit`);
  - `crm` → `crm_core` (`crm, org, tasks`); `files` → `files` (`files`); `feed` → `feed` (`feed`);
  - `messenger` → `messenger` (`messenger`, включая `msg_erasure_*`); `ai` → `ai_pxm` (`ai_pxm`); `vertical` → `vert_pack` (`vert_*`).
- **4 топологические фазы (42+ базовые миграции + `vert_*`):**
  1. `bootstrap_meta` (`seq: 1`): `packages/kernel/.../2026_01_01_000000_install_meta_schema_migrations.php`.
  2. `kernel_infra` (`seq: 2..3`): `packages/outbox` (`integration`) → `audit` (`audit`).
  3. `core_cells` (`seq: 4..42`): `crm` (21, разведены дубли `000003..000006`) → `files` (7) → `messenger` (5, колонки из бывшей `feed/2026_06_06_000003` слиты в `messenger/2026_06_06_000002`) → `feed` (4) → `ai` (2, без regex `^acc_`).
  4. `vertical_packs` (`seq: 43+`): `modules/*/database/migrations/*` строго в `vert_*` (пустые схемы `vert_*` создаются в Golden Template, чтобы биллинг включал слоты без runtime DDL).
- **`ManifestValidator`:** проверяет `seq(dep) < seq(curr)`, `target_schemas ⊆ role_contours[cell].owned_schemas`, 100% биекцию файлов миграций на диске и записей в манифесте, а также совпадение `checksum_sha256`.

#### 2.2. `meta.schema_migrations` и `LaravelTenantMigrationExecutor`
- **Таблица `meta.schema_migrations`** (владелец `tenant_meta_owner`, `0` прав у `*_runtime` / `*_worker`):
  - Колонки: `(seq UNIQUE, migration_id PK, cell_id, phase, ddl_phase, checksum_sha256 char(64), executed_by_role, execution_time_ms, applied_at)`.
  - Защита: `ENABLE + FORCE ROW LEVEL SECURITY`, 4 покоммандовые политики с InitPlan (`meta.migration_cell`, `flexcrm.migration_down_authorized`) + 1 `FOR ALL TO tenant_meta_maintenance USING (true) WITH CHECK (true)` + `GRANT MAINTAIN` на `tenant_meta_maintenance`.
- **`SECURITY DEFINER` API (без членства `*_migrator` в `tenant_meta_owner`, `SET search_path = pg_catalog, meta, pg_temp`):**
  - `meta.list_applied_migrations_v1()` и `meta.record_migration_applied_v1(...)` проверяют `session_user ~ '_migrator$'` (иначе `SQLSTATE 42501`), детектят расхождение контрольной суммы (`SQLSTATE P0002`). `GRANT USAGE/EXECUTE` выдан всем 9 `*_migrator`.
- **3-уровневый запрет `public.migrations` (`V3`):**
  1. `config/database.php`: `meta.schema_migrations` для тенантных БД, `provisioning.schema_migrations` для `central` (`FlexControlMigration`, `cp_owner`).
  2. `KernelServiceProvider`: перехват `CommandStarting` (`migrate*`) вне `central` → `LogicException`.
  3. PG 19: `REVOKE CREATE ON SCHEMA public FROM PUBLIC`.
- **`LaravelTenantMigrationExecutor::executePending(TargetDatabaseSpec, $allowedDdlPhases, ?int $overrideLockTimeoutMs)`:**
  - Валидирует целевую БД: `^(acc_[0-9a-f]+|template_flexcrm_v[0-9]+|flexcrm_test_[a-z0-9_]+)$` (жёсткий запрет `flexcrm_control`).
  - Сверят SHA-256 на диске с манифестом и `meta.schema_migrations`, проверяет `ddlPhase ∈ $allowedDdlPhases` и выполнение `depends_on`.
  - Требует `instanceof FlexTenantMigration`, `$instance->getConnection() === null`, совпадение `cell()`.
  - Открывает соединение под `<cell>_migrator`, оборачивает транзакционные миграции в единую локальную транзакцию с `meta.record_migration_applied_v1()`.

#### 2.3. Запечатанный `FlexTenantMigration`, `SafeMigrationConnection` и `RlsPolicyBuilder`
- **`FlexTenantMigration` (sealed template-method в `packages/kernel`):**
  - `final getConnection(): ?string { return null; }`.
  - `final up()` / `final down()` делегируют в `runInGuardedRoleSession()` → `migrateUp(SafeMigrationConnection $db)` / `migrateDown(SafeMigrationConnection $db)`.
  - `down()` защищён 4-факторным `MigrationDownGuard::assertAuthorized()`.
  - В транзакционном режиме: `SET LOCAL ROLE "<owner>"`, `SET LOCAL lock_timeout` (`clamp(100..5000ms)`), `SET LOCAL statement_timeout` (`clamp(1000..300000ms)`), `SET LOCAL search_path = pg_catalog, <owned_schemas>, pg_temp`. В нетранзакционном: `SET` + обязательный `finally { RESET ... }`.
  - `DB::listen` перехватывает прямые `DB::*` / `Schema::*` в обход `SafeMigrationConnection`.
- **`SafeMigrationConnection`:** перед каждым DDL проверяет `current_user === expectedOwnerRole`; в фазе `expand` блокирует `DROP COLUMN|TABLE`, `ALTER COLUMN ... TYPE`, `RENAME`; предоставляет `createIndexConcurrentlyIdempotent()` (проверка `pg_index.indisvalid`, при `false` — `DROP INDEX CONCURRENTLY` и пересоздание).
- **`RlsPolicyBuilder` (PG 19 InitPlan 4-policy RLS):**
  - Конструкторные режимы: `companyScoped()`, `accountScoped()`, `workerLeaseScoped(accountCol, accountGuc, ?leaseGuc)`, `appendOnlyWorm()`, `readOnlyForRuntime()`, `asLeafPartition()`, `forRuntimeRoles()` (запрещает `public`, `*_owner`, `*_migrator`, `*_maintenance`), `withMaintenanceRole('<prefix>_maintenance')` (автовыводит `<prefix>_runtime`, `<prefix>_worker`).
  - Предотвращение `22P02` и сканирования по строкам: обязательный **InitPlan** `("col" = (SELECT NULLIF(current_setting('flexcrm.*', true), '')::uuid))`.
  - `apply()` генерирует: `ENABLE + FORCE ROW LEVEL SECURITY`, `REVOKE ALL FROM PUBLIC`, `GRANT MAINTAIN TO <maint>`, `REVOKE TRUNCATE` (для `asLeafPartition()` — `REVOKE ALL` у runtime/worker; для WORM — только `SELECT, INSERT`), ровно **4 покоммандовые политики** (`FOR SELECT USING`, `FOR INSERT WITH CHECK`, `FOR UPDATE USING ... WITH CHECK`, `FOR DELETE USING`; запрещённые ветки WORM/RO = `false`) + **1 `FOR ALL TO <maint> USING (true) WITH CHECK (true)`**.
  - Инварианты PG 19: ведущая колонка RLS-фильтра в B-Tree индексе; все `VIEW` обязаны иметь `WITH (security_invoker = true)`; `0` политик `TO PUBLIC` (`polroles = '{0}'`); `0` `btree_gist` на `inet/cidr`.
  - Исправление дефектов из О13 (`C12`): в `assertValidGucName()` обязательна экранированная точка (`\.[a-z_]`), исправлена синтаксическая опечатка `$ isWormOrRo`.

#### 2.4. Фикс конфликта `ai.ai_catalog_mounts` (`CF-21`) и `AuditSchema` V1
- **Консолидация `ai.ai_catalog_mounts` (`CF-21`):** два конкурирующих `CREATE TABLE ai.ai_catalog_mounts` (`2026_07_06` и `2026_12_01`) объединяются в единую идемпотентную миграцию схемы `ai` (в рамках `ai_pxm` / `ai`) с выверкой полного набора колонок, 4-policy InitPlan RLS и проверкой прогона как на пустой БД, так и при N−1 апгрейде.
- **Фикс `AuditSchema` V1 (`seq = 3`, схема `audit`, владелец `audit_owner`):**
  1. `audit.sys_audit_log` (`PARTITION BY RANGE (recorded_at)`, PK `(recorded_at, id)` с `uuidv7()`) принадлежит `audit_owner`. `GRANT SELECT, INSERT` → `audit_runtime, audit_worker`; `GRANT MAINTAIN` → `audit_maintenance` (PG 19 `MAINTAIN` даёт `VACUUM/ANALYZE/REINDEX/REPACK (CONCURRENTLY)` без владения и без членства `*_migrator ∈ *_maintenance`).
  2. WORM-триггер `trg_sys_audit_log_worm` (`BEFORE UPDATE OR DELETE FOR EACH ROW`, наследуется дочерними партициями в PG 19) → `SECURITY DEFINER audit.prevent_worm_mutation_v1()` (`ERRCODE = '55000'`, `SET search_path = pg_catalog, audit, pg_temp`).
  3. **`audit.ensure_partition_v1(date)`** (`SECURITY DEFINER`, `GRANT EXECUTE` → `audit_maintenance, audit_migrator`): создаёт партицию (`LIKE`), ставит `CHECK` на границы месяца, включает `ENABLE/FORCE RLS`, делает `REVOKE ALL FROM PUBLIC, runtime, worker`, `GRANT MAINTAIN` и 5 политик V5 на листовой партиции, выполняет `ATTACH PARTITION` (только `SHARE UPDATE EXCLUSIVE` на родителе) и удаляет временный `CHECK`.
  4. **`audit.assert_partition_detachable_v1(part_name, pitr_window DEFAULT '35 days')`** (`SECURITY DEFINER`, `S12`): проверяет `upper_bound < clock_timestamp() - pitr_window`, `public.tenant_binding.legal_hold_active = false`, отсутствие активных `audit.legal_holds` (иначе `55000`).
  5. Отсоединение партиций выполняется строго вне транзакции (`DETACH CONCURRENTLY` запрещён в транзакции/PL/pgSQL — `SQLSTATE 25001`) в `PartitionLifecycleManager::detachExpiredPartitions()` под `audit_migrator → SET ROLE audit_owner` (сначала `DETACH PARTITION ... FINALIZE` при `inhdetachpending = true`, затем проверка `assert_partition_detachable_v1()`, затем `DETACH PARTITION ... CONCURRENTLY`).

#### 2.5. `public.tenant_binding`, `BuildTemplateCommand`, `SchemaDigest` и Zero-Downtime Fleet Waves
- **`public.tenant_binding` (singleton `binding_id = 1`):** `plane_kind IN ('tenant_template', 'tenant_data')`, `resource_ref` строго `^template:template_flexcrm_v[0-9]+$` или `^account:<uuid>$` (унификация с `tools/bin/db:62` и `ProvisionSimVerifier.php:74`), `template_version`, `schema_digest char(64)`, `legal_hold_active`.
- **9-шаговый конвейер `flexcrm:template:build {version}`** (`config('provisioning.template')`, `WAL_LOG`, `precreate_partitions_months: 3`, проверка `SELECT current_setting('pgbouncer.pool_mode', true) IS NULL` вместо хардкода порта `5432`, откат `DROP DATABASE` при ошибке):
  1. `CREATE DATABASE template_flexcrm_vN TEMPLATE template0 ENCODING 'UTF8' STRATEGY WAL_LOG` (autocommit).
  2. `GrantsApplier::bootstrapDatabaseHygieneAndExtensions()`.
  3. `LaravelTenantMigrationExecutor::executePending()` (все 4 фазы, включая пустые `vert_*`).
  4. `PartitionLifecycleManager::ensureFuturePartitions(+3 мес)` для 5 партиционированных таблиц (`crm.crm_timeline_entries`, `audit.sys_audit_log`, `integration.events`, `integration.deliveries`, `ai_pxm.cllm_metering_records`).
  5. `GrantsApplier::applyCanonicalGrants()`.
  6. `CatalogVerifier::verifyAllOrFail()` (`V1–V8`) + `RoleMatrixVerifier::verifyFullCatalogOrFail()`.
  7. `SchemaDigestCalculator::computeAndSign()` — интроспекция `pg_catalog` (`pg_namespace`, `pg_class`, `pg_attribute`, `pg_index`, `pg_constraint`, `pg_policy`, `pg_proc`, `pg_auth_members`) → канонический JSON → SHA-256 + **Ed25519** → запись в `public.tenant_binding`.
  8. `pg_terminate_backend` + `ALTER DATABASE ... WITH IS_TEMPLATE = true ALLOW_CONNECTIONS = false`.
  9. Регистрация `READY` в `flexcrm_control.provisioning.golden_templates`.
- **Пост-клон `acc_<hex>`:** `REVOKE ALL ON DATABASE ... FROM PUBLIC`, `GRANT CONNECT` рабочим ролям, запись `account:<uuid>` в `public.tenant_binding`, сверка `SchemaDigest`.
- **Fleet Waves (`Expand -> Validate -> Contract`):** волны **W1** (1%, c=4) → **W2** (+9%, c=16) → **W3** (+40%, c=32) → **W4** (+50%, c=48) с 5-мин bake window (оценка времени Expand при `T_tx = 180 мс`: `5.6 с` на 1 000 БД, `55.9 с` на 10 000 БД). Pre-flight `SchemaDigest == v(N-1)`, троттлинг по WAL lag `< 64 МБ`, claim `FOR UPDATE SKIP LOCKED`, post-flight `SchemaDigest == signed vN`; при `55P03`/`40P01` — rollback + до 5 ретраев (`500ms * 2^attempt + jitter(50..300ms)`, `lock_timeout 1000..2000ms`), затем `DEFERRED_LOCK_CONTENTION` с логом `pg_blocking_pids()`. Circuit Breaker: W1 — стоп на 1-й ошибке; W2–W4 — стоп при `error_rate > 1.0%`.

### 3. Отвергнутые альтернативы
1. **Хранение миграций в `public.migrations` / общих схемах `sys.*`, `core.*`, `comms.*`:** отвергнуто — ломает принцип «1 схема = 1 владелец», создаёт межклеточные коллизии прав.
2. **Членство `*_migrator` в `*_maintenance` и передача владения `audit.sys_audit_log` роли `*_maintenance`:** отвергнуто — нарушает `V1` и позволяет обслуживающему процессу обходить WORM-ограничения.
3. **`CREATE POLICY ... FOR ALL` и прямой `current_setting(...)` без `(SELECT ...)`:** отвергнуто — приводит к потере `WITH CHECK`, просачиванию `UPDATE/DELETE` и построчному вычислению GUC вместо PG 19 `InitPlan`.
4. **Сессионный `pg_advisory_lock` при партиционировании / миграциях и `DETACH CONCURRENTLY` внутри транзакции:** отвергнуто (`S09`, `SQLSTATE 25001`).
5. **Runtime `ALTER TABLE` / `CREATE SCHEMA` при подключении вертикалей `vert_*`:** отвергнуто — пустые `vert_*` зашиваются в Golden Template заранее (`ADR-N24`, `ADR-N34`).

### 4. Тесты и верификация
- **`RoleMatrixVerifier::verifyFullCatalogOrFail()` (без `LIMIT 1`):** полный SQL-скан 100% пользовательских схем и отношений (`r, p, v, m, f`) × всех ролей `_(owner|migrator|maintenance|runtime|worker)$` (ловит `rolsuper/rolbypassrls/rolcreaterole/rolcreatedb`, `CREATE`/`TRUNCATE`/`TRIGGER`/`MAINTAIN` у runtime/worker, доступ runtime к `meta`, прямые DML на `relispartition = true`, `UPDATE/DELETE` на `audit.sys_audit_log`, `VIEW` без `security_invoker=true`).
- **`CatalogVerifier` `V1–V8` (унифицированный по О13 + О16):** проверка членства `*_migrator`, покоммандовых InitPlan-политик (с явным допуском `FOR ALL USING (true)` только для `*_maintenance`), изоляции `public`, `VIEW security_invoker=true`, `SECURITY DEFINER search_path`.
- **Чистый прогон `flexcrm:template:build` + N−1 апгрейд:** обязательная проверка консолидированной миграции `ai.ai_catalog_mounts`, 5 новых GUC, `AuditSchema` WORM-триггера (`ERRCODE 55000`), `ensure_partition_v1` и запрета `assert_partition_detachable_v1` при активном `legal_hold` или открытом PITR-окне (`35 days`).

---

## ADR-N35 — 12-шаговый `tools/bin/gate`, 100% из `354+` тестов, PHPStan L8/L9, 9 AST-коллекторов и Deptrac 3.0

### 1. Контекст
На срезе `HEAD` CI/QA-контур пропускал критические классы дефектов:
- `tools/bin/gate` запускал только **52 из 300** (позже на `HEAD = 47ff495` база выросла до **`354+`**) тестовых файлов — свыше 82% тестов находились в слепой зоне, 15 тестов шасси дублировались в 6 клетках, 10 тестов подменяли PG 19 на SQLite, использовались `markTestSkipped` (`S18`) и сессионный `pg_advisory_lock(..., 0)` в `GuardedPostgresProvisioner`.
- 3 гейта падали: `workspace facts-check`, `workspace check` (`service_provider_max_loc: 80` ломал 87-строчный `TenantRuntimeServiceProvider`), `prod-doctor` (ложно падал на `minio/minio` в `tools/bin/*` и `pm.max_requests`).
- 4 плоских модуля (`messenger`, `notifications`, `feed`, `audit`) не укладывались в `CallEdgeCollector` regex, в `apps/feed` оставался прямой импорт `modules/messenger` (и хак `CellAssertions.php:51-55`), в `ExportAstFactsRule` функция `ownsPrefix` давала ложное срабатывание (`"sys_saved_view"`), отсутствовал сканер raw SQL, а PHPStan Issue `#15659` (частичный анализ) портил `ast-facts/*.json`.

### 2. Контракты и архитектура

#### 2.1. 12-шаговый `tools/bin/gate` (`S13`, `ADR-N35`) и профили запуска
По канону `DECISIONS.md` (`ADR-N35`, `S13`) полный контур `tools/bin/gate` состоит из **12 обязательных шагов** (при этом в Отчёте 16 от среза `276c957` детальная декомпозиция по 3 тирам расписывала 14 подэтапов — они отображаются в 12 канонических шагов без пропуска ни одной проверки):

1. **`01` `runtime-preflight`** — PHP `>= 8.6.0`, удаление/запрет `packages/kernel/vendor/`, проверка `tools/composer.lock`.
2. **`02` `orphan-tests-guard` (`OrphanedTestFileCheck`)** — биекция всех `*Test.php` на диске (на `HEAD = 47ff495` — **`354+` файлов**; в срезе `276c957` — `300/300`) со сьютами корневого `phpunit.xml`, запрет локальных `apps/*/phpunit*.xml*`.
3. **`03` `workspace-check` + `prod-doctor`** — проверка AST-метрик сервис-провайдеров (`CC <= 3` на метод, `0` БД/сети/`env()` в `register()`, `<= 60` императивных инструкций, потолок `160` LOC вместо `80`) + `prod-doctor --strict-compose` (поиск `minio/minio` ограничен прод-путями `apps/`, `deploy/`, `docker/`, `compose.prod.yaml`, `.github/workflows/`; проверка PHP `>= 8.6`, `session.upload_progress.enabled = 0`, `pm.max_requests ∈ [250..2000]`, `ConnectionHygieneMiddleware`).
4. **`04` `composer-deps`** — `shipmonk/composer-dependency-analyser ^1.8.4` (`0` теневых и неиспользуемых зависимостей).
5. **`05` `deptrac-arch`** — Deptrac `^3.0` (`tools/deptrac/layers.yaml`, флаги `--report-uncovered --fail-on-uncovered`) по 16 слоям и группам `Modules`, `Verticals`, `Apps`, `Packages`, `VendorDomainPackages`.
6. **`06` `phpstan-and-facts`** — PHPStan `2.3.7` L8/L9 (0-baseline + 10 правил) + 9 AST-коллекторов + JCS-синхронизация и SHA-256 сверка всех 6 `ast-facts/*.json` (`facts-check` через `.build/ast-facts-verify/`).
7. **`07` `contract-parity`** — `oasdiff breaking` (N−1 сравнение), Opis JSON Schema `^2.6`, MCP `2026-03-26` (W9 сверка 1:1) и `tools/bin/impact` (`CallEdge` + `modules.json`).
8. **`08` `unit-tests-100pct`** — 100% unit-сьютов в sinkhole `TestEnvironment` (`0` DB/Net, `enforceTimeLimit` `2s`).
9. **`09` `db-template-and-rls`** — `tools/bin/db prepare-template` + `CatalogVerifier` (`V1–V8`) + `RoleMatrixVerifier` + `provision-sim` (`account:<uuid>`).
10. **`10` `live-tests-100pct`** — кумулятивный прогон **100% из `354+` `*Test.php`** (`0` skipped/incomplete/risky/warnings) на параллельном PG 19 `WAL_LOG`.
11. **`11` `compliance-and-security-suites`** — 4 Contract Compliance Suites (`ModuleComplianceSuite`, `VerticalComplianceSuite`, `McpOperationParityTest`, `FlsAntiOracleTestCase`) + `TenantLeakCanaryTest` + `PiiScrubberComplianceTest` + `schedule:list --json` (`onOneServer === true`).
12. **`12` `evidence-attest`** — компиляция `capabilities.lock.json` (`evidence_tier` 1→5) + **in-toto Statement v1** → **RFC 8785 (JCS)** → **DSSE v1.0 PAE** → **Ed25519** (`release-receipt.dsse.json`), плюс в `--mode=nightly` (`<= 20 мин`): 20-conn PG 19 stress (`tests/Nightly`), Fault Matrix `F01–F15`, KnowKit backpressure, MCP Indirect Prompt Injection Red-Team, `verify-oci-attestations.sh`.

- **Профили запуска:** `pr-fast` (`< 120 с`, шаги `01–08` + `impact`), `full` (`< 5 мин`, шаги `01–12`), `nightly` (`<= 20 мин`, `full` + нагрузочный и Red-Team квалификационный блок).

#### 2.2. 100% покрытие `*Test.php` и параллельный PG 19 без `pg_advisory_lock`
- **Корневой `phpunit.xml` (удалены все 6 `apps/*/phpunit-unit.xml`):** непересекающиеся сьюты `unit-packages`, `unit-modules`, `unit-apps`, `unit-tools`, `integration-packages`, `integration-modules`, `feature-apps`, `integration-tools` (+ `nightly-stress` в `tests/Nightly`).
- **Жёсткие атрибуты PHPUnit (`13.4.8` / переходный `12.5.11` с выровненным XSD):** `failOnEmptyTestSuite="true"`, `failOnSkipped="true"`, `failOnIncomplete="true"`, `failOnRisky="true"`, `failOnWarning/Notice/Deprecation/PhpunitDeprecation="true"`, `enforceTimeLimit="true"` (`2s` / `15s` / `60s`), вывод `junit.xml` + `otr.xml`.
- **Изоляция ParaTest (`^7.30.0` / `^7.17.0`) на PG 19:**
  - До старта воркеров `tools/bin/db prepare-template` собирает `template_flexcrm_<hash>` под `flexcrm_migrator`, создаёт непривилегированную роль `flexcrm_app` (`NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS`, DML без `TRUNCATE`), прогоняет `VACUUM FREEZE ANALYZE` + `CatalogVerifier V1–V8`, удаляет старые `flexcrm_w_%` (`> 30 мин`), закрывает сессии (`pg_terminate_backend`) и ставит `IS_TEMPLATE = true ALLOW_CONNECTIONS = false`.
  - Каждый воркер по `TEST_TOKEN` в autocommit клонирует `CREATE DATABASE flexcrm_w_<token>_<slot> TEMPLATE template_flexcrm_<hash> STRATEGY = WAL_LOG`, подключается под `flexcrm_app`, после завершения делает `DROP DATABASE IF EXISTS ... WITH (FORCE)` (`max_prepared_transactions = 0`).
  - 10 SQLite-тестов и `TenantTxIsolationOrderLivePgTest` переведены на PG 19 с `#[RequiresLiveResource(LiveResource::Postgres19)]` → при отсутствии БД падает `LiveResourceUnavailableDefectException` (никаких skip).

#### 2.3. PHPStan `2.3.7` Level 8/9 + 10 архитектурных правил (`0-baseline`)
- **4-шаговый подъём L5 → L8/L9:** включение `tests/` в `paths`, `phpstan/phpstan-phpunit ^2.0.13`, `larastan/larastan ^3.13` (`checkOctaneCompatibility: true`, `checkModelProperties: true`, `noEnvCallsOutsideOfConfig: true`), `rector/rector ^2.8` (PHP 8.6), `phpstan/phpstan-strict-rules ^2.0.12`, **`Level 8`** (`reportUnmatchedIgnoredErrors: true`) на весь монорепозиторий и **`Level 9`** на `packages/*` и слои `Domain`/`Contracts`.
- **10 кастомных правил (`tools/phpstan/Rules/*`, все с `RuleErrorBuilder->identifier(...)`, `0-baseline`):**
  1. `NoControllerInInfrastructureRule` (`flexcrm.arch.noControllerInInfra`): бан `Controller|Route|Request|McpToolContributor` в `*\Infrastructure\*`.
  2. `NoRawProblemExceptionRule` (`flexcrm.arch.noRawProblemException`): все `*Problem` обязаны наследовать `DomainProblem`.
  3. `NoHardcodedRoleSlugRule` (`flexcrm.arch.noHardcodedRoleSlug`): бан `'company_owner'`, `'company_admin'`, `'super_admin'`, `'account_owner'` вне `#[RoleBootstrapSeeder]`.
  4. `NoHardcodedEntityTypeListRule` (`flexcrm.arch.noHardcodedEntityTypes`): бан литеральных массивов/`match` из `>= 2` слагов сущностей вне `EntityTypeContributor`.
  5. `NoFloatInMoneyOrSchemaRule` (`flexcrm.arch.noFloatInMoneyOrSchema`): бан `float` (native/PHPDoc, через `TypeTraverser`) в DTO денег/квот/тарифов/схем.
  6. `NoDirectSplAutoloadRule` (`flexcrm.arch.noDirectSplAutoload`): бан `spl_autoload_(un)register`.
  7. `NoGlobalNamespaceClassRule` (`flexcrm.arch.noGlobalNamespaceClass`): бан неанонимных классов без namespace.
  8. `NoS17BusinessLiteralsInPackagesRule` (`flexcrm.arch.noS17InPackages`): бан продуктовых литералов (`crm_`, `msg_`, `feed_`, `deal`, `hotel`, `clinic`, `construction`, `FlexCrm\Modules\`, `FlexCrm\Verticals\`, а также `flexcrm`, `company_id`, `vaulter`, `comms`, `cns`, `aifina` по `S17`) в `packages/{kernel,wire,outbox,runtime,testing}/src/`.
  9. `RequireAppSeatOnVerticalEntrypointRule` (`flexcrm.arch.verticalRequiresAppSeat`): обязательный `#[RequiresAppSeat]` на контроллерах/Wire/MCP в `FlexCrm\Verticals\*`.
  10. `BanMarkTestSkippedAndSqliteRule` (`flexcrm.qa.noSkipOrSqlite`): бан `markTestSkipped()`, `markTestIncomplete()` и `'sqlite'|':memory:'|'pdo_sqlite'` в `tests/`.

#### 2.4. 9 AST-коллекторов, `ExportAstFactsRule` и `PgTableReferenceScanner` (`S14`)
Все 9 коллекторов переведены на PHPStan 2.3 `Scope&DependencyTracker` (`trackFileDependency` на манифесты) + `ManifestsResultCacheMetaExtension`:
1. **`CallEdgeCollector`:** замена regex `~/modules/(?:[^/]+)/([^/]+)/~` на `ManifestPathResolver` (longest-prefix по `modules.json` после выравнивания 2-уровневых модулей); незарегистрированный путь → `unregistered_module_path`.
2. **`SqlTableAccessCollector`** *(бывш. `EloquentTableAccessCollector`)*: перехват `Model::$table`, `DB::table/from`, `Builder::join*`, `DB::select/selectOne/scalar/cursor/insert/update/delete/statement/unprepared/raw`, `ConnectionInterface::*`, `PDO::prepare/query/exec`; разрешение строк через `Type::getConstantStrings()` + `InterpolatedString`/`Concat` → `PgTableReferenceScanner::scan()`; неразрешимый SQL → fail-closed `dynamic_sql_unverifiable: true`.
3. **`RlsMigrationCollector`:** сканирует `database/migrations/*` и `*Schema`/`SchemaInstallerInterface` (вкл. `AuditSchema::install()`); парсит `String_`, `InterpolatedString`, `foreach`; фиксирует усиления (`ENABLE_RLS`, `FORCE_RLS`, `CREATE_POLICY`) и ослабления (`DISABLE_RLS`, `NO_FORCE_RLS`, `DROP_POLICY`, `BYPASSRLS`).
4. **`McpToolBindingCollector`:** `#[ExposeMcp]`, `McpToolContributor`, `OperationDefinition`; JCS SHA-256 `contract_hash` по дереву DTO, 1:1 сверка W9 с `mcp-tools.json`, JSON Schema 2020-12 и annotations (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`).
5. **`TariffGateCollector`:** `#[RequiresTariffFeature]`, `#[RequiresQuota]`, `#[RequiresAppSeat(slot: ...)]`.
6. **`AzGuardPermissionCollector`:** `#[RequiresPermission]` и вызовы AzGuard против `contracts/<cell>/permissions.json`.
7. **`CapabilityUseCollector`:** `#[ProvidesCapability('id')]` (prod) + `#[CoversCapability('id', mode: EvidenceMode::*)]` (`tests/`).
8. **`ContainerPortBindingCollector`:** биндинг порта модуля $M$ строго внутри $M$; отсутствие мутабельного request-state в `singleton()`.
9. **`WireHandlerBindingCollector`:** маршрутизация и идемпотентность подписчиков относительно `contracts/<cell>/asyncapi.yaml`.

- **`ExportAstFactsRule`:** исправлен `ownsPrefix` → `ownsTableStrict` (`in_array($table, owned_tables)` или `$table === $p || str_starts_with($table, $p . '_')`), инициализация всех 6 клеток из `cells.json` (раздельная генерация `messenger.json` и `feed.json`), защита от PHPStan Issue `#15659` (запись на диск только при `FLEX_EXPORT_AST_FACTS=1`, `!$node->isOnlyFilesAnalysis()` и полноте маркеров всех 6 клеток).
- **`PgTableReferenceScanner` (`packages/kernel`, чистый PHP 8.6 без C-ext `libpg_query`):** однопроходный лексер — отсекает `--`, вложенные `/* /* */ */`, `'...'` (`''`, `E'\\'`), `$$...$$`/`$tag$...$tag$`; pre-pass вычитает имена CTE (отличая `WITH RECURSIVE` от `WITH CHECK`/`WITH TIME ZONE`/`WITH ORDINALITY`), но сканирует тела CTE (вкл. пишущие `WITH ... AS (DELETE FROM ...)`); стек скобок подавляет ложные `FROM` в `EXTRACT/TRIM/SUBSTRING/OVERLAY/POSITION/IS [NOT] DISTINCT FROM`; фильтрует SRF (`unnest`, `generate_series`, `jsonb_*`) и системные схемы; классифицирует `WRITE` (`INSERT/UPDATE/DELETE/MERGE/COPY`, не путая с `FOR UPDATE` / `ON UPDATE`), `DDL` (`CREATE/ALTER/DROP/LOCK/TRUNCATE`), `READ` (`FROM` со списками через запятую, `JOIN`, `USING`, `REFERENCES`).

#### 2.5. Deptrac 3.0, автономный `tools/composer.json` и `evidence_tier`
- **`tools/composer.json` + `tools/composer.lock`** (`config.platform.php = "8.6.0"`, `allow-plugins: false`): удаляет `packages/kernel/vendor/`, переводит `Makefile` и `compose.scenarios.yaml` на `php8.6` и `tools/vendor/bin/*`. Включает `phpstan/phpstan 2.3.7`, `larastan ^3.13`, `deptrac ^3.0`, `shipmonk/composer-dependency-analyser ^1.8.4`, `rector ^2.8`, `nikic/php-parser ^5.9`, `opis/json-schema ^2.6`, `phpunit ^13.4.8` + `paratest ^7.30.0` (или `12.5.11` + `7.17.0`).
- **Deptrac 3.0 (`tools/deptrac/layers.yaml`, `--report-uncovered --fail-on-uncovered`):** 16 слоёв (`SharedContracts`, `ChassisKernel`, `ChassisRuntimeWireOutbox`, `ChassisTesting`, `AxiomaSdk`, `Module{Contracts,Domain,Application,Infrastructure,Presentation}`, `Vertical{Contracts,Domain,Application,Infrastructure,Presentation}`, `AppCompositionRoot`, `FrameworkAndVendor`) + автогенератор изоляции по `modules.json` для `Modules`, `Verticals`, `Apps`, `Packages`, `VendorDomainPackages`. Удаляется прямая связь `apps/feed → modules/messenger` (перевод на `FlexCrm\Contracts\Messenger\*` + `packages/wire`) и хак `CellAssertions.php:51-55`.
- **Ранги `evidence_tier` (1→5) в `capabilities.lock.json`:** `1` (`declared_in_catalog`) → `2` (`contract_locked`) → `3` (`bound_live`, `0` достижимых `NotImplementedProblem`) → `4` (`tested_with_double`, `otr.xml`, `0` skip) → `5` (`verified_in_live_env`, PG 19 + `V1–V8` + Redis 7 + S3).

### 3. Отвергнутые альтернативы
1. **Локальные `apps/*/phpunit-unit.xml` и выборочный запуск 52 тестов:** отвергнуто — создаёт слепые зоны и дублирует прогон шасси ×6.
2. **SQLite `:memory:` в тестах и `markTestSkipped()`:** отвергнуто (`S18`) — маскирует баги PG 19 RLS, типов и транзакций.
3. **Сессионный `pg_advisory_lock(..., 0)` в параллельных тестах:** отвергнуто (`S09`) — заменено на клонирование `STRATEGY = WAL_LOG` на токен воркера ParaTest.
4. **Использование PHPStan baseline для новых архитектурных правил или C-extension `libpg_query` в AST:** отвергнуто — `0-baseline` обязателен; `PgTableReferenceScanner` работает на чистом PHP 8.6 без внешних бинарных зависимостей.
5. **Ослабление `service_provider_max_loc` или переписывание провайдеров ради счётчика строк:** отвергнуто в пользу AST-метрик сложности и запрета I/O в `register()`.

### 4. Тесты и верификация
- **100% исполнение `*Test.php` (`354+` на `HEAD` / `300` на срезе `276c957`):** проверка через `OrphanedTestFileCheck` + `junit.xml` + `otr.xml` (`0` skipped, `0` incomplete, `0` risky).
- **4 Contract Compliance Suites (`packages/testing/src/Compliance/`):**
  - `ModuleComplianceSuite` (12 модулей).
  - `VerticalComplianceSuite` (наследует `ModuleComplianceSuite`: 100 базовых + 10 construction / 2 accounting / 15 hotels, `AppSeatQuotaExceededProblem`, Ed25519-снапшот тарифа, отключение `ExtensionRef`).
  - `McpOperationParityTest` (6 клеток, профиль MCP `2026-03-26`, `structuredContent` + `TextContent` + `isError: true`).
  - `FlsAntiOracleTestCase` (6 анти-оракульных векторов: Projection, Filter, Sort, Aggregate/Search, Write/Constraint `403` без утечки `23505`/`23503`, AI/RAG Context).
- **Поэтапное внедрение (6 атомарных PR из О16):** PR1 (тулчейн/3 гейта) → PR2 (плоские модули/Deptrac) → PR3 (9 коллекторов/`PgTableReferenceScanner`/`V1–V8`) → PR4 (100% тестов/PG template) → PR5 (10 правил/PHPStan L8/L9) → PR6 (Compliance Suites/DSSE).

---

## ADR-N36 — Production Runtime: 6 `<cell>-scheduler`, `cell-slim` / `cell-files-heavy` Dockerfile, 4-контурная сеть, PgBouncer `1.26.1` и квалификация `pm.max_requests` (`1 -> 950..1050`)

### 1. Контекст
- На `HEAD` в продакшене действовал временный workaround `pm.max_requests = 1` (контракт `axiomasoft/tenant` против межтенантных утечек), который на 8-ядерном узле режет пропускную способность с **~940 RPS до ~491 RPS** (−47.8%) из-за респауна процесса и полного `php_request_shutdown()` на каждом запросе. Однако слепое включение `pm.max_requests = 1000` без стендовой проверки отравления воркера несет риск межтенантной утечки (`CF-20`).
- В `compose.prod.yaml` отсутствовали планировщики (терялись 9 регламентных джобов), единый образ весил ~2.26 ГБ, `libreoffice-*-nogui` дублировался, сетевые контуры не изолировали БД от edge/egress, а старые версии PgBouncer `< 1.26.1` и Nginx `<= 1.29` имели критические CVE (`CVE-2026-107350`, `CVE-2026-107349/48`, `CVE-2026-123007`).

### 2. Контракты и архитектура

#### 2.1. Двухступенчатая квалификация `pm.max_requests` (`1 -> 950..1050`) и 6 инвариантов гигиены
- **Правило допуска (`CF-20`):** сохранять `pm.max_requests = 1` до зелёного прохождения интеграционного стенда **`FpmPoisonReplacementTest`** под живым PHP-FPM master и `axiomasoft/tenant` (доказательство физической смерти отравленного дочернего PID и отсутствия утечек между тенантами A/B). После прохождения включается джиттер в `entrypoint-prod.sh`: `FPM_MAX_REQUESTS=$((950 + RANDOM % 101))` (**`950..1050`**), дающий **+91.6% RPS** и в 1000× меньше `fork()`.
- **Пулы FPM (`zz-flexcrm-prod.conf`):**
  - `pm = static`: `central-http` (16 / 1024M), `crm-http` (40 / 2176M), `files-http` (24 / 1408M), `messenger-http` (32 / 1792M).
  - `pm = dynamic`: `feed-http`, `ai-http` (`max_children=20, start=6, min=4, max=10` / 1152M).
  - Таймауты: `process_control_timeout = 25s`, `request_terminate_timeout = 30s`, `request_slowlog_timeout = 5s`.
  - Circuit breaker `ReverbRealtimePublisher` вынесен в **APCu SHM** (`SystemSharedState`; прямой `apcu_*` в доменном коде запрещён); `JcsCanonicalizer` переписан без `ini_set('serialize_precision', ...)` (зафиксировано `php_admin_value[serialize_precision] = -1`); `TestGuardConfig` и `LaravelDestructiveGuard` отключаются при `APP_ENV === 'production'`.
- **6 инвариантов гигиены процесса (закрывают 10 физических векторов утечек в FPM):**
  1. `PDO::ATTR_PERSISTENT => false` + Redis `persistent => false` (префикс `acc:{account_id}:`) во всех 6 клетках.
  2. Неизменяемые `php_admin_value`/`php_admin_flag`: `session.upload_progress.enabled=off`, `fatal_error_backtraces=0`, `memory_limit=256M`, `opcache.validate_timestamps=0`, `opcache.protect_memory=1`, `zend.exception_ignore_args=On`, `LC_ALL=C.UTF-8`.
  3. Запрет мутаций процесса в `zz-flexcrm-prod.conf` (**строго только для FPM**, не для CLI — `C10`): `disable_functions = ini_set,ini_alter,putenv,apache_setenv,register_tick_function,dl,exec,passthru,shell_exec,system,popen,proc_open,pcntl_exec`.
  4. `ConnectionHygiene::assertIdle($app)`: проверка отсутствия активного фрейма `SafeTenantRuntime` и открытых транзакций (`transactionLevel() > 0` или `$pdo->inTransaction()`), иначе `RuntimePoisonedException`.
  5. `ConnectionHygiene::resetAll($app)`: `forgetScopedInstances()`, принудительный `rollBack(0)` + `DB::purge($name)`, дренаж `while (openssl_error_string() !== false) {}`, рекурсивная зачистка `/tmp/req_<128bit_hex>` (`0700`), проверка `getcwd()` и `umask()`.
  6. Контролируемый **`exit(75)` (`EX_TEMPFAIL`)** после `fastcgi_finish_request()` в `finalizeRequestOrExit75()` исключительно при `RuntimePoisonedException` / ошибке очистки (клиент не получает `502 Bad Gateway`, FPM-мастер немедленно заменяет воркер).

#### 2.2. 6 `<cell>-scheduler`, воркеры, Edge Proxy и 4-контурная Zero-Trust сеть
- **Принцип `1 процесс = 1 контейнер` (`S10`):** у 100% сервисов `read_only: true`, `cap_drop: [ALL]`, `no-new-privileges:true`, `pids_limit: 256`, `deploy.resources.limits`, раздельные Liveness и Readiness `healthcheck:`.
- **6 отказоустойчивых планировщиков `<cell>-scheduler` (`php artisan schedule:work`):**
  - Восстанавливают все 9 регламентов (`outbox:reconcile`, `audit:partitions:ensure`, `audit:merkle:seal`, `files:gc:sweep`, `notifications:consume`, `comms:intents:reconcile`, `comms:webhooks:*`, `comms:erasure:advance`, `social:events:consume`; потоковые `FencedConsumer` выносятся в отдельные воркеры или 50s-батчи с `withoutOverlapping(2)`).
  - В `packages/runtime`: **`Schedule::alwaysOnOneServer()`** + **`Schedule::useCache('redis_locks')`** при дефолтном `CACHE_STORE=redis` (куда пишет `schedule:interrupt`); каждый `Schedule::call` обязан иметь `->name('...')` (проверяется через `schedule:list --json`).
- **Очереди и пробы:**
  - `6x <cell>-worker-fast` (`acl,wire-intents,outbox,notifications`, `--timeout=25`, `stop_grace_period: 35s`) + `files-worker-heavy` / `ai-worker-heavy` (`--timeout=120`, `stop_grace_period: 135s`).
  - Liveness: `php-fpm-healthcheck` (`/fpm-ping`); Readiness: через `edge-proxy` `GET /ready` (`/tmp/draining` + PgBouncer + Redis, кэш APCu 2 с); воркеры/планировщики: `ProgressHeartbeat` (`/tmp/heartbeat.<role>.json` раз в 10 с) + `artisan runtime:progress-check <role> --max-age=45|75|150`; Reverb (`CF-13`): `/up` + контроль `/apps/{appId}/channels`.
  - `agent-hub` (Rust + `bwrap`): `cap_drop: [ALL]`, узкий `seccomp:./docker/seccomp/agent-hub-bwrap.json` (unprivileged userns), `BWRAP_BIND_EXISTING_PROC=true` (`--bind /proc /proc`).
- **Edge Proxy (Caddy `2.9+` с `caddy-ratelimit`; либо Envoy `1.36+` для multi-node):**
  - TLS 1.3, прямой FastCGI на `<cell>-http:9000`, жёсткий `404` RFC 9457 на `/internal/*`, `/fpm-status*`, `/fpm-ping*`, `/metrics*`.
  - Rate-limit: `auth` `20 req/min`, `api`/`mcp` `600 req/min`; лимиты тела: JSON API `8MB`, `/mcp` `4MB`, TUS `/api/v1/files/tus/*` `10GB` потоково (`flush_interval -1`).
  - L7 sticky routing (HRW consistent hash): `/collab/docs/*` → `vaulter-collab-hub:1234` (`docId`/`X-Document-Id`); `/collab/sheets/*` → `vaulter-sheets-realtime:3000` (`unitId`/`X-Unit-Id`). Все ошибки — `application/problem+json`.
- **4-контурная Zero-Trust сеть:**
  1. `net-edge` (`internal: false`): только `edge-proxy`.
  2. `net-mesh` (`internal: true`): `6x <cell>-http`, `reverb`, `vaulter-collab-hub`, `vaulter-sheets-*`, `agent-hub`, `knowkit-docling`, `otel-collector`.
  3. `net-data` (`internal: true`, `0` выхода в интернет): `schedulers`, `workers`, `pgbouncer`, `postgres:19.0`, `redis:7.4`, `clamav:1.5.5` (+ `http`/collab на порт `pgbouncer:6432`).
  4. `net-egress` (`internal: false`): только `proxyma` (L7 allowlist proxy `:3128` для `agent-hub` и webhook-воркеров) и `clamav-freshclam`.
  - Физическое разведение секретов и ролей: `/run/secrets/messenger` ≠ `/run/secrets/feed`.

#### 2.3. `docker/app.Dockerfile` (`cell-slim` vs `cell-files-heavy`) и Supply-Chain (`S16`)
- **7 стадий:** `base-php` → `artifact-fetcher` → `frontend-builder` (Node `26.13.1` не попадает в prod) / `composer-prod` (`--no-dev --classmap-authoritative`, 0 `tools/`/`phpunit`) → **`cell-slim`** (**~515 МБ**, −77% от ~2.26 ГБ; 19 из 20 PHP-сервисов) → **`cell-files-heavy`** (**~1.31 ГБ**; **единственно `files-worker-heavy`**) + `dev-tools`.
- **Чистота и изоляция сборки:** позитивный `ALLOWED_MODULES` из корневого `modules/` (`C9`, `messenger` и `feed` не пересекаются); удаление `curl` из `cell-slim`; `UID/GID 10001:10001`; `STOPSIGNAL SIGQUIT` для FPM (`SIGTERM` для CLI heavy). В `cell-files-heavy` удалён дубль `apt libreoffice-*-nogui`: оставлена **1 копия** `/opt/libreoffice26.2/program/soffice` из `.deb` (`LibreOffice_26.2.7.2_Linux_x86-64_deb.tar.gz`) + `/usr/local/bin/typst` (`0.13.1`), запуск с `-env:UserInstallation=file:///tmp/lo_${JOB_UUID}`.
- **Supply-Chain (`docker/artifacts.lock` + `verify-oci-attestations.sh`):**
  - Скачивание строго по `curl --proto '=https' --tlsv1.3` + `sha256sum -c` (зафиксированные digest/SHA-256 для `php:8.6-fpm-trixie`, `node-v26.13.1`, `postgres:19.0-trixie`, `pgbouncer-1.26.1.tar.gz`, `clamav:1.5.5-debian13-slim`, `redis:7.4-bookworm`, плюс `LO_SHA256`, `TYPST_SHA256`, `COMPOSER_SHA256`).
  - `verify-oci-attestations.sh`: `crane digest --platform` → `cosign verify` + `verify-attestation --type slsaprovenance1` + `--type cyclonedx` с локальным `--trusted-root` + отказ при наличии `phpunit/phpstan/psalm` в SBOM.

#### 2.4. PgBouncer `1.26.1`, `DatabaseConfigFactory`, Graceful Shutdown и 152-ФЗ OTel
- **PgBouncer `>= 1.26.1`:** `pool_mode = transaction`, wildcard `* = host=postgres port=5432`, `auth_type = scram-sha-256` (`auth_query`), TLS 1.3 (`server_tls_sslmode = verify-full`), `max_prepared_statements = 200`, пустой `server_reset_query =` (`SET LOCAL` сбрасывается сам), `pool_idle_timeout = 300`, `autodb_idle_timeout = 600`, `server_idle_timeout = 45`, `idle_transaction_timeout = 15`, `transaction_timeout = 60`, `query_wait_timeout = 15`. Квоты `max_user_connections` по ролям; rolling-рестарт через `so_reuseport = 1` + `[peers]` (вместо удалённого `-R`).
- **Сайзинг (`SV_Cap <= 85%` от PG `max_connections`):** `100 БД` → 1 PgB, `max_client_conn=1500`, `SV_Cap 170 / PG 200` (32 ГБ RAM, 8 vCPU); `1 000 БД` → 2 PgB, `max_client_conn=4000`, `SV_Cap 340 / PG 400` (`central:15, crm:55, files:28, messenger:37, feed:18, ai:17` ×2; 96 ГБ RAM); `5 000 БД` → 4 PgB или 2 шарда × 2500, `max_client_conn=10000`, `SV_Cap 680 / PG 800` (256 ГБ RAM).
- **PG 19 `postgresql.conf`:** `jit = off`, `default_toast_compression = lz4`, `ssl_min_protocol_version = 'TLSv1.3'`, `log_lock_waits = on`, `idle_in_transaction_session_timeout = '15s'`, `max_locks_per_transaction = 512` (`C6`).
- **`DatabaseConfigFactory::make($cell)` (`packages/runtime`):** `PDO::ATTR_PERSISTENT => false`, `PDO::ATTR_EMULATE_PREPARES => false`, `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true`, `sslmode=verify-full`; 3 коннекта: `control`, `tenant` (`pgbouncer:6432`), `pgsql_direct` (`postgres:5432` под `<cell>_migrator`).
- **Graceful Shutdown:** `*-http`: `touch /tmp/draining` (`/ready` → `503`, пауза `5 с`) → **`SIGQUIT`**; `*-scheduler`: `schedule:interrupt` + `$schedule->hasBeenInterruptedSince($startedAt)` → `SIGTERM`; `FencedConsumer`: `pcntl_async_signals(true)` + синхронный `DELETE FROM worker_leases` в `finally`; `vaulter-collab-hub` (Hocuspocus v4): `isDraining=true` → `await loadingDocuments` → закрытие pending-сокетов `1001 Going Away` → `await server.destroy()`.
- **152-ФЗ OTel / Monolog & 16 SLO:** OTLP gRPC `:4317` → `otel-collector-contrib` → VictoriaMetrics + VictoriaLogs/Loki + Grafana Tempo; 7-hop `traceparent` + `baggage` (`SpanLink` в consumer-спане, `opentelemetry-sqlcommenter` в PG 19); 2-эшелонный PII Scrubber (in-process `AiPiiMap::__debugInfo()` + Monolog Scrubber → collector `redaction/152fz` с `hmac-sha256` и RE2-масками РФ ПДн); 16 multi-window multi-burn-rate SLO (`14.4x` / `6x`).

### 3. Отвергнутые альтернативы
1. **Слепое переключение `pm.max_requests = 1000` без теста отравления воркера:** отвергнуто (`CF-20`).
2. **PgBouncer `< 1.26.1` и `pool_mode = session` / `PG LISTEN/NOTIFY`:** отвергнуто (уязвимости SCRAM wildcard bypass `CVE-2026-107350` / DoS `CVE-2026-107349/48`; `LISTEN/NOTIFY` несовместим с transaction mode, выбран Laravel Reverb + Redis Streams `CF-13`).
3. **Nginx `<= 1.29` в роли Edge Proxy и Nginx внутри PHP-контейнеров:** отвергнуто (5 RCE вкл. `CVE-2026-123007`, лишний слой в контейнере).
4. **Тяжёлый монолитный образ ~2.26 ГБ с LibreOffice + Node.js во всех 20 сервисах и инвертированный фильтр `find ! -name`:** отвергнуто — раздувает поверхность атак (`S10`) и рискует смешением модулей `messenger`/`feed`.
5. **Typst `0.14.0–0.14.1`:** отвергнут из-за уязвимости `wasmi` UAF (зафиксирован `0.13.1`).
6. **Общий `disable_functions` для FPM и CLI:** отвергнут (`C10`) — ломает `soffice`/`typst` и `pcntl_async_signals`.

### 4. Тесты и верификация
- **`FpmPoisonReplacementTest` (обязательный gate для `CF-20`):** интеграционный тест под живым PHP-FPM master + `axiomasoft/tenant`, моделирующий отравление дочернего воркера (открытая транзакция / активный tenant frame), проверяющий отдачу корректного ответа до `fastcgi_finish_request()`, контролируемый `exit(75)`, физическую смену PID дочернего процесса и отсутствие утечки состояния на запросе следующего тенанта B.
- **5 CI-гейтов Runtime/Observability:** `prod-doctor --strict-compose`, `phpstan-runtime-hygiene.neon`, `schedule:list --json` (`onOneServer === true`), `TenantLeakCanaryTest + PiiScrubberComplianceTest`, `DockerHardeningSmokeTest + verify-oci-attestations.sh`.

---

## ADR-N37 — Протокол механического исполнения роя без дрейфа (`§0..§6`), быстрые локальные проверки, таймауты и кросс-провайдерное ревью

### 1. Контекст
При масштабировании реализации крупного монорепозитория (6 макро-клеток, `modules/<cell>/<Module>`, `354+` тестов, строгий `S17` и multi-schema RLS) через параллельный рой быстрых/экономичных исполняющих моделей (`Hydrogen / Sol`) без жёстких границ возникают три системных сбоя:
1. **Дрейф области (scope drift):** исполнитель начинает рефакторить смежные модули или менять контракты за пределами своего шага, создавая конфликты слияния.
2. **Таймауты и зацикливание на тяжёлых проверках:** запуск полного интеграционного `gate` на каждом промежуточном редактировании блокирует быстрые итерации и срывает лимиты времени задачи.
3. **Односемейственная слепота:** проверка кода той же моделью, которая его сгенерировала, пропускает систематические галлюцинации и нарушения инвариантов.

### 2. Контракты и архитектура
По зафиксированным нормам [DECISIONS.md](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) (раздел `ADR-N37`) и [AGENTS.md](file:///home/vostrikov/projects/flexcrm/AGENTS.md) (`S00`) действуют следующие правила:

1. **Жёсткий формат карточек задач `§0..§6` (контракт для механического исполнения):**
   - **`S00` Lock task scope and require nonempty evidence:** область каждой карточки жёстко запечатана до начала правок, а принятие задачи без непустых доказательств прогона запрещено.
   - **`§1` (таргетированные источники):** исполнитель читает строго указанные в карточке целевые файлы и срезы контекста (`tools/bin/ctx locate`, `tools/bin/ctx slice <Module> --compact`), не выгружая нерелевантный монорепозиторий в контекстное окно.
   - **`§2` (закрытый пофайловый write set):** явный исчерпывающий список файлов с разрешёнными операциями **`CREATE / EDIT / MOVE / DELETE`**. Любое изменение файла вне `§2` запрещено.
   - *Примечание о границах данных:* в [DECISIONS.md](file:///home/vostrikov/projects/flexcrm/plan-new/DECISIONS.md) и [09-synthesis-migrations-ci-prod-runtime.md](file:///home/vostrikov/projects/flexcrm/plan-new/artifacts/09-synthesis-migrations-ci-prod-runtime.md) зафиксированы структура `§0..§6`, роль `§1` и закрытого списка `§2` (`CREATE / EDIT / MOVE / DELETE`), однако поименные заголовки секций `§0`, `§3`, `§4`, `§5`, `§6` в этих двух файлах не расписаны (требуется чтение самих файлов карточек/спецификации роя вне ограничения текущего запроса).
2. **Разделение контуров проверки по времени отклика:**
   - **Во время кодинга (внутри цикла исполнителя):** допускаются только **быстрые локальные проверки `< 2s`** (точечный синтаксис/типы/unit-тест из области карточки).
   - **После завершения правки:** приёмка проходит через **изолированный интеграционный контур** (`tools/bin/gate --mode=full --receipt-out=/tmp/gate.json` при наличии acceptance-инфраструктуры, либо `pr-fast` для PR).
3. **Настройка таймаутов по эмпирической ретроспективе:**
   - Лимиты времени выполнения карточек и шагов роя калибруются не «на глаз», а на основании журнала ретроспективы **`plan-retrospective-log.jsonl`**. *(Конкретные числовые значения таймаутов в `DECISIONS.md` и `09-synthesis` не приведены и берутся из `plan-retrospective-log.jsonl`.)*
4. **100% кросс-провайдерное / кросс-семейственное ревью и верификация:**
   - **Исполнители (механика):** быстрые/экономичные модели **`Hydrogen / Sol`** строго по закрытому write set `§2` карточек `§0..§6`.
   - **Ревьюеры и верификаторы:** независимые флагманские модели других семейств/провайдеров — **`Codex Astra` / `Claude Opus 5.5` / `Gemini 4 Neon`**. Ни одна карточка не принимается без кросс-семейственной проверки результата, контрактов и доказательств.

### 3. Отвергнутые альтернативы
1. **Свободные текстовые промпты без закрытого пофайлового `§2` (`CREATE / EDIT / MOVE / DELETE`):** отвергнуто — вызывает расползание правок по соседним клеткам и модулям при работе дешёвых моделей.
2. **Прогон полного `gate` (`~5 мин`) на каждой мелкой правке внутри рабочего цикла исполнителя:** отвергнуто — заменяется на быстрые локальные проверки `< 2s` + финальный изолированный интеграционный контур.
3. **Самопроверка («self-review») моделью того же семейства или приёмка без `evidence` (`S00`):** отвергнуто — обязателен 100% кросс-провайдерный аудит (`Hydrogen / Sol` → `Codex Astra / Claude Opus 5.5 / Gemini 4 Neon`) и непустые артефакты проверок.

### 4. Тесты и верификация
- **Контроль области (`S00`, `§2`):** сверка `git diff --name-status` с закрытым списком `CREATE / EDIT / MOVE / DELETE` из `§2` карточки (0 несанкционированных файлов).
- **Быстрый цикл (`< 2s`):** локальные unit/lint проверки по затрагиваемым файлам во время реализации.
- **Интеграционная и кросс-провайдерная приёмка:** прогон изолированного `tools/bin/gate` (`pr-fast` / `full`, `0` skipped из `354+` тестов, `S13`, `S18`) + независимое ревью и верификация моделью другого семейства (`Codex Astra` / `Claude Opus 5.5` / `Gemini 4 Neon`) с фиксацией результатов в `plan-retrospective-log.jsonl` и подписанной квитанции `release-receipt.dsse.json`.
