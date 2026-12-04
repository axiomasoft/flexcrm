<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireKernel;
use FlexCrm\Modules\Collab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\Collab\Contracts\PermissionVersionBumper;
use FlexCrm\Modules\Collab\Domain\Collaboration\DocumentDriveRepository;
use FlexCrm\Modules\Collab\Domain\Revocation\ControlPublisher;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionRunner;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\Collab\Domain\Token\CollaborationTokenIssuer;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories\PgCollaborationDocumentRepository;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories\PgPermissionVersionRunner;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Repositories\PgPermissionVersionsRepository;
use FlexCrm\Modules\Collab\Infrastructure\Persistence\Schema\CollaborationTables;
use FlexCrm\Modules\Collab\Infrastructure\Redis\RedisCollaborationControl;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\CollaborationSecretsInvariant;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\OfficeCollabBindings;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\ReconcileCollaborationControlCommand;
use FlexCrm\Modules\Collab\Infrastructure\Vaulter\VaulterCollaborationTokenIssuer;
use FlexCrm\Modules\Collab\Presentation\Wire\BumpPermissionVersionWireHandler;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Vaulter\Collaboration\Configuration\CollaborationOptions;

final class OfficeCollabServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        OfficeCollabBindings::configure($this->app);
        $this->app->bind(PermissionVersionBumper::class, FourVectorPermissionVersionService::class);
        $this->app->bind(PermissionVersionRunner::class, PgPermissionVersionRunner::class);
        $this->app->bind(PermissionVersionsRepository::class, PgPermissionVersionsRepository::class);
        $this->app->bind(DocumentDriveRepository::class, PgCollaborationDocumentRepository::class);
        $this->app->bind(ControlPublisher::class, RedisCollaborationControl::class);
        $this->app->bind(CollaborationTokenIssuer::class, VaulterCollaborationTokenIssuer::class);
        $this->app->booted(fn () => OfficeCollabBindings::integrate($this->app));
    }

    public function boot(TenantSqlGuard $guard, Router $routes): void
    {
        CollaborationSecretsInvariant::assertValid(CollaborationOptions::fromArray(config('vaulter-collaboration')));
        $role = (string) config('database.connections.pgsql.username');
        $this->registerTenantGuards($guard, $role);
        $this->registerRoutes($routes);
        $this->bindWireKernel();
        $this->commands([ReconcileCollaborationControlCommand::class]);
        $this->scheduleReconciliation($role);
    }

    private function registerTenantGuards(TenantSqlGuard $guard, string $role): void
    {
        if (in_array($role, ['office_files_migrator', 'office_files_maintenance'], true)) {
            return;
        }
        foreach (CollaborationTables::TABLES as $table) {
            $guard->register('pgsql', 'files', $table, 'tenant_id');
        }
    }

    private function registerRoutes(Router $routes): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        EditorProEndpointCatalog::registerCollabTokenRoute($routes, $this->app);
        $routes->post(BumpPermissionVersionWireHandler::PATH, BumpPermissionVersionWireHandler::class)
            ->middleware(['api'])->name(BumpPermissionVersionWireHandler::OPERATION);
    }

    private function bindWireKernel(): void
    {
        if ($this->app->bound(AuthorizerInterface::class) && $this->app->bound(EpochFenceReaderInterface::class)) {
            $this->app->bindIf(WireKernel::class, fn ($app) => OfficeCollabBindings::wireKernel(
                $app, $app->make(Request::class), $app->make(AuthorizerInterface::class), $app->make(EpochFenceReaderInterface::class),
            ));
        }
    }

    private function scheduleReconciliation(string $role): void
    {
        if ($role === 'office_files_worker') {
            $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) =>
                $schedule->command(ReconcileCollaborationControlCommand::class)->everySecond());
        }
    }
}
