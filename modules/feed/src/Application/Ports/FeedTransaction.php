<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;

interface FeedTransaction
{
    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function run(ScopeContext $scope, Closure $work): mixed;
}
