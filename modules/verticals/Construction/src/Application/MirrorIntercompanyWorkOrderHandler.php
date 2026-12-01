<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Verticals\Construction\Contracts\IntercompanyMirrorPort;
use Illuminate\Database\ConnectionInterface;

final readonly class MirrorIntercompanyWorkOrderHandler
{
    public function __construct(private IntercompanyMirrorPort $mirror) {}

    public function workOrder(ConnectionInterface $db, ScopeContext $source, ScopeContext $target, string $id): string
    {
        return $this->mirror->workOrder($db, $source, $target, $id);
    }

    public function signedAct(ConnectionInterface $db, ScopeContext $source, ScopeContext $target, string $id, string $targetEstimateId, array $itemMap): string
    {
        return $this->mirror->signedAct($db, $source, $target, $id, $targetEstimateId, $itemMap);
    }
}
