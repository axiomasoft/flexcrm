<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Queries;

use FlexCrm\Modules\Sales\Application\Dtos\CheckEntitiesExistBatchInput;
use FlexCrm\Modules\Sales\Application\Dtos\CheckEntitiesExistBatchOutput;
use FlexCrm\Modules\Sales\Application\Ports\InboundConversationResolution;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'sales.entities.exists_batch',
    mutation: false,
    summary: 'Verify existence of up to 500 CRM entities by (entity_type, entity_id)',
)]
#[ExposeWire(
    path: '/internal/v1/sales/entities/exists-batch',
    allowedCallers: ['central', 'messenger', 'files', 'feed', 'ai'],
    mutation: false,
)]
final readonly class CheckEntitiesExistBatchQuery
{
    public function __construct(
        private InboundConversationResolution $resolution,
    ) {}

    #[\NoDiscard]
    public function execute(CheckEntitiesExistBatchInput $in, OperationContext $ctx): CheckEntitiesExistBatchOutput
    {
        return $this->resolution->existsBatch($in, $ctx);
    }
}
