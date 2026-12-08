<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Ports;

use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusInput;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Sdk\Operations\OperationContext;

interface TaskStatusTransitionAdmission
{
    /** @return array{TaskSnapshot, PreparedAuthorization} The locked resource and its action-specific grant. */
    public function locked(TransitionTaskStatusInput $input, OperationContext $context): array;
}
