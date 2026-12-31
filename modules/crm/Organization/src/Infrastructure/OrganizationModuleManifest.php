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
use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Access\PermissionDefinition;
use FlexCMS\Sdk\Access\RolePresetGrant;
use FlexCrm\Sdk\CellModuleManifest;
use FlexCMS\Sdk\Settings\ModuleSettingsContributor;
use FlexCMS\Sdk\Settings\SettingDefinition;
use FlexCMS\Sdk\Settings\SettingsScopeLevel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Declarative `Organization` module manifest, settings contributor (`ADR-N13`),
 * and `ltree` department hierarchy path lookup bridge for cross-module consumers.
 */
final class OrganizationModuleManifest extends ServiceProvider implements CellModuleManifest, ModuleSettingsContributor, PermissionCatalogContributor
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
        return [OrganizationPermissionContributor::class, self::class];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition('org.department.view', 'org', 'View departments', 'Read visible department structure and its membership.', ['company', 'department_tree']),
            new PermissionDefinition('org.department.create', 'org', 'Create departments', 'Create a department within the authorized company.', ['company']),
            new PermissionDefinition('org.department.edit', 'org', 'Change departments', 'Edit department structure and transfer employees across authorized departments.', ['company', 'department_tree'], sensitive: true),
            new PermissionDefinition('org.department.delete', 'org', 'Close departments', 'Close a department after reviewing the impact and confirming its version.', ['company'], sensitive: true),
            new PermissionDefinition('org.member.invite', 'org', 'Manage invitations', 'Issue, inspect and revoke invitations in the authorized company.', ['company'], sensitive: true),
            new PermissionDefinition('org.member.edit', 'org', 'Manage company membership', 'Review the impact and end membership in the authorized company.', ['company'], sensitive: true),
            new PermissionDefinition('org.member.view', 'org', 'View employees', 'Read the visible employee directory.', ['company', 'department_tree']),
        ];
    }

    /** @return array<string, array{fls_fields: list<string>}> */
    public function permissionMetadata(): array
    {
        return array_map(static fn (array $fields): array => ['fls_fields' => array_keys($fields)], self::organizationFields());
    }

    /** @return array<string, array<string, array{mode: string}>> */
    private static function organizationFields(): array
    {
        $read = ['mode' => 'read_only'];
        $write = ['mode' => 'read_write'];
        $record = ['id', 'company_id', 'parent_id', 'path_ltree', 'name', 'code', 'head_user_id', 'sort_order', 'version'];
        $changes = array_fill_keys(['parent_id', 'name', 'code', 'head_user_id', 'sort_order'], $write);
        $impact = array_fill_keys([
            'impact', 'impact.departmentCount', 'impact.memberCount', 'impact.affectedProjectCount',
            'impact.affectedProjectIds', 'impact.unassignedTaskCount', 'impact.lostPermissions',
        ], $read);

        return [
            'org.department.view' => array_fill_keys([...$record, 'hasChildren', 'status', 'orgEpoch', 'operationId'], $read),
            'org.department.create' => $changes + array_fill_keys($record, $read),
            'org.department.edit' => $changes + $impact
                + array_fill_keys(['user_id', 'member_role', 'is_primary'], $write)
                + array_fill_keys(['company_id', 'department_id', 'departmentId', 'orgEpoch', 'operationId'], $read),
            'org.department.delete' => ['status' => $write, 'parent_id' => $write] + $impact,
            'org.member.invite' => array_fill_keys(['delivery_email', 'target_role_id', 'department_id', 'expires_in_seconds', 'reason'], $write)
                + array_fill_keys(['id', 'company_id', 'status', 'expires_at', 'etag', 'delivery_status', 'operationId', 'accepted_by_identity_id'], $read),
            'org.member.edit' => ['user_id' => $write] + array_fill_keys([
                'previewRef', 'membershipETag', 'companyId', 'currentVersion', 'canRemove', 'reasons', 'impact',
                'impact.roleCount', 'impact.departmentCount', 'impact.headCount', 'roles',
            ], $read),
            'org.member.view' => array_fill_keys(['id', 'full_name', 'status', 'member_role', 'is_primary'], $read),
        ];
    }

    public function rolePresetGrants(): array
    {
        $grants = [];
        foreach ($this->presetMetadata() as $slug => $preset) {
            $grants[] = new RolePresetGrant($slug, array_keys($preset['grants']));
        }

        return $grants;
    }

    /** @return array<string, array{grants: array<string, array<string, mixed>>}> */
    public function presetMetadata(): array
    {
        $company = [];
        $head = [];
        foreach (self::organizationFields() as $permission => $fields) {
            $policy = ['default_mode' => 'hidden', 'fields' => $fields];
            $company[$permission] = ['data_scope' => 'company', 'field_policy' => $policy];
            if (in_array($permission, ['org.department.view', 'org.member.view'], true)) {
                $head[$permission] = ['data_scope' => 'department_tree', 'field_policy' => $policy];
            }
        }

        return [
            'system_account_owner' => ['grants' => $company],
            'system_company_admin' => ['grants' => $company],
            'system_department_head' => ['grants' => $head],
        ];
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

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
