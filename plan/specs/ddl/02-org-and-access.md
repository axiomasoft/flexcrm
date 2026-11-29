# DDL-02: Tenant Bootstrap (`public`, `ext`), Organization (`org`) & Access Control (`access`)

> **Hub:** [S01-database-ddl-and-rls-matrix.md](../S01-database-ddl-and-rls-matrix.md) | **Conventions:** [00-conventions-and-rls-templates.md](./00-conventions-and-rls-templates.md)  
> **Macro-Cell:** `apps/crm-core` (`OrgStructure`, `VerticalHost`, `AccessControl`) | **Database:** Dedicated Tenant DB `acc_<hex>` (cloned from `template_flexcrm_vN`) | **Owner Role:** `crm_core_owner` (`public.tenant_binding` owned by `cp_owner`).  
> **Definer & Utility Grants (`L2-02`, `L2-37`):** All `org_tree_reader` definers (`ALTER FUNCTION ... OWNER TO org_tree_reader` + grants) install strictly in the privileged DBA bootstrap step ([ddl/00 §5.1](./00-conventions-and-rls-templates.md#51-privileged-dba-definer-bootstrap--complete-write-exception-table-l2-02-l2-12-l2-37)) — NEVER by unprivileged cell migrators; `flexcrm_archiver` & `flexcrm_replicator` hold explicit `USAGE` + `SELECT` on schemas, tables, sequences, and `ALTER DEFAULT PRIVILEGES FOR ROLE crm_core_owner` **AND `FOR ROLE crm_core_migrator`**.

---

## 1. Tenant DB Bootstrap: `public.tenant_binding` & `ext` (`L2-03`, `L3-41`)

- **Schema `ext` (0 tables):** `CREATE EXTENSION ltree SCHEMA ext;`, `btree_gist`, `pg_trgm`, `vector`. `REVOKE ALL ON SCHEMA ext FROM PUBLIC; GRANT USAGE ON SCHEMA ext TO <all_cell_and_utility_roles>;`. `citext` is **BANNED** (`V8`).
- **Schema `public` (`V1` — STRICTLY 1 table owned by `cp_owner`, 0 functions, exact cardinality = 1 row):** `REVOKE CREATE ON SCHEMA public FROM PUBLIC;` and `REVOKE CREATE ON DATABASE acc_<hex> FROM PUBLIC;` (verified by `PostgresBindingVerifier`).
- **CRITICAL Template Seed & Opaque `resource_ref` Contract (`L2-03`, `L3-41`):** Real `Tenant\Postgres\Internal\Database\MarkerWriter.php:35-49` locks the existing singleton row in `public.tenant_binding`, verifies it matches the exact trusted template marker, and updates it **in-place** on clone using the opaque `resource_ref` minted by `Tenant\Postgres\Internal\Pool\PendingPool.php:90` (`'pg:' . $id`, written verbatim at `MarkerWriter.php:42`!). Therefore `template_flexcrm_vN` MUST seed **exact cardinality = 1 trusted template marker row** owned by `cp_owner` with literal **`owner_id = 'tenant-postgres'`** (NEVER an account UUID!) and `resource_ref = 'template:template_flexcrm_vN'`. On clone, `MarkerWriter.php:42` writes the opaque `pg:<uuid>` `resource_ref` verbatim (rotating `incarnation` and `recovery_generation`) while preserving `owner_id = 'tenant-postgres'`. Runtime verification MUST compare `public.tenant_binding.resource_ref` directly against the opaque `resource_ref` carried on the Ed25519-signed route — **NEVER synthesize an `'account:<uuid>'` prefix!**

```sql
-- Exact public.tenant_binding schema (owned by cp_owner; verified against PendingPool.php:90, MarkerWriter.php:35-49 & PostgresBindingVerifier.php:94-101)
SET LOCAL ROLE cp_owner;
CREATE TABLE public.tenant_binding (
    singleton           boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    protocol            varchar(128) NOT NULL, -- literal 'tenant.binding/1'
    owner_id            varchar(128) NOT NULL, -- literal 'tenant-postgres' (NEVER an account UUID!)
    resource_ref        varchar(128) NOT NULL, -- 'template:template_flexcrm_vN' in template; opaque 'pg:<uuid>' written verbatim by MarkerWriter.php:42 after clone
    incarnation         varchar(128) NOT NULL, -- UUIDv7 string (rotates on clone & cluster move)
    recovery_generation varchar(128) NOT NULL  -- 32-hex string (matches external RecoveryAnchor)
);

-- Mandatory 1-row trusted template marker seed during template_flexcrm_vN construction (verified by V1!)
INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation)
VALUES (true, 'tenant.binding/1', 'tenant-postgres', 'template:template_flexcrm_vN', :template_incarnation_uuidv7, :template_recovery_gen_32hex);

REVOKE ALL ON TABLE public.tenant_binding FROM PUBLIC;
GRANT SELECT ON TABLE public.tenant_binding
    TO crm_core_runtime, crm_core_worker, office_files_runtime, office_files_worker,
       comms_social_runtime, comms_social_worker, ai_gateway_runtime, ai_gateway_worker,
       org_tree_reader, flexcrm_archiver, flexcrm_replicator;
RESET ROLE;
```

---

## 2. Schema `org` (`crm-core/OrgStructure` + `VerticalHost` — 13 Tables)

All calling cells receive `GRANT USAGE ON SCHEMA org` + `GRANT EXECUTE ON FUNCTION org.resolve_visible_companies(uuid, uuid, text)` (exact 3-arg signature, `L2-12`; see [ddl/00 §5.2](./00-conventions-and-rls-templates.md#52-fail-closed-3-arg-orgresolve_visible_companies-security-definer-l2-12)). **`L2-12` Fail-Closed `actor_id` Rule:** `org.resolve_visible_companies` MUST fail closed (`ARRAY[]::uuid[]`) whenever `flexcrm.actor_id` GUC is absent (`NULL`/empty) OR mismatches `p_actor_id` — authenticated entry points (`access.init_tenant_tx_ctx_v1`, `TenantSqlTransaction`) MUST set `flexcrm.actor_id` FIRST before calling it!

### 2.1 Core Org Tables (`org_*` — 10 Tables)

| Table | PK & Key Columns (Exact Types) | Constraints, Indexes, Grants & RLS Posture |
|---|---|---|
| `org_tree_meta` | `id smallint PK DEFAULT 1 CHECK (id = 1)`, `hierarchy_epoch bigint DEFAULT 1 CHECK (>=1)`, `updated_at timestamptz` | Singleton; **exempt from `V5` RLS**. **`REVOKE INSERT, UPDATE, DELETE, TRUNCATE FROM crm_core_runtime, crm_core_worker` (`L2-15`)** — `SELECT`-only for runtime/worker; `hierarchy_epoch` advanced solely by `org_tree_reader` hierarchy mutation triggers! |
| `org_users` | `id uuid PK` (**NO DEFAULT — strictly `cp_identities.id` per H1**), `email text NN`, `email_normalized text GENERATED ALWAYS AS (lower(btrim(email))) STORED`, `phone text` (**NO UNIQUE per H3**), `full_name text NN`, `avatar_url text`, `locale text DEFAULT 'ru'`, `timezone text DEFAULT 'Europe/Moscow'`, `status text DEFAULT 'active'`, `is_company_owner bool DEFAULT false`, `seat_state text DEFAULT 'active'`, `seat_frozen_at timestamptz`, `profile_version bigint DEFAULT 1`, `revocation_epoch bigint DEFAULT 0`, `last_seen_at/created_at/updated_at/deleted_at` | `status IN ('invited','active','suspended','removed')`, `seat_state IN ('active','frozen_over_quota','deactivated')`, `CHECK (NOT (is_company_owner AND seat_state = 'frozen_over_quota'))`; `UQ (email_normalized) WHERE deleted_at IS NULL`; `idx (status, id) WHERE deleted_at IS NULL`. **Column-Level Grants (`L2-15`):** `REVOKE UPDATE, DELETE, TRUNCATE ON org.org_users FROM crm_core_runtime;` then **`GRANT UPDATE (full_name, avatar_url, phone, locale, timezone, updated_at) ON org.org_users TO crm_core_runtime;`** (ownership, `seat_state`, `seat_frozen_at`, `revocation_epoch`, `status`, `deleted_at` mutated strictly via privileged admin operations under `crm_core_worker`/`crm_core_maintenance`). **RLS (`ENABLE+FORCE`):** `FOR SELECT` when `flexcrm.account_id IS NOT NULL`; `FOR UPDATE` self (`id = flexcrm.actor_id` AND `account_id IS NOT NULL`) + worker admin/sync policy + `system` policy |
| `org_companies` | `id uuid PK DEFAULT uuidv7()`, `parent_company_id uuid FK self RESTRICT`, `label text UQ CHECK (~ '^c_[0-9a-f]{32}$')`, `path ext.ltree NN`, `kind text CHECK IN ('holding_root','legal_entity','branch')`, `name text NN`, `short_name text`, `inn varchar(12)` (**NO UQ**), `kpp varchar(9)` (**NO UQ**), `ogrn varchar(15)` (**NO UQ**), `is_holding_root bool DEFAULT false`, `is_primary bool DEFAULT false`, `quota_freeze_status text DEFAULT 'active'`, `quota_frozen_at timestamptz`, `created_at/updated_at/deleted_at` | `kpp ~ '^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$'`, `quota_freeze_status IN ('active','read_only_over_quota','archived')`, `CHECK (NOT is_holding_root OR (parent_company_id IS NULL AND kind='holding_root'))`; partial uniques on `is_holding_root` & `is_primary` (`WHERE deleted_at IS NULL`); GiST `(path ext.gist_ltree_ops(siglen=64))`, B-tree `(path)`. **Command-Specific RLS (`ENABLE+FORCE`):** `FOR SELECT` `id = ANY ((SELECT ...)::uuid[])`; `FOR INSERT` `account_id IS NOT NULL AND (id = company_id OR parent_company_id = ANY ((SELECT ...)::uuid[]))`; `FOR UPDATE`/`FOR DELETE` strictly `id = flexcrm.company_id` (or `holding_all` for subtree administration) + `system` |
| `org_company_members` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid FK -> org_companies RESTRICT`, `user_id uuid FK -> org_users RESTRICT`, `is_default bool DEFAULT false`, `joined_at/deleted_at` | `UQ (company_id, user_id)`; `UQ (user_id) WHERE is_default AND deleted_at IS NULL`; `idx (user_id, company_id) WHERE deleted_at IS NULL`. **Command-Specific RLS (`ENABLE+FORCE`, documented actor self-read exception `ddl/00 §4.3`):** `FOR SELECT` `account_id IS NOT NULL AND (user_id = flexcrm.actor_id OR company_id = ANY ((SELECT ...)::uuid[]))`; `FOR INSERT`/`FOR UPDATE`/`FOR DELETE` strictly active `flexcrm.company_id` (`Template A`) + `system` |
| `org_departments` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid FK RESTRICT`, `parent_id uuid`, `label text CHECK (~ '^d_[0-9a-f]{32}$')`, `path ext.ltree NN`, `name text NN`, `code text`, `head_user_id uuid FK SET NULL`, `sort_order int DEFAULT 0`, `created_at/updated_at/deleted_at` | `UQ (company_id, id)`, `UQ (company_id, label)`, composite FK `(company_id, parent_id) -> org_departments(company_id, id) RESTRICT` (immutable `company_id` trigger); `idx (company_id, parent_id) WHERE deleted_at IS NULL`; GiST `(company_id, path ext.gist_ltree_ops(siglen=64))`. **Statement-Level Batch-Safe Closure Rebuild (`L2-16`):** `trg_org_departments_maintain_closure` uses **statement-level `AFTER INSERT` (`FOR EACH STATEMENT REFERENCING NEW TABLE AS new_rows`) and `AFTER UPDATE OF parent_id, path` / `AFTER DELETE`** (`SECURITY DEFINER` owned by `org_tree_reader` via privileged DBA bootstrap, `SET search_path = pg_catalog, org, ext, pg_temp`) executing a batch-safe adjacency closure rebuild (`WITH RECURSIVE ... CYCLE id SET is_cycle USING visited` raising `23514` on any cycle) over every affected `company_id` AND bumping `org_tree_meta.hierarchy_epoch` — guaranteeing **multi-row child-first `org_departments` inserts** and multi-row reparents produce an exact closure table (qualified by recursive-traversal `EXCEPT` verification!). **RLS:** Command-specific Template A |
| `org_dept_closure` | `company_id uuid NN`, `ancestor_id uuid NN`, `descendant_id uuid NN`, `depth smallint CHECK (>=0)` | **`PK (company_id, ancestor_id, descendant_id)` (`L2-16`)**; **company-qualified composite FKs** `(company_id, ancestor_id) -> org_departments(company_id, id) ON DELETE CASCADE` & `(company_id, descendant_id) -> org_departments(company_id, id) ON DELETE CASCADE`; `idx (company_id, descendant_id, ancestor_id)`, `idx (company_id, ancestor_id)`. **Read-Only Projection (`L2-16`):** `REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON org.org_dept_closure FROM crm_core_runtime, crm_core_worker;` (writes reserved strictly to `org_tree_reader`'s statement-level closure rebuild trigger). **RLS:** `FOR SELECT` Template A + `system` |
| `org_department_members` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid FK RESTRICT`, `department_id uuid NN`, `user_id uuid FK -> org_users RESTRICT`, `role text DEFAULT 'member' CHECK IN ('member','head','deputy')`, `is_primary bool DEFAULT false`, `joined_at` | `UQ (department_id, user_id)`, composite FK `(company_id, department_id) -> org_departments(company_id, id) CASCADE`; **`UQ (company_id, user_id) WHERE is_primary = true`**; `idx (company_id, user_id, department_id)`. **RLS:** Command-specific Template A (verified by `V5`!) |
| `org_invitations` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid FK CASCADE`, `delivery_email text NN` (**H4 transport only**), `token_hash bytea UQ CHECK (octet_length=32)`, `intended_role_id uuid NN` (logical), `department_id uuid`, `invited_by_user_id uuid FK RESTRICT`, `accepted_by_identity_id uuid`, `status text DEFAULT 'pending' CHECK IN ('pending','accepted','revoked','expired')`, `expires_at/accepted_at/created_at` | **Column-Targeted Composite FK (`L2-17`):** `FOREIGN KEY (company_id, department_id) REFERENCES org.org_departments(company_id, id) ON DELETE SET NULL (department_id)` (preserves non-null `company_id` when referenced department is deleted!); `idx (company_id, status, expires_at)`. **RLS:** Command-specific Template A (verified by `V5`!) |
| `org_settings` | `id uuid PK DEFAULT uuidv7()`, `scope_level text CHECK IN ('account','company','user')`, `company_id uuid FK CASCADE`, `user_id uuid FK CASCADE`, `setting_key text CHECK (~ '^[a-z0-9][a-z0-9._-]{1,127}$')`, `value_json jsonb NN`, `is_sensitive bool DEFAULT false`, `updated_by uuid FK SET NULL`, `updated_at` | `CHECK ((scope_level='account' AND company_id IS NULL AND user_id IS NULL) OR (scope_level='company' AND company_id IS NOT NULL AND user_id IS NULL) OR (scope_level='user' AND company_id IS NOT NULL AND user_id IS NOT NULL))`; partial UQs per scope level. **RLS (`ENABLE+FORCE`):** 4 command-specific policies in §2.2 below! |
| `org_entitlement_cache` | `id smallint PK DEFAULT 1 CHECK (id = 1)`, `account_id uuid NN`, `policy_epoch bigint CHECK (>0)`, `schema_version text DEFAULT 'entitlement.snapshot.v1'`, `base_plan_version text NN`, `org_mode text CHECK IN ('single','holding')`, `payload_json jsonb NN`, `payload_jcs text NN`, `key_id text NN`, `ed25519_sig char(128) NN`, `issued_at/expires_at/stale_until/synced_at` | Singleton L3 Ed25519 snapshot; anti-rollback UPSERT `WHERE EXCLUDED.policy_epoch > org_entitlement_cache.policy_epoch`; **exempt from `V5` RLS**; `REVOKE INSERT, UPDATE, DELETE, TRUNCATE FROM crm_core_runtime` |

### 2.2 Command-Specific `org.org_settings` RLS Policies (Closes Cross-User Spoof)

Documented intentional `OR` exception ([ddl/00 §4.3](./00-conventions-and-rls-templates.md#43-documented-intentional-or-exceptions-outside-template-a)). Uses **4 command-specific policies** (NO `FOR ALL` write policy participating in `SELECT`), requires verified `flexcrm.account_id IS NOT NULL` on **every** branch, and casts `::uuid[]` outside every scalar subquery:

```sql
ALTER TABLE org.org_settings ENABLE ROW LEVEL SECURITY;
ALTER TABLE org.org_settings FORCE  ROW LEVEL SECURITY;

CREATE POLICY p_org_settings_select ON org.org_settings
    AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
    USING (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            scope_level = 'account'
            OR (company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                AND (scope_level = 'company'
                     OR (scope_level = 'user' AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))))
        )
    );

CREATE POLICY p_org_settings_insert ON org.org_settings
    AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
    WITH CHECK (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (scope_level = 'account' AND company_id IS NULL AND user_id IS NULL
             AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
            OR (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                AND ((scope_level = 'company' AND user_id IS NULL)
                     OR (scope_level = 'user' AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))))
        )
    );

CREATE POLICY p_org_settings_update ON org.org_settings
    AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
    USING (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (scope_level = 'account' AND company_id IS NULL AND user_id IS NULL
             AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
            OR (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                AND ((scope_level = 'company' AND user_id IS NULL)
                     OR (scope_level = 'user' AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))))
        )
    )
    WITH CHECK (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (scope_level = 'account' AND company_id IS NULL AND user_id IS NULL
             AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
            OR (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                AND ((scope_level = 'company' AND user_id IS NULL)
                     OR (scope_level = 'user' AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))))
        )
    );

CREATE POLICY p_org_settings_delete ON org.org_settings
    AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
    USING (
        (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
        AND (
            (scope_level = 'account' AND company_id IS NULL AND user_id IS NULL
             AND (SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'holding_all')
            OR (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid)
                AND company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])
                AND ((scope_level = 'company' AND user_id IS NULL)
                     OR (scope_level = 'user' AND user_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_id', true), '')::uuid))))
        )
    );

CREATE POLICY p_org_settings_system ON org.org_settings
    AS PERMISSIVE FOR ALL TO crm_core_maintenance, crm_core_migrator
    USING      ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system')
    WITH CHECK ((SELECT pg_catalog.current_setting('flexcrm.company_mode', true)) = 'system');
```

### 2.3 Packman Module Lifecycle Registry (`org.mod_*` — 3 Tables)

- `org.mod_modules`: `name varchar(160) PK` (composer/vertical name), `version varchar(64)`, `state text CHECK IN ('enabled','disabled','archived','purged')`, `meta jsonb DEFAULT '{}'` (carries `lifecycle_phase`: `not_installed|enabling|enabled|suspended_grace|disabled_readonly|upgrading|archiving|purged`), `installed_at/updated_at`.
- `org.mod_records`: `seq bigserial PK`, **`module_name varchar(160) NN`** (real Packman column — NOT `module_slug`), `record_type text CHECK IN ('table','column','index','role','permission','menu','setting','seed','blueprint','feature_flag','other')`, `record_key text NN`, `meta jsonb`, `created_at`; `UQ (module_name, record_type, record_key)`. *(Verticals NEVER register DDL paths in `DatabaseModuleLifecycle`; `mod_records` stores logical claims `role|seed|blueprint` only!)*
- `org.mod_lifecycle_log`: `id uuid PK DEFAULT uuidv7()`, `module_name varchar(160) NN`, `action text NN`, `actor_id uuid`, `details_json jsonb`, `created_at`.
- **RLS (`ENABLE+FORCE` on all 3 `mod_*`):** `FOR SELECT` when `flexcrm.account_id IS NOT NULL`; `FOR INSERT`/`FOR UPDATE`/`FOR DELETE` strictly `account_id IS NOT NULL AND flexcrm.company_mode = 'holding_all'` + `system` policy.

---

## 3. Schema `access` (`crm-core/AccessControl` — 7 `azg_*` + 9 Host Tables)

### 3.1 AzGuard Storage Tables, `TransactionContextInitializer` & Joint Authority Root (`access.azg_*` — 7 Tables)

Installed via host wrapper (`auto_load_migrations = false`, `P0.3` dynamic tenant connection resolver): `azg_storage_state`, `azg_panel_state`, `azg_subject_revisions`, `azg_permissions`, `azg_role_grants`, `azg_permission_grants`, `azg_audit_log`. Account-scoped `ENABLE + FORCE RLS` requiring initialized `flexcrm.account_id IS NOT NULL` (command-specific `SELECT`/`INSERT`/`UPDATE`/`DELETE` + `system` policy). Synchronized exclusively via AzGuard PHP API (never raw SQL triggers into `azg_*`).

- **Zero-Workaround Upstream `P0.3` SPI `AzGuard\Contracts\Storage\TransactionContextInitializer` (`L2-04`, `L2-05`, `R2-03`):**
  - Method: `initializeTransactionContext(ConnectionInterface $conn, bool $readOnly): void`, registered via `AzGuardOptions` at `storages.default.transaction_initializer` (validated in `config.schema.json`).
  - **Tx0 Read Path (`StorageReadSession`):** AzGuard invokes `$initializer->initializeTransactionContext($conn, readOnly: true)` **immediately after** `START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY` (`StorageReadSession.php:145`), before its first query against forced-RLS `access.azg_*` / `access.acc_*` tables (outer write handler stays strictly at `DB::transactionLevel() === 0`).
  - **AzGuard Joint Host/Authority Write Root (`Storage/Internal/Storage.php:302`):** Because `Storage.php:99-112` checks both Laravel `transactionLevel()` and PDO `inTransaction()` and throws `authority_transaction` if a transaction is already open, authority-mutating commands (`azg_*` / `acc_*`) enter AzGuard's joint host/authority transaction root **strictly from `DB::transactionLevel() === 0`**. AzGuard invokes `$initializer->initializeTransactionContext($conn, readOnly: false)` inside **`Storage/Internal/Storage.php:302` immediately BEFORE `lockPanel($panel)` on EVERY attempt**!
  - In **BOTH** read and write paths, FlexCRM's host `FlexCrmAzGuardTxInitializer` invokes ONE canonical 9-arg `SECURITY DEFINER` function **`access.init_tenant_tx_ctx_v1(...)`** (§3.4) verifying `public.tenant_binding` (`resource_ref`, `incarnation`, `recovery_generation`), setting `flexcrm.actor_id` first, resolving `visible_company_ids`, and setting all **7** `flexcrm.*` GUCs BEFORE first protected table access!

### 3.2 Host Dynamic Roles, DSD Sessions, ACLs & Split Class C Quotas (9 Tables)

**Inlined Pure Helper:** `access.scope_rank(varchar) RETURNS smallint` (`IMMUTABLE PARALLEL SAFE`: `none=0, own=10, coassignee=20, department=30, department_tree=40, company=50, holding_subtree=60, holding_all=70, else=-1`).

| Table | PK & Key Columns (Exact Types) | Constraints, Indexes & RLS |
|---|---|---|
| `acc_roles` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NULL` (logical), `code varchar(64) CHECK (~ '^[a-z][a-z0-9_]{1,63}$')`, `name varchar(160) NN`, `description text`, `azguard_panel varchar(64) DEFAULT 'crm'`, `is_system bool DEFAULT false`, `is_archived bool DEFAULT false`, `cloned_from_role_id uuid FK self SET NULL`, `role_revision bigint DEFAULT 1 CHECK (>=1)`, `scope_ceiling varchar(24) NN`, `hierarchy_rank smallint DEFAULT 100 CHECK (0..1000)`, `created_at/updated_at/deleted_at` | `CHECK (NOT is_system OR (company_id IS NULL AND NOT is_archived AND deleted_at IS NULL))`; 8-scope CHECK on `scope_ceiling`; partial UQs `(code) WHERE company_id IS NULL AND deleted_at IS NULL` & `(company_id, code) WHERE company_id IS NOT NULL AND deleted_at IS NULL`. **RLS:** Command-specific Template B |
| `acc_role_permissions` | `id uuid PK DEFAULT uuidv7()`, `role_id uuid FK -> acc_roles CASCADE`, `company_id uuid NULL` (trigger-synced), `module_key varchar(48)`, `entity_key varchar(64)`, `action varchar(48)`, `permission_key varchar(160)`, `effect text CHECK IN ('allow','deny')`, `data_scope varchar(24)`, `stage_scope_json jsonb`, `field_policy_json jsonb DEFAULT '{}'`, `condition_json jsonb`, `created_at/updated_at` | **`CHECK (permission_key ~ '^[a-z][a-z0-9_]*(\.[a-z0-9_]+){1,4}$' AND permission_key NOT IN ('ai.*','ai.**') AND permission_key !~ '\*')`**; `UQ (role_id, permission_key)`; `idx (role_id, module_key, entity_key)`. **RLS:** Command-specific Template B |
| `acc_user_role_assignments` | `id uuid PK DEFAULT uuidv7()`, `principal_type text CHECK IN ('user','api_key','agent')`, `principal_id uuid NN`, `role_id uuid FK -> acc_roles RESTRICT`, `company_id uuid NN`, `department_id uuid NULL` (logical), `is_default bool DEFAULT false`, `expires_at timestamptz`, `origin text CHECK IN ('manual','system_bootstrap','provisioning','sso_sync','delegation')`, `granted_by_principal_id uuid`, `revoked_at timestamptz`, `meta jsonb DEFAULT '{}'`, `created_at/updated_at` | **`UQ (id, company_id, principal_type, principal_id, role_id)`** (supports composite session FK `L2-13`!); `CHECK (NOT (is_default AND revoked_at IS NOT NULL))`, `CHECK (principal_type <> 'api_key' OR revoked_at IS NOT NULL OR is_default)`; partial UQs: active `(company_id, principal_type, principal_id, role_id, COALESCE(department_id, '00000000-0000-0000-0000-000000000000'::uuid)) WHERE revoked_at IS NULL`, single default `(company_id, principal_type, principal_id) WHERE is_default AND revoked_at IS NULL`, single pinned `api_key`. **Immutable `company_id`/`principal_type`/`principal_id`/`role_id` (`L2-14`)**. **RLS:** Command-specific Template A |
| `acc_active_role_sessions` | `id uuid PK DEFAULT uuidv7()`, `session_key varchar(128) NN` (SHA-256 hex), `channel text CHECK IN ('web_session','api_key','oauth_token','ws_reverb','mcp_session','queue_job')`, `principal_type text NN`, `principal_id uuid NN`, `company_id uuid NN`, `active_role_id uuid NN`, `assignment_id uuid NN`, `session_epoch bigint DEFAULT 1`, `switched_at/expires_at/last_seen_at`, `invalidated_at timestamptz`, `invalidation_reason text CHECK IN ('assignment_revoked','role_archived','role_deleted','admin_force_logout')`, `client_meta jsonb` | **`UQ (session_key, channel)`** (STRICTLY 2-column unique matching lookup & upsert — NEVER `(company_id, session_key, channel)`, `L2-13`!); **composite FK** `(assignment_id, company_id, principal_type, principal_id, active_role_id) REFERENCES access.acc_user_role_assignments(id, company_id, principal_type, principal_id, role_id) ON DELETE RESTRICT` (guarantees active role, company, principal, and assignment can never disagree!); partial indexes `(assignment_id) WHERE invalidated_at IS NULL`, `(active_role_id) WHERE invalidated_at IS NULL`; `(principal_type, principal_id, company_id)`. Enforces ANSI/INCITS 359 DSD **`|active_roles| = 1`**. **RLS:** Command-specific Template A |
| `acc_resource_acls` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `resource_type varchar(48) NN`, `resource_id uuid NN`, `subject_type varchar(24) CHECK IN ('user','role','department','group')`, `subject_id uuid NN`, `access_level varchar(24) NN`, `granted_by uuid NN`, `expires_at timestamptz`, `created_at/updated_at` | `UQ (company_id, resource_type, resource_id, subject_type, subject_id)`; `idx (company_id, subject_type, subject_id, resource_type)`. **RLS:** Command-specific Template A |
| `acc_node_ancestors` | `company_id uuid NN`, `resource_type varchar(48) NN`, `ancestor_id uuid NN`, `descendant_id uuid NN`, `depth smallint CHECK (>=0)` | `PK (company_id, resource_type, ancestor_id, descendant_id)`; `idx (company_id, resource_type, descendant_id)`. **RLS:** Command-specific Template A |
| `acc_epoch_fence` | `principal_type text NN`, `principal_id uuid NN`, `company_id uuid NN`, `access_epoch bigint DEFAULT 1 CHECK (>=1)`, `org_scope_epoch bigint DEFAULT 1 CHECK (>=1)`, `updated_at timestamptz` | `PK (principal_type, principal_id, company_id)`. Revalidated inside Tx1 via narrow `SECURITY DEFINER` `access.verify_epoch_fence_v1()` across all tenant cells (`L2-10` — zero 2nd DB conn / PgBouncer deadlock). **RLS:** Command-specific Template A |
| **`acc_quota_counters`** | `company_id uuid NN CHECK (company_id <> '00000000-0000-0000-0000-000000000000'::uuid)`, `metric_key varchar(64) NN`, **`current_count numeric(38,0) DEFAULT 0 CHECK (>=0)`**, `reconciled_at timestamptz`, **`last_drift_delta numeric(38,0) DEFAULT 0`**, `updated_at timestamptz` | `PK (company_id, metric_key)`. **Strictly company-scoped Class C entity cap table (`L2-27`, `R2-46` — `numeric(38,0)` matching 38-digit limits, zero-UUID sentinel REMOVED!)** (`crm.deals.active`, `crm.contacts.active`, `crm.pipelines.active`, `org.departments.active`, `tasks.templates.active`, `soc.groups.active`, etc.); mutated atomically via `access.consume_entity_quota_v1()` (PG 19 `INSERT ... ON CONFLICT DO SELECT FOR UPDATE`, `useReadPdo: false`, under `pg_try_advisory_xact_lock`). **RLS:** Command-specific Template A |
| **`acc_account_quota_counters`** | `metric_key varchar(64) PK`, **`current_count numeric(38,0) DEFAULT 0 CHECK (>=0)`**, `reconciled_at timestamptz`, **`last_drift_delta numeric(38,0) DEFAULT 0`**, `updated_at timestamptz` | **Dedicated account-wide Class C counter table (`L2-27`, `R2-46` — `numeric(38,0)`)** (e.g. `org.companies.active`, `org.seats.active`). `REVOKE INSERT, UPDATE, DELETE, TRUNCATE FROM crm_core_runtime, crm_core_worker;` — mutated strictly via `access.consume_account_quota_v1()`. **RLS (`ENABLE+FORCE`):** `FOR SELECT` when `flexcrm.account_id IS NOT NULL` + `system` policy |

### 3.3 Mandatory Triggers in `access` (6 Triggers — Privileged DBA Definer Bootstrap `L2-02`)

1. `acc_roles_protect_system_trg` (`BEFORE UPDATE OR DELETE ON acc_roles`): blocks delete/archive/core mutation on `is_system = true`; auto-bumps `NEW.role_revision := OLD.role_revision + 1`.
2. `acc_roles_invalidate_sessions_trg` (`AFTER UPDATE OF is_archived, deleted_at ON acc_roles`, `SECURITY DEFINER` owned by `org_tree_reader`, `SET search_path = pg_catalog, access, pg_temp`): marks matching active `acc_active_role_sessions` `invalidated_at = clock_timestamp()`, `invalidation_reason = 'role_archived'|'role_deleted'`, `session_epoch++`.
3. `acc_role_permissions_guard_trg` (`BEFORE INSERT OR UPDATE OR DELETE ON acc_role_permissions`, `SECURITY DEFINER` owned by `org_tree_reader`): blocks system role edits unless `flexcrm.company_mode = 'system'`; enforces `access.scope_rank(data_scope) <= access.scope_rank(parent.scope_ceiling)` (`23514`); syncs denormalized `company_id`; increments parent `acc_roles.role_revision`.
4. **`acc_ura_immutable_identity_trg` (`BEFORE UPDATE ON acc_user_role_assignments`, `L2-14`):** raises `42501` if `NEW.company_id IS DISTINCT FROM OLD.company_id`, `NEW.principal_type IS DISTINCT FROM OLD.principal_type`, `NEW.principal_id IS DISTINCT FROM OLD.principal_id`, or `NEW.role_id IS DISTINCT FROM OLD.role_id`. Role or company transfers MUST be executed as revoke-and-create!
5. **`acc_ura_prevent_last_owner_trg` (`CONSTRAINT TRIGGER ... DEFERRABLE INITIALLY DEFERRED AFTER INSERT OR UPDATE OF revoked_at, role_id, expires_at, company_id, principal_id OR DELETE ON acc_user_role_assignments`, `SECURITY DEFINER` owned by `org_tree_reader`, `L2-14`):** acquires `pg_advisory_xact_lock(hashtextextended('acc:owner_lockout:' || OLD.company_id::text, 0))`; verifies `count(DISTINCT principal_id) >= 1` for active **non-expiring** (`revoked_at IS NULL AND expires_at IS NULL`) `company_owner` users (skipped only if company soft-deleted), blocking any finite `expires_at` on a sole owner without a guaranteed non-expiring successor, or raises `P0001 lockout_prevented.last_company_owner`.
6. **`acc_ura_change_trg` (`AFTER INSERT OR UPDATE OR DELETE ON acc_user_role_assignments`, `SECURITY DEFINER` owned by `org_tree_reader`, `L2-14`):** bumps `acc_epoch_fence.access_epoch++` for **both** `(OLD.company_id, OLD.principal_type, OLD.principal_id)` and `(NEW.company_id, NEW.principal_type, NEW.principal_id)` whenever distinct (defense-in-depth); if `revoked_at` transitioned `NULL -> NOT NULL` or row deleted, invalidates active `acc_active_role_sessions` (`invalidation_reason = 'assignment_revoked'`).

### 3.4 Narrow Cross-Cell `SECURITY DEFINER` Operations in `access` (`L2-04`, `L2-05`, `L2-10`, `L2-27`, `R2-46`)

Owned by `org_tree_reader` via the privileged DBA bootstrap step ([ddl/00 §5.1](./00-conventions-and-rls-templates.md#51-privileged-dba-definer-bootstrap--complete-write-exception-table-l2-02-l2-12-l2-37)), pinned strictly to trusted schemas **`SET search_path = pg_catalog, access, org, ext, pg_temp`** (NEVER `public` in `search_path` — `public.tenant_binding` is always schema-qualified!), `REVOKE ALL FROM PUBLIC`. Calling cells (`office_files_*`, `comms_social_*`, `ai_gateway_*`, `crm_core_*`) receive **`GRANT USAGE ON SCHEMA access`** + **`GRANT EXECUTE`** ONLY on these 4 canonical functions — **0 raw table grants on `access.*` outside `crm-core`** (`V6`):

1. **`access.init_tenant_tx_ctx_v1(p_account_id uuid, p_company_id uuid, p_company_mode text, p_actor_id uuid, p_active_role_id uuid, p_active_role_slug text, p_resource_ref text, p_incarnation uuid, p_recovery_generation text) RETURNS TABLE(visible_company_ids uuid[], hierarchy_epoch bigint)`:**
   - **Sole canonical 9-arg transaction context initializer** invoked by `AzGuard\Contracts\Storage\TransactionContextInitializer` inside BOTH `StorageReadSession` (immediately after `START TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY`) AND `Storage/Internal/Storage.php:302` (immediately BEFORE `lockPanel($panel)` on EVERY attempt), as well as Tx0/Tx1 wrappers.
   - Verifies `public.tenant_binding` (`singleton = true`, `protocol = 'tenant.binding/1'`, `owner_id = 'tenant-postgres'`, `resource_ref = p_resource_ref` [opaque signed-route `pg:<uuid>`], `incarnation = p_incarnation::text`, `recovery_generation = p_recovery_generation`).
   - Sets `flexcrm.actor_id` FIRST (satisfying fail-closed `L2-12`), resolves `visible_company_ids := org.resolve_visible_companies(p_actor_id, p_company_id, p_company_mode)`, validates membership, and sets all **7 mandatory `flexcrm.*` GUCs** (`account_id`, `company_id`, `company_mode`, `visible_company_ids`, `actor_id`, `active_role_id`, `active_role_slug`) BEFORE first protected access!
2. **`access.verify_epoch_fence_v1(p_principal_type text, p_principal_id uuid, p_session_key text, p_channel text, p_expected_role_id uuid, p_expected_policy_epoch bigint, p_expected_access_epoch bigint, p_expected_org_epoch bigint) RETURNS void`:**
   - **Sole canonical 8-arg Tx1 fence** invoked inside Tx1 by ANY tenant cell (`office-files`, `comms-social`, `ai-gateway`, `crm-core`, zero cross-cell RPC inside Tx1!).
   - Verifies `flexcrm.account_id IS NOT NULL`, `flexcrm.company_id IS NOT NULL`, `p_expected_role_id = flexcrm.active_role_id`, and `p_principal_id = flexcrm.actor_id` (for `user` principals).
   - Locks & verifies: (a) active non-invalidated session in `access.acc_active_role_sessions` (`WHERE session_key = p_session_key AND channel = p_channel AND invalidated_at IS NULL FOR SHARE`) for human `user` principals OR active non-revoked/unexpired binding in `access.acc_user_role_assignments FOR SHARE` for non-user principals (`api_key`, `agent`); (b) non-archived role & revision in `access.acc_roles`; (c) `org.org_entitlement_cache.policy_epoch = p_expected_policy_epoch`; (d) AzGuard authority revision (`access.azg_panel_state` / `azg_panels` + `access.acc_epoch_fence FOR SHARE` matching `access_epoch = p_expected_access_epoch`); AND (e) authoritative `org.org_tree_meta.hierarchy_epoch = p_expected_org_epoch`.
   - Raises SQLSTATE **`P0001` (`stale_authz_fence`)** on ANY mismatch to immediately abort and roll back the Tx1 domain write!
3. **`access.consume_entity_quota_v1(p_operation_key text, p_metric_key text, p_delta numeric(38,0), p_limit numeric(38,0)) RETURNS numeric(38,0)`:**
   - **Sole canonical 4-arg company-scoped Class C quota consumer (`numeric(38,0)` exact domain):** derives `company_id` strictly from verified transaction GUC `flexcrm.company_id` (validated in `flexcrm.visible_company_ids` and `flexcrm.account_id IS NOT NULL`), binds `(p_operation_key, p_metric_key)` against an **internal server-side allowlist** (rejecting spoofed/unknown pairs with `42501`), acquires `pg_try_advisory_xact_lock` (`55P03` → HTTP `409 command_in_progress`), executes PG 19 `INSERT INTO access.acc_quota_counters ... ON CONFLICT DO SELECT FOR UPDATE` (`useReadPdo: false`), verifies `p_limit IS NULL OR current_count + p_delta <= p_limit` (**`NULL` = `RuleState::Unlimited`**, never `"-1"`), and raises `P0001 quota_exceeded` (mapped to HTTP **`402 quota_exceeded`**) on overflow.
4. **`access.consume_account_quota_v1(p_operation_key text, p_metric_key text, p_delta numeric(38,0), p_limit numeric(38,0)) RETURNS numeric(38,0)`:**
   - **Sole canonical 4-arg account-wide Class C quota consumer (`numeric(38,0)` exact domain):** validates `(p_operation_key, p_metric_key)` against the internal server-side account-quota allowlist (e.g., `('org.company.create', 'org.companies.active')`, `('org.seat.allocate', 'org.seats.active')`), enforces `flexcrm.account_id IS NOT NULL` **AND** (**`flexcrm.company_mode = 'holding_all'`** **OR** caller holds an authorized `*_worker` role via `pg_has_role(session_user, '<cell>_worker', 'MEMBER')`), acquires `pg_try_advisory_xact_lock`, and atomically updates `access.acc_account_quota_counters` (`p_limit IS NULL` = unlimited, overflow → `P0001 quota_exceeded` / HTTP `402 quota_exceeded`).

---

## 4. Laravel Migration Class Mapping (`apps/crm-core`)

| Order | Migration Class / File | Schema | Notes |
|---|---|---|---|
| `00` | `2026_01_01_000002_create_tenant_org_and_rls_helpers.php` ([example](../../examples/migrations/2026_01_01_000002_create_tenant_org_and_rls_helpers.php)) | `public`, `ext`, `org` | `cp_owner`-owned `public.tenant_binding` (+ 1-row template seed, opaque `pg:<uuid>` route ref), 4 `ext` extensions, 10 `org_*` + 3 `mod_*`, privileged DBA definer bootstrap (fail-closed `org.resolve_visible_companies(3-arg)`, statement-level batch-safe `trg_org_departments_maintain_closure`, `org_tree_meta.hierarchy_epoch`), column-only `org_users` `UPDATE`, `ON DELETE SET NULL (department_id)` `org_invitations`, command-specific `org_settings` RLS |
| `01` | `2026_01_01_000003_create_tenant_access_dynamic_roles_and_quotas.php` ([example](../../examples/migrations/2026_01_01_000003_create_tenant_access_dynamic_roles_and_quotas.php)) | `access` | Wraps 7 `azg_*` + 9 `acc_*` tables (`UQ(session_key, channel)` + composite FK, split `numeric(38,0)` `acc_quota_counters` & `acc_account_quota_counters`) + 6 guard triggers + 4 canonical cross-cell `SECURITY DEFINER` operations (9-arg `init_tenant_tx_ctx_v1`, 8-arg `verify_epoch_fence_v1`, 4-arg `numeric(38,0)` allowlisted `consume_{entity,account}_quota_v1`) + command-specific `ENABLE+FORCE` RLS |
