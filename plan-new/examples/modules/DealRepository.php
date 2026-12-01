<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Contracts;

use FlexCrm\Modules\Sales\Domain\Entities\Deal;

/**
 * Clean role-named interface (ZERO `*Port` or `*Interface` suffix in module contracts per ADR-N09).
 */
interface DealRepository
{
    public function findForUpdate(string $dealId): ?Deal;

    public function saveStageTransition(Deal $deal, int $expectedVersion): void;
}
