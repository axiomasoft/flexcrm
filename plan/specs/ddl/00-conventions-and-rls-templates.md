# DDL-00: Laravel 13.44+ Migration Conventions, `TenantSqlTransaction` CTE & PG 19 RLS Templates

> **Hub:** [S01-database-ddl-and-rls-matrix.md](../S01-database-ddl-and-rls-matrix.md)  
> **Applies To:** All 6 schemas in `flexcrm_control` and all 18 schemas in `acc_<hex>` (`template_flexcrm_vN`).

---

## 1. Laravel 13.44+ PHP Migration Standards & PG 19 Hygiene

1. **Standard Laravel PHP Migrations Only:** All DDL lives in `database/migrations/YYYY_MM_DD_HHMMSS_<descriptive_name>.php` returning an anonymous `Illuminate\Database\Migrations\Migration` class. Use `Schema::connection($conn)->create(...)` for portable relational definitions and `DB::connection($conn)->unprepared(...)` for PostgreSQL 19 features (`ENABLE/FORCE ROW LEVEL SECURITY`, `CREATE POLICY`, `CREATE TRIGGER`, `EXCLUDE USING gist`, `ext.ltree`, `ext.halfvec`, `PARTITION BY RANGE`, `SECURITY DEFINER`).
2. **Non-Transactional Online DDL:** Every migration executing `CREATE INDEX CONCURRENTLY`, `DROP INDEX CONCURRENTLY`, `ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY`, or `REPACK (CONCURRENTLY)` MUST declare `public $withinTransaction = false;` and set `SET lock_timeout = '2s'; SET statement_timeout = '60s';`.
3. **PG 19 Primary Keys, Locale & Types:**
   - Database creation: `ENCODING='UTF8'`, `LOCALE_PROVIDER='builtin'`, `BUILTIN_LOCALE='PG_UNICODE_FAST'`, `ALTER DATABASE <db> SET default_toast_compression = 'lz4';`.
   - PKs: server-side `uuid PRIMARY KEY DEFAULT uuidv7()` (except `org.org_users.id` = `cp_identities.id`, `billium_document_legal.id` = `BIGINT GENERATED ALWAYS AS IDENTITY`, and `social.feed_poll_ballots.ballot_id` = `gen_random_uuid()` UUIDv4 for anti-correlation).
   - **Hard Bans (`V8`):** Zero `float`, `real`, `double precision`, `citext`, `btree_gist` on `inet`/`cidr`, `DEFAULT` partitions on `RANGE` tables, or cut PG 19 features (`SQL/PGQ`, `MERGE/SPLIT PARTITIONS`, `GROUP BY ALL`, `FOR PORTION OF`).
   - **PHP 8.6 Driver Hygiene:** Always set `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true`, `PDO::ATTR_PERSISTENT => false`, `PDO::ATTR_EMULATE_PREPARES => false`. Any PG 19 `INSERT ... ON CONFLICT DO SELECT FOR UPDATE RETURNING` MUST execute via `DB::selectOne(..., useReadPdo: false)`.
4. **Packman `S21` Migration Ownership:** `packman.schema.auto_load_migrations = false` in `register()` + `$app->booting(...)`; wrap vendor package schema sets (`tenant-postgres`, `tariffler`, `billium`, `commerz`, `azguard`, `vaulter*`, `chatom`, `sockit`, `agentools`, `knowkit`, `proxyma`) inside explicit cell-owned migrations (`0` `vendor/axiomasoft/*`, `vendor/knowkit/*`, `vendor/agentools/*`, or `.private/*` paths in `app('migrator')->paths()`).
5. **Expand / Backfill / Contract Fleet Rules (`cp_fleet_migrations`):** Zero destructive `DROP COLUMN`/`DROP TABLE` in the same release as code changes; add columns `NULL` or with constant `DEFAULT`; validate constraints via `ADD CONSTRAINT ... NOT VALID` followed by `VALIDATE CONSTRAINT`.

---

## 2. Mandatory 4-Factor `down()` & Destructive Operation Guard (`TestResourceGuard`)

Production and fleet migrations are **forward-only**. Every migration `down()` method MUST invoke `FlexCrm\Kernel\Database\MigrationDownGuard::assertAllowed($this->connection)` — enforcing the exact shared 4-factor conjunctive ownership predicate of `TestResourceGuard` (`L3-10`, zero `is_sim_resource` bypass, strictly `APP_ENV === 'testing'`) PLUS explicit per-entrypoint confirmation:

```php
// packages/kernel/src/Database/MigrationDownGuard.php
final class MigrationDownGuard
{
    public static function assertAllowed(string $connection): void
    {
        $env = (string) config('app.env');
        $host = (string) config("database.connections.{$connection}.host");
        $db = (string) config("database.connections.{$connection}.database");
        $allowHosts = array_filter(array_map('trim', explode(',', (string) env('FLEXCRM_TEST_ALLOWED_DB_HOSTS', '127.0.0.1,localhost,postgres'))));
        $runId = (string) env('TEST_RUN_ID', '');

        $okEnv = ($env === 'testing');                                                        // Factor 1 (banned in local/staging/prod!)
        $okDb = (bool) preg_match('/^acc_[0-9a-f]{16}_sim_[0-9a-f]{8}$/', $db)               // Factor 2 (canonical sim/test regex)
            || ($runId !== '' && str_starts_with($db, "flexcrm_test_{$runId}_"));
        $okComment = $runId !== '' && self::verifyDbOwnershipComment($connection, $runId);    // Factor 3 (pg_shdescription match)
        $okHost = in_array($host, $allowHosts, true);                                         // Factor 4 (FLEXCRM_TEST_ALLOWED_DB_HOSTS)
        $okConfirm = hash_equals($db, (string) env('FLEXCRM_CONFIRM_DESTRUCTIVE_DB', ''));    // Per-entrypoint explicit confirmation

        if (! ($okEnv && $okDb && $okComment && $okHost && $okConfirm)) {
            throw new \RuntimeException("4-factor TestResourceGuard refused down() on [{$env}@{$host}/{$db}].", 99);
        }
    }
}
```

---

## 3. One-Roundtrip 7-GUC `TenantSqlTransaction` CTE & Runtime Binding Check

### 3.1 Separation of Runtime Binding Verifier vs Management `PostgresBindingVerifier` (`L2-11`)

