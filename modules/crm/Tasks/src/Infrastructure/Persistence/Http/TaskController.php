<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Tasks\Application\Kpi\Actions\ReadTaskPerformanceAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\CreateTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\DeleteTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\ListTasksAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\ReadTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\UpdateTaskAction;
use FlexCrm\Modules\Tasks\Application\TimeLog\Actions\StartTimerAction;
use FlexCrm\Modules\Tasks\Application\TimeLog\Actions\StopTimerAction;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class TaskController
{
    #[RequiresPermission('tsk.task.view')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function index(Request $request, ListTasksAction $action): JsonResponse
    {
        return TaskRequest::json($action->execute(TaskRequest::after($request)));
    }

    #[RequiresPermission('tsk.task.view')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function show(string $id, ReadTaskAction $action): JsonResponse
    {
        return TaskRequest::json($action->execute(strtolower($id)));
    }

    #[RequiresPermission('tsk.task.create')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function store(Request $request, CreateTaskAction $action): JsonResponse
    {
        $fields = TaskRequest::input($request, [
            'title' => ['required', 'string', 'max:255'],
            'assignee_id' => ['sometimes', 'uuid'],
        ] + self::taskRules());

        return TaskRequest::json($action->execute($fields), 201);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function update(Request $request, string $id, UpdateTaskAction $action): JsonResponse
    {
        $fields = TaskRequest::input($request, ['version' => ['required', 'integer', 'min:1']] + self::taskRules());
        $version = (int) $fields['version'];
        unset($fields['version']);
        if ($fields === []) {
            throw TaskRequest::invalid();
        }

        return TaskRequest::json($action->execute(strtolower($id), $version, $fields));
    }

    #[RequiresPermission('tsk.task.delete')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function destroy(Request $request, string $id, DeleteTaskAction $action): Response
    {
        $input = TaskRequest::input($request, ['version' => ['required', 'integer', 'min:1']]);
        $action->execute(strtolower($id), (int) $input['version']);

        return new Response(status: 204);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function start(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Start, $action);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function pause(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Pause, $action);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function resume(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Resume, $action);
    }

    #[RequiresPermission('tsk.task.submit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function submit(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Submit, $action);
    }

    #[RequiresPermission('tsk.task.accept')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function accept(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Accept, $action);
    }

    #[RequiresPermission('tsk.task.accept')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function reject(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Reject, $action);
    }

    #[RequiresPermission('tsk.task.complete')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function complete(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Complete, $action);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function cancel(Request $request, string $id, TransitionTaskAction $action): JsonResponse
    {
        return $this->transition($request, $id, TaskTransition::Cancel, $action);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function startTimer(Request $request, string $id, StartTimerAction $action): JsonResponse
    {
        $input = TaskRequest::input($request, ['auto_stop_previous' => ['sometimes', 'boolean']]);
        $timer = $action->execute(strtolower($id), (bool) ($input['auto_stop_previous'] ?? false));

        return TaskRequest::json([
            'id' => $timer->id,
            'task_id' => $timer->taskId,
            'started_at' => $timer->startedAt->format('Y-m-d\TH:i:s.uP'),
        ], 201);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function stopTimer(Request $request, string $id, StopTimerAction $action): JsonResponse
    {
        TaskRequest::input($request, []);

        return TaskRequest::json($action->execute(strtolower($id)), 201);
    }

    #[RequiresPermission('tsk.task.view')]
    #[RequiresEntitlement('tasks.recurrence_dependencies_kpi')]
    public function kpiPerformance(Request $request, ReadTaskPerformanceAction $action): JsonResponse
    {
        $from = $request->query('from');
        $through = $request->query('through');
        if (($from !== null && !is_string($from)) || ($through !== null && !is_string($through))) {
            throw TaskRequest::invalid();
        }

        return TaskRequest::json($action->execute($from, $through));
    }

    private function transition(Request $request, string $id, TaskTransition $transition, TransitionTaskAction $action): JsonResponse
    {
        $rules = ['version' => ['sometimes', 'integer', 'min:1']];
        if ($transition === TaskTransition::Reject) {
            $rules['reject_reason'] = ['required', 'string', 'max:2000'];
        }
        $input = TaskRequest::input($request, $rules);

        return TaskRequest::json($action->execute(
            strtolower($id),
            $transition,
            $input['reject_reason'] ?? null,
            isset($input['version']) ? (int) $input['version'] : null,
        ));
    }

    /** @return array<string, list<string>> */
    private static function taskRules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'project_id' => ['sometimes', 'nullable', 'uuid'],
            'stage_id' => ['sometimes', 'nullable', 'uuid'],
            'sprint_id' => ['sometimes', 'nullable', 'uuid'],
            'task_type_id' => ['sometimes', 'nullable', 'uuid'],
            'parent_task_id' => ['sometimes', 'nullable', 'uuid'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'requires_acceptance' => ['sometimes', 'boolean'],
            'due_at' => ['sometimes', 'nullable', 'date_format:Y-m-d\\TH:i:sP'],
            'custom_data' => ['sometimes', 'array'],
        ];
    }
}
