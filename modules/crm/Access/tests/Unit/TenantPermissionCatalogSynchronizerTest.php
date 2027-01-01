<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use FlexCrm\Sdk\Access\PermissionScopes;
use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Application\Services\TenantPermissionCatalogSynchronizer;
use FlexCrm\Modules\Access\Domain\Contracts\RolePresetLineageRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Modules\Access\Infrastructure\Catalog\AccessControlPermissionContributor;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;
use PHPUnit\Framework\TestCase;

final class TenantPermissionCatalogSynchronizerTest extends TestCase
{
    public function test_seeds_five_archetypes_with_four_syscaps_and_adds_new_standard_permission(): void
    {
        $repo = $this->makeInMemoryRepository();
        $sync = new TenantPermissionCatalogSynchronizer($repo);
        $accountId = '01950000-0000-7000-8000-000000000001';

        $v1 = $this->compileSampleCatalog(includeStandardLeadView: false, includeNewCritical: false);
        $report1 = $sync->sync($accountId, $v1, ['plan:base']);

        self::assertCount(5, $report1['created_roles']);
        $ownerRoleId = $repo->roleIdsByPreset[CompiledPermissionCatalog::ARCHETYPE_ACCOUNT_OWNER];
        $ownerPerms = array_keys($repo->grantsByRole[$ownerRoleId]);

        foreach ([
            'org.account.manage_ownership',
            'org.seats.manage',
            'entitlements.apps.manage',
            'access.roles.manage',
        ] as $sysCap) {
            self::assertContains($sysCap, $ownerPerms);
        }

        // Idempotent re-run skips unchanged presets
        $reportIdempotent = $sync->sync($accountId, $v1, ['plan:base']);
        self::assertCount(5, $reportIdempotent['skipped_unchanged']);
        self::assertSame([], $reportIdempotent['updated_roles']);

        // Upgrade adds new Standard permission to untouched role
        $v2 = $this->compileSampleCatalog(includeStandardLeadView: true, includeNewCritical: false);
        $report2 = $sync->sync($accountId, $v2, ['plan:base']);

        self::assertContains('sales.lead.view', $report2['added_permissions'][CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE] ?? []);
        $empRoleId = $repo->roleIdsByPreset[CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE];
        self::assertArrayHasKey('sales.lead.view', $repo->grantsByRole[$empRoleId]);
    }

    public function test_three_way_diff_respects_customized_keys_on_resync(): void
    {
        $repo = $this->makeInMemoryRepository();
        $sync = new TenantPermissionCatalogSynchronizer($repo);
        $accountId = '01950000-0000-7000-8000-000000000002';

        $v1 = $this->compileSampleCatalog(includeStandardLeadView: false, includeNewCritical: false);
        $v1Report = $sync->sync($accountId, $v1, ['plan:base']);
        self::assertCount(5, $v1Report['created_roles']);

        // Admin customized 'sales.deal.delete' on system.company_admin (removed it)
        $adminPreset = CompiledPermissionCatalog::ARCHETYPE_COMPANY_ADMIN;
        $adminRoleId = $repo->roleIdsByPreset[$adminPreset];
        unset($repo->grantsByRole[$adminRoleId]['sales.deal.delete']);
        $repo->lineage[$accountId][$adminPreset]['customized_keys'] = ['sales.deal.delete'];

        $v2 = $this->compileSampleCatalog(includeStandardLeadView: true, includeNewCritical: false);
        $report = $sync->sync($accountId, $v2, ['plan:base']);

        self::assertContains('sales.deal.delete', $report['skipped_customized_keys'][$adminPreset] ?? []);
        self::assertArrayNotHasKey('sales.deal.delete', $repo->grantsByRole[$adminRoleId]);
        self::assertArrayHasKey('sales.lead.view', $repo->grantsByRole[$adminRoleId]);
    }

