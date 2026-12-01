<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Infrastructure\Redis;

use FlexCrm\Modules\OfficeCollab\Domain\Revocation\ControlPublisher;
use FlexCrm\Modules\OfficeCollab\Domain\Revocation\PermissionChanged;
use Illuminate\Contracts\Redis\Factory;
use RuntimeException;

final readonly class RedisCollaborationControl implements ControlPublisher
{
    public const string CHANNEL = 'vaulter:collab:control';
    public const int TTL_SECONDS = 360;

    private const string PUBLISH = <<<'LUA'
        local previous = redis.call('HGET', KEYS[1], ARGV[1])
        local incoming = ARGV[2]
        if previous and (#previous > #incoming or (#previous == #incoming and previous > incoming)) then
          return 0
        end
        redis.call('HSET', KEYS[1], ARGV[1], incoming)
        redis.call('EXPIRE', KEYS[1], ARGV[3])
        redis.call('PUBLISH', ARGV[4], ARGV[5])
        return 1
        LUA;

    public function __construct(private Factory $redis) {}

    public function publish(PermissionChanged $change): void
    {
        $result = $this->redis->connection('collab_control')->eval(
            self::PUBLISH,
            1,
            'vaulter:collab:pv:'.$change->company,
            $change->scope->key(),
            (string) $change->version,
            (string) self::TTL_SECONDS,
            self::CHANNEL,
            json_encode($change->controlFrame(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
        if ($result !== 0 && $result !== 1) {
            throw new RuntimeException('Collaboration control was not acknowledged by Redis.');
        }
    }
}
