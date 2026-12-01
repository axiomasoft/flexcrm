# S02.5 — Переименование интерфейсов, таблиц PG 19, GUC, прав, тарифов и MCP-тулов

> **Модульный срез спецификации:** [`../S02-NAMING-AND-MECHANICAL-RENAME-MAP.md`](../S02-NAMING-AND-MECHANICAL-RENAME-MAP.md) · **Верховная конституция:** [`../../DECISIONS.md`](../../DECISIONS.md)
> *Файл выделен для точечного чтения агентом-исполнителем без загрузки монолитной спецификации.*

---

## Таблица 5. Конвертация интерфейсов модулей, таблиц БД, GUC, ключей прав, ключей тарифов и префиксов MCP-тулов

### 5.1. Конвертация всех интерфейсов с суффиксами `*Port` (156) и `*Interface` (18)

> **Правило (`DECISIONS.md` §1, `CF-04`, `NL-PHP-006`):**
> 1. В `packages/sdk`, `modules/**` и `modules/verticals/**` суффиксы `*Port`, `*Interface` и `*Contract` **запрещены** — только чистые ролевые имена. Прикладные порты размещаются в `src/Application/Contracts/` (или `src/Application/<Sub>/Contracts/`), доменные — в `src/Domain/Contracts/`, межмодульные швы — в `src/Contracts/`.
> 2. В `packages/kernel` публичные `*Port` сохраняются с версионированными алиасами ради стабильности Ring 0 (при этом дубль `Ports\TariffGatePort` удаляется в пользу `Entitlements\TariffGatePort`). В `packages/{outbox,wire}` интерфейсы `*Interface` либо приводятся к чистым именам шасси с алиасами, либо сохраняются как внутренний API шасси (без продуктовых литералов `S17`).
> 3. Вендорные FQCN (`.private-vendor/*`) неприкосновенны.

#### А. Все 150 `*Port` в `modules/**` и 1 тестовая фикстура (`02-head-47ff495` §3.1)

