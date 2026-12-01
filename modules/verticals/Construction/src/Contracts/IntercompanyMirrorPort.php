<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Contracts;

use FlexChassis\Kernel\Scope\ScopeContext;
use Illuminate\Database\ConnectionInterface;

interface IntercompanyMirrorPort
{
    public function workOrder(ConnectionInterface $db, ScopeContext $source, ScopeContext $target, string $id): string;

    public function signedAct(ConnectionInterface $db, ScopeContext $source, ScopeContext $target, string $id, string $targetEstimateId, array $itemMap): string;
}
