<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.sibling.issue_launch_token',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 2000,
    summary: 'Issue a single-use 60s Ed25519 launch_token for a 1st-party sibling application in Tx0 (Zero Token Passthrough).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/sibling/launch-token', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/vertical-host/sibling/launch-token', allowedCallers: ['crm', 'ai'], mutation: true)]
#[RequiresEntitlement(appSlot: 'app:accounting', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'aifina.ledger.read')]
final readonly class IssueSiblingLaunchTokenAction
{
    /**
     * @param ?Closure(OperationContext): array{
     *   capabilities: list<string>,
     *   seat_allocation_id: string,
     *   rev_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   seat_read_only_over_quota: bool,
     *   is_account_owner: bool,
     *   entitled_features: list<string>
     * } $seatContextResolver
     */
    public function __construct(
        private SiblingSsoDelegationService $ssoService,
        private ?Closure $seatContextResolver = null,
    ) {}

    #[\NoDiscard]
    public function execute(IssueSiblingLaunchTokenInput $input, OperationContext $ctx): IssueSiblingLaunchTokenOutput
    {
        $resolved = $this->seatContextResolver !== null
            ? ($this->seatContextResolver)($ctx)
            : [
                'capabilities' => ['aifina.ledger.read'],
                'seat_allocation_id' => $ctx->hasLicensedAppSlot('app:accounting') ? $ctx->actorUserId->value : '',
                'rev_epoch' => 1,
                'role_epoch' => max(1, $ctx->policyEpoch),
                'app_seat_epoch' => max(1, $ctx->policyEpoch),
                'seat_read_only_over_quota' => false,
                'is_account_owner' => false,
                'entitled_features' => [SiblingSsoDelegationService::FEATURE_AIFINA_FEDERATION],
            ];

        $issued = $this->ssoService->issueLaunchToken(
            ctx: $ctx,
            appSlug: $input->appSlug,
            placementCode: $input->placementCode,
            activeCapabilities: $resolved['capabilities'],
            seatAllocationId: $resolved['seat_allocation_id'],
            revEpoch: $resolved['rev_epoch'],
            roleEpoch: $resolved['role_epoch'],
            appSeatEpoch: $resolved['app_seat_epoch'],
            seatReadOnlyOverQuota: $resolved['seat_read_only_over_quota'],
            isAccountOwner: $resolved['is_account_owner'],
            entitledFeatures: $resolved['entitled_features'],
            entityRef: $input->entityRef,
            audienceOverride: $input->audienceOverride,
        );

        return new IssueSiblingLaunchTokenOutput(
            launchToken: $issued['launch_token'],
            audience: $issued['aud'],
            nonce: $issued['nonce'],
            jti: $issued['jti'],
            expiresInSeconds: $issued['expires_in'],
        );
    }
}
