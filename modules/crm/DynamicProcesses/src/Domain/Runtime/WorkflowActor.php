<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Runtime;

final readonly class WorkflowActor
{
    public function __construct(
        public string $accountId,
        public string $companyId,
        public ?string $actorId = null,
        public ?string $roleId = null,
        public string $actorType = 'system',
    ) {}
}
