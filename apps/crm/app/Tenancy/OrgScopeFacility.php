<?php

declare(strict_types=1);

namespace App\Tenancy;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Tenancy\RecoveryGenerationFence;
use FlexChassis\Runtime\Tenancy\ScopeFacility;
use Illuminate\Cache\CacheManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Enums\IsolationMode;
use Tenant\Enums\ParticipantStage;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Runtime\FrameLeak;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Laravel\Data\ResourceDescriptor;

/**
 * Thin FlexCRM tenancy adapter delegating frame lifecycle to stateless FlexChassis\Runtime\Tenancy\ScopeFacility.
 */
final readonly class OrgScopeFacility implements Facility
{
    public const string ACTIVE = 'crm.tenancy.org_scope';

    private ScopeFacility $facility;

    public function __construct(Container $app, ConnectionHygiene $hygiene)
    {
        $this->facility = new ScopeFacility(
            app: $app,
            hygiene: $hygiene,
            activeBindingKey: self::ACTIVE,
            validateIsolation: static function (IsolationContext $isolation): void {
                OrgScopeExtensionDecoder::requiredScope($isolation);
            },
        );
    }

    public static function contextResolver(Container $app): ContextResolver
    {
        return new OrgScopeRouteResolver($app->make(CacheManager::class), $app->make(Repository::class));
    }

    public static function declaration(Container $app): ParticipantDeclaration
    {
        return new ParticipantDeclaration('flexcrm:org-scope', 1, ParticipantStage::Product, [], [], [], [], [], null,
            new class($app) implements ParticipantFactory {
                public function __construct(private readonly Container $app) {}

                public function create(): Facility
                {
                    return $this->app->make(OrgScopeFacility::class);
                }
            });
    }

    public static function decorate(TenantRuntime $runtime): TenantRuntime
    {
        return new OrgScopeRuntime($runtime);
    }

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        $this->facility->prepare($context, $state);
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $this->facility->activate($context, $state);
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        $this->facility->restore($context, $state);
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        $this->facility->verify($context, $state);
    }
}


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


/** Exposes unrecoverable frame cleanup failures as runtime poison. */
final readonly class OrgScopeRuntime implements TenantRuntime
{
    public function __construct(private TenantRuntime $runtime) {}

    public function current(): ContextState
    {
        return $this->runtime->current();
    }

    public function enter(Selection $selection, Purpose $purpose): FrameToken
    {
        try {
            return $this->runtime->enter($selection, $purpose);
        } catch (ContextRestoreFailed | FrameLeak $failure) {
            throw new RuntimePoisoned([$failure]);
        }
    }

    public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
    {
        try {
            return $this->runtime->run($selection, $purpose, $callback);
        } catch (ContextRestoreFailed | FrameLeak $failure) {
            // The callback may itself have thrown this type. Confirm that this runtime is poisoned.
            $this->runtime->current();
            throw $failure;
        }
    }

    public function restore(FrameToken $token): void
    {
        try {
            $this->runtime->restore($token);
        } catch (ContextRestoreFailed | FrameLeak $failure) {
            throw new RuntimePoisoned([$failure]);
        }
    }
}
