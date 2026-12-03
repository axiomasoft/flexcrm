<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class SaveWorkflowDraftInput
{
    /**
     * @param array<string, mixed> $graph
     * @param array<string, mixed> $trigger
     */
    public function __construct(
        public string $id,
        public int $revision,
        public array $graph,
        public array $trigger = [],
    ) {}
}
