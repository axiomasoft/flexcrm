<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FilesystemIterator;
use FlexCrm\Analysis\AstFactsErrorFormatter;
use FlexCrm\Analysis\AzGuardPermissionCollector;
use FlexCrm\Analysis\CallEdgeCollector;
use FlexCrm\Analysis\CapabilityUseCollector;
use FlexCrm\Analysis\ContainerPortBindingCollector;
use FlexCrm\Analysis\ExportAstFactsRule;
use FlexCrm\Analysis\ManifestPathResolver;
use FlexCrm\Analysis\ManifestsResultCacheMetaExtension;
use FlexCrm\Analysis\McpToolBindingCollector;
use FlexCrm\Analysis\RlsMigrationCollector;
use FlexCrm\Analysis\SqlTableAccessCollector;
use FlexCrm\Analysis\TariffGateCollector;
use FlexCrm\Analysis\WireHandlerBindingCollector;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\FileRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Testing\RuleTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Verifies all 9 AST collectors, `ManifestPathResolver` (2-level & 1-level modules),
 * `ManifestsResultCacheMetaExtension`, strict `ExportAstFactsRule::ownsTableStrict()`,
 * and the PHPStan Issue #15659 export guard (`isOnlyFilesAnalysis` & missing-cell rejection).
 *
 * @extends RuleTestCase<Rule<CollectedDataNode>>
 */
final class AstCollectorsParityTest extends RuleTestCase
{
    /** @var array<string, array<string, list<mixed>>> */
    private array $capturedData = [];
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->capturedData = [];
        $this->tempDir = sys_get_temp_dir().'/flexcrm-ast-collectors-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->tempDir, 0700, true));
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->tempDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    /**
     * @return array<Collector<Node, mixed>>
     */
    protected function getCollectors(): array
    {
        return [
            new CallEdgeCollector(),
            new SqlTableAccessCollector(),
            new RlsMigrationCollector(),
            new McpToolBindingCollector(),
            new TariffGateCollector(),
            new AzGuardPermissionCollector(),
            new CapabilityUseCollector(),
            new ContainerPortBindingCollector($this->createReflectionProvider()),
            new WireHandlerBindingCollector(),
        ];
    }

    protected function getRule(): Rule
    {
        $captured = &$this->capturedData;

        return new class($captured) implements Rule {
            /** @var array<string, array<string, list<mixed>>> */
            private array $sink;

            /** @param array<string, array<string, list<mixed>>> $sink */
            public function __construct(array &$sink)
            {
                $this->sink = &$sink;
            }

            public function getNodeType(): string
            {
                return CollectedDataNode::class;
            }

            public function processNode(Node $node, Scope $scope): array
            {
                foreach (array_keys(ExportAstFactsRule::COLLECTORS) as $collectorClass) {
                    $this->sink[$collectorClass] = $node->get($collectorClass);
                }

                return [];
            }
        };
    }

    private function writeFixture(string $relPath, string $phpCode): string
    {
        $full = $this->tempDir.'/'.ltrim($relPath, '/');
        $dir = dirname($full);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($full, $phpCode);

        return $full;
    }

