<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexCrm\Modules\Calendar\Application\Queries\ResolveProductionCalendarRangeInput;
use FlexCrm\Modules\Calendar\Application\Queries\ResolveProductionCalendarRangeQuery;
use FlexCrm\Modules\Calendar\Application\Services\EchoLoopSuppressionService;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\TimeSlotRange;
use FlexCrm\Modules\Calendar\Infrastructure\CalDav\SabreDavCalendarGateway;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgWorkCalendarRepository;
use FlexCrm\Modules\Calendar\Infrastructure\Recurrence\RlanvinCalendarRruleExpander;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/bootstrap.php';

final class RuFederalCalendar2026AndEchoLoopTest extends TestCase
{
    public function test_ru_federal_2026_returns_247_working_118_off_4_preholiday_and_1972_hours(): void
    {
        $query = new ResolveProductionCalendarRangeQuery(new PgWorkCalendarRepository());
        $result = $query->execute(
            new ResolveProductionCalendarRangeInput(
                fromDate: '2026-01-01',
                toDate: '2026-12-31',
                calendarCode: 'RU_FEDERAL',
            ),
            $this->makeContext(),
        );

        self::assertSame('RU_FEDERAL', $result->calendarCode);
        self::assertCount(365, $result->days);
        self::assertSame(247, $result->workingDays);
        self::assertSame(118, $result->weekendAndHolidayDays);
        self::assertSame(4, $result->preHolidayShortDays);
        self::assertSame(118_320, $result->totalWorkMinutes);
        self::assertSame(1_972, $result->totalWorkHours);
    }

    public function test_sabredav_gateway_returns_quoted_etag_and_incremental_sync_changes(): void
    {
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('select')->willReturn([
            (object) [
                'id' => KernelUuidV7::generate(),
                'company_id' => '0194f3a0-1000-7000-8000-000000000002',
                'calendar_id' => '0194f3a0-1000-7000-8000-000000000010',
                'sync_token_seq' => 2,
                'object_uri' => 'meeting-1.ics',
                'change_kind' => 'added',
                'quoted_etag' => hash('sha256', 'v1'),
            ],
            (object) [
                'id' => KernelUuidV7::generate(),
                'company_id' => '0194f3a0-1000-7000-8000-000000000002',
                'calendar_id' => '0194f3a0-1000-7000-8000-000000000010',
                'sync_token_seq' => 3,
                'object_uri' => 'meeting-2.ics',
                'change_kind' => 'modified',
                'quoted_etag' => '"'.hash('sha256', 'v2').'"',
            ],
        ]);

        $gateway = new SabreDavCalendarGateway($conn);
        $etag = $gateway->formatQuotedEtag('BEGIN:VCALENDAR...');
        self::assertMatchesRegularExpression('/\A"[0-9a-f]{64}"\z/', $etag);

        $changes = $gateway->getChangesForCalendar(
            companyId: '0194f3a0-1000-7000-8000-000000000002',
            calendarId: '0194f3a0-1000-7000-8000-000000000010',
            syncToken: '1',
        );
        self::assertNotNull($changes);
        self::assertSame('3', $changes['syncToken']);
        self::assertSame(['meeting-1.ics'], $changes['added']);
        self::assertSame(['meeting-2.ics'], $changes['modified']);
        self::assertSame([], $changes['deleted']);
    }

    public function test_echo_loop_suppression_matches_ical_sequence_and_origin_mutation_hash(): void
    {
        $echoGuard = new EchoLoopSuppressionService();
        $hash = $echoGuard->computeMutationHash([
            'event_id' => 'ev-1',
            'ical_sequence' => 2,
            'title' => 'Sync test',
        ]);

        self::assertStringStartsWith('jcs-sha256-v1:', $hash);
        self::assertTrue($echoGuard->isEcho(
            incomingIcalSequence: 2,
            incomingOriginMutationHash: $hash,
            storedIcalSequence: 2,
            storedOriginMutationHash: $hash,
        ));

        self::assertFalse($echoGuard->isEcho(
            incomingIcalSequence: 3,
            incomingOriginMutationHash: $hash,
            storedIcalSequence: 2,
            storedOriginMutationHash: $hash,
        ));

        self::assertFalse($echoGuard->isEcho(
            incomingIcalSequence: 2,
            incomingOriginMutationHash: $echoGuard->computeMutationHash(['event_id' => 'ev-1', 'title' => 'Edited']),
            storedIcalSequence: 2,
            storedOriginMutationHash: $hash,
        ));
    }

    public function test_rrule_expander_and_time_slot_range_boundaries(): void
    {
        $expander = new RlanvinCalendarRruleExpander();
        $utc = new DateTimeZone('UTC');
        $occurrences = $expander->expandUtc(
            dtStartLocal: new DateTimeImmutable('2026-05-01 10:00:00', new DateTimeZone('Europe/Moscow')),
            timezone: 'Europe/Moscow',
            rrule: 'FREQ=DAILY;COUNT=3',
            fromUtc: new DateTimeImmutable('2026-05-01T00:00:00Z', $utc),
            untilUtc: new DateTimeImmutable('2026-05-10T00:00:00Z', $utc),
        );

        self::assertCount(3, $occurrences);

        $a = TimeSlotRange::fromIso8601('2026-05-01T09:00:00Z', '2026-05-01T10:00:00Z');
        $b = TimeSlotRange::fromIso8601('2026-05-01T10:00:00Z', '2026-05-01T11:00:00Z');
        $c = TimeSlotRange::fromIso8601('2026-05-01T09:30:00Z', '2026-05-01T10:30:00Z');
        self::assertFalse($a->overlaps($b));
        self::assertTrue($a->overlaps($c));
        self::assertSame('[2026-05-01T09:00:00Z,2026-05-01T10:00:00Z)', $a->toPgTstzRange());
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString('0194f3a0-1000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('0194f3a0-1000-7000-8000-000000000002'),
            companyMode: 'company',
            visibleCompanyIds: ['0194f3a0-1000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('0194f3a0-1000-7000-8000-000000000003'),
            activeRoleId: null,
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: null,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}
