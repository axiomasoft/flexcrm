<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class LinkEntityToProjectInput
{
    public function __construct(
        #[FromRoute('projectId')]
        public string $projectId,
        public string $entityType,
        public string $entityId,
        public bool $exposeSummaryToGuests = false,
        public string $mutation = 'link',
    ) {}
}
