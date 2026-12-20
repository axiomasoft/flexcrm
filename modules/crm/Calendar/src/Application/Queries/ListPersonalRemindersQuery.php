<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Calendar\Application\Dtos\ManagePersonalReminderInput;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\ManagePersonalReminderRepository;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Read query for `calendar.reminders.list` (`GET /api/v1/calendar/personal-reminders`)
 * and the `reminders` layer of `calendar.workspace.read_window`.
 */
#[Operation(
    id: 'calendar.reminders.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List own personal reminders ordered by fireAt, id without leaking revoked source titles',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/calendar/personal-reminders')]
#[RequiresPermission('calendar.reminder.view')]
final readonly class ListPersonalRemindersQuery
{
    public const int MAX_WINDOW_DAYS = 366;
    public const int DEFAULT_LIMIT = 100;
    public const int MAX_LIMIT = 200;

    private const array ALLOWED_QUERY_KEYS = ['start', 'end', 'cursor', 'limit'];
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private AccessPipeline $access,
        private ManagePersonalReminderRepository $repository,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $query = $request->query();
        if (array_diff(array_keys($query), self::ALLOWED_QUERY_KEYS) !== []) {
            throw CalendarProblems::invalid('Personal reminders list contains unknown query parameters.');
        }

        $rawStart = $query['start'] ?? null;
        $rawEnd = $query['end'] ?? null;
        if (!is_string($rawStart) || !is_string($rawEnd)) {
            throw CalendarProblems::invalid('start and end query parameters are required.');
        }

        $startUtc = ManagePersonalReminderInput::parseInstant($rawStart, 'start')->setTimezone(new DateTimeZone('UTC'));
        $endUtc = ManagePersonalReminderInput::parseInstant($rawEnd, 'end')->setTimezone(new DateTimeZone('UTC'));
        if ($startUtc >= $endUtc || $endUtc->getTimestamp() - $startUtc->getTimestamp() > self::MAX_WINDOW_DAYS * 86400) {
            throw CalendarProblems::invalid('Invalid personal reminder window.');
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
            if ($limit < 1 || $limit > self::MAX_LIMIT) {
                throw CalendarProblems::invalid('limit must be between 1 and '.self::MAX_LIMIT.'.');
            }
        }

        $cursor = null;
        if (array_key_exists('cursor', $query) && $query['cursor'] !== null && $query['cursor'] !== '') {
            if (!is_string($query['cursor'])) {
                throw CalendarProblems::invalid('Invalid cursor.');
            }
            $cursor = self::decodeCursor($query['cursor'], $startUtc, $endUtc);
        }

        $page = $this->execute($startUtc, $endUtc, $limit, $cursor);
        $nextToken = $page['nextCursor'] !== null
            ? self::encodeCursor($startUtc, $endUtc, $page['nextCursor']['fireAt'], $page['nextCursor']['id'])
            : null;

        return new JsonResponse([
            'items' => $page['items'],
            'nextCursor' => $nextToken,
        ]);
    }

    /**
     * @param array{fireAt: string, id: string}|null $cursor
     * @return array{
     *     items: list<array<string, mixed>>,
     *     nextCursor: array{fireAt: string, id: string}|null
     * }
     */
    #[\NoDiscard]
    public function execute(
        DateTimeImmutable $startUtc,
        DateTimeImmutable $endUtc,
        int $limit = self::DEFAULT_LIMIT,
        ?array $cursor = null,
    ): array {
        $grant = $this->access->prepare('calendar.reminder.view', ['id', 'fireAt', 'tzid', 'state', 'version', 'source', 'offsetMinutes', 'sourceTitle'], collection: true);
        if ($grant->staleEntitlements) {
            return ['items' => [], 'nextCursor' => null];
        }

        $taskGrant = $this->tryPrepare('tasks.task.view');
        $eventGrant = $this->tryPrepare('calendar.event.view');
        $dealGrant = $this->tryPrepare('crm.deal.view');

        return $this->access->execute($grant, function (ConnectionInterface $db) use (
            $grant, $startUtc, $endUtc, $limit, $cursor, $taskGrant, $eventGrant, $dealGrant
        ): array {
            $result = $this->repository->listWindow($db, $grant->companyId, $grant->actorId, $startUtc, $endUtc, $limit, $cursor);
            $items = [];
            $last = null;
            foreach ($result['rows'] as $row) {
                $title = $this->repository->resolveVisibleSourceTitle(
                    db: $db,
                    companyId: $grant->companyId,
                    actorId: $grant->actorId,
                    sourceType: $row->source_type !== null ? (string) $row->source_type : null,
                    sourceId: $row->source_id !== null ? (string) $row->source_id : null,
                    occurrenceKey: $row->occurrence_key !== null ? (string) $row->occurrence_key : null,
                    canReadTask: $taskGrant !== null,
                    canReadEvent: $eventGrant !== null,
                    canReadDeal: $dealGrant !== null,
                    taskDataScope: $taskGrant?->dataScope,
                );
                $items[] = ManagePersonalReminderRepository::formatRow($row, $title);
                $last = [
                    'fireAt' => (new DateTimeImmutable((string) $row->fire_at))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
                    'id' => (string) $row->id,
                ];
            }

            return [
                'items' => $items,
                'nextCursor' => $result['hasMore'] ? $last : null,
            ];
        });
    }

    /**
     * Projection adapter for `ReadScheduleWindowAction` (`sources=reminders`).
     *
     * @param array{start: string, id: string, tieBreaker: string}|null $cursor
     * @return array{
     *     items: list<array<string, mixed>>,
     *     nextCursor: array{start: string, id: string, tieBreaker: string}|null
     * }
     */
    public function readWindow(
        DateTimeImmutable $startUtc,
        DateTimeImmutable $endUtc,
        string $tzid,
        int $limit,
        ?array $cursor,
    ): array {
        $grant = $this->access->prepare('calendar.reminder.view', ['id', 'fireAt', 'tzid', 'state', 'version', 'source', 'offsetMinutes', 'sourceTitle'], collection: true);
        if ($grant->staleEntitlements) {
            return ['items' => [], 'nextCursor' => null];
        }

        $taskGrant = $this->tryPrepare('tasks.task.view');
        $eventGrant = $this->tryPrepare('calendar.event.view');
        $dealGrant = $this->tryPrepare('crm.deal.view');

        $remCursor = $cursor !== null ? ['fireAt' => $cursor['start'], 'id' => $cursor['id']] : null;

        return $this->access->execute($grant, function (ConnectionInterface $db) use (
            $grant, $startUtc, $endUtc, $tzid, $limit, $remCursor, $taskGrant, $eventGrant, $dealGrant
        ): array {
            $result = $this->repository->listWindow($db, $grant->companyId, $grant->actorId, $startUtc, $endUtc, $limit, $remCursor);
            $targetTz = new DateTimeZone($tzid);
            $utc = new DateTimeZone('UTC');
            $items = [];
            $last = null;

            foreach ($result['rows'] as $row) {
                $title = $this->repository->resolveVisibleSourceTitle(
                    db: $db,
                    companyId: $grant->companyId,
                    actorId: $grant->actorId,
                    sourceType: $row->source_type !== null ? (string) $row->source_type : null,
                    sourceId: $row->source_id !== null ? (string) $row->source_id : null,
                    occurrenceKey: $row->occurrence_key !== null ? (string) $row->occurrence_key : null,
                    canReadTask: $taskGrant !== null,
                    canReadEvent: $eventGrant !== null,
                    canReadDeal: $dealGrant !== null,
                    taskDataScope: $taskGrant?->dataScope,
                );
                $formatted = ManagePersonalReminderRepository::formatRow($row, $title, $tzid);
                $fireUtc = (new DateTimeImmutable((string) $row->fire_at))->setTimezone($utc);
                $fireLocal = $fireUtc->setTimezone($targetTz)->format(DATE_ATOM);

                $entry = [
                    'source' => 'reminders',
                    'owner' => 'calendar',
                    'kind' => 'personal_reminder',
                    'id' => $formatted['id'],
                    'entityId' => $formatted['id'],
                    'instanceKey' => 'reminder:'.$formatted['id'].':'.$fireUtc->format(DATE_ATOM),
                    'start' => $fireLocal,
                    'end' => $fireLocal,
                    'fireAt' => $formatted['fireAt'],
                    'tzid' => $formatted['tzid'],
                    'isPoint' => true,
                    'state' => $formatted['state'],
                    'version' => $formatted['version'],
                    'allowedActions' => $formatted['state'] === 'scheduled' ? ['edit', 'cancel'] : [],
                ];
                if (isset($formatted['source'])) {
                    $entry['reminderSource'] = $formatted['source'];
                }
                if (isset($formatted['offsetMinutes'])) {
                    $entry['offsetMinutes'] = $formatted['offsetMinutes'];
                }
                if (isset($formatted['sourceTitle'])) {
                    $entry['title'] = $formatted['sourceTitle'];
                    $entry['sourceTitle'] = $formatted['sourceTitle'];
                }
                $items[] = $entry;
                $last = [
                    'start' => $fireUtc->format('Y-m-d\TH:i:s.uP'),
                    'id' => $formatted['id'],
                    'tieBreaker' => '',
                ];
            }

            return [
                'items' => $items,
                'nextCursor' => $result['hasMore'] ? $last : null,
            ];
        });
    }

    private function tryPrepare(string $permission): ?PreparedAuthorization
    {
        try {
            return $this->access->prepare($permission, ['id', 'title'], collection: true);
        } catch (DomainProblem|WireError $error) {
            $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;
            if ($status === 403) {
                return null;
            }

            throw $error;
        }
    }

    private static function encodeCursor(DateTimeImmutable $startUtc, DateTimeImmutable $endUtc, string $fireAt, string $id): string
    {
        $json = json_encode([
            'v' => 1,
            'ws' => $startUtc->format(DATE_ATOM),
            'we' => $endUtc->format(DATE_ATOM),
            'at' => $fireAt,
            'id' => $id,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array{fireAt: string, id: string} */
    private static function decodeCursor(string $token, DateTimeImmutable $startUtc, DateTimeImmutable $endUtc): array
    {
        if (strlen($token) > 1024 || preg_match('/\A[A-Za-z0-9_-]+\z/', $token) !== 1) {
            throw CalendarProblems::invalid('Invalid personal reminder cursor.');
        }
        $padded = strtr($token, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $raw = base64_decode($padded, true);
        if (!is_string($raw)) {
            throw CalendarProblems::invalid('Invalid personal reminder cursor encoding.');
        }
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw CalendarProblems::invalid('Malformed personal reminder cursor.');
        }
        if (!is_array($data)
            || ($data['v'] ?? null) !== 1
            || ($data['ws'] ?? null) !== $startUtc->format(DATE_ATOM)
            || ($data['we'] ?? null) !== $endUtc->format(DATE_ATOM)
            || !is_string($data['at'] ?? null)
            || !is_string($data['id'] ?? null)
            || preg_match(self::UUID_PATTERN, $data['id']) !== 1) {
            throw CalendarProblems::invalid('Personal reminder cursor does not match window.');
        }
        ManagePersonalReminderInput::parseInstant($data['at'], 'cursor.at');

        return ['fireAt' => $data['at'], 'id' => strtolower($data['id'])];
    }
}
