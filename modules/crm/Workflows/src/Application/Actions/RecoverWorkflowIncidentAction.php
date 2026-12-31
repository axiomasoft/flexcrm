<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\RecoverWorkflowIncidentInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Application\Incident\Actions\RecoverWorkflowIncidentAction as LegacyRecoverWorkflowIncidentAction;
use FlexCrm\Modules\Workflows\Domain\Problems\WorkflowsProblems;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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
