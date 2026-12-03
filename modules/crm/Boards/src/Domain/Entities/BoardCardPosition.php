<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class BoardCardPosition
{
    private const string RANK_KEY_PATTERN = '/\A[0-9A-Za-z]{1,128}\z/';

    private const string ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}\z/';

    public function __construct(
        public string $boardId,
        public string $entityType,
        public string $entityId,
        public string $companyId,
        public string $columnId,
        public string $rankKey,
        public ?string $sprintId = null,
        public string $updatedAt = '',
    ) {
        if (preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_entity_type', sprintf('Card entityType "%s" is invalid.', $entityType));
        }

        if (preg_match(self::RANK_KEY_PATTERN, $rankKey) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_rank_key', 'Card rankKey must be 1..128 Base-62 ASCII characters.');
        }
    }
}
