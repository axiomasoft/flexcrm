<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Tax;

use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Documents\Data\DocumentTaxLineSnapshot;
use Billium\Documents\Data\DocumentTaxSnapshot;
use Billium\Documents\Data\TaxSnapshotRequest;
use Billium\Documents\Enums\DiscountTaxOrder;
use Billium\Documents\Enums\TaxConvention;
use Brick\Math\BigInteger;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuTaxRegime;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatCalculator;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatRate;
use InvalidArgumentException;

final readonly class RuDocumentTaxSnapshotAdapter implements DocumentTaxSnapshotPort
{
    public function __construct(private SellerTaxProfileRepository $profiles, private RuVatCalculator $vat) {}

    public function resolve(TaxSnapshotRequest $request): DocumentTaxSnapshot
    {
        $frozenPoint = $request->buyerSnapshot['taxPoint'] ?? null;
        if (!is_string($frozenPoint) || $request->jurisdictionRef !== 'RU' || $request->currency !== 'RUB'
            || $request->currencyExponent !== 2 || $request->roundingMode !== 'half_up' || $request->lines === []) {
            throw new InvalidArgumentException('Document tax requires a frozen tax point, RU/RUB and half-up kopek rounding.');
        }
        $point = RuVatCalculator::parseTaxPoint($frozenPoint);
        $profile = $this->profiles->at($request->sellerRef, $request->environment, $point);
        $regime = RuTaxRegime::from($profile->vat_regime);
        $registry = $profile->software_registry_exempt === true;
        $rate = $this->vat->rateAt($regime, $point, $registry);
        if ($request->convention === TaxConvention::NoneDeclared && $rate !== RuVatRate::Exempt) {
            throw new InvalidArgumentException('The frozen document convention does not permit the seller VAT rate.');
        }

        $lines = [];
        $net = $tax = $gross = BigInteger::zero();
        $inclusive = $request->convention === TaxConvention::Inclusive;
        foreach ($request->lines as $line) {
            if ($line->lineRef === '' || isset($lines[$line->lineRef])
                || $line->discountMinor < 0 || $line->netMinor < 0) {
                throw new InvalidArgumentException('Invalid or duplicate frozen document line.');
            }
            // Billium's line basis already carries the payable amount after discount.
            $payable = $line->netMinor;
            $taxBase = $request->discountTaxOrder === DiscountTaxOrder::DiscountBeforeTax
                ? $payable : BigInteger::of($payable)->plus($line->discountMinor)->toInt();
            $vat = $this->vat->split($taxBase, $rate, $inclusive)['vat'];
            if ($inclusive && $vat > $payable) {
                throw new InvalidArgumentException('Inclusive VAT exceeds the discounted consideration.');
            }
            $lineNet = $inclusive ? $payable - $vat : $payable;
            $lineGross = BigInteger::of($lineNet)->plus($vat)->toInt();
            $lines[$line->lineRef] = new DocumentTaxLineSnapshot($line->lineRef, $line->taxCode,
                $rate->decimal(), $lineNet, $vat, $lineGross);
            $net = $net->plus($lineNet);
            $tax = $tax->plus($vat);
            $gross = $gross->plus($lineGross);
        }
        $digest = 'sha256:'.hash('sha256', json_encode(
            [$request->inputDigest, $profile->id, $point->format('Y-m-d\TH:i:s.uP'), array_values($lines)],
            JSON_THROW_ON_ERROR,
        ));

        return new DocumentTaxSnapshot('ru-doc-tax:'.substr($digest, 7), '1', RuVatCalculator::localDate($point),
            $request->convention, 'RUB', 2, $net->toInt(), $tax->toInt(), $gross->toInt(), array_values($lines),
            $request->inputDigest, $digest, 'flexcrm-ru-documents', '1',
            $request->convention === TaxConvention::NoneDeclared ? $regime->exemptionReason($registry) : null);
    }
}
