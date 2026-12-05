<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexCrm\Modules\Calendar\Infrastructure\Repositories\PgCalendarRepository;
use Illuminate\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/bootstrap.php';

final class CalendarFreeBusyRangeQueryTest extends TestCase
{
    private const string COMPANY = '0194f3a0-1000-7000-8000-000000000002';
    private const string OTHER_COMPANY = '0194f3a0-1000-7000-8000-0000000000aa';
    private const string ACTOR = '0194f3a0-1000-7000-8000-000000000003';
    private const string CALENDAR_A = '0194f3a0-1000-7000-8000-000000000010';
    private const string CALENDAR_B = '0194f3a0-1000-7000-8000-000000000011';

    public function testBusyReadsEveryAuthorizedCalendarOnceWithItsOwningCompany(): void
    {
        $slot = (object) [
            'calendar_id' => self::CALENDAR_A,
            'slot' => '["2026-06-02 10:00:00+00","2026-06-02 11:00:00+00")',
            'transparency' => 'opaque',
            'status' => 'confirmed',
        ];
        $db = $this->connection([
            [
                $this->calendar(self::CALENDAR_A, self::COMPANY),
                $this->calendar(self::CALENDAR_B, self::OTHER_COMPANY),
            ],
            [$slot],
        ]);
        $from = new DateTimeImmutable('2026-06-01T00:00:00Z');
        $until = new DateTimeImmutable('2026-07-01T00:00:00Z');

        $busy = (new PgCalendarRepository(new CalendarAclResolver()))->busy(
            $db, $this->scope(), [self::CALENDAR_B, self::CALENDAR_A, self::CALENDAR_B], $from, $until,
        );

        self::assertCount(2, $db->queries);
        self::assertStringContainsString('cal_calendars', $db->queries[0][0]);
        self::assertFalse($db->queries[1][2]);
        self::assertStringContainsString('cal_event_instances', $db->queries[1][0]);
        self::assertStringContainsString('(company_id, calendar_id) IN ((?::uuid, ?::uuid), (?::uuid, ?::uuid))', $db->queries[1][0]);
        self::assertStringContainsString("status <> 'cancelled'", $db->queries[1][0]);
        self::assertStringContainsString("transparency = 'opaque'", $db->queries[1][0]);
        self::assertSame([
            self::OTHER_COMPANY, self::CALENDAR_B,
            self::COMPANY, self::CALENDAR_A,
            $from->format(DATE_ATOM), $until->format(DATE_ATOM),
        ], $db->queries[1][1]);
        self::assertSame([], $busy[self::CALENDAR_B]);
        self::assertCount(1, $busy[self::CALENDAR_A]);
        self::assertFalse(property_exists($busy[self::CALENDAR_A][0], 'calendar_id'));
        self::assertSame('opaque', $busy[self::CALENDAR_A][0]->transparency);
    }

    public function testBusyDoesNotScanInstancesWhenACalendarIsNotVisible(): void
    {
        $db = $this->connection([[$this->calendar(self::CALENDAR_A, self::COMPANY)]]);

        try {
            (new PgCalendarRepository(new CalendarAclResolver()))->busy(
                $db, $this->scope(), [self::CALENDAR_A, self::CALENDAR_B],
                new DateTimeImmutable('2026-06-01T00:00:00Z'), new DateTimeImmutable('2026-06-02T00:00:00Z'),
            );
            self::fail('Expected a missing calendar to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('calendar.event_not_found', $problem->errorCode);
        }

        self::assertCount(1, $db->queries);
        self::assertStringNotContainsString('cal_event_instances', $db->queries[0][0]);
    }

    public function testBusyRejectsAnUnboundedWindowBeforeReading(): void
    {
        $db = $this->connection([]);

        try {
            (new PgCalendarRepository(new CalendarAclResolver()))->busy(
                $db, $this->scope(), [self::CALENDAR_A],
                new DateTimeImmutable('2026-06-01T00:00:00Z'), new DateTimeImmutable('2026-08-03T00:00:00Z'),
            );
            self::fail('Expected a window longer than 62 days to be rejected.');
        } catch (DomainProblem $problem) {
            self::assertSame('calendar.validation_failed', $problem->errorCode);
        }

        self::assertSame([], $db->queries);
    }

    /**
     * @param list<list<object>> $script
     */
    private function connection(array $script): Connection
    {
        return new class(new PDO('sqlite::memory:'), $script) extends Connection {
            /** @var list<array{0: string, 1: array<int, mixed>, 2: bool}> */
            public array $queries = [];

            /** @param list<list<object>> $script */
            public function __construct(PDO $pdo, private array $script)
            {
                parent::__construct($pdo);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                $this->queries[] = [$query, $bindings, $useReadPdo];

                return array_shift($this->script) ?? [];
            }
        };
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', self::COMPANY, 'fixture', self::COMPANY, ScopeMode::Scoped, [self::COMPANY],
            self::ACTOR, null, SchemaSearchPath::from(['office_ops', 'pg_temp']), scopeGucNoun: 'company');
    }

    private function calendar(string $id, string $company): object
    {
        return (object) [
            'id' => $id, 'company_id' => $company, 'owner_user_id' => self::ACTOR,
            'company_default_acl' => 'none', 'kind' => 'personal', 'share_rank' => 0,
        ];
    }
}
