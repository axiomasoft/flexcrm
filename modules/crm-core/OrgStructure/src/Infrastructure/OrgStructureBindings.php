<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure;

use App\Tenancy\FlexCrmTenantSqlTransaction;
use App\Tenancy\OrgScopeFacility;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\OrgStructure\Application\CompanyTreeService;
use FlexCrm\Modules\OrgStructure\Application\DepartmentTreeService;
use FlexCrm\Modules\OrgStructure\Application\OrgSettingsCascadeService;
use FlexCrm\Modules\OrgStructure\Application\OrgUserSyncService;
use FlexCrm\Modules\OrgStructure\Application\Ports\CompanyRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentMemberRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\DepartmentRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgOutboxPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgSettingsRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\OrgUserRepositoryPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\ProfileLookupPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingManifestDefaultsPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCachePort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCipherPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\CompanyTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Contracts\DepartmentTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Contracts\OrgSettingsCascadeInterface;
use FlexCrm\Modules\OrgStructure\Infrastructure\Cache\TenantRedisSettingsCache;
use FlexCrm\Modules\OrgStructure\Infrastructure\Consumers\OrgUserSyncConsumer;
use FlexCrm\Modules\OrgStructure\Infrastructure\Identity\ControlPlaneProfileLookup;
use FlexCrm\Modules\OrgStructure\Infrastructure\Identity\MountedProfileWireKeys;
use FlexCrm\Modules\OrgStructure\Infrastructure\Outbox\OutboxOrgEventPublisher;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgCompanyRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgDepartmentMemberRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgDepartmentRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgOrgSettingsRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgOrgTransactionManager;
use FlexCrm\Modules\OrgStructure\Infrastructure\Persistence\PgOrgUserRepository;
use FlexCrm\Modules\OrgStructure\Infrastructure\Security\SodiumSettingsCipher;
use FlexCrm\Modules\OrgStructure\Infrastructure\Settings\ConfigSettingManifestDefaults;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Internal\Database\GuardedConnection;

final class OrgStructureBindings
{
    public static function register(Application $app): void
    {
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
        $app->singleton(OrgTransactionPort::class, static fn (Application $c): PgOrgTransactionManager => new PgOrgTransactionManager(
            $c->make(PgConnectionResolver::class),
            $c->make(FlexCrmTenantSqlTransaction::class)->run(...),
            $c->make(TenantSqlGuard::class),
        ));
        $app->singleton(CompanyRepositoryPort::class, PgCompanyRepository::class);
        $app->singleton(DepartmentRepositoryPort::class, PgDepartmentRepository::class);
        $app->singleton(DepartmentMemberRepositoryPort::class, PgDepartmentMemberRepository::class);
        $app->singleton(OrgSettingsRepositoryPort::class, PgOrgSettingsRepository::class);
        $app->singleton(OrgUserRepositoryPort::class, PgOrgUserRepository::class);
        $app->singleton(OrgOutboxPort::class, OutboxOrgEventPublisher::class);
        $app->singleton(UuidGeneratorPort::class, UuidV7Generator::class);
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
            $headers = new WireHeaderConfig('FlexCrm', 'control-plane', ['crm-core', 'control-plane'], signatureSuffix: 'Context-Sig');
            $files = new FileSecrets((string) $config->get('org_structure.wire_key_directory', '/run/secrets/crm-core/wire'));
            $transport = new CurlWireTransport(
                ['control-plane' => (string) $config->get('org_structure.control_plane_wire_origin', getenv('FLEXCRM_CONTROL_PLANE_WIRE_ORIGIN') ?: '')],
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
    }
}
