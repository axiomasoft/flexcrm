<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ExecuteWakeupAction;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Domain\Wakeup\StaleWakeupLease;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PgWakeupRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupClaimer;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/WakeupAndSavedViewsPostgresTestCase.php';

#[Group('WakeupAndSavedViews')]
final class WakeupFairLateralAndStaleLeaseFenceTest extends WakeupAndSavedViewsPostgresTestCase
{
    public function testBurstDoesNotStarveOtherTypes(): void
    {
        $analytics = WakeupTypeRegistry::AnalyticsRollup;
        $approval = WakeupTypeRegistry::ApprovalSla;
        $this->tenantTx($this->runtime, function ($db) use ($analytics, $approval): void {
            foreach ([[$analytics, 500], [$approval, 5]] as [$kind, $count]) {
                $db->insert(<<<'SQL'
                    INSERT INTO tasks.sys_wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at)
                    SELECT ?, ?, concat('fair:', n), 'task', ?, clock_timestamp() - interval '1 hour', clock_timestamp() - interval '1 hour'
                    FROM generate_series(1, CAST(? AS int)) n
                    SQL, [$this->company, $kind->value, $this->actor, $count]);
            }
        });
        $leases = $this->tenantTx($this->worker, fn ($db) =>
            (new WakeupClaimer())->claim($db, 'fair-worker', [$analytics, $approval], 20, 60));
        $byKind = array_count_values(array_map(static fn ($lease): string => $lease->wakeup->type->value, $leases));
        self::assertSame(20, $byKind[$analytics->value]);
        self::assertSame(5, $byKind[$approval->value]);
    }

    public function testTakeoverRollsBackAStaleWorkersDomainMutation(): void
    {
        $type = WakeupTypeRegistry::TimerAutocap;
        $this->tenantTx($this->runtime, fn ($db) => (new PgWakeupRepository())->schedule($db, $this->company, $this->job($type, 'fence')));
        $repository = new WakeupClaimer();
        [$stale] = $this->tenantTx($this->worker, fn ($db) => $repository->claim($db, 'paused', [$type], 1, 60));
        $this->worker->statement('CREATE TEMP TABLE wakeup_test_effect (id uuid PRIMARY KEY)');
        // A separate physical connection can take over while the original still has its effects transaction open.
        $takeover = $this->newWorkerConnection();
        $handler = $this->createMock(WakeupHandlerInterface::class);
        $handler->method('type')->willReturn($type);
        $handler->expects(self::once())->method('handle')->willReturnCallback(function (ConnectionInterface $db) use (
            $stale, $type, $repository, $takeover,
        ): WakeupOutcome {
            $db->insert('INSERT INTO pg_temp.wakeup_test_effect VALUES (?)', [$stale->id]);
            $this->tenantTx($this->runtime, fn ($writer) => $writer->update(
                "UPDATE tasks.sys_wakeups SET available_at = statement_timestamp() - interval '1 second',
                    lease_expires_at = statement_timestamp() - interval '1 second' WHERE id = ?",
                [$stale->id],
            ));
            [$next] = $this->tenantTx($takeover, fn ($tx) => $repository->claim($tx, 'takeover', [$type], 1, 60));
            self::assertSame($stale->id, $next->id);
            self::assertNotSame($stale->leaseToken, $next->leaseToken);

            return WakeupOutcome::Done;
        });
        try {
            $this->tenantTx($this->worker, fn ($db) =>
                (new ExecuteWakeupAction($repository))->execute($db, $this->scope(), $stale, $handler));
            self::fail('Expected stale-lease rollback.');
        } catch (StaleWakeupLease) {
            self::assertSame(0, (int) $this->worker->scalar('SELECT count(*) FROM pg_temp.wakeup_test_effect'));
        }
    }
}
