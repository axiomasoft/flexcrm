<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure;

use Illuminate\Support\ServiceProvider;

final class AccessControlServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\AccessControl\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        AccessControlBindings::register($this->app);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom($this->app->basePath('routes/api_access.php'));
        $this->loadRoutesFrom($this->app->basePath('routes/wire_access.php'));
    }
}
