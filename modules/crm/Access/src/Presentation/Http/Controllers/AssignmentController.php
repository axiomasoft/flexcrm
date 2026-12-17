<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Presentation\Http\Controllers;

use FlexCrm\Modules\Access\Application\Actions\PreviewAssignmentChangeAction;
use FlexCrm\Modules\Access\Application\RoleAdministrationService;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\Access\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\Access\Presentation\Http\Requests\AccessRequestReader;
use FlexCrm\Modules\Access\Presentation\Http\Resources\AccessResource;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AssignmentController
{
    public function __construct(
        private RoleAdministrationService $roles,
        private AccessHttp $http,
        private FieldPolicyEnforcer $fields,
        private PreviewAssignmentChangeAction $previewChange,
    ) {}

    public function index(Request $request): Response
    {
        $cursor = $request->query('cursor');
        $page = $this->roles->assignments(
            AccessResource::ASSIGNMENT_FIELDS,
            AccessRequestReader::limit($request),
            $cursor === null ? null : AccessRequestReader::id($cursor),
        );

        return AccessResource::json([
            'data' => array_map(fn (object $row): array => $this->fields->projectRead($page['policy'], AccessResource::assignment($row)), $page['data']),
            'next_cursor' => $page['next_cursor'],
        ]);
    }

    public function preview(Request $request): Response
    {
        $response = $this->http->handle($request, function () use ($request): Response {
            $data = get_object_vars(json_decode(AccessRequestReader::body($request), flags: JSON_THROW_ON_ERROR));
            AccessInput::keys($data, ['userId', 'roleId', 'scope', 'change'], ['expectedVersion', 'isDefault']);
            if (!in_array($data['change'], ['grant', 'revoke'], true)
                || (array_key_exists('isDefault', $data) && (!is_bool($data['isDefault']) || $data['change'] !== 'grant'))
                || (array_key_exists('expectedVersion', $data) && (!is_string($data['expectedVersion'])
                    || preg_match('/\A"assignment-[0-9a-f]{64}"\z/', $data['expectedVersion']) !== 1))) {
                throw AccessControlProblems::fromCode('validation_failed', 422);
            }
            $principal = AccessHttp::principal($request, AccessHttp::proof($request));
            $result = $this->previewChange->execute(
                $this->previewChange->authorize(), $principal[5],
                AccessRequestReader::id($data['userId']), AccessRequestReader::id($data['roleId']), $data['change'],
                $data['scope'] === 'company' ? null : AccessRequestReader::id($data['scope']),
                $data['isDefault'] ?? false, $data['expectedVersion'] ?? null,
            );

            return AccessResource::json($result)->header('ETag', $result['ifMatch']);
        });
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function store(Request $request): Response
    {
        $response = $this->http->handle($request, function () use ($request): Response {
            $input = AccessInput::mutation($request, 'grant');
            AccessHttp::principal($request, AccessHttp::proof($request));
            $auth = $this->previewChange->authorize();

            return AccessResource::command($this->roles->change($auth, $this->http->command($request, $auth), 'grant', $input['role_id'], $input));
        });
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    public function destroy(Request $request): Response
    {
        $response = $this->http->handle($request, function () use ($request): Response {
            AccessInput::mutation($request, 'revoke');
            $id = AccessRequestReader::id($request->query('assignment_id'));
            AccessHttp::principal($request, AccessHttp::proof($request));
            $auth = $this->previewChange->authorize();

            return AccessResource::command($this->roles->change($auth, $this->http->command($request, $auth), 'revoke', $id, []));
        });
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
