<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Domain\AuditPartition;

interface AuditArchives
{
    /** @return list<AuditPartition> */
    public function pending(ScopeContext $scope): array;

    public function prepare(ScopeContext $scope, AuditPartition $partition, DateTimeImmutable $lockUntil): ?array;

    public function coverage(ScopeContext $scope, AuditPartition $partition): ?array;

    public function manifest(ScopeContext $scope, AuditPartition $partition): ?array;

    public function record(ScopeContext $scope, array $manifest): void;
}
