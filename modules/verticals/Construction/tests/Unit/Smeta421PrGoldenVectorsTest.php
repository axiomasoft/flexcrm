<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use DomainException;
use FlexCrm\Verticals\Construction\Domain\Smeta\KaQuoteFreshnessPolicy;
use FlexCrm\Verticals\Construction\Domain\Smeta\Smeta421PrCalculator;
use PHPUnit\Framework\TestCase;

final class Smeta421PrGoldenVectorsTest extends TestCase
{
    public function testBimElementsAtTwentyTwoPercentVat(): void
    {
        $result = (new Smeta421PrCalculator())->calculate('bim_elements', [self::bim()], '2026-11-01', 'scale_2', ['1.8', '2']);
        self::assertSame('117360242', $result['lines_minor'][0]['direct']);
        self::assertSame('81872873', $result['lines_minor'][0]['fot']);
        self::assertSame(['4136627', '4678985'], $result['limited_costs_minor']);
        self::assertSame('238628245', $result['total_excl_vat_minor']);
        self::assertSame('52498214', $result['total_vat_minor']);
        self::assertSame('291126459', $result['total_incl_vat_minor']);
    }

    public function testBimSingleIndexUsesTheSameIndexForEveryComponent(): void
    {
        $line = self::bim();
        $line['index_smr'] = '1.25';
        unset($line['indices']);
        $result = (new Smeta421PrCalculator())->calculate('bim_smr', [$line], '2026-11-01');
        self::assertSame('2866510', $result['lines_minor'][0]['ozp']);
        self::assertSame('1333750', $result['lines_minor'][0]['em']);
        self::assertSame('387579', $result['lines_minor'][0]['zpm']);
        self::assertSame('4843750', $result['lines_minor'][0]['mat']);
    }

    public function testRimUsesDirectAndIndexedResourcePrices(): void
    {
        $result = (new Smeta421PrCalculator())->calculate('rim', [[
            'qty' => '10', 'nr_rate' => '94', 'sp_rate' => '61',
            'resources' => [
                ['component' => 'ozp', 'norm_per_unit' => '45.5', 'unit_price' => '685.40', 'source' => 'fgis'],
                ['component' => 'em', 'norm_per_unit' => '8.2', 'unit_price' => '1420', 'source' => 'gosr', 'index' => '1.2450'],
                ['component' => 'zpm', 'norm_per_unit' => '8.2', 'unit_price' => '740', 'source' => 'fgis'],
                ['component' => 'mat', 'norm_per_unit' => '12.4', 'unit_price' => '8450.00', 'source' => 'fgis'],
                ['component' => 'mat', 'norm_per_unit' => '3.5', 'unit_price' => '2150.00', 'source' => 'gosr', 'index' => '1.1820'],
            ],
        ]], '2026-11-01');
        self::assertSame('159357030', $result['lines_minor'][0]['direct']);
        self::assertSame('37253700', $result['lines_minor'][0]['fot']);
        self::assertSame('217100265', $result['total_excl_vat_minor']);
        self::assertSame('47762058', $result['total_vat_minor']);
        self::assertSame('264862323', $result['total_incl_vat_minor']);
    }

    public function testQuoteCutoffsClampToCalendarMonthsAndPp223Expires(): void
    {
        $quotes = new KaQuoteFreshnessPolicy();
        self::assertTrue($quotes->isFresh('2026-04-30', '2026-10-31'));
        self::assertFalse($quotes->isFresh('2026-04-29', '2026-10-31'));
        self::assertFalse($quotes->isFresh('2027-01-01', '2026-12-31', true));
        self::assertTrue($quotes->isFresh('2025-12-31', '2026-12-31', true));
        self::assertFalse($quotes->isFresh('2025-12-30', '2026-12-31', true));
        self::assertFalse($quotes->isFresh('2026-01-02', '2027-01-01', true));
    }

    public function testMachineWagesCannotExceedOperationCost(): void
    {
        $line = self::bim();
        $line['base']['zpm'] = '621.00';
        $this->expectExceptionMessage('E421_ZPM_EXCEEDS_EM');
        (new Smeta421PrCalculator())->calculate('bim_elements', [$line], '2026-11-01');
    }

    public function testRejectsLegacyMdsCoefficients(): void
    {
        foreach (['0.7', '0.9'] as $value) {
            $line = self::bim();
            $line['nr_factors'] = [['basis' => 'mds', 'value' => $value]];
            try {
                (new Smeta421PrCalculator())->calculate('bim_elements', [$line], '2026-11-01');
                self::fail('Legacy MDS coefficient was accepted.');
            } catch (DomainException $error) {
                self::assertSame('E421_INVALID_COEFFICIENT_BASIS', $error->getMessage());
            }
        }
    }

    public function testRejectsInvalidGgeAndUnsafeWorkbookAudit(): void
    {
        $calculator = new Smeta421PrCalculator();
        self::assertSame([['E421_GGE_SCHEMA'], null], $calculator->audit('rim', [
            'format' => 'gge', 'gge_3_01_valid' => false,
        ]));
        self::assertSame([['E421_UNSAFE_FORMULA'], null], $calculator->audit('rim', [
            'format' => 'xlsx', 'formula_injection_scan_passed' => false,
        ]));
    }

    private static function bim(): array
    {
        return [
            'qty' => '12.5000', 'base' => ['ozp' => '1450.25', 'em' => '620.80', 'zpm' => '180.40', 'mat' => '3100.00'],
            'indices' => ['ozp' => '31.45', 'em' => '12.80', 'zpm' => '31.45', 'mat' => '8.15'],
            'factors' => [
                'ozp' => [['basis' => '421pr', 'value' => '1.15'], ['basis' => '421pr', 'value' => '1.10']],
                'em' => [['basis' => '421pr', 'value' => '1.25'], ['basis' => '421pr', 'value' => '1.10']],
                'zpm' => [['basis' => '421pr', 'value' => '1.25'], ['basis' => '421pr', 'value' => '1.10']],
            ],
            'nr_rate' => '95', 'nr_factors' => [['basis' => '812pr', 'value' => '0.90']],
            'sp_rate' => '61', 'sp_factors' => [['basis' => '774pr', 'value' => '0.85']],
        ];
    }
}
