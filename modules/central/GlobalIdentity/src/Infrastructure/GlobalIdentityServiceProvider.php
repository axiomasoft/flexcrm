<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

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
        // Cell lockfiles currently omit the module's PSR-4 mapping.
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\GlobalIdentity\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        if (class_exists(Fortify::class)) {
            Fortify::ignoreRoutes();
        }
        if (class_exists(FortifyServiceProvider::class)) {
            $this->app->register(FortifyServiceProvider::class);
        }
        if (class_exists(SanctumServiceProvider::class)) {
            $this->app->register(SanctumServiceProvider::class);
        }
        IdentityAuthBindings::configure($this->app);
        IdentityPortBindings::register($this->app);
    }

    public function boot(): void
    {
        IdentityAuthBindings::boot();
        IdentityRateLimits::register();
        $httpErrors = 'FlexCrm\\Modules\\GlobalIdentity\\Presentation\\Http\\IdentityHttpErrors';
        $httpErrors::register($this->app->make(ExceptionHandler::class));
        $this->loadRoutesFrom($this->app->basePath('routes/auth.php'));
        $this->loadRoutesFrom($this->app->basePath('routes/sanctum.php'));
        $this->loadMigrationsFrom(__DIR__.'/Migrations');
        $this->commands(['FlexCrm\\Modules\\GlobalIdentity\\Presentation\\Console\\DeliverPasswordResetsCommand']);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('identity:deliver-password-resets')->everyMinute();
        });
    }
}
