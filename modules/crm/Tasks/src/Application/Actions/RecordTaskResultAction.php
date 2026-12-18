<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Tasks\Application\Dtos\{RecordTaskResultInput, TasksPayloadOutput};
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\RecordTaskResultRepository;
use FlexCrm\Sdk\Operations\OperationContext;

/** Shared by the existing submit, accept, reject and cancel endpoints. */
final readonly class RecordTaskResultAction
{
    public function __construct(
        private AccessPipeline $access,
        private TaskAccess $tasks,
        private TransitionTaskAction $transitions,
        private RecordTaskResultRepository $results,
        private ChecklistRepository $checklists,
    ) {}

    #[\NoDiscard]
    public function execute(RecordTaskResultInput $input, TaskTransition $action, OperationContext $ctx, ?\Closure $checkLocked = null): TasksPayloadOutput
    {
        $input->validate($action, $ctx->idempotencyKey);
        $snapshot = $this->tasks->snapshot(strtolower($input->id));
        $grant = $this->transitions->authorize($snapshot, $this->tasks->actor(), $action, $input->rejectReason);
        if ($input->result !== null) {
            $grant = $this->tasks->authorize($snapshot, $grant->permission, input: ['result' => $input->result],
                fields: ['result', 'result.'.array_key_first($input->result)]);
        }

        $body = $this->access->execute($grant, function () use ($snapshot, $grant, $input, $action, $ctx, $checkLocked): array {
            $task = $this->tasks->lockSnapshot($snapshot, requireSameVersion: false);
            $checkLocked?->__invoke($task);

            return $this->results->once($grant, $ctx, $input, $action,
                fn (): array => $this->transitions->applyWithResultLocked($task, $grant, $input, $action, $ctx, $this->results, $this->checklists));
        });

        return new TasksPayloadOutput($body);
    }

}
