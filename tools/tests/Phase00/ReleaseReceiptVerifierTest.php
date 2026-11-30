<?php

declare(strict_types=1);

namespace Tests\Phase00;

use PHPUnit\Framework\TestCase;
use RuntimeException;

if (! class_exists(TestCase::class)) {
    abstract class StandaloneTestCase
    {
        protected function setUp(): void {}

        protected function tearDown(): void {}

        protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
        {
            if ($expected !== $actual) {
                throw new RuntimeException($message !== '' ? $message : 'Failed asserting identity: '.var_export($expected, true).' !== '.var_export($actual, true));
            }
        }

        protected function assertNotSame(mixed $unexpected, mixed $actual, string $message = ''): void
        {
            if ($unexpected === $actual) {
                throw new RuntimeException($message !== '' ? $message : 'Failed asserting non-identity.');
            }
        }

        protected function assertStringContainsString(string $needle, string $haystack, string $message = ''): void
        {
            if (! str_contains($haystack, $needle)) {
                throw new RuntimeException($message !== '' ? $message : "Failed asserting string contains '{$needle}'. Actual: {$haystack}");
            }
        }
    }
    class_alias(StandaloneTestCase::class, TestCase::class);
}

final class ReleaseReceiptVerifierTest extends TestCase
{
    private const array REPOS = [
        'agenthub',
        'agentools-platform',
        'azguard',
        'billium',
        'chatom',
        'commerz',
        'controllm',
        'corex',
        'knowkit',
        'packman',
        'proxyma',
        'sockit',
        'tariffler',
        'tenant',
        'vaulter',
        'vaulter-ai',
        'vaulter-collaboration',
        'vaulter-editor-pro',
        'vaulter-sheets',
    ];

    private const array GATES = [
        'attributes-architecture',
        'config-composition',
        'error-registry',
        'extension-contract',
        'migration-loading',
        'module-layout',
        'naming',
        'ownership',
        'package-docs',
        'package-graph',
        'php-api',
        'provider-size',
        'quality-ceiling',
        'runtime-globals',
        'schema-gate',
        'table-ownership',
        'table-write-ownership',
        'zero-leakage',
    ];

