<?php

declare(strict_types=1);

namespace FlexCrm\Box\Providers;

use FlexCMS\Operations\Bus\BusInTransactionGuard;
use FlexCMS\Operations\Bus\OperationRouteResolver;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Topology\CompiledTopology;
use FlexCMS\Runtime\Topology\TopologyCompiler;
use FlexCrm\Box\ControlPlane\BoxControlPlane;
use FlexCrm\Box\ControlPlane\BoxLicenseConfig;
use FlexCrm\Box\ControlPlane\BoxLocalOperationExecutor;
use FlexCrm\Box\ControlPlane\BoxOperationRoleResolver;
use FlexCrm\Box\Operations\BoxTopologyRouteResolver;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class BoxRuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BoxLicenseConfig::class, self::makeLicenseConfig(...));
        $this->app->singleton(BoxControlPlane::class, self::makeControlPlane(...));
        $this->app->singleton(CompiledTopology::class, self::makeCompiledTopology(...));
        $this->app->singleton(OperationRouteResolver::class, self::makeRouteResolver(...));
        $this->app->singleton(BusInTransactionGuard::class, self::makeTransactionGuard(...));
        $this->app->singleton(BoxLocalOperationExecutor::class, self::makeLocalExecutor(...));
    }

    private static function makeLicenseConfig(mixed $app): BoxLicenseConfig
    {
        /** @var array<string, mixed> $cfg */
        $cfg = (array) $app->make(Repository::class)->get('box.license', []);

        return new BoxLicenseConfig(
            accountId: self::cfgString($cfg, 'account_id', '01940000-0000-7000-8000-000000000001'),
            planCode: self::cfgString($cfg, 'plan_code', 'box-standard'),
            enabledModules: array_values(array_map('strval', (array) ($cfg['enabled_modules'] ?? []))),
            maxSeats: self::cfgInt($cfg, 'max_seats', 50),
            maxStorageBytes: self::cfgInt($cfg, 'max_storage_bytes', 10737418240),
            aiTokenBudgetMonthly: self::cfgInt($cfg, 'ai_token_budget_monthly', 10000000),
            expiresAtIso: self::cfgString($cfg, 'expires_at', '2030-01-01T00:00:00Z'),
        );
    }

    private static function makeControlPlane(mixed $app): BoxControlPlane
    {
        return new BoxControlPlane($app->make(BoxLicenseConfig::class));
    }

    private static function makeCompiledTopology(mixed $app): CompiledTopology
    {
        /** @var array<string, mixed> $topologyCfg */
        $topologyCfg = (array) $app->make(Repository::class)->get('topology', []);
        /** @var array<string, string> $routes */
        $routes = (array) ($topologyCfg['routes'] ?? []);
        /** @var list<string> $appSlugs */
        $appSlugs = array_values(array_map('strval', (array) ($topologyCfg['app_slugs'] ?? ['box'])));

        return (new TopologyCompiler())->compile(RuntimeTopology::ModularBox, $routes, $appSlugs);
    }

    private static function makeRouteResolver(mixed $app): OperationRouteResolver
    {
        return new BoxTopologyRouteResolver($app->make(CompiledTopology::class));
    }

    private static function makeTransactionGuard(mixed $app): BusInTransactionGuard
    {
        return new BusInTransactionGuard(
            static fn (): array => array_values($app->make(DatabaseManager::class)->getConnections()),
            topology: RuntimeTopology::ModularBox->value,
        );
    }

    private static function makeLocalExecutor(mixed $app): BoxLocalOperationExecutor
    {
        return new BoxLocalOperationExecutor(
            $app->make(BoxOperationRoleResolver::class),
            $app->make(BusInTransactionGuard::class),
        );
    }

    /** @param array<string, mixed> $cfg */
    private static function cfgString(array $cfg, string $key, string $default): string
    {
        return (string) ($cfg[$key] ?? $default);
    }

    /** @param array<string, mixed> $cfg */
    private static function cfgInt(array $cfg, string $key, int $default): int
    {
        return (int) ($cfg[$key] ?? $default);
    }
}
