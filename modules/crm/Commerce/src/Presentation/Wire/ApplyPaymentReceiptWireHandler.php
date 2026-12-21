<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Presentation\Wire;

use FlexCrm\Modules\Commerce\Application\Actions\ApplyPaymentReceiptAction;
use FlexCrm\Modules\Commerce\Application\Dtos\ApplyPaymentReceiptInput;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Modules\Commerce\Infrastructure\Payment\SimulatedPaymentGateway;

/**
 * Signed Wire callback handler for `crm.commerce.apply_payment_receipt`.
 * Enforces dedicated simulator principal (`payment-simulator`) and RFC 8785 JCS signature (S02).
 */
final readonly class ApplyPaymentReceiptWireHandler
{
    public const string WIRE_OPERATION = 'crm.commerce.apply_payment_receipt';

    public function __construct(
        private SimulatedPaymentGateway $gateway,
        private ApplyPaymentReceiptAction $action,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @param array{reservationReleased?: bool} $options
     * @return array<string, mixed>
     */
    public function handle(string $principal, array $payload, string $signature, array $options = []): array
    {
        if (! $this->gateway->verifyCallback($principal, $payload, $signature)) {
            throw CommerceProblems::denied();
        }

        $input = ApplyPaymentReceiptInput::fromArray($principal, $payload);

        return $this->action->execute($input, $options);
    }
}
