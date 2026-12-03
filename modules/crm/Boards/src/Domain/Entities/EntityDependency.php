<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class EntityDependency
{
    /** @var list<string> */
    public const array ALLOWED_DEP_TYPES = ['FS', 'SS', 'FF', 'SF'];

    private const string ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}\z/';

    public function __construct(
        public string $id,
        public string $companyId,
        public string $predecessorType,
        public string $predecessorId,
        public string $successorType,
        public string $successorId,
        public string $depType,
        public int $lagWorkMinutes = 0,
        public string $createdAt = '',
    ) {
        if (preg_match(self::ENTITY_TYPE_PATTERN, $predecessorType) !== 1 || preg_match(self::ENTITY_TYPE_PATTERN, $successorType) !== 1) {
            throw new DomainProblem(ProblemCategory::Validation, 'boards.invalid_entity_type', 'Dependency entity types must match <domain>.<entity>.');
        }

        if (! in_array($depType, self::ALLOWED_DEP_TYPES, true)) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_dependency_type',
                sprintf('Dependency type "%s" must be one of FS, SS, FF, SF.', $depType),
            );
        }

        if ($predecessorType === $successorType && strtolower($predecessorId) === strtolower($successorId)) {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'boards.dependency_cycle_detected',
                'Self-loop entity dependency is forbidden.',
            );
        }
    }

    #[\NoDiscard]
    public function predecessorKey(): string
    {
        return $this->predecessorType.':'.strtolower($this->predecessorId);
    }

    #[\NoDiscard]
    public function successorKey(): string
    {
        return $this->successorType.':'.strtolower($this->successorId);
    }
}
