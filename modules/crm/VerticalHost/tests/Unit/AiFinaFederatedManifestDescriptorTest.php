<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Billing\BillingModuleManifest;
use FlexCrm\Modules\Billing\Infrastructure\AiFina\AiFinaFederatedManifest;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RedeemSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsAction;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolveExternalEntityLinksQuery;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\VerticalHostModule;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
foreach ([
    '/packages/kernel/src/Identifiers/UuidV7.php',
    '/packages/kernel/src/Json/JsonObject.php',
    '/packages/kernel/src/Json/DuplicateJsonKeyException.php',
    '/packages/kernel/src/Json/StreamingJsonLexer.php',
    '/packages/kernel/src/Json/JcsCanonicalizer.php',
    '/packages/kernel/src/Json/JcsDigest.php',
    '/packages/kernel/src/Problem/ProblemCategory.php',
    '/packages/kernel/src/Problem/FieldViolation.php',
    '/packages/kernel/src/Problem/DomainProblem.php',
    '/packages/runtime/src/Operations/BoundarySchemaPolicy.php',
    '/packages/runtime/src/Operations/RecursiveBoundarySchemaValidator.php',
    '/packages/runtime/src/Operations/SchemaCompiler.php',
    '/packages/runtime/src/Operations/CompiledOperationSpec.php',
    '/packages/runtime/src/Operations/CompiledModuleSpec.php',
    '/packages/runtime/src/Operations/ManifestCompilerConfig.php',
    '/packages/runtime/src/Operations/ManifestCompilationResult.php',
    '/packages/runtime/src/Operations/ManifestCompiler.php',
    '/packages/sdk/src/ValueObjects/UuidV7.php',
    '/packages/sdk/src/Attributes/HttpMethod.php',
    '/packages/sdk/src/Attributes/IdempotencyPolicy.php',
    '/packages/sdk/src/Attributes/HitlPolicy.php',
    '/packages/sdk/src/Attributes/Operation.php',
    '/packages/sdk/src/Attributes/ExposeRest.php',
    '/packages/sdk/src/Attributes/ExposeWire.php',
    '/packages/sdk/src/Attributes/ExposeMcp.php',
    '/packages/sdk/src/Attributes/RequiresEntitlement.php',
    '/packages/sdk/src/Attributes/RequiresPermission.php',
    '/packages/sdk/src/Operations/OperationContext.php',
    '/packages/sdk/src/Events/ConsumerRegistration.php',
    '/packages/sdk/src/Access/PermissionCatalogContributor.php',
    '/packages/sdk/src/Access/PermissionDefinition.php',
    '/packages/sdk/src/Access/RolePresetGrant.php',
    '/packages/sdk/src/Settings/SettingsScopeLevel.php',
    '/packages/sdk/src/Settings/SettingDefinition.php',
    '/packages/sdk/src/Settings/ModuleSettingsContributor.php',
    '/packages/sdk/src/Entity/EntityTypeKey.php',
    '/packages/sdk/src/Entity/EntityRef.php',
    '/packages/sdk/src/Entity/EntitySummaryItem.php',
    '/packages/sdk/src/Entity/EntityAccessRequestItem.php',
    '/packages/sdk/src/Entity/EntityAccessDecision.php',
    '/packages/sdk/src/Entity/DiscussionProfile.php',
    '/packages/sdk/src/Entity/DriveProfile.php',
    '/packages/sdk/src/Entity/RetentionProfile.php',
    '/packages/sdk/src/Entity/EntityTypeDescriptor.php',
    '/packages/sdk/src/Placements/PlacementSlot.php',
    '/packages/sdk/src/Placements/PlacementSurfaceMode.php',
    '/packages/sdk/src/Placements/AppPlacementDescriptor.php',
    '/packages/sdk/src/ModuleManifest.php',
    '/packages/sdk/src/VerticalModuleContract.php',
    '/packages/sdk/src/FederatedModuleContract.php',
    '/packages/sdk/src/Federation/FederatedModule.php',
    '/packages/sdk/src/Verticals/PurgeBlocker.php',
    '/tools/src/Manifest/SdkManifestBridge.php',
    '/modules/crm/Access/src/Contracts/FieldPolicyMode.php',
    '/modules/crm/Access/src/Contracts/ResolvedFieldPolicy.php',
    '/modules/crm/Access/src/Contracts/FieldPolicyEnforcer.php',
    '/modules/central/Billing/src/Infrastructure/AiFina/AiFinaFederatedManifest.php',
    '/modules/central/Billing/src/BillingModuleManifest.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppCode.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/AppLifecycleState.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/PlacementMatchContext.php',
    '/modules/crm/VerticalHost/src/Domain/ValueObjects/ResolvedPlacement.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/InstalledApp.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/AppLifecycleEvent.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/SeededArtifact.php',
    '/modules/crm/VerticalHost/src/Domain/Entities/ExternalEntityLink.php',
    '/modules/crm/VerticalHost/src/Domain/Events/ExternalSessionRevokedV1.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/InstalledAppRepository.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/SeededArtifactRepository.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/VerticalRegistry.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/ExternalEntityLinkRepository.php',
    '/modules/crm/VerticalHost/src/Domain/Contracts/SiblingTokenIssuer.php',
    '/modules/crm/VerticalHost/src/Application/Services/ThreeWaySeedSynchronizer.php',
    '/modules/crm/VerticalHost/src/Application/Services/VerticalCoreWiringOrchestrator.php',
    '/modules/crm/VerticalHost/src/Application/Services/PlacementResolver.php',
    '/modules/crm/VerticalHost/src/Application/Services/SiblingSsoDelegationService.php',
    '/modules/crm/VerticalHost/src/Application/Actions/InstallAppInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/InstallAppOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/InstallAppAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/UpgradeAppInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/UpgradeAppOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/UpgradeAppAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/DisableAppInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/DisableAppOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/DisableAppAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/StartOffboardExportInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/StartOffboardExportOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/StartOffboardExportAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssueSiblingLaunchTokenInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssueSiblingLaunchTokenOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/IssueSiblingLaunchTokenAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RedeemSiblingLaunchTokenInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RedeemSiblingLaunchTokenOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RedeemSiblingLaunchTokenAction.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RevokeSiblingSessionsInput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RevokeSiblingSessionsOutput.php',
    '/modules/crm/VerticalHost/src/Application/Actions/RevokeSiblingSessionsAction.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ListInstalledAppsInput.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ListInstalledAppsOutput.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ListInstalledAppsQuery.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ResolvePlacementsInput.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ResolvePlacementsOutput.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ResolvePlacementsQuery.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ResolveExternalEntityLinksInput.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ResolveExternalEntityLinksOutput.php',
    '/modules/crm/VerticalHost/src/Application/Queries/ResolveExternalEntityLinksQuery.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Security/VerticalHostPermissionCatalog.php',
    '/modules/crm/VerticalHost/src/Presentation/SduiPayloadSanitizer.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/ProxymaSiblingGateway.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaFederatedModule.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaOutboxDispatcher.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaReconciliationConsumer.php',
    '/modules/crm/VerticalHost/src/Infrastructure/Federation/AiFinaEntityAuthorityAdapter.php',
    '/modules/crm/VerticalHost/src/VerticalHostModule.php',
] as $rel) {
    if (is_file($repoRoot.$rel)) {
        require_once $repoRoot.$rel;
    }
}

