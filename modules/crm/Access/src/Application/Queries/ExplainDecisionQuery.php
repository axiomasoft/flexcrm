<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ExplainTraceAfterHook;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ExplainDecisionInput
{
    public function __construct(
        public string $permissionKey,
        public string $intent = 'read',
        public ?string $targetCompanyId = null,
        public ?string $targetDeptLtree = null,
        public ?string $resourceRef = null,
        public ?string $stageId = null,
        public ?string $fieldName = null,
        public ?int $expectedRevEpoch = null,
    ) {}
}

final readonly class ExplainContourStep
{
    public function __construct(
        public string $contour,
        public string $status,
        public ?string $denyReason,
        public string $detail,
    ) {}
}

final readonly class ExplainDecisionOutput
{
    /**
     * @param list<ExplainContourStep> $contours
     */
    public function __construct(
        public string $permissionKey,
        public bool $allowed,
        public bool $isReadOnlyDegraded,
        public ?string $deniedAtContour,
        public ?string $denyReason,
        public array $contours,
        public ?string $afterHookEffect,
    ) {}
}

#[Operation(
    id: 'access.decisions.explain',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Explain an authorization decision across all 7 security contours.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/access/explain')]
#[ExposeMcp(
    name: 'access_explain_decision',
    description: 'Return a full 7-contour authorization trace (Identity, AccountTariff, UserAppSeat, OrgMembership, SingleActiveRole, ResourceACL, FLS).',
    readOnlyHint: true,
)]
#[RequiresPermission('access.audit.explain')]
final readonly class ExplainDecisionQuery
{
    public function __construct(
        private CompiledPermissionCatalog $catalog,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private ?ActiveRoleSessionRepository $sessions = null,
        private ?EpochFenceRepository $epochFence = null,
        private ?SignedTariffGate $tariffGate = null,
        private ?ExplainTraceAfterHook $explainTraceAfterHook = null,
        private FieldPolicyEnforcer $flsEnforcer = new FieldPolicyEnforcer(),
    ) {}

    #[\NoDiscard]
    public function execute(ExplainDecisionInput $in, OperationContext $ctx): ExplainDecisionOutput
    {
        $accountId = $ctx->accountId->value;
        $actorId = $ctx->actorUserId->value;
        $isMutate = strtolower($in->intent) === 'mutate' || strtolower($in->intent) === 'write';
        $afterHookEffect = $this->explainTraceAfterHook?->lastTrace()['effect'] ?? null;

        /** @var list<ExplainContourStep> $steps */
        $steps = [];
        $deniedAt = null;
        $denyReason = null;
        $isReadOnlyDegraded = false;

        $appendSkipped = static function (array &$steps, array $remaining): void {
            foreach ($remaining as $contour) {
                $steps[] = new ExplainContourStep($contour, 'skipped', null, 'Skipped after earlier contour denial.');
            }
        };

        // Contour 1: Identity (rev_epoch fence)
        if ($this->epochFence !== null && $in->expectedRevEpoch !== null) {
            $vec = $this->epochFence->readVector($accountId, $actorId);
            if ($vec !== null && $vec['rev_epoch'] > $in->expectedRevEpoch) {
                $deniedAt = 'Identity';
                $denyReason = 'identity.revoked';
                $steps[] = new ExplainContourStep('Identity', 'denied', $denyReason, 'Subject revocation epoch has advanced.');
                $appendSkipped($steps, ['AccountTariff', 'UserAppSeat', 'OrgMembership', 'SingleActiveRole', 'ResourceACL', 'FLS']);

                return new ExplainDecisionOutput($in->permissionKey, false, false, $deniedAt, $denyReason, $steps, $afterHookEffect);
            }
        }
        $steps[] = new ExplainContourStep('Identity', 'passed', null, 'Verified subject identity and revocation epoch.');

        $canonicalKey = $this->catalog->resolveAlias($in->permissionKey) ?? $in->permissionKey;
        $permEntry = $this->catalog->get($canonicalKey);
        $tariffSlot = $permEntry?->tariffSlot ?? 'plan:base';
        $requiresAppSeat = $permEntry?->requiresAppSeat ?? str_starts_with($tariffSlot, 'app:');

        // Contour 2: AccountTariff
        if ($this->tariffGate !== null) {
            try {
                $this->tariffGate->requireFeature($accountId, $tariffSlot, write: $isMutate);
            } catch (DomainProblem $problem) {
                $deniedAt = 'AccountTariff';
                $denyReason = $problem->errorCode;
                $steps[] = new ExplainContourStep('AccountTariff', 'denied', $denyReason, $problem->getMessage());
                $appendSkipped($steps, ['UserAppSeat', 'OrgMembership', 'SingleActiveRole', 'ResourceACL', 'FLS']);

                return new ExplainDecisionOutput($in->permissionKey, false, false, $deniedAt, $denyReason, $steps, $afterHookEffect);
            }
        } elseif ($tariffSlot !== 'plan:base' && !in_array($tariffSlot, $ctx->licensedAppSlots, true)) {
            $deniedAt = 'AccountTariff';
            $denyReason = 'entitlements.tariff_slot_required';
            $steps[] = new ExplainContourStep('AccountTariff', 'denied', $denyReason, sprintf('Tariff slot "%s" is not licensed.', $tariffSlot));
            $appendSkipped($steps, ['UserAppSeat', 'OrgMembership', 'SingleActiveRole', 'ResourceACL', 'FLS']);

            return new ExplainDecisionOutput($in->permissionKey, false, false, $deniedAt, $denyReason, $steps, $afterHookEffect);
        }
        $steps[] = new ExplainContourStep('AccountTariff', 'passed', null, sprintf('Account tariff allows slot "%s".', $tariffSlot));

        // Contour 3: UserAppSeat
        if ($requiresAppSeat && str_starts_with($tariffSlot, 'app:')) {
            if ($this->tariffGate === null) {
                $deniedAt = 'UserAppSeat';
                $denyReason = 'entitlements.app_seat_required';
                $steps[] = new ExplainContourStep('UserAppSeat', 'denied', $denyReason, 'SignedTariffGate unavailable to verify personal AppSeat.');
                $appendSkipped($steps, ['OrgMembership', 'SingleActiveRole', 'ResourceACL', 'FLS']);

                return new ExplainDecisionOutput($in->permissionKey, false, false, $deniedAt, $denyReason, $steps, $afterHookEffect);
            }
            try {
                $seatDecision = $this->tariffGate->requireAppSeat(
                    accountId: $accountId,
                    actorId: $actorId,
                    appSlot: $tariffSlot,
                    intent: $isMutate ? SignedTariffGate::INTENT_MUTATE : SignedTariffGate::INTENT_READ,
                );
                $isReadOnlyDegraded = (bool) $seatDecision['is_read_only_degraded'];
            } catch (DomainProblem $problem) {
                $deniedAt = 'UserAppSeat';
                $denyReason = $problem->errorCode;
                $steps[] = new ExplainContourStep('UserAppSeat', 'denied', $denyReason, $problem->getMessage());
                $appendSkipped($steps, ['OrgMembership', 'SingleActiveRole', 'ResourceACL', 'FLS']);

                return new ExplainDecisionOutput($in->permissionKey, false, false, $deniedAt, $denyReason, $steps, $afterHookEffect);
            }
        }
        $steps[] = new ExplainContourStep(
            'UserAppSeat',
            'passed',
            null,
            $isReadOnlyDegraded ? 'Seat valid in read_only_excess degraded mode.' : 'Personal AppSeat verified.',
        );

        // Contour 4: OrgMembership
        if ($in->targetCompanyId !== null && $in->targetCompanyId !== '') {
            if (!in_array($in->targetCompanyId, $ctx->visibleCompanyIds, true)) {
                $deniedAt = 'OrgMembership';
                $denyReason = 'org.company_scope_denied';
                $steps[] = new ExplainContourStep('OrgMembership', 'denied', $denyReason, 'Target company is outside visible_company_ids.');
                $appendSkipped($steps, ['SingleActiveRole', 'ResourceACL', 'FLS']);

                return new ExplainDecisionOutput($in->permissionKey, false, $isReadOnlyDegraded, $deniedAt, $denyReason, $steps, $afterHookEffect);
            }
        }
        $steps[] = new ExplainContourStep('OrgMembership', 'passed', null, 'Company membership and holding visibility verified.');

        // Contour 5: SingleActiveRole (|active_roles| === 1)
        $activeRoleId = $ctx->activeRoleId?->value;
        if ($activeRoleId === null || $activeRoleId === '') {
            $deniedAt = 'SingleActiveRole';
            $denyReason = 'access.active_role_seat_revoked';
            $steps[] = new ExplainContourStep('SingleActiveRole', 'denied', $denyReason, 'No active role is bound to the session.');
            $appendSkipped($steps, ['ResourceACL', 'FLS']);

            return new ExplainDecisionOutput($in->permissionKey, false, $isReadOnlyDegraded, $deniedAt, $denyReason, $steps, $afterHookEffect);
        }

        $role = $this->roles->findById($accountId, $activeRoleId);
        if ($role === null || $role['is_archived']) {
            $deniedAt = 'SingleActiveRole';
            $denyReason = 'access.role_inactive';
            $steps[] = new ExplainContourStep('SingleActiveRole', 'denied', $denyReason, 'Active role is missing or archived.');
            $appendSkipped($steps, ['ResourceACL', 'FLS']);

            return new ExplainDecisionOutput($in->permissionKey, false, $isReadOnlyDegraded, $deniedAt, $denyReason, $steps, $afterHookEffect);
        }

        if ($this->sessions !== null) {
            $activeSessions = $this->sessions->findActiveForUser($accountId, $actorId);
            if ($activeSessions !== []) {
                $boundMatch = false;
                foreach ($activeSessions as $session) {
                    if ($session['active_role_id'] === $activeRoleId) {
                        $boundMatch = true;
                        break;
                    }
                }
                if (!$boundMatch) {
                    $deniedAt = 'SingleActiveRole';
                    $denyReason = 'access.active_role_mismatch';
                    $steps[] = new ExplainContourStep('SingleActiveRole', 'denied', $denyReason, 'Requested role is not the session single active role.');
                    $appendSkipped($steps, ['ResourceACL', 'FLS']);

                    return new ExplainDecisionOutput($in->permissionKey, false, $isReadOnlyDegraded, $deniedAt, $denyReason, $steps, $afterHookEffect);
                }
            }
        }

        $matrix = $this->roles->permissionsForRole($accountId, $activeRoleId);
        $grant = $matrix[$canonicalKey] ?? null;
        if ($grant === null) {
            $deniedAt = 'SingleActiveRole';
            $denyReason = 'access.permission_denied';
            $steps[] = new ExplainContourStep('SingleActiveRole', 'denied', $denyReason, sprintf('Active role "%s" does not grant "%s".', $role['slug'], $canonicalKey));
            $appendSkipped($steps, ['ResourceACL', 'FLS']);

            return new ExplainDecisionOutput($in->permissionKey, false, $isReadOnlyDegraded, $deniedAt, $denyReason, $steps, $afterHookEffect);
        }
        $steps[] = new ExplainContourStep('SingleActiveRole', 'passed', null, sprintf('Active role "%s" grants "%s" (%s).', $role['slug'], $canonicalKey, $grant['data_scope']));

        // Contour 6: ResourceACL (department_subtree ltree, resource ref, allowed_stage_ids)
        $roleAssignments = $this->assignments->findActiveForUserAndRole($accountId, $actorId, $activeRoleId);
        if (!$this->matchesResourceAcl($roleAssignments, $grant['allowed_stage_ids'], $in)) {
            $deniedAt = 'ResourceACL';
            $denyReason = 'access.resource_acl_denied';
            $steps[] = new ExplainContourStep('ResourceACL', 'denied', $denyReason, 'Assignment ltree subtree, resource_ref, or allowed_stage_ids denied target.');
            $appendSkipped($steps, ['FLS']);

            return new ExplainDecisionOutput($in->permissionKey, false, $isReadOnlyDegraded, $deniedAt, $denyReason, $steps, $afterHookEffect);
        }
        $steps[] = new ExplainContourStep('ResourceACL', 'passed', null, 'Resource ACL, ltree subtree, and stage constraints satisfied.');

        // Contour 7: FLS
        if ($in->fieldName !== null && $in->fieldName !== '') {
            $normalized = $this->flsEnforcer->normalizePolicy($grant['fls_overrides']);
            $mode = $this->flsEnforcer->resolveMode($in->fieldName, $normalized);
            $minimum = $isMutate ? FieldPolicyMode::ReadWrite : FieldPolicyMode::Masked;
            if ($mode->rank() < $minimum->rank()) {
                $deniedAt = 'FLS';
                $denyReason = $isMutate ? 'access.fls_write_forbidden' : 'access.fls_hidden_field';
                $steps[] = new ExplainContourStep('FLS', 'denied', $denyReason, sprintf('Field "%s" mode "%s" insufficient for intent "%s".', $in->fieldName, $mode->value, $in->intent));

                return new ExplainDecisionOutput($in->permissionKey, false, $isReadOnlyDegraded, $deniedAt, $denyReason, $steps, $afterHookEffect);
            }
        }
        $steps[] = new ExplainContourStep('FLS', 'passed', null, 'Field-level security policy permits requested access.');

        return new ExplainDecisionOutput(
            permissionKey: $in->permissionKey,
            allowed: true,
            isReadOnlyDegraded: $isReadOnlyDegraded,
            deniedAtContour: null,
            denyReason: null,
            contours: $steps,
            afterHookEffect: $afterHookEffect,
        );
    }

    /**
     * @param list<array{
     *     account_id: string,
     *     id: string,
     *     user_id: string,
     *     role_id: string,
     *     scope_kind: string,
     *     scope_company_id: ?string,
     *     scope_ltree: ?string,
     *     resource_ref: ?string,
     *     allowed_stage_ids: ?list<string>,
     *     is_active: bool,
     *     created_at: string,
     *     updated_at: string
     * }> $assignments
     * @param ?list<string> $roleAllowedStages
     */
    private function matchesResourceAcl(array $assignments, ?array $roleAllowedStages, ExplainDecisionInput $in): bool
    {
        if ($in->stageId !== null && $in->stageId !== '' && $roleAllowedStages !== null
            && !in_array($in->stageId, $roleAllowedStages, true)) {
            return false;
        }

        if ($assignments === []) {
            return true;
        }

        foreach ($assignments as $assignment) {
            if ($in->targetDeptLtree !== null && $in->targetDeptLtree !== '' && $assignment['scope_ltree'] !== null) {
                $prefix = $assignment['scope_ltree'];
                if ($in->targetDeptLtree !== $prefix && !str_starts_with($in->targetDeptLtree, $prefix.'.')) {
                    continue;
                }
            }

            if ($in->resourceRef !== null && $in->resourceRef !== '' && $assignment['resource_ref'] !== null) {
                if ($assignment['resource_ref'] !== $in->resourceRef) {
                    continue;
                }
            }

            if ($in->stageId !== null && $in->stageId !== '' && $assignment['allowed_stage_ids'] !== null) {
                if (!in_array($in->stageId, $assignment['allowed_stage_ids'], true)) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }
}
