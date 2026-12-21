<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Dtos;

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use InvalidArgumentException;

final readonly class ApplyPaymentReceiptInput
{
    /**
     * @param array<string, mixed> $rawPayload
     */
    public function __construct(
        public string $receiptKind,
        public string $principal,
        public string $gateway,
        public string $externalEventId,
        public string $orderId,
        public string $storeId,
        public string $eventType,
        public int $amountMinor,
        public string $currency,
        public ?string $attemptId = null,
        public ?string $paymentId = null,
        public ?string $paymentReference = null,
        public ?string $externalPaymentId = null,
        public ?string $refundId = null,
        public ?string $refundReference = null,
        public ?string $externalRefundId = null,
        public ?string $occurredAt = null,
        public array $rawPayload = [],
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(string $principal, array $data): self
    {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($data);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }

        $receiptKind = strtolower(trim((string) ($data['receiptKind'] ?? '')));
        if (! in_array($receiptKind, ['payment', 'refund'], true)) {
            throw CommerceProblems::invalid();
        }

        $gateway = trim((string) ($data['gateway'] ?? ''));
        $externalEventId = trim((string) ($data['externalEventId'] ?? ''));
        $orderId = strtolower(trim((string) ($data['orderId'] ?? '')));
        $storeId = strtolower(trim((string) ($data['storeId'] ?? '')));
        $eventType = strtolower(trim((string) ($data['eventType'] ?? '')));
        $amountMinor = $data['amountMinor'] ?? null;
        $currency = strtoupper(trim((string) ($data['currency'] ?? '')));

        if (
            $principal === ''
            || $gateway === ''
            || $externalEventId === ''
            || $orderId === ''
            || $storeId === ''
            || ! is_int($amountMinor)
            || $amountMinor <= 0
            || strlen($currency) !== 3
        ) {
            throw CommerceProblems::invalid();
        }

        $paymentReference = self::nullableString($data['paymentReference'] ?? null);
        $externalPaymentId = self::nullableString($data['externalPaymentId'] ?? null);
        $refundReference = self::nullableString($data['refundReference'] ?? null);
        $externalRefundId = self::nullableString($data['externalRefundId'] ?? null);

        if ($receiptKind === 'payment') {
            if (! in_array($eventType, ['authorized', 'captured', 'failed', 'cancelled'], true)) {
                throw CommerceProblems::invalid();
            }
            if ($paymentReference === null && $externalPaymentId === null) {
                throw CommerceProblems::invalid();
            }
        } else {
            if (! in_array($eventType, ['succeeded', 'failed'], true)) {
                throw CommerceProblems::invalid();
            }
            if ($refundReference === null && $externalRefundId === null) {
                throw CommerceProblems::invalid();
            }
        }

        return new self(
            receiptKind: $receiptKind,
            principal: $principal,
            gateway: $gateway,
            externalEventId: $externalEventId,
            orderId: $orderId,
            storeId: $storeId,
            eventType: $eventType,
            amountMinor: $amountMinor,
            currency: $currency,
            attemptId: self::nullableUuid($data['attemptId'] ?? null),
            paymentId: self::nullableUuid($data['paymentId'] ?? null),
            paymentReference: $paymentReference,
            externalPaymentId: $externalPaymentId,
            refundId: self::nullableUuid($data['refundId'] ?? null),
            refundReference: $refundReference,
            externalRefundId: $externalRefundId,
            occurredAt: self::nullableString($data['occurredAt'] ?? null),
            rawPayload: $data,
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function nullableUuid(mixed $value): ?string
    {
        $s = self::nullableString($value);

        return $s === null ? null : strtolower($s);
    }
}
