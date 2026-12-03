<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Application\Queries;

use FlexCrm\Modules\SavedViews\Application\Services\SavedViewExecutionService;
use FlexCrm\Modules\SavedViews\Application\Services\StrictJsonAstDecoder;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\FilterQuerySpec;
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
    public function __construct(
        private SavedViewExecutionService $executionService,
    ) {}

    #[\NoDiscard]
    public function execute(ExecuteSavedViewInput $input, OperationContext $ctx): ExecuteSavedViewOutput
    {
        $clampedLimit = max(1, min(50, $input->limit));
        $page = new CursorPage(
            limit: $clampedLimit,
            afterId: $input->cursorId,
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
            viewId: $result['view']->id,
            entityType: $result['view']->entityType->value,
            viewType: $result['view']->viewType->value,
            rows: $normalizedRows,
            maskedFields: $result['masked_fields'],
            strippedHiddenFields: $result['stripped_hidden_fields'],
            nextCursor: $result['next_cursor'],
        );
    }
}
