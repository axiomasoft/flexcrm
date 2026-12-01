<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use RuntimeException;

final class AuditProcessScope
{
    public function resolve(?string $companyId = null): ScopeContext
    {
        $incarnation = $this->required('AUDIT_TENANT_INCARNATION');
        $scope = new ScopeContext(
            'flexcrm', $this->required('AUDIT_ACCOUNT_ID'), $incarnation, $companyId, ScopeMode::System,
            [], null, null, SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $this->required('AUDIT_TENANT_RESOURCE_REF'), $incarnation, $this->required('AUDIT_TENANT_RECOVERY_GENERATION'),
            ),
        );
        AuditScope::requireBound($scope);

        return $scope;
    }

    private function required(string $variable): string
    {
        $value = getenv($variable);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('An explicit audit process tenant binding is required.');
        }

        return $value;
    }
}
