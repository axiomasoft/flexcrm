<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class UpdateWorkflowCatalogItemInput
{
    /**
     * @param array<string, mixed>|null $blueprint
     */
    public function __construct(
        public string $catalog,
        public string $id,
        public ?string $slug = null,
        public ?string $kind = null,
        public ?bool $isActive = null,
        public ?array $blueprint = null,
    ) {}
}
