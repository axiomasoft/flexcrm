<?php

declare(strict_types=1);

namespace FlexChassis\Runtime\Tests;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Runtime\ProgressHeartbeat;
use FlexChassis\Runtime\Tenancy\TenantBindingAdapter;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use FlexChassis\Testing\TestResourceGuard;
use FlexChassis\Testing\UnsafeDatabaseTargetException;
use InvalidArgumentException;
use PDO;
use Pdo\Pgsql;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleRoute;

/**
 * Mandatory regression suite for Bug #13 & S17-5:
 * - ProgressHeartbeat::isFresh() depends strictly on monotonic_ns + boot_id, ignoring wall-clock mtime shifts.
 * - TenantBindingAdapter accepts safe optional PDO attributes (ATTR_TIMEOUT, ATTR_ERRMODE), rejects
 *   dangerous attributes (ATTR_STATEMENT_CLASS), and rejects routes expired against PG clock_timestamp() (StaleRoute).
 * - TestResourceGuard::assertConfirmed() rejects null/empty/mismatched confirmations via hash_equals().
 * - TenantRefBridge exposes neutral toHostUuid() validated via UuidV7.
 */
final class MonotonicClockAndPdoOptionsTest extends TestCase
{
    private const string INCARNATION = '0194f3a0-0001-7000-8000-000000000001';
    private const string GENERATION = '0123456789abcdef0123456789abcdef';

