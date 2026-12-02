<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Transport;

use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Routing\OutboxConsumerNames;
use FlexCrm\Modules\Audit\Application\Ports\AuditOutboxCarrier;
use FlexCrm\Modules\Audit\Contracts\EventPublisherPort;
use FlexCrm\Modules\Audit\Contracts\PublishedEventReceipt;
use InvalidArgumentException;

final readonly class PostgresOutboxEventPublisher implements EventPublisherPort
{
    public const string WEBHOOK_OUTBOUND_CONSUMER = 'audit.webhook_outbound';

    /** @var list<string> */
    private const array WEBHOOK_EVENT_TYPES = [
        'comms.message.posted', 'comms.message.deleted', 'comms.entity_discussion.created',
        'comms.entity_discussion.erased', 'comms.omnichannel.message_received', 'comms.message.pinned_to_timeline',
        'soc.post.published', 'soc.post.acknowledged', 'soc.post.mentioned', 'soc.post.ack_reminder_due',
        'soc.post.archived', 'soc.post.erased', 'soc.poll.voted', 'soc.group.created',
        'soc.group.join_requested', 'soc.group.member_joined', 'soc.group.member_left',
        'ntf.notification.created', 'ntf.notification.read', 'ntf.notification.cleared', 'ntf.digest.dispatched',
        'audit.event.recorded', 'audit.merkle_root.sealed', 'audit.export.completed', 'audit.erasure.completed',
    ];

    /** @var list<string> */
    private const array TENANT_CELLS = ['crm', 'files', 'messenger', 'feed', 'ai'];

    private OutboxConsumerNames $consumerRouting;

    public function __construct(
        private AuditOutboxCarrier $carrier,
        ?OutboxConsumerNames $consumerRouting = null,
    ) {
        $this->consumerRouting = $consumerRouting ?? self::defaultRouting();
    }

    public function publish(object $scope, object $event, array $consumers = []): PublishedEventReceipt
    {
        if (!$scope instanceof ScopeContext || !$event instanceof EventEnvelope) {
            throw new InvalidArgumentException('Audit event publishing requires ScopeContext and EventEnvelope.');
        }
        NatsJetStreamEventPublisher::requireScope($scope, $event);

        $consumers = $this->consumerRouting->consumersFor($event, $consumers);

        return $this->carrier->enqueue($scope, $event, [...$consumers, AuditIngestor::CONSUMER]);
    }

    public static function defaultRouting(): OutboxConsumerNames
    {
        return new OutboxConsumerNames(routes: [[
            'consumer' => self::WEBHOOK_OUTBOUND_CONSUMER,
            'event_types' => self::WEBHOOK_EVENT_TYPES,
            'producer_cells' => self::TENANT_CELLS,
            'require_scope_id' => true,
        ]]);
    }
}
