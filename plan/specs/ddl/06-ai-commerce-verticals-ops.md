# DDL-06: AI/RAG/Egress (`ai*`), Commerce (`commerce`), Office Ops (`office_ops`) & Construction (`vert_construction`)

> **Hub:** [S01-database-ddl-and-rls-matrix.md](../S01-database-ddl-and-rls-matrix.md) | **Conventions:** [00-conventions-and-rls-templates.md](./00-conventions-and-rls-templates.md)  
> **Macro-Cells:** `apps/ai-gateway` (`ai`, `ai_agt`, `ai_knk`, `ai_pxm` — owner `ai_gateway_owner`) & `apps/crm-core` (`commerce`, `office_ops`, `vert_construction` — owner `crm_core_owner`). Zero `float`, zero cross-schema FKs (`V3`).  
> **Utility & Definer Grants (`L2-02`, `L2-37`):** `flexcrm_archiver` & `flexcrm_replicator` hold explicit `USAGE` + `SELECT` on all tables/sequences + `ALTER DEFAULT PRIVILEGES FOR ROLE <cell>_owner` **AND `FOR ROLE <cell>_migrator`** across all 7 schemas; `org_tree_reader` definers install strictly in the privileged DBA bootstrap step ([ddl/00 §5.1](./00-conventions-and-rls-templates.md#51-privileged-dba-definer-bootstrap--complete-write-exception-table-l2-02-l2-12-l2-37)).

---

## 1. AI, Agent Runtime, RAG & Governed Egress (`ai`, `ai_agt`, `ai_knk`, `ai_pxm`)

Physical schema isolation resolves the verified table-name collision where both `agentools-postgres` and `knowkit` create unprefixed `outbox` and `inbox` tables. All host tables use command-specific Template A `ENABLE + FORCE RLS` ([ddl/00 §4.1](./00-conventions-and-rls-templates.md#41-template-a--standard-company-owned-table-4-command-specific-policies-zero-or)).

### 1.1 Schema `ai` (`ai-gateway/*` — 11 Host Tables, `ENABLE + FORCE RLS` Template A)

| Table | PK & Key Columns (Exact Types) | Constraints & Indexes |
|---|---|---|
| **`ai_pii_map`** | `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `scope_type ('session'\|'run')`, `scope_id uuid NN`, `category ('PERSON'\|'PHONE'\|'EMAIL'\|'PASSPORT'\|'SNILS'\|'INN_FL'\|'CARD'\|'BANK_ACC_FL'\|'ADDRESS')`, `slot_code varchar(16)`, `placeholder_key varchar(48) CHECK (~ '^\[\[PII:[A-Z_]{2,16}:[a-z][0-9]{3,6}(?::[a-z]{3,5})?\]\]$')`, `session_blind_hmac bytea(32)` (HKDF), `subject_erasure_hmac bytea(32)` (152-ФЗ Art. 21), `source_entity_{type,id}`, `ciphertext bytea NN` (AES-256-GCM+AAD), `gcm_nonce bytea(12)`, `gcm_tag bytea(16)`, `kms_key_version int>0`, `created_at`, `expires_at` | **Never leaves `acc_<hex>` (152-ФЗ)**; `CHECK (expires_at > created_at AND expires_at <= created_at + interval '90 days')`; `UQ (company_id, scope_type, scope_id, placeholder_key)`; `UQ (company_id, scope_type, scope_id, category, session_blind_hmac)`; `idx (company_id, subject_erasure_hmac)`; `WITH (autovacuum_parallel_workers=2)` |
| `ai_rag_source_bindings` | `id uuid PK`, `company_id uuid NN`, `knowkit_source_id/knowkit_revision_id char(26) COLLATE "C"`, `source_system ('vaulter'\|'crm'\|'chatom'\|'soc'\|'tsk')`, `source_entity_{type,id}`, `drive_id uuid`, `folder_ltree/org_scope_ltree ext.ltree`, `visibility_scope`, `owner_actor_id`, `acl_epoch bigint`, `taint_level ('T_SYSTEM'\|'U_INTERNAL_CONTENT'\|'U_EXTERNAL_UNTRUSTED')`, `taint_flags jsonb`, `is_tombstoned/tombstoned_at` | `UQ (company_id, knowkit_revision_id)`; GiST `(folder_ltree)`, GiST `(org_scope_ltree)`; `WITH (autovacuum_parallel_workers=4)` |
| **`ai_catalog_mounts`** | `id uuid PK`, `company_id uuid NN`, `catalog_code varchar(64)`, `remote_catalog_{tenant,kb}_ulid char(26) COLLATE "C"`, `pinned_snapshot_ulid char(26) COLLATE "C"`, `manifest_digest char(64)`, `tariff_feature_key varchar(64)`, `max_disclosure_mode`, `state ('active'\|'revoked')`, `mounted_at/revoked_at` | Replaces same-DB `knowkit.catalog_mounts` FK across `acc_<hex> -> flexcrm_catalogs`; `UQ (company_id, catalog_code)` |
| `ai_agent_definitions_overlay` | `id uuid PK`, `company_id uuid NN`, `agent_slug varchar(64)`, `revision_no int>0`, `status ('draft'\|'published'\|'archived'\|'killed')`, `agent_role_id uuid NN`, `pinned_core_tools/tool_allowlist jsonb`, `max_credits_per_run numeric(38,0)>0`, `egress_pii_mode ('rf_local_only'\|'masked_egress')`, `last_editor_identity_id uuid NN`, `publisher_identity_id uuid` | **SoD CHECK:** `CHECK (status <> 'published' OR (publisher_identity_id IS NOT NULL AND publisher_identity_id IS DISTINCT FROM last_editor_identity_id))`; `UQ (company_id, agent_slug, revision_no)` |
| `ai_agent_runs_overlay` | `run_id uuid PK`, `company_id uuid NN`, `session_id uuid NN`, `agent_definition_id uuid FK`, `origin_surface ('chatom'\|'vaulter_office'\|'mcp_external'\|'api_rest')`, `initiator_{actor,identity}_id`, `active_role_id`, `policy_epoch/tariff_epoch bigint`, `taint_integrity_level ('T_SYSTEM'\|'T_USER_DIRECT'\|'U_INTERNAL_CONTENT'\|'U_EXTERNAL_UNTRUSTED')`, `trusted_intent_classes jsonb`, `{reserved,captured}_credits numeric(38,0)>=0`, `status`, `traceparent` | Monotonic FIDES taint latch; `idx (company_id, session_id, created_at DESC)` |
| **`ai_llm_dispatch_guards`** | `id uuid PK`, `company_id uuid NN`, `run_id uuid FK`, `attempt_key varchar(96) NN`, `cllm_metering_record_id/tariffler_reservation_id uuid NN`, `dispatch_state ('authorized'\|'dispatching'\|'settled'\|'unknown'\|'aborted_replayed')`, `provider_job_id` | Local CAS preventing double-spend on replayed `authorize_dispatch`; `UQ (company_id, attempt_key)`; partial `idx WHERE dispatch_state IN ('dispatching','unknown')` |
| `ai_hitl_approval_overlays` | `preview_id uuid PK`, `company_id uuid NN`, `run_id uuid FK`, `agentools_preview_id text`, `vaulter_proposal_id uuid`, `tool_canonical_name varchar(64)`, `contract_hash varchar(72)`, `at1_idempotency_key varchar(132) CHECK (~ '^at1:[A-Za-z0-9_-]{8,128}$')`, `args_fingerprint varchar(72) CHECK (~ '^sha-256:[a-f0-9]{64}$')`, **`required_domain_capability varchar(96) CHECK (!~ '\*' AND <> 'ai.*')`**, `target_entity_{type,id}`, `expected_entity_version bigint>=0`, `{initiator,approver}_{actor_id,active_role_id,policy_epoch}`, `status`, `expires_at` | **`CHECK (expires_at > created_at AND expires_at <= created_at + interval '300 seconds')`**; `CHECK (agentools_preview_id IS NOT NULL OR vaulter_proposal_id IS NOT NULL)`; `idx (company_id, at1_idempotency_key, created_at DESC)` |
| `ai_tool_policies` | `id uuid PK`, `company_id uuid NN`, `tool_canonical_name varchar(64)`, `contract_hash varchar(72)`, `pinned_schema_sha256 char(64)`, `risk_class CHECK IN ('read','compute_metered','mutate_reversible','mutate_irreversible','external_egress')`, `is_quarantined bool DEFAULT false`, `updated_at` | External MCP rug-pull pinning (`UQ (company_id, tool_canonical_name)`) |
| `ai_taint_sessions` | `session_id uuid PK`, `company_id uuid NN`, `max_taint_level varchar(24)`, `trusted_intent_classes jsonb`, `fenced_at timestamptz`, `updated_at` | Session-level FIDES P-T / P-F tracking & role-switch fence |
| `ai_tool_dedupe` | `id uuid PK`, `company_id uuid NN`, `at1_idempotency_key varchar(132)`, `args_fingerprint varchar(72)`, `http_status smallint`, `response_json jsonb`, `expires_at timestamptz` | 24h `at1:` replay cache; `UQ (company_id, at1_idempotency_key)` |
| `ai_stream_events` | `id uuid PK`, `company_id uuid NN`, `session_id/run_id uuid NN`, `seq_id bigint>0`, `event_type`, `payload jsonb`, `expires_at DEFAULT now() + interval '7 days'` | Durable cursor replay for Reverb / SSE reconnect; `UQ (company_id, session_id, seq_id)` |

### 1.2 Schemas `ai_agt`, `ai_knk` & `ai_pxm`

- **`ai_agt` (`agentools-postgres` — 40+ unprefixed tables, `text` IDs):** `agentools_events`, `confirmation_{previews,proofs,consumed_tokens}` (`PR-AGT-4` expands `channel CHECK` to add `'api','mcp'`), `action_submissions`, `source_{fences,invalidation_receipts,tombstones}`, `payload_refs`, `outbox`, `inbox`. Command-specific **`ENABLE + FORCE RLS`** on `tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), ''))`.
- **`ai_knk` (`knowkit` + `pgvector` — 64 unprefixed tables, `kk_ulid char(26)`):** `tenants`, `knowledge_bases`, `sources`, `source_versions`, `document_revisions`, `chunks`, `lexical_documents`, `vector_documents_halfvec`, `vector_documents_binary`, `resolution_{manifests,artifacts}`, `tombstones`, `outbox`, `inbox`. Command-specific **`ENABLE + FORCE RLS`** on `tenant_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.knowkit_tenant_ulid', true), ''))`.
  - **Persistent HNSW Indexes (`PR-KNK-3`, parameterized `ext` extension schema, eliminating per-query temp HNSW build!):**
    ```sql
    -- Standard tenant DB (<=500k chunks): halfvec(1024) cosine HNSW (~0.27 GiB/100k, ~2.72 GiB/1M)
    CREATE INDEX idx_knk_vec_halfvec_1024_hnsw ON ai_knk.vector_documents_halfvec
        USING hnsw ((embedding::ext.halfvec(1024)) ext.halfvec_cosine_ops) WITH (m = 16, ef_construction = 64);
    -- Large tenants (>500k chunks) & central RO flexcrm_catalogs.knk_cat: bit(1024) Hamming HNSW + halfvec top-100 rescore
    CREATE INDEX idx_knk_vec_bit_1024_hnsw ON ai_knk.vector_documents_binary
        USING hnsw ((quantized::bit(1024)) ext.bit_hamming_ops) WITH (m = 16, ef_construction = 64);
    ```
  - Every ANN query under RLS MUST run `SET LOCAL hnsw.iterative_scan = 'relaxed_order'; SET LOCAL hnsw.max_scan_tuples = 20000; SET LOCAL hnsw.scan_mem_multiplier = 2;`.
- **`ai_pxm` (`axiomasoft/proxyma-core` — 32 `pxm_*` tables):** `pxm_budgets`, `pxm_permits`, `pxm_attempts`, `pxm_operations`, `pxm_demands`, `pxm_quota_windows`, `pxm_reconcile_cursors`, `pxm_{route,route_target,target,profile}_health`, `pxm_probe_claims`, etc.
  - **Fail-Closed `ENABLE + FORCE RLS`:** Command-specific policies matching `(SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL AND (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid) IS NOT NULL AND tenant_key = ((SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')) || ':' || (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')))` (prevents `':'` match when GUCs are unset!).
  - **Narrow `SECURITY DEFINER` Construction Joint Claim (`ai_pxm.claim_send_locked_v1`, `L3-11`):** Co-located in `acc_<hex>` so `vert_construction` `OwnerAuthority` can atomically lock `cns_external_submissions` and claim a Proxyma send permit on one DB connection **without violating `V6`/`V7` (zero foreign-schema table grants) or `W12` (zero raw vertical cross-table DML!)**:
    ```sql
    -- Owned by ai_gateway_owner (V2 pinned search_path, REVOKE ALL FROM PUBLIC; ZERO raw table grants on ai_pxm.* to crm_core_*!)
    CREATE OR REPLACE FUNCTION ai_pxm.claim_send_locked_v1(
        p_endpoint_key     text,
        p_idempotency_key  varchar(96),
        p_owner_entity_ref text,
        p_payload_sha256   char(64),
        p_lease_seconds    int DEFAULT 60
    ) RETURNS TABLE(operation_id uuid, permit_id uuid, claim_status text)
    LANGUAGE plpgsql SECURITY DEFINER
    SET search_path = pg_catalog, ai_pxm, pg_temp AS $$
    DECLARE
        v_account_id uuid := NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid;
        v_company_id uuid := NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid;
        v_tenant_key text;
    BEGIN
        IF v_account_id IS NULL OR v_company_id IS NULL THEN
            RAISE EXCEPTION 'Tenant GUC context required for ai_pxm.claim_send_locked_v1' USING ERRCODE = '42501';
        END IF;
        v_tenant_key := v_account_id::text || ':' || v_company_id::text;
        -- Atomically claims/replays Proxyma operation + GCRA permit strictly under v_tenant_key inside caller TX
        RETURN QUERY SELECT op.operation_id, op.permit_id, op.claim_status
          FROM ai_pxm.internal_claim_operation(v_tenant_key, p_endpoint_key, p_idempotency_key, p_owner_entity_ref, p_payload_sha256, LEAST(GREATEST(p_lease_seconds, 10), 300)) AS op;
    END $$;
    REVOKE ALL ON FUNCTION ai_pxm.claim_send_locked_v1(text, varchar, text, char, int) FROM PUBLIC;
    GRANT USAGE ON SCHEMA ai_pxm TO crm_core_runtime, crm_core_worker;
    GRANT EXECUTE ON FUNCTION ai_pxm.claim_send_locked_v1(text, varchar, text, char, int)
        TO ai_gateway_runtime, ai_gateway_worker, crm_core_runtime, crm_core_worker;
    ```
    *Verification (`V6`/`W12`):* Direct `SELECT`/`INSERT`/`UPDATE`/`DELETE` on `ai_pxm.pxm_*` under `crm_core_runtime` MUST raise `42501 permission denied`, while atomic submission via `ai_pxm.claim_send_locked_v1()` succeeds inside the single `TenantSqlTransaction`.

---

## 2. Schema `commerce` (`crm-core/TenantCommerce` — 113 `cmz_*` + 3 Host `tcom_*`)

- **113 `cmz_*` Tables (`Commerz` `schema_scope = tenant`, 0 `tenant_id` columns):** Includes `core`, `catalog`, `pricing`, `sales` (with `P0.7` split-placement invariant `UNIQUE(cart_id, placement_id)` replacing unconditional `UNIQUE(cart_id)`), `b2b` (`b2b_quote_requests`, `b2b_staged_quotes`, `b2b_negotiated_quotes`), plus tariff-gated `inventory`, `shipping`, `promotions`, `stored-value`, `subscriptions` (`commerz-subscriptions` allowed here, banned in Control Plane). Isolated at L2 by joining through `tcom_company_stores`.
- **3 Host Tables (`ENABLE + FORCE RLS` Command-Specific Template A — zero subqueries!):**
  1. `tcom_company_stores`: `id uuid PK`, `store_id uuid UQ` (`cmz_stores.id`), `channel_id uuid UQ` (`cmz_channels.id`), `company_id uuid NN`, `org_path ext.ltree NN`, `default_currency char(3) DEFAULT 'RUB'`, `is_active bool DEFAULT true`; GiST `(org_path)`.
  2. `tcom_deal_quote_links`: `id uuid PK`, `company_id uuid NN`, `deal_id uuid NN` (logical `crm.crm_deals.id`), `quote_kind ('quote_request'\|'staged_quote'\|'negotiated_quote')`, `commerz_quote_id uuid NN`, `is_primary bool DEFAULT false`; `UQ (company_id, deal_id, quote_kind, commerz_quote_id)`.
  3. `tcom_order_fx_snapshots`: `order_id uuid PK` (`cmz_orders.id`), `quote_id uuid`, `company_id uuid NN`, `org_path ext.ltree`, `base_currency char(3) DEFAULT 'RUB'`, `quote_currency char(3)`, `fx_rate numeric(30,8)>0`, `fx_source ('cbr_rf'\|'contract_fixed'\|'identity')`, `fx_rate_date date`, `{base,quote}_total_minor bigint>=0`, `snapshot_sha256 char(64)`, `finalized_at timestamptz` (immutable ФСБУ 27/2021 p. 7).

---

## 3. Schema `office_ops` (`crm-core/Calendar` + `Attendance` — 32 Tables, `ENABLE + FORCE RLS`)

Zero `float`, zero surveillance tables/columns (`#46` CI linter). Helper **`office_ops.resolve_public_booking_token(p_token text) RETURNS TABLE(booking_type_id uuid, company_id uuid)`** (`SECURITY DEFINER`, owned by `org_tree_reader` via privileged bootstrap `ddl/00 §5.1`, `SET search_path = pg_catalog, office_ops, pg_temp`, `V2`) resolves 256-bit CSPRNG `public_token` before `TenantSqlTransaction`.

### 3.1 Calendar & Resource Booking (`cal_*` — 16 Tables, Template A RLS)

1. `cal_calendars`: `kind ('personal'\|'group'\|'company'\|'resource')`, `owner_user_id/group_id`, `caldav_uri` (`UQ(company_id, caldav_uri)`), `sync_token_seq>=1`, `ctag`, `company_default_acl ('none'\|'view_busy'\|'view'\|'edit')`; single default personal calendar UQ.
2. `cal_calendar_shares`: `calendar_id FK CASCADE`, `grantee_type ('user'\|'department'\|'group')`, `grantee_id`, `access_level`, generated `access_rank smallint STORED (10/20/30)`; `UQ (calendar_id, grantee_type, grantee_id)`.
3. `cal_events`: `calendar_id FK`, `ical_uid` (`UQ(calendar_id, ical_uid)`), `series_root_id/split_from_event_id FK self`, `status`, `visibility`, `transparency`, `timezone`, `dtstart_{local,utc}`, `duration_seconds (1..31622400)`, `rrule`, `dst_gap_policy`, `tzdata_version`, `materialized_until`, `paired_crm_activity_id` (logical `MeetingPairService`, partial UQ), `buffer_{before,after}_minutes (0..120)`, `booking_type_id FK`.
4. `cal_event_overrides`: `event_id FK CASCADE`, `recurrence_id_{utc,local}`, `override_kind ('modified'\|'cancelled')`, `overridden_fields text[]`; `UQ (event_id, recurrence_id_utc)`.
5. `cal_event_instances`: `calendar_id/event_id/override_id FK`, `starts_at < ends_at`, generated `slot tstzrange STORED '[)'`, `buffered_slot tstzrange` (`[)`, finite); GiST `(company_id, calendar_id, buffered_slot) WHERE status<>'cancelled' AND transparency='opaque'`.
6. `cal_attendees`: `event_id/override_id FK`, `attendee_type`, `user_id/crm_contact_id`, `email_normalized` (LEAKPROOF), `role`, `partstat`.
7. `cal_reminders`: `event_id FK`, `user_id`, `trigger_kind`, `offset_minutes (0..43200)`, `next_fire_at`, `wakeup_id` (logical `tasks.sys_wakeups`).
8. `cal_resources`: `calendar_id FK RESTRICT UQ`, `kind ('meeting_room'\|'equipment'\|'vehicle')`, `code`, `capacity>0`, `booking_window_days (1..365 DEFAULT 180)`.
9. **`cal_resource_bookings` (Safety #9, #13):** `resource_id FK RESTRICT`, `event_id/event_instance_id FK SET NULL`, `booking_group_id`, `slot tstzrange` (`NOT isempty`, `[)`, finite), `status ('held'\|'confirmed'\|'cancelled'\|'expired'\|'released')`, `held_until`, `idempotency_key`; **`EXCLUDE USING gist (resource_id WITH =, slot WITH &&) WHERE (status IN ('held','confirmed'))`**.
10. `cal_sync_connections` (Safety #12): `calendar_id FK`, `provider ('caldav'\|'google'\|'msgraph')`, `secret_key_version`, `secret_nonce bytea(24)`, `secret_ciphertext bytea` (XChaCha20-Poly1305), `secret_rotated_at`, `rotation_status ('ok'\|'soft_due'\|'overdue_alert')`, `sync_cursor`, `conflict_policy`.
11. `cal_sync_event_map` (Safety #10): `connection_id FK`, `cal_event_id FK`, `external_uid`, `external_etag/last_pushed_etag`, `last_synced_hash varchar(96)` (JCS), `raw_ical`; `UQ (connection_id, external_uid)`.
12. `cal_booking_types`: `slug` (`UQ(company_id, slug)`), `public_token text UQ` (256-bit CSPRNG), `assignment_mode ('single'\|'collective'\|'round_robin')`, `fixed_host_user_ids uuid[]`, `rr_hosts_jsonb`, `hold_ttl_seconds (120..1800 DEFAULT 600)`, `pdn_consent_version`.
13. `cal_calendar_changes` (RFC 6578 `UQ(calendar_id, sync_token_seq)`), `cal_sync_outbound_intents` (`UQ(connection_id, cal_event_id)`), `cal_booking_consents` (156-ФЗ 3y retention), **`cal_booking_holds`** (`consent_id FK RESTRICT` mandatory for external confirm; **`EXCLUDE USING gist (assigned_host_user_id WITH =, slot WITH &&) WHERE (status = 'held')`**).

### 3.2 RU Time & Attendance (`att_*` — 16 Tables, ТК РФ 144-ФЗ, Zero Surveillance #46)

1. **`att_production_calendar_years` & `att_production_calendar_days` (Command-Specific Template B RLS — `company_id IS NULL` = federal baseline):** seeded 2026 (#1466: 247 workdays, 4 pre-holidays, 118,320m) & 2027 (#1187); `day_kind ('federal_holiday'\|'regional_holiday'\|'transferred_weekend'\|'transferred_workday'\|'pre_holiday')`.
2. `att_work_schedules`: `schedule_type ('fixed'\|'shift'\|'summed'\|'part_time')`, `control_mode ('both_marks'\|'start_only')`, `workweek_days (5\|6)`, `weekly_norm_minutes smallint (60..2400 AND % 5 = 0)`, `fte_bps (1..10000)`, `accounting_period`, `norm_reduction_policy`, `summed_ot_method`; partial `UQ (company_id) WHERE is_company_default AND NOT is_archived`.
3. `att_schedule_assignments`: `schedule_id FK RESTRICT`, `target_kind ('user'\|'department')`, `target_id`, `effective_period daterange` (`[)`), `sout_hazard_class ('1'\|'2'\|'3.1'\|'3.2'\|'3.3'\|'3.4'\|'4')`; **`EXCLUDE USING gist (company_id WITH =, target_kind WITH =, target_id WITH =, effective_period WITH &&)`**.
4. `att_day_sessions` (Safety #44, #49, #50): `user_id`, `schedule_id FK`, `work_date`, `status ('open'\|'auto_closed'\|'pending_confirmation'\|'confirmed'\|'rejected')`, `is_paused`, `started_at/stopped_at`, `auto_close_at` (+16h), `grace_deadline_at` (+72h), `worked_minutes_total (0..1440)`, `geo_zone_verdict`, `checkin_ip_masked inet`, `raw_geo_{nonce,ciphertext,purge_at}`; `UQ (company_id, user_id) WHERE status='open'`.
5. `att_day_pauses` (`pause_kind ('unpaid_meal_108'\|'paid_special_109')`, `UQ (session_id) WHERE ended_at IS NULL`), `att_correction_requests` (`within_grace_window`).
6. **`att_absences` (Safety #47, #50 — FIXED L2 GIST!):** `user_id`, `kind ('vacation'\|'additional_vacation'\|'sick_leave'\|'day_off'\|'unpaid_leave'\|'business_trip'\|'truancy')`, `granularity ('full_day'\|'partial_day')`, `period daterange` (`[)`, finite), `status ('requested'\|'approved'\|'rejected'\|'cancelled'\|'superseded')`, `sick_leave_reason`, `parent_absence_id FK self`, `restored_days_credit`, `document_ref`; **`CONSTRAINT excl_att_absences_no_overlap EXCLUDE USING gist (company_id WITH =, user_id WITH =, period WITH &&) WHERE (status = 'approved')`** (includes `company_id WITH =` for L2 dual-employment & eliminates cross-company `23P01` oracle!).
7. `att_timesheet_daily` (#49 confirmed-only payable hours; `auto_closed` unconfirmed rows record marker `НН` [code 30] with **`0` payable worked minutes** until confirmed or corrected): `UQ (company_id, user_id, work_date, revision_no)`, `CHECK (worked_minutes = day_minutes + night_minutes + holiday_day_minutes + holiday_night_minutes AND overtime_150_minutes + overtime_200_minutes <= day_minutes + night_minutes)`.
8. `att_timesheet_daily_codes` (`UQ (timesheet_daily_id, letter_code)`), `att_timesheet_locks` (`retention_policy ('standard_5y'\|'hazardous_50y')`, `snapshot_hash varchar(96)`, `vaulter_ref`), `att_payroll_export_batches` (`target_system ('aifina'\|'1c_zup_enterprisedata'\|'1c_zup_xlsx')`).
9. `att_overtime_ytd_ledger` (144-ФЗ): `UQ (company_id, user_id, calendar_year)`, `annual_cap_minutes (7200..14400)`, generated `ytd_overtime_total_minutes STORED`, generated `medical_exam_day_entitled bool STORED (>7200)`.
10. `att_task_timelog_summaries` (read-only projection of `tsk.timelog.added`, 0 effect on T-13), `att_tenant_compliance_settings` (Safety #45 `geo_ip_control_enabled DEFAULT false`, `CHECK chk_att_compliance_lna_required`), `att_employee_lna_acks` (156-ФЗ `UQ (company_id, user_id, lna_policy_version)`).

---

## 4. Schema `vert_construction` (`modules/verticals/Construction` — 17 Physical `cns_*` Tables, `L2-35`)

### 4.1 Canonical Physical Inventory (ALL 17 Tables Created & Guarded in Migration `000008`) vs Logical Projections (4 Non-Tables) (`L2-35`)

Migration `000008` (`2026_01_01_000008_create_tenant_office_ops_gist_and_vert_construction.php`) creates and applies both Template A AND positive-allowlist `RESTRICTIVE` RLS policies to **ALL 17 physical `cns_*` tables** (`11` GC commercial hard-denied to subcontractors + `6` subcontractor-scoped — NEVER a partial subset!): `id uuid PK DEFAULT uuidv7()`, `company_id uuid NN`, `UQ (company_id, id)`, intra-schema composite FKs `(company_id, ref_id) ON DELETE RESTRICT`, **0 `float`** (`bigint` kopeks, `smallint` bps, `numeric(18,4)` qty, `numeric(18,7)` coeffs/norms), **0 cross-schema FKs (`V3`)**, `REVOKE TRUNCATE`, command-specific Template A `ENABLE + FORCE RLS` + positive-allowlist fail-closed `RESTRICTIVE` subcontractor policies (§4.2).

- **Logical Projections / Retired Names (NOT physical tables in `vert_construction`):**
  1. `cns_ks3_certificates` → logical projection of `cns_ks_acts WHERE act_kind IN ('ks3','ks2_ks3_bundle')`
  2. `cns_daily_logs` → logical projection of `cns_works` (KS-6a daily site progress log)
  3. `cns_smeta_audit_runs` → logical projection of `cns_estimates.validation_report_json` + `ai.ai_agent_runs_overlay`
  4. `cns_material_balances` → logical projection computed from `cns_request_items` (fulfilled procurement) minus `cns_works` / `cns_estimate_resources` consumption

| # | Physical Table | Key Columns, Exact 421/пр & Concurrency Constraints | Subcontractor `RESTRICTIVE` RLS (§4.2, Fail-Closed!) |
|---|---|---|---|
| 1 | `cns_objects` | `code`, `object_kind`, `status`, `is_special_status_pp223`, `is_hazardous_complex`, logical (`crm_deal_id`, `customer_crm_company_id`, `vaulter_drive_id`, `chatom_channel_id`), `contract_amount_excl_vat_minor bigint>=0`, `default_vat_rate_bps smallint DEFAULT 2200 CHECK IN (0,500,700,1000,2000,2200)`; `UQ (company_id, code)` | **Read-Only Scoped (`SELECT` via `cns_subcontractor_access`; `INSERT/UPDATE/DELETE` DENY)** |
| 2 | `cns_wbs_nodes` | `object_id FK`, `path ext.ltree`, `cost_code`, `cost_type`, `budget_limit_minor>=0`; GiST `(company_id, object_id, path)` | **HARD DENY ALL (S/I/U/D)** |
| 3 | `cns_intercompany_contracts` | `object_id FK`, `counterparty_l2_company_id` (`<> company_id`), `role_side ('gc'\|'subcontractor')`, `mirror_contract_id`, `gc_service_fee_bps/retention_bps 0..5000` | **HARD DENY ALL (S/I/U/D)** |
| 4 | **`cns_subcontractor_access`** | `object_id FK`, `work_order_id FK`, `contractor_crm_company_id uuid NN`, `access_scope CHECK IN ('work_order_readonly','work_order_ks6a_log','work_order_ks2_submit')`, `granted_by uuid NN`, `expires_at`, `revoked_at`; partial `UQ (company_id, work_order_id, contractor_crm_company_id) WHERE revoked_at IS NULL`; `idx (company_id, contractor_crm_company_id, object_id)` | **Read-Only Self-Grant (`SELECT` own active non-revoked/non-expired grant; `INSERT/UPDATE/DELETE` DENY)** |
| 5 | `cns_estimates` | `object_id FK`, `estimate_code`, `version_no>=1`, `method ('bim_smr'\|'bim_elements'\|'rim')`, `normative_base`, `status` (9 states), `total_incl_vat_minor = total_excl_vat_minor + total_vat_minor`, `vat_rate_bps DEFAULT 2200`, `validation_report_json`, `legal_hold_id/until`; `UQ (company_id, object_id, estimate_code) WHERE status='approved_immutable'` | **HARD DENY ALL (S/I/U/D)** |
| 6 | `cns_estimate_sections` | `estimate_id FK`, `parent_section_id FK self`, `code`, `sort_order`, `subtotal_excl_vat_minor>=0` | **HARD DENY ALL (S/I/U/D)** |
| 7 | `cns_estimate_items` | `estimate_id/section_id/wbs_node_id FK`, `position_no>=1`, `qty numeric(18,4)>=0`, `approved_co_delta_qty numeric(18,4) DEFAULT 0`, `{ozp,em,zpm,mat}_{base,cur}_minor`, `{direct,fot,nr,sp,total}_cur_minor`; **421/пр CHECKs:** `zpm_base_minor<=em_base_minor`, `zpm_cur_minor<=em_cur_minor`, `direct_cur=ozp_cur+em_cur+mat_cur`, `fot_cur=ozp_cur+zpm_cur`, `total_cur=direct_cur+nr_cur+sp_cur`, `qty+approved_co_delta_qty>=0` | **HARD DENY ALL (S/I/U/D)** |
| 8 | `cns_estimate_resources` | `estimate_item_id FK`, `resource_type`, `ksr_code`, `price_source`, `norm_per_unit/qty_total/index_gosr numeric(18,7)`, `ka_quote_date`, `ka_supplier_inn` | **HARD DENY ALL (S/I/U/D)** |
| 9 | `cns_estimate_coefficients` | `estimate_id/estimate_item_id FK`, `apply_target`, `factor_value numeric(18,7)>0`, `legal_basis` | **HARD DENY ALL (S/I/U/D)** |
| 10 | `cns_change_orders` | `object_id/estimate_id FK`, `co_number`, `status ('draft'\|'in_approval'\|'approved'\|'rejected'\|'cancelled')`, `delta_amount_excl_vat_minor bigint`, `item_deltas_json` | **HARD DENY ALL (S/I/U/D)** |
| 11 | `cns_requests` | Material/subcontract requests (`object_id FK`, `budget_checked`, `has_over_budget_items`, `commerz_order_id`) | **HARD DENY ALL (S/I/U/D)** |
| 12 | `cns_request_items` | Request line items (`request_id FK`, `estimate_item_id FK`, `requested_qty`, `fulfilled_qty <= requested_qty`) | **HARD DENY ALL (S/I/U/D)** |
| 13 | `cns_work_orders` | `object_id/wbs_node_id/intercompany_contract_id FK`, `assignee_kind ('own_crew'\|'external_subcontractor'\|'l2_holding_subcontractor')`, `contractor_crm_company_id`, `status` (9 states), `subcontract_amount_minor>=0`, logical `tsk_task_id/chatom_channel_id/vaulter_photo_folder_id` | **Read-Only Scoped (`SELECT` own `contractor_crm_company_id` via active grant; `INSERT/UPDATE/DELETE` DENY)** |
| 14 | `cns_works` | KS-6a daily log: `object_id/work_order_id/estimate_item_id FK`, `contractor_crm_company_id`, `work_date`, `executed_qty numeric(18,4)>0`, `qc_status ('logged'\|'verified_pto'\|'rejected')`, `photo_node_ids uuid[]` | **Scoped Limited-Write (`SELECT` own; `INSERT/UPDATE` own & `qc_status='logged'`; `DELETE` DENY)** |
| 15 | `cns_ks_acts` | `object_id/estimate_id/work_order_id FK`, `contractor_crm_company_id`, `act_kind ('ks2'\|'ks3'\|'ks2_ks3_bundle')`, `act_direction ('client_outbound'\|'subcontract_inbound'\|'subcontract_outbound')`, `status` (8 states, forward-only FSM §4.3), `period_{excl,vat,incl}_vat_minor`, `vat_rate_bps DEFAULT 2200`, `cum_since_{start,year}_excl_vat_minor`, `retention/advance_offset/gc_fee/net_payable_minor` (`net_payable = incl - retention - advance_offset - gc_fee`), `retention_class ('repair_5y'\|'oks_permanent'\|'gph_50y')`, `legal_hold_id/until` | **Scoped Limited-Write (`SELECT` own `subcontract_*`; `INSERT/UPDATE` own `subcontract_*` in `draft\|in_review`; `DELETE` DENY)** |
| 16 | **`cns_ks_act_lines`** | `ks_act_id/estimate_item_id FK`, `change_order_id FK NULL`, `line_no>=1`, `accepted_qty numeric(18,4)>0`, `unit_price_minor/line_total_minor bigint>=0`, `source_work_ids uuid[]`; **CO-safe UQ:** **`CREATE UNIQUE INDEX uq_cns_ks_act_lines_item_co ON vert_construction.cns_ks_act_lines (company_id, ks_act_id, estimate_item_id, COALESCE(change_order_id, '00000000-0000-0000-0000-000000000000'::uuid));`** | **Scoped Limited-Write (`SELECT` via own `subcontract_*` act; `INSERT/UPDATE` via `draft\|in_review` act; `DELETE` DENY)** |
| 17 | `cns_external_submissions` | `object_id FK`, `target_entity_{type,id}`, `provider_code ('gge_ecpe'\|'diadoc'\|'sbis'\|'eis_44fz'\|'portal_webhook')`, `idempotency_key varchar(96)`, `payload_sha256 char(64)`, `signature_blob_ref`, `pxm_{endpoint_key,operation_id,permit_id}` *(claimed atomically via `ai_pxm.claim_send_locked_v1()`)*, `status` (11 states incl. `unknown_reconcile`); `UQ (company_id, idempotency_key)` | **HARD DENY ALL (S/I/U/D)** |

### 4.2 Positive-Allowlist Fail-Closed `RESTRICTIVE` Subcontractor RLS Policies (`L2-07`, `L2-08`, `L2-35`)

Every single one of the **17 physical `vert_construction.cns_*` tables** (all 17 created and guarded in Migration `000008`: `11` GC commercial hard-denied + `6` subcontractor-scoped) combines its **4 command-specific `PERMISSIVE` Template A policies** with **command-specific `AS RESTRICTIVE` policies** (`FOR SELECT`, `FOR INSERT`, `FOR UPDATE`, `FOR DELETE`) evaluated strictly against a **closed positive allowlist of valid `flexcrm.active_role_slug` classifications** (`L2-08` — NEVER `NULLIF(...) IS NOT NULL AND ... <> 'cns_subcontractor_viewer'`, which would fail OPEN on an unknown non-empty slug!).
- **Fail-Closed Classification Guarantee:** `NULL`, empty `''`, OR **any unknown non-empty slug** evaluates **`FALSE`** on EVERY `RESTRICTIVE` policy (denying 100% of rows/writes). Custom cloned roles inherit and emit their verified authoritative base classification slug via `access.init_tenant_tx_ctx_v1(...)` (any clone of `cns_subcontractor_viewer` strictly emits `'cns_subcontractor_viewer'`).

```sql
-- Canonical POSITIVE ALLOWLIST of valid non-subcontractor role classifications
-- (evaluates FALSE on NULL, '', 'cns_subcontractor_viewer', OR ANY unknown nonempty slug!):
--   (SELECT pg_catalog.current_setting('flexcrm.active_role_slug', true)) IN (
--       'company_owner', 'company_admin', 'department_head', 'accountant',
--       'sales_manager', 'employee', 'external_auditor', 'ai_agent_service',
--       'cns_project_director', 'cns_gc_manager', 'cns_foreman',
--       'cns_pto_engineer', 'cns_estimator', 'cns_procurement'
--   )

-- (a) All 11 GC commercial tables (cns_wbs_nodes, cns_intercompany_contracts, 5 cns_estimate*,
--     cns_change_orders, cns_requests, cns_request_items, cns_external_submissions):
--     4 command-specific RESTRICTIVE policies (FOR SELECT, FOR INSERT, FOR UPDATE, FOR DELETE)
--     requiring positive allowlist match (DENY ALL for cns_subcontractor_viewer, NULL, empty, OR unknown slug!).
CREATE POLICY p_restrict_subcon_deny_<tbl>_select ON vert_construction.<tbl>
    AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
    USING (
        (SELECT pg_catalog.current_setting('flexcrm.active_role_slug', true)) IN (
            'company_owner', 'company_admin', 'department_head', 'accountant',
            'sales_manager', 'employee', 'external_auditor', 'ai_agent_service',
            'cns_project_director', 'cns_gc_manager', 'cns_foreman',
            'cns_pto_engineer', 'cns_estimator', 'cns_procurement'
        )
    );
-- Identical command-specific RESTRICTIVE FOR INSERT (WITH CHECK), FOR UPDATE (USING + WITH CHECK), FOR DELETE (USING).

-- (b) Read-only subcontractor tables (3 of 6: cns_subcontractor_access, cns_objects, cns_work_orders) — closes L2-07 DELETE bypass!
--     FOR SELECT: positive non-subcontractor allowlist OR (active_role_slug = 'cns_subcontractor_viewer' AND active own grant)
CREATE POLICY p_restrict_subcon_objects_select ON vert_construction.cns_objects
    AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
    USING (
        (SELECT pg_catalog.current_setting('flexcrm.active_role_slug', true)) IN (
            'company_owner', 'company_admin', 'department_head', 'accountant',
            'sales_manager', 'employee', 'external_auditor', 'ai_agent_service',
            'cns_project_director', 'cns_gc_manager', 'cns_foreman',
            'cns_pto_engineer', 'cns_estimator', 'cns_procurement'
        )
        OR (
            (SELECT pg_catalog.current_setting('flexcrm.active_role_slug', true)) = 'cns_subcontractor_viewer'
            AND EXISTS (
                SELECT 1 FROM vert_construction.cns_subcontractor_access sa
                 WHERE sa.company_id = cns_objects.company_id AND sa.object_id = cns_objects.id
                   AND sa.contractor_crm_company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_crm_company_id', true), '')::uuid)
                   AND sa.revoked_at IS NULL AND (sa.expires_at IS NULL OR sa.expires_at > clock_timestamp())
            )
        )
    );
--     FOR INSERT, FOR UPDATE, FOR DELETE on cns_subcontractor_access, cns_objects, cns_work_orders:
--     STRICTLY positive non-subcontractor allowlist (explicit FALSE for cns_subcontractor_viewer, NULL, empty, OR unknown slug!)
CREATE POLICY p_restrict_subcon_<ro_tbl>_delete ON vert_construction.<ro_tbl>
    AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
    USING (
        (SELECT pg_catalog.current_setting('flexcrm.active_role_slug', true)) IN (
            'company_owner', 'company_admin', 'department_head', 'accountant',
            'sales_manager', 'employee', 'external_auditor', 'ai_agent_service',
            'cns_project_director', 'cns_gc_manager', 'cns_foreman',
            'cns_pto_engineer', 'cns_estimator', 'cns_procurement'
        )
    );

-- (c) Limited-write subcontractor tables (3 of 6: cns_works, cns_ks_acts, cns_ks_act_lines):
--     Separate RESTRICTIVE FOR SELECT / FOR INSERT / FOR UPDATE requiring positive non-subcontractor allowlist
--     OR (active_role_slug = 'cns_subcontractor_viewer' + actor_crm_company_id + qc_status='logged' or
--     subcontract_* & status IN ('draft','in_review')), PLUS explicit RESTRICTIVE FOR DELETE restricted strictly
--     to the positive non-subcontractor allowlist (denying subcontractor, NULL, empty, AND unknown slugs!).
```

### 4.3 Concurrency-Safe KS-2 Anti-Overbilling, Immutable Parent & Forward-Only Header FSM (`L2-24`)

```sql
CREATE OR REPLACE FUNCTION vert_construction.verify_ks_items_headroom(
    p_company_id uuid, p_act_direction text, p_item_ids uuid[]
) RETURNS void LANGUAGE plpgsql AS $$
DECLARE rec record; v_base numeric(18,4); v_total numeric(18,4);
BEGIN
    -- Deterministic ORDER BY id ASC FOR NO KEY UPDATE eliminates READ COMMITTED write skew & 40P01 deadlocks
    FOR rec IN
        SELECT id, estimate_id, qty, approved_co_delta_qty
          FROM vert_construction.cns_estimate_items
         WHERE company_id = p_company_id AND id = ANY(p_item_ids)
         ORDER BY id ASC FOR NO KEY UPDATE
    LOOP
        IF EXISTS (
            SELECT 1 FROM vert_construction.cns_ks_act_lines l
              JOIN vert_construction.cns_ks_acts a ON a.company_id = l.company_id AND a.id = l.ks_act_id
              LEFT JOIN vert_construction.cns_change_orders co ON co.company_id = l.company_id AND co.id = l.change_order_id
             WHERE l.company_id = p_company_id AND l.estimate_item_id = rec.id
               AND a.act_direction = p_act_direction AND l.change_order_id IS NOT NULL
               AND a.status IN ('pending_sign','signed_locked','sent_edo','counterparty_signed')
               AND (co.id IS NULL OR co.status <> 'approved' OR co.estimate_id <> rec.estimate_id)
        ) THEN
            RAISE EXCEPTION 'CNS_CHANGE_ORDER_NOT_APPROVED' USING ERRCODE = '23514';
        END IF;

        SELECT COALESCE(SUM(l.accepted_qty) FILTER (WHERE l.change_order_id IS NULL), 0),
               COALESCE(SUM(l.accepted_qty), 0)
          INTO v_base, v_total
          FROM vert_construction.cns_ks_act_lines l
          JOIN vert_construction.cns_ks_acts a ON a.company_id = l.company_id AND a.id = l.ks_act_id
         WHERE l.company_id = p_company_id AND l.estimate_item_id = rec.id
           AND a.act_direction = p_act_direction
           AND a.status IN ('pending_sign','signed_locked','sent_edo','counterparty_signed');

        IF v_base > rec.qty THEN
            RAISE EXCEPTION 'CNS_CHANGE_ORDER_REQUIRED (item %: base % > qty %)', rec.id, v_base, rec.qty USING ERRCODE = '23514';
        END IF;
        IF v_total > rec.qty + rec.approved_co_delta_qty THEN
            RAISE EXCEPTION 'CNS_OVERBILLING_LIMIT_EXCEEDED (item %: total % > cap %)', rec.id, v_total, rec.qty + rec.approved_co_delta_qty USING ERRCODE = '23514';
        END IF;
    END LOOP;
END $$;
```

**Hardened Line & Header Immutability + Forward-Only FSM Guards (`L2-24`):**
1. **`trg_cns_ks_act_lines_guard_fn()` (`BEFORE INSERT OR UPDATE OR DELETE` + `AFTER INSERT OR UPDATE` headroom):**
   - On `UPDATE` when `NEW.ks_act_id IS DISTINCT FROM OLD.ks_act_id` or `NEW.company_id IS DISTINCT FROM OLD.company_id`: locks **BOTH** `OLD` and `NEW` act headers in deterministic `ORDER BY id ASC FOR UPDATE` (eliminating deadlock). If `OLD` act status is in `('pending_sign','signed_locked','sent_edo','counterparty_signed')`, raises **`55000 CNS_KS_ACT_IMMUTABLE`** (parent `ks_act_id` on pending/signed lines is strictly immutable!). If `NEW` act is locked, also raises **`55000 CNS_KS_ACT_IMMUTABLE`**. On permitted draft moves, validates headroom on BOTH headers if either is `pending_sign`.
   - On any `INSERT`/`UPDATE`/`DELETE`, locks the target act header `FOR SHARE` and rejects mutation when status IN `('signed_locked','sent_edo','counterparty_signed')`.
2. **`trg_cns_ks_acts_guard_fn()` (`BEFORE UPDATE OR DELETE` + `AFTER UPDATE` headroom):**
   - **`BEFORE DELETE`:** raises **`55000 CNS_LEGAL_HOLD_402FZ`** if `OLD.legal_hold_id IS NOT NULL AND (OLD.legal_hold_until IS NULL OR OLD.legal_hold_until > clock_timestamp())` OR if `OLD.status IN ('signed_locked','sent_edo','counterparty_signed')`.
   - **`BEFORE UPDATE` Forward-Only State Machine:** rejects any transition outside the explicit graph:
     - `draft` → `in_review | cancelled`
     - `in_review` → `draft | pending_sign | rejected | cancelled`
     - `pending_sign` → `in_review | signed_locked | rejected | cancelled`
     - `signed_locked` → `sent_edo` *(NEVER reverts to `draft`/`in_review`/`pending_sign`/`cancelled`!)*
     - `sent_edo` → `counterparty_signed | rejected` *(post-EDO formal counterparty rejection only)*
     - `counterparty_signed`, `rejected`, `cancelled` → **terminal** (`0` outgoing transitions!)
   - **Post-Signature Mutable Field Allowlist:** When `OLD.status IN ('signed_locked','sent_edo','counterparty_signed')`, ONLY `(status [forward-only per FSM], legal_hold_id, legal_hold_until, updated_at)` may change; ANY mutation to `object_id`, `estimate_id`, `work_order_id`, `contractor_crm_company_id`, `act_number`, `act_kind`, `act_direction`, `period_from/to`, totals, VAT, retention, advance offset, GC fee, `net_payable_minor`, or `retention_class` raises **`55000 CNS_KS_ACT_IMMUTABLE`**.
   - **`AFTER UPDATE`:** on transition to `pending_sign` or `signed_locked`, executes `verify_ks_items_headroom(NEW.company_id, NEW.act_direction, v_item_ids)` across all distinct line `estimate_item_id`s ordered `ASC`.

---

## 5. Laravel Migration Class Mapping (`apps/ai-gateway` & `apps/crm-core`)

| Order | Migration Class / File | Schemas | Notes |
|---|---|---|---|
| `01` | `2026_01_01_000008_create_tenant_office_ops_gist_and_vert_construction.php` ([example](../../examples/migrations/2026_01_01_000008_create_tenant_office_ops_gist_and_vert_construction.php)) | `office_ops`, `vert_construction` | 32 `cal_*`/`att_*` tables (fixed `att_absences` GIST w/ `company_id`), **ALL 17 physical `cns_*`** (`11` GC hard-denied + `6` subcontractor-scoped, incl. `cns_subcontractor_access`), CO-safe `cns_ks_act_lines` UQ, `verify_ks_items_headroom()` + dual-header lock + forward-only KS-2 FSM, positive-allowlist fail-closed `RESTRICTIVE` subcon RLS |
| `02` | `2026_01_01_000009_create_tenant_commerce_commerz_and_host_tables.php` | `commerce` | 113 `cmz_*` (`schema_scope=tenant`, 0 `tenant_id`, split-placement `UQ(cart_id, placement_id)`) + 3 `tcom_*` (command-specific Template A) |
| `03` | `2026_01_01_000010_create_tenant_ai_agt_knk_pxm_tables.php` | `ai`, `ai_agt`, `ai_knk`, `ai_pxm` | 11 `ai_*` + `agentools` + `knowkit` persistent `halfvec(1024)`/`bit(1024)` HNSW (`ext` schema) + 32 `pxm_*` (fail-closed RLS) + narrow `SECURITY DEFINER` `ai_pxm.claim_send_locked_v1()` |
