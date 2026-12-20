<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Dtos;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Throwable;

/**
 * Validated read-window input for `calendar.workspace.read_window` (`GET /api/v1/calendar/workspace-window`).
 *
 * Enforces half-open `[start, end)` bounds (max 62 days), strict IANA `tzid`,
 * allowed owner sources (`calendar`, `tasks`, `projects`), and window-bound opaque cursors.
 */
final readonly class ReadScheduleWindowInput
{
    public const int MAX_WINDOW_DAYS = 62;
    public const int MAX_WINDOW_SECONDS = self::MAX_WINDOW_DAYS * 86400;
    public const int DEFAULT_LIMIT = 100;
    public const int MAX_LIMIT = 200;

    /** @var list<string> */
    public const array ALLOWED_SOURCES = ['calendar', 'tasks', 'projects'];

    private const array ALLOWED_QUERY_KEYS = [
        'start', 'end', 'tzid', 'sources', 'projectId', 'limit', 'cursors',
    ];

    private const string INSTANT_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param list<string> $sources
     * @param array<string, string> $cursors
     */
    public function __construct(
        public string $start,
        public string $end,
        public string $tzid,
        public array $sources,
        public ?string $projectId = null,
        public int $limit = self::DEFAULT_LIMIT,
        public array $cursors = [],
    ) {
        self::assertValid($this);
    }

    /**
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        $unknown = array_diff(array_keys($query), self::ALLOWED_QUERY_KEYS);
        if ($unknown !== []) {
            throw CalendarProblems::invalid('The workspace-window request contains unknown query parameters.');
        }

        $start = self::requireString($query, 'start');
        $end = self::requireString($query, 'end');
        $tzid = self::requireString($query, 'tzid');
        $sources = self::parseSources($query['sources'] ?? null);

        $projectId = null;
        if (array_key_exists('projectId', $query) && $query['projectId'] !== null && $query['projectId'] !== '') {
            if (!is_string($query['projectId']) || preg_match(self::UUID_PATTERN, $query['projectId']) !== 1) {
                throw CalendarProblems::invalid('projectId must be a valid UUID.');
            }
            $projectId = strtolower($query['projectId']);
        }

        $limit = self::DEFAULT_LIMIT;
        if (array_key_exists('limit', $query) && $query['limit'] !== null && $query['limit'] !== '') {
            $rawLimit = $query['limit'];
            if (is_int($rawLimit)) {
                $limit = $rawLimit;
            } elseif (is_string($rawLimit) && preg_match('/\A[1-9]\d{0,3}\z/', $rawLimit) === 1) {
                $limit = (int) $rawLimit;
            } else {
                throw CalendarProblems::invalid('limit must be an integer between 1 and '.self::MAX_LIMIT.'.');
            }
        }

        $cursors = self::parseCursors($query['cursors'] ?? []);

        return new self(
            start: $start,
            end: $end,
            tzid: $tzid,
            sources: $sources,
            projectId: $projectId,
            limit: $limit,
            cursors: $cursors,
        );
    }

    public function startUtc(): DateTimeImmutable
    {
        return self::parseInstant($this->start, 'start')->setTimezone(new DateTimeZone('UTC'));
    }

    public function endUtc(): DateTimeImmutable
    {
        return self::parseInstant($this->end, 'end')->setTimezone(new DateTimeZone('UTC'));
    }

    public function timezone(): DateTimeZone
    {
        return new DateTimeZone($this->tzid);
    }

    public function encodeCursor(string $source, string $startUtcIso, string $id, string $tieBreaker = ''): string
    {
        $payload = [
            'v' => 1,
            's' => $source,
            'ws' => $this->startUtc()->format(DATE_ATOM),
            'we' => $this->endUtc()->format(DATE_ATOM),
            'tz' => $this->tzid,
            'p' => $this->projectId,
            'at' => $startUtcIso,
            'id' => $id,
            'k' => $tieBreaker,
        ];

        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * @return array{start: string, id: string, tieBreaker: string}|null
     */
    public function decodeCursor(string $source): ?array
    {
        $token = $this->cursors[$source] ?? null;
        if ($token === null) {
            return null;
        }
        if ($token === '' || strlen($token) > 1024 || preg_match('/\A[A-Za-z0-9_-]+\z/', $token) !== 1) {
            throw CalendarProblems::invalid('Invalid cursor format for source '.$source.'.');
        }

        $padded = strtr($token, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $raw = base64_decode($padded, true);
        if (!is_string($raw)) {
            throw CalendarProblems::invalid('Invalid cursor encoding for source '.$source.'.');
        }

        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw CalendarProblems::invalid('Malformed cursor payload for source '.$source.'.');
        }

        if (!is_array($data)
            || ($data['v'] ?? null) !== 1
            || ($data['s'] ?? null) !== $source
            || ($data['ws'] ?? null) !== $this->startUtc()->format(DATE_ATOM)
            || ($data['we'] ?? null) !== $this->endUtc()->format(DATE_ATOM)
            || ($data['tz'] ?? null) !== $this->tzid
            || ($data['p'] ?? null) !== $this->projectId
            || !is_string($data['at'] ?? null)
            || !is_string($data['id'] ?? null)
            || preg_match(self::UUID_PATTERN, $data['id']) !== 1
            || !is_string($data['k'] ?? '')
            || strlen((string) ($data['k'] ?? '')) > 128) {
            throw CalendarProblems::invalid('Cursor does not match the requested schedule window.');
        }

        self::parseInstant($data['at'], 'cursor.at');

        return [
            'start' => $data['at'],
            'id' => strtolower($data['id']),
            'tieBreaker' => (string) ($data['k'] ?? ''),
        ];
    }

    private static function assertValid(self $input): void
    {
        $startUtc = self::parseInstant($input->start, 'start')->setTimezone(new DateTimeZone('UTC'));
        $endUtc = self::parseInstant($input->end, 'end')->setTimezone(new DateTimeZone('UTC'));

        if ($startUtc >= $endUtc) {
            throw CalendarProblems::invalid('start must be strictly before end.');
        }
        if ($endUtc->getTimestamp() - $startUtc->getTimestamp() > self::MAX_WINDOW_SECONDS) {
            throw CalendarProblems::invalid('The schedule window must not exceed '.self::MAX_WINDOW_DAYS.' days.');
        }

        if (!self::isValidTimezone($input->tzid)) {
            throw CalendarProblems::invalid('tzid must be a valid IANA timezone identifier.');
        }

        if ($input->sources === []) {
            throw CalendarProblems::invalid('At least one schedule source is required.');
        }

        $seen = [];
        foreach ($input->sources as $source) {
            if (!is_string($source) || !in_array($source, self::ALLOWED_SOURCES, true)) {
                throw CalendarProblems::invalid('Unsupported schedule source.');
            }
            if (isset($seen[$source])) {
                throw CalendarProblems::invalid('Duplicate schedule source: '.$source.'.');
            }
            $seen[$source] = true;
        }

        if ($input->projectId !== null && preg_match(self::UUID_PATTERN, $input->projectId) !== 1) {
            throw CalendarProblems::invalid('projectId must be a valid UUID.');
        }

        if ($input->limit < 1 || $input->limit > self::MAX_LIMIT) {
            throw CalendarProblems::invalid('limit must be between 1 and '.self::MAX_LIMIT.'.');
        }

        foreach ($input->cursors as $source => $token) {
            if (!in_array($source, self::ALLOWED_SOURCES, true)) {
                throw CalendarProblems::invalid('Unknown cursor source.');
            }
            if (!is_string($token) || $token === '' || strlen($token) > 1024) {
                throw CalendarProblems::invalid('Invalid cursor value for source '.$source.'.');
            }
        }
    }

    private static function parseInstant(string $value, string $field): DateTimeImmutable
    {
        if (preg_match(self::INSTANT_PATTERN, $value) !== 1) {
            throw CalendarProblems::invalid($field.' must be an ISO-8601 timestamp with timezone offset.');
        }
        try {
            $parsed = new DateTimeImmutable($value);
        } catch (Throwable) {
            throw CalendarProblems::invalid($field.' is not a valid timestamp.');
        }

        // Verify round-trip calendar validity (reject e.g. 2026-02-30).
        $datePart = substr($value, 0, 19);
        if ($parsed->format('Y-m-d\TH:i:s') !== $datePart) {
            throw CalendarProblems::invalid($field.' is not a valid calendar date/time.');
        }

        return $parsed;
    }

    private static function isValidTimezone(string $tzid): bool
    {
        if ($tzid === '' || strlen($tzid) > 75) {
            return false;
        }
        /** @var array<string, true>|null $validTimezones */
        static $validTimezones = null;
        if ($validTimezones === null) {
            $validTimezones = array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL), true);
        }

        return isset($validTimezones[$tzid]);
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function requireString(array $query, string $key): string
    {
        $val = $query[$key] ?? null;
        if (!is_string($val) || trim($val) === '') {
            throw CalendarProblems::invalid($key.' query parameter is required.');
        }

        return $val;
    }

    /**
     * @return list<string>
     */
    private static function parseSources(mixed $raw): array
    {
        if (is_string($raw)) {
            $parts = array_filter(array_map(trim(...), explode(',', $raw)), static fn (string $s): bool => $s !== '');

            return array_values($parts);
        }
        if (is_array($raw) && array_is_list($raw)) {
            $out = [];
            foreach ($raw as $item) {
                if (!is_string($item) || trim($item) === '') {
                    throw CalendarProblems::invalid('sources entries must be non-empty strings.');
                }
                $out[] = trim($item);
            }

            return $out;
        }

        throw CalendarProblems::invalid('sources must be a list of source identifiers.');
    }

    /**
     * @return array<string, string>
     */
    private static function parseCursors(mixed $raw): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (is_string($raw)) {
            try {
                $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                throw CalendarProblems::invalid('cursors must be a JSON object or query map.');
            }
            $raw = $decoded;
        }
        if (!is_array($raw) || array_is_list($raw)) {
            throw CalendarProblems::invalid('cursors must be a map of source => cursor.');
        }

        $out = [];
        foreach ($raw as $source => $token) {
            if (!is_string($source) || !in_array($source, self::ALLOWED_SOURCES, true)) {
                throw CalendarProblems::invalid('Unknown cursor source.');
            }
            if ($token === null || $token === '') {
                continue;
            }
            if (!is_string($token)) {
                throw CalendarProblems::invalid('Invalid cursor value for source '.$source.'.');
            }
            $out[$source] = $token;
        }

        return $out;
    }
}
