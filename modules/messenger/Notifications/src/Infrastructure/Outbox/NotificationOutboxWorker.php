<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Outbox;

use Closure;
use FlexChassis\Outbox\Consumer\FencedConsumer;
use Illuminate\Database\DatabaseManager;
use LogicException;

final readonly class NotificationOutboxWorker
{
    public const int BATCH_LIMIT = 150;
    public const int EMPTY_MIN_DELAY_MS = 50;
    public const int EMPTY_MAX_DELAY_MS = 500;
    public const int PARTIAL_DELAY_MS = 10;

    public function __construct(
        private DatabaseManager $database,
        private FencedConsumer $consumer,
        private NotificationEvents $events,
    ) {}

    public function handle(string $worker): int
    {
        $db = $this->database->connection('pgsql');
        if (!in_array($db->getConfig('username'), ['messenger_worker', 'comms_social_worker'], true)) {
            throw new LogicException('Notification consumption requires the Messenger worker role.');
        }

        return $this->consumer->consumeBatch($db, $this->events, $worker, self::BATCH_LIMIT)->ackedCount;
    }

    /**
     * @param (Closure(int, int): int)|null $randomInt
     * @return array{acked: int, delay_ms: int}
     */
    public function runCycle(string $worker, ?Closure $randomInt = null): array
    {
        $acked = $this->handle($worker);

        return [
            'acked' => $acked,
            'delay_ms' => self::nextDelayMs($acked, $randomInt),
        ];
    }

    /** @param (Closure(int, int): int)|null $randomInt */
    public static function nextDelayMs(int $ackedCount, ?Closure $randomInt = null): int
    {
        if ($ackedCount >= self::BATCH_LIMIT) {
            return 0;
        }
        if ($ackedCount > 0) {
            return self::PARTIAL_DELAY_MS;
        }

        $rand = $randomInt ?? static fn (int $min, int $max): int => random_int($min, $max);

        return $rand(self::EMPTY_MIN_DELAY_MS, self::EMPTY_MAX_DELAY_MS);
    }
}
