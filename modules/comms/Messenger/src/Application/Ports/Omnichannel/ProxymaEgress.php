<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Ports\Omnichannel;

interface ProxymaEgress
{
    /**
     * Send a persisted operation using its idempotency key. A transport with an
     * unknown result must surface uncertainty so the caller can reconcile.
     */
    public function send(string $operationId, array $message): void;
}
