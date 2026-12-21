<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Routing\OutboxConsumerNames;
use FlexChassis\Outbox\Writer\OutboxWriter;
use FlexCrm\Modules\Feed\Application\Ports\FeedEvents;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Modules\Feed\Domain\AckReminder;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class PgFeedEvents implements FeedEvents
{
    private const string WEBHOOK_OUTBOUND_CONSUMER = 'audit.webhook_outbound';

    public function __construct(
        private FeedDatabase $database,
        private OutboxWriter $outbox = new OutboxWriter(rejectFloats: true),
        private OutboxConsumerNames $consumerRouting = new OutboxConsumerNames(aliases: ['webhook_outbound' => self::WEBHOOK_OUTBOUND_CONSUMER]),
    ) {}

    public function published(FeedAccess $access, FeedPost $post): void
    {
        $targetCompanyId = $post->company($access);
        $this->publish(
            $access->scope,
            $targetCompanyId,
            'soc.post.published',
            Uuid::uuid7()->toString(),
            'human',
            [
                'post_id' => $post->id,
                'kind' => $post->kind,
                'requires_ack' => $post->requiresAck,
                'is_mandatory_immediate' => $post->requiresAck,
            ],
            originScopeType: $targetCompanyId === null ? 'account' : 'company',
            originScopeId: $targetCompanyId ?? $access->scope->accountId,
            orderingKey: 'soc:post:'.$post->id,
        );
    }

    public function acknowledged(FeedAccess $access, string $postId, string $at): void
    {
        $this->publish($access->scope, $access->scope->scopeId, 'soc.post.acknowledged', Uuid::uuid7()->toString(), 'human', [
            'post_id' => $postId,
            'acknowledged_at' => $at,
        ], orderingKey: 'soc:post:'.$postId);
    }

    public function pollVoted(FeedAccess $access, string $pollId, bool $anonymous, bool $thresholdMet, DateTimeImmutable $at): void
    {
        if ($anonymous) {
            $at = $at->setTimezone(new DateTimeZone('UTC'));
            $at = $at->setTime((int) $at->format('G'), 0);
        }
        $this->publish($access->scope, $access->scope->scopeId, 'soc.poll.voted', Uuid::uuid7($at)->toString(), $anonymous ? 'anonymous' : 'human', [
            'poll_id' => $pollId,
            'company_id' => $access->scope->scopeId,
            'is_anonymous' => $anonymous,
            'total_voters_gte_k' => $thresholdMet,
        ], at: $at, originScopeType: 'entity', originScopeId: $pollId, orderingKey: 'soc:poll:'.$pollId);
    }

    public function reminderDue(ScopeContext $scope, string $postId, string $recipientId, int $count): void
    {
        $source = AckReminder::sourceId($postId, $count);
        $this->publish($scope, $scope->scopeId, 'soc.post.ack_reminder_due', Uuid::uuid7()->toString(), 'system', [
            'source_event_id' => $source,
            'post_id' => $postId,
            'recipient_id' => $recipientId,
            'reminder_count' => $count,
            'is_mandatory_immediate' => true,
        ], orderingKey: 'soc:post:'.$postId);
    }

    /** @param array<string,mixed> $payload */
    private function publish(
        ScopeContext $scope,
        ?string $targetScopeId,
        string $type,
        string $id,
        string $actorType,
        array $payload,
        ?DateTimeImmutable $at = null,
        ?string $originScopeType = null,
        ?string $originScopeId = null,
        ?string $orderingKey = null,
    ): void {
        $human = $actorType === 'human';
        $resolvedOriginType = $originScopeType ?? ($targetScopeId === null ? 'account' : 'company');
        $resolvedOriginId = $originScopeId ?? ($targetScopeId ?? $scope->accountId);
        $envelope = $this->outbox->buildEnvelope(
            eventId: $id,
            eventType: $type,
            producerCell: 'feed',
            routingScope: 'intra_account',
            accountId: $scope->accountId,
            scopeId: $targetScopeId,
            originScopeType: $resolvedOriginType,
            originScopeId: $resolvedOriginId,
            actorType: $actorType,
            actorId: $human ? $scope->actorId : null,
            activeRoleId: $human ? $scope->activeRoleId : null,
            orderingKey: $orderingKey ?? ($type.':'.$id),
            orderingSeq: 1,
            revision: 1,
            traceparent: $human ? '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-00' : null,
            payload: $payload,
            occurredAt: $at,
            causationId: null,
            correlationId: null,
        );
        $receipt = $this->outbox->write(
            $this->database->connection(),
            $envelope,
            [
                'events_audit',
                $this->consumerRouting->resolve('webhook_outbound', self::WEBHOOK_OUTBOUND_CONSUMER) ?? self::WEBHOOK_OUTBOUND_CONSUMER,
                ...(($payload['is_mandatory_immediate'] ?? false) ? ['notifications'] : []),
                ...($type === 'soc.post.published' && ($payload['is_mandatory_immediate'] ?? false) ? ['comms'] : []),
            ],
        );
        if ($receipt->eventId !== $id) {
            throw new RuntimeException('Feed outbox publication returned a mismatched receipt.');
        }
    }
}
