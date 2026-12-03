<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class CreateTaskTemplateInput
{
    /**
     * @param list<array<string, mixed>> $nodes
     */
    public function __construct(
        public string $title,
        public array $nodes,
    ) {}
}
