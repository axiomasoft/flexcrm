<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Illuminate\Database\Connection;

interface FeedReadAdmission
{
    public function permits(FeedAccess $access, string $feature): bool;

    public function assertCurrent(Connection $db, ScopeContext $scope): void;
}
