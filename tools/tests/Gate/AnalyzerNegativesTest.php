<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bin/workspace';

use function FlexCrm\Gate\json;
use function FlexCrm\Gate\run;

use const FlexCrm\Gate\ROOT;

final class AnalyzerNegativesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/flexcrm-analysis-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->root, 0700));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    public static function violations(): iterable
    {
        yield 'Wire in transaction' => ['W4 I/O in transaction', <<<'FIXTURE'
            <?php
            final class WireClient { public static function call(): void {} }
            final class DB { public static function transaction(callable $callback): void {} }
            DB::transaction(static fn () => WireClient::call());
            FIXTURE];
        yield 'AzGuard in transaction' => ['W10 AzGuard call in transaction', <<<'FIXTURE'
            <?php
            final class AzGuard { public function authorize(): void {} }
            final class DB { public static function transaction(callable $callback): void {} }
            function create(AzGuard $guard): void {
                DB::transaction(static function () use ($guard): void { $guard->authorize(); });
            }
            FIXTURE];
        yield 'nested MCP boundary DTO' => ['W9 Forbidden MCP boundary', <<<'FIXTURE'
            <?php
            final readonly class FilterData {
                public function __construct(public string $Company_ID, public float $amount) {}
            }
            final readonly class UpdateMcpInput {
                public function __construct(public FilterData $data) {}
            }
            FIXTURE];
        yield 'tenant migration without FORCE' => ['W12 org.new_table lacks FORCE', <<<'FIXTURE'
            <?php
            function up(): string {
                return 'CREATE TABLE org.new_table (id integer); ALTER TABLE org.new_table ENABLE ROW LEVEL SECURITY;';
            }
            FIXTURE];
        yield 'schema owner missing' => ['W11 Unowned or unresolved table', <<<'FIXTURE'
            <?php
            final class DB { public static function table(string $name): void {} }
            DB::table('files.some_table');
            FIXTURE];
    }

    #[DataProvider('violations')]
    public function testCollectorRejectsViolationWithoutOverwritingFacts(string $message, string $source): void
    {
        $bin = getenv('FLEXCRM_PHPSTAN_BIN') ?: (is_file(ROOT.'/tools/vendor/bin/phpstan') ? ROOT.'/tools/vendor/bin/phpstan' : ROOT.'/vendor/bin/phpstan');
        self::assertFileExists($bin);
        $status = $this->root.'/status.json';
        $facts = $this->root.'/crm.json';
        file_put_contents($facts, 'previous valid facts');
        mkdir($this->root.'/database/migrations', 0700, true);
        $fixture = $this->root.'/database/migrations/Fixture.php';
        file_put_contents($fixture, $source);
        $arguments = [$bin, 'analyse', '--debug', '--no-progress', '--level=0', '--error-format=astfacts',
            '--autoload-file='.ROOT.'/tools/phpstan/Rules/ExportAstFactsRule.php', '-c', ROOT.'/tools/phpstan/ast-facts.neon', $fixture];
        $output = $this->root.'/diagnostics';
        $process = proc_open(array_merge([PHP_BINARY, '-d', 'opcache.enable_cli=0', '-d', 'opcache.file_cache_read_only=0'], $arguments), [
            0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'w'], 2 => ['file', $output.'.err', 'w'],
        ], $pipes, ROOT, array_replace(getenv(), ['FLEXCRM_AST_STATUS' => $status,
            'FLEXCRM_AST_CELL' => 'crm', 'FLEXCRM_AST_OUT_DIR' => $this->root]));
        self::assertIsResource($process);
        self::assertSame(1, proc_close($process), file_get_contents($output.'.err'));
        self::assertStringContainsString($message, file_get_contents($output));
        self::assertSame('partial', json($status)['coverage']['status']);
        self::assertSame('previous valid facts', file_get_contents($facts));
        if (str_starts_with($message, 'W9')) {
            self::assertStringContainsString('Company_ID', file_get_contents($output));
            self::assertStringContainsString('float', file_get_contents($output));
        }
    }

    public function testCentralMigrationTableAccessRequiresCanonicalPathAndCentralOwner(): void
    {
        require_once ROOT.'/tools/phpstan/Rules/ExportAstFactsRule.php';
        $rule = new \FlexCrm\Analysis\ExportAstFactsRule();
        $repo = realpath(ROOT);
        self::assertIsString($repo);
        $migration = 'apps/central/database/migrations/2026_01_01_000001_create_control_plane_provisioning_and_identity_tables.php';
        $controlPlane = json(ROOT.'/architecture/manifests/data-ownership.json')['planes']['control_plane'];
        $modules = array_column(\FlexCrm\Gate\modules(), null, 'id');
        array_push($controlPlane['migration_table_access'][$migration], 'files.fs_versions', 'identity.unregistered', 'cp_identities');
        $tables = $rule->centralMigrationTables($repo.'/'.$migration, $repo, $controlPlane, $modules);
        self::assertArrayHasKey('identity.cp_identities', $tables['central']);
        self::assertArrayHasKey('provisioning.cp_accounts', $tables['central']);
        self::assertArrayNotHasKey('provisioning.tenant_pg_clusters', $tables['central']);
        self::assertArrayNotHasKey('files.fs_versions', $tables['central']);
        self::assertArrayNotHasKey('identity.unregistered', $tables['central']);
        self::assertArrayNotHasKey('cp_identities', $tables['central']);

        mkdir(dirname($this->root.'/'.$migration), 0700, true);
        copy(ROOT.'/'.$migration, $this->root.'/'.$migration);
        self::assertSame([], $rule->centralMigrationTables($this->root.'/'.$migration, $repo, $controlPlane, $modules));
    }

    /** @return array{string, string} */
    private function deptracFixture(): array
    {
        $bin = getenv('FLEXCRM_DEPTRAC_BIN') ?: (is_file(ROOT.'/tools/vendor/bin/deptrac') ? ROOT.'/tools/vendor/bin/deptrac' : ROOT.'/vendor/bin/deptrac');
        self::assertFileExists($bin);
        $config = $this->root.'/deptrac.yaml';
        $layersYaml = str_replace('../../modules', './modules', file_get_contents(ROOT.'/tools/deptrac/layers.yaml'));
        $layersYaml = (string) preg_replace('/^  paths:\n(?:\s+- [^\n]+\n)+/m', "  paths:\n    - ./modules\n", $layersYaml);
        file_put_contents($config, $layersYaml);
        mkdir($this->root.'/modules');
        return [$bin, $config];
    }

    public function testDeptracRejectsContractsImportingDomainAndVendorTypes(): void
    {
        [$bin, $config] = $this->deptracFixture();
        file_put_contents($this->root.'/modules/Fixture.php', <<<'FIXTURE'
            <?php
            namespace FlexCrm\Modules\Crm\Domain {
                final class Aggregate {}
            }
            namespace Vaulter\Documents {
                final class FileRecord {}
            }
            namespace FlexCrm\Modules\Crm\Contracts {
                interface BadPort {
                    public function leak(\FlexCrm\Modules\Crm\Domain\Aggregate $aggregate): \Vaulter\Documents\FileRecord;
                }
            }
            FIXTURE);
        [$code, $out] = run([PHP_BINARY, '-d', 'error_reporting=E_ALL&~E_DEPRECATED', $bin, 'analyse', '--config-file='.$config, '--no-progress', '--formatter=json'], $this->root);
        self::assertSame(1, $code, $out);
        self::assertMatchesRegularExpression('/"Violations"\s*:\s*2\b/i', $out);
        self::assertStringContainsString('Contracts', $out);
    }

    public function testDeptracRejectsAPartialReportWhenAFileCannotBeParsed(): void
    {
        [$bin, $config] = $this->deptracFixture();
        $check = [PHP_BINARY, ROOT.'/tools/bin/workspace', 'deptrac-check', '--binary='.$bin, '--config='.$config];
        file_put_contents($this->root.'/modules/Value.php', '<?php namespace FlexCrm\Modules\Crm\Domain; final class Value {}');
        [$code, $out] = run($check);
        self::assertSame(0, $code, $out);
        self::assertSame(0, json_decode($out, true, flags: JSON_THROW_ON_ERROR)['Errors']);

        file_put_contents($this->root.'/modules/Broken.php', '<?php final class Broken {');
        [$code, $out] = run($check);
        self::assertSame(1, $code, $out);
        self::assertStringContainsString('Syntax Error on File', $out);
    }
}
