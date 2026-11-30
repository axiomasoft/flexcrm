<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\ClockPort;
use Illuminate\Support\Carbon;

final readonly class SystemClock implements ClockPort
{
    public function now(): DateTimeImmutable
    {
        if (class_exists(Carbon::class)) {
            return Carbon::now()->toDateTimeImmutable();
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function timestamp(): int
    {
        return $this->now()->getTimestamp();
    }
}
