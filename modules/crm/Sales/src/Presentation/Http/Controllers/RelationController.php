<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use FlexCrm\Modules\Sales\Application\Relation\Actions\ManageRelations;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RelationController
{
    public function __construct(private ManageRelations $relations) {}

    public function index(Request $request): JsonResponse
    {
        $query = CrmEndpointInput::validate($request->query(), ['after' => ['sometimes', 'uuid']]);

        return CrmEndpointInput::json($this->relations->page($query['after'] ?? null));
    }

    public function show(string $id): JsonResponse
    {
        return CrmEndpointInput::json($this->relations->read(strtolower($id)));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $input = CrmEndpointInput::body($request, [
            'relation_type' => ['sometimes', 'regex:/\A[a-z][a-z0-9_.-]{0,63}\z/'],
            'source_type' => ['sometimes', 'in:company,contact,request,lead,deal'], 'source_id' => ['sometimes', 'uuid'],
            'target_type' => ['sometimes', 'in:company,contact,request,lead,deal'], 'target_id' => ['sometimes', 'uuid'],
            'metadata' => ['sometimes', 'array'],
        ]);
        if ($input === [] || isset($input['metadata']) && $input['metadata'] !== [] && array_is_list($input['metadata'])) {
            throw SalesProblems::invalidInput();
        }
        foreach (['source_id', 'target_id'] as $field) {
            if (isset($input[$field])) {
                $input[$field] = strtolower($input[$field]);
            }
        }

        return CrmEndpointInput::json($this->relations->write(strtolower($id), $input,
            CrmEndpointInput::command($request, [$id, $input]), false));
    }

    public function delete(Request $request, string $id): Response
    {
        CrmEndpointInput::body($request, []);
        $this->relations->write(strtolower($id), [], CrmEndpointInput::command($request, [$id]), true);

        return new Response(status: 204);
    }
}
