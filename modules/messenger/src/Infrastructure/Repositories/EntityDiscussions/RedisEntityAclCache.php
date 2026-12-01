<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use LogicException;
use RedisException;

final readonly class RedisEntityAclCache implements EntityAclCache
{
    public function __construct(private Factory $redis, private ConnectionHygiene $hygiene) {}

    public function epochs(MessengerAccess $access, EntityReference $entity): ?array
    {
        $userEpoch = $this->userEpoch($access);
        $entityEpoch = $this->epoch($this->entityKey($access, $entity));

        return $userEpoch === null || $entityEpoch === null ? null : [$userEpoch, $entityEpoch];
    }

    public function userEpoch(MessengerAccess $access): ?int
    {
        return $this->epoch('acl:u_ep:'.$access->actorId);
    }

    public function decision(MessengerAccess $access, EntityReference $entity, int $userEpoch, int $entityEpoch, int $version): ?bool
    {
        $tag = $this->tag($access, $version);
        return match ($this->get($this->decisionKey($access, $entity, $userEpoch, $entityEpoch))) {
            $tag.':allow' => true,
            $tag.':deny' => false,
            default => null,
        };
    }

    public function storeDecision(MessengerAccess $access, EntityReference $entity, int $userEpoch, int $entityEpoch, int $version, bool $allowed): void
    {
        $value = $this->tag($access, $version).($allowed ? ':allow' : ':deny');
        $this->set($this->decisionKey($access, $entity, $userEpoch, $entityEpoch), $allowed ? 60 : 10, $value);
    }

    public function rotate(MessengerAccess $access, EntityReference $entity, int $version): void
    {
        try {
            $this->connection()->eval(<<<'LUA'
                local current = redis.call('GET', KEYS[1])
                local next = ARGV[1]
                if not current or #current < #next or (#current == #next and current < next) then
                    redis.call('SET', KEYS[1], next)
                end
                return 1
                LUA, 1, $this->entityKey($access, $entity), (string) $version);
        } catch (RedisException) {
            // A missing or mismatched epoch bypasses both fast paths.
        }
    }

    public function visibleChannels(MessengerAccess $access): array
    {
        $epoch = $this->userEpoch($access);
        $raw = $epoch === null ? null : $this->get($this->visibilityKey($access, $epoch));
        $ids = $raw === null ? null : json_decode($raw, true);

        if (!is_array($ids)) {
            return [];
        }

        return array_filter($ids, static fn (mixed $version, mixed $id): bool => is_int($version) && EntityReference::isUuid($id), ARRAY_FILTER_USE_BOTH);
    }

    public function storeVisibleChannels(MessengerAccess $access, int $userEpoch, array $channels): void
    {
        $this->set($this->visibilityKey($access, $userEpoch), 60, json_encode((object) $channels, JSON_THROW_ON_ERROR));
    }

    private function tag(MessengerAccess $access, int $version): string
    {
        return hash('sha256', implode(':', [
            $access->scope->accountId, $access->scope->incarnation, $access->scope->scopeMode->value,
            $access->wireClaims['access_epoch'] ?? '', $access->wireClaims['role_revision'] ?? '',
            $access->wireClaims['policy_epoch'] ?? '', $access->wireClaims['org_epoch'] ?? '', $version,
        ]));
    }

    private function entityKey(MessengerAccess $access, EntityReference $entity): string
    {
        return "acl:e_ep:{$access->companyId}:".$entity->key();
    }

    private function decisionKey(MessengerAccess $access, EntityReference $entity, int $userEpoch, int $entityEpoch): string
    {
        return "acl:dec:{$access->companyId}:{$access->actorId}:{$access->scope->activeRoleId}:{$userEpoch}:".$entity->key().":{$entityEpoch}";
    }

    private function visibilityKey(MessengerAccess $access, int $epoch): string
    {
        return "ent_sub_visible:{$access->actorId}:{$access->scope->activeRoleId}:{$epoch}:".$this->tag($access, 0).":{$access->companyId}";
    }

    private function epoch(string $key): ?int
    {
        $value = $this->get($key);
        $epoch = $value === null ? false : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        return $epoch === false ? null : $epoch;
    }

    private function get(string $key): ?string
    {
        try {
            $value = $this->connection()->get($key);

            return is_string($value) ? $value : null;
        } catch (RedisException) {
            return null;
        }
    }

    private function set(string $key, int $ttl, string $value): void
    {
        try {
            $this->connection()->setex($key, $ttl, $value);
        } catch (RedisException) {
            // The authoritative check may still succeed.
        }
    }

    private function connection(): PhpRedisConnection
    {
        $this->hygiene->assertIdle();

        $connection = $this->redis->connection('cache');
        if (!$connection instanceof PhpRedisConnection) {
            throw new LogicException('Entity ACL caching requires the Comms phpredis connection.');
        }

        return $connection;
    }
}
