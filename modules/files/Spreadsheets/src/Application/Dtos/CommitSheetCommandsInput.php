<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Dtos;

final readonly class CommitSheetCommandsInput
{
    /**
     * @param list<array<string, mixed>> $commands
     * @param array<string, int> $pv
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $node,
        public string $commandId,
        public int $expectedGeneration,
        public array $commands,
        public array $pv,
        public ?string $policy = null,
        public ?string $ifMatch = null,
        public array $providedFields = [],
    ) {}
}
