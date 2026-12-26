<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Immutable authoritative Commerce snapshot for a specific `(sourceInvoiceId, settlementPartId, snapshotRevision)`
 * (`C44a`, `urn:flexcrm:crm:aifina.commerce_invoice_draft.v2`, `S02`, `S11`, zero floats).
 */
final readonly class AuthoritativeInvoiceSnapshot
{
    public const string UUID_V7_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
    public const string DIR_ULID_PATTERN = '/\Adir_[0-9A-HJKMNP-TV-Z]{26}\z/';
    public const string SETTLEMENT_PART_PATTERN = '/\A[A-Za-z0-9._-]{1,64}\z/';
    public const string DATE_PATTERN = '/\A\d{4}-\d{2}-\d{2}\z/';

    /** @var non-empty-list<AuthoritativeInvoiceLine> */
    public array $lines;

    /**
     * @param list<AuthoritativeInvoiceLine> $lines
     */
    public function __construct(
        public string $accountId,
        public string $companyId,
        public ?string $dealId,
        public string $sourceInvoiceId,
        public string $sourceNumber,
        public string $settlementPartId,
        public int $snapshotRevision,
        public string $economicDate,
        public string $directionId,
        public string $accountingDirection,
        public string $counterpartyEntityRef,
        public string $counterpartyInn,
        public ?string $counterpartyKpp,
        public string $currency,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        array $lines,
        public ?string $leaderMode = null,
        public ?string $delegationRef = null,
        public string $targetKind = 'commercial_invoice_draft',
        public string $sourceKind = 'commerce.invoice',
    ) {
        if (preg_match(self::UUID_V7_PATTERN, $this->accountId) !== 1 || preg_match(self::UUID_V7_PATTERN, $this->companyId) !== 1) {
            self::invalid('commerce.invalid_snapshot_scope', 'Snapshot accountId and companyId must be valid UUIDv7.');
        }
        if ($this->dealId === null || preg_match(self::UUID_V7_PATTERN, $this->dealId) !== 1) {
            self::invalid('commerce.snapshot_deal_missing', 'Snapshot dealId is required and must be a valid UUIDv7.');
        }
        if (preg_match(self::UUID_V7_PATTERN, $this->sourceInvoiceId) !== 1) {
            self::invalid('commerce.invalid_snapshot_source', 'Snapshot sourceInvoiceId must be a valid UUIDv7.');
        }
        if (trim($this->sourceNumber) === '') {
            self::invalid('commerce.invalid_snapshot_source', 'Snapshot sourceNumber must be non-empty.');
        }
        if (preg_match(self::SETTLEMENT_PART_PATTERN, $this->settlementPartId) !== 1) {
            self::invalid('commerce.invalid_settlement_part', 'Snapshot settlementPartId is invalid or missing.');
        }
        if ($this->snapshotRevision < 1) {
            self::invalid('commerce.invalid_snapshot_revision', 'Snapshot revision must be >= 1.');
        }
        if (preg_match(self::DATE_PATTERN, $this->economicDate) !== 1) {
            self::invalid('commerce.invalid_snapshot_date', 'Snapshot economicDate must be YYYY-MM-DD.');
        }
        if (preg_match(self::DIR_ULID_PATTERN, $this->directionId) !== 1) {
            self::invalid('commerce.invalid_direction_id', 'Snapshot directionId must match dir_<ULID>.');
        }
        if ($this->accountingDirection !== 'receivable_sale') {
            self::invalid('commerce.invalid_accounting_direction', 'Commercial invoice draft requires accountingDirection "receivable_sale".');
        }
        if (trim($this->counterpartyEntityRef) === '' || preg_match('/\A(?:\d{10}|\d{12})\z/', $this->counterpartyInn) !== 1) {
            self::invalid('commerce.invalid_counterparty', 'Snapshot counterparty entityRef and 10/12-digit INN are required.');
        }
        if ($this->counterpartyKpp !== null && preg_match('/\A\d{9}\z/', $this->counterpartyKpp) !== 1) {
            self::invalid('commerce.invalid_counterparty', 'Snapshot counterparty KPP must be null or 9 digits.');
        }
        if (preg_match('/\A[A-Z]{3}\z/', $this->currency) !== 1) {
            self::invalid('commerce.invalid_currency', 'Snapshot currency must be uppercase 3-letter ISO-4217.');
        }
        if ($lines === []) {
            self::invalid('commerce.snapshot_lines_missing', 'Authoritative invoice snapshot requires at least one line.');
        }

        $sumNet = 0;
        $sumVat = 0;
        $sumGross = 0;
        foreach ($lines as $line) {
            if ($line->currency !== $this->currency) {
                self::invalid('commerce.snapshot_currency_mismatch', 'All snapshot lines must match document currency.');
            }
            $sumNet += $line->netMinor;
            $sumVat += $line->vatMinor;
            $sumGross += $line->grossMinor;
        }
        if (
            $this->totalGrossMinor !== $this->totalNetMinor + $this->totalVatMinor
            || $sumNet !== $this->totalNetMinor
            || $sumVat !== $this->totalVatMinor
            || $sumGross !== $this->totalGrossMinor
        ) {
            self::invalid(
                'commerce.snapshot_totals_mismatch',
                sprintf(
                    'Snapshot totals (%d + %d = %d) do not match line sums (%d + %d = %d).',
                    $this->totalNetMinor,
                    $this->totalVatMinor,
                    $this->totalGrossMinor,
                    $sumNet,
                    $sumVat,
                    $sumGross,
                ),
            );
        }

        $this->lines = $lines;
    }

    /**
     * Builds the immutable v2 `document` payload hashed by RFC 8785 JCS into `bodyDigestSha256` (`h_r`).
     * Transport fields (`eventId`, `sessionId`, `jti`, URL, delivery timestamps) are intentionally excluded.
     *
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toV2DocumentArray(): array
    {
        return [
            'accountingDirection' => $this->accountingDirection,
            'counterparty' => [
                'entityRef' => $this->counterpartyEntityRef,
                'inn' => $this->counterpartyInn,
                'kpp' => $this->counterpartyKpp,
            ],
            'currency' => $this->currency,
            'dealId' => $this->dealId,
            'directionId' => $this->directionId,
            'economicDate' => $this->economicDate,
            'lines' => array_map(
                static fn (AuthoritativeInvoiceLine $line): array => $line->toV2DocumentLineArray(),
                $this->lines,
            ),
            'sourceKind' => $this->sourceKind,
            'sourceNumber' => $this->sourceNumber,
            'totals' => [
                'gross' => ['minor' => (string) $this->totalGrossMinor, 'currency' => $this->currency],
                'net' => ['minor' => (string) $this->totalNetMinor, 'currency' => $this->currency],
                'vat' => ['minor' => (string) $this->totalVatMinor, 'currency' => $this->currency],
            ],
        ];
    }

    private static function invalid(string $code, string $detail): never
    {
        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: $code,
            detail: $detail,
            httpStatusOverride: 422,
        );
    }
}
