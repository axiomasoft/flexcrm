<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Tests\Unit;

use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Feed\Application\Ports\{ActivityStream, AnnouncementTargets, FeedEvents, FeedTransaction};
use FlexCrm\Modules\Feed\Domain\AckReminder;
use FlexCrm\Modules\Feed\Infrastructure\FeedWorkerScope;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedEventConsumer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class CompanyFeedWakeupEnvelopeTest extends TestCase
{
    /** @return iterable<array{string}> */
    public static function origins(): iterable
    {
        yield ['company'];
        yield ['entity'];
        yield ['department'];
    }

    #[DataProvider('origins')]
    public function testWakeupAndEnvelopeIdsAreIndependent(string $origin): void
    {
        $account = Uuid::uuid7()->toString();
        $company = Uuid::uuid7()->toString();
        $post = Uuid::uuid7()->toString();
        $eventId = Uuid::uuid7()->toString();
        $wakeupId = Uuid::uuid7()->toString();
        $recipient = Uuid::uuid7()->toString();
        $event = (new OutboxWriter())->buildEnvelope(
            eventId: $eventId, eventType: 'tasks.wakeup.due', producerCell: 'crm', routingScope: 'intra_account',
            accountId: $account, scopeId: $company, originScopeType: $origin,
            originScopeId: match ($origin) {
                'company' => $company,
                'entity' => $post,
                default => Uuid::uuid7()->toString(),
            },
            actorType: 'system', actorId: null, activeRoleId: null, orderingKey: 'tasks.wakeup:'.$wakeupId,
            orderingSeq: 1, revision: 1, traceparent: null, payload: [
                'wakeup_id' => $wakeupId, 'wakeup_type' => AckReminder::TYPE,
                'entity_type' => 'soc_post', 'entity_id' => $post, 'dedupe_key' => AckReminder::sourceId($post, 1),
                'due_at' => '2026-06-02T00:00:00Z', 'payload_json' => ['reminder_count' => 1],
            ],
        );
        $tx = $this->createStub(FeedTransaction::class);
        $tx->method('run')->willReturnCallback(static fn ($scope, $work) => $work());
        $targets = $this->createMock(AnnouncementTargets::class);
        $targets->expects($this->once())->method('applyReminder')->with($post, 1, 50)->willReturn([$recipient]);
        $events = $this->createMock(FeedEvents::class);
        $events->expects($this->once())->method('reminderDue')->with(
            $this->callback(static fn ($scope): bool => $scope->scopeId === $company), $post, $recipient, 1,
        );
        $consumer = new FeedEventConsumer(new FeedWorkerScope(), $tx, $targets, $events, $this->createStub(ActivityStream::class),
            $this->createStub(TariffGatePort::class));
        $variables = [
            'FLEXCRM_FEED_ACCOUNT_ID' => $account,
            'FLEXCRM_FEED_TENANT_INCARNATION' => 'v1',
            'FLEXCRM_FEED_TENANT_RESOURCE_REF' => 'test',
            'FLEXCRM_FEED_TENANT_RECOVERY_GENERATION' => '1',
        ];
        $previous = [];
        foreach ($variables as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        try {
            $consumer->handle(new ConsumedDelivery(Uuid::uuid7()->toString(), '', $eventId, '', 'test', null, 1, 0, $event));
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        }
    }
}
