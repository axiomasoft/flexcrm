<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\AiBridge;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Ai\Core\Contracts\ProposalApprovalPolicy;
use Vaulter\Ai\Core\Data\{CallContext, ResourceEntry, StoredProposal};
use Vaulter\Ai\Core\Persistence\DefaultProposalApprovalPolicy;

final readonly class IntersectionApprovalPolicy implements ProposalApprovalPolicy
{
    public function __construct(
        private OfficeExecutionScope $scope,
        private TariffEntitlementRestriction $tariffs,
        private OfficeAccessAuthority $authority,
        private ApprovalRoleDirectory $directory,
        private DefaultProposalApprovalPolicy $vendor,
    ) {}

    public function canView(CallContext $viewer, ResourceEntry $resource, StoredProposal $proposal): bool
    {
        $this->tariffs->assert($this->scope->current(), $viewer);

        return $this->vendor->canView($viewer, $resource, $proposal);
    }

    public function canApprove(CallContext $approver, ResourceEntry $resource, StoredProposal $proposal): bool
    {
        return $this->canView($approver, $resource, $proposal)
            && $resource->writeMode !== 'journal'
            && ($approver->attributes['office_subagent'] ?? false) !== true
            && $this->authority->allowsResource($this->scope->current(), $resource, $proposal->plan->command)
            && $this->vendor->canApprove($approver, $resource, $proposal);
    }

    public function isApprovalStillValidForCommit(CallContext $initiator, ResourceEntry $resource, StoredProposal $proposal): bool
    {
        $roles = $this->directory->approvedRoles($proposal);
        $current = $this->scope->current();
        if ($roles === null || $resource->writeMode === 'journal' || $proposal->decision !== 'approved'
            || $roles->initiator->context->effectiveSubject !== $initiator->effectiveSubject
            || $roles->initiator->context->effectiveSubject !== $proposal->effectiveSubject
            || $roles->approver->context->effectiveSubject !== $proposal->approverSubject
            || $roles->initiator->scope->activeRoleId !== $current->scope->activeRoleId
            || $roles->initiator->scope->actorId !== $current->scope->actorId
            || $roles->initiator->identityId !== $current->identityId
            || $roles->initiator->policyEpoch !== $current->policyEpoch
            || $roles->initiator->tariffEpoch !== $current->tariffEpoch) {
            return false;
        }

        foreach ([$roles->initiator, $roles->approver] as $role) {
            if ($role->scope->accountId !== $current->scope->accountId || $role->scope->binding?->identityKey() !== $current->scope->binding?->identityKey()
                || $role->context->tenantId !== $initiator->tenantId || $role->context->projectScope !== $initiator->projectScope) {
                return false;
            }
            try {
                $this->tariffs->assert($role, $role->context);
            } catch (AccessDeniedHttpException) {
                return false;
            }
            if (!$this->authority->allowsResource($role, $resource, $proposal->plan->command)) {
                return false;
            }
        }

        return true;
    }
}
