# Exact Migrations, Composer Manifests & Providers at `HEAD = 47ff495`

## 1. All Migration Files (`apps/*/database/migrations` & `packages/*/database/migrations`)

| Path | `$connection` | `MigrationDownGuard` | `SET LOCAL ROLE` | `FOR ALL` RLS | Created Tables / Schemas |
|---|---|---|---|---|---|
| `apps/ai/database/migrations/2026_07_01_000001_create_tenant_ai_llm_dispatch_guards_table.php` | `null/default` | YES | YES | no | `schema:ai | ai.ai_llm_dispatch_guards` |
| `apps/ai/database/migrations/2026_07_01_000002_create_tenant_ai_pxm_base_egress_tables.php` | `tenant_ai_pxm` | YES | YES | no | `schema:ai_pxm | ai_pxm.webhook_delivery_receipts` |
| `apps/ai/database/migrations/2026_07_03_000001_create_tenant_ai_host_tables_and_rls.php` | `null/default` | NO | NO | no | `ai.ai_agent_definitions_overlay, ai.ai_agent_runs_overlay, ai.ai_hitl_approval_overlays, ai.ai_pii_map, ai.ai_stream_events, ai.ai_taint_sessions, ai.ai_tool_dedupe, ai.ai_tool_policies` |
| `apps/ai/database/migrations/2026_07_03_000002_create_tenant_ai_agt_agentools_tables_and_rls.php` | `null/default` | NO | NO | no | `-` |
| `apps/ai/database/migrations/2026_07_05_000001_create_tenant_ai_run_delegations_table.php` | `null/default` | NO | NO | no | `ai.v_ai_run_delegations` |
| `apps/ai/database/migrations/2026_07_06_000001_create_tenant_ai_knk_and_persistent_hnsw_tables.php` | `null/default` | NO | NO | no | `-` |
| `apps/ai/database/migrations/2026_07_06_000002_create_tenant_ai_rag_bindings_and_catalog_mounts.php` | `null/default` | NO | NO | no | `ai.ai_catalog_mounts, ai.ai_rag_erasure_requests, ai.ai_rag_ingest_intents, ai.ai_rag_source_bindings` |
| `apps/ai/database/migrations/2026_09_06_000001_add_ai_pxm_construction_claim_send_locked_v1.php` | `tenant_ai_pxm` | YES | YES | no | `-` |
| `apps/ai/database/migrations/2026_12_01_000001_create_ai_catalog_mounts.php` | `null/default` | NO | NO | no | `ai.ai_catalog_mounts` |
| `apps/central/database/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php` | `control_plane` | YES | YES | no | `schema:identity, schema:provisioning` |
| `apps/central/database/migrations/2026_01_01_000002_wrap_tenant_postgres_catalog_tables.php` | `tenant_pg_catalog` | YES | YES | no | `provisioning.tenant_pg_clusters, provisioning.tenant_pg_control, provisioning.tenant_pg_lifecycle_operations, provisioning.tenant_pg_lifecycle_outbox, provisioning.tenant_pg_operations, provisioning.tenant_pg_provision_attempts, provisioning.tenant_pg_resources, provisioning.tenant_pg_templates` |
| `apps/central/database/migrations/2026_01_01_000010_create_control_plane_entitlements_tariffler_tables.php` | `control_plane` | YES | NO | no | `schema:entitlements, schema:ext` |
| `apps/central/database/migrations/2026_01_01_000011_create_control_plane_entitlements_host_tables.php` | `control_plane` | YES | NO | no | `cp_entitlement_epoch_heads, cp_entitlement_outbox, cp_entitlement_snapshots, cp_signing_keys, cp_vertical_catalog, trf_grant_freezes` |
| `apps/central/database/migrations/2026_01_01_000012_wire_entitlement_snapshot_runtime.php` | `control_plane` | YES | NO | no | `-` |
| `apps/central/database/migrations/2026_01_01_000013_allow_runtime_quota_wire_commands.php` | `control_plane` | YES | NO | no | `-` |
| `apps/central/database/migrations/2026_01_01_000020_create_control_plane_billing_billium_tables_and_rls.php` | `control_plane` | YES | YES | no | `schema:billing | billing.billium_document_delivery` |
| `apps/central/database/migrations/2026_01_01_000021_create_control_plane_tax_seller_profiles_table.php` | `control_plane` | YES | YES | no | `billing.cp_tax_seller_profiles` |
| `apps/central/database/migrations/2026_01_01_000022_create_control_plane_central_commerz_ord01_tables.php` | `control_plane` | YES | YES | no | `billing.cmz_billing_intents, billing.cmz_cart_placements, billing.cmz_fiscal_lines, billing.cmz_order_events, billing.cmz_order_groups, billing.cmz_orders, billing.cmz_refunds` |
| `apps/central/database/migrations/2026_01_01_000023_create_control_plane_aifina_cursors_and_reconciliation_tables.php` | `control_plane` | YES | YES | no | `billing.cp_aifina_export_cursors, billing.cp_aifina_facts, billing.cp_aifina_reconciliation_runs` |
| `apps/central/database/migrations/2026_07_01_000001_create_control_plane_ai_metering_tables.php` | `control_plane` | YES | YES | no | `schema:ai_metering | ai_metering.cllm_external_effect_intents, ai_metering.cllm_metering_records, ai_metering.cllm_policy_accounts, ai_metering.cllm_rate_cards, ai_metering.cllm_usage_receipts, ai_metering.cp_ai_budget_routes` |
| `apps/central/database/migrations/2026_07_01_000002_create_billable_feed_checkpoints.php` | `control_plane` | YES | NO | no | `entitlements.cp_billable_feed_checkpoints` |
| `apps/crm/database/migrations/2026_01_01_000002_create_tenant_org_and_rls_helpers.php` | `tenant_direct` | YES | YES | no | `schema:ext, schema:org | org.org_department_member_event_sequences, public.tenant_binding` |
| `apps/crm/database/migrations/2026_01_01_000003_allow_runtime_entitlement_cache_refresh.php` | `tenant_direct` | YES | YES | no | `-` |
| `apps/crm/database/migrations/2026_01_01_000003_create_tenant_access_dynamic_roles_and_quotas.php` | `null/default` | YES | YES | YES (BUG) | `schema:access | access.acc_active_role_sessions, access.acc_epoch_fence, access.acc_node_ancestors, access.acc_resource_acls, access.acc_role_permissions, access.acc_roles, access.acc_user_role_assignments` |
| `apps/crm/database/migrations/2026_01_01_000004_create_tenant_entity_quota_counters.php` | `tenant_direct` | YES | YES | no | `schema:access | access.acc_quota_counters` |
| `apps/crm/database/migrations/2026_01_01_000004_wrap_azguard_access_tables.php` | `tenant_direct` | YES | YES | YES (BUG) | `access.azg_audit_log, access.azg_panel_state, access.azg_permissions, access.azg_storage_state, access.azg_subject_revisions` |
| `apps/crm/database/migrations/2026_01_01_000005_wire_org_quota_custody.php` | `tenant_direct` | YES | YES | no | `-` |
| `apps/crm/database/migrations/2026_01_01_000006_add_org_directory_search_columns.php` | `tenant_direct` | YES | YES | no | `-` |
| `apps/crm/database/migrations/2026_01_01_000007_add_org_member_mutation_functions.php` | `tenant_direct` | YES | YES | no | `-` |
| `apps/crm/database/migrations/2026_01_01_000008_create_tenant_office_ops_calendar_tables.php` | `null/default` | YES | YES | YES (BUG) | `schema:office_ops` |
| `apps/crm/database/migrations/2026_01_01_000009_create_tenant_commerce_commerz_and_host_tables.php` | `tenant_direct` | YES | YES | YES (BUG) | `schema:commerce` |
| `apps/crm/database/migrations/2026_01_01_000009_create_tenant_office_ops_attendance_tables.php` | `null/default` | YES | YES | YES (BUG) | `-` |
| `apps/crm/database/migrations/2026_01_01_000010_create_tenant_vert_construction_17_tables_and_triggers.php` | `null/default` | YES | YES | no | `schema:vert_construction` |
| `apps/crm/database/migrations/2026_02_01_000001_align_vertical_registry_with_packman.php` | `null/default` | NO | NO | no | `-` |
| `apps/crm/database/migrations/2026_04_01_000001_create_crm_base_counterparties_and_pipelines.php` | `tenant_direct` | YES | YES | no | `schema:crm | crm.crm_companies, crm.crm_company_bank_accounts, crm.crm_company_requisites, crm.crm_contact_channels, crm.crm_contact_company, crm.crm_contacts, crm.crm_duplicate_candidates, crm.crm_entity_shares ...` |
| `apps/crm/database/migrations/2026_04_02_000001_create_crm_requests_leads_deals_and_relations.php` | `null/default` | YES | YES | no | `crm.crm_deal_contacts, crm.crm_deal_items, crm.crm_deal_quotes, crm.crm_deals, crm.crm_leads, crm.crm_relation_defs, crm.crm_relations, crm.crm_requests ...` |
| `apps/crm/database/migrations/2026_04_03_000001_create_crm_partitioned_timeline_inbox_and_rollups.php` | `tenant_direct` | YES | YES | no | `-` |
| `apps/crm/database/migrations/2026_04_04_000001_create_tasks_sys_wakeups_and_saved_views.php` | `tenant_direct` | YES | YES | YES (BUG) | `schema:tasks | tasks.sys_saved_view_scopes, tasks.sys_saved_views, tasks.sys_wakeups` |
| `apps/crm/database/migrations/2026_04_05_000001_create_tasks_core_projects_sprints_and_timelogs.php` | `null/default` | YES | YES | no | `tasks.tsk_checklist_items, tasks.tsk_projects, tasks.tsk_sprints, tasks.tsk_stages, tasks.tsk_task_coassignees, tasks.tsk_task_targets, tasks.tsk_task_types, tasks.tsk_task_watchers ...` |
| `apps/crm/database/migrations/2026_04_06_000001_create_tasks_dag_templates_and_recurrence.php` | `null/default` | YES | YES | YES (BUG) | `tasks.tsk_dependencies, tasks.tsk_recurrence_rules, tasks.tsk_template_children, tasks.tsk_templates` |
| `apps/crm/database/migrations/2026_04_07_000001_create_dynamic_processes_and_approvals.php` | `null/default` | YES | YES | YES (BUG) | `tasks.proc_approval_assignments, tasks.proc_approval_steps, tasks.proc_definitions, tasks.proc_drafts, tasks.proc_incidents, tasks.proc_instances, tasks.proc_steps, tasks.proc_templates ...` |
| `apps/crm/database/migrations/2026_04_08_000001_create_smart_processes_strategy_c_and_projections.php` | `null/default` | YES | YES | YES (BUG) | `-` |
| `apps/crm/database/migrations/2026_04_09_000001_create_crm_marketing_consent.php` | `pgsql` | NO | NO | no | `crm.marketing_consents, crm.marketing_delivery_intents, crm.marketing_suppressions` |
| `apps/crm/database/migrations/2026_04_09_000002_create_saved_view_commands.php` | `pgsql` | NO | NO | no | `tasks.sys_saved_view_commands` |
| `apps/crm/database/migrations/2026_04_09_000003_create_crm_quote_snapshots.php` | `pgsql` | NO | NO | no | `crm.crm_quote_snapshots` |
| `apps/crm/database/migrations/2026_12_01_000001_add_construction_estimate_validation_intent.php` | `null/default` | YES | YES | no | `-` |
| `apps/feed/database/migrations/2026_06_03_000001_create_social_sockit_panel_tables.php` | `pgsql` | NO | NO | no | `-` |
| `apps/feed/database/migrations/2026_06_03_000002_create_social_host_feed_polls_activity_and_rls.php` | `pgsql` | NO | NO | no | `-` |
| `apps/feed/database/migrations/2026_06_04_000001_create_audit_worm_partitioned_log_and_merkle_tables.php` | `pgsql` | NO | NO | no | `-` |
| `apps/feed/database/migrations/2026_06_06_000001_create_comms_erasure_jobs_and_receipts_tables.php` | `null/default` | NO | NO | no | `comms.msg_erasure_jobs, comms.msg_erasure_receipts` |
| `apps/feed/database/migrations/2026_06_06_000003_add_comms_worker_checkpoints.php` | `null/default` | NO | NO | no | `-` |
| `apps/files/database/migrations/2026_05_01_000001_create_vaulter_core_media_drive_documents_tables.php` | `pgsql` | YES | YES | YES (BUG) | `schema:files` |
| `apps/files/database/migrations/2026_05_01_000002_add_vaulter_core_concurrent_indexes.php` | `pgsql` | YES | NO | no | `-` |
| `apps/files/database/migrations/2026_05_02_000001_create_vaulter_closure_acl_refs_and_legal_holds.php` | `pgsql` | YES | YES | YES (BUG) | `-` |
| `apps/files/database/migrations/2026_05_03_000001_create_vaulter_collaboration_tables.php` | `pgsql` | YES | YES | no | `-` |
| `apps/files/database/migrations/2026_05_04_000001_create_vaulter_sheets_and_projection_tables.php` | `pgsql` | YES | YES | no | `-` |
| `apps/files/database/migrations/2026_05_05_000001_create_vaulter_editor_pro_tables.php` | `pgsql` | YES | YES | no | `-` |
| `apps/files/database/migrations/2026_05_06_000001_create_document_templates_and_render_jobs.php` | `pgsql` | YES | YES | YES (BUG) | `files.doc_render_jobs, files.doc_template_versions, files.doc_templates` |
| `apps/messenger/database/migrations/2026_06_01_000001_create_comms_chatom_three_spaces_tables.php` | `pgsql` | NO | NO | no | `-` |
| `apps/messenger/database/migrations/2026_06_01_000002_create_comms_host_msg_tables_and_rls.php` | `pgsql` | NO | NO | no | `-` |
| `apps/messenger/database/migrations/2026_06_02_000001_create_comms_entity_discussions_tables.php` | `null/default` | NO | NO | no | `-` |
| `apps/messenger/database/migrations/2026_06_05_000001_create_notifications_and_realtime_intents_tables.php` | `pgsql` | NO | NO | no | `-` |
| `apps/messenger/database/migrations/2026_06_06_000002_create_comms_outbound_webhooks_and_dlq_tables.php` | `null/default` | NO | NO | no | `comms.webhook_deliveries, comms.webhook_dlq, comms.webhook_subscriptions` |
| `packages/outbox/database/migrations/integration_schema_installer.php` | `null/default` | NO | NO | no | `schema:IF | IF` |

