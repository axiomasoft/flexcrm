<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Lint;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Bijective identifier & architecture naming linter (ADR-N08, ADR-N09, ADR-N10,
 * CF-03, CF-04, CF-05, CF-07, CF-09, CF-10, CF-12).
 *
 * Supports:
 * - `--strict` mode (0 exemptions; enforced in Phase 04+)
 * - Default ratchet mode with explicit per-rule/per-path Phase 03–04 legacy debt
 *   registry bound to target cards (E3.1 / E4.3 / E4.4 / E4.5), ensuring zero
 *   new naming violations can enter the repository.
 */
final readonly class NamingLintRunner
{
    public const string RULE_INTERFACE_SUFFIX = 'NL-CF04-INTERFACE-SUFFIX';
    public const string RULE_SCENARIO_SUFFIX = 'NL-CF05-SCENARIO-SUFFIX';
    public const string RULE_WIRE_HEADER = 'NL-CF10-WIRE-HEADER';
    public const string RULE_PG_GUC = 'NL-CF07-PG-GUC';
    public const string RULE_MCP_NAME = 'NL-CF09-MCP-NAME';
    public const string RULE_COMPOSER_NAME = 'NL-CF03-COMPOSER-NAME';
    public const string RULE_MODULE_LAYOUT = 'NL-ADR08-MODULE-LAYOUT';

    public const string MCP_NAME_PATTERN = '/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/';

    /** @var list<string> */
    public const array BANNED_MCP_PREFIXES = ['soc_', 'comms_', 'tsk_', 'cns_', 'att_'];

    /** @var list<string> */
    public const array BANNED_PG_GUCS = [
        'app.tenant_id',
        'app.company_id',
        'app.current_actor_id',
        'app.account_id',
        'app.current_company_id',
        'app.actor_id',
        'app.company_mode',
        'app.visible_company_ids',
        'app.active_role_id',
        'app.fsm_guard_token',
        'app.sp_stage_guard_token',
    ];

    /** @var list<string> */
    public const array CANONICAL_CELLS = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];

    /**
     * SDK marker contracts explicitly permitted by S02.5 §5.1.
     *
     * @var array<string, true>
     */
    private const array ALLOWED_SDK_CONTRACT_INTERFACES = [
        'packages/sdk/src/VerticalModuleContract.php' => true,
        'packages/sdk/src/FederatedModuleContract.php' => true,
    ];

        /**
     * Exact file-pinned, count-capped Phase 03-04 legacy debt registry bound to target
     * refactor cards (E3.1 / E4.3 / E4.4 / E4.5). Any new violation in any file or exceeding
     * max_count fails immediately even outside --strict mode. Zero packages/* debt allowed.
     *
     * @var array<string, array{target_card: string, max_count: int}>
     */
    public const array LEGACY_DEBT_REGISTRY = [
'NL-ADR08-MODULE-LAYOUT|modules/audit' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-ADR08-MODULE-LAYOUT|modules/feed' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-ADR08-MODULE-LAYOUT|modules/messenger' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-ADR08-MODULE-LAYOUT|modules/notifications' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/ai/AgentRuntime/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/ai/ExternalEgress/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/ai/KnowledgeRag/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/ai/McpHub/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/audit/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/central/AiMetering/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/central/SaasBilling/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/crm/Attendance/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/crm/Calendar/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/crm/Crm/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/crm/DynamicProcesses/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/crm/TenantCommerce/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/crm/VerticalHost/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/feed/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/files/DocumentTemplates/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/files/DocumentVault/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/files/OfficeCollab/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/files/Spreadsheets/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/messenger/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/notifications/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF03-COMPOSER-NAME|modules/verticals/Construction/composer.json' => ['target_card' => 'E3.1', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/AgentRuntime/src/Application/Ports/ToolPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/AgentRuntime/src/Contracts/AiMeteringPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/AgentRuntime/src/Contracts/SmetaHostPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/AgentRuntime/src/Infrastructure/Metering/MeteringWirePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/ExternalEgress/src/Contracts/GovernedEgressPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/ExternalEgress/src/Contracts/SubmissionReconcilePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/ExternalEgress/src/Contracts/UkepSignatureVerifierPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/ai/ExternalEgress/src/Contracts/WebhookEgressPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/audit/src/Contracts/EventPublisherPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/AccountOverrideRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/CanonicalizerPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/CapacityQuotaRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/CatalogRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/DeadlinePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/EntitlementEvaluationPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/FiniteGrantPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/PolicyEpochPublisherPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/SeatQuotaRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/SnapshotFailurePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/SnapshotPolicyPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/SnapshotRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/SnapshotSignerPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/SnapshotWireAuthorityPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/StorageGaugeRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Application/Ports/VerticalSlotRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Entitlements/src/Contracts/BillableWindowClosurePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/ClockPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/IdGeneratorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/IdentityEventPublisherPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/IdentityRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/ImpersonationRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/InvitationRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/MembershipRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/PasswordHasherPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/PasswordResetDeliveryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/PasswordResetRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/PersonalAccessTokenRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/RevocationNotifierPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/RevocationRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/SessionRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/TransactionManagerPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/TwoFactorProviderPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/GlobalIdentity/src/Application/Ports/TwoFactorRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Provisioning/src/Application/Ports/ClusterPlacementRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Provisioning/src/Application/Ports/FleetMigrationRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Provisioning/src/Application/Ports/TemplateCatalogRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Provisioning/src/Application/Ports/TemplateDbaPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Provisioning/src/Application/Ports/TenantDatabaseProvisionerPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Provisioning/src/Application/Ports/TenantMigrationTargetPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/Provisioning/src/Contracts/EntitlementSeedingPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/Account62ReconciliationPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/AiFinaExportPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/BillingOperationPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/FinancialAdmissionPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/PiiCipherPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/RlsContextScopePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/SubscriptionSchedulePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/central/SaasBilling/src/Contracts/UsageRelayPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/AccessAuthorityQueryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/AccessCommandStorePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/AccessOutboxPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/ActiveRoleSessionRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/AuditLogRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/EpochFenceRevalidatorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/ResourceAclRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/RoleAssignmentRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Application/Ports/RoleRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Contracts/AccessPipelinePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Contracts/AuthorityWriteRootPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Contracts/DynamicPermissionRegistrarPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/AccessControl/src/Contracts/FieldPolicyEnforcerPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Attendance/src/Contracts/AbsencePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Attendance/src/Contracts/AttendanceQueryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Attendance/src/Contracts/TimesheetExportPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Calendar/src/Contracts/CalendarQueryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Calendar/src/Contracts/MeetingPairPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Calendar/src/Contracts/ResourceBookingPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Application/Analytics/Ports/ActivityRollupPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Application/Timeline/Ports/TimelineReaderPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Application/Timeline/Ports/TimelineRelatedRecordsPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Application/Wakeups/Ports/RelationsSweepPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Contracts/MeetingActivitySyncPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Contracts/PairedCalendarEventPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Contracts/QuoteSnapshotPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Contracts/QuoteSyncPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Contracts/StageTransitionPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Crm/src/Contracts/TimelineWriterPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/DynamicProcesses/src/Contracts/CustomFieldValidatorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/DynamicProcesses/src/Contracts/DynamicProcessesVerticalRegistryContract.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/DynamicProcesses/src/Contracts/SafeExprEvaluatorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/DynamicProcesses/src/Contracts/SmartProcessRegistryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/DynamicProcesses/src/Contracts/VerticalSmartProcessRegistryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/DynamicProcesses/src/Contracts/WorkflowRuntimePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/DynamicProcesses/src/Contracts/WorkflowSignalPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/CompanyRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/ControlPlaneSessionClientPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/CustodyEffectStorePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/CustodyIntentPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/DepartmentMemberRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/DepartmentRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/IdentityWireGatewayPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgCachePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgDirectoryRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgDirectoryWriterPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgInvitationRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgMemberRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgOutboxPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgSettingsRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgTransactionPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OrgUserRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/OverQuotaFreezeRepositoryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/ProfileLookupPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/SearchExtensionRegistryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/SettingManifestDefaultsPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/SettingsCachePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/SettingsCipherPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Application/Ports/UuidGeneratorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/AccessProofContract.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/CompanyTreeServiceInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/DepartmentTreeServiceInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/OrgMutationPolicyInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/OrgSettingsCascadeInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/Search/GlobalSearchProviderInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/Search/SearchReadProjectorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/SignedSnapshotVerifierInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/OrgStructure/src/Contracts/UuidGeneratorInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Application/SavedView/SavedViewVisibilityPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Application/Task/Ports/TaskStateMachinePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Application/Wakeup/WakeupLeasePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Application/Wakeup/WakeupWireCommandPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Contracts/SavedViewCompilerPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Contracts/TargetMetadataResolverContract.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Contracts/TasksVerticalRegistryContract.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Contracts/WakeupHandlerInterface.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Contracts/WakeupPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/Tasks/src/Domain/Template/BusinessCalendarContract.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/TenantCommerce/src/Contracts/FxSnapshotPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/TenantCommerce/src/Contracts/QuoteDealSyncPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/TenantCommerce/src/Contracts/TenantCommercePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/VerticalHost/src/Contracts/VerticalExportPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/VerticalHost/src/Contracts/VerticalLifecyclePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/VerticalHost/src/Contracts/VerticalModuleContract.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/crm/VerticalHost/src/Contracts/VerticalTombstoneResolverPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/feed/src/Application/Ports/ReminderWakeupPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/feed/src/Contracts/CompanyFeedStorePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/feed/src/Contracts/FeedGroupStoragePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/feed/src/Contracts/FeedStreamQueryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/DocumentTemplates/src/Contracts/DocumentTemplatePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/OfficeCollab/src/Contracts/DocxArchiveGuardPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/OfficeCollab/src/Contracts/DocxExchangePort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/OfficeCollab/src/Contracts/PermissionVersionBumpPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Contracts/SheetProjectionReaderPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Domain/Command/SheetCommandCalculatorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Domain/Command/SheetCommandParserPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Domain/Command/SheetDocumentMutationPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Domain/Command/SheetLockedMutationPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Domain/Shared/CanonicalJsonPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Domain/Shared/IdleTransactionPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/files/Spreadsheets/src/Domain/Shared/UniqueIdGeneratorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/notifications/src/Contracts/RealtimePublisherPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/verticals/Construction/src/Contracts/ConstructionQueryPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/verticals/Construction/src/Contracts/IntercompanyMirrorPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF04-INTERFACE-SUFFIX|modules/verticals/Construction/src/Contracts/KsActSigningPort.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF05-SCENARIO-SUFFIX|modules/crm/Attendance/src/Application/DaySessionCommandHandler.php' => ['target_card' => 'E4.4', 'max_count' => 1],
        'NL-CF07-PG-GUC|apps/crm/database/migrations/2026_04_02_000001_create_crm_requests_leads_deals_and_relations.php' => ['target_card' => 'E4.5', 'max_count' => 1],
        'NL-CF07-PG-GUC|apps/crm/database/migrations/2026_04_07_000001_create_dynamic_processes_and_approvals.php' => ['target_card' => 'E4.5', 'max_count' => 1],
        'NL-CF07-PG-GUC|modules/crm/DynamicProcesses/src/Application/SmartProcess/Services/StageTransitioner.php' => ['target_card' => 'E4.5', 'max_count' => 1],
        'NL-CF09-MCP-NAME|contracts/ai/knowledge-mcp-tools.json' => ['target_card' => 'E4.3', 'max_count' => 3],
        'NL-CF09-MCP-NAME|contracts/ai/wave15-vertical-mcp.json' => ['target_card' => 'E4.3', 'max_count' => 42],
        'NL-CF09-MCP-NAME|contracts/api/v1/mcp-catalog.generated.json' => ['target_card' => 'E4.3', 'max_count' => 133],
        'NL-CF09-MCP-NAME|contracts/comms/mcp-tools.json' => ['target_card' => 'E4.3', 'max_count' => 30],
        'NL-CF09-MCP-NAME|contracts/crm/mcp-tools.json' => ['target_card' => 'E4.3', 'max_count' => 31],
        'NL-CF09-MCP-NAME|contracts/crm/tenant-commerce-mcp.json' => ['target_card' => 'E4.3', 'max_count' => 8],
        'NL-CF09-MCP-NAME|contracts/files/mcp-tools.json' => ['target_card' => 'E4.3', 'max_count' => 14],
        'NL-CF10-WIRE-HEADER|apps/central/config/cors.php' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/ai/proxyma-wire.json' => ['target_card' => 'E4.3', 'max_count' => 11],
        'NL-CF10-WIRE-HEADER|contracts/ai/wire-proxyma-webhook.json' => ['target_card' => 'E4.3', 'max_count' => 11],
        'NL-CF10-WIRE-HEADER|contracts/ai/wire.json' => ['target_card' => 'E4.3', 'max_count' => 11],
        'NL-CF10-WIRE-HEADER|contracts/api/v1/openapi.json' => ['target_card' => 'E4.3', 'max_count' => 32],
        'NL-CF10-WIRE-HEADER|contracts/api/v1/paths/access.yaml' => ['target_card' => 'E4.3', 'max_count' => 3],
        'NL-CF10-WIRE-HEADER|contracts/api/v1/paths/auth-tokens.yaml' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/api/v1/paths/org.yaml' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/api/v1/paths/search.yaml' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/central/wire-ai-metering.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/central/wire/entitlements.schema.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/central/wire/identity.schema.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/central/wire/provisioning.schema.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/central/wire/quotas.schema.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/comms/wire.json' => ['target_card' => 'E4.3', 'max_count' => 11],
        'NL-CF10-WIRE-HEADER|contracts/crm/attendance-openapi.yaml' => ['target_card' => 'E4.3', 'max_count' => 16],
        'NL-CF10-WIRE-HEADER|contracts/crm/construction-openapi.yaml' => ['target_card' => 'E4.3', 'max_count' => 18],
        'NL-CF10-WIRE-HEADER|contracts/crm/wire-wakeups.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/crm/wire/access.schema.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|contracts/crm/wire/org.schema.json' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|modules/ai/ExternalEgress/src/Application/DeliverWebhookHandler.php' => ['target_card' => 'E4.3', 'max_count' => 9],
        'NL-CF10-WIRE-HEADER|modules/ai/ExternalEgress/src/Infrastructure/Proxyma/WebhookProxymaTransport.php' => ['target_card' => 'E4.3', 'max_count' => 2],
        'NL-CF10-WIRE-HEADER|modules/central/GlobalIdentity/src/Presentation/IdentityController.php' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|modules/central/Provisioning/src/Presentation/Http/ProvisionAccountRequest.php' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|modules/crm/AccessControl/src/Presentation/Http/Controllers/SwitchRoleController.php' => ['target_card' => 'E4.3', 'max_count' => 2],
        'NL-CF10-WIRE-HEADER|modules/crm/AccessControl/src/Presentation/Http/Middleware/EnforceActiveRoleConsistency.php' => ['target_card' => 'E4.3', 'max_count' => 2],
        'NL-CF10-WIRE-HEADER|modules/crm/AccessControl/src/Presentation/Http/Resources/AccessResource.php' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|modules/crm/OrgStructure/src/Presentation/Http/Requests/OrgCommand.php' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|modules/feed/src/Infrastructure/Erasure/EraseSubjectWireEndpoint.php' => ['target_card' => 'E4.3', 'max_count' => 1],
        'NL-CF10-WIRE-HEADER|modules/messenger/src/Application/Webhooks/Actions/DeliverOutboundWebhookJob.php' => ['target_card' => 'E4.3', 'max_count' => 6],
    ];

    /**
     * Lints a full repository or fixture directory.
     *
     * @param ?list<string> $targetPaths Optional list of repo-relative files/dirs to scan
     * @param ?array<string, array{target_card: string, max_count: int}> $debtRegistry
     * @return array{
     *   ok: bool,
     *   strict: bool,
     *   scanned_files: int,
     *   violations: list<array{rule: string, path: string, line: int, message: string, symbol?: string}>,
     *   ratcheted: list<array{rule: string, path: string, line: int, message: string, target_card: string, symbol?: string}>,
     * }
     */
    #[\NoDiscard]
    public function run(
        string $rootDir,
        bool $strict = false,
        ?array $targetPaths = null,
        ?array $debtRegistry = null,
    ): array {
        $root = rtrim(realpath($rootDir) ?: $rootDir, '/');
        $activeDebt = $strict ? [] : ($debtRegistry ?? self::LEGACY_DEBT_REGISTRY);

        $allViolations = [];
        $scannedFiles = 0;

        // 1. Module layout check (ADR-N08): flat modules/<slug> directories vs 2-level modules/<cell>/<Module>
        if ($targetPaths === null) {
            foreach ($this->checkModuleLayout($root) as $layoutViolation) {
                $allViolations[] = $layoutViolation;
            }
        }

        // 2. Gather files to scan
        $roots = $targetPaths ?? ['packages', 'modules', 'apps', 'contracts'];
        $files = $this->collectFiles($root, $roots);

        foreach ($files as $relativePath) {
            $fullPath = $root.'/'.$relativePath;
            if (! is_file($fullPath) || ! is_readable($fullPath)) {
                continue;
            }
            $content = file_get_contents($fullPath);
            if (! is_string($content)) {
                continue;
            }
            ++$scannedFiles;

            foreach ($this->lintFileContent($relativePath, $content) as $violation) {
                $allViolations[] = $violation;
            }
        }

        // 3. Partition violations into active failures vs count-capped ratcheted legacy debt
        $failures = [];
        $ratcheted = [];
        /** @var array<string, int> $consumed */
        $consumed = [];

        foreach ($allViolations as $violation) {
            $key = $violation['rule'].'|'.$violation['path'];
            $entry = $activeDebt[$key] ?? null;
            if ($entry !== null) {
                $used = $consumed[$key] ?? 0;
                if ($used < $entry['max_count']) {
                    $consumed[$key] = $used + 1;
                    $ratcheted[] = $violation + ['target_card' => $entry['target_card']];

                    continue;
                }
            }
            $failures[] = $violation;
        }

        usort(
            $failures,
            static fn (array $a, array $b): int => [$a['path'], $a['line'], $a['rule'], $a['message']] <=> [$b['path'], $b['line'], $b['rule'], $b['message']],
        );
        usort(
            $ratcheted,
            static fn (array $a, array $b): int => [$a['path'], $a['line'], $a['rule'], $a['message']] <=> [$b['path'], $b['line'], $b['rule'], $b['message']],
        );

        return [
            'ok' => $failures === [],
            'strict' => $strict,
            'scanned_files' => $scannedFiles,
            'violations' => $failures,
            'ratcheted' => $ratcheted,
        ];
    }

    /**
     * Lints a single file's contents using its repo-relative path.
     *
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    #[\NoDiscard]
    public function lintFileContent(string $relativePath, string $content): array
    {
        $path = ltrim(str_replace('\\', '/', $relativePath), '/');
        $violations = [];

        if (str_ends_with($path, '/composer.json') || $path === 'composer.json') {
            return $this->lintComposerJson($path, $content);
        }

        if (str_ends_with($path, '.json') && str_contains(strtolower($path), 'mcp')) {
            return $this->lintMcpJson($path, $content);
        }

        if (str_ends_with($path, '.php')) {
            array_push($violations, ...$this->lintPhpContent($path, $content));
        }

        // Check Wire headers and PG GUC in PHP, SQL, YAML, and JSON contract files (skipping tests)
        if (! $this->isTestPath($path) && preg_match('/\.(?:php|sql|ya?ml|json)\z/i', $path) === 1) {
            array_push($violations, ...$this->lintWireHeaders($path, $content));
            // Ring-0 neutral chassis packages (S17) cannot embed product-prefixed `flexcrm.*` defaults
            if (! $this->isNeutralChassisPath($path)) {
                array_push($violations, ...$this->lintPgGucs($path, $content));
            }
        }

        return $violations;
    }

    /**
     * Validates an individual MCP tool name against CF-09.
     *
     * @return ?string Error message if invalid, or null when canonical
     */
    #[\NoDiscard]
    public function validateMcpToolName(string $name): ?string
    {
        if (str_contains($name, '.')) {
            return sprintf('MCP tool name "%s" must not contain dots (CF-09).', $name);
        }

        if (preg_match(self::MCP_NAME_PATTERN, $name) !== 1) {
            return sprintf(
                'MCP tool name "%s" must match ^(?!mcp__)[a-z][a-z0-9_]{2,63}$ (CF-09).',
                $name,
            );
        }

        foreach (self::BANNED_MCP_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return sprintf(
                    'MCP tool name "%s" uses banned cryptic prefix "%s" (CF-09).',
                    $name,
                    $prefix,
                );
            }
        }

        return null;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function checkModuleLayout(string $root): array
    {
        $modulesDir = $root.'/modules';
        if (! is_dir($modulesDir)) {
            return [];
        }

        $allowedTopDirs = array_fill_keys([...self::CANONICAL_CELLS, 'verticals'], true);
        $violations = [];
        $entries = scandir($modulesDir);
        if (! is_array($entries)) {
            return [];
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $modulesDir.'/'.$entry;
            if (! is_dir($full)) {
                continue;
            }
            $hasDirectSrc = is_dir($full.'/src');
            if (! isset($allowedTopDirs[$entry]) || $hasDirectSrc) {
                $violations[] = [
                    'rule' => self::RULE_MODULE_LAYOUT,
                    'path' => 'modules/'.$entry,
                    'line' => 1,
                    'message' => sprintf(
                        'Flat 1-level module directory "modules/%s" violates ADR-N08; move to 2-level "modules/<cell>/<Module>/".',
                        $entry,
                    ),
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintPhpContent(string $path, string $content): array
    {
        $violations = [];

        if ($this->isTestPath($path)) {
            return [];
        }

        $lines = preg_split('/\R/', $content) ?: [];

        // 1. CF-04: Interface suffixes (*Port / *Interface / *Contract) in packages/sdk/src/, modules/**, modules/verticals/**
        $checkInterfaceSuffix = (
            str_starts_with($path, 'packages/sdk/src/')
            || str_starts_with($path, 'modules/')
        ) && ! isset(self::ALLOWED_SDK_CONTRACT_INTERFACES[$path]);

        if ($checkInterfaceSuffix) {
            foreach ($lines as $idx => $lineText) {
                if (preg_match('/^\s*interface\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $lineText, $m) === 1) {
                    $iface = $m[1];
                    if (preg_match('/(?:Port|Interface|Contract)\z/', $iface) === 1) {
                        $violations[] = [
                            'rule' => self::RULE_INTERFACE_SUFFIX,
                            'path' => $path,
                            'line' => $idx + 1,
                            'symbol' => $iface,
                            'message' => sprintf(
                                'Interface "%s" uses forbidden suffix (*Port/*Interface/*Contract) under %s (CF-04); use a pure role name.',
                                $iface,
                                str_starts_with($path, 'packages/sdk/') ? 'packages/sdk/src' : 'modules/**',
                            ),
                        ];
                    }
                }
            }
        }

        // 2. CF-05: Scenario suffixes (*Operation, *CommandHandler, *QueryHandler) in modules/**/Application/**
        $isModuleApplication = str_starts_with($path, 'modules/') && str_contains($path, '/Application/');
        if ($isModuleApplication) {
            foreach ($lines as $idx => $lineText) {
                if (preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*class\s+([A-Za-z_][A-Za-z0-9_]*)\b/', $lineText, $m) === 1) {
                    $className = $m[1];
                    if (preg_match('/(?:Operation|CommandHandler|QueryHandler)\z/', $className) === 1) {
                        $violations[] = [
                            'rule' => self::RULE_SCENARIO_SUFFIX,
                            'path' => $path,
                            'line' => $idx + 1,
                            'symbol' => $className,
                            'message' => sprintf(
                                'Application scenario class "%s" uses forbidden suffix (*Operation/*CommandHandler/*QueryHandler) (CF-05); use *Action, *Query, or *Service.',
                                $className,
                            ),
                        ];
                    }
                }
            }
        }

        // 3. CF-09: MCP tool names in #[ExposeMcp(...)] and #[McpTool(...)] attributes
        if (preg_match_all('/#\[\s*(?:\\\\?[A-Za-z0-9_\\\\]+\\\\)?(?:ExposeMcp|McpTool)\s*\(\s*(?:name\s*:\s*)?[\'"]([^\'"]+)[\'"]/', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$toolName, $offset]) {
                $err = $this->validateMcpToolName($toolName);
                if ($err !== null) {
                    $violations[] = [
                        'rule' => self::RULE_MCP_NAME,
                        'path' => $path,
                        'line' => substr_count(substr($content, 0, $offset), "\n") + 1,
                        'symbol' => $toolName,
                        'message' => $err,
                    ];
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintWireHeaders(string $path, string $content): array
    {
        $violations = [];
        if (preg_match_all('/\b(X-FlexCrm-[A-Za-z0-9-]+|X-Flex-Wire-[A-Za-z0-9-]+)\b/i', $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$header, $offset]) {
                $violations[] = [
                    'rule' => self::RULE_WIRE_HEADER,
                    'path' => $path,
                    'line' => substr_count(substr($content, 0, $offset), "\n") + 1,
                    'symbol' => $header,
                    'message' => sprintf(
                        'Deprecated Wire header "%s" is forbidden (CF-10); use canonical "FlexCrm-*" without "X-".',
                        $header,
                    ),
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintPgGucs(string $path, string $content): array
    {
        $violations = [];
        $pattern = '/(?<![A-Za-z0-9_.])('
            .implode('|', array_map(static fn (string $g): string => preg_quote($g, '/'), self::BANNED_PG_GUCS))
            .')(?![A-Za-z0-9_])/';

        if (preg_match_all($pattern, $content, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$guc, $offset]) {
                $violations[] = [
                    'rule' => self::RULE_PG_GUC,
                    'path' => $path,
                    'line' => substr_count(substr($content, 0, $offset), "\n") + 1,
                    'symbol' => $guc,
                    'message' => sprintf(
                        'Legacy PG GUC "%s" is forbidden (CF-07); use canonical "flexcrm.*" GUC registry.',
                        $guc,
                    ),
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintMcpJson(string $path, string $content): array
    {
        $decoded = json_decode($content, true);
        if (! is_array($decoded)) {
            return [];
        }

        $violations = [];
        $tools = $decoded['tools'] ?? (array_is_list($decoded) ? $decoded : []);
        if (! is_array($tools)) {
            return [];
        }

        foreach ($tools as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }
            $err = $this->validateMcpToolName($name);
            if ($err !== null) {
                $pos = strpos($content, '"'.$name.'"');
                $line = $pos !== false ? substr_count(substr($content, 0, $pos), "\n") + 1 : 1;
                $violations[] = [
                    'rule' => self::RULE_MCP_NAME,
                    'path' => $path,
                    'line' => $line,
                    'symbol' => $name,
                    'message' => $err,
                ];
            }
        }

        return $violations;
    }

    /**
     * @return list<array{rule: string, path: string, line: int, message: string, symbol?: string}>
     */
    private function lintComposerJson(string $path, string $content): array
    {
        $decoded = json_decode($content, true);
        if (! is_array($decoded) || ! is_string($decoded['name'] ?? null)) {
            return [];
        }

        $name = $decoded['name'];
        $expectedDescription = null;
        $valid = true;

        if (preg_match('~\Apackages/([a-z0-9-]+)/composer\.json\z~', $path, $m) === 1) {
            $expected = 'axiomasoft/flex-'.$m[1];
            $valid = $name === $expected;
            $expectedDescription = $expected;
        } elseif (preg_match('~\Aapps/([a-z0-9-]+)/composer\.json\z~', $path, $m) === 1) {
            $expected = 'flexcrm/app-'.$m[1];
            $valid = $name === $expected;
            $expectedDescription = $expected;
        } elseif (preg_match('~\Amodules/verticals/[^/]+/composer\.json\z~', $path) === 1) {
            $valid = preg_match('/\Aflexcrm\/vertical-[a-z][a-z0-9-]*\z/', $name) === 1;
            $expectedDescription = 'flexcrm/vertical-<slug>';
        } elseif (preg_match('~\Amodules/(?:[^/]+/)?[^/]+/composer\.json\z~', $path) === 1) {
            $valid = preg_match('/\Aflexcrm\/mod-[a-z][a-z0-9-]*\z/', $name) === 1;
            $expectedDescription = 'flexcrm/mod-<slug>';
        }

        if ($valid) {
            return [];
        }

        $pos = strpos($content, '"name"');
        $line = $pos !== false ? substr_count(substr($content, 0, $pos), "\n") + 1 : 1;

        return [[
            'rule' => self::RULE_COMPOSER_NAME,
            'path' => $path,
            'line' => $line,
            'symbol' => $name,
            'message' => sprintf(
                'Composer package name "%s" violates CF-03; expected "%s".',
                $name,
                $expectedDescription,
            ),
        ]];
    }

    /**
     * @param list<string> $roots
     * @return list<string>
     */
    private function collectFiles(string $root, array $roots): array
    {
        $files = [];
        $ignoredDirs = ['vendor', '.private-vendor', 'node_modules', 'storage', '.git', '.build', 'generated'];

        foreach ($roots as $relRoot) {
            $relRoot = ltrim(str_replace('\\', '/', $relRoot), '/');
            $full = $root.'/'.$relRoot;
            if (is_file($full)) {
                $files[] = $relRoot;

                continue;
            }
            if (! is_dir($full)) {
                continue;
            }

            $dirIter = new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS);
            $filtered = new RecursiveCallbackFilterIterator(
                $dirIter,
                static function (SplFileInfo $entry) use ($ignoredDirs): bool {
                    if ($entry->isLink()) {
                        return false;
                    }
                    if ($entry->isDir()) {
                        return ! in_array($entry->getFilename(), $ignoredDirs, true);
                    }

                    return true;
                },
            );

            /** @var SplFileInfo $item */
            foreach (new RecursiveIteratorIterator($filtered) as $item) {
                if (! $item->isFile()) {
                    continue;
                }
                $abs = str_replace('\\', '/', $item->getPathname());
                $rel = str_starts_with($abs, $root.'/') ? substr($abs, strlen($root) + 1) : $abs;
                if (preg_match('/\.(?:php|sql|ya?ml|json)\z/i', $rel) === 1) {
                    $files[] = $rel;
                }
            }
        }

        sort($files, SORT_STRING);

        return array_values(array_unique($files));
    }

    private function isTestPath(string $path): bool
    {
        return str_contains('/'.$path, '/tests/') || str_ends_with($path, 'Test.php');
    }

    private function isNeutralChassisPath(string $path): bool
    {
        return preg_match('~\Apackages/(?:kernel|wire|outbox|runtime|testing)/~', $path) === 1;
    }
}
