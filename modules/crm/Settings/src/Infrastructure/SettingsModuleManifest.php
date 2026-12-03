<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure;

use Closure;
use FlexCrm\Modules\Settings\Application\Actions\ResetSettingOverrideAction;
use FlexCrm\Modules\Settings\Application\Actions\SetSettingOverrideAction;
use FlexCrm\Modules\Settings\Application\Queries\ExplainSettingsCascadeQuery;
use FlexCrm\Modules\Settings\Application\Queries\ListSettingDefinitionsQuery;
use FlexCrm\Modules\Settings\Application\Queries\ResolveEffectiveSettingQuery;
use FlexCrm\Modules\Settings\Application\Services\SettingsWarmupService;
use FlexCrm\Modules\Settings\Domain\Contracts\DepartmentHierarchyReader;
use FlexCrm\Modules\Settings\Domain\Contracts\EffectiveSettingsCache;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingDefinitionCatalog;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingOverrideRepository;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingSecretCipher;
use FlexCrm\Modules\Settings\Domain\Services\JsonSchemaValueValidator;
use FlexCrm\Modules\Settings\Domain\Services\SettingsCascadeResolver;
use FlexCrm\Modules\Settings\Infrastructure\Cache\RedisEffectiveSettingsCache;
use FlexCrm\Modules\Settings\Infrastructure\Crypto\SodiumSettingSecretCipher;
use FlexCrm\Modules\Settings\Infrastructure\Organization\OrganizationDepartmentHierarchyAdapter;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingDefinitionRepository;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingOverrideRepository;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\ModuleManifest;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class SettingsModuleManifest extends ServiceProvider implements ModuleManifest, ModuleSettingsContributor, PermissionCatalogContributor
{
    public const string CONTRIBUTOR_TAG = 'flexcrm.settings.contributors';

    private const string ORG_DEPT_LOOKUP_BINDING = 'flexcrm.org.department_path_lookup';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());
        $this->app->tag([self::class], self::CONTRIBUTOR_TAG);

        $this->app->singleton(DepartmentHierarchyReader::class, static function (Application $c): DepartmentHierarchyReader {
            $lookup = $c->bound(self::ORG_DEPT_LOOKUP_BINDING) ? $c->make(self::ORG_DEPT_LOOKUP_BINDING) : null;

            return new OrganizationDepartmentHierarchyAdapter($lookup instanceof Closure ? $lookup : null);
        });

        $this->app->singleton(SettingDefinitionCatalog::class, static function (Application $c): SettingDefinitionCatalog {
            /** @var iterable<ModuleSettingsContributor> $tagged */
            $tagged = $c->tagged(self::CONTRIBUTOR_TAG);

            return new PgSettingDefinitionRepository(
                contributors: $tagged,
                db: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class)
                    ? $c->make(DatabaseManager::class)->connection('tenant')
                    : null,
            );
        });

        $this->app->singleton(SettingOverrideRepository::class, static fn (Application $c): SettingOverrideRepository => new PgSettingOverrideRepository(
            db: static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant'),
        ));

        $this->app->singleton(SettingSecretCipher::class, static function (Application $c): SettingSecretCipher {
            $cfg = $c->make('config');
            $rawKeys = $cfg->get('settings.secret_keys', []);
            $activeVer = (int) $cfg->get('settings.active_key_version', 1);
            if (! is_array($rawKeys) || $rawKeys === []) {
                $appKey = (string) $cfg->get('app.key', '');
                $fallbackKey = str_starts_with($appKey, 'base64:') ? $appKey : 'base64:'.base64_encode(hash('sha256', $appKey, true));
                $rawKeys = [$activeVer => $fallbackKey];
            }

            /** @var array<int, string> $typedKeys */
            $typedKeys = $rawKeys;

            return new SodiumSettingSecretCipher($typedKeys, $activeVer);
        });

        $this->app->singleton(EffectiveSettingsCache::class, static fn (Application $c): EffectiveSettingsCache => new RedisEffectiveSettingsCache(
            redis: $c->make('redis')->connection('tenant'),
            dbConnectionGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class)
                ? $c->make(DatabaseManager::class)->connection('tenant')
                : null,
        ));

        $this->app->singleton(SettingsCascadeResolver::class);
        $this->app->singleton(JsonSchemaValueValidator::class);
        $this->app->singleton(SettingsWarmupService::class);
        $this->app->singleton(SetSettingOverrideAction::class);
        $this->app->singleton(ResetSettingOverrideAction::class);
        $this->app->singleton(ListSettingDefinitionsQuery::class);
        $this->app->singleton(ResolveEffectiveSettingQuery::class);
        $this->app->singleton(ExplainSettingsCascadeQuery::class);
    }

    public function moduleSlug(): string
    {
        return 'settings';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-settings';
    }

    public function ownedSchemas(): array
    {
        return ['settings'];
    }

    public function operationClasses(): array
    {
        return [
            ListSettingDefinitionsQuery::class,
            ResolveEffectiveSettingQuery::class,
            ExplainSettingsCascadeQuery::class,
            SetSettingOverrideAction::class,
            ResetSettingOverrideAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return self::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [self::class];
    }

    public function settingsContributors(): array
    {
        return [self::class];
    }

    public function placements(): array
    {
        return [];
    }

    public function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'ai.mcp.enabled',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'boolean',
                ],
                defaultValue: true,
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::USER,
                secret: false,
                clientVisible: true,
            ),
            new SettingDefinition(
                key: 'ai.mcp_write.enabled',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'boolean',
                ],
                defaultValue: false,
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::ACTIVE_ROLE,
                secret: false,
                clientVisible: true,
            ),
        ];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'settings.schema.view',
                domain: 'settings',
                title: 'View setting definitions',
                description: 'Allows listing declarative module setting definitions and schemas.',
            ),
            new PermissionDefinition(
                key: 'settings.value.view',
                domain: 'settings',
                title: 'Resolve effective settings',
                description: 'Allows reading effective cascaded setting values with secret redaction.',
            ),
            new PermissionDefinition(
                key: 'settings.value.explain',
                domain: 'settings',
                title: 'Explain settings cascade',
                description: 'Allows inspecting the 7-level settings cascade trace and parent locks.',
            ),
            new PermissionDefinition(
                key: 'settings.value.manage',
                domain: 'settings',
                title: 'Manage setting overrides',
                description: 'Allows creating, locking, and resetting setting overrides.',
                sensitive: true,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }
}
