<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'views.saved_views.delete',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Delete a saved view owned by the active actor.',
)]
#[ExposeRest(method: HttpMethod::DELETE, path: '/api/v1/views/saved-views/{viewId}')]
#[ExposeWire(path: '/internal/v1/views/saved-views/delete', allowedCallers: ['crm', 'ai'])]
#[ExposeMcp(
    name: 'views_delete_saved_view',
    description: 'Permanently delete a saved view owned by the current actor (requires HITL confirmation).',
    destructiveHint: true,
)]
#[RequiresPermission('views.view.delete')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class DeleteSavedViewAction
{
    public function __construct(
        private SavedViewRepository $views,
    ) {}

    #[\NoDiscard]
    public function execute(DeleteSavedViewInput $input, OperationContext $ctx): DeleteSavedViewOutput
    {
        $existingRecord = $this->views->findById($input->viewId);
        if ($existingRecord === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'views.not_found',
                detail: sprintf('Saved view "%s" was not found.', $input->viewId),
                context: ['view_id' => $input->viewId],
            );
        }
        $existing = SavedView::fromRecord($existingRecord);

        if (! $existing->isOwnedBy($ctx->actorUserId->value)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.delete_forbidden',
                detail: 'Only the owner of a saved view may delete it.',
                context: ['view_id' => $existing->id],
            );
        }

        $deleted = $this->views->delete($existing->id);

        return new DeleteSavedViewOutput(
            viewId: $existing->id,
            deleted: $deleted,
        );
    }
}
