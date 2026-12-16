<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexCrm\Modules\Identity\Presentation\Console\DeliverRegistrationsCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\FortifyServiceProvider;
use Laravel\Sanctum\SanctumServiceProvider;

final class GlobalIdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        self::registerAutoloader();
        $this->registerOptionalProviders();
        IdentityAuthBindings::configure($this->app);
        IdentityPortBindings::register($this->app);
    }

    private static function registerAutoloader(): void
    {
        // Cell lockfiles currently omit the module's PSR-4 mapping.
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\Modules\Identity\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
    }

    private function registerOptionalProviders(): void
    {
        if (class_exists(Fortify::class)) {
            Fortify::ignoreRoutes();
        }
        $this->registerIfPresent(FortifyServiceProvider::class);
        $this->registerIfPresent(SanctumServiceProvider::class);
    }

    private function registerIfPresent(string $provider): void
    {
        if (class_exists($provider)) {
            $this->app->register($provider);
        }
    }

    public function boot(): void
    {
        IdentityAuthBindings::boot();
        IdentityRateLimits::register();
        $httpErrors = 'FlexCrm\Modules\Identity\\Presentation\\Http\\IdentityHttpErrors';
        $httpErrors::register($this->app->make(ExceptionHandler::class));
        $this->loadRoutesFrom($this->app->basePath('routes/auth.php'));
        $this->loadRoutesFrom($this->app->basePath('routes/sanctum.php'));
        $this->commands(['FlexCrm\Modules\Identity\\Presentation\\Console\\DeliverPasswordResetsCommand']);
        $this->commands([DeliverRegistrationsCommand::class]);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('identity:deliver-password-resets')->everyMinute();
            $schedule->command('identity:deliver-registrations')->everyMinute();
        });
    }
}
