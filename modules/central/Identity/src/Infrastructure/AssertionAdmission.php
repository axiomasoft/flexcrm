<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure;

use FlexCrm\Modules\Identity\Application\Services\AssertionAdmissionService;

final readonly class AssertionAdmission
{
    public function __construct(private AssertionAdmissionService $admission) {}

    /** @return array<string, mixed> */
    public function prove(string $bearer, string $account): array
    {
        return $this->admission->prove($bearer, $account);
    }
}
