<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use stdClass;

final readonly class NotificationSubjectResolver
{
    public function __construct(private EntityAclAuthority $authority) {}

    /** @param list<stdClass> $rows */
    public function project(MessengerAccess $access, array $rows): array
    {
        $targets = [];
        $references = [];
        foreach ($rows as $row) {
            $target = $this->task($row);
            if ($target !== null) {
                $targets[$row->id] = $target;
                $references[$target->key()] = $target;
            }
        }
        $decisions = [];
        $unavailable = false;
        if ($references !== []) {
            try {
                $decisions = $this->authority->checkBatch($access, array_values($references));
            } catch (DomainProblem $problem) {
                $unavailable = $problem->httpStatus() >= 500;
            }
        }

        $items = [];
        foreach ($rows as $row) {
            $item = [
                'id' => $row->id,
                'read_at' => $row->read_at === null ? null : (new DateTimeImmutable($row->read_at))->format(DATE_RFC3339_EXTENDED),
                'created_at' => (new DateTimeImmutable($row->created_at))->format(DATE_RFC3339_EXTENDED),
            ];
            $target = $targets[$row->id] ?? null;
            if ($target === null || ($decisions[$target->key()] ?? false) !== true) {
                $items[] = $item + ['status' => 'neutral'];
                continue;
            }

            // The ACL grants the reference. The owner's card supplies its field-level projection.
            $available = $item + [
                'status' => 'available',
                'source' => 'tasks',
                'category' => $row->category,
                'urgency' => $row->urgency,
                'is_mandatory_immediate' => $row->is_mandatory_immediate,
                'item_count' => $row->coalescing_key === null || str_contains($row->coalescing_key, ':scope:v1:')
                    ? $row->item_count
                    : 1,
                'ref' => ['kind' => 'task', 'id' => $target->id],
            ];
            if (($review = $this->review($row)) !== null) {
                $available['review'] = $review;
            }
            $items[] = $available;
        }

        return ['items' => $items, 'partial' => $unavailable];
    }

    /** @return array{version:int,attemptNo:int}|null */
    private function review(stdClass $row): ?array
    {
        // Coalescing replaces payload_json with the newest event, so a grouped row cannot prove a single submission.
        if ($row->category !== 'task.review' || $row->item_count !== 1) {
            return null;
        }
        $payload = json_decode($row->payload_json, flags: JSON_THROW_ON_ERROR);
        $version = $payload->version ?? null;
        $attempt = $payload->attempt_no ?? null;
        if (($payload->source ?? null) !== 'tasks' || ($payload->review_state ?? null) !== 'pending'
            || !is_int($version) || $version < 1 || $version > 9007199254740991
            || !is_int($attempt) || $attempt < 1 || $attempt > 2147483647) {
            return null;
        }

        return ['version' => $version, 'attemptNo' => $attempt];
    }

    private function task(stdClass $row): ?EntityReference
    {
        $payload = json_decode($row->payload_json, flags: JSON_THROW_ON_ERROR);
        $id = $payload->task_id ?? null;
        if (($payload->source ?? 'tasks') !== 'tasks' || !is_string($id) || !UuidV7::isValid($id)) {
            return null;
        }

        return new EntityReference('task', $id);
    }
}
