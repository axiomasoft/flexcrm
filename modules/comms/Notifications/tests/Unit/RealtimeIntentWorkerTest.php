<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeIntents;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Application\Services\RealtimeIntentWorker;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimePublisherPort;
use FlexCrm\Modules\Notifications\Domain\RealtimeIntent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RealtimeIntentWorkerTest extends TestCase
{
    private const string ACCOUNT = '018f1500-1234-7000-8000-000000000001';
    private const string ACTOR = '018f1500-1234-7000-8000-000000000002';
    private const string CHANNEL = '018f1500-1234-7000-8000-000000000003';
    private const string EVENT = '018f1500-1234-7000-8000-000000000004';

    public static function queues(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('queues')]
    public function testStaleIntentsSettleWithoutAnyRealtimeCall(bool $reconcile): void
    {
        $scope = $this->scope();
        $intent = $this->intent('comms.message.posted', 'deliver');
        $repo = $this->createMock(RealtimeIntents::class);
        $repo->expects(self::once())->method('claim')->with($scope, false, $reconcile)->willReturn($intent);
        $repo->expects(self::once())->method('canPublish')->with($scope, $intent)->willReturn(false);
        $repo->expects(self::once())->method('finish')->with($scope, $intent, 'expired_stale')->willReturn(true);
        $publisher = $this->createMock(RealtimePublisherPort::class);
        $publisher->expects(self::never())->method('publish');
        $publisher->expects(self::never())->method('terminate');

        $worker = new RealtimeIntentWorker($repo, $this->createStub(RealtimeSessions::class),
            $this->createStub(RealtimeChannelNames::class), $publisher);
        self::assertTrue($worker->process($scope, reconcile: $reconcile));
    }

    public function testRotationCarriesNoMessageContent(): void
    {
        $scope = $this->scope();
        $intent = $this->intent('comms.channel.rotated', 'deliver');
        $repo = $this->createMock(RealtimeIntents::class);
        $repo->method('claim')->willReturn($intent);
        $repo->method('canPublish')->willReturn(true);
        $repo->expects(self::once())->method('finish')->with($scope, $intent, 'sent')->willReturn(true);
        $names = $this->createMock(RealtimeChannelNames::class);
        $names->expects(self::once())->method('versioned')->with(self::ACCOUNT, 'ent', self::CHANNEL, 1)
            ->willReturn('chatom.tenant.018f1500123470008000000000000001.ent.'.self::CHANNEL.'.v1');
        $publisher = $this->createMock(RealtimePublisherPort::class);
        $publisher->expects(self::once())->method('publish')->with(
            ['private-chatom.tenant.018f1500123470008000000000000001.ent.'.self::CHANNEL.'.v1'],
            'comms.channel.rotated', [],
        );

        $worker = new RealtimeIntentWorker($repo, $this->createStub(RealtimeSessions::class), $names, $publisher);
        self::assertTrue($worker->process($scope));
    }

    public function testClearTerminatesAllBoundSessionsBeforeSignalling(): void
    {
        $scope = $this->scope();
        $intent = new RealtimeIntent(self::CHANNEL, self::CHANNEL, false, self::ACCOUNT, self::ACTOR,
            self::EVENT, null, 'comms.session.revoked', 'clear');
        $repo = $this->createMock(RealtimeIntents::class);
        $repo->method('claim')->willReturn($intent);
        $repo->method('canPublish')->willReturn(true);
        $repo->expects(self::once())->method('finish')->with($scope, $intent, 'sent')->willReturn(true);
        $keys = ['session-a', 'session-b'];
        $sessions = $this->createMock(RealtimeSessions::class);
        $sessions->expects(self::once())->method('revoke')->with(self::ACCOUNT, self::ACTOR, self::EVENT)->willReturn($keys);
        $names = $this->createStub(RealtimeChannelNames::class);
        $names->method('accountChannel')->willReturn('acc.018f1500123470008000000000000001.user.'.self::ACTOR);
        $calls = [];
        $publisher = $this->createMock(RealtimePublisherPort::class);
        $publisher->expects(self::exactly(2))->method('terminate')->willReturnCallback(static function (string $key) use (&$calls): void {
            $calls[] = $key;
        });
        $publisher->expects(self::once())->method('publish')->willReturnCallback(static function (array $channels, string $event, array $metadata)
            use (&$calls, $keys): void {
            self::assertSame($keys, $calls);
            self::assertSame('comms.session.revoked', $event);
            self::assertSame(['source_event_id' => self::EVENT, 'disposition' => 'clear'], $metadata);
        });

        self::assertTrue((new RealtimeIntentWorker($repo, $sessions, $names, $publisher))->process($scope));
    }

    public function testRejectedDeliveryDeadLettersWhileRejectedClearRemainsUncertain(): void
    {
        $scope = $this->scope();
        $deliver = $this->intent('comms.message.posted', 'deliver');
        $clear = new RealtimeIntent(self::CHANNEL, self::CHANNEL, false, self::ACCOUNT, self::ACTOR,
            self::EVENT, null, 'comms.session.revoked', 'clear');

        $repo = $this->createMock(RealtimeIntents::class);
        $repo->method('claim')->willReturnOnConsecutiveCalls($deliver, $clear);
        $repo->method('canPublish')->willReturn(true);
        $settled = [];
        $repo->expects(self::exactly(2))->method('finish')->willReturnCallback(
            static function (ScopeContext $s, RealtimeIntent $intent, string $outcome) use (&$settled): bool {
                $settled[] = [$intent->delivery, $outcome];

                return true;
            },
        );
        $names = $this->createStub(RealtimeChannelNames::class);
        $names->method('versioned')->willReturn('chatom.tenant.018f1500123470008000000000000001.ent.'.self::CHANNEL.'.v1');
        $names->method('accountChannel')->willReturn('acc.018f1500123470008000000000000001.user.'.self::ACTOR);
        $publisher = $this->createStub(RealtimePublisherPort::class);
        $publisher->method('publish')->willThrowException(new \FlexCrm\Modules\Notifications\Domain\RealtimeRejected('Bad frame'));

        $worker = new RealtimeIntentWorker($repo, $this->createStub(RealtimeSessions::class), $names, $publisher);
        self::assertTrue($worker->process($scope));
        self::assertTrue($worker->process($scope));
        self::assertSame([['deliver', 'dead_letter'], ['clear', 'uncertain']], $settled);
    }

    public function testChannelBroadcastPublishesToAccountCompanyChannel(): void
    {
        $scope = $this->scope();
        $company = '018f1500-1234-7000-8000-000000000009';
        $intent = new RealtimeIntent(self::CHANNEL, self::CHANNEL, true, self::ACCOUNT, $company,
            self::EVENT, $company, 'ntf.created', 'channel_broadcast');
        $repo = $this->createMock(RealtimeIntents::class);
        $repo->method('claim')->with($scope, true, false)->willReturn($intent);
        $repo->method('canPublish')->willReturn(true);
        $repo->expects(self::once())->method('finish')->with($scope, $intent, 'sent')->willReturn(true);
        $names = $this->createMock(RealtimeChannelNames::class);
        $names->expects(self::once())->method('accountChannel')->with(self::ACCOUNT, 'company', $company)
            ->willReturn('acc.018f1500123470008000000000000001.company.'.$company);
        $publisher = $this->createMock(RealtimePublisherPort::class);
        $publisher->expects(self::once())->method('publish')->with(
            ['private-acc.018f1500123470008000000000000001.company.'.$company],
            'ntf.created',
            ['source_event_id' => self::EVENT],
        );

        self::assertTrue((new RealtimeIntentWorker($repo, $this->createStub(RealtimeSessions::class), $names, $publisher))->process($scope, notifications: true));
    }

    private function scope(): ScopeContext
    {
        return new ScopeContext('flexcrm', self::ACCOUNT, 'test', null, ScopeMode::System,
            [], null, null, SchemaSearchPath::from(['audit', 'pg_temp']));
    }

    private function intent(string $event, string $delivery): RealtimeIntent
    {
        return new RealtimeIntent(self::CHANNEL, self::CHANNEL, false, self::ACCOUNT, self::ACTOR,
            self::EVENT, null, $event, $delivery, 'ent', self::CHANNEL, 1);
    }
}