## 2. All `composer.json` Manifests (`packages/*`, `apps/*`, `modules/**`)

- **`apps/ai/composer.json`** -> name: `flexcrm/ai`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\AgentRuntime\\": "../../modules/ai/AgentRuntime/src/", "FlexCrm\\Modules\\ExternalEgress\\": "../../modules/ai/ExternalEgress/src/", "FlexCrm\\Modules\\KnowledgeRag\\": "../../modules/ai/KnowledgeRag/src/"}`
- **`apps/central/composer.json`** -> name: `flexcrm/central`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\AiMetering\\": "../../modules/central/AiMetering/src/", "FlexCrm\\Modules\\SaasBilling\\": "../../modules/central/SaasBilling/src/"}`
- **`apps/crm/composer.json`** -> name: `flexcrm/crm`, php: `^8.6`, psr-4: `{"App\\": "app/", "FlexCrm\\Modules\\TenantCommerce\\": "../../modules/crm/TenantCommerce/src/"}`
- **`apps/feed/composer.json`** -> name: `flexcrm/feed`, php: `^8.6`, psr-4: `{"FlexCrm\\Feed\\": "bootstrap/", "FlexCrm\\Modules\\Messenger\\": "../../modules/messenger/src/", "FlexCrm\\Modules\\Notifications\\": "../../modules/notifications/src/", "FlexCrm\\Modules\\Audit\\": "../../modules/audit/src/", "FlexCrm\\Modules\\Audit\\Application\\Webhooks\\": "../../modules/messenger/src/Application/Webhooks/", "FlexCrm\\Modules\\Messenger\\Application\\Erasure\\": "../../modules/feed/src/Application/Erasure/", "FlexCrm\\Modules\\Audit\\Infrastructure\\Webhooks\\": "../../modules/messenger/src/Infrastructure/Webhooks/", "FlexCrm\\Modules\\Messenger\\Infrastructure\\Erasure\\": "../../modules/feed/src/Infrastructure/Erasure/", "FlexCrm\\Modules\\Audit\\Presentation\\Http\\Webhooks\\": "../../modules/messenger/src/Presentation/Http/Webhooks/", "FlexCrm\\Modules\\Messenger\\Presentation\\Http\\Erasure\\": "../../modules/feed/src/Presentation/Http/Erasure/", "FlexCrm\\Modules\\Feed\\": "../../modules/feed/src/"}`
- **`apps/files/composer.json`** -> name: `flexcrm/files`, php: `^8.6`, psr-4: `{}`
- **`apps/messenger/composer.json`** -> name: `flexcrm/messenger`, php: `^8.6`, psr-4: `{"FlexCrm\\Messenger\\": "bootstrap/", "FlexCrm\\Modules\\Messenger\\": "../../modules/messenger/src/", "FlexCrm\\Modules\\Audit\\Application\\Webhooks\\": "../../modules/messenger/src/Application/Webhooks/", "FlexCrm\\Modules\\Audit\\Infrastructure\\Webhooks\\": "../../modules/messenger/src/Infrastructure/Webhooks/", "FlexCrm\\Modules\\Audit\\Presentation\\Http\\Webhooks\\": "../../modules/messenger/src/Presentation/Http/Webhooks/", "FlexCrm\\Modules\\Audit\\Domain\\": "../../modules/audit/src/Domain/", "FlexCrm\\Modules\\Audit\\Infrastructure\\Security\\": "../../modules/audit/src/Infrastructure/Security/"}`
- **`composer.json`** -> name: `flexcrm/workspace`, php: `>=8.4 <8.7`, psr-4: `{}`
- **`modules/ai/AgentRuntime/composer.json`** -> name: `flexcrm/agent-runtime`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\AgentRuntime\\": "src/"}`
- **`modules/ai/ExternalEgress/composer.json`** -> name: `flexcrm/external-egress`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\ExternalEgress\\": "src/"}`
- **`modules/ai/KnowledgeRag/composer.json`** -> name: `flexcrm/knowledge-rag`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\KnowledgeRag\\": "src/"}`
- **`modules/ai/McpHub/composer.json`** -> name: `flexcrm/mcp-hub`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\McpHub\\": "src/"}`
- **`modules/audit/composer.json`** -> name: `flexcrm/audit`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Audit\\": "src/"}`
- **`modules/central/AiMetering/composer.json`** -> name: `flexcrm/ai-metering`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\AiMetering\\": "src/"}`
- **`modules/central/SaasBilling/composer.json`** -> name: `flexcrm/saas-billing`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\SaasBilling\\": "src/"}`
- **`modules/crm/Attendance/composer.json`** -> name: `flexcrm/attendance-module`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Attendance\\": "src/"}`
- **`modules/crm/Calendar/composer.json`** -> name: `flexcrm/calendar-module`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Calendar\\": "src/"}`
- **`modules/crm/Crm/composer.json`** -> name: `flexcrm/crm-module`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Crm\\": "src/"}`
- **`modules/crm/DynamicProcesses/composer.json`** -> name: `flexcrm/dynamic-processes`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\DynamicProcesses\\": "src/"}`
- **`modules/crm/TenantCommerce/composer.json`** -> name: `flexcrm/tenant-commerce`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\TenantCommerce\\": "src/"}`
- **`modules/crm/VerticalHost/composer.json`** -> name: `flexcrm/vertical-host`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\VerticalHost\\": "src/"}`
- **`modules/feed/composer.json`** -> name: `flexcrm/company-feed`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Feed\\": "src/", "FlexCrm\\Modules\\Messenger\\Application\\Erasure\\": "src/Application/Erasure/", "FlexCrm\\Modules\\Messenger\\Infrastructure\\Erasure\\": "src/Infrastructure/Erasure/", "FlexCrm\\Modules\\Messenger\\Presentation\\Http\\Erasure\\": "src/Presentation/Http/Erasure/"}`
- **`modules/files/DocumentTemplates/composer.json`** -> name: `flexcrm/document-templates`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\DocumentTemplates\\": "src/"}`
- **`modules/files/DocumentVault/composer.json`** -> name: `flexcrm/document-vault`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\DocumentVault\\": "src/"}`
- **`modules/files/OfficeCollab/composer.json`** -> name: `flexcrm/office-collab`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\OfficeCollab\\": "src/"}`
- **`modules/files/Spreadsheets/composer.json`** -> name: `flexcrm/spreadsheets`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Spreadsheets\\": "src/"}`
- **`modules/messenger/composer.json`** -> name: `flexcrm/messenger`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Messenger\\": "src/", "FlexCrm\\Modules\\Audit\\Application\\Webhooks\\": "src/Application/Webhooks/", "FlexCrm\\Modules\\Audit\\Infrastructure\\Webhooks\\": "src/Infrastructure/Webhooks/", "FlexCrm\\Modules\\Audit\\Presentation\\Http\\Webhooks\\": "src/Presentation/Http/Webhooks/"}`
- **`modules/notifications/composer.json`** -> name: `flexcrm/notifications`, php: `^8.6`, psr-4: `{"FlexCrm\\Modules\\Notifications\\": "src/"}`
- **`modules/verticals/Construction/composer.json`** -> name: `flexcrm/construction`, php: `^8.6`, psr-4: `{"FlexCrm\\Verticals\\Construction\\": "src/"}`
- **`packages/kernel/composer.json`** -> name: `axiomasoft/flex-kernel`, php: `>=8.4 <8.7`, psr-4: `{"FlexChassis\\Kernel\\": "src/"}`
- **`packages/outbox/composer.json`** -> name: `axiomasoft/flex-outbox`, php: `^8.6`, psr-4: `{"FlexChassis\\Outbox\\": "src/"}`
- **`packages/runtime/composer.json`** -> name: `axiomasoft/flex-runtime`, php: `>=8.4 <8.7`, psr-4: `{"FlexChassis\\Runtime\\": "src/"}`
- **`packages/testing/composer.json`** -> name: `axiomasoft/flex-testing`, php: `>=8.4 <8.7`, psr-4: `{"FlexChassis\\Testing\\": "src/"}`
- **`packages/wire/composer.json`** -> name: `axiomasoft/flex-wire`, php: `^8.6`, psr-4: `{"FlexChassis\\Wire\\": "src/"}`

