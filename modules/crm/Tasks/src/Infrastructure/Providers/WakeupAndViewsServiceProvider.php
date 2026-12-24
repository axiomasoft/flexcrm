<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Application\SavedView\Services\SavedViewQueryCompiler;
use FlexCrm\Modules\Tasks\Application\Wakeup\Services\WakeupDispatcher;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupLease;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupWireCommand;
use FlexCrm\Modules\Tasks\Contracts\SavedViewCompiler;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\CrmViewSchemaProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\FlexCrmSavedViewAdapter;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\Repositories\PgSavedViewVisibilityRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PgWakeupRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PublishWakeupDueHandler;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupClaimer;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupWireCommandRepository;
use FlexCrm\Modules\Tasks\Presentation\Console\DispatchWakeupsCommand;
use FlexCrm\Modules\Tasks\Presentation\Wire\WakeupScheduleWireController;
use FlexCrm\Modules\Tasks\Presentation\Wire\MessageTaskLinksWireController;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Packman\Panels\SavedViews\Contracts\SavedViewRepository;
use Packman\Panels\SavedViews\Contracts\ViewSchemaProvider;

final class WakeupAndViewsServiceProvider extends ServiceProvider
{
    public const string HANDLERS = 'crm.tasks.wakeup_handlers';

    public function register(): void
    {
        self::registerAutoloader();

        $this->app->bind(WakeupScheduler::class, PgWakeupRepository::class);
        $this->app->bind(WakeupLease::class, WakeupClaimer::class);
        $this->app->bind(WakeupWireCommand::class, WakeupWireCommandRepository::class);
        $this->app->bind(SavedViewCompiler::class, SavedViewQueryCompiler::class);
        $this->app->bind(SavedViewVisibility::class, PgSavedViewVisibilityRepository::class);
        $this->app->bindIf(ViewSchemaProvider::class, CrmViewSchemaProvider::class);
        $this->app->bind(SavedViewRepository::class, FlexCrmSavedViewAdapter::class);
        $this->app->tag(PublishWakeupDueHandler::class, self::HANDLERS);
        $this->app->when(WakeupDispatcher::class)->needs('$handlers')->giveTagged(self::HANDLERS);
        $this->app->extend('crm.tenancy.http_admission', static fn (callable $admit, Application $app): callable =>
            static fn (Request $request) => self::admitRequest($request, $admit, $app));
    }

    private static function registerAutoloader(): void
    {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'FlexCrm\\Modules\\Tasks\\';
            if (str_starts_with($class, $prefix)) {
                $path = dirname(__DIR__, 2).'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                if (is_file($path)) {
                    require_once $path;
                }
            }
        });
    }

    private static function admitRequest(Request $request, callable $admit, Application $app): mixed
    {
        if (self::isMessageTaskLink($request)) {
            return $app->make(MessageTaskLinksWireController::class)->admit($request);
        }

        return WakeupScheduleWireController::matches($request)
            ? $app->make(WakeupScheduleWireController::class)->admit($request)
            : $admit($request);
    }

    private static function isMessageTaskLink(Request $request): bool
    {
        return $request->getRealMethod() === 'POST' && $request->getRequestUri() === MessageTaskLinksWireController::PATH;
    }

    public function boot(TenantSqlGuard $sql): void
    {
        $sql->register('tenant', 'tasks', 'sys_wakeups', 'company_id');
        $sql->register('tenant', 'tasks', 'task_origins', 'company_id');
        $this->commands([DispatchWakeupsCommand::class]);
        if ($this->app instanceof Application && !$this->app->routesAreCached()) {
            Route::post(MessageTaskLinksWireController::PATH, MessageTaskLinksWireController::class)->name(MessageTaskLinksWireController::OPERATION);
            Route::post(WakeupScheduleWireController::PATH, WakeupScheduleWireController::class)->name(WakeupScheduleWireController::OPERATION);
        }
    }
}
