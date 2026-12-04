<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Presentation;

use Brick\Math\BigDecimal;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks3Certificate;

/**
 * Pure presentation data mapper building Typst JSON contexts for `templates/ks2_act.typ`
 * and `templates/ks3_certificate.typ` (strictly zero float, zero manual HTTP controllers).
 */
final readonly class KsTypstContextBuilder
{
    /**
     * @param list<Ks2Line> $lines
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function buildKs2Context(
        Ks2Act $act,
        array $lines,
        ConstructionSite $site,
        string $estimateNumber,
        string $counterpartyName,
        string $counterpartyInn,
    ): array {
        $mappedLines = [];
        foreach ($lines as $line) {
            $mappedLines[] = [
                'line_no' => $line->lineNo,
                'normative_code' => $line->normativeCode,
                'work_name' => $line->workName,
                'okei_unit_code' => $line->okeiUnitCode,
                'quantity' => $line->quantityFixed6,
                'unit_price_display' => self::formatMinor($line->unitPriceNetMinor),
                'net_display' => self::formatMinor($line->lineNetMinor),
                'vat_display' => self::formatMinor($line->lineVatMinor),
                'gross_display' => self::formatMinor($line->lineGrossMinor),
            ];
        }

        return [
            'act_number' => $act->actNumber,
            'revision_no' => $act->revisionNo,
            'act_date' => $act->actDate->format('Y-m-d'),
            'period_start' => $act->periodStart->format('Y-m-d'),
            'period_end' => $act->periodEnd->format('Y-m-d'),
            'site_code' => $site->code,
            'site_name' => $site->name,
            'estimate_number' => $estimateNumber,
            'counterparty_name' => $counterpartyName,
            'counterparty_inn' => $counterpartyInn,
            'document_jcs_sha256' => $act->documentJcsSha256 ?? 'pending',
            'currency' => $act->currency,
            'total_net_display' => self::formatMinor($act->totalNetMinor),
            'total_vat_display' => self::formatMinor($act->totalVatMinor),
            'total_gross_display' => self::formatMinor($act->totalGrossMinor),
            'statutory_hold_until' => $act->statutoryHoldUntil?->format('Y-m-d') ?? 'pending',
            'lines' => $mappedLines,
        ];
    }

    /**
     * @param list<string> $includedKs2Numbers
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function buildKs3Context(
        Ks3Certificate $certificate,
        ConstructionSite $site,
        array $includedKs2Numbers,
    ): array {
        return [
            'certificate_number' => $certificate->certificateNumber,
            'certificate_date' => $certificate->certificateDate->format('Y-m-d'),
            'period_start' => $certificate->periodStart->format('Y-m-d'),
            'period_end' => $certificate->periodEnd->format('Y-m-d'),
            'site_code' => $site->code,
            'site_name' => $site->name,
            'accounting_direction' => $certificate->accountingDirection,
            'included_ks2_numbers' => implode(', ', $includedKs2Numbers),
            'cumulative_since_start_display' => self::formatMinor($certificate->cumulativeSinceStartMinor),
            'cumulative_ytd_display' => self::formatMinor($certificate->cumulativeYtdMinor),
            'period_net_display' => self::formatMinor($certificate->periodNetMinor),
            'period_vat_display' => self::formatMinor($certificate->periodVatMinor),
            'period_gross_display' => self::formatMinor($certificate->periodGrossMinor),
            'currency' => $certificate->currency,
            'statutory_hold_until' => $certificate->statutoryHoldUntil?->format('Y-m-d') ?? 'pending',
        ];
    }

    #[\NoDiscard]
    private static function formatMinor(int $minorUnits): string
    {
        return (string) BigDecimal::ofUnscaledValue($minorUnits, 2);
    }
}
