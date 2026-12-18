<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;

/**
 * Publishes compact Principal-Group URN membership/department deltas to Redis `acl:principal:sync`
 * strictly outside open PostgreSQL transactions (`S04`, `CF-16`, `< 200ms` WS epoch fence).
 */
final class AclEpochDeltaPublisher
{
    public const string REDIS_CHANNEL = 'acl:principal:sync';

    /** @var list<Closure(): void> */
    private array $deferred = [];

    private readonly JcsCanonicalizer $jcs;

    /**
     * @param (Closure(string, string): void)|null $redisPublish `fn(string $channel, string $canonicalPayload): void`
     * @param (Closure(Closure(): void, Closure(Closure(): void): void): void)|null $afterCommitScheduler
     */
    public function __construct(
        private readonly ?Closure $redisPublish = null,
        private readonly ?Closure $afterCommitScheduler = null,
        ?JcsCanonicalizer $jcs = null,
        private readonly ?Closure $redisConnection = null,
    ) {
        $this->jcs = $jcs ?? new JcsCanonicalizer();
    }

    /**
     * @param array{
     *     account_id: string,
     *     company_id: string,
     *     project_id: string,
     *     acl_epoch: int,
     *     previous_acl_epoch: int,
     *     principal_urn: string,
     *     mutation: string,
     *     subject_user_id?: ?string,
     *     dept_path?: ?string,
     *     include_subdepartments?: ?bool
     * } $delta
     */
    public function publishDelta(array $delta): string
    {
        $rawJson = json_encode($delta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $canonical = $this->jcs->canonicalize($rawJson, true);

        if ($this->redisPublish === null) {
            return $canonical;
        }

        $publish = function () use ($canonical): void {
            ($this->redisPublish)(self::REDIS_CHANNEL, $canonical);
        };

        if ($this->afterCommitScheduler !== null) {
            ($this->afterCommitScheduler)(
                $publish,
                function (Closure $cb): void {
                    $this->deferred[] = $cb;
                },
            );
        } else {
            $publish();
        }

        return $canonical;
    }

    public function workspaceChanged(string $account, string $company, string $project, string $operation, int $epoch, int $version): void
    {
        $payload = $this->jcs->canonicalizeValue([
            'event' => 'projects.workspace.changed.v1', 'account_id' => $account, 'company_id' => $company,
            'project_id' => $project, 'operation_id' => $operation, 'acl_epoch' => $epoch, 'version' => $version,
        ], true);
        $key = self::key($account, $company, $project);
        // Keep the durable PG event until both the stream append and the owner-side
        // invalidation succeed. A lost reply can be retried with the same operation.
        $result = $this->connection()->eval(<<<'LUA'
            local previous = redis.call('GET', KEYS[3])
            if previous then
                if previous == ARGV[1] then return 0 end
                return -1
            end
            local current = redis.call('HMGET', KEYS[2], 'epoch', 'version')
            redis.call('XADD', KEYS[1], '*', 'operation_id', ARGV[2], 'digest', ARGV[1], 'payload', ARGV[3])
            if tonumber(ARGV[4]) >= tonumber(current[1] or '0') and tonumber(ARGV[5]) >= tonumber(current[2] or '0') then
                redis.call('HSET', KEYS[2], 'epoch', ARGV[4], 'version', ARGV[5])
            end
            redis.call('SET', KEYS[3], ARGV[1])
            return 1
            LUA, 3, $key.':events', $key.':watermark', $key.':published:'.$operation,
            hash('sha256', $payload), $operation, $payload, $epoch, $version);
        if (!in_array($result, [0, 1], true)) {
            throw new \RuntimeException($result === -1 ? 'Conflicting project operation.' : 'ACL publication is unavailable.');
        }
    }

    /** Reject an authorization snapshot superseded between its PG read and its signed reply. */
    public function currentVersions(string $account, string $company, string $project, int $epoch, int $version): bool
    {
        $current = $this->connection()->hgetall(self::key($account, $company, $project).':watermark');

        return $current === [] || (is_array($current) && isset($current['epoch'], $current['version'])
            && $epoch >= (int) $current['epoch'] && $version >= (int) $current['version']);
    }

    private static function key(string $account, string $company, string $project): string
    {
        return 'projects:{'.$account.':'.$company.':'.$project.'}';
    }

    private function connection(): object
    {
        if (!$this->redisConnection) {
            throw new \RuntimeException('ACL publication is unavailable.');
        }

        return ($this->redisConnection)();
    }

    public function flushDeferred(): int
    {
        $pending = $this->deferred;
        $this->deferred = [];
        $count = 0;

        foreach ($pending as $cb) {
            $cb();
            ++$count;
        }

        return $count;
    }
}