- **Runtime Binding Verifier (Tenant HTTP/Worker Hot Path — Strictly 0 Control Plane SQL Queries):** Uses the signed-route / local-marker verifier (`SignedRouteLocalMarkerBindingVerifier` behind `BindingVerifier::verify(BindingVerificationInput)`): validates the Ed25519-signed tenant route (`account_id`, opaque `resource_ref`, `incarnation`, `route_revision`, `recovery_generation`, `pooler_dsn_ref`) in-memory against the cached public key, then verifies the tenant-local `public.tenant_binding` row directly inside statement #1 of `TenantSqlTransaction` (CTE below) or `access.init_tenant_tx_ctx_v1(...)` on the admitted pooled connection. **Zero queries against `flexcrm_control.provisioning.tenant_pg_resources` occur on cold or warm tenant HTTP/worker paths.**
- **Management `PostgresBindingVerifier` (Control Plane Lifecycle/Recovery Only):** Retained strictly for Control Plane provisioning, template verification, fleet migration, cluster move, and `RecoveryOperator` workflows, querying central `provisioning.tenant_pg_resources` over direct (non-pooled port `5432`) connections.

### 3.2 Mandatory 7-GUC CTE (`+ public.tenant_binding` Guard + Cell GUCs)

`TenantSqlTransaction::run()` runs **strictly after** Tx0 (`AzGuard` via `AzGuard\Contracts\Storage\TransactionContextInitializer` → canonical 9-arg `access.init_tenant_tx_ctx_v1(...)` inside `StorageReadSession`, outer write handler at `DB::transactionLevel() === 0`; commands mutating `azg_*`/`acc_*` enter AzGuard's joint root from `transactionLevel() === 0`, where AzGuard invokes `TransactionContextInitializer` inside `Storage/Internal/Storage.php:302` immediately before `lockPanel($panel)` on every attempt — see [02-org-and-access.md §3.1](./02-org-and-access.md#31-azguard-storage-tables-transactioncontextinitializer--joint-authority-root-accessazg_--7-tables)). Inside `BEGIN`, if an isolation level is requested it MUST run `SET TRANSACTION ISOLATION LEVEL ...` **before** this single-RTT CTE (preventing SQLSTATE `25001`).

**`flexcrm.active_role_slug` is the mandatory 7th GUC (`L2-08`):** every authenticated actor transaction MUST pass the verified role classification bound to the fenced `acc_active_role_sessions` row so Construction positive-allowlist `RESTRICTIVE` policies fail closed on `NULL`, empty `''`, or any unknown non-empty slug.

```sql
-- Executed as statement #1 inside TenantSqlTransaction::run() (1 RTT, PgBouncer transaction-pool safe, 0 central PG queries)
-- L2-03: Compare public.tenant_binding.resource_ref against the OPAQUE resource_ref carried on the
-- Ed25519-signed route (Tenant PendingPool.php:90 mints 'pg:<uuid>'; MarkerWriter.php:42 writes it verbatim —
-- NEVER synthesize an 'account:<uuid>' prefix!).
WITH binding AS (
    SELECT true AS binding_ok
      FROM public.tenant_binding b
     WHERE b.singleton = true
       AND b.protocol = 'tenant.binding/1'
       AND b.owner_id = 'tenant-postgres'
       AND b.resource_ref = $12        -- opaque resource_ref from signed route (e.g. 'pg:<uuid>')
       AND b.incarnation = $13         -- UUIDv7 string from signed route
       AND b.recovery_generation = $14 -- 32-hex string from signed route
),
ctx AS (
    SELECT
        pg_catalog.set_config('search_path',                 $1, true) AS sp,    -- validated SchemaSearchPath, pg_temp LAST
        pg_catalog.set_config('flexcrm.account_id',          $2, true) AS aid,   -- account UUID from signed route
        pg_catalog.set_config('flexcrm.company_id',          $3, true) AS cid,   -- active L2 company uuid or ''
        pg_catalog.set_config('flexcrm.company_mode',        $4, true) AS mode,  -- scoped|holding_subtree|holding_all|system
        pg_catalog.set_config('flexcrm.visible_company_ids', $5, true) AS vids,  -- '{uuid1,uuid2}' from resolve_visible_companies()
        pg_catalog.set_config('flexcrm.actor_id',            $6, true) AS uid,   -- global cp_identities.id (set BEFORE resolve_visible_companies!)
        pg_catalog.set_config('flexcrm.active_role_id',      $7, true) AS rid,   -- single DSD active role uuid (|active_roles|=1)
        pg_catalog.set_config('flexcrm.active_role_slug',    $8, true) AS rslg,  -- MANDATORY 7th GUC (validated role slug; fail-closed if NULL/''/unknown)
        -- Conditional cell/vertical GUCs (NULL skips set_config via CASE):
        CASE WHEN $9  IS NOT NULL THEN pg_catalog.set_config('vaulter.tenant_id',            $9,  true) END AS vtid, -- = $3 in office-files
        CASE WHEN $10 IS NOT NULL THEN pg_catalog.set_config('flexcrm.knowkit_tenant_ulid',  $10, true) END AS knk,  -- kk_ulid in ai-gateway
        CASE WHEN $11 IS NOT NULL THEN pg_catalog.set_config('flexcrm.actor_crm_company_id', $11, true) END AS accid -- subcontractor crm_company
)
SELECT COALESCE((SELECT binding_ok FROM binding), false) AS binding_ok,
       ctx.sp, ctx.aid, ctx.cid, ctx.mode, ctx.rslg
  FROM ctx;
-- TenantSqlTransaction IMMEDIATELY rolls back and raises TenantBindingMismatchException if binding_ok !== true!
```

- **Fail-Closed Guarantee (`R2-47`):** If any GUC is unset or empty `''` (e.g., pooled backend reuse without `TenantSqlTransaction`), `NULLIF(..., '')` yields `NULL` and `COALESCE(..., '{}')::uuid[]` yields `ARRAY[]::uuid[]`:
  - **`SELECT`:** returns **0 rows**.
  - **`UPDATE` / `DELETE` targeting rows invisible under RLS `USING`:** affects **0 rows** (silent zero-row match — zero cross-company existence oracle!).
  - **`INSERT` / `UPDATE` failing RLS `WITH CHECK` (or lacking table/column/schema privilege):** raises SQLSTATE **`42501`** (`insufficient_privilege`).
- **PG 19 Scalar-Subquery Array Cast Rule (`L2-01`):** PostgreSQL parses `col = ANY ((SELECT expr::uuid[]))` as `ANY (<subquery>)` expecting `col = row_val` (`uuid = uuid[]`, which **fails to compile**!). ALWAYS cast **outside** the scalar subquery so PG resolves array-form `ANY (<array_expr>)`:
  ```sql
  company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
  ```
- **Inlined RLS Helper Rule:** Any helper function referenced inside a policy MUST be `LANGUAGE sql STABLE PARALLEL SAFE` with **NO `SECURITY DEFINER`** and **NO `SET search_path`** (otherwise PG refuses inlining and degrades 0.30 ms → 4,600 ms). Prefer direct `pg_catalog.current_setting(...)` inside InitPlan `(SELECT ...)`.
- **LEAKPROOF Query Rule:** `lower()`, `LIKE`, `pg_trgm ILIKE`, and `@@` are NOT `LEAKPROOF` and block index pushdown under RLS. Always query stored generated columns (`email_normalized`, `phone_e164`) or `SECURITY DEFINER` ID-only search helpers (e.g., `social.search_feed_ids_v1()`).

---

## 4. Canonical PG 19 RLS Policy SQL Templates

### 4.1 Template A — Standard Company-Owned Table (4 Command-Specific Policies, Zero `OR`)

Applied to all `company_id uuid NOT NULL` tables across `org`, `access`, `crm`, `tasks`, `office_ops`, `commerce.tcom_*`, `files`, `comms.{msg_*,webhook_*}`, `social.feed_*`, `audit`, `ai`, `vert_construction`.

**NEVER use `FOR ALL` with visible-set `USING` (`L2-06`):** `DELETE` never evaluates `WITH CHECK`, and `UPDATE` would otherwise select an old row from another visible company and reassign it to the active company. Template A strictly splits **4 command-specific policies**:

```sql
ALTER TABLE <schema>.<table> ENABLE ROW LEVEL SECURITY;
ALTER TABLE <schema>.<table> FORCE  ROW LEVEL SECURITY;

-- 1. SELECT: visible company set (Zero-OR InitPlan + B-tree Index Cond / SAOP; cast OUTSIDE scalar subquery!)
CREATE POLICY p_<table>_select ON <schema>.<table>
    AS PERMISSIVE FOR SELECT TO <cell>_runtime, <cell>_worker
    USING (
        company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
    );

-- 2. INSERT: new row strictly owned by active company_id (which must also be in visible set)
CREATE POLICY p_<table>_insert ON <schema>.<table>
    AS PERMISSIVE FOR INSERT TO <cell>_runtime, <cell>_worker
    WITH CHECK (
        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
    );

-- 3. UPDATE: BOTH old row (USING) AND new row (WITH CHECK) strictly owned by active company_id
CREATE POLICY p_<table>_update ON <schema>.<table>
    AS PERMISSIVE FOR UPDATE TO <cell>_runtime, <cell>_worker
    USING (
        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
    )
    WITH CHECK (
        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
    );

-- 4. DELETE: old row strictly owned by active company_id (blocks cross-company delete across visible set!)
CREATE POLICY p_<table>_delete ON <schema>.<table>
    AS PERMISSIVE FOR DELETE TO <cell>_runtime, <cell>_worker
    USING (
        company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
        AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
    );

-- 5. System policy: STRICTLY maintenance & migrator (NEVER *_runtime or *_worker!)
CREATE POLICY p_<table>_system ON <schema>.<table>
    AS PERMISSIVE FOR ALL TO <cell>_maintenance, <cell>_migrator
    USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
    WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
```

### 4.2 Template B — Nullable-`company_id` Command-Specific Policy (Account-Wide Shared Rows)

Applied where `company_id IS NULL` represents an account-wide template, holding-shared record, or federal baseline (`access.acc_{roles,role_permissions}`, `crm.{sources,lost_reasons,pipelines,stages,companies,company_requisites,company_bank_accounts,relation_defs}`, `office_ops.att_production_calendar_{years,days}`, and nullable-company `comms`/`social`/`audit` domain tables). **Every branch requires verified `flexcrm.account_id IS NOT NULL`, and writing `company_id IS NULL` strictly requires `flexcrm.company_mode = 'holding_all'` (`L2-18`, `L2-19`):**

```sql
ALTER TABLE <schema>.<table> ENABLE ROW LEVEL SECURITY;
ALTER TABLE <schema>.<table> FORCE  ROW LEVEL SECURITY;

-- SELECT: initialized account_id required + shared NULL rows OR visible companies
CREATE POLICY p_<table>_select ON <schema>.<table>
    AS PERMISSIVE FOR SELECT TO <cell>_runtime, <cell>_worker
    USING (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            company_id IS NULL
            OR company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
        )
    );

-- INSERT: active company_id (in visible set) OR account-wide NULL strictly under holding_all
CREATE POLICY p_<table>_insert ON <schema>.<table>
    AS PERMISSIVE FOR INSERT TO <cell>_runtime, <cell>_worker
    WITH CHECK (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
             AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]))
            OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
        )
    );

-- UPDATE: both old and new rows must satisfy active company ownership or holding_all for NULL rows
CREATE POLICY p_<table>_update ON <schema>.<table>
    AS PERMISSIVE FOR UPDATE TO <cell>_runtime, <cell>_worker
    USING (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
             AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]))
            OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
        )
    )
    WITH CHECK (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
             AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]))
            OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
        )
    );

-- DELETE: active company ownership or holding_all for NULL rows
CREATE POLICY p_<table>_delete ON <schema>.<table>
    AS PERMISSIVE FOR DELETE TO <cell>_runtime, <cell>_worker
    USING (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
             AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[]))
            OR (company_id IS NULL AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
        )
    );

CREATE POLICY p_<table>_system ON <schema>.<table>
    AS PERMISSIVE FOR ALL TO <cell>_maintenance, <cell>_migrator
    USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
    WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
```

### 4.3 Documented Intentional `OR` Exceptions (Outside Template A)

Template A is strictly zero-`OR`. Exactly **three bounded classes of tables** intentionally use `OR` predicates in command-specific policies; each MUST guard every branch with `(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL` and pass `EXPLAIN (ANALYZE, BUFFERS)` CI qualification confirming `BitmapOr` / `Index Scan` (zero sequential scans at 100k rows):

1. **Shared Account-Wide / Nullable-`company_id` Tables (Template B & `org.org_settings`):** `company_id IS NULL OR company_id = ANY(...)` (plus `scope_level`/`user_id` guard on `org.org_settings` in [02-org-and-access.md §2.2](./02-org-and-access.md#22-command-specific-orgorg_settings-rls-policies-closes-cross-user-spoof)).
2. **Actor Self-Read Membership & Watermark Tables:** `user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid) OR company_id = ANY(...)` on `FOR SELECT` only for `org.org_company_members`, `comms.msg_member_watermarks`, and `comms.msg_thread_subscriptions` (DML remains strictly scoped to active `company_id` / actor self).
3. **Cross-Company Deal Sharing (`crm.crm_deals` & `crm.crm_entity_shares`):** `FOR SELECT` on `crm.crm_deals` combines `company_id = ANY(...) OR EXISTS (SELECT 1 FROM crm.crm_entity_shares ...)` ([03-crm-tasks-processes.md §1.3](./03-crm-tasks-processes.md#13-crmcrm_deals-rls-policy-with-crm_entity_shares-integration)); `INSERT`/`UPDATE`/`DELETE` remain strictly Template A on active `company_id`.

---

## 5. Privileged DBA Definer Bootstrap, Complete Write-Exception Table & `org.resolve_visible_companies()`

### 5.1 Privileged DBA Definer Bootstrap & Complete Write-Exception Table (`L2-02`, `L2-12`, `L2-37`)

Because `<prefix>_migrator` is a member ONLY of `<prefix>_owner` (**NEVER** of `org_tree_reader`) and `org_tree_reader` holds zero permanent `CREATE` privilege on domain schemas, **ALL `ALTER FUNCTION ... OWNER TO org_tree_reader` ownership transfers, temporary schema `CREATE` grants, and definer execution grants MUST execute inside the privileged DBA bootstrap step** (e.g., cluster bootstrap superuser `postgres` during `template_flexcrm_vN` construction and fleet privileged bootstrap — **NEVER** by unprivileged cell migrators lacking `org_tree_reader` membership!):

```sql
-- Executed strictly in the PRIVILEGED DBA BOOTSTRAP STEP (NEVER by unprivileged <cell>_migrator!):
-- Phase A: Temporarily grant CREATE on target schemas so ALTER FUNCTION ... OWNER TO org_tree_reader succeeds
GRANT CREATE ON SCHEMA org, access, tasks, files, social, office_ops TO org_tree_reader;

-- Phase B: Create SECURITY DEFINER functions (V2 trusted-schema search_path), transfer ownership,
--          immediately revoke CREATE & PUBLIC EXECUTE, and grant EXECUTE to trigger owners & callers
-- CREATE OR REPLACE FUNCTION <schema>.<fn>(...) SECURITY DEFINER SET search_path = pg_catalog, <trusted_schema>, pg_temp ...;
-- ALTER FUNCTION <schema>.<fn>(...) OWNER TO org_tree_reader;
REVOKE CREATE ON SCHEMA org, access, tasks, files, social, office_ops FROM org_tree_reader;
-- REVOKE ALL ON FUNCTION <schema>.<fn>(...) FROM PUBLIC;
-- GRANT EXECUTE ON FUNCTION <schema>.<trigger_fn>() TO <cell>_owner, <cell>_migrator; -- BEFORE <cell>_owner runs CREATE TRIGGER!
-- GRANT EXECUTE ON FUNCTION <schema>.<rpc_fn>(...) TO <calling_cell>_runtime, <calling_cell>_worker;

-- Phase C: Grant narrow schema USAGE strictly for cross-cell definer RPC invocation (0 raw cross-cell table grants, V6!)
GRANT USAGE ON SCHEMA org, access TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
    office_files_runtime, office_files_worker, comms_social_runtime, comms_social_worker,
    ai_gateway_runtime, ai_gateway_worker;
GRANT USAGE ON SCHEMA ai_pxm TO ai_gateway_runtime, ai_gateway_worker, crm_core_runtime, crm_core_worker;
```

#### Complete Audited `SECURITY DEFINER` Write-Exception Table (`L2-37`)

`org_tree_reader` (`NOSUPERUSER BYPASSRLS`) is `SELECT`-only everywhere (`public.tenant_binding`, `org.*`, `access.*`, `social.{sck_group_members,feed_stream_entries}`, `office_ops.cal_booking_types`) EXCEPT strictly these **9 audited write targets** (including `M5` wakeup worker definers and `M6` 402-ФЗ legal hold definers, which require `org_tree_reader` ownership because `tasks.sys_wakeups` and `files.doc_legal_holds` enforce `FORCE ROW LEVEL SECURITY`!):

| # | Migration / Domain | Target Relation / Sequence | Exact Granted Write Privileges (`org_tree_reader`) | Owning Audited `SECURITY DEFINER` Function(s) |
|---:|---|---|---|---|
| 1 | `M2` (`org`) | `org.org_tree_meta` | `UPDATE (hierarchy_epoch, updated_at)` | `org.trg_org_tree_bump_epoch()` |
| 2 | `M2` (`org`) | `org.org_dept_closure` | `INSERT, UPDATE, DELETE` | `org.trg_org_departments_maintain_closure()` (statement-level batch-safe rebuild) |
| 3 | `M3` (`access`) | `access.acc_roles` | `UPDATE (role_revision, updated_at)` | `access.trg_acc_role_permissions_guard()` |
| 4 | `M3` (`access`) | `access.acc_active_role_sessions` | `UPDATE (invalidated_at, invalidation_reason, session_epoch)` | `access.trg_acc_roles_invalidate_sessions()`, `access.trg_acc_ura_change()` |
| 5 | `M3` (`access`) | `access.acc_epoch_fence` | `INSERT, UPDATE` | `access.trg_acc_ura_change()` |
| 6 | `M3` (`access`) | `access.acc_quota_counters` | `INSERT, UPDATE` | `access.consume_entity_quota_v1()` |
| 7 | `M3` (`access`) | `access.acc_account_quota_counters` | `INSERT, UPDATE` | `access.consume_account_quota_v1()` |
| 8 | **`M5` (`tasks`)** | **`tasks.sys_wakeups` + `tasks.sys_wakeups_lease_seq`** | **`SELECT, UPDATE` on `tasks.sys_wakeups`; `USAGE, SELECT` on `tasks.sys_wakeups_lease_seq`** | **`tasks.claim_wakeup_batch_v1()`, `tasks.renew_wakeup_lease_v1()`, `tasks.complete_wakeup_v1()`** (incl. atomic expired-lease dead-lettering `R2-43`) |
| 9 | **`M6` (`files`)** | **`files.doc_legal_holds`** | **`SELECT, UPDATE (case_reference, retention_years, hold_until, released_at, released_by_user_id, release_reason, break_glass_approver_user_id, break_glass_ticket, break_glass_attestation_sha256)`** | **`files.extend_legal_hold_v1()`, `files.release_expired_legal_hold_v1()`, `files.break_glass_release_legal_hold_v1()`** (`L2-22`, 0 direct runtime/worker `UPDATE`) |

*(Non-`org_tree_reader` cell-owner definers: `integration.*` outbox routines owned by `cp_owner`/`comms_social_owner` [schema exempt from RLS, 0 direct table grants], `billing.billium_*` 28 ledger routines owned by `cp_owner` [`ENABLE` without `FORCE`], and `ai_pxm.claim_send_locked_v1()` owned by `ai_gateway_owner` [operates strictly under caller's active `flexcrm.account_id`/`company_id` GUCs via `ai_gateway_owner` RLS policy, 0 `BYPASSRLS`].)*

- **Mandatory Archive & Logical Replication Grants (`flexcrm_archiver`, `flexcrm_replicator` — `L2-37`):** On **BOTH** `flexcrm_control` (all 6 domain schemas) and `acc_<hex>` (`public` + all 16 domain schemas), every schema bootstrap MUST grant explicit privileges AND declare **`ALTER DEFAULT PRIVILEGES` for BOTH `<cell>_owner` AND `<cell>_migrator`** (plus `<cell>_maintenance` on partitioned schemas where maintenance creates future monthly/daily partitions):
  ```sql
  GRANT USAGE ON SCHEMA <schema> TO flexcrm_archiver, flexcrm_replicator;
  GRANT SELECT ON ALL TABLES IN SCHEMA <schema> TO flexcrm_archiver, flexcrm_replicator;
  GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA <schema> TO flexcrm_archiver, flexcrm_replicator;

  -- L2-37: REQUIRED for BOTH <cell>_owner AND <cell>_migrator (+ <cell>_maintenance on partitioned schemas)!
  ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner IN SCHEMA <schema>
      GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
  ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner IN SCHEMA <schema>
      GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;

  ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_migrator IN SCHEMA <schema>
      GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
  ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_migrator IN SCHEMA <schema>
      GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;

  -- On partitioned schemas (crm, social, audit, integration):
  ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_maintenance IN SCHEMA <schema>
      GRANT SELECT ON TABLES TO flexcrm_archiver, flexcrm_replicator;
  ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_maintenance IN SCHEMA <schema>
      GRANT USAGE, SELECT ON SEQUENCES TO flexcrm_archiver, flexcrm_replicator;
  ```
  `BYPASSRLS` supplies neither schema `USAGE` nor table/sequence `SELECT`; covering both `<cell>_owner` and `<cell>_migrator` (and `<cell>_maintenance`) guarantees future migrations and monthly/daily partitions remain dumpable (`pg_dump -Fd`) and logically replicable regardless of whether a session ran `SET ROLE <cell>_owner` or created objects directly under `<cell>_migrator`/`<cell>_maintenance`.

### 5.2 Fail-Closed 3-Arg `org.resolve_visible_companies()` (`SECURITY DEFINER`, `L2-12`)

Canonical **3-argument signature everywhere** (`(p_actor_id uuid, p_root_company_id uuid, p_mode text)` — NEVER 2-arg!). Owned strictly by `org_tree_reader` via the privileged DBA bootstrap step in §5.1. **Fail-Closed `actor_id` Binding (`L2-12`):** `org.resolve_visible_companies` MUST return `ARRAY[]::uuid[]` whenever `flexcrm.actor_id` GUC is **absent (`NULL` / `''`) OR mismatches `p_actor_id`**. Authenticated entry points (`access.init_tenant_tx_ctx_v1(...)` and `TenantSqlTransaction`) MUST set `flexcrm.actor_id` **FIRST** before calling `org.resolve_visible_companies()`!

```sql
-- Installed strictly in privileged DBA bootstrap (§5.1): temporary GRANT CREATE -> CREATE -> ALTER OWNER -> REVOKE CREATE
CREATE OR REPLACE FUNCTION org.resolve_visible_companies(
    p_actor_id uuid,
    p_root_company_id uuid,
    p_mode text
) RETURNS uuid[]
LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = pg_catalog, org, ext, pg_temp AS $$
    SELECT CASE
      -- L2-12 Fail-Closed: refuse if flexcrm.actor_id is absent/empty OR mismatches p_actor_id!
      WHEN p_actor_id IS NULL
        OR NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '') IS NULL
        OR p_actor_id IS DISTINCT FROM NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid
        THEN ARRAY[]::uuid[]
      WHEN p_mode = 'scoped' THEN COALESCE(ARRAY(
        SELECT m.company_id FROM org.org_company_members m
        JOIN org.org_companies c ON c.id = m.company_id AND c.deleted_at IS NULL
        WHERE m.user_id = p_actor_id AND m.company_id = p_root_company_id AND m.deleted_at IS NULL
      ), ARRAY[]::uuid[])
      WHEN p_mode = 'holding_subtree' THEN COALESCE(ARRAY(
        SELECT child.id FROM org.org_company_members m
        JOIN org.org_companies root  ON root.id = m.company_id AND root.deleted_at IS NULL
        JOIN org.org_companies child ON child.path <@ root.path AND child.deleted_at IS NULL
        WHERE m.user_id = p_actor_id AND m.company_id = p_root_company_id AND m.deleted_at IS NULL
      ), ARRAY[]::uuid[])
      WHEN p_mode = 'holding_all' THEN COALESCE(ARRAY(
        SELECT c.id FROM org.org_companies c WHERE c.deleted_at IS NULL AND EXISTS (
          SELECT 1 FROM org.org_company_members m
          JOIN org.org_companies hr ON hr.id = m.company_id AND hr.is_holding_root = true AND hr.deleted_at IS NULL
          WHERE m.user_id = p_actor_id AND m.deleted_at IS NULL
        )
      ), ARRAY[]::uuid[])
      ELSE ARRAY[]::uuid[]
    END;
$$;
ALTER FUNCTION org.resolve_visible_companies(uuid, uuid, text) OWNER TO org_tree_reader;
REVOKE ALL ON FUNCTION org.resolve_visible_companies(uuid, uuid, text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION org.resolve_visible_companies(uuid, uuid, text)
    TO crm_core_runtime, crm_core_worker, crm_core_maintenance,
       office_files_runtime, office_files_worker,
       comms_social_runtime, comms_social_worker,
       ai_gateway_runtime, ai_gateway_worker;
```

---

## 6. Executable Catalog Verification Queries (`V1..V8`) & `schema_digest`

Run by `tools/bin/db verify` on every `template_flexcrm_vN` build, Control Plane deployment, and fleet audit (any returned violation row = **CI FAIL**; `L2-32`, `L2-36`, `L2-38`):

```sql
-- ============================================================================
-- V1 (flexcrm_control): public MUST have 0 tables/views/functions
-- ============================================================================
SELECT 'cp_public_rel:' || c.relname AS violation
  FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE n.nspname = 'public' AND c.relkind IN ('r','p','v','m','f')
UNION ALL
SELECT 'cp_public_fn:' || p.proname
  FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
 WHERE n.nspname = 'public';

-- ============================================================================
-- V1 (template_flexcrm_vN / acc_<hex>): public MUST contain ONLY cp_owner-owned
-- public.tenant_binding with exact 6-column shape, 0 functions, and exact 1 row!
-- Bind :expected_ref_regex = '^template:template_flexcrm_v[0-9]+$' (template)
--                         or '^pg:[0-9a-f-]{36}$'                  (live tenant DB: opaque PendingPool.php:90 ref, L2-03!)
-- ============================================================================
SELECT 'extra_public_rel:' || c.relname AS violation
  FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE n.nspname = 'public' AND c.relkind IN ('r','p','v','m','f') AND c.relname <> 'tenant_binding'
UNION ALL
SELECT 'public_fn:' || p.proname
  FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
 WHERE n.nspname = 'public'
UNION ALL
SELECT 'missing_or_wrong_owner_tenant_binding'
 WHERE NOT EXISTS (
     SELECT 1 FROM pg_class c
       JOIN pg_namespace n ON n.oid = c.relnamespace
       JOIN pg_roles r ON r.oid = c.relowner
      WHERE n.nspname = 'public' AND c.relname = 'tenant_binding'
        AND c.relkind = 'r' AND r.rolname = 'cp_owner'
 )
UNION ALL
SELECT 'invalid_tenant_binding_shape'
 WHERE (
     SELECT array_agg(a.attname || ':' || pg_catalog.format_type(a.atttypid, a.atttypmod) ORDER BY a.attnum)
       FROM pg_attribute a
       JOIN pg_class c ON c.oid = a.attrelid
       JOIN pg_namespace n ON n.oid = c.relnamespace
      WHERE n.nspname = 'public' AND c.relname = 'tenant_binding' AND a.attnum > 0 AND NOT a.attisdropped
 ) IS DISTINCT FROM ARRAY[
     'singleton:boolean',
     'protocol:character varying(128)',
     'owner_id:character varying(128)',
     'resource_ref:character varying(128)',
     'incarnation:character varying(128)',
     'recovery_generation:character varying(128)'
 ]
UNION ALL
SELECT 'invalid_tenant_binding_row_cardinality_or_values'
 WHERE (SELECT count(*) FROM public.tenant_binding) <> 1
    OR NOT EXISTS (
        SELECT 1 FROM public.tenant_binding
         WHERE singleton = true
           AND protocol = 'tenant.binding/1'
           AND owner_id = 'tenant-postgres'
           AND resource_ref ~ :'expected_ref_regex'
           AND incarnation <> ''
           AND recovery_generation ~ '^[0-9a-f]{32}$'
    );

-- ============================================================================
-- V2 (L2-36): SECURITY DEFINER functions MUST pin search_path with pg_catalog
--     FIRST, pg_temp LAST, and EVERY middle token strictly in the closed trusted
--     schema allowlist (NEVER public or unknown schemas!) + revoke PUBLIC EXECUTE
-- ============================================================================
WITH secdef_sp AS (
    SELECT p.oid, n.nspname || '.' || p.proname AS fn_name,
           (SELECT array_agg(btrim(tok) ORDER BY ord)
              FROM unnest(COALESCE(p.proconfig, ARRAY[]::text[])) cfg
              CROSS JOIN LATERAL unnest(string_to_array(regexp_replace(cfg, '^search_path=', ''), ',')) WITH ORDINALITY AS t(tok, ord)
             WHERE cfg LIKE 'search_path=%') AS tokens
      FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
     WHERE p.prosecdef AND n.nspname NOT IN ('pg_catalog','information_schema','ext')
)
SELECT fn_name AS violation
  FROM secdef_sp
 WHERE tokens IS NULL
    OR cardinality(tokens) < 2
    OR tokens[1] <> 'pg_catalog'
    OR tokens[cardinality(tokens)] <> 'pg_temp'
    OR EXISTS (
        SELECT 1 FROM unnest(tokens[2:cardinality(tokens) - 1]) AS mid
         WHERE mid NOT IN (
             'org','access','crm','tasks','office_ops','commerce','vert_construction',
             'files','comms','social','audit','ai','ai_agt','ai_knk','ai_pxm',
             'integration','ext','provisioning','identity','entitlements','billing','ai_metering'
         )
    )
    OR pg_catalog.has_function_privilege('public', oid, 'EXECUTE');

-- ============================================================================
-- V3 (L2-38): Zero cross-schema SQL FKs + Transaction-only advisory locks
--     NOTE: pg_locks cannot distinguish session vs xact advisory locks by column
--     sub-id (bigint vs two-int key form ONLY!). Transaction-only lifetime is
--     proven by: (a) NoSessionAdvisoryLockRule static ban on pg_advisory_lock /
--     pg_try_advisory_lock; (b) instrumented pg_try_advisory_xact_lock audit +
--     post-commit same-backend check (`SELECT count(*) FROM pg_locks WHERE
--     locktype = 'advisory' AND pid = pg_backend_pid()` == 0); AND (c) zero
--     advisory locks held by any idle *_runtime/*_worker backend below!
--     (Management exception L2-38: RecoveryOperator/PhysicalFence on cp_migrator/cp_maintenance)
-- ============================================================================
SELECT 'cross_schema_fk:' || con.conname AS violation
  FROM pg_constraint con
  JOIN pg_class rel ON rel.oid = con.conrelid
  JOIN pg_class frel ON frel.oid = con.confrelid
 WHERE con.contype = 'f' AND rel.relnamespace <> frel.relnamespace
UNION ALL
SELECT 'runtime_idle_session_advisory_lock:' || a.usename || ':' || a.pid::text
  FROM pg_locks l
  JOIN pg_stat_activity a ON a.pid = l.pid
 WHERE l.locktype = 'advisory'
   AND a.state = 'idle'
   AND a.usename ~ '_(runtime|worker)$';

-- Post-commit / post-rollback same-backend runtime assertion (executed on pooled conn after tx end):
-- SELECT count(*) FROM pg_catalog.pg_locks WHERE locktype = 'advisory' AND pid = pg_catalog.pg_backend_pid(); -- MUST = 0

-- ============================================================================
-- V5 (L2-36): Manifest-driven RLS verification (`data-ownership.json` bound via
--     `:expected_manifest_json`) rejecting ANY missing expected table AND ANY
--     undeclared domain table, versioned by `:sockit_rls_mode` ('disabled'|'enforced')
-- ============================================================================
WITH expected AS (
    SELECT m.schema_name, m.table_name, m.rls_posture
      FROM jsonb_to_recordset(:'expected_manifest_json'::jsonb)
        AS m(schema_name text, table_name text, rls_posture text)
),
actual AS (
    SELECT n.nspname AS schema_name, c.relname AS table_name,
           c.oid, c.relrowsecurity, c.relforcerowsecurity
      FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
     WHERE c.relkind IN ('r','p')
       AND n.nspname NOT IN ('pg_catalog','information_schema','pg_toast','ext','public')
       AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid) -- verify parents; partitions checked via pg_inherits
)
SELECT 'missing_expected_table:' || e.schema_name || '.' || e.table_name AS violation
  FROM expected e
  LEFT JOIN actual a ON a.schema_name = e.schema_name AND a.table_name = e.table_name
 WHERE a.oid IS NULL
UNION ALL
SELECT 'undeclared_domain_table:' || a.schema_name || '.' || a.table_name
  FROM actual a
  LEFT JOIN expected e ON e.schema_name = a.schema_name AND e.table_name = a.table_name
 WHERE e.table_name IS NULL
UNION ALL
SELECT 'rls_posture_mismatch:' || e.schema_name || '.' || e.table_name || ':' || e.rls_posture
  FROM expected e
  JOIN actual a ON a.schema_name = e.schema_name AND a.table_name = e.table_name
 WHERE (e.rls_posture = 'force_rls' AND (
            NOT (a.relrowsecurity AND a.relforcerowsecurity)
            OR NOT EXISTS (SELECT 1 FROM pg_policies pol WHERE pol.schemaname = a.schema_name AND pol.tablename = a.table_name)
        ))
    OR (e.rls_posture = 'enable_only' AND NOT (a.relrowsecurity AND NOT a.relforcerowsecurity))
    OR (e.rls_posture = 'sockit_versioned' AND :'sockit_rls_mode' = 'disabled' AND (
            a.relrowsecurity OR a.relforcerowsecurity
            OR EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = a.oid AND NOT t.tgisinternal)
            OR EXISTS (SELECT 1 FROM pg_rewrite rw WHERE rw.ev_class = a.oid AND rw.rulename <> '_RETURN')
        ))
    OR (e.rls_posture = 'sockit_versioned' AND :'sockit_rls_mode' = 'enforced' AND (
            NOT (a.relrowsecurity AND a.relforcerowsecurity)
            OR NOT EXISTS (SELECT 1 FROM pg_policies pol WHERE pol.schemaname = a.schema_name AND pol.tablename = a.table_name)
        ));

-- ============================================================================
-- V6 (L2-36): Zero MATERIALIZED VIEW; 100% VIEWs set security_invoker=true;
--     PLUS effective cross-cell ACL grant audit via has_table_privilege &
--     has_schema_privilege (0 raw cross-cell table grants, bounded schema USAGE!)
-- ============================================================================
SELECT 'bad_view_or_matview:' || n.nspname || '.' || c.relname AS violation
  FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE n.nspname NOT IN ('pg_catalog','information_schema','pg_toast')
   AND (c.relkind = 'm'
        OR (c.relkind = 'v' AND NOT ('security_invoker=true' = ANY(COALESCE(c.reloptions, ARRAY[]::text[])))))
UNION ALL
SELECT 'cross_cell_table_grant:' || r.rolname || ':' || n.nspname || '.' || c.relname
  FROM pg_roles r
  CROSS JOIN pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE c.relkind IN ('r','p','v')
   AND r.rolname ~ '^(crm_core|office_files|comms_social|ai_gateway)_(runtime|worker)$'
   AND n.nspname NOT IN ('pg_catalog','information_schema','pg_toast','ext','public')
   AND NOT (
       (r.rolname LIKE 'crm_core_%'     AND n.nspname IN ('org','access','crm','tasks','office_ops','commerce','vert_construction'))
    OR (r.rolname LIKE 'office_files_%' AND n.nspname IN ('files'))
    OR (r.rolname LIKE 'comms_social_%' AND n.nspname IN ('comms','social','audit'))
    OR (r.rolname LIKE 'ai_gateway_%'   AND n.nspname IN ('ai','ai_agt','ai_knk','ai_pxm'))
   )
   AND (
       pg_catalog.has_table_privilege(r.oid, c.oid, 'SELECT')
    OR pg_catalog.has_table_privilege(r.oid, c.oid, 'INSERT')
    OR pg_catalog.has_table_privilege(r.oid, c.oid, 'UPDATE')
    OR pg_catalog.has_table_privilege(r.oid, c.oid, 'DELETE')
    OR pg_catalog.has_table_privilege(r.oid, c.oid, 'TRUNCATE')
    OR pg_catalog.has_table_privilege(r.oid, c.oid, 'REFERENCES')
    OR pg_catalog.has_table_privilege(r.oid, c.oid, 'TRIGGER')
   )
UNION ALL
SELECT 'cross_cell_schema_priv:' || r.rolname || ':' || n.nspname
  FROM pg_roles r CROSS JOIN pg_namespace n
 WHERE r.rolname ~ '^(crm_core|office_files|comms_social|ai_gateway)_(runtime|worker)$'
   AND n.nspname NOT IN ('pg_catalog','information_schema','pg_toast','ext','public')
   AND (
       pg_catalog.has_schema_privilege(r.oid, n.oid, 'CREATE')
    OR (pg_catalog.has_schema_privilege(r.oid, n.oid, 'USAGE')
        AND n.nspname NOT IN ('org','access','integration')
        AND NOT (r.rolname LIKE 'crm_core_%'     AND n.nspname IN ('crm','tasks','office_ops','commerce','vert_construction','ai_pxm'))
        AND NOT (r.rolname LIKE 'office_files_%' AND n.nspname IN ('files'))
        AND NOT (r.rolname LIKE 'comms_social_%' AND n.nspname IN ('comms','social','audit'))
        AND NOT (r.rolname LIKE 'ai_gateway_%'   AND n.nspname IN ('ai','ai_agt','ai_knk','ai_pxm')))
   );

-- ============================================================================
-- V7 (L2-19, L2-22, L2-26, L2-37): Role attributes + effective table/column/
--     schema/sequence/default-privilege ACL verification
-- ============================================================================
SELECT 'bad_role_attr:' || rolname AS violation
  FROM pg_roles
 WHERE (rolname ~ '_(runtime|worker)$' AND (rolsuper OR rolbypassrls OR rolcreatedb OR rolcreaterole OR rolreplication))
    OR (rolbypassrls AND NOT rolsuper AND rolname NOT IN ('org_tree_reader','flexcrm_archiver','flexcrm_replicator'))
UNION ALL
SELECT 'runtime_truncate_grant:' || r.rolname || ':' || n.nspname || '.' || c.relname
  FROM pg_roles r
  CROSS JOIN pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE r.rolname ~ '_(runtime|worker)$' AND c.relkind IN ('r','p')
   AND n.nspname NOT IN ('pg_catalog','information_schema','pg_toast','ext')
   AND pg_catalog.has_table_privilege(r.oid, c.oid, 'TRUNCATE')
UNION ALL
SELECT 'runtime_binding_write:' || r.rolname
  FROM pg_roles r
 WHERE r.rolname ~ '_(runtime|worker)$'
   AND EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relname = 'tenant_binding'
                  AND (pg_catalog.has_table_privilege(r.oid, c.oid, 'INSERT')
                       OR pg_catalog.has_table_privilege(r.oid, c.oid, 'UPDATE')
                       OR pg_catalog.has_table_privilege(r.oid, c.oid, 'DELETE')))
UNION ALL
SELECT 'org_users_privileged_col_update:' || col
  FROM unnest(ARRAY['is_company_owner','seat_state','seat_frozen_at','revocation_epoch','status','deleted_at']) AS col
 WHERE to_regclass('org.org_users') IS NOT NULL
   AND pg_catalog.has_column_privilege('crm_core_runtime', 'org.org_users', col, 'UPDATE')
UNION ALL
SELECT 'forbidden_runtime_or_worker_dml:' || req.role_name || ':' || req.tbl
  FROM (VALUES
      ('crm_core_runtime',     'org.org_tree_meta',                   true),
      ('crm_core_runtime',     'org.org_dept_closure',                true),
      ('crm_core_runtime',     'org.org_entitlement_cache',           true),
      ('crm_core_worker',      'tasks.sys_wakeups',                   true),
      ('office_files_runtime', 'files.ref_org_users',                 true),
      ('office_files_runtime', 'files.ref_acc_roles',                 true),
      ('office_files_runtime', 'files.ref_org_companies',             true),
      ('office_files_runtime', 'files.ref_org_departments',           true),
      ('office_files_runtime', 'files.ref_org_members',               true),
      ('office_files_runtime', 'files.crm_entity_acl_entries',        true),
      ('office_files_runtime', 'files.doc_legal_holds',               false),
      ('office_files_worker',  'files.doc_legal_holds',               false),
      ('comms_social_runtime', 'comms.msg_realtime_publish_intents',  false),
      ('comms_social_runtime', 'comms.msg_omnichannel_delivery_log',  false),
      ('comms_social_runtime', 'audit.ntf_realtime_delivery_intents', false)
  ) AS req(role_name, tbl, forbid_insert)
 WHERE to_regclass(req.tbl) IS NOT NULL
   AND (pg_catalog.has_table_privilege(req.role_name, req.tbl, 'UPDATE')
        OR pg_catalog.has_table_privilege(req.role_name, req.tbl, 'DELETE')
        OR (req.forbid_insert AND pg_catalog.has_table_privilege(req.role_name, req.tbl, 'INSERT')))
UNION ALL
SELECT 'utility_missing_schema_usage:' || u.rolname || ':' || n.nspname
  FROM pg_roles u CROSS JOIN pg_namespace n
 WHERE u.rolname IN ('flexcrm_archiver','flexcrm_replicator')
   AND n.nspname NOT IN ('pg_catalog','information_schema','pg_toast','ext')
   AND NOT pg_catalog.has_schema_privilege(u.oid, n.oid, 'USAGE')
UNION ALL
SELECT 'utility_missing_table_or_seq_select:' || u.rolname || ':' || n.nspname || '.' || c.relname
  FROM pg_roles u CROSS JOIN pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE u.rolname IN ('flexcrm_archiver','flexcrm_replicator')
   AND n.nspname NOT IN ('pg_catalog','information_schema','pg_toast','ext')
   AND ((c.relkind IN ('r','p') AND NOT pg_catalog.has_table_privilege(u.oid, c.oid, 'SELECT'))
        OR (c.relkind = 'S' AND NOT pg_catalog.has_sequence_privilege(u.oid, c.oid, 'SELECT')))
UNION ALL
SELECT 'utility_missing_default_privs:' || def_role.rolname || ':' || n.nspname || ':' || objtype
  FROM pg_namespace n
  JOIN pg_roles own ON own.oid = n.nspowner
  JOIN pg_roles def_role ON def_role.rolname IN (own.rolname, regexp_replace(own.rolname, '_owner$', '_migrator'))
  CROSS JOIN (VALUES ('r'), ('S')) AS ot(objtype)
 WHERE n.nspname NOT IN ('pg_catalog','information_schema','pg_toast','ext','public')
   AND own.rolname ~ '_owner$'
   AND NOT EXISTS (
       SELECT 1 FROM pg_default_acl d
        WHERE d.defaclrole = def_role.oid
          AND d.defaclnamespace = n.oid
          AND d.defaclobjtype = ot.objtype
          AND d.defaclacl::text LIKE '%flexcrm_archiver=%'
          AND d.defaclacl::text LIKE '%flexcrm_replicator=%'
   );

-- ============================================================================
-- V8: Zero float/citext columns, zero DEFAULT partitions on RANGE tables
-- ============================================================================
SELECT table_schema || '.' || table_name || '.' || column_name AS violation
  FROM information_schema.columns
 WHERE table_schema NOT IN ('pg_catalog','information_schema','ext')
   AND udt_name IN ('float4','float8','citext')
UNION ALL
SELECT n.nspname || '.' || c.relname
  FROM pg_inherits i
  JOIN pg_class c ON c.oid = i.inhrelid
  JOIN pg_namespace n ON n.oid = c.relnamespace
 WHERE pg_catalog.pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT';
```

**Deterministic `schema_digest` (`V8` — Complete Structural & Behavioral Fingerprint, `L2-36`):** Computed over sorted `\n`-delimited lines covering ALL 7 catalog surfaces across non-system schemas, hashed via `pg_catalog.sha256()` and recorded in `provisioning.cp_fleet_migrations.target_schema_digest`:
1. **`pg_class`** (`r, p, v, S` + `relowner` + `relrowsecurity` + `relforcerowsecurity` + `reloptions`)
2. **`pg_attribute`** (`attname` + `format_type` + `attnotnull` + `attgenerated`)
3. **`pg_constraint`** (`contype` + `pg_get_constraintdef`)
4. **`pg_policies`** (`permissive`, `cmd`, `roles`, `qual`, `with_check`)
5. **Standalone & expression indexes (`pg_index`)** (`pg_get_indexdef(indexrelid)` — capturing `uq_cns_ks_act_lines_item_co`, HNSW, GiST, GIN, partial uniques)
6. **Function definitions (`pg_proc`)** (`pg_get_functiondef(oid)` + `proconfig` + `prosecdef` — capturing all `SECURITY DEFINER` search paths and trigger logic)
7. **Trigger definitions (`pg_trigger WHERE NOT tgisinternal`)** (`pg_get_triggerdef(oid)` — capturing 402-ФЗ legal-hold, WORM, KS-2 anti-overbilling, and closure-maintenance guards)

---

## 7. Reference Laravel Migration Mapping

- **Control Plane Migrations:** [01-control-plane.md](./01-control-plane.md) → [2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php](../../examples/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php)
- **Tenant Golden Template Migrations:** [02-org-and-access.md](./02-org-and-access.md) through [06-ai-commerce-verticals-ops.md](./06-ai-commerce-verticals-ops.md) → `plan/examples/migrations/2026_01_01_000002..000008_*.php`
