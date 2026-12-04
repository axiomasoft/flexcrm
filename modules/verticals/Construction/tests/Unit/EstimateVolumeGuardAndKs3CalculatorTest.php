<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\Entities\EstimateItem;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;
use FlexCrm\Verticals\Construction\Domain\Policies\Ks3CumulativeCalculator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/kernel/src/Problem/ProblemCategory.php';
require_once $repoRoot.'/packages/kernel/src/Problem/FieldViolation.php';
require_once $repoRoot.'/packages/kernel/src/Problem/DomainProblem.php';
require_once $repoRoot.'/packages/sdk/src/Events/Finance/VatRateCode.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Entities/EstimateItem.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Policies/EstimateVolumeGuard.php';
require_once $repoRoot.'/modules/verticals/Construction/src/Domain/Policies/Ks3CumulativeCalculator.php';

final class EstimateVolumeGuardAndKs3CalculatorTest extends TestCase
{
    #[Test]
    public function allowsWithinEstimateHeadroomAndRejectsOverclosure(): void
    {
        $guard = new EstimateVolumeGuard();
        $item = new EstimateItem(
            id: '0194f3a0-0902-7000-8000-000000000001',
            accountId: '0194f3a0-0902-7000-8000-000000000010',
            companyId: '0194f3a0-0902-7000-8000-000000000020',
            estimateId: '0194f3a0-0902-7000-8000-000000000030',
            sectionCode: 'SEC-01',
            lineNo: 1,
            normativeCode: 'ГЭСН06-01-001-01',
            itemKind: 'work',
            name: 'Monolithic slab concreting',
            okeiUnitCode: '113',
            unitLabel: 'м3',
            quantityFixed6: '100.000000',
            unitPriceNetMinor: 1500_00,
            overheadBps: 1200,
            profitBps: 800,
            lineNetMinor: 150000_00,
            internalUnitCostMinor: 1100_00,
            closedQuantityCumulFixed6: '75.500000',
        );

        $updatedCumul = $guard->addClosedQuantity($item, '24.500000');
        self::assertSame('100.000000', $updatedCumul);

        try {
            $guard->assertCanClose($item, '24.500001');
            self::fail('Expected DomainProblem when exceeding estimate headroom by 0.000001.');
        } catch (DomainProblem $problem) {
            self::assertSame('construction.estimate_volume_exceeded', $problem->errorCode);
            self::assertSame(409, $problem->httpStatus());
        }
    }

    #[Test]
    public function allocatesVat22ByHamiltonLargestRemainderAndComputesKs3Cumulatives(): void
    {
        $calculator = new Ks3CumulativeCalculator();

        // Three lines of 101 kopecks each: 3 * 101 = 303 kopecks.
        // Total VAT 22% = round(303 * 22 / 100) = round(66.66) = 67 kopecks.
        // Per line exact VAT = 22.22 -> floor 22 (sum 66), remainder 0.22 -> 1st line gets +1 = 23.
        $result = $calculator->calculate(
            periodLineNetMinors: [101, 101, 101],
            previousSinceStartNetMinor: 500_00,
            previousYtdNetMinor: 200_00,
            vatRateBps: Ks3CumulativeCalculator::vatRateBps(VatRateCode::Vat22),
        );

        self::assertSame(2200, $result['vat_rate_bps']);
        self::assertSame(303, $result['period_net_minor']);
        self::assertSame(67, $result['period_vat_minor']);
        self::assertSame(370, $result['period_gross_minor']);
        self::assertSame(503_03, $result['cumulative_since_start_minor']);
        self::assertSame(203_03, $result['cumulative_ytd_minor']);
        self::assertSame([23, 22, 22], $result['line_vat_minors']);
        self::assertSame($result['period_vat_minor'], array_sum($result['line_vat_minors']));
    }
}
