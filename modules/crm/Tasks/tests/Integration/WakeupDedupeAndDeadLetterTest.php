<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PgWakeupRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupClaimer;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/WakeupAndSavedViewsPostgresTestCase.php';

#[Group('WakeupAndSavedViews')]
final class WakeupDedupeAndDeadLetterTest extends WakeupAndSavedViewsPostgresTestCase
{
    public function testDedupeThroughLeaseAndRetryToDeadLetter(): void
    {
        $repository = new PgWakeupRepository();
        $type = WakeupTypeRegistry::IndexDrop;
        $job = $this->job($type, 'dedupe');
        $schedule = fn (): string => $this->tenantTx($this->runtime, fn ($db): string => $repository->schedule($db, $this->company, $job));
        $id = $schedule();
        self::assertSame($id, $schedule());
        $this->tenantTx($this->runtime, fn ($db) => $db->update('UPDATE tasks.sys_wakeups SET max_attempts = 2 WHERE id = ?', [$id]));

        $leases = new WakeupClaimer();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            [$lease] = $this->tenantTx($this->worker, fn ($db) => $leases->claim($db, 'dedupe-worker', [$type], 1, 60));
            self::assertSame($id, $lease->id);
            self::assertSame($attempt, $lease->attempts);
            self::assertSame($id, $schedule());
            self::assertTrue($this->tenantTx($this->worker, fn ($db) => $leases->complete($db, $lease, WakeupOutcome::Retry)));
        }
        self::assertSame('dead_letter', $this->tenantTx($this->runtime,
            fn ($db) => $db->scalar('SELECT status FROM tasks.sys_wakeups WHERE id = ?', [$id], false)));
        self::assertNotSame($id, $schedule());
    }
}
