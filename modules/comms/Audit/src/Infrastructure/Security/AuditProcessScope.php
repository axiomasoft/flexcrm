<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use RuntimeException;

final class AuditProcessScope
{
    public function forIdentity(WireContext $identity, array $visible, int $timeoutMs): ScopeContext
    {
        $process = $this->resolve();
        if ($identity->accountId !== $process->accountId || $identity->incarnation !== $process->incarnation
            || $identity->companyMode->isSystem() || $identity->companyId === null || $identity->activeRoleId === null
            || !array_is_list($visible) || !in_array($identity->companyId, $visible, true)
            || count($visible) !== count(array_filter($visible, AuditRedactor::uuid(...)))
            || ($identity->companyMode === ScopeMode::Scoped && $visible !== [$identity->companyId])) {
            throw new WireError('audit_scope_denied', 403, 'The identity does not match the audit tenant and company scope.');
        }

        return new ScopeContext('flexcrm', $process->accountId, $process->incarnation, $identity->companyId,
            $identity->companyMode, $visible, $identity->actorId, $identity->activeRoleId, $process->searchPath,
            activeRoleSlug: $identity->activeRoleSlug, scopeGucNoun: 'company', binding: $process->binding,
            statementTimeoutMs: $timeoutMs);
    }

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
