<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Entitlements\RedisSignedEntitlementGate;
use FlexCrm\Modules\DocumentVault\Application\StorageGauge\Actions\ResolveStorageLimitAction;
use Illuminate\Contracts\Foundation\Application;
use FlexCrm\Modules\DocumentVault\Domain\Custody\BlobRetention;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultEndpointCatalog;
use FlexCrm\Modules\DocumentVault\Infrastructure\Storage\S3ConditionalPutProbe;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\CanvasDocumentType;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\FilesVaultBindings;
use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\VaulterCoreTables;
use FlexCrm\Modules\DocumentVault\Presentation\Console\S3ConditionalPutSelfTestCommand;
use FlexCrm\Modules\DocumentVault\Presentation\Console\VerifyRecoveryCommand;
use FlexCrm\Modules\DocumentVault\Presentation\Console\PruneRecentNodesCommand;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Routing\Router;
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
        $this->mergeConfigFrom(__DIR__.'/../Vaulter/files-vaulter.php', 'files-vaulter');
        $this->app->singleton(CanvasDocumentType::class);
        $this->app->tag([CanvasDocumentType::class], 'vaulter.document_types');
        FilesVaultBindings::register($this->app);
        $this->app->bind(ResolveStorageLimitAction::class, static fn (Application $app) => new ResolveStorageLimitAction(
            new RedisSignedEntitlementGate(
                redis: $app->make('redis'), hygiene: $app->make(ConnectionHygiene::class),
                secretDir: '/run/secrets/files/tariffler-ed25519', allowedKeyIds: null, redisConnection: 'central',
                signaturePrefix: 'flexcrm:entitlement_snapshot:v1:', allowedFeatures: ['storage.gb.max'],
                uncachedFeatures: ['storage.gb.max'], keyringFile: 'keys.json',
            ),
        ));
        $this->app->singleton(BlobRetention::class, static fn () => new BlobRetention(
            config('vaulter-media.gc.grace_hours'), config('vaulter-media.gc.orphan_grace_hours'),
        ));
    }

    public function boot(TenantSqlGuard $guard): void
    {
        $this->app->make(BlobRetention::class);
        $this->registerTenantGuards($guard);
        if (!$this->app->routesAreCached()) {
            DocumentVaultEndpointCatalog::register($this->app->make(Router::class), $this->app);
        }

        $this->commands([S3ConditionalPutSelfTestCommand::class, VerifyRecoveryCommand::class, PruneRecentNodesCommand::class]);
        $this->app->make('events')->listen(CommandStarting::class, $this->onCommandStarting(...));
    }

    private function registerTenantGuards(TenantSqlGuard $guard): void
    {
        // Migration roles must be able to create the very relations the runtime guard verifies.
        if (in_array(config('database.connections.pgsql.username'), ['office_files_migrator', 'office_files_maintenance'], true)) {
            return;
        }
        foreach (VaulterCoreTables::GROUPS as $tables) {
            $this->registerGuardTables($guard, $tables);
        }
    }

    /** @param list<string> $tables */
    private function registerGuardTables(TenantSqlGuard $guard, array $tables): void
    {
        foreach ($tables as $table) {
            $guard->register('pgsql', 'files', $table, 'tenant_id');
        }
    }

    private function onCommandStarting(CommandStarting $event): void
    {
        if (in_array($event->command, ['vaulter:blobs:gc', 'vaulter:blobs:reconcile'], true)) {
            throw new \LogicException('Vault blob maintenance requires the Files custody workflow.');
        }
        if (in_array($event->command, ['queue:work', 'queue:listen', 'schedule:work', 'serve'], true)) {
            $this->app->make(S3ConditionalPutProbe::class)->verify();
        }
    }
}
