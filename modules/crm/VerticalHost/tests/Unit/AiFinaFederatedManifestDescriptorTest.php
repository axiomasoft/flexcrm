<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\Billing\BillingModuleManifest;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RedeemSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\RevokeSiblingSessionsAction;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolveExternalEntityLinksQuery;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaFederatedModule;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\AiFinaOutboxDispatcher;
use FlexCrm\Modules\VerticalHost\VerticalHostModule;
use Flex\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
if (! class_exists(\FlexCrm\Modules\Billing\Infrastructure\AiFina\AiFinaFederatedManifest::class) && is_file($repoRoot.'/modules/central/Billing/src/Infrastructure/AiFina/AiFinaFederatedManifest.php')) {
    require_once $repoRoot.'/modules/central/Billing/src/Infrastructure/AiFina/AiFinaFederatedManifest.php';
}
if (! class_exists(BillingModuleManifest::class) && is_file($repoRoot.'/modules/central/Billing/src/BillingModuleManifest.php')) {
    require_once $repoRoot.'/modules/central/Billing/src/BillingModuleManifest.php';
}
if (! class_exists(SdkManifestBridge::class) && is_file($repoRoot.'/tools/src/Manifest/SdkManifestBridge.php')) {
    require_once $repoRoot.'/tools/src/Manifest/SdkManifestBridge.php';
}

final class AiFinaFederatedManifestDescriptorTest extends TestCase
{
    #[Test]
    public function validatesCanonicalAppManifestV2SchemaAndHarmonizesWithBillingManifest(): void
    {
        $compiler = new ManifestCompiler();
        $federatedModule = $this->makeConfiguredModule();
        $rawJson = (string) file_get_contents($federatedModule->manifestPath());

        $schemaJson = (string) file_get_contents(dirname(__DIR__, 5).'/contracts/_shared/app-manifest.v2.schema.json');
        $validated = $compiler->validateAppManifestV2($rawJson, $schemaJson);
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

        // Strictly zero `sandboxed_frame` placements for 1st-party sibling unified shell!
        foreach ($validated['placements'] as $placementSpec) {
            self::assertNotSame('sandboxed_frame', $placementSpec['render_mode']);
            self::assertArrayNotHasKey('frame_source', $placementSpec);
        }

        $sdkPlacements = $federatedModule->placements();
        self::assertCount(6, $sdkPlacements);
        $shellPlacements = array_values(array_filter(
            $sdkPlacements,
            static fn ($p): bool => $p->surfaceMode === PlacementSurfaceMode::FEDERATED_SIBLING_SHELL,
        ));
        self::assertCount(5, $shellPlacements);

        $ks2Placement = array_values(array_filter(
            $validated['placements'],
            static fn (array $p): bool => ($p['placement_code'] ?? '') === 'aifina_ks2_accounting_tab',
        ));
        self::assertCount(1, $ks2Placement);
        self::assertSame(['construction.ks2_act'], $ks2Placement[0]['target_filter']['entity_types']);

        // Dot-notation role presets harmonized across JSON manifest, VerticalHost, and Billing manifests
        $modulePresets = $federatedModule->presetMetadata();
        $billingManifest = (new BillingModuleManifest())->aiFinaSiblingManifest();
        self::assertSame($federatedModule->readManifestJson(), $billingManifest->readManifestJson());
        self::assertSame($modulePresets, $billingManifest->presetMetadata());
        self::assertSame('aifina.chief_accountant', $modulePresets['aifina_chief_accountant']['preset_key']);
        self::assertSame('aifina.accountant', $modulePresets['aifina_accountant']['preset_key']);
        self::assertSame('aifina.finance_auditor', $modulePresets['aifina_finance_auditor']['preset_key']);

        self::assertSame($billingManifest->pinnedMcpTools(), $federatedModule->pinnedMcpTools());
        self::assertCount(6, $billingManifest->placements());
        self::assertCount(3, $billingManifest->federatedEntities());

        $commercial = $billingManifest->commercialBinding();
        self::assertSame(1, $commercial['order_group']);
        self::assertSame(0, $commercial['revenue_share_bps']);
        self::assertTrue($commercial['co_termed_on_anchor_at']);
        self::assertTrue($commercial['owner_bypass_forbidden']);

        $verticalHostManifest = new VerticalHostModule();
        $operationClasses = $verticalHostManifest->operationClasses();
        self::assertCount(12, $operationClasses);
        foreach ([
            IssueSiblingLaunchTokenAction::class,
            RedeemSiblingLaunchTokenAction::class,
            RevokeSiblingSessionsAction::class,
            ResolveExternalEntityLinksQuery::class,
        ] as $siblingOperationClass) {
            self::assertContains($siblingOperationClass, $operationClasses);
        }
        self::assertCount(4, $verticalHostManifest->eventConsumers());
        self::assertSame(['core.finance.document_ready.v1'], $validated['event_wiring']['subscribes_core_contracts']);
        $documentConsumers = array_filter(
            $verticalHostManifest->eventConsumers(),
            static fn ($consumer): bool => $consumer->handlerClass === AiFinaOutboxDispatcher::class,
        );
        self::assertSame($validated['event_wiring']['subscribes_core_contracts'], array_column($documentConsumers, 'eventType'));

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
        /** @var array<string, string> $issuedTicketsById */
        $issuedTicketsById = [];
        $module = $this->makeConfiguredModule($issuedTicketsById);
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

        $draftArgs = [
            'idempotency_key' => 'pay-draft-0001',
            'counterparty_company_ref' => 'sales.company:01960000-0000-7000-8000-000000000202',
            'amount_minor' => 2500000,
            'vat_rate_code' => 'vat_22',
            'payment_purpose' => 'Оплата по акту №14',
            'due_date' => '2026-12-10',
        ];
        $payloadJcsSha = $module->computeApprovalPayloadJcsSha256('aifina_create_payment_order_draft', $draftArgs);
        $ticket = 'at1:ticket_0001';
        $issuedTicketsById[$ticket] = 'aifina_create_payment_order_draft|'.$payloadJcsSha;

        $draftStatus = $module->authorizeFederatedToolInvocation(
            app: $installed,
            ctx: $accountantCtx,
            toolName: 'aifina_create_payment_order_draft',
            arguments: $draftArgs,
            remoteDescriptor: $descriptors['aifina_create_payment_order_draft'],
            approvalTicket: $ticket,
            approverHasPersonalAppSeat: true,
        );
        self::assertSame('draft_awaiting_human_sign', $draftStatus);
    }

