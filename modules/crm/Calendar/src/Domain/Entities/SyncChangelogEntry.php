<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Entities;

/**
 * Incremental CalDAV sync changelog row (`calendar.sync_changelog`).
 */
final readonly class SyncChangelogEntry
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $calendarId,
        public int $syncTokenSeq,
        public string $objectUri,
        public string $changeKind,
        public string $quotedEtag,
    ) {}
}
