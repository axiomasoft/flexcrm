<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Tests\Unit;

use FlexChassis\Runtime\Operations\ManifestCompiler;
use FlexCrm\Modules\VerticalHost\Domain\VerticalManifestValidator;
use FlexCrm\Modules\VerticalHost\Infrastructure\Packman\CompiledVerticalRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

$repoRoot = dirname(__DIR__, 5);
require_once $repoRoot.'/packages/kernel/src/Json/JsonObject.php';
require_once $repoRoot.'/packages/kernel/src/Json/DuplicateJsonKeyException.php';
require_once $repoRoot.'/packages/kernel/src/Json/StreamingJsonLexer.php';
require_once $repoRoot.'/packages/kernel/src/Json/JcsCanonicalizer.php';
require_once $repoRoot.'/packages/kernel/src/Json/JcsDigest.php';
require_once $repoRoot.'/packages/runtime/src/Operations/BoundarySchemaPolicy.php';
require_once $repoRoot.'/packages/runtime/src/Operations/RecursiveBoundarySchemaValidator.php';
require_once $repoRoot.'/packages/runtime/src/Operations/ManifestCompiler.php';
require_once $repoRoot.'/packages/sdk/src/Verticals/VerticalModule.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Domain/Contracts/VerticalRegistry.php';
require_once $repoRoot.'/modules/crm/VerticalHost/src/Infrastructure/Packman/CompiledVerticalRegistry.php';