| Модуль (новый) | Старое имя (`*Port`) | Новое чистое ролевое имя (без `*Port`) | Целевой подкаталог внутри `src/` |
|---|---|---|---|
| `AgentRuntime` | `ToolPort`, `AiMeteringPort`, `SmetaHostPort`, `MeteringWirePort` | `ToolExecutor`, `AiMeteringGateway`, `SmetaHostGateway`, `MeteringWireGateway` | `Application/Contracts/` (`SmetaHostGateway` в `Contracts/`, `MeteringWireGateway` в `Infrastructure/Metering/`) |
| `ExternalEgress` | `GovernedEgressPort`, `SubmissionReconcilePort`, `UkepSignatureVerifierPort`, `WebhookEgressPort` | `GovernedEgress`, `SubmissionReconciler`, `UkepSignatureVerifier`, `WebhookEgress` | `Contracts/` |
| `Audit` | `EventPublisherPort` | `EventPublisher` | `Contracts/` |
| `Entitlements` | `AccountOverrideRepositoryPort`, `CanonicalizerPort`, `CapacityQuotaRepositoryPort`, `CatalogRepositoryPort`, `DeadlinePort`, `EntitlementEvaluationPort`, `FiniteGrantPort`, `PolicyEpochPublisherPort`, `SeatQuotaRepositoryPort`, `SnapshotFailurePort`, `SnapshotPolicyPort`, `SnapshotRepositoryPort`, `SnapshotSignerPort`, `SnapshotWireAuthorityPort`, `StorageGaugeRepositoryPort`, `VerticalSlotRepositoryPort`, `BillableWindowClosurePort` | `AccountOverrideRepository`, `JsonCanonicalizer`, `CapacityQuotaRepository`, `CatalogRepository`, `DeadlineClock`, `EntitlementEvaluator`, `FiniteGrantStore`, `PolicyEpochPublisher`, `SeatQuotaRepository`, `SnapshotFailureRecorder`, `SnapshotPolicy`, `SnapshotRepository`, `SnapshotSigner`, `SnapshotWireAuthority`, `StorageGaugeRepository`, `VerticalSlotRepository`, `BillableWindowClosure` | `Application/Contracts/` (первые 16), `Contracts/` (`BillableWindowClosure`) |
| `Identity` | `ClockPort`, `IdGeneratorPort`, `IdentityEventPublisherPort`, `IdentityRepositoryPort`, `ImpersonationRepositoryPort`, `InvitationRepositoryPort`, `MembershipRepositoryPort`, `PasswordHasherPort`, `PasswordResetDeliveryPort`, `PasswordResetRepositoryPort`, `PersonalAccessTokenRepositoryPort`, `RevocationNotifierPort`, `RevocationRepositoryPort`, `SessionRepositoryPort`, `TransactionManagerPort`, `TwoFactorProviderPort`, `TwoFactorRepositoryPort` | `Clock`, `IdGenerator`, `IdentityEventPublisher`, `IdentityRepository`, `ImpersonationRepository`, `InvitationRepository`, `MembershipRepository`, `PasswordHasher`, `PasswordResetDelivery`, `PasswordResetRepository`, `PersonalAccessTokenRepository`, `RevocationNotifier`, `RevocationRepository`, `SessionRepository`, `TransactionManager`, `TwoFactorProvider`, `TwoFactorRepository` | `Application/Contracts/` |
| `Provisioning` | `ClusterPlacementRepositoryPort`, `FleetMigrationRepositoryPort`, `TemplateCatalogRepositoryPort`, `TemplateDbaPort`, `TenantDatabaseProvisionerPort`, `TenantMigrationTargetPort`, `EntitlementSeedingPort` | `ClusterPlacementRepository`, `FleetMigrationRepository`, `TemplateCatalogRepository`, `TemplateDba`, `TenantDatabaseProvisioner`, `TenantMigrationTarget`, `EntitlementSeeder` | `Application/Contracts/` (6), `Contracts/` (`EntitlementSeeder`) |
| `Billing` | `Account62ReconciliationPort`, `AiFinaExportPort`, `BillingOperationPort`, `FinancialAdmissionPort`, `PiiCipherPort`, `RlsContextScopePort`, `SubscriptionSchedulePort`, `UsageRelayPort` | `Account62Reconciliation`, `AiFinaExporter` *(с N−1 `class_alias` `AiFinaExportPort`)*, `BillingOperations`, `FinancialAdmission`, `PiiCipher`, `RlsContextScope`, `SubscriptionSchedule`, `UsageRelay` | `Contracts/` |
| `Access` | `AccessAuthorityQueryPort`, `AccessCommandStorePort`, `AccessOutboxPort`, `ActiveRoleSessionRepositoryPort`, `AuditLogRepositoryPort`, `EpochFenceRevalidatorPort`, `ResourceAclRepositoryPort`, `RoleAssignmentRepositoryPort`, `RoleRepositoryPort`, `AccessPipelinePort`, `AuthorityWriteRootPort`, `DynamicPermissionRegistrarPort`, `FieldPolicyEnforcerPort` | `AccessAuthorityQuery`, `AccessCommandStore`, `AccessOutbox`, `ActiveRoleSessionRepository`, `AuditLogRepository`, `EpochFenceRevalidator`, `ResourceAclRepository`, `RoleAssignmentRepository`, `RoleRepository`, `AccessPipeline`, `AuthorityWriteRoot`, `DynamicPermissionRegistrar`, `FieldPolicyEnforcer` | `Application/Contracts/` (9), `Contracts/` (4) |
| `Attendance` | `AbsencePort`, `AttendanceQueryPort`, `TimesheetExportPort` | `AbsenceService` *(или `AbsenceGateway`)*, `AttendanceQuery`, `TimesheetExporter` | `Contracts/` |
| `Calendar` | `CalendarQueryPort`, `MeetingPairPort`, `ResourceBookingPort` | `CalendarQuery`, `MeetingPairSync`, `ResourceBooking` | `Contracts/` |
| `Sales` | `ActivityRollupPort`, `TimelineReaderPort`, `TimelineRelatedRecordsPort`, `RelationsSweepPort`, `MeetingActivitySyncPort`, `PairedCalendarEventPort`, `QuoteSnapshotPort`, `QuoteSyncPort`, `StageTransitionPort`, `TimelineWriterPort` | `ActivityRollup`, `TimelineReader`, `TimelineRelatedRecords`, `RelationsSweep`, `MeetingActivitySync`, `PairedCalendarEvent`, `QuoteSnapshotStore`, `QuoteSync`, `StageTransitionGuard`, `TimelineWriter` | `Application/*/Contracts/` (4), `Contracts/` (6) |
| `SmartProcesses` / `Workflows` | `CustomFieldValidatorPort`, `SafeExprEvaluatorPort`, `SmartProcessRegistryPort`, `VerticalSmartProcessRegistryPort`, `WorkflowRuntimePort`, `WorkflowSignalPort` | `CustomFieldValidator`, `SafeExprEvaluator`, `SmartProcessRegistry`, `VerticalSmartProcessRegistry`, `WorkflowRuntime`, `WorkflowSignal` | `Contracts/` (в `SmartProcesses` первые 4, в `Workflows` последние 2) |
| `Organization` | `CompanyRepositoryPort`, `ControlPlaneSessionClientPort`, `CustodyEffectStorePort`, `CustodyIntentPort`, `DepartmentMemberRepositoryPort`, `DepartmentRepositoryPort`, `IdentityWireGatewayPort`, `OrgCachePort`, `OrgDirectoryRepositoryPort`, `OrgDirectoryWriterPort`, `OrgInvitationRepositoryPort`, `OrgMemberRepositoryPort`, `OrgOutboxPort`, `OrgSettingsRepositoryPort`, `OrgTransactionPort`, `OrgUserRepositoryPort`, `OverQuotaFreezeRepositoryPort`, `ProfileLookupPort`, `SearchExtensionRegistryPort`, `SettingManifestDefaultsPort`, `SettingsCachePort`, `SettingsCipherPort`, `UuidGeneratorPort`, `SearchReadProjectorPort` | `CompanyRepository`, `ControlPlaneSessionClient`, `CustodyEffectStore`, `CustodyIntentStore`, `DepartmentMemberRepository`, `DepartmentRepository`, `IdentityWireGateway`, `OrgCache`, `OrgDirectoryRepository`, `OrgDirectoryWriter`, `OrgInvitationRepository`, `OrgMemberRepository`, `OrgOutbox`, `OrgSettingsRepository` *(→ `Settings`)*, `OrgTransaction`, `OrgUserRepository`, `OverQuotaFreezeRepository`, `ProfileLookup`, `SearchExtensionRegistry`, `SettingManifestDefaults` *(→ `Settings`)*, `SettingsCache` *(→ `Settings`)*, `SettingsCipher` *(→ `Settings`)*, `UuidGenerator`, `SearchReadProjector` | `Application/Contracts/` (23; 4 уходят в `Settings/Application/Contracts/`), `Contracts/Search/` (1) |
| `Tasks` / `SavedViews` | `SavedViewVisibilityPort`, `TaskStateMachinePort`, `WakeupLeasePort`, `WakeupWireCommandPort`, `SavedViewCompilerPort`, `WakeupPort` | `SavedViewVisibility` *(→ `SavedViews`)*, `TaskStateMachine`, `WakeupLease`, `WakeupWireCommand`, `SavedViewCompiler` *(→ `SavedViews`)*, `WakeupScheduler` | `Application/*/Contracts/` (4), `Contracts/` (2) |
| `Commerce` | `FxSnapshotPort`, `QuoteDealSyncPort`, `TenantCommercePort` | `FxSnapshotStore`, `QuoteDealSync`, `CommerceGateway` | `Contracts/` |
| `VerticalHost` | `VerticalExportPort`, `VerticalLifecyclePort`, `VerticalTombstoneResolverPort` | `VerticalExporter`, `VerticalLifecycle`, `VerticalTombstoneResolver` | `Contracts/` |
| `Feed` | `ReminderWakeupPort`, `CompanyFeedStorePort`, `FeedGroupStoragePort`, `FeedStreamQueryPort` | `ReminderWakeup`, `CompanyFeedStore`, `FeedGroupStorage`, `FeedStreamQuery` | `Application/Contracts/` (1), `Contracts/` (3) |
| `DocumentTemplates` | `DocumentTemplatePort` | `DocumentTemplates` *(или `DocumentTemplateCatalog`)* | `Contracts/` |
| `Collab` | `DocxArchiveGuardPort`, `DocxExchangePort`, `PermissionVersionBumpPort` | `DocxArchiveGuard`, `DocxExchange`, `PermissionVersionBumper` | `Contracts/` |
| `Spreadsheets` | `SheetProjectionReaderPort`, `SheetCommandCalculatorPort`, `SheetCommandParserPort`, `SheetDocumentMutationPort`, `SheetLockedMutationPort`, `CanonicalJsonPort`, `IdleTransactionPort`, `UniqueIdGeneratorPort` | `SheetProjectionReader`, `SheetCommandCalculator`, `SheetCommandParser`, `SheetDocumentMutation`, `SheetLockedMutation`, `CanonicalJson`, `IdleTransaction`, `UniqueIdGenerator` | `Contracts/` (1), `Domain/Contracts/` (7) |
| `Notifications` | `RealtimePublisherPort` | `RealtimeBroker` *(по `DECISIONS.md` §1 / `ADR-N29`)* | `Contracts/` |
| `Construction` | `ConstructionQueryPort`, `IntercompanyMirrorPort`, `KsActSigningPort` | `ConstructionQueries`, `IntercompanyMirror`, `KsActSigner` | `Contracts/` |
| *(Test Fixture)* | `packages/kernel/tests/Fixtures/PortFixtures.php` (`Demo\Modules\Calendar\Contracts\MeetingPairPort`) | Обновить фикстуру или оставить для теста алиасов шасси | `packages/kernel/tests/Fixtures/` |

