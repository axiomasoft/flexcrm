<?php

declare(strict_types=1);

namespace FlexCrm\Tests\Crm\Qualification;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Attendance\Domain\T13TimesheetAggregator;
use FlexCrm\Modules\Calendar\Application\Services\BookResourceHandler;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Contracts\CalendarDirectoryStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQuery;
use FlexCrm\Modules\Calendar\Contracts\ResourceBooking;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\ResourceBookingConflictMapper;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Verticals\Construction\Domain\Problems\ConstructionProblems;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 4).'/modules/crm/Calendar/tests/bootstrap.php';
require_once dirname(__DIR__, 4).'/modules/crm/Attendance/src/Domain/T13TimesheetAggregator.php';
require_once dirname(__DIR__, 4).'/modules/verticals/Construction/src/Domain/Problems/ConstructionProblems.php';

/** Fast qualification of domain and database contracts used by the PostgreSQL race suites. */
final class Wave15GistConcurrencyE2eTest extends TestCase
{
    private const MODULES = __DIR__.'/../../../../modules';

    public function testCalendarExclusionProtectsHeldAndConfirmedIntervals(): void
    {
        $sql = file_get_contents(self::MODULES.'/crm/Calendar/src/Infrastructure/Eloquent/calendar-tables.sql');
        self::assertMatchesRegularExpression(
            "/EXCLUDE USING gist \(resource_id ext\.gist_uuid_ops WITH =, slot WITH &&\) WHERE \(status IN \('held','confirmed'\)\)/",
            $sql,
        );
        self::assertSame([409, 'cal.resource.slot_conflict'], $this->calendarConflict());
    }

    public function testRecurringBookingIsRejectedBeforeStorage(): void
    {
        $access = $this->createMock(AccessPipeline::class);
        $access->expects(self::never())->method('prepare');
        $booking = new BookResourceHandler(
            $this->createStub(ScopedDatabasePort::class),
            $access,
            $this->createStub(CalendarQuery::class),
            $this->createStub(CalendarDirectoryStore::class),
            $this->createStub(CalendarEventStore::class),
            $this->createStub(ResourceBooking::class),
            new CalendarWakeupScheduler($this->createStub(WakeupScheduler::class)),
            new ResourceBookingConflictMapper(),
        );

        try {
            $booking->book(['rrule' => 'FREQ=WEEKLY'], 'recurrence-test');
            self::fail('Recurring booking should have failed.');
        } catch (DomainProblem $error) {
            self::assertSame([422, 'cal.resource.recurring_not_supported_v1'], [$error->httpStatus(), $error->errorCode]);
        }
    }

    public function testAttendanceExclusionAllowsTheSameEmployeeInDifferentCompanies(): void
    {
        $sql = file_get_contents(self::MODULES.'/crm/Attendance/src/Infrastructure/Eloquent/attendance-tables.sql');
        self::assertMatchesRegularExpression(
            '/CONSTRAINT excl_att_absences_no_overlap EXCLUDE USING gist \(company_id WITH =, user_id WITH =, period WITH &&\)/',
            $sql,
        );
    }

    public function testAutoClosedAttendanceIsUnconfirmedAndUnpayableInT13(): void
    {
        $aggregator = new T13TimesheetAggregator();
        $session = (object) [
            'id' => 'session', 'status' => 'auto_closed',
            'started_at' => '2027-01-15T09:00:00+03:00', 'stopped_at' => '2027-01-15T17:00:00+03:00',
        ];
        $unconfirmed = $aggregator->aggregate([$session], [], []);
        self::assertSame([['letter_code' => 'НН', 'numeric_code' => 30, 'payable_minutes' => 0]], $unconfirmed['codes']);
        self::assertSame(0, $unconfirmed['worked_minutes']);

        $session->status = 'confirmed';
        $confirmed = $aggregator->aggregate([$session], [], []);
        self::assertSame([['letter_code' => 'Я', 'numeric_code' => 1, 'payable_minutes' => 480]], $confirmed['codes']);
        self::assertSame(480, $confirmed['worked_minutes']);
    }

    public function testKsActReservesHeadroomInLockOrderAndMapsConflict(): void
    {
        $sql = file_get_contents(self::MODULES.'/verticals/Construction/src/Infrastructure/Eloquent/guards.sql');
        self::assertMatchesRegularExpression('/ORDER BY id ASC FOR NO KEY UPDATE.*?INTO base_used, total_used/s', $sql);
        self::assertStringContainsString("a.status = 'pending_sign' OR a.signed_at IS NOT NULL", $sql);
        $overbilling = ConstructionProblems::databaseProblem('23514', 'CNS_OVERBILLING_LIMIT_EXCEEDED');
        self::assertSame(409, $overbilling->httpStatus());
        self::assertSame('construction.overbilling_limit_exceeded', $overbilling->errorCode);
        self::assertSame('cns_overbilling_limit_exceeded', $overbilling->legacyV1Code());
        $legalHold = ConstructionProblems::databaseProblem('55000', 'CNS_LEGAL_HOLD_402FZ');
        self::assertSame(423, $legalHold->httpStatus());
        self::assertSame('construction.legal_hold_402fz', $legalHold->errorCode);
        self::assertSame('cns_legal_hold_402fz', $legalHold->legacyV1Code());
    }

    private function calendarConflict(): array
    {
        $violation = new \PDOException();
        $violation->errorInfo = ['23P01'];
        try {
            (new ResourceBookingConflictMapper())->map($violation);
            self::fail('A PostgreSQL exclusion violation should map to a booking conflict.');
        } catch (DomainProblem $error) {
            return [$error->httpStatus(), $error->errorCode];
        }
    }
}
