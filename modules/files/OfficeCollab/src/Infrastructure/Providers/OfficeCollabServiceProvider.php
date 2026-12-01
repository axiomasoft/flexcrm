<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Server\AuthorizerInterface;
use FlexChassis\Wire\Server\EpochFenceReaderInterface;
use FlexChassis\Wire\Server\WireKernel;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\RequireFilesScope;
use FlexCrm\Modules\OfficeCollab\Application\Revocation\Services\FourVectorPermissionVersionService;
use FlexCrm\Modules\OfficeCollab\Contracts\PermissionVersionBumpPort;
use FlexCrm\Modules\OfficeCollab\Domain\Collaboration\DocumentDriveRepository;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\ControlPublisher;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionVersionsRepository;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Repositories\PgCollaborationDocumentRepository;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Repositories\PgPermissionVersionsRepository;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Persistence\Schema\CollaborationTables;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Redis\RedisCollaborationControl;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\BumpPermissionVersionController;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationSecretsInvariant;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\CollaborationTokenController;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\OfficeCollabBindings;
use FlexCrm\Modules\OfficeCollab\Infrastructure\Vaulter\ReconcileCollaborationControlCommand;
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
        $this->app->bind(PermissionVersionBumpPort::class, FourVectorPermissionVersionService::class);
        $this->app->bind(PermissionVersionsRepository::class, PgPermissionVersionsRepository::class);
        $this->app->bind(DocumentDriveRepository::class, PgCollaborationDocumentRepository::class);
        $this->app->bind(ControlPublisher::class, RedisCollaborationControl::class);
        $this->app->booted(fn () => OfficeCollabBindings::integrate($this->app));
    }

    public function boot(TenantSqlGuard $guard, Router $routes): void
    {
        CollaborationSecretsInvariant::assertValid(CollaborationOptions::fromArray(config('vaulter-collaboration')));
        $role = config('database.connections.pgsql.username');
        if (!in_array($role, ['office_files_migrator', 'office_files_maintenance'], true)) {
            foreach (CollaborationTables::TABLES as $table) {
                $guard->register('pgsql', 'files', $table, 'tenant_id');
            }
        }
        if (!$this->app->routesAreCached()) {
            $routes->post('/api/v1/docs/{id}/collab-token', CollaborationTokenController::class)
                ->middleware(['api', 'auth', RequireFilesScope::class])->name('files.collaboration.token');
            $routes->post(BumpPermissionVersionController::PATH, BumpPermissionVersionController::class)
                ->middleware(['api'])->name(BumpPermissionVersionController::OPERATION);
        }

        if ($this->app->bound(AuthorizerInterface::class) && $this->app->bound(EpochFenceReaderInterface::class)) {
            $this->app->bindIf(WireKernel::class, fn ($app) => OfficeCollabBindings::wireKernel(
                $app, $app->make(Request::class), $app->make(AuthorizerInterface::class), $app->make(EpochFenceReaderInterface::class),
            ));
        }
        $this->commands([ReconcileCollaborationControlCommand::class]);
        if ($role === 'office_files_worker') {
            $this->callAfterResolving(Schedule::class, static fn (Schedule $schedule) =>
                $schedule->command(ReconcileCollaborationControlCommand::class)->everySecond());
        }
    }
}
