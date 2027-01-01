<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use FlexCrm\Modules\Workflows\Application\Draft\Actions\SaveWorkflowDraftAction as LegacySaveWorkflowDraftAction;
use FlexCrm\Modules\Workflows\Application\Dtos\SaveWorkflowDraftInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
#[RequiresEntitlement(featureKey: TaskEntitlements::DYNAMIC_WORKFLOWS)]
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