## 3. All `apps/*/bootstrap/providers.php`

### `apps/ai/bootstrap/providers.php`
```php
<?php

declare(strict_types=1);

use AgenToolsPlatform\Laravel\AgenToolsServiceProvider;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentRuntimeServiceProvider;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\AgentRuntimeServiceProvider as AgentMeteringServiceProvider;
use FlexCrm\Modules\ExternalEgress\Infrastructure\ExternalEgressServiceProvider;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\KnowledgeRagServiceProvider;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Proxyma\Laravel\ProxymaServiceProvider;

return [
    PackmanServiceProvider::class,
    PluginsServiceProvider::class,
    SchemaServiceProvider::class,
    ProxymaServiceProvider::class,
    ExternalEgressServiceProvider::class,
    AgenToolsServiceProvider::class,
    AgentMeteringServiceProvider::class,
    AgentRuntimeServiceProvider::class,
    McpHubServiceProvider::class,
    KnowledgeRagServiceProvider::class,
];

```

### `apps/central/bootstrap/providers.php`
```php
<?php

declare(strict_types=1);

use FlexCrm\Modules\AiMetering\Infrastructure\AiMeteringServiceProvider;
use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\AuthorityGrant;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\AccountOverrideService;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\SnapshotAuthorityGrants;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\GlobalIdentityServiceProvider;
use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;
use FlexCrm\Modules\SaasBilling\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Modules\SaasBilling\Infrastructure\Schedule\TarifflerDunningSyncBridge;
use Illuminate\Support\ServiceProvider;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;

$root = dirname(__DIR__, 3).'/modules/central';
spl_autoload_register(static function (string $class) use ($root): void {
    foreach (['Provisioning', 'GlobalIdentity', 'Entitlements', 'AiMetering', 'SaasBilling'] as $module) {
        $prefix = "FlexCrm\\Modules\\{$module}\\";
        if (str_starts_with($class, $prefix)) {
            $path = $root.'/'.$module.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($path)) {
                require_once $path;
            }
            return;
        }
    }
});

// Central composes the metering port with the existing account entitlement authority.
if (!class_exists(CentralAiMeteringAuthorityServiceProvider::class, false)) {
    final class CentralAiMeteringAuthorityServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->bind(TarifflerAuthority::class, static fn ($app) => new class(
                $app->make(CentralDatabase::class), $app->make(SnapshotAuthorityGrants::class), $app->make(AuthorityContext::class),
            ) implements TarifflerAuthority {
                public function __construct(
                    private readonly CentralDatabase $database,
                    private readonly SnapshotAuthorityGrants $grants,
                    private readonly AuthorityContext $context,
                ) {}

                public fu
```

