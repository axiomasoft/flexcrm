<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Ports;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditPartition;

interface AuditLogRepository
{
    public function append(ScopeContext $scope, array $row, ?string $inputHash = null): string;

    public function replay(ScopeContext $scope, string $operationId, string $inputHash): ?string;

    /** @return list<array<string,mixed>> */
    public function poll(ScopeContext $scope, AuditCursor $cursor, int $limit, ?AuditPartition $partition = null): array;

    /** @return list<array<string,mixed>> */
    public function page(ScopeContext $scope, ?string $createdAt, ?string $seq, int $limit): array;

    public function export(ScopeContext $scope, AuditCursor $cursor, int $limit, ?string $xmin): array;

    public function event(ScopeContext $scope, string $id): ?array;
}
