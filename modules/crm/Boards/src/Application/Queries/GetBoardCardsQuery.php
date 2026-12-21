<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardAggregatePolicyResolver;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardPositionRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardCardVisibility;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\ColumnAggregateCalculator;
use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;
use FlexCrm\Modules\Boards\Domain\Services\BoardColumnResolver;
use FlexCrm\Modules\Boards\Presentation\Projection\BoardColumnSummaryProjector;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'boards.cards.get',
    mutation: false,
    summary: 'Get ordered board columns, positioned cards, and FLS-oracle-safe column summaries',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/boards/{boardId}/cards')]
#[ExposeWire(path: '/internal/v1/boards/cards/get', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'boards_get_cards',
    description: 'Fetch ordered board columns, Base-62 ranked cards, and FLS-redacted column aggregate totals.',
    readOnlyHint: true,
)]
#[RequiresPermission('boards.board.view', resourceParam: 'boardId')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.core.enabled')]
final readonly class GetBoardCardsQuery
{
    public function __construct(
        private BoardRepository $boards,
        private BoardColumnRepository $columns,
        private BoardCardPositionRepository $positions,
        private ColumnAggregateCalculator $aggregates,
        private ?BoardAggregatePolicyResolver $aggregatePolicy = null,
        private BoardColumnResolver $columnResolver = new BoardColumnResolver(),
        private BoardColumnSummaryProjector $summaryProjector = new BoardColumnSummaryProjector(),
        private ?BoardCardVisibility $visibility = null,
    ) {}

    public static function computePositionVersion(
        string $boardId,
        string $companyId,
        string $entityType,
        string $entityId,
        string $columnId,
        string $rankKey,
        ?string $linkedStageId,
    ): string {
        $payload = json_encode([
            'b' => $boardId,
            'c' => $companyId,
            't' => $entityType,
            'e' => $entityId,
            'col' => $columnId,
            'r' => $rankKey,
            's' => $linkedStageId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return 'pv1.'.substr(hash('sha256', $payload), 0, 32);
    }

    #[\NoDiscard]
    public function execute(GetBoardCardsInput $in, OperationContext $ctx): GetBoardCardsOutput
    {
        $boardId = strtolower(trim($in->boardId));
        $board = $this->boards->findById($boardId);
        if ($board === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        if (! in_array($board->companyId, $ctx->visibleCompanyIds, true)) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        if ($board->isPersonalPlan() && $board->ownerUserId !== $ctx->actorUserId->value) {
            throw new DomainProblem(ProblemCategory::NotFound, 'boards.board_not_found', 'Board not found.');
        }

        $clampedLimit = max(1, min(50, $in->limit));
        $filterColumnId = $in->columnId !== null ? strtolower(trim($in->columnId)) : null;
        $filterSprintId = $in->sprintId !== null ? strtolower(trim($in->sprintId)) : null;

        $cursorTuple = null;
        if ($in->cursor !== null && $in->cursor !== '') {
            $cursorTuple = $this->decodeCursor(
                cursor: $in->cursor,
                boardId: $board->id,
                companyId: $board->companyId,
                policyEpoch: $ctx->policyEpoch,
                columnId: $filterColumnId,
                sprintId: $filterSprintId,
            );
        }

        $boardColumns = $this->columns->listByBoard($board->id);
        /** @var array<string, BoardColumn> $columnsById */
        $columnsById = [];
        foreach ($boardColumns as $col) {
            $columnsById[$col->id] = $col;
        }

        // Fetch full window up to 512 so visibility filtering runs BEFORE limit, aggregates, and ID disclosure.
        $cardPositions = $this->positions->listByBoard(
            boardId: $board->id,
            columnId: $filterColumnId,
            sprintId: $filterSprintId,
            limit: 512,
        );

        /** @var list<array{column_id: string, entity_type: string, entity_id: string, rank_key: string, sprint_id: ?string, updated_at: string, is_virtual: bool}> $allCandidates */
        $allCandidates = [];
        $positionedEntityIds = [];
        foreach ($cardPositions as $pos) {
            $positionedEntityIds[$pos->entityId] = true;
            $allCandidates[] = [
                'column_id' => $pos->columnId,
                'entity_type' => $pos->entityType,
                'entity_id' => $pos->entityId,
                'rank_key' => $pos->rankKey,
                'sprint_id' => $pos->sprintId,
                'updated_at' => $pos->updatedAt,
                'is_virtual' => false,
            ];
        }

        if ($board->isPersonalPlan() && $in->candidateEntityIds !== [] && $boardColumns !== []) {
            $effectiveCol = $this->columnResolver->resolveEffectiveColumn($board, $boardColumns, null);
            foreach ($in->candidateEntityIds as $rawEntityId) {
                $candidateId = strtolower(trim($rawEntityId));
                if ($candidateId === '' || isset($positionedEntityIds[$candidateId])) {
                    continue;
                }
                if ($filterColumnId !== null && $effectiveCol->id !== $filterColumnId) {
                    continue;
                }
                $positionedEntityIds[$candidateId] = true;
                $allCandidates[] = [
                    'column_id' => $effectiveCol->id,
                    'entity_type' => $board->entityType,
                    'entity_id' => $candidateId,
                    'rank_key' => 'z',
                    'sprint_id' => null,
                    'updated_at' => '',
                    'is_virtual' => true,
                ];
            }
        }

        // Filter visible candidates via entity owner BEFORE limit, aggregates, and ID disclosure.
        $visibleCandidates = $allCandidates;
        if ($this->visibility !== null && $allCandidates !== []) {
            /** @var array<string, list<string>> $idsByType */
            $idsByType = [];
            foreach ($allCandidates as $cand) {
                $idsByType[$cand['entity_type']][] = $cand['entity_id'];
            }
            $visibleSet = [];
            foreach ($idsByType as $type => $ids) {
                $allowed = $this->visibility->filterVisibleEntityIds($board, $type, $ids, $ctx);
                foreach ($allowed as $allowedId) {
                    $visibleSet[$type."\0".$allowedId] = true;
                }
            }
            $visibleCandidates = array_values(array_filter(
                $allCandidates,
                static fn (array $cand): bool => isset($visibleSet[$cand['entity_type']."\0".$cand['entity_id']]),
            ));
        }

        // Deterministic total order: (column_id ASC, rank_key COLLATE "C" ASC, entity_type ASC, entity_id ASC)
        usort($visibleCandidates, static function (array $a, array $b): int {
            return strcmp($a['column_id'], $b['column_id'])
                ?: strcmp($a['rank_key'], $b['rank_key'])
                ?: strcmp($a['entity_type'], $b['entity_type'])
                ?: strcmp($a['entity_id'], $b['entity_id']);
        });

        // Count visible cards per column so hidden cards never leak into column counts.
        $visibleCountByColumn = [];
        foreach ($visibleCandidates as $cand) {
            $colId = $cand['column_id'];
            $visibleCountByColumn[$colId] = ($visibleCountByColumn[$colId] ?? 0) + 1;
        }

        $rawTotals = $this->aggregates->calculateByColumn($board->id);
        $policy = $this->aggregatePolicy !== null
            ? $this->aggregatePolicy->resolveAggregatePolicy($board, $ctx)
            : ['canReadField' => false, 'preventAggInference' => true];

        $serializedColumns = [];
        foreach ($boardColumns as $col) {
            $stat = $rawTotals[$col->id] ?? [
                'visible_sum_minor' => 0,
                'masked_rows_count' => 0,
                'total_rows_count' => 0,
            ];
            $visibleCount = $visibleCountByColumn[$col->id] ?? 0;
            $hiddenCount = max(0, $stat['total_rows_count'] - $visibleCount);

            $summary = $this->summaryProjector->projectColumnAggregate(
                columnId: $col->id,
                visibleSumMinor: $hiddenCount > 0 ? 0 : $stat['visible_sum_minor'],
                maskedRowsCount: $stat['masked_rows_count'] + $hiddenCount,
                totalRowsCount: $visibleCount,
                canReadField: $policy['canReadField'] && $hiddenCount === 0,
                preventAggInference: $policy['preventAggInference'],
            );

            $serializedColumns[] = [
                'column_id' => $col->id,
                'title' => $col->title,
                'rank_key' => $col->rankKey,
                'linked_stage_id' => $col->linkedStageId,
                'wip_limit_soft' => $col->wipLimitSoft,
                'wip_limit_hard' => $col->wipLimitHard,
                'is_default_unplanned' => $col->isDefaultUnplanned,
                'is_terminal_done' => $col->isTerminalDone,
                'card_count' => $visibleCount,
                'sum_minor' => $summary['sum_minor'],
                'masked_rows_count' => $summary['masked_rows_count'],
                'redacted' => $summary['redacted'],
            ];
        }

        // Apply keyset cursor filtering
        $afterCursor = $visibleCandidates;
        if ($cursorTuple !== null) {
            $afterCursor = array_values(array_filter(
                $visibleCandidates,
                static function (array $cand) use ($cursorTuple): bool {
                    $cmp = strcmp($cand['column_id'], $cursorTuple['col'])
                        ?: strcmp($cand['rank_key'], $cursorTuple['r'])
                        ?: strcmp($cand['entity_type'], $cursorTuple['t'])
                        ?: strcmp($cand['entity_id'], $cursorTuple['e']);

                    return $cmp > 0;
                },
            ));
        }

        $hasMore = count($afterCursor) > $clampedLimit;
        $pageItems = array_slice($afterCursor, 0, $clampedLimit);

        $serializedCards = [];
        foreach ($pageItems as $item) {
            $col = $columnsById[$item['column_id']] ?? null;
            $posVersion = self::computePositionVersion(
                boardId: $board->id,
                companyId: $board->companyId,
                entityType: $item['entity_type'],
                entityId: $item['entity_id'],
                columnId: $item['column_id'],
                rankKey: $item['rank_key'],
                linkedStageId: $col?->linkedStageId,
            );
            $serializedCards[] = [
                'column_id' => $item['column_id'],
                'entity_type' => $item['entity_type'],
                'entity_id' => $item['entity_id'],
                'rank_key' => $item['rank_key'],
                'sprint_id' => $item['sprint_id'],
                'updated_at' => $item['updated_at'],
                'position_version' => $posVersion,
            ];
        }

        $nextCursor = null;
        if ($hasMore && $pageItems !== []) {
            $last = $pageItems[array_key_last($pageItems)];
            $nextCursor = $this->encodeCursor(
                boardId: $board->id,
                companyId: $board->companyId,
                policyEpoch: $ctx->policyEpoch,
                columnId: $filterColumnId,
                sprintId: $filterSprintId,
                lastColumnId: $last['column_id'],
                lastRankKey: $last['rank_key'],
                lastEntityType: $last['entity_type'],
                lastEntityId: $last['entity_id'],
            );
        }

        $boardPosVersion = 'bv1.'.substr(hash('sha256', json_encode([
            'b' => $board->id,
            'v' => $board->version,
            'ep' => $ctx->policyEpoch,
            'cards' => array_map(static fn (array $c): string => (string) $c['position_version'], $serializedCards),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), 0, 32);

        return new GetBoardCardsOutput(
            boardId: $board->id,
            columnMode: $board->columnMode,
            columns: $serializedColumns,
            cards: $serializedCards,
            nextCursor: $nextCursor,
            positionVersion: $boardPosVersion,
            policyEpoch: $ctx->policyEpoch,
        );
    }

    private function encodeCursor(
        string $boardId,
        string $companyId,
        int $policyEpoch,
        ?string $columnId,
        ?string $sprintId,
        string $lastColumnId,
        string $lastRankKey,
        string $lastEntityType,
        string $lastEntityId,
    ): string {
        $payload = json_encode([
            'b' => $boardId,
            'c' => $companyId,
            'ep' => $policyEpoch,
            'fc' => $columnId,
            'fs' => $sprintId,
            'col' => $lastColumnId,
            'r' => $lastRankKey,
            't' => $lastEntityType,
            'e' => $lastEntityId,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /**
     * @return array{col: string, r: string, t: string, e: string}
     */
    private function decodeCursor(
        string $cursor,
        string $boardId,
        string $companyId,
        int $policyEpoch,
        ?string $columnId,
        ?string $sprintId,
    ): array {
        $padded = strtr($cursor, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }
        $raw = base64_decode($padded, true);
        if ($raw === false) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_cursor', 'Invalid board pagination cursor.');
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_cursor', 'Invalid board pagination cursor.');
        }

        if (($decoded['b'] ?? null) !== $boardId
            || ($decoded['c'] ?? null) !== $companyId
            || ($decoded['ep'] ?? null) !== $policyEpoch
            || ($decoded['fc'] ?? null) !== $columnId
            || ($decoded['fs'] ?? null) !== $sprintId
            || ! is_string($decoded['col'] ?? null)
            || ! is_string($decoded['r'] ?? null)
            || ! is_string($decoded['t'] ?? null)
            || ! is_string($decoded['e'] ?? null)
        ) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_cursor',
                'Cursor does not match board, scope, policy epoch, or active filters.',
            );
        }

        return [
            'col' => $decoded['col'],
            'r' => $decoded['r'],
            't' => $decoded['t'],
            'e' => $decoded['e'],
        ];
    }
}
