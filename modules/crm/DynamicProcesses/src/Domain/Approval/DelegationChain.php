<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Approval;

use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;

final class DelegationChain
{
    /** @param list<string> $chain @return list<string> */
    public static function extend(array $chain, string $original, string $current, string $target): array
    {
        if ($target === $original || $target === $current || in_array($target, $chain, true)) {
            throw new WorkflowProblem('approval_delegation_cycle');
        }
        if (count($chain) >= 3) {
            throw new WorkflowProblem('approval_delegation_depth_exceeded');
        }

        return [...$chain, $target];
    }
}