    public function test_new_critical_permission_is_added_only_to_account_owner_not_admin_or_employee(): void
    {
        $repo = $this->makeInMemoryRepository();
        $sync = new TenantPermissionCatalogSynchronizer($repo);
        $accountId = '01950000-0000-7000-8000-000000000003';

        $v1 = $this->compileSampleCatalog(includeStandardLeadView: false, includeNewCritical: false);
        $v1Report = $sync->sync($accountId, $v1, ['plan:base']);
        self::assertCount(5, $v1Report['created_roles']);

        $v2 = $this->compileSampleCatalog(includeStandardLeadView: false, includeNewCritical: true);
        $report = $sync->sync($accountId, $v2, ['plan:base']);

        $ownerRoleId = $repo->roleIdsByPreset[CompiledPermissionCatalog::ARCHETYPE_ACCOUNT_OWNER];
        $adminRoleId = $repo->roleIdsByPreset[CompiledPermissionCatalog::ARCHETYPE_COMPANY_ADMIN];
        $empRoleId = $repo->roleIdsByPreset[CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE];

        self::assertArrayHasKey('sales.deal.export', $repo->grantsByRole[$ownerRoleId]);
        self::assertArrayNotHasKey('sales.deal.export', $repo->grantsByRole[$adminRoleId]);
        self::assertArrayNotHasKey('sales.deal.export', $repo->grantsByRole[$empRoleId]);

        self::assertContains('sales.deal.export', $report['skipped_critical_keys'][CompiledPermissionCatalog::ARCHETYPE_COMPANY_ADMIN] ?? []);
        self::assertContains('sales.deal.export', $report['skipped_critical_keys'][CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE] ?? []);
    }

    public function test_uninstalled_vertical_preset_is_not_materialized(): void
    {
        $repo = $this->makeInMemoryRepository();
        $sync = new TenantPermissionCatalogSynchronizer($repo);
        $accountId = '01950000-0000-7000-8000-000000000004';

        $catalog = $this->compileSampleCatalog(includeStandardLeadView: false, includeNewCritical: false, includeVerticalPreset: true);

        $reportWithoutVertical = $sync->sync($accountId, $catalog, ['plan:base']);
        self::assertContains('construction.site_foreman', $reportWithoutVertical['skipped_uninstalled_presets']);
        self::assertArrayNotHasKey('construction.site_foreman', $repo->roleIdsByPreset);

        $reportWithVertical = $sync->sync($accountId, $catalog, ['plan:base', 'app:construction']);
        self::assertContains('construction.site_foreman', $reportWithVertical['created_roles']);
        self::assertArrayHasKey('construction.site_foreman', $repo->roleIdsByPreset);
    }

    public function test_enabling_addon_slot_with_same_catalog_grants_addon_permissions_to_existing_archetypes(): void
    {
        $repo = $this->makeInMemoryRepository();
        $sync = new TenantPermissionCatalogSynchronizer($repo);
        $accountId = '01950000-0000-7000-8000-000000000005';

        $catalog = $this->compileSampleCatalog(
            includeStandardLeadView: false,
            includeNewCritical: false,
            includeCollabAddon: true,
        );

        $initial = $sync->sync($accountId, $catalog, ['plan:base']);
        self::assertCount(5, $initial['created_roles']);
        $empRoleId = $repo->roleIdsByPreset[CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE];
        self::assertArrayNotHasKey('collab.doc.view', $repo->grantsByRole[$empRoleId]);

        $upgraded = $sync->sync($accountId, $catalog, ['plan:base', 'addon:collab']);
        self::assertContains(CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE, $upgraded['updated_roles']);
        self::assertContains('collab.doc.view', $upgraded['added_permissions'][CompiledPermissionCatalog::ARCHETYPE_EMPLOYEE] ?? []);
        self::assertArrayHasKey('collab.doc.view', $repo->grantsByRole[$empRoleId]);
        self::assertContains(CompiledPermissionCatalog::ARCHETYPE_EXTERNAL_COLLABORATOR, $upgraded['skipped_unchanged']);
    }

    private function compileSampleCatalog(
        bool $includeStandardLeadView,
        bool $includeNewCritical,
        bool $includeVerticalPreset = false,
        bool $includeCollabAddon = false,
    ): CompiledPermissionCatalog {
        $entitlementsContributor = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('entitlements.catalog.view', 'entitlements', 'View catalog', 'View tariff catalog.', ['account', 'company']),
                    new PermissionDefinition('entitlements.apps.manage', 'entitlements', 'Manage apps', 'Manage account apps.', ['account'], sensitive: true),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [
                    new RolePresetGrant('system_account_owner', ['entitlements.catalog.view', 'entitlements.apps.manage']),
                    new RolePresetGrant('system_company_admin', ['entitlements.catalog.view']),
                ];
            }

