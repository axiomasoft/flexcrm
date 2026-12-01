<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Review;

use FlexChassis\Kernel\Scope\ScopeContext;

interface ReviewBridgeEvents
{
    /** @param array{actor: string, role: string, trace: string} $origin */
    public function publish(ScopeContext $scope, array $origin, string $event, string $node, string $anchor, string $digest, int $version): void;
}
