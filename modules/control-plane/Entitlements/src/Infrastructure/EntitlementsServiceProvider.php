<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure;

use FlexCrm\Modules\Entitlements\Presentation\Snapshot\EntitlementsInternalWireController;
use FlexCrm\Modules\Entitlements\Presentation\Wire\QuotasInternalWireController;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class EntitlementsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Explicitly registered cell modules currently lack Composer PSR-4 mappings.
        spl_autoload_register(self::load(...));
        EntitlementsBindings::register($this->app);
    }

    public function boot(Router $router, Dispatcher $events): void
    {
        if (!$this->app->routesAreCached()) {
            EntitlementsInternalWireController::routes($router);
            QuotasInternalWireController::routes($router);
        }
        EntitlementsBindings::bootWorker(
            $this->app,
            $events,
            fn (callable $callback): mixed => $this->callAfterResolving(Schedule::class, $callback(...)),
        );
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
