<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Quotas;

use Brick\Math\BigDecimal;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Entitlements\Domain\QuotaMetrics;
use InvalidArgumentException;

final class DowngradeGraceEvaluator
{
    public const string ENTERED_EVENT = 'entitlements.overquota.entered';

    public function schedule(DateTimeImmutable $now, DateTimeImmutable $currentPeriodEnd): DateTimeImmutable
    {
        if ($currentPeriodEnd <= $now) {
            throw new InvalidArgumentException('A voluntary downgrade requires a future period boundary.');
        }

        return $currentPeriodEnd;
    }

    /**
     * @param array<string, string> $usage
     * @param array<string, ?string> $limits Storage uses the storage.active_bytes limit and usage.
     * @param list<string> $disabledSlots
     * @return array{state: string, grace_until: ?DateTimeImmutable, event: ?string, violations: list<array{key: string, current: string, limit: string}>}
     */
    public function evaluate(
        DateTimeImmutable $periodEnd,
        DateTimeImmutable $now,
        array $usage,
        array $limits,
        array $disabledSlots = [],
        string $previousState = 'downgrade_scheduled',
    ): array {
        if ($now < $periodEnd) {
            return ['state' => 'downgrade_scheduled', 'grace_until' => null, 'event' => null, 'violations' => []];
        }

        $violations = [];
        ksort($limits, SORT_STRING);
        foreach ($limits as $key => $limit) {
            if ($key === QuotaMetrics::STORAGE_LEGAL_HOLD || $limit === null) {
                continue;
            }
            $maximum = self::quantity($limit);
            $current = self::quantity($usage[$key] ?? null);
            if ($current->isGreaterThan($maximum)) {
                $violations[] = ['key' => $key, 'current' => (string) $current, 'limit' => (string) $maximum];
            }
        }
        $appViolations = [];
        foreach ($disabledSlots as $slot) {
            if (!is_string($slot) || preg_match('/\Aapp:[a-z][a-z0-9_]*\z/', $slot) !== 1) {
                throw new InvalidArgumentException('Invalid app slot.');
            }
            $appViolations[$slot] = ['key' => $slot, 'current' => '1', 'limit' => '0'];
        }
        ksort($appViolations, SORT_STRING);
        $violations = [...$violations, ...array_values($appViolations)];
        if ($violations === []) {
            return ['state' => 'active', 'grace_until' => null, 'event' => null, 'violations' => []];
        }

        $until = $periodEnd->setTimezone(new DateTimeZone('UTC'))->add(new DateInterval('P14D'));

        $state = $now < $until ? 'grace_over_quota' : 'read_only_over_quota';

        return [
            'state' => $state,
            'event' => $state === 'grace_over_quota' && $previousState !== $state ? self::ENTERED_EVENT : null,
            'grace_until' => $until,
            'violations' => $violations,
        ];
    }

    private static function quantity(mixed $value): BigDecimal
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,37})(?:\.[0-9]{1,8})?\z/', $value) !== 1) {
            throw new InvalidArgumentException('Downgrade evaluation requires exact usage and limits for capped metrics.');
        }

        return BigDecimal::of($value);
    }
}
