<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

use DateTimeImmutable;

final readonly class WakeupContext
{
    public function __construct(
        public string $id,
        public string $companyId,
        public WakeupSchedule $wakeup,
        public string $workerId,
        public string $leaseToken,
        public DateTimeImmutable $leaseExpiresAt,
        public int $attempts,
        public float $lagSeconds,
    ) {}
}
