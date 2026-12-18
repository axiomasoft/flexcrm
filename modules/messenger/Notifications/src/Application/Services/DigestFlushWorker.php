<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Services;

use FlexChassis\Kernel\Scope\ScopeContext;

final readonly class DigestFlushWorker
{
    public function __construct(private DigestDeliveryPipeline $pipeline) {}

    public function handle(ScopeContext $scope): int
    {
        return $this->pipeline->run($scope)['emailed'];
    }
}
