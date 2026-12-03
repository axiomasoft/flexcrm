<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\StartWorkflowInstanceInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Contracts\WorkflowRuntime;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.instance.start',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Start a workflow instance for a subject entity',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/definitions/{id}/start', successStatus: 201)]
#[RequiresPermission('workflows.instance.start')]
final readonly class StartWorkflowInstanceAction
{
    public function __construct(private WorkflowRuntime $runtime) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] StartWorkflowInstanceInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        $commandId = $ctx->idempotencyKey ?? $ctx->operationId->value;

        return new WorkflowPayloadOutput(
            $this->runtime->startInstance(
                strtolower($in->id),
                $in->subjectType,
                strtolower($in->subjectId),
                $commandId,
                $in->context,
            ),
        );
    }
}
