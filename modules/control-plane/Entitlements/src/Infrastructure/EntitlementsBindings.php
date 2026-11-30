<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\ControlPlaneSnapshotWireAuthority;
use FlexCrm\Modules\Entitlements\Infrastructure\Snapshot\PolicyEpochPublisher;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmAuthorityVerifier;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerCatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerEntitlementReader;
use FlexCrm\Modules\Entitlements\Presentation\Snapshot\EntitlementsInternalWireController;
use FlexCrm\Modules\Entitlements\Presentation\Snapshot\SnapshotWireAuthority;
use FlexCrm\Modules\GlobalIdentity\Infrastructure\MountedWireKeys;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use RuntimeException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Sponsorship\SponsorshipServiceProvider;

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
        $app->bind(CatalogRepository::class, TarifflerCatalogRepository::class);
        $app->bind(EntitlementReader::class, TarifflerEntitlementReader::class);
        $app->bind(SnapshotWireAuthority::class, ControlPlaneSnapshotWireAuthority::class);
        $app->when(EntitlementsInternalWireController::class)->needs('$spaceId')->giveConfig('tariffler.space_id');
        $app->when(EntitlementsInternalWireController::class)->needs('$nonceStore')->give(
            static fn (Application $c): \Closure => static fn () => $c->make('redis')->connection('central'),
        );
        $app->when(PolicyEpochPublisher::class)->needs('$redis')->give(
            static fn (Application $c): \Closure => static fn () => $c->make('redis')->connection('central'),
        );
        $app->bindIf(WireProtocol::class, static function (): WireProtocol {
            require_once dirname(__DIR__, 3).'/GlobalIdentity/src/Infrastructure/MountedWireKeys.php';

            return new WireProtocol(
                new WireHeaderConfig('FlexCrm', 'control-plane', signatureSuffix: 'Context-Sig'),
                new MountedWireKeys(new FileSecrets((string) config('auth_idp.wire_key_directory', '/run/secrets/control-plane/wire'))),
            );
        });
        $app->singleton(TariffCatalog::class, static function (Application $c): TariffCatalog {
            $json = file_get_contents(dirname($c->basePath(), 2).'/architecture/manifests/tariff-catalog.json');
            if ($json === false) {
                throw new RuntimeException('Unable to read the tariff catalog.');
            }
            $canonical = $c->make(JcsCanonicalizer::class)->canonicalize($json, zeroFloat: true);

            return new TariffCatalog(json_decode($canonical, true, flags: JSON_THROW_ON_ERROR));
        });
    }

    public static function bootWorker(Application $app, Dispatcher $events, callable $afterSchedule): void
    {
        if ($app->make('config')->get('database.connections.central.username') !== 'cp_worker') {
            return;
        }
        $events->listen(Looping::class, static function () use ($app): void {
            static $nextPoll = 0;
            $now = hrtime(true);
            if ($now >= $nextPoll) {
                $nextPoll = $now + 10_000_000_000;
                $app->make(PolicyEpochPublisher::class)->drainPending();
            }
        });
        $afterSchedule(static function (Schedule $schedule) use ($app): void {
            $schedule->call(static fn () => $app->make(PolicyEpochPublisher::class)->drainPending())
                ->name('cp:entitlements:publish-pending')->everyTenSeconds();
        });
    }
}
