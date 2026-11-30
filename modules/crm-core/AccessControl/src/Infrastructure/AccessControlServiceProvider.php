<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure;

use AzGuard\AzGuardServiceProvider;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Application\Tx1EpochFenceRevalidator;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\AuthorityWriteRootPort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\AzGuardJointAuthorityWriteRoot;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\FieldPolicySearchReadProjector;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\LocalEntityCapLimiter;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\QuotaCounterReconciler;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\RedisGcraRateLimiter;
use FlexCrm\Modules\AccessControl\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\AccessControl\Presentation\Wire\AccessInternalWireController;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Tenant\Data\Context\Selection;

final class AccessControlServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\AccessControl\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
        $this->app->register(AzGuardServiceProvider::class)->booting(
            fn () => FlexCrmAccessPanelProvider::compileExtensions($this->app),
        );
        $this->app->scoped(FlexCrmAccessContext::class);
        $this->app->scoped(AuthorityWriteRootPort::class, AzGuardJointAuthorityWriteRoot::class);
        $this->app->bind(FieldPolicyEnforcerPort::class, FieldPolicyEnforcer::class);
        $this->app->scoped(SearchReadProjectorPort::class, FieldPolicySearchReadProjector::class);
        $this->app->bind(AccessPipelinePort::class, static fn (Application $c): SixStageAccessPipeline => new SixStageAccessPipeline(
            $c->make(TenantDynamicConnectionResolver::class)->connection(...),
            (new FlexCrmAccessPanelProvider($c))->authorize(...),
            $c->make(FieldPolicyEnforcerPort::class), $c->make(OrgTransactionPort::class), $c->make(Tx1EpochFenceRevalidator::class),
        ));
        $this->app->bindIf(LocalEntityCapPort::class, LocalEntityCapLimiter::class);
        $this->app->singleton(QuotaCounterReconciler::class);
        $this->app->singleton(RedisGcraRateLimiter::class, static fn (Application $c): RedisGcraRateLimiter =>
            new RedisGcraRateLimiter($c->make('redis')->connection('central'), $c->make(DatabaseManager::class)));
        $this->app->bind(SystemRoleCatalogSeeder::class, static fn (Application $c): SystemRoleCatalogSeeder =>
            new SystemRoleCatalogSeeder($c->make(DatabaseManager::class)->connection('tenant_direct')));
        $this->app->bindIf('crm.tenancy.http_admission', static fn () =>
            static fn (Request $request) => $request->attributes->get(Selection::class));
        $this->app->extend('crm.tenancy.http_admission', static fn (callable $admit, Application $app): callable =>
            static fn (Request $request) => AccessInternalWireController::matches($request)
                ? $app->make(AccessInternalWireController::class)->admit($request)
                : $admit($request));
    }

    public function boot(): void
    {
        $this->loadRoutesFrom($this->app->basePath('routes/api_access.php'));
        $this->loadRoutesFrom($this->app->basePath('routes/wire_access.php'));

        if ($this->app->make('config')->get('database.connections.pgsql.username') === 'crm_core_worker') {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->call(fn () => $this->app->make(QuotaCounterReconciler::class)->reconcileCurrentScope())
                    ->name('access:quotas:reconcile')->everySixHours();
            });
        }
    }
}
