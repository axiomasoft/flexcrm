<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Access\Contracts\AccessPipelinePort;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Sales\Application\Activity\Actions\RecordActivityAction;
use FlexCrm\Modules\Sales\Application\Activity\Ports\ActivityRepository;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\ActivityRollupPort;
use FlexCrm\Modules\Sales\Application\Analytics\Ports\AnalyticsRepository;
use FlexCrm\Modules\Sales\Application\Conversation\Actions\ResolveInboundConversationAction;
use FlexCrm\Modules\Sales\Application\Conversation\Ports\ConversationRepository;
use FlexCrm\Modules\Sales\Application\Health\Ports\AccountHealthRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexCrm\Modules\Sales\Application\Timeline\Actions\ReadTimelineAction;
use FlexCrm\Modules\Sales\Application\Timeline\Ports\TimelineReaderPort;
use FlexCrm\Modules\Sales\Application\Timeline\Ports\TimelineRelatedRecordsPort;
use FlexCrm\Modules\Sales\Application\Timeline\Services\TimelineAccess;
use FlexCrm\Modules\Sales\Application\Wakeups\Actions\SweepRelationsAction;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\CrmWakeupRepository;
use FlexCrm\Modules\Sales\Application\Wakeups\Ports\RelationsSweepPort;
use FlexCrm\Modules\Sales\Application\Wakeups\Services\CrmWakeupHandlerFactory;
use FlexCrm\Modules\Sales\Contracts\CrmProblem;
use FlexCrm\Modules\Sales\Contracts\CrmRecordRepository;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Contracts\TimelineWriterPort;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;
use FlexCrm\Modules\Sales\Domain\Conversation\ConversationChannel;
use FlexCrm\Modules\Sales\Domain\Conversation\InboundConversation;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use FlexCrm\Modules\Sales\Infrastructure\Consumers\TimelineEventConsumer;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnexpectedValueException;

final class CrmWakeupAndTimelineActionsTest extends TestCase
{
    private const string ACCOUNT = '019bb366-5a00-7000-8000-000000000010';
    private const string COMPANY = '019bb366-5a00-7000-8000-000000000001';
    private const string ENTITY = '019bb366-5a00-7000-8000-000000000002';
    private const string ACTOR = '019bb366-5a00-7000-8000-000000000003';
    private const string CONTACT_A = '019bb366-5a00-7000-8000-000000000004';
    private const string CONTACT_B = '019bb366-5a00-7000-8000-000000000005';

    public function testAllCrmWakeupHandlersRouteToExpectedPorts(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $crm = $this->createMock(CrmWakeupRepository::class);
        $crm->expects(self::once())->method('ensureTimelineHorizon')->with($db);
        $crm->expects(self::once())->method('checkRotten')->with($db, self::COMPANY, self::ENTITY, self::anything(), '2026-05-01T00:00:00Z', self::ACTOR);
        $crm->expects(self::once())->method('markRequestSla')->with($db, self::COMPANY, self::ENTITY);
        $crm->expects(self::once())->method('reconcileQuotas')->with($db, self::COMPANY);

        $analytics = $this->createMock(AnalyticsRepository::class);
        $analytics->expects(self::once())->method('refreshDaily')->with(
            $db,
            self::COMPANY,
            self::callback(static fn (DateTimeImmutable $d): bool => $d->getTimezone()->getName() === 'Asia/Dubai'),
        );
        $analytics->expects(self::once())->method('closeForecast')->with(
            $db,
            self::COMPANY,
            self::callback(static fn (DateTimeImmutable $d): bool => $d->format('Y-m-d') === '2026-05-02'),
        );

        $relations = $this->createMock(RelationsSweepPort::class);
        $relations->expects(self::once())->method('cursor')->with($db, self::COMPANY)->willReturn(null);
        $relations->expects(self::once())->method('batch')->with($db, self::COMPANY, self::ACTOR)->willReturn([]);
        $relations->expects(self::once())->method('saveCursor')->with($db, self::COMPANY, null);

        $health = $this->createMock(AccountHealthRepository::class);
        $health->expects(self::once())->method('expireOverrides')->with($db, self::COMPANY, self::ENTITY);

        $factory = new CrmWakeupHandlerFactory($crm, $analytics, new SweepRelationsAction($relations), $health);
        $cases = [
            [WakeupTypeRegistry::TimelinePartitionEnsure, new DateTimeImmutable('2026-05-01T00:00:00Z'), (object) []],
            [WakeupTypeRegistry::RottenCheck, new DateTimeImmutable('2026-05-01T01:00:00Z'), (object) ['anchor_at' => '2026-05-01T00:00:00Z', 'stage_id' => self::ACTOR]],
            [WakeupTypeRegistry::RequestSla, new DateTimeImmutable('2026-05-01T01:00:00Z'), (object) []],
            [WakeupTypeRegistry::RelationsIntegritySweep, new DateTimeImmutable('2026-05-01T01:00:00Z'), (object) ['after' => self::ACTOR]],
            [WakeupTypeRegistry::AnalyticsRollup, new DateTimeImmutable('2026-05-01T20:00:00Z'), (object) ['timezone' => 'Asia/Dubai']],
            [WakeupTypeRegistry::ForecastEod, new DateTimeImmutable('2026-05-02T23:55:00+04:00'), (object) ['timezone' => 'Asia/Dubai']],
            [WakeupTypeRegistry::QuotaReconcile, new DateTimeImmutable('2026-05-01T01:00:00Z'), (object) []],
            [WakeupTypeRegistry::HealthOverrideExpire, new DateTimeImmutable('2026-05-01T01:00:00Z'), (object) []],
        ];
        foreach ($cases as [$type, $dueAt, $payload]) {
            self::assertSame(WakeupOutcome::Done, $factory->make($type)->handle($db, $this->scope(), $this->lease($type, $dueAt, $payload)));
        }
    }

