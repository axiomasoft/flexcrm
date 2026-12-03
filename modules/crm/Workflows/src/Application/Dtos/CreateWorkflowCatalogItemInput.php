<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class CreateWorkflowCatalogItemInput
{
    /**
     * @param array<string, mixed>|null $blueprint
     */
    public function __construct(
        public string $catalog,
        public string $slug,
        public string $kind,
        public ?bool $isActive = null,
        public ?array $blueprint = null,
    ) {}
}
