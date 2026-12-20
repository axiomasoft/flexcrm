<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Dtos;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Illuminate\Http\Request;
use Throwable;

/**
 * Validated command input for `calendar.reminders.create`, `calendar.reminders.update`,
 * and `calendar.reminders.cancel`.
 */
final readonly class ManagePersonalReminderInput
{
    public const int MAX_OFFSET_MINUTES = 43200;

    private const string INSTANT_PATTERN = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';
    private const string IDEM_PATTERN = '/\A[!-~]{1,128}\z/';
    private const array ALLOWED_SOURCE_TYPES = ['task', 'event', 'deal'];

    public function __construct(
        public string $mode,
        public string $idempotencyKey,
        public ?string $id = null,
        public ?int $expectedVersion = null,
        public ?string $tzid = null,
        public ?string $remindAt = null,
        public ?int $offsetMinutes = null,
        public ?string $sourceType = null,
        public ?string $sourceId = null,
        public ?string $occurrenceKey = null,
    ) {}

    public static function forCreate(Request $request): self
    {
        $key = self::requireIdempotencyKey($request);
        $body = self::jsonBody($request, ['source', 'tzid', 'remindAt', 'offsetMinutes']);

        $tzid = self::requireTzid($body['tzid'] ?? null);
        [$remindAt, $offsetMinutes] = self::parseScheduleRule($body);

        $sourceType = null;
        $sourceId = null;
        $occurrenceKey = null;
        if (array_key_exists('source', $body) && $body['source'] !== null) {
            if (!is_array($body['source']) || array_is_list($body['source'])) {
                throw CalendarProblems::invalid('source must be an object with type and id.');
            }
            $unknownSource = array_diff(array_keys($body['source']), ['type', 'id', 'occurrenceKey']);
            if ($unknownSource !== []) {
                throw CalendarProblems::invalid('source contains unknown fields.');
            }
            $rawType = $body['source']['type'] ?? null;
            $rawId = $body['source']['id'] ?? null;
            if (!is_string($rawType) || !in_array($rawType, self::ALLOWED_SOURCE_TYPES, true)) {
                throw CalendarProblems::invalid('source.type must be one of task, event, deal.');
            }
            if (!is_string($rawId) || preg_match(self::UUID_PATTERN, $rawId) !== 1) {
                throw CalendarProblems::invalid('source.id must be a valid UUID.');
            }
            $sourceType = $rawType;
            $sourceId = strtolower($rawId);

            if (array_key_exists('occurrenceKey', $body['source']) && $body['source']['occurrenceKey'] !== null) {
                if ($sourceType !== 'event') {
                    throw CalendarProblems::invalid('occurrenceKey is only valid for event sources.');
                }
                if (!is_string($body['source']['occurrenceKey'])) {
                    throw CalendarProblems::invalid('occurrenceKey must be an ISO-8601 timestamp.');
                }
                $occurrenceKey = self::parseInstant($body['source']['occurrenceKey'], 'source.occurrenceKey')
                    ->setTimezone(new DateTimeZone('UTC'))
                    ->format(DATE_ATOM);
            }
        }

        if ($offsetMinutes !== null && $sourceId === null) {
            throw CalendarProblems::invalid('Relative reminders with offsetMinutes require a source.');
        }

        return new self(
            mode: 'create',
            idempotencyKey: $key,
            tzid: $tzid,
            remindAt: $remindAt,
            offsetMinutes: $offsetMinutes,
            sourceType: $sourceType,
            sourceId: $sourceId,
            occurrenceKey: $occurrenceKey,
        );
    }

    public static function forUpdate(Request $request, string $id): self
    {
        $key = self::requireIdempotencyKey($request);
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            throw CalendarProblems::invalid('Reminder id must be a valid UUID.');
        }
        $body = self::jsonBody($request, ['expectedVersion', 'tzid', 'remindAt', 'offsetMinutes']);
        $expectedVersion = self::requireExpectedVersion($body['expectedVersion'] ?? null);
        $tzid = self::requireTzid($body['tzid'] ?? null);
        [$remindAt, $offsetMinutes] = self::parseScheduleRule($body);

        return new self(
            mode: 'update',
            idempotencyKey: $key,
            id: strtolower($id),
            expectedVersion: $expectedVersion,
            tzid: $tzid,
            remindAt: $remindAt,
            offsetMinutes: $offsetMinutes,
        );
    }

    public static function forCancel(Request $request, string $id): self
    {
        $key = self::requireIdempotencyKey($request);
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            throw CalendarProblems::invalid('Reminder id must be a valid UUID.');
        }
        $query = $request->query();
        $unknown = array_diff(array_keys($query), ['expectedVersion']);
        if ($unknown !== []) {
            throw CalendarProblems::invalid('Cancel request contains unknown query parameters.');
        }
        $expectedVersion = self::requireExpectedVersion($query['expectedVersion'] ?? null, allowString: true);

        return new self(
            mode: 'cancel',
            idempotencyKey: $key,
            id: strtolower($id),
            expectedVersion: $expectedVersion,
        );
    }

    public function remindAtUtc(): ?DateTimeImmutable
    {
        if ($this->remindAt === null) {
            return null;
        }

        return self::parseInstant($this->remindAt, 'remindAt')->setTimezone(new DateTimeZone('UTC'));
    }

    /** @return array<string, mixed> */
    public function digestPayload(): array
    {
        return [
            'mode' => $this->mode,
            'id' => $this->id,
            'expectedVersion' => $this->expectedVersion,
            'tzid' => $this->tzid,
            'remindAt' => $this->remindAt,
            'offsetMinutes' => $this->offsetMinutes,
            'sourceType' => $this->sourceType,
            'sourceId' => $this->sourceId,
            'occurrenceKey' => $this->occurrenceKey,
        ];
    }

    public static function parseInstant(string $value, string $field): DateTimeImmutable
    {
        if (preg_match(self::INSTANT_PATTERN, $value) !== 1) {
            throw CalendarProblems::invalid($field.' must be an ISO-8601 timestamp with timezone offset.');
        }
        try {
            $parsed = new DateTimeImmutable($value);
        } catch (Throwable) {
            throw CalendarProblems::invalid($field.' is not a valid timestamp.');
        }
        $datePart = substr($value, 0, 19);
        if ($parsed->format('Y-m-d\TH:i:s') !== $datePart) {
            throw CalendarProblems::invalid($field.' is not a valid calendar date/time.');
        }

        return $parsed;
    }

    public static function isValidTimezone(string $tzid): bool
    {
        if ($tzid === '' || strlen($tzid) > 64) {
            return false;
        }
        /** @var array<string, true>|null $zones */
        static $zones = null;
        $zones ??= array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL), true);

        return isset($zones[$tzid]);
    }

    private static function requireIdempotencyKey(Request $request): string
    {
        $headers = $request->headers->all('Idempotency-Key');
        if (count($headers) !== 1 || !is_string($headers[0]) || preg_match(self::IDEM_PATTERN, $headers[0]) !== 1) {
            throw CalendarProblems::invalid('A valid Idempotency-Key header is required.');
        }

        return $headers[0];
    }

    /**
     * @param list<string> $allowed
     * @return array<string, mixed>
     */
    private static function jsonBody(Request $request, array $allowed): array
    {
        if (!$request->isJson()) {
            throw CalendarProblems::invalid('A JSON request body is required.');
        }
        $body = $request->json()->all();
        if (!is_array($body)) {
            throw CalendarProblems::invalid('A JSON object body is required.');
        }
        if (array_diff(array_keys($body), $allowed) !== []) {
            throw CalendarProblems::invalid('The personal reminder request contains unknown fields.');
        }

        return $body;
    }

    private static function requireTzid(mixed $raw): string
    {
        if (!is_string($raw) || !self::isValidTimezone($raw)) {
            throw CalendarProblems::invalid('tzid must be a valid IANA timezone identifier (max 64 chars).');
        }

        return $raw;
    }

    private static function requireExpectedVersion(mixed $raw, bool $allowString = false): int
    {
        if (is_int($raw) && $raw >= 1) {
            return $raw;
        }
        if ($allowString && is_string($raw) && preg_match('/\A[1-9]\d{0,17}\z/', $raw) === 1) {
            return (int) $raw;
        }

        throw CalendarProblems::invalid('expectedVersion must be a positive integer.');
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: ?string, 1: ?int}
     */
    private static function parseScheduleRule(array $body): array
    {
        $hasRemindAt = array_key_exists('remindAt', $body) && $body['remindAt'] !== null;
        $hasOffset = array_key_exists('offsetMinutes', $body) && $body['offsetMinutes'] !== null;

        if ($hasRemindAt === $hasOffset) {
            throw CalendarProblems::invalid('Exactly one of remindAt or offsetMinutes must be provided.');
        }

        if ($hasRemindAt) {
            if (!is_string($body['remindAt'])) {
                throw CalendarProblems::invalid('remindAt must be an ISO-8601 timestamp string.');
            }
            $parsed = self::parseInstant($body['remindAt'], 'remindAt');

            return [$parsed->format(DATE_ATOM), null];
        }

        $offset = $body['offsetMinutes'];
        if (!is_int($offset) || $offset < 0 || $offset > self::MAX_OFFSET_MINUTES) {
            throw CalendarProblems::invalid('offsetMinutes must be an integer between 0 and '.self::MAX_OFFSET_MINUTES.'.');
        }

        return [null, $offset];
    }
}
