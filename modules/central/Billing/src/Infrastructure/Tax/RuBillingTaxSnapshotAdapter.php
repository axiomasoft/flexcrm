<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Infrastructure\Tax;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Billing\Domain\Tax\RuTaxRegime;
use FlexCrm\Modules\Billing\Domain\Tax\RuVatCalculator;
use FlexCrm\Modules\Billing\Domain\Tax\RuVatRate;
use FlexCrm\Modules\Billing\Domain\Tax\TaxCorrectionPolicySnapshot;
use FlexCrm\Modules\Billing\Domain\Tax\TaxCorrectionRequest;
use FlexCrm\Modules\Billing\Domain\Tax\TaxMode;
use FlexCrm\Modules\Billing\Domain\Tax\TaxResolutionRequest;
use FlexCrm\Modules\Billing\Domain\Tax\TaxSnapshot;
use FlexCrm\Modules\Billing\Domain\Tax\TaxSnapshotKind;
use InvalidArgumentException;

final readonly class RuBillingTaxSnapshotAdapter
{
    private const string VERSION = '1';

    public function __construct(
        private SellerTaxProfileRepository $profiles,
        private RuVatCalculator $vat,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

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
        $digest = 'sha256:'.hash('sha256', $this->jcs->canonicalizeValue(
            [$profile->id, $request->componentRef, $request->inputDigest, $rate->value, $request->taxPoint->format('Y-m-d\TH:i:s.u\Z')],
            zeroFloat: true,
        ));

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
        $evidence = 'sha256:'.hash('sha256', $this->jcs->canonicalizeValue(get_object_vars($original), zeroFloat: true));
        if ($request->jurisdiction !== 'RU' || $original->jurisdiction !== 'RU'
            || $original->taxPoint != $request->originalTaxPoint || !hash_equals($evidence, $request->originalTaxSnapshotDigest)) {
            throw new InvalidArgumentException('Correction does not match the original frozen tax snapshot.');
        }
        $selectedDigest = 'sha256:'.hash('sha256', $this->jcs->canonicalizeValue([$request->inputDigest, $evidence, self::VERSION], zeroFloat: true));
        $selected = new TaxSnapshot('ru-tax:'.substr($selectedDigest, 7), TaxSnapshotKind::Correction, $original->mode,
            $original->jurisdiction, $original->taxCode, $original->rate, $original->effectiveDate, $original->taxPoint,
            $original->noTaxReason, 'flexcrm-ru', self::VERSION, $request->inputDigest, $evidence);

        return new TaxCorrectionPolicySnapshot('ru-original-rate', self::VERSION, 'original_rate', $selected,
            $request->correctionEffectiveDate, null, $request->inputDigest, $selectedDigest, self::VERSION);
    }
}
