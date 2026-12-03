<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Resolves server-side FLS read permission and anti-inference policy for board column aggregates
 * (`domains/03` §6.3, `S11`). Implementations MUST fail closed when policy state is unavailable.
 */
interface BoardAggregatePolicyResolver
{
    /**
     * @return array{canReadField: bool, preventAggInference: bool}
     */
    #[\NoDiscard]
    public function resolveAggregatePolicy(Board $board, OperationContext $ctx): array;
}
