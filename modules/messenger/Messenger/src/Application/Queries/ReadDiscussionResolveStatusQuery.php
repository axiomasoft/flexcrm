<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class ReadDiscussionResolveStatusQuery
{
    public function execute(MessengerAccess $access, string $operationId): never
    {
        $access->require('comms.messenger.enabled');
        // Current owners resolve synchronously. A status is available only after an owner has issued an operation ID.
        throw new DomainProblem(ProblemCategory::NotFound, 'messenger.discussion_operation_not_found', 'Discussion operation not found.');
    }
}
