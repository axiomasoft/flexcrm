# DDL-04: Digital Office DMS, `Vaulter*`, Templates & 402-ФЗ Legal Holds (`files`)

> **Hub:** [S01-database-ddl-and-rls-matrix.md](../S01-database-ddl-and-rls-matrix.md) | **Conventions:** [00-conventions-and-rls-templates.md](./00-conventions-and-rls-templates.md)  
> **Macro-Cell:** `apps/office-files` (`DocumentVault`, `OfficeCollab`, `Spreadsheets`, `DocumentTemplates`) | **Schema:** `files` | **Owner Role:** `office_files_owner` | **Runtime/Worker:** `office_files_runtime`, `office_files_worker` (`NOBYPASSRLS`, 0 cross-cell PHP imports, 0 cross-schema SQL FKs `V3`).  
> **Vaulter Settings:** `VAULTER_ID_STRATEGY=uuid7`, `VAULTER_HOST_KEYS=uuid`, `vaulter.modules.webhooks=false`, `packman.schema.auto_load_migrations=false` (`S21`), blob GC retention strictly **`217h`** (`> PITR 168h + 48h`). `flexcrm_archiver` & `flexcrm_replicator` hold explicit `USAGE` + `SELECT` + `ALTER DEFAULT PRIVILEGES FOR ROLE office_files_owner` **AND `FOR ROLE office_files_migrator`** on schema `files` (`L2-37`).

---

## 1. Dual-GUC RLS Binding (`flexcrm.company_id` + `vaulter.tenant_id`) & `PurgeDriveStepAction` Fix (`L2-23`)

