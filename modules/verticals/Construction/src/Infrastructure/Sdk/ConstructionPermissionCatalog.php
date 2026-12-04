<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Sdk;

use FlexCrm\Sdk\Access\FieldAccessMode;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Access\RolePresetGrant;
use FlexCrm\Verticals\Construction\Domain\Policies\EstimateVolumeGuard;

/**
 * Pluggable permission catalog, FLS field posture, and role presets for Construction (`ADR-N17`, `ADR-N19`).
 */
final readonly class ConstructionPermissionCatalog implements PermissionCatalogContributor
{
    public const array HIDDEN_INTERNAL_COST_FIELDS = EstimateVolumeGuard::HIDDEN_INTERNAL_COST_FIELDS;

    public const array PRESET_KEYS = [
        'pto_engineer' => 'construction.pto_engineer',
        'foreman' => 'construction.foreman',
        'project_director' => 'construction.project_director',
        'subcontractor_viewer' => 'construction.subcontractor_viewer',
        'subcontractor_foreman' => 'construction.subcontractor_foreman',
    ];

    /**
     * Resolves Field-Level Security mode for sensitive internal margin/cost fields (`ADR-N19`).
     */
    #[\NoDiscard]
    public static function fieldAccessModeFor(string $fieldName, bool $isExternalSeat, string $rolePresetKey): FieldAccessMode
    {
        if (! in_array($fieldName, self::HIDDEN_INTERNAL_COST_FIELDS, true)) {
            return FieldAccessMode::EDITABLE;
        }

        if ($isExternalSeat || $rolePresetKey === self::PRESET_KEYS['foreman']
            || $rolePresetKey === self::PRESET_KEYS['subcontractor_viewer']
            || $rolePresetKey === self::PRESET_KEYS['subcontractor_foreman']) {
            return FieldAccessMode::HIDDEN;
        }

        if ($rolePresetKey === self::PRESET_KEYS['pto_engineer']) {
            return FieldAccessMode::READ_ONLY;
        }

        if ($rolePresetKey === self::PRESET_KEYS['project_director']) {
            return FieldAccessMode::EDITABLE;
        }

        return FieldAccessMode::HIDDEN;
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'construction.sites.view',
                domain: 'construction',
                title: 'View construction sites',
                description: 'Read construction site cards, WBS hierarchy, and public budget metadata.',
                supportedScopes: ['own', 'department', 'department_tree', 'company', 'holding_subtree', 'holding_all', 'assigned_object'],
                requiredAppSlot: null,
            ),
            new PermissionDefinition(
                key: 'construction.sites.create',
                domain: 'construction',
                title: 'Create construction sites',
                description: 'Create construction sites and initial WBS root nodes.',
                supportedScopes: ['company', 'holding_subtree'],
                requiredAppSlot: 'app:construction',
            ),
            new PermissionDefinition(
                key: 'construction.sites.edit_wbs',
                domain: 'construction',
                title: 'Edit site WBS hierarchy',
                description: 'Update construction site WBS path and parent site bindings.',
                supportedScopes: ['company', 'holding_subtree'],
                requiredAppSlot: 'app:construction',
            ),
            new PermissionDefinition(
                key: 'construction.estimates.view',
                domain: 'construction',
                title: 'View estimates',
                description: 'Read construction estimates and line items.',
                supportedScopes: ['company', 'holding_subtree', 'holding_all'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'construction.estimates.import',
                domain: 'construction',
                title: 'Import estimates',
                description: 'Import GGE XML / ARPS / XLSX estimates into construction sites.',
                supportedScopes: ['company'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'construction.estimates.validate',
                domain: 'construction',
                title: 'Validate estimates under 421/pr',
                description: 'Run isolated Minstroy Order 421/pr validation via AgentHub::SmetaValidator.',
                supportedScopes: ['company'],
                requiredAppSlot: 'app:construction',
            ),
            new PermissionDefinition(
                key: 'construction.estimates.approve',
                domain: 'construction',
                title: 'Approve estimates',
                description: 'Approve validated 421/pr construction estimates for execution.',
                supportedScopes: ['company'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'construction.work_orders.view',
                domain: 'construction',
                title: 'View work orders',
                description: 'Read work orders and KS-6a progress logs.',
                supportedScopes: ['own', 'department', 'company', 'assigned_object'],
                requiredAppSlot: null,
            ),
            new PermissionDefinition(
                key: 'construction.work_orders.create',
                domain: 'construction',
                title: 'Create work orders',
                description: 'Issue work orders against approved construction estimates.',
                supportedScopes: ['department', 'company'],
                requiredAppSlot: 'app:construction',
            ),
            new PermissionDefinition(
                key: 'construction.work_orders.report_progress',
                domain: 'construction',
                title: 'Report KS-6a work order progress',
                description: 'Submit daily work order progress and Vaulter evidence for internal crews or external subcontractors.',
                supportedScopes: ['own', 'assigned_object', 'company'],
                requiredAppSlot: null,
            ),
            new PermissionDefinition(
                key: 'construction.work_orders.accept_progress',
                domain: 'construction',
                title: 'Accept work order progress',
                description: 'Accept or reject submitted KS-6a progress rows for inclusion in KS-2 acts.',
                supportedScopes: ['department', 'company'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'construction.ks2.view',
                domain: 'construction',
                title: 'View KS-2 acts and KS-3 certificates',
                description: 'Read KS-2 acceptance acts and KS-3 cost summaries.',
                supportedScopes: ['company', 'holding_subtree', 'holding_all', 'assigned_object'],
                requiredAppSlot: null,
            ),
            new PermissionDefinition(
                key: 'construction.ks2.generate',
                domain: 'construction',
                title: 'Generate KS-2 acts and KS-3 certificates',
                description: 'Generate KS-2 acts from accepted progress under estimate volume guard.',
                supportedScopes: ['company'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'construction.ks2.finalize',
                domain: 'construction',
                title: 'Finalize KS-2 act (402-FZ)',
                description: 'Seal accepted_final KS-2 with 5-year 402-FZ statutory hold and publish finance event.',
                supportedScopes: ['company'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'construction.ks2.dispatch_edo',
                domain: 'construction',
                title: 'Dispatch KS-2 XML 691@ via EDO',
                description: 'Generate and dispatch formalized FNS 691@ XML via Proxyma.',
                supportedScopes: ['company'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'construction.contractors.manage',
                domain: 'construction',
                title: 'Manage external site contractors',
                description: 'Bind standalone app:construction_external users to specific sites and WBS subtrees.',
                supportedScopes: ['company'],
                requiredAppSlot: 'app:construction',
                sensitive: true,
            ),
        ];
    }

    /**
     * Permission metadata consumed by `PermissionCatalogCompilationPass` (`ADR-N17`).
     * Dual-slot permissions (`sites.view`, `work_orders.view`, `work_orders.report_progress`, `ks2.view`)
     * admit both `app:construction` and `app:construction_external` seat holders without AzGuard slot blocking.
     *
     * @return array<string, array<string, mixed>>
     */
    public function permissionMetadata(): array
    {
        $dualSlots = ['app:construction', 'app:construction_external'];

        return [
            'construction.sites.view' => [
                'allowed_app_slots' => $dualSlots,
                'fls_fields' => ['internal_cost_cap_minor' => 'Hidden'],
            ],
            'construction.estimates.view' => [
                'fls_fields' => [
                    'internal_margin_minor' => 'Hidden',
                    'internal_unit_cost_minor' => 'Hidden',
                ],
            ],
            'construction.work_orders.view' => [
                'allowed_app_slots' => $dualSlots,
            ],
            'construction.work_orders.report_progress' => [
                'allowed_app_slots' => $dualSlots,
            ],
            'construction.ks2.view' => [
                'allowed_app_slots' => $dualSlots,
            ],
        ];
    }

    /**
     * Maps snake_case `RolePresetGrant::$presetSlug` (required by SDK `PRESET_SLUG_PATTERN`)
     * to canonical dot-notation `PRESET_KEYS` (`construction.*`) and FLS `Hidden` policies.
     *
     * @return array<string, array<string, mixed>>
     */
    public function presetMetadata(): array
    {
        $hiddenInternalFields = [
            'internal_cost_cap_minor' => 'Hidden',
            'internal_margin_minor' => 'Hidden',
            'internal_unit_cost_minor' => 'Hidden',
        ];

        return [
            'construction_pto_engineer' => [
                'preset_key' => self::PRESET_KEYS['pto_engineer'],
                'tariff_slot' => 'app:construction',
                'requires_app_seat' => true,
                'scope_ceiling' => 'holding_subtree',
            ],
            'construction_foreman' => [
                'preset_key' => self::PRESET_KEYS['foreman'],
                'tariff_slot' => 'app:construction',
                'requires_app_seat' => true,
                'scope_ceiling' => 'company',
                'grants' => [
                    'construction.sites.view' => [
                        'data_scope' => 'company',
                        'field_policy' => $hiddenInternalFields,
                    ],
                ],
            ],
            'construction_project_director' => [
                'preset_key' => self::PRESET_KEYS['project_director'],
                'tariff_slot' => 'app:construction',
                'requires_app_seat' => true,
                'scope_ceiling' => 'holding_all',
            ],
            'construction_subcontractor_viewer' => [
                'preset_key' => self::PRESET_KEYS['subcontractor_viewer'],
                'tariff_slot' => 'app:construction_external',
                'requires_app_seat' => true,
                'scope_ceiling' => 'assigned_object',
                'grants' => [
                    'construction.sites.view' => [
                        'data_scope' => 'assigned_object',
                        'field_policy' => $hiddenInternalFields,
                    ],
                    'construction.work_orders.view' => [
                        'data_scope' => 'assigned_object',
                        'field_policy' => $hiddenInternalFields,
                    ],
                    'construction.ks2.view' => [
                        'data_scope' => 'assigned_object',
                        'field_policy' => $hiddenInternalFields,
                    ],
                ],
            ],
            'construction_subcontractor_foreman' => [
                'preset_key' => self::PRESET_KEYS['subcontractor_foreman'],
                'tariff_slot' => 'app:construction_external',
                'requires_app_seat' => true,
                'scope_ceiling' => 'assigned_object',
                'grants' => [
                    'construction.sites.view' => [
                        'data_scope' => 'assigned_object',
                        'field_policy' => $hiddenInternalFields,
                    ],
                    'construction.work_orders.view' => [
                        'data_scope' => 'assigned_object',
                        'field_policy' => $hiddenInternalFields,
                    ],
                    'construction.work_orders.report_progress' => [
                        'data_scope' => 'assigned_object',
                        'field_policy' => $hiddenInternalFields,
                    ],
                    'construction.ks2.view' => [
                        'data_scope' => 'assigned_object',
                        'field_policy' => $hiddenInternalFields,
                    ],
                ],
            ],
        ];
    }

    /**
     * Note: `RolePresetGrant::$presetSlug` strictly requires lowercase snake_case (`PRESET_SLUG_PATTERN`);
     * canonical dot-notation `construction.*` keys are bound via `presetMetadata()['*']['preset_key']`.
     */
    public function rolePresetGrants(): array
    {
        return [
            new RolePresetGrant(
                presetSlug: 'construction_pto_engineer',
                permissionKeys: [
                    'construction.sites.view',
                    'construction.sites.create',
                    'construction.sites.edit_wbs',
                    'construction.estimates.view',
                    'construction.estimates.import',
                    'construction.estimates.validate',
                    'construction.work_orders.view',
                    'construction.work_orders.create',
                    'construction.work_orders.accept_progress',
                    'construction.ks2.view',
                    'construction.ks2.generate',
                ],
            ),
            new RolePresetGrant(
                presetSlug: 'construction_foreman',
                permissionKeys: [
                    'construction.sites.view',
                    'construction.work_orders.view',
                    'construction.work_orders.report_progress',
                    'construction.ks2.view',
                ],
            ),
            new RolePresetGrant(
                presetSlug: 'construction_project_director',
                permissionKeys: [
                    'construction.sites.view',
                    'construction.sites.create',
                    'construction.sites.edit_wbs',
                    'construction.estimates.view',
                    'construction.estimates.import',
                    'construction.estimates.validate',
                    'construction.estimates.approve',
                    'construction.work_orders.view',
                    'construction.work_orders.create',
                    'construction.work_orders.report_progress',
                    'construction.work_orders.accept_progress',
                    'construction.ks2.view',
                    'construction.ks2.generate',
                    'construction.ks2.finalize',
                    'construction.ks2.dispatch_edo',
                    'construction.contractors.manage',
                ],
            ),
            new RolePresetGrant(
                presetSlug: 'construction_subcontractor_viewer',
                permissionKeys: [
                    'construction.sites.view',
                    'construction.work_orders.view',
                    'construction.ks2.view',
                ],
            ),
            new RolePresetGrant(
                presetSlug: 'construction_subcontractor_foreman',
                permissionKeys: [
                    'construction.sites.view',
                    'construction.work_orders.view',
                    'construction.work_orders.report_progress',
                    'construction.ks2.view',
                ],
            ),
        ];
    }
}
