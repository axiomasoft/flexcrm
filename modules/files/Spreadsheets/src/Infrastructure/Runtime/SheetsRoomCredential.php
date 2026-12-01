<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use FlexChassis\Kernel\Scope\ScopeContext;
use Vaulter\Collaboration\CollaborationCall;

final readonly class SheetsRoomCredential
{
    /** @param array{global:int,drive:int,node:int,subject:int} $permissions */
    public function __construct(
        public CollaborationCall $call,
        public ScopeContext $scope,
        public array $permissions,
    ) {}
}
