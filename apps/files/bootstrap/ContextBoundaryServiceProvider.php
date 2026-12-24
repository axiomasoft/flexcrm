<?php

declare(strict_types=1);

namespace FlexCrm\Files;

use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

final class ContextBoundaryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        FilesHttpTenantResolver::register($this->app);

        // These bindings belong to this kernel. Static skipWhen callbacks would leak into other apps.
        $this->app->bind(TrimStrings::class, static fn () => new class extends TrimStrings
        {
            public function handle($request, \Closure $next)
            {
                return ContextBoundaryServiceProvider::preserveSignedPayload($request)
                    ? $next($request) : parent::handle($request, $next);
            }
        });
        $this->app->bind(ConvertEmptyStringsToNull::class, static fn () => new class extends ConvertEmptyStringsToNull
        {
            public function handle($request, \Closure $next)
            {
                return ContextBoundaryServiceProvider::preserveSignedPayload($request)
                    ? $next($request) : parent::handle($request, $next);
            }
        });
    }

    public function boot(Kernel $kernel): void
    {
        CellHttpTenantAdmission::installMiddleware($kernel);
        if ($kernel instanceof LaravelKernel) {
            $kernel->prependMiddleware(FilesDriveAdmission::class);
        }
    }

    public static function preserveSignedPayload(Request $request): bool
    {
        return $request->isJson()
            && self::isWriteMethod($request->method())
            && self::isAiSessionWrite($request->method(), $request->getPathInfo());
    }

    private static function isWriteMethod(string $method): bool
    {
        return in_array($method, ['POST', 'PATCH'], true);
    }

    private static function isAiSessionWrite(string $method, string $path): bool
    {
        if (!str_contains($path, '/ai/sessions')) {
            return false;
        }

        return FilesDriveAdmission::capability($method, $path) === FilesDrivePrincipal::WRITE;
    }
}
