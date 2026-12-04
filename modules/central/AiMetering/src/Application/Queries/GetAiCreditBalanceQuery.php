<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Queries;

use FlexCrm\Modules\AiMetering\Application\Services\ControLlmMeteringService;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetAiCreditBalanceInput
{
    public function __construct(
        public bool $includePackMetadata = false,
    ) {}
}

final readonly class GetAiCreditBalanceOutput
{
    public function __construct(
        public int $grantedMinor,
        public int $reservedMinor,
        public int $capturedMinor,
        public int $availableMinor,
        public string $updatedAt,
    ) {}
}

#[Operation(
    id: 'ai_metering.usage.get_balance',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Read current granted, reserved, captured, and available AI credits for the account.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/ai-metering/balance')]
#[RequiresPermission('ai_metering.usage.read')]
final readonly class GetAiCreditBalanceQuery
{
    public function __construct(
        private ControLlmMeteringService $metering,
    ) {}

    #[\NoDiscard]
    public function execute(GetAiCreditBalanceInput $in, OperationContext $ctx): GetAiCreditBalanceOutput
    {
        $balance = $this->metering->getBalance($ctx->accountId->value);

        return new GetAiCreditBalanceOutput(
            grantedMinor: $balance['granted_minor'],
            reservedMinor: $balance['reserved_minor'],
            capturedMinor: $balance['captured_minor'],
            availableMinor: $balance['available_minor'],
            updatedAt: $balance['updated_at'],
        );
    }
}
