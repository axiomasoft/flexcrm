<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Erasure\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Messenger\Application\Erasure\ErasureCellReceipt;

interface ErasureParticipants
{
    /** Read-only checks of local storage, Reverb, Vaulter and KnowKit. Return the exact available spaces. */
    public function preflight(ScopeContext $scope): array;

    /** All participants must deduplicate repeated effects using the job ID and phase/checkpoint. */
    public function terminateSessions(ScopeContext $scope, array $job): void;

    public function files(ScopeContext $scope, array $job): ErasureCellReceipt;

    /** Return the next durable cursor, or null once the phase is complete. */
    public function content(ScopeContext $scope, array $job, int $batchSize): ?array;

    public function derived(ScopeContext $scope, array $job, int $batchSize): ?array;

    public function knowKit(ScopeContext $scope, array $job): ErasureCellReceipt;
}
