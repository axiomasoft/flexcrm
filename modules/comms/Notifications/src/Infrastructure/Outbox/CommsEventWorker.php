<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Outbox;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use Illuminate\Database\DatabaseManager;
use LogicException;

/** Fenced outbox worker consuming generic comms domain events on behalf of Console Presentation. */
final readonly class CommsEventWorker
{
    public function __construct(
        private DatabaseManager $database,
        private FencedConsumer $consumer,
        private CommsEventConsumer $events,
    ) {}

    public function handle(string $worker): int
    {
        $db = $this->database->connection('pgsql');
        if ($db->getConfig('username') !== 'comms_social_worker') {
            throw new LogicException('Comms event consumption requires the Comms worker role.');
        }

        return $this->consumer->consumeBatch($db, $this->events, $worker)->ackedCount;
    }
}
