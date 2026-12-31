<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure;

use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryWriter;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgOrgDirectoryRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgOrgDirectoryWriter;
use App\Tenancy\FlexCrmTenantSqlTransaction;
use App\Tenancy\OrgScopeFacility;
use FlexCMS\Runtime\Tenancy\ActiveScopeFrame;
use FlexCMS\Kernel\Database\ScopedDatabasePort;
use FlexCMS\Kernel\Database\TenantBindingMismatchException;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Kernel\Scope\TenantBindingExpectation;
use FlexCMS\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexCMS\Runtime\FileSecrets;
use FlexCMS\Runtime\TenantSqlGuard;
use FlexCMS\Wire\Client\CurlWireTransport;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Signing\{NonceReplayStoreInterface, RedisNonceReplayStore, WireContext};
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\WireProtocol;
use FlexCrm\Modules\Organization\Application\CompanyTreeService;
use FlexCrm\Modules\Organization\Application\DepartmentTreeService;
use FlexCrm\Modules\Organization\Application\OrgSettingsCascadeService;
use FlexCrm\Modules\Organization\Application\OrgUserSyncService;
use FlexCrm\Modules\Organization\Application\Ports\ControlPlaneSessionClient;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStore;
use FlexCrm\Modules\Organization\Application\Ports\CustodyIntentStore;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGateway;
use FlexCrm\Modules\Organization\Application\Ports\OrgCache;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\OverQuotaFreezeRepository;
use FlexCrm\Modules\Organization\Application\Ports\SearchExtensionRegistry;
use FlexCrm\Modules\Organization\Application\Ports\CompanyRepository;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentMemberRepository;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutbox;
use FlexCrm\Modules\Organization\Application\Ports\OrgSettingsRepository;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransaction;
use FlexCrm\Modules\Organization\Application\Ports\OrgUserRepository;
use FlexCrm\Modules\Organization\Application\Ports\ProfileLookup;
use FlexCrm\Modules\Organization\Application\Ports\SettingManifestDefaults;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCache;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCipher;
use FlexCrm\Modules\Organization\Contracts\CompanyTreeService as CompanyTreeServiceApi;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifier;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;
use FlexCrm\Modules\Organization\Contracts\VerticalSlotReader;
use FlexCrm\Modules\Organization\Contracts\DepartmentTreeService as DepartmentTreeServiceApi;
use FlexCrm\Modules\Organization\Contracts\SettingsCascade;
use FlexCrm\Modules\Organization\Contracts\Search\SearchReadProjector;
use FlexCrm\Modules\Organization\Infrastructure\Wire\CentralSessionClient;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgCustodyRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\TenantCacheRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgInvitationRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgOrgMemberRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgQuotaFreezeRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgSearchRegistry;
use FlexCrm\Modules\Organization\Infrastructure\Cache\TenantRedisSettingsCache;
use FlexCrm\Modules\Organization\Infrastructure\Consumers\OrgUserSyncConsumer;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\Ed25519SnapshotVerifier;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\TenantEntitlementCacheRepository;
use FlexCrm\Modules\Organization\Infrastructure\Entitlements\ThreeTierEntitlementResolver;
use FlexCrm\Modules\Organization\Infrastructure\Identity\ControlPlaneProfileLookup;
use FlexCrm\Modules\Organization\Infrastructure\Identity\MountedProfileWireKeys;
use FlexCrm\Modules\Organization\Infrastructure\Outbox\OutboxOrgEventPublisher;
use FlexCMS\Panels\Registries\AppPlacementRegistry;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexCrm\Modules\Organization\Infrastructure\Panels\CrossCellShellSnapshotLoader;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgCompanyRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgDepartmentMemberRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgDepartmentRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgOrgSettingsRepository;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgOrgUserRepository;
use FlexCrm\Modules\Organization\Infrastructure\Search\NullSearchReadProjector;
use FlexCrm\Modules\Organization\Infrastructure\Search\OrgSearchProvider;
use FlexCrm\Modules\Organization\Infrastructure\Security\SodiumSettingsCipher;
use FlexCrm\Modules\Organization\Infrastructure\Settings\ConfigSettingManifestDefaults;
use FlexCrm\Modules\Organization\Infrastructure\Wire\ControlPlaneIdentityWireClient;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\ControlPlaneClaims;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgLocalPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgMutationPolicy;
use FlexCrm\Modules\Organization\Presentation\Http\Support\OpaqueCursorCodec;
use FlexCrm\Modules\Organization\Presentation\Wire\OrgInternalWireController;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tenant\Data\Context\Selection;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Internal\Database\GuardedConnection;

