<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class OutboundWebhookWorker
{
    public function __construct(
        private DatabaseManager $database,
        private FencedConsumer $consumer,
        private OutboundWebhookOutboxConsumer $handler,
    ) {}

    public function consume(string $worker, int $limit = 10): int
    {
        $db = $this->database->connection('pgsql');
        if (!in_array($db->getConfig('username'), ['feed_worker', 'comms_social_worker'], true)) {
            throw new LogicException('Webhook consumption requires the Feed worker role.');
        }

        return $this->consumer->consumeBatch($db, $this->handler, $worker, $limit)->ackedCount;
    }
}