### `apps/crm/bootstrap/providers.php`
```php
<?php

declare(strict_types=1);

use App\Tenancy\TenantRuntimeServiceProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AccessControlServiceProvider;
use FlexCrm\Modules\Attendance\Infrastructure\AttendanceServiceProvider;
use FlexCrm\Modules\Calendar\Infrastructure\CalendarServiceProvider;
use FlexCrm\Modules\Crm\Infrastructure\Providers\CrmBaseServiceProvider;
use FlexCrm\Modules\Crm\Infrastructure\Providers\CrmSalesServiceProvider;
use FlexCrm\Modules\Crm\Infrastructure\Providers\CrmTimelineServiceProvider;
use FlexCrm\Modules\Crm\Presentation\Http\Routes\CrmApiServiceProvider;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers\DynamicProcessesServiceProvider;
use FlexCrm\Modules\DynamicProcesses\Infrastructure\Providers\SmartProcessesServiceProvider;
use FlexCrm\Modules\OrgStructure\Infrastructure\OrgStructureServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksAdvancedServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksCoreServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\WakeupAndViewsServiceProvider;
use FlexCrm\Modules\Tasks\Presentation\Http\Routes\SavedViewRoutesServiceProvider;
use FlexCrm\Modules\TenantCommerce\Infrastructure\TenantCommerceServiceProvider;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalHostServiceProvider;
use FlexCrm\Verticals\Construction\Infrastructure\ConstructionServiceProvider;
use Tenant\Laravel\TenantServiceProvider;

// The scaffold's lockfile has no App namespace mapping.
require_once dirname(__DIR__).'/app/Tenancy/TenantRuntimeServiceProvider.php';
require_once dirname(__DIR__).'/app/Http/Middleware/EnsureFeatureLicensed.php';
require_once dirname(__DIR__, 3).'/modules/crm/OrgStructure/src/Infrastructure/OrgStructureServiceProvider.php';
require_once dirname(__DIR__, 3).'/modules/crm/AccessControl/src/Infrastructure/AccessControlServiceProvider.php';

require_once dirname(__DIR__, 3).'/modules/crm/Tasks/src/Infrastructure/Providers/WakeupAndViewsServiceProvider.php';
require_once dirname(__DIR__, 3).'/modules/crm/Tasks/src/Infrastructure/Providers/TasksCoreServiceProvider.php';
require_once dirname(__DIR__, 3).'/modules/crm/Tasks/src/Infrastructure/Providers/TasksAdvancedServiceProvider.php';

spl_autoload_register(static function (string $class): void {
    foreach (['Attendance', 'Calendar', 'Crm', 'DynamicProcesses', 'Tasks', 'VerticalHost'] as $module) {
        $prefix = 'FlexCrm\\Modules\\'.$module.'\\';
        if (str_start
```

