<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Wakeup;

use App\Tenancy\OrgScopeExtensionDecoder;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use Illuminate\Contracts\Cache\Factory;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;

final readonly class WakeupTenantSelection
{
    public function __construct(private Factory $cache) {}

    /** @param array<string, string> $scope */
    public function resolve(string $accountId, array $scope, ?string $incarnation = null): Selection
    {
        if (!TenantRefBridge::isUuidV7($accountId)) {
            throw new ContextDenied();
        }
        $route = $this->cache->store('central')->get('tenant-route:v1:'.$accountId);
        if (!is_array($route) || ($route['state'] ?? null) !== 'active'
            || !is_string($route['resource_ref'] ?? null) || !is_string($route['incarnation'] ?? null)
            || !is_string($route['route_revision'] ?? null)) {
            throw new ContextUnavailable();
        }
        if ($incarnation !== null && $incarnation !== $route['incarnation']) {
            throw new ContextDenied();
        }

        return Selection::tenant(
            new IsolationIdentity('account', $accountId),
            new ProfileRef('laravel-pg-database', 1),
            [new ExtensionRef(OrgScopeExtensionDecoder::TYPE, OrgScopeExtensionDecoder::VERSION, true, $scope)],
            new BindingExpectation($route['resource_ref'], $route['incarnation'], $route['route_revision']),
        );
    }
}
