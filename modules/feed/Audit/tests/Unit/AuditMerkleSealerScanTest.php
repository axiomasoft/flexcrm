<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Tests\Unit;

use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Application\Services\AuditMerkleSealer;
use FlexCrm\Modules\Audit\Contracts\AuditAnchor;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use FlexCrm\Modules\Audit\Domain\AuditRedactor;
use FlexCrm\Modules\Audit\Infrastructure\Security\JcsAuditCanonicalizer;
use FlexCrm\Modules\Audit\Tests\Support\AuditFixture as Fixture;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use PHPUnit\Framework\TestCase;

final class AuditMerkleSealerScanTest extends TestCase
{
    public function testSealSkipsMonthsOlderThanTheGraceWindowBeforeLatestSeal(): void
    {
        $polled = $this->seal(latest: 'sys_audit_log_2026_06', withRow: false);

        self::assertSame(['sys_audit_log_2025_12', 'sys_audit_log_2026_06', 'sys_audit_log_2026_07'], $polled);
    }

    public function testSealStillReadsTheLatestPartitionWhenItHasUnsealedRows(): void
    {
        $polled = $this->seal(latest: 'sys_audit_log_2026_06', withRow: true);

        self::assertSame(['sys_audit_log_2025_12', 'sys_audit_log_2026_06'], $polled);
    }

    public function testSealWalksEveryAttachedMonthWhenTheChainHasNoRoot(): void
    {
        $polled = $this->seal(latest: null, withRow: false);

        self::assertSame([
            'sys_audit_log_2024_01',
            'sys_audit_log_2025_12',
            'sys_audit_log_2026_06',
            'sys_audit_log_2026_07',
        ], $polled);
    }

    public function testSealDoesNotHideRowsWhenTheLatestPartitionIsNoLongerAttached(): void
    {
        $polled = $this->seal(latest: 'sys_audit_log_2099_01', withRow: false);

        self::assertSame([
            'sys_audit_log_2024_01',
            'sys_audit_log_2025_12',
            'sys_audit_log_2026_06',
            'sys_audit_log_2026_07',
        ], $polled);
    }

    /** @return list<string> */
    private function seal(?string $latest, bool $withRow): array
    {
        $polled = [];
        $canonical = new AuditCanonicalRow(new JcsAuditCanonicalizer(new JcsCanonicalizer()));
        $row = (new AuditRedactor())->redact(Fixture::input(), Fixture::COMPANY, Fixture::ENTITY, [
            'type' => 'human', 'id' => Fixture::ACTOR, 'active_role_id' => Fixture::ROLE,
        ], null) + ['id' => Fixture::ENTITY, 'seq' => '12', 'tx_id' => '42', 'created_at' => '2026-06-02T00:00:00.000000Z'];
        $row['leaf_hash'] = bin2hex($canonical->leaf($row));

        $log = $this->createMock(AuditLogRepository::class);
        $log->method('poll')->willReturnCallback(function (mixed $scope, AuditCursor $cursor, int $limit, ?AuditPartition $partition) use (&$polled, $withRow, $row): array {
            self::assertNotNull($partition);
            $polled[] = $partition->name;

            return $withRow && $partition->name === 'sys_audit_log_2026_06' ? [$row] : [];
        });
        $seals = $this->createMock(AuditSeals::class);
        $seals->method('pending')->willReturn(null);
        $seals->method('latestChainHash')->willReturn(str_repeat('0', 64));
        $seals->method('latestPartition')->willReturn($latest);
        $seals->method('cursor')->willReturn(new AuditCursor());
        $seals->expects($withRow ? self::once() : self::never())->method('stage')->willReturn(false);
        $partitions = $this->createMock(AuditPartitions::class);
        $partitions->method('attached')->willReturn([
            new AuditPartition('sys_audit_log_2024_01'),
            new AuditPartition('sys_audit_log_2025_12'),
            new AuditPartition('sys_audit_log_2026_06'),
            new AuditPartition('sys_audit_log_2026_07'),
        ]);
        $sealer = new AuditMerkleSealer(
            $log,
            $seals,
            $partitions,
            $this->createStub(AuditSigner::class),
            $this->createStub(AuditAnchor::class),
            $canonical,
        );

        self::assertFalse($sealer->seal(Fixture::scope(role: null)));

        return $polled;
    }
}
