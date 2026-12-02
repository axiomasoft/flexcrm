<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Erasure\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;

interface FinalizeErasure
{
    /** Assert the lease and atomically persist the signed receipt, audit evidence and statutory certificate. */
    public function complete(ScopeContext $scope, array $job, string $lease): array;
}
