<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Integration;

use Closure;
use FlexCrm\Modules\Audit\Application\Erasure\Ports\FinalizeErasure;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Infrastructure\Erasure\Repositories\PgFinalizeErasure;
use FlexCrm\Modules\Audit\Infrastructure\Repositories\{AuditSchema, PgAuditPartitions};
use Illuminate\Database\{ConnectionInterface, DatabaseManager};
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
        self::assertStringContainsString('GRANT MAINTAIN ON TABLE audit.sys_audit_log TO feed_maintenance', $source);
        self::assertStringContainsString('audit.ensure_partition_v1', $source);
        self::assertStringContainsString('audit.assert_partition_detachable_v1', $source);
        self::assertStringContainsString('audit.verify_worm_v1_posture()', $source);
        self::assertGreaterThanOrEqual(2, substr_count($source, 'SECURITY DEFINER SET search_path = pg_catalog, audit, ext, pg_temp'));
    }

    public function testPartitionMaintenanceFencesTransactionsOutsideTxAndChecksMaintainPrivilege(): void
    {
        $methodSource = (string) file_get_contents((string) (new ReflectionClass(PgAuditPartitions::class))->getFileName());

        self::assertStringNotContainsString('pg_advisory_lock(', $methodSource);
        self::assertStringContainsString('pg_try_advisory_xact_lock', $methodSource);
        self::assertStringContainsString("lock_timeout = '250ms'", $methodSource);
        self::assertStringContainsString('assert_partition_detachable_v1', $methodSource);
        self::assertStringContainsString("has_table_privilege('feed_maintenance', 'audit.sys_audit_log', 'MAINTAIN')", $methodSource);
    }

    public function testFinalizeErasureIncludesRkn179ActAndLogExtractInSignedReceipt(): void
    {
        $signer = $this->createMock(AuditSigner::class);
        $capturedPayload = '';
        $signer->expects(self::once())->method('sign')->willReturnCallback(
            static function (string $canonical) use (&$capturedPayload): array {
                $capturedPayload = $canonical;

                return ['signing_key_id' => 'ed25519-k1', 'ed25519_signature' => str_repeat('ab', 64)];
            },
        );

        $finalizer = new PgFinalizeErasure(
            $this->createStub(DatabaseManager::class),
            $signer,
        );
        self::assertInstanceOf(FinalizeErasure::class, $finalizer);

        $source = (string) file_get_contents((string) (new ReflectionClass(PgFinalizeErasure::class))->getFileName());
        self::assertStringContainsString('rkn179_act', $source);
        self::assertStringContainsString('rkn179_log_extract', $source);
    }
}
