<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
        if (! in_array($view->companyId, $ctx->visibleScopeIds, true)) {
            return false;
        }

        if ($view->isOwnedBy($ctx->actorId->value)) {
            return true;
        }

        if (! $view->isShared()) {
            return false;
        }

        foreach ($shares as $share) {
            $matched = match ($share->targetKind) {
                ShareTargetKind::User => strtolower($share->targetRef) === strtolower($ctx->actorId->value),
                ShareTargetKind::Role => $ctx->activeRoleId !== null
                    && strtolower($share->targetRef) === strtolower($ctx->activeRoleId->value),
                ShareTargetKind::Company => strtolower($share->targetRef) === strtolower($view->companyId),
                ShareTargetKind::Department => $ctx->scopePath !== null
                    && ($ctx->scopePath === $share->targetRef || str_starts_with($ctx->scopePath, $share->targetRef.'.')),
            };

            if ($matched) {
                return true;
            }
        }

        return false;
    }
}
