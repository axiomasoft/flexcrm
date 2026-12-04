<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Entities;

/**
 * Personal, shared, company, or resource calendar (`calendar.calendars`).
 */
final readonly class Calendar
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $kind,
        public string $name,
        public ?string $ownerUserId,
        public ?string $groupId,
        public string $caldavUri,
        public int $syncTokenSeq = 1,
        public int $ctag = 1,
        public string $companyDefaultAcl = 'none',
        public bool $isDefault = false,
    ) {}
}
