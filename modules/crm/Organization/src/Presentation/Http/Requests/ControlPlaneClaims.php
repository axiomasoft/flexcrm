<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use Illuminate\Http\Request;

final readonly class ControlPlaneClaims
{
    public function __construct(private OrgTransaction $transactions) {}

    public function capture(Request $request): array
    {
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if (!$proof instanceof AccessProof) {
            throw OrganizationProblems::fromCode('unauthenticated', 401);
        }

        return $this->transactions->run(function () use ($proof): array {
            $scope = $this->transactions->scope();
            if ($scope->accountId !== $proof->accountId() || $scope->scopeId !== $proof->companyId()
                || $scope->actorId !== $proof->actorId() || $scope->activeRoleId !== $proof->roleId()) {
                throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
            }

            return [
                'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation,
                'company_id' => $scope->scopeId, 'company_mode' => $scope->scopeMode->value,
                'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId,
                'active_role_slug' => $scope->activeRoleSlug, 'role_revision' => $proof->roleRevision(),
                'policy_epoch' => $proof->policyEpoch(), 'org_epoch' => $proof->orgEpoch(), 'access_epoch' => $proof->accessEpoch(),
                'issuer_cell' => 'crm', 'audience_cell' => 'central',
                'issued_at_unix_ms' => 0, 'nonce' => str_repeat('0', 32), 'hop_count' => 0,
            ];
        });
    }
}
