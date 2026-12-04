<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
#[ExposeWire(path: '/internal/v1/crm/sibling/launch-token', allowedCallers: ['crm', 'ai'], mutation: true)]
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
        if ($this->seatContextResolver === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.seat_context_resolver_unconfigured',
                detail: 'Sibling SSO seatContextResolver must be configured (fail closed; zero fabricated seat/entitlement fallbacks).',
                httpStatusOverride: 500,
            );
        }

        $isInternalAiWireCaller = $ctx->channel === 'wire' && $ctx->callerCell === 'ai';
        if ($input->audienceOverride !== null && trim($input->audienceOverride) !== '' && ! $isInternalAiWireCaller) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_audience_override_forbidden',
                detail: 'REST callers are forbidden from overriding RFC 8707 sibling audience.',
                context: ['audience' => $input->audienceOverride, 'channel' => $ctx->channel],
                httpStatusOverride: 403,
            );
        }

        $resolved = ($this->seatContextResolver)($ctx);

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
            audienceOverride: $isInternalAiWireCaller ? $input->audienceOverride : null,
            allowMcpAudience: $isInternalAiWireCaller,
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
