<?php

declare(strict_types=1);

namespace App\Tenancy;

use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\Http\ContextRequestBoundaryMiddleware;
use Flex\Runtime\QueueRegistry;
use Flex\Runtime\Tenancy\ActiveScopeFrame;
use Flex\Runtime\Tenancy\ActiveScopeParticipant;
use Flex\Runtime\Tenancy\QueueBoundaryFactory;
use Flex\Runtime\Tenancy\TenantBindingAdapter;
use Flex\Runtime\Tenancy\TenantSelectionMode;
use FlexCrm\Modules\Projects\Infrastructure\Wire\ProjectsWireAdmission;
use FlexCrm\Modules\Workflows\Infrastructure\Wire\SigningWireAdmission;
use FlexCrm\Modules\Calendar\Contracts\CalendarCredentialRouting;
use FlexCrm\Modules\Sales\Presentation\Http\Controllers\UnsubscribeAdmission;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as LaravelKernel;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Laravel\Http\ContextRequestBoundary;

final class TenantRuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CalendarCredentialRouting::class, CalendarCredentialAdmission::class);
        $this->app->singleton('tenant.decorate', static fn () => static fn (TenantRuntime $runtime): TenantRuntime => new OrgScopeRuntime($runtime));
        $this->app->singleton(QueueBoundaryFactory::class, static fn (Application $app) => new QueueBoundaryFactory(
            $app->make(QueueRegistry::class), $app->make(TenantRuntime::class),
            static fn (): string => $app->make(ActiveScopeFrame::class)->recoveryGeneration,
        ));
        $this->app->singleton(TenantBindingAdapter::class, static fn () => new TenantBindingAdapter(config('database.tenant_route_keys')));
        $this->app->alias(TenantBindingAdapter::class, RuntimeConnectionVerifier::class);
        $this->app->alias(TenantBindingAdapter::class, FacetAccessFactory::class);
        $this->app->bindIf(ContextResolver::class, OrgScopeRouteResolver::class);
        $this->app->singleton('tenant.services', static fn () => [[
            'id' => 'flexcrm:org-scope-decoder', 'slot' => 'tenant:extension/flexcrm:org_scope/1',
            'spiVersion' => 1, 'service' => new OrgScopeExtensionDecoder(), 'capabilities' => [],
        ]]);
        $this->app->singleton('tenant.compose', static fn () => static function (CompositionBuilder $builder, Application $app): void {
            $builder->register(ActiveScopeParticipant::declaration(
                'flexcrm:org-scope', $app, $app->make(ConnectionHygiene::class),
                static function (IsolationContext $scope): void {
                    OrgScopeExtensionDecoder::requiredScope($scope);
                },
            ));
        });
        $this->app->singleton(ContextRequestBoundary::class, static fn (Application $app) => new ContextRequestBoundary(
            $app->make(TenantRuntime::class),
            $app,
            static fn (Request $request): Selection => self::resolveSelection($request, $app),
        ));
        $this->configureCached();
        $this->app->afterResolving(Command::class, self::applyMigrateDefault(...));
        QueueBoundaryFactory::registerControlCommands($this->app);
        SpaAssertionHttpAdmission::register($this->app);
        \App\Workspace\OfficeRuntime::register($this->app);
    }

    public static function resolveSelection(Request $request, Container $app): Selection
    {
        $admission = [
            ProjectsWireAdmission::PATH => ProjectsWireAdmission::class,
            SigningWireAdmission::PATH => SigningWireAdmission::class,
            MessengerAdmission::PATH => MessengerAdmission::class,
            MessengerAdmission::FEED_PATH => MessengerAdmission::class,
            FilesDriveAdmission::PATH => FilesDriveAdmission::class,
        ][$request->getPathInfo()] ?? null;
        if ($admission !== null) {
            return $app->make($admission)->admit($request);
        }
        return self::fallbackSelection($request, $app);
    }
    private static function fallbackSelection(Request $request, Container $app): Selection
    {
        return self::requireTenant(self::attributeSelection($request) ?? self::resolveAppAdmission($request, $app));
    }
    private static function attributeSelection(Request $request): mixed
    {
        return $request->attributes->get(CalendarCredentialAdmission::class) ?? $request->attributes->get(UnsubscribeAdmission::class);
    }
    private static function requireTenant(mixed $selection): Selection
    {
        if (!TenantSelectionMode::isTenant($selection)) {
            throw new ScopeRequired();
        }
        return $selection;
    }
    private static function resolveAppAdmission(Request $request, Container $app): mixed
    {
        return $app->bound('crm.tenancy.http_admission') ? ($app->make('crm.tenancy.http_admission'))($request) : null;
    }
    private function configureCached(): void
    {
        if ($this->app->configurationIsCached()) {
            config()->set('cache.stores.tenant.driver', 'redis');
            config()->set('runtime.readiness_connection', 'pgsql');
        }
    }

    private static function applyMigrateDefault(Command $command): void
    {
        if (in_array($command->getName(), ['migrate', 'migrate:fresh', 'migrate:refresh', 'migrate:reset',
            'migrate:rollback', 'migrate:status', 'db:wipe'], true)) {
            $command->getDefinition()->getOption('database')->setDefault('pgsql');
        }
    }

    public function boot(Kernel $kernel): void
    {
        $this->registerWireRoutes();
        if ($kernel instanceof LaravelKernel) {
            $this->prependBoundaryMiddleware($kernel);
        }
    }

    private function registerWireRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        $this->app['router']->post(FilesDriveAdmission::PATH, FilesDriveAdmission::class);
        $this->app['router']->post(MessengerAdmission::PATH, MessengerAdmission::class);
        $this->app['router']->post(MessengerAdmission::FEED_PATH, MessengerAdmission::class);
    }

    private function prependBoundaryMiddleware(LaravelKernel $kernel): void
    {
        $kernel->prependMiddleware(ContextRequestBoundaryMiddleware::class);
        $kernel->prependMiddleware(UnsubscribeAdmission::class);
        $kernel->prependMiddleware(CalendarCredentialAdmission::class);
        if ($this->isLocalHubRequest()) {
            $kernel->prependMiddleware(\App\Workspace\HubAdmission::class);
        }
    }

    private function isLocalHubRequest(): bool
    {
        return $this->localWorkspaceEnabled() && !$this->app->runningInConsole()
            && str_starts_with(request()->getPathInfo(), \App\Workspace\OfficeRuntime::HUB);
    }

    private function localWorkspaceEnabled(): bool
    {
        return $this->app->environment('local') && getenv('DEV_WORKSPACE_DB_PASSWORD');
    }
}
