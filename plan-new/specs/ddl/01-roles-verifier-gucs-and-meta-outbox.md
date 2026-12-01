# S03.1 — 33 роли PG 19, `CatalogVerifier` V1–V8, GUC и базовые схемы `meta`/`ext`/`tenant_binding`/`integration`

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 1. Матрица 33 фиксированных ролей кластера PostgreSQL 19 и правила верификации V1–V8

### 1.1. Канонический каталог 33 ролей кластера (`ClusterRoleCatalog`)

Кластер PG 19 содержит **строго 33 фиксированные роли**:
- **30 клеточных ролей:** 6 макро-клеток (`cp`, `crm_core`, `office_files`, `messenger`, `feed`, `ai_gateway`) × 5 ролей (`owner`, `migrator`, `maintenance`, `runtime`, `worker`).
- **3 узкие служебные роли:** `org_tree_reader`, `flexcrm_archiver`, `flexcrm_replicator`.

| # | Роль PG 19 | Клетка / Контур | `LOGIN` | `INHERIT` | `REPLICATION` | `BYPASSRLS` / `SUPER` / `CREATEDB` / `CREATEROLE` | Членство (`GRANT ... TO ...`) | `search_path` (фиксированный) | Назначение и область действия |
|---:|---|---|---:|---:|---:|---|---|---|---|
| 1 | `cp_owner` | `central` (Plane 1) | `NO` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Владелец всех 9 схем `flexcrm_control` и их объектов |
| 2 | `cp_migrator` | `central` (Plane 1) | `YES` | `NO` | `NO` | `ALL FALSE` | `cp_owner (SET=true, INHERIT=false)` | `pg_catalog` | DDL-миграции `flexcrm_control` (`SET LOCAL ROLE cp_owner`), прямой порт `5432` |
| 3 | `cp_maintenance` | `central` (Plane 1) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `MAINTAIN` (`VACUUM`/`REPACK CONCURRENTLY`), ротация ключей, партиции `ai_metering` |
| 4 | `cp_runtime` | `central` (Plane 1) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | HTTP/Wire FPM `apps/central` через PgBouncer `:6432` |
| 5 | `cp_worker` | `central` (Plane 1) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Фоновые воркеры/планировщик `apps/central` (биллинг, снапшоты, `aifina`) |
| 6 | `crm_core_owner` | `crm` (Plane 2) | `NO` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Владелец `meta`, `ext`, `integration`, `org`, `access`, `settings`, `entities`, `views`, `projects`, `boards`, `smart_process`, `workflows`, `mod`, `sales`, `tasks`, `calendar`, `attendance`, `commerce`, `vert_*` + `public.tenant_binding` |
| 7 | `crm_core_migrator` | `crm` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | `crm_core_owner (SET=true, INHERIT=false)` | `pg_catalog` | DDL-миграции ядра CRM, `meta`/`integration` и вертикалей (`template_flexcrm_vN` / `acc_<hex>`) |
| 8 | `crm_core_maintenance` | `crm` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `MAINTAIN`, партиции `sales.timeline_entries` и `integration.*`, `REPACK (CONCURRENTLY)` |
| 9 | `crm_core_runtime` | `crm` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | HTTP/Wire FPM `apps/crm` через PgBouncer `:6432` |
| 10 | `crm_core_worker` | `crm` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Очереди, `WakeupDriver`, `Automation`, `Outbox`, `Workflows` `apps/crm` |
| 11 | `office_files_owner` | `files` (Plane 2) | `NO` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Владелец схемы `files` (`Vaulter*`, `Collab`, `Spreadsheets`, `DocumentTemplates`, `LegalHold`, `Erasure`) |
| 12 | `office_files_migrator` | `files` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | `office_files_owner (SET=true, INHERIT=false)` | `pg_catalog` | DDL-миграции схемы `files` |
| 13 | `office_files_maintenance` | `files` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `MAINTAIN` на схеме `files`, аудит PITR/GC |
| 14 | `office_files_runtime` | `files` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | HTTP/Wire/TUS FPM `apps/files` |
| 15 | `office_files_worker` | `files` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `files-worker-fast` (ACL sync, S3 GC, Erasure Phase 2) и `files-worker-heavy` (Typst/LO) |
| 16 | `messenger_owner` | `messenger` (Plane 2) | `NO` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Владелец схем `messenger` и `notifications` (полностью отделён от `feed`) |
| 17 | `messenger_migrator` | `messenger` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | `messenger_owner (SET=true, INHERIT=false)` | `pg_catalog` | DDL-миграции схем `messenger`, `notifications` |
| 18 | `messenger_maintenance` | `messenger` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `MAINTAIN` на `messenger`, `notifications`, очистка устаревших `wire_inbox_fences` |
| 19 | `messenger_runtime` | `messenger` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | HTTP/Wire/Reverb-auth FPM `apps/messenger` |
| 20 | `messenger_worker` | `messenger` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `FencedConsumer` (18 событий), `NotificationOutboxWorker`, `DigestMailer`, `OmnichannelEgress`, `Erasure` |
| 21 | `feed_owner` | `feed` (Plane 2) | `NO` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Владелец схем `feed` и `audit` (WORM `audit.audit_log`, Merkle, архивы) |
| 22 | `feed_migrator` | `feed` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | `feed_owner (SET=true, INHERIT=false)` | `pg_catalog` | DDL-миграции `feed` и `audit`; вне-транзакционный `DETACH PARTITION CONCURRENTLY` для `audit.audit_log` |
| 23 | `feed_maintenance` | `feed` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `MAINTAIN` на `feed`/`audit`; вызов `SECURITY DEFINER audit.ensure_partition_v1()` и `audit.assert_partition_detachable_v1()` |
| 24 | `feed_runtime` | `feed` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | HTTP/Wire FPM `apps/feed` (`SELECT`+`INSERT` на `audit.audit_log`, 0 `UPDATE`/`DELETE`) |
| 25 | `feed_worker` | `feed` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Потоки SocKit, Merkle-запечатывание (`audit:merkle:seal`), приём audit-events |
| 26 | `ai_gateway_owner` | `ai` (Plane 2) | `NO` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | Владелец схем `ai`, `ai_agt`, `ai_knk`, `ai_pxm` |
| 27 | `ai_gateway_migrator` | `ai` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | `ai_gateway_owner (SET=true, INHERIT=false)` | `pg_catalog` | DDL-миграции `ai`, `ai_agt`, `ai_knk`, `ai_pxm` |
| 28 | `ai_gateway_maintenance` | `ai` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `MAINTAIN` на `ai*`, `REPACK (CONCURRENTLY)` на HNSW `ai_knk.knk_chunks` |
| 29 | `ai_gateway_runtime` | `ai` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | HTTP/MCP/Wire FPM `apps/ai` (`/mcp`, HITL approve, PII-шлюз; только `SELECT` на `ai.ai_catalog_mounts`) |
| 30 | `ai_gateway_worker` | `ai` (Plane 2) | `YES` | `NO` | `NO` | `ALL FALSE` | — | `pg_catalog` | `ai-agent-turns`, `KnowKit` индексатор, `Proxyma` egress, `ControLLM` сверка |
| 31 | `org_tree_reader` | Service (Read-Only) | `NO` | `NO` | `NO` | `ALL FALSE` | Групповая роль без `LOGIN` (при необходимости выдаётся только узкий `EXECUTE` на `org.resolve_visible_companies_v1` / `org.v_org_tree_readonly`) | `pg_catalog` | Узкое чтение иерархии `org` без прав на запись/другие схемы (используется для интроспекции оргдерева под RLS) |
| 32 | `flexcrm_archiver` | Service (Backup/WORM) | `YES` | `NO` | `NO` | `ALL FALSE` (`pg_read_all_data` запрещён на обычных таблицах — только явный `SELECT` на отсоединённых/архивных партициях `audit` и `pg_checkpoint`) | — | `pg_catalog` | Выгрузка запечатанных партиций `audit.audit_log` в S3 Object Lock (zstd JSONL) и PITR-мониторинг |
| 33 | `flexcrm_replicator` | Service (Streaming) | `YES` | `NO` | **`YES`** | `NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS` | — | `pg_catalog` | Физическая WAL-репликация Patroni / `pg_basebackup` / Barman (0 прав на прикладные таблицы) |

