<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\SystemInternalOnly;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.sibling.redeem_launch_token',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 2000,
    summary: 'Atomically redeem a single-use sibling launch_token for a 900s RFC 8707 + RFC 8693 OBO access_token.',
)]
#[ExposeWire(path: '/internal/v1/crm/sibling/redeem-token', allowedCallers: ['ai', 'crm', 'central'], mutation: true)]
#[SystemInternalOnly]
final readonly class RedeemSiblingLaunchTokenAction
{
    public function __construct(
        private SiblingSsoDelegationService $ssoService,
    ) {}

    #[\NoDiscard]
    public function execute(RedeemSiblingLaunchTokenInput $input, OperationContext $ctx): RedeemSiblingLaunchTokenOutput
    {
        if ($ctx->channel === 'rest') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_direct_browser_redeem_forbidden',
                detail: 'Sibling launch_token redemption is strictly server-side and forbidden on REST channel.',
                context: ['channel' => $ctx->channel],
                httpStatusOverride: 403,
            );
        }

        $redeemed = $this->ssoService->redeemLaunchToken(
            launchToken: $input->launchToken,
            expectedAudience: $input->expectedAudience,
            expectedNonce: $input->nonce,
            expectedAccountId: $ctx->accountId->value,
        );

        /** @var array<string, mixed> $flexBlock */
        $flexBlock = is_array($redeemed['claims']['flexcrm'] ?? null) ? $redeemed['claims']['flexcrm'] : [];
        $redeemedAccountId = (string) ($flexBlock['account_id'] ?? '');
        if ($redeemedAccountId !== $ctx->accountId->value) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_tenant_mismatch',
                detail: 'Redeemed sibling OBO token account_id does not match OperationContext tenant (S08).',
                context: ['expected_account_id' => $ctx->accountId->value, 'token_account_id' => $redeemedAccountId],
                httpStatusOverride: 403,
            );
        }

        /** @var array<string, mixed> $epochs */
        $epochs = is_array($flexBlock['epochs'] ?? null) ? $flexBlock['epochs'] : [];
        $rawScopes = is_array($flexBlock['granted_scopes'] ?? null) ? $flexBlock['granted_scopes'] : [];
        $capabilities = array_values(array_map(strval(...), $rawScopes));

        return new RedeemSiblingLaunchTokenOutput(
            accessToken: $redeemed['access_token'],
            tokenType: $redeemed['token_type'],
            expiresInSeconds: $redeemed['expires_in'],
            audience: $redeemed['aud'],
            seatAccessMode: (string) ($flexBlock['seat_access_mode'] ?? 'read_write'),
            tariffSlot: (string) ($flexBlock['tariff_slot'] ?? SiblingSsoDelegationService::TARIFF_SLOT_ACCOUNTING),
            seatAllocationId: (string) ($flexBlock['app_seat_allocation_id'] ?? ''),
            grantedCapabilities: $capabilities,
            revEpoch: (int) ($epochs['rev_epoch'] ?? 1),
            roleEpoch: (int) ($epochs['role_epoch'] ?? 1),
            appSeatEpoch: (int) ($epochs['app_seat_epoch'] ?? 1),
        );
    }
}
