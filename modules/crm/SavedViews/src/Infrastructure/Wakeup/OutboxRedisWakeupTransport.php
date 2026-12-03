<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Wakeup;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupTransport;
use FlexCrm\Modules\SavedViews\Domain\ValueObjects\WakeupIntent;
use FlexCrm\Sdk\Entity\EntityRef;
use Illuminate\Database\ConnectionInterface;

/**
 * Redis Streams + Reverb wakeup transport without PG `LISTEN/NOTIFY` (`S04`, `CF-13`).
 */
final readonly class OutboxRedisWakeupTransport implements WakeupTransport
{
    private const string SINK_NAME = 'redis.wakeup_stream';

    /**
     * @param object $redis Redis connection/driver supporting `rpush`/`xadd`/`lrange` or `xrange`
     * @param ConnectionInterface|(Closure(): ?ConnectionInterface)|null $dbConnectionGuard
     */
    public function __construct(
        private object $redis,
        private ConnectionInterface|Closure|null $dbConnectionGuard = null,
    ) {}

    public function publish(
        WakeupIntent $intent,
        string $accountId,
        string $companyId,
        string $dispatchId,
    ): void {
        $this->assertOutsideTransaction();

        $streamKey = self::streamKey($accountId);
        $envelope = json_encode([
            'dispatch_id' => $dispatchId,
            'account_id' => $accountId,
            'company_id' => $companyId,
            'wakeup_type' => $intent->wakeupType,
            'dedupe_key' => $intent->dedupeKey,
            'entity_type' => $intent->entity->type->value,
            'entity_id' => $intent->entity->id->value,
            'due_at' => $intent->dueAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'correlation_id' => $intent->correlationId,
            'payload' => $intent->payload,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (method_exists($this->redis, 'xadd')) {
            $this->redis->xadd($streamKey, '*', ['event' => $envelope]);

            return;
        }

        if (method_exists($this->redis, 'rpush')) {
            $this->redis->rpush($streamKey, $envelope);
        }
    }

    public function readBatch(string $streamKey, ?string $cursor, int $batchSize): array
    {
        $this->assertOutsideTransaction();

        if (! method_exists($this->redis, 'lrange')) {
            return ['items' => [], 'next_cursor' => $cursor];
        }

        $offset = $cursor !== null && ctype_digit($cursor) ? (int) $cursor : 0;
        $end = $offset + max(1, $batchSize) - 1;
        /** @var list<string> $rawItems */
        $rawItems = $this->redis->lrange($streamKey, $offset, $end);

        $items = [];
        foreach ($rawItems as $raw) {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                continue;
            }
            $entityType = (string) ($decoded['entity_type'] ?? '');
            $entityId = (string) ($decoded['entity_id'] ?? '');
            $dispatchId = (string) ($decoded['dispatch_id'] ?? '');
            $companyId = (string) ($decoded['company_id'] ?? '');
            $wakeupType = (string) ($decoded['wakeup_type'] ?? '');
            $dedupeKey = (string) ($decoded['dedupe_key'] ?? '');
            $dueAt = (string) ($decoded['due_at'] ?? 'now');
            $payload = is_array($decoded['payload'] ?? null) ? $decoded['payload'] : [];
            $correlationId = is_string($decoded['correlation_id'] ?? null) ? $decoded['correlation_id'] : null;

            $items[] = [
                'dispatch_id' => $dispatchId,
                'company_id' => $companyId,
                'intent' => new WakeupIntent(
                    entity: EntityRef::of($entityType, $entityId),
                    wakeupType: $wakeupType,
                    dedupeKey: $dedupeKey,
                    dueAt: new DateTimeImmutable($dueAt),
                    payload: $payload,
                    correlationId: $correlationId,
                ),
            ];
        }

        $nextCursor = $rawItems !== [] ? (string) ($offset + count($rawItems)) : $cursor;

        return [
            'items' => $items,
            'next_cursor' => $nextCursor,
        ];
    }

    public static function streamKey(string $accountId): string
    {
        return sprintf('{wakeup:%s}:stream', $accountId);
    }

    private function assertOutsideTransaction(): void
    {
        $conn = $this->dbConnectionGuard instanceof Closure
            ? ($this->dbConnectionGuard)()
            : $this->dbConnectionGuard;

        if ($conn instanceof ConnectionInterface) {
            ExternalIoGuard::assertOutsideTransaction($conn, self::SINK_NAME);
        }
    }
}
