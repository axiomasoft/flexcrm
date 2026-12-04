<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Workflows\Domain\Entities\OooDelegation;

/**
 * Repository for OOO approval delegations (`workflows.ooo_delegations`).
 */
interface OooDelegationRepository
{
    /**
     * @return list<OooDelegation>
     */
    public function listActiveForDelegator(string $companyId, string $delegatorUserId, DateTimeImmutable $at): array;

    /**
     * @return list<OooDelegation>
     */
    public function listActiveForDelegate(string $companyId, string $delegateUserId, DateTimeImmutable $at): array;

    public function save(OooDelegation $delegation): OooDelegation;
}
