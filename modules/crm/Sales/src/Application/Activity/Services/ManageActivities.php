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

    public function page(?string $after): array
    {
        $ids = $this->database->run(fn (): array => $this->activities($this->database->connection())
            ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')->limit(100)->pluck('id')->all());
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
        [$activity, $targets] = $this->snapshot($id);
        $proofs = $this->proofs($targets, null);
        [$target, $grant] = $proofs[0];

        return $this->access->execute($grant, function (Connection $db) use ($activity, $targets, $proofs, $id): array {
            $this->recheck($proofs);
            if ($this->snapshot($id, $db) !== [$activity, $targets]) {
                throw self::changed();
            }

            return $this->project($activity, $targets, $proofs);
        });
    }

    public function write(string $id, array $input, array $command, bool $archive): array
    {
        [$activity, $targets] = $this->snapshot($id, includeArchived: true);
        $newTargets = $input['targets'] ?? $targets;
        $proofs = $this->proofs($targets, $input);
        $allProofs = $newTargets === $targets ? $proofs : [...$proofs, ...$this->proofs($newTargets, $input)];
        [, $grant] = $proofs[0];

        return $this->access->execute($grant, function (Connection $db) use ($activity, $targets, $newTargets, $proofs, $allProofs, $grant, $id, $input, $command, $archive): array {
            $this->recheck($allProofs);
            $result = $this->replay->execute($grant->companyId, 'activity:edit:'.$grant->actorId.':'.$grant->activeRoleId, $command,
                function () use ($db, $activity, $targets, $newTargets, $grant, $id, $input, $archive): array {
                    $event = $activity['calendar_event_id'] === null ? null
                        : $this->calendar->lockForActivity($db, $grant->companyId, $activity['calendar_event_id'], $id);
                    if ($this->snapshot($id, $db, true, true) !== [$activity, $targets]) {
                        throw self::changed();
                    }
                    if ($activity['archived_at'] !== null) {
                        throw self::missing();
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
                        $db->table('crm.crm_activity_targets')->insert(array_map(static fn (array $target): array =>
                            ['company_id' => $grant->companyId, 'activity_id' => $id] + $target, $newTargets));
                    }
                    $this->hideTimeline($db, $grant->companyId, $grant->actorId, $id, $now);
                    $this->rollups->refreshTargets($db, $grant->companyId, self::targets([...$targets, ...$newTargets]));
                    if ($archive) {
                        return [];
                    }
                    [$updated, $edges] = $this->snapshot($id, $db);
                    $entry = $this->timeline->append($db, new TimelineEntryDto(
                        $grant->companyId, new DateTimeImmutable($updated['completed_at'] ?? 'now'), 'activity.'.$updated['activity_type'],
                        $updated['is_private'] ? TimelineVisibility::PrivateAuthor : TimelineVisibility::Record, 'crm',
                        $targetModels, $grant->actorId, sourceRefType: 'activity', sourceRefId: $id,
                        title: $updated['subject'], body: $updated['description'],
                    ));
                    if ($entry->id === '') {
                        throw self::changed();
                    }

                    return ['activity' => $updated, 'targets' => $edges];
                });

            return $archive ? [] : $this->project($result['activity'], $result['targets'], $allProofs);
        });
    }

    private function hideTimeline(Connection $db, string $company, string $actor, string $id, mixed $now): void
    {
        $entries = $db->table('crm.crm_timeline')->useWritePdo()->where([
            'company_id' => $company, 'source_ref_type' => 'activity', 'source_ref_id' => $id,
        ])->whereNull('hidden_at');
        foreach ((clone $entries)->get(['id', 'occurred_at']) as $entry) {
            $db->table('crm.crm_timeline_targets')->where([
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
        return $db->table('crm.crm_activities')->useWritePdo()->where('company_id', $this->database->scope()->scopeId)
            ->when(!$includeArchived, static fn ($query) => $query->whereNull('archived_at'));
    }

    private function targetsQuery(Connection $db, string $id): Builder
    {
        return $db->table('crm.crm_activity_targets')->useWritePdo()->where([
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
