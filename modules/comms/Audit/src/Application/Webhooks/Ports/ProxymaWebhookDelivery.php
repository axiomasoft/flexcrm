<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Webhooks\Ports;

use FlexCrm\Modules\Audit\Application\Webhooks\DeliveryResult;

interface ProxymaWebhookDelivery
{
    public function deliver(string $attemptId, string $subscriptionId, string $destination, string $rawBody,
        array $headers): DeliveryResult;
}
