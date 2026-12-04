<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Domain\Entities\MeetingResource;
use FlexCrm\Modules\Calendar\Domain\Entities\ResourceBooking;

/**
 * Pure role contract for `calendar.resources` and PG 19 GiST-protected `calendar.resource_bookings`.
 */
interface ResourceBookingRepository
{
    /**
     * @return list<MeetingResource>
     */
    #[\NoDiscard]
    public function listResources(string $companyId, ?string $kind = null): array;

    /**
     * @return list<ResourceBooking>
     */
    #[\NoDiscard]
    public function listBookingsInRange(
        string $companyId,
        string $resourceId,
        DateTimeImmutable $fromUtc,
        DateTimeImmutable $untilUtc,
    ): array;

    #[\NoDiscard]
    public function findBookingById(string $companyId, string $bookingId, bool $forUpdate = false): ?ResourceBooking;

    #[\NoDiscard]
    public function createConfirmed(ResourceBooking $booking): ResourceBooking;

    #[\NoDiscard]
    public function release(string $companyId, string $bookingId): ResourceBooking;
}
