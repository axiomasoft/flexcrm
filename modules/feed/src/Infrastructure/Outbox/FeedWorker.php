<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\Outbox;

use FlexChassis\Outbox\Consumer\FencedConsumer;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Application\Ports\Polls;
use FlexCrm\Modules\Feed\Infrastructure\FeedWorkerScope;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

final readonly class FeedWorker
{
    public function __construct(
        private DatabaseManager $database,
        private FencedConsumer $consumer,
        private ConsumerHandlerInterface $events,
        private FeedWorkerScope $scopes,
        private FeedTransaction $transaction,
        private Polls $polls,
    ) {}

    public function consume(string $worker): int
    {
        $result = $this->consumer->consumeBatch($this->connection(), $this->events, $worker);

        return $result->ackedCount;
    }

    public function closePolls(string $company): int
    {
        $this->connection();
        $scope = $this->scopes->forCompany($company);
        $total = 0;
        do {
            $count = $this->transaction->run($scope, fn () => $this->polls->closeDue(100));
            $total += $count;
        } while ($count === 100);

        return $total;
    }

    private function connection(): Connection
    {
        $db = $this->database->connection('pgsql');
        if ($db->scalar('SELECT current_user', [], false) !== 'comms_social_worker') {
            throw new RuntimeException('Company feed background processing requires the Comms worker role.');
        }

        return $db;
    }
}
