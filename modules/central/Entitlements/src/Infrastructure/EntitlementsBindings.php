<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure;

use Closure;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\Actions\AssignVerticalSlotAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ExportSnapshotAction;
use FlexCrm\Modules\Entitlements\Application\Actions\SyncSnapshotAction;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\Ports\AccountOverrideRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\JsonCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\Ports\CapacityQuotaRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\CatalogRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\EntitlementEvaluator;
use FlexCrm\Modules\Entitlements\Application\Ports\FiniteGrantStore;
use FlexCrm\Modules\Entitlements\Application\Ports\PolicyEpochPublisher as PolicyEpochPublisherApi;
use FlexCrm\Modules\Entitlements\Application\Ports\SeatQuotaRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailureRecorder;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotPolicy;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotSigner;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotWireAuthority;
use FlexCrm\Modules\Entitlements\Application\Ports\StorageGaugeRepository;
use FlexCrm\Modules\Entitlements\Application\Ports\VerticalSlotRepository;
use FlexCrm\Modules\Entitlements\Contracts\AccountEntitlementSeeder;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosure;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\FlexCrmUsageTransitionGuard;
use FlexCrm\Modules\Entitlements\Infrastructure\Quotas\TarifflerFiniteGrantCoordinator;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\PostgresSnapshotRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\TarifflerAccountOverrideRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\TarifflerCapacityQuotaRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\TarifflerSeatQuotaRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\TarifflerStorageGaugeRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\ControlPlaneSnapshotWireAuthority;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\Ed25519SnapshotSignerAdapter;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\PolicyEpochPublisher;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\TarifflerSnapshotPolicy;
use FlexCrm\Modules\Entitlements\Infrastructure\Repositories\VerticalSlotChangeService;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmFeedScopeAuthorizer;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmTarifflerAuthorityVerifier;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerAccountEntitlementSeeder;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerCatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerEntitlementReader;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\EntitlementsWireEndpoint;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\JcsCanonicalizerAdapter;
use FlexCrm\Modules\Entitlements\Infrastructure\Wire\WireSnapshotFailureAdapter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use InvalidArgumentException;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\FeedScopeAuthorizer;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Throwable;

final class EntitlementsBindings
{
    public static function register(Application $app): void
    {
        $app->register(PluginsServiceProvider::class);
        $app->register(TarifflerServiceProvider::class);
        $app->singleton(UsageTransitionGuard::class, FlexCrmUsageTransitionGuard::class);
        $app->register(QuotasServiceProvider::class);
        $app->register(SponsorshipServiceProvider::class);

        $app->scoped(AuthorityContext::class);
        $app->bind(AuthorityVerifier::class, FlexCrmTarifflerAuthorityVerifier::class);
        $app->singleton(BillingRouteSupport::class, FlexCrmBillingRouteSupport::class);
        $app->singleton(DeliveryEvidence::class, FlexCrmDeliveryEvidence::class);
        $app->singleton(FeedScopeAuthorizer::class, FlexCrmFeedScopeAuthorizer::class);
        $app->singleton(BillableFeedV2::class, static function (Application $c): DatabaseBillableFeed {
            $ackMode = $c->make('config')->get('tariffler.billable_feed_ack', 'v2');
            if ($ackMode !== 'v2' && $ackMode !== 'legacy') {
                throw new InvalidArgumentException('Unsupported BillableFeed acknowledgement mode.');
            }

            return new DatabaseBillableFeed(
                $c->make(StreamStore::class),
                $c->make(FeedScopeAuthorizer::class),
                $ackMode === 'legacy' ? $c->make(DeliveryEvidence::class) : null,
            );
        });
        $app->singleton(BillableFeed::class, static function (Application $c): BillableFeed {
            $feed = $c->make(BillableFeedV2::class);
            if (!$feed instanceof BillableFeed) {
                throw new InvalidArgumentException('BillableFeedV2 binding must implement BillableFeed.');
            }

            return $feed;
        });

        self::bindPorts($app);
        self::bindContextual($app);
        self::bindCatalog($app);
    }

