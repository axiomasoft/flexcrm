<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Providers;

use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Tasks\Application\Checklist\Ports\ChecklistRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Project\Actions\RegisterVerticalTaskTypeAction;
use FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository;
use FlexCrm\Modules\Tasks\Application\Project\Services\ProjectRecordsAdapter;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Modules\Tasks\Contracts\TasksVerticalRegistry;
use FlexCrm\Modules\Tasks\Application\Task\Ports as Task;
use FlexCrm\Modules\Tasks\Application\TimeLog\Ports\TimerRepository;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\OutboxTaskEventPublisher;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\ReconcileTaskPerformanceWakeupHandler;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\TaskDeadlineWakeupHandler;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories as Pg;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexCrm\Modules\Tasks\Infrastructure\StateMachine\TaskStateMachine;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class TasksCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            Task\TaskRepository::class => Pg\PgTaskRepository::class,
            Task\TaskParticipantRepository::class => Pg\PgTaskParticipantRepository::class,
            Task\TaskDeadlineRepository::class => Pg\PgTaskDeadlineRepository::class,
            Task\TaskEventPublisher::class => OutboxTaskEventPublisher::class,
            Task\TaskStateMachine::class => TaskStateMachine::class,
            ChecklistRepository::class => Pg\PgChecklistRepository::class,
            TimerRepository::class => Pg\PgTimerRepository::class,
            PerformanceRepository::class => Pg\PgPerformanceRepository::class,
            PlanningRepository::class => Pg\PgPlanningRepository::class,
            ProjectRecords::class => ProjectRecordsAdapter::class,
            TasksVerticalRegistry::class => RegisterVerticalTaskTypeAction::class,
        ] as $port => $adapter) {
            $this->app->bind($port, $adapter);
        }
        foreach ([WakeupTypeRegistry::DueReminder, WakeupTypeRegistry::OverdueEscalation] as $type) {
            $key = TaskDeadlineWakeupHandler::class.':'.$type->value;
            $this->app->bind($key, fn ($app): TaskDeadlineWakeupHandler =>
                $app->makeWith(TaskDeadlineWakeupHandler::class, ['type' => $type]));
            $this->app->tag($key, WakeupAndViewsServiceProvider::HANDLERS);
        }
        $this->app->tag(ReconcileTaskPerformanceWakeupHandler::class, WakeupAndViewsServiceProvider::HANDLERS);
    }

    public function boot(TenantSqlGuard $tenant, SqlGuardChain $guards): void
    {
        $tables = [
            'tsk_task_types', 'tsk_stages', 'tsk_sprints', 'tsk_task_targets', 'tsk_task_watchers',
            'tsk_time_logs',
        ];
        foreach (TaskTable::cases() as $table) {
            array_push($tables, ...$table->names());
        }
        foreach (['tenant', 'tenant_queue'] as $connection) {
            $this->registerTaskGuards($tenant, $guards, $connection, $tables);
        }
        TasksEndpointCatalog::registerCore($this->app->make(Router::class), $this->app);
    }

    /** @param list<string> $tables */
    private function registerTaskGuards(TenantSqlGuard $tenant, SqlGuardChain $guards, string $connection, array $tables): void
    {
        foreach ($tables as $table) {
            $tenant->register($connection, 'tasks', $table, 'company_id');
        }
        foreach (TaskTable::Tasks->names() as $table) {
            $guards->protectState($connection, 'tasks.'.$table, ['status']);
        }
    }
}