    public function testForecastEodRejectsRunBefore2355CompanyTime(): void
    {
        $factory = new CrmWakeupHandlerFactory(
            $this->createStub(CrmWakeupRepository::class),
            $this->createStub(AnalyticsRepository::class),
            new SweepRelationsAction($this->createStub(RelationsSweepPort::class)),
            $this->createStub(AccountHealthRepository::class),
        );

        $this->expectException(InvalidArgumentException::class);
        $factory->make(WakeupTypeRegistry::ForecastEod)->handle(
            $this->createStub(ConnectionInterface::class),
            $this->scope(),
            $this->lease(WakeupTypeRegistry::ForecastEod, new DateTimeImmutable('2026-05-02T23:54:59+00:00'), (object) ['timezone' => 'UTC']),
        );
    }

    public function testReadTimelineActionSlicesLookaheadAtFiftyRowsAndSkipsForbiddenRelatedTargets(): void
    {
        $target = new TimelineTarget('deal', self::ENTITY);
        $policy = ResolvedFieldPolicy::resolve([], []);
        $auth = new PreparedAuthorization(new stdClass(), self::ACCOUNT, self::COMPANY, self::ACTOR,
            'user', self::ACTOR, self::ACTOR, 'sales', self::ACTOR, self::ACTOR, 1, 1, 1, 1, 1, 1, 'crm.deal.view', $policy);
        $db = $this->createStub(\FlexChassis\Kernel\Database\ScopedDatabasePort::class);
        $db->method('run')->willReturnCallback(static fn (callable $read): mixed => $read());
        $records = $this->createMock(CrmRecordRepository::class);
        $records->expects(self::once())->method('find')->with(RecordType::Contact, self::CONTACT_A)
            ->willReturn(['company_id' => self::COMPANY]);
        $sales = $this->createStub(SalesRecordRepository::class);
        $sales->method('findVisible')->willReturn([
            'company_id' => self::COMPANY,
            'owner_id' => self::ACTOR,
            'owner_department_id' => null,
            'pipeline_id' => '019bb366-5a00-7000-8000-000000000006',
            'stage_id' => '019bb366-5a00-7000-8000-000000000007',
        ]);
        $access = $this->createMock(AccessPipelinePort::class);
        $access->expects(self::exactly(3))->method('prepare')->willReturnCallback(static function (string $permission) use ($auth): PreparedAuthorization {
            if ($permission === 'crm.contact.view') {
                throw new CrmProblem('authorization_denied', 403, 'Denied');
            }

            return $auth;
        });
        $access->method('execute')->willReturnCallback(fn (PreparedAuthorization $a, callable $work): mixed => $work($this->createStub(ConnectionInterface::class)));

        $fields = $this->createStub(FieldPolicyEnforcerPort::class);
        $fields->method('projectRead')->willReturnCallback(static fn (ResolvedFieldPolicy $p, array $row): array => $row);
        $related = $this->createStub(TimelineRelatedRecordsPort::class);
        $related->method('related')->willReturn([new TimelineTarget('contact', self::CONTACT_A)]);

        $rows = [];
        for ($i = 1; $i <= 51; $i++) {
            $rows[] = ['id' => '019bb366-5a00-7000-8000-'.str_pad((string) $i, 12, '0', STR_PAD_LEFT), 'occurred_at' => '2026-05-01T10:00:00.000000+00:00', 'payload' => ['secret' => true]];
        }
        $reader = $this->createMock(TimelineReaderPort::class);
        $reader->expects(self::once())->method('page')->with(
            self::anything(), self::COMPANY, [$target], self::ACTOR, TimelineVisibility::allowed(true), null, [],
        )->willReturn($rows);

        $result = (new ReadTimelineAction($access, $fields, new TimelineAccess($access, $db, $records, $sales), $reader, $related))
            ->execute($target, null, ['contacts']);

        self::assertCount(50, $result['data']);
        self::assertArrayNotHasKey('payload', $result['data'][0]);
        self::assertSame('019bb366-5a00-7000-8000-000000000050', $result['next_cursor']['id'] ?? null);
    }

