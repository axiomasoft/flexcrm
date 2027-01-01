<?php

declare(strict_types=1);

namespace App\Tenancy;

use Flex\Kernel\Identifiers\UuidV7;
use Flex\Runtime\Tenancy\RecoveryGenerationFence;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Config\Repository;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Data\ResourceDescriptor;

/** Reads the trusted central projection before a tenant frame is entered. */
final readonly class OrgScopeRouteResolver implements ContextResolver
{
    public function __construct(private CacheManager $cache, private Repository $config) {}

    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        $identity = $selection->identity;
        $expected = $selection->expectedBinding;
        if ($selection->mode !== IsolationMode::Tenant || $expected === null
            || $identity === null || !UuidV7::isValid($identity->id)) {
            throw new ContextDenied();
        }
        // The publisher must replace this record atomically and expire it with the signed route.
        $record = $this->cache->store('central')->get('tenant-route:v1:'.$identity->id);
        if (($record['state'] ?? null) === 'fenced') {
            RecoveryGenerationFence::reject();
        }
        if (!is_array($record) || ($record['state'] ?? null) !== 'active' || !is_array($signed = $record['signed_route'] ?? null)) {
            throw new ContextUnavailable();
        }
        if (($record['resource_ref'] ?? null) !== $expected->resourceRef || ($record['incarnation'] ?? null) !== $expected->incarnation) {
            throw new StaleIncarnation();
        }
        if (($record['route_revision'] ?? null) !== $expected->routeRevision) {
            throw new StaleRoute();
        }
        $login = $this->config->get('database.connections.pgsql.username');
        $channel = match ($login) {
            'crm_core_runtime' => 'tenant_http',
            'crm_core_worker' => 'tenant_queue',
            default => throw new ContextDenied(),
        };
        if (($purpose->id === 'tenant:http' && $channel !== 'tenant_http')
            || ($purpose->id === 'tenant:queue' && $channel !== 'tenant_queue')) {
            throw new ContextDenied();
        }
        $credentials = $this->config->get('database.connections.'.$channel);
        $route = [
            'driver' => 'pgsql',
            'host' => $signed['host'] ?? null,
            'port' => $signed['port'] ?? null,
            'database' => $signed['database'] ?? null,
            'username' => $login,
            'password' => $credentials['password'] ?? null,
            'sslmode' => $credentials['sslmode'] ?? 'verify-full',
            'options' => $credentials['options'] ?? null,
        ];
        $resource = new ResourceDescriptor(
            $route, $identity->id.':', '/tenant/'.$identity->id, '/tenant/'.$identity->id, '/tenant/'.$identity->id,
            ['signed_route' => $signed, 'recovery_generation' => $record['recovery_generation'] ?? null],
        );
        $isolation = new IsolationContext($selection->mode, $identity, $selection->expectedProfile, $expected, $selection->extensions);

        return new ResolvedIsolation(ContextState::active($isolation), new FacetBindings([
            'tenant:database' => $resource,
            'tenant:binding-verification' => $resource,
        ]));
    }
}