final class AiFinaFederatedManifestDescriptorTest extends TestCase
{
    #[Test]
    public function validatesCanonicalAppManifestV2SchemaAndHarmonizesWithBillingManifest(): void
    {
        $compiler = new ManifestCompiler();
        $federatedModule = new AiFinaFederatedModule();
        $rawJson = (string) file_get_contents($federatedModule->manifestPath());

        $validated = $compiler->validateAppManifestV2($rawJson);
        self::assertSame('axiomasoft.aifina', $validated['app_code']);
        self::assertSame('aifina', $validated['slug']);
        self::assertSame('external_app', $validated['delivery_tier']);
        self::assertSame('first_party_sibling', $validated['trust_tier']);
        self::assertSame('app:accounting', $validated['tariff_slot']);
        self::assertSame('hybrid_base_plus_seats', $validated['licensing']['mode']);
        self::assertTrue($validated['licensing']['owner_bypass_forbidden']);
        self::assertNull($validated['database']);
        self::assertNull($validated['php_entrypoints']);
        self::assertSame('mtls_hmac_proxyma', $validated['external_runtime']['auth_strategy']);
        self::assertSame('aifina_mtls_sibling', $validated['external_runtime']['webhook_endpoint_profile']);
        self::assertSame('certified_ru_processor_dpa', $validated['external_runtime']['pii_policy']);
        self::assertSame('https://aifina.internal.flex1.ru/mcp', $validated['external_runtime']['external_mcp']['resource_indicator']);
        self::assertCount(6, $validated['placements']);

        $ks2Placement = array_values(array_filter(
            $validated['placements'],
            static fn (array $p): bool => ($p['placement_code'] ?? '') === 'aifina_ks2_accounting_tab',
        ));
        self::assertCount(1, $ks2Placement);
        self::assertSame(['construction.ks2_act'], $ks2Placement[0]['target_filter']['entity_types']);

        $billingManifest = (new BillingModuleManifest())->aiFinaSiblingManifest();
        self::assertSame($billingManifest->pinnedMcpTools(), $federatedModule->pinnedMcpTools());
        self::assertCount(6, $billingManifest->placements());
        self::assertCount(3, $billingManifest->federatedEntities());

        $commercial = $billingManifest->commercialBinding();
        self::assertSame(1, $commercial['order_group']);
        self::assertSame(0, $commercial['revenue_share_bps']);
        self::assertTrue($commercial['co_termed_on_anchor_at']);
        self::assertTrue($commercial['owner_bypass_forbidden']);

        $verticalHostManifest = new VerticalHostModule();
        self::assertCount(10, $verticalHostManifest->operationClasses());
        self::assertCount(5, $verticalHostManifest->eventConsumers());

        $bridge = new SdkManifestBridge();
        $reflectedE94Ops = [
            $bridge->reflectOperationClass(IssueSiblingLaunchTokenAction::class),
            $bridge->reflectOperationClass(RedeemSiblingLaunchTokenAction::class),
            $bridge->reflectOperationClass(RevokeSiblingSessionsAction::class),
            $bridge->reflectOperationClass(ResolveExternalEntityLinksQuery::class),
        ];
        self::assertSame([
            'vertical_host.sibling.issue_launch_token',
            'vertical_host.sibling.redeem_launch_token',
            'vertical_host.sibling.revoke_sessions',
            'vertical_host.sibling.resolve_entity_links',
        ], array_map(static fn ($op): string => $op->operationId, $reflectedE94Ops));

        $bridgedFederated = $bridge->bridgeFederatedContract($billingManifest, 'central');
        self::assertSame('aifina', $bridgedFederated->moduleSlug);
        self::assertCount(5, $bridgedFederated->permissionKeys);
        self::assertCount(6, $bridgedFederated->placements);
    }

