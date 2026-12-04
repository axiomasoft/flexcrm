<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Actions;

use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GrantCreditPackInput
{
    public function __construct(
        public int $packQuantity,
        public string $invoiceId,
        public string $packSlotKey = ControLlmMeteringService::DEFAULT_PACK_SLOT,
    ) {}
}

final readonly class GrantCreditPackOutput
{
    public function __construct(
        public string $packSlotKey,
        public int $packQuantity,
        public int $grantedMinor,
        public int $reservedMinor,
        public int $capturedMinor,
        public int $availableMinor,
        public string $updatedAt,
    ) {}
}

#[Operation(
    id: 'ai_metering.credits.grant_pack',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Grant purchased AI credit packs into the account ControLLM quota balance.',
)]
#[RequiresPermission('ai_metering.credits.grant')]
final readonly class GrantCreditPackAction
{
    public function __construct(
        private ControLlmMeteringService $metering,
    ) {}

    #[\NoDiscard]
    public function execute(GrantCreditPackInput $in, OperationContext $ctx): GrantCreditPackOutput
    {
        $balance = $this->metering->grantPackCredits(
            accountId: $ctx->accountId->value,
            packQuantity: $in->packQuantity,
            operationId: $ctx->operationId->value,
            invoiceId: $in->invoiceId,
            packSlotKey: $in->packSlotKey,
        );

        return new GrantCreditPackOutput(
            packSlotKey: $in->packSlotKey,
            packQuantity: $in->packQuantity,
            grantedMinor: $balance['granted_minor'],
            reservedMinor: $balance['reserved_minor'],
            capturedMinor: $balance['captured_minor'],
            availableMinor: $balance['available_minor'],
            updatedAt: $balance['updated_at'],
        );
    }
}
