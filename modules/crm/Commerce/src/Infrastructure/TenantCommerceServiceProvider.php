<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure;

use Commerz\B2b\B2bServiceProvider;
use Commerz\B2b\Quotes\Contracts\OrderPlacementPort;
use Commerz\Catalog\CatalogServiceProvider;
use Commerz\CommerzServiceProvider;
use Commerz\Inventory\InventoryServiceProvider;
use Commerz\Panels\Contracts\PanelPermissions;
use Commerz\Ports\Assets\Contracts\AssetResolverPort;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Stock\Contracts\{StockAvailability, StockReservations, StockReturns};
use Commerz\Ports\Stock\Internal\UnlimitedStock;
use Commerz\Pricing\PricingServiceProvider;
use Commerz\Promotions\PromotionsServiceProvider;
use Commerz\Sales\SalesServiceProvider;
use Commerz\Shipping\ShippingServiceProvider;
use Commerz\StoredValue\StoredValueServiceProvider;
use Commerz\Subscriptions\SubscriptionsServiceProvider;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Commerce\Contracts\FxSnapshotStore;
use FlexCrm\Modules\Commerce\Contracts\QuoteDealSync;
use FlexCrm\Modules\Commerce\Contracts\CommerceGateway;
use FlexCrm\Modules\Commerce\Domain\StockModePolicy;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\CheckoutSnapshotCipher;
use FlexCrm\Modules\Commerce\Infrastructure\Checkout\QuoteReceiptCodec;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\SimulatedPaymentGateway;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\CheckoutOrderWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Queue\OrderPaymentWorker;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ApplyPaymentReceiptRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CheckoutTenantCartRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CommerzOrderRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\CrmQuoteDealSyncRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\OrderFxSnapshotRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\ReturnOrderLinesRepository;
use FlexCrm\Modules\Commerce\Infrastructure\Repositories\TenantStoreRepository;
use FlexCrm\Modules\Commerce\Presentation\Wire\ApplyPaymentReceiptWireHandler;
use Illuminate\Support\ServiceProvider;
use LogicException;

final class TenantCommerceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $config = $this->app->make('config');
        $host = $this->validateHostConfig($config);
        $stock = StockModePolicy::validate($host['stock_mode'] ?? null);
        $config->set('tenant_commerce', $host);
        $config->set('commerz', [
            'schema_scope' => 'tenant', 'connection' => 'tenant', 'stock' => $stock->value, 'customers' => CrmCustomerDirectoryAdapter::class,
        ]);

        $this->registerProviders();
        $this->registerBindings();
    }

    /** @return array<string, mixed> */
    private function validateHostConfig(mixed $config): array
    {
        $host = $config->get('tenant_commerce') ?? $config->get('commerz');
        $this->assertExpectedKeys($host);
        if ($config->get('packman.schema.auto_load_migrations') !== false) {
            throw new LogicException('Invalid tenant Commerz configuration.');
        }

        return $host;
    }

    /** @param array<string, mixed>|null $host */
    private function assertExpectedKeys(?array $host): void
    {
        $expected = ['schema' => 'commerce', 'schema_scope' => 'tenant', 'math' => 'brick', 'connection' => 'tenant'];
        foreach ($expected as $key => $value) {
            $this->assertKeyValue($host, $key, $value);
        }
    }

    /** @param array<string, mixed>|null $host */
    private function assertKeyValue(?array $host, string $key, string $value): void
    {
        if (($host[$key] ?? null) !== $value) {
            throw new LogicException('Invalid tenant Commerz configuration.');
        }
    }

    private function registerProviders(): void
    {
        foreach ([CommerzServiceProvider::class, CatalogServiceProvider::class, PricingServiceProvider::class,
            InventoryServiceProvider::class, ShippingServiceProvider::class, PromotionsServiceProvider::class,
            StoredValueServiceProvider::class, SalesServiceProvider::class, B2bServiceProvider::class,
            SubscriptionsServiceProvider::class] as $provider) {
            $this->app->register($provider);
        }
    }

    private function registerBindings(): void
    {
        $this->app->bind(CommerceGateway::class, TenantStoreRepository::class);
        $this->app->bind(FxSnapshotStore::class, OrderFxSnapshotRepository::class);
        $this->app->bind(QuoteDealSync::class, CrmQuoteDealSyncRepository::class);
        $this->app->when(CrmQuoteDealSyncRepository::class)->needs('$quoteSnapshotClass')->giveConfig('tenant_commerce.crm_quote_snapshot');
        $this->app->bind(AssetResolverPort::class, CommerzAssetResolverAdapter::class);
        $this->app->bind(CustomerDirectory::class, CrmCustomerDirectoryAdapter::class);
        $this->app->bind(PanelPermissions::class, AzGuardPanelPermissionsAdapter::class);
        $this->app->bind(OrderPlacementPort::class, CommerzOrderRepository::class);
        $this->app->singleton(QuoteReceiptCodec::class);
        $this->app->singleton(CheckoutSnapshotCipher::class);
        $this->app->scoped(CheckoutTenantCartRepository::class);
        $this->app->scoped(CheckoutOrderWorker::class);
        $this->app->singleton(SimulatedPaymentGateway::class);
        $this->app->scoped(ApplyPaymentReceiptRepository::class);
        $this->app->scoped(ReturnOrderLinesRepository::class);
        $this->app->scoped(OrderPaymentWorker::class);
        $this->app->scoped(ApplyPaymentReceiptWireHandler::class);
    }

    public function boot(TenantSqlGuard $guard): void
    {
        $this->bindUnlimitedStock();
        foreach (['tcom_company_stores', 'tcom_deal_quote_links', 'tcom_order_fx_snapshots'] as $table) {
            $guard->register('tenant', 'commerce', $table, 'company_id');
        }
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Routes/api.php');
    }

    private function bindUnlimitedStock(): void
    {
        if ($this->app->make('config')->get('tenant_commerce.stock_mode') !== StockModePolicy::Unlimited->value) {
            return;
        }
        foreach ([StockAvailability::class, StockReservations::class, StockReturns::class] as $port) {
            $this->app->bind($port, UnlimitedStock::class);
        }
    }
}
