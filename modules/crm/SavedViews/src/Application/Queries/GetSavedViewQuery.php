<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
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
    id: 'views.saved_views.get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Retrieve one visible saved view with its sharing rules.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/views/saved-views/{viewId}')]
#[ExposeWire(path: '/internal/v1/views/saved-views/get', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'views_get_saved_view',
    description: 'Fetch a single saved view configuration and share grants.',
    readOnlyHint: true,
)]
#[RequiresPermission('views.view.read')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetSavedViewQuery
{
    public function __construct(
        private SavedViewRepository $views,
        private SavedViewShareRepository $shares,
    ) {}

    #[\NoDiscard]
    public function execute(GetSavedViewInput $input, OperationContext $ctx): GetSavedViewOutput
    {
        $viewRecord = $this->views->findById($input->viewId);
        if ($viewRecord === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'views.not_found',
                detail: sprintf('Saved view "%s" was not found.', $input->viewId),
                context: ['view_id' => $input->viewId],
            );
        }
        $view = SavedView::fromRecord($viewRecord);

        $viewShares = array_map(
            static fn (array $record): SavedViewShare => SavedViewShare::fromRecord($record),
            $this->shares->findByViewId($view->id),
        );
        if (! $this->isReadable($view, $viewShares, $ctx)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.access_denied',
                detail: 'Actor does not have access to this saved view.',
                context: ['view_id' => $view->id],
            );
        }

        return GetSavedViewOutput::fromEntity($view, $viewShares);
    }

    /**
     * @param list<SavedViewShare> $shares
     */
    private function isReadable(SavedView $view, array $shares, OperationContext $ctx): bool
    {
        if (! in_array($view->companyId, $ctx->visibleCompanyIds, true)) {
            return false;
        }

        if ($view->isOwnedBy($ctx->actorUserId->value)) {
            return true;
        }

        if (! $view->isShared()) {
            return false;
        }

        foreach ($shares as $share) {
            $matched = match ($share->targetKind) {
                ShareTargetKind::User => strtolower($share->targetRef) === strtolower($ctx->actorUserId->value),
                ShareTargetKind::Role => $ctx->activeRoleId !== null
                    && strtolower($share->targetRef) === strtolower($ctx->activeRoleId->value),
                ShareTargetKind::Company => strtolower($share->targetRef) === strtolower($view->companyId),
                ShareTargetKind::Department => $ctx->orgScopeLtree !== null
                    && ($ctx->orgScopeLtree === $share->targetRef || str_starts_with($ctx->orgScopeLtree, $share->targetRef.'.')),
            };

            if ($matched) {
                return true;
            }
        }

        return false;
    }
}
