<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Projects\Infrastructure\Repositories\ProjectWorkspaceRepository;
use FlexCrm\Modules\Projects\Infrastructure\Wire\ProjectsWireAdmission;
use FlexCrm\Modules\Projects\Presentation\Wire\ReadProjectWriteScopeHandler;
use FlexCrm\Modules\Tasks\Application\Actions\ProjectProjectionAction;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ProjectProjectionAction::WRITE_GUARD, static fn () => ProjectWorkspaceRepository::assertTaskWrite(...));
        $this->app->singleton(ProjectsWireAdmission::CLIENT, static function (Application $app) {
            $origins = [];
            foreach (['files', 'messenger', 'feed'] as $cell) {
                $origin = getenv('FLEXCRM_'.strtoupper($cell).'_WIRE_ORIGIN') ?: $app['config']->get('verticals.'.$cell.'_wire_origin', '');
                if (is_string($origin) && str_starts_with($origin, 'https://')) {
                    $origins[$cell] = $origin;
                }
            }

            return new WireClient($app->make(WireProtocol::class), new CurlWireTransport($origins, curl_init(...), curl_exec(...)),
                $app->make(DatabaseManager::class)->getConnections(...));
        });
        $this->app->when(ProjectsWireAdmission::class)->needs(WireClient::class)->give(
            static fn (Application $app) => $app->make(ProjectsWireAdmission::CLIENT),
        );
    }

    public function boot(Router $router, TenantSqlGuard $guard): void
    {
        foreach (['tenant', 'tenant_queue'] as $connection) {
            foreach (['projects', 'project_members', 'outbox_events'] as $table) {
                $guard->register($connection, 'projects', $table, 'company_id');
            }
        }
        ProjectsEndpointCatalog::register($router, $this->app);
        if (!$this->app->routesAreCached()) {
            $router->post(ProjectsWireAdmission::PATH, ReadProjectWriteScopeHandler::class);
        }
    }
}
