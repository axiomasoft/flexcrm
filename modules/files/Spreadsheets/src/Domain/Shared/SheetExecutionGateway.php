<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Shared;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;

interface SheetExecutionGateway
{
    /** @return array{0: SheetScope, 1: SheetTarget} */
    public function resolveTarget(ScopeContext $scope, object $driveContext, string $nodeId): array;

    public function formatMarker(int $generation, int $position, string $contentHash): object;
}
