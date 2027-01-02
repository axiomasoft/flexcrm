<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Payment;

use FlexCrm\Modules\Billing\Domain\BillingScope;

final class RuB2bBankWirePaymentDriver extends RuPspPaymentDriver
{
    public const string DRIVER = 'ru_b2b_bank_wire';

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function dispatch(BillingScope $scope, array $payload, ?string $idempotencyKey): array
    {
        $this->credentials->assertScope($scope);

        // Settlement is initiated by the customer at their bank and observed through statements.
        return ['state' => 'unsupported', 'reason' => 'bank_wire_observation_only'];
    }
}
