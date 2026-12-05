<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditPartition;

interface AuditSeals
{
    public function pending(ScopeContext $scope): ?array;

    public function latestChainHash(ScopeContext $scope): string;

    /** Partition of the newest seal, or null when the chain has no root yet. */
    public function latestPartition(ScopeContext $scope): ?string;

    public function cursor(ScopeContext $scope, AuditPartition $partition): AuditCursor;

    public function stage(ScopeContext $scope, array $plan): bool;

    public function stagedSignature(ScopeContext $scope, array $plan, ?array $signature = null): ?array;

    public function finish(ScopeContext $scope, array $plan, array $signature, string $anchor, array $members): bool;

    public function proof(ScopeContext $scope, string $eventId, string $createdAt): ?array;
}
