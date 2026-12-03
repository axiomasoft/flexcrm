<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Http;

use FlexCrm\Modules\Workflows\Application\Definition\Services\WorkflowCatalog;
use FlexCrm\Modules\Workflows\Application\Draft\Actions\SaveWorkflowDraftAction;
use FlexCrm\Modules\Workflows\Application\Publish\Actions\PublishWorkflowAction;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Modules\Workflows\Domain\Runtime\WorkflowRecord as Record;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class WorkflowCatalogController
{
    public function __construct(private WorkflowCatalog $catalog, private SaveWorkflowDraftAction $drafts, private PublishWorkflowAction $publish) {}

    public function index(Request $request, string $catalog): JsonResponse
    {
        return WorkflowRequest::json($this->catalog->read(Record::from('proc_'.$catalog), after: WorkflowRequest::after($request)));
    }

    public function show(string $catalog, string $id): JsonResponse
    {
        return WorkflowRequest::json($this->catalog->read(Record::from('proc_'.$catalog), strtolower($id)));
    }

    public function create(Request $request, string $catalog): JsonResponse
    {
        return $this->save($request, $catalog);
    }

    public function update(Request $request, string $catalog, string $id): JsonResponse
    {
        return $this->save($request, $catalog, strtolower($id));
    }

    public function delete(Request $request, string $catalog, string $id): Response
    {
        WorkflowRequest::input($request, []);
        $this->catalog->delete(Record::from('proc_'.$catalog), strtolower($id));

        return new Response(status: 204);
    }

    public function saveDraft(Request $request, string $id): JsonResponse
    {
        $input = WorkflowRequest::input($request, [
            'revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'graph' => ['required', 'array'], 'trigger' => ['sometimes', 'array'],
        ]);

        return WorkflowRequest::json($this->drafts->studio(strtolower($id), (int) $input['revision'], $input['graph'], $input['trigger'] ?? []));
    }

    public function install(Request $request, string $id): JsonResponse
    {
        $input = WorkflowRequest::input($request, [
            'definition_id' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
        ]);

        return WorkflowRequest::json($this->drafts->install(strtolower($id), strtolower($input['definition_id']), (int) $input['revision']), 201);
    }

    public function publish(Request $request, string $id): JsonResponse
    {
        $input = WorkflowRequest::input($request, ['revision' => ['required', 'integer', 'min:1', 'max:2147483647']]);

        return WorkflowRequest::json($this->publish->execute(strtolower($id), (int) $input['revision']));
    }

    private function save(Request $request, string $catalog, ?string $id = null): JsonResponse
    {
        $required = $id === null ? 'required' : 'sometimes';
        $rules = [
            'slug' => [$required, 'string', 'max:96'],
            'kind' => [$required, 'in:dag_workflow,task_approval,smart_process'],
        ] + match ($catalog) {
            'definitions' => ['is_active' => ['sometimes', 'boolean']],
            'templates' => ['blueprint' => [$required, 'array']],
            default => throw WorkflowsProblems::fromCode('WFL_NOT_FOUND', 404),
        };
        $values = WorkflowRequest::input($request, $rules);
        if (isset($values['is_active'])) {
            $values['is_active'] = (bool) $values['is_active'];
        }

        return WorkflowRequest::json($this->catalog->save(Record::from('proc_'.$catalog), $id, $values), $id === null ? 201 : 200);
    }
}
