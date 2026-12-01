<?php

declare(strict_types=1);

namespace FlexChassis\Kernel\Tests\Unit;

use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexChassis\Kernel\Database\LocalPortTransactionGuard;
use FlexChassis\Kernel\Database\MigrationDownGuard;
use FlexChassis\Kernel\Database\UnsafeMigrationDownException;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Tests\Support\FakePgConnection;
use Opis\JsonSchema\Validator;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExternalIoGuardAndAllowlistSchemaTest extends TestCase
{
    public function test_external_io_guard_throws_inside_laravel_tx_and_raw_pdo_tx_and_passes_outside(): void
    {
        // Outside transaction: passes
        $db = new FakePgConnection;
        ExternalIoGuard::assertOutsideTransaction($db, 's3.put_object');
        $this->addToAssertionCount(1);

        // Inside Laravel transaction (transactionLevel > 0): throws RuntimeException
        $db->beginTransaction();
        try {
            try {
                ExternalIoGuard::assertOutsideTransaction($db, 's3.put_object');
                $this->fail('Expected RuntimeException inside active Laravel transaction.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('S04 violation', $e->getMessage());
                $this->assertStringContainsString('s3.put_object', $e->getMessage());
            }
        } finally {
            $db->rollBack();
        }

        // Inside raw PDO::beginTransaction() (transactionLevel === 0, PDO::inTransaction() === true): throws RuntimeException
        $rawPdo = new PDO('sqlite::memory:');
        $rawConn = new FakePgConnection($rawPdo);
        $rawPdo->beginTransaction();
        try {
            $this->assertSame(0, $rawConn->transactionLevel());
            $this->assertTrue($rawPdo->inTransaction());

            try {
                ExternalIoGuard::assertOutsideTransaction($rawConn, 'http.webhook_egress');
                $this->fail('Expected RuntimeException inside raw PDO transaction.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('S04 violation', $e->getMessage());
                $this->assertStringContainsString('http.webhook_egress', $e->getMessage());
            }
        } finally {
            $rawPdo->rollBack();
        }
    }

    public function test_in_tx_allowlist_manifest_validates_against_json_schema_and_jcs_signature_is_deterministic(): void
    {
        $repoRoot = dirname(__DIR__, 4);
        $this->ensureOpisValidatorLoaded($repoRoot);

        $schemaPath = $repoRoot.'/architecture/schemas/in-tx-allowlist.schema.json';
        $manifestPath = $repoRoot.'/architecture/manifests/in-tx-allowlist.json';

        $this->assertFileExists($schemaPath);
        $this->assertFileExists($manifestPath);

        $schema = json_decode((string) file_get_contents($schemaPath), false, 512, JSON_THROW_ON_ERROR);
        $manifestObj = json_decode((string) file_get_contents($manifestPath), false, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $manifestArr */
        $manifestArr = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        $validator = new Validator();

        // 1) Unsigned manifest validates with 0 errors
        $result = $validator->validate($manifestObj, $schema);
        $this->assertTrue($result->isValid(), 'in-tx-allowlist.json must be valid against in-tx-allowlist.schema.json');

        // 2) Signed manifest with JCS HMAC-SHA256 signature also validates with 0 errors
        $secret = 'deterministic-test-hmac-secret-32b';
        $signature = LocalPortTransactionGuard::signAllowlist($manifestArr, $secret);
        $expectedCanonical = (new JcsCanonicalizer())->canonicalizeValue($manifestArr, zeroFloat: true);
        $this->assertSame(hash_hmac('sha256', $expectedCanonical, $secret), $signature);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $signature);

        $signedObj = clone $manifestObj;
        $signedObj->signature = $signature;
        $signedResult = $validator->validate($signedObj, $schema);
        $this->assertTrue($signedResult->isValid(), 'Signed in-tx-allowlist manifest must be valid against schema');

        // 3) Negative: entry missing both method and methods must fail schema oneOf
        $missingMethod = json_decode((string) file_get_contents($manifestPath), false, 512, JSON_THROW_ON_ERROR);
        unset($missingMethod->entries[0]->method);
        $this->assertFalse($validator->validate($missingMethod, $schema)->isValid());

        // 4) Negative: entry specifying BOTH method and methods must fail schema oneOf
        $bothMethods = json_decode((string) file_get_contents($manifestPath), false, 512, JSON_THROW_ON_ERROR);
        $bothMethods->entries[0]->methods = ['sync'];
        $this->assertFalse($validator->validate($bothMethods, $schema)->isValid());
    }

    public function test_migration_down_guard_configured_policy_enforces_hash_equals_confirmation(): void
    {
        $db = new FakePgConnection;
        $db->databaseName = 'ephemeral_test_42';
        $db->ownershipComment = 'custom-owner:run-42';

        $cfg = [
            'app.env' => 'testing',
            'database.connections.tenant_direct.host' => '127.0.0.1',
            'database.connections.tenant_direct.database' => 'ephemeral_test_42',
            'database.connections.tenant_direct.migration_down_guard' => [
                'environments' => ['testing'],
                'host_allowlist' => ['127.0.0.1'],
                'database_patterns' => ['/^ephemeral_test_[0-9]+$/'],
                'comment_prefix' => 'custom-owner:',
                'confirm_env' => 'CONFIRM_TARGET_DB',
            ],
        ];
        $cfgResolver = static fn (string $k, mixed $d = null): mixed => $cfg[$k] ?? $d;

        // Matching confirmation passes
        MigrationDownGuard::assertAllowed(
            'tenant_direct',
            null,
            $db,
            static fn (string $k): ?string => $k === 'CONFIRM_TARGET_DB' ? 'ephemeral_test_42' : null,
            $cfgResolver,
        );
        $this->addToAssertionCount(1);

        // Mismatched confirmation throws UnsafeMigrationDownException with code 99
        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);
        MigrationDownGuard::assertAllowed(
            'tenant_direct',
            null,
            $db,
            static fn (string $k): ?string => $k === 'CONFIRM_TARGET_DB' ? 'ephemeral_test_99' : null,
            $cfgResolver,
        );
    }

    private function ensureOpisValidatorLoaded(string $repoRoot): void
    {
        if (class_exists(Validator::class)) {
            return;
        }

        foreach ([$repoRoot.'/tools/vendor/autoload.php', $repoRoot.'/vendor/autoload.php'] as $autoload) {
            if (is_file($autoload)) {
                require_once $autoload;
                if (class_exists(Validator::class)) {
                    return;
                }
            }
        }
    }
}
