<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

final readonly class GetRolePermissionsInput
{
    public function __construct(
        public string $roleId,
    ) {}
}

final readonly class RolePermissionMatrixItem
{
    /**
     * @param array<string, string> $flsOverrides
     * @param list<string> $allowedStageIds
     */
    public function __construct(
        public string $permissionKey,
        public string $dataScope,
        public array $flsOverrides,
        public array $allowedStageIds,
    ) {}
}

final readonly class GetRolePermissionsOutput
{
    /**
     * @param list<RolePermissionMatrixItem> $permissions
     */
    public function __construct(
        public string $roleId,
        public string $slug,
        public string $name,
        public ?string $requiredAppSlot,
        public bool $isSystem,
        public int $version,
        public array $permissions,
    ) {}
}

#[Operation(
    id: 'access.roles.get_permissions',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get the permission matrix, data scopes, and FLS overrides for a specific role.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/access/roles/{roleId}/permissions')]
#[ExposeMcp(
    name: 'access_get_role_permissions',
    description: 'Inspect permissions, data scopes, allowed stages, and FLS overrides configured for a role.',
    readOnlyHint: true,
)]
#[RequiresPermission('access.roles.view')]
final readonly class GetRolePermissionsQuery
{
    public function __construct(
        private RoleRepository $roles,
    ) {}

    #[\NoDiscard]
    public function execute(GetRolePermissionsInput $in, OperationContext $ctx): GetRolePermissionsOutput
    {
        $role = $this->roles->findById($ctx->accountId->value, $in->roleId);
        if ($role === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'access.role_not_found',
                detail: sprintf('Role "%s" was not found in the active account.', $in->roleId),
                context: ['role_id' => $in->roleId],
            );
        }

        $matrix = $this->roles->permissionsForRole($ctx->accountId->value, $role['id']);
        ksort($matrix, SORT_STRING);

        $items = [];
        foreach ($matrix as $permKey => $record) {
            $flsOverrides = [];
            foreach ($record['fls_overrides'] as $field => $mode) {
                $flsOverrides[(string) $field] = is_string($mode) ? $mode : (is_array($mode) && is_string($mode['mode'] ?? null) ? $mode['mode'] : 'read_only');
            }
            ksort($flsOverrides, SORT_STRING);

            $items[] = new RolePermissionMatrixItem(
                permissionKey: $permKey,
                dataScope: $record['data_scope'],
                flsOverrides: $flsOverrides,
                allowedStageIds: $record['allowed_stage_ids'] ?? [],
            );
        }

        return new GetRolePermissionsOutput(
            roleId: $role['id'],
            slug: $role['slug'],
            name: $role['name'],
            requiredAppSlot: $role['required_app_slot'],
            isSystem: $role['is_system'],
            version: $role['version'],
            permissions: $items,
        );
    }
}
