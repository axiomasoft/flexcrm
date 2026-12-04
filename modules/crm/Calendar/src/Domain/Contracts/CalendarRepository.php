<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Contracts;

use FlexCrm\Modules\Calendar\Domain\Entities\Calendar;

/**
 * Pure role contract for managing `calendar.calendars` and ACL shares.
 */
interface CalendarRepository
{
    /**
     * @return list<Calendar>
     */
    #[\NoDiscard]
    public function listVisibleForActor(string $companyId, string $actorUserId, ?string $kind = null): array;

    #[\NoDiscard]
    public function findById(string $companyId, string $calendarId): ?Calendar;

    public function upsertShare(
        string $companyId,
        string $calendarId,
        string $granteeType,
        string $granteeId,
        string $accessLevel,
    ): void;
}
