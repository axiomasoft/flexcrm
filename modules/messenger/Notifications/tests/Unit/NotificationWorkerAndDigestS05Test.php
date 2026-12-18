<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use FlexCrm\Modules\Notifications\Infrastructure\Outbox\NotificationOutboxWorker;
use PHPUnit\Framework\TestCase;

final class NotificationWorkerAndDigestS05Test extends TestCase
{
    public function testOutboxWorkerUses150LimitAndZeroPauseOnFullBatchAnd50To500JitterOnEmpty(): void
    {
        self::assertSame(150, NotificationOutboxWorker::BATCH_LIMIT);
        self::assertSame(0, NotificationOutboxWorker::nextDelayMs(150));
        self::assertSame(0, NotificationOutboxWorker::nextDelayMs(200));

        $emptyDelay = NotificationOutboxWorker::nextDelayMs(0, static fn (int $min, int $max): int => $max);
        self::assertSame(500, $emptyDelay);
        $minDelay = NotificationOutboxWorker::nextDelayMs(0, static fn (int $min, int $max): int => $min);
        self::assertSame(50, $minDelay);
    }

    public function testDigestPolicyKeepsUtcWindowAndHoldsQuietHoursAcrossMidnight(): void
    {
        $policy = new \FlexCrm\Modules\Notifications\Application\Services\NotificationDeliveryPolicy(true);
        $preference = (object) [
            'digest_mode' => 'daily',
            'quiet_hours_json' => ['timezone' => 'Europe/Astrakhan', 'start_minute' => 1320, 'end_minute' => 420],
        ];
        $at = new \DateTimeImmutable('2026-12-17T23:10:00+04:00');
        self::assertSame('quiet_hours', $policy->decide('tasks', 'email', $at, $preference, true)['reason']);
        self::assertSame('2026-12-18T07:00:00+04:00', $policy->decide('tasks', 'email', $at, $preference, true)['nextAt']);
        self::assertSame($policy->windowEnd($at, 'daily')->getTimestamp(), $policy->windowEnd($at->setTimezone(new \DateTimeZone('UTC')), 'daily')->getTimestamp());
    }
}
