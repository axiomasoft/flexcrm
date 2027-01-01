<?php

declare(strict_types=1);

namespace FlexCrm\Box\Providers;

use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Bus\CompiledTopologyRouteResolver;
use Flex\Operations\Bus\OperationRouteResolver;
use Flex\Runtime\Data\TopologyOptions;
use Flex\Runtime\Topology\CompiledTopology;
use Flex\Runtime\Topology\TopologyCompiler;
use FlexCrm\Box\ControlPlane\BoxControlPlane;
use FlexCrm\Box\ControlPlane\BoxLicenseConfig;
use FlexCrm\Box\ControlPlane\BoxLocalOperationExecutor;
use FlexCrm\Box\ControlPlane\BoxOperationRoleResolver;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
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

    private static function makeLicenseConfig(Application $app): BoxLicenseConfig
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

    private static function makeControlPlane(Application $app): BoxControlPlane
    {
        return new BoxControlPlane($app->make(BoxLicenseConfig::class));
    }

    private static function makeCompiledTopology(Application $app): CompiledTopology
    {
        $options = $app->make(TopologyOptions::class);

        return $app->make(TopologyCompiler::class)->compile(
            $app->make(RuntimeTopology::class),
            $options->routes,
            $options->apps,
            $options->handlers,
            $options->profiles,
        );
    }

    private static function makeRouteResolver(Application $app): OperationRouteResolver
    {
        $compiled = $app->make(CompiledTopology::class);

        return new CompiledTopologyRouteResolver($compiled->routes, $compiled->allowInTransactionOperations);
    }

    private static function makeTransactionGuard(Application $app): BusInTransactionGuard
    {
        return new BusInTransactionGuard(
            static fn (): array => array_values($app->make(DatabaseManager::class)->getConnections()),
            topology: $app->make(RuntimeTopology::class),
        );
    }

    private static function makeLocalExecutor(Application $app): BoxLocalOperationExecutor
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
