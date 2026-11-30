<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;

interface WakeupHandlerInterface
{
    public function type(): WakeupTypeRegistry;

    /** Use only the supplied SQL transaction for effects. Throw to roll back and retry. */
    public function handle(ConnectionInterface $db, ScopeContext $scope, WakeupContext $lease): WakeupOutcome;
}
