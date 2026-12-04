<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Contact\ChannelNormalizer;
use FlexCrm\Modules\Sales\Domain\Counterparty\Inn;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use InvalidArgumentException;

/**
 * Normalized counterparty identifier used for PG 19 `ON CONFLICT DO SELECT` idempotent upserts (`sales.counterparty_identifiers`).
 */
final readonly class CounterpartyIdentifier
{
    public string $normalizedValue;

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $entityKind,
        public string $entityId,
        public string $normalizedType,
        string $rawValue,
        public bool $isPrimary = false,
        public ?string $createdAt = null,
    ) {
        if (! in_array($entityKind, ['company', 'contact'], true)) {
            throw SalesProblems::invalidInput('CounterpartyIdentifier entity_kind must be company or contact.');
        }

        if (! in_array($normalizedType, ['inn', 'phone', 'email'], true)) {
            throw SalesProblems::invalidInput('CounterpartyIdentifier normalized_type must be inn, phone, or email.');
        }

        try {
            $this->normalizedValue = match ($normalizedType) {
                'inn' => (new Inn(trim($rawValue)))->value,
                'phone' => ChannelNormalizer::phone($rawValue),
                'email' => ChannelNormalizer::email($rawValue),
            };
        } catch (InvalidArgumentException $e) {
            throw SalesProblems::invalidInput($e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        return new self(
            id: (string) $row['id'],
            accountId: (string) ($row['account_id'] ?? ''),
            companyId: (string) $row['company_id'],
            entityKind: (string) $row['entity_kind'],
            entityId: (string) $row['entity_id'],
            normalizedType: (string) $row['normalized_type'],
            rawValue: (string) $row['normalized_value'],
            isPrimary: (bool) ($row['is_primary'] ?? false),
            createdAt: isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toRecord(): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->accountId,
            'company_id' => $this->companyId,
            'entity_kind' => $this->entityKind,
            'entity_id' => $this->entityId,
            'normalized_type' => $this->normalizedType,
            'normalized_value' => $this->normalizedValue,
            'is_primary' => $this->isPrimary,
            'created_at' => $this->createdAt,
        ];
    }
}
