<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Projects\Application\Actions\ProjectWorkspaceAction;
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
        $this->app->when(ProjectWorkspaceAction::class)->needs('$inlineDelivery')->give(
            fn (): bool => $this->isInlineDeliveryEnabled(),
        );
        $this->app->bind(ProjectProjectionAction::WRITE_GUARD, static fn () => ProjectWorkspaceRepository::assertTaskWrite(...));
        $this->app->singleton(ProjectsWireAdmission::CLIENT, self::buildWireClient(...));
        $this->app->when(ProjectsWireAdmission::class)->needs(WireClient::class)->give(
            static fn (Application $app) => $app->make(ProjectsWireAdmission::CLIENT),
        );
    }

    private function isInlineDeliveryEnabled(): bool
    {
        return $this->app->environment('local') && getenv('FLEXCRM_PROJECTS_INLINE_DELIVERY') === '1';
    }

    private static function buildWireClient(Application $app): WireClient
    {
        return new WireClient($app->make(WireProtocol::class), new CurlWireTransport(self::wireOrigins($app), curl_init(...), curl_exec(...)),
            $app->make(DatabaseManager::class)->getConnections(...));
    }

    /** @return array<string, string> */
    private static function wireOrigins(Application $app): array
    {
        $origins = [];
        foreach (['files', 'messenger', 'feed'] as $cell) {
            $origin = self::cellOrigin($app, $cell);
            if ($origin !== null) {
                $origins[$cell] = $origin;
            }
        }

        return $origins;
    }

    private static function cellOrigin(Application $app, string $cell): ?string
    {
        $origin = getenv('FLEXCRM_'.strtoupper($cell).'_WIRE_ORIGIN');
        if (!is_string($origin) || $origin === '') {
            $origin = $app['config']->get('verticals.'.$cell.'_wire_origin', '');
        }

        return self::httpsOrigin($origin);
    }

    private static function httpsOrigin(mixed $origin): ?string
    {
        return is_string($origin) && str_starts_with($origin, 'https://') ? $origin : null;
    }

    public function boot(Router $router, TenantSqlGuard $guard): void
    {
        $this->registerSqlGuards($guard);
        ProjectsEndpointCatalog::register($router, $this->app);
        $this->registerWireRoute($router);
    }

    private function registerSqlGuards(TenantSqlGuard $guard): void
    {
        foreach (['tenant', 'tenant_queue'] as $connection) {
            foreach (['projects', 'project_members', 'outbox_events'] as $table) {
                $guard->register($connection, 'projects', $table, 'company_id');
            }
        }
    }

    private function registerWireRoute(Router $router): void
    {
        if (!$this->app->routesAreCached()) {
            $router->post(ProjectsWireAdmission::PATH, ReadProjectWriteScopeHandler::class);
        }
    }
}
