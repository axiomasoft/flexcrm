# 02. Топология данных, 2-уровневый Tenant, RLS и провижининг (`flex1.ru`)

> **Назначение:** Глобальная карта данных и мультиарендности FlexCRM: двухплоскостная модель (`flexcrm_control` + выделенная БД `acc_<hex>` на аккаунт с лимитом 500 БД/ячейку), 28 фиксированных кластерных ролей PG 19, единый 6-GUC `TenantSqlTransaction` CTE, кросс-аккаунтная идентичность Н1–Н4, провижининг (`flex1.ru` + `provision-sim`) и реестр всех схем. Полный DDL и RLS-матрица: [`specs/S01-database-ddl-and-rls-matrix.md`](specs/S01-database-ddl-and-rls-matrix.md) и [`specs/ddl/`](specs/ddl/).

---

## 1. Двухплоскостная, двухуровневая мультиарендность и лимит 500 БД/ячейку

FlexCRM совмещает **Level 1 физическую изоляцию аккаунта** (отдельная БД PG 19 `acc_<hex>`, клонируемая из `template_flexcrm_vN` по триггеру `flex1.ru`) с **Level 2 логической многокомпанейностью** (холдинг → юрлица/филиалы → отделы N:M) и **0 запросами к Control Plane БД на HTTP hot-path** (`ADR-011`, `ADR-013`). Каждый primary-узел PG 19 (`tenant_pg_clusters`, 32 vCPU / 128 GB RAM / NVMe) ограничен **капом 500 БД/ячейку** (новый кластер создаётся при `>= 420` БД [84%] или `>= 500k` файлов в `base/`).

```mermaid
flowchart TB
    subgraph CP["Plane 1: Control Plane DB (flexcrm_control, 6 schemas, public = 0 tables)"]
        ID["identity: cp_identities + cp_identity_accounts\n(Global UUIDv7 identity_id, H1-H4)"]
        PROV["provisioning: 8 tenant_pg_* + cp_accounts\ncp_provisioning_sagas + cp_fleet_migrations"]
        ENT["entitlements: 37 trf_* (Tariffler)\nSlots + Ed25519 EntitlementSnapshot"]
        BIL["billing: 152 billium_* (151 pre-PR-2 + 1 PR-2, ENABLE w/o FORCE)\n+ Central Commerz Storefront (0 subscriptions)"]
        AIM["ai_metering: cllm_* (ControLLM) + integration"]
    end

    subgraph DB1["Plane 2A: Dedicated Tenant DB acc_a1b2 (17 schemas + public.tenant_binding)"]
        BIND1["public.tenant_binding (cardinality=1, owner_id=tenant-postgres, incarnation varchar 128)"]
        HOLD["org: Holding -> Company A / Company B (ext.ltree) + N:M Depts"]
        DATA1["access · crm · tasks (Strategy C) · office_ops · commerce\nfiles · comms · social · audit · ai / ai_agt / ai_knk / ai_pxm\nvert_construction · integration"]
    end

    subgraph DB2["Plane 2B: Dedicated Tenant DB acc_c3d4 (Solo / IP)"]
        BIND2["public.tenant_binding (cardinality=1, owner_id=tenant-postgres, incarnation varchar 128)"]
        SOLO["org: 1 Company (Same Golden Template, Tariff-Gated APIs)"]
    end

    ID --> PROV
    ENT -. "Signed Snapshot / Policy Epoch" .-> DB1
    ENT -. "Signed Snapshot / Policy Epoch" .-> DB2
    PROV -. "STRATEGY WAL_LOG Clone + Fleet Waves" .-> DB1
    PROV -. "STRATEGY WAL_LOG Clone + Fleet Waves" .-> DB2
```

### Траектория плотности и пулинга PG 19 (10 → 5,000 выделенных БД)

