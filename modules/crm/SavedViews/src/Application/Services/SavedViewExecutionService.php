<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterAstCompiler;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;
use FlexCrm\Modules\SavedViews\Domain\Services\ViewAstFlsSanitizer;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\FlsQuerySanitizeMode;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\ShareTargetKind;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Orchestrates SavedView authorization, pre-SQL FLS sanitization, AST compilation,
 * WireDeadlineBudget verification, and domain executor dispatch.
 */
final readonly class SavedViewExecutionService
{
    /**
     * @param (Closure(): int)|null $monotonicClockNs Optional monotonic nanosecond clock (`S03`)
     */
    public function __construct(
        private SavedViewRepository $views,
        private SavedViewShareRepository $shares,
        private FieldPolicyResolver $fieldPolicies,
        private ViewAstFlsSanitizer $sanitizer,
        private FilterAstCompiler $compiler,
        private SavedViewExecutorRegistry $executors,
        private ?Closure $monotonicClockNs = null,
        private ?AccessPipeline $access = null,
    ) {}

    /**
     * @return array{
     *   view: SavedView,
     *   rows: list<array<string, mixed>>,
     *   next_cursor: ?string,
     *   masked_fields: list<string>,
     *   stripped_hidden_fields: list<string>
     * }
     */
    #[\NoDiscard]
    public function executeSavedView(
        string $viewId,
        CursorPage $page,
        OperationContext $ctx,
        ?FilterQuerySpec $adHocOverride = null,
    ): array {
        $viewRecord = $this->views->findById($viewId);
        if ($viewRecord === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'views.not_found',
                detail: sprintf('Saved view "%s" was not found.', $viewId),
                context: ['view_id' => $viewId],
            );
        }
        $view = SavedView::fromRecord($viewRecord);

        $this->assertViewReadable($view, $ctx);
        $this->assertWireBudget($ctx);

        $spec = $adHocOverride ?? $view->toFilterQuerySpec();
        $mode = $adHocOverride !== null || ! $view->isShared()
            ? FlsQuerySanitizeMode::DirectReject403
            : FlsQuerySanitizeMode::SanitizeForSharedView;

        $referenced = $this->sanitizer->collectReferencedFields($spec);
        $fieldModes = $this->fieldPolicies->resolveModes($view->entityType, $referenced, $ctx);

        // Enforce FLS AST sanitization strictly BEFORE compiling SQL
        $sanitized = $this->sanitizer->sanitize($spec, $fieldModes, $mode);
        $clampedPage = $page->clampLimit(50);
        $authorization = $this->prepareEntityAuthorization($view->entityType, $ctx, $view->companyId);
        $compiled = $this->compiler->compile(
            $view->entityType,
            $sanitized,
            $clampedPage,
            companyIds: [$view->companyId],
        );
        $compiled = new \FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery(
            $compiled->sql, $compiled->whereClause, $compiled->orderByClause,
            $compiled->bindings, $compiled->selectColumns, $compiled->maskedFields, $authorization,
        );

        $executor = $this->executors->resolve($view->entityType);
        $result = $this->access->execute(
            $authorization,
            fn (): array => $executor->execute($view->entityType, $compiled, $clampedPage, $ctx),
        );

        $maskedLookup = array_fill_keys($sanitized->maskedFields, true);
        $hiddenLookup = array_fill_keys($sanitized->strippedHiddenFields, true);
        $projectedRows = [];
        foreach ($result['rows'] as $row) {
            $cleanRow = [];
            foreach ($row as $field => $value) {
                $fieldKey = (string) $field;
                if (isset($hiddenLookup[$fieldKey])) {
                    continue;
                }
                $cleanRow[$fieldKey] = isset($maskedLookup[$fieldKey]) ? '***' : $value;
            }
            $projectedRows[] = $cleanRow;
        }

        return [
            'view' => $view,
            'rows' => $projectedRows,
            'next_cursor' => $result['next_cursor'],
            'masked_fields' => $sanitized->maskedFields,
            'stripped_hidden_fields' => $sanitized->strippedHiddenFields,
        ];
    }

    private function prepareEntityAuthorization(EntityTypeKey $entityType, OperationContext $ctx, string $company): PreparedAuthorization
    {
        if ($this->access === null || !str_starts_with($entityType->value, 'sales.')) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.access_denied',
                detail: 'The saved view entity authorization is unavailable.',
            );
        }

        // Aliases are resolved by the catalog. A denial must never trigger a second authorization.
        $permission = 'crm.'.substr($entityType->value, 6).'.view';
        $grant = $this->access->prepare($permission, [], collection: true);
        if ($grant->accountId !== $ctx->accountId->value || $grant->companyId !== $ctx->activeCompanyId?->value
            || $grant->actorId !== $ctx->actorUserId->value || $grant->activeRoleId !== $ctx->activeRoleId?->value
            || $grant->policyEpoch !== $ctx->policyEpoch || !in_array($company, $grant->companyScopeIds, true)
            || !in_array($company, $ctx->visibleCompanyIds, true)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'views.access_denied', 'Saved view authorization mismatch.');
        }

        return $grant;
    }

    private function assertViewReadable(SavedView $view, OperationContext $ctx): void
    {
        if (! in_array($view->companyId, $ctx->visibleCompanyIds, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.access_denied',
                detail: 'Saved view is outside the actor visible company scope.',
                context: ['view_id' => $view->id],
            );
        }

        if ($view->isOwnedBy($ctx->actorUserId->value)) {
            return;
        }

        if (! $view->isShared()) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.access_denied',
                detail: 'Private saved view is only accessible to its owner.',
                context: ['view_id' => $view->id],
            );
        }

        foreach ($this->shares->findByViewId($view->id) as $shareRecord) {
            $share = SavedViewShare::fromRecord($shareRecord);
            $matched = match ($share->targetKind) {
                ShareTargetKind::User => strtolower($share->targetRef) === strtolower($ctx->actorUserId->value),
                ShareTargetKind::Role => $ctx->activeRoleId !== null
                    && strtolower($share->targetRef) === strtolower($ctx->activeRoleId->value),
                ShareTargetKind::Company => strtolower($share->targetRef) === strtolower($view->companyId),
                ShareTargetKind::Department => $ctx->orgScopeLtree !== null
                    && ($ctx->orgScopeLtree === $share->targetRef || str_starts_with($ctx->orgScopeLtree, $share->targetRef.'.')),
            };

            if ($matched) {
                return;
            }
        }

        throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'views.access_denied',
            detail: 'Actor does not hold a matching share grant for this saved view.',
            context: ['view_id' => $view->id],
        );
    }

    private function assertWireBudget(OperationContext $ctx): void
    {
        if ($ctx->channel !== 'wire') {
            return;
        }

        $nowNs = $this->monotonicClockNs !== null ? ($this->monotonicClockNs)() : hrtime(true);
        $remainingMs = $ctx->remainingBudgetMs($nowNs);
        if ($remainingMs < ExposeWire::MIN_CALLER_BUDGET_MS) {
            throw new DomainProblem(
                category: ProblemCategory::Timeout,
                errorCode: 'views.deadline_budget_exhausted',
                detail: sprintf(
                    'Remaining Wire deadline budget (%dms) is below required %dms.',
                    $remainingMs,
                    ExposeWire::MIN_CALLER_BUDGET_MS,
                ),
            );
        }
    }
}
