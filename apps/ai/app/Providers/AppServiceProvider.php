<?php

declare(strict_types=1);

namespace FlexCrm\Ai\Providers;

use FlexCrm\Modules\OfficeAiBridge\Domain\Contracts\RealtimeBroker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisLuaThreePhaseCircuitBreaker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisStreamsReverbBroker;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\ServiceProvider;

/**
 * Application-level composition for `apps/ai` (OfficeAiBridge Redis Streams + Reverb broker).
 */
final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RedisLuaThreePhaseCircuitBreaker::class, fn (Application $app): RedisLuaThreePhaseCircuitBreaker => new RedisLuaThreePhaseCircuitBreaker(
            luaEvaluator: fn (string $script, array $keys, array $args): mixed => $this->evalLua($app->make(RedisFactory::class), $script, $keys, $args),
            clockSeconds: static fn (): int => time(),
        ));

        $this->app->bind(RealtimeBroker::class, fn (Application $app): RedisStreamsReverbBroker => $this->buildRealtimeBroker($app));
    }

    private function buildRealtimeBroker(Application $app): RedisStreamsReverbBroker
    {
        $redis = $app->make(RedisFactory::class);
        $db = $app->make(DatabaseManager::class);
        $http = $app->make(HttpFactory::class);
        $config = $app->make(ConfigRepository::class);

        return new RedisStreamsReverbBroker(
            circuitBreaker: $app->make(RedisLuaThreePhaseCircuitBreaker::class),
            streamAppender: fn (string $streamKey, string $eventType, array $frame): string => $this->appendStream($redis, $streamKey, $eventType, $frame),
            streamReader: fn (string $streamKey, string $afterCursor, int $limit): array => $this->readStreamEntries($redis, $streamKey, $afterCursor, $limit),
            reverbEventDispatcher: static function (string $url, string $channel, string $bodyJson) use ($http): void {
                $_ = $http->withOptions(['allow_redirects' => false])->connectTimeout(1)->timeout(2)
                    ->withBody($bodyJson, 'application/json')->post($url)->throw();
            },
            transactionLevelProbe: static fn (): int => $db->connection()->transactionLevel(),
            clockSeconds: static fn (): int => time(),
            reverbOrigin: $this->configString($config, 'vaulter-ai.reverb.origin', RedisStreamsReverbBroker::DEFAULT_REVERB_ORIGIN),
            reverbAppId: $this->configString($config, 'vaulter-ai.reverb.app_id'),
            reverbKey: $this->configString($config, 'vaulter-ai.reverb.key'),
            reverbSecret: $this->configString($config, 'vaulter-ai.reverb.secret'),
        );
    }

    /** @return list<array{cursor: string, event_type: string, payload: array<string, mixed>}> */
    private function readStreamEntries(RedisFactory $redis, string $streamKey, string $afterCursor, int $limit): array
    {
        $raw = $this->fetchStreamRange($redis, $streamKey, $this->exclusiveStartCursor($afterCursor), $limit);
        if (! is_array($raw)) {
            return [];
        }
        $entries = [];
        foreach ($raw as $streamId => $fields) {
            $entries[] = $this->decodeStreamEntry((string) $streamId, $fields);
        }

        return $entries;
    }

    private function exclusiveStartCursor(string $afterCursor): string
    {
        return in_array($afterCursor, ['', '0-0'], true) ? '-' : '('.$afterCursor;
    }

    /** @return array{cursor: string, event_type: string, payload: array<string, mixed>} */
    private function decodeStreamEntry(string $streamId, mixed $fields): array
    {
        if (! is_array($fields)) {
            return ['cursor' => $streamId, 'event_type' => '', 'payload' => []];
        }

        return ['cursor' => $streamId, 'event_type' => $this->stringField($fields, 'event'), 'payload' => $this->decodeJsonField($fields, 'payload')];
    }

    /** @param array<mixed, mixed> $fields */
    private function stringField(array $fields, string $key): string
    {
        return is_string($fields[$key] ?? null) ? $fields[$key] : '';
    }

    /**
     * @param array<mixed, mixed> $fields
     * @return array<string, mixed>
     */
    private function decodeJsonField(array $fields, string $key): array
    {
        $raw = $fields[$key] ?? '';

        return is_string($raw) ? $this->decodeJsonString($raw) : [];
    }

    /** @return array<string, mixed> */
    private function decodeJsonString(string $raw): array
    {
        $decoded = $raw === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }

    private function configString(ConfigRepository $config, string $key, string $default = ''): string
    {
        $value = $config->get($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /**
     * @param list<string> $keys
     * @param list<int|string> $args
     */
    private function evalLua(RedisFactory $redis, string $script, array $keys, array $args): mixed
    {
        $conn = $redis->connection();

        return $conn instanceof PhpRedisConnection
            ? $conn->eval($script, count($keys), ...$keys, ...$args)
            : $conn->command('EVAL', [$script, count($keys), ...$keys, ...$args]);
    }

    /** @param array<string, mixed> $frame */
    private function appendStream(RedisFactory $redis, string $streamKey, string $eventType, array $frame): string
    {
        $conn = $redis->connection();
        $payload = json_encode($frame, JSON_THROW_ON_ERROR);

        return (string) ($conn instanceof PhpRedisConnection
            ? $conn->command('xAdd', [$streamKey, '*', ['event' => $eventType, 'payload' => $payload], 1000, true])
            : $conn->command('XADD', [$streamKey, 'MAXLEN', '~', '1000', '*', 'event', $eventType, 'payload', $payload]));
    }

    private function fetchStreamRange(RedisFactory $redis, string $streamKey, string $start, int $limit): mixed
    {
        $conn = $redis->connection();

        return $conn instanceof PhpRedisConnection
            ? $conn->command('xRange', [$streamKey, $start, '+', $limit])
            : $conn->command('XRANGE', [$streamKey, $start, '+', 'COUNT', $limit]);
    }
}
