<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class CreateTaskTypeInput
{
    /**
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $slug,
        public ?string $parentTypeId = null,
        public ?bool $requiresAcceptance = null,
        public ?bool $isArchived = null,
        public array $providedFields = [],
    ) {}
}
