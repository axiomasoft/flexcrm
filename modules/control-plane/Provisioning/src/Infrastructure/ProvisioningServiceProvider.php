<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3ArchiveStore;
use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3ObjectStore;
use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3RecoveryAnchor;
use FlexCrm\Modules\Provisioning\Presentation\Http\ProvisionAccountController;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Illuminate\Routing\Router;
use LogicException;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;

require_once __DIR__.'/Storage/S3RecoveryAnchor.php';
require_once __DIR__.'/Storage/S3ArchiveStore.php';

final class ProvisioningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make('config')->set('packman.schema.auto_load_migrations', false);
        $this->app->booting(static function (Application $app): void {
            $app->make('config')->set('packman.schema.auto_load_migrations', false);
        });

        $this->app->singleton(RecoveryAnchor::class, static fn (Application $app) =>
            new S3RecoveryAnchor(self::storage($app, 'anchor')));
        $this->app->singleton(ArchiveStore::class, static fn (Application $app) =>
            new S3ArchiveStore(self::storage($app, 'archive'), $app->make('config')->get('tenant_postgres.archive')));
        $this->app->alias(RecoveryAnchor::class, \Tenant\Postgres\Contracts\RecoveryAnchor::class);
        $this->app->alias(ArchiveStore::class, \Tenant\Postgres\Contracts\ArchiveStore::class);
    }

    public function boot(Router $router): void
    {
        TenantDatabaseCloner::registerWorker($this->app);
        if (!$this->app->routesAreCached()) {
            ProvisionAccountController::routes($router);
        }
    }

    private static function storage(Application $app, string $name): S3ObjectStore
    {
        $config = $app->make('config')->get('tenant_postgres.storage');
        $anchor = $config['anchor'];
        $archive = $config['archive'];
        if (is_string($anchor['bucket']) && $anchor['bucket'] === $archive['bucket']) {
            $anchorPrefix = $anchor['prefix'].'/';
            $archivePrefix = $archive['prefix'].'/';
            if (str_starts_with($anchorPrefix, $archivePrefix) || str_starts_with($archivePrefix, $anchorPrefix)) {
                throw new LogicException('Recovery anchor and archive must have dedicated S3 locations.');
            }
        }

        return new S3ObjectStore(
            $config[$name],
            $app->make(ConnectionHygiene::class),
            $config['allow_http'] === true && $app->environment('testing'),
        );
    }
}
