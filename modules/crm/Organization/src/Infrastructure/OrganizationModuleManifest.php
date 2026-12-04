<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure;

use Closure;
use FlexCrm\Modules\Organization\Application\Actions\AssignMemberAction;
use FlexCrm\Modules\Organization\Application\Actions\CreateOrgDepartmentAction;
use FlexCrm\Modules\Organization\Application\Actions\ReconcileOrgSeatsAction;
use FlexCrm\Modules\Organization\Application\Actions\TransferMemberAction;
use FlexCrm\Modules\Organization\Application\Actions\UpdateDepartmentAction;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Application\Queries\GetEmployeeProfileQuery;
use FlexCrm\Modules\Organization\Application\Queries\GetOrgTreeQuery;
use FlexCrm\Modules\Organization\Application\Queries\ListDepartmentsQuery;
use FlexCrm\Modules\Organization\Application\Queries\SearchMembersQuery;
use FlexCrm\Modules\Organization\Infrastructure\Catalog\OrganizationPermissionContributor;
use FlexCrm\Sdk\ModuleManifest;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Declarative `Organization` module manifest, settings contributor (`ADR-N13`),
 * and `ltree` department hierarchy path lookup bridge for cross-module consumers.
 */
final class OrganizationModuleManifest extends ServiceProvider implements ModuleManifest, ModuleSettingsContributor
{
    public const string DEPT_PATH_LOOKUP_BINDING = 'flexcrm.org.department_path_lookup';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());
        $this->app->tag([self::class], 'flexcrm.settings.contributors');
        $this->app->singleton(
            self::DEPT_PATH_LOOKUP_BINDING,
            static fn (Application $c): Closure => self::createDepartmentPathLookup(
                $c->make(DepartmentRepository::class),
            ),
        );
    }

    #[\NoDiscard]
    public static function createDepartmentPathLookup(DepartmentRepository $departments): Closure
    {
        return static fn (string $companyId, string $departmentId): ?string => $departments->findById($companyId, $departmentId)?->path;
    }

    public function moduleSlug(): string
    {
        return 'organization';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-organization';
    }

    public function ownedSchemas(): array
    {
        return ['org'];
    }

    public function operationClasses(): array
    {
        return [
            GetOrgTreeQuery::class,
            ListDepartmentsQuery::class,
            GetEmployeeProfileQuery::class,
            SearchMembersQuery::class,
            CreateOrgDepartmentAction::class,
            UpdateDepartmentAction::class,
            AssignMemberAction::class,
            TransferMemberAction::class,
            ReconcileOrgSeatsAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return OrgStructureServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [OrganizationPermissionContributor::class];
    }

    public function settingsContributors(): array
    {
        return [self::class];
    }

    public function placements(): array
    {
        return [];
    }

    /**
     * @return list<SettingDefinition>
     */
    public function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'org.locale.default',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'string',
                    'enum' => ['ru', 'en', 'kk', 'uz'],
                ],
                defaultValue: 'ru',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::USER,
                secret: false,
                clientVisible: true,
            ),
            new SettingDefinition(
                key: 'org.timezone.default',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'string',
                    'minLength' => 2,
                    'maxLength' => 64,
                ],
                defaultValue: 'Europe/Moscow',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::USER,
                secret: false,
                clientVisible: true,
            ),
            new SettingDefinition(
                key: 'org.hierarchy.strict_isolation',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'boolean',
                ],
                defaultValue: true,
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::DEPARTMENT,
                secret: false,
                clientVisible: true,
            ),
            new SettingDefinition(
                key: 'org.webhook.signing_secret',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'string',
                    'minLength' => 16,
                    'maxLength' => 256,
                ],
                defaultValue: '',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
                secret: true,
                clientVisible: false,
            ),
        ];
    }
}
