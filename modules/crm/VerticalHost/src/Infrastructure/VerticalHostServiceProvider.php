<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCrm\Modules\VerticalHost\Domain\VerticalManifestValidator;
use FlexCrm\Modules\VerticalHost\Domain\ZeroRuntimeDdlGuard;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Events\Dispatcher;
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
        if (config('verticals.manifests', []) !== []) {
            $this->app->bind(ContextResolverInterface::class, VerticalPackmanContext::class);
            $this->app->register(PackmanServiceProvider::class);
            $this->app->register(SchemaServiceProvider::class);
            $this->app->register(ModulesServiceProvider::class);
        }
        $this->app->singleton(VerticalManifestValidator::class, static fn (Application $app): VerticalManifestValidator =>
            new VerticalManifestValidator((string) file_get_contents($app->basePath('../../contracts/crm/vertical-manifest.schema.json'))));
        $this->app->singleton(VerticalRegistry::class, static function (Application $app): VerticalRegistry {
            if (config('verticals.manifests', []) === []) {
                return new VerticalRegistry([], $app);
            }

            return new VerticalRegistry(VerticalRegistryArtifact::read(
                $app->bootstrapPath('cache/modules.php'), config('verticals.manifests'), config('verticals.reserved', []),
            ), $app);
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Http/Routes/api.php');
        if ($this->app->runningInConsole() && config('verticals.manifests', []) !== []) {
            $this->app->make(Dispatcher::class)->listen(CommandFinished::class, VerticalRegistryListener::class);
        }
    }
}
