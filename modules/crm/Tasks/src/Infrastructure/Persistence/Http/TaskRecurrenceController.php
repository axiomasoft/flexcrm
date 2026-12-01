<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

#[RequiresEntitlement(TaskDependencyService::FEATURE)]
final class TaskRecurrenceController
{
    #[RequiresPermission('tsk.task.create')]
    public function store(Request $request, RecurrenceRuleService $rules): JsonResponse
    {
        $fields = TaskRequest::input($request, [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'project_id' => ['sometimes', 'nullable', 'uuid'],
            'task_type_id' => ['sometimes', 'nullable', 'uuid'],
            'rfc5545_rrule' => ['required', 'string', 'max:2048'],
            'tz_name' => ['required', 'string', 'max:128'],
            'wall_time' => ['required', 'string', 'max:8'],
            'anchor_local_date' => ['required', 'date_format:Y-m-d'],
            'until_local_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'catchup_policy' => ['required', 'in:skip_missed,create_latest'],
        ]);

        return TaskRequest::json(['id' => $rules->create($fields), 'rule_version' => 1], 201);
    }

    #[RequiresPermission('tsk.task.view')]
    public function show(string $id, RecurrenceRuleService $rules): JsonResponse
    {
        return TaskRequest::json($rules->read(strtolower($id)));
    }

    #[RequiresPermission('tsk.task.edit')]
    public function update(Request $request, string $id, RecurrenceRuleService $rules): JsonResponse
    {
        $fields = TaskRequest::input($request, [
            'rule_version' => ['required', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:active,paused,archived'],
            'future_template' => ['sometimes', 'array:title,description', 'min:1'],
            'future_template.title' => ['sometimes', 'required', 'string', 'max:255'],
            'future_template.description' => ['sometimes', 'nullable', 'string', 'max:12000'],
        ]);
        $changes = ($fields['future_template'] ?? []) + array_intersect_key($fields, ['status' => true]);
        $version = $rules->update(strtolower($id), (int) $fields['rule_version'], $changes);

        return TaskRequest::json(['id' => strtolower($id), 'rule_version' => $version]);
    }

    #[RequiresPermission('tsk.task.edit')]
    public function destroy(Request $request, string $id, RecurrenceRuleService $rules): Response
    {
        $fields = TaskRequest::input($request, ['rule_version' => ['required', 'integer', 'min:1']]);
        $rules->update(strtolower($id), (int) $fields['rule_version'], ['status' => 'archived']);

        return new Response(status: 204);
    }
}