    public function test_all_9_collectors_extract_expected_ast_facts_on_2_level_and_1_level_modules(): void
    {
        $salesAction = $this->writeFixture('modules/crm/Sales/src/Application/Actions/MoveDealStageAction.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Application\Actions;

            use FlexCrm\Sdk\Attributes\ExposeMcp;
            use FlexCrm\Sdk\Attributes\ExposeWire;
            use FlexCrm\Sdk\Attributes\RequiresEntitlement;
            use FlexCrm\Sdk\Attributes\RequiresPermission;

            #[\Attribute]
            final class ProvidesCapability { public function __construct(public string $capability) {} }
            #[\Attribute]
            final class CoversCapability { public function __construct(public string $capability, public string $mode) {} }
            #[\Attribute]
            final class RequiresTariffFeature { public function __construct(public string $featureKey) {} }

            final class DB {
                public static function select(string $sql): array { return []; }
                public static function transaction(callable $fn): void { $fn(); }
            }

            #[ExposeMcp(name: 'sales_move_deal_stage', description: 'Move deal stage', idempotentHint: true)]
            #[ExposeWire(path: '/internal/v1/sales/deals/move-stage', allowedCallers: ['crm', 'ai'], mutation: true)]
            #[RequiresPermission(permissionKey: 'sales.deal.move_stage')]
            #[RequiresEntitlement(featureKey: 'sales.deals.limit', appSlot: 'plan:base')]
            #[RequiresTariffFeature('sales.deals.limit')]
            #[ProvidesCapability('wire.crm.sales')]
            #[CoversCapability(capability: 'wire.crm.sales', mode: 'LIVE')]
            final class MoveDealStageAction
            {
                public function execute(\PDO $pdo): void
                {
                    DB::select('SELECT id FROM sales.deals JOIN sales.stages ON stages.id = deals.stage_id');
                    $pdo->prepare('UPDATE sales.deals SET stage_id = :stage WHERE id = :id');
                    DB::transaction(static function () use ($pdo): void {
                        $pdo->exec('INSERT INTO sales.activities (id) VALUES (1)');
                    });
                }
            }
            PHP);

        $rlsSchema = $this->writeFixture('modules/audit/src/Infrastructure/AuditSchema.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Audit\Infrastructure;

            final class AuditSchema
            {
                public static function install(): array
                {
                    return [
                        'CREATE TABLE audit.audit_log (id uuid); ALTER TABLE audit.audit_log ENABLE ROW LEVEL SECURITY; ALTER TABLE audit.audit_log FORCE ROW LEVEL SECURITY;',
                        'ALTER TABLE audit.legacy_tmp DISABLE ROW LEVEL SECURITY; ALTER ROLE bad_role BYPASSRLS;',
                    ];
                }
            }
            PHP);

        $provider = $this->writeFixture('modules/crm/Sales/src/Infrastructure/SalesBindings.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Infrastructure;

            interface DealRepo {}
            final class PgDealRepo implements DealRepo {
                public ?string $tenantId = null;
            }
            final class Container {
                public function singleton(string $abstract, mixed $concrete): void {}
            }
            final class SalesBindings {
                public function register(Container $app): void {
                    $app->singleton(DealRepo::class, static fn (): PgDealRepo => new PgDealRepo());
                }
            }
            PHP);

        $errors = $this->gatherAnalyserErrors([$salesAction, $rlsSchema, $provider]);
        self::assertSame([], $errors);
        self::assertCount(9, ExportAstFactsRule::COLLECTORS);

        // 1. CallEdgeCollector (2-level modules/crm/Sales + file_seen marker)
        $callFacts = $this->capturedData[CallEdgeCollector::class][$salesAction] ?? [];
        self::assertNotEmpty($callFacts);
        $owners = array_unique(array_filter(array_column($callFacts, 'owner'), 'is_string'));
        self::assertContains('Sales', $owners);
        $kinds = array_column($callFacts, 'kind');
        self::assertContains('file_seen', $kinds);
        self::assertContains('transaction', $kinds);

        // 2. SqlTableAccessCollector (DB::select + PDO::prepare + PDO::exec)
        $sqlFacts = $this->capturedData[SqlTableAccessCollector::class][$salesAction] ?? [];
        self::assertGreaterThanOrEqual(3, count($sqlFacts));
        $allExtractedTables = [];
        foreach ($sqlFacts as $sf) {
            self::assertFalse($sf['dynamic_sql_unverifiable']);
            foreach ($sf['tables'] ?? [] as $t) {
                $allExtractedTables[] = ($t['schema'] !== null ? $t['schema'].'.' : '').$t['table'].':'.$t['access'];
            }
        }
        self::assertContains('sales.deals:READ', $allExtractedTables);
        self::assertContains('sales.stages:READ', $allExtractedTables);
        self::assertContains('sales.deals:WRITE', $allExtractedTables);
        self::assertContains('sales.activities:WRITE', $allExtractedTables);

        // 3. RlsMigrationCollector (AuditSchema::install ENABLE/FORCE + DISABLE/BYPASSRLS)
        $rlsFacts = $this->capturedData[RlsMigrationCollector::class][$rlsSchema] ?? [];
        self::assertNotEmpty($rlsFacts);
        $strengthenings = array_merge(...array_column($rlsFacts, 'strengthenings'));
        $weakenings = array_merge(...array_column($rlsFacts, 'weakenings'));
        self::assertContains('ENABLE_RLS', $strengthenings);
        self::assertContains('FORCE_RLS', $strengthenings);
        self::assertContains('DISABLE_RLS', $weakenings);
        self::assertContains('BYPASSRLS', $weakenings);

        // 4. McpToolBindingCollector (#[ExposeMcp] + JCS SHA-256 contract_hash)
        $mcpFacts = $this->capturedData[McpToolBindingCollector::class][$salesAction] ?? [];
        self::assertNotEmpty($mcpFacts);
        self::assertSame('sales_move_deal_stage', $mcpFacts[0]['tool']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $mcpFacts[0]['contract_hash']);

        // 5. TariffGateCollector (#[RequiresEntitlement] / #[RequiresTariffFeature])
        $tariffFacts = $this->capturedData[TariffGateCollector::class][$salesAction] ?? [];
        self::assertNotEmpty($tariffFacts);
        self::assertSame('sales.deals.limit', $tariffFacts[0]['key']);

        // 6. AzGuardPermissionCollector (#[RequiresPermission])
        $azFacts = $this->capturedData[AzGuardPermissionCollector::class][$salesAction] ?? [];
        self::assertNotEmpty($azFacts);
        self::assertContains('sales.deal.move_stage', $azFacts[0]['permissions'] ?? []);

        // 7. CapabilityUseCollector (#[ProvidesCapability] / #[CoversCapability])
        $capFacts = $this->capturedData[CapabilityUseCollector::class][$salesAction] ?? [];
        self::assertNotEmpty($capFacts);
        self::assertSame('wire.crm.sales', $capFacts[0]['key']);

        // 8. ContainerPortBindingCollector (factory closure + singleton mutable request state detection)
        $bindFacts = $this->capturedData[ContainerPortBindingCollector::class][$provider] ?? [];
        self::assertNotEmpty($bindFacts);
        self::assertSame('singleton', $bindFacts[0]['lifetime']);
        self::assertSame('FlexCrm\\Modules\\Sales\\Infrastructure\\PgDealRepo', $bindFacts[0]['implementation']);
        self::assertTrue($bindFacts[0]['mutable_request_state']);
        self::assertContains('tenantId', $bindFacts[0]['mutable_state_properties']);

        // 9. WireHandlerBindingCollector (#[ExposeWire])
        $wireFacts = $this->capturedData[WireHandlerBindingCollector::class][$salesAction] ?? [];
        self::assertNotEmpty($wireFacts);
        self::assertSame('/internal/v1/sales/deals/move-stage', $wireFacts[0]['route']);
        self::assertSame('wire', $wireFacts[0]['surface']);
    }

