<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Server;

use Illuminate\Database\ConnectionInterface;

interface EpochFenceReaderInterface
{
    /**
     * Use the supplied write connection in Tx1. The tenant implementation calls
     * access.verify_epoch_fence_v1 (the eight-argument SECURITY DEFINER ABI over
     * access.acc_epoch_fence) using the authorized principal, session, role and epochs.
     * The shared Control Plane may bind its local equivalent. No authorization provider calls, Redis,
     * remote calls or second connection are allowed in this phase.
     *
     * @throws PolicyEpochDriftException on drift
     * @throws \PDOException SQL failures, including P0001 stale_authz_fence
     */
    public function assertCurrent(ConnectionInterface $transaction, WireCall $call, AuthzSnapshot $snapshot): void;
}
