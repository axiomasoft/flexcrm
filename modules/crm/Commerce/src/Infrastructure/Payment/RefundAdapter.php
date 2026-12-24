<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Payment;

use Commerz\Identity\IdempotencyKey;
use Commerz\Money\Money;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Sales\Payments\Data\PaymentId;
use Commerz\Sales\Refunds\Contracts\Refunds;
use Commerz\Sales\Refunds\Data\IssueRefund;
use Commerz\Sales\Returns\Data\ReturnId;
use Commerz\Sales\Refunds\Data\RecordRefundEvent;
use DateTimeImmutable;
use FlexCrm\Modules\Commerce\Application\Dtos\ApplyPaymentReceiptInput;
use FlexCrm\Modules\Commerce\Application\Dtos\ReturnOrderLinesInput;

final readonly class RefundAdapter
{
    public function __construct(private Refunds $refunds) {}

    public function issue(ReturnOrderLinesInput $input, ?string $returnId, string $refundIdemKey): array
    {
        $issued = $this->refunds->issue(new IssueRefund(
            order: OrderId::fromString($input->orderId),
            amount: Money::ofMinor($input->refundAmountMinor, $input->currency),
            payment: $input->paymentId !== null ? PaymentId::fromString($input->paymentId) : null,
            return: $returnId !== null ? ReturnId::fromString($returnId) : null,
            reason: $input->lines[0]['reason'] !== '' ? $input->lines[0]['reason'] : 'order_return',
            idempotencyKey: IdempotencyKey::of($refundIdemKey),
        ));

        return ['id' => $issued->id->value, 'status' => $issued->status->value];
    }

    public function record(ApplyPaymentReceiptInput $input, array $saved): array
    {
        $occurredAt = $input->occurredAt !== null ? new DateTimeImmutable($input->occurredAt) : new DateTimeImmutable();

        $result = $this->refunds->recordEvent(new RecordRefundEvent(
            gateway: $input->gateway,
            externalEventId: $input->externalEventId,
            succeeded: $input->eventType === 'succeeded',
            refundReference: $input->refundReference ?? ($saved['refundReference'] ?? null),
            externalRefundId: $input->externalRefundId ?? ($saved['externalRefundId'] ?? null),
            occurredAt: $occurredAt,
            payload: $input->rawPayload,
        ));

        return [
            'id' => $result->refund->value, 'duplicate' => $result->duplicate,
            'outcome' => $result->outcome->value, 'status' => $result->status->value,
        ];
    }
}
