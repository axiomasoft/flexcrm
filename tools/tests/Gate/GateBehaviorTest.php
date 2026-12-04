<?php

declare(strict_types=1);

namespace FlexCrm\Gate\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bin/release-admit';
require_once __DIR__.'/../static-arch/run.php';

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

    private function cli(array $arguments, array $environment = [], ?string $cwd = null): array
    {
        $log = $this->temp.'/process.err';
        $process = proc_open(array_merge([PHP_BINARY], $arguments), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'],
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

    public function testCtxSliceBudget(): void
    {
        self::assertLessThanOrEqual(2048, filesize(ROOT.'/AGENTS.md'));
        $started = hrtime(true);
        [$status, $out, $err] = array_merge(run([ROOT.'/tools/bin/ctx', 'locate', 'TenantSqlTransaction']), ['ctx locate failed']);
        self::assertSame(0, $status, $err);
        self::assertNotEmpty(json_decode($out, true, 512, JSON_THROW_ON_ERROR)['matches']);
        self::assertLessThan(40_000_000, hrtime(true) - $started);
        $started = hrtime(true);
        [$status, $out, $err] = array_merge(run([ROOT.'/tools/bin/ctx', 'slice', 'wire', '--compact']), ['ctx slice failed']);
        self::assertSame(0, $status, $err);
        self::assertLessThanOrEqual(12288, strlen($out));
        self::assertLessThan(150_000_000, hrtime(true) - $started);
    }

    public function testCtxSliceFindsPackageTestsInBothSuites(): void
    {
        foreach ([
            'packages/kernel/tests/Unit/LocalPortTransactionGuardTest.php',
            'packages/kernel/tests/Integration/TenantTxIsolationOrderLivePgTest.php',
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

    public function testReleaseAdmitTamper(): void
    {
        [$batch, $receipts] = $this->batch();
        $archive = $this->oci();
        $sha = str_repeat('a', 40);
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
        $index = $this->temp.'/release.json';
        writeJson($index, $release);
        $env = ['FLEXCRM_PROFILE' => 'm1-mvp', 'CANDIDATE_SHA' => $sha, 'FLEXCRM_RELEASE_INDEX_SHA256' => hash_file('sha256', $index)];
        $command = [ROOT.'/tools/bin/release-admit', '--evidence='.$index];
        [$code, $out, $err] = $this->cli($command, $env);
        self::assertSame(0, $code, $err);
        self::assertSame('live', json_decode($out, true, 512, JSON_THROW_ON_ERROR)['binding_mode']);
        $junit = $this->temp.'/'.json($this->temp.'/'.$receipts[0])['junit_path'];
        foreach ([$junit, $this->temp.'/central.tar', $this->temp.'/central.json'] as $path) {
            $bytes = file_get_contents($path);
            file_put_contents($path, $bytes.' ');
            self::assertSame(1, $this->cli($command, $env)[0]);
            file_put_contents($path, $bytes);
        }
        $path = $this->temp.'/central.json';
        writeJson($path, array_replace(json($path), ['live' => false, 'double' => true]));
        $release['runtime_evidence'][0] = $bound('central.json');
        writeJson($index, $release);
        $env['FLEXCRM_RELEASE_INDEX_SHA256'] = hash_file('sha256', $index);
        self::assertSame(1, $this->cli($command, $env)[0]);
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
