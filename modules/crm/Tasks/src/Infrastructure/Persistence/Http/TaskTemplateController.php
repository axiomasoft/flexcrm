<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Http;

use DateMalformedStringException;
use DateTimeImmutable;
use FlexChassis\Kernel\Entitlements\RequiresEntitlement;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Template\Actions\InstantiateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

#[RequiresEntitlement(TaskAccess::FEATURE)]
final class TaskTemplateController
{
    #[RequiresPermission(TaskTemplateService::PERMISSION)]
    public function store(Request $request, TaskTemplateService $templates): JsonResponse
    {
        $fields = TaskRequest::input($request, self::rules());

        return TaskRequest::json(['id' => $templates->create($fields['title'], new TaskTemplateTree($fields['nodes']))], 201);
    }

    #[RequiresPermission(TaskTemplateService::PERMISSION)]
    public function show(string $id, TaskTemplateService $templates): JsonResponse
    {
        return TaskRequest::json($templates->read(strtolower($id)));
    }

    #[RequiresPermission(TaskTemplateService::PERMISSION)]
    public function update(Request $request, string $id, TaskTemplateService $templates): Response
    {
        $fields = TaskRequest::input($request, self::rules() + ['version' => ['required', 'integer', 'min:1']]);
        $templates->replace(strtolower($id), (int) $fields['version'], $fields['title'], new TaskTemplateTree($fields['nodes']));

        return new Response(status: 204);
    }

    #[RequiresPermission(TaskTemplateService::PERMISSION)]
    public function destroy(Request $request, string $id, TaskTemplateService $templates): Response
    {
        TaskRequest::input($request, []);
        $templates->archive(strtolower($id));

        return new Response(status: 204);
    }

    #[RequiresPermission(TaskTemplateService::PERMISSION)]
    public function instantiate(Request $request, string $id, InstantiateTaskTemplateAction $action): JsonResponse
    {
        $fields = TaskRequest::input($request, [
            'project_id' => ['required', 'uuid'],
            'anchor_at' => ['required', 'string', 'max:32'],
        ]);

        $value = $fields['anchor_at'];
        if (!preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-](?:0[0-9]|1[0-9]|2[0-3]):[0-5][0-9])\z/', $value)) {
            throw TaskRequest::invalid();
        }
        try {
            $anchor = new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            throw TaskRequest::invalid();
        }
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw TaskRequest::invalid();
        }

        return TaskRequest::json($action->execute(strtolower($id), $fields['project_id'], $anchor), 201);
    }

    /** @return array<string, list<string>> */
    private static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'nodes' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'nodes.*' => ['required', 'array:node_key,parent_node_key,title,relative_start_offset_min,relative_due_offset_min,calendar_mode,intra_dependencies_json'],
            'nodes.*.node_key' => ['required', 'string', 'max:64'],
            'nodes.*.parent_node_key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'nodes.*.title' => ['required', 'string', 'max:255'],
            'nodes.*.relative_start_offset_min' => ['sometimes', 'integer'],
            'nodes.*.relative_due_offset_min' => ['sometimes', 'integer'],
            'nodes.*.calendar_mode' => ['sometimes', 'in:calendar,business'],
            'nodes.*.intra_dependencies_json' => ['sometimes', 'array', 'list', 'max:99'],
            'nodes.*.intra_dependencies_json.*' => ['required', 'array:predecessor_node_key,dependency_type,lag_minutes'],
            'nodes.*.intra_dependencies_json.*.predecessor_node_key' => ['required', 'string', 'max:64'],
            'nodes.*.intra_dependencies_json.*.dependency_type' => ['sometimes', 'in:FS,SS,FF,SF'],
            'nodes.*.intra_dependencies_json.*.lag_minutes' => ['sometimes', 'integer'],
        ];
    }
}