            /** @return array<string, array<string, mixed>> */
            public function permissionMetadata(): array
            {
                return [
                    'entitlements.catalog.view' => ['risk_class' => CompiledPermissionEntry::RISK_LOW],
                    'entitlements.apps.manage' => ['risk_class' => CompiledPermissionEntry::RISK_CRITICAL, 'is_system_capability' => true],
                ];
            }
        };
        $orgContributor = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('org.account.manage_ownership', 'org', 'Manage ownership', 'Account ownership SysCap.', ['account'], sensitive: true),
                    new PermissionDefinition('org.seats.manage', 'org', 'Manage seats', 'Seat management SysCap.', ['account'], sensitive: true),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [
                    new RolePresetGrant('system_account_owner', ['org.account.manage_ownership', 'org.seats.manage']),
                    new RolePresetGrant('system_company_admin', ['org.seats.manage']),
                ];
            }

            /** @return array<string, array<string, mixed>> */
            public function permissionMetadata(): array
            {
                return [
                    'org.account.manage_ownership' => ['risk_class' => CompiledPermissionEntry::RISK_CRITICAL, 'is_system_capability' => true],
                    'org.seats.manage' => ['risk_class' => CompiledPermissionEntry::RISK_CRITICAL, 'is_system_capability' => true],
                ];
            }
        };

        $salesContributor = new class($includeStandardLeadView, $includeNewCritical) implements PermissionCatalogContributor {
            public function __construct(private bool $withLeadView, private bool $withCriticalExport) {}

            public function permissions(): array
            {
                $defs = [
                    new PermissionDefinition('sales.deal.view', 'sales', 'View deals', 'View deals.', supportedScopes: PermissionScopes::WORKSPACE),
                    new PermissionDefinition('sales.deal.delete', 'sales', 'Delete deals', 'Delete deals.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true),
                ];
                if ($this->withLeadView) {
                    $defs[] = new PermissionDefinition('sales.lead.view', 'sales', 'View leads', 'View leads.', supportedScopes: PermissionScopes::WORKSPACE);
                }
                if ($this->withCriticalExport) {
                    $defs[] = new PermissionDefinition('sales.deal.export', 'sales', 'Export deals', 'Export deals.', supportedScopes: PermissionScopes::WORKSPACE, sensitive: true);
                }

                return $defs;
            }

            public function rolePresetGrants(): array
            {
                $owner = ['sales.deal.view', 'sales.deal.delete'];
                $admin = ['sales.deal.view', 'sales.deal.delete'];
                $emp = ['sales.deal.view'];

                if ($this->withLeadView) {
                    $owner[] = 'sales.lead.view';
                    $admin[] = 'sales.lead.view';
                    $emp[] = 'sales.lead.view';
                }
                if ($this->withCriticalExport) {
                    $owner[] = 'sales.deal.export';
                    $admin[] = 'sales.deal.export';
                    $emp[] = 'sales.deal.export';
                }

                return [
                    new RolePresetGrant('system_account_owner', $owner),
                    new RolePresetGrant('system_company_admin', $admin),
                    new RolePresetGrant('system_employee', $emp, assignByDefault: true),
                ];
            }

            /** @return array<string, array<string, mixed>> */
            public function permissionMetadata(): array
            {
                $meta = [
                    'sales.deal.view' => ['risk_class' => CompiledPermissionEntry::RISK_LOW],
                    'sales.deal.delete' => ['risk_class' => CompiledPermissionEntry::RISK_CRITICAL],
                ];
                if ($this->withLeadView) {
                    $meta['sales.lead.view'] = ['risk_class' => CompiledPermissionEntry::RISK_STANDARD];
                }
                if ($this->withCriticalExport) {
                    $meta['sales.deal.export'] = ['risk_class' => CompiledPermissionEntry::RISK_CRITICAL];
                }

                return $meta;
            }
        };

        $contributors = [
            new AccessControlPermissionContributor(),
            $entitlementsContributor,
            $orgContributor,
            $salesContributor,
        ];
        $ownership = [
            'Access' => ['access', 'wire', 'webhooks'],
            $entitlementsContributor::class => ['entitlements'],
            $orgContributor::class => ['org'],
            $salesContributor::class => ['sales'],
        ];

        if ($includeCollabAddon) {
            $collabAddon = new class implements PermissionCatalogContributor {
                public function permissions(): array
                {
                    return [
                        new PermissionDefinition('collab.doc.view', 'collab', 'View collab docs', 'View collab docs.', supportedScopes: PermissionScopes::WORKSPACE, requiredAppSlot: 'addon:collab'),
                    ];
                }

                public function rolePresetGrants(): array
                {
                    return [
                        new RolePresetGrant('system_employee', ['collab.doc.view']),
                    ];
                }

                /** @return array<string, array<string, mixed>> */
                public function permissionMetadata(): array
                {
                    return [
                        'collab.doc.view' => ['risk_class' => CompiledPermissionEntry::RISK_LOW, 'tariff_slot' => 'addon:collab'],
                    ];
                }
            };
            $contributors[] = $collabAddon;
            $ownership[$collabAddon::class] = ['collab'];
        }

        if ($includeVerticalPreset) {
            $vertical = new class implements PermissionCatalogContributor {
                public function permissions(): array
                {
                    return [
                        new PermissionDefinition('construction.site.view', 'construction', 'View sites', 'View sites.', supportedScopes: PermissionScopes::WORKSPACE, requiredAppSlot: 'app:construction'),
                    ];
                }

                public function rolePresetGrants(): array
                {
                    return [
                        new RolePresetGrant('construction_site_foreman', ['construction.site.view']),
                    ];
                }

                /** @return array<string, array<string, mixed>> */
                public function permissionMetadata(): array
                {
                    return [
                        'construction.site.view' => ['tariff_slot' => 'app:construction', 'requires_app_seat' => true],
                    ];
                }

                /** @return array<string, array<string, mixed>> */
                public function presetMetadata(): array
                {
                    return [
                        'construction_site_foreman' => [
                            'preset_key' => 'construction.site_foreman',
                            'tariff_slot' => 'app:construction',
                            'requires_app_seat' => true,
                        ],
                    ];
                }
            };
            $contributors[] = $vertical;
            $ownership[$vertical::class] = ['construction'];
        }

        return (new PermissionCatalogCompilationPass())->compile($contributors, $ownership);
    }

    private function makeInMemoryRepository(): object
    {
        return new class implements RolePresetLineageRepository {
            /**
             * @var array<string, array<string, array{
             *     account_id: string,
             *     role_id: string,
             *     preset_key: string,
             *     last_synced_hash: string,
             *     customized_keys: list<string>,
             *     synced_at: string
             * }>>
             */
            public array $lineage = [];
            /** @var array<string, string> */
            public array $roleIdsByPreset = [];
            /** @var array<string, array<string, array{data_scope: string, field_policy: array<string, mixed>, effect: string}>> */
            public array $grantsByRole = [];
            private int $seq = 1;

            public function findAllForAccount(string $accountId): array
            {
                return $this->lineage[$accountId] ?? [];
            }

            public function findByPresetKey(string $accountId, string $presetKey): ?array
            {
                return $this->lineage[$accountId][$presetKey] ?? null;
            }

            public function existingRoleGrants(string $roleId): array
            {
                return $this->grantsByRole[$roleId] ?? [];
            }

            public function upsertRoleAndGrants(
                string $accountId,
                string $presetKey,
                string $roleCode,
                string $roleName,
                string $scopeCeiling,
                int $hierarchyRank,
                ?string $requiredAppSlot,
                array $grantsToApply,
            ): string {
                $roleId = $this->roleIdsByPreset[$presetKey] ?? sprintf('01950000-0000-7000-8000-%012d', $this->seq++);
                $this->roleIdsByPreset[$presetKey] = $roleId;
                $this->grantsByRole[$roleId] ??= [];

                foreach ($grantsToApply as $permKey => $grant) {
                    $this->grantsByRole[$roleId][$permKey] = [
                        'data_scope' => $grant['data_scope'],
                        'field_policy' => $grant['field_policy'],
                        'effect' => 'allow',
                    ];
                }

                return $roleId;
            }

            public function saveLineage(array $lineage): void
            {
                $this->lineage[$lineage['account_id']][$lineage['preset_key']] = $lineage;
            }
        };
    }
}
