<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

use DateTimeImmutable;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class CheckoutOrder
{
    public string $quoteHash;

    /** @param array<string, mixed> $quote Server-calculated price, terms and reserved CRM identifiers. */
    public function __construct(
        public string $id,
        public string $owner,
        public array $quote,
        public DateTimeImmutable $expiresAt,
        public ?string $operationId = null,
        public ?DateTimeImmutable $acceptedAt = null,
    ) {
        $this->quoteHash = hash('sha256', (new JcsCanonicalizer())->canonicalizeValue([
            'id' => $id,
            'owner' => $owner,
            'expires_at' => $expiresAt->getTimestamp(),
            'quote' => $quote,
        ], zeroFloat: true));
    }

    public function assertPayable(string $expectedHash, DateTimeImmutable $now): void
    {
        if (!hash_equals($this->quoteHash, $expectedHash)
            || ($this->operationId === null && $this->expiresAt <= $now)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'billing.pricing_quote_expired_or_stale',
                'The quote has changed or expired. Request a new quote.');
        }
    }

    /** @return array<string, mixed> */
    public function receipt(DateTimeImmutable $now): array
    {
        return [
            'order_id' => $this->id,
            'operation_id' => $this->operationId,
            'status' => $this->operationId !== null ? 'payment_pending' : ($this->expiresAt <= $now ? 'expired' : 'quoted'),
            'quote_hash' => $this->quoteHash,
            'expires_at' => $this->expiresAt->format(DATE_ATOM),
            'quote' => $this->quote,
        ];
    }
}
