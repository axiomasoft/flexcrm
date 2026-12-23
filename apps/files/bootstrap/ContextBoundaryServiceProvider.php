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
    }

    public function boot(Kernel $kernel): void
    {
        CellHttpTenantAdmission::installMiddleware($kernel);
        if ($kernel instanceof LaravelKernel) {
            $kernel->prependMiddleware(FilesDriveAdmission::class);
        }

        // Preserve signed raw JSON bytes for Vaulter AI endpoints so FilesDrivePrincipal::can()
        // still matches the admitted request digest after Laravel's global middleware runs.
        $skipAiPayloadMutation = static fn (Request $request): bool => preg_match(
            '#\A/api/v1/docs/[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/ai/(?:sessions|providers)(?:/|\z)#D',
            $request->getPathInfo(),
        ) === 1;
        TrimStrings::skipWhen($skipAiPayloadMutation);
        ConvertEmptyStringsToNull::skipWhen($skipAiPayloadMutation);
    }
}
