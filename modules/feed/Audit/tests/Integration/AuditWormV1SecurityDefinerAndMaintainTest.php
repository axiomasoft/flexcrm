<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Integration;

use FlexChassis\Kernel\Scope\{SchemaSearchPath, ScopeContext, ScopeMode, TenantBindingExpectation};
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\{ErasureAuditEvidence, FinalizeErasure};
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgFinalizeErasure;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\{AuditSchema, PgAuditPartitions};
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class AuditWormV1SecurityDefinerAndMaintainTest extends TestCase
{
    public function testAuditSchemaUsesWormV1SecurityDefinerAndMaintainPrivilegeWithoutLegacyRole(): void
    {
        $sql = (new ReflectionClass(AuditSchema::class))->getMethod('install')->getFileName();
        $source = $sql === false ? '' : (string) file_get_contents($sql);

        self::assertStringNotContainsString('comms_social_maintenance', $source);
        self::assertStringNotContainsString('GRANT CREATE ON SCHEMA', $source);
        self::assertStringContainsString('audit.legal_holds', $source);
        self::assertStringContainsString('audit.sys_audit_partition_claims', $source);
        self::assertStringContainsString('GRANT MAINTAIN ON TABLE audit.sys_audit_log TO feed_maintenance', $source);
        self::assertStringContainsString('audit.ensure_partition_v1', $source);
        self::assertStringContainsString('audit.assert_partition_detachable_v1', $source);
        self::assertStringContainsString('audit.verify_worm_v1_posture()', $source);

        $matches = preg_match_all(
            '/SECURITY\s+DEFINER\s+SET\s+search_path\s*=\s*pg_catalog,\s*audit,\s*ext,\s*pg_temp/is',
            $source,
        );
        self::assertGreaterThanOrEqual(4, $matches);
    }

    public function testPartitionMaintenanceFencesTransactionsOutsideTxAndChecksMaintainPrivilege(): void
    {
        $methodSource = (string) file_get_contents((string) (new ReflectionClass(PgAuditPartitions::class))->getFileName());

        self::assertStringNotContainsString('pg_advisory_lock(', $methodSource);
        self::assertStringNotContainsString("'feed_maintenance', 'feed_migrator'", $methodSource);
        self::assertStringContainsString("ALLOWED_DDL_ROLES = ['feed_owner', 'feed_migrator']", $methodSource);
        self::assertStringContainsString('SET LOCAL ROLE feed_owner', $methodSource);
        self::assertStringContainsString('SET ROLE feed_owner', $methodSource);
        self::assertStringContainsString('pg_try_advisory_xact_lock', $methodSource);
        self::assertStringContainsString('sys_audit_partition_claims', $methodSource);
        self::assertStringContainsString("lock_timeout = '250ms'", $methodSource);
        self::assertStringContainsString('assert_partition_detachable_v1', $methodSource);
        self::assertStringContainsString("has_table_privilege('feed_maintenance', oid, 'MAINTAIN')", $methodSource);
    }

    public function testFinalizeErasureIncludesRkn179ActAndLogExtractInSignedReceipt(): void
    {
        $secretsDir = sys_get_temp_dir().'/audit-worm-test-'.bin2hex(random_bytes(4));
        mkdir($secretsDir, 0700, true);
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        try {
            file_put_contents($secretsDir.'/erasure-subject-salt.json', json_encode([
                'active' => 'salt-k1',
                'keys' => ['salt-k1' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
            file_put_contents($secretsDir.'/erasure-signing.json', json_encode([
                'active' => 'ed25519-k1',
                'keys' => ['ed25519-k1' => base64_encode($secretKey)],
            ], JSON_THROW_ON_ERROR));

            $capturedInsertBindings = [];
            $queryBuilder = $this->createStub(Builder::class);
            $queryBuilder->method('where')->willReturnSelf();
            $queryBuilder->method('whereRaw')->willReturnSelf();
            $queryBuilder->method('update')->willReturn(1);

            $db = $this->createStub(ConnectionInterface::class);
            $db->method('transactionLevel')->willReturn(0);
            $db->method('table')->willReturn($queryBuilder);
            $db->method('selectOne')->willReturn((object) ['binding_ok' => true, 'backend_pid' => 4242]);
            $db->method('insert')->willReturn(true);
            $db->method('scalar')->willReturnCallback(
                static function (string $sql, array $bindings = []) use (&$capturedInsertBindings): mixed {
                    if (str_contains($sql, 'audit.audit_merkle_members')) {
                        return 77;
                    }
                    if (str_contains($sql, 'INSERT INTO audit.sys_erasure_receipts')) {
                        $capturedInsertBindings = $bindings;

                        return '0195a1b2-0000-7000-8000-000000009999';
                    }

                    return null;
                },
            );

            $audit = $this->createMock(ErasureAuditEvidence::class);
            $audit->expects(self::once())->method('appendRecord')->willReturn('0195a1b2-0000-7000-8000-000000008888');

            $finalizer = new PgFinalizeErasure($db, $audit, new FileSecrets($secretsDir));
            self::assertInstanceOf(FinalizeErasure::class, $finalizer);

            $scope = new ScopeContext(
                gucPrefix: 'flexcrm',
                accountId: '0195a1b2-0000-7000-8000-000000000001',
                incarnation: 'v1',
                scopeId: '0195a1b2-0000-7000-8000-000000000002',
                scopeMode: ScopeMode::Scoped,
                visibleScopeIds: ['0195a1b2-0000-7000-8000-000000000002'],
                actorId: '0195a1b2-0000-7000-8000-000000000003',
                activeRoleId: '0195a1b2-0000-7000-8000-000000000004',
                searchPath: SchemaSearchPath::from(['comms', 'social', 'audit', 'integration', 'ext', 'pg_temp']),
                scopeGucNoun: 'company',
                binding: new TenantBindingExpectation('account:0195a1b2-0000-7000-8000-000000000001', 'v1', '1'),
            );
            $job = [
                'id' => '0195a1b2-0000-7000-8000-000000000010',
                'subject_id' => '0195a1b2-0000-7000-8000-000000000020',
                'erasure_mode' => 'anonymize_business_context',
                'phase' => 6,
                'spaces_checked' => ['chatom_ent', 'chatom_msg', 'chatom_omni'],
                'cell_receipts_json' => [
                    'messenger' => ['operation_id' => 'op-msg', 'status' => 'completed', 'holds' => []],
                    'files' => ['operation_id' => 'op-files', 'status' => 'completed', 'holds' => []],
                    'ai' => ['operation_id' => 'op-ai', 'status' => 'completed', 'holds' => []],
                ],
            ];

            $result = $finalizer->complete($scope, $job, 'lease-token-1');
            self::assertSame('completed', $result['status']);
            self::assertSame('0195a1b2-0000-7000-8000-000000009999', $result['receipt_id']);
            self::assertCount(7, $capturedInsertBindings);

            $payloadJson = (string) $capturedInsertBindings[5];
            $signatureHex = (string) $capturedInsertBindings[6];
            $signatureBin = hex2bin($signatureHex);
            self::assertIsString($signatureBin);
            self::assertTrue(sodium_crypto_sign_verify_detached($signatureBin, $payloadJson, $publicKey));

            $decoded = json_decode($payloadJson, true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('rkn179_act', $decoded);
            self::assertArrayHasKey('rkn179_log_extract', $decoded);
            self::assertCount(10, $decoded['rkn179_act']);
            self::assertCount(5, $decoded['rkn179_log_extract']);
        } finally {
            @unlink($secretsDir.'/erasure-subject-salt.json');
            @unlink($secretsDir.'/erasure-signing.json');
            @rmdir($secretsDir);
        }
    }
}
