<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface OrgTransactionPort
{
    /**
     * @template T
     * @param  callable(): T  $fn
     * @return T
     */
    public function run(callable $fn): mixed;

    public function acquireAdvisoryXactLock(string $lockKey): bool;
}
