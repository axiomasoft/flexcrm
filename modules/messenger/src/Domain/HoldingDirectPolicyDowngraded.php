<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Domain;

use FlexChassis\Kernel\Scope\ScopeContext;

/** Dispatched by the verified account settings consumer on a true-to-false transition. */
final readonly class HoldingDirectPolicyDowngraded
{
    public function __construct(public ScopeContext $workerScope) {}
}
