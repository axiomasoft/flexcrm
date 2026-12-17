<?php

declare(strict_types=1);

namespace FlexCrm\Feed;

use Closure;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\Tenancy\{ActiveScopeFrame, CellTenantBinding, ScopeFacility, TenantBindingAdapter};
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Modules\Feed\Infrastructure\SocKit\{FeedPanelProvider, SocKitActor, SocKitGate};
use Illuminate\Foundation\Application;
use PDO;
use Tenant\Contracts\Runtime\{Facility, FrameState, ParticipantFactory, PhaseContext, RestoreContext, TenantRuntime};
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\{IsolationContext, Purpose, Selection};
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Data\ResourceDescriptor;

final readonly class FeedPublicationScopeFacility implements Facility
{
    public const string ACTIVE = 'feed.sockit.active';
    public const string RUNTIME = 'feed.sockit.runtime';

    private ScopeFacility $facility;

    public function __construct(private Application $app, private ConnectionHygiene $hygiene)
    {
        $this->facility = new ScopeFacility($app, $hygiene, self::ACTIVE, static function (IsolationContext $scope): void {
            if ($scope->identity->namespace !== 'account' || $scope->extensions !== []) {
                throw new ContextDenied();
            }
        });
    }

    public static function declaration(Application $app): ParticipantDeclaration
    {
        return new ParticipantDeclaration('flexcrm:feed-scope', 1, ParticipantStage::Product, [], [], [], [], [], null,
            new class($app) implements ParticipantFactory {
                public function __construct(private readonly Application $app) {}

                public function create(): Facility
                {
                    return $this->app->make(FeedPublicationScopeFacility::class);
                }
            });
    }

    public function database(Selection $selection, Purpose $purpose, CellTenantBinding $binding): ResourceDescriptor
    {
        $db = $this->app['db']->connection('pgsql');
        $login = match ($purpose->id) {
            'tenant:http' => 'feed_runtime',
            'tenant:queue' => 'feed_worker',
            default => throw new ContextDenied(),
        };
        if ($db->getConfig('username') !== $login || $db->transactionLevel() !== 0 || $db->getRawReadPdo() !== null) {
            throw new ContextDenied();
        }
        $record = $this->app['cache']->store('central')->get('tenant-route:v1:'.$binding->accountId);
        if (($record['state'] ?? null) !== 'active' || !is_array($signed = $record['signed_route'] ?? null)
            || ($record['resource_ref'] ?? null) !== $binding->resourceRef
            || ($record['incarnation'] ?? null) !== $binding->incarnation
            || ($record['route_revision'] ?? null) !== $binding->recoveryGeneration
            || ($record['recovery_generation'] ?? null) !== $binding->recoveryGeneration
            || !is_int($signed['expires_at'] ?? null)) {
            throw new ContextDenied();
        }

        $route = array_intersect_key($db->getConfig(), array_flip(['driver', 'host', 'port', 'database', 'username',
            'password', 'sslmode', 'sslcert', 'sslkey', 'sslrootcert', 'options']));
        $route['options'] += [PDO::ATTR_PERSISTENT => false, PDO::ATTR_EMULATE_PREPARES => false];
        $options = ['signed_route' => $signed, 'recovery_generation' => $binding->recoveryGeneration];
        $adapter = new TenantBindingAdapter($this->app['config']->get('database.tenant_route_keys', []));
        $adapter->verifyConnection(new BindingVerificationInput($selection->expectedBinding,
            $adapter->fromRoute($route, $options)), $db->getPdo());

        $root = '/tenant/'.$binding->accountId;

        return new ResourceDescriptor($route, $binding->accountId.':', $root, $root, $root, $options);
    }

    /** @param array<string, mixed> $grant Signed authorization from the owner of the active role. */
    public function run(FeedAccess $access, Purpose $purpose, array $grant, Closure $work): mixed
    {
        $this->hygiene->assertIdle();
        $this->app->make(SocKitGate::class)->requireOwnerRunner();
        $scope = $access->scope;
        $binding = FeedHttpTenantResolver::deployedBinding($this->app);
        if ($this->app->bound(self::ACTIVE) || $this->app->bound(SocKitActor::READER) || $binding === null
            || $binding->accountId !== $scope->accountId || $binding->resourceRef !== $scope->binding?->resourceRef
            || $binding->incarnation !== $scope->incarnation || $binding->recoveryGeneration !== $scope->binding?->recoveryGeneration
            || $scope->extensionGucs !== [] || $scope->scopeId === null
            || !in_array($scope->scopeMode, [ScopeMode::Scoped, ScopeMode::HoldingAll], true)
            || ($scope->scopeMode === ScopeMode::Scoped && $scope->visibleScopeIds !== [$scope->scopeId])) {
            throw new ContextDenied();
        }
        $reader = new FeedAccess($scope, []);
        $this->verifyGrant($reader, $purpose, $grant);
        $selection = $binding->toSelection();
        /** @var TenantRuntime $runtime */
        $runtime = $this->app->make(self::RUNTIME);

        return $runtime->run($selection, $purpose, function () use ($work, $reader, $binding, $purpose, $grant, $selection) {
            $frame = $this->app->make(self::ACTIVE);
            if (!$frame instanceof ActiveScopeFrame || $frame->isolation->identity->id !== $reader->accountId()) {
                throw new ContextDenied();
            }
            $db = $this->app['db']->connection('pgsql');
            $pdo = $db->getRawPdo();
            $read = function (bool $refresh = false) use ($frame, $db, $pdo, $reader, $binding, $purpose, $grant, $selection): ?array {
                if (!$this->app->bound(self::ACTIVE) || $this->app->make(self::ACTIVE) !== $frame
                    || $this->app['db']->connection('pgsql') !== $db || $db->getRawPdo() !== $pdo
                    || $db->transactionLevel() !== 0 || !$pdo instanceof PDO || $pdo->inTransaction()
                    || $db->getConfig('username') !== $frame->resource->route['username']
                    || time() >= min($grant['expires_at'], $frame->resource->options['signed_route']['expires_at'])) {
                    return null;
                }
                if ($refresh) {
                    if (FeedHttpTenantResolver::deployedBinding($this->app) != $binding
                        || $this->database($selection, $purpose, $binding) != $frame->resource) {
                        throw new ContextDenied();
                    }
                    $this->verifyGrant($reader, $purpose, $grant);
                }

                return [$reader, $grant];
            };
            $this->app->instance(SocKitActor::READER, $read);
            try {
                $result = $work();
                if ($read(true) === null) {
                    throw new ContextDenied();
                }

                return $result;
            } finally {
                $this->app->forgetInstance(SocKitActor::READER);
            }
        });
    }

    /** @param array<string, mixed> $grant */
    private function verifyGrant(FeedAccess $access, Purpose $purpose, array $grant): void
    {
        $scope = $access->scope;
        $signature = $grant['signature'] ?? null;
        unset($grant['signature']);
        if (!is_string($signature) || strlen($signature) !== 88 || count($grant) !== 11) {
            throw new ContextDenied();
        }
        foreach (['session_id', 'assignment_id'] as $name) {
            if (!is_string($grant[$name] ?? null) || !UuidV7::isValid($grant[$name])) {
                throw new ContextDenied();
            }
        }
        foreach (['role_revision', 'session_epoch', 'access_epoch', 'org_scope_epoch', 'hierarchy_epoch', 'policy_epoch'] as $name) {
            if (!is_int($grant[$name] ?? null) || $grant[$name] < 1) {
                throw new ContextDenied();
            }
        }
        $keys = $this->app['config']->get('feed.surface_read_keys', []);
        $kid = $grant['key_id'] ?? null;
        $key = is_string($kid) && is_string($keys[$kid] ?? null) ? base64_decode($keys[$kid], true) : false;
        $proof = base64_decode($signature, true);
        $issued = $grant['issued_at'] ?? null;
        $expires = $grant['expires_at'] ?? null;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $proof === false || strlen($proof) !== SODIUM_CRYPTO_SIGN_BYTES
            || !is_int($issued) || !is_int($expires) || $issued > time() || $expires <= time() || $expires - $issued > 60
            || base64_encode($proof) !== $signature) {
            throw new ContextDenied();
        }
        $claims = $grant + [
            'aud' => 'feed.surface.read', 'action' => 'sockit.surfaces.get', 'purpose' => $purpose->id,
            'panel' => FeedPanelProvider::ID, 'installation' => $scope->accountId, 'host' => 'company:'.$scope->scopeId,
            'account_id' => $scope->accountId, 'incarnation' => $scope->incarnation, 'resource_ref' => $scope->binding->resourceRef,
            'recovery_generation' => $scope->binding->recoveryGeneration, 'company_id' => $scope->scopeId,
            'company_mode' => $scope->scopeMode->value, 'visible_company_ids' => $scope->visibleScopeIds,
            'actor_id' => $scope->actorId, 'active_role_id' => $scope->activeRoleId, 'active_role_slug' => $scope->activeRoleSlug,
            'on_behalf_of' => $purpose->id === 'tenant:queue' ? $scope->actorId : null,
            'member' => true, 'role_active' => true,
        ];
        if (!sodium_crypto_sign_verify_detached($proof, (new JcsCanonicalizer())->canonicalizeValue($claims, zeroFloat: true), $key)) {
            throw new ContextDenied();
        }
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
