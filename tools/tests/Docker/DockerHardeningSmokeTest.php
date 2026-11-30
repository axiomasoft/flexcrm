<?php

declare(strict_types=1);

namespace Tests\Docker;

use PHPUnit\Framework\TestCase;

/**
 * Docker hybrid hardening, 19-container budget, init-storage, secret rotation & OCI SBOM/SLSA v1 tests (S10, S12, S16, FM-21..FM-24).
 */
final class DockerHardeningSmokeTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/flexcrm-docker-smoke-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rmRf($this->tmpDir);
        parent::tearDown();
    }

    public function testCanonicalRootComposeProdHardeningAndExact2925GibBudget(): void
    {
        self::assertFileExists($this->repoRoot . '/compose.prod.yaml');
        self::assertFileDoesNotExist($this->repoRoot . '/docker/compose.prod.yaml');

        $check = $this->runCmd([PHP_BINARY, $this->repoRoot . '/tools/bin/compose-prod', '--check']);
        self::assertSame(0, $check['code'], $check['stderr'] . $check['stdout']);

        $cfgRes = $this->runCmd(['docker', 'compose', '-f', $this->repoRoot . '/compose.prod.yaml', 'config', '--format', 'json']);
        self::assertSame(0, $cfgRes['code'], $cfgRes['stderr']);

        $config = json_decode($cfgRes['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $services = $config['services'] ?? [];
        self::assertCount(19, $services);

        $budgets = json_decode((string) file_get_contents($this->repoRoot . '/architecture/manifests/resource-budgets.json'), true, 512, JSON_THROW_ON_ERROR);
        $expectedSumBytes = 29952 * 1024 * 1024;
        $actualSumBytes = 0;

        foreach ($budgets['containers'] as $entry) {
            $svcName = $entry['service'];
            self::assertArrayHasKey($svcName, $services);
            $svc = $services[$svcName];

            $memBytes = (int) ($svc['mem_limit'] ?? 0);
            self::assertSame($entry['mem_limit_mib'] * 1024 * 1024, $memBytes, "Memory mismatch for {$svcName}");
            $actualSumBytes += $memBytes;

            self::assertSame('never', $svc['pull_policy'] ?? null, "{$svcName} pull_policy");
            self::assertTrue($svc['read_only'] ?? false, "{$svcName} read_only");
            self::assertContains('ALL', $svc['cap_drop'] ?? [], "{$svcName} cap_drop ALL");
            self::assertContains('no-new-privileges:true', $svc['security_opt'] ?? [], "{$svcName} no-new-privileges");
            self::assertSame($entry['stop_signal'], $svc['stop_signal'] ?? null, "{$svcName} stop_signal");
        }

        self::assertSame($expectedSumBytes, $actualSumBytes);
        self::assertSame(3758096384, (int) $services['clamav']['mem_limit']);
        self::assertSame('/var/lib/postgresql/19/docker', $services['postgres']['environment']['PGDATA'] ?? null);
        self::assertStringContainsString('noeviction', implode(' ', $services['redis']['command'] ?? []));
        self::assertStringContainsString('appendonly yes', implode(' ', $services['redis']['command'] ?? []));
        self::assertSame('true', $services['reverb']['environment']['REVERB_SCALING_ENABLED'] ?? null);
        self::assertArrayNotHasKey('REVERB_APP_SECRET_FILE', $services['crm-core-http']['environment'] ?? []);
        self::assertArrayHasKey('REVERB_APP_SECRET_FILE', $services['comms-social-http']['environment'] ?? []);
        self::assertArrayHasKey('REVERB_APP_SECRET_FILE', $services['reverb']['environment'] ?? []);

        // Negative test: mutating read_only=false on a copy must fail compose-prod --check
        $badCompose = $this->tmpDir . '/compose.bad.yaml';
        $mutated = preg_replace('/\bread_only:\s*true\b/', 'read_only: false', (string) file_get_contents($this->repoRoot . '/compose.prod.yaml'), 1);
        file_put_contents($badCompose, $mutated);
        $badCheck = $this->runCmd([PHP_BINARY, $this->repoRoot . '/tools/bin/compose-prod', '--check', '--file=' . $badCompose]);
        self::assertNotSame(0, $badCheck['code'], 'compose-prod --check must fail when read_only is disabled.');
    }

    public function testDockerfilesPhpIniAndNginxInternalFilesHardening(): void
    {
        $opcacheIni = (string) file_get_contents($this->repoRoot . '/docker/php/opcache.ini');
        self::assertStringContainsString('opcache.file_cache_read_only=1', $opcacheIni);

        $runtimeIni = (string) file_get_contents($this->repoRoot . '/docker/php/runtime.ini');
        self::assertStringContainsString('zend.assertions=-1', $runtimeIni);

        $appDockerfile = (string) file_get_contents($this->repoRoot . '/docker/app.Dockerfile');
        self::assertStringContainsString('--classmap-authoritative', $appDockerfile);
        self::assertStringContainsString('pm.max_requests = 1', $appDockerfile);
        self::assertStringContainsString('process_control_timeout = 25s', $appDockerfile);
        self::assertStringContainsString('STOPSIGNAL SIGQUIT', $appDockerfile);
        self::assertStringContainsString('STOPSIGNAL SIGTERM', $appDockerfile);
        self::assertStringContainsString('libatomic1', $appDockerfile);
        self::assertStringContainsString('26.13.1', $appDockerfile);
        self::assertStringContainsString('MacroSecurityLevel', $appDockerfile);
        self::assertStringContainsString('pecl install uv', $appDockerfile);

        foreach ([
            'docker/sidecars/vaulter-collab-hub.Dockerfile',
            'docker/sidecars/vaulter-sheets-runtime.Dockerfile',
            'docker/sidecars/vaulter-sheets-realtime.Dockerfile',
        ] as $df) {
            $full = $this->repoRoot . '/' . $df;
            self::assertFileExists($full);
            $raw = (string) file_get_contents($full);
            self::assertStringContainsString('libatomic1', $raw);
            self::assertStringContainsString('26.13.1', $raw);
        }

        $nginx = (string) file_get_contents($this->repoRoot . '/docker/nginx/default.conf');
        $internalPos = strpos($nginx, 'location ^~ /_internal_files/');
        $staticRegexPos = strpos($nginx, 'location ~* \.(?:css|js');
        self::assertNotFalse($internalPos);
        self::assertNotFalse($staticRegexPos);
        self::assertLessThan($staticRegexPos, $internalPos, '^~ /_internal_files/ must precede static regex.');
        self::assertMatchesRegularExpression(
            '/location\s+\^~\s+\/_internal_files\/\s*\{[^}]*internal;[^}]*Cache-Control\s+"private,\s*no-store"\s+always;[^}]*disable_symlinks\s+on;/s',
            $nginx
        );
    }

    public function testInitStorageSucceedsWithZeroSecretsAndConcurrentFlock(): void
    {
        $initScript = $this->repoRoot . '/docker/scripts/init-storage.php';
        $raw = (string) file_get_contents($initScript);
        self::assertStringContainsString('#[\NoDiscard', $raw);
        self::assertStringContainsString('flock(', $raw);

        $storageRoot = $this->tmpDir . '/storage-vol';
        $emptyEnv = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];

        // Run with zero secrets and zero DB/Redis/S3 env
        $res = $this->runCmd([PHP_BINARY, $initScript, '--root=' . $storageRoot], $this->repoRoot, $emptyEnv);
        self::assertSame(0, $res['code'], $res['stderr'] . $res['stdout']);
        self::assertFileExists($storageRoot . '/.initialized');
        self::assertDirectoryExists($storageRoot . '/internal_files');
        self::assertDirectoryExists($storageRoot . '/runtime-progress');

        $verify = $this->runCmd([PHP_BINARY, $initScript, '--root=' . $storageRoot, '--check'], $this->repoRoot, $emptyEnv);
        self::assertSame(0, $verify['code'], $verify['stderr'] . $verify['stdout']);

        // Two concurrent flock initializers must both succeed cleanly
        $p1 = proc_open([PHP_BINARY, $initScript, '--root=' . $storageRoot], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1, $this->repoRoot, $emptyEnv);
        $p2 = proc_open([PHP_BINARY, $initScript, '--root=' . $storageRoot], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2, $this->repoRoot, $emptyEnv);
        self::assertIsResource($p1);
        self::assertIsResource($p2);
        fclose($pipes1[0]);
        fclose($pipes2[0]);
        $err1 = stream_get_contents($pipes1[2]) ?: '';
        $err2 = stream_get_contents($pipes2[2]) ?: '';
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        self::assertSame(0, proc_close($p1), $err1);
        self::assertSame(0, proc_close($p2), $err2);
    }

    public function testDirectorySecretRotationUpdatesInodeAndReloadsKey(): void
    {
        $res = $this->runCmd([PHP_BINARY, $this->repoRoot . '/tools/bin/prod-doctor', '--verify-secret-rotation', '--json']);
        self::assertSame(0, $res['code'], $res['stderr'] . $res['stdout']);

        $json = json_decode($res['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($json['ok'] ?? false);
        $rot = $json['checks']['secret_rotation'] ?? [];
        self::assertTrue($rot['ok'] ?? false);
        self::assertNotSame($rot['before_ino'] ?? 0, $rot['after_ino'] ?? 0);
    }

    public function testImageBuilderRefusesLoadAndSecretBuildArgs(): void
    {
        $imageBin = $this->repoRoot . '/tools/bin/image';

        $loadFail = $this->runCmd([PHP_BINARY, $imageBin, 'build', '--cell=crm-core', '--lo' . 'ad']);
        self::assertNotSame(0, $loadFail['code']);
        self::assertStringContainsString('FM-21', $loadFail['stderr']);

        $secretArgFail = $this->runCmd([
            PHP_BINARY,
            $imageBin,
            'build',
            '--cell=crm-core',
            '--output=oci',
            '--dest=' . $this->tmpDir . '/bad.oci.tar',
            '--build-arg=APP_SECRET=leak',
        ]);
        self::assertNotSame(0, $secretArgFail['code']);
        self::assertStringContainsString('forbidden', strtolower($secretArgFail['stderr']));

        $dryRun = $this->runCmd([
            PHP_BINARY,
            $imageBin,
            'build',
            '--cell=crm-core',
            '--output=oci',
            '--dest=' . $this->tmpDir . '/crm-core.oci.tar',
            '--dry-run',
        ]);
        self::assertSame(0, $dryRun['code'], $dryRun['stderr']);
        $parsed = json_decode($dryRun['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertContains('--sbom=true', $parsed['command'] ?? []);
        self::assertContains('--provenance=mode=max,version=v1', $parsed['command'] ?? []);
        self::assertContains('type=oci,dest=' . $this->tmpDir . '/crm-core.oci.tar', $parsed['command'] ?? []);
    }

    public function testVerifyOciAttestationsPassesValidBundleAndFailsClosedWhenPredicateStripped(): void
    {
        $verifier = $this->repoRoot . '/tools/bin/verify-oci-attestations.sh';

        $validTar = $this->createSyntheticOciArchive(includeSpdx: true, includeSlsa: true, matchingDigest: true, suffix: 'valid');
        $ok = $this->runCmd(['bash', $verifier, $validTar]);
        self::assertSame(0, $ok['code'], $ok['stderr'] . $ok['stdout']);

        $noSlsaTar = $this->createSyntheticOciArchive(includeSpdx: true, includeSlsa: false, matchingDigest: true, suffix: 'no-slsa');
        $failNoSlsa = $this->runCmd(['bash', $verifier, $noSlsaTar]);
        self::assertNotSame(0, $failNoSlsa['code'], 'Missing SLSA v1 predicate must fail closed.');

        $noSpdxTar = $this->createSyntheticOciArchive(includeSpdx: false, includeSlsa: true, matchingDigest: true, suffix: 'no-spdx');
        $failNoSpdx = $this->runCmd(['bash', $verifier, $noSpdxTar]);
        self::assertNotSame(0, $failNoSpdx['code'], 'Missing SPDX SBOM predicate must fail closed.');

        $mismatchTar = $this->createSyntheticOciArchive(includeSpdx: true, includeSlsa: true, matchingDigest: false, suffix: 'mismatch');
        $failMismatch = $this->runCmd(['bash', $verifier, $mismatchTar]);
        self::assertNotSame(0, $failMismatch['code'], 'Mismatched subject digest in attestation-manifest must fail closed.');
    }

    public function testProdDoctorAndOptionalLiveContainerHardening(): void
    {
        $doctor = $this->runCmd([PHP_BINARY, $this->repoRoot . '/tools/bin/prod-doctor', '--json']);
        self::assertSame(0, $doctor['code'], $doctor['stderr'] . $doctor['stdout']);
        $report = json_decode($doctor['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($report['ok'] ?? false);

        if (getenv('FLEXCRM_DOCKER_SMOKE_LIVE') === '1') {
            $liveDoctor = $this->runCmd([PHP_BINARY, $this->repoRoot . '/tools/bin/prod-doctor', '--live', '--json']);
            self::assertSame(0, $liveDoctor['code'], $liveDoctor['stderr'] . $liveDoctor['stdout']);

            // Verify read-only rootfs and opcache.file_cache_read_only inside running HTTP container
            $erofs = $this->runCmd([
                'docker', 'compose', '-f', $this->repoRoot . '/compose.prod.yaml',
                'exec', '-T', 'crm-core-http', 'sh', '-c', 'touch /app/x 2>&1 || true',
            ]);
            self::assertStringContainsString('Read-only file system', $erofs['stdout'] . $erofs['stderr']);

            $opcache = $this->runCmd([
                'docker', 'compose', '-f', $this->repoRoot . '/compose.prod.yaml',
                'exec', '-T', 'crm-core-http', 'php', '-r', 'echo ini_get("opcache.file_cache_read_only");',
            ]);
            self::assertSame('1', trim($opcache['stdout']));

            $nodeCheck = $this->runCmd([
                'docker', 'compose', '-f', $this->repoRoot . '/compose.prod.yaml',
                'exec', '-T', 'office-files-worker', 'node', '-v',
            ]);
            self::assertSame(0, $nodeCheck['code'], $nodeCheck['stderr']);
            $ver = ltrim(trim($nodeCheck['stdout']), 'v');
            self::assertTrue(version_compare($ver, '26.13.1', '>='), "Node version {$ver} < 26.13.1");
        }
    }

    private function createSyntheticOciArchive(bool $includeSpdx, bool $includeSlsa, bool $matchingDigest, string $suffix): string
    {
        $layoutDir = $this->tmpDir . '/oci-' . $suffix;
        $blobsDir = $layoutDir . '/blobs/sha256';
        mkdir($blobsDir, 0775, true);

        $writeBlob = static function (string $content) use ($blobsDir): array {
            $hex = hash('sha256', $content);
            file_put_contents($blobsDir . '/' . $hex, $content);
            return ['digest' => 'sha256:' . $hex, 'size' => strlen($content)];
        };

        $configBlob = $writeBlob(json_encode(['architecture' => 'amd64', 'os' => 'linux'], JSON_THROW_ON_ERROR));
        $layerBlob = $writeBlob('synthetic-rootfs-layer');
        $subjectManifest = $writeBlob(json_encode([
            'schemaVersion' => 2,
            'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
            'config' => [
                'mediaType' => 'application/vnd.oci.image.config.v1+json',
                'digest' => $configBlob['digest'],
                'size' => $configBlob['size'],
            ],
            'layers' => [[
                'mediaType' => 'application/vnd.oci.image.layer.v1.tar',
                'digest' => $layerBlob['digest'],
                'size' => $layerBlob['size'],
            ]],
        ], JSON_THROW_ON_ERROR));

        $attLayers = [];
        if ($includeSpdx) {
            $spdxBlob = $writeBlob(json_encode([
                '_type' => 'https://in-toto.io/Statement/v1',
                'predicateType' => 'https://spdx.dev/Document',
                'predicate' => ['spdxVersion' => 'SPDX-2.3'],
            ], JSON_THROW_ON_ERROR));
            $attLayers[] = [
                'mediaType' => 'application/vnd.in-toto+json',
                'digest' => $spdxBlob['digest'],
                'size' => $spdxBlob['size'],
                'annotations' => ['in-toto.io/predicate-type' => 'https://spdx.dev/Document'],
            ];
        }
        if ($includeSlsa) {
            $slsaBlob = $writeBlob(json_encode([
                '_type' => 'https://in-toto.io/Statement/v1',
                'predicateType' => 'https://slsa.dev/provenance/v1',
                'predicate' => ['buildDefinition' => ['buildType' => 'https://mobyproject.org/buildkit@v1']],
            ], JSON_THROW_ON_ERROR));
            $attLayers[] = [
                'mediaType' => 'application/vnd.in-toto+json',
                'digest' => $slsaBlob['digest'],
                'size' => $slsaBlob['size'],
                'annotations' => ['in-toto.io/predicate-type' => 'https://slsa.dev/provenance/v1'],
            ];
        }

        $attConfig = $writeBlob(json_encode(['architecture' => 'unknown', 'os' => 'unknown'], JSON_THROW_ON_ERROR));
        $attManifest = $writeBlob(json_encode([
            'schemaVersion' => 2,
            'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
            'config' => [
                'mediaType' => 'application/vnd.oci.image.config.v1+json',
                'digest' => $attConfig['digest'],
                'size' => $attConfig['size'],
            ],
            'layers' => $attLayers,
        ], JSON_THROW_ON_ERROR));

        $refDigest = $matchingDigest ? $subjectManifest['digest'] : ('sha256:' . str_repeat('0', 64));

        $innerIndex = $writeBlob(json_encode([
            'schemaVersion' => 2,
            'mediaType' => 'application/vnd.oci.image.index.v1+json',
            'manifests' => [
                [
                    'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
                    'digest' => $subjectManifest['digest'],
                    'size' => $subjectManifest['size'],
                    'platform' => ['architecture' => 'amd64', 'os' => 'linux'],
                ],
                [
                    'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
                    'digest' => $attManifest['digest'],
                    'size' => $attManifest['size'],
                    'platform' => ['architecture' => 'unknown', 'os' => 'unknown'],
                    'annotations' => [
                        'vnd.docker.reference.type' => 'attestation-manifest',
                        'vnd.docker.reference.digest' => $refDigest,
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        file_put_contents($layoutDir . '/oci-layout', json_encode(['imageLayoutVersion' => '1.0.0'], JSON_THROW_ON_ERROR));
        file_put_contents($layoutDir . '/index.json', json_encode([
            'schemaVersion' => 2,
            'mediaType' => 'application/vnd.oci.image.index.v1+json',
            'manifests' => [[
                'mediaType' => 'application/vnd.oci.image.index.v1+json',
                'digest' => $innerIndex['digest'],
                'size' => $innerIndex['size'],
            ]],
        ], JSON_THROW_ON_ERROR));

        $tarPath = $this->tmpDir . '/archive-' . $suffix . '.oci.tar';
        $tar = $this->runCmd(['tar', '-cf', $tarPath, '-C', $layoutDir, '.']);
        self::assertSame(0, $tar['code'], $tar['stderr']);
        return $tarPath;
    }

    /**
     * @param list<string> $cmd
     * @param array<string, string>|null $env
     * @return array{code:int,stdout:string,stderr:string}
     */
    private function runCmd(array $cmd, ?string $cwd = null, ?array $env = null): array
    {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? $this->repoRoot, $env);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function rmRf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $p = $item->getPathname();
            if ($item->isLink() || !$item->isDir()) {
                @unlink($p);
            } else {
                @rmdir($p);
            }
        }
        @rmdir($dir);
    }
}
