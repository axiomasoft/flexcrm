<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use Illuminate\Database\ConnectionInterface;

/**
 * Owner projection query supplying Project date spans (`startsOn`..`endsOn`) to Calendar workspace window.
 *
 * Strictly enforces `projects.project.view`, row visibility matching `ProjectWorkspaceRepository::visible()`,
 * and per-field FLS. Never emits free/busy availability; Calendar alone computes busy intervals.
 */
final readonly class ReadProjectCalendarWindowQuery
{
    /** @var list<string> */
    public const array FIELDS = [
        'id', 'title', 'status', 'visibility', 'startsOn', 'endsOn', 'version',
    ];

    public function __construct(
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
    ) {}

    /**
     * @param array{start: string, id: string, tieBreaker: string}|null $cursor
     * @return array{
     *     state: string,
     *     items: list<array<string, mixed>>,
     *     nextCursor: array{start: string, id: string, tieBreaker: string}|null
     * }
     */
    #[\NoDiscard]
    public function readWindow(
        DateTimeImmutable $startUtc,
        DateTimeImmutable $endUtc,
        string $tzid,
        ?string $projectId,
        int $limit,
        ?array $cursor,
    ): array {
        $grant = $this->access->prepare('projects.project.view', self::FIELDS, feature: 'tasks.processes.enabled', collection: true);
        if ($grant->staleEntitlements) {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        if (!$grant->fields->mode('startsOn')->covers(FieldPolicyMode::ReadOnly)
            || !$grant->fields->mode('endsOn')->covers(FieldPolicyMode::ReadOnly)) {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        $allowedScope = $grant->allowsWholeCompany() || ($grant->dataScope === 'own' && $grant->hasUnconditionalScope());
        if (!$allowedScope || $grant->mutation) {
            return ['state' => 'ready', 'items' => [], 'nextCursor' => null];
        }

        $tz = new DateTimeZone($tzid);
        $utc = new DateTimeZone('UTC');
        $startStr = $startUtc->setTimezone($utc)->format(DATE_ATOM);
        $endStr = $endUtc->setTimezone($utc)->format(DATE_ATOM);
        $fetchLimit = max(1, min(200, $limit)) + 1;

        $rows = $this->access->execute($grant, function (ConnectionInterface $db) use (
            $grant,
            $tzid,
            $projectId,
            $startStr,
            $endStr,
            $cursor,
            $fetchLimit,
        ): array {
            $bindings = [
                $tzid,
                $tzid,
                $grant->companyId,
                $grant->actorId,
                $grant->actorId,
                $grant->actorId,
            ];

            $scopeSql = '';
            if ($grant->dataScope === 'own') {
                $scopeSql = ' AND p.owner_user_id = ?::uuid';
                $bindings[] = $grant->actorId;
            }

            $projectSql = '';
            if ($projectId !== null) {
                $projectSql = ' AND p.id = ?::uuid';
                $bindings[] = $projectId;
            }

            $bindings[] = $endStr;
            $bindings[] = $startStr;

            $cursorSql = '';
            if ($cursor !== null) {
                $cursorSql = ' AND (w.span_start, w.id) > (?::timestamptz, ?::uuid)';
                $bindings[] = $cursor['start'];
                $bindings[] = $cursor['id'];
            }
            $bindings[] = $fetchLimit;

            return $db->select(<<<SQL
                SELECT * FROM (
                    SELECT
                        p.id,
                        p.title,
                        p.status,
                        p.visibility,
                        p.version,
                        p.custom_fields->>'startsOn' AS starts_on,
                        p.custom_fields->>'endsOn' AS ends_on,
                        ((p.custom_fields->>'startsOn')::date::timestamp AT TIME ZONE ?::text) AS span_start,
                        ((((p.custom_fields->>'endsOn')::date + 1)::timestamp) AT TIME ZONE ?::text) AS span_end
                    FROM projects.projects AS p
                    WHERE p.company_id = ?::uuid
                      AND (p.custom_fields->>'startsOn') ~ '^\d{4}-\d{2}-\d{2}$'
                      AND (p.custom_fields->>'endsOn') ~ '^\d{4}-\d{2}-\d{2}$'
                      AND (p.custom_fields->>'endsOn')::date >= (p.custom_fields->>'startsOn')::date
                      AND NOT EXISTS (
                          SELECT 1
                          FROM projects.project_members AS guest
                          WHERE guest.project_id = p.id
                            AND guest.company_id = p.company_id
                            AND guest.user_id = ?::uuid
                            AND guest.project_role = 'external_guest'
                      )
                      AND (
                          p.owner_user_id = ?::uuid
                          OR p.visibility IN ('internal_company', 'public_portal')
                          OR EXISTS (
                              SELECT 1
                              FROM projects.project_members AS pm
                              WHERE pm.project_id = p.id
                                AND pm.company_id = p.company_id
                                AND pm.user_id = ?::uuid
                                AND pm.project_role <> 'external_guest'
                          )
                      ){$scopeSql}{$projectSql}
                ) AS w
                WHERE w.span_start < ?::timestamptz
                  AND w.span_end > ?::timestamptz{$cursorSql}
                ORDER BY w.span_start ASC, w.id ASC
                LIMIT ?
                SQL, $bindings, false);
        });

        $hasMore = count($rows) >= $fetchLimit;
        if ($hasMore) {
            array_pop($rows);
        }

        $items = [];
        $nextCursor = null;

        foreach ($rows as $row) {
            $spanStartUtc = (new DateTimeImmutable((string) $row->span_start))->setTimezone($utc);
            $spanEndUtc = (new DateTimeImmutable((string) $row->span_end))->setTimezone($utc);
            $id = (string) $row->id;

            $projected = $this->fields->projectRead($grant->fields, [
                'id' => $id,
                'title' => (string) $row->title,
                'status' => (string) $row->status,
                'visibility' => (string) $row->visibility,
                'startsOn' => (string) $row->starts_on,
                'endsOn' => (string) $row->ends_on,
                'version' => (int) $row->version,
            ]);

            $item = [
                'source' => 'projects',
                'owner' => 'projects',
                'kind' => 'project_span',
                'id' => $id,
                'entityId' => $id,
                'instanceKey' => 'project_span:'.$id,
                'start' => $spanStartUtc->setTimezone($tz)->format(DATE_ATOM),
                'end' => $spanEndUtc->setTimezone($tz)->format(DATE_ATOM),
                'startsOn' => $projected['startsOn'],
                'endsOn' => $projected['endsOn'],
                'allDay' => true,
                'tzid' => $tzid,
                'version' => (int) $row->version,
                'allowedActions' => ['open_owner'],
            ];

            if (array_key_exists('title', $projected)) {
                $item['title'] = $projected['title'];
            }
            if (array_key_exists('status', $projected)) {
                $item['status'] = $projected['status'];
            }
            if (array_key_exists('visibility', $projected)) {
                $item['visibility'] = $projected['visibility'];
            }

            $items[] = $item;
            $nextCursor = [
                'start' => $spanStartUtc->format('Y-m-d\TH:i:s.uP'),
                'id' => $id,
                'tieBreaker' => 'project_span',
            ];
        }

        return [
            'state' => 'ready',
            'items' => $items,
            'nextCursor' => $hasMore ? $nextCursor : null,
        ];
    }
}
