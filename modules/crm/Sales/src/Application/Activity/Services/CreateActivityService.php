<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Activity\Services;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Sales\Application\Activity\Actions\RecordActivityAction;
use FlexCrm\Modules\Sales\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;

final readonly class CreateActivityService
{
    public function __construct(
        private AccessPipeline $access,
        private TimelineAccess $records,
        private SalesCommandReplay $replay,
        private RecordActivityAction $activity,
    ) {}

    /** @return array{id: string, created: bool} */
    public function execute(ActivityInput $input, array $command): array
    {
        if ($input->scheduledAt !== null && $input->dueAt !== null && $input->dueAt < $input->scheduledAt) {
            throw SalesProblems::invalidInput();
        }
        $targets = [];
        foreach ($input->targets as $target) {
            $targets[] = [$target, $this->records->prepare($target, 'edit', ['activity_type', 'status', 'direction', 'subject', 'description'],
                ['activity_type' => $input->type, 'status' => $input->status, 'direction' => $input->direction,
                    'subject' => $input->subject, 'description' => $input->description])];
        }
        if ($targets === []) {
            throw SalesProblems::invalidInput();
        }
        [$auth] = $targets[0][1];

        return $this->access->execute($auth, function ($db) use ($auth, $input, $targets, $command): array {
            foreach ($targets as [$target, [$proof, $facts]]) {
                $this->access->execute($proof, fn () => $this->records->assertCurrent($target, $facts));
            }

            return $this->replay->execute($auth->companyId, 'activity:add:'.$auth->actorId, $command,
                function () use ($db, $auth, $input): array {
                    $activityId = (string) $db->table('sales.activities')->insertGetId([
                        'company_id' => $auth->companyId,
                        'activity_type' => $input->type,
                        'status' => $input->status,
                        'direction' => $input->direction,
                        'subject' => $input->subject,
                        'description' => $input->description,
                        'owner_id' => $auth->actorId,
                        'scheduled_at' => $input->scheduledAt?->format('Y-m-d H:i:s.uP'),
                        'due_at' => $input->dueAt?->format('Y-m-d H:i:s.uP'),
                        'completed_at' => $input->completedAt?->format('Y-m-d H:i:s.uP'),
                        'duration_sec' => $input->durationSec,
                        'is_private' => $db->raw($input->isPrivate ? 'true' : 'false'),
                        'calendar_event_id' => $input->calendarEventId,
                        'email_meta' => $input->emailMeta === null ? null : json_encode($input->emailMeta, JSON_THROW_ON_ERROR),
                    ]);
                    foreach ($input->targets as $t) {
                        $db->table('sales.activity_targets')->insert([
                            'company_id' => $auth->companyId,
                            'activity_id' => $activityId,
                            'entity_type' => $t->type,
                            'entity_id' => $t->id,
                            'is_primary' => $db->raw($t->isPrimary ? 'true' : 'false'),
                        ]);
                    }
                    $occurredAt = ($input->completedAt ?? new \DateTimeImmutable('now'))->format('Y-m-d H:i:s.uP');
                    $visibility = $input->isPrivate ? 'private_author' : 'public_to_record';
                    $timelineId = (string) $db->table('sales.timeline')->insertGetId([
                        'company_id' => $auth->companyId,
                        'occurred_at' => $occurredAt,
                        'entry_type' => 'activity.'.$input->type,
                        'visibility_scope' => $visibility,
                        'source_module' => 'crm',
                        'author_id' => $auth->actorId,
                        'source_ref_type' => 'activity',
                        'source_ref_id' => $activityId,
                        'title' => $input->subject,
                        'body' => $input->description,
                    ]);
                    foreach ($input->targets as $t) {
                        $db->table('sales.timeline_targets')->insert([
                            'company_id' => $auth->companyId,
                            'timeline_id' => $timelineId,
                            'occurred_at' => $occurredAt,
                            'entity_type' => $t->type,
                            'entity_id' => $t->id,
                            'visibility_scope' => $visibility,
                            'author_id' => $auth->actorId,
                            'is_hidden' => $db->raw('false'),
                        ]);
                    }

                    return ['id' => $activityId, 'created' => true];
                });
        });
    }
}
