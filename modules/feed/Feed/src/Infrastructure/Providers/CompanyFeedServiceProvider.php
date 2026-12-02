<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Providers;

use FlexCrm\Modules\Feed\Infrastructure\SocKit\{SocKitActionAuthorizer, TariffGatedActionAuthorizer};
use Illuminate\Support\ServiceProvider;
use SocKit\Audience\Contracts\ActionAuthorizer;

final class CompanyFeedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SocKitActionAuthorizer::class);
        $this->app->bind(ActionAuthorizer::class, TariffGatedActionAuthorizer::class);
        $this->app->make('config')->set('sockit.resolvers.authorizer', TariffGatedActionAuthorizer::class);
    }
}
