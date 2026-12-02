<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;

interface WebhookFanoutStore
{
    /** @return list<string> */
    public function stage(ScopeContext $scope, EventEnvelope $event): array;
}
