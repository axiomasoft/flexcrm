<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Application\Services\RoleMutationCoordinator;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Infrastructure\Repositories\ExplainObjectAccessRepository;

final readonly class PreviewAssignmentChangeAction
{
    public function __construct(
        private AccessPipeline $pipeline,
        private RoleMutationCoordinator $coordinator,
        private RoleRepository $roles,
        private ExplainObjectAccessRepository $repository,
    ) {}

    public function authorize(): PreparedAuthorization
    {
        $auth = $this->pipeline->prepare('access.assignment.manage', ['id', 'principal_id', 'role_id', 'department_id', 'remaining'], input: []);
        $roles = $this->pipeline->prepare('access.role.view', ['id']);
        if (!$roles->fields->mode('id')->covers(FieldPolicyMode::ReadOnly) || $roles->activeRoleId !== $auth->activeRoleId
            || $roles->roleRevision !== $auth->roleRevision || $roles->companyId !== $auth->companyId) {
            throw AccessControlProblems::fromCode('authorization_denied', 403);
        }

        return $auth;
    }

    public function execute(
        PreparedAuthorization $auth, array $permissions, string $user, string $role, string $change,
        ?string $department, bool $isDefault, ?string $expected,
    ): array {
        $state = $this->pipeline->execute($auth, function (object $db) use ($auth, $role): array {
            $target = $this->repository->role($db, $auth, $role);
            return [
                'actor' => $this->repository->role($db, $auth, $auth->activeRoleId),
                'target' => $target, 'ceiling' => $target->scope_ceiling,
                'matrix' => $this->roles->matrix($db, $role),
                'actor_matrix' => $this->roles->matrix($db, $auth->activeRoleId),
            ];
        });
        $this->coordinator->assertPreviewAllowed($auth, $change, $state);

        return $this->pipeline->execute($auth, function (object $db) use ($auth, $permissions, $role, $state, $user, $change, $department, $isDefault, $expected): array {
            $target = $this->repository->role($db, $auth, $role);
            if ($target != $state['target']) {
                throw AccessControlProblems::fromCode('authorization_changed', 409);
            }
            $visibility = $this->repository->admit($db, $auth, $user, $department, $permissions);
            $result = $this->repository->forecast($db, $auth, $visibility, $change, $user, $target, $department, $isDefault);
            if ($expected !== null && !hash_equals($result['ifMatch'], $expected)) {
                throw AccessControlProblems::fromCode('assignment_changed', 412);
            }
            if (!$auth->fields->mode('remaining')->covers(FieldPolicyMode::ReadOnly)) {
                unset($result['remaining']);
            }

            return $result;
        });
    }
}
