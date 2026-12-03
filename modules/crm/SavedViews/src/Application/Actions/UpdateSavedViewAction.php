<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\FieldViolation;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Application\Services\StrictJsonAstDecoder;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;
use FlexCrm\Modules\SavedViews\Domain\Services\ViewAstFlsSanitizer;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\FlsQuerySanitizeMode;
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
    id: 'views.saved_views.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Update a saved view with optimistic concurrency control (version) and FLS anti-oracle verification.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/views/saved-views/{viewId}')]
#[ExposeWire(path: '/internal/v1/views/saved-views/update', allowedCallers: ['crm', 'ai'])]
#[ExposeMcp(
    name: 'views_update_saved_view',
    description: 'Update saved view configuration, filters, sorting, or display fields with optimistic concurrency version.',
    idempotentHint: true,
)]
#[RequiresPermission('views.view.edit')]
#[RequiresEntitlement(featureKey: 'ai.mcp_write.enabled', appSlot: 'plan:base')]
final readonly class UpdateSavedViewAction
{
    public function __construct(
        private SavedViewRepository $views,
        private SavedViewShareRepository $shares,
        private FieldPolicyResolver $fieldPolicies,
        private ViewAstFlsSanitizer $sanitizer,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateSavedViewInput $input, OperationContext $ctx): UpdateSavedViewOutput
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

        if (! $this->canMutate($existing, $ctx)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.edit_forbidden',
                detail: 'Actor does not have permission to edit this saved view.',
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
                context: [
                    'view_id' => $existing->id,
                    'expected_version' => $input->expectedVersion,
                    'actual_version' => $existing->version,
                ],
            );
        }

        $title = $input->title !== null ? trim($input->title) : $existing->title;
        $titleLen = function_exists('mb_strlen') ? mb_strlen($title) : strlen($title);
        if ($title === '' || $titleLen > 200) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_title',
                detail: 'Saved view title must be 1..200 characters.',
                violations: [new FieldViolation('/title', 'invalid_title', 'Title must be 1..200 characters.')],
            );
        }

        $filterAst = $input->filterAstJson !== null
            ? StrictJsonAstDecoder::decodeObject($input->filterAstJson, '/filterAstJson')
            : $existing->filterAst;
        $sortSpec = $input->sortSpecJson !== null
            ? StrictJsonAstDecoder::decodeList($input->sortSpecJson, '/sortSpecJson')
            : $existing->sortSpec;
        $displayFields = $input->displayFields ?? $existing->displayFields;
        $timezone = $input->creatorTimezone ?? $existing->creatorTimezone;

        $spec = FilterQuerySpec::fromArrays(
            filterAst: $filterAst,
            sortSpec: $sortSpec,
            displayFields: $displayFields,
            creatorTimezone: $timezone,
        );

        $referenced = $this->sanitizer->collectReferencedFields($spec);
        $modes = $this->fieldPolicies->resolveModes($existing->entityType, $referenced, $ctx);
        $sanitized = $this->sanitizer->sanitize($spec, $modes, FlsQuerySanitizeMode::DirectReject403);

        $updated = new SavedView(
            id: $existing->id,
            companyId: $existing->companyId,
            entityType: $existing->entityType,
            ownerUserId: $existing->ownerUserId,
            title: $title,
            viewType: $input->viewType ?? $existing->viewType,
            visibility: $input->visibility ?? $existing->visibility,
            creatorTimezone: $sanitized->spec->creatorTimezone,
            filterAst: $sanitized->spec->filter->toArray(),
            sortSpec: array_map(static fn ($s): array => $s->toArray(), $sanitized->spec->sortSpec),
            displayFields: $sanitized->spec->displayFields,
            version: $existing->version + 1,
            createdAt: $existing->createdAt,
            updatedAt: new DateTimeImmutable('now'),
        );

        $savedRecord = $this->views->updateWithOcc($updated->toRecord(), $input->expectedVersion);

        return UpdateSavedViewOutput::fromEntity(SavedView::fromRecord($savedRecord));
    }

    private function canMutate(SavedView $view, OperationContext $ctx): bool
    {
        if ($view->isOwnedBy($ctx->actorUserId->value)) {
            return true;
        }

        if (! $view->isShared()) {
            return false;
        }

        $shares = $this->shares->findByViewId($view->id);
        foreach ($shares as $shareRecord) {
            $share = SavedViewShare::fromRecord($shareRecord);
            if (! $share->canEdit) {
                continue;
            }
            if ($this->shareMatchesActor($share->targetKind, $share->targetRef, $view->companyId, $ctx)) {
                return true;
            }
        }

        return false;
    }

    private function shareMatchesActor(
        ShareTargetKind $kind,
        string $ref,
        string $companyId,
        OperationContext $ctx,
    ): bool {
        return match ($kind) {
            ShareTargetKind::User => strtolower($ref) === strtolower($ctx->actorUserId->value),
            ShareTargetKind::Role => $ctx->activeRoleId !== null && strtolower($ref) === strtolower($ctx->activeRoleId->value),
            ShareTargetKind::Company => strtolower($ref) === strtolower($companyId),
            ShareTargetKind::Department => $ctx->orgScopeLtree !== null
                && ($ctx->orgScopeLtree === $ref || str_starts_with($ctx->orgScopeLtree, $ref.'.')),
        };
    }
}
