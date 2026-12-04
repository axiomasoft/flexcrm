<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure;

use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class OrgStructureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\Modules\Organization\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        OrgStructureBindings::register($this->app);
    }

    public function boot(): void
    {
        foreach (['api-read' => 120, 'api-write' => 60] as $name => $limit) {
            self::registerRateLimiter($name, $limit);
        }
        $this->loadRoutesFrom($this->app->basePath('routes/api_org.php'));
        $this->loadRoutesFrom($this->app->basePath('routes/wire_org.php'));
    }

    private static function registerRateLimiter(string $name, int $limit): void
    {
        if (RateLimiter::limiter($name) !== null) {
            return;
        }
        RateLimiter::for($name, static function (Request $request) use ($limit): Limit {
            $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
            $key = $proof instanceof AccessProof ? $proof->accountId().':'.$proof->principalId() : $request->ip();

            return Limit::perMinute($limit)->by((string) $key);
        });
    }
}
