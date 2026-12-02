<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FilesystemIterator;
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
use PHPStan\Rules\Rule;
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
}
