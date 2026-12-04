<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Entities;

/**
 * Bookable meeting room, equipment, or vehicle (`calendar.resources`).
 */
final readonly class MeetingResource
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $calendarId,
        public string $kind,
        public string $code,
        public string $title,
        public int $capacity,
        public int $bookingWindowDays = 180,
    ) {}
}