### `apps/feed/bootstrap/providers.php`
```php
<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use FlexCrm\Feed\FeedFeaturesServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\EventsAuditServiceProvider;
use FlexCrm\Modules\Feed\CompanyFeedServiceProvider;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\Providers\CompanyFeedServiceProvider as FeedInfrastructureServiceProvider;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\SocKitBindings;
use FlexCrm\Modules\Feed\Presentation\Http\FeedPrincipal;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Http\Request;

app()->bindIf(FeedPrincipal::class, static fn (): FeedPrincipal => new FeedPrincipal(
    static function (Request $request): ?FeedAccess {
        $admitted = $request->attributes->get(MessengerAccess::class);

        return $admitted instanceof MessengerAccess
            ? new FeedAccess($admitted->scope, $admitted->capabilities, $admitted->wireClaims)
            : null;
    },
));

return [
    CompanyFeedServiceProvider::class,
    FeedInfrastructureServiceProvider::class,
    SocKitBindings::class,
    EventsAuditServiceProvider::class,
    ChatomServiceProvider::class,
    AttachmentsServiceProvider::class,
    PollServiceProvider::class,
    VoiceMessageServiceProvider::class,
    FeedFeaturesServiceProvider::class,
];

```

### `apps/files/bootstrap/providers.php`
```php
<?php

declare(strict_types=1);

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentAclAndHoldServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\AclReadConnection;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Providers\EditorProServiceProvider;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Providers\OfficeCollabServiceProvider;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTariffRevocations;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SheetTenantTransactions;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SignedSheetEntitlements;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionRepository;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Providers\SpreadsheetsServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Packman\PackmanServiceProvider;
use Vaulter\AzGuard\VaulterAzGuardServiceProvider;
use Vaulter\Collaboration\VaulterCollaborationServiceProvider;
use Vaulter\Documents\VaulterDocumentsServiceProvider;
use Vaulter\EditorPro\Review\EditorProReviewServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Sheets\VaulterSheetsServiceProvider;
use Vaulter\VaulterServiceProvider;
use Vaulter\Webhooks\VaulterWebhooksServiceProvider;

spl_autoload_register(static function (string $class): void {
    foreach (['OfficeCollab', 'Spreadsheets', 'DocumentTemplates'] as $module) {
        $prefix = 'FlexCrm\\Modules\\'.$module.'\\';
        if (str_starts_with($class, $prefix)) {
            $path = dirname(__DIR__, 3).'/modules/fil
```