final class OrgStructureBindings
{
    public static function register(Application $app): void
    {
        $config = $app->make('config');
        $config->set('cache.limiter', $config->get('cache.limiter') ?? 'central');
        $app->singleton(PgConnectionResolver::class, static fn (Application $c): PgConnectionResolver => new PgConnectionResolver(
            static function () use ($c): Connection {
                if (!$c->bound(OrgScopeFacility::ACTIVE)
                    || $c->make('config')->get('database.connections.tenant.driver') !== 'tenant-guarded-pgsql') {
                    throw new ContextDenied();
                }
                $connection = $c->make(DatabaseManager::class)->connection('tenant');
                if (!$connection instanceof GuardedConnection) {
                    throw new ContextDenied();
                }

                return $connection;
            },
            $c->make(TenantSqlGuard::class),
        ));
        $app->singleton(PgOrgTransactionManager::class, static fn (Application $c): PgOrgTransactionManager => new PgOrgTransactionManager(
            $c->make(PgConnectionResolver::class),
            $c->make(FlexCrmTenantSqlTransaction::class)->run(...),
            $c->make(TenantSqlGuard::class),
        ));
        $app->alias(PgOrgTransactionManager::class, OrgTransaction::class);
        $app->alias(PgOrgTransactionManager::class, ScopedDatabasePort::class);
        $app->singleton(CompanyRepository::class, PgCompanyRepository::class);
        $app->singleton(DepartmentRepository::class, PgDepartmentRepository::class);
        $app->singleton(DepartmentMemberRepository::class, PgDepartmentMemberRepository::class);
        $app->singleton(OrgSettingsRepository::class, PgOrgSettingsRepository::class);
        $app->singleton(OrgUserRepository::class, PgOrgUserRepository::class);
        $app->singleton(OrgDirectoryRepository::class, PgOrgDirectoryRepository::class);
        $app->singleton(OrgDirectoryWriter::class, PgOrgDirectoryWriter::class);
        $app->singleton(OrgOutbox::class, OutboxOrgEventPublisher::class);
        $app->singleton(UuidGenerator::class, UuidV7Generator::class);
        $app->singleton(SettingsCipher::class, static function (Application $c): SodiumSettingsCipher {
            $cfg = $c->make('config');
            $keys = (array) $cfg->get('org_structure.settings_keys', []);
            $active = (string) $cfg->get('org_structure.active_key_id', 'app');
            if ($keys === [] && is_string($appKey = $cfg->get('app.key')) && $appKey !== '') {
                $keys = [$active => $appKey];
            }

            return new SodiumSettingsCipher($keys, $active);
        });
        $app->singleton(SettingsCache::class, static fn (Application $c): TenantRedisSettingsCache => new TenantRedisSettingsCache(
            $c->make(CacheFactory::class)->store('tenant'),
        ));
        $app->singleton(SettingManifestDefaults::class, static fn (Application $c): ConfigSettingManifestDefaults => new ConfigSettingManifestDefaults(
            (array) $c->make('config')->get('org_structure.setting_defaults', []),
        ));
        $app->singleton(CompanyTreeServiceApi::class, CompanyTreeService::class);
        $app->singleton(DepartmentTreeServiceApi::class, DepartmentTreeService::class);
        $app->singleton(SettingsCascade::class, OrgSettingsCascadeService::class);
        $app->singleton(ProfileLookup::class, static fn (Application $c): ControlPlaneProfileLookup => new ControlPlaneProfileLookup(
            $c->make(OrgTransaction::class),
            $c->make(PgConnectionResolver::class),
            $c->make(UuidGenerator::class),
            $c->make(WireClient::class),
            $c->make(WireProtocol::class)->headers,
        ));
        $app->singleton(OrgUserSyncService::class);
        $app->singleton(OrgUserSyncConsumer::class);
        $app->singleton(CrossCellShellSnapshotLoader::class, static fn (Application $c): CrossCellShellSnapshotLoader => new CrossCellShellSnapshotLoader(
            dirname($c->basePath(), 2).'/'.CrossCellShellSnapshotLoader::DEFAULT_RELATIVE_PATH,
        ));
        $app->singleton(AppPlacementRegistry::class, static fn (Application $c): AppPlacementRegistry =>
            $c->make(CrossCellShellSnapshotLoader::class)->load()['placements']);
        $app->singleton(NavigationRegistry::class, static fn (Application $c): NavigationRegistry =>
            $c->make(CrossCellShellSnapshotLoader::class)->load()['navigation']);
        $app->bindIf(OrgMutationPolicy::class, OrgLocalPolicy::class);
        $app->bindIf(SearchReadProjector::class, NullSearchReadProjector::class);
        $app->register(PluginsServiceProvider::class);
        OrgSearchProvider::registerPlugin($app);
        self::registerWireAndEntitlements($app);
    }

