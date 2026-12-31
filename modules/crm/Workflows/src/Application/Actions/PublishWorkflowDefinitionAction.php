<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Dtos\PublishWorkflowDefinitionInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCrm\Modules\Workflows\Application\Publish\Actions\PublishWorkflowAction;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.definition.publish',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Validate and publish a workflow definition revision',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/definitions/{id}/publish')]
#[RequiresPermission('workflows.definition.publish')]
final readonly class PublishWorkflowDefinitionAction
{
    public function __construct(private PublishWorkflowAction $publish) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] PublishWorkflowDefinitionInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        return new WorkflowPayloadOutput($this->publish->execute(strtolower($in->id), $in->revision));
    }
}
