# S03.8 — Полная матрица 4-командных `InitPlan` RLS-политик (Plane 1 и Plane 2)

> **Модульный срез спецификации:** [`../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md`](../S03-DATABASE-PG19-DDL-AND-RLS-MATRIX.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## 4. Полная матрица 4-командных InitPlan RLS-политик (Plane 1 и Plane 2)

### 4.1. Канонические шаблоны InitPlan-предикатов (`RlsPolicyBuilder`, `CF-08`, `V5`)

Каждый вызов `pg_catalog.current_setting(...)` и `org.resolve_visible_companies_v1()` **обязательно** обёрнут в некоррелированный скалярный подзапрос `(SELECT ...)`, что гарантирует однократное вычисление через узел `InitPlan` планировщика PostgreSQL 19 (0 построчных вызовов и защита от пустой строки `''` через `NULLIF(..., '')`):

```sql
-- Обозначения канонических InitPlan-выражений в матрице ниже:
-- [ACCT]     := account_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid)
-- [ACCT_SET] := (SELECT NULLIF(pg_catalog.current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
-- [COMP_R]   := company_id = ANY((SELECT org.resolve_visible_companies_v1()))
-- [COMP_W]   := company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)
-- [COMP_N_R] := (company_id IS NULL OR company_id = ANY((SELECT org.resolve_visible_companies_v1())))
-- [COMP_N_W] := (company_id IS NULL OR company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid))
-- [ACTOR]    := (SELECT NULLIF(pg_catalog.current_setting('flexcrm.actor_user_id', true), '')::uuid)
-- [BILL]     := installation_ref = (SELECT NULLIF(pg_catalog.current_setting('billium.installation_ref', true), ''))
--               AND seller_ref   = (SELECT NULLIF(pg_catalog.current_setting('billium.seller_ref', true), ''))
--               AND environment  = (SELECT NULLIF(pg_catalog.current_setting('billium.environment', true), ''))
-- [VERT(s)]  := (s = ANY((SELECT string_to_array(COALESCE(pg_catalog.current_setting('flexcrm.licensed_slots', true), ''), ','))))
-- [WIRE]     := (SELECT pg_catalog.current_setting('flexcrm.wire_kernel_active', true)) = '1'
-- [MAINT(r)] := CREATE POLICY <tbl>_maint_rls ON <schema>.<tbl> AS PERMISSIVE FOR ALL TO <r> USING (true) WITH CHECK (true)
```

> **Универсальное правило грантов (V8):** перед применением политик на каждой таблице выполняется `ALTER TABLE ... ENABLE ROW LEVEL SECURITY; ALTER TABLE ... FORCE ROW LEVEL SECURITY; REVOKE ALL ON TABLE ... FROM PUBLIC; GRANT MAINTAIN ON TABLE ... TO <cell>_maintenance;`. Роли `*_runtime` и `*_worker` **никогда** не получают `TRUNCATE`, `TRIGGER`, `REFERENCES` или `MAINTAIN`.

---

### 4.2. Полная таблица 4-командных RLS-политик Plane 1 (`flexcrm_control`)

| Схема.Таблица | Роли DML (`runtime` / `worker`) | `FOR SELECT USING` | `FOR INSERT WITH CHECK` | `FOR UPDATE USING / WITH CHECK` | `FOR DELETE USING` | `Maintenance` (`FOR ALL`) / Особые барьеры |
|---|---|---|---|---|---|---|
| `meta.schema_migrations` | **0 прав** | `(SELECT current_setting('meta.migration_cell', true)) = cell_id` (для `cp_migrator`) | `(SELECT current_setting('meta.migration_cell', true)) = cell_id` | `false` / `false` | `(SELECT current_setting('flexcrm.migration_down_authorized', true)) = '1'` | `[MAINT(cp_maintenance)]`; 0 прав у `cp_runtime`/`cp_worker` |
| `provisioning.golden_templates` | `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `true` (каталог шаблонов Control Plane, `cp_runtime`/`cp_worker`) | `current_user = 'cp_worker'` | `current_user = 'cp_worker'` / `current_user = 'cp_worker'` | `false` | `[MAINT(cp_maintenance)]` |
| `provisioning.tenant_pg_resources` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` (удаление только через жизненный цикл `purged`) | `[MAINT(cp_maintenance)]` |
| `identity.users` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT_SET]` | `[ACCT_SET]` | `[ACCT_SET]` / `[ACCT_SET]` | `false` (крипто-стирание через `status = 'erased'`) | `[MAINT(cp_maintenance)]` |
| `identity.revocation_epochs` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `identity.personal_access_tokens` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `[ACCT]` | `[MAINT(cp_maintenance)]` |
| `entitlements.cp_signing_keys` | `R`: `SELECT (public cols)` · `W`: `SELECT` | `status IN ('active', 'verify_only')` | `false` | `false` / `false` | `false` | `[MAINT(cp_maintenance)]`; `secret_ref` закрыт column-level REVOKE для `cp_runtime` |
| `entitlements.cp_catalog_*` (`versions`, `components`, `editions`, `price_bands`, `cycle_discounts`, `bundle_discounts`, `feature_key_aliases`) | `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `true` (глобальный публичный прайс-каталог) | `current_user = 'cp_worker'` | `current_user = 'cp_worker'` / `current_user = 'cp_worker'` | `false` | `[MAINT(cp_maintenance)]` |
| `entitlements.cp_account_seat_pools` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]`; триггер `trg_enforce_subset_base_seat_cap` |
| `entitlements.cp_seat_allocations` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` (история освобождений через `state = 'released'`) | `[MAINT(cp_maintenance)]` |
| `entitlements.cp_entitlement_epoch_heads` | `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `entitlements.cp_entitlement_snapshots` | `R`: `SELECT` · `W`: `SELECT,INSERT` | `[ACCT]` | `[ACCT]` | `false` / `false` (иммутабельный подписанный снапшот) | `false` | `[MAINT(cp_maintenance)]` |
| `entitlements.cp_pricing_quotes` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `entitlements.cp_entitlement_outbox` | `W`: `SELECT,INSERT,UPDATE(published_at)` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `entitlements.cp_billable_feed_checkpoints` | `W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `entitlements.trf_grant_freezes` / `trf_*` | `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `billing.cp_tax_seller_profiles` | `R,W`: `SELECT` | `true` | `false` | `false` / `false` | `false` | `[MAINT(cp_maintenance)]` |
| `billing.cp_aifina_export_cursors` | `R,W`: `SELECT,INSERT,UPDATE(seq,ref,ts)` | `[BILL]` | `[BILL]` | `[BILL]` / `[BILL]` | `false` | `[MAINT(cp_maintenance)]` |
| `billing.cp_aifina_facts` | `R`: `SELECT` · `W`: `SELECT,INSERT` | `[BILL]` | `[BILL]` | `false` / `false` (WORM факты ГК `iFina`) | `false` | `[MAINT(cp_maintenance)]` |
| `billing.cp_aifina_reconciliation_runs` | `R`: `SELECT` · `W`: `SELECT,INSERT` | `[BILL]` | `[BILL]` | `false` / `false` | `false` | `[MAINT(cp_maintenance)]` |
| `billing.billium_*` / `billing.cmz_*` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` (или `[BILL]` для `billium_*`) | `[ACCT]` / `[BILL]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `ai_metering.cp_ai_budget_routes` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `ai_metering.cllm_metering_records` (родитель) | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]`; листовые партиции — `REVOKE ALL` у R/W + deny-all 4 политики |
| `marketplace.cp_marketplace_apps` / `_versions` | `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `review_status = 'published' OR current_user = 'cp_worker'` | `current_user = 'cp_worker'` | `current_user = 'cp_worker'` / `current_user = 'cp_worker'` | `false` | `[MAINT(cp_maintenance)]` |
| `marketplace.cp_app_trial_ledger` | `R`: `SELECT` · `W`: `SELECT,INSERT` | `[ACCT]` | `[ACCT]` | `false` / `false` (анти-абуз 1 триал на аккаунт) | `false` | `[MAINT(cp_maintenance)]` |
| `marketplace.cp_marketplace_installations` | `R,W`: `SELECT,INSERT,UPDATE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(cp_maintenance)]` |
| `integration.{events,deliveries,worker_leases}` | `R,W`: `SELECT,INSERT,UPDATE,DELETE` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `[ACCT]` (`worker_leases` only; `events`=`false`) | `[MAINT(cp_maintenance)]` |
| `integration.wire_commands` | `R,W`: `SELECT,INSERT,UPDATE` | `[WIRE] AND [ACCT]` | `[WIRE] AND [ACCT]` | `[WIRE] AND [ACCT]` / `[WIRE] AND [ACCT]` | `false` | `[MAINT(cp_maintenance)]` |

---

### 4.3. Полная таблица 4-командных RLS-политик Plane 2 (`acc_<hex>` и `template_flexcrm_vN`)

| Схема.Таблица | Владелец / Роли R,W | `FOR SELECT USING` | `FOR INSERT WITH CHECK` | `FOR UPDATE USING / WITH CHECK` | `FOR DELETE USING` | `RESTRICTIVE` / `Maintenance (FOR ALL)` / Особые барьеры |
|---|---|---|---|---|---|---|
| `public.tenant_binding` | `crm_core_owner` · `SELECT` всем R/W | Singleton-маркер (нет RLS; `REVOKE INSERT,UPDATE,DELETE,TRUNCATE` от всех R/W) | — | — | — | Изменяет только `crm_core_migrator` (`SET LOCAL ROLE crm_core_owner`) |
| `meta.schema_migrations` | `crm_core_owner` · **0 прав у R/W** | `(SELECT current_setting('meta.migration_cell', true)) = cell_id` | `(SELECT current_setting('meta.migration_cell', true)) = cell_id` | `false` / `false` | `(SELECT current_setting('flexcrm.migration_down_authorized', true)) = '1'` | `[MAINT(crm_core_maintenance)]`; запись через `SECURITY DEFINER meta.record_migration_applied_v1()` |
| `integration.events` (родитель) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `false` / `false` (append-only outbox) | `false` | `[MAINT(crm_core_maintenance)]`; листья: `REVOKE ALL` у R/W + 4×`false` |
| `integration.deliveries` (родитель) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(crm_core_maintenance)]`; листья: `REVOKE ALL` у R/W + 4×`false` |
| `integration.worker_leases` | `crm_core_owner` · `crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `[ACCT]` | `[MAINT(crm_core_maintenance)]` |
| `integration.wire_commands` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[WIRE] AND [ACCT]` | `[WIRE] AND [ACCT]` | `[WIRE] AND [ACCT]` / `[WIRE] AND [ACCT]` | `false` | `[MAINT(crm_core_maintenance)]` |
| `integration.wakeups` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `integration.idempotency_keys` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(crm_core_maintenance)]` |
| `org.companies` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT] AND id = ANY((SELECT org.resolve_visible_companies_v1()))` | `[ACCT]` | `[ACCT] AND id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid)` / `[ACCT]` | `false` | `[MAINT(crm_core_maintenance)]` |
| `org.departments` / `org.memberships` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `access.acc_seat_pool_caps` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `[ACCT]` | `[MAINT(crm_core_maintenance)]` |
| `access.acc_app_seat_assignments` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `[ACCT]` | `[MAINT(crm_core_maintenance)]`; криптографический `custody_proof` (64B Ed25519) |
| `access.acc_seat_mutation_outbox` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` | `[MAINT(crm_core_maintenance)]` |
| `access.acc_roles` / `acc_role_permissions` / `acc_role_preset_lineage` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT] AND [COMP_N_R]` | `[ACCT] AND [COMP_N_W]` | `[ACCT] AND [COMP_N_R]` / `[ACCT] AND [COMP_N_W]` | `[ACCT] AND [COMP_N_W]` | `[MAINT(crm_core_maintenance)]`; Anti-Lockout `CONSTRAINT TRIGGER` |
| `access.acc_user_role_assignments` / `acc_active_role_sessions` / `acc_resource_acls` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `access.acc_epoch_fence` / `acc_quota_counters` / `azg_*` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `false` (`azg_audit_log` WORM!) | `[MAINT(crm_core_maintenance)]` |
| `settings.settings_epochs` / `settings.module_settings` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | `[ACCT]` | `[MAINT(crm_core_maintenance)]` |
| `settings.module_settings_history` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `false` / `false` | `false` | `[MAINT(crm_core_maintenance)]`; WORM-триггер `BEFORE UPDATE/DELETE` (`42501`) |
| `entities.entity_type_catalog` / `entity_relations` / `search_documents` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` (`entity_type_catalog`: `false`, retire only) | `[MAINT(crm_core_maintenance)]` |
| `views.saved_views` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R] AND (is_shared_company OR owner_actor_id = [ACTOR])` | `[COMP_W] AND owner_actor_id = [ACTOR]` | `[COMP_W] AND owner_actor_id = [ACTOR]` / `[COMP_W]` | `[COMP_W] AND owner_actor_id = [ACTOR]` | `[MAINT(crm_core_maintenance)]` |
| `views.saved_view_shares` / `saved_view_pins` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `projects.projects` / `project_members` / `project_department_bindings` / `project_entity_links` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R] AND status <> 'legal_hold'` / `[COMP_W]` | `[COMP_W] AND status <> 'legal_hold'` | `[MAINT(crm_core_maintenance)]`; блокировка мутаций при `status = 'legal_hold'` |
| `boards.boards` / `board_columns` / `board_card_positions` / `entity_dependencies` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R] AND (column_mode <> 'personal_plan' OR owner_user_id = [ACTOR])` *(для `boards`)* / `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `mod.installed_apps` / `seeded_artifacts` / `lifecycle_events` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` (`lifecycle_events`: `false`/`false`) | `false` (`seeded_artifacts`: `[ACCT]`) | `[MAINT(crm_core_maintenance)]` |
| `smart_process.*` (`types`, `fields`, `pipelines`, `stages`, `records`, `record_index_entries`, `record_unique_values`, `card_layouts`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `workflows.definitions` / `executions` / `approval_ballots` / `automation_rules` / `automation_runs` / `automation_step_logs` | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` (`automation_step_logs`: `false`/`false`) | `[COMP_W]` (`runs`/`step_logs`: `false`) | `[MAINT(crm_core_maintenance)]` |
| `sales.*` (`companies`, `contacts`, `pipelines`, `stages`, `requests`, `leads`, `deals`, `deal_quote_snapshots`, `marketing_*`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` (`marketing_consents`: `false`) | `[MAINT(crm_core_maintenance)]` |
| `sales.timeline_entries` (родитель) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `false` / `false` | `false` | `[MAINT(crm_core_maintenance)]`; листья: `REVOKE ALL` у R/W + 4×`false` |
| `tasks.*` (`tasks`, `sprints`, `stages`, `checklist_items`, `dependencies`, `templates`, `recurrence_rules`, `time_logs`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `calendar.*` (`work_calendars`, `work_calendar_exceptions`, `resources`, `events`, `resource_bookings`, `sync_changelog`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` | `[MAINT(crm_core_maintenance)]` |
| `attendance.*` (`work_schedules`, `employee_schedule_assignments`, `absence_requests`, `day_overrides`, `timesheet_periods`, `timesheet_rows`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` (`timesheet_*` при `locked`: `false`) | `[MAINT(crm_core_maintenance)]` |
| `commerce.*` (`cmz_catalog_items`, `cmz_quotes`, `cmz_orders`, `cmz_order_lines`, `cmz_invoices`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | `[COMP_R]` | `[COMP_W]` | `[COMP_R]` / `[COMP_W]` | `[COMP_W]` (`cmz_invoices`: `false`) | `[MAINT(crm_core_maintenance)]` |
| `vert_construction.*` (`cns_sites`, `cns_estimates`, `cns_work_orders`, `cns_ks2_acts`, `cns_ks3_certificates`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | **PERMISSIVE:** `[COMP_R]` | **PERMISSIVE:** `[COMP_W]` | **PERMISSIVE:** `[COMP_R]` / `[COMP_W]` | **PERMISSIVE:** `[COMP_W]` | **+ 4 RESTRICTIVE** (`SELECT`/`INSERT`/`UPDATE`/`DELETE`): `[VERT('app:construction')] OR [VERT('app:construction_external')]` (0 обхода для `company_owner`!) + `[MAINT(crm_core_maintenance)]` |
| `vert_hospitality.*` (`htl_seasonal_rates`, `htl_reservations`) | `crm_core_owner` · `crm_core_runtime, crm_core_worker` | **PERMISSIVE:** `[COMP_R]` | **PERMISSIVE:** `[COMP_W]` | **PERMISSIVE:** `[COMP_R]` / `[COMP_W]` | **PERMISSIVE:** `[COMP_W]` | **+ 4 RESTRICTIVE** (`SELECT`/`INSERT`/`UPDATE`/`DELETE`): `[VERT('app:hospitality')]` + `[MAINT(crm_core_maintenance)]` |
| `files.entity_acl_mirrors` / `acl_principal_memberships` / `entity_drives` / `blob_pointers` / `collab_rooms` / `v_*` | `office_files_owner` · `office_files_runtime, office_files_worker` | `[ACCT] AND [COMP_R]` *(или `[ACCT]` для `acl_principal_memberships`)* | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` (`blob_pointers`: `false` при `dek_wrapped IS NOT NULL`) | `[MAINT(office_files_maintenance)]` |
| `files.legal_holds` | `office_files_owner` · `office_files_runtime, office_files_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` / `[ACCT] AND [COMP_W]` | **`false`** (физический DELETE запрещён 402-ФЗ!) | `[MAINT(office_files_maintenance)]`; SoD `chk_legal_hold_sod` |
| `files.erasure_jobs` / `erasure_job_items` | `office_files_owner` · `office_files_runtime, office_files_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | **`false`** (хранение 3 года по Приказу РКН № 179) | `[MAINT(office_files_maintenance)]` |
| `files.doc_templates` / `doc_template_versions` / `doc_render_jobs` | `office_files_owner` · `office_files_runtime, office_files_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` (`doc_render_jobs`: `false`) | `[MAINT(office_files_maintenance)]` (закрыт баг HEAD отсутствия `UPDATE`/`DELETE` политик!) |
| `messenger.msg_entity_channels` / `entity_subscriptions` / `msg_messages` / `msg_omnichannel_egress_intents` | `messenger_owner` · `messenger_runtime, messenger_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` (`msg_omnichannel_egress_intents`: `false`) | `[MAINT(messenger_maintenance)]`; `trg_forbid_message_visibility_mutation` |
| `messenger.msg_erasure_jobs` / `msg_erasure_receipts` | `messenger_owner` · `messenger_runtime, messenger_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W] AND id = (SELECT NULLIF(pg_catalog.current_setting('messenger.erasure_job', true), '')::uuid)` / `[ACCT] AND [COMP_W]` (`receipts`: `false`/`false`) | **`false`** | `[MAINT(messenger_maintenance)]` (закрыт баг HEAD отсутствия `UPDATE`/`DELETE`!) |
| `messenger.webhook_subscriptions` / `webhook_deliveries` / `webhook_dlq` | `messenger_owner` · `messenger_runtime, messenger_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` (`deliveries`: `false`) | `[MAINT(messenger_maintenance)]` |
| `notifications.ntf_inbox_items` / `ntf_channel_routing_matrix` / `ntf_digest_buckets` / `ntf_email_intents` | `messenger_owner` · `messenger_runtime, messenger_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` (`ntf_email_intents`: `false`) | `[MAINT(messenger_maintenance)]` |
| `feed.sck_posts` / `sck_comments` / `sck_polls` / `sck_poll_votes` / `feed_announcements` / `feed_activity_stream` | `feed_owner` · `feed_runtime, feed_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` | `[MAINT(feed_maintenance)]` |
| `audit.audit_log` (родитель) | `feed_owner` · `R,W`: `SELECT,INSERT` (+ `SELECT` у `flexcrm_archiver`) | `[ACCT] AND [COMP_N_R]` *(+ `true` для `flexcrm_archiver`)* | `[ACCT] AND [COMP_N_W]` | **`false` / `false`** | **`false`** | `[MAINT(feed_maintenance)]`; WORM-триггеры (`55000`); `GRANT MAINTAIN` → `feed_maintenance`; листья: `REVOKE ALL` у R/W + 4×`false` |
| `audit.audit_merkle_roots` / `audit_merkle_members` / `audit_archive_manifest` / `erasure_certificates` | `feed_owner` · `R`: `SELECT` · `W`: `SELECT,INSERT` | `[ACCT]` | `[ACCT]` | **`false` / `false`** | **`false`** | `[MAINT(feed_maintenance)]` (строгий WORM) |
| `audit.legal_holds` | `feed_owner` · `feed_runtime, feed_worker` | `[ACCT]` | `[ACCT]` | `[ACCT]` / `[ACCT]` | **`false`** | `[MAINT(feed_maintenance)]` |
| `ai.ai_catalog_mounts` | `ai_gateway_owner` · `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` (`ai_gateway_worker` only) | `[ACCT] AND [COMP_W]` / `[ACCT] AND [COMP_W]` (`ai_gateway_worker` only) | **`false`** | `[MAINT(ai_gateway_maintenance)]`; `REVOKE INSERT,UPDATE,DELETE FROM ai_gateway_runtime` (`CF-21`) |
| `ai.ai_pii_map` / `ai_llm_dispatch_guards` / `ai_rag_source_bindings` / `ai_rag_erasure_requests` / `ai_rag_ingest_intents` / `ai_taint_sessions` / `ai_tool_policies` / `ai_tool_dedupe` / `v_ai_run_delegations` | `ai_gateway_owner` · `ai_gateway_runtime, ai_gateway_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` (`ai_rag_erasure_requests` / `dispatch_guards`: `false`) | `[MAINT(ai_gateway_maintenance)]`; `REVOKE INSERT,UPDATE` на `ai_rag_ingest_intents` у `ai_gateway_runtime` |
| `ai_agt.*` (`agt_agent_runs`, `agt_turn_steps`, `agt_confirmations`, `agt_action_journal`, `agt_chatom_blocks`) | `ai_gateway_owner` · `ai_gateway_runtime, ai_gateway_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` (`agt_action_journal`: `false`/`false`) | `false` | `[MAINT(ai_gateway_maintenance)]` |
| `ai_knk.*` (`knk_documents`, `knk_chunks`) | `ai_gateway_owner` · `R`: `SELECT` · `W`: `SELECT,INSERT,UPDATE,DELETE` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` | `[MAINT(ai_gateway_maintenance)]` |
| `ai_pxm.*` (`pxm_egress_policies`, `pxm_delivery_intents`, `webhook_delivery_receipts`) | `ai_gateway_owner` · `ai_gateway_runtime, ai_gateway_worker` | `[ACCT] AND [COMP_R]` | `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_R]` / `[ACCT] AND [COMP_W]` | `[ACCT] AND [COMP_W]` (`receipts`: `false`) | `[MAINT(ai_gateway_maintenance)]` |

---

### 4.4. Эталонный пример 4-командного + `RESTRICTIVE` RLS для вертикалей и проверка `InitPlan`

```sql
-- Пример полного комплекта политик на vert_construction.cns_sites (4 PERMISSIVE + 4 RESTRICTIVE + 1 MAINT)
ALTER TABLE vert_construction.cns_sites ENABLE ROW LEVEL SECURITY;
ALTER TABLE vert_construction.cns_sites FORCE ROW LEVEL SECURITY;
REVOKE ALL ON TABLE vert_construction.cns_sites FROM PUBLIC;
GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE vert_construction.cns_sites TO crm_core_runtime, crm_core_worker;
GRANT SELECT, INSERT, UPDATE, DELETE, MAINTAIN ON TABLE vert_construction.cns_sites TO crm_core_maintenance;

-- 4 PERMISSIVE политики (орг-изоляция L2 с некоррелированным InitPlan)
CREATE POLICY cns_sites_select_rls ON vert_construction.cns_sites
    AS PERMISSIVE FOR SELECT TO crm_core_runtime, crm_core_worker
    USING (company_id = ANY((SELECT org.resolve_visible_companies_v1())));

CREATE POLICY cns_sites_insert_rls ON vert_construction.cns_sites
    AS PERMISSIVE FOR INSERT TO crm_core_runtime, crm_core_worker
    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));

CREATE POLICY cns_sites_update_rls ON vert_construction.cns_sites
    AS PERMISSIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
    USING (company_id = ANY((SELECT org.resolve_visible_companies_v1())))
    WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));

