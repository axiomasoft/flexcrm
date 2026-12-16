<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use InvalidArgumentException;

/** Server-side snapshot of one payer's accepted order. Never hydrate from a browser payment callback. */
final readonly class CheckoutPaymentIntent
{
    private function __construct(
        public string $orderId,
        public string $operationId,
        public string $payerId,
        public string $sellerRef,
        public string $environment,
        public DateTimeImmutable $acceptedAt,
        public MoneyAmount $total,
    ) {
        UuidV7::assertValid($orderId, 'orderId');
        UuidV7::assertValid($operationId, 'operationId');
        if (trim($payerId) === '' || trim($sellerRef) === '' || !in_array($environment, ['test', 'live'], true)
            || !$total->isPositive() || $total->currency !== 'RUB') {
            throw new InvalidArgumentException('Payment requires a payer, seller, environment and a positive RUB total.');
        }
    }

    public static function fromOrder(CheckoutOrder $order): self
    {
        if ($order->operationId === null || $order->acceptedAt === null || $order->acceptedAt >= $order->expiresAt) {
            throw new InvalidArgumentException('The payment operation was not accepted within the quote window.');
        }
        $total = MoneyAmount::zero();
        $seen = [];
        foreach ($order->quote['lines'] as $line) {
            $id = UuidV7::assertValid($line['order_line_id'], 'orderLineId');
            if (isset($seen[$id]) || !is_int($line['gross_minor']) || $line['gross_minor'] <= 0) {
                throw new InvalidArgumentException('Expected unique lines with a positive amount.');
            }
            $seen[$id] = true;
            $total = $total->plus(MoneyAmount::ofMinor($line['gross_minor']));
        }
        if ($order->quote['currency'] !== 'RUB' || $total->toInt() !== $order->quote['gross_minor']) {
            throw new InvalidArgumentException('The order total does not match the reserved lines.');
        }

        return new self($order->id, $order->operationId, $order->owner, $order->quote['seller_ref'],
            $order->quote['environment'], $order->acceptedAt, $total);
    }

    /** @param non-empty-array<string, TariffQuoteBreakdown> $lines Accepted quotes keyed by order line UUID. */
    public static function fromLockedQuotes(
        string $orderId,
        string $operationId,
        string $payerId,
        string $sellerRef,
        string $environment,
        DateTimeImmutable $acceptedAt,
        array $lines,
    ): self {
        $total = MoneyAmount::zero('RUB');
        $seen = [];
        foreach ($lines as $lineId => $quote) {
            UuidV7::assertValid($lineId, 'orderLineId');
            if ($quote->quoteId === null || isset($seen[$quote->quoteId])
                || $quote->expiresAt === null || $acceptedAt >= $quote->expiresAt
                || !$quote->totalGross->isPositive() || $quote->currency !== 'RUB') {
                throw new InvalidArgumentException('Expected unique, valid locked quotes with a positive RUB total.');
            }
            foreach ($quote->lines as $component) {
                if ($component->sellerRef !== $sellerRef) {
                    throw new InvalidArgumentException('Split orders by seller before preparing payment.');
                }
            }
            $seen[$quote->quoteId] = true;
            $total = $total->plus($quote->totalGross);
        }
        return new self($orderId, $operationId, $payerId, $sellerRef, $environment, $acceptedAt, $total);
    }
}
