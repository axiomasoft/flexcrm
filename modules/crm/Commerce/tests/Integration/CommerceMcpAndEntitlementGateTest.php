<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexCrm\Modules\Commerce\Application\Actions\IssueOrderFromQuoteAction;
use FlexCrm\Modules\Commerce\Application\Actions\IssueOrderFromQuoteInput;
use FlexCrm\Modules\Commerce\Application\Actions\UpdateCustomerSubscriptionAction;
use FlexCrm\Modules\Commerce\Application\Actions\UpdateCustomerSubscriptionInput;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzOrderBillingGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzSubscriptionGateway;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\ClientSubscription;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialQuote;
use FlexCrm\Modules\Commerce\Presentation\Manifest\CommerceModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use stdClass;

$root = dirname(__DIR__, 5);
require_once $root.'/packages/testing/tests/bootstrap.php';
require_once $root.'/tools/src/Manifest/SdkManifestBridge.php';
foreach ([
    '/modules/crm/Commerce/src/Domain/Problems/CommerceProblems.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/MoneyLineTotals.php',
    '/modules/crm/Commerce/src/Domain/ValueObjects/RationalVatRate.php',
    '/modules/crm/Commerce/src/Domain/Entities/QuoteLineItem.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialQuote.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialOrder.php',
    '/modules/crm/Commerce/src/Domain/Entities/CommercialInvoice.php',
    '/modules/crm/Commerce/src/Domain/Entities/ClientSubscription.php',
    '/modules/crm/Commerce/src/Domain/Events/CommercialQuoteSyncedEvent.php',
    '/modules/crm/Commerce/src/Domain/Events/CommercialDocumentPostedEvent.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzCatalogGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzPricingGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzStockGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzOrderBillingGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/CommerzSubscriptionGateway.php',
    '/modules/crm/Commerce/src/Domain/Contracts/QuoteRepository.php',
    '/modules/crm/Commerce/src/Domain/Contracts/OrderRepository.php',
    '/modules/crm/Commerce/src/Domain/Contracts/InvoiceDocumentExporter.php',
    '/modules/crm/Commerce/src/Infrastructure/Outbox/CommerceOutboxPublisher.php',
    '/modules/crm/Commerce/src/Application/Services/TaxRateResolverService.php',
    '/modules/crm/Commerce/src/Application/Services/DealQuoteSnapshotSyncService.php',
    '/modules/crm/Commerce/src/Application/Queries/SearchCommerceCatalogQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/ResolveProductPriceQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/CheckWarehouseStockQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/GetQuoteQuery.php',
    '/modules/crm/Commerce/src/Application/Queries/ListOrdersQuery.php',
    '/modules/crm/Commerce/src/Application/Actions/CreateQuoteFromDealAction.php',
    '/modules/crm/Commerce/src/Application/Actions/SyncDealQuoteItemsAction.php',
    '/modules/crm/Commerce/src/Application/Actions/SubmitQuoteForApprovalAction.php',
    '/modules/crm/Commerce/src/Application/Actions/IssueOrderFromQuoteAction.php',
    '/modules/crm/Commerce/src/Application/Actions/GenerateInvoicePdfAction.php',
    '/modules/crm/Commerce/src/Application/Actions/UpdateCustomerSubscriptionAction.php',
    '/modules/crm/Commerce/src/Application/Actions/AutoIssueOrderOnDealWonAction.php',
    '/modules/crm/Commerce/src/Presentation/Manifest/CommerceModuleManifest.php',
] as $file) {
    require_once $root.$file;
}

