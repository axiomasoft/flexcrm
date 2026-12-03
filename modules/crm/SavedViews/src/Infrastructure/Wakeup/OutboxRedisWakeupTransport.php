<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure\Wakeup;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntent;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupTransport;
use FlexCrm\Sdk\Entity\EntityRef;
use Illuminate\Database\ConnectionInterface;

/**
 * Redis Streams + Reverb wakeup transport without PG `LISTEN/NOTIFY` (`S04`, `CF-13`).
 *
 * Resolves the Redis connection lazily so container registration/boot does not open
 * a live Redis socket during CLI/manifest compilation.
 */
final readonly class OutboxRedisWakeupTransport implements WakeupTransport
{
    private const string SINK_NAME = 'redis.wakeup_stream';

    /**
     * @param object|(Closure(): object) $redis Redis connection/driver or lazy factory supporting `xadd`/`xrange` or `rpush`/`lrange`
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

        $redis = $this->resolveRedis();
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

        if (method_exists($redis, 'xadd')) {
            $redis->xadd($streamKey, '*', ['event' => $envelope]);

            return;
        }

        if (method_exists($redis, 'command')) {
            $redis->command('xadd', [$streamKey, '*', ['event' => $envelope]]);

            return;
        }

        if (method_exists($redis, 'rpush')) {
            $redis->rpush($streamKey, $envelope);
        }
    }

    public function readBatch(string $streamKey, ?string $cursor, int $batchSize): array
    {
        $this->assertOutsideTransaction();

        $redis = $this->resolveRedis();
        $count = max(1, $batchSize);

        if (method_exists($redis, 'xrange')) {
            return $this->readStreamEntries(
                $redis->xrange($streamKey, self::streamStartId($cursor), '+', $count),
                $cursor,
            );
        }

        if (method_exists($redis, 'command')) {
            return $this->readStreamEntries(
                $redis->command('xrange', [$streamKey, self::streamStartId($cursor), '+', $count]),
                $cursor,
            );
        }

        if (! method_exists($redis, 'lrange')) {
            return ['items' => [], 'next_cursor' => $cursor];
        }

        $offset = $cursor !== null && ctype_digit($cursor) ? (int) $cursor : 0;
        $end = $offset + $count - 1;
        /** @var list<string> $rawItems */
        $rawItems = $redis->lrange($streamKey, $offset, $end);

        $items = [];
        foreach ($rawItems as $raw) {
            $decodedItem = $this->decodeEnvelope($raw);
            if ($decodedItem !== null) {
                $items[] = $decodedItem;
            }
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

    /**
     * @return array{
     *   items: list<array{dispatch_id: string, company_id: string, intent: WakeupIntent}>,
     *   next_cursor: ?string
     * }
     */
    private function readStreamEntries(mixed $rawEntries, ?string $cursor): array
    {
        if (! is_array($rawEntries) || $rawEntries === []) {
            return ['items' => [], 'next_cursor' => $cursor];
        }

        $items = [];
        $lastEntryId = null;

        foreach ($rawEntries as $entryId => $fields) {
            $entryIdStr = (string) $entryId;
            if ($cursor !== null && $entryIdStr === $cursor) {
                continue;
            }

            $lastEntryId = $entryIdStr;
            $rawEnvelope = is_array($fields) ? ($fields['event'] ?? null) : (is_string($fields) ? $fields : null);
            if (! is_string($rawEnvelope) || $rawEnvelope === '') {
                continue;
            }

            $decodedItem = $this->decodeEnvelope($rawEnvelope);
            if ($decodedItem !== null) {
                $items[] = $decodedItem;
            }
        }

        return [
            'items' => $items,
            'next_cursor' => $lastEntryId ?? $cursor,
        ];
    }

    /**
     * @return array{dispatch_id: string, company_id: string, intent: WakeupIntent}|null
     */
    private function decodeEnvelope(string $raw): ?array
    {
        $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return null;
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

        return [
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

    private static function streamStartId(?string $cursor): string
    {
        if ($cursor === null || $cursor === '' || $cursor === '0') {
            return '-';
        }

        if (preg_match('/\A[0-9]+-[0-9]+\z/', $cursor) === 1) {
            return '('.$cursor;
        }

        return '-';
    }

    private function resolveRedis(): object
    {
        return $this->redis instanceof Closure ? ($this->redis)() : $this->redis;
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
