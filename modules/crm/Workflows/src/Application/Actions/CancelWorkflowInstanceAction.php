<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\CancelWorkflowInstanceInput;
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
    id: 'workflows.instance.cancel',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Cancel an active workflow instance',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/instances/{id}/cancel')]
#[RequiresPermission('workflows.instance.cancel')]
final readonly class CancelWorkflowInstanceAction
{
    public function __construct(private WorkflowRuntime $runtime) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] CancelWorkflowInstanceInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        return new WorkflowPayloadOutput($this->runtime->cancelInstance(strtolower($in->id)));
    }
}
