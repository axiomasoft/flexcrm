<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexCrm\Modules\Organization\Contracts\AccessProofContract;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use Illuminate\Http\Request;

final readonly class ControlPlaneClaims
{
    public function __construct(private OrgTransactionPort $transactions) {}

    public function capture(Request $request): array
    {
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);
        if (!$proof instanceof AccessProofContract) {
            throw new OrgProblem('unauthenticated', 401);
        }

        return $this->transactions->run(function () use ($proof): array {
            $scope = $this->transactions->scope();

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
