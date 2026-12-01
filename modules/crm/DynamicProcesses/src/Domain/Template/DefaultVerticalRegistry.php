<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Domain\Template;

use FlexCrm\Modules\DynamicProcesses\Contracts\DynamicProcessesVerticalRegistryContract;

final class DefaultVerticalRegistry implements DynamicProcessesVerticalRegistryContract
{
    public function expressionVariables(string $kind): array
    {
        return [
            'subject.id' => 'string', 'subject.type' => 'string', 'initiator.id' => 'string',
            'initiator.department_id' => 'string', 'context.causation_depth' => 'decimal',
            'approval.approved' => 'bool', 'approval.round' => 'decimal',
        ];
    }

    public function actions(string $kind): array
    {
        return ['emit_event'];
    }
}
