<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AssignRoleInput
{
    /**
     * @param ?list<string> $allowedStageIds
     */
    public function __construct(
        public string $targetUserId,
        public string $roleId,
        public string $scopeKind = 'company',
        public ?string $targetCompanyId = null,
        public ?string $scopeLtree = null,
        public ?string $resourceRef = null,
        public ?array $allowedStageIds = null,
    ) {}
}

final readonly class AssignRoleOutput
{
    public function __construct(
        public string $assignmentId,
        public string $targetUserId,
        public string $roleId,
        public string $scopeKind,
        public int $newRoleEpoch,
    ) {}
}

#[Operation(
    id: 'access.assignments.assign_role',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Assign a role to a user within an org or resource scope under Poset anti-escalation checks.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/access/assignments', successStatus: 201)]
#[ExposeMcp(
    name: 'access_assign_role',
    description: 'Assign a role to a target user within a company, department subtree, or resource scope.',
)]
#[RequiresPermission('access.assignments.manage')]
final readonly class AssignRoleAction
{
    private const array VALID_SCOPE_KINDS = ['account', 'company', 'department_subtree', 'project', 'resource'];

    public function __construct(
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private AntiEscalationPolicyGuard $antiEscalation = new AntiEscalationPolicyGuard(),
        private ?EpochFenceRepository $epochFence = null,
    ) {}

    #[\NoDiscard]
    public function execute(AssignRoleInput $in, OperationContext $ctx): AssignRoleOutput
    {
        if (!in_array($in->scopeKind, self::VALID_SCOPE_KINDS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'access.invalid_scope_kind',
                detail: sprintf('Unsupported assignment scope kind "%s".', $in->scopeKind),
                context: ['scope_kind' => $in->scopeKind],
            );
        }

        $accountId = $ctx->accountId->value;
        $targetRole = $this->roles->findById($accountId, $in->roleId);
        if ($targetRole === null || $targetRole['is_archived']) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'access.role_not_found',
                detail: sprintf('Target role "%s" was not found or is archived.', $in->roleId),
                context: ['role_id' => $in->roleId],
            );
        }

        $actorRoleId = $ctx->activeRoleId?->value ?? '';
        if ($actorRoleId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'access.active_role_required',
                detail: 'Actor must hold an active role before assigning roles (S11 fail-closed).',
                context: ['target_role_id' => $targetRole['id']],
                httpStatusOverride: 403,
            );
        }

        if ($actorRoleId !== $targetRole['id']) {
            $actorMatrix = $this->roles->permissionsForRole($accountId, $actorRoleId);
            $targetMatrix = $this->roles->permissionsForRole($accountId, $targetRole['id']);

            $actorGuard = self::toGuardMatrix($actorMatrix);
            $targetGuard = self::toGuardMatrix($targetMatrix);
            $this->antiEscalation->assertCanMutateRole(
                actorActiveRoleId: $actorRoleId,
                targetRoleId: $targetRole['id'],
                actorPermissions: $actorGuard,
                targetPermissions: $targetGuard,
            );
        }

        $assignmentId = UuidV7::generate();
        $nowIso = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $companyScope = $in->targetCompanyId ?? $ctx->activeCompanyId?->value;

        $this->assignments->saveAssignment([
            'account_id' => $accountId,
            'id' => $assignmentId,
            'user_id' => $in->targetUserId,
            'role_id' => $targetRole['id'],
            'scope_kind' => $in->scopeKind,
            'scope_company_id' => $companyScope,
            'scope_ltree' => $in->scopeLtree,
            'resource_ref' => $in->resourceRef,
            'allowed_stage_ids' => $in->allowedStageIds,
            'is_active' => true,
            'created_at' => $nowIso,
            'updated_at' => $nowIso,
        ]);

        $newRoleEpoch = $this->epochFence !== null
            ? $this->epochFence->bumpRoleEpoch($accountId, $in->targetUserId)
            : 2;

        return new AssignRoleOutput(
            assignmentId: $assignmentId,
            targetUserId: $in->targetUserId,
            roleId: $targetRole['id'],
            scopeKind: $in->scopeKind,
            newRoleEpoch: $newRoleEpoch,
        );
    }

    /**
     * @param array<string, array{
     *     account_id: string,
     *     role_id: string,
     *     permission_key: string,
     *     data_scope: string,
     *     fls_overrides: array<string, mixed>,
     *     allowed_stage_ids: ?list<string>,
     *     abac_caveat: ?array<string, mixed>
     * }> $matrix
     * @return array<string, array{data_scope: string, fls_overrides: array<string, string>, allowed_stage_ids: ?list<string>}>
     */
    private static function toGuardMatrix(array $matrix): array
    {
        $out = [];
        foreach ($matrix as $key => $row) {
            $fls = [];
            foreach ($row['fls_overrides'] as $f => $m) {
                if (is_string($m)) {
                    $fls[(string) $f] = $m;
                }
            }
            $out[$key] = [
                'data_scope' => $row['data_scope'],
                'fls_overrides' => $fls,
                'allowed_stage_ids' => $row['allowed_stage_ids'],
            ];
        }

        return $out;
    }
}
