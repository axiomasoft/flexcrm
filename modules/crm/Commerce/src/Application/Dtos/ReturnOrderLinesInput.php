<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Dtos;

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use InvalidArgumentException;

final readonly class ReturnOrderLinesInput
{
    /**
     * @param list<array{orderLineId: string, quantity: int, reason: string}> $lines
     */
    public function __construct(
        public string $orderId,
        public string $returnRequestRef,
        public array $lines,
        public ?int $refundAmountMinor = null,
        public ?string $currency = null,
        public ?string $paymentId = null,
        public ?string $clientKey = null,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(string $orderId, array $data, ?string $clientKey = null): self
    {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($data);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }

        $orderId = strtolower(trim($orderId));
        $returnRequestRef = strtolower(trim((string) ($data['returnRequestRef'] ?? '')));
        $rawLines = $data['lines'] ?? null;

        if ($orderId === '' || $returnRequestRef === '' || ! is_array($rawLines) || $rawLines === []) {
            throw CommerceProblems::invalid();
        }

        $lines = [];
        foreach ($rawLines as $line) {
            if (! is_array($line)) {
                throw CommerceProblems::invalid();
            }
            $lineId = strtolower(trim((string) ($line['orderLineId'] ?? '')));
            $qty = $line['quantity'] ?? null;
            if ($lineId === '' || ! is_int($qty) || $qty <= 0) {
                throw CommerceProblems::invalid();
            }
            $lines[] = [
                'orderLineId' => $lineId,
                'quantity' => $qty,
                'reason' => trim((string) ($line['reason'] ?? '')),
            ];
        }

        $refundAmountMinor = $data['refundAmountMinor'] ?? null;
        if ($refundAmountMinor !== null && (! is_int($refundAmountMinor) || $refundAmountMinor <= 0)) {
            throw CommerceProblems::invalid();
        }

        $currency = isset($data['currency']) && is_string($data['currency']) && trim($data['currency']) !== ''
            ? strtoupper(trim($data['currency']))
            : null;
        if ($refundAmountMinor !== null && ($currency === null || strlen($currency) !== 3)) {
            throw CommerceProblems::invalid();
        }

        $paymentId = isset($data['paymentId']) && is_string($data['paymentId']) && trim($data['paymentId']) !== ''
            ? strtolower(trim($data['paymentId']))
            : null;

        return new self(
            orderId: $orderId,
            returnRequestRef: $returnRequestRef,
            lines: $lines,
            refundAmountMinor: $refundAmountMinor,
            currency: $currency,
            paymentId: $paymentId,
            clientKey: $clientKey,
        );
    }
}
