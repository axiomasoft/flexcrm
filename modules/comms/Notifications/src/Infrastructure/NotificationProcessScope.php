<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use RuntimeException;

final class NotificationProcessScope
{
    public function worker(): ScopeContext
    {
        $incarnation = $this->required('INCARNATION');

        return new ScopeContext('flexcrm', NotificationInput::uuid($this->required('ACCOUNT_ID')), $incarnation,
            null, ScopeMode::System, [], null, null,
            SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $this->required('RESOURCE_REF'), $incarnation, $this->required('RECOVERY_GENERATION'),
            ), statementTimeoutMs: 2000);
    }

    public function wire(WireCall $call): ScopeContext
    {
        $process = $this->worker();
        $identity = $call->context;
        if ($identity->accountId !== $process->accountId || $identity->incarnation !== $process->incarnation
            || $identity->companyId === null || $identity->activeRoleId === null || $identity->companyMode->isSystem()
            || $call->operationId !== $call->idempotencyKey) {
            throw new WireError('notification_scope_denied', 403, 'The signed command does not match the Comms tenant and company.');
        }

        return new ScopeContext('flexcrm', $process->accountId, $process->incarnation, $identity->companyId,
            $identity->companyMode, [$identity->companyId], $identity->actorId, $identity->activeRoleId,
            $process->searchPath, activeRoleSlug: $identity->activeRoleSlug, scopeGucNoun: 'company', binding: $process->binding,
            statementTimeoutMs: $call->deadline->statementTimeoutMs());
    }

    private function required(string $name): string
    {
        $value = getenv('FLEXCRM_NOTIFICATIONS_TENANT_'.$name);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('An explicit Notifications tenant binding is required.');
        }

        return $value;
    }
}
