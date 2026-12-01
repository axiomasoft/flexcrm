# Live `.private-vendor/*` Exact Package, Namespace & SPI Catalog

## Repository: `.private-vendor/agenthub`
```text
## HEAD (no branch)
```

## Repository: `.private-vendor/agentools-platform`
```text
## HEAD (no branch)
```
- **`agentools/bakeoff-php`** (`agentools-platform/bakeoff/php/composer.json`, php: `>=8.3`)
- **`agentools/conformance`** (`agentools-platform/conformance/composer.json`, php: `-`)
  - PSR-4: `{"AgenTools\\Conformance\\": "src/Conformance/"}`
- **`agentools/consumer-php-dev`** (`agentools-platform/consumers/php/dev/composer.json`, php: `>=8.3`)
- **`agentools/consumer-php-production`** (`agentools-platform/consumers/php/production/composer.json`, php: `>=8.3`)
- **`agentools/consumer-release-php`** (`agentools-platform/consumers/release/php/composer.json`, php: `>=8.3`)
- **`agentools/platform-chatom-bridge`** (`agentools-platform/extensions/chatom/composer.json`, php: `>=8.4`)
  - PSR-4: `{"AgenToolsPlatform\\ChatomBridge\\": "src/"}`
- **`agentools/chatom-bridge-no-dev-proof`** (`agentools-platform/extensions/chatom/tests/no-dev/composer.json`, php: `>=8.4`)
- **`agentools/platform-filament`** (`agentools-platform/extensions/filament/composer.json`, php: `>=8.3`)
  - PSR-4: `{"AgenToolsPlatform\\Filament\\": "src/"}`
- **`agentools/platform-knowledge`** (`agentools-platform/extensions/knowledge/composer.json`, php: `>=8.3`)
  - PSR-4: `{"AgenToolsPlatform\\Knowledge\\": "src/"}`
- **`agentools/platform-loqum`** (`agentools-platform/extensions/loqum/composer.json`, php: `>=8.3`)
  - PSR-4: `{"AgenToolsPlatform\\Loqum\\": "src/"}`
- **`agentools/loqum-delivery-production-consumer`** (`agentools-platform/extensions/loqum/tests/Delivery/no-dev/composer.json`, php: `>=8.3`)
- **`agentools/loqum-production-consumer`** (`agentools-platform/extensions/loqum/tests/no-dev/composer.json`, php: `>=8.3`)
- **`agentools/platform-scheduler`** (`agentools-platform/extensions/scheduler/composer.json`, php: `>=8.3`)
  - PSR-4: `{"AgenToolsPlatform\\Scheduler\\": "src/"}`
