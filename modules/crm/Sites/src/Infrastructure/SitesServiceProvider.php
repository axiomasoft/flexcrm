<?php
declare(strict_types=1);
namespace FlexCrm\Modules\Sites\Infrastructure;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Sites\Application\Actions\{CreateSiteAction,SavePageRevisionAction};
use FlexCrm\Modules\Sites\Application\Queries\{ListSitePagesQuery,ListSitesQuery,PreviewPageRevisionQuery};
use FlexCrm\Modules\Sites\Infrastructure\Repositories\{SavePageRevisionRepository,SiteDraftRepository};
use FlexCrm\Modules\Sites\Presentation\Http\SitesRoutes;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
final class SitesServiceProvider extends ServiceProvider
{
 public function register(): void
 {
  $db=fn()=> $this->app->make(DatabaseManager::class)->connection('tenant');
  $this->app->singleton(SavePageRevisionRepository::class,fn()=>new SavePageRevisionRepository($db));
  foreach([CreateSiteAction::class,ListSitesQuery::class,ListSitePagesQuery::class,PreviewPageRevisionQuery::class,SiteDraftRepository::class] as $class) $this->app->singleton($class,fn()=>$this->app->makeWith($class,['db'=>$db()]));
 }
 public function boot(TenantSqlGuard $guard): void
 { foreach(['sites','pages','page_versions'] as $table) $guard->register('tenant','sites',$table,'company_id'); if(!$this->app->routesAreCached()) SitesRoutes::register(); }
}
