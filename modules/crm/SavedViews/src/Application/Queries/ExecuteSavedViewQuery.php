<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\SavedViews\Application\Services\SavedViewExecutionService;
use FlexCrm\Modules\SavedViews\Application\Services\StrictJsonAstDecoder;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterQuerySpec;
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
    id: 'views.saved_views.execute',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Execute a saved view with pre-SQL FLS anti-oracle enforcement and keyset pagination (1..50).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/views/saved-views/{viewId}/execute')]
#[ExposeWire(path: '/internal/v1/views/saved-views/execute', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'views_execute_saved_view',
    description: 'Execute a saved view query with FLS anti-oracle sanitization, clamped pagination (1..50), and _fls_masked_fields.',
    readOnlyHint: true,
)]
#[RequiresPermission('views.view.execute')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class ExecuteSavedViewQuery
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private SavedViewExecutionService $executionService,
        private ?EntityFieldCatalog $fieldCatalog = null,
    ) {}

    #[\NoDiscard]
    public function execute(ExecuteSavedViewInput $input, OperationContext $ctx): ExecuteSavedViewOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->viewId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_view_id',
                detail: 'viewId must be a valid UUID.',
            );
        }

        $cursorId = $input->cursorId !== null && $input->cursorId !== '' ? $input->cursorId : null;
        if ($cursorId !== null && preg_match(self::UUID_PATTERN, $cursorId) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.invalid_cursor',
                detail: 'cursorId must be a valid UUID.',
            );
        }

        $clampedLimit = max(1, min(50, $input->limit));
        $page = new CursorPage(
            limit: $clampedLimit,
            afterId: $cursorId,
            sortValues: $input->sortValues,
        );

        $adHocOverride = null;
        if (
            $input->adHocFilterAstJson !== null
            || $input->adHocSortSpecJson !== null
            || $input->adHocDisplayFields !== null
        ) {
            $filterAst = $input->adHocFilterAstJson !== null
                ? StrictJsonAstDecoder::decodeObject($input->adHocFilterAstJson, '/adHocFilterAstJson')
                : [];
            $sortSpec = $input->adHocSortSpecJson !== null
                ? StrictJsonAstDecoder::decodeList($input->adHocSortSpecJson, '/adHocSortSpecJson')
                : [];

            $adHocOverride = FilterQuerySpec::fromArrays(
                filterAst: $filterAst,
                sortSpec: $sortSpec,
                displayFields: $input->adHocDisplayFields ?? [],
                creatorTimezone: $input->creatorTimezone ?? 'UTC',
            );
        }

        $result = $this->executionService->executeSavedView(
            viewId: $input->viewId,
            page: $page,
            ctx: $ctx,
            adHocOverride: $adHocOverride,
        );

        $view = $result['view'];
        if (! $view->isShared() && ! $view->isOwnedBy($ctx->actorUserId->value)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'views.access_denied',
                detail: 'Private saved view is only accessible to its owner.',
            );
        }
        if ($this->fieldCatalog !== null && $this->fieldCatalog->tableFor($view->entityType) === null) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'views.unregistered_entity_type',
                detail: sprintf('Entity type "%s" is not registered for SavedViews.', $view->entityType->value),
            );
        }

        $normalizedRows = [];
        foreach ($result['rows'] as $row) {
            $normalizedRow = [];
            foreach ($row as $key => $value) {
                $col = (string) $key;
                if ($value === null || is_string($value) || is_int($value) || is_bool($value)) {
                    $normalizedRow[$col] = $value;
                } else {
                    $normalizedRow[$col] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $normalizedRows[] = $normalizedRow;
        }

        return new ExecuteSavedViewOutput(
            viewId: $view->id,
            entityType: $view->entityType->value,
            viewType: $view->viewType->value,
            rows: $normalizedRows,
            _fls_masked_fields: $result['masked_fields'],
            nextCursor: $result['next_cursor'],
        );
    }
}