> **Примечание по `org_tree_reader`:** в соответствии с правилом V1 ни одна `*_migrator` роль не является членом `org_tree_reader`. Межклеточные `runtime`/`worker` роли (`office_files_*`, `messenger_*`, `feed_*`, `ai_gateway_*`) получают **исключительно** право `EXECUTE` на `SECURITY DEFINER` функции `org.resolve_visible_companies_v1()` и `access.verify_epoch_fence_v1()` либо чтение `public.tenant_binding` (`SELECT` only), но **никогда** прямой `SELECT` по чужим доменным таблицам (`S08`, `ADR-N07`).

### 1.2. PostgreSQL 19 Bootstrap DDL всех 33 ролей кластера

```sql
-- =============================================================================
-- CLUSTER-WIDE BOOTSTRAP: 33 FIXED ROLES (PostgreSQL 19, S07, ADR-N07, ADR-N34)
-- Выполняется единожды при инициализации кластера под bootstrap-администратором.
-- =============================================================================
DO $$
DECLARE
    v_cell text;
    v_cells constant text[] := ARRAY['cp', 'crm_core', 'office_files', 'messenger', 'feed', 'ai_gateway'];
BEGIN
    FOREACH v_cell IN ARRAY v_cells LOOP
        -- 1. *_owner: строго NOLOGIN, NOINHERIT, без супер-привилегий
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_cell || '_owner') THEN
            EXECUTE format(
                'CREATE ROLE %I NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS',
                v_cell || '_owner'
            );
        END IF;

        -- 2. *_migrator: LOGIN, NOINHERIT, ровно 1 членство в *_owner с SET=TRUE, INHERIT=FALSE
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_cell || '_migrator') THEN
            EXECUTE format(
                'CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 8',
                v_cell || '_migrator'
            );
        END IF;
        EXECUTE format('GRANT %I TO %I WITH INHERIT FALSE, SET TRUE, ADMIN FALSE', v_cell || '_owner', v_cell || '_migrator');
        EXECUTE format('ALTER ROLE %I SET search_path = pg_catalog', v_cell || '_migrator');
        EXECUTE format('ALTER ROLE %I SET lock_timeout = ''2000ms''', v_cell || '_migrator');
        EXECUTE format('ALTER ROLE %I SET idle_in_transaction_session_timeout = ''30s''', v_cell || '_migrator');

        -- 3. *_maintenance: LOGIN, NOINHERIT, 0 членств от migrator (V1!), работает через GRANT MAINTAIN + SECURITY DEFINER
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_cell || '_maintenance') THEN
            EXECUTE format(
                'CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 8',
                v_cell || '_maintenance'
            );
        END IF;
        EXECUTE format('ALTER ROLE %I SET search_path = pg_catalog', v_cell || '_maintenance');
        EXECUTE format('ALTER ROLE %I SET idle_in_transaction_session_timeout = ''60s''', v_cell || '_maintenance');

        -- 4. *_runtime: LOGIN, NOINHERIT, NOBYPASSRLS, search_path = pg_catalog
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_cell || '_runtime') THEN
            EXECUTE format(
                'CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS',
                v_cell || '_runtime'
            );
        END IF;
        EXECUTE format('ALTER ROLE %I SET search_path = pg_catalog', v_cell || '_runtime');
        EXECUTE format('ALTER ROLE %I SET statement_timeout = ''15s''', v_cell || '_runtime');
        EXECUTE format('ALTER ROLE %I SET idle_in_transaction_session_timeout = ''15s''', v_cell || '_runtime');

        -- 5. *_worker: LOGIN, NOINHERIT, NOBYPASSRLS, search_path = pg_catalog
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_cell || '_worker') THEN
            EXECUTE format(
                'CREATE ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS',
                v_cell || '_worker'
            );
        END IF;
        EXECUTE format('ALTER ROLE %I SET search_path = pg_catalog', v_cell || '_worker');
        EXECUTE format('ALTER ROLE %I SET statement_timeout = ''60s''', v_cell || '_worker');
        EXECUTE format('ALTER ROLE %I SET idle_in_transaction_session_timeout = ''15s''', v_cell || '_worker');
    END LOOP;

    -- 31. org_tree_reader (NOLOGIN narrow read-only role)
    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = 'org_tree_reader') THEN
        CREATE ROLE org_tree_reader NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS;
    END IF;
    ALTER ROLE org_tree_reader SET search_path = pg_catalog;

    -- 32. flexcrm_archiver (S3 Object Lock WORM partition archiver)
    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = 'flexcrm_archiver') THEN
        CREATE ROLE flexcrm_archiver LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS CONNECTION LIMIT 4;
    END IF;
    ALTER ROLE flexcrm_archiver SET search_path = pg_catalog;
    ALTER ROLE flexcrm_archiver SET default_transaction_read_only = on;

    -- 33. flexcrm_replicator (Physical streaming replication & Barman/pg_basebackup only)
    IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = 'flexcrm_replicator') THEN
        CREATE ROLE flexcrm_replicator LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT REPLICATION NOBYPASSRLS CONNECTION LIMIT 8;
    END IF;
    ALTER ROLE flexcrm_replicator SET search_path = pg_catalog;
END $$;
```