    #[Test]
    public function licensedAccountantInvokesPinnedReadAndHitlDraftTools(): void
    {
        $module = new AiFinaFederatedModule();
        $installed = $this->makeInstalledAiFina($module);
        $descriptors = AiFinaFederatedModule::canonicalToolDescriptors();

        $accountantCtx = new PlacementMatchContext(
            accountId: '01960000-0000-7000-8000-000000000042',
            actorUserId: '01960000-0000-7000-8000-000000000777',
            activeCompanyId: '01960000-0000-7000-8000-000000000201',
            slot: 'mcp.toolset',
            activeCapabilities: [
                'aifina.ledger.read',
                'aifina.reconciliation.read',
                'aifina.payments.draft',
            ],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );

        $visibleTools = $module->resolveVisibleMcpTools($installed, $accountantCtx, $descriptors);
        self::assertSame([
            'aifina_get_counterparty_balance',
            'aifina_list_ledger_entries',
            'aifina_reconcile_invoice_status',
            'aifina_create_payment_order_draft',
        ], $visibleTools);

        $readStatus = $module->authorizeFederatedToolInvocation(
            app: $installed,
            ctx: $accountantCtx,
            toolName: 'aifina_get_counterparty_balance',
            arguments: ['counterparty_company_ref' => 'sales.company:01960000-0000-7000-8000-000000000202'],
            remoteDescriptor: $descriptors['aifina_get_counterparty_balance'],
        );
        self::assertSame('auto_read_only_verified', $readStatus);

        $draftStatus = $module->authorizeFederatedToolInvocation(
            app: $installed,
            ctx: $accountantCtx,
            toolName: 'aifina_create_payment_order_draft',
            arguments: [
                'idempotency_key' => 'pay-draft-0001',
                'counterparty_company_ref' => 'sales.company:01960000-0000-7000-8000-000000000202',
                'amount_minor' => 2500000,
                'vat_rate_code' => 'vat_22',
                'payment_purpose' => 'Оплата по акту КС-2 №14',
                'due_date' => '2026-12-10',
            ],
            remoteDescriptor: $descriptors['aifina_create_payment_order_draft'],
            approvalTicket: 'at1:9f86d081884c7d659a2feaa0c55ad015',
            approverHasPersonalAppSeat: true,
        );
        self::assertSame('draft_awaiting_human_sign', $draftStatus);
    }

