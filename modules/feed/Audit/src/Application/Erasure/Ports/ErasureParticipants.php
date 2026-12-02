<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Erasure\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Erasure\ErasureCellReceipt;

interface ErasureParticipants
{
    /** Read-only checks of local storage, Messenger, Files and KnowKit. Return the exact verified domains. */
    public function preflight(ScopeContext $scope): array;

    /** Phase 2: revoke sessions/WS and purge subject data in the Messenger & Notifications cell over signed Wire RPC. */
    public function messenger(ScopeContext $scope, array $job): ErasureCellReceipt;

    /** Phase 3: request/reconcile statutory holds & erasure in the Files cell over signed Wire RPC. */
    public function files(ScopeContext $scope, array $job): ErasureCellReceipt;

    /** Phase 4: bounded intra-cell Feed erasure; return the next durable cursor, or null once complete. */
    public function feed(ScopeContext $scope, array $job, int $batchSize): ?array;

    /** Phase 5: purge subject PII map in the AI KnowKit cell over signed Wire RPC. */
    public function knowKit(ScopeContext $scope, array $job): ErasureCellReceipt;
}