#### Б. Все 6 `*Port` в `packages/kernel` и все 18 `*Interface` (8 в `modules/**` + 10 в `packages/*`) (`02-head-47ff495` §3.1 & §3.2)

| Слой / Модуль | Старый путь / FQCN | Новое имя / судьба |
|---|---|---|
| `packages/kernel` (6) | `ScopedDatabasePort`, `LocalEntityCapPort`, `Entitlements\TariffGatePort`, `Ports\AuditPort`, `Ports\McpToolPort`, `Ports\TariffGatePort` | **Удалить дубль** `Ports\TariffGatePort` (оставить `Entitlements\TariffGatePort`); остальные 5 `*Port` **сохранить в Кольце 0** с версионированными алиасами (`CF-04`) |
| `Organization` (7) | `CompanyTreeServiceInterface`, `DepartmentTreeServiceInterface`, `OrgMutationPolicyInterface`, `OrgSettingsCascadeInterface` *(→ `Settings`)*, `GlobalSearchProviderInterface`, `SignedSnapshotVerifierInterface`, `UuidGeneratorInterface` | `CompanyTreeService`, `DepartmentTreeService`, `OrgMutationPolicy`, `SettingsCascade` *(в `Settings/Contracts/`)*, `GlobalSearchProvider`, `SignedSnapshotVerifier`, `UuidGenerator` *(консолидировать с `Application/Contracts/UuidGenerator`)* |
| `Tasks` (1) | `WakeupHandlerInterface` | `WakeupHandler` (`Contracts/WakeupHandler.php`) |
| `packages/outbox` (6) | `ConsumerHandlerInterface`, `DirtySetSignalInterface`, `EventPublisherInterface`, `RemoteCustodyTransportInterface`, `DirtySetRedisInterface`, `NatsPublishBridgeInterface` | Сохранить как внутренние контракты Кольца 0 (или убрать `*Interface` с N−1 `class_alias`: `ConsumerHandler`, `DirtySetSignal`, `EventPublisher`, `RemoteCustodyTransport`, `DirtySetRedis`, `NatsPublishBridge`; 0 продуктовых литералов `S17`) |
| `packages/wire` (4) | `WireTransportInterface`, `AuthorizerInterface`, `EpochFenceReaderInterface`, `KeyRingInterface` | Сохранить в Кольце 0 (или убрать `*Interface` с N−1 `class_alias`: `WireTransport`, `WireAuthorizer`, `EpochFenceReader`, `WireKeyRing`; `S17`) |

