<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Presentation\Http\Requests;

use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use App\Tenancy\OrgScopeExtensionDecoder;
use App\Tenancy\OrgScopeFacility;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgDirectoryRepositoryPort;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final readonly class OrgHttpContext
{
    public function __construct(
        private Container $app,
        private OrgTransactionPort $transactions,
        private OrgDirectoryRepositoryPort $directory,
        private OrgLocalPolicy $policy,
    ) {}

    public function actor(Request $request, ?string $capability = null, bool $spa = false): OrgActorContext
    {
        $frame = $this->app->bound(OrgScopeFacility::ACTIVE) ? $this->app->make(OrgScopeFacility::ACTIVE) : null;
        // The admission adapter constructs this object after authenticating the assertion/session and
        // authorizing the active role. Request headers and JSON are never a source of these claims.
        $proof = $request->attributes->get(AccessProofContract::REQUEST_ATTRIBUTE);
        if (!$frame instanceof OrgScopeFacility || !$proof instanceof AccessProofContract) {
            throw new OrgProblem('unauthenticated', 401);
        }
        $scope = OrgScopeExtensionDecoder::requiredScope($frame->isolation);
        if ($frame->isolation->identity->id !== $proof->accountId() || $scope['companyId'] !== $proof->companyId()
            || $scope['actorId'] !== $proof->actorId() || $scope['activeRoleId'] !== $proof->roleId()
            || $scope['orgEpoch'] !== (string) $proof->orgEpoch()) {
            throw new OrgProblem('tenant_scope_mismatch', 403);
        }
        if ($spa && $proof->principalType() !== 'spa') {
            $code = $proof->principalType() === 'api_key' && $request->isMethod('POST') && $request->routeIs('org.tokens.store')
                ? 'pat_cannot_mint_tokens' : 'interactive_session_required';
            throw new OrgProblem($code, 403);
        }
        if ($capability !== null && !$proof->allows($capability)) {
            throw new OrgProblem('ability_required', 403);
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
                    throw new OrgProblem('ability_required', 403);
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
            throw new OrgProblem('membership_revoked', 403);
        }
        if ($row->seat_state === 'frozen_over_quota' && $fence) {
            throw new OrgProblem('seat_frozen_over_quota', 403);
        }
    }
}