- **`agentools/platform-chatom`** (`agentools-platform/packages/agentools-chatom/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AgenToolsPlatform\\Chatom\\": "src/"}`
- **`agentools/platform-core`** (`agentools-platform/packages/agentools-core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AgenToolsPlatform\\Core\\": "src/"}`
- **`agentools/platform-laravel`** (`agentools-platform/packages/agentools-laravel/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AgenToolsPlatform\\Laravel\\": "src/"}`
- **`agentools/platform-model-adapter`** (`agentools-platform/packages/agentools-model-adapter/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AgenToolsPlatform\\ModelAdapter\\": "src/"}`
- **`agentools/platform-postgres`** (`agentools-platform/packages/agentools-postgres/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AgenToolsPlatform\\Postgres\\": "src/"}`
- **`agentools/platform-testing`** (`agentools-platform/packages/agentools-testing/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AgenToolsPlatform\\Testing\\": "src/"}`
- **`agentools/private-platform-no-dev-fixture`** (`agentools-platform/packages/agentools-testing/tests/no-dev/composer.json`, php: `>=8.4 <8.7`)
- **`agentools/sdk`** (`agentools-platform/php/composer.json`, php: `>=8.3`)
  - PSR-4: `{"AgenTools\\": "src/"}`
  - Interfaces (155): `AgenToolsExamples\History\MessengerHistoryPort`, `AgenToolsPlatform\ChatomBridge\DeliveryPort`, `AgenToolsPlatform\ChatomBridge\Destination`, `AgenToolsPlatform\Chatom\OwnerReferenceProducer`, `AgenToolsPlatform\Core\Actions\ActionHandler`, `AgenToolsPlatform\Core\Actions\ActionLifecycle`, `AgenToolsPlatform\Core\Actions\ActionPolicy`, `AgenToolsPlatform\Core\Actions\Cancellation\Authority`, `AgenToolsPlatform\Core\Actions\Cancellation\OutputControl`, `AgenToolsPlatform\Core\Actions\Confirmation\ConfirmationAuthority`, `AgenToolsPlatform\Core\Actions\Confirmation\ConfirmationChannelPolicy`, `AgenToolsPlatform\Core\Actions\Confirmation\ConfirmationGateway`, `AgenToolsPlatform\Core\Actions\Effects\ManualAuthority`, `AgenToolsPlatform\Core\Actions\Effects\OwnerPort`, `AgenToolsPlatform\Core\Actions\InputSchemaValidator`, `AgenToolsPlatform\Core\Budget\BudgetGuard`, `AgenToolsPlatform\Core\Budget\BudgetPort`, `AgenToolsPlatform\Core\Common\CanonicalJson`, `AgenToolsPlatform\Core\Context\ContextAccess`, `AgenToolsPlatform\Core\Context\DeploymentAccess`, `AgenToolsPlatform\Core\Context\Diagnostics`, `AgenToolsPlatform\Core\Context\History\Derivations`, `AgenToolsPlatform\Core\Context\History\HistoryPolicy`, `AgenToolsPlatform\Core\Context\History\HistorySource`, `AgenToolsPlatform\Core\Context\History\SummaryExtractor`, `AgenToolsPlatform\Core\Context\History\SummaryStore`, `AgenToolsPlatform\Core\Context\History\SummaryViews`, `AgenToolsPlatform\Core\Context\Memory\MemoryPolicy`, `AgenToolsPlatform\Core\Context\Memory\MemorySource`, `AgenToolsPlatform\Core\Context\Renderer`, `AgenToolsPlatform\Core\Context\SnapshotAccess`, `AgenToolsPlatform\Core\Context\TokenCounter`, `AgenToolsPlatform\Core\Context\ToolAccess`, `AgenToolsPlatform\Core\Models\Cache\Admission`, `AgenToolsPlatform\Core\Models\Cache\Guard`, `AgenToolsPlatform\Core\Models\Cache\Provider`, `AgenToolsPlatform\Core\Models\Cache\Rebuilder`, `AgenToolsPlatform\Core\Models\Cache\Store`, `AgenToolsPlatform\Core\Models\CancellationSignal`, `AgenToolsPlatform\Core\Models\ModelOption`, `AgenToolsPlatform\Core\Models\ModelTransport`, `AgenToolsPlatform\Core\Models\Qualification\Compatibility`, `AgenToolsPlatform\Core\Models\Qualification\RequirementSource`, `AgenToolsPlatform\Core\Models\Qualification\SelectionGate`, `AgenToolsPlatform\Core\Models\Qualification\SnapshotStore`, `AgenToolsPlatform\Core\Models\Routing\Catalog`, `AgenToolsPlatform\Core\Models\Routing\Clock`, `AgenToolsPlatform\Core\Models\Routing\EffectLookup`, `AgenToolsPlatform\Core\Models\Routing\HostPolicy`, `AgenToolsPlatform\Core\Observability\AuditSink`, `AgenToolsPlatform\Core\Observability\DiagnosticAuthority`, `AgenToolsPlatform\Core\Observability\MetricSink`, `AgenToolsPlatform\Core\Profiles\BundleCompiler`, `AgenToolsPlatform\Core\Profiles\Composition\InputCatalog`, `AgenToolsPlatform\Core\Profiles\Composition\MaterialAccessPolicy`, `AgenToolsPlatform\Core\Profiles\DependencyCatalog`, `AgenToolsPlatform\Core\Profiles\Skills\ContentStore`, `AgenToolsPlatform\Core\Profiles\Skills\ManifestCatalog`, `AgenToolsPlatform\Core\Profiles\Skills\Policy`, `AgenToolsPlatform\Core\Profiles\Skills\TokenCounter`

## Repository: `.private-vendor/azguard`
```text
## HEAD (no branch)
```
- **`axiomasoft/azguard-monorepo`** (`azguard/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/azguard-audit`** (`azguard/packages/audit/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AzGuard\\Audit\\": "src/"}`
  - Providers: `["AzGuard\\Audit\\AuditServiceProvider"]`
- **`axiomasoft/azguard`** (`azguard/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AzGuard\\": "src/"}`
  - Providers: `["AzGuard\\AzGuardServiceProvider"]`
- **`axiomasoft/azguard-devtools`** (`azguard/packages/devtools/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AzGuard\\DevTools\\": "src/"}`
  - Providers: `["AzGuard\\DevTools\\DevToolsServiceProvider"]`
- **`axiomasoft/azguard-filament`** (`azguard/packages/filament/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AzGuard\\Filament\\": "src/"}`
  - Providers: `["AzGuard\\Filament\\AzGuardFilamentServiceProvider"]`
- **`axiomasoft/azguard-scopes`** (`azguard/packages/scopes/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"AzGuard\\Scopes\\": "src/"}`
  - Providers: `["AzGuard\\Scopes\\ScopesServiceProvider"]`
  - Attributes (15): `AzGuard\Attributes\AsSource`, `AzGuard\Attributes\CheckPermission`, `AzGuard\Attributes\SkipPermissionCheck`, `AzGuard\Filament\Attributes\ForFilament`, `AzGuard\Permissions\Describe`, `AzGuard\Permissions\GrantedToAll`, `AzGuard\Permissions\PolicyOnly`, `AzGuard\Permissions\RequiresGrant`, `AzGuard\Permissions\Resource`, `AzGuard\Policies\Decides`, `AzGuard\Policies\PolicyFor`, `AzGuard\Roles\Attributes\FormerKeys`, `AzGuard\Roles\Attributes\NotGrantable`, `AzGuard\Roles\Attributes\Role`, `AzGuard\Roles\Attributes\SuperAdmin`
  - Interfaces (59): `AzGuardBench\Load\Profile`, `AzGuard\Contracts\Authorization\AfterHook`, `AzGuard\Contracts\Authorization\BeforeHook`, `AzGuard\Contracts\Authorization\EvaluationContext`, `AzGuard\Contracts\Authorization\FiltersAccessQueries`, `AzGuard\Contracts\Authorization\GrantCondition`, `AzGuard\Contracts\Authorization\Restriction`, `AzGuard\Contracts\CacheKeySaltProvider`, `AzGuard\Contracts\Catalog\PermissionCatalog`, `AzGuard\Contracts\Changes\ChangeParticipant`, `AzGuard\Contracts\Changes\ChangePipe`, `AzGuard\Contracts\Changes\GrantManager`, `AzGuard\Contracts\Changes\OwnedRowsWriter`, `AzGuard\Contracts\Changes\PermissionManager`, `AzGuard\Contracts\Diagnostics\DoctorCheck`, `AzGuard\Contracts\Panels\PanelAccess`, `AzGuard\Contracts\Panels\PanelRegistry`, `AzGuard\Contracts\Plugins\Plugin`, `AzGuard\Contracts\Roles\RoleCatalog`, `AzGuard\Contracts\Scopes\AssignmentScopeDefinition`, `AzGuard\Contracts\Scopes\AssignmentScopeDirectory`, `AzGuard\Contracts\Scopes\AssignmentScopeEvaluator`, `AzGuard\Contracts\Scopes\AssignmentScopeResolver`, `AzGuard\Contracts\Scopes\DescribesAssignmentScope`, `AzGuard\Contracts\Scopes\MapsAssignmentScope`, `AzGuard\Contracts\Scopes\ProvidesAccessScope`, `AzGuard\Contracts\Scopes\ProvidesAssignmentScope`, `AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition`, `AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator`, `AzGuard\Contracts\Scopes\ResourceScopeResolver`, `AzGuard\Contracts\Sources\ChecksHealth`, `AzGuard\Contracts\Sources\DescribesSchema`, `AzGuard\Contracts\Sources\DynamicRoleSource`, `AzGuard\Contracts\Sources\EvaluatesAutomaticRoles`, `AzGuard\Contracts\Sources\FencesReads`, `AzGuard\Contracts\Sources\FiltersQueries`, `AzGuard\Contracts\Sources\ProvidesGrants`, `AzGuard\Contracts\Sources\ProvidesPermissions`, `AzGuard\Contracts\Sources\ProvidesPolicies`, `AzGuard\Contracts\Sources\ProvidesRoleGrants`, `AzGuard\Contracts\Sources\ProvidesRoles`, `AzGuard\Contracts\Sources\Source`, `AzGuard\Contracts\Storage\TransactionContextInitializer`, `AzGuard\Contracts\Subjects\AzGuardSubject`, `AzGuard\Contracts\Subjects\SubjectDirectory`, `AzGuard\Contracts\Subjects\SubjectResolver`, `AzGuard\Contracts\Tenancy\TenantDirectory`, `AzGuard\Contracts\Tenancy\TenantMembership`, `AzGuard\Contracts\Tenancy\TenantResolver`, `AzGuard\Filament\Contracts\FilamentFormExtension`, `AzGuard\Kernel\Internal\PrimaryReadContext`, `AzGuard\Roles\GrantedAutomatically`, `AzGuard\Roles\SelectsAutomaticRoleScopes`, `AzGuard\Scopes\Contracts\AssignmentScopeAccessAdapter`, `AzGuard\Scopes\Contracts\AssignmentScopeFilter`, `AzGuard\Scopes\Contracts\AssignmentScopeMembership`, `AzGuard\Scopes\Contracts\ConfigurableAssignmentScopeDefinition`, `AzGuard\Storage\Contracts\ConnectionResolverInterface`, `AzGuard\Storage\Internal\AuthorityReadBaseline`
  - Vendor Migration Files (2): e.g. `packages/audit/database/migrations/2026_10_20_000000_create_azguard_audit_log.php`, `packages/core/database/migrations/2026_10_01_000000_create_azguard_storage.php`

## Repository: `.private-vendor/billium`
```text
## HEAD (no branch)
```
- **`axiomasoft/billium-monorepo`** (`billium/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/billium-client-conformance`** (`billium/conformance/clients/php/composer.json`, php: `^8.6`)
  - PSR-4: `{"Billium\\ClientConformance\\": "src/"}`
- **`axiomasoft/billium-contracts`** (`billium/packages/contracts/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Contracts\\": "src/"}`
- **`axiomasoft/billium-core`** (`billium/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Core\\": "src/", "Billium\\Platform\\": "modules/platform/src/", "Billium\\Ledger\\": "modules/ledger/src/", "Billium\\Usage\\": "modules/usage/src/", "Billium\\Rating\\": "modules/rating/src/", "Billium\\Schedule\\": "modules/schedule/src/", "Billium\\Documents\\": "modules/documents/src/", "Billium\\Execution\\": "modules/execution/src/", "Billium\\Collection\\": "modules/collection/src/"}`
  - Providers: `["Billium\\Core\\BilliumCoreServiceProvider"]`
- **`axiomasoft/billium-collection`** (`billium/packages/core/modules/collection/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Collection\\": "src/"}`
- **`axiomasoft/billium-documents`** (`billium/packages/core/modules/documents/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Documents\\": "src/"}`
- **`axiomasoft/billium-execution`** (`billium/packages/core/modules/execution/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Execution\\": "src/"}`
- **`axiomasoft/billium-ledger`** (`billium/packages/core/modules/ledger/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Ledger\\": "src/"}`
- **`axiomasoft/billium-platform`** (`billium/packages/core/modules/platform/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Platform\\": "src/"}`
- **`axiomasoft/billium-rating`** (`billium/packages/core/modules/rating/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Rating\\": "src/"}`
- **`axiomasoft/billium-schedule`** (`billium/packages/core/modules/schedule/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Schedule\\": "src/"}`
- **`axiomasoft/billium-usage`** (`billium/packages/core/modules/usage/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Usage\\": "src/"}`
- **`axiomasoft/billium-server`** (`billium/packages/server/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Server\\": "src/"}`
  - Providers: `["Billium\\Server\\BilliumServerServiceProvider"]`
- **`axiomasoft/billium-testkit`** (`billium/packages/testkit/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Billium\\Testkit\\": "src/"}`
  - Attributes (2): `Billium\Contracts\Attributes\Api`, `Billium\Contracts\Attributes\Spi`
  - Interfaces (174): `Billium\Collection\Contracts\CollectionConsentGuard`, `Billium\Collection\Contracts\CollectionInterventionQueries`, `Billium\Collection\Contracts\CollectionManualInterventionService`, `Billium\Collection\Contracts\CollectionNotificationPort`, `Billium\Collection\Contracts\CollectionNotificationService`, `Billium\Collection\Contracts\CollectionParticipants`, `Billium\Collection\Contracts\CollectionSignalService`, `Billium\Collection\Contracts\ConsentBindingService`, `Billium\Collection\Contracts\ConsentQueries`, `Billium\Collection\Contracts\DunningCaseService`, `Billium\Collection\Contracts\DunningPolicyService`, `Billium\Collection\Contracts\DunningQueries`, `Billium\Collection\Contracts\PinnedCollectionInputs`, `Billium\Collection\Contracts\SavedMethodCapabilityValidator`, `Billium\Contracts\Contracts\MoneyMath`, `Billium\Core\Contracts\Modules\ModuleAdmissionGate`, `Billium\Core\Contracts\Modules\ModuleRegistry`, `Billium\Core\Contracts\Modules\ModuleStateReader`, `Billium\Core\Contracts\Modules\ModuleTransitionEvidence`, `Billium\Core\Contracts\Modules\ModuleTransitionPlanner`, `Billium\Core\Contracts\Runner\OperationRunner`, `Billium\Core\Contracts\Runner\TransactionContext`, `Billium\Core\Contracts\Runtime\AuthenticatedObservationContext`, `Billium\Core\Contracts\Runtime\CallerContext`, `Billium\Core\Contracts\Runtime\ContractCapabilities`, `Billium\Core\Contracts\Runtime\EventPublisher`, `Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence`, `Billium\Core\Contracts\Runtime\FinancialSessionAdmission`, `Billium\Core\Contracts\Runtime\IncomingCommandAuthenticator`, `Billium\Core\Contracts\Runtime\InternalCommandReceiver`, `Billium\Core\Contracts\Runtime\QualifiedFactualCommandPublisher`, `Billium\Core\Contracts\Runtime\ScopedCallerContext`, `Billium\Core\Data\Runner\Receipt`, `Billium\Documents\Contracts\DocumentCorrectionService`, `Billium\Documents\Contracts\DocumentDelivery`, `Billium\Documents\Contracts\DocumentFinalizationService`, `Billium\Documents\Contracts\DocumentProfileRegistry`, `Billium\Documents\Contracts\DocumentRenderService`, `Billium\Documents\Contracts\DocumentRenderer`, `Billium\Documents\Contracts\DocumentSeriesRegistry`, `Billium\Documents\Contracts\DocumentStorage`, `Billium\Documents\Contracts\DocumentTaxArithmetic`, `Billium\Documents\Contracts\DocumentTaxSnapshotPort`, `Billium\Documents\Contracts\DocumentsNumberingParticipant`, `Billium\Documents\Contracts\LedgerIssuePolicy`, `Billium\Documents\Contracts\LegalDocumentIssuer`, `Billium\Documents\Contracts\LegalDocumentQueries`, `Billium\Execution\Contracts\AdapterQualification`, `Billium\Execution\Contracts\AttemptWorker`, `Billium\Execution\Contracts\AuthorizationCommands`, `Billium\Execution\Contracts\CallbackCustody`, `Billium\Execution\Contracts\CallbackPayloadArchive`, `Billium\Execution\Contracts\CapacityParticipants`, `Billium\Execution\Contracts\CollectionCancellationParticipant`, `Billium\Execution\Contracts\CollectionExecutionGuard`, `Billium\Execution\Contracts\Collection\CollectionOriginLookup`, `Billium\Execution\Contracts\Collection\RootIdentityStore`, `Billium\Execution\Contracts\DispatchEgress`, `Billium\Execution\Contracts\EvidenceReducer`, `Billium\Execution\Contracts\ExecutionEvidenceQueries`
  - Vendor Migration Files (29): e.g. `packages/core/database/migrations/collection/2026_12_01_800001_create_billium_collection_consent.php`, `packages/core/database/migrations/collection/2026_12_01_800002_create_billium_collection_policies_and_cases.php`, `packages/core/database/migrations/collection/2026_12_01_800003_create_billium_collection_authorization.php`, `packages/core/database/migrations/collection/2026_12_01_800004_create_billium_collection_work.php`, `packages/core/database/migrations/collection/2026_12_01_800005_create_billium_collection_notifications_signals_and_interventions.php`, `packages/core/database/migrations/documents/2026_12_01_600001_create_billium_documents_profiles_and_finalization.php`, `packages/core/database/migrations/documents/2026_12_01_600002_create_billium_documents_series_and_legal_issue.php`, `packages/core/database/migrations/documents/2026_12_01_600003_create_billium_documents_rendering.php`

## Repository: `.private-vendor/chatom`
```text
## HEAD (no branch)
```
- **`axiomasoft/chatom-monorepo`** (`chatom/composer.json`, php: `>=8.4 <8.7`)
- **`acme/chatom-badge`** (`chatom/examples/acme-badge/composer.json`, php: `^8.4`)
  - PSR-4: `{"Acme\\ChatomBadge\\": "src/"}`
  - Providers: `["Acme\\ChatomBadge\\BadgeServiceProvider"]`
- **`acme/chatom-echo-bot`** (`chatom/examples/echo-bot/composer.json`, php: `^8.4`)
  - PSR-4: `{"Acme\\EchoBot\\": "src/"}`
  - Providers: `["Acme\\EchoBot\\EchoBotServiceProvider"]`
- **`agentools/chatom`** (`chatom/integrations/agentools-chatom/composer.json`, php: `^8.4`)
  - PSR-4: `{"AgenTools\\Chatom\\": "src/"}`
  - Providers: `["AgenTools\\Chatom\\TranscriptServiceProvider"]`
- **`axiomasoft/chatom-attachments`** (`chatom/packages/attachments/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Chatom\\Attachments\\": "src/"}`
  - Providers: `["Chatom\\Attachments\\AttachmentsServiceProvider"]`
- **`axiomasoft/chatom`** (`chatom/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Chatom\\": "src/"}`
  - Providers: `["Chatom\\ChatomServiceProvider"]`
- **`axiomasoft/chatom-forum`** (`chatom/packages/forum/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Chatom\\Forum\\": "src/"}`
  - Providers: `["Chatom\\Forum\\ForumServiceProvider"]`
- **`axiomasoft/chatom-poll`** (`chatom/packages/poll/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Chatom\\Poll\\": "src/"}`
  - Providers: `["Chatom\\Poll\\PollServiceProvider"]`
- **`axiomasoft/chatom-testkit`** (`chatom/packages/testkit/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Chatom\\Testkit\\": "src/"}`
- **`axiomasoft/chatom-voice-message`** (`chatom/packages/voice-message/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Chatom\\VoiceMessage\\": "src/"}`
  - Providers: `["Chatom\\VoiceMessage\\VoiceMessageServiceProvider"]`
- **`axiomasoft/chatom-webhooks`** (`chatom/packages/webhooks/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Chatom\\Webhooks\\": "src/"}`
  - Providers: `["Chatom\\Webhooks\\WebhooksServiceProvider"]`
- **`(root)`** (`chatom/tests/Arch/fixtures/ownership/double-table/packages/core/composer.json`, php: `-`)
- **`fixture/poll`** (`chatom/tests/Arch/fixtures/ownership/double-table/packages/poll/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Arch/fixtures/ownership/foreign-namespace/packages/core/composer.json`, php: `-`)
- **`fixture/poll`** (`chatom/tests/Arch/fixtures/ownership/foreign-namespace/packages/poll/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Arch/fixtures/ownership/foreign-npm/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Arch/fixtures/ownership/foreign-npm/packages/core/composer.json`, php: `-`)
- **`fixture/poll`** (`chatom/tests/Arch/fixtures/ownership/foreign-npm/packages/poll/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Arch/fixtures/ownership/undeclared-command/packages/core/composer.json`, php: `-`)
- **`fixture/poll`** (`chatom/tests/Arch/fixtures/ownership/undeclared-command/packages/poll/composer.json`, php: `-`)
- **`axiomasoft/chatom-a`** (`chatom/tests/Arch/fixtures/package-graph/G3/packages/a/composer.json`, php: `-`)
- **`axiomasoft/chatom-b`** (`chatom/tests/Arch/fixtures/package-graph/G3/packages/b/composer.json`, php: `-`)
- **`axiomasoft/chatom`** (`chatom/tests/Arch/fixtures/package-graph/G4/packages/core/composer.json`, php: `-`)
- **`axiomasoft/chatom-voice-message`** (`chatom/tests/Arch/fixtures/package-graph/G5/packages/voice-message/composer.json`, php: `-`)
- **`axiomasoft/chatom-forum`** (`chatom/tests/Arch/fixtures/package-graph/G7/packages/forum/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Consumer/projects/all-modules/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Consumer/projects/attachments/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Consumer/projects/core-only/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Consumer/projects/forum/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Consumer/projects/poll/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Consumer/projects/voice-message/composer.json`, php: `-`)
- **`(root)`** (`chatom/tests/Consumer/projects/webhooks/composer.json`, php: `-`)
- **`acme/chatom-board`** (`chatom/tests/Fixtures/Packages/acme-board/composer.json`, php: `^8.4`)
  - PSR-4: `{"Acme\\Board\\": "src/"}`
  - Providers: `["Acme\\Board\\BoardServiceProvider"]`
- **`acme/chatom-threads`** (`chatom/tests/Fixtures/Packages/acme-threads/composer.json`, php: `^8.4`)
  - PSR-4: `{"Acme\\Threads\\": "src/"}`
  - Providers: `["Acme\\Threads\\ThreadsServiceProvider"]`
- **`chatom-tools/bc-check`** (`chatom/tools/bc-check/composer.json`, php: `^8.4`)
- **`chatom/quality-tools`** (`chatom/tools/quality/composer.json`, php: `^8.2`)
  - Interfaces (144): `AgenTools\Chatom\Contracts\AssistantDirectory`, `AgenTools\Chatom\Contracts\IncomingInbox`, `AgenTools\Chatom\Contracts\IncomingSelection`, `AgenTools\Chatom\Contracts\OwnerDeliveryGate`, `AgenTools\Chatom\Contracts\OwnerVisibility`, `AgenTools\Chatom\Contracts\ReferenceResponseAuthority`, `AgenTools\Chatom\Contracts\ResponseAuthority`, `AgenTools\Chatom\Contracts\RevisionedOwnerVisibility`, `AgenTools\Chatom\Contracts\SourceInvalidator`, `AgenTools\Chatom\Contracts\TenantMapping`, `AgenTools\Chatom\Voice\EvidenceConsumer`, `AgenTools\Chatom\Voice\EvidenceOwner`, `Chatom\Actors\Contracts\Actor`, `Chatom\Actors\Contracts\ActorDirectory`, `Chatom\Actors\Contracts\ActorProvider`, `Chatom\Agents\Contracts\Agent`, `Chatom\Agents\Contracts\AgentHandler`, `Chatom\Agents\Contracts\AgentReply`, `Chatom\Agents\Contracts\AgentReplyPruner`, `Chatom\Agents\Contracts\DurableAgentHandler`, `Chatom\Agents\Contracts\DurableAgentReply`, `Chatom\Agents\Contracts\TriggerPolicy`, `Chatom\Agents\Testing\AgentJob`, `Chatom\Attachments\Contracts\Internal\AttachmentStoreRepository`, `Chatom\Attachments\Contracts\Internal\FinalizesValidatedAttachments`, `Chatom\Audit\Contracts\AuditIds`, `Chatom\Audit\Contracts\AuditRecorder`, `Chatom\Audit\Contracts\IdempotentAuditSink`, `Chatom\Authorization\Contracts\Authorizer`, `Chatom\Authorization\Contracts\ChannelAccess`, `Chatom\Authorization\Contracts\ChannelListingPolicy`, `Chatom\Authorization\Contracts\ChannelPolicies`, `Chatom\Authorization\Contracts\MessageAccess`, `Chatom\Authorization\Contracts\MessageListingPolicy`, `Chatom\Capabilities\Contracts\Capabilities`, `Chatom\Capabilities\Contracts\CapabilityEvaluator`, `Chatom\Channels\Contracts\ChannelListingScope`, `Chatom\Channels\Contracts\ChannelLookup`, `Chatom\Channels\Contracts\ChannelSnapshotReader`, `Chatom\Channels\Contracts\Channels`, `Chatom\Channels\Contracts\GrantableAction`, `Chatom\Channels\Internal\Contracts\ChannelRepository`, `Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck`, `Chatom\Diagnostics\Contracts\HealthCheck`, `Chatom\Documents\Contracts\Documents`, `Chatom\Documents\Contracts\ExtensionHandler`, `Chatom\Documents\Contracts\ExtensionHandlerV2`, `Chatom\Documents\Contracts\MessageNodePayload`, `Chatom\Documents\Contracts\NodeCodec`, `Chatom\Documents\Contracts\NodeStateStore`, `Chatom\Documents\Contracts\NodeUpgrader`, `Chatom\Documents\Contracts\ProjectsActionState`, `Chatom\Documents\Contracts\ProjectsPublicNode`, `Chatom\Documents\Contracts\ProvidesViewerProjection`, `Chatom\Documents\Testing\NodeRegistryView`, `Chatom\Events\Contracts\EventEnvelopeFactory`, `Chatom\Events\Contracts\IntegrationEventHandler`, `Chatom\Events\Contracts\IntegrationEvents`, `Chatom\Forum\Contracts\ForumFeedReader`, `Chatom\Forum\Contracts\ForumSearch`
  - Vendor Migration Files (22): e.g. `packages/attachments/database/migrations/2026_10_01_000101_chatom_default_attachments_create_attachments.php`, `packages/attachments/database/migrations/2026_11_14_000102_chatom_default_attachments_add_attachment_position.php`, `packages/core/database/migrations/2026_10_01_000001_chatom_default_core_create_space_state.php`, `packages/core/database/migrations/2026_10_01_000002_chatom_default_core_create_channels.php`, `packages/core/database/migrations/2026_10_01_000003_chatom_default_core_create_members.php`, `packages/core/database/migrations/2026_10_01_000004_chatom_default_core_create_messages.php`, `packages/core/database/migrations/2026_10_01_000005_chatom_default_core_create_reactions.php`, `packages/core/database/migrations/2026_10_01_000006_chatom_default_core_create_pins.php`

## Repository: `.private-vendor/commerz`
```text
## HEAD (no branch)
```
- **`(root)`** (`commerz/audits/grok/code-examples/verify/composer.json`, php: `^8.4`)
- **`axiomasoft/commerz-monorepo`** (`commerz/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/commerz-b2b`** (`commerz/packages/b2b/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\B2b\\": "src/"}`
  - Providers: `["Commerz\\B2b\\B2bServiceProvider"]`
- **`axiomasoft/commerz-catalog`** (`commerz/packages/catalog/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Catalog\\": "src/"}`
  - Providers: `["Commerz\\Catalog\\CatalogServiceProvider"]`
- **`axiomasoft/commerz`** (`commerz/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\": "src/"}`
  - Providers: `["Commerz\\CommerzServiceProvider"]`
- **`axiomasoft/commerz-full`** (`commerz/packages/full/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/commerz-inventory`** (`commerz/packages/inventory/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Inventory\\": "src/"}`
  - Providers: `["Commerz\\Inventory\\InventoryServiceProvider"]`
- **`axiomasoft/commerz-pricing`** (`commerz/packages/pricing/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Pricing\\": "src/"}`
  - Providers: `["Commerz\\Pricing\\PricingServiceProvider"]`
- **`axiomasoft/commerz-promotions`** (`commerz/packages/promotions/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Promotions\\": "src/"}`
  - Providers: `["Commerz\\Promotions\\PromotionsServiceProvider"]`
- **`axiomasoft/commerz-sales`** (`commerz/packages/sales/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Sales\\": "src/"}`
  - Providers: `["Commerz\\Sales\\SalesServiceProvider"]`
- **`axiomasoft/commerz-shipping`** (`commerz/packages/shipping/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Shipping\\": "src/"}`
  - Providers: `["Commerz\\Shipping\\ShippingServiceProvider"]`
- **`axiomasoft/commerz-stored-value`** (`commerz/packages/stored-value/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\StoredValue\\": "src/"}`
  - Providers: `["Commerz\\StoredValue\\StoredValueServiceProvider"]`
- **`axiomasoft/commerz-subscriptions`** (`commerz/packages/subscriptions/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Subscriptions\\": "src/"}`
  - Providers: `["Commerz\\Subscriptions\\SubscriptionsServiceProvider"]`
- **`axiomasoft/commerz-testkit`** (`commerz/packages/testkit/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Commerz\\Testkit\\": "src/"}`
- **`axiomasoft/commerz-catalog`** (`commerz/tests/Arch/Fixtures/dependencies/packages/catalog/composer.json`, php: `^8.4`)
  - PSR-4: `{"Commerz\\Catalog\\": "src/"}`
- **`axiomasoft/commerz-catalog`** (`commerz/tests/Arch/Fixtures/eloquent/packages/catalog/composer.json`, php: `^8.4`)
  - PSR-4: `{"Commerz\\Catalog\\": "src/"}`
- **`axiomasoft/commerz-catalog`** (`commerz/tests/Arch/Fixtures/floats/packages/catalog/composer.json`, php: `^8.4`)
  - PSR-4: `{"Commerz\\Catalog\\": "src/"}`
- **`axiomasoft/commerz-catalog`** (`commerz/tests/Arch/Fixtures/internals/packages/catalog/composer.json`, php: `^8.4`)
  - PSR-4: `{"Commerz\\Catalog\\": "src/"}`
- **`axiomasoft/commerz-inventory`** (`commerz/tests/Arch/Fixtures/internals/packages/inventory/composer.json`, php: `^8.4`)
  - PSR-4: `{"Commerz\\Inventory\\": "src/"}`
- **`axiomasoft/commerz-catalog`** (`commerz/tests/Arch/Fixtures/markers/packages/catalog/composer.json`, php: `^8.4`)
  - PSR-4: `{"Commerz\\Catalog\\": "src/"}`
- **`axiomasoft/commerz-catalog`** (`commerz/tests/Arch/Fixtures/tables/packages/catalog/composer.json`, php: `^8.4`)
  - PSR-4: `{"Commerz\\Catalog\\": "src/"}`
  - Attributes (2): `Commerz\Attributes\Api`, `Commerz\Attributes\Spi`
  - Interfaces (144): `Commerz\B2b\Approvals\Contracts\ApprovalFlows`, `Commerz\B2b\BusinessUnits\Contracts\BusinessUnits`, `Commerz\B2b\PaymentTerms\Contracts\CreditAccounts`, `Commerz\B2b\PaymentTerms\Contracts\CreditLimitValidator`, `Commerz\B2b\PaymentTerms\Contracts\PaymentTermsCatalog`, `Commerz\B2b\Quotes\Contracts\B2bQuotes`, `Commerz\B2b\Quotes\Contracts\OrderPlacementPort`, `Commerz\Catalog\Attributes\Contracts\AttributeConfig`, `Commerz\Catalog\Attributes\Contracts\AttributeType`, `Commerz\Catalog\Attributes\Contracts\AttributeValue`, `Commerz\Catalog\Attributes\Contracts\Attributes`, `Commerz\Catalog\Attributes\Internal\AttributeIndexer`, `Commerz\Catalog\Brands\Contracts\Brands`, `Commerz\Catalog\Categories\Contracts\Categories`, `Commerz\Catalog\Collections\Contracts\Collections`, `Commerz\Catalog\Listings\Contracts\Listings`, `Commerz\Catalog\Media\Contracts\Media`, `Commerz\Catalog\Options\Contracts\Options`, `Commerz\Catalog\ProductTypes\Contracts\ProductKind`, `Commerz\Catalog\ProductTypes\Contracts\ProductTypes`, `Commerz\Catalog\Products\Contracts\Products`, `Commerz\Catalog\Projection\Contracts\StorefrontProjection`, `Commerz\Catalog\Relations\Contracts\ProductRelations`, `Commerz\Catalog\Routes\Contracts\UrlRoutes`, `Commerz\Catalog\Search\Contracts\CatalogSearchPort`, `Commerz\Catalog\Variants\Contracts\Variants`, `Commerz\Context\Contracts\ContextResolver`, `Commerz\Coupons\Internal\CouponReader`, `Commerz\CustomFields\Contracts\CustomFieldIndexer`, `Commerz\CustomFields\Contracts\CustomFieldQuery`, `Commerz\CustomFields\Contracts\CustomFieldRegistry`, `Commerz\Inventory\Allocation\Contracts\AllocationStrategy`, `Commerz\Inventory\Allocation\Contracts\OrderRouter`, `Commerz\Inventory\Contracts\StockReservations`, `Commerz\Inventory\Items\Contracts\StockItems`, `Commerz\Inventory\Locations\Contracts\Locations`, `Commerz\Inventory\Movements\Contracts\Movements`, `Commerz\Inventory\Reservations\Contracts\Reservations`, `Commerz\Inventory\Sources\Contracts\StockSources`, `Commerz\Inventory\Stock\Contracts\StockLevels`, `Commerz\Inventory\Transfers\Contracts\Transfers`, `Commerz\Links\Contracts\CrossModuleQuery`, `Commerz\Links\Contracts\LinkRegistry`, `Commerz\Operations\Contracts\CommittedEvents`, `Commerz\Operations\Contracts\OperationReceipts`, `Commerz\Operations\Contracts\Transactions`, `Commerz\Outbox\Contracts\Outbox`, `Commerz\Outbox\Contracts\OutboxConsumer`, `Commerz\Panels\Contracts\PanelPermissions`, `Commerz\Plugins\Contracts\CommerzPlugin`, `Commerz\Plugins\Contracts\DescribesConfigSchema`, `Commerz\Plugins\Contracts\PluginRegistrar`, `Commerz\Ports\Assets\Contracts\AssetResolverPort`, `Commerz\Ports\Customers\Contracts\CustomerDirectory`, `Commerz\Ports\Delivery\Contracts\DeliveryOptions`, `Commerz\Ports\Delivery\Contracts\OrderRoutingRule`, `Commerz\Ports\Delivery\Contracts\PickupPointProvider`, `Commerz\Ports\Delivery\Contracts\ShipmentBooking`, `Commerz\Ports\Digital\Contracts\DigitalDeliveryPort`, `Commerz\Ports\Prices\Contracts\PriceResolver`
  - Vendor Migration Files (63): e.g. `audits/grok/code-examples/migrations/2026_10_08_000300_create_cmz_stock_tables.php`, `audits/grok/code-examples/migrations/2026_10_08_000400_create_cmz_promotion_tables.php`, `audits/grok/code-examples/migrations/2026_10_08_000500_create_cmz_coupon_tables.php`, `audits/grok/code-examples/migrations/CommerzMigration.php`, `docs/discovery/2026-10-08/perplexity/sources/lunarphp-lunar/packages/core/database/migrations/2021_07_29_100020_create_products_table.php`, `docs/discovery/2026-10-08/perplexity/sources/lunarphp-lunar/packages/core/database/migrations/2021_07_29_100030_create_product_variants_table.php`, `packages/b2b/database/migrations/2026_11_26_600002_create_commerz_b2b_tables.php`, `packages/catalog/database/migrations/2026_10_09_100001_create_commerz_attribute_tables.php`

## Repository: `.private-vendor/controllm`
```text
## HEAD (no branch)
```
- **`axiomasoft/controllm-monorepo`** (`controllm/composer.json`, php: `^8.6`)
  - PSR-4: `{"ControLLM\\Contracts\\": "packages/contracts/src/", "ControLLM\\": "packages/core/src/", "ControLLM\\Tariffler\\": "packages/tariffler/src/", "ControLLM\\Laravel\\": "packages/laravel/src/"}`
- **`axiomasoft/controllm-contracts`** (`controllm/packages/contracts/composer.json`, php: `^8.6`)
  - PSR-4: `{"ControLLM\\Contracts\\": "src/"}`
- **`axiomasoft/controllm`** (`controllm/packages/core/composer.json`, php: `^8.6`)
  - PSR-4: `{"ControLLM\\": "src/"}`
- **`axiomasoft/controllm-laravel`** (`controllm/packages/laravel/composer.json`, php: `^8.6`)
  - PSR-4: `{"ControLLM\\Laravel\\": "src/"}`
  - Providers: `["ControLLM\\Laravel\\ControLLMServiceProvider"]`
- **`axiomasoft/controllm-tariffler`** (`controllm/packages/tariffler/composer.json`, php: `^8.6`)
  - PSR-4: `{"ControLLM\\Tariffler\\": "src/"}`
  - Providers: `["ControLLM\\Tariffler\\ControLLMTarifflerServiceProvider"]`
  - Interfaces (6): `ControLLM\Contracts\Contracts\IssuerSignatureVerifier`, `ControLLM\Contracts\Contracts\QuotaDebitPort`, `ControLLM\Contracts\Contracts\RateCardRepository`, `ControLLM\Contracts\Contracts\ReceiptPolicy`, `ControLLM\Contracts\Contracts\UsageNormalizer`, `ControLLM\Tariffler\TarifflerScopeResolver`
  - Vendor Migration Files (1): e.g. `packages/core/database/migrations/2026_11_29_000001_create_controllm_tables.php`

## Repository: `.private-vendor/knowkit`
```text
## HEAD (no branch)
```
- **`knowkit/development`** (`knowkit/composer.json`, php: `>=8.4 <8.7`)
- **`knowkit/agentools-bridge`** (`knowkit/packages/agentools-bridge/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\Bridge\\AgenTools\\": "src/"}`
- **`knowkit/answer`** (`knowkit/packages/answer/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\Answer\\": "src/"}`
- **`knowkit/chatom`** (`knowkit/packages/chatom/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\Chatom\\": "src/"}`
- **`knowkit/context-compilers`** (`knowkit/packages/context-compilers/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\ContextCompilers\\": "src/"}`
- **`knowkit/core`** (`knowkit/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\": "src/"}`
- **`knowkit/distill`** (`knowkit/packages/distill/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\Distill\\": "src/"}`
- **`knowkit/http`** (`knowkit/packages/http/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\Http\\": "src/"}`
- **`knowkit/laravel`** (`knowkit/packages/laravel/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\Laravel\\": "src/"}`
- **`knowkit/mcp-bridge`** (`knowkit/packages/mcp-bridge/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\Bridge\\Mcp\\": "src/"}`
- **`knowkit/pgvector`** (`knowkit/packages/pgvector/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\PgVector\\": "src/"}`
- **`knowkit/training-export`** (`knowkit/packages/training-export/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"KnowKit\\TrainingExport\\": "src/"}`
  - Interfaces (115): `KnowKitExample\Edufy\KbResolverPort`, `KnowKitExample\Edufy\LessonBindings`, `KnowKitExample\Edufy\MaterialPassageReader`, `KnowKitExample\Edufy\TutorBindings`, `KnowKit\Answer\Adapter\Psr18\HostHttpPolicy`, `KnowKit\Answer\Domain\CancellationToken`, `KnowKit\Answer\GroundedAnswering`, `KnowKit\Answer\Port\AnswerBudget`, `KnowKit\Answer\Port\CredentialResolver`, `KnowKit\Answer\Port\InvocationAuthorization`, `KnowKit\Answer\Port\InvocationLedger`, `KnowKit\Answer\Port\InvocationPayloads`, `KnowKit\Answer\Port\ModelBindingResolver`, `KnowKit\Answer\Port\ModelTransport`, `KnowKit\Application\Access\HostIdentity`, `KnowKit\Application\Disclosure`, `KnowKit\Application\Ingestion`, `KnowKit\Application\Lifecycle`, `KnowKit\Application\Publishing`, `KnowKit\Application\Retrieval`, `KnowKit\Application\Retrieval\Disclosure\HostDisclosureContext`, `KnowKit\Bridge\Mcp\Client\McpTransport`, `KnowKit\Bridge\Mcp\Server\CitationDocumentResolver`, `KnowKit\Bridge\Mcp\Server\McpBackend`, `KnowKit\Bridge\Mcp\Server\McpScopeAuthenticator`, `KnowKit\Bridge\Mcp\Server\McpTool`, `KnowKit\Bridge\Mcp\Server\McpToolAuthorization`, `KnowKit\Bridge\Mcp\Server\McpToolSlot`, `KnowKit\Bridge\Mcp\Server\McpToolWithAnnotations`, `KnowKit\Chatom\Port\CitationViewerContext`, `KnowKit\Chatom\Port\ConversationAnswerFactory`, `KnowKit\Chatom\Port\ConversationAudience`, `KnowKit\Chatom\Port\ConversationBindingResolver`, `KnowKit\Conformance\AdapterHost`, `KnowKit\ContextCompilers\Codec\ContextFormatCodec`, `KnowKit\ContextCompilers\Contracts\PromptCacheCompilerInterface`, `KnowKit\Contracts\CatalogMountResolver`, `KnowKit\Contracts\EvidenceAclChecker`, `KnowKit\Distill\Port\DistillModelTransport`, `KnowKit\Http\Client\Time`, `KnowKit\Http\Client\Transport`, `KnowKit\Http\Server\Authenticator`, `KnowKit\Http\Server\HostApplication`, `KnowKit\Laravel\HostApplication`, `KnowKit\Laravel\Http\HttpIdentity`, `KnowKit\Laravel\Http\RouteRegistrar`, `KnowKit\Laravel\Jobs\JobHandler`, `KnowKit\Laravel\Jobs\JobIdentity`, `KnowKit\Port\AccessPolicy`, `KnowKit\Port\AtomVerifier`, `KnowKit\Port\BlobStore`, `KnowKit\Port\CanonicalDocuments`, `KnowKit\Port\CanonicalJson`, `KnowKit\Port\CatalogMountStore`, `KnowKit\Port\CatalogRepository`, `KnowKit\Port\CatalogTransaction`, `KnowKit\Port\ChunkSetBuilder`, `KnowKit\Port\Chunker`, `KnowKit\Port\Clock`, `KnowKit\Port\ConceptEdgeIndex`

## Repository: `.private-vendor/packman`
```text
## HEAD (no branch)
```
- **`axiomasoft/packman-monorepo`** (`packman/composer.json`, php: `^8.4`)
- **`fixture/modular-platform-consumer`** (`packman/fixtures/modular-platform-consumer/composer.json`, php: `^8.4`)
  - PSR-4: `{"Fixture\\ModularPlatform\\": "src/"}`
- **`fixture/crm-module`** (`packman/fixtures/modular-platform-consumer/modules/crm/composer.json`, php: `^8.4`)
  - PSR-4: `{"Fixture\\CrmModule\\": "src/"}`
- **`fixture/standalone-laravel-consumer`** (`packman/fixtures/standalone-laravel-consumer/composer.json`, php: `^8.4`)
  - PSR-4: `{"Fixture\\StandaloneLaravel\\": "src/"}`
- **`fixture/standalone-php-consumer`** (`packman/fixtures/standalone-php-consumer/composer.json`, php: `^8.4`)
  - PSR-4: `{"Fixture\\StandalonePhp\\": "src/"}`
- **`axiomasoft/packman`** (`packman/packages/core/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\": "src/"}`
  - Providers: `["Packman\\PackmanServiceProvider"]`
- **`axiomasoft/packman-devtools`** (`packman/packages/devtools/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\DevTools\\": "src/"}`
- **`axiomasoft/packman-filament`** (`packman/packages/filament/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\Filament\\": "src/"}`
  - Providers: `["Packman\\Filament\\PackmanFilamentServiceProvider"]`
- **`axiomasoft/packman-modules`** (`packman/packages/modules/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\Modules\\": "src/"}`
  - Providers: `["Packman\\Modules\\ModulesServiceProvider"]`
- **`axiomasoft/packman-panels`** (`packman/packages/panels/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\Panels\\": "src/"}`
  - Providers: `["Packman\\Panels\\Laravel\\PanelsServiceProvider"]`
- **`axiomasoft/packman-plugins`** (`packman/packages/plugins/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\Plugins\\": "src/"}`
  - Providers: `["Packman\\Plugins\\Laravel\\PluginsServiceProvider"]`
- **`axiomasoft/packman-schema`** (`packman/packages/schema/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\Schema\\": "src/"}`
  - Providers: `["Packman\\Schema\\Laravel\\SchemaServiceProvider"]`
- **`axiomasoft/packman-testkit`** (`packman/packages/testkit/composer.json`, php: `^8.4`)
  - PSR-4: `{"Packman\\Testkit\\": "src/"}`
  - Attributes (3): `Packman\Attributes\Api`, `Packman\Attributes\Internal`, `Packman\Attributes\Spi`
  - Interfaces (90): `Fixture\StandaloneLaravel\InvoiceFormatter`, `PackmanEcosystemFixture\Extra`, `PackmanEcosystemFixture\Greeting`, `Packman\Config\Contracts\ConfigReader`, `Packman\Config\Contracts\ConfigReportSectionInterface`, `Packman\Config\Contracts\ConfigSection`, `Packman\Config\Contracts\OptionsFactory`, `Packman\Config\Contracts\RuntimeConfigCheck`, `Packman\Config\Contracts\SettingsLookup`, `Packman\Context\Contracts\ActorResolverInterface`, `Packman\Context\Contracts\ContextResolverInterface`, `Packman\Context\Contracts\ContextScopeInterface`, `Packman\DevTools\Contracts\Gates\QualityGate`, `Packman\Doctor\Contracts\DoctorCheck`, `Packman\Doctor\Contracts\DoctorRegistryContract`, `Packman\Doctor\Contracts\HealthCheck`, `Packman\Errors\Contracts\DescribesError`, `Packman\Errors\Contracts\ErrorCode`, `Packman\Errors\Contracts\ProblemDefinitionProvider`, `Packman\Errors\Contracts\ProblemRegistry`, `Packman\Extensions\Contracts\Composition\WithCapabilities`, `Packman\Extensions\Contracts\Composition\WithPanels`, `Packman\Extensions\Contracts\Composition\WithSlots`, `Packman\Extensions\Contracts\Configuration\WithConfiguration`, `Packman\Extensions\Contracts\Configuration\WithDatabaseSettings`, `Packman\Extensions\Contracts\Persistence\WithDatabaseRegistration`, `Packman\Extensions\Contracts\Persistence\WithSchema`, `Packman\Extensions\Contracts\Runtime\WithDiagnostics`, `Packman\Extensions\Contracts\Runtime\WithFeatureFlags`, `Packman\Extensions\Contracts\Runtime\WithLifecycleHooks`, `Packman\Extensions\Contracts\Runtime\WithUpgradeHook`, `Packman\Features\Contracts\FeatureFlagsInterface`, `Packman\Filament\Contracts\FilamentPanelPlugin`, `Packman\Filament\Contracts\FilamentSurfaceGate`, `Packman\Foundation\Contracts\PackageRegistrar`, `Packman\Modules\Contracts\Compiler\Extender`, `Packman\Modules\Contracts\Compiler\FieldCastRegistry`, `Packman\Modules\Contracts\Compiler\ManifestSectionCompiler`, `Packman\Modules\Contracts\Compiler\ModuleCompilation`, `Packman\Modules\Contracts\Definition\ModuleDiscovery`, `Packman\Modules\Contracts\Definition\ModuleRegistrar`, `Packman\Modules\Contracts\Entities\EntityRegistry`, `Packman\Modules\Contracts\Entities\EntityRegistryHook`, `Packman\Modules\Contracts\Lifecycle\DisableHook`, `Packman\Modules\Contracts\Lifecycle\EnableHook`, `Packman\Modules\Contracts\Lifecycle\ModuleActivationGate`, `Packman\Modules\Contracts\Lifecycle\ModuleLifecycle`, `Packman\Modules\Contracts\Lifecycle\PurgeHook`, `Packman\Modules\Contracts\Lifecycle\RecordsRegistrar`, `Packman\Modules\Contracts\Lifecycle\UpgradeHook`, `Packman\Modules\Contracts\Registry\ModuleRegistry`, `Packman\Modules\Contracts\Registry\ModuleRegistryCache`, `Packman\Modules\Contracts\Registry\ModuleStateReader`, `Packman\Modules\Contracts\Registry\RegistryIntrospection`, `Packman\Modules\Contracts\Registry\VersionedModuleStateReader`, `Packman\Panels\Contracts\Admission\PanelAdmissionGate`, `Packman\Panels\Contracts\Admission\PanelAdmitter`, `Packman\Panels\Contracts\Admission\PanelPolicyResolver`, `Packman\Panels\Contracts\Registry\PanelCatalogue`, `Packman\Panels\Contracts\Registry\PanelPlugin`
  - Vendor Migration Files (6): e.g. `fixtures/standalone-laravel-consumer/database/migrations/tenant/2026_11_16_000001_create_billing_ledgers_table.php`, `packages/modules/database/migrations/tenant/2026_10_01_010010_create_mod_modules.php`, `packages/modules/database/migrations/tenant/2026_10_01_010020_create_mod_records.php`, `packages/modules/database/migrations/tenant/2026_10_01_010030_create_mod_lifecycle_log.php`, `packages/panels/database/migrations/tenant/2026_10_01_070010_create_sys_saved_view_scopes.php`, `packages/panels/database/migrations/tenant/2026_10_01_070020_create_sys_saved_views.php`

## Repository: `.private-vendor/proxyma`
```text
## HEAD (no branch)
```
- **`axiomasoft/proxyma-monorepo`** (`proxyma/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/proxyma-core`** (`proxyma/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Proxyma\\": "src/"}`
  - Providers: `["Proxyma\\Laravel\\ProxymaServiceProvider"]`
- **`axiomasoft/proxyma-filament`** (`proxyma/packages/filament/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Proxyma\\Filament\\": "src/"}`
  - Providers: `["Proxyma\\Filament\\ProxymaFilamentServiceProvider"]`
- **`proxyma-fixture/custom`** (`proxyma/tests/Fixtures/Consumers/custom/composer.json`, php: `^8.4`)
  - PSR-4: `{"Consumer\\": "src/"}`
- **`proxyma-fixture/minimal`** (`proxyma/tests/Fixtures/Consumers/minimal/composer.json`, php: `^8.4`)
- **`proxyma-install/core-lowest`** (`proxyma/tests/Installation/Locks/core-lowest/composer.json`, php: `^8.4`)
- **`proxyma-install/core`** (`proxyma/tests/Installation/Locks/core/composer.json`, php: `^8.4`)
- **`proxyma-install/filament-lowest`** (`proxyma/tests/Installation/Locks/filament-lowest/composer.json`, php: `^8.4`)
- **`proxyma-install/filament`** (`proxyma/tests/Installation/Locks/filament/composer.json`, php: `^8.4`)
  - Interfaces (40): `Proxyma\Contracts\Admission\Admission`, `Proxyma\Contracts\Admission\BudgetScopeContributor`, `Proxyma\Contracts\Admission\ClaimActivationAuthority`, `Proxyma\Contracts\Admission\LockedAdmissionGuard`, `Proxyma\Contracts\Admission\OwnerAuthority`, `Proxyma\Contracts\Admission\SqlConnectionParticipant`, `Proxyma\Contracts\Admission\TransactionCoordinator`, `Proxyma\Contracts\Admission\WorkBudget`, `Proxyma\Contracts\Authorization\Authorizer`, `Proxyma\Contracts\Authorization\TenantContextResolver`, `Proxyma\Contracts\Bindings\BindingCommands`, `Proxyma\Contracts\Bindings\BindingQueries`, `Proxyma\Contracts\Bindings\SubjectResolver`, `Proxyma\Contracts\Catalog\CandidateSnapshots`, `Proxyma\Contracts\Catalog\CatalogCommands`, `Proxyma\Contracts\Catalog\CatalogMutationFence`, `Proxyma\Contracts\Catalog\CatalogQueries`, `Proxyma\Contracts\Catalog\RouteAccessChecks`, `Proxyma\Contracts\Catalog\SharedRouteCommands`, `Proxyma\Contracts\Execution\Completion`, `Proxyma\Contracts\Execution\DestinationResolver`, `Proxyma\Contracts\Execution\FiniteExecutionPort`, `Proxyma\Contracts\Execution\LockedCompletionReducer`, `Proxyma\Contracts\Execution\OutboundClient`, `Proxyma\Contracts\Execution\OutboundObserver`, `Proxyma\Contracts\Execution\OutcomePolicy`, `Proxyma\Contracts\Execution\PhysicalTransport`, `Proxyma\Contracts\Extensions\ExtensionProvider`, `Proxyma\Contracts\Health\DiagnosticsQueries`, `Proxyma\Contracts\Policy\PolicyCommands`, `Proxyma\Contracts\Policy\PolicyDefinitionProvider`, `Proxyma\Contracts\Policy\PolicyResolver`, `Proxyma\Contracts\Policy\SettingDefinitionProvider`, `Proxyma\Contracts\Routing\RandomIndex`, `Proxyma\Contracts\Routing\RouteFilter`, `Proxyma\Contracts\Routing\RouteSelectionStrategy`, `Proxyma\Contracts\Security\SecretResolver`, `Proxyma\Contracts\Security\TlsTrustPolicy`, `Proxyma\Domain\Execution\ExecutionResult`, `Proxyma\Domain\Execution\ResponseBody`
  - Vendor Migration Files (15): e.g. `packages/core/database/migrations/2026_11_09_000001_create_pxm_authority_tables.php`, `packages/core/database/migrations/2026_11_10_000002_add_tenant_authorization.php`, `packages/core/database/migrations/2026_11_10_000003_add_policy_audit_type.php`, `packages/core/database/migrations/2026_11_10_000004_add_panel_slot_bindings.php`, `packages/core/database/migrations/2026_11_10_000005_add_bounded_demand_queue.php`, `packages/core/database/migrations/2026_11_10_000006_add_atomic_reservations.php`, `packages/core/database/migrations/2026_11_10_000007_add_dispatch_refusal_evidence.php`, `packages/core/database/migrations/2026_11_10_000008_add_fixed_window_quotas.php`

## Repository: `.private-vendor/sockit`
```text
## HEAD (no branch)
```
- **`axiomasoft/sockit-monorepo`** (`sockit/composer.json`, php: `^8.4`)
- **`axiomasoft/sockit`** (`sockit/packages/core/composer.json`, php: `^8.4`)
  - PSR-4: `{"SocKit\\": "src/"}`
  - Providers: `["SocKit\\SocKitServiceProvider"]`
- **`axiomasoft/sockit-groups`** (`sockit/packages/groups/composer.json`, php: `^8.4`)
  - PSR-4: `{"SocKit\\Groups\\": "src/"}`
- **`axiomasoft/sockit-posts`** (`sockit/packages/posts/composer.json`, php: `^8.4`)
  - PSR-4: `{"SocKit\\Posts\\": "src/"}`
- **`axiomasoft/sockit-reactions`** (`sockit/packages/reactions/composer.json`, php: `^8.4`)
  - PSR-4: `{"SocKit\\Reactions\\": "src/"}`
- **`axiomasoft/sockit-testkit`** (`sockit/packages/testkit/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"SocKit\\Testkit\\": "src/"}`
- **`acme/sockit-consumer`** (`sockit/tests/Fixtures/Consumer/composer.json`, php: `^8.4`)
  - PSR-4: `{"Acme\\": "app/"}`
- **`acme/sockit-consumer`** (`sockit/tests/Fixtures/PanelConsumer/composer.json`, php: `^8.4`)
  - PSR-4: `{"Acme\\": "app/"}`
  - Interfaces (27): `SocKit\Actors\Contracts\ActorContextResolver`, `SocKit\Actors\Contracts\TenantResolver`, `SocKit\Audience\Contracts\ActionAuthorizer`, `SocKit\Audience\Contracts\AudienceResolver`, `SocKit\Audience\Contracts\ContourResolver`, `SocKit\Audience\Contracts\GroupMembershipResolver`, `SocKit\Audience\Contracts\ReadCheckpoint`, `SocKit\Audience\Contracts\ResolvesAudienceInBatch`, `SocKit\Audience\Contracts\ResolvesGroupVerdicts`, `SocKit\Audience\Contracts\SurfaceAudiencePolicy`, `SocKit\Errors\Contracts\ProvidesProblem`, `SocKit\Groups\Contracts\MembershipAdministration`, `SocKit\Groups\Contracts\MembershipConsent`, `SocKit\Modules\Contracts\Module`, `SocKit\Modules\Contracts\ModuleSettingsSchema`, `SocKit\Operations\Contracts\MissingReceiptPolicy`, `SocKit\Operations\Contracts\MutationAuthorityFence`, `SocKit\Operations\Contracts\OutboxConsumer`, `SocKit\Operations\Contracts\OutboxResourceGuard`, `SocKit\Operations\Contracts\OwnerMutation`, `SocKit\Posts\Contracts\ContentSafety`, `SocKit\Posts\Contracts\MediaResolver`, `SocKit\Posts\Contracts\SubjectEraser`, `SocKit\Schema\Contracts\SchemaContribution`, `SocKit\Surfaces\Contracts\SurfaceDefinitions`, `SocKit\Surfaces\Contracts\TargetResolver`, `SocKit\Surfaces\Contracts\TargetWriteFence`

## Repository: `.private-vendor/tariffler`
```text
## HEAD (no branch)
```
- **`axiomasoft/tariffler-monorepo`** (`tariffler/composer.json`, php: `>=8.4 <8.7`)
- **`tariffler-example/tariffler-external-meter`** (`tariffler/examples/external-meter/v1/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"TarifflerExample\\DurationMeter\\": "src/"}`
  - Providers: `["TarifflerExample\\DurationMeter\\MeterServiceProvider"]`
- **`tariffler-example/tariffler-external-meter`** (`tariffler/examples/external-meter/v2/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"TarifflerExample\\DurationMeter\\": "src/"}`
  - Providers: `["TarifflerExample\\DurationMeter\\MeterServiceProvider"]`
- **`axiomasoft/tariffler`** (`tariffler/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tariffler\\Core\\": "src/"}`
  - Providers: `["Tariffler\\Core\\TarifflerServiceProvider"]`
- **`axiomasoft/tariffler-quotas`** (`tariffler/packages/quotas/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tariffler\\Quotas\\": "src/"}`
  - Providers: `["Tariffler\\Quotas\\QuotasServiceProvider"]`
- **`axiomasoft/tariffler-sponsorship`** (`tariffler/packages/sponsorship/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tariffler\\Sponsorship\\": "src/"}`
  - Providers: `["Tariffler\\Sponsorship\\SponsorshipServiceProvider"]`
- **`axiomasoft/tariffler-testkit`** (`tariffler/packages/testkit/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tariffler\\Testkit\\": "src/"}`
- **`tariffler-ci/core-consumer`** (`tariffler/resources/distribution/core/composer.json`, php: `>=8.4 <8.7`)
  - Interfaces (7): `Tariffler\Core\Contracts\AuthorityVerifier`, `Tariffler\Core\Contracts\CoverageContributor`, `Tariffler\Core\Contracts\FeatureEvaluator`, `Tariffler\Quotas\Contracts\BillableFeed`, `Tariffler\Quotas\Contracts\BillingRouteSupport`, `Tariffler\Quotas\Contracts\DeliveryEvidence`, `Tariffler\Quotas\Contracts\MeterDefinition`
  - Vendor Migration Files (10): e.g. `packages/core/database/migrations/2026_11_28_000000_create_trf_spaces_table.php`, `packages/core/database/migrations/2026_11_28_000001_create_trf_catalog_tables.php`, `packages/quotas/database/migrations/2026_11_29_000000_create_trf_quota_funding.php`, `packages/quotas/database/migrations/2026_11_29_000001_create_trf_usage_reservations.php`, `packages/quotas/database/migrations/2026_11_29_000002_create_trf_usage_revisions.php`, `packages/quotas/database/migrations/2026_11_29_000003_create_trf_delivery.php`, `packages/quotas/database/migrations/2026_11_29_000004_create_trf_occupancy_and_gauges.php`, `packages/quotas/database/migrations/2026_11_30_000000_add_spillover_and_capacity_pool_mode.php`

## Repository: `.private-vendor/tenant`
```text
## HEAD (no branch)
```
- **`axiomasoft/tenant-monorepo`** (`tenant/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/tenant`** (`tenant/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tenant\\": "src/"}`
- **`axiomasoft/tenant-laravel`** (`tenant/packages/laravel/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tenant\\Laravel\\": "src/"}`
  - Providers: `["Tenant\\Laravel\\TenantServiceProvider"]`
- **`axiomasoft/tenant-panels`** (`tenant/packages/panels/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tenant\\Panels\\": "src/"}`
  - Providers: `["Tenant\\Panels\\TenantPanelsServiceProvider"]`
- **`axiomasoft/tenant-postgres`** (`tenant/packages/postgres/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Tenant\\Postgres\\": "src/", "Tenant\\Exceptions\\": "src/Exceptions/Public/"}`
  - Providers: `["Tenant\\Postgres\\TenantPostgresServiceProvider"]`
- **`axiomasoft/tenant-lab-php84-l12`** (`tenant/tests/laravel/hosts/php84-l12/composer.json`, php: `>=8.4 <8.6`)
- **`axiomasoft/tenant-lab-php84-l13`** (`tenant/tests/laravel/hosts/php84-l13/composer.json`, php: `>=8.4 <8.6`)
- **`axiomasoft/tenant-lab-php85-l13`** (`tenant/tests/laravel/hosts/php85-l13/composer.json`, php: `>=8.4 <8.6`)
  - Attributes (2): `Tenant\Attributes\Api`, `Tenant\Attributes\Spi`
  - Interfaces (29): `Tenant\Contracts\Context\ContextCodec`, `Tenant\Contracts\Context\ContextResolver`, `Tenant\Contracts\Context\ExtensionDecoder`, `Tenant\Contracts\Context\FacetAccess`, `Tenant\Contracts\Runtime\DiagnosticSink`, `Tenant\Contracts\Runtime\Facility`, `Tenant\Contracts\Runtime\FrameState`, `Tenant\Contracts\Runtime\ObservationSink`, `Tenant\Contracts\Runtime\ParticipantFactory`, `Tenant\Contracts\Runtime\PhaseContext`, `Tenant\Contracts\Runtime\RestoreContext`, `Tenant\Contracts\Runtime\TenantRuntime`, `Tenant\Contracts\Runtime\TrackedStream`, `Tenant\Contracts\Verification\BindingVerifier`, `Tenant\Contracts\Verification\FacetAccessFactory`, `Tenant\Contracts\Verification\ManagementBindingVerifier`, `Tenant\Contracts\Verification\RuntimeBindingVerifier`, `Tenant\Contracts\Verification\RuntimeConnectionVerifier`, `Tenant\Laravel\Contracts\Facilities\ResourceScope`, `Tenant\Laravel\Contracts\Storage\ResourceFilesystem`, `Tenant\Laravel\Contracts\Storage\ResourceStorage`, `Tenant\Laravel\Queue\ContextDispatcher`, `Tenant\Panels\Contracts\PanelScopeResolver`, `Tenant\Postgres\Contracts\Lifecycle\ArchiveStore`, `Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor`, `Tenant\Postgres\Contracts\Provisioning\ProvisioningClaim`, `Tenant\Postgres\Contracts\Provisioning\ResourceBindings`, `Tenant\Postgres\Contracts\Provisioning\TemplateIntegrityVerifier`, `Tenant\Postgres\PostgresLifecycle`
  - Vendor Migration Files (7): e.g. `packages/postgres/database/migrations/2026_10_29_000001_create_tenant_pg_catalog.php`, `packages/postgres/database/migrations/2026_10_29_000002_create_tenant_pg_operations.php`, `packages/postgres/database/migrations/2026_10_29_000003_create_tenant_pg_provision_attempts.php`, `packages/postgres/database/migrations/2026_10_29_000004_add_pool_capacity.php`, `packages/postgres/database/migrations/2026_10_29_000005_add_cancellation_intent.php`, `packages/postgres/database/migrations/2026_10_29_000006_create_lifecycle_journal.php`, `packages/postgres/database/migrations/2026_10_29_000007_track_released_database_capacity.php`

## Repository: `.private-vendor/vaulter`
```text
## HEAD (no branch)
```
- **`axiomasoft/vaulter-monorepo`** (`vaulter/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/vaulter-azguard`** (`vaulter/packages/azguard/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\AzGuard\\": "src/"}`
  - Providers: `["Vaulter\\AzGuard\\VaulterAzGuardServiceProvider"]`
- **`axiomasoft/vaulter-core`** (`vaulter/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\": "src/"}`
  - Providers: `["Vaulter\\VaulterServiceProvider"]`
- **`axiomasoft/vaulter-documents`** (`vaulter/packages/documents/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Documents\\": "src/", "Vaulter\\Documents\\Database\\Factories\\": "database/factories/"}`
  - Providers: `["Vaulter\\Documents\\VaulterDocumentsServiceProvider"]`
- **`axiomasoft/vaulter-drive`** (`vaulter/packages/drive/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Drive\\": "src/", "Vaulter\\Drive\\Database\\Factories\\": "database/factories/"}`
  - Providers: `["Vaulter\\Drive\\VaulterDriveServiceProvider"]`
- **`axiomasoft/vaulter-filament`** (`vaulter/packages/filament/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Filament\\": "src/"}`
  - Providers: `["Vaulter\\Filament\\VaulterFilamentServiceProvider"]`
- **`axiomasoft/vaulter-media`** (`vaulter/packages/media/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Media\\": "src/"}`
  - Providers: `["Vaulter\\Media\\VaulterMediaServiceProvider"]`
- **`axiomasoft/vaulter`** (`vaulter/packages/vaulter/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/vaulter-webhooks`** (`vaulter/packages/webhooks/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Webhooks\\": "src/"}`
  - Providers: `["Vaulter\\Webhooks\\VaulterWebhooksServiceProvider"]`
- **`acme/core`** (`vaulter/tests/Repo/Fixtures/move-types/packages/core/composer.json`, php: `-`)
  - PSR-4: `{"Acme\\": "src/"}`
  - Providers: `["Acme\\Roles\\Role", "Acme\\PermX"]`
- **`acme/drive`** (`vaulter/tests/Repo/Fixtures/move-types/packages/drive/composer.json`, php: `-`)
  - PSR-4: `{"Acme\\Drive\\": "src/"}`
  - Attributes (3): `Vaulter\Attributes\EventSpec`, `Vaulter\Attributes\Icon`, `Vaulter\Attributes\Label`
  - Interfaces (94): `Vaulter\AzGuard\Contracts\AzGuardBackedUser`, `Vaulter\AzGuard\Contracts\AzGuardGuard`, `Vaulter\AzGuard\Contracts\SubjectEnumerator`, `Vaulter\Contracts\IdStrategy`, `Vaulter\Contracts\Modules\PluginActivationResolver`, `Vaulter\Contracts\Observability\MetricsRecorder`, `Vaulter\Contracts\Observability\TraceRecorder`, `Vaulter\Contracts\Routing\RouteLabelSource`, `Vaulter\Contracts\Security\ProductionInvariant`, `Vaulter\Contracts\Tenancy\ResolvesOwnerTenant`, `Vaulter\Contracts\Tenancy\TenantResolver`, `Vaulter\Documents\Contracts\AtomicDocumentMutation`, `Vaulter\Documents\Contracts\CollaborationProtocolDriver`, `Vaulter\Documents\Contracts\DocumentCodec`, `Vaulter\Documents\Contracts\DocumentContent`, `Vaulter\Documents\Contracts\DocumentExporter`, `Vaulter\Documents\Contracts\DocumentType`, `Vaulter\Documents\Contracts\ExportFilenameResolver`, `Vaulter\Documents\Contracts\LockedDocumentMutation`, `Vaulter\Documents\Contracts\ManagedDocumentCodec`, `Vaulter\Documents\Contracts\ReportsExportLoss`, `Vaulter\Documents\Contracts\RequiresCommandWrite`, `Vaulter\Documents\Contracts\RevisionPruneProtection`, `Vaulter\Documents\Contracts\SnapshotWriteHook`, `Vaulter\Documents\Contracts\SupportsCollaboration`, `Vaulter\Documents\Contracts\UpgradesSchema`, `Vaulter\Documents\State\CollaborativeState`, `Vaulter\Documents\State\PendingStateDrainer`, `Vaulter\Drive\Contracts\Access\AccessOperations`, `Vaulter\Drive\Contracts\Access\BreakGlassAuditSink`, `Vaulter\Drive\Contracts\Access\BreakGlassPolicy`, `Vaulter\Drive\Contracts\Access\EnumeratesRoleSubjects`, `Vaulter\Drive\Contracts\Access\GrantAuthoritativeDriver`, `Vaulter\Drive\Contracts\Access\NonEnumeratingPermissionDriver`, `Vaulter\Drive\Contracts\Access\NonProductionPermissionDriver`, `Vaulter\Drive\Contracts\Access\PermissionDriver`, `Vaulter\Drive\Contracts\Activity\ActivityOperations`, `Vaulter\Drive\Contracts\Content\ScanPolicyResolver`, `Vaulter\Drive\Contracts\Content\ScanWorkSettings`, `Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard`, `Vaulter\Drive\Contracts\DownloadGuard`, `Vaulter\Drive\Contracts\DriveExtension`, `Vaulter\Drive\Contracts\DriveHandle`, `Vaulter\Drive\Contracts\DriveHandleFactory`, `Vaulter\Drive\Contracts\FileOperations`, `Vaulter\Drive\Contracts\FolderOperations`, `Vaulter\Drive\Contracts\Handlers\FileHandler`, `Vaulter\Drive\Contracts\Handlers\FileHandlerRegistry`, `Vaulter\Drive\Contracts\Handlers\NodePresenter`, `Vaulter\Drive\Contracts\NodeContentLifecycle`, `Vaulter\Drive\Contracts\NodeOperations`, `Vaulter\Drive\Contracts\NodeSnapshotContributor`, `Vaulter\Drive\Contracts\Presentation\KindPresenter`, `Vaulter\Drive\Contracts\Profiles\ProfileOption`, `Vaulter\Drive\Contracts\PurgeOnlyContentLifecycle`, `Vaulter\Drive\Contracts\Sharing\ShareOperations`, `Vaulter\Drive\Contracts\Sharing\ShareTokenGenerator`, `Vaulter\Drive\Contracts\TrashOperations`, `Vaulter\Drive\Contracts\Uploads\MultipartUploadPort`, `Vaulter\Drive\Contracts\Uploads\UploadInspector`
  - Vendor Migration Files (42): e.g. `packages/core/database/migrations/0001_01_01_000001_create_v_outbox_table.php`, `packages/core/database/migrations/0001_01_01_000002_create_v_outbox_consumers_table.php`, `packages/core/database/migrations/0001_01_01_000003_create_v_outbox_deliveries_table.php`, `packages/core/database/migrations/0001_01_01_000004_create_v_idempotency_keys_table.php`, `packages/core/database/migrations/0001_01_01_000005_tune_autovacuum_to_v_outbox_table.php`, `packages/core/database/migrations/0001_01_01_000006_add_typed_request_hash_to_v_idempotency_keys_table.php`, `packages/documents/database/migrations/0001_01_01_000301_create_v_node_comments_table.php`, `packages/documents/database/migrations/0001_01_01_000302_create_v_documents_table.php`

## Repository: `.private-vendor/vaulter-ai`
```text
## HEAD (no branch)
```
- **`axiomasoft/vaulter-ai-monorepo`** (`vaulter-ai/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/vaulter-ai-agentools`** (`vaulter-ai/packages/agentools/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Ai\\AgenTools\\": "src/"}`
  - Providers: `["Vaulter\\Ai\\AgenTools\\AgenToolsServiceProvider"]`
- **`axiomasoft/vaulter-ai-collaboration`** (`vaulter-ai/packages/collaboration/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Ai\\Collaboration\\": "src/"}`
  - Providers: `["Vaulter\\Ai\\Collaboration\\CollaborationAiServiceProvider"]`
- **`axiomasoft/vaulter-ai-core`** (`vaulter-ai/packages/core/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Ai\\Core\\": "src/"}`
  - Providers: `["Vaulter\\Ai\\Core\\OfficeServiceProvider"]`
- **`axiomasoft/vaulter-ai-documents`** (`vaulter-ai/packages/documents/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Ai\\Documents\\": "src/"}`
  - Providers: `["Vaulter\\Ai\\Documents\\DocumentsAiServiceProvider"]`
- **`axiomasoft/vaulter-ai-laravel-ai`** (`vaulter-ai/packages/laravel-ai/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Ai\\LaravelAi\\": "src/"}`
  - Providers: `["Vaulter\\Ai\\LaravelAi\\LaravelAiServiceProvider"]`
- **`axiomasoft/vaulter-ai-sheets`** (`vaulter-ai/packages/sheets/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Ai\\Sheets\\": "src/"}`
  - Providers: `["Vaulter\\Ai\\Sheets\\SheetsAiServiceProvider"]`
  - Interfaces (25): `Vaulter\Ai\Core\Contracts\ApprovedCommandContextResolver`, `Vaulter\Ai\Core\Contracts\CallContextResolver`, `Vaulter\Ai\Core\Contracts\Clock`, `Vaulter\Ai\Core\Contracts\CommandOwner`, `Vaulter\Ai\Core\Contracts\CommandWriteCapability`, `Vaulter\Ai\Core\Contracts\HostPolicy`, `Vaulter\Ai\Core\Contracts\LlmPort`, `Vaulter\Ai\Core\Contracts\Office`, `Vaulter\Ai\Core\Contracts\OfficeCommand`, `Vaulter\Ai\Core\Contracts\OfficeExecutor`, `Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy`, `Vaulter\Ai\Core\Contracts\ProposalSuggestionPort`, `Vaulter\Ai\Core\Contracts\ProviderSecretStore`, `Vaulter\Ai\Core\Contracts\ResourceDirectory`, `Vaulter\Ai\Core\Contracts\ResourceReader`, `Vaulter\Ai\Core\Contracts\ResumableOfficeExecutor`, `Vaulter\Ai\Core\Contracts\RunContextResolver`, `Vaulter\Ai\Core\Contracts\RunDelegationStoreInterface`, `Vaulter\Ai\Core\Contracts\SheetVerificationEvidence`, `Vaulter\Ai\Core\Contracts\TextVerificationEvidence`, `Vaulter\Ai\Core\Contracts\TransactionRunner`, `Vaulter\Ai\Core\Contracts\WakeupTransport`, `Vaulter\Ai\Core\Workspace\ChatEventWakeup`, `Vaulter\Ai\Documents\Contracts\DocumentScopeResolver`, `Vaulter\Ai\Documents\Contracts\LiveTextJournal`
  - Vendor Migration Files (8): e.g. `packages/core/database/migrations/0001_01_01_000700_create_office_core_tables.php`, `packages/core/database/migrations/0001_01_01_000702_create_office_chat_tables.php`, `packages/core/database/migrations/0001_01_01_000703_create_vaulter_ai_channel_tables.php`, `packages/core/database/migrations/0001_01_01_000704_add_office_performance_indexes.php`, `packages/core/database/migrations/0001_01_01_000705_create_ai_provider_secrets_table.php`, `packages/core/database/migrations/0001_01_01_000706_add_chat_cancellation.php`, `packages/core/database/migrations/0001_01_01_000707_add_tenant_to_ai_dispatches.php`, `packages/documents/database/migrations/0001_01_01_000701_create_ai_documents_tables.php`

## Repository: `.private-vendor/vaulter-collaboration`
```text
## HEAD (no branch)
```
- **`axiomasoft/vaulter-collaboration-monorepo`** (`vaulter-collaboration/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Collaboration\\": "packages/collaboration/src/"}`
- **`axiomasoft/vaulter-collaboration`** (`vaulter-collaboration/packages/collaboration/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Collaboration\\": "src/"}`
  - Providers: `["Vaulter\\Collaboration\\VaulterCollaborationServiceProvider"]`
  - Interfaces (3): `Vaulter\Collaboration\Contracts\HostUserResolver`, `Vaulter\Collaboration\Drain\DrainWaiter`, `Vaulter\Collaboration\Revocation\ControlTransport`
  - Vendor Migration Files (9): e.g. `packages/collaboration/database/migrations/0001_01_01_000501_create_v_collaboration_heads_table.php`, `packages/collaboration/database/migrations/0001_01_01_000502_create_v_collaboration_updates_table.php`, `packages/collaboration/database/migrations/0001_01_01_000503_create_v_collaboration_receipts_table.php`, `packages/collaboration/database/migrations/0001_01_01_000504_create_v_collaboration_permission_versions_table.php`, `packages/collaboration/database/migrations/0001_01_01_000505_bound_collaboration_compaction_leases.php`, `packages/collaboration/database/migrations/0001_01_01_000506_add_strict_collaboration_rooms.php`, `packages/collaboration/database/migrations/0001_01_01_000507_align_collaboration_lease_expires_at_tz.php`, `packages/collaboration/database/migrations/0001_01_01_000508_index_collaboration_compaction_scans.php`

## Repository: `.private-vendor/vaulter-editor-pro`
```text
## HEAD (no branch)
```
- **`axiomasoft/vaulter-editor-pro-monorepo`** (`vaulter-editor-pro/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\EditorPro\\Contracts\\": "packages/exchange/src/PublicContracts/"}`
- **`axiomasoft/vaulter-editor-pro-exchange`** (`vaulter-editor-pro/packages/exchange/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\EditorPro\\Contracts\\": "src/PublicContracts/", "Vaulter\\EditorPro\\Exchange\\": "src/"}`
  - Providers: `["Vaulter\\EditorPro\\Exchange\\EditorProExchangeServiceProvider"]`
- **`axiomasoft/vaulter-editor-pro-review`** (`vaulter-editor-pro/packages/review/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\EditorPro\\Review\\": "src/"}`
  - Providers: `["Vaulter\\EditorPro\\Review\\EditorProReviewServiceProvider"]`
  - Interfaces (9): `Vaulter\EditorPro\Contracts\ContentProtectionPolicy`, `Vaulter\EditorPro\Contracts\DocumentPdfExporter`, `Vaulter\EditorPro\Contracts\DocumentTemplateRenderer`, `Vaulter\EditorPro\Exchange\Contracts\BeforeArtifactLinkHook`, `Vaulter\EditorPro\Exchange\Contracts\DocxExchangeRuntime`, `Vaulter\EditorPro\Exchange\Contracts\ExchangeActorResolver`, `Vaulter\EditorPro\Review\Contracts\PendingSuggestionReservations`, `Vaulter\EditorPro\Review\Contracts\ProposalMirrorPort`, `Vaulter\EditorPro\Review\Contracts\ProposalVisibilityPolicy`
  - Vendor Migration Files (10): e.g. `packages/exchange/database/migrations/0001_01_01_000801_create_editor_pro_exchange_tables.php`, `packages/exchange/database/migrations/0001_01_01_000802_create_editor_pro_exchange_sections_table.php`, `packages/exchange/database/migrations/0001_01_01_000804_reserve_suggestions_for_pending_docx_imports.php`, `packages/exchange/database/migrations/0001_01_01_000806_upgrade_mysql_exchange_identity_keys.php`, `packages/review/database/migrations/0001_01_01_000800_create_editor_pro_review_tables.php`, `packages/review/database/migrations/0001_01_01_000801_create_document_suggestions.php`, `packages/review/database/migrations/0001_01_01_000802_drop_redundant_review_document_indexes.php`, `packages/review/database/migrations/0001_01_01_000803_create_document_comment_states.php`

## Repository: `.private-vendor/vaulter-sheets`
```text
## HEAD (no branch)
```
- **`axiomasoft/vaulter-sheets-monorepo`** (`vaulter-sheets/composer.json`, php: `>=8.4 <8.7`)
- **`axiomasoft/vaulter-sheets`** (`vaulter-sheets/packages/sheets/composer.json`, php: `>=8.4 <8.7`)
  - PSR-4: `{"Vaulter\\Sheets\\": "src/"}`
  - Providers: `["Vaulter\\Sheets\\VaulterSheetsServiceProvider"]`
  - Interfaces (6): `Vaulter\Sheets\Contracts\WorkbookExchangeRuntime`, `Vaulter\Sheets\Contracts\WorkbookFormulaAddition`, `Vaulter\Sheets\Contracts\WorkbookOperations`, `Vaulter\Sheets\Contracts\WorkbookRangeReader`, `Vaulter\Sheets\Contracts\WorkbookRecoveryContext`, `Vaulter\Sheets\Contracts\WorkbookRuntime`
  - Vendor Migration Files (13): e.g. `packages/sheets/database/migrations/0001_01_01_000600_create_v_sheets_commands_table.php`, `packages/sheets/database/migrations/0001_01_01_000601_create_v_sheets_projection_builds_table.php`, `packages/sheets/database/migrations/0001_01_01_000602_create_v_sheets_projection_heads_table.php`, `packages/sheets/database/migrations/0001_01_01_000603_create_v_sheets_projection_sheets_table.php`, `packages/sheets/database/migrations/0001_01_01_000604_create_v_sheets_projection_tables_table.php`, `packages/sheets/database/migrations/0001_01_01_000605_create_v_sheets_projection_columns_table.php`, `packages/sheets/database/migrations/0001_01_01_000606_create_v_sheets_projection_rows_table.php`, `packages/sheets/database/migrations/0001_01_01_000607_create_v_sheets_projection_cells_table.php`

