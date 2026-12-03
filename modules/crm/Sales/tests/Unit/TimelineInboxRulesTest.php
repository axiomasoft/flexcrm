<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Contracts\TimelineEntryDto;
use FlexCrm\Modules\Sales\Domain\Activity\ActivityInput;
use FlexCrm\Modules\Sales\Domain\Conversation\ConversationChannel;
use FlexCrm\Modules\Sales\Domain\Health\HealthScores;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineCursor;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineTarget;
use FlexCrm\Modules\Sales\Domain\Timeline\TimelineVisibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimelineInboxRulesTest extends TestCase
{
    private const string ID = '019bb366-5a00-7000-8000-000000000001';

    /** @return iterable<string, array{ConversationChannel, string, bool}> */
    public static function reopenWindows(): iterable
    {
        yield 'chat exact boundary' => [ConversationChannel::Chat, '2026-05-02T00:00:00.000000+00:00', true];
        yield 'messenger one microsecond late' => [ConversationChannel::Messenger, '2026-05-02T00:00:00.000001+00:00', false];
        yield 'email one week' => [ConversationChannel::Email, '2026-05-08T00:00:00.000000+00:00', true];
        yield 'email after one week' => [ConversationChannel::Email, '2026-05-08T00:00:01.000000+00:00', false];
        yield 'form with zero-window' => [ConversationChannel::Form, '2026-05-01T00:00:00.000000+00:00', false];
        yield 'call with zero-window' => [ConversationChannel::Call, '2026-05-01T00:00:00.000000+00:00', false];
        yield 'out-of-order event' => [ConversationChannel::Email, '2026-04-30T23:59:59.999999+00:00', false];
    }

    #[DataProvider('reopenWindows')]
    public function testInboundChannelWindow(ConversationChannel $channel, string $receivedAt, bool $expected): void
    {
        self::assertSame($expected, $channel->canReopen(
            new DateTimeImmutable('2026-05-01T00:00:00.000000+00:00'), new DateTimeImmutable($receivedAt),
        ));
    }

    public function testFinanceVisibilityRequiresCapability(): void
    {
        self::assertNotContains(TimelineVisibility::Finance, TimelineVisibility::allowed(false));
        self::assertContains(TimelineVisibility::Finance, TimelineVisibility::allowed(true));
        self::assertContains(TimelineVisibility::PrivateAuthor, TimelineVisibility::allowed(false));
    }

    public function testTimelineCursorPreservesMicrosecondsAndZone(): void
    {
        $raw = '2026-05-01T10:42:56.123987+03:00';
        $cursor = new TimelineCursor(self::ID, new DateTimeImmutable($raw));
        self::assertSame($raw, $cursor->timestamp());
    }

    public function testPrivateEntriesRequireAnAuthor(): void
    {
        $this->expectException(DomainProblem::class);
        new TimelineEntryDto(self::ID, new DateTimeImmutable(), 'tsk.closed', TimelineVisibility::PrivateAuthor,
            'crm', [new TimelineTarget('deal', self::ID)]);
    }

    public function testProducersCannotAppendEditableNotes(): void
    {
        $this->expectException(DomainProblem::class);
        new TimelineEntryDto(self::ID, new DateTimeImmutable(), 'note', TimelineVisibility::Record,
            'comms', [new TimelineTarget('deal', self::ID)], self::ID, self::ID);
    }

    public function testEmailDedupeKeyCannotBeAnArray(): void
    {
        $this->expectException(DomainProblem::class);
        new ActivityInput('email', 'done', 'in', 'Subject', [new TimelineTarget('deal', self::ID)], emailMeta: ['message_id' => ['a', 'b']]);
    }

    public function testActivityRequiresAValidatedTarget(): void
    {
        $this->expectException(DomainProblem::class);
        new ActivityInput('call', 'done', 'in', 'Subject', []);
    }

    public function testHealthScoreUsesExactIntegerRounding(): void
    {
        self::assertSame(63, (new HealthScores(100, 100, 25, 25))->score());
        $this->expectException(\InvalidArgumentException::class);
        new HealthScores(100, 101, 100, 100);
    }
}
