<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Requests;

use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Company\Actions\ChangeCrmRecordAction;
use FlexCrm\Modules\Sales\Application\Company\Actions\CreateCrmRecordAction;
use FlexCrm\Modules\Sales\Application\Company\Actions\ReadCrmRecordsAction;
use FlexCrm\Modules\Sales\Application\Duplicate\Services\DuplicateMatcher;
use FlexCrm\Modules\Sales\Application\Merge\Services\EntityMergeService;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Presentation\Http\Resources\CrmRecordResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class CrmRecordRequest
{
    public function __construct(
        private CreateCrmRecordAction $create,
        private ChangeCrmRecordAction $change,
        private ReadCrmRecordsAction $read,
        private DuplicateMatcher $duplicates,
        private EntityMergeService $merge,
        private FieldPolicyEnforcer $fields,
    ) {}

    public function index(Request $request): Response
    {
        $type = $this->type($request);
        $after = $request->query('after');
        if ($after !== null && (!is_string($after) || preg_match(CrmRoutes::UUID_REGEX, $after) !== 1)) {
            throw SalesProblems::fromCode('validation_failed', 422, 'Invalid CRM page cursor.');
        }
        $results = $this->read->page($type, CrmRecordInput::fields($type), $after, $request->route('parent'));
        $data = array_map(fn (array $row): array => $this->resource($type, $row)->resolve($request), $results);

        return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'no-store']);
    }

    public function show(Request $request): Response
    {
        $type = $this->type($request);
        $result = $this->read->show($type, CrmRecordInput::fields($type), $request->route('id'), $request->route('parent'));

        return $this->json($type, $result, $request);
    }

    public function store(Request $request): Response
    {
        $type = $this->type($request);
        $parent = $request->route('parent');
        $input = CrmRecordInput::record($request, $type, patch: false);
        $idempotency = CrmRecordInput::idempotency($request, [
            'action' => 'create', 'type' => $type->value, 'parent' => $parent, 'input' => $input,
        ]);
        $result = $this->create->execute($type, CrmRecordInput::fields($type), $input, $parent, $idempotency);

        return $this->json($type, $result, $request, 201);
    }

    public function update(Request $request): Response
    {
        $type = $this->type($request);
        $id = (string) $request->route('id');
        $parent = $request->route('parent');
        $input = CrmRecordInput::record($request, $type, patch: true);
        $idempotency = CrmRecordInput::idempotency($request, [
            'action' => 'update', 'type' => $type->value, 'id' => $id, 'parent' => $parent, 'input' => $input,
        ]);
        $ifMatch = $request->header('If-Match');
        $expectedEtag = is_string($ifMatch) && trim($ifMatch) !== '' ? trim($ifMatch) : null;
        $result = $this->change->execute(
            $type,
            $id,
            CrmRecordInput::fields($type),
            $input,
            parentId: $parent,
            idempotency: $idempotency,
            expectedEtag: $expectedEtag,
        );

        return $this->json($type, $result, $request);
    }

    public function archive(Request $request): Response
    {
        $type = $this->type($request);
        $id = (string) $request->route('id');
        $parent = $request->route('parent');
        $idempotency = CrmRecordInput::idempotency($request, [
            'action' => 'archive', 'type' => $type->value, 'id' => $id, 'parent' => $parent,
        ]);
        $this->change->execute($type, $id, [], [], archive: true, parentId: $parent, idempotency: $idempotency);

        return new Response(status: 204);
    }

    public function checkDuplicates(Request $request): Response
    {
        $type = $this->type($request);

        return new JsonResponse(['data' => $this->duplicates->match($type, CrmRecordInput::duplicate($request, $type))],
            200, ['Cache-Control' => 'no-store']);
    }

    public function mergePreview(Request $request): Response
    {
        $type = $this->type($request);
        $input = CrmRecordInput::mergePreview($request);

        return new JsonResponse(
            ['data' => $this->merge->preview($type, $input['survivor_id'], $input['victim_id'])],
            200,
            ['Cache-Control' => 'no-store'],
        );
    }

    public function merge(Request $request): Response
    {
        $type = $this->type($request);
        $input = CrmRecordInput::merge($request, $type);
        $payload = [
            'action' => 'merge', 'type' => $type->value,
            'survivor_id' => $input['survivor_id'], 'victim_id' => $input['victim_id'],
        ];
        if ($input['expected_versions'] !== null) {
            $payload['expected_versions'] = $input['expected_versions'];
        }
        if ($input['selection'] !== []) {
            $payload['selection'] = $input['selection'];
        }
        $idempotency = CrmRecordInput::idempotency($request, $payload);
        $this->merge->merge(
            $type,
            $input['survivor_id'],
            $input['victim_id'],
            $idempotency,
            $input['expected_versions'],
            $input['selection'],
        );

        return new Response(status: 204);
    }

    private function type(Request $request): RecordType
    {
        return RecordType::from($request->route('crmType'));
    }

    /** @param array{record: array<string, mixed>, policy: \FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy} $result */
    private function json(RecordType $type, array $result, Request $request, int $status = 200): JsonResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        if ($type === RecordType::Stage) {
            $headers['ETag'] = ChangeCrmRecordAction::stageEtag($result['record']);
        }

        return new JsonResponse(['data' => $this->resource($type, $result)->resolve($request)], $status, $headers);
    }

    /** @param array{record: array<string, mixed>, policy: \FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy} $result */
    private function resource(RecordType $type, array $result): CrmRecordResource
    {
        return new CrmRecordResource($result['record'], $type, $result['policy'], $this->fields);
    }
}