### 1.3. Строгие правила `CatalogVerifier` V1–V8 (CI Gate + `flexcrm:template:build`)

Все 8 инвариантов исполняются в `CatalogVerifier::verifyAllOrFail()` и `RoleMatrixVerifier::verifyFullCatalogOrFail()` **без `LIMIT 1`** на 100% пользовательских схем, таблиц, партиций, представлений, функций и ролей:

| Код | Правило | Каноническая формальная проверка (`pg_catalog`) — допустимый результат: **0 строк** |
|---|---|---|
| **V1** | **Строгий граф членства ролей (`0` `migrator ∈ maintenance`)** | Каждая `<cell>_migrator` имеет **ровно 1** запись в `pg_auth_members`: `member = <cell>_migrator`, `roleid = <cell>_owner`, `set_option = true`, `inherit_option = false`, `admin_option = false`. **0** членств `*_migrator` в `*_maintenance`, `*_runtime`, `*_worker` или чужих `*_owner`. **0** членств у `*_runtime`/`*_worker`/`*_maintenance` в `*_owner`. |
| **V2** | **Нулевые суперпривилегии и `NOBYPASSRLS`** | У всех 33 ролей `rolsuper = false`, `rolcreatedb = false`, `rolcreaterole = false`, `rolbypassrls = false`; `rolreplication = true` разрешено **строго** для `flexcrm_replicator`; `rolcanlogin = false` строго для всех `*_owner` и `org_tree_reader`. У всех 30 клеточных ролей в `pg_db_role_setting` закреплён `search_path=pg_catalog`. |
| **V3** | **Гигиена `public` и запрет `public.migrations`** | `NOT has_schema_privilege('public', 'public', 'CREATE')`. В схеме `public` разрешена **только** singleton-таблица `public.tenant_binding` (и исключительно в Plane 2 БД `acc_*` / `template_flexcrm_v*`; в `flexcrm_control` схема `public` содержит `0` таблиц). Таблица `public.migrations` категорически запрещена. |
| **V4** | **100% `ENABLE + FORCE ROW LEVEL SECURITY`** | Для **каждой** обычной и партиционированной таблицы (`relkind IN ('r', 'p')`) и **каждой** листовой партиции (`relispartition = true`) во всех пользовательских схемах (кроме системно-каталожных неизменяемых таблиц без тенант-данных `public.tenant_binding` и `entitlements.cp_catalog_*` / `cp_signing_keys` в Plane 1, где действует явный column/table REVOKE) обязаны выполняться `relrowsecurity = true AND relforcerowsecurity = true`. |
| **V5** | **4-командный InitPlan RLS + 1 `maintenance` политика (`CF-08`)** | На каждой RLS-таблице присутствуют **ровно 4 раздельные `PERMISSIVE`-политики** для рабочих ролей (`polcmd IN ('r','a','w','d')`, где `INSERT` имеет `polwithcheck IS NOT NULL`, `UPDATE` имеет `polqual IS NOT NULL AND polwithcheck IS NOT NULL`) + **1 `PERMISSIVE` политика `FOR ALL TO <cell>_maintenance USING (true) WITH CHECK (true)`** (+ опциональные 4 `RESTRICTIVE` политики для `vert_*`). Запрещены: `polcmd = '*'` для не-`*_maintenance` ролей; `polroles = '{0}'` (`TO PUBLIC`); любой вызов `current_setting(` вне некоррелированного скалярного подзапроса `(SELECT ...)`; любое упоминание префикса `'app.'` вместо `'flexcrm.'`. |
| **V6** | **`SECURITY DEFINER`, `VIEW security_invoker`, запрет сессионных блокировок (`S07`, `S09`)** | 100% `SECURITY DEFINER` функций (`prosecdef = true`) имеют в `proconfig` фиксированный `search_path=pg_catalog, <owned_schema>, pg_temp` и `REVOKE ALL ON FUNCTION ... FROM PUBLIC`. 100% `VIEW` (`relkind = 'v'`) имеют в `reloptions` `security_invoker=true`. 0 функций/триггеров содержат `pg_advisory_lock(` или `pg_advisory_lock_shared(`. |
| **V7** | **Реляционная чистота PG 19 (0 cross-schema FK, 0 float, B-Tree RLS)** | 0 `FOREIGN KEY` (`contype = 'f'`), где `connamespace <> confrelid.relnamespace`. 0 колонок типов `float4`, `float8`, `money`. 0 GiST-индексов `btree_gist` по `inet`/`cidr`. На всех доменных таблицах ведущая колонка RLS-предиката (`company_id` или `account_id`) присутствует ведущей в соответствующем B-Tree индексе. |
| **V8** | **Биекция «1 схема = 1 владелец», изоляция партиций и WORM `audit`** | Каждая пользовательская схема и 100% её объектов принадлежат строго её каноническому `<cell>_owner`. У `*_runtime`/`*_worker`: `0` прав `CREATE` на схемах, `0` прав `TRUNCATE`/`TRIGGER`/`MAINTAIN` на таблицах, `0` прав на схему `meta`, `0` прямых DML-грантов на листовые партиции (`relispartition = true`). На `audit.audit_log`: владелец = `feed_owner`, `GRANT MAINTAIN` → `feed_maintenance`, у `feed_runtime`/`feed_worker` **0** прав `UPDATE`/`DELETE`/`TRUNCATE` и активны WORM-триггеры `BEFORE UPDATE OR DELETE OR TRUNCATE`. |

