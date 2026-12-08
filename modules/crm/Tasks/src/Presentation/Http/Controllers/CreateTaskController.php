<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexCrm\Modules\Tasks\Application\Dtos\CreateTaskInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\CreateTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskInputMapper;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class CreateTaskController
{
    public function __construct(private CreateTaskAction $createTask) {}

    /** @return array{id: string, version: int} */
    #[\NoDiscard]
    public function execute(CreateTaskInput $input, OperationContext $context): array
    {
        return $this->createTask->execute(TaskInputMapper::fields($input));
    }
}