    private string $sandbox = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->sandbox = sys_get_temp_dir().'/p08-verifier-test-'.bin2hex(random_bytes(6));
        mkdir($this->sandbox, 0755, true);
    }

    protected function tearDown(): void
    {
        if ($this->sandbox !== '' && is_dir($this->sandbox)) {
            $this->deleteDir($this->sandbox);
        }
        parent::tearDown();
    }

    public function test_passes_on_valid_ed25519_signed_fixture_with_tamper_self_test(): void
    {
        $fx = $this->createValidFixture();
        $res = $this->runVerifier($fx, selfTestTamper: true);

        $this->assertSame(0, $res['code'], $res['stderr']."\n".$res['stdout']);
        $this->assertStringContainsString('OK: Phase 00 release receipt verified cleanly', $res['stdout']);
    }

    public function test_fails_closed_on_one_byte_tamper_in_receipt(): void
    {
        $fx = $this->createValidFixture();
        $receipt = json_decode((string) file_get_contents($fx['receipt']), true, 512, JSON_THROW_ON_ERROR);
        $firstChar = $fx['tariffler_commit'][0];
        $tamperedChar = $firstChar === '0' ? '1' : '0';
        $receipt['tariffler_v010_commit'] = $tamperedChar.substr($fx['tariffler_commit'], 1);
        file_put_contents($fx['receipt'], json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $res = $this->runVerifier($fx);
        $this->assertNotSame(0, $res['code']);
        $this->assertStringContainsString('Ed25519 signature verification failed', $res['stderr']);
    }

    public function test_fails_closed_on_substituted_pubkey_sha256_mismatch(): void
    {
        $fx = $this->createValidFixture();
        $otherPair = sodium_crypto_sign_keypair();
        $otherPub = sodium_crypto_sign_publickey($otherPair);
        file_put_contents($fx['pubkey'], base64_encode($otherPub));

        $res = $this->runVerifier($fx);
        $this->assertNotSame(0, $res['code']);
        $this->assertStringContainsString('Public key SHA-256 mismatch', $res['stderr']);
    }

    public function test_fails_closed_on_missing_packman_gate_or_repo_id(): void
    {
        $fx = $this->createValidFixture();

        // Missing 1 Packman gate (re-signed properly to prove structural check rejects it).
        $receipt = json_decode((string) file_get_contents($fx['receipt']), true, 512, JSON_THROW_ON_ERROR);
        array_pop($receipt['packman_gates_executed']);
        $this->resignAndWriteReceipt($receipt, $fx['secret_key'], $fx['receipt']);

        $resGate = $this->runVerifier($fx);
        $this->assertNotSame(0, $resGate['code']);
        $this->assertStringContainsString('packman_gates_executed', $resGate['stderr']);

        // Missing 1 repo ID.
        $fx2 = $this->createValidFixture();
        $receipt2 = json_decode((string) file_get_contents($fx2['receipt']), true, 512, JSON_THROW_ON_ERROR);
        array_pop($receipt2['repositories']);
        $this->resignAndWriteReceipt($receipt2, $fx2['secret_key'], $fx2['receipt']);

        $resRepo = $this->runVerifier($fx2);
        $this->assertNotSame(0, $resRepo['code']);
        $this->assertStringContainsString('receipt.repositories', $resRepo['stderr']);
    }

    public function test_fails_closed_on_mismatched_head_tree_or_junit_digest_and_skipped_count(): void
    {
        // Case 1: live git HEAD moved past frozen commit.
        $fx = $this->createValidFixture();
        $corexDir = $fx['packages_root'].'/corex';
        file_put_contents($corexDir.'/extra.txt', "drift\n");
        $this->execGit($corexDir, ['add', 'extra.txt']);
        $this->execGit($corexDir, ['commit', '-m', 'drift commit']);

        $resHead = $this->runVerifier($fx);
        $this->assertNotSame(0, $resHead['code']);
        $this->assertStringContainsString("live git HEAD parity for 'corex'", $resHead['stderr']);

        // Case 2: JUnit XML modified with skipped="1" (fails digest or skipped count).
        $fx2 = $this->createValidFixture();
        $junitPath = $fx2['junit_dir'].'/corex-unit.xml';
        file_put_contents($junitPath, '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="unit" tests="2" failures="0" errors="0" skipped="1"/></testsuites>');
        $receipt2 = json_decode((string) file_get_contents($fx2['receipt']), true, 512, JSON_THROW_ON_ERROR);
        foreach ($receipt2['repositories'] as &$entry) {
            if ($entry['id'] === 'corex') {
                $entry['junit_lanes'][0]['sha256'] = (string) hash_file('sha256', $junitPath);
                $entry['junit_lanes'][0]['tests'] = 2;
                $entry['junit_lanes'][0]['skipped'] = 1;
            }
        }
        unset($entry);
        $this->resignAndWriteReceipt($receipt2, $fx2['secret_key'], $fx2['receipt']);

        $resJunit = $this->runVerifier($fx2);
        $this->assertNotSame(0, $resJunit['code']);
        $this->assertStringContainsString("JUnit gate failed for 'corex'", $resJunit['stderr']);
    }

    public function test_fails_closed_when_tariffler_v010_tag_points_to_different_commit(): void
    {
        $fx = $this->createValidFixture();
        $tarifflerDir = $fx['packages_root'].'/tariffler';

        // Re-tag v0.1.0 onto an earlier initial commit while keeping HEAD on frozen commit.
        $parentCommit = trim($this->execGit($tarifflerDir, ['rev-parse', 'HEAD~1']));
        $this->execGit($tarifflerDir, ['tag', '-fa', 'v0.1.0', $parentCommit, '-m', 'wrong target tag']);

        $res = $this->runVerifier($fx);
        $this->assertNotSame(0, $res['code']);
        $this->assertStringContainsString('peeled tariffler refs/tags/v0.1.0^{commit}', $res['stderr']);
    }

    /**
     * @return array{
     *     receipt: string,
     *     manifest: string,
     *     pubkey: string,
     *     expected_pubkey_sha256: string,
     *     junit_dir: string,
     *     packages_root: string,
     *     agentools_root: string,
     *     secret_key: string,
     *     tariffler_commit: string
     * }
     */
    private function createValidFixture(): array
    {
        $caseDir = $this->sandbox.'/case-'.bin2hex(random_bytes(4));
        $packagesRoot = $caseDir.'/packages';
        $agentoolsRoot = $caseDir.'/agentools-platform';
        $junitDir = $caseDir.'/junit';
        mkdir($packagesRoot, 0755, true);
        mkdir($junitDir, 0755, true);

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $pubkeyPath = $caseDir.'/receipt.pub';
        file_put_contents($pubkeyPath, base64_encode($publicKey));
        $expectedPubkeySha = (string) hash_file('sha256', $pubkeyPath);

        $manifestRepos = [];
        $receiptRepos = [];
        $tarifflerCommit = '';

        foreach (self::REPOS as $repoId) {
            $repoDir = $repoId === 'agentools-platform' ? $agentoolsRoot : $packagesRoot.'/'.$repoId;
            mkdir($repoDir, 0755, true);
            $this->execGit($repoDir, ['init', '-b', 'main']);
            $this->execGit($repoDir, ['config', 'user.email', 'ci@example.test']);
            $this->execGit($repoDir, ['config', 'user.name', 'CI Fixture']);

            if ($repoId === 'tariffler') {
                // Create parent commit first so tag-mismatch negative test can move v0.1.0 backwards.
                file_put_contents($repoDir.'/README.md', "base\n");
                $this->execGit($repoDir, ['add', '.']);
                $this->execGit($repoDir, ['commit', '-m', 'base commit']);
            }

            $isRust = $repoId === 'agenthub';
            if ($isRust) {
                file_put_contents($repoDir.'/Cargo.toml', "[package]\nname = \"agenthub-sidecar\"\nversion = \"0.1.0\"\n");
                $packages = [['name' => 'axiomasoft/agenthub-sidecar', 'subdir' => '.', 'version' => '0.1.0']];
            } else {
                $pkgName = match ($repoId) {
                    'knowkit' => 'knowkit/core',
                    'agentools-platform' => 'agentools/sdk',
                    'corex' => 'axiomasoft/corex-operations',
                    default => 'axiomasoft/'.$repoId,
                };
                file_put_contents($repoDir.'/composer.json', json_encode(['name' => $pkgName, 'version' => '1.0.0'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                $packages = [['name' => $pkgName, 'subdir' => '.', 'version' => '1.0.0']];
            }

            $this->execGit($repoDir, ['add', '.']);
            $this->execGit($repoDir, ['commit', '-m', "fixture {$repoId}"]);

            $head = trim($this->execGit($repoDir, ['rev-parse', 'HEAD']));
            $tree = trim($this->execGit($repoDir, ['rev-parse', 'HEAD^{tree}']));

            if ($repoId === 'tariffler') {
                $this->execGit($repoDir, ['tag', '-a', 'v0.1.0', $head, '-m', 'release v0.1.0']);
                $tarifflerCommit = $head;
            }

            $junitFile = "{$repoId}-unit.xml";
            $junitPath = $junitDir.'/'.$junitFile;
            file_put_contents($junitPath, '<?xml version="1.0" encoding="UTF-8"?><testsuites><testsuite name="unit" tests="2" failures="0" errors="0" skipped="0"/></testsuites>');
            $junitSha = (string) hash_file('sha256', $junitPath);

            $kind = $isRust ? 'cargo_oci' : 'composer';
            $manifestRepos[] = [
                'id' => $repoId,
                'artifact_kind' => $kind,
                'commit' => $head,
                'tree_sha256' => $tree,
                'packages' => $packages,
            ];
            $receiptRepos[] = [
                'id' => $repoId,
                'artifact_kind' => $kind,
                'commit' => $head,
                'tree_sha256' => $tree,
                'junit_lanes' => [[
                    'lane' => 'unit',
                    'file' => $junitFile,
                    'sha256' => $junitSha,
                    'tests' => 2,
                    'skipped' => 0,
                    'failures' => 0,
                    'errors' => 0,
                ]],
            ];
        }

        $manifest = [
            'profile' => 'm1-mvp',
            'research_14_delta_status' => 'absorbed_14_of_14',
            'repositories' => $manifestRepos,
            'dry_run' => [
                'cells' => ['ai-gateway', 'comms-social', 'control-plane', 'crm-core', 'office-files'],
                'stage3_consumer_fixtures' => ['edufy', 'flexcms'],
                'packman_gates_executed' => self::GATES,
                'php_86_compatible' => true,
                'laravel_min' => '13.44.0',
                's21_vendor_migration_paths' => 0,
                's21_checked_vendors' => ['.private', 'agentools', 'axiomasoft', 'knowkit'],
                'corex_monolith_installed' => false,
                'corex_conflict_declared_all_cells' => true,
                'installed_json_zero_dev_main' => true,
                'rdy08_strict_runner' => true,
                'skipped_tests' => 0,
            ],
        ];
        $manifestPath = $caseDir.'/private-packages.json';
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $receipt = [
            'profile' => 'm1-mvp',
            'tariffler_v010_commit' => $tarifflerCommit,
            'stage3_consumer_fixtures' => ['edufy', 'flexcms'],
            'packman_gates_executed' => self::GATES,
            'repositories' => $receiptRepos,
        ];
        $receiptPath = $caseDir.'/release-receipt.json';
        $this->resignAndWriteReceipt($receipt, $secretKey, $receiptPath);

        return [
            'receipt' => $receiptPath,
            'manifest' => $manifestPath,
            'pubkey' => $pubkeyPath,
            'expected_pubkey_sha256' => $expectedPubkeySha,
            'junit_dir' => $junitDir,
            'packages_root' => $packagesRoot,
            'agentools_root' => $agentoolsRoot,
            'secret_key' => $secretKey,
            'tariffler_commit' => $tarifflerCommit,
        ];
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    private function resignAndWriteReceipt(array $receipt, string $secretKey, string $path): void
    {
        unset($receipt['signature']);
        $canonical = $this->rfc8785Canonicalize($receipt);
        $sig = sodium_crypto_sign_detached($canonical, $secretKey);
        $receipt['signature'] = base64_encode($sig);
        file_put_contents($path, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function rfc8785Canonicalize(mixed $value): string
    {
        if (! is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }
        if (array_is_list($value)) {
            return '['.implode(',', array_map($this->rfc8785Canonicalize(...), $value)).']';
        }
        $sorted = $value;
        ksort($sorted, SORT_STRING);
        $pairs = [];
        foreach ($sorted as $k => $v) {
            $pairs[] = json_encode((string) $k, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).':'.$this->rfc8785Canonicalize($v);
        }

        return '{'.implode(',', $pairs).'}';
    }

    /**
     * @param  array<string, string>  $fx
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runVerifier(array $fx, bool $selfTestTamper = false): array
    {
        $bin = dirname(__DIR__, 2).'/bin/verify-phase00-release-receipt';
        $cmd = [
            PHP_BINARY,
            $bin,
            '--receipt='.$fx['receipt'],
            '--manifest='.$fx['manifest'],
            '--pubkey='.$fx['pubkey'],
            '--expected-pubkey-sha256='.$fx['expected_pubkey_sha256'],
            '--junit-dir='.$fx['junit_dir'],
            '--packages-root='.$fx['packages_root'],
            '--agentools-root='.$fx['agentools_root'],
            '--profile=m1-mvp',
        ];
        if ($selfTestTamper) {
            $cmd[] = '--self-test-tamper';
        }

        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException('Failed to spawn verify-phase00-release-receipt.');
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * @param  list<string>  $args
     */
    private function execGit(string $dir, array $args): string
    {
        $cmd = array_merge(['git', '-C', $dir], $args);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            throw new RuntimeException("Failed to execute git in {$dir}.");
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        if ($rc !== 0) {
            throw new RuntimeException('git '.implode(' ', $args)." failed: {$stderr}");
        }

        return $stdout;
    }

    private function deleteDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            if (is_dir($path) && ! is_link($path)) {
                $this->deleteDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $suite = new ReleaseReceiptVerifierTest;
    $ref = new \ReflectionClass($suite);
    $passed = 0;
    $setUp = $ref->getMethod('setUp');
    $setUp->setAccessible(true);
    $tearDown = $ref->getMethod('tearDown');
    $tearDown->setAccessible(true);
    foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        if (! str_starts_with($method->getName(), 'test_')) {
            continue;
        }
        $setUp->invoke($suite);
        try {
            $method->invoke($suite);
            $passed++;
            fwrite(STDOUT, "PASS {$method->getName()}\n");
        } finally {
            $tearDown->invoke($suite);
        }
    }
    fwrite(STDOUT, "OK: {$passed} standalone verifier tests passed.\n");
}
