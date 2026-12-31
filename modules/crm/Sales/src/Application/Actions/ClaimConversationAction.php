<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Application\Dtos\ClaimConversationInput;
use FlexCrm\Modules\Sales\Application\Dtos\ClaimConversationOutput;
use FlexCrm\Modules\Sales\Application\Ports\InboundConversationResolution;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'sales.conversation.claim',
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    summary: 'Claim the next queued conversation or a specific conversation for the current actor',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/crm/conversations/claim')]
#[ExposeMcp(
    name: 'sales_claim_conversation',
    description: 'Claim an inbound CRM conversation from the queue or by conversation ID.',
    idempotentHint: true,
)]
#[RequiresPermission('sales.conversation.edit')]
#[RequiresEntitlement(featureKey: 'mcp.write.enabled')]
final readonly class ClaimConversationAction
{
    public function __construct(
        private InboundConversationResolution $resolution,
    ) {}

    #[\NoDiscard]
    public function execute(ClaimConversationInput $in, OperationContext $ctx): ClaimConversationOutput
    {
        return $this->resolution->claimConversation($in, $ctx);
    }
}
