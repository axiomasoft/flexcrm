<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure;

use Flex\Runtime\QueueRegistry;
use FlexCrm\Modules\Billing\Contracts\BillingScopeContext;
use FlexCrm\Modules\Billing\Contracts\RlsContextScope;
use FlexCrm\Modules\Billing\Contracts\SubscriptionSchedule;
use FlexCrm\Modules\Billing\Contracts\UsageRelay;
use FlexCrm\Modules\Billing\Domain\BillingScope;
use FlexCrm\Modules\Billing\Infrastructure\Documents\TypstClosingDocumentRenderer;
use FlexCrm\Modules\Billing\Infrastructure\Documents\VaulterBillingDocumentStoreAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Fiscal\Ffd12CloudKktFiscalDriver;
use FlexCrm\Modules\Billing\Infrastructure\Jobs\RelayBillableFeedJob;
use FlexCrm\Modules\Billing\Infrastructure\Jobs\RunBilliumScheduleCycleJob;
use FlexCrm\Modules\Billing\Infrastructure\Payment\FileSecretsMerchantCredentialsAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Payment\RuPspPaymentDriver;
use FlexCrm\Modules\Billing\Infrastructure\Payment\UtcMicrosProviderAbsenceVerifier;
use FlexCrm\Modules\Billing\Infrastructure\Payment\VaulterCallbackPayloadArchiveAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Schedule\BilliumScheduleAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Tax\RuBillingTaxSnapshotAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Tax\RuDocumentTaxSnapshotAdapter;
use FlexCrm\Modules\Billing\Infrastructure\Usage\BillableFeedRelayAdapter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\Clock\NativeClock;

/**
 * FlexCRM Control Plane billing wiring targeting standalone Rust Billium via `billium/laravel`.
 *
 * Zero dependencies on the archived embedded PHP Billium SDK.
 */
final class SaasBillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $config = $this->app['config'];
        $environment = $config->get('billium.environment', $config->get('saas_billing.environment'));
        if (!in_array($environment, ['test', 'live'], true)) {
            throw new RuntimeException('Billing requires an explicit test or live environment.');
        }
        $config->set('saas_billing.environment', $environment);
        $this->app->bindIf(ClockInterface::class, NativeClock::class);

        $this->app->singleton(BillingScope::class, static function (Application $app): BillingScope {
            $cfg = $app['config']->get('billium', []);
            $saas = $app['config']->get('saas_billing', []);

            return BillingScope::fromConfig([
                'tenant' => $cfg['tenant'] ?? '',
                'installation_ref' => $cfg['installation_ref'] ?? '',
                'seller_ref' => $cfg['seller_ref'] ?? '',
                'environment' => $saas['environment'],
                'actor_ref' => $saas['actor_ref'] ?? 'system:billing',
                'source_authorities' => $saas['source_authorities'] ?? [],
                'intent_owner_namespaces' => $saas['intent_owner_namespaces'] ?? ['saas-billing'],
                'permissions' => $saas['permissions'] ?? [],
            ]);
        });
        $this->app->bind(BillingScopeContext::class, static fn (Application $app): BillingScopeContext => new class ($app->make(BillingScope::class)) implements BillingScopeContext {
            public function __construct(private readonly BillingScope $scope) {}

            public function current(): BillingScope
            {
                return $this->scope;
            }
        });
        $this->app->bind(RlsContextScope::class, static fn (Application $app): RlsContextScope => new BillingRlsScope(
            $app->make(DatabaseManager::class),
            $app->make(BillingScope::class),
        ));

        $this->app->bind(UsageRelay::class, BillableFeedRelayAdapter::class);
        $this->app->bind(SubscriptionSchedule::class, BilliumScheduleAdapter::class);
        $this->app->bind(VaulterBillingDocumentStoreAdapter::class, VaulterBillingDocumentStoreAdapter::fromApplication(...));
        $this->app->bind(TypstClosingDocumentRenderer::class);
        $this->app->bind(RuBillingTaxSnapshotAdapter::class);
        $this->app->bind(RuDocumentTaxSnapshotAdapter::class);
        $this->app->bind(FileSecretsMerchantCredentialsAdapter::class);
        $this->app->bind(UtcMicrosProviderAbsenceVerifier::class);
        $this->app->bind(VaulterCallbackPayloadArchiveAdapter::class);
        $this->app->bind(RuPspPaymentDriver::class);
        $this->app->bind(Ffd12CloudKktFiscalDriver::class);
    }

    public function boot(QueueRegistry $queues): void
    {
        RelayBillableFeedJob::register($queues, $this->app);
        RunBilliumScheduleCycleJob::register($queues, $this->app);
    }
}
