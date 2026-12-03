<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class TransitionProjectStatusInput
{
    public function __construct(
        #[FromRoute('projectId')]
        public string $projectId,
        public string $targetStatus,
        public int $expectedVersion,
    ) {}
}