final class CommerceMcpAndEntitlementGateTest extends TestCase
{
    public function testManifestExports11CanonicalMcpToolsAndOneDealWonConsumer(): void
    {
        $manifest = new CommerceModuleManifest();
        $bridge = new SdkManifestBridge();
        $spec = $bridge->bridgeModuleManifest($manifest);

        self::assertSame('commerce', $spec->moduleSlug);
        self::assertSame('crm', $spec->cellId);
        self::assertSame(['commerce'], $spec->ownedSchemas);
        self::assertCount(11, $spec->operations);
        self::assertCount(2, $spec->eventConsumers);
        self::assertSame('sales.deal.won.v1', $spec->eventConsumers[0]['eventType']);
        self::assertSame('commerce.invoice.pdf_render_requested.v1', $spec->eventConsumers[1]['eventType']);

        $expectedMcpTools = [
            'commerce_search_catalog',
            'commerce_resolve_price',
            'commerce_check_stock',
            'commerce_get_quote',
            'commerce_list_orders',
            'commerce_create_quote_from_deal',
            'commerce_sync_deal_items',
            'commerce_submit_quote_for_approval',
            'commerce_issue_order_from_quote',
            'commerce_generate_invoice_pdf',
            'commerce_manage_subscription',
        ];

        $actualMcpTools = [];
        foreach ($spec->operations as $op) {
            self::assertNotNull($op->mcp);
            $name = (string) $op->mcp['name'];
            self::assertMatchesRegularExpression('/^(?!mcp__)[a-z][a-z0-9_]{2,63}$/', $name);
            self::assertStringNotContainsString('.', $name);
            self::assertNotEmpty($op->entitlements);
            self::assertSame('app:commerce', $op->entitlements[0]['appSlot']);
            self::assertTrue($op->entitlements[0]['requiresUserSeat']);
            $actualMcpTools[] = $name;
        }

        self::assertEqualsCanonicalizing($expectedMcpTools, $actualMcpTools);
    }

    public function testMissingAppCommerceSlotOrAppSeatReturns403SeatRequired(): void
    {
        $manifest = new CommerceModuleManifest();
        $spec = (new SdkManifestBridge())->bridgeModuleManifest($manifest);

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturn(0);

        $pipeline = new OperationPipeline(
            hooks: $this->makeHooks(
                tariffGate: static function (ScopeContext $scope, CompiledOperationSpec $opSpec): void {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'entitlements.seat_required',
                        detail: 'Active app:commerce slot and personal AppSeat are required.',
                        httpStatusOverride: 403,
                    );
                },
                confirmationGate: static function (ScopeContext $scope, CompiledOperationSpec $opSpec, array $input, ?string $ticket): void {},
            ),
            connection: $conn,
        );

