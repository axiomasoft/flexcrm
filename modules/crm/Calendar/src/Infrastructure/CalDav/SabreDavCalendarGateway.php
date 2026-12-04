<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\CalDav;

use Closure;
use FlexCrm\Modules\Calendar\Application\Services\EchoLoopSuppressionService;
use FlexCrm\Modules\Calendar\Domain\Contracts\CalDavSyncSupport;
use FlexCrm\Modules\Calendar\Domain\Entities\SyncChangelogEntry;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * SabreDAV (`sabre/dav ^4.7.1`) gateway implementing RFC 6578 `SyncSupport::getChangesForCalendar()`
 * over `calendar.sync_changelog`, RFC 9110 quoted ETags, and echo-loop suppression.
 */
final readonly class SabreDavCalendarGateway implements CalDavSyncSupport
{
    /**
     * @param (Closure(): ?ConnectionInterface)|ConnectionInterface|null $db
     */
    public function __construct(
        private mixed $db = null,
        private EchoLoopSuppressionService $echoGuard = new EchoLoopSuppressionService(),
    ) {}

    public function getChangesForCalendar(
        string $companyId,
        string $calendarId,
        ?string $syncToken,
        int $syncLevel = 1,
        ?int $limit = null,
    ): ?array {
        $afterSeq = $syncToken !== null && ctype_digit($syncToken) ? (int) $syncToken : 0;
        $entries = $this->listChangelogAfter($companyId, $calendarId, $afterSeq, $limit);

        $added = [];
        $modified = [];
        $deleted = [];
        $maxSeq = $afterSeq;

        foreach ($entries as $entry) {
            if ($entry->syncTokenSeq > $maxSeq) {
                $maxSeq = $entry->syncTokenSeq;
            }

            if ($entry->changeKind === 'added') {
                $added[] = $entry->objectUri;
            } elseif ($entry->changeKind === 'deleted') {
                $deleted[] = $entry->objectUri;
            } else {
                $modified[] = $entry->objectUri;
            }
        }

        return [
            'syncToken' => (string) max(1, $maxSeq),
            'added' => array_values(array_unique($added)),
            'modified' => array_values(array_unique($modified)),
            'deleted' => array_values(array_unique($deleted)),
        ];
    }

    public function listChangelogAfter(string $companyId, string $calendarId, int $afterSeq, ?int $limit = null): array
    {
        $conn = $this->resolveConnection();
        if ($conn === null) {
            return [];
        }

        $sql = 'SELECT id, company_id, calendar_id, sync_token_seq, object_uri, change_kind, quoted_etag
                FROM calendar.sync_changelog
                WHERE company_id = ?::uuid AND calendar_id = ?::uuid AND sync_token_seq > ?
                ORDER BY sync_token_seq ASC';
        $bindings = [$companyId, $calendarId, $afterSeq];
        if ($limit !== null && $limit > 0) {
            $sql .= ' LIMIT ?';
            $bindings[] = $limit;
        }

        $rows = $conn->select($sql, $bindings);
        $entries = [];
        foreach ($rows as $row) {
            $d = $row instanceof stdClass ? (array) $row : (array) $row;
            $entries[] = new SyncChangelogEntry(
                id: (string) ($d['id'] ?? ''),
                companyId: (string) ($d['company_id'] ?? $companyId),
                calendarId: (string) ($d['calendar_id'] ?? $calendarId),
                syncTokenSeq: (int) ($d['sync_token_seq'] ?? 0),
                objectUri: (string) ($d['object_uri'] ?? ''),
                changeKind: (string) ($d['change_kind'] ?? 'modified'),
                quotedEtag: $this->formatQuotedEtag((string) ($d['quoted_etag'] ?? '')),
            );
        }

        return $entries;
    }

    /**
     * Formats an RFC 9110 strong ETag strictly enclosed in double quotes (`"<sha256>"`).
     */
    #[\NoDiscard]
    public function formatQuotedEtag(string $payloadOrHash): string
    {
        $trimmed = trim($payloadOrHash);
        if (str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"') && strlen($trimmed) >= 3) {
            return $trimmed;
        }

        if (preg_match('/\A[0-9a-f]{64}\z/', $trimmed) === 1) {
            return '"'.$trimmed.'"';
        }

        return '"'.hash('sha256', $payloadOrHash).'"';
    }

    #[\NoDiscard]
    public function shouldSuppressIncomingMutation(
        int $incomingIcalSequence,
        ?string $incomingOriginMutationHash,
        int $storedIcalSequence,
        ?string $storedOriginMutationHash,
        ?string $incomingEtag = null,
        ?string $lastPushedEtag = null,
    ): bool {
        return $this->echoGuard->isEcho(
            incomingIcalSequence: $incomingIcalSequence,
            incomingOriginMutationHash: $incomingOriginMutationHash,
            storedIcalSequence: $storedIcalSequence,
            storedOriginMutationHash: $storedOriginMutationHash,
            incomingEtag: $incomingEtag !== null ? $this->formatQuotedEtag($incomingEtag) : null,
            lastPushedEtag: $lastPushedEtag !== null ? $this->formatQuotedEtag($lastPushedEtag) : null,
        );
    }

    private function resolveConnection(): ?ConnectionInterface
    {
        if ($this->db instanceof ConnectionInterface) {
            return $this->db;
        }
        if ($this->db instanceof Closure) {
            $resolved = ($this->db)();

            return $resolved instanceof ConnectionInterface ? $resolved : null;
        }

        return null;
    }
}