> **Заочная санитария суффиксов `*Contract` в 4 интерфейсах из §3.3 `02-head-47ff495`:**  
> `DynamicProcessesVerticalRegistryContract` → `SmartProcessVerticalRegistry`, `TasksVerticalRegistryContract` → `TasksVerticalRegistry`, `TargetMetadataResolverContract` → `TargetMetadataResolver`, `BusinessCalendarContract` → `BusinessCalendar`, `VerticalModuleContract` *(в `VerticalHost`)* → переносится в `packages/sdk/src/VerticalModuleContract.php`, `AccessProofContract` → `AccessProof`.

---

### 5.2. Конвертация схем и таблиц БД (PG 19)

| Контур | Старая схема.таблица (`HEAD = 47ff495`) | Новая схема.таблица (`plan-new`) | N−1 VIEW (`WITH (security_invoker = true)`) | Примечание |
|---|---|---|---|---|
| `flexcrm_control` | `public.*` (0 разрешено) / разрозненные | `provisioning.*`, `identity.*`, `entitlements.*`, `billing.*`, `ai_metering.*`, `marketplace.*`, `integration.*`, `meta.schema_migrations`, `ext.*` | — | Журнал миграций `meta.schema_migrations` (`public.migrations` ликвидируется) |
| `acc_<hex>` | `public.migrations` | `meta.schema_migrations` *(+ маркер `public.tenant_binding`)* | — | 0 прикладных таблиц в `public` |
| `acc_<hex>` | `org.org_companies`, `org.org_users`, `org.org_departments`, `org.org_dept_closure`, `org.org_company_members`, `org.org_department_members`, `org.org_invitations`, `org.org_tree_meta`, `org.org_entitlement_cache` | `org.companies`, `org.users`, `org.departments`, `org.dept_closure`, `org.company_members`, `org.department_members`, `org.invitations`, `org.tree_meta`, `org.entitlement_cache` | `org.org_*` | Удаление тавтологии префикса `org_` |
| `acc_<hex>` | `org.org_settings`, `crm.crm_settings`, `audit.ntf_preferences` | `settings.settings`, `settings.user_preferences`, `settings.secret_entries` | `org.org_settings`, `crm.crm_settings`, `audit.ntf_preferences` | Консолидация в `Settings` (схема `settings`) |
| `acc_<hex>` | `org.mod_modules`, `org.mod_records`, `org.mod_lifecycle_log` | `mod.installed_apps`, `mod.records`, `mod.lifecycle_log` | `org.mod_*` | Выделение схемы `mod` (`VerticalHost`) |
| `acc_<hex>` | `access.acc_roles`, `access.acc_role_permissions`, `access.acc_user_role_assignments`, `access.acc_active_role_sessions`, `access.acc_resource_acls`, `access.acc_node_ancestors`, `access.acc_epoch_fence`, `access.acc_quota_counters`, `access.azg_*` (7) | `access.roles`, `access.role_permissions`, `access.user_role_assignments`, `access.active_role_sessions`, `access.resource_acls`, `access.node_ancestors`, `access.epoch_fence`, `access.quota_counters`, **`access.acc_app_seat_assignments`**, **`access.acc_seat_pool_caps`**, `access.azg_*` | `access.acc_roles` и др. | **Исключение канона (`CF-11`):** `acc_app_seat_assignments` + `acc_seat_pool_caps` сохраняют имена; вендор `azg_*` без изменений |
| `acc_<hex>` | `crm.crm_pipelines`, `crm.crm_stages`, `crm.crm_deals`, `crm.crm_leads`, `crm.crm_contacts`, `crm.crm_companies`, `crm.crm_requests`, `crm.crm_activities`, `crm.crm_timeline*`, `crm.crm_conversations`, `crm.crm_quote_snapshots`, `crm.crm_*` | `sales.pipelines`, `sales.stages`, `sales.deals`, `sales.leads`, `sales.contacts`, `sales.companies`, `sales.requests`, `sales.activities`, `sales.timeline*`, `sales.conversations`, `sales.quote_snapshots`, ... | `crm.crm_*` | `ALTER TABLE ... SET SCHEMA sales` + `RENAME TO <plural>` + N−1 VIEW |
| `acc_<hex>` | `crm.crm_relation_defs`, `crm.crm_relations` | `entities.entity_type_catalog`, `entities.relation_defs`, `entities.entity_relations` | `crm.crm_relation*` | Перенос в `EntityDirectory` (`entities`) |
| `acc_<hex>` | `crm.marketing_consents`, `crm.marketing_delivery_intents`, `crm.marketing_suppressions` | `sales.marketing_consents` *(или `marketing.*` при выделении модуля)* | `crm.marketing_*` | Удаление схемы `crm` |
| `acc_<hex>` | `tasks.tsk_tasks`, `tasks.tsk_stages`, `tasks.tsk_sprints`, `tasks.tsk_task_*`, `tasks.tsk_checklist_items`, `tasks.tsk_dependencies`, `tasks.tsk_templates`, `tasks.tsk_template_children`, `tasks.tsk_recurrence_rules`, `tasks.tsk_time_logs`, `tasks.tsk_timers`, `tasks.tsk_user_performance_daily`, `tasks.sys_wakeups` | `tasks.tasks`, `tasks.stages`, `tasks.sprints`, `tasks.task_*`, `tasks.checklist_items`, `tasks.dependencies`, `tasks.templates`, `tasks.template_children`, `tasks.recurrence_rules`, `tasks.time_logs`, `tasks.timers`, `tasks.user_performance_daily`, `tasks.wakeups` | `tasks.tsk_*`, `tasks.sys_wakeups` | Снятие `tsk_` / `sys_` префиксов |
| `acc_<hex>` | `tasks.tsk_projects` | `projects.projects`, `projects.project_members` | `tasks.tsk_projects` | Выделение в модуль `Projects` (`projects`) |
| `acc_<hex>` | `tasks.sys_saved_views`, `tasks.sys_saved_view_scopes`, `tasks.sys_saved_view_commands` | `views.saved_views`, `views.saved_view_scopes`, `views.saved_view_commands` | `tasks.sys_saved_view*` | Выделение в `SavedViews` (`views`) |
| `acc_<hex>` | *(ранги в сущностях)* | `boards.boards`, `boards.board_card_positions`, `boards.automation_rules` | — | **[NEW]** LexoRank Base-62 проекция (`CF-17`) |
| `acc_<hex>` | `tasks.proc_custom_entities`, `tasks.proc_field_schemas`, `tasks.proc_records`, `tasks.proc_idx_{text,num,ts,uuid}` | `smart_process.custom_entities`, `smart_process.field_schemas`, `smart_process.records`, `smart_process.idx_{text,num,ts,uuid}` | `tasks.proc_*` | Сплит в `SmartProcesses` (`smart_process`) |
| `acc_<hex>` | `tasks.proc_definitions`, `tasks.proc_versions`, `tasks.proc_drafts`, `tasks.proc_templates`, `tasks.proc_instances`, `tasks.proc_steps`, `tasks.proc_approval_steps`, `tasks.proc_approval_assignments`, `tasks.proc_incidents` | `workflows.definitions`, `workflows.versions`, `workflows.drafts`, `workflows.templates`, `workflows.instances`, `workflows.steps`, `workflows.approval_steps`, `workflows.approval_assignments`, `workflows.incidents` | `tasks.proc_*` | Сплит в `Workflows` (`workflows`) |
| `acc_<hex>` | `office_ops.cal_*` (16 таблиц) | `calendar.*` (вкл. `calendar.work_calendars` РФ, `ADR-N15`) | `office_ops.cal_*` | Разделение `office_ops → calendar + attendance` |
| `acc_<hex>` | `office_ops.att_*` (16 таблиц) | `attendance.*` | `office_ops.att_*` | Владелец `Attendance` (`attendance`) |
| `acc_<hex>` | `commerce.cmz_*` (113), `commerce.tcom_*` (3) | `commerce.cmz_*` (vendor), `commerce.company_stores`, `commerce.deal_quote_links`, `commerce.order_fx_snapshots` | `commerce.tcom_*` | Префикс `cmz_*` сохранён (`ownership: vendor`) |
| `acc_<hex>` | `vert_construction.cns_*` (17) | `vert_construction.<plural>` *(в N−1 `cns_*` допускаются как локальные имена до контракта)* | `vert_construction.cns_*` | Приведение к `vert_construction.*` в Golden Template |
| `acc_<hex>` | `files.v_*` (74), `files.ref_org_members`, `files.crm_entity_acl_entries`, `files.doc_*` | `files.v_*` (vendor), `files.org_members_ref`, `files.entity_acl_mirrors`, `files.templates`, `files.template_versions`, `files.render_jobs`, `files.legal_holds` | `files.doc_*`, `files.crm_entity_acl_entries` | `files.entity_acl_mirrors` (`CF-16`), вендор `v_*` сохранён |
| `acc_<hex>` | `comms.chatom_*` (36), `comms.msg_*` | `messenger.chatom_*` (vendor), `messenger.channel_scopes`, `messenger.channel_company_grants`, `messenger.member_watermarks`, `messenger.thread_subscriptions`, `messenger.entity_channels`, `messenger.entity_subscriptions`, `messenger.realtime_publish_intents`, `messenger.omnichannel_bindings`, `messenger.omnichannel_delivery_log`, `messenger.search_index`, `messenger.retention_policies`, `messenger.attachment_intents`, `messenger.wire_commands`, `messenger.erasure_executions` | `comms.msg_*`, `comms.chatom_*` *(для `messenger_*`)* | Схема `comms → messenger` |
| `acc_<hex>` | `audit.ntf_notifications`, `audit.ntf_preferences`, `audit.ntf_realtime_delivery_intents` | `notifications.notifications`, `notifications.deliveries`, `notifications.realtime_delivery_intents`, `notifications.group_members_ref` *(настройки → `settings`)* | `audit.ntf_*` *(для `notifications`)* | Перенос из `audit` в `notifications` |
| `acc_<hex>` | `social.sck_*` (10), `social.feed_*`, `social.activity_stream_entries` | `feed.sck_*` (vendor, `rls_mode='enforced'`), `feed.post_meta`, `feed.backend_bindings`, `feed.stream_entries`, `feed.post_mentions`, `feed.announcements_ack`, `feed.announcement_targets`, `feed.post_discussions`, `feed.polls`, `feed.poll_options`, `feed.poll_participation`, `feed.poll_ballots`, `feed.poll_ephemeral_keys`, `feed.poll_public_votes`, `feed.activity_stream_entries` | `social.sck_*`, `social.feed_*` | Схема `social → feed` |
| `acc_<hex>` | `audit.sys_audit_*`, `audit.audit_merkle_*`, `audit.sys_erasure_certificates`, **`comms.msg_erasure_{jobs,receipts}`**, **`comms.webhook_{subscriptions,deliveries,dlq}`** | `audit.audit_log`, `audit.audit_append_receipts`, `audit.audit_encryption_intents`, `audit.audit_outbox_pending`, `audit.audit_transport_state`, `audit.merkle_roots`, `audit.seal_intents`, `audit.merkle_members`, `audit.archive_intents`, `audit.archive_manifest`, `audit.wire_commands`, `audit.erasure_certificates`, `audit.erasure_jobs`, `audit.erasure_receipts`, `audit.webhook_subscriptions`, `audit.webhook_deliveries`, `audit.webhook_dlq` | `audit.sys_*`, `comms.msg_erasure_*`, `comms.webhook_*` | Консолидация `Audit` + `Webhooks` + `Erasure` в схеме `audit` (`feed_owner`) |
| `acc_<hex>` | `ai.ai_catalog_mounts` *(2 конфликтующие миграции `2026_07_06` и `2026_12_01`)*, `ai.ai_*`, `ai_agt.*`, `ai_knk.*`, `ai_pxm.*` | `ai.ai_pii_map` (`CF-21` / `ADR-N32`), консолидированная `ai.ai_catalog_mounts`, `ai.rag_*`, `ai.agent_*`, `ai.llm_dispatch_guards`, `ai.hitl_approval_overlays`, `ai.tool_*`, `ai.taint_sessions`, `ai.stream_events`, `ai_agt.*`, `ai_knk.*`, `ai_pxm.*` | — | Слияние дубля `ai.ai_catalog_mounts` в единую миграцию (`CF-21`) |

