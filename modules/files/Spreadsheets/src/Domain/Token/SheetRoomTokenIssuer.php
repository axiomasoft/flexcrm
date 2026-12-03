<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Token;

use FlexChassis\Kernel\Scope\ScopeContext;

interface SheetRoomTokenIssuer
{
    /** @return array<string, mixed> */
    public function issueSession(ScopeContext $scope, object $driveContext, string $nodeId): array;

    public function bindTokenScope(string $token, ScopeContext $scope): string;
}
