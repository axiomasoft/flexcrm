<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Approval;

final class WeightedQuorum
{
    /** @param list<object{status: string, weight: int}> $slots */
    public function outcome(array $slots, int $quorum): string
    {
        $approved = $remaining = 0;
        foreach ($slots as $slot) {
            $approved += $slot->status === 'approved' ? $slot->weight : 0;
            $remaining += in_array($slot->status, ['pending', 'queued'], true) ? $slot->weight : 0;
        }

        return match (true) {
            $approved >= $quorum => 'approved',
            $approved + $remaining < $quorum => 'rejected',
            default => 'pending',
        };
    }
}
