<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use Closure;
use DateTimeImmutable;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Application\Ports\PolicyEpochPublisher as PolicyEpochPublisherApi;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Redis\Connections\Connection;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Throwable;

final readonly class PolicyEpochPublisher implements PolicyEpochPublisherApi
{
    private const string PUBLISH = <<<'LUA'
        local previous = redis.call('GET', KEYS[2])
        local epoch = ARGV[1]
        if previous and (#previous > #epoch or (#previous == #epoch and previous > epoch)) then
            return 0
        end
        local issued = ARGV[6]
        local published = redis.call('GET', KEYS[4])
        local prefix = epoch .. ':'
        if published and string.sub(published, 1, #prefix) == prefix
            and tonumber(string.sub(published, #prefix + 1)) >= tonumber(issued) then
            return 0
        end
        redis.call('DEL', KEYS[1])
        redis.call('SET', KEYS[2], epoch, 'EX', 86400)
        for _, feature in ipairs(redis.call('SMEMBERS', KEYS[3])) do
            redis.call('DEL', ARGV[5] .. feature)
        end
        redis.call('DEL', KEYS[3])
        for index = 7, #ARGV do
            redis.call('SET', ARGV[5] .. ARGV[index], '1', 'EX', 86400)
            redis.call('SADD', KEYS[3], ARGV[index])
        end
        redis.call('EXPIRE', KEYS[3], 86400)
        if tonumber(ARGV[3]) > 0 then
            redis.call('SET', KEYS[1], ARGV[2], 'EX', ARGV[3])
        else
            redis.call('DEL', KEYS[1])
        end
        redis.call('PUBLISH', 'entitlements.policy_epoch.bumped', ARGV[4])
        redis.call('SET', KEYS[4], prefix .. issued, 'EX', 86400)
        return 1
        LUA;

    public function __construct(
        private Connection|Closure $redis,
        private JcsCanonicalizer $jcs,
        private LoggerInterface $log,
        private CentralDatabase $database,
        private ?string $spaceId = null,
    ) {}

    public function afterCommit(object $tx, string $outboxId): void
    {
        if (!$tx instanceof PostgresConnection) {
            throw new LogicException('Policy epoch publication requires a PostgreSQL connection.');
        }
        $tx->afterCommit(fn () => $this->attempt($outboxId));
    }

    public function drainPending(): void
    {
        try {
            $db = $this->publicationConnection();
            $ids = $db->transaction(static function () use ($db): array {
                return $db->table('entitlements.cp_entitlement_outbox')->useWritePdo()
                    ->whereNull('published_at')
                    ->orderBy('severity')->orderBy('created_at')->orderBy('id')
                    ->limit(100)
                    ->lock('for update skip locked')
                    ->pluck('id')->all();
            });
        } catch (Throwable $failure) {
            $this->log->error('Entitlement outbox polling unavailable', ['exception' => $failure]);

            return;
        }
        foreach ($ids as $id) {
            if (!$this->attempt($id)) {
                return;
            }
        }
    }

    private function attempt(string $outboxId): bool
    {
        try {
            $this->publishPending($outboxId);

            return true;
        } catch (\RedisException|\Predis\Connection\ConnectionException $failure) {
            $this->log->error('Redis entitlement publication unavailable', ['outbox_id' => $outboxId, 'exception' => $failure]);

            return false;
        } catch (Throwable $failure) {
            $this->log->error('Entitlement epoch publication pending', ['outbox_id' => $outboxId, 'exception' => $failure]);

            return true;
        }
    }

    /** Retry one durable intent. Row locking uses SKIP LOCKED and Redis I/O stays strictly in Tx0 (S04). */
    public function publishPending(string $outboxId): void
    {
        $db = $this->publicationConnection();
        $work = $db->transaction(fn (): ?array => $this->claimIntent($db, $outboxId));
        if ($work === null) {
            return;
        }
        [$account, $epoch, $issued, $intent] = $work;
        $event = $this->jcs->canonicalize(json_encode($intent->event, JSON_THROW_ON_ERROR), zeroFloat: true);
        $ttl = max(0, min(300, $intent->expires_at_unix - time()));
        $redis = $this->redis instanceof Closure ? ($this->redis)() : $this->redis;
        $result = $redis->eval(
            self::PUBLISH,
            4,
            'ent:snap:v1:'.$account,
            'ent:epoch:v1:'.$account,
            'ent:kill-index:v1:'.$account,
            'ent:published:v1:'.$account,
            $epoch,
            $intent->snapshot ?? '',
            (string) $ttl,
            $event,
            'ent:kill:v1:'.$account.':',
            (string) $issued,
            ...$intent->event->blocked_features,
        );
        if (!in_array($result, [0, 1], true)) {
            throw new RuntimeException('Redis did not acknowledge entitlement publication.');
        }

        $db->transaction(static function () use ($db, $outboxId): void {
            $locked = $db->table('entitlements.cp_entitlement_outbox')->useWritePdo()
                ->where('id', $outboxId)->whereNull('published_at')
                ->lock('for update skip locked')->first(['id']);
            if ($locked !== null) {
                $db->table('entitlements.cp_entitlement_outbox')->where('id', $outboxId)
                    ->whereNull('published_at')->update(['published_at' => $db->raw('pg_catalog.now()')]);
            }
        });
    }

    /** @return array{string, string, int, stdClass}|null */
    private function claimIntent(PostgresConnection $db, string $outboxId): ?array
    {
        $row = $db->table('entitlements.cp_entitlement_outbox')->useWritePdo()
            ->where('id', $outboxId)->whereNull('published_at')
            ->lock('for update skip locked')->first();
        if ($row === null) {
            return null;
        }
        $intent = json_decode($row->payload_json, false, flags: JSON_THROW_ON_ERROR);
        $account = $row->account_id;
        $epoch = (string) $row->policy_epoch;
        $spaceId = $this->resolveSpaceId($db, $intent);
        $current = $db->table('entitlements.cp_entitlement_epoch_heads as head')->useWritePdo()
            ->leftJoin('entitlements.cp_entitlement_snapshots as snapshot', static function ($join): void {
                $join->on('snapshot.space_id', '=', 'head.space_id')
                    ->on('snapshot.account_id', '=', 'head.account_id')
                    ->on('snapshot.policy_epoch', '=', 'head.policy_epoch');
            })
            ->where('head.space_id', $spaceId)
            ->where('head.account_id', $account)
            ->first(['head.policy_epoch', 'snapshot.issued_at']);
        $issued = (new DateTimeImmutable($intent->event->occurred_at))->getTimestamp();
        if ((int) ($current->policy_epoch ?? 0) > (int) $epoch || (isset($current->issued_at)
            && (int) $current->policy_epoch === (int) $epoch && (new DateTimeImmutable($current->issued_at))->getTimestamp() > $issued)) {
            $db->table('entitlements.cp_entitlement_outbox')->where('id', $outboxId)
                ->whereNull('published_at')->update(['published_at' => $db->raw('pg_catalog.now()')]);

            return null;
        }

        return [$account, $epoch, $issued, $intent];
    }

    private function resolveSpaceId(PostgresConnection $db, stdClass $intent): string
    {
        if (is_string($intent->space_id ?? null) && $intent->space_id !== '') {
            return $intent->space_id;
        }
        if ($this->spaceId !== null && $this->spaceId !== '') {
            return $this->spaceId;
        }
        $space = $db->table('entitlements.trf_spaces')->useWritePdo()->orderBy('id')->value('id');
        if (!is_string($space) || $space === '') {
            throw new RuntimeException('Entitlement publication space is unavailable.');
        }

        return $space;
    }

    private function publicationConnection(): PostgresConnection
    {
        $db = $this->database->verified();
        if ($db->transactionLevel() !== 0 || !in_array($db->getConfig('username'), ['cp_runtime', 'cp_worker'], true)) {
            throw new LogicException('Entitlement publication requires Tx0.');
        }

        return $db;
    }
}