| Стадия | Диапазон БД | Ячейки PG 19 (`tenant_pg_clusters`) | Схема подключений (0 session locks / 0 IO в TX с дня 1) |
|---|---|---|---|
| **Stage 0 (MVP)** | `1–50` БД | 1 primary (`4–16 vCPU`) | Прямой PG 19 (`:5432`), `Pdo\Pgsql::ATTR_DISABLE_PREPARES => true`, `ATTR_PERSISTENT => false`, `set_config(..., true)`. |
| **Stage 1 (Cap)** | `50–500` БД | 1 primary (`32 vCPU / 128 GB`) | PgBouncer `>= 1.26.1` (`min_pool_size=0`, `default_pool_size=6`, раздельные пулы HTTP vs Queue) или Yandex Odyssey `>= 1.5.0` (`PR-T2B`). |
| **Stage 2A (Multi-Cell)** | `500–5,000` БД | `4` (2k) — `10` (5k) ячеек (`<= 500` БД/ячейку) | Multi-cell маршрутизация (`PR-T2C`) + локальный Unix-socket PgBouncer sidecar на FPM-хостах (`0.1–0.3ms` connect при сохранении `pm.max_requests=1`). |

---

## 2. Стыковка `axiomasoft/tenant`, 6-GUC `TenantSqlTransaction` CTE и 28 ролей PG 19

1. **Level 1 (`axiomasoft/tenant` + `tenant-postgres`, `runtime_profile = 'laravel-pg-database'`):** `SafeTenantRuntime`, `DatabaseFacility`, `ContextRequestBoundary`, `QueueContextBoundary` (`corex-tenancy` ЗАПРЕЩЁН). **Строгое разделение верификаторов привязки (`L2-11`):**
   - **Runtime Verifier (HTTP / Queue hot-path — `0` запросов к Control Plane PG):** проверяет подписанный маршрут (`SignedRoute`) и локальную строку `public.tenant_binding` (`owner_id = 'tenant-postgres'`, `resource_ref = 'account:<uuid>'`, `incarnation`, `route_revision`, `recovery_generation`) непосредственно на выделенном тенантном соединении.
   - **Management Verifier (`PostgresBindingVerifier`, provisioning / recovery):** используется исключительно на управляющих операциях (`flexcrm_control.provisioning.tenant_pg_resources` + прямой коннект `RecoveryOperator` на выделенном management-соединении; исключение сессионных блокировок `V3`/`V4` ограничено management-контуром и запрещено на tenant request paths).
   - Upstream-PRs (`P0.2`): `PR-T1` (top-level `database_search_path` при сохранении `facilities.database: bool`, `pg_temp` строго последним), `PR-T2` (усиленный `dropUnactivated()` с physical fence, сверкой OID, claim/incarnation и атомарным исключением активации + `DROP DATABASE WITH (FORCE)` + `REVOKE CONNECT FROM PUBLIC`), `PR-T2B`/`PR-T2C` (развязка host:port пулера и multi-cell маршрутизации), фабрика route→`FacetAccess` на уровне `TenantFacilitiesRegistrar` при сохранении сигнатуры `BindingVerifier::verify(BindingVerificationInput)`.
