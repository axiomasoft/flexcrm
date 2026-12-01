<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Tasks\Application\Dependency\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Actions\UnlinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

#[RequiresEntitlement(TaskDependencyService::FEATURE)]
final class TaskDependencyController
{
    #[RequiresPermission(TaskDependencyService::PERMISSION)]
    public function store(Request $request, string $id, LinkTaskDependencyAction $action): JsonResponse
    {
        $fields = TaskRequest::input($request, [
            'successor_task_id' => ['required', 'uuid'],
            'dependency_type' => ['required', 'in:FS,SS,FF,SF'],
            'lag_minutes' => ['sometimes', 'integer', 'between:-2147483648,2147483647'],
        ]);
        $edge = $action->execute(strtolower($id), $fields['successor_task_id'],
            DependencyType::from($fields['dependency_type']), (int) ($fields['lag_minutes'] ?? 0));

        return TaskRequest::json(['id' => $edge], 201);
    }

    #[RequiresPermission(TaskDependencyService::PERMISSION)]
    public function destroy(Request $request, string $id, string $successor, UnlinkTaskDependencyAction $action): Response
    {
        TaskRequest::input($request, []);
        $action->execute(strtolower($id), strtolower($successor));

        return new Response(status: 204);
    }
}
