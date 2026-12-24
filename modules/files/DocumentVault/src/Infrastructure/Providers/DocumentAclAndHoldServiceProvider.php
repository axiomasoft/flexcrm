<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Providers;

use FlexCrm\Modules\DocumentVault\Infrastructure\Consumers\InitialFilesDirectoryConsumer;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AccessibleNodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Acl\AclCommitFence;
use FlexCrm\Modules\DocumentVault\Domain\Acl\EntityAclProjectionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Acl\OrgProjectionRepository;
use FlexCrm\Modules\DocumentVault\Domain\Acl\SubjectDirectory;
use FlexCrm\Modules\DocumentVault\Domain\LegalHold\LegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Domain\StorageGauge\StorageGaugeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\AclReadConnection;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgAccessibleNodeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgEntityAclProjectionRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgLegalHoldRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgOrgProjectionRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgStorageGaugeRepository;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\PgSubjectDirectory;
use FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories\RedisAclCommitFence;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesAclBindings;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\PublishVaulterAclFence;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\PurgeDriveQueue;
use FlexCrm\Modules\DocumentVault\Presentation\Http\Middleware\FilesHttpBoundary;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Drive\Events\Access\EffectivePermissionsChanged;

final class DocumentAclAndHoldServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        FilesAclBindings::register($this->app);
        $this->app->bind(SubjectDirectory::class, PgSubjectDirectory::class);
        $this->app->bind(AccessibleNodeRepository::class, PgAccessibleNodeRepository::class);
        $this->app->bind(AclCommitFence::class, RedisAclCommitFence::class);
        $this->app->bind(EntityAclProjectionRepository::class, PgEntityAclProjectionRepository::class);
        $this->app->bind(OrgProjectionRepository::class, PgOrgProjectionRepository::class);
        $this->app->bind(InitialFilesDirectoryConsumer::class);
        $this->app->bind(StorageGaugeRepository::class, PgStorageGaugeRepository::class);
        $this->app->bind(LegalHoldRepository::class, PgLegalHoldRepository::class);
    }

    public function boot(TenantSqlGuard $guard): void
    {
        FilesAclBindings::morphs();
        PurgeDriveQueue::register($this->app);
        $this->callAfterResolving(ExceptionHandler::class, self::registerLegalHoldRenderer(...));
        $this->app->make('events')->listen(EffectivePermissionsChanged::class, PublishVaulterAclFence::class);
        $this->registerWorkerSchedule();
        if (in_array(config('database.connections.pgsql.username'), ['office_files_migrator', 'office_files_maintenance'], true)) {
            return;
        }

        $this->registerSqlGuards($guard);
    }

    private function registerWorkerSchedule(): void
    {
        if (config('database.connections.pgsql.username') !== 'office_files_worker') {
            return;
        }
        $register = fn (Schedule $schedule) => \App\Console\Kernel::registerInitialDirectorySchedule($schedule, $this->app);
        $this->app->afterResolving(Schedule::class, $register);
        if ($this->app->resolved(Schedule::class)) {
            $register($this->app->make(Schedule::class));
        }
    }

    private function registerSqlGuards(TenantSqlGuard $guard): void
    {
        $guard->register('pgsql', 'files', 'v_node_ancestors', 'tenant_id');
        $guard->register(AclReadConnection::REPLICA, 'files', 'v_node_ancestors', 'tenant_id');
        $guard->register(AclReadConnection::REPLICA, 'files', 'v_nodes', 'tenant_id');
        $guard->register(AclReadConnection::REPLICA, 'files', 'v_drives', 'tenant_id');
        $guard->register(AclReadConnection::REPLICA, 'files', 'v_node_grants', 'tenant_id');
    }

    private static function registerLegalHoldRenderer(ExceptionHandler $handler): void
    {
        if ($handler instanceof Handler) {
            $handler->renderable(self::renderLegalHoldQueryException(...));
        }
    }

    private static function renderLegalHoldQueryException(QueryException $error, Request $request): ?Response
    {
        if (($error->errorInfo[0] ?? null) !== 'P0423') {
            return null;
        }

        return FilesHttpBoundary::project($request, DocumentVaultProblems::legalHoldLocked());
    }
}