2. **Level 2 (`ExtensionRef` + `OrgScopeFacility`):** `ExtensionRef('flexcrm:org_scope', v1)` несёт `(companyId, companyMode, activeRoleId, orgEpoch, actorId)` через HTTP и `QueueContextBoundary`.
3. **Единый 1-roundtrip 6-GUC `TenantSqlTransaction` CTE (`ADR-015`):** выполняется строго **после** опционального `SET TRANSACTION ISOLATION LEVEL` (исключая SQLSTATE `25001`), сверяя `public.tenant_binding` и выставляя `SET LOCAL`:
   - `flexcrm.account_id` (`uuid`), `flexcrm.company_id` (`uuid` или `''`), `flexcrm.company_mode` (`'scoped' | 'holding_subtree' | 'holding_all' | 'system'`), `flexcrm.visible_company_ids` (`uuid[]`, предвычислено через `SECURITY DEFINER` **`org.resolve_visible_companies(p_actor_id uuid, p_root_company_id uuid, p_mode text)`** с привязкой `p_actor_id` к верифицированной идентичности запроса; definer устанавливается на привилегированном bootstrap с временным `CREATE` для владельца, явным `GRANT USAGE ON SCHEMA org` и `GRANT EXECUTE` всем вызывающим ролям клеток, после чего временный `CREATE` отзывается), `flexcrm.actor_id` (`uuid`), `flexcrm.active_role_id` (`uuid`, DSD `|active_roles| = 1`).
   - **В `apps/office-files`:** тот же CTE дополнительно выставляет `vaulter.tenant_id = flexcrm.company_id` (совместимость с `VaulterDatabase`/`RlsPolicyBuilder`).
   - **Канонический Template A Runtime RLS (`ENABLE + FORCE RLS`, 4 command-specific политики — НИКОГДА `FOR ALL` с `visible_company_ids` в `USING`, приведение `::uuid[]` строго СНАРУЖИ скалярного подзапроса!):**
     ```sql
     -- FOR SELECT (видимое поддерево холдинга; InitPlan + B-tree Index Cond):
     USING (company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), '')::uuid[], ARRAY[]::uuid[]))::uuid[]))
     -- FOR INSERT:
     WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
     -- FOR UPDATE (старая и новая строка обязаны принадлежать активной компании):
     USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
     WITH CHECK (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
     -- FOR DELETE (строго активная компания):
     USING (company_id = (SELECT NULLIF(pg_catalog.current_setting('flexcrm.company_id', true), '')::uuid))
     ```
   - **Задокументированные исключения с `OR` (отдельно от Template A, с квалификацией планов запросов):** (a) таблицы с nullable `company_id` (`org_settings`, shared-таблицы `comms`/`social`/`audit`) используют command-specific политики с обязательной проверкой верифицированного `flexcrm.account_id` в каждой ветке и требованием холдинговых прав (`company_mode = 'holding_all'`) для записи строк `company_id IS NULL`; (b) ветки self-read актора (`user_id = flexcrm.actor_id`); (c) межкомпанейское чтение по `crm_entity_shares` в CRM.
   - Политика `system` выдаётся строго `TO <cell>_maintenance, <cell>_migrator` (никогда `*_runtime`).
4. **28 фиксированных кластерных ролей PG 19 (0 per-DB ролей!, `ADR-005`):**
   - **25 ролей клеток** (5 префиксов `cp`, `crm_core`, `office_files`, `comms_social`, `ai_gateway` × 5 ролей: `*_owner` `NOLOGIN`; `*_migrator` `60s/2s/30s`; `*_maintenance` `60s/2s/30s`; `*_runtime` `NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`, `5s/1s/10s`; `*_worker` `NOBYPASSRLS`, `30s/2s/15s`).
   - **3 узкие `BYPASSRLS` utility-роли (non-superuser, никогда не выдаются HTTP/Queue напрямую):**
     1. **`org_tree_reader`** (`NOLOGIN BYPASSRLS`) — владелец `SECURITY DEFINER` хелперов (`org.resolve_visible_companies(uuid, uuid, text)`, `social.search_feed_ids_v1(...)`, `office_ops.resolve_public_booking_token(...)`) и явных узких **definer-исключений записи** (триггеры сопровождения `org.org_tree_meta`, `org.org_dept_closure`, `access.acc_epoch_fence` / `access.verify_epoch_fence_v1` / `access.consume_entity_quota_v1`, где прямые DML права у `*_runtime` отозваны).
     2. **`flexcrm_archiver`** (`LOGIN BYPASSRLS`) — `pg_dump` бэкапы/архивы offboarding; получает явные права **`USAGE` на каждую схему + `SELECT` на все таблицы и последовательности** (включая `ALTER DEFAULT PRIVILEGES` для будущих партиций) в обеих плоскостях (`flexcrm_control` и `acc_<hex>`), так как `BYPASSRLS` само по себе не даёт `USAGE`/`SELECT`.
     3. **`flexcrm_replicator`** (`LOGIN REPLICATION BYPASSRLS`) — логическая репликация PG 19 для переносов `> 50 GB` с безусловным `REFRESH SEQUENCES`; также получает явные **`USAGE` на схемы + `SELECT` на таблицы/последовательности** (вкл. `ALTER DEFAULT PRIVILEGES`) для первичной копии таблиц.

