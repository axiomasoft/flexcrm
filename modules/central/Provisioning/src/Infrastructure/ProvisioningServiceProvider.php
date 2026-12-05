<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3ArchiveStore;
use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3RecoveryAnchor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Proxyma\Database\HostMigrationTransaction;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;

final class ProvisioningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        spl_autoload_register(self::load(...));
        $this->app->singleton(HostMigrationTransaction::class, static fn () => new HostMigrationTransaction('tenant_direct', 'ai_pxm'));
        $this->app->make('config')->set('packman.schema.auto_load_migrations', false);
        $this->app->booting(static function (Application $app): void {
            $app->make('config')->set('packman.schema.auto_load_migrations', false);
        });

        $this->app->singleton(RecoveryAnchor::class, static fn (Application $app) =>
            new S3RecoveryAnchor(ProvisioningBindings::storage($app, 'anchor')));
        $this->app->singleton(ArchiveStore::class, static fn (Application $app) =>
            new S3ArchiveStore(ProvisioningBindings::storage($app, 'archive'), $app->make('config')->get('tenant_postgres.archive')));
        $this->app->alias(RecoveryAnchor::class, \Tenant\Postgres\Contracts\RecoveryAnchor::class);
        $this->app->alias(ArchiveStore::class, \Tenant\Postgres\Contracts\ArchiveStore::class);
    }

    public function boot(Router $router): void
    {
        ProvisioningBindings::registerWorker($this->app);
        if (!$this->app->routesAreCached()) {
            $router->post(
                '/internal/v1/provisioning/accounts',
                'FlexCrm\\Modules\\Provisioning\\Presentation\\Http\\ProvisionAccountController',
            )->name('cp.provisioning.provision_account');
            $router->get(
                '/internal/v1/provisioning/sagas/{id}',
                'FlexCrm\\Modules\\Provisioning\\Presentation\\Http\\SagaStatusController',
            )->name('cp.provisioning.get_saga');
            $router->getRoutes()->refreshNameLookups();
        }
    }

    private static function load(string $class): void
    {
        $prefix = 'FlexCrm\\Modules\\Provisioning\\';
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }
}
