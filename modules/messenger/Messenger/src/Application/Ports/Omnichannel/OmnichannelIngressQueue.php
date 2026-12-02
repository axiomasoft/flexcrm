<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\Omnichannel;

interface OmnichannelIngressQueue
{
    public function enqueue(string $provider, string $bindingKey, string $deliveryId, string $body): void;
}
