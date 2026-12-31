<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Draft\Actions\SaveWorkflowDraftAction as LegacySaveWorkflowDraftAction;
use FlexCrm\Modules\Workflows\Application\Dtos\SaveWorkflowDraftInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.draft.save',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Save studio DAG graph and trigger draft changes with optimistic revision fencing',
)]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/processes/drafts/{id}')]
#[ExposeMcp(
    name: 'workflows_create_draft_from_prompt',
    description: 'Create or save a workflow studio draft definition.',
)]
#[RequiresPermission('workflows.definition.edit')]
#[RequiresEntitlement(featureKey: 'tasks.dynamic_workflows.enabled')]
final readonly class SaveWorkflowDraftAction
{
    public function __construct(private LegacySaveWorkflowDraftAction $drafts) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] SaveWorkflowDraftInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        return new WorkflowPayloadOutput(
            $this->drafts->studio(strtolower($in->id), $in->revision, $in->graph, $in->trigger),
        );
    }
}
