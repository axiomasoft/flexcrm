<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Payment;

use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Payments\Contracts\Payments;
use Commerz\Sales\Payments\Data\InitiatePayment;
use Commerz\Sales\Payments\Data\RecordPaymentEvent;
use Commerz\Sales\Payments\Enums\PaymentEventType;
use DateTimeImmutable;
use FlexCrm\Modules\Commerce\Application\Dtos\ApplyPaymentReceiptInput;

final readonly class PaymentAdapter
{
    public function __construct(private Payments $payments) {}

    public function initiate(string $orderId, string $gateway, int $amountMinor, string $currency, string $idemKey, array $meta): array
    {
        $payment = $this->payments->initiate(new InitiatePayment(
            order: OrderId::fromString($orderId),
            gateway: $gateway,
            amount: Money::ofMinor($amountMinor, $currency),
            meta: $meta,
            idempotencyKey: IdempotencyKey::of($idemKey),
        ));

        return ['id' => $payment->id->value, 'status' => $payment->status->value];
    }

    public function record(ApplyPaymentReceiptInput $input, array $saved): array
    {
        $eventType = PaymentEventType::from($input->eventType);
        $occurredAt = $input->occurredAt !== null ? new DateTimeImmutable($input->occurredAt) : new DateTimeImmutable();

        $result = $this->payments->recordEvent(new RecordPaymentEvent(
            gateway: $input->gateway,
            externalEventId: $input->externalEventId,
            type: $eventType,
            paymentReference: $input->paymentReference ?? ($saved['paymentReference'] ?? null),
            externalPaymentId: $input->externalPaymentId ?? ($saved['externalPaymentId'] ?? null),
            amount: Money::ofMinor($input->amountMinor, $input->currency),
            occurredAt: $occurredAt,
            payload: $input->rawPayload,
        ));

        return [
            'id' => $result->payment->value, 'duplicate' => $result->duplicate,
            'outcome' => $result->outcome->value, 'status' => $result->status->value,
            'captured' => $eventType === PaymentEventType::Captured,
        ];
    }
}
