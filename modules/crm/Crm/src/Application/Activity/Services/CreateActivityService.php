<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Crm\Application\Activity\Services;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Crm\Application\Activity\Actions\RecordActivityAction;
use FlexCrm\Modules\Crm\Application\Stage\Services\SalesCommandReplay;
use FlexCrm\Modules\Crm\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Crm\Contracts\CrmProblem;
use FlexCrm\Modules\Crm\Domain\Activity\ActivityInput;

final readonly class CreateActivityService
{
    public function __construct(
        private AccessPipelinePort $access,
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
            throw CrmProblem::invalidInput();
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
