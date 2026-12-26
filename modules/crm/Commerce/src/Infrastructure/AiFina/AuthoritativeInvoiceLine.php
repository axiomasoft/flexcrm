<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Immutable authoritative Commerce snapshot line for v2 draft basis resolution (`C44a`, `S02`, zero floats).
 */
final readonly class AuthoritativeInvoiceLine
{
    public const array ALLOWED_ROUNDING_MODES = ['HALF_UP', 'HALF_EVEN', 'DOWN', 'UP', 'WHOLE_UNIT_HALF_UP'];

    public string $qtyScaled11;

    public function __construct(
        public int $lineNo,
        public string $itemCode,
        public string $description,
        public string $okeiUnitCode,
        public string $quantityFixed6,
        public int $unitPriceNetMinor,
        public int $vatRateNum,
        public int $vatRateDen,
        public string $vatRateCode,
        public string $roundingMode,
        public int $netMinor,
        public int $vatMinor,
        public int $grossMinor,
        public string $currency,
    ) {
        if ($this->lineNo < 1) {
            self::invalid('commerce.invalid_snapshot_line', 'lineNo must be >= 1.');
        }
        if (trim($this->itemCode) === '' || trim($this->description) === '') {
            self::invalid('commerce.invalid_snapshot_line', 'itemCode and description must be non-empty.');
        }
        if (preg_match('/\A[0-9]{3,4}\z/', $this->okeiUnitCode) !== 1) {
            self::invalid('commerce.invalid_snapshot_line', sprintf('Invalid OKEI unit code "%s".', $this->okeiUnitCode));
        }
        if (preg_match('/\A[A-Z]{3}\z/', $this->currency) !== 1) {
            self::invalid('commerce.invalid_snapshot_line', sprintf('Invalid currency "%s".', $this->currency));
        }
        if ($this->vatRateNum < 0 || $this->vatRateDen < 1 || trim($this->vatRateCode) === '') {
            self::invalid('commerce.invalid_snapshot_line', 'Invalid rational VAT rate.');
        }
        if (! in_array($this->roundingMode, self::ALLOWED_ROUNDING_MODES, true)) {
            self::invalid('commerce.invalid_snapshot_line', sprintf('Unsupported roundingMode "%s".', $this->roundingMode));
        }
        if ($this->grossMinor !== $this->netMinor + $this->vatMinor) {
            self::invalid(
                'commerce.snapshot_totals_mismatch',
                sprintf('Line %d gross (%d) !== net (%d) + vat (%d).', $this->lineNo, $this->grossMinor, $this->netMinor, $this->vatMinor),
            );
        }

        $this->qtyScaled11 = self::scaleFixed6To11($this->quantityFixed6);
    }

    /**
     * Exact decimal string conversion: quantityFixed6 * 10^5 -> qtyScaled11 (zero float, overflow-safe).
     */
    #[\NoDiscard]
    public static function scaleFixed6To11(string $fixed6): string
    {
        if (preg_match('/\A(-?)([0-9]{1,12})\.([0-9]{6})\z/', $fixed6, $m) !== 1) {
            self::invalid(
                'commerce.invalid_quantity_scale',
                sprintf('quantityFixed6 "%s" must match ^-?[0-9]{1,12}\\.[0-9]{6}$.', $fixed6),
            );
        }

        $sign = $m[1];
        $digits = ltrim($m[2].$m[3], '0');
        if ($digits === '') {
            return '0';
        }

        return ($sign === '-' ? '-' : '').$digits.'00000';
    }

    /**
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function toV2DocumentLineArray(): array
    {
        return [
            'lineNo' => $this->lineNo,
            'itemCode' => $this->itemCode,
            'description' => $this->description,
            'okeiUnitCode' => $this->okeiUnitCode,
            'quantityFixed6' => $this->quantityFixed6,
            'qtyScaled11' => $this->qtyScaled11,
            'unitPriceNet' => [
                'minor' => (string) $this->unitPriceNetMinor,
                'currency' => $this->currency,
            ],
            'vatRate' => [
                'num' => $this->vatRateNum,
                'den' => $this->vatRateDen,
                'code' => $this->vatRateCode,
            ],
            'roundingMode' => $this->roundingMode,
            'totals' => [
                'net' => ['minor' => (string) $this->netMinor, 'currency' => $this->currency],
                'vat' => ['minor' => (string) $this->vatMinor, 'currency' => $this->currency],
                'gross' => ['minor' => (string) $this->grossMinor, 'currency' => $this->currency],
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
