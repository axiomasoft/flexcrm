<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Calendar\Application\Dtos\ManagePersonalReminderInput;
use FlexCrm\Modules\Calendar\Application\Dtos\ReadScheduleWindowInput;
use FlexCrm\Modules\Calendar\Application\Queries\ListPersonalRemindersQuery;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\ReadScheduleWindowRepository;
use FlexCrm\Modules\Projects\Application\Queries\ReadProjectCalendarWindowQuery;
use FlexCrm\Modules\Tasks\Application\Queries\ReadTaskCalendarWindowQuery;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Aggregating read-only action for `calendar.workspace.read_window` (`GET /api/v1/calendar/workspace-window`).
 *
 * Queries Calendar, Tasks and Projects through each owner's projection independently so a failure
 * in one source degrades only that source (`partial: true`) without dropping other sources or
 * expanding free/busy availability. Fails closed with 403 when every requested source is denied.
 */
#[Operation(
    id: 'calendar.workspace.read_window',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Read unified schedule window across Calendar, Tasks, and Projects owner projections',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/calendar/workspace-window')]
final readonly class ReadScheduleWindowAction
{
    /** @var list<string> */
    private const array VIEW_FIELDS = [
        'id', 'calendar_id', 'title', 'visibility', 'starts_at', 'ends_at', 'status', 'transparency', 'subject_ref', 'version',
    ];

    /** @var list<string> */
    private const array BUSY_FIELDS = [
        'id', 'calendar_id', 'starts_at', 'ends_at', 'status', 'transparency',
    ];

    public function __construct(
        private AccessPipeline $access,
        private ReadScheduleWindowRepository $calendar,
        private ReadTaskCalendarWindowQuery $tasks,
        private ReadProjectCalendarWindowQuery $projects,
        private ListPersonalRemindersQuery $reminders,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $query = $request->query();
        [$includeReminders, $onlyReminders, $remindersCursor, $sanitizedQuery] = $this->extractRemindersLayer($query);
        $input = ReadScheduleWindowInput::fromQuery($sanitizedQuery);

        return new JsonResponse($this->execute(
            $input,
            includeReminders: $includeReminders,
            onlyReminders: $onlyReminders,
            remindersCursor: $remindersCursor,
        ));
    }

    /**
     * @return array{
     *     window: array{start: string, end: string, tzid: string},
     *     sources: array<string, array<string, mixed>>,
     *     partial: bool
     * }
     */
    #[\NoDiscard]
    public function execute(
        ReadScheduleWindowInput $input,
        ?OperationContext $ctx = null,
        bool $includeReminders = false,
        bool $onlyReminders = false,
        ?string $remindersCursor = null,
    ): array {
        // Decode and verify all cursors up front before querying any source or expanding recurrences.
        $activeSources = $onlyReminders ? [] : $input->sources;
        $decodedCursors = [];
        foreach ($activeSources as $source) {
            $decodedCursors[$source] = $input->decodeCursor($source);
        }
        $decodedReminderCursor = null;
        if ($includeReminders) {
            $activeSources[] = 'reminders';
            if ($remindersCursor !== null) {
                $decodedReminderCursor = $this->decodeRemindersCursor($input, $remindersCursor);
            }
        }

        $startUtc = $input->startUtc();
        $endUtc = $input->endUtc();
        $tz = $input->timezone();

        $sources = [];
        $partial = false;
        $forbiddenCount = 0;

        foreach ($activeSources as $source) {
            $cursor = $source === 'reminders' ? $decodedReminderCursor : ($decodedCursors[$source] ?? null);
            try {
                $raw = match ($source) {
                    'calendar' => $this->readCalendar($startUtc, $endUtc, $input->tzid, $input->limit, $cursor),
                    'tasks' => $this->tasks->readWindow($startUtc, $endUtc, $input->tzid, $input->projectId, $input->limit, $cursor),
                    'projects' => $this->projects->readWindow($startUtc, $endUtc, $input->tzid, $input->projectId, $input->limit, $cursor),
                    'reminders' => $this->readReminders($startUtc, $endUtc, $input->tzid, $input->limit, $cursor),
                    default => throw CalendarProblems::invalid('Unsupported schedule source.'),
                };

                $nextToken = null;
                if (is_array($raw['nextCursor'] ?? null)) {
                    $c = $raw['nextCursor'];
                    $nextToken = $input->encodeCursor(
                        $source,
                        (string) $c['start'],
                        (string) $c['id'],
                        (string) ($c['tieBreaker'] ?? ''),
                    );
                }

                $sources[$source] = [
                    'state' => 'ready',
                    'items' => $raw['items'],
                    'nextCursor' => $nextToken,
                ];
            } catch (Throwable $error) {
                $failure = $this->classifySourceFailure($error);
                if ($failure['state'] === 'forbidden') {
                    ++$forbiddenCount;
                }
                $partial = true;
                $sources[$source] = $failure;
            }
        }

        if ($forbiddenCount === count($activeSources)) {
            throw CalendarProblems::permissionDenied('Access to the requested schedule sources is denied.');
        }

        return [
            'window' => [
                'start' => $startUtc->setTimezone($tz)->format(DATE_ATOM),
                'end' => $endUtc->setTimezone($tz)->format(DATE_ATOM),
                'tzid' => $input->tzid,
            ],
            'sources' => $sources,
            'partial' => $partial,
        ];
    }

    /**
     * @param array{start: string, id: string, tieBreaker: string}|null $cursor
     * @return array{state: string, items: list<array<string, mixed>>, nextCursor: array{start: string, id: string, tieBreaker: string}|null}
     */
    private function readReminders(
        \DateTimeImmutable $startUtc,
        \DateTimeImmutable $endUtc,
        string $tzid,
        int $limit,
        ?array $cursor,
    ): array {
        if ($this->reminders === null) {
            throw CalendarProblems::permissionDenied('Personal reminders layer is unavailable.');
        }
        $result = $this->reminders->readWindow($startUtc, $endUtc, $tzid, $limit, $cursor);

        return [
            'state' => 'ready',
            'items' => $result['items'],
            'nextCursor' => $result['nextCursor'],
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: bool, 1: bool, 2: ?string, 3: array<string, mixed>}
     */
    private function extractRemindersLayer(array $query): array
    {
        $rawSources = $query['sources'] ?? null;
        $list = null;
        if (is_string($rawSources)) {
            $list = array_values(array_filter(array_map(trim(...), explode(',', $rawSources)), static fn (string $s): bool => $s !== ''));
        } elseif (is_array($rawSources) && array_is_list($rawSources)) {
            $list = [];
            foreach ($rawSources as $item) {
                if (!is_string($item) || trim($item) === '') {
                    return [false, false, null, $query];
                }
                $list[] = trim($item);
            }
        }

        $remindersCursor = null;
        if (isset($query['cursors'])) {
            $rawCursors = $query['cursors'];
            if (is_string($rawCursors)) {
                try {
                    $decoded = json_decode($rawCursors, true, 4, JSON_THROW_ON_ERROR);
                    if (is_array($decoded) && !array_is_list($decoded)) {
                        $rawCursors = $decoded;
                    }
                } catch (Throwable) {
                    // Let ReadScheduleWindowInput reject malformed JSON.
                }
            }
            if (is_array($rawCursors) && !array_is_list($rawCursors) && array_key_exists('reminders', $rawCursors)) {
                $val = $rawCursors['reminders'];
                if ($val !== null && $val !== '') {
                    if (!is_string($val)) {
                        throw CalendarProblems::invalid('Invalid cursor value for source reminders.');
                    }
                    $remindersCursor = $val;
                }
                unset($rawCursors['reminders']);
                $query['cursors'] = $rawCursors;
            }
        }

        if ($list === null) {
            return [false, false, $remindersCursor, $query];
        }

        $reminderOccurrences = array_keys($list, 'reminders', true);
        if (count($reminderOccurrences) > 1) {
            throw CalendarProblems::invalid('Duplicate schedule source: reminders.');
        }
        if ($reminderOccurrences === []) {
            return [false, false, $remindersCursor, $query];
        }

        $remaining = array_values(array_filter($list, static fn (string $s): bool => $s !== 'reminders'));
        $onlyReminders = $remaining === [];
        $query['sources'] = $onlyReminders ? ['calendar'] : $remaining;

        return [true, $onlyReminders, $remindersCursor, $query];
    }

    /** @return array{start: string, id: string, tieBreaker: string} */
    private function decodeRemindersCursor(ReadScheduleWindowInput $input, string $token): array
    {
        if ($token === '' || strlen($token) > 1024 || preg_match('/\A[A-Za-z0-9_-]+\z/', $token) !== 1) {
            throw CalendarProblems::invalid('Invalid cursor format for source reminders.');
        }
        $padded = strtr($token, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $raw = base64_decode($padded, true);
        if (!is_string($raw)) {
            throw CalendarProblems::invalid('Invalid cursor encoding for source reminders.');
        }
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw CalendarProblems::invalid('Malformed cursor payload for source reminders.');
        }
        if (!is_array($data)
            || ($data['v'] ?? null) !== 1
            || ($data['s'] ?? null) !== 'reminders'
            || ($data['ws'] ?? null) !== $input->startUtc()->format(DATE_ATOM)
            || ($data['we'] ?? null) !== $input->endUtc()->format(DATE_ATOM)
            || ($data['tz'] ?? null) !== $input->tzid
            || ($data['p'] ?? null) !== $input->projectId
            || !is_string($data['at'] ?? null)
            || !is_string($data['id'] ?? null)
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $data['id']) !== 1) {
            throw CalendarProblems::invalid('Cursor does not match the requested schedule window.');
        }
        ManagePersonalReminderInput::parseInstant($data['at'], 'cursor.at');

        return [
            'start' => $data['at'],
            'id' => strtolower($data['id']),
            'tieBreaker' => (string) ($data['k'] ?? ''),
        ];
    }

    /**
     * @param array{start: string, id: string, tieBreaker: string}|null $cursor
     * @return array{state: string, items: list<array<string, mixed>>, nextCursor: array{start: string, id: string, tieBreaker: string}|null}
     */
    private function readCalendar(
        \DateTimeImmutable $startUtc,
        \DateTimeImmutable $endUtc,
        string $tzid,
        int $limit,
        ?array $cursor,
    ): array {
        $busyOnly = false;
        $grant = $this->tryPrepare('calendar.event.view', self::VIEW_FIELDS);
        if ($grant === null) {
            $grant = $this->tryPrepare('calendar.event.view_busy', self::BUSY_FIELDS);
            if ($grant === null) {
                throw CalendarProblems::permissionDenied('Calendar read permission is required.');
            }
            $busyOnly = true;
        }

        if ($grant->staleEntitlements) {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        $result = $this->access->execute(
            $grant,
            fn (ConnectionInterface $db): array => $this->calendar->readWindow(
                db: $db,
                companyId: $grant->companyId,
                actorId: $grant->actorId,
                startUtc: $startUtc,
                endUtc: $endUtc,
                tzid: $tzid,
                busyOnlyCaller: $busyOnly,
                limit: $limit,
                cursor: $cursor,
            ),
        );

        return [
            'state' => 'ready',
            'items' => $result['items'],
            'nextCursor' => $result['nextCursor'],
        ];
    }

    /**
     * @param list<string> $fields
     */
    private function tryPrepare(string $permission, array $fields): ?PreparedAuthorization
    {
        try {
            return $this->access->prepare($permission, $fields, collection: true);
        } catch (DomainProblem|WireError $error) {
            $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
            if ($status === 403) {
                return null;
            }

            throw $error;
        }
    }

    /**
     * @return array{state: string, retryable: bool, items: list<never>, nextCursor: null}
     */
    private function classifySourceFailure(Throwable $error): array
    {
        if ($error instanceof DomainProblem) {
            if ($error->category === ProblemCategory::Authorization || $error->httpStatus() === 403) {
                return ['state' => 'forbidden', 'retryable' => false, 'items' => [], 'nextCursor' => null];
            }
            if ($error->httpStatus() === 504 || str_contains(strtolower($error->errorCode), 'timeout')) {
                return ['state' => 'timeout', 'retryable' => true, 'items' => [], 'nextCursor' => null];
            }
            if ($error->category === ProblemCategory::Unavailable || $error->httpStatus() === 503) {
                return ['state' => 'unavailable', 'retryable' => true, 'items' => [], 'nextCursor' => null];
            }
            if ($error->category === ProblemCategory::Validation || $error->httpStatus() === 422) {
                throw $error;
            }
        }

        if ($error instanceof WireError) {
            if ($error->status === 403) {
                return ['state' => 'forbidden', 'retryable' => false, 'items' => [], 'nextCursor' => null];
            }
            if ($error->status === 504) {
                return ['state' => 'timeout', 'retryable' => true, 'items' => [], 'nextCursor' => null];
            }
            if ($error->status === 503) {
                return ['state' => 'unavailable', 'retryable' => true, 'items' => [], 'nextCursor' => null];
            }
        }

        if ($error instanceof QueryException) {
            $sqlState = $error->errorInfo[0] ?? null;
            if ($sqlState === '42501') {
                return ['state' => 'forbidden', 'retryable' => false, 'items' => [], 'nextCursor' => null];
            }
            if (in_array($sqlState, ['57014', '55P03'], true)) {
                return ['state' => 'timeout', 'retryable' => true, 'items' => [], 'nextCursor' => null];
            }
            if (in_array($sqlState, ['08001', '08006', '53300', '57P01'], true)) {
                return ['state' => 'unavailable', 'retryable' => true, 'items' => [], 'nextCursor' => null];
            }
        }

        return ['state' => 'error', 'retryable' => true, 'items' => [], 'nextCursor' => null];
    }
}
