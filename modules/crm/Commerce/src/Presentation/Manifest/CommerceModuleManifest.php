<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Presentation\Manifest;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use FlexCrm\Modules\Commerce\Application\Actions\{ApplyPaymentReceiptAction, AutoIssueOrderOnDealWonAction, CheckoutTenantCartAction, CreateQuoteFromDealAction, GenerateInvoicePdfAction, IssueOrderFromQuoteAction, QuoteTenantCartAction, ReceiveOrderReturnAction, ReconcileStockOrderAction, ReturnOrderLinesAction, StartOrderPaymentAction, SubmitQuoteForApprovalAction, SyncDealQuoteItemsAction, UpdateCustomerSubscriptionAction};
use FlexCrm\Modules\Commerce\Application\Queries\{CheckWarehouseStockQuery, GetQuoteQuery, ListOrderReturnsQuery, ListOrdersQuery, ReadOrderPaymentAttemptQuery, ReadPublicOrderReceiptQuery, ReadPublicStoreCatalogQuery, ReadPublicStoreProductQuery, ResolveProductPriceQuery, SearchCommerceCatalogQuery};
use FlexCrm\Modules\Commerce\Infrastructure\AiFina\CommerceFinanceDocumentBridge;
use Flex\Sdk\Access\{PermissionCatalogContributor, PermissionDefinition};
use Flex\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\CellModuleManifest;
use FlexCrm\Sdk\Settings\{ModuleSettingsContributor, SettingDefinition, SettingsScopeLevel};

final readonly class CommerceModuleManifest implements CellModuleManifest, PermissionCatalogContributor, ModuleSettingsContributor
{
    public function moduleSlug(): string { return 'commerce'; }
    public function cellId(): string { return 'crm'; }
    public function composerPackage(): string { return 'flexcrm/mod-commerce'; }
    public function ownedSchemas(): array { return ['commerce']; }
    public function serviceProviderClass(): ?string { return null; }
    public function entityTypeContributors(): array { return []; }
    public function permissionCatalogContributors(): array { return [self::class]; }
    public function settingsContributors(): array { return [self::class]; }
    public function placements(): array { return []; }
    public function rolePresetGrants(): array { return []; }

    /**
     * @return list<class-string>
     */
    public function financeDocumentBridges(): array
    {
        return [CommerceFinanceDocumentBridge::class];
    }

    /**
     * @param Closure(\Flex\Kernel\Events\EventEnvelope): void $outboxWriter
     */
    #[\NoDiscard]
    public function createFinanceDocumentBridge(Closure $outboxWriter): CommerceFinanceDocumentBridge
    {
        return new CommerceFinanceDocumentBridge($outboxWriter);
    }

    public function operationClasses(): array
    {
        return [
            SearchCommerceCatalogQuery::class,
            ResolveProductPriceQuery::class,
            CheckWarehouseStockQuery::class,
            GetQuoteQuery::class,
            ListOrdersQuery::class,
            CreateQuoteFromDealAction::class,
            SyncDealQuoteItemsAction::class,
            SubmitQuoteForApprovalAction::class,
            IssueOrderFromQuoteAction::class,
            ReconcileStockOrderAction::class,
            GenerateInvoicePdfAction::class,
            UpdateCustomerSubscriptionAction::class,
            ReadPublicStoreCatalogQuery::class,
            ReadPublicStoreProductQuery::class,
            QuoteTenantCartAction::class,
            CheckoutTenantCartAction::class,
            ReadPublicOrderReceiptQuery::class,
            StartOrderPaymentAction::class,
            ReadOrderPaymentAttemptQuery::class,
            ApplyPaymentReceiptAction::class,
            ReturnOrderLinesAction::class,
            ReceiveOrderReturnAction::class,
            ListOrderReturnsQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration(
                consumerName: 'commerce.deal_won_auto_issue',
                eventType: 'sales.deal.won.v1',
                handlerClass: AutoIssueOrderOnDealWonAction::class,
                maxBatchSize: 50,
                orderedByAggregate: true,
            ),
        ];
    }

    public function permissions(): array
    {
        return array_map(
            static fn (array $p): PermissionDefinition => new PermissionDefinition(
                key: $p[0],
                domain: 'commerce',
                title: $p[1],
                description: $p[1],
                supportedScopes: PermissionScopes::WORKSPACE,
                requiredAppSlot: 'app:commerce',
            ),
            [
                ['commerce.catalog.view', 'View Commerce catalog and resolve prices'],
                ['commerce.stock.view', 'View warehouse stock availability'],
                ['commerce.stock.manage', 'Create and post warehouse stock documents'],
                ['commerce.stock.writeoff', 'Write off and adjust warehouse stock'],
                ['commerce.stock.reverse', 'Reverse posted warehouse stock documents'],
                ['commerce.quote.view', 'View commercial B2B quotes'],
                ['commerce.quote.create', 'Create commercial B2B quotes from deals'],
                ['commerce.quote.edit', 'Edit and sync B2B quote line items'],
                ['commerce.quote.submit', 'Submit B2B quotes for approval'],
                ['commerce.quote.convert', 'Issue commercial orders from quotes'],
                ['commerce.order.view', 'View commercial orders'],
                ['commerce.order.reconcile', 'Reserve, fulfill, ship and reconcile order stock and returns'],
                ['commerce.payment.initiate', 'Initiate order payment attempts'],
                ['commerce.payment.reconcile', 'Reconcile payment and refund receipts'],
                ['commerce.refund.issue', 'Issue partial or full order refunds'],
                ['commerce.invoice.issue', 'Issue invoices and export Typst PDFs'],
                ['commerce.subscription.manage', 'Manage B2B customer subscriptions'],
            ],
        );
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'commerce.tax.default_regime',
                jsonSchema202012: ['type' => 'string', 'enum' => ['standard', 'usn_5', 'usn_7', 'no_vat']],
                defaultValue: 'standard',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
            new SettingDefinition(
                key: 'commerce.orders.auto_issue_on_deal_won',
                jsonSchema202012: ['type' => 'boolean'],
                defaultValue: true,
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
