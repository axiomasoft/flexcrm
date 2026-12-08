<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Realtime;

use Closure;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Infrastructure\Realtime\ResilientReverbRealtimePublisher;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use Illuminate\Container\Attributes\Give;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Http\Client\Factory;
use Illuminate\Redis\Connections\Connection as RedisConnection;

final readonly class ReverbRealtimePublisher implements RealtimeBroker
{
    private ResilientReverbRealtimePublisher $inner;

    public function __construct(
        Factory $http,
        ReverbCredentials $credentials,
        RealtimeChannelNames $names,
        ConnectionHygiene $hygiene,
        #[Give(RedisFactory::class)] RedisFactory|RedisConnection $redis,
        ?Closure $clockMs = null,
    ) {
        $this->inner = new ResilientReverbRealtimePublisher(
            $http,
            $credentials,
            $names,
            $hygiene,
            $redis,
            $clockMs,
        );
    }

    public function publish(array $channels, string $event, array $metadata): void
    {
        $this->inner->publish($channels, $event, $metadata);
    }

    public function terminate(string $userKey): void
    {
        $this->inner->terminate($userKey);
    }

    public function probe(): void
    {
        $this->inner->probe();
    }
}
