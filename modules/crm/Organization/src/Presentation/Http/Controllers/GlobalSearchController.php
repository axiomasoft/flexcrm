<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Controllers;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\GlobalSearchScaffoldService;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgHttpContext;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRead;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgRequest;
use FlexCrm\Modules\Organization\Presentation\Http\Resources\OrgResource;
use FlexCrm\Modules\Organization\Presentation\Http\Support\OpaqueCursorCodec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class GlobalSearchController
{
    private const array CAPABILITIES = [
        'company' => 'org.company.view', 'department' => 'org.department.view', 'user' => 'org.member.view',
    ];

    public function __construct(
        private OrgHttpContext $context,
        private GlobalSearchScaffoldService $search,
        private OpaqueCursorCodec $cursors,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $actor = $this->context->actor($request);
        $input = $request->query->all();
        $limit = OrgRequest::limit($request, 20, 50);
        $query = is_string($input['q'] ?? null) ? trim($input['q']) : '';
        if (!mb_check_encoding($query, 'UTF-8') || mb_strlen($query) < 2 || mb_strlen($query) > 128 || str_contains($query, "\0")) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        $field = $input['field'] ?? 'display_name';
        if (!is_string($field) || isset($input['fields']) || array_diff(array_keys($input), ['q', 'field', 'types', 'cursor', 'limit']) !== []) {
            throw OrganizationProblems::fromCode('invalid_query_field', 400);
        }
        $providers = $this->search->providers();
        $rawTypes = $input['types'] ?? implode(',', array_keys($providers));
        $types = is_string($rawTypes) ? array_unique(explode(',', $rawTypes)) : [''];
        if (array_diff($types, array_keys($providers)) !== []) {
            throw OrganizationProblems::fromCode('validation_failed', 422);
        }
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        $selected = array_filter($providers, static fn (string $type): bool => in_array($type, $types, true)
            && $proof->allows(self::CAPABILITIES[$type] ?? 'search.'.$type.'.view'), ARRAY_FILTER_USE_KEY);
        sort($types, SORT_STRING);
        $scope = OrgRead::cursorScope($request, $actor, 'search:'.hash('sha256', json_encode([$query, $types, $field], JSON_THROW_ON_ERROR)));
        $cursor = $this->cursors->decode($input['cursor'] ?? null, $scope);
        $rows = $this->search->search($actor, $query, $field, $selected, $cursor, $limit);
        $page = $this->cursors->page($rows, $limit, $scope, $cursor, static fn (array $row): array => [$row['type'], $row['id']]);
        $page['data'] = array_map(static fn (array $row): array => (new OrgResource($row, OrgResource::SEARCH))->resolve($request), $page['data']);

        return new JsonResponse($page);
    }
}
