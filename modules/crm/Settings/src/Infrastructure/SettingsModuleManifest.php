<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Kernel\Scope\TenantBindingExpectation;
use Flex\Runtime\Tenancy\ActiveScopeFrame;
use Flex\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Settings\Application\Actions\ResetSettingOverrideAction;
use FlexCrm\Modules\Settings\Application\Actions\SetSettingOverrideAction;
use FlexCrm\Modules\Settings\Application\Queries\ExplainSettingsCascadeQuery;
use FlexCrm\Modules\Settings\Application\Queries\ListSettingDefinitionsQuery;
use FlexCrm\Modules\Settings\Application\Queries\ListSettingsModulesQuery;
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
use Flex\Panels\Registries\SettingsFormRegistry;
use FlexCrm\Modules\Settings\Infrastructure\Panels\CrmSettingsSchemaRegistrar;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingDefinitionRepository;
use FlexCrm\Modules\Settings\Infrastructure\Persistence\PgSettingOverrideRepository;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\CellModuleManifest;
use FlexCrm\Sdk\Settings\CrmSettingsHierarchy;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;
use Flex\Sdk\Settings\SettingsScopeHierarchy;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Tenant\Laravel\Configuration\TenantOptions;

final class SettingsModuleManifest extends ServiceProvider implements CellModuleManifest, ModuleSettingsContributor, PermissionCatalogContributor
{
    public const string CONTRIBUTOR_TAG = 'flexcrm.settings.contributors';

    private const string ORG_DEPT_LOOKUP_BINDING = 'flexcrm.org.department_path_lookup';

    private const string ACTIVE_ORG_SCOPE_BINDING = 'crm.tenancy.org_scope';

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

        $scopeResolver = static fn (Application $c): Closure => static function () use ($c): ?ScopeContext {
            if ($c->bound(ScopeContext::class)) {
                $bound = $c->make(ScopeContext::class);
                if ($bound instanceof ScopeContext) {
                    return $bound;
                }
            }

            if ($c->bound(TenantSqlGuard::class) && $c->bound(DatabaseManager::class)) {
                $conn = $c->make(DatabaseManager::class)->connection('tenant');
                if ($conn instanceof Connection) {
                    $active = $c->make(TenantSqlGuard::class)->activeContextOrNull($conn);
                    if ($active instanceof ScopeContext) {
                        return $active;
                    }
                }
            }

            if ($c->bound(self::ACTIVE_ORG_SCOPE_BINDING)) {
                $frame = $c->make(self::ACTIVE_ORG_SCOPE_BINDING);
                if ($frame instanceof ActiveScopeFrame) {
                    return self::scopeFromActiveFrame($c, $frame);
                }
            }

            return null;
        };

