<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Dtos;

use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use InvalidArgumentException;

final readonly class PrepareDealQuoteInput
{
    /**
     * @param list<array{line_id: string, variant_id: string, quantity: int, unit_price_minor?: int|string}> $lines
     * @param array<string, mixed>|null $shippingAddress
     * @param array<string, mixed>|null $billingAddress
     */
    public function __construct(
        public string $dealId,
        public ?int $dealVersion,
        public string $businessUnitId,
        public string $buyerId,
        public ?string $currency,
        public ?string $note,
        public array $lines,
        public ?array $shippingAddress = null,
        public ?array $billingAddress = null,
        public ?string $idempotencyKey = null,
    ) {}

    /** @param array<string, mixed> $input */
    public static function fromArray(array $input, ?string $idempotencyKey = null): self
    {
        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($input);
        } catch (InvalidArgumentException) {
            throw CommerceProblems::invalid();
        }

        $lines = $input['lines'] ?? null;
        if (!is_array($lines) || $lines === []) {
            throw CommerceProblems::invalid();
        }

        $normalizedLines = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw CommerceProblems::invalid();
            }
            $qty = $line['quantity'] ?? null;
            if (!is_int($qty) || $qty < 1 || $qty > 1_000_000) {
                throw CommerceProblems::invalid();
            }
            $normalized = [
                'line_id' => (string) ($line['line_id'] ?? ''),
                'variant_id' => strtolower((string) ($line['variant_id'] ?? '')),
                'quantity' => $qty,
            ];
            if (array_key_exists('unit_price_minor', $line)) {
                $normalized['unit_price_minor'] = $line['unit_price_minor'];
            }
            $normalizedLines[] = $normalized;
        }

        $dealVersion = null;
        if (array_key_exists('deal_version', $input) && $input['deal_version'] !== null) {
            if (!is_int($input['deal_version']) || $input['deal_version'] < 1) {
                throw CommerceProblems::invalid();
            }
            $dealVersion = $input['deal_version'];
        }

        return new self(
            dealId: strtolower((string) ($input['deal_id'] ?? '')),
            dealVersion: $dealVersion,
            businessUnitId: strtolower((string) ($input['business_unit_id'] ?? '')),
            buyerId: strtolower((string) ($input['buyer_id'] ?? '')),
            currency: isset($input['currency']) ? (string) $input['currency'] : null,
            note: isset($input['note']) ? (string) $input['note'] : null,
            lines: $normalizedLines,
            shippingAddress: is_array($input['shipping_address'] ?? null) ? $input['shipping_address'] : null,
            billingAddress: is_array($input['billing_address'] ?? null) ? $input['billing_address'] : null,
            idempotencyKey: $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : null,
        );
    }

    /** @return array<string, mixed> */
    public function toWorkflowInput(): array
    {
        $payload = [
            'deal_id' => $this->dealId,
            'business_unit_id' => $this->businessUnitId,
            'buyer_id' => $this->buyerId,
            'lines' => $this->lines,
        ];
        if ($this->currency !== null) {
            $payload['currency'] = $this->currency;
        }
        if ($this->note !== null) {
            $payload['note'] = $this->note;
        }
        if ($this->shippingAddress !== null) {
            $payload['shipping_address'] = $this->shippingAddress;
        }
        if ($this->billingAddress !== null) {
            $payload['billing_address'] = $this->billingAddress;
        }

        return $payload;
    }
}
