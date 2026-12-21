<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Activity\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\ActivityRollup;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\PairedCalendarEvent;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Contracts\TimelineWriter;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class ManageActivities
{
    private const array COLUMNS = [
        'activity_type' => 'activity_type', 'status' => 'status', 'direction' => 'direction', 'subject' => 'subject',
        'body' => 'description', 'occurred_at' => 'completed_at', 'starts_at' => 'scheduled_at', 'ends_at' => 'due_at',
        'email_meta' => 'email_meta',
    ];
    private const array FIELDS = [
        'id', 'activity_type', 'status', 'direction', 'subject', 'body', 'occurred_at', 'starts_at', 'ends_at',
        'email_meta', 'email_meta.message_id', 'targets', 'targets.entity_id', 'targets.entity_type', 'targets.is_primary',
    ];

    public function __construct(
        private ScopedDatabasePort $database,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private TimelineAccess $records,
        private SalesCommandReplay $replay,
        private ActivityRollup $rollups,
        private TimelineWriter $timeline,
        private PairedCalendarEvent $calendar,
    ) {}

    /**
     * @param array{
     *   status?: string,
     *   due_from?: string,
     *   due_until?: string,
     *   owner_id?: string,
     *   target_type?: string,
     *   target_id?: string
     * } $filters
     */
    public function page(?string $after, array $filters = []): array
    {
        $ids = $this->database->run(function () use ($after, $filters): array {
            $companyId = $this->database->scope()->scopeId;
            $db = $this->database->connection();
            $query = $this->activities($db)
                ->when($after !== null, static fn ($q) => $q->where('id', '>', $after))
                ->when(isset($filters['status']), static fn ($q) => $q->where('status', $filters['status']))
                ->when(isset($filters['owner_id']), static fn ($q) => $q->where('owner_id', $filters['owner_id']))
                ->when(isset($filters['due_from']), static fn ($q) => $q->whereRaw('COALESCE(due_at, scheduled_at) >= ?', [$filters['due_from']]))
                ->when(isset($filters['due_until']), static fn ($q) => $q->whereRaw('COALESCE(due_at, scheduled_at) <= ?', [$filters['due_until']]));

            if (isset($filters['target_type']) || isset($filters['target_id'])) {
                $query->whereExists(static function (Builder $sub) use ($companyId, $filters): void {
                    $sub->selectRaw('1')
                        ->from('sales.activity_targets as t')
                        ->whereColumn('t.activity_id', 'sales.activities.id')
                        ->where('t.company_id', $companyId)
                        ->when(isset($filters['target_type']), static fn ($q) => $q->where('t.entity_type', $filters['target_type']))
                        ->when(isset($filters['target_id']), static fn ($q) => $q->where('t.entity_id', $filters['target_id']));
                });
            }

            return $query->orderBy('id')->limit(100)->pluck('id')->all();
        });
        $items = [];
        foreach ($ids as $id) {
            try {
                $items[] = $this->read($id);
            } catch (DomainProblem|WireError $error) {
                if (!in_array(($error instanceof DomainProblem ? $error->httpStatus() : $error->status), [403, 404], true)) {
                    throw $error;
                }
            }
        }

        return $items;
    }

    public function read(string $id): array
    {
        return $this->readWithEtag($id)['data'];
    }

    /** @return array{data: array<string, mixed>, etag: string} */
    public function readWithEtag(string $id): array
    {
        [$activity, $targets] = $this->snapshot($id);
        $proofs = $this->proofs($targets, null);
        [$target, $grant] = $proofs[0];

        return $this->access->execute($grant, function (Connection $db) use ($activity, $targets, $proofs, $id): array {
            $this->recheck($proofs);
            if ($this->snapshot($id, $db) !== [$activity, $targets]) {
                throw self::changed();
            }

            return [
                'data' => $this->project($activity, $targets, $proofs),
                'etag' => self::computeEtag($activity, $targets),
            ];
        });
    }

    public function write(string $id, array $input, array $command, bool $archive, ?string $ifMatch = null): array
    {
        return $this->writeWithEtag($id, $input, $command, $archive, $ifMatch)['data'];
    }

    /** @return array{data: array<string, mixed>, etag: string} */
    public function writeWithEtag(string $id, array $input, array $command, bool $archive, ?string $ifMatch = null): array
    {
        [$activity, $targets] = $this->snapshot($id, includeArchived: true);
        $newTargets = $input['targets'] ?? $targets;
        $proofs = $this->proofs($targets, $input);
        $allProofs = $newTargets === $targets ? $proofs : [...$proofs, ...$this->proofs($newTargets, $input)];
        [, $grant] = $proofs[0];

        return $this->access->execute($grant, function (Connection $db) use ($activity, $targets, $newTargets, $proofs, $allProofs, $grant, $id, $input, $command, $archive, $ifMatch): array {
            $this->recheck($allProofs);
            $result = $this->replay->execute($grant->companyId, 'activity:edit:'.$grant->actorId, $command,
                function () use ($db, $activity, $targets, $newTargets, $grant, $id, $input, $archive, $ifMatch): array {
                    $event = $activity['calendar_event_id'] === null ? null
                        : $this->calendar->lockForActivity($db, $grant->companyId, $activity['calendar_event_id'], $id);
                    if ($this->snapshot($id, $db, true, true) !== [$activity, $targets]) {
                        throw self::changed();
                    }
                    if ($activity['archived_at'] !== null) {
                        throw self::missing();
                    }
                    if ($ifMatch !== null && !self::etagMatches($ifMatch, self::computeEtag($activity, $targets))) {
                        throw SalesProblems::fromCode('precondition_failed', 412, 'The activity was modified by another request.');
                    }
                    $effectiveStartsAt = array_key_exists('starts_at', $input) ? $input['starts_at'] : $activity['scheduled_at'];
                    $effectiveEndsAt = array_key_exists('ends_at', $input) ? $input['ends_at'] : $activity['due_at'];
                    if ($effectiveStartsAt !== null && $effectiveEndsAt !== null) {
                        if (new DateTimeImmutable((string) $effectiveEndsAt) < new DateTimeImmutable((string) $effectiveStartsAt)) {
                            throw SalesProblems::invalidInput();
                        }
                    }
                    $now = $db->raw('pg_catalog.clock_timestamp()');
                    $changes = ['updated_at' => $now];
                    foreach (self::COLUMNS as $field => $column) {
                        if (array_key_exists($field, $input)) {
                            $changes[$column] = $field === 'email_meta' ? json_encode($input[$field], JSON_THROW_ON_ERROR) : $input[$field];
                        }
                    }
                    if ($archive) {
                        $changes['archived_at'] = $now;
                    }
                    if ($event !== null) {
                        if ($newTargets !== $targets) {
                            throw SalesProblems::invalidInput();
                        }
                        $changes = $this->calendar->applyActivityEdit($db, $event, $changes, $archive);
                    }
                    $this->activities($db)->where('id', $id)->update($changes);
                    $targetModels = self::targets($newTargets);
                    if ($newTargets !== $targets) {
                        $this->targetsQuery($db, $id)->delete();
                        $db->table('sales.activity_targets')->insert(array_map(static fn (array $target): array =>
                            ['company_id' => $grant->companyId, 'activity_id' => $id] + $target, $newTargets));
                    }
                    $rescheduleOnly = !$archive
                        && $newTargets === $targets
                        && array_diff(array_keys($input), ['starts_at', 'ends_at']) === [];
                    if (!$rescheduleOnly) {
                        $this->hideTimeline($db, $grant->companyId, $grant->actorId, $id, $now);
                    }
                    if ($archive) {
                        return ['activity' => [], 'targets' => []];
                    }
                    [$updated, $edges] = $this->snapshot($id, $db);
                    if (!$rescheduleOnly) {
                        $occurredAt = (new DateTimeImmutable($updated['completed_at'] ?? 'now'))->format('Y-m-d H:i:s.uP');
                        $visibility = $updated['is_private'] ? TimelineVisibility::PrivateAuthor->value : TimelineVisibility::Record->value;
                        $timelineId = (string) $db->table('sales.timeline')->insertGetId([
                            'company_id' => $grant->companyId,
                            'occurred_at' => $occurredAt,
                            'entry_type' => 'activity.'.$updated['activity_type'],
                            'visibility_scope' => $visibility,
                            'source_module' => 'crm',
                            'author_id' => $grant->actorId,
                            'source_ref_type' => 'activity',
                            'source_ref_id' => $id,
                            'title' => $updated['subject'],
                            'body' => $updated['description'],
                        ]);
                        foreach ($targetModels as $tm) {
                            $db->table('sales.timeline_targets')->insert([
                                'company_id' => $grant->companyId,
                                'timeline_id' => $timelineId,
                                'occurred_at' => $occurredAt,
                                'entity_type' => $tm->type,
                                'entity_id' => $tm->id,
                                'visibility_scope' => $visibility,
                                'author_id' => $grant->actorId,
                                'is_hidden' => $db->raw('false'),
                            ]);
                        }
                    }

                    return ['activity' => $updated, 'targets' => $edges];
                });

            if ($archive) {
                return ['data' => [], 'etag' => ''];
            }

            return [
                'data' => $this->project($result['activity'], $result['targets'], $allProofs),
                'etag' => self::computeEtag($result['activity'], $result['targets']),
            ];
        });
    }

    /** @param array<string, mixed> $activity @param list<array<string, mixed>> $targets */
    public static function computeEtag(array $activity, array $targets): string
    {
        $stamp = (string) ($activity['updated_at'] ?? $activity['created_at'] ?? '');
        $payload = json_encode(['id' => $activity['id'] ?? '', 'updated_at' => $stamp, 'targets' => $targets], JSON_THROW_ON_ERROR);

        return '"activity-'.substr(hash('sha256', $payload), 0, 16).'"';
    }

    private static function etagMatches(string $header, string $current): bool
    {
        $normalize = static fn (string $v): string => trim(preg_replace('/^W\//', '', trim($v)) ?? '');
        $expected = $normalize($current);
        foreach (explode(',', $header) as $candidate) {
            $token = $normalize($candidate);
            if ($token === '*' || ($token !== '' && hash_equals($expected, $token))) {
                return true;
            }
        }

        return false;
    }

    private function hideTimeline(Connection $db, string $company, string $actor, string $id, mixed $now): void
    {
        $entries = $db->table('sales.timeline')->useWritePdo()->where([
            'company_id' => $company, 'source_ref_type' => 'activity', 'source_ref_id' => $id,
        ])->whereNull('hidden_at');
        foreach ((clone $entries)->get(['id', 'occurred_at']) as $entry) {
            $db->table('sales.timeline_targets')->where([
                'company_id' => $company, 'timeline_id' => $entry->id, 'occurred_at' => $entry->occurred_at,
            ])->update(['is_hidden' => true]);
        }
        $entries->update(['hidden_at' => $now, 'hidden_by' => $actor, 'hide_reason' => 'activity_changed']);
    }

    private function snapshot(string $id, ?Connection $db = null, bool $includeArchived = false, bool $lock = false): array
    {
        if ($db === null) {
            return $this->database->run(fn (): array => $this->snapshot($id, $this->database->connection(), $includeArchived));
        }
        $query = $this->activities($db, $includeArchived)->where('id', $id);
        if ($lock) {
            $query->lock('FOR UPDATE NOWAIT');
        }
        $activity = $query->first() ?? throw self::missing();
        if ($activity->is_private && $activity->owner_id !== $this->database->scope()->actorId) {
            throw self::missing();
        }
        $targets = $this->targetsQuery($db, $id)->orderBy('entity_type')->orderBy('entity_id')
            ->get(['entity_type', 'entity_id', 'is_primary'])->map(static fn ($row) => (array) $row)->all();
        if ($targets === []) {
            throw self::missing();
        }

        return [(array) $activity, $targets];
    }

    private function proofs(array $targets, ?array $input): array
    {
        return array_map(function (TimelineTarget $target) use ($input): array {
            [$grant, $facts] = $this->records->prepare($target, $input === null ? 'view' : 'edit', self::FIELDS, $input);

            return [$target, $grant, $facts];
        }, self::targets($targets));
    }

    private function recheck(array $proofs): void
    {
        foreach ($proofs as [$target, $grant, $facts]) {
            $this->access->execute($grant, fn () => $this->records->assertCurrent($target, $facts));
        }
    }

    private function project(array $activity, array $targets, array $proofs): array
    {
        $record = ['id' => $activity['id'], 'targets' => $targets];
        foreach (self::COLUMNS as $field => $column) {
            $value = $activity[$column];
            $record[$field] = match ($field) {
                'email_meta' => $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR),
                'occurred_at' => (new DateTimeImmutable($value ?? $activity['created_at']))->format(DATE_ATOM),
                'starts_at', 'ends_at' => $value === null ? null : (new DateTimeImmutable($value))->format(DATE_ATOM),
                default => $value,
            };
        }
        if ($record['email_meta'] === null) {
            unset($record['email_meta']);
        }
        foreach ($proofs as [, $grant]) {
            $record = $this->fields->projectRead($grant->fields, $record);
        }

        return $record;
    }

    /** @return list<TimelineTarget> */
    private static function targets(array $rows): array
    {
        $targets = [];
        foreach ($rows as $row) {
            $targets[$row['entity_type'].':'.$row['entity_id']] = new TimelineTarget($row['entity_type'], $row['entity_id'], $row['is_primary']);
        }

        return array_values($targets);
    }

    private function activities(Connection $db, bool $includeArchived = false): Builder
    {
        return $db->table('sales.activities')->useWritePdo()->where('company_id', $this->database->scope()->scopeId)
            ->when(!$includeArchived, static fn ($query) => $query->whereNull('archived_at'));
    }

    private function targetsQuery(Connection $db, string $id): Builder
    {
        return $db->table('sales.activity_targets')->useWritePdo()->where([
            'company_id' => $this->database->scope()->scopeId, 'activity_id' => $id,
        ]);
    }

    private static function missing(): DomainProblem
    {
        return SalesProblems::fromCode('resource_not_found', 404, 'The activity is unavailable.');
    }

    private static function changed(): DomainProblem
    {
        return SalesProblems::fromCode('authorization_changed', 409, 'The activity changed during authorization.', true);
    }
}
