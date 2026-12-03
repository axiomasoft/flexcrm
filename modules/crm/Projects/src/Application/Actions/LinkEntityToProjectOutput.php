<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

final readonly class LinkEntityToProjectOutput
{
    public function __construct(
        public string $projectId,
        public string $entityType,
        public string $entityId,
        public bool $exposeSummaryToGuests,
        public bool $linked,
    ) {}
}
