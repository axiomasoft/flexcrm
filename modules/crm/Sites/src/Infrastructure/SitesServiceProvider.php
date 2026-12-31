<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sites\Infrastructure;

use FlexCMS\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Sites\Application\Actions\CreateSiteAction;
use FlexCrm\Modules\Sites\Application\Actions\SavePageRevisionAction;
use FlexCrm\Modules\Sites\Application\Ports\PublicSitePublisherPort;
use FlexCrm\Modules\Sites\Application\Queries\ListSitePagesQuery;
use FlexCrm\Modules\Sites\Application\Queries\ListSitesQuery;
use FlexCrm\Modules\Sites\Application\Queries\PreviewPageRevisionQuery;
use FlexCrm\Modules\Sites\Infrastructure\Publishing\NullPublicSitePublisher;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SavePageRevisionRepository;
use FlexCrm\Modules\Sites\Infrastructure\Repositories\SiteDraftRepository;
use FlexCrm\Modules\Sites\Presentation\Http\SitesRoutes;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class SitesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(
            SavePageRevisionRepository::class,
            static fn (Application $app): SavePageRevisionRepository => new SavePageRevisionRepository(
                static fn (): ConnectionInterface => $app->make(DatabaseManager::class)->connection('tenant'),
            ),
        );

        foreach ([
            CreateSiteAction::class,
            ListSitesQuery::class,
            ListSitePagesQuery::class,
            PreviewPageRevisionQuery::class,
            SiteDraftRepository::class,
        ] as $class) {
            $this->app->scoped(
                $class,
                static fn (Application $app): object => $app->makeWith($class, [
                    'db' => $app->make(DatabaseManager::class)->connection('tenant'),
                ]),
            );
        }

        $this->app->scoped(SavePageRevisionAction::class);
        $this->app->bindIf(PublicSitePublisherPort::class, NullPublicSitePublisher::class);
    }

    public function boot(TenantSqlGuard $guard): void
    {
        foreach (['sites', 'pages', 'page_versions'] as $table) {
            $guard->register('tenant', 'sites', $table, 'company_id');
        }
        if (!$this->app->routesAreCached()) {
            SitesRoutes::register();
        }
    }
}
