<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Delegates `stage_backed` column transitions to the owning entity domain (`Sales`, `Tasks`, `SmartProcesses`)
 * to validate `StageGateValidator` + `AzGuard` permissions and mutate `stage_id` inside the same PG TX.
 */
interface StageTransitionGateway
{
    public function transitionStage(
        string $entityType,
        string $entityId,
        ?string $fromStageId,
        string $toStageId,
        OperationContext $ctx,
    ): void;
}
