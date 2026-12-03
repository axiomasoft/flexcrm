<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure;

use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryWriterPort;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgOrgDirectoryRepository;
use FlexCrm\Modules\Organization\Infrastructure\Repositories\PgOrgDirectoryWriter;
use App\Tenancy\FlexCrmTenantSqlTransaction;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\Organization\Application\CompanyTreeService;
use FlexCrm\Modules\Organization\Application\DepartmentTreeService;
use FlexCrm\Modules\Organization\Application\OrgSettingsCascadeService;
use FlexCrm\Modules\Organization\Application\OrgUserSyncService;
use FlexCrm\Modules\Organization\Application\Ports\ControlPlaneSessionClientPort;
use FlexCrm\Modules\Organization\Application\Ports\CustodyEffectStorePort;
use FlexCrm\Modules\Organization\Application\Ports\CustodyIntentPort;
use FlexCrm\Modules\Organization\Application\Ports\IdentityWireGatewayPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgCachePort;
use FlexCrm\Modules\Organization\Application\Ports\OrgInvitationRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgMemberRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OverQuotaFreezeRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\SearchExtensionRegistryPort;
use FlexCrm\Modules\Organization\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgSettingsRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgUserRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\ProfileLookupPort;
use FlexCrm\Modules\Organization\Application\Ports\SettingManifestDefaultsPort;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCachePort;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCipherPort;
use FlexCrm\Modules\Organization\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\Organization\Contracts\CompanyTreeServiceInterface;
use FlexCrm\Modules\Organization\Contracts\SignedSnapshotVerifierInterface;
use FlexCrm\Modules\Organization\Contracts\UuidGeneratorInterface;
use FlexCrm\Modules\Organization\Contracts\DepartmentTreeServiceInterface;
use FlexCrm\Modules\Organization\Contracts\OrgSettingsCascadeInterface;
use FlexCrm\Modules\Organization\Contracts\Search\SearchReadProjectorPort;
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
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Packman\Plugins\Laravel\PluginsServiceProvider;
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
        $app->alias(PgOrgTransactionManager::class, OrgTransactionPort::class);
        $app->alias(PgOrgTransactionManager::class, ScopedDatabasePort::class);
        $app->singleton(CompanyRepositoryPort::class, PgCompanyRepository::class);
        $app->singleton(DepartmentRepositoryPort::class, PgDepartmentRepository::class);
        $app->singleton(DepartmentMemberRepositoryPort::class, PgDepartmentMemberRepository::class);
        $app->singleton(OrgSettingsRepositoryPort::class, PgOrgSettingsRepository::class);
        $app->singleton(OrgUserRepositoryPort::class, PgOrgUserRepository::class);
        $app->singleton(OrgDirectoryRepositoryPort::class, PgOrgDirectoryRepository::class);
        $app->singleton(OrgDirectoryWriterPort::class, PgOrgDirectoryWriter::class);
        $app->singleton(OrgOutboxPort::class, OutboxOrgEventPublisher::class);
        $app->singleton(UuidGeneratorPort::class, UuidV7Generator::class);
        $app->alias(UuidGeneratorPort::class, UuidGeneratorInterface::class);
        $app->singleton(SettingsCipherPort::class, static function (Application $c): SodiumSettingsCipher {
            $cfg = $c->make('config');
            $keys = (array) $cfg->get('org_structure.settings_keys', []);
            $active = (string) $cfg->get('org_structure.active_key_id', 'app');
            if ($keys === [] && is_string($appKey = $cfg->get('app.key')) && $appKey !== '') {
                $keys = [$active => $appKey];
            }

            return new SodiumSettingsCipher($keys, $active);
        });
        $app->singleton(SettingsCachePort::class, static fn (Application $c): TenantRedisSettingsCache => new TenantRedisSettingsCache(
            $c->make(CacheFactory::class)->store('tenant'),
        ));
        $app->singleton(SettingManifestDefaultsPort::class, static fn (Application $c): ConfigSettingManifestDefaults => new ConfigSettingManifestDefaults(
            (array) $c->make('config')->get('org_structure.setting_defaults', []),
        ));
        $app->singleton(CompanyTreeServiceInterface::class, CompanyTreeService::class);
        $app->singleton(DepartmentTreeServiceInterface::class, DepartmentTreeService::class);
        $app->singleton(OrgSettingsCascadeInterface::class, OrgSettingsCascadeService::class);
        $app->singleton(ProfileLookupPort::class, static function (Application $c): ControlPlaneProfileLookup {
            $config = $c->make('config');
            $db = $c->make(DatabaseManager::class);
            $headers = new WireHeaderConfig('FlexCrm', 'central', ['crm', 'central'], signatureSuffix: 'Context-Sig');
            $files = new FileSecrets((string) $config->get('org_structure.wire_key_directory', '/run/secrets/crm/wire'));
            $transport = new CurlWireTransport(
                ['central' => (string) $config->get('org_structure.control_plane_wire_origin', getenv('FLEXCRM_CONTROL_PLANE_WIRE_ORIGIN') ?: '')],
                curl_init(...),
                curl_exec(...),
            );

            return new ControlPlaneProfileLookup(
                $c->make(OrgTransactionPort::class),
                $c->make(PgConnectionResolver::class),
                $c->make(UuidGeneratorPort::class),
                new WireClient(new WireProtocol($headers, new MountedProfileWireKeys($files)), $transport, $db->getConnections(...)),
                $headers,
            );
        });
        $app->singleton(OrgUserSyncService::class);
        $app->singleton(OrgUserSyncConsumer::class);
        $app->bindIf(OrgMutationPolicy::class, OrgLocalPolicy::class);
        $app->bindIf(SearchReadProjectorPort::class, NullSearchReadProjector::class);
        $app->register(PluginsServiceProvider::class);
        OrgSearchProvider::registerPlugin($app);
        self::registerWireAndEntitlements($app);
    }

    private static function registerWireAndEntitlements(Application $app): void
    {
        $app->singleton(WireProtocol::class, static fn (): WireProtocol => new WireProtocol(
            new WireHeaderConfig('FlexCrm', 'crm', signatureSuffix: 'Context-Sig'),
            new MountedProfileWireKeys(new FileSecrets((string) config('org_structure.wire_key_directory', '/run/secrets/crm/wire'))),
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
        $app->alias(PgCustodyRepository::class, CustodyEffectStorePort::class);
        $app->alias(PgCustodyRepository::class, CustodyIntentPort::class);
        $app->bind(ControlPlaneSessionClientPort::class, CentralSessionClient::class);
        $app->bind(IdentityWireGatewayPort::class, ControlPlaneIdentityWireClient::class);
        $app->bind(OrgCachePort::class, TenantCacheRepository::class);
        $app->bind(OrgInvitationRepositoryPort::class, PgInvitationRepository::class);
        $app->bind(OrgMemberRepositoryPort::class, PgOrgMemberRepository::class);
        $app->bind(OverQuotaFreezeRepositoryPort::class, PgQuotaFreezeRepository::class);
        $app->bind(SearchExtensionRegistryPort::class, PgSearchRegistry::class);
        $app->scoped(Ed25519SnapshotVerifier::class);
        $app->alias(Ed25519SnapshotVerifier::class, SignedSnapshotVerifierInterface::class);
        $app->when(Ed25519SnapshotVerifier::class)->needs(FileSecrets::class)->give(static fn (): FileSecrets =>
            new FileSecrets((string) config('org_structure.entitlement_public_keys', '/run/secrets/crm/tariffler-ed25519')));
        $app->singleton(TenantEntitlementCacheRepository::class, static fn (Application $c): TenantEntitlementCacheRepository =>
            new TenantEntitlementCacheRepository(static function (string $accountId) use ($c): array {
                $frame = $c->bound(OrgScopeFacility::ACTIVE) ? $c->make(OrgScopeFacility::ACTIVE) : null;
                if (!$frame instanceof OrgScopeFacility || $frame->isolation->identity->id !== $accountId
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
        $app->bindIf(TariffGatePort::class, static fn (Application $c): ThreeTierEntitlementResolver => new ThreeTierEntitlementResolver(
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
        $app->bindIf(\FlexCrm\Modules\Organization\Contracts\VerticalSlotReader::class,
            static fn (Application $c) => $c->make(TariffGatePort::class));
        $app->singleton(OpaqueCursorCodec::class, static function (): OpaqueCursorCodec {
            $key = (string) config('app.key', '');

            return new OpaqueCursorCodec(str_starts_with($key, 'base64:') ? (base64_decode(substr($key, 7), true) ?: '') : $key);
        });
    }
}
