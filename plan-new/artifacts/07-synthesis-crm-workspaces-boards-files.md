# Инженерная выжимка архитектурного аудита FlexCRM (#14, #19, #15)

Источники:
- `#14`: `14_Архитектурный аудит и декомпозиция FlexCRM.md`
- `#19`: `19_Аудит Архитектуры Ядра FlexCRM.md`
- `#15`: `15_Архитектурный аудит и инженерная спецификация полировки клетки.md`

Целевой стек: **PHP 8.6** (`\SortDirection`, `\Time\Duration`, `clamp()`, defaults на `readonly`-свойствах, PFA), **Laravel 13.43–13.44** (`JsonSchema::rules()`, `#[RetryFor]`, `lockForNoKeyUpdate()`, `DB::whenTransactionRunsLongerThan()`), **PostgreSQL 19.0** (`uuidv7()`, `ON CONFLICT DO SELECT`, `REPACK (CONCURRENTLY)`, `WAIT FOR LSN`, `WITHOUT OVERLAPS`, адресный `LISTEN/NOTIFY`, `lz4` TOAST, `pg_plan_advice`/`pg_stash_advice`, без отозванных `SPLIT/MERGE PARTITIONS`, `SQL/PGQ`, `FOR PORTION OF`), **brick/math 1.0.0** (`RoundingMode::HalfUp`, 0 `float`), **MCP 2026-03-26 / 2025-11-25 / 2026-07-28** (`JSON Schema 2020-12`, `outputSchema` + `structuredContent`, `ToolAnnotations`, `elicitation/create`). Инварианты ядра: L1 `acc_<hex>` DB-per-account + L2 `ltree` + `ENABLE` & `FORCE RLS` + 0 cross-schema FK + 0 сетевого I/O в PG TX (`S04`).

---

## 1. Декомпозиция `apps/crm` (#14)

### 1.1. Платформенное кольцо и ациклический DAG (Depth 0..6, 17 узлов)

Устраняются паразитные зависимости бизнес-модулей от `Tasks` и `OrgStructure` за счёт стратификации поверх без-I/O контрактов `packages/core-sdk` (`FlexCrm\Core\Sdk\*`: `EntityRef`, `CursorPage`, `FilterQuerySpec`, `DomainProblem`, `OperationDefinition`, `McpToolPort`, `FlsPolicyEnforcer`, `SearchReadProjector`, `BatchEntityHydratorPort`).

