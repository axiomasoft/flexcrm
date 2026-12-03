<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class Board
{
    /** @var list<string> */
    public const array ALLOWED_MODES = [
        'stage_backed',
        'board_custom',
        'personal_plan',
    ];

    private const string ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}\z/';

    public function __construct(
        public string $id,
        public string $companyId,
        public string $title,
        public string $columnMode,
        public string $entityType,
        public ?string $projectId = null,
        public ?string $savedViewId = null,
        public ?string $ownerUserId = null,
        public ?string $sprintId = null,
        public ?string $subGroupByField = null,
        public int $version = 1,
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
        if (! in_array($columnMode, self::ALLOWED_MODES, true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_column_mode',
                sprintf('Unsupported board column_mode "%s".', $columnMode),
            );
        }

        if (preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_entity_type',
                sprintf('Board entityType "%s" must match <domain>.<entity>.', $entityType),
            );
        }

        $isPersonalPlan = $columnMode === 'personal_plan';
        $hasPersonalPlanOwnerOnly = $ownerUserId !== null && $ownerUserId !== '' && $projectId === null;
        if ($isPersonalPlan !== $hasPersonalPlanOwnerOnly) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_personal_plan_scope',
                'Personal plan boards require owner_user_id and forbid project_id; shared boards forbid owner_user_id.',
            );
        }

        if ($version < 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_version', 'Board version must be >= 1.');
        }
    }

    #[\NoDiscard]
    public function isStageBacked(): bool
    {
        return $this->columnMode === 'stage_backed';
    }

    #[\NoDiscard]
    public function isBoardCustom(): bool
    {
        return $this->columnMode === 'board_custom';
    }

    #[\NoDiscard]
    public function isPersonalPlan(): bool
    {
        return $this->columnMode === 'personal_plan';
    }
}
