<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure;

use FlexCMS\Kernel\Database\ScopedDatabasePort;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusContextResolver;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\SiblingConnectionStatusProjection;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry as SdkVerticalRegistry;
use FlexCrm\Modules\VerticalHost\Domain\VerticalManifestValidator;
use FlexCrm\Modules\VerticalHost\Domain\ZeroRuntimeDdlGuard;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaCurlTransport;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\ProxymaSiblingGateway;
use FlexCrm\Modules\VerticalHost\Infrastructure\Federation\RuntimeSiblingConnectionStatusContextResolver;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use FlexCrm\Modules\VerticalHost\Infrastructure\Persistence\PgSiblingConnectionStatusProjection;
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
        $this->app->bind(ContextResolverInterface::class, VerticalPackmanContext::class);
        $this->app->register(PackmanServiceProvider::class);
        $this->app->register(SchemaServiceProvider::class);
        $this->app->register(ModulesServiceProvider::class);
        $this->app->singleton(VerticalManifestValidator::class, static fn (Application $app): VerticalManifestValidator =>
            new VerticalManifestValidator((string) file_get_contents($app->basePath('../../contracts/crm/vertical-manifest.schema.json'))));
        $this->app->singleton(VerticalRegistry::class, self::buildVerticalRegistry(...));
        $this->app->singleton(SdkVerticalRegistry::class, self::buildSdkVerticalRegistry(...));
        $this->app->scoped(SiblingConnectionStatusProjection::class, static fn (Application $app): SiblingConnectionStatusProjection =>
            new PgSiblingConnectionStatusProjection(
                database: $app->make(ScopedDatabasePort::class),
            ));
        $this->app->scoped(SiblingConnectionStatusContextResolver::class, self::buildSiblingContextResolver(...));
        $this->app->scoped(ProxymaSiblingGateway::class, self::buildProxymaSiblingGateway(...));
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Presentation/Http/Routes/api.php');
        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(CommandFinished::class, VerticalRegistryListener::class);
        }
    }

    private static function buildVerticalRegistry(Application $app): VerticalRegistry
    {
        if (config('verticals.manifests', []) === []) {
            return new VerticalRegistry([], $app);
        }

        return new VerticalRegistry(VerticalRegistryArtifact::read(
            $app->basePath(config('packman.modules.cache_path', 'bootstrap/cache/modules.php')),
            config('verticals.manifests'), config('verticals.reserved', []),
        ), $app);
    }

    private static function buildSdkVerticalRegistry(Application $app): SdkVerticalRegistry
    {
        $cache = $app->basePath(config('packman.modules.cache_path', 'bootstrap/cache/modules.php'));

        return CompiledVerticalRegistry::fromCacheFile(dirname($cache).'/verticals.php', resolveNative: $app->make(...));
    }

    private static function buildSiblingContextResolver(Application $app): SiblingConnectionStatusContextResolver
    {
        /** @var array<string, mixed> $cfg */
        $cfg = is_array(config('verticals.aifina', [])) ? config('verticals.aifina', []) : [];
        $tariffGate = $app->bound(TariffGatePort::class) ? $app->make(TariffGatePort::class) : null;

        return RuntimeSiblingConnectionStatusContextResolver::fromConfig(
            database: $app->make(ScopedDatabasePort::class),
            tariffGate: $tariffGate,
            config: $cfg,
        );
    }

    private static function buildProxymaSiblingGateway(Application $app): ProxymaSiblingGateway
    {
        $proxymaCfg = self::proxymaConfig();
        $secret = self::stringSetting($proxymaCfg, 'webhook_signing_secret');
        $scopedDatabase = $app->bound(ScopedDatabasePort::class) ? $app->make(ScopedDatabasePort::class) : null;

        return new ProxymaSiblingGateway(
            transport: ProxymaCurlTransport::fromConfig($proxymaCfg),
            webhookSigningSecret: $secret,
            scopedDatabase: $scopedDatabase,
        );
    }

    /** @return array<string, mixed> */
    private static function proxymaConfig(): array
    {
        $raw = config('verticals.aifina.proxyma', []);

        return is_array($raw) ? $raw : [];
    }

    /** @param array<string, mixed> $cfg */
    private static function stringSetting(array $cfg, string $key): string
    {
        $value = $cfg[$key] ?? null;

        return is_string($value) ? $value : '';
    }
}
