<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Provisioning\Application\Ports\ClusterPlacementRepository;
use FlexCrm\Modules\Provisioning\Application\Ports\FleetMigrationRepository;
use FlexCrm\Modules\Provisioning\Application\Ports\ProvisionAccountStore;
use FlexCrm\Modules\Provisioning\Application\Ports\ProvisioningSteps;
use FlexCrm\Modules\Provisioning\Application\Ports\SagaLeaseStore;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateCatalogRepository;
use FlexCrm\Modules\Provisioning\Application\Ports\TemplateDba;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantDatabaseProvisioner;
use FlexCrm\Modules\Provisioning\Application\Ports\TenantMigrationTarget;
use FlexCrm\Modules\Provisioning\Application\SagaWatchdogService;
use FlexCrm\Modules\Provisioning\Contracts\AccountReservations;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeeder;
use FlexCrm\Modules\Provisioning\Contracts\ReservedAccountAdmission;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\DirectTenantMigrationExecutor;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\StagingTemplateProvisioner;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresAccountReservations;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresClusterPlacementRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresFleetMigrationRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresSagaAdmissionRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Repositories\PostgresTemplateCatalogRepository;
use FlexCrm\Modules\Provisioning\Infrastructure\Storage\S3ObjectStore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use LogicException;

final class ProvisioningBindings
{
    public static function registerWorker(Application $app): void
    {
        $app->bind(AccountReservations::class, PostgresAccountReservations::class);
        $app->bind(ReservedAccountAdmission::class, PostgresSagaAdmissionRepository::class);
        $app->singleton(PostgresProvisioningCatalog::class);
        $app->alias(PostgresProvisioningCatalog::class, ProvisionAccountStore::class);
        $app->alias(PostgresProvisioningCatalog::class, SagaLeaseStore::class);
        $app->bind(ClusterPlacementRepository::class, PostgresClusterPlacementRepository::class);
        $app->bind(TenantDatabaseProvisioner::class, DirectTenantDatabaseProvisioner::class);
        $app->bind(ProvisioningSteps::class, PostgresProvisioningSteps::class);
        $app->bind(FleetMigrationRepository::class, PostgresFleetMigrationRepository::class);
        $app->bind(TenantMigrationTarget::class, DirectTenantMigrationExecutor::class);
        $app->bind(TemplateCatalogRepository::class, PostgresTemplateCatalogRepository::class);
        $app->bind(TemplateDba::class, StagingTemplateProvisioner::class);
        $app->bindIf(EntitlementSeeder::class, TarifflerEntitlementSeedingAdapter::class);

        if ($app->make('config')->get('database.connections.central.username') !== 'cp_worker') {
            return;
        }
        $schedule = static function (Schedule $schedule) use ($app): void {
            $schedule->call(static fn () => $app->make(SagaWatchdogService::class)->tick())
                ->name('cp:provisioning:watchdog')->everyMinute();
        };
        $app->afterResolving(Schedule::class, $schedule);
        if ($app->resolved(Schedule::class)) {
            $schedule($app->make(Schedule::class));
        }
    }

    public static function storage(ApplicationContract $app, string $name): S3ObjectStore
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