#### Верификационный SQL-блок `V1–V8` (исполняется в `CatalogVerifier`)

```sql
-- V1: проверка членства migrator (ожидается 0 строк нарушений)
SELECT r_member.rolname AS member_role, r_target.rolname AS target_role,
       m.inherit_option, m.set_option, m.admin_option
FROM pg_catalog.pg_auth_members m
JOIN pg_catalog.pg_roles r_member ON r_member.oid = m.member
JOIN pg_catalog.pg_roles r_target ON r_target.oid = m.roleid
WHERE r_member.rolname ~ '_(migrator|maintenance|runtime|worker)$'
  AND NOT (
      r_member.rolname ~ '_migrator$'
      AND r_target.rolname = regexp_replace(r_member.rolname, '_migrator$', '_owner')
      AND m.set_option = true
      AND m.inherit_option = false
      AND m.admin_option = false
  );

-- V2: проверка отсутствия суперпривилегий и BYPASSRLS (ожидается 0 строк)
SELECT rolname, rolsuper, rolcreatedb, rolcreaterole, rolbypassrls, rolreplication, rolcanlogin
FROM pg_catalog.pg_roles
WHERE rolname ~ '^((cp|crm_core|office_files|messenger|feed|ai_gateway)_(owner|migrator|maintenance|runtime|worker)|org_tree_reader|flexcrm_archiver|flexcrm_replicator)$'
  AND (
      rolsuper OR rolcreatedb OR rolcreaterole OR rolbypassrls
      OR (rolreplication AND rolname <> 'flexcrm_replicator')
      OR (rolcanlogin AND (rolname ~ '_owner$' OR rolname = 'org_tree_reader'))
  );

-- V5: проверка запрета FOR ALL у runtime/worker, TO PUBLIC, app.* и голого current_setting (ожидается 0 строк)
SELECT n.nspname, c.relname, p.polname, p.polcmd, p.polroles,
       pg_catalog.pg_get_expr(p.polqual, p.polrelid) AS using_expr,
       pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid) AS check_expr
FROM pg_catalog.pg_policy p
JOIN pg_catalog.pg_class c ON c.oid = p.polrelid
JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname NOT IN ('pg_catalog', 'information_schema', 'ext')
  AND (
      p.polroles = ARRAY[0::oid]
      OR (p.polcmd = '*' AND NOT EXISTS (
          SELECT 1 FROM unnest(p.polroles) r_oid
          JOIN pg_catalog.pg_roles r ON r.oid = r_oid
          WHERE r.rolname ~ '_maintenance$'
      ))
      OR coalesce(pg_catalog.pg_get_expr(p.polqual, p.polrelid), '') ~ '''app\.'
      OR coalesce(pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid), '') ~ '''app\.'
      OR (p.polcmd = 'a' AND p.polwithcheck IS NULL)
      OR (p.polcmd = 'w' AND (p.polqual IS NULL OR p.polwithcheck IS NULL))
      OR coalesce(pg_catalog.pg_get_expr(p.polqual, p.polrelid), '') ~ '(?<!SELECT\s)(?<!SELECT\sNULLIF\()current_setting\('
      OR coalesce(pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid), '') ~ '(?<!SELECT\s)(?<!SELECT\sNULLIF\()current_setting\('
  );
```

