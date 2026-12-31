<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Scope\ScopeContext;

interface WebhookFanoutStore
{
    /** @return list<string> */
    public function stage(ScopeContext $scope, EventEnvelope $event): array;
}
