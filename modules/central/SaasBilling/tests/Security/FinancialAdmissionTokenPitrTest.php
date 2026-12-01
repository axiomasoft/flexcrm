<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Tests\Security;

use FlexCrm\Modules\SaasBilling\Application\VerifyAdmissionTokenHandler;
use FlexCrm\Modules\SaasBilling\Contracts\RlsContextScopePort;
use FlexCrm\Modules\SaasBilling\Domain\BillingAdmissionDeniedException;
use FlexCrm\Modules\SaasBilling\Domain\BillingScope;
use FlexCrm\Modules\SaasBilling\Domain\FinancialAdmissionGuard;
use FlexCrm\Modules\SaasBilling\Infrastructure\FileSecretsAdmissionTokenProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class FinancialAdmissionTokenPitrTest extends TestCase
{
    private const string NOW = '2026-12-01T13:00:00Z';
    private const string VALID_EXPIRY = '2026-12-01T13:05:00+00:00';
    private const string FILE = '/financial-admission.json';
    private const array ANCHOR = [
        'installationRef' => 'installation-a',
        'ownerSessionRef' => 'owner-a',
        'deploymentGeneration' => 41,
        'attachmentGeneration' => 7,
        'authorityEpoch' => 15,
        'state' => 'active',
    ];

    private string $directory;
    private int $driverCalls = 0;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/p82-admission-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        if (is_file($this->directory.self::FILE)) {
            unlink($this->directory.self::FILE);
        }
        rmdir($this->directory);
    }

    public function test_missing_mount_denies_before_the_driver(): void
    {
        $this->assertDenied($this->admission());
    }

    #[DataProvider('expiryCases')]
    public function test_exact_expiry_bounds(string $expiry, bool $allowed): void
    {
        $this->write(['expiresAt' => $expiry]);
        if (!$allowed) {
            $this->assertDenied($this->admission());

            return;
        }

        self::assertSame('accepted', $this->runFinancialEffect($this->admission()));
        self::assertSame(1, $this->driverCalls);
    }

    public static function expiryCases(): iterable
    {
        yield '300 seconds' => [self::VALID_EXPIRY, true];
        yield 'subsecond future' => ['2026-12-01T13:00:00.000001Z', true];
        yield 'expired' => ['2026-12-01T12:59:59Z', false];
        yield 'expires now' => [self::NOW, false];
        yield 'over 300 seconds' => ['2026-12-01T13:05:00.000001Z', false];
        yield 'invalid calendar date' => ['2026-11-31T13:01:00Z', false];
    }

    #[DataProvider('restoreCases')]
    public function test_pitr_generations_deny_before_the_driver(string $staleField, int $restored): void
    {
        $this->write([]);
        $this->assertDenied($this->admission(array_replace(self::ANCHOR, [$staleField => $restored])));
    }

    public static function restoreCases(): iterable
    {
        yield 'deployment' => ['deploymentGeneration', 40];
        yield 'attachment' => ['attachmentGeneration', 6];
        yield 'authority' => ['authorityEpoch', 14];
    }

    #[DataProvider('invalidClaims')]
    public function test_untrusted_or_malformed_claims_deny_before_the_driver(array $claims): void
    {
        $this->write($claims);
        $this->assertDenied($this->admission());
    }

    public static function invalidClaims(): iterable
    {
        yield 'different owner session' => [['ownerSessionRef' => 'owner-old']];
        yield 'different process' => [['processRef' => 'process-b']];
        yield 'different installation' => [['installationRef' => 'installation-b']];
        yield 'empty nonce' => [['nonce' => '']];
        yield 'unknown field' => [['environment' => 'test']];
        yield 'disallowed mode' => [['permittedModes' => ['recovery']]];
        yield 'unknown mode' => [['permittedModes' => ['active', 'administrative']]];
        yield 'object in place of a mode list' => [['permittedModes' => (object) ['0' => 'active']]];
        yield 'quoted generation' => [['deploymentGeneration' => '41']];
    }

    public function test_duplicate_fields_deny_before_the_driver(): void
    {
        $this->write([]);
        $valid = file_get_contents($this->directory.self::FILE);
        file_put_contents($this->directory.self::FILE, '{"nonce":"another",'.substr($valid, 1));
        $this->assertDenied($this->admission());
    }

    public function test_external_driver_requires_transaction_level_zero(): void
    {
        $this->write([]);
        $db = $this->createStub(Connection::class);
        $db->method('transactionLevel')->willReturn(1);
        $this->expectException(LogicException::class);
        try {
            $this->runFinancialEffect($this->admission(connections: [$db]));
        } finally {
            self::assertSame(0, $this->driverCalls);
        }
    }

    private function assertDenied(VerifyAdmissionTokenHandler $admission): void
    {
        try {
            $this->runFinancialEffect($admission);
            self::fail('An invalid financial admission reached the driver.');
        } catch (BillingAdmissionDeniedException) {
            self::assertSame(0, $this->driverCalls);
        }
    }

    private function write(array $overrides): void
    {
        $base = array_diff_key(self::ANCHOR, ['state' => true]) + [
            'permittedModes' => ['active'],
            'processRef' => 'process-a',
            'expiresAt' => self::VALID_EXPIRY,
            'nonce' => 'nonce-a',
        ];
        file_put_contents(
            $this->directory.self::FILE,
            json_encode(array_replace($base, $overrides), JSON_THROW_ON_ERROR),
        );
    }

    private function admission(array $anchor = self::ANCHOR, array $connections = []): VerifyAdmissionTokenHandler
    {
        $databases = $this->createStub(DatabaseManager::class);
        $databases->method('getConnections')->willReturn($connections);
        $scope = $this->createStub(RlsContextScopePort::class);
        $scope->method('read')->willReturn($anchor);

        return new VerifyAdmissionTokenHandler(
            new FileSecretsAdmissionTokenProvider($databases, $scope, $this->directory),
            new FinancialAdmissionGuard(),
            new MockClock(self::NOW),
            'process-a',
        );
    }

    private function runFinancialEffect(VerifyAdmissionTokenHandler $admission): string
    {
        $admission->handle(new BillingScope('installation-a', 'seller-a', 'test'), 'active');
        $this->driverCalls++;

        return 'accepted';
    }
}
