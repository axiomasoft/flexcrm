<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final class FeedWorkerScope
{
    public function forCompany(string $company, ?string $account = null): ScopeContext
    {
        $boundAccount = $this->required('FLEXCRM_FEED_ACCOUNT_ID');
        if (!Uuid::isValid($boundAccount) || !Uuid::isValid($company)
            || ($account !== null && $account !== $boundAccount)) {
            throw new RuntimeException('Company feed worker tenant binding mismatch.');
        }

        $incarnation = $this->required('FLEXCRM_FEED_TENANT_INCARNATION');

        return new ScopeContext('flexcrm', $boundAccount, $incarnation, $company, ScopeMode::Scoped, [$company], null, null,
            SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation(
                $this->required('FLEXCRM_FEED_TENANT_RESOURCE_REF'), $incarnation,
                $this->required('FLEXCRM_FEED_TENANT_RECOVERY_GENERATION'),
            ), statementTimeoutMs: 1000);
    }

    private function required(string $variable): string
    {
        $value = getenv($variable);
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('An explicit feed worker tenant binding is required.');
        }

        return $value;
    }
}
