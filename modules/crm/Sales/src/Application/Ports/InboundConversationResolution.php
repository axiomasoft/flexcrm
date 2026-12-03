<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Ports;

use FlexCrm\Modules\Sales\Application\Dtos\CheckEntitiesExistBatchInput;
use FlexCrm\Modules\Sales\Application\Dtos\CheckEntitiesExistBatchOutput;
use FlexCrm\Modules\Sales\Application\Dtos\ClaimConversationInput;
use FlexCrm\Modules\Sales\Application\Dtos\ClaimConversationOutput;
use FlexCrm\Modules\Sales\Application\Dtos\ResolveInboundConversationInput;
use FlexCrm\Modules\Sales\Application\Dtos\ResolveInboundConversationOutput;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Role boundary between Sales SDK Operations and transactional database execution.
 */
interface InboundConversationResolution
{
    public function resolveInbound(ResolveInboundConversationInput $input, OperationContext $ctx): ResolveInboundConversationOutput;

    public function existsBatch(CheckEntitiesExistBatchInput $input, OperationContext $ctx): CheckEntitiesExistBatchOutput;

    public function claimConversation(ClaimConversationInput $input, OperationContext $ctx): ClaimConversationOutput;
}
