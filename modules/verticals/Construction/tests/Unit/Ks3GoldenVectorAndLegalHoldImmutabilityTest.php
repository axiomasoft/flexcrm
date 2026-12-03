<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Tests\Unit;

use FlexCrm\Verticals\Construction\Domain\ConstructionStateMachine;
use FlexCrm\Verticals\Construction\Domain\Ks3CumulativeCalculator;
use FlexCrm\Verticals\Construction\Domain\Problems\ConstructionProblems;
use PHPUnit\Framework\TestCase;

final class Ks3GoldenVectorAndLegalHoldImmutabilityTest extends TestCase
{
    public function testCumulativeKopeksAndDeductionsMatchGoldenVector(): void
    {
        self::assertSame([
            'vat_rate_bps' => 2200,
            'period_excl_vat_minor' => 100_000_000,
            'period_vat_minor' => 22_000_000,
            'period_incl_vat_minor' => 122_000_000,
            'cum_since_start_excl_vat_minor' => 110_000_000,
            'cum_since_year_excl_vat_minor' => 104_000_000,
            'retention_minor' => 6_100_000,
            'advance_offset_minor' => 36_600_000,
            'gc_fee_minor' => 4_880_000,
            'net_payable_minor' => 74_420_000,
        ], (new Ks3CumulativeCalculator())->calculate(100_000_000, 10_000_000, 4_000_000,
            retentionBps: 500, advanceOffsetBps: 3000, gcFeeBps: 400));
    }

    public function testLockedActStateAndProblemContract(): void
    {
        self::assertTrue(ConstructionStateMachine::allows('signed_locked', 'sent_edo'));
        self::assertFalse(ConstructionStateMachine::allows('signed_locked', 'pending_sign'));
        self::assertFalse(ConstructionStateMachine::allows('rejected', 'draft'));
        $overbilling = ConstructionProblems::databaseProblem('23514', 'ERROR: CNS_OVERBILLING_LIMIT_EXCEEDED');
        self::assertSame(409, $overbilling->httpStatus());
        self::assertSame('construction.overbilling_limit_exceeded', $overbilling->errorCode);
        self::assertSame('cns_overbilling_limit_exceeded', $overbilling->legacyV1Code());
        $legalHold = ConstructionProblems::databaseProblem('55000', 'ERROR: CNS_LEGAL_HOLD_402FZ');
        self::assertSame(423, $legalHold->httpStatus());
        self::assertSame('construction.legal_hold_402fz', $legalHold->errorCode);
        self::assertSame('cns_legal_hold_402fz', $legalHold->legacyV1Code());
    }
}
