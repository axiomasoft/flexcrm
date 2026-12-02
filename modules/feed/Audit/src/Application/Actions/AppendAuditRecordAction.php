<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Actions;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Domain\AuditScope;

final readonly class AppendAuditRecordAction
{
    public function __construct(private AuditRedactor $redactor, private AuditLogRepository $log) {}

    public function handle(ScopeContext $scope, array $input, string $operationId, array $actor, ?string $traceparent,
        ?string $inputHash = null): string
    {
        return $this->appendPrepared($scope, $this->prepare($scope, $input, $operationId, $actor, $traceparent), $inputHash);
    }

    public function prepare(ScopeContext $scope, array $input, string $operationId, array $actor, ?string $traceparent): array
    {
        AuditScope::requireBound($scope);

        return $this->redactor->redact($input, $scope->scopeId, $operationId, $actor, $traceparent);
    }

    public function appendPrepared(ScopeContext $scope, array $row, ?string $inputHash = null): string
    {
        return $this->log->append($scope, $row, $inputHash);
    }

    public function replay(ScopeContext $scope, string $operationId, string $inputHash): ?string
    {
        return $this->log->replay($scope, $operationId, $inputHash);
    }
}
