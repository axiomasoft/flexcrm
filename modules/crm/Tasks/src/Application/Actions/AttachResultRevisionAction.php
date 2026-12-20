<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use FlexCrm\Modules\Access\Contracts\{AccessPipeline, PreparedAuthorization};
use FlexCrm\Modules\Tasks\Application\Dtos\RecordTaskResultInput;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\{TaskRuleViolation, TaskRules, TaskSnapshot, TaskTransition};
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\{AttachResultRevisionRepository, RecordTaskResultRepository};
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AttachResultRevisionAction
{
    public function __construct(
        private AccessPipeline $access,
        private TaskAccess $tasks,
        private RecordTaskResultRepository $results,
        private AttachResultRevisionRepository $attachments,
    ) {}

    /** @return array{replay?:array,verified?:array} */
    public function prepare(TaskSnapshot $snapshot, PreparedAuthorization $grant, RecordTaskResultInput $input,
        OperationContext $ctx, ?\Closure $checkLocked): array
    {
        $prepared = $this->access->execute($grant, function () use ($snapshot, $grant, $input, $ctx, $checkLocked): array {
            $task = $this->tasks->lockSnapshot($snapshot, requireSameVersion: false);
            $checkLocked?->__invoke($task);
            $replay = $this->results->replay($grant, $ctx, $input, TaskTransition::Submit);
            if ($replay !== null) {
                return ['replay' => $replay];
            }
            if ($task->version !== $input->version) {
                throw TaskRuleViolation::conflict('stale_version', 'The task changed. Refresh and retry.');
            }
            TaskRules::assertTransition($task, $grant->actorId, TaskTransition::Submit, false, null);

            return $this->attachments->prepare($grant, $ctx, $input);
        });
        if (isset($prepared['replay'])) {
            return $prepared;
        }

        return ['verified' => $this->attachments->resolveAndRetain($prepared['scope'], $grant, $ctx, $input, $prepared['operationId'])];
    }

    public function confirmLocked(PreparedAuthorization $grant, OperationContext $ctx, RecordTaskResultInput $input, array $verified): void
    {
        $this->results->assertScope($grant, $ctx);
        $this->attachments->remember($grant, $ctx, $input, $verified);
    }
}