        foreach ($spec->operations as $op) {
            $env = new OperationRequestEnvelope(
                channel: OperationChannel::MCP,
                operationId: $op->operationId,
                rawJsonBody: '{}',
                deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
                idempotencyKey: $op->mutation ? 'at1:'.UuidV7::generate() : null,
                approvalTicket: $op->hitlPolicy === 'required_confirmation_gate' ? 'at1:approved' : null,
            );

            try {
                $_res = $pipeline->execute($op, $env);
                self::fail('Expected 403 entitlements.seat_required for '.$op->operationId);
            } catch (DomainProblem $problem) {
                self::assertSame('entitlements.seat_required', $problem->errorCode);
                self::assertSame(403, $problem->httpStatus());
            }
        }
    }

    public function testAlwaysTwoPhaseActionsFailWith428ConfirmationRequiredWithoutAt1Ticket(): void
    {
        $manifest = new CommerceModuleManifest();
        $spec = (new SdkManifestBridge())->bridgeModuleManifest($manifest);
        $byId = [];
        foreach ($spec->operations as $op) {
            $byId[$op->operationId] = $op;
        }

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturn(0);

        $pipeline = new OperationPipeline(
            hooks: $this->makeHooks(
                tariffGate: static function (ScopeContext $scope, CompiledOperationSpec $opSpec): void {},
                confirmationGate: static function (ScopeContext $scope, CompiledOperationSpec $opSpec, array $input, ?string $ticket): void {
                    if ($ticket === null || ! str_starts_with($ticket, 'at1:')) {
                        throw new DomainProblem(
                            category: ProblemCategory::PreconditionFailed,
                            errorCode: 'commerce.confirmation_required',
                            detail: 'AlwaysTwoPhase HITL at1: ticket is required.',
                            httpStatusOverride: 428,
                            legacyCode: 'confirmation_required',
                        );
                    }
                },
            ),
            connection: $conn,
        );

        foreach (['commerce.orders.issue_from_quote', 'commerce.subscriptions.update'] as $opId) {
            $env = new OperationRequestEnvelope(
                channel: OperationChannel::MCP,
                operationId: $opId,
                rawJsonBody: '{}',
                deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
                idempotencyKey: 'idem-without-at1',
                approvalTicket: null,
            );

            try {
                $_res = $pipeline->execute($byId[$opId], $env);
                self::fail('Expected 428 confirmation_required on pipeline for '.$opId);
            } catch (DomainProblem $problem) {
                self::assertSame(428, $problem->httpStatus());
                self::assertSame('confirmation_required', $problem->legacyV1Code());
            }
        }

        // Direct handler defense-in-depth check without at1: idempotencyKey
        $ctxWithoutAt1 = $this->makeContext('idem-not-at1');
        $issueAction = new IssueOrderFromQuoteAction(
            quotes: $this->createStub(QuoteRepository::class),
            orders: $this->createStub(OrderRepository::class),
            orderBilling: $this->createStub(CommerzOrderBillingGateway::class),
        );
        try {
            $issueAction->execute(new IssueOrderFromQuoteInput(UuidV7::generate(), 1), $ctxWithoutAt1);
            self::fail('Expected 428 confirmation_required directly on IssueOrderFromQuoteAction.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('confirmation_required', $problem->legacyV1Code());
        }

        $subAction = new UpdateCustomerSubscriptionAction(
            orders: $this->createStub(OrderRepository::class),
            subscriptions: $this->createStub(CommerzSubscriptionGateway::class),
        );
        try {
            $subAction->execute(new UpdateCustomerSubscriptionInput(UuidV7::generate(), 'pause', 1), $ctxWithoutAt1);
            self::fail('Expected 428 confirmation_required directly on UpdateCustomerSubscriptionAction.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('confirmation_required', $problem->legacyV1Code());
        }
    }

    private function makeHooks(callable $tariffGate, callable $confirmationGate): PipelineHooks
    {
        return new PipelineHooks(
            monotonicClockNs: static fn (): int => hrtime(true),
            schemaValidator: static function (array $input, array $schema): void {},
            scopeResolver: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $spec): ScopeContext => ScopeContext::forTenant(
                product: 'flexcrm',
                accountId: UuidV7::generate(),
                companyId: UuidV7::generate(),
                visibleCompanyIds: [],
                actorUserId: UuidV7::generate(),
                activeRoleId: UuidV7::generate(),
                schemas: ['commerce', 'pg_temp'],
            ),
            tariffGate: $tariffGate(...),
            permissionGate: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input): void {},
            flsWriteGuard: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $input): void {},
            confirmationGate: $confirmationGate(...),
            rateLimiter: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            contextFactory: fn (ScopeContext $scope, OperationRequestEnvelope $env, CompiledOperationSpec $spec): OperationContext => $this->makeContext('at1:ticket'),
            epochFenceVerifier: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFence: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): null => null,
            idempotencyStore: static function (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest, mixed $res): void {},
            inputHydrator: static fn (string $class, array $input): object => new stdClass(),
            handlerResolver: static fn (string $class): object => new stdClass(),
            flsReadProjector: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $payload): array => $payload,
            dirtySetSignaler: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
        );
    }

    private function makeContext(string $idempotencyKey): OperationContext
    {
        $companyId = SdkUuidV7::fromString(UuidV7::generate());

        return new OperationContext(
            accountId: SdkUuidV7::fromString(UuidV7::generate()),
            activeCompanyId: $companyId,
            companyMode: 'scoped',
            visibleCompanyIds: [$companyId->value],
            actorUserId: SdkUuidV7::fromString(UuidV7::generate()),
            activeRoleId: SdkUuidV7::fromString(UuidV7::generate()),
            orgScopeLtree: 'root',
            licensedAppSlots: ['app:commerce'],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString(UuidV7::generate()),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'mcp',
        );
    }
}