---

### 5.3. Конвертация GUC-переменных PostgreSQL 19

| Старый GUC (`HEAD` / ранние отчёты) | Новый канонический GUC (`plan-new`) | Где задаётся |
|---|---|---|
| `app.tenant_id`, `app.account_id` | `flexcrm.account_id` | `TenantSqlTransaction` (`SET LOCAL`) |
| `app.company_id`, `app.current_company_id`, `flexcrm.company_id` | `flexcrm.active_company_id` *(N−1 дубль `flexcrm.company_id` вычищается на Этапе 5)* | `TenantSqlTransaction` (`SET LOCAL`) |
| `app.company_mode` | `flexcrm.company_mode` | `TenantSqlTransaction` (`SET LOCAL`) |
| `app.visible_company_ids` | `flexcrm.visible_company_ids` | `TenantSqlTransaction` (`SET LOCAL`) |
| `app.current_actor_id`, `app.actor_id`, `flexcrm.actor_id` | `flexcrm.actor_user_id` | `TenantSqlTransaction` (`SET LOCAL`) |
| `app.active_role_id` | `flexcrm.active_role_id` | `TenantSqlTransaction` (`SET LOCAL`) |
| *(отсутствовал)* | `flexcrm.org_scope_ltree` | `TenantSqlTransaction` (`SET LOCAL`) |
| `app.fsm_guard_token`, `app.sp_stage_guard_token` | `flexcrm.fsm_guard_token`, `flexcrm.sp_stage_guard_token` *(под контролем `StateMachineSqlGuard`)* | `StateMachineSqlGuard` |
| `comms.erasure_job`, `comms.erasure_lease` | `audit.erasure_job`, `audit.erasure_lease` *(в `feed_worker`)* + `messenger.erasure_job`, `messenger.erasure_lease` *(в `messenger_worker`)* | Локальные GUC клеток в `RlsPolicyBuilder` |
| `vaulter.tenant_id` | `vaulter.tenant_id` *(валидируемый расширенный GUC клетки `files`)* | `apps/files` |
| `flexcrm.knowkit_tenant_ulid`, `flexcrm.construction_signature_sha256` | `flexcrm.knowkit_tenant_ulid`, `flexcrm.construction_signature_sha256` | Расширенные GUC клеток `ai` / `crm` |
| `app.billium_installation_ref`, `app.billium_seller_ref`, `app.billium_environment` | `billium.installation_ref`, `billium.seller_ref`, `billium.environment` | `apps/central` (`billing`) |

