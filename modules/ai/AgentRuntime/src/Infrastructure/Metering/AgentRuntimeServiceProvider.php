<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use FlexChassis\Wire\Client\CurlWireTransport;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\WireProtocol;
use FlexCrm\Modules\AgentRuntime\Contracts\AiMeteringGateway;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class AgentRuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AiMeteringGateway::class, ControLlmWireMeteringAdapter::class);
        $this->app->bind(MeteringWireGateway::class, WireMeteringClient::class);
        $this->app->bind(DispatchGuardStore::class, PostgresDispatchGuardRepository::class);
        $this->app->bind(ReceiptStorage::class, ReceiptStore::class);
        $this->app->bind(WireClient::class, static fn (Application $app) => new WireClient(
            $app->make(WireProtocol::class),
            new CurlWireTransport(['central' => (string) config('proxyma.policy.project_defaults.metering_central_origin')], curl_init(...), curl_exec(...)),
            static fn () => $app->make(DatabaseManager::class)->getConnections(),
        ));
    }
}
