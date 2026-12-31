<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use FlexCrm\Tools\Platform\PlatformDistCrypto;
use FlexCrm\Tools\Platform\PlatformSyncer;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use ZipArchive;

final class SyncPlatformTest extends TestCase
{
    private string $tmpDir = '';
    private string $repoRoot = '';
    private string $syncBin = '';

    /** @var array<string, array{secret: string, public: string}> */
    private array $keypairs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->syncBin = $this->repoRoot . '/tools/bin/sync-platform';
        $this->tmpDir = sys_get_temp_dir() . '/flexcrm-sync-platform-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);

        foreach (['prod-2026-01', 'pipeline-2026-01', 'dev-2026-01'] as $kid) {
            $kp = sodium_crypto_sign_keypair();
            $this->keypairs[$kid] = [
                'secret' => sodium_crypto_sign_secretkey($kp),
                'public' => base64_encode(sodium_crypto_sign_publickey($kp)),
            ];
        }
    }

    protected function tearDown(): void
    {
        PlatformDistCrypto::removeDir($this->tmpDir);
        parent::tearDown();
    }

    public function testSyncsVerifiedBundleAndCleansStaleDistFiles(): void
    {
        $fx = $this->createFixture('pipeline-2026-01');
        $destDir = $fx['consumer_root'] . '/.private-platform/flexcms/dist';
        mkdir($destDir, 0775, true);
        file_put_contents($destDir . '/stale-old-1.0.0.zip', 'stale');

        $result = PlatformSyncer::sync(
            $fx['dist_root'],
            $fx['consumer_root'],
            $fx['lock_path'],
            $fx['trust_path'],
            $fx['private_path'],
            'pipeline',
            null,
            new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC')),
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('pipeline-2026-01', $result['key_id']);
        $this->assertSame(1, $result['package_count']);
        $this->assertFileDoesNotExist($destDir . '/stale-old-1.0.0.zip');
        $this->assertFileExists($destDir . '/flexcms-sdk-3.0.0.zip');
        $this->assertFileDoesNotExist($destDir . '/flexcms-extra-3.0.0.zip');

        $cliVerify = $this->runCli([
            '--from', $fx['dist_root'],
            '--root=' . $fx['consumer_root'],
            '--profile=pipeline',
            '--lock=' . $fx['lock_path'],
            '--trust=' . $fx['trust_path'],
            '--private-manifest=' . $fx['private_path'],
            '--now=2026-12-31T00:00:00Z',
            '--verify',
        ]);
        $this->assertSame(0, $cliVerify['code'], $cliVerify['stderr']);

        $materialized = PlatformSyncer::verifyMaterialized(
            $fx['consumer_root'],
            $fx['lock_path'],
            $fx['trust_path'],
            $fx['private_path'],
            'pipeline',
            null,
            new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC')),
        );
        $this->assertTrue($materialized['ok']);
        $this->assertSame(1, $materialized['package_count']);
    }

    public function testRejectsTamperedZipArchive(): void
    {
        $fx = $this->createFixture('pipeline-2026-01');
        $zipPath = $fx['dist_root'] . '/dist/flexcms-sdk-3.0.0.zip';
        $bytes = (string) file_get_contents($zipPath);
        $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 0xFF);
        file_put_contents($zipPath, $bytes);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SHA-256 mismatch');
        PlatformSyncer::verifyBundle(
            $fx['dist_root'],
            $fx['lock_path'],
            $fx['trust_path'],
            $fx['private_path'],
            'pipeline',
            new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC')),
        );
    }

    public function testRejectsDevKeyInPipelineAndProdAndPipelineKeyInProd(): void
    {
        $now = new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC'));

        $devFx = $this->createFixture('dev-2026-01');
        foreach (['pipeline', 'prod'] as $profile) {
            try {
                PlatformSyncer::verifyBundle($devFx['dist_root'], $devFx['lock_path'], $devFx['trust_path'], $devFx['private_path'], $profile, $now);
                $this->fail("Expected dev key to be rejected under profile={$profile}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString("forbidden under --profile={$profile}", $e->getMessage());
            }
        }

        $devOk = PlatformSyncer::verifyBundle($devFx['dist_root'], $devFx['lock_path'], $devFx['trust_path'], $devFx['private_path'], 'dev', $now);
        $this->assertTrue($devOk['ok']);

        $pipeFx = $this->createFixture('pipeline-2026-01');
        try {
            PlatformSyncer::verifyBundle($pipeFx['dist_root'], $pipeFx['lock_path'], $pipeFx['trust_path'], $pipeFx['private_path'], 'prod', $now);
            $this->fail('Expected pipeline key to be rejected under profile=prod');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('forbidden under --profile=prod', $e->getMessage());
        }

        $prodFx = $this->createFixture('prod-2026-01');
        $prodOk = PlatformSyncer::verifyBundle($prodFx['dist_root'], $prodFx['lock_path'], $prodFx['trust_path'], $prodFx['private_path'], 'prod', $now);
        $this->assertTrue($prodOk['ok']);
    }

    public function testRejectsRevokedAndExpiredKeys(): void
    {
        $fx = $this->createFixture('prod-2026-01', revoked: true);
        try {
            PlatformSyncer::verifyBundle(
                $fx['dist_root'],
                $fx['lock_path'],
                $fx['trust_path'],
                $fx['private_path'],
                'prod',
                new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC')),
            );
            $this->fail('Expected revoked key to fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('revoked', $e->getMessage());
        }

        $expiredFx = $this->createFixture('prod-2026-01');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('expired');
        PlatformSyncer::verifyBundle(
            $expiredFx['dist_root'],
            $expiredFx['lock_path'],
            $expiredFx['trust_path'],
            $expiredFx['private_path'],
            'prod',
            new DateTimeImmutable('2030-01-01T00:00:00Z', new DateTimeZone('UTC')),
        );
    }

    public function testRejectsPathTraversalAndSymlinks(): void
    {
        $now = new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC'));
        $fx = $this->createFixture('pipeline-2026-01');

        try {
            PlatformSyncer::resolveSafeDestDir($fx['consumer_root'], '../escape/dist');
            $this->fail('Expected .. traversal in dest to fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Path traversal', $e->getMessage());
        }

        $manifestPath = $fx['dist_root'] . '/manifest.json';
        $manifestBackup = (string) file_get_contents($manifestPath);
        $outside = $this->tmpDir . '/outside-manifest.json';
        file_put_contents($outside, $manifestBackup);
        unlink($manifestPath);
        symlink($outside, $manifestPath);

        try {
            PlatformSyncer::verifyBundle($fx['dist_root'], $fx['lock_path'], $fx['trust_path'], $fx['private_path'], 'pipeline', $now);
            $this->fail('Expected symlinked manifest.json to fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Symlink rejected', $e->getMessage());
        }
        unlink($manifestPath);
        file_put_contents($manifestPath, $manifestBackup);

        $staleLink = $fx['dist_root'] . '/dist/evil.zip';
        symlink($outside, $staleLink);
        try {
            PlatformSyncer::verifyBundle($fx['dist_root'], $fx['lock_path'], $fx['trust_path'], $fx['private_path'], 'pipeline', $now);
            $this->fail('Expected symlink inside dist/ to fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Unexpected non-file entry', $e->getMessage());
        }
    }

    public function testRejectsUnmanifestedStaleFileOnVerify(): void
    {
        $now = new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC'));
        $fx = $this->createFixture('pipeline-2026-01');
        PlatformSyncer::sync($fx['dist_root'], $fx['consumer_root'], $fx['lock_path'], $fx['trust_path'], $fx['private_path'], 'pipeline', null, $now);

        $destDir = $fx['consumer_root'] . '/.private-platform/flexcms/dist';
        file_put_contents($destDir . '/unmanifested-1.0.0.zip', 'extra');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unmanifested or stale file');
        PlatformSyncer::verifyMaterialized($fx['consumer_root'], $fx['lock_path'], $fx['trust_path'], $fx['private_path'], 'pipeline', null, $now);
    }

    public function testRejectsArchiveContainingRepositoriesKey(): void
    {
        $fx = $this->createFixture('pipeline-2026-01', includeRepositoriesInZip: true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("must not contain 'repositories'");
        PlatformSyncer::verifyBundle(
            $fx['dist_root'],
            $fx['lock_path'],
            $fx['trust_path'],
            $fx['private_path'],
            'pipeline',
            new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC')),
        );
    }

    public function testRejectsInvalidSignaturesOverManifestAndPackagesJson(): void
    {
        $now = new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC'));
        $fx = $this->createFixture('pipeline-2026-01');

        foreach (['manifest.json.sig', 'packages.json.sig'] as $sigFile) {
            $path = $fx['dist_root'] . '/' . $sigFile;
            $orig = (string) file_get_contents($path);
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($orig, true, flags: JSON_THROW_ON_ERROR);
            $sigBytes = base64_decode((string) $decoded['signature'], true);
            self::assertIsString($sigBytes);
            $sigBytes[0] = chr(ord($sigBytes[0]) ^ 0xFF);
            $decoded['signature'] = base64_encode($sigBytes);
            file_put_contents($path, json_encode($decoded, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            try {
                PlatformSyncer::verifyBundle($fx['dist_root'], $fx['lock_path'], $fx['trust_path'], $fx['private_path'], 'pipeline', $now);
                $this->fail("Expected corrupted {$sigFile} to fail");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Ed25519 signature verification failed', $e->getMessage());
            }

            file_put_contents($path, $orig);
        }
    }

    /**
     * @return array{dist_root: string, consumer_root: string, lock_path: string, trust_path: string, private_path: string}
     */
    private function createFixture(string $keyId, bool $revoked = false, bool $includeRepositoriesInZip = false): array
    {
        $caseDir = $this->tmpDir . '/case-' . bin2hex(random_bytes(4));
        $distRoot = $caseDir . '/platform-dist';
        $distSubdir = $distRoot . '/dist';
        $consumerRoot = $caseDir . '/consumer';
        mkdir($distSubdir, 0775, true);
        mkdir($consumerRoot, 0775, true);

        $sourceCommit = str_repeat('a', 40);
        $packmanCommit = str_repeat('b', 40);

        $packagesSpec = [
            'flexcms/sdk' => $this->buildZip($distSubdir . '/flexcms-sdk-3.0.0.zip', 'flexcms/sdk', '3.0.0', $includeRepositoriesInZip),
            'flexcms/extra' => $this->buildZip($distSubdir . '/flexcms-extra-3.0.0.zip', 'flexcms/extra', '3.0.0', false),
        ];

        $pubHubPackages = [];
        $manifestPackages = [];
        foreach ($packagesSpec as $pkgName => $meta) {
            $manifestPackages[$pkgName] = [
                'bytes' => $meta['bytes'],
                'file' => 'dist/' . $meta['filename'],
                'layer' => 'foundation',
                'license' => 'MIT',
                'path' => 'core/' . substr($pkgName, strlen('flexcms/')),
                'sha1' => $meta['sha1'],
                'sha256' => $meta['sha256'],
                'version' => '3.0.0',
            ];
            $pubHubPackages[$pkgName] = [
                '3.0.0' => [
                    'name' => $pkgName,
                    'version' => '3.0.0',
                    'dist' => [
                        'type' => 'zip',
                        'url' => 'https://pubhub.flexcms.dev/platform-dist/' . $meta['filename'],
                        'shasum' => $meta['sha1'],
                    ],
                ],
            ];
        }

        $packagesJsonBytes = json_encode(['packages' => $pubHubPackages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $manifest = [
            'canonicalization' => 'rfc8785-jcs',
            'composer_vendors' => [
                [
                    'commit' => $packmanCommit,
                    'license' => 'MIT',
                    'name' => 'packman',
                    'version' => '0.1.4',
                ],
            ],
            'dist_version' => '3.0.0',
            'excluded_vendors' => ['commerz'],
            'format' => 'flexcms.platform-dist-manifest.v1',
            'local_channel' => 'artifact',
            'packages' => $manifestPackages,
            'packages_json' => [
                'bytes' => strlen($packagesJsonBytes),
                'file' => 'packages.json',
                'jcs_sha256' => PlatformDistCrypto::jcsSha256($packagesJsonBytes),
                'sha256' => hash('sha256', $packagesJsonBytes),
            ],
            'signature_algorithm' => 'ed25519',
            'signature_domain_prefix' => 'flexcms.platform-dist.v1\\0',
            'source_commit' => $sourceCommit,
        ];
        $manifestBytes = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $secret = $this->keypairs[$keyId]['secret'];
        file_put_contents($distRoot . '/packages.json', $packagesJsonBytes);
        file_put_contents(
            $distRoot . '/packages.json.sig',
            json_encode(PlatformDistCrypto::signJsonFile('packages.json', $packagesJsonBytes, $keyId, $secret), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
        file_put_contents($distRoot . '/manifest.json', $manifestBytes);
        file_put_contents(
            $distRoot . '/manifest.json.sig',
            json_encode(PlatformDistCrypto::signJsonFile('manifest.json', $manifestBytes, $keyId, $secret), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );

        $trustKeys = [];
        foreach ($this->keypairs as $kid => $kp) {
            $profile = str_starts_with($kid, 'prod-') ? 'prod' : (str_starts_with($kid, 'pipeline-') ? 'pipeline' : 'dev');
            $trustKeys[] = [
                'key_id' => $kid,
                'profile' => $profile,
                'algorithm' => 'ed25519',
                'pubkey' => $kp['public'],
                'not_before' => '2026-01-01T00:00:00Z',
                'not_after' => '2028-12-31T23:59:59Z',
                'revoked' => $revoked && $kid === $keyId,
            ];
        }
        $trustPath = $caseDir . '/platform-trust.json';
        file_put_contents($trustPath, json_encode([
            'format' => 'flexcms.platform-trust-keyring.v1',
            'signature_algorithm' => 'ed25519',
            'signature_domain_prefix' => 'flexcms.platform-dist.v1\\0',
            'canonicalization' => 'rfc8785-jcs',
            'profiles' => [
                'prod' => ['allowed_key_prefixes' => ['prod-'], 'rejected_key_prefixes' => ['pipeline-', 'dev-']],
                'pipeline' => ['allowed_key_prefixes' => ['prod-', 'pipeline-'], 'rejected_key_prefixes' => ['dev-']],
                'dev' => ['allowed_key_prefixes' => ['prod-', 'pipeline-', 'dev-'], 'rejected_key_prefixes' => []],
            ],
            'keys' => $trustKeys,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $lockPath = $caseDir . '/platform-lock.json';
        file_put_contents($lockPath, json_encode([
            'format' => 'flexcrm.platform-lock.v1',
            'platform' => 'flexcms',
            'version' => '3.0.0',
            'source_commit' => $sourceCommit,
            'manifest_sha256' => hash('sha256', $manifestBytes),
            'sig_key_id' => $keyId,
            'dest' => '.private-platform/flexcms/dist',
            'packages' => ['flexcms/sdk'],
            'vendors' => [
                'packman' => ['commit' => $packmanCommit, 'version' => '0.1.4'],
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $privatePath = $caseDir . '/private-packages.json';
        file_put_contents($privatePath, json_encode([
            'schema_version' => 1,
            'repositories' => [
                [
                    'id' => 'packman',
                    'commit' => $packmanCommit,
                    'options' => [
                        'reference' => 'config',
                        'versions' => ['axiomasoft/packman' => '0.1.4'],
                    ],
                    'packages' => [
                        ['name' => 'axiomasoft/packman', 'subdir' => 'packages/core', 'version' => '0.1.4', 'consumers' => ['crm']],
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return [
            'dist_root' => $distRoot,
            'consumer_root' => $consumerRoot,
            'lock_path' => $lockPath,
            'trust_path' => $trustPath,
            'private_path' => $privatePath,
        ];
    }

    /**
     * @return array{filename: string, bytes: int, sha1: string, sha256: string}
     */
    private function buildZip(string $zipPath, string $name, string $version, bool $includeRepositories): array
    {
        $composer = [
            'name' => $name,
            'version' => $version,
            'type' => 'library',
            'license' => 'MIT',
        ];
        if ($includeRepositories) {
            $composer['repositories'] = [['type' => 'path', 'url' => '../other']];
        }

        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('composer.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $zip->close();

        $raw = (string) file_get_contents($zipPath);

        return [
            'filename' => basename($zipPath),
            'bytes' => strlen($raw),
            'sha1' => hash('sha1', $raw),
            'sha256' => hash('sha256', $raw),
        ];
    }

    /**
     * @param list<string> $args
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCli(array $args): array
    {
        $proc = proc_open(
            array_merge([PHP_BINARY, $this->syncBin], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repoRoot,
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
