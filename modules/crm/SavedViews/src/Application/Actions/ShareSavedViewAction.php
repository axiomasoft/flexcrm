<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Application\Services\StrictJsonAstDecoder;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ViewVisibility;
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
    id: 'views.saved_views.share',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Replace sharing rules for a saved view owned by the active actor.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/views/saved-views/{viewId}/shares')]
#[ExposeWire(path: '/internal/v1/views/saved-views/share', allowedCallers: ['crm', 'ai'])]
#[RequiresPermission('views.view.edit')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class ShareSavedViewAction
{
    public function __construct(
        private SavedViewRepository $views,
        private SavedViewShareRepository $shares,
    ) {}

    #[\NoDiscard]
    public function execute(ShareSavedViewInput $input, OperationContext $ctx): ShareSavedViewOutput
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
                errorCode: 'views.share_forbidden',
                detail: 'Only the owner of a saved view may manage its sharing rules.',
                context: ['view_id' => $existing->id],
            );
        }

        if ($existing->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'views.version_conflict',
                detail: sprintf(
                    'Optimistic concurrency conflict on saved view "%s": expected version %d, actual %d.',
                    $existing->id,
                    $input->expectedVersion,
                    $existing->version,
                ),
            );
        }

        $rawShares = StrictJsonAstDecoder::decodeList($input->sharesJson, '/sharesJson');
        $shareEntities = [];
        foreach ($rawShares as $entry) {
            $kindRaw = $entry['target_kind'] ?? null;
            $refRaw = $entry['target_ref'] ?? null;
            $canEdit = (bool) ($entry['can_edit'] ?? false);

            $kind = is_string($kindRaw) ? ShareTargetKind::tryFrom($kindRaw) : null;
            $trimmedRef = is_string($refRaw) ? trim($refRaw) : '';
            if ($kind === null || $trimmedRef === '' || strlen($trimmedRef) > 256) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_share_rule',
                    detail: 'Each share entry requires valid target_kind (role|department|user|company) and 1..256 byte non-empty target_ref.',
                );
            }

            if ($kind === ShareTargetKind::Department && preg_match(SavedViewShare::DEPARTMENT_LTREE_PATTERN, $trimmedRef) !== 1) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'views.invalid_share_rule',
                    detail: sprintf('Department share target_ref "%s" must be a valid ltree path.', $trimmedRef),
                );
            }

            $shareEntities[] = (new SavedViewShare(
                id: UuidV7::generate(),
                savedViewId: $existing->id,
                companyId: $existing->companyId,
                targetKind: $kind,
                targetRef: $trimmedRef,
                canEdit: $canEdit,
            ))->toRecord();
        }

        $targetVisibility = $shareEntities === [] ? ViewVisibility::Private : ViewVisibility::Shared;
        $updatedRecord = $this->views->updateWithOcc((new SavedView(
            id: $existing->id,
            companyId: $existing->companyId,
            entityType: $existing->entityType,
            ownerUserId: $existing->ownerUserId,
            title: $existing->title,
            viewType: $existing->viewType,
            visibility: $targetVisibility,
            creatorTimezone: $existing->creatorTimezone,
            filterAst: $existing->filterAst,
            sortSpec: $existing->sortSpec,
            displayFields: $existing->displayFields,
            version: $existing->version + 1,
            createdAt: $existing->createdAt,
            updatedAt: new DateTimeImmutable('now'),
        ))->toRecord(), $input->expectedVersion);

        $updated = SavedView::fromRecord($updatedRecord);
        $persistedRecords = $this->shares->replaceShares($updated->id, $updated->companyId, $shareEntities);
        $persisted = array_map(
            static fn (array $record): SavedViewShare => SavedViewShare::fromRecord($record),
            $persistedRecords,
        );

        return new ShareSavedViewOutput(
            viewId: $updated->id,
            version: $updated->version,
            shares: array_map(
                static fn (SavedViewShare $share): array => [
                    'id' => $share->id,
                    'target_kind' => $share->targetKind->value,
                    'target_ref' => $share->targetRef,
                    'can_edit' => $share->canEdit,
                ],
                $persisted,
            ),
        );
    }
}
