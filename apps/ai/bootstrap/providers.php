<?php

declare(strict_types=1);

use AgenToolsPlatform\Laravel\AgenToolsServiceProvider;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentRuntimeServiceProvider;
use FlexCrm\Modules\AgentRuntime\Infrastructure\Metering\AgentRuntimeServiceProvider as AgentMeteringServiceProvider;
use FlexCrm\Modules\ExternalEgress\Infrastructure\ExternalEgressServiceProvider;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\KnowledgeRagServiceProvider;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubServiceProvider;
use FlexCrm\Modules\OfficeAiBridge\Domain\Contracts\RealtimeBroker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisLuaThreePhaseCircuitBreaker;
use FlexCrm\Modules\OfficeAiBridge\Infrastructure\RedisStreamsReverbBroker;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Proxyma\Laravel\ProxymaServiceProvider;

// Compose OfficeAiBridge alongside McpHub, AgentRuntime, KnowledgeRag, and ExternalEgress.
if (! class_exists(OfficeAiBridgeServiceProvider::class, false)) {
    final class OfficeAiBridgeServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->bind(RedisLuaThreePhaseCircuitBreaker::class, static fn (Application $app): RedisLuaThreePhaseCircuitBreaker => new RedisLuaThreePhaseCircuitBreaker(
                luaEvaluator: static fn (string $script, array $keys, array $args): mixed => $app->make(RedisFactory::class)->connection()->eval($script, count($keys), ...$keys, ...$args),
                clockSeconds: static fn (): int => time(),
            ));

            $this->app->bind(RealtimeBroker::class, static function (Application $app): RedisStreamsReverbBroker {
                $redis = $app->make(RedisFactory::class);
                $db = $app->make(DatabaseManager::class);
                $http = $app->make(HttpFactory::class);

                return new RedisStreamsReverbBroker(
                    circuitBreaker: $app->make(RedisLuaThreePhaseCircuitBreaker::class),
                    streamAppender: static fn (string $streamKey, string $eventType, array $frame): string => (string) $redis->connection()->command('XADD', [$streamKey, 'MAXLEN', '~', '1000', '*', 'event', $eventType, 'payload', json_encode($frame, JSON_THROW_ON_ERROR)]),
                    streamReader: static fn (string $streamKey, string $afterCursor, int $limit): array => (array) $redis->connection()->command('XRANGE', [$streamKey, $afterCursor, '+', 'COUNT', $limit]),
                    reverbEventDispatcher: static function (string $url, string $channel, string $bodyJson) use ($http): void {
                        $_ = $http->withOptions(['allow_redirects' => false])->connectTimeout(1)->timeout(2)->withBody($bodyJson, 'application/json')->post($url)->throw();
                    },
                    transactionLevelProbe: static fn (): int => $db->connection()->transactionLevel(),
                    clockSeconds: static fn (): int => time(),
                    reverbOrigin: (string) ($app['config']->get('vaulter-ai.reverb.origin') ?? RedisStreamsReverbBroker::DEFAULT_REVERB_ORIGIN),
                    reverbAppId: (string) ($app['config']->get('vaulter-ai.reverb.app_id') ?? 'flexcrm-ai'),
                    reverbKey: (string) ($app['config']->get('vaulter-ai.reverb.key') ?? 'flexcrm-reverb-key'),
                    reverbSecret: (string) ($app['config']->get('vaulter-ai.reverb.secret') ?? 'flexcrm-reverb-secret'),
                );
            });
        }
    }
}

return [
    PackmanServiceProvider::class,
    PluginsServiceProvider::class,
    SchemaServiceProvider::class,
    ProxymaServiceProvider::class,
    ExternalEgressServiceProvider::class,
    AgenToolsServiceProvider::class,
    AgentMeteringServiceProvider::class,
    AgentRuntimeServiceProvider::class,
    McpHubServiceProvider::class,
    KnowledgeRagServiceProvider::class,
    OfficeAiBridgeServiceProvider::class,
];
