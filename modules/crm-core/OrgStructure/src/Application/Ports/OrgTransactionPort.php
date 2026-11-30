<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface OrgTransactionPort
{
    /**
     * @template T
     * @param  callable(): T  $fn
     * @return T
     */
    public function run(callable $fn): mixed;

    public function isActive(): bool;

    public function afterCommit(callable $fn): void;

    public function scope(): ScopeContext;

    public function acquireAdvisoryXactLock(string $lockKey): bool;
}
