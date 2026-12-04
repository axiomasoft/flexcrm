<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Providers;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\SignedSheetEntitlements;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema\SheetTables;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\SpreadsheetsBindings;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class SpreadsheetsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        SpreadsheetsBindings::register($this->app);
        $this->app->when(SignedSheetEntitlements::class)->needs(FileSecrets::class)->give(
            static fn () => new FileSecrets('/run/secrets/files/tariffler-ed25519'),
        );
        $this->configureReplicaConnection();
    }

    private function configureReplicaConnection(): void
    {
        $config = $this->app->make('config');
        $replicaUrl = $config->get('vaulter-sheets.replica_db_url');
        if (!is_string($replicaUrl)) {
            return;
        }
        $this->registerReplicaIfMissing($config, $replicaUrl);
    }

    private function registerReplicaIfMissing(mixed $config, string $replicaUrl): void
    {
        if ($replicaUrl === '') {
            return;
        }
        if (!$config->has('database.connections.files_acl_replica')) {
            $config->set('database.connections.files_acl_replica', [
                ...$config->array('database.connections.pgsql'),
                'url' => $replicaUrl,
            ]);
        }
    }

    public function boot(TenantSqlGuard $guard, Router $router, Application $app): void
    {
        SpreadsheetsBindings::boot($guard, $router, $app);
        foreach (SheetTables::TABLES as $table) {
            $guard->register('files_acl_replica', 'files', $table, 'tenant_id');
        }
    }
}
