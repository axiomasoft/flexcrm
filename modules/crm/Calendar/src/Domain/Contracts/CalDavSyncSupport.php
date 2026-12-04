<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain\Contracts;

use FlexCrm\Modules\Calendar\Domain\Entities\SyncChangelogEntry;

/**
 * Pure role contract for incremental CalDAV sync (`SyncSupport::getChangesForCalendar()`)
 * and RFC 9110 quoted ETags.
 */
interface CalDavSyncSupport
{
    /**
     * @return array{syncToken: string, added: list<string>, modified: list<string>, deleted: list<string>}|null
     */
    #[\NoDiscard]
    public function getChangesForCalendar(
        string $companyId,
        string $calendarId,
        ?string $syncToken,
        int $syncLevel = 1,
        ?int $limit = null,
    ): ?array;

    /**
     * @return list<SyncChangelogEntry>
     */
    #[\NoDiscard]
    public function listChangelogAfter(string $companyId, string $calendarId, int $afterSeq, ?int $limit = null): array;

    #[\NoDiscard]
    public function formatQuotedEtag(string $payloadOrHash): string;
}