CREATE POLICY cns_sites_delete_rls ON vert_construction.cns_sites
    AS PERMISSIVE FOR DELETE TO crm_core_runtime, crm_core_worker
    USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.active_company_id', true), '')::uuid));

-- 4 RESTRICTIVE политики (AppSeat барьер уровня ядра БД — 0 обхода для company_owner!)
CREATE POLICY cns_sites_seat_select_rls ON vert_construction.cns_sites
    AS RESTRICTIVE FOR SELECT TO crm_core_runtime, crm_core_worker
    USING (
        ARRAY['app:construction', 'app:construction_external']
        && (SELECT string_to_array(COALESCE(pg_catalog.current_setting('flexcrm.licensed_slots', true), ''), ','))
    );

CREATE POLICY cns_sites_seat_insert_rls ON vert_construction.cns_sites
    AS RESTRICTIVE FOR INSERT TO crm_core_runtime, crm_core_worker
    WITH CHECK (
        ARRAY['app:construction', 'app:construction_external']
        && (SELECT string_to_array(COALESCE(pg_catalog.current_setting('flexcrm.licensed_slots', true), ''), ','))
    );

CREATE POLICY cns_sites_seat_update_rls ON vert_construction.cns_sites
    AS RESTRICTIVE FOR UPDATE TO crm_core_runtime, crm_core_worker
    USING (
        ARRAY['app:construction', 'app:construction_external']
        && (SELECT string_to_array(COALESCE(pg_catalog.current_setting('flexcrm.licensed_slots', true), ''), ','))
    )
    WITH CHECK (
        ARRAY['app:construction', 'app:construction_external']
        && (SELECT string_to_array(COALESCE(pg_catalog.current_setting('flexcrm.licensed_slots', true), ''), ','))
    );

