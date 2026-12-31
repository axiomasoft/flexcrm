<?php

declare(strict_types=1);

namespace FlexCrm\Box\BridgeSitesFlexCms;

use FlexCrm\Box\ControlPlane\BoxLocalOperationExecutor;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use Illuminate\Support\ServiceProvider;

final class BridgeSitesFlexCmsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FlexCmsSiteAdapter::class, static fn ($app): FlexCmsSiteAdapter => new FlexCmsSiteAdapter(
            executor: $app->bound(BoxLocalOperationExecutor::class)
                ? $app->make(BoxLocalOperationExecutor::class)
                : null,
        ));
        $this->app->alias(FlexCmsSiteAdapter::class, PublicSitePublisherPort::class);
    }
}