    #[Test]
    public function oneByteSchemaDriftTriggers403TamperedAndAuditLog(): void
    {
        $module = new AiFinaFederatedModule();
        $installed = $this->makeInstalledAiFina($module);
        $tamperedDescriptors = AiFinaFederatedModule::canonicalToolDescriptors();
        // Mutate 1 byte inside inputSchema
        $tamperedDescriptors['aifina_get_counterparty_balance']['inputSchema']['properties']['as_of_date']['format'] = 'datE';

        $accountantCtx = new PlacementMatchContext(
            accountId: '01960000-0000-7000-8000-000000000042',
            actorUserId: '01960000-0000-7000-8000-000000000777',
            activeCompanyId: '01960000-0000-7000-8000-000000000201',
            slot: 'mcp.toolset',
            activeCapabilities: ['aifina.ledger.read'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );

        /** @var list<array{event: string, context: array<string, mixed>}> $auditRecords */
        $auditRecords = [];

        try {
            $_res = $module->authorizeFederatedToolInvocation(
                app: $installed,
                ctx: $accountantCtx,
                toolName: 'aifina_get_counterparty_balance',
                arguments: ['counterparty_company_ref' => 'sales.company:01960000-0000-7000-8000-000000000202'],
                remoteDescriptor: $tamperedDescriptors['aifina_get_counterparty_balance'],
                auditLogger: static function (string $ev, array $ctxMap) use (&$auditRecords): void {
                    $auditRecords[] = ['event' => $ev, 'context' => $ctxMap];
                },
            );
            self::fail('Expected 1-byte schema drift to throw 403 ai.federated_tool_schema_tampered.');
        } catch (DomainProblem $e) {
            self::assertSame('ai.federated_tool_schema_tampered', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        self::assertCount(1, $auditRecords);
        self::assertSame('ai.federated_tool_schema_tampered', $auditRecords[0]['event']);
        self::assertSame('aifina_get_counterparty_balance', $auditRecords[0]['context']['tool_name']);
    }

    #[Test]
    public function rejectsReverseMcpSamplingAndDraftWithoutAt1Ticket(): void
    {
        $module = new AiFinaFederatedModule();
        $installed = $this->makeInstalledAiFina($module);
        $descriptors = AiFinaFederatedModule::canonicalToolDescriptors();

        try {
            $module->rejectInboundMcpMethod('sampling/createMessage');
            self::fail('Expected reverse MCP sampling to be rejected.');
        } catch (DomainProblem $e) {
            self::assertSame('ai.federated_reverse_sampling_forbidden', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        $accountantCtx = new PlacementMatchContext(
            accountId: '01960000-0000-7000-8000-000000000042',
            actorUserId: '01960000-0000-7000-8000-000000000777',
            activeCompanyId: '01960000-0000-7000-8000-000000000201',
            slot: 'mcp.toolset',
            activeCapabilities: ['aifina.payments.draft'],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );

        try {
            $_withoutTicket = $module->authorizeFederatedToolInvocation(
                app: $installed,
                ctx: $accountantCtx,
                toolName: 'aifina_create_payment_order_draft',
                arguments: ['idempotency_key' => 'pay-draft-0002'],
                remoteDescriptor: $descriptors['aifina_create_payment_order_draft'],
                approvalTicket: null,
                approverHasPersonalAppSeat: true,
            );
            self::fail('Expected missing at1: ticket to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('ai.confirmation_gate_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
    }

    private function makeInstalledAiFina(AiFinaFederatedModule $module): InstalledApp
    {
        $now = new DateTimeImmutable('2026-12-04T09:00:00Z', new DateTimeZone('UTC'));

        return new InstalledApp(
            id: '01960000-0000-7000-8000-000000000333',
            accountId: '01960000-0000-7000-8000-000000000042',
            appCode: AppCode::fromString('axiomasoft.aifina'),
            slug: 'aifina',
            deliveryTier: 'external_app',
            trustTier: 'first_party_sibling',
            tariffSlot: 'app:accounting',
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: '2.4.0',
            seedChecksumSha256: str_repeat('c', 64),
            manifestSnapshot: $module->readManifestJson(),
            installedBy: '01960000-0000-7000-8000-000000000001',
            installedAt: $now,
            updatedAt: $now,
        );
    }
}