---

### 5.4. Конвертация ключей прав (`capabilities`) в 3-сегментный канон `<domain>.<singular_resource>.<action>`

| Старый префикс / ключ (`HEAD`) | Новый канонический ключ (`plan-new`) | Модуль-владелец (`PermissionCatalogContributor`) |
|---|---|---|
| `wsp.member.remove`, `wsp.*` | `org.member.remove`, `org.<resource>.<action>` | `Organization` |
| `crm.crm.*` (напр. `crm.crm.move_deal_stage`, `crm.crm.create_request`), `crm.deal.*`, `crm.lead.*`, `crm.contact.*`, `crm.company.*`, `crm.request.*`, `crm.activity.*`, `crm.pipeline.*`, `crm.relation.*`, `crm.timeline.*` | `sales.deal.move_stage`, `sales.request.create`, `sales.lead.*`, `sales.contact.*`, `sales.company.*`, `sales.activity.*`, `sales.pipeline.*`, `sales.relation.*`, `sales.timeline.*` | `Sales` |
| `tsk.task.{view,create,edit,delete,submit,accept,complete}`, `tsk.project.manage`, `tsk.timelog.*`, `tsk.coassignee.*`, `tsk.dependency.*`, `tsk.recurrence.*` | `tasks.task.{view,create,edit,delete,submit,accept,complete}`, `projects.project.manage`, `tasks.timelog.*`, `tasks.coassignee.*`, `tasks.dependency.*`, `tasks.recurrence.*` | `Tasks`, `Projects` |
| `sp.entity.*`, `sp.cases.view`, `sp.tickets.{view,create,move_stage}` | `smart_process.record.{view,create,edit,move_stage,delete}`, `smart_process.type.manage` | `SmartProcesses` |
| `proc.definition.{view,edit,publish}`, `proc.approval.{view,decide,delegate}`, `proc.instance.*` | `workflows.definition.{view,edit,publish}`, `workflows.approval.{view,decide,delegate}`, `workflows.instance.*` | `Workflows` |
| `cal.calendar.{view,edit}`, `cal.event.{view,view_busy,create,edit,respond,own}`, `cal.resource.{view,manage}`, `cal.booking.manage`, `cal.sync.manage`, `cal.dav.use` | `calendar.calendar.{view,edit}`, `calendar.event.{view,view_busy,create,edit,respond,own}`, `calendar.resource.{view,manage}`, `calendar.booking.manage`, `calendar.sync.manage`, `calendar.dav.use` | `Calendar` |
| `att.day_session.confirm`, `att.day.auto_close`, `att.absence.approve`, `att.correction.approve`, `att.timesheet.{view_others,export}`, `att.schedule.manage` | `attendance.day_session.confirm`, `attendance.day_session.auto_close`, `attendance.absence.approve`, `attendance.correction.approve`, `attendance.timesheet.{view_others,export}`, `attendance.schedule.manage` | `Attendance` |
| `office_files.company_drive.read`, `office_files.documents.create`, `office_files.legal_hold.place`, `office_files.compliance.{legal_hold,break_glass}` | `files.drive.view`, `files.document.create`, `files.legal_hold.place`, `files.legal_hold.release`, `files.compliance.break_glass` | `DocumentVault` |
| `comms.{channels,messages,attachments,polls,reactions}.*`, `comms.omnichannel.{reply,whisper}` | `messenger.channel.*`, `messenger.message.*`, `messenger.attachment.*`, `messenger.poll.*`, `messenger.omnichannel.{reply,whisper}` | `Messenger` |
| `ntf.*` | `notifications.notification.{view,mark_read}`, `notifications.preference.update` | `Notifications` |
| `soc.post.{view,create,publish_company,publish_holding,acknowledge}`, `soc.group.create`, `soc.poll.vote` | `feed.post.{view,create,publish_company,publish_holding,acknowledge}`, `feed.group.create`, `feed.poll.vote` | `Feed` |
| `integrations.webhook.manage` | `webhooks.audit.outbound` *(или `audit.webhook.manage` — в рамках `NL-KEY-011`)* | `Audit` |
| `mkg.campaign.*`, `mkg.consent.{view,manage}`, `mkg.sender.{view,manage}`, `mkg.report.view` | `marketing.campaign.*`, `marketing.consent.{view,manage}`, `marketing.sender.{view,manage}`, `marketing.report.view` | `Marketing` |
| `cns.object.{view,create,edit}`, `cns.estimate.{view,edit,validate}`, `cns.request.{create,approve}`, `cns.work_order.{view,create}`, `cns.work.record`, `cns.ks_act.{view,create,sign}`, `cns.external.{view,submit}` | `construction.object.{view,create,edit}`, `construction.estimate.{view,edit,validate}`, `construction.request.{create,approve}`, `construction.work_order.{view,create}`, `construction.work.record`, `construction.ks_act.{view,create,sign}`, `construction.external.{view,submit}` | `Construction` |
| `ai.*` в пользовательских ролях | **ЗАПРЕЩЕНО в пользовательских ролях** (`ai.*` проверяется только через системные/сервисные скоупы `McpHub` и `AgentRuntime`) | `AgentRuntime`, `McpHub` |

