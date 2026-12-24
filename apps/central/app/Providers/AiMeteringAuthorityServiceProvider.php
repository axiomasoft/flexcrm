<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use FlexCrm\Modules\AiMetering\Application\Ports\TarifflerAuthority;
use Illuminate\Support\ServiceProvider;

// Central composes the metering port with the existing account entitlement authority.
final class AiMeteringAuthorityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TarifflerAuthority::class, TarifflerMeteringAuthority::class);
    }
}
