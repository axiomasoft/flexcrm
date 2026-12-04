<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListUserAssignmentsInput
{
    public function __construct(
        public ?string $targetUserId = null,
        public ?string $roleId = null,
    ) {}
}

final readonly class UserRoleAssignmentItem
{
    /**
     * @param list<string> $allowedStageIds
     */
    public function __construct(
        public string $assignmentId,
        public string $userId,
        public string $roleId,
        public string $scopeKind,
        public ?string $targetCompanyId,
        public ?string $scopeLtree,
        public ?string $resourceRef,
        public array $allowedStageIds,
        public bool $isActive,
    ) {}
}

final readonly class ListUserAssignmentsOutput
{
    /**
     * @param list<UserRoleAssignmentItem> $assignments
     */
    public function __construct(
        public string $userId,
        public array $assignments,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'access.assignments.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List active role assignments for a target user across org nodes and resources.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/access/assignments')]
#[ExposeMcp(
    name: 'access_list_user_assignments',
    description: 'List active role assignments for a user across companies, departments, and resources.',
    readOnlyHint: true,
)]
#[RequiresPermission('access.assignments.view')]
final readonly class ListUserAssignmentsQuery
{
    public function __construct(
        private RoleAssignmentRepository $assignments,
    ) {}

    #[\NoDiscard]
    public function execute(ListUserAssignmentsInput $in, OperationContext $ctx): ListUserAssignmentsOutput
    {
        $userId = ($in->targetUserId !== null && $in->targetUserId !== '')
            ? $in->targetUserId
            : $ctx->actorUserId->value;

        $records = ($in->roleId !== null && $in->roleId !== '')
            ? $this->assignments->findActiveForUserAndRole($ctx->accountId->value, $userId, $in->roleId)
            : $this->assignments->findActiveForUser($ctx->accountId->value, $userId);

        $items = [];
        foreach ($records as $record) {
            $items[] = new UserRoleAssignmentItem(
                assignmentId: $record['id'],
                userId: $record['user_id'],
                roleId: $record['role_id'],
                scopeKind: $record['scope_kind'],
                targetCompanyId: $record['scope_company_id'],
                scopeLtree: $record['scope_ltree'],
                resourceRef: $record['resource_ref'],
                allowedStageIds: $record['allowed_stage_ids'] ?? [],
                isActive: $record['is_active'],
            );
        }

        return new ListUserAssignmentsOutput(
            userId: $userId,
            assignments: $items,
            totalCount: count($items),
        );
    }
}