> [!WARNING]
> **Два базовых RLS-режима в платформе (после `P0.6`):** (1) **100% таблиц в `acc_<hex>`** — **`ENABLE + FORCE RLS`** под `flexcrm.*` (плюс `vaulter.tenant_id` в `office-files`), включая **`social.sck_*` (`SocKit`)**, где апстрим `P0.6` добавляет `rls_mode: 'disabled' | 'enforced'` (upstream default `'disabled'` для обратной совместимости), а хост FlexCRM устанавливает **`rls_mode => 'enforced'`** и разворачивает тенантные RLS-политики на `sck_*` (проверка `V5` и `data-ownership.json` версионированы по capability и выбранному `rls_mode`); (2) **152 продакшен-таблицы `billium_*` в `flexcrm_control.billing`** (`151` таблица из 29 базовых миграций pre-`PR-2` = `58 A + 59 B + 5 C + 1 D1 + 3 D2a + 2 D2b + 20 D3 + 3 D4` + `1` таблица `billium_document_delivery` в Group B из `PR-2` = **`58 A + 60 B (59 pre-PR-2 + 1 PR-2) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (source_scope::jsonb) + 2 D2b (scope_key 4-field JCS RoutingScope::key() + billium.intent_owner_namespace) + 20 D3 (incl. 3 billium_usage_aggregate_* children) + 3 D4 = 152`**) — **`ENABLE` БЕЗ `FORCE`** под нативными GUC `billium.installation_ref`, `billium.seller_ref`, `billium.environment` (никогда `app.billium_*`!).

---

## 3. Кросс-аккаунтная идентичность (Н1–Н4) и 3 стора Redis 7

