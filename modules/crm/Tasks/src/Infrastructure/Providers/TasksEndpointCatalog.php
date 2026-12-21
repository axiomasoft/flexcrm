<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Providers;

use FlexChassis\Runtime\Http\OperationRouteRegistrar;
use FlexChassis\Kernel\Identifiers\UuidV7 as OperationId;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Tasks\Application\Actions\AcceptTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\AddTaskChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Actions\AddTaskCoassigneeAction;
use FlexCrm\Modules\Tasks\Application\Actions\AddTaskWatcherAction;
use FlexCrm\Modules\Tasks\Application\Actions\ApplyTaskScheduleAction;
use FlexCrm\Modules\Tasks\Application\Actions\CancelTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\CompleteTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateSprintAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskFromSourceAction;
use FlexCrm\Modules\Tasks\Application\Actions\PreviewTaskScheduleAction;
use FlexCrm\Modules\Tasks\Application\Actions\ReadTaskScheduleWindowAction;
use FlexCrm\Modules\Tasks\Application\Dtos\ApplyTaskScheduleInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskFromSourceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\PreviewTaskScheduleInput;
use FlexCrm\Modules\Tasks\Application\Dtos\ReadTaskSourceInput;
use FlexCrm\Modules\Tasks\Application\Queries\ReadTaskSourceQuery;
use FlexCrm\Modules\Tasks\Application\Queries\ListTaskResultAttemptsQuery;
use FlexCrm\Modules\Tasks\Application\Actions\CreateStageAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskTypeAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteSprintAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteStageAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskTypeAction;
use FlexCrm\Modules\Tasks\Application\Actions\PauseTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\RejectTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\RemoveTaskChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Actions\RemoveTaskCoassigneeAction;
use FlexCrm\Modules\Tasks\Application\Actions\RemoveTaskWatcherAction;
use FlexCrm\Modules\Tasks\Application\Actions\ResumeTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\StartTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\StartTaskTimerAction;
use FlexCrm\Modules\Tasks\Application\Actions\StopTaskTimerAction;
use FlexCrm\Modules\Tasks\Application\Actions\SubmitTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\ToggleTaskChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateSprintAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateStageAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskTypeAction;
use FlexCrm\Modules\Tasks\Application\Dtos\AddChecklistItemInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateSprintInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateStageInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskDependencyInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskTypeInput;
use FlexCrm\Modules\Tasks\Application\Dtos\DeletePlanningRecordInput;
use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskDependencyInput;
use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\GetPlanningRecordInput;
use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskKpiPerformanceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\GetTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\InstantiateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\ListPlanningRecordsInput;
use FlexCrm\Modules\Tasks\Application\Dtos\ListTasksInput;
use FlexCrm\Modules\Tasks\Application\Dtos\RemoveChecklistItemInput;
use FlexCrm\Modules\Tasks\Application\Dtos\RemoveTaskParticipantInput;
use FlexCrm\Modules\Tasks\Application\Dtos\StartTaskTimerInput;
use FlexCrm\Modules\Tasks\Application\Dtos\StopTaskTimerInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TaskParticipantInput;
use FlexCrm\Modules\Tasks\Application\Dtos\ToggleChecklistItemInput;
use FlexCrm\Modules\Tasks\Application\Dtos\TransitionTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateSprintInput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateStageInput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskInput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskTypeInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetSprintQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetStageQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskKpiPerformanceQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskRecurrenceQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskTemplateQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskTypeQuery;
use FlexCrm\Modules\Tasks\Application\Queries\ListSprintsQuery;
use FlexCrm\Modules\Tasks\Application\Queries\ListStagesQuery;
use FlexCrm\Modules\Tasks\Application\Queries\ListTasksQuery;
use FlexCrm\Modules\Tasks\Application\Queries\ListTaskTypesQuery;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http\TasksHttpBoundary;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\CreateTaskController;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\CreateTaskTemplateController;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\DeleteTaskController;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\InstantiateTaskTemplateController;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\ListTaskConfigurationController;
use FlexCrm\Modules\Tasks\Presentation\Http\Controllers\UpdateTaskController;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

