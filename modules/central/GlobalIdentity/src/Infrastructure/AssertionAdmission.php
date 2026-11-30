<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexCrm\Modules\GlobalIdentity\Application\Services\AssertionAdmissionService;

final readonly class AssertionAdmission
{
    public function __construct(private AssertionAdmissionService $admission) {}

    /** @return array<string, mixed> */
    public function prove(string $bearer, string $account): array
    {
        return $this->admission->prove($bearer, $account);
    }
}
