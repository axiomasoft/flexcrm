<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Application;

use DateTimeImmutable;
use FlexCrm\Modules\SaasBilling\Domain\DunningStatePolicy;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final readonly class ReconcileDunningStateHandler
{
    public function __construct(private DunningStatePolicy $policy, private ClockInterface $clock) {}

    /**
     * @param list<int> $recordedNoticeDays Milestones already committed by the notice sender.
     * @return array{state: string, grace_until: ?DateTimeImmutable, notices: list<array{day: int, operation_ref: string}>}
     */
    public function handle(
        string $accountId,
        string $caseRef,
        ?DateTimeImmutable $unpaidSince,
        ?DateTimeImmutable $downgradePeriodEnd,
        bool $overQuota,
        array $recordedNoticeDays,
    ): array {
        if ($accountId === '' || $caseRef === '') {
            throw new InvalidArgumentException('Dunning reconciliation requires an account and a billing case.');
        }
        $decision = $this->policy->evaluate($this->clock->now(), $unpaidSince, $downgradePeriodEnd, $overQuota);
        $notices = [];
        foreach ($decision['notice_days'] as $day) {
            if (!in_array($day, $recordedNoticeDays, true)) {
                $notices[] = [
                    'day' => $day,
                    'operation_ref' => 'dunning-notice:'.hash('sha256', json_encode([$accountId, $caseRef, $day], JSON_THROW_ON_ERROR)),
                ];
            }
        }

        return ['state' => $decision['state'], 'grace_until' => $decision['grace_until'], 'notices' => $notices];
    }
}
