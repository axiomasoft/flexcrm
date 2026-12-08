<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Presentation\Http\Requests;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use App\Tenancy\OrgScopeExtensionDecoder;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\Tenancy\ActiveScopeFrame;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final readonly class OrgHttpContext
{
    public function __construct(
        private Container $app,
        private OrgTransaction $transactions,
        private OrgDirectoryRepository $directory,
        private OrgLocalPolicy $policy,
    ) {}

    public function actor(Request $request, ?string $capability = null, bool $spa = false): OrgActorContext
    {
        $frame = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;
        // The admission adapter constructs this object after authenticating the assertion/session and
        // authorizing the active role. Request headers and JSON are never a source of these claims.
        $proof = $request->attributes->get(AccessProof::REQUEST_ATTRIBUTE);
        if (!$frame instanceof ActiveScopeFrame || !$proof instanceof AccessProof) {
            throw OrganizationProblems::fromCode('unauthenticated', 401);
        }
        $scope = OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        if ($frame->isolation->identity->id !== $proof->accountId() || $scope['companyId'] !== $proof->companyId()
            || $scope['actorId'] !== $proof->actorId() || $scope['activeRoleId'] !== $proof->roleId()
            || $scope['orgEpoch'] !== (string) $proof->orgEpoch()) {
            throw OrganizationProblems::fromCode('tenant_scope_mismatch', 403);
        }
        if ($spa && $proof->principalType() !== 'spa') {
            $code = $proof->principalType() === 'api_key' && $request->isMethod('POST') && $request->routeIs('org.tokens.store')
                ? 'pat_cannot_mint_tokens' : 'interactive_session_required';
            throw OrganizationProblems::fromCode($code, 403);
        }
        if ($capability !== null && !$proof->allows($capability)) {
            throw OrganizationProblems::fromCode('ability_required', 403);
        }
        $trace = $request->header('traceparent');
        $actor = new OrgActorContext(
            $proof->accountId(), $proof->companyId(), $scope['companyMode'], $proof->actorId(), $proof->roleId(),
            is_string($trace) && preg_match('/\A00-[a-f0-9]{32}-[a-f0-9]{16}-[a-f0-9]{2}\z/', $trace) === 1 ? $trace : null,
        );
        if (!$request->isMethodSafe() || $actor->companyMode === 'holding_all') {
            $this->policy->preloadKeys($actor->accountId);
        }
        $this->transactions->run(function () use ($actor, $proof): void {
            $this->assertActive($actor);
            if ($actor->companyMode === 'holding_all') {
                if (!$proof->allows('holding_tree')) {
                    throw OrganizationProblems::fromCode('ability_required', 403);
                }
                $this->policy->assertHolding($actor->accountId);
            }
        });

        return $actor;
    }

    public function assertActive(OrgActorContext $actor, bool $fence = false): void
    {
        $row = $this->directory->memberStatus($actor->actorId, $fence);
        if ($row === null || $row->status !== 'active' || $row->seat_state === 'deactivated') {
            throw OrganizationProblems::fromCode('membership_revoked', 403);
        }
        if ($row->seat_state === 'frozen_over_quota' && $fence) {
            throw OrganizationProblems::fromCode('seat_frozen_over_quota', 403);
        }
    }
}