    public function testProgressHeartbeatIgnoresWallClockShiftAndEnforcesBootIdAndMonotonicWindow(): void
    {
        $dir = sys_get_temp_dir().'/hb-mono-'.bin2hex(random_bytes(6));
        $monoNs = 50_000_000_000;
        $bootId = 'boot-1111';

        $heartbeat = new ProgressHeartbeat(
            $dir,
            static function () use (&$monoNs): int {
                return $monoNs;
            },
            static function () use (&$bootId): string {
                return $bootId;
            },
        );

        try {
            $heartbeat->mark('worker');
            self::assertTrue($heartbeat->isFresh('worker', 120));

            // Shifting wall-clock mtime 10 days into the past or future must NOT affect monotonic freshness!
            touch($dir.'/worker', time() - 864000);
            self::assertTrue($heartbeat->isFresh('worker', 120));
            touch($dir.'/worker', time() + 864000);
            self::assertTrue($heartbeat->isFresh('worker', 120));

            // Advancing monotonic clock within 120s keeps heartbeat fresh; beyond 120s marks stale.
            $monoNs += 120 * 1_000_000_000;
            self::assertTrue($heartbeat->isFresh('worker', 120));
            $monoNs += 1;
            self::assertFalse($heartbeat->isFresh('worker', 120));

            // Different Linux boot_id invalidates heartbeat immediately even at delta = 0.
            $heartbeat->mark('worker');
            self::assertTrue($heartbeat->isFresh('worker', 120));
            $bootId = 'boot-2222';
            self::assertFalse($heartbeat->isFresh('worker', 120));
        } finally {
            if (is_file($dir.'/worker')) {
                unlink($dir.'/worker');
            }
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    public function testTenantBindingAdapterAllowsSafePdoOptionsRejectsUnsafeOptionsAndEnforcesPgClockExpiry(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = rtrim(strtr(base64_encode(sodium_crypto_sign_publickey($keypair)), '+/', '-_'), '=');

        $expected = new BindingExpectation('pg:acc-1', self::INCARNATION, '7');
        $signed = $this->signRoute([
            'resource_ref' => 'pg:acc-1',
            'incarnation' => self::INCARNATION,
            'route_revision' => '7',
            'recovery_generation' => self::GENERATION,
            'cluster_id' => 'pg-main',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'acc_test',
            'key_id' => 'k1',
            'expires_at' => 1_700_000_050,
        ], $secretKey);

        $baseOptions = [
            Pgsql::ATTR_DISABLE_PREPARES => true,
            PDO::ATTR_PERSISTENT => false,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        $baseRoute = [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'acc_test',
            'username' => 'cell_runtime',
            'password' => 'secret',
            'options' => $baseOptions,
        ];

        // 1. Positive: safe optional PDO options + unexpired pg_now_sec (1_700_000_040 < 1_700_000_050) succeed.
        $adapterOk = new TenantBindingAdapter(
            ['k1' => $publicKey],
            fn (): PDO => $this->makeVerifiedPdo(pgNowSec: 1_700_000_040),
            static fn (): int => 1_700_000_000,
        );
        $verified = $adapterOk->verify(new BindingVerificationInput(
            $expected,
            $adapterOk->fromRoute($baseRoute, ['signed_route' => $signed, 'recovery_generation' => self::GENERATION]),
        ));
        self::assertSame(self::GENERATION, $verified->recoveryGeneration);

        // 2. Negative: PDO::ATTR_STATEMENT_CLASS is rejected with BindingMismatch.
        $badRoute = $baseRoute;
        $badRoute['options'][PDO::ATTR_STATEMENT_CLASS] = [PDOStatement::class, []];
        try {
            $adapterOk->verify(new BindingVerificationInput(
                $expected,
                $adapterOk->fromRoute($badRoute, ['signed_route' => $signed, 'recovery_generation' => self::GENERATION]),
            ));
            self::fail('Expected BindingMismatch for disallowed PDO::ATTR_STATEMENT_CLASS.');
        } catch (BindingMismatch) {
            $this->addToAssertionCount(1);
        }

        // 3. Negative: PHP clock lags behind (1_700_000_000 < 1_700_000_050), but PG clock_timestamp()
        //    is at 1_700_000_060 >= expires_at -> StaleRoute!
        $adapterStalePg = new TenantBindingAdapter(
            ['k1' => $publicKey],
            fn (): PDO => $this->makeVerifiedPdo(pgNowSec: 1_700_000_060),
            static fn (): int => 1_700_000_000,
        );
        $this->expectException(StaleRoute::class);
        $adapterStalePg->verify(new BindingVerificationInput(
            $expected,
            $adapterStalePg->fromRoute($baseRoute, ['signed_route' => $signed, 'recovery_generation' => self::GENERATION]),
        ));
    }

    public function testTestResourceGuardAssertConfirmedRejectsEmptyAndMismatchedStrings(): void
    {
        TestResourceGuard::assertConfirmed('acc_1234567890abcdef_sim_1234abcd', 'acc_1234567890abcdef_sim_1234abcd');
        $this->addToAssertionCount(1);

        foreach ([
            ['acc_1234567890abcdef_sim_1234abcd', null],
            ['acc_1234567890abcdef_sim_1234abcd', ''],
            ['acc_1234567890abcdef_sim_1234abcd', 'acc_1234567890abcdef_sim_99999999'],
            ['', ''],
        ] as [$db, $confirmation]) {
            try {
                TestResourceGuard::assertConfirmed($db, $confirmation);
                self::fail('Expected UnsafeDatabaseTargetException for invalid confirmation.');
            } catch (UnsafeDatabaseTargetException $e) {
                self::assertSame(99, $e->getCode());
            }
        }
    }

    public function testTenantRefBridgeUsesNeutralToHostUuidAndUuidV7Validation(): void
    {
        $bridge = new TenantRefBridge('account:ref-1', self::INCARNATION);
        self::assertSame('account:ref-1', $bridge->toDomainTenantRef());
        self::assertSame(self::INCARNATION, $bridge->toHostUuid());
        self::assertTrue(TenantRefBridge::isUuidV7(self::INCARNATION));

        $this->expectException(InvalidArgumentException::class);
        new TenantRefBridge('account:ref-1', 'not-a-uuid-v7');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function signRoute(array $payload, string $secretKey): array
    {
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR), zeroFloat: true);
        $sig = sodium_crypto_sign_detached("tenant-route-descriptor/v1\0".$canonical, $secretKey);
        $payload['signature'] = rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');

        return $payload;
    }

    private function makeVerifiedPdo(int $pgNowSec): PDO
    {
        $identityStmt = $this->createStub(PDOStatement::class);
        $identityStmt->method('fetch')->willReturn([
            'database' => 'acc_test',
            'login' => 'cell_runtime',
            'role' => 'cell_runtime',
            'rolsuper' => false,
            'rolbypassrls' => false,
            'rolcanlogin' => true,
            'rolcreatedb' => false,
            'rolcreaterole' => false,
            'rolreplication' => false,
        ]);

        $markerStmt = $this->createStub(PDOStatement::class);
        $markerStmt->method('execute')->willReturn(true);
        $markerStmt->method('fetch')->willReturnOnConsecutiveCalls(
            ['recovery_generation' => self::GENERATION, 'pg_now_sec' => $pgNowSec],
            false,
        );

        $pdo = $this->createStub(PDO::class);
        $pdo->method('getAttribute')->willReturnCallback(static fn (int $attr): mixed => match ($attr) {
            PDO::ATTR_DRIVER_NAME => 'pgsql',
            PDO::ATTR_PERSISTENT => false,
            default => null,
        });
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('query')->willReturn($identityStmt);
        $pdo->method('prepare')->willReturn($markerStmt);

        return $pdo;
    }
}