    #[Test]
    public function oneByteSchemaDriftTriggers403TamperedAndAuditLog(): void
    {
        $module = $this->makeConfiguredModule();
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
            $_ = $module->authorizeFederatedToolInvocation(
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
        $module = $this->makeConfiguredModule();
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
            $_ = $module->authorizeFederatedToolInvocation(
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

    #[Test]
    public function rejectsAt1JcsHashMismatchUnknownToolAndGatesAllMutatingTools(): void
    {
        /** @var array<string, string> $issuedTickets */
        $issuedTickets = [];
        $module = $this->makeConfiguredModule($issuedTickets);
        $installed = $this->makeInstalledAiFina($module);
        $descriptors = AiFinaFederatedModule::canonicalToolDescriptors();

        $accountantCtx = new PlacementMatchContext(
            accountId: '01960000-0000-7000-8000-000000000042',
            actorUserId: '01960000-0000-7000-8000-000000000777',
            activeCompanyId: '01960000-0000-7000-8000-000000000201',
            slot: 'mcp.toolset',
            activeCapabilities: [
                'aifina.ledger.read',
                'aifina.reconciliation.manage',
                'aifina.payments.draft',
            ],
            assignedAppSlots: ['plan:base', 'app:accounting'],
            entitledTariffSlots: ['plan:base', 'app:accounting'],
            entitledFeatures: ['accounting.aifina_federation.enabled'],
        );

        // 1. Unknown / unpinned tool invoked by a licensed accountant -> distinct `403 ai.federated_tool_unpinned`!
        try {
            $_ = $module->authorizeFederatedToolInvocation(
                app: $installed,
                ctx: $accountantCtx,
                toolName: 'aifina_drop_general_ledger',
                arguments: [],
                remoteDescriptor: [
                    'name' => 'aifina_drop_general_ledger',
                    'description' => 'Unpinned destructive tool.',
                    'inputSchema' => ['type' => 'object'],
                ],
            );
            self::fail('Expected unknown/unpinned tool to throw ai.federated_tool_unpinned.');
        } catch (DomainProblem $e) {
            self::assertSame('ai.federated_tool_unpinned', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // 2. `at1:` ticket bound to approved arguments MUST fail closed if arguments are modified (`amount_minor` drift)!
        $approvedArgs = [
            'idempotency_key' => 'pay-draft-0099',
            'counterparty_company_ref' => 'sales.company:01960000-0000-7000-8000-000000000202',
            'amount_minor' => 100000,
            'vat_rate_code' => 'vat_22',
            'payment_purpose' => 'Согласованный платёж',
            'due_date' => '2026-12-12',
        ];
        $approvedHash = $module->computeApprovalPayloadJcsSha256('aifina_create_payment_order_draft', $approvedArgs);
        $ticket = 'at1:approved_ticket_99';
        $issuedTickets[$ticket] = 'aifina_create_payment_order_draft|'.$approvedHash;

        $tamperedArgs = $approvedArgs;
        $tamperedArgs['amount_minor'] = 9900000;

        try {
            $_ = $module->authorizeFederatedToolInvocation(
                app: $installed,
                ctx: $accountantCtx,
                toolName: 'aifina_create_payment_order_draft',
                arguments: $tamperedArgs,
                remoteDescriptor: $descriptors['aifina_create_payment_order_draft'],
                approvalTicket: $ticket,
                approverHasPersonalAppSeat: true,
            );
            self::fail('Expected tampered arguments to fail at1: JCS SHA-256 verification.');
        } catch (DomainProblem $e) {
            self::assertSame('ai.confirmation_gate_ticket_mismatch', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // 3. Unconfigured `confirmationGateVerifier` (`null`) fails closed on `at1:` verification
        $unconfiguredModule = new AiFinaFederatedModule();
        try {
            $_ = $unconfiguredModule->authorizeFederatedToolInvocation(
                app: $installed,
                ctx: $accountantCtx,
                toolName: 'aifina_create_payment_order_draft',
                arguments: $approvedArgs,
                remoteDescriptor: $descriptors['aifina_create_payment_order_draft'],
                approvalTicket: $ticket,
                approverHasPersonalAppSeat: true,
            );
            self::fail('Expected null confirmationGateVerifier to fail closed.');
        } catch (DomainProblem $e) {
            self::assertSame('ai.confirmation_gate_unconfigured', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }

        // 4. ANY non-read-only (`read_only === false`) pinned tool in manifest snapshot requires `at1:` ConfirmationGate
        $voucherDescriptor = [
            'name' => 'aifina_post_closing_voucher_draft',
            'description' => 'Create closing voucher draft.',
            'inputSchema' => ['type' => 'object', 'additionalProperties' => false],
        ];
        $jcs = new JcsCanonicalizer();
        $voucherSha = hash('sha256', $jcs->canonicalizeValue($voucherDescriptor, true));
        $customSnapshot = $module->readManifestJson();
        $customSnapshot['operations']['mcp_tools'][] = [
            'name' => 'aifina_post_closing_voucher_draft',
            'required_permission' => 'aifina.reconciliation.manage',
            'read_only' => false,
        ];
        $customSnapshot['external_runtime']['external_mcp']['pinned_tools'][] = [
            'name' => 'aifina_post_closing_voucher_draft',
            'schema_sha256' => $voucherSha,
            'declared_read_only' => false,
            'effective_hitl_policy' => 'confirm_on_write',
        ];
        $customInstalled = new InstalledApp(
            id: $installed->id,
            accountId: $installed->accountId,
            appCode: $installed->appCode,
            slug: $installed->slug,
            deliveryTier: $installed->deliveryTier,
            trustTier: $installed->trustTier,
            tariffSlot: $installed->tariffSlot,
            companionExternalSlot: null,
            lifecycleState: AppLifecycleState::Active,
            installedVersion: $installed->installedVersion,
            seedChecksumSha256: $installed->seedChecksumSha256,
            manifestSnapshot: $customSnapshot,
            installedBy: $installed->installedBy,
            installedAt: $installed->installedAt,
            updatedAt: $installed->updatedAt,
        );

        try {
            $_ = $module->authorizeFederatedToolInvocation(
                app: $customInstalled,
                ctx: $accountantCtx,
                toolName: 'aifina_post_closing_voucher_draft',
                arguments: [],
                remoteDescriptor: $voucherDescriptor,
                approvalTicket: null,
                approverHasPersonalAppSeat: true,
            );
            self::fail('Expected non-read-only voucher draft tool to require at1: ConfirmationGate.');
        } catch (DomainProblem $e) {
            self::assertSame('ai.confirmation_gate_required', $e->errorCode);
            self::assertSame(403, $e->httpStatus());
        }
    }

    /**
     * @param array<string, string> $issuedTickets
     */
    private function makeConfiguredModule(array &$issuedTickets = []): AiFinaFederatedModule
    {
        return new AiFinaFederatedModule(
            confirmationGateVerifier: static function (
                string $ticket,
                string $toolName,
                string $expectedPayloadJcsSha256,
            ) use (&$issuedTickets): bool {
                $bound = $issuedTickets[$ticket] ?? null;

                return $bound !== null && hash_equals($bound, $toolName.'|'.$expectedPayloadJcsSha256);
            },
        );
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