### 1.4. Канонический реестр транзакционных GUC-переменных (`SET LOCAL`, `CF-07`)

Все GUC устанавливаются **исключительно через `SET LOCAL`** в начале `Tx1` после проверки `public.tenant_binding` (`S08`):

| GUC | Тип значения | Плоскость | Назначение |
|---|---|---|---|
| `flexcrm.account_id` | `uuid` | Plane 1 & 2 | Идентификатор аккаунта L1 (сверяется с `public.tenant_binding.account_id`) |
| `flexcrm.active_company_id` | `uuid` | Plane 2 | Активная компания L2 (единая точка записи `INSERT`/`UPDATE`/`DELETE`) |
| `flexcrm.company_mode` | `single \| subtree \| holding` | Plane 2 | Режим видимости компаний для чтения |
| `flexcrm.visible_company_ids` | CSV `uuid` (`{u1,u2}` / `u1,u2`) | Plane 2 | Вычисленный в Tx0 массив доступных компаний L2 (читается через `org.resolve_visible_companies_v1()`) |
| `flexcrm.actor_user_id` | `uuid` | Plane 2 | Идентификатор аутентифицированного субъекта |
| `flexcrm.active_role_id` | `uuid` | Plane 2 | Единственная активная роль в сессии (`\|active_roles\| = 1`) |
| `flexcrm.org_scope_ltree` | `ext.ltree` | Plane 2 | Поддерево оргструктуры активной роли |
| `flexcrm.licensed_slots` | CSV `slot_key` (`app:construction,...`) | Plane 2 | Пересечение оплаченных слотов аккаунта `∩` личных `AppSeat` субъекта `∩` активной роли (для `RESTRICTIVE` RLS вертикалей) |
| `flexcrm.correlation_id` | `uuid` | Plane 1 & 2 | Идентификатор корреляции для аудита/трассировки |
| `flexcrm.wire_kernel_active` | `'1'` | Plane 1 & 2 | Флаг активного верифицированного конверта `WireKernel` (`integration.wire_commands`) |
| `flexcrm.migration_down_authorized` | `'1'` | Plane 1 & 2 | 4-факторный токен допуска `MigrationDownGuard` для `meta.schema_migrations` |
| `meta.migration_cell` | `text` | Plane 1 & 2 | Клетка-исполнитель текущей миграции (`crm`, `files`, `messenger`, `feed`, `ai`, `central`) |
| `vaulter.tenant_id` | `uuid` | Plane 2 (`files`) | Валидируемый адаптерный GUC пакета `Vaulter` (= `flexcrm.account_id`) |
| `messenger.erasure_job` / `messenger.erasure_lease` | `uuid` / `text` | Plane 2 (`messenger`) | Валидируемые GUC воркера стирания 152-ФЗ |
| `billium.installation_ref` / `billium.seller_ref` / `billium.environment` | `text` | Plane 1 (`billing`) | Изоляция расчётных контуров `Billium` и сверки `AiFina` |

---


## 3. Plane 2 — База данных тенанта `acc_<hex>` и Golden Template `template_flexcrm_vN`

### 3.1. Карта владения 30 схем Plane 2 («1 схема = 1 клетка-владелец», `CF-06`, `ADR-N34`)

