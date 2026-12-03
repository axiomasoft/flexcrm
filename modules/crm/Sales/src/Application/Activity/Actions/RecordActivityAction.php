<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Activity\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Sales\Application\Activity\Ports\ActivityRepository;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\ActivityRollupPort;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Contracts\TimelineWriterPort;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class RecordActivityAction
{
    public function __construct(
        private ActivityRepository $activities,
        private TimelineWriterPort $timeline,
        private ActivityRollupPort $rollups,
    ) {}

    /** @return array{id: string, created: bool} */
    public function execute(ConnectionInterface $db, string $company, string $actor, ?string $department, ActivityInput $activity): array
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('CRM mutations require an active tenant transaction.');
        }
        $receipt = $this->activities->create($db, $company, $actor, $department, $activity);
        if ($receipt['created']) {
            $this->timeline->append($db, new TimelineEntryDto(
                $company, $activity->completedAt ?? new DateTimeImmutable(), 'activity.'.$activity->type,
                $activity->private ? TimelineVisibility::PrivateAuthor : TimelineVisibility::Record,
                'crm', $activity->targets, $actor, sourceRefType: 'activity', sourceRefId: $receipt['id'],
                title: $activity->subject, body: $activity->description,
            ));
            $this->rollups->refreshTargets($db, $company, $activity->targets);
        }

        return $receipt;
    }
}