- **Н1:** `org.org_users.id === identity.cp_identities.id` (UUIDv7 — единственный сквозной ключ между БД).
- **Н2 (Жёсткий запрет):** авто-слияние или привязка учёток по телефону/email категорически запрещены.
- **Н3:** `phone` неуникален глобально; `email` регистронезависимо уникален в `cp_identities` (`WHERE deleted_at IS NULL`).
- **Н4:** публичной саморегистрации в CRM нет; приглашение по email — только транспорт привязки подтверждённого `identity_id`.
- **SSO и ревокация `<= 60s` (`ADR-016`):** `tenant.facilities.session = false`, долгоживущая сессия IdP + короткоживущие Ed25519 Account Access Assertions (`TTL = 45s`, 0 запросов в CP БД на tenant HTTP). **3 изолированных стора Redis 7 (`noeviction`, AOF `everysec`):** `cache.default` (tenant), `central` (ровно 1 стор в `tenant.central_cache_stores`), `session.store` (IdP — защита от очистки сессий при `cache:clear` и Laravel #59515).

---

## 4. Триггер провижининга (`flex1.ru`), Golden Template и `provision-sim`

```mermaid
sequenceDiagram
    participant Trigger as provision-sim / flex1.ru Webhook
    participant CP as apps/control-plane (Provisioning)
    participant TRF as Tariffler (flexcrm_control)
    participant TPG as tenant-postgres (PG 19 Cell)
    participant TDB as New Tenant DB (acc_hex)

    Trigger->>CP: ProvisionAccountCommand (operation_id, signup_key, owner, entitlements)
    CP->>CP: TX1: Validate RFC 8785 JCS hash, reserve cp_accounts + cp_identity_accounts
    CP->>TRF: AssignPlan (slot=plan + slot=app:*) + Pools + Overrides -> signed EntitlementSnapshot
    CP->>TPG: CREATE DATABASE acc_hex TEMPLATE template_flexcrm_vN STRATEGY WAL_LOG
    TPG->>TDB: Update public.tenant_binding in-place (owner_id='tenant-postgres', resource_ref='account:uuid', incarnation)
    CP->>TDB: GRANT CONNECT to cell roles + Seed L2 Org, owner (H1), system roles, default drives/spaces
    CP->>CP: TX2: Mark cp_accounts active + emit tenancy.account.activated
    CP-->>Trigger: ProvisionedAccountReceipt (account_id, db_name, incarnation, policy_epoch)
    Note over CP,TDB: On failure -> PR-T2 dropUnactivated() + DROP DATABASE WITH (FORCE)
```

- **Защита Golden Template и маркер `public.tenant_binding` (`ADR-012`, `L2-03`):** в `template_flexcrm_vN` таблица `public.tenant_binding` (владелец `cp_owner`) **засеяна ровно `1` доверенной строкой-маркером шаблона** (`singleton = true`, `protocol = 'tenant.binding/1'`, `owner_id = 'tenant-postgres'`, `resource_ref = 'template:template_flexcrm_vN'`, `incarnation = <template-uuidv7>`, `recovery_generation = <32-hex>`). Реальный `MarkerWriter.php:35-49` при клонировании блокирует эту единственную строку, проверяет равенство доверенному маркеру шаблона и обновляет её in-place на `resource_ref = 'account:<uuid>'` с сохранением `owner_id = 'tenant-postgres'`. Гейт `V3` контролирует: `flexcrm_control.public` = `0` таблиц; `template_flexcrm_vN.public.tenant_binding` = `1` строка маркера шаблона; `acc_<hex>.public.tenant_binding` = `1` account-bound строка. После прогона миграций и гейтов `V1..V8` шаблон защищается через **`REVOKE CONNECT FROM PUBLIC`** (разрешая только `*_migrator` / `flexcrm_provisioner`). **НИКОГДА не ставить `ALLOW_CONNECTIONS = false`** — это ломает `TemplateIntegrityVerifier` в `tenant-postgres`!
- **CLI-симулятор MVP (`tools/bin/provision-sim`):** прогоняет боевую сагу во всех **4 канонических пресетах** (`solo_basic`, `smb_pro`, `holding_construction_ent`, **`cross_account_accountant`**), а также `verify <account_id>` (RLS под `*_runtime`, 403 по тарифу, `public` = только `tenant_binding` cardinality=1, идемпотентность `signup_key`) и `teardown <account_id>` (строго под единым 4-факторным конъюнктивным `TestResourceGuard` без обходов).
- **Rolling Fleet Migrations & Backup Fencing (`ADR-014`):** обновления флота идут строго по модели Expand → Backfill → Contract через `cp_fleet_migrations` (волны canary `1% → 10% → 100%`, `lock_timeout=2s`). Восстановление из бэкапа защищено 4-точечной сверкой `recovery_generation` (внешний `RecoveryAnchor` вне когорты бэкапа == `tenant_pg_control` == `cp_control_routes` == `public.tenant_binding`; расхождение → `503 FENCED_RECOVERY_GENERATION`).

---

## 5. Каноническая карта схем (6 схем Control Plane + 17 выделенных схем Tenant DB)

### 5.1 Control Plane DB (`flexcrm_control` — 6 схем, `public` = 0 таблиц)

| Схема | Владелец (Модуль) | Ключевые таблицы и RLS-режим |
|---|---|---|
| `provisioning` | `control-plane/Provisioning` | 8 `tenant_pg_*` + `cp_accounts`, `cp_domains`, `cp_provisioning_sagas`, `cp_fleet_migrations`, `cp_schema_states`, `cp_control_routes`, `cp_ops_maintenance_jobs` |
| `identity` | `control-plane/GlobalIdentity` | `cp_identities`, `cp_identity_accounts`, `cp_idp_sessions`, `cp_oauth_clients`, `cp_refresh_tokens`, `cp_impersonation_grants`, `cp_revocation_epochs` |
| `entitlements` | `control-plane/Entitlements` | **37 `trf_*` таблиц** (`Tariffler`) + `cp_vertical_catalog`, `cp_entitlement_snapshots` |
| `billing` | `control-plane/SaasBilling` | **152 продакшен-таблицы `billium_*`** (`151` из 29 базовых миграций pre-`PR-2` = `58 A + 59 B + 5 C + 1 D1 + 3 D2a + 2 D2b + 20 D3 + 3 D4` + `1` `billium_document_delivery` из `PR-2`; 8-групповая RLS **`ENABLE` БЕЗ `FORCE`**: **`58 A + 60 B (59 pre-PR-2 + 1 PR-2) + 5 C + 1 D1 (billium_rating_commitment_term) + 3 D2a (text JSON source_scope::jsonb->>'installationRef'/'sellerRef'/'environment') + 2 D2b (scope_key 4-field JCS RoutingScope::key() + billium.intent_owner_namespace) + 20 D3 (incl. 3 billium_usage_aggregate_* children) + 3 D4 = 152`** под `billium.*` GUCs) + central `cmz_*` storefront (0 `commerz-subscriptions`!) + `cp_aifina_export_cursors` |
| `ai_metering` | `control-plane/AiMetering` | `cllm_*` (`ControLLM`: rate cards, 15-state ledger, policy accounts, intents, `usage_receipts`) + `cp_ai_budget_routes` |
| `integration` | `packages/outbox` | `integration.events`, `integration.deliveries` (`out_of_order_deferrals`), `carrier_*`, `integration.consumer_diagnostics_v1()` |

### 5.2 Dedicated Tenant DB (`acc_<hex>` — 17 выделенных схем + `public.tenant_binding`)

| Схема | Владелец (Клетка / Модуль) | Ключевые таблицы, особенности и RLS-режим |
|---|---|---|
| `public` | `cp_owner` / `tenant-postgres` ONLY | **ТОЛЬКО** `public.tenant_binding` (`singleton boolean PK DEFAULT true CHECK(singleton)`, `protocol = 'tenant.binding/1'`, `owner_id = 'tenant-postgres'`, `resource_ref`, `incarnation varchar(128)`, `recovery_generation varchar(128)`): cardinality = **1** строка доверенного маркера в `template_flexcrm_vN` (обновляется in-place `MarkerWriter` на `account:<uuid>` при клонировании). Гейты `V1`/`V3`. |
| `ext` | Platform Extensions | Расширения `ltree`, `btree_gist`, `pg_trgm`, `vector` (0 таблиц; `citext` запрещён). |
| `org` | `crm-core/OrgStructure` + `VerticalHost` | `org_users` (`id=identity_id`), `org_companies` (`ltree`), `org_departments` (`ltree`), `org_department_members` (N:M), `org_company_members`, `org_invitations` (Н4), `org_settings`, `org_entitlement_cache`, `mod_modules`, `mod_records`, `mod_lifecycle_log`. `ENABLE+FORCE`. |
| `access` | `crm-core/AccessControl` | 7 `azg_*` + `acc_roles`, `acc_role_permissions`, `acc_user_role_assignments`, `acc_active_role_sessions`, `acc_resource_acls`, `acc_node_ancestors`, `acc_epoch_fence`, **`acc_quota_counters`** (единые Class C лимиты). `ENABLE+FORCE`. |
| `crm` | `crm-core/Crm` | `crm_pipelines`, `crm_stages`, `crm_companies`, `crm_contacts`, `crm_requests`, `crm_leads`, `crm_deals`, `crm_stage_history`, `crm_relation_defs`, `crm_relations` (`COLLATE "C"`), `crm_activities`, monthly-partitioned `crm_timeline*` (NO DEFAULT), rollups. `ENABLE+FORCE`. |
| `tasks` | `crm-core/Tasks` + `DynamicProcesses` | `tsk_*` (DAG-зависимости, шаблоны, таймеры) + **Strategy C Zero-DDL** (`proc_definitions`, `proc_versions`, `proc_instances`, `proc_approval_steps`, `proc_custom_entities`, `proc_field_schemas`, `proc_records`, `proc_idx_{text,num,ts,uuid}` — 0 runtime `ALTER TABLE`, 0 `cst_<slug>`) + `sys_saved_views*` + расширенная `sys_wakeups`. `ENABLE+FORCE`. |
| `office_ops` | `crm-core/Calendar` + `Attendance` | 16 `cal_*` (`EXCLUDE USING gist` `[)` + 156-ФЗ `cal_booking_consents`) + 16 `att_*` (ТК РФ 144-ФЗ, `EXCLUDE USING gist` на `att_absences` с **`company_id WITH =`**). `ENABLE+FORCE`. |
| `commerce` | `crm-core/TenantCommerce` | 113 `cmz_*` (`schema_scope=tenant`, 0 `tenant_id`, incl. B2B quotes) + хост-таблицы `tcom_company_stores`, `tcom_deal_quote_links`, `tcom_order_fx_snapshots` (`ENABLE+FORCE` на `tcom_*`). |
| `files` | `office-files/*` | 74 `v_*` (core/collab/sheets/editor-pro/vaulter-ai) + `v_node_ancestors` (`crosses_boundary`) + `ref_org_members` + `crm_entity_acl_entries` + `doc_templates`, `doc_render_jobs`, `doc_legal_holds` (402-ФЗ). `ENABLE+FORCE` + dual GUC (`flexcrm.company_id` & `vaulter.tenant_id`). |
| `comms` | `comms-social/Messenger` + `EntityDiscussions` + `Webhooks` | 36 `chatom_*` (3 статических пространства `chatom_{msg,ent,omni}_*`) + `msg_*` (`msg_entity_channels` с `work_order`, `msg_entity_subscriptions`, `msg_realtime_publish_intents`, `msg_omnichannel_{bindings,delivery_log}`, `msg_erasure_receipts`) + управляемые вебхуки `webhook_{subscriptions,deliveries,dlq}` (`ENABLE+FORCE` на `msg_*` и `webhook_*`). |
| `social` | `comms-social/CompanyFeed` | `sck_*` (**`rls_mode = 'enforced'` после `P0.6`** — тенантные RLS-политики на `social.sck_*`, проверка `V5` версионирована по capability/`rls_mode`; upstream default `'disabled'` сохранён для BC) + хост-таблицы `feed_*`, `activity_stream_entries` (`ENABLE+FORCE`). |
| `audit` | `comms-social/EventsAudit` + `Notifications` | Monthly-partitioned WORM `sys_audit_log` (NO DEFAULT, BRIN, `timestamptz(6)`), `audit_merkle_roots`, `ntf_notifications`, `ntf_preferences`, `ntf_realtime_delivery_intents`. `ENABLE+FORCE`. |
| `ai` | `ai-gateway/*` | `ai_pii_map` (152-ФЗ, никогда не покидает БД аккаунта), `ai_catalog_mounts`, `ai_llm_dispatch_guards`, `ai_tool_policies`, `ai_taint_sessions`, `ai_tool_dedupe`. `ENABLE+FORCE`. |
| `ai_agt` | `ai-gateway/AgentRuntime` | Изолированная схема `agentools-postgres` (outbox/inbox изолированы от `knowkit`). `ENABLE+FORCE`. |
| `ai_knk` | `ai-gateway/KnowledgeRag` | Изолированная схема `knowkit` + `pgvector` (64 табл., persistent `halfvec(1024)`/`bit(1024)` HNSW). `ENABLE+FORCE`. |
| `ai_pxm` | `ai-gateway/ExternalEgress` | 32 `pxm_*` (`Proxyma` tenant governed egress, `tenant_key = <account_id>:<company_id>`). |
| `vert_construction` | `modules/verticals/Construction` | **17 физических `cns_*`** (`16` базовых доменных + `cns_subcontractor_access`: `11` коммерческих hard-denied + `6` субподрядных `cns_subcontractor_access`, `cns_objects`, `cns_work_orders`, `cns_works`, `cns_ks_acts`, `cns_ks_act_lines`); отдельно **4 логические проекции** (`cns_ks3_certificates`, `cns_daily_logs`, `cns_smeta_audit_runs`, `cns_material_balances`). `ENABLE+FORCE` + command-specific fail-closed `RESTRICTIVE` subcontractor policy. |
| `integration` | `packages/outbox` | Daily-partitioned (NO DEFAULT) `integration.events`, `integration.deliveries`, `carrier_*`, `worker_leases`, `SECURITY DEFINER` routines (`SET search_path = pg_catalog, integration, pg_temp`). |

### Концептуальная ER-карта связей внутри аккаунта (`acc_<hex>`)

```mermaid
erDiagram
    ORG_COMPANY ||--o{ ORG_COMPANY : "parent (ext.ltree)"
    ORG_COMPANY ||--o{ ORG_DEPARTMENT : "has"
    ORG_USER ||--o{ ORG_DEPARTMENT_MEMBER : "N:M"
    ORG_DEPARTMENT ||--o{ ORG_DEPARTMENT_MEMBER : "has"
    ORG_USER ||--o{ ACC_USER_ROLE_ASSIGNMENT : "holds roles"
    ACC_ROLE ||--o{ ACC_USER_ROLE_ASSIGNMENT : "assigned"
    ORG_COMPANY ||--o{ CRM_DEAL : "owns (RLS)"
    CRM_DEAL ||--o{ CRM_TIMELINE_TARGET : "timeline"
    ORG_COMPANY ||--o{ TSK_TASK : "owns (RLS)"
    PROC_VERSION ||--o{ PROC_INSTANCE : "pinned version"
    TSK_TASK ||--o| MSG_ENTITY_CHANNEL : "Chatom space"
    ORG_COMPANY ||--o{ V_DRIVE : "drives"
    V_DRIVE ||--o{ V_NODE : "folders and files"
    V_NODE ||--o{ V_NODE_ANCESTORS : "closure table"
    ORG_COMPANY ||--o{ FEED_STREAM_ENTRY : "CompanyFeed"
```

---

## 6. Навигация по DDL, ADR и связанным спецификациям

- **Полный физический DDL, RLS-матрица и разбиение по схемам:** [`specs/S01-database-ddl-and-rls-matrix.md`](specs/S01-database-ddl-and-rls-matrix.md) и директория [`specs/ddl/`](specs/ddl/).
- **E2E-потоки провижининга, fleet-миграций и сценарии `provision-sim`:** [`specs/S02-e2e-flows-and-provisioning-scenarios.md`](specs/S02-e2e-flows-and-provisioning-scenarios.md) и [`domains/01-provisioning-tenancy-and-org.md`](domains/01-provisioning-tenancy-and-org.md).
- **Реестр решений (`ADR-011..ADR-018`) и upstream-PR (`PR-T0..PR-T2C`):** [`DECISIONS.md`](DECISIONS.md), [`decisions/02-tenancy-provisioning-org.md`](decisions/02-tenancy-provisioning-org.md), [`specs/S05-safety-invariants-quotas-and-upstream-prs.md`](specs/S05-safety-invariants-quotas-and-upstream-prs.md) и [`phases/phase-02-control-plane-provisioning-tenancy/PHASE.md`](phases/phase-02-control-plane-provisioning-tenancy/PHASE.md).
