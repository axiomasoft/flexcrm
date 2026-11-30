<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\DocumentVault\Domain\Custody\BlobRetention;
use FlexCrm\Modules\DocumentVault\Infrastructure\Http\FilesVaultRoutes;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3ConditionalPutProbe;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesVaultBindings;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterCoreTables;
use FlexCrm\Modules\DocumentVault\Presentation\Console\S3ConditionalPutSelfTestCommand;
use FlexCrm\Modules\DocumentVault\Presentation\Console\VerifyRecoveryCommand;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\ServiceProvider;

final class DocumentVaultServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $disableVendorMigrations = static function (): void {
            config()->set('packman.schema.auto_load_migrations', false);
            config()->set('packman-schema.auto_load_migrations', false);
        };
        $disableVendorMigrations();
        $this->app->booting($disableVendorMigrations);
        FilesVaultBindings::register($this->app);
        $this->app->singleton(BlobRetention::class, static fn () => new BlobRetention(
            config('vaulter-media.gc.grace_hours'), config('vaulter-media.gc.orphan_grace_hours'),
        ));
    }

    public function boot(TenantSqlGuard $guard): void
    {
        $this->app->make(BlobRetention::class);
        // Migration roles must be able to create the very relations the runtime guard verifies.
        if (!in_array(config('database.connections.pgsql.username'), ['office_files_migrator', 'office_files_maintenance'], true)) {
            foreach (VaulterCoreTables::GROUPS as $tables) {
                foreach ($tables as $table) {
                    $guard->register('pgsql', 'files', $table, 'tenant_id');
                }
            }
        }

        if (!$this->app->routesAreCached()) {
            FilesVaultRoutes::register();
        }

        $this->commands([S3ConditionalPutSelfTestCommand::class, VerifyRecoveryCommand::class]);
        $verifyS3 = fn () => $this->app->make(S3ConditionalPutProbe::class)->verify();
        if (!$this->app->runningInConsole()) {
            $verifyS3();
        }
        $this->app->make('events')->listen(CommandStarting::class, static function (CommandStarting $event) use ($verifyS3): void {
            if (in_array($event->command, ['vaulter:blobs:gc', 'vaulter:blobs:reconcile'], true)) {
                throw new \LogicException('Vault blob maintenance requires the Files custody workflow.');
            }
            if (in_array($event->command, ['queue:work', 'queue:listen', 'schedule:work', 'octane:start', 'serve'], true)) {
                $verifyS3();
            }
        });
    }
}
