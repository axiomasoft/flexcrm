<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Presentation\Http\Controllers;

use FlexCrm\Modules\Sales\Application\Activity\Services\ManageActivities;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ActivityController
{
    private const array DATE = ['date_format:Y-m-d\\TH:i:sP,Y-m-d\\TH:i:s.uP,Y-m-d\\TH:i:s\\Z,Y-m-d\\TH:i:s.u\\Z'];

    public function __construct(private ManageActivities $activities) {}

    public function index(Request $request): JsonResponse
    {
        $query = CrmEndpointInput::validate($request->query(), [
            'after' => ['sometimes', 'uuid'],
            'status' => ['sometimes', 'in:planned,done,canceled,missed'],
            'due_from' => ['sometimes', ...self::DATE],
            'due_until' => ['sometimes', ...self::DATE],
            'owner_id' => ['sometimes', 'uuid'],
            'target_type' => ['sometimes', 'in:company,contact,request,lead,deal'],
            'target_id' => ['sometimes', 'uuid'],
        ]);
        $filters = array_filter([
            'status' => $query['status'] ?? null,
            'due_from' => $query['due_from'] ?? null,
            'due_until' => $query['due_until'] ?? null,
            'owner_id' => isset($query['owner_id']) ? strtolower($query['owner_id']) : null,
            'target_type' => $query['target_type'] ?? null,
            'target_id' => isset($query['target_id']) ? strtolower($query['target_id']) : null,
        ], static fn (mixed $v): bool => $v !== null);

        return CrmEndpointInput::json($this->activities->page($query['after'] ?? null, $filters));
    }

    public function show(string $id): JsonResponse
    {
        $result = $this->activities->readWithEtag(strtolower($id));

        return CrmEndpointInput::json($result['data'])->header('ETag', $result['etag']);
    }

    public function update(Request $request, string $id): Response
    {
        $input = CrmEndpointInput::body($request, [
            'activity_type' => ['sometimes', 'in:email,call,meeting'], 'status' => ['sometimes', 'in:planned,done,canceled,missed'],
            'direction' => ['sometimes', 'in:in,out'], 'subject' => ['sometimes', 'required', 'string', 'max:255'],
            'body' => ['sometimes', 'nullable', 'string', 'max:12000'], 'occurred_at' => ['sometimes', ...self::DATE],
            'starts_at' => ['sometimes', 'nullable', ...self::DATE], 'ends_at' => ['sometimes', 'nullable', ...self::DATE],
            'email_meta' => ['sometimes', 'array:message_id'], 'email_meta.message_id' => ['required_with:email_meta', 'string', 'max:998'],
            'targets' => ['sometimes', 'required', 'array', 'list', 'max:50'],
            'targets.*' => ['required', 'array:entity_type,entity_id,is_primary'],
            'targets.*.entity_type' => ['required', 'in:company,contact,request,lead,deal'],
            'targets.*.entity_id' => ['required', 'uuid'], 'targets.*.is_primary' => ['sometimes', 'boolean'],
        ]);
        if ($input === []) {
            throw SalesProblems::invalidInput();
        }
        if (isset($input['targets'])) {
            $targets = [];
            foreach ($input['targets'] as $target) {
                $target['entity_id'] = strtolower($target['entity_id']);
                $key = $target['entity_type'].':'.$target['entity_id'];
                if (isset($targets[$key])) {
                    throw SalesProblems::invalidInput();
                }
                $targets[$key] = [
                    'entity_type' => $target['entity_type'], 'entity_id' => $target['entity_id'],
                    'is_primary' => (bool) ($target['is_primary'] ?? false),
                ];
            }
            ksort($targets);
            $input['targets'] = array_values($targets);
        }

        $ifMatch = $request->header('If-Match');
        $ifMatch = is_string($ifMatch) && trim($ifMatch) !== '' ? trim($ifMatch) : null;

        $result = $this->activities->writeWithEtag(
            strtolower($id),
            $input,
            CrmEndpointInput::command($request, [$id, $input]),
            false,
            $ifMatch,
        );

        return CrmEndpointInput::json($result['data'])->header('ETag', $result['etag']);
    }

    public function delete(Request $request, string $id): Response
    {
        CrmEndpointInput::body($request, []);
        $this->activities->write(strtolower($id), [], CrmEndpointInput::command($request, [$id]), true);

        return new Response(status: 204);
    }
}
