<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class BoardColumn
{
    private const string RANK_KEY_PATTERN = '/\A[0-9A-Za-z]{1,128}\z/';

    /**
     * @param list<array<string, mixed>> $autoMutations
     */
    public function __construct(
        public string $id,
        public string $boardId,
        public string $companyId,
        public string $title,
        public string $rankKey,
        public ?string $linkedStageId = null,
        public ?int $wipLimitSoft = null,
        public ?int $wipLimitHard = null,
        public bool $isDefaultUnplanned = false,
        public bool $isTerminalDone = false,
        public array $autoMutations = [],
    ) {
        if (trim($title) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.empty_column_title', 'Board column title must not be empty.');
        }

        if (preg_match(self::RANK_KEY_PATTERN, $rankKey) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_rank_key', 'Board column rankKey must be 1..128 Base-62 ASCII characters.');
        }

        if ($wipLimitSoft !== null && $wipLimitSoft <= 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_wip_limit', 'wipLimitSoft must be positive when set.');
        }

        if ($wipLimitHard !== null && $wipLimitHard <= 0) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_wip_limit', 'wipLimitHard must be positive when set.');
        }

        if ($wipLimitSoft !== null && $wipLimitHard !== null && $wipLimitSoft > $wipLimitHard) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_wip_limit', 'wipLimitSoft cannot exceed wipLimitHard.');
        }
    }
}
