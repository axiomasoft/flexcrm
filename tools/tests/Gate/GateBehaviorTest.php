<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bin/release-admit';
require_once __DIR__.'/../static-arch/run.php';
require_once __DIR__.'/../Unit/ReleaseAdmitAndGateReceiptTest.php';

use function FlexCrm\Gate\encoded;
use function FlexCrm\Gate\expectedSuites;
use function FlexCrm\Gate\json;
use function FlexCrm\Gate\run;
use function FlexCrm\Gate\scanNoMatches;
use function FlexCrm\Gate\writeJson;

use const FlexCrm\Gate\CELLS;
use const FlexCrm\Gate\ROOT;

final class GateBehaviorTest extends TestCase
{
    private string $temp;

    protected function setUp(): void
    {
        $this->temp = sys_get_temp_dir().'/flexcrm-gate-unit-'.bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->temp, 0700));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->temp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->temp);
    }

    private function cli(array $arguments, array $environment = [], ?string $cwd = null, string $interpreter = PHP_BINARY): array
    {
        $log = $this->temp.'/process.err';
        $process = proc_open(array_merge([$interpreter], $arguments), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'],
            2 => ['file', $log, 'w']], $pipes, $cwd ?? ROOT, array_replace(getenv(), $environment));
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), $output, file_get_contents($log)];
    }

    public function testSwarmProtocolSelfAuditDistinguishesAllScannerOutcomes(): void
    {
        $file = $this->temp.'/script';
        $scanner = ROOT.'/tools/tests/static-arch/run.php';
        file_put_contents($file, "set -euo pipefail\n");
        self::assertSame(1, scanNoMatches('forbidden', [$file]));
        self::assertSame(0, $this->cli([$scanner, '--self-audit', $file])[0]);
        foreach (['set '.'+e', '! '.'grep blocked config', 'php -'.'r '.chr(39).'assert'.'(true);'.chr(39)] as $line) {
            file_put_contents($file, $line."\n");
            self::assertSame(98, $this->cli([$scanner, '--self-audit', $file])[0], $line);
        }
        self::assertSame(98, $this->cli([$scanner, '--self-audit', $file, $file.'.missing'])[0]);
    }

    public function testLiveSuitesKeepEveryCanonicalSelectorWithItsCellAndIntegrationBootstrap(): void
    {
        $repo = realpath(ROOT);
        $canonical = new \DOMDocument();
        $canonical->load(ROOT.'/phpunit.xml');
        $root = new \DOMXPath($canonical);
        $cells = array_column(json(ROOT.'/architecture/manifests/cells.json')['cells'], null, 'app_path');
        foreach (['integration-packages', 'integration-modules', 'integration-tools', 'feature-apps'] as $name) {
            $expected = [];
            foreach ($root->query("/phpunit/testsuites/testsuite[@name='$name']/*") as $entry) {
                $expected[] = [$entry->nodeName, realpath(ROOT.'/'.trim($entry->textContent))];
            }
            $actual = [];
            foreach (\FlexCrm\Gate\liveSuiteConfigs($name, $this->temp) as $app => $config) {
                $cell = $cells[substr($app, strlen($repo) + 1)];
                $shard = new \DOMDocument();
                $shard->load($config);
                $xpath = new \DOMXPath($shard);
                self::assertSame($repo.'/tools/testing/integration-bootstrap.php', $shard->documentElement->getAttribute('bootstrap'));
                self::assertSame('true', $shard->documentElement->getAttribute('failOnEmptyTestSuite'));
                self::assertSame(0, $xpath->query('/phpunit/php/env[@name="CHASSIS_UNIT_TEST" or @name="TEST_SERVICE_PATH"]')->length);
                self::assertSame(1, $xpath->query('/phpunit/testsuites/testsuite')->length);
                foreach ($xpath->query("/phpunit/testsuites/testsuite[@name='$name']/*") as $entry) {
                    $path = $entry->textContent;
                    $actual[] = [$entry->nodeName, $path];
                    if ($name === 'integration-modules' || $name === 'feature-apps') {
                        self::assertTrue(array_any([$cell['app_path'], ...$cell['module_dirs']],
                            static fn (string $prefix): bool => str_starts_with($path, $repo.'/'.$prefix.'/')), $path);
                    }
                }
            }
            sort($expected);
            sort($actual);
            self::assertSame($expected, $actual, $name);
        }
    }

    public function testLiveSuiteRefusesAnUnownedDirectory(): void
    {
        mkdir($this->temp.'/architecture/manifests', 0700, true);
        mkdir($this->temp.'/unowned', 0700);
        writeJson($this->temp.'/architecture/manifests/cells.json', ['cells' => [['app_path' => 'apps/crm', 'module_dirs' => ['modules/crm']]]]);
        file_put_contents($this->temp.'/phpunit.xml', '<phpunit><php><env name="TEST_SERVICE_PATH" value="apps/crm"/></php>'
            .'<testsuites><testsuite name="feature-apps"><directory>unowned</directory></testsuite></testsuites></phpunit>');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Expected one cell for feature-apps selector: unowned');
        \FlexCrm\Gate\liveSuiteConfigs('feature-apps', $this->temp, $this->temp);
    }

    public function testLiveSuiteRunsOneWorkerOnTheConfiguredDatabaseAndReturnsItsStatus(): void
    {
        foreach (['architecture/manifests', 'tools/bin', 'apps/feed/vendor', 'apps/feed/tests/Feature'] as $directory) {
            mkdir($this->temp.'/'.$directory, 0700, true);
        }
        foreach (['workspace', 'suite'] as $script) {
            copy(ROOT.'/tools/bin/'.$script, $this->temp.'/tools/bin/'.$script);
        }
        touch($this->temp.'/apps/feed/vendor/autoload.php');
        writeJson($this->temp.'/apps/feed/service.json', ['id' => 'feed', 'db' => ['roles' => ['runtime' => 'feed_runtime']]]);
        writeJson($this->temp.'/architecture/manifests/cells.json', ['cells' => [['app_path' => 'apps/feed', 'module_dirs' => ['modules/feed']]]]);
        file_put_contents($this->temp.'/phpunit.xml', '<phpunit><php><env name="TEST_SERVICE_PATH" value="apps/feed"/></php>'
            .'<testsuites><testsuite name="feature-apps"><directory>apps/feed/tests/Feature</directory></testsuite></testsuites></phpunit>');
        $runner = $this->temp.'/runner.php';
        file_put_contents($runner, '<?php echo json_encode([$argv, getenv("DB_DATABASE")]); exit(37);');
        [$code, $out, $err] = $this->cli([$this->temp.'/tools/bin/suite', '--live-suite=feature-apps', '--out='.$this->temp, '--runner='.$runner],
            ['FLEXCRM_PROFILE' => 'm1-mvp', 'FLEXCRM_DB_PASSWORD_FEED_RUNTIME' => 'fixture', 'FLEXCRM_DB_ACCOUNT_DATABASE' => 'shared_fixture']);
        self::assertSame(37, $code, $err);
        [$arguments, $database] = json_decode(explode("\n", $out, 2)[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('--processes=1', $arguments);
        self::assertSame('shared_fixture', $database);
    }

    public function testLiveEnvironmentUsesTheCellLoginAndDatabaseInsteadOfInheritedUnitSettings(): void
    {
        foreach (['central' => ['cp_runtime', '6430'], 'feed' => ['feed_runtime', '6431']] as $cell => [$role, $port]) {
            $app = $this->temp.'/'.$cell;
            mkdir($app.'/vendor', 0700, true);
            touch($app.'/vendor/autoload.php');
            writeJson($app.'/service.json', ['id' => $cell, 'db' => ['roles' => ['runtime' => $role]]]);
            [$code, $out, $err] = $this->cli(['-r', 'require $argv[1]; echo json_encode(\\FlexCrm\\Gate\\liveEnvironment($argv[2]));',
                ROOT.'/tools/bin/suite', $app], [
                'FLEXCRM_DB_PASSWORD_'.strtoupper($role) => 'fixture', 'FLEXCRM_DB_CONTROL_PORT' => '6430', 'FLEXCRM_DB_ACCOUNT_PORT' => '6431',
                'CHASSIS_UNIT_TEST' => '1', 'TEST_SERVICE_PATH' => 'apps/crm', 'DB_PORT' => '1', 'DB_USERNAME' => 'unit_sinkhole',
            ]);
            self::assertSame(0, $code, $err);
            $env = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['0', $app, $app.'/vendor/autoload.php', $port, $role],
                [$env['CHASSIS_UNIT_TEST'], $env['TEST_SERVICE_PATH'], $env['TEST_FRAMEWORK_AUTOLOAD'], $env['DB_PORT'], $env['DB_USERNAME']]);
        }
    }

    public function testPackmanStagesEveryWorkspacePackageIncludingTheSdk(): void
    {
        $out = $this->temp.'/packman';
        [$code, $stdout, $stderr] = $this->cli([ROOT.'/tools/bin/workspace', 'packman-config', '--out='.$out]);
        self::assertSame(0, $code, $stdout.$stderr);
        $packages = array_column(json($out.'/packman.json')['packages'], 'path', 'name');
        self::assertSame('modules/crm/Sdk', $packages['flexcrm/crm-sdk'] ?? null);
        foreach (glob(ROOT.'/packages/*/composer.json') as $manifest) {
            $path = $packages[json($manifest)['name']] ?? null;
            self::assertIsString($path);
            self::assertFileEquals($manifest, $out.'/'.$path.'/composer.json');
        }

        $modules = json(ROOT.'/architecture/manifests/modules.json')['modules'];
        $core = array_column(json($out.'/core-leakage/packman.json')['packages'], 'path');
        $chassis = array_column(json($out.'/chassis-leakage/packman.json')['packages'], 'path');
        $legacy = array_column(json($out.'/legacy-leakage/packman.json')['packages'], 'path');
        foreach ($modules as $module) {
            $path = $module['path'];
            self::assertContains($path, $packages);
            self::assertContains($path, $legacy);
            self::assertSame($module['kind'] === 'core' || $path === 'modules/crm/Sdk', in_array($path, $core, true), $path);
        }
        self::assertContains('modules/crm/Sdk', $core);
        self::assertNotContains('modules/crm/Sdk', $chassis);
        foreach ($packages as $path) {
            self::assertContains($path, $legacy);
            if (str_starts_with($path, 'packages/')) {
                self::assertContains($path, $core);
                self::assertContains($path, $chassis);
            }
        }
        foreach (CELLS as $cell) {
            self::assertContains("apps/$cell", $legacy);
        }
        foreach ([
            'modules/crm/Sdk/src/CellModuleManifest.php',
            'modules/crm/Calendar/src/Infrastructure/Eloquent/calendar-tables.sql',
            'modules/verticals/Construction/src/Infrastructure/Eloquent/tables.sql',
        ] as $path) {
            self::assertFileEquals(ROOT.'/'.$path, $out.'/'.$path);
            self::assertFileEquals(ROOT.'/'.$path, $out.'/legacy-leakage/'.$path);
            self::assertFalse(is_link(dirname($out.'/legacy-leakage/'.$path)));
        }
    }

    public function testCtxSliceBudget(): void
    {
        self::assertLessThanOrEqual(2048, filesize(ROOT.'/AGENTS.md'));
        $started = hrtime(true);
        [$status, $out, $err] = array_merge(run([ROOT.'/tools/bin/ctx', 'locate', 'CellModuleManifest']), ['ctx locate failed']);
        self::assertSame(0, $status, $err);
        self::assertLessThanOrEqual(2560, strlen($out));
        $symbol = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['matches'][0];
        self::assertSame('modules/crm/Sdk/src/CellModuleManifest.php', $symbol['path']);
        self::assertSame('FlexCrm\\Sdk\\CellModuleManifest', $symbol['name']);
        self::assertLessThan(40_000_000, hrtime(true) - $started);
        $started = hrtime(true);
        [$status, $out, $err] = array_merge(run([ROOT.'/tools/bin/ctx', 'slice', 'Sdk', '--compact']), ['ctx slice failed']);
        self::assertSame(0, $status, $err);
        self::assertLessThanOrEqual(12288, strlen($out));
        self::assertLessThan(150_000_000, hrtime(true) - $started);
    }

    public function testCtxRanksExactOwnersAndFallsBackWhenAstEvidenceIsUnusable(): void
    {
        $repo = $this->temp;
        foreach (['tools/bin', 'architecture/manifests', 'architecture/generated/ast-facts', 'modules/crm/Sdk/src',
            'modules/crm/Sdk/tests/Unit', 'contracts/_shared'] as $dir) {
            mkdir("$repo/$dir", 0700, true);
        }
        foreach (['ctx', 'workspace'] as $script) {
            copy(ROOT."/tools/bin/$script", "$repo/tools/bin/$script");
        }
        $file = 'modules/crm/Sdk/src/CellModuleManifest.php';
        copy(ROOT.'/'.$file, "$repo/$file");
        copy(ROOT.'/modules/crm/Sdk/composer.json', "$repo/modules/crm/Sdk/composer.json");
        foreach (['modules', 'data-ownership'] as $manifest) {
            copy(ROOT."/architecture/manifests/$manifest.json", "$repo/architecture/manifests/$manifest.json");
        }
        foreach (CELLS as $cell) {
            mkdir("$repo/apps/$cell", 0700, true);
            copy(ROOT."/apps/$cell/service.json", "$repo/apps/$cell/service.json");
        }
        $service = json("$repo/apps/central/service.json");
        $service['rest_prefixes'][] = '/test/CellModuleManifest';
        writeJson("$repo/apps/central/service.json", $service);
        touch("$repo/contracts/_shared/CellModuleManifest.json");
        touch("$repo/modules/crm/Sdk/tests/Unit/CellModuleManifestTest.php");
        self::assertSame(0, run(['git', 'init', '-q', $repo])[0]);
        self::assertSame(0, run(['git', 'add', '.'], $repo)[0]);
        self::assertSame(0, run(['git', '-c', 'user.name=Context test', '-c', 'user.email=test@example.invalid',
            '-c', 'commit.gpgsign=false', 'commit', '-qm', 'Fixture'], $repo)[0]);
        [$status, $out] = $this->cli(['-r', 'require "tools/bin/workspace"; echo json_encode(\FlexCrm\Gate\sourceFacts("HEAD"));'], cwd: $repo);
        self::assertSame(0, $status);
        $hashes = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        $locate = function (string $query, bool $slice = false) use ($repo): array {
            $args = $slice ? ['slice', $query, '--compact'] : ['locate', $query];
            [$status, $out, $err] = $this->cli(["$repo/tools/bin/ctx", ...$args], cwd: $repo);
            self::assertSame(0, $status, $err);
            self::assertLessThanOrEqual($slice ? 12288 : 2560, strlen($out));
            return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
        };
        $factFile = static fn (string $cell): string => "$repo/architecture/generated/ast-facts/$cell.json";
        $symbol = 'FlexCrm\\Sdk\\CellModuleManifest';
        foreach (CELLS as $cell) {
            $rows = [];
            if ($cell === 'central') {
                $rows[] = ['symbol' => $symbol, 'path' => $file, 'line' => 20];
                // More competing exact short names than a locate response can fit.
                foreach (range(1, 25) as $i) {
                    $rows[] = ['symbol' => "Example\\Part$i\\Identity", 'path' => $file, 'line' => $i];
                }
            }
            writeJson($factFile($cell), ['schema_version' => 'flexcrm.ast-facts.v2', 'cell' => $cell,
                'coverage' => ['status' => 'complete', 'scanned_php_files' => 1], 'source_sha256' => $hashes[$cell],
                'facts' => ['call_edges' => $rows]]);
        }
        $owner = $locate('Identity')['matches'][0];
        self::assertSame(['Identity', 'modules/central/Identity', 'central'], [$owner['name'], $owner['module_root'], $owner['cell']]);
        self::assertSame('tier1_ast_fact', $locate($symbol)['matches'][0]['evidence_tier']);
        self::assertSame(['tier1_ast_fact', 'tier2_contract_schema', 'tier3_manifest_policy', 'tier4_test_invariant', 'tier5_doc_adr'],
            array_values(array_unique(array_column($locate('CellModuleManifest', true)['matches'], 'evidence_tier'))));

        $fact = json($factFile('central'));
        writeJson($factFile('central'), array_replace($fact, ['source_sha256' => str_repeat('0', 64)]));
        unlink($factFile('feed'));
        writeJson($factFile('files'), array_replace(json($factFile('files')), ['coverage' => ['status' => 'partial']]));
        $result = $locate('CellModuleManifest');
        self::assertSame(['central'], $result['ast_facts_stale']);
        self::assertSame(['feed'], $result['ast_facts_missing']);
        self::assertSame(['files'], $result['ast_facts_incomplete']);
        $mapped = $result['matches'][0];
        self::assertSame([$symbol, $file, 'modules/crm/Sdk/composer.json', 'composer_psr4'],
            [$mapped['name'], $mapped['path'], $mapped['manifest'], $mapped['source']]);
        self::assertArrayNotHasKey('line', $mapped);
        self::assertSame($owner, $locate('modules/central/Identity')['matches'][0]);

        writeJson($factFile('central'), $fact);
        file_put_contents("$repo/$file", "\n", FILE_APPEND);
        $result = $locate('CellModuleManifest');
        self::assertSame(['central'], $result['ast_facts_worktree_changes']);
        self::assertSame($mapped, $result['matches'][0]);

        rename("$repo/.git", "$repo/archived-git");
        $result = $locate($symbol);
        self::assertContains('central', $result['ast_facts_unverified']);
        self::assertSame($mapped, $result['matches'][0]);

        $newFile = 'modules/crm/Sdk/src/NewContextSymbol.php';
        touch("$repo/$newFile");
        $new = $locate('FlexCrm\\Sdk\\NewContextSymbol')['matches'][0];
        self::assertSame([$newFile, 'composer_psr4'], [$new['path'], $new['source']]);
        self::assertSame([], $locate('UnregisteredContextSymbol')['matches']);
    }

    public function testCtxSliceFindsPackageTestsInBothSuites(): void
    {
        foreach ([
            'modules/crm/Sdk/tests/Unit/CrmSdkContractsTest.php',
            'modules/crm/Sdk/tests/Integration/WireCommandStorePg19ParityTest.php',
        ] as $path) {
            [$status, $out] = run([ROOT.'/tools/bin/ctx', 'slice', $path, '--compact']);
            self::assertSame(0, $status, $out);
            $matches = json_decode($out, true, flags: JSON_THROW_ON_ERROR)['matches'];
            self::assertSame('tier4_test_invariant', array_column($matches, 'evidence_tier', 'path')[$path] ?? null);
        }
    }

    public function testImpactEscalatesSharedAndStaleFacts(): void
    {
        $repo = $this->temp;
        self::assertSame(0, run(['git', 'init', '--quiet'], $repo)[0]);
        self::assertSame(0, run(['git', 'config', 'user.name', 'Gate fixture'], $repo)[0]);
        self::assertSame(0, run(['git', 'config', 'user.email', 'gate@example.invalid'], $repo)[0]);
        foreach (['apps', 'packages', 'architecture/manifests', 'architecture/generated/ast-facts', 'tools/bin'] as $dir) {
            mkdir("$repo/$dir", 0700, true);
        }
        copy(ROOT.'/tools/bin/workspace', "$repo/tools/bin/workspace");
        copy(ROOT.'/tools/bin/impact', "$repo/tools/bin/impact");
        foreach (CELLS as $cell) {
            mkdir("$repo/apps/$cell");
            foreach (['service.json', 'composer.json'] as $file) {
                copy(ROOT."/apps/$cell/$file", "$repo/apps/$cell/$file");
            }
        }
        copy(ROOT.'/architecture/manifests/modules.json', "$repo/architecture/manifests/modules.json");
        self::assertSame(0, run(['git', 'add', '.'], $repo)[0]);
        self::assertSame(0, run(['git', 'commit', '-qm', 'fixture'], $repo)[0]);
        $base = trim(run(['git', 'rev-parse', 'HEAD'], $repo)[1]);
        [$code, $content] = $this->cli(['-r', 'require "tools/bin/workspace"; echo json_encode(\FlexCrm\Gate\sourceFacts("HEAD"));'], cwd: $repo);
        self::assertSame(0, $code);
        $hashes = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $writeFacts = static function (array $hashes) use ($repo): void {
            foreach ($hashes as $cell => $hash) {
                writeJson("$repo/architecture/generated/ast-facts/$cell.json", ['schema_version' => 'flexcrm.ast-facts.v2',
                    'coverage' => ['status' => 'complete', 'scanned_php_files' => 1], 'source_sha256' => $hash, 'cell' => $cell, 'facts' => []]);
            }
        };
        $writeFacts($hashes);
        $impact = fn (string $sha): array => json_decode($this->cli(["$repo/tools/bin/impact", "--base-sha=$base", "--candidate-sha=$sha"], cwd: $repo)[1],
            true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('pr-fast', $impact($base)['mode']);
        $path = "$repo/architecture/generated/ast-facts/crm.json";
        $file = json($path);
        writeJson($path, array_replace($file, ['source_sha256' => str_repeat('0', 64)]));
        self::assertSame('full', $impact($base)['mode']);
        writeJson($path, $file);
        mkdir("$repo/packages/kernel");
        file_put_contents("$repo/packages/kernel/Module.php", '<?php');
        self::assertSame(0, run(['git', 'add', 'packages'], $repo)[0]);
        self::assertSame(0, run(['git', 'commit', '-qm', 'shared change'], $repo)[0]);
        $candidate = trim(run(['git', 'rev-parse', 'HEAD'], $repo)[1]);
        $result = $impact($candidate);
        self::assertSame('full', $result['mode']);
        self::assertStringContainsString('Stale AST facts', $result['reason']);
        [$code, $content] = $this->cli(['-r', 'require "tools/bin/workspace"; echo json_encode(\FlexCrm\Gate\sourceFacts("HEAD"));'], cwd: $repo);
        self::assertSame(0, $code);
        $writeFacts(json_decode($content, true, 512, JSON_THROW_ON_ERROR));
        $result = $impact($candidate);
        self::assertSame(CELLS, $result['cells']);
        self::assertStringContainsString('Shared or unclassified path: packages/kernel/Module.php', $result['reason']);

        mkdir("$repo/modules/verticals/Construction", 0700, true);
        file_put_contents("$repo/modules/verticals/Construction/Model.php", '<?php');
        self::assertSame(0, run(['git', 'add', 'modules'], $repo)[0]);
        self::assertSame(0, run(['git', 'commit', '-qm', 'vertical change'], $repo)[0]);
        $result = $impact(trim(run(['git', 'rev-parse', 'HEAD'], $repo)[1]));
        self::assertSame('full', $result['mode']);
        self::assertSame('Stale AST facts: crm', $result['reason']);
    }

    private function batch(): array
    {
        $receipts = [];
        foreach (expectedSuites() as [$cell, $suite]) {
            $dir = "$cell-$suite";
            mkdir($this->temp.'/'.$dir);
            $junit = "$dir/junit.xml";
            file_put_contents($this->temp.'/'.$junit, '<testsuites><testsuite tests="1" failures="0" errors="0" skipped="0"><testcase name="passed"/></testsuite></testsuites>');
            $receipt = ['cell' => $cell, 'suite' => $suite, 'profile' => 'm1-mvp', 'batch_id' => 'verified', 'run_id' => $dir,
                'child_exit' => 0, 'status' => 'retained', 'junit_path' => $junit, 'sha256' => hash_file('sha256', $this->temp.'/'.$junit)];
            writeJson($this->temp."/$dir/receipt.json", $receipt);
            $receipts[] = "$dir/receipt.json";
        }
        $batch = $this->temp.'/batch.json';
        writeJson($batch, ['profile' => 'm1-mvp', 'batch_id' => 'verified', 'receipts' => $receipts]);
        return [$batch, $receipts];
    }

    public static function invalidReceipt(): iterable
    {
        yield 'string exit' => ['child_exit', '0'];
        yield 'empty run' => ['run_id', ''];
        yield 'wrong batch' => ['batch_id', 'foreign'];
        yield 'wrong scope' => ['suite', 'Unknown'];
        yield 'status' => ['status', 'discarded'];
        yield 'outside path' => ['junit_path', '../foreign.xml'];
        yield 'hash' => ['sha256', str_repeat('0', 64)];
    }

    #[DataProvider('invalidReceipt')]
    public function testSuiteRejectsInvalidReceipt(string $field, mixed $value): void
    {
        [$batch, $receipts] = $this->batch();
        $command = [ROOT.'/tools/bin/suite', '--batch', '--verify='.$batch];
        $environment = ['FLEXCRM_PROFILE' => 'm1-mvp'];
        [$status, $out, $error] = $this->cli($command, $environment);
        self::assertSame(0, $status, $error);
        self::assertSame(count(expectedSuites()), json_decode($out, true, 512, JSON_THROW_ON_ERROR)['receipts_verified']);
        $path = $this->temp.'/'.$receipts[0];
        writeJson($path, array_replace(json($path), [$field => $value]));
        self::assertSame(1, $this->cli($command, $environment)[0]);
    }

    public function testSuiteRejectsSkippedTestsWithMatchingHash(): void
    {
        [$batch, $receipts] = $this->batch();
        $path = $this->temp.'/'.$receipts[0];
        $receipt = json($path);
        $junit = $this->temp.'/'.$receipt['junit_path'];
        file_put_contents($junit, '<testsuite tests="1" failures="0" errors="0" skipped="1"><testcase><skipped/></testcase></testsuite>');
        $receipt['sha256'] = hash_file('sha256', $junit);
        writeJson($path, $receipt);
        self::assertSame(1, $this->cli([ROOT.'/tools/bin/suite', '--batch', '--verify='.$batch], ['FLEXCRM_PROFILE' => 'm1-mvp'])[0]);
    }

    private function oci(): string
    {
        $dir = $this->temp.'/layout';
        mkdir($dir.'/blobs/sha256', 0700, true);
        $blob = static function (array $data) use ($dir): string {
            $bytes = encoded($data);
            $hash = hash('sha256', $bytes);
            file_put_contents($dir.'/blobs/sha256/'.$hash, $bytes);
            return 'sha256:'.$hash;
        };
        $layers = [];
        foreach (['https://spdx.dev/Document', 'https://slsa.dev/provenance/v1'] as $predicate) {
            $layers[] = ['annotations' => ['in-toto.io/predicate-type' => $predicate], 'mediaType' => 'application/vnd.in-toto+json',
                'digest' => $blob(['predicateType' => $predicate, 'predicate' => (object) []])];
        }
        $mediaType = 'application/vnd.oci.image.manifest.v1+json';
        $subject = $blob(['layers' => []]);
        writeJson($dir.'/oci-layout', ['imageLayoutVersion' => '1.0.0']);
        writeJson($dir.'/index.json', ['manifests' => [
            ['mediaType' => $mediaType, 'digest' => $subject],
            ['mediaType' => $mediaType, 'digest' => $blob(['layers' => $layers]),
                'annotations' => ['vnd.docker.reference.type' => 'attestation-manifest', 'vnd.docker.reference.digest' => $subject]],
        ]]);
        self::assertSame(0, run(['tar', '-cf', $this->temp.'/image.tar', '-C', $dir, '.'])[0]);
        return $this->temp.'/image.tar';
    }

    private function releaseCandidateCheckout(): string
    {
        $checkout = $this->temp.'/candidate';
        foreach (['tools/bin/gate', 'tools/bin/release-admit', 'tools/bin/suite', 'tools/bin/workspace', 'tools/bin/verify-oci-attestations.sh',
            'tools/testing/autoload-platform.php',
            'release/signoff/signoff.schema.json', 'architecture/manifests/capabilities.json', 'tools/tests/Unit/ReleaseAdmitAndGateReceiptTest.php'] as $path) {
            $dir = dirname($checkout.'/'.$path);
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            copy(ROOT.'/'.$path, $checkout.'/'.$path);
            chmod($checkout.'/'.$path, fileperms(ROOT.'/'.$path) & 0777);
        }
        mkdir($checkout.'/apps/crm', 0700, true);
        symlink(ROOT.'/apps/crm/vendor', $checkout.'/apps/crm/vendor');
        file_put_contents($checkout.'/phpunit.xml', '<phpunit><testsuites><testsuite name="unit-tools">'
            .'<directory>tools/tests/Unit</directory></testsuite></testsuites></phpunit>');
        symlink(ROOT.'/tools/vendor', $checkout.'/tools/vendor');
        self::assertSame(0, run(['git', 'init', '-q', $checkout])[0]);
        self::assertSame(0, run(['git', 'add', '.'], $checkout)[0]);
        self::assertSame(0, run(['git', '-c', 'user.name=Unit Test', '-c', 'user.email=test@example.invalid',
            '-c', 'commit.gpgsign=false', 'commit', '-qm', 'Gate test fixture'], $checkout)[0]);
        return $checkout;
    }

    private function releaseBundle(): array
    {
        [$batch, $receipts] = $this->batch();
        $archive = $this->oci();
        $checkout = $this->releaseCandidateCheckout();
        [$status, $head] = run(['git', 'rev-parse', 'HEAD'], $checkout);
        self::assertSame(0, $status);
        $sha = trim($head);
        $discovery = (new \FlexCrm\Tools\Gate\OrphanedTestFileCheck())->check($checkout);
        self::assertTrue($discovery['ok']);
        [$code, $identity, $error] = $this->cli(['-r',
            'require "tools/bin/suite"; echo \FlexCrm\Gate\encoded(\FlexCrm\Gate\releaseBatchIdentity("m1-mvp"));',
        ], ['CANDIDATE_SHA' => $sha], $checkout);
        self::assertSame(0, $code, $error);
        writeJson($batch, json($batch) + json_decode($identity, true, flags: JSON_THROW_ON_ERROR));
        $bound = fn (string $path): array => ['path' => $path, 'sha256' => hash_file('sha256', $this->temp.'/'.$path)];
        $release = ['profile' => 'm1-mvp', 'candidate_sha' => $sha, 'batch' => $bound('batch.json'),
            'receipts' => array_map($bound, $receipts), 'runtime_evidence' => [], 'oci' => []];
        foreach (CELLS as $cell) {
            writeJson($this->temp."/$cell.json", ['cell' => $cell, 'profile' => 'm1-mvp', 'candidate_sha' => $sha,
                'batch_id' => 'verified', 'live' => true, 'double' => false, 'observations' => 1, 'skipped' => 0]);
            copy($archive, $this->temp."/$cell.tar");
            $release['runtime_evidence'][] = $bound("$cell.json");
            $release['oci'][] = $bound("$cell.tar") + ['cell' => $cell];
        }
        [$code, $status, $error] = $this->cli([$checkout.'/tools/bin/suite', '--batch', '--purpose=full', '--verify='.$batch],
            ['CANDIDATE_SHA' => $sha, 'FLEXCRM_PROFILE' => 'm1-mvp'], $checkout);
        self::assertSame(0, $code, $error);
        $verified = json_decode($status, true, flags: JSON_THROW_ON_ERROR);
        $preGate = ReleaseReviewFixture::preGate($sha, $verified['acceptance_evidence_sha256'], $discovery);
        writeJson($this->temp.'/pre-gate.json', $preGate);
        $release['pre_gate'] = $bound('pre-gate.json');
        [$release['review_policy'], $signoff] = ReleaseReviewFixture::sign($sha, $release['pre_gate']['sha256']);
        $supervisor = $this->temp.'/supervisor';
        $reviewDir = $supervisor.'/evidence/'.$sha;
        mkdir($reviewDir, 0700, true);
        $signoffFile = $reviewDir.'/m1-mvp-signoff.json';
        writeJson($signoffFile, $signoff);
        $index = $this->temp.'/release.json';
        writeJson($index, $release);
        $env = ['FLEXCRM_PROFILE' => 'm1-mvp', 'CANDIDATE_SHA' => $sha, 'FLEXCRM_RELEASE_INDEX_SHA256' => hash_file('sha256', $index),
            'FLEXCRM_SUPERVISOR_STATE_DIR' => $supervisor];
        return [$checkout, $release, $env, $signoffFile];
    }

    public function testFullGateResumesTheFrozenReceiptAndRejectsAnIncompleteBoard(): void
    {
        [$checkout, $release, $env, $signoffFile] = $this->releaseBundle();
        $index = $this->temp.'/release.json';
        $preGate = json($this->temp.'/pre-gate.json');
        $signoff = json($signoffFile);
        $key = (new \FlexCrm\Tools\Gate\EvidenceAttestor())->generateKeyPair();
        $keyFile = $this->temp.'/unit-only.key';
        file_put_contents($keyFile, base64_encode($key['secret_key']));
        $receiptPath = $this->temp.'/final-gate.json';
        $environment = $env + ['FLEXCRM_GATE_PHP' => PHP_BINARY, 'FLEXCRM_RELEASE_EVIDENCE' => $index,
            'FLEXCRM_ATTEST_ED25519_KEY_FILE' => $keyFile, 'FLEXCRM_ATTEST_KEY_ID' => $key['keyid'], 'TMPDIR' => $this->temp];
        $gateCommand = [$checkout.'/tools/bin/gate', '--mode=full', '--receipt-out='.$receiptPath];
        [$code, , $error] = $this->cli($gateCommand, $environment, $checkout, 'bash');
        self::assertSame(0, $code, $error);
        $final = json($receiptPath);
        self::assertTrue($final['release_eligible']);
        self::assertTrue($final['passed']);
        self::assertSame(array_fill(0, 12, 'passed'), array_column($final['steps'], 'status'));
        self::assertSame($preGate['run_id'], $final['run_id']);
        self::assertSame($release['pre_gate']['sha256'], $final['triple_signoff']['gate_pre_release_sha256']);
        self::assertSame($preGate, json($this->temp.'/pre-gate.json'));
        self::assertCount(3, $final['triple_signoff']['reviewers']);
        $sealed = (new \FlexCrm\Tools\Gate\EvidenceAttestor())->verifyDsseEnvelope(
            json($final['evidence_attestation']['receipt_dsse_path']), $key['public_key'], $key['keyid'],
        );
        self::assertSame($final['triple_signoff']['gate_pre_release_sha256'],
            $sealed['predicate']['gate_receipt']['triple_signoff']['gate_pre_release_sha256']);

        foreach ([
            [$checkout.'/tools/bin/gate', '--mode=full', '--receipt-out='.$this->temp.'/pre-gate.json'],
            [$checkout.'/tools/bin/release-admit', '--evidence='.$index, '--out='.$signoffFile],
        ] as $invalidOutput) {
            $runner = $invalidOutput[0] === $gateCommand[0] ? 'bash' : PHP_BINARY;
            [$code, , $error] = $this->cli($invalidOutput, $environment, $checkout, $runner);
            self::assertNotSame(0, $code);
            self::assertStringContainsString('separate path from frozen evidence', $error);
        }
        self::assertSame($release['pre_gate']['sha256'], hash_file('sha256', $this->temp.'/pre-gate.json'));
        self::assertSame($signoff, json($signoffFile));

        $missing = $signoff;
        unset($missing['reviewers']['architecture_constitution']);
        writeJson($signoffFile, $missing);
        self::assertNotSame(0, $this->cli([...$gateCommand, '--signoff-file='.$signoffFile], $environment, $checkout, 'bash')[0]);
        $failure = json($receiptPath);
        self::assertFalse($failure['passed']);
        self::assertFalse($failure['release_eligible']);
        self::assertSame('failed', $failure['steps'][11]['status']);
    }

    public function testReleaseAdmitTamper(): void
    {
        [$checkout, $release, $env, $signoffFile] = $this->releaseBundle();
        $index = $this->temp.'/release.json';
        $preGate = json($this->temp.'/pre-gate.json');
        $signoff = json($signoffFile);
        $receipts = json($this->temp.'/batch.json')['receipts'];
        $command = [$checkout.'/tools/bin/release-admit', '--evidence='.$index];
        [$code, $out, $err] = $this->cli($command, $env);
        self::assertSame(0, $code, $err);
        self::assertSame('live', json_decode($out, true, 512, JSON_THROW_ON_ERROR)['binding_mode']);

        $tampered = $signoff;
        $tampered['reviewers']['runtime_pg_ast']['signatures'][0]['sig'] = base64_encode(str_repeat('x', 64));
        writeJson($signoffFile, $tampered);
        self::assertSame(1, $this->cli($command, $env)[0]);
        writeJson($signoffFile, $signoff);
        file_put_contents($this->temp.'/pre-gate.json', "\n", FILE_APPEND);
        self::assertSame(1, $this->cli($command, $env)[0]);
        writeJson($this->temp.'/pre-gate.json', $preGate);
        $junit = $this->temp.'/'.json($this->temp.'/'.$receipts[0])['junit_path'];
        foreach ([$junit, $this->temp.'/central.tar', $this->temp.'/central.json'] as $path) {
            $bytes = file_get_contents($path);
            file_put_contents($path, $bytes.' ');
            self::assertSame(1, $this->cli($command, $env)[0]);
            file_put_contents($path, $bytes);
        }
        $path = $this->temp.'/central.json';
        writeJson($path, array_replace(json($path), ['live' => false, 'double' => true]));
        $release['runtime_evidence'][0]['sha256'] = hash_file('sha256', $path);
        writeJson($index, $release);
        $env['FLEXCRM_RELEASE_INDEX_SHA256'] = hash_file('sha256', $index);
        self::assertSame(1, $this->cli($command, $env)[0]);
    }

    public function testReleaseRefusesAStaleBatchAndSkippedPreGateStepEvenWithANewIndexDigest(): void
    {
        [$checkout, $release, $env, $signoffFile] = $this->releaseBundle();
        $index = $this->temp.'/release.json';
        $admission = $this->temp.'/admission.json';
        $command = [$checkout.'/tools/bin/release-admit', '--evidence='.$index, '--out='.$admission];
        $batchPath = $this->temp.'/batch.json';
        $batch = json($batchPath);
        writeJson($batchPath, array_diff_key($batch, array_flip(['purpose', 'candidate_sha', 'discovery_sha256'])));
        $oldBatch = [$checkout.'/tools/bin/suite', '--batch', '--verify='.$batchPath];
        self::assertSame(0, $this->cli($oldBatch, $env, $checkout)[0]);
        self::assertNotSame(0, $this->cli([...$oldBatch, '--purpose=full'], $env, $checkout)[0]);
        foreach (['purpose' => 'local', 'candidate_sha' => str_repeat('b', 40), 'discovery_sha256' => str_repeat('e', 64)] as $field => $value) {
            writeJson($batchPath, array_replace($batch, [$field => $value]));
            $release['batch']['sha256'] = hash_file('sha256', $batchPath);
            writeJson($index, $release);
            $env['FLEXCRM_RELEASE_INDEX_SHA256'] = hash_file('sha256', $index);
            [$code, , $error] = $this->cli($command, $env);
            self::assertSame(1, $code);
            self::assertStringContainsString('Release batch must match', $error);
            self::assertFalse(json($admission)['passed']);
        }

        writeJson($batchPath, $batch);
        $release['batch']['sha256'] = hash_file('sha256', $batchPath);
        $child = $this->temp.'/'.$release['receipts'][0]['path'];
        $childBytes = file_get_contents($child);
        file_put_contents($child, $childBytes."\n");
        $release['receipts'][0]['sha256'] = hash_file('sha256', $child);
        writeJson($index, $release);
        $env['FLEXCRM_RELEASE_INDEX_SHA256'] = hash_file('sha256', $index);
        [$code, , $error] = $this->cli($command, $env);
        self::assertSame(1, $code);
        self::assertStringContainsString('Invalid pre-signoff receipt or batch binding', $error);
        file_put_contents($child, $childBytes);
        $release['receipts'][0]['sha256'] = hash_file('sha256', $child);

        $prePath = $this->temp.'/pre-gate.json';
        $preGate = json($prePath);
        $preGate['steps'][10]['status'] = 'not_applicable';
        writeJson($prePath, $preGate);
        $hash = hash_file('sha256', $prePath);
        $release['pre_gate']['sha256'] = $hash;
        [$release['review_policy'], $signoff] = ReleaseReviewFixture::sign($env['CANDIDATE_SHA'], $hash);
        writeJson($signoffFile, $signoff);
        writeJson($index, $release);
        $env['FLEXCRM_RELEASE_INDEX_SHA256'] = hash_file('sha256', $index);
        [$code, , $error] = $this->cli($command, $env);
        self::assertSame(1, $code);
        self::assertStringContainsString('Invalid pre-signoff step', $error);
        self::assertFalse(json($admission)['release_eligible']);
    }

    public function testContractsBaselineRejectsCandidateAndTamperedArchive(): void
    {
        $state = $this->temp;
        mkdir($state.'/original');
        file_put_contents($state.'/original/schema.json', '{"type":"object"}');
        $archive = $state.'/contracts-n1-baseline.tar';
        self::assertSame(0, run(['tar', '-cf', $archive, '-C', $state.'/original', '.'])[0]);
        $candidate = str_repeat('a', 40);
        $metadata = ['contracts_baseline' => ['sha' => str_repeat('b', 40), 'archive_sha256' => hash_file('sha256', $archive)]];
        $baseline = $state.'/preflight-baseline.json';
        writeJson($baseline, $metadata);
        $env = ['FLEXCRM_PROFILE' => 'm1-mvp', 'FLEXCRM_SUPERVISOR_STATE_DIR' => $state, 'CANDIDATE_SHA' => $candidate];
        $base = $state.'/extract';
        [$code, , $error] = $this->cli([ROOT.'/tools/bin/extract-contracts-baseline', '--out='.$base], $env);
        self::assertSame(0, $code, $error);
        self::assertSame('{"type":"object"}', file_get_contents($base.'/schema.json'));
        file_put_contents($base.'/schema.json', '{"type":"integer"}');
        [$code, , $error] = $this->cli([ROOT.'/tools/bin/contracts', 'compat', '--base-dir='.$base], $env);
        self::assertSame(1, $code);
        self::assertStringContainsString('differs from approved archive', $error);

        file_put_contents($archive, 'x', FILE_APPEND);
        self::assertSame(1, $this->cli([ROOT.'/tools/bin/extract-contracts-baseline', '--out='.$state.'/tampered'], $env)[0]);
        $metadata['contracts_baseline']['sha'] = $candidate;
        writeJson($baseline, $metadata);
        [$code, , $error] = $this->cli([ROOT.'/tools/bin/extract-contracts-baseline', '--out='.$state.'/self'], $env);
        self::assertSame(1, $code);
        self::assertStringContainsString('baseline is the candidate', $error);
    }

    public function testDbVerifyRejectsMissingCatalogBeforeConnection(): void
    {
        [$code, , $error] = $this->cli([ROOT.'/tools/bin/db', 'verify', '--target=account'], ['FLEXCRM_PROFILE' => 'm1-mvp']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Missing value for catalog', $error);
    }
}
