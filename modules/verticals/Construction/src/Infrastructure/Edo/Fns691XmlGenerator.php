<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Edo;

use Brick\Math\BigDecimal;
use DOMDocument;
use DOMElement;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\Contracts\Fns691XmlBuilder;
use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;

/**
 * Generates formalized FNS Order No. ЕД-7-26/691@ XML for KS-2 acceptance acts
 * using exact `Brick\Math\BigDecimal` minor-unit formatting (strictly zero float).
 */
final readonly class Fns691XmlGenerator implements Fns691XmlBuilder
{
    public const string FORMAT_VERSION = '5.01';
    public const string KND_CODE = '1175018';

    public function buildXml(Ks2Act $act, array $lines, ConstructionSite $site, array $parties): string
    {
        if ($lines === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.fns691_empty_lines',
                detail: 'Cannot build FNS 691@ XML for a KS-2 act with zero lines.',
            );
        }

        $this->assertValidInn($parties['seller_inn'], 'seller_inn');
        $this->assertValidInn($parties['buyer_inn'], 'buyer_inn');

        if ($act->totalGrossMinor !== $act->totalNetMinor + $act->totalVatMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.fns691_totals_mismatch',
                detail: 'KS-2 act totalGrossMinor must equal totalNetMinor + totalVatMinor.',
            );
        }

        $sumNet = 0;
        $sumVat = 0;
        $sumGross = 0;
        foreach ($lines as $line) {
            if ($line->lineGrossMinor !== $line->lineNetMinor + $line->lineVatMinor) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'construction.fns691_line_totals_mismatch',
                    detail: sprintf('KS-2 line %d gross does not equal net + vat.', $line->lineNo),
                );
            }
            $sumNet += $line->lineNetMinor;
            $sumVat += $line->lineVatMinor;
            $sumGross += $line->lineGrossMinor;
        }

        if ($sumNet !== $act->totalNetMinor || $sumVat !== $act->totalVatMinor || $sumGross !== $act->totalGrossMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.fns691_header_lines_mismatch',
                detail: 'Sum of KS-2 line amounts does not match KS-2 act header totals.',
            );
        }

        $fileId = $parties['file_id'] ?? sprintf(
            'ON_AKTSMR_%s_%s_%s_%s',
            $parties['edo_receiver_id'],
            $parties['edo_sender_id'],
            $act->actDate->format('Ymd'),
            $act->id,
        );

        $doc = new DOMDocument('1.0', 'windows-1251');
        $doc->formatOutput = false;

        $root = $doc->createElement('Файл');
        $root->setAttribute('ИдФайл', $fileId);
        $root->setAttribute('ВерсФорм', self::FORMAT_VERSION);
        $root->setAttribute('ВерсПрог', 'FlexCRM-Construction-2.1');
        $doc->appendChild($root);

        $svUch = $doc->createElement('СвУчДокОбор');
        $svUch->setAttribute('ИдОтпр', $parties['edo_sender_id']);
        $svUch->setAttribute('ИдПол', $parties['edo_receiver_id']);
        $root->appendChild($svUch);

        $documentEl = $doc->createElement('Документ');
        $documentEl->setAttribute('КНД', self::KND_CODE);
        $documentEl->setAttribute('Функция', 'КС2');
        $documentEl->setAttribute('ПоФактХЖ', 'Акт о приемке выполненных работ (КС-2)');
        $documentEl->setAttribute('НаимДокОпр', 'Акт о приемке выполненных работ');
        $documentEl->setAttribute('ДатаИнфПр', $act->actDate->format('d.m.Y'));
        $documentEl->setAttribute('ВремИнфПр', '12.00.00');
        $root->appendChild($documentEl);

        $svAkt = $doc->createElement('СвАктВыпРаб');
        $svAkt->setAttribute('НомДок', $act->actNumber);
        $svAkt->setAttribute('ДатаДок', $act->actDate->format('d.m.Y'));
        $svAkt->setAttribute('НачПерОтч', $act->periodStart->format('d.m.Y'));
        $svAkt->setAttribute('ОконПерОтч', $act->periodEnd->format('d.m.Y'));
        $svAkt->setAttribute('КодОКВ', $act->currency === 'RUB' ? '643' : $act->currency);

        $svAkt->appendChild($this->buildPartyNode($doc, 'СвИсполн', $parties['seller_inn'], $parties['seller_kpp'], $parties['seller_name']));
        $svAkt->appendChild($this->buildPartyNode($doc, 'СвЗаказч', $parties['buyer_inn'], $parties['buyer_kpp'], $parties['buyer_name']));

        $svObj = $doc->createElement('СвОбъект');
        $svObj->setAttribute('КодОбъект', $site->code);
        $svObj->setAttribute('НаимОбъект', $site->name);
        $svObj->setAttribute('WbsПуть', $site->wbsPath->value);
        $svAkt->appendChild($svObj);

        $documentEl->appendChild($svAkt);

        $tabl = $doc->createElement('ТаблРаб');
        $vatLabel = $this->vatLabel($act->vatRateCode);

        foreach ($lines as $line) {
            $row = $doc->createElement('СведРаб');
            $row->setAttribute('НомСтр', (string) $line->lineNo);
            $row->setAttribute('ШифрРасц', $line->normativeCode);
            $row->setAttribute('НаимРаб', $line->workName);
            $row->setAttribute('ОКЕИ_Тов', $line->okeiUnitCode);
            $row->setAttribute('КолТов', $line->quantityFixed6);
            $row->setAttribute('ЦенаТов', self::formatMinor($line->unitPriceNetMinor));
            $row->setAttribute('СтТовБезНДС', self::formatMinor($line->lineNetMinor));
            $row->setAttribute('НалСт', $vatLabel);
            $row->setAttribute('СумНал', self::formatMinor($line->lineVatMinor));
            $row->setAttribute('СтТовУчНал', self::formatMinor($line->lineGrossMinor));
            $tabl->appendChild($row);
        }

        $totals = $doc->createElement('ВсегоКС2');
        $totals->setAttribute('СтТовБезНДСВсего', self::formatMinor($act->totalNetMinor));
        $totals->setAttribute('СумНалВсего', self::formatMinor($act->totalVatMinor));
        $totals->setAttribute('СтТовУчНалВсего', self::formatMinor($act->totalGrossMinor));
        $tabl->appendChild($totals);

        $documentEl->appendChild($tabl);

        $xml = $doc->saveXML();
        if ($xml === false) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.fns691_xml_serialize_failed',
                detail: 'Failed to serialize FNS 691@ DOMDocument.',
            );
        }

        return $xml;
    }

    #[\NoDiscard]
    public static function formatMinor(int $minorUnits): string
    {
        return (string) BigDecimal::ofUnscaledValue($minorUnits, 2);
    }

    private function buildPartyNode(
        DOMDocument $doc,
        string $tagName,
        string $inn,
        ?string $kpp,
        string $name,
    ): DOMElement {
        $party = $doc->createElement($tagName);
        $party->setAttribute('НаимОрг', $name);
        $party->setAttribute('ИННЮЛ', $inn);
        if ($kpp !== null && $kpp !== '') {
            $party->setAttribute('КПП', $kpp);
        }

        return $party;
    }

    private function assertValidInn(string $inn, string $field): void
    {
        if (preg_match('/\A(?:\d{10}|\d{12})\z/', $inn) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.fns691_invalid_inn',
                detail: sprintf('Party field "%s" INN "%s" must contain 10 or 12 digits.', $field, $inn),
            );
        }
    }

    private function vatLabel(VatRateCode $code): string
    {
        return match ($code) {
            VatRateCode::Vat22 => '22%',
            VatRateCode::Vat10 => '10%',
            VatRateCode::UsnVat7 => '7%',
            VatRateCode::UsnVat5 => '5%',
            VatRateCode::Vat0 => '0%',
            VatRateCode::Exempt149_2_26, VatRateCode::UsnNoVat => 'без НДС',
        };
    }
}
