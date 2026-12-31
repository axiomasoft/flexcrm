<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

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

        if (! $existing->isOwnedBy($ctx->actorId->value)) {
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