---

### 5.5. Конвертация ключей тарифов (слотов и фич/квот)

| Категория | Старый ключ (`HEAD` / ранние отчёты) | Новый канонический ключ (`plan-new`, `CF-12`) | Примечание |
|---|---|---|---|
| **Слоты** | `plan`, `core`, `base:plan` | `plan:base` | Базовый тарифный слот |
| **Слоты (вертикали / приложения)** | `app:construction` | `app:construction` | `licensing_mode: per_seat_subset` |
| **Слоты (субподрядчики)** | `app:construction:external_seat` *(запрещено 3 сегмента)* | `app:construction_external` | `licensing_mode: per_seat_standalone` |
| **Слоты (учёт `iFina`)** | *(отсутствовал / бан `aifina`)* | `app:accounting` | Слот для `iFina` (`app_code: axioma.aifina`, `first_party_sibling`) |
| **Слоты (модули)** | `app:tenant_commerce`, `app:attendance` *(либо фичи корп. плана)* | `app:commerce` / `commerce.quotes.enabled`, `app:attendance` / `attendance.timesheets.enabled`, `app:hospitality` | Формат строго `(plan\|app\|addon\|pack):<slug>` |
| **Слоты (аддоны / пакеты)** | `addon` | `addon:collab`, `addon:sheets`, `addon:storage_100gb`, `addon:extra_company`, `pack:ai_credits_1m` | Формат `(addon\|pack):<slug>` |
| **Фичи (`Collab`, `Sheets`)** | `vaulter.collab`, `vaulter.sheets`, `vaulter.doc_templates_pdf`, `vaulter.ai.enabled` | `files.collab.enabled`, `files.sheets.enabled`, `files.templates.enabled`, `ai.office_bridge.enabled` | Формат строго `<domain>.<item>.(enabled\|limit\|days)` |
| **Фичи (`Attendance`, `Commerce`)** | `attendance.enabled`, `attendance.work_schedules.{active,max}`, `commerce.enabled` | `attendance.core.enabled`, `attendance.work_schedules.limit`, `commerce.core.enabled` | Замена `.max` → `.limit` |
| **Фичи (`Sales`, `Org`, `Tasks`, `SmartProcesses`)** | `crm.deals.{active,max}`, `crm.contacts.max`, `crm.pipelines.max`, `org.seats.max`, `tasks.max_*`, `storage.gb.max` | `sales.deals.limit`, `sales.contacts.limit`, `sales.pipelines.limit`, `org.seats.limit`, `tasks.checklist_items.limit`, `tasks.coassignees.limit`, `files.storage_gb.limit` | Строго 3 сегмента |
| **Фичи (`Messenger`, `Feed`, `Audit`)** | `comms.messenger.enabled`, `comms.voice_messages.enabled`, `comms.webhooks.enabled`, `soc.feed.enabled`, `soc.groups_max`, `soc.poll_options_max`, `soc.post_attachments_max`, `soc.fanout_batch_size`, `audit.retention_days` | `messenger.chat.enabled`, `messenger.voice_messages.enabled`, `audit.webhooks.enabled`, `feed.company_stream.enabled`, `feed.groups.limit`, `feed.poll_options.limit`, `feed.post_attachments.limit`, `feed.fanout_batch.limit`, `audit.retention.days` | `audit.retention_days` → `audit.retention.days` |
| **Фичи (`Construction`)** | `vert.construction.enabled`, `vert.construction.objects.max`, `vert.construction.smeta_ai`, `vert.construction.smeta_runs.monthly`, `vert.construction.external_submit` | `construction.core.enabled`, `construction.objects.limit`, `construction.smeta_ai.enabled`, `construction.smeta_runs.limit`, `construction.external_submit.enabled` | Ликвидация префикса `vert.` |

