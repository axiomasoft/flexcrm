<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Catalog;

use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;

/**
 * Access module Ring-1 permission catalog contributor (`ADR-N17`, `S05` §1.3).
 * Declares canonical `access.*` permissions and the 5 neutral `SystemRoleArchetype` grants.
 */
final readonly class AccessControlPermissionContributor implements PermissionCatalogContributor
{
    /**
     * @return list<PermissionDefinition>
     */
    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'access.catalog.view',
                domain: 'access',
                title: 'View compiled permission catalog',
                description: 'Read compiled permission definitions, scopes, and FLS field metadata.',
                supportedScopes: ['account', 'company'],
            ),
            new PermissionDefinition(
                key: 'access.roles.view',
                domain: 'access',
                title: 'View roles and presets',
                description: 'List neutral system archetype roles and custom tenant roles.',
                supportedScopes: ['account', 'company'],
            ),
            new PermissionDefinition(
                key: 'access.roles.manage',
                domain: 'access',
                title: 'Manage roles and FLS policies',
                description: 'Create, update, and archive dynamic roles and FLS field policies under AntiEscalationPolicyGuard.',
                supportedScopes: ['account', 'company'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'access.assignments.view',
                domain: 'access',
                title: 'View role assignments',
                description: 'Inspect user and principal role assignments across org nodes and resources.',
                supportedScopes: ['account', 'company', 'department_subtree'],
            ),
            new PermissionDefinition(
                key: 'access.assignments.manage',
                domain: 'access',
                title: 'Manage role assignments',
                description: 'Grant and revoke role assignments under Poset and Anti-Lockout checks.',
                supportedScopes: ['account', 'company', 'department_subtree', 'project'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'access.context.view',
                domain: 'access',
                title: 'View active session context',
                description: 'Read the active role, company visibility, and licensed slots for the current session.',
                supportedScopes: ['own'],
            ),
            new PermissionDefinition(
                key: 'access.fls.view',
                domain: 'access',
                title: 'View field access policies',
                description: 'Inspect the field-level access mask for a role and entity type.',
                supportedScopes: ['account', 'company'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'access.share.grant',
                domain: 'access',
                title: 'Grant an entity share',
                description: 'Share an individual entity with a principal.',
                supportedScopes: ['company', 'department_subtree', 'project', 'resource'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'access.share.revoke',
                domain: 'access',
                title: 'Revoke an entity share',
                description: 'Revoke an existing share on an individual entity.',
                supportedScopes: ['company', 'department_subtree', 'project', 'resource'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'access.share.manage',
                domain: 'access',
                title: 'Manage entity shares',
                description: 'Grant and revoke granular entity-level share access.',
                supportedScopes: ['company', 'department_subtree', 'project', 'resource'],
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'access.session.switch_role',
                domain: 'access',
                title: 'Switch active session role',
                description: 'Switch the actor single active role in the current session.',
                supportedScopes: ['own'],
            ),
            new PermissionDefinition(
                key: 'access.audit.explain',
                domain: 'access',
                title: 'Explain authorization decision',
                description: 'Inspect 7-contour decision explanation trace.',
                supportedScopes: ['account', 'company', 'own'],
            ),
        ];
    }

    /**
     * @return list<RolePresetGrant>
     */
    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant('system_account_owner', [
                'access.catalog.view',
                'access.roles.view',
                'access.roles.manage',
                'access.assignments.view',
                'access.assignments.manage',
                'access.share.manage',
                'access.session.switch_role',
                'access.audit.explain',
            ]),
            new RolePresetGrant('system_company_admin', [
                'access.catalog.view',
                'access.roles.view',
                'access.roles.manage',
                'access.assignments.view',
                'access.assignments.manage',
                'access.share.manage',
                'access.session.switch_role',
                'access.audit.explain',
            ]),
            new RolePresetGrant('system_department_head', [
                'access.catalog.view',
                'access.roles.view',
                'access.assignments.view',
                'access.share.manage',
                'access.session.switch_role',
            ]),
            new RolePresetGrant('system_employee', [
                'access.catalog.view',
                'access.session.switch_role',
                'access.audit.explain',
            ], assignByDefault: true),
            new RolePresetGrant('system_external_collaborator', [
                'access.session.switch_role',
            ]),
        ];
    }

    /**
     * Extended compile-time metadata consumed by {@see \FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass}.
     *
     * @return array<string, array<string, mixed>>
     */
    public function permissionMetadata(): array
    {
        return [
            'access.catalog.view' => [
                'risk_class' => CompiledPermissionEntry::RISK_LOW,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'access.roles.view' => [
                'legacy_aliases' => ['access.role.view'],
                'risk_class' => CompiledPermissionEntry::RISK_LOW,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'access.roles.manage' => [
                'risk_class' => CompiledPermissionEntry::RISK_CRITICAL,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'is_system_capability' => true,
                'grantable_to_custom_roles' => true,
                'legacy_aliases' => ['access.role.manage', 'access.role.edit'],
            ],
            'access.assignments.view' => [
                'risk_class' => CompiledPermissionEntry::RISK_LOW,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'access.assignments.manage' => [
                'risk_class' => CompiledPermissionEntry::RISK_CRITICAL,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
                'legacy_aliases' => ['access.assignment.manage'],
            ],
            'access.context.view' => ['tariff_slot' => 'plan:base'],
            'access.fls.view' => ['tariff_slot' => 'plan:base'],
            'access.share.grant' => ['tariff_slot' => 'plan:base'],
            'access.share.revoke' => ['tariff_slot' => 'plan:base'],
            'access.share.manage' => [
                'risk_class' => CompiledPermissionEntry::RISK_ELEVATED,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'access.session.switch_role' => [
                'risk_class' => CompiledPermissionEntry::RISK_STANDARD,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
            'access.audit.explain' => [
                'risk_class' => CompiledPermissionEntry::RISK_LOW,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
                'grantable_to_custom_roles' => true,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function presetMetadata(): array
    {
        return [
            'system_account_owner' => [
                'target_archetype' => CompiledPermissionCatalog::ARCHETYPE_ACCOUNT_OWNER,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
            ],
            'system_company_admin' => [
                'target_archetype' => CompiledPermissionCatalog::ARCHETYPE_COMPANY_ADMIN,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
            ],
            'system_department_head' => [
                'target_archetype' => CompiledPermissionCatalog::ARCHETYPE_DEPARTMENT_HEAD,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
            ],
            'system_employee' => [
                'target_archetype' => CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
            ],
            'system_external_collaborator' => [
                'target_archetype' => CompiledPermissionCatalog::ARCHETYPE_EXTERNAL_COLLABORATOR,
                'tariff_slot' => 'plan:base',
                'requires_app_seat' => false,
            ],
        ];
    }
}
