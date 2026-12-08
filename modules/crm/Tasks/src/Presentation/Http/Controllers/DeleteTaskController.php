<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Presentation\Http\Controllers;

use FlexCrm\Modules\Tasks\Application\Dtos\DeleteTaskInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\DeleteTaskAction;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class DeleteTaskController
{
    public function __construct(private DeleteTaskAction $deleteTask) {}

    public function execute(DeleteTaskInput $input, OperationContext $context): void
    {
        $this->deleteTask->execute(strtolower($input->id), $input->version);
    }
}
