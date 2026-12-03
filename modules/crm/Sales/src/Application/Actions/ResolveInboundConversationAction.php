<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Application\Dtos\ResolveInboundConversationInput;
use FlexCrm\Modules\Sales\Application\Dtos\ResolveInboundConversationOutput;
use FlexCrm\Modules\Sales\Application\Ports\InboundConversationResolution;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'sales.conversations.resolve_inbound',
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    summary: 'Resolve or open an inbound omnichannel conversation inside the active tenant workspace',
)]
#[ExposeWire(
    path: '/internal/v1/sales/conversations/resolve-inbound',
    allowedCallers: ['messenger', 'ai'],
    mutation: true,
)]
final readonly class ResolveInboundConversationAction
{
    public function __construct(
        private InboundConversationResolution $resolution,
    ) {}

    #[\NoDiscard]
    public function execute(ResolveInboundConversationInput $in, OperationContext $ctx): ResolveInboundConversationOutput
    {
        return $this->resolution->resolveInbound($in, $ctx);
    }
}