| Depth | Кольцо | Модуль | БД-схема и таблицы | Назначение и ключевой рефакторинг |
|---:|---|---|---|---|
| **0** | `modules/core` | **CoreSettings** | `sys.settings_definitions`, `sys.settings_overrides` | Вынос `OrgSettingsCascadeService` из `OrgStructure`; удаление дубля `PgOrgSettingsRepository`; каскад `Default → Account → Holding → Company → Department → User` по `ltree`. |
| **0** | `modules/core` | **EntityRegistry** | `sys.entity_types`, `sys.entity_relations`, `sys.search_documents` | Универсальные связи и поиск по `EntityRef(type, id)`. Удаление `NullSearchReadProjector`, внедрение `PgSearchReadProjector` (`STABLE SECURITY DEFINER` с `BitmapOr` по GIN `tsv_public`/`tsv_restricted` + `gin_trgm_ops` `word_similarity_threshold=0.35`, `WAIT FOR LSN '2s'`). |
| **1** | `modules/core` | **WakeupDriver** | `sys.wakeups`, `sys.wakeup_dead_letters` | Вынос из `Tasks`; ликвидация дубля `Wakeup/` и `Wakeups/`; единый `WakeupSchedulerPort` на `\Time\Duration`. |
| **1** | `modules/core` | **OrgStructure** | `org.*` | Сведение `HttpProblemException`/`OrgStructureException`/`OrgProblem` в `DomainProblem`; замена хардкода `'company_owner'` в `ReconcileSeatsAction` на право `org.seats.exempt`; перенос `OrgScopeFacility.php` из `apps/crm/app/Tenancy/` в `OrgStructure\Infrastructure\Tenancy\`. |
| **2** | `modules/core` | **AccessControl** | `access.entity_shares`, роли/политики | AzGuard 2.0, строгий инвариант единственной активной роли `active_role_id`, 4-контурный FLS, `AppSeat`, `ThreeTierEntitlementResolver` (Ed25519). |
| **3** | `modules/core` | **SavedViews** | `sys.saved_views`, `sys.saved_view_shares`, `sys.saved_view_pins` | Вынос из `Tasks`; AST-проверка `FlsPolicyEnforcer::enforceQuerySpec()` (прямые запросы к закрытому полю → `403 fls_field_restricted`; общие View при `sanitizeForSharedView=true` → удаление из `ORDER BY` + `CASE WHEN <fls_contour_sql> THEN col ELSE NULL END`). |
| **3** | `modules/core` | **VerticalHost** | Слоты `Packman SchemaSet`, `AppSeat` | Хост подключения отраслевых вертикалей без прямых зависимостей в ядро. |
| **3** | `modules/crm` | **Workflows** | `wf.definitions`, `wf.definition_versions`, `wf.executions`, `wf.step_tokens`, `wf.approval_ballots`, `wf.ooo_delegations`, `wf.sod_policies` | Выделение оркестратора из `DynamicProcesses` (из схемы `tasks` в `wf`). Закрытие за `WorkflowRuntimePort` (адаптеры: `PgDagWorkflowRuntime` на `FOR UPDATE SKIP LOCKED` + `TemporalWorkflowRuntime` на `temporalio/sdk-php` с `WorkflowIdReusePolicy::RejectDuplicate`). Взвешенный кворум, OOO, SoD (`requester_user_id != approver_user_id` с учётом OOO-заместителей). Проверка ацикличности `WITH RECURSIVE ... CYCLE` (глубина ≤ 64, узлов ≤ 200). |
| **3** | `modules/crm` | **Calendar** | `cal.*`, `cal.sync_changelog` | `sabre/dav ^4.7.1`, `rlanvin/php-rrule ^3.0`. Бронь переговорных: `EXCLUDE USING gist (resource_id WITH =, slot WITH &&) WHERE (status = 'confirmed')` на `tstzrange(..., '[)')`. `SyncSupport::getChangesForCalendar()`, ETag в кавычках, подавление эхо-петель через `ical_sequence` и `origin_mutation_hash`. Разрыв `in-tx-allowlist.json` (`MeetingPairPort` → Outbox `CalendarMeetingChanged` с `subject_ref`, `allowlist == []`). Напоминания VALARM в `WakeupDriver`. |
| **4** | `modules/crm` | **SmartProcesses** | `sp.types`, `sp.fields`, `sp.field_slug_aliases`, `sp.pipelines`, `sp.stages`, `sp.records`, `sp.record_index_entries`, `sp.record_unique_values` | Выделение конструктора сущностей из `DynamicProcesses` (из `tasks` в `sp`). JSONB Strategy C (`attributes` под неизменяемым `field_uid` `'f_01j...'`) + безблокировочная типизированная индексация (квоты на `sp.<slug>`: `≤ 15` индексируемых, `≤ 5` уникальных с `norm_hash BYTEA` SHA-256) + фоновый промоушен до `8` частичных `CREATE INDEX CONCURRENTLY` при `> 100k` строк + `REPACK (CONCURRENTLY)`. Перенос 3 контроллеров из `Infrastructure/Persistence/Http/*` в `Operations/*`. |
| **4** | `modules/crm` | **Tasks** | `tasks.*` | Проекты, спринты, чеклисты, зависимости, шаблоны, RRULE, время в сек, KPI. Вынос 7 контроллеров из `Infrastructure/Persistence/Http/*` в `Operations/*`. |
| **4** | `modules/crm` | **Sales** *(бывш. Crm)* | `sales.companies`, `sales.contacts`, `sales.counterparty_identifiers`, `sales.merge_redirects`, `sales.pipelines`, `sales.stages`, `sales.requests`, `sales.leads`, `sales.deals`, `sales.deal_quote_snapshots`, `sales.activities`, `sales.timeline_entries` (RANGE по месяцам + RLS на каждой партиции + `REVOKE ALL` у runtime на листах), `sales.inbox_bindings`, `sales.marketing_consents`, `sales.marketing_suppressions`, `sales.marketing_delivery_intents` | 1 `SalesModuleManifest` (< 80 LOC, `Packman SchemaSet`) вместо 4 провайдеров. `CrmConversationWireController` → `Operations/OmnichannelInbox/IngestConversationWireOp`. Починка миграций `2026_04_09_*` (префикс `sales.`, `MigrationDownGuard`, `SET LOCAL ROLE`, `WITH CHECK`). Опциональный режим лидов `sales.pipeline.lead_mode` (`disabled \| optional \| mandatory`). Буфер «Неразобранное» (`sales.requests`). Идемпотентный upsert по ИНН/телефону/email через `ON CONFLICT DO SELECT`. `sales.merge_entities` с правом `*.merge` + блокировкой в порядке возрастания UUID через `lockForNoKeyUpdate()` + Outbox `EntityMergedEvent`. Смена компании контакта: закрытые сделки остаются за старой компанией, связь в `sys.entity_relations` → `former_employee`. Переход сделки в `won`: промежуточный статус `closing_approval_pending` → Outbox → `Workflows` → `WorkflowCompleted` → `won` + `DealWonFinalized` → параллельно `Tasks` (проект) и `TenantCommerce` (Order/Invoice + Typst PDF). |
| **4** | `modules/crm` | **Attendance** | `att.production_calendars`, `att.work_schedules`, `att.employee_schedule_assignments` (`EXCLUDE USING gist` по `employee_member_id`, `effective_period DATERANGE`), `att.absence_requests`, `att.day_overrides`, `att.timesheet_periods`, `att.timesheet_rows` | Новый модуль (`0` файлов на старте). Табель по отклонениям (форма № Т-13, графы 1..13) на производственном календаре РФ (2026: 247 раб. дней, 118 вых/праздн, 4 предпраздничных -1 ч по ч. 1 ст. 95 ТК РФ, 1 972 ч при 40-ч неделе). Интервалы в целых минутах (`INT`). Учёт ст. 120 ТК РФ (праздники в отпуске `ОТ` → `В/26`). Лицензия `app:attendance` (`flat` или `per_seat`). FLS-право `attendance.absence.view_medical_code` скрывает коды `Б/19`, `Р/14`. Рендер `t-13.typ` PDF в Vaulter с Legal Hold. |
| **5** | `modules/crm` | **TenantCommerce** | `commerce.*` | 5 ACL-портов к `axiomasoft/commerz 0.1.0`. Удаление `TenantCommerceException`/`CommercePersistenceProblem` → `DomainProblem`. Налоги 2026 (НДС `22%`, `22/122`, УСН `5%`/`7%`): хранение рациональной пары `(vat_rate_num, vat_rate_den)` на `shipment_tax_date`. Арифметика на `Brick\Math\BigDecimal` (`RoundingMode::HalfUp`, тождество `net + vat == gross`). Синхронизация со сделкой через `CommercialQuoteSyncedEvent` → `sales.deal_quote_snapshots`. Выпуск документа → `CommercialDocumentPostedEvent` для вертикалей. |
| **6** | `modules/verticals` | **Verticals** | `Construction`, `Hospitality`, `Accounting` | Подключение строго сверху через `VerticalHost`. |

*Идемпотентность и OCC в Core SDK (#14):* мутации требуют `If-Match: "v<int>"` / `expected_version` → `UPDATE ... SET version = version + 1 WHERE id = $1 AND version = $2` (`0` строк → `409 version_conflict`); ключи идемпотентности через PG 19 `INSERT INTO sys.idempotency_keys ... ON CONFLICT (account_scope, idempotency_key) DO SELECT FOR UPDATE RETURNING *, (old.idempotency_key IS NULL) AS is_new`.

### 1.2. Полный каталог 105 MCP-инструментов `apps/crm` (#14)

Единая проекция `OperationDefinition` (`OperationSDK`). Контракт `contracts/crm/mcp-tools.json` генерируется в CI. Правила `McpExecutionMiddleware`: `clamp($limit, 1, 50)`, потолок `structuredContent` = `16 КБ`, обрезка строк > `500` симв. (`truncated: true`), раскрытие скрытых ключей в `_fls_masked_fields`, маркировка внешних строк в `_untrusted_external_fields`, `dry_run` перед `merge`/`evolve`/`reconcile`. Серверный HITL-барьер на всех **27** HITL-инструментах: `elicitation/create` (`mode: "form"`) или предпросмотр с `requires_human_confirmation: true` + одноразовый Ed25519 `ConfirmationTicket` (либо `mode: "url"`).

Баланс: **47 Read + 31 Mutate + 27 HITL = 105 инструментов** (11 пространств имён):

1. **`org.*` (9: 4R / 2M / 3H)**
   - Read (4): `org.get_tree`, `org.list_departments`, `org.get_employee_profile`, `org.search_members`
   - Mutate (2): `org.create_department`, `org.update_department`
   - HITL (3): `org.assign_member`, `org.transfer_member`, `org.reconcile_seats`
2. **`access.*` (8: 4R / 1M / 3H)**
   - Read (4): `access.get_active_context`, `access.list_roles`, `access.explain_permission`, `access.get_fls_mask`
   - Mutate (1): `access.switch_active_role` (`idempotentHint: true`)
   - HITL (3): `access.grant_entity_share`, `access.revoke_entity_share`, `access.upsert_role_policy`
3. **`settings.*` (5: 3R / 0M / 2H)**
   - Read (3): `settings.list_definitions`, `settings.resolve_effective`, `settings.explain_cascade`
   - Mutate (0): —
   - HITL (2): `settings.set_override`, `settings.reset_override` (`destructiveHint: true`)
4. **`views.*` (6: 3R / 2M / 1H)**
   - Read (3): `views.list_saved_views`, `views.get_saved_view`, `views.execute_saved_view`
   - Mutate (2): `views.create_saved_view`, `views.update_saved_view`
   - HITL (1): `views.delete_saved_view` (`destructiveHint: true`)
5. **`sales.*` (22: 9R / 9M / 4H)**
   - Read (9): `sales.get_entity_card`, `sales.search_counterparties`, `sales.search_requests`, `sales.search_leads`, `sales.search_deals`, `sales.list_pipelines`, `sales.list_timeline`, `sales.find_duplicates`, `sales.get_pipeline_analytics`
   - Mutate (9): `sales.create_request`, `sales.qualify_request`, `sales.create_lead`, `sales.upsert_company`, `sales.upsert_contact`, `sales.create_deal`, `sales.update_deal`, `sales.log_activity`, `sales.link_entities`
   - HITL (4): `sales.convert_lead`, `sales.move_deal_stage`, `sales.record_marketing_consent`, `sales.merge_entities` (`destructiveHint: true`, `dry_run`)
6. **`tasks.*` (14: 5R / 8M / 1H)**
   - Read (5): `tasks.search_tasks`, `tasks.get_task_card`, `tasks.list_projects`, `tasks.get_dependency_graph`, `tasks.get_member_kpi`
   - Mutate (8): `tasks.create_task`, `tasks.update_task`, `tasks.transition_task_status`, `tasks.manage_checklist`, `tasks.link_dependency`, `tasks.instantiate_template`, `tasks.configure_recurrence`, `tasks.log_time_entry`
   - HITL (1): `tasks.delete_task` (`destructiveHint: true`)
7. **`workflows.*` (7: 3R / 1M / 3H)**
   - Read (3): `workflows.list_definitions`, `workflows.get_execution_status`, `workflows.list_pending_approvals`
   - Mutate (1): `workflows.start_workflow`
   - HITL (3): `workflows.submit_approval_decision`, `workflows.configure_ooo_delegation`, `workflows.cancel_execution` (`destructiveHint: true`)
8. **`sp.*` (9: 4R / 2M / 3H)**
   - Read (4): `sp.list_types`, `sp.describe_type`, `sp.search_records`, `sp.get_record_card`
   - Mutate (2): `sp.create_record`, `sp.update_record`
   - HITL (3): `sp.move_stage`, `sp.delete_record` (`destructiveHint: true`), `sp.evolve_schema` (`dry_run`)
9. **`calendar.*` (7: 3R / 3M / 1H)**
   - Read (3): `calendar.list_events`, `calendar.find_free_slots`, `calendar.list_resources`
   - Mutate (3): `calendar.schedule_event` (`openWorldHint: true` при внешних приглашениях), `calendar.reschedule_event`, `calendar.book_resource`
   - HITL (1): `calendar.cancel_event` (`destructiveHint: true`)
10. **`attendance.*` (8: 4R / 1M / 3H)**
    - Read (4): `attendance.get_production_calendar`, `attendance.list_work_schedules`, `attendance.get_employee_timesheet`, `attendance.preview_t13_summary`
    - Mutate (1): `attendance.request_absence`
    - HITL (3): `attendance.assign_work_schedule`, `attendance.record_day_override`, `attendance.lock_and_export_t13`
11. **`commerce.*` (10: 5R / 2M / 3H)**
    - Read (5): `commerce.search_catalog`, `commerce.resolve_price`, `commerce.check_stock`, `commerce.get_quote`, `commerce.list_orders`
    - Mutate (2): `commerce.create_quote_from_deal`, `commerce.sync_deal_items`
    - HITL (3): `commerce.issue_order_from_quote`, `commerce.generate_invoice_pdf`, `commerce.manage_subscription`

---

## 2. Платформенный слой Ядра (`apps/crm`, схема `core`) и Drive (#19)

### 2.1. ProjectSpaces (`core.projects` + Principal-Group URN O(1) ACL)
- **Таблицы (`ENABLE` + `FORCE RLS`):** `core.projects` (`kind`: `project|workgroup|scrum|extranet`; `visibility`: `private|internal_company|public_portal`; `status`: `active|on_hold|completed|archived|legal_hold`; `features`, `scrum_config`, `custom_fields` JSONB; детерминированные `drive_id`, `chat_space_id`, `feed_group_id`; `provisioning_state`: `provisioning|ready|degraded`; `acl_epoch bigint`), `core.project_members` (`project_role`: `project_owner|project_moderator|project_member|external_guest`; `guest_scope`: `project_wide|assigned_or_followed_only`; `required_app_seat`), `core.project_department_bindings` (`dept_path ltree`, `include_subdepartments`), `core.project_entity_links` (`expose_summary_to_guests` default `false`), `core.outbox_events`.
- **Провижининг и синхронизация прав O(1):**
  - При создании проекта `apps/crm` детерминированно вычисляет `UUIDv5` для `drive_id`, `chat_space_id`, `feed_group_id`, коммитит `core.projects` (`provisioning_state='provisioning'`, `acl_epoch=1`) и `core.outbox_events` + адресный `NOTIFY core_outbox`.
  - Воркер параллельно вызывает идемпотентные Wire-операции `files.drives.ensure_entity_drive`, `messenger.spaces.ensure_project_space`, `feed.groups.ensure_project_group`.
  - Вместо поимённого размножения ACL на 50k файлов на ресурсах один раз выдаются права 4 неизменяемым групповым URN: `urn:flex:project:{project_id}:owner|moderator|member|guest`.
  - При изменении состава/отделов CRM обновляет только таблицу членства, инкрементирует `acl_epoch` и шлёт компактную дельту через Outbox в Redis-шину `acl:principal:sync` и локальную реплику `files.acl_principal_memberships`. Несовпадение `acl_epoch` за `< 200 мс` разрывает WebSocket-сессии Hocuspocus / Univer / Chatom.
  - Формула прав: `EffectiveAccess = ProjectRoleGrant ∩ ActiveRolePolicy ∩ AppSeatEntitlement`.
  - RLS-функции (`core.current_user_id()`, `core.current_company_id()`, `core.current_user_is_guest()`, `core.has_project_access()`, `core.is_project_admin()`) вызываются через скалярные подзапросы `(SELECT ...)` для `InitPlan`; `is_project_admin` блокирует изменения при `status = 'legal_hold'`.

### 2.2. BoardEngine (LexoRank Base-62 + `core.board_card_positions`)
- **Таблицы:** `core.saved_views` (`view_type`: `board|list|gantt|calendar|scrum_backlog`, `creator_timezone`, `filter_ast`, `sort_spec`, `display_fields`), `core.boards` (`column_mode`: `stage_backed|board_custom|personal_plan`), `core.board_columns` (`rank_key text COLLATE "C"`, `wip_limit_soft/hard`, `is_default_unplanned`, `is_terminal_done`, `auto_mutations`), `core.board_card_positions` (`PK (board_id, entity_type, entity_id)`, индекс `(board_id, column_id, rank_key COLLATE "C" ASC, entity_id ASC)`, `autovacuum_parallel_workers = 2`), `core.entity_dependencies` (`dep_type`: `FS|SS|FF|SF`, `lag_work_minutes`, защита от циклов).
- **Три режима `BoardColumnResolver`:**
  1. `stage_backed` — колонки привязаны к стадиям (`sales.deal`, `sales.lead`, `sp.<slug>`, сквозной Канбан `tasks.task`), перенос в одной TX выполняет смену стадии с проверкой `StageGateValidator` и прав AzGuard.
  2. `board_custom` — проектные Kanban/Scrum-доски с произвольными колонками, WIP-лимитами, `sprint_id`, swimlanes (`sub_group_by_field`), `auto_mutations` (вкл. DoD-чеклисты).
  3. `personal_plan` — личный «Мой план» (`owner_user_id`, `project_id IS NULL`), виртуально отображающий через `COALESCE` неназначенные в проекции задачи в «Не спланированы» (`is_default_unplanned = true`); перемещения меняют только личную строку `board_card_positions` и генерируют 0 уведомлений.
- **Ранжирование (`FractionalRankAllocator`):** переменный ASCII Base-62 (`0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz`) с **обязательной локалью `COLLATE "C"`** (`'9' < 'A' < 'Z' < 'a' < 'z'`). Без `UNIQUE (column_id, rank_key)`: при конкурентном сбросе добавляется 2-байтный случайный jitter + детерминированный tie-breaker `entity_id ASC`. При длине ключа `> 64` байт запускается фоновая локальная перебалансировка окна `W ≤ 512` (`rebalanceWindow`, `FOR UPDATE SKIP LOCKED`), сжимающая ключи до `≤ 5` байт.
- **FLS-агрегаты колонок:** если у роли нет `read` на поле, возвращается `redacted = true`; при контекстном FLS считается `SUM(CASE WHEN <fls_row_predicate> THEN amount_minor ELSE 0 END)` + `masked_rows_count`, и при `masked_rows_count > 0` и `prevent_agg_inference = true` числовой итог скрывается, предотвращая атаку разности при перетаскивании.

### 2.3. ConstructorSDK (`CustomFieldRegistry` leakproof под `FORCE RLS`, `CardLayout`, `Blueprints`)
- **Почему нельзя фильтровать JSONB напрямую под RLS:** в PG 19 приведения типов из JSONB (`::bigint`, `::timestamptz`) не имеют `proleakproof = true` → планировщик под `FORCE RLS` запрещает pushdown в индекс и сваливается в `Seq Scan`, а GIN на весь документ не умеет `ORDER BY`/диапазоны и замедляет запись на 30–50%.
- **Решение (0 runtime DDL):** источник чтения — `custom_fields jsonb` на строке сущности; для поиска/сортировки/диапазонов синхронно ведётся типизированная sidecar-проекция `core.custom_field_index_entries` (`val_text COLLATE "C"`, `val_num bigint`, `currency_code char(3)`, `val_ts`, `val_range tstzrange`, `val_uuid`, `val_bool`, `autovacuum_parallel_workers = 4`) с частичными B-tree/GiST индексами и леакпруф-операторами, плюс `core.custom_field_entity_refs` для обратного поиска полиморфных связей.
- **Метаданные и типы:** `core.custom_field_definitions` (`17` типов: `text`, `long_text`, `integer`, `decimal_scaled` scale 0..6, `money` `MoneyAmount`, `boolean`, `date`, `datetime`, `date_range`, `enum_single`, `enum_multi`, `dictionary_ref` [обязателен при > 200 элементов], `user_ref`, `department_ref`, `entity_ref`, `vaulter_file` [ссылка, без копий], `formula` [AST без циклов]), `core.custom_field_options`, `core.custom_field_fls_policies` (4-контурный FLS + `STAGE_GATE_FLS_CONFLICT` проверка при сохранении), `core.card_layouts` (`UNIQUE NULLS NOT DISTINCT (company_id, entity_type, pipeline_id, active_role_id)`, поля `tabs_schema`, `kanban_preview_fields`, `quick_create_fields`, `guest_safe_fields`).
- **Blueprints и календарь:** `core.blueprints` (`task_template` / `project_template`, JSON Schema `TaskTemplateBlueprint` с `roleBinding`, `dag_edges`, `recurrence_rrule`, `relativeOffset`), `core.work_calendar_exceptions` (`RU_FEDERAL` переносы, праздники, короткие дни).
- **18 MCP-инструментов Core Platform / Drive (#19):**
  - `projects.*` (5): `projects.list`, `projects.get`, `projects.create_from_template`, `projects.manage_members` [HITL], `projects.link_entity`
  - `boards.*` (5): `boards.list`, `boards.get_cards`, `boards.configure_columns` [HITL], `boards.move_card`, `boards.plan_sprint`
  - `constructors.*` (5): `constructors.list_entity_schema`, `constructors.define_custom_field` [HITL], `constructors.update_card_layout` [HITL], `constructors.create_task_template` [HITL], `constructors.instantiate_task_template`
  - `drive.*` (3): `drive.ensure_project_drive`, `drive.create_document_in_project`, `drive.generate_from_template`

### 2.4. Company Drive, Project Drive & OfficeCollab (#19)
- **4 профиля `DriveProfile`:**
  1. `CompanyDrive` (`profile = 'company'`): общий диск L2-компании; права только на `urn:flex:org:dept:{ltree}`.
  2. `PersonalDrive` (`profile = 'personal'`): личные черновики; прямой запрет ссылок из CRM/задач (`files.nodes.promote_from_personal_drive` переносит узел в `ProjectDrive`/`EntityDrive` без копирования блоба); при увольнении (`org.employee.offboarded`) → `custodian_read` руководителю и заморозка автоочистки корзины.
  3. `ProjectDrive` (`profile = 'project'`): `/Документы`, `/Таблицы`, `/Материалы задач` (авто-агрегация вложений задач), `/Внешний доступ` (экстранет-зона для `urn:flex:project:{id}:guest`). Привязанные папки CRM монтируются как виртуальный `shortcut_node`, требующий пересечения Project ACL и CRM ACL.
  4. `EntityDrive` (`profile = 'entity'`): ленивая папка конкретной сущности (`sales.deal:{uuid}`).
- **Коллаборация (Hocuspocus v4 / Univer / Typst):** `files.collab_rooms` (`node_id PK`, `room_generation`) для create-only сидинга (`INSERT ... ON CONFLICT DO NOTHING`); в `onAuthenticate` валидация комнаты `/^[A-Za-z0-9_-]{24,256}$/`, сверка `acl_epoch`, при `read` или `LegalHold` → `readOnly = true` и запрет компакции/удаления версий. Univer: `unitId` + `univerAPI.getCollaboration().loadSheetAsync(unitId)`. Typst: `--root` + `--input payload=...` с предварительным `FieldRedactor`.

---

## 3. Полировка клетки `apps/files` на `HEAD 276c957` (#15)

### 3.1. Зачистка периметра, Control-Plane vs Data-Plane и S04
- **Устраняемые дефекты P0/P1:** удаление открытого дубля `FilesVaultRoutes.php` (без `'api'`/`'auth'`); восстановление PSR-4 в `apps/files/composer.json` (`optimize-autoloader`, `classmap-authoritative`, `dont-discover: ["*"]`); удаление `spl_autoload_register` и 2 глобальных классов из `bootstrap/providers.php:39-144` (`FilesSheetsScopeServiceProvider` → `SpreadsheetsScopeServiceProvider`, `FilesSheetsTariffCommand` → `SyncSpreadsheetsTariffCommand`); исправление PSR-4 в `FlexCrmNodeDeletionGuard.php:5` и `FlexCrmSubjectEnumerator.php:5` (`FlexCrm\Modules\DocumentVault\...`); перенос 21 файла уровня `Presentation` из `Infrastructure/` в `Presentation/`; замена 4 разрозненных рендереров ошибок на единый `FilesDomainProblemMapper` (RFC 9457 `application/problem+json`); удаление `protected $connection = 'pgsql';` из всех 7 миграций для работы `LaravelTenantMigrationExecutor` с БД `acc_<hex>`; закрытие пробела `FOR UPDATE`/`FOR DELETE` RLS на `doc_templates`, `doc_template_versions`, `doc_render_jobs`; замена `'comms'` на `['messenger', 'feed', ...]` в `CommitRenderedRevision` и `NodeBatchWireController`.
- **Control-Plane (`OperationSDK`) vs Data-Plane (`ZeroTxStream`):** все JSON-команды (REST, 13 Wire, 23 MCP) идут через единый `OperationSDK` и стек `['api', 'auth:flexcrm', EnsureScopeContext::class, EnforceAppSeat::class, IdleTxGuard::class]`. Бинарный стриминг TUS `1.0.0` (`HEAD`/`PATCH`, `VerifyTusUploadTokenMiddleware`) и скачивание (`NodeStreamDownloadController`) изолированы в `ZeroTxStream`: короткий `SELECT`/`INSERT` метаданных (`<= 2–3 мс`) → `IdleTxGuard::assertZeroTransactions()` (`DB::transactionLevel() === 0`, возврат коннекта в PgBouncer) → однопроходный конвейер чанками `4 MiB`: `SHA-256` + `ClamAV 1.5.5` (`zINSTREAM\0`) + `SegmentedSecretStreamCipher` (XChaCha20-Poly1305) → S3 `If-None-Match: "*"` (0 открытого текста в S3/на диске) → атомарный `UPDATE` метаданных (`<= 3 мс`).
- **Docker и `RendererSandbox` (`bwrap` + cgroup v2):** удаление apt-дубля LibreOffice в `docker/app.Dockerfile:289-318`, скачивание Typst `0.13.1` и LibreOffice `26.2.7` с `downloadarchive.documentfoundation.org` со строгим `sha256sum --check --strict`. Песочница `env -i bwrap --unshare-all --new-session --die-with-parent` под слайсом `/sys/fs/cgroup/flexcrm_render.slice` (`6 144 MiB`, `memory.swap.max = 0`): пул Typst — `8 × 256 MiB` (`pids.max=32`, timeout `10s`, PDF/A-2b `--pdf-standard a-2b`), пул LibreOffice — `4 × 768 MiB` (`pids.max=64`, timeout `45s`, `-env:UserInstallation=file:///tmp/lo_profile_${SLOT_ID}`, батчи до 4 `.docx`, > 16 задач → `202 Accepted` `queued_async`); пик `5 120 MiB`.
- **Spreadsheets & OfficeCollab:** `GuardedWorkbookRuntime` (тип `t = 4` Force text без права на формулы; нейтрализация CSV-инъекций CWE-1236); `OfficeCollab` `strict_profile = true` (браузерный `clientID` ∈ `[0..2^32-1]` привязан к сокету, серверный одноразовый `clientID` из `(1 << 33) + redis_monotonic_seq`, внеполосные предложения в `v_document_suggestions` на `Y.encodeRelativePosition` без мутации `Y.Doc` до акцепта).

### 3.2. Все 13 Wire-операций `contracts/files/wire-operations.json` (#15)

| № | Wire Operation ID | Статус (`276c957`) | Разрешённые `caller_service` | Идемпотентность (RFC 8785 JCS) | Авторизация и S04 | Коды ошибок RFC 9457 (`urn:flexcrm:problem:files:*`) |
|---:|---|---|---|---|---|---|
| 1 | `files.nodes.get_meta_batch` | Есть (фикс `'comms'`) | `messenger`, `feed`, `crm`, `ai`, `search`, `audit`, `verticals` | Read-only | `FlexCrmDrivePermissionGuard::filterReadable()` + RLS; 1 Read (`<= 5мс`), 0 S3 I/O | `invalid_batch_size` (400), `tenant_mismatch` (403) |
| 2 | `files.nodes.detach_pointers` | Есть (фикс `'comms'`) | `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, owner_cell, owner_entity_id, pointer_ids)`, 24ч | `owner_cell === caller_service` + `LegalHold`; 1 PG TX (`<= 5мс`), S3 GC async | `blocked_by_legal_hold` (423), `caller_cell_forbidden` (403) |
| 3 | `files.nodes.copy_to_entity_drive` | Есть (фикс `'comms'`) | `messenger`, `feed`, `crm`, `ai`, `templates` | JCS `(account_id, source_node_id, target_entity, target_folder)`, 24ч | Read source + `files.nodes.create` target; 1 PG TX (CoW `blob_id`, 0 S3 копий) | `source_not_found` (404), `quota_exceeded` (507), `access_denied` (403) |
| 4 | `files.revisions.commit_rendered` | Есть (фикс `'comms'`) | `templates`, `messenger`, `feed`, `crm`, `verticals` | JCS `(account_id, render_job_id, target_node_id)`, 24ч | `ApprovedCommandContextResolver` + `LegalHold`; 1 PG TX (`<= 6мс`) | `blocked_by_legal_hold` (423), `blob_not_clean` (422), `occ_conflict` (409) |
| 5 | `files.drives.ensure_entity_drive` | Отсутствует (P0) | `core`, `crm`, `messenger`, `feed`, `templates`, `verticals` | `ON CONFLICT` + JCS, 24ч | Read/Write в `entity_acl_mirrors`; опц. pull `acl_seq` до TX → 1 PG TX (`<= 8мс`) | `unknown_drive_profile` (422), `entity_archived` (409), `access_denied` (403) |
| 6 | `files.uploads.create_session` | Отсутствует (P0) | `messenger`, `feed`, `crm`, `ai`, `verticals` | JCS `(account_id, caller_service, client_upload_key, byte_size, sha256)`, 2ч | Делегированная загрузка + квота + `AppSeat`; 1 PG TX (`<= 4мс`), 0 S3/ClamAV I/O | `quota_exceeded` (507), `mime_not_allowed` (415), `payload_too_large` (413) |
| 7 | `files.blobs.bind_pointer` | Отсутствует (P0) | `messenger`, `feed`, `crm`, `templates`, `verticals` | JCS `(account_id, caller_service, owner_entity_id, blob_id)`, 24ч | `blob.account_id === ScopeContext.accountId`, `owner_cell`, `scan_status=clean`, `sha256`; 1 PG TX (`<= 4мс`) | `blob_scan_pending` (425), `blob_infected` (422), `sha256_mismatch` (422), `blob_not_found` (404) |
| 8 | `files.legal_hold.place` | Отсутствует (P0) | `compliance`, `accounting`, `legal`, `crm`, `core` | JCS `(account_id, scope_type, scope_id, hold_category, external_ref)`, 7д | `files.legal_hold.place` + `AppSeat`; 1 PG TX (`<= 6мс`) + Outbox `placed.v1` | `insufficient_capability` (403), `invalid_retention_period` (422), `target_already_erased` (410) |
| 9 | `files.legal_hold.evaluate_batch` | Отсутствует (P0) | `compliance`, `core`, `crm`, `messenger`, `accounting` | Read-only (до 500 целей) | Системный скоуп или `files.legal_hold.read`; 1 Read CTE (`<= 8мс`) | `batch_limit_exceeded` (400), `tenant_mismatch` (403) |
| 10 | `files.documents.get_read_snapshot` | Отсутствует (P0) | `ai`, `search`, `crm` | Read-only (AEAD `read_token`, TTL 900с) | `documents.read` + FLS + 4-Vector Fence; RPC в `vaulter-collab-hub` вне write TX | `document_not_found` (404), `access_denied` (403), `cursor_out_of_range` (416) |
| 11 | `files.documents.apply_proposal` | Отсутствует (P0) | `ai` | JCS `(account_id, node_id, proposal_id)`, 24ч | `ApprovedCommandContextResolver` (+ HITL для `commit`); hub вне TX → PG `v_document_suggestions` | `read_token_expired` (401), `occ_revision_conflict` (409), `anchor_text_drifted` (409), `blocked_by_legal_hold` (423) |
| 12 | `files.nodes.request_erasure` | Отсутствует (P0) | `compliance`, `core` | JCS `(account_id, orchestrator_run_id, subject_person_id)`, 30д | `compliance` + `compliance.erasure.execute`; Фаза 1 TX (DEK shred + Hold), Фаза 2 S3 Purge | `invalid_subject_scope` (422), `erasure_already_in_progress` (409) |
| 13 | `files.nodes.get_erasure_status` | Отсутствует (P0) | `compliance`, `audit` | Read-only | `compliance.erasure.read`; 1 Read Query (`<= 3мс`) | `erasure_job_not_found` (404) |

#### Точные JSON-схемы (2020-12) 9 новых Wire-операций (`contracts/files/wire-operations.json`)

```json
{
  "files.drives.ensure_entity_drive": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 86400 },
    "allowed_callers": ["core", "crm", "messenger", "feed", "templates", "verticals"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["entity_type", "entity_id"],
      "properties": {
        "entity_type": { "type": "string", "pattern": "^[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*)+$" },
        "entity_id": { "type": "string", "format": "uuid" },
        "drive_profile_code": { "type": ["string", "null"], "maxLength": 64 },
        "entity_display_name": { "type": "string", "maxLength": 255 },
        "expected_acl_seq": { "type": ["integer", "null"], "minimum": 0 }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["drive_id", "root_folder_id", "subfolders", "acl_seq", "created_now"],
      "properties": {
        "drive_id": { "type": "string", "format": "uuid" },
        "root_folder_id": { "type": "string", "format": "uuid" },
        "subfolders": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["slot_key", "name", "folder_id"],
            "properties": {
              "slot_key": { "type": "string" },
              "name": { "type": "string" },
              "folder_id": { "type": "string", "format": "uuid" }
            }
          }
        },
        "acl_seq": { "type": "integer" },
        "created_now": { "type": "boolean" }
      }
    }
  },
  "files.uploads.create_session": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 7200 },
    "allowed_callers": ["messenger", "feed", "crm", "ai", "verticals"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["client_upload_key", "file_name", "mime_type", "byte_size", "expected_sha256"],
      "properties": {
        "client_upload_key": { "type": "string", "minLength": 8, "maxLength": 128 },
        "file_name": { "type": "string", "minLength": 1, "maxLength": 255 },
        "mime_type": { "type": "string", "maxLength": 127 },
        "byte_size": { "type": "integer", "minimum": 1, "maximum": 5368709120 },
        "expected_sha256": { "type": "string", "pattern": "^[a-f0-9]{64}$" },
        "target_folder_id": { "type": ["string", "null"], "format": "uuid" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["upload_session_id", "blob_id", "protocol", "tus_endpoint", "upload_token", "chunk_size_bytes", "expires_at"],
      "properties": {
        "upload_session_id": { "type": "string", "format": "uuid" },
        "blob_id": { "type": "string", "format": "uuid" },
        "protocol": { "type": "string", "enum": ["tus-1.0.0"] },
        "tus_endpoint": { "type": "string", "format": "uri" },
        "upload_token": { "type": "string" },
        "chunk_size_bytes": { "type": "integer", "const": 4194304 },
        "expires_at": { "type": "string", "format": "date-time" }
      }
    }
  },
  "files.blobs.bind_pointer": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 86400 },
    "allowed_callers": ["messenger", "feed", "crm", "templates", "verticals"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["upload_session_id", "blob_id", "expected_sha256", "owner_entity_type", "owner_entity_id"],
      "properties": {
        "upload_session_id": { "type": "string", "format": "uuid" },
        "blob_id": { "type": "string", "format": "uuid" },
        "expected_sha256": { "type": "string", "pattern": "^[a-f0-9]{64}$" },
        "owner_entity_type": { "type": "string", "maxLength": 64 },
        "owner_entity_id": { "type": "string", "format": "uuid" },
        "subject_person_ids": { "type": "array", "items": { "type": "string", "format": "uuid" }, "maxItems": 50 }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["pointer_id", "blob_id", "sha256_plain", "byte_size", "mime_type", "scan_status", "bound_at"],
      "properties": {
        "pointer_id": { "type": "string", "format": "uuid" },
        "blob_id": { "type": "string", "format": "uuid" },
        "sha256_plain": { "type": "string" },
        "byte_size": { "type": "integer" },
        "mime_type": { "type": "string" },
        "scan_status": { "type": "string", "const": "clean" },
        "bound_at": { "type": "string", "format": "date-time" }
      }
    }
  },
  "files.legal_hold.place": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 604800 },
    "allowed_callers": ["compliance", "accounting", "legal", "crm", "core"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["scope_type", "scope_id", "hold_category", "legal_basis_code", "reason"],
      "properties": {
        "scope_type": { "type": "string", "enum": ["node", "folder_subtree", "entity_drive"] },
        "scope_id": { "type": "string", "format": "uuid" },
        "hold_category": { "type": "string", "enum": ["402fz_accounting_primary", "litigation", "tax_audit", "regulatory_investigation"] },
        "legal_basis_code": { "type": "string", "examples": ["402-FZ-ART-29-5Y", "ROSARKHIV-236-ART-439-10Y", "ARBITR-CASE"] },
        "reason": { "type": "string", "minLength": 15, "maxLength": 2000 },
        "external_reference": { "type": ["string", "null"], "maxLength": 128 },
        "retain_until": { "type": ["string", "null"], "format": "date-time" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["hold_id", "status", "placed_at", "retain_until"],
      "properties": {
        "hold_id": { "type": "string", "format": "uuid" },
        "status": { "type": "string", "const": "active" },
        "placed_at": { "type": "string", "format": "date-time" },
        "retain_until": { "type": ["string", "null"], "format": "date-time" }
      }
    }
  },
  "files.legal_hold.evaluate_batch": {
    "idempotency": { "mode": "none_readonly" },
    "allowed_callers": ["compliance", "core", "crm", "messenger", "accounting"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["targets"],
      "properties": {
        "targets": {
          "type": "array",
          "minItems": 1,
          "maxItems": 500,
          "items": {
            "type": "object",
            "required": ["target_type", "target_id"],
            "properties": {
              "target_type": { "type": "string", "enum": ["node", "blob_pointer", "entity_drive"] },
              "target_id": { "type": "string", "format": "uuid" }
            }
          }
        }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["results"],
      "properties": {
        "results": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["target_type", "target_id", "is_blocked", "active_holds"],
            "properties": {
              "target_type": { "type": "string" },
              "target_id": { "type": "string", "format": "uuid" },
              "is_blocked": { "type": "boolean" },
              "active_holds": {
                "type": "array",
                "items": {
                  "type": "object",
                  "required": ["hold_id", "hold_category", "legal_basis_code", "retain_until"],
                  "properties": {
                    "hold_id": { "type": "string", "format": "uuid" },
                    "hold_category": { "type": "string" },
                    "legal_basis_code": { "type": "string" },
                    "retain_until": { "type": ["string", "null"], "format": "date-time" }
                  }
                }
              }
            }
          }
        }
      }
    }
  },
  "files.documents.get_read_snapshot": {
    "idempotency": { "mode": "none_readonly" },
    "allowed_callers": ["ai", "search", "crm"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["node_id"],
      "properties": {
        "node_id": { "type": "string", "format": "uuid" },
        "block_cursor": { "type": ["string", "null"] },
        "max_blocks": { "type": "integer", "minimum": 1, "maximum": 200, "default": 50 },
        "max_token_budget": { "type": "integer", "minimum": 256, "maximum": 12000, "default": 4000 }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["node_id", "revision_id", "read_token", "read_token_expires_at", "blocks", "has_more"],
      "properties": {
        "node_id": { "type": "string", "format": "uuid" },
        "revision_id": { "type": "integer", "minimum": 1 },
        "read_token": { "type": "string" },
        "read_token_expires_at": { "type": "string", "format": "date-time" },
        "blocks": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["block_id", "block_type", "text", "yjs_anchor_start", "yjs_anchor_end"],
            "properties": {
              "block_id": { "type": "string" },
              "block_type": { "type": "string" },
              "text": { "type": "string" },
              "yjs_anchor_start": { "type": "string" },
              "yjs_anchor_end": { "type": "string" }
            }
          }
        },
        "next_block_cursor": { "type": ["string", "null"] },
        "has_more": { "type": "boolean" }
      }
    }
  },
  "files.documents.apply_proposal": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 86400 },
    "allowed_callers": ["ai"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["node_id", "proposal_id", "read_token", "base_revision_id", "apply_mode", "operations"],
      "properties": {
        "node_id": { "type": "string", "format": "uuid" },
        "proposal_id": { "type": "string", "format": "uuid" },
        "read_token": { "type": "string", "minLength": 32 },
        "base_revision_id": { "type": "integer", "minimum": 1 },
        "apply_mode": { "type": "string", "enum": ["suggestion", "commit"] },
        "approval_ticket": { "type": ["string", "null"] },
        "rationale": { "type": "string", "maxLength": 1000 },
        "operations": {
          "type": "array",
          "minItems": 1,
          "maxItems": 50,
          "items": {
            "type": "object",
            "required": ["op", "target_block_id", "quoted_text", "replacement_markdown"],
            "properties": {
              "op": { "type": "string", "enum": ["replace_span", "insert_after_block", "delete_span"] },
              "target_block_id": { "type": "string" },
              "quoted_text": { "type": "string" },
              "replacement_markdown": { "type": "string" }
            }
          }
        }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["proposal_id", "applied_mode", "result_revision_id", "suggestion_ids"],
      "properties": {
        "proposal_id": { "type": "string", "format": "uuid" },
        "applied_mode": { "type": "string", "enum": ["suggestion", "commit"] },
        "result_revision_id": { "type": "integer" },
        "suggestion_ids": { "type": "array", "items": { "type": "string", "format": "uuid" } }
      }
    }
  },
  "files.nodes.request_erasure": {
    "idempotency": { "mode": "jcs_payload_hash", "ttl_seconds": 2592000 },
    "allowed_callers": ["compliance", "core"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["orchestrator_run_id", "legal_basis", "statutory_deadline_at"],
      "properties": {
        "orchestrator_run_id": { "type": "string", "format": "uuid" },
        "subject_person_id": { "type": ["string", "null"], "format": "uuid" },
        "explicit_node_ids": { "type": "array", "items": { "type": "string", "format": "uuid" }, "maxItems": 5000 },
        "legal_basis": { "type": "string", "enum": ["152fz_art21_p3_unlawful", "152fz_art21_p4_purpose_met", "152fz_art21_p5_consent_revoked", "152fz_art21_p5_1_subject_demand"] },
        "statutory_deadline_at": { "type": "string", "format": "date-time" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["erasure_job_id", "state", "total_matched_items", "shredded_immediately_count", "blocked_by_legal_hold_count", "pitr_safe_after"],
      "properties": {
        "erasure_job_id": { "type": "string", "format": "uuid" },
        "state": { "type": "string", "enum": ["nothing_matched", "awaiting_pitr_horizon", "blocked_by_legal_hold", "partially_blocked_awaiting_pitr"] },
        "total_matched_items": { "type": "integer" },
        "shredded_immediately_count": { "type": "integer" },
        "blocked_by_legal_hold_count": { "type": "integer" },
        "pitr_safe_after": { "type": ["string", "null"], "format": "date-time" }
      }
    }
  },
  "files.nodes.get_erasure_status": {
    "idempotency": { "mode": "none_readonly" },
    "allowed_callers": ["compliance", "audit"],
    "input_schema": {
      "type": "object",
      "additionalProperties": false,
      "required": ["erasure_job_id"],
      "properties": {
        "erasure_job_id": { "type": "string", "format": "uuid" }
      }
    },
    "output_schema": {
      "type": "object",
      "required": ["erasure_job_id", "orchestrator_run_id", "state", "counts", "blocked_items", "rkn_order_179_evidence"],
      "properties": {
        "erasure_job_id": { "type": "string", "format": "uuid" },
        "orchestrator_run_id": { "type": "string", "format": "uuid" },
        "state": { "type": "string", "enum": ["nothing_matched", "awaiting_pitr_horizon", "s3_purging", "completed", "blocked_by_legal_hold", "partially_completed_blocked_by_hold", "failed_retryable"] },
        "counts": {
          "type": "object",
          "required": ["total", "dek_shredded", "s3_purged", "blocked_by_hold"],
          "properties": {
            "total": { "type": "integer" },
            "dek_shredded": { "type": "integer" },
            "s3_purged": { "type": "integer" },
            "blocked_by_hold": { "type": "integer" }
          }
        },
        "blocked_items": {
          "type": "array",
          "items": {
            "type": "object",
            "required": ["node_id", "hold_ids", "earliest_retain_until"],
            "properties": {
              "node_id": { "type": "string", "format": "uuid" },
              "hold_ids": { "type": "array", "items": { "type": "string", "format": "uuid" } },
              "earliest_retain_until": { "type": ["string", "null"], "format": "date-time" }
            }
          }
        },
        "rkn_order_179_evidence": {
          "type": ["object", "null"],
          "properties": {
            "ispdn_log_extract_id": { "type": "string", "format": "uuid" },
            "destruction_act_node_id": { "type": ["string", "null"], "format": "uuid" },
            "completed_at": { "type": "string", "format": "date-time" }
          }
        }
      }
    }
  }
}
```

### 3.3. 152-ФЗ vs 402-ФЗ: крипто-шреддинг DEK + Legal Hold + PITR (#15)
- **Коллизия законов:** ст. 21 152-ФЗ требует уничтожения ПДн за `10` раб. дней (ч. 3, ч. 5.1) / `30` дней (ч. 4, 5), тогда как ст. 29 402-ФЗ и Приказ Росархива № 236 требуют хранить первичку (`КС-2`, `КС-3`, `УПД`, `Т-13`, договоры) `>= 5` лет (залога — `10` лет). По ч. 6 ст. 21 152-ФЗ при невозможности уничтожения ПДн подлежат **блокированию**.
- **Двухфазная машина состояний (`files.legal_holds` + `files.erasure_jobs` / `files.erasure_job_items`):**
  - `PgLegalHoldRepository::evaluateBatch()` делит объекты субъекта из `FlexCrmSubjectEnumerator` и `files.blob_pointers` (GIN по `subject_person_ids`).
  - **Удерживаемые объекты (`402-ФЗ`):** получают статус `blocked_by_legal_hold` (скрываются из поиска/ИИ, ключи сохраняются). После истечения `retain_until` или `ReleaseLegalHoldAction` (SoD: `released_by_user_id <> placed_by_user_id` на уровне `CHECK`, `release_reason >= 20` симв., `dual_control_approver_id`, `FOR DELETE` политика запрещена) событие `files.legal_hold.released.v1` автоматически переводит элемент обратно в `PendingEval`.
  - **Неудерживаемые объекты:**
    - *Фаза 1 (`<= 10 мс` в PG TX):* немедленный крипто-шреддинг (`dek_wrapped = NULL`, очистка ПДн в метаданных, фиксация `dek_shred_lsn PG_LSN`) → статус `awaiting_pitr_horizon`. NIST SP 800-88 Rev. 2 признаёт Cryptographic Erase уровнем `Purge` только при отсутствии ранее записанного plaintext (обеспечено TUS+XChaCha20) и **отсутствии выживших копий DEK в бэкапах/KMS**.
    - *Фаза 2 (после `NOW() > pitr_safe_after`, барьер `S12`):* физическое `S3 DeleteObject` + верификация `HeadObject=404` (`s3_purged`) + выпуск 2 документов по Приказу РКН № 179 (срок хранения 3 года): `rkn179_log_extract_jsonb` (выгрузка ИСПДн) и `rkn179_act_node_id` (Акт об уничтожении ПДн с ЭП по 63-ФЗ).

### 3.3. Все 23 исполнимых MCP-инструмента `apps/files` (#15)

Потолок схем каталога — `4 000` токенов. Непрозрачный AEAD `read_token` с TTL `900` с. Серверный HITL-барьер через `ApprovedCommandContextResolver` на **7** `[HITL]`-операциях (`elicitation/create` или `ApprovalRequest` `awaiting_human_approval`).

| № | Имя MCP-инструмента | `OperationSDK` Handler | AzGuard Capability (`AppSeat`) | Аннотации (`RO`/`Destr`/`Idemp`) | HITL / Ключевые ограничения |
|---:|---|---|---|---|---|
| 1 | `files.search_nodes` | `DocumentVault\SearchNodesOp` | `files.nodes.read` (`core_base`) | `true`/`false`/`true` | До 50 узлов, `<= 2 500` токенов, keyset cursor |
| 2 | `files.list_folder` | `DocumentVault\ListFolderOp` | `files.nodes.read` (`core_base`) | `true`/`false`/`true` | До 100 записей, RLS + ACL фильтрация |
| 3 | `files.get_node_meta` | `DocumentVault\GetNodeMetaOp` | `files.nodes.read` (`core_base`) | `true`/`false`/`true` | Метаданные, `sha256`, активные `LegalHold` |
| 4 | `files.ensure_entity_drive` | `DocumentVault\EnsureEntityDriveOp` | Чтение/запись сущности (`core_base`) | `false`/`false`/`true` | Идемпотентно; `drive_id`, `root_folder_id`, слоты |
| 5 | `files.create_folder` | `DocumentVault\CreateFolderOp` | `files.nodes.create` (`core_base`) | `false`/`false`/`true` | Идемпотентно по `(parent_id, name)` |
| 6 | `files.move_node` | `DocumentVault\MoveNodeOp` | `files.nodes.move` (`core_base`) | `false`/`true`/`true` | **`[HITL]`**; запрет переноса между компаниями под `LegalHold` |
| 7 | `files.update_node_grant` | `DocumentVault\UpdateNodeGrantOp` | `files.acl.manage` (`core_base`) | `false`/`true`/`true` | **`[HITL]`**; локальные гранты и внешние ссылки с TTL |
| 8 | `files.place_legal_hold` | `DocumentVault\PlaceLegalHoldOp` | `files.legal_hold.place` (`compliance`) | `false`/`true`/`true` | **`[HITL]`**; категория, код НПА, причина `>= 15` симв. |
| 9 | `files.release_legal_hold` | `DocumentVault\ReleaseLegalHoldOp` | `files.legal_hold.release` (`compliance`) | `false`/`true`/`true` | **`[HITL]` + SoD** (`actor !== placed_by`), причина `>= 20` симв. |
| 10 | `office.search_content` | `OfficeCollab\SearchDocContentOp` | `files.documents.read` (`office`) | `true`/`false`/`true` | До 20 фрагментов с `block_id`, `<= 3 000` токенов |
| 11 | `office.describe_document` | `OfficeCollab\DescribeDocumentOp` | `files.documents.read` (`office`) | `true`/`false`/`true` | Заголовки, `revision_id`, счётчик suggestions |
| 12 | `office.read_document_excerpt` | `OfficeCollab\ReadDocExcerptOp` | `files.documents.read` (`office`) | `true`/`false`/`true` | **`read_token` (900с)** + `revision_id`, `<= 4 000` токенов |
| 13 | `office.propose_document_edit` | `OfficeCollab\ProposeDocEditOp` | `files.documents.suggest` (`office`) | `false`/`false`/`true` | Проверка `read_token`, запись в `v_document_suggestions` |
| 14 | `office.commit_document_proposal` | `OfficeCollab\CommitDocProposalOp` | `files.documents.write` (`office`) | `false`/`true`/`true` | **`[HITL]`**; одноразовый серверный `clientID` + `journal` |
| 15 | `office.list_comments` | `OfficeCollab\ListDocCommentsOp` | `files.documents.read` (`office`) | `true`/`false`/`true` | До 50 тредов со статусом якоря (`active`/`orphaned`) |
| 16 | `office.add_comment` | `OfficeCollab\AddDocCommentOp` | `files.documents.comment` (`office`) | `false`/`false`/`true` | `target_block_id` + `quoted_text` (`RelativePosition`) |
| 17 | `sheets.describe_workbook` | `Spreadsheets\DescribeWorkbookOp` | `files.sheets.read` (`sheets`) | `true`/`false`/`true` | Листы, размерности, защищённые диапазоны |
| 18 | `sheets.read_sheet_range` | `Spreadsheets\ReadSheetRangeOp` | `files.sheets.read` (`sheets`) | `true`/`false`/`true` | **`read_token` (900с)** + `workbook_rev`, до 500 ячеек |
| 19 | `sheets.propose_formula_or_values` | `Spreadsheets\ApplySheetProposalOp` | `files.sheets.write` (`sheets`) | `false`/`true`/`true` | **`[HITL]`**; проверка `read_token` + `GuardedWorkbookRuntime` (`:3100`) |
| 20 | `sheets.export_range_csv` | `Spreadsheets\ExportRangeCsvOp` | `files.sheets.export` (`sheets`) | `true`/`false`/`true` | До 2 000 строк; нейтрализация формул **CWE-1236** |
| 21 | `templates.list_templates` | `DocumentTemplates\ListTemplatesOp` | `files.templates.read` (`core_base`) | `true`/`false`/`true` | Системные (`КС-2`, `КС-3`, `Т-13`, `УПД`, `Счёт`) и компании |
| 22 | `templates.describe_template_variables` | `DocumentTemplates\DescribeVarsOp` | `files.templates.read` (`core_base`) | `true`/`false`/`true` | JSON Schema переменных + авто-маппинг `Core Entity Registry` |
| 23 | `templates.render_template_from_entity` | `DocumentTemplates\RenderFromEntityOp` | `files.templates.render` + Write `EntityDrive` | `false`/`false`/`true` | **`[HITL]`**; PDF/A-2b или DOCX в песочнице (`maxOutputTokens: 1024`) |

---

## 4. CONFLICTS между #14, #15 и #19

1. **Именование схем и пространство контрактов Ядра (`sys.*` + `FlexCrm\Core\Sdk\*` vs `core.*` + `FlexCrm\Core\Boards\Contracts\*` vs `FlexCrm\Kernel\Contracts\*`):**
   - **#14** размещает общие таблицы платформенного кольца в схеме **`sys`** (`sys.saved_views`, `sys.wakeups`, `sys.entity_relations`, `sys.outbox_messages`) и контракты в `FlexCrm\Core\Sdk\*`.
   - **#19** размещает те же платформенные таблицы в схеме **`core`** (`core.saved_views`, `core.wakeups`, `core.outbox_events`, `core.projects`, `core.boards`, `core.custom_field_*`), вводит собственный `FlexCrm\Core\Boards\Contracts\{EntityRef, SecurityContext}` вместо `FlexCrm\Core\Sdk\{Entity\EntityRef, Security\AccessContext}`.
   - **#15** ссылается на интерфейсы `FlexCrm\Kernel\Contracts\*` (`ScopeContext`, `WireEnvelopeContext`, `DomainProblem`, `ApprovedCommandContextResolverInterface`), отсутствующие в неймспейсах #14 и #19.

2. **Проекты и задачи: где живут `Projects`, `SavedViews`, шаблоны и `kanban_rank` (#14 vs #19):**
   - **Владение проектами:** в **#14** проекты остаются в бизнес-модуле `Tasks` (Depth 4, инструмент `tasks.list_projects`, в Сценарии 1 проект разворачивается в `Tasks`); в **#19** вынесены из `Tasks` в платформу `core.projects` с отдельным MCP-пространством `projects.*` (5 тулов).
   - **Хранение ранга Канбана:** **#14** хранит `kanban_rank TEXT COLLATE "C"` непосредственно в строках доменных таблиц (`sp.records`, `Sales`, `Tasks`); **#19** прямо отвергает хранение ранга в таблицах сущностей как несовместимое с мульти-досками и личным «Моим планом», вынося его в отдельную проекцию `core.board_card_positions`.
   - **Производственный календарь:** **#14** хранит календарь в `att.production_calendars` (модуль `Attendance`, код `'RU-FED'`, `days_map JSONB`); **#19** хранит в `core.work_calendar_exceptions` (схема `core`, код `'RU_FEDERAL'`, строчные исключения `day_kind`). Если `Tasks` (Depth 4) зависит от календаря из `Attendance` (Depth 4), возникает конфликт уровня DAG в #14.

3. **Кастомные поля и `SmartProcesses`: раздельные таблицы `sp.*` vs единый `core.custom_field_*` (#14 vs #19):**
   - **#14** держит метаданные, ключи JSONB (`field_uid` `'f_01j...'`) и индексные проекции в модуле `SmartProcesses` (`sp.fields`, `sp.records.attributes`, `sp.record_index_entries` с `val_num NUMERIC(24,6)`, `sp.record_unique_values`), разрешая при `> 100k` строк фоновый `CREATE INDEX CONCURRENTLY` (до 8 индексов).
   - **#19** переносит конструктор в `core` (`core.custom_field_definitions`, `core.custom_field_index_entries` с `val_num bigint` + `currency_code`, `val_range tstzrange`, `val_bool`, `array_ord`), использует `field_slug` (`cf_<slug>`) на колонке `custom_fields jsonb` и декларирует строгий `0 ALTER TABLE / CREATE INDEX`.
   - Различается и AST `saved_views`: в **#14** — `{"combinator": "and", "items": [...]}` (`FilterQuerySpec`); в **#19** — `{"op": "and", "rules": []}` (`filter_ast`).

4. **Перечень Wire-операций `apps/files` и модель `EntityDrive` / синхронизации ACL (#15 vs #19):**
   - **Число Wire-операций:** **#15** фиксирует замкнутый контракт из **13** операций в `contracts/files/wire-operations.json`; **#19** требует ещё **4 Wire-метода**, которых нет в списке #15 (`files.nodes.create_collab_document`, `files.nodes.create_univer_sheet`, `files.templates.render_to_folder`, `files.nodes.promote_from_personal_drive`).
   - **Сигнатура `files.drives.ensure_entity_drive`:** в **#15** принимает `(entity_type, entity_id, drive_profile_code, entity_display_name, expected_acl_seq)` и пишет в `files.entity_drives` (1 `drive_id` на сущность); в **#19** принимает `(drive_id, drive_profile, owner_entity_urn, principal_grants, seed_folders)`, пишет в `vaulter.drives`, а `EntityDrive` — один общий диск на `(company_id, entity_type)` с ленивыми корневыми папками сущностей внутри.
   - **Механизм ACL Sync:** **#15** использует `files.entity_acl_mirrors` с версионным полем `acl_seq`, подпиской на `core.entity.{created,acl_changed,transferred_company,merged,archived}.v1` и 4-векторным забором `FourVectorPermissionVersionService`; **#19** использует Principal-Group URN (`urn:flex:project:{id}:*`, `urn:flex:org:dept:*`), счётчик `acl_epoch`, Redis-канал `acl:principal:sync` и таблицу `files.acl_principal_memberships`.

5. **Пересечение и расхождение MCP-каталогов (#14 vs #19 vs #15):**
   - **#14** фиксирует **105** MCP-тулов для `apps/crm`, а **#15** — **23** MCP-тула для `apps/files` (итого `128`).
   - **#19** добавляет **18** MCP-тулов, которые **не учтены** в каталогах #14/#15 и частично с ними конфликтуют: `projects.*` (5) и `constructors.*` (5) пересекаются с `tasks.list_projects` / `tasks.instantiate_template` / `sp.evolve_schema` из #14, а 3 тула `drive.*` дублируют и расходятся по контракту с `files.*` / `office.*` / `sheets.*` / `templates.*` из #15 (`drive.ensure_project_drive` vs `files.ensure_entity_drive`; `drive.generate_from_template` с `output_format: ["pdf", "docx"]` vs `templates.render_template_from_entity` с `output_format: ["pdf_a2b", "docx"]`).
   - **Механизм HITL и лимиты контекста:** **#14** и **#19** строят HITL на MCP `elicitation/create` (`mode: "form"`), тогда как **#15** считает `elicitation/create` ненадёжным для неинтерактивных клиентов и опирается на `ApprovedCommandContextResolver` + `approval_ticket` / `ApprovalRequest` (`awaiting_human_approval`). Различаются лимиты ответа: `16 КБ` (`#14`) vs потолок `4 000` токенов на каталог и `2 500–4 000` токенов / `maxOutputTokens: 1024` (`#15`). Различаются `ToolAnnotations`: в `#15` 6 из 7 HITL-тулов имеют `destructiveHint: true`, в `#14` многие HITL-мутации (`org.assign_member`, `sales.convert_lead`, `attendance.*`) идут с `destructiveHint: false`.

6. **Нарушения инвариантов RLS и мультиарендности в DDL между документами (#14 GATE-04/GATE-08 vs #15 и #19):**
   - **Явный `WITH CHECK` (GATE-04 в #14):** **#14** требует явного `WITH CHECK` на 100% доменных таблиц; в DDL **#19** для всех таблиц `core.*` (`core.outbox_events`, `core.boards`, `core.board_columns`, `core.board_card_positions`, `core.saved_views`, `core.entity_dependencies`, `core.custom_field_*`, `core.card_layouts`, `core.blueprints`) использованы политики `FOR ALL USING (...)` без явного `WITH CHECK`.
   - **Паттерн `InitPlan` для `current_setting` (GATE-08 в #14, #19):** **#14** и **#19** запрещают прямой вызов `current_setting(...)` внутри политик RLS (требуя обёртку `(SELECT current_setting(...))` для однократного `InitPlan`); однако в **#15** во всех DDL-политиках схемы `files.*` (`entity_acl_mirrors`, `entity_drives`, `blob_pointers`, `legal_holds`, `erasure_jobs`, `erasure_job_items`, `doc_templates*`) написано `NULLIF(current_setting('app.account_id', true), '')::uuid` **без `(SELECT ...)`**.
   - **Идентификатор изоляции в RLS:** при единой модели L1 `acc_<hex>` в **#14** и **#19** таблицы `sales.*`, `att.*`, `core.*` не имеют колонки `account_id` и строят RLS по `company_id` / `org_path` / `user_id` (`account_scope` только в `sys.idempotency_keys`), тогда как в **#15** каждая таблица `files.*` содержит `account_id` и фильтруется по `app.account_id`.