| Волна DAG (`tenant-migrations.json`) | Схема | Клетка-владелец | `*_owner` | `*_migrator` | `*_maintenance` | `*_runtime` / `*_worker` | Примечание |
|---|---|---|---|---|---|---|---|
| `wave_00` | `meta` | `crm` (Tenant Meta) | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | **0 прав** (`SECURITY DEFINER` API только для `*_migrator`) | Журнал `meta.schema_migrations` |
| `wave_00` | `ext` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `USAGE` всем 5 tenant-клеткам | `pgcrypto`, `btree_gist`, `ltree`, `pg_trgm`, `vector` |
| `wave_00` | `public` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `SELECT` на `public.tenant_binding` всем 5 tenant-клеткам | Singleton-маркер `public.tenant_binding` (`REVOKE CREATE FROM PUBLIC`) |
| `wave_00` | `integration` | `crm` (Chassis Outbox) | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_*` + узкий `Wire`/`Outbox` доступ по клеткам (либо per-cell `wire_commands`) | `events`, `deliveries`, `wakeups`, `worker_leases`, `wire_commands` |
| `wave_01` | `org` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` (+ `EXECUTE` на `resolve_visible_companies_v1` для всех клеток) | Компании L2, отделы `ext.ltree`, сотрудники |
| `wave_01` | `access` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` (+ `EXECUTE` на `verify_epoch_fence_v1`) | `AzGuard`, роли, FLS, `acc_seat_pool_caps`, `acc_app_seat_assignments` |
| `wave_01` | `settings` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | 7-уровневый каскад настроек, PAE-секреты |
| `wave_01` | `entities` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | `entity_type_catalog`, `entity_relations`, `search_documents` |
| `wave_01` | `views` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | `SavedViews` (вынесено из `Tasks`) |
| `wave_01` | `projects` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | `ProjectSpaces` + `urn:flex:project:<id>:*` |
| `wave_01` | `boards` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Универсальные доски + `board_card_positions` LexoRank Base-62 |
| `wave_01` | `mod` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Единый реестр `installed_apps` (`Tier 1/2/3`), `seeded_artifacts` |
| `wave_02` | `smart_process` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Конструктор сущностей Strategy C + leakproof проекция (0 runtime DDL) |
| `wave_02` | `workflows` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Графовый BPM (`DagEngine`/Temporal) + ECA «Роботы и триггеры» `automation_*` |
| `wave_02` | `sales` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Бывш. `crm.*` (контрагенты, воронки, заявки, лиды, сделки, таймлайн) |
| `wave_02` | `tasks` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Задачи, спринты, чеклисты, зависимости, шаблоны, RRULE, учёт времени |
| `wave_02` | `calendar` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | События, переговорные, CalDAV и **производственный календарь РФ (`CF-18`)** |
| `wave_02` | `attendance` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Графики, отсутствия, табель Т-13 |
| `wave_02` | `commerce` | `crm` | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Каталог, КП, заказы, счета (`Commerz`), налоги 2026 (НДС 22%) |
| `wave_02` | `vert_construction` | `crm` (Vertical) | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Вертикаль Строительство (`cns_*`), раскатана в Golden Template (`0` runtime DDL) |
| `wave_02` | `vert_hospitality` | `crm` (Vertical) | `crm_core_owner` | `crm_core_migrator` | `crm_core_maintenance` | `crm_core_runtime`, `crm_core_worker` | Вертикаль Отели/PMS (`htl_*`), `WITHOUT OVERLAPS` + `EXCLUDE USING gist` |
| `wave_02` | `files` | `files` | `office_files_owner` | `office_files_migrator` | `office_files_maintenance` | `office_files_runtime`, `office_files_worker` | `Vaulter*`, `entity_acl_mirrors`, `collab_rooms`, `legal_holds`, `erasure_*`, `doc_templates*` |
| `wave_02` | `messenger` | `messenger` | `messenger_owner` | `messenger_migrator` | `messenger_maintenance` | `messenger_runtime`, `messenger_worker` | `Chatom`, `msg_entity_channels`, 4-state `entity_subscriptions`, `omnichannel_egress`, `erasure`, `webhooks` |
| `wave_02` | `notifications` | `messenger` | `messenger_owner` | `messenger_migrator` | `messenger_maintenance` | `messenger_runtime`, `messenger_worker` | Инбокс, матрица роутинга, `ntf_digest_buckets`, `ntf_email_intents` |
| `wave_02` | `feed` | `feed` | `feed_owner` | `feed_migrator` | `feed_maintenance` | `feed_runtime`, `feed_worker` | `SocKit` посты, опросы, объявления, корпоративная лента |
| `wave_02` | `audit` | `feed` | `feed_owner` | `feed_migrator` | `feed_maintenance` | `feed_runtime`, `feed_worker` (+ `SELECT` у `flexcrm_archiver`) | WORM `audit.audit_log`, Merkle roots/members, архивы, сертификаты 152-ФЗ |
| `wave_02` | `ai` | `ai` | `ai_gateway_owner` | `ai_gateway_migrator` | `ai_gateway_maintenance` | `ai_gateway_runtime`, `ai_gateway_worker` | Единый `ai_catalog_mounts` (`CF-21`), `ai_pii_map`, `ai_llm_dispatch_guards`, RAG bindings, taint |
| `wave_02` | `ai_agt` | `ai` | `ai_gateway_owner` | `ai_gateway_migrator` | `ai_gateway_maintenance` | `ai_gateway_runtime`, `ai_gateway_worker` | `AgenTools`: runs, turns, 2-phase HITL confirmations (`at1:`), action journal |
| `wave_02` | `ai_knk` | `ai` | `ai_gateway_owner` | `ai_gateway_migrator` | `ai_gateway_maintenance` | `ai_gateway_runtime`, `ai_gateway_worker` | `KnowKit` RAG: `knk_documents`, `knk_chunks` (`ext.halfvec(1024)` + HNSW) |
| `wave_02` | `ai_pxm` | `ai` | `ai_gateway_owner` | `ai_gateway_migrator` | `ai_gateway_maintenance` | `ai_gateway_runtime`, `ai_gateway_worker` | `Proxyma` egress: allowlist policies, delivery intents, webhook receipts |

---

### 3.2. Точный PostgreSQL 19 DDL ключевых таблиц Plane 2 (`acc_<hex>` / `template_flexcrm_vN`)

#### A. `meta`, `ext`, `public.tenant_binding` и `integration` (`wave_00`)

```sql
-- =============================================================================
-- WAVE 00: meta, ext, public.tenant_binding, integration (Owner: crm_core_owner)
-- =============================================================================
REVOKE CREATE ON SCHEMA public FROM PUBLIC;

