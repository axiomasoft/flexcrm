<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

final readonly class TransitionProjectStatusOutput
{
    public function __construct(
        public string $projectId,
        public string $previousStatus,
        public string $status,
        public int $version,
    ) {}
}
