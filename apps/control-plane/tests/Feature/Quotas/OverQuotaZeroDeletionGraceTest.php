<?php

declare(strict_types=1);

namespace FlexCrm\ControlPlane\Tests\Feature\Quotas;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\Quotas\DowngradeGraceEvaluator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/modules/control-plane/Entitlements/src/Application/Quotas/DowngradeGraceEvaluator.php';
require_once dirname(__DIR__, 5).'/modules/control-plane/Entitlements/src/Application/Quotas/StorageGaugeRecorder.php';

#[Group('quota-unit')]
final class OverQuotaZeroDeletionGraceTest extends TestCase
{
    public function test_downgrade_is_deferred_and_freezes_only_after_fourteen_full_days(): void
    {
        $evaluator = new DowngradeGraceEvaluator();
        $end = new DateTimeImmutable('2026-10-25T02:00:00+02:00');
        $before = $end->modify('-1 second');
        $usage = ['org.seats.max' => '10', 'org.companies.max' => '3', 'storage.active_bytes' => '2', 'storage.legal_hold_bytes' => '9'];
        $limits = ['org.seats.max' => '5', 'org.companies.max' => '1', 'storage.active_bytes' => '10', 'storage.legal_hold_bytes' => '1'];
        self::assertSame($end, $evaluator->schedule($before, $end));
        self::assertSame('downgrade_scheduled', $evaluator->evaluate($end, $before, $usage, $limits)['state']);
        $entered = $evaluator->evaluate($end, $end, $usage, $limits, ['app:construction']);
        self::assertSame('grace_over_quota', $entered['state']);
        self::assertSame('entitlements.overquota.entered', $entered['event']);
        self::assertSame('2026-11-08T00:00:00+00:00', $entered['grace_until']->format(DATE_ATOM));
        self::assertSame([
            ['key' => 'org.companies.max', 'current' => '3', 'limit' => '1'],
            ['key' => 'org.seats.max', 'current' => '10', 'limit' => '5'],
            ['key' => 'app:construction', 'current' => '1', 'limit' => '0'],
        ], $entered['violations']);
        $grace = $evaluator->evaluate($end, $entered['grace_until']->modify('-1 microsecond'), $usage, $limits, previousState: 'grace_over_quota');
        self::assertSame('grace_over_quota', $grace['state']);
        self::assertNull($grace['event']);
        self::assertSame('read_only_over_quota', $evaluator->evaluate($end, $entered['grace_until'], $usage, $limits)['state']);

        $usage['org.seats.max'] = '5';
        $usage['org.companies.max'] = '1';
        self::assertSame(['state' => 'active', 'grace_until' => null, 'event' => null, 'violations' => []],
            $evaluator->evaluate($end, $entered['grace_until'], $usage, $limits));
    }

    public function test_missing_usage_is_never_assumed_to_be_zero(): void
    {
        $end = new DateTimeImmutable('2026-11-01T00:00:00Z');
        $this->expectException(InvalidArgumentException::class);
        (new DowngradeGraceEvaluator())->evaluate($end, $end, [], ['org.seats.max' => '5']);
    }
}
