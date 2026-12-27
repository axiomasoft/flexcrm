<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry as SdkVerticalRegistry;
use FlexCrm\Modules\VerticalHost\Domain\VerticalManifestValidator;
use FlexCrm\Modules\VerticalHost\Domain\ZeroRuntimeDdlGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgInstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgSiblingConnectionStatusProjection;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Modules\ModulesServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;

final class VerticalHostServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        ZeroRuntimeDdlGuard::assertConfiguration(
            config('packman.schema', []), config('packman.modules', []), config('verticals', []),
        );
        $this->app->bind(ContextResolverInterface::class, VerticalPackmanContext::class);
        $this->app->register(PackmanServiceProvider::class);
        $this->app->register(SchemaServiceProvider::class);
        $this->app->register(ModulesServiceProvider::class);
        $this->app->singleton(VerticalManifestValidator::class, static fn (Application $app): VerticalManifestValidator =>
            new VerticalManifestValidator((string) file_get_contents($app->basePath('../../contracts/crm/vertical-manifest.schema.json'))));
        $this->app->singleton(VerticalRegistry::class, static function (Application $app): VerticalRegistry {
            if (config('verticals.manifests', []) === []) {
                return new VerticalRegistry([], $app);
            }

            return new VerticalRegistry(VerticalRegistryArtifact::read(
                $app->basePath(config('packman.modules.cache_path', 'bootstrap/cache/modules.php')),
                config('verticals.manifests'), config('verticals.reserved', []),
            ), $app);
        });
        $this->app->singleton(SdkVerticalRegistry::class, static function (Application $app): SdkVerticalRegistry {
            $cache = $app->basePath(config('packman.modules.cache_path', 'bootstrap/cache/modules.php'));

            return CompiledVerticalRegistry::fromCacheFile(dirname($cache).'/verticals.php', resolveNative: $app->make(...));
        });
        $this->app->singleton(SiblingConnectionStatusProjection::class, static function (Application $app): SiblingConnectionStatusProjection {
            $db = $app->make(ConnectionInterface::class);

            return new PgSiblingConnectionStatusProjection(
                db: $db,
                apps: new PgInstalledAppRepository($db),
            );
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Http/Routes/api.php');
        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(CommandFinished::class, VerticalRegistryListener::class);
        }
    }
}