CREATE POLICY cns_sites_seat_delete_rls ON vert_construction.cns_sites
    AS RESTRICTIVE FOR DELETE TO crm_core_runtime, crm_core_worker
    USING (
        'app:construction' = ANY((SELECT string_to_array(COALESCE(pg_catalog.current_setting('flexcrm.licensed_slots', true), ''), ',')))
    );

-- 1 Maintenance-политика (V5: единственное разрешённое FOR ALL строго на *_maintenance)
CREATE POLICY cns_sites_maint_rls ON vert_construction.cns_sites
    AS PERMISSIVE FOR ALL TO crm_core_maintenance
    USING (true) WITH CHECK (true);
```

#### Контрольная CI-проверка `InitPlan` (шаг 09 `db-template-and-rls`)

```sql
-- Исполняется под crm_core_runtime на клонированном template_flexcrm_vN:
BEGIN;
SET LOCAL ROLE crm_core_runtime;
SET LOCAL flexcrm.account_id = '01950000-0000-7000-8000-000000000001';
SET LOCAL flexcrm.active_company_id = '01950000-0000-7000-8000-000000000010';
SET LOCAL flexcrm.visible_company_ids = '01950000-0000-7000-8000-000000000010';
SET LOCAL flexcrm.licensed_slots = 'plan:base,app:construction';
EXPLAIN (FORMAT JSON, COSTS OFF)
    SELECT id, title FROM vert_construction.cns_sites WHERE code = 'OBJ-01';
-- Обязательный инвариант теста: в плане присутствуют узлы InitPlan 1 и InitPlan 2,
-- а в узле Index Scan Filter отсутствует прямой вызов current_setting().
ROLLBACK;
```
