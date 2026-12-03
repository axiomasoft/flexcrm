<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class StartWorkflowInstanceInput
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $id,
        public string $subjectType,
        public string $subjectId,
        public array $context = [],
    ) {}
}
