<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Consent\Ports;

interface UnsubscribeTokenResolver
{
    /**
     * Resolve an opaque token inside the admitted company boundary.
     *
     * @return array{recipient_id: non-empty-string, list_id: non-empty-string}|null
     */
    public function resolve(string $token): ?array;
}
