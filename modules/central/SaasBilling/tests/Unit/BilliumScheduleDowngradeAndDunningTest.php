<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\SaasBilling\Application\ManageBilliumScheduleHandler;
use FlexCrm\Modules\SaasBilling\Application\ReconcileDunningStateHandler;
use FlexCrm\Modules\SaasBilling\Contracts\SubscriptionSchedulePort;
use FlexCrm\Modules\SaasBilling\Domain\DunningStatePolicy;
use FlexCrm\Modules\SaasBilling\Domain\LateOverdraftPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class BilliumScheduleDowngradeAndDunningTest extends TestCase
{
    public function test_mid_cycle_upgrade_uses_half_up_calendar_day_kopeks(): void
    {
        $handler = $this->handler($this->createStub(SubscriptionSchedulePort::class));
        self::assertSame(51, $handler->prorateUpgrade(
            1000, 1101, new DateTimeImmutable('2026-10-01T00:00:00+03:00'), new DateTimeImmutable('2026-10-31T00:00:00+03:00'),
            new DateTimeImmutable('2026-10-16T23:59:59+03:00'), new DateTimeZone('Europe/Moscow'),
        ));
    }

    public function test_voluntary_downgrade_only_changes_schedule_at_current_period_end(): void
    {
        $boundary = new DateTimeImmutable('2026-11-01T00:00:00Z');
        $approved = new \stdClass();
        $schedule = $this->createMock(SubscriptionSchedulePort::class);
        $schedule->expects($this->once())->method('currentPeriodEnd')->with('base', 'october')->willReturn($boundary);
        $schedule->expects($this->once())->method('applyRevision')->with('base', $approved, 'base_plan', $boundary)->willReturn(['revision' => 2]);
        $schedule->expects($this->never())->method('applyOverdraftAdjustment');

        $result = $this->handler($schedule)->scheduleDowngrade('base', 'october', 'base_plan', $approved);
        self::assertSame('downgrade_scheduled', $result['status']);
        self::assertSame($boundary, $result['effective_at']);
        self::assertSame(['revision' => 2], $result['receipt']);
    }

    public function test_overdraft_grace_and_exact_post_upd_threshold(): void
    {
        $periodEnd = new DateTimeImmutable('2026-11-01T00:00:00Z');
        $policy = new LateOverdraftPolicy();
        self::assertSame('amend_draft', $policy->adjustment($periodEnd, $periodEnd->modify('+23 hours'), 50_001, false, true));
        self::assertSame('await_issued_upd', $policy->adjustment($periodEnd, $periodEnd->modify('+24 hours'), 50_001, false, true));
        $issuedAt = $periodEnd->modify('+24 hours');
        self::assertSame('roll_forward', $policy->adjustment($periodEnd, $issuedAt, 50_000, true, true));
        self::assertSame('ukd', $policy->adjustment($periodEnd, $issuedAt, 50_001, true, true));
        self::assertSame('ukd', $policy->adjustment($periodEnd, $issuedAt, 1, true, false));
        self::assertSame('ukd', $policy->adjustment($periodEnd, $issuedAt, PHP_INT_MIN, true, true));
    }

    public function test_dunning_and_quota_deadlines_preserve_billing_and_exports(): void
    {
        $periodEnd = new DateTimeImmutable('2026-11-01T00:00:00Z');
        $policy = new DunningStatePolicy();
        $day13 = $periodEnd->modify('+14 days -1 second');
        $day14 = $periodEnd->modify('+14 days');
        self::assertSame('grace_over_quota', $policy->evaluate($day13, null, $periodEnd, true)['state']);
        self::assertSame('read_only_suspended', $policy->evaluate($day14, null, $periodEnd, true)['state']);
        self::assertSame('archived_export_only', $policy->evaluate($periodEnd->modify('+90 days'), $periodEnd, null, false)['state']);
        $handler = new ReconcileDunningStateHandler($policy, new MockClock($day14));
        $result = $handler->handle('account-1', 'invoice-1', $periodEnd, null, false, [0, 3]);
        self::assertSame('read_only_suspended', $result['state']);
        self::assertSame([7, 10], array_column($result['notices'], 'day'));
        self::assertSame($result, $handler->handle('account-1', 'invoice-1', $periodEnd, null, false, [0, 3]));

        self::assertTrue($policy->allowsRestrictedRoute($result['state'], 'POST', '/api/v1/billing/pay'));
        self::assertTrue($policy->allowsRestrictedRoute($result['state'], 'GET', '/api/v1/exports/compliance/documents'));
        self::assertFalse($policy->allowsRestrictedRoute($result['state'], 'POST', '/api/v1/crm/deals'));
        self::assertFalse($policy->allowsRestrictedRoute($result['state'], 'POST', '/api/v1/billing/../crm/deals'));
        self::assertFalse($policy->allowsRestrictedRoute('unknown', 'POST', '/api/v1/billing/pay'));
    }

    private function handler(SubscriptionSchedulePort $schedule): ManageBilliumScheduleHandler
    {
        return new ManageBilliumScheduleHandler($schedule, new LateOverdraftPolicy(), new MockClock('2026-10-16T10:00:00Z'));
    }
}
