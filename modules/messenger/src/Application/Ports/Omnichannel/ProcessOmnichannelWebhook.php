<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\Omnichannel;

interface ProcessOmnichannelWebhook
{
    /** Process the verified event idempotently by provider, binding key and delivery ID. */
    public function handle(string $provider, string $bindingKey, string $deliveryId, string $body): void;
}
