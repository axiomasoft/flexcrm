<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardColumnRepository;
use FlexCrm\Modules\Boards\Domain\Contracts\BoardRepository;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;
use FlexCrm\Modules\Boards\Domain\Services\FractionalRankAllocator;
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
use JsonException;

#[Operation(
    id: 'boards.columns.configure',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Configure or create board columns, WIP limits, stage bindings, and auto_mutations',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/boards/{boardId}/columns')]
#[ExposeWire(path: '/internal/v1/boards/columns/configure', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'boards_configure_columns',
    description: 'Configure board columns, Base-62 order, soft/hard WIP limits, linked stages, and auto_mutations with HITL confirmation.',
)]
#[RequiresPermission('boards.board.configure', resourceParam: 'boardId')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'boards.core.enabled')]
final readonly class ConfigureBoardColumnsAction
{
    public function __construct(
        private BoardRepository $boards,
        private BoardColumnRepository $columns,
        private FractionalRankAllocator $rankAllocator = new FractionalRankAllocator(),
    ) {}

    #[\NoDiscard]
    public function execute(ConfigureBoardColumnsInput $in, OperationContext $ctx): ConfigureBoardColumnsOutput
    {
        if ($ctx->activeCompanyId === null) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.active_company_required', 'Active company context is required.');
        }

        $boardId = strtolower(trim($in->boardId));
        $existingBoard = $this->boards->findById($boardId);

        if ($existingBoard === null) {
            $mode = $in->columnMode ?? 'board_custom';
            $entityType = $in->entityType ?? '';
            if ($entityType === '') {
                throw new DomainProblem(
                    ProblemCategory::Validation,
                    'boards.entity_type_required',
                    'Creating a new board requires an explicit entityType.',
                );
            }
            $board = new Board(
                id: $boardId,
                companyId: $ctx->activeCompanyId->value,
                title: $in->boardTitle ?? 'Board',
                columnMode: $mode,
                entityType: $entityType,
                projectId: $mode === 'personal_plan' ? null : $in->projectId,
                ownerUserId: $mode === 'personal_plan' ? $ctx->actorUserId->value : null,
                subGroupByField: $in->subGroupByField,
                version: 1,
            );
            $savedBoard = $this->boards->save($board, null);
        } else {
            $nextVersion = ($in->expectedVersion ?? $existingBoard->version) + 1;
            $board = new Board(
                id: $existingBoard->id,
                companyId: $existingBoard->companyId,
                title: $in->boardTitle ?? $existingBoard->title,
                columnMode: $existingBoard->columnMode,
                entityType: $existingBoard->entityType,
                projectId: $existingBoard->projectId,
                savedViewId: $existingBoard->savedViewId,
                ownerUserId: $existingBoard->ownerUserId,
                sprintId: $existingBoard->sprintId,
                subGroupByField: $in->subGroupByField ?? $existingBoard->subGroupByField,
                version: $nextVersion,
                createdAt: $existingBoard->createdAt,
            );
            $savedBoard = $this->boards->save($board, $in->expectedVersion ?? $existingBoard->version);
        }

        $rawColumns = $this->decodeColumnSpecs($in->columnsSpecJson);
        if ($rawColumns === []) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.empty_columns', 'At least one board column is required.');
        }

        $allocatedKeys = $this->rankAllocator->rebalanceKeys(count($rawColumns));
        $domainColumns = [];

        foreach ($rawColumns as $idx => $spec) {
            $colId = isset($spec['id']) && is_string($spec['id']) && $spec['id'] !== ''
                ? strtolower(trim($spec['id']))
                : UuidV7::generate();
            $rankKey = isset($spec['rank_key']) && is_string($spec['rank_key']) && $spec['rank_key'] !== ''
                ? $spec['rank_key']
                : $allocatedKeys[$idx];
            /** @var list<array<string, mixed>> $autoMutations */
            $autoMutations = isset($spec['auto_mutations']) && is_array($spec['auto_mutations']) && array_is_list($spec['auto_mutations'])
                ? $spec['auto_mutations']
                : [];

            $domainColumns[] = new BoardColumn(
                id: $colId,
                boardId: $savedBoard->id,
                companyId: $savedBoard->companyId,
                title: (string) ($spec['title'] ?? ''),
                rankKey: $rankKey,
                linkedStageId: isset($spec['linked_stage_id']) && is_string($spec['linked_stage_id']) && $spec['linked_stage_id'] !== ''
                    ? strtolower(trim($spec['linked_stage_id']))
                    : null,
                wipLimitSoft: isset($spec['wip_limit_soft']) && is_int($spec['wip_limit_soft']) ? $spec['wip_limit_soft'] : null,
                wipLimitHard: isset($spec['wip_limit_hard']) && is_int($spec['wip_limit_hard']) ? $spec['wip_limit_hard'] : null,
                isDefaultUnplanned: (bool) ($spec['is_default_unplanned'] ?? false),
                isTerminalDone: (bool) ($spec['is_terminal_done'] ?? false),
                autoMutations: $autoMutations,
            );
        }

        $persistedColumns = $this->columns->saveBoardColumns($savedBoard->id, $domainColumns);
        $serialized = [];
        foreach ($persistedColumns as $col) {
            $serialized[] = [
                'column_id' => $col->id,
                'title' => $col->title,
                'rank_key' => $col->rankKey,
                'linked_stage_id' => $col->linkedStageId,
                'wip_limit_soft' => $col->wipLimitSoft,
                'wip_limit_hard' => $col->wipLimitHard,
                'is_default_unplanned' => $col->isDefaultUnplanned,
                'is_terminal_done' => $col->isTerminalDone,
            ];
        }

        return new ConfigureBoardColumnsOutput(
            boardId: $savedBoard->id,
            columnMode: $savedBoard->columnMode,
            version: $savedBoard->version,
            columns: $serialized,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeColumnSpecs(string $rawJson): array
    {
        try {
            $decoded = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_columns_json', 'columnsSpecJson must be valid JSON.');
        }

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_columns_json', 'columnsSpecJson must decode to a JSON list of column objects.');
        }

        $specs = [];
        foreach ($decoded as $item) {
            if (! is_array($item)) {
                throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_columns_json', 'Each column entry must be an object.');
            }
            /** @var array<string, mixed> $item */
            $specs[] = $item;
        }

        return $specs;
    }
}
