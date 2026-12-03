<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

use FlexChassis\Kernel\Events\DomainEvent;
use FlexCrm\Modules\Organization\Contracts\Data\OrgActorContext;

interface OrgOutboxPort
{
    /**
     * @param  list<string>  $consumers
     */
    public function publish(
        OrgActorContext $context,
        DomainEvent $event,
        int $orderingSeq,
        int $revision,
        ?string $scopeId = null,
        array $consumers = [],
    ): void;
}
