<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Concurrency;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Calendar\Application\Services\BookResourceHandler;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQueryPort;
use FlexCrm\Modules\Calendar\Contracts\ResourceBookingPort;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use FlexCrm\Modules\Calendar\Domain\ResourceBookingConflictMapper;
use FlexCrm\Modules\Calendar\Tests\Feature\CalendarPostgresTestCase;
use FlexCrm\Modules\Tasks\Contracts\WakeupPort;
use PDO;
use PDOException;

require_once dirname(__DIR__).'/Feature/CalendarPostgresTestCase.php';

require_once dirname(__DIR__).'/bootstrap.php';

final class ResourceBookingGistConcurrencyTest extends CalendarPostgresTestCase
{
    public function testConcurrentOverlapsConflictAndAdjacentBookingsSucceed(): void
    {
        $db = $this->runtime();
        $db->beginTransaction();
        $this->scope($db);
        $calendar = $db->prepare("INSERT INTO office_ops.cal_calendars (company_id, name, kind, caldav_uri)
            VALUES (?, 'Conference', 'resource', ?) RETURNING id");
        $calendar->execute([$this->company, $this->company]);
        $calendarId = $calendar->fetchColumn();
        $resource = $db->prepare("INSERT INTO office_ops.cal_resources (company_id, calendar_id, kind, code, capacity)
            VALUES (?, ?, 'meeting_room', 'room', 8) RETURNING id");
        $resource->execute([$this->company, $calendarId]);
        $resourceId = $resource->fetchColumn();
        $db->commit();
        unset($calendar, $resource, $db);

        try {
            self::assertSame(['201', '409 cal.resource.slot_conflict'], $this->race($resourceId));
            $db = $this->runtime();
            $db->beginTransaction();
            $this->scope($db);
            self::assertSame('201', $this->insert($db, $resourceId, 'adjacent', '11:00', '12:00'));
            $db->rollBack();
        } finally {
            $db = $this->runtime();
            $db->beginTransaction();
            $this->scope($db);
            $db->prepare('DELETE FROM office_ops.cal_resource_bookings WHERE resource_id = ?')->execute([$resourceId]);
            $db->prepare('DELETE FROM office_ops.cal_resources WHERE id = ?')->execute([$resourceId]);
            $db->prepare('DELETE FROM office_ops.cal_calendars WHERE id = ?')->execute([$calendarId]);
            $db->commit();
        }
    }

    public function testRecurringBookingIsRejectedBeforeAuthorizationOrStorage(): void
    {
        $handler = new BookResourceHandler(
            $this->createStub(ScopedDatabasePort::class), $this->createStub(AccessPipelinePort::class),
            $this->createStub(CalendarQueryPort::class), $this->createStub(CalendarDirectoryStore::class),
            $this->createStub(CalendarEventStore::class), $this->createStub(ResourceBookingPort::class),
            new CalendarWakeupScheduler($this->createStub(WakeupPort::class)), new ResourceBookingConflictMapper(),
        );
        try {
            $handler->book(['rrule' => 'FREQ=WEEKLY'], 'repeat');
            self::fail('Expected recurring booking rejection.');
        } catch (CalendarProblem $error) {
            self::assertSame([422, 'cal.resource.recurring_not_supported_v1'], [$error->status, $error->errorCode]);
        }
    }

    private function race(string $resource): array
    {
        $workers = [];
        for ($i = 0; $i < 2; ++$i) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            self::assertIsArray($pair);
            [$parent, $child] = $pair;
            $pid = pcntl_fork();
            self::assertGreaterThanOrEqual(0, $pid);
            if ($pid === 0) {
                fclose($parent);
                foreach ($workers as [$inherited]) {
                    fclose($inherited);
                }
                $db = $this->runtime();
                $db->beginTransaction();
                $this->scope($db);
                fwrite($child, 'r');
                if (fread($child, 1) !== 's') {
                    exit(2);
                }
                $result = $this->insert($db, $resource, 'race-'.$i, '10:00', '11:00');
                $result === '201' ? $db->commit() : $db->rollBack();
                fwrite($child, $result);
                fclose($child);
                exit(0);
            }
            fclose($child);
            stream_set_timeout($parent, 15);
            $workers[] = [$parent, $pid];
        }

        foreach ($workers as [$socket]) {
            self::assertSame('r', fread($socket, 1));
        }
        foreach ($workers as [$socket]) {
            fwrite($socket, 's');
        }
        $results = [];
        foreach ($workers as [$socket, $pid]) {
            $results[] = stream_get_contents($socket);
            fclose($socket);
            pcntl_waitpid($pid, $status);
            self::assertSame(0, pcntl_wexitstatus($status));
        }
        sort($results);

        return $results;
    }

    private function insert(PDO $db, string $resource, string $key, string $start, string $end): string
    {
        try {
            $db->prepare("INSERT INTO office_ops.cal_resource_bookings
                (company_id, resource_id, booked_by, slot, status, idempotency_key)
                VALUES (?, ?, ?, tstzrange(?::timestamptz, ?::timestamptz, '[)'), 'confirmed', ?)")
                ->execute([$this->company, $resource, $this->actor, "2027-01-15 $start+00", "2027-01-15 $end+00", $key]);

            return '201';
        } catch (PDOException $error) {
            try {
                (new ResourceBookingConflictMapper())->map($error);
            } catch (CalendarProblem $problem) {
                self::assertSame('The resource is unavailable for this slot.', $problem->getMessage());

                return $problem->status.' '.$problem->errorCode;
            }
        }
    }
}
