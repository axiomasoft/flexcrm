<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Scope\ScopeContext;

interface WebhookEventProjection
{
    /** Return a closed, field-filtered payload, or null when the event is not eligible. */
    public function project(ScopeContext $scope, EventEnvelope $event, ?string $role): ?array;
}
