<?php

declare(strict_types=1);

namespace FlexCrm\Messenger;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Tenancy\CellHttpTenantAdmission;
use FlexChassis\Runtime\Tenancy\CellTenantRuntimeFactory;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMessengerTransaction;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Selection;
use Tenant\Laravel\Http\ContextRequestBoundary;

/**
 * Registers verified tenant runtime, pre-boundary admission, and ContextRequestBoundary for apps/messenger.
 */
final class MessengerTenantBoundaryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->when(PgMessengerTransaction::class)->needs(Closure::class)->give(
            static fn (Application $app) => static function (Connection $db, ScopeContext $scope) use ($app): void {
                if ($app->bound(MessengerAdmissionProof::class)) {
                    $app->make(MessengerAdmissionProof::class)->assertCurrent($db, $scope);
                } elseif (isset($scope->extensionGucs['messenger.incarnation'])) {
                    throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
                }
            },
        );

        $this->app->singleton(TenantRuntime::class, static fn (Application $app): TenantRuntime => CellTenantRuntimeFactory::buildRuntime(
            static fn () => MessengerHttpTenantResolver::deployedBinding($app),
        ));

        $this->app->singleton(CellHttpTenantAdmission::class, static fn (Application $app): CellHttpTenantAdmission => new CellHttpTenantAdmission(
            static fn () => MessengerHttpTenantResolver::deployedBinding($app),
            static fn (Request $request): ?array => MessengerHttpTenantResolver::wireRoute($app, $request),
            static fn (Request $request, $deployed): ?Selection => MessengerHttpTenantResolver::principalSelection($app, $request, $deployed),
        ));

        $this->app->singleton(ContextRequestBoundary::class, static fn (Application $app): ContextRequestBoundary => CellTenantRuntimeFactory::buildBoundary(
            $app->make(TenantRuntime::class),
            $app,
            static fn (Request $request): Selection => CellHttpTenantAdmission::resolveSelection($request, $app, 'messenger.tenancy.http_admission'),
        ));
    }

    public function boot(Kernel $kernel): void
    {
        CellHttpTenantAdmission::installMiddleware($kernel);
        if ($kernel instanceof LaravelKernel) {
            $kernel->prependMiddleware(MessengerAdmission::class);
        }
    }
}
