<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure;

use Closure;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\Wire\MountedWireKeys;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Entitlements\Application\Actions\AssignVerticalSlotAction;
use FlexCrm\Modules\Entitlements\Application\Actions\ExportSnapshotAction;
use FlexCrm\Modules\Entitlements\Application\Actions\SyncSnapshotAction;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Application\Ports\AccountOverrideRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\CanonicalizerPort;
use FlexCrm\Modules\Entitlements\Application\Ports\CapacityQuotaRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\CatalogRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\EntitlementEvaluationPort;
use FlexCrm\Modules\Entitlements\Application\Ports\FiniteGrantPort;
use FlexCrm\Modules\Entitlements\Application\Ports\PolicyEpochPublisherPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SeatQuotaRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotFailurePort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotPolicyPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotSignerPort;
use FlexCrm\Modules\Entitlements\Application\Ports\SnapshotWireAuthorityPort;
use FlexCrm\Modules\Entitlements\Application\Ports\StorageGaugeRepositoryPort;
use FlexCrm\Modules\Entitlements\Application\Ports\VerticalSlotRepositoryPort;
use FlexCrm\Modules\Entitlements\Contracts\AccountEntitlementSeeder;
use FlexCrm\Modules\Entitlements\Contracts\BillableWindowClosurePort;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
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
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmAuthorityVerifier;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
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
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Throwable;

final class EntitlementsBindings
{
    public static function register(Application $app): void
    {
        $app->register(PluginsServiceProvider::class);
        $app->register(TarifflerServiceProvider::class);
        $app->register(QuotasServiceProvider::class);
        $app->register(SponsorshipServiceProvider::class);

        $app->scoped(AuthorityContext::class);
        $app->bind(AuthorityVerifier::class, FlexCrmAuthorityVerifier::class);
        $app->singleton(BillingRouteSupport::class, FlexCrmBillingRouteSupport::class);
        $app->singleton(DeliveryEvidence::class, FlexCrmDeliveryEvidence::class);

        self::bindPorts($app);
        self::bindContextual($app);
        self::bindWireAndCatalog($app);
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
        $app->bind(CatalogRepositoryPort::class, TarifflerCatalogRepository::class);
        $app->bind(EntitlementEvaluationPort::class, TarifflerEntitlementReader::class);
        $app->bind(EntitlementReader::class, TarifflerEntitlementReader::class);
        $app->bind(AccountEntitlementSeeder::class, TarifflerAccountEntitlementSeeder::class);
        $app->bind(BillableWindowClosurePort::class, Ed25519WindowClosureSigner::class);
        $app->singleton(CanonicalizerPort::class, JcsCanonicalizerAdapter::class);
        $app->singleton(SnapshotFailurePort::class, WireSnapshotFailureAdapter::class);
        $app->bind(SnapshotRepositoryPort::class, PostgresSnapshotRepository::class);
        $app->bind(SnapshotPolicyPort::class, TarifflerSnapshotPolicy::class);
        $app->bind(SnapshotSignerPort::class, Ed25519SnapshotSignerAdapter::class);
        $app->bind(PolicyEpochPublisherPort::class, static fn (Application $c): PolicyEpochPublisherPort => $c->make(PolicyEpochPublisher::class));
        $app->bind(SnapshotWireAuthorityPort::class, ControlPlaneSnapshotWireAuthority::class);
        $app->bind(VerticalSlotRepositoryPort::class, VerticalSlotChangeService::class);
        $app->bind(AccountOverrideRepositoryPort::class, TarifflerAccountOverrideRepository::class);
        $app->bind(SeatQuotaRepositoryPort::class, TarifflerSeatQuotaRepository::class);
        $app->bind(CapacityQuotaRepositoryPort::class, TarifflerCapacityQuotaRepository::class);
        $app->bind(StorageGaugeRepositoryPort::class, TarifflerStorageGaugeRepository::class);
        $app->bind(FiniteGrantPort::class, TarifflerFiniteGrantCoordinator::class);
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

    private static function bindWireAndCatalog(Application $app): void
    {
        $app->bindIf(WireProtocol::class, static fn (): WireProtocol => new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'central', signatureSuffix: 'Context-Sig'),
            new MountedWireKeys(new FileSecrets((string) config('auth_idp.wire_key_directory', '/run/secrets/central/wire'))),
        ));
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
