<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\SaasBilling\Contracts\SubscriptionSchedulePort;
use FlexCrm\Modules\SaasBilling\Domain\LateOverdraftPolicy;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final readonly class ManageBilliumScheduleHandler
{
    public function __construct(
        private SubscriptionSchedulePort $schedule,
        private LateOverdraftPolicy $overdraft,
        private ClockInterface $clock,
    ) {}

    public function runCycle(DateTimeImmutable $asOf): int
    {
        if ($asOf > $this->clock->now()) {
            throw new InvalidArgumentException('A billing cycle cannot run ahead of its clock.');
        }

        return $this->schedule->materializeDue($asOf);
    }

    /** @return array{status: string, effective_at: DateTimeImmutable, receipt: array<string, mixed>} */
    public function scheduleDowngrade(
        string $scheduleRef,
        string $occurrenceRef,
        string $componentKind,
        object $approvedRevision,
    ): array {
        $now = $this->clock->now();
        $boundary = $this->schedule->currentPeriodEnd($scheduleRef, $occurrenceRef, $now);

        return [
            'status' => 'downgrade_scheduled',
            'effective_at' => $boundary,
            'receipt' => $this->schedule->applyRevision($scheduleRef, $approvedRevision, $componentKind, $boundary),
        ];
    }

    public function prorateUpgrade(
        int $oldMinor,
        int $newMinor,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
        DateTimeImmutable $upgradedAt,
        DateTimeZone $billingTimezone,
    ): int {
        if ($oldMinor < 0 || $newMinor <= $oldMinor || $startsAt >= $endsAt || $upgradedAt < $startsAt || $upgradedAt >= $endsAt) {
            throw new InvalidArgumentException('Upgrade proration requires an increase during the current period.');
        }
        $start = self::calendarDay($startsAt, $billingTimezone);
        $end = self::calendarDay($endsAt, $billingTimezone);
        $upgrade = self::calendarDay($upgradedAt, $billingTimezone);
        $days = $start->diff($end)->days;
        $remaining = $upgrade->diff($end)->days;
        if ($days === 0) {
            throw new InvalidArgumentException('Expected a billing period spanning calendar days.');
        }

        return BigDecimal::of($newMinor)->minus($oldMinor)->multipliedBy($remaining)
            ->dividedBy($days, 0, RoundingMode::HalfUp)->toInt();
    }

    /** @return array{route: string, receipt: ?array<string, mixed>} */
    public function reconcileLateOverdraft(
        DateTimeImmutable $periodEnd,
        DateTimeImmutable $reconciledAt,
        int $deltaMinor,
        bool $updIssued,
        bool $activeSubscription,
        ?object $approvedCommand,
    ): array {
        $route = $this->overdraft->adjustment($periodEnd, $reconciledAt, $deltaMinor, $updIssued, $activeSubscription);
        if (in_array($route, ['none', 'await_issued_upd'], true)) {
            return ['route' => $route, 'receipt' => null];
        }
        if ($approvedCommand === null) {
            throw new InvalidArgumentException('Billium needs an approved adjustment for this route.');
        }

        return ['route' => $route, 'receipt' => $this->schedule->applyOverdraftAdjustment($route, $deltaMinor, $approvedCommand)];
    }

    private static function calendarDay(DateTimeImmutable $at, DateTimeZone $timezone): DateTimeImmutable
    {
        return new DateTimeImmutable($at->setTimezone($timezone)->format('Y-m-d'), new DateTimeZone('UTC'));
    }
}