CREATE SCHEMA IF NOT EXISTS meta        AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS ext         AUTHORIZATION crm_core_owner;
CREATE SCHEMA IF NOT EXISTS integration AUTHORIZATION crm_core_owner;

CREATE EXTENSION IF NOT EXISTS pgcrypto   WITH SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS ltree      WITH SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS pg_trgm    WITH SCHEMA ext;
CREATE EXTENSION IF NOT EXISTS vector     WITH SCHEMA ext;

GRANT USAGE ON SCHEMA ext TO
    crm_core_migrator, crm_core_maintenance, crm_core_runtime, crm_core_worker,
    office_files_migrator, office_files_maintenance, office_files_runtime, office_files_worker,
    messenger_migrator, messenger_maintenance, messenger_runtime, messenger_worker,
    feed_migrator, feed_maintenance, feed_runtime, feed_worker,
    ai_gateway_migrator, ai_gateway_maintenance, ai_gateway_runtime, ai_gateway_worker;

-- 1. Singleton-маркер привязки БД к аккаунту/шаблону (S08, ADR-N34)
CREATE TABLE public.tenant_binding (
    binding_id          smallint    PRIMARY KEY DEFAULT 1 CHECK (binding_id = 1),
    plane_kind          text        NOT NULL CHECK (plane_kind IN ('tenant_template', 'tenant_data')),
    account_id          uuid        NULL,
    incarnation         bigint      NOT NULL DEFAULT 1 CHECK (incarnation >= 1),
    recovery_generation bigint      NOT NULL DEFAULT 0 CHECK (recovery_generation >= 0),
    resource_ref        text        NOT NULL CHECK (
        (plane_kind = 'tenant_template' AND account_id IS NULL AND resource_ref ~ '^template:template_flexcrm_v[0-9]+$') OR
        (plane_kind = 'tenant_data'     AND account_id IS NOT NULL AND resource_ref = 'account:' || account_id::text)
    ),
    template_version    integer     NOT NULL CHECK (template_version >= 1),
    schema_digest       char(64)    NOT NULL CHECK (schema_digest ~ '^[0-9a-f]{64}$'),
    legal_hold_active   boolean     NOT NULL DEFAULT false,
    bound_at            timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at          timestamptz NOT NULL DEFAULT clock_timestamp()
);
REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC;
GRANT SELECT ON TABLE public.tenant_binding TO
    crm_core_runtime, crm_core_worker, crm_core_maintenance,
    office_files_runtime, office_files_worker, office_files_maintenance,
    messenger_runtime, messenger_worker, messenger_maintenance,
    feed_runtime, feed_worker, feed_maintenance,
    ai_gateway_runtime, ai_gateway_worker, ai_gateway_maintenance,
    flexcrm_archiver;

