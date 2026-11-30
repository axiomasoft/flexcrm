<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ExecuteWakeupAction;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ScheduleWakeupAction;
use FlexCrm\Modules\Tasks\Application\Wakeup\WakeupLeasePort;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Contracts\WakeupHandlerInterface;
use FlexCrm\Modules\Tasks\Contracts\WakeupPort;
use FlexCrm\Modules\Tasks\Domain\Wakeup\StaleWakeupLease;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

#[Group('WakeupAndSavedViews')]
final class WakeupActionsTest extends TestCase
{
    private const string ID = '0194f3a0-0002-7000-8000-000000000003';

    #[DataProvider('invalidBodies')]
    public function testMalformedOrUnapprovedSchedulesNeverReachTheRepository(array $change): void
    {
        $port = $this->createMock(WakeupPort::class);
        $port->expects(self::never())->method('schedule');
        $port->expects(self::never())->method('cancel');
        $this->expectException(WireError::class);
        $this->expectExceptionCode(422);
        (new ScheduleWakeupAction($port))->execute($this->createStub(ConnectionInterface::class), self::ID,
            (object) ($change + $this->request()));
    }

    /** @return iterable<string, array{array}> */
    public static function invalidBodies(): iterable
    {
        yield 'non-caller job type' => [['wakeup_type' => 'crm.analytics_rollup']];
        yield 'missing absolute timezone' => [['due_at' => '2026-01-01T10:00:00']];
        yield 'invalid date' => [['due_at' => '2026-02-31T10:00:00Z']];
        yield 'array payload' => [['payload_json' => []]];
        yield 'injected tenant' => [['company_id' => self::ID]];
        yield 'null action' => [['action' => null]];
    }

    public function testSchedulesAckReminderAndPreservesPayloadObject(): void
    {
        $port = $this->createMock(WakeupPort::class);
        $port->expects(self::once())->method('schedule')->willReturnCallback(
            static function (ConnectionInterface $db, string $company, WakeupSchedule $wakeup): string {
                self::assertSame(self::ID, $company);
                self::assertSame(WakeupTypeRegistry::AckReminder, $wakeup->type);
                self::assertSame('{}', json_encode($wakeup->payload, JSON_THROW_ON_ERROR));

                return self::ID;
            });
        $reply = (new ScheduleWakeupAction($port))->execute($this->createStub(ConnectionInterface::class), self::ID,
            (object) $this->request());
        self::assertSame(self::ID, $reply->wakeup_id);
    }

    public function testFailedCompletionThrowsInsideTheEffectsTransaction(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $lease = new WakeupContext(self::ID, self::ID, new WakeupSchedule(WakeupTypeRegistry::AckReminder, 'job',
            'soc.post', self::ID, new DateTimeImmutable(), (object) []), 'worker', '1', new DateTimeImmutable(), 1, 0.0);
        $scope = new ScopeContext('flexcrm', self::ID, 'test', self::ID, ScopeMode::Scoped, [self::ID],
            null, null, SchemaSearchPath::from(['tasks']));
        $repo = $this->createMock(WakeupLeasePort::class);
        $repo->expects(self::once())->method('active')->with($db, $lease)->willReturn(true);
        $repo->expects(self::once())->method('complete')->with($db, $lease, WakeupOutcome::Done)->willReturn(false);
        $handler = $this->createMock(WakeupHandlerInterface::class);
        $handler->method('type')->willReturn(WakeupTypeRegistry::AckReminder);
        $handler->expects(self::once())->method('handle')->with($db, $scope, $lease)->willReturn(WakeupOutcome::Done);

        $this->expectException(StaleWakeupLease::class);
        (new ExecuteWakeupAction($repo))->execute($db, $scope, $lease, $handler);
    }

    private function request(): array
    {
        return ['wakeup_type' => 'soc.ack_reminder', 'dedupe_key' => 'announcement:24',
            'entity_type' => 'soc.post', 'entity_id' => self::ID, 'due_at' => '2026-01-01T10:00:00Z', 'payload_json' => (object) []];
    }
}
