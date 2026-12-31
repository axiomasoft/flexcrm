<?php

declare(strict_types=1);

namespace FlexCrm\Tools\Tests\Unit;

use FlexCrm\Tools\Platform\VendorParityVerifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class VendorParityTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repoRoot = dirname(__DIR__, 3);
    }

    public function testCommittedManifestsPassVendorParityAndMatchExpectedPins(): void
    {
        $lock = $this->readJson($this->repoRoot . '/architecture/manifests/platform-lock.json');
        $private = $this->readJson($this->repoRoot . '/architecture/manifests/private-packages.json');

        $result = VendorParityVerifier::verify($lock, $private);
        $this->assertSame(5, $result['checked_vendors']);

        /** @var list<array<string, mixed>> $repos */
        $repos = $private['repositories'];
        $byId = [];
        foreach ($repos as $repo) {
            $byId[(string) $repo['id']] = $repo;
        }

        $this->assertSame('569323ba78e75b9a2b89dfab624d830659fa6c5b', $byId['chatom']['commit']);
        $this->assertSame('909b7472e57af20eb65e85bbc7434a2c912655bb', $byId['packman']['commit']);
        $this->assertSame('098d2fc66831b326a1dc481503beb439d559a060', $byId['azguard']['commit']);
        $this->assertSame('cab9863a02b4f8b1ea80287fb214e3b92511d332', $byId['vaulter']['commit']);
        $this->assertSame('6f29e3f6d51c0c31b6046cedb8321281c1f30f25', $byId['tenant']['commit']);

        /** @var array<string, mixed> $policy */
        $policy = $private['policy'];
        $this->assertSame('0.1.4', $policy['packman_version']);

        /** @var list<array<string, mixed>> $tenantPackages */
        $tenantPackages = $byId['tenant']['packages'];
        foreach ($tenantPackages as $pkg) {
            $this->assertStringStartsWith('php/', (string) $pkg['subdir']);
        }
    }

    public function testFailsOnVendorCommitMismatchBetweenLockAndPrivatePackages(): void
    {
        $lock = $this->readJson($this->repoRoot . '/architecture/manifests/platform-lock.json');
        $private = $this->readJson($this->repoRoot . '/architecture/manifests/private-packages.json');
        /** @var array<string, array<string, mixed>> $vendors */
        $vendors = $lock['vendors'];
        $vendors['packman']['commit'] = str_repeat('1', 40);
        $lock['vendors'] = $vendors;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("split-brain for 'packman'");
        VendorParityVerifier::verify($lock, $private);
    }

    public function testFailsOnUndocumentedDistVendorCommitDivergence(): void
    {
        $lock = $this->readJson($this->repoRoot . '/architecture/manifests/platform-lock.json');
        $private = $this->readJson($this->repoRoot . '/architecture/manifests/private-packages.json');
        $distManifest = [
            'composer_vendors' => [
                [
                    'name' => 'tenant',
                    'commit' => str_repeat('2', 40),
                    'version' => '1.0.0',
                ],
            ],
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Undocumented vendor commit divergence for 'tenant'");
        VendorParityVerifier::verify($lock, $private, $distManifest);
    }

    public function testFailsOnVendorVersionMismatch(): void
    {
        $lock = $this->readJson($this->repoRoot . '/architecture/manifests/platform-lock.json');
        $private = $this->readJson($this->repoRoot . '/architecture/manifests/private-packages.json');
        /** @var list<array<string, mixed>> $repos */
        $repos = $private['repositories'];
        foreach ($repos as $idx => $repo) {
            if (($repo['id'] ?? null) === 'packman') {
                /** @var list<array<string, mixed>> $pkgs */
                $pkgs = $repo['packages'];
                $pkgs[0]['version'] = '0.1.2';
                $repos[$idx]['packages'] = $pkgs;
            }
        }
        $private['repositories'] = $repos;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Vendor version mismatch for 'axiomasoft/packman'");
        VendorParityVerifier::verify($lock, $private);
    }

    public function testFailsOnPackageNameCollisionBetweenPlatformAndPrivatePackages(): void
    {
        $lock = $this->readJson($this->repoRoot . '/architecture/manifests/platform-lock.json');
        $private = $this->readJson($this->repoRoot . '/architecture/manifests/private-packages.json');
        /** @var list<string> $packages */
        $packages = $lock['packages'];
        $packages[] = 'axiomasoft/packman';
        $lock['packages'] = $packages;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Package name collision');
        VendorParityVerifier::verify($lock, $private);
    }

    public function testFailsWhenSharedVendorMissingFromPrivatePackages(): void
    {
        $lock = $this->readJson($this->repoRoot . '/architecture/manifests/platform-lock.json');
        $private = $this->readJson($this->repoRoot . '/architecture/manifests/private-packages.json');
        /** @var list<array<string, mixed>> $repos */
        $repos = $private['repositories'];
        $private['repositories'] = array_values(array_filter(
            $repos,
            static fn (array $r): bool => ($r['id'] ?? null) !== 'chatom',
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Shared vendor 'chatom' from platform-lock.json is missing");
        VendorParityVerifier::verify($lock, $private);
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }
}
