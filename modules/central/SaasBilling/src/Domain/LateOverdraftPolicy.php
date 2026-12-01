<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class LateOverdraftPolicy
{
    public const int ROLL_FORWARD_LIMIT_MINOR = 50_000;

    public function draftUntil(DateTimeImmutable $periodEnd): DateTimeImmutable
    {
        return $periodEnd->setTimezone(new DateTimeZone('UTC'))->modify('+24 hours');
    }

    public function adjustment(
        DateTimeImmutable $periodEnd,
        DateTimeImmutable $reconciledAt,
        int $deltaMinor,
        bool $updIssued,
        bool $activeSubscription,
    ): string {
        if ($reconciledAt < $periodEnd) {
            throw new InvalidArgumentException('Late overdraft reconciliation requires a completed period.');
        }
        if ($deltaMinor === 0) {
            return 'none';
        }
        if (!$updIssued) {
            return $reconciledAt < $this->draftUntil($periodEnd) ? 'amend_draft' : 'await_issued_upd';
        }
        if ($activeSubscription && $deltaMinor >= -self::ROLL_FORWARD_LIMIT_MINOR && $deltaMinor <= self::ROLL_FORWARD_LIMIT_MINOR) {
            return 'roll_forward';
        }

        return 'ukd';
    }
}
