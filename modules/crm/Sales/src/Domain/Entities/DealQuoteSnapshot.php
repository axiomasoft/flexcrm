<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Entities;

use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;

/**
 * Immutable commercial quote snapshot synchronized from Commerce (`sales.deal_quote_snapshots`).
 * Uses integer minor units only (`totalGrossMinor === totalNetMinor + totalVatMinor`, zero floats).
 */
final readonly class DealQuoteSnapshot
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $dealId,
        public string $commerceQuoteId,
        public int $quoteVersion,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $currency = 'RUB',
        public string $snapshotJson = '{}',
        public ?string $syncedAt = null,
    ) {
        if ($quoteVersion < 1) {
            throw SalesProblems::invalidInput('quote_version must be >= 1.');
        }

        if ($totalNetMinor < 0 || $totalVatMinor < 0 || $totalGrossMinor !== ($totalNetMinor + $totalVatMinor)) {
            throw SalesProblems::invalidInput('Quote snapshot minor totals fail arithmetic consistency.');
        }

        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw SalesProblems::invalidInput('Quote snapshot currency must be an ISO 4217 alpha-3 code.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    #[\NoDiscard]
    public static function fromRecord(array $row): self
    {
        $snapshot = $row['snapshot_json'] ?? $row['snapshot'] ?? '{}';
        if (is_array($snapshot)) {
            $snapshot = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return new self(
            id: (string) $row['id'],
            companyId: (string) $row['company_id'],
            dealId: (string) $row['deal_id'],
            commerceQuoteId: (string) ($row['commerce_quote_id'] ?? $row['quote_id']),
            quoteVersion: (int) ($row['quote_version'] ?? 1),
            totalNetMinor: (int) $row['total_net_minor'],
            totalVatMinor: (int) $row['total_vat_minor'],
            totalGrossMinor: (int) $row['total_gross_minor'],
            currency: (string) ($row['currency'] ?? 'RUB'),
            snapshotJson: (string) $snapshot,
            syncedAt: isset($row['synced_at']) && is_string($row['synced_at']) ? $row['synced_at'] : null,
        );
    }
}
