<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetAccountBalanceInput
{
    public function __construct(
        public string $currencyCode = 'RUB',
    ) {}
}

final readonly class GetAccountBalanceOutput
{
    public function __construct(
        public int $balanceMinor,
        public int $reservedMinor,
        public int $availableMinor,
        public string $currencyCode,
        public string $dunningState,
    ) {}
}

#[Operation(
    id: 'billing.accounts.get_balance',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Return exact integer kopek balance, active reservation, and dunning posture for the current account.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/billing/balance')]
#[ExposeMcp(
    name: 'billing_get_account_balance',
    description: 'Read current billing account balance, reserved holds, and dunning status in integer minor units.',
    readOnlyHint: true,
)]
#[RequiresPermission('billing.portal.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetAccountBalanceQuery
{
    /**
     * @param ?Closure(string, string): ?array{balance_minor: int, reserved_minor: int, dunning_state: string} $balanceReader
     */
    public function __construct(
        private ?Closure $balanceReader = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetAccountBalanceInput $in, OperationContext $ctx): GetAccountBalanceOutput
    {
        if ($this->balanceReader === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'billing.balance_reader_unbound',
                detail: 'Billing account balance reader is not bound in the current runtime context.',
            );
        }

        $currency = strtoupper(trim($in->currencyCode));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.invalid_currency_code',
                detail: 'Currency code must be a 3-letter ISO-4217 code.',
            );
        }

        $row = ($this->balanceReader)($ctx->accountId->value, $currency);
        if ($row === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'billing.account_balance_not_found',
                detail: 'Account balance snapshot not found for currency.',
            );
        }

        $balanceMinor = (int) $row['balance_minor'];
        $reservedMinor = (int) $row['reserved_minor'];

        return new GetAccountBalanceOutput(
            balanceMinor: $balanceMinor,
            reservedMinor: $reservedMinor,
            availableMinor: max(0, $balanceMinor - $reservedMinor),
            currencyCode: $currency,
            dunningState: (string) $row['dunning_state'],
        );
    }
}
