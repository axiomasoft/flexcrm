<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Entitlements\Application\Quotas\DowngradeGraceEvaluator;

final readonly class EvaluateDowngradeGraceAction
{
    public function __construct(private DowngradeGraceEvaluator $evaluator) {}

    public function schedule(DateTimeImmutable $now, DateTimeImmutable $currentPeriodEnd): DateTimeImmutable
    {
        return $this->evaluator->schedule($now, $currentPeriodEnd);
    }

    /**
     * @param  array<string, string>  $usage
     * @param  array<string, ?string>  $limits
     * @param  list<string>  $disabledSlots
     * @return array{state: string, grace_until: ?DateTimeImmutable, event: ?string, violations: list<array{key: string, current: string, limit: string}>}
     */
    public function execute(
        DateTimeImmutable $periodEnd,
        DateTimeImmutable $now,
        array $usage,
        array $limits,
        array $disabledSlots = [],
        string $previousState = 'downgrade_scheduled',
    ): array {
        return $this->evaluator->evaluate($periodEnd, $now, $usage, $limits, $disabledSlots, $previousState);
    }
}
