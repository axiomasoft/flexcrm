<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Feature;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Calendar\Application\Services\MeetingPairService;
use FlexCrm\Modules\Calendar\Contracts\MeetingActivityStore;
use FlexCrm\Modules\Calendar\Contracts\MeetingPairPort;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\PgCalendarEventRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use PDOException;

require_once __DIR__.'/CalendarPostgresTestCase.php';

require_once dirname(__DIR__).'/bootstrap.php';

final class MeetingPairLockOrderAndPublicConsentTest extends CalendarPostgresTestCase
{
    public function testAdvisoryContentionReturns409BeforeLockingRows(): void
    {
        $id = UuidV7::generate();
        $one = new PostgresConnection($this->runtime());
        $two = new PostgresConnection($this->runtime());
        $one->beginTransaction();
        $two->beginTransaction();
        $this->scope($one->getPdo());
        $this->scope($two->getPdo());
        $key = unpack('N', hash('sha256', $id, true))[1];
        try {
            self::assertTrue($one->scalar('SELECT pg_try_advisory_xact_lock(9010, ?::integer)',
                [$key > 2147483647 ? $key - 4294967296 : $key], false));
            (new PgCalendarEventRepository())->lock($two, $id);
            self::fail('Expected nonblocking lock contention.');
        } catch (CalendarProblem $error) {
            self::assertSame([409, 'command_in_progress'], [$error->status, $error->errorCode]);
        } finally {
            $one->rollBack();
            $two->rollBack();
        }
    }

    public function testEventLockPrecedesCrmWriteAndLink(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('transactionLevel')->willReturn(1);
        $calls = [];
        $event = (object) ['company_id' => $this->company];
        $events = $this->createMock(MeetingPairPort::class);
        $events->expects(self::once())->method('lock')->willReturnCallback(static function () use (&$calls, $event): object {
            $calls[] = 'event';

            return $event;
        });
        $activities = $this->createMock(MeetingActivityStore::class);
        $activities->expects(self::once())->method('sync')->willReturnCallback(static function () use (&$calls): string {
            $calls[] = 'activity';

            return 'activity';
        });
        $events->expects(self::once())->method('link')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'link';
        });
        $scope = new ScopeContext('flexcrm', $this->account, 'fixture', $this->company, ScopeMode::Scoped,
            [$this->company], $this->actor, $this->actor, SchemaSearchPath::from(['office_ops', 'pg_temp']));
        (new MeetingPairService($events, $activities))->sync($db, $scope, 'event', 'deal');
        self::assertSame(['event', 'activity', 'link'], $calls);
    }

    public function testExternalGuestConfirmationWithoutConsentFailsUnderRuntimeRole(): void
    {
        $db = $this->runtime();
        $db->beginTransaction();
        $this->scope($db);
        try {
            $type = $db->prepare("INSERT INTO office_ops.cal_booking_types
                (company_id, slug, public_token, assignment_mode, pdn_consent_version, pdn_consent_text_sha256)
                VALUES (?, 'consultation', ?, 'single', 'v1', ?) RETURNING id");
            $hash = hash('sha256', $this->company);
            $type->execute([$this->company, $hash, $hash]);
            $db->prepare("INSERT INTO office_ops.cal_booking_holds
                (company_id, booking_type_id, booking_group_id, assigned_host_user_id, slot, status, held_until, guest_capability_hash)
                VALUES (?, ?, ?, ?, tstzrange(now(), now() + interval '30 minutes', '[)'), 'confirmed', now(), ?)")
                ->execute([$this->company, $type->fetchColumn(), UuidV7::generate(), $this->actor, $hash]);
            self::fail('Expected mandatory consent CHECK to reject confirmation.');
        } catch (PDOException $error) {
            self::assertSame('23514', $error->errorInfo[0]);
        } finally {
            $db->rollBack();
        }
    }
}
