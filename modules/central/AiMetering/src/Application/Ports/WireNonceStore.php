<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Application\Ports;

interface WireNonceStore
{
    public function claim(string $nonce): bool;
}
