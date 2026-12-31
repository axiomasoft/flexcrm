<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Scope\ScopeContext;

interface WebhookFanoutStore
{
    /** @return list<string> */
    public function stage(ScopeContext $scope, EventEnvelope $event): array;
}