`Vaulter\Database\RlsPolicyBuilder` and `VaulterDatabase::applyPostgresTenantContext()` enforce **`vaulter.tenant_id`** (`ENABLE + FORCE RLS`, InitPlan `(SELECT NULLIF(pg_catalog.current_setting('vaulter.tenant_id', true), '')::uuid)`), whereas FlexCRM host tables enforce **`flexcrm.company_id`** / **`flexcrm.visible_company_ids`**.
- **Mandatory Invariant:** Every `TenantSqlTransaction::run()` in `apps/office-files` sets **BOTH** `flexcrm.company_id = $company_id` AND `vaulter.tenant_id = $company_id` inside the single-RTT 7-GUC + `tenant_binding` CTE ([00-conventions-and-rls-templates.md §3](./00-conventions-and-rls-templates.md#3-one-roundtrip-7-guc-tenantsqltransaction-cte--runtime-binding-check)).
- **CRITICAL `PurgeDriveStepAction` Fail-Open Fix (`L2-23`):** Real `Vaulter\Drive\Operations\DriveContext` does **NOT** expose `$ctx->tenantId`, and upstream `PurgeDriveStepAction::execute()` (`line 60–76`) wraps drive purge inside `Tenancy::without(...)`, clearing session GUCs! Under `FORCE ROW LEVEL SECURITY` on `files.v_drives` and `files.doc_legal_holds`, cleared GUCs cause lookups to return **0 rows** (falsely treating an unverifiable drive as absent/unheld — a fail-open 402-ФЗ violation!).
  - **Exact Required Implementation:** Pass the trusted operation tenant reference (`$tenantRef`, validated against `$drive->tenant_id` on the real `Drive` model) into `PurgeDriveStepAction` and **`FlexCrmNodeDeletionGuard`** (invoked via upstream `NodeDeletionGuard` SPI across all 5 deletion paths, `L1-09`). Inside **every** deletion transaction — **BEFORE** looking up `$drive` or querying `files.doc_legal_holds` — reject an absent/empty tenant ref (distinguishing unverifiable lookup from completed purge!) and execute **one parameterized `SELECT pg_catalog.set_config(...)`** setting ALL 3 GUCs (NEVER invalid `SET LOCAL ... = ARRAY[:cid]::uuid[]`):
  ```sql
  -- Executed inside each deletion TX BEFORE reading files.v_drives or files.doc_legal_holds ($1 = trusted tenant UUID)
  SELECT
      pg_catalog.set_config('flexcrm.company_id',          $1::uuid::text,                 true) AS cid,
      pg_catalog.set_config('flexcrm.visible_company_ids', pg_catalog.format('{%s}', $1::uuid), true) AS vids,
      pg_catalog.set_config('vaulter.tenant_id',           $1::uuid::text,                 true) AS vtid;
  ```

---

## 2. Inventory of 74 Active `v_*` Vaulter Tables (`files.v_*`)

| Package / Group | Count | Exact Tables & Verified Real-Schema Notes |
|---|---|---|
| **Core** | 4 | `v_outbox`, `v_outbox_consumers`, `v_outbox_deliveries`, `v_idempotency_keys` |
| **Media** | 2 | `v_blobs` (`wrapped_dek text`, `status varchar(12) IN ('pending','committed','tombstoned','deleting','deleted')`, `delete_after_at` >= `217h`, `dedup_scope='tenant'`), `v_blob_references` (no `tenant_id`, FK `ON DELETE RESTRICT` to `v_blobs`) |
| **Drive** | 18 | `v_drives` (`tenant_id`, NO `company_id`), `v_nodes` (`tenant_id`, `drive_id`, `parent_id`, `inherit_grants`, `access_version`, `sequence`, `trashed_at`), `v_files`, `v_file_revisions` (`keep_forever`, `scan_status`), `v_file_revision_blobs`, `v_scan_{policy_states,obligations,backfill_runs,requests,evidence}`, **`v_node_grants`** (`tenant_id`, `node_id`, `subject_type`, `subject_id`, `role_key`, `role_version`, `scope`, `expires_at` — **NO `drive_id`, column is `role_key`**!), `v_node_shares`, `v_node_user_states`, `v_upload_sessions`, `v_upload_parts`, `v_activity`, `v_drive_change_heads`, `v_drive_changes` |
| **Documents** | 7 | `v_node_comments`, `v_documents` (`write_mode`, `collab_epoch`, `state_version`), `v_document_revisions`, `v_document_payloads`, `v_document_sync_states`, `v_document_revision_payloads`, `v_document_revision_sync_states` |
| **Collaboration** | 6 | `v_collaboration_heads`, `v_collaboration_updates`, `v_collaboration_receipts`, **`v_collaboration_permission_versions`** (`scope_key varchar(191) PK`, `version bigint`, `updated_at` — extended to 4-vector `drive:<id>`, `node:<id>`, `subject:<uid>`, `global`), `v_collaboration_client_ids` (`P0.4` UUID fix), `v_collaboration_commands` (`P0.4` UUID fix) |
| **Sheets** | 11 | `v_sheets_commands`, `v_sheets_exchange_jobs`, `v_sheets_exchange_admissions` (`P0.4` UUID `tenant_id`/`subject_id` fix), `v_sheets_realtime_links`, + **7 existing projection tables** (no `tenant_id`, populated by `PublishCellProjection` / read via `ReadCellProjection`): `v_sheets_projection_builds` (`id`, `document_id`, `generation`, `source_position`, `state`), `v_sheets_projection_heads` (`document_id PK`, `build_id`), `v_sheets_projection_sheets`, `v_sheets_projection_tables`, `v_sheets_projection_columns`, `v_sheets_projection_rows`, `v_sheets_projection_cells` (1-based `row_no`, `column_no`, `kind`, `literal`, `formula`, `calculated`, `calc_error`, `display_text`) |
| **Editor Pro** | 6 | `v_document_revision_pins`, `v_document_comment_anchors`, `v_document_suggestions`, `v_document_comment_states`, `v_document_exchange_jobs` (`P0.4` `ExchangeOperations.php:1017-1019` UUID fix), `v_document_sections` |
| **Vaulter AI** | 20 | 10 Core (`v_ai_read_tokens`, `v_ai_search_{pages,items}`, `v_ai_proposals`, `v_ai_proposal_payloads`, **`v_ai_owner_routes`**, **`v_ai_dispatches`** [backfilled & RLS-hardened in §3 below!], `v_ai_runs`, `v_ai_run_inputs`, `v_ai_run_steps`), 4 Chat (`v_ai_chat_{sessions,messages,events}`, `v_ai_tool_calls`), 1 Channel (`v_ai_channel_sessions`), 1 Secrets (`v_ai_provider_secrets`), 4 Documents (`v_ai_text_{commands,command_evidence,projection_heads,blocks}`) |

---

## 3. Vaulter Tree Covering Indexes & `v_ai_dispatches` Backfill + RLS Hardening (`L2-25`)

Host hardening on `files.v_ai_dispatches` MUST execute **strictly AFTER** the vendor `vaulter-ai` schema set creates `files.v_ai_owner_routes` and `files.v_ai_dispatches`. **Fail-Closed Migration Requirements (`L2-25`):**
1. The migration **MUST fail (`RAISE EXCEPTION`, SQLSTATE `42P01`)** if vendor `files.v_ai_dispatches` OR `files.v_ai_owner_routes` is missing (never silently skipping hardening behind `IF to_regclass(...) IS NOT NULL`!).
2. After backfilling `NULL` rows from `v_ai_owner_routes`, the migration **MUST validate EVERY row** in `files.v_ai_dispatches` — **including already-populated non-null rows** — against its route's `company_id` (`r.tenant_id::uuid`), raising `23514` if ANY row is `NULL`, lacks a matching route, or has a route-mismatched `company_id`, strictly **BEFORE** installing `NOT NULL`, `ENABLE + FORCE RLS`, and granting runtime access:

```sql
-- 3.1 Tree integrity & covering indexes on Vaulter tables (CONCURRENTLY => $withinTransaction = false)
ALTER TABLE files.v_nodes
    ADD CONSTRAINT chk_v_nodes_no_self_parent CHECK (parent_id IS NULL OR parent_id <> id);

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_nodes_tenant_drive_parent_active
    ON files.v_nodes (tenant_id, drive_id, parent_id, kind, name, id)
    WHERE trashed_at IS NULL;

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_nodes_tenant_drive_roots
    ON files.v_nodes (tenant_id, drive_id, id) INCLUDE (inherit_grants)
    WHERE parent_id IS NULL AND trashed_at IS NULL;

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_nodes_name_trgm_active
    ON files.v_nodes USING gin (name ext.gin_trgm_ops)
    WHERE trashed_at IS NULL;

-- Real v_node_grants schema: NO drive_id, column is role_key (not role)
CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_node_grants_tenant_subject_node
    ON files.v_node_grants (tenant_id, subject_type, subject_id, node_id)
    INCLUDE (scope, role_key, expires_at);

-- 3.2 v_ai_dispatches hardening (STRICT FAIL-CLOSED ORDER: ASSERT VENDOR TABLES -> ADD -> BACKFILL ->
--     VALIDATE EVERY ROW INCLUDING PRE-POPULATED -> TRIGGER -> NOT NULL -> FORCE RLS -> GRANT!)
DO $$
BEGIN
    IF to_regclass('files.v_ai_dispatches') IS NULL
       OR to_regclass('files.v_ai_owner_routes') IS NULL THEN
        RAISE EXCEPTION 'Hardening aborted: vendor files.v_ai_dispatches or files.v_ai_owner_routes is missing'
            USING ERRCODE = '42P01';
    END IF;
END $$;

ALTER TABLE files.v_ai_dispatches ADD COLUMN IF NOT EXISTS company_id uuid;

-- Backfill NULL dispatches via v_ai_owner_routes(proposal_id)
UPDATE files.v_ai_dispatches d
   SET company_id = r.tenant_id::uuid
  FROM files.v_ai_owner_routes r
 WHERE r.proposal_id = d.proposal_id
   AND d.company_id IS NULL;

-- L2-25: Validate EVERY row (including already-populated non-null rows!) against v_ai_owner_routes BEFORE enabling runtime access!
DO $$
DECLARE v_invalid bigint;
BEGIN
    SELECT count(*) INTO v_invalid
      FROM files.v_ai_dispatches d
      LEFT JOIN files.v_ai_owner_routes r ON r.proposal_id = d.proposal_id
     WHERE d.company_id IS NULL
        OR r.proposal_id IS NULL
        OR d.company_id IS DISTINCT FROM r.tenant_id::uuid;
    IF v_invalid > 0 THEN
        RAISE EXCEPTION 'Refusing runtime access on files.v_ai_dispatches: % row(s) have NULL, missing-route, or route-mismatched company_id', v_invalid
            USING ERRCODE = '23514';
    END IF;
END $$;

-- Enforce routing consistency on BOTH INSERT AND UPDATE (blocks cross-company retargeting!)
CREATE OR REPLACE FUNCTION files.trg_v_ai_dispatches_set_company()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE route_tenant uuid;
BEGIN
    SELECT r.tenant_id::uuid INTO route_tenant
      FROM files.v_ai_owner_routes r
     WHERE r.proposal_id = NEW.proposal_id;
    IF route_tenant IS NULL THEN
        RAISE EXCEPTION 'Cannot resolve tenant_id for v_ai_dispatches proposal_id %', NEW.proposal_id
            USING ERRCODE = '23503';
    END IF;
    IF TG_OP = 'UPDATE' AND route_tenant IS DISTINCT FROM OLD.company_id THEN
        RAISE EXCEPTION 'Cross-company retargeting on files.v_ai_dispatches prohibited' USING ERRCODE = '42501';
    END IF;
    IF NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '') IS NOT NULL
       AND route_tenant <> pg_catalog.current_setting('flexcrm.company_id', true)::uuid THEN
        RAISE EXCEPTION 'Cross-company write into files.v_ai_dispatches refused' USING ERRCODE = '42501';
    END IF;
    NEW.company_id := route_tenant;
    RETURN NEW;
END $$;

CREATE TRIGGER trg_v_ai_dispatches_company
    BEFORE INSERT OR UPDATE OF proposal_id, company_id ON files.v_ai_dispatches
    FOR EACH ROW EXECUTE FUNCTION files.trg_v_ai_dispatches_set_company();

ALTER TABLE files.v_ai_dispatches ALTER COLUMN company_id SET NOT NULL;

-- Explicitly enable ENABLE + FORCE RLS + 4 command-specific Template A policies + system policy on v_ai_dispatches!
ALTER TABLE files.v_ai_dispatches ENABLE ROW LEVEL SECURITY;
ALTER TABLE files.v_ai_dispatches FORCE  ROW LEVEL SECURITY;
-- Apply Template A (p_v_ai_dispatches_{select,insert,update,delete} TO office_files_runtime, office_files_worker
-- + p_v_ai_dispatches_system TO office_files_maintenance, office_files_migrator) and verify under V5!

CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_v_ai_dispatches_company_state_avail
    ON files.v_ai_dispatches (company_id, state, available_at) WHERE state = 'ready';
```

---

## 4. FlexCRM Host Tables in Schema `files` (12 Tables — ALL `ENABLE + FORCE RLS`)

Explicit `DENY` (`PR-V1`) is **rejected**. Confidential folder isolation uses **Limited Access (`inherit_grants = false`)** backed by the materialized Closure Table `files.v_node_ancestors` (`crosses_boundary`).

**CRITICAL Projection Privilege Separation (`L2-21`):** The 6 local authorization projection tables (`ref_org_users`, `ref_acc_roles`, `ref_org_companies`, `ref_org_departments`, `ref_org_members`, `crm_entity_acl_entries`) are **`SELECT`-ONLY for `office_files_runtime`** (`REVOKE INSERT, UPDATE, DELETE, TRUNCATE FROM office_files_runtime;`). Writes are granted strictly to **`office_files_worker`** (the authenticated Outbox/Wire projection consumer) under command-specific worker write policies (`FOR SELECT TO office_files_runtime, office_files_worker`; `FOR INSERT`/`FOR UPDATE`/`FOR DELETE TO office_files_worker` on active `flexcrm.company_id`; `system` policy `TO office_files_maintenance, office_files_migrator`). Thus the HTTP runtime evaluating ACLs can NEVER alter its own authorization inputs!

| Table | PK & Key Columns (Exact Types) | Constraints, Indexes, Grants & RLS |
|---|---|---|
| **`v_node_ancestors`** | `PK (tenant_id uuid, drive_id uuid, ancestor_id uuid, descendant_id uuid)`, `depth smallint NN`, **`crosses_boundary boolean NOT NULL DEFAULT false`** | `CHECK (depth >= 0 AND (depth = 0) = (ancestor_id = descendant_id))`, `CHECK (depth > 0 OR crosses_boundary = false)`; same-schema FKs `ancestor_id`/`descendant_id -> v_nodes(id) ON DELETE CASCADE`; partial covering `idx_v_node_ancestors_open_anc (tenant_id, drive_id, ancestor_id, descendant_id) INCLUDE (depth) WHERE crosses_boundary = false`, `open_desc`, `desc_full`. **Command-Specific Dual-GUC RLS:** `FOR SELECT` `tenant_id = ANY ((SELECT ...)::uuid[]) AND tenant_id = vaulter.tenant_id`; `FOR INSERT`/`FOR UPDATE`/`FOR DELETE` strictly `tenant_id = flexcrm.company_id AND tenant_id = vaulter.tenant_id` + `system` |
| `ref_org_users` | `PK (company_id uuid, id uuid)`, `is_active bool DEFAULT true`, `synced_at timestamptz` | Local morphMap projection (0 imports from `crm-core`, satisfies `RegisteredSubjectType`). **`SELECT`-only for `office_files_runtime`; writes strictly `office_files_worker` (`L2-21`)** |
| `ref_acc_roles` | `PK (company_id uuid, id uuid)`, `slug text NN`, `synced_at timestamptz` | Local morphMap projection for single `active_role_id` subject. **`SELECT`-only for `office_files_runtime`; writes strictly `office_files_worker` (`L2-21`)** |
| `ref_org_companies` | `PK (company_id uuid, id uuid)`, `synced_at timestamptz` | Local morphMap projection for company-level folder grants. **`SELECT`-only for `office_files_runtime`; writes strictly `office_files_worker` (`L2-21`)** |
| `ref_org_departments` | `PK (company_id uuid, id uuid)`, `path ext.ltree NN`, `synced_at timestamptz` | Local morphMap projection; GiST `(path)` for `ltree` ancestor enumeration. **`SELECT`-only for `office_files_runtime`; writes strictly `office_files_worker` (`L2-21`)** |
| **`ref_org_members`** | `PK (company_id uuid, user_id uuid, department_id uuid)`, `member_role text CHECK IN ('member','head','deputy')`, `is_primary bool DEFAULT false`, `is_active bool DEFAULT true`, `synced_at timestamptz` | Local membership projection synced from `crm-core` Outbox (`org.department_member.*`) enabling 0-RTT `subjectsFor($actor)` dept & head resolution. **`SELECT`-only for `office_files_runtime`; writes strictly `office_files_worker` (`L2-21`)** |
| **`crm_entity_acl_entries`** | `PK (company_id uuid, drive_id uuid, subject_type text, subject_id uuid)`, `entity_type text CHECK IN ('crm_deal','cns_object')`, `entity_id uuid NN`, `acl_epoch bigint NN`, `vaulter_role text CHECK IN ('previewer','reader','commenter','writer','organizer','owner')`, `updated_at` | `subject_type IN ('org_user','acc_role','org_company','org_department')`; `idx (company_id, entity_type, entity_id)`. Synced via Outbox + pre-TX `WireClient` prefetch (0 network I/O in TX). **`SELECT`-only for `office_files_runtime`; writes strictly `office_files_worker` (`L2-21`)** |
| **`doc_templates`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `code text NN`, `title text NN`, `engine text CHECK IN ('typst_system','ooxml_declarative','tiptap_typst')`, `entity_scope text NN`, `is_system bool DEFAULT false`, `is_active bool DEFAULT true`, `active_version_id uuid NULL` (deferred FK -> `doc_template_versions SET NULL`), `created_by_user_id uuid NN`, `created_at/updated_at` | `UQ (company_id, code)`; `idx (company_id, entity_scope, is_active)`. **RLS:** Command-specific Template A |
| `doc_template_versions` | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `template_id uuid FK -> doc_templates CASCADE`, `version_no int CHECK (>0)`, `source_node_id uuid NN` (logical — NO `ON DELETE RESTRICT` FK to `v_*`), `source_revision_id uuid NN`, `source_blob_sha256 char(64) NN`, `schema_variables jsonb DEFAULT '[]'`, `sanitizer_report jsonb DEFAULT '{}'`, `created_by_user_id uuid NN`, `created_at` | `UQ (company_id, template_id, version_no)`. **RLS:** Command-specific Template A |
| **`doc_render_jobs`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `idempotency_key varchar(96) NN` (`jcs-sha256-v1:...`), `template_id/template_version_id FK`, `target_drive_id/target_folder_node_id uuid NN`, `output_format text CHECK IN ('docx','pdf','pdf_a2b')`, `status text CHECK IN ('queued','rendering','completed','failed')`, `source_entity_{type,id}`, `legal_hold_policy_json jsonb NULL` (atomic 402-ФЗ hold placed in same TX as output revision before emitting `files.render.completed`), `data_snapshot_jcs jsonb NN`, `data_snapshot_sha256 char(64) NN`, `output_{node_id,revision_id,blob_ref,sha256,size_bytes}`, `requested_by_user_id/requested_active_role uuid NN`, `error_{code,detail}`, `started_at/finished_at/created_at` | `UQ (company_id, idempotency_key)`; `CHECK (status <> 'completed' OR (output_node_id IS NOT NULL AND output_revision_id IS NOT NULL AND output_blob_ref IS NOT NULL AND output_sha256 IS NOT NULL))`; `idx (company_id, status, created_at)`. **RLS:** Command-specific Template A |
| **`doc_legal_holds`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `drive_id uuid NN`, `target_type text CHECK IN ('drive','node','file_revision')`, `target_id uuid NN`, `basis_code text CHECK IN ('fz402_art29','nk_art23','hr_archive','litigation','audit')`, `case_reference text`, `reporting_year smallint CHECK (1990..2200)`, `retention_years smallint CHECK (>=5)`, `hold_until timestamptz`, `placed_by_user_id/placed_at`, `released_at/released_by_user_id/release_reason`, **`break_glass_approver_user_id uuid NULL`, `break_glass_ticket text NULL`, `break_glass_attestation_sha256 bytea NULL`** | **ZERO `ON DELETE RESTRICT` FKs to `v_*`**; statutory fields CHECK; release fields CHECK (`length(trim(release_reason))>=10`); dual-control CHECK (`break_glass_approver_user_id IS NULL OR (released_at IS NOT NULL AND break_glass_approver_user_id <> released_by_user_id AND char_length(btrim(break_glass_ticket)) >= 8 AND octet_length(break_glass_attestation_sha256) = 32)`); partial active indexes `(company_id, target_type, target_id, id) WHERE released_at IS NULL` & `(company_id, drive_id, id) WHERE released_at IS NULL`. **`REVOKE UPDATE, DELETE, TRUNCATE FROM office_files_runtime, office_files_worker` (`L2-22`)** (**ZERO direct runtime/worker `UPDATE` or `DELETE` grants or policies**; `SELECT, INSERT` only — extensions & releases strictly via the 3 separate audited ops in §4.1!). **Trigger:** `trg_doc_legal_holds_enforce()` |
| `v_ai_run_delegations` | `run_id uuid PK FK -> v_ai_runs(run_id) CASCADE`, `company_id uuid NN`, `initiator_user_id/active_role_id uuid NN`, `policy_epoch/tariff_epoch bigint`, `secret_sha256 bytea CHECK (octet_length=32)` (CSPRNG `random_bytes(32)`, NEVER `uuidv7`), `pv_vector jsonb NN`, `max_uses smallint DEFAULT 1 CHECK (1..16)`, `uses_count smallint DEFAULT 0 CHECK (<=max_uses)`, `issued_at`, `expires_at`, `revoked_at` | **`CHECK (expires_at > issued_at AND expires_at <= issued_at + interval '900 seconds')`**; never stored in `v_ai_run_inputs`. **RLS:** Command-specific Template A |

### 4.1 402-ФЗ Legal Hold Frozen-Target Immutability Trigger & 3 Separate Audited Operations (`L2-22`, `L2-02`, `L2-37`)

Runtime and worker roles hold **`SELECT, INSERT` ONLY** on `files.doc_legal_holds` (`REVOKE UPDATE, DELETE, TRUNCATE ON files.doc_legal_holds FROM office_files_runtime, office_files_worker;` — **ZERO direct runtime/worker `UPDATE` or `DELETE` grants or RLS policies!**). Target identity, company, drive, and statutory basis are **permanently frozen after placement**, and early statutory break-glass release requires BOTH a separately authorized database role (`office_files_maintenance`) AND atomic dual-control 2-person attestation (NEVER an unprivileged GUC flag!):

```sql
CREATE OR REPLACE FUNCTION files.trg_doc_legal_holds_enforce()
RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE expected_until timestamptz;
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Physical DELETE on files.doc_legal_holds prohibited (402-FZ Art. 29)' USING ERRCODE = '42501';
    END IF;
    IF NEW.basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive') THEN
        expected_until := pg_catalog.make_timestamptz(NEW.reporting_year + GREATEST(5, NEW.retention_years) + 1, 1, 1, 0, 0, 0, 'UTC');
        IF NEW.hold_until < expected_until THEN
            RAISE EXCEPTION 'hold_until (%) < statutory minimum (%)', NEW.hold_until, expected_until USING ERRCODE = '22023';
        END IF;
    END IF;
    IF TG_OP = 'UPDATE' THEN
        IF OLD.released_at IS NOT NULL THEN
            RAISE EXCEPTION 'Released legal hold row is permanently immutable' USING ERRCODE = '42501';
        END IF;
        -- Freeze protected target, company, drive, statutory basis & placement provenance on every UPDATE!
        IF NEW.company_id        IS DISTINCT FROM OLD.company_id
        OR NEW.drive_id          IS DISTINCT FROM OLD.drive_id
        OR NEW.target_type       IS DISTINCT FROM OLD.target_type
        OR NEW.target_id         IS DISTINCT FROM OLD.target_id
        OR NEW.basis_code        IS DISTINCT FROM OLD.basis_code
        OR NEW.reporting_year    IS DISTINCT FROM OLD.reporting_year
        OR NEW.placed_by_user_id IS DISTINCT FROM OLD.placed_by_user_id
        OR NEW.placed_at         IS DISTINCT FROM OLD.placed_at THEN
            RAISE EXCEPTION 'Legal hold target, company, drive, basis and provenance are immutable after placement'
                USING ERRCODE = '42501';
        END IF;
        -- Monotonic retention_years & hold_until (indefinite NULL hold cannot be shortened to finite; finite cannot decrease)
        IF (OLD.retention_years IS NOT NULL AND (NEW.retention_years IS NULL OR NEW.retention_years < OLD.retention_years))
        OR (OLD.hold_until IS NULL AND NEW.hold_until IS NOT NULL)
        OR (OLD.hold_until IS NOT NULL AND (NEW.hold_until IS NULL OR NEW.hold_until < OLD.hold_until)) THEN
            RAISE EXCEPTION 'Cannot shorten retention_years or hold_until on active legal hold' USING ERRCODE = '42501';
        END IF;
        -- Early statutory release requires privileged break-glass definer/maintenance + dual-control 2-person attestation!
        IF NEW.released_at IS NOT NULL AND OLD.basis_code IN ('fz402_art29', 'nk_art23', 'hr_archive')
           AND (OLD.hold_until IS NULL OR OLD.hold_until > clock_timestamp())
           AND (
               current_user NOT IN ('org_tree_reader', 'office_files_maintenance')
               OR NEW.break_glass_approver_user_id IS NULL
               OR NEW.released_by_user_id IS NULL
               OR NEW.break_glass_approver_user_id = NEW.released_by_user_id
               OR NEW.break_glass_attestation_sha256 IS NULL
               OR octet_length(NEW.break_glass_attestation_sha256) <> 32
               OR NEW.break_glass_ticket IS NULL
               OR char_length(btrim(NEW.break_glass_ticket)) < 8
           ) THEN
            RAISE EXCEPTION 'Early statutory 402-FZ release restricted to audited 2-person break-glass operation' USING ERRCODE = '42501';
        END IF;
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER trg_doc_legal_holds_guard
    BEFORE INSERT OR UPDATE OR DELETE ON files.doc_legal_holds
    FOR EACH ROW EXECUTE FUNCTION files.trg_doc_legal_holds_enforce();
```

**3 Separate Audited `SECURITY DEFINER` Operations (`M6` Legal Hold Definers — `L2-22`, `L2-02`, `L2-37`):** Installed strictly in the **privileged DBA bootstrap step** owned by **`org_tree_reader`** ([ddl/00 §5.1](./00-conventions-and-rls-templates.md#51-privileged-dba-definer-bootstrap--complete-write-exception-table-l2-02-l2-12-l2-37), write exception #9, required because `files.doc_legal_holds` enforces `FORCE ROW LEVEL SECURITY`!), pinned `SET search_path = pg_catalog, files, pg_temp`, `REVOKE ALL FROM PUBLIC`:
1. **`files.extend_legal_hold_v1(p_hold_id uuid, p_new_hold_until timestamptz, p_new_retention_years smallint, p_actor_id uuid)`** (`GRANT EXECUTE TO office_files_runtime, office_files_worker`): verifies `flexcrm.account_id IS NOT NULL`, `company_id = flexcrm.company_id`, `p_actor_id = flexcrm.actor_id`, extends `hold_until` monotonically (`p_new_hold_until > OLD.hold_until`) and `retention_years` non-decreasingly, and returns the updated row for audit emission.
2. **`files.release_expired_legal_hold_v1(p_hold_id uuid, p_actor_id uuid, p_reason text)`** (`GRANT EXECUTE TO office_files_runtime, office_files_worker`): verifies `flexcrm.account_id IS NOT NULL`, `company_id = flexcrm.company_id`, `p_actor_id = flexcrm.actor_id`, `char_length(btrim(p_reason)) >= 10`, and permits release **STRICTLY** for non-statutory (`litigation`/`audit`) holds OR statutory holds with `hold_until <= clock_timestamp()` (explicitly forbidding early statutory release!).
3. **`files.break_glass_release_legal_hold_v1(p_hold_id uuid, p_primary_actor_id uuid, p_approver_actor_id uuid, p_ticket_ref text, p_dual_control_token_sha256 bytea, p_reason text)`** (**`GRANT EXECUTE TO office_files_maintenance` ONLY — NEVER `office_files_runtime` or `office_files_worker`!**): verifies `pg_has_role(session_user, 'office_files_maintenance', 'MEMBER')`, enforces dual-control 2-person approval (`p_primary_actor_id <> p_approver_actor_id`), 32-byte attestation digest (`octet_length = 32`), ticket ref (`>= 8` chars) & reason (`>= 10` chars), and **atomically records BOTH distinct maintenance actors (`released_by_user_id`, `break_glass_approver_user_id`), `break_glass_ticket`, and `break_glass_attestation_sha256` on `files.doc_legal_holds`** before returning the row for mandatory WORM audit emission.

- **Deadlock-Free Global Lock Rank:** `T(1) < D(2) < TreeLock(3) < N(4, id ASC) < F(5, id ASC) < R(6, id ASC) < H(7, id ASC)` — each tier locked by a separate `ORDER BY id ASC` query. All 12 host tables + `v_ai_dispatches` apply command-specific `ENABLE + FORCE RLS` + `system` policy for `office_files_maintenance, office_files_migrator`.

---

## 5. Laravel Migration Class Mapping (`apps/office-files`)

| Order | Migration Class / File | `$withinTransaction` | Notes |
|---|---|---|---|
| `01` | `2026_01_01_000006_create_tenant_files_vaulter_and_legal_holds.php` ([example](../../examples/migrations/2026_01_01_000006_create_tenant_files_vaulter_and_legal_holds.php)) | `true` | Wraps 74 `v_*` + backfills & hardens `v_ai_dispatches` (`BEFORE INSERT OR UPDATE` + `NOT NULL` + RLS) + 12 host tables (`SELECT`-only `ref_*`/`crm_entity_acl_entries` for runtime) + frozen `trg_doc_legal_holds_guard` + 3 audited legal-hold ops + command-specific `ENABLE+FORCE` RLS |
| `02` | `2026_01_01_000007_add_tenant_files_concurrent_indexes.php` | **`false`** | `CREATE INDEX CONCURRENTLY` on `v_nodes`, `v_node_grants`, `v_ai_dispatches` |
