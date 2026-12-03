<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Data;

final readonly class OrgActorContext
{
    public function __construct(
        public string $accountId,
        public string $companyId,
        public string $companyMode,
        public string $actorId,
        public ?string $activeRoleId = null,
        public ?string $traceparent = null,
        public string $actorType = 'human',
    ) {}
}
