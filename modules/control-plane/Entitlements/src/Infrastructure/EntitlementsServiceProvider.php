<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\AuthorityContext;
use FlexCrm\Modules\Entitlements\Contracts\CatalogRepository;
use FlexCrm\Modules\Entitlements\Contracts\EntitlementReader;
use FlexCrm\Modules\Entitlements\Domain\TariffCatalog;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmAuthorityVerifier;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmBillingRouteSupport;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\FlexCrmDeliveryEvidence;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerCatalogRepository;
use FlexCrm\Modules\Entitlements\Infrastructure\Tariffler\TarifflerEntitlementReader;
use Illuminate\Foundation\Application;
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

        $this->app->singleton(TariffCatalog::class, static function (Application $app): TariffCatalog {
            $json = file_get_contents(dirname($app->basePath(), 2).'/architecture/manifests/tariff-catalog.json');
            if ($json === false) {
                throw new RuntimeException('Unable to read the tariff catalog.');
            }
            $canonical = $app->make(JcsCanonicalizer::class)->canonicalize($json, zeroFloat: true);

            return new TariffCatalog(json_decode($canonical, true, flags: JSON_THROW_ON_ERROR));
        });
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