    public static function bootWorker(Application $app, Dispatcher $events, callable $afterSchedule): void
    {
        if ($app->make('config')->get('database.connections.central.username') !== 'cp_worker') {
            return;
        }
        $drain = static function () use ($app): void {
            try {
                $app->make(PolicyEpochPublisher::class)->drainPending();
            } catch (Throwable $failure) {
                try {
                    $app->make(LoggerInterface::class)->error('Entitlement outbox worker drain failed', [
                        'exception' => $failure,
                    ]);
                } catch (Throwable) {
                    // Never allow logger errors to crash the queue worker loop.
                }
            }
        };
        $events->listen(Looping::class, static function () use ($drain): void {
            static $nextPoll = 0;
            $now = hrtime(true);
            if ($now >= $nextPoll) {
                $nextPoll = $now + 10_000_000_000;
                $drain();
            }
        });
        $afterSchedule(static function (Schedule $schedule) use ($drain): void {
            $schedule->call($drain)->name('cp:entitlements:publish-pending')->everyTenSeconds();
        });
    }

    private static function bindPorts(Application $app): void
    {
        $app->bind(CatalogRepository::class, TarifflerCatalogRepository::class);
        $app->bind(EntitlementEvaluator::class, TarifflerEntitlementReader::class);
        $app->bind(EntitlementReader::class, TarifflerEntitlementReader::class);
        $app->bind(AccountEntitlementSeeder::class, TarifflerAccountEntitlementSeeder::class);
        $app->bind(BillableWindowClosure::class, Ed25519WindowClosureSigner::class);
        $app->singleton(JsonCanonicalizer::class, JcsCanonicalizerAdapter::class);
        $app->singleton(SnapshotFailureRecorder::class, WireSnapshotFailureAdapter::class);
        $app->bind(SnapshotRepository::class, PostgresSnapshotRepository::class);
        $app->bind(SnapshotPolicy::class, TarifflerSnapshotPolicy::class);
        $app->bind(SnapshotSigner::class, Ed25519SnapshotSignerAdapter::class);
        $app->bind(PolicyEpochPublisherApi::class, static fn (Application $c): PolicyEpochPublisherApi => $c->make(PolicyEpochPublisher::class));
        $app->bind(SnapshotWireAuthority::class, ControlPlaneSnapshotWireAuthority::class);
        $app->bind(VerticalSlotRepository::class, VerticalSlotChangeService::class);
        $app->bind(AccountOverrideRepository::class, TarifflerAccountOverrideRepository::class);
        $app->bind(SeatQuotaRepository::class, TarifflerSeatQuotaRepository::class);
        $app->bind(CapacityQuotaRepository::class, TarifflerCapacityQuotaRepository::class);
        $app->bind(StorageGaugeRepository::class, TarifflerStorageGaugeRepository::class);
        $app->bind(FiniteGrantStore::class, TarifflerFiniteGrantCoordinator::class);
    }

    private static function bindContextual(Application $app): void
    {
        $spaceTargets = [
            ExportSnapshotAction::class,
            SyncSnapshotAction::class,
            AssignVerticalSlotAction::class,
            TarifflerAccountOverrideRepository::class,
            TarifflerAccountEntitlementSeeder::class,
            PolicyEpochPublisher::class,
        ];
        foreach ($spaceTargets as $target) {
            $app->when($target)->needs('$spaceId')->giveConfig('tariffler.space_id');
        }
        $redisClosure = static fn (Application $c): Closure => static fn () => $c->make('redis')->connection('central');
        $app->when(EntitlementsWireEndpoint::class)->needs('$nonceStore')->give($redisClosure);
        $app->when(PolicyEpochPublisher::class)->needs('$redis')->give($redisClosure);
    }

    private static function bindCatalog(Application $app): void
    {
        $app->singleton(TariffCatalog::class, static function (Application $c): TariffCatalog {
            $json = file_get_contents(dirname($c->basePath(), 2).'/architecture/manifests/tariff-catalog.json');
            if ($json === false) {
                throw new RuntimeException('Unable to read the tariff catalog.');
            }
            $canonical = $c->make(JcsCanonicalizer::class)->canonicalize($json, zeroFloat: true);

            return new TariffCatalog(json_decode($canonical, true, flags: JSON_THROW_ON_ERROR));
        });
    }
}
