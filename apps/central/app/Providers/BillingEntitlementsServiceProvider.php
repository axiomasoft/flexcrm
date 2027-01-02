<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use Closure;
use DateTimeImmutable;
use Flex\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftAction;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutOrderRepository;
use FlexCrm\Modules\Billing\Application\Contracts\CheckoutPaymentProvider;
use FlexCrm\Modules\Billing\Application\Services\CheckoutOrders;
use FlexCrm\Modules\Billing\Application\Services\HamiltonTariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Services\PublishedTariffQuotes;
use FlexCrm\Modules\Billing\Application\Services\StorefrontPricing;
use FlexCrm\Modules\Billing\Infrastructure\Payment\UnconfiguredCheckoutProvider;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgCheckoutOrders;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgPricingQuoteRepository;
use FlexCrm\Modules\Billing\Infrastructure\Schedule\TarifflerDunningSyncBridge;
use FlexCrm\Modules\Billing\Infrastructure\Persistence\PgInvoiceRepository;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Persistence\PgCatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\AccountOverrideService;
use Illuminate\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\ServiceProvider;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;

final class BillingEntitlementsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom($this->app->basePath('routes/storefront.php'));
    }

    public function register(): void
    {
        $connection = static fn (Application $app): Closure => static fn (): ConnectionInterface =>
            $app['db']->connection('control_plane');

        $this->app->bindIf(CatalogRepository::class, static fn (Application $app) =>
            new PgCatalogRepository($connection($app)));
        $catalogPath = $this->app->basePath('../../architecture/catalogs/tariff-catalog.v2.json');
        $this->app->bind(StorefrontPricing::class, static fn (Application $app) => new StorefrontPricing(
            null, $catalogPath, paymentEnabled: $app->make(CheckoutPaymentProvider::class)->isConfigured(),
        ));
        $this->app->when(CheckoutOrders::class)->needs(StorefrontPricing::class)
            ->give(static fn (Application $app) => new StorefrontPricing(
                $app->make(CatalogRepository::class), $catalogPath, paymentEnabled: $app->make(CheckoutPaymentProvider::class)->isConfigured(),
            ));
        $this->app->when(CheckoutOrders::class)->needs('$environment')
            ->give(static fn (Application $app) => $app['config']->get('saas_billing.environment'));
        $this->app->bind(CheckoutOrderRepository::class, PgCheckoutOrders::class);
        $this->app->bindIf(CheckoutPaymentProvider::class, UnconfiguredCheckoutProvider::class);
        $this->app->bind(PublishedTariffQuotes::class, static fn (Application $app) => new PublishedTariffQuotes(
            new HamiltonTariffPriceCalculator(quotes: new PgPricingQuoteRepository(
                $connection($app),
                $app->make(StateMachineSqlGuard::class),
            )),
            $app->make(CatalogRepository::class),
        ));
        $this->app->bind(CreateAmendmentDraftAction::class, static fn (Application $app) => new CreateAmendmentDraftAction(
            $app->make(PublishedTariffQuotes::class),
            new PgInvoiceRepository($connection($app), $app->make(StateMachineSqlGuard::class)),
            environment: $app['config']->get('saas_billing.environment'),
        ));

        $this->app->when(TarifflerDunningSyncBridge::class)->needs(Closure::class)
            ->give(static function ($app): Closure {
                $overrides = $app->make(AccountOverrideService::class);

                return static function (
                    string $account, string $key, string $feature, string $state, DateTimeImmutable $from,
                    int $revision, string $operation, AdminProof $proof, Ref $evidence,
                ) use ($overrides): ?string {
                    if ($state === 'active') {
                        return $overrides->revoke(
                            $account, $key, $from, null, $revision, $operation, $proof, 'dunning_cleared', $evidence,
                        )->resultRef;
                    }

                    return $overrides->set(
                        $account, $key, $feature, OverrideAction::LocalBlock, $from, null,
                        $revision, $operation, $proof, $proof->actor, $evidence,
                    )->resultRef;
                };
            });
    }
}
