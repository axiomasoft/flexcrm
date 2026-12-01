<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class DunningStatePolicy
{
    private const array NOTICE_DAYS = [0, 3, 7, 10];

    /** @return array{state: string, notice_days: list<int>, grace_until: ?DateTimeImmutable} */
    public function evaluate(
        DateTimeImmutable $now,
        ?DateTimeImmutable $unpaidSince,
        ?DateTimeImmutable $downgradePeriodEnd,
        bool $overQuota,
    ): array {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $unpaidSince = $unpaidSince?->setTimezone(new DateTimeZone('UTC'));
        $downgradePeriodEnd = $downgradePeriodEnd?->setTimezone(new DateTimeZone('UTC'));
        if ($overQuota && $downgradePeriodEnd === null) {
            throw new InvalidArgumentException('Downgrade grace requires the original period boundary.');
        }
        $notices = [];
        if ($unpaidSince !== null) {
            foreach (self::NOTICE_DAYS as $day) {
                if ($now >= $unpaidSince->modify("+{$day} days")) {
                    $notices[] = $day;
                }
            }
        }

        $graceUntil = $overQuota ? $downgradePeriodEnd->modify('+14 days') : null;
        $state = match (true) {
            $unpaidSince !== null && $now >= $unpaidSince->modify('+90 days') => 'archived_export_only',
            $unpaidSince !== null && $now >= $unpaidSince->modify('+14 days') => 'read_only_suspended',
            $graceUntil !== null && $now >= $graceUntil => 'read_only_suspended',
            $graceUntil !== null && $now >= $downgradePeriodEnd => 'grace_over_quota',
            $notices !== [] => 'past_due_dunning',
            $downgradePeriodEnd !== null && $now < $downgradePeriodEnd => 'downgrade_scheduled',
            default => 'active',
        };

        return ['state' => $state, 'notice_days' => $notices, 'grace_until' => $graceUntil];
    }

    public function allowsRestrictedRoute(string $state, string $method, string $path): bool
    {
        if (!in_array($state, ['read_only_suspended', 'archived_export_only'], true)
            || preg_match('~\A/api/v1/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*/?\z~', $path) !== 1) {
            return false;
        }
        if (in_array($method, ['GET', 'POST'], true)
            && ($path === '/api/v1/billing' || str_starts_with($path, '/api/v1/billing/'))) {
            return true;
        }

        return in_array($method, ['GET', 'POST'], true)
            && ($path === '/api/v1/exports/compliance' || str_starts_with($path, '/api/v1/exports/compliance/'));
    }
}
