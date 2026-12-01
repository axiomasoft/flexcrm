<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Outbox;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class NotificationOutboxWorker
{
    public function __construct(
        private DatabaseManager $database,
        private FencedConsumer $consumer,
        private NotificationEvents $events,
    ) {}

    public function handle(string $worker): int
    {
        $db = $this->database->connection('pgsql');
        if ($db->getConfig('username') !== 'comms_social_worker') {
            throw new LogicException('Notification consumption requires the Comms worker role.');
        }

        return $this->consumer->consumeBatch($db, $this->events, $worker, 1)->ackedCount;
    }
}
