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
                fn (): array => $this->activity->execute($db, $auth->companyId, $auth->actorId, null, $input));
        });
    }
}
