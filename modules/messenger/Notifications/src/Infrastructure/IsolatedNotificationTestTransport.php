<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\ConnectionHygiene;
use Illuminate\Contracts\Redis\Factory;
use LogicException;

/** An isolated, expiring test mailbox. It has no destination on the live broker or mail service. */
readonly class IsolatedNotificationTestTransport
{
    private const string SAMPLE = '{"fixtureId":"test-notice","message":"Synthetic notification"}';

    public function __construct(private Factory $redis, private ConnectionHygiene $hygiene) {}

    public function deliver(ScopeContext $scope, string $channel, string $id): bool
    {
        $key = $this->key($scope, $channel, $id);
        $this->hygiene->assertIdle();

        // Store only the fixed sample. Replays cannot replace a receipt or extend its lifetime.
        return $this->redis->connection('reverb_state')->eval(<<<'LUA'
            redis.call('SET', KEYS[1], ARGV[1], 'EX', 86400, 'NX')
            return redis.call('GET', KEYS[1]) == ARGV[1] and 1 or 0
            LUA, 1, $key, self::SAMPLE) === 1;
    }

    public function acknowledged(ScopeContext $scope, string $channel, string $id): bool
    {
        $key = $this->key($scope, $channel, $id);
        $this->hygiene->assertIdle();

        return $this->redis->connection('reverb_state')->get($key) === self::SAMPLE;
    }

    private function key(ScopeContext $scope, string $channel, string $id): string
    {
        if ($scope->scopeId === null || $scope->actorId === null || $scope->activeRoleId === null) {
            throw new LogicException('A notification test requires a scoped recipient.');
        }

        return implode(':', ['msg', $scope->accountId, 'test-notice', $scope->scopeId, $scope->actorId, $scope->activeRoleId, $channel, $id]);
    }
}
