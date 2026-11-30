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
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use RuntimeException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Sponsorship\SponsorshipServiceProvider;

final class EntitlementsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Explicitly registered cell modules currently lack Composer PSR-4 mappings.
        spl_autoload_register(self::load(...));

        $this->app->register(PluginsServiceProvider::class);
        $this->app->register(TarifflerServiceProvider::class);
        $this->app->register(QuotasServiceProvider::class);
        $this->app->register(SponsorshipServiceProvider::class);

        $this->app->scoped(AuthorityContext::class);
        $this->app->bind(AuthorityVerifier::class, FlexCrmAuthorityVerifier::class);
        $this->app->singleton(BillingRouteSupport::class, FlexCrmBillingRouteSupport::class);
        $this->app->singleton(DeliveryEvidence::class, FlexCrmDeliveryEvidence::class);
        $this->app->bind(CatalogRepository::class, TarifflerCatalogRepository::class);
        $this->app->bind(EntitlementReader::class, TarifflerEntitlementReader::class);
        $this->app->bind(SnapshotWireAuthority::class, ControlPlaneSnapshotWireAuthority::class);
        $this->app->when(EntitlementsInternalWireController::class)->needs('$spaceId')->giveConfig('tariffler.space_id');
        $this->app->when(EntitlementsInternalWireController::class)->needs('$nonceStore')->give(
            static fn (Application $app): \Closure => static fn () => $app->make('redis')->connection('central'),
        );
        $this->app->when(PolicyEpochPublisher::class)->needs('$redis')->give(
            static fn (Application $app): \Closure => static fn () => $app->make('redis')->connection('central'),
        );
        $this->app->bindIf(WireProtocol::class, static function (): WireProtocol {
            require_once dirname(__DIR__, 3).'/GlobalIdentity/src/Infrastructure/MountedWireKeys.php';

            return new WireProtocol(
                new WireHeaderConfig('FlexCrm', 'control-plane', signatureSuffix: 'Context-Sig'),
                new MountedWireKeys(new FileSecrets((string) config('auth_idp.wire_key_directory', '/run/secrets/control-plane/wire'))),
            );
        });

        $this->app->singleton(TariffCatalog::class, static function (Application $app): TariffCatalog {
            $json = file_get_contents(dirname($app->basePath(), 2).'/architecture/manifests/tariff-catalog.json');
            if ($json === false) {
                throw new RuntimeException('Unable to read the tariff catalog.');
            }
            $canonical = $app->make(JcsCanonicalizer::class)->canonicalize($json, zeroFloat: true);

            return new TariffCatalog(json_decode($canonical, true, flags: JSON_THROW_ON_ERROR));
        });
    }

    public function boot(Router $router, Dispatcher $events): void
    {
        if (!$this->app->routesAreCached()) {
            EntitlementsInternalWireController::routes($router);
        }
        if ($this->app->make('config')->get('database.connections.central.username') === 'cp_worker') {
            $events->listen(Looping::class, function (): void {
                static $nextPoll = 0;
                $now = hrtime(true);
                if ($now >= $nextPoll) {
                    $nextPoll = $now + 10_000_000_000;
                    $this->app->make(PolicyEpochPublisher::class)->drainPending();
                }
            });
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->call(fn () => $this->app->make(PolicyEpochPublisher::class)->drainPending())
                    ->name('cp:entitlements:publish-pending')->everyTenSeconds();
            });
        }
    }

    private static function load(string $class): void
    {
        $prefix = 'FlexCrm\\Modules\\Entitlements\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }
}
