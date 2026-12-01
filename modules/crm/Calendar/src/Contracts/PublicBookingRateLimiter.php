<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

interface PublicBookingRateLimiter
{
    public function consume(string $token, string $ip): void;
}
