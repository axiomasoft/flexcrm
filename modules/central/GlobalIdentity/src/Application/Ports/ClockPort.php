<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

use DateTimeImmutable;

interface ClockPort
{
    public function now(): DateTimeImmutable;

    public function timestamp(): int;
}
