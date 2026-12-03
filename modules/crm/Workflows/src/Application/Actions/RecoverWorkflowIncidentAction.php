<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\RecoverWorkflowIncidentInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Application\Incident\Actions\RecoverWorkflowIncidentAction as LegacyRecoverWorkflowIncidentAction;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.incident.recover',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Execute a recovery command (retry, skip, cancel) on a workflow incident',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/incidents/{id}/{command}')]
#[RequiresPermission('workflows.incident.recover')]
final readonly class RecoverWorkflowIncidentAction
{
    public function __construct(private LegacyRecoverWorkflowIncidentAction $recovery) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] RecoverWorkflowIncidentInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        if (!in_array($in->command, ['retry', 'skip', 'cancel'], true)) {
            throw WorkflowsProblems::fromCode('validation_failed');
        }

        return new WorkflowPayloadOutput($this->recovery->execute(strtolower($in->id), $in->command));
    }
}