### `apps/messenger/bootstrap/providers.php`
```php
<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Messenger\MessengerFeaturesServiceProvider;
use FlexCrm\Modules\Audit\Infrastructure\Security\AuditActiveSession;
use FlexCrm\Modules\Audit\Infrastructure\Security\PgAuditEpochFence;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use FlexCrm\Modules\Messenger\EntityDiscussionsServiceProvider;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\FlexCrmChannelNamer;
use FlexCrm\Modules\Messenger\MessengerServiceProvider;
use FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationsServiceProvider;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\NotificationWireAdmission;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Laravel\Reverb\ApplicationManagerServiceProvider;
use Laravel\Reverb\ReverbServiceProvider;

app()->singleton(FlexCrmChannelNamer::class, static fn (Application $app) => new FlexCrmChannelNamer(
    $app->make(TenantContext::class), static function (string $space, string $channel) use ($app): ?int {
        $versions = $app->make(ChannelVersions::class);
        if ($app->make('db')->connection('pgsql')->transactionLevel() === 1) {
            return $versions->current($space, $channel);
        }
        $access = $app->bound('request')
            ? $app->make('request')->attributes->get(MessengerAccess::class)
            : null;

        return $access instanceof MessengerAccess
            ? $app->make(MessengerTransaction::class)->run($access->scope, fn () => $versions->current($space, $channel))
            : null;
    },
));
app()->alias(FlexCrmChannelNamer::class, RealtimeChannelNames::class);
app()->booting(static fn (Application $app) => $app->alias(FlexCrmChannelNamer
```

