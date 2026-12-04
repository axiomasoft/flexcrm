<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Polymorphic stage controller for `Boards` / `Sales` / `Tasks` / `SmartProcesses` entities.
 */
interface EntityStageController
{
    /**
     * @return array<string, mixed>
     */
    public function loadSnapshot(string $companyId, string $entityRef): array;

    public function currentStageId(string $companyId, string $entityRef): ?string;

    public function transitionStage(
        string $companyId,
        string $entityRef,
        string $targetStageId,
        CausationEnvelope $envelope,
        OperationContext $ctx,
    ): bool;
}