-- 2. Единый тенантный журнал миграций meta.schema_migrations (0 прав у runtime/worker!)
CREATE TABLE meta.schema_migrations (
    seq               integer     NOT NULL UNIQUE CHECK (seq >= 1),
    migration_id      text        PRIMARY KEY CHECK (migration_id ~ '^[a-z0-9_]+:[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[a-z0-9_]+$'),
    cell_id           text        NOT NULL CHECK (cell_id IN ('crm', 'files', 'messenger', 'feed', 'ai', 'chassis')),
    phase             text        NOT NULL,
    ddl_phase         text        NOT NULL DEFAULT 'expand' CHECK (ddl_phase IN ('expand', 'validate', 'contract')),
    checksum_sha256   char(64)    NOT NULL CHECK (checksum_sha256 ~ '^[0-9a-f]{64}$'),
    executed_by_role  text        NOT NULL CHECK (executed_by_role ~ '_migrator$'),
    execution_time_ms integer     NOT NULL CHECK (execution_time_ms >= 0),
    applied_at        timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE OR REPLACE FUNCTION meta.record_migration_applied_v1(
    p_seq integer, p_migration_id text, p_cell_id text, p_phase text,
    p_ddl_phase text, p_checksum_sha256 char(64), p_execution_time_ms integer
) RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, meta, pg_temp
AS $$
DECLARE
    v_existing char(64);
BEGIN
    IF session_user !~ '_migrator$' THEN
        RAISE EXCEPTION 'Only *_migrator roles may record schema migrations' USING ERRCODE = '42501';
    END IF;
    SELECT checksum_sha256 INTO v_existing FROM meta.schema_migrations WHERE migration_id = p_migration_id;
    IF FOUND THEN
        IF v_existing <> p_checksum_sha256 THEN
            RAISE EXCEPTION 'Migration checksum drift for %: expected %, got %',
                p_migration_id, v_existing, p_checksum_sha256 USING ERRCODE = 'P0002';
        END IF;
        RETURN;
    END IF;
    INSERT INTO meta.schema_migrations (seq, migration_id, cell_id, phase, ddl_phase, checksum_sha256, executed_by_role, execution_time_ms)
    VALUES (p_seq, p_migration_id, p_cell_id, p_phase, p_ddl_phase, p_checksum_sha256, session_user, p_execution_time_ms);
END;
$$;
REVOKE ALL ON FUNCTION meta.record_migration_applied_v1(integer, text, text, text, text, char(64), integer) FROM PUBLIC;
GRANT USAGE ON SCHEMA meta TO crm_core_migrator, office_files_migrator, messenger_migrator, feed_migrator, ai_gateway_migrator;
GRANT EXECUTE ON FUNCTION meta.record_migration_applied_v1(integer, text, text, text, text, char(64), integer) TO
    crm_core_migrator, office_files_migrator, messenger_migrator, feed_migrator, ai_gateway_migrator;

-- 3. Шасси Outbox, Wire Replay Fence, WakeupDriver и Idempotency (integration.*)
CREATE TABLE integration.events (
    id              uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    company_id      uuid        NULL,
    producer_cell   text        NOT NULL CHECK (producer_cell IN ('central', 'crm', 'files', 'messenger', 'feed', 'ai')),
    event_type      text        NOT NULL CHECK (event_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.v[1-9][0-9]*$'),
    aggregate_type  text        NOT NULL,
    aggregate_id    uuid        NOT NULL,
    correlation_id  uuid        NOT NULL,
    causation_id    uuid        NULL,
    payload_json    jsonb       COMPRESSION lz4 NOT NULL,
    payload_sha256  char(64)    NOT NULL CHECK (payload_sha256 ~ '^[0-9a-f]{64}$'),
    occurred_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
    published_at    timestamptz NULL,
    PRIMARY KEY (occurred_at, id)
) PARTITION BY RANGE (occurred_at);
CREATE INDEX idx_integration_events_account ON integration.events (account_id, occurred_at DESC);

CREATE TABLE integration.deliveries (
    id              uuid        NOT NULL DEFAULT pg_catalog.uuidv7(),
    account_id      uuid        NOT NULL,
    event_id        uuid        NOT NULL,
    event_occurred_at timestamptz NOT NULL,
    consumer_id     text        NOT NULL,
    state           text        NOT NULL DEFAULT 'pending' CHECK (state IN (
        'pending', 'leased', 'acked', 'uncertain', 'failed_retryable', 'dead_letter'
    )),
    lease_token     uuid        NULL,
    lease_expires_at timestamptz NULL,
    attempt_count   smallint    NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    next_retry_at   timestamptz NOT NULL DEFAULT clock_timestamp(),
    created_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (created_at, id),
    UNIQUE (created_at, event_id, consumer_id)
) PARTITION BY RANGE (created_at);
CREATE INDEX idx_integration_deliveries_poll
    ON integration.deliveries (account_id, consumer_id, next_retry_at)
    WHERE state IN ('pending', 'leased', 'failed_retryable', 'uncertain');

CREATE TABLE integration.worker_leases (
    lease_key        text        PRIMARY KEY,
    account_id       uuid        NOT NULL,
    holder_id        text        NOT NULL,
    fencing_token    bigint      NOT NULL DEFAULT 1 CHECK (fencing_token >= 1),
    lease_expires_at timestamptz NOT NULL,
    heartbeat_at     timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE integration.wire_commands (
    caller_cell      text        NOT NULL,
    operation_id     uuid        NOT NULL,
    idempotency_key  text        NOT NULL,
    account_id       uuid        NOT NULL,
    contract_hash    char(64)    NOT NULL,
    request_sha256   char(64)    NOT NULL,
    state            text        NOT NULL CHECK (state IN ('in_progress', 'completed', 'failed')),
    response_status  smallint    NULL,
    response_body    jsonb       COMPRESSION lz4 NULL,
    expires_at       timestamptz NOT NULL,
    created_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (caller_cell, idempotency_key)
);
CREATE INDEX idx_integration_wire_commands_exp ON integration.wire_commands (expires_at);

CREATE TABLE integration.wakeups (
    id               uuid        PRIMARY KEY DEFAULT pg_catalog.uuidv7(),
    account_id       uuid        NOT NULL,
    company_id       uuid        NOT NULL,
    owner_module     text        NOT NULL,
    dedupe_key       text        NOT NULL,
    fire_at          timestamptz NOT NULL,
    state            text        NOT NULL DEFAULT 'scheduled' CHECK (state IN ('scheduled', 'leased', 'fired', 'cancelled', 'dead_letter')),
    payload_json     jsonb       COMPRESSION lz4 NOT NULL DEFAULT '{}'::jsonb,
    lease_token      uuid        NULL,
    lease_expires_at timestamptz NULL,
    attempt_count    smallint    NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    created_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, owner_module, dedupe_key)
);
CREATE INDEX idx_integration_wakeups_due
    ON integration.wakeups (account_id, fire_at) WHERE state IN ('scheduled', 'leased');

CREATE TABLE integration.idempotency_keys (
    account_id       uuid        NOT NULL,
    actor_id         uuid        NOT NULL,
    idempotency_key  text        NOT NULL,
    request_sha256   bytea       NOT NULL CHECK (octet_length(request_sha256) = 32),
    response_status  smallint    NULL,
    response_body    jsonb       COMPRESSION lz4 NULL,
    expires_at       timestamptz NOT NULL,
    created_at       timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, actor_id, idempotency_key)
);
```
