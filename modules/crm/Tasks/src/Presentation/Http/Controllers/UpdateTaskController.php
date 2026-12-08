<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexCrm\Modules\Tasks\Application\Dtos\UpdateTaskInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\UpdateTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskInputMapper;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class UpdateTaskController
{
    public function __construct(private UpdateTaskAction $updateTask) {}

    /** @return array{id: string, version: int} */
    #[\NoDiscard]
    public function execute(UpdateTaskInput $input, OperationContext $context): array
    {
        return $this->updateTask->execute(strtolower($input->id), $input->version, TaskInputMapper::fields($input));
    }
}