final class TasksEndpointCatalog
{
    public static function registerCore(Router $router, Application $app): void
    {
        $readSpecs = [
            ['method' => 'GET', 'path' => '{id}/result-attempts', 'handler' => ListTaskResultAttemptsQuery::class, 'input' => GetTaskInput::class, 'operation_id' => 'tasks.task.result_attempts', 'where_uuid' => ['id'], 'from_route' => ['id' => 'id']],
            ['method' => 'GET', 'path' => 'tasks/{id}/source', 'handler' => ReadTaskSourceQuery::class, 'input' => ReadTaskSourceInput::class, 'operation_id' => 'tasks.task.read_source', 'where_uuid' => ['id'], 'from_route' => ['id' => 'id']],
            ['method' => 'GET', 'path' => 'tasks', 'handler' => ListTasksQuery::class, 'input' => ListTasksInput::class, 'operation_id' => 'tasks.task.list', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'tasks/{id}', 'handler' => GetTaskQuery::class, 'input' => GetTaskInput::class, 'operation_id' => 'tasks.task.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'GET', 'path' => 'kpi/performance', 'handler' => GetTaskKpiPerformanceQuery::class, 'input' => GetTaskKpiPerformanceInput::class, 'operation_id' => 'tasks.kpi.performance', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'stages', 'handler' => ListStagesQuery::class, 'input' => ListPlanningRecordsInput::class, 'operation_id' => 'tasks.stage.list', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'stages/{id}', 'handler' => GetStageQuery::class, 'input' => GetPlanningRecordInput::class, 'operation_id' => 'tasks.stage.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'GET', 'path' => 'sprints', 'handler' => ListSprintsQuery::class, 'input' => ListPlanningRecordsInput::class, 'operation_id' => 'tasks.sprint.list', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'sprints/{id}', 'handler' => GetSprintQuery::class, 'input' => GetPlanningRecordInput::class, 'operation_id' => 'tasks.sprint.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'GET', 'path' => 'task-types', 'handler' => ListTaskTypesQuery::class, 'input' => ListPlanningRecordsInput::class, 'operation_id' => 'tasks.task_type.list', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'task-types/{id}', 'handler' => GetTaskTypeQuery::class, 'input' => GetPlanningRecordInput::class, 'operation_id' => 'tasks.task_type.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
        ];

        $writeSpecs = [
            ['method' => 'POST', 'path' => 'tasks/from-source', 'handler' => CreateTaskFromSourceAction::class, 'input' => CreateTaskFromSourceInput::class, 'operation_id' => 'tasks.task.create_from_source', 'success_status' => 201],
            ['method' => 'POST', 'path' => 'tasks', 'handler' => CreateTaskController::class, 'input' => CreateTaskInput::class, 'operation_id' => 'tasks.task.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'tasks/{id}', 'handler' => UpdateTaskController::class, 'input' => UpdateTaskInput::class, 'operation_id' => 'tasks.task.update', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'tasks/{id}', 'handler' => DeleteTaskController::class, 'input' => DeleteTaskInput::class, 'operation_id' => 'tasks.task.delete', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/start', 'handler' => StartTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.start', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/pause', 'handler' => PauseTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.pause', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/resume', 'handler' => ResumeTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.resume', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/submit', 'handler' => SubmitTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.submit', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/accept', 'handler' => AcceptTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.accept', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/reject', 'handler' => RejectTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.reject', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/complete', 'handler' => CompleteTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.complete', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/cancel', 'handler' => CancelTaskAction::class, 'input' => TransitionTaskInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.task.cancel', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/timers/start', 'handler' => StartTaskTimerAction::class, 'input' => StartTaskTimerInput::class, 'operation_id' => 'tasks.timer.start', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/timers/stop', 'handler' => StopTaskTimerAction::class, 'input' => StopTaskTimerInput::class, 'operation_id' => 'tasks.timer.stop', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => 'stages', 'handler' => CreateStageAction::class, 'input' => CreateStageInput::class, 'operation_id' => 'tasks.stage.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'stages/{id}', 'handler' => UpdateStageAction::class, 'input' => UpdateStageInput::class, 'operation_id' => 'tasks.stage.update', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'stages/{id}', 'handler' => DeleteStageAction::class, 'input' => DeletePlanningRecordInput::class, 'operation_id' => 'tasks.stage.delete', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => 'sprints', 'handler' => CreateSprintAction::class, 'input' => CreateSprintInput::class, 'operation_id' => 'tasks.sprint.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'sprints/{id}', 'handler' => UpdateSprintAction::class, 'input' => UpdateSprintInput::class, 'operation_id' => 'tasks.sprint.update', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'sprints/{id}', 'handler' => DeleteSprintAction::class, 'input' => DeletePlanningRecordInput::class, 'operation_id' => 'tasks.sprint.delete', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => 'task-types', 'handler' => CreateTaskTypeAction::class, 'input' => CreateTaskTypeInput::class, 'operation_id' => 'tasks.task_type.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'task-types/{id}', 'handler' => UpdateTaskTypeAction::class, 'input' => UpdateTaskTypeInput::class, 'operation_id' => 'tasks.task_type.update', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'task-types/{id}', 'handler' => DeleteTaskTypeAction::class, 'input' => DeletePlanningRecordInput::class, 'operation_id' => 'tasks.task_type.delete', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/coassignees', 'handler' => AddTaskCoassigneeAction::class, 'input' => TaskParticipantInput::class, 'operation_id' => 'tasks.coassignee.add', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => '{id}/coassignees/{user}', 'handler' => RemoveTaskCoassigneeAction::class, 'input' => RemoveTaskParticipantInput::class, 'operation_id' => 'tasks.coassignee.remove', 'success_status' => 204, 'where_uuid' => ['id', 'user']],
            ['method' => 'POST', 'path' => '{id}/watchers', 'handler' => AddTaskWatcherAction::class, 'input' => TaskParticipantInput::class, 'operation_id' => 'tasks.watcher.add', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => '{id}/watchers/{user}', 'handler' => RemoveTaskWatcherAction::class, 'input' => RemoveTaskParticipantInput::class, 'operation_id' => 'tasks.watcher.remove', 'success_status' => 204, 'where_uuid' => ['id', 'user']],
            ['method' => 'POST', 'path' => '{id}/checklist', 'handler' => AddTaskChecklistItemAction::class, 'input' => AddChecklistItemInput::class, 'operation_id' => 'tasks.checklist.add', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/checklist/{item}/toggle', 'handler' => ToggleTaskChecklistItemAction::class, 'input' => ToggleChecklistItemInput::class, 'operation_id' => 'tasks.checklist.toggle', 'envelope_key' => 'data', 'where_uuid' => ['id', 'item']],
            ['method' => 'DELETE', 'path' => '{id}/checklist/{item}', 'handler' => RemoveTaskChecklistItemAction::class, 'input' => RemoveChecklistItemInput::class, 'operation_id' => 'tasks.checklist.remove', 'success_status' => 204, 'where_uuid' => ['id', 'item']],
        ];

        $contextFactory = self::contextFactory();

        $router->prefix('api/v1/tasks')
            ->middleware(['api', TasksHttpBoundary::class])
            ->group(static function (Router $group) use ($app, $readSpecs, $writeSpecs, $contextFactory): void {
                $group->middleware('throttle:api-read')->group(static function (Router $readGroup) use ($app, $readSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $readSpecs, $contextFactory, errorMapper: TasksHttpBoundary::project(...));
                });
                $group->middleware('throttle:api-write')->group(static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($writeGroup, $app, $writeSpecs, $contextFactory, errorMapper: TasksHttpBoundary::project(...));
                });
            });
    }

    public static function registerAdvanced(Router $router, Application $app): void
    {
        $readSpecs = [
            ['method' => 'GET', 'path' => 'schedule-window', 'handler' => ReadTaskScheduleWindowAction::class, 'input' => null, 'operation_id' => 'tasks.schedule.read_window', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'templates/{id}', 'handler' => GetTaskTemplateQuery::class, 'input' => GetTaskTemplateInput::class, 'operation_id' => 'tasks.template.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'GET', 'path' => 'recurrence/{id}', 'handler' => GetTaskRecurrenceQuery::class, 'input' => GetTaskRecurrenceInput::class, 'operation_id' => 'tasks.recurrence.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
        ];

        $writeSpecs = [
            ['method' => 'POST', 'path' => 'schedule/preview', 'handler' => PreviewTaskScheduleAction::class, 'input' => PreviewTaskScheduleInput::class, 'operation_id' => 'tasks.schedule.preview', 'envelope_key' => 'data'],
            ['method' => 'POST', 'path' => '{id}/schedule/apply', 'handler' => ApplyTaskScheduleAction::class, 'input' => ApplyTaskScheduleInput::class, 'from_route' => ['id' => 'id'], 'operation_id' => 'tasks.schedule.apply', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => '{id}/dependencies', 'handler' => CreateTaskDependencyAction::class, 'input' => CreateTaskDependencyInput::class, 'operation_id' => 'tasks.dependency.create', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => '{id}/dependencies/{successor}', 'handler' => DeleteTaskDependencyAction::class, 'input' => DeleteTaskDependencyInput::class, 'operation_id' => 'tasks.dependency.delete', 'success_status' => 204, 'where_uuid' => ['id', 'successor']],
            ['method' => 'POST', 'path' => 'templates', 'handler' => CreateTaskTemplateController::class, 'input' => CreateTaskTemplateInput::class, 'operation_id' => 'tasks.template.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'templates/{id}', 'handler' => UpdateTaskTemplateAction::class, 'input' => UpdateTaskTemplateInput::class, 'operation_id' => 'tasks.template.update', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'templates/{id}', 'handler' => DeleteTaskTemplateAction::class, 'input' => DeleteTaskTemplateInput::class, 'operation_id' => 'tasks.template.delete', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => 'templates/{id}/instantiate', 'handler' => InstantiateTaskTemplateController::class, 'input' => InstantiateTaskTemplateInput::class, 'operation_id' => 'tasks.template.instantiate', 'success_status' => 201, 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'POST', 'path' => 'recurrence', 'handler' => CreateTaskRecurrenceAction::class, 'input' => CreateTaskRecurrenceInput::class, 'operation_id' => 'tasks.recurrence.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'recurrence/{id}', 'handler' => UpdateTaskRecurrenceAction::class, 'input' => UpdateTaskRecurrenceInput::class, 'operation_id' => 'tasks.recurrence.update', 'envelope_key' => 'data', 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'recurrence/{id}', 'handler' => DeleteTaskRecurrenceAction::class, 'input' => DeleteTaskRecurrenceInput::class, 'operation_id' => 'tasks.recurrence.delete', 'success_status' => 204, 'where_uuid' => ['id']],
        ];

        $contextFactory = self::contextFactory();

        $router->prefix('api/v1/tasks')
            ->middleware(['api', TasksHttpBoundary::class])
            ->group(static function (Router $group) use ($app, $readSpecs, $writeSpecs, $contextFactory): void {
                $group->middleware('throttle:api-read')->group(static function (Router $readGroup) use ($app, $readSpecs, $contextFactory): void {
                    $readGroup->get('templates', [ListTaskConfigurationController::class, 'templates']);
                    $readGroup->get('recurrence', [ListTaskConfigurationController::class, 'recurrence']);
                    OperationRouteRegistrar::registerRoutes($readGroup, $app, $readSpecs, $contextFactory, errorMapper: TasksHttpBoundary::project(...));
                });
                $group->middleware('throttle:api-write')->group(static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory): void {
                    OperationRouteRegistrar::registerRoutes($writeGroup, $app, $writeSpecs, $contextFactory, errorMapper: TasksHttpBoundary::project(...));
                });
            });
    }

    /**
     * @return \Closure(Request, array<string, mixed>): OperationContext
     */
    private static function contextFactory(): \Closure
    {
        return static function (Request $request, array $spec): OperationContext {
            $key = $request->header('Idempotency-Key');
            $source = in_array($spec['operation_id'], ['tasks.task.create_from_source', 'tasks.task.read_source'], true);
            if ($source) {
                $keys = $request->headers->all('Idempotency-Key');
                if ($request->query->count() !== 0 || ($request->isMethod('GET') && $request->getContent() !== '')
                    || ($request->isMethod('POST') && (count($keys) !== 1 || !OperationContext::isValidIdempotencyKey($keys[0])))) {
                    throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'Invalid source request.');
                }
            }
            $result = in_array($spec['operation_id'], ['tasks.task.submit', 'tasks.task.accept', 'tasks.task.reject', 'tasks.task.cancel', 'tasks.task.result_attempts'], true);
            if ($result || $spec['input'] === TransitionTaskInput::class) {
                $keys = $request->headers->all('Idempotency-Key');
                $fields = array_keys($request->json()->all());
                $allowed = $result ? ['version', 'rejectReason', 'reject_reason', 'result', 'attemptNo', 'confirmCancelPending'] : ['version'];
                if (($request->isMethod('POST') && ($request->query->count() !== 0 || array_diff($fields, $allowed)
                    || (in_array('rejectReason', $fields, true) && in_array('reject_reason', $fields, true))
                    || count($keys) > 1 || ($keys !== [] && !OperationContext::isValidIdempotencyKey($keys[0]))))
                    || ($request->isMethod('GET') && $request->getContent() !== '')) {
                    throw new DomainProblem(ProblemCategory::Validation, 'protocol.invalid_input', 'Invalid task command.');
                }
            }
            if ($result || $source || $spec['input'] === TransitionTaskInput::class || ($spec['operation_id'] === 'tasks.task.create' && ($request->json()->has('project_id') || $request->json()->has('projectId')))) {
                $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
                if (!$proof instanceof AccessProof) {
                    throw new DomainProblem(ProblemCategory::Authorization, 'tasks.project_unavailable', 'Missing project authority.');
                }

                return new OperationContext(
                    accountId: UuidV7::fromString($proof->accountId()), activeCompanyId: UuidV7::fromString($proof->companyId()),
                    companyMode: 'scoped', visibleCompanyIds: [$proof->companyId()], actorUserId: UuidV7::fromString($proof->actorId()),
                    activeRoleId: UuidV7::fromString($proof->roleId()), orgScopeLtree: null, licensedAppSlots: [],
                    policyEpoch: $proof->policyEpoch(), operationId: UuidV7::fromString(OperationId::generate()),
                    idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                    traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
                    deadlineMonotonicNs: hrtime(true) + 5_000_000_000, channel: 'rest',
                );
            }
            $zero = UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new OperationContext(
                accountId: $zero,
                activeCompanyId: $zero,
                companyMode: 'company',
                visibleCompanyIds: [$zero->toString()],
                actorUserId: $zero,
                activeRoleId: null,
                orgScopeLtree: null,
                licensedAppSlots: [],
                policyEpoch: 1,
                operationId: $zero,
                idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                traceparent: (string) $request->header('traceparent', '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'),
                deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
                channel: 'rest',
            );
        };
    }
}
