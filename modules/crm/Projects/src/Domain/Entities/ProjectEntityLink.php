<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Entities;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final readonly class ProjectEntityLink
{
    private const string ENTITY_TYPE_PATTERN = '/\A[a-z][a-z0-9_]{1,23}\.[a-z][a-z0-9_]{1,39}\z/';

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        public string $id,
        public string $projectId,
        public string $companyId,
        public string $entityType,
        public string $entityId,
        public bool $exposeSummaryToGuests = false,
        public string $linkedAt = '',
    ) {
        if (preg_match(self::ENTITY_TYPE_PATTERN, $entityType) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_entity_type',
                sprintf('Entity link type "%s" must match <domain>.<entity>.', $entityType),
            );
        }

        if (preg_match(self::UUID_PATTERN, $entityId) !== 1) {
            throw new DomainProblem(
                ProblemCategory::Validation,
                'projects.invalid_entity_id',
                'Entity link entityId must be a valid UUID.',
            );
        }
    }

    #[\NoDiscard]
    public function entityKey(): string
    {
        return $this->entityType.':'.strtolower($this->entityId);
    }
}
