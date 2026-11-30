<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure;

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
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingManifestDefaultsPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCachePort;
use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCipherPort;
use FlexCrm\Modules\OrgStructure\Application\Ports\UuidGeneratorPort;
use FlexCrm\Modules\OrgStructure\Contracts\CompanyTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Contracts\DepartmentTreeServiceInterface;
use FlexCrm\Modules\OrgStructure\Contracts\OrgSettingsCascadeInterface;
use FlexCrm\Modules\OrgStructure\Infrastructure\Cache\TenantRedisSettingsCache;
use FlexCrm\Modules\OrgStructure\Infrastructure\Consumers\OrgUserSyncConsumer;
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
use Illuminate\Database\DatabaseManager;

final class OrgStructureBindings
{
    public static function register(Application $app): void
    {
        $app->singleton(PgConnectionResolver::class, static fn (Application $c): PgConnectionResolver => new PgConnectionResolver(
            static fn () => $c->make(DatabaseManager::class)->connection(
                $c->make('config')->has('database.connections.tenant') ? 'tenant' : null,
            ),
        ));
        $app->singleton(OrgTransactionPort::class, PgOrgTransactionManager::class);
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
        $app->singleton(OrgUserSyncService::class);
        $app->singleton(OrgUserSyncConsumer::class);
    }
}