---

### 5.6. Конвертация префиксов и имён MCP-инструментов (`CF-09`, `NL-MCP-016`)

> **Закон (`DECISIONS.md` §1):** имя MCP-тула строго `^(?!mcp__)[a-z][a-z0-9_]{2,63}$` (`<domain>_<verb>_<noun>`, `<= 64` симв., **0 точек**). Логический ID для N−1 совместимости (`sales.move_deal_stage`) хранится в `x-flexcrm-logical-tool` и `LegacyToolAliasMap` в `McpHub`, но **не** в `name`.

| Старый префикс (`HEAD`) | Кол-во тулов на `HEAD` | Новый префикс (`plan-new`) | Пример конверсии (`Было → Стало`) | Модуль-владелец (`#[ExposeMcp]`) |
|---|---|---|---|---|
| `flex.*` | 3 (meta) | `flex_*` | `flex.search_tools` → `flex_search_tools` | `McpHub` (pinned meta-tools) |
| `kb.*` | 3 | `knowledge_*` | `kb.search` → `knowledge_search` | `KnowledgeRag` |
| `entitlements.*` | 2 | `entitlements_*` | `entitlements.get_summary` → `entitlements_get_summary` | `Entitlements` |
| `billing.*` | 2 | `billing_*` | `billing.get_account_balance` → `billing_get_account_balance` | `Billing` |
| `org.*` | 10 | `org_*` | `org.list_departments` → `org_list_departments` | `Organization` |
| `access.*` | 5 | `access_*` | `access.explain_decision` → `access_explain_decision` | `Access` |
| `crm.*` | 15 | `sales_*` | `crm.move_deal_stage` → `sales_move_deal_stage` | `Sales` |
| `tasks.*` / `tsk.*` | 9 | `tasks_*` *(и `projects_*`)* | `tasks.create_task` → `tasks_create_task` | `Tasks` *(и `Projects`)* |
| `proc.*` | 4 | `workflows_*` | `proc.start_instance` → `workflows_start_instance` | `Workflows` |
| `sp.*` | 3 | `smart_process_*` | `sp.move_record_stage` → `smart_process_move_record_stage` | `SmartProcesses` |
| `cal.*` | 12 | `calendar_*` | `cal.create_event` → `calendar_create_event` | `Calendar` |
| `att.*` | 13 | `attendance_*` | `att.get_timesheet` → `attendance_get_timesheet` | `Attendance` |
| `commerce.*` | 8 | `commerce_*` | `commerce.stage_quote` → `commerce_stage_quote` | `Commerce` |
| `vaulter.*` | 7 | `files_*` | `vaulter.search_nodes` → `files_search_nodes` | `DocumentVault` |
| `office.*` | 7 | `office_*` *(или `collab_*` / `sheets_*` / `templates_*`)* | `office.read_document_excerpt` → `office_read_document_excerpt`, `sheets.describe_workbook` → `sheets_describe_workbook`, `templates.list_templates` → `templates_list_templates` | `Collab`, `Spreadsheets`, `DocumentTemplates`, `OfficeAiBridge` |
| `comms.*` | 11 | `messenger_*` | `comms.post_message` → `messenger_post_message` | `Messenger` |
| `ntf.*` | 3 | `notifications_*` | `ntf.list_notifications` → `notifications_list_notifications` | `Notifications` |
| `soc.*` | 13 | `feed_*` | `soc.create_poll` → `feed_create_poll` | `Feed` |
| `audit.*` | 3 | `audit_*` | `audit.query_events` → `audit_query_events` | `Audit` |
| `construction.*` / `cns.*` | 17 | `construction_*` | `construction.validate_estimate_421pr` → `construction_validate_estimate_421pr` | `Construction` |
| `hotel.*` *(план)* | — | `hospitality_*` | `hotel.book_room` → `hospitality_book_room` | `Hospitality` |
| `aifina` *(забанен в `CanonicalToolRegistry.php:21`)* | 0 (бан) | `aifina_*` *(разблокирован при активном слоте `app:accounting`)* | Снятие regex-бана `aifina` в `CanonicalToolRegistry.php:21` для лицензированных мест `app:accounting` (`CF-22`) | `aifina` (`first_party_sibling`) |