        $this->app->singleton(SettingDefinitionCatalog::class, static function (Application $c) use ($scopeResolver): SettingDefinitionCatalog {
            /** @var iterable<ModuleSettingsContributor> $tagged */
            $tagged = $c->tagged(self::CONTRIBUTOR_TAG);

            return new PgSettingDefinitionRepository(
                contributors: $tagged,
                db: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class)
                    ? $c->make(DatabaseManager::class)->connection('tenant')
                    : null,
                scopeResolver: $scopeResolver($c),
            );
        });

        $this->app->singleton(SettingOverrideRepository::class, static fn (Application $c): SettingOverrideRepository => new PgSettingOverrideRepository(
            db: static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant'),
            scopeResolver: $scopeResolver($c),
        ));

        $this->app->singleton(SettingSecretCipher::class, static function (Application $c): SettingSecretCipher {
            $cfg = $c->make('config');
            $rawKeys = $cfg->get('settings.secret_keys', []);
            $activeVer = (int) $cfg->get('settings.active_key_version', 1);
            if (! is_array($rawKeys) || $rawKeys === []) {
                $appKey = trim((string) $cfg->get('app.key', ''));
                if ($appKey === '') {
                    throw new RuntimeException('Settings secret encryption requires non-empty settings.secret_keys or app.key configuration.');
                }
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

        $this->app->singleton(CrmSettingsHierarchy::class, static fn (): CrmSettingsHierarchy => new CrmSettingsHierarchy());
        $this->app->alias(CrmSettingsHierarchy::class, SettingsScopeHierarchy::class);
        $this->app->singleton(CrmSettingsSchemaRegistrar::class, static fn (Application $c): CrmSettingsSchemaRegistrar => new CrmSettingsSchemaRegistrar(
            hierarchy: $c->make(SettingsScopeHierarchy::class),
        ));
        // Preserve the host's schema registry and its environment-locked settings.
        $this->app->singletonIf(SettingsFormRegistry::class);
        $this->app->extend(SettingsFormRegistry::class, static function (SettingsFormRegistry $registry, Application $c): SettingsFormRegistry {
            /** @var iterable<ModuleSettingsContributor> $tagged */
            $tagged = $c->tagged(self::CONTRIBUTOR_TAG);

            return $c->make(CrmSettingsSchemaRegistrar::class)->registerContributors($registry, $tagged);
        });
        $this->app->singleton(SettingsCascadeResolver::class);
        $this->app->singleton(JsonSchemaValueValidator::class);
        $this->app->singleton(SettingsWarmupService::class, static fn (Application $c): SettingsWarmupService => new SettingsWarmupService(
            cache: $c->make(EffectiveSettingsCache::class),
            afterCommitScheduler: static function (Closure $work, Closure $defer) use ($c): void {
                $conn = $c->bound(DatabaseManager::class)
                    ? $c->make(DatabaseManager::class)->connection('tenant')
                    : null;

                if (! ($conn instanceof ConnectionInterface) || ! TransactionState::isOpen($conn)) {
                    $work();

                    return;
                }

                if (method_exists($conn, 'afterCommit')) {
                    $probe = new class {
                        public bool $deferredToManager = true;
                    };
                    try {
                        $conn->afterCommit(static function () use ($conn, $work, $probe): void {
                            if (TransactionState::isOpen($conn)) {
                                $probe->deferredToManager = false;

                                return;
                            }
                            $work();
                        });
                        if ($probe->deferredToManager) {
                            return;
                        }
                    } catch (RuntimeException) {
                        // Connection lacks a TransactionsManager; fall back to deferred queue.
                    }
                }

                $defer($work);
            },
        ));
        $this->app->singleton(SetSettingOverrideAction::class);
        $this->app->singleton(ResetSettingOverrideAction::class);
        $this->app->singleton(ListSettingsModulesQuery::class);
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
            ListSettingsModulesQuery::class,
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
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'settings.value.view',
                domain: 'settings',
                title: 'Resolve effective settings',
                description: 'Allows reading effective cascaded setting values with secret redaction.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'settings.value.explain',
                domain: 'settings',
                title: 'Explain settings cascade',
                description: 'Allows inspecting the 7-level settings cascade trace and parent locks.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'settings.value.manage',
                domain: 'settings',
                title: 'Manage setting overrides',
                description: 'Allows creating, locking, and resetting setting overrides.',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    private static function scopeFromActiveFrame(Application $c, ActiveScopeFrame $frame): ?ScopeContext
    {
        $isolation = $frame->isolation;
        $binding = $isolation->binding;
        $accountId = $isolation->identity->id;
        if ($accountId === '' || $binding === null) {
            return null;
        }

        $orgRefs = null;
        foreach ($isolation->extensions as $ext) {
            if ($ext->type === 'flexcrm:org_scope' && $ext->version === 1 && $ext->required) {
                $orgRefs = $ext->refs;
                break;
            }
        }
        if (! is_array($orgRefs)) {
            return null;
        }

        $companyId = $orgRefs['companyId'] ?? null;
        $companyMode = $orgRefs['companyMode'] ?? null;
        $actorId = $orgRefs['actorId'] ?? null;
        $activeRoleId = $orgRefs['activeRoleId'] ?? null;
        $activeRoleSlug = $orgRefs['activeRoleSlug'] ?? null;
        if (
            ! is_string($companyId) || $companyId === ''
            || ! is_string($companyMode) || $companyMode === ''
            || ! is_string($actorId) || $actorId === ''
            || ! is_string($activeRoleId) || $activeRoleId === ''
            || ! is_string($activeRoleSlug) || $activeRoleSlug === ''
        ) {
            return null;
        }

        $scopeMode = ScopeMode::tryFrom($companyMode);
        if ($scopeMode === null) {
            return null;
        }

        if ($c->bound(TenantOptions::class)) {
            $searchPath = SchemaSearchPath::from($c->make(TenantOptions::class)->effectiveDatabaseSearchPath());
        } else {
            $rawSearchPath = $c->bound('config') ? $c->make('config')->get('tenant.database_search_path') : null;
            $searchPathList = [];
            if (is_array($rawSearchPath)) {
                foreach ($rawSearchPath as $segment) {
                    if (is_string($segment) && $segment !== '') {
                        $searchPathList[] = $segment;
                    }
                }
            }
            if ($searchPathList === []) {
                $searchPathList = ['org', 'access', 'crm', 'tasks', 'office_ops', 'commerce', 'integration', 'ext', 'pg_temp'];
            }
            $searchPath = SchemaSearchPath::from($searchPathList);
        }

        return new ScopeContext(
            gucPrefix: 'flexcrm',
            accountId: $accountId,
            incarnation: $binding->incarnation,
            scopeId: $companyId,
            scopeMode: $scopeMode,
            visibleScopeIds: [$companyId],
            actorId: $actorId,
            activeRoleId: $activeRoleId,
            searchPath: $searchPath,
            activeRoleSlug: $activeRoleSlug,
            scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($binding->resourceRef, $binding->incarnation, $frame->recoveryGeneration),
        );
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
