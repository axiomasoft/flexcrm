<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use FlexCrm\Modules\Sales\Infrastructure\Partitions\TimelinePartitionManager;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\PgTimelineReader;
use FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories\TimelineWriter;
use Illuminate\Database\PostgresConnection;
use PDO;

require_once __DIR__.'/CrmTimelinePostgresTestCase.php';

final class TimelinePartitionAndDetachTest extends CrmTimelinePostgresTestCase
{
    public function testChildrenHaveForcedRlsAndNoDefaultPartition(): void
    {
        $rows = self::admin()->query(<<<'SQL'
            SELECT c.relrowsecurity, c.relforcerowsecurity, pg_get_expr(c.relpartbound, c.oid) AS bounds
            FROM pg_catalog.pg_inherits i JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
            WHERE i.inhparent IN ('crm.crm_timeline'::regclass, 'crm.crm_timeline_targets'::regclass)
            SQL)->fetchAll(PDO::FETCH_ASSOC);
        self::assertGreaterThanOrEqual(8, count($rows));
        foreach ($rows as $row) {
            self::assertTrue($row['relrowsecurity']);
            self::assertTrue($row['relforcerowsecurity']);
            self::assertNotSame('DEFAULT', $row['bounds']);
        }
    }

    public function testVisibilityPrecedesLateralLimitAcrossDuplicateTargets(): void
    {
        $this->transaction(function (PostgresConnection $db, TenantSqlGuard $guard): void {
            $writer = new TimelineWriter($guard);
            $reader = new PgTimelineReader();
            $targets = [new TimelineTarget('deal', UuidV7::generate()), new TimelineTarget('contact', UuidV7::generate())];
            $clock = (new DateTimeImmutable('now'))->modify('first day of this month')->setTime(12, 0);
            for ($i = 0; $i < 110; $i++) {
                $visibility = $i < 55 ? TimelineVisibility::Record : ($i % 2 === 0 ? TimelineVisibility::Finance : TimelineVisibility::PrivateAuthor);
                $writer->append($db, new TimelineEntryDto($this->companyA, $clock->modify('+'.$i.' seconds'),
                    'tsk.updated', $visibility, 'crm', $targets, UuidV7::generate()));
            }
            $page = $reader->page($db, $this->companyA, $targets, $this->actor, TimelineVisibility::allowed(false), null);
            self::assertCount(51, $page);
            self::assertSame(['public_to_record'], array_values(array_unique(array_column($page, 'visibility_scope'))));
            $cursor = new \FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor($page[49]['id'], new DateTimeImmutable($page[49]['occurred_at']));
            $next = $reader->page($db, $this->companyA, $targets, $this->actor, TimelineVisibility::allowed(false), $cursor);
            self::assertCount(5, $next);
            self::assertSame($page[50]['id'], $next[0]['id']);
        });
    }

    public function testExpiredTargetPartitionsDetachBeforeEntriesInAutocommit(): void
    {
        $pdo = self::admin();
        $pdo->exec('SET ROLE crm_core_owner');
        $range = "FOR VALUES FROM ('1990-01-01T00:00:00Z') TO ('1990-02-01T00:00:00Z')";
        try {
            $pdo->exec("CREATE TABLE crm.crm_timeline_y1990m01 PARTITION OF crm.crm_timeline $range");
            $pdo->exec("CREATE TABLE crm.crm_timeline_targets_y1990m01 PARTITION OF crm.crm_timeline_targets $range");
            $pdo->exec('ALTER TABLE crm.crm_timeline_targets DETACH PARTITION crm.crm_timeline_targets_y1990m01 CONCURRENTLY');
            self::assertTrue((bool) $pdo->query(<<<'SQL'
                SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_inherits
                    WHERE inhparent = 'crm.crm_timeline'::regclass AND inhrelid = 'crm.crm_timeline_y1990m01'::regclass)
                SQL)->fetchColumn());
            $pdo->exec('ALTER TABLE crm.crm_timeline DETACH PARTITION crm.crm_timeline_y1990m01 CONCURRENTLY');
            self::assertSame(0, (int) $pdo->query(<<<'SQL'
                SELECT count(*) FROM pg_catalog.pg_inherits
                WHERE inhrelid IN ('crm.crm_timeline_targets_y1990m01'::regclass, 'crm.crm_timeline_y1990m01'::regclass)
                SQL)->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS crm.crm_timeline_targets_y1990m01, crm.crm_timeline_y1990m01');
        }
    }

    public function testConcurrentDetachMustStartOutsideTransaction(): void
    {
        $this->transaction(function (PostgresConnection $db): void {
            $this->expectException(\LogicException::class);
            (new TimelinePartitionManager())->detach($db, $db, new DateTimeImmutable('2000-01-01T00:00:00 UTC'), 'resource', 'incarnation', 'generation');
        });
    }
}