final class ManifestSchemaV2ValidationTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().'/flexcrm-e91-manifests-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->tempDir, 0700, true));
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.'/*') ?: [] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    #[Test]
    public function constructionLegacySchemaAcceptsPublishedAndPreviouslySupportedNames(): void
    {
        $root = dirname(__DIR__, 5);
        $published = json_decode((string) file_get_contents($root.'/modules/verticals/Construction/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $previous = $published;
        $previous['feature_flags'] = ['vert.construction.feature'];
        $previous['quota_metrics'] = ['vert.construction.limit'];
        $previous['mcp_tools'] = ['construction.list_objects'];

        // The shared schema calls the CRM cell "crm", while the v1 CRM schema calls it "crm-core".
        // Omit that optional legacy spelling when testing the shared identifier grammar.
        unset($published['owner_cell'], $previous['owner_cell']);
        foreach (['crm', '_shared'] as $directory) {
            $validator = new VerticalManifestValidator((string) file_get_contents($root.'/contracts/'.$directory.'/vertical-manifest.schema.json'));
            self::assertSame('construction', $validator->validate($published)->slug);
            self::assertSame('construction', $validator->validate($previous)->slug);
        }
    }

    #[Test]
    #[DataProvider('invalidLegacyNames')]
    public function constructionLegacyNamespacesRejectForeignAndMalformedNames(string $field, string $value): void
    {
        $root = dirname(__DIR__, 5);
        $manifest = json_decode((string) file_get_contents($root.'/modules/verticals/Construction/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest[$field] = [$value];
        $validator = new VerticalManifestValidator((string) file_get_contents($root.'/contracts/crm/vertical-manifest.schema.json'));
        $this->expectException(InvalidArgumentException::class);
        $validator->validate($manifest);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidLegacyNames(): array
    {
        return [
            'foreign features' => ['feature_flags', 'sales.core.enabled'],
            'foreign legacy quota' => ['quota_metrics', 'vert.sales.objects.limit'],
            'empty nested segment' => ['quota_metrics', 'construction..limit'],
            'foreign tool' => ['mcp_tools', 'constructionx_list_objects'],
            'nested tool' => ['mcp_tools', 'construction.list.objects'],
        ];
    }

    #[Test]
    public function acceptsValidTier1Tier2Tier3Manifests(): void
    {
        $compiler = new ManifestCompiler();

        $tier1Blueprint = $this->validTier1BlueprintManifest();
        $tier2Native = $this->validTier2NativeVerticalManifest();
        $tier3Sibling = $this->validTier3ExternalManifest('first_party_sibling', 'axiomasoft.aifina', 'aifina', 'app:accounting', 'aifina');
        $tier3Partner = $this->validTier3ExternalManifest('verified_partner', 'partner_co.logistics_sync', 'logistics_sync', 'app:logistics_sync', 'ext_logistics');

        $cachePath = $this->tempDir.'/verticals.php';
        $compiled = $compiler->compileVerticalManifests(
            [$tier1Blueprint, $tier2Native, $tier3Sibling, $tier3Partner],
            $cachePath,
        );

        self::assertSame('2.0', $compiled['schema_version']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $compiled['registry_jcs_sha256']);
        self::assertCount(4, $compiled['apps']);
        self::assertFileExists($cachePath);

        $registry = CompiledVerticalRegistry::fromCacheFile($cachePath);
        self::assertCount(4, $registry->allManifests());
        self::assertNotNull($registry->findManifestBySlug('construction'));
        self::assertNotNull($registry->findManifestBySlug('aifina'));
        self::assertNotNull($registry->findManifestBySlug('logistics_sync'));
        self::assertNotNull($registry->findManifestBySlug('service_desk_pack'));
    }

    #[Test]
    public function rejectsOwnerBypassOrDottedMcpNamesOrRuntimeDdl(): void
    {
        $compiler = new ManifestCompiler();

        // 1. owner_bypass_forbidden: false
        $ownerBypass = $this->validTier2NativeVerticalManifest();
        $ownerBypass['licensing']['owner_bypass_forbidden'] = false;
        $this->assertManifestRejected($compiler, $ownerBypass, 'owner_bypass_forbidden');

        // 2. Dotted MCP tool name (`sales.move_stage`)
        $dottedMcp = $this->validTier2NativeVerticalManifest();
        $dottedMcp['operations']['mcp_tools'][0]['name'] = 'sales.move_stage';
        $this->assertManifestRejected($compiler, $dottedMcp, 'pattern');

        // 3. zero_runtime_ddl: false
        $runtimeDdl = $this->validTier2NativeVerticalManifest();
        $runtimeDdl['database']['zero_runtime_ddl'] = false;
        $this->assertManifestRejected($compiler, $runtimeDdl, 'zero_runtime_ddl');

        // 4. Schema without `vert_` prefix
        $badSchema = $this->validTier2NativeVerticalManifest();
        $badSchema['database']['schema_name'] = 'construction_custom';
        $this->assertManifestRejected($compiler, $badSchema, 'schema_name');

        // 5. type_key with `cns_` prefix leakage
        $cnsPrefixType = $this->validTier2NativeVerticalManifest();
        $cnsPrefixType['entity_types'][0]['type_key'] = 'cns_site.object';
        $this->assertManifestRejected($compiler, $cnsPrefixType, 'type_key');

        $cnsEntityPart = $this->validTier2NativeVerticalManifest();
        $cnsEntityPart['entity_types'][0]['type_key'] = 'construction.cns_site';
        $this->assertManifestRejected($compiler, $cnsEntityPart, 'type_key');

        // 6. Cross-manifest collision detection
        $duplicateA = $this->validTier2NativeVerticalManifest();
        $duplicateB = $this->validTier2NativeVerticalManifest();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('collision');
        $_unused = $compiler->compileVerticalManifests([$duplicateA, $duplicateB]);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function assertManifestRejected(ManifestCompiler $compiler, array $manifest, string $expectedSubstr): void
    {
        try {
            $_res = $compiler->validateAppManifestV2($manifest);
            self::fail('Expected InvalidArgumentException containing: '.$expectedSubstr);
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsStringIgnoringCase($expectedSubstr, $e->getMessage());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validTier1BlueprintManifest(): array
    {
        return [
            'manifest_schema_version' => '2.0',
            'app_code' => 'axiomasoft.service_desk_pack',
            'slug' => 'service_desk_pack',
            'version' => '1.0.0',
            'delivery_tier' => 'blueprint_pack',
            'trust_tier' => 'first_party_native',
            'tariff_slot' => 'plan:base',
            'companion_external_slot' => null,
            'rest_prefix' => null,
            'display' => [
                'title_i18n_key' => 'apps.service_desk.title',
                'category' => 'services',
                'icon' => 'life-buoy',
            ],
            'licensing' => [
                'mode' => 'included_in_tariff',
                'min_seats' => 1,
                'grace_period_days' => 14,
                'owner_bypass_forbidden' => true,
            ],
            'database' => null,
            'php_entrypoints' => null,
            'permissions' => [
                'requires_app_seat' => false,
                'catalog' => [
                    [
                        'key' => 'service_desk_pack.ticket.read',
                        'scope_support' => ['company'],
                        'fls_fields' => [],
                    ],
                ],
                'role_presets' => [],
            ],
            'entity_types' => [
                [
                    'type_key' => 'service_desk_pack.ticket',
                    'acl_authority_permission' => 'service_desk_pack.ticket.read',
                    'drive_profile' => null,
                    'discussion_profile' => null,
                    'privacy_retention' => [
                        'erasure_strategy' => 'cascade_delete',
                        'statutory_retention_days' => 0,
                    ],
                ],
            ],
            'operations' => [
                'mcp_protocol_revision' => '2026-03-26',
                'mcp_tools' => [],
            ],
            'blueprint_pack' => [
                'smart_processes' => ['ticket_pipeline'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validTier2NativeVerticalManifest(): array
    {
        return [
            'manifest_schema_version' => '2.0',
            'app_code' => 'axiomasoft.construction',
            'slug' => 'construction',
            'version' => '2.1.0',
            'delivery_tier' => 'native_vertical',
            'trust_tier' => 'first_party_native',
            'tariff_slot' => 'app:construction',
            'companion_external_slot' => 'app:construction_external',
            'rest_prefix' => '/api/v1/apps/construction',
            'display' => [
                'title_i18n_key' => 'apps.construction.title',
                'category' => 'construction',
                'icon' => 'hard-hat',
            ],
            'licensing' => [
                'mode' => 'per_seat_subset',
                'min_seats' => 1,
                'grace_period_days' => 14,
                'owner_bypass_forbidden' => true,
            ],
            'database' => [
                'schema_name' => 'vert_construction',
                'schema_set_name' => 'vert-construction',
                'table_prefix' => 'cns_',
                'rls_posture' => 'enable_force_rls_4_permissive_4_restrictive',
                'zero_runtime_ddl' => true,
                'required_pg_extensions' => ['ltree'],
            ],
            'php_entrypoints' => [
                'module_class' => 'FlexCrm\\Verticals\\Construction\\ConstructionModule',
                'packman_adapter_class' => 'FlexCrm\\Modules\\VerticalHost\\Infrastructure\\Packman\\PackmanVerticalAdapter',
                'composition_over_inheritance' => true,
            ],
            'permissions' => [
                'requires_app_seat' => true,
                'catalog' => [
                    [
                        'key' => 'construction.site.view',
                        'scope_support' => ['company', 'assigned_object'],
                        'fls_fields' => ['internal_cost_cap_minor'],
                    ],
                ],
                'role_presets' => [
                    [
                        'key' => 'construction.pto_engineer',
                        'seat_kind' => 'internal_crm_user',
                        'grants' => ['construction.site.view'],
                    ],
                ],
            ],
            'entity_types' => [
                [
                    'type_key' => 'construction.site',
                    'acl_authority_permission' => 'construction.site.view',
                    'drive_profile' => ['profile_code' => 'entity_drive'],
                    'discussion_profile' => ['allow_redacted_badge_without_seat' => true],
                    'privacy_retention' => [
                        'erasure_strategy' => 'immutable_statutory_hold',
                        'statutory_retention_days' => 1825,
                    ],
                ],
            ],
            'operations' => [
                'mcp_protocol_revision' => '2026-03-26',
                'mcp_tools' => [
                    [
                        'name' => 'construction_list_sites',
                        'required_permission' => 'construction.site.view',
                        'read_only' => true,
                        'destructive' => false,
                        'idempotent' => true,
                        'boundary_free_w9' => true,
                        'ui_resource_uri' => null,
                    ],
                ],
            ],
            'placements' => [
                [
                    'placement_code' => 'construction_deal_sites_tab',
                    'slot' => 'entity.card.tab',
                    'i18n_title_key' => 'apps.construction.tab.sites',
                    'priority' => 30,
                    'target_filter' => ['entity_types' => ['sales.deal']],
                    'access_gate' => [
                        'require_app_seat' => true,
                        'required_capabilities' => ['construction.site.view'],
                    ],
                    'render_mode' => 'declarative_sdui',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validTier3ExternalManifest(
        string $trustTier,
        string $appCode,
        string $slug,
        string $tariffSlot,
        string $mcpNamespace,
    ): array {
        $permKey = $slug.'.ledger.read';
        $toolName = $slug.'_get_balance';

        return [
            'manifest_schema_version' => '2.0',
            'app_code' => $appCode,
            'slug' => $slug,
            'version' => '2.4.0',
            'delivery_tier' => 'external_app',
            'trust_tier' => $trustTier,
            'tariff_slot' => $tariffSlot,
            'companion_external_slot' => null,
            'rest_prefix' => null,
            'display' => [
                'title_i18n_key' => 'apps.'.$slug.'.title',
                'category' => 'finance_accounting',
                'icon' => 'landmark',
            ],
            'licensing' => [
                'mode' => 'hybrid_base_plus_seats',
                'min_seats' => 1,
                'grace_period_days' => 14,
                'owner_bypass_forbidden' => true,
            ],
            'database' => null,
            'php_entrypoints' => null,
            'permissions' => [
                'requires_app_seat' => true,
                'catalog' => [
                    [
                        'key' => $permKey,
                        'scope_support' => ['company'],
                        'fls_fields' => ['balance_minor'],
                    ],
                ],
                'role_presets' => [],
            ],
            'entity_types' => [
                [
                    'type_key' => $slug.'.invoice',
                    'acl_authority_permission' => $permKey,
                    'drive_profile' => null,
                    'discussion_profile' => null,
                    'privacy_retention' => [
                        'erasure_strategy' => 'immutable_statutory_hold',
                        'statutory_retention_days' => 1825,
                    ],
                ],
            ],
            'operations' => [
                'mcp_protocol_revision' => '2026-03-26',
                'mcp_tools' => [],
            ],
            'external_runtime' => [
                'auth_strategy' => 'mtls_hmac_proxyma',
                'webhook_endpoint_profile' => $slug.'_webhook',
                'pii_policy' => 'certified_ru_processor_dpa',
                'external_mcp' => [
                    'transport' => 'streamable_http',
                    'endpoint_url' => 'https://'.str_replace('_', '-', $slug).'.internal.flex1.ru/mcp',
                    'resource_indicator' => 'https://'.str_replace('_', '-', $slug).'.internal.flex1.ru',
                    'namespace_prefix' => $mcpNamespace,
                    'pinned_tools' => [
                        [
                            'name' => $toolName,
                            'schema_sha256' => str_repeat('a', 64),
                            'declared_read_only' => true,
                            'effective_hitl_policy' => 'auto_read_only_verified',
                        ],
                    ],
                ],
            ],
        ];
    }
}
