Каталог фактических путей, классов и контрактов репозитория `/home/vostrikov/projects/flexcrm` на `HEAD = 47ff495` (без изменений на диске, директория `vendor/` исключена).

---

## 1. Контроллеры, реквесты, роуты и MCP-контрибьюторы внутри `modules/**/Infrastructure/`

### 1.1. Контроллеры (21)

| Путь | FQCN |
| --- | --- |
| [CrmConversationWireController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Crm/src/Infrastructure/Consumers/CrmConversationWireController.php) | `FlexCrm\Modules\Crm\Infrastructure\Consumers\CrmConversationWireController` |
| [WorkflowCatalogController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/DynamicProcesses/src/Infrastructure/Persistence/Http/WorkflowCatalogController.php) | `FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowCatalogController` |
| [WorkflowExecutionController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/DynamicProcesses/src/Infrastructure/Persistence/Http/WorkflowExecutionController.php) | `FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowExecutionController` |
| [ParticipantController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/ParticipantController.php) | `FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\ParticipantController` |
| [PlanningController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/PlanningController.php) | `FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\PlanningController` |
| [TaskController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskController.php) | `FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskController` |
| [TaskDependencyController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskDependencyController.php) | `FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskDependencyController` |
| [TaskRecurrenceController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskRecurrenceController.php) | `FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskRecurrenceController` |
| [TaskTemplateController.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskTemplateController.php) | `FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskTemplateController` |
| [DocumentTemplatesController.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentTemplates/src/Infrastructure/Persistence/Http/DocumentTemplatesController.php) | `FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Http\DocumentTemplatesController` |
| [RenderSnapshotWireController.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentTemplates/src/Infrastructure/Persistence/Http/RenderSnapshotWireController.php) | `FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Http\RenderSnapshotWireController` |
| [VaultDownloadController.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Infrastructure/Http/VaultDownloadController.php) | `FlexCrm\Modules\DocumentVault\Infrastructure\Http\VaultDownloadController` |
| [VaultTusController.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Infrastructure/Http/VaultTusController.php) | `FlexCrm\Modules\DocumentVault\Infrastructure\Http\VaultTusController` |
| [VaultUploadController.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Infrastructure/Http/VaultUploadController.php) | `FlexCrm\Modules\DocumentVault\Infrastructure\Http\VaultUploadController` |
| [AnchoredCommentController.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/AnchoredCommentController.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\AnchoredCommentController` |
| [DocxExchangeController.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/DocxExchangeController.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\DocxExchangeController` |
| [RevisionPinController.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/RevisionPinController.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\RevisionPinController` |
| [SuggestionController.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/SuggestionController.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\SuggestionController` |
| [BumpPermissionVersionController.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/Vaulter/BumpPermissionVersionController.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\BumpPermissionVersionController` |
| [CollaborationTokenController.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/Vaulter/CollaborationTokenController.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTokenController` |
| [SheetController.php](file:///home/vostrikov/projects/flexcrm/modules/files/Spreadsheets/src/Infrastructure/Runtime/SheetController.php) | `FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetController` |

### 1.2. Реквесты (8 HTTP Request + 2 смежных с `Request` в имени)

| Путь | FQCN |
| --- | --- |
| [WorkflowRequest.php](file:///home/vostrikov/projects/flexcrm/modules/crm/DynamicProcesses/src/Infrastructure/Persistence/Http/WorkflowRequest.php) | `FlexCrm\Modules\DynamicProcesses\Infrastructure\Persistence\Http\WorkflowRequest` |
| [TaskRequest.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/TaskRequest.php) | `FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TaskRequest` |
| [AnchoredCommentRequest.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/AnchoredCommentRequest.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\AnchoredCommentRequest` |
| [CommentStateRequest.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/CommentStateRequest.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\CommentStateRequest` |
| [DecideSuggestionRequest.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/DecideSuggestionRequest.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\DecideSuggestionRequest` |
| [ProposeSuggestionRequest.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/ProposeSuggestionRequest.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\ProposeSuggestionRequest` |
| [QueueDocxRequest.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/QueueDocxRequest.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\QueueDocxRequest` |
| [ReviewPageRequest.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/ReviewPageRequest.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\ReviewPageRequest` |
| [RequestToolSlot.php](file:///home/vostrikov/projects/flexcrm/modules/ai/McpHub/src/Infrastructure/KnowKit/RequestToolSlot.php) *(слот, не HTTP Request)* | `FlexCrm\Modules\McpHub\Infrastructure\KnowKit\RequestToolSlot` |
| [SheetRequestScope.php](file:///home/vostrikov/projects/flexcrm/modules/files/Spreadsheets/src/Infrastructure/Runtime/SheetRequestScope.php) *(scope-хелпер, не HTTP Request)* | `FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetRequestScope` |

### 1.3. Роуты и регистраторы маршрутов (7 + 4 смежных `Router`/`RouteSupport`)

| Путь | FQCN |
| --- | --- |
| [process-routes.php](file:///home/vostrikov/projects/flexcrm/modules/crm/DynamicProcesses/src/Infrastructure/Persistence/Http/process-routes.php) | *(без класса)* |
| [tasks-advanced-routes.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Tasks/src/Infrastructure/Persistence/Http/tasks-advanced-routes.php) | *(без класса)* |
| [DocumentTemplateRoutes.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentTemplates/src/Infrastructure/Persistence/Http/DocumentTemplateRoutes.php) | `FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Http\DocumentTemplateRoutes` |
| [FilesVaultRoutes.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Infrastructure/Http/FilesVaultRoutes.php) | `FlexCrm\Modules\DocumentVault\Infrastructure\Http\FilesVaultRoutes` |
| [EditorProRoutes.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/EditorProRoutes.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\EditorProRoutes` |
| [RequireFilesReviewRoute.php](file:///home/vostrikov/projects/flexcrm/modules/files/OfficeCollab/src/Infrastructure/EditorPro/Http/RequireFilesReviewRoute.php) | `FlexCrm\Modules\OfficeCollab\Infrastructure\EditorPro\Http\RequireFilesReviewRoute` |
| [SheetRoutes.php](file:///home/vostrikov/projects/flexcrm/modules/files/Spreadsheets/src/Infrastructure/Runtime/SheetRoutes.php) | `FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\SheetRoutes` |
| [WireRouteRegistrar.php](file:///home/vostrikov/projects/flexcrm/modules/central/Entitlements/src/Infrastructure/Wire/WireRouteRegistrar.php) *(регистратор)* | `FlexCrm\Modules\Entitlements\Infrastructure\Wire\WireRouteRegistrar` |
| [FlexCrmBillingRouteSupport.php](file:///home/vostrikov/projects/flexcrm/modules/central/Entitlements/src/Infrastructure/Tariffler/FlexCrmBillingRouteSupport.php) *(route support)* | `FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport` |
| [ModelTransportRouter.php](file:///home/vostrikov/projects/flexcrm/modules/ai/AgentRuntime/src/Infrastructure/ModelTransports/ModelTransportRouter.php) *(транспортный роутер)* | `FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\ModelTransportRouter` |
| [LeakproofSearchColumnRouter.php](file:///home/vostrikov/projects/flexcrm/modules/crm/AccessControl/src/Infrastructure/Fls/LeakproofSearchColumnRouter.php) *(FLS-роутер колонок)* | `FlexCrm\Modules\AccessControl\Infrastructure\Fls\LeakproofSearchColumnRouter` |

### 1.4. MCP-контрибьюторы в `modules/**/Infrastructure/` (10 контрибьюторов + 9 прочих MCP-классов в `Infrastructure/`)

**MCP-контрибьюторы (10):**

| Путь | FQCN |
| --- | --- |
| [VaulterOfficeMcpContributor.php](file:///home/vostrikov/projects/flexcrm/modules/ai/OfficeAiBridge/src/Infrastructure/VaulterOfficeMcpContributor.php) | `FlexCrm\Modules\OfficeAiBridge\Infrastructure\VaulterOfficeMcpContributor` |
| [AuditMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Mcp/AuditMcpToolContributor.php) | `FlexCrm\Modules\Audit\Infrastructure\Mcp\AuditMcpToolContributor` |
| [SaasBillingReadMcpContributor.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Infrastructure/Mcp/SaasBillingReadMcpContributor.php) | `FlexCrm\Modules\SaasBilling\Infrastructure\Mcp\SaasBillingReadMcpContributor` |
| [AttendanceMcpContributor.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Attendance/src/Infrastructure/Mcp/AttendanceMcpContributor.php) | `FlexCrm\Modules\Attendance\Infrastructure\Mcp\AttendanceMcpContributor` |
| [CalendarMcpContributor.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Calendar/src/Infrastructure/Mcp/CalendarMcpContributor.php) | `FlexCrm\Modules\Calendar\Infrastructure\Mcp\CalendarMcpContributor` |
| [TenantCommerceMcpContributor.php](file:///home/vostrikov/projects/flexcrm/modules/crm/TenantCommerce/src/Infrastructure/Mcp/TenantCommerceMcpContributor.php) | `FlexCrm\Modules\TenantCommerce\Infrastructure\Mcp\TenantCommerceMcpContributor` |
| [FeedMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Mcp/FeedMcpToolContributor.php) | `FlexCrm\Modules\Feed\Infrastructure\Mcp\FeedMcpToolContributor` |
| [MessengerMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Infrastructure/Mcp/MessengerMcpToolContributor.php) | `FlexCrm\Modules\Messenger\Infrastructure\Mcp\MessengerMcpToolContributor` |
| [NotificationsMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Mcp/NotificationsMcpToolContributor.php) | `FlexCrm\Modules\Notifications\Infrastructure\Mcp\NotificationsMcpToolContributor` |
| [ConstructionMcpContributor.php](file:///home/vostrikov/projects/flexcrm/modules/verticals/Construction/src/Infrastructure/Mcp/ConstructionMcpContributor.php) | `FlexCrm\Verticals\Construction\Infrastructure\Mcp\ConstructionMcpContributor` |

*(Прочие MCP-файлы в `modules/**/Infrastructure/`: `modules/ai/McpHub/src/Infrastructure/Console/LintMcpCatalogCommand.php`, `modules/ai/McpHub/src/Infrastructure/KnowKit/UnavailableMcpResources.php`, `modules/ai/McpHub/src/Infrastructure/McpHubBindings.php`, `modules/ai/McpHub/src/Infrastructure/McpHubServiceProvider.php`, `modules/ai/McpHub/src/Infrastructure/McpScopeAuthenticator.php`, `modules/ai/McpHub/src/Infrastructure/Repositories/RedisMcpQuotaRepository.php`, `modules/ai/McpHub/src/Infrastructure/Wire/McpDeadlineAdmission.php`, `modules/ai/McpHub/src/Infrastructure/Wire/McpWireClient.php`, `modules/ai/OfficeAiBridge/src/Infrastructure/OfficeMcpInvoker.php`.)*

---

## 2. Классы `*Problem.php` и `*Exception.php` в `packages/**` и `modules/**` (54)

| Путь | Сигнатура `__construct` |
| --- | --- |
| [MeteringProblem.php](file:///home/vostrikov/projects/flexcrm/modules/central/AiMetering/src/Domain/MeteringProblem.php) | `public function __construct(public readonly string $errorCode, public readonly int $status, string $message)` |
| [EntitlementProblem.php](file:///home/vostrikov/projects/flexcrm/modules/central/Entitlements/src/Contracts/EntitlementProblem.php) | `public function __construct( public readonly string $errorCode, public readonly int $status, string $detail, public readonly bool $retryable = false, public readonly ?int $retryAfter = null, )` |
| [IdentityProblem.php](file:///home/vostrikov/projects/flexcrm/modules/central/GlobalIdentity/src/Domain/IdentityProblem.php) | `public function __construct(public readonly string $errorCode, public readonly int $status)` |
| [ProvisioningProblem.php](file:///home/vostrikov/projects/flexcrm/modules/central/Provisioning/src/Contracts/ProvisioningProblem.php) | `public function __construct( public readonly string $errorCode, public readonly int $status, string $detail, public readonly bool $retryable, public readonly ?int $retryAfter, )` |
| [ActivatedDatabaseDropForbiddenException.php](file:///home/vostrikov/projects/flexcrm/modules/central/Provisioning/src/Domain/ActivatedDatabaseDropForbiddenException.php) | *(нет `__construct`)* |
| [BillingAdmissionDeniedException.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Domain/BillingAdmissionDeniedException.php) | *(нет `__construct`)* |
| [AuthorityInOpenTransactionException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/AccessControl/src/Application/AuthorityInOpenTransactionException.php) | *(нет `__construct`)* |
| [CalendarProblem.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Calendar/src/Domain/CalendarProblem.php) | `public function __construct(public readonly string $errorCode, public readonly int $status, string $message)` |
| [CrmProblem.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Crm/src/Contracts/CrmProblem.php) | `public function __construct( public readonly string $errorCode, public readonly int $status, string $message, public readonly bool $retryable = false, )` |
| [WorkflowProblem.php](file:///home/vostrikov/projects/flexcrm/modules/crm/DynamicProcesses/src/Domain/Runtime/WorkflowProblem.php) | `public function __construct(public readonly string $errorCode, public readonly int $status = 422)` |
| [SmartProcessProblem.php](file:///home/vostrikov/projects/flexcrm/modules/crm/DynamicProcesses/src/Domain/SmartProcess/SmartProcessProblem.php) | `public function __construct(public readonly string $errorCode, public readonly int $status = 422)` |
| [OrgConcurrencyException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/OrgStructure/src/Contracts/Exceptions/OrgConcurrencyException.php) | `public function __construct(string $message = 'Concurrent org tree operation in progress.', ?Throwable $previous = null)` |
| [OrgHierarchyCycleException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/OrgStructure/src/Contracts/Exceptions/OrgHierarchyCycleException.php) | `public function __construct(string $message = 'Cannot move a hierarchy node beneath its own subtree.', ?Throwable $previous = null)` |
| [OrgNotFoundException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/OrgStructure/src/Contracts/Exceptions/OrgNotFoundException.php) | `public function __construct(string $message = 'Organization record not found.', ?Throwable $previous = null)` |
| [OrgStructureException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/OrgStructure/src/Contracts/Exceptions/OrgStructureException.php) | `public function __construct( public readonly string $errorCode, public readonly int $status, string $message, ?Throwable $previous = null, )` |
| [OrgValidationException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/OrgStructure/src/Contracts/Exceptions/OrgValidationException.php) | `public function __construct(string $message, string $errorCode = 'validation_failed', ?Throwable $previous = null)` |
| [HttpProblemException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/OrgStructure/src/Contracts/HttpProblemException.php) | `public function __construct( public readonly string $errorCode, public readonly int $status, public readonly bool $retryable = false, )` |
| [OrgProblem.php](file:///home/vostrikov/projects/flexcrm/modules/crm/OrgStructure/src/Presentation/Http/Requests/OrgProblem.php) | `public function __construct(public readonly string $errorCode, public readonly int $status, public readonly bool $retryable = false)` |
| [TenantCommerceException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/TenantCommerce/src/Domain/TenantCommerceException.php) | `public function __construct(public readonly string $errorCode, public readonly int $status)` |
| [CommercePersistenceProblem.php](file:///home/vostrikov/projects/flexcrm/modules/crm/TenantCommerce/src/Infrastructure/CommercePersistenceProblem.php) | *(нет `__construct`)* |
| [VerticalPurgeHoldException.php](file:///home/vostrikov/projects/flexcrm/modules/crm/VerticalHost/src/Domain/VerticalPurgeHoldException.php) | *(нет `__construct`)* |
| [VerticalProblem.php](file:///home/vostrikov/projects/flexcrm/modules/crm/VerticalHost/src/Presentation/Http/Resources/VerticalProblem.php) | *(нет `__construct`)* |
| [FeedProblem.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Contracts/FeedProblem.php) | `public function __construct(public readonly int $status, public readonly string $problem)` |
| [RenderProblem.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentTemplates/src/Domain/Render/RenderProblem.php) | `public function __construct(public readonly string $problem, public readonly int $status = 422)` |
| [RenderVaultProblem.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Infrastructure/Http/RenderVaultProblem.php) | *(нет `__construct`)* |
| [RenderLegalHoldMoveProblem.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Infrastructure/Vaulter/RenderLegalHoldMoveProblem.php) | *(нет `__construct`)* |
| [FilesProblem.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Presentation/Http/Controllers/FilesProblem.php) | *(нет `__construct`)* |
| [RenderFilesProblem.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Presentation/Http/Routes/RenderFilesProblem.php) | *(нет `__construct`)* |
| [SpreadsheetProblem.php](file:///home/vostrikov/projects/flexcrm/modules/files/Spreadsheets/src/Domain/Shared/SpreadsheetProblem.php) | `public function __construct( public readonly string $problem, public readonly int $status, public readonly array $detail = [], )` |
| [WebhookProblem.php](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Application/Webhooks/WebhookProblem.php) | `public function __construct(public readonly int $status, string $code)` |
| [MessengerProblem.php](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Domain/MessengerProblem.php) | `public function __construct(public readonly int $status, public readonly string $problemCode)` |
| [ConstructionProblem.php](file:///home/vostrikov/projects/flexcrm/modules/verticals/Construction/src/Presentation/Http/Resources/ConstructionProblem.php) | *(нет `__construct`)* |
| [CrossModuleTransactionException.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/CrossModuleTransactionException.php) | *(нет `__construct`)* |
| [DirectStateMutationException.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/DirectStateMutationException.php) | *(нет `__construct`)* |
| [TenantBindingMismatchException.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/TenantBindingMismatchException.php) | *(нет `__construct`)* |
| [TenantConnectionLostException.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/TenantConnectionLostException.php) | *(нет `__construct`)* |
| [TenantContextSwitchException.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/TenantContextSwitchException.php) | *(нет `__construct`)* |
| [UnsafeMigrationDownException.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Database/UnsafeMigrationDownException.php) | *(нет `__construct`)* |
| [InvalidTransitionException.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/StateMachine/InvalidTransitionException.php) | `public function __construct( public readonly string $entityType, public readonly string $fromState, public readonly string $toState, public readonly array $allowedTargets = [], )` |
| [OutOfOrderDeliveryException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/OutOfOrderDeliveryException.php) | *(нет `__construct`)* |
| [WorkerLeaseLostException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Consumer/WorkerLeaseLostException.php) | *(нет `__construct`)* |
| [RuntimePoisonedException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/DirtySet/RuntimePoisonedException.php) | *(нет `__construct`)* |
| [CustodyCasConflictException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/CustodyCasConflictException.php) | *(нет `__construct`)* |
| [CustodyDigestMismatchException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/CustodyDigestMismatchException.php) | *(нет `__construct`)* |
| [InvalidIntentTransitionException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Intent/InvalidIntentTransitionException.php) | *(нет `__construct`)* |
| [OutboxEnvelopeMismatchException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Writer/OutboxEnvelopeMismatchException.php) | *(нет `__construct`)* |
| [OutboxIoInTransactionException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Writer/OutboxIoInTransactionException.php) | *(нет `__construct`)* |
| [OutboxTransactionRequiredException.php](file:///home/vostrikov/projects/flexcrm/packages/outbox/src/Writer/OutboxTransactionRequiredException.php) | *(нет `__construct`)* |
| [UnsafeDatabaseTargetException.php](file:///home/vostrikov/projects/flexcrm/packages/testing/src/UnsafeDatabaseTargetException.php) | `public function __construct(string $message, ?Throwable $previous = null)` |
| [WireInTransactionException.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Client/WireInTransactionException.php) | `public function __construct()` |
| [WireTransportException.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Client/WireTransportException.php) | *(нет `__construct`)* |
| [DuplicateJsonKeyException.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Jcs/DuplicateJsonKeyException.php) | `public function __construct()` |
| [CommandInProgressException.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/CommandInProgressException.php) | `public function __construct()` |
| [PolicyEpochDriftException.php](file:///home/vostrikov/projects/flexcrm/packages/wire/src/Server/PolicyEpochDriftException.php) | `public function __construct()` |

---

## 3. Интерфейсы в `packages/**` и `modules/**` (всего 424)

### 3.1. Суффикс `*Port` (156, из них 1 тестовая фикстура)

- `modules/ai/AgentRuntime/src/Application/Ports/ToolPort.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\ToolPort`
- `modules/ai/AgentRuntime/src/Contracts/AiMeteringPort.php` — `FlexCrm\Modules\AgentRuntime\Contracts\AiMeteringPort`
- `modules/ai/AgentRuntime/src/Contracts/SmetaHostPort.php` — `FlexCrm\Modules\AgentRuntime\Contracts\SmetaHostPort`
- `modules/ai/AgentRuntime/src/Infrastructure/Metering/MeteringWirePort.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\MeteringWirePort`
- `modules/ai/ExternalEgress/src/Contracts/GovernedEgressPort.php` — `FlexCrm\Modules\ExternalEgress\Contracts\GovernedEgressPort`
- `modules/ai/ExternalEgress/src/Contracts/SubmissionReconcilePort.php` — `FlexCrm\Modules\ExternalEgress\Contracts\SubmissionReconcilePort`
- `modules/ai/ExternalEgress/src/Contracts/UkepSignatureVerifierPort.php` — `FlexCrm\Modules\ExternalEgress\Contracts\UkepSignatureVerifierPort`
- `modules/ai/ExternalEgress/src/Contracts/WebhookEgressPort.php` — `FlexCrm\Modules\ExternalEgress\Contracts\WebhookEgressPort`
- `modules/audit/src/Contracts/EventPublisherPort.php` — `FlexCrm\Modules\Audit\Contracts\EventPublisherPort`
- `modules/central/Entitlements/src/Application/Ports/AccountOverrideRepositoryPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\AccountOverrideRepositoryPort`
- `modules/central/Entitlements/src/Application/Ports/CanonicalizerPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\CanonicalizerPort`
- `modules/central/Entitlements/src/Application/Ports/CapacityQuotaRepositoryPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\CapacityQuotaRepositoryPort`
- `modules/central/Entitlements/src/Application/Ports/CatalogRepositoryPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\CatalogRepositoryPort`
- `modules/central/Entitlements/src/Application/Ports/DeadlinePort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\DeadlinePort`
- `modules/central/Entitlements/src/Application/Ports/EntitlementEvaluationPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\EntitlementEvaluationPort`
- `modules/central/Entitlements/src/Application/Ports/FiniteGrantPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\FiniteGrantPort`
- `modules/central/Entitlements/src/Application/Ports/PolicyEpochPublisherPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\PolicyEpochPublisherPort`
- `modules/central/Entitlements/src/Application/Ports/SeatQuotaRepositoryPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\SeatQuotaRepositoryPort`
- `modules/central/Entitlements/src/Application/Ports/SnapshotFailurePort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailurePort`
- `modules/central/Entitlements/src/Application/Ports/SnapshotPolicyPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\SnapshotPolicyPort`
- `modules/central/Entitlements/src/Application/Ports/SnapshotRepositoryPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepositoryPort`
- `modules/central/Entitlements/src/Application/Ports/SnapshotSignerPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\SnapshotSignerPort`
- `modules/central/Entitlements/src/Application/Ports/SnapshotWireAuthorityPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\SnapshotWireAuthorityPort`
- `modules/central/Entitlements/src/Application/Ports/StorageGaugeRepositoryPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\StorageGaugeRepositoryPort`
- `modules/central/Entitlements/src/Application/Ports/VerticalSlotRepositoryPort.php` — `FlexCrm\Modules\Entitlements\Application\Ports\VerticalSlotRepositoryPort`
- `modules/central/Entitlements/src/Contracts/BillableWindowClosurePort.php` — `FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosurePort`
- `modules/central/GlobalIdentity/src/Application/Ports/ClockPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort`
- `modules/central/GlobalIdentity/src/Application/Ports/IdGeneratorPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\IdGeneratorPort`
- `modules/central/GlobalIdentity/src/Application/Ports/IdentityEventPublisherPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityEventPublisherPort`
- `modules/central/GlobalIdentity/src/Application/Ports/IdentityRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\IdentityRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/ImpersonationRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\ImpersonationRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/InvitationRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\InvitationRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/MembershipRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\MembershipRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/PasswordHasherPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordHasherPort`
- `modules/central/GlobalIdentity/src/Application/Ports/PasswordResetDeliveryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetDeliveryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/PasswordResetRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\PasswordResetRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/PersonalAccessTokenRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\PersonalAccessTokenRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/RevocationNotifierPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\RevocationNotifierPort`
- `modules/central/GlobalIdentity/src/Application/Ports/RevocationRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\RevocationRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/SessionRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\SessionRepositoryPort`
- `modules/central/GlobalIdentity/src/Application/Ports/TransactionManagerPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\TransactionManagerPort`
- `modules/central/GlobalIdentity/src/Application/Ports/TwoFactorProviderPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorProviderPort`
- `modules/central/GlobalIdentity/src/Application/Ports/TwoFactorRepositoryPort.php` — `FlexCrm\Modules\GlobalIdentity\Application\Ports\TwoFactorRepositoryPort`
- `modules/central/Provisioning/src/Application/Ports/ClusterPlacementRepositoryPort.php` — `FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepositoryPort`
- `modules/central/Provisioning/src/Application/Ports/FleetMigrationRepositoryPort.php` — `FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepositoryPort`
- `modules/central/Provisioning/src/Application/Ports/TemplateCatalogRepositoryPort.php` — `FlexCrm\Modules\Provisioning\Application\Ports\TemplateCatalogRepositoryPort`
- `modules/central/Provisioning/src/Application/Ports/TemplateDbaPort.php` — `FlexCrm\Modules\Provisioning\Application\Ports\TemplateDbaPort`
- `modules/central/Provisioning/src/Application/Ports/TenantDatabaseProvisionerPort.php` — `FlexCrm\Modules\Provisioning\Application\Ports\TenantDatabaseProvisionerPort`
- `modules/central/Provisioning/src/Application/Ports/TenantMigrationTargetPort.php` — `FlexCrm\Modules\Provisioning\Application\Ports\TenantMigrationTargetPort`
- `modules/central/Provisioning/src/Contracts/EntitlementSeedingPort.php` — `FlexCrm\Modules\Provisioning\Contracts\EntitlementSeedingPort`
- `modules/central/SaasBilling/src/Contracts/Account62ReconciliationPort.php` — `FlexCrm\Modules\SaasBilling\Contracts\Account62ReconciliationPort`
- `modules/central/SaasBilling/src/Contracts/AiFinaExportPort.php` — `FlexCrm\Modules\SaasBilling\Contracts\AiFinaExportPort`
- `modules/central/SaasBilling/src/Contracts/BillingOperationPort.php` — `FlexCrm\Modules\SaasBilling\Contracts\BillingOperationPort`
- `modules/central/SaasBilling/src/Contracts/FinancialAdmissionPort.php` — `FlexCrm\Modules\SaasBilling\Contracts\FinancialAdmissionPort`
- `modules/central/SaasBilling/src/Contracts/PiiCipherPort.php` — `FlexCrm\Modules\SaasBilling\Contracts\PiiCipherPort`
- `modules/central/SaasBilling/src/Contracts/RlsContextScopePort.php` — `FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort`
- `modules/central/SaasBilling/src/Contracts/SubscriptionSchedulePort.php` — `FlexCrm\Modules\SaasBilling\Contracts\SubscriptionSchedulePort`
- `modules/central/SaasBilling/src/Contracts/UsageRelayPort.php` — `FlexCrm\Modules\SaasBilling\Contracts\UsageRelayPort`
- `modules/crm/AccessControl/src/Application/Ports/AccessAuthorityQueryPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\AccessAuthorityQueryPort`
- `modules/crm/AccessControl/src/Application/Ports/AccessCommandStorePort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\AccessCommandStorePort`
- `modules/crm/AccessControl/src/Application/Ports/AccessOutboxPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\AccessOutboxPort`
- `modules/crm/AccessControl/src/Application/Ports/ActiveRoleSessionRepositoryPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\ActiveRoleSessionRepositoryPort`
- `modules/crm/AccessControl/src/Application/Ports/AuditLogRepositoryPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\AuditLogRepositoryPort`
- `modules/crm/AccessControl/src/Application/Ports/EpochFenceRevalidatorPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\EpochFenceRevalidatorPort`
- `modules/crm/AccessControl/src/Application/Ports/ResourceAclRepositoryPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\ResourceAclRepositoryPort`
- `modules/crm/AccessControl/src/Application/Ports/RoleAssignmentRepositoryPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\RoleAssignmentRepositoryPort`
- `modules/crm/AccessControl/src/Application/Ports/RoleRepositoryPort.php` — `FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort`
- `modules/crm/AccessControl/src/Contracts/AccessPipelinePort.php` — `FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort`
- `modules/crm/AccessControl/src/Contracts/AuthorityWriteRootPort.php` — `FlexCrm\Modules\AccessControl\Contracts\AuthorityWriteRootPort`
- `modules/crm/AccessControl/src/Contracts/DynamicPermissionRegistrarPort.php` — `FlexCrm\Modules\AccessControl\Contracts\DynamicPermissionRegistrarPort`
- `modules/crm/AccessControl/src/Contracts/FieldPolicyEnforcerPort.php` — `FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort`
- `modules/crm/Attendance/src/Contracts/AbsencePort.php` — `FlexCrm\Modules\Attendance\Contracts\AbsencePort`
- `modules/crm/Attendance/src/Contracts/AttendanceQueryPort.php` — `FlexCrm\Modules\Attendance\Contracts\AttendanceQueryPort`
- `modules/crm/Attendance/src/Contracts/TimesheetExportPort.php` — `FlexCrm\Modules\Attendance\Contracts\TimesheetExportPort`
- `modules/crm/Calendar/src/Contracts/CalendarQueryPort.php` — `FlexCrm\Modules\Calendar\Contracts\CalendarQueryPort`
- `modules/crm/Calendar/src/Contracts/MeetingPairPort.php` — `FlexCrm\Modules\Calendar\Contracts\MeetingPairPort`
- `modules/crm/Calendar/src/Contracts/ResourceBookingPort.php` — `FlexCrm\Modules\Calendar\Contracts\ResourceBookingPort`
- `modules/crm/Crm/src/Application/Analytics/Ports/ActivityRollupPort.php` — `FlexCrm\Modules\Crm\Application\Analytics\Ports\ActivityRollupPort`
- `modules/crm/Crm/src/Application/Timeline/Ports/TimelineReaderPort.php` — `FlexCrm\Modules\Crm\Application\Timeline\Ports\TimelineReaderPort`
- `modules/crm/Crm/src/Application/Timeline/Ports/TimelineRelatedRecordsPort.php` — `FlexCrm\Modules\Crm\Application\Timeline\Ports\TimelineRelatedRecordsPort`
- `modules/crm/Crm/src/Application/Wakeups/Ports/RelationsSweepPort.php` — `FlexCrm\Modules\Crm\Application\Wakeups\Ports\RelationsSweepPort`
- `modules/crm/Crm/src/Contracts/MeetingActivitySyncPort.php` — `FlexCrm\Modules\Crm\Contracts\MeetingActivitySyncPort`
- `modules/crm/Crm/src/Contracts/PairedCalendarEventPort.php` — `FlexCrm\Modules\Crm\Contracts\PairedCalendarEventPort`
- `modules/crm/Crm/src/Contracts/QuoteSnapshotPort.php` — `FlexCrm\Modules\Crm\Contracts\QuoteSnapshotPort`
- `modules/crm/Crm/src/Contracts/QuoteSyncPort.php` — `FlexCrm\Modules\Crm\Contracts\QuoteSyncPort`
- `modules/crm/Crm/src/Contracts/StageTransitionPort.php` — `FlexCrm\Modules\Crm\Contracts\StageTransitionPort`
- `modules/crm/Crm/src/Contracts/TimelineWriterPort.php` — `FlexCrm\Modules\Crm\Contracts\TimelineWriterPort`
- `modules/crm/DynamicProcesses/src/Contracts/CustomFieldValidatorPort.php` — `FlexCrm\Modules\DynamicProcesses\Contracts\CustomFieldValidatorPort`
- `modules/crm/DynamicProcesses/src/Contracts/SafeExprEvaluatorPort.php` — `FlexCrm\Modules\DynamicProcesses\Contracts\SafeExprEvaluatorPort`
- `modules/crm/DynamicProcesses/src/Contracts/SmartProcessRegistryPort.php` — `FlexCrm\Modules\DynamicProcesses\Contracts\SmartProcessRegistryPort`
- `modules/crm/DynamicProcesses/src/Contracts/VerticalSmartProcessRegistryPort.php` — `FlexCrm\Modules\DynamicProcesses\Contracts\VerticalSmartProcessRegistryPort`
- `modules/crm/DynamicProcesses/src/Contracts/WorkflowRuntimePort.php` — `FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowRuntimePort`
- `modules/crm/DynamicProcesses/src/Contracts/WorkflowSignalPort.php` — `FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowSignalPort`
- `modules/crm/OrgStructure/src/Application/Ports/CompanyRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\CompanyRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/ControlPlaneSessionClientPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\ControlPlaneSessionClientPort`
- `modules/crm/OrgStructure/src/Application/Ports/CustodyEffectStorePort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\CustodyEffectStorePort`
- `modules/crm/OrgStructure/src/Application/Ports/CustodyIntentPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\CustodyIntentPort`
- `modules/crm/OrgStructure/src/Application/Ports/DepartmentMemberRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentMemberRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/DepartmentRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/IdentityWireGatewayPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\IdentityWireGatewayPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgCachePort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgCachePort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgDirectoryRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgDirectoryRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgDirectoryWriterPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgDirectoryWriterPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgInvitationRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgInvitationRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgMemberRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgMemberRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgOutboxPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgSettingsRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgSettingsRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgTransactionPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort`
- `modules/crm/OrgStructure/src/Application/Ports/OrgUserRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OrgUserRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/OverQuotaFreezeRepositoryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\OverQuotaFreezeRepositoryPort`
- `modules/crm/OrgStructure/src/Application/Ports/ProfileLookupPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\ProfileLookupPort`
- `modules/crm/OrgStructure/src/Application/Ports/SearchExtensionRegistryPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\SearchExtensionRegistryPort`
- `modules/crm/OrgStructure/src/Application/Ports/SettingManifestDefaultsPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\SettingManifestDefaultsPort`
- `modules/crm/OrgStructure/src/Application/Ports/SettingsCachePort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCachePort`
- `modules/crm/OrgStructure/src/Application/Ports/SettingsCipherPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCipherPort`
- `modules/crm/OrgStructure/src/Application/Ports/UuidGeneratorPort.php` — `FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort`
- `modules/crm/OrgStructure/src/Contracts/Search/SearchReadProjectorPort.php` — `FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort`
- `modules/crm/Tasks/src/Application/SavedView/SavedViewVisibilityPort.php` — `FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibilityPort`
- `modules/crm/Tasks/src/Application/Task/Ports/TaskStateMachinePort.php` — `FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStateMachinePort`
- `modules/crm/Tasks/src/Application/Wakeup/WakeupLeasePort.php` — `FlexCrm\Modules\Tasks\Application\Wakeup\WakeupLeasePort`
- `modules/crm/Tasks/src/Application/Wakeup/WakeupWireCommandPort.php` — `FlexCrm\Modules\Tasks\Application\Wakeup\WakeupWireCommandPort`
- `modules/crm/Tasks/src/Contracts/SavedViewCompilerPort.php` — `FlexCrm\Modules\Tasks\Contracts\SavedViewCompilerPort`
- `modules/crm/Tasks/src/Contracts/WakeupPort.php` — `FlexCrm\Modules\Tasks\Contracts\WakeupPort`
- `modules/crm/TenantCommerce/src/Contracts/FxSnapshotPort.php` — `FlexCrm\Modules\TenantCommerce\Contracts\FxSnapshotPort`
- `modules/crm/TenantCommerce/src/Contracts/QuoteDealSyncPort.php` — `FlexCrm\Modules\TenantCommerce\Contracts\QuoteDealSyncPort`
- `modules/crm/TenantCommerce/src/Contracts/TenantCommercePort.php` — `FlexCrm\Modules\TenantCommerce\Contracts\TenantCommercePort`
- `modules/crm/VerticalHost/src/Contracts/VerticalExportPort.php` — `FlexCrm\Modules\VerticalHost\Contracts\VerticalExportPort`
- `modules/crm/VerticalHost/src/Contracts/VerticalLifecyclePort.php` — `FlexCrm\Modules\VerticalHost\Contracts\VerticalLifecyclePort`
- `modules/crm/VerticalHost/src/Contracts/VerticalTombstoneResolverPort.php` — `FlexCrm\Modules\VerticalHost\Contracts\VerticalTombstoneResolverPort`
- `modules/feed/src/Application/Ports/ReminderWakeupPort.php` — `FlexCrm\Modules\Feed\Application\Ports\ReminderWakeupPort`
- `modules/feed/src/Contracts/CompanyFeedStorePort.php` — `FlexCrm\Modules\Feed\Contracts\CompanyFeedStorePort`
- `modules/feed/src/Contracts/FeedGroupStoragePort.php` — `FlexCrm\Modules\Feed\Contracts\FeedGroupStoragePort`
- `modules/feed/src/Contracts/FeedStreamQueryPort.php` — `FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort`
- `modules/files/DocumentTemplates/src/Contracts/DocumentTemplatePort.php` — `FlexCrm\Modules\DocumentTemplates\Contracts\DocumentTemplatePort`
- `modules/files/OfficeCollab/src/Contracts/DocxArchiveGuardPort.php` — `FlexCrm\Modules\OfficeCollab\Contracts\DocxArchiveGuardPort`
- `modules/files/OfficeCollab/src/Contracts/DocxExchangePort.php` — `FlexCrm\Modules\OfficeCollab\Contracts\DocxExchangePort`
- `modules/files/OfficeCollab/src/Contracts/PermissionVersionBumpPort.php` — `FlexCrm\Modules\OfficeCollab\Contracts\PermissionVersionBumpPort`
- `modules/files/Spreadsheets/src/Contracts/SheetProjectionReaderPort.php` — `FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionReaderPort`
- `modules/files/Spreadsheets/src/Domain/Command/SheetCommandCalculatorPort.php` — `FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculatorPort`
- `modules/files/Spreadsheets/src/Domain/Command/SheetCommandParserPort.php` — `FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandParserPort`
- `modules/files/Spreadsheets/src/Domain/Command/SheetDocumentMutationPort.php` — `FlexCrm\Modules\Spreadsheets\Domain\Command\SheetDocumentMutationPort`
- `modules/files/Spreadsheets/src/Domain/Command/SheetLockedMutationPort.php` — `FlexCrm\Modules\Spreadsheets\Domain\Command\SheetLockedMutationPort`
- `modules/files/Spreadsheets/src/Domain/Shared/CanonicalJsonPort.php` — `FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJsonPort`
- `modules/files/Spreadsheets/src/Domain/Shared/IdleTransactionPort.php` — `FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort`
- `modules/files/Spreadsheets/src/Domain/Shared/UniqueIdGeneratorPort.php` — `FlexCrm\Modules\Spreadsheets\Domain\Shared\UniqueIdGeneratorPort`
- `modules/notifications/src/Contracts/RealtimePublisherPort.php` — `FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort`
- `modules/verticals/Construction/src/Contracts/ConstructionQueryPort.php` — `FlexCrm\Verticals\Construction\Contracts\ConstructionQueryPort`
- `modules/verticals/Construction/src/Contracts/IntercompanyMirrorPort.php` — `FlexCrm\Verticals\Construction\Contracts\IntercompanyMirrorPort`
- `modules/verticals/Construction/src/Contracts/KsActSigningPort.php` — `FlexCrm\Verticals\Construction\Contracts\KsActSigningPort`
- `packages/kernel/src/Database/ScopedDatabasePort.php` — `FlexChassis\Kernel\Database\ScopedDatabasePort`
- `packages/kernel/src/Entitlements/LocalEntityCapPort.php` — `FlexChassis\Kernel\Entitlements\LocalEntityCapPort`
- `packages/kernel/src/Entitlements/TariffGatePort.php` — `FlexChassis\Kernel\Entitlements\TariffGatePort`
- `packages/kernel/src/Ports/AuditPort.php` — `FlexChassis\Kernel\Ports\AuditPort`
- `packages/kernel/src/Ports/McpToolPort.php` — `FlexChassis\Kernel\Ports\McpToolPort`
- `packages/kernel/src/Ports/TariffGatePort.php` — `FlexChassis\Kernel\Ports\TariffGatePort`
- `packages/kernel/tests/Fixtures/PortFixtures.php` — `Demo\Modules\Calendar\Contracts\MeetingPairPort` *(тестовая фикстура)*

### 3.2. Суффикс `*Interface` (18)

- `modules/crm/OrgStructure/src/Contracts/CompanyTreeServiceInterface.php` — `FlexCrm\Modules\OrgStructure\Contracts\CompanyTreeServiceInterface`
- `modules/crm/OrgStructure/src/Contracts/DepartmentTreeServiceInterface.php` — `FlexCrm\Modules\OrgStructure\Contracts\DepartmentTreeServiceInterface`
- `modules/crm/OrgStructure/src/Contracts/OrgMutationPolicyInterface.php` — `FlexCrm\Modules\OrgStructure\Contracts\OrgMutationPolicyInterface`
- `modules/crm/OrgStructure/src/Contracts/OrgSettingsCascadeInterface.php` — `FlexCrm\Modules\OrgStructure\Contracts\OrgSettingsCascadeInterface`
- `modules/crm/OrgStructure/src/Contracts/Search/GlobalSearchProviderInterface.php` — `FlexCrm\Modules\OrgStructure\Contracts\Search\GlobalSearchProviderInterface`
- `modules/crm/OrgStructure/src/Contracts/SignedSnapshotVerifierInterface.php` — `FlexCrm\Modules\OrgStructure\Contracts\SignedSnapshotVerifierInterface`
- `modules/crm/OrgStructure/src/Contracts/UuidGeneratorInterface.php` — `FlexCrm\Modules\OrgStructure\Contracts\UuidGeneratorInterface`
- `modules/crm/Tasks/src/Contracts/WakeupHandlerInterface.php` — `FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface`
- `packages/outbox/src/Contracts/ConsumerHandlerInterface.php` — `FlexChassis\Outbox\Contracts\ConsumerHandlerInterface`
- `packages/outbox/src/Contracts/DirtySetSignalInterface.php` — `FlexChassis\Outbox\Contracts\DirtySetSignalInterface`
- `packages/outbox/src/Contracts/EventPublisherInterface.php` — `FlexChassis\Outbox\Contracts\EventPublisherInterface`
- `packages/outbox/src/Contracts/RemoteCustodyTransportInterface.php` — `FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface`
- `packages/outbox/src/DirtySet/DirtySetRedisInterface.php` — `FlexChassis\Outbox\DirtySet\DirtySetRedisInterface`
- `packages/outbox/src/Transport/NatsPublishBridgeInterface.php` — `FlexChassis\Outbox\Transport\NatsPublishBridgeInterface`
- `packages/wire/src/Client/WireTransportInterface.php` — `FlexChassis\Wire\Client\WireTransportInterface`
- `packages/wire/src/Server/AuthorizerInterface.php` — `FlexChassis\Wire\Server\AuthorizerInterface`
- `packages/wire/src/Server/EpochFenceReaderInterface.php` — `FlexChassis\Wire\Server\EpochFenceReaderInterface`
- `packages/wire/src/Signing/KeyRingInterface.php` — `FlexChassis\Wire\Signing\KeyRingInterface`

### 3.3. Без суффикса `*Port` и `*Interface` (250)

- `modules/ai/AgentRuntime/src/Application/Ports/ConfirmationStore.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\ConfirmationStore`
- `modules/ai/AgentRuntime/src/Application/Ports/DisclosureSanitizer.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\DisclosureSanitizer`
- `modules/ai/AgentRuntime/src/Application/Ports/NameMorphology.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\NameMorphology`
- `modules/ai/AgentRuntime/src/Application/Ports/OfflinePiiDetector.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\OfflinePiiDetector`
- `modules/ai/AgentRuntime/src/Application/Ports/PiiMap.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\PiiMap`
- `modules/ai/AgentRuntime/src/Application/Ports/PiiTextDetector.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\PiiTextDetector`
- `modules/ai/AgentRuntime/src/Application/Ports/RunStateStore.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore`
- `modules/ai/AgentRuntime/src/Application/Ports/TenantKeys.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\TenantKeys`
- `modules/ai/AgentRuntime/src/Application/Ports/ToolPolicyStore.php` — `FlexCrm\Modules\AgentRuntime\Application\Ports\ToolPolicyStore`
- `modules/ai/AgentRuntime/src/Contracts/AgentAccessAuthority.php` — `FlexCrm\Modules\AgentRuntime\Contracts\AgentAccessAuthority`
- `modules/ai/AgentRuntime/src/Contracts/ModelBackend.php` — `FlexCrm\Modules\AgentRuntime\Contracts\ModelBackend`
- `modules/ai/AgentRuntime/src/Contracts/PiiNameSource.php` — `FlexCrm\Modules\AgentRuntime\Contracts\PiiNameSource`
- `modules/ai/AgentRuntime/src/Contracts/ToolHandler.php` — `FlexCrm\Modules\AgentRuntime\Contracts\ToolHandler`
- `modules/ai/AgentRuntime/src/Infrastructure/Agentools/ManagedHostBindingsFactory.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\Agentools\ManagedHostBindingsFactory`
- `modules/ai/AgentRuntime/src/Infrastructure/ChatomBridge/AudienceAuthority.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge\AudienceAuthority`
- `modules/ai/AgentRuntime/src/Infrastructure/ChatomBridge/ScopedConversationAnswers.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\ChatomBridge\ScopedConversationAnswers`
- `modules/ai/AgentRuntime/src/Infrastructure/Metering/DispatchGuardStore.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\DispatchGuardStore`
- `modules/ai/AgentRuntime/src/Infrastructure/Metering/ReceiptStorage.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\ReceiptStorage`
- `modules/ai/AgentRuntime/src/Infrastructure/ModelTransports/ModelDispatchContext.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\ModelDispatchContext`
- `modules/ai/AgentRuntime/src/Infrastructure/ModelTransports/ModelHttp.php` — `FlexCrm\Modules\AgentRuntime\Infrastructure\ModelTransports\ModelHttp`
- `modules/ai/KnowledgeRag/src/Application/BatchAcl.php` — `FlexCrm\Modules\KnowledgeRag\Application\BatchAcl`
- `modules/ai/KnowledgeRag/src/Application/Candidates.php` — `FlexCrm\Modules\KnowledgeRag\Application\Candidates`
- `modules/ai/KnowledgeRag/src/Application/Snippets.php` — `FlexCrm\Modules\KnowledgeRag\Application\Snippets`
- `modules/ai/McpHub/src/Contracts/CanonicalJson.php` — `FlexCrm\Modules\McpHub\Contracts\CanonicalJson`
- `modules/ai/McpHub/src/Contracts/McpQuotaRepository.php` — `FlexCrm\Modules\McpHub\Contracts\McpQuotaRepository`
- `modules/ai/McpHub/src/Contracts/McpToolContributor.php` — `FlexCrm\Modules\McpHub\Contracts\McpToolContributor`
- `modules/ai/McpHub/src/Contracts/OperationInvoker.php` — `FlexCrm\Modules\McpHub\Contracts\OperationInvoker`
- `modules/ai/McpHub/src/Contracts/PrincipalAuthority.php` — `FlexCrm\Modules\McpHub\Contracts\PrincipalAuthority`
- `modules/ai/OfficeAiBridge/src/Application/OfficeMcpAuthority.php` — `FlexCrm\Modules\OfficeAiBridge\Application\OfficeMcpAuthority`
- `modules/ai/OfficeAiBridge/src/Application/OfficeRunAuthority.php` — `FlexCrm\Modules\OfficeAiBridge\Application\OfficeRunAuthority`
- `modules/audit/src/Application/Ports/AuditArchiveCopy.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditArchiveCopy`
- `modules/audit/src/Application/Ports/AuditArchives.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditArchives`
- `modules/audit/src/Application/Ports/AuditEncryptionIntents.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditEncryptionIntents`
- `modules/audit/src/Application/Ports/AuditLogRepository.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository`
- `modules/audit/src/Application/Ports/AuditOutboxCarrier.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditOutboxCarrier`
- `modules/audit/src/Application/Ports/AuditOutboxLoad.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditOutboxLoad`
- `modules/audit/src/Application/Ports/AuditPartitions.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditPartitions`
- `modules/audit/src/Application/Ports/AuditSeals.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditSeals`
- `modules/audit/src/Application/Ports/AuditTransportState.php` — `FlexCrm\Modules\Audit\Application\Ports\AuditTransportState`
- `modules/audit/src/Contracts/AuditAnchor.php` — `FlexCrm\Modules\Audit\Contracts\AuditAnchor`
- `modules/audit/src/Contracts/AuditArchiveStorage.php` — `FlexCrm\Modules\Audit\Contracts\AuditArchiveStorage`
- `modules/audit/src/Contracts/AuditJsonCanonicalizer.php` — `FlexCrm\Modules\Audit\Contracts\AuditJsonCanonicalizer`
- `modules/audit/src/Contracts/AuditSigner.php` — `FlexCrm\Modules\Audit\Contracts\AuditSigner`
- `modules/audit/src/Contracts/AuditSubjectEncryption.php` — `FlexCrm\Modules\Audit\Contracts\AuditSubjectEncryption`
- `modules/audit/src/Infrastructure/Security/AuditWireAdmission.php` — `FlexCrm\Modules\Audit\Infrastructure\Security\AuditWireAdmission`
- `modules/central/AiMetering/src/Application/Ports/CreditReservations.php` — `FlexCrm\Modules\AiMetering\Application\Ports\CreditReservations`
- `modules/central/AiMetering/src/Application/Ports/CreditSettlement.php` — `FlexCrm\Modules\AiMetering\Application\Ports\CreditSettlement`
- `modules/central/AiMetering/src/Application/Ports/MeteringLedger.php` — `FlexCrm\Modules\AiMetering\Application\Ports\MeteringLedger`
- `modules/central/AiMetering/src/Application/Ports/RateCards.php` — `FlexCrm\Modules\AiMetering\Application\Ports\RateCards`
- `modules/central/AiMetering/src/Application/Ports/TarifflerAuthority.php` — `FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority`
- `modules/central/AiMetering/src/Application/Ports/WireNonceStore.php` — `FlexCrm\Modules\AiMetering\Application\Ports\WireNonceStore`
- `modules/central/Entitlements/src/Contracts/AccountEntitlementSeeder.php` — `FlexCrm\Modules\Entitlements\Contracts\AccountEntitlementSeeder`
- `modules/central/Entitlements/src/Contracts/EntitlementReader.php` — `FlexCrm\Modules\Entitlements\Contracts\EntitlementReader`
- `modules/central/Entitlements/src/Contracts/VerifiedAuthorityGrant.php` — `FlexCrm\Modules\Entitlements\Contracts\VerifiedAuthorityGrant`
- `modules/central/GlobalIdentity/src/Contracts/PatAuthorization.php` — `FlexCrm\Modules\GlobalIdentity\Contracts\PatAuthorization`
- `modules/central/GlobalIdentity/src/Contracts/RevocationProof.php` — `FlexCrm\Modules\GlobalIdentity\Contracts\RevocationProof`
- `modules/central/GlobalIdentity/src/Contracts/SignedIdentityTokens.php` — `FlexCrm\Modules\GlobalIdentity\Contracts\SignedIdentityTokens`
- `modules/central/GlobalIdentity/src/Contracts/SigningKeys.php` — `FlexCrm\Modules\GlobalIdentity\Contracts\SigningKeys`
- `modules/central/GlobalIdentity/src/Contracts/TenantInvitationAcceptor.php` — `FlexCrm\Modules\GlobalIdentity\Contracts\TenantInvitationAcceptor`
- `modules/central/Provisioning/src/Application/Ports/ProvisionAccountStore.php` — `FlexCrm\Modules\Provisioning\Application\Ports\ProvisionAccountStore`
- `modules/central/Provisioning/src/Application/Ports/ProvisioningSteps.php` — `FlexCrm\Modules\Provisioning\Application\Ports\ProvisioningSteps`
- `modules/central/Provisioning/src/Application/Ports/SagaLeaseStore.php` — `FlexCrm\Modules\Provisioning\Application\Ports\SagaLeaseStore`
- `modules/crm/Calendar/src/Contracts/CalDavTransport.php` — `FlexCrm\Modules\Calendar\Contracts\CalDavTransport`
- `modules/crm/Calendar/src/Contracts/CaldavCodec.php` — `FlexCrm\Modules\Calendar\Contracts\CaldavCodec`
- `modules/crm/Calendar/src/Contracts/CaldavObjectStore.php` — `FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore`
- `modules/crm/Calendar/src/Contracts/CaldavPasswordStore.php` — `FlexCrm\Modules\Calendar\Contracts\CaldavPasswordStore`
- `modules/crm/Calendar/src/Contracts/CalendarCredentialRouting.php` — `FlexCrm\Modules\Calendar\Contracts\CalendarCredentialRouting`
- `modules/crm/Calendar/src/Contracts/CalendarDirectoryStore.php` — `FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore`
- `modules/crm/Calendar/src/Contracts/CalendarEventStore.php` — `FlexCrm\Modules\Calendar\Contracts\CalendarEventStore`
- `modules/crm/Calendar/src/Contracts/CalendarSyncStore.php` — `FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore`
- `modules/crm/Calendar/src/Contracts/CalendarWakeupStore.php` — `FlexCrm\Modules\Calendar\Contracts\CalendarWakeupStore`
- `modules/crm/Calendar/src/Contracts/CanonicalCalendarJson.php` — `FlexCrm\Modules\Calendar\Contracts\CanonicalCalendarJson`
- `modules/crm/Calendar/src/Contracts/PublicBookingRateLimiter.php` — `FlexCrm\Modules\Calendar\Contracts\PublicBookingRateLimiter`
- `modules/crm/Calendar/src/Contracts/PublicBookingStore.php` — `FlexCrm\Modules\Calendar\Contracts\PublicBookingStore`
- `modules/crm/Calendar/src/Contracts/SyncKeyRing.php` — `FlexCrm\Modules\Calendar\Contracts\SyncKeyRing`
- `modules/crm/Calendar/src/Contracts/SyncSecretCipher.php` — `FlexCrm\Modules\Calendar\Contracts\SyncSecretCipher`
- `modules/crm/Crm/src/Application/Activity/Ports/ActivityRepository.php` — `FlexCrm\Modules\Crm\Application\Activity\Ports\ActivityRepository`
- `modules/crm/Crm/src/Application/Analytics/Ports/AnalyticsRepository.php` — `FlexCrm\Modules\Crm\Application\Analytics\Ports\AnalyticsRepository`
- `modules/crm/Crm/src/Application/Consent/Ports/MarketingConsentStore.php` — `FlexCrm\Modules\Crm\Application\Consent\Ports\MarketingConsentStore`
- `modules/crm/Crm/src/Application/Consent/Ports/UnsubscribeTokenResolver.php` — `FlexCrm\Modules\Crm\Application\Consent\Ports\UnsubscribeTokenResolver`
- `modules/crm/Crm/src/Application/Conversation/Ports/ConversationRepository.php` — `FlexCrm\Modules\Crm\Application\Conversation\Ports\ConversationRepository`
- `modules/crm/Crm/src/Application/Deal/Ports/DealItemsRepository.php` — `FlexCrm\Modules\Crm\Application\Deal\Ports\DealItemsRepository`
- `modules/crm/Crm/src/Application/Health/Ports/AccountHealthRepository.php` — `FlexCrm\Modules\Crm\Application\Health\Ports\AccountHealthRepository`
- `modules/crm/Crm/src/Application/Lead/Ports/LeadModeRepository.php` — `FlexCrm\Modules\Crm\Application\Lead\Ports\LeadModeRepository`
- `modules/crm/Crm/src/Application/Relation/Ports/RelationRepository.php` — `FlexCrm\Modules\Crm\Application\Relation\Ports\RelationRepository`
- `modules/crm/Crm/src/Application/Request/Ports/ConversionRepository.php` — `FlexCrm\Modules\Crm\Application\Request\Ports\ConversionRepository`
- `modules/crm/Crm/src/Application/Stage/Ports/SalesEventPublisher.php` — `FlexCrm\Modules\Crm\Application\Stage\Ports\SalesEventPublisher`
- `modules/crm/Crm/src/Application/Stage/Ports/SalesRecordRepository.php` — `FlexCrm\Modules\Crm\Application\Stage\Ports\SalesRecordRepository`
- `modules/crm/Crm/src/Application/Stage/Ports/SalesStateMachine.php` — `FlexCrm\Modules\Crm\Application\Stage\Ports\SalesStateMachine`
- `modules/crm/Crm/src/Application/Wakeups/Ports/CrmWakeupRepository.php` — `FlexCrm\Modules\Crm\Application\Wakeups\Ports\CrmWakeupRepository`
- `modules/crm/Crm/src/Contracts/CrmRecordRepository.php` — `FlexCrm\Modules\Crm\Contracts\CrmRecordRepository`
- `modules/crm/Crm/src/Contracts/DuplicateSearchRepository.php` — `FlexCrm\Modules\Crm\Contracts\DuplicateSearchRepository`
- `modules/crm/Crm/src/Contracts/DuplicateVisibility.php` — `FlexCrm\Modules\Crm\Contracts\DuplicateVisibility`
- `modules/crm/Crm/src/Contracts/EntityMergeRepository.php` — `FlexCrm\Modules\Crm\Contracts\EntityMergeRepository`
- `modules/crm/Crm/src/Contracts/IdempotencyRepository.php` — `FlexCrm\Modules\Crm\Contracts\IdempotencyRepository`
- `modules/crm/Crm/src/Contracts/MergeEventPublisher.php` — `FlexCrm\Modules\Crm\Contracts\MergeEventPublisher`
- `modules/crm/DynamicProcesses/src/Application/Approval/AbsenceLookup.php` — `FlexCrm\Modules\DynamicProcesses\Application\Approval\AbsenceLookup`
- `modules/crm/DynamicProcesses/src/Application/Approval/ApproverDirectory.php` — `FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory`
- `modules/crm/DynamicProcesses/src/Application/Projection/Ports/ProjectionRepository.php` — `FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\ProjectionRepository`
- `modules/crm/DynamicProcesses/src/Application/Projection/Ports/SmartProcessQueryRepository.php` — `FlexCrm\Modules\DynamicProcesses\Application\Projection\Ports\SmartProcessQueryRepository`
- `modules/crm/DynamicProcesses/src/Application/Runtime/WorkflowEvents.php` — `FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowEvents`
- `modules/crm/DynamicProcesses/src/Application/Runtime/WorkflowRepository.php` — `FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowRepository`
- `modules/crm/DynamicProcesses/src/Application/Runtime/WorkflowTransitions.php` — `FlexCrm\Modules\DynamicProcesses\Application\Runtime\WorkflowTransitions`
- `modules/crm/DynamicProcesses/src/Application/SmartProcess/Ports/SmartProcessEvents.php` — `FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessEvents`
- `modules/crm/DynamicProcesses/src/Application/SmartProcess/Ports/SmartProcessQuota.php` — `FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessQuota`
- `modules/crm/DynamicProcesses/src/Application/SmartProcess/Ports/SmartProcessRepository.php` — `FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\SmartProcessRepository`
- `modules/crm/DynamicProcesses/src/Application/SmartProcess/Ports/VerticalBlueprintRepository.php` — `FlexCrm\Modules\DynamicProcesses\Application\SmartProcess\Ports\VerticalBlueprintRepository`
- `modules/crm/DynamicProcesses/src/Application/Wakeups/WorkflowWakeups.php` — `FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups`
- `modules/crm/DynamicProcesses/src/Contracts/DynamicProcessesVerticalRegistryContract.php` — `FlexCrm\Modules\DynamicProcesses\Contracts\DynamicProcessesVerticalRegistryContract`
- `modules/crm/OrgStructure/src/Contracts/AccessProofContract.php` — `FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract`
- `modules/crm/OrgStructure/src/Contracts/VerticalSlotReader.php` — `FlexCrm\Modules\OrgStructure\Contracts\VerticalSlotReader`
- `modules/crm/OrgStructure/src/Presentation/Http/Requests/OrgMutationPolicy.php` — `FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgMutationPolicy`
- `modules/crm/Tasks/src/Application/Checklist/Ports/ChecklistRepository.php` — `FlexCrm\Modules\Tasks\Application\Checklist\Ports\ChecklistRepository`
- `modules/crm/Tasks/src/Application/Dependency/Ports/DependencyRepository.php` — `FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository`
- `modules/crm/Tasks/src/Application/Kpi/Ports/PerformanceRepository.php` — `FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository`
- `modules/crm/Tasks/src/Application/Project/Ports/PlanningRepository.php` — `FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository`
- `modules/crm/Tasks/src/Application/Recurrence/Ports/RecurrenceDateExpander.php` — `FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceDateExpander`
- `modules/crm/Tasks/src/Application/Recurrence/Ports/RecurrenceInstancePublisher.php` — `FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceInstancePublisher`
- `modules/crm/Tasks/src/Application/Recurrence/Ports/RecurrenceRepository.php` — `FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceRepository`
- `modules/crm/Tasks/src/Application/Task/Ports/TaskDeadlineRepository.php` — `FlexCrm\Modules\Tasks\Application\Task\Ports\TaskDeadlineRepository`
- `modules/crm/Tasks/src/Application/Task/Ports/TaskEventPublisher.php` — `FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher`
- `modules/crm/Tasks/src/Application/Task/Ports/TaskParticipantRepository.php` — `FlexCrm\Modules\Tasks\Application\Task\Ports\TaskParticipantRepository`
- `modules/crm/Tasks/src/Application/Task/Ports/TaskRepository.php` — `FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository`
- `modules/crm/Tasks/src/Application/Template/Ports/TaskTemplateRepository.php` — `FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository`
- `modules/crm/Tasks/src/Application/TimeLog/Ports/TimerRepository.php` — `FlexCrm\Modules\Tasks\Application\TimeLog\Ports\TimerRepository`
- `modules/crm/Tasks/src/Contracts/TargetMetadataResolverContract.php` — `FlexCrm\Modules\Tasks\Contracts\TargetMetadataResolverContract`
- `modules/crm/Tasks/src/Contracts/TasksVerticalRegistryContract.php` — `FlexCrm\Modules\Tasks\Contracts\TasksVerticalRegistryContract`
- `modules/crm/Tasks/src/Domain/Template/BusinessCalendarContract.php` — `FlexCrm\Modules\Tasks\Domain\Template\BusinessCalendarContract`
- `modules/crm/VerticalHost/src/Contracts/VerticalModuleContract.php` — `FlexCrm\Modules\VerticalHost\Contracts\VerticalModuleContract`
- `modules/feed/src/Application/Erasure/Ports/ErasureAuditEvidence.php` — `FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureAuditEvidence`
- `modules/feed/src/Application/Erasure/Ports/ErasureJobs.php` — `FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureJobs`
- `modules/feed/src/Application/Erasure/Ports/ErasureParticipants.php` — `FlexCrm\Modules\Messenger\Application\Erasure\Ports\ErasureParticipants`
- `modules/feed/src/Application/Erasure/Ports/FinalizeErasure.php` — `FlexCrm\Modules\Messenger\Application\Erasure\Ports\FinalizeErasure`
- `modules/feed/src/Application/Ports/ActivityStream.php` — `FlexCrm\Modules\Feed\Application\Ports\ActivityStream`
- `modules/feed/src/Application/Ports/AnnouncementTargets.php` — `FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets`
- `modules/feed/src/Application/Ports/FeedActivityAccess.php` — `FlexCrm\Modules\Feed\Application\Ports\FeedActivityAccess`
- `modules/feed/src/Application/Ports/FeedEntitlements.php` — `FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements`
- `modules/feed/src/Application/Ports/FeedEvents.php` — `FlexCrm\Modules\Feed\Application\Ports\FeedEvents`
- `modules/feed/src/Application/Ports/FeedIdGenerator.php` — `FlexCrm\Modules\Feed\Application\Ports\FeedIdGenerator`
- `modules/feed/src/Application/Ports/FeedPublication.php` — `FlexCrm\Modules\Feed\Application\Ports\FeedPublication`
- `modules/feed/src/Application/Ports/FeedTransaction.php` — `FlexCrm\Modules\Feed\Application\Ports\FeedTransaction`
- `modules/feed/src/Application/Ports/McpPollApproval.php` — `FlexCrm\Modules\Feed\Application\Ports\McpPollApproval`
- `modules/feed/src/Application/Ports/PollKeyCipher.php` — `FlexCrm\Modules\Feed\Application\Ports\PollKeyCipher`
- `modules/feed/src/Application/Ports/Polls.php` — `FlexCrm\Modules\Feed\Application\Ports\Polls`
- `modules/feed/src/Contracts/FeedContext.php` — `FlexCrm\Modules\Feed\Contracts\FeedContext`
- `modules/files/DocumentTemplates/src/Domain/Render/DocumentRenderer.php` — `FlexCrm\Modules\DocumentTemplates\Domain\Render\DocumentRenderer`
- `modules/files/DocumentTemplates/src/Domain/Render/RenderArtifactStore.php` — `FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderArtifactStore`
- `modules/files/DocumentTemplates/src/Domain/Render/RenderEntitlements.php` — `FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderEntitlements`
- `modules/files/DocumentTemplates/src/Domain/Render/RenderJobStore.php` — `FlexCrm\Modules\DocumentTemplates\Domain\Render\RenderJobStore`
- `modules/files/DocumentTemplates/src/Domain/Template/TemplateCatalog.php` — `FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateCatalog`
- `modules/files/DocumentTemplates/src/Domain/Template/TemplateSourceReader.php` — `FlexCrm\Modules\DocumentTemplates\Domain\Template\TemplateSourceReader`
- `modules/files/DocumentTemplates/src/Infrastructure/Persistence/Repositories/RenderLegalHoldRecorder.php` — `FlexCrm\Modules\DocumentTemplates\Infrastructure\Persistence\Repositories\RenderLegalHoldRecorder`
- `modules/files/DocumentVault/src/Contracts/BlobGcRepository.php` — `FlexCrm\Modules\DocumentVault\Contracts\BlobGcRepository`
- `modules/files/DocumentVault/src/Contracts/BlobObjectDeletion.php` — `FlexCrm\Modules\DocumentVault\Contracts\BlobObjectDeletion`
- `modules/files/DocumentVault/src/Contracts/BlobReader.php` — `FlexCrm\Modules\DocumentVault\Contracts\BlobReader`
- `modules/files/DocumentVault/src/Contracts/BlobUploadRepository.php` — `FlexCrm\Modules\DocumentVault\Contracts\BlobUploadRepository`
- `modules/files/DocumentVault/src/Contracts/ContentAddressStore.php` — `FlexCrm\Modules\DocumentVault\Contracts\ContentAddressStore`
- `modules/files/DocumentVault/src/Contracts/DownloadRepository.php` — `FlexCrm\Modules\DocumentVault\Contracts\DownloadRepository`
- `modules/files/DocumentVault/src/Contracts/EncryptedObjectWriter.php` — `FlexCrm\Modules\DocumentVault\Contracts\EncryptedObjectWriter`
- `modules/files/DocumentVault/src/Contracts/StagedUpload.php` — `FlexCrm\Modules\DocumentVault\Contracts\StagedUpload`
- `modules/files/DocumentVault/src/Contracts/StreamGrantCodec.php` — `FlexCrm\Modules\DocumentVault\Contracts\StreamGrantCodec`
- `modules/files/DocumentVault/src/Contracts/TusPartRepository.php` — `FlexCrm\Modules\DocumentVault\Contracts\TusPartRepository`
- `modules/files/DocumentVault/src/Contracts/TusPartStorage.php` — `FlexCrm\Modules\DocumentVault\Contracts\TusPartStorage`
- `modules/files/DocumentVault/src/Contracts/TusSession.php` — `FlexCrm\Modules\DocumentVault\Contracts\TusSession`
- `modules/files/DocumentVault/src/Contracts/TusStaging.php` — `FlexCrm\Modules\DocumentVault\Contracts\TusStaging`
- `modules/files/DocumentVault/src/Contracts/TusUploadRepository.php` — `FlexCrm\Modules\DocumentVault\Contracts\TusUploadRepository`
- `modules/files/DocumentVault/src/Contracts/UploadScanner.php` — `FlexCrm\Modules\DocumentVault\Contracts\UploadScanner`
- `modules/files/DocumentVault/src/Contracts/VaultKeyManagement.php` — `FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement`
- `modules/files/DocumentVault/src/Contracts/VaultScope.php` — `FlexCrm\Modules\DocumentVault\Contracts\VaultScope`
- `modules/files/DocumentVault/src/Contracts/WrappedKeyRepository.php` — `FlexCrm\Modules\DocumentVault\Contracts\WrappedKeyRepository`
- `modules/files/DocumentVault/src/Domain/Acl/AccessibleNodeRepository.php` — `FlexCrm\Modules\DocumentVault\Domain\Acl\AccessibleNodeRepository`
- `modules/files/DocumentVault/src/Domain/Acl/AclCommitFence.php` — `FlexCrm\Modules\DocumentVault\Domain\Acl\AclCommitFence`
- `modules/files/DocumentVault/src/Domain/Acl/EntityAclProjectionRepository.php` — `FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclProjectionRepository`
- `modules/files/DocumentVault/src/Domain/Acl/OrgProjectionRepository.php` — `FlexCrm\Modules\DocumentVault\Domain\Acl\OrgProjectionRepository`
- `modules/files/DocumentVault/src/Domain/Acl/SubjectDirectory.php` — `FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory`
- `modules/files/DocumentVault/src/Domain/LegalHold/LegalHoldRepository.php` — `FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository`
- `modules/files/DocumentVault/src/Domain/StorageGauge/StorageGaugeRepository.php` — `FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGaugeRepository`
- `modules/files/DocumentVault/src/Infrastructure/AiBridge/ApprovalRoleDirectory.php` — `FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\ApprovalRoleDirectory`
- `modules/files/DocumentVault/src/Infrastructure/AiBridge/ApprovedProposalAuthority.php` — `FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\ApprovedProposalAuthority`
- `modules/files/DocumentVault/src/Infrastructure/AiBridge/OfficeAccessAuthority.php` — `FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficeAccessAuthority`
- `modules/files/DocumentVault/src/Infrastructure/AiBridge/OfficeRateCard.php` — `FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge\OfficeRateCard`
- `modules/files/DocumentVault/src/Infrastructure/Consumers/VerifiedAclDeliveryContext.php` — `FlexCrm\Modules\DocumentVault\Infrastructure\Consumers\VerifiedAclDeliveryContext`
- `modules/files/DocumentVault/src/Infrastructure/Vaulter/VaultTransaction.php` — `FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaultTransaction`
- `modules/files/OfficeCollab/src/Domain/Collaboration/DocumentDriveRepository.php` — `FlexCrm\Modules\OfficeCollab\Domain\Collaboration\DocumentDriveRepository`
- `modules/files/OfficeCollab/src/Domain/Exchange/DocxArtifactStore.php` — `FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxArtifactStore`
- `modules/files/OfficeCollab/src/Domain/Exchange/DocxExchangeJobs.php` — `FlexCrm\Modules\OfficeCollab\Domain\Exchange\DocxExchangeJobs`
- `modules/files/OfficeCollab/src/Domain/Review/ReviewBridgeEvents.php` — `FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewBridgeEvents`
- `modules/files/OfficeCollab/src/Domain/Review/ReviewComments.php` — `FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewComments`
- `modules/files/OfficeCollab/src/Domain/Review/ReviewPins.php` — `FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewPins`
- `modules/files/OfficeCollab/src/Domain/Review/ReviewSuggestions.php` — `FlexCrm\Modules\OfficeCollab\Domain\Review\ReviewSuggestions`
- `modules/files/OfficeCollab/src/Domain/Revocation/ControlPublisher.php` — `FlexCrm\Modules\OfficeCollab\Domain\Revocation\ControlPublisher`
- `modules/files/OfficeCollab/src/Domain/Revocation/PermissionVersionsRepository.php` — `FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository`
- `modules/files/Spreadsheets/src/Application/Token/SheetEntitlementReader.php` — `FlexCrm\Modules\Spreadsheets\Application\Token\SheetEntitlementReader`
- `modules/files/Spreadsheets/src/Contracts/SheetScope.php` — `FlexCrm\Modules\Spreadsheets\Contracts\SheetScope`
- `modules/files/Spreadsheets/src/Contracts/SheetTarget.php` — `FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget`
- `modules/files/Spreadsheets/src/Domain/Command/SheetCommandJournal.php` — `FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandJournal`
- `modules/files/Spreadsheets/src/Domain/Command/SheetPermissionFence.php` — `FlexCrm\Modules\Spreadsheets\Domain\Command\SheetPermissionFence`
- `modules/files/Spreadsheets/src/Domain/Projection/SheetProjectionRepository.php` — `FlexCrm\Modules\Spreadsheets\Domain\Projection\SheetProjectionRepository`
- `modules/messenger/src/Application/Ports/AgentReplyRetention.php` — `FlexCrm\Modules\Messenger\Application\Ports\AgentReplyRetention`
- `modules/messenger/src/Application/Ports/AttachmentRepository.php` — `FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository`
- `modules/messenger/src/Application/Ports/ChannelRepository.php` — `FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository`
- `modules/messenger/src/Application/Ports/ChatGateway.php` — `FlexCrm\Modules\Messenger\Application\Ports\ChatGateway`
- `modules/messenger/src/Application/Ports/ContentAddressedStorage.php` — `FlexCrm\Modules\Messenger\Application\Ports\ContentAddressedStorage`
- `modules/messenger/src/Application/Ports/EntityDiscussions/EntityAclAuthority.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority`
- `modules/messenger/src/Application/Ports/EntityDiscussions/EntityAclCache.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache`
- `modules/messenger/src/Application/Ports/EntityDiscussions/EntityCapabilityVerifier.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityCapabilityVerifier`
- `modules/messenger/src/Application/Ports/EntityDiscussions/EntityChannelRepository.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository`
- `modules/messenger/src/Application/Ports/EntityDiscussions/EntityDiscussionEvents.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents`
- `modules/messenger/src/Application/Ports/EntityDiscussions/EntityMessageSearch.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityMessageSearch`
- `modules/messenger/src/Application/Ports/EntityDiscussions/EntitySubscriptions.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions`
- `modules/messenger/src/Application/Ports/EntityDiscussions/MentionFanOutQueue.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionFanOutQueue`
- `modules/messenger/src/Application/Ports/EntityDiscussions/MentionNotifications.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionNotifications`
- `modules/messenger/src/Application/Ports/EntityDiscussions/MentionRecipientDirectory.php` — `FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionRecipientDirectory`
- `modules/messenger/src/Application/Ports/MalwareScanner.php` — `FlexCrm\Modules\Messenger\Application\Ports\MalwareScanner`
- `modules/messenger/src/Application/Ports/MessageIndex.php` — `FlexCrm\Modules\Messenger\Application\Ports\MessageIndex`
- `modules/messenger/src/Application/Ports/MessengerTransaction.php` — `FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction`
- `modules/messenger/src/Application/Ports/Omnichannel/OmnichannelIngressQueue.php` — `FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelIngressQueue`
- `modules/messenger/src/Application/Ports/Omnichannel/OmnichannelMessages.php` — `FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\OmnichannelMessages`
- `modules/messenger/src/Application/Ports/Omnichannel/ProcessOmnichannelWebhook.php` — `FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\ProcessOmnichannelWebhook`
- `modules/messenger/src/Application/Ports/Omnichannel/ProxymaEgress.php` — `FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\ProxymaEgress`
- `modules/messenger/src/Application/Ports/Omnichannel/TelegramRateLimiter.php` — `FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\TelegramRateLimiter`
- `modules/messenger/src/Application/Ports/RecipientDirectory.php` — `FlexCrm\Modules\Messenger\Application\Ports\RecipientDirectory`
- `modules/messenger/src/Application/Ports/SpaceChatGateway.php` — `FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway`
- `modules/messenger/src/Application/Ports/UploadSessions.php` — `FlexCrm\Modules\Messenger\Application\Ports\UploadSessions`
- `modules/messenger/src/Application/Ports/VaulterMediaAuthority.php` — `FlexCrm\Modules\Messenger\Application\Ports\VaulterMediaAuthority`
- `modules/messenger/src/Application/Ports/VoiceWaveforms.php` — `FlexCrm\Modules\Messenger\Application\Ports\VoiceWaveforms`
- `modules/messenger/src/Application/Webhooks/Ports/ProxymaWebhookDelivery.php` — `FlexCrm\Modules\Audit\Application\Webhooks\Ports\ProxymaWebhookDelivery`
- `modules/messenger/src/Application/Webhooks/Ports/WebhookControlStore.php` — `FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookControlStore`
- `modules/messenger/src/Application/Webhooks/Ports/WebhookDeliveryStore.php` — `FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookDeliveryStore`
- `modules/messenger/src/Application/Webhooks/Ports/WebhookEventProjection.php` — `FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookEventProjection`
- `modules/messenger/src/Application/Webhooks/Ports/WebhookFanoutStore.php` — `FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookFanoutStore`
- `modules/messenger/src/Application/Webhooks/Ports/WebhookSecretCipher.php` — `FlexCrm\Modules\Audit\Application\Webhooks\Ports\WebhookSecretCipher`
- `modules/messenger/src/Infrastructure/AiBridge/AgentReplySlot.php` — `FlexCrm\Modules\Messenger\Infrastructure\AiBridge\AgentReplySlot`
- `modules/notifications/src/Application/Ports/ChannelVersions.php` — `FlexCrm\Modules\Notifications\Application\Ports\ChannelVersions`
- `modules/notifications/src/Application/Ports/NotificationEventStore.php` — `FlexCrm\Modules\Notifications\Application\Ports\NotificationEventStore`
- `modules/notifications/src/Application/Ports/Notifications.php` — `FlexCrm\Modules\Notifications\Application\Ports\Notifications`
- `modules/notifications/src/Application/Ports/RealtimeChannelAccess.php` — `FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelAccess`
- `modules/notifications/src/Application/Ports/RealtimeChannelResources.php` — `FlexCrm\Modules\Notifications\Application\Ports\RealtimeChannelResources`
- `modules/notifications/src/Application/Ports/RealtimeIntents.php` — `FlexCrm\Modules\Notifications\Application\Ports\RealtimeIntents`
- `modules/notifications/src/Application/Ports/RealtimeSessions.php` — `FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions`
- `modules/notifications/src/Contracts/DigestMailer.php` — `FlexCrm\Modules\Notifications\Contracts\DigestMailer`
- `modules/notifications/src/Contracts/RealtimeChannelNames.php` — `FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames`
- `modules/notifications/src/Infrastructure/Realtime/NotificationWireAdmission.php` — `FlexCrm\Modules\Notifications\Infrastructure\Realtime\NotificationWireAdmission`
- `modules/notifications/src/Presentation/Http/RealtimePrincipalResolver.php` — `FlexCrm\Modules\Notifications\Presentation\Http\RealtimePrincipalResolver`
- `packages/kernel/src/Entitlements/PreparedEntityCap.php` — `FlexChassis\Kernel\Entitlements\PreparedEntityCap`
- `packages/kernel/src/Events/DomainEvent.php` — `FlexChassis\Kernel\Events\DomainEvent`
- `packages/kernel/src/Events/EventCodec.php` — `FlexChassis\Kernel\Events\EventCodec`
- `packages/kernel/src/Ports/PersonalDataMarker.php` — `FlexChassis\Kernel\Ports\PersonalDataMarker`
- `packages/kernel/src/Ports/RetentionPolicy.php` — `FlexChassis\Kernel\Ports\RetentionPolicy`
- `packages/testing/src/DatabaseCatalog.php` — `FlexChassis\Testing\DatabaseCatalog`

---

## 4. Файлы `*McpTool*` и `contracts/**/mcp*.json`

### 4.1. Файлы `*McpTool*` (11)

| Путь | Назначение / описанные тулы |
| --- | --- |
| [McpToolConfirmation.php](file:///home/vostrikov/projects/flexcrm/modules/ai/McpHub/src/Contracts/McpToolConfirmation.php) | DTO подтверждения вызова тула (0 тулов) |
| [McpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/ai/McpHub/src/Contracts/McpToolContributor.php) | Интерфейс контрибьютора (0 тулов) |
| [AuditMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Infrastructure/Mcp/AuditMcpToolContributor.php) | Фильтрует `audit.*` из `contracts/comms/mcp-tools.json` (**3 тула**) |
| [CrmMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/crm/Crm/src/Presentation/Mcp/CrmMcpToolContributor.php) | Загружает и валидирует `contracts/crm/mcp-tools.json` (`COUNTS = ['crm' => 15, 'tasks' => 9, 'proc' => 4, 'sp' => 3]`, **31 тул**) |
| [FeedMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/feed/src/Infrastructure/Mcp/FeedMcpToolContributor.php) | Фильтрует `soc.*` из `contracts/comms/mcp-tools.json` (**13 тулов**) |
| [FilesMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/files/DocumentVault/src/Presentation/Mcp/FilesMcpToolContributor.php) | Загружает и валидирует `contracts/files/mcp-tools.json` (`vaulter.*`, `office.*`, **14 тулов**) |
| [MessengerMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/messenger/src/Infrastructure/Mcp/MessengerMcpToolContributor.php) | Фильтрует `comms.*` из `contracts/comms/mcp-tools.json` (**11 тулов**) |
| [NotificationsMcpToolContributor.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/src/Infrastructure/Mcp/NotificationsMcpToolContributor.php) | Фильтрует `ntf.*` из `contracts/comms/mcp-tools.json` (**3 тула**) |
| [NotificationsMcpToolContributorTest.php](file:///home/vostrikov/projects/flexcrm/modules/notifications/tests/Unit/NotificationsMcpToolContributorTest.php) | Unit-тест контрибьютора уведомлений |
| [McpToolPort.php](file:///home/vostrikov/projects/flexcrm/packages/kernel/src/Ports/McpToolPort.php) | Базовый порт исполнения MCP-тула (0 тулов) |
| [McpToolBindingCollector.php](file:///home/vostrikov/projects/flexcrm/tools/phpstan/Collectors/McpToolBindingCollector.php) | PHPStan-коллектор привязок MCP-тулов |

### 4.2. Файлы `contracts/**/mcp*.json` (6)

| Путь | Кол-во тулов | Разбивка по namespace |
| --- | --- | --- |
| [mcp-catalog.generated.json](file:///home/vostrikov/projects/flexcrm/contracts/api/v1/mcp-catalog.generated.json) | **133** | `att`: 13, `audit`: 3, `billing`: 2, `cal`: 12, `commerce`: 8, `comms`: 11, `construction`: 17, `crm`: 15, `flex`: 3, `kb`: 3, `ntf`: 3, `office`: 7, `proc`: 4, `soc`: 13, `sp`: 3, `tasks`: 9, `vaulter`: 7 |
| [mcp-tools.json](file:///home/vostrikov/projects/flexcrm/contracts/comms/mcp-tools.json) | **30** | `comms`: 11, `soc`: 13, `ntf`: 3, `audit`: 3 |
| [mcp-tools.json](file:///home/vostrikov/projects/flexcrm/contracts/crm/mcp-tools.json) | **31** | `crm`: 15, `tasks`: 9, `proc`: 4, `sp`: 3 |
| [mcp-tools.json](file:///home/vostrikov/projects/flexcrm/contracts/files/mcp-tools.json) | **14** | `vaulter`: 7, `office`: 7 |
| [mcp-tool-descriptor.schema.json](file:///home/vostrikov/projects/flexcrm/contracts/_shared/mcp-tool-descriptor.schema.json) | **0** *(JSON Schema)* | — |
| [mcp-schema-lint-rules.json](file:///home/vostrikov/projects/flexcrm/contracts/ai/mcp-schema-lint-rules.json) | **0** *(правила линтера)* | — |

---

## 5. Состав файлов и контрактов AiFina на `HEAD = 47ff495`

### 5.1. Контракты `contracts/central/aifina-*` (2)

- [aifina-accounting-fact.v1.schema.json](file:///home/vostrikov/projects/flexcrm/contracts/central/aifina-accounting-fact.v1.schema.json) — JSON Schema `urn:flexcrm:central:billium.accounting.fact.v1` (`title: "Billium accounting fact"`, `schema: "billium.accounting.fact.v1"`).
- [aifina-asyncapi.yaml](file:///home/vostrikov/projects/flexcrm/contracts/central/aifina-asyncapi.yaml) — AsyncAPI `3.0.0` (`title: FlexCRM AiFina export`, канал `billing/{environment}/{sellerRef}/accounting-facts`, операция `emitAccountingFact`, сообщение `billing.aifina.fact_emitted`).

### 5.2. Файлы и упоминания `aifina` в `modules/**`

**Файлы в `modules/central/SaasBilling/` (10):**
- [AiFinaExportPort.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Contracts/AiFinaExportPort.php) — `FlexCrm\Modules\SaasBilling\Contracts\AiFinaExportPort` (`PRIMARY_CONSUMER = 'aifina_gl_primary'`, `PUSH_CONSUMER = 'aifina_gl_push'`)
- [ExportAiFinaFactsHandler.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Application/ExportAiFinaFactsHandler.php) — `FlexCrm\Modules\SaasBilling\Application\ExportAiFinaFactsHandler`
- [AckAiFinaCursorHandler.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Application/AckAiFinaCursorHandler.php) — `FlexCrm\Modules\SaasBilling\Application\AckAiFinaCursorHandler`
- [AiFinaExportController.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Presentation/Http/Controllers/AiFinaExportController.php) — `FlexCrm\Modules\SaasBilling\Presentation\Http\Controllers\AiFinaExportController` (роуты `/api/v1/aifina/facts`, `/api/v1/aifina/cursors/ack`, `/api/v1/aifina/reconciliation/account-62`)
- [AiFinaEventPublisher.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Infrastructure/Accounting/AiFinaEventPublisher.php) — событие `billing.aifina.fact_emitted`
- [AiFinaExportCursorRepository.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Infrastructure/Accounting/AiFinaExportCursorRepository.php) — таблицы `billing.cp_aifina_facts`, `billing.cp_aifina_export_cursors`
- [AiFinaReconciliationRepository.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/src/Infrastructure/Accounting/AiFinaReconciliationRepository.php) — таблица `billing.cp_aifina_reconciliation_runs`
- [AiFinaAccountingFactDeterminismTest.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/tests/Contract/AiFinaAccountingFactDeterminismTest.php)
- [AiFinaCursorAndReconciliationRlsTest.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/tests/Feature/AiFinaCursorAndReconciliationRlsTest.php)
- [AiFinaEventPublisherTest.php](file:///home/vostrikov/projects/flexcrm/modules/central/SaasBilling/tests/Unit/AiFinaEventPublisherTest.php)

**Прочие упоминания `aifina` в `modules/**` (4 файла):**
- [AuditEventNames.php](file:///home/vostrikov/projects/flexcrm/modules/audit/src/Domain/AuditEventNames.php#L34) — маппинг `'billing.aifina.fact_emitted' => 'aifina_fact'`
- [attendance-tables.sql](file:///home/vostrikov/projects/flexcrm/modules/crm/Attendance/src/Infrastructure/Eloquent/attendance-tables.sql#L195) — `CHECK (target_system IN ('aifina','1c_zup_enterprisedata','1c_zup_xlsx'))`
- [CanonicalToolRegistry.php](file:///home/vostrikov/projects/flexcrm/modules/ai/AgentRuntime/src/Application/Services/CanonicalToolRegistry.php#L21) — фильтр/запрет имени тула по regex `/(?:\A|[._])(?:marketing|campaign|campaigns|psp|aifina)(?:[._]|\z)/`
- [TenantCommerceContractsAndMcpTest.php](file:///home/vostrikov/projects/flexcrm/modules/crm/TenantCommerce/tests/Contract/TenantCommerceContractsAndMcpTest.php#L78) — assertion отсутствия `aifina` в MCP-реестре `TenantCommerce`
