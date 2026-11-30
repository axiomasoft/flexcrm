<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application\Actions;

use FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;

final readonly class ListRolesAction
{
    public function __construct(
        private AccessPipelinePort $pipeline,
        private RoleRepositoryPort $roles,
    ) {}

    /** @param list<string> $fields */
    public function execute(array $fields, ?string $id = null): array
    {
        $auth = $this->pipeline->prepare('access.role.view', $fields);

        return $this->pipeline->execute($auth, function (object $db) use ($auth, $id): array {
            if ($id === null) {
                return [
                    'roles' => $this->roles->listRoles($db, $auth->companyId),
                    'policy' => $auth->fields,
                ];
            }
            $role = $this->roles->findRole($db, $auth->companyId, $id, false);

            return [
                'role' => $role,
                'permissions' => array_values($this->roles->matrix($db, $role->id)),
                'policy' => $auth->fields,
            ];
        });
    }
}