    public function test_owns_table_strict_and_manifest_path_resolver_and_cache_meta_extension(): void
    {
        // Strict ownership checks (E2.5 §5 #5)
        self::assertFalse(ExportAstFactsRule::ownsTableStrict('sys_saved_view', 'sys_saved'));
        self::assertTrue(ExportAstFactsRule::ownsTableStrict('sys_saved_view', 'sys_saved_view'));
        self::assertFalse(ExportAstFactsRule::ownsTableStrict('sys_saved_views', 'sys_saved_view'));
        self::assertTrue(ExportAstFactsRule::ownsTableStrict('sys_saved_view_scopes', 'sys_saved_view_'));
        self::assertTrue(ExportAstFactsRule::ownsTableStrict('tsk_tasks', 'tsk_'));

        // ManifestPathResolver longest-prefix handles both 2-level and 1-level modules
        $resolver = ManifestPathResolver::default();
        self::assertCount(6, $resolver->allCells());
        self::assertSame('Crm', $resolver->resolveOwnerByPath('modules/crm/Crm/src/Domain/Deal.php'));
        self::assertSame('Messenger', $resolver->resolveOwnerByPath('modules/messenger/src/Application/SendAction.php'));
        self::assertSame('Construction', $resolver->resolveOwnerByPath('modules/verticals/Construction/src/Domain/Obj.php'));
        self::assertSame('Sales', $resolver->resolveOwnerByPath('modules/crm/Sales/src/Application/Actions/MoveDealStageAction.php'));

        // ManifestsResultCacheMetaExtension produces deterministic 64-hex SHA-256
        $meta = new ManifestsResultCacheMetaExtension();
        $h1 = $meta->getHash();
        $h2 = $meta->getHash();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $h1);
        self::assertSame($h1, $h2);
    }

    public function test_registered_app_migration_checks_the_digest_cell_and_exact_table_ownership(): void
    {
        $rule = new ExportAstFactsRule();
        $root = ManifestPathResolver::default()->repoRoot();
        $path = 'apps/feed/database/migrations/2026_06_06_000001_create_audit_erasure_jobs_and_receipts_tables.php';
        $file = $root.'/'.$path;
        $entries = \FlexCrm\Gate\json($root.'/architecture/manifests/tenant-migrations.json')['migrations'];
        $entry = array_column($entries, null, 'path')[$path];
        $schemas = \FlexCrm\Gate\json($root.'/architecture/manifests/data-ownership.json')['planes']['tenant_plane']['schemas'];
        $modules = array_column(\FlexCrm\Gate\modules(), null, 'id');
        $tables = static fn (array $registered, array $owners): array => ExportAstFactsRule::registeredMigrationTables(
            $file, $root, [$path => $registered], $schemas, $owners,
        );
        $allowed = $tables([$entry], $modules)['feed'];
        self::assertArrayHasKey('audit.sys_erasure_jobs', $allowed);
        self::assertArrayHasKey('audit.sys_erasure_receipts', $allowed);
        self::assertArrayNotHasKey('audit.sys_erasure_unregistered', $allowed);
        self::assertArrayNotHasKey('feed.feed_stream_entries', $allowed);
        self::assertSame([], $tables([], $modules));
        self::assertSame([], $tables([$entry, $entry], $modules));
        self::assertSame([], $tables([array_replace($entry, ['cell' => 'crm'])], $modules));
        self::assertSame([], $tables([array_replace($entry, ['checksum_sha256' => str_repeat('0', 64)])], $modules));
        $modules['Audit']['cell'] = 'crm';
        self::assertSame([], $tables([$entry], $modules));

        $fact = static fn (string $cell, string $schema, string $table, string $access = 'READ'): array => ['cell' => $cell, 'tables' => [
            ['schema' => $schema, 'table' => $table, 'access' => $access],
        ]];
        $unregistered = $this->writeFixture($path, (string) file_get_contents($file));
        $directory = 'apps/crm/database/migrations/';
        $filename = '2026_12_03_000001_create_settings_schema.php';
        $historical = $root.'/'.$directory.$filename;
        $active = $root.'/'.$directory.'revisions/v2/'.$filename;
        $copy = $this->writeFixture($directory.'revisions/v2/'.$filename, (string) file_get_contents($active));
        $central = $root.'/apps/central/database/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php';
        $centralCopy = $this->writeFixture('apps/central/database/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php', (string) file_get_contents($central));
        $settings = $fact('crm', 'settings', 'setting_definitions', 'WRITE');

        $node = new CollectedDataNode([
            $file => [SqlTableAccessCollector::class => [
                $fact('feed', 'audit', 'sys_erasure_jobs'),
                $fact('crm', 'audit', 'sys_erasure_receipts'),
                $fact('feed', 'audit', 'sys_erasure_unregistered'),
            ]],
            $unregistered => [SqlTableAccessCollector::class => [$fact('feed', 'audit', 'sys_erasure_jobs')]],
            $historical => [SqlTableAccessCollector::class => [$settings, $fact('crm', 'access', 'acc_epoch_fence')]],
            $active => [SqlTableAccessCollector::class => [
                $settings,
                $fact('files', 'settings', 'setting_overrides', 'WRITE'),
                ['cell' => 'crm', 'dynamic_sql_unverifiable' => true],
            ]],
            $copy => [SqlTableAccessCollector::class => [$settings]],
            $central => [SqlTableAccessCollector::class => [
                $fact('central', 'identity', 'cp_identities'),
                $fact('crm', 'identity', 'cp_identities'),
            ]],
            $centralCopy => [SqlTableAccessCollector::class => [$fact('central', 'identity', 'cp_identities')]],
        ], onlyFiles: true);
        $errors = $rule->processNode($node, $this->createStub(Scope::class));
        self::assertEqualsCanonicalizing([
            [$file, 'W11 Unowned or unresolved table audit.sys_erasure_receipts'],
            [$file, 'W11 Unowned or unresolved table audit.sys_erasure_unregistered'],
            [$unregistered, 'W11 Unowned or unresolved table audit.sys_erasure_jobs'],
            [$historical, 'W11 Unowned or unresolved table access.acc_epoch_fence'],
            [$active, 'W11 Unowned or unresolved table settings.setting_overrides'],
            [$active, 'W11 Unowned or unresolved table <dynamic> (fail-closed dynamic SQL)'],
            [$copy, 'W11 Unowned or unresolved table settings.setting_definitions'],
            [$central, 'W11 Unowned or unresolved table identity.cp_identities'],
            [$centralCopy, 'W11 Unowned or unresolved table identity.cp_identities'],
        ], array_map(static function (RuleError $error): array {
            self::assertInstanceOf(FileRuleError::class, $error);

            return [$error->getFile(), $error->getMessage()];
        }, $errors));
    }

    public function test_tenant_migration_registry_changes_the_result_cache_key(): void
    {
        $registry = $this->writeFixture('architecture/manifests/tenant-migrations.json', '{"migrations":[]}');
        $cache = new ManifestsResultCacheMetaExtension($this->tempDir);
        $original = $cache->getHash();
        file_put_contents($registry, '{"migrations":[{"target_schemas":["audit"]}]}');
        self::assertNotSame($original, $cache->getHash());
    }

    public function test_mcp_contract_references_are_local_to_each_descriptor_schema(): void
    {
        $schema = [
            '$defs' => ['Item' => ['type' => 'string']],
            'properties' => ['item' => ['$ref' => '#/$defs/Item']],
        ];
        $tool = ['input_schema' => $schema, 'output_schema' => $schema];
        self::assertSame([], ExportAstFactsRule::mcpContractIssues($schema));
        self::assertSame([], ExportAstFactsRule::mcpContractIssues($tool));
        self::assertSame([], ExportAstFactsRule::mcpContractIssues([$tool]));
        self::assertSame([], ExportAstFactsRule::mcpContractIssues(['tools' => [$tool]]));

        unset($tool['output_schema']['$defs']);
        self::assertSame(['tools[0].output_schema: unresolved schema reference'], ExportAstFactsRule::mcpContractIssues([$tool]));
        $tool['output_schema']['$defs']['Item'] = ['properties' => ['tenant_id' => ['type' => 'string']]];
        self::assertSame(['tools[0].output_schema: tenant_id'], ExportAstFactsRule::mcpContractIssues([$tool]));
    }

    public function test_mcp_schema_distinguishes_property_names_from_reference_keywords(): void
    {
        $legacy = json_decode(
            file_get_contents(dirname(__DIR__, 3).'/contracts/_shared/mcp-tool-descriptor.legacy.schema.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame([], ExportAstFactsRule::mcpContractIssues($legacy));

        foreach (['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'] as $map) {
            $schema = [$map => ['$ref' => ['type' => 'string']]];
            self::assertSame([], ExportAstFactsRule::mcpContractIssues($schema));
            $schema[$map]['$ref'] = ['$ref' => 'https://example.invalid/schema'];
            self::assertSame(['non-local schema reference'], ExportAstFactsRule::mcpContractIssues($schema));
            $schema[$map]['$ref'] = ['properties' => ['tenant_id' => ['type' => 'string']]];
            self::assertSame(['tenant_id'], ExportAstFactsRule::mcpContractIssues($schema));
        }
        self::assertSame(['non-local schema reference'], ExportAstFactsRule::mcpContractIssues(['$ref' => null]));
    }

    public function test_negative_export_ast_facts_rule_refuses_export_on_only_files_or_missing_cell(): void
    {
        $allSix = ['central', 'crm', 'files', 'messenger', 'feed', 'ai'];
        $outDir = $this->tempDir.'/ast-out';
        mkdir($outDir, 0700, true);

        // 1. Partial analysis (isOnlyFilesAnalysis = true) -> MUST NOT export (PHPStan #15659)
        self::assertFalse(ExportAstFactsRule::shouldExportFacts(
            isOnlyFilesAnalysis: true,
            observedCells: $allSix,
            expectedCells: $allSix,
            exportEnvValue: '1',
        ));

        $partialNode = new CollectedDataNode([
            'apps/crm/app/A.php' => [
                CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'crm', 'line' => 1]],
            ],
        ], onlyFiles: true);
        self::assertFalse(ExportAstFactsRule::exportFactsIfPermitted($partialNode, $outDir, $allSix, '1'));
        self::assertSame([], glob($outDir.'/*.json') ?: []);

        // 2. Missing one of the 6 cells -> MUST NOT export
        $fiveCells = ['central', 'crm', 'files', 'messenger', 'feed'];
        self::assertFalse(ExportAstFactsRule::shouldExportFacts(
            isOnlyFilesAnalysis: false,
            observedCells: $fiveCells,
            expectedCells: $allSix,
            exportEnvValue: '1',
        ));

        $incompleteNode = new CollectedDataNode([
            'apps/central/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'central', 'line' => 1]]],
            'apps/crm/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'crm', 'line' => 1]]],
            'apps/files/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'files', 'line' => 1]]],
            'apps/messenger/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'messenger', 'line' => 1]]],
            'apps/feed/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'feed', 'line' => 1]]],
        ], onlyFiles: false);
        self::assertFalse(ExportAstFactsRule::exportFactsIfPermitted($incompleteNode, $outDir, $allSix, '1'));
        self::assertSame([], glob($outDir.'/*.json') ?: []);

        // 3. Missing FLEX_EXPORT_AST_FACTS=1 env flag -> MUST NOT export
        self::assertFalse(ExportAstFactsRule::shouldExportFacts(
            isOnlyFilesAnalysis: false,
            observedCells: $allSix,
            expectedCells: $allSix,
            exportEnvValue: '0',
        ));

        // 4. All 6 cells + full analysis + FLEX_EXPORT_AST_FACTS=1 -> exports all 6 JSON files
        $completeNode = new CollectedDataNode([
            'apps/central/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'central', 'line' => 1]]],
            'apps/crm/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'crm', 'line' => 1]]],
            'apps/files/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'files', 'line' => 1]]],
            'apps/messenger/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'messenger', 'line' => 1]]],
            'apps/feed/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'feed', 'line' => 1]]],
            'apps/ai/a.php' => [CallEdgeCollector::class => [['kind' => 'file_seen', 'cell' => 'ai', 'line' => 1]]],
        ], onlyFiles: false);
        self::assertTrue(ExportAstFactsRule::exportFactsIfPermitted($completeNode, $outDir, $allSix, '1'));
        self::assertCount(6, glob($outDir.'/*.json') ?: []);
    }

    public function test_tariff_gates_check_published_features_quotas_and_slots_at_their_actual_arguments(): void
    {
        $fixture = $this->writeFixture('modules/crm/Sales/src/Fixture.php', <<<'PHP'
            <?php
            namespace FlexCrm\Modules\Sales;
            use FlexChassis\Kernel\Entitlements\TariffGatePort;
            use FlexChassis\Kernel\Entitlements\RequiresEntitlement as KernelGate;
            use FlexCrm\Sdk\Attributes\RequiresEntitlement as Sku;

            #[Sku(featureKey: 'crm.core.enabled', quotaKey: 'crm.contacts.limit', appSlot: 'plan:base')]
            #[Sku(featureKey: 'sales.core.enabled', appSlot: 'app:invented')]
            #[KernelGate('org.holding_mode', 'app:construction')]
            class Consumer {
                public function check(TariffGatePort $gate, SignedTariffGate $seats): void {
                    $gate->requireFeature(featureKey: 'mcp.write.enabled', accountId: 'account-id');
                    $gate->hasFeature('account-id', 'app:hospitality');
                    $gate->requireFeature('account-id', 'ai.mcp_write.enabled');
                    $gate->limitFor('account-id', 'ai.agents.max');
                    $gate->limitFor(quotaKey: 'messenger.core.enabled', accountId: 'account-id');
                    $seats->requireAppSeat('account-id', 'actor-id', 'app:construction_external');
                    $seats->requireAppSeat(appSlot: 'crm.core.enabled', actorId: 'actor-id', accountId: 'account-id');
                    $seats->loadVerifiedSnapshot('account-id');
                }
            }
            final class SignedTariffGate {
                public function requireAppSeat(string $accountId, string $actorId, string $appSlot): void {}
                public function loadVerifiedSnapshot(string $accountId): void {}
            }
            PHP);

        self::assertSame([], $this->gatherAnalyserErrors([$fixture]));
        $facts = $this->capturedData[TariffGateCollector::class][$fixture];
        self::assertCount(10, $facts);
        self::assertSame('FlexCrm\\Modules\\Sales\\Consumer', $facts[0]['handler']);
        self::assertSame('check', $facts[3]['method']);
        $node = new CollectedDataNode([$fixture => [TariffGateCollector::class => $facts]], onlyFiles: true);
        $errors = (new ExportAstFactsRule())->processNode($node, $this->createStub(Scope::class));
        $messages = array_map(static fn ($error): string => $error->getMessage(), $errors);
        self::assertEqualsCanonicalizing([
            'W10 Invalid TariffGate key: sales.core.enabled',
            'W10 Invalid TariffGate key: app:invented',
            'W10 Invalid TariffGate key: ai.mcp_write.enabled',
            'W10 Invalid TariffGate key: messenger.core.enabled',
            'W10 Invalid TariffGate key: crm.core.enabled',
        ], $messages);
    }

    public function test_published_tariff_catalog_invalidates_cached_phpstan_facts(): void
    {
        $cache = new ManifestsResultCacheMetaExtension($this->tempDir);
        $missing = $cache->getHash();
        $file = $this->writeFixture('architecture/catalogs/tariff-catalog.v2.json', '{"components":[]}');
        $published = $cache->getHash();
        self::assertNotSame($missing, $published);
        file_put_contents($file, '{"components":[{"slot_key":"plan:base","editions":[]}]}');
        self::assertNotSame($published, $cache->getHash());
    }

    public function test_sql_collector_flags_unresolved_db_raw_and_ignores_builder_update_arrays(): void
    {
        $fixture = $this->writeFixture('modules/crm/Sales/src/Infrastructure/QueryRepo.php', <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace FlexCrm\Modules\Sales\Infrastructure;

            final class DB {
                public static function raw(string $value): string { return $value; }
                public static function table(string $table): QueryBuilder { return new QueryBuilder(); }
            }
            final class QueryBuilder {
                /** @param array<string, mixed> $values */
                public function update(array $values): int { return 0; }
                /** @param array<string, mixed> $values */
                public function insert(array $values): bool { return true; }
            }
            final class QueryRepo {
                public function run(string $dynamicSql): void {
                    DB::raw($dynamicSql);
                    DB::raw('COUNT(*)');
                    DB::table('sales.deals')->update(['status' => 'won']);
                    $payload = ['status' => 'lost'];
                    DB::table('sales.deals')->update($payload);
                    (new QueryBuilder())->insert(['id' => 1]);
                }
            }
            PHP);

        $errors = $this->gatherAnalyserErrors([$fixture]);
        self::assertSame([], $errors);

        $sqlFacts = $this->capturedData[SqlTableAccessCollector::class][$fixture] ?? [];
        $rawFacts = array_values(array_filter($sqlFacts, static fn (array $f): bool => str_ends_with((string) ($f['source'] ?? ''), '::raw')));
        self::assertCount(1, $rawFacts);
        self::assertTrue($rawFacts[0]['dynamic_sql_unverifiable']);
        self::assertSame('<dynamic>', $rawFacts[0]['table']);

        // Only DB::table('sales.deals') calls should appear; Builder::update/insert must NOT be treated as dynamic raw SQL
        $updateFacts = array_values(array_filter($sqlFacts, static fn (array $f): bool => str_ends_with((string) ($f['source'] ?? ''), '::update') || str_ends_with((string) ($f['source'] ?? ''), '::insert')));
        self::assertSame([], $updateFacts);
        foreach ($sqlFacts as $sf) {
            if (! str_ends_with((string) ($sf['source'] ?? ''), '::raw')) {
                self::assertFalse($sf['dynamic_sql_unverifiable']);
            }
        }
    }

    public function test_ast_facts_error_formatter_refuses_to_overwrite_existing_artifact_on_partial_analysis(): void
    {
        require_once __DIR__.'/../../bin/workspace';

        $outDir = $this->tempDir.'/ast-partial-out';
        mkdir($outDir, 0700, true);
        $committedFile = $outDir.'/crm.json';
        file_put_contents($committedFile, '{"sentinel":"keep"}');
        $statusFile = $this->tempDir.'/status.json';

        $prevEnv = [
            'FLEXCRM_AST_OUT_DIR' => getenv('FLEXCRM_AST_OUT_DIR'),
            'FLEXCRM_AST_CELL' => getenv('FLEXCRM_AST_CELL'),
            'FLEX_EXPORT_AST_FACTS' => getenv('FLEX_EXPORT_AST_FACTS'),
            'FLEXCRM_AST_STATUS' => getenv('FLEXCRM_AST_STATUS'),
        ];

        try {
            putenv('FLEXCRM_AST_OUT_DIR='.$outDir);
            putenv('FLEXCRM_AST_CELL=crm');
            putenv('FLEX_EXPORT_AST_FACTS=1');
            putenv('FLEXCRM_AST_STATUS='.$statusFile);

            $formatter = new AstFactsErrorFormatter(
                self::getContainer()->getByType(\PHPStan\Command\ErrorFormatter\TableErrorFormatter::class),
            );

            $singleFile = \FlexCrm\Gate\ROOT.'/apps/crm/bootstrap/app.php';
            $collected = [
                new \PHPStan\Collectors\CollectedData(
                    [['kind' => 'file_seen', 'owner' => null, 'cell' => 'crm', 'line' => 1]],
                    $singleFile,
                    CallEdgeCollector::class,
                ),
            ];

            $analysisResult = new \PHPStan\Command\AnalysisResult(
                fileSpecificErrors: [],
                notFileSpecificErrors: [],
                internalErrors: [],
                warnings: [],
                collectedData: $collected,
                defaultLevelUsed: false,
                projectConfigFile: null,
                savedResultCache: false,
                peakMemoryUsageBytes: 0,
                isResultCacheUsed: false,
                processedFiles: [$singleFile],
                resultCacheExisted: false,
                workerCount: 1,
                fixableIgnoredErrors: [],
            );

            $buffer = '';
            $output = new class($buffer) implements \PHPStan\Command\Output {
                public function __construct(private string &$buf) {}
                public function writeFormatted(string $message): void { $this->buf .= $message; }
                public function writeLineFormatted(string $message): void { $this->buf .= $message."\n"; }
                public function writeRaw(string $message): void { $this->buf .= $message; }
                public function getStyle(): \PHPStan\Command\OutputStyle { throw new \LogicException('Unused'); }
                public function isVerbose(): bool { return false; }
                public function isVeryVerbose(): bool { return false; }
                public function isDebug(): bool { return false; }
                public function isDecorated(): bool { return false; }
            };

            $exitCode = $formatter->formatErrors($analysisResult, $output);

            self::assertSame(1, $exitCode);
            self::assertSame('{"sentinel":"keep"}', file_get_contents($committedFile));
            $status = json_decode((string) file_get_contents($statusFile), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('partial', $status['coverage']['status']);
            self::assertStringContainsString('Partial AST analysis for crm', $buffer);
        } finally {
            foreach ($prevEnv as $key => $val) {
                putenv($val === false ? $key : $key.'='.$val);
            }
        }
    }
}
