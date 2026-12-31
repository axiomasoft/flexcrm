<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use FlexCrm\Modules\Workflows\Application\Draft\Actions\SaveWorkflowDraftAction as LegacySaveWorkflowDraftAction;
use FlexCrm\Modules\Workflows\Application\Dtos\InstallWorkflowTemplateInput;
use FlexCrm\Modules\Workflows\Application\Dtos\WorkflowPayloadOutput;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\FromRoute;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

#[Operation(
    id: 'workflows.template.install',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    summary: 'Install a workflow template blueprint into a draft definition',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/processes/templates/{id}/install', successStatus: 201)]
#[RequiresPermission('workflows.definition.edit')]
final readonly class InstallWorkflowTemplateAction
{
    public function __construct(private LegacySaveWorkflowDraftAction $drafts) {}

    #[\NoDiscard]
    public function execute(
        #[FromRoute] InstallWorkflowTemplateInput $in,
        OperationContext $ctx,
    ): WorkflowPayloadOutput {
        return new WorkflowPayloadOutput(
            $this->drafts->install(strtolower($in->id), strtolower($in->definitionId), $in->revision),
        );
    }
}
