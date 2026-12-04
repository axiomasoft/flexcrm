<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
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
#[ExposeWire(path: '/internal/v1/vertical-host/sibling/redeem-token', allowedCallers: ['ai', 'crm', 'central'], mutation: true)]
final readonly class RedeemSiblingLaunchTokenAction
{
    public function __construct(
        private SiblingSsoDelegationService $ssoService,
    ) {}

    #[\NoDiscard]
    public function execute(RedeemSiblingLaunchTokenInput $input, OperationContext $ctx): RedeemSiblingLaunchTokenOutput
    {
        $_unusedCtx = $ctx;
        $redeemed = $this->ssoService->redeemLaunchToken(
            launchToken: $input->launchToken,
            expectedAudience: $input->expectedAudience,
            expectedNonce: $input->nonce,
        );

        /** @var array<string, mixed> $flexBlock */
        $flexBlock = is_array($redeemed['claims']['flexcrm'] ?? null) ? $redeemed['claims']['flexcrm'] : [];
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
