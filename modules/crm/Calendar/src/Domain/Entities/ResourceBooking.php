<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Entities;

use FlexCrm\Modules\Calendar\Domain\ValueObjects\TimeSlotRange;

/**
 * Resource booking protected against overlapping confirmed slots via PostgreSQL 19 GiST EXCLUDE.
 */
final readonly class ResourceBooking
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $resourceId,
        public string $eventId,
        public string $bookedByUserId,
        public TimeSlotRange $slot,
        public string $status = 'confirmed',
    ) {}
}
