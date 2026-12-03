<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class UpdateProjectInput
{
    /**
     * @param ?list<string> $enabledFeatures
     */
    public function __construct(
        #[FromRoute('projectId')]
        public string $projectId,
        public int $expectedVersion,
        public ?string $title = null,
        public ?string $visibility = null,
        public ?array $enabledFeatures = null,
        public ?string $scrumConfigJson = null,
        public ?string $customFieldsJson = null,
    ) {}
}