    public function testResolveInboundConversationReopenTerminalDealAndDisambiguation(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $input = new InboundConversation(ConversationChannel::Chat, 'ext-1', new DateTimeImmutable('2026-05-01T12:00:00+00:00'), null, null, 'email', 'a@b.com');

        $reopenRepo = $this->createMock(ConversationRepository::class);
        $reopenRepo->method('latestForUpdate')->willReturn([
            'id' => self::ENTITY, 'status' => 'closed', 'has_terminal_deal' => false, 'closed_at' => '2026-05-01T00:00:00+00:00',
        ]);
        $reopenRepo->expects(self::once())->method('recordInbound')->with($db, self::COMPANY, $input, self::anything(), true)
            ->willReturn(['id' => self::ENTITY, 'status' => 'unassigned']);
        (new ResolveInboundConversationAction($reopenRepo))->execute($db, self::COMPANY, $input);

        $terminalRepo = $this->createMock(ConversationRepository::class);
        $terminalRepo->method('latestForUpdate')->willReturn([
            'id' => self::ENTITY, 'thread_epoch' => 1, 'status' => 'closed', 'has_terminal_deal' => true, 'closed_at' => '2026-05-01T11:00:00+00:00',
        ]);
        $terminalRepo->method('matchContacts')->willReturn([self::CONTACT_A, self::CONTACT_B]);
        $terminalRepo->expects(self::once())->method('start')->willReturn(['id' => self::ACTOR, 'thread_epoch' => 2, 'status' => 'pending_review']);
        $started = (new ResolveInboundConversationAction($terminalRepo))->execute($db, self::COMPANY, $input);
        self::assertTrue($started['needs_disambiguation']);
    }

    public function testRecordActivityAppendsTimelineAndRollupsOnceWhenCreated(): void
    {
        $db = $this->createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $input = new ActivityInput('email', 'done', 'in', 'Hello', [new TimelineTarget('deal', self::ENTITY)], emailMeta: ['message_id' => 'm1@ex']);

        $activities = $this->createMock(ActivityRepository::class);
        $activities->method('create')->willReturnOnConsecutiveCalls(
            ['id' => self::ACTOR, 'created' => true],
            ['id' => self::ACTOR, 'created' => false],
        );
        $timeline = $this->createMock(TimelineWriterPort::class);
        $timeline->expects(self::once())->method('append')->willReturn(new TimelineCursor(self::ENTITY, new DateTimeImmutable()));
        $rollups = $this->createMock(ActivityRollupPort::class);
        $rollups->expects(self::once())->method('refreshTargets');

        $action = new RecordActivityAction($activities, $timeline, $rollups);
        self::assertTrue($action->execute($db, self::COMPANY, self::ACTOR, null, $input)['created']);
        self::assertFalse($action->execute($db, self::COMPANY, self::ACTOR, null, $input)['created']);
    }

    public function testTimelineEventConsumerAndDtoRejectInvalidPayloads(): void
    {
        $consumer = new TimelineEventConsumer(
            $this->createStub(Connection::class),
            $this->scope(),
            new TenantSqlGuard(),
            $this->createStub(TimelineWriterPort::class),
            $this->createStub(RelationsSweepPort::class),
        );
        $envelope = new EventEnvelope(
            self::ACTOR, 'comms.message.sent', 1, new DateTimeImmutable('2026-05-01T00:00:00Z'), 'comms', 'intra_account',
            self::ACCOUNT, self::COMPANY, 'company', self::COMPANY, 'human', self::ACTOR, self::ACTOR,
            self::COMPANY, 1, 0, 'jcs-sha256-v1:'.str_repeat('0', 64),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            causationId: null,
            correlationId: null,
            payload: ['timeline' => ['visibility_scope' => 'record', 'targets' => ['bad-target']]],
        );
        $delivery = new ConsumedDelivery(self::ACTOR, '2026-05-01T00:00:00Z', self::ACTOR, '2026-05-01T00:00:00Z', 'lease', 1, 1, 0, $envelope);

        try {
            $consumer->handle($delivery);
            self::fail('Malformed timeline consumer target must be rejected.');
        } catch (UnexpectedValueException $error) {
            self::assertSame('Timeline delivery requires valid target entries.', $error->getMessage());
        }

        $this->expectException(CrmProblem::class);
        new TimelineEntryDto(self::COMPANY, new DateTimeImmutable(), 'note', TimelineVisibility::Record, 'crm',
            [new TimelineTarget('deal', self::ENTITY)], self::ACTOR, body: '   ');
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', self::ACCOUNT, 'inc-1', self::COMPANY, ScopeMode::Scoped,
            [self::COMPANY], self::ACTOR, self::ACTOR, SchemaSearchPath::from(['crm', 'pg_temp']), scopeGucNoun: 'company',
            binding: new TenantBindingExpectation('res-1', 'inc-1', 'gen-1'));
    }

    private function lease(WakeupTypeRegistry $type, DateTimeImmutable $dueAt, stdClass $payload): WakeupContext
    {
        return new WakeupContext(self::ACTOR, self::COMPANY, new WakeupSchedule($type, 'k', 'deal', self::ENTITY, $dueAt, $payload),
            'worker', 'lease', new DateTimeImmutable('+1 minute'), 1, 0.0);
    }
}
