<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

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
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;

#[Operation(
    id: 'views.saved_views.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List visible saved views for the active actor with clamped pagination (1..50).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/views/saved-views')]
#[ExposeWire(path: '/internal/v1/views/saved-views/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'views_list_saved_views',
    description: 'List private and shared saved views visible to the active user (paginated 1..50).',
    readOnlyHint: true,
)]
#[RequiresPermission('views.view.read')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ListSavedViewsQuery
{
    public function __construct(
        private SavedViewRepository $views,
    ) {}

    #[\NoDiscard]
    public function execute(ListSavedViewsInput $input, OperationContext $ctx): ListSavedViewsOutput
    {
        $limit = max(1, min(50, $input->limit));
        $entityType = null;
        if ($input->entityType !== null && $input->entityType !== '') {
            try {
                $entityType = EntityTypeKey::fromString($input->entityType);
            } catch (InvalidArgumentException $e) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_entity_type',
                    detail: sprintf('Invalid entityType "%s".', $input->entityType),
                    previous: $e,
                );
            }
        }

        $fetchedRecords = $this->views->listVisible($entityType, $input->cursor, $limit + 1);
        $hasMore = count($fetchedRecords) > $limit;
        $slice = array_map(
            static fn (array $record): SavedView => SavedView::fromRecord($record),
            array_slice($fetchedRecords, 0, $limit),
        );

        $items = array_map(
            static fn (SavedView $view): array => [
                'view_id' => $view->id,
                'entity_type' => $view->entityType->value,
                'title' => $view->title,
                'view_type' => $view->viewType->value,
                'visibility' => $view->visibility->value,
                'owner_user_id' => $view->ownerUserId,
                'creator_timezone' => $view->creatorTimezone,
                'version' => $view->version,
            ],
            $slice,
        );

        $nextCursor = $hasMore && $slice !== [] ? $slice[count($slice) - 1]->id : null;

        return new ListSavedViewsOutput(
            items: $items,
            nextCursor: $nextCursor,
        );
    }
}
