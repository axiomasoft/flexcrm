<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Tasks\Application\Project\Services\PlanningRecordService;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PlanningController
{
    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function listProjects(Request $request, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->page(PlanningResource::Project, TaskRequest::after($request)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function showProject(string $id, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->read(PlanningResource::Project, strtolower($id)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function createProject(Request $request, PlanningRecordService $service): JsonResponse
    {
        return $this->createFor($request, PlanningResource::Project, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function updateProject(Request $request, string $id, PlanningRecordService $service): Response
    {
        return $this->updateFor($request, $id, PlanningResource::Project, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function deleteProject(string $id, PlanningRecordService $service): Response
    {
        return $this->deleteFor($id, PlanningResource::Project, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function listStages(Request $request, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->page(PlanningResource::Stage, TaskRequest::after($request)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function showStage(string $id, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->read(PlanningResource::Stage, strtolower($id)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function createStage(Request $request, PlanningRecordService $service): JsonResponse
    {
        return $this->createFor($request, PlanningResource::Stage, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function updateStage(Request $request, string $id, PlanningRecordService $service): Response
    {
        return $this->updateFor($request, $id, PlanningResource::Stage, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function deleteStage(string $id, PlanningRecordService $service): Response
    {
        return $this->deleteFor($id, PlanningResource::Stage, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function listSprints(Request $request, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->page(PlanningResource::Sprint, TaskRequest::after($request)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function showSprint(string $id, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->read(PlanningResource::Sprint, strtolower($id)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function createSprint(Request $request, PlanningRecordService $service): JsonResponse
    {
        return $this->createFor($request, PlanningResource::Sprint, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function updateSprint(Request $request, string $id, PlanningRecordService $service): Response
    {
        return $this->updateFor($request, $id, PlanningResource::Sprint, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function deleteSprint(string $id, PlanningRecordService $service): Response
    {
        return $this->deleteFor($id, PlanningResource::Sprint, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function listTaskTypes(Request $request, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->page(PlanningResource::TaskType, TaskRequest::after($request)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function showTaskType(string $id, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json($service->read(PlanningResource::TaskType, strtolower($id)));
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function createTaskType(Request $request, PlanningRecordService $service): JsonResponse
    {
        return $this->createFor($request, PlanningResource::TaskType, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function updateTaskType(Request $request, string $id, PlanningRecordService $service): Response
    {
        return $this->updateFor($request, $id, PlanningResource::TaskType, $service);
    }

    #[RequiresPermission('tsk.project.manage')]
    #[RequiresEntitlement('tasks.processes.enabled')]
    public function deleteTaskType(string $id, PlanningRecordService $service): Response
    {
        return $this->deleteFor($id, PlanningResource::TaskType, $service);
    }

    private function createFor(Request $request, PlanningResource $type, PlanningRecordService $service): JsonResponse
    {
        return TaskRequest::json(['id' => $service->create($type, self::input($request, $type, create: true))], 201);
    }

    private function updateFor(Request $request, string $id, PlanningResource $type, PlanningRecordService $service): Response
    {
        $service->update($type, strtolower($id), self::input($request, $type, create: false));

        return new Response(status: 204);
    }

    private function deleteFor(string $id, PlanningResource $type, PlanningRecordService $service): Response
    {
        $service->delete($type, strtolower($id));

        return new Response(status: 204);
    }

    /** @return array<string, mixed> */
    private static function input(Request $request, PlanningResource $type, bool $create): array
    {
        $name = ['required', 'string', 'max:255'];
        $uuid = ['nullable', 'uuid'];
        $flag = ['boolean'];
        $date = ['date_format:Y-m-d\\TH:i:sP'];
        $rules = match ($type) {
            PlanningResource::Project => [
                'code' => ['regex:/\A[A-Z0-9_-]{2,16}\z/'], 'name' => $name, 'description' => ['nullable', 'string', 'max:12000'],
                'owner_id' => $uuid, 'department_id' => $uuid, 'group_id' => $uuid, 'default_task_type_id' => $uuid,
                'auto_schedule_dag' => $flag, 'status' => ['in:active,archived'],
            ],
            PlanningResource::Stage => [
                'project_id' => ['uuid'], 'task_type_id' => $uuid, 'name' => $name,
                'auto_status' => ['nullable', 'in:open,in_progress,waiting,review,done,cancelled'],
                'required_field_keys' => ['array', 'list', 'max:100'], 'sort_order' => ['integer', 'between:0,2147483647'],
                'wip_limit' => ['nullable', 'integer', 'between:1,2147483647'],
            ],
            PlanningResource::Sprint => [
                'project_id' => ['uuid'], 'name' => $name, 'goal' => ['nullable', 'string', 'max:4000'],
                'status' => ['in:planned,active,closed'], 'starts_at' => $date, 'ends_at' => $date,
            ],
            PlanningResource::TaskType => [
                'slug' => ['regex:/\A[a-z][a-z0-9_-]{0,62}\z/'], 'parent_type_id' => $uuid,
                'requires_acceptance' => $flag, 'is_archived' => $flag,
            ],
        };
        $required = match ($type) {
            PlanningResource::Project => ['name', 'code'],
            PlanningResource::Stage => ['name', 'project_id'],
            PlanningResource::Sprint => ['name', 'project_id', 'starts_at', 'ends_at'],
            PlanningResource::TaskType => ['slug'],
        };
        if (!$create) {
            unset($rules['project_id']);
        }
        foreach ($rules as $field => $rule) {
            $rules[$field] = [$create && in_array($field, $required, true) ? 'required' : 'sometimes', ...$rule];
        }
        $input = TaskRequest::input($request, $rules);
        if ($input === []) {
            throw TaskRequest::invalid();
        }
        foreach ($input['required_field_keys'] ?? [] as $key) {
            if (!is_string($key) || preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $key) !== 1) {
                throw TaskRequest::invalid();
            }
        }

        return $input;
    }
}
