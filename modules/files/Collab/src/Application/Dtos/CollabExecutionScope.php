<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Dtos;

use FlexChassis\Kernel\Scope\ScopeContext;

final readonly class CollabExecutionScope
{
    public function __construct(
        public ScopeContext $scope,
        public object $actor,
        public ?string $routeName = null,
    ) {}
}
