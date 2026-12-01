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

    public function handle(ScopeContext $scope, array $input, string $operationId, array $actor, ?string $traceparent): string
    {
        AuditScope::requireBound($scope);
        $row = $this->redactor->redact($input, $scope->scopeId, $operationId, $actor, $traceparent);

        return $this->log->append($scope, $row);
    }
}
