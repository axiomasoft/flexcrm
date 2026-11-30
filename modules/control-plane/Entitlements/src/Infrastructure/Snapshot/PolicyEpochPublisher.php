<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Entitlements\Infrastructure\Database\CentralDatabase;
use Illuminate\Database\PostgresConnection;
use Illuminate\Redis\Connections\Connection;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

final readonly class PolicyEpochPublisher
{
    private const string PUBLISH = <<<'LUA'
        local previous = redis.call('GET', KEYS[2])
        local epoch = ARGV[1]
        if previous and (#previous > #epoch or (#previous == #epoch and previous > epoch)) then
            return 0
        end
        if redis.call('GET', KEYS[4]) == epoch then
            return 0
        end
        redis.call('DEL', KEYS[1])
        redis.call('SET', KEYS[2], epoch, 'EX', 86400)
        for _, feature in ipairs(redis.call('SMEMBERS', KEYS[3])) do
            redis.call('DEL', ARGV[5] .. feature)
        end
        redis.call('DEL', KEYS[3])
        for index = 6, #ARGV do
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
        redis.call('SET', KEYS[4], epoch, 'EX', 86400)
        return 1
        LUA;

    public function __construct(
        private Connection $redis,
        private JcsCanonicalizer $jcs,
        private LoggerInterface $log,
        private CentralDatabase $database,
    ) {}

    public function afterCommit(PostgresConnection $db, string $outboxId): void
    {
        $db->afterCommit(function () use ($outboxId): void {
            try {
                $this->publishPending($outboxId);
            } catch (Throwable $failure) {
                $this->log->error('Entitlement epoch publication pending', ['outbox_id' => $outboxId, 'exception' => $failure]);
            }
        });
    }

    /** Retry one durable intent. Concurrent publishers are fenced by the atomic Redis epoch comparison. */
    public function publishPending(string $outboxId): void
    {
        $db = $this->database->verified();
        if ($db->transactionLevel() !== 0 || $db->getConfig('username') !== 'cp_worker') {
            throw new LogicException('Entitlement publication requires Tx0.');
        }
        $pending = $db->table('entitlements.cp_entitlement_outbox')->useWritePdo()
            ->where('id', $outboxId)->whereNull('published_at');
        $row = $pending->first();
        if ($row === null) {
            return;
        }
        $intent = json_decode($row->payload_json, false, flags: JSON_THROW_ON_ERROR);
        $account = $row->account_id;
        $epoch = (string) $row->policy_epoch;
        $current = $db->table('entitlements.cp_entitlement_epoch_heads')->useWritePdo()->where('account_id', $account)->max('policy_epoch');
        if ((int) $current > (int) $epoch) {
            $pending->update(['published_at' => $db->raw('pg_catalog.now()')]);

            return;
        }
        $event = $this->jcs->canonicalize(json_encode($intent->event, JSON_THROW_ON_ERROR), zeroFloat: true);
        $ttl = max(0, min(300, $intent->expires_at_unix - time()));
        $result = $this->redis->eval(
            self::PUBLISH, 4, 'ent:snap:v1:'.$account, 'ent:epoch:v1:'.$account, 'ent:kill-index:v1:'.$account,
            'ent:published:v1:'.$account,
            $epoch, $intent->snapshot ?? '', (string) $ttl, $event, 'ent:kill:v1:'.$account.':', ...$intent->event->blocked_features,
        );
        if (!in_array($result, [0, 1], true)) {
            throw new RuntimeException('Redis did not acknowledge entitlement publication.');
        }
        $pending->update(['published_at' => $db->raw('pg_catalog.now()')]);
    }
}
