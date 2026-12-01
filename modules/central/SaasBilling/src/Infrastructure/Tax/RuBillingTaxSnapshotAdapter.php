<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Tax;

use Billium\Rating\Contracts\TaxSnapshotPort;
use Billium\Rating\Data\Tax\TaxCorrectionPolicySnapshot;
use Billium\Rating\Data\Tax\TaxCorrectionRequest;
use Billium\Rating\Data\Tax\TaxResolutionRequest;
use Billium\Rating\Data\Tax\TaxSnapshot;
use Billium\Rating\Enums\TaxMode;
use Billium\Rating\Enums\TaxSnapshotKind;
use Billium\Rating\Internal\Canonical\CanonicalJson;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuTaxRegime;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatCalculator;
use FlexCrm\Modules\SaasBilling\Domain\Tax\RuVatRate;
use InvalidArgumentException;

final readonly class RuBillingTaxSnapshotAdapter implements TaxSnapshotPort
{
    private const string VERSION = '1';

    public function __construct(private SellerTaxProfileRepository $profiles, private RuVatCalculator $vat) {}

    public function resolve(TaxResolutionRequest $request): TaxSnapshot
    {
        if ($request->jurisdictionHint !== 'RU' || $request->currency !== 'RUB') {
            throw new InvalidArgumentException('Russian billing tax requires RU jurisdiction and RUB.');
        }
        $profile = $this->profiles->at($request->sellerRef, $request->environment, $request->taxPoint);
        $regime = RuTaxRegime::from($profile->vat_regime);
        $registry = $profile->software_registry_exempt === true;
        $rate = $this->vat->rateAt($regime, $request->taxPoint, $registry);
        $effective = $profile->valid_from === null
            ? $request->taxPoint->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0, 0)
            : new DateTimeImmutable($profile->valid_from);
        $standardCutover = new DateTimeImmutable('2026-01-01T00:00:00+03:00');
        if ($rate === RuVatRate::Standard22 && $effective < $standardCutover) {
            $effective = $standardCutover;
        }
        $digest = CanonicalJson::digest([$profile->id, $request->componentRef, $request->inputDigest, $rate, $request->taxPoint]);

        return new TaxSnapshot('ru-tax:'.substr($digest, 7), TaxSnapshotKind::Standard,
            $rate === RuVatRate::Exempt ? TaxMode::NoneDeclared : TaxMode::Exclusive, 'RU',
            $registry ? 'ru_software_registry' : 'ru_vat', $rate->decimal(), $effective, $request->taxPoint,
            $regime->exemptionReason($registry), 'flexcrm-ru', self::VERSION, $request->inputDigest, $digest);
    }

    public function resolveCorrection(TaxCorrectionRequest $request): TaxCorrectionPolicySnapshot
    {
        $original = $this->profiles->originalRatingSnapshot(
            $request->sellerRef, $request->environment, $request->parentOccurrenceRef, $request->originalTaxSnapshotRef,
        );
        $evidence = CanonicalJson::digest($original);
        if ($request->jurisdiction !== 'RU' || $original->jurisdiction !== 'RU'
            || $original->taxPoint != $request->originalTaxPoint || !hash_equals($evidence, $request->originalTaxSnapshotDigest)) {
            throw new InvalidArgumentException('Correction does not match the original frozen tax snapshot.');
        }
        $selectedDigest = CanonicalJson::digest([$request->inputDigest, $evidence, self::VERSION]);
        $selected = new TaxSnapshot('ru-tax:'.substr($selectedDigest, 7), TaxSnapshotKind::Correction, $original->mode,
            $original->jurisdiction, $original->taxCode, $original->rate, $original->effectiveDate, $original->taxPoint,
            $original->noTaxReason, 'flexcrm-ru', self::VERSION, $request->inputDigest, $evidence);

        return new TaxCorrectionPolicySnapshot('ru-original-rate', self::VERSION, 'original_rate', $selected,
            $request->correctionEffectiveDate, null, $request->inputDigest, $selectedDigest, self::VERSION);
    }
}
