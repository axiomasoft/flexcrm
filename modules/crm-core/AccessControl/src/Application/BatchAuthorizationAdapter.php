<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Application;

use Closure;
use LogicException;

final class BatchAuthorizationAdapter
{
    /**
     * @template TRequest
     * @template TDecision
     * @param array<array-key, TRequest> $requests
     * @param Closure(list<TRequest>): iterable<TDecision> $decideMany
     * @return array<array-key, TDecision>
     */
    public function decide(array $requests, Closure $decideMany): array
    {
        if ($requests === []) {
            return [];
        }
        $decisions = [];
        foreach ($decideMany(array_values($requests)) as $decision) {
            $decisions[] = $decision;
        }
        if (count($decisions) !== count($requests)) {
            throw new LogicException('The authorization batch returned an unexpected number of decisions.');
        }

        return array_combine(array_keys($requests), $decisions);
    }
}
