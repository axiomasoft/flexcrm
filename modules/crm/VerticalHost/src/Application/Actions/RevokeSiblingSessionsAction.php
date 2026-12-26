<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Actions;

use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'vertical_host.sibling.revoke_sessions',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 3000,
    summary: 'Bump sibling app_grant_epoch and dispatch Standard Webhooks 1.0 flexcrm.sibling.session_revoked.v1.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/vertical-host/sibling/revoke-sessions', successStatus: 200)]
#[ExposeWire(path: '/internal/v1/crm/sibling/revoke-sessions', allowedCallers: ['crm', 'central'], mutation: true)]
#[RequiresPermission(permissionKey: 'entitlements.apps.manage')]
final readonly class RevokeSiblingSessionsAction
{
    public function __construct(
        private SiblingSsoDelegationService $ssoService,
    ) {}

    #[\NoDiscard]
    public function execute(RevokeSiblingSessionsInput $input, OperationContext $ctx): RevokeSiblingSessionsOutput
    {
        return $this->ssoService->tariffGate()->withinRequest(function () use ($input, $ctx): RevokeSiblingSessionsOutput {
            $result = $this->ssoService->revokeSessions(
                ctx: $ctx,
                appSlug: $input->appSlug,
                subjectUserId: $input->subjectUserId,
                reasonCode: $input->reasonCode,
                minValidAppSeatEpoch: $input->minValidAppSeatEpoch,
                minValidRoleEpoch: $input->minValidRoleEpoch,
                revEpoch: $input->revEpoch,
            );

            return new RevokeSiblingSessionsOutput(
                webhookDeliveryId: $result['delivery_id'],
                newAppGrantEpoch: $result['new_app_grant_epoch'],
                eventType: $result['event']::EVENT_TYPE,
                delivered: $result['delivered'],
                eventId: $result['event']->eventId,
                deliveryState: $result['state'],
                applied: $result['applied'],
                needsReconciliation: $result['needs_reconciliation'],
                receiptStatus: $result['receipt_status'],
                duplicate: $result['duplicate'],
                attempts: $result['attempts'],
            );
        });
    }
}