    private static function registerWireAndEntitlements(Application $app): void
    {
        $app->bindIf('crm.tenancy.http_admission', static fn () =>
            static fn (Request $request) => $request->attributes->get(Selection::class));
        $app->extend('crm.tenancy.http_admission', static fn (callable $next, Application $c): callable =>
            static fn (Request $request) => (OrgInternalWireController::acceptsInvitation($request)
                || OrgInternalWireController::acceptsRecipient($request))
                ? $c->make(OrgInternalWireController::class)->admit($request)
                : $next($request));
        $app->singleton(WireProtocol::class, static fn (Application $c): WireProtocol => new WireProtocol(
            new WireHeaderConfig(
                'FlexCrm', 'crm', $c['config']->array('wire.cells'), $c['config']->string('wire.control_plane_cell'),
                signatureSuffix: 'Context-Sig', scopeIdClaim: 'company_id', scopeModeClaim: 'company_mode',
            ),
            new MountedProfileWireKeys(new FileSecrets($c['config']->string('org_structure.wire_key_directory', '/run/secrets/crm/wire'))),
            nonceStore: new readonly class($c->make(RedisFactory::class)) implements NonceReplayStoreInterface {
                public function __construct(private RedisFactory $redis) {}

                public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
                {
                    $client = $this->redis->connection('central')->client();
                    if (!$client instanceof \Redis) {
                        throw new \RuntimeException('The CRM Wire nonce store requires phpredis.');
                    }

                    return (new RedisNonceReplayStore($client))->claimOnce($namespace, $nonce, $ttlMs);
                }
            },
        ));
        $app->singleton(WireClient::class, static function (Application $c): WireClient {
            $transport = new CurlWireTransport([
                'central' => (string) config('org_structure.control_plane_wire_origin', getenv('FLEXCRM_CONTROL_PLANE_WIRE_ORIGIN') ?: ''),
                'files' => (string) config('verticals.files_wire_origin', ''),
            ], curl_init(...), curl_exec(...));

            return new WireClient($c->make(WireProtocol::class), $transport, $c->make(DatabaseManager::class)->getConnections(...));
        });
        $app->singleton(ControlPlaneIdentityWireClient::class, static fn (Application $c): ControlPlaneIdentityWireClient =>
            new ControlPlaneIdentityWireClient($c->make(WireClient::class), $c->make(WireProtocol::class)->headers));
        $app->bindIf(RemoteCustodyTransportInterface::class, ControlPlaneIdentityWireClient::class);
        $app->singleton(PgCustodyRepository::class);
        $app->alias(PgCustodyRepository::class, CustodyEffectStore::class);
        $app->alias(PgCustodyRepository::class, CustodyIntentStore::class);
        $app->bind(ControlPlaneSessionClient::class, CentralSessionClient::class);
        $app->bind(IdentityWireGateway::class, ControlPlaneIdentityWireClient::class);
        $app->bind(OrgCache::class, TenantCacheRepository::class);
        $app->bind(OrgInvitationRepository::class, PgInvitationRepository::class);
        $app->bind(OrgMemberRepository::class, PgOrgMemberRepository::class);
        $app->bind(OverQuotaFreezeRepository::class, PgQuotaFreezeRepository::class);
        $app->bind(SearchExtensionRegistry::class, PgSearchRegistry::class);
        $app->scoped(Ed25519SnapshotVerifier::class);
        $app->alias(Ed25519SnapshotVerifier::class, SignedSnapshotVerifier::class);
        $app->when(Ed25519SnapshotVerifier::class)->needs(FileSecrets::class)->give(static fn (): FileSecrets =>
            new FileSecrets((string) config('org_structure.entitlement_public_keys', '/run/secrets/crm/tariffler-ed25519')));
        $app->singleton(TenantEntitlementCacheRepository::class, static fn (Application $c): TenantEntitlementCacheRepository =>
            new TenantEntitlementCacheRepository(static function (string $accountId) use ($c): array {
                $frame = $c->bound(OrgScopeFacility::ACTIVE) ? $c->make(OrgScopeFacility::ACTIVE) : null;
                if (!$frame instanceof ActiveScopeFrame || $frame->isolation->identity->id !== $accountId
                    || ($binding = $frame->isolation->binding) === null) {
                    throw new TenantBindingMismatchException('No active entitlement cache binding.');
                }
                $scope = new ScopeContext(
                    'flexcrm', $accountId, $binding->incarnation, null, ScopeMode::System, [], null, null,
                    SchemaSearchPath::from(['org', 'pg_temp']), scopeGucNoun: 'company',
                    binding: new TenantBindingExpectation($binding->resourceRef, $binding->incarnation, $frame->recoveryGeneration),
                );

                return [$c->make(DatabaseManager::class)->connection('tenant'), $scope, $frame->resource->route['database']];
            }));
        $app->bind(ThreeTierEntitlementResolver::class, static fn (Application $c): ThreeTierEntitlementResolver => new ThreeTierEntitlementResolver(
            static fn () => $c->make('redis')->connection('central'),
            $c->make(WireClient::class),
            static fn (): WireContext => WireContext::fromClaims(
                $c->make(ControlPlaneClaims::class)->capture($c->make('request')),
                $c->make(WireProtocol::class)->headers,
                accountLevel: true,
            ),
            $c->make(TenantEntitlementCacheRepository::class),
            $c->make(Ed25519SnapshotVerifier::class),
        ));
        $app->bindIf(TariffGatePort::class, ThreeTierEntitlementResolver::class);
        $app->bindIf(VerticalSlotReader::class, ThreeTierEntitlementResolver::class);
        $app->singleton(OpaqueCursorCodec::class, static function (): OpaqueCursorCodec {
            $key = (string) config('app.key', '');

            return new OpaqueCursorCodec(str_starts_with($key, 'base64:') ? (base64_decode(substr($key, 7), true) ?: '') : $key);
        });
    }
}
