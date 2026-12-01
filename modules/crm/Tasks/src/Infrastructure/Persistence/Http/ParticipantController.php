<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Tasks\Application\Checklist\Actions\AddChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Checklist\Actions\RemoveChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Checklist\Actions\ToggleChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\AddCoassigneeAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\RemoveCoassigneeAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\SetTaskWatcherAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ParticipantController
{
    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function addCoassignee(Request $request, string $id, AddCoassigneeAction $action): JsonResponse
    {
        $input = TaskRequest::input($request, ['user_id' => ['required', 'uuid']]);
        $created = $action->execute(strtolower($id), $input['user_id']);

        return TaskRequest::json($input, $created ? 201 : 200);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function removeCoassignee(string $id, string $user, RemoveCoassigneeAction $action): Response
    {
        $action->execute(strtolower($id), strtolower($user));

        return new Response(status: 204);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function addWatcher(Request $request, string $id, SetTaskWatcherAction $action): JsonResponse
    {
        $input = TaskRequest::input($request, ['user_id' => ['required', 'uuid']]);
        $action->execute(strtolower($id), $input['user_id'], true);

        return TaskRequest::json($input, 201);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function removeWatcher(string $id, string $user, SetTaskWatcherAction $action): Response
    {
        $action->execute(strtolower($id), strtolower($user), false);

        return new Response(status: 204);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function addChecklistItem(Request $request, string $id, AddChecklistItemAction $action): JsonResponse
    {
        $input = TaskRequest::input($request, [
            'title' => ['required', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'between:0,2147483647'],
        ]);

        return TaskRequest::json([
            'id' => $action->execute(strtolower($id), $input['title'], (int) ($input['sort_order'] ?? 0)),
        ], 201);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function toggleChecklistItem(Request $request, string $id, string $item, ToggleChecklistItemAction $action): JsonResponse
    {
        $input = TaskRequest::input($request, ['is_completed' => ['sometimes', 'boolean']]);
        $item = strtolower($item);
        $completed = isset($input['is_completed']) ? (bool) $input['is_completed'] : null;

        return TaskRequest::json([
            'id' => $item,
            'is_completed' => $action->execute(strtolower($id), $item, $completed),
        ]);
    }

    #[RequiresPermission('tsk.task.edit')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function removeChecklistItem(string $id, string $item, RemoveChecklistItemAction $action): Response
    {
        $action->execute(strtolower($id), strtolower($item));

        return new Response(status: 204);
    }
}
