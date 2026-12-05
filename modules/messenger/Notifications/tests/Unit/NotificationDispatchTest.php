<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Tests\Unit;

use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Application\Actions\UpdateNotificationPreferenceAction;
use FlexCrm\Modules\Notifications\Application\Ports\NotificationEventStore;
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Services\DigestFlushWorker;
use FlexCrm\Modules\Notifications\Contracts\DigestMailer;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
use FlexCrm\Modules\Notifications\Infrastructure\Outbox\NotificationEvents;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NotificationDispatchTest extends TestCase
{
    private const string COMPANY = '018f1500-1234-7000-8000-000000000001';
    private const string SOURCE = '018f1500-1234-7000-8000-000000000002';
    private const string ACTOR = '018f1500-1234-7000-8000-000000000003';

    public static function mandatoryCategories(): array
    {
        return [['requires_ack'], ['security'], ['role_revoke'], ['hitl']];
    }

    public function testReplayCompletesPartiallyCommittedFanoutWithoutDuplicates(): void
    {
        $items = [];
        for ($i = 1; $i <= 500; ++$i) {
            $items[] = (object) [
                'source_event_id' => self::SOURCE,
                'recipient_id' => sprintf('018f1500-1234-7000-8000-%012d', $i),
                'category' => 'requires_ack',
                'coalescing_key' => 'announcement',
                'urgency' => 'ambient_digest',
            ];
        }
        $stored = [];
        $repo = $this->createMock(Notifications::class);
        $repo->expects(self::exactly(3))->method('stageBatch')->willReturnCallback(
            static function (?string $company, array $batch) use (&$stored): int {
                self::assertSame(self::COMPANY, $company);
                self::assertLessThanOrEqual(500, count($batch));
                $accepted = 0;
                foreach ($batch as $item) {
                    self::assertInstanceOf(NotificationInput::class, $item);
                    self::assertSame('mandatory_immediate', $item->urgency);
                    self::assertNull($item->coalescingKey);
                    $identity = $item->source.':'.$item->recipient;
                    if (!isset($stored[$identity])) {
                        $stored[$identity] = true;
                        ++$accepted;
                    }
                }

                return $accepted;
            },
        );
        $dispatch = new DispatchNotificationBatchHandler($repo);
        self::assertSame(250, $dispatch->handle(self::COMPANY, array_slice($items, 0, 250)));
        self::assertSame(250, $dispatch->handle(self::COMPANY, $items));
        self::assertSame(0, $dispatch->handle(self::COMPANY, $items));
        self::assertCount(500, $stored);
    }

    #[DataProvider('mandatoryCategories')]
    public function testPreferenceCannotMuteOrSetQuietHoursOnMandatoryCategories(string $category): void
    {
        $repo = $this->createMock(Notifications::class);
        $repo->expects(self::never())->method('savePreference');
        $action = new UpdateNotificationPreferenceAction($repo);
        $scope = $this->scopedContext();

        try {
            $action->handle($scope, $category, 'off', null);
            self::fail('Expected mandatory category mute rejection.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);
        $action->handle($scope, $category, 'instant', ['timezone' => 'UTC', 'start_minute' => 60, 'end_minute' => 120]);
    }

    public function testValidNonMandatoryPreferenceAndInvalidBatchRejections(): void
    {
        $repo = $this->createMock(Notifications::class);
        $repo->expects(self::once())->method('savePreference')->with(
            self::anything(),
            'feed',
            'daily',
            ['timezone' => 'Europe/Moscow', 'start_minute' => 1320, 'end_minute' => 480],
        );
        (new UpdateNotificationPreferenceAction($repo))->handle(
            $this->scopedContext(),
            'feed',
            'daily',
            ['timezone' => 'Europe/Moscow', 'start_minute' => 1320, 'end_minute' => 480],
        );

        $this->expectException(InvalidArgumentException::class);
        (new DispatchNotificationBatchHandler($repo))->handle(self::COMPANY, []);
    }

    public function testDigestFlushDeliversPendingItemsBeforeMarkingEmailed(): void
    {
        $item = (object) [
            'id' => self::SOURCE,
            'recipient_id' => self::ACTOR,
            'latest_source_event_id' => self::SOURCE,
            'category' => 'feed',
        ];
        $scope = $this->scopedContext();
        $repo = $this->createMock(Notifications::class);
        $repo->expects(self::exactly(2))->method('dueDigest')->willReturnOnConsecutiveCalls([], [$item]);
        $repo->expects(self::once())->method('markEmailed')->with($scope, [$item])->willReturn(1);
        $mailer = $this->createMock(DigestMailer::class);
        $mailer->expects(self::once())->method('deliver')->with(self::COMPANY, self::ACTOR, [$item]);

        $worker = new DigestFlushWorker($repo, $mailer);
        self::assertSame(0, $worker->handle($scope));
        self::assertSame(1, $worker->handle($scope));
    }

    public function testSystemRoleSwitchRevocationClearsWithoutRequiringHumanActorId(): void
    {
        $envVars = [
            'FLEXCRM_NOTIFICATIONS_TENANT_INCARNATION' => 'inc-1',
            'FLEXCRM_NOTIFICATIONS_TENANT_ACCOUNT_ID' => self::COMPANY,
            'FLEXCRM_NOTIFICATIONS_TENANT_RESOURCE_REF' => 'pg://tenant',
            'FLEXCRM_NOTIFICATIONS_TENANT_RECOVERY_GENERATION' => 'gen-1',
        ];
        foreach ($envVars as $k => $v) {
            putenv($k.'='.$v);
        }
        try {
            $store = $this->createMock(NotificationEventStore::class);
            $store->expects(self::once())->method('clear')->with(self::anything(), self::SOURCE, self::ACTOR, self::COMPANY);
            $dispatch = new DispatchNotificationBatchHandler($this->createStub(Notifications::class));
            $events = new NotificationEvents(new NotificationProcessScope(), $store, $dispatch);

            $systemDelivery = new ConsumedDelivery(
                self::SOURCE, '2026-12-01T00:00:00Z', self::SOURCE, '2026-12-01T00:00:00Z', 'lease', 1, 1, 0,
                new EventEnvelope(
                    self::SOURCE, 'access.active_role.switched', 1, new DateTimeImmutable('2026-12-01T00:00:00Z'),
                    'crm', 'intra_account', self::COMPANY, self::COMPANY, 'company', self::COMPANY,
                    'system', null, null, 'user:'.self::ACTOR, 1, 1, 'jcs-sha256-v1:'.str_repeat('0', 64),
                    null, null, null, ['account_id' => self::COMPANY, 'company_id' => self::COMPANY, 'user_id' => self::ACTOR],
                ),
            );
            self::assertTrue($events->handleRevocation($systemDelivery));

            $mismatchedHuman = new ConsumedDelivery(
                self::SOURCE, '2026-12-01T00:00:00Z', self::SOURCE, '2026-12-01T00:00:00Z', 'lease', 1, 1, 0,
                new EventEnvelope(
                    self::SOURCE, 'access.active_role.switched', 1, new DateTimeImmutable('2026-12-01T00:00:00Z'),
                    'crm', 'intra_account', self::COMPANY, self::COMPANY, 'company', self::COMPANY,
                    'human', '018f1500-1234-7000-8000-000000000099', self::ACTOR, 'user:'.self::ACTOR, 2, 1,
                    'jcs-sha256-v1:'.str_repeat('0', 64), '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-01',
                    null, null, ['account_id' => self::COMPANY, 'company_id' => self::COMPANY, 'user_id' => self::ACTOR],
                ),
            );
            $this->expectException(RuntimeException::class);
            $events->handleRevocation($mismatchedHuman);
        } finally {
            foreach (array_keys($envVars) as $k) {
                putenv($k);
            }
        }
    }

    public function testRequiresAckPublishedAnnouncementInvokesFanoutHandler(): void
    {
        $envVars = [
            'FLEXCRM_NOTIFICATIONS_TENANT_INCARNATION' => 'inc-1',
            'FLEXCRM_NOTIFICATIONS_TENANT_ACCOUNT_ID' => self::COMPANY,
            'FLEXCRM_NOTIFICATIONS_TENANT_RESOURCE_REF' => 'pg://tenant',
            'FLEXCRM_NOTIFICATIONS_TENANT_RECOVERY_GENERATION' => 'gen-1',
        ];
        foreach ($envVars as $k => $v) {
            putenv($k.'='.$v);
        }
        try {
            $postId = '018f1500-1234-7000-8000-000000000099';
            $dispatched = [];
            $events = new NotificationEvents(
                new NotificationProcessScope(),
                $this->createStub(NotificationEventStore::class),
                new DispatchNotificationBatchHandler($this->createStub(Notifications::class)),
                announcementFanout: static function (ScopeContext $scope, string $company, string $post, string $eventId) use (&$dispatched): void {
                    $dispatched[] = [$company, $post, $eventId];
                },
            );

            $delivery = new ConsumedDelivery(
                self::SOURCE, '2026-12-01T00:00:00Z', self::SOURCE, '2026-12-01T00:00:00Z', 'lease', 1, 1, 0,
                new EventEnvelope(
                    self::SOURCE, 'soc.post.published', 1, new DateTimeImmutable('2026-12-01T00:00:00Z'),
                    'feed', 'intra_account', self::COMPANY, self::COMPANY, 'company', self::COMPANY,
                    'system', null, null, 'soc:post:'.$postId, 1, 1, 'jcs-sha256-v1:'.str_repeat('0', 64),
                    null, null, null, [
                        'post_id' => $postId,
                        'kind' => 'announcement',
                        'requires_ack' => true,
                        'is_mandatory_immediate' => true,
                    ],
                ),
            );
            $events->handle($delivery);

            self::assertSame([[self::COMPANY, $postId, self::SOURCE]], $dispatched);
        } finally {
            foreach (array_keys($envVars) as $k) {
                putenv($k);
            }
        }
    }

    private function scopedContext(): ScopeContext
    {
        return new ScopeContext(
            'flexcrm', self::COMPANY, 'test', self::COMPANY, ScopeMode::Scoped, [self::COMPANY],
            self::ACTOR, self::ACTOR, SchemaSearchPath::from(['audit', 'pg_temp']),
            scopeGucNoun: 'company', binding: new TenantBindingExpectation('res', 'test', 'gen'),
        );
    }
}
