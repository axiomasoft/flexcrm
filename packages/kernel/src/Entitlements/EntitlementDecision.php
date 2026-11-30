<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Entitlements;

final readonly class EntitlementDecision
{
    public function __construct(public int $policyEpoch, public bool $stale) {}
}
