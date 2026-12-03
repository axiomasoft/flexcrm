<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Providers;

use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceDateExpander;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceInstancePublisher;
use FlexCrm\Modules\Tasks\Application\Recurrence\Ports\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Application\Wakeups\RecurrenceMaterializeWakeupHandler;
use FlexCrm\Modules\Tasks\Domain\Template\BusinessCalendar;
use FlexCrm\Modules\Tasks\Domain\Template\RussianProductionCalendar2026;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgDependencyRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgRecurrenceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgTaskTemplateRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\OutboxRecurrenceInstancePublisher;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\RRuleDateExpander;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class TasksAdvancedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            DependencyRepository::class => PgDependencyRepository::class,
            TaskTemplateRepository::class => PgTaskTemplateRepository::class,
            RecurrenceRepository::class => PgRecurrenceRepository::class,
            RecurrenceDateExpander::class => RRuleDateExpander::class,
            RecurrenceInstancePublisher::class => OutboxRecurrenceInstancePublisher::class,
        ] as $port => $adapter) {
            $this->app->bind($port, $adapter);
        }
        $this->app->bindIf(BusinessCalendar::class, RussianProductionCalendar2026::class);
        $this->app->tag(RecurrenceMaterializeWakeupHandler::class, SavedViewsModuleManifest::WAKEUP_HANDLERS_TAG);
    }

    public function boot(TenantSqlGuard $tenant): void
    {
        foreach (['tsk_dependencies', 'tsk_templates', 'tsk_template_children', 'tsk_recurrence_rules'] as $table) {
            foreach (['tenant', 'tenant_queue'] as $connection) {
                $tenant->register($connection, 'tasks', $table, 'company_id');
            }
        }
        TasksEndpointCatalog::registerAdvanced($this->app->make(Router::class), $this->app);
    }
}
