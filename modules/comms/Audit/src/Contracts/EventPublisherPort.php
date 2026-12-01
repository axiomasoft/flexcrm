<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Contracts;

interface EventPublisherPort
{
    /** @param list<string> $consumers */
    public function publish(object $scope, object $event, array $consumers = []): PublishedEventReceipt;
}
