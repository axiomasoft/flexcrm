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

final readonly class RoleController
{
    public function __construct(
        private RoleAdministrationService $roles,
        private AccessHttp $http,
        private FieldPolicyEnforcerPort $fields,
    ) {}

    public function index(): Response
    {
        $result = $this->roles->roles(AccessResource::ROLE_FIELDS);

        return AccessResource::json(['data' => array_map(
            fn (object $role): array => $this->fields->projectRead($result['policy'], AccessResource::role($role)),
            $result['roles'],
        )]);
    }

    public function show(string $id): Response
    {
        $record = $this->roles->roles(AccessResource::ROLE_DETAIL_FIELDS, AccessRequestReader::id($id));

        return AccessResource::json($this->fields->projectRead($record['policy'], AccessResource::role($record['role']) + [
            'permissions' => array_map(AccessResource::permission(...), $record['permissions']),
        ]));
    }

    public function clone(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, 'clone');
    }

    public function permissions(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, 'permissions');
    }

    public function archive(Request $request, string $id): Response
    {
        return $this->mutate($request, $id, 'archive');
    }

    private function mutate(Request $request, string $id, string $operation): Response
    {
        $input = AccessInput::mutation($request, $operation);
        $auth = $this->roles->authorizeChange($operation);

        return AccessResource::command($this->roles->change($auth, $this->http->command($request, $auth), $operation, AccessRequestReader::id($id), $input));
    }
}
