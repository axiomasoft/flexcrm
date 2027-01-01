<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Unit;

use FlexCrm\Sdk\Access\PermissionScopes;
use Flex\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Domain\DataScope;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionEntry;
use FlexCrm\Modules\Access\Infrastructure\Catalog\AccessControlPermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Catalog\WireInfrastructurePermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Console\CompileAccessCatalogCommand;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Access\RolePresetGrant;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class PermissionCatalogCompilationPassTest extends TestCase
{
    public function test_compiles_core_and_fake_vertical_contributors_deterministically(): void
    {
        $fakeVertical = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition(
                        key: 'construction.site.view',
                        domain: 'construction',
                        title: 'View construction sites',
                        description: 'View sites inside assigned scope.',
                        supportedScopes: ['account', 'company', 'project', 'resource'],
                        requiredAppSlot: 'app:construction',
                    ),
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
                    'construction.site.view' => [
                        'risk_class' => CompiledPermissionEntry::RISK_LOW,
                        'tariff_slot' => 'app:construction',
                        'requires_app_seat' => true,
                    ],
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
                        'scope_ceiling' => 'company',
                    ],
                ];
            }
        };

        $entitlementsFixture = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition(
                        key: 'entitlements.apps.manage',
                        domain: 'entitlements',
                        title: 'Manage account apps and tariff slots',
                        description: 'Enable or disable modules, verticals, and tariff upgrades.',
                        supportedScopes: ['account'],
                        sensitive: true,
                    ),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [
                    new RolePresetGrant('system_account_owner', ['entitlements.apps.manage']),
                ];
            }

            /** @return array<string, array<string, mixed>> */
            public function permissionMetadata(): array
            {
                return [
                    'entitlements.apps.manage' => [
                        'risk_class' => CompiledPermissionEntry::RISK_CRITICAL,
                        'tariff_slot' => 'plan:base',
                        'requires_app_seat' => false,
                        'is_system_capability' => true,
                    ],
                ];
            }
        };

        $contributors = [
            new AccessControlPermissionContributor(),
            $entitlementsFixture,
            new WireInfrastructurePermissionContributor(),
            $fakeVertical,
        ];

        $ownershipMap = [
            'Access' => ['access', 'wire', 'webhooks'],
            $entitlementsFixture::class => ['entitlements'],
            $fakeVertical::class => ['construction'],
        ];

        $compiler = new PermissionCatalogCompilationPass();
        $first = $compiler->compile($contributors, $ownershipMap);
        $second = $compiler->compile(array_reverse($contributors), $ownershipMap);

        self::assertSame($first->catalogSha256, $second->catalogSha256);
        self::assertSame(64, strlen($first->catalogSha256));
        self::assertSame(substr($first->catalogSha256, 0, 16), $first->epochTag);

        $siteView = $first->get('construction.site.view');
        self::assertNotNull($siteView);
        self::assertTrue($siteView->requiresAppSeat);
        self::assertSame('app:construction', $siteView->tariffSlot);

        $wireEval = $first->get('wire.crm.access_evaluate');
        self::assertNotNull($wireEval);
        self::assertFalse($wireEval->grantableToCustomRoles);

        self::assertArrayHasKey('construction.site_foreman', $first->presets);
        self::assertSame('app:construction', $first->presets['construction.site_foreman']['required_app_slot']);
        self::assertTrue($first->presets['construction.site_foreman']['requires_app_seat']);
    }

    public function test_rejects_permission_key_and_legacy_alias_collisions(): void
    {
        $first = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('sales.deal.view', 'sales', 'View deals', 'Read deal records.', supportedScopes: PermissionScopes::WORKSPACE),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [];
            }

            /** @return array<string, array<string, mixed>> */
            public function permissionMetadata(): array
            {
                return [
                    'sales.deal.view' => ['legacy_aliases' => ['crm.crm.deal.view']],
                ];
            }
        };

        $duplicateKey = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('sales.deal.view', 'sales', 'Duplicate view deals', 'Duplicate.', supportedScopes: PermissionScopes::WORKSPACE),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [];
            }
        };

        $compiler = new PermissionCatalogCompilationPass();

        try {
            (void) $compiler->compile([$first, $duplicateKey], [
                $first::class => ['sales', 'crm'],
                $duplicateKey::class => ['sales', 'crm'],
            ]);
            self::fail('Expected collision DomainProblem for duplicate permission key.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.catalog_permission_collision', $problem->errorCode);
        }

        $duplicateAlias = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('sales.lead.view', 'sales', 'View leads', 'Read leads.', supportedScopes: PermissionScopes::WORKSPACE),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [];
            }

            /** @return array<string, array<string, mixed>> */
            public function permissionMetadata(): array
            {
                return [
                    'sales.lead.view' => ['legacy_aliases' => ['crm.crm.deal.view']],
                ];
            }
        };

        try {
            (void) $compiler->compile([$first, $duplicateAlias], [
                $first::class => ['sales', 'crm'],
                $duplicateAlias::class => ['sales', 'crm'],
            ]);
            self::fail('Expected collision DomainProblem for overlapping legacyAlias.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.catalog_permission_collision', $problem->errorCode);
        }
    }

    public function test_rejects_domain_hijack_from_core_contributor(): void
    {
        $hijacker = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('construction.site.view', 'construction', 'Hijacked', 'Unauthorized vertical domain.', supportedScopes: PermissionScopes::WORKSPACE),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [];
            }
        };

        $compiler = new PermissionCatalogCompilationPass();

        try {
            (void) $compiler->compile([$hijacker], [
                $hijacker::class => ['module' => 'Access', 'cell' => 'crm', 'kind' => 'core', 'domains' => ['access']],
            ]);
            self::fail('Expected domain ownership violation.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.catalog_domain_ownership_violation', $problem->errorCode);
        }
    }

    public function test_workspace_catalog_preserves_owners_and_published_role_scopes(): void
    {
        $root = dirname(__DIR__, 5);
        [$contributors, $ownership] = CompileAccessCatalogCommand::discoverFromWorkspace($root, strict: true);
        $catalog = (new PermissionCatalogCompilationPass())->compile($contributors, $ownership);
        $published = json_decode(file_get_contents($root.'/architecture/manifests/access-catalog.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($published['catalog_sha256'], $catalog->catalogSha256);
        self::assertSame('Tasks', $catalog->get('wire.tasks.schedule_wakeup')?->ownerModule);
        self::assertFalse($catalog->get('wire.tasks.schedule_wakeup')->grantableToCustomRoles);
        self::assertSame('EntityDirectory', $catalog->get('wire.entities.resolve_access')?->ownerModule);
        self::assertSame('Construction', $catalog->get('construction.sites.view')?->ownerModule);
        self::assertSame('Entitlements', $catalog->get('entitlements.apps.manage')?->ownerModule);
        self::assertSame('Organization', $catalog->get('org.seats.read')?->ownerModule);
        self::assertSame('VerticalHost', $catalog->get('vertical_host.placement.read')?->ownerModule);
        $explicitAccessKeys = ['access.context.view', 'access.fls.view', 'access.share.grant', 'access.share.revoke'];
        foreach ($explicitAccessKeys as $key) {
            self::assertSame('Access', $catalog->get($key)?->ownerModule);
        }
        $seatScopes = $placementScopes = [];
        foreach ($catalog->presets as $preset => $row) {
            self::assertSame([], array_intersect($explicitAccessKeys, array_keys($row['grants'])), $preset);
            if (isset($row['grants']['org.seats.read'])) {
                $seatScopes[$preset] = $row['grants']['org.seats.read']['data_scope'];
            }
            if (isset($row['grants']['vertical_host.placement.read'])) {
                $placementScopes[$preset] = $row['grants']['vertical_host.placement.read']['data_scope'];
            }
        }
        self::assertSame(['system.account_owner' => 'holding_all', 'system.company_admin' => 'company'], $seatScopes);
        self::assertSame($seatScopes + ['system.department_head' => 'own', 'system.employee' => 'own', 'system.external_collaborator' => 'own'], $placementScopes);
    }

    public function test_workspace_catalog_regenerates_the_published_manifest_and_runtime_cache(): void
    {
        $root = dirname(__DIR__, 5);
        [$contributors, $ownership] = CompileAccessCatalogCommand::discoverFromWorkspace($root, strict: true);
        $catalog = (new PermissionCatalogCompilationPass())->compile($contributors, $ownership);
        $output = sys_get_temp_dir().'/access-catalog-'.bin2hex(random_bytes(6));
        $phpPath = $output.'/access_catalog.php';
        $jsonPath = $output.'/access-catalog.json';

        try {
            CompileAccessCatalogCommand::writeCatalogArtifacts($catalog, $phpPath, $jsonPath);

            $manifestPath = $root.'/architecture/manifests/access-catalog.json';
            $json = file_get_contents($jsonPath);
            self::assertSame(file_get_contents($manifestPath), $json);
            self::assertSame($catalog->toArray(), require $phpPath);
            $manifest = json_decode($json, flags: JSON_THROW_ON_ERROR);
            self::assertSame('../schemas/access-catalog.schema.json', $manifest->{'$schema'});

            $schema = json_decode(file_get_contents(dirname($manifestPath).'/'.$manifest->{'$schema'}), flags: JSON_THROW_ON_ERROR);
            $validator = new Validator();
            self::assertTrue($validator->validate($manifest, $schema)->isValid());

            $manifest->permissions->{'construction.sites.view'}->fls_fields->internal_cost_cap_minor = false;
            self::assertFalse($validator->validate($manifest, $schema)->isValid());
        } finally {
            @unlink($jsonPath);
            @unlink($phpPath);
            @rmdir($output);
        }
    }

    public function test_legacy_task_keys_keep_the_owner_grant_and_reject_foreign_alias_claims(): void
    {
        $root = dirname(__DIR__, 5);
        [$contributors, $ownership] = CompileAccessCatalogCommand::discoverFromWorkspace($root, strict: true);
        $catalog = (new PermissionCatalogCompilationPass())->compile($contributors, $ownership);
        foreach (['create', 'edit', 'submit', 'complete', 'accept'] as $action) {
            $key = 'tasks.task.'.$action;
            $alias = 'tsk.task.'.$action;
            self::assertSame($key, $catalog->resolveAlias($alias));
            self::assertSame('Tasks', $catalog->entryForKeyOrAlias($alias)?->ownerModule);
            self::assertSame($alias, $catalog->storedGrantKey($key, [$alias => ['effect' => 'allow']], []));
            self::assertSame($key, $catalog->storedGrantKey($alias, [$key => ['effect' => 'allow']], []));
            self::assertNull($catalog->storedGrantKey($key, [$alias => ['effect' => 'deny'], $key => ['effect' => 'allow']], []));
        }
        $foreign = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [new PermissionDefinition('sales.deal.create', 'sales', 'Create deals', 'Create a deal.', supportedScopes: PermissionScopes::WORKSPACE)];
            }

            public function rolePresetGrants(): array { return []; }
            public function permissionMetadata(): array { return ['sales.deal.create' => ['legacy_aliases' => ['tsk.task.create']]]; }
        };
        try {
            (void) (new PermissionCatalogCompilationPass())->compile([$foreign], [$foreign::class => ['sales']]);
            self::fail('A foreign module claimed the Tasks historical namespace.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.catalog_domain_ownership_violation', $problem->errorCode);
        }
    }

    public function test_wire_service_owner_cannot_claim_another_modules_wire_permission(): void
    {
        $contributor = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [new PermissionDefinition('wire.entities.resolve_access', 'wire', 'Resolve access', 'Entity access.', supportedScopes: PermissionScopes::WORKSPACE)];
            }

            public function rolePresetGrants(): array
            {
                return [];
            }
        };

        try {
            (void) (new PermissionCatalogCompilationPass())->compile([$contributor], [$contributor::class => ['tasks']]);
            self::fail('Tasks cannot declare an EntityDirectory Wire capability.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.catalog_domain_ownership_violation', $problem->errorCode);
        }
    }

    public function test_rejects_requires_app_seat_on_non_app_slot(): void
    {
        foreach (['plan:base', 'addon:collab'] as $invalidSlot) {
            $badSeatContributor = new class($invalidSlot) implements PermissionCatalogContributor {
                public function __construct(private string $slot) {}

                public function permissions(): array
                {
                    return [
                        new PermissionDefinition(
                            key: 'collab.document.edit',
                            domain: 'collab',
                            title: 'Edit document',
                            description: 'Edit document.',
                            supportedScopes: PermissionScopes::WORKSPACE,
                            requiredAppSlot: $this->slot,
                        ),
                    ];
                }

                public function rolePresetGrants(): array
                {
                    return [];
                }

                /** @return array<string, array<string, mixed>> */
                public function permissionMetadata(): array
                {
                    return [
                        'collab.document.edit' => [
                            'tariff_slot' => $this->slot,
                            'requires_app_seat' => true,
                        ],
                    ];
                }
            };

            try {
                (void) (new PermissionCatalogCompilationPass())->compile([$badSeatContributor], [
                    $badSeatContributor::class => ['collab'],
                ]);
                self::fail(sprintf('Expected invalid app seat slot error for "%s".', $invalidSlot));
            } catch (DomainProblem $problem) {
                self::assertSame('access.catalog_invalid_app_seat_slot', $problem->errorCode);
            }
        }
    }

    public function test_rejects_ai_prefix_and_legacy_prefixes_as_primary_keys(): void
    {
        foreach ([
            ['key' => 'ai.model.invoke', 'domain' => 'ai'],
            ['key' => 'cns.object.view', 'domain' => 'cns'],
            ['key' => 'tsk.task.view', 'domain' => 'tsk'],
        ] as $case) {
            $badKeyContributor = new class($case['key'], $case['domain']) implements PermissionCatalogContributor {
                public function __construct(private string $key, private string $domain) {}

                public function permissions(): array
                {
                    return [
                        new PermissionDefinition($this->key, $this->domain, 'Forbidden key', 'Must fail compilation.', supportedScopes: PermissionScopes::WORKSPACE),
                    ];
                }

                public function rolePresetGrants(): array
                {
                    return [];
                }
            };

            try {
                (void) (new PermissionCatalogCompilationPass())->compile([$badKeyContributor], [
                    $badKeyContributor::class => [$case['domain']],
                ]);
                self::fail(sprintf('Expected invalid permission key error for "%s".', $case['key']));
            } catch (DomainProblem $problem) {
                self::assertSame('access.catalog_invalid_permission_key', $problem->errorCode);
            }
        }
    }

    public function test_rejects_grantable_infrastructure_permission(): void
    {
        $badWireContributor = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('wire.crm.access_evaluate', 'wire', 'Wire access', 'Infra only.', supportedScopes: PermissionScopes::WORKSPACE),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [];
            }

            /** @return array<string, array<string, mixed>> */
            public function permissionMetadata(): array
            {
                return [
                    'wire.crm.access_evaluate' => [
                        'grantable_to_custom_roles' => true,
                    ],
                ];
            }
        };

        try {
            (void) (new PermissionCatalogCompilationPass())->compile([$badWireContributor], [
                $badWireContributor::class => ['wire'],
            ]);
            self::fail('Expected infra permission not grantable error.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.catalog_infra_permission_not_grantable', $problem->errorCode);
        }
    }

    public function test_department_head_grants_never_exceed_scope_ceiling_and_rejects_overscoped_override(): void
    {
        $catalog = (new PermissionCatalogCompilationPass())->compile(
            [new AccessControlPermissionContributor()],
            ['Access' => ['access', 'wire', 'webhooks']],
        );

        $deptHead = $catalog->presets[CompiledPermissionCatalog::ARCHETYPE_DEPARTMENT_HEAD];
        $ceilingRank = DataScope::from($deptHead['scope_ceiling'])->rank();
        foreach ($deptHead['grants'] as $permKey => $grant) {
            self::assertLessThanOrEqual(
                $ceilingRank,
                DataScope::from($grant['data_scope'])->rank(),
                sprintf('Grant "%s" on system.department_head exceeded scope_ceiling.', $permKey),
            );
        }
        self::assertSame('own', $deptHead['grants']['access.catalog.view']['data_scope']);

        $overscopedContributor = new class implements PermissionCatalogContributor {
            public function permissions(): array
            {
                return [
                    new PermissionDefinition('sales.deal.view', 'sales', 'View deals', 'View deals.', supportedScopes: PermissionScopes::WORKSPACE),
                ];
            }

            public function rolePresetGrants(): array
            {
                return [
                    new RolePresetGrant('system_department_head', ['sales.deal.view']),
                ];
            }

            /** @return array<string, array<string, mixed>> */
            public function presetMetadata(): array
            {
                return [
                    'system_department_head' => [
                        'grants' => [
                            'sales.deal.view' => ['data_scope' => 'company'],
                        ],
                    ],
                ];
            }
        };

        try {
            (void) (new PermissionCatalogCompilationPass())->compile([$overscopedContributor], [
                $overscopedContributor::class => ['sales'],
            ]);
            self::fail('Expected scope ceiling violation error.');
        } catch (DomainProblem $problem) {
            self::assertSame('access.catalog_scope_exceeds_ceiling', $problem->errorCode);
        }
    }
}
