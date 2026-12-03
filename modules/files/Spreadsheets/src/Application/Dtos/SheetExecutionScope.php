<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Dtos;

use FlexChassis\Kernel\Scope\ScopeContext;

final readonly class SheetExecutionScope
{
    public function __construct(
        public ScopeContext $scope,
        public object $driveContext,
        public ?string $ifMatch = null,
    ) {}
}
