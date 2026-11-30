<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Presentation\Http\Controllers;

use FlexCrm\Modules\AccessControl\Application\RoleAdministrationService;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessHttp;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessInput;
use FlexCrm\Modules\AccessControl\Presentation\Http\Requests\AccessRequestReader;
use FlexCrm\Modules\AccessControl\Presentation\Http\Resources\AccessResource;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AssignmentController
{
    public function __construct(
        private RoleAdministrationService $roles,
        private AccessHttp $http,
        private FieldPolicyEnforcerPort $fields,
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

    public function store(Request $request): Response
    {
        $input = AccessInput::mutation($request, 'grant');
        $auth = $this->roles->authorizeChange('grant');

        return AccessResource::command($this->roles->change($auth, $this->http->command($request, $auth), 'grant', $input['role_id'], $input));
    }

    public function destroy(Request $request): Response
    {
        AccessInput::mutation($request, 'revoke');
        $id = AccessRequestReader::id($request->query('assignment_id'));
        $auth = $this->roles->authorizeChange('revoke');

        return AccessResource::command($this->roles->change($auth, $this->http->command($request, $auth), 'revoke', $id, []));
    }
}
