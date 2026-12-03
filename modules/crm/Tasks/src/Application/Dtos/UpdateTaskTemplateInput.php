<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class UpdateTaskTemplateInput
{
    /**
     * @param list<array<string, mixed>> $nodes
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $title,
        public array $nodes,
    ) {}
}
